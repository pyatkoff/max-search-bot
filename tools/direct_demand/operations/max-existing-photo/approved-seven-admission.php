<?php
declare(strict_types=1);

// The ZIP and its input.json are different, independently pinned byte streams.
const APPROVED_MAX_SEVEN_ARTIFACT = 16219794842;
const APPROVED_MAX_SEVEN_ARCHIVE_SHA = '108b04b0bf1e9913f28a4804d0ae3409f04c4a409086f79593049d9979730884';
const APPROVED_MAX_SEVEN_INPUT_SHA = '267cf2889e76fc06cb1f04e85008dafd5bac8a18c4478c7d81c4e9516dcdabc9';
const APPROVED_MAX_SEVEN_DESTINATION = 'https://max.ru/anytour';
const APPROVED_MAX_SEVEN_CHANNEL = '-68765999669267';
const APPROVED_MAX_SEVEN_HOTELS = [15917, 1493, 37168, 37364, 970, 75040, 17669];
const APPROVED_MAX_SEVEN_SLOT = 6930365076;

function approvedMaxSevenScope(string $destination, string $inputSha, array $hotelIds): bool
{
    return $destination === APPROVED_MAX_SEVEN_DESTINATION
        && hash_equals(APPROVED_MAX_SEVEN_INPUT_SHA, $inputSha)
        && $hotelIds === APPROVED_MAX_SEVEN_HOTELS;
}

function verifyApprovedMaxSevenPermit(
    array $permit,
    string $application,
    string $run,
    string $preparationSha,
    int $now
): void {
    $expected = [
        'artifact_id' => APPROVED_MAX_SEVEN_ARTIFACT,
        'artifact_sha256' => APPROVED_MAX_SEVEN_ARCHIVE_SHA,
        'input_sha256' => APPROVED_MAX_SEVEN_INPUT_SHA,
        'destination' => APPROVED_MAX_SEVEN_DESTINATION,
        'channel_id' => APPROVED_MAX_SEVEN_CHANNEL,
        'hotel_ids' => APPROVED_MAX_SEVEN_HOTELS,
        'application_sha' => $application,
        'run_id' => $run,
        'preparation_sha256' => $preparationSha,
        'release_slot_comment_id' => APPROVED_MAX_SEVEN_SLOT,
        'active_ad_conflicts' => 0,
        'route_conflicts' => 0,
    ];
    requireProof(
        preg_match('/\A[a-f0-9]{40}\z/D', $application) === 1
        && preg_match('/\A[1-9][0-9]{0,19}\z/D', $run) === 1
        && preg_match('/\A[a-f0-9]{64}\z/D', $preparationSha) === 1,
        'single_use_permit_invalid'
    );
    foreach ($expected as $key => $value) {
        requireProof(($permit[$key] ?? null) === $value, 'single_use_permit_binding_changed');
    }
    foreach (['route_sha256', 'active_ads_sha256'] as $key) {
        requireProof(is_string($permit[$key] ?? null)
            && preg_match('/\A[a-f0-9]{64}\z/D', $permit[$key]) === 1, 'single_use_permit_evidence_missing');
    }
    $issued = $permit['issued_at_unix'] ?? null;
    $expires = $permit['expires_at_unix'] ?? null;
    requireProof(is_int($issued) && is_int($expires) && $issued <= $now && $now < $expires
        && $expires - $issued <= 900, 'single_use_permit_expired');
}

/** A claimed operation survives all errors and never becomes runnable a second time. */
function claimApprovedMaxSeven(string $path): void
{
    requireProof(!is_link($path) && @mkdir($path, 0700), 'single_use_permit_already_claimed');
}
