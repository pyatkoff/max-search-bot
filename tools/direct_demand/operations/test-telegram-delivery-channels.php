<?php
declare(strict_types=1);
// No application bootstrap. Test the production state machine with fake provider,
// feeds, database and durable checkpoint. The real verifier/registration never runs.
if(PHP_SAPI!=='cli')exit(1);
const PRICE_TG_ADS_ENABLED=true;
function checkSplit(bool $ok,string $why):void{if(!$ok)throw new LogicException($why);}
function tg279Need(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
function tg279Epoch(string $at):int{
    if($at==='row-102')return time()+array_shift(TestChannels::$fail['expiry102']);
    return strtotime($at);
}
function monitor_price_live_mode():string{return 'both';}
function hook_runtime():string{return 'test';}
function hook_read(...$args):string{return 'test';}
function delivery_telegram_blocked(array $state,array $out,int $now):bool{return ($state['telegram_retry_until']??0)>$now;}
function hook_append($lock,array $state):void{
    checkSplit(is_resource($lock),'lost lock');
    TestChannels::$saved=json_decode(json_encode($state,JSON_THROW_ON_ERROR),true,64,JSON_THROW_ON_ERROR);
}
function hook_route_feeds(array &$feeds,int $until,array &$proofs):void{
    foreach(['telegram','all','max'] as $name){
        $file='hotel-posts-'.$name.'.xml';
        $proofs[$file]=['template'=>hash('sha256','test'),'mode'=>'both','snapshot'=>HotelOfferFeed::snapshot(),
            'telegram'=>'test','max'=>'max'];
        foreach(TelegramDeliveryRoutes::additional()as $tv=>$s)$feeds['public'][$file]['tg_'.$tv]=$feeds['local'][$file]['tg_'.$tv]=$s['url'];
    }
}
final class TestChannels{
    public static array $calls=[],$saved=[],$registered=[],$fail=[];
    public static int $paced=0;
    public static bool $partial=false;
}
final class ConversationDb{public static function connection():object{return new stdClass();}}
final class ChannelPostRegistryService{public function __construct(object $db){}}
final class HotelOfferFeed{
    public static function snapshot(...$args):array{return ['revision'=>'test','maxRevision'=>'max','generatedAt'=>gmdate('c')];}
    public static function render(...$args):string{return 'test';}
}
function tg279Hash(array $plan):string{return hash('sha256',json_encode($plan,JSON_THROW_ON_ERROR));}
final class TelegramDeliveryRoutes{
    public static array $candidate=[];

    public static function digest():string{return 'test';}
    public static function additional():array{
        if(self::$candidate)return self::$candidate;
        $scope=[];
        foreach([61,62,63,101,102,103,104]as $tv)$scope[$tv]=['tv'=>$tv,'cid'=>$tv<100?6:10,'url'=>'test/'.$tv];
        if(TelegramDeliveryStore::$shared)foreach([61,62] as $tv)$scope[$tv]['previous_price']=false;
        return $scope;
    }
    public static function projection(...$args):array{
        $rows=[];foreach(self::additional()as $tv=>$s)$rows[$tv]=$s+['block'=>'test','price'=>120000];
        return $rows;
    }
    public static function reconcile($snap,$tg,$all,$ads,...$args):array{
        $pending=array_keys($ads['pending']);
        if(self::$candidate)$ads['waiting']=array_keys(self::$candidate);
        $waiting=array_values(array_diff($ads['waiting'],$pending));
        return compact('waiting','pending')+['fresh'=>array_fill_keys($waiting,[]),'held'=>[],'empty'=>[],'done'=>[],'unchanged'=>[],'unread'=>[]];
    }
    public static function order(array $queue,...$args):array{return $queue;}
}
final class TelegramPricePreview{
    public static function copyPlan(int $tv,...$args):array{return self::plan($tv,...$args);}
    public static array $next=[];
    public static function plan(int $tv,...$args):array{
        $expires=$tv===102 && isset(TestChannels::$fail['expiry102'])?'row-102':gmdate('c',time()+300);
        return self::$next?:['hash'=>'plan','publication_id'=>$tv,'expires_at'=>$expires];
    }
}
final class TelegramOriginalPreflight extends RuntimeException {}
final class TelegramDeliveryStore{
    public static bool $shared=false;
    public static function originalEditor(array $s):bool{return self::$shared && in_array($s['tv'],[61,62,106],true);}
    public static function originalCaption(array $s,array $plan):array{return [];}
    public static function records(object $db,array $scope):array{return [array_key_first($scope)=>[[]]];}
    public static function checkChannel($registry,array $s,array $row):?array{
        return $s['cid']===6?['tv'=>$s['tv'],'original'=>self::originalEditor($s)]:null;
    }
    public static function assertCurrent(...$args):void{}
    public static function page(...$args):string{return 'test';}
    public static function edit(array $s,array $plan,int $deadline,?array $binding):array{
        checkSplit($binding===self::checkChannel(null,$s,[]),'channel binding mixed');
        $tv=$s['tv'];checkSplit($deadline>time() && isset(TestChannels::$saved['telegram_ads']['pending'][$tv]),'intent');
        TestChannels::$calls[]=$tv;
        if((TestChannels::$fail[$tv]??null)==='preflight')throw new TelegramOriginalPreflight('read rights failed');
        if((TestChannels::$fail[$tv]??null)==='lost')throw new RuntimeException('lost reply');
        return TestChannels::$fail[$tv]??['http'=>200,'data'=>['ok'=>true]];
    }
    public static array $child=[];
    public static function evidence(...$args):array{return count($args)===1?self::$child:['digest',[]];}
    public static function observed($db,$s,$row,$plan,$reply,$at):int{
        tg279Need(($reply['data']['result']['exact']??false)===true,'different webhook');return 3;
    }
    public static function register($registry,$s,$row,$plan,$reply,$at):int{
        tg279Need($reply['http']===200 && !isset($reply['data']['result']),'bad reply');TestChannels::$registered[]=$s['tv'];return 2;
    }
}
$file=__DIR__.'/telegram-delivery.php';$src=file_get_contents($file);
$begin=strpos($src,'final class TelegramDelivery');
checkSplit($begin!==false,'missing delivery class');
$src=substr($src,$begin);
checkSplit(!preg_match('/\b(require|include)(_once)?\b|\bcurl_\w+\s*\(/',$src),'unexpected I/O');
eval('declare(strict_types=1);'.str_replace('__FILE__',var_export($file,true),$src));

function v2_data_db():object{return new stdClass();}
function price_vitrine_db_snapshot($db,$ids,$now):array{
    checkSplit($ids===array_keys(TelegramDeliveryRoutes::additional()),'incorrect ready scope');
    if(!empty(TestChannels::$fail['unavailable']))throw new RuntimeException('refuse whole head');
    $entries=[];
    foreach($ids as $i)if(!TestChannels::$partial||in_array($i,[61,102],true))$entries[$i]=['tv'=>$i];
    return ['generation'=>hash('sha256','test'),'entries'=>$entries];
}
function price_vitrine_telegram_item($tv,$entry,$public,$date,$now):array{
    if(($entry['tv']??null)!==$tv)throw new RuntimeException('missing ready row');
    return ['offers'=>[['price'=>120000]],'state'=>'observed','tourvisorHotelId'=>$tv];
}
function splitRun(array $fail,array $ads=[],bool $table=false):array{
    global $file;
    TestChannels::$calls=TestChannels::$registered=[];TestChannels::$fail=$fail;TestChannels::$paced=0;
    $state=['telegram_ads'=>$ads+['scope'=>'test','waiting'=>[61,62,63,101,102,103,104],
        'pending'=>[],'baseline'=>[],'confirmed'=>[],'held'=>[],'previous'=>[]],
        'nightly_cycle'=>['state'=>'started','native_receipt_sha256'=>'test','verify_bundle'=>hash_file('sha256',$file)]];
    TestChannels::$partial=$table;
    $out=['minima_sha256'=>hash('sha256','minimum'),'vitrine_generation'=>hash('sha256','test')];
    if(isset($fail['missing']))unset($out[$fail['missing']]);
    $lock=fopen('php://memory','r+b');
    try{
        TelegramDelivery::run($state,$lock,$out,static function(&$approval){$approval=['telegram_ads'=>true];return time()+300;},
            'test',['receipt_sha256'=>'test'],static function(bool $sent){if($sent)++TestChannels::$paced;},time()+300,[]);
    }finally{fclose($lock);}
    checkSplit(count(TestChannels::$calls)===TestChannels::$paced,'unpaced');
    return [$state['telegram_ads'],$out['telegram_ads'],$state];
}
foreach(['minima_sha256','vitrine_generation'] as $missing){
    try{splitRun(['missing'=>$missing]);throw new LogicException('missing ready proof admitted');}
    catch(RuntimeException $e){checkSplit($e->getMessage()==='missing_ready_proof' && !TestChannels::$calls,'missing ready proof');}
}
[$ads,$summary]=splitRun([],[],true);
checkSplit(TestChannels::$calls===[102,61] && $ads['waiting']===[62,63,101,103,104]
    && $summary['last_ready_deferred']===$ads['waiting'] && $summary['last_ready_generation']===hash('sha256','test'),'unverified table turn');
[$kept]=splitRun([],$ads,true);
checkSplit(!TestChannels::$calls && $kept['pending']===$ads['pending'] && $kept['waiting']===$ads['waiting'],'ready replay');
[$kept,$summary]=splitRun(['unavailable'=>true],$ads,true);
checkSplit(!TestChannels::$calls && $kept===$ads && $summary['ready_unavailable'],'table failed open');
// Time remaining at planning, after revalidation, and after the durable
// intent. A single price expiring must not consume the other channel's turn.
foreach([[66,64],[80,67,54]] as $left){
    [$ads,$summary]=splitRun(['expiry102'=>$left],['waiting'=>[102,61]],true);
    checkSplit(TestChannels::$calls===[61] && $ads['waiting']===[102]
        && !isset($ads['pending'][102]) && isset($ads['pending'][61]['registered'])
        && ($summary['skipped_stage'][102]??null)==='expiring','per-address expiry stranded another channel');
    checkSplit(TestChannels::$saved['telegram_ads']===$ads,'unexpected pending after expiry');
}
$invalid=['http'=>400,'transport_error'=>false,'data'=>['ok'=>false,'error_code'=>400,'description'=>'Bad Request: MESSAGE_ID_INVALID']];
[$ads,$out]=splitRun([61=>$invalid,62=>$invalid]);
checkSplit(TestChannels::$calls===[101,61,102,62,103,104],'channel pause or turn order');
checkSplit(TestChannels::$registered===[101,102,103,104] && $out['invalid_message']===[61,62] && $out['paused_channels']===[6],'false success');
checkSplit($ads['waiting']===[63] && $out['waiting_by_channel']===[10=>0,6=>1],'missing backlog');
checkSplit(isset($ads['pending'][61]['evidence'],$ads['pending'][62]['evidence']),'lost receipt');
splitRun([],$ads);
checkSplit(TestChannels::$calls===[63],'replayed pending or stranded channel');
splitRun([101=>$invalid],['next_channel'=>6]);
checkSplit(TestChannels::$calls===[61,101,62,102,63,103,104],'single rejection or saved cursor');
foreach([['http'=>429],['http'=>0],['transport_error'=>true]+$invalid,['data'=>['ok'=>false,'error_code'=>400]]+$invalid,
    ['data'=>['description'=>'Bad Request: MESSAGE_ID_INVALID extra']+$invalid['data']]+$invalid]as $reply){
    [$ads,$out,$state]=splitRun([101=>$reply]);
    checkSplit(TestChannels::$calls===[101]&&isset($ads['pending'][101])&&!isset($out['invalid_message']),'unproven rejection');
    if($reply['http']===429)checkSplit($state['telegram_retry_until']>time(),'global limit lost');
}
foreach(['lost',['http'=>0,'transport_error'=>true],['http'=>400],['http'=>502]] as $failure){
    [$ads,$out,$state]=splitRun([61=>$failure]);
    checkSplit(TestChannels::$calls===[101,61,102,103,104] && TestChannels::$registered===[101,102,103,104],'shared bot blocked');
    $stage=$failure==='lost'?'edit_unverified':'registration_unverified';
    checkSplit($out[$stage]===[61] && $out['paused_channels']===[6] && $out['unresolved']===[61],'missing isolation');
    checkSplit(!isset($state['telegram_retry_until']) && $ads['waiting']===[62,63],'false global limit');
    checkSplit(isset(TestChannels::$saved['telegram_ads']['pending'][61]) && !isset($ads['pending'][61]['registered']),'uncertain edit lost');
    splitRun([],TestChannels::$saved['telegram_ads']);
    checkSplit(TestChannels::$calls===[62,63],'replayed uncertain edit');
}
foreach([['http'=>429],['http'=>200,'data'=>['error_code'=>429,'parameters'=>['retry_after'=>73]]]] as $failure){
    $start=time();
    [$ads,$out,$state]=splitRun([61=>$failure]);
    checkSplit(TestChannels::$calls===[101,61] && isset($ads['pending'][61]['evidence']),'publisher 429 ignored');
    checkSplit($state['telegram_retry_until']>=$start+($failure['http']===429?61:74),'publisher retry lost');
}
echo "Channel split, FIFO cursor, durable rejection, resume and global stops OK\n";

foreach([true,false] as $same){
    [$ads,$out]=splitRun([61=>['http'=>200,'data'=>['ok'=>true,'result'=>['exact'=>$same]]]]);
    checkSplit(TestChannels::$calls===($same?[101,61,102,62,103,63,104]:[101,61,102,103,104]),'event handling');
    checkSplit(($ads['pending'][61]['registered']??null)===($same?3:null),'unexpected registration');
    checkSplit(isset($out['already_observed'])===$same && isset($out['paused_channels'])!==$same,'wrong pause');
    splitRun([],$ads);
    checkSplit(!in_array(61,TestChannels::$calls,true),'replayed accepted reply');
}

$scope=TelegramDeliveryRoutes::additional();
$scope[62]['previous_price']=false;
$scope[63]['previous_price']=true;
$split=TelegramDelivery::queues([61,101,102,62,63],$scope,[],[]);
checkSplit(array_keys($split[6])===[62,61,63] && array_keys($split[10])===[101,102],'copy fairness');
checkSplit(TelegramDelivery::nextTurn($split,[62=>true],[6=>0,10=>0],6)===[61,10],'copy replay after refresh');

$pair=[61=>true,62=>true,63=>true,64=>true];
checkSplit(array_keys(TelegramDelivery::pairedTurn($pair,[99,64,63],[99=>[],64=>[],63=>[]],[64=>[]]))===[61,63,62,64],'only eligible paired copy after oldest');
checkSplit(TelegramDelivery::pairedTurn($pair,[61,64],[61=>[],64=>[]],[])===$pair,'oldest already paired');
checkSplit(TelegramDelivery::pairedTurn($pair,[99,64],[99=>[]],[])===$pair,'absent and unrelated copies');
checkSplit(TelegramDelivery::pairedTurn($pair,[64],[64=>[]],[64=>[]])===$pair,'pending copy cannot advance');

$after=TelegramDelivery::afterRefusal($split[6],$scope,[63=>[],101=>[],999=>[]],true);
checkSplit(array_keys($after)===[63,61,62],'prior confirmed or unapproved id');
checkSplit(array_keys(TelegramDelivery::afterRefusal($after,$scope,[63=>[]],true))===[63,61,62],'refresh fairness');
checkSplit(array_keys(TelegramDelivery::afterRefusal([61=>true,62=>true,63=>true],$scope,[],false))===[62,63,61],'reverse group');
[$ads,$out]=splitRun([61=>$invalid,62=>$invalid],['confirmed'=>[63=>['version'=>2]]]);
checkSplit(TestChannels::$calls===[101,61,102,63,103,62,104],'unrelated known post stranded');
checkSplit($out['invalid_message']===[61,62] && empty($out['paused_channels']),'registered success did not break the rejection streak');
checkSplit(isset($ads['pending'][61]['evidence'],$ads['pending'][62]['evidence'],$ads['pending'][63]['registered']),'partial result lost');
splitRun([],$ads);
checkSplit(TestChannels::$calls===[],'replayed after refusal');

// Neither a success in the other channel nor a change of turn breaks a local streak.
foreach([['http'=>200,'data'=>['result'=>['exact'=>true]]],['http'=>200,'data'=>['ok'=>true]]] as $success){
    [$ads,$out]=splitRun([61=>$invalid,62=>$success,63=>$invalid]);
    checkSplit(TestChannels::$calls===[101,61,102,62,103,63,104] && empty($out['paused_channels']),'isolated refusal paused channel');
    checkSplit(isset($ads['pending'][62]['registered']) && $out['invalid_message']===[61,63],'unproven ack or missing rejection');
    splitRun([],$ads);
    checkSplit(TestChannels::$calls===[],'retry after separated refusals');
}
[$ads,$out]=splitRun([101=>$invalid,103=>$invalid]);
checkSplit($out['paused_channels']===[10] && !in_array(104,TestChannels::$calls,true),'other publisher policy changed');

$ranked=$scope;
foreach([61=>1101,62=>1802,63=>405] as $tv=>$mid)$ranked[$tv]['mid']=$mid;
checkSplit(array_keys(TelegramDelivery::afterRefusal($split[6],$ranked,[63=>[],101=>[],999=>[]],true))===[63,62,61],'message recency must not exclude older posts or bypass receipts');
checkSplit(array_keys(TelegramDelivery::afterRefusal($split[6],$ranked,[],false))===[62,61,63],'unproven recency order');
echo "Independent refusal streaks, receipt priority and no replay OK\n";

// A transport failure on the shared original bot must stop both channels.
TelegramDeliveryStore::$shared=true;
[$ads,$out,$state]=splitRun([61=>'lost']);
checkSplit(TestChannels::$calls===[101,61] && $out['unresolved']===[61],'original publisher failure ignored');
checkSplit(isset($ads['pending'][61]) && $state['telegram_retry_until']>time(),'original intent not protected');
splitRun([],$ads);
checkSplit(!in_array(61,TestChannels::$calls,true),'replayed uncertain original edit');
echo "Original publisher guarded across both channels OK\n";

[$ads,$out]=splitRun([61=>'preflight']);
checkSplit(TestChannels::$calls===[101,61] && $out['skipped']===[61],'preflight not stopped');
checkSplit(!isset($ads['pending'][61]) && in_array(61,$ads['waiting'],true),'false pending');
checkSplit(TestChannels::$saved['telegram_ads']===$ads,'preflight not saved');
[$ads,$out]=splitRun([61=>$invalid],['confirmed'=>[63=>['version'=>2]]]);
checkSplit(TestChannels::$calls===[101,61,102,63,103,62,104],'refusal stranded a confirmed address');
[$ads,$out]=splitRun([]);
checkSplit(TestChannels::$calls===[101,61,102,62,103,63,104],'original publisher order');

// Two historical addresses repeatedly fail before transport. The untouched
// address is older on the second receipt and must get its turn. A third
// pass must not replay the now-pending success.
$blocked=[61=>'preflight',62=>'preflight'];
[$ads]=splitRun($blocked,['waiting'=>[61,63,62]]);
checkSplit(TestChannels::$calls===[61] && $ads['waiting']===[63,62,61],'preflight must yield');
[$ads]=splitRun($blocked,$ads);
checkSplit(TestChannels::$calls===[63,62] && isset($ads['pending'][63]['registered']),'historical priority starved FIFO');
splitRun($blocked,$ads);
checkSplit(TestChannels::$calls===[61],'resumed queue replayed a pending edit');

// Negative responses are per-message and per-receipt. Never use an ambiguous
// provider response, an earlier observation, a new destination or a second actor.
// The original step3 roster does not carry publication or version IDs. Load it
// unchanged so a manufactured binding cannot mask a permanently skipped row.
require_once __DIR__.'/telegram-roster.php';
foreach([[106,928,3734,true,'b4e9362515c801dad68b1f6fa8e585c9db8ffeb3679c1c47e171a095952b7d5c'],
         [8892,1593,4557,false,'ad1ccee68c970dbaba4cb1ad48e9f8ff640d14d94aa42d26fd04ee133b77b212'],
         [102203,1315,4646,false,'e9d467d62addae85cb91b9fc2477c65ebfa8eb16b586544616c9b480aedcca7f'],
         [229,1136,4527,false,'da4fb8eec7fde4f72515808f8b5d7520a884632a0f35903ad1ad9b65dff4291c']] as [$tv,$mid,$pub,$copy,$receipt]){
    $s=['cid'=>6,'tv'=>$tv,'publication'=>$pub,'mid'=>$mid,'url'=>'https://t.me/anytour/'.$mid];
    if($copy)$s['previous_price']=false;
    else {
        $s=TelegramPriceRoster::all()[$tv];
        checkSplit($s['group']==='step3_227' && $s['mid']===$mid && $s['publication']===null && $s['version']===null,'real step3 shape');
    }
    TelegramDeliveryRoutes::$candidate=[$tv=>$s];
    TelegramDeliveryStore::$shared=$copy;
    $now=time();
    $old=['tv'=>$tv,'mid'=>$mid,'publication_id'=>$pub,'version_id'=>2,'source_hash'=>'verified',
        'binding_sha256'=>'pin','media'=>'photo','photo'=>'ref','reply_markup'=>['button'],'caption_entities'=>[],
        'record_id'=>str_repeat('a',64),'caption'=>'old','observed_at'=>gmdate('c',$now-120)];
    $old['hash']=tg279Hash($old);
    $prior=['tv'=>$tv,'url'=>$s['url'],'publication_id'=>$pub,'plan'=>$old['hash'],'receipt'=>$receipt,
        'at'=>($now-90)*1000,'evidence'=>str_repeat('e',64),'checked'=>$now];
    $next=['hash'=>'new','record_id'=>str_repeat('b',64),'caption'=>'later','observed_at'=>gmdate('c',$now-30),
        'expires_at'=>gmdate('c',$now+300)]+$old;
    $initial=['pending'=>[$tv=>$prior],'waiting'=>[]];
    TelegramDeliveryStore::$child=[$prior['evidence'],[$old,$invalid]];
    TelegramPricePreview::$next=$next;
    foreach([['mid'=>$mid+1],['cid'=>10],['publication'=>1],['url'=>$s['url'].'0'],['hold'=>'hold']] as $bad){
        TelegramDeliveryRoutes::$candidate=[$tv=>$bad+$s];
        [$r]=splitRun([],$initial);
        checkSplit(!TestChannels::$calls && $r['pending']===$initial['pending'],'changed destination advanced');
    }
    if(!$copy){
        foreach([['publication'=>$pub]+$s,['version'=>2]+$s,['button'=>'other']+$s,['group'=>'wave1_20']+$s,
            ['previous_price'=>false]+$s,array_diff_key($s,['publication'=>true]),array_diff_key($s,['version'=>true])] as $bad){
            TelegramDeliveryRoutes::$candidate=[$tv=>$bad];
            [$r]=splitRun([],$initial);
            checkSplit(!TestChannels::$calls && $r['pending']===$initial['pending'],'changed step3 roster advanced');
        }
    }
    TelegramDeliveryRoutes::$candidate=[$tv=>$s];
    foreach([['receipt'=>'other'],['registered'=>2],['evidence'=>null],['url'=>$s['url'].'0'],['tv'=>1],['publication_id'=>1]] as $bad){
        $test=['pending'=>[$tv=>$bad+$prior]]+$initial;
        [$r]=splitRun([],$test);
        checkSplit(!TestChannels::$calls && $r['pending']===$test['pending'],'ambiguous intent advanced');
    }
    foreach([['http'=>429],['transport_error'=>true],['data'=>['parameters'=>[]]+$invalid['data']],
        ['data'=>['result'=>[]]+$invalid['data']]] as $bad){
        TelegramDeliveryStore::$child=[$prior['evidence'],[$old,$bad+$invalid]];
        [$r]=splitRun([],$initial);
        checkSplit(!TestChannels::$calls && $r['pending']===$initial['pending'],'unknown outcome advanced');
    }
    TelegramDeliveryStore::$child=[$prior['evidence'],[$old,$invalid]];
    foreach(['tv','mid','publication_id','version_id','source_hash','binding_sha256','media','photo','reply_markup','caption_entities',
        'record_id','observed_at','caption'] as $name){
        TelegramPricePreview::$next=[$name=>in_array($name,['record_id','observed_at','caption'],true)?$old[$name]:'tampered']+$next;
        [$r]=splitRun([],$initial);
        checkSplit(!TestChannels::$calls && $r['pending']===$initial['pending'] && empty($r['declined']),'invalid successor '.$name);
    }
    TelegramPricePreview::$next=$next;
    [$r]=splitRun([$tv=>'preflight'],$initial);
    checkSplit($r['pending']===$initial['pending'] && empty($r['declined']),'prior not restored');
    foreach(['lost',$invalid,['http'=>200,'data'=>['ok'=>true]]] as $reply){
        [$r,$summary]=splitRun([$tv=>$reply],$initial);
        checkSplit(TestChannels::$calls===[$tv] && $r['declined'][$tv]===$prior && $r['pending'][$tv]['plan']==='new'
            && $summary['new_observation_after_refusal']===[$tv],'lost refusal or second request');
        splitRun([],TestChannels::$saved['telegram_ads']);
        checkSplit(!TestChannels::$calls,'successor replay');
    }
}
echo "Only a distinct approved observation can supersede an exact negative, once per destination\n";
