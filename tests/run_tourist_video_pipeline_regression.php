<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli')exit;
foreach(['HOST','NAME','USER','PASS'] as $name)define('CONVERSATION_DB_'.$name,'offline');
require_once __DIR__.'/../services/ConversationRecorder.php';
require_once __DIR__.'/../services/SourceHandlingService.php';
require_once __DIR__.'/../services/TouristVideoWorker.php';
require_once __DIR__.'/../integrations/MaxIncomingAdapter.php';
require_once __DIR__.'/../integrations/TelegramIncomingAdapter.php';
require_once __DIR__.'/run_tourist_video_decoder_regression.php';

function videoCase(bool $ok,string $label): void
{
    if(!$ok)throw new RuntimeException($label);
    echo "PASS $label\n";
}
videoCase(!TouristVideoCache::enabled(),'inert without explicit opt-in');
define('OPENAI_API_KEY',bin2hex(random_bytes(24)));
define('ANYTOUR_VIDEO_ENABLED',true);
$dir=sys_get_temp_dir().'/test-video-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
DiagnosticLogger::setFile($dir.'/synthetic.log');
register_shutdown_function(static function()use($dir){
    foreach(glob($dir.'/video-v1/*') as $file)unlink($file);
    if(is_file($dir.'/synthetic.log'))unlink($dir.'/synthetic.log');
    if(is_dir($dir.'/video-v1'))rmdir($dir.'/video-v1');
    rmdir($dir);
});
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('NOW',static fn()=>gmdate('Y-m-d H:i:s'));
$pdo->exec("CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
    INSERT INTO projects VALUES(1,'anytour','Fixture',1);
    CREATE TABLE conversation_sources(id INTEGER PRIMARY KEY,project_id INTEGER,source_key TEXT,display_name TEXT,channel TEXT,is_active INTEGER,fallback_mode TEXT);
    INSERT INTO conversation_sources VALUES(11,1,'max:demo','MAX','max',1,'immediate'),(12,1,'telegram:demo','TG','telegram',1,'immediate');
    CREATE TABLE customers(id INTEGER PRIMARY KEY,display_name TEXT);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT,external_chat_id TEXT,username TEXT,metadata_json TEXT);
    CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,customer_channel_id INTEGER,project_key TEXT,source_id INTEGER,channel TEXT,external_chat_id TEXT,status TEXT,manager_id INTEGER,is_test INTEGER DEFAULT 0,last_message_at TEXT,metadata_json TEXT);
    CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,sender_id TEXT,channel TEXT,external_message_id TEXT,text TEXT,metadata_json TEXT);");
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
ProjectConfig::resetForTests(['id'=>'anytour','brand'=>['name'=>'Fixture']]);
ProjectAccessService::initializeReadOnly();
$media=is_executable('/usr/bin/ffmpeg')?touristDecoderFixture():null;
$reads=$model=0;
$recognize=static function($clip)use(&$model){
    ++$model;
    videoCase(count($clip['frames'])===8&&strlen($clip['audio'])>1000,'real frame and audio extraction');
    $visual=json_encode(['screen_text'=>'Palm Beach','scenes'=>'Виден пляж']);
    return ['speech'=>['text'=>'Номер с балконом'],'vision'=>['status'=>'completed','output'=>[
        ['type'=>'message','content'=>[['type'=>'output_text','text'=>$visual]]]]]];
};
$max=MaxIncomingAdapter::fromUpdate(['update_type'=>'message_created','message'=>['sender'=>['user_id'=>888],
    'body'=>['mid'=>'mid.fixture','attachments'=>[['type'=>'video','payload'=>['token'=>'test.video']]]]]]);
$tg=TelegramIncomingAdapter::fromUpdate(['message'=>['message_id'=>72,'from'=>['id'=>888],'text'=>'Посмотрите',
    'entities'=>[['type'=>'text_link','url'=>'https://cdn.example.org/promo.mp4?private-link']]]]);
foreach([$max,$tg] as $idx=>$incoming){
    $channel=$incoming['platform'];
    $incoming['source_key']=$channel.':demo';
    $chat=$incoming['user']['chat_id'];
    videoCase(ConversationRecorder::inbound($incoming)&&TouristVideoContext::hasCurrent($chat),'new '.$channel.' video in real recorder');
    $row=$pdo->query('SELECT * FROM messages ORDER BY id DESC LIMIT 1')->fetch();
    $cid=(int)$row['conversation_id'];
    $mid=(int)$row['id'];
    $recent=new ReflectionMethod(SourceHandlingService::class,'recentDialogueMessage');
    videoCase($recent->invoke(null,array_replace($row,['text'=>'https://cdn.example.org/promo.mp4?private-link']))===null,'no replay of media links in logged qualification history');
    videoCase(TouristVideoContext::awaitGhost($cid,$mid,true)===false,'cron cannot race ahead of pending media');
    $read=static function($source)use($pdo,$row,$mid,$channel,$media,&$reads){
        ++$reads;
        if($channel==='max'){
            if($source['file']['token']!=='test.video')throw new RuntimeException('wrong token');
            // Concurrent archive enriches metadata after the webhook ACK.
            $meta=json_decode($row['metadata_json'],true);
            $meta['attachments'][0]['local_media']=['id'=>'archived'];
            $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=?')->execute([json_encode($meta),$mid]);
        }elseif(!str_contains($source['url'],'private-link'))throw new RuntimeException('wrong link');
        return $media;
    };
    videoCase(TouristVideoWorker::run($cid,$mid,$read,$recognize),'worker commits once including concurrent archive');
    $bot=TouristVideoContext::forBot($chat);
    $ghost=TouristVideoContext::forGhost($cid,$mid);
    videoCase($bot===$ghost&&$bot['current']&&$bot['items'][0]['message_id']===$mid
        &&$bot['items'][0]['status']===($media?'ready':'unavailable')&&TouristVideoContext::botCurrent($chat),'same evidence in Sol and Ghost');
    if($media)videoCase($bot['items'][0]['screen_text']==='Palm Beach' && $bot['items'][0]['speech']==='Номер с балконом'
        && $bot['items'][0]['scenes']==='Виден пляж','all three modalities');
    videoCase(TouristVideoContext::forBot(-$chat)===null&&!TouristVideoContext::forGhost($cid+1,$mid)
        &&!TouristVideoWorker::run($cid,$mid,$read,$recognize),'no cross-chat access or repeated recognition');
    $pdo->exec("UPDATE conversations SET status='manager',manager_id=7 WHERE id=$cid");
    videoCase(!TouristVideoContext::botCurrent($chat)&&TouristVideoContext::forGhost($cid,$mid)===$ghost,'ownership disables bot only');
    $pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL WHERE id=$cid");
    if($channel==='max'){
        $archived=$pdo->query("SELECT metadata_json FROM messages WHERE id=$mid")->fetchColumn();
        $edit=$pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=?');
        $edit->execute([str_replace('test.video','other.video',$archived),$mid]);
        videoCase(!TouristVideoContext::forGhost($cid,$mid),'changed attachment cannot reuse results');
        $edit->execute([$archived,$mid]);
    }
    videoCase(ConversationRecorder::inbound($incoming)&&!TouristVideoContext::hasCurrent($chat),'duplicate delivery clears request capability');
    $follow=IncomingMessage::text($channel,888,$chat,'follow',$channel==='max'?'Именно этот':'Как называется отель на видео?');
    $follow['source_key']=$incoming['source_key'];
    videoCase(ConversationRecorder::inbound($follow)&&TouristVideoContext::forBot($chat)===['current'=>false,'items'=>$bot['items']],'follow-up uses the same clip');
    $pdo->exec("INSERT INTO conversation_events(conversation_id,event_type) VALUES($cid,'bot_started')");
    videoCase(!TouristVideoContext::botCurrent($chat)&&TouristVideoContext::forBot($chat)===null,'entry boundary invalidates old context');
    $pdo->exec("UPDATE messages SET text='revised' WHERE id=$mid");
    videoCase(!TouristVideoContext::forGhost($cid,$mid),'edited input cannot borrow stale evidence');
}
videoCase($reads===2&&$model===($media?2:0),'one analysis per eligible turn');
foreach(['max'=>'https://t.me/demo_channel/1234','telegram'=>'https://max.ru/demo_channel/AaE-mekYJW0'] as $channel=>$post){
    $incoming=IncomingMessage::text($channel,888,$channel==='max'?-888:888,'post.test.1','Из Москвы '.$post);
    $incoming['source_key']=$channel.':demo';
    $chat=$incoming['user']['chat_id'];
    $list=TouristVideoContext::sources(array_replace($incoming,['text'=>$post.' https://cdn.example.org/1.mp4 https://cdn.example.org/2.mp4']));
    videoCase(array_column($list,'url')===['https://cdn.example.org/1.mp4','https://cdn.example.org/2.mp4'],'unverified post cannot displace known videos');
    foreach([false,true] as $hasMedia){
        if($hasMedia&&!$media)continue;
        $incoming['message_id']='post.test.'.(int)$hasMedia;
        videoCase(ConversationRecorder::inbound($incoming)&&TouristVideoContext::hasCurrent($chat),$channel.' checks a public post without a video keyword');
        $row=$pdo->query('SELECT * FROM messages ORDER BY id DESC LIMIT 1')->fetch();
        $cid=(int)$row['conversation_id'];
        $mid=(int)$row['id'];
        $before=$model;
        videoCase(TouristVideoWorker::run($cid,$mid,static fn()=>$hasMedia?$media:null,$recognize),'public post worker completed');
        $bot=TouristVideoContext::forBot($chat);
        $ghost=TouristVideoContext::forGhost($cid,$mid);
        if(!$hasMedia){
            videoCase($model===$before&&$ghost===null&&($bot['post_only']??false)&&empty($bot['items']),'ordinary post is not a failed video or a previous clip');
        }else{
            videoCase($model===$before+1&&$bot===$ghost&&$bot['items'][0]['screen_text']==='Palm Beach','unlabelled post delivers video evidence');
        }
    }
}
if($media){
    foreach([false,true] as $forward)foreach([false,true] as $post){
        $clip=array_replace($max,['message_id'=>'test.voice.'.(int)$forward.(int)$post,'text'=>$post?'https://t.me/demo_channel/1234':'',
            'linked_message'=>$forward?['type'=>'forward']:[]]);
        videoCase(ConversationRecorder::inbound($clip),'record new speech');
        $row=$pdo->query('SELECT * FROM messages ORDER BY id DESC LIMIT 1')->fetch();
        $cid=(int)$row['conversation_id'];
        $mid=(int)$row['id'];
        $countReads=0;$deadline=0;
        videoCase(TouristVideoWorker::run($cid,$mid,static function($source)use($media,&$countReads){
            ++$countReads;
            return isset($source['file'])?$media:null;
        },
            static function($input,$end)use(&$deadline){
                $deadline=$end;
                return ['speech'=>['text'=>'Пожалуйста, не пишите мне больше.']];
            }),'direct and forwarded speech analyzed');
        $state=TouristVideoCache::read($cid,$mid);
        videoCase(abs($deadline-$state['at']-TouristVideoContext::BUDGET)<0.01,'post probe cannot halve the real attachment budget');
        videoCase((TouristVideoContext::forBot(-888)===null)===!$forward
            &&!empty(TouristVideoContext::forGhost($cid,$mid)['spoken_stop'])===!$forward,'only direct speech can suppress contact');
        videoCase($countReads===($forward&&$post?2:1),'a direct refusal stops remaining downloads, a forward cannot');
    }
}
foreach(glob($dir.'/video-v1/*.box') as $path){
    videoCase((fileperms($path)&0777)===0600&&!preg_match('/Palm Beach|private-link|test.video/',file_get_contents($path)),'sealed private cache');
    touch($path,time()-86400);
}
TouristVideoCache::prune();
videoCase(!glob($dir.'/video-v1/*.box'),'expired media evidence purged');
$pdo->exec("UPDATE conversations SET status='waiting_manager'");
$second=array_replace($max,['message_id'=>'test.waiting']);
videoCase(ConversationRecorder::inbound($second)&&!TouristVideoContext::hasCurrent(-888),'no bot turn on manager queue');
$row=$pdo->query('SELECT * FROM messages ORDER BY id DESC LIMIT 1')->fetch();
$mid=(int)$row['id'];
$cid=(int)$row['conversation_id'];
videoCase(TouristVideoWorker::run($cid,$mid,static fn()=>null,$recognize)
    &&TouristVideoContext::forGhost($cid,$mid)['items'][0]['status']==='unavailable','broken media has no invented detail');
$pdo->exec("UPDATE conversations SET is_test=1");
videoCase(!TouristVideoContext::forGhost($cid,$mid),'no test-chat replay');
ProjectConfig::resetForTests(['id'=>'other']);
videoCase(!TouristVideoContext::sources($max),'no processing in other projects');
