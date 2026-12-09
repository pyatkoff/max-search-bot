<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/AnyTourMaxParityPublication.php';

function checkParity(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

function expectParityHold(callable $operation, string $reason): void
{
    try {
        $operation();
    } catch (InvalidArgumentException $error) {
        checkParity($error->getMessage() === $reason, 'unexpected failure: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('expected rejection: ' . $reason);
}

if (count($argv) !== 3) throw new RuntimeException('expected two pinned input paths');
$step3 = file_get_contents($argv[1]);
$wave2 = file_get_contents($argv[2]);
$hotels = [];
for ($batch = 1; $batch <= 24; $batch++) {
    $source = $batch <= 23 ? $step3 : $wave2;
    $scope = AnyTourMaxParityPublication::fromManifest($source, $batch);
    $rows = $scope->rows();
    checkParity(count($rows) === ($batch >= 23 ? 7 : 10), 'wrong batch size');
    foreach ($rows as $row) {
        $tvid = $row['hotel_id'];
        checkParity(!isset($hotels[$tvid]) && $row['offer_id'] === 'max_' . $tvid, 'duplicate or mismatched offer ID');
        $hotels[$tvid] = true;
    }
}
checkParity(count($hotels) === 234, 'wrong approved scope');
checkParity(array_column($scope->withCaptions(''), 'hotel_id') === [56002, 55750, 319, 152750, 76638, 77792, 2631],
    'Wave 2 source IDs changed');
checkParity($scope->admitsHotel(2631) && !$scope->admitsHotel(42), 'an unrelated TVID was admitted');
expectParityHold(fn() => AnyTourMaxParityPublication::fromManifest($wave2, 1), 'max_parity_manifest_sha_changed');
expectParityHold(fn() => AnyTourMaxParityPublication::fromManifest($step3 . "\n", 1), 'max_parity_manifest_sha_changed');
expectParityHold(fn() => AnyTourMaxParityPublication::fromManifest($step3, 0), 'max_parity_input_outside_scope');
expectParityHold(fn() => AnyTourMaxParityPublication::fromManifest($wave2, 25), 'max_parity_input_outside_scope');
expectParityHold(fn() => AnyTourMaxParityPublication::fromManifest($step3, 1)->withCaptions('{}'),
    'max_parity_caption_receipt_changed');

$app = str_repeat('a', 40);
$prepare = str_repeat('b', 64);
$run = '12345';
$now = 20000;
$permit = [
    'manifest_sha256'=>$scope->sourceSha, 'batch'=>24, 'channel_id'=>'-72182945320979',
    'bitrix_source_id'=>1538, 'regions'=>[1, 213], 'bot_url'=>'https://max.ru/id9704048781_1_bot',
    'button_text'=>'Рассчитать на мои даты', 'hotel_ids'=>array_column($scope->rows(), 'hotel_id'),
    'release_slot_comment_id'=>100100100, 'application_sha'=>$app, 'run_id'=>$run, 'preparation_sha256'=>$prepare,
    'issued_at'=>$now-10, 'expires_at'=>$now+10,
];
$scope->verifyPermit($permit, $app, $run, $prepare, $now);
foreach (['channel_id'=>'-68765999669267', 'regions'=>[1], 'bitrix_source_id'=>1521, 'batch'=>23,
    'bot_url'=>'https://t.me/anyru_bot', 'hotel_ids'=>array_reverse($permit['hotel_ids'])] as $field=>$invalid) {
    expectParityHold(fn() => $scope->verifyPermit(array_replace($permit, [$field=>$invalid]), $app, $run, $prepare, $now),
        'max_parity_permit_scope_changed');
}
expectParityHold(fn() => $scope->verifyPermit($permit, $app, '12346', $prepare, $now), 'max_parity_permit_scope_changed');
expectParityHold(fn() => $scope->verifyPermit($permit, $app, $run, $prepare, $now+10), 'max_parity_permit_invalid_or_expired');
echo "Exact parity scope: 23 batches / 227 Step 3 hotels and a separate 7 Wave 2 hotels\n";
