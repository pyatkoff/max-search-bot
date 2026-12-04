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
