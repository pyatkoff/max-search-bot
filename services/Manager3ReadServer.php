<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3WorkspaceAssets.php';

/** The APP supplies the host and port. No request parameter or UI manifest selects PHP. */
final class Manager3ReadServer
{
    private const FILES = ['Manager3ReadHttp.php', 'Manager3ReadV1.php'];
    private const CORE = ['manager/manager3-read.php', 'services/Manager3ReadServer.php',
        'services/Manager3ReadPortV1.php', 'services/Manager3ReadApp.php',
        'services/Manager3ReadHttp.php', 'services/Manager3ReadV1.php'];

    private static function check(bool $ok): void
    {
        if (!$ok) throw new RuntimeException('manager3_server_unavailable');
    }

    private static function read(string $path, int $limit): string
    {
        $s = @lstat($path);
        self::check($s && ($s['mode'] & 0177777) === 0100400 && $s['nlink'] === 1 &&
            $s['size'] > 0 && $s['size'] <= $limit && realpath($path) === $path);
        $bytes = @file_get_contents($path, false, null, 0, $limit + 1);
        self::check(is_string($bytes) && strlen($bytes) === $s['size']);
        return $bytes;
    }

    public static function load(): string
    {
        $app = dirname(__DIR__);
        $private = dirname($app).'/max-search-bot-private-logs';
        $root = $private.'/manager3-server/releases';
        clearstatcache(true);
        if (!file_exists($private.'/manager3-server') && !is_link($private.'/manager3-server')) {
            require_once __DIR__.'/Manager3ReadHttp.php';
            return 'bundled';
        }
        return Manager3WorkspaceAssets::locked($private.'/manager3-ui-releases', static function() use ($app,$root): string {
            clearstatcache(true);
            self::check(realpath($root) === $root && is_dir($root));
            $link = $root.'/current';
            if (!is_link($link)) {
                self::check(!file_exists($link));
                require_once __DIR__.'/Manager3ReadHttp.php';
                return 'bundled';
            }
            $target = readlink($link);
            $version = basename($target);
            self::check($target === $root.'/'.$version && realpath($target) === $target &&
                preg_match('/\A[a-f0-9]{64}-[a-f0-9]{64}\z/D', $version) === 1);
            $wire = self::read($target.'/manifest.json',8192);
            $manifest = json_decode($wire,true,8,JSON_THROW_ON_ERROR);
            self::check(array_keys($manifest) === ['schema','base','core','assets'] &&
                $manifest['schema'] === 'anytour.manager3-server.v1' &&
                preg_match('/\A[a-f0-9]{40}\z/D', $manifest['base']) === 1 &&
                hash('sha256',$wire).'-'.hash('sha256',$manifest['base']) === $version &&
                json_encode($manifest,JSON_UNESCAPED_SLASHES) === $wire &&
                array_keys($manifest['core']) === self::CORE && array_keys($manifest['assets']) === self::FILES);
            foreach (self::CORE as $name) {
                self::check(hash_file('sha256',$app.'/'.$name) === $manifest['core'][$name]);
            }
            foreach (self::FILES as $name) {
                self::check(hash('sha256',self::read($target.'/'.$name,1048576)) === $manifest['assets'][$name]);
            }
            // Require only canonical immutable paths. Never include through the mutable link.
            require_once $target.'/Manager3ReadHttp.php';
            self::check(Manager3ReadV1::VERSION === Manager3ReadPortV1::VERSION);
            return $version;
        });
    }
}
