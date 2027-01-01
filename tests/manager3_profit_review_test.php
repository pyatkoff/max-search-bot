<?php
declare(strict_types=1);
require_once __DIR__.'/../services/Manager3IdeaReminders.php';

// Synthetic batch. The API must only return a private check with no contact
// token. A high amount or a verified delivery alone is insufficient.
$day=86400;
$now=strtotime('2027-01-01 05:30 Europe/Moscow');
$last=$now-10*$day;
$date=strtotime('2027-01-04 00:00 Europe/Moscow');
$row=['id'=>9,'status'=>'manager','latest_message_id'=>40,'lead_outcome'=>'open','lead_stage_key'=>'working'];
$work=['task_id'=>null,'restricted'=>false,'needed'=>false,
    'evidence'=>['id'=>38,'at'=>$last-300,'interest'=>'request']];
$option=['departure'=>$date,'amount'=>240000,'nights'=>7];
$pkg=['id'=>40,'at'=>$last,'rub'=>240000,'options'=>[$option],'potential'=>true,'estimate_only'=>false];
$value=['source'=>'baseline','priced'=>true,'contextual'=>true,'fit'=>'match','days'=>3,
    'probability'=>0.01,'base_rub'=>16800,'value_rub'=>168];
$read=static fn(array $f=[],array $p=[],array $w=[],array $r=[],bool $closed=false)=>
    Manager3IdeaReminders::potential($r+$row,$w+$work,$f+$value,$p+$pkg,$closed,$now);
$checks=0;
$assert=static function(bool $ok,string $why)use(&$checks):void {
    if (!$ok) throw new RuntimeException('Failed '.$why);
    ++$checks;
};
$review=$read();
$assert(($review['idea']['action']??null)==='check_offer' && $review['turn']===null && $review['task_id']===null
    && $review['idea_next']==='review' && !$review['idea']['ghost']
    && !isset($review['idea']['price'],$review['idea']['draft']),'low but real expected value belongs in sales');
$assert($read(['fit'=>'unknown'])===$review,'near-term total merits verification without claiming suitability');
$assert(!$read(['fit'=>'unknown','days'=>4]),'unknown distant request');
$assert(!$read(['fit'=>'unknown'],['options'=>[['departure'=>$date+7*$day]+$option]]),'different quoted date');
$assert(!$read(['fit'=>'unknown'],['options'=>[['amount'=>350000]+$option]]),'near date and high price on separate options');
$assert(!$read(['fit'=>'unknown'],['options'=>[$option,['departure'=>$date+7*$day,'amount'=>240001]+$option]]),
    'same rounded commission on two dates must not create urgency');
$assert(!$read([],['estimate_only'=>true]),'unverified provenance');
$assert($read(['fit'=>'unknown'],['estimate_only'=>true,'inspection'=>true])===$review,'verified receipt after independent text');
$assert(!$read([],['at'=>$now-14*$day-1]),'old receipt');
$assert(!$read([],['at'=>$now-5*3600]),'customer has time to reply');
$assert(!$read([],['options'=>[['departure'=>$now-1]+$option]]),'expired trip');
$conflict=['fit'=>'partial','priced'=>false,'offer_window_conflict'=>true];
$receipt=['inspection'=>true];
$assert($read($conflict,$receipt)===$review && $read(['fit'=>'mismatch']+$conflict,$receipt)===$review,
    'a documented discrepancy needs a private review after discarding its total');
$short=['evidence'=>['interest'=>null]+$work['evidence']];
$adjust=new ReflectionMethod(Manager3IdeaValue::class,'adjust');
$form=['fresh'=>false,'reply_at'=>$last,'review'=>['fit'=>'partial','departure'=>$date+$day]+$option,
    'context'=>['age'=>10*$day,'interest'=>'request','trip'=>['from'=>$date,'until'=>$date,'adults'=>2,'min_nights'=>7]]];
$quote=$adjust->invoke(null,Manager3IdeaValue::general(),$form,$now);
$assert(!empty($quote['review_request']) && empty($quote['priced']) && $read($quote+['priced'=>false],$receipt,$short)===$review,
    'confirmed form survives a different departure even if the last answer was just the night count');
$wrongCity=$form;
$wrongCity['context']['interest']=null;
$wrongCity['context']['trip']+=['city_key'=>Manager3OfferGap::cityKey('Казань'),'children'=>0,'destination'=>'Египет'];
$wrongCity['review']=['fit'=>'mismatch','wrong_origin'=>true]+$option;
$window=static fn(array $item)=>$adjust->invoke(null,Manager3IdeaValue::general(),$item,$now);
$city=$window($wrongCity);
$assert(!empty($city['review_request']) && !empty($city['review_soon']) && !isset($city['deadline_days'])
    && empty($city['priced']) && Manager3IdeaReminders::reviewReason($row,$review['idea'],$short+$work,
        $city,$receipt+$pkg,$now)==='mismatch_soon', 'verified form checks the city without a new contact deadline');
$wrongCity['context']['trip']['until']+=$day;
$assert(empty($window($wrongCity)['review_soon']), 'a flexible request remains open past the proposed date');
$form['context']['trip']['unresolved']=true;
$assert(empty($adjust->invoke(null,Manager3IdeaValue::general(),$form,$now)['review_request']),
    'uncertain dates cannot grant a review');
$assert(!$read($conflict) && !$read(['priced'=>true]+$conflict,$receipt)
    && !$read(['historical_fit'=>true]+$conflict,$receipt)
    && !$read($conflict,['options'=>[['departure'=>$now-1]+$option]]+$receipt)
    && !$read($conflict,['at'=>$now-10*3600]+$receipt)
    && !$read($conflict,$receipt,['evidence'=>['interest'=>null]+$work['evidence']])
    && !$read($conflict,$receipt,['evidence'=>['interest'=>'pause']+$work['evidence']]),
    'a conflict alone cannot recover a dormant, expired, unverified or superseded request');
foreach ([['fit'=>'mismatch'],['offer_window_conflict'=>true],['historical_fit'=>true],
    ['offer_date_changed'=>true],['history_only'=>true],['aged'=>true],['sales_check'=>'party'],
    ['priced'=>false],['value_rub'=>0],['days'=>0]] as $v) $assert(!$read($v),'unusable estimate');
foreach (['decline','pause','ping','price','courtesy'] as $kind)
    $assert(!$read([],[],['evidence'=>['interest'=>$kind]+$work['evidence']]),'no escalation for '.$kind);
foreach ([['needed'=>true],['restricted'=>true],['new_handoff'=>true],['task_id'=>1],
    ['evidence'=>['at'=>$now-15*$day]+$work['evidence']],['evidence'=>['end'=>$now]+$work['evidence']]] as $w)
    $assert(!$read([],[],$w),'restricted or superseded');
$assert(!$read([],[],[],['lead_stage_key'=>'booking']) && !$read([],[],[],[],true),'CRM status');
$assert(!$read([],[],[],['latest_message_id'=>41]),'stale delivery');
$family=['adults'=>2,'children'=>1,'from'=>$date,'until'=>$date,'min_nights'=>7,'max_nights'=>7];
$quote=static function(array $offer)use($family,$now) {
    $item=['context'=>['age'=>60,'interest'=>'request','trip'=>$family],'fresh'=>true,
        'review'=>Manager3TripFit::compare($family,[$offer],$now)];
    return (new ReflectionMethod(Manager3IdeaValue::class,'adjust'))->invoke(null,Manager3IdeaValue::general(),$item,$now);
};
$unconfirmed=$quote(['adults'=>2,'amount'=>2000000]+$option);
$complete=$quote(['adults'=>2,'children'=>1]+$option);
$assert($unconfirmed['fit']==='unknown' && empty($unconfirmed['priced'])
    && $unconfirmed['base_rub']===ModeledConversionDealValue::UNKNOWN_BASE && $complete['priced']
    && $complete['value_rub']>$unconfirmed['value_rub'],'unconfirmed child cannot price a family');
$reset=(new ReflectionMethod(Manager3IdeaValue::class,'withoutQuote'))->invoke(null,$complete);
$assert(!isset($reset['priced']) && !empty($reset['offer_window_conflict'])
    && $reset['value_rub']===(int)round($reset['probability']*ModeledConversionDealValue::UNKNOWN_BASE),
    'superseded amount is removed from the forecast itself');
echo "PASS $checks Manager3 private profit reviews\n";
