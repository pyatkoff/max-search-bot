<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3IdeaFeed.php';

function priorityCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$now = 1800000000;
$rank = static function (?int $value, int $wait, array $signal=[], ?int $late=null, bool $needed=true, bool $promise=true)
    use ($now): ?array {
    return Manager3IdeaFeed::rank(['id'=>27,'manager_id'=>2,'first_reply'=>false],
        ['task_id'=>$late===null?null:7, 'needed'=>$needed,'restricted'=>false,'promise'=>$late!==null && $promise,
         'since'=>$needed?$now-$wait:null, 'due'=>$late===null?null:gmdate('Y-m-d H:i:s',$now-$late)],
        $signal+['input_id'=>11,'input_at'=>$now-$wait],$now,$value);
};
$higher = static fn($a,$b)=>$a['sort'] < $b['sort'];
$a=$rank(2800,60,['sol'=>['purchase_30d_pct'=>20]]);
$b=$rank(1400,240,['sol'=>['purchase_30d_pct'=>80]]);
priorityCheck($higher($a,$b), 'expected commission beats both raw probability and recency');
priorityCheck($higher($rank(2800,130),$a), 'longest current wait breaks ties');
priorityCheck($higher($rank(null,360),$rank(70000,15)), 'unpriced overdue first response is not starved');
priorityCheck($a['idea']['profit']===true && !str_contains(json_encode($a['idea']),'2800')
    && !isset($rank(null,2)['idea']['profit']), 'a private amount is never a display field');
$help=$rank(null,10,['support'=>true]);
$booking=$rank(100000,20,['ready_to_book'=>true]);
$promise=$rank(null,0,[],60,false);
priorityCheck($higher($help,$booking) && $higher($booking,$promise) && $higher($promise,$a),'guarded operational priorities');
$today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
$leaving=static function(?int $days,array $trip=[],array $signal=[],bool $form=false,?int $owner=2)use($now,$today) {
    $start=$today+($days ?? 1)*86400;
    return Manager3IdeaFeed::rank(['id'=>15,'manager_id'=>$owner],
        ['needed'=>true,'restricted'=>false,'task_id'=>null,'since'=>$now-90000,'promise'=>false,'due'=>null],
        $signal+['input_id'=>51,'input_at'=>$now-90000,'ghost_ready'=>true,
            'evidence'=>['id'=>51,'at'=>$now-90000,'interest'=>$form ? null : 'request',
            'trip'=>$trip ?: ($form ? [] : ['from'=>$start,'until'=>$start])]],$now,750,true,$form,$days);
};
foreach ([0,1,3] as $days) {
    $near=$leaving($days);
    priorityCheck($near['sort'][0]===3 && $higher($promise,$near) && $higher($near,$a)
        && !empty($near['idea']['departure_soon']) && !$near['idea']['ghost']
        && $near['idea']['action']==='prepare_selection','concrete trip deadline before sales reviews');
}
priorityCheck($leaving(3,[],[],true,null)['idea']['action']==='assign'
    && $leaving(4)['sort'][1]===-2 && $leaving(7)['sort'][1]===-2
    && $leaving(8)['sort'][1]===0,'one week of current demand ahead of internal checks');
foreach ([$leaving(null),$leaving(-1),$leaving(1,['target'=>$today+86400]),
    $leaving(1,['from'=>$today,'until'=>$today+30*86400]),$leaving(0,['from'=>$today-86400,'until'=>$today]),
    $leaving(1,[],['input_id'=>53]),$leaving(1,[],['next_action'=>'no_contact']),
    $leaving(1,[],['support'=>true]),$leaving(1,[],['ready_to_book'=>true])] as $other) {
    priorityCheck(!isset($other['idea']['departure_soon']),'never infer urgency or override the existing priority');
}
priorityCheck($higher($rank(null,10,['support'=>true,'ready_to_book'=>true],15),$booking), 'support beats another signal and a deadline');
priorityCheck($higher($rank(9000,20,['ready_to_book'=>true]),$rank(1000,90,['ready_to_book'=>true])), 'profit orders purchase decisions');
// A bound questionnaire ends with the bot's dispatch. There may be no
// direct reply shortcut and a short answer is not itself a purchase signal.
$firstRequest=static function(int $wait, bool $first=true, bool $confirmed=true, array $signal=[])use($now) {
    $time=$now-$wait-1;
    return Manager3IdeaFeed::rank(['id'=>88,'manager_id'=>2,'first_reply'=>$first],
        ['task_id'=>null,'needed'=>true,'restricted'=>false,'promise'=>false,'since'=>$time+1,'due'=>null],
        $signal+['input_at'=>$time,'form_dispatch'=>['id'=>90],
            'evidence'=>['id'=>90,'at'=>$time,'interest'=>null]],$now,550,true,$confirmed);
};
$unanswered=$firstRequest(19*3600);
priorityCheck($unanswered['sort'][1]===-1 && $unanswered['idea']['action']==='prepare_selection'
    && $unanswered['turn']===null && !$unanswered['idea']['ghost']
    && $higher($unanswered,$rank(25000,480)) && $higher($booking,$unanswered),
    'a current verified first request needs a reply ahead of routine follow-ups');
foreach ([$firstRequest(899),$firstRequest(3600,false),$firstRequest(3600,true,false),
    $firstRequest(86400),$firstRequest(3600,true,true,['next_action'=>'no_contact']),
    $firstRequest(3600,true,true,['form_dispatch'=>['id'=>91]])] as $entry) {
    priorityCheck($entry['sort'][1]!==-1,'no boost from short, stale, unbound or already answered forms');
}
$week = 7 * 86400;
priorityCheck($rank(null,0,[],$week,false)===null,'week-old promise cannot be a standalone idea');
priorityCheck($rank(null,8*86400,[],$week)===null,'same historical input cannot revive a week-old promise');
$handoff=$rank(7000,30,['input_at'=>$now-9*86400,'ready_to_book'=>true],8*86400);
priorityCheck($handoff['idea']['reason']==='waiting' && $handoff['turn']===null && !isset($handoff['idea']['profit'])
    && $handoff['idea']['baseline'] && $handoff['sort'][2]===-500,
    'a new handoff survives without reviving an obsolete buying signal');
priorityCheck($rank(null,8*86400,['input_at'=>$now-10],$week)['idea']['since']===gmdate('Y-m-d\TH:i:s\Z',$now-10),
    'a current question cannot inherit the expired wait');
priorityCheck($rank(null,0,[],$week-1,false)['idea']['reason']==='overdue', 'one second before a full week');
priorityCheck($higher($a,$rank(null,0,[],86401,false)), 'old promise leaves urgent work after a day');
$recent=$rank(2200,90,[],$week);
priorityCheck($recent['idea_next']==='reply' && !isset($recent['idea']['at']) && $recent['due']===null,'new question independent of stale deadline');
priorityCheck($rank(null,90,['courtesy'=>true],$week)['idea_next']==='review', 'old promise cannot revive a courtesy');
priorityCheck($rank(null,90,['courtesy'=>true],600)['idea_next']==='task','recent promise survives a courtesy');
$dormant=$rank(79000,90,[],30*86400,false,false);
priorityCheck($dormant['idea_next']==='review' && $dormant['idea']['backlog'] && $dormant['task_id']===7,
    'ordinary month-old work stays in the review list with the original task binding');
require_once __DIR__.'/../services/Manager3IdeaValue.php';
(static function():void {
    $adjust=new ReflectionMethod(Manager3IdeaValue::class,'adjust');
    $now=strtotime('2026-12-31 23:59:59 Europe/Moscow');
    $day=strtotime('2027-01-01 00:00:00 Europe/Moscow');
    $estimate=static function(int $departure,array $option=[],array $extra=[])use($adjust,$now):array {
        $trip=$extra+['from'=>$departure,'until'=>$departure];
        $item=['context'=>['age'=>300,'interest'=>'request','trip'=>$trip],'fresh'=>true,'review'=>$option];
        return $adjust->invoke(null,Manager3IdeaValue::general(),$item,$now);
    };
    $tomorrow=$estimate($day);
    $six=$estimate($day+5*86400);
    priorityCheck($tomorrow['value_rub']>$six['value_rub'] && $tomorrow['deadline_days']===1,
        'tomorrow and day six must not be a single flat urgency interval');
    $fit=['amount'=>240000,'departure'=>$day,'fit'=>'match'];
    $quoted=$estimate($day,$fit);
    $week=['from'=>$day,'until'=>$day,'min_nights'=>7,'max_nights'=>7];
    $tooLong=Manager3TripFit::compare($week,[['amount'=>2000000,'departure'=>$day,'nights'=>21]],$now);
    $weeks=$estimate($day,$tooLong,$week);
    priorityCheck($tooLong['fit']==='partial' && empty($weeks['priced']) && !empty($weeks['offer_window_conflict'])
        && $weeks['value_rub']<$quoted['value_rub'],
        'a three-week quote cannot price a one-week request on the same flight');
    $incompatible=['amount'=>2000000,'fit'=>'mismatch','departure'=>$day];
    $conflict=$estimate($day,$incompatible);
    priorityCheck($quoted['base_rub']===16800 && $quoted['value_rub']>$conflict['value_rub']
        && $conflict['value_rub']<$tomorrow['value_rub'] && empty($conflict['priced']),
        'an expensive incompatible package cannot outbid the actual trip');
    $changed=$estimate($day,['departure'=>$day+86400,'fit'=>'partial']+$fit);
    priorityCheck(!empty($changed['offer_window_conflict']) && $changed['value_rub']<$tomorrow['value_rub']
        && empty($changed['priced']), 'a different departure does not price the new request');
    $budget=$estimate($day,['amount'=>700000,'fit'=>'partial']+$fit,['budget'=>180000]);
    priorityCheck($budget['base_rub']===12600 && $budget['value_rub']<$quoted['value_rub']
        && !empty($budget['offer_window_conflict']), 'no boost for breaching the verified total ceiling');
    $flex=$estimate($day,[],['until'=>$day+10*86400]);
    priorityCheck($flex['value_rub']<$tomorrow['value_rub'] && !isset($flex['deadline_days']),
        'the start of a flexible window cannot be treated as the last feasible flight');
})();
echo "PASS Manager3 expected value order, deadline cutoffs and urgent support\n";
