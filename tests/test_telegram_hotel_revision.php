<?php
declare(strict_types=1);

use function AnyTour\TelegramHotelRevision\nativeReceipt;
use function AnyTour\TelegramHotelRevision\originalHotelHeadingMatches;
use function AnyTour\TelegramHotelRevision\pinnedMember;
use function AnyTour\TelegramHotelRevision\review;
use function AnyTour\TelegramHotelRevision\sourceReceipt;

require_once dirname(__DIR__).'/tools/check_telegram_hotel_revision.php';

function check(bool $ok, string $name): void {
    global $checks;
    if (!$ok) throw new RuntimeException($name);
    ++$checks;
}
function rejects(callable $fn, string $reason): void {
    try { $fn(); } catch (RuntimeException $e) { check($e->getMessage() === $reason, $reason); return; }
    throw new RuntimeException("expected rejection: ".$reason);
}
function widget(string $mid, string $text, string $button, string $label): string {
    $url='https://t.me/anytour/'.$mid;
    return '<div class="tgme_widget_message" data-post="anytour/'.$mid.'"><time datetime="2026-10-19T12:29:10+00:00"></time>'
        .'<a class="tgme_widget_message_photo_wrap 12345" href="'.$url.'" style="background-image:url(https://cdn-telegram.org/file/test)"></a>'
        .'<div class="tgme_widget_message_text">'.str_replace("\n",'<br>',htmlspecialchars($text)).'</div>'
        .($button === '' ? '' : '<a class="tgme_widget_message_inline_button" href="'.$button.'">'.htmlspecialchars($label).'</a>').'</div>';
}

$checks=0;
$dir=sys_get_temp_dir().'/telegram_revision_'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $h=static fn(string $s):string=>hash('sha256',$s);
    $channel=['registry_id'=>6,'chat_id'=>'-1001845835645','source_key'=>'tg_anytour_msk','handle'=>'anytour','bot_key'=>'anyru_bot','config_version'=>2];
    $app=str_repeat('a',40); $operation='approved-caption-fixture'; $label='✈️ Рассчитать на мои даты';
    $block="💰 От 98 815 ₽ за двоих\n✈️ Вылет из Москвы 16.01.2027 · 5 ночей\n👥 2 взрослых\n🛏 standard room\n🍽 Всё включено\nЦена найдена мониторингом 26.11.2026, 14:19 МСК. Стоимость и наличие могут измениться.";
    $cases=$mrows=$orows=$nrows=$duplicates=[];
    foreach (['310'=>'Harbor Resort and Spa','311'=>'Palace City Resort'] as $k=>$title) {
        $mid=(string)$k; $hotel=$k+100; $id=$k+200; $oldVersion=$k+300; $newVersion=$k+400;
        $body='У этого отеля есть собственный пляж. '.$mid; $before=$title.' 4*'; $caption=$body."\n\n".$block;
        $sig='single_photo_'.$mid; $button='https://t.me/anyru_bot?start=p_'.str_repeat('D',21).$mid;
        $common=['platform'=>'telegram','source_key'=>'tg_anytour_msk','publication_id'=>$id,'hotel_id'=>$hotel,
            'post_url'=>'https://t.me/anytour/'.$mid,'message_id'=>$mid,'photo_signature'=>'telegram:'.$sig,'button_url_sha256'=>$h($button)];
        $mrows[]=$common+['version_id'=>$oldVersion-1,'old_text'=>$before,'old_text_sha256'=>$h($before),'new_text'=>$body,
            'new_text_sha256'=>$h($body),'approved_copy_sha256'=>$h($body),'config_version'=>2];
        $orows[]=$common+['version_id'=>$oldVersion,'previous_version_id'=>$oldVersion-1,'previous_text_sha256'=>$h($before),
            'text_sha256'=>$h($body),'caption_correction_operation'=>$operation,'state'=>'sent','body_photo_button_verified'=>true,
            'formatting_verified'=>true,'existing_message_reused'=>true,'existing_token_resolves_to_current_version'=>true,'button_text'=>$label];
        $nrows[]=['mid'=>$mid,'publication_id'=>$id,'current_version_id'=>$newVersion,'native_state'=>'sent','hotel_id'=>null,
            'native_photo_sha256'=>$h($sig),'button_sha256'=>$h($button),'caption_sha256'=>$h($caption),
            'content_sha256'=>$h('registry content '.$mid),
            'status'=>'native_structure_matches_missing_hotel_id','reasons'=>[],'canonical_url_matches'=>true,'one_expected_button'=>true,
            'single_native_photo'=>true,'self_token_current'=>true,'native_claim_held_or_unknown'=>false,'content_journal'=>'absent',
            'media_journal'=>'absent','media_operation_directory_observed'=>false,'write_admission'=>false];
        $duplicates[]=['hotel_id'=>$hotel,'status'=>'clear','matches'=>[],'matches_truncated'=>false,'match_count'=>0,'ambiguous_count'=>0];
        $archive=$dir.'/'.$mid.'-archive.html'; $embed=$dir.'/'.$mid.'-embed.html';
        file_put_contents($archive,widget($mid,$caption,$button,$label));
        file_put_contents($embed,widget($mid,$caption,'',$label));
        $cases[]=['mid'=>$mid,'hotel_id'=>$hotel,'hotel_title'=>$title,'archive_html'=>$archive,'embed_html'=>$embed];
    }
    $mode='approved_existing_caption_quality_revision';
    $manifest=['schema_version'=>1,'operation'=>$operation,'expected_installed_sha'=>$app,'update_kind'=>$mode,'button_text'=>$label,'row_count'=>2,'rows'=>$mrows];
    $raw=json_encode($manifest,JSON_THROW_ON_ERROR);
    $orig=['ok'=>true,'operation'=>$operation,'installed_sha'=>$app,'mode'=>$mode,'manifest_sha256'=>$h($raw),'posts'=>$orows,
        'verified_posts'=>2,'new_posts_created'=>0,'button_write_attempts'=>0,'configuration_write_attempts'=>0];
    $events=json_encode(['progress'=>'existing_caption_quality_revised'])."\n".json_encode($orig)."\n";
    [$manifest,$orig]=sourceReceipt($events,$raw);
    $native=['application_sha'=>$app,'native_run_id'=>123,'native_run_attempt'=>1,'schema'=>1,'issue'=>1566,
        'operation'=>'telegram_main_hotel_missing_tvid_observation_v1','channel'=>$channel,'ok'=>true,'scope_read_complete'=>true,
        'read_only'=>true,'write_admission'=>false,'rows'=>$nrows,'rows_observed'=>2,'rows_with_unavailable_native_observation'=>0,
        'production_writes'=>0,'provider_writes'=>0,'bot_starts'=>0,'provider_requests'=>0,'finished_at_utc'=>'2026-12-03T22:48:26+00:00',
        'excluded_pr1790_mids'=>['1763','1784','1787','1788','1790'],'hotel_duplicate_observations'=>$duplicates];
    $nativeBytes=json_encode($native); $at=strtotime($native['finished_at_utc']);
    $native=nativeReceipt($nativeBytes,$app,'123',$at);
    $report=review($cases,$manifest,$orig,$native);
    check(array_column($report['rows'],'state')===['historical_identity_matches','historical_identity_matches'],'independent exact recoveries');
    $row=$report['rows'][0]['binding_row'];
    check(count($row)===12 && $row['identity_kind']==='revision' && $row['source_message_id']==='310'
        && $row['source_public_photo_sha256']===$h('tgme_widget_message_photo_wrap 12345')
        && $row['source_photo_sha256']===$h('single_photo_310') && $row['source_content_hash']===$nrows[0]['content_sha256']
        && $row['source_public_unixtime']===1792412950 && $row['source_public_caption_sha256']===$nrows[0]['caption_sha256'],
        'packet row derives native and public pins from their respective sources');
    check($report['write_admission']===false && $report['provider_requests']===0,'offline only');
    $originalHeading="Хургада\n\nSeagull Beach Resort & Club 4* — комфортный отель с песчаным пляжем\n\nПлюсы отеля";
    check(originalHotelHeadingMatches($originalHeading,'SEAGULL BEACH RESORT & CLUB'),'case-insensitive full original heading');
    check(!originalHotelHeadingMatches($originalHeading,'Club'),'reject suffix of a different full hotel name');
    check(!originalHotelHeadingMatches($originalHeading."\nOther Resort 5*",'SEAGULL BEACH RESORT & CLUB'),
        'a second hotel heading leaves the original ambiguous');
    check(originalHotelHeadingMatches('✈️ Harbor Resort 5*','Harbor Resort') && originalHotelHeadingMatches('Harbor Resort','Harbor Resort'),
        'unambiguous decorated rated heading and complete title-only caption');
    rejects(fn()=>review([$cases[0],$cases[0]],$manifest,$orig,$native),'invalid_or_duplicate_candidate');
    rejects(fn()=>sourceReceipt($events,$raw." "),'original_receipt_unverified');
    rejects(fn()=>sourceReceipt($events.$events,$raw),'unexpected_original_event');
    rejects(fn()=>nativeReceipt($nativeBytes,$app,'124',$at),'native_receipt_unverified');
    rejects(fn()=>nativeReceipt($nativeBytes,$app,'123',$at+1800),'stale_native_observation');
    rejects(fn()=>nativeReceipt($nativeBytes,$app,'123',$at-1),'stale_native_observation');
    $zip=$dir.'/original.zip'; (new PharData($zip))->addFromString('result.json',$events);
    check(pinnedMember($zip,hash_file('sha256',$zip),'result.json')===$events,'read pinned original ZIP');
    rejects(fn()=>pinnedMember($zip,str_repeat('0',64),'result.json'),'artifact_digest_mismatch');
    $mutations=[
        ['old','hotel_id',999],['old','publication_id',999],['old','previous_version_id',1],
        ['old','body_photo_button_verified',false],['old','previous_text_sha256',str_repeat('f',64)],
        ['old','photo_signature','max:12345'],['native','button_sha256',str_repeat('d',64)],
        ['native','native_state','unknown'],['native','self_token_current',false],['native','media_journal','present'],
        ['native','hotel_id',410],['native','one_expected_button',false],['native','native_photo_sha256',str_repeat('e',64)],
        ['dupes','ambiguous_count',1],['dupes','matches_truncated',true],['case','hotel_title','Other Resort'],
        ['native','content_sha256',null],['case','hotel_title',"\nHarbor Resort and Spa"],['case','hotel_title','Spa']
    ];
    foreach ($mutations as [$target,$key,$bad]) {
        $candidate=$cases; $o=$orig; $n=$native;
        if ($target==='old') $o['posts'][0][$key]=$bad;
        elseif ($target==='native') $n['rows'][0][$key]=$bad;
        elseif ($target==='dupes') $n['hotel_duplicate_observations'][0][$key]=$bad;
        else $candidate[0][$key]=$bad;
        $out=review($candidate,$manifest,$o,$n);
        check(array_column($out['rows'],'state')===['held','historical_identity_matches']
            && !isset($out['rows'][0]['binding_row']) && isset($out['rows'][1]['binding_row']), 'isolate mismatch in '.$target.'/'.$key);
    }
    $mid=$cases[0]['mid']; $button='https://t.me/anyru_bot?start=p_'.str_repeat('D',21).$mid;
    $same=$native; $same['rows'][0]['current_version_id']=$orows[0]['version_id'];
    $r=review($cases,$manifest,$orig,$same)['rows'][0];
    check($r['reason']==='approved_body_or_price_changed' && !isset($r['binding_row']), 'same version cannot gain a PRICE block');
    $older=$native; $older['rows'][0]['current_version_id']=$orows[0]['version_id']-1;
    check(review($cases,$manifest,$orig,$older)['rows'][0]['reason']==='historical_identity_changed','current version predates approved edit');
    $base=$mrows[0]['new_text']; $n=$native; $n['rows'][0]['caption_sha256']=$h($base);
    file_put_contents($cases[0]['archive_html'],widget($mid,$base,$button,$label));
    file_put_contents($cases[0]['embed_html'],widget($mid,$base,'',$label));
    check(review($cases,$manifest,$orig,$n)['rows'][0]['state']==='historical_identity_matches','exact original caption without price');
    $same['rows'][0]['caption_sha256']=$h($base);
    $r=review($cases,$manifest,$orig,$same)['rows'][0];
    check($r['state']==='historical_identity_matches' && $r['binding_row']['source_version_id']===$orows[0]['version_id'],
        'the original accepted revision can still be current');
    $caption=$base."\n\n".$block;
    file_put_contents($cases[0]['archive_html'],str_replace('standard room','<a href="https://example.test/other">standard room</a>',widget($mid,$caption,$button,$label)));
    file_put_contents($cases[0]['embed_html'],widget($mid,$caption,'',$label));
    $out=review($cases,$manifest,$orig,$native);
    check($out['rows'][0]['reason']==='public_caption_link_unverified' && $out['rows'][1]['state']==='historical_identity_matches','hidden link inside price text');
    $n=$native; $n['excluded_pr1790_mids']=[];
    rejects(fn()=>nativeReceipt(json_encode($n),$app,'123',$at),'wrong_exclusion_scope');
    $mixed=$cases; $mixed[0]['mid']='1787';
    rejects(fn()=>review($mixed,$manifest,$orig,$native),'invalid_or_duplicate_candidate');
    $bad=$orig; $bad['posts'][0]['photo_signature']=['malformed'];
    check(array_column(review($cases,$manifest,$bad,$native)['rows'],'state')===['held','historical_identity_matches'],'bad typed evidence isolates row');
    foreach (["Другая подпись\n\n".$block, $mrows[0]['new_text']."\n\n".$block."\nНовая строка",
        $mrows[0]['new_text']."\n\n".str_replace('16.01.2027','31.02.2027',$block),
        $mrows[0]['new_text']."\n\n".str_replace('98 815 ₽ за двоих','98 815 ₽ за двоих в другом отеле',$block)] as $tampered) {
        $n=$native; $n['rows'][0]['caption_sha256']=$h($tampered);
        $mid=$cases[0]['mid']; $button='https://t.me/anyru_bot?start=p_'.str_repeat('D',21).$mid;
        file_put_contents($cases[0]['archive_html'],widget($mid,$tampered,$button,$label));
        file_put_contents($cases[0]['embed_html'],widget($mid,$tampered,'',$label));
        $out=review($cases,$manifest,$orig,$n);
        check($out['rows'][0]['reason']==='approved_body_or_price_changed','both forms agree but drift from approved historical body or price grammar');
    }
    echo "OK $checks historical Telegram revision checks\n";
} finally {
    foreach (glob($dir.'/*') ?: [] as $path) unlink($path);
    rmdir($dir);
}
