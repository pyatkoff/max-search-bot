<?php
declare(strict_types=1);

/** Read-only immutable static releases; independent of Manager2 and CORE writers. */
final class Manager3WorkspaceAssets
{
    private const FILES = ['manager3.css','manager3.js'];
    private const STYLES = ['manager3.css','reader.css'];
    private const CORE = [
        'manager3/workspace.php', 'manager3/assets/manager3.js',
        'manager3/manager3-reader.mjs', 'manager3/manager3-session.mjs',
        'manager3/manager3-transport.mjs', 'manager3/manager3-inbox.mjs',
        'manager3/manager3-start.mjs',
    ];
    private const INTERFACE_FILES = ['manager3.css','reader.css','manager3.js','reader.js'];
    private const INTERFACE_CORE = [
        ...self::CORE, 'services/Manager3WorkspaceAssets.php', 'services/Manager3PreviewAccess.php',
        'manager3/assets/release.php', 'manager3/assets/manager3.css', 'manager3/manager3-inbox.css',
    ];
    private const MAX_BYTES = 1048576;
    private const LOCK_WAIT_NS = 100_000_000;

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
        clearstatcache(true, $path);
        if (realpath($root) !== $root || is_link($path) || !is_file($path)) {
            throw new RuntimeException('manager3_asset_lock_unavailable');
        }
        $lock = @fopen($path, 'rb');
        if (!$lock) throw new RuntimeException('manager3_asset_lock_unavailable');
        try {
            // Only retry contention, never a failed snapshot. Bound the wait per request.
            $deadline = hrtime(true) + self::LOCK_WAIT_NS;
            while (!flock($lock, LOCK_SH | LOCK_NB, $busy)) {
                if (!$busy) throw new RuntimeException('manager3_asset_lock_unavailable');
                usleep(2000);
                if (hrtime(true) >= $deadline) throw new RuntimeException('manager3_asset_busy');
            }
            self::checkLock($root, $lock);
            $value = $read();
            self::checkLock($root, $lock);
            return $value;
        } finally {
            fclose($lock);
        }
    }

    /** A waiter may have acquired an old inode after the named lock was replaced. */
    private static function checkLock(string $root, $lock): void
    {
        clearstatcache(true, $root);
        $named = @lstat($root.'/operation.lock');
        $opened = fstat($lock);
        if (realpath($root) !== $root || !$named || !$opened ||
            ($named['mode'] & 0170000) !== 0100000 || $named['nlink'] !== 1 ||
            $opened['dev'] !== $named['dev'] || $opened['ino'] !== $named['ino']) {
            throw new RuntimeException('manager3_asset_lock_unavailable');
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
        if (!is_array($manifest)) return null;
        $format = match ($manifest['schema'] ?? '') {
            'anytour.manager3-ui.v1' => [self::FILES, null],
            'anytour.manager3-ui.v2' => [self::STYLES, self::CORE],
            'anytour.manager3-ui.v3', 'anytour.manager3-ui.v4' => [self::INTERFACE_FILES, self::INTERFACE_CORE],
            default => null,
        };
        if ($format === null) return null;
        [$files, $core] = $format;
        $keys = $core !== null ? ['schema','base','core','assets'] : ['schema','base','assets'];
        if ($manifest['schema'] === 'anytour.manager3-ui.v4') {
            $keys[] = 'read';
            // This is a closed data contract, never a path or executable handler.
            if (($manifest['read'] ?? null) !== ['schema'=>'anytour.manager3-read.v1','transcript'=>'full']) return null;
        }
        if (array_keys($manifest) !== $keys ||
            !is_string($manifest['base']) || !preg_match('/\A[a-f0-9]{40}\z/D', $manifest['base']) ||
            !hash_equals($baseSha, hash('sha256', $manifest['base'])) ||
            !is_array($manifest['assets']) || array_keys($manifest['assets']) !== $files) return null;
        if ($core !== null && (!is_array($manifest['core']) || array_keys($manifest['core']) !== $core)) return null;
        // The v2/v3 builder emits canonical JSON. Reject duplicate or shadowed keys.
        if ($core !== null && json_encode($manifest,JSON_UNESCAPED_SLASHES) !== $raw) return null;
        foreach ($manifest['assets'] + ($manifest['core'] ?? []) as $sha) {
            if (!is_string($sha) || !preg_match('/\A[a-f0-9]{64}\z/D', $sha)) return null;
        }
        return $manifest;
    }

    private static function verified(string $root, string $version, string $file, array $manifest): ?string
    {
        if (!isset($manifest['assets'][$file])) return null;
        $bytes = self::readFile($root.'/'.$version.'/'.$file, self::MAX_BYTES);
        return $bytes !== null && hash_equals($manifest['assets'][$file], hash('sha256', $bytes)) ? $bytes : null;
    }

    private static function snapshot(string $app, bool $preview = false): ?array
    {
        $root = self::root($app);
        $pointer = $root.'/current';
        clearstatcache(true, $root);
        if (is_link($root)) throw new RuntimeException('manager3_asset_root_invalid');
        if (!file_exists($root)) return null;
        if (!is_dir($root) || realpath($root) !== $root) throw new RuntimeException('manager3_asset_root_invalid');
        return self::locked($root, static function() use ($root,$pointer,$app,$preview): ?array {
            // Once the registry exists, even the first bundled page must agree with the writer.
            clearstatcache(true, $pointer);
            if (!is_link($pointer) && !file_exists($pointer)) {
                return $preview ? ['version'=>null,'urls'=>self::completePreview($app, [])] : null;
            }
            $target = is_link($pointer) ? readlink($pointer) : false;
            $version = is_string($target) ? basename($target) : '';
            $manifest = $target === $root.'/'.$version ? self::manifest($root,$version) : null;
            if ($manifest === null) throw new RuntimeException('manager3_asset_manifest_invalid');
            foreach (array_keys($manifest['assets']) as $file) {
                if (self::verified($root,$version,$file,$manifest) === null) {
                    throw new RuntimeException('manager3_asset_digest_mismatch');
                }
            }
            $urls = [];
            foreach (array_keys($manifest['assets']) as $file) {
                $urls[$file] = self::href($app,$file,$version);
            }
            if (isset($manifest['core'])) {
                // Bind the page to the exact CORE used to build the package.
                $core = [];
                foreach ($manifest['core'] as $path=>$sha) {
                    $bytes = self::readFile($app.'/'.$path,self::MAX_BYTES);
                    if ($bytes === null || !hash_equals($sha,hash('sha256',$bytes))) {
                        throw new RuntimeException('manager3_incompatible_core');
                    }
                    $core[$path] = $bytes;
                }
                // A cooperating CORE writer must not replace the checked template
                // between verification and loading it for this request.
                if ($preview) require_once $app.'/manager3/workspace.php';
                if ($manifest['schema'] === 'anytour.manager3-ui.v2') {
                    foreach (['manager3.js','reader.js'] as $name) {
                        $urls[$name] = self::bundledHref($app,$name,$core);
                    }
                }
            }
            return ['version'=>$version,'urls'=>$preview ? self::completePreview($app, $urls) : $urls,
                'transcript'=>$manifest['read']['transcript'] ?? 'conditional'];
        });
    }

    /** Both profiles serve v1 clients. Only the unchanged-transcript shortcut varies. */
    public static function transcriptProfile(string $app): string
    {
        return self::snapshot($app)['transcript'] ?? 'conditional';
    }

    public static function active(string $app): ?string
    {
        return self::snapshot($app)['version'] ?? null;
    }

    /** Load the checked template and resolve one page from one pointer read. */
    public static function previewUrls(string $app): array
    {
        return self::snapshot($app,true)['urls'] ?? self::completePreview($app, []);
    }

    private static function completePreview(string $app, array $urls): array
    {
        if (!isset($urls['reader.css'])) require_once $app.'/manager3/workspace.php';
        foreach (['manager3.css','manager3.js','reader.css','reader.js'] as $name) {
            $urls[$name] ??= self::href($app,$name,null);
        }
        return $urls;
    }

    private static function url(string $file): string
    {
        return '/manager3/assets/release.php?asset='.$file.'&release=';
    }

    private static function bundled(string $app, string $file, ?array $core = null): ?string
    {
        if ($file === 'reader.css') return self::readFile($app.'/manager3/manager3-inbox.css',self::MAX_BYTES);
        if ($file === 'manager3.js' && $core !== null) return $core['manager3/assets/manager3.js'];
        if ($file !== 'reader.js') return self::readFile($app.'/manager3/assets/'.$file,self::MAX_BYTES);

        // These five source modules use only named imports within this fixed set.
        // Ship one module so a browser cannot reuse a nested import from an old CORE.
        $bytes = '';
        foreach (['reader','session','transport','inbox','start'] as $name) {
            $path = 'manager3/manager3-'.$name.'.mjs';
            $code = $core === null ? self::readFile($app.'/'.$path,self::MAX_BYTES) : $core[$path];
            if ($code === null) return null;
            $code = preg_replace("~^import \\{[a-zA-Z0-9, ]+\\} from '\\./manager3-(reader|session|inbox|transport)\\.mjs';$~m", '', $code);
            if ($code === null || preg_match('/^\s*import\b/m',$code)) return null;
            $bytes .= $code."\n";
        }
        $bytes .= "startManager3(document.getElementById('m3-inbox'));\n";
        return strlen($bytes) <= self::MAX_BYTES ? $bytes : null;
    }

    public static function href(string $app, string $file, ?string $version): string
    {
        if (!in_array($file,self::INTERFACE_FILES,true)) throw new InvalidArgumentException('invalid_manager3_asset');
        if ($version !== null) {
            if (!self::validVersion($version)) throw new InvalidArgumentException('invalid_manager3_release');
            return self::url($file).$version;
        }
        return self::bundledHref($app,$file,null);
    }

    private static function bundledHref(string $app, string $file, ?array $core): string
    {
        $bytes = self::bundled($app,$file,$core);
        if ($bytes === null) throw new RuntimeException('manager3_bundled_asset_unavailable');
        return self::url($file).'bundled&sha='.hash('sha256',$bytes);
    }

    public static function asset(string $app, string $version, string $file, string $sha = '', ?string &$profile = null): ?string
    {
        $profile = 'conditional';
        if (!in_array($file,self::INTERFACE_FILES,true)) return null;
        if ($version === 'bundled') {
            if (!preg_match('/\A[a-f0-9]{64}\z/D',$sha)) return null;
            $bytes = self::bundled($app,$file);
            return $bytes !== null && hash_equals($sha,hash('sha256',$bytes)) ? $bytes : null;
        }
        if (!self::validVersion($version) || $sha !== '') return null;
        $root = self::root($app);
        try {
            return self::locked($root,static function()use($root,$version,$file,&$profile):?string{
                $manifest = self::manifest($root,$version);
                $profile = $manifest['read']['transcript'] ?? 'conditional';
                return $manifest === null ? null : self::verified($root,$version,$file,$manifest);
            });
        } catch (Throwable $ignored) { return null; }
    }
}
