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
    static function($chat,string $text,array $buttons)use(&$sent):bool{$sent[]=[$chat,$text,$buttons];return true;},'system');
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
$db->exec("UPDATE conversations SET manager_id=87,status='manager',source_id=1 WHERE external_chat_id='-99701000'");
$s=count($sent);
$again=['timestamp'=>1800000005050,'user'=>['id'=>99701000],
    'payload'=>'m2c_228_'.substr(hash('sha256','local-fixture-0'),0,30)]+$base;
must8($run($again)===200 && $entries()===8 && count($sent)===$s,'same paid click stays silent after assignment');
$reopen=['user'=>['id'=>99701000],'payload'=>'m2o_3737']+$base;
must8($run($reopen)===200 && $entries()===9 && count($sent)===$s,'owned organic silent');
$owned=$db->query("SELECT manager_id,status,source_id FROM conversations WHERE external_chat_id='-99701000'")->fetch();
must8((int)$owned['manager_id']===87 && $owned['status']==='manager' && (int)$owned['source_id']===1,'preserved ownership');
must8($db->query("SELECT click_digest FROM max2_catalog_entries ORDER BY id DESC LIMIT 1")->fetchColumn()===null,'organic');
must8($run($reopen)===200 && $entries()===9,'duplicate organic');
must8((int)$db->query("SELECT COUNT(*) FROM post_entries")->fetchColumn()===0,'no publication entries');
must8((int)$db->query("SELECT COUNT(*) FROM messages WHERE direction='inbound'")->fetchColumn()===0,'no synthetic guest text');
echo 'CATALOG_START_OK checks='.$count.' entries='.$entries().' synthetic_prompts='.count($sent).' external_calls=0'.PHP_EOL;
