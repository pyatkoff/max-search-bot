<?php
declare(strict_types=1);

/** Offline routing review only. Never returns an edit or a replacement URL for dispatch. */
final class TelegramRecovery14
{
    public const DIGEST='7b5a0989bc38ceac36d3f819e184ce06be780007a02a3f0be4027fa1698e4937';
    public const OWNERS=[228=>498,516=>1146,877=>1981,1554=>9374,1654=>12111,2077=>28666,3726=>109900,3737=>111045];
    public const MISSING=[132,2493,4181,43676,70048,73974];

    private static function need(bool $pass, string $reason): void
    {
        if (!$pass) throw new RuntimeException('tg14_'.$reason);
    }

    /** Compare both XML snapshots against the verified table. A stale public
     * post cannot be treated as evidence of a current price or ownership change. */
    public static function review(string $raw,array $tg,array $all): array
    {
        self::need(hash('sha256',$raw)===self::DIGEST,'evidence');
        $audit=json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        self::need(count($tg)===1589 && count($all)===1589,'count');
        foreach($tg as $tv=>$url)self::need(($all[$tv]??null)===$url,'feed_difference');
        $plan=$button=$used=[];
        foreach($audit['entries'] as $entry) {
            $tv=$entry['tvid'];
            self::need(!isset($plan[$tv]) && $entry['write']===false && $entry['route_change']===false
                && ($tg[$tv]??null)===$entry['xml_url'],'scope');
            $item=['write'=>false,'replace_url'=>false,'review'=>[]];
            if (isset(self::OWNERS[$tv])) {
                self::need($entry['actual_tvid']===self::OWNERS[$tv] && $entry['status']==='wrong_tvid'
                    && $entry['candidates']===[] && $entry['xml_price']===null,'ownership');
                $item['hold']='wrong_tvid';
            } else {
                self::need(in_array($tv,self::MISSING,true) && $entry['cycle']==='waiting'
                    && $entry['status']==='missing_in_public_view','missing');
                $item['hold']='public_unavailable';
                foreach($entry['candidates'] as $candidate) {
                    $url=$candidate['url']; $hash=$candidate['button_url_sha256'];
                    self::need(!in_array($url,$tg,true) && !isset($used[$url]) && !isset($button[$hash]),'candidate_reused');
                    $used[$url]=$button[$hash]=true;
                    if ($candidate['role']==='original') {
                        self::need($candidate['registry_at_previous_read']==='check_existing_price_journal','original');
                        $reason=$candidate['exact_terms']?'check_journal_and_current_version':'check_journal_then_refresh_price';
                    } else {
                        self::need($candidate['registry_at_previous_read']==='pending_or_claimed','busy');
                        $reason='check_claim_no_retry';
                    }
                    $item['review'][$candidate['role']]=['reason'=>$reason,'checked_url'=>$url];
                }
                self::need(array_keys($item['review'])===['original','alternative'],'roles');
            }
            $plan[$tv]=$item;
        }
        self::need(count($plan)===14 && count($button)===12,'incomplete');
        return $plan;
    }
}
