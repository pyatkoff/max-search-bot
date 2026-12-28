<?php
declare(strict_types=1);
require_once __DIR__.'/monitor-price-journal-delta-codec.php';
// Bounded backwards anchor lookup; unchanged caller lock required.
// The last physical row and the full logical row are returned separately.
function jdTail($fp,int $size,int $maxBytes=16777216,int $maxDeltas=15):array {
    jdNeed(is_resource($fp)&&$size>0&&$maxDeltas>=1&&$maxDeltas<=15&&$maxBytes<=16777216);
    $pos=ftell($fp);jdNeed(is_int($pos));
    try{
        $offset=max(0,$size-$maxBytes);jdNeed(fseek($fp,$offset)===0);
        $raw=stream_get_contents($fp,$size-$offset+1);jdNeed(is_string($raw)&&strlen($raw)===$size-$offset&&str_ends_with($raw,"\n"));
        $head=0;if($offset>0){$at=strpos($raw,"\n");jdNeed($at!==false);$head=$at+1;}
        $end=strlen($raw);$rev=[];$anchor=null;$physical=null;
        while($end>$head&&count($rev)<=$maxDeltas){
            $prior=strrpos(substr($raw,0,$end-1),"\n");$start=max($head,$prior===false?0:$prior+1);
            $line=substr($raw,$start,$end-$start);jdNeed(strlen($line)<=5000000);
            $physical??=$line;$row=json_decode($line,true,128,JSON_THROW_ON_ERROR);jdNeed(is_array($row));
            if(($row['schema']??null)===1){$anchor=$line;break;}
            jdNeed(($row['schema']??null)===2&&($row['kind']??null)==='delta');
            $rev[]=$line;$end=$start;
        }
        jdNeed(is_string($anchor)&&is_string($physical)&&count($rev)<=$maxDeltas);
        foreach(array_reverse($rev)as $line)$anchor=jdDecode($anchor,$line);
        return [$physical,$anchor,count($rev)];
    }finally{jdNeed(fseek($fp,$pos)===0);}
}
