<?php
declare(strict_types=1);

use function AnyTour\ExistingPostBatch\telegramMainBindingCheckArguments;
use function AnyTour\ExistingPostBatch\telegramMainRevisionCheckBytes;
use function AnyTour\ExistingPostBatch\telegramMainRevisionCheckPath;

require_once __DIR__.'/../tools/anytour_existing_post_batch.php';
require_once __DIR__.'/../tools/check_telegram_main_hotel_binding_inputs.php';

$count = 0;
$check = static function (bool $ok) use (&$count): void {
    if (!$ok) throw new RuntimeException('CLI check failed at assertion '.($count + 1));
    ++$count;
};
$rejects = static function (callable $operation, string $reason) use ($check): void {
    try { $operation(); } catch (RuntimeException $error) { $check($error->getMessage() === $reason); return; }
    $check(false);
};
$app = str_repeat('a', 40);
$plan = str_repeat('b', 64);
$catalogue = str_repeat('c', 64);
$proof = str_repeat('d', 64);
$flag = '--revision-evidence';
$reason = 'hotel_source_binding_check_arguments_invalid';
$args = [$app, $plan];
$check(telegramMainBindingCheckArguments($args) === [$app,$plan,null,null,null]);
$check(telegramMainBindingCheckArguments([...$args,$catalogue]) === [$app,$plan,$catalogue,null,null]);
$check(telegramMainBindingCheckArguments([...$args,$flag,'evidence',$proof]) === [$app,$plan,null,'evidence',$proof]);
$check(telegramMainBindingCheckArguments([...$args,$catalogue,$flag,'evidence',$proof]) === [$app,$plan,$catalogue,'evidence',$proof]);
foreach ([[$flag,'evidence'], [$flag,'evidence','bad'], ['--apply','dir',$proof], [$catalogue,$flag,'dir',$proof,'extra']] as $suffix) {
    $rejects(static fn()=>telegramMainBindingCheckArguments([...$args,...$suffix]), $reason);
}
$dir = sys_get_temp_dir().'/telegram-binding-cli-'.bin2hex(random_bytes(12));
mkdir($dir, 0700);
try {
    file_put_contents($dir.'/source', 'test');
    symlink($dir, $dir.'/linked');
    $check(telegramMainRevisionCheckBytes($dir.'/source', 4) === 'test');
    $rejects(static fn()=>telegramMainRevisionCheckBytes($dir.'/source', 3), 'hotel_source_binding_check_input_unavailable');
    $rejects(static fn()=>telegramMainRevisionCheckPath($dir.'/linked/source'), 'hotel_source_binding_check_path_invalid');
    $rejects(static fn()=>telegramMainRevisionCheckPath($dir.'/../etc/passwd'), 'hotel_source_binding_check_path_invalid');
    $rejects(static fn()=>telegramMainRevisionCheckPath('php://filter'), 'hotel_source_binding_check_path_invalid');
    $process = proc_open([PHP_BINARY, __DIR__.'/../tools/anytour_existing_post_batch.php',
        '--check-telegram-main-hotel-binding-packet',$app,$plan,'--apply',$dir,$proof],
        [['pipe','r'], ['pipe','w'], ['pipe','w']], $pipes);
    fclose($pipes[0]);
    $result = json_decode(stream_get_contents($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $check(proc_close($process) !== 0 && $result['ok'] === false && $result['mode'] === 'read_only'
        && $result['provider_write_attempts'] === 0 && $result['reason'] === $reason);
} finally {
    unlink($dir.'/linked');
    unlink($dir.'/source');
    rmdir($dir);
}
echo 'OK '.$count." revision CHECK CLI assertions\n";
