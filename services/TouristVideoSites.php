<?php
declare(strict_types=1);

/** Pure extraction from a bounded, public video page. The caller validates and pins every download. */
final class TouristVideoSites
{
    private const CDN = [
        'youtube'=>['googlevideo.com'],
        'vk'=>['vk.com','vk.ru','vkvideo.ru','vkvideo.com','vkuservideo.net','vk-cdn.net','vkuser.net','mycdn.me','okcdn.ru'],
        'instagram'=>['cdninstagram.com','fbcdn.net'],
        'tiktok'=>['tiktok.com','tiktokcdn.com','tiktokcdn-us.com','tiktokcdn-eu.com','tiktokv.com','byteoversea.com'],
        'rutube'=>['rutube.ru','rtbcdn.ru','rutube.cdnvideo.ru','rutube.ngenix.net'],
    ];

    public static function extract(string $finalUrl, string $html, int $maxBytes, bool &$conflict = false): ?string
    {
        $conflict = false;
        if ($maxBytes < 1 || strlen($html) > 2097152 || !($identity = self::identity($finalUrl))) return null;
        [$site, $id] = $identity;
        if (!isset(self::CDN[$site])) return null;
        $source = null;
        $offset = 0;
        $remaining = 24000;
        for ($count = 0; $count < 512 && ($start = stripos($html,'<script', $offset)) !== false; ++$count) {
            $open = strpos($html,'>', $start);
            if ($open === false || ($end = stripos($html,'</script>', $open)) === false) break;
            $offset = $end + 9;
            if ($open - $start > 1024 || !preg_match('/\A<script(?:\s|>)/i', substr($html,$start,8))) continue;
            $script = trim(substr($html,$open + 1,$end - $open - 1));
            $data = self::playerData($script);
            if (!$data) continue;
            foreach (self::objects($data, $remaining) as $object) {
                if (self::conflicts($object, $site, $id)) {
                    $conflict = true;
                    return null;
                }
                if ($source !== null) continue;
                foreach (self::candidates($object, $site, $id, $maxBytes) as $url) {
                    if (!is_string($url) || !self::hostMatches($url, self::CDN[$site])) continue;
                    if (preg_match('/\.(?:mpd|m4s|ts|m4a|mp3|aac)$/i', (string)parse_url($url,PHP_URL_PATH))) continue;
                    $source = $url;
                    break;
                }
            }
            if ($remaining <= 0) {
                $conflict = true;
                return null;
            }
        }
        return $source;
    }

    private static function hostMatches(string $url, array $domains): bool
    {
        if (strlen($url) > 8192 || preg_match('/[\x00-\x20\x7f\\\\]/', $url)) return false;
        $parts = parse_url($url);
        if (($parts['scheme'] ?? '') !== 'https' || ($parts['port'] ?? 443) !== 443
            || isset($parts['user']) || isset($parts['pass'])) return false;
        $host = strtolower($parts['host'] ?? '');
        if (!preg_match('/\A[a-z0-9.-]+\z/D', $host)) return false;
        foreach ($domains as $domain) if ($host === $domain || str_ends_with($host, '.'.$domain)) return true;
        return false;
    }

    /** Provider plus stable ID. A short redirect such as vm.tiktok.com has no ID until resolved. */
    public static function identity(string $url): ?array
    {
        if (strlen($url) > 8192) return null;
        $path = (string)parse_url($url,PHP_URL_PATH);
        $query = (string)parse_url($url,PHP_URL_QUERY);
        if (self::hostMatches($url,['youtube.com','youtube-nocookie.com']) && (
            preg_match('~\A/(?:shorts|embed|live)/([\w-]{1,64})/?\z~D', $path, $m)
            || ($path === '/watch' && preg_match('~(?:^|&)v=([\w-]{1,64})(?:&|$)~D', $query, $m)))) return ['youtube',$m[1]];
        if (self::hostMatches($url,['youtu.be']) && preg_match('~\A/([\w-]{1,64})/?\z~D', $path, $m)) return ['youtube',$m[1]];
        if (self::hostMatches($url,['vk.com','vk.ru','vkvideo.ru','vkvideo.com'])) {
            if (preg_match('~\A/(?:video|clip)(-?\d+_\d+)/?\z~D', $path, $m)
                || preg_match('~(?:^|&)z=(?:video|clip)(-?\d+_\d+)(?:/|%2[fF]|&|$)~D', $query, $m)) return ['vk',$m[1]];
            if ($path === '/video_ext.php' && preg_match('~(?:^|&)id=(\d+)(?:&|$)~D', $query, $m)
                && preg_match('~(?:^|&)oid=(-?\d+)(?:&|$)~D', $query, $owner)) return ['vk',$owner[1].'_'.$m[1]];
        }
        if (self::hostMatches($url,['instagram.com']) && preg_match('~\A/(?:reels?|p|tv)/([\w-]{3,48})/?\z~D', $path, $m)) return ['instagram',$m[1]];
        if (self::hostMatches($url,['tiktok.com']) && preg_match('~\A/(?:@[^/]+/video|v)/(\d{1,24})(?:\.html|/)?\z~D', $path, $m)) return ['tiktok',$m[1]];
        if (self::hostMatches($url,['rutube.ru']) && preg_match('~\A/(?:video|shorts|play/embed)/([\w-]{1,64})/?\z~D', $path, $m)) return ['rutube',$m[1]];
        if (self::hostMatches($url,['vimeo.com']) && preg_match('~\A/(?:video/)?(\d+)(?:/[\w-]*)?\z~D', $path, $m)) return ['vimeo',$m[1]];
        if (self::hostMatches($url,['dzen.ru']) && preg_match('~\A/(?:video/watch|shorts)/([\w-]+)/?\z~D', $path, $m)) return ['dzen',$m[1]];
        if (self::hostMatches($url,['ok.ru']) && preg_match('~\A/video(?:embed)?/(\d+)/?\z~D', $path, $m)) return ['ok',$m[1]];
        if (self::hostMatches($url,['telesco.pe','t.me']) && preg_match('~\A/(?:s/)?([a-zA-Z][a-zA-Z0-9_]{3,31})/([1-9]\d{0,14})/?\z~D', $path, $m)
            && self::publicPost($m[1],$query)) return ['telegram',strtolower($m[1]).'/'.$m[2]];
        if (self::hostMatches($url,['max.ru']) && preg_match('~\A/([a-zA-Z][a-zA-Z0-9_]{3,63})/([\w-]{10,40})/?\z~D',$path,$m)
            && self::publicPost($m[1],$query)) return ['max',$m[1].'/'.$m[2]];
        return null;
    }

    /** Service routes and bot apps can have exactly the same shape as a public post. */
    private static function publicPost(string $channel, string $query): bool
    {
        $channel = strtolower($channel);
        if (str_ends_with($channel,'bot') || in_array($channel,[
            'join','joinchat','invite','login','auth','share','resolve','proxy','socks','boost','contact',
            'addstickers','addemoji','addtheme','addlist','setlanguage','confirmphone','giftcode','invoice',
        ],true)) return false;
        // Only presentation and attribution options may be stripped without changing the target.
        foreach (explode('&',$query) as $option) {
            if ($option === '') continue;
            $key = explode('=',$option,2)[0];
            if (!preg_match('/\A(?:single|embed|mode|t|ref|utm_[a-z0-9_]+)\z/iD',$key)) return false;
        }
        return true;
    }

    /** A player can describe another clip even if the page includes a single video element. */
    private static function conflicts(array $data, string $site, string $id): bool
    {
        $actual = match ($site) {
            'youtube'=>$data['videoDetails']['videoId'] ?? null,
            'instagram'=>$data['xdt_shortcode_media']['shortcode'] ?? $data['shortcode_media']['shortcode'] ?? null,
            'tiktok'=>$data['itemStruct']['id'] ?? null,
            'rutube'=>isset($data['video_balancer']) ? ($data['video_id'] ?? $data['id'] ?? null) : null,
            default=>null,
        };
        if ($site === 'vk' && is_array($data['params'][0] ?? null)) {
            $player = $data['params'][0];
            $owner = self::key($player['oid'] ?? $player['owner_id'] ?? null);
            $video = self::key($player['vid'] ?? $player['id'] ?? null);
            if ($owner !== '' && $video !== '') $actual = $owner.'_'.$video;
        }
        return $actual !== null && self::key($actual) !== $id;
    }

    /** Accept JSON and known initial player assignments only. Never run site scripts. */
    private static function playerData(string $script): ?array
    {
        if (!in_array($script[0] ?? '', ['{','['], true)) {
            if (!preg_match('~(?:^|[;\n])\s*(?:(?:var|let|const)\s+|window\.)?(?:ytInitialPlayerResponse|window\[["\x27]ytInitialPlayerResponse["\x27]\]|playerParams|_sharedData|__INITIAL_STATE__)\s*=\s*~',
                $script, $match, PREG_OFFSET_CAPTURE)) return null;
            $script = substr($script,$match[0][1] + strlen($match[0][0]));
            $script = preg_split('~(?<=[}\]])\s*;~', $script, 2)[0] ?? '';
        }
        // Avoid expanding a small but extremely dense response into millions of PHP arrays.
        if (strcspn($script,'[{') !== 0 || substr_count($script, ',') + substr_count($script, '[')
            + substr_count($script, '{') > 80000) return null;
        $data = json_decode(rtrim($script," \r\n\t;"),true,64,JSON_BIGINT_AS_STRING);
        return is_array($data) ? $data : null;
    }

    private static function objects(array $data, int &$remaining): Generator
    {
        if (--$remaining < 0) return;
        if (!array_is_list($data)) yield $data;
        foreach ($data as $child) {
            if ($remaining <= 0) break;
            if (is_array($child)) yield from self::objects($child, $remaining);
        }
    }

    private static function key(mixed $value): string
    {
        return is_int($value) || is_string($value) ? (string)$value : '';
    }

    /** Bind to the requested media, never a recommended clip, image or adaptive video-only track. */
    private static function candidates(array $data, string $site, string $id, int $maxBytes): Generator
    {
        if ($site === 'youtube' && ($data['videoDetails']['videoId'] ?? null) === $id
            && ($data['playabilityStatus']['status'] ?? 'OK') === 'OK' && empty($data['videoDetails']['isLive'])) {
            foreach (array_slice((array)($data['streamingData']['formats'] ?? []),0,24) as $format) {
                if (!is_array($format) || isset($format['signatureCipher']) || isset($format['cipher']) || !empty($format['drmFamilies'])) continue;
                $mime = self::key($format['mimeType'] ?? null);
                if (!preg_match('~^video/(?:mp4|webm)\b~i', $mime) || (!preg_match('/\b(?:mp4a|opus|vorbis)\b/i',$mime)
                    && empty($format['audioQuality']) && empty($format['audioChannels']))) continue;
                $length = self::key($format['contentLength'] ?? null);
                if ($length !== '' && (!ctype_digit($length) || (int)$length > $maxBytes)) continue;
                yield $format['url'] ?? null;
            }
            yield $data['streamingData']['hlsManifestUrl'] ?? null;
        }
        if ($site === 'vk' && self::key($data['oid'] ?? $data['owner_id'] ?? null).'_'.self::key($data['vid'] ?? $data['id'] ?? null) === $id) {
            foreach ([480,360,240,720,144,1080] as $height) yield $data['url'.$height] ?? null;
            yield $data['hls'] ?? null;
        }
        if ($site === 'instagram' && ($data['shortcode'] ?? $data['code'] ?? null) === $id) {
            yield $data['video_url'] ?? null;
            foreach (array_slice((array)($data['video_versions'] ?? []),0,8) as $version) yield $version['url'] ?? null;
        }
        if ($site === 'tiktok' && self::key($data['id'] ?? null) === $id) {
            $address = $data['video']['playAddr'] ?? null;
            if (is_string($address)) yield $address;
            else yield from array_slice((array)($address['UrlList'] ?? []),0,8);
        }
        if ($site === 'rutube' && ($data['video_id'] ?? $data['id'] ?? null) === $id) {
            yield $data['video_balancer']['mp4'] ?? null;
            yield $data['video_url'] ?? null;
            yield $data['video_balancer']['m3u8'] ?? null;
        }
        if (($data['@type'] ?? null) === 'VideoObject' && is_string($data['url'] ?? null)
            && self::identity($data['url']) === [$site,$id]) yield $data['contentUrl'] ?? null;
    }
}
