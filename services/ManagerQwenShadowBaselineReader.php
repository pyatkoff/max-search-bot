<?php

declare(strict_types=1);

require_once __DIR__.'/InternalOwnerDialogueScope.php';
require_once __DIR__.'/ManagerAiDraftProposal.php';
require_once __DIR__.'/ManagerPreparedInputService.php';
require_once __DIR__.'/ManagerPreparationPolicy.php';
require_once __DIR__.'/ManagerPreparedReplyService.php';
require_once __DIR__.'/RoutingAccessService.php';

/** Private comparison inputs, without image bytes; this reader never generates or writes. */
final class ManagerQwenShadowBaselineReader
{
    private const PAGE = 16;
    private const LOOKBACK_SECONDS = 86400;
    private const MAX_OPT_INS = 20;
    private const MAX_PROPOSAL_BYTES = 32768;
    private const LANES = ['manual', 'prepared'];

    public function __construct(private PDO $pdo, private array|string $optInManagerIds, private string $project = 'anytour')
    {
        if ($project !== 'anytour' || ($optInManagerIds !== 'all'
            && (!is_array($optInManagerIds) || !array_is_list($optInManagerIds) || count($optInManagerIds) > self::MAX_OPT_INS
                || in_array(false, array_map(static fn($id) => is_int($id) && $id > 0, $optInManagerIds), true)))) {
            throw new InvalidArgumentException('shadow_baseline_invalid_scope');
        }
    }

    /**
     * The caller persists the returned keyset progress only after any selected
     * row has a durable claim. Neither cursor nor fingerprint contains text.
     */
    public function next(callable $seen, int $now, array $after = [], ?array &$scannedThrough = null): ?array
    {
        if (!$this->optInManagerIds) {
            $scannedThrough = [];
            return null;
        }
        $this->checkReader($now);
        $first = ($after['next_lane'] ?? null) === 'prepared' ? 'prepared' : 'manual';
        $second = $first === 'manual' ? 'prepared' : 'manual';
        $progress = ['next_lane' => $second];
        foreach (self::LANES as $lane) {
            $cursor = $this->cursor($lane, $after[$lane] ?? null, $now);
            if ($cursor !== null) $progress[$lane] = $cursor;
        }
        foreach ([$first, $second] as $lane) {
            $rows = $this->rows($lane, $now, $progress[$lane] ?? null);
            foreach ($rows as $row) {
                $cursor = $this->cursor($lane, [
                    'captured_at' => self::timestamp($row['captured_at'] ?? null),
                    'baseline_id' => $row['baseline_id'] ?? null,
                ], $now);
                if ($cursor !== null) $progress[$lane] = $cursor;
                $candidate = $this->candidate($lane, $row, $now);
                if ($candidate !== null && !$seen($candidate)) {
                    $progress['next_lane'] = $lane === 'manual' ? 'prepared' : 'manual';
                    $scannedThrough = $progress;
                    return $candidate;
                }
            }
            // Wrap on an exhausted lane so delayed commits can still be found.
            if (count($rows) < self::PAGE) unset($progress[$lane]);
        }
        $scannedThrough = $progress;
        return null;
    }

    /** Recheck present scope and immutable bindings before using an old copy. */
    public function stillAdmitted(array $candidate, int $now): bool
    {
        $lane = $candidate['lane'] ?? null;
        if (!$this->optInManagerIds || !is_string($lane) || !in_array($lane, self::LANES, true)
            || !$this->cursor($lane, $candidate, $now)) return false;
        try {
            $this->checkReader($now);
            $rows = $this->rows($lane, $now, null, $candidate['baseline_id']);
            $fresh = $rows ? $this->candidate($lane, $rows[0], $now) : null;
            return $fresh !== null && $fresh === $candidate;
        } catch (Throwable $ignored) {
            return false;
        }
    }

    private function checkReader(int $now): void
    {
        if ($now <= self::LOOKBACK_SECONDS || $this->pdo->inTransaction()
            || ConversationDb::connection() !== $this->pdo || ProjectConfig::projectId() !== $this->project) {
            throw new RuntimeException('shadow_baseline_reader_unavailable');
        }
        // Use the canonical scope gate without its legacy metadata UPSERT.
        ProjectAccessService::initializeReadOnly();
    }

    private function rows(string $lane, int $now, ?array $after, ?string $id = null): array
    {
        if ($lane === 'manual') {
            $idColumn = 'r.draft_id';
            $timeColumn = 'r.created_at';
            $source = 'manager_ai_drafts r JOIN manager_ai_draft_inputs i ON i.draft_id=r.draft_id';
            $sourceGate = 'r.preparation_job_id IS NULL';
        } else {
            $idColumn = 'r.job_id';
            $timeColumn = 'r.prepared_at';
            $source = 'manager_prepared_replies r JOIN manager_prepared_reply_input_links l ON l.job_id=r.job_id'
                .' JOIN manager_prepared_reply_inputs i ON i.job_id=l.job_id AND i.receipt_id=l.receipt_id';
            // Native Ghost Text is eligible for offline comparison from its frozen receipt.
            $sourceGate = "r.status='ready' AND r.purpose='background' AND r.job_id NOT LIKE '"
                .ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX."%'";
        }
        $managerIds = $this->optInManagerIds === 'all' ? [] : $this->optInManagerIds;
        // All managers still requires an active assigned owner in this project and the normal eligibility checks.
        $managerGate = $this->optInManagerIds === 'all' ? ''
            : ' AND r.manager_id IN ('.implode(',', array_fill(0, count($managerIds), '?')).')';
        $idLength = $lane === 'manual' ? 32 : 64;
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $validId = $mysql
            ? $idColumn." REGEXP '^[0-9a-f]{".$idLength."}$'"
            : "length($idColumn)=$idLength AND $idColumn NOT GLOB '*[^0-9a-f]*'";
        // Exclude malformed keyset ids before LIMIT so they cannot pin a page.
        $sql = 'SELECT '.($mysql ? '/*+ MAX_EXECUTION_TIME(2000) */ ' : '')
            ."$idColumn AS baseline_id,$timeColumn AS captured_at,r.created_at AS created_at,"
            .'r.conversation_id,r.manager_id,r.project_key,r.context_revision,r.instruction_revision,r.latest_message_id,'
            .'c.id,c.project_key AS conversation_project_key,c.channel,c.status,c.source_id,c.started_at,c.last_message_at'
            .' FROM '.$source.' JOIN conversations c ON c.id=r.conversation_id AND c.project_key=r.project_key'
            ." AND c.manager_id=r.manager_id AND c.status='manager' AND c.is_test=0"
            .' JOIN managers m ON m.id=c.manager_id AND m.is_active=1'
            ." WHERE $sourceGate AND $validId AND r.project_key=? AND r.manager_id>0".$managerGate
            ." AND c.channel IN ('telegram','max') AND NOT ".InternalOwnerDialogueScope::conversationSql('c')
            .' AND (COALESCE(c.source_id,0)=0 OR EXISTS (SELECT 1 FROM conversation_sources s WHERE s.id=c.source_id AND s.is_active=1))'
            .' AND EXISTS (SELECT 1 FROM manager_projects mp JOIN projects p ON p.id=mp.project_id'
            .' WHERE mp.manager_id=r.manager_id AND p.project_key=r.project_key AND p.is_active=1)'
            ." AND $timeColumn>=? AND $timeColumn<=?";
        $args = [$this->project, ...$managerIds, self::utc($now-self::LOOKBACK_SECONDS), self::utc($now)];
        if ($id !== null) {
            $sql .= " AND $idColumn=?";
            $args[] = $id;
        } elseif ($after !== null) {
            $sql .= " AND ($timeColumn>? OR ($timeColumn=? AND $idColumn>?))";
            $at = self::utc($after['captured_at']);
            array_push($args, $at, $at, $after['baseline_id']);
        }
        $q = $this->pdo->prepare($sql.' ORDER BY '.$timeColumn.','.$idColumn.' LIMIT '.($id !== null ? 1 : self::PAGE));
        $q->execute($args);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $q->closeCursor();
        return $rows;
    }

    private function candidate(string $lane, array $row, int $now): ?array
    {
        $id = $row['baseline_id'];
        $captured = self::timestamp($row['captured_at']);
        $created = self::timestamp($row['created_at']);
        $manager = (int)$row['manager_id'];
        $conversation = (int)$row['conversation_id'];
        if (!$this->cursor($lane, ['baseline_id' => $id, 'captured_at' => $captured], $now)
            || $created === null || $created > $captured
            || $row['project_key'] !== $this->project || $row['conversation_project_key'] !== $this->project
            || !self::hex($row['context_revision'], 64) || !self::hex($row['instruction_revision'], 64)
            || !RoutingAccessService::canSeeConversation($manager, $row)
            || !ManagerPreparationPolicy::effective($this->pdo, $manager, $conversation, $this->project, $now)['allowed']) return null;

        $data = $this->payload($lane, $row);
        if ($data === null) return null;
        $input = $data['input'];
        $context = $input['context'] ?? [];
        $images = self::captionManifest($input, $context);
        $proposal = json_decode($data['proposal_json'], true, 16);
        if ($images === null || self::incomplete($context) || ($context['conversation_id'] ?? null) !== $conversation
            || ($context['as_of_message_id'] ?? null) !== (int)$row['latest_message_id']
            || !ManagerAiDraftProposal::valid($proposal, array_fill_keys(array_column($context['messages'], 'id'), true))
            || $proposal['history_incomplete'] !== $context['history_incomplete']
            || ManagerAiDraftProposal::json($proposal) !== $data['proposal_json']) return null;
        return [
            'lane' => $lane, 'baseline_id' => $id, 'input_sha256' => $data['input_sha256'],
            'context_revision' => $row['context_revision'], 'baseline_proposal' => $proposal,
            'captured_at' => $captured, 'manager_id' => $manager, 'conversation_id' => $conversation,
            'input_provenance' => $lane === 'manual' ? 'captured_manual_arguments' : 'server_issued_context',
            'external_model_input' => 'unknown',
            'coverage' => ['text_complete' => true, 'baseline_image_count' => count($images),
                'images_supplied' => 0, 'images_omitted' => $images !== []],
            'context' => ['instructions' => $input['instructions'], 'context' => $context, 'image_manifest' => $images],
        ];
    }

    private function payload(string $lane, array $row): ?array
    {
        $binary = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'BINARY' : 'BLOB';
        $proposalBound = self::MAX_PROPOSAL_BYTES + 1;
        $base = "SUBSTR(CAST(r.proposal_json AS $binary),1,$proposalBound) AS proposal_json";
        $binding = 'r.context_revision=? AND r.instruction_revision=? AND r.latest_message_id=? AND r.conversation_id=? AND r.manager_id=? AND r.project_key=?';
        $args = [$row['baseline_id'], $row['context_revision'], $row['instruction_revision'], $row['latest_message_id'],
            $row['conversation_id'], $row['manager_id'], $row['project_key'], $row['captured_at']];
        if ($lane === 'manual') {
            $inputBound = ManagerAiDraftInputEvidence::MAX_BYTES + 1;
            $sql = "SELECT $base,SUBSTR(CAST(i.input_json AS $binary),1,$inputBound) AS input_json,i.input_sha256"
                .' FROM manager_ai_drafts r JOIN manager_ai_draft_inputs i ON i.draft_id=r.draft_id'
                ." WHERE r.draft_id=? AND $binding AND r.created_at=? AND r.preparation_job_id IS NULL";
        } else {
            $sql = "SELECT $base FROM manager_prepared_replies r WHERE r.job_id=? AND $binding"
                ." AND r.prepared_at=? AND r.status='ready' AND r.purpose='background'";
        }
        $q = $this->pdo->prepare($sql);
        $q->execute($args);
        $stored = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        $proposal = $stored['proposal_json'] ?? null;
        if (!is_string($proposal) || strlen($proposal) > self::MAX_PROPOSAL_BYTES) return null;
        if ($lane === 'manual') {
            $json = $stored['input_json'];
            $sha = $stored['input_sha256'];
            $evidence = is_string($json) ? ManagerAiDraftInputEvidence::fromJson($json) : null;
            if ($evidence === null || !self::hex($sha, 64) || !hash_equals($sha, $evidence->hash())) return null;
            return ['proposal_json' => $proposal, 'input_sha256' => $sha, 'input' => json_decode($evidence->json(), true, 64, JSON_THROW_ON_ERROR)];
        }
        $archive = ManagerPreparedInputService::read($this->pdo, [
            'preparation_job_id' => $row['baseline_id'], 'conversation_id' => $row['conversation_id'],
            'project_key' => $row['project_key'], 'latest_message_id' => $row['latest_message_id'],
            'instruction_revision' => $row['instruction_revision'], 'proposal_json' => $proposal,
        ]);
        if (($archive['reason'] ?? null) === 'storage_unavailable') throw new RuntimeException('shadow_baseline_receipt_unavailable');
        if (($archive['available'] ?? false) !== true) return null;
        $issued = self::timestamp($archive['issued_at']);
        if ($issued === null || $issued < self::timestamp($row['created_at']) || $issued > self::timestamp($row['captured_at'])
            || ($archive['prepared_packet']['revision'] ?? null) !== $row['context_revision']) return null;
        return ['proposal_json' => $proposal, 'input_sha256' => $archive['input_sha256'], 'input' => $archive['input_evidence']];
    }

    private static function incomplete(array $context): bool
    {
        foreach ($context as $key => $value) {
            if (in_array($key, ['history_incomplete','media_unread','selections_link_unread','text_truncated','payload_omitted'], true)
                && $value === true) return true;
            if (is_array($value) && self::incomplete($value)) return true;
        }
        return false;
    }

    /** Only a bound, solitary publication image may be omitted for caption comparison. */
    private static function captionManifest(array $input, array $context): ?array
    {
        $images = $input['images'] ?? null;
        $evidence = $context['photo_evidence'] ?? [];
        if ($images === []) return $evidence === [] && ($input['coverage'] ?? null) === 'text_only' ? [] : null;
        if (!is_array($images) || count($images) !== 1 || ($input['coverage'] ?? null) !== 'images_omitted'
            || !is_array($evidence) || !array_is_list($evidence) || count($evidence) !== 1) return null;
        $photo = $evidence[0];
        $post = $context['origin_posts']['current'] ?? [];
        $version = $photo['version_id'] ?? null;
        return is_array($photo) && ($photo['kind'] ?? null) === 'origin_post' && ($photo['status'] ?? null) === 'attached'
            && ($photo['image_index'] ?? null) === 1 && is_int($photo['entry_id'] ?? null) && $photo['entry_id'] > 0
            && ($photo['entry_id'] ?? null) === ($post['entry_id'] ?? null)
            && (is_int($version) && $version > 0 || is_string($version) && preg_match('/\A[1-9][0-9]{0,19}\z/D', $version) === 1)
            && $version === ($post['version_id'] ?? null) && ($post['media_unread'] ?? null) === false
            ? $images : null;
    }

    private function cursor(string $lane, mixed $value, int $now): ?array
    {
        return is_array($value) && is_int($value['captured_at'] ?? null)
            && $value['captured_at'] >= $now-self::LOOKBACK_SECONDS && $value['captured_at'] <= $now
            && self::hex($value['baseline_id'] ?? null, $lane === 'manual' ? 32 : 64)
            ? ['captured_at' => $value['captured_at'], 'baseline_id' => $value['baseline_id']] : null;
    }

    private static function hex(mixed $value, int $length): bool
    {
        return is_string($value) && strlen($value) === $length && preg_match('/\A[a-f0-9]+\z/D', $value) === 1;
    }

    private static function utc(int $time): string { return gmdate('Y-m-d H:i:s', $time); }

    private static function timestamp(mixed $value): ?int
    {
        if (!is_string($value)) return null;
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $time && $time->format('Y-m-d H:i:s') === $value ? $time->getTimestamp() : null;
    }
}
