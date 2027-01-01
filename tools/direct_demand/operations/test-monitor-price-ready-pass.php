<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-ready-pass.php';
function ready_reject(Closure $f):void{
    try{$f();}catch(RuntimeException){return;}
    throw new RuntimeException('unexpected_acceptance');
}
$hotel=json_decode(file_get_contents(__DIR__.'/monitor-price-six-20261111-handoff.json'),true)['hotels'][0];
$tv=(int)$hotel['tourvisorHotelId'];$snapshot=$hotel['source'];$now=strtotime($snapshot['generatedAt']);
$minimum=monitor_price_observation($snapshot,$tv,$now);
$ids=[$tv,18392001,18392002];
$rows=[$tv=>['snapshot'=>$snapshot,'minimum'=>$minimum],18392001=>null,18392002=>['deferred'=>'no_fresh_observation']];
$generation=str_repeat('a',64);
$pinned=['generation'=>$generation,'source_epoch'=>$now-30,'entries'=>$rows];
$calls=0;
$read=static function(array $scope,int $clock)use(&$calls,$ids,$now,$pinned):array{
    $calls++;$sorted=$ids;sort($sorted,SORT_NUMERIC);
    monitor_price_require($scope===$sorted&&$clock===$now,'scope_changed');
    return $pinned;
};
$result=price_ready_pass_prepare($ids,$now,$now+3600,$read);
$r=$result['receipt'];
monitor_price_require($calls===1&&$result['offers']===1&&$result['unread']===1
    &&$result['entries']===$rows&&$r['kind']==='ready-generation-v2'
    &&$r['deadline']===$now+870&&$r['admit_until']===$now+810
    &&!isset($r['collector_run_id'],$r['native_receipt_sha256'],$r['collection_started_at'])
    &&str_starts_with(price_ready_pass_slot($r),'ready-v2:'),'ready_path_not_independent');
$bad=$r;$bad['generation']=str_repeat('b',64);ready_reject(fn()=>price_ready_pass_slot($bad));
foreach(['generation','source_epoch','entries'] as $field){
    $bad=$pinned;
    $bad[$field]=match($field){'generation'=>'native-top500:bad','source_epoch'=>$now-901,'entries'=>array_slice($rows,1,null,true)};
    ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+3600,fn()=> $bad));
}
$bad=$pinned;$bad['entries'][$tv]['minimum']['price']++;ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+3600,fn()=> $bad));
ready_reject(fn()=>price_ready_pass_prepare([$tv,$tv],$now,$now+3600,$read));
ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+60,$read));
$bad=$pinned;$bad['entries'][$tv]=null;ready_reject(fn()=>price_ready_pass_prepare($ids,$now,$now+3600,fn()=> $bad));
// The owner may revoke the independent lane without touching native authority.
$main=['object'=>['sha'=>str_repeat('b',40)]];
$policy=['state'=>'active','scope'=>'existing-telegram-only-and-read-only-feeds',
    'roster_sha256'=>price_ready_pass_scope($ids),'routes_sha256'=>str_repeat('e',64),
    'max_post_writes'=>0,'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+1000)];
$line='PRICE_READY_POLICY '.json_encode($policy,JSON_THROW_ON_ERROR);
$handoff=['user'=>['login'=>'pyatkoff','id'=>226193297],'body'=>$line];
$binding=['workflow_sha'=>$main['object']['sha'],'policy_sha256'=>hash('sha256',$line),
    'roster_sha256'=>$policy['roster_sha256'],'routes_sha256'=>$policy['routes_sha256']];
monitor_price_require(price_ready_pass_permit($handoff,$main,$binding,$now)===$now+1000,'owner_policy');
foreach(['state'=>'revoked','scope'=>'native-top500-price','max_post_writes'=>1,'routes_sha256'=>str_repeat('c',64),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now)] as $key=>$value){
    $change=$policy;$change[$key]=$value;$bad=$handoff;$bad['body']='PRICE_READY_POLICY '.json_encode($change,JSON_THROW_ON_ERROR);
    $bind=$binding;$bind['policy_sha256']=hash('sha256',$bad['body']);
    ready_reject(fn()=>price_ready_pass_permit($bad,$main,$bind,$now));
}
$bad=$handoff;$bad['body']='PRICE_NATIVE_POLICY '.json_encode($policy,JSON_THROW_ON_ERROR);
ready_reject(fn()=>price_ready_pass_permit($bad,$main,$binding,$now));
$bad=$handoff;$bad['body'].="\n".$line;ready_reject(fn()=>price_ready_pass_permit($bad,$main,$binding,$now));
// Native scope proof allows only a verified unchanged publisher release at an actual new ref.
$scopeFiles=['.github/workflows/price-ready-independent.yml'=>str_repeat('4',64),'scripts/deploy/native_ready_writer.py'=>str_repeat('2',64),'scripts/deploy/price_publication.sh'=>str_repeat('5',64),'scripts/deploy/price_publisher_relay.py'=>str_repeat('6',64),'scripts/deploy/price_ready_relay.py'=>str_repeat('3',64)];
$scopeDigest=price_ready_pass_digest($scopeFiles);
$scopedBinding=$binding+['source_scope_sha256'=>$scopeDigest,'installed_bundle'=>str_repeat('1',64),'installed_writer'=>str_repeat('2',64),'installed_relay'=>str_repeat('3',64)];
$actualHead=str_repeat('c',40);
$scopedMain=['object'=>['sha'=>$actualHead],'price_scope'=>['kind'=>'ready-native-scoped-v1','head'=>$actualHead,'scope_sha256'=>$scopeDigest,'bundle'=>str_repeat('1',64),'files'=>$scopeFiles]];
monitor_price_require(price_ready_pass_permit($handoff,$scopedMain,$scopedBinding,$now)===$now+1000,'unrelated_main_change_with_same_scope');
ready_reject(fn()=>price_ready_pass_permit($handoff,$scopedMain,$binding,$now));
foreach(['head','scope_sha256','bundle'] as $field){$bad=$scopedMain;$bad['price_scope'][$field]=str_repeat('f',64);ready_reject(fn()=>price_ready_pass_permit($handoff,$bad,$scopedBinding,$now));}
$bad=$scopedMain;$bad['price_scope']['files']['scripts/deploy/native_ready_writer.py']=str_repeat('f',64);ready_reject(fn()=>price_ready_pass_permit($handoff,$bad,$scopedBinding,$now));
$bad=$scopedMain;unset($bad['price_scope']);ready_reject(fn()=>price_ready_pass_permit($handoff,$bad,$scopedBinding,$now));
$bad=$handoff;$bad['body']=str_replace('"active"','"revoked"',$line);ready_reject(fn()=>price_ready_pass_permit($bad,$scopedMain,$scopedBinding,$now));
ready_reject(fn()=>price_ready_pass_permit($handoff,$scopedMain,$scopedBinding,$now+1000));
// A READY pass retains the native state and per-address unknown receipts.
$state=['schema'=>1,'pending'=>null,'nightly_cycle'=>['state'=>'started','collector_run_id'=>'old'],
    'telegram_pending'=>[$tv=>['operation'=>'exact-old']], 'holds'=>[$tv=>['operation'=>'old-max']]];
$bundle=str_repeat('1',64);$active=price_ready_pass_begin($state,$r,$bundle,$now);
monitor_price_require(price_ready_pass_matches($active,$r,$bundle)&&$active['nightly_cycle']===$state['nightly_cycle']
    &&$active['telegram_pending']===$state['telegram_pending']&&$active['holds']===$state['holds'],'ready_pass_old_state_changed');
$done=price_ready_pass_finish($active,$r,true,$now+60);
monitor_price_require($done['ready_cycle']['state']==='partial'&&!price_ready_pass_matches($done,$r)
    &&$done['telegram_pending']===$state['telegram_pending'],'ready_pass_terminal');
ready_reject(fn()=>price_ready_pass_begin($done,$r,$bundle,$now));
$bad=$state;$bad['pending']=['operation'=>'unresolved-global'];
ready_reject(fn()=>price_ready_pass_begin($bad,$r,$bundle,$now));
echo "Independent READY authority and immutable source window: valid, expired, unread, forged, revoked and native rejected; supplier/post/feed writes=0\n";

$confirmed=['record_id'=>str_repeat('f',64),'price'=>101,'at'=>gmdate('c',$now-35),'observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-40)];
$next=array_replace($confirmed,['tourvisor_hotel_id'=>$tv,'record_id'=>str_repeat('e',64)]);
$tied=$active;unset($tied['telegram_pending'][$tv]);$tied['telegram_confirmed'][$tv]=$confirmed;
$accept=static fn(array $s,array $price)=>price_ready_reselected($s,$r,$price,$bundle,$now);
monitor_price_require($accept($tied,$next)&&$accept($tied,array_replace($next,['price'=>103]))
    &&$accept($tied,array_replace($next,['observed_at'=>gmdate('Y-m-d\\TH:i:s\\Z',$now-41)])),'ready_tie');
foreach([['record_id'=>$confirmed['record_id']],['record_id'=>'invalid'],['tourvisor_hotel_id'=>13021],
         ['observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-129600)],['observed_at'=>gmdate('Y-m-d\TH:i:s\Z',$now-39)]] as $delta)
    monitor_price_require(!$accept($tied,array_replace($next,$delta)),'ready_tie_bad_record');
foreach(['telegram_pending','telegram_verify','telegram_withdrawal','xml_pending'] as $name){
    $bad=$tied;$bad[$name][$tv]=true;
    monitor_price_require(!$accept($bad,$next),'ready_tie_pending');
}
$bad=$tied;$bad['telegram_confirmed'][$tv]['at']=$r['started_at'];
monitor_price_require(!$accept($bad,$next)&&!$accept($done,$next)
    &&!price_ready_reselected($tied,$r,$next,$bundle,$r['admit_until'])
    &&!price_ready_reselected($tied,$r,$next,str_repeat('2',64),$now),'ready_tie_cycle');
echo "Equal/older changed minimum requires confirmed original, later READY decision and active receipt.\n";

$last=['price'=>85541,'observed_at'=>gmdate('c',1798385017)];
$selected=['record_id'=>'f07462344c1bbdf757ad0cf9163ff7d5f1da4d3b83512a803a8586e085e83fcd','price'=>85981,
    'observed_at'=>gmdate('c',1798359612),'offer'=>['departureDate'=>'2027-01-17']];
$deadline=1798359612+129600;
monitor_price_require(price_ready_dubai_minimum(68939,$last,$selected,$deadline-66)
    &&!price_ready_dubai_minimum(68939,$last,$selected,$deadline-65)
    &&!price_ready_dubai_minimum(68939,$last,array_replace($selected,['record_id'=>str_repeat('f',64)]),$deadline-66)
    &&!price_ready_dubai_minimum(68938,$last,$selected,$deadline-66)
    &&!price_ready_dubai_minimum(68939,['price'=>85540]+$last,$selected,$deadline-66),'ready_scoped_choice');

// No registry or editors. Fixture reads are served exclusively from memory.
require_once __DIR__.'/telegram-fastfill.php';
require_once __DIR__.'/monitor-price-hook-contract.php';
require_once __DIR__.'/monitor-price-ready-pass.php';
require_once __DIR__.'/monitor-price-delivery.php';
set_error_handler(static function(int $severity,string $msg):never{throw new ErrorException($msg,0,$severity);});
$checks=0;
function historical_test(bool $ok,string $label):void{
    if(!$ok)throw new RuntimeException($label);
    ++$GLOBALS['checks'];
}
function hook_journal(string $op):?array{return $GLOBALS['children'][$op]??null;}
function hook_read(string $path):string{
    if(isset($GLOBALS['buttonFixture'][$path]))return $GLOBALS['buttonFixture'][$path];
    if($path!=='/var/www/anytoour/data/channel-post-operations/'.MONITOR_TV1582_OPERATION.'/receipt.jsonl')
        throw new RuntimeException('other path');
    return $GLOBALS['raw'];
}
// Synthetic 1582 proof only. This stubs the digest of a private child fixture,
// never the actual parser, state proof, operation, URL or admission checks.
function monitor_tv1582_retained_child_hash(string $raw):string{
    return $raw===$GLOBALS['fixture1582']?'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059':hash('sha256',$raw);
}
$bundle=hash_file('sha256',(new ReflectionFunction('delivery_historical_telegram_scope'))->getFileName());
$roster=array_column(json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),true,64,JSON_THROW_ON_ERROR)['rows'],null,'tourvisor_hotel_id');
$now=time();$at=$now-86400;
$receipt=['schema'=>1,'kind'=>'ready-generation-v2','generation'=>hash('sha256','gen'),'source_epoch'=>$now-10,
    'scope_sha256'=>price_ready_pass_scope([630,1582,2591,66860,68661]),'record_marks_sha256'=>price_ready_pass_digest([]),
    'started_at'=>gmdate('c',$now),'admit_until'=>$now+800,'deadline'=>$now+860];
$receipt['receipt_sha256']=price_ready_pass_digest($receipt);
$base=price_ready_pass_begin(['schema'=>1,'pending'=>null],$receipt,$bundle,$now);
$route=static fn(array $row)=>$row;
$gate=null;
define('PRICE_SEPARATE_VERIFY',true);
foreach([2591,66860,1,100000000] as $tv){
    historical_test(delivery_historical_binding($base,$tv)===null,'foreign binding');
    historical_test(!delivery_historical_pending($base,$tv,'https://t.me/any_toour/147'),'foreign pending');
    historical_test(delivery_historical_telegram_scope($base,['tourvisor_hotel_id'=>$tv],$receipt,$route,$gate)===null,'foreign scope');
}
foreach([630,1582,68661] as $tv){
    $v=$base;$row=$roster[$tv];$url=$row['posts']['telegram'];$key=$row['key'];
    $max='max:'.$key;$tg='telegram:'.$key;
    $op=match($tv){630=>monitor_hook_tv630_proof()['operation'],1582=>MONITOR_TV1582_OPERATION,
        68661=>'commercial-monitor-price-h68661-'.hash('sha256','old')};
    $plan=['platform'=>'max','post_url'=>$row['posts']['max'],'monitor_price'=>['tourvisor_hotel_id'=>$tv,'record_id'=>substr($op,-64)],
        'publication_id'=>380,'message_id'=>'mid.ffffb6caf0606fed01a1a3748c2128f9'];
    $old=['operation'=>$op,'manifest_hash'=>'7ad09022bbf0f7a68e652036770f8a3d622b4c6e7aa1a2c548296bc9a63f9770',
        'configs'=>[],'complete'=>false,'feed_binding'=>$row['feed_binding'],
        'monitor_snapshot'=>['item'=>['offers'=>[['recordId'=>substr($op,-64)]]]],
        'posts'=>[$max=>['state'=>'text_edit_returned','plan'=>$plan,'provider_write_attempts'=>1,
            'provider_edit_returned'=>true,'edit_request_start_ms'=>($at-10)*1000,
            'button_result'=>['state'=>'requires_attention','reason'=>'provider_read_failed','reconcile_only'=>false,
                'receipt'=>['request_count'=>2,'write_attempts'=>0]]]]];
    $children=[$op=>$old];
    if($tv===630){
        // The approved caption is private. Do not bypass its actual digest for a positive test.
        $v['tv630_hold']=$proof=monitor_hook_tv630_proof();
        $p=&$children[$op]['posts'][$max];$p['provider_edit_returned']=false;
        $p['plan']['message_id']=$proof['max_mid'];$p['plan']['publication_id']=$proof['max_publication_id'];
        $p['plan']['text']='not the approved text';unset($p);
        historical_test(delivery_historical_binding($v,$tv)===null,'630 private caption required');
        $v['tv630_hold']['target_caption']=hash('sha256','not the approved text');
        historical_test(delivery_historical_binding($v,$tv)===null,'630 cannot repin');
        continue;
    }
    if($tv===1582){
        $raw=$fixture1582=str_repeat("{}\n",3).json_encode($old,JSON_THROW_ON_ERROR)."\n";
        $v['tv1582_hold']=['pending'=>['tourvisor_hotel_id'=>1582,'operation'=>$op,'phase'=>'post_started',
            'child_failure'=>['exit_code'=>2,'error'=>'max_read_failed']],
            'proof'=>['replacement_record'=>hash('sha256','replacement'),
                'child_sha256'=>'faf19be49c5659c9c4aaa53f17ab47956b3e2c8033f39f29bc35153d51c3a059',
                'max_version'=>19357,'telegram_version'=>18662],'verified_at'=>gmdate('c',$at)];
        $raw.="{}\n";historical_test(delivery_historical_binding($v,$tv)===null,'1582 appended');
        $raw=' '.$fixture1582;historical_test(delivery_historical_binding($v,$tv)===null,'1582 drift');$raw=$fixture1582;
        $bad=$v;$bad['tv1582_hold']['proof']['telegram_version']++;
        historical_test(delivery_historical_binding($bad,$tv)===null,'1582 version');
        $bad=$v;$bad['holds'][$tv]=[];historical_test(delivery_historical_binding($bad,$tv)===null,'1582 collision');
    }else{
        $v['holds'][$tv]=['operation'=>$op,'created_at'=>gmdate('c',$at),'reason'=>'partial_write_or_readback_unavailable',
            'evidence_sha256'=>monitor_hook_attempt_evidence_hash($old)];
        $children[$op]['manifest_hash']=hash('sha256','drift');
        historical_test(delivery_historical_binding($v,$tv)===null,'changed evidence');
        $children[$op]=$old;
        $children[$op]['posts'][$tg]=$old['posts'][$max];
        $children[$op]['posts'][$tg]['plan']['platform']='telegram';
        $children[$op]['posts'][$tg]['plan']['post_url']=$url;
        $bad=$v;$bad['holds'][$tv]['evidence_sha256']=monitor_hook_attempt_evidence_hash($children[$op]);
        historical_test(delivery_historical_binding($bad,$tv)===null,'unresolved Telegram child');
        $children[$op]=$old;
        $children[$op]['posts'][$max]['button_result']['receipt']['write_attempts']=1;
        $bad=$v;$bad['holds'][$tv]['evidence_sha256']=monitor_hook_attempt_evidence_hash($children[$op]);
        historical_test(delivery_historical_binding($bad,$tv)===null,'unexpected write');
        $children[$op]=$old;
    }
    $before=$v;$binding=delivery_historical_binding($v,$tv);
    historical_test($binding!==null&&$binding['operation']===$op&&$binding['at']===$at,'bound '.$tv);
    historical_test(delivery_historical_telegram_scope($v,$row,$receipt,$route,$gate)===$at&&$gate===null,'admit '.$tv);
    historical_test($v===$before,'no mutations');
    $deny=static function($state,$r,$receipt,$route)use(&$gate):bool{
        return delivery_historical_telegram_scope($state,$r,$receipt,$route,$gate)===null&&$gate!==null;
    };
    foreach(['telegram_pending','telegram_verify','telegram_withdrawal'] as $name){
        $bad=$v;$bad[$name][$tv]=[];historical_test($deny($bad,$row,$receipt,$route),'conflict '.$name);
    }
    foreach(['pending','held','declined'] as $name){
        $bad=$v;$bad['telegram_ads'][$name][$tv]=[];historical_test($deny($bad,$row,$receipt,$route),'ad '.$name);
    }
    foreach(['pending','feed_batch','xml_pending'] as $name){
        $bad=$v;$bad[$name]=[];historical_test($deny($bad,$row,$receipt,$route),'cycle '.$name);
    }
    $bad=$v;$bad['completed'][$tv]['operation']=$op;historical_test($deny($bad,$row,$receipt,$route),'completed');
    $bad=$v;$bad['ready_cycle']['verify_bundle']=hash('sha256','wrong');
    historical_test($deny($bad,$row,$receipt,$route),'bundle');
    $bad=$receipt;$bad['kind']='native';historical_test($deny($v,$row,$bad,$route),'native receipt');
    $bad=$receipt;$bad['source_epoch']=$now-901;unset($bad['receipt_sha256']);$bad['receipt_sha256']=price_ready_pass_digest($bad);
    $expired=price_ready_pass_begin(['schema'=>1],$bad,$bundle,$now);
    historical_test($deny($expired+$v,$row,$bad,$route),'stale bound receipt');
    $bad=$row;$bad['posts']['telegram']='https://t.me/anytour/1';
    historical_test($deny($v,$bad,$receipt,$route)&&$deny($v,$row,$receipt,fn($r)=>$bad),'redirected route');
    historical_test($deny($v,$row,$receipt,fn($r)=>throw new RuntimeException('no route')),'unavailable');
    $m=['tourvisor_hotel_id'=>$tv,'observed_at'=>gmdate('c',$now-600),'record_id'=>hash('sha256','new-'.$tv),'price'=>88000];
    historical_test(!delivery_distinct_observation($binding,$at,['record_id'=>substr($op,-64)]+$m),'no replay');
    historical_test(!delivery_distinct_observation($binding,$at,['observed_at'=>gmdate('c',$at)]+$m),'no old observation');
    $newOp=monitor_price_operation($m);
    $plan=['publication_id'=>378,'version_id'=>18662,'url'=>$url,'mid'=>basename($url),
        'old'=>hash('sha256','before'),'target'=>hash('sha256','after'),'photo'=>['telegram','photo'],'button'=>'button'];
    $p=['operation'=>$newOp,'manifest_hash'=>hash('sha256','manifest'),'receipt_sha256'=>$receipt['receipt_sha256'],
        'mark'=>['at'=>gmdate('c',$now-310)]+delivery_mark($m),'plan'=>$plan,'until'=>$now-30];
    $v['telegram_pending'][$tv]=$p;
    $reader=static fn($s)=>delivery_historical_pending($s,$tv,$url);
    historical_test(!$reader($v),'missing child');
    $r=['platform'=>'telegram','post_url'=>$url,'message_id'=>basename($url),'publication_id'=>378,
        'previous_version_id'=>18662,'version_id'=>18663,'text_sha256'=>$plan['target'],'monitor_price'=>$m,
        'existing_message_reused'=>true,'body_photo_button_verified'=>true,'state'=>'sent','text'=>'after',
        'photo_signature'=>'telegram:photo','button_url'=>'button','price_link_url'=>'button','price_link_verified'=>true,
        'button_text'=>'✈️ Узнать стоимость тура','channel_id'=>'-1002262666616','source_key'=>'tg_anytour_msk',
        'logical_id'=>$row['logical_id']];
    $child=$children[$newOp]=['operation'=>$newOp,'complete'=>true,'feed_binding'=>$row['feed_binding'],
        'manifest_hash'=>$p['manifest_hash'],'configs'=>[],'posts'=>[$tg=>['state'=>'confirmed','receipt'=>$r]]];
    historical_test($reader($v),'completed child after interrupted parent');
    $v['telegram_verify'][$tv]=['due'=>$now,'pin'=>hash('sha256',json_encode([$p,$child],JSON_THROW_ON_ERROR)),'retry'=>$now+600];
    $before=$v;historical_test($reader($v)&&$v===$before,'verified child without mutation');
    $bad=$v;$bad['telegram_verify'][$tv]['pin']=hash('sha256','wrong');
    historical_test(!$reader($bad),'changed ticket');
    unset($v['telegram_verify']);
    $same=$v;$same['telegram_pending'][$tv]['plan']['old']=$plan['target'];
    historical_test($reader($same),'distinct record and version with same text');
    foreach(['post_url','existing_message_reused','text_sha256','body_photo_button_verified','publication_id','message_id','previous_version_id',
        'state','photo_signature','text','button_url','price_link_url','price_link_verified','button_text','channel_id','source_key','logical_id'] as $field){
        unset($children[$newOp]['posts'][$tg]['receipt'][$field]);historical_test(!$reader($v),'missing '.$field);$children[$newOp]=$child;
    }
    foreach(['price','observed_at','record_id'] as $field){
        unset($children[$newOp]['posts'][$tg]['receipt']['monitor_price'][$field]);historical_test(!$reader($v),'mark '.$field);$children[$newOp]=$child;
    }
    $children[$newOp]['complete']=false;historical_test(!$reader($v),'unresolved');$children[$newOp]=$child;
    $children[$newOp]['posts'][$max]=$old['posts'][$max];historical_test(!$reader($v),'mixed');$children[$newOp]=$child;
    $bad=$v;$bad['telegram_pending'][$tv]['mark']['record_id']=substr($op,-64);$bad['telegram_pending'][$tv]['operation']=$op;
    historical_test(!$reader($bad),'no adoption of historical child');
}
// The two retained files are private. Exercise the semantic checks in memory;
// the real entry point must always refuse synthetic journals, even with an
// internally consistent hold hash and an unchanged final line.
foreach([2591,66860] as $tv){
    $row=$roster[$tv];$key=$row['key'];$url=$row['posts']['telegram'];$mid=basename($url);
    $op='commercial-monitor-price-h'.$tv.'-'.($tv===2591?
        'a791a7471d91f67b290d8698c363d96c8d574d29831fb4775009bed6d2eeba56':hash('sha256','old'));
    $seal=$tv===2591?'5e82812a2164b28a8fd558da078b2e0b1bbdf0812d1a638da59605f2a607edb6':
        '4f41aaca1dc78b36352921264c307a616604f74f061b8c7c0b6fbc455c1d6b75';
    $max='max:'.$key;$tg='telegram:'.$key;
    $link='https://t.me/anyru_bot?start=p_'.str_repeat('s',24);
    $entities=[['type'=>'text_link','url'=>$link,'offset'=>0,'length'=>6]];
    $msg=['chat'=>['id'=>-1002262666616,'type'=>'channel','username'=>'any_toour'],'message_id'=>(int)$mid,
        'photo'=>[['file_unique_id'=>'small'],['file_unique_id'=>'main']],'caption'=>'123456','caption_entities'=>$entities,
        'reply_markup'=>['inline_keyboard'=>[[['url'=>$link,'text'=>'✈️ Узнать стоимость тура']]]]];
    $plan=['logical_id'=>$key,'monitor_price'=>['tourvisor_hotel_id'=>$tv,'record_id'=>substr($op,-64)]];
    $entry=['provider_write_attempts'=>1,'edit_request_start_ms'=>($at-2)*1000];
    $child=['operation'=>$op,'manifest_hash'=>hash('sha256','old manifest'),'configs'=>[],'complete'=>false,
        'feed_binding'=>$row['feed_binding'],'posts'=>[
            $max=>$entry+['state'=>'confirmed','plan'=>$plan+['platform'=>'max','post_url'=>$row['posts']['max'],
                'publication_id'=>23,'message_id'=>'mx','old_version_id'=>55],
                'receipt'=>['platform'=>'max','state'=>'sent','publication_id'=>23,'message_id'=>'mx','previous_version_id'=>55,
                    'body_photo_button_verified'=>true,'price_link_verified'=>true]],
            $tg=>$entry+['state'=>'provider_response_recorded','plan'=>$plan+['platform'=>'telegram','post_url'=>$url,
                'publication_id'=>24,'message_id'=>$mid,'old_version_id'=>56,'text'=>'123456','photo_signature'=>'telegram:main',
                'price_link'=>['url'=>$link,'telegram_entities'=>$entities]],
                'provider_response'=>['http'=>200,'data'=>['ok'=>true,'result'=>$msg]],
                'button_result'=>['state'=>'requires_attention','reason'=>'provider_read_failed','publication_id'=>24,
                    'version_id'=>58,'reconcile_only'=>false,'receipt'=>['write_attempts'=>0]]]]];
    $expected=['publication_id'=>24,'version_id'=>58,'photo'=>['telegram','main'],'button'=>$link];
    historical_test(delivery_historical_button_evidence($tv,$child,$seal)===$expected,'pinned button identity '.$tv);
    historical_test(delivery_historical_button_evidence($tv,$child,hash('sha256','other'))===null,'seal drift');
    historical_test(delivery_historical_button_evidence(68661,$child,$seal)===null,'seal reuse');
    foreach([
        [$max,'receipt','price_link_verified'],[$max,'state'],[$max,'receipt','previous_version_id'],
        [$tg,'state'],[$tg,'plan','old_version_id'],[$tg,'plan','photo_signature'],[$tg,'plan','price_link'],
        [$tg,'button_result','version_id'],[$tg,'button_result','publication_id'],[$tg,'button_result','reason'],
        [$tg,'button_result','reconcile_only'],[$tg,'button_result','receipt','write_attempts'],
        [$tg,'provider_response','http'],[$tg,'provider_response','data','ok'],
        [$tg,'provider_response','data','result','caption'],[$tg,'provider_response','data','result','photo',1],
        [$tg,'provider_response','data','result','chat','id'],[$tg,'provider_response','data','result','caption_entities'],
        [$tg,'provider_response','data','result','reply_markup','inline_keyboard',0,0,'url']
    ] as $path){
        $bad=$child;$leaf=array_pop($path);$part=&$bad['posts'];foreach($path as $piece)$part=&$part[$piece];
        unset($part[$leaf],$part);
        historical_test(delivery_historical_button_evidence($tv,$bad,$seal)===null,'missing '.$leaf);
    }
    $bad=$child;$bad['posts'][$tg]['button_result']['receipt']['write_attempts']=1;
    historical_test(delivery_historical_button_evidence($tv,$bad,$seal)===null,'button write');
    $bad=$child;$bad['posts'][$tg]['receipt']=['state'=>'sent'];
    historical_test(delivery_historical_button_evidence($tv,$bad,$seal)===null,'no retroactive receipt');
    $bad=$child;$bad['posts'][$tg]['provider_response']['data']['result']['reply_markup']['inline_keyboard'][]=[];
    historical_test(delivery_historical_button_evidence($tv,$bad,$seal)===null,'wrong keyboard');
    $path='/var/www/anytoour/data/channel-post-operations/'.$op.'/receipt.jsonl';
    $v=$base;$v['holds'][$tv]=['operation'=>$op,'created_at'=>gmdate('c',$at),
        'reason'=>'partial_write_or_readback_unavailable','evidence_sha256'=>monitor_hook_attempt_evidence_hash($child)];
    foreach(['',"{}\n"," {}\n"] as $prefix){
        $buttonFixture[$path]=$prefix.json_encode($child,JSON_THROW_ON_ERROR)."\n";
        $before=$v;
        historical_test(delivery_historical_binding($v,$tv)===null,'synthetic child denied');
        historical_test(delivery_historical_telegram_scope($v,$row,$receipt,$route,$gate)===null&&$gate!==null,'scope denied');
        historical_test(!$v['pending']&&$v===$before,'old hold preserved');
    }
    $bound=['operation'=>$op,'at'=>$at,'feed_binding'=>$row['feed_binding'],'key'=>$key,'logical_id'=>$row['logical_id'],'telegram'=>$expected];
    $r=['publication_id'=>24,'previous_version_id'=>58,'photo_signature'=>'telegram:main','button_url'=>$link,
        'price_link_url'=>$link,'price_link_verified'=>true,'button_text'=>'✈️ Узнать стоимость тура','state'=>'sent',
        'logical_id'=>$key,'channel_id'=>'-1002262666616','source_key'=>'tg_anytour_msk'];
    historical_test(delivery_historical_same_publication($bound,$r),'same publication');
    historical_test(delivery_historical_same_publication($bound,['previous_version_id'=>60]+$r),'later own version');
    foreach(['publication_id'=>25,'previous_version_id'=>56,'photo_signature'=>'telegram:changed','button_url'=>'other',
        'price_link_url'=>'other','price_link_verified'=>false,'state'=>'requires_attention','logical_id'=>'other'] as $name=>$value)
        historical_test(!delivery_historical_same_publication($bound,[$name=>$value]+$r),'drift '.$name);
    $m=['tourvisor_hotel_id'=>$tv,'observed_at'=>gmdate('c',$now-600),'record_id'=>hash('sha256','new-'.$tv),'price'=>88000];
    $new=monitor_price_operation($m);
    $r+=['platform'=>'telegram','post_url'=>$url,'message_id'=>$mid,'version_id'=>61,'monitor_price'=>$m,
        'existing_message_reused'=>true,'body_photo_button_verified'=>true];
    $children[$new]=['operation'=>$new,'complete'=>true,'configs'=>[],'feed_binding'=>$row['feed_binding'],
        'posts'=>[$tg=>['state'=>'confirmed','receipt'=>$r]]];
    historical_test(delivery_historical_withdrawal_pin($v,$tv,$bound,$now)===null,'new confirmation required');
    $v['telegram_confirmed'][$tv]=['at'=>gmdate('c',$now-310)]+delivery_mark($m);
    historical_test(price_ready_pass_sha(delivery_historical_withdrawal_pin($v,$tv,$bound,$now)),'confirmed newer own receipt');
    $children[$new]['posts'][$tg]['receipt']['publication_id']++;
    historical_test(delivery_historical_withdrawal_pin($v,$tv,$bound,$now)===null,'another publication');
    $children[$new]['posts'][$tg]['receipt']=$r;
    $children[$new]['posts'][$max]=$child['posts'][$max];
    historical_test(delivery_historical_withdrawal_pin($v,$tv,$bound,$now)===null,'mixed child denied');
}
echo "historical_telegram_checks=$checks\n";

// Exercise actual admission and scheduling blocks, with no editor or network.
function slot_block(string $file,string $start,string $end):string {
    $source=file_get_contents(__DIR__.'/'.$file);
    if(substr_count($source,$start)!==1)throw new RuntimeException('slot_block_changed');
    $body=explode($start,$source,2)[1];
    if(!str_contains($body,$end))throw new RuntimeException('slot_block_end');
    return $start.explode($end,$body,2)[0];
}
function slot_need(bool $condition):void{if(!$condition)throw new RuntimeException('slot_assertion');}
$admit=slot_block('monitor-price-after-collection.php','        $slot=intdiv($started-60,300)*300+60;','        $calculated=');
$divide=str_replace('time()','$clock',slot_block('monitor-price-delivery.php','            $adsUntil=$queue ?','            TelegramDelivery::run('));
$base=strtotime('2026-12-31T09:21:00Z');
foreach([0,300,600,2100,3600] as $cycle){
    $origin=$base+$cycle;
    foreach([0,9,59,60,180,299] as $offset)foreach([true,false] as $scoped)foreach([120,178,840] as $cap){
        $started=$origin+$offset;$policy=['admit_until'=>$origin+$cap];
        eval($admit);
        $scheduled=$scoped&&$offset<60;
        slot_need(!empty($policy['native_slot'])===$scheduled);
        slot_need($policy['admit_until']===$origin+($scheduled?min(178,$cap):$cap));
    }
}
foreach([[],[5,7]] as $carried)
foreach([true,false] as $readyMode)foreach([true,false] as $enabled)foreach([[],[1]] as $queue){
    $state=['telegram_ads'=>['waiting'=>$carried]];
    $policy=['native_slot'=>$enabled];$until=$base+178;
    for($left=0;$left<=178;$left++){
        $clock=$until-$left;eval($divide);
        slot_need($adsUntil<=$until);
        if($enabled&&$readyMode&&$queue&&$left>=93){
            slot_need($clock+75<$adsUntil && $adsUntil+15<$until);
            $baseline=75+intdiv($left-90,3);
            slot_need($adsUntil-$clock>=$baseline);
            if($left>=113){
                slot_need($adsUntil===$until-30);
                if($left===150)slot_need($adsUntil-$clock-75===45);
            }else slot_need($adsUntil-$clock===$baseline);
        }else slot_need($adsUntil===($queue?$clock+intdiv($left,2):$until));
    }
}
// A full primary scan can contain mostly unchanged originals. No row
// count or historic waiting marker is an estimate of current ad demand.
$policy=['native_slot'=>true];$readyMode=true;$until=$base+178;$clock=$until-150;
foreach([0,1,850,1000] as $n)foreach([[],[5,7]] as $carried){
    $queue=array_fill(0,$n,true);
    $state=['telegram_ads'=>['waiting'=>$carried]];
    eval($divide);
    $window=$adsUntil-$clock-75;
    slot_need($window===($n?45:75));
    // Model slots only, not throughput. Assume 3.2 s between starts,
    // a 5 s initial read and zero transport cost.
    $starts=static fn(int $seconds):int=>count(range(0,($seconds-5)*1000-1,3200));
    slot_need($starts($window)===($n?13:22));
    if($n)slot_need($until-$adsUntil===30 && $starts($window)>$starts(20));
}
echo "native slot and queue budgets OK\n";
