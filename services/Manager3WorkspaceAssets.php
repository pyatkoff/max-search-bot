<?php
declare(strict_types=1);

/** Read-only immutable static releases; independent of Manager2 and CORE writers. */
final class Manager3WorkspaceAssets
{
    private const FILES = ['manager3.css','manager3.js'];
    private const MAX_BYTES = 1048576;

    private static function root(string $app): string
    {
        return dirname($app).'/max-search-bot-private-logs/manager3-ui-releases';
    }

    private static function validVersion(string $version): bool
    {
        return preg_match('/\A[a-f0-9]{64}-[a-f0-9]{64}\z/D', $version) === 1;
    }

    private static function readFile(string $path, int $limit): ?string
    {
        if (is_link($path) || !is_file($path)) return null;
        $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
        return is_string($bytes) && strlen($bytes) > 0 && strlen($bytes) <= $limit ? $bytes : null;
    }

    /** Reader must never create a lock, directory, pointer or package. */
    private static function locked(string $root, callable $read)
    {
        $path = $root.'/operation.lock';
        if (realpath($root) !== $root || is_link($path) || !is_file($path)) {
            throw new RuntimeException('manager3_asset_lock_unavailable');
        }
        $lock = @fopen($path, 'rb');
        if (!$lock) throw new RuntimeException('manager3_asset_lock_unavailable');
        try {
            if (!flock($lock, LOCK_SH | LOCK_NB)) throw new RuntimeException('manager3_asset_busy');
            return $read();
        } finally {
            fclose($lock);
        }
    }

    private static function manifest(string $root, string $version): ?array
    {
        if (!self::validVersion($version)) return null;
        [$manifestSha,$baseSha] = explode('-', $version);
        $dir = $root.'/'.$version;
        if (realpath($dir) !== $dir) return null;
        $raw = self::readFile($dir.'/manifest.json', 8192);
        if ($raw === null || !hash_equals($manifestSha, hash('sha256', $raw))) return null;
        $manifest = json_decode($raw, true, 8);
        if (!is_array($manifest) || array_keys($manifest) !== ['schema','base','assets'] ||
            $manifest['schema'] !== 'anytour.manager3-ui.v1' ||
            !is_string($manifest['base']) || !preg_match('/\A[a-f0-9]{40}\z/D', $manifest['base']) ||
            !hash_equals($baseSha, hash('sha256', $manifest['base'])) ||
            !is_array($manifest['assets']) || array_keys($manifest['assets']) !== self::FILES) return null;
        foreach ($manifest['assets'] as $sha) {
            if (!is_string($sha) || !preg_match('/\A[a-f0-9]{64}\z/D', $sha)) return null;
        }
        return $manifest;
    }

    private static function verified(string $root, string $version, string $file, array $manifest): ?string
    {
        $bytes = self::readFile($root.'/'.$version.'/'.$file, self::MAX_BYTES);
        return $bytes !== null && hash_equals($manifest['assets'][$file], hash('sha256', $bytes)) ? $bytes : null;
    }

    public static function active(string $app): ?string
    {
        $root = self::root($app);
        $pointer = $root.'/current';
        clearstatcache(true, $pointer);
        if (is_link($root) || (file_exists($root) && realpath($root) !== $root)) {
            throw new RuntimeException('manager3_asset_root_invalid');
        }
        if (!is_link($pointer) && !file_exists($pointer)) return null;
        return self::locked($root, static function() use ($root,$pointer): string {
            clearstatcache(true, $pointer);
            $target = is_link($pointer) ? readlink($pointer) : false;
            $version = is_string($target) ? basename($target) : '';
            $manifest = $target === $root.'/'.$version ? self::manifest($root,$version) : null;
            if ($manifest === null) throw new RuntimeException('manager3_asset_manifest_invalid');
            foreach (self::FILES as $file) {
                if (self::verified($root,$version,$file,$manifest) === null) {
                    throw new RuntimeException('manager3_asset_digest_mismatch');
                }
            }
            return $version;
        });
    }

    public static function href(string $app, string $file, ?string $version): string
    {
        if (!in_array($file,self::FILES,true)) throw new InvalidArgumentException('invalid_manager3_asset');
        $url = '/manager3/assets/release.php?asset='.$file.'&release=';
        if ($version !== null) {
            if (!self::validVersion($version)) throw new InvalidArgumentException('invalid_manager3_release');
            return $url.$version;
        }
        $bytes = self::readFile($app.'/manager3/assets/'.$file,self::MAX_BYTES);
        if ($bytes === null) throw new RuntimeException('manager3_bundled_asset_unavailable');
        return $url.'bundled&sha='.hash('sha256',$bytes);
    }

    public static function asset(string $app, string $version, string $file, string $sha = ''): ?string
    {
        if (!in_array($file,self::FILES,true)) return null;
        if ($version === 'bundled') {
            if (!preg_match('/\A[a-f0-9]{64}\z/D',$sha)) return null;
            $bytes = self::readFile($app.'/manager3/assets/'.$file,self::MAX_BYTES);
            return $bytes !== null && hash_equals($sha,hash('sha256',$bytes)) ? $bytes : null;
        }
        if (!self::validVersion($version) || $sha !== '') return null;
        $root = self::root($app);
        try {
            return self::locked($root,static function()use($root,$version,$file):?string{
                $manifest = self::manifest($root,$version);
                return $manifest === null ? null : self::verified($root,$version,$file,$manifest);
            });
        } catch (Throwable $ignored) { return null; }
    }
}
