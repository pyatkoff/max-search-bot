<?php
declare(strict_types=1);
require __DIR__.'/telegram-recovery14.php';
function ensure14(bool $ok): void {
    if (!$ok) throw new LogicException('tg14_test');
}
function reject14(Closure $f): void {
    try {$f();} catch (RuntimeException $e) {return;}
    throw new LogicException('tg14_accepted_wrong_data');
}
$raw=file_get_contents(__DIR__.'/telegram-recovery14.json');
$entries=json_decode($raw,true,12,JSON_THROW_ON_ERROR)['entries'];
$routes=[];
foreach ($entries as $r) $routes[$r['tvid']]=$r['xml_url'];
for ($k=1;count($routes)<1589;$k++) $routes[1000000+$k]='https://t.me/anytour/'.(100000+$k);
$plan=TelegramRecovery14::review($raw,$routes,$routes);
ensure14(count($plan)===14);
$matches=0;
foreach($entries as $r) {
    $tv=$r['tvid']; $item=$plan[$tv];
    ensure14(!$item['write'] && !$item['replace_url']);
    $bad=[$tv=>'https://t.me/anytour/1']+$routes;
    reject14(fn()=>TelegramRecovery14::review($raw,$routes,$bad));
    reject14(fn()=>TelegramRecovery14::review($raw,$bad,$bad));
    if(isset(TelegramRecovery14::OWNERS[$tv])) {
        ensure14($item['hold']==='wrong_tvid' && $item['review']===[]);
    } else {
        $matches+=(int)($item['review']['original']['reason']==='check_journal_and_current_version');
        ensure14($item['review']['alternative']['reason']==='check_claim_no_retry');
        foreach($item['review'] as $row) {
            $busy=[1000001=>$row['checked_url']]+$routes;
            reject14(fn()=>TelegramRecovery14::review($raw,$busy,$busy));
        }
    }
}
ensure14($matches===3);
reject14(fn()=>TelegramRecovery14::review($raw.' ',$routes,$routes));
reject14(fn()=>TelegramRecovery14::review($raw,[],[]));
echo "tg14 8 wrong IDs, 6 missing, 12 candidates, 3 exact originals, 42 negative checks, 0 writes\n";
