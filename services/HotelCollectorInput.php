<?php
declare(strict_types=1);

/** Close the private input side of the existing collector release. */
final class HotelCollectorInput
{
    private const MAX_BYTES = 536870912;
    private const MAX_LEASE = 600;
    private const SOURCE = '/pending-source.json';
    private const APPROVED = '/approved-release.json';

    public static function submit(string $directory, array $fields, int $now): array
    {
        $keys = ['version', 'sha256', 'bytes', 'source_url'];
        if (count($fields) !== count($keys) || array_diff(array_keys($fields), $keys)
            || !self::validPin($fields) || !self::validUrl($fields['source_url'] ?? null)) {
            throw new InvalidArgumentException('invalid_collector_source');
        }
        $mask = umask(0077);
        try {
            $lockPath = $directory.'/delivery.lock';
            $lock = is_link($lockPath) ? false : @fopen($lockPath, 'c');
        } finally {
            umask($mask);
        }
        if (!is_resource($lock)) return ['ok' => false, 'state' => 'input_unavailable'];
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return ['ok' => false, 'state' => 'input_busy'];
            $approved = self::read($directory.self::APPROVED);
            $pending = self::read($directory.self::SOURCE);
            if (!self::compatible($approved, $fields) || !self::compatible($pending, $fields)) {
                return ['ok' => false, 'state' => 'input_conflict'];
            }
            if (self::samePin($approved, $fields) && is_file(self::asset($directory, $fields))) {
                return ['ok' => true, 'state' => 'source_staged'];
            }
            if (($pending['expires_at'] ?? 0) > $now) {
                $same = self::samePin($pending, $fields);
                return ['ok' => $same, 'state' => $same ? 'source_pending' : 'input_busy'];
            }
            $fields['expires_at'] = $now + self::MAX_LEASE;
            self::atomicJson($directory, self::SOURCE, $fields);
            return ['ok' => true, 'state' => 'source_pending'];
        } finally {
            fclose($lock);
        }
    }

    /** Called under the delivery lock. Return true when this tick handled intake. */
    public static function prepare(string $directory, int $now, ?Closure $openSource = null): bool
    {
        $request = self::read($directory.self::SOURCE);
        if ($request === null) return false;
        if (!self::validPin($request) || !self::validUrl($request['source_url'] ?? null)
            || !is_int($request['expires_at'] ?? null) || $request['expires_at'] <= $now
            || $request['expires_at'] > $now + self::MAX_LEASE
            || !self::compatible(self::read($directory.self::APPROVED), $request)) {
            unlink($directory.self::SOURCE);
            return false;
        }

        $asset = self::asset($directory, $request);
        if (is_file($asset)) {
            if (is_link($asset) || (fileperms($asset) & 0777) !== 0600 || filesize($asset) !== $request['bytes']
                || hash_file('sha256', $asset) !== $request['sha256']) {
                unlink($directory.self::SOURCE);
                return false;
            }
        } elseif (!self::download($directory, $asset, $request, $openSource ?? self::openSource(...))) {
            return false;
        }
        self::atomicJson($directory, self::APPROVED, ['schema' => 'hotel-collector-release-v1',
            'version' => $request['version'], 'sha256' => $request['sha256'], 'bytes' => $request['bytes']]);
        unlink($directory.self::SOURCE);
        return true;
    }

    public static function status(string $directory, int $now): ?array
    {
        $request = self::read($directory.self::SOURCE);
        if ($request === null || !self::validPin($request) || !is_int($request['expires_at'] ?? null)) return null;
        return ['state' => $request['expires_at'] > $now ? 'source_pending' : 'source_expired',
            'version' => $request['version'], 'sha256' => $request['sha256']];
    }

    private static function download(string $directory, string $asset, array $request, Closure $openSource): bool
    {
        if (is_link($asset)) return false;
        $source = $openSource($request['source_url']);
        if (!is_resource($source)) return false;
        $temp = tempnam($directory, 'source-');
        try {
            if ($temp === false || dirname($temp) !== $directory || !chmod($temp, 0600)) return false;
            $target = fopen($temp, 'wb');
            if (!is_resource($target)) return false;
            try {
                $hash = hash_init('sha256');
                $length = 0;
                $deadline = hrtime(true) + 85_000_000_000;
                while (!feof($source) && hrtime(true) < $deadline) {
                    $part = fread($source, min(1048576, $request['bytes'] - $length + 1));
                    if ($part === false || ($part === '' && !feof($source))) return false;
                    $length += strlen($part);
                    if ($length > $request['bytes'] || fwrite($target, $part) !== strlen($part)) return false;
                    hash_update($hash, $part);
                }
                if (!feof($source) || $length !== $request['bytes'] || hash_final($hash) !== $request['sha256']
                    || !fflush($target) || (function_exists('fsync') && !fsync($target))) return false;
            } finally {
                fclose($target);
            }
            return link($temp, $asset);
        } finally {
            fclose($source);
            if ($temp !== false && is_file($temp)) unlink($temp);
        }
    }

    /** Only the signed HTTPS storage host is eligible, with redirects disabled. */
    private static function openSource(string $url)
    {
        $context = stream_context_create([
            'http' => ['timeout' => 8, 'follow_location' => 0, 'max_redirects' => 0],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false],
        ]);
        $body = @fopen($url, 'rb', false, $context);
        if (!is_resource($body)) return null;
        $status = stream_get_meta_data($body)['wrapper_data'][0] ?? '';
        if (preg_match('/\AHTTP\/\d(?:\.\d)? 200(?: |\z)/D', $status) === 1) return $body;
        fclose($body);
        return null;
    }

    private static function validUrl(mixed $url): bool
    {
        return is_string($url) && strlen($url) <= 8192
            && preg_match('~\Ahttps://sdmntpr[a-z0-9]*\.oaiusercontent\.com/[a-zA-Z0-9_./%+:=-]+\?[\x21-\x7e]+\z~D', $url) === 1
            && !str_contains($url, '#') && !str_contains($url, '\\');
    }

    private static function validPin(array $value): bool
    {
        return is_int($value['version'] ?? null) && $value['version'] >= 1 && $value['version'] <= 999999999
            && is_int($value['bytes'] ?? null) && $value['bytes'] >= 1 && $value['bytes'] <= self::MAX_BYTES
            && is_string($value['sha256'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D', $value['sha256']) === 1;
    }

    private static function compatible(?array $current, array $request): bool
    {
        return $current === null || self::samePin($current, $request)
            || (self::validPin($current) && $current['version'] < $request['version']);
    }

    private static function samePin(?array $current, array $request): bool
    {
        return $current !== null && ($current['version'] ?? null) === $request['version']
            && ($current['sha256'] ?? null) === $request['sha256'] && ($current['bytes'] ?? null) === $request['bytes'];
    }

    private static function asset(string $directory, array $pin): string
    {
        return $directory.'/v'.$pin['version'].'-'.$pin['sha256'].'.json';
    }

    private static function read(string $path): ?array
    {
        clearstatcache(true, $path);
        if (is_link($path) || !is_file($path) || (fileperms($path) & 0777) !== 0600) return null;
        $raw = file_get_contents($path, false, null, 0, 16385);
        if (!is_string($raw) || strlen($raw) > 16384) return null;
        $data = json_decode($raw, true, 8);
        return is_array($data) ? $data : null;
    }

    private static function atomicJson(string $directory, string $name, array $contents): void
    {
        $temp = tempnam($directory, 'source-');
        if ($temp === false || dirname($temp) !== $directory) throw new RuntimeException('collector_input_unavailable');
        try {
            $bytes = json_encode($contents, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
            $handle = fopen($temp, 'wb');
            if (!is_resource($handle)) throw new RuntimeException('collector_input_unavailable');
            try {
                if (!chmod($temp, 0600) || fwrite($handle, $bytes) !== strlen($bytes) || !fflush($handle)
                    || (function_exists('fsync') && !fsync($handle))) throw new RuntimeException('collector_input_unavailable');
            } finally {
                fclose($handle);
            }
            if (!rename($temp, $directory.$name)) throw new RuntimeException('collector_input_unavailable');
        } finally {
            if (is_file($temp)) unlink($temp);
        }
    }
}
