<?php
declare(strict_types=1);

require __DIR__ . '/telegram-native-nine-observation.php';

function expectNine(bool $condition, string $failure): void
{
    if (!$condition) throw new RuntimeException($failure);
}

$request = json_decode(file_get_contents(__DIR__ . '/telegram-native-nine-request.json'), true, 8, JSON_THROW_ON_ERROR);
$token = 'https://t.me/anyru_bot?start=p_' . str_repeat('a', 24);
$sha = hash('sha256', 'observed-photo-or-content');
$native = ['publication_id' => '101', 'version_id' => 104, 'state' => 'sent', 'hotel_id' => null,
    'button_url' => $token, 'one_expected_button' => true, 'current_token_resolves' => true,
    'native_claim_held_or_unknown' => false, 'content_edit_journal' => ['state' => 'absent'],
    'content_hash' => $sha, 'caption_sha256' => $sha,
    'attachments' => [['type' => 'image', 'provider' => 'telegram', 'reusable_telegram_photo' => true,
        'file_unique_id_sha256' => $sha, 'file_unique_id' => 'private-photo-identifier']]];
$media = ['directory_exists' => false, 'journal' => ['state' => 'absent']];
$read = static function (string $mid) use ($native): ?array {
    $row = $native + ['post_url' => 'https://t.me/anytour/'.$mid, 'raw_secret' => 'internal-marker'];
    return match ($mid) {
        '1751' => null,
        '1752' => ['publication_id' => 102, 'state' => 'unaccepted_reserved_identity'],
        '1755' => $row,
        '1756' => array_replace($row, ['current_token_resolves' => false]),
        '1757' => array_replace($row, ['native_claim_held_or_unknown' => true, 'state' => 'unknown']),
        '1764' => array_replace($row, ['hotel_id' => 'bad']),
        '1779' => array_replace($row, ['hotel_id' => '76213']),
        '1783' => throw new RuntimeException('forbidden-to-leak'),
        '1789' => array_replace($row, ['hotel_id' => 41]),
    };
};
$rows = nineBindingReadRows($request['mids'], $request['historical_hotel_hints'], $read, static fn() => $media);
expectNine(array_column($rows, 'mid') === $request['mids'], 'request order changed');
expectNine(array_column($rows, 'status') === ['no_native_publication', 'reserved_without_current_version',
    'native_structure_matches_missing_hotel_id', 'missing_hotel_id_held', 'missing_hotel_id_held', 'recorded_hotel_value_invalid',
    'hotel_already_recorded', 'native_observation_unavailable', 'recorded_hotel_differs_from_historical_hint'], 'state taxonomy changed');
expectNine($rows[2]['hotel_id'] === null && $rows[2]['hotel_id_state'] === 'missing'
    && $rows[2]['button_sha256'] === hash('sha256', $token), 'missing ID or hashing lost');
expectNine(in_array('native_button_or_self_token_unconfirmed', $rows[3]['reasons'], true), 'wrong token was not held');
expectNine(in_array('claimed_or_unknown_history', $rows[4]['reasons'], true), 'UNKNOWN was not held');
expectNine($rows[5]['hotel_id_state'] === 'invalid' && $rows[6]['hotel_id'] === 76213, 'typed hotel ID projection changed');
$encoded = json_encode($rows, JSON_THROW_ON_ERROR);
foreach ([$token, 'internal-marker', 'forbidden-to-leak', 'private-photo-identifier'] as $secret) {
    expectNine(!str_contains($encoded, $secret), 'raw input leaked');
}
expectNine(array_unique(array_column($rows, 'write_admission')) === [false]
    && array_unique(array_column($rows, 'route_verified')) === [false], 'read held implicit admission');

$reused = nineBindingReadRows(['9999'], [], static fn(string $mid) => $native + ['post_url' => 'https://t.me/anytour/'.$mid],
    static fn() => ['directory_exists' => true, 'journal' => ['state' => 'present_do_not_replay']]);
expectNine($reused[0]['status'] === 'missing_hotel_id_held' && $reused[0]['historical_hotel_hint'] === null,
    'generic follow-up could not preserve a journal hold without known TVID');
try {
    nineBindingReadRows(['9999', '9999'], [], $read, static fn() => $media);
    throw new RuntimeException('repeated MID passed');
} catch (InvalidArgumentException $expected) {
    expectNine($expected->getMessage() === 'native_binding_mids_invalid', 'wrong duplicate guard');
}
echo "Nine exact native observations passed offline\n";
