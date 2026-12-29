<?php
declare(strict_types=1);
// No channel, external application, database or credentials required.
require_once __DIR__.'/telegram-copy.php';

function tg218Assert(bool $ok): void
{
    if (!$ok) throw new LogicException('copy_test');
}
function tg218Reject(Closure $c): void
{
    try { $c(); } catch (RuntimeException $e) { return; }
    throw new LogicException('copy_invalid_accepted');
}

function tg218Test(): array
{
    $routes=TelegramCopyRoster::all();
    $state=['first'=>0,'old_journal'=>0,'xml'=>0,'media'=>0,'unavailable'=>0];
    tg218Assert(!array_intersect_key($routes,TelegramPriceRoster::all()));
    tg218Reject(fn()=>TelegramCopyRoster::decode(file_get_contents(__DIR__.'/telegram-218.json').' '));
    foreach ($routes as $tv=>$s) {
        tg218Assert($tv===$s['tv'] && $s['cid']===6 && $s['url']==='https://t.me/anytour/'.$s['mid']);
        ++$state[$s['hold']??($s['previous_price']?'old_journal':'first')];
        tg218Reject(fn()=>tg259Spec($s));
        if ($s['hold']!==null) {
            tg218Reject(fn()=>tg218Spec($s));
            tg218Reject(fn()=>tg218Spec(['hold'=>null]+$s));
            continue;
        }
        tg218Assert(tg218Spec($s)===$s);
        foreach (['tv'=>-1,'mid'=>0,'url'=>'','cid'=>10,'group'=>'step3_227','publication'=>-1,
            'text'=>'','button'=>'','photo'=>'','base'=>'','markup'=>'','version'=>2] as $k=>$v) {
            tg218Reject(fn()=>tg218Spec([$k=>$v]+$s));
        }
        $prior=['state'=>'verified','platform'=>'telegram','hotel'=>$tv,'url'=>$s['url'],'version'=>4,
            'at'=>123,'next_hash'=>$s['text'],'new_version'=>5];
        if ($s['previous_price']) {
            tg218Promoted($s,$prior,5);
            foreach (['next_hash'=>'','hotel'=>0,'version'=>5,'record_id'=>''] as $k=>$v)
                tg218Reject(fn()=>tg218Promoted($s,[$k=>$v]+$prior,5));
        } else tg218Reject(fn()=>tg218Promoted($s,$prior,5));
    }
    tg218Assert(array_values($state)===[181,23,7,1,6]);

    // An astral character consumes two Telegram UTF-16 units. A native mention
    // and a text link may render identically but must retain their native types.
    $link=['length'=>12,'offset'=>3,'type'=>'text_link','url'=>'https://t.me/AnyTour_MSK'];
    $mention=['type'=>'mention','length'=>12,'offset'=>3];
    $seen=['caption'=>'🏨 @AnyTour_MSK','photo'=>'12345678','buttons'=>[['url'=>'fixture','text'=>'✈️ Рассчитать на мои даты']],'caption_entities'=>[$link]];
    $s=['text'=>hash('sha256',$seen['caption']),'photo'=>hash('sha256','12345678'),'button'=>hash('sha256','fixture'),
        'markup'=>hash('sha256',json_encode([$link],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))];
    tg218Baseline($s,$seen,[$link],true);
    tg218Baseline($s,$seen,[$mention],true);
    foreach (['caption'=>'other','photo'=>'22222222','buttons'=>[['url'=>'wrong']],'caption_entities'=>[]] as $k=>$v)
        tg218Reject(fn()=>tg218Baseline($s,[$k=>$v]+$seen,[$mention],true));
    foreach ([[],[['offset'=>2]+$mention],[['url'=>'other']+$link],[['type'=>'italic']+$mention]] as $v)
        tg218Reject(fn()=>tg218Baseline($s,$seen,$v,true));
    tg218Reject(fn()=>tg218Baseline($s,['buttons'=>[['url'=>'fixture','text'=>'Подписаться']]]+$seen,[$link],true));
    $small=['file_unique_id'=>'thumb','file_id'=>'thumb1','width'=>50,'height'=>60];
    $main=['file_unique_id'=>'main','file_id'=>'main1','width'=>100,'height'=>120];
    $photo=['photo'=>[$small,$main],'reply_markup'=>['inline_keyboard'=>[]],'edit_date'=>10000];
    $row=['snapshot_json'=>json_encode(['raw_body'=>$photo],JSON_THROW_ON_ERROR)];
    tg218Provider($photo,$row,'main');
    $native=$photo;
    $native['photo'][1]['file_id']='other_bot_handle';
    $eid=hash('sha256','test');
    $metadata=['source_sequence_scope'=>'telegram_update_id','source_sequence'=>'100','source_event_id'=>$eid,
        'capability'=>'supported','source_revision_ms'=>'10000000'];
    $incoming=['snapshot_json'=>json_encode(['raw_body'=>$native,'metadata'=>$metadata],JSON_THROW_ON_ERROR),
        'receipt_json'=>json_encode(['verified'=>true,'event_id'=>$eid],JSON_THROW_ON_ERROR)];
    tg218Reject(fn()=>tg218Provider($photo,$incoming,'main'));
    $incoming['observed_event']=$eid;
    tg218Provider($photo,$incoming,'main');
    tg218Reject(fn()=>tg218Provider($photo,['receipt_json'=>'{}']+$incoming,'main'));
    $different=$photo;
    $different['photo'][0]['file_unique_id']='wrong';
    tg218Reject(fn()=>tg218Provider($different,$incoming,'main'));
    tg218Reject(fn()=>tg218Provider($photo,$row,'thumb'));
    tg218Reject(fn()=>tg218Provider(['edit_date'=>1]+$photo,$row,'main'));
    tg218Reject(fn()=>tg218Provider(['photo'=>[$main]]+$photo,$row,'main'));
    foreach (['video'=>[],'paid_media'=>[],'has_media_spoiler'=>true,'media_group_id'=>'a'] as $k=>$value)
        tg218Reject(fn()=>tg218Provider([$k=>$value]+$photo,$row,'main'));

    tg279PlainRoom('deluxe 2 adults & sea view');
    tg279PlainRoom('deluxe room #');
    tg279PlainRoom('deluxe room#');
    foreach (['#','  #','room ##','room # ','room #1','room #люкс','room #nrf #','chic suite #nrf&nocx',
        'chic suite #nrf','@name','example.com','/start','+7 (900) 1234567',
        'room @name #','example.com#','/start #','room $USD #','+7 (900) 1234567 #'] as $room)
        tg218Reject(fn()=>tg279PlainRoom($room));
    return $state;
}
echo json_encode(tg218Test(),JSON_THROW_ON_ERROR),PHP_EOL;
