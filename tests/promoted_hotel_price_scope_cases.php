<?php
declare(strict_types=1);

require_once __DIR__.'/../services/PromotedHotelPriceMaintenance.php';

(function (): void {
    $bytes = file_get_contents(__DIR__.'/../config/promoted_hotel_price_targets.json');
    $bindings = json_decode($bytes, true, 32, JSON_THROW_ON_ERROR);
    $bindings[] = ['hotel_id'=>999999,'platform'=>'max','publication_id'=>999999,
        'url'=>'https://max.ru/anytour/priceScopeFixture'];
    $expanded = json_encode($bindings, JSON_THROW_ON_ERROR);
    $legacy = anytourPromotedPricePublicationScope($expanded, null);
    promotedPriceCheck(count($legacy) === 85 && !in_array(999999, $legacy, true), 'legacy_price_scope_expanded');
    $blob = sha1('blob '.strlen($expanded)."\0".$expanded);
    promotedPriceCheck(anytourPromotedPricePublicationScope($expanded, $blob) === null, 'exact_expanded_scope_refused');

    $reject = static function (string $registry, ?string $scope, string $expected): void {
        try {
            anytourPromotedPricePublicationScope($registry, $scope);
        } catch (RuntimeException $exception) {
            promotedPriceCheck($exception->getMessage() === $expected, 'wrong_price_scope_error');
            return;
        }
        throw new LogicException('price_scope_drift_accepted');
    };
    $reject($expanded."\n", $blob, 'promoted_target_scope_changed');
    $reject($expanded, '', 'promoted_target_scope_changed');

    $index = array_search(23, array_column($bindings, 'publication_id'), true);
    promotedPriceCheck($index !== false, 'legacy_scope_fixture_missing');
    foreach (['hotel_id'=>416, 'platform'=>'telegram', 'url'=>'https://max.ru/anytour/wrongHotel'] as $field=>$wrong) {
        $changed = $bindings;
        $changed[$index][$field] = $wrong;
        $reject(json_encode($changed, JSON_THROW_ON_ERROR), null, 'promoted_legacy_bindings_changed');
    }
    $reordered = json_encode(array_reverse($bindings), JSON_THROW_ON_ERROR);
    promotedPriceCheck(anytourPromotedPricePublicationScope($reordered, null) === $legacy, 'legacy_scope_reordered');
})();

(function (string $block): void {
    $bytes = file_get_contents(__DIR__.'/../config/promoted_hotel_price_targets.json');
    [$plan, $feedHash, $jobs] = promotedPriceOfflinePlan($block);
    $legacy = anytourPromotedPricePublicationScope($bytes, null);
    $legacyJobs = array_filter($jobs, static fn(array $job): bool => in_array($job['publication'], $legacy, true));
    $legacyHotels = array_fill_keys(array_column($legacyJobs, 'hotel'), true);
    $holds = $plan['held'];
    // Simulate stale offers for every new hotel while all original jobs complete.
    foreach ($plan['plans'] as $row) {
        if (!isset($legacyHotels[$row['hotel_id']])) {
            $holds[] = ['hotel_id'=>$row['hotel_id'], 'reason'=>'observation_outside_36h'];
        }
    }
    $legacyReport = anytourPromotedPriceHolds($bytes, $holds, $legacy);
    promotedPriceCheck(count($legacyJobs) === 85 && $legacyReport === ['source_held'=>[], 'held_targets'=>[]],
        'complete_85_window_reported_partial');

    $expanded = anytourPromotedPriceHolds($bytes, $holds, null);
    promotedPriceCheck(count($expanded['held_targets']) === count($plan['held_targets'])
        && !in_array('all_targets_held', array_column($expanded['source_held'], 'reason'), true)
        && count($expanded['source_held']) === count($holds) - count($plan['held']),
        'expanded_window_holds_misclassified');

    $priceFailure = ['hotel_id'=>415, 'reason'=>'missing_or_duplicate_feed_offer'];
    $holds[] = $priceFailure;
    promotedPriceCheck(anytourPromotedPriceHolds($bytes, $holds, $legacy, 23)['source_held'] === [$priceFailure],
        'matching_source_failure_missing');
    promotedPriceCheck(anytourPromotedPriceHolds($bytes, $holds, $legacy, 3574)['source_held'] === [],
        'another_hotel_source_failure_reported');
})($price);
