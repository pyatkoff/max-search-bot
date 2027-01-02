<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/services/Manager3SentTerms.php';

$checks=0;
$check=static function(bool $value,string $label)use(&$checks): void {
    if (!$value) throw new RuntimeException($label);
    ++$checks;
};
$sent=strtotime('2026-12-29 23:55:00 +0300');
$jan=strtotime('2027-01-12 00:00:00 +0300');
$read=static fn(string $text): array=>Manager3SentTerms::fromText(htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),$sent);
$hotel="🌴 Hidden & Private 4*";
$short="📅 12.01 на 🌙 7+1 ночей\n".$hotel."\n🔥 170 000 RUB";
$regular="✈️ из Казани → Египет, Хургада\n".str_replace('🔥',"🛌 Standard, 2 взрослых\n🍽 AI\n🔥",$short);
$second=str_replace(['Казани','Египет, Хургада','12.01','170 000 RUB'],['Москвы','Турция, Кемер','15.01','240 000 RUB за тур'],$regular);
$quote=$read($regular."\n".$second."\nПодробнее здесь: https://example.invalid/secret");
$check($quote['state']==='parsed' && count($quote['options'])===2,'pair of distinct options');
[$a,$b]=$quote['options'];
$check($a['departure']===$jan && $a['nights']===7 && $a['adults']===2
    && $a['city_key']===Manager3OfferGap::cityKey('Казань') && $a['destination']==='Египет'
    && $a['quoted_resort']==='хургада','typed first route, local rollover and hotel nights');
$check($a['display_rub']===170000 && !isset($a['amount']),'bare amount stays display only');
$check($b['amount']===240000 && $b['display_rub']===240000 && $b['departure']===$jan+3*86400
    && $b['city_key']===Manager3OfferGap::cityKey('Москва') && $b['quoted_resort']==='кемер','group and route bound to second offer');
$check(($read(str_replace('🌙 7+1','7',$second))['options'][0]['amount'] ?? null)===240000,
    'duration in nights is not a unit price');
$long="🌎 Таиланд\n🏩 Отель: *Hidden & Private 3**\n✈️ Вылет: 12.01\n🌛 Ночей: 8+1\n🛬 Обратно: 21.01\n"
    ."🛋️ Номер: deluxe room, 1 взрослый 1 ребенок (возраст 6)\n🥣 Питание: BB\n🔥 Цена: 190 400 RUB за тур";
$pair=$read($long."\n********\n".str_replace(['Таиланд','190 400 RUB за тур'],['Египет','203 500 RUB'],$long));
$check($pair['state']==='parsed' && count($pair['options'])===2,'two long templates');
[$a,$b]=$pair['options'];
$check($a['destination']==='Таиланд' && $a['departure']===$jan && $a['nights']===8
    && $a['adults']===1 && $a['children']===1 && $a['amount']===190400,'child, hotel nights and total');
$check($b['destination']==='Египет' && $b['display_rub']===203500 && !isset($b['amount']),'new country, no basis');
$compact="12.01, 7н, Hidden & Private 4*, AI - Все включено, 120 000 RUB";
foreach ([$short=>$jan,$hotel."\n📅 12.01 на 7 ночей\n🔥 170 000 RUB"=>$jan,$compact=>$jan,
    'Добрый день! '.$compact=>$jan,'Здравствуйте! 👋 '.$short=>$jan] as $entry=>$at) {
    $one=$read($entry);
    $check($one['state']==='parsed' && $one['options'][0]['departure']===$at && $one['options'][0]['nights']===7
        && !isset($one['options'][0]['amount']) && !isset($one['options'][0]['destination']),'no invented context');
}
$partial=$read($regular."\n".str_replace('12.01','31.02',$regular)."\n".$second);
$check($partial['state']==='incomplete' && count($partial['options'])===3
    && !isset($partial['options'][1]['departure']) && $partial['options'][2]['amount']===240000,'bad middle date keeps its place');
foreach ([' за человека',' за ночь',' аванс',' или 180 000 RUB',' за троих',' + сбор'] as $suffix) {
    $check(!isset($read($regular.$suffix)['options'][0]['amount']),'no group amount on unit or ambiguous price');
}
foreach (["Цена за человека\n".$second,$second."\nНа одного взрослого",$second."\nЦена за троих",
    $second."\n🛌 Twin, 3 взрослых",str_replace('Standard','1 взрослый',$second)] as $conflict) {
    $check(!isset($read($conflict)['options'][0]['amount']),'conflicting basis, price or room composition');
}
$missing=$read($regular."\n".$hotel."\n🔥 170 000 RUB\n".$second);
$check($missing['state']==='incomplete' && count($missing['options'])===3
    && $missing['options'][0]['display_rub']===170000 && !isset($missing['options'][1]['departure'])
    && $missing['options'][2]['amount']===240000,'a hotel missing its own date never shifts its neighbours');
$check($read(str_replace('2 взрослых','2 взрослых 2 ребёнка (возраст 11, 7)',$second))['options'][0]['children']===2,
    'child count, not the ages, may be archived');
$unrelated=$read("Связь person@example.invalid, +7 000 000-00-00\n".str_replace('Казани','Неведомая Фамилия',$regular));
$check(!isset($unrelated['options'][0]['city_key']) && !preg_match('~Hidden|Private|@|http|secret|000-00|Фамилия|Казани|Standard|deluxe~u',
    json_encode([$unrelated,$quote,$pair],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),'no raw fields');
foreach (['','Подборка https://example.invalid/?dates=12.01','🔥 125 000 RUB',"напоминаю\n".$regular,"нет мест\n".$short] as $none) {
    $check($read($none)===['state'=>'unknown','options'=>[]],'no sale evidence');
}
$batch=$read(implode("\n",array_fill(0,24,$short)));
$check($batch['state']==='parsed' && count($batch['options'])===24,'no twenty option cap');
$batch=$read(implode("\n",array_fill(0,53,$short)));
$check($batch['state']==='parsed' && count($batch['options'])===53,'retain every option in a bounded message');
$check(Manager3SentTerms::fromText("\xFF",$sent)['state']==='unknown' && $read(str_repeat('x',33000))['state']==='unknown'
    && Manager3SentTerms::fromText($regular,0)['state']==='unknown','invalid data or clock');
echo "OK $checks archived offer term checks\n";
