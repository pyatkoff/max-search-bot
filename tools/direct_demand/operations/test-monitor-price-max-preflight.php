<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/../../../services/ChannelPostButtonTransport.php';

// The provider double has no network fallback. A successful chat read does
// not imply that the bot checked earlier can still edit the channel.
$target=['platform'=>'max','bot_key'=>'fixture_bot','bot_url'=>'https://max.ru/fixture_bot','channel_id'=>'-101'];
$identity=['user_id'=>12,'username'=>'fixture_bot','is_bot'=>true];
$member=$identity+['is_admin'=>true,'permissions'=>['read_all_messages','edit']];
$chat=['type'=>'channel','chat_id'=>'-101'];
$ok=static fn(array $value):array=>['http'=>200,'data'=>$value];
$ready=['/me'=>$ok($identity),'/chats/-101/members/me'=>$ok($member),'/chats/-101'=>$ok($chat)];
$verify=static function(array $responses)use($target,$ready):array {
    $calls=[];
    $transport=new ChannelPostButtonTransport(
        static function($platform,$method,$path,$query,$body)use(&$calls,$responses):array{
            $calls[]=[$platform,$method,$path,$query,$body];
            return $responses[$path]??throw new RuntimeException('unexpected_read');
        }
    );
    $result=monitor_price_channel_preflight('max',$transport->verifyChannel($target));
    $expected=array_map(static fn($path)=>['max','GET',$path,[],null],array_keys($ready));
    monitor_price_require($calls!==[]&&$calls===array_slice($expected,0,count($calls))
        &&$result['receipt_valid']&&$result['request_count']===count($calls)
        &&$result['write_attempts']===0,'max_preflight_unexpected_request');
    return $result;
};

$lost=['http'=>0,'transport_error'=>true];
$failed=$verify(['/chats/-101'=>$lost]+$ready);
$allowed=$verify($ready);
monitor_price_require($allowed['state']==='ready'&&$allowed['error']===null
    &&$allowed['request_count']===3,'healthy_max_read_rejected');
monitor_price_require($failed['state']==='unknown'&&$failed['reason']==='provider_read_failed'
    &&$failed['error']==='provider_channel_preflight_unavailable'
    &&$failed['http_results']===[
        ['operation'=>'bot_identity','http'=>200,'transport_error'=>false],
        ['operation'=>'channel_rights','http'=>200,'transport_error'=>false],
        ['operation'=>'channel_type','http'=>0,'transport_error'=>true],
    ],'max_preflight_transport_evidence_changed');
monitor_price_require(!monitor_price_telegram_preflight_can_retry($failed,1040,1000),'max_used_telegram_retry');
$failure=monitor_hook_child_failure(2,['channel_preflight'=>$failed,'error'=>$failed['error']]);
monitor_price_require(monitor_hook_channel_preflight_failure($failure)
    &&$failure['channel_preflight']===$failed,'max_failure_not_preserved');

// Independent snapshots, not authorization to retry. Even a healthy final
// resource cannot validate an identity or membership from the previous read.
$revoked=array_replace($member,['permissions'=>['read_all_messages']]);
$cases=[
    'admin_removed'=>['/chats/-101/members/me',$ok(array_replace($member,['is_admin'=>false])),2,'permission_denied'],
    'edit_removed'=>['/chats/-101/members/me',$ok($revoked),2,'permission_denied'],
    'identity_changed'=>['/me',$ok(array_replace($identity,['username'=>'different_bot'])),1,'identity_mismatch'],
    'membership_changed'=>['/chats/-101/members/me',$ok(array_replace($member,['user_id'=>13])),2,'identity_mismatch'],
    'resource_changed'=>['/chats/-101',$ok(array_replace($chat,['chat_id'=>'-102'])),3,'identity_mismatch'],
    'not_a_channel'=>['/chats/-101',$ok(array_replace($chat,['type'=>'chat'])),3,'identity_mismatch'],
];
foreach ([401,403,404,429,503] as $http) {
    $cases['http_'.$http]=['/chats/-101',['http'=>$http,'data'=>$chat],3,'preflight_unavailable'];
}
foreach ($cases as $name=>[$path,$response,$reads,$reason]) {
    $snapshot=[$path=>$response]+$ready;
    $proof=$verify($snapshot);
    if ($name==='edit_removed') {
        // A type-only probe would still see exactly the same successful response.
        monitor_price_require($snapshot['/chats/-101']===$ready['/chats/-101']
            &&$proof['reason']==='channel_edit_permission_required'
            &&array_column($proof['http_results'],'http')===[200,200],'max_revocation_evidence_lost');
    }
    monitor_price_require($proof['error']==='provider_channel_'.$reason&&$proof['request_count']===$reads
        &&!monitor_price_telegram_preflight_can_retry($proof,1040,1000),'unsafe_max_decision_'.$name);
    $child=monitor_hook_child_failure(2,['error'=>$proof['error'],'channel_preflight'=>$proof]);
    monitor_price_require(monitor_hook_channel_preflight_failure($child)
        &&$child['channel_preflight']===$proof,'invalid_max_stop_'.$name);
}
foreach (['write_attempts'=>1,'receipt_valid'=>false,'request_count'=>2,'http_results_truncated'=>true] as $field=>$bad) {
    $unsafe=$failure;
    $unsafe['channel_preflight'][$field]=$bad;
    monitor_price_require(!monitor_hook_channel_preflight_failure($unsafe),'accepted_ambiguous_evidence_'.$field);
}
// Keep the existing narrow Telegram control separate from MAX, even for
// identical transport evidence. Its deadline only covers the read phase.
$telegram=monitor_price_channel_preflight('telegram',[
    'state'=>'unknown','reason'=>'provider_read_failed','receipt'=>$failed,
]);
foreach ([null,1019,1020] as $until) {
    monitor_price_require(monitor_price_telegram_preflight_can_retry($telegram,$until,1000)===($until===1020)
        &&!monitor_price_telegram_preflight_can_retry($failed,$until,1000),'preflight_platform_or_deadline_changed');
}
echo "MAX_PREFLIGHT_OK blocked=".count($cases)." ambiguous=4 writes=0\n";
