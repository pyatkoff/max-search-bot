<?php
declare(strict_types=1);

namespace AnyTour\ExistingPostBatch;

use ChannelPostIncomingAdapter;
use ChannelPostRegistryService;
use ConversationDb;
use DOMDocument;
use DOMXPath;
use PDO;
use ProjectConfig;
use RuntimeException;
use Throwable;
use function AnyTour\TelegramHotelRevision\assertNativeRevisionChain;

require_once __DIR__.'/anytour_telegram_main_hotel_revision_evidence.php';

const TELEGRAM_MAIN_BINDING_OPERATION = 'telegram_main_hotel_binding_v2';
const TELEGRAM_MAIN_BINDING_CATALOGUE_OPERATION = 'telegram_main_hotel_catalogue_identity_v1';
const TELEGRAM_MAIN_BINDING_BYTES = 262144;
const TELEGRAM_MAIN_BINDING_ROWS = 25;
const TELEGRAM_MAIN_BINDING_TTL = 1800;

function decodeTelegramMainHotelBindingEvidence(string $bytes, string $approvedDigest): array
{
    $invalid = 'hotel_source_binding_plan_invalid';
    requirePost(strlen($bytes) <= TELEGRAM_MAIN_BINDING_BYTES && telegramMainBindingSha256($approvedDigest)
        && hash_equals($approvedDigest, hash('sha256', $bytes)), 'hotel_source_binding_evidence_changed');

    $json = str_ends_with($bytes, "\n") ? substr($bytes, 0, -1) : $bytes;
    try {
        $packet = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        // Round-trip preserves field order and rejects repeated JSON member names.
        $canonical = json_encode($packet, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    } catch (\JsonException) {
        throw new RuntimeException($invalid);
    }
    requirePost($canonical === $json && is_array($packet), $invalid);
    return $packet;
}

function telegramMainBindingSha256(mixed $value): bool
{
    return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
}

function telegramMainBindingHotelTitleValid(mixed $title): bool
{
    return is_string($title) && $title === trim($title)
        && preg_match('~\A[\p{L}\p{N}][\p{L}\p{M}\p{N} &\'’+().,/\-]{1,179}\z~u', $title) === 1;
}

function parseTelegramMainHotelBindingPacket(string $bytes, string $approvedDigest, string $applicationSha, int $now): array
{
    $packet = decodeTelegramMainHotelBindingEvidence($bytes, $approvedDigest);
    $positiveInt = static fn(mixed $value): bool => is_int($value) && $value > 0;
    $invalid = 'hotel_source_binding_plan_invalid';
    $hasCatalogue = array_key_exists('catalogue_evidence_sha256', $packet);
    $hasRevision = array_key_exists('revision_evidence_sha256', $packet);
    requirePost(count($packet) === 8 + (int)$hasCatalogue + (int)$hasRevision
        && (!$hasCatalogue || telegramMainBindingSha256($packet['catalogue_evidence_sha256']))
        && (!$hasRevision || telegramMainBindingSha256($packet['revision_evidence_sha256']))
        && ($packet['schema'] ?? null) === 2 && ($packet['operation'] ?? null) === TELEGRAM_MAIN_BINDING_OPERATION
        && preg_match('/\A[a-f0-9]{40}\z/D', $applicationSha) === 1
        && ($packet['application_sha'] ?? null) === $applicationSha
        && $positiveInt($packet['channel_config_version'] ?? null)
        && $positiveInt($packet['observed_at'] ?? null) && $positiveInt($packet['expires_at'] ?? null)
        && is_array($packet['rows'] ?? null) && array_is_list($packet['rows'])
        && count($packet['rows']) >= 1 && count($packet['rows']) <= TELEGRAM_MAIN_BINDING_ROWS, $invalid);
    requirePost($packet['observed_at'] <= $now && $now < $packet['expires_at']
        && $packet['expires_at'] - $packet['observed_at'] <= TELEGRAM_MAIN_BINDING_TTL,
        'hotel_source_binding_evidence_expired');

    $evidence = $packet['evidence'] ?? null;
    requirePost(is_array($evidence) && count($evidence) === 4 && $positiveInt($evidence['run_id'] ?? null)
        && $positiveInt($evidence['job_id'] ?? null) && $positiveInt($evidence['artifact_id'] ?? null)
        && telegramMainBindingSha256($evidence['sha256'] ?? null), $invalid);
    $pubs = $hotels = $mids = [];
    $catalogueRows = $revisionRows = 0;
    foreach ($packet['rows'] as $row) {
        requirePost(is_array($row), $invalid);
        $profile = $row['identity_kind'] ?? null;
        requirePost(!array_key_exists('identity_kind', $row) || in_array($profile, ['catalogue', 'revision'], true), $invalid);
        $small = $profile === null;
        requirePost(count($row) === ($small ? 14 : 12), $invalid);
        $integerFields = ['source_publication_id', 'source_version_id', 'hotel_id', 'source_public_unixtime'];
        if ($small) $integerFields = [...$integerFields, 'identity_publication_id', 'identity_version_id'];
        foreach ($integerFields as $field) {
            requirePost($positiveInt($row[$field] ?? null), $invalid);
        }
        $hashFields = ['source_content_hash', 'source_photo_sha256', 'source_button_sha256',
            'source_public_caption_sha256', 'source_public_photo_sha256'];
        if ($small) $hashFields[] = 'identity_content_hash';
        foreach ($hashFields as $field) {
            requirePost(telegramMainBindingSha256($row[$field] ?? null), $invalid);
        }
        $mid = $row['source_message_id'] ?? null;
        $title = $row['hotel_title'] ?? null;
        requirePost(is_string($mid) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) === 1
            && telegramMainBindingHotelTitleValid($title)
            && (!$small || $row['identity_publication_id'] !== $row['source_publication_id']), $invalid);
        requirePost(!isset($pubs[$row['source_publication_id']]) && !isset($hotels[$row['hotel_id']]) && !isset($mids[$mid]),
            'hotel_source_binding_duplicate_row');
        $pubs[$row['source_publication_id']] = $hotels[$row['hotel_id']] = $mids[$mid] = true;
        if ($profile === 'catalogue') ++$catalogueRows;
        if ($profile === 'revision') ++$revisionRows;
    }
    requirePost($hasCatalogue === ($catalogueRows > 0) && $hasRevision === ($revisionRows > 0), $invalid);
    return $packet;
}

/** A separate artifact authenticated by the admitted publisher, never inline claims in a binding row. */
final class TelegramMainHotelCatalogueEvidence
{
    private function __construct(private readonly string $digest, private readonly string $applicationSha,
        private readonly array $rows) {}

    public static function parse(string $bytes, string $approvedDigest, array $packet): self
    {
        $reason = 'hotel_source_binding_catalogue_evidence_changed';
        requirePost(($packet['catalogue_evidence_sha256'] ?? null) === $approvedDigest, $reason);
        $proof = decodeTelegramMainHotelBindingEvidence($bytes, $approvedDigest);
        $catalogue = $proof['catalogue'] ?? null;
        $rows = $proof['rows'] ?? null;
        requirePost(count($proof) === 5 && ($proof['schema'] ?? null) === 1
            && ($proof['operation'] ?? null) === TELEGRAM_MAIN_BINDING_CATALOGUE_OPERATION
            && ($proof['application_sha'] ?? null) === $packet['application_sha']
            && is_array($catalogue) && count($catalogue) === 3
            && is_int($catalogue['run_id'] ?? null) && $catalogue['run_id'] > 0
            && is_int($catalogue['artifact_id'] ?? null) && $catalogue['artifact_id'] > 0
            && telegramMainBindingSha256($catalogue['sha256'] ?? null)
            && is_array($rows) && array_is_list($rows)
            && count($rows) >= 1 && count($rows) <= TELEGRAM_MAIN_BINDING_ROWS, $reason);

        $byMid = [];
        foreach ($rows as $row) {
            $mid = $row['source_message_id'] ?? null;
            requirePost(is_string($mid) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) === 1 && !isset($byMid[$mid]), $reason);
            $byMid[$mid] = $row;
        }
        $proof = new self($approvedDigest, $packet['application_sha'], $byMid);
        $proof->assertPacket($packet);
        return $proof;
    }

    public function assertPacket(array $packet): void
    {
        $reason = 'hotel_source_binding_catalogue_evidence_changed';
        requirePost(($packet['catalogue_evidence_sha256'] ?? null) === $this->digest
            && ($packet['application_sha'] ?? null) === $this->applicationSha, $reason);
        $count = 0;
        foreach ($packet['rows'] as $row) {
            if (($row['identity_kind'] ?? null) !== 'catalogue') continue;
            $this->assertRow($row);
            ++$count;
        }
        requirePost(count($this->rows) === $count, $reason);
    }

    public function assertRow(array $row): void
    {
        $proof = $this->rows[$row['source_message_id'] ?? ''] ?? null;
        if ($proof !== null) ksort($proof);
        ksort($row);
        requirePost($proof === $row, 'hotel_source_binding_catalogue_evidence_changed');
    }

    public function digest(): string { return $this->digest; }
}

function parseTelegramMainHotelCatalogueEvidence(string $bytes, string $approvedDigest, array $packet): TelegramMainHotelCatalogueEvidence
{
    return TelegramMainHotelCatalogueEvidence::parse($bytes, $approvedDigest, $packet);
}

function telegramMainHotelBindingLogicalId(mixed $value): ?string
{
    return is_string($value) && preg_match('/\Acommercial-(?:[a-z0-9]+-)+([1-9][0-9]*)-v[1-9][0-9]*\z/D', $value, $parts)
        ? $parts[1] : null;
}

function telegramMainHotelCaptionHasTitle(string $caption, string $title): bool
{
    return preg_match('~(?<![\p{L}\p{N}])'.preg_quote($title, '~').'(?=[ \t]+[1-5][ \t]*\*|[ \t]*$)~imu',
        $caption) === 1;
}

function assertTelegramMainHotelBindingIdentity(PDO $pdo, ChannelPostRegistryService $registry, array $channel,
    array $row, array $snapshot, string $button, string $lock, ?TelegramMainHotelCatalogueEvidence $catalogueEvidence): void
{
    $reason = 'hotel_source_binding_identity_changed';
    $caption = $snapshot['text'] ?? '';
    $hotel = (string)$row['hotel_id'];
    $logicalId = $snapshot['metadata']['logical_id'] ?? '';
    $published = $snapshot['published_at'] ?? '';
    requirePost(is_string($published), $reason);
    $publishedUnixTime = transferPublishedTimestamp($published, $reason, false);
    $revision = ($row['identity_kind'] ?? null) === 'revision';
    requirePost(($revision || telegramMainHotelCaptionHasTitle($caption, $row['hotel_title']))
        && hash_equals($row['source_public_caption_sha256'], hash('sha256', $caption))
        && empty($snapshot['raw_body']['has_protected_content'])
        && ($logicalId === '' || telegramMainHotelBindingLogicalId($logicalId) === $hotel)
        && $publishedUnixTime === $row['source_public_unixtime']
        && ChannelPostIncomingAdapter::containsOnlyButton($snapshot, $button, (string)$channel['button_text']), $reason);

    // The revision profile proves the full hotel title in the authenticated original
    // and locks the native history and duplicate scope immediately before completion.
    if ($revision) return;
    if (($row['identity_kind'] ?? null) === 'catalogue') {
        requirePost($catalogueEvidence !== null, 'hotel_source_binding_catalogue_evidence_required');
        $catalogueEvidence->assertRow($row);
    } else {
        assertTelegramMainHotelBindingSmallChannelIdentity($pdo, $registry, $row, $snapshot, $lock);
    }

    assertTelegramMainHotelBindingNoDuplicate($pdo, (int)$channel['id'], $row, $lock);
}

function assertTelegramMainHotelBindingSmallChannelIdentity(PDO $pdo, ChannelPostRegistryService $registry,
    array $row, array $snapshot, string $lock): void
{
    $reason = 'hotel_source_binding_identity_changed';
    $id = $row['identity_publication_id'];
    $pin = telegramSourceBindingRow($pdo, 'SELECT current_version_id FROM post_publications WHERE id=?' . $lock, [$id]);
    requirePost($pin && (int)$pin['current_version_id'] === $row['identity_version_id'], $reason);
    $source = $registry->publication($id);
    $original = $source['snapshot'] ?? [];
    $hotel = (string)$row['hotel_id'];
    $sourceHotel = $original['metadata']['hotel_catalog_id'] ?? null;
    $attachments = $original['attachments'] ?? [];
    requirePost($source && ($source['project_key'] ?? '') === 'anytour' && ($source['platform'] ?? '') === 'telegram'
        && ($source['bot_key'] ?? '') === 'anyru_bot' && ($source['channel_id'] ?? '') === '-1002262666616'
        && (int)($source['channel']['id'] ?? 0) === 10 && ($source['state'] ?? '') === 'sent'
        && $source['version_id'] === $row['identity_version_id']
        && preg_match('~\Ahttps://t\.me/any_toour/[1-9][0-9]{0,9}\z~D', $original['post_url'] ?? '') === 1
        && (is_string($sourceHotel) || is_int($sourceHotel)) && (string)$sourceHotel === $hotel
        && hash_equals($row['identity_content_hash'], $source['content_hash'])
        && hash_equals($row['identity_content_hash'], ChannelPostIncomingAdapter::contentFingerprint($original))
        && ($original['text'] ?? null) === $snapshot['text']
        && ($original['metadata']['capability'] ?? '') === 'supported' && empty($original['metadata']['media_group_id'])
        && count($attachments) === 1 && ($attachments[0]['type'] ?? '') === 'image'
        && ($attachments[0]['provider'] ?? '') === 'telegram'
        && ($attachments[0]['file_unique_id'] ?? null) === $snapshot['attachments'][0]['file_unique_id']
        && empty($original['raw_body']['has_protected_content']), $reason);

    $held = telegramSourceBindingRow($pdo, "SELECT id FROM post_versions WHERE publication_id=?
        AND (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)
        LIMIT 1" . $lock, [$id]);
    requirePost($held === null, 'hotel_source_binding_held');
}

/** One typed publisher admission supplies the original, native and installed PRICE evidence for this row. */
function assertTelegramMainHotelRevisionBinding(PDO $pdo, array $channel, array $row, array $resolved,
    TelegramMainHotelRevisionEvidence $evidence, string $lock, ?int $restoredVersion): void
{
    $proof = $evidence->forRow($row);
    try {
        assertNativeRevisionChain($pdo, $proof['case'], $proof['manifest_row'], $proof['original_row'],
            $proof['native_row'], $channel, $resolved, $proof['operation'], $proof['targets'],
            $proof['public_unixtime'], $lock, $restoredVersion);
    } catch (RuntimeException $error) {
        // SQL/connection failures are not a publication-specific disagreement.
        if (!in_array($error->getMessage(), ['promoted_target_conflict', 'promoted_target_missing_or_ambiguous',
            'historical_native_version_missing_or_held', 'historical_snapshot_changed', 'historical_hotel_identity_conflict',
            'historical_date_changed', 'live_revision_changed', 'unexpected_caption_link', 'historical_edit_not_observed',
            'price_edit_origin_unconfirmed', 'historical_publication_held'], true)) throw $error;
        throw new RuntimeException('hotel_source_binding_revision_changed', 0, $error);
    }
    assertTelegramMainHotelBindingJournals($row);
}

function assertTelegramMainHotelBindingNoDuplicate(PDO $pdo, int $channelId, array $row, string $lock): void
{
    $hotel = (string)$row['hotel_id'];
    $hotelPath = "JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id')";
    $logicalPath = "JSON_EXTRACT(v.snapshot_json,'$.metadata.logical_id')";
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $hotelPath = "JSON_UNQUOTE($hotelPath)";
        $logicalPath = "JSON_UNQUOTE($logicalPath)";
    }
    $duplicates = $pdo->prepare("SELECT CAST($hotelPath AS CHAR) AS hotel, $logicalPath AS logical_id
        FROM post_publications p JOIN post_versions v ON v.publication_id=p.id
        AND (v.id=p.current_version_id OR v.state IN ('claimed','write_started','unknown')
            OR v.claim_token IS NOT NULL OR v.claimed_at IS NOT NULL)
        WHERE p.post_channel_id=? AND p.id<>? AND (CAST($hotelPath AS CHAR)=? OR $logicalPath LIKE ?)" . $lock);
    $duplicates->execute([$channelId, $row['source_publication_id'], $hotel, 'commercial-%-'.$hotel.'-v%']);
    try {
        while ($existing = $duplicates->fetch(PDO::FETCH_ASSOC)) {
            requirePost($existing['hotel'] !== $hotel && telegramMainHotelBindingLogicalId($existing['logical_id']) !== $hotel,
                'hotel_source_binding_duplicate_hotel');
        }
    } finally {
        $duplicates->closeCursor();
    }
}

final class TelegramMainHotelBindingCommitUnknown extends RuntimeException {}

function assertTelegramMainHotelRevisionAdmission(array $packet, ?TelegramMainHotelRevisionEvidence $evidence): void
{
    requirePost(array_key_exists('revision_evidence_sha256', $packet) === ($evidence !== null),
        'hotel_source_binding_revision_evidence_required');
    if ($evidence !== null) $evidence->assertPacket($packet);
}

/** Apply is callable only from the admitted publisher, which must supply its existing row guard. */
function restoreTelegramMainHotelBindingPacket(PDO $pdo, ChannelPostRegistryService $registry, array $packet,
    string $approvedDigest, callable $publicCheck, ?callable $withRowGuard = null,
    ?TelegramMainHotelCatalogueEvidence $catalogueEvidence = null, ?string &$stopReason = null, ?callable $clock = null,
    ?TelegramMainHotelRevisionEvidence $revisionEvidence = null): array
{
    $stopReason = null;
    requirePost(!$pdo->inTransaction(), 'hotel_source_binding_requires_own_transaction');
    requirePost(array_key_exists('catalogue_evidence_sha256', $packet) === ($catalogueEvidence !== null),
        'hotel_source_binding_catalogue_evidence_required');
    if ($catalogueEvidence !== null) $catalogueEvidence->assertPacket($packet);
    assertTelegramMainHotelRevisionAdmission($packet, $revisionEvidence);
    if ($withRowGuard !== null) $revisionEvidence?->assertWriteAdmitted();
    $clock ??= time(...);
    $expired = 'hotel_source_binding_evidence_expired';
    $stillFresh = static fn(): bool => $clock() < $packet['expires_at'];
    requirePost($stillFresh(), $expired);
    $apply = $withRowGuard !== null;
    $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    $results = [];
    $heldReasons = ['hotel_source_binding_changed', 'hotel_source_binding_identity_changed', 'hotel_source_binding_held',
        'hotel_source_binding_duplicate_hotel', 'hotel_source_binding_public_button_changed',
        'hotel_source_binding_public_preimage_changed', 'public_post_missing', 'public_post_invalid',
        'public_identity_changed', 'public_caption_invalid', 'public_caption_or_date_unavailable',
        'public_keyboard_unbounded', 'transfer_read_unavailable', 'transfer_target_editor_busy', 'transfer_content_editor_busy',
        'transfer_source_editor_requires_readback', 'hotel_source_binding_revision_changed',
        'hotel_source_binding_revision_evidence_changed', 'hotel_source_binding_revision_evidence_expired',
        'public_caption_link_unverified', 'public_html_encoding'];

    foreach ($packet['rows'] as $row) {
        $base = ['publication_id'=>$row['source_publication_id'], 'source_message_id'=>$row['source_message_id'],
            'hotel_id'=>$row['hotel_id'], 'request_count'=>0, 'write_attempts'=>0];
        $revision = ($row['identity_kind'] ?? null) === 'revision';
        $assertFresh = static function () use ($stillFresh, $expired, $revision, $clock, $revisionEvidence): void {
            requirePost($stillFresh(), $expired);
            if ($revision) {
                requirePost($revisionEvidence !== null, 'hotel_source_binding_revision_evidence_required');
                requirePost($clock() < $revisionEvidence->expiresAt(), 'hotel_source_binding_revision_evidence_expired');
            }
        };
        try {
            $assertFresh();
            $public = $publicCheck($row);
            $assertFresh();
            $work = static function () use ($pdo, $registry, $packet, $approvedDigest, $apply, $mysql, $row,
                $catalogueEvidence, $revisionEvidence, $assertFresh): array {
                $assertFresh();
                if (!$apply && $mysql) {
                    requirePost($pdo->exec('SET TRANSACTION READ ONLY') !== false, 'hotel_source_binding_transaction_unavailable');
                }
                requirePost($pdo->beginTransaction(), 'hotel_source_binding_transaction_unavailable');
                try {
                    $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645', true, $apply);
                    requirePost($channel && (int)$channel['id'] === 6
                        && ($channel['source_key'] ?? '') === 'tg_anytour_msk'
                        && (int)$channel['config_version'] === $packet['channel_config_version'],
                        'hotel_source_binding_channel_changed');
                    $result = restoreTelegramHotelSourceBinding($pdo, $registry, $channel, $row, $approvedDigest,
                        $apply, true, $catalogueEvidence, $revisionEvidence, $assertFresh);
                    $assertFresh();
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $error;
                }
                try {
                    if ($apply) requirePost($pdo->commit(), 'hotel_source_binding_commit_unknown');
                    else $pdo->rollBack();
                } catch (Throwable $error) {
                    if ($apply) throw new TelegramMainHotelBindingCommitUnknown('hotel_source_binding_commit_unknown', 0, $error);
                    throw $error;
                }
                return $result;
            };
            $result = $apply ? $withRowGuard($row, $work) : $work();
            $results[] = $base + $result + ['public_readback'=>$public];
        } catch (TelegramMainHotelBindingCommitUnknown $error) {
            $results[] = $base + ['state'=>'unknown', 'reason'=>$error->getMessage()];
            break;
        } catch (RuntimeException $error) {
            $reason = $error->getMessage();
            $held = in_array($reason, $heldReasons, true);
            if ($reason === $expired || ($held && !$stillFresh())) {
                $stopReason = $expired;
                break;
            }
            if (!$held) throw $error;
            $results[] = $base + ['state'=>'held', 'reason'=>$reason];
        }
    }
    return $results;
}

function telegramMainHotelBindingPacketReport(array $results, array $mids, ?string $stopReason): array
{
    return ['ok'=>$stopReason === null && !in_array('unknown', array_column($results, 'state'), true),
        'results'=>$results, 'unreached_message_ids'=>array_slice($mids, count($results))]
        + ($stopReason === null ? [] : ['stop_reason'=>$stopReason]);
}

function assertTelegramMainHotelBindingJournals(array $row): void
{
    clearstatcache(true);
    assertTransferSourceJournalClear($row['source_publication_id']);
    if (!isset($row['identity_kind'])) assertTransferSourceJournalClear($row['identity_publication_id']);
    $directory = POST_OPS.'/anytour-issue1566-historical-tg-media-'.$row['source_message_id'].'-v1';
    requirePost(!file_exists($directory) && !is_link($directory), 'hotel_source_binding_held');
}

/** Called by the existing publisher after authenticating its APPLY admission and the exact packet artifact. */
function applyAdmittedTelegramMainHotelBindingPacket(string $root, string $applicationSha, string $approvedDigest,
    string $bytes, ?string $catalogueBytes = null, ?string $approvedCatalogueDigest = null,
    ?TelegramMainHotelRevisionEvidence $revisionEvidence = null): array
{
    return runTelegramMainHotelBindingPacket($root, $applicationSha, $approvedDigest, $bytes, true,
        $catalogueBytes, $approvedCatalogueDigest, $revisionEvidence);
}

function checkTelegramMainHotelBindingPacket(string $root, string $applicationSha, string $digest, string $bytes,
    ?string $catalogueBytes = null, ?string $catalogueDigest = null, ?TelegramMainHotelRevisionEvidence $revisionEvidence = null): array
{
    return runTelegramMainHotelBindingPacket($root, $applicationSha, $digest, $bytes, false, $catalogueBytes, $catalogueDigest, $revisionEvidence);
}

/** One fresh archive window can corroborate multiple explicitly approved MIDs. */
function telegramMainBindingPublicReader(array $mids, callable $read): callable
{
    $approved = array_fill_keys($mids, true);
    $windows = [];
    return static function (string $url) use ($approved, $read, &$windows): string {
        if (preg_match('~\Ahttps://t\.me/s/anytour\?before=([1-9][0-9]{0,10})\z~D', $url, $match) !== 1) {
            requirePost(preg_match('~\Ahttps://t\.me/anytour/([1-9][0-9]{0,9})\?embed=1&mode=tme\z~D', $url, $embed) === 1
                && isset($approved[$embed[1]]), 'hotel_source_binding_public_scope_invalid');
            return $read($url);
        }
        $mid = (string)((int)$match[1] - 1);
        requirePost(isset($approved[$mid]), 'hotel_source_binding_public_scope_invalid');
        $now = hrtime(true);
        if (isset($windows[$mid]) && $now < $windows[$mid]['expires']) return $windows[$mid]['body'];
        $body = $read($url);
        requirePost(strlen($body) <= 1_000_000, 'transfer_public_body_unbounded');
        $document = new DOMDocument('1.0', 'UTF-8');
        if (!@$document->loadHTML($body, LIBXML_NONET)) return $body;
        $nodes = (new DOMXPath($document))->query('//*[@data-post]');
        $counts = [];
        foreach ($nodes as $node) {
            if (preg_match('~\Aanytour/([1-9][0-9]{0,9})\z~D', $node->getAttribute('data-post'), $post) !== 1) continue;
            if (isset($approved[$post[1]])) $counts[$post[1]] = ($counts[$post[1]] ?? 0) + 1;
        }
        foreach ($counts as $observed => $count) {
            if ($count === 1) $windows[$observed] = ['body'=>$body, 'expires'=>$now + 30_000_000_000];
        }
        return $body;
    };
}

function runTelegramMainHotelBindingPacket(string $root, string $applicationSha, string $digest, string $bytes,
    bool $apply, ?string $catalogueBytes = null, ?string $catalogueDigest = null, ?TelegramMainHotelRevisionEvidence $revisionEvidence = null): array
{
    $packet = parseTelegramMainHotelBindingPacket($bytes, $digest, $applicationSha, time());
    $hasCatalogue = array_key_exists('catalogue_evidence_sha256', $packet);
    requirePost($hasCatalogue === ($catalogueDigest !== null) && $hasCatalogue === ($catalogueBytes !== null),
        'hotel_source_binding_catalogue_evidence_required');
    $catalogueEvidence = $hasCatalogue ? parseTelegramMainHotelCatalogueEvidence($catalogueBytes, $catalogueDigest, $packet) : null;
    assertTelegramMainHotelRevisionAdmission($packet, $revisionEvidence);
    $revisionEvidence?->assertRoot($root);
    if ($apply) $revisionEvidence?->assertWriteAdmitted();
    transferRuntime($root, $applicationSha);
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/ProjectConfig.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
    } finally {
        ob_end_clean();
    }
    requirePost(ProjectConfig::projectId() === 'anytour', 'hotel_source_binding_project_changed');
    requirePost(realpath(POST_OPS) === POST_OPS && is_dir(POST_OPS), 'hotel_source_binding_operations_changed');
    $pdo = ConversationDb::connection();
    requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', 'hotel_source_binding_runtime_changed');
    // Telegram returns older posts at a before cursor. Reading newest first
    // lets the next rows reuse that window even when the packet is unordered.
    usort($packet['rows'], static fn(array $left, array $right): int =>
        (int)$right['source_message_id'] <=> (int)$left['source_message_id']);
    $mids = array_column($packet['rows'], 'source_message_id');
    $read = telegramMainBindingPublicReader($mids, __NAMESPACE__.'\\readTransferPublicUrl');
    $publicCheck = static function (array $row) use ($mids, $read): array {
        assertTelegramMainHotelBindingJournals($row);
        $public = observeTelegramSourceBindingPublic($row, $read, true, $mids);
        assertTelegramMainHotelBindingJournals($row);
        return $public;
    };
    $guard = $apply ? static function (array $row, callable $work) use ($pdo, $root, $applicationSha): array {
        $path = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
        requirePost(is_file($path) && !is_link($path), 'transfer_price_lease_unknown');
        $lease = fopen($path, 'rb');
        requirePost(is_resource($lease), 'transfer_price_lease_unavailable');
        try {
            requirePost(acquireRankedPriceLease($lease, $path, 0), 'transfer_content_editor_busy');
            transferRuntime($root, $applicationSha);
            $operation = 'anytour-issue1566-historical-tg-media-'.$row['source_message_id'].'-v1';
            $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
            $lock->execute([$operation]);
            $acquired = transferTargetLockAcquired($lock->fetchColumn());
            $lock->closeCursor();
            requirePost($acquired, 'transfer_target_editor_busy');
            $uncertain = false;
            try {
                assertTelegramMainHotelBindingJournals($row);
                return $work();
            } catch (TelegramMainHotelBindingCommitUnknown $error) {
                $uncertain = true;
                throw $error;
            } finally {
                // A connection loss can also make release inconclusive. A known
                // result from the transaction remains in its native observation.
                if (!$uncertain && !$pdo->inTransaction()) {
                    try {
                        $unlock = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                        $unlock->execute([$operation]);
                        $released = $unlock->fetchColumn();
                        $unlock->closeCursor();
                        requirePost($released === 1 || $released === '1', 'hotel_source_binding_lock_release_unknown');
                    } catch (Throwable $error) {
                        throw new TelegramMainHotelBindingCommitUnknown('hotel_source_binding_lock_release_unknown', 0, $error);
                    }
                }
            }
        } finally {
            fclose($lease);
        }
    } : null;
    $stopReason = null;
    $results = restoreTelegramMainHotelBindingPacket($pdo, new ChannelPostRegistryService($pdo),
        $packet, $digest, $publicCheck, $guard, $catalogueEvidence, $stopReason, revisionEvidence: $revisionEvidence);
    return telegramMainHotelBindingPacketReport($results, $mids, $stopReason) + [
        'operation'=>TELEGRAM_MAIN_BINDING_OPERATION, 'mode'=>$apply ? 'registry_only' : 'read_only',
        'application_sha'=>$applicationSha, 'evidence_sha256'=>$digest, 'provider_write_attempts'=>0];
}
