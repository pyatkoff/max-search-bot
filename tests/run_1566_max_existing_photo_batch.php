<?php
declare(strict_types=1);
$dir=dirname(__DIR__).'/tools/direct_demand/operations/max-existing-photo';
require $dir.'/editor.php';
require $dir.'/batch_input.php';
require $dir.'/batch_entry.php';

function check(bool $ok, string $case): void {if (!$ok) throw new LogicException($case);}
function refuses(callable $test, string $reason): bool {
    try {$test();return false;} catch (RuntimeException $e) {return $e->getMessage()===$reason;}
}

$observed = '2026-11-28T06:20:00.500000+00:00';
$instant = (float)(new DateTimeImmutable($observed))->format('U.u');
maxEditRequireFreshRoute($observed, $instant + 720);
foreach ([[$observed, $instant + 720.001], [$observed, $instant - 1], [null, $instant]] as [$value, $now]) {
    check(refuses(fn() => maxEditRequireFreshRoute($value, $now), 'route_receipt_stale'), 'MAX2 write window must fail closed');
}
$raw=file_get_contents($dir.'/scope.json');
$scope=json_decode($raw,true,32,JSON_THROW_ON_ERROR);
check(hash('sha256',$raw)===MAX_BATCH_SCOPE_SHA256,'scope digest');
$ids=[241,15693,293,408,949,1260,24909];
check(array_column($scope['rows'],'hotel_id')===$ids,'exact approved seven');
$repo=str_repeat('a',40);
$app=str_repeat('b',40);
$source=['ok'=>true,'operation'=>'max_seven_source_rights','application_sha'=>$app,'repository_sha'=>$repo,'archive_run'=>(int)$scope['archive_run_id'],
    'provider_writes'=>0,'db_writes'=>0,'bot_starts'=>0,'target_editor_rights'=>true,'channel_config_version'=>2,'rows'=>[]];
$archive=['ok'=>true,'history_complete'=>true,'price_content_shared_lease'=>true,'native_run_id'=>$scope['archive_run_id'],'production_writes'=>0,'provider_writes'=>0,'rows'=>[]];
foreach ($scope['rows'] as $row) {
    $archive['rows'][]=['mid'=>$row['target_mid'],'url'=>$row['target_url'],'published_ms'=>$row['target_ms'],'fingerprint'=>$row['target_fingerprint'],
        'registered'=>false,'media'=>['image'],'keyboard_present'=>false,'linked_message'=>false];
    $obs=array_intersect_key($row,array_flip(['hotel_id','source_id','source_mid','target_mid','target_url']));
    $obs+=['source_catalog_id'=>$row['hotel_id'],'native_source_photo_count'=>1,'source_version'=>1000+$row['source_id'],'blockers'=>[]];
    foreach (['source_content_sha256','source_photo_sha256','source_caption_sha256'] as $key) $obs[$key]=hash('sha256','fixture-'.$row['hotel_id'].$key);
    foreach (['source_caption_nonempty','native_source_photo_reusable','source_caption_matches_registry','source_photo_matches_registry','source_hotel_id_matches',
        'source_single_registry_button','source_button_resolves_to_hotel','target_matches_native_archive'] as $key) $obs[$key]=true;
    foreach (['target_occupied','source_held','target_or_hotel_registry_conflicts'] as $key) $obs[$key]=0;
    $source['rows'][]=$obs;
}
$encode=static fn(array $data): string=>maxEditJson($data);
$fixtureArchive=$encode($archive);
$scope['archive_registry_sha256']=hash('sha256',$fixtureArchive);
$fixtureScope=$encode($scope);
$compile=static fn(array $native): array=>maxBatchInput($fixtureScope,hash('sha256',$fixtureScope),$fixtureArchive,
    $encode($native),hash('sha256',$encode($native)),$repo,$app);
$ready=$compile($source);
check(array_keys($ready['ready'])===$ids && empty($ready['held']),'seven fixture sources');
$albumScope=$scope;
$albumRows=$archive;
$albumSource=$source;
$albumScope['rows'][0]['target_photo_count']=3;
$albumScope['native_source']['operation']='max_commercial_album_sources_read_only';
$albumSource['operation']='max_commercial_album_sources_read_only';
$albumRows['rows'][0]['media']=['image','image','image'];
$compileAlbum=static function (array $s, array $a, array $n) use ($encode,$repo,$app): array {
    $archiveData=$encode($a);$nativeData=$encode($n);
    $s['archive_registry_sha256']=hash('sha256',$archiveData);
    $rawScope=$encode($s);
    return maxBatchInput($rawScope,hash('sha256',$rawScope),$archiveData,$nativeData,hash('sha256',$nativeData),$repo,$app);
};
$album=$compileAlbum($albumScope,$albumRows,$albumSource);
check(($album['ready'][241]['plan']['target_photo_count']??null)===3,'pin exact reviewed historical album');
$buttonScope = $albumScope;
$buttonNative = $albumSource;
$buttonScope['rows'][0]['mode'] = 'same_hotel_album_button';
foreach (['target_photo_order_sha256','target_caption_sha256','target_markup_sha256'] as $field) {
    $buttonScope['rows'][0][$field] = $buttonNative['rows'][0][$field] = hash('sha256',$field);
}
$approvedAlbum = $compileAlbum($buttonScope,$albumRows,$buttonNative);
check($approvedAlbum['ready'][241]['plan']['kind'] === 'same_hotel_album_button'
    && $approvedAlbum['ready'][241]['plan']['caption'] === '', 'compile preserved album without replacement caption');
$buttonNative['rows'][0]['target_photo_order_sha256'] = str_repeat('0',64);
check($compileAlbum($buttonScope,$albumRows,$buttonNative)['held']===[241=>'invalid_original_album_fingerprint'],
    'reject altered ordered media evidence before publishing');
$mixedScope = $scope;
$mixedArchive = $archive;
$mixedNative = $source;
$mixedScope['rows'] = array_slice($mixedScope['rows'], 0, 2);
$mixedArchive['rows'] = array_slice($mixedArchive['rows'], 0, 2);
$mixedNative['rows'] = array_slice($mixedNative['rows'], 0, 2);
$mixedScope['native_source']['operation'] = $mixedNative['operation'] = 'max_commercial_media_sources_read_only';
foreach ([['video'], ['image', 'video']] as $index => $types) {
    $mixedScope['rows'][$index]['mode'] = 'same_hotel_media_button';
    $mixedScope['rows'][$index]['same_hotel_commercial_media_reviewed'] = true;
    $mixedNative['rows'][$index]['target_original_commercial_checked'] = true;
    $mixedScope['rows'][$index]['target_media'] = $mixedNative['rows'][$index]['target_media'] = $mixedArchive['rows'][$index]['media'] = $types;
    foreach (['target_media_order_sha256', 'target_caption_sha256', 'target_markup_sha256'] as $field) {
        $mixedScope['rows'][$index][$field] = $mixedNative['rows'][$index][$field] = hash('sha256', 'reviewed-'.$index.'-'.$field);
    }
}
$mixed = $compileAlbum($mixedScope, $mixedArchive, $mixedNative);
check(array_keys($mixed['ready']) === [241, 15693]
    && $mixed['ready'][15693]['plan']['target_media'] === ['image', 'video']
    && $mixed['ready'][241]['plan']['caption'] === '', 'compile single-video and mixed-media button-only rows');
$captionScope = $mixedScope;
$captionScope['rows'][0]['mode'] = $captionScope['rows'][1]['mode'] = 'same_hotel_media_caption';
$captionBatch = $compileAlbum($captionScope, $mixedArchive, $mixedNative);
check($captionBatch['held'] === [241=>'unapproved_target_media'] && array_keys($captionBatch['ready']) === [15693]
    && $captionBatch['ready'][15693]['plan']['caption'] === $captionScope['rows'][1]['caption_without_price'],
    'compile the exact price-free caption only when the target has a photo');
$wrongMediaEvidence = $mixedNative;
$wrongMediaEvidence['rows'][0]['target_media_order_sha256'] = str_repeat('0', 64);
$partialMedia = $compileAlbum($mixedScope, $mixedArchive, $wrongMediaEvidence);
check($partialMedia['held'] === [241=>'invalid_original_media_fingerprint']
    && array_keys($partialMedia['ready']) === [15693], 'a changed clip holds only its own row');
$unreviewedMedia = $mixedScope;
unset($unreviewedMedia['rows'][0]['same_hotel_commercial_media_reviewed']);
check($compileAlbum($unreviewedMedia, $mixedArchive, $mixedNative)['held'] === [241=>'unapproved_target_media'],
    'require an explicit same-hotel commercial-media review');
$wrongTypeOrder = $mixedArchive;
$wrongTypeOrder['rows'][1]['media'] = ['video', 'image'];
check($compileAlbum($mixedScope, $wrongTypeOrder, $mixedNative)['held'] === [15693=>'target_changed_or_occupied'],
    'media type order is exact before preparation');

$albumRows['rows'][0]['media'][1]='video';
check($compileAlbum($albumScope,$albumRows,$albumSource)['held']===[241=>'target_changed_or_occupied'],'reject a mixed-media target');
$albumScope['native_source']['operation']='max_seven_source_rights';
$albumSource['operation']='max_seven_source_rights';
check($compileAlbum($albumScope,$albumRows,$albumSource)['held']===[241=>'unapproved_target_album'],'ordinary approval never enables albums');

$current=$source['rows'][0];
$approval=$ready['ready'][241];
maxBatchVerifyCurrent($approval,$current,2);
foreach (['source_version'=>777,'source_content_sha256'=>str_repeat('0',64),'source_caption_sha256'=>str_repeat('1',64),'source_photo_sha256'=>str_repeat('2',64)] as $key=>$value) {
    $bad=array_replace($current,[$key=>$value]);check(refuses(fn()=>maxBatchVerifyCurrent($approval,$bad,2),'changed_since_native_review'),$key);
}
foreach (['target_occupied','source_held','target_or_hotel_registry_conflicts'] as $key) {
    $bad=$source;$bad['rows'][0][$key]=1;$out=$compile($bad);
    check(count($out['ready'])===6 && $out['held']===[241=>'source_or_target_busy'],$key);
}
foreach (['source_button_resolves_to_hotel','source_single_registry_button','source_photo_matches_registry','target_matches_native_archive'] as $key) {
    $bad=$source;$bad['rows'][0][$key]=false;$out=$compile($bad);
    check(count($out['ready'])===6 && $out['held']===[241=>'missing_native_proof'],$key);
}
$bad=$source;$bad['rows'][0]['source_catalog_id']=15693;
check($compile($bad)['held']===[241=>'different_hotel_or_source'],'wrong hotel');
$bad=$source;$bad['target_editor_rights']=false;check(refuses(fn()=>$compile($bad),'main_channel_edit_not_ready'),'rights');
check(refuses(fn()=>maxBatchVerifyCurrent($approval,$current,3),'changed_since_native_review'),'channel version');
check(!maxBatchOriginalSourceApproved(null,str_repeat('0',64),$repo,$app),'absence of original signed receipt');
check(!maxBatchOriginalSourceApproved(['run_id'=>1,'artifact_id'=>2,'json_sha256'=>str_repeat('0',64),'repository_sha'=>$repo,'application_sha'=>$app],str_repeat('1',64),$repo,$app),'wrong original bytes');
check(refuses(fn()=>maxBatchInput($fixtureScope,hash('sha256',$fixtureScope),$fixtureArchive.' ',$encode($source),hash('sha256',$encode($source)),$repo,$app),'native_archive_digest_changed'),'archive preimage');

// Exercise the genuine fixed source bytes and seven rows selected from the independently authenticated target archive.
$nativeBytes=file_get_contents($dir.'/native-source.json');
$targetBytes=file_get_contents($dir.'/native-targets.json');
$realScope=json_decode($raw,true);
$binding=$realScope['native_source'];
$actual=maxBatchLoad($dir.'/native-targets.json',$dir.'/native-source.json',$binding['json_sha256'],$binding['repository_sha'],$binding['application_sha']);
check(array_keys($actual['ready'])===$ids && !$actual['held'] && $actual['provider_writes']===0,'all genuine legacy sources matched');
$measured=json_decode($nativeBytes,true)['rows'];
foreach ($measured as $n) {
    maxBatchVerifyCurrent($actual['ready'][$n['hotel_id']],$n,2);
    foreach (['source_version'=>$n['source_version']+1,'source_content_sha256'=>str_repeat('5',64),'source_name_in_native_caption'=>false,
        'source_button_count'=>2,'source_button_resolves_publication'=>false,'source_one_button_matches_url'=>false,'blockers'=>[...$n['blockers'],'unexpected_extra_blocker']] as $key=>$value) {
        $other=array_replace($n,[$key=>$value]);
        check(refuses(fn()=>maxBatchVerifyCurrent($actual['ready'][$n['hotel_id']],$other,2),'legacy_publication_identity_changed'),$key);
    }
    $other=array_replace($n,['source_catalog_id'=>999999]);
    check(refuses(fn()=>maxBatchVerifyCurrent($actual['ready'][$n['hotel_id']],$other,2),'different_hotel_or_source'),'legacy cannot replace another catalogue hotel');
}
$temp=tempnam(sys_get_temp_dir(),'max-reviewed-plan');
try {
    foreach ($ready['ready'] as $a) {
        $bytes=maxEditJson($a['plan']);file_put_contents($temp,$bytes);maxEditPlan($temp,$a['sha256'],$a);
        check(refuses(fn()=>maxEditPlan($temp,$a['sha256']),'reviewed_hotel_or_old_target_invalid'),'legacy scope unchanged');
        $a['plan']['caption'].=' 100 ₽';$bytes=maxEditJson($a['plan']);$a['sha256']=hash('sha256',$bytes);file_put_contents($temp,$bytes);
        check(refuses(fn()=>maxEditPlan($temp,$a['sha256'],$a),'reviewed_caption_invalid'),'PRICE cannot enter CONTENT');
    }
    foreach ([
        [['editor.php', '--prepare-check', $temp, $approval['sha256'], $app], null],
        [['editor.php', '--prepare-check', $temp, $approval['sha256'], $app, str_repeat('a',64)], $approval],
    ] as [$arguments, $batchApproval]) {
        ob_start();
        $status=maxEditRun($arguments,$batchApproval);
        $receipt=json_decode((string)ob_get_clean(),true,16,JSON_THROW_ON_ERROR);
        check($status===2 && $receipt['reason']==='exact_mode_plan_and_release_required',
            'prepare-only mode requires its approved row and accepts no write checkpoint');
    }
    $log=fopen($temp,'w+b');
    $calls=0;$reads=0;$p=$approval['plan'];
    $proof=['target_ms'=>$p['target_ms'],'target_url'=>$p['target_url'],'source_photo_id'=>'19'];
    $send=static function() use (&$calls): array { ++$calls;return ['success'=>false,'http'=>0]; };
    $read=static function($mid,$channel) use (&$reads,$p):array {
        ++$reads;check($mid===$p['target_mid'] && $channel===MAIN_MAX,'same historical MID');
        return ['message'=>['timestamp'=>$p['target_ms']],'snapshot'=>['post_url'=>$p['target_url'],'text'=>$p['caption'],'attachments'=>[['provider'=>'max','type'=>'image','photo_id'=>'19']]]];
    };
    maxEditBodyOnce($log,$p,$proof,$send,$read);
    check($calls===1 && $reads===1,'one edit and a matching readback after lost reply');
    $wrong=function($mid,$channel) use ($read) { $snap=$read($mid,$channel);$snap['snapshot']['attachments'][0]['photo_id']='20';return $snap; };
    check(refuses(fn()=>maxEditBodyOnce($log,$p,$proof,$send,$wrong),'updated_text_photo_or_history_unconfirmed'),'ambiguous edit held');
    check($calls===2 && $reads===2,'mismatched readback does not replay');
    fclose($log);
} finally {unlink($temp);}
// The same kind of exclusive lock used by checkout sync must exclude the native writer.
$leasePath=tempnam(sys_get_temp_dir(),'max-editor-lease-');
$installer=fopen($leasePath,'rb');
$writer=null;
try {
    check(flock($installer,LOCK_EX|LOCK_NB),'fixture installer lock');
    check(refuses(fn()=>maxEditBatchLease($leasePath,true),'editor_busy'),'installer excludes writer');
    check(flock($installer,LOCK_UN),'release fixture installer lock');
    $writer=maxEditBatchLease($leasePath,true);
    check(!flock($installer,LOCK_EX|LOCK_NB),'writer excludes checkout switch');
    rename($leasePath,$leasePath.'.previous');
    touch($leasePath);
    check(refuses(fn()=>maxEditAssertLeaseIdentity($writer,$leasePath),'editor_lock_unavailable'),
        'replaced journal cannot authorize writing');
} finally {
    if (is_resource($writer)) fclose($writer);
    fclose($installer);
    if (file_exists($leasePath.'.previous')) unlink($leasePath.'.previous');
    if (file_exists($leasePath)) unlink($leasePath);
}
$albumPhotos = [
    ['provider'=>'max','type'=>'image','photo_id'=>'11'],
    ['provider'=>'max','type'=>'image','photo_id'=>'22'],
    ['provider'=>'max','type'=>'image','photo_id'=>'33'],
];
$albumCaption = 'Same hotel in the existing photo album';
$albumMarkup = [['type'=>'strong','from'=>0,'length'=>10]];
$albumUrl = 'https://max.ru/anytour/AZ_bV9KmN9s';
$albumRead = ['message'=>['timestamp'=>1234],
    'snapshot'=>['text'=>$albumCaption,'markup'=>$albumMarkup,'attachments'=>$albumPhotos,'post_url'=>$albumUrl]];
$albumPlan = ['kind'=>'same_hotel_album_button',
    'target_caption_sha256'=>hash('sha256', $albumCaption),
    'target_markup_sha256'=>hash('sha256', maxEditJson($albumMarkup))];
$albumProof = ['target_ms'=>1234,'target_url'=>$albumUrl,'target_photo_ids'=>['11','22','33']];
maxEditValidatePost($albumRead, $albumProof, $albumPlan);
$wrongOrder = $albumRead;
$wrongOrder['snapshot']['attachments'] = array_reverse($albumPhotos);
check(refuses(fn()=>maxEditValidatePost($wrongOrder,$albumProof,$albumPlan),'updated_text_photo_or_history_unconfirmed'),
    'a button-only edit must preserve every photo in order');
$wrongMarkup = $albumRead;
$wrongMarkup['snapshot']['markup'] = [];
check(refuses(fn()=>maxEditValidatePost($wrongMarkup,$albumProof,$albumPlan),'updated_text_photo_or_history_unconfirmed'),
    'a button-only edit must preserve the native caption markup');

require_once dirname(__DIR__).'/integrations/ChannelPostIncomingAdapter.php';
$originalMixed = $albumRead;
$originalMixed['snapshot']['text'] = 'Туры в Same Hotel Resort на удобные даты';
$originalMixed['snapshot']['attachments'] = [
    ['provider'=>'max', 'type'=>'image', 'photo_id'=>'11'],
    ['provider'=>'max', 'type'=>'video', 'video_id'=>'876', 'token'=>'old-video-token'],
];
$originalMixedPlan = [
    'kind'=>'same_hotel_media_button', 'hotel_name'=>'Same Hotel Resort', 'target_media'=>['image','video'],
    'target_ms'=>1234, 'target_url'=>$albumUrl,
    'target_caption_sha256'=>hash('sha256', $originalMixed['snapshot']['text']),
    'target_fingerprint'=>ChannelPostIncomingAdapter::contentFingerprint($originalMixed['snapshot']),
    'target_media_order_sha256'=>hash('sha256', maxEditJson([['image','11'],['video','876']])),
] + array_diff_key($albumPlan, ['kind'=>true]);
$ordered = maxEditRequireMediaPreimage($originalMixed, $originalMixedPlan);
$legacyMarkup = $originalMixed;
$legacyMarkup['snapshot']['markup'] = [['type'=>'link','from'=>0,'length'=>4,'url'=>'https://max.ru/anytour/Поездка']];
$legacyMarkupPlan = array_replace($originalMixedPlan, [
    'target_fingerprint'=>ChannelPostIncomingAdapter::contentFingerprint($legacyMarkup['snapshot']),
    'target_markup_sha256'=>hash('sha256', json_encode($legacyMarkup['snapshot']['markup'], JSON_THROW_ON_ERROR)),
]);
check($legacyMarkupPlan['target_markup_sha256'] !== hash('sha256', maxEditJson($legacyMarkup['snapshot']['markup']))
    && maxEditRequireMediaPreimage($legacyMarkup, $legacyMarkupPlan) === $ordered,
    'accept original native markup with legacy JSON escaping');
$changedLegacyMarkup = $legacyMarkup;
$changedLegacyMarkup['snapshot']['markup'][0]['length'] = 5;
$legacyMarkupPlan['target_fingerprint'] = ChannelPostIncomingAdapter::contentFingerprint($changedLegacyMarkup['snapshot']);
check(refuses(fn()=>maxEditRequireMediaPreimage($changedLegacyMarkup,$legacyMarkupPlan), 'original_media_preimage_changed'),
    'reject an actual native markup change even with a matching separate fingerprint');
$originalMixedProof = ['target_ms'=>1234, 'target_url'=>$albumUrl, 'target_media_ids'=>$ordered];
$differentHotel = array_replace($originalMixedPlan, ['hotel_name'=>'Different Resort']);
check(refuses(fn()=>maxEditRequireMediaPreimage($originalMixed,$differentHotel), 'original_media_preimage_changed'),
    'an authenticated post still has to name the correct hotel');
$rotated = $originalMixed;
$rotated['snapshot']['attachments'][1]['token'] = 'new-video-token';
check(maxEditRequireMediaPreimage($rotated, $originalMixedPlan) === $ordered, 'rotated tokens retain the original stable clip');
maxEditValidatePost($rotated, $originalMixedProof, $originalMixedPlan);
$captionPlan = array_replace($originalMixedPlan, ['kind'=>'same_hotel_media_caption',
    'caption'=>"Same Hotel Resort · Beach & family — guest's choice"]);
$captionInput = $rotated;
$captionInput['snapshot']['attachments'][0]['token'] = 'original-photo-token';
$payload = maxEditReviewedMediaBody(maxEditMediaCaptionAttachments($captionInput, $captionPlan),
    $captionPlan, 'https://max.ru/'.MAX_BOT.'?start=p_'.str_repeat('a',24));
$noToken = $captionInput;
unset($noToken['snapshot']['attachments'][0]['token']);
check(refuses(fn()=>maxEditMediaCaptionAttachments($noToken,$captionPlan),'reviewed_media_token_unavailable'),
    'missing reusable native photo token holds before creating a write intent');
check($payload['text'] === 'Same Hotel Resort · Beach &amp; family — guest&#039;s choice'
    && array_column($payload['attachments'], 'type') === ['image','video','inline_keyboard']
    && $payload['attachments'][0]['payload']['token'] === 'original-photo-token'
    && $payload['attachments'][1]['payload']['token'] === 'new-video-token'
    && $payload['attachments'][2]['payload']['buttons'][0][0]['text'] === 'Рассчитать на мои даты',
    'one caption-plus-button payload preserves the exact original photo and clip in order');
$buttonOnlyPlan = $mixed['ready'][241]['plan'];
$buttonOnly = maxEditReviewedMediaBody([['type'=>'video','payload'=>['token'=>'original-clip']]],
    $buttonOnlyPlan, 'https://max.ru/'.MAX_BOT.'?start=p_'.str_repeat('a',24));
check(array_keys($buttonOnly) === ['attachments']
    && array_column($buttonOnly['attachments'], 'type') === ['video','inline_keyboard']
    && $buttonOnly['attachments'][0]['payload']['token'] === 'original-clip'
    && $buttonOnly['attachments'][1]['payload']['buttons'][0][0]['text'] === MAX_REVIEWED_MEDIA_CTA,
    'scoped one-video button payload preserves the caption and reuses the clip');
$afterCaption = $rotated;
$afterCaption['snapshot']['text'] = $captionPlan['caption'];
$afterCaption['snapshot']['markup'] = [];
maxEditValidatePost($afterCaption, $originalMixedProof, $captionPlan);
check(refuses(fn()=>maxEditValidatePost($rotated,$originalMixedProof,$captionPlan), 'updated_text_photo_or_history_unconfirmed'),
    'a stale original caption does not prove a completed media-caption update');
$wrongClip = $originalMixed;
$wrongClip['snapshot']['attachments'][1]['video_id'] = '877';
check(refuses(fn()=>maxEditValidatePost($wrongClip,$originalMixedProof,$originalMixedPlan),
    'updated_text_photo_or_history_unconfirmed'), 'reject a substituted clip after the write');
$withoutStableId = $originalMixed;
unset($withoutStableId['snapshot']['attachments'][1]['video_id']);
check(refuses(fn()=>maxEditRequireMediaPreimage($withoutStableId,$originalMixedPlan), 'native_media_id_unconfirmed'),
    'a video token alone cannot identify the original clip');
$foreignKeyboard = $originalMixed;
$foreignKeyboard['snapshot']['keyboard'] = [[['text'=>'Other button']]];
check(refuses(fn()=>maxEditRequireMediaPreimage($foreignKeyboard,$originalMixedPlan), 'original_media_preimage_changed'),
    'stop before replacing a concurrently added keyboard');

$authorizedReview = [
    'kind'=>'same_hotel_media_button',
    'hotel'=>129406,
    'target_mid'=>'mid.ffffc1752b045fed01a0e7baac280aa0',
    'target_media'=>['video'],
    'target_fingerprint'=>'4eff4b2ed0b4cf72c4bf2afb90639291904bd408fb376ada891fcd6e2a33952a',
];
check(maxEditPreservesApprovedReview($authorizedReview), 'the owner-authorized unchanged review may preserve media and add a button');
$approvedNewReviews = [
    [
        'kind'=>'same_hotel_media_button',
        'hotel'=>1712,
        'target_mid'=>'mid.ffffc1752b045fed019fa7b14aea5ee5',
        'target_media'=>['image'],
        'target_fingerprint'=>'bf2c5db1520ff37300099576ee9882f21a9685194e1c7b308cbdad3a5843d3d2',
    ],
    [
        'kind'=>'same_hotel_media_button',
        'hotel'=>1154,
        'target_mid'=>'mid.ffffc1752b045fed019cbd888a39056f',
        'target_media'=>['video'],
        'target_fingerprint'=>'8eb2daf3c8ed585da16bca579b1096ff54f861142c1541a1c2ddbe32595fca5c',
    ],
];
foreach ($approvedNewReviews as $review) {
    check(maxEditPreservesApprovedReview($review),
        'each owner-authorized same-hotel review keeps its exact MID, media and preimage');
    check(!maxEditPreservesApprovedReview(array_replace($review,['hotel'=>999999])),
        'an approved review cannot be rebound to another hotel');
    check(!maxEditPreservesApprovedReview(array_replace($review,['target_mid'=>$authorizedReview['target_mid']])),
        'an approved review cannot be moved to another MID');
}
foreach ([
    ['kind'=>'same_hotel_media_caption'],
    ['hotel'=>129405],
    ['target_mid'=>'mid.ffffc1752b045fed01a0e7baac280aa1'],
    ['target_media'=>['image','video']],
    ['target_fingerprint'=>str_repeat('f',64)],
] as $change) {
    check(!maxEditPreservesApprovedReview(array_replace($authorizedReview,$change)),
        'authorization cannot move to another hotel, post, media, preimage or edit kind');
}

$authorizedImageSnapshot = ['attachments'=>[
    ['provider'=>'max','type'=>'image','photo_id'=>'11'],
]];
check(maxEditOrderedVideoMedia($authorizedImageSnapshot, true) === [['image','11']],
    'the exact authorized review may preserve its one original image');
check(refuses(fn()=>maxEditOrderedVideoMedia($authorizedImageSnapshot), 'unapproved_target_media'),
    'ordinary media-button plans still require a video');

$turuncPlan = [
    'kind'=>'same_hotel_media_button',
    'hotel'=>1712,
    'hotel_name'=>'Turunc Hotel',
    'target_mid'=>'mid.ffffc1752b045fed019fa7b14aea5ee5',
    'target_ms'=>1785224841962,
    'target_url'=>'https://max.ru/anytour/AZ-nsUrqXuU',
    'target_fingerprint'=>'bf2c5db1520ff37300099576ee9882f21a9685194e1c7b308cbdad3a5843d3d2',
    'source_publication'=>1029,
    'source_version'=>12974,
    'source_content_hash'=>str_repeat('a',64),
    'source_mid'=>'mid.ffffb6caf0606fed01a1b7b0423f3689',
    'source_url'=>'https://max.ru/channel_anytour/AaG3sEI_Nok',
    'caption'=>'',
    'target_media'=>['image'],
    'target_media_order_sha256'=>str_repeat('b',64),
    'target_caption_sha256'=>str_repeat('c',64),
    'target_markup_sha256'=>str_repeat('d',64),
];
$turuncBytes=maxEditJson($turuncPlan);
$turuncApproval=['sha256'=>hash('sha256',$turuncBytes),'plan'=>$turuncPlan];
$turuncFile=tempnam(sys_get_temp_dir(),'max-turunc-plan-');
try {
    file_put_contents($turuncFile,$turuncBytes);
    check(maxEditPlan($turuncFile,$turuncApproval['sha256'],$turuncApproval)['target_media']===['image'],
        'the exact authorized Turunc image plan passes the reviewed plan fence');
    $wrongTurunc=$turuncPlan;
    $wrongTurunc['target_fingerprint']=str_repeat('f',64);
    $wrongBytes=maxEditJson($wrongTurunc);
    $wrongApproval=['sha256'=>hash('sha256',$wrongBytes),'plan'=>$wrongTurunc];
    file_put_contents($turuncFile,$wrongBytes);
    check(refuses(fn()=>maxEditPlan($turuncFile,$wrongApproval['sha256'],$wrongApproval),'unapproved_target_media'),
        'another image preimage cannot use the exact Turunc exception');
} finally {
    unlink($turuncFile);
}

$heldPhotoRows = [
    [
        'state'=>'first_edit_started', 'plan_sha256'=>$turuncApproval['sha256'],
        'installed_sha'=>'fca56435f1979e81c810a728fd6b80880cbb54b5',
        'target_mid'=>$turuncPlan['target_mid'], 'target_fingerprint'=>$turuncPlan['target_fingerprint'],
        'hotel_id'=>1712,
    ],
    ['state'=>'original_media_verified', 'media_writes'=>0],
    [
        'state'=>'held_no_retry', 'reason'=>'reviewed_max_media_hotel_invalid',
        'target_mid'=>$turuncPlan['target_mid'], 'new_posts'=>0, 'ad_writes'=>0,
    ],
];
$heldPhotoBytes=implode("\n",array_map('maxEditJson',$heldPhotoRows))."\n";
$heldPhotoHash=hash('sha256',$heldPhotoBytes);
maxEditVerifyHeldPhotoReceipt($heldPhotoBytes,$heldPhotoHash,$turuncApproval['sha256'],$turuncPlan);
check(refuses(fn()=>maxEditVerifyHeldPhotoReceipt($heldPhotoBytes,$heldPhotoHash,str_repeat('e',64),$turuncPlan),
    'reviewed_photo_hold_outcome_unconfirmed'), 'an old held receipt must belong to this same plan');
check(refuses(fn()=>maxEditVerifyHeldPhotoReceipt($heldPhotoBytes,str_repeat('e',64),$turuncApproval['sha256'],$turuncPlan),
    'reviewed_photo_hold_digest_changed'), 'recovery must match the admitted original receipt bytes');
$heldPhotoRows[2]['publication_id']=4237;
$uncertainPhotoBytes=implode("\n",array_map('maxEditJson',$heldPhotoRows))."\n";
check(refuses(fn()=>maxEditVerifyHeldPhotoReceipt($uncertainPhotoBytes,hash('sha256',$uncertainPhotoBytes),
    $turuncApproval['sha256'],$turuncPlan),'reviewed_photo_hold_outcome_unconfirmed'),
    'a receipt naming a publication is outside the unstarted photo recovery');
$extendedReceipt=$heldPhotoBytes.maxEditJson(['state'=>'existing_message_button_check_started'])."\n";
check(refuses(fn()=>maxEditVerifyHeldPhotoReceipt($extendedReceipt,hash('sha256',$extendedReceipt),
    $turuncApproval['sha256'],$turuncPlan),'reviewed_photo_hold_has_unverified_steps'),
    'a later write stage prevents recovery');

$royalAtlantisReview = [
    'kind'=>'same_hotel_media_button', 'hotel'=>121821,
    'target_mid'=>'mid.ffffc1752b045fed019fe69b01e37904', 'target_media'=>['video'],
    'target_fingerprint'=>'253739a082ecea76abe680f147128758ef3725014763b24092e092148cdb2962',
];
check(maxEditPreservesApprovedReview($royalAtlantisReview), 'The exact Royal Atlantis Icon video review keeps its original body');
check(!maxEditPreservesApprovedReview(array_replace($royalAtlantisReview, ['target_fingerprint'=>str_repeat('f',64)])),
    'A changed Royal Atlantis Icon review must be reviewed again');

require_once __DIR__.'/../tools/direct_demand/operations/max-existing-photo/restore_sunny_days_context.php';
$sunnyOriginal=['post_url'=>SUNNY_MAX_URL,'metadata'=>[
    'hotel_catalog_id'=>473,'logical_id'=>'commercial-main-hotel-473-v1']];
$sunnyCurrent=['post_url'=>'','text'=>'Current native caption','attachments'=>[['type'=>'image']],
    'metadata'=>['source_revision_ms'=>'1779365056644']];
$sunnyRestored=sunnyDaysContextSnapshot($sunnyOriginal,$sunnyCurrent);
check($sunnyRestored['metadata']===['source_revision_ms'=>'1779365056644','hotel_catalog_id'=>473,
    'logical_id'=>'commercial-main-hotel-473-v1'] && $sunnyRestored['post_url']===SUNNY_MAX_URL
    && $sunnyRestored['text']===$sunnyCurrent['text'] && $sunnyRestored['attachments']===$sunnyCurrent['attachments'],
    'restoring the Sunny Days hotel context retains the current MAX body and identity clock');
$otherHotel=$sunnyCurrent;
$otherHotel['metadata']['hotel_catalog_id']=475;
check(refuses(fn()=>sunnyDaysContextSnapshot($sunnyOriginal,$otherHotel),'sunny_context_preimage_changed'),
    'a current hotel binding is never overwritten by the exact Sunny Days repair');

echo "MAX seven input, publisher lease and no-replay source regression passed\n";
