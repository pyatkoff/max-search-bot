<?php
declare(strict_types=1);
require_once __DIR__.'/telegram-roster.php';
require_once __DIR__.'/telegram-fastfill.php';
require_once __DIR__.'/telegram-copy.php';

/**
 * Stateless rehearsal. Before a first turn use the registry inside its read transaction
 * to pin all pre-edit rows in each independent cohort. Keep this baseline inside the original protected journal.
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

    private const COPIES=[
        'legacy'=>'b765506df433c5d3049671c8c95fabbba4288274e887e127ceeee2e3b6017fe5',
        'moved'=>'6f370f59a6ab23c06a27bbe52cf58ab8e3c54ed153a755820f27d42718305f3f',
        'unavailable'=>'ca72eb4e37122344eac2c11da69acbeee8ae7805254c67c81901bf5620469ade',
        'xml'=>'d6179237a6fbe4165b65149ec6a929eaedff51f99f659dad5a86174a76f9b8c8',
    ];

    private static function identity(array $s,array $row):string
    {
        return tg279Hash([$s['url'],(int)$row['publication_id'],(int)$row['version_id'],
            (int)$row['config_version'],$row['source_key'],(int)$row['source_id'],$row['snapshot_json'],
            $row['receipt_json'],hash('sha256',$row['start_payload'])]);
    }

    public static function baseline(array $records):array
    {
        return self::pin($records,TelegramPriceRoster::all(),self::FIRST);
    }

    public static function copyBaseline(array $records):array
    {
        return self::pin($records,TelegramCopyRoster::all(),self::COPIES);
    }

    private static function pin(array $records,array $roster,array $digests):array
    {
        tg279Need(count($records)===count($roster),'incomplete_baseline');
        $pins=[];
        foreach($roster as $tv=>$s){
            tg279Need(array_keys($records[$tv]??[])===[0],'ambiguous');
            $row=$records[$tv][0];
            $hash=self::identity($s,$row);
            $pins[$tv]=$hash;
        }
        self::checkPins($pins,$roster,$digests);
        return $pins;
    }

    public static function verifyPins(array $pins):void
    {
        self::checkPins($pins,TelegramPriceRoster::all()+TelegramCopyRoster::all(),self::FIRST+self::COPIES);
    }

    private static function checkPins(array $pins,array $roster,array $digests):void
    {
        tg279Need(count($pins)===count($roster),'incomplete_baseline');
        $groups=[];
        foreach($roster as $tv=>$s){
            tg279Need(is_string($pins[$tv]??null) && preg_match('/\A[a-f0-9]{64}\z/D',$pins[$tv])===1,'pin_invalid');
            $groups[$s['group']][$tv]=$pins[$tv];
        }
        foreach($digests as $group=>$expected){
            $bytes='';
            ksort($groups[$group],SORT_NUMERIC);
            foreach($groups[$group] as $tv=>$hash)$bytes.=$tv."\t".$hash."\n";
            tg279Need(hash('sha256',$bytes)===$expected,'baseline_changed');
        }
    }

    /** Resolve the nine editorial version advances only after the entire baseline
     * has matched. Keep the original editorial version for the caption validator. */
    public static function historyKey(array $spec,array $row,array $baseline):array
    {
        $tv=$spec['tv'];
        $s=TelegramPriceRoster::all()[$tv]??TelegramCopyRoster::all()[$tv]??null;
        tg279Need($s===$spec && isset($baseline[$tv]) && self::identity($s,$row)===$baseline[$tv],'history_identity');
        $version=(int)$row['version_id'];
        if(isset(TG279_CURRENT_TEXT[$tv])){
            $snap=json_decode($row['snapshot_json'],true,64,JSON_THROW_ON_ERROR);
            tg279Need($s['cid']===10 && $version>$s['version'] && $s['text']===TG279_CURRENT_TEXT[$tv]
                && hash('sha256',$snap['text'])===$s['text'],'correction_version');
            $s['version']=$version;
        }
        return $s+['publication_id'=>(int)$row['publication_id'],'version_id'=>$version];
    }

    /** The feed may carry an editorial call to action after the six price lines.
     * Compare the exact terms, leaving the original Telegram copy untouched. */
    public static function terms(string $description,bool $priced):string
    {
        $parts=explode("\n\n💰 ",$description);
        tg279Need(count($parts)===($priced?2:1),'price_count');
        if(!$priced)return '';
        $split=explode("\n\n",$parts[1],2);
        tg279Need(substr_count($split[0],"\n")===5
            && !preg_match('/💰|₽|Цена найдена мониторингом|Вылет из Москвы/u',$split[1]??''),'price_tail');
        return '💰 '.$split[0];
    }

    /** Each XML proof is a normalized projection of the same freshly validated snapshot.
     * Blank prices must remain blank. Include the exact rendered suffix, not just the amount. */
    public static function checkFeeds(array $s,array $item,array $telegram,array $all,string $revision,
        string $generated,int $now):?array
    {
        tg279Need($telegram===$all && preg_match('~^[0-9a-f]{64}$~D',$revision)===1
            && ($telegram['revision']??null)===$revision && ($telegram['url']??null)===$s['url']
            && ($telegram['id']??null)==='tg_'.$s['tv'] && ($item['tourvisorHotelId']??null)===$s['tv'],'xml');
        if(in_array($item['state']??null,['no_fresh_observation','unread'],true)){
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
        return self::rehearse(false,$tv,$row,$item,$telegram,$all,$revision,$baseline,$pending,$held,$previous);
    }

    /** Separate opt-in. A receipt at the old destination is never a copy receipt. */
    public static function copyPlan(int $tv,array $row,array $item,array $telegram,array $all,string $revision,
        array $baseline,array $pending,array $held,array $previous):?array
    {
        return self::rehearse(true,$tv,$row,$item,$telegram,$all,$revision,$baseline,$pending,$held,$previous);
    }

    private static function rehearse(bool $copy,int $tv,array $row,array $item,array $telegram,array $all,string $revision,
        array $baseline,array $pending,array $held,array $previous):?array
    {
        $s=($copy?TelegramCopyRoster::all():TelegramPriceRoster::all())[$tv]??null;
        if($copy)tg279Need(is_array($s) && $s['hold']===null && !isset(TelegramPriceRoster::all()[$tv]),'copy_hold');
        tg279Need(is_array($s) && isset($baseline[$tv]) && !array_key_exists($tv,$pending)
            && !array_key_exists($tv,$held),'held');
        $prior=$previous[$tv]??null;
        if(array_key_exists($tv,$previous))tg279Need(is_array($prior),'unresolved');
        if($copy && $s['previous_price'])tg279Need($prior!==null,'copy_unverified_price');
        if($prior===null || ($copy && !isset($prior['record_id'])))tg279Need(self::identity($s,$row)===$baseline[$tv],'first_version_changed');
        $offer=self::checkFeeds($s,$item,$telegram,$all,$revision,$row['generatedAt'],$row['now']);
        if($offer===null)return null;
        if($copy)$plan=tg218Plan($s,$row,$offer,$prior);
        else $plan=$s['cid']===10?tg279Plan($s,$row,$offer,$prior):tg259Plan($s,$row,$offer,$prior);
        $suffix="\n\n".$telegram['block'];
        $button=$plan['reply_markup']['inline_keyboard'][0][0];
        tg279Need(str_ends_with($plan['caption'],$suffix)
            && hash('sha256',substr($plan['caption'],0,-strlen($suffix)))===($copy?$s['base']:$s['text'])
            && hash('sha256',$button['url'])===$s['button'] && hash('sha256',$plan['photo'])===$s['photo']
            && $button['text']===($s['cid']===10?'✈️ Узнать стоимость тура':'✈️ Рассчитать на мои даты'),'content');
        return $plan;
    }
}
