<?php declare(strict_types=1);
// No real database, upstream provider, token or outbound request is used here.
require_once dirname(__DIR__).'/max2-hotel-contact-v190.php';
require_once dirname(__DIR__).'/services/Max2CommonEntryEvidenceV2.php';
function verify(bool $ok,string $label):void{if(!$ok)throw new RuntimeException($label);}
$actual=Max2HotelContactV190::runtimeIndex();
verify(count($actual)===190,'ROUTE_COUNT');
foreach($actual as $id=>$row){
    [$pub,$post,$pin]=$row;$pair=Max2CommonEntryEvidenceV2::publicBinding($pub);
    verify(is_array($pair)&&$pair['hotel_id']===(string)$id&&$pair['post_url']===$post
        &&$pair['publication_id']===$pub&&$pair['offer_id']==='max_'.$id,'REAL_PAIR_MISMATCH');
}
$tv='123';$pub='456';$offer='max_'.$tv;$post='https://max.ru/channel_anytour/AbCdEf_1234';
$token='p_'.str_repeat('a',24);$mid=hash('sha256','synthetic message');
$address=hash('sha256','https://max.ru/id9704048781_1_bot?start='.$token);
$pin=hash('sha256',json_encode([$tv,$pub,$post,$mid,$address],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
$index=[$tv=>[$pub,$post,$pin]];
$pair=['post_url'=>$post,'publication_id'=>$pub,'post_id'=>$pub,'hotel_id'=>$tv,'offer_id'=>$offer,
    'alias'=>'h1_'.substr(hash('sha256','anytour|'.$offer.'|'.$post),0,32)];
$row=['route'=>$token,'publication'=>$pub,'post'=>$post,'message_sha'=>$mid];
$calls=0;
$bind=static fn($p)=>$p===$pub?$pair:null;
$lookup=static function($p)use(&$calls,$row,$pub){++$calls;return $p===$pub?$row:null;};
$q='offer='.$offer.'&post='.rawurlencode($post);
$r=Max2HotelContactV190::request('GET',$q,'',$index,$bind,$lookup);
verify($r[0]===200&&json_decode($r[1],true)['token']===$token&&$calls===1,'VALID_ROUTE');
foreach(['max_124','max_0','x'] as $wrong)verify(Max2HotelContactV190::resolve($wrong,$post,$index,$bind,$lookup)===null,'WRONG_OFFER');
verify(Max2HotelContactV190::resolve($offer,$post.'x',$index,$bind,$lookup)===null&&$calls===1,'CROSS_POST_BEFORE_DB');
verify(Max2HotelContactV190::resolve($offer,$post,$index,static fn($p)=>array_replace($pair,['hotel_id'=>'124']),$lookup)===null&&$calls===1,'WRONG_CANONICAL_BEFORE_DB');
foreach(['route'=>'p_'.str_repeat('b',24),'publication'=>'999','post'=>$post.'x','message_sha'=>hash('sha256','other')] as $k=>$v)
    verify(Max2HotelContactV190::resolve($offer,$post,$index,$bind,static fn($p)=>array_replace($row,[$k=>$v]))===null,'CHANGED_'.$k);
verify(Max2HotelContactV190::resolve($offer,$post,$index,$bind,static fn($p)=>null)===null,'RETIRED');
verify(Max2HotelContactV190::request('POST',$q,'',$index,$bind,$lookup)[0]===405,'GET_ONLY');
verify(Max2HotelContactV190::request('GET',$q.'&offer='.$offer,'',$index,$bind,$lookup)[0]===400,'DUPLICATE_PARAMETER');
verify(Max2HotelContactV190::request('GET',$q,'/x',$index,$bind,$lookup)[0]===400,'PATH_INFO');
verify(Max2HotelContactV190::request('GET',$q,'',$index,$bind,static function($p){throw new RuntimeException();})[0]===503,'UPSTREAM_UNAVAILABLE');
echo "MAX190_CONTACT_CONTRACT_OK 190 canonical identities, synthetic exact route, cross-binding and unavailable rejections\n";
