<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../../tools/ghost_lab/TripHints.php';

function checkTrip(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
}

function turn(int $id, string $text, string $sender = 'customer'): array
{
    return ['id'=>$id, 'sender_type'=>$sender, 'text'=>$text, 'event_type'=>'message'];
}

$ctx = [
    'conversation_id'=>9, 'as_of_message_id'=>20, 'history_incomplete'=>false,
    'request_profile'=>[
        'trip_id'=>str_repeat('a',32), 'version'=>2, 'profile_sha256'=>str_repeat('f',64),
        'boundary_message_id'=>10, 'status'=>'needs_review', 'changed_sources'=>[], 'fields'=>[],
    ],
    'messages'=>[turn(5, 'Бюджет 500 тыс'), turn(10, 'Другая поездка'), turn(15, 'Бюджет?', 'manager'),
        turn(20, 'Бюджет до 250 тыс')],
];
$first = GhostLabTripHints::inspect($ctx);
$cursor = $first['cursor'];
checkTrip(array_column($first['window'], 'id') === [10,15,20], 'old trip in context');
checkTrip($first['proposals']['budget']['source_message_id'] === 20, 'no customer citation');
checkTrip($first['proposals']['budget']['quote'] === 'Бюджет до 250 тыс', 'lost budget qualifier');
checkTrip(GhostLabTripHints::inspect($ctx, $cursor)['status'] === 'unchanged', 'duplicate event');

$next = $ctx;
$next['messages'][] = turn(24, 'Можно до 300 тысяч, но только если на 10 ночей');
$next['as_of_message_id'] = 24;
$r = GhostLabTripHints::inspect($next, $cursor);
checkTrip($r['proposals']['budget']['status'] === 'conditional'
    && $r['proposals']['budget']['quote'] === $next['messages'][4]['text']
    && !isset($r['proposals']['nights']), 'conditional ceiling or duration treated as unconditional');

foreach (['trip_id'=>str_repeat('b',32), 'version'=>3, 'status'=>'source_changed',
          'boundary_message_id'=>20, 'profile_sha256'=>str_repeat('d',64)] as $key=>$value) {
    $changed = $next;
    $changed['request_profile'][$key] = $value;
    checkTrip(GhostLabTripHints::inspect($changed, $cursor)['cursor'] === null, 'scope drift '.$key);
}
$edited = $next;
$edited['messages'][3]['text'] = 'Бюджет 900 тыс';
checkTrip(GhostLabTripHints::inspect($edited, $cursor)['cursor'] === null, 'edited source');
$edited = $next;
$edited['conversation_id']++;
checkTrip(GhostLabTripHints::inspect($edited, $cursor)['cursor'] === null, 'foreign context');
$edited = $ctx;
$edited['request_profile']['fields']['budget'] = ['value'=>'220 тысяч'];
$check = GhostLabTripHints::inspect($edited);
checkTrip(!$check['proposals'] && $check['review']['budget']['previous'] === '220 тысяч', 'protected field');

foreach (['Да', 'Ок', 'В прошлом году бюджет был 350 тыс', '10 ночей или 5?',
          'Только если на 10 ночей', '250', 'Бюджет до 500 тыс?'] as $text) {
    $ambiguous = $next;
    $ambiguous['messages'][4]['text'] = $text;
    $check = GhostLabTripHints::inspect($ambiguous, $cursor);
    checkTrip(!$check['proposals'] && $check['status'] === 'review', 'ambiguous text');
}
$many = $ctx;
foreach (range(21,27) as $id) $many['messages'][] = turn($id, 'Уточняю', 'manager');
$many['messages'][] = turn(28, 'На 7 ночей');
$many['as_of_message_id'] = 28;
$pass = GhostLabTripHints::inspect($many, $cursor);
checkTrip(count($pass['window']) === 11 && $pass['proposals']['nights']['source_message_id'] === 28, 'lost new turns');
$many['messages'][] = turn(30, 'На 8 ночей');
$many['as_of_message_id'] = 30;
$pass2 = GhostLabTripHints::inspect($many, $pass['cursor']);
checkTrip(array_column($pass2['window'], 'id') === [24,25,26,27,28,30], 'five prior turns');
checkTrip(!GhostLabTripHints::inspect($many, $cursor)['proposals'], 'two competing deltas');
// Splitting the replay across turns must not turn a conflict into an unconditional new fact.
$stream = new GhostLabTripHints();
$stream->advance($ctx);
$combined = $stream->advance($next);
$revisions = $combined['review']['budget']['candidates'] ?? [];
checkTrip($combined['status'] === 'review' && !$combined['proposals']
    && array_column($revisions, 'source_message_id') === [20,24]
    && array_column($revisions, 'status') === ['tentative','conditional']
    && array_column($revisions,'quote') === [$ctx['messages'][3]['text'],$next['messages'][4]['text']], 'cross-turn correction');
checkTrip($stream->advance($next)['status'] === 'unchanged', 'duplicate inserted during review');
$long = $next;
foreach (range(25,30) as $id) $long['messages'][] = turn($id, 'Уточняю', 'manager');
$long['messages'][] = turn(31, 'На 7 ночей');
$long['as_of_message_id'] = 31;
$pending = $stream->advance($long);
checkTrip($pending['status'] === 'review' && $pending['review']['budget']['candidates'] === $revisions
    && $pending['review']['pending']['nights']['source_message_id'] === 31 && !$pending['proposals'], 'lost review');
$long['messages'][] = turn(32, 'Нет, бюджет прежний');
$long['as_of_message_id'] = 32;
$more = $stream->advance($long);
checkTrip(!in_array(20,array_column($more['window'],'id'),true) && $more['review']['unresolved'] === [32]
    && $more['review']['budget']['candidates'] === $revisions, 'older source fell out of state');
$long['messages'][3]['text'] = 'Бюджет до 500 тыс';
checkTrip($stream->advance($long)['status'] === 'rebase' && $stream->advance($next)['cursor'] === null, 'stale reuse');
$stream = new GhostLabTripHints();
$stream->advance($ctx);
$condition = $next;
$condition['messages'][4]['text'] = 'Только если на 10 ночей';
$held = $stream->advance($condition);
checkTrip($held['status'] === 'review' && !$held['proposals'] && $held['review']['unresolved'] === [24]
    && $held['review']['pending']['budget']['source_message_id'] === 20, 'split condition lost');
$stream = new GhostLabTripHints();
$stream->advance($ctx);
$stream->advance(array_replace($many,['messages'=>array_slice($many['messages'],0,-1),'as_of_message_id'=>28]));
$split = $stream->advance($many);
checkTrip(array_column($split['review']['nights']['candidates'],'source_message_id') === [28,30]
    && $split['review']['pending']['budget']['source_message_id'] === 20, 'incremental conflict');
$profile = $ctx;
$profile['request_profile']['fields']['budget'] = ['value'=>'220 тысяч','citation'=>['message_id'=>10]];
$stream = new GhostLabTripHints();
$protected = $stream->advance($profile);
checkTrip($protected['review']['budget']['previous'] === '220 тысяч'
    && $protected['review']['budget']['previous_source_message_id'] === 10, 'saved source missing');
$profile['request_profile']['fields']['budget']['value'] = '900 тысяч';
checkTrip($stream->advance($profile)['status'] === 'rebase', 'profile changed without version');
$budget = 'Бюджет до 300 тысяч, но только если на 10 ночей';
foreach ([[$budget,'На 7 ночей'],['На 7 ночей',$budget],[$budget,'На 10 ночей']] as [$a,$b]) {
    $stream = new GhostLabTripHints();
    $pair = $ctx;
    $pair['messages'][3]['text'] = $a;
    $stream->advance($pair);
    $pair['messages'][] = turn(24,$b);
    $pair['as_of_message_id'] = 24;
    $result = $stream->advance($pair);
    if ($b === 'На 10 ночей') {
        checkTrip($result['status'] === 'proposed' && $result['proposals']['budget']['status'] === 'conditional',
            'matching nights did not retain the budget condition');
    } else {
        checkTrip(!$result['proposals'] && isset($result['review']['duration_condition'])
            && count($result['review']['pending']) === 2, 'incompatible nights offered with conditional budget');
    }
}
foreach (['7 ночей','7–10 ночей','10 дней','10 ночей'] as $duration) {
    $profile = $ctx;
    $profile['messages'][3]['text'] = $budget;
    $profile['request_profile']['fields']['nights'] = ['value'=>$duration,'citation'=>['message_id'=>10]];
    $result = GhostLabTripHints::inspect($profile);
    checkTrip($result['status'] === ($duration === '10 ночей' ? 'proposed' : 'review'), 'saved duration '.$duration);
}
$profile = $ctx;
$profile['messages'][3]['text'] = 'На 7 ночей';
$profile['request_profile']['fields']['budget'] = ['value'=>'300 тысяч','citation'=>['message_id'=>10,'quote'=>$budget]];
checkTrip(GhostLabTripHints::inspect($profile)['status'] === 'review', 'condition only in saved citation');
foreach ([4,6,8] as $turns) {
    $stream = new GhostLabTripHints();
    $batch = new GhostLabTripHints();
    $stream->advance($ctx);
    $batch->advance($ctx);
    $seq = $ctx;
    for ($i=1; $i<$turns; ++$i) {
        $seq['messages'][] = turn(20+2*$i-1, 'Уточните условие', 'manager');
        $seq['messages'][] = turn(20+2*$i, ['10 ночей','Бюджет до 300 тысяч','Только если на 10 ночей'][$i%3]);
        $seq['as_of_message_id'] = 20+2*$i;
        $step = $stream->advance($seq);
        checkTrip($stream->advance($seq)['status'] === 'unchanged', 'duplicate step '.$i);
    }
    $all = $batch->advance($seq);
    checkTrip($step['review'] === $all['review'] && $step['cursor'] === $all['cursor']
        && !$step['proposals'] && $step['status'] === 'review', 'different state at '.$turns.' turns');
}
foreach (['text_truncated'=>true, 'media_unread'=>true, 'sender_type'=>'manager', 'id'=>20, 'text'=>'/start'] as $key=>$value) {
    $bad = $next;
    $bad['messages'][4][$key] = $value;
    checkTrip(GhostLabTripHints::inspect($bad, $cursor)['cursor'] === null, 'unsafe row '.$key);
}
echo "trip hints OK\n";
