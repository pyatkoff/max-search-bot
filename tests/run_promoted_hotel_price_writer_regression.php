<?php
declare(strict_types=1);

require_once __DIR__.'/../services/PromotedHotelPriceWriter.php';
require_once __DIR__.'/../services/ChannelPostRegistryService.php';
require_once __DIR__.'/../services/ChannelPostButtonTransport.php';
require_once __DIR__.'/fixtures/channel_post_registry_fixture.php';

function promotedPriceCheck(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
}

$caption = "✈️ Seagull & Sea\n\nХургада, Египет";
$price = "💰 От 102 233 ₽ за двоих\n✈️ Вылет из Москвы 16.01.2027 · 5 ночей\n"
    ."👥 2 взрослых\n🛏 standard room\n🍽 Всё включено\n"
    ."Цена найдена мониторингом 19.11.2026, 04:01 МСК. Стоимость и наличие могут измениться.";
$first = PromotedHotelPriceWriter::revision($caption,$price,true);
promotedPriceCheck($first === $caption."\n\n".$price, 'caption_copy_changed');
$next = str_replace(['102 233','04:01'],['102 222','04:02'],$price);
promotedPriceCheck(PromotedHotelPriceWriter::revision($first,$next,true) === $caption."\n\n".$next, 'duplicate_price_blocks');
promotedPriceCheck(PromotedHotelPriceWriter::revision($caption."\n\n".$next,$price,true) === $caption."\n\n".$next, 'older_price_overwrite');
promotedPriceCheck(PromotedHotelPriceWriter::revision($first,$price,true) === $first, 'same_price_not_idempotent');
$length = intdiv(strlen(mb_convert_encoding('✈️ Seagull & Sea','UTF-16LE','UTF-8')),2);
$html = PromotedHotelPriceWriter::maxHtml($caption,$first,[['type'=>'strong','from'=>0,'length'=>$length]]);
promotedPriceCheck(str_starts_with($html,"<b>✈️ Seagull &amp; Sea</b>\n\n") && str_ends_with($html,$price), 'max_markup_lost');
$cta = 'Узнать стоимость тура';
$withCta = $first."\n\n".$cta;
$shorter = str_replace(['102 233','04:01'],['99 999','04:02'],$price);
$expected = $caption."\n\n".$shorter."\n\n".$cta;
foreach ([false, true] as $telegram) {
    promotedPriceCheck(PromotedHotelPriceWriter::revision($withCta,$shorter,$telegram) === $expected, 'price_before_cta_not_updated');
    promotedPriceCheck(PromotedHotelPriceWriter::revision($expected,$price,$telegram) === $expected, 'price_before_cta_downgraded');
}
$ctaOffset = intdiv(strlen(mb_convert_encoding($first."\n\n",'UTF-16LE','UTF-8')),2);
$ctaLength = intdiv(strlen(mb_convert_encoding($cta,'UTF-16LE','UTF-8')),2);
$link = 'https://example.test/booking';
$html = PromotedHotelPriceWriter::maxHtml($withCta,$expected,[
    ['type'=>'strong','from'=>0,'length'=>$length],
    ['type'=>'link','from'=>$ctaOffset,'length'=>$ctaLength,'url'=>$link],
]);
promotedPriceCheck($html === "<b>✈️ Seagull &amp; Sea</b>\n\nХургада, Египет\n\n".$shorter
    ."\n\n".'<a href="'.$link.'">'.$cta.'</a>', 'price_length_change_lost_markup');
promotedPriceCheck(PromotedHotelPriceWriter::maxPublicCaption('message:{text:"JAZ Fanara &amp; Residence"}')
    === 'JAZ Fanara & Residence', 'max_public_html_entities_not_decoded');

$maxPublicUrl = 'https://max.ru/anytour/AaC42fW_AY0';
$otherMaxPublicUrl = 'https://max.ru/anytour/AZ-d-XrfADw';
$currentMaxPayload = static fn(string $url, string $text): string =>
    'message:{id:117296836581982610,link:'.json_encode($url, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)
    .',createdAt:"2026-09-19T08:48:07.103Z",updatedAt:"2026-11-25T03:47:56.337Z",text:'
    .json_encode($text, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).',attachments:[]}';
$currentMax = $currentMaxPayload($maxPublicUrl, "✈️ Туры в Sun Siyam\nМоре &amp; пляж");
$foreignMax = $currentMaxPayload($otherMaxPublicUrl, 'Другой пост');
promotedPriceCheck(PromotedHotelPriceWriter::maxPublicCaption($foreignMax."\n".$currentMax, $maxPublicUrl)
    === "✈️ Туры в Sun Siyam\nМоре & пляж", 'current_max_public_link_or_caption_lost');
foreach ([$foreignMax, $currentMax."\n".$currentMax] as $unsafeMaxPublic) {
    try {
        PromotedHotelPriceWriter::maxPublicCaption($unsafeMaxPublic, $maxPublicUrl);
    } catch (RuntimeException $error) {
        promotedPriceCheck($error->getMessage()==='max_public_caption_unavailable', 'unexpected_max_public_failure');
        continue;
    }
    throw new RuntimeException('wrong_or_ambiguous_max_public_link_accepted');
}

foreach ([
    fn()=>PromotedHotelPriceWriter::revision('Старая цена 100 000 ₽',$price,true),
    fn()=>PromotedHotelPriceWriter::revision($withCta."\n\n".$price,$shorter,false),
    fn()=>PromotedHotelPriceWriter::revision($withCta."\nСтарая цена 100 000 ₽",$shorter,false),
    fn()=>PromotedHotelPriceWriter::maxHtml($withCta,$expected,[['type'=>'strong','from'=>$ctaOffset - 10,'length'=>20]]),
    fn()=>PromotedHotelPriceWriter::revision(str_repeat('😀',510),$price,true),
    fn()=>PromotedHotelPriceWriter::maxHtml('😀 open','😀 open tail',[['type'=>'strong','from'=>1,'length'=>1]]),
    fn()=>PromotedHotelPriceWriter::maxHtml('old','new',[['type'=>'strong','from'=>0,'length'=>3]]),
] as $reject) {
    try { $reject(); } catch (RuntimeException) { continue; }
    throw new RuntimeException('unsafe_revision_accepted');
}

$tg = ['hotel_id'=>415, 'platform'=>'telegram', 'publication_id'=>20, 'url'=>'https://t.me/anytour/1754'];
$max = ['hotel_id'=>174, 'platform'=>'max', 'publication_id'=>3574, 'url'=>'https://max.ru/anytour/AaHzN34rD6Q'];
$targets = [$tg, $max];
$targetBytes = json_encode($targets, JSON_THROW_ON_ERROR);
$feedHash = hash('sha256', 'offline-price-fixture');
$plan = ['feed_sha256'=>$feedHash, 'targets_sha256'=>hash('sha256', $targetBytes),
    'target_hotels'=>2, 'eligible_hotels'=>2, 'held'=>[], 'plans'=>[
        ['hotel_id'=>415, 'price_block'=>$price, 'telegram_url'=>$tg['url'], 'telegram_publication_id'=>20],
        ['hotel_id'=>174, 'price_block'=>$price, 'max_url'=>$max['url'], 'max_publication_id'=>3574],
    ]];
$jobs = PromotedHotelPriceWriter::jobsForPlan($plan, $feedHash, $targetBytes);
promotedPriceCheck(array_column($jobs, 'publication') === [20,3574]
    && array_column($jobs, 'platform') === ['telegram','max'] && array_column($jobs, 'url') === [$tg['url'],$max['url']],
    'single_platform_misrouted');
$held = $plan;
array_pop($held['plans']);
$held['eligible_hotels'] = 1;
$held['held'][] = ['hotel_id'=>174,'reason'=>'missing_or_duplicate_feed_offer'];
promotedPriceCheck(count(PromotedHotelPriceWriter::jobsForPlan($held, $feedHash, $targetBytes)) === 1, 'held_hotel_edited');

promotedPriceCheck(PromotedHotelPriceWriter::jobsForPlan($plan, $feedHash, $targetBytes, 3574) === [$jobs[1]],
    'scoped_max_price_selected_another_publication');
foreach ([[$plan, 20], [$plan, 100], [$held, 3574]] as [$scopedPlan, $id]) {
    try {
        PromotedHotelPriceWriter::jobsForPlan($scopedPlan, $feedHash, $targetBytes, $id);
        throw new LogicException('unapproved_scoped_price_selected');
    } catch (RuntimeException $error) {
        promotedPriceCheck($error->getMessage() === 'max_publication_price_not_eligible', 'wrong_scoped_price_rejection');
    }
}
$badOtherPlatform = $plan;
$badOtherPlatform['plans'][0]['telegram_url'] = 'https://t.me/anytour/9999';
try {
    PromotedHotelPriceWriter::jobsForPlan($badOtherPlatform, $feedHash, $targetBytes, 3574);
    throw new LogicException('scoped_price_skipped_plan_validation');
} catch (RuntimeException $error) {
    promotedPriceCheck($error->getMessage() === 'price_plan_mismatch', 'wrong_scoped_plan_rejection');
}

$rejectPlan = static function (array $p, array $scope, string $reason) use ($feedHash): void {
    $raw = json_encode($scope, JSON_THROW_ON_ERROR);
    $p['targets_sha256'] = hash('sha256', $raw);
    try {
        PromotedHotelPriceWriter::jobsForPlan($p, $feedHash, $raw);
    } catch (RuntimeException $error) {
        promotedPriceCheck($error->getMessage() === $reason, 'unexpected_plan_rejection');
        return;
    }
    throw new RuntimeException('unsafe_plan_accepted');
};
foreach (['max_publication_id'=>20, 'max_url'=>'https://max.ru/anytour/Other',
    'telegram_url'=>$tg['url'], 'telegram_publication_id'=>20, 'other_url'=>$tg['url'], 'hotel_id'=>415] as $field=>$wrong) {
    $new = $plan;
    $new['plans'][1][$field] = $wrong;
    $rejectPlan($new, $targets, 'price_plan_mismatch');
}
$mismatch = $held;
$mismatch['held'] = [];
$rejectPlan($mismatch, $targets, 'price_plan_mismatch');
$mismatch = $held;
$mismatch['held'][0]['hotel_id'] = 415;
$rejectPlan($mismatch, $targets, 'price_plan_mismatch');
$mismatch = $plan;
$mismatch['feed_sha256'] = hash('sha256', 'different snapshot');
$rejectPlan($mismatch, $targets, 'price_plan_mismatch');
try {
    PromotedHotelPriceWriter::jobsForPlan($plan, $feedHash, $targetBytes."\n");
    throw new LogicException('roster_hash_mismatch_accepted');
} catch (RuntimeException $error) {
    promotedPriceCheck($error->getMessage() === 'price_plan_mismatch', 'wrong_scope_rejection');
}
$rejectPlan($plan, [$tg, array_replace($max, ['publication_id'=>20])], 'duplicate_promoted_target');
$rejectPlan($plan, [$tg, array_replace($tg, ['hotel_id'=>174,'publication_id'=>3574])], 'duplicate_promoted_target');
$rejectPlan($plan, [$tg, array_replace($tg, ['url'=>'https://t.me/anytour/1792','publication_id'=>3575])], 'duplicate_promoted_target');
$rejectPlan($plan, [$tg, array_replace($max, ['url'=>'https://max.ru/channel_anytour/wrong'])], 'invalid_promoted_target');

$protected = array_replace($max, ['hotel_id'=>415, 'hold'=>'protected_post']);
$pending = array_replace($max, ['publication_id'=>3576, 'url'=>'https://max.ru/anytour/Other',
    'hold'=>'pending_content_verification']);
$mixedScope = [$tg, $protected, $pending];
$mixedBytes = json_encode($mixedScope, JSON_THROW_ON_ERROR);
$mixed = $plan;
$mixed['targets_sha256'] = hash('sha256', $mixedBytes);
$mixed['eligible_hotels'] = 1;
$mixed['plans'] = [$plan['plans'][0]];
$mixed['held_targets'] = [$pending, $protected];
$mixed['held'] = [['hotel_id'=>174, 'reason'=>'all_targets_held']];
promotedPriceCheck(PromotedHotelPriceWriter::jobsForPlan($mixed, $feedHash, $mixedBytes) === [$jobs[0]],
    'held_max_interfered_with_telegram');
$missingHolds = $mixed;
unset($missingHolds['held_targets']);
$rejectPlan($missingHolds, $mixedScope, 'price_plan_mismatch');
foreach ([[$pending, $pending], [$pending, array_replace($protected, ['hold'=>'pending_content_verification'])],
    [$protected], null] as $invalidHolds) {
    $rejectPlan(array_replace($mixed, ['held_targets'=>$invalidHolds]), $mixedScope, 'price_plan_mismatch');
}
$forged = $mixed;
$forged['plans'][0] += ['max_url'=>$protected['url'], 'max_publication_id'=>$protected['publication_id']];
$rejectPlan($forged, $mixedScope, 'price_plan_mismatch');
$forged = $mixed;
$forged['held'][0]['reason'] = 'missing_or_duplicate_feed_offer';
$rejectPlan($forged, $mixedScope, 'price_plan_mismatch');
$forged['held'] = [];
$forged['eligible_hotels'] = 2;
$forged['plans'][] = ['hotel_id'=>174, 'price_block'=>$price];
$rejectPlan($forged, $mixedScope, 'price_plan_mismatch');
foreach ([null, true, '', 'approved'] as $invalidReason) {
    $rejectPlan($mixed, [$tg, array_replace($protected, ['hold'=>$invalidReason]), $pending], 'invalid_promoted_target');
}
$digest = hash('sha256', 'exact archived MAX button URL');
$pinnedScope = [$tg, $max + ['button_url_sha256'=>$digest]];
$pinnedBytes = json_encode($pinnedScope, JSON_THROW_ON_ERROR);
$pinnedPlan = $plan;
$pinnedPlan['targets_sha256'] = hash('sha256', $pinnedBytes);
$pinnedPlan['plans'][1]['button_url_sha256'] = str_repeat('0',64);
$pinnedJobs = PromotedHotelPriceWriter::jobsForPlan($pinnedPlan, $feedHash, $pinnedBytes);
promotedPriceCheck($pinnedJobs === [$jobs[0], $jobs[1] + ['button_url_sha256'=>$digest]], 'untrusted_button_digest');
foreach ([strtoupper($digest), '', null] as $badHash) {
    $rejectPlan($plan, [$tg, $max + ['button_url_sha256'=>$badHash]], 'invalid_promoted_target');
}
$rejectPlan($plan, [$tg + ['button_url_sha256'=>$digest], $max], 'invalid_promoted_target');
$rejectPlan($plan, [$tg, $max + ['unknown_metadata'=>1]], 'invalid_promoted_target');

/** A successful native edit whose public readback was delayed, entirely offline. */
function promotedPriceReconciliationFixture(string $platform): array
{
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    createChannelPostRegistryFixture($pdo);
    $pdo->exec("INSERT INTO projects VALUES (1,'anytour','AnyTour',1)");
    $pdo->prepare('INSERT INTO conversation_sources VALUES (11,1,?,?,?,?,?)')
        ->execute(['price_fixture', 'Price fixture', $platform, 1, 'manager']);
    $registry = new ChannelPostRegistryService($pdo);
    $channelId = $platform === 'telegram' ? '-1001845835645' : '-68765999669267';
    $channel = $registry->configureChannel(['project_key'=>'anytour', 'platform'=>$platform,
        'bot_key'=>'fixture_bot', 'channel_id'=>$channelId, 'source_key'=>'price_fixture',
        'display_name'=>'Price fixture', 'bot_url'=>($platform === 'telegram' ? 'https://t.me/' : 'https://max.ru/').'fixture_bot',
        'is_enabled'=>true]);
    $hotel = 415;
    $mid = $platform === 'telegram' ? '1754' : 'mid.'.str_repeat('a',32);
    $url = $platform === 'telegram' ? 'https://t.me/anytour/1754' : 'https://max.ru/anytour/AaHzN34rD6Q';
    $observed = new DateTimeImmutable('-1 hour', new DateTimeZone('Europe/Moscow'));
    $block = "💰 От 102 233 ₽ за двоих\n✈️ Вылет из Москвы ".$observed->modify('+30 days')->format('d.m.Y')." · 5 ночей\n"
        ."👥 2 взрослых\n🛏 standard room\n🍽 Всё включено\nЦена найдена мониторингом "
        .$observed->format('d.m.Y, H:i')." МСК. Стоимость и наличие могут измениться.";
    $text = "✈️ Seagull & Sea\n\nХургада, Египет";
    if ($platform === 'telegram') {
        $raw = ['message_id'=>(int)$mid, 'date'=>time()-7200,
            'chat'=>['id'=>$channelId, 'type'=>'channel', 'username'=>'anytour'], 'caption'=>$text,
            'photo'=>[['file_id'=>'fixture-private', 'file_unique_id'=>'fixture-stable', 'width'=>1000, 'height'=>1000]]];
    } else {
        $raw = ['timestamp'=>(time()-7200)*1000, 'url'=>$url,
            'recipient'=>['chat_id'=>$channelId, 'chat_type'=>'channel'],
            'body'=>['mid'=>$mid, 'text'=>$text, 'attachments'=>[['type'=>'image', 'payload'=>['photo_id'=>'12345']]]]];
    }
    $adapt = $platform === 'telegram' ? ChannelPostIncomingAdapter::telegramSnapshot(...) : ChannelPostIncomingAdapter::maxSnapshot(...);
    $snapshot = $adapt($raw);
    $snapshot['metadata']['hotel_catalog_id'] = $hotel;
    $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot);
    // The Telegram fixture is an original configured target so run() can exercise its real queue.
    if ($platform === 'telegram') {
        $pdo->exec("INSERT INTO sqlite_sequence (name,seq) VALUES ('post_publications',19)");
    }
    $original = $registry->registerPublication('anytour', $platform, 'fixture_bot', $channelId, $mid, $snapshot);
    promotedPriceCheck(is_array($original) && $registry->confirmObservedButton($original['publication_id'], $original['version_id']),
        'reconciliation_original_fixture_failed');
    $button = ['text'=>$channel['button_text'], 'url'=>ChannelPostButtonTransport::buttonUrl($original)];
    $new = PromotedHotelPriceWriter::revision($text, $block, $platform === 'telegram');
    $at = (time()-60)*1000;
    if ($platform === 'telegram') {
        $raw['caption'] = $new;
        $raw['edit_date'] = intdiv($at,1000);
        $raw['reply_markup'] = ['inline_keyboard'=>[[$button]]];
    } else {
        $raw['body']['text'] = $new;
        $raw['body']['attachments'][] = ['type'=>'inline_keyboard', 'payload'=>['buttons'=>[[['type'=>'link']+$button]]]];
    }
    $snapshot = $adapt($raw);
    $snapshot['metadata'] += ['hotel_catalog_id'=>$hotel, 'source_event_id'=>'promoted-price:'.$original['publication_id'].':'.$at,
        'observation_kind'=>'authorized_admin_content_edit', 'source_revision_ms'=>(string)$at];
    $snapshot['content_hash'] = ChannelPostIncomingAdapter::contentFingerprint($snapshot, '', $channel['bot_url']);
    $post = $registry->registerPublication('anytour', $platform, 'fixture_bot', $channelId, $mid, $snapshot);
    promotedPriceCheck(is_array($post) && $post['version_id'] !== $original['version_id']
        && $registry->confirmObservedButton($post['publication_id'], $post['version_id'],
            ['verified'=>true, 'button_verified'=>true, 'content_preserved'=>true, 'write_attempts'=>0]),
        'reconciliation_provider_fixture_failed');
    $post = $registry->publication($post['publication_id']);
    $receipt = ['state'=>'provider_verified', 'platform'=>$platform, 'hotel'=>$hotel, 'url'=>$url,
        'version'=>$original['version_id'], 'at'=>$at, 'next_hash'=>hash('sha256',$new), 'new_version'=>$post['version_id']];
    $directory = sys_get_temp_dir().'/promoted-price-regression-'.bin2hex(random_bytes(8));
    promotedPriceCheck(mkdir($directory,0700), 'reconciliation_temp_directory_failed');
    $path = $directory.'/'.$post['publication_id'].'.json';
    file_put_contents($path, json_encode($receipt,JSON_THROW_ON_ERROR)."\n");
    return compact('pdo','registry','post','original','platform','hotel','url','block','receipt','directory','path')
        + ['public'=>['caption'=>$new, 'buttons'=>$platform === 'telegram' ? [$button] : []]];
}

function promotedPriceRegistryState(PDO $pdo): array
{
    $rows = [];
    foreach (['post_channels','post_publications','post_versions','post_observations'] as $table) {
        $rows[$table] = $pdo->query('SELECT * FROM '.$table.' ORDER BY 1,2')->fetchAll();
    }
    return $rows;
}

/** Execute the real private update path; the SQLite registry is read-only here. */
function promotedPriceReconcile(array $fixture, bool $apply, ?Closure $duringRead = null, ?Closure $requireWindow = null): array
{
    $pdo = $fixture['pdo'];
    $expected = promotedPriceRegistryState($pdo);
    $changes = (int)$pdo->query('SELECT total_changes()')->fetchColumn();
    $reads = 0;
    $reader = static function (string $platform, string $url) use ($fixture,$duringRead,$pdo,&$expected,&$changes,&$reads): array {
        promotedPriceCheck($platform === $fixture['platform'] && $url === $fixture['url'], 'reconciliation_public_target_changed');
        $reads++;
        if ($duringRead !== null) {
            $pdo->exec('PRAGMA query_only=OFF');
            try { $duringRead($fixture); } finally { $pdo->exec('PRAGMA query_only=ON'); }
            $expected = promotedPriceRegistryState($pdo);
            $changes = (int)$pdo->query('SELECT total_changes()')->fetchColumn();
        }
        return $fixture['public'];
    };
    $writer = new PromotedHotelPriceWriter($pdo, $fixture['registry'], $fixture['directory'], $reader, $requireWindow);
    $attempted = false;
    $unresolved = null;
    $answer = null;
    $error = null;
    $pdo->exec('PRAGMA query_only=ON');
    try {
        $answer = (new ReflectionMethod($writer,'update'))->invokeArgs($writer,
            [$fixture['post']['publication_id'], $fixture['platform'], $fixture['url'], $fixture['hotel'], $fixture['block'],
                $apply, &$attempted, &$unresolved, $fixture['button_url_sha256'] ?? null]);
    } catch (Throwable $failure) {
        $error = $failure->getMessage();
    } finally {
        $pdo->exec('PRAGMA query_only=OFF');
    }
    promotedPriceCheck(!$attempted, 'reconciliation_attempted_provider_write');
    promotedPriceCheck(promotedPriceRegistryState($pdo) === $expected
        && (int)$pdo->query('SELECT total_changes()')->fetchColumn() === $changes, 'reconciliation_mutated_registry');
    return compact('answer','error','reads');
}

function promotedPriceReconciliationCase(string $platform, Closure $check): void
{
    $fixture = promotedPriceReconciliationFixture($platform);
    try { $check($fixture); } finally {
        foreach (glob($fixture['directory'].'/*') as $path) unlink($path);
        rmdir($fixture['directory']);
    }
}

function promotedPriceJournalIdentity(string $path): array
{
    clearstatcache(true,$path);
    return ['bytes'=>file_get_contents($path), 'inode'=>fileinode($path)];
}

promotedPriceReconciliationCase('max', static function (array $fixture): void {
    $before = promotedPriceJournalIdentity($fixture['path']);
    $fixture['button_url_sha256'] = hash('sha256','another hotel button');
    promotedPriceReconciliationHeld($fixture, 'original_hotel_button_mismatch', null, 0);
    $fixture['button_url_sha256'] = hash('sha256', ChannelPostButtonTransport::buttonUrl($fixture['post']));
    $result = promotedPriceReconcile($fixture, false);
    promotedPriceCheck($result['error'] === null && $result['answer']['result'] === 'already_current'
        && promotedPriceJournalIdentity($fixture['path']) === $before, 'matching_button_pin_rejected');
});

function promotedPriceReconciliationHeld(array $fixture, string $reason, ?Closure $duringRead = null, int $reads = 1): void
{
    $before = promotedPriceJournalIdentity($fixture['path']);
    $result = promotedPriceReconcile($fixture, true, $duringRead);
    promotedPriceCheck($result['error'] === $reason && $result['answer'] === null && $result['reads'] === $reads,
        'reconciliation_wrong_rejection:'.$reason.':'.($result['error'] ?? 'none'));
    promotedPriceCheck(promotedPriceJournalIdentity($fixture['path']) === $before, 'held_reconciliation_changed_journal');
}

// No bootstrap or provider credentials: an accidental native branch cannot use live APIs.
promotedPriceCheck(!defined('MAX_SEARCH_TOKEN') && !defined('TELEGRAM_BOT_TOKEN'), 'reconciliation_fixture_loaded_provider_credentials');
foreach (['telegram','max'] as $platform) {
    promotedPriceReconciliationCase($platform, static function (array $fixture): void {
        $before = promotedPriceJournalIdentity($fixture['path']);
        $inspect = promotedPriceReconcile($fixture, false);
        promotedPriceCheck($inspect['error'] === null && $inspect['reads'] === 1
            && $inspect['answer'] === ['result'=>'already_current', 'public_verified'=>true]
            && promotedPriceJournalIdentity($fixture['path']) === $before, 'reconciliation_inspect_changed_journal');
        $apply = promotedPriceReconcile($fixture, true);
        promotedPriceCheck($apply['error'] === null && $apply['reads'] === 1
            && $apply['answer'] === ['result'=>'already_current', 'public_verified'=>true], 'reconciliation_apply_failed');
        $verified = json_decode(file_get_contents($fixture['path']),true,16,JSON_THROW_ON_ERROR);
        promotedPriceCheck($verified === array_replace($fixture['receipt'], ['state'=>'verified']),
            'delayed_readback_journal_not_verified:'.$fixture['platform']);
        $verifiedFile = promotedPriceJournalIdentity($fixture['path']);
        $repeat = promotedPriceReconcile($fixture, true);
        promotedPriceCheck($repeat['error'] === null && $repeat['answer'] === $apply['answer']
            && promotedPriceJournalIdentity($fixture['path']) === $verifiedFile
            && glob($fixture['directory'].'/*') === [$fixture['path']], 'reconciliation_repeat_changed_journal');
    });
}

promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    unlink($fixture['path']);
    $result = promotedPriceReconcile($fixture, true);
    promotedPriceCheck($result['error'] === null && $result['answer'] === ['result'=>'already_current','public_verified'=>true]
        && glob($fixture['directory'].'/*') === [], 'already_current_without_receipt_created_journal');
});

promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    $receipt = array_replace($fixture['receipt'], ['state'=>'started']);
    unset($receipt['new_version']);
    file_put_contents($fixture['path'],json_encode($receipt,JSON_THROW_ON_ERROR)."\n");
    promotedPriceReconciliationHeld($fixture,'previous_price_edit_unknown',null,0);
    $before = promotedPriceJournalIdentity($fixture['path']);
    $inspect = promotedPriceReconcile($fixture,false);
    promotedPriceCheck($inspect['error'] === 'previous_price_edit_unknown' && $inspect['reads'] === 0
        && promotedPriceJournalIdentity($fixture['path']) === $before, 'started_inspect_lost_unknown_fence');
});

foreach (['telegram','max'] as $platform) {
    promotedPriceReconciliationCase($platform, static function (array $fixture): void {
        $fixture['public']['caption'] = 'The public cache still contains the previous caption';
        promotedPriceReconciliationHeld($fixture,'public_caption_differs_from_registry');
    });
}
// The read may return the expected public text after the corresponding local operation changed.
foreach (['telegram','max'] as $platform) {
    foreach (['window','version','claim','journal','during_guard','ok'] as $race) {
        promotedPriceReconciliationCase($platform, static function (array $fixture) use ($race): void {
            $post = $fixture['post'];
            $path = $fixture['path'];
            $expected = $fixture['receipt'];
            $reads = $guards = 0;
            $claim = static function () use ($fixture): void {
                $fixture['pdo']->prepare("UPDATE post_versions SET state='unknown' WHERE id=?")
                    ->execute([$fixture['original']['version_id']]);
            };
            $reader = static function () use ($fixture,$race,$path,$claim,&$expected,&$reads): array {
                $reads++;
                if ($race === 'version') {
                    $fixture['pdo']->prepare('UPDATE post_publications SET current_version_id=? WHERE id=?')
                        ->execute([$fixture['original']['version_id'],$fixture['post']['publication_id']]);
                }
                if ($race === 'claim') $claim();
                if ($race === 'journal') {
                    $expected['state'] = 'started';
                    file_put_contents($path, json_encode($expected, JSON_THROW_ON_ERROR));
                }
                return $fixture['public'];
            };
            $guard = static function () use ($race,$claim,&$guards): void {
                $guards++;
                if ($race === 'window') throw new RuntimeException('fixture_window_revoked');
                if ($race === 'during_guard') $claim();
            };
            $writer = new PromotedHotelPriceWriter($fixture['pdo'],$fixture['registry'],$fixture['directory'],$reader,$guard);
            $answer = $error = null;
            try {
                $answer = (new ReflectionMethod($writer,'confirmPublicEdit'))->invoke($writer,$post['publication_id'],
                    $fixture['receipt'],$fixture['public']['caption'],[['text'=>ChannelPostButtonTransport::buttonLabel($post),
                        'url'=>ChannelPostButtonTransport::buttonUrl($post)]],$post);
            } catch (RuntimeException $failure) {
                $error = $failure->getMessage();
                if ($race === 'window') promotedPriceCheck($failure instanceof PromotedHotelPriceWindowClosed, 'window_not_propagated');
            }
            $reason = match ($race) {
                'window'=>'fixture_window_revoked', 'version'=>'publication_changed_before_reconcile',
                'claim','during_guard'=>'publication_claim_changed_before_reconcile',
                'journal'=>'price_journal_changed_before_reconcile', 'ok'=>null,
            };
            if ($race === 'ok') $expected['state'] = 'verified';
            promotedPriceCheck($error === $reason && $answer === ($race === 'ok' ? true : null)
                && $reads === 1 && $guards === 1 && json_decode(file_get_contents($path),true,16,JSON_THROW_ON_ERROR) === $expected,
                'post_edit_race:'.$fixture['platform'].':'.$race);
        });
    }
    promotedPriceReconciliationCase($platform, static function (array $fixture): void {
        $changed = array_replace($fixture['receipt'], ['state'=>'started']);
        $out = promotedPriceReconcile($fixture,true,static function () use ($fixture,$changed): void {
            file_put_contents($fixture['path'],json_encode($changed,JSON_THROW_ON_ERROR));
        });
        promotedPriceCheck($out['error'] === 'price_journal_changed_before_reconcile'
            && json_decode(file_get_contents($fixture['path']),true,16,JSON_THROW_ON_ERROR) === $changed,
            'reconciliation_overwrote_replacement_journal');
    });
}

// Exercise individual readbacks without sleeping or sending a provider request.
foreach (['telegram', 'max'] as $platform) {
    promotedPriceReconciliationCase($platform, static function (array $fixture): void {
        $before = promotedPriceJournalIdentity($fixture['path']);
        $public = $fixture['public'];
        $reads = 0;
        $reader = static function (string $platform, string $url) use ($fixture, &$public, &$reads): array {
            promotedPriceCheck($platform === $fixture['platform'] && $url === $fixture['url'], 'readback_target_changed');
            $reads++;
            return $public;
        };
        $fixture['pdo']->exec('PRAGMA query_only=ON');
        $writer = new PromotedHotelPriceWriter($fixture['pdo'], $fixture['registry'], $fixture['directory'], $reader);
        $confirm = new ReflectionMethod($writer, 'confirmPublicEdit');
        $args = [$writer, $fixture['post']['publication_id'], $fixture['receipt'],
            $public['caption'], [['text'=>ChannelPostButtonTransport::buttonLabel($fixture['post']),
                'url'=>ChannelPostButtonTransport::buttonUrl($fixture['post'])]],$fixture['post']];
        $public['caption'] = 'Previous caption';
        promotedPriceCheck(!$confirm->invoke(...$args) && promotedPriceJournalIdentity($fixture['path']) === $before,
            'readback_accepted_previous_caption');
        $public = $fixture['public'];
        if ($fixture['platform'] === 'telegram') {
            $public['buttons'][0]['url'] = 'https://example.invalid/other';
            promotedPriceCheck(!$confirm->invoke(...$args) && promotedPriceJournalIdentity($fixture['path']) === $before,
                'readback_combined_two_different_responses');
            $public = $fixture['public'];
        }
        promotedPriceCheck($confirm->invoke(...$args) && $reads === ($fixture['platform'] === 'telegram' ? 3 : 2)
            && json_decode(file_get_contents($fixture['path']), true, 16, JSON_THROW_ON_ERROR)
                === array_replace($fixture['receipt'], ['state'=>'verified']), 'readback_confirmation_failed');
    });
}

foreach (['missing','wrong_url','wrong_text','extra'] as $case) {
    promotedPriceReconciliationCase('telegram', static function (array $fixture) use ($case): void {
        if ($case === 'missing') $fixture['public']['buttons'] = [];
        if ($case === 'wrong_text') $fixture['public']['buttons'][0]['text'] = 'Other';
        if ($case === 'wrong_url') $fixture['public']['buttons'][0]['url'] = 'https://t.me/fixture_bot?start=p_foreign';
        if ($case === 'extra') $fixture['public']['buttons'][] = ['text'=>'Other','url'=>'https://example.invalid'];
        promotedPriceReconciliationHeld($fixture,'public_telegram_button_unverified');

        // A verified receipt, or no receipt, must not hide a changed public button.
        $verified = array_replace($fixture['receipt'], ['state'=>'verified']);
        file_put_contents($fixture['path'], json_encode($verified, JSON_THROW_ON_ERROR));
        promotedPriceReconciliationHeld($fixture,'public_telegram_button_unverified');
        unlink($fixture['path']);
        foreach ([false, true] as $apply) {
            $result = promotedPriceReconcile($fixture, $apply);
            promotedPriceCheck($result === ['answer'=>null,'error'=>'public_telegram_button_unverified','reads'=>1]
                && !file_exists($fixture['path']), 'current_price_accepted_wrong_button:'.$case);
        }
    });
}

foreach (['telegram', 'max'] as $platform) {
    promotedPriceReconciliationCase($platform, static function (array $fixture): void {
        $open = true;
        $rejected = false;
        $revoke = static function () use (&$open): void { $open = false; };
        $requireWindow = static function () use (&$open, &$rejected): void {
            if (!$open) {
                $rejected = true;
                throw new RuntimeException('fixture_window_revoked');
            }
        };
        $before = promotedPriceJournalIdentity($fixture['path']);
        $result = promotedPriceReconcile($fixture, true, $revoke, $requireWindow);
        promotedPriceCheck($rejected && $result['error'] !== null && $result['answer'] === null && $result['reads'] === 1,
            'revocation_during_read_accepted:'.$fixture['platform']);
        promotedPriceCheck(promotedPriceJournalIdentity($fixture['path']) === $before,
            'revocation_reconciled_journal:'.$fixture['platform']);
    });
}

function promotedPriceOfflinePlan(string $block): array
{
    $targetBytes = file_get_contents(__DIR__.'/../config/promoted_hotel_price_targets.json');
    $feedHash = hash('sha256', 'offline-promoted-window');
    $plans = $heldTargets = $allHotels = [];
    foreach (json_decode($targetBytes, true, 32, JSON_THROW_ON_ERROR) as $target) {
        $hotel = $target['hotel_id'];
        $allHotels[$hotel] = true;
        if (isset($target['hold'])) {
            $heldTargets[] = $target;
            continue;
        }
        $platform = $target['platform'];
        $plans[$hotel] ??= ['hotel_id'=>$hotel, 'price_block'=>$block];
        $plans[$hotel][$platform.'_url'] = $target['url'];
        $plans[$hotel][$platform.'_publication_id'] = $target['publication_id'];
    }
    $held = [];
    foreach (array_diff_key($allHotels, $plans) as $hotel => $_) {
        $held[] = ['hotel_id'=>$hotel, 'reason'=>'all_targets_held'];
    }
    $plan = ['feed_sha256'=>$feedHash, 'targets_sha256'=>hash('sha256', $targetBytes),
        'target_hotels'=>count($allHotels), 'eligible_hotels'=>count($plans), 'held'=>$held,
        'held_targets'=>$heldTargets, 'plans'=>array_values($plans)];
    return [$plan, $feedHash, PromotedHotelPriceWriter::jobsForPlan($plan, $feedHash, $targetBytes)];
}

promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    [$plan, $feedHash, $jobs] = promotedPriceOfflinePlan($fixture['block']);
    $calls = 0;
    $guard = static function () use (&$calls): void { $calls++; };
    $writer = new PromotedHotelPriceWriter($fixture['pdo'], $fixture['registry'], $fixture['directory'],
        static function (): array { throw new LogicException('unexpected_public_read'); }, $guard);
    $fixture['pdo']->exec('PRAGMA query_only=ON');
    $expectedId = $jobs[0]['publication'];
    promotedPriceCheck($writer->run($plan, $feedHash, true, null, []) === [], 'empty_scope_processed_job');
    $scoped = $writer->run($plan, $feedHash, true, null, [$expectedId]);
    promotedPriceCheck(array_column($scoped,'publication') === [$expectedId] && $calls === 1,
        'window_processed_outside_scope');
    foreach ([[$expectedId, [], 'publication_outside_scope'], [null, [strval($expectedId)], 'invalid_publication_scope'],
        [null, [$expectedId, $expectedId], 'invalid_publication_scope']] as [$single, $allowed, $reason]) {
        try {
            $writer->run($plan, $feedHash, true, $single, $allowed);
            throw new LogicException('invalid_scope_accepted');
        } catch (RuntimeException $failure) {
            promotedPriceCheck($failure->getMessage() === $reason && $calls === 1, 'invalid_scope_processed_job');
        }
    }
});

promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    [$plan, $feedHash, $jobs] = promotedPriceOfflinePlan($fixture['block']);
    promotedPriceCheck(count($jobs) > 2, 'window_stop_needs_three_real_targets');

    // The first two targets are absent from this in-memory registry.
    $calls = 0;
    $guard = static function () use (&$calls): void {
        if (++$calls > 1) throw new RuntimeException('fixture_window_revoked');
    };
    $reads = 0;
    $reader = static function () use (&$reads): array {
        $reads++;
        throw new LogicException('unexpected_public_read');
    };
    $writer = new PromotedHotelPriceWriter($fixture['pdo'], $fixture['registry'], $fixture['directory'], $reader, $guard);
    $before = promotedPriceJournalIdentity($fixture['path']);
    $expected = promotedPriceRegistryState($fixture['pdo']);
    $fixture['pdo']->exec('PRAGMA query_only=ON');
    $result = $writer->run($plan, $feedHash, true);
    promotedPriceCheck(array_column($result, 'publication') === [$jobs[0]['publication'], $jobs[1]['publication']]
        && array_column($result, 'result') === ['held_before_write', 'window_closed_before_write']
        && $calls === 2 && $reads === 0, 'revocation_did_not_stop_at_original_target');
    promotedPriceCheck(promotedPriceJournalIdentity($fixture['path']) === $before
        && promotedPriceRegistryState($fixture['pdo']) === $expected, 'revocation_changed_saved_state');
});

function promotedPriceNewerBlock(string $block): string
{
    $observed = new DateTimeImmutable('-10 minutes', new DateTimeZone('Europe/Moscow'));
    return preg_replace('/(?<=мониторингом )\d{2}\.\d{2}\.\d{4}, \d{2}:\d{2}(?= МСК)/u',
        $observed->format('d.m.Y, H:i'), str_replace('102 233', '102 222', $block));
}

foreach (['max','telegram'] as $platform) {
    promotedPriceReconciliationCase($platform, static function (array $fixture): void {
        $fixture['block'] = promotedPriceNewerBlock($fixture['block']);
        $before = promotedPriceJournalIdentity($fixture['path']);
        $inspect = promotedPriceReconcile($fixture, false);
        promotedPriceCheck($inspect['error'] === null && ($inspect['answer']['result'] ?? null) === 'previous_edit_pending'
            && $inspect['reads'] === 1 && promotedPriceJournalIdentity($fixture['path']) === $before,
            'inspect_consumed_prior_or_newer_offer:'.$fixture['platform']);
        $apply = promotedPriceReconcile($fixture, true);
        promotedPriceCheck($apply['answer'] === ['result'=>'previous_edit_reconciled', 'public_verified'=>true]
            && $apply['error'] === null && $apply['reads'] === 1, 'new_offer_overrode_original_pending_receipt');
        $saved = json_decode(file_get_contents($fixture['path']), true, 16, JSON_THROW_ON_ERROR);
        promotedPriceCheck($saved === array_replace($fixture['receipt'], ['state'=>'verified']),
            'new_offer_changed_confirmed_edit_identity');
    });
}
foreach (['changed_receipt','public_mismatch','changed_button'] as $case) {
    promotedPriceReconciliationCase('telegram', static function (array $fixture) use ($case): void {
        $fixture['block'] = promotedPriceNewerBlock($fixture['block']);
        if ($case === 'changed_receipt') {
            $receipt = array_replace($fixture['receipt'], ['next_hash'=>hash('sha256', 'other caption')]);
            file_put_contents($fixture['path'], json_encode($receipt,JSON_THROW_ON_ERROR)."\n");
            $reason = 'previous_price_receipt_mismatch';
        } elseif ($case === 'public_mismatch') {
            $fixture['public']['caption'] = 'Earlier caption';
            $reason = 'public_caption_differs_from_registry';
        } else {
            $fixture['public']['buttons'][0]['url'] = 'https://t.me/fixture_bot?start=p_foreign';
            $reason = 'public_telegram_button_unverified';
        }
        promotedPriceReconciliationHeld($fixture, $reason);
    });
}

foreach (['started', 'provider_verified'] as $priorState) {
    promotedPriceReconciliationCase('telegram', static function (array $fixture) use ($priorState): void {
        if ($priorState === 'started') {
            $prior = array_replace($fixture['receipt'], ['state'=>'started']);
            unset($prior['new_version']);
            file_put_contents($fixture['path'], json_encode($prior,JSON_THROW_ON_ERROR)."\n");
        }
        $postId = $fixture['post']['publication_id'];
        [$plan, $feedHash, $jobs] = promotedPriceOfflinePlan(promotedPriceNewerBlock($fixture['block']));
        $jobIds = array_column($jobs, 'publication');
        $offset = array_search($postId, $jobIds, true);
        promotedPriceCheck(is_int($offset) && $offset < count($jobs)-1, 'pending_fixture_has_no_independent_successor');
        $before = promotedPriceJournalIdentity($fixture['path']);
        $registry = promotedPriceRegistryState($fixture['pdo']);
        $reads = 0;
        $reader = static function (string $platform, string $url) use ($fixture, &$reads): array {
            $reads++;
            promotedPriceCheck($platform === 'telegram' && $url === $fixture['url'], 'unexpected_public_target');
            return ['caption'=>'Earlier caption', 'buttons'=>$fixture['public']['buttons']];
        };
        $fixture['pdo']->exec('PRAGMA query_only=ON');
        $writer = new PromotedHotelPriceWriter($fixture['pdo'], $fixture['registry'], $fixture['directory'], $reader);
        $rows = $writer->run($plan, $feedHash, true);
        promotedPriceCheck(array_column($rows, 'publication') === $jobIds
            && $rows[$offset+1]['result'] === 'held_before_write', 'prior_receipt_blocked_independent_target');
        $expected = $priorState === 'started' ? 'unknown_after_write' : 'provider_verified_public_pending';
        $reason = $priorState === 'started' ? 'previous_price_edit_unknown' : 'public_caption_differs_from_registry';
        promotedPriceCheck($rows[$offset]['result'] === $expected && $rows[$offset]['reason'] === $reason
            && $reads === ($priorState === 'started' ? 0 : 1), 'original_outcome_lost_in_batch:'.$priorState);
        promotedPriceCheck(promotedPriceJournalIdentity($fixture['path']) === $before
            && promotedPriceRegistryState($fixture['pdo']) === $registry, 'unresolved_original_receipt_was_rewritten');
    });
}

// A cached public match cannot authorize a different receipt, even when its types can be coerced.
foreach (['platform','hotel','url','version','new_version','at','next_hash','missing_at',
    'hotel_type','version_type','new_version_type','at_type'] as $case) {
    promotedPriceReconciliationCase('telegram', static function (array $fixture) use ($case): void {
        $receipt = $fixture['receipt'];
        switch ($case) {
            case 'platform': $receipt['platform'] = 'max'; break;
            case 'hotel': $receipt['hotel']++; break;
            case 'url': $receipt['url'] = 'https://t.me/anytour/1755'; break;
            case 'version': $receipt['version'] = 0; break;
            case 'new_version': $receipt['new_version']++; break;
            case 'at': $receipt['at'] = 0; break;
            case 'next_hash': $receipt['next_hash'] = hash('sha256','different caption'); break;
            case 'missing_at': unset($receipt['at']); break;
            default:
                $field = substr($case,0,-5);
                $receipt[$field] = (string)$receipt[$field];
        }
        file_put_contents($fixture['path'],json_encode($receipt,JSON_THROW_ON_ERROR)."\n");
        promotedPriceReconciliationHeld($fixture,'previous_price_receipt_mismatch');
    });
}
foreach (['different_publication','different_attempt','observation_kind'] as $case) {
    promotedPriceReconciliationCase('telegram', static function (array $fixture) use ($case): void {
        $snapshot = $fixture['post']['snapshot'];
        if ($case === 'different_publication') {
            $snapshot['metadata']['source_event_id'] = 'promoted-price:'.($fixture['post']['publication_id']+1).':'.$fixture['receipt']['at'];
        } elseif ($case === 'different_attempt') {
            $snapshot['metadata']['source_event_id'] = 'promoted-price:'.$fixture['post']['publication_id'].':'.($fixture['receipt']['at']+1);
        } else {
            $snapshot['metadata']['observation_kind'] = 'public_read';
        }
        $fixture['pdo']->prepare('UPDATE post_versions SET snapshot_json=? WHERE id=?')
            ->execute([json_encode($snapshot,JSON_THROW_ON_ERROR),$fixture['post']['version_id']]);
        promotedPriceReconciliationHeld($fixture,'previous_price_receipt_mismatch');
    });
}

promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    promotedPriceReconciliationHeld($fixture,'publication_changed_before_reconcile',static function (array $raced): void {
        $raced['pdo']->prepare('UPDATE post_publications SET current_version_id=? WHERE id=?')
            ->execute([$raced['original']['version_id'],$raced['post']['publication_id']]);
    });
});
promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    // An older version's new claim is invisible in publication(), so the claim query must be fresh too.
    promotedPriceReconciliationHeld($fixture,'publication_claim_changed_before_reconcile',static function (array $raced): void {
        $raced['pdo']->prepare("UPDATE post_versions SET claim_token='other-worker',claimed_at=? WHERE id=?")
            ->execute([gmdate('Y-m-d H:i:s'),$raced['original']['version_id']]);
    });
});
promotedPriceReconciliationCase('telegram', static function (array $fixture): void {
    $fixture['pdo']->prepare("UPDATE post_versions SET state='unknown' WHERE id=?")
        ->execute([$fixture['original']['version_id']]);
    promotedPriceReconciliationHeld($fixture,'original_operation_held',null,0);
});
require_once __DIR__.'/promoted_hotel_price_scope_cases.php';
echo "promoted hotel price editor regression passed\n";
