<?php
declare(strict_types=1);
require __DIR__.'/monitor-price-contract.php';
$cases=0;
function check(bool $ok,string $label):void {global $cases;if(!$ok)throw new RuntimeException($label);$cases++;}
function rejects(callable $fn,string $reason):void {try{$fn();}catch(RuntimeException $e){check($e->getMessage()===$reason,'wrong_failure:'.$e->getMessage());return;}throw new RuntimeException('not_rejected:'.$reason);}
$now=1794409200;$iso=static fn(int $t):string=>gmdate('Y-m-d\TH:i:s\Z',$t);
$offer=['recordId'=>str_repeat('a',64),'tourvisorHotelId'=>1183,'price'=>148090,'tourId'=>'tour-one','departureId'=>1,'departureDate'=>'2027-04-04','nights'=>5,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','roomType'=>'стандартный номер','mealId'=>7,'currentPriceVerified'=>false,'fullPackagePriceVerified'=>false,'availabilityVerified'=>false,'fuelIncluded'=>null,'source'=>'scheduled_monitor','priceKind'=>'listing_observation','ageSecondsAtExport'=>7200,'expiresAt'=>$iso($now+900)];
$snapshot=['format'=>'anytour-hotel-monitor-prices-v1','identityNamespace'=>'tourvisor','source'=>'scheduled_monitor','observationWindowHours'=>24,'supplierRequests'=>0,'writes'=>0,'timeBasis'=>'database-relative; stored observation timezone is not asserted','sourceUrl'=>'https://anytoour.ru/data/hotel-monitor-prices-read-v1.php?tourvisorHotelIds%5B%5D=1183','generatedAt'=>$iso($now),'scope'=>['tourvisorHotelIds'=>[1183],'departureId'=>1,'adults'=>2,'childrenCount'=>0,'currency'=>'RUB','nightsFrom'=>5,'nightsTo'=>14,'dateFrom'=>'2026-11-12','dateTo'=>'2027-10-31'],'item'=>['tourvisorHotelId'=>1183,'state'=>'observed','offers'=>[$offer],'coverage'=>['searchWindowsComplete'=>false]]];
$price=monitor_price_observation($snapshot,1183,$now);
check($price['price']===148090&&$price['offer']['tourId']==='tour-one'&&$price['availability_verified']===false,'minimum_exact_without_quote');
check($price['fuel_added_separately']===false,'no_fuel_surcharge_added');
check(monitor_price_operation($price)===monitor_price_operation(monitor_price_observation($snapshot,1183,$now+10)),'stable_operation');
$text="✈️ Туры в Отель\n\n💰 От 148 090 ₽ за двоих\n✈️ Вылет из Москвы 04.04.2027 · 5 ночей\n👥 2 взрослых\n🛏 стандартный номер\n🍽 Всё включено\nЦена найдена мониторингом 11.11.2026.\n\nУзнать стоимость тура";
monitor_price_validate_text($text,$price);check(true,'valid_caption');
foreach(['identityNamespace'=>'anex','supplierRequests'=>1,'observationWindowHours'=>48] as $k=>$v){$bad=$snapshot;$bad[$k]=$v;rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_source_invalid');}
foreach(['https://user@anytoour.ru/data/hotel-monitor-prices-read-v1.php','https://example.org/data/hotel-monitor-prices-read-v1.php'] as $url){$bad=$snapshot;$bad['sourceUrl']=$url;rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_source_url_invalid');}
rejects(fn()=>monitor_price_observation($snapshot,1173,$now),'monitor_identity_invalid');
$bad=$snapshot;$bad['scope']['departureId']=2;rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_scope_invalid');
foreach(['currentPriceVerified','fullPackagePriceVerified','availabilityVerified'] as $k){$bad=$snapshot;$bad['item']['offers'][0][$k]=true;rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_verification_claim_invalid');}
$bad=$snapshot;$bad['item']['offers'][0]['fuelIncluded']=true;rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_price_basis_invalid');
$bad=$snapshot;$bad['item']['offers'][0]['nights']=1;rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_terms_invalid');
$bad=$snapshot;$bad['item']['offers'][0]['departureDate']='2027-02-30';rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_departure_invalid');
$bad=$snapshot;$bad['item']['offers'][]=array_replace($offer,['recordId'=>str_repeat('b',64),'price'=>140000]);rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_price_invalid');
rejects(fn()=>monitor_price_observation($snapshot,1183,$now+901),'monitor_price_expired');
check(monitor_price_observation($snapshot,1183,$now+901,false)['price']===148090,'confirmed_receipt_survives_transport_expiry');
rejects(fn()=>monitor_price_observation($snapshot,1183,$now+86400,false),'monitor_price_expired');

// The new observation window does not rewrite old receipts or extend export freshness.
$snapshot36=$snapshot;$snapshot36['observationWindowHours']=36;
check(monitor_price_observation($snapshot36,1183,$now)===$price,'window_change_preserves_price_shape_and_identity');
foreach([0,25,48,'36',36.0,null] as $window){
    $bad=$snapshot36;$bad['observationWindowHours']=$window;
    rejects(fn()=>monitor_price_observation($bad,1183,$now),'monitor_source_invalid');
}
$thirtyHours=$snapshot36;$thirtyHours['item']['offers'][0]['ageSecondsAtExport']=108000;
check(monitor_price_observation($thirtyHours,1183,$now)['observed_at']===$iso($now-108000),'new_window_accepts_thirty_hour_observation');
$legacyThirtyHours=$thirtyHours;$legacyThirtyHours['observationWindowHours']=24;
rejects(fn()=>monitor_price_observation($legacyThirtyHours,1183,$now,false),'monitor_price_expired');
foreach([[24,86399],[36,129599]] as [$window,$lastValidAge]){
    $edge=$snapshot;$edge['observationWindowHours']=$window;
    $edge['item']['offers'][0]['ageSecondsAtExport']=$lastValidAge;
    $edge['item']['offers'][0]['expiresAt']=$iso($now+1);
    check(monitor_price_observation($edge,1183,$now)['observed_at']===$iso($now-$lastValidAge),'last_valid_second_'.$window);
    rejects(fn()=>monitor_price_observation($edge,1183,$now+1,false),'monitor_price_expired');
    $tooLong=$edge;$tooLong['item']['offers'][0]['expiresAt']=$iso($now+2);
    rejects(fn()=>monitor_price_observation($tooLong,1183,$now),'monitor_price_expired');
    foreach([$lastValidAge+1,$lastValidAge+2] as $expiredAge){
        $expired=$edge;$expired['item']['offers'][0]['ageSecondsAtExport']=$expiredAge;
        $expired['item']['offers'][0]['expiresAt']=$iso($now);
        rejects(fn()=>monitor_price_observation($expired,1183,$now,false),'monitor_price_expired');
    }
}
check(monitor_price_observation($snapshot36,1183,$now+899)===$price,'new_window_export_last_valid_second');
rejects(fn()=>monitor_price_observation($snapshot36,1183,$now+900),'monitor_price_expired');
check(monitor_price_observation($snapshot36,1183,$now+900,false)===$price,'confirmed_receipt_keeps_existing_transport_exception');
$tooLong=$snapshot36;$tooLong['item']['offers'][0]['expiresAt']=$iso($now+901);
rejects(fn()=>monitor_price_observation($tooLong,1183,$now),'monitor_price_expired');
$reexported=$snapshot36;$reexported['generatedAt']=$iso($now+1200);
$reexported['item']['offers'][0]['ageSecondsAtExport']=8400;$reexported['item']['offers'][0]['expiresAt']=$iso($now+2100);
$reexportedPrice=monitor_price_observation($reexported,1183,$now+1200);
check($reexportedPrice['observed_at']===$price['observed_at']&&monitor_price_operation($reexportedPrice)===monitor_price_operation($price),'reexport_preserves_source_time_and_operation');
rejects(fn()=>monitor_price_observation($snapshot36,1183,$now+1200),'monitor_price_expired');
foreach(['148 090'=>'149 090','5 ночей'=>'7 ночей','Всё включено'=>'Завтраки'] as $old=>$new)rejects(fn()=>monitor_price_validate_text(str_replace($old,$new,$text),$price),'monitor_text_conditions_mismatch');
rejects(fn()=>monitor_price_validate_text($text."\nУзнать стоимость тура",$price),'monitor_text_conditions_mismatch');
rejects(fn()=>monitor_price_validate_text($text.str_repeat('я',1100),$price),'monitor_caption_too_long');
$binding=['tourvisor_hotel_id'=>1183,'posts'=>['max'=>'https://max.ru/channel_anytour/existing','telegram'=>'https://t.me/any_toour/316'],'offer_ids'=>['max'=>'max_opaque_native','telegram'=>'tg_opaque_native'],'destinations'=>['max'=>'https://max.ru/bot?startapp=retained_tracking','telegram'=>'https://t.me/any_toour/316']];
$journal=['complete'=>true,'operation'=>monitor_price_operation($price),'manifest_hash'=>str_repeat('c',64),'monitor_snapshot'=>$snapshot,'feed_binding'=>$binding,'posts'=>[]];
foreach(['max','telegram'] as $platform){$t=$text.($platform==='telegram'?"\nФото и особенности отеля.":'');$journal['posts'][$platform]=['state'=>'confirmed','receipt'=>['platform'=>$platform,'state'=>'sent','existing_message_reused'=>true,'body_photo_button_verified'=>true,'monitor_price'=>$price,'text'=>$t,'text_sha256'=>hash('sha256',$t),'post_url'=>$binding['posts'][$platform]]];}
$binding['operation']=$journal['operation'];$binding['manifest_hash']=$journal['manifest_hash'];
$update=monitor_price_confirmed_journal($journal,$binding,$now);check(count($update['receipts'])===2,'both_platform_receipts');
check(monitor_price_confirmed_journal($journal,$binding,$now+79199)===$update,'legacy_confirmed_journal_before_original_expiry');
rejects(fn()=>monitor_price_confirmed_journal($journal,$binding,$now+79200),'monitor_price_expired');
$journal36=$journal;$journal36['monitor_snapshot']=$snapshot36;
check(monitor_price_confirmed_journal($journal36,$binding,$now+122399)===$update,'new_window_keeps_exact_confirmed_receipt_shape');
rejects(fn()=>monitor_price_confirmed_journal($journal36,$binding,$now+122400),'monitor_price_expired');
$bad=$journal;$bad['complete']=false;rejects(fn()=>monitor_price_confirmed_journal($bad,$binding,$now),'monitor_posts_not_confirmed');
$bad=$journal;unset($bad['posts']['telegram']);rejects(fn()=>monitor_price_confirmed_journal($bad,$binding,$now),'monitor_posts_not_confirmed');
$bad=$journal;$bad['posts']['max']['state']='edit_started';rejects(fn()=>monitor_price_confirmed_journal($bad,$binding,$now),'monitor_receipt_mismatch');
$bad=$journal;$bad['posts']['max']['receipt']['text'].='changed';rejects(fn()=>monitor_price_confirmed_journal($bad,$binding,$now),'monitor_receipt_mismatch');
$bad=$binding;$bad['offer_ids']['max']='max_wrong_hotel';rejects(fn()=>monitor_price_confirmed_journal($journal,$bad,$now),'monitor_feed_binding_changed');
$tv2458Original = [
    'tourvisor_hotel_id'=>2458,
    'offer_ids'=>['telegram'=>'tg_2458','max'=>'max_2458'],
    'posts'=>['telegram'=>'https://t.me/any_toour/686','max'=>'https://max.ru/example'],
    'destinations'=>['telegram'=>'https://t.me/any_toour/686','max'=>'https://max.ru/example'],
    'operation'=>'commercial-monitor-price-h2458-9e05cc0ad6b5dcf866ab5db7f42a81961a2dfbf04845b4627868165f2552201f',
    'manifest_hash'=>'0d6087ce9a9d1d07704b2d9afd84703eb56f79d73cc2adf051f57b5ce4ff9e23',
];
$tv2458Expected = $tv2458Original;
$tv2458Expected['destinations']['telegram'] = 'https://t.me/anytour/1272';
$tv2458Recovered = monitor_price_tv2458_recovery_binding($tv2458Original);
check($tv2458Recovered === $tv2458Expected, 'tv2458_preserves_original_operation_and_native_posts');
check(monitor_price_tv2458_recovery_binding($tv2458Recovered) === null, 'tv2458_cannot_redirect_twice');
foreach (['tourvisor_hotel_id'=>2459,'operation'=>'wrong','manifest_hash'=>str_repeat('f',64)] as $field=>$value) {
    check(monitor_price_tv2458_recovery_binding(array_replace($tv2458Original,[$field=>$value])) === null,
        'tv2458_rejects_changed_'.$field);
}
$tv2458Xml='<yml_catalog date="2026-12-10 16:00"><shop><offers><offer id="tg_2458"><url>https://t.me/anytour/1272</url><description>Old</description></offer></offers></shop></yml_catalog>';
$tv2458Update=['binding'=>$tv2458Recovered,'price'=>['price'=>123456],'receipts'=>['telegram'=>['text'=>'Confirmed price']]];
check(str_contains(monitor_price_render_feed($tv2458Xml,[$tv2458Update],'hotel-posts-telegram.xml',$now),'<price>123456</price>'),
    'tv2458_original_receipt_renders_only_at_approved_destination');
rejects(fn()=>monitor_price_render_feed(str_replace('/1272','/1273',$tv2458Xml),[$tv2458Update],'hotel-posts-telegram.xml',$now),
    'monitor_feed_destination_changed');
$tv50261Original = [
    'tourvisor_hotel_id'=>50261,
    'offer_ids'=>['telegram'=>'tg_50261','max'=>'max_50261'],
    'posts'=>['telegram'=>'https://t.me/any_toour/713','max'=>'https://max.ru/channel_anytour/AaHppGIuEp4'],
    'destinations'=>['telegram'=>'https://t.me/any_toour/713','max'=>'https://max.ru/example'],
    'operation'=>'commercial-monitor-price-h50261-b75055b01e24e6d3f5674560bc9b6226f629739849c1f4d612336b95c358c854',
    'manifest_hash'=>'07960a85bbbb232820c1f1cc0451726967b817eda1658d4e63acaa27546569da',
];
$tv50261Expected = $tv50261Original;
$tv50261Expected['destinations']['telegram'] = 'https://t.me/anytour/1725';
$tv50261Recovered = monitor_price_tv50261_recovery_binding($tv50261Original);
check($tv50261Recovered === $tv50261Expected, 'tv50261_preserves_original_operation_and_native_posts');
check(monitor_price_tv50261_recovery_binding($tv50261Recovered) === null, 'tv50261_cannot_redirect_twice');
foreach (['tourvisor_hotel_id'=>50262,'operation'=>'wrong','manifest_hash'=>str_repeat('f',64)] as $field=>$value) {
    check(monitor_price_tv50261_recovery_binding(array_replace($tv50261Original,[$field=>$value])) === null,
        'tv50261_rejects_changed_'.$field);
}
$tv50261Xml='<yml_catalog date="2026-12-10 18:00"><shop><offers><offer id="tg_50261"><url>https://t.me/anytour/1725</url><description>Old</description></offer></offers></shop></yml_catalog>';
$tv50261Update=['binding'=>$tv50261Recovered,'price'=>['price'=>123456],'receipts'=>['telegram'=>['text'=>'Confirmed price']]];
check(str_contains(monitor_price_render_feed($tv50261Xml,[$tv50261Update],'hotel-posts-telegram.xml',$now),'<price>123456</price>'),
    'tv50261_original_receipt_renders_only_at_approved_destination');
rejects(fn()=>monitor_price_render_feed(str_replace('/1725','/1726',$tv50261Xml),[$tv50261Update],'hotel-posts-telegram.xml',$now),
    'monitor_feed_destination_changed');
(static function (int $now): void {
    foreach ([
        [2490, 'https://t.me/any_toour/685', 'https://t.me/anytour/912',
            'commercial-monitor-price-h2490-174fa0be38ece44f62884e9fed991eaa352d02be2165b5a50c76e4f0a12459b3',
            'bb91b009207777b593ed699c986747674c7fa8b25186173538ecedd675e7c5f4'],
        [2588, 'https://t.me/any_toour/689', 'https://t.me/anytour/346',
            'commercial-monitor-price-h2588-22c3be001f9b169a74b963d8082000099a57dcc2ce6ab747980ce51f09592466',
            '2526857ff3660e09ee413c66c96994f70877e105c1543144031d2a4bdcd1b1cb'],
        [32322, 'https://t.me/any_toour/682', 'https://t.me/anytour/1603',
            'commercial-monitor-price-h32322-7fae2edc297f5b8e1c22587d348d6c50111a93b70b85e0e24d04c98783652d07',
            '0fde8c88129a51af31b385ae335a9e4ee368d6bac30e14bbc0006bc12c31005d'],
    ] as [$id, $previous, $destination, $operation, $manifest]) {
        $original = [
            'tourvisor_hotel_id' => $id,
            'offer_ids' => ['telegram' => 'tg_'.$id, 'max' => 'max_'.$id],
            'posts' => ['telegram' => $previous, 'max' => 'https://max.ru/example-post'],
            'destinations' => ['telegram' => $previous, 'max' => 'https://max.ru/example-feed'],
            'operation' => $operation,
            'manifest_hash' => $manifest,
        ];
        $expected = $original;
        $expected['destinations']['telegram'] = $destination;
        check(monitor_price_pending_transfer_recovery_binding($original) === $expected, 'pending_transfer_preserves_receipt_'.$id);
        check(monitor_price_pending_transfer_recovery_binding($expected) === null, 'pending_transfer_cannot_redirect_twice_'.$id);
        foreach (['tourvisor_hotel_id' => (string)$id, 'operation' => 'other', 'manifest_hash' => str_repeat('f',64)] as $field => $value) {
            check(monitor_price_pending_transfer_recovery_binding(array_replace($original, [$field => $value])) === null,
                'pending_transfer_rejects_'.$field.'_'.$id);
        }
        $xml = '<yml_catalog date="2026-12-10 18:00"><shop><offers><offer id="tg_'.$id.'"><url>'.$destination
            .'</url><description>Old</description></offer></offers></shop></yml_catalog>';
        $update = ['binding' => $expected, 'price' => ['price' => 123456], 'receipts' => ['telegram' => ['text' => 'Confirmed price']]];
        check(str_contains(monitor_price_render_feed($xml, [$update], 'hotel-posts-telegram.xml', $now), '<price>123456</price>'),
            'pending_transfer_renders_at_canonical_url_'.$id);
        rejects(fn()=>monitor_price_render_feed(str_replace($destination, $previous, $xml),[$update],'hotel-posts-telegram.xml',$now),
            'monitor_feed_destination_changed');
    }
})($now);

$other='<offer id="tg_other"><url>https://t.me/any_toour/999</url><picture>preserve.jpg</picture><description>Untouched</description></offer>';
$xml='<?xml version="1.0" encoding="UTF-8"?>'."\n".'<yml_catalog date="2026-11-11 00:00"><shop><currencies><currency id="RUB" rate="1"/></currencies><offers>';
foreach(['max','telegram'] as $platform)$xml.='<offer id="'.$binding['offer_ids'][$platform].'"><url><![CDATA['.$binding['destinations'][$platform].']]></url><picture>exact-photo.jpg</picture><description>Original</description></offer>';
$xml.=$other.'</offers></shop></yml_catalog>';
$next=monitor_price_render_feed($xml,[$update],'hotel-posts-all.xml',$now);
check(substr_count($next,'<price>148090</price>')===2&&substr_count($next,'<currencyId>RUB</currencyId>')===2,'same_feed_price');
check(str_contains($next,$other)&&substr_count($next,'exact-photo.jpg')===2,'untouched_offer_and_photos');
check(str_contains($next,'startapp=retained_tracking'),'tracking_preserved');
check(monitor_price_render_feed($next,[$update],'hotel-posts-all.xml',$now)===$next,'replay_exact_bytes');
check(substr_count(monitor_price_render_feed($xml,[$update],'hotel-posts-max.xml',$now),'<price>')===1,'max_file_scope');
$bad=str_replace('retained_tracking','changed_tracking',$xml);rejects(fn()=>monitor_price_render_feed($bad,[$update],'hotel-posts-all.xml',$now),'monitor_feed_destination_changed');
rejects(fn()=>monitor_price_render_feed('<!DOCTYPE x>'.$xml,[$update],'hotel-posts-all.xml',$now),'monitor_feed_invalid');
rejects(fn()=>monitor_price_render_feed($xml,[$update,$update],'hotel-posts-all.xml',$now),'monitor_feed_target_invalid');

// Preserve the accepted legacy closing sentence when adding a fresh price block.
$acceptedCta='✈️ Подберём подходящий номер и рассчитаем тур с перелётом на ваши даты.';
$legacyText=str_replace('Узнать стоимость тура',$acceptedCta,$text);
monitor_price_validate_text($legacyText,$price);check(true,'accepted_legacy_cta_preserved');
rejects(fn()=>monitor_price_validate_text($legacyText."\nУзнать стоимость тура",$price),'monitor_text_conditions_mismatch');
rejects(fn()=>monitor_price_validate_text(str_replace($acceptedCta,'',$legacyText),$price),'monitor_text_conditions_mismatch');

// Synthetic journal/transport fixtures use the five actual frozen roster identities.
// They are never persisted as production receipts and contain no actual start tokens.
$roster=json_decode(gzdecode(file_get_contents(__DIR__.'/monitor-price-expanded-roster-20261111.json.gz')),true,64,JSON_THROW_ON_ERROR)['rows'];
$legacyRows=array_values(array_filter($roster,static fn($r)=>array_key_exists('legacy_proof',$r)));
check(array_column($legacyRows,'tourvisor_hotel_id')===[310,469,498,1971,1981],'exact_legacy_five_scope');
foreach($legacyRows as $row){
    $binding=monitor_price_legacy_binding($row);$tv=$row['tourvisor_hotel_id'];
    check($binding['publisher_hotel_id']===$row['hotel_id'],'nullable_or_typed_role_preserved');
    $fixture=['operation'=>$binding['prior_price']['operation'],'manifest_hash'=>$binding['prior_price']['manifest_hash'],'configs'=>[],'posts'=>[],'complete'=>true];
    foreach(['max','telegram'] as $platform){
        $token='test-only-'.$platform.'-'.$tv;$button='https://example.invalid/'.$token;
        $row['legacy_proof']['contexts'][$platform]['start_payload_sha256']=hash('sha256',$token);
        $row['legacy_proof']['contexts'][$platform]['button_url_sha256']=hash('sha256',$button);
        $c=$row['legacy_proof']['contexts'][$platform];$r=array_intersect_key($c,array_flip(['publication_id','message_id','version_id','logical_id','source_key','post_url','photo_signature']));
        $r+=['platform'=>$platform,'state'=>'sent','body_photo_button_verified'=>true,'existing_message_reused'=>true,
            'text_sha256'=>$binding['prior_price']['text_sha256'],'button_url'=>$button];
        $fixture['posts'][$platform.':'.$binding['prior_price']['source_key']]=['state'=>'confirmed','receipt'=>$r];
    }
    $encode=static fn(array $v):string=>json_encode($v,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
    $raw=$encode($fixture);check(count(monitor_price_legacy_receipts($row,$raw))===2,'two_original_legacy_receipts');
    $bad=$row;$bad['hotel_id']=$tv;rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['hotel_id']=0;rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['hotel_id']=(string)($row['hotel_id']??'');rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['tourvisor_hotel_id']=9373;rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;unset($bad['legacy_proof']['publisher_hotel_id']);rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['legacy_proof']['publisher_hotel_id']=$tv===498?877:228;rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['original_publication_operation']='invented-original';rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['cover_sha256']=str_repeat('0',64);rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['legacy_proof']['prior_price']['operation']='../foreign';rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['legacy_proof']['prior_price']['source_key']='other';rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;unset($bad['legacy_proof']['contexts']['telegram']);rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['legacy_proof']['contexts']['max']['post_url'].='-foreign';rejects(fn()=>monitor_price_legacy_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$fixture;$bad['complete']=false;rejects(fn()=>monitor_price_legacy_receipts($row,$encode($bad)),'hook_legacy_source_unresolved_stop');
    $bad=$fixture;unset($bad['posts']['telegram:'.$binding['prior_price']['source_key']]);rejects(fn()=>monitor_price_legacy_receipts($row,$encode($bad)),'hook_legacy_source_unresolved_stop');
    $bad=$fixture;$bad['posts']['max:'.$binding['prior_price']['source_key']]['state']='UNKNOWN';rejects(fn()=>monitor_price_legacy_receipts($row,$encode($bad)),'hook_legacy_source_unresolved_stop');
    $bad=$fixture;$bad['manifest_hash']=str_repeat('0',64);rejects(fn()=>monitor_price_legacy_receipts($row,$encode($bad)),'canonical_original_receipt_mismatch');
    $bad=$fixture;$bad['operation'].='-other';rejects(fn()=>monitor_price_legacy_receipts($row,$encode($bad)),'canonical_original_receipt_mismatch');
    rejects(fn()=>monitor_price_legacy_receipts($row,rtrim($raw,"\n")),'hook_legacy_source_incomplete_stop');
    rejects(fn()=>monitor_price_legacy_receipts($row,"{broken}\n"),'hook_legacy_source_incomplete_stop');
    $bad=$fixture;$bad['complete']=false;rejects(fn()=>monitor_price_legacy_receipts($row,$raw.$encode($bad)),'hook_legacy_source_unresolved_stop');
    foreach(['logical_id','publication_id','message_id','post_url','photo_signature','text_sha256','button_url'] as $field){
        $bad=$fixture;$bad['posts']['max:'.$binding['prior_price']['source_key']]['receipt'][$field]=$field==='publication_id'?999999:'foreign';
        rejects(fn()=>monitor_price_legacy_receipts($row,$encode($bad)),'canonical_original_receipt_mismatch');
    }
    foreach(['max','telegram'] as $platform){
        $c=$row['legacy_proof']['contexts'][$platform];$token='test-only-'.$platform.'-'.$tv;$button='https://example.invalid/'.$token;
        $slot="💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]\n[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]\n\n";
        $caption=str_replace($slot,'',$row['templates'][$platform]);
        $p=['publication_id'=>$c['publication_id'],'version_id'=>$c['baseline_version_id'],'external_message_id'=>$c['message_id'],
            'project_key'=>'anytour','platform'=>$platform,'state'=>'sent','source_key'=>$c['source_key'],'start_payload'=>$token,
            'bot_key'=>$platform==='max'?'id9704048781_1_bot':'anyru_bot','channel_id'=>$platform==='max'?'-80492244209683':'-1002262666616',
            'snapshot'=>['text'=>$caption,'post_url'=>$c['post_url'],'attachments'=>[['type'=>'image','provider'=>$platform,'photo_id'=>explode(':',$c['photo_signature'],2)[1]]]]];
        check(monitor_price_legacy_publication_matches($p,$row,$platform,$button),'actual_legacy_identity_with_test_transport');
        check(monitor_price_legacy_initial_caption_matches($p,$row,$platform),'exact_accepted_editorial_baseline');
        $bad=$p;$bad['version_id']++;check(!monitor_price_legacy_initial_caption_matches($bad,$row,$platform),'same_caption_new_manual_version_stops');
        $bad=$p;$bad['version_id']=$c['version_id'];check(!monitor_price_legacy_initial_caption_matches($bad,$row,$platform),'old_price_version_stops');
        $bad=$p;$bad['snapshot']['text'].=' edited';check(!monitor_price_legacy_initial_caption_matches($bad,$row,$platform),'manual_caption_stops');
        $bad=$p;$bad['snapshot']['metadata']['monitor_price_record_id']=str_repeat('a',64);check(!monitor_price_legacy_initial_caption_matches($bad,$row,$platform),'later_monitor_needs_own_completed_receipt');
        foreach(['start_payload','source_key','external_message_id','bot_key','channel_id'] as $field){$bad=$p;$bad[$field]='foreign';check(!monitor_price_legacy_publication_matches($bad,$row,$platform,$button),'changed_physical_identity_stops');}
        $bad=$p;$bad['snapshot']['attachments'][0]['photo_id']='foreign';check(!monitor_price_legacy_publication_matches($bad,$row,$platform,$button),'changed_photo_stops');
        $bad=$p;$bad['claim_token']='active';check(!monitor_price_legacy_publication_matches($bad,$row,$platform,$button),'claimed_publication_stops');
        check(!monitor_price_legacy_publication_matches($p,$row,$platform,$button.'changed'),'changed_button_stops');
    }
}
// Exact individual closing paragraphs remain restricted to their own native hotel.
$ownClosings=[
    140=>'✈️ Подберём категорию под состав семьи и рассчитаем тур в Golden Beach с перелётом на ваши даты.',
    386=>'✈️ Подберём категорию и расположение номера, рассчитаем тур с перелётом на ваши даты.',
    1033=>'✈️ Подберём семейный номер в Barut Hemera и рассчитаем тур с перелётом на ваши даты.',
    1095=>'✈️ Подберём тур в Side Star Resort с перелётом и подходящим номером. Рассчитаем полную стоимость на вашу семью.',
    8053=>'✈️ Подберём номер и питание, рассчитаем тур с перелётом на ваши даты.',
    33313=>'✈️ Подберём номер и питание в Sugar Marina Surf, рассчитаем тур с перелётом на ваши даты и состав семьи.',
    58987=>'✈️ Подберём номер и питание в Seashells, рассчитаем тур с перелётом на ваши даты.',
];
foreach($ownClosings as $tv=>$closing){
    $p=$price;$p['tourvisor_hotel_id']=$tv;$draft=str_replace('Узнать стоимость тура',$closing,$text);
    monitor_price_validate_text($draft,$p);check(true,'accepted_own_closing');
    rejects(fn()=>monitor_price_validate_text($draft,$price),'monitor_text_conditions_mismatch');
    rejects(fn()=>monitor_price_validate_text($draft."\n\n".$closing,$p),'monitor_text_conditions_mismatch');
    rejects(fn()=>monitor_price_validate_text($draft."\nUnapproved tail",$p),'monitor_text_conditions_mismatch');
    rejects(fn()=>monitor_price_validate_text($draft."\nУзнать стоимость тура",$p),'monitor_text_conditions_mismatch');
    rejects(fn()=>monitor_price_validate_text($text."\n\n".$closing,$price),'monitor_text_conditions_mismatch');
}
$foreign=$price;$foreign['tourvisor_hotel_id']=140;
rejects(fn()=>monitor_price_validate_text(str_replace('Узнать стоимость тура',$ownClosings[386],$text),$foreign),'monitor_text_conditions_mismatch');
rejects(fn()=>monitor_price_validate_text(str_replace('Узнать стоимость тура',$ownClosings[140]."\n\n".$ownClosings[386],$text),$foreign),'monitor_text_conditions_mismatch');

// Read-only parser fixtures are synthetic, including all tokens and the 48 unrelated batch members.
// Production contexts are copied from the reviewed roster; no fixture is a production receipt.
function caption_test_raw(array $journal):string{return json_encode($journal,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";}
function caption_test_parse(string $raw,array $source):array{
    $stream=fopen('php://temp','w+b');fwrite($stream,$raw);rewind($stream);
    try{return monitor_price_caption_journal($stream,$source);}finally{fclose($stream);}
}
$captionRows=array_values(array_filter($roster,static fn($r)=>array_key_exists('caption_proof',$r)));
check(array_column($captionRows,'tourvisor_hotel_id')===[381,67910,68323],'exact_caption_fallback_three');
foreach($captionRows as $row){
    $b=monitor_price_caption_binding($row);$tv=$row['tourvisor_hotel_id'];
    $fixture=$b['source']+['snapshot_sha256'=>str_repeat('d',64),'complete'=>true,'posts'=>[]];
    foreach(['max','telegram'] as $platform){
        $c=$b['contexts'][$platform];$token='p_test_only_'.$tv.'_'.$platform;$button='https://example.invalid/bot?start='.$token;
        $caption=str_replace("💰 [Минимальная актуальная цена тура — подтвердить перед выпуском]\n[Город вылета · даты · ночи · состав туристов · номер · питание · время проверки]\n\n",'',$row['templates'][$platform]);
        check(hash('sha256',$caption)===$c['text_sha256'],'real_caption_baseline_matches_template');
        $c['button_url_sha256']=hash('sha256',$button);$c['previous_text_sha256']=hash('sha256','fixture old caption');
        $row['caption_proof']['contexts'][$platform]=$c;
        $plan=array_intersect_key($c,array_flip(['hotel_id','platform','publication_id','message_id','post_url','source_key','photo_signature','button_url_sha256','button_text']));
        $plan+=['version_id'=>$c['previous_version_id'],'new_text'=>$caption,'old_text'=>'fixture old caption',
            'new_text_sha256'=>$c['text_sha256'],'old_text_sha256'=>$c['previous_text_sha256'],
            'attachments_sha256'=>$c['previous_attachments_sha256'],'button_url'=>$button,'token'=>$token];
        $fixture['posts'][$platform.':'.$c['publication_id']]=['state'=>'confirmed','plan'=>$plan,'receipt'=>$c];
    }
    for($i=0;$i<48;$i++)$fixture['posts']['max:'.(900000+$i)]=['state'=>'confirmed','receipt'=>['platform'=>'max','publication_id'=>900000+$i,'state'=>'sent',
        'body_photo_button_verified'=>true,'formatting_verified'=>true,'existing_message_reused'=>true,'existing_token_resolves_to_current_version'=>true]];
    $first=$fixture;$first['complete']=false;$first['posts']=[];
    $raw=caption_test_raw($first);$progress=$first;
    foreach(['max'=>'text_edit_returned','telegram'=>'provider_response_recorded'] as $platform=>$returned){
        $key=$platform.':'.$row['caption_proof']['contexts'][$platform]['publication_id'];$member=$fixture['posts'][$key];
        unset($member['receipt']);$member['state']='edit_started';$progress['posts'][$key]=$member;$raw.=caption_test_raw($progress);
        $progress['posts'][$key]['state']=$returned;$raw.=caption_test_raw($progress);
        $progress['posts'][$key]=$fixture['posts'][$key];$raw.=caption_test_raw($progress);
    }
    $raw.=caption_test_raw($fixture);
    $terminal=caption_test_parse($raw,$b['source']);$selected=monitor_price_caption_receipts($row,$terminal);
    check(count($selected)===2&&!isset($selected['max']['token']),'caption_pair_returns_only_token_hash');
    check(caption_test_parse($raw.caption_test_raw($fixture),$b['source'])===$terminal,'identical_completed_line_accepted');
    $bad=$row;$bad['hotel_id']=$tv;rejects(fn()=>monitor_price_caption_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['caption_proof']['publisher_hotel_id']=$tv;rejects(fn()=>monitor_price_caption_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['caption_proof']['native_projection_sha256']=str_repeat('a',64);rejects(fn()=>monitor_price_caption_binding($bad),'canonical_original_receipt_mismatch');
    $bad=$row;$bad['original_publication_operation']='invented';rejects(fn()=>monitor_price_caption_binding($bad),'canonical_original_receipt_mismatch');
    foreach(['max','telegram'] as $platform){
        $c=$row['caption_proof']['contexts'][$platform];$member=$fixture['posts'][$platform.':'.$c['publication_id']];$plan=$member['plan'];
        $p=['publication_id'=>$c['publication_id'],'version_id'=>$c['version_id'],'external_message_id'=>$c['message_id'],
            'project_key'=>'anytour','platform'=>$platform,'state'=>'sent','source_key'=>$c['source_key'],'start_payload'=>$plan['token'],
            'bot_key'=>$platform==='max'?'id9704048781_1_bot':'anyru_bot','channel_id'=>$platform==='max'?'-80492244209683':'-1002262666616',
            'snapshot'=>['text'=>$plan['new_text'],'post_url'=>$c['post_url'],'attachments'=>[['type'=>'image','provider'=>$platform,'photo_id'=>explode(':',$c['photo_signature'],2)[1]]]]];
        check(monitor_price_caption_publication_matches($p,$row,$platform,$plan['button_url'],$selected[$platform]),'caption_original_physical_binding');
        check(monitor_price_caption_initial_caption_matches($p,$row,$platform),'source_and_initial_versions_equal');
        $bad=$p;$bad['version_id']++;check(!monitor_price_caption_initial_caption_matches($bad,$row,$platform),'caption_same_text_manual_revision_stops');
        $bad=$p;$bad['snapshot']['metadata']['monitor_price_record_id']=str_repeat('a',64);check(!monitor_price_caption_initial_caption_matches($bad,$row,$platform),'caption_next_cycle_requires_monitor_journal');
        foreach(['start_payload','source_key','external_message_id','bot_key','channel_id'] as $field){$bad=$p;$bad[$field]='changed';check(!monitor_price_caption_publication_matches($bad,$row,$platform,$plan['button_url'],$selected[$platform]),'caption_physical_drift_stops');}
        $bad=$p;$bad['snapshot']['attachments'][0]['photo_id']='foreign';check(!monitor_price_caption_publication_matches($bad,$row,$platform,$plan['button_url'],$selected[$platform]),'caption_photo_drift_stops');
        check(!monitor_price_caption_publication_matches($p,$row,$platform,$plan['button_url'].'changed',$selected[$platform]),'caption_button_drift_stops');
    }
    // Shared-batch safety must include unrelated posts, not just these two selected targets.
    $bad=$fixture;$bad['posts']['max:900000']['state']='UNKNOWN';rejects(fn()=>caption_test_parse(caption_test_raw($bad),$b['source']),'hook_caption_source_unresolved_stop');
    $bad=$fixture;unset($bad['posts']['max:900000']);rejects(fn()=>caption_test_parse(caption_test_raw($bad),$b['source']),'hook_caption_source_unresolved_stop');
    $bad=$fixture;$bad['posts']['max:900000']['receipt']['formatting_verified']=false;rejects(fn()=>caption_test_parse(caption_test_raw($bad),$b['source']),'hook_caption_source_unresolved_stop');
    $bad=$fixture;$bad['complete']=false;rejects(fn()=>caption_test_parse($raw.caption_test_raw($bad),$b['source']),'hook_caption_source_unresolved_stop');
    $bad=$fixture;$bad['posts']['max:900000']['receipt']['version_id']=999;rejects(fn()=>caption_test_parse($raw.caption_test_raw($bad),$b['source']),'hook_caption_source_unresolved_stop');
    foreach(['manifest_sha256','installed_sha','operation'] as $field){$bad=$fixture;$bad[$field]='changed';rejects(fn()=>caption_test_parse(caption_test_raw($bad),$b['source']),'canonical_original_receipt_mismatch');}
    rejects(fn()=>caption_test_parse(rtrim($raw,"\n"),$b['source']),'hook_caption_source_incomplete_stop');
    rejects(fn()=>caption_test_parse("{broken}\n",$b['source']),'hook_caption_source_incomplete_stop');
    $key='max:'.$row['caption_proof']['contexts']['max']['publication_id'];
    foreach(['token','new_text','old_text','photo_signature','button_url'] as $field){$bad=$fixture;$bad['posts'][$key]['plan'][$field]='changed';rejects(fn()=>monitor_price_caption_receipts($row,$bad),'canonical_original_receipt_mismatch');}
    $bad=$fixture;$bad['posts'][$key]['receipt']['version_id']++;rejects(fn()=>monitor_price_caption_receipts($row,$bad),'canonical_original_receipt_mismatch');
}
// Reject an oversized stream by metadata before reading or allocating a 128 MiB fixture.
class MonitorCaptionOversizeStream {
    public $context;
    public function stream_open($path,$mode,$options,&$opened_path):bool{return true;}
    public function stream_stat():array{return ['size'=>134217729];}
    public function stream_tell():int{return 0;}
    public function stream_eof():bool{return true;}
}
stream_wrapper_register('captionoversize',MonitorCaptionOversizeStream::class);
$oversize=fopen('captionoversize://test','r');
rejects(fn()=>monitor_price_caption_journal($oversize,$captionRows[0]['caption_proof']['source']),'hook_caption_source_incomplete_stop');
fclose($oversize);stream_wrapper_unregister('captionoversize');

if(isset($argv[1])){
    $real=json_decode(file_get_contents($argv[1]),true,64,JSON_THROW_ON_ERROR);$realUpdates=[];
    foreach($real['hotels'] as $hotel){if(!isset($hotel['updatePlan']))continue;$s=$hotel['source'];$p=monitor_price_observation($s,(int)$hotel['tourvisorHotelId'],monitor_price_time($s['generatedAt']));$plan=$hotel['updatePlan'];
        check($p['price']===$plan['price']&&$p['record_id']===$plan['priceRecordId'],'recorded_handoff_exact');
        foreach(['max','telegram'] as $channel){monitor_price_validate_text($plan['posts'][$channel]['text'],$p);check(true,'recorded_caption');}
        $realUpdates[]=['price'=>$p,'binding'=>['offer_ids'=>$hotel['feedBinding']['offerIds'],'destinations'=>$hotel['feedBinding']['destinations']],'receipts'=>['max'=>['text'=>$plan['posts']['max']['text']],'telegram'=>['text'=>$plan['posts']['telegram']['text']]]];
    }
    if(isset($argv[2])){$realXml=file_get_contents($argv[2]);$patched=monitor_price_render_feed($realXml,$realUpdates,'hotel-posts-all.xml',$now);check(substr_count($patched,'<price>')===count($realUpdates)*2,'real_feed_price_rows');
        preg_match_all('/<offer id="([^"]+)">.*?<\/offer>/s',$realXml,$before,PREG_SET_ORDER);preg_match_all('/<offer id="([^"]+)">.*?<\/offer>/s',$patched,$after,PREG_SET_ORDER);$changed=0;
        foreach($before as $i=>$row){check($row[1]===$after[$i][1],'real_feed_order_ids');if($row[0]!==$after[$i][0])$changed++;}check($changed===count($realUpdates)*2,'only_selected_real_offers_changed');
    }
}
// Replay only a failed read, never the edit or a negative provider response.
(function(){
    $timeout=['http'=>0,'transport_error'=>true,'data'=>null];
    $ok=['http'=>200,'transport_error'=>false,'data'=>['ok'=>true]];
    $member=['chat_id'=>'-1002262666616','user_id'=>123];
    foreach([[$timeout,114,2],[$timeout,113,1],[array_replace($timeout,['http'=>429]),200,1],
        [array_replace($timeout,['data'=>['ok'=>false]]),200,1],[$ok,200,1]] as [$first,$end,$count]){
        $audit=[];$calls=0;
        $send=static function()use(&$calls,$first,$ok){return ++$calls===1?$first:$ok;};
        $read=monitor_price_confirmation_reads($send,fn()=>100,$end,$audit);
        $r=$read('telegram','POST','getMe',[],[]);
        check($calls===$count && count($audit)===$count && $r===($count===2?$ok:$first),'confirmation_budget');
    }
    $audit=[];
    $read=monitor_price_confirmation_reads(fn()=>$timeout,fn()=>100,200,$audit);
    foreach([['max','getMe',[]],['telegram','editMessageCaption',[]],['telegram','editMessageReplyMarkup',[]],
        ['telegram','getChatMember',$member]] as [$platform,$path,$body]){
        rejects(fn()=>$read($platform,'POST',$path,[],$body),'unexpected_confirmation_request');
    }
    check(!$audit,'writes_blocked');
    check($read('telegram','POST','getMe',[],[])===$timeout && count($audit)===2,'bounded_timeout');
    $read('telegram','POST','getChatMember',[],$member);
    check(count($audit)===3,'one_retry_total');
    require_once __DIR__.'/../../../services/ChannelPostButtonTransport.php';
    $op=['platform'=>'telegram','external_message_id'=>'438','start_payload'=>'p_test1234',
        'channel'=>['is_enabled'=>true,'channel_id'=>'-1002262666616','bot_key'=>'test_bot',
            'bot_url'=>'https://t.me/test_bot','button_text'=>'Test'],
        'snapshot'=>['metadata'=>['capability'=>'supported']]];
    $op['snapshot']['keyboard']=[[['text'=>'Test','url'=>ChannelPostButtonTransport::buttonUrl($op)]]];
    $me=['username'=>'test_bot','is_bot'=>true,'id'=>123];
    $success=fn($r)=>['http'=>200,'data'=>['ok'=>true,'result'=>$r],'transport_error'=>false];
    foreach([true,false] as $canEdit){
        $trace=[];$responses=[$success($me),$timeout,$success(['user'=>$me,'status'=>'administrator','can_edit_messages'=>$canEdit])];
        $fake=static function()use(&$responses){return array_shift($responses);};
        $transport=new ChannelPostButtonTransport(monitor_price_confirmation_reads($fake,fn()=>100,200,$trace));
        $result=$transport->attempt($op,fn()=>false);
        check(array_column($trace,'path')===['getMe','getChatMember','getChatMember'] && !$responses,'rights_read');
        check($result['reason']===($canEdit?'observed_in_channel_update':'channel_edit_permission_required')
            && $result['receipt']['write_attempts']===0,'rights_still_required');
    }

    rejects(fn()=>$read('telegram','POST','getChatMember',[],$member),'unexpected_confirmation_request');
})();
echo json_encode(['ok'=>true,'cases'=>$cases,'supplier_calls'=>0,'post_writes'=>0,'feed_writes'=>0],JSON_THROW_ON_ERROR),"\n";
