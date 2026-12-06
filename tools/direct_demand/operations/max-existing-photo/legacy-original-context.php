<?php
declare(strict_types=1);

function existingContextOriginalFormTvid(string $html): ?int
{
    $document = new DOMDocument();
    if ($html === '' || strlen($html) > 1500000
        || !$document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
        return null;
    }
    $selected = [];
    foreach ($document->getElementsByTagName('input') as $input) {
        $value = $input->getAttribute('value');
        if ($input->getAttribute('type') === 'checkbox' && $input->getAttribute('name') === 'hotel'
            && $input->hasAttribute('checked') && preg_match('/\A[1-9][0-9]{0,8}\z/D', $value) === 1
            && $input->getAttribute('id') === 'hotel' . $value) {
            $selected[] = (int)$value;
        }
    }

    return count($selected) === 1 ? $selected[0] : null;
}

function existingContextVerifyOriginalForm(array $plan): void
{
    $url = $plan['original_form_url'];
    maxEditNeed(preg_match('~\Ahttps://anytour\.online/poisk-turov-tg/[a-z0-9]{6,24}/\z~D', $url) === 1,
        'unapproved_original_form_url');
    $handle = curl_init($url);
    maxEditNeed($handle !== false, 'original_form_unavailable');
    $html = '';
    try {
        curl_setopt_array($handle, [
            CURLOPT_CONNECTTIMEOUT=>4, CURLOPT_TIMEOUT=>10, CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS, CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_USERAGENT=>'AnyTour existing MAX publication check',
            CURLOPT_WRITEFUNCTION=>static function ($handle, string $chunk) use (&$html): int {
                if (strlen($html) + strlen($chunk) > 1500000) {
                    return 0;
                }
                $html .= $chunk;
                return strlen($chunk);
            },
        ]);
        maxEditNeed(curl_exec($handle) !== false && curl_getinfo($handle, CURLINFO_RESPONSE_CODE) === 200,
            'original_form_unavailable');
    } finally {
        curl_close($handle);
    }
    maxEditNeed(existingContextOriginalFormTvid($html) === $plan['hotel_id'], 'original_form_hotel_unconfirmed');
}

function existingContextLegacyRouteAbsent(array $plan, array $route): bool
{
    return ($route['offer_id'] ?? '') === 'max_' . $plan['hotel_id']
        && ($route['source_url'] ?? '') === $plan['source_url']
        && ($route['target_url'] ?? '') === $plan['target_url']
        && ($route['target_mid'] ?? '') === $plan['target_mid']
        && ($route['feed_status'] ?? null) === ['hotel-posts-max.xml'=>'absent','hotel-posts-all.xml'=>'absent']
        && ($route['static_matches'] ?? null) === [] && ($route['route_history'] ?? null) === []
        && ($route['current_by_region'] ?? null) === []
        && array_key_exists('canonical_origin', $route) && $route['canonical_origin'] === null;
}

function existingContextLegacySourceUnmapped(array $plan, array $map): bool
{
    foreach ($map as $source => $binding) {
        if ((int)$source === $plan['source_publication'] || (int)($binding['hotel_id'] ?? 0) === $plan['hotel_id']
            || in_array($binding['post_url'] ?? null, [$plan['source_url'], $plan['target_url']], true)) {
            return false;
        }
    }
    return true;
}

function existingContextVerifyLegacySource(PDO $pdo, ChannelPostRegistryService $registry,
    array $plan, array $source, array $live, array $targetLive, string $targetFingerprint): void
{
    $current = existingContextLatest($pdo, $plan['source_publication']);
    $url = ChannelPostButtonTransport::buttonUrl($source);
    $label = ChannelPostButtonTransport::buttonLabel($source);
    $channel = $registry->channel(MAX_PROJECT, 'max', MAX_BOT, HOTEL_MAX);
    $botUrl = (string)($channel['bot_url'] ?? '');
    $resolved = ChannelPostEntryService::resolve('max', (string)$source['start_payload'], $registry);
    $native = $live['snapshot'];
    $stored = $source['snapshot'];
    $header = preg_split('/\R/u', trim((string)$native['text']), 2)[0] ?? '';
    $sourceHash = ChannelPostIncomingAdapter::contentFingerprint($native, $url, $botUrl);
    maxEditNeed($url !== '' && $label !== '' && $botUrl !== ''
        && ChannelPostIncomingAdapter::containsOnlyButton($native, $url, $label)
        && (int)$current['id'] === $plan['source_version']
        && (int)($resolved['version_id'] ?? 0) === $plan['source_version']
        && ($resolved['message_id'] ?? '') === $plan['source_mid']
        && $sourceHash === $plan['source_hash'] && ($source['content_hash'] ?? '') === $sourceHash
        && $targetFingerprint === $plan['target_hash'] && $header === $plan['source_title']
        && ($native['text'] ?? null) === ($stored['text'] ?? null)
        && ($native['markup'] ?? []) === ($stored['markup'] ?? [])
        && ($live['message']['timestamp'] ?? null) === ($stored['raw_body']['timestamp'] ?? null)
        && in_array($plan['original_form_url'], array_column($targetLive['snapshot']['markup'] ?? [], 'url'), true),
        'legacy_source_or_original_form_changed');
}
