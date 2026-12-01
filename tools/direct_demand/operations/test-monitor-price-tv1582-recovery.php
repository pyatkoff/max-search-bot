<?php
declare(strict_types=1);

// Offline public preimage checks. These are the two public stock offers for TV1582.
require __DIR__.'/monitor-price-hook-contract.php';
require __DIR__.'/monitor-price-tv1582-recovery.php';

function hook_need(bool $condition, string $why): void {
    if (!$condition) throw new RuntimeException($why);
}
function mustStop(callable $operation, array $reasons): void {
    try {
        $operation();
    } catch (RuntimeException $error) {
        if (!in_array($error->getMessage(), $reasons, true)) throw $error;
        return;
    }
    throw new RuntimeException('Expected stop '.implode(' or ', $reasons));
}

$max = <<<'XML'
<offer id="max_1582">
        <url><![CDATA[https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}_campaign_{campaign_id}_ctx1_eyJwb3N0X2lkIjoiaDFfZGE0NzVmMTMwMTNjZGE4N2JiZGE2MzllYmNjM2JiNzkiLCJvZmZlcl9pZCI6Im1heF8xNTgyIn0]]></url>
        <price>115454</price>
        <currencyId>RUB</currencyId>
        <description>✈️ Туры в VOYAGE BELEK GOLF &amp; SPA
📍 Турция · Белек

💰 От 115 454 ₽ за двоих
✈️ Вылет из Москвы 29.11.2026 · 5 ночей
👥 2 взрослых
🛏 b block land (32 m2)
🍽 Ультра всё включено
Цена найдена мониторингом 27.11.2026, 02:01 МСК. Стоимость и наличие могут измениться.

• Пляж на Средиземном море.
• Бассейны и аквапарк с горками.
• Детский клуб Tugi.

Узнать стоимость тура</description>
        <categoryId>1</categoryId>
        <picture>https://raw.githubusercontent.com/pyatkoff/max-search-bot/5e9aa17d09d0499ffd3c40c3c335318d02bfde06/.github/traffic-publish/commercial-batch-20261103-31/1582.png</picture>
        <name>Туры в Voyage Belek Golf &amp; Spa</name>
        <custom_label_0>max</custom_label_0>
        <custom_label_1>Белек</custom_label_1>
      </offer>
XML;
$telegram = <<<'XML'
<offer id="tg_1582">
        <url>https://t.me/any_toour/147</url>
        <price>115454</price>
        <currencyId>RUB</currencyId>
        <description>✈️ Туры в VOYAGE BELEK GOLF &amp; SPA
📍 Турция · Белек

Пляж на Средиземном море.

• Бассейны и аквапарк с горками.
• Детский клуб Tugi.

💰 От 115 454 ₽ за двоих
✈️ Вылет из Москвы 29.11.2026 · 5 ночей
👥 2 взрослых
🛏 b block land (32 m2)
🍽 Ультра всё включено
Цена найдена мониторингом 27.11.2026, 02:01 МСК. Стоимость и наличие могут измениться.

Узнать стоимость тура</description>
        <categoryId>1</categoryId>
        <picture>https://raw.githubusercontent.com/pyatkoff/max-search-bot/5e9aa17d09d0499ffd3c40c3c335318d02bfde06/.github/traffic-publish/commercial-batch-20261103-31/1582.png</picture>
        <name>Путевки в Voyage Belek Golf &amp; Spa</name>
        <custom_label_0>telegram</custom_label_0>
        <custom_label_1>Белек</custom_label_1>
      </offer>
XML;
$feed = static fn(string ...$offers): string =>
    '<?xml version="1.0" encoding="UTF-8"?><yml_catalog><shop><offers>'.implode('', $offers).'</offers></shop></yml_catalog>';
$maxName = 'hotel-posts-max.xml';
$tgName = 'hotel-posts-telegram.xml';
$allName = 'hotel-posts-all.xml';
$other = '<offer id="max_999"><price>111</price></offer>';
monitor_tv1582_feed_before($maxName, $feed($max, $other));
monitor_tv1582_feed_before($tgName, $feed($telegram));
monitor_tv1582_feed_before($allName, $feed($other, $telegram, $max));

$changed = ['tv1582_original_offer_changed_stop'];
mustStop(fn() => monitor_tv1582_feed_before('other.xml', $feed($max)), ['tv1582_feed_name_stop']);
mustStop(fn() => monitor_tv1582_feed_before($maxName, $feed($other)), $changed);
mustStop(fn() => monitor_tv1582_feed_before($tgName, $feed($max)), $changed);
mustStop(fn() => monitor_tv1582_feed_before($allName, $feed($telegram)), $changed);
mustStop(fn() => monitor_tv1582_feed_before($allName, $feed($max, str_replace('115454', '132270', $telegram))), $changed);
mustStop(fn() => monitor_tv1582_feed_before($maxName, $feed(str_replace('29.11.2026', '06.12.2026', $max))), $changed);
mustStop(fn() => monitor_tv1582_feed_before($maxName, $feed($max, $max)), $changed);
mustStop(fn() => monitor_tv1582_feed_before($allName, $feed($telegram, $telegram, $max)), $changed);
$duplicate = "<offer source='other' id='max_1582'><price>132270</price></offer>";
mustStop(fn() => monitor_tv1582_feed_before($maxName, $feed($max, $duplicate)), $changed);
mustStop(fn() => monitor_tv1582_feed_before($maxName, $feed('<!--'.$max.'-->', $duplicate)), $changed);

$offer = new DOMDocument();
hook_need($offer->loadXML($telegram, LIBXML_NONET), 'invalid_test_xml');
$plain = $offer->getElementsByTagName('description')->item(0)->textContent;
$caption = '<div class="tgme_widget_message_text">'.nl2br(htmlspecialchars($plain, ENT_QUOTES, 'UTF-8'), false).'</div>';
$photo = '<a class="tgme_widget_message_photo_wrap"></a>';
$post = static fn(string $id, string $inside): string => '<div data-post="'.$id.'">'.$inside.'</div>';
$markup = $post('any_toour/147', $caption.$photo);
$pin = 'cfa4a2c96c779da0077a775e79a0b94d2fe34a2febc439399d785f4580438b2e';
hook_need(monitor_tv1582_public_caption($markup) === $pin, 'expected_public_telegram_caption');
foreach (['115 454'=>'132 270', '29.11.2026'=>'06.12.2026', 'Tugi'=>'Other'] as $old=>$new) {
    hook_need(monitor_tv1582_public_caption(str_replace($old, $new, $markup)) !== $pin, 'accepted_changed_caption');
}
$media = ['tv1582_tg_media_changed_stop'];
$identity = ['tv1582_tg_message_changed_stop'];
mustStop(fn() => monitor_tv1582_public_caption($post('any_toour/148', $caption.$photo)), $identity);
mustStop(fn() => monitor_tv1582_public_caption($markup.$markup), $identity);
mustStop(fn() => monitor_tv1582_public_caption($post('any_toour/147', $photo).$caption), $media);
mustStop(fn() => monitor_tv1582_public_caption($post('any_toour/147', $caption)), $media);
mustStop(fn() => monitor_tv1582_public_caption($post('any_toour/147', $caption.$photo.$photo)), $media);
mustStop(fn() => monitor_tv1582_public_caption($post('any_toour/147', $caption.$caption.$photo)), $media);

// The authentic prefix is private. Even reasonable-looking rows or appended completion
// cannot substitute for its four original lines. No acceptance hash is replaced in this test.
$fake = '{"operation":"commercial-monitor-price-h1582-090be3192ced4be979d94452c63d3243001b8f871e49b24dc7704d79ccd6d943","complete":false}';
mustStop(fn() => monitor_tv1582_child_evidence($fake), ['tv1582_child_incomplete_stop']);
$prefixChanged = ['tv1582_child_prefix_changed_stop'];
mustStop(fn() => monitor_tv1582_child_evidence(str_repeat($fake."\n", 3)), $prefixChanged);
mustStop(fn() => monitor_tv1582_child_evidence(str_repeat($fake."\n", 4)), $prefixChanged);
mustStop(fn() => monitor_tv1582_child_evidence(str_repeat($fake."\n", 4).'{"complete":true}'."\n"), $prefixChanged);
echo "TV1582 recovery public preimage and child prefix fixtures passed\n";

require __DIR__.'/test-monitor-price-tv1582-child.php';
