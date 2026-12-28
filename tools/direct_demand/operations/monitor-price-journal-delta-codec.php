<?php
declare(strict_types=1);
// Lossless record codec. No I/O; guarded caller retains the original durable append.
function jdRaw(array $v):string{return json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";}
function jdNeed(bool $ok):void{if(!$ok)throw new RuntimeException('journal_delta_invalid');}
function jdDiff(mixed $a,mixed $b):?array{
    if($a===$b)return null;
    if(!is_array($a)||!is_array($b))return ['v',$b];
    $remove=[];$changes=[];$keys=[];
    foreach($a as $k=>$v){if(!array_key_exists($k,$b))$remove[]=$k;else $keys[]=$k;}
    foreach($b as $k=>$v){
        if(!array_key_exists($k,$a)){$keys[]=$k;$changes[]=[$k,['v',$v]];}
        elseif(($p=jdDiff($a[$k],$v))!==null)$changes[]=[$k,$p];
    }
    $order=$keys===array_keys($b)?null:array_keys($b);
    return ['a',$remove,$changes,$order];
}
function jdApply(mixed $a,?array $p,int $depth=0):mixed{
    jdNeed($depth<128);
    if($p===null)return $a;
    if(($p[0]??null)==='v'){jdNeed(count($p)===2&&array_key_exists(1,$p));return $p[1];}
    jdNeed(($p[0]??null)==='a'&&count($p)===4&&is_array($a)&&is_array($p[1])&&is_array($p[2])&&($p[3]===null||is_array($p[3])));
    foreach($p[1] as $k){jdNeed((is_int($k)||is_string($k))&&array_key_exists($k,$a));unset($a[$k]);}
    $seen=[];
    foreach($p[2] as $kv){jdNeed(is_array($kv)&&count($kv)===2&&(is_int($kv[0])||is_string($kv[0]))&&is_array($kv[1]));[$k,$v]=$kv;jdNeed(!isset($seen[$k]));$seen[$k]=true;$a[$k]=jdApply($a[$k]??null,$v,$depth+1);}
    if($p[3]!==null){$o=[];foreach($p[3] as $k){jdNeed((is_int($k)||is_string($k))&&array_key_exists($k,$a)&&!array_key_exists($k,$o));$o[$k]=$a[$k];}jdNeed(count($o)===count($a));$a=$o;}
    return $a;
}
function jdEncode(string $prev,string $next):string{
    jdNeed(strlen($prev)<=5000000&&strlen($next)<=5000000&&str_ends_with($prev,"\n")&&str_ends_with($next,"\n"));
    $a=json_decode($prev,true,128,JSON_THROW_ON_ERROR);$b=json_decode($next,true,128,JSON_THROW_ON_ERROR);
    jdNeed(is_array($a)&&is_array($b)&&($a['schema']??null)===1&&($b['schema']??null)===1);
    $p=jdDiff($a,$b);$raw=jdRaw(['schema'=>2,'kind'=>'delta','prev'=>hash('sha256',$prev),'next'=>hash('sha256',$next),'patch'=>$p]);
    // Never emit any non-identical reconstruction. Legacy full checkpoint is fallback.
    return strlen($raw)<strlen($next)&&jdRaw(jdApply($a,$p))===$next?$raw:$next;
}
function jdDecode(string $prev,string $raw):string{
    jdNeed(strlen($prev)<=5000000&&strlen($raw)<=5000000&&str_ends_with($prev,"\n")&&str_ends_with($raw,"\n"));
    $d=json_decode($raw,true,128,JSON_THROW_ON_ERROR);jdNeed(is_array($d));
    if(($d['schema']??null)===1)return $raw;
    jdNeed(array_keys($d)===['schema','kind','prev','next','patch']&&$d['schema']===2&&$d['kind']==='delta'&&is_string($d['prev'])&&is_string($d['next'])&&hash_equals(hash('sha256',$prev),$d['prev'])&&($d['patch']===null||is_array($d['patch'])));
    $a=json_decode($prev,true,128,JSON_THROW_ON_ERROR);jdNeed(is_array($a)&&($a['schema']??null)===1);
    $out=jdRaw(jdApply($a,$d['patch']));jdNeed(strlen($out)<=5000000&&hash_equals(hash('sha256',$out),$d['next']));return $out;
}
