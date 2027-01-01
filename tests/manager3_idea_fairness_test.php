<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3IdeaFeed.php';

function fairCheck(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

$now=1800000000;
(static function(int $now):void {
    $sale=new ReflectionMethod(Manager3IdeaFeed::class,'salesKey');
    $key=static fn(int $id,int $value,string $kind,int $age=0)=>$sale->invoke(null,$id,null,
        ['idea'=>['sales_check'=>$kind]],['evidence'=>['at'=>$now-$age]],[],$value,null,$now,null);
    $ordinary=$key(8,900,'first_check');
    $decision=$key(7,899,'decision');
    fairCheck($ordinary<$decision && $key(7,900,'decision',60)<$ordinary && $key(7,0,'decision')>$decision,
        'one more ruble wins across stages while equal forecasts use the verified stage');
    fairCheck($key(9,900,'first_check',1)<$key(8,900,'first_check',2) && $ordinary<$key(9,900,'first_check'),
        'equal forecasts and stages use recent customer evidence and finally the dialogue ID');
    $keys=$attention=[];
    foreach (range(1,51) as $id) {
        $keys[$id]=$key($id,200-$id,'opportunity');
        $attention[$id]='request';
    }
    $keys[52]=$key(52,300,'first_check');
    $attention[52]='booking';
    $attention[53]='soon';
    $attention[54]='handoff';
    $prefix=[52,...range(1,49)];
    $summary=Manager3SalesCoverage::summary(array_reverse($keys,true),$attention,$prefix);
    fairCheck($summary===['sales_total'=>52,'sales_top50'=>50,'sales_after50'=>2,
        'sales_above_floor'=>0,'sales_unlisted'=>2,'sales_unlisted_handoff'=>1,
        'sales_outside_booking'=>0,'sales_outside_soon'=>1,'sales_order_errors'=>0],
        'the best forecast leads the fifty regardless of stage and unlisted enquiries remain visible');
    $old=Manager3SalesCoverage::summary($keys,$attention,range(1,50));
    fairCheck($old['sales_above_floor']===1 && $old['sales_order_errors']===50 && $old['sales_outside_booking']===1,
        'an expensive sale omitted by the old stage-first ordering fails both checks');
    $swap=$prefix;
    [$swap[2],$swap[1]]=[$swap[1],$swap[2]];
    $wrong=Manager3SalesCoverage::summary($keys,$attention,$swap);
    fairCheck($wrong['sales_above_floor']===0 && $wrong['sales_order_errors']===2,
        'an inversion inside the fifty is visible even with no better forecast outside');
    $prefix[49]=51;
    fairCheck(Manager3SalesCoverage::summary($keys,$attention,$prefix)['sales_order_errors']===1,
        'the independent order check detects a missing fiftieth sale');
    $probe=static fn(array $f,array $signal=[],array $card=[])=>Manager3SalesCoverage::attention(
        ['needed'=>true,'since'=>$now-120],$signal,$f,$card,$now);
    fairCheck($probe(['deadline_days'=>1])==='soon' && $probe(['confirmed_request'=>true])==='request'
        && $probe([],['form_dispatch'=>['id'=>45]])==='handoff'
        && $probe(['priced'=>true,'fit'=>'match','days'=>3])==='soon'
        && $probe(['priced'=>true,'fit'=>'unknown','days'=>1],['evidence'=>['at'=>$now-60]])==='quote'
        && $probe(['priced'=>true,'fit'=>'mismatch','days'=>1],['evidence'=>['at'=>$now-60]])===''
        && $probe([],['next_action'=>'no_contact'],['idea'=>['sales_check'=>'checkout']])==='booking'
        && $probe(['priced'=>true,'fit'=>'match','days'=>3,'historical_fit'=>true])===''
        && $probe(['deadline_days'=>1],['next_action'=>'no_contact'])===''
        && $probe(['deadline_days'=>1],['evidence'=>['interest'=>'decline']])===''
        && $probe(['deadline_days'=>1],[],['deferral'=>['defer_until'=>$now+10]])==='',
        'only admissible signals require review and a handoff alone is never a sale');
})($now);
$make=static function(int $id,?int $age,?int $rub,array $signal=[]) use ($now): array {
    $row=['id'=>$id,'manager_id'=>1,'first_reply'=>true];
    $since=$age===null?null:$now-$age;
    return $row + Manager3IdeaFeed::rank($row,[
        'needed'=>true,'restricted'=>false,'task_id'=>null,'promise'=>false,'due'=>null,'since'=>$since,
    ],$signal+['input_id'=>$id,'input_at'=>$since],$now,$rub);
};
$old=$make(101,7200,null);
$young=$make(1,360,100);
fairCheck($old['sort']<$young['sort'],'a two-hour wait beats a six-minute inquiry with a positive estimate');
fairCheck($make(3,360,9500)['sort']<$old['sort'],'a missing estimate never outranks every priced inquiry');
fairCheck(!isset($make(1,899,100)['idea']['long_wait']) && $make(1,900,100)['idea']['long_wait']===true,
    'an exact fifteen-minute wait is marked');
fairCheck(!isset($make(1,null,100)['idea']['long_wait']),'missing receipts never invent wait time');
$boundary=strtotime('2026-12-27 21:00:00 UTC');
fairCheck(!Manager3IdeaFeed::oldCalendarDay('2026-12-19 23:59:59',$boundary-1)
    && Manager3IdeaFeed::oldCalendarDay('2026-12-19 23:59:59',$boundary)
    && !Manager3IdeaFeed::oldCalendarDay('2026-12-20',$boundary)
    && !Manager3IdeaFeed::oldCalendarDay('2026-02-29',$boundary)
    && !Manager3IdeaFeed::oldCalendarDay(null,$boundary),
    'legacy age uses valid calendar days across Moscow midnight with a full offset allowance');
fairCheck($make(4,null,90000)['sort'][0]>8 && $make(5,null,null,['support'=>true])['sort'][0]===0,
    'an unknown time cannot outrank verified offers or suppress current travel assistance');
fairCheck($make(2,340,5000)['sort']<$make(1,400,2000)['sort'],'within a wait interval expected value leads');
$sample=[$old];
foreach(range(1,100) as $id) $sample[]=$make($id,360,100);
$select=static function(array $sample,int $page=1,int $size=37): array {
    $order=new Manager3IdeaOrder($page);
    foreach (array_chunk($sample,$size) as $batch) $order->add($batch);
    $keys=$order->window($meta);
    return [array_keys($keys),$meta];
};
fairCheck($select($sample)[0][0]===101,'the previous 101st customer leads 100 newer inquiries');
$many=[];
foreach(range(1,350) as $id) $many[]=$make($id,100,9000,['ready_to_book'=>true]);
foreach(range(351,475) as $id) $many[]=$make($id,900+$id,100);
foreach(range(476,478) as $id) $many[]=$make($id,1,0,['support'=>true]);
foreach(range(479,583) as $id) $many[]=$make($id,5000,10000)+['deferral'=>['defer_until'=>$now+600-$id]];
[$first,$stats]=$select($many);
fairCheck(array_slice($first,0,100)===[476,477,478,...range(1,97)],
    'without service lanes an old wait never replaces a higher-ranked dialogue');
$mixed=[];
foreach (range(1,11) as $id) $mixed[]=$make($id,$id===3 ? 5400 : 360,2000-$id);
$mixed[]=$make(12,4200,100);
$mixed[]=$make(13,4000,90);
fairCheck($select($mixed)[0]===range(1,13) && $select(array_reverse($mixed),1,2)[0]===range(1,13),
    'neither the fifth nor the tenth sale is displaced by the oldest wait');
$lanes=[];
$salesKey=new ReflectionMethod(Manager3IdeaFeed::class,'salesKey');
foreach (range(1,125) as $id) {
    $kind=$id%2?'first_check':'decision';
    $sort=$salesKey->invoke(null,$id,null,['idea'=>['sales_check'=>$kind]],['evidence'=>['at'=>$now]],[],2000-$id,null,$now,null);
    $lanes[]=['id'=>$id,'idea_lane'=>$id%2?'sale':'both','sort'=>$sort];
    $lanes[]=['idea_lane'=>'urgent']+$make(1000+$id,1800,0,['support'=>true]);
}
$lanes[]=['idea_lane'=>'service']+$make(3000,120,0);
// Split before taking a page. An observation can only be a restricted summary.
(static function(array $lanes):void {
    $observations=[];
    foreach (range(5001,5124) as $id) $observations[]=['id'=>$id,'at'=>'2026-12-01T10:00:00Z','channel'=>'max'];
    $batch=[...$lanes,['id'=>4001,'sort'=>[20,0,4001],'idea'=>['backlog'=>true]],
        ['id'=>4002,'sort'=>[0],'deferral'=>['defer_until'=>100]]];
    $get=static function(string $feed,int $page) use ($batch,$observations):array {
        $o=new Manager3IdeaOrder($page,$feed,$observations);
        foreach (array_chunk(array_reverse($batch),19) as $chunk) $o->add($chunk);
        $keys=$o->window($meta,'session');
        unset($keys[4002]);
        return [array_keys($keys),$meta];
    };
    foreach (['all'=>375,'sale'=>125,'urgent'=>187,'watch'=>124,'review'=>1] as $feed=>$count) {
        $seen=[];$previous=null;
        foreach(range(1,(int)ceil($count/100)) as $p) {
            [$ids,$meta]=$get($feed,$p);
            fairCheck(($meta['feeds']??[])===['selected'=>$feed,'all'=>375,'urgent'=>187,'sale'=>125,'watch'=>124,'review'=>1]
                && $meta['ideas_total']===$count && $meta['deferred_total']===1,'distinct full feed totals '.$feed.' '.$p);
            fairCheck(($meta['ideas_previous_revision']??null)===$previous,'feed continuation '.$feed.' '.$p);
            $previous=$meta['ideas_revision'];
            array_push($seen,...$ids,...array_column($meta['observations'],'id'));
        }
        fairCheck(count($seen)===$count && count(array_unique($seen))===$count,'no repeated or missing rows in '.$feed);
        if ($feed==='sale') fairCheck($seen===range(1,125),'commission order independent of the urgent feed');
        if ($feed==='urgent') fairCheck(in_array(2,$seen,true)&&!in_array(1,$seen,true),'only dual and urgent replies');
        if ($feed==='all') fairCheck(array_slice($seen,-124)===range(5001,5124),'observations follow the last work item across pages');
        if ($feed==='watch') fairCheck($seen===range(5001,5124),'no conversation details granted to observation rows');
        if ($feed==='review') fairCheck($seen===[4001] && $meta['backlog_total']===1,'review has its independent page');
    }
    [$legacy,$meta]=$get('audit',1);
    fairCheck($meta['ideas_total']===252 && $meta['watch_rows']===$observations && count($legacy)===100,
        'private diagnostics preserve the native ranked page');
    $o=new Manager3IdeaOrder(1,'urgent');
    $o->add([['id'=>1,'idea_lane'=>'both','sort'=>[1],'urgent_sort'=>[0,2,900,1]],
        ['id'=>2,'idea_lane'=>'urgent','sort'=>[0,0,910,2]]]);
    fairCheck(array_keys($o->window($meta))===[2,1],'urgent support leads independent of sale value');
})($lanes);
[$start]=$select($lanes);
[$middle,$counts]=$select(array_reverse($lanes),2);
[$tail]=$select($lanes,3);
$complete=[...$start,...$middle,...$tail];
fairCheck(count($complete)===251 && count(array_unique($complete))===251 &&
    $start===$select(array_reverse($lanes),1,19)[0] && array_slice($start,0,50)===range(1,50) &&
    array_values(array_filter($complete,fn($id)=>$id<=125))===range(1,125) &&
    array_values(array_filter($complete,fn($id)=>$id>125))===[...range(1001,1125),3000] &&
    array_slice($start,0,10)===range(1,10) && in_array(1001,$start,true) &&
    $counts['lane_offsets']===['active'=>50,'urgent'=>50,'service'=>0],
    'independent service and sales queues retain rank, both lanes, coverage and first-page access');
fairCheck(count($first)===200 && $first[100]===583 && $stats===['ideas_page'=>1,'ideas_pages'=>5,'ideas_total'=>478,'deferred_total'=>105],
    'deferred work uses independent capacity and expiry order');
$seen=[];
foreach(range(1,5) as $page) {
    [$ids]=$select($many,$page,200);
    fairCheck($ids===$select(array_reverse($many),$page,19)[0],'page '.$page.' is independent of scan order and batch size');
    array_push($seen,...$ids);
}
sort($seen);
fairCheck($seen===range(1,583),'no duplicates or omissions across active and deferred pages');
fairCheck($select($many,PHP_INT_MAX)===$select($many,5),'an oversized page clamps to the last available page');
fairCheck($select([])[1]['ideas_pages']===1,'empty feed keeps page one');
fairCheck($select(array_slice($many,-105),2)[0]===range(483,479),'later deferred pages remain reachable without active work');

$onlyBookings=array_slice($many,0,100);
foreach (['task','review','thanks'] as $kind) {
    $task=$kind==='task';
    $row=['id'=>805,'manager_id'=>1];
    $entry=$row+Manager3IdeaFeed::rank($row,[
        'needed'=>true,'restricted'=>false,'task_id'=>$task ? 12 : null,'promise'=>false,
        'due'=>$task ? gmdate('Y-m-d H:i:s',$now+60) : null,'since'=>$now-7200,
    ],['input_id'=>11,'input_at'=>$now-7200,'courtesy'=>$kind==='thanks',
        'next_action'=>$kind==='review' ? 'no_contact' : null],$now);
    $position=array_search(805,$select([...$onlyBookings,$entry])[0],true);
    fairCheck($kind==='thanks' ? $position===false :
        ($position===false && $select([...$onlyBookings,$entry],2)[0]===[805] && $entry['idea_next']===$kind),'preserve later work while respecting '.$kind);
}

$stamp=static function(array $batch,int $page,string $key='test-session'): array {
    $order=new Manager3IdeaOrder($page);
    foreach (array_chunk($batch,27) as $rows) $order->add($rows);
    $order->window($meta,$key);
    return $meta;
};
$crossing=[$make(101,899,500)];
foreach (range(1,100) as $id) $crossing[]=$make($id,301,9000);
$revision=$stamp($crossing,1)['ideas_revision'];
fairCheck($stamp($crossing,2)['ideas_previous_revision']===$revision &&
    $stamp($crossing,2,'other')['ideas_previous_revision']!==$revision,'ordered prefixes agree across pages within a session');
$crossing[0]=$make(101,900,500);
fairCheck($stamp($crossing,2)['ideas_previous_revision']===$revision,'a wait threshold alone keeps the same sales prefix');
$held=array_slice($many,-105);
fairCheck($stamp($held,1)['ideas_revision']===$stamp($held,2)['ideas_previous_revision'],'deferred-only continuation remembers prior IDs');
for ($page=2;$page<=5;++$page) {
    fairCheck($stamp($many,$page-1)['ideas_revision']===$stamp($many,$page)['ideas_previous_revision'],
        'prior page fingerprint remains stable at page '.$page);
}

// A five-minute queue check is not a forecast of willingness to buy.
$turn=static function(int $id,int $age,?string $interest, int $rub=100,array $extra=[],?int $last=null) use($make,$now):array {
    return $make($id,$age,$rub,$extra+['input_at'=>$now-($last??$age),
        'evidence'=>['id'=>$id,'at'=>$now-($last??$age),'interest'=>$interest]]);
};
$stale=[];
foreach (['pause',null,'ping','price','booking'] as $i=>$type) {
    $old=$turn(1000+$i,54*86400,$type,100000,['ghost_ready'=>true,'ready_to_book'=>$type==='booking']);
    fairCheck(($old['idea']['backlog']??false) && $old['idea_next']==='review' && !$old['idea']['ghost']
        && !isset($old['idea']['long_wait']) && !isset($old['idea']['profit']),'old case '.$i.' stays available without false urgency');
    $stale[]=$old;
}
$live=[];
foreach (range(1,12) as $i) $live[]=$turn($i,120,'request',2000-$i);
[$sorted,$stats]=$select([...$stale,...$live]);
fairCheck(array_slice($sorted,0,12)===range(1,12) && $stats['backlog_total']===5 && count($sorted)===17,
    'backlog cannot take even the fifth place from live sales');
fairCheck($turn(19,54*86400,'booking',7000,['ready_to_book'=>true],15)['idea']['since']===gmdate('Y-m-d\TH:i:s\Z',$now-15),
    'a current decision supersedes a wait of several weeks');
fairCheck($turn(18,30,'request',7000)['sort']<$turn(19,3600,'price',200)['sort'],
    'a fresh qualified request beats an older objection');
fairCheck($turn(18,30,'request',7000)['sort']<$turn(19,3600,'request',200)['sort'],
    'a material difference in estimated value beats unbounded ageing within live requests');
fairCheck($turn(20,90000,'offer',900)['sort']<$turn(21,420,null,500)['sort'],
    'a current high-value offer question is not discounted twice at midnight plus a day');
fairCheck(($turn(2,30,'pause')['idea']['backlog']??false) && ($turn(2,30,'decline')['idea']['backlog']??false),
    'a pause and a refusal are not immediate sales calls');
fairCheck(!isset($turn(9,65,'price')['idea']['backlog']) && $turn(9,65,'price')['idea']['action']==='check_offer',
    'a fresh price objection is actionable');
fairCheck($turn(3,60,'request',200,['support'=>true])['sort'][0]===0, 'travel emergency stays first');
fairCheck(($turn(2,1200,'courtesy')['idea']['backlog']??false)
    && !isset($turn(2,1200,'courtesy',100,[],30)['idea']['backlog']),
    'a standalone acknowledgement cannot claim a waiting slot or hide an earlier question');
fairCheck($turn(2,90000,'offer')['idea']['action']==='check_offer'
    && $turn(2,90000,'offer')['sort']<$turn(3,120000,null)['sort'],
    'a concrete follow-up gets an offer check before an older generic message');
$offerReview=['id'=>55,'sort'=>[8,-700,-$now,55],'idea'=>['offer_at'=>gmdate('c',$now-86400)]];
fairCheck($select([$turn(2,90000,'offer'),$turn(3,110000,null),$offerReview])[0]===[2,55,3],
    'a qualified question precedes a delivered offer, then an older generic fragment');

// Asking how to book is a sales question. It is not a decision, a payment or support.
$question=static function(string $text,array $meta=[],int $age=20,array $signal=[],array $work=[],
    ?int $owner=null,int $tail=42,?int $rub=1667) use($now): ?array {
    $proof=Manager3IdeaInterest::evidence(['input_id'=>42,'input_text'=>$text,
        'input_meta'=>json_encode(ConversationRecordClock::stamp($meta,$now-$age))]);
    $row=['id'=>420,'manager_id'=>$owner,'latest_message_id'=>$tail,'status'=>$owner===null?'waiting_manager':'manager'];
    $input=$signal+['input_id'=>42,'input_at'=>$now-$age,'evidence'=>$proof]+Manager3IdeaSignals::intent($text,$meta);
    return Manager3IdeaFeed::rank($row,$work+['needed'=>true,'restricted'=>false,'task_id'=>null,
        'promise'=>false,'due'=>null,'since'=>$now-$age],$input,$now,$rub);
};
$how='А как бронирование происходит у вас?';
$ask=$question($how);
$checkout=static fn(int $value)=>[5,-1,-$value,0,1,PHP_INT_MAX,1,1,1,9];
fairCheck($ask['idea']['action']==='assign' && $ask['idea_next']==='assign'
    && $ask['sort']<$checkout(850) && $checkout(2000)<$ask['sort']
    && !str_contains(json_encode($ask),'booking_question'),
    'a current booking question competes with checkout reviews by value and keeps its assignment');
foreach ([null,0] as $rub) {
    $unpriced=$question($how,rub:$rub);
    fairCheck($unpriced['idea_next']==='assign' && $unpriced['sort'][1]===0,
        'a missing or zero forecast preserves the question without checkout priority');
}
foreach (['А как проходит бронирование тура?', 'Подскажите, пожалуйста, как можно забронировать этот тур?',
    'Что нужно для бронирования?', 'Как оформить тур?', 'Как оформить бронь?', 'Как происходит у вас бронирование?'] as $phrase) {
    $assigned=$question($phrase,[],20,[],[],7);
    fairCheck($assigned['idea']['action']==='check_offer' && $assigned['sort']<$checkout(850),
        'a direct booking process question remains an offer question');
}
fairCheck($question($how,[],20,[],['since'=>$now-19],null,43)['sort']<$checkout(850)
    && $question($how,[],20,[],['since'=>$now-19])['sort']>$checkout(850),
    'a verified handoff acknowledgement may follow the input but a later unrelated wait may not revive it');
foreach (['Как наше бронирование?', 'Как проверить бронь?', 'Как отменить бронирование?',
    'Спасибо, уже оплатили!', 'Как забронировать, если решим?', 'Как забронировать? Передумали.',
    'Говорят, как забронировать?', '«Как забронировать?»', 'Как оплатить?', 'Как забронировать место в самолёте?'] as $phrase) {
    fairCheck($question($phrase)['sort']>$checkout(850),'status, conditions and unrelated details get no booking question priority');
}
foreach ([['edited_at'=>$now],['forwarded'=>true],['type'=>'callback'],['is_spam'=>true],['is_hidden'=>true],
    ['attachments'=>[['type'=>'photo']]]] as $meta) {
    fairCheck($question($how,$meta)['sort']>$checkout(850),'indirect or changed content cannot establish booking interest');
}
fairCheck($question($how,[],86400)['sort']>$checkout(850)
    && $question($how,[],20,['idea_preview'=>'old'])['sort']>$checkout(850)
    && $question($how,[],20,['input_id'=>43])['sort']>$checkout(850)
    && $question($how,[],20,['next_action'=>'no_contact'])['sort']>$checkout(850)
    && $question($how,[],20,[],['needed'=>false])===null
    && $question($how,[],20,[],['task_id'=>1,'due'=>gmdate('Y-m-d H:i:s',$now-10)])['sort'][0]===2
    && $question('В отеле не видят нашу бронь')['sort'][0]===0
    && $question('Забронируйте этот тур')['sort'][0]===1,
    'age, exact turn, reply, contact, task, support and actual booking boundaries take precedence');

// A direct new date for a delivered selection competes on value with other
// live sales checks. Neither the old quote nor a changed input can promote it.
$reprice=static function(bool $gap=true,int $age=20,array $replace=[],array $override=[],int $tail=42,
    ?int $rub=1000,array $lead=[]) use($now):?array {
    $proof=Manager3IdeaInterest::evidence(['input_id'=>42,'input_text'=>'Шри-Ланка с 8 февраля 2 взрослых и ребенок',
        'input_meta'=>json_encode(ConversationRecordClock::stamp([],$now-$age))]);
    $row=$lead+['id'=>420,'manager_id'=>7,'latest_message_id'=>$tail,'status'=>'manager','lead_outcome'=>'open'];
    $work=$override+['needed'=>true,'restricted'=>false,'task_id'=>null,'promise'=>false,'due'=>null,'since'=>$now-$age];
    return Manager3IdeaFeed::rank($row,$work,$replace+['input_id'=>42,'input_at'=>$now-$age,'evidence'=>$proof],
        $now,$rub,false,false,null,$gap);
};
$newDate=$reprice();
fairCheck($newDate['sort']<$checkout(850) && $checkout(2000)<$newDate['sort']
    && $newDate['sort']<$reprice(false,rub:8000)['sort']
    && $newDate['idea']===$reprice(false)['idea'] && $newDate['turn']===42 && $newDate['idea_next']==='reply',
    'a verified new date ranks by current value without new powers or exposed signals');
fairCheck($reprice(age:86400)['sort']>$checkout(850)
    && $reprice(tail:43)['sort']>$checkout(850)
    && $reprice(replace:['input_id'=>41])['sort']>$checkout(850)
    && $reprice(replace:['idea_preview'=>'old'])['sort']>$checkout(850)
    && $reprice(replace:['next_action'=>'no_contact'])['sort']>$checkout(850)
    && $reprice(override:['since'=>$now-1])['sort']>$checkout(850)
    && $reprice(lead:['lead_stage_key'=>'booking'])['sort']>$checkout(850)
    && $reprice(lead:['lead_outcome'=>'won'])['sort']>$checkout(850)
    && $reprice(lead:['lead_stage_key'=>'lost'])['sort']>$checkout(850)
    && $reprice(override:['restricted'=>true])===null && $reprice(override:['needed'=>false])===null
    && $reprice(rub:null)['sort'][1]===0 && $reprice(rub:0)['sort'][1]===0,
    'only a priced current pending turn can receive priority for recalculation');
fairCheck($reprice(override:['task_id'=>4,'due'=>gmdate('Y-m-d H:i:s',$now-10)])['sort'][0]===2
    && $reprice(replace:['ready_to_book'=>true])['sort'][0]===1
    && $reprice(replace:['support'=>true])['sort'][0]===0
    && $reprice(replace:['sol'=>['priority'=>'high']])['sort'][0]===3,
    'a revised date never outranks support, booking instructions, deadlines or urgency');

$written=strtotime('2026-12-24 23:00:00 Europe/Moscow');
$midnight=strtotime('2026-12-26 00:00:00 Europe/Moscow');
$dateCase=static function(string $text,int $readAt,int $since,bool $help=false) use($written): array {
    $proof=Manager3IdeaInterest::evidence(['input_id'=>11,'input_text'=>$text,
        'input_meta'=>json_encode(ConversationRecordClock::stamp([],$written))]);
    return Manager3IdeaFeed::rank(['id'=>21,'manager_id'=>1],['needed'=>true,'restricted'=>false,'task_id'=>null,
        'promise'=>false,'due'=>null,'since'=>$since],['input_id'=>11,'input_at'=>$written,'evidence'=>$proof,'support'=>$help],$readAt);
};
fairCheck(!isset($dateCase('24–25 декабря',$midnight-1,$written)['idea']['backlog'])
    && isset($dateCase('24–25 декабря',$midnight,$written)['idea']['backlog']),'last calendar day includes the full Moscow day');
fairCheck(!isset($dateCase('24–25 декабря 2027',$midnight,$written)['idea']['backlog'])
    && !isset($dateCase('24–25 декабря',$midnight,$written,true)['idea']['backlog'])
    && !isset($dateCase('24–25 декабря',$midnight,$midnight-10)['idea']['backlog'])
    && !isset($dateCase('Думаем',$midnight,$midnight-10)['idea']['backlog']),
    'a future trip, help or later handoff cannot be hidden by a historical fragment');
$history=[];
foreach (range(1,205) as $i) $history[]=$turn(10000+$i,8*86400+$i,'request');
$inventory=[...$history,...$live];
[$page1,$stats]=$select($inventory);
$seen=[...$page1,...$select($inventory,2)[0],...$select($inventory,3)[0]];
fairCheck(array_slice($seen,0,12)===range(1,12) && count(array_unique($seen))===217 && $stats['backlog_total']===205
    && $stats['ideas_total']===217,'active and collapsed rows cross page boundaries without reordering or loss');

(static function():void {
    $time=strtotime('2027-02-01 10:37 Europe/Moscow');
    $opening=strtotime('2027-02-01 11:00 Europe/Moscow');
    $f=['priced'=>true,'fit'=>'match','probability'=>0.27,'value_rub'=>3200,'base_rub'=>11852,'source'=>'baseline'];
    $sale=['idea_lane'=>'sale','idea'=>['sales_check'=>'first_check']];
    $plan=static fn(array $card,array $fields,int $now=0)=>Manager3SalesCoverage::plan($card,$fields,3200,$now?:$time);
    $first=$plan($sale,$f);
    fairCheck($first['reason']==='first' && $first['next_at']===$opening && $first['fit']==='match'
        && $first['chance']==='20-39' && $first['commission']==='3000-4999'
        && count($first)===5,'a sales plan has a stable next check and indicative bands, never the source forecast');
    $mismatch=$plan(['idea_lane'=>'both','idea'=>[]],['fit'=>'mismatch']+$f);
    fairCheck($mismatch['reason']==='correct' && $mismatch['commission']==='unknown' && $mismatch['chance']==='unknown'
        && $plan(['idea_lane'=>'sale','idea'=>[]],['historical_fit'=>true]+$f)['fit']==='unknown'
        && $plan(['idea_lane'=>'sale','idea'=>[]],['priced'=>false]+$f)['commission']==='unknown',
        'an unsuitable or stale quote cannot become an apparent financial forecast');
    $hour=$plan(['idea_lane'=>'sale','idea'=>['sales_check'=>'checkout']],$f,$opening+37);
    fairCheck($hour['reason']==='booking' && $hour['next_at']===$opening+3600
        && $plan(['idea_lane'=>'sale','idea'=>[]],$f,$opening+37)['next_at']===$opening+4*3600
        && $plan(['idea_lane'=>'sale','idea'=>[]],$f,$opening+10*3600)['next_at']===$opening+86400,
        'after an opening, use Moscow business checkpoints without drifting on refresh');
    foreach (['urgent','service',null] as $lane)
        fairCheck($plan(['idea_lane'=>$lane],$f)===null,'no sale narrative outside a commercial lane '.($lane??'backlog'));
})();
