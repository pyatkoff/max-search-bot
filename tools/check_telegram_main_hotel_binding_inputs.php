<?php
declare(strict_types=1);

namespace AnyTour\ExistingPostBatch;

/** Parse only the existing CHECK command. The catalogue artifact still travels on fd 3. */
function telegramMainBindingCheckArguments(array $args): array
{
    $reason = 'hotel_source_binding_check_arguments_invalid';
    requirePost(array_is_list($args) && in_array(count($args), [2,3,5,6], true)
        && is_string($args[0]) && preg_match('/\A[a-f0-9]{40}\z/D', $args[0]) === 1
        && telegramMainBindingSha256($args[1]), $reason);
    $catalogue = in_array(count($args), [3,6], true) ? $args[2] : null;
    requirePost($catalogue === null || telegramMainBindingSha256($catalogue), $reason);
    $directory = $digest = null;
    if (count($args) >= 5) {
        [$flag, $directory, $digest] = array_slice($args, -3);
        requirePost($flag === '--revision-evidence' && is_string($directory) && $directory !== ''
            && telegramMainBindingSha256($digest), $reason);
    }
    return [$args[0], $args[1], $catalogue, $directory, $digest];
}

/** Only fixed files under the chosen evidence directory are readable; never follow symlinks. */
function telegramMainRevisionCheckPath(string $path, bool $directory = false): string
{
    $reason = 'hotel_source_binding_check_path_invalid';
    requirePost($path !== '' && !str_contains($path, "\0") && !str_contains($path, '://'), $reason);
    $full = str_starts_with($path, '/') ? $path : getcwd().'/'.$path;
    $resolved = '';
    foreach (explode('/', $full) as $part) {
        if ($part === '' || $part === '.') continue;
        requirePost($part !== '..', $reason);
        $resolved .= '/'.$part;
        clearstatcache(true, $resolved);
        requirePost(!is_link($resolved), $reason);
    }
    requirePost($resolved !== '' && ($directory ? is_dir($resolved) : (!file_exists($resolved) || is_file($resolved))), $reason);
    return $resolved;
}

function telegramMainRevisionCheckBytes(string $path, int $limit): string
{
    $file = telegramMainRevisionCheckPath($path);
    requirePost(is_file($file) && filesize($file) <= $limit, 'hotel_source_binding_check_input_unavailable');
    $bytes = file_get_contents($file, false, null, 0, $limit + 1);
    requirePost(is_string($bytes) && strlen($bytes) <= $limit, 'hotel_source_binding_check_input_unavailable');
    return $bytes;
}

/** github.json is the collector's read-only projection. This capability can never write. */
function telegramMainRevisionLocalCheck(string $root, array $packet, string $directory, string $digest,
    ?int $now = null): TelegramMainHotelRevisionEvidence
{
    $reason = 'hotel_source_binding_check_input_invalid';
    $directory = telegramMainRevisionCheckPath($directory, true);
    $bytes = telegramMainRevisionCheckBytes($directory.'/revision.json', TELEGRAM_MAIN_BINDING_BYTES);
    $doc = decodeTelegramMainHotelBindingEvidence($bytes, $digest);
    requirePost(($packet['revision_evidence_sha256'] ?? null) === $digest
        && is_array($doc['rows'] ?? null) && array_is_list($doc['rows']) && count($doc['rows']) >= 1
        && count($doc['rows']) <= TELEGRAM_MAIN_BINDING_ROWS && is_array($doc['originals'] ?? null)
        && array_is_list($doc['originals']) && count($doc['originals']) >= 1 && count($doc['originals']) <= count($doc['rows']), $reason);
    $files = ['native'=>telegramMainRevisionCheckPath($directory.'/native.zip'),
        'request'=>telegramMainRevisionCheckPath($directory.'/request.json'), 'originals'=>[], 'public'=>[]];
    foreach ($doc['originals'] as $source) {
        $id = $source['artifact_id'] ?? null;
        requirePost(is_int($id) && $id > 0 && !isset($files['originals'][$id]), $reason);
        $prefix = $directory.'/originals/'.$id.'/';
        $files['originals'][$id] = ['zip'=>telegramMainRevisionCheckPath($prefix.'original.zip'),
            'manifest'=>telegramMainRevisionCheckPath($prefix.'manifest.json')];
    }
    foreach ($doc['rows'] as $row) {
        $mid = $row['source_message_id'] ?? null;
        requirePost(is_string($mid) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) === 1 && !isset($files['public'][$mid]), $reason);
        $prefix = $directory.'/public/'.$mid.'/';
        $files['public'][$mid] = ['archive_html'=>telegramMainRevisionCheckPath($prefix.'archive.html'),
            'embed_html'=>telegramMainRevisionCheckPath($prefix.'embed.html')];
    }
    $metadata = json_decode(telegramMainRevisionCheckBytes($directory.'/github.json', 16_000_000), true, 32, JSON_THROW_ON_ERROR);
    requirePost(is_array($metadata) && count($metadata) === 4 && ($metadata['descriptor_sha256'] ?? null) === $digest
        && ($metadata['write_admission'] ?? null) === false && is_array($metadata['responses'] ?? null)
        && is_array($metadata['unavailable_runs'] ?? null) && array_is_list($metadata['unavailable_runs']), $reason);
    $unavailable = $metadata['unavailable_runs'];
    $expected = [];
    $originalRuns = [];
    foreach ([$doc['native'] ?? null, ...$doc['originals']] as $i => $ref) {
        $id = $ref['run_id'] ?? null;
        requirePost(is_int($id) && $id > 0, $reason);
        if ($i !== 0) $originalRuns[] = $id;
        if ($i !== 0 && in_array($id, $unavailable, true)) continue;
        $prefix = 'actions/runs/'.$id;
        foreach (['', '/attempts/1/jobs?per_page=100', '/artifacts?per_page=100'] as $suffix) {
            $expected[$prefix.$suffix] = true;
        }
    }
    foreach ($unavailable as $id) {
        requirePost(is_int($id) && in_array($id, $originalRuns, true) && $id !== $doc['native']['run_id'], $reason);
    }
    $responses = $metadata['responses'];
    requirePost(count($responses) === count($expected) && array_diff_key($responses, $expected) === [], $reason);
    $read = static function (string $path) use ($responses): array {
        $response = $responses[$path] ?? null;
        requirePost(is_array($response), 'historical_github_read_unavailable');
        return $response;
    };
    return TelegramMainHotelRevisionEvidence::fromLocalCheck($root, $bytes, $digest, $packet, $files, $read, $now);
}
