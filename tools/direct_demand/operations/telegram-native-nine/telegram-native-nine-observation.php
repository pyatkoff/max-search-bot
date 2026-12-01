<?php
declare(strict_types=1);

// Uses the proven #1566 reader definitions before its executable entry point.
// Only the existing release-verified reader may invoke the entry below.

function nineBindingPositiveId(mixed $value): ?int
{
    return (is_int($value) || is_string($value))
        && preg_match('/\A[1-9][0-9]{0,15}\z/D', (string)$value) === 1
        ? (int)$value : null;
}

function nineBindingSafeHash(mixed $value): ?string
{
    return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1 ? $value : null;
}

function nineBindingJournalState(mixed $state): string
{
    return in_array($state, ['absent', 'present_do_not_replay'], true) ? $state : 'unavailable';
}

/** Use only the bounded projection from publicationRead inside the approved exact-MID scope. */
function nineBindingKeyboardDiagnostic(?array $native, ?string $expectedUrlHash, ?string $expectedLabel): array
{
    $result = ['status'=>'unsafe_or_unavailable', 'row_count'=>null, 'button_count'=>null,
        'label_matches'=>null, 'url_matches'=>null, 'type_matches'=>null];
    $rowCount = $native['keyboard_rows_count'] ?? null;
    $buttons = $native['keyboard_observation'] ?? null;
    $rawMatch = $native['one_expected_button'] ?? null;
    if (($native['keyboard_unbounded'] ?? null) !== false || !is_bool($rawMatch)
        || !is_int($rowCount) || $rowCount < 0 || $rowCount > 20
        || !is_array($buttons) || !array_is_list($buttons) || count($buttons) > 20
        || ($rowCount === 0 && $buttons !== [])) {
        return $result;
    }
    $result['row_count'] = $rowCount;
    $result['button_count'] = count($buttons);
    if (!$rawMatch && $buttons === []) {
        $result['status'] = 'no_buttons';
        return $result;
    }
    if ($rowCount !== 1 || count($buttons) !== 1) {
        if (!$rawMatch) $result['status'] = 'extra_rows_or_buttons';
        return $result;
    }

    $button = $buttons[0];
    if (!is_array($button)) return $result;
    $urlHash = nineBindingSafeHash($button['url_sha256'] ?? null);
    if (!is_string($button['text'] ?? null) || !is_string($button['type'] ?? null) || $urlHash === null
        || nineBindingSafeHash($expectedUrlHash) === null || $expectedLabel === null
        || preg_match('/\A.{1,80}\z/usD', $expectedLabel) !== 1) {
        return $result;
    }
    $result['label_matches'] = $button['text'] === $expectedLabel;
    $result['url_matches'] = hash_equals($expectedUrlHash, $urlHash);
    $result['type_matches'] = $button['type'] === 'link';
    $mismatches = array_keys(array_filter([
        'label_mismatch'=>$result['label_matches'], 'url_mismatch'=>$result['url_matches'],
        'type_mismatch'=>$result['type_matches'],
    ], static fn(bool $matches): bool => !$matches));
    if ($rawMatch && $mismatches === []) {
        $result['status'] = 'matches';
    } elseif (!$rawMatch && $mismatches !== []) {
        $result['status'] = count($mismatches) === 1 ? $mismatches[0] : 'multiple_mismatches';
    }
    return $result;
}

/** Convert a native observation to a fixed, redacted record. */
function nineBindingProject(string $mid, ?int $historicalHint, ?array $native, array $media,
    bool $includeKeyboardDiagnostics = false, ?string $expectedButtonLabel = null): array
{
    $publicationId = nineBindingPositiveId($native['publication_id'] ?? null);
    $versionId = nineBindingPositiveId($native['version_id'] ?? null);
    $state = $native['state'] ?? null;
    if (!in_array($state, ['pending', 'claimed', 'write_started', 'sent', 'failed', 'unknown',
        'requires_attention', 'unsupported', 'unaccepted_reserved_identity'], true)) {
        $state = null;
    }
    $rawHotel = $native['hotel_id'] ?? null;
    $hotelId = nineBindingPositiveId($rawHotel);
    $hotelState = $versionId === null ? 'not_observed'
        : ($rawHotel === null ? 'missing' : ($hotelId === null ? 'invalid' : 'recorded'));

    $contentState = nineBindingJournalState($native['content_edit_journal']['state'] ?? null);
    $mediaState = nineBindingJournalState($media['journal']['state'] ?? null);
    $mediaDirectory = is_bool($media['directory_exists'] ?? null) ? $media['directory_exists'] : null;
    $nativeHold = is_bool($native['native_claim_held_or_unknown'] ?? null) ? $native['native_claim_held_or_unknown'] : null;
    $nativeSnapshot = $native['telegram_message'] ?? [];
    $isProtected = ($nativeSnapshot['has_protected_content'] ?? null) === true;
    $inGroup = ($nativeSnapshot['media_group_id_sha256'] ?? null) !== null;
    $attachments = $native['attachments'] ?? [];
    $photo = count($attachments) === 1 ? $attachments[0] : [];
    $photoHash = nineBindingSafeHash($photo['file_unique_id_sha256'] ?? null);
    $isPhoto = $photoHash !== null && ($photo['type'] ?? null) === 'image'
        && ($photo['provider'] ?? null) === 'telegram' && ($photo['reusable_telegram_photo'] ?? null) === true;

    $canonicalUrl = ($native['post_url'] ?? null) === 'https://t.me/anytour/' . $mid;
    $buttonUrl = $native['button_url'] ?? null;
    $buttonHash = is_string($buttonUrl)
        && preg_match('~\Ahttps://t\.me/anyru_bot\?start=p_[A-Za-z0-9_-]{24}\z~D', $buttonUrl) === 1
        ? hash('sha256', $buttonUrl) : null;
    $oneButton = ($native['one_expected_button'] ?? null) === true && $buttonHash !== null;
    $selfToken = ($native['current_token_resolves'] ?? null) === true;
    $contentHash = nineBindingSafeHash($native['content_hash'] ?? null);
    $captionHash = nineBindingSafeHash($native['caption_sha256'] ?? null);

    $reasons = [];
    if ($mediaDirectory !== false || $mediaState !== 'absent') {
        $reasons[] = 'target_media_journal_not_clear';
    }
    if ($native === null) {
        $status = 'no_native_publication';
    } elseif ($publicationId === null) {
        $status = 'native_identity_unavailable';
    } elseif ($state === 'unaccepted_reserved_identity') {
        $status = 'reserved_without_current_version';
    } elseif ($versionId === null || $state === null) {
        $status = 'current_native_version_unavailable';
    } else {
        if ($contentState !== 'absent') $reasons[] = 'content_journal_not_clear';
        if ($state !== 'sent') $reasons[] = 'current_version_not_sent';
        if ($nativeHold !== false) $reasons[] = 'claimed_or_unknown_history';
        if ($isProtected || $inGroup || !$isPhoto) $reasons[] = 'native_format_not_supported';
        if (!$canonicalUrl || $contentHash === null || $captionHash === null) $reasons[] = 'native_content_unconfirmed';
        if (!$oneButton || !$selfToken) $reasons[] = 'native_button_or_self_token_unconfirmed';
        $status = match ($hotelState) {
            'recorded' => $historicalHint !== null && $historicalHint !== $hotelId
                ? 'recorded_hotel_differs_from_historical_hint' : 'hotel_already_recorded',
            'invalid' => 'recorded_hotel_value_invalid',
            'missing' => $reasons === [] ? 'native_structure_matches_missing_hotel_id' : 'missing_hotel_id_held',
            default => 'current_native_version_unavailable',
        };
    }

    $row = ['mid' => $mid, 'publication_id' => $publicationId, 'current_version_id' => $versionId,
        'native_state' => $state, 'hotel_id' => $hotelId, 'hotel_id_state' => $hotelState,
        'historical_hotel_hint' => $historicalHint, 'status' => $status, 'reasons' => $reasons,
        'canonical_url_matches' => $canonicalUrl, 'one_expected_button' => $oneButton,
        'self_token_current' => $selfToken, 'single_native_photo' => $isPhoto,
        'native_claim_held_or_unknown' => $nativeHold, 'content_journal' => $contentState,
        'media_journal' => $mediaState, 'media_operation_directory_observed' => $mediaDirectory,
        'content_sha256' => $contentHash, 'caption_sha256' => $captionHash,
        'native_photo_sha256' => $photoHash, 'button_sha256' => $buttonHash,
        'fresh_public_and_hotel_identity_verified' => false, 'route_verified' => false,
        'write_admission' => false];
    if ($includeKeyboardDiagnostics) {
        $row['keyboard_diagnostic'] = nineBindingKeyboardDiagnostic($native, $buttonHash, $expectedButtonLabel);
    }
    return $row;
}

function nineBindingValidateMids(array $mids, array $hints): void
{
    if (!array_is_list($mids) || $mids === [] || count($mids) > 25) {
        throw new InvalidArgumentException('native_binding_mids_invalid');
    }
    $unique = [];
    foreach ($mids as $mid) {
        if (!is_string($mid) || preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) !== 1 || isset($unique[$mid])) {
            throw new InvalidArgumentException('native_binding_mids_invalid');
        }
        $unique[$mid] = true;
    }
    foreach ($hints as $mid => $hint) {
        if (!isset($unique[$mid]) || !is_int($hint) || nineBindingPositiveId($hint) === null) {
            throw new InvalidArgumentException('native_binding_hint_invalid');
        }
    }
}

function nineBindingValidateDuplicateHotelIds(array $hotelIds): void
{
    if (!array_is_list($hotelIds) || $hotelIds === [] || count($hotelIds) > 25) {
        throw new InvalidArgumentException('native_binding_duplicate_hotel_ids_invalid');
    }
    $seen = [];
    foreach ($hotelIds as $hotelId) {
        if (!is_int($hotelId) || $hotelId < 1 || $hotelId > 9007199254740991 || isset($seen[$hotelId])) {
            throw new InvalidArgumentException('native_binding_duplicate_hotel_ids_invalid');
        }
        $seen[$hotelId] = true;
    }
}

/** Independent occupancy observation of current versions in channel 6. */
function nineBindingHotelDuplicateRead(PDO $pdo, array $hotelIds): array
{
    nineBindingValidateDuplicateHotelIds($hotelIds);
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('native_binding_duplicate_snapshot_required');
    }
    $results = $logicalPatterns = [];
    foreach ($hotelIds as $hotelId) {
        $results[$hotelId] = ['hotel_id' => $hotelId, 'matches' => [], 'match_count' => 0,
            'ambiguous_count' => 0, 'matches_truncated' => false, 'status' => 'clear'];
        $logicalPatterns[] = 'commercial-%-' . $hotelId . '-v%';
    }
    $hotelJson = "JSON_EXTRACT(v.snapshot_json, '$.metadata.hotel_catalog_id')";
    $hotelText = "CASE WHEN JSON_TYPE($hotelJson) = 'NULL' THEN NULL ELSE JSON_UNQUOTE($hotelJson) END";
    $logicalText = "JSON_UNQUOTE(JSON_EXTRACT(v.snapshot_json, '$.metadata.logical_id'))";
    $bind = static fn(int $count): string => implode(',', array_fill(0, $count, '?'));
    // The SQL pattern prefilters rows. The anchored check below decides identity.
    $logicalPredicates = implode(' OR ', array_fill(0, count($logicalPatterns), "CAST(($logicalText) AS BINARY) LIKE ?"));
    $query = $pdo->prepare("SELECT p.id AS publication_id, p.external_message_id AS mid,
        v.id AS version_id, $hotelText AS native_hotel_id, $logicalText AS native_logical_id
        FROM post_publications p JOIN post_versions v ON v.id=p.current_version_id AND v.publication_id=p.id
        WHERE p.post_channel_id=6 AND (CAST(($hotelText) AS BINARY) IN (" . $bind(count($hotelIds)) . ")
            OR $logicalPredicates) ORDER BY p.id");
    if ($query === false || !$query->execute([...array_map('strval', $hotelIds), ...$logicalPatterns])) {
        throw new RuntimeException('native_binding_duplicate_query_unavailable');
    }
    try {
        while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
            $nativeHotel = nineBindingPositiveId($row['native_hotel_id']);
            $logicalId = $row['native_logical_id'];
            $logicalHotel = is_string($logicalId)
                && preg_match('/\Acommercial-[a-z0-9]+(?:-[a-z0-9]+)*-([1-9][0-9]{0,15})-v[1-9][0-9]*\z/D', $logicalId, $match) === 1
                ? (int)$match[1] : null;
            $affected = array_unique(array_filter([$nativeHotel, $logicalHotel]));
            $publicationId = nineBindingPositiveId($row['publication_id']);
            $versionId = nineBindingPositiveId($row['version_id']);
            $mid = (string)$row['mid'];
            $contradicts = ($nativeHotel !== null && $logicalHotel !== null && $nativeHotel !== $logicalHotel)
                || ($row['native_hotel_id'] !== null && $nativeHotel === null);
            foreach ($affected as $hotelId) {
                if (!isset($results[$hotelId])) continue;
                if ($contradicts || $publicationId === null || $versionId === null || preg_match('/\A[1-9][0-9]{0,9}\z/D', $mid) !== 1) {
                    ++$results[$hotelId]['ambiguous_count'];
                    continue;
                }
                ++$results[$hotelId]['match_count'];
                if (count($results[$hotelId]['matches']) < 10) {
                    $results[$hotelId]['matches'][] = ['publication_id' => $publicationId, 'current_version_id' => $versionId, 'mid' => $mid];
                } else {
                    $results[$hotelId]['matches_truncated'] = true;
                }
            }
        }
    } finally {
        $query->closeCursor();
    }
    foreach ($results as &$result) {
        $result['status'] = $result['ambiguous_count'] > 0 ? 'ambiguous' : ($result['match_count'] > 0 ? 'occupied' : 'clear');
    }
    return array_values($results);
}

/** Bounded exact-ID projection, also usable for independently approved follow-up reads. */
function nineBindingReadRows(array $mids, array $hints, callable $readPublication, callable $readMedia,
    bool $includeKeyboardDiagnostics = false, ?string $expectedButtonLabel = null): array
{
    nineBindingValidateMids($mids, $hints);
    $rows = [];
    foreach ($mids as $mid) {
        $hint = $hints[$mid] ?? null;
        try {
            $rows[] = nineBindingProject($mid, $hint, $readPublication($mid), $readMedia($mid),
                $includeKeyboardDiagnostics, $expectedButtonLabel);
        } catch (Throwable $error) {
            $row = nineBindingProject($mid, $hint, null, [], $includeKeyboardDiagnostics, $expectedButtonLabel);
            $row['status'] = 'native_observation_unavailable';
            $row['reasons'] = ['native_projection_unavailable'];
            $rows[] = $row;
        }
    }
    return $rows;
}

/** Inspect approved exact MIDs inside the existing read-only harness. */
function nineBindingObserve(string $requestBytes, string $approvedRequestSha): array
{
    requireRead(nineBindingSafeHash($approvedRequestSha) !== null
        && hash_equals($approvedRequestSha, hash('sha256', $requestBytes)), 'nine_binding_request_changed');
    $request = json_decode($requestBytes, true, 16, JSON_THROW_ON_ERROR);
    $channelScope = ['registry_id' => 6, 'chat_id' => '-1001845835645', 'source_key' => 'tg_anytour_msk',
        'bot_key' => 'anyru_bot', 'handle' => 'anytour'];
    $excluded = ['1763', '1784', '1787', '1788', '1790'];
    $schema = $request['schema'] ?? null;
    $mids = $request['mids'] ?? null;
    $hints = $request['historical_hotel_hints'] ?? null;
    $includeKeyboardDiagnostics = array_key_exists('include_keyboard_diagnostics', $request);
    requireRead(!$includeKeyboardDiagnostics || ($schema === 2 && $request['include_keyboard_diagnostics'] === true),
        'nine_binding_scope_changed');
    $duplicateHotelIds = null;
    if (array_key_exists('duplicate_hotel_ids', $request)) {
        requireRead($schema === 2 && is_array($request['duplicate_hotel_ids']), 'nine_binding_scope_changed');
        $duplicateHotelIds = $request['duplicate_hotel_ids'];
        nineBindingValidateDuplicateHotelIds($duplicateHotelIds);
    }
    requireRead(in_array($schema, [1, 2], true) && ($request['issue'] ?? null) === 1566
        && ($request['operation'] ?? null) === 'telegram_main_hotel_missing_tvid_observation_v1'
        && ($request['channel'] ?? null) === $channelScope && is_array($mids) && is_array($hints)
        && ($request['excluded_pr1790_mids'] ?? null) === $excluded
        && array_intersect($mids, $excluded) === [],
        'nine_binding_scope_changed');
    nineBindingValidateMids($mids, $hints);
    if ($schema === 1) {
        requireRead($mids === ['1751', '1752', '1755', '1756', '1757', '1764', '1779', '1783', '1789']
            && $hints === [1779 => 76213, 1789 => 73347], 'nine_binding_scope_changed');
    }

    $out = ['operation' => $request['operation'], 'schema' => 1, 'issue' => 1566, 'read_only' => true,
        'ok' => false, 'request_sha256' => $approvedRequestSha, 'application_sha' => APPLICATION_SHA,
        'observed_main_sha' => REPOSITORY_SHA, 'native_run_id' => NATIVE_RUN_ID, 'native_run_attempt' => 1,
        'channel' => $channelScope, 'excluded_pr1790_mids' => $excluded, 'rows' => [],
        'production_writes' => 0, 'provider_writes' => 0, 'provider_requests' => 0, 'bot_starts' => 0,
        'write_admission' => false, 'route_status' => 'not_checked'];
    if ($duplicateHotelIds !== null) {
        $out['hotel_duplicate_observations'] = [];
    }
    $pdo = null;
    try {
        runtimeRead();
        requireRead(realpath(OPERATIONS) === OPERATIONS, 'operations_root_changed');
        $out['resource_budget'] = serverReadBudgetRead(resourcesRead());
        requireRead($out['resource_budget']['allowed'], 'server_resource_hold');
        ob_start();
        try {
            require APP . '/config.php';
            require_once APP . '/services/ProjectConfig.php';
            require_once APP . '/services/ChannelPostRegistryService.php';
            require_once APP . '/services/ChannelPostButtonTransport.php';
        } finally {
            ob_end_clean();
        }
        requireRead(ProjectConfig::projectId() === 'anytour', 'project_changed');
        $pdo = ConversationDb::connection();
        requireRead($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' && !$pdo->inTransaction(), 'nine_binding_mysql_required');
        $server = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        requireRead(is_string($server) && $server !== '', 'nine_binding_sql_limit_unknown');
        $limit = stripos($server, 'mariadb') !== false ? 'SET SESSION max_statement_time=0.6' : 'SET SESSION MAX_EXECUTION_TIME=600';
        requireRead($pdo->exec($limit) !== false && $pdo->exec('SET SESSION TRANSACTION READ ONLY') !== false
            && $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') !== false && $pdo->beginTransaction(),
            'nine_binding_snapshot_unavailable');
        $registry = new ChannelPostRegistryService($pdo);
        $channel = $registry->channel('anytour', 'telegram', $channelScope['bot_key'], $channelScope['chat_id']);
        requireRead((int)($channel['id'] ?? 0) === $channelScope['registry_id']
            && ($channel['source_key'] ?? null) === $channelScope['source_key'], 'channel_identity_changed');
        $out['channel']['config_version'] = nineBindingPositiveId($channel['config_version'] ?? null);
        requireRead($out['channel']['config_version'] !== null, 'channel_config_unknown');

        $expectedButtonLabel = $channel['button_text'] ?? null;
        $out['rows'] = nineBindingReadRows($mids, $hints,
            static fn(string $mid): ?array => publicationRead($pdo, $registry, $channelScope['registry_id'], $mid),
            'telegramMediaOperationRead', $includeKeyboardDiagnostics,
            is_string($expectedButtonLabel) ? $expectedButtonLabel : null);
        if ($duplicateHotelIds !== null) {
            $out['hotel_duplicate_observations'] = nineBindingHotelDuplicateRead($pdo, $duplicateHotelIds);
        }
        $pdo->rollBack();
        runtimeRead();
        $out['ok'] = true;
    } catch (Throwable $error) {
        $out['failure_reason'] = reasonRead($error);
    } finally {
        if ($pdo instanceof PDO && $pdo->inTransaction()) $pdo->rollBack();
    }

    $out['finished_at_utc'] = gmdate(DATE_ATOM);
    $out['counts'] = array_count_values(array_column($out['rows'], 'status'));
    $out['rows_observed'] = count($out['rows']);
    $out['rows_with_unavailable_native_observation'] = $out['counts']['native_observation_unavailable'] ?? 0;
    $out['scope_read_complete'] = $out['ok'] && $out['rows_observed'] === count($mids)
        && $out['rows_with_unavailable_native_observation'] === 0;
    return $out;
}
