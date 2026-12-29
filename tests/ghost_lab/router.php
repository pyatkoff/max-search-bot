<?php
declare(strict_types=1);

use GhostLab\DraftRouter;

if (PHP_SAPI !== 'cli') exit(1);
require_once __DIR__.'/../../tools/ghost_lab/DraftRouter.php';

$checks = 0;
$checkRouter = static function (bool $ok, string $test) use (&$checks): void
{
    if (!$ok) throw new RuntimeException($test);
    ++$checks;
};

$packet = [
    'ok'=>true, 'revision'=>'revision_a', 'preflight'=>null, 'instructions'=>'Только черновик',
    'context'=>['as_of_message_id'=>2, 'messages'=>[
        ['id'=>1, 'sender_type'=>'manager', 'text'=>'Рассмотреть 10 ночей при таком бюджете?'],
        ['id'=>2, 'sender_type'=>'customer', 'text'=>'Да'],
    ]],
    'image_inputs'=>[], 'human_manager_reply'=>'never expose this to a provider',
];
$draft = ['should_draft'=>true, 'next_action'=>'clarify', 'draft'=>'Какие даты вам удобны?'];
$stop = ['should_draft'=>false, 'next_action'=>'no_contact', 'draft'=>null];
$empty = ['should_draft'=>false, 'next_action'=>'check_offer', 'draft'=>null];
$busy = ['_error'=>'provider_unavailable'];
$now = 100;
$alive = true;
$clock = static function () use (&$now): int { return $now; };
$current = static function ($rev, $id) use (&$alive): bool { return $alive && $rev === 'revision_a' && $id === 2; };
// The fixture only exercises dispatch. Production callers must validate the full proposal against the snapshot.
$validate = static fn(array $p, array $ctx): bool => in_array($p, [$draft, $stop, $empty], true)
    && $ctx === $packet['context'];
$run = static fn(callable $send, string $primary='sol', bool $fallback=false, ?array $quick=null, array $in=[]) =>
    DraftRouter::run($in+$packet, $send, $validate, $current, 200, $primary, $fallback, $quick, $clock);
$seen = [];
$answered=$packet['context'];
$answered['messages'][1]['sender_type']='manager';
try {
    $run(fn()=>throw new RuntimeException('unexpected call'), 'sol', false, null, ['context'=>$answered]);
    $checkRouter(false,'must reject already answered input');
} catch (InvalidArgumentException $expected) {
    $checkRouter($expected->getMessage()==='unexpected replay tail', 'customer tail required');
}
$send = static function ($name, $payload, $ms, $cancel) use (&$seen, $draft, $busy, &$now) {
    $seen[] = [$name, $payload, $ms, $cancel()];
    $now += 10;
    return $name === 'basalt' ? $busy : $draft;
};
$r = $run($send);
$checkRouter($r['source']==='sol' && $r['status']==='ready' && count($seen)===1, 'Да needs context');
$checkRouter($seen[0][1] === array_intersect_key($packet, array_flip(['instructions','context','image_inputs']))
    && !$seen[0][3], 'only model inputs');
$b = $run($send, 'basalt');
$checkRouter($b['source']===null && $b['status']==='provider_unavailable' && count($seen)===2, 'isolated arm');
$f = $run($send, 'basalt', true);
$checkRouter($f['source']==='sol' && array_column($f['attempts'],'provider')===['basalt','sol']
    && array_column($f['attempts'],'status')===['provider_unavailable','ready'], 'explicit fallback attribution');
$checkRouter($seen[2][2]===40 && $seen[3][2]===70 && $seen[2][1]===$seen[3][1]
    && $r['input_sha256']===$b['input_sha256'] && $f['input_sha256']===$r['input_sha256'], 'shared input and budget');

$local = ['immediate'=>true,'proposal'=>$draft];
$p = $run($send, 'basalt', true, $local, ['preflight'=>$stop]);
$checkRouter($p['status']==='no_draft' && $p['source']==='preflight' && count($seen)===4, 'preflight stop');
$p = $run($send, 'basalt', true, $local);
$checkRouter($p['source']==='quick' && $p['attempts']===[] && count($seen)===4, 'immediate local');
$p = $run($send, 'basalt', true, null, ['preflight'=>['should_draft'=>true]]);
$checkRouter($p['status']==='invalid' && count($seen)===4, 'invalid preflight');
foreach ([$stop, $empty] as $choice) {
    $p = $run(fn()=>$choice, 'basalt', true, ['immediate'=>false,'proposal'=>$draft]);
    $checkRouter($p['status']==='no_draft' && $p['proposal']===$choice && count($p['attempts'])===1, 'valid no draft');
}
$p = $run(fn()=>['draft'=>'Цена гарантирована'], 'basalt', true);
$checkRouter($p['status']==='invalid' && $p['proposal']===null && count($p['attempts'])===1, 'invalid is not outage');
$p = $run(fn()=>throw new RuntimeException('private'), 'basalt', true);
$checkRouter($p['status']==='unknown' && count($p['attempts'])===1 && !str_contains(json_encode($p),'private'), 'no retry on unknown');
$p = $run($send, 'basalt', true, $local, ['revision'=>'outdated']);
$checkRouter($p['status']==='stale' && $p['proposal']===null && count($seen)===4, 'stale before dispatch');
$p = $run(static function ($name, $payload, $ms, $cancel) use (&$alive, $busy, $checkRouter) {
    $alive=false;
    $checkRouter($cancel(), 'transport cancellation');
    $alive=true; // cancellation must stick even if a later probe looks healthy
    return $busy;
}, 'basalt', true);
$checkRouter($p['status']==='stale' && count($p['attempts'])===1, 'no fallback on cancellation');
$p = $run(fn()=>$busy+$stop, 'basalt', true);
$checkRouter($p['status']==='invalid' && count($p['attempts'])===1, 'mixed error and no_contact');
$p = $run(static function ($name, $payload, $ms, $cancel) use (&$now, $draft, $checkRouter) {
    if ($name==='basalt') {
        $now += $ms;
        $checkRouter($cancel(), 'time slice ended');
        return ['_error'=>'provider_timeout'];
    }
    $checkRouter($ms===30, 'only residual time available for Sol');
    return $draft;
}, 'basalt', true);
$checkRouter($p['source']==='sol' && count($p['attempts'])===2, 'explicit timeout fallback');
$p = $run(static function () use (&$now, $draft) { $now=200; return $draft; });
$checkRouter($p['status']==='expired' && $p['proposal']===null, 'discard late reply');
$p = $run($send);
$checkRouter($p['status']==='expired' && count($seen)===4, 'no start after deadline');
echo "Ghost lab router: $checks passed\n";
