<?php
declare(strict_types=1);
$dir=__DIR__.'/';
require $dir.'monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-original-plan.php';
$s=json_decode(file_get_contents($dir.'monitor-price-six-20261111-handoff.json'),true)['hotels'][0]['source'];
$s['scope']['tourvisorHotelIds']=[1255];$s['item']['tourvisorHotelId']=1255;
foreach($s["item"]["offers"] as &$offer)$offer["tourvisorHotelId"]=1255;unset($offer);
$v=monitor_price_observation($s,1255,strtotime($s['generatedAt']));
$op=monitor_price_operation($v);
$t=strtotime($v['offer']['expiresAt'])+60;
$child=['operation'=>$op,'manifest_hash'=>str_repeat('c',64),'configs'=>[],'posts'=>[],'monitor_snapshot'=>$s,'feed_binding'=>['tourvisor_hotel_id'=>1255]];
$raw=json_encode($child)."\n";
$proof=['child_confirmed'=>false,'outcome'=>[
 'states'=>['empty'],'post_count'=>0,'attempts'=>null,'old'=>hash('sha256','old'),'target'=>hash('sha256','new'),
 'post'=>'https://t.me/any_toour/578','no_write'=>['expired'=>true,'same_mark'=>true,'same_source'=>true],
 'registry'=>['identity'=>true,'photo'=>true,'button'=>true,'old_version'=>true,'old'=>true,'target'=>false,
 'record'=>false,'registry_state'=>'sent']]];
$proof['child_sha256']=hash('sha256',$raw);
$w=&$proof['outcome'];$w['price']=$v['price'];$w['observed']=$v['observed_at'];$w['pending_at']=$s['generatedAt'];$w['no_write']['expires']=$v['offer']['expiresAt'];
$pub=['tv'=>1255,'url'=>$w['post'],'hash'=>$w['old'],'photos'=>1,'buttons'=>1];$pub['at']=gmdate('c',$t);
$pub['button_hash']=$w['button_hash']=hash('sha256','demo');
$p=['operation'=>$op,'manifest_hash'=>$child['manifest_hash'],'receipt_sha256'=>'3ff114e7cfb50a993b8321e77a5625490b51000885b8add6dedd0f193e1b9392','until'=>$t-1,
'mark'=>['price'=>$w['price'],'record_id'=>$v['record_id'],'observed_at'=>$w['observed'],'at'=>$w['pending_at']],
'plan'=>['mid'=>'578','url'=>$pub['url'],'old'=>$pub['hash'],'target'=>$w['target'],'button'=>'demo']];
unset($w);
$cases[1255]=[$p,$raw,$proof,$pub];
$state=['telegram_pending'=>[1255=>$p,949=>['unchanged']],'holds'=>[66860=>[],68661=>[]]];
$at=gmdate('c',$t+1);
[$line,$next]=monitor_price_expired_telegram($state,$raw,$proof,$pub,$at);
monitor_price_require($next['telegram_abandoned'][$op]['original']===$p && !isset($next['telegram_pending'][1255]) && !isset($next['telegram_confirmed']) && $next['holds']===$state['holds'] && $next['telegram_pending'][949]===['unchanged'],'wrong_outcome');
foreach(['repeat','late','truncated','intent','manifest','unknown','changed','live','busy','wrong','source','prior','mid'] as $test){
 $x=$state;$r=$raw;$a=$proof;$b=$pub;$time=$at;
 switch($test){
 case 'repeat':$x=$next;$x['telegram_pending'][1255]=$p;break;
 case 'late':$time=gmdate('c',$t+121);break;
 case 'truncated':$r=trim($raw);break;
 case 'intent':$child['posts']=[['state'=>'edit_started']];$r=json_encode($child)."\n".$raw;$a['child_sha256']=hash('sha256',$r);break;
 case 'manifest':$x['telegram_pending'][1255]['manifest_hash']=str_repeat('d',64);break;
 case 'unknown':$a['outcome']['registry']['old_version']=false;break;
 case 'changed':$b['hash']=$p['plan']['target'];break;
 case 'live':$x['telegram_pending'][1255]['until']=$t+30;break;
 case 'busy':$x['pending']=['tv'=>1255];break;
 case 'source':$a['outcome']['no_write']['same_source']=false;break;
 case 'prior':$x['completed'][1255]['operation']=$op;break;
 case 'mid':$x['telegram_pending'][1255]['plan']['mid']='438';break;
 case 'wrong':$b['tv']=949;break;
 }
 try{monitor_price_expired_telegram($x,$r,$a,$b,$time);}catch(RuntimeException){continue;}
 throw new Exception($test);
}
echo "14 terminal checks passed\n";

foreach([949=>'438',64914=>'426'] as $tv=>$mid){
    $id=hash('sha256',(string)$tv);
    $url='https://t.me/any_toour/'.$mid;
    $text='fixture '.$tv;
    $op='commercial-monitor-price-h'.$tv.'-'.$id;
    $source=$tv===949?'aa8f613e14cf0fc463323a105d0ee9279236372defd9c7ae26620b705bdc833c':'3ff114e7cfb50a993b8321e77a5625490b51000885b8add6dedd0f193e1b9392';
    $initial=['operation'=>$op,'manifest_hash'=>hash('sha256',$op),'posts'=>[]];
    $editor=['publication_id'=>23,'old_version_id'=>42,'platform'=>'telegram','message_id'=>$mid,'text'=>$text,
        'post_url'=>$url,'monitor_price'=>['record_id'=>$id]];
    $p=['receipt_sha256'=>$source,'operation'=>$op,'manifest_hash'=>$initial['manifest_hash'],'until'=>$t-1,
        'mark'=>['record_id'=>$id],'plan'=>['mid'=>$mid,'url'=>$url,'old'=>hash('sha256','old'),'target'=>hash('sha256',$text),
        'button'=>'demo','publication_id'=>23,'version_id'=>42]];
    $pub=['at'=>gmdate('c',$t),'tv'=>$tv,'url'=>$url,'photos'=>1,'buttons'=>1,'hash'=>$p['plan']['target'],'button_hash'=>hash('sha256','demo')];
    $state=['telegram_pending'=>[$tv=>$p]];
    $rows=[$initial];
    $entry=['state'=>'edit_started','plan'=>$editor,'provider_write_attempts'=>1];
    $save=static fn($e)=>array_replace($initial,['posts'=>['telegram:key'=>$e]]);
    $rows[]=$save($entry);
    $entry['state']='provider_response_recorded';
    $entry['provider_response']=['http'=>200,'data'=>['ok'=>true,'result'=>['chat'=>['username'=>'any_toour'],'message_id'=>(int)$mid,'caption'=>$text]]];
    $rows[]=$save($entry);
    $entry['button_result']=['state'=>'requires_attention','reason'=>'provider_read_failed'];
    $rows[]=$save($entry);
    foreach(['ok','expired','replay','response','pending','missing','history','public','wrong_tv','confirmed'] as $case){
        $x=$rows;$b=$pub;$s=$state;
        $a=['child_confirmed'=>false,'outcome'=>['preview'=>['eligible'=>true,'digest'=>hash('sha256',$op),'delivery_confirmed'=>false]],
            'plan'=>['mode'=>'registry_preview','pending_sha256'=>hash('sha256',json_encode($p))]];
        switch($case){
        case 'expired':$b['at']=gmdate('c',$t-130);break;
        case 'replay':$s['telegram_confirmed'][$tv]=$p['mark'];break;
        case 'response':$x[2]['posts']['telegram:key']['provider_response']['http']=503;break;
        case 'pending':$s['telegram_pending'][$tv]['until']++;break;
        case 'missing':unset($a['outcome']['preview']['digest']);break;
        case 'history':$x[1]['posts']['telegram:key']['provider_write_attempts']=2;break;
        case 'public':$b['hash']=$p['plan']['old'];break;
        case 'wrong_tv':$b['tv']=1255;break;
        case 'confirmed':$a['child_confirmed']=true;break;
        }
        $raw=implode("\n",array_map('json_encode',$x))."\n";
        $a['child_sha256']=hash('sha256',$raw);$a['plan']['bytes']=strlen($raw);
        if($case==='ok')$cases[$tv]=[$p,$raw,$a,$b];
        try{$result=monitor_price_original_evidence($tv,$s,$raw,$a,$b,$at);}
        catch(RuntimeException $e){if($case==='ok')throw $e;continue;}
        monitor_price_require($case==='ok' && $result['delivery_confirmed']===false && $result['evidence']['plan']===$editor
            && $result['evidence']['provider_response']===$entry['provider_response'],'unexpected_'.$case);
    }
}
echo "20 original evidence checks passed\n";
