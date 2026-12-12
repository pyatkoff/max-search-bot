<?php
declare(strict_types=1);

namespace AnyTour\ExistingPostBatch;

use AnyTourRankedHotelTransfer46;
use AnyTourPublisherLegacyPhotoWave;
use AnyTourPublisherHotelButtonWave;
use ChannelPostApiTransport;
use ChannelPostButtonTransport;
use ChannelPostEntryService;
use ChannelPostIncomingAdapter;
use ChannelPostRegistryService;
use ConversationDb;
use DOMDocument;
use DOMXPath;
use DateTimeImmutable;
use PDO;
use ProjectConfig;
use PromotedHotelPriceWriter;
use RuntimeException;
use Throwable;
require_once __DIR__ . '/../config/anytour_ranked_transfer_scope_20261123.php';
require_once __DIR__ . '/../config/AnyTourPublisherLegacyPhotoWave.php';
require_once __DIR__ . '/../config/AnyTourPublisherHotelButtonWave.php';

const POST_OPS = '/var/www/anytoour/data/channel-post-operations';

function requirePost(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

const SOURCE_BINDING_DIAGNOSTIC_STAGES = [
    'evidence', 'runtime', 'bootstrap', 'project', 'operations', 'journal',
    'public', 'database', 'channel', 'transaction', 'rows',
];
const SOURCE_BINDING_DIAGNOSTIC_MIDS = ['11', '13', '21', '23'];
const SOURCE_BINDING_DIAGNOSTIC_REASONS = [
    'hotel_source_binding_changed',
    'hotel_source_binding_channel_changed',
    'hotel_source_binding_evidence_changed',
    'hotel_source_binding_held',
    'hotel_source_binding_operations_changed',
    'hotel_source_binding_plan_invalid',
    'hotel_source_binding_project_changed',
    'hotel_source_binding_public_button_changed',
    'hotel_source_binding_public_preimage_changed',
    'hotel_source_binding_public_scope_invalid',
    'hotel_source_binding_requires_own_transaction',
    'hotel_source_binding_runtime_changed',
    'public_caption_invalid',
    'public_caption_or_date_unavailable',
    'public_identity_changed',
    'public_keyboard_unbounded',
    'public_post_invalid',
    'public_post_missing',
    'transfer_caption_invalid',
    'transfer_installed_application_changed',
    'transfer_public_body_unbounded',
    'transfer_public_scope_invalid',
    'transfer_read_scope_invalid',
    'transfer_read_unavailable',
    'transfer_runtime_identity_changed',
    'transfer_source_editor_requires_readback',
];

final class SourceBindingDiagnosticException extends RuntimeException
{
    public function __construct(
        public readonly string $diagnosticStage,
        public readonly ?string $diagnosticMid,
        public readonly string $diagnosticReason,
        Throwable $previous,
    ) {
        parent::__construct('telegram_hotel_source_binding_diagnostic', 0, $previous);
    }
}

/** Run one fixed read-only phase without exposing an underlying exception. */
function sourceBindingDiagnosticStage(string $stage, ?string $mid, callable $work)
{
    requirePost(in_array($stage, SOURCE_BINDING_DIAGNOSTIC_STAGES, true)
        && ($mid === null || in_array($mid, SOURCE_BINDING_DIAGNOSTIC_MIDS, true)),
        'hotel_source_binding_diagnostic_scope_invalid');
    try {
        return $work();
    } catch (Throwable $error) {
        $reason = transferReason($error);
        if (!in_array($reason, SOURCE_BINDING_DIAGNOSTIC_REASONS, true)) {
            $reason = 'transfer_verification_failed';
        }
        throw new SourceBindingDiagnosticException($stage, $mid, $reason, $error);
    }
}

/** Return only the fixed phase, optional approved MID and fixed reason code. */
function sourceBindingDiagnosticFailure(Throwable $error): array
{
    if (!$error instanceof SourceBindingDiagnosticException) {
        return ['stage'=>'unclassified', 'reason'=>'transfer_verification_failed'];
    }
    $failure = ['stage'=>$error->diagnosticStage, 'reason'=>$error->diagnosticReason];
    if ($error->diagnosticMid !== null) $failure['source_message_id'] = $error->diagnosticMid;
    return $failure;
}

function publicHotelPost(array $row): array
{
    if ($row['platform'] === 'max') {
        return ['text' => PromotedHotelPriceWriter::maxPublicCaption(
            PromotedHotelPriceWriter::publicBytes($row['url']), $row['url']
        )];
    }
    $raw = PromotedHotelPriceWriter::publicBytes('https://t.me/s/anytour/'.$row['mid']);
    $dom = new DOMDocument();
    requirePost(@$dom->loadHTML('<?xml encoding="UTF-8">'.$raw, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'telegram_public_html');
    $xpath = new DOMXPath($dom);
    $posts = $xpath->query('//*[@data-post="anytour/'.$row['mid'].'"]');
    requirePost($posts->length === 1, 'telegram_public_identity');
    $node = $posts->item(0);
    $texts = $xpath->query('.//*[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_text ")]', $node);
    requirePost($texts->length === 1, 'telegram_public_text');
    $inner = '';
    foreach ($texts->item(0)->childNodes as $child) {
        $inner .= $dom->saveHTML($child);
    }
    $buttons = [];
    foreach ($xpath->query('.//a[contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_inline_button ")]', $node) as $button) {
        $buttons[] = ['text' => trim($button->textContent), 'url' => $button->getAttribute('href')];
    }
    return ['text' => html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i', "\n", $inner)), ENT_QUOTES | ENT_HTML5, 'UTF-8'), 'buttons' => $buttons];
}

function postPhotoIds(array $snapshot, string $platform): array
{
    $photos = [];
    $key = $platform === 'max' ? 'photo_id' : 'file_unique_id';
    foreach ($snapshot['attachments'] ?? [] as $item) {
        $value = $item[$key] ?? null;
        requirePost(($item['provider'] ?? '') === $platform && ($item['type'] ?? '') === 'image' && is_string($value) && $value !== '', 'existing_photo_unverified');
        $photos[] = $value;
    }
    requirePost($photos !== [], 'existing_photo_missing');
    return $photos;
}

function readHotelMax(string $mid, string $channel): array
{
    $response = ChannelPostApiTransport::buttonRequest('max', 'GET', '/messages/'.$mid, [], null);
    $message = $response['data'] ?? [];
    requirePost($response['http'] === 200 && !$response['transport_error'] && ($message['body']['mid'] ?? '') === $mid
        && (string)($message['recipient']['chat_id'] ?? '') === $channel && ($message['recipient']['chat_type'] ?? '') === 'channel', 'max_native_identity');
    $post = ChannelPostIncomingAdapter::maxSnapshot($message);
    requirePost(is_array($post), 'max_native_snapshot');
    return $post;
}

function editHotelExisting(PDO $pdo, ChannelPostRegistryService $registry, array $row): array
{
    $platform = $row['platform'];
    $mid = $row['mid'];
    $channel = $platform === 'max' ? '-68765999669267' : '-1001845835645';
    $channelRow = $platform === 'max' ? 4 : 6;
    $q = $pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id = ? AND external_message_id = ?');
    $q->execute([$channelRow, $mid]);
    $versions = $q->fetchAll(PDO::FETCH_COLUMN);
    requirePost(count($versions) === 1, 'expected_exactly_one_registered_publication');
    $id = (int)$versions[0];
    requirePost(!isset($row['post']) || (string)$id === $row['post'], 'publication_id_changed');
    $post = $registry->publication($id);
    requirePost(is_array($post) && $post['state'] === 'sent' && $post['project_key'] === 'anytour' && $post['platform'] === $platform
        && $post['channel_id'] === $channel && (int)$post['channel']['id'] === $channelRow
        && $post['snapshot']['post_url'] === $row['url'], 'expected_live_publication');
    $prior = $post['snapshot'];
    $journal = POST_OPS.'/issue-1566-edit-existing-'.$id.'.jsonl';
    $catalog = $prior['metadata']['hotel_catalog_id'] ?? null;
    requirePost($catalog === null || (int)$catalog === $row['hotel'], 'catalogue_id_conflict');
    $q = $pdo->prepare("SELECT COUNT(*) FROM post_versions WHERE publication_id=? AND
        (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)");
    $q->execute([$id]);
    requirePost((int)$q->fetchColumn() === 0, 'publication_has_active_writer');
    $q->closeCursor();

    $button = ChannelPostButtonTransport::buttonUrl($post);
    $buttonText = ChannelPostButtonTransport::buttonLabel($post);
    $context = ChannelPostEntryService::resolve($platform, $post['start_payload']);
    requirePost($button !== '' && $buttonText !== '' && (int)($context['publication_id'] ?? 0) === $id
        && (string)($context['external_message_id'] ?? '') === $mid, 'button_context_not_exact');
    requirePost(!isset($row['button_sha']) || hash_equals($row['button_sha'], hash('sha256', $button)), 'button_changed_since_archive');
    $physical = postPhotoIds($prior, $platform);
    requirePost(!is_link($journal), 'post_journal_unavailable');
    if ($prior['text'] === $row['next'] && (int)$catalog === $row['hotel']
        && is_file($journal) && str_contains((string)file_get_contents($journal, false, null, 0, 8192), '"state":"public_verified"')) {
        return ['ok'=>true, 'platform'=>$platform, 'hotel_id'=>$row['hotel'], 'publication_id'=>$id,
            'mid'=>$mid, 'url'=>$row['url'], 'state'=>'already_verified', 'caption_and_button_verified'=>true];
    }
    $public = publicHotelPost($row);
    $expectedButtons = [['text' => $buttonText, 'url' => $button]];
    if ($platform === 'max') {
        $native = readHotelMax($mid, $channel);
        requirePost($native['post_url'] === $row['url'] && $native['text'] === $public['text']
            && postPhotoIds($native, $platform) === $physical
            && ChannelPostIncomingAdapter::containsOnlyButton($native, $button, $buttonText), 'provider_post_or_photo_changed');
    } else {
        // An older registry snapshot may predate the confirmed button edit.
        $liveButton = $public['buttons'][0] ?? null;
        requirePost(count($public['buttons']) === 1 && is_array($liveButton) && $liveButton['url'] === $button
            && $liveButton['text'] !== '', 'telegram_public_button_changed');
        $buttonText = $liveButton['text'];
        $expectedButtons = [$liveButton];
    }

    $base = ['platform' => $platform, 'hotel_id' => $row['hotel'], 'publication_id' => $id, 'mid' => $mid, 'url' => $row['url']];
    if ($public['text'] === $row['next'] && $prior['text'] === $row['next'] && (int)$catalog === $row['hotel']) {
        return $base + ['ok' => true, 'state' => 'already_verified', 'caption_and_button_verified' => true];
    }
    requirePost(hash_equals($row['old_caption_sha256'], hash('sha256', $public['text']))
        && $prior['text'] === $public['text'], 'pinned_caption_changed');
    $verifyChannel = $post['channel'];
    if ($platform === 'max') {
        $verifyChannel['expected_public_url'] = 'https://max.ru/anytour';
    }
    requirePost(((new ChannelPostButtonTransport())->verifyChannel($verifyChannel)['state'] ?? '') === 'ready', 'channel_edit_rights_unavailable');
    requirePost($registry->publication($id) === $post, 'publication_changed_before_write');
    $q->execute([$id]);
    requirePost((int)$q->fetchColumn() === 0, 'publication_claim_changed_before_write');
    $q->closeCursor();

    requirePost(realpath(POST_OPS) === POST_OPS && !is_link($journal), 'post_journal_unavailable');
    $record = @fopen($journal, 'c+b');
    requirePost(is_resource($record), 'post_journal_unavailable');
    try {
        requirePost(flock($record, LOCK_EX | LOCK_NB), 'post_editor_busy');
        requirePost(fstat($record)['size'] === 0 && $registry->publication($id) === $post, 'previous_edit_needs_readback');
        $write = static function (string $state) use ($record): void {
            $line = json_encode(['state'=>$state,'at'=>gmdate(DATE_ATOM)], JSON_THROW_ON_ERROR).PHP_EOL;
            requirePost(fwrite($record, $line) === strlen($line) && fflush($record), 'post_journal_write_failed');
        };
        $write('provider_edit_started');
        $payload = $platform === 'max'
            ? ['text' => htmlspecialchars($row['next'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'format'=>'html']
            : ['caption'=>$row['next'], 'caption_entities'=>[], 'reply_markup'=>['inline_keyboard'=>[$expectedButtons]]];
        $at = (int)floor(microtime(true)*1000);
        $response = ChannelPostApiTransport::captionRequest($platform, $channel, $mid, $payload);
        if ($platform === 'max') {
            $after = readHotelMax($mid, $channel);
        } else {
            $message = $response['data']['result'] ?? [];
            requirePost($response['http'] === 200 && !$response['transport_error'] && ($response['data']['ok'] ?? false) === true
                && (string)($message['chat']['id'] ?? '') === $channel && (string)($message['message_id'] ?? '') === $mid
                && ($message['chat']['username'] ?? '') === 'anytour' && (int)($message['edit_date'] ?? 0) > 0, 'telegram_edit_response_unconfirmed');
            $at = (int)$message['edit_date']*1000;
            $after = ChannelPostIncomingAdapter::telegramSnapshot($message);
        }
        requirePost(is_array($after) && $after['post_url'] === $row['url'] && $after['text'] === $row['next']
            && postPhotoIds($after, $platform) === $physical && ChannelPostIncomingAdapter::containsOnlyButton($after, $button, $buttonText), 'provider_readback_unconfirmed');
        $after['metadata'] = array_replace($prior['metadata'], $after['metadata'], [
            'hotel_catalog_id'=>$row['hotel'], 'source_event_id'=>'issue-1566-existing:'.$id.':'.$at,
            'observation_kind'=>'authorized_admin_content_edit', 'source_revision_ms'=>(string)$at,
        ]);
        unset($after['metadata']['source_sequence'], $after['metadata']['source_sequence_scope']);
        $after['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($after, '', $post['channel']['bot_url']);
        $saved = $registry->registerPublication('anytour', $platform, $post['bot_key'], $channel, $mid, $after);
        requirePost(is_array($saved) && (int)$saved['publication_id'] === $id && $saved['start_payload'] === $post['start_payload']
            && $saved['snapshot']['text'] === $row['next'], 'registry_readback_unconfirmed');
        if ($saved['state'] !== 'sent') {
            requirePost($saved['state'] === 'pending' && $registry->confirmObservedButton($id, (int)$saved['version_id'], [
                'verified'=>true, 'button_verified'=>true, 'content_preserved'=>true, 'write_attempts'=>0,
            ]), 'registry_button_confirmation_failed');
        }
        $write('provider_and_registry_verified');
        for ($read = 0; $read < 3; ++$read) {
            if ($read > 0) { sleep(2); }
            try {
                $seen = publicHotelPost($row);
                if ($seen['text'] === $row['next'] && ($platform === 'max' || $seen['buttons'] === $expectedButtons)) {
                    $write('public_verified');
                    return $base + ['ok' => true, 'state' => 'edited_verified', 'caption_and_button_verified' => true];
                }
            } catch (Throwable $error) {
                // The provider edit was already verified. Repeat only the public read.
            }
        }
        return $base + ['ok'=>false, 'state'=>'edited_public_read_pending'];
    } finally {
        fclose($record);
    }
}

function validHotelEditPlan(array $row): bool
{
    if (!is_int($row['hotel'] ?? null) || $row['hotel'] <= 0
        || !is_string($row['mid'] ?? null) || !is_string($row['url'] ?? null)
        || !preg_match('/\A[a-f0-9]{64}\z/D', $row['old_caption_sha256'] ?? '')
        || !is_string($row['next'] ?? null) || trim($row['next']) !== $row['next']
        || !mb_check_encoding($row['next'], 'UTF-8')
        || strlen(mb_convert_encoding($row['next'], 'UTF-16LE', 'UTF-8')) > 2048) {
        return false;
    }
    if ($row['platform'] === 'telegram') {
        return preg_match('/\A[1-9][0-9]{0,9}\z/D', $row['mid']) === 1
            && $row['url'] === 'https://t.me/anytour/'.$row['mid'];
    }
    if ($row['platform'] !== 'max' || !preg_match('/\Amid\.ffffc1752b045fed([a-f0-9]{16})\z/D', $row['mid'], $mid)
        || !preg_match('/\A[1-9][0-9]*\z/D', $row['post'] ?? '')
        || !preg_match('/\A[a-f0-9]{64}\z/D', $row['button_sha'] ?? '')) {
        return false;
    }
    return $row['url'] === 'https://max.ru/anytour/'.rtrim(strtr(base64_encode(hex2bin($mid[1])), '+/', '-_'), '=');
}

/** Runs from the existing MAX channel worker. At most one verified content edit per tick. */
function tick(string $root): array
{
    if (PHP_SAPI !== 'cli' || ProjectConfig::projectId() !== 'anytour') {
        return [];
    }
    require_once $root.'/services/ChannelPostEntryService.php';
    require_once $root.'/services/ChannelPostButtonTransport.php';
    require_once $root.'/services/PromotedHotelPriceWriter.php';
    require_once $root.'/integrations/ChannelPostIncomingAdapter.php';
    require_once $root.'/integrations/ChannelPostApiTransport.php';

    $file = $root.'/config/anytour_existing_post_batch.json';
    $raw = @file_get_contents($file, false, null, 0, 64001);
    requirePost(is_string($raw) && strlen($raw) <= 64000, 'invalid_post_batch_file');
    $batch = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
    requirePost(is_array($batch) && array_is_list($batch) && count($batch) <= 20, 'invalid_post_batch_size');
    $seen = [];
    foreach ($batch as $row) {
        requirePost(is_array($row) && validHotelEditPlan($row) && !isset($seen[$row['platform'].':'.$row['mid']]), 'invalid_post_batch_row');
        $seen[$row['platform'].':'.$row['mid']] = true;
    }
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $results = [];
    $previousUmask = umask(0077);
    try {
        foreach ($batch as $row) {
            try {
                $status = editHotelExisting($pdo, $registry, $row);
            } catch (Throwable $error) {
                $message = $error->getMessage();
                $status = ['ok'=>false, 'platform'=>$row['platform'], 'hotel_id'=>$row['hotel'], 'url'=>$row['url'],
                    'error'=>preg_match('/\A[a-z0-9_]{3,70}\z/D', $message) ? $message : 'verification_failed'];
            }
            $results[] = $status;
            if (in_array($status['state'] ?? '', ['edited_verified','edited_public_read_pending'], true)) {
                break;
            }
        }
    } finally {
        umask($previousUmask);
    }
    return $results;
}


/**
 * Explicit operator transfer, isolated from tick() and its automatic caption batch.
 * The manifest is review data. Only a separately approved --apply-transfer invocation
 * may reserve identities, write the once-only journal, or reach the media transport.
 */
const TRANSFER_OPERATION = 'anytour_hotel_transfer_four_20261123';
const TRANSFER_PLAN_FILE = 'config/anytour_existing_post_transfer_four_20261123.json';
const TRANSFER_MONITOR_URL = 'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php?tourvisorHotelIds%5B%5D=17595&tourvisorHotelIds%5B%5D=358&tourvisorHotelIds%5B%5D=393&tourvisorHotelIds%5B%5D=1260&departureId=1&dateFrom=2026-11-24&dateTo=2027-10-31';
const TRANSFER_PAIRS = [
    17595 => ['source'=>'455','source_publication'=>1003,'target'=>'862','date'=>1726731731],
    358 => ['source'=>'65','source_publication'=>211,'target'=>'328','date'=>1705145228],
    393 => ['source'=>'85','source_publication'=>247,'target'=>'1083','date'=>1745392994],
    1260 => ['source'=>'548','source_publication'=>1220,'target'=>'288','date'=>1703918786],
];

const NEXT_TRANSFER_OPERATION = 'anytour_hotel_transfer_next_20261123';
const REMAINING_TRANSFER_OPERATION = 'anytour_hotel_transfer_remaining_20261123';
const ORIGINAL_NEXT_TRANSFER_RUN = '45235830990';
const ORIGINAL_NEXT_TRANSFER_APP = 'bb7d0bde64092cbd24a69084e651ff44336ba8b5';
const NEXT_TRANSFER_PLAN_FILE = 'config/anytour_existing_post_transfer_next_20261123.json';
const NEXT_TRANSFER_PAIRS = [
    800 => ['source'=>'219','source_publication'=>535,'target'=>'1588','date'=>1781855273],
    408 => ['source'=>'120','source_publication'=>323,'target'=>'997','date'=>1737725306],
    466 => ['source'=>'473','source_publication'=>1047,'target'=>'1101','date'=>1747735272],
];

function transferRankedProfile(string $digest): array
{
    return AnyTourRankedHotelTransfer46::profile($digest) ?? throw new RuntimeException('transfer_ranked_plan_unknown');
}

function transferProfilePairs(bool|string $next): array
{
    if (is_string($next)) return transferRankedProfile($next)['pairs'];
    return $next ? NEXT_TRANSFER_PAIRS : TRANSFER_PAIRS;
}

function transferProfileOperation(bool|string $next): string
{
    if (is_string($next)) return transferRankedProfile($next)['operation'];
    return $next ? NEXT_TRANSFER_OPERATION : TRANSFER_OPERATION;
}

function transferProfileFile(bool|string $next): string
{
    if (is_string($next)) return transferRankedProfile($next)['path'];
    return $next ? NEXT_TRANSFER_PLAN_FILE : TRANSFER_PLAN_FILE;
}

function transferRankedOfferScope(array $rows): void
{
    require_once dirname(__DIR__) . '/hotel-posts-telegram-main19.php';
    $feed = anytourTelegramFeedOfferUrls(anytourTelegramFeedRead());
    requirePost($feed !== [], 'transfer_ranked_feed_unavailable');
    $routes = anytourTelegramFeedDestinationPosts($feed);
    $used = array_fill_keys(array_merge(array_values($routes), [
        'https://t.me/anytour/1780', 'https://t.me/anytour/1760',
    ]), true);
    foreach ($rows as $row) {
        $offer = 'tg_' . $row['hotel_id'];
        $source = 'https://t.me/any_toour/' . $row['source_message_id'];
        $target = 'https://t.me/anytour/' . $row['target_message_id'];
        requirePost(($feed[$offer] ?? null) === $source && ($routes[$offer] ?? null) === $source,
            'transfer_ranked_source_offer_changed');
        requirePost(!isset($used[$target]), 'transfer_ranked_target_in_use');
    }
}

function transferCaptionOmitsMonitorPrice(string $caption): bool
{
    return preg_match('/₽|💰\s*От\s+\d|Цена найдена мониторингом/iu', $caption) === 0;
}

function transferRegistryRow(array $row): array
{
    unset($row['price_template'], $row['source_photo_marker_sha256']);
    // Match the registry's field order without hiding extra or missing keys.
    $keys = array_fill_keys(AnyTourRankedHotelTransfer46::REGISTRY_FIELDS, null);
    return array_replace(array_intersect_key($keys, $row), $row);
}

/** Pure decoding: no runtime bootstrap, reservation, HTTP, or journal creation. */
function transferPlanFromBytes(string $raw, string $approvedDigest, bool|string $next = false): array
{
    $pairs = transferProfilePairs($next);
    $operation = transferProfileOperation($next);
    requirePost(strlen($raw) <= 64000 && preg_match('/\A[a-f0-9]{64}\z/D', $approvedDigest) === 1
        && hash_equals($approvedDigest, hash('sha256', $raw)), 'transfer_approved_plan_changed');
    $plan = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    requirePost(is_array($plan) && array_keys($plan) === ['schema','operation','execution','native_preflight',
        'monitor_source_url','price_policy','rows']
        && $plan['schema'] === 1 && $plan['operation'] === $operation
        && $plan['execution'] === 'explicit_owner_apply_only'
        && $plan['monitor_source_url'] === ($next ? null : TRANSFER_MONITOR_URL)
        && $plan['price_policy'] === ($next ? 'omit_previous_price_keep_hotel_calculation_button'
            : 'fresh_saved_export_must_render_identical_approved_caption')
        && is_array($plan['rows']) && array_is_list($plan['rows'])
        && array_column($plan['rows'], 'hotel_id') === array_keys($pairs), 'transfer_plan_scope_invalid');
    $proof = $plan['native_preflight'];
    if (is_string($next)) {
        $approvedProof = transferRankedProfile($next)['native_preflight'];
        requirePost(hash_equals($next, $approvedDigest) && $proof === $approvedProof,
            'transfer_ranked_native_proof_changed');
    } elseif ($next) {
        // The read ran while an unrelated release was deploying. Pin both identities.
        requirePost($proof === [
            'run_id' => '45156882185',
            'run_attempt' => 1,
            'artifact_id' => 14808682666,
            'artifact_zip_sha256' => '5b68a4cf346f4cf07214dc7f12b2eefbf3a03c8a91300fc39cc71c53a2854b82',
            'registry_sha256' => '998403be4281b5ec5deaddbdabcba0119b8882e9d97ced1a6d6c95db6ce7bc62',
            'checkpoint_sha256' => 'bbdf76f114a97a1796be46fd1b68e494156689787fec7e2e0e4f265ebf6b6dfc',
            'repository_sha' => 'f2894cdf9a14031d53ee8622934364c35dab5730',
            'application_sha' => 'f773b4d5a88e4a3d2a08031b01c34f061d00608a',
        ], 'transfer_native_preflight_changed');
    } else {
        requirePost(is_array($proof) && ($proof['run_id'] ?? '') === '45088999012'
            && ($proof['run_attempt'] ?? 0) === 1 && ($proof['artifact_id'] ?? 0) === 14780019122
            && ($proof['artifact_zip_sha256'] ?? '') === '1eafbbb2500ef340ada373384db98ee5743e48da40256891e3e25e473e60f0a3'
            && ($proof['registry_sha256'] ?? '') === 'c8379052d1c669aeae4aa960267caca92e7d621d2e88294bfcfcdbcc4100f70c'
            && ($proof['checkpoint_sha256'] ?? '') === '85f3ce09285f3f0e3c98b93ab295dfe3daf58946166baf2c2e79e09dd3feef0a'
            && ($proof['repository_sha'] ?? '') === '847bd25bee0d5dc3e7b418fe897805607233f7f0'
            && ($proof['application_sha'] ?? '') === $proof['repository_sha'], 'transfer_native_preflight_changed');
    }
    $keys = ['hotel_id','source_message_id','source_publication_id','source_version_id','source_content_hash',
        'source_caption_sha256','source_file_id_sha256','source_file_unique_id_sha256','target_message_id',
        'target_published_unixtime','target_caption_sha256','target_photo_marker_sha256','target_config_version',
        'next_caption','next_caption_sha256','button_text','bot_url','price_template','price_record_id',
        'source_photo_marker_sha256'];
    sort($keys);
    foreach ($plan['rows'] as $row) {
        requirePost(is_array($row), 'transfer_plan_row_invalid');
        $actual = array_keys($row); sort($actual);
        $pair = $pairs[$row['hotel_id']];
        requirePost($actual === $keys && $row['source_message_id'] === $pair['source']
            && $row['source_publication_id'] === $pair['source_publication']
            && is_int($row['source_version_id']) && $row['source_version_id'] > 0
            && $row['target_message_id'] === $pair['target'] && $row['target_published_unixtime'] === $pair['date']
            && $row['target_config_version'] === 2 && $row['bot_url'] === 'https://t.me/anyru_bot'
            && $row['button_text'] === '✈️ Рассчитать на мои даты', 'transfer_plan_row_identity');
        foreach (['source_content_hash','source_caption_sha256','source_file_id_sha256','source_file_unique_id_sha256',
            'target_caption_sha256','target_photo_marker_sha256','next_caption_sha256',
            'source_photo_marker_sha256'] as $field) {
            requirePost(is_string($row[$field]) && preg_match('/\A[a-f0-9]{64}\z/D', $row[$field]) === 1,
                'transfer_plan_digest_invalid');
        }
        requirePost(is_string($row['next_caption']) && $row['next_caption'] !== ''
            && mb_check_encoding($row['next_caption'], 'UTF-8')
            && strlen(mb_convert_encoding($row['next_caption'], 'UTF-16LE', 'UTF-8')) <= 2048
            && hash_equals($row['next_caption_sha256'], hash('sha256', $row['next_caption']))
            && is_string($row['price_template']) && mb_check_encoding($row['price_template'], 'UTF-8')
            && strlen($row['price_template']) <= 8000, 'transfer_caption_invalid');
        requirePost($next
            ? $row['price_record_id'] === null && $row['price_template'] === '' && transferCaptionOmitsMonitorPrice($row['next_caption'])
            : is_string($row['price_record_id']) && preg_match('/\A[a-f0-9]{64}\z/D', $row['price_record_id']) === 1,
            'transfer_price_policy_invalid');
    }
    return $plan;
}

function transferPublicAllowed(string $channel, string $message, bool|string $next = false): bool
{
    $pairs = transferProfilePairs($next);
    $allowed = $channel === 'anytour' ? array_column($pairs, 'target')
        : ($channel === 'any_toour' ? array_column($pairs, 'source') : []);
    return in_array($message, $allowed, true);
}

/** Only fixed public posts and, for the original batch, the saved monitor export. */
function transferReadBytes(string $url, bool|string $next = false): string
{
    $allowed = $next ? [] : [TRANSFER_MONITOR_URL];
    if ($url === 'https://t.me/s/anytour' && transferApprovedRankedIndex($next) !== null) $allowed[] = $url;
    foreach ((transferProfilePairs($next)) as $pair) {
        $allowed[] = 'https://t.me/anytour/'.$pair['target'].'?embed=1&mode=tme';
        $allowed[] = 'https://t.me/s/anytour?before='.((int)$pair['target']+1);
        $allowed[] = 'https://t.me/any_toour/'.$pair['source'].'?embed=1&mode=tme';
    }
    requirePost(in_array($url, $allowed, true), 'transfer_read_scope_invalid');
    return readTransferPublicUrl($url);
}

function readTransferPublicUrl(string $url): string
{
    $body = '';
    $curl = curl_init($url);
    requirePost($curl !== false, 'transfer_read_unavailable');
    curl_setopt_array($curl, [
        CURLOPT_FOLLOWLOCATION=>false, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>18, CURLOPT_USERAGENT=>'Mozilla/5.0',
        CURLOPT_WRITEFUNCTION=>static function ($unused, string $part) use (&$body): int {
            if (strlen($body) + strlen($part) > 1_000_000) return 0;
            $body .= $part; return strlen($part);
        },
    ]);
    $ok = curl_exec($curl) !== false && curl_errno($curl) === 0;
    $status = (int)curl_getinfo($curl, CURLINFO_HTTP_CODE);
    curl_close($curl);
    if ($ok && str_starts_with($url, 'https://t.me/') && !str_starts_with($url, 'https://t.me/s/')
        && in_array($status, [404, 410], true)) {
        throw new RuntimeException('public_post_missing');
    }
    requirePost($ok && $status === 200, 'transfer_read_unavailable');
    return $body;
}

function transferPublic(string $channel, string $message, bool|string $next = false): array
{
    requirePost(transferPublicAllowed($channel, $message, $next), 'transfer_public_scope_invalid');
    return parseTransferPublic(transferReadBytes('https://t.me/'.$channel.'/'.$message.'?embed=1&mode=tme', $next),
        $channel, $message, $next);
}

function parseTransferPublic(string $body, string $channel, string $message, bool|string $next = false): array
{
    requirePost(transferPublicAllowed($channel, $message, $next), 'transfer_public_scope_invalid');
    return parseTransferPublicWidget($body, $channel, $message);
}

function parseTransferPublicWidget(string $body, string $channel, string $message, bool $inspectPlainText = false,
    bool $embedded = false, bool $inspectVideo = false): array
{
    requirePost(strlen($body) <= 1_000_000, 'transfer_public_body_unbounded');
    $url = 'https://t.me/' . $channel . '/' . $message;
    $doc = new DOMDocument('1.0', 'UTF-8');
    $prior = libxml_use_internal_errors(true);
    try { $loaded = $doc->loadHTML($body, LIBXML_NONET); }
    finally { libxml_clear_errors(); libxml_use_internal_errors($prior); }
    requirePost($loaded, 'public_post_invalid');
    $xp = new DOMXPath($doc);
    $nodes = $xp->query('//*[@data-post="' . $channel . '/' . $message . '"]');
    requirePost($nodes && $nodes->length === 1, 'public_identity_changed');
    $node = $nodes->item(0);
    $cls = static fn(string $c): string => 'contains(concat(" ",normalize-space(@class)," ")," ' . $c . ' ")';
    $text = $xp->query('.//*[' . $cls('tgme_widget_message_text') . ']', $node);
    $photos = $xp->query('.//*[' . $cls('tgme_widget_message_photo_wrap') . ']', $node);
    $dates = $xp->query('.//time[@datetime]', $node);
    $other = $xp->query('.//video|.//audio|.//*[' . $cls('tgme_widget_message_video_thumb')
        . ' or ' . $cls('tgme_widget_message_roundvideo') . ' or ' . $cls('tgme_widget_message_grouped') . ']', $node);
    requirePost($text && $photos && $dates && $other && $text->length === 1 && $dates->length === 1,
        'public_caption_or_date_unavailable');
    $html = '';
    foreach ($text->item(0)->childNodes as $child) $html .= $doc->saveHTML($child);
    $caption = html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    requirePost($caption !== '' && mb_check_encoding($caption, 'UTF-8') && mb_strlen($caption, 'UTF-8') <= 12000,
        'public_caption_invalid');
    $single = $photos->length === 1 && $other->length === 0;
    $photo = $single ? $photos->item(0) : null;
    $marker = $photo ? trim($photo->getAttribute('class')) : '';
    $photoUrl = '';
    if ($photo && $photo->getAttribute('href') === $url
        && preg_match('/(?:^|\s)[0-9]{5,}(?:_[0-9]+)?(?:\s|$)/D', $marker) === 1
        && preg_match('~background-image:\s*url\([\'"]?(https://[^\'")]+)[\'"]?\)~', $photo->getAttribute('style'), $match) === 1) {
        $parsed = parse_url($match[1]);
        if (is_array($parsed) && ($parsed['scheme'] ?? '') === 'https'
            && preg_match('/\A(?:[a-z0-9-]+\.)*(?:cdn-telegram\.org|telegram-cdn\.org|telesco\.pe)\z/D', $parsed['host'] ?? '') === 1
            && !isset($parsed['user']) && !isset($parsed['pass']) && !isset($parsed['port'])) $photoUrl = $match[1];
    }
    $buttons = [];
    $links = $xp->query('.//a[' . $cls('tgme_widget_message_inline_button') . ']', $node);
    requirePost($links && $links->length <= 20, 'public_keyboard_unbounded');
    foreach ($links as $link) {
        $href = $link->getAttribute('href');
        $buttons[] = ['text' => trim($link->textContent),
            'hotel_url' => preg_match('~\Ahttps://t\.me/anyru_bot\?start=p_[A-Za-z0-9_-]{8,60}\z~D', $href) === 1 ? $href : null,
            'url_sha256' => hash('sha256', $href)];
    }
    return ['url' => $url, 'caption' => $caption, 'caption_sha256' => hash('sha256', $caption),
        'html_sha256' => hash('sha256', $body), 'caption_markup_sha256' => hash('sha256', $html), 'published_at' => $dates->item(0)->getAttribute('datetime'),
        'published_unixtime' => (new DateTimeImmutable($dates->item(0)->getAttribute('datetime')))->getTimestamp(),
        'single_photo' => $single && $photoUrl !== '', 'photo_url' => $photoUrl,
        'photo_marker_sha256' => $marker !== '' ? hash('sha256', $marker) : null, 'buttons' => $buttons]
        + ($inspectPlainText ? ['plain_text_layout'=>transferPlainTextLayout($xp, $node, $text->item(0), $message, $embedded)] : [])
        + ($inspectVideo ? transferVideoWidgetEvidence($xp, $node, $text->item(0), $url) : []);
}

/** Identify a single ordinary clip without fetching or exposing its media URL. */
function transferVideoWidgetEvidence(DOMXPath $xp, \DOMElement $node, \DOMElement $caption, string $url): array
{
    $reason = 'transfer_target_public_changed';
    $cls = static fn(string $class): string => 'contains(concat(" ",normalize-space(@class)," ")," '.$class.' ")';
    foreach ($xp->query('ancestor-or-self::*|.//*', $node) as $element) {
        requirePost(!preg_match('/protected|no.?forward|service_message|paid.media|spoiler|round.?video/i', $element->getAttribute('class'))
            && !$element->hasAttribute('data-group') && !$element->hasAttribute('data-media-group-id')
            && !$element->hasAttribute('data-protected') && !$element->hasAttribute('data-no-forward'), $reason);
    }
    foreach (['photo_wrap','grouped','grouped_wrap','document_wrap','audio','voice','poll','reply','forwarded_from'] as $part) {
        requirePost($xp->query('.//*['.$cls('tgme_widget_message_'.$part).']', $node)->length === 0, $reason);
    }
    $player = $xp->query('.//*['.$cls('tgme_widget_message_video_player').']', $node);
    $video = $xp->query('.//video', $node);
    $duration = $xp->query('.//*['.$cls('message_video_duration').']', $node);
    requirePost($player->length === 1 && $video->length === 1 && $duration->length === 1
        && $xp->query('.//audio|.//iframe|.//source', $node)->length === 0
        && $xp->query('.//a['.$cls('tgme_widget_message_date').' and @href="'.$url.'"]/time[@datetime]', $node)->length === 1
        && $xp->query('.//video', $player->item(0))->length === 1
        && (!$player->item(0)->hasAttribute('href') || $player->item(0)->getAttribute('href') === $url)
        && preg_match('/\A([0-9]{1,3}):([0-5][0-9])\z/D', trim($duration->item(0)->textContent), $match) === 1, $reason);
    $seconds = (int)$match[1] * 60 + (int)$match[2];
    $media = parse_url($video->item(0)->getAttribute('src'));
    requirePost($seconds > 0 && is_array($media) && ($media['scheme'] ?? '') === 'https'
        && preg_match('/\Acdn[1-9][0-9]*\.telesco\.pe\z/D', $media['host'] ?? '') === 1
        && preg_match('~\A/file/[A-Za-z0-9_-]{1,128}\.mp4\z~D', $media['path'] ?? '') === 1
        && !array_intersect(['user','pass','port','fragment'], array_keys($media)), $reason);
    $links = [];
    foreach ($xp->query('.//a[@href]', $caption) as $link) $links[] = $link->getAttribute('href');
    return ['video_duration'=>$seconds, 'video_media_sha256'=>hash('sha256', json_encode(
        [$url, $media['path'], $seconds], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        'video_preimage_sha256'=>hash('sha256', json_encode(
        ['telegram-video-preimage-v1', $url, $media['path'], $seconds, $links],
        JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))];
}

/** Installed application data, never taken from an incoming ranked packet. */
function transferRankedKeyboardConfig(): array
{
    static $config = null;
    if ($config !== null) return $config;
    $raw = file_get_contents(dirname(__DIR__).'/config/anytour_ranked_prior_keyboards.json');
    requirePost(is_string($raw), 'transfer_prior_keyboard_config_invalid');
    $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    requirePost(($data['schema'] ?? null) === 1, 'transfer_prior_keyboard_config_invalid');
    $result = [];
    foreach (['rows','reviews','plain_text_targets'] as $key) {
        requirePost(is_array($data[$key] ?? null) && array_is_list($data[$key]), 'transfer_prior_keyboard_config_invalid');
        $result[$key] = [];
        foreach ($data[$key] as $entry) {
            requirePost(is_array($entry) && is_int($entry['hotel_id'] ?? null)
                && is_string($entry['source_message_id'] ?? null) && is_string($entry['target_message_id'] ?? null)
                && !isset($result[$key][$entry['target_message_id']]), 'transfer_prior_keyboard_config_invalid');
            if ($key === 'plain_text_targets') {
                requirePost(count($entry) === 5 && $entry['hotel_id'] > 0
                    && preg_match('/\A[1-9][0-9]{0,9}\z/D', $entry['source_message_id']) === 1
                    && preg_match('/\A[1-9][0-9]{0,9}\z/D', $entry['target_message_id']) === 1
                    && is_int($entry['target_published_unixtime'] ?? null) && $entry['target_published_unixtime'] > 0
                    && is_string($entry['target_caption_sha256'] ?? null)
                    && preg_match('/\A[a-f0-9]{64}\z/D', $entry['target_caption_sha256']) === 1
                    && !isset($result['rows'][$entry['target_message_id']]), 'transfer_prior_keyboard_config_invalid');
            } else {
                $video = $key === 'reviews' && ($entry['target_media_kind'] ?? null) === 'video';
                requirePost(is_array($entry['inline_keyboard'] ?? null) && ($video || $entry['inline_keyboard'] !== []),
                    'transfer_prior_keyboard_config_invalid');
            }
            $result[$key][$entry['target_message_id']] = $entry;
        }
    }
    return $config = $result;
}

function transferRankedPriorKeyboard(array $row): ?array
{
    $pin = transferRankedKeyboardConfig()['rows'][$row['target_message_id']] ?? null;
    if ($pin === null) return null;
    requirePost($row['hotel_id'] === $pin['hotel_id'] && $row['source_message_id'] === $pin['source_message_id'],
        'transfer_target_keyboard_changed');
    return $pin['inline_keyboard'];
}

/** Original evidence is independently selected by the installed application review. */
function transferKeyboardEvidence(string $digest): array
{
    $reason = 'transfer_target_keyboard_review_unconfirmed';
    requirePost(preg_match('/\A[a-f0-9]{64}\z/D', $digest) === 1, $reason);
    $path = dirname(__DIR__).'/config/anytour_ranked_keyboard_evidence/'.$digest.'.json';
    requirePost(realpath($path) === $path && is_file($path), $reason);
    $raw = file_get_contents($path, false, null, 0, 65537);
    requirePost(is_string($raw) && strlen($raw) <= 65536 && hash_equals($digest, hash('sha256', $raw)), $reason);
    $evidence = json_decode($raw, true, 32);
    requirePost(is_array($evidence), $reason);
    return $evidence;
}

function transferKeyboardReviewEvidence(array $review, array $method, array $attribution): void
{
    $reason = 'transfer_target_keyboard_review_unconfirmed';
    $actor = $method['getMe']['result'] ?? [];
    $update = $method['update'] ?? [];
    $message = $update['channel_post'] ?? $update['edited_channel_post'] ?? null;
    requirePost(($method['method'] ?? null) === 'editMessageMedia' && ($method['getMe']['ok'] ?? null) === true
        && ($actor['is_bot'] ?? null) === true && strtolower((string)($actor['username'] ?? '')) === 'anyru_bot'
        && preg_match('/\A[1-9][0-9]{0,19}\z/D', (string)($actor['id'] ?? '')) === 1
        && (string)$actor['id'] === ($review['editor_bot_id'] ?? null)
        && is_int($update['update_id'] ?? null) && is_array($message)
        && !(isset($update['channel_post']) && isset($update['edited_channel_post']))
        && ($message['chat']['type'] ?? null) === 'channel'
        && strtolower((string)($message['chat']['username'] ?? '')) === 'anytour'
        && (string)($message['chat']['id'] ?? '') === '-1001845835645'
        && (string)($message['message_id'] ?? '') === $review['target_message_id']
        && ($message['date'] ?? null) === $review['target_published_unixtime']
        && is_string($message['caption'] ?? null) && hash('sha256', $message['caption']) === $review['target_caption_sha256']
        && ($message['has_protected_content'] ?? false) === false && ($message['is_paid_post'] ?? false) === false
        && !array_intersect(['paid_media','media_group_id','business_connection_id','suggested_post_info',
            'audio','document','video_note','animation','voice','sticker','live_photo'], array_keys($message)), $reason);
    $videoReview = ($review['target_media_kind'] ?? null) === 'video';
    if ($videoReview) {
        $video = $message['video'] ?? null;
        $videoHash = $review['target_video_unique_id_sha256'] ?? null;
        $seconds = $review['target_video_duration'] ?? null;
        requirePost(!array_key_exists('photo', $message) && !array_key_exists('forward_origin', $message) && is_array($video) && is_int($seconds) && $seconds > 0
            && ($video['duration'] ?? null) === $seconds
            && is_string($video['file_id'] ?? null) && $video['file_id'] !== ''
            && is_string($video['file_unique_id'] ?? null) && $video['file_unique_id'] !== ''
            && is_string($videoHash) && hash_equals($videoHash, hash('sha256', $video['file_unique_id'])), $reason);
        foreach (['target_media_kind','target_video_duration','target_video_unique_id_sha256'] as $key) {
            requirePost(($attribution[$key] ?? null) === $review[$key], $reason);
        }
    } else {
        requirePost(!isset($review['target_media_kind']) && !array_key_exists('video', $message)
            && is_array($message['photo'] ?? null) && array_is_list($message['photo']) && $message['photo'] !== [], $reason);
        foreach ($message['photo'] as $size) {
            requirePost(is_array($size) && is_string($size['file_id'] ?? null) && $size['file_id'] !== ''
                && is_string($size['file_unique_id'] ?? null) && $size['file_unique_id'] !== '', $reason);
        }
    }
    $markup = $message['reply_markup'] ?? ($videoReview ? ['inline_keyboard'=>[]] : null);
    requirePost(is_array($markup) && array_keys($markup) === ['inline_keyboard']
        && is_array($markup['inline_keyboard']), $reason);
    $keyboard = [];
    foreach ($markup['inline_keyboard'] as $row) {
        requirePost(is_array($row) && array_is_list($row) && $row !== [], $reason);
        $items = [];
        foreach ($row as $button) {
            requirePost(is_array($button) && count($button) === 2 && is_string($button['text'] ?? null)
                && is_string($button['url'] ?? null), $reason);
            $items[] = ['text'=>$button['text'], 'url'=>$button['url']];
        }
        $keyboard[] = $items;
    }
    requirePost($keyboard === $review['inline_keyboard'], $reason);
    // This editorial receipt records the attribution decision for this exact replacement.
    // Its immutable bytes are admitted separately from the method receipt and the data packet.
    requirePost(($attribution['decision'] ?? null) === 'replace_preserving_outgoing_attribution'
        && ($attribution['channel_id'] ?? null) === '-1001845835645'
        && ($attribution['source_key'] ?? null) === 'tg_anytour_msk', $reason);
    foreach (['hotel_id','source_message_id','target_message_id','source_version_id','source_content_hash',
        'target_published_unixtime','target_caption_sha256','target_photo_marker_sha256','inline_keyboard',
        'next_caption_sha256','button_text','bot_url'] as $key) {
        requirePost(isset($review[$key]) && ($attribution[$key] ?? null) === $review[$key], $reason);
    }
}

function transferRankedKeyboardReview(array $identity): ?array
{
    $review = transferRankedKeyboardConfig()['reviews'][$identity['target_message_id']] ?? null;
    if ($review === null || $review['hotel_id'] !== $identity['hotel_id']
        || $review['source_message_id'] !== $identity['source_message_id']) return null;
    $method = $review['method_receipt_sha256'] ?? null;
    $attribution = $review['attribution_receipt_sha256'] ?? null;
    requirePost(is_string($method) && is_string($attribution) && $method !== $attribution,
        'transfer_target_keyboard_review_unconfirmed');
    transferKeyboardReviewEvidence($review, transferKeyboardEvidence($method), transferKeyboardEvidence($attribution));
    return $review;
}

function transferRequireKeyboardReview(array $row, array $expected, ?array $review, string $editorBotId): void
{
    $reason = 'transfer_target_keyboard_review_unconfirmed';
    requirePost($review !== null && $review['inline_keyboard'] === $expected
        && $review['editor_bot_id'] === $editorBotId, $reason);
    foreach (['hotel_id','source_message_id','target_message_id','source_version_id','source_content_hash',
        'target_published_unixtime','target_caption_sha256','target_photo_marker_sha256',
        'next_caption_sha256','button_text','bot_url'] as $key) {
        requirePost(isset($row[$key]) && ($review[$key] ?? null) === $row[$key], $reason);
    }
}

function transferGuardTargetKeyboard(array $embedded, array $archive, ?array $expected = null, bool $video = false,
    bool $afterHotel = false): void
{
    requirePost($embedded['url'] === $archive['url']
        && $embedded['published_unixtime'] === $archive['published_unixtime']
        && $embedded['caption_sha256'] === $archive['caption_sha256'], 'transfer_target_public_changed');
    if ($video) {
        requirePost($expected !== null && isset($archive['video_preimage_sha256'], $embedded['video_preimage_sha256'])
            && hash_equals($archive['video_preimage_sha256'], $embedded['video_preimage_sha256']), 'transfer_target_public_changed');
    }
    if ($expected === null) {
        requirePost($embedded['buttons'] === [] && $archive['buttons'] === [], 'transfer_target_keyboard_changed');
        return;
    }
    if (!$video) {
        requirePost($archive['single_photo'] && $embedded['single_photo']
            && $archive['photo_marker_sha256'] === $embedded['photo_marker_sha256'], 'transfer_target_public_changed');
    }
    requirePost($archive['inline_keyboard'] === $expected
        && ($embedded['inline_keyboard'] === [] || $embedded['inline_keyboard'] === $expected)
        && ($afterHotel || array_filter(array_column($archive['buttons'], 'hotel_url')) === []), 'transfer_target_keyboard_changed');
}

/** Type the exact historical text preimage without giving it a fabricated photo identifier. */
function transferPlainTextMarker(string $message, int $date, string $captionDigest): string
{
    return hash('sha256', "telegram-plain-text-preimage-v1\n".$message."\n".$date."\n".$captionDigest);
}

function transferPlainTextTarget(array $row): bool
{
    $pin = transferRankedKeyboardConfig()['plain_text_targets'][$row['target_message_id']] ?? null;
    if ($pin === null) return false;
    foreach ($pin as $key=>$value) {
        if (($row[$key] ?? null) !== $value) return false;
    }
    return ($row['target_photo_marker_sha256'] ?? null) === transferPlainTextMarker($row['target_message_id'],
        $row['target_published_unixtime'], $row['target_caption_sha256']);
}

/** Accept only the ordinary message layout. Unknown attachments and service blocks stay out. */
function transferPlainTextLayout(DOMXPath $xp, \DOMElement $node, \DOMElement $caption, string $message, bool $embedded): bool
{
    $cls = static fn(string $name): string => 'contains(concat(" ",normalize-space(@class)," ")," '.$name.' ")';
    foreach ($xp->query('ancestor-or-self::*', $node) as $ancestor) {
        if (preg_match('/protected|no.?forward|service_message|paid_media|spoiler/i', $ancestor->getAttribute('class'))) return false;
        foreach ($ancestor->attributes as $attr) {
            if (preg_match('/protected|no.?forward|paid.media/i', $attr->name)) return false;
        }
    }
    $bubble = $xp->query('./div['.$cls('tgme_widget_message_bubble').']', $node);
    if ($bubble->length !== 1 || !$caption->parentNode->isSameNode($bubble->item(0))) return false;
    $url = 'https://t.me/anytour/'.$message;
    $date = $xp->query('.//a['.$cls('tgme_widget_message_date').' and @href="'.$url.'"]/time[@datetime]', $node);
    if ($date->length !== 1) return false;
    if ($embedded) {
        // Remove only Telegram’s exact presentation links from this local DOM before checking post content.
        // Canonical XML ignores attribute order while binding every attribute, label and child node.
        $widgetLinks = [
            './a[@class="tgme_widget_message_bubble_logo"]'=>
                '<a class="tgme_widget_message_bubble_logo" href="//core.telegram.org/widgets"></a>',
            './div['.$cls('tgme_widget_message_footer').']/div[@class="tgme_widget_message_link accent_color"]'=>
                '<div class="tgme_widget_message_link accent_color"><a class="link_anchor flex_ellipsis" href="'.$url.'">'
                .'<span class="ellipsis">t.me/anytour</span>/'.$message.'</a></div>',
        ];
        foreach ($widgetLinks as $selector=>$markup) {
            $links = $xp->query($selector, $bubble->item(0));
            if ($links->length > 1) return false;
            if (!$links->length) continue;
            $link = $links->item(0);
            if ($link->C14N() !== $markup) return false;
            $link->parentNode->removeChild($link);
        }
    }
    $parts = ['user','bubble','bubble_tail','author','owner_name','text','reactions','footer','info','views','meta','date','user_photo'];
    $knownClasses = array_map(static fn(string $part): string=>'tgme_widget_message_'.$part, $parts);
    $knownClasses = array_flip(array_merge($knownClasses, ['tgme_widget_message','text_not_supported_wrap','js-widget_message',
        'bubble_icon','background','border_1x','border_2x','border_3x','accent_color','emoji','js-message_text',
        'js-message_reactions','tgme_reaction','compact','js-message_footer','short','js-message_info','copyonly','time']));
    $tags = ['div','a','i','img','svg','g','path','span','b','br','strong','em','u','s','time'];
    foreach ($xp->query('descendant-or-self::*', $node) as $element) {
        $tag = strtolower($element->tagName);
        if (!in_array($tag, $tags, true)) return false;
        foreach (preg_split('/\s+/', trim($element->getAttribute('class')), -1, PREG_SPLIT_NO_EMPTY) as $class) {
            if ($embedded && $class === 'datetime' && $element->isSameNode($date->item(0))) continue;
            if (!isset($knownClasses[$class]) && !preg_match('/\Abgcolor[0-9]+\z/D', $class)) return false;
        }
        foreach ($element->attributes as $attr) {
            if (preg_match('/^(?:on|hidden$|aria-hidden$)|protected|forward|paid|spoiler|media-group/i', $attr->name)) return false;
        }
        if ($element->hasAttribute('style') && !($tag === 'i' && $element->getAttribute('class') === 'emoji'
            && preg_match("~\Abackground-image:\s*url\(['\"]?(?:https:)?//telegram\.org/img/emoji/[0-9]+/[0-9a-f]+\.png['\"]?\);?\z~iD",
                $element->getAttribute('style')))) return false;
        if ($tag === 'img' && !$xp->evaluate('boolean(ancestor::*['.$cls('tgme_widget_message_user_photo').'])', $element)) return false;
        if ($tag === 'a') {
            $href = $element->getAttribute('href');
            $profile = $href === 'https://t.me/anytour'
                && $xp->evaluate('boolean(ancestor::*['.$cls('tgme_widget_message_user').' or '.$cls('tgme_widget_message_author').'])', $element);
            if (!$profile && !($href === $url && $element->isSameNode($date->item(0)->parentNode))) return false;
        }
    }
    // An unfamiliar direct content block cannot masquerade as ordinary text alongside the caption.
    $layout = static fn(array $names): string => implode(' or ', array_map($cls, $names));
    $rootParts = $layout(['tgme_widget_message_user','tgme_widget_message_bubble']);
    $bubbleParts = $layout(['tgme_widget_message_bubble_tail','tgme_widget_message_author','tgme_widget_message_text',
        'tgme_widget_message_reactions','tgme_widget_message_footer']);
    if ($xp->query('./*[not('.$rootParts.')] | ./text()[normalize-space()]', $node)->length
        || $xp->query('./*[not('.$bubbleParts.')] | ./text()[normalize-space()]', $bubble->item(0))->length) return false;
    return $xp->query('.//*[not(self::b or self::br or self::i or self::strong or self::em or self::u or self::s)]', $caption)->length === 0;
}

function transferPlainTextViews(string $message, array $embedded, array $archive): ?string
{
    $scope = transferRankedKeyboardConfig()['plain_text_targets'][$message] ?? null;
    if ($scope === null) return null;
    foreach ([$embedded,$archive] as $view) {
        if (($view['plain_text_layout'] ?? null) !== true || $view['single_photo'] !== false
            || $view['photo_marker_sha256'] !== null || $view['buttons'] !== []
            || $view['url'] !== 'https://t.me/anytour/'.$message || $view['published_unixtime'] !== $scope['target_published_unixtime']
            || $view['caption_sha256'] !== $scope['target_caption_sha256'] || trim($view['caption']) === ''
            || preg_match('~https?://|www\.|tg:|(?<![\pL\pN])(?:[\pL\pN-]+\.)+[\pL]{2,}(?![\pL\pN])|(?<!\w)@[a-z0-9_]{4,}~iu', $view['caption']) !== 0) return null;
    }
    return transferPlainTextMarker($message, $scope['target_published_unixtime'], $scope['target_caption_sha256']);
}

/** Shared read-only proof for the registry reader and the ranked editor. */
function transferPlainTextPreimage(string $message, string $embedHtml, string $archiveHtml): ?string
{
    if (!isset(transferRankedKeyboardConfig()['plain_text_targets'][$message])) return null;
    try {
        return transferPlainTextViews($message, parseTransferPublicWidget($embedHtml, 'anytour', $message, true, true),
            parseTransferPublicWidget($archiveHtml, 'anytour', $message, true));
    } catch (\Exception | \ValueError $error) {
        return null;
    }
}

function transferTargetPublicViews(string $message, string $embedBody, string $archiveBody, ?array $expected, bool $plainText = false,
    bool $video = false, bool $afterHotel = false): array
{
    requirePost(!$plainText || !$video, 'transfer_target_public_changed');
    $embedded = parseTransferPublicWidget($embedBody, 'anytour', $message, $plainText, true, $video);
    $archive = parseTransferPublicWidget($archiveBody, 'anytour', $message, $plainText, false, $video);
    if ($plainText) {
        $digest = transferPlainTextViews($message, $embedded, $archive);
        requirePost($expected === null && $digest !== null, 'transfer_target_public_changed');
        $embedded['plain_text_preimage_sha256'] = $digest;
    }
    if ($expected !== null) {
        $embedded['inline_keyboard'] = transferPublicUrlKeyboard($embedBody, $message, true, 'transfer_target_keyboard_changed');
        $archive['inline_keyboard'] = transferPublicUrlKeyboard($archiveBody, $message, $video && $expected === [],
            'transfer_target_keyboard_changed');
    }
    transferGuardTargetKeyboard($embedded, $archive, $expected, $video, $afterHotel);
    if ($expected !== null) $embedded['prior_inline_keyboard'] = $archive['inline_keyboard'];
    return $embedded + ['archive_keyboard_verified'=>true, 'archive_html_sha256'=>$archive['html_sha256']];
}

/** A dated, canonical public post with a greater channel MID proves this target is historical. */
function transferLatestVisibleMid(string $html): int
{
    $doc = new DOMDocument('1.0', 'UTF-8');
    requirePost(strlen($html) <= 1000000 && $html !== ''
        && @$doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING), 'transfer_read_unavailable');
    $xp = new DOMXPath($doc);
    $latest = 0;
    foreach ($xp->query('//*[@data-post]') as $node) {
        if (!preg_match('~\Aanytour/([1-9][0-9]{0,9})\z~D', $node->getAttribute('data-post'), $match)) continue;
        $time = $xp->query('.//a[@href="https://t.me/anytour/'.$match[1].'" and '
            .'contains(concat(" ",normalize-space(@class)," ")," tgme_widget_message_date ")]/time[@datetime]', $node);
        if ($time && $time->length === 1) $latest = max($latest, (int)$match[1]);
    }
    requirePost($latest > 0, 'transfer_read_unavailable');
    return $latest;
}

function transferRequireOlderTarget(string $mid, int $latest): void
{
    requirePost((int)$mid < $latest, 'transfer_target_latest_post');
}

function transferTargetPublic(array $row, bool|string $next, string $editorBotId, ?int $latest = null): array
{
    $message = $row['target_message_id'];
    requirePost(transferPublicAllowed('anytour', $message, $next), 'transfer_public_scope_invalid');
    $ranked = transferApprovedRankedIndex($next) !== null;
    if ($ranked) {
        $latest ??= transferLatestVisibleMid(transferReadBytes('https://t.me/s/anytour', $next));
        transferRequireOlderTarget($message, $latest);
    }
    $expected = $ranked ? transferRankedPriorKeyboard($row) : null;
    $pin = $ranked ? (transferRankedKeyboardConfig()['reviews'][$message] ?? null) : null;
    $video = ($pin['target_media_kind'] ?? null) === 'video';
    if ($video) $expected ??= [];
    if ($expected !== null) transferRequireKeyboardReview($row, $expected, transferRankedKeyboardReview($row), $editorBotId);
    $embed = transferReadBytes('https://t.me/anytour/'.$message.'?embed=1&mode=tme', $next);
    $archive = transferReadBytes('https://t.me/s/anytour?before='.((int)$message+1), $next);
    $plainText = $ranked && isset(transferRankedKeyboardConfig()['plain_text_targets'][$message]);
    if ($plainText) requirePost(transferPlainTextTarget($row), 'transfer_target_public_changed');
    $observed = transferTargetPublicViews($message, $embed, $archive, $expected, $plainText, $video);
    if ($video) requirePost($observed['video_duration'] === $pin['target_video_duration']
        && hash_equals($row['target_photo_marker_sha256'], $observed['video_preimage_sha256']), 'transfer_target_public_changed');
    if ($ranked) $observed['newer_public_message_id'] = (string)$latest;
    return $observed;
}

function transferPublicPreimage(array $row, array $source, array $target): void
{
    requirePost($source['url'] === 'https://t.me/any_toour/'.$row['source_message_id']
        && $source['single_photo'] === true && $source['caption_sha256'] === $row['source_caption_sha256']
        && $source['photo_marker_sha256'] === $row['source_photo_marker_sha256'], 'transfer_source_public_changed');
    $mediaMatches = transferPlainTextTarget($row)
        ? $target['single_photo'] === false && $target['photo_marker_sha256'] === null
            && ($target['plain_text_preimage_sha256'] ?? null) === $row['target_photo_marker_sha256']
        : ($target['single_photo'] === true && $target['photo_marker_sha256'] === $row['target_photo_marker_sha256']);
    if (isset($target['video_preimage_sha256'])) {
        $pin = transferRankedKeyboardConfig()['reviews'][$row['target_message_id']] ?? null;
        $mediaMatches = ($pin['target_media_kind'] ?? null) === 'video'
            && ($pin['target_photo_marker_sha256'] ?? null) === $row['target_photo_marker_sha256']
            && $target['video_preimage_sha256'] === $row['target_photo_marker_sha256']
            && $target['single_photo'] === false && $target['photo_marker_sha256'] === null;
    }
    requirePost($target['url'] === 'https://t.me/anytour/'.$row['target_message_id']
        && $target['published_unixtime'] === $row['target_published_unixtime']
        && $target['caption_sha256'] === $row['target_caption_sha256'] && $mediaMatches, 'transfer_target_public_changed');
}

/**
 * Restore an approved legacy source binding without creating Telegram work.
 * The admitted publisher must authenticate the evidence and hold the CONTENT/PRICE lease.
 */
function restoreTelegramHotelSourceBindings(PDO $pdo, ChannelPostRegistryService $registry, array $rows,
    string $evidenceDigest, bool $apply = false): array
{
    if ($rows === [] || !array_is_list($rows) || count($rows) > 5
        || preg_match('/\A[a-f0-9]{64}\z/D', $evidenceDigest) !== 1) {
        throw new \InvalidArgumentException('hotel_source_binding_plan_invalid');
    }
    $ids = $hotels = [];
    foreach ($rows as $row) {
        if (!is_array($row)) throw new \InvalidArgumentException('hotel_source_binding_plan_invalid');
        foreach (['source_publication_id', 'source_version_id', 'hotel_id'] as $key) {
            if (!is_int($row[$key] ?? null) || $row[$key] <= 0) {
                throw new \InvalidArgumentException('hotel_source_binding_plan_invalid');
            }
        }
        foreach (['source_content_hash', 'source_photo_sha256', 'source_button_sha256'] as $key) {
            if (!is_string($row[$key] ?? null) || preg_match('/\A[a-f0-9]{64}\z/D', $row[$key]) !== 1) {
                throw new \InvalidArgumentException('hotel_source_binding_plan_invalid');
            }
        }
        if (!is_string($row['source_message_id'] ?? null) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $row['source_message_id']) !== 1
            || isset($ids[$row['source_publication_id']]) || isset($hotels[$row['hotel_id']])) {
            throw new \InvalidArgumentException('hotel_source_binding_plan_invalid');
        }
        $ids[$row['source_publication_id']] = true;
        $hotels[$row['hotel_id']] = true;
    }
    usort($rows, static fn(array $a, array $b): int => $a['source_publication_id'] <=> $b['source_publication_id']);
    requirePost(!$pdo->inTransaction(), 'hotel_source_binding_requires_own_transaction');
    $pdo->beginTransaction();
    try {
        $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1002262666616', true, $apply);
        requirePost(is_array($channel), 'hotel_source_binding_changed');
        $results = [];
        foreach ($rows as $row) {
            $results[] = restoreTelegramHotelSourceBinding($pdo, $registry, $channel, $row, $evidenceDigest, $apply);
        }
        $pdo->commit();
        return $results;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function restoreTelegramHotelSourceBinding(PDO $pdo, ChannelPostRegistryService $registry, array $channel,
    array $row, string $evidenceDigest, bool $apply): array
{
    $id = $row['source_publication_id'];
    $expectedVersion = $row['source_version_id'];
    $mid = $row['source_message_id'];
    $hotel = $row['hotel_id'];
    $lock = $apply && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
    $identity = telegramSourceBindingRow($pdo, 'SELECT * FROM post_publications WHERE id=?' . $lock, [$id]);
    if (!$identity || (int)$identity['post_channel_id'] !== (int)$channel['id']
        || (int)$identity['source_id'] !== (int)$channel['source_id'] || $identity['external_message_id'] !== $mid) {
        throw new RuntimeException('hotel_source_binding_changed');
    }
    $previous = telegramSourceBindingRow($pdo, 'SELECT * FROM post_versions WHERE publication_id=? AND id=?' . $lock, [$id, $expectedVersion]);
    if (!$previous || $previous['state'] !== 'sent') throw new RuntimeException('hotel_source_binding_changed');
    $snapshot = json_decode((string)$previous['snapshot_json'], true, 32, JSON_THROW_ON_ERROR);
    $attachments = $snapshot['attachments'] ?? [];
    $photo = is_array($attachments) && count($attachments) === 1 ? ($attachments[0] ?? []) : [];
    $token = (string)$identity['start_payload'];
    $button = rtrim((string)$channel['bot_url'], '/') . '?start=' . rawurlencode($token);
    if (!preg_match('/\Ap_[A-Za-z0-9_-]{24}\z/D', $token) || !is_array($snapshot['metadata'] ?? null)
        || ($snapshot['metadata']['hotel_catalog_id'] ?? null) !== null
        || ($snapshot['metadata']['capability'] ?? '') !== 'supported' || !empty($snapshot['metadata']['media_group_id'])
        || ($snapshot['post_url'] ?? '') !== 'https://t.me/any_toour/' . $mid
        || !hash_equals($row['source_content_hash'], (string)$previous['content_hash'])
        || !hash_equals($row['source_content_hash'], ChannelPostIncomingAdapter::contentFingerprint($snapshot))
        || ($photo['type'] ?? '') !== 'image' || ($photo['provider'] ?? '') !== 'telegram'
        || !is_string($photo['file_unique_id'] ?? null) || !is_string($photo['telegram_file_id'] ?? null)
        || !preg_match('/\A[A-Za-z0-9_-]{8,1024}\z/D', $photo['telegram_file_id'])
        || !hash_equals($row['source_photo_sha256'], hash('sha256', $photo['file_unique_id']))
        || !hash_equals($row['source_button_sha256'], hash('sha256', $button))) {
        throw new RuntimeException('hotel_source_binding_changed');
    }
    $held = telegramSourceBindingRow($pdo, "SELECT id FROM post_versions WHERE publication_id=?
        AND (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)
        LIMIT 1" . $lock, [$id]);
    if ($held) throw new RuntimeException('hotel_source_binding_held');

    $snapshot['metadata']['hotel_catalog_id'] = $hotel;
    $receipt = ['completion_kind'=>'telegram_hotel_source_binding_v1', 'evidence_sha256'=>$evidenceDigest,
        'source_version_id'=>$expectedVersion, 'hotel_id'=>$hotel, 'write_attempts'=>0, 'request_count'=>0];
    $eventKey = hash('sha256', $receipt['completion_kind'].':'.$evidenceDigest.':'.$id.':'.$expectedVersion.':'.$hotel);
    $event = telegramSourceBindingRow($pdo, 'SELECT version_id FROM post_observations WHERE publication_id=? AND source_event_key=?' . $lock,
        [$id, $eventKey]);
    $currentVersion = (int)$identity['current_version_id'];
    $result = ['publication_id'=>$id, 'version_id'=>$currentVersion, 'hotel_id'=>$hotel];
    if ($event) {
        $current = $registry->publication($id);
        if ((int)$event['version_id'] !== $currentVersion || !$current || $current['state'] !== 'sent'
            || $current['snapshot'] !== $snapshot || $current['receipt'] !== $receipt
            || !hash_equals($row['source_content_hash'], $current['content_hash'])) {
            throw new RuntimeException('hotel_source_binding_changed');
        }
        return $result + ['state'=>'already_restored'];
    }
    $current = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $token);
    if ($currentVersion !== $expectedVersion || !$current
        || $current['publication_id'] !== $id || $current['version_id'] !== $expectedVersion) {
        throw new RuntimeException('hotel_source_binding_changed');
    }
    if (!$apply) return $result + ['state'=>'ready'];

    $now = gmdate('Y-m-d H:i:s');
    $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
    $insert = $pdo->prepare("INSERT INTO post_versions (publication_id,version_number,content_hash,snapshot_json,state,write_attempts,error_reason,receipt_json,created_at,updated_at)
        VALUES (?,?,?,?,'sent',0,'',?,?,?)");
    $insert->execute([$id, (int)$previous['version_number'] + 1, $row['source_content_hash'],
        json_encode($snapshot, $jsonFlags), json_encode($receipt, $jsonFlags), $now, $now]);
    $successor = (int)$pdo->lastInsertId();
    $move = $pdo->prepare('UPDATE post_publications SET current_version_id=? WHERE id=? AND current_version_id=?');
    $move->execute([$successor, $id, $expectedVersion]);
    requirePost($move->rowCount() === 1, 'hotel_source_binding_changed');
    $observation = $pdo->prepare('INSERT INTO post_observations
        (publication_id,source_event_key,version_id,created_at) VALUES (?,?,?,?)');
    $observation->execute([$id, $eventKey, $successor, $now]);
    $resolved = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $token);
    if (!$resolved || $resolved['publication_id'] !== $id || $resolved['version_id'] !== $successor
        || $resolved['state'] !== 'sent' || $resolved['snapshot'] !== $snapshot || $resolved['receipt'] !== $receipt) {
        throw new RuntimeException('hotel_source_binding_changed');
    }
    $result['version_id'] = $successor;
    return $result + ['state'=>'restored'];
}

function telegramSourceBindingRow(PDO $pdo, string $sql, array $params): ?array
{
    $query = $pdo->prepare($sql);
    $query->execute($params);
    $row = $query->fetch(PDO::FETCH_ASSOC);
    $query->closeCursor();
    return $row ?: null;
}

/** Observe only the four source MIDs in the original read packet. */
function observeTelegramSourceBindingPublic(array $row, callable $read): array
{
    $mid = $row['source_message_id'];
    requirePost(in_array($mid, ['11', '13', '21', '23'], true), 'hotel_source_binding_public_scope_invalid');
    $url = 'https://t.me/any_toour/'.$mid;
    $embedded = parseTransferPublicWidget($read($url.'?embed=1&mode=tme'), 'any_toour', $mid);
    $archive = parseTransferPublicWidget($read('https://t.me/s/any_toour?before='.((int)$mid+1)), 'any_toour', $mid);
    foreach ([$embedded, $archive] as $public) {
        requirePost($public['single_photo'] && $public['published_unixtime'] === $row['source_public_unixtime']
            && $public['caption_sha256'] === $row['source_public_caption_sha256']
            && $public['photo_marker_sha256'] === $row['source_public_photo_sha256'], 'hotel_source_binding_public_preimage_changed');
    }
    $buttons = $archive['buttons'];
    $button = $buttons[0] ?? [];
    requirePost(count($buttons) === 1 && is_string($button['hotel_url'] ?? null)
        && $button['text'] === '✈️ Узнать стоимость тура' && $button['url_sha256'] === $row['source_button_sha256']
        && ($embedded['buttons'] === [] || $embedded['buttons'] === $buttons), 'hotel_source_binding_public_button_changed');
    return ['source_message_id'=>$mid, 'embed_sha256'=>$embedded['html_sha256'], 'archive_sha256'=>$archive['html_sha256'],
        'caption_sha256'=>$embedded['caption_sha256'], 'photo_marker_sha256'=>$embedded['photo_marker_sha256'],
        'published_unixtime'=>$embedded['published_unixtime'], 'button_sha256'=>$button['url_sha256']];
}

/** This exact recovery packet is bound to #1777's native read and the #1566 archive proof. */
function checkTelegramSourceBindings(string $root, string $applicationSha, string $evidenceDigest): array
{
    sourceBindingDiagnosticStage('evidence', null, static function () use ($evidenceDigest): void {
        requirePost($evidenceDigest === '03a4db29b000b314f7af2dc32df99b96fce30590bfc09f674532267ba18be7c6',
            'hotel_source_binding_evidence_changed');
    });
    sourceBindingDiagnosticStage('runtime', null, static fn() => transferRuntime($root, $applicationSha));
    sourceBindingDiagnosticStage('bootstrap', null, static function () use ($root): void {
        ob_start();
        try {
            require_once $root.'/config.php';
            require_once $root.'/services/ChannelPostRegistryService.php';
        } finally {
            ob_end_clean();
        }
    });
    sourceBindingDiagnosticStage('project', null, static function (): void {
        requirePost(ProjectConfig::projectId() === 'anytour', 'hotel_source_binding_project_changed');
    });
    $rows = [
        [
            'source_publication_id' => 102,
            'source_version_id' => 16738,
            'source_message_id' => '11',
            'source_public_unixtime' => 1793555808,
            'source_public_caption_sha256' => '947c9de04429339ea4c22d52f4920a171ecb2d0f9abb7c2ca52bb5a076cd27e4',
            'source_public_photo_sha256' => '6c1d985912f75738ecb8bc86e01b84b02b58272f94ac4a903ff4ca5b52be674b',
            'hotel_id' => 310,
            'source_content_hash' => '031756e2299601e7e2f6045d5f64bf05a76e14cd8198efe8ecb52eed09dead2a',
            'source_photo_sha256' => '1f48274348881480227b48bf03c7acbd35ae2678619ac19148e3aa1a9051494d',
            'source_button_sha256' => 'a86e0b5391ae83de265fb6692ab16e28c8fc6ed487405596b286500e62825827',
        ],
        [
            'source_publication_id' => 104,
            'source_version_id' => 16750,
            'source_message_id' => '13',
            'source_public_unixtime' => 1793555817,
            'source_public_caption_sha256' => '471fce363f50d843b5710e4900b806592e614481f96dcaf582f647b70e47c405',
            'source_public_photo_sha256' => 'a815734cefbf5fed48a68b4e942003f74787cf51c3458fcd96fbbf830a82f0b4',
            'hotel_id' => 381,
            'source_content_hash' => '41991b91eaa8b2741fb02d66d88695eb820f3a1a3981aa33e0ed6876bd7545fb',
            'source_photo_sha256' => 'f2460d06cb519bd8cffb6d1b80a6a073760492800b838377b2645a6819831a3d',
            'source_button_sha256' => '27a147b396f57b7c16cab7a7dc9310a3d717608a7fc991cb259af7c3a1c26373',
        ],
        [
            'source_publication_id' => 112,
            'source_version_id' => 17511,
            'source_message_id' => '21',
            'source_public_unixtime' => 1793599483,
            'source_public_caption_sha256' => '1baff91d5605d0750c851a8b00802cfe5e096438612bdbf69fa82801fd3e722d',
            'source_public_photo_sha256' => 'd72d2d6099f4eb6c4abff296be5bd5f73eb7fec4e2ab6af51e91f1e44ab9caee',
            'hotel_id' => 241,
            'source_content_hash' => '60f2b19957817a1436e50927687960e8cbb274efa186640bdefccd2cd2202b17',
            'source_photo_sha256' => '75a4992da8334b1156ee8e6f4fe6b36266e59707cf5dd61fc738886e8eb23bdc',
            'source_button_sha256' => '5b069226969d020d0c9317060c8c83e52193b55dbd9b8e32abaff045d78b49e0',
        ],
        [
            'source_publication_id' => 114,
            'source_version_id' => 17600,
            'source_message_id' => '23',
            'source_public_unixtime' => 1793599492,
            'source_public_caption_sha256' => '55c02bb38185a1c6778b1b90d94c17b31216e024ab782b93271c08eb364fb90c',
            'source_public_photo_sha256' => '7117de8fb79dff8dd4e911433e0ae19b0e906b978077c03ebd647c7a9a6a1264',
            'hotel_id' => 268,
            'source_content_hash' => '9afc651126cc262b3ed6be06ccd0d44c3993bbd214087addb66b5248446b76fb',
            'source_photo_sha256' => '26ec6fc2a2d3be7585af031de2335deeab4bd202c5f0553c88f843660500008a',
            'source_button_sha256' => 'b471fd55fecfe2082fd7db23dc9d324f8eec4839bb7bc0ed694faf5c05657ea9',
        ],
    ];
    sourceBindingDiagnosticStage('operations', null, static function (): void {
        requirePost(realpath(POST_OPS) === POST_OPS && is_dir(POST_OPS), 'hotel_source_binding_operations_changed');
    });
    $publicReadback = [];
    foreach ($rows as $row) {
        $mid = $row['source_message_id'];
        sourceBindingDiagnosticStage('journal', $mid,
            static fn() => assertTransferSourceJournalClear($row['source_publication_id']));
        $publicReadback[] = sourceBindingDiagnosticStage('public', $mid,
            static fn() => observeTelegramSourceBindingPublic($row, __NAMESPACE__.'\\readTransferPublicUrl'));
    }
    foreach ($rows as $row) {
        sourceBindingDiagnosticStage('journal', $row['source_message_id'],
            static fn() => assertTransferSourceJournalClear($row['source_publication_id']));
    }
    sourceBindingDiagnosticStage('runtime', null, static fn() => transferRuntime($root, $applicationSha));
    $pdo = sourceBindingDiagnosticStage('database', null, static fn() => ConversationDb::connection());
    sourceBindingDiagnosticStage('database', null, static function () use ($pdo): void {
        requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', 'hotel_source_binding_runtime_changed');
    });
    $registry = sourceBindingDiagnosticStage('database', null,
        static fn() => new ChannelPostRegistryService($pdo));
    sourceBindingDiagnosticStage('channel', null, static function () use ($registry): void {
        $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1002262666616');
        requirePost($channel && (int)$channel['id'] === 10, 'hotel_source_binding_channel_changed');
    });
    sourceBindingDiagnosticStage('transaction', null,
        static fn() => $pdo->exec('SET TRANSACTION READ ONLY'));
    $results = sourceBindingDiagnosticStage('rows', null,
        static fn() => restoreTelegramHotelSourceBindings($pdo, $registry, $rows, $evidenceDigest));
    return ['schema'=>1, 'ok'=>true, 'operation'=>'telegram_hotel_source_binding_v1',
        'mode'=>'read_only', 'application_sha'=>$applicationSha, 'evidence_sha256'=>$evidenceDigest,
        'provider_write_attempts'=>0, 'supplier_requests'=>0, 'bot_starts'=>0, 'results'=>$results,
        'public_readback'=>$publicReadback, 'finished_at_utc'=>gmdate(DATE_ATOM)];
}

function transferRuntime(string $root, string $applicationSha): void
{
    requirePost(PHP_SAPI === 'cli' && $root === '/var/www/anytoour/data/www/app.anytoour.ru'
        && realpath($root) === $root && getcwd() === $root
        && preg_match('/\A[a-f0-9]{40}\z/D', $applicationSha) === 1, 'transfer_runtime_identity_changed');
    foreach ([
        'GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false rev-parse HEAD' => $applicationSha,
        'GIT_OPTIONAL_LOCKS=0 git -c core.fsmonitor=false status --porcelain --untracked-files=no' => '',
    ] as $command => $expected) {
        $lines = []; exec($command.' 2>/dev/null', $lines, $status);
        requirePost($status === 0 && implode("\n", $lines) === $expected, 'transfer_installed_application_changed');
    }
}

/** Existing pure price contract; freshly re-read quote must reproduce the approved text exactly. */
function transferPrice(array $plan, array $row, array $export, int $now): array
{
    $snapshot = \monitor_hook_source($export, $row['hotel_id'], $plan['monitor_source_url']);
    $price = \monitor_price_observation($snapshot, $row['hotel_id'], $now, true);
    $caption = \monitor_hook_draft($row['price_template'], $price);
    requirePost($price['record_id'] === $row['price_record_id'] && $caption === $row['next_caption']
        && hash_equals($row['next_caption_sha256'], hash('sha256', $caption)), 'transfer_price_or_caption_changed');
    return $price;
}

function transferSourceRevisionAdvanced(?array $source, array $row): bool
{
    return $source !== null && $source['project_key'] === 'anytour' && $source['platform'] === 'telegram'
        && $source['bot_key'] === 'anyru_bot' && $source['channel_id'] === '-1002262666616'
        && (int)$source['channel']['id'] === 10 && $source['message_id'] === $row['source_message_id']
        && $source['state'] === 'sent' && $source['publication_id'] === $row['source_publication_id']
        && is_int($source['version_id']) && $source['version_id'] > $row['source_version_id']
        && (int)($source['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $row['hotel_id'];
}

function assertTransferSourceJournalClear(int $sourcePublicationId): void
{
    $journal = POST_OPS.'/issue-1566-edit-existing-'.$sourcePublicationId.'.jsonl';
    requirePost(!file_exists($journal) && !is_link($journal), 'transfer_source_editor_requires_readback');
}

function transferSource(PDO $pdo, ChannelPostRegistryService $registry, array $row, bool $checkAdvanced = false): array
{
    assertTransferSourceJournalClear($row['source_publication_id']);
    $source = $registry->publication($row['source_publication_id']);
    if ($checkAdvanced && transferSourceRevisionAdvanced($source, $row)) {
        throw new RuntimeException('transfer_source_revision_advanced');
    }
    requirePost(is_array($source) && $source['project_key'] === 'anytour' && $source['platform'] === 'telegram'
        && $source['bot_key'] === 'anyru_bot' && $source['channel_id'] === '-1002262666616'
        && (int)$source['channel']['id'] === 10 && $source['message_id'] === $row['source_message_id']
        && $source['version_id'] === $row['source_version_id'] && $source['state'] === 'sent'
        && hash_equals($row['source_content_hash'], $source['content_hash'])
        && hash_equals($row['source_caption_sha256'], hash('sha256', $source['snapshot']['text']))
        && (int)($source['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $row['hotel_id'],
        'transfer_source_version_changed');
    $media = $source['snapshot']['attachments'] ?? [];
    requirePost(count($media) === 1 && ($media[0]['type'] ?? '') === 'image'
        && ($media[0]['provider'] ?? '') === 'telegram'
        && is_string($media[0]['telegram_file_id'] ?? null) && is_string($media[0]['file_unique_id'] ?? null)
        && hash_equals($row['source_file_id_sha256'], hash('sha256', $media[0]['telegram_file_id']))
        && hash_equals($row['source_file_unique_id_sha256'], hash('sha256', $media[0]['file_unique_id'])),
        'transfer_source_photo_changed');
    $q = $pdo->prepare("SELECT COUNT(*) FROM post_versions WHERE publication_id=? AND "
        ."(state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)");
    $q->execute([$row['source_publication_id']]);
    requirePost((int)$q->fetchColumn() === 0, 'transfer_source_writer_held'); $q->closeCursor();
    $resolved = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $source['start_payload']);
    requirePost(is_array($resolved) && $resolved['publication_id'] === $source['publication_id']
        && $resolved['version_id'] === $source['version_id'], 'transfer_source_token_changed');
    return $source;
}

function transferNoTarget(PDO $pdo, array $row): void
{
    $q = $pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=6 AND external_message_id=? LIMIT 2');
    $q->execute([$row['target_message_id']]);
    requirePost($q->fetchAll(PDO::FETCH_COLUMN) === [], 'transfer_target_identity_exists'); $q->closeCursor();
    transferNoDuplicateHotel($pdo, $row);
}

function transferNoDuplicateHotel(PDO $pdo, array $row, int $ownPublicationId = 0): void
{
    $q = $pdo->prepare("SELECT COUNT(*) FROM post_publications p JOIN post_versions v "
        ."ON v.id=p.current_version_id AND v.publication_id=p.id WHERE p.post_channel_id=6 AND p.id<>? AND "
        ."(JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id'))=? OR "
        ."JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.metadata.logical_id')) IN (?,?))");
    $q->execute([$ownPublicationId, (string)$row['hotel_id'], 'commercial-hotel-'.$row['hotel_id'].'-v1',
        'commercial-main-hotel-'.$row['hotel_id'].'-v1']);
    $count = $q->fetchColumn(); $q->closeCursor();
    requirePost((is_int($count) && $count >= 0) || (is_string($count) && ctype_digit($count)),
        'transfer_target_inventory_unavailable');
    requirePost((int)$count === 0, 'transfer_hotel_already_in_large_channel');
}

/** MySQL returns 0 for a competing owner and NULL for an error. */
function transferTargetLockAcquired(mixed $reply): bool
{
    if ($reply === 1 || $reply === '1') return true;
    if ($reply === 0 || $reply === '0') return false;
    throw new RuntimeException('transfer_target_lock_unconfirmed');
}

/** An existing operation may be isolated only when its closed journal proves it belongs to this invocation. */
function transferCurrentRunJournal(string $directory, array $row, string $digest, string $runId, string $applicationSha): array
{
    $path = $directory.'/receipt.jsonl';
    requirePost(realpath($directory) === $directory && is_dir($directory) && realpath($path) === $path && is_file($path),
        'transfer_previous_operation_do_not_replay');
    $handle = fopen($path, 'rb');
    requirePost(is_resource($handle), 'transfer_previous_operation_do_not_replay');
    try {
        requirePost(flock($handle, LOCK_SH | LOCK_NB), 'transfer_previous_operation_do_not_replay');
        clearstatcache(true, $path);
        $held = fstat($handle);
        $live = realpath($path) === $path ? lstat($path) : false;
        requirePost(is_array($held) && is_array($live) && $held['dev'] === $live['dev'] && $held['ino'] === $live['ino'],
            'transfer_previous_operation_do_not_replay');
        $raw = stream_get_contents($handle, 3_000_001);
        requirePost(is_string($raw) && strlen($raw) <= 3_000_000 && str_ends_with($raw,"\n"),
            'transfer_previous_operation_do_not_replay');
        $events = array_map(static fn(string $line) => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
            explode("\n", substr($raw, 0, -1)));
        $states = array_column($events, 'state');
        $intent = $events[0] ?? [];
        $last = end($events);
        requirePost(count($events) === 6 && $states === ['intent_saved','identity_reserved','request_prepared',
            'provider_edit_started','provider_response_saved',$last['state'] ?? '']
            && in_array($last['state'], ['native_and_registry_verified','response_saved_completion_requires_readback',
                'provider_message_id_rejected'], true)
            && $digest === RANKED_ORIGINAL_PLAN && ($intent['row'] ?? null) === $row && ($intent['plan_sha256'] ?? null) === $digest
            && ($intent['operation'] ?? null) === transferProfileOperation($digest)
            && ($intent['execution']['native_run_id'] ?? null) === $runId
            && ($intent['execution']['application_sha'] ?? null) === $applicationSha
            && ($intent['execution']['continuation_of_ranked_run_id'] ?? null) === RANKED_ORIGINAL_RUN
            && ($events[1]['plan_sha256'] ?? null) === $digest && ($events[3]['provider_write_attempts'] ?? null) === 1
            && is_array($events[4]['response'] ?? null) && ($last['provider_write_attempts'] ?? null) === 1
            && ($last['message_id'] ?? null) === $row['target_message_id'] && ($last['hotel_id'] ?? null) === $row['hotel_id']
            && ($last['ok'] ?? null) === ($last['state'] === 'native_and_registry_verified'), 'transfer_previous_operation_do_not_replay');
        $request = $events[2]['request'] ?? [];
        requirePost(($request['chat_id'] ?? null) === '-1001845835645' && (string)($request['message_id'] ?? '') === $row['target_message_id']
            && ($events[2]['request_sha256'] ?? null) === hash('sha256', json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)),
            'transfer_previous_operation_do_not_replay');
        $response = $events[4]['response'];
        $reservation = $events[1]['reservation']['publication_id'] ?? null;
        $confirmed = $last['state'] === 'native_and_registry_verified';
        requirePost(is_int($reservation) && $reservation > 0
            && ($last[$confirmed ? 'publication_id' : 'reserved_publication_id'] ?? null) === $reservation,
            'transfer_previous_operation_do_not_replay');
        $matches = match ($last['state']) {
            'native_and_registry_verified' => ($response['http'] ?? null) === 200 && ($response['transport_error'] ?? null) === false
                && ($response['data']['ok'] ?? null) === true && (string)($response['data']['result']['message_id'] ?? '') === $row['target_message_id']
                && ($last['hotel_id_verified'] ?? null) === true && ($last['original_message_id_and_date_preserved'] ?? null) === true
                && ($last['photo_caption_button_verified'] ?? null) === true,
            'provider_message_id_rejected' => transferMessageIdRejected($response),
            default => ($last['reason'] ?? null) === 'hotel_transfer_response_unconfirmed' && ($response['http'] ?? null) === 0
                && ($response['transport_error'] ?? null) === true && array_key_exists('data',$response) && $response['data'] === null,
        };
        requirePost($matches, 'transfer_previous_operation_do_not_replay');
        return ['reason'=>'transfer_current_run_journal_requires_readback','prior_journal_sha256'=>hash('sha256',$raw),
            'prior_terminal_state'=>$last['state'],'prior_publication_id'=>$reservation,
            'prior_version_id'=>$confirmed ? ($last['version_id'] ?? null) : null];
    } finally {
        fclose($handle);
    }
}

/** A closed predecessor is read, never adopted as a new provider success. */
function transferResumePrior(string $directory, array $row, string $digest, array $origin, callable $readback): array
{
    requirePost(array_keys($origin) === ['native_run_id','application_sha']
        && preg_match('/\A[1-9][0-9]{0,19}\z/D',$origin['native_run_id']) === 1
        && preg_match('/\A[a-f0-9]{40}\z/D',$origin['application_sha']) === 1,
        'transfer_resume_origin_invalid');
    $prior=transferCurrentRunJournal($directory,$row,$digest,$origin['native_run_id'],$origin['application_sha']);
    $prior['reason']='transfer_previous_run_journal_requires_readback';
    // UNKNOWN and explicit rejection have no completion, token repair or provider effect.
    $prior['prior_public_readback_verified']=false;
    if ($prior['prior_terminal_state']==='native_and_registry_verified') {
        requirePost(is_int($prior['prior_version_id'])&&$prior['prior_version_id']>0,'transfer_resume_prior_identity_invalid');
        try { $readback($prior); $prior['prior_public_readback_verified']=true; }
        catch (RuntimeException $error) { $prior['prior_readback_reason']=transferReason($error); }
    }
    return $prior;
}

/** Fresh readback of an already completed post; deliberately contains no writer. */
function transferResumeReadback(PDO $pdo, ChannelPostRegistryService $registry, array $row, string $digest, array $original): void
{
    $q=$pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=6 AND external_message_id=? LIMIT 2');
    $q->execute([$row['target_message_id']]);$ids=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();
    requirePost(count($ids)===1,'transfer_resume_registry_unconfirmed');
    $p=$registry->publication((int)$ids[0]);
    requirePost(is_array($p)&&$p['publication_id']===$original['prior_publication_id']
        &&$p['version_id']===$original['prior_version_id']&&$p['state']==='sent'&&$p['platform']==='telegram'
        &&$p['bot_key']==='anyru_bot'&&$p['message_id']===$row['target_message_id']
        &&(int)($p['snapshot']['metadata']['hotel_catalog_id']??0)===$row['hotel_id']
        &&hash('sha256',$p['snapshot']['text'])===$row['next_caption_sha256'], 'transfer_resume_registry_unconfirmed');
    $photos=$p['snapshot']['attachments']??[];
    requirePost(count($photos)===1&&($photos[0]['provider']??null)==='telegram'
        &&hash('sha256',$photos[0]['file_unique_id']??'')===$row['source_file_unique_id_sha256'],
        'transfer_resume_photo_unconfirmed');
    $button=ChannelPostButtonTransport::buttonUrl($p);
    $context=$registry->resolveToken('anytour','telegram','anyru_bot',$p['start_payload']);
    requirePost(is_array($context)&&$context['publication_id']===$p['publication_id']
        &&$context['version_id']===$p['version_id'],'transfer_resume_button_unconfirmed');
    $public=transferPublic('anytour',$row['target_message_id'],$digest);
    requirePost($public['caption_sha256']===$row['next_caption_sha256']&&$public['single_photo']
        &&$public['published_unixtime']===$row['target_published_unixtime']
        &&count($public['buttons'])===1&&$public['buttons'][0]['hotel_url']===$button
        &&$public['buttons'][0]['text']===$row['button_text'],'transfer_resume_public_unconfirmed');
    require_once dirname(__DIR__).'/hotel-posts-telegram-main19.php';
    $feed=anytourTelegramFeedOfferUrls(anytourTelegramFeedRead());$routes=anytourTelegramFeedDestinationPosts($feed);
    requirePost(($routes['tg_'.$row['hotel_id']]??null)==='https://t.me/anytour/'.$row['target_message_id'],
        'transfer_resume_route_unconfirmed');
}

function transferChannelRights(ChannelPostRegistryService $registry): array
{
    $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
    $identity = \ChannelPostRuntime::identity('telegram');
    requirePost(is_array($channel) && (int)$channel['id'] === 6 && (int)$channel['config_version'] === 2
        && $channel['source_key'] === 'tg_anytour_msk' && $channel['button_text'] === '✈️ Рассчитать на мои даты'
        && $channel['bot_url'] === 'https://t.me/anyru_bot' && ($channel['post_mode'] ?? 'append_button') === 'append_button'
        && ($identity['project_key'] ?? '') === 'anytour' && ($identity['bot_key'] ?? '') === 'anyru_bot',
        'transfer_channel_identity_changed');
    $username = false; $editorBotId = '';
    $read = static function (string $platform, string $method, string $path, array $query, ?array $body) use (&$username, &$editorBotId): array {
        requirePost($platform === 'telegram' && $method === 'POST' && $query === []
            && in_array($path, ['getMe','getChatMember','getChat'], true)
            && ($path === 'getMe' || (string)($body['chat_id'] ?? '') === '-1001845835645'),
            'transfer_rights_scope_invalid');
        $response = ChannelPostApiTransport::buttonRequest($platform, $method, $path, $query, $body);
        if ($path === 'getMe') $editorBotId = (string)($response['data']['result']['id'] ?? '');
        if ($path === 'getChat') $username = strtolower((string)($response['data']['result']['username'] ?? '')) === 'anytour';
        return $response;
    };
    $rights = (new ChannelPostButtonTransport($read))->verifyChannel($channel);
    requirePost(($rights['state'] ?? '') === 'ready' && ($rights['receipt']['write_attempts'] ?? null) === 0
        && $username, 'transfer_native_rights_unconfirmed');
    $response = ChannelPostApiTransport::buttonRequest('telegram', 'POST', 'getChat', [],
        ['chat_id'=>'-1002262666616']);
    $source = $response['data']['result'] ?? [];
    requirePost(($response['http'] ?? 0) === 200 && empty($response['transport_error'])
        && ($response['data']['ok'] ?? null) === true && ($source['type'] ?? '') === 'channel'
        && (string)($source['id'] ?? '') === '-1002262666616'
        && strtolower((string)($source['username'] ?? '')) === 'any_toour', 'transfer_source_channel_changed');
    return $channel + ['verified_editor_bot_id'=>$editorBotId];
}

/** A durable local receipt is independent of ordinary button-version attempt counters. */
function transferJournal($record, array $event): void
{
    requirePost(is_resource($record), 'transfer_journal_unavailable');
    $line = json_encode($event + ['at_utc'=>gmdate(DATE_ATOM)],
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n";
    requirePost(strlen($line) <= 3_000_000, 'transfer_journal_event_unbounded');
    for ($offset = 0; $offset < strlen($line); $offset += $written) {
        $written = fwrite($record, substr($line, $offset));
        requirePost(is_int($written) && $written > 0, 'transfer_journal_write_failed');
    }
    requirePost(fflush($record) && function_exists('fsync') && fsync($record), 'transfer_journal_sync_failed');
}

function transferReason(Throwable $error): string
{
    return $error instanceof RuntimeException && preg_match('/\A[a-z0-9_]{3,100}\z/D', $error->getMessage())
        ? $error->getMessage() : 'transfer_verification_failed';
}

/** A specific public post is missing or no longer matches its approved preimage. */
function transferLocalPublicHold(string $reason): bool
{
    return in_array($reason, [
        'public_post_missing',
        'public_identity_changed',
        'transfer_source_public_changed',
        'transfer_target_public_changed',
        'publisher_button_wave_public_changed',
        'transfer_target_keyboard_changed', 'transfer_target_keyboard_review_unconfirmed', 'transfer_target_latest_post',
    ], true);
}

/** A generic input is determined by the installed HOTEL index, never by an offset or run flag. */
function transferApprovedRankedIndex(bool|string $next): ?string
{
    return is_string($next) && $next !== RANKED_ORIGINAL_PLAN
        ? (AnyTourRankedHotelTransfer46::profile($next)['approved_index_sha256'] ?? null) : null;
}

function transferIndependentRankedExecution(string $digest, array $execution): bool
{
    if ($digest === RANKED_ORIGINAL_PLAN)
        return ($execution['continuation_of_ranked_run_id'] ?? null) === RANKED_ORIGINAL_RUN;
    $index = transferApprovedRankedIndex($digest);
    return $index !== null && ($execution['approved_index_sha256'] ?? null) === $index
        && preg_match('/\A[1-9][0-9]{0,19}\z/D', $execution['native_run_id'] ?? '') === 1
        && preg_match('/\A[a-f0-9]{40}\z/D', $execution['application_sha'] ?? '') === 1;
}

/** Prove this run's exact ambiguous write from the still-locked journal before examining shared health. */
function transferTransportLossRecorded($record, array $row, string $digest, array $execution, array $result): bool
{
    if ($result['state'] !== 'response_saved_completion_requires_readback'
        || $result['reason'] !== 'hotel_transfer_response_unconfirmed' || $result['provider_write_attempts'] !== 1
        || !is_resource($record) || !rewind($record)) return false;
    $path = stream_get_meta_data($record)['uri'] ?? '';
    clearstatcache(true, $path);
    $held = fstat($record);
    $live = realpath($path) === $path ? lstat($path) : false;
    if (!is_array($held) || !is_array($live) || $held['dev'] !== $live['dev'] || $held['ino'] !== $live['ino']) return false;
    $raw = stream_get_contents($record, 3_000_001);
    if (!is_string($raw) || strlen($raw) > 3_000_000 || !str_ends_with($raw, "\n")) return false;
    $events = array_map(static fn(string $line) => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
        explode("\n", substr($raw, 0, -1)));
    if (array_column($events, 'state') !== ['intent_saved','identity_reserved','request_prepared',
        'provider_edit_started','provider_response_saved','response_saved_completion_requires_readback']) return false;
    [$intent,$reserved,$prepared,$attempt,$response,$terminal] = $events;
    unset($terminal['at_utc']);
    $request = $prepared['request'] ?? [];
    return transferIndependentRankedExecution($digest, $execution)
        && $intent['execution'] === $execution && $intent['row'] === $row && $intent['plan_sha256'] === $digest
        && $intent['operation'] === transferProfileOperation($digest) && $reserved['plan_sha256'] === $digest
        && ($reserved['reservation']['publication_id'] ?? null) === $result['reserved_publication_id']
        && ($request['chat_id'] ?? null) === '-1001845835645'
        && (string)($request['message_id'] ?? '') === $row['target_message_id']
        && $prepared['request_sha256'] === hash('sha256', json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
        && $attempt['provider_write_attempts'] === 1 && ($response['response']['http'] ?? null) === 0
        && ($response['response']['transport_error'] ?? null) === true && array_key_exists('data', $response['response'])
        && $response['response']['data'] === null && $terminal === $result;
}

function transferCheckSharedAccess($record, array $row, string $digest, array $effects, array $result): array
{
    if (!isset($effects['recheck_after_transport_loss'])
        || !transferTransportLossRecorded($record, $row, $digest, $effects['context'], $result)) return $result;
    try {
        $effects['recheck_after_transport_loss']();
        $result['shared_access_rechecked'] = true;
    } catch (Throwable $error) {
        $result['shared_access_error'] = transferReason($error);
    }
    return $result;
}


/**
 * The operation journal is append-only. Injectable internal effects allow the
 * production control flow to be tested without bootstrapping runtime credentials.
 */
function transferExecuteRow(array $row, string $planDigest, array $effects, string $operations = POST_OPS, bool|string $next = false): array
{
    $publisherWave = AnyTourPublisherLegacyPhotoWave::supports($planDigest);
    $approved = $publisherWave ? AnyTourPublisherLegacyPhotoWave::row($planDigest, $row['target_message_id']) : null;
    $pairs = $publisherWave ? [] : transferProfilePairs($next);
    if (is_string($next)) requirePost(hash_equals($next, $planDigest), 'transfer_ranked_digest_changed');
    foreach (['reserve','prepare','assert','request','complete','runtime'] as $name) {
        requirePost(isset($effects[$name]) && is_callable($effects[$name]), 'transfer_effects_invalid');
    }
    $scopeMatches = $publisherWave ? ($approved['hotel_id'] ?? null) === $row['hotel_id']
        : ($pairs[$row['hotel_id']]['target'] ?? null) === $row['target_message_id'];
    requirePost($scopeMatches && realpath($operations) === $operations, 'transfer_operation_scope_invalid');
    $independentRow = ($effects['context']['continuation_of_ranked_run_id'] ?? null) === RANKED_ORIGINAL_RUN
        || transferIndependentRankedExecution($planDigest, $effects['context'] ?? []);
    $operation = 'anytour-issue1566-historical-tg-media-'.$row['target_message_id'].'-v1';
    $directory = $operations.'/'.$operation;
    $record = null; $attempts = 0; $responseSaved = false; $reservation = null;
    $base = ['hotel_id'=>$row['hotel_id'], 'message_id'=>$row['target_message_id'],
        'url'=>'https://t.me/anytour/'.$row['target_message_id'], 'operation'=>$operation];
    try {
        requirePost(!file_exists($directory) && !is_link($directory), 'transfer_previous_operation_do_not_replay');
        requirePost(mkdir($directory, 0700), 'transfer_operation_creation_failed');
        $record = fopen($directory.'/receipt.jsonl', 'x+b');
        requirePost(is_resource($record) && flock($record, LOCK_EX | LOCK_NB), 'transfer_journal_unavailable');
        $profileOperation = $publisherWave ? AnyTourPublisherLegacyPhotoWave::OPERATION : transferProfileOperation($next);
        transferJournal($record, ['state'=>'intent_saved','operation'=>$profileOperation,
            'plan_sha256'=>$planDigest,'row'=>$row,'execution'=>$effects['context'] ?? []]);
        $reservation = $effects['reserve']();
        transferJournal($record, ['state'=>'identity_reserved','plan_sha256'=>$planDigest,
            'reservation'=>$reservation]);
        $prepared = $effects['prepare']($reservation);
        requirePost(is_array($prepared) && array_keys($prepared) === ['body','evidence']
            && is_array($prepared['body']) && is_array($prepared['evidence']), 'transfer_prepared_evidence_invalid');
        $body = $prepared['body'];
        $payload = $publisherWave ? ChannelPostApiTransport::publisherMediaPilotPayload($body, $planDigest)
            : ChannelPostApiTransport::hotelMediaPayload('-1001845835645', $row['target_message_id'], $body, $next);
        requirePost(is_array($payload), 'transfer_media_payload_invalid');
        if ($publisherWave) unset($payload['photo']['base64']);
        transferJournal($record, ['state'=>'request_prepared','request'=>$payload,'evidence'=>$prepared['evidence'],
            'request_sha256'=>hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))]);
        $effects['runtime']();
        $effects['assert']($reservation);
        $markStarted = static function () use ($record, &$attempts): void {
            requirePost($attempts === 0, 'transfer_previous_operation_do_not_replay');
            transferJournal($record, ['state'=>'provider_edit_started','provider_write_attempts'=>1]);
            $attempts = 1;
        };
        // Exactly one call. No retry, alternate method, button worker or fallback.
        if ($publisherWave) {
            $response = $effects['request']($body, $markStarted);
        } else {
            $markStarted();
            $response = $effects['request']($body);
        }
        requirePost($attempts === 1, 'transfer_provider_attempt_unconfirmed');
        requirePost(is_array($response), 'transfer_provider_response_invalid');
        transferJournal($record, ['state'=>'provider_response_saved','response'=>$response]);
        $responseSaved = true;
        $effects['runtime']();
        $maySkipRejection = ($effects['context']['continuation_of_native_run_id'] ?? null) === ORIGINAL_NEXT_TRANSFER_RUN
            || $independentRow || $publisherWave;
        if ($maySkipRejection
            && transferMessageIdRejected($response)) {
            $result = $base + ['ok'=>false,'state'=>'provider_message_id_rejected','provider_write_attempts'=>1,
                'reserved_publication_id'=>$reservation['publication_id']];
            transferJournal($record, $result);
            return $result;
        }
        $saved = null;
        for ($read = 0; $read < 3; ++$read) {
            try {
                $saved = $effects['complete']($reservation, $response);
                break;
            } catch (RuntimeException $error) {
                // Re-read only a matching zero-write native observer claim.
                // The same saved response is used; the provider is never called again.
                if ($error->getMessage() !== 'hotel_transfer_native_claim_busy' || $read === 2) throw $error;
                usleep(200000);
            }
        }
        requirePost(is_array($saved) && $saved['state'] === 'sent'
            && $saved['message_id'] === $row['target_message_id']
            && (int)($saved['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $row['hotel_id'],
            'transfer_completion_unconfirmed');
        $effects['runtime']();
        $result = $base + ['ok'=>true,'state'=>'native_and_registry_verified',
            'provider_write_attempts'=>1,'publication_id'=>$saved['publication_id'],
            'version_id'=>$saved['version_id'],'content_hash'=>$saved['content_hash'],
            'button_url'=>ChannelPostButtonTransport::buttonUrl($saved),
            'hotel_id_verified'=>true,'photo_caption_button_verified'=>true,
            'original_message_id_and_date_preserved'=>true];
        if ($publisherWave) $result += array_intersect_key($saved, array_flip(['public_readback_verified','public_readback_reason']));
        transferJournal($record, $result);
        return $result;
    } catch (Throwable $error) {
        $result = $base + ['ok'=>false,'state'=>$attempts
            ? ($responseSaved ? 'response_saved_completion_requires_readback' : 'provider_outcome_unknown')
            : 'held_before_provider','reason'=>transferReason($error),'provider_write_attempts'=>$attempts];
        if (is_array($reservation)) $result['reserved_publication_id'] = $reservation['publication_id'] ?? null;
        if (is_resource($record)) {
            try {
                transferJournal($record, $result);
                if ($independentRow
                    && $result['reason'] === 'transfer_source_revision_advanced' && $attempts === 0
                    && is_int($result['reserved_publication_id'] ?? null) && $result['reserved_publication_id'] > 0) {
                    $result['source_revision_hold_recorded'] = true;
                }
                if ($independentRow
                    && transferLocalPublicHold($result['reason']) && $attempts === 0
                    && is_int($result['reserved_publication_id'] ?? null) && $result['reserved_publication_id'] > 0) {
                    $result['local_prewrite_hold_recorded'] = true;
                }
                $result = transferCheckSharedAccess($record, $row, $planDigest, $effects, $result);
            } catch (Throwable $ignored) {
                // The target remains held. Failure to prove the journal or shared health stops the batch.
            }
        }
        return $result;
    } finally {
        if (is_resource($record)) fclose($record);
    }
}

function selectRemainingTransferRows(array $plan): array
{
    requirePost(($plan['operation'] ?? null) === NEXT_TRANSFER_OPERATION
        && array_column($plan['rows'], 'hotel_id') === [800,408,466]
        && array_column($plan['rows'], 'target_message_id') === ['1588','997','1101'],
        'transfer_remaining_scope_invalid');
    $plan['operation'] = REMAINING_TRANSFER_OPERATION;
    $plan['rows'] = array_slice($plan['rows'], 1);
    return $plan;
}

/** This exact saved negative answer proves that Telegram made no edit to the requested post. */
function transferMessageIdRejected(array $response): bool
{
    return ($response['http'] ?? null) === 400 && ($response['transport_error'] ?? null) === false
        && ($response['data']['ok'] ?? null) === false && ($response['data']['error_code'] ?? null) === 400
        && ($response['data']['description'] ?? null) === 'Bad Request: MESSAGE_ID_INVALID';
}

const PUBLISHER_KEYBOARD_PLAN = 'config/anytour_publisher_keyboard_pilot_20261125.json';
const PUBLISHER_KEYBOARD_DIGEST = 'a92092aed3523efd38931a8a32f1b78db3d3946c3e449e7d4d4f0a781d1dbca1';

/** A new owner-authorized publisher experiment, never a replay of the media transfer. */
function publisherKeyboardPlan(string $root, string $digest): array
{
    requirePost(hash_equals(PUBLISHER_KEYBOARD_DIGEST, $digest), 'publisher_pilot_approval_changed');
    $raw = file_get_contents($root.'/'.PUBLISHER_KEYBOARD_PLAN, false, null, 0, 4097);
    requirePost(is_string($raw) && hash_equals($digest, hash('sha256', $raw)), 'publisher_pilot_plan_changed');
    return json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
}

/** Authenticate the consumed attempt without changing its receipt or reservation. */
function publisherKeyboardParent(string $raw, array $plan): array
{
    requirePost(strlen($raw) <= 3_000_000 && str_ends_with($raw, "\n")
        && hash_equals($plan['parent_receipt_sha256'], hash('sha256', $raw)), 'publisher_pilot_parent_changed');
    $events = array_map(static fn(string $line): array => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
        explode("\n", substr($raw, 0, -1)));
    requirePost(array_column($events, 'state') === ['intent_saved','identity_reserved','request_prepared',
        'provider_edit_started','provider_response_saved','provider_message_id_rejected']
        && ($events[0]['execution']['native_run_id'] ?? null) === $plan['parent_run_id']
        && ($events[0]['execution']['application_sha'] ?? null) === $plan['parent_application_sha']
        && ($events[0]['plan_sha256'] ?? null) === $plan['parent_plan_sha256']
        && ($events[0]['row']['target_message_id'] ?? null) === '1047'
        && ($events[1]['reservation']['publication_id'] ?? null) === $plan['publication_id']
        && ($events[1]['reservation']['target_message_id'] ?? null) === '1047'
        && ($events[3]['provider_write_attempts'] ?? null) === 1
        && transferMessageIdRejected($events[4]['response'] ?? [])
        && ($events[5]['provider_write_attempts'] ?? null) === 1, 'publisher_pilot_parent_unconfirmed');
    return $events[1]['reservation'];
}

/** Public URL buttons only. Unknown button types/rows are a refusal, not an empty keyboard. */
function publisherKeyboardPublic(string $archive, string $embedded, array $plan): array
{
    $profile = $plan['parent_plan_sha256'];
    $post = parseTransferPublic($archive, 'anytour', '1047', $profile);
    $embed = parseTransferPublic($embedded, 'anytour', '1047', $profile);
    foreach ([$post, $embed] as $observed) {
        requirePost($observed['single_photo'] === true
            && $observed['published_unixtime'] === $plan['target_published_unixtime']
            && $observed['caption_sha256'] === $plan['target_caption_sha256']
            && $observed['photo_marker_sha256'] === $plan['target_photo_marker_sha256'], 'publisher_pilot_preimage_changed');
    }
    $post['reply_markup'] = ['inline_keyboard'=>transferPublicUrlKeyboard($archive, '1047', false,
        'publisher_pilot_keyboard_unsupported')];
    return $post;
}

function transferPublicUrlKeyboard(string $body, string $message, bool $allowEmpty, string $reason): array
{
    $doc = new DOMDocument('1.0', 'UTF-8');
    requirePost(@$doc->loadHTML('<?xml encoding="UTF-8">'.$body, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING),
        $reason);
    $xp = new DOMXPath($doc);
    $cls = static fn(string $c): string => 'contains(concat(" ",normalize-space(@class)," ")," '.$c.' ")';
    $nodes = $xp->query('//*[@data-post="anytour/'.$message.'"]');
    requirePost($nodes && $nodes->length === 1, $reason);
    $node = $nodes->item(0);
    $rows = $xp->query('.//*['.$cls('tgme_widget_message_inline_row').']', $node);
    $all = $xp->query('.//*['.$cls('tgme_widget_message_inline_button').']', $node);
    $wrappers = $xp->query('.//*['.$cls('tgme_widget_message_inline_keyboard').']', $node);
    if ($allowEmpty && $rows && $rows->length === 0 && $all && $all->length === 0) {
        requirePost($wrappers && $wrappers->length === 0, $reason);
        return [];
    }
    requirePost($wrappers && $wrappers->length === 1 && $rows && $rows->length > 0 && $rows->length <= 3
        && $xp->query('./*', $wrappers->item(0))->length === $rows->length
        && $all && $all->length > 0 && $all->length <= 3, $reason);
    $keyboard = []; $count = 0;
    foreach ($rows as $row) {
        $buttons = $xp->query('./*['.$cls('tgme_widget_message_inline_button').']', $row);
        requirePost($row->parentNode->isSameNode($wrappers->item(0))
            && $buttons && $buttons->length > 0 && $buttons->length <= 3
            && $xp->query('./*', $row)->length === $buttons->length, $reason);
        $items = [];
        foreach ($buttons as $button) {
            $url = $button->getAttribute('href');
            $text = trim($button->textContent);
            // Telegram's public URL button adds this browser-only confirmation.
            // Preserve the href; never execute JavaScript or accept other handlers.
            $onclick = $button->hasAttribute('onclick') ? $button->getAttribute('onclick') : null;
            requirePost(strtolower($button->nodeName) === 'a' && $button->hasAttribute('href')
                && preg_match('/(?:^|\s)url_button(?:\s|$)/D', $button->getAttribute('class')) === 1
                && ($onclick === null || $onclick === "return confirm('Open this link?\\n\\n'+this.href);")
                && $text !== '' && mb_check_encoding($text, 'UTF-8')
                && mb_strlen($text, 'UTF-8') <= 120 && preg_match('/[\x00-\x1f\x7f]/u', $text) === 0
                && preg_match('~\Ahttps://[^\s<>"\x00-\x1f]{1,2000}\z~uD', $url) === 1,
                $reason);
            $parsed = parse_url($url);
            requirePost(is_array($parsed) && isset($parsed['host']) && !isset($parsed['user']) && !isset($parsed['pass'])
                && !isset($parsed['port']), $reason);
            $items[] = ['text'=>$text, 'url'=>$url]; $count++;
        }
        $keyboard[] = $items;
    }
    requirePost($count === $all->length, $reason);
    return $keyboard;
}

function publisherKeyboardBody(array $before, array $plan): array
{
    $markup = $before['reply_markup'];
    $text = $markup['inline_keyboard'][0][0]['text'];
    requirePost(!str_ends_with($text, $plan['label_suffix']), 'publisher_pilot_already_changed');
    $markup['inline_keyboard'][0][0]['text'] = $text.$plan['label_suffix'];
    return ['chat_id'=>'-1001845835645', 'message_id'=>1047, 'reply_markup'=>$markup];
}

/** A markup result is deliberately not a hotel/media-transfer receipt. */
function publisherKeyboardResponse(array $response, array $body, array $plan): string
{
    if (transferMessageIdRejected($response)) return 'provider_message_id_rejected';
    if (($response['transport_error'] ?? null) === false && ($response['http'] ?? null) === 400
        && ($response['data']['ok'] ?? null) === false && ($response['data']['error_code'] ?? null) === 400
        && str_starts_with((string)($response['data']['description'] ?? ''), 'Bad Request: message is not modified'))
        return 'message_not_modified';
    $message = $response['data']['result'] ?? [];
    requirePost(($response['http'] ?? null) === 200 && ($response['transport_error'] ?? null) === false
        && ($response['data']['ok'] ?? null) === true && is_array($message)
        && (string)($message['chat']['id'] ?? '') === '-1001845835645' && ($message['chat']['type'] ?? '') === 'channel'
        && strtolower((string)($message['chat']['username'] ?? '')) === 'anytour'
        && ($message['message_id'] ?? null) === 1047 && ($message['date'] ?? null) === $plan['target_published_unixtime']
        && is_string($message['caption'] ?? null) && hash('sha256', $message['caption']) === $plan['target_caption_sha256']
        && !empty($message['photo']) && empty($message['media_group_id']) && !isset($message['video'])
        && !isset($message['text']) && ($message['reply_markup'] ?? null) === $body['reply_markup'],
        'publisher_pilot_response_unconfirmed');
    return 'native_keyboard_edit_accepted';
}

/** Testable once-only control flow; the caller holds the existing target and PRICE locks. */
function publisherKeyboardExecute(array $plan, array $before, array $body, array $effects, string $directory): array
{
    $base = ['schema'=>1, 'operation'=>$plan['operation'], 'plan_sha256'=>PUBLISHER_KEYBOARD_DIGEST,
        'message_id'=>'1047', 'url'=>'https://t.me/anytour/1047', 'full_transfer'=>false,
        'supplier_requests'=>0, 'bot_starts'=>0] + $effects['context'];
    $record = null; $attempts = 0; $responseSaved = false;
    try {
        requirePost($body === publisherKeyboardBody($before, $plan), 'publisher_pilot_payload_changed');
        requirePost(realpath($directory) === $directory && !is_link($directory), 'publisher_pilot_directory_changed');
        $path = $directory.'/publisher-keyboard-20261125.jsonl';
        requirePost(!file_exists($path) && !is_link($path), 'publisher_pilot_previous_attempt_do_not_replay');
        $effects['assert']();
        $mask = umask(0077);
        try { $record = @fopen($path, 'x+b'); } finally { umask($mask); }
        requirePost(is_resource($record) && flock($record, LOCK_EX | LOCK_NB), 'publisher_pilot_journal_unavailable');
        transferJournal($record, ['state'=>'intent_saved', 'context'=>$base,
            'parent_receipt_sha256'=>$plan['parent_receipt_sha256'], 'publisher'=>$effects['publisher'],
            'preimage'=>$before, 'request'=>$body]);
        $directoryStream = @fopen($directory, 'rb');
        requirePost(is_resource($directoryStream), 'publisher_pilot_journal_unavailable');
        try { requirePost(fsync($directoryStream), 'publisher_pilot_journal_unavailable'); }
        finally { fclose($directoryStream); }
        $effects['assert']();
        transferJournal($record, ['state'=>'provider_edit_started', 'provider_write_attempts'=>1]);
        $attempts = 1;
        $response = $effects['request']($body);
        requirePost(is_array($response), 'publisher_pilot_response_unconfirmed');
        transferJournal($record, ['state'=>'provider_response_saved', 'response'=>$response]);
        $responseSaved = true;
        $state = publisherKeyboardResponse($response, $body, $plan);
        $after = $effects['readback']();
        requirePost($after['reply_markup'] === ($state === 'native_keyboard_edit_accepted'
            ? $body['reply_markup'] : $before['reply_markup']), 'publisher_pilot_public_keyboard_unconfirmed');
        foreach (['caption_sha256','photo_marker_sha256','published_unixtime'] as $key)
            requirePost($after[$key] === $before[$key], 'publisher_pilot_public_content_changed');
        $effects['parent_unchanged']();
        $ok = $state === 'native_keyboard_edit_accepted';
        $result = $base + ['ok'=>$ok, 'state'=>$ok ? 'publisher_keyboard_verified' : $state,
            'provider_write_attempts'=>1, 'publisher'=>$effects['publisher'],
            'caption_preserved'=>true, 'photo_preserved'=>true, 'date_preserved'=>true,
            'button_urls_preserved'=>true, 'parent_receipt_preserved'=>true,
            'before_keyboard'=>$before['reply_markup'], 'after_keyboard'=>$after['reply_markup'],
            'native_response_sha256'=>hash('sha256', json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))];
        transferJournal($record, $result);
        return $result;
    } catch (Throwable $error) {
        $result = $base + ['ok'=>false, 'state'=>$attempts ? ($responseSaved ? 'response_saved_requires_readback'
            : 'provider_outcome_unknown') : 'held_before_provider', 'reason'=>transferReason($error),
            'provider_write_attempts'=>$attempts];
        // A later public read failure must not hide the already classified answer
        // to this single Telegram edit. Unknown responses remain unclassified.
        if ($responseSaved && isset($state)) $result['native_state'] = $state;
        if ($responseSaved && isset($response['data']['error_code']) && is_int($response['data']['error_code'])) {
            $result['telegram_error_code'] = $response['data']['error_code'];
            $description = $response['data']['description'] ?? '';
            if (is_string($description) && mb_check_encoding($description, 'UTF-8') && strlen($description) <= 512
                && preg_match('/[\x00-\x1f\x7f]/u', $description) === 0) $result['telegram_description'] = $description;
        }
        if (is_resource($record)) {
            try { transferJournal($record, $result); } catch (Throwable $ignored) {}
        }
        return $result;
    } finally { if (is_resource($record)) fclose($record); }
}

function publisherKeyboardParentFile(string $path, array $plan): array
{
    clearstatcache(true, $path);
    requirePost(realpath($path) === $path && is_file($path) && !is_link($path), 'publisher_pilot_parent_changed');
    $raw = file_get_contents($path, false, null, 0, 3_000_001);
    requirePost(is_string($raw), 'publisher_pilot_parent_changed');
    return publisherKeyboardParent($raw, $plan);
}

function publisherKeyboardReservation(PDO $pdo, array $reservation): void
{
    $q = $pdo->prepare('SELECT id,post_channel_id,source_id,external_message_id,start_payload,current_version_id,observed_revision_ms,telegram_sequence FROM post_publications WHERE post_channel_id=6 AND external_message_id=?');
    $q->execute(['1047']); $rows = $q->fetchAll(PDO::FETCH_ASSOC); $q->closeCursor();
    requirePost(count($rows) === 1 && (int)$rows[0]['id'] === 3847
        && (int)$rows[0]['source_id'] === $reservation['source_id']
        && $rows[0]['start_payload'] === $reservation['start_payload']
        && $rows[0]['current_version_id'] === null && $rows[0]['observed_revision_ms'] === null
        && $rows[0]['telegram_sequence'] === null, 'publisher_pilot_reservation_changed');
    foreach (['post_versions'=>'publication_id', 'post_observations'=>'publication_id'] as $table=>$column) {
        $q = $pdo->prepare('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.'=?');
        $q->execute([3847]); $count = (int)$q->fetchColumn(); $q->closeCursor();
        requirePost($count === 0, 'publisher_pilot_reservation_changed');
    }
}

/** One saved-publisher call, using the installed editor's existing locks and private journal. */
/** Resolve the explicitly confirmed account only; no fallback to another administrator. */
function publisherKeyboardActor(PDO $pdo, callable $mayConfigure): int
{
    $login = 'manager';
    $q = $pdo->prepare("SELECT DISTINCT m.id,m.login FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id JOIN projects p ON p.id=mp.project_id WHERE m.login=? AND m.role='admin' AND m.is_active=1 AND p.project_key='anytour' AND p.is_active=1 ORDER BY m.id LIMIT 2");
    $q->execute([$login]);
    $actors = $q->fetchAll(PDO::FETCH_ASSOC);
    $q->closeCursor();
    requirePost(count($actors) === 1 && $actors[0]['login'] === $login && (int)$actors[0]['id'] > 0,
        'publisher_pilot_owner_account_unconfirmed');
    $actor = (int)$actors[0]['id'];
    requirePost($mayConfigure($actor) === true, 'publisher_pilot_owner_access_unconfirmed');
    return $actor;
}

function applyPublisherKeyboardPilot(string $root, string $digest, string $applicationSha, string $nativeRunId): array
{
    $plan = publisherKeyboardPlan($root, $digest);
    requirePost(preg_match('/\A[1-9][0-9]{0,19}\z/D', $nativeRunId) === 1
        && $nativeRunId !== $plan['parent_run_id'], 'publisher_pilot_run_invalid');
    transferRuntime($root, $applicationSha);
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/AnyTourPublisherBotConnection.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour' && realpath(POST_OPS) === POST_OPS,
        'publisher_pilot_runtime_changed');
    $directory = POST_OPS.'/anytour-issue1566-historical-tg-media-1047-v1';
    requirePost(realpath($directory) === $directory && !is_link($directory), 'publisher_pilot_directory_changed');
    $parentPath = $directory.'/receipt.jsonl';
    $reservation = publisherKeyboardParentFile($parentPath, $plan);
    requirePost(!file_exists($directory.'/publisher-keyboard-20261125.jsonl')
        && !is_link($directory.'/publisher-keyboard-20261125.jsonl'), 'publisher_pilot_previous_attempt_do_not_replay');
    $read = static function () use ($plan): array {
        return publisherKeyboardPublic(
            transferReadBytes('https://t.me/s/anytour?before=1048', $plan['parent_plan_sha256']),
            transferReadBytes('https://t.me/anytour/1047?embed=1&mode=tme', $plan['parent_plan_sha256']), $plan);
    };
    $before = $read();
    $body = publisherKeyboardBody($before, $plan);
    $pdo = ConversationDb::connection();
    requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(),
        'publisher_pilot_native_database_required');
    $registry = new ChannelPostRegistryService($pdo);
    $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
    requirePost(is_array($channel) && (int)$channel['id'] === 6 && (int)$channel['config_version'] === 2,
        'publisher_pilot_channel_changed');
    $connection = new \AnyTourPublisherBotConnection();
    // The original owner push is authenticated before SSH; the owner confirmed
    // the exact account for this pilot. The credential lease rechecks its ACL.
    $actor = publisherKeyboardActor($pdo, static fn(int $id): bool => $connection->mayConfigure($id));
    $status = $connection->status($actor);
    requirePost($status['configured'] === true && $status['username'] === 'ANYTOURBOT_bot', 'publisher_pilot_not_configured');
    $pricePath = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    requirePost(realpath($pricePath) === $pricePath && is_file($pricePath) && !is_link($pricePath), 'publisher_pilot_price_lease_unknown');
    $price = fopen($pricePath, 'rb');
    requirePost(is_resource($price), 'publisher_pilot_price_lease_unknown');
    $locked = false;
    try {
        requirePost(flock($price, LOCK_EX | LOCK_NB), 'publisher_pilot_content_editor_busy');
        $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
        $q->execute(['anytour-issue1566-historical-tg-media-1047-v1']);
        $locked = transferTargetLockAcquired($q->fetchColumn()); $q->closeCursor();
        requirePost($locked, 'publisher_pilot_target_editor_busy');
        $assert = static function () use ($root, $applicationSha, $pdo, $registry, $channel, $parentPath, $plan, $reservation): void {
            transferRuntime($root, $applicationSha);
            requirePost(publisherKeyboardParentFile($parentPath, $plan) === $reservation, 'publisher_pilot_parent_changed');
            requirePost($registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645') === $channel,
                'publisher_pilot_channel_changed');
            publisherKeyboardReservation($pdo, $reservation);
        };
        $assert();
        return $connection->withPublisherKeyboardPilot($actor, (int)$status['version'], $body,
            static function (array $publisher, callable $request) use ($plan, $before, $body, $read, $assert,
                $root, $applicationSha, $nativeRunId, $directory, $parentPath, $reservation, $channel): array {
                $proof = (new ChannelPostButtonTransport($request))->verifyPublisher($channel, $publisher);
                requirePost(($proof['state'] ?? '') === 'ready' && ($proof['receipt']['write_attempts'] ?? null) === 0,
                    'publisher_pilot_channel_rights_unconfirmed');
                $fresh = $read();
                requirePost($fresh['reply_markup'] === $before['reply_markup'], 'publisher_pilot_keyboard_changed');
                $effects = ['context'=>['application_sha'=>$applicationSha, 'native_run_id'=>$nativeRunId],
                    'publisher'=>$publisher, 'assert'=>$assert,
                    'request'=>static fn(array $payload): array => $request('telegram', 'POST', 'editMessageReplyMarkup', [], $payload),
                    'readback'=>$read,
                    'parent_unchanged'=>static function () use ($parentPath, $plan, $reservation, $root, $applicationSha): void {
                        requirePost(publisherKeyboardParentFile($parentPath, $plan) === $reservation, 'publisher_pilot_parent_changed');
                        transferRuntime($root, $applicationSha);
                    }];
                return publisherKeyboardExecute($plan, $before, $body, $effects, $directory);
            }, true);
    } finally {
        if ($locked) {
            try { $q = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute(['anytour-issue1566-historical-tg-media-1047-v1']); $q->closeCursor(); }
            catch (Throwable $ignored) {}
        }
        fclose($price);
    }
}

const PUBLISHER_MEDIA_PLAN = 'config/anytour_publisher_media_pilot_20261126.json';
const PUBLISHER_MEDIA_DIGEST = '9369f02e77625e5e37308861980694f835d383f473cf7a6ea38dc23a31951feb';

/** Reuse the approved caption and exact saved photo; never rearm the rejected operation. */
function publisherMediaPlan(string $root, string $digest): array
{
    requirePost(hash_equals(PUBLISHER_MEDIA_DIGEST, $digest), 'publisher_media_approval_changed');
    $raw = file_get_contents($root.'/'.PUBLISHER_MEDIA_PLAN, false, null, 0, 4097);
    requirePost(is_string($raw) && hash_equals($digest, hash('sha256', $raw)), 'publisher_media_plan_changed');
    $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $parent = file_get_contents($root.'/config/anytour_ranked_pairs_45552458333.json', false, null, 0, 64001);
    requirePost(is_string($parent) && hash_equals($plan['parent_plan_sha256'], hash('sha256', $parent)), 'publisher_media_parent_plan_changed');
    $rows = json_decode($parent, true, 16, JSON_THROW_ON_ERROR)['rows'];
    $selected = array_values(array_filter($rows, static fn(array $row): bool => $row['hotel_id'] === 2514));
    requirePost(count($selected) === 1 && $selected[0]['target_message_id'] === '1058'
        && $selected[0]['next_caption_sha256'] === $plan['next_caption_sha256'], 'publisher_media_row_changed');
    $plan['parent_row'] = $selected[0];
    $photo = file_get_contents($root.'/'.$plan['photo_path'], false, null, 0, $plan['photo_bytes'] + 1);
    requirePost(is_string($photo) && strlen($photo) === $plan['photo_bytes']
        && hash_equals($plan['photo_sha256'], hash('sha256', $photo)), 'publisher_media_photo_changed');
    return $plan;
}

function publisherMediaParent(string $raw, array $plan): array
{
    requirePost(strlen($raw) <= 3_000_000 && str_ends_with($raw, "\n")
        && hash_equals($plan['parent_receipt_sha256'], hash('sha256', $raw)), 'publisher_media_parent_changed');
    $events = array_map(static fn(string $line): array => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
        explode("\n", substr($raw, 0, -1)));
    requirePost(array_column($events, 'state') === ['intent_saved','identity_reserved','request_prepared',
        'provider_edit_started','provider_response_saved','provider_message_id_rejected']
        && ($events[0]['execution']['native_run_id'] ?? null) === $plan['parent_run_id']
        && ($events[0]['execution']['application_sha'] ?? null) === $plan['parent_application_sha']
        && ($events[0]['plan_sha256'] ?? null) === $plan['parent_plan_sha256']
        && ($events[0]['row'] ?? null) === $plan['parent_row']
        && ($events[1]['reservation']['publication_id'] ?? null) === 3848
        && ($events[1]['reservation']['target_message_id'] ?? null) === '1058'
        && ($events[3]['provider_write_attempts'] ?? null) === 1
        && transferMessageIdRejected($events[4]['response'] ?? [])
        && ($events[5]['provider_write_attempts'] ?? null) === 1, 'publisher_media_parent_unconfirmed');
    return $events[1]['reservation'];
}

/** Exact old generic URL button admission; other historical keyboards stay blocked. */
function publisherMediaPublic(string $archive, string $embedded, array $plan, ?array $request = null): array
{
    $post = parseTransferPublic($archive, 'anytour', '1058', $plan['parent_plan_sha256']);
    $embed = parseTransferPublic($embedded, 'anytour', '1058', $plan['parent_plan_sha256']);
    $markup = $request['reply_markup'] ?? $plan['target_keyboard'];
    $button = $markup['inline_keyboard'][0][0];
    $expected = [['text'=>$button['text'], 'hotel_url'=>$request === null ? null : $button['url'],
        'url_sha256'=>hash('sha256', $button['url'])]];
    foreach ([$post, $embed] as $observed) {
        requirePost($observed['single_photo'] === true
            && $observed['published_unixtime'] === $plan['target_published_unixtime']
            && $observed['caption_sha256'] === ($request === null ? $plan['target_caption_sha256'] : $plan['next_caption_sha256'])
            && ($request !== null || $observed['photo_marker_sha256'] === $plan['target_photo_marker_sha256']),
            'publisher_media_public_content_changed');
    }
    requirePost($post['buttons'] === $expected && ($embed['buttons'] === [] || $embed['buttons'] === $expected),
        'publisher_media_public_keyboard_changed');
    $post['reply_markup'] = $markup;
    return $post;
}

function publisherMediaBody(array $plan, array $reservation, string $photo): array
{
    requirePost(strlen($photo) === $plan['photo_bytes'] && hash_equals($plan['photo_sha256'], hash('sha256', $photo)),
        'publisher_media_photo_changed');
    $body = ['chat_id'=>'-1001845835645', 'message_id'=>'1058',
        'media'=>['type'=>'photo', 'media'=>'attach://hotel_photo', 'caption'=>$plan['parent_row']['next_caption'], 'caption_entities'=>[]],
        'reply_markup'=>['inline_keyboard'=>[[['text'=>'✈️ Рассчитать на мои даты', 'url'=>$reservation['button_url']]]]],
        'photo'=>['base64'=>base64_encode($photo), 'sha256'=>$plan['photo_sha256']]];
    requirePost(ChannelPostApiTransport::publisherMediaPilotPayload($body) === $body, 'publisher_media_payload_invalid');
    return $body;
}

function publisherMediaEvidence(array $plan, array $body, array $publisher, string $nativeRunId): array
{
    $identity = $body;
    unset($identity['photo']);
    $identity['upload_sha256'] = $plan['photo_sha256'];
    return ['schema'=>1, 'publisher'=>$publisher, 'native_run_id'=>$nativeRunId,
        'parent_receipt_sha256'=>$plan['parent_receipt_sha256'], 'upload_sha256'=>$plan['photo_sha256'],
        'request_sha256'=>hash('sha256', json_encode($identity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))];
}

function publisherMediaResponse(array $response, array $body, array $plan): string
{
    if (transferMessageIdRejected($response)) return 'provider_message_id_rejected';
    $raw = $response['data']['result'] ?? null;
    $markup = is_array($raw) ? ($raw['reply_markup'] ?? null) : null;
    $rows = is_array($markup) ? ($markup['inline_keyboard'] ?? null) : null;
    $button = is_array($rows) ? ($rows[0][0] ?? null) : null;
    $expectedButton = $body['reply_markup']['inline_keyboard'][0][0];
    // JSON object member order is immaterial; row order, types and values are exact.
    $keyboardMatches = is_array($markup) && count($markup) === 1 && is_array($rows) && array_keys($rows) === [0]
        && is_array($rows[0]) && array_keys($rows[0]) === [0] && is_array($button) && count($button) === 2
        && ($button['text'] ?? null) === $expectedButton['text'] && ($button['url'] ?? null) === $expectedButton['url'];
    requirePost(($response['http'] ?? null) === 200 && ($response['transport_error'] ?? null) === false
        && ($response['data']['ok'] ?? null) === true && is_array($raw)
        && (string)($raw['chat']['id'] ?? '') === '-1001845835645' && ($raw['chat']['type'] ?? '') === 'channel'
        && strtolower((string)($raw['chat']['username'] ?? '')) === 'anytour' && ($raw['message_id'] ?? null) === 1058
        && ($raw['date'] ?? null) === $plan['target_published_unixtime'] && is_int($raw['edit_date'] ?? null)
        && $raw['edit_date'] > $raw['date'] && ($raw['caption'] ?? null) === $body['media']['caption']
        && ($raw['caption_entities'] ?? []) === [] && ($raw['entities'] ?? []) === []
        && $keyboardMatches, 'publisher_media_response_unconfirmed');
    $snapshot = ChannelPostIncomingAdapter::telegramSnapshot($raw);
    requirePost(is_array($snapshot) && ($snapshot['metadata']['capability'] ?? null) === 'supported'
        && empty($snapshot['metadata']['media_group_id']) && count($snapshot['attachments'] ?? []) === 1
        && ($snapshot['attachments'][0]['type'] ?? null) === 'image'
        && ($snapshot['attachments'][0]['provider'] ?? null) === 'telegram'
        && $snapshot['post_url'] === 'https://t.me/anytour/1058', 'publisher_media_response_unconfirmed');
    return 'native_media_edit_accepted';
}

/** Same editor journal and locks; one new intent after a proved final refusal, no retry. */
function publisherMediaExecute(array $plan, array $before, array $body, array $effects, string $directory): array
{
    $base = ['schema'=>1, 'operation'=>'hotel_publisher_media_pilot', 'plan_sha256'=>PUBLISHER_MEDIA_DIGEST,
        'hotel_id'=>2514, 'message_id'=>'1058', 'url'=>'https://t.me/anytour/1058',
        'supplier_requests'=>0, 'bot_starts'=>0, 'full_transfer_requested'=>true] + $effects['context'];
    $record = null; $attempts = 0; $responseSaved = false;
    try {
        $photo = base64_decode($body['photo']['base64'] ?? '', true);
        requirePost(is_string($photo) && $body === publisherMediaBody($plan, $effects['reservation'], $photo), 'publisher_media_payload_changed');
        requirePost(realpath($directory) === $directory && !is_link($directory), 'publisher_media_directory_changed');
        $path = $directory.'/publisher-media-20261126.jsonl';
        requirePost(!file_exists($path) && !is_link($path), 'publisher_media_previous_attempt_do_not_replay');
        $effects['assert']();
        $mask = umask(0077);
        try { $record = @fopen($path, 'x+b'); } finally { umask($mask); }
        requirePost(is_resource($record) && flock($record, LOCK_EX | LOCK_NB), 'publisher_media_journal_unavailable');
        $evidence = publisherMediaEvidence($plan, $body, $effects['publisher'], $effects['context']['native_run_id']);
        transferJournal($record, ['state'=>'intent_saved', 'context'=>$base, 'evidence'=>$evidence,
            'source_pin'=>$effects['source_pin'], 'reservation'=>$effects['reservation'], 'preimage'=>$before, 'request'=>$body]);
        $dir = @fopen($directory, 'rb');
        requirePost(is_resource($dir), 'publisher_media_journal_unavailable');
        try { requirePost(fsync($dir), 'publisher_media_journal_unavailable'); } finally { fclose($dir); }
        $effects['assert']();
        transferJournal($record, ['state'=>'provider_edit_started', 'provider_write_attempts'=>1]);
        $attempts = 1;
        $response = $effects['request']($body);
        requirePost(is_array($response), 'publisher_media_response_unconfirmed');
        transferJournal($record, ['state'=>'provider_response_saved', 'response'=>$response]);
        $responseSaved = true;
        $state = publisherMediaResponse($response, $body, $plan);
        if ($state !== 'native_media_edit_accepted') {
            $result = $base + ['ok'=>false, 'state'=>$state, 'native_state'=>$state, 'full_transfer'=>false, 'provider_write_attempts'=>1];
            transferJournal($record, $result);
            return $result;
        }
        $saved = $effects['complete']($response, $evidence);
        requirePost(is_array($saved) && $saved['publication_id'] === 3848 && $saved['state'] === 'sent'
            && $saved['message_id'] === '1058' && ($saved['snapshot']['metadata']['hotel_catalog_id'] ?? null) === 2514,
            'publisher_media_registry_unconfirmed');
        $public = $effects['readback']($body);
        requirePost(is_array($public) && ($public['public_photo_verified'] ?? null) === true
            && is_string($public['public_photo_sha256'] ?? null)
            && preg_match('/\A[a-f0-9]{64}\z/D', $public['public_photo_sha256']) === 1
            && is_bool($public['public_photo_matches_uploaded_bytes'] ?? null), 'publisher_media_public_photo_unconfirmed');
        $effects['parent_unchanged']();
        $result = $base + ['ok'=>true, 'state'=>'native_and_registry_verified', 'native_state'=>$state, 'full_transfer'=>true,
            'provider_write_attempts'=>1, 'publication_id'=>$saved['publication_id'], 'version_id'=>$saved['version_id'],
            'content_hash'=>$saved['content_hash'], 'button_url'=>$effects['reservation']['button_url'],
            'hotel_id_verified'=>true, 'photo_caption_button_verified'=>true, 'original_message_id_and_date_preserved'=>true,
            'parent_receipt_preserved'=>true, 'publisher'=>$effects['publisher']] + $public;
        transferJournal($record, $result);
        return $result;
    } catch (Throwable $error) {
        $result = $base + ['ok'=>false, 'state'=>$attempts ? ($responseSaved ? 'response_saved_requires_readback' : 'provider_outcome_unknown')
            : 'held_before_provider', 'full_transfer'=>false, 'reason'=>transferReason($error), 'provider_write_attempts'=>$attempts];
        if ($responseSaved && isset($state)) $result['native_state'] = $state;
        if ($responseSaved && is_int($response['data']['error_code'] ?? null)) {
            $result['telegram_error_code'] = $response['data']['error_code'];
            $description = $response['data']['description'] ?? '';
            if (is_string($description) && mb_check_encoding($description, 'UTF-8') && strlen($description) <= 512
                && preg_match('/[\x00-\x1f\x7f]/u', $description) === 0) $result['telegram_description'] = $description;
        }
        if (is_resource($record)) { try { transferJournal($record, $result); } catch (Throwable $ignored) {} }
        return $result;
    } finally { if (is_resource($record)) fclose($record); }
}

function applyPublisherMediaPilot(string $root, string $digest, string $applicationSha, string $nativeRunId): array
{
    $plan = publisherMediaPlan($root, $digest);
    requirePost(preg_match('/\A[1-9][0-9]{0,19}\z/D', $nativeRunId) === 1 && $nativeRunId !== $plan['parent_run_id'], 'publisher_media_run_invalid');
    transferRuntime($root, $applicationSha);
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/AnyTourPublisherBotConnection.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
        require_once $root.'/services/PromotedHotelPriceWriter.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour' && realpath(POST_OPS) === POST_OPS, 'publisher_media_runtime_changed');
    $directory = POST_OPS.'/anytour-issue1566-historical-tg-media-1058-v1';
    requirePost(realpath($directory) === $directory && !is_link($directory), 'publisher_media_directory_changed');
    $parentPath = $directory.'/receipt.jsonl';
    $readParent = static function () use ($parentPath, $plan): array {
        requirePost(realpath($parentPath) === $parentPath && is_file($parentPath) && !is_link($parentPath), 'publisher_media_parent_changed');
        $raw = file_get_contents($parentPath, false, null, 0, 3_000_001);
        requirePost(is_string($raw), 'publisher_media_parent_changed');
        return publisherMediaParent($raw, $plan);
    };
    $reservation = $readParent();
    requirePost(!file_exists($directory.'/publisher-media-20261126.jsonl') && !is_link($directory.'/publisher-media-20261126.jsonl'),
        'publisher_media_previous_attempt_do_not_replay');
    $readPublic = static function (?array $body = null) use ($plan): array {
        return publisherMediaPublic(transferReadBytes('https://t.me/s/anytour?before=1059', $plan['parent_plan_sha256']),
            transferReadBytes('https://t.me/anytour/1058?embed=1&mode=tme', $plan['parent_plan_sha256']), $plan, $body);
    };
    $before = $readPublic();
    $body = publisherMediaBody($plan, $reservation, file_get_contents($root.'/'.$plan['photo_path']));
    $pdo = ConversationDb::connection();
    requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(), 'publisher_media_native_database_required');
    $registry = new ChannelPostRegistryService($pdo);
    $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
    requirePost(is_array($channel) && (int)$channel['id'] === 6 && (int)$channel['config_version'] === 2, 'publisher_media_channel_changed');
    $connection = new \AnyTourPublisherBotConnection();
    $actor = publisherKeyboardActor($pdo, static fn(int $id): bool => $connection->mayConfigure($id));
    $status = $connection->status($actor);
    requirePost($status['configured'] === true && $status['username'] === 'ANYTOURBOT_bot', 'publisher_media_not_configured');
    $pricePath = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    requirePost(realpath($pricePath) === $pricePath && is_file($pricePath) && !is_link($pricePath), 'publisher_media_price_lease_unknown');
    $price = fopen($pricePath, 'rb');
    requirePost(is_resource($price), 'publisher_media_price_lease_unknown');
    $locked = false;
    try {
        requirePost(flock($price, LOCK_EX | LOCK_NB), 'publisher_media_content_editor_busy');
        $q = $pdo->prepare('SELECT GET_LOCK(?,0)'); $q->execute(['anytour-issue1566-historical-tg-media-1058-v1']);
        $locked = transferTargetLockAcquired($q->fetchColumn()); $q->closeCursor();
        requirePost($locked, 'publisher_media_target_editor_busy');
        $source = $registry->publication(952);
        requirePost(is_array($source) && is_array($source['snapshot']['attachments'][0] ?? null), 'publisher_media_source_changed');
        $photo = $source['snapshot']['attachments'][0];
        $sourcePin = ['version_id'=>$source['version_id'], 'content_hash'=>$source['content_hash'],
            'caption_sha256'=>hash('sha256', $source['snapshot']['text']), 'file_id_sha256'=>hash('sha256', $photo['telegram_file_id'] ?? ''),
            'file_unique_id_sha256'=>hash('sha256', $photo['file_unique_id'] ?? '')];
        $currentRow = array_replace($plan['parent_row'], ['source_version_id'=>$sourcePin['version_id'], 'source_content_hash'=>$sourcePin['content_hash'],
            'source_caption_sha256'=>$sourcePin['caption_sha256'], 'source_file_id_sha256'=>$sourcePin['file_id_sha256']]);
        transferSource($pdo, $registry, $currentRow);
        $publicSource = transferPublic('any_toour', '429', $plan['parent_plan_sha256']);
        transferPublicPreimage($currentRow, $publicSource, $before);
        $parentRow = transferRegistryRow($plan['parent_row']);
        $assert = static function () use ($root, $applicationSha, $pdo, $registry, $channel, $readParent, $reservation,
            $plan, $parentRow, $sourcePin, $currentRow): void {
            transferRuntime($root, $applicationSha);
            requirePost($readParent() === $reservation, 'publisher_media_parent_changed');
            requirePost($registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645') === $channel, 'publisher_media_channel_changed');
            transferSource($pdo, $registry, $currentRow);
            $registry->assertPublisherMediaPilotReservation($reservation, $parentRow, $plan['parent_plan_sha256'], $sourcePin);
        };
        $assert();
        return $connection->withPublisherMediaPilot($actor, (int)$status['version'], $body,
            static function (array $publisher, callable $request) use ($root, $applicationSha, $nativeRunId, $channel,
                $registry, $plan, $parentRow, $reservation, $sourcePin, $before, $body, $assert, $readParent, $readPublic, $directory): array {
                $proof = (new ChannelPostButtonTransport($request))->verifyPublisher($channel, $publisher);
                requirePost(($proof['state'] ?? '') === 'ready' && ($proof['receipt']['write_attempts'] ?? null) === 0, 'publisher_media_rights_unconfirmed');
                $fresh = $readPublic();
                requirePost($fresh['reply_markup'] === $before['reply_markup'], 'publisher_media_public_keyboard_changed');
                $effects = ['context'=>['application_sha'=>$applicationSha, 'native_run_id'=>$nativeRunId],
                    'publisher'=>$publisher, 'reservation'=>$reservation, 'source_pin'=>$sourcePin, 'assert'=>$assert,
                    'request'=>static fn(array $payload): array => $request('telegram', 'POST', 'editMessageMedia', [], $payload),
                    'complete'=>static function (array $response, array $evidence) use ($registry, $reservation, $parentRow, $plan, $sourcePin): array {
                        for ($read = 0; ; $read++) {
                            try { return $registry->completePublisherMediaPilot($reservation, $parentRow, $plan['parent_plan_sha256'], $sourcePin, $response, $evidence); }
                            catch (RuntimeException $error) {
                                if ($error->getMessage() !== 'publisher_media_native_observation_required' || $read >= 5) throw $error;
                                usleep(2000000); // Only await the ordinary webhook; never repeat a provider request.
                            }
                        }
                    },
                    'readback'=>static function (array $payload) use ($readPublic, $plan): array {
                        $after = $readPublic($payload);
                        requirePost(preg_match('~\Ahttps://cdn[0-9]+\.telesco\.pe/file/[A-Za-z0-9_.-]+\z~D', $after['photo_url']) === 1,
                            'publisher_media_public_photo_unconfirmed');
                        $bytes = PromotedHotelPriceWriter::publicBytes($after['photo_url'], 10485761);
                        $size = @getimagesizefromstring($bytes);
                        requirePost($size && $size[0] === 600 && $size[1] === 600 && $size[2] === IMAGETYPE_JPEG
                            && $after['photo_marker_sha256'] !== $plan['target_photo_marker_sha256'], 'publisher_media_public_photo_unconfirmed');
                        // Telegram may re-encode an uploaded photo. The saved HTTP
                        // request and matching anyru update bind the photo identity;
                        // this separate read verifies its visible target and records
                        // the actual public bytes without inventing byte equality.
                        return ['public_photo_verified'=>true, 'public_photo_sha256'=>hash('sha256', $bytes),
                            'public_photo_matches_uploaded_bytes'=>hash_equals($plan['photo_sha256'], hash('sha256', $bytes))];
                    },
                    'parent_unchanged'=>static function () use ($readParent, $reservation, $root, $applicationSha): void {
                        requirePost($readParent() === $reservation, 'publisher_media_parent_changed');
                        transferRuntime($root, $applicationSha);
                    }];
                return publisherMediaExecute($plan, $before, $body, $effects, $directory);
            }, true);
    } finally {
        if ($locked) { try { $q = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute(['anytour-issue1566-historical-tg-media-1058-v1']); $q->closeCursor(); } catch (Throwable $ignored) {} }
        fclose($price);
    }
}

function requireOriginalNextTransferRejection(array $events, array $firstRow, string $digest): void
{
    requirePost(array_column($events, 'state') === ['intent_saved','identity_reserved','request_prepared',
        'provider_edit_started','provider_response_saved','response_saved_completion_requires_readback']
        && ($events[0]['operation'] ?? null) === NEXT_TRANSFER_OPERATION
        && ($events[0]['row'] ?? null) === $firstRow && $firstRow['hotel_id'] === 800
        && $firstRow['target_message_id'] === '1588' && ($events[0]['plan_sha256'] ?? null) === $digest
        && ($events[0]['execution']['native_run_id'] ?? null) === ORIGINAL_NEXT_TRANSFER_RUN
        && ($events[0]['execution']['application_sha'] ?? null) === ORIGINAL_NEXT_TRANSFER_APP
        && ($events[3]['provider_write_attempts'] ?? null) === 1
        && ($events[5]['provider_write_attempts'] ?? null) === 1
        && transferMessageIdRejected($events[4]['response'] ?? []), 'transfer_original_rejection_unconfirmed');
}

/** Read the original journal under the shared publisher lock. Leave it intact. */
function transferOriginalNextJournal(array $firstRow, string $digest): void
{
    $directory = POST_OPS.'/anytour-issue1566-historical-tg-media-1588-v1';
    $path = $directory.'/receipt.jsonl';
    requirePost(realpath($directory) === $directory && is_file($path) && !is_link($path), 'transfer_original_journal_unavailable');
    $raw = file_get_contents($path, false, null, 0, 262145);
    requirePost(is_string($raw) && strlen($raw) <= 262144, 'transfer_original_journal_unavailable');
    $events = array_map(static fn(string $line): array => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
        explode("\n", rtrim($raw, "\r\n")));
    requireOriginalNextTransferRejection($events, $firstRow, $digest);
}

const RANKED_CONTINUATION_OPERATION = 'anytour_hotel_transfer_ranked_remaining37_20261123';
const RANKED_RESUME_OPERATION = 'anytour_hotel_transfer_ranked_resume_20261124';
const RANKED_RESUME_ORIGIN = ['native_run_id'=>'45321557294','application_sha'=>'fdcbf29f831b68005295dfa398ecb5878d94e6c7'];
const RANKED_RESUME_PRIOR = [1972=>'native_and_registry_verified',2588=>'native_and_registry_verified',24909=>'native_and_registry_verified',32342=>'response_saved_completion_requires_readback',57028=>'native_and_registry_verified',65877=>'native_and_registry_verified',73343=>'response_saved_completion_requires_readback'];
const RANKED_RESUME_UNKNOWN_HASHES = [32342=>'585b53979eec41bb13687171ce109daefc8774a4bf88d87cc18caa592118725d',73343=>'a327b653a965bd571c638b653115ece8a95739df865148b798b477691329ce55'];
const RANKED_ORIGINAL_RUN = '45277253456';
const RANKED_ORIGINAL_APP = '0689691b5aa4b8cd5fbf2f3629d9e9dc76df7e9b';
const RANKED_ORIGINAL_PLAN = '12d7accbf56f3a5a159ac08209168e34b34c3bcd61fdac15702b432eaa7864ce';
const RANKED_HELD_JOURNAL = '8dbdfdf9cebaef2d19d606acbc5f4e19069664c97a8c8bbaf43188bce2b12398';

/** The proof is the original prefix, never a plan rebuilt from public posts. */
function selectRankedContinuationRows(array $plan, string $digest): array
{
    requirePost($digest === RANKED_ORIGINAL_PLAN && count($plan['rows']) === 40
        && array_slice(array_column($plan['rows'], 'hotel_id'), 0, 3) === [15693,293,949]
        && array_slice(array_column($plan['rows'], 'target_message_id'), 0, 3) === ['224','249','266'],
        'transfer_ranked_continuation_scope_invalid');
    $plan['operation'] = RANKED_CONTINUATION_OPERATION;
    $plan['rows'] = array_slice($plan['rows'], 3);
    return $plan;
}

const RANKED_UNREACHED_OPERATION = 'anytour_hotel_transfer_ranked_unreached_v1';

/** The authenticated GitHub archive supplies the check, result and summary. Select its untouched suffix only. */
function selectRankedUnreachedRows(array $scope, string $digest, array $parent): array
{
    $invalid = 'transfer_unreached_predecessor_invalid';
    $check = $parent['check'] ?? [];
    $receipt = $parent['receipt'] ?? [];
    $summary = $parent['summary'] ?? [];
    $operation = $receipt['operation'] ?? '';
    requirePost($digest === RANKED_ORIGINAL_PLAN && ($scope['operation'] ?? '') === RANKED_CONTINUATION_OPERATION
        && is_string($parent['parent_run_id'] ?? null) && preg_match('/\A[1-9][0-9]{0,19}\z/D', $parent['parent_run_id']) === 1
        && is_string($parent['parent_application_sha'] ?? null) && preg_match('/\A[a-f0-9]{40}\z/D', $parent['parent_application_sha']) === 1
        && is_string($parent['parent_artifact_sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $parent['parent_artifact_sha256']) === 1
        && ($receipt['native_run_id'] ?? null) === $parent['parent_run_id'] && ($receipt['application_sha'] ?? null) === $parent['parent_application_sha']
        && ($receipt['schema'] ?? 0) === 1 && ($receipt['ok'] ?? null) === false && ($receipt['plan_sha256'] ?? '') === $digest
        && ($receipt['bot_starts'] ?? null) === 0 && ($receipt['supplier_requests'] ?? null) === 0
        && in_array($operation, [RANKED_RESUME_OPERATION, RANKED_UNREACHED_OPERATION], true)
        && ($check['operation'] ?? null) === $operation && ($summary['operation'] ?? null) === $operation
        && ($check['ok'] ?? false) === true && ($check['plan_sha256'] ?? '') === $digest && ($check['mode'] ?? '') === 'offline_plan_check'
        && ($check['production_writes'] ?? null) === 0 && ($check['provider_writes'] ?? null) === 0
        && ($summary['state'] ?? '') === 'partial_requires_readback'
        && is_array($check['rows'] ?? null) && array_is_list($check['rows']) && $check['rows'] !== []
        && is_array($receipt['results'] ?? null) && array_is_list($receipt['results']) && $receipt['results'] !== [], $invalid);
    if ($operation === RANKED_UNREACHED_OPERATION) {
        requirePost(is_string($receipt['parent_run_id'] ?? null) && preg_match('/\A[1-9][0-9]{0,19}\z/D', $receipt['parent_run_id']) === 1
            && $receipt['parent_run_id'] !== $parent['parent_run_id'] && ($check['parent_run_id'] ?? null) === $receipt['parent_run_id'], $invalid);
    }
    $count = count($check['rows']);
    $rows = array_slice($scope['rows'], -$count);
    requirePost($count === count($rows) && ($operation !== RANKED_RESUME_OPERATION || $count === count($scope['rows'])), $invalid);
    $hotels = array_column($rows, 'hotel_id');
    requirePost(($summary['hotel_ids'] ?? []) === $hotels && ($summary['message_ids'] ?? []) === array_column($rows, 'target_message_id'), $invalid);
    foreach ($rows as $index => $row) {
        $checked = $check['rows'][$index];
        requirePost(($checked['hotel_id'] ?? null) === $row['hotel_id'] && ($checked['target_url'] ?? '') === 'https://t.me/anytour/'.$row['target_message_id']
            && ($checked['caption_sha256'] ?? '') === $row['next_caption_sha256'], $invalid);
    }
    $processed = $receipt['results'];
    requirePost(count($processed) < $count, 'transfer_unreached_empty');
    $confirmed = [];
    $held = [];
    $losses = [];
    $attempts = 0;
    foreach ($processed as $index => $result) {
        $row = $rows[$index];
        $state = $result['state'] ?? null;
        $writes = $result['provider_write_attempts'] ?? null;
        requirePost(($result['hotel_id'] ?? null) === $row['hotel_id'] && ($result['message_id'] ?? null) === $row['target_message_id']
            && ($result['url'] ?? null) === 'https://t.me/anytour/'.$row['target_message_id']
            && is_bool($result['ok'] ?? null) && in_array($writes, [0,1], true) && !isset($result['shared_access_error']), $invalid);
        $attempts += $writes;
        if ($result['ok']) {
            requirePost($state === 'native_and_registry_verified' && $writes === 1 && ($result['hotel_id_verified'] ?? null) === true
                && ($result['original_message_id_and_date_preserved'] ?? null) === true && ($result['photo_caption_button_verified'] ?? null) === true, $invalid);
            $confirmed[] = $row['hotel_id'];
            continue;
        }
        if ($state === 'response_saved_completion_requires_readback') {
            requirePost($writes === 1 && ($result['reason'] ?? '') === 'hotel_transfer_response_unconfirmed'
                && is_int($result['reserved_publication_id'] ?? null) && $result['reserved_publication_id'] > 0, $invalid);
            $losses[] = $index;
        } else {
            requirePost(($state === 'provider_message_id_rejected' && $writes === 1) || ($state === 'held_before_provider' && $writes === 0
                && in_array($result['reason'] ?? '', ['transfer_previous_run_journal_requires_readback','transfer_source_revision_advanced',
                    'transfer_target_identity_exists','transfer_hotel_already_in_large_channel','transfer_ranked_source_offer_changed',
                    'transfer_ranked_target_in_use','transfer_target_editor_busy','public_identity_changed',
            'transfer_target_keyboard_changed'], true)), $invalid);
        }
        $savedHold = $summary['held'][count($held)] ?? null;
        requirePost(is_array($savedHold), $invalid);
        $expectedHold = array_intersect_key($result, array_flip(['hotel_id','message_id','state','reason','reserved_publication_id','provider_write_attempts',
            'shared_access_rechecked','prior_journal_sha256','prior_terminal_state','prior_public_readback_verified','prior_readback_reason','local_prewrite_hold_recorded']));
        ksort($savedHold);
        ksort($expectedHold);
        requirePost($savedHold === $expectedHold, $invalid);
        $held[] = $row['hotel_id'];
    }
    requirePost($confirmed !== [] && ($summary['confirmed'] ?? null) === $confirmed && ($receipt['provider_write_attempts'] ?? null) === $attempts
        && is_array($summary['held'] ?? null) && array_is_list($summary['held']) && count($summary['held']) === count($held)
        && count($losses) === 2 && $losses[1] === array_key_last($processed)
        && ($processed[$losses[0]]['shared_access_rechecked'] ?? null) === true && !isset($processed[$losses[1]]['shared_access_rechecked']), $invalid);
    $unreached = array_slice($rows, count($processed));
    requirePost(($summary['unreached'] ?? null) === array_column($unreached, 'hotel_id'), $invalid);
    $scope['rows'] = $unreached;
    $scope['operation'] = RANKED_UNREACHED_OPERATION;
    return $scope;
}

/** Under the single publisher lock, bind both ambiguous outcomes to their authentic, immutable per-message journals. */
function requireRankedUnreachedJournals(array $scope, array $parent, string $digest, string $operations = POST_OPS): void
{
    $byHotel = array_column($scope['rows'], null, 'hotel_id');
    foreach ($parent['summary']['unreached'] as $hotel) {
        $directory = $operations.'/anytour-issue1566-historical-tg-media-'.$byHotel[$hotel]['target_message_id'].'-v1';
        requirePost(!file_exists($directory) && !is_link($directory), 'transfer_unreached_target_already_started');
    }
    foreach ($parent['receipt']['results'] as $result) {
        if ($result['state'] !== 'response_saved_completion_requires_readback') continue;
        $row = $byHotel[$result['hotel_id']];
        $prior = transferCurrentRunJournal($operations.'/anytour-issue1566-historical-tg-media-'.$row['target_message_id'].'-v1',
            $row, $digest, $parent['parent_run_id'], $parent['parent_application_sha']);
        requirePost($prior['prior_terminal_state'] === $result['state'] && $prior['prior_publication_id'] === $result['reserved_publication_id'],
            'transfer_unreached_journal_changed');
    }
}

function rankedUnreachedEvidence(): array
{
    $bytes = stream_get_contents(STDIN, 1000001);
    requirePost(is_string($bytes) && $bytes !== '' && strlen($bytes) <= 1000000, 'transfer_unreached_evidence_missing');
    $evidence = json_decode($bytes, true, 64, JSON_THROW_ON_ERROR);
    requirePost(is_array($evidence), 'transfer_unreached_evidence_missing');
    return $evidence;
}

function requireRankedOriginalPrefix(array $plan, string $digest): void
{
    foreach (array_slice($plan['rows'], 0, 3) as $index => $row) {
        $target = $row['target_message_id'];
        $path = POST_OPS.'/anytour-issue1566-historical-tg-media-'.$target.'-v1/receipt.jsonl';
        requirePost(is_file($path) && !is_link($path) && realpath($path) === $path, 'transfer_ranked_original_journal_missing');
        $raw = file_get_contents($path, false, null, 0, 1000001);
        requirePost(is_string($raw) && strlen($raw) <= 1000000, 'transfer_ranked_original_journal_missing');
        $events = array_map(static fn(string $line): array => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
            explode("\n", rtrim($raw, "\r\n")));
        $last = $events[5] ?? [];
        $expected = $index < 2 ? 'native_and_registry_verified' : 'response_saved_completion_requires_readback';
        requirePost(array_column($events, 'state') === ['intent_saved','identity_reserved','request_prepared',
            'provider_edit_started','provider_response_saved',$expected]
            && ($events[0]['operation'] ?? null) === $plan['operation']
            && ($events[0]['execution']['native_run_id'] ?? null) === RANKED_ORIGINAL_RUN
            && ($events[0]['execution']['application_sha'] ?? null) === RANKED_ORIGINAL_APP
            && ($events[0]['plan_sha256'] ?? null) === $digest && ($events[0]['row'] ?? null) === $row
            && ($events[3]['provider_write_attempts'] ?? null) === 1 && ($last['provider_write_attempts'] ?? null) === 1
            && ($last['message_id'] ?? null) === $target && ($last['hotel_id'] ?? null) === $row['hotel_id']
            && ($last['ok'] ?? null) === ($index < 2)
            && ($index < 2 || hash_equals(RANKED_HELD_JOURNAL, hash('sha256', $raw))),
            'transfer_ranked_original_prefix_changed');
    }
}

/** Wait only for the established PRICE inode, before opening a database or reserving any row. */
function acquireRankedPriceLease($file, string $path, int $waitMs): bool
{
    $deadline = hrtime(true) + $waitMs * 1_000_000;
    $held = fstat($file);
    do {
        clearstatcache(true, $path);
        $live = lstat($path);
        requirePost(is_array($held) && is_array($live) && !is_link($path)
            && $held['dev'] === $live['dev'] && $held['ino'] === $live['ino'], 'transfer_price_lease_unknown');
        if (flock($file, LOCK_EX | LOCK_NB, $blocked)) {
            clearstatcache(true, $path);
            $live = lstat($path);
            requirePost(is_array($live) && !is_link($path) && $held['dev'] === $live['dev']
                && $held['ino'] === $live['ino'], 'transfer_price_lease_unknown');
            return true;
        }
        requirePost($blocked === 1, 'transfer_price_lease_unknown');
        $remaining = $deadline - hrtime(true);
        if ($remaining <= 0) return false;
        usleep(min(500_000, max(1, intdiv($remaining, 1000))));
    } while (true);
}

/** Decode the exact sealed packet delivered by the existing publisher. */
function transferRankedPacket(string $indexDigest, string $planDigest, ?string $applicationSha): string
{
    $input = file_get_contents('php://stdin', false, null, 0, 180001);
    requirePost(is_string($input) && strlen($input) <= 180000, 'transfer_ranked_packet_invalid');
    $packet = json_decode($input, true, 4, JSON_THROW_ON_ERROR);
    requirePost(is_array($packet) && array_keys($packet) === ['index','plan']
        && is_string($packet['index']) && is_string($packet['plan']), 'transfer_ranked_packet_invalid');
    $index = base64_decode($packet['index'], true);
    $plan = base64_decode($packet['plan'], true);
    requirePost(is_string($index) && base64_encode($index) === $packet['index']
        && is_string($plan) && base64_encode($plan) === $packet['plan'], 'transfer_ranked_packet_invalid');
    $profile = AnyTourRankedHotelTransfer46::acceptPacket($index, $indexDigest, $plan, $planDigest);
    if ($applicationSha !== null) {
        requirePost(($profile['native_preflight']['application_sha'] ?? null) === $applicationSha
            && ($profile['native_preflight']['repository_sha'] ?? null) === $applicationSha,
            'transfer_ranked_packet_runtime_changed');
    }
    return $plan;
}

/** Only the explicit CLI branch below calls this; tick() remains unchanged. */
function applyTransferPlan(string $root, string $approvedDigest, string $applicationSha, string $nativeRunId, bool|string $next = false, bool $remaining = false, bool $rankedContinuation = false, bool $rankedResume = false, bool $prewriteResume = false, ?array $unreachedParent = null, ?string $packetPlan = null): array
{
    requirePost($unreachedParent === null || ($rankedContinuation && !$rankedResume && !$prewriteResume && !$remaining
        && ($unreachedParent['parent_run_id'] ?? null) !== $nativeRunId), 'transfer_unreached_scope_invalid');
    requirePost(!$prewriteResume || (!$rankedContinuation && !$remaining
        && $next==='c71a7e945c0978910267ecb729dd25449a45b66e5fa4874c669c7592fae27aab'
        && $nativeRunId!=='45349080956' && $applicationSha!=='8d723f1c08f094fd845c7c34da29607fc294ff46'),
        'transfer_closed_prewrite_scope_invalid');
    requirePost(!$rankedResume || ($rankedContinuation && $nativeRunId!==RANKED_RESUME_ORIGIN['native_run_id']
        && $applicationSha!==RANKED_RESUME_ORIGIN['application_sha']), 'transfer_resume_scope_invalid');
    requirePost($next === true || !$remaining, 'transfer_remaining_scope_invalid');
    requirePost(!$rankedContinuation || (!$remaining && $next === RANKED_ORIGINAL_PLAN), 'transfer_ranked_continuation_scope_invalid');
    $approvedIndex = transferApprovedRankedIndex($next);
    $independentRows = $rankedContinuation || $approvedIndex !== null;
    $planFile = transferProfileFile($next);
    requirePost(preg_match('/\A[1-9][0-9]{0,19}\z/D', $nativeRunId) === 1, 'transfer_native_run_invalid');
    transferRuntime($root, $applicationSha);
    $raw = $packetPlan ?? file_get_contents($root.'/'.$planFile, false, null, 0, 64001);
    requirePost(is_string($raw), 'transfer_plan_unavailable');
    $plan = transferPlanFromBytes($raw, $approvedDigest, $next);
    if (!$next) require_once $root.'/tools/direct_demand/operations/monitor-price-hook-contract.php';
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
        require_once $root.'/services/ChannelPostRuntime.php';
        require_once $root.'/integrations/ChannelPostApiTransport.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour', 'transfer_project_changed');
    requirePost(realpath(POST_OPS) === POST_OPS, 'transfer_operations_root_changed');
    $leasePath = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    requirePost(is_file($leasePath) && !is_link($leasePath), 'transfer_price_lease_unknown');
    $priceLease = fopen($leasePath, 'rb');
    requirePost(is_resource($priceLease), 'transfer_price_lease_unavailable');
    $pdo = null; $locks = []; $results = []; $preflightHolds = []; $continuedAfterLoss = false; $oldUmask = umask(0077);
    try {
        if ($approvedIndex !== null) {
            if (!acquireRankedPriceLease($priceLease, $leasePath, 240_000)) {
                return ['schema'=>1, 'operation'=>$plan['operation'], 'native_run_id'=>$nativeRunId,
                    'application_sha'=>$applicationSha, 'plan_sha256'=>$approvedDigest, 'ok'=>false,
                    'state'=>'not_started_editor_busy', 'reason'=>'transfer_content_editor_busy',
                    'provider_write_attempts'=>0, 'supplier_requests'=>0, 'bot_starts'=>0, 'results'=>[],
                    'finished_at_utc'=>gmdate(DATE_ATOM)];
            }
            transferRuntime($root, $applicationSha);
        } else {
            requirePost(flock($priceLease, LOCK_EX | LOCK_NB), 'transfer_content_editor_busy');
        }
        if ($rankedContinuation) {
            $tail = selectRankedContinuationRows($plan, $approvedDigest);
            requireRankedOriginalPrefix($plan, $approvedDigest);
            $plan = $tail;
            if ($unreachedParent !== null) {
                $plan = selectRankedUnreachedRows($tail, $approvedDigest, $unreachedParent);
                requireRankedUnreachedJournals($tail, $unreachedParent, $approvedDigest);
            }
            if ($rankedResume) $plan['operation']=RANKED_RESUME_OPERATION;
        }
        // Scope only independently untouched rows; old accepted routes must never be rewound.
        if (is_string($next) && !$independentRows) transferRankedOfferScope($plan['rows']);
        if ($remaining) {
            transferOriginalNextJournal($plan['rows'][0], $approvedDigest);
            $plan = selectRemainingTransferRows($plan);
        }
        $pdo = ConversationDb::connection();
        requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql', 'transfer_native_database_required');
        $registry = new ChannelPostRegistryService($pdo);
        $editorBotId = transferChannelRights($registry)['verified_editor_bot_id'];
        foreach ($plan['rows'] as $row) {
            $operation = 'anytour-issue1566-historical-tg-media-'.$row['target_message_id'].'-v1';
            $q = $pdo->prepare('SELECT GET_LOCK(?,0)'); $q->execute([$operation]);
            $acquired = transferTargetLockAcquired($q->fetchColumn()); $q->closeCursor();
            if (!$acquired && $independentRows) {
                $preflightHolds[$row['target_message_id']] = ['reason'=>'transfer_target_editor_busy'];
                continue;
            }
            requirePost($acquired, 'transfer_target_editor_busy');
            $locks[] = $operation;
            $directory = POST_OPS.'/'.$operation;
            if ($rankedResume && array_key_exists($row['hotel_id'],RANKED_RESUME_PRIOR)) {
                $prior=transferResumePrior($directory,$row,$approvedDigest,RANKED_RESUME_ORIGIN,
                    static function(array $original)use($pdo,$registry,$row,$approvedDigest):void { transferResumeReadback($pdo,$registry,$row,$approvedDigest,$original); });
                requirePost($prior['prior_terminal_state']===RANKED_RESUME_PRIOR[$row['hotel_id']], 'transfer_resume_original_state_changed');
                if (array_key_exists($row['hotel_id'],RANKED_RESUME_UNKNOWN_HASHES))
                    requirePost(hash_equals(RANKED_RESUME_UNKNOWN_HASHES[$row['hotel_id']],$prior['prior_journal_sha256']),'transfer_resume_unknown_changed');
                $preflightHolds[$row['target_message_id']]=$prior;
                continue;
            }
            if (file_exists($directory) || is_link($directory)) {
                requirePost($unreachedParent === null, 'transfer_unreached_target_already_started');
                if ($approvedIndex !== null) {
                    requirePost(is_dir($directory) && realpath($directory) === $directory, 'transfer_operations_root_changed');
                    $preflightHolds[$row['target_message_id']] = ['reason'=>'transfer_previous_operation_do_not_replay'];
                    continue;
                }
                requirePost($rankedContinuation, 'transfer_previous_operation_do_not_replay');
                $prior = transferCurrentRunJournal($directory,$row,$approvedDigest,$nativeRunId,$applicationSha);
                if ($prior['prior_terminal_state'] === 'response_saved_completion_requires_readback') {
                    requirePost(!$continuedAfterLoss, 'transfer_multiple_uncertain_edits_require_readback');
                    $continuedAfterLoss = true;
                }
                $preflightHolds[$row['target_message_id']] = $prior;
                continue;
            }
            try {
                if (is_string($next) && $independentRows) transferRankedOfferScope([$row]);
                transferNoTarget($pdo, $row);
                transferSource($pdo, $registry, $row, $independentRows);
            } catch (RuntimeException $error) {
                if (!$independentRows || !in_array($error->getMessage(), ['transfer_source_revision_advanced',
                    'transfer_target_identity_exists','transfer_hotel_already_in_large_channel',
                    'transfer_ranked_source_offer_changed','transfer_ranked_target_in_use'], true)) throw $error;
                $preflightHolds[$row['target_message_id']] = ['reason'=>$error->getMessage()];
            }
        }
        $export = null;
        if (!$next) {
            $export = json_decode(transferReadBytes($plan['monitor_source_url']), true, 64, JSON_THROW_ON_ERROR);
            requirePost(is_array($export), 'transfer_price_export_invalid');
        }
        // Share a fresh archive read across preflight, then reread for each actual edit.
        $latest = null;
        // Validate every row before any identity reservation or publication change.
        foreach ($plan['rows'] as $row) {
            if (isset($preflightHolds[$row['target_message_id']])) continue;
            if (!$next) transferPrice($plan, $row, $export, time());
            try {
                if ($approvedIndex !== null) $latest ??= transferLatestVisibleMid(transferReadBytes('https://t.me/s/anytour', $next));
                transferPublicPreimage($row, transferPublic('any_toour', $row['source_message_id'], $next),
                    transferTargetPublic($row, $next, $editorBotId, $latest));
            } catch (RuntimeException $error) {
                $reason = $error->getMessage();
                if (!$independentRows || !transferLocalPublicHold($reason)) throw $error;
                $preflightHolds[$row['target_message_id']] = ['reason'=>$reason];
            }
        }
        transferRuntime($root, $applicationSha);
        foreach ($plan['rows'] as $row) {
            if (isset($preflightHolds[$row['target_message_id']])) {
                $results[] = ['ok'=>false,'state'=>'held_before_provider',
                    'hotel_id'=>$row['hotel_id'],'message_id'=>$row['target_message_id'],
                    'url'=>'https://t.me/anytour/'.$row['target_message_id'],'provider_write_attempts'=>0] + $preflightHolds[$row['target_message_id']];
                continue;
            }
            $registryRow = transferRegistryRow($row);
            $preparedExport = null;
            $runtime = static function () use ($root, $applicationSha, $approvedDigest, $planFile, $packetPlan): void {
                transferRuntime($root, $applicationSha);
                $digest = $packetPlan === null ? hash_file('sha256', $root.'/'.$planFile) : hash('sha256', $packetPlan);
                requirePost($digest === $approvedDigest,
                    'transfer_installed_plan_changed');
            };
            $effects = [
                'reserve'=>static function () use ($registry, $registryRow, $approvedDigest): array {
                    return $registry->reserveTelegramHotelTransfer($registryRow, $approvedDigest,
                        static fn(array $validated, string $digest): bool => $validated === $registryRow && $digest === $approvedDigest);
                },
                'prepare'=>static function (array $reservation) use ($pdo, $registry, $row, $plan, $next, $independentRows, $editorBotId, &$preparedExport): array {
                    $source = transferSource($pdo, $registry, $row, $independentRows);
                    $sourcePublic = transferPublic('any_toour', $row['source_message_id'], $next);
                    $targetPublic = transferTargetPublic($row, $next, $editorBotId);
                    transferPublicPreimage($row, $sourcePublic, $targetPublic);
                    $evidence = ['source_public'=>$sourcePublic,'target_public'=>$targetPublic];
                    if (!$next) {
                        $freshBytes = transferReadBytes($plan['monitor_source_url']);
                        $preparedExport = json_decode($freshBytes, true, 64, JSON_THROW_ON_ERROR);
                        requirePost(is_array($preparedExport), 'transfer_price_export_invalid');
                        $evidence += ['monitor_source_url'=>$plan['monitor_source_url'],
                            'monitor_export_sha256'=>hash('sha256',$freshBytes),'monitor_export'=>$preparedExport,
                            'selected_price'=>transferPrice($plan, $row, $preparedExport, time())];
                    }
                    $body = ['media'=>['type'=>'photo','media'=>$source['snapshot']['attachments'][0]['telegram_file_id'],
                        'caption'=>$row['next_caption'],'caption_entities'=>[]],
                        'reply_markup'=>['inline_keyboard'=>[[['text'=>$row['button_text'],'url'=>$reservation['button_url']]]]]];
                    return ['body'=>$body,'evidence'=>$evidence];
                },
                'assert'=>static function (array $reservation) use ($registry, $registryRow, $approvedDigest, $row, $plan, $next, &$preparedExport): void {
                    if (!$next) {
                        requirePost(is_array($preparedExport), 'transfer_price_export_invalid');
                        transferPrice($plan, $row, $preparedExport, time());
                    }
                    if (is_string($next)) transferRankedOfferScope([$row]);
                    $registry->assertTelegramHotelTransferReservation($reservation, $registryRow, $approvedDigest);
                },
                'request'=>static fn(array $body): array => ChannelPostApiTransport::hotelMediaRequest(
                    '-1001845835645', $row['target_message_id'], $body, $next),
                'complete'=>static function (array $reservation, array $response) use ($registry, $registryRow, $approvedDigest, $row): array {
                    $saved = $registry->completeTelegramHotelTransfer($reservation, $registryRow, $approvedDigest, $response);
                    $resolved = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $saved['start_payload']);
                    requirePost(is_array($resolved) && $resolved['publication_id'] === $saved['publication_id']
                        && $resolved['version_id'] === $saved['version_id'] && $resolved['message_id'] === $row['target_message_id']
                        && (int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $row['hotel_id'],
                        'transfer_target_context_unconfirmed');
                    return $saved;
                },
                'runtime'=>$runtime,
                'context'=>['native_run_id'=>$nativeRunId,'application_sha'=>$applicationSha,
                    'native_preflight'=>$plan['native_preflight']]
                    + ($unreachedParent !== null ? ['unreached_after_native_run_id'=>$unreachedParent['parent_run_id'],
                        'parent_artifact_sha256'=>$unreachedParent['parent_artifact_sha256']] : [])
                    + ($approvedIndex !== null ? ['approved_index_sha256'=>$approvedIndex] : [])
                    + ($rankedResume ? ['resume_after_native_run_id'=>RANKED_RESUME_ORIGIN['native_run_id']] : [])
                    + ($prewriteResume ? ['closed_prewrite_origin_native_run_id'=>'45349080956'] : [])
                    + ($remaining ? ['continuation_of_native_run_id'=>ORIGINAL_NEXT_TRANSFER_RUN] : [])
                    + ($rankedContinuation ? ['continuation_of_ranked_run_id'=>RANKED_ORIGINAL_RUN] : []),
            ];
            if ($independentRows && !$continuedAfterLoss) {
                $effects['recheck_after_transport_loss'] = static function () use ($runtime, $registry, $priceLease, $leasePath, $pdo, $locks): void {
                    $runtime();
                    clearstatcache(true, $leasePath);
                    $held = fstat($priceLease);
                    $live = lstat($leasePath);
                    requirePost(is_array($held) && is_array($live) && $held['dev'] === $live['dev']
                        && $held['ino'] === $live['ino'] && flock($priceLease, LOCK_EX | LOCK_NB), 'transfer_content_editor_busy');
                    $q = $pdo->prepare('SELECT IS_USED_LOCK(?) = CONNECTION_ID()');
                    foreach ($locks as $lock) {
                        $q->execute([$lock]);
                        requirePost((int)$q->fetchColumn() === 1, 'transfer_target_editor_busy');
                        $q->closeCursor();
                    }
                    transferChannelRights($registry);
                };
            }
            $result = transferExecuteRow($row, $approvedDigest, $effects, POST_OPS, $next);
            $results[] = $result;
            if ($independentRows && (($result['source_revision_hold_recorded'] ?? false) === true
                || ($result['local_prewrite_hold_recorded'] ?? false) === true)) continue;
            if (($result['shared_access_rechecked'] ?? false) === true) {
                // One uncertain edit per run may be isolated. A second stops even when read APIs remain healthy.
                $continuedAfterLoss = true;
                continue;
            }
            if (!$result['ok'] && !(($remaining || $independentRows) && $result['state'] === 'provider_message_id_rejected')) break;
        }
        return ['schema'=>1,'operation'=>$plan['operation'],'native_run_id'=>$nativeRunId,
            'application_sha'=>$applicationSha,'plan_sha256'=>$approvedDigest,
            'ok'=>count($results) === count($plan['rows']) && !in_array(false, array_column($results, 'ok'), true),
            'provider_write_attempts'=>array_sum(array_column($results, 'provider_write_attempts')),
            'supplier_requests'=>0,'bot_starts'=>0,'results'=>$results,'finished_at_utc'=>gmdate(DATE_ATOM)]
            + ($unreachedParent !== null ? ['parent_run_id'=>$unreachedParent['parent_run_id']] : []);
    } finally {
        if ($pdo instanceof PDO) {
            foreach ($locks as $name) {
                try { $q = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$name]); $q->closeCursor(); }
                catch (Throwable $ignored) {}
            }
        }
        fclose($priceLease); umask($oldUmask);
    }
}

function publisherLegacyWavePlan(string $root, string $digest): array
{
    $plan = AnyTourPublisherLegacyPhotoWave::plan($digest);
    foreach ($plan['rows'] as $entry) {
        requirePost(hash_equals($entry['next_caption_sha256'], hash('sha256', $entry['next_caption']))
            && transferCaptionOmitsMonitorPrice($entry['next_caption']), 'publisher_wave_plan_invalid');
        if (($entry['photo_from_current_source'] ?? false) === true) continue;
        requirePost(preg_match('~\Aassets/anytour-publisher/source-[1-9][0-9]*-[0-9]{8}\.jpg\z~D', $entry['photo_path']) === 1
            && $entry['photo_bytes'] > 0 && $entry['photo_bytes'] <= 10485760, 'publisher_wave_plan_invalid');
        $path = $root.'/'.$entry['photo_path'];
        $photo = realpath($path) === $path ? file_get_contents($path, false, null, 0, $entry['photo_bytes'] + 1) : false;
        requirePost(is_string($photo) && strlen($photo) === $entry['photo_bytes']
            && hash_equals($entry['photo_sha256'], hash('sha256', $photo))
            && (@getimagesizefromstring($photo)[2] ?? null) === IMAGETYPE_JPEG, 'publisher_wave_photo_changed');
    }
    return $plan;
}

function publisherLegacyWaveTarget(array $entry, ?string $buttonUrl = null): array
{
    $mid = $entry['target_message_id'];
    requirePost(preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) === 1, 'publisher_wave_plan_invalid');
    $before = $buttonUrl === null;
    $old = [['text'=>'СВЯЗАТЬСЯ С МЕНЕДЖЕРОМ 📱','url'=>'https://t.me/AnyTour_MSK']];
    if ($before) {
        $review = transferRankedPriorKeyboard($entry);
        requirePost($review === [$old], 'publisher_wave_prior_keyboard_unapproved');
    }
    $expected = $before ? [$old] : [[['text'=>AnyTourPublisherLegacyPhotoWave::BUTTON,'url'=>$buttonUrl]]];
    $result = transferTargetPublicViews($mid, readTransferPublicUrl('https://t.me/anytour/'.$mid.'?embed=1&mode=tme'),
        readTransferPublicUrl('https://t.me/s/anytour?before='.((int)$mid + 1)), $expected, false, false, !$before);
    requirePost($result['single_photo'] && $result['published_unixtime'] === $entry['target_published_unixtime']
        && $result['caption_sha256'] === $entry[$before ? 'target_caption_sha256' : 'next_caption_sha256']
        && (($result['photo_marker_sha256'] === $entry['target_photo_marker_sha256']) === $before),
        'transfer_target_public_changed');
    return $result;
}

function publisherLegacyWaveSource(PDO $pdo, ChannelPostRegistryService $registry, array $entry): array
{
    $source = $registry->publication($entry['source_publication_id']);
    $media = $source['snapshot']['attachments'][0] ?? [];
    requirePost(is_string($media['telegram_file_id'] ?? null) && is_string($media['file_unique_id'] ?? null)
        && is_string($source['snapshot']['text'] ?? null), 'transfer_source_photo_changed');
    $row = array_intersect_key($entry, array_flip(AnyTourRankedHotelTransfer46::REGISTRY_FIELDS)) + [
        'source_version_id'=>$source['version_id'], 'source_content_hash'=>$source['content_hash'],
        'source_caption_sha256'=>hash('sha256', $source['snapshot']['text']),
        'source_file_id_sha256'=>hash('sha256', $media['telegram_file_id']),
        'source_file_unique_id_sha256'=>hash('sha256', $media['file_unique_id']),
        'target_config_version'=>2, 'button_text'=>AnyTourPublisherLegacyPhotoWave::BUTTON,
        'bot_url'=>'https://t.me/anyru_bot', 'price_record_id'=>null,
    ];
    $row = transferRegistryRow($row);
    transferSource($pdo, $registry, $row);
    $mid = $entry['source_message_id'];
    requirePost(preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) === 1, 'publisher_wave_plan_invalid');
    $public = parseTransferPublicWidget(readTransferPublicUrl('https://t.me/any_toour/'.$mid.'?embed=1&mode=tme'), 'any_toour', $mid);
    requirePost($public['single_photo'] && $public['caption_sha256'] === $row['source_caption_sha256'], 'transfer_source_public_changed');
    return $row;
}

/** Recover only a completed API response; an unknown or refused edit has no completion path. */
function publisherLegacyWaveSavedResponse(string $raw, array $entry, string $digest, string $applicationSha, string $runId): array
{
    $reason = 'publisher_wave_saved_response_unconfirmed';
    requirePost(strlen($raw) <= 3_000_000 && str_ends_with($raw, "\n"), $reason);
    $events = array_map(static fn(string $line): array => json_decode($line, true, 64, JSON_THROW_ON_ERROR),
        explode("\n", substr($raw, 0, -1)));
    requirePost(array_column($events, 'state') === ['intent_saved','identity_reserved','request_prepared',
        'provider_edit_started','provider_response_saved','response_saved_completion_requires_readback'], $reason);
    [$intent, $reserved, $prepared, $started, $observed, $terminal] = $events;
    $row = $intent['row'] ?? []; $reservation = $reserved['reservation'] ?? []; $request = $prepared['request'] ?? [];
    $mid = $entry['target_message_id'];
    $expectedMarkup = ['inline_keyboard'=>[[['text'=>AnyTourPublisherLegacyPhotoWave::BUTTON,'url'=>$reservation['button_url'] ?? null]]]];
    requirePost(($intent['operation'] ?? null) === AnyTourPublisherLegacyPhotoWave::OPERATION
        && ($intent['plan_sha256'] ?? null) === $digest && ($reserved['plan_sha256'] ?? null) === $digest
        && ($intent['execution']['application_sha'] ?? null) === $applicationSha
        && ($intent['execution']['native_run_id'] ?? null) === $runId
        && ($row['hotel_id'] ?? null) === $entry['hotel_id'] && ($row['target_message_id'] ?? null) === $mid
        && ($reservation['target_message_id'] ?? null) === $mid && ($terminal['message_id'] ?? null) === $mid
        && ($terminal['reserved_publication_id'] ?? null) === ($reservation['publication_id'] ?? null)
        && ($started['provider_write_attempts'] ?? null) === 1 && ($terminal['provider_write_attempts'] ?? null) === 1
        && ($terminal['reason'] ?? null) === 'publisher_media_native_observation_required'
        && ($request['message_id'] ?? null) === $mid && ($request['chat_id'] ?? null) === '-1001845835645'
        && ($request['media'] ?? null) === ['type'=>'photo','media'=>'attach://hotel_photo','caption'=>$entry['next_caption'],'caption_entities'=>[]]
        && ($request['reply_markup'] ?? null) === $expectedMarkup && is_array($observed['response'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/D', $request['photo']['sha256'] ?? '') === 1
        && ($entry['photo_sha256'] ?? $request['photo']['sha256']) === $request['photo']['sha256']
        && hash('sha256', json_encode($request, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))
            === ($prepared['request_sha256'] ?? null), $reason);
    return [$row, $reservation, $observed['response']];
}

/** A public widget mismatch remains open after the provider and current native version agree. */
function publisherLegacyWavePublicReadback(callable $read): array
{
    try { $read(); }
    catch (RuntimeException $error) {
        if ($error->getMessage() !== 'transfer_target_keyboard_changed') throw $error;
        return ['public_readback_verified'=>false,'public_readback_reason'=>'transfer_target_keyboard_changed'];
    }
    return ['public_readback_verified'=>true];
}

function completePublisherLegacyWaveRow(ChannelPostRegistryService $registry, array $entry, array $row,
    string $digest, array $reservation, array $response): array
{
    $saved = $registry->completeLegacyPublisherHotelTransfer($reservation, $row, $digest, $response);
    $resolved = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $saved['start_payload']);
    requirePost(($resolved['version_id'] ?? null) === $saved['version_id']
        && ($resolved['publication_id'] ?? null) === $saved['publication_id']
        && ($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? null) === $entry['hotel_id'],
        'transfer_target_context_unconfirmed');
    return $saved + publisherLegacyWavePublicReadback(static fn() => publisherLegacyWaveTarget($entry, $reservation['button_url']));
}

function recoverPublisherLegacyWaveRow(PDO $pdo, ChannelPostRegistryService $registry, array $entry, string $digest,
    string $applicationSha, string $originalRun): array
{
    $mid = $entry['target_message_id'];
    $key = 'anytour-issue1566-historical-tg-media-'.$mid.'-v1';
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$key]); $acquired = transferTargetLockAcquired($lock->fetchColumn()); $lock->closeCursor();
    requirePost($acquired, 'transfer_target_editor_busy');
    try {
        $path = POST_OPS.'/'.$key.'/receipt.jsonl';
        requirePost(realpath($path) === $path && is_file($path), 'publisher_wave_saved_response_unconfirmed');
        $raw = file_get_contents($path, false, null, 0, 3_000_001);
        requirePost(is_string($raw), 'publisher_wave_saved_response_unconfirmed');
        [$row, $reservation, $response] = publisherLegacyWaveSavedResponse($raw, $entry, $digest, $applicationSha, $originalRun);
        $saved = completePublisherLegacyWaveRow($registry, $entry, $row, $digest, $reservation, $response);
        return ['ok'=>true,'message_id'=>$mid,'hotel_id'=>$entry['hotel_id'],'publication_id'=>$saved['publication_id'],
            'version_id'=>$saved['version_id'],'provider_write_attempts'=>0,'original_run_id'=>$originalRun]
            + array_intersect_key($saved, array_flip(['public_readback_verified','public_readback_reason']));
    } finally { $lock = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $lock->execute([$key]); $lock->closeCursor(); }
}

function applyPublisherLegacyWave(string $root, string $digest, string $applicationSha, string $runId): array
{
    $plan = publisherLegacyWavePlan($root, $digest);
    transferRuntime($root, $applicationSha);
    requirePost(preg_match('/\A[1-9][0-9]{0,19}\z/D', $runId) === 1 && realpath(POST_OPS) === POST_OPS,
        'publisher_wave_runtime_changed');
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/AnyTourPublisherBotConnection.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
        require_once $root.'/services/ChannelPostMediaService.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour', 'publisher_wave_runtime_changed');
    $base = ['ok'=>false,'schema'=>1,'operation'=>AnyTourPublisherLegacyPhotoWave::OPERATION,
        'application_sha'=>$applicationSha,'native_run_id'=>$runId,'plan_sha256'=>$digest,
        'supplier_requests'=>0,'bot_starts'=>0,'provider_write_attempts'=>0,'results'=>[],'readbacks'=>[]];
    $path = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    $lease = realpath($path) === $path && is_file($path) ? fopen($path, 'rb') : false;
    requirePost(is_resource($lease), 'transfer_price_lease_unknown');
    try {
        if (!acquireRankedPriceLease($lease, $path, 240_000)) {
            return $base + ['state'=>'not_started_editor_busy','reason'=>'transfer_content_editor_busy'];
        }
        $pdo = ConversationDb::connection();
        requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(), 'transfer_native_database_required');
        $registry = new ChannelPostRegistryService($pdo);
        $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
        requirePost(is_array($channel) && (int)$channel['id'] === 6 && (int)$channel['config_version'] === 2, 'publisher_wave_channel_changed');
        if ($digest === AnyTourPublisherLegacyPhotoWave::NEXT_DIGEST) {
            $original = AnyTourPublisherLegacyPhotoWave::row(AnyTourPublisherLegacyPhotoWave::DIGEST, '1256');
            try {
                $base['readbacks'][] = recoverPublisherLegacyWaveRow($pdo, $registry, $original, AnyTourPublisherLegacyPhotoWave::DIGEST,
                    'a1e073dfe1587fd0f4ad88d8998b163286cbfa68', '47799548656');
            } catch (Throwable $error) {
                $base['readbacks'][] = ['ok'=>false,'message_id'=>'1256','reason'=>transferReason($error),'provider_write_attempts'=>0];
            }
        }
        $mediaService = new \ChannelPostMediaService($registry);
        $connection = new \AnyTourPublisherBotConnection();
        $actor = publisherKeyboardActor($pdo, static fn(int $id): bool => $connection->mayConfigure($id));
        $status = $connection->status($actor);
        requirePost($status['configured'] === true && $status['username'] === \AnyTourPublisherBotConnection::USERNAME,
            'publisher_wave_not_configured');
        $version = (int)$status['version'];
        $verify = static function (array $binding, callable $request) use ($channel): array {
            $proof = (new ChannelPostButtonTransport($request))->verifyPublisher($channel, $binding);
            requirePost(($proof['state'] ?? '') === 'ready' && ($proof['receipt']['write_attempts'] ?? null) === 0,
                'publisher_media_rights_unconfirmed');
            return $binding;
        };
        $connection->withPublisher($actor, $version, $verify);
        $latest = transferLatestVisibleMid(readTransferPublicUrl('https://t.me/s/anytour'));
        foreach ($plan['rows'] as $entry) {
            $mid = $entry['target_message_id'];
            $key = 'anytour-issue1566-historical-tg-media-'.$mid.'-v1';
            $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
            $q->execute([$key]); $locked = transferTargetLockAcquired($q->fetchColumn()); $q->closeCursor();
            try {
                requirePost($locked, 'transfer_target_editor_busy');
                requirePost(!file_exists(POST_OPS.'/'.$key) && !is_link(POST_OPS.'/'.$key),
                    'transfer_previous_operation_do_not_replay');
                transferRequireOlderTarget($mid, $latest);
                transferRankedOfferScope([$entry]);
                transferNoTarget($pdo, $entry);
                $row = publisherLegacyWaveSource($pdo, $registry, $entry);
                $before = publisherLegacyWaveTarget($entry);
                $photo = null;
                if (($entry['photo_from_current_source'] ?? false) === true) {
                    $image = $mediaService->openTelegramHotelSourcePhoto($row['source_publication_id'], $row['source_version_id'], $row['hotel_id']);
                    requirePost(is_array($image), 'publisher_wave_source_image_unavailable');
                    try { $photo = stream_get_contents($image['stream'], \ChannelPostMediaService::MAX_IMAGE_BYTES + 1); }
                    finally { fclose($image['stream']); }
                    requirePost(is_string($photo) && strlen($photo) <= \ChannelPostMediaService::MAX_IMAGE_BYTES
                        && (@getimagesizefromstring($photo)[2] ?? null) === IMAGETYPE_JPEG, 'publisher_wave_source_image_unavailable');
                }
                $assert = static function (array $reservation) use ($registry, $row, $digest, $entry): void {
                    transferRankedOfferScope([$entry]);
                    $registry->assertTelegramHotelTransferReservation($reservation, $row, $digest);
                };
                $runtime = static fn() => transferRuntime($root, $applicationSha);
                $effects = [
                    'reserve'=>static fn(): array => $registry->reserveTelegramHotelTransfer($row, $digest,
                        static fn(array $validated, string $actual): bool => $row === $validated && $digest === $actual),
                    'prepare'=>static function (array $reservation) use ($entry, $root, $before, $mid, $photo): array {
                        $bytes = $photo ?? file_get_contents($root.'/'.$entry['photo_path']);
                        requirePost(is_string($bytes) && ($photo !== null || hash_equals($entry['photo_sha256'], hash('sha256', $bytes))),
                            'publisher_wave_photo_changed');
                        return ['body'=>['chat_id'=>'-1001845835645','message_id'=>$mid,
                            'media'=>['type'=>'photo','media'=>'attach://hotel_photo','caption'=>$entry['next_caption'],'caption_entities'=>[]],
                            'reply_markup'=>['inline_keyboard'=>[[['text'=>AnyTourPublisherLegacyPhotoWave::BUTTON,'url'=>$reservation['button_url']]]]],
                            'photo'=>['base64'=>base64_encode($bytes),'sha256'=>hash('sha256', $bytes)]],
                            'evidence'=>['target_before'=>$before]];
                    },
                    'assert'=>$assert,
                    'request'=>static fn(array $body, callable $markStarted): array => $connection->withPublisherLegacyPhoto($actor, $version, $digest, $body,
                        static function (array $binding, callable $request) use ($body, $markStarted, $verify, $entry): array {
                            $verify($binding, $request);
                            publisherLegacyWaveTarget($entry);
                            $markStarted();
                            return $request('telegram','POST','editMessageMedia',[],$body);
                        }),
                    'complete'=>static function (array $reservation, array $response) use ($registry, $row, $digest, $entry): array {
                        for ($attempt = 0; ; ++$attempt) {
                            try { return completePublisherLegacyWaveRow($registry, $entry, $row, $digest, $reservation, $response); }
                            catch (RuntimeException $error) {
                                if ($attempt >= 5 || $error->getMessage() !== 'publisher_media_native_observation_required') throw $error;
                                usleep(2_000_000);
                            }
                        }
                    },
                    'runtime'=>$runtime, 'context'=>['application_sha'=>$applicationSha,'native_run_id'=>$runId],
                ];
                $result = transferExecuteRow($row, $digest, $effects);
            } catch (RuntimeException $error) {
                $result = ['ok'=>false,'state'=>'held_before_provider','reason'=>transferReason($error),
                    'hotel_id'=>$entry['hotel_id'],'message_id'=>$mid,'url'=>'https://t.me/anytour/'.$mid,'provider_write_attempts'=>0];
            } finally {
                if ($locked) { $q = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$key]); $q->closeCursor(); }
            }
            $base['results'][] = $result;
            $base['provider_write_attempts'] += $result['provider_write_attempts'];
            $confirmedPending = $result['state'] === 'response_saved_completion_requires_readback'
                && ($result['reason'] ?? null) === 'publisher_media_native_observation_required';
            if (!$result['ok'] && $result['provider_write_attempts'] > 0 && !$confirmedPending
                && $result['state'] !== 'provider_message_id_rejected') break;
        }
        foreach ($base['results'] as $i=>$result) {
            if ($result['state'] !== 'response_saved_completion_requires_readback'
                || ($result['reason'] ?? null) !== 'publisher_media_native_observation_required') continue;
            try {
                $readback = recoverPublisherLegacyWaveRow($pdo, $registry, $plan['rows'][$i], $digest, $applicationSha, $runId);
                $base['results'][$i] = ['ok'=>true,'state'=>'native_and_registry_verified','publication_id'=>$readback['publication_id'],
                    'version_id'=>$readback['version_id'],'hotel_id_verified'=>true,'photo_caption_button_verified'=>true,
                    'original_message_id_and_date_preserved'=>true]
                    + array_intersect_key($readback, array_flip(['public_readback_verified','public_readback_reason']))
                    + array_diff_key($result, ['reason'=>true]);
            } catch (Throwable $error) { /* Original result is durable; the provider is never retried. */ }
        }
        $base['ok'] = count($base['results']) === count($plan['rows']) && !in_array(false, array_column($base['results'], 'ok'), true);
        return $base;
    } finally { fclose($lease); }
}

function publisherHotelButtonWavePlan(string $root, string $digest): array
{
    $plan = AnyTourPublisherHotelButtonWave::plan($digest);
    foreach ($plan['rows'] as $entry) {
        requirePost(hash_equals($entry['next_caption_sha256'], hash('sha256', $entry['next_caption']))
            && transferCaptionOmitsMonitorPrice($entry['next_caption'])
            && transferRankedPriorKeyboard($entry) === $entry['prior_keyboard'],
            'publisher_button_wave_plan_invalid');
    }
    return $plan;
}

/** Public preimage/readback for a markup-only edit. Photo and caption are frozen, not rewritten. */
function publisherHotelButtonWaveTarget(array $entry, ?string $buttonUrl = null): array
{
    $mid = $entry['target_message_id'];
    $expected = $buttonUrl === null ? $entry['prior_keyboard']
        : [[['text'=>AnyTourPublisherHotelButtonWave::BUTTON, 'url'=>$buttonUrl]]];
    $result = transferTargetPublicViews($mid,
        readTransferPublicUrl('https://t.me/anytour/'.$mid.'?embed=1&mode=tme'),
        readTransferPublicUrl('https://t.me/s/anytour?before='.((int)$mid + 1)),
        $expected, false, false, $buttonUrl !== null);
    requirePost($result['single_photo'] && $result['published_unixtime'] === $entry['target_published_unixtime']
        && $result['caption_sha256'] === $entry['next_caption_sha256'], 'publisher_button_wave_public_changed');
    return $result;
}

function publisherHotelButtonWaveSource(PDO $pdo, ChannelPostRegistryService $registry, array $entry,
    array $before): array
{
    $source = $registry->publication($entry['source_publication_id']);
    $media = $source['snapshot']['attachments'][0] ?? [];
    requirePost(is_string($media['telegram_file_id'] ?? null) && is_string($media['file_unique_id'] ?? null)
        && is_string($source['snapshot']['text'] ?? null)
        && is_string($before['photo_marker_sha256'] ?? null), 'transfer_source_photo_changed');
    $row = transferRegistryRow([
        'hotel_id'=>$entry['hotel_id'], 'source_message_id'=>$entry['source_message_id'],
        'source_publication_id'=>$entry['source_publication_id'], 'source_version_id'=>$source['version_id'],
        'source_content_hash'=>$source['content_hash'],
        'source_caption_sha256'=>hash('sha256', $source['snapshot']['text']),
        'source_file_id_sha256'=>hash('sha256', $media['telegram_file_id']),
        'source_file_unique_id_sha256'=>hash('sha256', $media['file_unique_id']),
        'target_message_id'=>$entry['target_message_id'],
        'target_published_unixtime'=>$entry['target_published_unixtime'],
        'target_caption_sha256'=>$entry['next_caption_sha256'],
        'target_photo_marker_sha256'=>$before['photo_marker_sha256'], 'target_config_version'=>2,
        'next_caption'=>$entry['next_caption'], 'next_caption_sha256'=>$entry['next_caption_sha256'],
        'button_text'=>AnyTourPublisherHotelButtonWave::BUTTON, 'bot_url'=>'https://t.me/anyru_bot',
        'price_record_id'=>null,
    ]);
    transferSource($pdo, $registry, $row);
    $public = parseTransferPublicWidget(readTransferPublicUrl(
        'https://t.me/any_toour/'.$entry['source_message_id'].'?embed=1&mode=tme'),
        'any_toour', $entry['source_message_id']);
    requirePost($public['single_photo'] && $public['caption_sha256'] === $row['source_caption_sha256'],
        'transfer_source_public_changed');
    return $row;
}

function publisherHotelButtonWaveExecuteRow(PDO $pdo, ChannelPostRegistryService $registry,
    \AnyTourPublisherBotConnection $connection, int $actor, int $version, array $channel, array $entry,
    string $digest, string $applicationSha, string $runId, int $latest): array
{
    $mid = $entry['target_message_id'];
    $targetLock = 'anytour-issue1566-historical-tg-button-'.$mid.'-v1';
    $registered = AnyTourPublisherHotelButtonWave::registered($digest);
    $key = $registered ? 'anytour-issue1566-historical-tg-button-'.$mid.'-v2' : $targetLock;
    $directory = POST_OPS.'/'.$key;
    $record = null; $reservation = null; $attempts = 0; $responseSaved = false;
    $base = ['hotel_id'=>$entry['hotel_id'], 'message_id'=>$mid, 'url'=>'https://t.me/anytour/'.$mid,
        'operation'=>$key];
    $q = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $q->execute([$targetLock]); $locked = transferTargetLockAcquired($q->fetchColumn()); $q->closeCursor();
    try {
        requirePost($locked, 'transfer_target_editor_busy');
        requirePost(!file_exists($directory) && !is_link($directory), 'transfer_previous_operation_do_not_replay');
        transferRequireOlderTarget($mid, $latest);
        transferRankedOfferScope([$entry]);
        if ($registered) {
            $legacyJournal = POST_OPS.'/'.$targetLock;
            requirePost(!file_exists($legacyJournal) && !is_link($legacyJournal), 'transfer_previous_operation_do_not_replay');
            transferNoDuplicateHotel($pdo, $entry);
        } else {
            transferNoTarget($pdo, $entry);
        }
        $before = publisherHotelButtonWaveTarget($entry);
        $row = publisherHotelButtonWaveSource($pdo, $registry, $entry, $before);
        $runtime = static fn() => transferRuntime(dirname(__DIR__), $applicationSha);
        $runtime();
        if ($registered) $reservation = $registry->assertRegisteredPublisherHotelButtonTarget($row, $digest);
        requirePost(mkdir($directory, 0700), 'transfer_operation_creation_failed');
        $record = fopen($directory.'/receipt.jsonl', 'x+b');
        requirePost(is_resource($record) && flock($record, LOCK_EX | LOCK_NB), 'transfer_journal_unavailable');
        transferJournal($record, ['state'=>'intent_saved','operation'=>AnyTourPublisherHotelButtonWave::OPERATION,
            'plan_sha256'=>$digest,'row'=>$row,'execution'=>['application_sha'=>$applicationSha,'native_run_id'=>$runId],
            'target_before'=>$before]);
        if (!$registered) {
            $reservation = $registry->reserveTelegramHotelTransfer($row, $digest,
                static fn(array $validated, string $actual): bool => $row === $validated && $digest === $actual);
        }
        transferJournal($record, ['state'=>'identity_reserved','plan_sha256'=>$digest,'reservation'=>$reservation]);
        $body = ['chat_id'=>'-1001845835645','message_id'=>$mid,
            'reply_markup'=>['inline_keyboard'=>[[['text'=>AnyTourPublisherHotelButtonWave::BUTTON,
                'url'=>$reservation['button_url']]]]]];
        requirePost(ChannelPostApiTransport::publisherHotelButtonPayload($body, $digest) === $body,
            'publisher_button_wave_payload_invalid');
        transferJournal($record, ['state'=>'request_prepared','request'=>$body,'evidence'=>[
            'caption_sha256'=>$before['caption_sha256'],'photo_marker_sha256'=>$before['photo_marker_sha256'],
            'published_unixtime'=>$before['published_unixtime'],'prior_keyboard'=>$entry['prior_keyboard']],
            'request_sha256'=>hash('sha256', json_encode($body,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR))]);
        $runtime();
        if (!$registered) $registry->assertTelegramHotelTransferReservation($reservation, $row, $digest);
        $response = $connection->withPublisherHotelButton($actor, $version, $digest, $body,
            static function (array $binding, callable $request) use ($channel, $body, $entry, $before,
                $record, &$attempts, $registered, $registry, $row, $digest, $reservation, $pdo): array {
                $proof = (new ChannelPostButtonTransport($request))->verifyPublisher($channel, $binding);
                requirePost(($proof['state'] ?? '') === 'ready' && ($proof['receipt']['write_attempts'] ?? null) === 0,
                    'publisher_button_rights_unconfirmed');
                $fresh = publisherHotelButtonWaveTarget($entry);
                requirePost($fresh['caption_sha256'] === $before['caption_sha256']
                    && $fresh['photo_marker_sha256'] === $before['photo_marker_sha256']
                    && $fresh['published_unixtime'] === $before['published_unixtime'],
                    'publisher_button_wave_public_changed');
                if ($registered) {
                    transferNoDuplicateHotel($pdo, $entry);
                    requirePost($registry->assertRegisteredPublisherHotelButtonTarget($row, $digest) === $reservation,
                        'publisher_button_wave_registered_target_changed');
                }
                transferJournal($record, ['state'=>'provider_edit_started','provider_write_attempts'=>1]);
                $attempts = 1;
                return $request('telegram', 'POST', 'editMessageReplyMarkup', [], $body);
            });
        requirePost($attempts === 1 && is_array($response), 'transfer_provider_response_invalid');
        transferJournal($record, ['state'=>'provider_response_saved','response'=>$response]);
        $responseSaved = true;
        $runtime();
        $saved = $registered ? null : $registry->completePublisherHotelButtonTransfer($reservation, $row, $digest, $response);
        $after = null;
        for ($read = 0; $read < 5; ++$read) {
            try { $after = publisherHotelButtonWaveTarget($entry, $reservation['button_url']); break; }
            catch (RuntimeException $error) {
                if ($read === 4) throw $error;
                usleep(1_000_000);
            }
        }
        requirePost($after['caption_sha256'] === $before['caption_sha256']
            && $after['photo_marker_sha256'] === $before['photo_marker_sha256']
            && $after['published_unixtime'] === $before['published_unixtime'],
            'publisher_button_wave_content_changed');
        $saved ??= $registry->completePublisherHotelButtonTransfer($reservation, $row, $digest, $response);
        $resolved = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $saved['start_payload']);
        requirePost(is_array($resolved) && ($resolved['publication_id'] ?? null) === $saved['publication_id']
            && ($resolved['version_id'] ?? null) === $saved['version_id']
            && (int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $entry['hotel_id'],
            'transfer_target_context_unconfirmed');
        $result = $base + ['ok'=>true,'state'=>'native_and_registry_verified',
            'provider_write_attempts'=>1,'publication_id'=>$saved['publication_id'],'version_id'=>$saved['version_id'],
            'button_url'=>$reservation['button_url'],'hotel_id_verified'=>true,'button_verified'=>true,
            'photo_caption_button_verified'=>true,'public_readback_verified'=>true,
            'photo_preserved'=>true,'caption_preserved'=>true,'original_message_id_and_date_preserved'=>true];
        transferJournal($record, $result);
        return $result;
    } catch (Throwable $error) {
        $result = $base + ['ok'=>false,'state'=>$attempts
            ? ($responseSaved ? 'response_saved_completion_requires_readback' : 'provider_outcome_unknown')
            : 'held_before_provider','reason'=>transferReason($error),'provider_write_attempts'=>$attempts];
        if (is_array($reservation)) $result['reserved_publication_id'] = $reservation['publication_id'] ?? null;
        if (is_resource($record)) { try { transferJournal($record, $result); } catch (Throwable $ignored) {} }
        return $result;
    } finally {
        if (is_resource($record)) fclose($record);
        if ($locked) { $q = $pdo->prepare('SELECT RELEASE_LOCK(?)'); $q->execute([$targetLock]); $q->closeCursor(); }
    }
}

function applyPublisherHotelButtonWave(string $root, string $digest, string $applicationSha, string $runId): array
{
    $plan = publisherHotelButtonWavePlan($root, $digest);
    transferRuntime($root, $applicationSha);
    requirePost(preg_match('/\A[1-9][0-9]{0,19}\z/D', $runId) === 1 && realpath(POST_OPS) === POST_OPS,
        'publisher_button_wave_runtime_changed');
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/AnyTourPublisherBotConnection.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour', 'publisher_button_wave_runtime_changed');
    $base = ['ok'=>false,'schema'=>1,'operation'=>AnyTourPublisherHotelButtonWave::OPERATION,
        'application_sha'=>$applicationSha,'native_run_id'=>$runId,'plan_sha256'=>$digest,
        'supplier_requests'=>0,'bot_starts'=>0,'provider_write_attempts'=>0,'results'=>[]];
    $path = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    $lease = realpath($path) === $path && is_file($path) ? fopen($path, 'rb') : false;
    requirePost(is_resource($lease), 'transfer_price_lease_unknown');
    try {
        if (!acquireRankedPriceLease($lease, $path, 240_000)) {
            return $base + ['state'=>'not_started_editor_busy','reason'=>'transfer_content_editor_busy'];
        }
        $pdo = ConversationDb::connection();
        requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(),
            'transfer_native_database_required');
        $registry = new ChannelPostRegistryService($pdo);
        $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
        requirePost(is_array($channel) && (int)$channel['id'] === 6 && (int)$channel['config_version'] === 2,
            'publisher_button_wave_channel_changed');
        $connection = new \AnyTourPublisherBotConnection();
        $actor = publisherKeyboardActor($pdo, static fn(int $id): bool => $connection->mayConfigure($id));
        $status = $connection->status($actor);
        requirePost($status['configured'] === true && $status['username'] === \AnyTourPublisherBotConnection::USERNAME,
            'publisher_button_wave_not_configured');
        $version = (int)$status['version'];
        $connection->withPublisher($actor, $version,
            static function (array $binding, callable $request) use ($channel): array {
                $proof = (new ChannelPostButtonTransport($request))->verifyPublisher($channel, $binding);
                requirePost(($proof['state'] ?? '') === 'ready' && ($proof['receipt']['write_attempts'] ?? null) === 0,
                    'publisher_button_rights_unconfirmed');
                return $binding;
            });
        $latest = transferLatestVisibleMid(readTransferPublicUrl('https://t.me/s/anytour'));
        foreach ($plan['rows'] as $entry) {
            $result = publisherHotelButtonWaveExecuteRow($pdo, $registry, $connection, $actor, $version,
                $channel, $entry, $digest, $applicationSha, $runId, $latest);
            $base['results'][] = $result;
            $base['provider_write_attempts'] += $result['provider_write_attempts'];
            if (!$result['ok'] && $result['provider_write_attempts'] > 0) break;
        }
        $base['ok'] = count($base['results']) === count($plan['rows'])
            && !in_array(false, array_column($base['results'], 'ok'), true);
        return $base;
    } finally { fclose($lease); }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    ini_set('display_errors', '0'); ini_set('log_errors', '0');
    $exitCode = 2;
    $command = $argv[1] ?? '';
    $packetCheck = $command === '--check-ranked-transfer-data' && count($argv) === 4;
    $packetApply = $command === '--apply-ranked-transfer-data' && count($argv) === 6;
    $sourceBindings = $command === '--check-telegram-source-bindings';
    $publisherLegacyWave = in_array($command, ['--check-publisher-legacy-wave','--apply-publisher-legacy-wave'], true);
    $publisherButtonWave = in_array($command, ['--check-publisher-hotel-button-wave','--apply-publisher-hotel-button-wave'], true);
    $packetPlan = null;
    $publisherPilot = in_array($command, ['--check-publisher-keyboard-pilot','--apply-publisher-keyboard-pilot'], true);
    $publisherMediaPilot = in_array($command, ['--check-publisher-media-pilot','--apply-publisher-media-pilot'], true);
    $prewriteResume = $command==='--apply-closed-prewrite-resume';
    $rankedUnreached = in_array($command, ['--check-ranked-unreached','--apply-ranked-unreached'], true);
    $rankedResume = in_array($command, ['--check-ranked-resume','--apply-ranked-resume'], true);
    $rankedContinuation = $rankedUnreached || $rankedResume || in_array($command, ['--check-ranked-continuation','--apply-ranked-continuation'], true);
    $remaining = in_array($command, ['--check-remaining-transfer-plan','--apply-remaining-transfer'], true);
    $next = $remaining || in_array($command, ['--check-next-transfer-plan','--apply-next-transfer'], true);
    try {
        if ($rankedContinuation || $prewriteResume || in_array($command, ['--check-ranked-transfer-plan','--apply-ranked-transfer'], true)) {
            $selected = $argv[2] ?? '';
            transferRankedProfile($selected);
            $next = $selected;
        }
        $root = dirname(__DIR__);
        if ($packetCheck || $packetApply) {
            if ($packetApply) transferRuntime($root, $argv[3]);
            $packetPlan = transferRankedPacket($packetApply ? $argv[5] : $argv[3], $argv[2],
                $packetApply ? $argv[3] : null);
            $next = $argv[2];
        }
        $parent = $rankedUnreached ? rankedUnreachedEvidence() : null;
        if ($publisherButtonWave && $command === '--check-publisher-hotel-button-wave' && count($argv) === 3) {
            $plan = publisherHotelButtonWavePlan($root, $argv[2]);
            $result = ['ok'=>true,'mode'=>'offline_plan_check','operation'=>$plan['operation'],'plan_sha256'=>$argv[2],
                'production_writes'=>0,'provider_writes'=>0,'media_writes'=>0,
                'hotel_ids'=>array_column($plan['rows'],'hotel_id'),
                'message_ids'=>array_column($plan['rows'],'target_message_id')];
        } elseif ($publisherButtonWave && $command === '--apply-publisher-hotel-button-wave' && count($argv) === 5) {
            $result = applyPublisherHotelButtonWave($root, $argv[2], $argv[3], $argv[4]);
        } elseif ($publisherLegacyWave && $command === '--check-publisher-legacy-wave' && count($argv) === 3) {
            $plan = publisherLegacyWavePlan($root, $argv[2]);
            $result = ['ok'=>true,'mode'=>'offline_plan_check','operation'=>$plan['operation'],'plan_sha256'=>$argv[2],
                'production_writes'=>0,'provider_writes'=>0,'hotel_ids'=>array_column($plan['rows'],'hotel_id'),
                'message_ids'=>array_column($plan['rows'],'target_message_id')];
        } elseif ($publisherLegacyWave && $command === '--apply-publisher-legacy-wave' && count($argv) === 5) {
            $result = applyPublisherLegacyWave($root, $argv[2], $argv[3], $argv[4]);
        } elseif ($sourceBindings && count($argv) === 4) {
            $result = checkTelegramSourceBindings($root, $argv[2], $argv[3]);
        } elseif ($publisherMediaPilot && count($argv) === 3 && $command === '--check-publisher-media-pilot') {
            $plan = publisherMediaPlan($root, $argv[2]);
            $result = ['ok'=>true, 'operation'=>$plan['operation'], 'mode'=>'offline_plan_check',
                'plan_sha256'=>$argv[2], 'production_writes'=>0, 'provider_writes'=>0,
                'full_transfer'=>false, 'full_transfer_requested'=>true, 'message_id'=>'1058', 'hotel_id'=>2514];
        } elseif ($publisherMediaPilot && count($argv) === 5 && $command === '--apply-publisher-media-pilot') {
            $result = applyPublisherMediaPilot($root, $argv[2], $argv[3], $argv[4]);
        } elseif ($publisherPilot && count($argv) === 3 && $command === '--check-publisher-keyboard-pilot') {
            $plan = publisherKeyboardPlan($root, $argv[2]);
            $result = ['ok'=>true, 'operation'=>$plan['operation'], 'mode'=>'offline_plan_check',
                'plan_sha256'=>$argv[2], 'production_writes'=>0, 'provider_writes'=>0,
                'full_transfer'=>false, 'message_id'=>'1047'];
        } elseif ($publisherPilot && count($argv) === 5 && $command === '--apply-publisher-keyboard-pilot') {
            $result = applyPublisherKeyboardPilot($root, $argv[2], $argv[3], $argv[4]);
        } elseif ($packetCheck || (count($argv) === 3 && in_array($command, ['--check-transfer-plan','--check-next-transfer-plan','--check-ranked-transfer-plan','--check-remaining-transfer-plan','--check-ranked-continuation','--check-ranked-resume','--check-ranked-unreached'], true))) {
            $planFile = transferProfileFile($next);
            $raw = $packetPlan ?? file_get_contents($root.'/'.$planFile, false, null, 0, 64001);
            requirePost(is_string($raw), 'transfer_plan_unavailable');
            $plan = transferPlanFromBytes($raw, $argv[2], $next);
            if ($remaining) $plan = selectRemainingTransferRows($plan);
            if ($rankedContinuation) $plan = selectRankedContinuationRows($plan, $argv[2]);
            if ($rankedUnreached) $plan = selectRankedUnreachedRows($plan, $argv[2], $parent);
            if ($rankedResume) $plan['operation']=RANKED_RESUME_OPERATION;
            $result = ['ok'=>true,'operation'=>$plan['operation'],'mode'=>'offline_plan_check',
                'production_writes'=>0,'provider_writes'=>0,'plan_sha256'=>hash('sha256',$raw),
                'rows'=>array_map(static fn(array $row): array => ['hotel_id'=>$row['hotel_id'],
                    'target_url'=>'https://t.me/anytour/'.$row['target_message_id'],
                    'caption_sha256'=>$row['next_caption_sha256']], $plan['rows'])] + ($rankedUnreached ? ['parent_run_id'=>$parent['parent_run_id']] : []);
        } elseif ($packetApply || (count($argv) === 5 && in_array($command, ['--apply-transfer','--apply-next-transfer','--apply-ranked-transfer','--apply-remaining-transfer','--apply-ranked-continuation','--apply-ranked-resume','--apply-closed-prewrite-resume','--apply-ranked-unreached'], true))) {
            $result = applyTransferPlan($root, $argv[2], $argv[3], $argv[4], $next, $remaining, $rankedContinuation, $rankedResume, $prewriteResume, $parent, $packetPlan);
        } else {
            throw new RuntimeException('transfer_explicit_command_required');
        }
        $exitCode = $result['ok'] ? 0 : 2;
    } catch (Throwable $error) {
        // A global failure may occur after a row was confirmed. Do not infer zero
        // writes from this summary; each original per-target journal is retained.
        $result = ['ok'=>false,'operation'=>$rankedUnreached ? RANKED_UNREACHED_OPERATION : ($rankedResume ? RANKED_RESUME_OPERATION : ($rankedContinuation ? RANKED_CONTINUATION_OPERATION
            : ($remaining ? REMAINING_TRANSFER_OPERATION : transferProfileOperation($next)))),'state'=>'requires_readback',
            'reason'=>transferReason($error)];
        if ($publisherLegacyWave) $result = ['ok'=>false,'operation'=>AnyTourPublisherLegacyPhotoWave::OPERATION,
            'state'=>'requires_readback','reason'=>transferReason($error)];
        if ($publisherButtonWave) $result = ['ok'=>false,'operation'=>AnyTourPublisherHotelButtonWave::OPERATION,
            'state'=>'requires_readback','reason'=>transferReason($error)];
        if ($sourceBindings) $result = ['ok'=>false, 'operation'=>'telegram_hotel_source_binding_v1',
            'state'=>'requires_readback'] + sourceBindingDiagnosticFailure($error);
        if ($publisherPilot) $result = ['ok'=>false, 'operation'=>'hotel_publisher_keyboard_pilot',
            'state'=>'requires_readback', 'full_transfer'=>false, 'message_id'=>'1047', 'reason'=>transferReason($error)];
        if ($publisherMediaPilot) $result = ['ok'=>false, 'operation'=>'hotel_publisher_media_pilot',
            'state'=>'requires_readback', 'full_transfer'=>false, 'full_transfer_requested'=>true,
            'message_id'=>'1058', 'hotel_id'=>2514, 'reason'=>transferReason($error)];
    }
    echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($exitCode);
}
