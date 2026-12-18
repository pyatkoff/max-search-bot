<?php
declare(strict_types=1);
// One request from the private supervisor over anonymous pipes. No APP
// bootstrap, HTTP listener, provisioning, signing or fallback authority.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
umask(0077);
ini_set('display_errors', '0');
ini_set('log_errors', '0');
try {
    $root = dirname(__DIR__).'/reader/state';
    if ($argc !== 2 || !in_array($argv[1], ['view','login','logout'], true)
        || ini_get('open_basedir') !== __DIR__.PATH_SEPARATOR.$root || ini_get('allow_url_fopen')
        || ini_get('display_errors') || ini_get('log_errors') || !extension_loaded('sodium')
        || (fstat(STDIN)['mode'] & 0170000) !== 0010000
        || (fstat(STDOUT)['mode'] & 0170000) !== 0010000) {
        exit(1);
    }
    require_once __DIR__.'/Sync.php';
    require_once __DIR__.'/Manager3ReadV1.php';
    $path = __DIR__.'/authorities.pub';
    $stat = lstat($path);
    if (!$stat || ($stat['mode'] & 0177777) !== 0100400 || $stat['nlink'] !== 1
        || $stat['size'] !== 64 || realpath($path) !== $path
        || $stat['uid'] !== fileowner(__DIR__)) {
        exit(1);
    }
    $file = fopen($path,'rb');
    $opened = fstat($file);
    if (!$opened || $stat['dev'] !== $opened['dev'] || $stat['ino'] !== $opened['ino']) exit(1);
    $keys = stream_get_contents($file,65);
    fclose($file);
    if (!is_string($keys) || strlen($keys) !== 64) exit(1);
    $sync = new Manager3Sync($root,substr($keys,0,32),substr($keys,32));
    $limit = match ($argv[1]) {
        'view' => 8388608 + 64, 'login' => 2048 + 64, 'logout' => 128,
    };
    $frame = stream_get_contents(STDIN,$limit+1);
    if (!is_string($frame) || strlen($frame) > $limit || !feof(STDIN)) exit(1);
    $result = "ok\n";
    if ($argv[1] === 'logout') {
        $sync->logout($frame);
    } elseif ($argv[1] === 'login') {
        $result = $sync->login(substr($frame,64),substr($frame,0,64))."\n";
    } else {
        $sync->apply(substr($frame,64),substr($frame,0,64));
    }
    if (fwrite(STDOUT,$result) !== strlen($result)) exit(1);
} catch (Throwable $ignored) {
    // A caller with no acknowledgement must not infer the result or replay.
    exit(1);
}
