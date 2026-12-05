<?php
declare(strict_types=1);

namespace AnyTour\TelegramHotelRevision;

use DateTimeImmutable;
use DateTimeZone;
use PharData;
use PromotedHotelPriceWriter;
use RuntimeException;
use function AnyTour\ExistingPostBatch\parseTransferPublicWidget;
use function AnyTour\ExistingPostBatch\requirePost;
use function AnyTour\ExistingPostBatch\telegramMainBindingHotelTitleValid;
use function AnyTour\ExistingPostBatch\telegramMainBindingSha256;
use const AnyTour\ExistingPostBatch\TELEGRAM_MAIN_BINDING_TTL;

require_once __DIR__.'/anytour_existing_post_batch.php';
require_once dirname(__DIR__).'/services/PromotedHotelPriceWriter.php';

/** Local files only. The caller obtains original ZIP digests independently from authenticated GitHub run metadata. */
function localFile(string $path, int $maxBytes): string
{
    $file = realpath($path);
    requirePost($file !== false && is_file($file) && filesize($file) <= $maxBytes, 'local_input_unavailable');
    return $file;
}

function pinnedMember(string $path, string $digest, string $name): string
{
    $file = localFile($path, 2_000_000);
    $bytes = file_get_contents($file, false, null, 0, 2_000_001);
    requirePost(is_string($bytes) && strlen($bytes) <= 2_000_000 && preg_match('/\A[a-f0-9]{64}\z/D', $digest) === 1
        && hash_equals($digest, hash('sha256', $bytes)), 'artifact_digest_mismatch');
    // PharData opens by filename. Use a private copy of exactly the bytes whose digest was verified.
    $dir = sys_get_temp_dir().'/telegram-revision-'.bin2hex(random_bytes(16));
    requirePost(mkdir($dir, 0700), 'local_snapshot_unavailable');
    $copy = $dir.'/evidence.zip';
    try {
        requirePost(file_put_contents($copy, $bytes) === strlen($bytes), 'local_snapshot_unavailable');
        $zip = new PharData($copy);
        requirePost(count($zip) === 1 && isset($zip[$name]) && $zip[$name]->getSize() <= 2_000_000, 'artifact_member_invalid');
        return $zip[$name]->getContent();
    } finally {
        unset($zip);
        if (is_file($copy)) unlink($copy);
        rmdir($dir);
    }
}

function document(string $raw): array
{
    $value = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
    requirePost(is_array($value), 'json_document_required');
    return $value;
}

function oneRow(array $rows, string $key, string $mid, bool $telegramOnly = false): array
{
    $found = array_values(array_filter($rows, static fn($r) => is_array($r) && ($r[$key] ?? null) === $mid
        && (!$telegramOnly || ($r['platform'] ?? null) === 'telegram')));
    requirePost(count($found) === 1, 'missing_or_ambiguous_publication');
    return $found[0];
}

function sourceReceipt(string $lines, string $manifestBytes): array
{
    $events = explode("\n", rtrim($lines, "\r\n"));
    $result = document(array_pop($events));
    foreach ($events as $line) {
        $event = document($line);
        requirePost(($event['progress'] ?? null) === 'existing_caption_quality_revised' && !isset($event['ok']),
            'unexpected_original_event');
    }
    $manifest = document($manifestBytes);
    $mode = 'approved_existing_caption_quality_revision';
    requirePost(($result['ok'] ?? null) === true && ($result['mode'] ?? null) === $mode
        && ($manifest['update_kind'] ?? null) === $mode && ($manifest['schema_version'] ?? null) === 1
        && is_string($result['operation'] ?? null) && $result['operation'] === ($manifest['operation'] ?? null)
        && preg_match('/\A[a-f0-9]{40}\z/D', $result['installed_sha'] ?? '') === 1
        && $result['installed_sha'] === ($manifest['expected_installed_sha'] ?? null)
        && ($result['manifest_sha256'] ?? null) === hash('sha256', $manifestBytes)
        && is_array($result['posts'] ?? null) && array_is_list($result['posts'])
        && is_array($manifest['rows'] ?? null) && array_is_list($manifest['rows'])
        && count($result['posts']) > 0 && count($result['posts']) === count($manifest['rows'])
        && ($result['verified_posts'] ?? null) === count($result['posts'])
        && ($manifest['row_count'] ?? null) === count($manifest['rows'])
        && ($result['new_posts_created'] ?? null) === 0 && ($result['button_write_attempts'] ?? null) === 0
        && ($result['configuration_write_attempts'] ?? null) === 0, 'original_receipt_unverified');
    return [$manifest, $result];
}

function nativeReceipt(string $bytes, string $appSha, string $run, ?int $now = null): array
{
    $d = document($bytes);
    $c = $d['channel'] ?? [];
    requirePost(preg_match('/\A[a-f0-9]{40}\z/D', $appSha) === 1 && preg_match('/\A[1-9][0-9]*\z/D', $run) === 1
        && ($d['application_sha'] ?? null) === $appSha && (string)($d['native_run_id'] ?? '') === $run
        && ($d['native_run_attempt'] ?? null) === 1 && ($d['schema'] ?? null) === 1 && ($d['issue'] ?? null) === 1566
        && ($d['operation'] ?? null) === 'telegram_main_hotel_missing_tvid_observation_v1'
        && ($c['registry_id'] ?? null) === 6 && ($c['chat_id'] ?? null) === '-1001845835645'
        && ($c['source_key'] ?? null) === 'tg_anytour_msk' && ($c['handle'] ?? null) === 'anytour'
        && ($c['bot_key'] ?? null) === 'anyru_bot' && is_int($c['config_version'] ?? null) && $c['config_version'] > 0
        && ($d['ok'] ?? null) === true && ($d['scope_read_complete'] ?? null) === true
        && ($d['read_only'] ?? null) === true && ($d['write_admission'] ?? null) === false
        && is_array($d['rows'] ?? null) && array_is_list($d['rows']) && count($d['rows']) <= 25
        && ($d['rows_observed'] ?? null) === count($d['rows']) && ($d['rows_with_unavailable_native_observation'] ?? null) === 0
        && ($d['production_writes'] ?? null) === 0 && ($d['provider_writes'] ?? null) === 0
        && ($d['bot_starts'] ?? null) === 0 && ($d['provider_requests'] ?? null) === 0, 'native_receipt_unverified');
    $stamp = $d['finished_at_utc'] ?? '';
    $finished = is_string($stamp) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $stamp) : false;
    $now ??= time();
    requirePost($finished && $finished->format('Y-m-d\TH:i:sP') === $stamp
        && $finished->getTimestamp() <= $now && $now - $finished->getTimestamp() < TELEGRAM_MAIN_BINDING_TTL,
        'stale_native_observation');
    requirePost(($d['excluded_pr1790_mids'] ?? null) === ['1763','1784','1787','1788','1790'], 'wrong_exclusion_scope');
    return $d;
}

function unchangedPriceRevision(string $approvedBody, string $caption): bool
{
    if ($approvedBody !== '' && $approvedBody === $caption) return true;
    if ($approvedBody === '' || !str_starts_with($caption, $approvedBody."\n\n")) return false;
    $block = substr($caption, strlen($approvedBody) + 2);
    // Deliberately accept the two-adult PRICE format. The shared formatter checks UTF-16 length and existing prices.
    $pattern = '~\A💰 От [1-9][0-9]{0,2}(?: [0-9]{3})* ₽ за двоих\n'
        .'✈️ Вылет из [\p{L} -]{1,64} ([0-9]{2}\.[0-9]{2}\.[0-9]{4}) · [1-9][0-9]? (?:ночь|ночи|ночей)\n'
        .'👥 2 взрослых\n🛏 [\p{L}\p{N} +&()\'.,/-]{1,120}\n🍽 [\p{L}\p{N} +&()\'.,/-]{1,120}\n'
        .'Цена найдена мониторингом ([0-9]{2}\.[0-9]{2}\.[0-9]{4}, [0-9]{2}:[0-9]{2}) МСК\. Стоимость и наличие могут измениться\.\z~uD';
    if (preg_match($pattern, $block, $m) !== 1) return false;
    foreach ([['d.m.Y', $m[1]], ['d.m.Y, H:i', $m[2]]] as [$format, $raw]) {
        $parsed = DateTimeImmutable::createFromFormat('!'.$format, $raw, new DateTimeZone('Europe/Moscow'));
        if (!$parsed || $parsed->format($format) !== $raw) return false;
    }
    return PromotedHotelPriceWriter::revision($approvedBody, $block, true) === $caption;
}

/** The original writer pinned the full caption. One complete hotel heading must identify the supplied name. */
function originalHotelHeadingMatches(string $caption, string $title): bool
{
    $prefix = '^\h*(?:✈\x{FE0F}?\h+)?';
    $count = preg_match_all('~'.$prefix.'([^\r\n]+?)\h+[1-5]\h*\*(?:\h+[—–-]\h+[^\r\n]+)?\h*\r?$~mu',
        $caption, $headings);
    if ($count === false || $count > 1) return false;
    $heading = $count === 1 ? $headings[1][0] : trim($caption);
    return preg_match('~\A'.preg_quote($title, '~').'\z~iuD', $heading) === 1;
}

function compare(array $case, array $manifest, array $original, array $native): array
{
    $mid = $case['mid'];
    $hotel = $case['hotel_id'];
    requirePost(telegramMainBindingHotelTitleValid($case['hotel_title']), 'invalid_hotel_title');
    $url = 'https://t.me/anytour/'.$mid;
    $m = oneRow($manifest['rows'], 'message_id', $mid, true);
    $o = oneRow($original['posts'], 'message_id', $mid, true);
    $n = oneRow($native['rows'], 'mid', $mid);
    requirePost(is_string($o['photo_signature'] ?? null) && is_string($o['button_url_sha256'] ?? null), 'native_photo_or_button_changed');
    $id = $o['publication_id'] ?? null;
    $version = $o['version_id'] ?? null;
    requirePost(is_int($id) && $id > 0 && is_int($version) && $version > 0
        && ($m['hotel_id'] ?? null) === $hotel && ($o['hotel_id'] ?? null) === $hotel
        && ($m['publication_id'] ?? null) === $id && ($n['publication_id'] ?? null) === $id
        && is_int($n['current_version_id'] ?? null) && $version <= $n['current_version_id']
        && is_int($m['version_id'] ?? null) && $m['version_id'] > 0 && $m['version_id'] < $version
        && $m['version_id'] === ($o['previous_version_id'] ?? null)
        && ($o['post_url'] ?? null) === $url && ($m['post_url'] ?? null) === $url
        && ($m['source_key'] ?? null) === 'tg_anytour_msk' && ($o['source_key'] ?? null) === $m['source_key']
        && ($o['caption_correction_operation'] ?? null) === $manifest['operation']
        && ($o['state'] ?? null) === 'sent' && ($o['body_photo_button_verified'] ?? null) === true
        && ($o['formatting_verified'] ?? null) === true && ($o['existing_message_reused'] ?? null) === true
        && ($o['existing_token_resolves_to_current_version'] ?? null) === true, 'historical_identity_changed');
    $body = $m['new_text'] ?? null;
    requirePost(is_string($body) && is_string($m['old_text'] ?? null)
        && ($m['old_text_sha256'] ?? null) === hash('sha256', $m['old_text'])
        && ($o['previous_text_sha256'] ?? null) === $m['old_text_sha256']
        && originalHotelHeadingMatches($m['old_text'], $case['hotel_title'])
        && ($m['approved_copy_sha256'] ?? null) === hash('sha256', $body)
        && ($m['new_text_sha256'] ?? null) === $m['approved_copy_sha256']
        && ($o['text_sha256'] ?? null) === $m['approved_copy_sha256'], 'historical_caption_changed');
    $photo = $o['photo_signature'] ?? '';
    requirePost(preg_match('/\Atelegram:([A-Za-z0-9_-]{8,191})\z/D', $photo, $sig) === 1
        && ($m['photo_signature'] ?? null) === $photo && ($n['native_photo_sha256'] ?? null) === hash('sha256', $sig[1])
        && ($o['button_url_sha256'] ?? null) === ($m['button_url_sha256'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/D', $o['button_url_sha256'] ?? '') === 1
        && $o['button_url_sha256'] === ($n['button_sha256'] ?? null)
        && !empty($o['button_text']) && $o['button_text'] === ($manifest['button_text'] ?? null)
        && ($m['config_version'] ?? null) === $native['channel']['config_version'], 'native_photo_or_button_changed');
    requirePost(($n['native_state'] ?? null) === 'sent' && array_key_exists('hotel_id', $n) && $n['hotel_id'] === null
        && ($n['status'] ?? null) === 'native_structure_matches_missing_hotel_id' && ($n['reasons'] ?? null) === []
        && ($n['canonical_url_matches'] ?? null) === true && ($n['one_expected_button'] ?? null) === true
        && ($n['single_native_photo'] ?? null) === true && ($n['self_token_current'] ?? null) === true
        && ($n['native_claim_held_or_unknown'] ?? null) === false && ($n['content_journal'] ?? null) === 'absent'
        && ($n['media_journal'] ?? null) === 'absent' && ($n['media_operation_directory_observed'] ?? null) === false
        && ($n['write_admission'] ?? null) === false, 'native_target_held');
    $duplicates = array_values(array_filter($native['hotel_duplicate_observations'] ?? [], static fn($d) => ($d['hotel_id'] ?? null) === $hotel));
    requirePost(count($duplicates) === 1 && $duplicates[0]['status'] === 'clear' && $duplicates[0]['matches'] === []
        && $duplicates[0]['matches_truncated'] === false && $duplicates[0]['match_count'] === 0
        && $duplicates[0]['ambiguous_count'] === 0, 'hotel_duplicate_unverified');

    $widget = static function (string $path, bool $embed) use ($mid): array {
        $html = file_get_contents(localFile($path, 990_000));
        requirePost(is_string($html) && mb_check_encoding($html, 'UTF-8'), 'public_html_encoding');
        return parseTransferPublicWidget('<?xml encoding="UTF-8"?>'.$html, 'anytour', $mid, false, $embed, true, true);
    };
    $a = $widget($case['archive_html'], false);
    $e = $widget($case['embed_html'], true);
    requirePost(realpath($case['archive_html']) !== realpath($case['embed_html'])
        && $a['html_sha256'] !== $e['html_sha256'] && $a['single_photo'] && $e['single_photo']
        && $a['photo_marker_sha256'] === $e['photo_marker_sha256'] && $a['published_unixtime'] === $e['published_unixtime']
        && $a['caption'] === $e['caption'] && $a['caption_sha256'] === ($n['caption_sha256'] ?? null)
        && count($a['buttons']) === 1 && ($e['buttons'] === [] || $e['buttons'] === $a['buttons'])
        && $a['buttons'][0]['hotel_url'] !== null && $a['buttons'][0]['url_sha256'] === $o['button_url_sha256']
        && $a['buttons'][0]['text'] === $o['button_text'], 'public_post_changed');
    $sameVersion = $version === $n['current_version_id'];
    requirePost($sameVersion ? $a['caption'] === $body : unchangedPriceRevision($body, $a['caption']),
        'approved_body_or_price_changed');
    requirePost(telegramMainBindingSha256($n['content_sha256'] ?? null), 'native_content_hash_unavailable');
    $binding = [
        'source_message_id'=>$mid, 'source_publication_id'=>$id, 'source_version_id'=>$n['current_version_id'],
        'hotel_id'=>$hotel, 'hotel_title'=>$case['hotel_title'], 'identity_kind'=>'revision',
        'source_content_hash'=>$n['content_sha256'], 'source_photo_sha256'=>$n['native_photo_sha256'],
        'source_button_sha256'=>$n['button_sha256'], 'source_public_caption_sha256'=>$a['caption_sha256'],
        'source_public_photo_sha256'=>$a['photo_marker_sha256'], 'source_public_unixtime'=>$a['published_unixtime'],
    ];
    return ['mid'=>$mid, 'hotel_id'=>$hotel, 'publication_id'=>$id, 'old_version_id'=>$version,
        'observed_version_id'=>$n['current_version_id'], 'public_unixtime'=>$a['published_unixtime'],
        'state'=>'historical_identity_matches', 'binding_row'=>$binding];
}

/** Authenticate envelopes once; mismatches in individual publications do not interrupt independent comparisons. */
function review(array $cases, array $manifest, array $original, array $native): array
{
    requirePost(array_is_list($cases) && count($cases) > 0 && count($cases) <= 25, 'invalid_review_scope');
    $mids = $hotels = [];
    foreach ($cases as $case) {
        $mid = $case['mid'] ?? null;
        $hotel = $case['hotel_id'] ?? null;
        requirePost(is_string($mid) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) === 1
            && is_int($hotel) && $hotel > 0 && is_string($case['hotel_title'] ?? null)
            && $case['hotel_title'] !== '' && is_string($case['archive_html'] ?? null) && is_string($case['embed_html'] ?? null)
            && !isset($mids[$mid]) && !isset($hotels[$hotel]) && !in_array($mid, $native['excluded_pr1790_mids'], true),
            'invalid_or_duplicate_candidate');
        $mids[$mid] = $hotels[$hotel] = true;
    }
    $rows = [];
    foreach ($cases as $case) {
        try { $rows[] = compare($case, $manifest, $original, $native); }
        catch (RuntimeException $e) { $rows[] = ['mid'=>$case['mid'], 'state'=>'held', 'reason'=>$e->getMessage()]; }
        catch (\TypeError|\ValueError $e) { $rows[] = ['mid'=>$case['mid'], 'state'=>'held', 'reason'=>'invalid_observation_field']; }
    }
    return ['rows'=>$rows, 'native_observed_at'=>$native['finished_at_utc'], 'write_admission'=>false, 'provider_requests'=>0];
}

/** Paths and approved digests are supplied separately, never inferred from the same untrusted row. */
function readReviewInputs(array $args): array
{
    if (count($args) !== 8) throw new RuntimeException('usage: CASES.json MANIFEST.json ORIGINAL.zip ORIGINAL_GITHUB_SHA256 NATIVE.zip NATIVE_GITHUB_SHA256 APP_SHA NATIVE_RUN_ID');
    [$file, $manifestPath, $originalZip, $originalDigest, $nativeZip, $nativeDigest, $appSha, $runId] = $args;
    $cases = document(file_get_contents(localFile($file, 100_000)));
    [$manifest, $original] = sourceReceipt(pinnedMember($originalZip, $originalDigest, 'result.json'),
        file_get_contents(localFile($manifestPath, 1_000_000)));
    $native = nativeReceipt(pinnedMember($nativeZip, $nativeDigest, 'registry.json'), $appSha, $runId);
    return [$cases, $manifest, $original, $native];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        echo json_encode(review(...readReviewInputs(array_slice($argv, 1))), JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."\n";
    } catch (\Throwable $e) { fwrite(STDERR, $e->getMessage()."\n"); exit(1); }
}
