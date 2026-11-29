<?php
declare(strict_types=1);

use function AnyTour\ExistingPostBatch\{editHotelExisting, postPhotoIds, readHotelMax, validHotelEditPlan};

function ensure(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$root = '/var/www/anytoour/data/www/app.anytoour.ru';
$ops = '/var/www/anytoour/data/channel-post-operations';
$mid = 'mid.ffffc1752b045fed01a0aa565299012a';
$url = 'https://max.ru/anytour/AaCqVlKZASo';
$channel = '-68765999669267';
$original = '281c0beaa2824a97bc68375413e685e3006993a6e63a0fa8da01e66d026677bd';
$button = '4cc564f912289321f30e690187a9f113f97676b05b41550892c519124655b414';
$lease = null;
$journal = null;
$hotel = null;
$state = 'held_before_write';

ob_start();
try {
    $input = json_decode(file_get_contents(__DIR__.'/request.json'), true, 8, JSON_THROW_ON_ERROR);
    $hotel = $input['hotel_id'] ?? 466;
    ensure(in_array($hotel, [466, 2559], true), 'unexpected_caption_scope');
    if ($hotel === 2559) {
        $publication = 3929;
        $originalVersion = 18856;
        $mid = 'mid.ffffc1752b045fed019f272e99a915c3';
        $url = 'https://max.ru/anytour/AZ8nLpmpFcM';
        $original = 'f71ce6006d06a2295306ffcaefaeffe3bbdaa0f4133fb30a9b7a9b70144071c1';
        $button = '564f78ece642193aa668275d7d6bb1efd79780bebd1b65cbb3ef9e964e8959da';
        $beforeTitle = 'Fujairah Rotana Resort & Spa';
        $afterTitle = 'Fujairah Rotana Resort and Spa';
    } else {
        $publication = 3928;
        $originalVersion = 18854;
        $beforeTitle = 'Stella Makadi Beach Resort & Spa';
        $afterTitle = 'Stella Makadi Beach Resort and Spa';
    }
    $journal = $ops.'/issue-1566-edit-existing-'.$publication.'.jsonl';
    $assertInstalled = static function () use ($root, $input): void {
        ensure(getcwd() === $root && trim((string)shell_exec('GIT_OPTIONAL_LOCKS=0 git rev-parse HEAD')) === $input['app'], 'installed_head_changed');
    };
    $lock = $ops.'/monitor-price-after-collection-v1.jsonl';
    ensure(is_file($lock) && !is_link($lock), 'price_lock_missing');
    $lease = fopen($lock, 'rb');
    ensure(is_resource($lease) && flock($lease, LOCK_EX | LOCK_NB), 'shared_editor_busy');
    $assertInstalled();
    foreach (['config.php', 'tools/anytour_existing_post_batch.php', 'services/PromotedHotelPriceWriter.php',
        'services/ChannelPostButtonTransport.php', 'services/ChannelPostEntryService.php',
        'integrations/ChannelPostIncomingAdapter.php', 'integrations/ChannelPostApiTransport.php'] as $file) {
        require_once $root.'/'.$file;
    }
    ensure(ProjectConfig::projectId() === 'anytour', 'wrong_project');
    ensure(!is_link($journal) && (!is_file($journal) || filesize($journal) === 0), 'previous_edit_needs_readback');
    $pdo = ConversationDb::connection();
    $registry = new ChannelPostRegistryService($pdo);
    $post = $registry->publication($publication);
    $snapshot = $post['snapshot'] ?? [];
    ensure(($post['state'] ?? null) === 'sent' && (int)($post['version_id'] ?? 0) === $originalVersion
        && ($post['channel_id'] ?? null) === $channel && ($post['external_message_id'] ?? $post['message_id'] ?? null) === $mid
        && ($snapshot['post_url'] ?? null) === $url && (int)($snapshot['metadata']['hotel_catalog_id'] ?? 0) === $hotel,
        'original_publication_changed');
    $caption = $snapshot['text'] ?? '';
    ensure(is_string($caption) && hash_equals($original, hash('sha256', $caption)), 'original_caption_changed');
    $native = readHotelMax($mid, $channel);
    ensure($native['text'] === $caption && count(postPhotoIds($native, 'max')) === 1
        && postPhotoIds($native, 'max') === postPhotoIds($snapshot, 'max'), 'native_caption_or_photo_changed');
    $cta = ChannelPostButtonTransport::buttonUrl($post);
    ensure(hash_equals($button, hash('sha256', $cta))
        && ChannelPostIncomingAdapter::containsOnlyButton($native, $cta, $post['channel']['button_text']), 'button_changed');
    [$title] = explode("\n", $caption, 2);
    $heading = str_replace($beforeTitle, $afterTitle, $title, $changes);
    ensure($changes === 1 && !str_contains($heading, '&'), 'expected_heading_changed');
    $row = ['platform'=>'max', 'hotel'=>$hotel, 'post'=>(string)$publication, 'mid'=>$mid, 'url'=>$url,
        'button_sha'=>$button, 'old_caption_sha256'=>$original, 'next'=>$heading.substr($caption, strlen($title))];
    ensure(validHotelEditPlan($row), 'invalid_editor_input');
    $assertInstalled();
    $held = fstat($lease);
    clearstatcache(true, $lock);
    $current = lstat($lock);
    ensure(is_array($held) && is_array($current) && $held['ino'] === $current['ino'] && $held['dev'] === $current['dev'], 'editor_lock_changed');
    $observed = strtotime($input['observed_utc']);
    ensure($observed !== false && time() >= $observed && time() - $observed <= 720, 'route_receipt_stale');
    $state = 'correction_unconfirmed';
    $result = editHotelExisting($pdo, $registry, $row);
    $latest = $registry->publication($publication);
    $result['version_id'] = (int)($latest['version_id'] ?? 0);
    $result['caption_sha256'] = hash('sha256', $row['next']);
} catch (Throwable $e) {
    $reason = preg_match('/\A[a-z_]{3,80}\z/D', $e->getMessage()) ? $e->getMessage() : 'editor_error';
    if ($journal !== null) clearstatcache(true, $journal);
    $result = ['ok'=>false, 'state'=>$journal !== null && is_file($journal) && filesize($journal)>0 ? 'unknown_read_before_retry' : 'held_before_write',
        'reason'=>$reason];
} finally {
    if (is_resource($lease)) {
        flock($lease, LOCK_UN);
        fclose($lease);
    }
}
ob_end_clean();
echo ($hotel === 2559 ? 'MAX_FUJAIRAH_CAPTION_CORRECTION=' : 'MAX_STELLA_CAPTION_CORRECTION=').json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
exit(empty($result['ok']) ? 1 : 0);
