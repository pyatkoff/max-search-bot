<?php
declare(strict_types=1);
// Two independent PHP processes, one disposable DB and the existing native CAS.
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$mode=$argv[1]??'';
$dsn=getenv('CHANNEL_POST_TEST_MYSQL_DSN');
if(!in_array($mode,['app','capsule'],true)||$dsn!=='mysql:host=127.0.0.1;port=3306;dbname=channel_post_registry_test;charset=utf8mb4'
    ||getenv('CHANNEL_POST_TEST_MYSQL_USER')!=='root'||getenv('CHANNEL_POST_TEST_MYSQL_PASSWORD')!=='post-context-test-only'
    ||function_exists('curl_init')||ini_get('allow_url_fopen')!=='0')throw new RuntimeException('isolated_peer_required');
$root=dirname(__DIR__,2);
require_once $root.'/services/ChannelPostRegistryService.php';
require_once $root.'/services/ChannelPostButtonTransport.php';
$pdo=new PDO($dsn,'root','post-context-test-only',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
if($pdo->query('SELECT DATABASE()')->fetchColumn()!=='channel_post_registry_test')throw new RuntimeException('wrong_fixture_database');
$registry=new ChannelPostRegistryService($pdo);
$checks=0;
function peerCheck(bool $ok,string $label):void {
    global $checks;
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    $checks++;echo 'PASS '.$label.PHP_EOL;
}
foreach(['max'=>['price_trace_max_bot','PriceTraceNormal','PriceTraceUnknown'],
          'telegram'=>['price_trace_tg_bot','99101','99102']] as $platform=>[$bot,$normalMid,$unknownMid]){
    $lookup=$pdo->prepare('SELECT pp.id FROM post_publications pp JOIN post_channels pc ON pc.id=pp.post_channel_id WHERE pc.platform=? AND pc.bot_key=? AND pp.external_message_id=?');
    $find=static function(string $mid)use($lookup,$registry,$platform,$bot):array {
        $lookup->execute([$platform,$bot,$mid]);$ids=$lookup->fetchAll(PDO::FETCH_COLUMN);$lookup->closeCursor();
        if(count($ids)!==1)throw new RuntimeException('fixture_identity_missing');
        $p=$registry->publication((int)$ids[0]);
        if(!is_array($p)||$p['project_key']!=='anytour'||$p['external_message_id']!==$mid)
            throw new RuntimeException('fixture_identity_changed');
        return $p;
    };
    $unknown=$find($unknownMid);
    peerCheck($unknown['state']==='unknown'&&$unknown['write_attempts']===1&&
        $registry->claimPublication($unknown['publication_id'],$unknown['version_id'])===null,
        $mode.' '.$platform.' cannot claim other process ambiguous write as new');
    $p=$find($normalMid);
    if($mode==='app'){
        peerCheck($p['state']==='sent'&&$p['snapshot']['text']==='Fixture new price 90000',
            'APP reads exact capsule successor '.$platform);
        $before=$p;
        $snapshot=$p['snapshot'];$snapshot['text']='Fixture APP successor';
        $snapshot['metadata']['source_event_id']='price-capsule-app-peer-'.$platform;
        $snapshot['metadata']['source_revision_ms']='1796000003000';
        $snapshot['content_hash']=ChannelPostIncomingAdapter::contentFingerprint($snapshot,'',(string)$p['channel']['bot_url']);
        $p=$registry->registerPublication('anytour',$platform,$bot,$p['channel_id'],$normalMid,$snapshot);
        peerCheck(is_array($p)&&$p['publication_id']===$before['publication_id']&&$p['version_id']!==$before['version_id']
            &&$p['start_payload']===$before['start_payload']&&$p['state']==='pending','APP creates next immutable version '.$platform);
        $claim=$registry->claimPublication($p['publication_id'],$p['version_id']);
        peerCheck(is_array($claim)&&$registry->markExternalWriteStarted($p['publication_id'],$p['version_id'],$claim['claim_token'])
            &&$registry->finishPublication($p['publication_id'],$p['version_id'],$claim['claim_token'],'unknown','fixture_lost_ack',['write_attempts'=>1]),
            'APP durable ambiguous write '.$platform);
    }else{
        peerCheck($p['state']==='unknown'&&$p['write_attempts']===1&&$p['snapshot']['text']==='Fixture APP successor'
            &&$registry->resolveToken('anytour',$platform,$bot,$p['start_payload'])['version_id']===$p['version_id'],
            'capsule reads exact APP successor '.$platform);
        peerCheck($registry->claimPublication($p['publication_id'],$p['version_id'])===null,'capsule refuses new claim '.$platform);
        $claim=$registry->claimPublication($p['publication_id'],$p['version_id'],true);
        peerCheck(is_array($claim)&&$claim['reconcile_only']===true
            &&!$registry->markExternalWriteStarted($p['publication_id'],$p['version_id'],$claim['claim_token'])
            &&$registry->finishPublication($p['publication_id'],$p['version_id'],$claim['claim_token'],'unknown','fixture_reconcile_only',['write_attempts'=>1]),
            'capsule reconciliation cannot replay APP write '.$platform);
    }
}
echo 'PRICE_CAPSULE_PEER_OK mode='.$mode.' checks='.$checks.' production_writes=0'.PHP_EOL;
