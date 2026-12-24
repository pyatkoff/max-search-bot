<?php
declare(strict_types=1);
// One private request over pipes, or the supervised retention timer. No APP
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
    if ($argc !== 2 || !in_array($argv[1], ['view','login','logout','expire','retention'], true)
        || ini_get('open_basedir') !== __DIR__.PATH_SEPARATOR.$root || ini_get('allow_url_fopen')
        || ini_get('display_errors') || ini_get('log_errors') || !extension_loaded('sodium')
        || ($argv[1] !== 'retention' && ((fstat(STDIN)['mode'] & 0170000) !== 0010000
            || (fstat(STDOUT)['mode'] & 0170000) !== 0010000))) {
        exit(1);
    }
    require_once __DIR__.'/Sync.php';
    require_once __DIR__.'/Manager3ReadV1.php';
    $config = static function(string $name, int $limit): string {
        $path = __DIR__.'/'.$name;
        $stat = lstat($path);
        if (!$stat || ($stat['mode'] & 0177777) !== 0100400 || $stat['nlink'] !== 1
            || $stat['size'] > $limit || realpath($path) !== $path
            || $stat['uid'] !== fileowner(__DIR__)) exit(1);
        $file = fopen($path,'rb');
        $opened = fstat($file);
        if (!$opened || $stat['dev'] !== $opened['dev'] || $stat['ino'] !== $opened['ino']) exit(1);
        $wire = stream_get_contents($file,$limit+1);
        fclose($file);
        if (!is_string($wire) || strlen($wire) !== $stat['size']) exit(1);
        return $wire;
    };
    $raw = $config('pilot.json',128);
    $pilot = json_decode($raw,true,3,JSON_THROW_ON_ERROR);
    if (!is_array($pilot) || array_keys($pilot) !== ['actor','role','until']
        || json_encode($pilot,JSON_THROW_ON_ERROR) !== $raw
        || !is_int($pilot['actor']) || $pilot['actor'] < 1 || $pilot['actor'] > 9007199254740991
        || !in_array($pilot['role'],['manager','admin'],true)
        || !is_int($pilot['until']) || $pilot['until'] < 1 || $pilot['until'] > 9007199254740991) exit(1);
    if ($argv[1] === 'retention') {
        // No network, input, output or issuing keys. The supervisor must
        // report failures and restart this worker if the file lock was busy.
        while (true) {
            $last = time() >= $pilot['until'];
            Manager3Sync::expire($root,$pilot['actor'],$pilot['until']);
            if ($last) exit(0);
            sleep(5);
        }
    }
    if ($argv[1] === 'expire') {
        if (stream_get_contents(STDIN,1) !== '' || !feof(STDIN)) exit(1);
        Manager3Sync::expire($root,$pilot['actor'],$pilot['until']);
        exit(fwrite(STDOUT,"ok\n") === 3 ? 0 : 1);
    }
    $keys = $config('authorities.pub',64);
    if (strlen($keys) !== 64) exit(1);
    $sync = new Manager3Sync($root,substr($keys,0,32),substr($keys,32),$pilot);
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
