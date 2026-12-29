<?php
declare(strict_types=1);
// Only an in-memory registry and synthetic Telegram responses. Never contact Telegram.
require_once __DIR__.'/../../../services/ChannelPostRegistryService.php';
require_once __DIR__.'/../../../tests/fixtures/channel_post_registry_fixture.php';
require_once __DIR__.'/telegram-delivery-store.php';
require_once __DIR__.'/telegram-delivery-journal.php';
require_once __DIR__.'/test-telegram-fastfill.php';

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
createChannelPostRegistryFixture($db);
$db->exec("INSERT INTO projects VALUES (1,'anytour','AnyTour',1);
INSERT INTO conversation_sources VALUES (42,1,'tg_anytour_msk','Fixture','telegram',1,'manager')");
$registry=new ChannelPostRegistryService($db);
$config=['project_key'=>'anytour','platform'=>'telegram','bot_key'=>'anyru_bot','channel_id'=>'-1002262666616',
    'source_key'=>'tg_anytour_msk','display_name'=>'Fixture','bot_url'=>'https://t.me/anyru_bot','button_text'=>'✈️ Узнать стоимость тура'];
$registry->configureChannel($config);
$registry->configureChannel($config+['is_enabled'=>true,'expected_version'=>1]);
$db->exec('UPDATE post_channels SET id=10');
$input=static fn(array $snap)=>$registry->registerPublication('anytour','telegram','anyru_bot','-1002262666616',(string)$mid,$snap);
$seed=$input(['text'=>'Fixture','metadata'=>['source_event_id'=>'fixture']]);
$token=$seed['start_payload'];
$proof[4]=$seed['publication_id'];$proof[5]=$seed['version_id']+1;$proof[7]=hash('sha256','https://t.me/anyru_bot?start='.$token);
[$s,$r,$snap]=tg279TestScenario($proof,$base,$token,true);
$snap['metadata']['source_event_id']='fixture_base';
$initial=$input($snap);
tg279TestOk($initial['version_id']===$s['version'] && $registry->confirmObservedButton($s['publication'],$s['version']));
$read=static function(array $row,int $id)use($db):array{
    $q=$db->prepare("SELECT id AS version_id,snapshot_json,receipt_json,state FROM post_versions WHERE id=?");
    $q->execute([$id]);
    return array_replace($row,$q->fetch());
};
$r=$read($r,$initial['version_id']);
$r['public_html']=tg279TestPublic(['mid'=>$mid,'caption'=>$base,'caption_entities'=>$snap['markup'],
    'reply_markup'=>['inline_keyboard'=>$snap['keyboard']],'photo'=>'123456789123456789']);
$prior=null;
$admitted=new ReflectionMethod(TelegramDeliveryJournal::class,'confirmed');
$keys=[];$plans=[];
// Different departure on the same price must still be a new decision.
$next['price']=$offer['price'];$next['departureDate']='2027-01-04';
$identity=array_slice($next,0,array_search('recordId',array_keys($next),true));
$next['recordId']=hash('sha256',json_encode($identity,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
foreach([0,1,0,1,0] as $i=>$chosen){
    $now=$today+$i*180;
    $o=$chosen?$next:$offer;
    $o['ageSecondsAtExport']=60+180*($i-$chosen);
    $o['expiresAt']=gmdate('Y-m-d\TH:i:s\Z',$now+900);
    $r['now']=$now;$r['generatedAt']=gmdate('Y-m-d\TH:i:s\Z',$now);
    unset($r['ready_decision_order']);
    $price=tg279Price($tv,$o,$r['generatedAt'],$now);
    if($i>0 && $chosen===0){
        tg279TestReject(fn()=>tg279Plan($s,$r,$o,$prior),'not_newer');
        $pass=['kind'=>'ready-generation-v2','schema'=>1,'started_at'=>gmdate('c',$now-1),'source_epoch'=>$now-10,
            'deadline'=>$now+800,'admit_until'=>$now+740,'generation'=>hash('sha256',(string)$i),
            'scope_sha256'=>hash('sha256','scope'),'record_marks_sha256'=>hash('sha256','marks')];
        $pass['receipt_sha256']=hash('sha256',json_encode($pass,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        $r['ready_decision_order']=['receipt'=>$pass,'revision'=>hash('sha256','revision'),'prior'=>tg279Hash($prior),
            'prior_verified_at'=>tg279ReadyPriorAt($s,$r,$prior),'record'=>$price['record_id'],'terms'=>hash('sha256',$price['block']),
            'date'=>$price['observed_at'],'expiry'=>$price['expires_at'],'url'=>$s['url'],'publication'=>$s['publication'],
            'version'=>$r['version_id'],'row'=>tg279Hash([$r['snapshot_json'],$r['receipt_json']])];
    }
    $p=tg279Plan($s,$r,$o,$prior);
    tg279TestOk($p===tg279Plan($s,$r,$o,$prior),'refresh changed plan');
    // Simulate the pair of legacy, already-confirmed receipts.
    if($i<2){
        $p['source_event_id']=tg279Event($tv,$p['record_id'],$mid);
        unset($p['hash']);$p['hash']=tg279Hash($p);
    }
    [$after,$reply]=tg279TestAfter($r,$p);
    $reply['data']['result']['edit_date']=$now;
    if($i===2){
        $expectedPlan=$p;
        $p['source_event_id']=tg279Event($tv,$p['record_id'],$mid);
        unset($p['hash']);$p['hash']=tg279Hash($p);
        $intent=['tv'=>$tv,'url'=>$s['url'],'publication_id'=>$p['publication_id'],'plan'=>$p['hash'],
            'terms_sha256'=>hash('sha256',$price['block']),'amount'=>$o['price'],'at'=>$now*1000,
            'receipt'=> $pass['receipt_sha256'],'replacement'=>tg279Hash($prior)];
        $readyOrder=$r['ready_decision_order'];
        $intent['decision_order']=['kind'=>'ready-verified-decision-order-v1',
            'prior'=>$readyOrder['prior'],'record'=>$readyOrder['record'],'terms'=>$readyOrder['terms'],
            'receipt'=> $pass['receipt_sha256'],'generation'=> $pass['generation'],'revision'=>$readyOrder['revision'],
            'decision_at'=> $pass['started_at'],'prior_verified_at'=>$readyOrder['prior_verified_at'],
            'publication'=>$p['publication_id'],'version'=>$p['version_id'],
            'observed_at'=>$p['observed_at'],'expires_at'=>$p['expires_at'],'live_expires_at'=>$p['expires_at']];
        $reply['transport_error']=false;
        $evidence=hash('sha256',json_encode([$p,$reply],JSON_THROW_ON_ERROR));
        $html=$after['public_html'];
        $response=$reply;$original=$p;$plan=$p;
        tg279TestReject(fn()=>TelegramDeliveryStore::register($registry,$s,$r,$p,$reply,$now*1000),'telegram_registration');
        $db->beginTransaction();
        try{$r=(new ReflectionMethod(TelegramDeliveryStore::class,'registryRows'))->invoke(null,$db,[$tv=>$s])[$tv][0];}
        finally{$db->rollBack();}
        tg279TestOk($r['version_id']===$plan['version_id'] && $plan['source_hash']===tg279Source($s,$r,$plan['photo']),'actual current row');
        tg279TestOk($admitted->invoke(null,$s,$r,$prior),'current legacy B not admitted');
        $pending=$intent+['evidence'=>$evidence];
        $p=TelegramDeliveryJournal::collisionPlan($s,$prior,$intent,$plan,$response);
        tg279TestOk($p===$expectedPlan,'adopted a different transition');
        $state=static fn($row,$public)=>TelegramDeliveryJournal::collisionState($db,$s,$row,$prior,$p,$response,$public);
        tg279TestOk($state($r,$html)==='unregistered','collision not verified');
        foreach([['plan'=>''],['receipt'=>''],['publication_id'=>0],['url'=>''],['unknown_origin'=>true],
            ['replacement'=>''],['record_id'=>'x'],['terms_sha256'=>''],['at'=>0],['decision_order'=>[]]] as $tampered){
            tg279TestReject(fn()=>TelegramDeliveryJournal::collisionPlan($s,$prior,$tampered+$intent,$plan,$response),'collision_context');
        }
        tg279TestReject(fn()=>TelegramDeliveryJournal::collisionPlan($s,$prior,$intent,$plan,['http'=>400]+$response),'telegram_response_unverified');
        tg279TestReject(fn()=>$state(['busy'=>1]+$r,$html),'collision_registry');
        tg279TestReject(fn()=>$state($r,str_replace('03.01.2027','04.01.2027',$html)),'collision_public');
        tg279TestReject(fn()=>$state(['receipt_json'=>'[]']+$r,$html),'collision_binding');
        tg279TestOk($plan===$original && $intent['plan']===$plan['hash'] && $pending['evidence']===tg279Hash([$plan,$reply]));
    }
    if($i===2){
        $db->exec("CREATE TRIGGER stop_confirmation BEFORE UPDATE OF state ON post_versions
            WHEN OLD.state='pending' AND NEW.state='sent' BEGIN SELECT RAISE(FAIL,'interrupted'); END");
        try{
            TelegramDeliveryStore::register($registry,$s,$r,$p,$reply,$now*1000);
            throw new LogicException('interruption not reproduced');
        }catch(PDOException $e){tg279TestOk(str_contains($e->getMessage(),'interrupted'));}
        $db->exec('DROP TRIGGER stop_confirmation');
        $id=$registry->publication($s['publication'])['version_id'];
        $pause=$read($r,$id);
        tg279TestOk($state($pause,$html)==='interrupted');
        $finish=static fn()=>TelegramDeliveryStore::finishCollision($db,$registry,$s,$pause,$prior,$p,$reply,$html);
        foreach(['write_attempts','attempt_count'] as $field){
            $db->exec("UPDATE post_versions SET $field=1 WHERE id=$id");
            tg279TestReject($finish,'collision_claim');
            $db->exec("UPDATE post_versions SET $field=0 WHERE id=$id");
        }
        $finish();
        tg279TestReject($finish,'collision_claim');
    }else $id=TelegramDeliveryStore::register($registry,$s,$r,$p,$reply,$now*1000);
    $saved=$registry->publication($s['publication']);
    tg279TestOk($saved['version_id']===$id && $saved['state']==='sent' && $saved['start_payload']===$token
        && $id>$p['version_id'] && $saved['snapshot']['text']===$p['caption'],'wrong registration');
    $r=$read($after,$id);
    if($i===2){
        tg279TestOk($state($r,$html)==='registered','restart did not recognize the existing version');
        tg279TestReject(fn()=>$state(['version_id'=>$p['version_id']]+$r,$html),'collision_history');
    }
    $prior=tg279Confirm($s,$p,$reply,$r)+['terms_sha256'=>hash('sha256',$price['block']),'verified_at'=>$now];
    tg279TestOk($admitted->invoke(null,$s,$r,$prior),'journal bootstrap');
    tg279TestOk(str_contains($saved['snapshot']['text'],$chosen?'04.01.2027':'03.01.2027'),'departure');
    if($i>=2){
        tg279TestOk($prior['event_from_version']===$p['version_id'],'wrong predecessor');
        foreach([null,'1',0,$id,$id-2] as $wrong){
            $badReceipt=['event_from_version'=>$wrong]+$prior;
            tg279TestReject(fn()=>tg279Current($s,$r,$badReceipt),'prior');
            tg279TestOk(!$admitted->invoke(null,$s,$r,$badReceipt),'incorrect predecessor admitted');
        }
        $downgrade=$prior;unset($downgrade['event_from_version']);
        tg279TestReject(fn()=>tg279Current($s,$r,$downgrade),'prior');
        tg279TestOk(!$admitted->invoke(null,$s,$r,$downgrade),'typed event downgraded');
        $altered=$p;unset($altered['hash']);$altered['source_event_id'].='0';$altered['hash']=tg279Hash($altered);
        tg279TestReject(fn()=>tg279Confirm($s,$altered,$reply,$r),'transition_event');
    }
    tg279TestReject(fn()=>tg279Plan($s,$r,$o,$prior),'already_confirmed');
    $replay=$input($saved['snapshot']);
    tg279TestOk(($replay['duplicate_event']??false)===true && $replay['version_id']===$id,'same event must deduplicate');
    $keys[]=$p['source_event_id'];$plans[]=$p;
}
tg279TestOk(count(array_unique($keys))===5 && $plans[0]['record_id']===$plans[4]['record_id'],'transition reused event');
echo "Fastfill CID10 A-B-A-B-A real registry OK\n";
