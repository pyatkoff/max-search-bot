<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-roster.php';
require_once __DIR__.'/telegram-fastfill.php';
require_once __DIR__.'/telegram-anytour.php';

/**
 * Stateless rehearsal. Before a first turn use the registry inside its read transaction
 * to pin all 538 pre-edit rows. Keep this baseline inside the original protected journal.
 * Later turns must provide the journal's verified prior. An open intent must never reach
 * the editor. Nothing in this library issues a permit, sends a request or writes state.
 */
final class TelegramPricePreview
{
    private const FIRST=[
        'fastfill279'=>'d58f4e9453028b56e475a60b118a01c1de80a3712f15d4316ecd6281eccf1dcc',
        'step3_227'=>'7969462115f8070de8821a25f05520369edaaf4995de07a65e51eef341dc403e',
        'wave1_20'=>'cdab6376e105e17ed55b768f5433afbb2e93bbc469985f73e6784814688e448d',
        'xml12'=>'2af0f20d2861d7aa78d392f6a2d11e9e70fce3361cf337a60ab1bd351d079a63',
    ];

    private static function identity(array $s,array $row):string
    {
        return tg279Hash([$s['url'],(int)$row['publication_id'],(int)$row['version_id'],
            (int)$row['config_version'],$row['source_key'],(int)$row['source_id'],$row['snapshot_json'],
            $row['receipt_json'],hash('sha256',$row['start_payload'])]);
    }

    public static function baseline(array $records):array
    {
        tg279Need(count($records)===538,'incomplete_baseline');
        $pins=$groups=[];
        foreach(TelegramPriceRoster::all() as $tv=>$s){
            tg279Need(array_keys($records[$tv]??[])===[0],'ambiguous');
            $row=$records[$tv][0];
            $hash=self::identity($s,$row);
            $groups[$s['group']][$tv]=$hash;
            $pins[$tv]=$hash;
        }
        foreach(self::FIRST as $group=>$expected){
            $bytes='';
            ksort($groups[$group],SORT_NUMERIC);
            foreach($groups[$group] as $tv=>$hash)$bytes.=$tv."\t".$hash."\n";
            tg279Need(hash('sha256',$bytes)===$expected,'baseline_changed');
        }
        return $pins;
    }

    /** Each XML proof is a normalized projection of the same freshly validated snapshot.
     * Blank prices must remain blank. Include the exact rendered suffix, not just the amount. */
    public static function checkFeeds(array $s,array $item,array $telegram,array $all,string $revision,
        string $generated,int $now):?array
    {
        tg279Need($telegram===$all && preg_match('~^[0-9a-f]{64}$~D',$revision)===1
            && ($telegram['revision']??null)===$revision && ($telegram['url']??null)===$s['url']
            && ($telegram['id']??null)==='tg_'.$s['tv'] && ($item['tourvisorHotelId']??null)===$s['tv'],'xml');
        if(($item['state']??null)==='no_fresh_observation'){
            tg279Need(($item['offers']??null)===[] && array_key_exists('price',$telegram)
                && $telegram['price']===null && ($telegram['block']??null)==='','stale_xml');
            return null;
        }
        tg279Need(($item['state']??null)==='observed' && array_keys($item['offers']??[])===[0],'ambiguous_offer');
        $o=$item['offers'][0];
        $verified=tg279Price($s['tv'],$o,$generated,$now);
        tg279Need(($telegram['block']??null)===$verified['block'] && ($telegram['price']??null)===$o['price'],'terms');
        return $o;
    }

    /** $row includes fresh public_html, generatedAt and now. State comes only from the locked journal. */
    public static function plan(int $tv,array $row,array $item,array $telegram,array $all,string $revision,
        array $baseline,array $pending,array $held,array $previous):?array
    {
        $s=TelegramPriceRoster::all()[$tv]??null;
        tg279Need(is_array($s) && isset($baseline[$tv]) && !array_key_exists($tv,$pending)
            && !array_key_exists($tv,$held),'held');
        $prior=$previous[$tv]??null;
        if(array_key_exists($tv,$previous))tg279Need(is_array($prior),'unresolved');
        else tg279Need(self::identity($s,$row)===$baseline[$tv],'first_version_changed');
        $offer=self::checkFeeds($s,$item,$telegram,$all,$revision,$row['generatedAt'],$row['now']);
        if($offer===null)return null;
        $plan=$s['cid']===10?tg279Plan($s,$row,$offer,$prior):tg259Plan($s,$row,$offer,$prior);
        $suffix="\n\n".$telegram['block'];
        $button=$plan['reply_markup']['inline_keyboard'][0][0];
        tg279Need(str_ends_with($plan['caption'],$suffix)
            && hash('sha256',substr($plan['caption'],0,-strlen($suffix)))===$s['text']
            && hash('sha256',$button['url'])===$s['button'] && hash('sha256',$plan['photo'])===$s['photo']
            && $button['text']===($s['cid']===10?'✈️ Узнать стоимость тура':'✈️ Рассчитать на мои даты'),'content');
        return $plan;
    }
}
