<?php
declare(strict_types=1);
function hook_need(bool $ok,string $why):void {if(!$ok)throw new RuntimeException($why);}
require_once __DIR__.'/monitor-price-delivery.php';
$roster=array_map(fn($id)=>['tourvisor_hotel_id'=>$id],range(1,1043));
$state=['telegram_waiting_ids'=>range(1,453),'telegram_pending'=>[10=>['operation'=>'uncertain']]];
$out=[];
$eligible=array_fill_keys(range(454,668),['new']);
$eligible+=array_fill_keys(range(1,453),['latest']);
unset($eligible[7],$eligible[16]);
$q=delivery_resume_fifo($eligible,$state,$roster,[7],$out);
hook_need(array_key_first($q)===1 && array_key_last($q)===668 && $q[1]===['latest'],'fifo_order');
hook_need(!isset($q[10])&&!isset($q[7])&&!isset($q[16])&&count($q)===665,'excluded');
hook_need($out['channel_delivery']['telegram_retired_ids']===[16],'retired');
foreach(array_slice(array_keys($q),0,215) as $tv)delivery_finish_turn($state,$tv);
$state=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
$q=delivery_resume_fifo([999=>['new'],219=>['updated'],7=>['fresh'],10=>['blocked']],$state,$roster,range(220,668),$out);
hook_need(array_keys($q)===[7,219,999] && $q[219]===['updated'],'resume');
hook_need(in_array(668,$state['telegram_waiting_ids'],true) && !isset($q[10]),'partial');
$copy=$state;
hook_need(delivery_resume_fifo([],$state,$roster,range(1,1043),$out)===[] && $copy===$state,'unread');
foreach([[1,1],['10'],[0],[-1],range(1,1044)] as $ids){
    $bad=['telegram_waiting_ids'=>$ids];
    try{delivery_resume_fifo([],$bad,$roster,[],$out);}
    catch(RuntimeException $e){if($e->getMessage()==='hook_telegram_fifo_invalid')continue;}
    throw new LogicException('unsafe queue');
}
echo "FIFO OK\n";

// Use only the admitted record for this pass. A change of timestamp, room,
// meal or dates may keep the same amount and must reach the native guard.
$now=time();
$row=static function(int $tv,int|float $price,string $revision='new',int $age=30)use($now):array{
    return [['tourvisor_hotel_id'=>$tv],['export'=>$revision],[
        'tourvisor_hotel_id'=>$tv,'record_id'=>hash('sha256',$tv.'-'.$revision),
        'price'=>$price,'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-$age)]];
};
$mark=static function(int $tv,int|float $price=100000)use($row,$now):array{
    $entry=$row($tv,$price,'old',7200)[2];
    unset($entry['tourvisor_hotel_id']);
    return $entry+['at'=>gmdate('c',$now-3600)];
};
$eligible=$confirmed=[];
foreach([12=>110000,11=>55000,10=>120000,9=>130000,8=>65000,7=>20000,6=>100001,5=>1,
         4=>90000,3=>100000,2=>115000,1=>100000] as $tv=>$value){
    $eligible[$tv]=$row($tv,$value);
    $confirmed[$tv]=$mark($tv);
}
$confirmed[10]=$mark(10,200000); // 40%, not the largest relative change.
$confirmed[11]=$mark(11,100000); // 45%.
$confirmed[12]=$mark(12,200000); // 45%, equal rank follows persisted order.
$eligible[6]=$row(6,100000,'old',7200);
$eligible[2]=$row(2,115000,'older',86400);
$eligible[3][2]['roomType']='new room';
$state=['telegram_waiting_ids'=>[1,2,3,4,5,6,7,8,9,10,12,11],
    'telegram_confirmed'=>$confirmed,'telegram_pending'=>[5=>['intent'=>'still open']],
    'telegram_verify'=>[7=>['due'=>0]],'xml_confirmed'=>[3=>$mark(3)]];
$turns=$state;
$expected=[1,12,2,11,3,10,4,8,9];
$q=delivery_resume_fifo($eligible,$state,$roster,[],$out);
hook_need(array_keys($q)===$expected,'price_magnitude_and_age');
hook_need($state['telegram_waiting_ids']===[1,2,3,4,5,7,8,9,10,12,11],'scheduling_rewrote_turns');
hook_need($out['channel_delivery']['telegram_coalesced_ids']===[6]
    && $out['channel_delivery']['telegram_verifying_ids']===[7,5],'duplicate_or_pending');
foreach($expected as $tv)hook_need($q[$tv]===$eligible[$tv],'wrong_export');
hook_need(array_diff_key($state,['telegram_waiting_ids'=>1])===array_diff_key($turns,['telegram_waiting_ids'=>1]),
    'receipt_or_hold_changed');
foreach([1,12] as $tv)delivery_finish_turn($state,$tv);
$state=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
$eligible[3]=$row(3,170000,'latest');
$eligible[11]=$row(11,100000,'old',7200);
$q=delivery_resume_fifo($eligible,$state,$roster,[],$out);
hook_need(array_slice(array_keys($q),0,2)===[2,3] && $q[3]===$eligible[3] && !isset($q[11])
    && $out['channel_delivery']['telegram_coalesced_ids']===[11,6],'superseded_or_replayed');

// An incomplete mark, a newer same-price record or an XML-only confirmation
// cannot discharge a Telegram turn. Pending and verification always win.
$tests=[$mark(1),$mark(2),$mark(3),$mark(4),$mark(5),$mark(6),$mark(7)];
$state=['telegram_confirmed'=>array_combine(range(1,7),$tests),
    'telegram_pending'=>[1=>['operation'=>'unknown']],'telegram_verify'=>[2=>[]],
    'holds'=>[3=>['operation'=>'legacy']],'xml_confirmed'=>[8=>$mark(8)]];
unset($state['telegram_confirmed'][4]['at']);
$state['telegram_confirmed'][5]['at']='invalid';
$state['telegram_confirmed'][6]['price']=99;
$state['telegram_confirmed'][7]['observed_at']=gmdate('c',$now-7300);
$eligible=[];
foreach(range(1,8) as $tv)$eligible[$tv]=$row($tv,100000,'old',7200);
$q=delivery_resume_fifo($eligible,$state,$roster,[],$out);
hook_need(array_keys($q)===[3,4,5,6,7,8] && !$out['channel_delivery']['telegram_coalesced_ids'],
    'unconfirmed_mark_lost');

// Continuous large changes cannot starve the oldest small one, including
// repeated interrupted runs with enough budget for a single provider check.
foreach([1,2,7] as $budget){
    $state=['telegram_waiting_ids'=>range(1,41)];
    $first=$eligible=[];
    foreach(range(1,41) as $tv)$state['telegram_confirmed'][$tv]=$mark($tv);
    $max=(int)ceil(41/ceil($budget/2));
    for($pass=1;$pass<=$max;++$pass){
        foreach(range(41,1) as $tv)$eligible[$tv]=$row($tv,$tv===41?1:100000+$tv,'cycle'.$pass);
        $q=delivery_resume_fifo($eligible,$state,$roster,[],$out);
        hook_need(count($q)===41 && count($state['telegram_waiting_ids'])===41,'lost_or_duplicated');
        foreach(array_slice(array_keys($q),0,$budget) as $tv){
            $first[$tv]??=$pass;
            delivery_finish_turn($state,$tv);
        }
    }
    hook_need(count($first)===41,'starvation');
}
echo "Latest Telegram records, price priority, bounded FIFO fairness and pending isolation OK\n";

$state=['telegram_waiting_ids'=>[1,2,3,4,5,6,7],
    'telegram_pending'=>[2=>['operation'=>'uncertain']],
    'telegram_verify'=>[3=>['due'=>123]],'holds'=>[4=>['reason'=>'protected']]];
foreach([1,2,3,4] as $id)delivery_finish_turn($state,$id,'public_http_read_failed');
delivery_finish_turn($state,5,'hook_manual_caption_changed_hold');
delivery_finish_turn($state,6);
hook_need($state['telegram_waiting_ids']===[7,1],'transient_yields');
$state=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
$q=delivery_resume_fifo([1=>['fresh'],7=>['first'],2=>['pending'],3=>['verifying']],$state,$roster,[],$out);
hook_need($q===[7=>['first'],1=>['fresh']],'resume_latest_only');
delivery_finish_turn($state,1,'public_http_read_failed');
hook_need(array_count_values($state['telegram_waiting_ids'])[1]===1,'retry_once');
$q=delivery_resume_fifo([],$state,$roster,[],$out);
hook_need(!$q && !in_array(1,$state['telegram_waiting_ids'],true),'no_eligible_no_turn');
echo "Transient reads rotate once, no replay of pending or held writes OK\n";

$state=['telegram_waiting_ids'=>[21,22,23,24],'holds'=>array_fill_keys([21,22,23,24],[]),
    'telegram_pending'=>[23=>['operation'=>'uncertain']],'telegram_verify'=>[24=>['due'=>17]]];
foreach([21,22,23,24] as $tv)delivery_finish_turn($state,$tv,'public_http_read_failed',$tv!==22);
hook_need($state['telegram_waiting_ids']===[21],'scoped_retry_only');
hook_need(!delivery_resume_fifo([],$state,$roster,[],$out) && !$state['telegram_waiting_ids'],'no_carried_grant');

// Never use a previous child as permission to edit. It only distinguishes
// clock refreshes from changes in the displayed terms of equal-price offers.
function hook_journal(string $op):?array {
    global $fixtures;
    if(!isset($fixtures[$op]))throw new RuntimeException('fixture_missing');
    return $fixtures[$op];
}
$fixtures=$eligible=[];
$state=['telegram_waiting_ids'=>range(1,10),'telegram_pending'=>[10=>['intent'=>'open']]];
$terms=['departureDate'=>'2027-01-21','nights'=>6,'roomType'=>'Standard','mealId'=>3];
foreach(range(1,10) as $tv){
    $prior=$mark($tv);
    $eligible[$tv]=$row($tv,$tv===9?102000:100000,'reselected',10800);
    $eligible[$tv][2]['offer']=$terms;
    if($tv===8)$prior['observed_at']=gmdate('Y-m-d\TH:i:s\Z',$now-129601);
    $state['telegram_confirmed'][$tv]=$prior;
    if($tv===2)continue;
    $op=monitor_price_operation(['tourvisor_hotel_id'=>$tv]+$prior);
    $fixtures[$op]=['complete'=>true,'monitor_snapshot'=>['item'=>['offers'=>[
        ['tourvisorHotelId'=>$tv,'recordId'=>$prior['record_id']]+$terms
    ]]]];
}
foreach([4=>['departureDate','2027-01-22'],5=>['nights',7],6=>['roomType','Deluxe'],7=>['mealId',4]] as $tv=>[$field,$change]){
    $eligible[$tv][2]['offer'][$field]=$change;
    $test=$state;
    $queue=delivery_resume_fifo($eligible,$test,$roster,[],$out);
    hook_need(array_slice(array_keys($queue),0,6)===[1,8,2,9,3,$tv] && !isset($queue[10])
        && $test===$state && $queue[$tv]===$eligible[$tv],'expired_reselected_or_terms_order');
    $eligible[$tv][2]['offer']=$terms;
}
echo "Expired prices, older READY selection and equal-price changes precede clock refreshes without removing FIFO turns OK\n";
