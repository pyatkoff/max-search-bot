<?php
declare(strict_types=1);

/** Signed-off content candidates only. This class has no provider, journal or write authority. */
final class TelegramPriceRoster
{
    public const DIGEST='d0b2e770fa646e8f4e96e042e3bd360c50c4ee7fd7a098b138527ffd9351f1fd';
    public const GROUPS=['fastfill279'=>279,'step3_227'=>227,'wave1_20'=>20,'xml12'=>12];
    public const CONFLICTS=[228,516,877,1554,1654,2077,3726,3737];

    public static function decode(string $raw): array
    {
        if(hash('sha256',$raw)!==self::DIGEST)throw new RuntimeException('telegram_538_manifest');
        $rows=json_decode($raw,true,6,JSON_THROW_ON_ERROR);
        $result=$urls=$buttons=$photos=[];
        $counts=array_fill_keys(array_keys(self::GROUPS),0);
        foreach($rows as $item){
            [$tv,$cid,$mid,$group,$publication,$version,$text,$button,$photo]=$item;
            $channel=match($cid){6=>'anytour',10=>'any_toour'};
            $url='https://t.me/'.$channel.'/'.$mid;
            if(count($item)!==9 || !is_int($tv) || $tv<=0 || !is_int($mid) || $mid<=0
                || !isset($counts[$group]) || ($cid===10)!==($group==='fastfill279')
                || isset($urls[$url]) || isset($buttons[$button]) || isset($photos[$photo]) || isset($result[$tv])
                || in_array($tv,self::CONFLICTS,true))throw new RuntimeException('telegram_538_route');
            $result[$tv]=compact('tv','cid','mid','group','url','publication','version','text','button','photo');
            $urls[$url]=$buttons[$button]=$photos[$photo]=true;
            ++$counts[$group];
        }
        if($counts!==self::GROUPS)throw new RuntimeException('telegram_538_count');
        return $result;
    }

    public static function all():array
    {
        static $rows=null;
        return $rows??=self::decode(file_get_contents(__DIR__.'/telegram-538.json'));
    }
}
