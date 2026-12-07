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
$remal = existingContextJson(__DIR__ . '/legacy-remal-context-20261207.json')[0];
$remalRoute = array_replace($route, [
    'offer_id'=>'max_496', 'source_url'=>$remal['source_url'], 'target_url'=>$remal['target_url'],
    'target_mid'=>$remal['target_mid'], 'static_matches'=>[['post_id'=>'59','post_url'=>$remal['source_url']]],
]);
maxEditNeed(existingContextLegacyRouteAbsent($remal, $remalRoute), 'exact_remal_source_route_refused');
maxEditNeed(!existingContextLegacyRouteAbsent($remal, array_replace($remalRoute, ['static_matches'=>[]])),
    'missing_remal_static_source_accepted');
maxEditNeed(!existingContextLegacyRouteAbsent($remal, array_replace($remalRoute, [
    'static_matches'=>[['post_id'=>'59','post_url'=>$remal['target_url']]],
])), 'occupied_remal_target_accepted');
maxEditNeed(!existingContextLegacyRouteAbsent($remal, array_replace($remalRoute, [
    'route_history'=>[['post_id'=>'59','post_url'=>$remal['source_url']]],
])), 'remal_route_history_accepted');
maxEditNeed(!existingContextIsExactRemal(array_replace($remal, ['source_version'=>72])), 'other_source_version_accepted');
maxEditNeed(!existingContextIsExactRemal(array_replace($remal, ['target_version'=>8])), 'other_target_version_accepted');
echo "LEGACY_REMAL_EXACT_SCOPE_FIXTURES_OK\n";
