<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/tools/direct_demand/operations/max-existing-photo/editor.php';

$plan = [
    'kind'=>'same_hotel_media_button', 'hotel'=>1173, 'hotel_name'=>'The Sense Deluxe',
    'target_mid'=>SECOND_MAX_VIDEO_TARGETS[1173], 'target_ms'=>1782721302332,
    'target_url'=>'https://max.ru/channel_anytoour/AZ8SeE88GxM',
    'target_fingerprint'=>str_repeat('a',64), 'source_publication'=>903, 'source_version'=>21308,
    'source_content_hash'=>str_repeat('b',64), 'source_mid'=>'mid.ffffb6caf0606fed01a1b75f2dc93f97',
    'source_url'=>'https://max.ru/channel_anytour/AaG3Xy3JP5c', 'caption'=>'',
    'target_media'=>['video'], 'target_media_order_sha256'=>str_repeat('c',64),
    'target_caption_sha256'=>str_repeat('d',64), 'target_markup_sha256'=>str_repeat('e',64),
];
$path = tempnam(sys_get_temp_dir(),'anytour-max-second-test-');
try {
    $encode = static function (array $candidate) use ($path): array {
        $bytes = maxEditJson($candidate);
        file_put_contents($path,$bytes);
        return ['plan'=>$candidate,'sha256'=>hash('sha256',$bytes)];
    };
    $check = static function (array $candidate, ?string $expectedError, bool $admitted = true) use ($path,$encode): void {
        $approval = $encode($candidate);
        try {
            $p = maxEditPlan($path,$approval['sha256'],$admitted ? $approval : null);
        } catch (RuntimeException $error) {
            if ($error->getMessage() !== $expectedError) throw $error;
            return;
        }
        maxEditNeed($expectedError === null && maxEditTargetChannel($p) === SECOND_MAX,
            'second_video_scope_not_enforced');
    };
    $check($plan,null);
    $check($plan,'reviewed_hotel_or_old_target_invalid',false);
    $check(array_replace($plan,['hotel'=>127349]),'second_max_target_outside_exact_reviewed_video_scope');
    $check(array_replace($plan,['target_media'=>['image','video']]),'second_max_target_outside_exact_reviewed_video_scope');
    $check(array_replace($plan,['target_url'=>'https://max.ru/channel_anytoour/AZ8NYtlUX9U']),'exact_old_main_and_hotel_source_required');
    $check(array_replace($plan,['target_url'=>'https://max.ru/channel_anytour/AZ8SeE88GxM']),'exact_old_main_and_hotel_source_required');
    echo "PASS: exact existing-video plan only, six scope checks, zero provider calls\n";
} finally {
    unlink($path);
}
