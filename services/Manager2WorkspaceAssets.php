<?php
declare(strict_types=1);

/** Immutable, exclusively static releases of the Manager2 presentation. */
final class Manager2WorkspaceAssets
{
    private const FILES = ['admin.css', 'manager2.css', 'manager2.js', 'reply-editor.js', 'request-profile-panel.js'];

    public static function active(string $app): ?string
    {
        $root = self::root($app);
        $pointer = $root.'/current';
        clearstatcache(true, $pointer);
        if (!is_link($pointer)) return null;
        $target = readlink($pointer);
        if (!is_string($target)) return null;
        $version = basename($target);
        return $target === $root.'/'.$version && self::manifest($app, $version) !== null ? $version : null;
    }

    public static function href(string $app, string $file, ?string $version): string
    {
        if (!in_array($file, self::FILES, true)) throw new InvalidArgumentException('invalid_manager2_asset');
        $cache = filemtime($app.'/manager2/assets/'.$file) ?: 1;
        if ($version !== null) return '/manager2/assets/release.php?release='.$version.'&asset='.$file.'&v='.$cache;
        return '/manager2/assets/'.$file.'?v='.$cache;
    }

    public static function asset(string $app, string $version, string $file): ?string
    {
        if (!in_array($file, self::FILES, true)) return null;
        $manifest = self::manifest($app, $version);
        if ($manifest === null) return null;
        $target = self::root($app).'/'.$version.'/'.$file;
        if (is_link($target) || !is_file($target)) return null;
        $data = @file_get_contents($target, false, null, 0, 1048577);
        return is_string($data) && strlen($data) <= 1048576 &&
            hash_equals($manifest['assets'][$file], hash('sha256', $data)) ? $data : null;
    }

    private static function root(string $app): string
    {
        return dirname($app).'/max-search-bot-private-logs/manager2-ui-releases';
    }

    private static function manifest(string $app, string $version): ?array
    {
        if (preg_match('/\A([a-f0-9]{64})-([a-f0-9]{64})\z/D', $version, $parts) !== 1) return null;
        $root = self::root($app);
        $directory = $root.'/'.$version;
        $file = $directory.'/manifest.json';
        if (realpath($root) !== $root || realpath($directory) !== $directory ||
            is_link($file) || !is_file($file)) return null;
        $data = @file_get_contents($file, false, null, 0, 8193);
        if (!is_string($data) || strlen($data) > 8192 || !hash_equals($parts[1], hash('sha256', $data))) return null;
        $manifest = json_decode($data, true, 8);
        if (($manifest['schema'] ?? null) !== 'anytour.manager2-ui.v1' ||
            !is_string($manifest['base'] ?? null) ||
            preg_match('/\A[a-f0-9]{40}\z/D', $manifest['base']) !== 1 ||
            !hash_equals($parts[2], hash('sha256', $manifest['base'])) ||
            !is_array($manifest['assets'] ?? null) ||
            array_keys($manifest['assets']) !== self::FILES) return null;
        foreach ($manifest['assets'] as $hash) {
            if (!is_string($hash) || preg_match('/\A[a-f0-9]{64}\z/D', $hash) !== 1) return null;
        }
        return $manifest;
    }
}
