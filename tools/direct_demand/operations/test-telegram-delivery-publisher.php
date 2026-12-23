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
    public function verifyChannel(array $channel):array{return ['state'=>'ready'];}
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
foreach([8892,102203] as $tv){
    $s=$scope[$tv];
    $row=['publication_id'=>1,'version_id'=>2,'source_key'=>'fixture','source_id'=>2,'config_version'=>2,
        'start_payload'=>'test','snapshot_json'=>'{}','receipt_json'=>'{}','external_message_id'=>(string)$s['mid'],
        'state'=>'sent','busy'=>0,'channel_active'=>1,'source_active'=>1];
    ConversationDb::$row=$row;
    $registry=new ChannelPostRegistryService($row+['project_key'=>'anytour','platform'=>'telegram',
        'bot_key'=>'anyru_bot','channel_id'=>'-1001845835645','channel'=>[],'snapshot'=>['post_url'=>$s['url']]]);
    $body=['caption'=>'Test','caption_entities'=>[],'reply_markup'=>['inline_keyboard'=>[[[
        'text'=>'Test','url'=>'https://t.me/anyru_bot?start=test']]]]];
    $plan=$body+['tv'=>$tv,'mid'=>$s['mid'],'publication_id'=>1,'version_id'=>2,'photo'=>'fixture',
        'source_hash'=>tg279Source($s,$row,'fixture'),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+500)];
    $plan['hash']=tg279Hash($plan);
    $deadline=time()+490;
    $pre=fn()=>TelegramDeliveryStore::checkChannel($registry,$s,$row);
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
