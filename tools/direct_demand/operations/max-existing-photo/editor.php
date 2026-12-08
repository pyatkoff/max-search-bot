<?php
declare(strict_types=1);

const MAIN_MAX = '-68765999669267';
const SECOND_MAX = '-72182945320979';
const SECOND_MAX_REGISTRY = 3;
const SECOND_MAX_VIDEO_TARGETS = [
    1173 => 'mid.ffffbe59992f6fed019f12784f3c1b13',
    127349 => 'mid.ffffbe59992f6fed019f0d62d9545fd5',
];
const HOTEL_MAX = '-80492244209683';
const MAIN_REGISTRY = 4;
const HOTEL_REGISTRY = 9;
const MAX_BOT = 'id9704048781_1_bot';
const MAX_PROJECT = 'anytour';
const MAX_MAIN_SOURCE = 'max_anytour_msk1';
const MAX_REVIEWED_MEDIA_CTA = 'Рассчитать на мои даты';
const MAX_FIRST_GROUP = [174,12107,132,469,12111,70048,82606,1344,260,415,2493,3452,4181,37668,43676,64895,73974,74503,99713];

function maxEditNeed(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function maxEditJson(array $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function maxEditInstalled(string $sha): void
{
    maxEditNeed(getcwd() === '/var/www/anytoour/data/www/app.anytoour.ru'
        && trim((string)shell_exec('git rev-parse HEAD 2>/dev/null')) === $sha
        && trim((string)shell_exec('git status --porcelain --untracked-files=no 2>/dev/null')) === '', 'installed_checkout_changed');
}

function maxEditUrl(string $mid, string $channel): string
{
    $handle = match ($channel) {
        MAIN_MAX => 'anytour',
        SECOND_MAX => 'channel_anytoour',
        HOTEL_MAX => 'channel_anytour',
        default => '',
    };
    maxEditNeed($handle !== '' && preg_match('/\Amid\.[0-9a-f]{32}\z/D', $mid) === 1, 'invalid_native_message_id');
    $bytes = hex2bin(substr($mid, -16));
    return 'https://max.ru/' . $handle . '/' . rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function maxEditTargetChannel(array $plan): string
{
    return str_starts_with((string)($plan['target_url'] ?? ''), 'https://max.ru/channel_anytoour/')
        ? SECOND_MAX : MAIN_MAX;
}

function maxEditPreservesMedia(string $kind): bool
{
    return in_array($kind, ['same_hotel_media_button', 'same_hotel_media_caption'], true);
}

function maxEditPlan(string $path, string $expected, ?array $approval = null): array
{
    maxEditNeed(!is_link($path) && is_file($path) && filesize($path) <= 16384, 'invalid_reviewed_plan_file');
    $raw = file_get_contents($path);
    maxEditNeed(is_string($raw) && hash_equals($expected, hash('sha256', $raw)), 'reviewed_plan_hash_changed');
    if ($approval !== null) {
        maxEditNeed(hash_equals($approval['sha256'], $expected) && hash_equals(maxEditJson($approval['plan']), $raw), 'row_outside_reviewed_batch');
    }
    $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $required = ['kind', 'hotel', 'hotel_name', 'target_mid', 'target_ms', 'target_url', 'target_fingerprint',
        'source_publication', 'source_version', 'source_content_hash', 'source_mid', 'source_url', 'caption'];
    maxEditNeed(is_array($plan) && array_diff($required, array_keys($plan)) === []
        && array_diff(array_keys($plan), [...$required, 'source_aliases', 'target_photo_count',
            'target_photo_order_sha256', 'target_caption_sha256', 'target_markup_sha256',
            'target_media', 'target_media_order_sha256', 'later_post_mid', 'later_post_timestamp',
            'source_caption_sha256', 'target_publication_id', 'target_version_id',
            'target_content_hash', 'target_button_sha256']) === [], 'reviewed_plan_scope_changed');
    $ordered = $plan['kind'] === 'ordered_source_copy';
    $orderedFields = ['later_post_mid', 'later_post_timestamp', 'source_caption_sha256'];
    if ($ordered) {
        maxEditNeed($approval !== null && $plan['caption'] === '' && !array_diff($orderedFields, array_keys($plan))
            && is_int($plan['later_post_timestamp']) && $plan['later_post_timestamp'] > $plan['target_ms']
            && is_string($plan['later_post_mid']) && $plan['later_post_mid'] !== $plan['target_mid']
            && preg_match('/\Amid\.[a-f0-9]{32}\z/D', $plan['later_post_mid']) === 1
            && preg_match('/\A[a-f0-9]{64}\z/D', $plan['source_caption_sha256']) === 1
            && $plan['source_caption_sha256'] === $approval['source_caption_sha256']
            && !array_intersect(['target_photo_count', 'target_photo_order_sha256', 'target_caption_sha256',
                'target_markup_sha256', 'target_media_order_sha256'], array_keys($plan))
            && is_array($plan['target_media'] ?? null) && array_is_list($plan['target_media'])
            && !array_diff($plan['target_media'], ['image','video']), 'invalid_ordered_copy');
    } else {
        maxEditNeed(!array_intersect($orderedFields, array_keys($plan)), 'reviewed_plan_scope_changed');
    }
    $preserveAlbum = $plan['kind'] === 'same_hotel_album_button';
    $preserveMedia = maxEditPreservesMedia($plan['kind']);
    $registeredUnbound = $plan['kind'] === 'registered_unbound_photo_promotion';
    maxEditNeed(($plan['kind'] === 'expired_reviewed_photo_promotion' || $registeredUnbound || (($preserveAlbum || $preserveMedia || $ordered) && $approval !== null))
        && ($approval !== null || in_array($plan['hotel'], MAX_FIRST_GROUP, true))
        && ($ordered || !in_array($plan['hotel'], [174, 415], true))
        && is_int($plan['target_ms']) && $plan['target_ms'] > 0
        && is_int($plan['source_publication']) && $plan['source_publication'] > 0
        && is_int($plan['source_version']) && $plan['source_version'] > 0
        && is_string($plan['source_content_hash']) && preg_match('/\A[a-f0-9]{64}\z/D', $plan['source_content_hash']) === 1
        && is_string($plan['hotel_name']) && trim($plan['hotel_name']) === $plan['hotel_name']
        && mb_strlen($plan['hotel_name']) >= ($ordered ? 1 : 5), 'reviewed_hotel_or_old_target_invalid');
    $registeredFields = ['target_publication_id', 'target_version_id', 'target_content_hash', 'target_button_sha256'];
    if ($registeredUnbound) {
        maxEditNeed($approval !== null && !array_diff($registeredFields, array_keys($plan))
            && is_int($plan['target_publication_id']) && $plan['target_publication_id'] > 0
            && is_int($plan['target_version_id']) && $plan['target_version_id'] > 0,
            'registered_target_scope_invalid');
        foreach (['target_content_hash', 'target_button_sha256'] as $field) {
            maxEditNeed(is_string($plan[$field]) && preg_match('/\A[a-f0-9]{64}\z/D', $plan[$field]) === 1,
                'registered_target_scope_invalid');
        }
    } else {
        maxEditNeed(array_intersect($registeredFields, array_keys($plan)) === [], 'registered_target_scope_invalid');
    }

    $targetChannel = maxEditTargetChannel($plan);
    if ($targetChannel === SECOND_MAX) {
        maxEditNeed($approval !== null && $plan['kind'] === 'same_hotel_media_button'
            && ($plan['target_media'] ?? null) === ['video']
            && (SECOND_MAX_VIDEO_TARGETS[$plan['hotel']] ?? null) === $plan['target_mid'],
            'second_max_target_outside_exact_reviewed_video_scope');
    }
    maxEditNeed(is_string($plan['target_mid']) && is_string($plan['source_mid'])
        && $plan['target_mid'] !== $plan['source_mid']
        && $plan['target_url'] === maxEditUrl($plan['target_mid'], $targetChannel)
        && $plan['source_url'] === maxEditUrl($plan['source_mid'], HOTEL_MAX)
        && is_string($plan['target_fingerprint']) && preg_match('/\A[a-f0-9]{64}\z/D', $plan['target_fingerprint']) === 1,
        'exact_old_main_and_hotel_source_required');
    if (isset($plan['target_photo_count'])) {
        maxEditNeed($approval !== null && is_int($plan['target_photo_count'])
            && $plan['target_photo_count'] >= 2 && $plan['target_photo_count'] <= 11,
            'unapproved_target_album');
    }
    $caption = $plan['caption'];
    if ($preserveMedia) {
        $approvedImageReview = maxEditPreservesApprovedReview($plan) && ($plan['target_media'] ?? null) === ['image'];
        if (!$approvedImageReview) {
            maxEditRequireVideoMediaTypes($plan['target_media'] ?? null);
        }
        maxEditNeed(($plan['kind'] === 'same_hotel_media_caption'
                ? in_array('image', $plan['target_media'], true) && $caption !== '' : $caption === '')
            && !array_key_exists('target_photo_count', $plan) && !array_key_exists('target_photo_order_sha256', $plan),
            'unapproved_target_media');
    } elseif (!$ordered) {
        maxEditNeed(!array_key_exists('target_media', $plan) && !array_key_exists('target_media_order_sha256', $plan),
            'unapproved_target_media');
    }
    if ($preserveAlbum || $preserveMedia) {
        if ($preserveAlbum) {
            maxEditNeed(isset($plan['target_photo_count']) && $caption === '', 'unapproved_target_album');
        }
        $orderField = $preserveMedia ? 'target_media_order_sha256' : 'target_photo_order_sha256';
        foreach ([$orderField, 'target_caption_sha256', 'target_markup_sha256'] as $field) {
            maxEditNeed(is_string($plan[$field] ?? null)
                && preg_match('/\A[a-f0-9]{64}\z/D', $plan[$field]) === 1, 'invalid_original_album_fingerprint');
        }
    }
    if (!$ordered && ($caption !== '' || !($preserveAlbum || $preserveMedia))) {
        maxEditNeed(is_string($caption) && trim($caption) === $caption && mb_strlen($caption) >= 60
            && mb_strlen($caption) <= 1300 && !preg_match('/(?:https?:\/\/|₽|\$|€|\b(?:RUB|USD|EUR)\b|\bруб(?:\.|лей|ля)?\b)/iu', $caption)
            && str_contains(mb_strtolower(explode("\n", $caption, 2)[0]), mb_strtolower($plan['hotel_name'])),
            'reviewed_caption_invalid');
    }
    $aliases = $plan['source_aliases'] ?? [$plan['hotel_name']];
    maxEditNeed(is_array($aliases) && array_is_list($aliases) && count($aliases) >= 1
        && count($aliases) <= 6, 'reviewed_hotel_aliases_invalid');
    foreach ($aliases as $alias) {
        maxEditNeed(is_string($alias) && trim($alias) === $alias && mb_strlen($alias) >= ($ordered ? 1 : 6)
            && mb_strlen($alias) <= 130, 'reviewed_hotel_aliases_invalid');
    }
    $plan['source_aliases'] = $aliases;
    return $plan;
}

function maxEditRead(string $mid, string $channel): array
{
    $read = ChannelPostApiTransport::buttonRequest('max', 'GET', '/messages/' . $mid, [], null);
    $message = $read['data'] ?? null;
    maxEditNeed(empty($read['transport_error']) && ($read['http'] ?? 0) === 200 && is_array($message)
        && ($message['body']['mid'] ?? '') === $mid && ($message['recipient']['chat_type'] ?? '') === 'channel'
        && (string)($message['recipient']['chat_id'] ?? '') === $channel, 'native_message_identity_unconfirmed');
    $snapshot = ChannelPostIncomingAdapter::maxSnapshot($message);
    $url = maxEditUrl($mid, $channel);
    maxEditNeed(is_array($snapshot) && ($snapshot['metadata']['capability'] ?? '') === 'supported'
        && ($channel === SECOND_MAX ? ($snapshot['post_url'] ?? '') === $url
            : (($snapshot['post_url'] ?? '') === '' || basename((string)$snapshot['post_url']) === basename($url))),
        'native_photo_or_url_unsupported');
    $snapshot['post_url'] = $url;
    return ['message' => $message, 'snapshot' => $snapshot];
}

function maxEditPhotos(array $snapshot): array
{
    $media = $snapshot['attachments'] ?? [];
    maxEditNeed(is_array($media) && array_is_list($media) && count($media) >= 1 && count($media) <= 11,
        'ordinary_photo_only_message_required');
    $ids = [];
    foreach ($media as $photo) {
        maxEditNeed(($photo['provider'] ?? '') === 'max' && ($photo['type'] ?? '') === 'image'
            && preg_match('/\A[0-9]+\z/D', (string)($photo['photo_id'] ?? '')) === 1,
            'ordinary_photo_only_message_required');
        $ids[] = (string)$photo['photo_id'];
    }
    return $ids;
}

function maxEditRequireVideoMediaTypes(mixed $types): void
{
    maxEditNeed(is_array($types) && array_is_list($types) && count($types) <= 11
        && in_array('video', $types, true) && array_diff($types, ['image', 'video']) === [],
        'unapproved_target_media');
}

/** Provider media IDs, never the rotating access tokens. */
function maxEditOrderedVideoMedia(array $snapshot, bool $allowApprovedImage = false): array
{
    $attachments = $snapshot['attachments'] ?? [];
    maxEditNeed(is_array($attachments) && array_is_list($attachments), 'native_media_id_unconfirmed');
    $types = array_column($attachments, 'type');
    if (!($allowApprovedImage && $types === ['image'])) {
        maxEditRequireVideoMediaTypes($types);
    }
    maxEditNeed(count($types) === count($attachments), 'native_media_id_unconfirmed');
    $videos = ChannelPostIncomingAdapter::maxVideoIds($snapshot);
    $media = [];
    foreach ($attachments as $index => $attachment) {
        $type = $attachment['type'];
        $id = $type === 'video' ? ($videos[$index] ?? '') : (string)($attachment['photo_id'] ?? '');
        maxEditNeed(($attachment['provider'] ?? '') === 'max' && preg_match('/\A[0-9]+\z/D', $id) === 1,
            'native_media_id_unconfirmed');
        $media[] = [$type, $id];
    }
    return $media;
}

function maxEditMediaMarkupMatches(array $markup, string $expected): bool
{
    // Older native receipts hashed the default JSON escaping. Both encodings
    // describe the same structure and preserve key, span and array order.
    return hash_equals($expected, hash('sha256', maxEditJson($markup)))
        || hash_equals($expected, hash('sha256', json_encode($markup, JSON_THROW_ON_ERROR)));
}

/**
 * The channel owner approved this exact already-published review for a button
 * only. Changing the post, its hotel, or the preimage keeps the ordinary hold.
 */
function maxEditPreservesApprovedReview(array $plan): bool
{
    if (($plan['kind'] ?? $plan['mode'] ?? '') !== 'same_hotel_media_button') {
        return false;
    }
    $approved = [
        [
            'hotel'=>129406,
            'target_mid'=>'mid.ffffc1752b045fed01a0e7baac280aa0',
            'target_media'=>['video'],
            'target_fingerprint'=>'4eff4b2ed0b4cf72c4bf2afb90639291904bd408fb376ada891fcd6e2a33952a',
        ],
        [
            'hotel'=>1712,
            'target_mid'=>'mid.ffffc1752b045fed019fa7b14aea5ee5',
            'target_media'=>['image'],
            'target_fingerprint'=>'bf2c5db1520ff37300099576ee9882f21a9685194e1c7b308cbdad3a5843d3d2',
        ],
        [
            'hotel'=>1154,
            'target_mid'=>'mid.ffffc1752b045fed019cbd888a39056f',
            'target_media'=>['video'],
            'target_fingerprint'=>'8eb2daf3c8ed585da16bca579b1096ff54f861142c1541a1c2ddbe32595fca5c',
        ],
    ];
    $hotel = $plan['hotel'] ?? $plan['hotel_id'] ?? null;
    foreach ($approved as $row) {
        if ($hotel === $row['hotel']
            && ($plan['target_mid'] ?? '') === $row['target_mid']
            && ($plan['target_media'] ?? null) === $row['target_media']
            && ($plan['target_fingerprint'] ?? '') === $row['target_fingerprint']) {
            return true;
        }
    }
    return false;
}

function maxEditRequireMediaPreimage(array $read, array $plan): array
{
    $snapshot = $read['snapshot'];
    $media = maxEditOrderedVideoMedia($snapshot, maxEditPreservesApprovedReview($plan));
    $text = (string)($snapshot['text'] ?? '');
    $hotelName = $plan['name'] ?? $plan['source_aliases'][0] ?? $plan['hotel_name'];
    maxEditNeed(empty($snapshot['keyboard']) && empty($read['message']['link'])
        && ($snapshot['post_url'] ?? '') === $plan['target_url']
        && (int)($read['message']['timestamp'] ?? 0) === $plan['target_ms']
        && mb_stripos(mb_substr($text, 0, maxEditTargetChannel($plan) === SECOND_MAX ? 1200 : 300), $hotelName) !== false
        && preg_match('/(?:тур[ыа]?|предложени|отдых|брониров|вылет)/iu', $text) === 1
        && !preg_match('/(?:менеджер.{0,35}(?:видео|ролик|снял|рассказыв|показыва|инспекц)|отч[её]т менеджера|видеокружок|доминикан|punta cana)/iu', $text)
        && (!preg_match('/(?:делимся.{0,30}отзыв|отзыв.{0,22}(?:от наших|турист|гост|семь)|турагент.{0,15}для своего отдыха)/iu', $text)
            || (maxEditPreservesApprovedReview($plan) && !preg_match('/наш(?:а|и)? менеджер/iu', $text)))
        && array_column($media, 0) === $plan['target_media']
        && hash_equals($plan['target_media_order_sha256'], hash('sha256', maxEditJson($media)))
        && hash_equals($plan['target_caption_sha256'], hash('sha256', $text))
        && maxEditMediaMarkupMatches($snapshot['markup'] ?? [], $plan['target_markup_sha256'])
        && hash_equals($plan['target_fingerprint'], ChannelPostIncomingAdapter::contentFingerprint($snapshot)),
        'original_media_preimage_changed');
    return $media;
}

function maxEditExistingPublication(PDO $pdo, string $mid, string $channel = MAIN_MAX): ?int
{
    $statement = $pdo->prepare('SELECT id FROM post_publications WHERE post_channel_id=? AND external_message_id=?');
    $statement->execute([$channel === SECOND_MAX ? SECOND_MAX_REGISTRY : MAIN_REGISTRY, $mid]);
    $ids = $statement->fetchAll(PDO::FETCH_COLUMN);
    maxEditNeed(count($ids) <= 1, 'native_publication_not_unique');
    return $ids ? (int)$ids[0] : null;
}

/** Preserve span semantics even when MAX changes object-key or list order. */
function maxEditMarkupDigest(array $markup): string
{
    maxEditNeed(array_is_list($markup), 'invalid_source_markup');
    $spans = [];
    foreach ($markup as $span) {
        maxEditNeed(is_array($span), 'invalid_source_markup');
        ksort($span);
        $spans[] = maxEditJson($span);
    }
    sort($spans, SORT_STRING);
    return hash('sha256', maxEditJson($spans));
}

function maxEditOrderedPreimage(array $read, array $plan): array
{
    $snapshot = $read['snapshot'];
    maxEditNeed(($read['message']['url'] ?? null) === $plan['target_url']
        && ($read['message']['timestamp'] ?? null) === $plan['target_ms']
        && empty($read['message']['link'])
        && array_column($snapshot['attachments'], 'type') === $plan['target_media']
        && hash_equals($plan['target_fingerprint'], ChannelPostIncomingAdapter::contentFingerprint($snapshot)),
        'ordered_target_changed');
    return [
        'fingerprint'=>$plan['target_fingerprint'],
        'keyboard_sha256'=>hash('sha256', maxEditJson($snapshot['keyboard'] ?? [])),
    ];
}

function maxEditRegisteredUnboundTarget(ChannelPostRegistryService $registry, array $plan, array $snapshot): bool
{
    $publication = $registry->publication($plan['target_publication_id']);
    if (!is_array($publication)
        || (int)($publication['publication_id'] ?? 0) !== $plan['target_publication_id']
        || (int)($publication['version_id'] ?? 0) !== $plan['target_version_id']
        || ($publication['state'] ?? '') !== 'sent'
        || ($publication['external_message_id'] ?? $publication['message_id'] ?? '') !== $plan['target_mid']
        || (int)($publication['snapshot']['metadata']['hotel_catalog_id'] ?? 0) !== 0
        || ($publication['claim_token'] ?? null) !== null || ($publication['claimed_at'] ?? null) !== null
        || !hash_equals($plan['target_content_hash'], (string)($publication['content_hash'] ?? ''))) {
        return false;
    }
    $button = ChannelPostButtonTransport::buttonUrl($publication);
    $label = ChannelPostButtonTransport::buttonLabel($publication);
    return $button !== '' && $label !== ''
        && hash_equals($plan['target_button_sha256'], hash('sha256', $button))
        && ChannelPostIncomingAdapter::containsOnlyButton($snapshot, $button, $label);
}

function maxEditTarget(PDO $pdo, ChannelPostRegistryService $registry, array $plan): array
{
    $target = maxEditRead($plan['target_mid'], maxEditTargetChannel($plan));
    $snapshot = $target['snapshot'];
    if ($plan['kind'] === 'ordered_source_copy') {
        $later = ChannelPostApiTransport::buttonRequest('max', 'GET', '/messages/'.$plan['later_post_mid'], [], null);
        $message = $later['data'] ?? [];
        maxEditNeed(($later['http'] ?? 0) === 200 && empty($later['transport_error'])
            && ($message['body']['mid'] ?? null) === $plan['later_post_mid']
            && ($message['recipient']['chat_type'] ?? null) === 'channel'
            && (string)($message['recipient']['chat_id'] ?? '') === MAIN_MAX
            && ($message['timestamp'] ?? null) === $plan['later_post_timestamp']
            && $plan['target_ms'] < $plan['later_post_timestamp'], 'target_no_longer_proven_historical');
        maxEditNeed(maxEditExistingPublication($pdo, $plan['target_mid']) === null, 'target_already_registered');
        return maxEditOrderedPreimage($target, $plan);
    }
    $registeredUnbound = $plan['kind'] === 'registered_unbound_photo_promotion';
    $existingPublication = maxEditExistingPublication($pdo, $plan['target_mid'], maxEditTargetChannel($plan));
    maxEditNeed((string)($target['message']['timestamp'] ?? '') === (string)$plan['target_ms']
        && hash_equals($plan['target_fingerprint'], ChannelPostIncomingAdapter::contentFingerprint($snapshot))
        && ($registeredUnbound
            ? $existingPublication === $plan['target_publication_id']
                && maxEditRegisteredUnboundTarget($registry, $plan, $snapshot)
            : $existingPublication === null && empty($snapshot['keyboard']))
        && empty($target['message']['link'])
        && !preg_match('/(?:видеокружок|кружок менеджера)/iu', (string)$snapshot['text'])
        && (maxEditPreservesApprovedReview($plan)
            || !preg_match('/отзыв\s+(?:турист|гост|семь)/iu', (string)$snapshot['text'])),
        'old_promotion_changed_or_already_bound');
    if (maxEditPreservesMedia($plan['kind'])) {
        return maxEditRequireMediaPreimage($target, $plan);
    }
    $photos = maxEditPhotos($snapshot);
    maxEditNeed(count($photos) === ($plan['target_photo_count'] ?? 1), 'reviewed_target_photo_count_changed');
    if (($plan['kind'] ?? '') === 'same_hotel_album_button') {
        maxEditNeed(hash_equals($plan['target_photo_order_sha256'], hash('sha256', maxEditJson($photos))),
            'target_album_order_changed');
        maxEditValidatePost($target, ['target_ms'=>$plan['target_ms'], 'target_url'=>$plan['target_url'],
            'target_photo_ids'=>$photos], $plan);
    }
    return $photos;
}

/** The registered-target branch still requires the source fences from observe_pair. */
function maxEditRegisteredSourceFence(
    PDO $pdo, array $plan, array $source, ?array $resolved, string $buttonUrl, string $buttonLabel, array $binding
): array {
    $sourceId = $plan['source_publication'];
    $hotel = $plan['hotel'];
    $catalogId = (int)($source['snapshot']['metadata']['hotel_catalog_id'] ?? 0);
    $resolvesCatalogId = (int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0);
    maxEditNeed(is_array($resolved) && (int)($resolved['publication_id'] ?? 0) === $sourceId
        && (int)($resolved['version_id'] ?? 0) === $plan['source_version']
        && ($resolved['message_id'] ?? null) === $plan['source_mid']
        && $catalogId === $resolvesCatalogId && in_array($catalogId, [0, $hotel], true)
        && (int)($binding['hotel_id'] ?? 0) === $hotel && ($binding['post_url'] ?? null) === $plan['source_url']
        && ($binding['offer_id'] ?? null) === 'max_' . $hotel && $buttonUrl !== '' && $buttonLabel !== '',
        'registered_source_button_or_binding_changed');

    $hold = $pdo->prepare("SELECT COUNT(*) FROM post_versions WHERE publication_id=? AND
        (state IN ('claimed','write_started','unknown') OR claim_token IS NOT NULL OR claimed_at IS NOT NULL)");
    maxEditNeed($hold !== false && $hold->execute([$sourceId]), 'registered_source_hold_unverified');
    $heldCount = $hold->fetchColumn();
    $hold->closeCursor();
    maxEditNeed($heldCount === 0 || $heldCount === '0', 'registered_source_held');

    $conflicts = $pdo->prepare("SELECT COUNT(*) FROM post_publications p
        JOIN post_versions v ON v.id=p.current_version_id AND v.publication_id=p.id
        WHERE p.post_channel_id=? AND p.id<>? AND
        (JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json,'$.metadata.hotel_catalog_id'))=?
         OR p.external_message_id=?)");
    maxEditNeed($conflicts !== false && $conflicts->execute([MAIN_REGISTRY, $plan['target_publication_id'],
        (string)$hotel, $plan['target_mid']]), 'registered_conflicts_unverified');
    $conflictCount = $conflicts->fetchColumn();
    $conflicts->closeCursor();
    maxEditNeed($conflictCount === 0 || $conflictCount === '0', 'registered_target_or_hotel_conflict');

    return [
        'registered_source_button_sha256' => hash('sha256', $buttonUrl),
        'registered_source_button_label_sha256' => hash('sha256', $buttonLabel),
        'registered_source_holds' => 0,
        'registered_target_or_hotel_conflicts' => 0,
    ];
}

function maxEditEvidence(PDO $pdo, ChannelPostRegistryService $registry, array $plan, string $sha): array
{

    $targetChannel = maxEditTargetChannel($plan);
    $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, $targetChannel);
    $rightRegistry = $targetChannel === SECOND_MAX
        ? (int)($channel['id'] ?? 0) === SECOND_MAX_REGISTRY
        : (int)($channel['id'] ?? 0) === MAIN_REGISTRY && ($channel['source_key'] ?? '') === MAX_MAIN_SOURCE;
    maxEditNeed(is_array($channel) && $rightRegistry
        && ($channel['post_mode'] ?? 'append_button') === 'append_button'
        && (new ChannelPostButtonTransport())->verifyChannel($channel)['state'] === 'ready', 'main_channel_edit_not_ready');
    $targetMedia = maxEditTarget($pdo, $registry, $plan);
    $preserveMedia = maxEditPreservesMedia($plan['kind']);
    $sourceRow = $registry->publication($plan['source_publication']);
    $sourceHotel = (int)($sourceRow['snapshot']['metadata']['hotel_catalog_id'] ?? 0);
    maxEditNeed(is_array($sourceRow) && ($sourceRow['state'] ?? '') === 'sent'
        && (int)($sourceRow['channel']['id'] ?? 0) === HOTEL_REGISTRY
        && ($sourceRow['external_message_id'] ?? '') === $plan['source_mid']
        && is_string($sourceRow['content_hash'] ?? null) && hash_equals($plan['source_content_hash'], $sourceRow['content_hash'])
        && (int)($sourceRow['version_id'] ?? 0) === $plan['source_version']
        && ($sourceHotel === 0 || $sourceHotel === $plan['hotel']),
        'canonical_hotel_source_mismatch');
    $source = maxEditRead($plan['source_mid'], HOTEL_MAX);
    $sourceTitle = mb_substr((string)$source['snapshot']['text'], 0, 300);
    $sourceNameMatches = false;
    foreach ($plan['source_aliases'] as $alias) {
        if (mb_stripos($sourceTitle, $alias) !== false) {
            $sourceNameMatches = true;
            break;
        }
    }
    $ordered = $plan['kind'] === 'ordered_source_copy';
    maxEditNeed($sourceNameMatches || ($ordered && $sourceHotel === $plan['hotel']), 'verified_source_hotel_title_unconfirmed');
    $sourceIds = maxEditPhotos($source['snapshot']);
    $sourceToken = $source['snapshot']['attachments'][0]['token'] ?? '';
    maxEditNeed(count($sourceIds) === 1 && is_string($sourceToken) && $sourceToken !== ''
        && strlen($sourceToken) <= 4096 && maxEditPhotos($sourceRow['snapshot']) === $sourceIds,
        'verified_source_photo_reuse_unavailable');
    $registeredSourceProof = [];
    if ($plan['kind'] === 'registered_unbound_photo_promotion') {
        $buttonUrl = ChannelPostButtonTransport::buttonUrl($sourceRow);
        $buttonLabel = ChannelPostButtonTransport::buttonLabel($sourceRow);
        maxEditNeed($buttonUrl !== '' && $buttonLabel !== ''
            && ChannelPostIncomingAdapter::containsOnlyButton($source['snapshot'], $buttonUrl, $buttonLabel),
            'registered_source_native_button_changed');
        $mapBytes = file_get_contents(getcwd() . '/resources/max2-common-v2/canonical-map-v1055.json');
        maxEditNeed(is_string($mapBytes), 'registered_source_map_unavailable');
        $map = json_decode($mapBytes, true, 32, JSON_THROW_ON_ERROR);
        maxEditNeed(($map['binding_count'] ?? null) === 1055, 'registered_source_map_changed');
        $binding = $map['bindings_by_post_id'][(string)$plan['source_publication']] ?? [];
        $resolved = ChannelPostEntryService::resolve('max', (string)($sourceRow['start_payload'] ?? ''), $registry);
        $registeredSourceProof = maxEditRegisteredSourceFence($pdo, $plan, $sourceRow, $resolved,
            $buttonUrl, $buttonLabel, $binding);
    }
    $sourceBody = null;
    $sourceText = null;
    $orderedProof = [];
    if ($ordered) {
        $sourceText = $source['snapshot']['text'];
        $markup = $source['snapshot']['markup'] ?? [];
        $markupDigest = maxEditMarkupDigest($markup);
        maxEditNeed(is_string($sourceText) && $sourceText !== ''
            && ($sourceRow['snapshot']['text'] ?? null) === $sourceText
            && hash_equals($plan['source_caption_sha256'], hash('sha256', $sourceText))
            && hash_equals($markupDigest, maxEditMarkupDigest($sourceRow['snapshot']['markup'] ?? []))
            && empty($source['message']['link']), 'source_copy_content_changed');
        $sourceButton = ChannelPostButtonTransport::buttonUrl($sourceRow);
        $sourceLabel = ChannelPostButtonTransport::buttonLabel($sourceRow);
        $targetLabel = (string)($channel['button_text'] ?? '');
        maxEditNeed($sourceLabel !== '' && $targetLabel !== '' && $sourceButton !== ''
            && ChannelPostIncomingAdapter::containsOnlyButton($source['snapshot'], $sourceButton, $sourceLabel),
            'source_hotel_button_changed');
        require_once getcwd().'/services/PromotedHotelPriceWriter.php';
        $sourceBody = $markup === [] ? ['text'=>$sourceText]
            : ['text'=>PromotedHotelPriceWriter::maxHtml($sourceText, $sourceText, $markup), 'format'=>'html'];
        $orderedProof = ['ordered_source_copy'=>true, 'source_markup_sha256'=>$markupDigest,
            'source_button_label'=>$sourceLabel, 'main_button_label'=>$targetLabel,
            'button_label_changed'=>$sourceLabel !== $targetLabel];
    }
    $proof = [
        'installed_sha' => $sha, 'hotel_id' => $plan['hotel'], 'target_mid' => $plan['target_mid'],
        'target_url' => $plan['target_url'], 'target_ms' => $plan['target_ms'],
        'target_fingerprint' => $plan['target_fingerprint'],
        ($ordered ? 'target_preimage' : ($preserveMedia ? 'target_media_ids' : 'target_photo_ids')) => $targetMedia,
        'source_publication' => $plan['source_publication'], 'source_version' => (int)$sourceRow['version_id'],
        'source_content_hash' => $sourceRow['content_hash'],
        'source_mid' => $plan['source_mid'], 'source_url' => $plan['source_url'], 'source_photo_id' => $sourceIds[0],
        'target_config' => (int)$channel['config_version'],
        'caption_sha256' => $ordered ? $plan['source_caption_sha256'] : ($plan['caption'] === ''
            ? $plan['target_caption_sha256'] : hash('sha256', $plan['caption'])),
    ] + $orderedProof + $registeredSourceProof;
    return [$proof, $channel, $sourceToken, $sourceText, $sourceBody];
}

function maxEditReceipt($file, array $data): void
{
    $line = maxEditJson($data) . "\n";
    maxEditNeed(fwrite($file, $line) === strlen($line) && fflush($file) && fsync($file), 'durable_edit_receipt_failed');
}

function maxEditValidatePost(array $read, array $proof, array $plan): void
{
    $snapshot = $read['snapshot'];
    $preserveAlbum = ($plan['kind'] ?? '') === 'same_hotel_album_button';
    $preserveMedia = maxEditPreservesMedia($plan['kind'] ?? '');
    if ($preserveAlbum || $preserveMedia) {
        $sameMedia = $preserveMedia
            ? maxEditOrderedVideoMedia($snapshot, maxEditPreservesApprovedReview($plan)) === $proof['target_media_ids']
            : maxEditPhotos($snapshot) === $proof['target_photo_ids'];
        $contentMatches = ($plan['kind'] ?? '') === 'same_hotel_media_caption'
            ? $sameMedia && $snapshot['text'] === $plan['caption'] && ($snapshot['markup'] ?? []) === []
            : $sameMedia
                && hash_equals($plan['target_caption_sha256'], hash('sha256', (string)$snapshot['text']))
                && ($preserveMedia
                    ? maxEditMediaMarkupMatches($snapshot['markup'] ?? [], $plan['target_markup_sha256'])
                    : hash_equals($plan['target_markup_sha256'], hash('sha256', maxEditJson($snapshot['markup'] ?? []))));
    } else {
        $contentMatches = $snapshot['text'] === $plan['caption'] && maxEditPhotos($snapshot) === [$proof['source_photo_id']];
        if (($plan['kind'] ?? '') === 'ordered_source_copy') {
            $contentMatches = $contentMatches && hash_equals($proof['source_markup_sha256'], maxEditMarkupDigest($snapshot['markup'] ?? []));
        }
    }
    maxEditNeed((string)($read['message']['timestamp'] ?? '') === (string)$proof['target_ms']
        && empty($read['message']['link']) && $snapshot['post_url'] === $proof['target_url']
        && $contentMatches, 'updated_text_photo_or_history_unconfirmed');
}

/** Match the live message and reuse its ordered tokens. */
function maxEditMediaCaptionAttachments(array $read, array $plan): array
{
    maxEditRequireMediaPreimage($read, $plan);
    $attachments = [];
    foreach ($read['snapshot']['attachments'] as $attachment) {
        $type = $attachment['type'];
        $token = $attachment['token'] ?? '';
        maxEditNeed($type === 'video' ? ChannelPostIncomingAdapter::maxVideoTokenValid($token)
            : is_string($token) && $token !== '', 'reviewed_media_token_unavailable');
        $attachments[] = ['type'=>$type, 'payload'=>['token'=>$token]];
    }
    return $attachments;
}

function maxEditReviewedMediaBody(array $attachments, array $plan, string $button): array
{
    $captionEdit = $plan['kind'] === 'same_hotel_media_caption';
    $singleVideoButton = $plan['kind'] === 'same_hotel_media_button'
        && $plan['target_media'] === ['video'] && array_column($attachments, 'type') === ['video'];
    maxEditNeed(($captionEdit || $singleVideoButton)
        && preg_match('~\Ahttps://max\.ru/' . preg_quote(MAX_BOT, '~') . '\?start=p_[A-Za-z0-9_-]{24}\z~D', $button) === 1,
        'reviewed_media_button_unconfirmed');
    $attachments[] = ['type'=>'inline_keyboard', 'payload'=>['buttons'=>[[[
        'type'=>'link', 'text'=>MAX_REVIEWED_MEDIA_CTA, 'url'=>$button,
    ]]]]];
    if ($singleVideoButton) return ['attachments'=>$attachments];
    return ['text'=>htmlspecialchars($plan['caption'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        'format'=>'html', 'attachments'=>$attachments];
}

/** Run one admitted edit using the existing fenced registry and MAX transport. */
function maxEditApplyReviewedMedia(
    ChannelPostRegistryService $registry, int $id, int $version, array $plan, array &$proof,
    $file, $lease, string $leasePath, string $routeObservedUtc, bool &$started
): array {
    $attachments = maxEditMediaCaptionAttachments(maxEditRead($plan['target_mid'], maxEditTargetChannel($plan)), $plan);
    maxEditAssertLeaseIdentity($lease, $leasePath);
    maxEditInstalled($proof['installed_sha']);
    maxEditRequireFreshRoute($routeObservedUtc, microtime(true));
    $claim = $registry->claimPublication($id, $version);
    $label = !is_array($claim) ? null : (method_exists(ChannelPostButtonTransport::class, 'buttonLabel')
        ? ChannelPostButtonTransport::buttonLabel($claim) : ($claim['channel']['button_text'] ?? null));
    maxEditNeed(is_array($claim) && ($claim['external_message_id'] ?? '') === $plan['target_mid']
        && $label === MAX_REVIEWED_MEDIA_CTA
        && (int)($claim['channel']['config_version'] ?? 0) === $proof['target_config']
        && (int)($claim['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $plan['hotel'],
        'reviewed_media_claim_changed');
    $token = (string)$claim['claim_token'];
    $button = ChannelPostButtonTransport::buttonUrl($claim);
    $body = maxEditReviewedMediaBody($attachments, $plan, $button);
    maxEditReceipt($file, ['state'=>'reviewed_media_edit_started', 'publication_id'=>$id, 'version_id'=>$version]);
    maxEditNeed($registry->markExternalWriteStarted($id, $version, $token), 'write_claim_or_config_changed');
    $started = true;
    $status = 0;
    try {
        $put = MaxTransport::request('https://platform-api2.max.ru', MAX_SEARCH_TOKEN, 'PUT', '/messages',
            ['message_id'=>$plan['target_mid']], $body, null, true);
        $status = (int)(MaxTransport::lastError()['http_code'] ?? 0);
        if (in_array($status, [429, 503], true)) {
            $proof['retry_after_at'] = MaxTransport::lastRetryAfterAt();
        }
        maxEditReceipt($file, ['state'=>'reviewed_media_result_received',
            'provider_explicit_success'=>is_array($put) && ($put['success'] ?? false) === true,
            'provider_error_http'=>$status] + array_intersect_key($proof, ['retry_after_at'=>true]));
        maxEditNeed(!in_array($status, [429, 503], true), 'provider_backoff');
        $readback = maxEditRead($plan['target_mid'], maxEditTargetChannel($plan));
        maxEditValidatePost($readback, $proof, $plan);
        maxEditNeed(ChannelPostIncomingAdapter::containsOnlyButton($readback['snapshot'], $button, MAX_REVIEWED_MEDIA_CTA),
            'single_native_context_button_unconfirmed');
        $readbackReceipt = ChannelPostRegistryService::reviewedMaxMediaReadbackReceipt(
            $claim, $readback['snapshot'], $plan['kind'] === 'same_hotel_media_caption' ? 'media_caption' : 'scoped_media_button'
        );
    } catch (Throwable $error) {
        $registry->finishPublication($id, $version, $token, 'unknown',
            in_array($status, [429, 503], true) ? 'provider_backoff' : 'reviewed_media_readback_unknown',
            ['http_status'=>$status, 'write_attempts'=>1]);
        throw $error;
    }
    maxEditNeed($registry->finishPublication($id, $version, $token, 'sent', 'verified',
        ['http_status'=>$status, 'verified'=>true, 'write_attempts'=>1,
            'content_preserved'=>true, 'button_verified'=>true] + $readbackReceipt),
        'reviewed_media_registry_result_unknown');
    return $readback;
}

/** Reconcile an ambiguous body response by reading the same old MID once. */
function maxEditBodyOnce($file, array $plan, array $proof, callable $send, callable $read): array
{
    $result = $send();
    maxEditReceipt($file, ['state'=>'first_edit_response_received', 'provider_explicit_success'=>$result['success'], 'provider_error_http'=>$result['http']]);
    $observed = $read($plan['target_mid'], maxEditTargetChannel($plan));
    maxEditValidatePost($observed, $proof, $plan);
    return $observed;
}

function maxEditAssertLeaseIdentity($lease, string $path): void
{
    clearstatcache(true, $path);
    $named = lstat($path);
    $held = fstat($lease);
    maxEditNeed(is_array($named) && is_array($held) && ($named['mode'] & 0170000) === 0100000
        && $named['dev'] === $held['dev'] && $named['ino'] === $held['ino'], 'editor_lock_unavailable');
}

function maxEditBatchLease(string $path, bool $writing)
{
    maxEditNeed(is_file($path) && !is_link($path), 'editor_lock_unavailable');
    $lease = fopen($path, 'rb');
    $mode = $writing ? LOCK_EX : LOCK_SH;
    maxEditNeed(is_resource($lease) && flock($lease, $mode | LOCK_NB), 'editor_busy');
    maxEditAssertLeaseIdentity($lease, $path);
    return $lease;
}

function maxEditRequireFreshRoute(mixed $observedUtc, float $now): void
{
    maxEditNeed(is_string($observedUtc)
        && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|\+00:00)\z/D', $observedUtc) === 1,
        'route_receipt_stale');
    $observed = new DateTimeImmutable($observedUtc);
    $age = $now - (float)$observed->format('U.u');
    maxEditNeed($age >= 0 && $age <= 720, 'route_receipt_stale');
}

function maxEditSameOrderedPublication(?array $row, int $id, int $version, array $plan): bool
{
    return $id > 0 && $version > 0 && ($row['publication_id'] ?? null) === $id
        && ($row['version_id'] ?? null) === $version && ($row['external_message_id'] ?? null) === $plan['target_mid']
        && ($row['snapshot']['post_url'] ?? null) === $plan['target_url']
        && (int)($row['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $plan['hotel'];
}

function maxEditAnotherWorkerOwnsRow(?array $row, ?array $worker): bool
{
    $claimedAt = $row['claimed_at'] ?? null;
    $since = is_string($claimedAt) && preg_match('/\A\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\z/D', $claimedAt)
        ? strtotime($claimedAt . ' UTC') : false;
    return ($worker === null || ($worker['state'] ?? '') === 'requires_attention' && ($worker['reason'] ?? '') === 'target_not_claimable')
        && in_array($row['state'] ?? '', ['claimed', 'write_started'], true)
        && is_string($row['claim_token'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/D', $row['claim_token']) === 1
        && $since !== false && $since <= time() && time() - $since < 300;
}

function maxEditObserveOrderedPublication(?array $row, int $id, int $version, array $plan, ?array $worker, callable $read): ?array
{
    // Another worker may finish the exact registered version before our native verification.
    for ($poll = 0; $poll < 8 && maxEditSameOrderedPublication($row, $id, $version, $plan)
        && maxEditAnotherWorkerOwnsRow($row, $worker); ++$poll) {
        usleep(250000);
        $row = $read($id);
    }
    return $row;
}

function maxEditOrderedLocalFailure(array $row, ?array $worker): ?string
{
    if (maxEditAnotherWorkerOwnsRow($row, $worker)) return 'another_worker_owns_target';
    $reason = $worker['reason'] ?? '';
    if (($worker['state'] ?? null) !== 'requires_attention' || ($worker['reconcile_only'] ?? null) !== false
        || ($worker['publication_id'] ?? null) !== $row['publication_id'] || ($worker['version_id'] ?? null) !== $row['version_id']
        || $row['state'] !== 'requires_attention' || ($row['error_reason'] ?? null) !== $reason
        || ($row['claim_token'] ?? null) !== null || ($row['claimed_at'] ?? null) !== null) return null;
    $receipt = $worker['receipt'] ?? [];
    $operations = ['bot_identity', 'channel_rights', 'current_post'];
    if ($reason === 'provider_rejected_edit') {
        $operations = array_merge($operations, ['append_button', 'verify_post']);
        if (($receipt['write_attempts'] ?? null) !== 1 || ($receipt['content_preserved'] ?? null) !== true
            || ($receipt['button_verified'] ?? null) !== false) return null;
    } elseif (!in_array($reason, ['post_changed_since_event', 'invalid_attachment', 'image_token_missing',
        'video_token_invalid', 'unsupported_media', 'attachment_limit'], true) || ($receipt['write_attempts'] ?? null) !== 0) {
        return null;
    }
    $requests = $receipt['http_results'] ?? [];
    if (!is_array($requests) || array_column($requests, 'operation') !== $operations
        || ($receipt['request_count'] ?? null) !== count($operations)
        || ($row['write_attempts'] ?? null) !== $receipt['write_attempts']) return null;
    foreach ($requests as $request) {
        if (($request['transport_error'] ?? null) !== false) return null;
        $http = $request['http'] ?? null;
        if ($request['operation'] === 'append_button') {
            // A generic HTTP failure, authentication error or backoff is shared.
            if (!in_array($http, [400, 404, 409, 410, 422], true)) return null;
        } elseif ($http !== 200) return null;
    }
    return $reason;
}

/** Authenticate the one prior attempt that stopped at the registry, before any provider edit. */
function maxEditVerifyHeldPhotoReceipt(string $bytes, string $digest, string $planSha, array $plan): void
{
    maxEditNeed(maxEditPreservesApprovedReview($plan) && ($plan['target_media'] ?? null) === ['image']
        && preg_match('/\A[a-f0-9]{64}\z/D', $digest) === 1 && hash_equals($digest, hash('sha256', $bytes)),
        'reviewed_photo_hold_digest_changed');
    $lines = explode("\n", substr($bytes, 0, -1));
    maxEditNeed(str_ends_with($bytes, "\n") && count($lines) === 3, 'reviewed_photo_hold_has_unverified_steps');
    [$start, $media, $hold] = array_map(static fn(string $line): array =>
        json_decode($line, true, 32, JSON_THROW_ON_ERROR), $lines);
    maxEditNeed(($start['state'] ?? '') === 'first_edit_started'
        && ($start['plan_sha256'] ?? '') === $planSha
        && ($start['installed_sha'] ?? '') === 'fca56435f1979e81c810a728fd6b80880cbb54b5'
        && ($start['target_mid'] ?? '') === $plan['target_mid']
        && ($start['hotel_id'] ?? null) === $plan['hotel']
        && ($start['target_fingerprint'] ?? '') === $plan['target_fingerprint']
        && $media === ['state'=>'original_media_verified', 'media_writes'=>0]
        && ($hold['state'] ?? '') === 'held_no_retry'
        && ($hold['reason'] ?? '') === 'reviewed_max_media_hotel_invalid'
        && ($hold['target_mid'] ?? '') === $plan['target_mid']
        && ($hold['new_posts'] ?? null) === 0 && ($hold['ad_writes'] ?? null) === 0
        && !isset($hold['publication_id']) && !isset($hold['version_id']), 'reviewed_photo_hold_outcome_unconfirmed');
}

function maxEditRun(array $argv, ?array $batchApproval = null): int
{
    $lease = null;
    $file = null;
    $pdo = null;
    $lock = '';
    $held = false;
    $readOnlyTransaction = false;
    $started = false;
    $proof = [];
    try {
        $mode = $argv[1] ?? '';
        $path = $argv[2] ?? '';
        $planSha = $argv[3] ?? '';
        $sha = $argv[4] ?? '';
        $approved = $argv[5] ?? '';
        $preparing = $mode === '--prepare-check';
        $checking = $mode === '--check' || ($preparing && $batchApproval !== null);
        maxEditNeed(($checking || $mode === '--apply')
            && preg_match('/\A[a-f0-9]{64}\z/D', $planSha) === 1 && preg_match('/\A[a-f0-9]{40}\z/D', $sha) === 1
            && ($checking ? count($argv) === 5 : count($argv) === 6
                && preg_match('/\A[a-f0-9]{64}\z/D', $approved) === 1), 'exact_mode_plan_and_release_required');
        $plan = maxEditPlan($path, $planSha, $batchApproval);
        $secondChannel = maxEditTargetChannel($plan) === SECOND_MAX;
        $updateMediaCaption = $plan['kind'] === 'same_hotel_media_caption';
        $singleVideoButton = $plan['kind'] === 'same_hotel_media_button' && $plan['target_media'] === ['video'];
        $reviewedMediaWrite = $updateMediaCaption || $singleVideoButton;
        $singlePhotoButton = $plan['kind'] === 'same_hotel_media_button' && $plan['target_media'] === ['image']
            && maxEditPreservesApprovedReview($plan);
        $reviewedPhotoHold = $batchApproval['reviewed_photo_hold_sha256'] ?? null;
        maxEditNeed($reviewedPhotoHold === null || ($singlePhotoButton && is_string($reviewedPhotoHold)),
            'reviewed_photo_hold_wrong_target');
        $base = '/var/www/anytoour/data/channel-post-operations';
        $leasePath = $base . '/monitor-price-after-collection-v1.jsonl';
        if ($batchApproval !== null && !$preparing) {
            // The host installer holds this same inode through the checkout switch.
            $lease = maxEditBatchLease($leasePath, $mode === '--apply');
        }
        maxEditInstalled($sha);
        $root = getcwd();
        ob_start();
        try {
            require $root . '/config.php';
            require_once $root . '/services/ChannelPostRuntime.php';
            require_once $root . '/services/ChannelPostEntryService.php';
            require_once $root . '/services/ChannelPostAutomationService.php';
            require_once $root . '/services/MaxTransport.php';
        } finally {
            ob_end_clean();
        }
        $pdo = ConversationDb::connection();
        $registry = new ChannelPostRegistryService($pdo);
        maxEditNeed(!$secondChannel || defined(ChannelPostRegistryService::class . '::REVIEWED_MAX_SECOND_CHANNEL'),
            'installed_app_second_max_fence_unavailable');
        $preserveMedia = maxEditPreservesMedia($plan['kind']);
        maxEditNeed(!$reviewedMediaWrite || method_exists($registry, 'reviewedMaxMediaReadbackReceipt'),
            'reviewed_media_owner_readback_unavailable');
        maxEditNeed(!$reviewedMediaWrite || $mode !== '--apply' || method_exists(MaxTransport::class, 'lastRetryAfterAt'),
            'reviewed_media_retry_after_unavailable');
        maxEditNeed(!$preserveMedia || method_exists($registry, 'registerReviewedMaxMediaPublication'),
            'reviewed_max_media_fence_unavailable');
        maxEditNeed(!$singlePhotoButton || method_exists($registry, 'registerReviewedMaxPhotoPublication'),
            'reviewed_max_photo_fence_unavailable');
        if ($preparing) {
            // This snapshot is provisional. The writer re-reads the pair under the exclusive lease.
            maxEditNeed($pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY') !== false
                && $pdo->beginTransaction(), 'read_only_snapshot_unavailable');
            $readOnlyTransaction = true;
        }
        $lock = $preserveMedia
            ? ChannelPostRegistryService::reviewedMaxMediaLockName($plan['target_mid'], maxEditTargetChannel($plan))
            : 'anytour-1566-main-max-' . substr(hash('sha256', MAIN_MAX . '|' . $plan['target_mid']), 0, 36);
        $directory = $base . '/' . $lock;
        maxEditNeed(realpath($base) === $base && !is_link($directory), 'target_receipt_exists_no_replay');
        if ($mode === '--apply') {
            $query = $pdo->prepare('SELECT GET_LOCK(?, 0)');
            $query->execute([$lock]);
            $held = (int)$query->fetchColumn() === 1;
            $query->closeCursor();
            maxEditNeed($held, 'same_target_edit_in_progress');
        }
        $receiptPath = $directory . '/receipt.jsonl';
        if ($reviewedPhotoHold !== null) {
            $receiptPath = $directory . '/reviewed-existing-photo.jsonl';
            $previous = $directory . '/receipt.jsonl';
            maxEditNeed(realpath($directory) === $directory && is_file($previous) && !is_link($previous)
                && !file_exists($receiptPath) && !is_link($receiptPath), 'target_receipt_exists_no_replay');
            $bytes = file_get_contents($previous, false, null, 0, 16384);
            maxEditNeed(is_string($bytes), 'reviewed_photo_hold_unavailable');
            maxEditVerifyHeldPhotoReceipt($bytes, $reviewedPhotoHold, $planSha, $plan);
        } else {
            maxEditNeed(!file_exists($directory), 'target_receipt_exists_no_replay');
        }
        [$proof, $channel, $imageToken, $sourceText, $sourceBody] = maxEditEvidence($pdo, $registry, $plan, $sha);
        if ($reviewedPhotoHold !== null) $proof['previous_hold_sha256'] = $reviewedPhotoHold;
        $ordered = $plan['kind'] === 'ordered_source_copy';
        if ($ordered) $plan['caption'] = $sourceText;
        $scopedCta = ($reviewedMediaWrite || $singlePhotoButton)
            && defined(ChannelPostRegistryService::class . '::REVIEWED_MAX_HOTEL_DATES_CTA')
            && ChannelPostRegistryService::REVIEWED_MAX_HOTEL_DATES_CTA === MAX_REVIEWED_MEDIA_CTA
            && method_exists(ChannelPostButtonTransport::class, 'buttonLabel');
        if ($singleVideoButton) {
            maxEditNeed($scopedCta && defined(ChannelPostRegistryService::class . '::REVIEWED_MAX_SINGLE_VIDEO_DATES_CTA'),
                'reviewed_single_video_cta_unavailable');
        }
        if ($singlePhotoButton) maxEditNeed($scopedCta, 'reviewed_single_photo_cta_unavailable');
        if ($reviewedMediaWrite || $singlePhotoButton) {
            maxEditNeed($scopedCta || ($channel['button_text'] ?? '') === MAX_REVIEWED_MEDIA_CTA,
                'reviewed_media_cta_not_canonical');
            $proof['scoped_cta'] = $scopedCta;
        }
        if ($batchApproval !== null) {
            require_once $root . '/tools/anytour_existing_post_max_transfer.php';
            \AnyTour\ExistingPostBatch\maxTransferNativeEditor($channel, ['channel_id'=>maxEditTargetChannel($plan), 'config_version'=>$batchApproval['config_version']]);
            if ($plan['kind'] === 'registered_unbound_photo_promotion') {
                $liveTarget = maxEditRead($plan['target_mid'], maxEditTargetChannel($plan));
                maxEditNeed(maxEditRegisteredUnboundTarget($registry, $plan, $liveTarget['snapshot']),
                    'registered_target_contract_changed');
            } else {
                require_once __DIR__ . '/batch_input.php';
                require_once __DIR__ . '/observe_pair.php';
                $current = maxBatchObservePair($pdo, $registry, $channel, $batchApproval['approved_row']);
                maxBatchVerifyCurrent($batchApproval, $current, $proof['target_config']);
            }
        }
        $sealed = hash('sha256', maxEditJson(['plan_sha256' => $planSha] + $proof));
        if ($checking) {
            if ($preparing) {
                maxEditNeed($pdo->rollBack(), 'read_only_snapshot_unavailable');
                $readOnlyTransaction = false;
                maxEditInstalled($sha);
            }
            echo maxEditJson(['state' => 'ready_read_only', 'checkpoint_sha256' => $sealed,
                'provider_writes' => 0, 'new_posts' => 0, 'ad_writes' => 0] + $proof), "\n";
            return 0;
        }
        maxEditNeed(hash_equals($approved, $sealed), 'approved_checkpoint_changed');
        maxEditInstalled($sha);
        $targetMediaKey = $ordered ? 'target_preimage' : ($preserveMedia ? 'target_media_ids' : 'target_photo_ids');
        maxEditNeed(maxEditTarget($pdo, $registry, $plan) === $proof[$targetMediaKey], 'original_target_changed_before_edit');
        if (is_resource($lease)) {
            maxEditAssertLeaseIdentity($lease, $leasePath);
        }
        if ($batchApproval !== null && array_key_exists('route_observed_utc', $batchApproval)) {
            maxEditRequireFreshRoute($batchApproval['route_observed_utc'], microtime(true));
        }
        $captionOriginal = null;
        if ($reviewedMediaWrite || $singlePhotoButton) {
            maxEditNeed(is_resource($lease), 'editor_shared_lease_unconfirmed');
            maxEditRequireFreshRoute($batchApproval['route_observed_utc'] ?? null, microtime(true));
            $captionOriginal = maxEditRead($plan['target_mid'], maxEditTargetChannel($plan));
            maxEditMediaCaptionAttachments($captionOriginal, $plan);
        }
        if ($reviewedPhotoHold === null) maxEditNeed(mkdir($directory, 0700), 'target_receipt_exists_no_replay');
        $file = fopen($receiptPath, 'x');
        maxEditNeed(is_resource($file), 'durable_edit_receipt_create_failed');
        maxEditReceipt($file, ['state' => $reviewedMediaWrite ? 'reviewed_media_preflight_admitted' : 'first_edit_started',
            'checkpoint_sha256' => $sealed, 'plan_sha256' => $planSha] + $proof);
        $started = !$reviewedMediaWrite;
        $preserveAlbum = $plan['kind'] === 'same_hotel_album_button';
        if ($preserveAlbum || $preserveMedia) {
            $changed = $captionOriginal ?? maxEditRead($plan['target_mid'], maxEditTargetChannel($plan));
            if (!$updateMediaCaption) {
                maxEditValidatePost($changed, $proof, $plan);
            }
            maxEditNeed(empty($changed['snapshot']['keyboard']), 'target_keyboard_changed');
            maxEditReceipt($file, [
                'state' => $preserveMedia ? 'original_media_verified' : 'original_album_verified',
                'media_writes' => 0,
            ]);
        } else {
            $changed = maxEditBodyOnce($file, $plan, $proof, static function() use ($plan,$imageToken,$sourceBody): array {
                $body = $sourceBody ?? ['text'=>htmlspecialchars($plan['caption'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'format'=>'html'];
                $body['attachments'] = [['type'=>'image', 'payload'=>['token'=>$imageToken]]];
                $put = MaxTransport::request('https://platform-api2.max.ru', MAX_SEARCH_TOKEN, 'PUT', '/messages',
                    ['message_id'=>$plan['target_mid']], $body, null);
                return ['success'=>is_array($put) && ($put['success'] ?? false) === true, 'http'=>(int)(MaxTransport::lastError()['http_code'] ?? 0)];
            }, 'maxEditRead');
            unset($imageToken);
            maxEditReceipt($file, ['state' => 'same_message_text_and_hotel_photo_verified']);
        }
        $nowChannel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, maxEditTargetChannel($plan));
        maxEditNeed(is_array($nowChannel) && (int)$nowChannel['config_version'] === $proof['target_config'],
            'channel_changed_after_edit');
        $snapshot = $changed['snapshot'];
        if ($updateMediaCaption) {
            $snapshot['text'] = $plan['caption'];
            $snapshot['markup'] = [];
            $snapshot['raw_body'] = [];
        }
        $snapshot['metadata']['hotel_catalog_id'] = $plan['hotel'];
        $snapshot['metadata']['logical_id'] = 'commercial-main-hotel-' . $plan['hotel'] . '-v1';
        $snapshot['metadata']['observation_kind'] = $preserveAlbum
            ? 'authorized_admin_album_button' : 'authorized_admin_content_edit';
        $snapshot['metadata']['source_event_id'] = $lock . ':native-edit';
        $snapshot['metadata']['source_revision_ms'] = (string)(int)floor(microtime(true) * 1000);
        $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot, '', $channel['bot_url']);
        if ($singlePhotoButton) {
            $registered = $registry->registerReviewedMaxPhotoPublication($plan['target_mid'], $snapshot);
        } elseif ($scopedCta) {
            $registered = $registry->registerReviewedMaxMediaPublication($plan['target_mid'], $snapshot, true, maxEditTargetChannel($plan));
        } elseif ($preserveMedia) {
            $registered = $registry->registerReviewedMaxMediaPublication($plan['target_mid'], $snapshot);
        } else {
            $registered = $registry->registerPublication(MAX_PROJECT, 'max', MAX_BOT, MAIN_MAX, $plan['target_mid'], $snapshot);
        }
        maxEditNeed(is_array($registered) && ($registered['external_message_id'] ?? '') === $plan['target_mid']
            && (int)($registered['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $plan['hotel'],
            'canonical_hotel_binding_unconfirmed');
        $id = (int)$registered['publication_id'];
        $version = (int)$registered['version_id'];
        maxEditReceipt($file, ['state' => 'existing_message_registered', 'publication_id' => $id, 'version_id' => $version]);
        $reviewedReadback = null;
        $buttonWorker = null;
        if ($reviewedMediaWrite) {
            maxEditNeed(($registered['state'] ?? '') === 'pending' && is_resource($lease),
                'reviewed_media_registry_not_pending');
            $reviewedReadback = maxEditApplyReviewedMedia($registry, $id, $version, $plan, $proof,
                $file, $lease, $leasePath, $batchApproval['route_observed_utc'], $started);
        } elseif (($registered['state'] ?? '') === 'pending') {
            maxEditInstalled($sha);
            maxEditReceipt($file, ['state' => 'existing_message_button_check_started', 'publication_id' => $id, 'version_id' => $version]);
            $verifiedBefore = false;
            $didWrite = false;
            $transport = new ChannelPostButtonTransport(static function (
                string $platform, string $method, string $path, array $query, ?array $body
            ) use ($plan, $preserveMedia, $singlePhotoButton, $lease, $leasePath, $sha, $batchApproval,
                &$verifiedBefore, &$didWrite): array {
                maxEditNeed($platform === 'max' && (($method === 'GET' && $body === null
                    && in_array($path, ['/me', '/chats/' . MAIN_MAX . '/members/me', '/messages/' . $plan['target_mid']], true))
                    || ($method === 'PUT' && $path === '/messages' && $query === ['message_id' => $plan['target_mid']]
                    && array_keys($body ?? []) === ['attachments'])), 'outside_exact_existing_message_transport_scope');
                if ($preserveMedia && $method === 'PUT') {
                    maxEditNeed($verifiedBefore && !$didWrite, 'original_media_preimage_unverified');
                    if ($singlePhotoButton) {
                        maxEditAssertLeaseIdentity($lease, $leasePath);
                        maxEditInstalled($sha);
                        maxEditRequireFreshRoute($batchApproval['route_observed_utc'] ?? null, microtime(true));
                    }
                    $didWrite = true;
                }
                $response = ChannelPostApiTransport::buttonRequest($platform, $method, $path, $query, $body);
                if ($preserveMedia && !$didWrite && $path === '/messages/' . $plan['target_mid']
                    && ($response['http'] ?? 0) === 200 && empty($response['transport_error'])) {
                    $message = $response['data'] ?? null;
                    maxEditNeed(is_array($message) && ($message['body']['mid'] ?? '') === $plan['target_mid']
                        && (string)($message['recipient']['chat_id'] ?? '') === MAIN_MAX
                        && ($message['recipient']['chat_type'] ?? '') === 'channel', 'native_message_identity_unconfirmed');
                    $observed = ChannelPostIncomingAdapter::maxSnapshot($message);
                    maxEditNeed(is_array($observed), 'native_message_identity_unconfirmed');
                    maxEditRequireMediaPreimage(['message'=>$message, 'snapshot'=>$observed], $plan);
                    $verifiedBefore = true;
                }
                return $response;
            });
            $buttonWorker = (new ChannelPostAutomationService($registry, $transport))->processPublication(MAX_PROJECT, 'max', MAX_BOT, $id, $version);
        }
        $final = $registry->publication($id);
        if ($ordered) {
            $final = maxEditObserveOrderedPublication($final, $id, $version, $plan, $buttonWorker, [$registry, 'publication']);
            if (maxEditSameOrderedPublication($final, $id, $version, $plan) && $final['state'] !== 'sent') {
                $local = maxEditOrderedLocalFailure($final, $buttonWorker);
                if ($local !== null) {
                    maxEditAssertLeaseIdentity($lease, $leasePath);
                    $proof += ['isolated_registry_reason'=>$local, 'publication_id'=>$id, 'version_id'=>$version];
                }
            }
        }
        maxEditNeed(is_array($final) && (int)$final['version_id'] === $version && $final['state'] === 'sent'
            && ($final['snapshot']['post_url'] ?? '') === $proof['target_url']
            && (int)($final['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $plan['hotel'],
            'final_registry_state_unconfirmed');
        $last = $singleVideoButton ? $reviewedReadback : maxEditRead($plan['target_mid'], maxEditTargetChannel($plan));
        maxEditValidatePost($last, $proof, $plan);
        $button = ChannelPostButtonTransport::buttonUrl($final);
        $buttonLabel = ($reviewedMediaWrite || $singlePhotoButton) ? MAX_REVIEWED_MEDIA_CTA : $channel['button_text'];
        maxEditNeed(ChannelPostIncomingAdapter::containsOnlyButton($last['snapshot'], $button, $buttonLabel),
            'single_native_context_button_unconfirmed');
        $resolved = ChannelPostEntryService::resolve('max', $final['start_payload'], $registry);
        maxEditNeed(is_array($resolved) && (int)$resolved['publication_id'] === $id && (int)$resolved['version_id'] === $version
            && (int)($resolved['snapshot']['metadata']['hotel_catalog_id'] ?? 0) === $plan['hotel']
            && ($resolved['snapshot']['post_url'] ?? '') === $proof['target_url'], 'canonical_hotel_context_unconfirmed');
        $receipt = ['state' => 'existing_max_message_updated_and_verified', 'publication_id' => $id, 'version_id' => $version,
            'body_photo_button_verified' => true, 'button_url_sha256'=>hash('sha256',$button),
            'button_label_sha256'=>hash('sha256',$buttonLabel), 'source_photo_sha256'=>hash('sha256',$proof['source_photo_id']), 'new_posts' => 0, 'ad_writes' => 0] + $proof;
        if ($preserveAlbum) $receipt += ['album_preserved'=>true, 'media_writes'=>0,
            'photo_count'=>count($proof['target_photo_ids'])];
        if ($preserveMedia) $receipt += [
            'original_media_preserved'=>true, 'media_writes'=>0, 'media_count'=>count($proof['target_media_ids']),
            'target_media_order_sha256'=>$plan['target_media_order_sha256'],
            'target_markup_sha256'=>$plan['target_markup_sha256'],
            'updated_caption_verified'=>$updateMediaCaption,
        ];
        maxEditReceipt($file, $receipt);
        echo maxEditJson($receipt), "\n";
        return 0;
    } catch (Throwable $error) {
        $reason = preg_match('/\A[a-z_]{1,100}\z/D', $error->getMessage()) === 1 ? $error->getMessage() : 'operation_failed';
        $failure = ['state' => $started ? 'held_no_retry' : 'stopped_before_edit', 'reason' => $reason, 'new_posts' => 0,
            'ad_writes' => 0] + $proof;
        if ($started && is_resource($file)) {
            try {
                maxEditReceipt($file, $failure);
            } catch (Throwable $ignored) {
                $failure['journal_error'] = true;
            }
        }
        echo maxEditJson($failure), "\n";
        return 2;
    } finally {
        if ($readOnlyTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (is_resource($lease)) {
            fclose($lease);
        }
        if (is_resource($file)) {
            fclose($file);
        }
        if ($held && $pdo instanceof PDO) {
            $query = $pdo->prepare('SELECT RELEASE_LOCK(?)');
            $query->execute([$lock]);
        }
    }
}

/** Validates the original registered-photo preparation without granting write admission. */
function maxEditRegisteredPreparation(string $receiptBytes, string $receiptSha, string $scopeBytes, string $scopeSha, string $app): array
{
    maxEditNeed(hash_equals(hash('sha256', $receiptBytes), $receiptSha)
        && hash_equals(hash('sha256', $scopeBytes), $scopeSha), 'prepared_input_digest_changed');
    $scope = json_decode($scopeBytes, true, 32, JSON_THROW_ON_ERROR);
    $prefix = 'MAX_NEXT_SAFE_EXISTING_PREP ';
    $line = rtrim($receiptBytes, "\r\n");
    maxEditNeed(str_starts_with($line, $prefix), 'invalid_registered_preparation_format');
    $receipt = json_decode(substr($line, strlen($prefix)), true, 64, JSON_THROW_ON_ERROR);
    maxEditNeed(preg_match('/\A[a-f0-9]{40}\z/D', $app) === 1
        && ($scope['application_sha'] ?? null) === $app && ($receipt['application_sha'] ?? null) === $app,
        'registered_preparation_application_changed');
    maxEditNeed(($receipt['ok'] ?? null) === true && ($receipt['state'] ?? null) === 'read_only'
        && ($receipt['provider_writes'] ?? null) === 0 && ($receipt['db_writes'] ?? null) === 0
        && ($receipt['new_posts'] ?? null) === 0 && ($receipt['ad_clicks'] ?? null) === 0,
        'registered_preparation_not_read_only');

    $expected = $scope['rows'] ?? null;
    $observed = $receipt['pairs'] ?? null;
    maxEditNeed(is_array($expected) && array_is_list($expected) && count($expected) >= 1 && count($expected) <= 100
        && is_array($observed) && array_is_list($observed) && count($observed) === count($expected)
        && ($receipt['safe_targets'] ?? null) === count($expected)
        && ($receipt['exact_sources_reconfirmed'] ?? null) === count($expected),
        'registered_preparation_scope_changed');

    $ids = [];
    $mids = [];
    foreach ($observed as $index => $row) {
        $p = $row['plan'] ?? null;
        $planSha = $row['sha256'] ?? null;
        $checkpoint = $row['checkpoint_sha256'] ?? null;
        maxEditNeed(is_array($p) && ($p['kind'] ?? null) === 'registered_unbound_photo_promotion'
            && is_int($p['hotel'] ?? null) && $p['hotel'] > 0
            && is_string($p['source_url'] ?? null) && is_string($p['target_url'] ?? null)
            && is_string($p['target_mid'] ?? null) && $p['target_mid'] !== ''
            && is_string($planSha) && hash_equals(hash('sha256', maxEditJson($p)), $planSha)
            && is_string($checkpoint) && preg_match('/\A[a-f0-9]{64}\z/D', $checkpoint) === 1,
            'invalid_registered_preparation_plan');
        $hotel = $p['hotel'];
        $mid = $p['target_mid'];
        maxEditNeed($expected[$index] === [$hotel, 'max_' . $hotel, $p['source_url'], $mid, $p['target_url'], $planSha]
            && !isset($ids[$hotel]) && !isset($mids[$mid]),
            'registered_preparation_pair_changed');
        $ids[$hotel] = true;
        $mids[$mid] = true;
    }
    return ['state'=>'ready_read_only', 'hotels'=>array_keys($ids), 'application_sha'=>$app,
        'provider_writes'=>0, 'write_admission'=>false];
}

if (PHP_SAPI !== 'cli' || realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) !== __FILE__) {
    return;
}
if (($argv[1] ?? null) === '--correct-public-render-949') {
    require_once __DIR__ . '/batch_entry.php';
    require_once __DIR__ . '/public_render.php';
    exit(maxRenderMain($argv));
}
if (in_array($argv[1] ?? '', ['--batch-plan','--batch-check','--batch-prepare-check','--batch-apply'], true)) {
    require_once __DIR__ . '/batch_input.php';
    require_once __DIR__ . '/batch_entry.php';
    exit(maxBatchEntry($argv));
}
if (($argv[1] ?? null) === '--check-registered-preparation') {
    try {
        maxEditNeed(count($argv) === 7, 'exact_registered_preparation_arguments_required');
        [, , $receiptPath, $receiptSha, $scopePath, $scopeSha, $app] = $argv;
        $inputs = [];
        foreach ([$receiptPath, $scopePath] as $path) {
            maxEditNeed(is_file($path) && !is_link($path) && filesize($path) < 2000000, 'invalid_input');
            $bytes = file_get_contents($path);
            maxEditNeed(is_string($bytes), 'invalid_input');
            $inputs[] = $bytes;
        }
        echo maxEditJson(maxEditRegisteredPreparation($inputs[0], $receiptSha, $inputs[1], $scopeSha, $app)), "\n";
        exit(0);
    } catch (Throwable $e) {
        echo maxEditJson(['state'=>'stopped_before_edit','reason'=>'registered_preparation_refused',
            'provider_writes'=>0,'write_admission'=>false]), "\n";
        exit(2);
    }
}
exit(maxEditRun($argv));
