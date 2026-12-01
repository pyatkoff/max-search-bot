<?php
declare(strict_types=1);

// Feed the actual editor fixture's completed, serialized journal into the independent parent verifier.
$cmd=[PHP_BINARY, '-r', 'ob_start();require $argv[1];ob_end_clean();echo json_encode([$wire,$tgPlan,TV1582_ORIGINAL_CHILD],JSON_THROW_ON_ERROR);',
    __DIR__.'/test-monitor-price-tv1582-editor.php'];
$proc=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes);
hook_need(is_resource($proc),'child_fixture_launch_failed');
$bytes=stream_get_contents($pipes[1]);$errors=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);
hook_need(proc_close($proc)===0 && $errors==='','child_editor_fixture_failed');
[$wire,$plan,$pin]=json_decode($bytes,true,64,JSON_THROW_ON_ERROR);
$records=array_map(static fn($line)=>json_decode($line,true,64,JSON_THROW_ON_ERROR),explode("\n",rtrim($wire,"\n")));
$original=$records[3];$tail=array_slice($records,4);$tgKey='telegram:voyage-belek';$maxKey='max:voyage-belek';
$context=array_intersect_key($plan,array_flip(['text','photo_signature','token']));
require_once __DIR__.'/commercial-remaining-resolver-20261113/source/ChannelPostIncomingAdapter.php';
foreach ($tail as &$state) {
    if(!isset($state['posts'][$tgKey]['provider_response'])) continue;
    // The editor fixture stubs its adapter. Supply the actual Telegram wire fields for the stock parent adapter.
    $msg=&$state['posts'][$tgKey]['provider_response']['data']['result'];
    unset($msg['snapshot']);
    $msg['photo']=[['file_id'=>'small','file_unique_id'=>'small','width'=>80,'height'=>80],
        ['file_id'=>'large','file_unique_id'=>'original','width'=>600,'height'=>800]];
    unset($msg);
}
unset($state);
$accept=static fn(array $rows)=>monitor_tv1582_child_transitions($original,$rows,$pin,$context);
hook_need($accept([])===$original && $accept([$tail[0]])===$tail[0] && $accept($tail)===$tail[4], 'child_stock_chain_rejected');
$button=['publication_id'=>378,'version_id'=>18663,'state'=>'sent','reason'=>'observed_in_channel_update','reconcile_only'=>false,
    'receipt'=>['request_count'=>0,'write_attempts'=>0,'http_results'=>[]]];
$withButton=$tail;$buttonRecord=$tail[2];$buttonRecord['posts'][$tgKey]['button_result']=$button;
array_splice($withButton,3,0,[$buttonRecord]);
foreach ([4,5] as $i) {
    $post=$withButton[$i]['posts'][$tgKey];
    $receipt=$post['receipt'];unset($post['receipt']);
    $post['button_result']=$button;$post['receipt']=$receipt;$withButton[$i]['posts'][$tgKey]=$post;
}
hook_need($accept($withButton)===$withButton[5],'child_button_chain_rejected');
foreach ([2,3,4] as $n) mustStop(fn()=>$accept(array_slice($tail,0,$n)),['tv1582_tg_outcome_unresolved_stop']);
$cases=[
    ['tv1582_max_confirmation_changed_stop',static function(&$r){$r[0]['configs']=['extra'];}],
    ['tv1582_stock_receipt_changed_stop',static function(&$r)use($maxKey){$r[0]['posts'][$maxKey]['receipt']['previous_version_id']=380;}],
    ['tv1582_tg_start_changed_stop',static function(&$r){$r[1]['monitor_snapshot']['unexpected']=1;}],
    ['tv1582_tg_plan_changed_stop',static function(&$r)use($tgKey){$r[1]['posts'][$tgKey]['plan']['old_version_id']++;}],
    ['tv1582_tg_plan_changed_stop',static function(&$r)use($tgKey){$r[1]['posts'][$tgKey]['plan']['token'].='a';}],
    ['tv1582_tg_plan_changed_stop',static function(&$r)use($tgKey){$r[1]['posts'][$tgKey]['plan']['text'].='changed';}],
    ['tv1582_tg_response_changed_stop',static function(&$r)use($tgKey){$r[2]['posts'][$tgKey]['provider_response']['http']=504;}],
    ['tv1582_tg_response_changed_stop',static function(&$r)use($tgKey){$r[2]['posts'][$tgKey]['provider_response']['data']['result']['caption_entities'][0]['offset']++;}],
    ['tv1582_tg_response_changed_stop',static function(&$r)use($tgKey){$msg=&$r[2]['posts'][$tgKey]['provider_response']['data']['result'];$msg['caption_entities'][]=$msg['caption_entities'][0];}],
    ['tv1582_tg_response_changed_stop',static function(&$r)use($tgKey){$r[2]['posts'][$tgKey]['provider_response']['data']['result']['photo'][1]['file_unique_id']='swapped';}],
    ['tv1582_tg_response_changed_stop',static function(&$r)use($tgKey){$r[2]['posts'][$tgKey]['provider_response']['data']['result']['reply_markup']['inline_keyboard'][0][0]['url'].='bad';}],
    ['tv1582_tg_response_changed_stop',static function(&$r)use($tgKey){$r[2]['posts'][$tgKey]['plan']['text'].='swapped';}],
    ['tv1582_stock_receipt_changed_stop',static function(&$r)use($tgKey){$r[3]['posts'][$tgKey]['receipt']['post_url']='https://t.me/any_toour/148';}],
    ['tv1582_tg_confirmation_changed_stop',static function(&$r)use($tgKey){unset($r[3]['posts'][$tgKey]['provider_response']);}],
    ['tv1582_tg_completion_changed_stop',static function(&$r){$r[4]['manifest_hash']='changed';}],
    ['tv1582_tg_completion_changed_stop',static function(&$r){$r[4]['complete']=false;}],
];
foreach ($cases as [$error,$mutate]) {
    // The production journal decoder returns independent records. Preserve this isolation in each test.
    $copy=json_decode(json_encode($tail,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);$mutate($copy);
    mustStop(fn()=>$accept($copy),[$error]);
}
$withButton[3]['posts'][$tgKey]['button_result']['version_id']++;
mustStop(fn()=>$accept($withButton),['tv1582_tg_button_changed_stop']);
echo "TV1582_CHILD_TRANSITIONS_OK\n";
