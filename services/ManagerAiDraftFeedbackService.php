<?php

declare(strict_types=1);

require_once __DIR__.'/ConversationDb.php';
require_once __DIR__.'/ManagerConversationService.php';
require_once __DIR__.'/ManagerAiDraftService.php';
require_once __DIR__.'/ManagerAiDraftInputEvidence.php';
require_once __DIR__.'/ManagerAiDraftProposal.php';

/** Private provenance only. A request to insert is neither insertion nor acceptance. */
final class ManagerAiDraftFeedbackService
{
    public const MAX_PROPOSAL_BYTES = 32768;
    public const ATTRIBUTION_SECONDS = 86400;

    public static function record(int $cid, int $actor, array $snapshot, array $proposal, ?string $preparedJobId = null, ?ManagerAiDraftInputEvidence $inputEvidence = null): ?string
    {
        if ($preparedJobId !== null && !self::revision($preparedJobId)) return null;
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return null;
            $scope = self::ownedConversation($pdo, $cid, $actor);
            $context = $snapshot['context'] ?? null;
            $revision = $snapshot['revision'] ?? null;
            $latest = $snapshot['latest_message_id'] ?? null;
            if ($scope === null || ($snapshot['ok'] ?? null) !== true || !self::revision($revision)
                || !is_int($latest) || $latest <= 0 || !is_array($context)
                || ($context['conversation_id'] ?? null) !== $cid
                || ($context['as_of_message_id'] ?? null) !== $latest
                || !is_bool($context['history_incomplete'] ?? null)
                || !is_array($context['messages'] ?? null) || !array_is_list($context['messages'])
                || count($context['messages']) > ManagerAiDraftService::MAX_MESSAGES) return null;
            $ids = [];
            foreach ($context['messages'] as $message) {
                $id = is_array($message) ? ($message['id'] ?? null) : null;
                if (!is_int($id) || $id <= 0 || $id > $latest || isset($ids[$id])) return null;
                $ids[$id] = true;
            }
            if (!isset($ids[$latest]) || !self::validProposal($proposal, $ids)
                || $proposal['history_incomplete'] !== $context['history_incomplete']) return null;
            $json = ManagerAiDraftProposal::json($proposal);
            if ($json === null || strlen($json) > self::MAX_PROPOSAL_BYTES) return null;
            $id = $preparedJobId === null ? bin2hex(random_bytes(16))
                : substr(hash('sha256', "prepared\0".$scope['project_key']."\0".$actor."\0".$preparedJobId), 0, 32);
            $values = [$id,$cid,$actor,$scope['project_key'],$revision,
                hash('sha256', ManagerAiDraftService::instructions()),$latest,$json,gmdate('Y-m-d H:i:s')];
            if ($preparedJobId !== null) {
                // Reopening one prepared result must not inflate usage or replace
                // its original text. The job identity comes only from the server.
                $existing = self::preparedRecord($pdo,$cid,$actor,$scope['project_key'],$id,$preparedJobId,$revision,$latest,$json);
                if ($existing) return $id;
                $q = $pdo->prepare('INSERT INTO manager_ai_drafts (draft_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,proposal_json,created_at,preparation_job_id) VALUES (?,?,?,?,?,?,?,?,?,?)');
                $values[] = $preparedJobId;
                try { $inserted = $q->execute($values); }
                catch (Throwable $ignored) { $inserted = false; }
                if (!$inserted) return self::preparedRecord($pdo,$cid,$actor,$scope['project_key'],$id,$preparedJobId,$revision,$latest,$json) ? $id : null;
            } else {
                $q = $pdo->prepare('INSERT INTO manager_ai_drafts (draft_id,conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,proposal_json,created_at) VALUES (?,?,?,?,?,?,?,?,?)');
                if (!$q->execute($values)) return null;
                // Evidence is captured at the actual provider boundary, never
                // reconstructed from this later authorization snapshot. Missing
                // storage must not lose the draft or its original provenance.
                if ($inputEvidence !== null && $inputEvidence->matches($cid, $latest, array_keys($ids))) {
                    try {
                        $q = $pdo->prepare('INSERT INTO manager_ai_draft_inputs (draft_id,input_json,input_sha256) VALUES (?,?,?)');
                        $q->execute([$id, $inputEvidence->json(), $inputEvidence->hash()]);
                    } catch (Throwable $ignored) {
                        // Explicitly unavailable to review, never a live rebuild.
                    }
                }
            }
            return $id;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Reuse a completed manual draft only inside the same authorized owner binding. */
    public static function currentManual(int $cid,int $actor,array $snapshot,int $seconds=600): ?array
    {
        if($actor<=0||!self::revision($snapshot['revision']??null)||!is_int($snapshot['latest_message_id']??null))return null;
        try{
            $pdo=ConversationDb::connection();
            $q=$pdo->prepare("SELECT draft_id,proposal_json,created_at FROM manager_ai_drafts WHERE conversation_id=? AND manager_id=? AND project_key=? AND context_revision=? AND instruction_revision=? AND latest_message_id=? AND preparation_job_id IS NULL AND created_at>=? AND created_at<=? ORDER BY created_at DESC,draft_id DESC LIMIT 1");
            $now=time();
            $q->execute([$cid,$actor,$snapshot['project_key'],$snapshot['revision'],
                hash('sha256',ManagerAiDraftService::instructions()),$snapshot['latest_message_id'],gmdate('Y-m-d H:i:s',$now-$seconds),gmdate('Y-m-d H:i:s',$now)]);
            $row=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
            if(!$row||!self::draftId($row['draft_id'])||!is_string($row['proposal_json'])||strlen($row['proposal_json'])>self::MAX_PROPOSAL_BYTES)return null;
            $created=self::timestamp($row['created_at']);
            $proposal=json_decode($row['proposal_json'],true,16);
            $ids=array_fill_keys(array_column($snapshot['context']['messages']??[],'id'),true);
            if($created===null||!is_array($proposal)||!self::validProposal($proposal,$ids)
                ||$proposal['history_incomplete']!==($snapshot['context']['history_incomplete']??null))return null;
            return $proposal+['draft_id'=>$row['draft_id'],'revision'=>$snapshot['revision'],'latest_message_id'=>$snapshot['latest_message_id'],
                'prepared_at'=>gmdate('Y-m-d H:i:s',$created),'expires_at'=>gmdate('Y-m-d H:i:s',$created+$seconds)];
        }catch(Throwable $ignored){return null;}
    }

    private static function preparedRecord(PDO $pdo,int $cid,int $actor,string $project,string $id,string $job,string $revision,int $latest,string $json): bool
    {
        $q=$pdo->prepare('SELECT preparation_job_id,proposal_json,context_revision,latest_message_id,created_at FROM manager_ai_drafts WHERE draft_id=? AND conversation_id=? AND manager_id=? AND project_key=?');
        $q->execute([$id,$cid,$actor,$project]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return $row && $row['preparation_job_id']===$job && $row['proposal_json']===$json
            && $row['context_revision']===$revision && (int)$row['latest_message_id']===$latest
            && self::timestamp($row['created_at'])!==null && self::timestamp($row['created_at'])<=time()
            && time()-self::timestamp($row['created_at'])<=self::ATTRIBUTION_SECONDS;
    }

    /** Caller also performs the canonical fresh-context check before this observation. */
    public static function markInsertRequested(int $cid, int $actor, string $draftId, string $revision, int $latest): ?string
    {
        if (!self::draftId($draftId) || !self::revision($revision) || $latest <= 0) return null;
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return null;
            $scope = self::ownedConversation($pdo, $cid, $actor);
            if ($scope === null) return null;
            $row = self::load($pdo, $cid, $actor, $scope['project_key'], $draftId);
            if ($row === null || !hash_equals($row['context_revision'], $revision)
                || (int)$row['latest_message_id'] !== $latest) return null;
            $proposal = self::proposal($row);
            if ($proposal === null || !$proposal['should_draft']) return null;
            if ($row['insert_requested_at'] === null) {
                $q = $pdo->prepare('UPDATE manager_ai_drafts SET insert_requested_at=? WHERE draft_id=? AND conversation_id=? AND manager_id=? AND project_key=? AND context_revision=? AND latest_message_id=? AND insert_requested_at IS NULL');
                if (!$q->execute([gmdate('Y-m-d H:i:s'),$draftId,$cid,$actor,$scope['project_key'],$revision,$latest])) return null;
                $row = self::load($pdo, $cid, $actor, $scope['project_key'], $draftId);
            }
            return $row !== null && self::requested($row) ? $draftId : null;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Metadata is associated only by the owning outbound path's canonical INSERT. */
    public static function forMessage(int $cid, int $actor, string $projectKey, ?string $draftId, string $sentText): ?array
    {
        if ($draftId === null || !self::draftId($draftId) || !self::validText($sentText, 1, 20000)) return null;
        try {
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction()) return null;
            $scope = self::ownedConversation($pdo, $cid, $actor);
            if ($scope === null || $scope['project_key'] !== $projectKey) return null;
            $row = self::load($pdo, $cid, $actor, $projectKey, $draftId);
            if ($row === null || !self::requested($row)) return null;
            $proposal = self::proposal($row);
            if ($proposal === null || !$proposal['should_draft']) return null;
            $text = trim($sentText);
            return ['draft_id'=>$draftId,
                'text_matches_proposal'=>$text === trim($proposal['draft']),
                'sent_text_sha256'=>hash('sha256', $text)];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    private static function ownedConversation(PDO $pdo, int $cid, int $actor): ?array
    {
        if ($cid <= 0 || $actor <= 0) return null;
        // Do not allow the legacy auth initialization to UPSERT project metadata.
        ProjectAccessService::initializeReadOnly();
        $q = $pdo->prepare('SELECT id FROM managers WHERE id=? AND is_active=1');
        if (!$q->execute([$actor]) || !$q->fetchColumn()) return null;
        $conversation = ManagerConversationService::visibleConversation($cid, $actor);
        if ($conversation === null || (string)($conversation['status'] ?? '') !== 'manager'
            || (int)($conversation['manager_id'] ?? 0) !== $actor
            || !self::validText($conversation['project_key'] ?? null, 1, 64)) return null;
        return ['project_key'=>$conversation['project_key']];
    }

    private static function load(PDO $pdo, int $cid, int $actor, string $project, string $id): ?array
    {
        $q = $pdo->prepare('SELECT project_key,context_revision,instruction_revision,latest_message_id,proposal_json,created_at,insert_requested_at FROM manager_ai_drafts WHERE draft_id=? AND conversation_id=? AND manager_id=? AND project_key=?');
        if (!$q->execute([$id,$cid,$actor,$project])) return null;
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['project_key'] ?? null) !== $project
            || !self::revision($row['context_revision'] ?? null) || !self::revision($row['instruction_revision'] ?? null)
            || filter_var($row['latest_message_id'] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) === false) return null;
        $created = self::timestamp($row['created_at'] ?? null);
        $now = time();
        if ($created === null || $created > $now || $now - $created > self::ATTRIBUTION_SECONDS) return null;
        return $row;
    }

    private static function requested(array $row): bool
    {
        $created = self::timestamp($row['created_at'] ?? null);
        $requested = self::timestamp($row['insert_requested_at'] ?? null);
        return $created !== null && $requested !== null && $requested >= $created && $requested <= time();
    }

    private static function proposal(array $row): ?array
    {
        $json = $row['proposal_json'] ?? null;
        if (!is_string($json) || strlen($json) > self::MAX_PROPOSAL_BYTES) return null;
        $proposal = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        return is_array($proposal) && self::validProposal($proposal) ? $proposal : null;
    }

    private static function validProposal(array $value, ?array $allowedIds = null): bool
    {
        return ManagerAiDraftProposal::valid($value, $allowedIds);
    }

    private static function validText($value, int $minimum, int $maximum): bool
    {
        return is_string($value) && strlen($value) <= $maximum * 4 && preg_match('//u', $value) === 1
            && preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 0
            && preg_match_all('/./us', $value) <= $maximum && preg_match_all('/./us', trim($value)) >= $minimum;
    }

    private static function draftId($value): bool { return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/D', $value) === 1; }
    private static function revision($value): bool { return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1; }
    private static function timestamp($value): ?int
    {
        if (!is_string($value)) return null;
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new DateTimeZone('UTC'));
        return $date !== false && $date->format('Y-m-d H:i:s') === $value ? $date->getTimestamp() : null;
    }
}
