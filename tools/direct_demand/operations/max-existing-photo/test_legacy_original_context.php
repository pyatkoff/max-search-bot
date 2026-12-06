<?php
declare(strict_types=1);

require_once __DIR__ . '/bind_existing_context_batch.php';

$plan = existingContextJson(__DIR__ . '/legacy-original-context-20261207.json')[0];
$checkbox = '<input type="checkbox" name="hotel" id="hotel1111" value="1111" checked>';
$other = '<input type="checkbox" name="hotel" id="hotel496" value="496" checked>';
$all = '<input type="checkbox" name="hotel" id="hotel_all" value="all" checked>';
maxEditNeed(existingContextOriginalFormTvid($all . $checkbox) === 1111, 'positive_original_form_failed');
maxEditNeed(existingContextOriginalFormTvid($checkbox . $other) === null, 'multiple_hotels_accepted');
maxEditNeed(existingContextOriginalFormTvid(str_replace(' checked', '', $checkbox)) === null, 'unchecked_hotel_accepted');
maxEditNeed(existingContextOriginalFormTvid(str_replace('hotel1111', 'hotel496', $checkbox)) === null, 'conflicting_input_accepted');
$route = [
    'offer_id'=>'max_1111', 'source_url'=>$plan['source_url'], 'target_url'=>$plan['target_url'],
    'target_mid'=>$plan['target_mid'], 'feed_status'=>['hotel-posts-max.xml'=>'absent','hotel-posts-all.xml'=>'absent'],
    'static_matches'=>[], 'route_history'=>[], 'current_by_region'=>[], 'canonical_origin'=>null,
];
maxEditNeed(existingContextLegacyRouteAbsent($plan, $route), 'positive_route_absence_failed');
foreach ([
    'feed_status'=>['hotel-posts-max.xml'=>'present','hotel-posts-all.xml'=>'absent'],
    'static_matches'=>[$plan['source_url']], 'route_history'=>[$plan['target_url']],
    'current_by_region'=>['1'=>$plan['target_url']], 'target_mid'=>'mid.changed',
] as $key=>$value) {
    maxEditNeed(!existingContextLegacyRouteAbsent($plan, array_replace($route, [$key=>$value])), 'bad_route_accepted');
}
maxEditNeed(existingContextLegacySourceUnmapped($plan, []), 'positive_missing_mapping_failed');
maxEditNeed(!existingContextLegacySourceUnmapped($plan, [2527=>['hotel_id'=>496]]), 'source_mapping_accepted');
maxEditNeed(!existingContextLegacySourceUnmapped($plan, [59=>['hotel_id'=>1111]]), 'hotel_mapping_accepted');
echo "LEGACY_ORIGINAL_CONTEXT_FIXTURES_OK\n";
