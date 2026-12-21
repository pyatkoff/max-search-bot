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
foreach (['text_truncated'=>true, 'media_unread'=>true, 'sender_type'=>'manager', 'id'=>20, 'text'=>'/start'] as $key=>$value) {
    $bad = $next;
    $bad['messages'][4][$key] = $value;
    checkTrip(GhostLabTripHints::inspect($bad, $cursor)['cursor'] === null, 'unsafe row '.$key);
}
echo "trip hints OK\n";
