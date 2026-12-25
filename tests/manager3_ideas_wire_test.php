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
    public function ideas(string $csrf, string $binding): array
    {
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
$read = static fn($port, $ideas, $csrf = 'test') =>
    Manager3ReadV1::read($port,$csrf,str_repeat('a',64),null,null,'',ideas:$ideas);

if (Manager3ReadV1::supportsIdeas($legacy) || !Manager3ReadV1::supportsIdeas($app)
    || $read($legacy,false) !== [$page,null] || $read($app,false) !== [$page,null]
    || $read($app,true) !== [$smart,null]) throw new RuntimeException('unexpected ideas projection');
foreach ([[$legacy,'test',400],[$app,'revoked',403]] as [$port,$csrf,$status]) {
    try { $read($port,true,$csrf); throw new LogicException('unexpected access'); }
    catch (Manager3ReadDenied $e) { if ($e->getCode() !== $status) throw $e; }
}
$invalid = [null, [], ['action'=>'reply'], ['action'=>'raw']+$idea, ['reason'=>'hidden']+$idea,
    ['ghost'=>1]+$idea, ['at'=>'2027-02-29T09:00:00Z']+$idea, ['since'=>null]+$idea,
    ['since'=>'2028-02-29 10:00:00']+$idea, ['at'=>'2028-02-29T24:00:00Z']+$idea];
$valid = [['profit'=>true] + $idea];
foreach ([false, null, 0, 1, 'true', [], 78.9] as $profit) $invalid[] = ['profit'=>$profit] + $idea;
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
echo "PASS Manager3 ideas optional port, projection, denial, trip dates, profit flag and undo limits\n";
