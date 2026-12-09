<?php
declare(strict_types=1);

require_once __DIR__ . '/approved-seven-admission.php';

function requireProof(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

function expectDenial(callable $attempt, string $reason): void
{
    try {
        $attempt();
    } catch (RuntimeException $error) {
        requireProof($error->getMessage() === $reason, 'unexpected_denial_reason');
        return;
    }
    throw new RuntimeException('unexpected_acceptance');
}

$destination = APPROVED_MAX_SEVEN_DESTINATION;
$input = APPROVED_MAX_SEVEN_INPUT_SHA;
$hotels = APPROVED_MAX_SEVEN_HOTELS;
requireProof(approvedMaxSevenScope($destination, $input, $hotels), 'exact_packet_denied');
requireProof(!approvedMaxSevenScope('https://max.ru/channel_anytoour', $input, $hotels), 'second_channel_admitted');
requireProof(!approvedMaxSevenScope($destination, APPROVED_MAX_SEVEN_ARCHIVE_SHA, $hotels), 'archive_used_as_input');
requireProof(!approvedMaxSevenScope($destination, $input, array_reverse($hotels)), 'changed_rows_admitted');

$app = str_repeat('a', 40);
$run = '271234';
$native = str_repeat('b', 64);
$permit = [
    'artifact_id' => 16219794842,
    'artifact_sha256' => '108b04b0bf1e9913f28a4804d0ae3409f04c4a409086f79593049d9979730884',
    'input_sha256' => $input,
    'destination' => $destination,
    'channel_id' => '-68765999669267',
    'hotel_ids' => $hotels,
    'application_sha' => $app,
    'run_id' => $run,
    'preparation_sha256' => $native,
    'release_slot_comment_id' => 6930365076,
    'active_ad_conflicts' => 0,
    'route_conflicts' => 0,
    'route_sha256' => str_repeat('c', 64),
    'active_ads_sha256' => str_repeat('d', 64),
    'issued_at_unix' => 1000,
    'expires_at_unix' => 1900,
];
verifyApprovedMaxSevenPermit($permit, $app, $run, $native, 1400);
foreach ([
    'artifact_sha256' => str_repeat('0', 64),
    'artifact_id' => 16219794843,
    'channel_id' => '-72182945320979',
    'run_id' => '271235',
    'application_sha' => str_repeat('e', 40),
    'preparation_sha256' => str_repeat('f', 64),
    'active_ad_conflicts' => 1,
    'route_conflicts' => 1,
    'release_slot_comment_id' => 1,
] as $field => $value) {
    $changed = array_replace($permit, [$field => $value]);
    expectDenial(static fn() => verifyApprovedMaxSevenPermit($changed, $app, $run, $native, 1400),
        'single_use_permit_binding_changed');
}
expectDenial(static fn() => verifyApprovedMaxSevenPermit($permit, $app, $run, $native, 1900),
    'single_use_permit_expired');
$withoutRoute = array_diff_key($permit, ['route_sha256' => true]);
expectDenial(static fn() => verifyApprovedMaxSevenPermit($withoutRoute, $app, $run, $native, 1400),
    'single_use_permit_evidence_missing');

$claim = sys_get_temp_dir() . '/approved-max-seven-test-' . bin2hex(random_bytes(12));
claimApprovedMaxSeven($claim);
try {
    expectDenial(static fn() => claimApprovedMaxSeven($claim), 'single_use_permit_already_claimed');
} finally {
    rmdir($claim);
}

echo "APPROVED_MAX_SEVEN_ADMISSION_OK provider_writes=0\n";
