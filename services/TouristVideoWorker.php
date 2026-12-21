<?php
declare(strict_types=1);

require_once __DIR__.'/TouristVideoContext.php';
require_once __DIR__.'/TouristVideoAttachment.php';
require_once __DIR__.'/TouristVideoLinks.php';
require_once __DIR__.'/TouristVideoDecoder.php';
require_once __DIR__.'/TouristVideoProvider.php';

/** Bounded side worker. Never sends, marks read, updates business data or starts another draft. */
final class TouristVideoWorker
{
    private const LIMIT=16777216;

    public static function run(int $cid,int $mid,?callable $read=null,?callable $perceive=null): bool
    {
        if(PHP_SAPI!=='cli'||!TouristVideoCache::enabled()||ProjectConfig::projectId()!=='anytour'||$cid<1||$mid<1)return false;
        $until=microtime(true)+.25;
        do{
            $job=TouristVideoCache::lease('job'.($mid%97));
            if($job)break;
            usleep(10000);
        }while(microtime(true)<$until);
        if(!$job)return false;
        $slot=null;
        try{
            $state=TouristVideoCache::read($cid,$mid);
            if(($state['phase']??null)!=='queued'||!TouristVideoContext::matches($cid,$mid,$state))return false;
            $sources=$state['sources'];
            unset($state['sources']);
            $state['phase']='running';
            // Erase all private locators before network I/O and reject a repeated invocation.
            if(!TouristVideoCache::publish($cid,$mid,$state))return false;
            fclose($job);
            $deadline=$state['at']+TouristVideoContext::BUDGET;
            while(microtime(true)<$deadline){
                for($i=0;$i<3&&!$slot;$i++)$slot=TouristVideoCache::lease('slot'.$i);
                if($slot)break;
                usleep(50000);
            }
            $state['results']=[];
            // sources() puts speculative public posts last. Only spend leftover
            // time on them, without taking time away from an actual attachment.
            $known=count($sources)-count(array_column($sources,'unconfirmed_post'));
            foreach($sources as $index=>$source){
                $result=TouristVideoProvider::result([],false);
                $decoded=false;
                if(!$slot)$state['failure']='capacity';
                $remaining=($index<$known?$known:count($sources))-$index;
                $end=$remaining===1?$deadline:microtime(true)+($deadline-microtime(true))/$remaining;
                if($slot && microtime(true)<$end){
                    try{
                        $result=self::analyze($source,$end,$read,$perceive,$decoded);
                    }catch(Throwable $ignored){/* A broken clip is not evidence. */}
                }
                if(!$decoded&&!empty($source['unconfirmed_post']))continue;
                $state['probe']=false;
                $result['origin']=isset($source['url'])?'link':(!empty($source['forwarded'])?'forward':'attachment');
                $state['results'][]=$result;
                if($result['origin']==='attachment' && isset($source['file'])
                    &&preg_match('~\A\s*(?:пожалуйста[, ]+)?(?:(?:больше|мне)\s+){0,2}не\s+(?:пишите|писать|беспокойте|беспокоить)(?:\s+(?:мне|меня|больше)){0,2}[\s,.!]*\z~iu',$result['speech'])){
                    $state['stop']=true;
                    break;
                }
            }
            $state['phase']='done';
            if(!TouristVideoContext::matches($cid,$mid,$state))return false;
            return TouristVideoCache::publish($cid,$mid,$state);
        }finally{
            if(is_resource($slot))fclose($slot);
            if(is_resource($job))fclose($job);
            TouristVideoCache::prune();
        }
    }

    private static function analyze(array $source,float $deadline,?callable $read,?callable $perceive,bool &$decoded): array
    {
        $fail=TouristVideoProvider::result([],false);
        $until=min(microtime(true)+3.5,$deadline);
        $bytes=$read ? $read($source,self::LIMIT,$until) :
            (isset($source['file'])?TouristVideoAttachment::fetch($source['file'],self::LIMIT,$until)
                :TouristVideoLinks::fetch($source['url'],self::LIMIT,$until));
        if(!is_string($bytes)||$bytes===''||strlen($bytes)>self::LIMIT)return $fail;
        $clip=TouristVideoDecoder::decode($bytes,$deadline);
        unset($bytes);
        $decoded=(bool)$clip;
        if(!$decoded||microtime(true)>=$deadline)return $fail;
        return $perceive ? TouristVideoProvider::result($perceive($clip,$deadline),$clip['audio']!==null)
            :TouristVideoProvider::recognize($clip,$deadline);
    }
}
