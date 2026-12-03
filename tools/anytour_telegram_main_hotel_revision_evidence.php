<?php
declare(strict_types=1);

namespace AnyTour\ExistingPostBatch;

use RuntimeException;
use function AnyTour\TelegramHotelRevision\{compare, document, installedPromotedTargets, localFile, nativeReceipt, oneRow, pinnedMember, sourceReceipt};

/** Only the admitted publisher supplies the separate evidence digest and authenticated GitHub reader. */
final class TelegramMainHotelRevisionEvidence
{
    private const CHANGED = 'hotel_source_binding_revision_evidence_changed';
    private const REPO = 1342493152;
    private const OWNER = 226193297;
    private const NATIVE_WORKFLOW = '.github/workflows/read-1566-telegram-46-20261123.yml';
    private const NATIVE_BRANCH = 'ops/1566-telegram-46-native-read-20261123';

    private function __construct(
        private readonly string $digest,
        private readonly string $root,
        private readonly string $application,
        private readonly int $config,
        private readonly int $expires,
        private readonly string $targetsDigest,
        private readonly string $packetIdentity,
        private readonly array $nativeReference,
        private readonly array $rows,
        private readonly bool $publisherAdmitted
    ) {}

    private static function receiptReference(array $ref, bool $native): void
    {
        foreach (['run_id','job_id','artifact_id'] as $id) {
            requirePost(is_int($ref[$id] ?? null) && $ref[$id] > 0, self::CHANGED);
        }
        requirePost(telegramMainBindingSha256($ref['sha256'] ?? null)
            && is_string($ref['head_sha'] ?? null) && preg_match('/\A[a-f0-9]{40}\z/D', $ref['head_sha']) === 1, self::CHANGED);
        if ($native) {
            requirePost(count($ref) === 6 && telegramMainBindingSha256($ref['request_sha256'] ?? null), self::CHANGED);
        } else {
            requirePost(count($ref) === 9 && is_string($ref['step'] ?? null) && trim($ref['step']) !== ''
                && strlen($ref['step']) <= 180 && telegramMainBindingSha256($ref['manifest_sha256'] ?? null)
                && preg_match('~\A\.github/workflows/[A-Za-z0-9_-]+\.ya?ml\z~D', $ref['workflow_path'] ?? '') === 1
                && preg_match('/\A[A-Za-z0-9_-]{1,120}\z/D', $ref['artifact_name'] ?? '') === 1, self::CHANGED);
        }
    }

    private static function oneApiItem(array $page, string $key, int $id): array
    {
        $items = $page[$key] ?? [];
        requirePost(is_array($items) && array_is_list($items) && count($items) >= 1
            && count($items) <= 100 && ($page['total_count'] ?? null) === count($items), self::CHANGED);
        $found = array_values(array_filter($items, static fn($v) => is_array($v) && ($v['id'] ?? null) === $id));
        requirePost(count($found) === 1, self::CHANGED);
        return $found[0];
    }

    /** Check the original run independently of both the packet and the local ZIP. */
    private static function checkGithub(array $ref, bool $native, string $zip, callable $read): void
    {
        $path = 'actions/runs/'.$ref['run_id'];
        $run = $read($path);
        $branch = $run['head_branch'] ?? '';
        requirePost(($run['id'] ?? null) === $ref['run_id'] && ($run['run_attempt'] ?? null) === 1
            && ($run['event'] ?? null) === 'push' && ($run['status'] ?? null) === 'completed'
            && ($run['conclusion'] ?? null) === 'success' && ($run['actor']['id'] ?? null) === self::OWNER
            && ($run['triggering_actor']['id'] ?? null) === self::OWNER && ($run['repository']['id'] ?? null) === self::REPO
            && ($run['head_repository']['id'] ?? null) === self::REPO && ($run['head_sha'] ?? null) === $ref['head_sha']
            && ($run['path'] ?? null) === ($native ? self::NATIVE_WORKFLOW : $ref['workflow_path'])
            && is_string($branch) && $branch !== '' && (!$native || $branch === self::NATIVE_BRANCH), self::CHANGED);

        // GitHub artifacts carry a run ID but no producer job ID. A single job establishes that link.
        $jobs = $read($path.'/attempts/1/jobs?per_page=100');
        requirePost(($jobs['total_count'] ?? null) === 1, self::CHANGED);
        $job = self::oneApiItem($jobs, 'jobs', $ref['job_id']);
        requirePost(($job['run_id'] ?? null) === $ref['run_id'] && ($job['head_sha'] ?? null) === $ref['head_sha']
            && ($job['run_attempt'] ?? null) === 1 && ($job['status'] ?? null) === 'completed' && ($job['conclusion'] ?? null) === 'success'
            && (!$native || ($job['name'] ?? null) === 'registry') && is_array($job['steps'] ?? null) && array_is_list($job['steps'])
            && count($job['steps']) >= 1 && count($job['steps']) <= 100, self::CHANGED);
        $expected = $native ? 'Read admitted Telegram pairs without provider writes' : $ref['step'];
        $matches = 0;
        foreach ($job['steps'] as $step) {
            if (($step['name'] ?? null) !== $expected) continue;
            requirePost(($step['status'] ?? null) === 'completed' && ($step['conclusion'] ?? null) === 'success', self::CHANGED);
            ++$matches;
        }
        requirePost($matches === 1, self::CHANGED);
        $artifact = self::oneApiItem($read($path.'/artifacts?per_page=100'), 'artifacts', $ref['artifact_id']);
        $source = $artifact['workflow_run'] ?? [];
        requirePost(($artifact['name'] ?? null) === ($native ? 'issue-1566-telegram-native-observation' : $ref['artifact_name'])
            && ($artifact['digest'] ?? null) === 'sha256:'.$ref['sha256'] && is_bool($artifact['expired'] ?? null)
            && (!$native || $artifact['expired'] === false)
            && ($artifact['size_in_bytes'] ?? null) === filesize(localFile($zip, 2_000_000))
            && ($source['id'] ?? null) === $ref['run_id'] && ($source['head_sha'] ?? null) === $ref['head_sha']
            && ($source['head_branch'] ?? null) === $branch && ($source['repository_id'] ?? null) === self::REPO
            && ($source['head_repository_id'] ?? null) === self::REPO, self::CHANGED);
    }

    public static function fromApprovedPublisher(string $root, string $evidenceBytes, string $independentlyApprovedEvidenceDigest,
        array $packet, array $files, ?int $now = null, ?callable $readGithub = null): self
    {
        requirePost($readGithub !== null, 'historical_authenticated_github_reader_required');
        return self::verify($root, $evidenceBytes, $independentlyApprovedEvidenceDigest, $packet, $files, $now, $readGithub, true);
    }

    /** A local GitHub projection may corroborate a CHECK. It can never authorize a registry change. */
    public static function fromLocalCheck(string $root, string $evidenceBytes, string $evidenceDigest,
        array $packet, array $files, callable $readGithub, ?int $now = null): self
    {
        return self::verify($root, $evidenceBytes, $evidenceDigest, $packet, $files, $now, $readGithub, false);
    }

    private static function verify(string $root, string $evidenceBytes, string $independentlyApprovedEvidenceDigest,
        array $packet, array $files, ?int $now, callable $readGithub, bool $publisherAdmitted): self
    {
        require_once __DIR__.'/check_telegram_main_hotel_revision_live.php';
        $doc = decodeTelegramMainHotelBindingEvidence($evidenceBytes, $independentlyApprovedEvidenceDigest);
        requirePost(($packet['revision_evidence_sha256'] ?? null) === $independentlyApprovedEvidenceDigest
            && count($doc) === 7 && ($doc['operation'] ?? null) === 'telegram_main_hotel_revision_identity_v1'
            && ($doc['schema'] ?? null) === 1 && ($doc['application_sha'] ?? null) === ($packet['application_sha'] ?? null)
            && ($doc['channel_config_version'] ?? null) === ($packet['channel_config_version'] ?? null)
            && is_array($doc['native'] ?? null) && is_array($doc['originals'] ?? null) && array_is_list($doc['originals'])
            && is_array($doc['rows'] ?? null) && array_is_list($doc['rows']) && count($doc['rows']) >= 1
            && count($doc['rows']) <= TELEGRAM_MAIN_BINDING_ROWS && count($doc['originals']) >= 1
            && count($doc['originals']) <= count($doc['rows']), self::CHANGED);
        $ref = $doc['native'];
        self::receiptReference($ref, true);
        $nativeReference = array_intersect_key($ref, array_flip(['run_id','job_id','artifact_id','sha256']));
        self::sameMap($nativeReference, $packet['evidence'] ?? []);
        requirePost(is_string($files['native'] ?? null) && is_string($files['request'] ?? null), self::CHANGED);
        self::checkGithub($ref, true, $files['native'], $readGithub);
        $native = nativeReceipt(pinnedMember($files['native'], $ref['sha256'], 'registry.json'),
            $doc['application_sha'], (string)$ref['run_id'], $now);
        $requestBytes = file_get_contents(localFile($files['request'], 100_000));
        requirePost(is_string($requestBytes) && hash_equals($ref['request_sha256'], hash('sha256', $requestBytes))
            && ($native['request_sha256'] ?? null) === $ref['request_sha256']
            && ($native['observed_main_sha'] ?? null) === $doc['application_sha']
            && ($native['resource_budget']['allowed'] ?? null) === true
            && $native['channel']['config_version'] === $doc['channel_config_version'], self::CHANGED);
        $request = document($requestBytes);
        $nativeChannel = $native['channel'];
        unset($nativeChannel['config_version']);
        self::sameMap($nativeChannel, $request['channel'] ?? []);
        requirePost(($request['schema'] ?? null) === 2 && ($request['issue'] ?? null) === 1566
            && ($request['operation'] ?? null) === $native['operation']
            && ($request['include_keyboard_diagnostics'] ?? null) === true
            && ($request['excluded_pr1790_mids'] ?? null) === $native['excluded_pr1790_mids']
            && ($request['mids'] ?? null) === array_column($native['rows'], 'mid')
            && is_array($request['duplicate_hotel_ids'] ?? null)
            && $request['duplicate_hotel_ids'] === array_column($native['hotel_duplicate_observations'] ?? [], 'hotel_id'), self::CHANGED);
        [, $targetDigest] = installedPromotedTargets($root, $doc['application_sha']);
        $originals = [];
        foreach ($doc['originals'] as $source) {
            self::receiptReference($source, false);
            $id = $source['artifact_id'];
            requirePost(!array_key_exists($id, $originals), self::CHANGED);
            try {
                $paths = $files['originals'][$id] ?? [];
                requirePost(is_string($paths['zip'] ?? null) && is_string($paths['manifest'] ?? null), self::CHANGED);
                self::checkGithub($source, false, $paths['zip'], $readGithub);
                $manifest = file_get_contents(localFile($paths['manifest'], 1_000_000));
                requirePost(is_string($manifest) && hash_equals($source['manifest_sha256'], hash('sha256', $manifest)), self::CHANGED);
                $originals[$id] = sourceReceipt(pinnedMember($paths['zip'], $source['sha256'], 'result.json'), $manifest);
            } catch (RuntimeException|\JsonException|\TypeError|\ValueError $error) {
                $originals[$id] = null;
            }
        }
        $packetRows = array_column($packet['rows'], null, 'source_message_id');
        $rows = $used = [];
        foreach ($doc['rows'] as $item) {
            $mid = $item['source_message_id'] ?? null;
            $id = $item['original_artifact_id'] ?? null;
            requirePost(is_array($item) && count($item) === 2 && is_string($mid)
                && is_int($id) && array_key_exists($id, $originals) && !array_key_exists($mid, $rows), self::CHANGED);
            $row = $packetRows[$mid] ?? [];
            requirePost(($row['identity_kind'] ?? null) === 'revision'
                && !in_array($mid, $native['excluded_pr1790_mids'], true), self::CHANGED);
            $used[$id] = true;
            try {
                requirePost($originals[$id] !== null && in_array($row['hotel_id'], $request['duplicate_hotel_ids'], true)
                    && ($request['historical_hotel_hints'][$mid] ?? $row['hotel_id']) === $row['hotel_id'], self::CHANGED);
                [$manifest, $original] = $originals[$id];
                $paths = $files['public'][$mid] ?? [];
                requirePost(is_string($paths['archive_html'] ?? null) && is_string($paths['embed_html'] ?? null), self::CHANGED);
                $case = ['mid'=>$mid, 'hotel_id'=>$row['hotel_id'], 'hotel_title'=>$row['hotel_title'],
                    'archive_html'=>$paths['archive_html'], 'embed_html'=>$paths['embed_html']];
                $comparison = compare($case, $manifest, $original, $native);
                $n = oneRow($native['rows'], 'mid', $mid);
                self::sameMap($n['keyboard_diagnostic'] ?? [], ['status'=>'matches','row_count'=>1,'button_count'=>1,
                    'label_matches'=>true,'url_matches'=>true,'type_matches'=>true]);
                self::sameMap($comparison['binding_row'], $row);
                $rows[$mid] = ['row'=>$row,'case'=>$case,'native_row'=>$n,'public_unixtime'=>$comparison['public_unixtime'],
                    'manifest_row'=>oneRow($manifest['rows'], 'message_id', $mid, true),
                    'original_row'=>oneRow($original['posts'], 'message_id', $mid, true),'operation'=>$manifest['operation']];
            } catch (RuntimeException|\JsonException|\TypeError|\ValueError $error) {
                $rows[$mid] = null;
            }
        }
        requirePost(count($used) === count($originals), self::CHANGED);
        $self = new self($independentlyApprovedEvidenceDigest, $root, $doc['application_sha'], $doc['channel_config_version'],
            strtotime($native['finished_at_utc']) + TELEGRAM_MAIN_BINDING_TTL, $targetDigest, self::packetIdentity($packet),
            $nativeReference, $rows, $publisherAdmitted);
        $self->assertPacket($packet);
        return $self;
    }

    private static function sameMap(array $actual, array $expected): void
    {
        ksort($actual);
        ksort($expected);
        requirePost($actual === $expected, self::CHANGED);
    }

    /** The runtime sorts by MID to share public reads. All other admitted plan data must match. */
    private static function packetIdentity(array $packet): string
    {
        usort($packet['rows'], static fn(array $a, array $b): int => (int)$a['source_message_id'] <=> (int)$b['source_message_id']);
        return hash('sha256', json_encode($packet, JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE));
    }

    public function assertPacket(array $packet): void
    {
        requirePost(($packet['revision_evidence_sha256'] ?? null) === $this->digest
            && ($packet['application_sha'] ?? null) === $this->application
            && ($packet['channel_config_version'] ?? null) === $this->config
            && hash_equals($this->packetIdentity, self::packetIdentity($packet)), self::CHANGED);
        self::sameMap($this->nativeReference, $packet['evidence'] ?? []);
        $mids = [];
        foreach ($packet['rows'] as $row) {
            if (($row['identity_kind'] ?? null) !== 'revision') continue;
            $mid = $row['source_message_id'];
            requirePost(array_key_exists($mid, $this->rows) && !isset($mids[$mid]), self::CHANGED);
            $mids[$mid] = true;
        }
        requirePost(count($mids) === count($this->rows), self::CHANGED);
    }

    public function assertRoot(string $root): void
    {
        $path = realpath($root);
        requirePost($path !== false && $path === realpath($this->root), self::CHANGED);
    }

    /** Called under the existing editor's per-publication guard. */
    public function forRow(array $row): array
    {
        $evidence = $this->rows[$row['source_message_id']] ?? null;
        requirePost(is_array($evidence), self::CHANGED);
        self::sameMap($evidence['row'], $row);
        [$targets, $digest] = installedPromotedTargets($this->root, $this->application);
        requirePost(hash_equals($this->targetsDigest, $digest), self::CHANGED);
        return $evidence + ['targets'=>$targets];
    }

    public function digest(): string { return $this->digest; }
    public function expiresAt(): int { return $this->expires; }

    public function assertWriteAdmitted(): void
    {
        requirePost($this->publisherAdmitted, 'hotel_source_binding_revision_publisher_required');
    }
}
