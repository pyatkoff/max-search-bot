<?php
declare(strict_types=1);

namespace AnyTour\ExistingPostBatch;

use AnyTourPublisherBotConnection;
use AnyTourPublisherV36WavePlan;
use AnyTourRankedHotelTransfer46;
use ChannelPostButtonTransport;
use ChannelPostIncomingAdapter;
use ChannelPostMediaService;
use ChannelPostRegistryService;
use ConversationDb;
use PDO;
use ProjectConfig;
use RuntimeException;
use Throwable;

require_once __DIR__.'/anytour_existing_post_batch.php';
require_once __DIR__.'/../config/AnyTourPublisherV36WavePlan.php';

function v36Public(array $row, array $keyboard, bool $oldPhoto, array $entry = []): array
{
    if ($oldPhoto && isset($entry['target_video_preimage_sha256'])) {
        v36PreservedPublic($row, $entry, $keyboard);
        return [];
    }
    $mid = $row['target_message_id'];
    $embed = readTransferPublicUrl('https://t.me/anytour/'.$mid.'?embed=1&mode=tme');
    $archive = readTransferPublicUrl('https://t.me/s/anytour?before='.((int)$mid + 1));
    $left = parseTransferPublicWidget($embed, 'anytour', $mid, false, true);
    $right = parseTransferPublicWidget($archive, 'anytour', $mid);
    $left['inline_keyboard'] = transferPublicUrlKeyboard($embed, $mid, true, 'transfer_target_keyboard_changed');
    $right['inline_keyboard'] = transferPublicUrlKeyboard($archive, $mid, true, 'transfer_target_keyboard_changed');
    transferGuardTargetKeyboard($left, $right, $keyboard, false, true);
    requirePost($right['published_unixtime'] === $row['target_published_unixtime']
        && $right['caption_sha256'] === $row[$oldPhoto ? 'target_caption_sha256' : 'next_caption_sha256']
        && (($right['photo_marker_sha256'] === $row['target_photo_marker_sha256']) === $oldPhoto),
        'transfer_target_public_changed');
    return $right;
}

function v36NativePhoto(array $response, array $row, array $keyboard): string
{
    $raw = $response['data']['result'] ?? null;
    requirePost(($response['http'] ?? null) === 200 && ($response['transport_error'] ?? null) === false
        && ($response['data']['ok'] ?? null) === true && is_array($raw)
        && (string)($raw['message_id'] ?? '') === $row['target_message_id']
        && (string)($raw['chat']['id'] ?? '') === '-1001845835645'
        && ($raw['chat']['type'] ?? null) === 'channel' && ($raw['chat']['username'] ?? null) === 'anytour'
        && ($raw['date'] ?? null) === $row['target_published_unixtime']
        && ($raw['caption'] ?? null) === $row['next_caption'] && empty($raw['media_group_id'])
        && ($raw['caption_entities'] ?? []) === [] && ($raw['entities'] ?? []) === []
        && ($raw['reply_markup']['inline_keyboard'] ?? []) === $keyboard, 'telegram_v36_provider_response_unconfirmed');
    $snapshot = ChannelPostIncomingAdapter::telegramSnapshot($raw);
    $photo = $snapshot['attachments'][0] ?? [];
    requirePost(count($snapshot['attachments'] ?? []) === 1 && ($photo['type'] ?? null) === 'image'
        && is_string($photo['file_unique_id'] ?? null) && $photo['file_unique_id'] !== '',
        'telegram_v36_provider_response_unconfirmed');
    return $photo['file_unique_id'];
}

function v36Events($stream, array $row, string $digest, bool $preserveMedia = false): array
{
    rewind($stream);
    $contents = stream_get_contents($stream, 6000001);
    requirePost(is_string($contents) && strlen($contents) <= 6000000, 'telegram_v36_journal_invalid');
    if ($contents === '') return [];
    requirePost(str_ends_with($contents, "\n"), 'telegram_v36_journal_invalid');
    $sequence = $preserveMedia
        ? ['split_intent','identity_reserved','preserving_write_started','preserving_response_saved','accepted']
        : ['split_intent','identity_reserved','photo_write_started','photo_response_saved','photo_public_verified',
            'button_write_started','button_response_saved','accepted'];
    $events = [];
    foreach (explode("\n", rtrim($contents, "\n")) as $offset=>$line) {
        $event = json_decode($line, true, 64, JSON_THROW_ON_ERROR);
        requirePost(is_array($event) && ($event['state'] ?? null) === ($sequence[$offset] ?? null),
            'telegram_v36_journal_invalid');
        $events[$event['state']] = $event;
    }
    requirePost(($events['split_intent']['plan_sha256'] ?? null) === $digest
        && ($events['split_intent']['row'] ?? null) === $row, 'transfer_previous_operation_do_not_replay');
    requirePost(fseek($stream, 0, SEEK_END) === 0, 'telegram_v36_journal_invalid');
    return $events;
}

function v36PhotoPayload(ChannelPostMediaService $media, array $row, array $keyboard): array
{
    $image = $media->openTelegramHotelSourcePhoto($row['source_publication_id'], $row['source_version_id'], $row['hotel_id']);
    requirePost(is_array($image), 'publisher_wave_source_image_unavailable');
    try {
        $bytes = stream_get_contents($image['stream'], ChannelPostMediaService::MAX_IMAGE_BYTES + 1);
    } finally {
        fclose($image['stream']);
    }
    requirePost(is_string($bytes) && strlen($bytes) <= ChannelPostMediaService::MAX_IMAGE_BYTES
        && (@getimagesizefromstring($bytes)[2] ?? null) === IMAGETYPE_JPEG, 'publisher_wave_source_image_unavailable');
    return ['chat_id'=>'-1001845835645','message_id'=>$row['target_message_id'],
        'media'=>['type'=>'photo','media'=>'attach://hotel_photo','caption'=>$row['next_caption'],'caption_entities'=>[]],
        'reply_markup'=>['inline_keyboard'=>$keyboard],
        'photo'=>['base64'=>base64_encode($bytes),'sha256'=>hash('sha256',$bytes)]];
}

function v36RegistryRow(array $entry): array
{
    $fields = array_fill_keys(AnyTourRankedHotelTransfer46::REGISTRY_FIELDS, null);
    return array_replace($fields, array_intersect_key([
        'target_config_version'=>2, 'button_text'=>AnyTourPublisherV36WavePlan::BUTTON,
        'bot_url'=>'https://t.me/anyru_bot', 'price_record_id'=>null,
    ] + $entry, $fields));
}

/** Validate the same media before and after the edit, independently of the provider response. */
function v36PreservedPublic(array $row, array $entry, array $keyboard, ?string $priorMedia = null): string
{
    $mid = $row['target_message_id'];
    $video = isset($entry['target_video_preimage_sha256']);
    $embed = readTransferPublicUrl('https://t.me/anytour/'.$mid.'?embed=1&mode=tme');
    $archive = readTransferPublicUrl('https://t.me/s/anytour?before='.((int)$mid + 1));
    $left = parseTransferPublicWidget($embed, 'anytour', $mid, false, true, $video);
    $right = parseTransferPublicWidget($archive, 'anytour', $mid, false, false, $video);
    $left['inline_keyboard'] = transferPublicUrlKeyboard($embed, $mid, true, 'transfer_target_keyboard_changed');
    $right['inline_keyboard'] = transferPublicUrlKeyboard($archive, $mid, true, 'transfer_target_keyboard_changed');
    transferGuardTargetKeyboard($left, $right, $keyboard, $video, $priorMedia !== null);
    requirePost($right['published_unixtime'] === $row['target_published_unixtime']
        && $right['caption_sha256'] === $row[$priorMedia === null ? 'target_caption_sha256' : 'next_caption_sha256'],
        'transfer_target_public_changed');
    if (AnyTourPublisherV36WavePlan::method($entry) === AnyTourPublisherV36WavePlan::BUTTON_ONLY) {
        requirePost($right['caption_markup_sha256'] === $entry['target_caption_markup_sha256'],
            'transfer_target_public_changed');
    }
    $media = $video ? $right['video_media_sha256'] : $right['photo_marker_sha256'];
    $expected = $priorMedia ?? ($video ? $entry['target_video_preimage_sha256'] : $row['target_photo_marker_sha256']);
    $actual = $priorMedia === null && $video ? $right['video_preimage_sha256'] : $media;
    requirePost(hash_equals($expected, $actual) && (!$video || $right['video_duration'] === $entry['target_video_duration']),
        'transfer_target_public_changed');
    return $media;
}

function v36ApplyRow(PDO $pdo, ChannelPostRegistryService $registry, ChannelPostMediaService $media,
    AnyTourPublisherBotConnection $publisher, int $actor, int $version, array $channel,
    array $entry, string $digest, string $app, string $run, int $latest): array
{
    $mid = $entry['target_message_id'];
    $row = v36RegistryRow($entry);
    $method = AnyTourPublisherV36WavePlan::method($entry);
    $preserveMedia = $method !== AnyTourPublisherV36WavePlan::PHOTO;
    $base = ['position'=>$entry['position'], 'message_id'=>$mid, 'hotel_id'=>$entry['hotel_id']];
    $path = AnyTourPublisherV36WavePlan::transferJournalPath($mid);
    $directory = dirname($path);
    $operation = basename($directory);
    $record = null;
    $lock = $pdo->prepare('SELECT GET_LOCK(?,0)');
    $lock->execute([$operation]);
    $owned = transferTargetLockAcquired($lock->fetchColumn());
    $lock->closeCursor();
    $state = 'held_before_provider';
    $writes = 0;
    try {
        requirePost($owned, 'transfer_target_editor_busy');
        transferRuntime(dirname(__DIR__), $app);
        transferRequireOlderTarget($mid, $latest);
        $keyboard = $entry['prior_keyboard'];
        if (!file_exists($directory) && !is_link($directory)) {
            transferNoTarget($pdo, $row);
            transferSource($pdo, $registry, $row);
            if ($preserveMedia) {
                v36PreservedPublic($row, $entry, $keyboard);
            } else {
                v36Public($row, $keyboard, true, $entry);
                // Validate that the source media is readable before reserving a destination.
                $photo = v36PhotoPayload($media, $row, $keyboard);
            }
            requirePost(mkdir($directory, 0700), 'transfer_operation_creation_failed');
            $record = fopen($path, 'x+b');
            requirePost(is_resource($record) && flock($record, LOCK_EX | LOCK_NB), 'transfer_journal_unavailable');
            transferJournal($record, ['state'=>'split_intent','plan_sha256'=>$digest,'row'=>$row,
                'prior_keyboard'=>$keyboard,'native_run_id'=>$run]);
            $reservation = $registry->reserveTelegramHotelTransfer($row, $digest,
                static fn(array $candidate, string $hash): bool => $candidate === $row && $hash === $digest);
            transferJournal($record, ['state'=>'identity_reserved','reservation'=>$reservation]);
            $events = v36Events($record, $row, $digest, $preserveMedia);
        } else {
            requirePost(realpath($directory) === $directory && realpath($path) === $path && is_file($path),
                'transfer_previous_operation_do_not_replay');
            $record = fopen($path, 'r+b');
            requirePost(is_resource($record) && flock($record, LOCK_EX | LOCK_NB), 'transfer_journal_unavailable');
            $events = v36Events($record, $row, $digest, $preserveMedia);
        }
        if (isset($events['accepted'])) {
            return $base + ['state'=>'already_accepted','provider_writes'=>0,'receipt'=>$events['accepted']['receipt']];
        }
        requirePost(is_array($events['identity_reserved']['reservation'] ?? null),
            'transfer_previous_operation_do_not_replay');
        $reservation = $events['identity_reserved']['reservation'];
        transferNoDuplicateHotel($pdo, $row, $reservation['publication_id']);
        $verify = static function (array $binding, callable $request) use ($channel): void {
            $proof = (new ChannelPostButtonTransport($request))->verifyPublisher($channel, $binding);
            requirePost(($proof['state'] ?? null) === 'ready' && ($proof['receipt']['write_attempts'] ?? null) === 0,
                'publisher_button_rights_unconfirmed');
        };
        if ($preserveMedia) {
            $newKeyboard = [[['text'=>AnyTourPublisherV36WavePlan::BUTTON,'url'=>$reservation['button_url']]]];
            if (!isset($events['preserving_write_started'])) {
                transferSource($pdo, $registry, $row);
                $registry->assertTelegramHotelTransferReservation($reservation, $row, $digest);
                $body = ['chat_id'=>'-1001845835645', 'message_id'=>$mid, 'reply_markup'=>['inline_keyboard'=>$newKeyboard]];
                $videoCaption = $method === AnyTourPublisherV36WavePlan::VIDEO;
                if ($videoCaption) {
                    $body += ['caption'=>$row['next_caption'], 'caption_entities'=>[]];
                }
                $operation = $videoCaption ? 'editMessageCaption' : 'editMessageReplyMarkup';
                $lease = $videoCaption ? 'withPublisherV36Caption' : 'withPublisherHotelButton';
                $response = $publisher->$lease($actor, $version, $digest, $body,
                    static function (array $binding, callable $request) use (
                        $verify, $row, $entry, $keyboard, $record, $body, $operation, &$writes
                    ): array {
                        $verify($binding, $request);
                        $marker = v36PreservedPublic($row, $entry, $keyboard);
                        transferJournal($record, ['state'=>'preserving_write_started','media_marker_sha256'=>$marker,
                            'started_at'=>time(),'video_duration'=>$entry['target_video_duration'] ?? null]);
                        ++$writes;
                        return $request('telegram', 'POST', $operation, [], $body);
                    });
                transferJournal($record, ['state'=>'preserving_response_saved','response'=>$response]);
                $events = v36Events($record, $row, $digest, true);
            }
            $state = 'preserving_edit_waiting_readback';
            $response = $events['preserving_response_saved']['response'] ?? null;
            requirePost(is_array($response), 'telegram_v36_preserving_outcome_unknown');
            v36PreservedPublic($row, $entry, $newKeyboard, $events['preserving_write_started']['media_marker_sha256']);
            $saved = $registry->completeV36PreservingTelegramTransfer($reservation, $row, $digest, $response);
            return v36Accept($registry, $record, $row, $base, $saved, $writes, 0,
                $method === AnyTourPublisherV36WavePlan::VIDEO ? 1 : 0);
        }
        if (!isset($events['photo_write_started'])) {
            $registry->assertTelegramHotelTransferReservation($reservation, $row, $digest);
            $photo ??= v36PhotoPayload($media, $row, $keyboard);
            $response = $publisher->withPublisherV36Photo($actor, $version, $digest, $photo,
                static function (array $binding, callable $request) use ($verify, $row, $entry, $keyboard, $record, $photo, &$writes): array {
                    $verify($binding, $request);
                    v36Public($row, $keyboard, true, $entry);
                    transferJournal($record, ['state'=>'photo_write_started','started_at'=>time(),'photo_sha256'=>$photo['photo']['sha256']]);
                    ++$writes;
                    return $request('telegram', 'POST', 'editMessageMedia', [], $photo);
                });
            transferJournal($record, ['state'=>'photo_response_saved','response'=>$response]);
            $events = v36Events($record, $row, $digest, $preserveMedia);
        }
        $state = 'photo_waiting_readback';
        requirePost(isset($events['photo_response_saved']['response']), 'telegram_v36_photo_outcome_unknown');
        $photoId = v36NativePhoto($events['photo_response_saved']['response'], $row, $keyboard);
        if (!isset($events['photo_public_verified'])) {
            $photoReadback = v36Public($row, $keyboard, false);
            transferJournal($record, ['state'=>'photo_public_verified','photo_marker_sha256'=>$photoReadback['photo_marker_sha256']]);
            $events = v36Events($record, $row, $digest, $preserveMedia);
        }
        $newKeyboard = [[['text'=>AnyTourPublisherV36WavePlan::BUTTON,'url'=>$reservation['button_url']]]];
        if (!isset($events['button_write_started'])) {
            transferSource($pdo, $registry, $row);
            $body = ['chat_id'=>'-1001845835645', 'message_id'=>$mid, 'reply_markup'=>['inline_keyboard'=>$newKeyboard]];
            $response = $publisher->withPublisherHotelButton($actor, $version, $digest, $body,
                static function (array $binding, callable $request) use ($verify, $row, $keyboard, $events, $record, $body, &$writes): array {
                    $verify($binding, $request);
                    $public = v36Public($row, $keyboard, false);
                    requirePost($public['photo_marker_sha256'] === $events['photo_public_verified']['photo_marker_sha256'],
                        'transfer_target_public_changed');
                    transferJournal($record, ['state'=>'button_write_started']);
                    ++$writes;
                    return $request('telegram', 'POST', 'editMessageReplyMarkup', [], $body);
                });
            transferJournal($record, ['state'=>'button_response_saved','response'=>$response]);
            $events = v36Events($record, $row, $digest, $preserveMedia);
        }

        $state = 'button_waiting_readback';
        requirePost(isset($events['button_response_saved']['response']), 'telegram_v36_button_outcome_unknown');
        $response = $events['button_response_saved']['response'];
        requirePost(hash_equals($photoId, v36NativePhoto($response, $row, $newKeyboard)), 'transfer_target_public_changed');
        $public = v36Public($row, $newKeyboard, false);
        requirePost($public['photo_marker_sha256'] === $events['photo_public_verified']['photo_marker_sha256'],
            'transfer_target_public_changed');
        $saved = $registry->completeLegacyPublisherHotelTransfer($reservation, $row, $digest, $response);
        return v36Accept($registry, $record, $row, $base, $saved, $writes, 1, 0);
    } catch (Throwable $error) {
        return $base + ['state'=>$state,'reason'=>transferReason($error),'provider_writes'=>$writes];
    } finally {
        if (is_resource($record)) fclose($record);
        if ($owned) {
            $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $release->execute([$operation]);
            $release->closeCursor();
        }
    }
}

function v36Accept(ChannelPostRegistryService $registry, $record, array $row, array $base, array $saved,
    int $writes, int $photoWrites, int $captionWrites): array
{
    $resolved = $registry->resolveToken('anytour', 'telegram', 'anyru_bot', $saved['start_payload']);
    requirePost(is_array($resolved) && $resolved['publication_id'] === $saved['publication_id']
        && $resolved['version_id'] === $saved['version_id']
        && (int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $row['hotel_id'],
        'transfer_target_context_unconfirmed');
    $receipt = ['publication_id'=>$saved['publication_id'], 'version_id'=>$saved['version_id'],
        'photo_writes'=>$photoWrites, 'button_writes'=>1, 'public_readback_verified'=>true];
    if ($captionWrites > 0) $receipt['caption_writes'] = $captionWrites;
    transferJournal($record, ['state'=>'accepted','receipt'=>$receipt]);
    return $base + ['state'=>'accepted','provider_writes'=>$writes,'receipt'=>$receipt];
}

const V36_MAX_WAVE_PAIRS = 25;

function v36Main(array $argv): void
{
    requirePost(count($argv) === 6 && in_array($argv[1], ['--check', '--apply', '--check-wave', '--apply-wave'], true)
        && preg_match('/\A[1-9][0-9]{0,19}\z/D', $argv[4])
        && preg_match('/\A[0-9]{1,2}\z/D', $argv[5]), 'telegram_v36_explicit_command_required');
    [, $command, $digest, $app, $run, $batch] = $argv;
    $batch = (int)$batch;
    $raw = file_get_contents('php://stdin', false, null, 0, AnyTourPublisherV36WavePlan::MAX_BYTES + 1);
    requirePost(is_string($raw), 'telegram_v36_invalid_packet');
    $plan = AnyTourPublisherV36WavePlan::open($raw, $digest);
    requirePost($plan['application_sha'] === $app, 'telegram_v36_application_changed');
    if ($command === '--check-wave' || $command === '--apply-wave') {
        $readyCount = count(array_keys(array_column($plan['rows'], 'state'), 'ready', true));
        requirePost($batch === 0 && $readyCount >= 1 && $readyCount <= V36_MAX_WAVE_PAIRS,
            'telegram_v36_wave_size_out_of_scope');
        if ($command === '--check-wave') {
            echo json_encode(['ok'=>true, 'position_count'=>count($plan['rows']), 'ready_count'=>$readyCount,
                'provider_writes'=>0], JSON_THROW_ON_ERROR), PHP_EOL;
            return;
        }
        $rows = $plan['rows'];
    } else {
        $chunks = array_chunk($plan['rows'], 5);
        if ($command === '--check') {
            echo json_encode(['ok'=>true,'position_count'=>count($plan['rows']), 'chunks'=>count($chunks), 'provider_writes'=>0],
                JSON_THROW_ON_ERROR), PHP_EOL;
            return;
        }
        requirePost(isset($chunks[$batch]), 'telegram_v36_chunk_out_of_scope');
        $rows = $chunks[$batch];
    }
    $root = dirname(__DIR__);
    transferRuntime($root, $app);
    ob_start();
    try {
        require_once $root.'/config.php';
        require_once $root.'/services/AnyTourPublisherBotConnection.php';
        require_once $root.'/services/ChannelPostRegistryService.php';
        require_once $root.'/services/ChannelPostButtonTransport.php';
        require_once $root.'/services/ChannelPostMediaService.php';
    } finally { ob_end_clean(); }
    requirePost(ProjectConfig::projectId() === 'anytour' && realpath(POST_OPS) === POST_OPS, 'transfer_project_changed');
    $leasePath = POST_OPS.'/monitor-price-after-collection-v1.jsonl';
    $lease = realpath($leasePath) === $leasePath && is_file($leasePath) ? fopen($leasePath, 'rb') : false;
    requirePost(is_resource($lease), 'transfer_price_lease_unknown');
    try {
        requirePost(acquireRankedPriceLease($lease, $leasePath, 240000), 'transfer_content_editor_busy');
        $pdo = ConversationDb::connection();
        requirePost($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(), 'transfer_native_database_required');
        $registry = new ChannelPostRegistryService($pdo);
        $channel = $registry->channel('anytour', 'telegram', 'anyru_bot', '-1001845835645');
        requirePost((int)($channel['id'] ?? 0) === 6 && (int)($channel['config_version'] ?? 0) === 2, 'transfer_channel_config_changed');
        $media = new ChannelPostMediaService($registry);
        $publisher = new AnyTourPublisherBotConnection();
        $actor = publisherKeyboardActor($pdo, static fn(int $id): bool => $publisher->mayConfigure($id));
        $status = $publisher->status($actor);
        requirePost($status['configured'] === true && $status['username'] === AnyTourPublisherBotConnection::USERNAME,
            'publisher_wave_not_configured');
        $latest = transferLatestVisibleMid(readTransferPublicUrl('https://t.me/s/anytour'));
        foreach ($rows as $entry) {
            $result = $entry['state'] === 'held'
                ? ['position'=>$entry['position'],'message_id'=>$entry['target_message_id'],
                    'state'=>'held_before_provider','reason'=>$entry['reason'],'provider_writes'=>0]
                : v36ApplyRow($pdo, $registry, $media, $publisher, $actor, (int)$status['version'], $channel,
                    AnyTourPublisherV36WavePlan::row($digest, $entry['target_message_id']), $digest, $app, $run, $latest);
            echo json_encode($result, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
        }
    } finally { fclose($lease); }
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try { v36Main($argv); }
    catch (Throwable $error) {
        fwrite(STDERR, transferReason($error).PHP_EOL);
        exit(2);
    }
}
