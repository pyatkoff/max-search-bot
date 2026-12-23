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
