<?php
declare(strict_types=1);

/** Compile inputs only. The caller authenticates the native artifact and the approved scope independently. */
function maxBatchInput(string $approvedBytes, string $approvedHash, string $archiveBytes, string $sourceBytes, string $sourceArtifactHash, string $sourceRef, string $release): array
{
    maxEditNeed(hash_equals(hash('sha256', $approvedBytes), $approvedHash), 'approval_content_changed');
    $scope = json_decode($approvedBytes, true, 32, JSON_THROW_ON_ERROR);
    maxEditNeed($scope['version'] === 1 && $scope['rows'] !== [], 'invalid_approved_scope');
    $archiveHash=hash('sha256', $archiveBytes);
    $selected=isset($scope['archive_selected_sha256']) && hash_equals($scope['archive_selected_sha256'],$archiveHash);
    maxEditNeed($selected || hash_equals($scope['archive_registry_sha256'],$archiveHash), 'native_archive_digest_changed');
    maxEditNeed(preg_match('/\A[a-f0-9]{40}\z/D', $release) === 1 && preg_match('/\A[a-f0-9]{40}\z/D', $sourceRef) === 1
        && hash_equals($sourceArtifactHash, hash('sha256', $sourceBytes)), 'native_source_digest_changed');
    $archive = json_decode($archiveBytes, true, 32, JSON_THROW_ON_ERROR);
    maxEditNeed(!$selected || ($archive['registry_json_sha256'] ?? null) === $scope['archive_registry_sha256'], 'native_archive_origin_changed');
    $source = json_decode($sourceBytes, true, 32, JSON_THROW_ON_ERROR);
    maxEditNeed(($archive['ok'] ?? false) === true && $archive['history_complete'] === true && $archive['price_content_shared_lease'] === true
        && $archive['native_run_id'] === $scope['archive_run_id'] && $archive['production_writes'] === 0 && $archive['provider_writes'] === 0, 'invalid_archive');
    $sourceOperation = $scope['native_source']['operation'] ?? 'max_seven_source_rights';
    maxEditNeed(in_array($sourceOperation, ['max_seven_source_rights', 'max_five_ranked_read_only', 'max_next_twelve_read_only', 'max_next_nine_read_only', 'max_three_matched_candidates_read_only', 'max_commercial_album_sources_read_only',
        'max_commercial_media_sources_read_only', 'max_single_video_native_preflight_read_only', 'max_next_video_targets_read_only',
        'max_ordered_100_existing_posts_read_only', 'max_ordered_11_exact_source_headings_read_only'], true), 'invalid_native_operation');
    $ordered = in_array($sourceOperation, ['max_ordered_100_existing_posts_read_only','max_ordered_11_exact_source_headings_read_only'], true);
    $nextVideo = $sourceOperation === 'max_next_video_targets_read_only';
    $singleVideo = $nextVideo || $sourceOperation === 'max_single_video_native_preflight_read_only';
    maxEditNeed(($source['ok'] ?? false) === true && $source['operation'] === $sourceOperation
        && $source['application_sha'] === $release && $source['repository_sha'] === $sourceRef && $source['archive_run'] === (int)$scope['archive_run_id']
        && $source['provider_writes'] === 0 && $source['db_writes'] === 0 && $source['bot_starts'] === 0, 'invalid_native_evidence');
    if ($sourceOperation === 'max_next_twelve_read_only') {
        // The authenticated reader only includes groups after checking the editor right in each native response.
        $groups = $source['groups'] ?? [];
        maxEditNeed(count($groups) === 3, 'invalid_native_reader_groups');
        foreach ($groups as $group) {
            maxEditNeed(isset($group['read_utc']) && !isset($group['failure']) && count($group['ids'] ?? []) === 4, 'invalid_native_reader_group');
        }
        maxEditNeed(array_merge(...array_column($groups, 'ids')) === array_column($source['rows'], 'hotel_id'), 'invalid_native_reader_membership');
        $source['target_editor_rights'] = true;
    }
    maxEditNeed(($source['target_editor_rights'] ?? null) === true && (is_int($source['channel_config_version'] ?? null) || is_string($source['channel_config_version'] ?? null))
        && filter_var($source['channel_config_version'], FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]) !== false, 'main_channel_edit_not_ready');
    $rows = $scope['rows'];
    foreach (['hotel_id','source_id','source_mid','source_url','target_mid','target_url'] as $field) {
        maxEditNeed(count(array_unique(array_column($rows, $field))) === count($rows), 'duplicate_or_missing_scope_key');
    }
    if ($singleVideo) {
        $nativeIds = $nextVideo ? [1074,352,9374,82716,81173,386,61760,23283,32577,129406] : array_column($rows, 'hotel_id');
        maxEditNeed(($source['installed_reviewed_media_fence'] ?? null) === true
            && ($source['ad_clicks'] ?? null) === 0
            && array_column($source['rows'], 'hotel_id') === $nativeIds, 'invalid_single_video_native_scope');
    }
    if ($ordered) {
        $passed = array_filter($source['rows'], static fn(array $row): bool =>
            ($row['state'] ?? null) === 'observed_for_full_replacement');
        maxEditNeed(count($source['rows']) >= 1 && count($source['rows']) <= 100 && ($source['ad_clicks'] ?? null) === 0
            && ($source['production_writes'] ?? null) === 0
            && is_string($scope['ordered_pairs_sha256'] ?? null)
            && hash_equals($scope['ordered_pairs_sha256'], $source['scope_sha256'] ?? '')
            && array_column($passed, 'hotel_id') === array_column($rows, 'hotel_id'),
            'invalid_ordered_native_scope');
    }
    $targets = array_column($archive['rows'], null, 'mid');
    $native = array_column($source['rows'], null, 'hotel_id');
    maxEditNeed(count($targets) === count($archive['rows']) && count($native) === count($source['rows']),
        'conflicting_evidence');
    if ($nextVideo || $ordered) {
        $native = array_intersect_key($native, array_flip(array_column($rows, 'hotel_id')));
        maxEditNeed(count($native) === count($rows), 'missing_admitted_native_evidence');
    }
    maxEditNeed(array_diff(array_keys($native), array_column($rows, 'hotel_id')) === [], 'conflicting_evidence');
    $out = ['ready'=>[], 'held'=>[], 'provider_writes'=>0];
    foreach ($rows as $row) {
        $id = $row['hotel_id'];
        try {
            $target = $targets[$row['target_mid']] ?? null;
            $mode = $row['mode'] ?? 'replace_photo_and_caption';
            maxEditNeed(in_array($mode, ['replace_photo_and_caption','same_hotel_album_button','same_hotel_media_button','same_hotel_media_caption',
                'ordered_source_copy'], true) && ($mode === 'ordered_source_copy') === $ordered,
                'unknown_album_edit_mode');
            $preserveAlbum = $mode === 'same_hotel_album_button';
            $preserveMedia = maxEditPreservesMedia($mode);
            $photoCount = $row['target_photo_count'] ?? 1;
            if ($ordered) {
                $expectedMedia = $row['target_media'] ?? null;
                maxEditNeed(is_array($expectedMedia) && array_is_list($expectedMedia) && $expectedMedia !== []
                    && array_diff($expectedMedia, ['video','image']) === []
                    && ($row['later_post_mid'] ?? null) === $source['later_post_mid']
                    && ($row['later_post_timestamp'] ?? null) === $source['later_post_timestamp']
                    && $row['target_ms'] < $row['later_post_timestamp'], 'invalid_ordered_target');
            } elseif ($preserveMedia) {
                $expectedMedia = $row['target_media'] ?? null;
                maxEditRequireVideoMediaTypes($expectedMedia);
                if ($mode === 'same_hotel_media_caption') {
                    maxEditNeed(in_array('image', $expectedMedia, true)
                        && is_string($row['caption_without_price'] ?? null) && trim($row['caption_without_price']) !== '',
                        'unapproved_target_media');
                }
                maxEditNeed(($sourceOperation === 'max_commercial_media_sources_read_only'
                        || ($singleVideo && $mode === 'same_hotel_media_button' && $expectedMedia === ['video']))
                    && ($row['same_hotel_commercial_media_reviewed'] ?? null) === true
                    && !array_key_exists('target_photo_count', $row) && !array_key_exists('target_photo_order_sha256', $row),
                    'unapproved_target_media');
            } else {
                maxEditNeed(is_int($photoCount) && $photoCount >= 1 && $photoCount <= 11
                    && ($photoCount === 1 || $sourceOperation === 'max_commercial_album_sources_read_only'),
                    'unapproved_target_album');
                $expectedMedia = array_fill(0, $photoCount, 'image');
            }
            maxEditNeed(is_array($target) && $target['registered'] === false && $target['media'] === $expectedMedia
                && $target['keyboard_present'] === false && $target['linked_message'] === false
                && $target['published_ms'] === $row['target_ms'] && $target['url'] === $row['target_url']
                && hash_equals($row['target_fingerprint'], $target['fingerprint']), 'target_changed_or_occupied');
            $observed = $native[$id] ?? [];
            if ($singleVideo) {
                $observed = maxBatchSingleVideoObservation($row, $observed);
            } elseif ($ordered) {
                maxEditNeed(isset($row['source_name']) === ($sourceOperation === 'max_ordered_11_exact_source_headings_read_only'),
                    'unexpected_ordered_source_heading');
                $observed = maxBatchOrderedObservation($row, $observed);
            }
            maxBatchValidateNativeRow($row, $observed);
            $hashes = [];
            if ($preserveAlbum) {
                maxEditNeed($photoCount >= 2 && $sourceOperation === 'max_commercial_album_sources_read_only',
                    'unapproved_target_album');
                foreach (['target_photo_order_sha256','target_caption_sha256','target_markup_sha256'] as $field) {
                    $hash = $row[$field] ?? null;
                    maxEditNeed(is_string($hash) && preg_match('/\A[a-f0-9]{64}\z/D', $hash) === 1
                        && $hash === ($observed[$field] ?? null), 'invalid_original_album_fingerprint');
                    $hashes[$field] = $hash;
                }
            }
            if ($preserveMedia) {
                $hashes = array_intersect_key($row, array_flip([
                    'target_media', 'target_media_order_sha256', 'target_caption_sha256', 'target_markup_sha256',
                ]));
            }
            if ($ordered) {
                $hashes = array_intersect_key($row, array_flip([
                    'source_caption_sha256', 'target_media', 'later_post_mid', 'later_post_timestamp',
                ]));
            }
            $caption = $ordered || $preserveAlbum || $mode === 'same_hotel_media_button' ? '' : $row['caption_without_price'];
            $displayName = $row['display_name'] ?? $row['name'];
            maxEditNeed($displayName === $row['name'] || $displayName === str_replace(' & ', ' and ', $row['name']), 'invalid_display_hotel_name');
            $plan = ['kind'=>($ordered || $preserveAlbum || $preserveMedia) ? $mode : 'expired_reviewed_photo_promotion',
                'hotel'=>$id, 'hotel_name'=>$displayName,
                'target_mid'=>$row['target_mid'],'target_ms'=>$row['target_ms'],'target_url'=>$row['target_url'],
                'target_fingerprint'=>$row['target_fingerprint'], 'source_publication'=>$row['source_id'],
                'source_version'=>$observed['source_version'],'source_content_hash'=>$observed['source_content_sha256'],
                'source_mid'=>$row['source_mid'],'source_url'=>$row['source_url'],'caption'=>$caption] + $hashes;
            if ($photoCount > 1) {
                $plan['target_photo_count'] = $photoCount;
            }
            if ($displayName !== $row['name']) {
                $plan['source_aliases'] = [$row['name']];
            }
            if ($ordered && isset($row['source_name'])) {
                $plan['source_aliases'] = [$row['source_name']];
            }
            $out['ready'][$id] = ['plan'=>$plan, 'sha256'=>hash('sha256', maxEditJson($plan)),
                'source_photo_sha256'=>$observed['source_photo_sha256'], 'source_caption_sha256'=>$observed['source_caption_sha256'],
                'config_version'=>(int)$source['channel_config_version'], 'approved_row'=>$row];
            if (array_key_exists('route_readback', $scope)) {
                $out['ready'][$id]['route_observed_utc'] = $scope['route_readback']['observed_utc'] ?? null;
            }
            if ($ordered) {
                $out['ready'][$id]['route_held'] = in_array($id, $scope['route_readback']['route_held'] ?? [], true);
            }
        } catch (RuntimeException $e) {
            $out['held'][$id] = $e->getMessage();
        }
    }
    return $out;
}

/** Bind the selected row to the actual source and the pre-edit state of the same destination. */
function maxBatchOrderedObservation(array $row, array $evidence): array
{
    $source = $evidence['source'] ?? [];
    $target = $evidence['target'] ?? [];
    if (isset($row['source_name'])) {
        maxEditNeed(($evidence['source_name'] ?? null) === $row['source_name']
            && is_string($row['canonical_map_git_blob'] ?? null)
            && preg_match('/\A[a-f0-9]{40}\z/D', $row['canonical_map_git_blob']) === 1
            && ($evidence['canonical_map_git_blob'] ?? null) === $row['canonical_map_git_blob'],
            'ordered_source_heading_changed');
    }
    maxEditNeed(($evidence['state'] ?? null) === 'observed_for_full_replacement'
        && ($evidence['write_admission'] ?? null) === false
        && ($evidence['offer_id'] ?? null) === 'max_'.$row['hotel_id']
        && ($source['source_url'] ?? null) === $row['source_url']
        && ($source['source_version'] ?? null) === $row['source_version']
        && ($source['source_photo_sha256'] ?? null) === $row['source_photo_sha256']
        && ($source['source_caption_sha256'] ?? null) === $row['source_caption_sha256']
        && ($source['source_button_resolves_publication'] ?? null) === true
        && ($target['hotel_id'] ?? null) === $row['hotel_id']
        && ($target['target_mid'] ?? null) === $row['target_mid']
        && ($target['target_url'] ?? null) === $row['target_url']
        && ($target['provider_url_matches'] ?? null) === true
        && ($target['published_ms'] ?? null) === $row['target_ms']
        && ($target['target_fingerprint'] ?? null) === $row['target_fingerprint']
        && ($target['target_media'] ?? null) === $row['target_media']
        && ($target['registered'] ?? null) === false
        && ($target['linked_message'] ?? null) === false && ($target['button_count'] ?? null) === 0,
        'ordered_source_or_target_changed');
    return $source + [
        'target_url'=>$row['target_url'], 'target_matches_native_archive'=>true, 'target_occupied'=>0,
        'target_or_hotel_registry_conflicts'=>$source['existing_main_hotel_bindings'],
        'blockers'=>$source['source_catalog_id'] === 0 ? ['source_hotel_id_matches','source_button_resolves_to_hotel'] : [],
    ];
}

/** Convert the exact, successful, original read-only observation into the editor input. */
function maxBatchSingleVideoObservation(array $row, array $evidence): array
{
    maxEditNeed(($evidence['state'] ?? null) === 'native_preflight_passed'
        && ($evidence['write_admission'] ?? null) === false, 'native_single_video_preflight_held');
    $source = $evidence['source'];
    $target = $evidence['target'];
    $protection = $target['protection_signals'] ?? null;
    maxEditNeed(is_array($protection), 'single_video_protection_evidence_missing');
    $approvedReview = maxEditPreservesApprovedReview($row)
        && ($target['exact_existing_review_verified'] ?? null) === true
        && (($protection['author_review'] ?? null) === true || ($protection['tourist_review'] ?? null) === true)
        && ($protection['manager_video'] ?? null) === false
        && ($protection['dominican_republic'] ?? null) === false
        && !in_array(true, array_diff_key($protection, ['author_review'=>true, 'tourist_review'=>true]), true);
    maxEditNeed($source['source_version'] === $row['source_version']
        && $source['source_url'] === $row['source_url']
        && $source['source_catalog_id'] === 0
        && hash_equals($row['original_legacy_identity_sha256'], $source['original_legacy_identity_sha256'])
        && $target['publication_id'] === null && $target['provider_url_matches'] === true
        && $target['published_ms'] === $row['target_ms'] && $target['target_fingerprint'] === $row['target_fingerprint']
        && $target['native_edit_capability'] === 'supported' && $target['editor_title_prefix'] === true
        && $target['commercial_caption_signal'] === true
        && ($approvedReview || ($target['editor_protected_signal'] === false
            && !in_array(true, $protection, true) && $target['manager_mentioned'] === false))
        && $target['target_media'] === ['video'] && $target['stable_media_ids'] === 1
        && $target['button_count'] === 0 && $target['linked_message'] === false
        && $target['markup_sha256'] === $row['target_native_markup_sha256'], 'single_video_preimage_changed');
    return $source + [
        'target_url'=>$target['target_url'],
        'target_matches_native_archive'=>true,
        'target_original_commercial_checked'=>true,
        'target_occupied'=>0,
        'target_or_hotel_registry_conflicts'=>$source['existing_main_hotel_bindings'],
        'target_media'=>$target['target_media'],
        'target_media_order_sha256'=>$target['attachment_order_sha256'],
        'target_caption_sha256'=>$target['caption_sha256'],
        'target_markup_sha256'=>$target['editor_markup_sha256'],
        'blockers'=>['source_hotel_id_matches','source_button_resolves_to_hotel'],
    ];
}

function maxBatchValidateNativeRow(array $row, array $observed): void
{
    $id = $row['hotel_id'];
    $missing=$observed['blockers'] ?? null;
    $catalog=$observed['source_catalog_id'] ?? null;
    maxEditNeed(($observed['hotel_id'] ?? null) === $id && ($observed['source_id'] ?? null) === $row['source_id'] && ($observed['source_mid'] ?? null) === $row['source_mid']
        && ($observed['target_mid'] ?? null) === $row['target_mid'] && ($observed['target_url'] ?? null) === $row['target_url']
        && ($catalog === 0 || $catalog === $id) && ($observed['native_source_photo_count'] ?? null) === 1
        && is_int($observed['source_version'] ?? null) && $observed['source_version'] > 0, 'different_hotel_or_source');
    if ($catalog === 0) {
        $identity=[];
        foreach (['hotel_id','source_id','source_mid','native_source_date_ms','source_version','source_content_sha256','source_photo_sha256','source_caption_sha256','target_mid'] as $key) {
            $identity[]=$observed[$key] ?? null;
        }
        maxEditNeed(isset($row['original_legacy_identity_sha256']) && hash_equals($row['original_legacy_identity_sha256'],hash('sha256',maxEditJson($identity)))
            && $missing === ['source_hotel_id_matches','source_button_resolves_to_hotel']
            && ($observed['source_hotel_id_matches'] ?? null) === false && ($observed['source_button_resolves_to_hotel'] ?? null) === false
            && ($observed['source_name_in_native_caption'] ?? null) === true && ($observed['readable_source_hotel_identity'] ?? null) === true
            && ($observed['source_button_count'] ?? null) === 1 && ($observed['source_one_button_matches_url'] ?? null) === true
            && ($observed['source_button_resolves_publication'] ?? null) === true, 'legacy_publication_identity_changed');
    } else {
        maxEditNeed($missing === [] && ($observed['source_hotel_id_matches'] ?? null) === true
            && ($observed['source_button_resolves_to_hotel'] ?? null) === true, 'missing_native_proof');
    }
    foreach (['source_content_sha256','source_photo_sha256','source_caption_sha256'] as $field) {
        maxEditNeed(is_string($observed[$field]) && preg_match('/\A[a-f0-9]{64}\z/D', $observed[$field]) === 1, 'invalid_source_fingerprint');
    }
    foreach (['source_caption_nonempty','native_source_photo_reusable','source_caption_matches_registry','source_photo_matches_registry',
        'source_single_registry_button','target_matches_native_archive'] as $field) {
        maxEditNeed(($observed[$field] ?? null) === true, 'missing_native_proof');
    }
    if (maxEditPreservesMedia($row['mode'] ?? '')) {
        maxEditNeed(($observed['target_original_commercial_checked'] ?? null) === true
            && ($observed['target_media'] ?? null) === ($row['target_media'] ?? null),
            'invalid_original_media_fingerprint');
        foreach (['target_media_order_sha256', 'target_caption_sha256', 'target_markup_sha256'] as $field) {
            $digest = $row[$field] ?? null;
            maxEditNeed(is_string($digest) && preg_match('/\A[a-f0-9]{64}\z/D', $digest) === 1
                && $digest === ($observed[$field] ?? null), 'invalid_original_media_fingerprint');
        }
    }
    foreach (['target_occupied','source_held','target_or_hotel_registry_conflicts'] as $field) {
        maxEditNeed(($observed[$field] ?? null) === 0, 'source_or_target_busy');
    }
}

/** Re-read under the common publisher lock. Compare check-time source, content and channel with the original native proof. */
function maxBatchVerifyCurrent(array $approval, array $current, int $channelVersion): void
{
    maxBatchValidateNativeRow($approval['approved_row'], $current);
    $plan = $approval['plan'];
    maxEditNeed(($current['hotel_id'] ?? null) === $plan['hotel'] && $current['source_version'] === $plan['source_version']
        && hash_equals($plan['source_content_hash'], $current['source_content_sha256'])
        && hash_equals($approval['source_photo_sha256'], $current['source_photo_sha256'])
        && hash_equals($approval['source_caption_sha256'], $current['source_caption_sha256'])
        && $channelVersion === $approval['config_version'], 'changed_since_native_review');
}
