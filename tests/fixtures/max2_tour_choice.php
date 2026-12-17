<?php declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
require __DIR__.'/channel_post_entry_fixture.php';
require dirname(__DIR__,2).'/services/MaxHotelChoice.php';
require_once dirname(__DIR__,2).'/services/SourceQualificationPrompt.php';
require_once dirname(__DIR__,2).'/services/ManagerClientEventService.php';
function verifyChoice($ok,$message){if(!$ok)throw new RuntimeException($message);}
[$pdo,$registry,$pub]=createChannelPostEntryFixture();
$url='https://max.ru/channel_anytour/AaHqDrjpc_c';
$token=$pub['max']['start_payload'];
$pdo->exec("UPDATE post_channels SET channel_id='-80492244209683' WHERE platform='max'");
$old=(int)$pub['max']['publication_id'];
$pdo->exec('PRAGMA foreign_keys=OFF');
$pdo->exec("UPDATE post_publications SET id=1756 WHERE id=$old");
$s=$pdo->prepare('UPDATE post_versions SET publication_id=1756,snapshot_json=? WHERE publication_id=?');
$s->execute([json_encode(['post_url'=>$url,'text'=>'Туры в Studio One Hotel']),$old]);
$pdo->exec('PRAGMA foreign_keys=ON');
$post=$registry->resolveToken('anytour','max','id9704048781_1_bot',$token);
$time=time();
$raw=pack('JnNCCN',99322823206093,intdiv($time,86400)+12,26847400,5,2,$time+600).substr(pack('N',69179),1);
$suffix=strtr(base64_encode($raw.substr(hash('sha256',$token.'|'.base64_encode($raw),true),0,4)),'+/','-_');
verifyChoice(MaxHotelChoice::decode($token,$suffix,$post,$time+600)===null,'expiry');
verifyChoice(MaxHotelChoice::decode($token,$suffix,['publication_id'=>1755]+$post,$time)===null,'wrong hotel');
verifyChoice(MaxHotelChoice::decode($token,strrev($suffix),$post,$time)===null,'changed');
verifyChoice(MaxHotelChoice::decode($token,$suffix,$post,$time)['tour']==='99322823206093','choice');
$sent=[];
IntegrationRegistry::useMessenger(new MaxMessengerAdapter(
    static function(...$args)use(&$sent){$sent[]=$args;return true;},
    static function(...$args)use(&$sent){$sent[]=$args;return true;},'system'));
$update=['update_type'=>'bot_started','timestamp'=>1771000000100,'payload'=>$token.'_q'.$suffix,'user'=>['user_id'=>98779111,'name'=>'Fixture']];
MaxUpdateHandler::handleStarted($update);
$chat=ChannelPostEntryService::conversation('max',-98779111);
verifyChoice(in_array($chat['status'],['waiting_manager','manager'],true),'no handoff');
$count=count($sent);
MaxUpdateHandler::handleStarted($update);
verifyChoice(count($sent)===$count,'duplicate greeting');
$rows=$pdo->query("SELECT * FROM conversation_events WHERE event_type='max2_tour_choice'")->fetchAll();
verifyChoice(count($rows)===1,'choice not unique');
$view=(new ReflectionMethod(ManagerClientEventService::class,'view'))->invoke(null,['_kind'=>'event']+$rows[0],1,[]);
verifyChoice(str_contains($view['details'][0]['value'],'Studio One')&&str_contains($view['details'][1]['value'],'99322823206093')
    &&str_contains($view['details'][2]['value'],'268 474'),'manager projection');
echo "MAX2 choice, exact hotel, expiry, handoff, replay, manager view OK\n";
