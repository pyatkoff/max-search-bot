<?php
declare(strict_types=1);

/** Strict finite HLS subset. No network, script, key, playlist or URI reaches FFmpeg. */
final class TouristVideoHls
{
    public const MANIFEST_BYTES = 65536;

    /** One lowest-bandwidth variant, or an ordered list of whole MPEG-TS segments. */
    public static function parse(string $data): string|array|null
    {
        if (strlen($data)>self::MANIFEST_BYTES || substr_count($data,"\n")>256) return null;
        $lines = preg_split('/\r?\n/',trim($data));
        if (array_shift($lines) !== '#EXTM3U') return null;
        $vod = end($lines) === '#EXT-X-ENDLIST';
        if ($vod) array_pop($lines);
        $parts = [];
        $duration = 0;
        $best = null;
        $rate = PHP_INT_MAX;
        $pending = null;
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '') continue;
            if ($pending !== null) {
                if ($line[0] === '#' || strlen($line)>8192 || preg_match('/[\x00-\x20\x7f\\\\#]/',$line)
                    || !str_ends_with(strtolower((string)parse_url($line,PHP_URL_PATH)), $vod ? '.ts' : '.m3u8')) return null;
                if ($vod) {
                    if (count($parts)>=12) return null;
                    $parts[] = $line;
                } elseif ($pending < $rate) {
                    $best = $line;
                    $rate = $pending;
                }
                $pending = null;
                continue;
            }
            if (preg_match('/^#EXT-X-(?:INDEPENDENT-SEGMENTS|VERSION:\d+)$/D',$line)) continue;
            if ($vod) {
                if (preg_match('/^#EXT-X-(?:PLAYLIST-TYPE:VOD|(?:TARGETDURATION|MEDIA-SEQUENCE):\d+|ALLOW-CACHE:(?:YES|NO))$/D',$line)) continue;
                if (!preg_match('/^#EXTINF:(\d{1,3})(?:\.(\d{1,6}))?,/',$line,$m)) return null;
                $pending = (int)$m[1]*1000000+(int)str_pad($m[2] ?? '',6,'0');
                if (!$pending || ($duration += $pending)>180000000) return null;
            } else {
                if (!str_starts_with($line,'#EXT-X-STREAM-INF:')
                    || preg_match('/\b(?:AUDIO|VIDEO|SUBTITLES|URI)\s*=/i',$line)
                    || !preg_match('/[:,]\s*BANDWIDTH=([1-9]\d{0,8})(?:,|$)/',$line,$m)) return null;
                $pending = (int)$m[1];
                // Audio-only fallback often has the smallest bandwidth. Skip explicitly split codecs.
                if (preg_match('/\bCODECS="([^"]*)"/',$line,$codecs)
                    && (!preg_match('/\b(?:avc1|avc3|hvc1|hev1|av01|vp09)\b/i',$codecs[1])
                        || !preg_match('/\b(?:mp4a|opus|ac-3|ec-3)\b/i',$codecs[1]))) $pending = PHP_INT_MAX;
            }
        }
        return $pending === null ? ($vod ? ($parts ?: null) : $best) : null;
    }

    /** Require complete, synchronized packets with no transport error or scrambling. */
    public static function whole(string $data): bool
    {
        $length = strlen($data);
        if ($length<564 || $length%188) return false;
        for ($i=0; $i<$length; $i+=188) {
            if ($data[$i] !== "\x47" || (ord($data[$i+1]) & 0x80) || (ord($data[$i+3]) & 0xc0)) return false;
        }
        return true;
    }
}
