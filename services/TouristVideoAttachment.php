<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerDraftMaterialBudget.php';
require_once __DIR__.'/ManagerTelegramMediaService.php';
require_once __DIR__.'/ProjectMaxConnection.php';
require_once __DIR__.'/TouristVideoDecoder.php';
require_once __DIR__.'/../integrations/MaxInboundMediaDownloadAdapter.php';

/** Private native media references, never part of a provider prompt or response. */
final class TouristVideoAttachment
{
    /** Extract from an inbound message or its private recorded metadata. No I/O. */
    public static function find(array $incoming): array
    {
        if (!self::eligible($incoming)) return [];
        $channel = $incoming['platform'];
        $found = [];
        foreach ((array)($incoming['attachments'] ?? []) as $item) {
            if (!is_array($item) || ($item['provider'] ?? null) !== $channel || !empty($item['quoted_only'])
                || !empty($item['sticker']) || !self::isVideo($item)) continue;
            $file = ['provider'=>$channel, 'type'=>$item['type'], 'size'=>max(0,(int)($item['size'] ?? 0))];
            if ($channel === 'telegram') {
                $id = $item['telegram_file_id'] ?? '';
                if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,1024}\z/D', $id)) continue;
                $file['telegram_file_id'] = $id;
            } else {
                $file['token'] = self::identifier($item['token'] ?? '');
                $file['url'] = self::cdn($item['url'] ?? '');
                $file['message_id'] = self::identifier($incoming['message_id'] ?? '');
                $id = $file['token'] ?: $file['url'];
            }
            $found[$id] = $file;
        }
        return array_values($found);
    }

    /** Include hidden links and forwarded material, never older quoted replies or buttons. */
    public static function linkText(array $incoming): string
    {
        if (!self::eligible($incoming)) return '';
        $message = $incoming['raw']['message'] ?? [];
        $text = [$incoming['text'] ?? ''];
        $entities = [];
        if ($incoming['platform'] === 'telegram') {
            $entities = [$message['entities'] ?? [], $message['caption_entities'] ?? []];
        } else {
            $entities[] = $message['body']['markup'] ?? $message['markup'] ?? [];
            if (($incoming['linked_message']['type'] ?? '') === 'forward') {
                $link = $message['link'] ?? [];
                $nested = $link['message']['body'] ?? $link['message'] ?? $link['body'] ?? $link;
                $text[] = $nested['text'] ?? $incoming['linked_message']['text'] ?? '';
                $entities[] = $nested['markup'] ?? [];
            }
        }
        foreach ($entities as $list) foreach ((array)$list as $entity) {
            if (!is_array($entity) || !in_array($entity['type'] ?? null, ['text_link','link'], true)) continue;
            $text[] = $entity['url'] ?? '';
        }
        foreach ((array)($incoming['video_links'] ?? []) as $url) $text[] = $url;
        return implode("\n", array_unique(array_filter($text, static fn($s)=>is_string($s) && $s !== '')));
    }

    private static function eligible(array $incoming): bool
    {
        return ($incoming['project_key'] ?? 'anytour') === 'anytour' && empty($incoming['is_bot'])
            && ($incoming['type'] ?? 'message') === 'message'
            && in_array($incoming['platform'] ?? null, ['max','telegram'], true);
    }

    private static function isVideo(array $attachment): bool
    {
        if (($attachment['type'] ?? '') === 'video') return true;
        if (($attachment['type'] ?? '') !== 'file') return false;
        $mime = strtolower(trim(explode(';',(string)($attachment['mime_type'] ?? ''),2)[0]));
        return str_starts_with($mime, 'video/') || (in_array($mime, ['', 'application/octet-stream'], true)
            && preg_match('/\.(?:mp4|mov|m4v|webm|mkv)\z/iD', (string)($attachment['name'] ?? '')));
    }

    private static function identifier(mixed $value): string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-][A-Za-z0-9_.=-]{0,1023}\z/D', $value) ? $value : '';
    }

    private static function cdn(mixed $url): string
    {
        if (!is_string($url) || !MaxInboundMediaDownloadAdapter::safeHttpsUrl($url)) return '';
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && preg_match('~(?:^|\.)(?:max\.ru|maxcdn\.ru|mycdn\.me|okcdn\.ru|vkuser\.net|vkuser\.ru|userapi\.com|vk-cdn\.net)\z~iD', $host) ? $url : '';
    }

    /** No persisted media, token logging, HTTP redirects with auth or unbounded provider calls. */
    public static function fetch(array $descriptor, int $maxBytes, float $deadline, ?array $test = null): ?string
    {
        try {
            if (ProjectConfig::projectId() !== 'anytour' || ($test !== null && PHP_SAPI !== 'cli')
                || $maxBytes <= 0 || !is_finite($deadline) || $deadline <= microtime(true)
                || ($descriptor['size'] ?? 0) > $maxBytes || !in_array($descriptor['type'] ?? '', ['video','file'], true)) return null;
            $budget = new ManagerDraftMaterialBudget((int)floor(1000 * min(30, $deadline - microtime(true))));
            $data = match ($descriptor['provider'] ?? null) {
                'telegram'=>self::telegram($descriptor, $maxBytes, $budget, $test),
                'max'=>self::max($descriptor, $maxBytes, $deadline, $budget, $test),
                default=>null,
            };
            return $budget->remainingMilliseconds() > 0 && self::valid($data, $maxBytes) ? $data : null;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    private static function valid(?string $data, int $limit): bool
    {
        return $data !== null && strlen($data) <= $limit && TouristVideoDecoder::container($data) !== null;
    }

    private static function telegram(array $item, int $limit, ManagerDraftMaterialBudget $budget, ?array $test): ?string
    {
        $id = $item['telegram_file_id'] ?? '';
        if (!is_string($id) || !preg_match('/\A[A-Za-z0-9_-]{1,1024}\z/D', $id)) return null;
        // Rebuild the allowlisted descriptor, including no cross-project lookup capability.
        $file = ManagerTelegramMediaService::open(['telegram_file_id'=>$id], $test['telegram'] ?? null, $limit, 30, $budget);
        if (!is_resource($file['stream'] ?? null)) return null;
        try {
            $data = stream_get_contents($file['stream'], $limit + 1);
            return is_string($data) && strlen($data)===$file['size'] ? $data : null;
        } finally {
            fclose($file['stream']);
        }
    }

    private static function max(array $item, int $limit, float $deadline, ManagerDraftMaterialBudget $budget, ?array $test): ?string
    {
        $connection = ProjectMaxConnection::resolve('anytour');
        if (!$connection) return null;
        $video = $test['video'] ?? static fn($token)=>MaxInboundMediaDownloadAdapter::fetchVideo($token,$connection->token(),$connection->baseUrl(),$budget);
        $message = $test['message'] ?? static fn($mid)=>MaxInboundMediaDownloadAdapter::fetchMessage($mid,$connection->token(),$connection->baseUrl(),$budget);
        $download = $test['download'] ?? static function ($url,$max,$until) {
            require_once __DIR__.'/TouristVideoLinks.php';
            return TouristVideoLinks::download($url,$max,$until);
        };
        $tried = [];
        $read = static function ($value) use (&$tried,$download,$deadline,$budget,$limit): ?string {
            $url = self::cdn($value);
            if ($url === '' || isset($tried[$url]) || count($tried) >= 4 || !$budget->remainingMilliseconds()) return null;
            $tried[$url] = true;
            $data = $download($url,$limit,min($deadline, microtime(true) + $budget->remainingMilliseconds()/1000));
            return self::valid($data,$limit) ? $data : null;
        };
        if (($data = $read($item['url'] ?? '')) !== null) return $data;
        $token = self::identifier($item['token'] ?? '');
        if ($token === '' || !$budget->remainingMilliseconds()) return null;
        if ($item['type'] === 'video') {
            $details = $video($token);
            // Prefer a complete medium rendition. Posters, HLS manifests and playback pages are not video bytes.
            foreach (['mp4_480','mp4_720','mp4_360','mp4_240','mp4_1080','mp4_144','mp4'] as $quality) {
                $stream = $details['urls'][$quality] ?? null;
                if (($data = $read(is_array($stream) ? ($stream['url'] ?? '') : $stream)) !== null) return $data;
            }
            if (($data = $read($details['url'] ?? '')) !== null) return $data;
        }
        $mid = self::identifier($item['message_id'] ?? '');
        if ($mid === '' || !$budget->remainingMilliseconds()) return null;
        $fresh = $message($mid);
        if (!is_array($fresh) || ($fresh['body']['mid'] ?? $mid) !== $mid) return null;
        $linked = ($fresh['link']['type'] ?? null) === 'forward' ? ($fresh['link']['message'] ?? []) : [];
        foreach ([$fresh,$linked] as $source) {
            foreach ((array)($source['body']['attachments'] ?? $source['attachments'] ?? []) as $a) {
                if (($a['type'] ?? '') !== $item['type'] || ($a['payload']['token'] ?? '') !== $token) continue;
                if (($data = $read($a['payload']['url'] ?? '')) !== null) return $data;
            }
        }
        return null;
    }
}
