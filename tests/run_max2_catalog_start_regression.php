<?php
declare(strict_types=1);
require_once __DIR__.'/fixtures/channel_post_entry_fixture.php';
[$db]=createChannelPostEntryFixture();
require_once dirname(__DIR__).'/services/Max2HotelCatalogStart.php';
$diag=tempnam(sys_get_temp_dir(),'catalog-test');
DiagnosticLogger::setFile($diag);
register_shutdown_function(static function()use($diag){if (is_file($diag)) unlink($diag);});
$sent=[]; $count=0;
function must8(bool $ok,string $label): void {
    global $count;
    if (!$ok) throw new RuntimeException($label);
    ++$count;
}
$messenger=new MaxMessengerAdapter(
    static function($chat,string $text)use(&$sent):bool{$sent[]=[$chat,$text];return true;},
    static function($chat,string $text,array $buttons)use(&$sent):bool{$sent[]=[$chat,$text,$buttons];return true;});
IntegrationRegistry::useMessenger($messenger);
$db->exec("ALTER TABLE conversations ADD COLUMN is_test INTEGER NOT NULL DEFAULT 0;
    ALTER TABLE conversation_sources ADD COLUMN primary_group_id INTEGER DEFAULT 22;
    CREATE TABLE manager_groups(id INTEGER PRIMARY KEY,project_id INTEGER,is_active INTEGER);
    INSERT INTO manager_groups VALUES(22,1,1);
    UPDATE post_channels SET channel_id='-80492244209683' WHERE platform='max'");
$sql=file_get_contents(dirname(__DIR__).'/migrations/119_max2_catalog_entries.sql');
$sql=preg_replace('/\bid BIGINT UNSIGNED NOT NULL AUTO_INCREMENT\b/', 'id INTEGER PRIMARY KEY AUTOINCREMENT',$sql);
$sql=preg_replace('/^\s*(PRIMARY KEY \(id\)|KEY [a-zA-Z0-9_]+ \([^\n]+\)),?\s*$/m','',$sql);
$sql=preg_replace('/UNIQUE KEY [a-zA-Z0-9_]+/','UNIQUE',$sql);
$sql=preg_replace('/ CHARACTER SET [a-zA-Z0-9_]+ COLLATE [a-zA-Z0-9_]+/','',$sql);
$sql=str_replace(' UNSIGNED','',$sql);
$db->exec(preg_replace('/\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;/',');',$sql));
$go=new ReflectionMethod(Max2HotelCatalogStart::class,'dispatch');
$run=static fn(array $u):int=>$go->invoke(null,$u);
$events=static fn():int=>(int)$db->query('SELECT COUNT(*) FROM conversation_events')->fetchColumn();
$entries=static fn():int=>(int)$db->query('SELECT COUNT(*) FROM max2_catalog_entries')->fetchColumn();
$base=['update_type'=>'bot_started','timestamp'=>1800000000000,'payload'=>'m2o_228','user'=>['user_id'=>99701234]];
must8(Max2HotelCatalogStart::receive($base)===403,'webhook secret required');
foreach (['m2c_228','m2o_0228','m2c_228_'.str_repeat('f',31),'m2o_498','m2o_228_'.str_repeat('f',30),'m2o_228 ','m2c_516_'.str_repeat('A',30)] as $malformed) {
    $u=['payload'=>$malformed]+$base; must8(Max2HotelCatalogStart::reserved($u)&&$run($u)===200&&$events()===0,'reject malformed');
}
foreach ([['user'=>['id'=>99,'user_id'=>100]],['user'=>['id'=>true]],['user'=>['id'=>'099']],['user'=>['id'=>99,'is_bot'=>true]],
    ['user_id'=>777],['timestamp'=>null],['timestamp'=>true],['callback'=>[]],['message'=>[]],['start_payload'=>'p_abc']] as $bad) {
    must8($run($bad+$base)===200 && $events()===0,'reject ambiguous');
}
$db->exec('UPDATE manager_groups SET is_active=0');
must8($run($base)===503 && $events()===0,'retired group');
$db->exec("UPDATE manager_groups SET is_active=1; CREATE TRIGGER reject_receipt BEFORE INSERT ON conversation_events
    WHEN NEW.event_type='max2_catalog_entry' BEGIN SELECT RAISE(FAIL,'fixture'); END;");
must8($run($base)===503 && !$db->inTransaction() && $events()===0 && $entries()===0 && !$sent,'atomic rollback');
$db->exec('DROP TRIGGER reject_receipt');
$tvList=[228,516,877,1554,1654,2077,3726,3737];
foreach ($tvList as $i=>$tv) {
    $uid=99701000+$i;
    $tag=substr(hash('sha256','local-fixture-'.$i),0,30);
    $u=['payload'=>'m2c_'.$tv.'_'.$tag,'user'=>['user_id'=>$uid]]+$base;
    $u['start_payload']=$u['payload'];
    $prior=count($sent);
    must8($run($u)===200,'dispatch');
    $row=$db->query("SELECT * FROM max2_catalog_entries ORDER BY id DESC LIMIT 1")->fetch();
    must8($entries()===$i+1 && $row['external_user_id']===(string)$uid && $row['offer_id']==='max_'.$tv
        && $row['click_digest']===hash('sha256','catalog/claimed/v1|'.$tag),'exact identity');
    $last=$db->query("SELECT payload_json FROM conversation_events WHERE event_type='max2_catalog_entry' ORDER BY id DESC LIMIT 1")->fetchColumn();
    $payload=json_decode($last,true,8,JSON_THROW_ON_ERROR);
    must8($payload['catalog_entry_id']===(string)$row['id'] && $payload['offer_id']===$row['offer_id'] && !str_contains($last,$tag),'event');
    $n=$events();$s=count($sent);
    must8($run($u)===200 && $run(['timestamp'=>1800000000345]+$u)===200 && $events()===$n && count($sent)===$s,'duplicate');
    must8($s===$prior+1 && str_contains($sent[$prior][1],htmlspecialchars(Max2HotelCatalog::row('max_'.$tv)['name']))
        && count($sent[$prior][2]??[])===2,'one exact hotel prompt');
    must8(!str_contains(json_encode($sent),$tag),'no raw claim');
    $later=['timestamp'=>1800000001050]+$u;
    must8($run($later)===200 && $entries()===$i+1 && $events()===$n && count($sent)===$s+1
        && !str_contains(end($sent)[1],'Здравствуйте') && count(end($sent)[2])===3,
        'new native start with the same click resumes without any new receipt');
    must8($run($later)===200 && $run($u)===200 && $run(['timestamp'=>1800000001040]+$u)===200
        && $entries()===$i+1 && $events()===$n && count($sent)===$s+1,'replay and delayed same-click events are quiet');
    $wrong='m2c_'.($i===0?516:228).'_'.$tag;
    must8($run(['timestamp'=>1800000003050,'payload'=>$wrong,'start_payload'=>$wrong]+$u)===200
        && $entries()===$i+1 && $events()===$n && count($sent)===$s+1,'same click cannot reopen another offer');
}
$runtime=static fn():array=>[MaxSearchApi::$statusWrites,MaxSearchApi::$resets,MaxSearchApi::$deletedMessages,MaxSearchApi::$goals];
$before=$runtime();
foreach (['manager','waiting_manager'] as $i=>$status) {
    $uid=99701000+$i;
    $db->prepare('UPDATE conversations SET manager_id=?,status=?,source_id=1 WHERE external_chat_id=?')
        ->execute([$i===0?87:null,$status,(string)-$uid]);
    $ownership=static fn():array=>$db->query("SELECT id,manager_id,status,source_id FROM conversations WHERE external_chat_id='-$uid'")->fetchAll();
    $owned=$ownership();
    must8(count($owned)===1 && $owned[0]['status']===$status && (int)$owned[0]['source_id']===1,'seed '.$status);
    $id=(int)$owned[0]['id'];
    $notice=static function(array $start,int $added,string $label)use($run,$entries,$db,&$sent,$uid,$id,$status):void {
        $s=count($sent); $n=$entries();
        $last=(int)$db->query('SELECT MAX(id) FROM messages')->fetchColumn();
        must8($run($start)===200 && $run($start)===200 && $entries()===$n+$added && count($sent)===$s+1,
            "$status $label sends once including replay");
        $out=$sent[$s];
        must8((int)$out[0]===-$uid && ($out[2]??[])===[] && preg_match('/менеджер/iu',$out[1])===1
            && !str_contains($out[1],'Здравствуйте'),"$status $label has a manager notice without buttons");
        $messages=$db->query("SELECT conversation_id,direction,sender_type,text FROM messages WHERE id>$last")->fetchAll(PDO::FETCH_NUM);
        must8($messages===[[$id,'outbound','system',$out[1]]],"$status $label records only the system notice");
    };
    $again=['timestamp'=>1800000005050,'user'=>['id'=>$uid],
        'payload'=>'m2c_'.$tvList[$i].'_'.substr(hash('sha256','local-fixture-'.$i),0,30)]+$base;
    $notice($again,0,'same paid click');
    $s=count($sent); $n=$entries();
    foreach ([1800000001050,1800000005049,1800000005949] as $stamp) {
        must8($run(['timestamp'=>$stamp]+$again)===200 && count($sent)===$s && $entries()===$n,
            "$status ignores an old start or a second tap inside 900 ms");
    }
    $notice(['timestamp'=>1800000005950]+$again,0,'same click after 900 ms');
    $newTag=substr(hash('sha256','owned-click-'.$i),0,30);
    $fresh=['timestamp'=>1800000008050,'payload'=>'m2c_877_'.$newTag]+$again;
    $notice($fresh,1,'new paid click');
    $s=count($sent); $n=$entries();
    must8($run(['timestamp'=>1800000009050]+$again)===200 && $entries()===$n && count($sent)===$s,
        "$status cannot reuse a superseded paid click");
    $notice(['timestamp'=>1800000010050,'payload'=>'m2o_3737']+$again,1,'organic entry');
    must8($db->query("SELECT click_digest FROM max2_catalog_entries ORDER BY id DESC LIMIT 1")->fetchColumn()===null,'organic');
    must8($ownership()===$owned && $runtime()===$before,"$status preserves conversation, routing and trip");
    must8((int)$db->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id=$id
        AND event_type IN ('waiting_manager','manager_request')")->fetchColumn()===0,"$status never requests another handoff");
}
// A previous version recorded a paid card while the chat was already assigned.
// Such a receipt has a server clock but neither a saved native order nor an AI intent.
$uid=99701002;
$db->exec("UPDATE conversations SET status='manager',manager_id=87,metadata_json=NULL WHERE external_chat_id='-$uid'");
$legacy=['user'=>['id'=>$uid],'payload'=>'m2c_877_'.substr(hash('sha256','local-fixture-2'),0,30)]+$base;
$s=count($sent);$n=$entries();
$now=time()*1000;
must8($run($legacy)===200 && $run(['timestamp'=>$now-60000]+$legacy)===200 && count($sent)===$s,'legacy replay and stale start');
$fresh=['timestamp'=>$now+3000]+$legacy;
must8($run($fresh)===200 && $run($fresh)===200 && $entries()===$n && count($sent)===$s+1,'legacy owner resumes exactly once');
must8((int)$db->query("SELECT COUNT(*) FROM post_entries")->fetchColumn()===0,'no publication entries');
must8((int)$db->query("SELECT COUNT(*) FROM messages WHERE direction='inbound'")->fetchColumn()===0,'no synthetic guest text');
echo 'CATALOG_START_OK checks='.$count.' entries='.$entries().' synthetic_prompts='.count($sent).' external_calls=0'.PHP_EOL;
