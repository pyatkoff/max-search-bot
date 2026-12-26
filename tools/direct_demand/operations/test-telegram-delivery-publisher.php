<?php
declare(strict_types=1);
// No server bootstrap, credentials, database or Telegram requests.
require_once __DIR__.'/telegram-delivery-store.php';

function checkPublisher(bool $ok):void{if(!$ok)throw new LogicException('publisher assertion failed');}
function rejectedPublisher(callable $fn):void{
    try{$fn();}catch(RuntimeException){return;}
    throw new LogicException('publisher rejection missing');
}
function price_editor_tg(...$args):array{throw new LogicException('entry bot fallback');}

final class FixtureStatement extends PDOStatement{
    private bool $read=false;
    public static array $owners=[['id'=>2,'login'=>'Manager']];
    public function __construct(){}
    public function execute(?array $params=null):bool{return true;}
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args):array{return self::$owners;}
    public function closeCursor():bool{return true;}
    public function fetch(int $mode=PDO::FETCH_DEFAULT,int $cursorOrientation=PDO::FETCH_ORI_NEXT,int $cursorOffset=0):mixed{
        if($this->read)return false;
        $this->read=true;
        return ConversationDb::$row;
    }
}
final class ConversationDb extends PDO{
    public static array $row;
    private bool $active=false;
    public static function connection():self{return new self();}
    public function __construct(){}
    public function prepare(string $query,array $options=[]):PDOStatement|false{return new FixtureStatement();}
    public function beginTransaction():bool{return $this->active=true;}
    public function rollBack():bool{$this->active=false;return true;}
    public function commit():bool{$this->active=false;return true;}
    public function inTransaction():bool{return $this->active;}
    public function getAttribute(int $attribute):mixed{return 'mysql';}
    public function exec(string $statement):int|false{return 0;}
}
final class ChannelPostRegistryService{
    public function __construct(private array $p){}
    public function publication(int $id):array{return $this->p;}
}
final class ChannelPostButtonTransport{
    public static bool $rights=true;
    public function __construct(private mixed $request=null){}
    public function verifyPublisher(array $channel,array $binding):array{
        checkPublisher(is_callable($this->request)&&$binding['username']==='ANYTOURBOT_bot');
        return ['state'=>self::$rights?'ready':'denied','receipt'=>['write_attempts'=>0]];
    }
    public function verifyChannel(array $channel):array{
        checkPublisher(($channel['bot_key']??'')==='anyru_bot');
        if($this->request)($this->request)('telegram','POST','getChat',[],['chat_id'=>$channel['channel_id']]);
        return ['state'=>self::$rights?'ready':'denied','receipt'=>['write_attempts'=>0]];
    }
}
final class AnyTourPublisherBotConnection{
    public static int $version=1;
    public static array $calls=[];
    public function status(int $actor):array{
        checkPublisher($actor===2);
        return ['configured'=>true,'username'=>'ANYTOURBOT_bot','version'=>self::$version,'bot_id'=>'1234567'];
    }
    private function binding():array{return ['username'=>'ANYTOURBOT_bot','bot_id'=>'1234567','credential_version'=>self::$version];}
    public function withPublisher(int $actor,int $version,callable $read):array{
        return $read($this->binding(),static function(){throw new LogicException('unexpected write');});
    }
    public function withPublisherPriceCaption(int $actor,int $version,array $exact,callable $edit):array{
        checkPublisher($actor===2&&$version===1);
        return $edit($this->binding(),static function(...$args)use($exact){
            checkPublisher($args===['telegram','POST','editMessageCaption',[],$exact]);
            self::$calls[]=$exact;
            return ['http'=>400,'transport_error'=>false,'data'=>['error_code'=>400,'ok'=>false,'description'=>'Bad Request: MESSAGE_ID_INVALID']];
        });
    }
}
$scope=TelegramDeliveryRoutes::additional();
foreach([229=>4527,8892=>4557,102203=>4646] as $tv=>$pub){
    $s=$scope[$tv];
    $row=['publication_id'=>$pub,'version_id'=>2,'source_key'=>'fixture','source_id'=>2,'config_version'=>2,
        'start_payload'=>'test','snapshot_json'=>'{}','receipt_json'=>'{}','external_message_id'=>(string)$s['mid'],
        'state'=>'sent','busy'=>0,'channel_active'=>1,'source_active'=>1];
    ConversationDb::$row=$row;
    $registry=new ChannelPostRegistryService($row+['project_key'=>'anytour','platform'=>'telegram',
        'bot_key'=>'anyru_bot','channel_id'=>'-1001845835645','channel'=>[],'snapshot'=>['post_url'=>$s['url']]]);
    $body=['caption'=>'Test','caption_entities'=>[],'reply_markup'=>['inline_keyboard'=>[[[
        'text'=>'Test','url'=>'https://t.me/anyru_bot?start=test']]]]];
    $plan=$body+['tv'=>$tv,'mid'=>$s['mid'],'publication_id'=>$pub,'version_id'=>2,'photo'=>'fixture',
        'source_hash'=>tg279Source($s,$row,'fixture'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+500)];
    $plan['hash']=tg279Hash($plan);
    $deadline=time()+490;
    $pre=fn()=>TelegramDeliveryStore::checkChannel($registry,$s,$row);
    checkPublisher($s===TelegramPriceRoster::all()[$tv]&&$s['group']==='step3_227'&&$s['publication']===null&&$s['version']===null);
    checkPublisher(!TelegramDeliveryStore::originalEditor($s));
    $one=FixtureStatement::$owners;
    foreach([[],array_merge($one,$one),[['id'=>2,'login'=>'manager']],[['id'=>2,'login'=>'MANAGER']],
        [['id'=>99,'login'=>'Manager']]] as $wrong){
        FixtureStatement::$owners=$wrong;
        rejectedPublisher($pre);
    }
    FixtureStatement::$owners=$one;
    ChannelPostButtonTransport::$rights=false;
    rejectedPublisher($pre);
    ChannelPostButtonTransport::$rights=true;
    $lease=$pre();
    $run=fn()=>TelegramDeliveryStore::edit($s,$plan,$deadline,$lease);
    rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,$plan,$deadline));
    rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,$plan,time()+25,$lease));
    rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,['caption'=>'changed']+$plan,$deadline,$lease));
    rejectedPublisher(fn()=>TelegramDeliveryStore::edit(['url'=>'other']+$s,$plan,$deadline,$lease));
    AnyTourPublisherBotConnection::$version=2;
    rejectedPublisher($run);
    AnyTourPublisherBotConnection::$version=1;
    ChannelPostButtonTransport::$rights=false;
    rejectedPublisher($run);
    ChannelPostButtonTransport::$rights=true;
    foreach(['publication_id','version_id','config_version','source_id','external_message_id','start_payload','snapshot_json','receipt_json','source_key'] as $field){
        ConversationDb::$row[$field]=is_int($row[$field])?$row[$field]+1:$row[$field].'x';
        rejectedPublisher($run);
        ConversationDb::$row=$row;
    }
    foreach(['publication_id','version_id'] as $field){
        $wrong=$plan;unset($wrong['hash']);$wrong[$field]++;$wrong['hash']=tg279Hash($wrong);
        rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,$wrong,$deadline,$lease));
    }
    foreach(['channel_active','source_active'] as $field){
        ConversationDb::$row[$field]=0;
        rejectedPublisher($run);
        ConversationDb::$row=$row;
    }
    rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,$plan,$deadline,['original'=>true]+$lease));
    ConversationDb::$row['busy']=1;
    rejectedPublisher($run);
    ConversationDb::$row=$row;
    checkPublisher(AnyTourPublisherBotConnection::$calls===[]);
    $response=$run();
    checkPublisher($response['http']===400 && $response['transport_error']===false);
    checkPublisher(AnyTourPublisherBotConnection::$calls===[['chat_id'=>'-1001845835645','message_id'=>$s['mid']]+$body]);
    AnyTourPublisherBotConnection::$calls=[];
}
echo "PRICE publisher isolation, version, rights, expiry, body and row recheck passed\n";

// A migrated post with a verified edit by the original bot. Never try a second bot.
final class TelegramPriceCaption{
    public static bool $allowed=true;
    public static function allows(array $body):bool{
        return self::$allowed && ($body['chat_id']??null)==='-1001845835645' && ($body['message_id']??null)===905;
    }
}
final class ChannelPostApiTransport{
    public static array $calls=[];
    public static string $name='anytour';
    public static function buttonRequest(string $platform,string $method,string $path,array $query,?array $body):array{
        checkPublisher($path==='getChat' && $body===['chat_id'=>'-1001845835645']);
        return ['data'=>['result'=>['username'=>self::$name]]];
    }
    public static function captionRequest(string $platform,string $channel,string $mid,array $body):array{
        self::$calls[]=[$platform,$channel,$mid,$body];
        return ['http'=>400,'transport_error'=>false,'data'=>['error_code'=>400,'ok'=>false,'description'=>'Bad Request: MESSAGE_ID_INVALID']];
    }
}
$tv=139;
$s=$scope[$tv];
checkPublisher($s['mid']===905 && $s['publication']===3725 && $s['group']==='moved');
$row['publication_id']=$s['publication'];
$row['external_message_id']='905';
ConversationDb::$row=$row;
$channel=['platform'=>'telegram','bot_key'=>'anyru_bot','canonical_bot_username'=>'anyru_bot',
    'channel_id'=>'-1001845835645','bot_url'=>'https://t.me/anyru_bot'];
$record=$row+['project_key'=>'anytour','platform'=>'telegram','channel_id'=>$channel['channel_id'],
    'bot_key'=>'anyru_bot','channel'=>$channel,'snapshot'=>['post_url'=>$s['url']]];
$registry=new ChannelPostRegistryService($record);
$plan=$body+['tv'=>$tv,'mid'=>905,'publication_id'=>3725,'version_id'=>2,'photo'=>'fixture',
    'source_hash'=>tg279Source($s,$row,'fixture'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+500)];
$plan['hash']=tg279Hash($plan);
$lease=TelegramDeliveryStore::checkChannel($registry,$s,$row);
checkPublisher(($lease['original']??false)===true);
$original=fn()=>TelegramDeliveryStore::edit($s,$plan,$deadline,$lease);
rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,$plan,$deadline,['original'=>false]+$lease));
rejectedPublisher(fn()=>TelegramDeliveryStore::edit($s,$plan,time()+25,$lease));
rejectedPublisher(fn()=>TelegramDeliveryStore::checkChannel($registry,$s,['publication_id'=>3726]+$row));
rejectedPublisher(fn()=>TelegramDeliveryStore::checkChannel($registry,['mid'=>906]+$s,$row));
$bad=$record;
$bad['channel']['canonical_bot_username']='other';
rejectedPublisher(fn()=>TelegramDeliveryStore::checkChannel(new ChannelPostRegistryService($bad),$s,$row));
ChannelPostApiTransport::$name='other';
rejectedPublisher($original);
rejectedPublisher(fn()=>TelegramDeliveryStore::checkChannel($registry,$s,$row));
ChannelPostApiTransport::$name='anytour';
TelegramPriceCaption::$allowed=false;
rejectedPublisher($original);
TelegramPriceCaption::$allowed=true;
ChannelPostButtonTransport::$rights=false;
rejectedPublisher($original);
rejectedPublisher(fn()=>TelegramDeliveryStore::checkChannel($registry,$s,$row));
ChannelPostButtonTransport::$rights=true;
ConversationDb::$row['busy']=1;
rejectedPublisher($original);
ConversationDb::$row=$row;
checkPublisher(ChannelPostApiTransport::$calls===[] && AnyTourPublisherBotConnection::$calls===[]);
checkPublisher($original()['http']===400);
checkPublisher(ChannelPostApiTransport::$calls===[['telegram','-1001845835645','905',$body]]);
checkPublisher(AnyTourPublisherBotConnection::$calls===[]);
echo "PRICE exact original publisher and denial without fallback passed\n";

// Keep the approved editor bound to the exact channel message and publication.
foreach([106,109,114,125,133,140,150,206,218,232,246,247,272,325,352,418,454,1074,1221,1439,12112,28581,91404] as $tv){
    checkPublisher(TelegramDeliveryStore::originalEditor($scope[$tv]));
    rejectedPublisher(fn()=>TelegramDeliveryStore::originalEditor(['mid'=>0]+$scope[$tv]));
    rejectedPublisher(fn()=>TelegramDeliveryStore::originalEditor(['cid'=>10]+$scope[$tv]));
}
foreach([8892,229,102203,3405,118475] as $tv)checkPublisher(!TelegramDeliveryStore::originalEditor($scope[$tv]));
