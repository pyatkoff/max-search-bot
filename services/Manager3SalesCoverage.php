<?php
declare(strict_types=1);

/** Audit only. A reason to check a dialogue never creates a card or permits contact. */
final class Manager3SalesCoverage
{
    public const SIGNALS=['','booking','soon','request','offer','handoff','quote'];

    /** Called after scope, outcome, service and restriction checks. Look for
     * evidence independently of whether a sales key was ever produced. */
    public static function attention(array $work,array $signal,array $value,array $card,int $now): string
    {
        if (!empty($card['deferral']['defer_until']) || !empty($work['restricted']) || !empty($signal['support'])) return '';
        $proof=$signal['evidence']??$work['evidence']??[];
        $interest=$proof['interest']??null;
        if (in_array($interest,['decline','pause'],true)) return '';
        $check=$card['idea']['sales_check']??'';
        if (in_array($check,['decision','checkout','terms'],true)) return 'booking';
        if (($signal['next_action']??null)==='no_contact' || !empty($signal['idea_preview'])
            || in_array($interest,['courtesy','ping'],true)) return '';
        $at=$proof['at']??0;
        $recent=$at>$now-14*86400 && $at<=$now && empty($work['new_handoff']);
        if ($recent && ($interest==='booking' || !empty($proof['booking_question']))) return 'booking';
        $offer=!empty($value['priced']) && empty($value['historical_fit']) && empty($value['offer_date_changed'])
            && empty($value['offer_window_conflict']) && in_array($value['fit']??null,['match','partial'],true)
            && ($value['days']??0)>0;
        if (in_array($value['deadline_days']??null,[0,1,2,3],true) || ($offer && $value['days']<=3)
            || ($recent && !empty($value['review_soon']))) return 'soon';
        if ($offer) return 'offer';
        // A near-term total with incomplete fit merits inspection only.
        // Never reinterpret the offered date as a confirmed travel window.
        if ($recent && !empty($value['priced']) && in_array($value['days']??null,[1,2,3],true)
            && empty($value['historical_fit']) && empty($value['offer_date_changed'])
            && empty($value['offer_window_conflict']) && ($value['fit']??'unknown')==='unknown') return 'quote';
        if (!empty($value['confirmed_request']) || ($recent && in_array($interest,['request','offer'],true))) return 'request';
        // A pending turn can merit inspection even if form parsing failed.
        if (!empty($work['needed']) && ($work['since']??0)>$now-3*86400 && $work['since']<=$now
            && (isset($signal['form_dispatch']) || ($recent && isset($signal['input_id'])))) return 'handoff';
        return '';
    }

    /** Compare every batch to the actual first 50 visible sales. Independent
     * sort, no paging replay or extra database work. Amounts and IDs stay local. */
    public static function summary(array $keys,array $signals,array $prefix): array
    {
        asort($keys);
        $expected=array_slice(array_keys($keys),0,50);
        $differences=count(array_diff_assoc($expected,$prefix))+max(0,count($prefix)-count($expected));
        $top=array_fill_keys($prefix,true);
        $inside=array_intersect_key($keys,$top);
        $outside=array_diff_key($keys,$top);
        // Expected rubles are negated so that the best forecast sorts first.
        $floor=$inside ? max(array_column($inside,0)) : null;
        $higher=$floor===null ? 0 : count(array_filter($outside,static fn($k)=>$k[0]<$floor));
        $missed=array_diff_key($signals,$keys);
        $other=array_count_values(array_diff_key($signals,$top));
        return ['sales_total'=>count($keys),'sales_top50'=>count($inside),'sales_after50'=>count($outside),
            'sales_above_floor'=>$higher,'sales_unlisted'=>count($missed),
            'sales_unlisted_handoff'=>count(array_keys($missed,'handoff',true)),
            'sales_outside_booking'=>$other['booking']??0,'sales_outside_soon'=>$other['soon']??0,
            'sales_order_errors'=>$differences];
    }
}
