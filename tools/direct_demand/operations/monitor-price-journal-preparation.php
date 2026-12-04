<?php
declare(strict_types=1);

/**
 * A prepared journal is a local copy of the validated reader result. The
 * original journal remains authoritative. Its existing lock is held by every
 * caller, and any change to the original invalidates the prepared result.
 */
function monitor_hook_journal_generation($stream, string $path): ?string
{
    if (!is_resource($stream) || !is_executable('/usr/bin/stat')) {
        return null;
    }
    clearstatcache(true, $path);
    $named = lstat($path);
    $opened = fstat($stream);
    if (!is_array($named) || !is_array($opened) || is_link($path)
        || $named['dev'] !== $opened['dev'] || $named['ino'] !== $opened['ino']) {
        return null;
    }
    // GNU stat includes sub-second mtime and ctime, unlike PHP fstat().
    $cmd = ['/usr/bin/stat', '-L', '--printf=%d:%i:%s:%y:%z', '--', $path];
    $proc = proc_open($cmd, [0=>['file','/dev/null','r'],1=>['pipe','w'],2=>['file','/dev/null','a']],
        $pipes, null, ['LC_ALL'=>'C','TZ'=>'UTC']);
    if (!is_resource($proc)) {
        return null;
    }
    $generation = stream_get_contents($pipes[1], 256);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0 || !is_string($generation) || strlen($generation) >= 256) {
        return null;
    }
    $prefix = $opened['dev'].':'.$opened['ino'].':'.$opened['size'].':';
    if (!str_starts_with($generation, $prefix)
        || preg_match('/\.\d{9} \+0000:[0-9 -]+:\d{2}:\d{2}\.\d{9} \+0000\z/D', $generation) !== 1) {
        return null;
    }
    return $generation;
}

function monitor_hook_prepared_history($stream, string $path, string $bundleSha): ?array
{
    $generation = monitor_hook_journal_generation($stream, $path);
    if ($generation === null) {
        return null;
    }
    $cache = $path.'.prepared-v1.json';
    clearstatcache(true, $cache);
    if (!is_file($cache) || is_link($cache)) {
        return null;
    }
    $file = fopen($cache, 'rb');
    if (!is_resource($file)) {
        return null;
    }
    try {
        $opened = fstat($file);
        $named = lstat($cache);
        $journal = fstat($stream);
        if (!is_array($opened) || !is_array($named) || !is_array($journal)
            || $opened['ino'] !== $named['ino'] || $opened['dev'] !== $named['dev']
            || $opened['uid'] !== $journal['uid'] || ($opened['mode'] & 0777) !== 0600
            || $opened['size'] < 1 || $opened['size'] > 16000000) {
            return null;
        }
        try {
            $value = json_decode(stream_get_contents($file, 16000000), true, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException|TypeError) {
            return null;
        }
        if (!is_array($value) || ($value['schema'] ?? null) !== 1
            || ($value['bundle_sha256'] ?? null) !== $bundleSha
            || ($value['generation'] ?? null) !== $generation
            || ($value['history']['pin']['bytes'] ?? null) !== $journal['size']
            || !is_string($value['history']['pin']['sha256'] ?? null)
            || preg_match('/\A[a-f0-9]{64}\z/D', $value['history']['pin']['sha256']) !== 1
            || !array_key_exists('state', $value['history'])
            || !is_array($value['history']['attempted_runs'] ?? null)
            || !is_int($value['history']['trailing_blank_lines'] ?? null)
            || monitor_hook_journal_generation($stream, $path) !== $generation) {
            return null;
        }
        return $value['history'];
    } finally {
        fclose($file);
    }
}

function monitor_hook_prepare_history($stream, string $path, string $bundleSha): string
{
    if (monitor_hook_prepared_history($stream, $path, $bundleSha) !== null) {
        return 'current';
    }
    $generation = monitor_hook_journal_generation($stream, $path);
    if ($generation === null) {
        return 'unavailable';
    }
    $history = monitor_hook_read_history($stream);
    if (monitor_hook_journal_generation($stream, $path) !== $generation) {
        return 'changed';
    }
    $json = json_encode(['schema'=>1,'bundle_sha256'=>$bundleSha,'generation'=>$generation,'history'=>$history],
        JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_THROW_ON_ERROR);
    if (strlen($json) > 16000000) {
        return 'unavailable';
    }
    $temp = tempnam(dirname($path), '.price-history-');
    if ($temp === false || dirname($temp) !== dirname($path)) {
        if (is_string($temp)) unlink($temp);
        return 'unavailable';
    }
    try {
        if (!chmod($temp, 0600) || file_put_contents($temp, $json) !== strlen($json)
            || monitor_hook_journal_generation($stream, $path) !== $generation) {
            return 'changed';
        }
        return rename($temp, $path.'.prepared-v1.json') ? 'prepared' : 'unavailable';
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}
