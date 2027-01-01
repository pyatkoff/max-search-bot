<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once __DIR__.'/../services/Manager3ReadPortV1.php';
require_once __DIR__.'/../services/Manager3ReadV1.php';

class IdeasLegacyPort implements Manager3ReadPortV1
{
    public function __construct(public array $page) {}
    public function session(): array { throw new LogicException(); }
    public function inbox(string $csrf, string $binding): array { return $this->page; }
    public function conversation(string $csrf, string $binding, int $id): array { throw new LogicException(); }
    public function attachment(string $csrf, string $binding, int $id, int $message, int $index, string $revision): array
    {
        throw new LogicException();
    }
}

final class IdeasPort extends IdeasLegacyPort
{
    public int $requested = 0;
    public function ideas(string $csrf, string $binding, int $page=1): array
    {
        $this->requested = $page;
        if ($csrf !== 'test' || $binding !== str_repeat('a',64)) throw new Manager3ReadDenied('denied',403);
        return $this->page;
    }
}

$row = ['id'=>8, 'project_key'=>'anytour', 'channel'=>'max', 'display_name'=>'Test',
    'last_preview_text'=>'', 'priority_reason'=>'recent', 'next_action'=>'reply'];
$idea = ['action'=>'reply','reason'=>'waiting','ghost'=>true,
    'at'=>'2028-02-29T10:00:00Z','since'=>'2028-02-29T09:00:06Z'];
$page = ['ok'=>true,'viewer_id'=>7,'has_more'=>false,'conversations'=>[$row]];
$smart = $page;
$smart['conversations'][0]['idea'] = $idea;
$legacy = new IdeasLegacyPort($page);
$app = new IdeasPort($smart);
$app->page['conversations'][0]['idea'] += ['draft'=>'private','purchase_30d_pct'=>90];
$app->page['conversations'][0]['private'] = true;
$read = static fn($port, $ideas, $csrf = 'test', $page = 1) =>
    Manager3ReadV1::read($port,$csrf,str_repeat('a',64),null,null,'',ideas:$ideas,page:$page);

if (Manager3ReadV1::supportsIdeas($legacy) || !Manager3ReadV1::supportsIdeas($app)
    || $read($legacy,false) !== [$page,null] || $read($app,false) !== [$page,null]
    || $read($app,true) !== [$smart,null]) throw new RuntimeException('unexpected ideas projection');
foreach ([[$legacy,'test',400],[$app,'revoked',403]] as [$port,$csrf,$status]) {
    try { $read($port,true,$csrf); throw new LogicException('unexpected access'); }
    catch (Manager3ReadDenied $e) { if ($e->getCode() !== $status) throw $e; }
}
$perspective = static fn($port,?int $id) => Manager3ReadV1::perspective($port,'test',str_repeat('a',64),$id,1);
foreach ([$legacy,$app] as $old) {
    try { $perspective($old,8); throw new LogicException('ordinary queue returned as a manager perspective'); }
    catch (Manager3ReadDenied $e) { if ($e->getCode() !== 400) throw $e; }
}
$extension = new class($app->page) extends IdeasLegacyPort {
    public function canSelectManager(): bool { return true; }
    public function perspectiveReason(string $csrf,string $binding,int $manager,int $id): array { return $this->page; }
    public function ideas(string $csrf,string $binding,int $page=1): array { throw new LogicException(); }
    public function perspective(string $csrf,string $binding,?int $manager,int $page): array { return $this->page; }
};
foreach ([null,7,9,'8'] as $wrong) {
    $extension->page = $app->page + ($wrong===null ? [] : ['view_manager_id'=>$wrong]);
    try { $perspective($extension,8); throw new LogicException('perspective identity mismatch'); }
    catch (UnexpectedValueException $e) { if ($e->getMessage()!=='invalid_manager3_perspective') throw $e; }
}
$extension->page = $app->page + ['view_manager_id'=>8];
if ($perspective($extension,8)!==$smart+['view_manager_id'=>8]) throw new RuntimeException('unexpected perspective fields');
$directory=['ok'=>true,'viewer_id'=>7,'managers'=>[['id'=>8,'name'=>'Test']]];
$extension->page=$directory+['secret'=>true];
$extension->page['managers'][0]['login']='private';
if ($perspective($extension,null)!==$directory) throw new RuntimeException('unexpected manager directory fields');
$explain=static fn($port)=>Manager3ReadV1::perspectiveReason($port,'test',str_repeat('a',64),8,101);
try { $explain($app); throw new LogicException('old port cannot explain'); }
catch (Manager3ReadDenied $e) { if ($e->getCode()!==400) throw $e; }
$answer=['ok'=>true,'viewer_id'=>7,'view_manager_id'=>8,'conversation_id'=>101,'reason'=>'waiting_customer'];
$extension->page=$answer+['draft'=>'PRIVATE','amount'=>123456];
if ($explain($extension)!==$answer) throw new LogicException('private reason fields');
foreach (['booking_record','no_clock','no_receipt','pending_send'] as $reason) {
    $extension->page=['reason'=>$reason]+$answer;
    if ($explain($extension)!==$extension->page) throw new LogicException('lost explanation');
}
foreach ([['ok'=>false],['viewer_id'=>8],['viewer_id'=>'7'],['view_manager_id'=>9],['conversation_id'=>102],
    ['reason'=>'PRIVATE'],['reason'=>null],['reason'=>[]]] as $wrong) {
    $extension->page=$wrong+$answer;
    try { $explain($extension); throw new LogicException('malformed reason accepted'); }
    catch (UnexpectedValueException $expected) {}
}
$invalid = [null, [], ['action'=>'reply'], ['action'=>'raw']+$idea, ['reason'=>'hidden']+$idea,
    ['ghost'=>1]+$idea, ['at'=>'2027-02-29T09:00:00Z']+$idea, ['since'=>null]+$idea,
    ['since'=>'2028-02-29 10:00:00']+$idea, ['at'=>'2028-02-29T24:00:00Z']+$idea];
$valid = [];
foreach (['profit','baseline','long_wait'] as $flag) {
    $valid[] = [$flag=>true] + $idea;
    foreach ([false, null, 0, 1, 'true', [], 78.9] as $bad) $invalid[] = [$flag=>$bad] + $idea;
}
$day = '2028-02-29';
foreach (['reply','clarify','check_offer','prepare_selection','check_booking','promise','task','assign','review'] as $action) {
    $current = ['action'=>$action,'reason'=>'new_request'] + $idea;
    $valid[] = $current;
    $invalid[] = $current + ['day'=>$day];
}
$pairs = ['reprice'=>['near_departure','later_departure'], 'ask_review'=>['returned'],
    'early_booking'=>['early_interest','past_early'], 'new_year'=>['holiday_interest']];
foreach ($pairs as $action=>$allowed) {
    $dated = in_array($action, ['reprice','ask_review'], true);
    foreach (array_merge(['waiting','new_request'], ...array_values($pairs)) as $reason) {
        $summary = ['action'=>$action,'reason'=>$reason,'ghost'=>false];
        $current = $dated ? $summary + ['day'=>$day] : $summary;
        if (!in_array($reason, $allowed, true)) {
            $invalid[] = $current;
            continue;
        }
        $valid[] = $current;
        $invalid[] = ['action'=>'reply'] + $summary;
        $invalid[] = $dated ? $summary : $summary + ['day'=>$day];
        $invalid[] = ['ghost'=>true] + $current;
        $invalid[] = ['ghost'=>0] + $current;
        foreach (['at','since'] as $key) {
            $invalid[] = $current + [$key=>$idea[$key]];
            $invalid[] = $current + [$key=>null];
        }
        if ($dated) foreach ([null,20280229,'0000-01-01','2100-02-29','2028-04-31','2028-2-29',
            '2028-13-01',$day.'T00:00:00Z',$day."\n"] as $badDay) $invalid[] = $summary + ['day'=>$badDay];
    }
}
foreach ($valid as $expected) {
    $app->page['conversations'][0]['idea'] = $expected + ['draft'=>'private','score'=>100];
    $smart['conversations'][0]['idea'] = $expected;
    if ($read($app,true) !== [$smart,null] || $read($app,false) !== [$page,null]) {
        throw new LogicException('unexpected trip idea projection');
    }
}
foreach ($invalid as $bad) {
    $app->page['conversations'][0]['idea'] = $bad;
    try { $read($app,true); throw new LogicException('malformed idea accepted'); }
    catch (UnexpectedValueException $expected) {}
}

// Only Ideas can append an undo group. Both capacities apply after projection.
$normal = $row + ['latest_message_id'=>12, 'idea'=>['action'=>'reply','reason'=>'incoming','ghost'=>false],
    'defer_version'=>str_repeat('b',64), 'defer_now'=>1700000000, 'defer_until'=>0];
$held = ['defer_until'=>1700000900] + $normal;
$make = static function(int $active, int $deferred) use ($normal, $held): array {
    $entries = [];
    for ($i=0; $i<$active+$deferred; ++$i) $entries[] = ['id'=>$i+1] + ($i<$active ? $normal : $held);
    return $entries;
};
$app->page['conversations']=$make(100,100);
if (count($read($app,true)[0]['conversations'])!==200) throw new LogicException('missing undo group');
foreach ([[false,100,1],[true,101,0],[true,0,101],[true,100,101],[true,101,100]] as [$ideas,$active,$deferred]) {
    $app->page['conversations']=$make($active,$deferred);
    try { $read($app,$ideas); throw new LogicException('overfull page accepted'); }
    catch (UnexpectedValueException $expected) {}
}
foreach ([['reason'=>'urgent'], ['action'=>'promise'], ['action'=>'task'], ['at'=>'2028-02-29T10:00:00Z']] as $work) {
    $app->page['conversations']=[['idea'=>$work+$normal['idea']]+$held];
    if (isset($read($app,true)[0]['conversations'][0]['defer_version'])) throw new LogicException('commitment hidden');
}

// Pagination is optional as a group for the legacy port. The two lists have independent offsets.
$meta = ['ideas_page'=>2, 'ideas_pages'=>2, 'ideas_total'=>101, 'deferred_total'=>102];
$meta += ['ideas_revision'=>str_repeat('c',64),'ideas_previous_revision'=>str_repeat('d',64)];
$app->page = $meta + ['conversations'=>$make(1,2)] + $page;
if ($app->requested !== 1 || array_intersect_key($read($app,true,page:2)[0],$meta) !== $meta) {
    throw new LogicException('missing page metadata');
}
if ($app->requested !== 2 || isset($read($app,false)[0]['ideas_page'])) throw new LogicException('misdirected page');
foreach ([0,-1,9007199254740992] as $bad) {
    try { $read($app,true,page:$bad); throw new LogicException('invalid page requested'); }
    catch (Manager3ReadDenied $e) { if ($e->getCode() !== 400) throw $e; }
}
$badPages = [];
foreach ([['ideas_page'=>0],['ideas_page'=>3],['ideas_pages'=>1],['ideas_pages'=>3],
    ['ideas_total'=>'101'],['ideas_total'=>100],['ideas_total'=>102],['deferred_total'=>-1],
    ['deferred_total'=>9007199254740992],['deferred_total'=>103],['has_more'=>true]] as $change) $badPages[] = $change + $meta;
foreach (['ideas_previous_revision','ideas_revision'] as $key) {
    foreach (['wrong',null,[],str_repeat('a',65)] as $bad) $badPages[]=[$key=>$bad]+$meta;
}
foreach (['ideas_page','ideas_pages','ideas_total','deferred_total'] as $key) $badPages[] = array_diff_key($meta,[$key=>true]);
foreach ($badPages as $bad) {
    $app->page = $bad + ['conversations'=>$make(1,2)] + $page;
    try { $read($app,true,page:2); throw new LogicException('inconsistent page accepted'); }
    catch (UnexpectedValueException $expected) {}
}
$app->page = ['ideas_total'=>3, 'conversations'=>$make(0,2)] + $meta + $page;
if (count($read($app,true,page:2)[0]['conversations']) !== 2) throw new LogicException('missing deferred-only page');
$app->page = ['ideas_page'=>1, 'ideas_pages'=>1, 'ideas_total'=>0, 'deferred_total'=>0, 'conversations'=>[]] + $page;
if ($read($app,true)[0]['ideas_pages'] !== 1) throw new LogicException('empty queue has no page');
$review=['next_action'=>'review']+$row;
$offer=['action'=>'check_offer','reason'=>'review','ghost'=>false,'offer_at'=>'2026-12-25T10:00:00Z'];
$old=['action'=>'review','reason'=>'review','ghost'=>false,'backlog'=>true];
$live=['action'=>'prepare_selection','reason'=>'waiting','ghost'=>false,'baseline'=>true,'contextual'=>true];
$app->page=['ideas_total'=>3,'backlog_total'=>1,'conversations'=>[
    $row+['idea'=>$live],['id'=>9,'idea'=>$offer]+$review,['id'=>10,'idea'=>$old]+$review,
]]+$app->page;
if ($read($app,true)[0]!=$app->page) throw new LogicException('review page projection');
$original=$app->page;
foreach (['requested','quoted','mismatch','mismatch_soon'] as $reason) {
    $item=['idea_lane'=>$reason==='mismatch'?'sale':'both','offer_review_reason'=>$reason,'idea'=>$offer]+$review;
    $app->page['conversations'][1]=$item+['fresh_question'=>true,'latest_message_id'=>17,'value_rub'=>2500];
    $extension->page=$app->page+['view_manager_id'=>8];
    $current=static fn()=>Manager3ReadV1::read($app,'test',str_repeat('a',64),null,null,'',ideas:true,salesChecks:true)[0];
    $view=Manager3ReadV1::perspective($extension,'test',str_repeat('a',64),8,1,salesChecks:true);
    if ($current()['conversations'][1]!=$item || $view['conversations'][1]!=$item
        || $read($app,true)[0]['conversations'][1]['idea_lane']!=='sale'
        || isset($read($app,true)[0]['conversations'][1]['offer_review_reason'])
        || isset($read($app,false)[0]['conversations'][1]['offer_review_reason'])) throw new LogicException('unsafe offer review');
    $feed=$reason==='mismatch'?'sale':'urgent';
    $snapshot=['ideas_page'=>1,'ideas_pages'=>1,'ideas_total'=>1,'deferred_total'=>0,'observations'=>[],
        'feeds'=>['selected'=>$feed,'all'=>1,'sale'=>1,'urgent'=>(int)($feed==='urgent'),'watch'=>0,'review'=>0],
        'conversations'=>[$item]]+$page;
    if (Manager3ReadV1::project('ideas',$snapshot,'','',feed:$feed)[0]['conversations'][0]!=$item)
        throw new LogicException('missing offer check in a selected feed');
    foreach ([['offer_review_reason'=>'private'],['offer_review_reason'=>null],['offer_review_reason'=>[]],
        ['idea_lane'=>$reason==='mismatch'?'both':'sale'],['next_action'=>'reply'],['idea'=>$live]] as $bad) {
        $app->page['conversations'][1]=$bad+$item;
        try { $current(); throw new LogicException('invalid offer review accepted'); }
        catch (UnexpectedValueException $expected) {}
    }
}
$app->page=$original;
$receipt=['now'=>123,'deadline'=>28800,'until'=>0,'version'=>str_repeat('c',64)];
foreach ([1,2] as $slot) {
    $item=&$app->page['conversations'][$slot];
    if ($slot===1) $item['idea_lane']='sale';
    $item['review']=$receipt;
    if ($slot===2) $item['review']['until']=$receipt['deadline'];
    $extension->page=$app->page+['view_manager_id'=>8];
    if ($read($app,true)[0]['conversations'][$slot]!=$item ||
        isset($read($app,false)[0]['conversations'][$slot]['review']) ||
        ($perspective($extension,8)['conversations'][$slot]['review']??null)!=
            ($slot===2 ? ['version'=>str_repeat('0',64)]+$item['review'] : null)) throw new LogicException('personal offer check');
    unset($item);
}
// New commercial hints and personal outcomes are independent opt-ins.
// Neither the projection nor a perspective can transfer scoring inputs or write authority.
(static function() use ($original,$app,$extension,$read,$perspective,$receipt):void {
    $project=static fn()=>Manager3ReadV1::read($app,'test',str_repeat('a',64),null,null,'',ideas:true,salesChecks:true)[0];
    $plan=['reason'=>'match','next_at'=>strtotime('2028-03-01 11:00:00 Europe/Moscow'),'fit'=>'match',
        'commission'=>'1000-2999','chance'=>'10-19'];
    $hold=['until'=>$receipt['deadline']+6*86400,'outcome'=>'waiting']+$receipt;
    $app->page=$original;
    $app->page['conversations'][1]+=['idea_lane'=>'sale','sales_plan'=>$plan+['amount'=>210000,'draft'=>'private'],
        'review'=>$receipt];
    $app->page['conversations'][2]['review']=$hold+['note'=>'private','actor'=>9];
    $extension->page=$app->page+['view_manager_id'=>8];
    $mine=$project()['conversations'];
    $view=Manager3ReadV1::perspective($extension,'test',str_repeat('a',64),8,1,salesChecks:true)['conversations'];
    if (($mine[1]['sales_plan']??null)!=$plan || ($view[1]['sales_plan']??null)!=$plan
        || ($mine[1]['review']??null)!=$receipt || isset($view[1]['review'])
        || ($mine[2]['review']??null)!=$hold || ($view[2]['review']??null)!=(['version'=>str_repeat('0',64)]+$hold))
        throw new LogicException('unsafe plan, result or perspective projection');
    $legacy=$read($app,true)[0]['conversations'];
    if (($legacy[1]['review']??null)!=$receipt) throw new LogicException('ordinary review lost to legacy reader');
    foreach ([$legacy,$read($app,false)[0]['conversations'],$perspective($extension,8)['conversations']] as $rows) {
        if (array_column($rows,'sales_plan') || isset($rows[2]['review'])) throw new LogicException('legacy plan leak');
    }
    foreach (['sale'=>1,'review'=>2] as $feed=>$i) {
        $snapshot=['ideas_total'=>1,'observations'=>[],
            'feeds'=>['selected'=>$feed,'all'=>1,'sale'=>1,'urgent'=>0,'watch'=>0,'review'=>1],
            'conversations'=>[$app->page['conversations'][$i]]]+$original;
        if ($feed==='sale') unset($snapshot['backlog_total']);
        $actual=Manager3ReadV1::project('ideas',$snapshot,'','',feed:$feed)[0]['conversations'][0];
        if ($actual!=$mine[$i]) throw new LogicException('selected feed lost personal result or safe bands');
    }
    foreach ([['until'=>$hold['until']+86400],['until'=>$receipt['deadline']+1],['until'=>0],
        ['outcome'=>'sold'],['outcome'=>null],['outcome'=>['waiting']]] as $bad) {
        $app->page['conversations'][2]['review']=$bad+$hold;
        if (isset($project()['conversations'][2]['review'])) throw new LogicException('invalid personal result accepted');
    }
    $app->page['conversations'][2]['review']=$hold;
    foreach ([['commission'=>12345],['chance'=>'100%'],['reason'=>'private'],['fit'=>'private'],['next_at'=>'tomorrow'],
        ['commission'=>'unknown'],['fit'=>'partial'],['next_at'=>$plan['next_at']+1]] as $bad) {
        $app->page['conversations'][1]['sales_plan']=$bad+$plan;
        if (isset($project()['conversations'][1]['sales_plan'])) throw new LogicException('invalid plan accepted');
    }
    $app->page['conversations'][0]+=['sales_plan'=>$plan,'idea_lane'=>'urgent'];
    $app->page['conversations'][2]['sales_plan']=$plan;
    if (array_column($project()['conversations'],'sales_plan')) throw new LogicException('plan outside sale');
    $app->page['conversations'][0]['idea_lane']='both';
    if (array_column($project()['conversations'],'sales_plan')!=[$plan]) throw new LogicException('missing dual-purpose plan');
})();
$app->page=$original;
$app->page['lane_offsets']=['active'=>40,'urgent'=>20,'service'=>40];
foreach (['sale','urgent','both','service'] as $lane) {
    $app->page['conversations'][0]+=['value_rub'=>90000,'priority_score'=>23];
    $app->page['conversations'][0]['idea_lane']=$lane;
    $extension->page=$app->page+['view_manager_id'=>8];
    $expected=$original;
    $expected['conversations'][0]['idea_lane']=$lane;
    if ($read($app,true)[0]!=$expected || $perspective($extension,8)!=$expected+['view_manager_id'=>8]
        || isset($read($app,false)[0]['conversations'][0]['idea_lane'])) throw new LogicException('unsafe idea lane');
}
foreach ([[0,null],[0,[]],[0,true],[0,'PRIVATE'],[0,''],[2,'sale']] as [$slot,$lane]) {
    $app->page=$original;
    $app->page['conversations'][$slot]['idea_lane']=$lane;
    try { $read($app,true); throw new LogicException('invalid idea lane accepted'); }
    catch (UnexpectedValueException $expected) {}
}
$app->page=$original;
$unanswered=$old+['unanswered'=>true];
foreach ([$old,$unanswered] as $pending) {
    $app->page['conversations'][2]=['id'=>10,'next_action'=>'review','idea'=>$pending,'delivery_check'=>true,
        'fresh_question'=>true,'failure_detail'=>'PRIVATE']+$held;
    $entry=$read($app,true)[0]['conversations'][2];
    if ($entry['idea']!==$pending || ($entry['delivery_check']??null)!==true ||
        array_intersect(['latest_message_id','fresh_question','defer_version','defer_until','failure_detail'],array_keys($entry))) {
        throw new LogicException('unsafe delivery review projection');
    }
    if (isset($read($app,false)[0]['conversations'][2]['delivery_check'])) throw new LogicException('delivery escaped Ideas');
}
foreach ([[0,true],[1,true],[2,false],[2,1],[2,null],[2,'PRIVATE']] as [$index,$flag]) {
    $app->page=$original;
    $app->page['conversations'][$index]['delivery_check']=$flag;
    try { $read($app,true); throw new LogicException('invalid delivery review accepted'); }
    catch (UnexpectedValueException $expected) {}
}
$app->page=$original;
$departure=['action'=>'prepare_selection','reason'=>'urgent','ghost'=>false,'departure_soon'=>true];
foreach (['reply','assign'] as $next) {
    $item=$next==='assign'?['action'=>'assign']+$departure:$departure;
    $app->page['conversations'][0]=['next_action'=>$next,'idea'=>$item,'fresh_question'=>true]+$held;
    $app->page['conversations'][2]['idea']=$unanswered;
    $entries=$read($app,true)[0]['conversations'];
    if ($entries[2]['idea']!==$unanswered || $entries[0]['idea']!==$item ||
        array_intersect(['latest_message_id','fresh_question','defer_version','defer_until'],array_keys($entries[0]))) {
        throw new LogicException('unsafe departure or unanswered projection');
    }
}
$app->page=$original;
foreach ([[0,['action'=>'assign']+$departure],[0,['ghost'=>true]+$departure],[0,['departure_soon'=>1]+$departure],
    [0,['reason'=>'booking']+$departure],[0,['unanswered'=>true]+$live],
    [2,['unanswered'=>false]+$old],[2,['unanswered'=>null]+$old],[2,['since'=>$idea['since']]+$unanswered],
    [2,['departure_soon'=>true]+$old]] as [$index,$bad]) {
    $app->page['conversations'][$index]['idea']=$bad;
    try { $read($app,true); throw new LogicException('invalid pending marker accepted'); }
    catch (UnexpectedValueException $expected) {}
    $app->page=$original;
}
$newChecks=['decision','changes','opportunity','first_check','terms'];
foreach (['origin','party','checkout','date',...$newChecks] as $check) {
    $item=['action'=>in_array($check,['checkout','decision'],true)?'check_booking':'check_offer',
        'reason'=>'review','ghost'=>false,'sales_check'=>$check];
    $app->page['conversations'][1]['idea']=$item;
    $wire=$item;
    if ($check==='date') {
        unset($wire['sales_check']);
        $wire['date_conflict']=true;
    }
    if (in_array($check,$newChecks,true)) {
        $extension->page=$app->page+['view_manager_id'=>8];
        $new=Manager3ReadV1::read($app,'test',str_repeat('a',64),null,null,'',ideas:true,salesChecks:true)[0];
        $view=Manager3ReadV1::perspective($extension,'test',str_repeat('a',64),8,1,salesChecks:true);
        if ($new['conversations'][1]['idea']!==$item || $view['conversations'][1]['idea']!==$item)
            throw new LogicException('opted-in check lost');
        unset($wire['sales_check']);
        if ($perspective($extension,8)['conversations'][1]['idea']!==$wire)
            throw new LogicException('old perspective cannot read new check');
    }
    if ($read($app,true)[0]['conversations'][1]['idea']!==$wire) throw new LogicException('sales check lost');
    foreach ([['sales_check'=>'other'],['sales_check'=>null],['action'=>'reply'],['reason'=>'urgent'],['ghost'=>true],
        ['backlog'=>true],['offer_at'=>$offer['offer_at']],['profit'=>true],['long_wait'=>true]] as $bad) {
        $app->page['conversations'][1]['idea']=$bad+$item;
        try { $read($app,true); throw new LogicException('invalid sales check accepted'); }
        catch (UnexpectedValueException $expected) {}
    }
    $app->page['conversations'][1]=['next_action'=>'reply','idea'=>$item]+$review;
    try { $read($app,true); throw new LogicException('sales review granted a reply'); }
    catch (UnexpectedValueException $expected) {}
    $app->page=$original;
}
foreach ([['backlog_total'=>2],['backlog_total'=>'1'],['conversations'=>array_reverse($app->page['conversations'])]] as $bad) {
    $original=$app->page;
    $app->page=$bad+$original;
    try { $read($app,true); throw new LogicException('accepted invalid review boundary'); }
    catch (UnexpectedValueException $expected) {}
    $app->page=$original;
}
echo "PASS Manager3 ideas optional port, projection, denial, trip dates, flags, pagination and undo limits\n";
