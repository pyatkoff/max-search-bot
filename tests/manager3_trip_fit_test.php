<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/../services/Manager3TripFit.php';

$check = static function (bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
};
$msk = static fn(string $date): int => (new DateTimeImmutable($date,new DateTimeZone('Europe/Moscow')))->getTimestamp();
$now=$msk('2026-12-27 21:00');
$window=static fn(string $from, string $to): array => ['from'=>$msk($from),'until'=>$msk($to)];
$range=static fn(int $min,int $max): array => ['min_nights'=>$min,'max_nights'=>$max];
$ask=static fn(string $text): array => Manager3TripFit::request($text,$now);
$period=$window('2027-01-02','2027-01-03');
$checks=$period+$range(8,9);
$check($ask('Вылет 02.01-03.01 на 8-9ночей')===$checks,'January after December and two different ranges');
$check($ask('Хотим вылететь 4–10 января')===$window('2027-01-04','2027-01-10')
    && $ask('С 4 по 10 января 2027')===$window('2027-01-04','2027-01-10')
    && $ask('С 27 февраля на 7 ночей')===$window('2027-02-27','2027-02-27')+$range(7,7),
    'month names, shared month, explicit year and single day');
$check($ask('30.12–02.01')===$window('2026-12-30','2027-01-02')
    && $ask('С 30 декабря по 2 января 2027')===$window('2026-12-30','2027-01-02')
    && $ask('02.01.27-03.01.27')===$period,'ranges respect the original customer calendar');
$check($ask('На восемь-девять ночей')===$range(8,9)
    && $ask('С 02.01 по 03.01 от 8 до 9 ночей')===$checks
    && $ask('14 ночей + 2 ночи в Бангкоке')===$range(16,16)
    && $ask('14 ночей Паттайя + 2 ночи в Бангкоке')===$range(16,16)
    && $ask('на семь ночей')===$range(7,7),'word answers and explicit two-stop total');
$target=$ask('Можно подобрать тур на одного человека в Таиланд, примерно с 4-10 января?');
$check($target===['target'=>$msk('2027-01-04'),'target_until'=>$msk('2027-01-10')]
    && $ask('Ориентировочно 02.01, на 8 ночей')===
    ['target'=>$msk('2027-01-02'),'target_until'=>$msk('2027-01-02')]+$range(8,8),'a soft window anchors timing only');
$start=$window('2027-01-02','2027-01-02');
$check($ask('Нужен тур в Хургаду на 8 ночей с 02.01, вернуться нужно 10.01.')===$start+$range(8,8)
    && $ask('Вылет 2 января, возвращаемся 12 января')===$start
    && $ask('Тур на 8 ночей с 02.01 по 10.01 вернуться')===$range(8,8)
    && $ask('Нужен тур на 8 ночей, вернуться нужно 10.01')===$range(8,8),
    'a return date cannot overwrite, extend or invent the departure');
$askFull=$ask("Вылет 02.01–03.01 на 8–9 ночей, бюджет 240\u{202F}000 ₽ на всех");
$check($askFull===$checks+['budget'=>240000]
    && $ask('Общий бюджет до 240 тыс. рублей')===['budget'=>240000],
    'only an explicitly scoped RUB ceiling is a party budget');
foreach (['Вылет 31.02 на 8 ночей','30 февраля','29.02.2027','10-4 января','12.13',
    'вылет 01.01 или 09.01','Прилет 4 января','от 8 и более',
    'обратно 12 января','Пока не решили, возможно 4 января','Не на 8 ночей','Если вылет 4 января?',
    'В прошлый раз 9 ночей','План изменился, вылет 02.01 отменили','Ранее писали «с 4 января на 10 ночей»',
    '7 или 10 ночей','7+2 ночи','7.5 ночей','от 7 ночей','9–7 ночей','7 дней','телефон +7 900 000 00 00',
    '7 ночей + 2 ночи в пути','14 ночей, максимум + 2 ночи','не больше 10 ночей','примерно на 10 ночей',
    '7 и 10 ночей','7 ночей плюс 2 ночи в самолёте','7 ночей мало','4 января слишком поздно',
    'Вылетали 7 января','Уже купили на 4 января','Нужен возврат, улетаем 4 января',
    'Общий бюджет 55 рублей','Общий бюджет 12000000 рублей','Бюджет на всех 200000-250000 руб.',
    '4 января 2025','На 12.01 нам отказали','Вылет 5 января под вопросом','В размере 1.5 млн руб.',
    'Бюджет на человека 80000 рублей','Общий бюджет 2000 EUR','Тур стоит 200 000 руб.','Детям 7 и 10 лет']
    as $i=>$text) $check($ask($text)===[],'ambiguous or invalid input '.$i);
$option=static fn(string $date,int $nights,int $price):array=>['departure'=>$msk($date),'nights'=>$nights,'amount'=>$price];
$fit=static fn(array $q,array $offers):array=>Manager3TripFit::compare($q,$offers,$now);
$outside=$option('2027-01-04',8,170000);
$short=$option('2027-01-02',5,180000);
$costly=$option('2027-01-02',8,250000);
$just=$option('2027-01-03',9,240000);
$best=$option('2027-01-02',8,230000);
$check($fit($askFull,[$outside,$short,$costly,$just,$best])===
    ['fit'=>'match','departure'=>$best['departure'],'amount'=>230000], 'cheapest full match beats cheaper incomplete offers');
$check($fit($askFull,[$outside,$short,$costly])===
    ['fit'=>'partial','departure'=>$outside['departure'],'amount'=>170000],
    'never merge a valid date from one option and valid nights from another');
$check($fit($askFull,[$costly])['fit']==='partial' && $fit($askFull,[$just])['fit']==='match'
    && $fit($askFull,[$option('2027-03-04',5,250000)])['fit']==='mismatch',
    'budget ceiling and date bounds are inclusive');
$check($fit([],[$best,$outside])===['fit'=>'unknown','departure'=>$outside['departure'],'amount'=>170000],
    'no evidence is not a match');
$check($fit($target,[$outside])['fit']==='unknown' && $fit($target,[$short])['fit']==='unknown',
    'a soft date is neither a mismatch nor a match');
$country=static fn(string $text):?string=>Manager3TripFit::destination($text);
$routes=static fn(string $text):?string=>Manager3TripFit::destination($text,true);
$route="✈️ из Москвы → Египет, Хургада";
$check($country('Можно тур в Хургаду на 8 ночей?')==='Египет'
    && $country('Египет')==='Египет' && $country('Ищем тур в Турцию')==='Турция'
    && $country('Для меня в Турцию')==='Турция' && $country('Нужен тур в Марса Алам')==='Египет'
    && $country('Хочу на Пхукет')==='Таиланд' && $country('Нужен тур в Таиланд, Паттайя')==='Таиланд',
    'one named destination or a resort resolves to a canonical country');
$check($routes("$route\n🌴 Somewhere, Турция\n✈ Москва → Египет, Шарм-эль-Шейх")==='Египет'
    && $routes('✈️ Дубай → Турция, Анталья')==='Турция','only the right side of a flight header can identify the destination');
foreach (['В Турцию или Египет','Были в Египте','Не в Турцию, а в Египет','Кроме Египта',
    'В Хургаду и на Пхукет','Из ОАЭ','Вылет из Египта','Давайте поменяем страну на Турцию',
    'В Турцию и Бразилию','Хургада-Пхукет','Мы сейчас в Египте','Я в Египте, нужна помощь',
    'Египет надоел','Турцию исключаем','А можно другую страну, Египет?',
    'Нет, в Египет','В Турцию уже ездили','«В Хургаду»','Если вылететь в Турцию'] as $i=>$text)
    $check($country($text)===null,'unreliable destination '.$i);
foreach (["$route\n✈️ Москва → Таиланд","$route\n✈️ Москва → Неизвестно",
    "$route\nМосква → Турция",'Москва → Египет','✈ Москва → Турция, Хургада','✈ Москва → Египет → Турция',
    '🌴 Египет','✈️ Турция → Неизвестно, Хургада'] as $i=>$text)
    $check($routes($text)===null,'ambiguous or missing route '.$i);
$egypt=['destination'=>'Египет'];
$wrong=$best+['destination'=>'Турция'];
$check($fit($askFull+$egypt,[$wrong])===['fit'=>'mismatch','departure'=>$best['departure'],
    'amount'=>230000,'wrong_destination'=>true],'a wrong destination vetoes other matches and gets no price lift');
$check($fit($askFull+$egypt,[$best])['fit']==='unknown'
    && $fit($askFull+$egypt,[$short])['fit']==='partial' && $fit($period+$egypt,[$outside])['fit']==='mismatch',
    'an unknown destination cannot complete a match or hide contrary dates and durations');
$check($fit($askFull+$egypt,[$wrong,$just+$egypt])['amount']===240000
    && $fit($askFull+$egypt,[$wrong,$costly+$egypt])['amount']===250000,
    'prefer the requested country even with incomplete matches');
$check($fit($egypt,[$best+$egypt])['fit']==='unknown' && $fit($start,[$best])['fit']==='unknown'
    && $fit($start+$egypt,[$best+$egypt])['fit']==='match'
    && $fit($start,[$outside])['fit']==='mismatch' && $fit($egypt,[$wrong])['fit']==='mismatch',
    'the country or departure alone cannot earn a bonus, but a contradiction still counts');
$group=['adults'=>4,'children'=>0];
$family=['adults'=>2,'children'=>1];
$pair=$best+['adults'=>2,'children'=>null];
$groupOffer=$just+['adults'=>4];
$check($fit($group,[$groupOffer])['fit']==='unknown' && $fit($group,[$pair])['fit']==='mismatch',
    'a matching headcount alone cannot validate a trip after an interrupted questionnaire');
$four=$ask('на 4 взрослых');
$check($four===['adults'=>4] && $ask('4 взрослых без детей')===$group
    && $ask('нас 2 взрослых и 1 ребёнок')===$family && $ask('Двое взрослых + один ребенок')===$family,
    'explicit party counts keep an unknown number of children distinct from zero');
$request=$ask('Подберите тур в Египет на 4 взрослых на 8 ночей с 02.01');
$check($request===$start+$range(8,8)+$four && $fit($request,[$pair])['wrong_party']===true
    && $fit($request,[$pair,$best+['adults'=>4]])['fit']==='match'
    && $fit($ask('В Египет на 4 взрослых'),[$best])['fit']==='unknown'
    && $fit($ask('нас 2 взрослых и 1 ребёнок'),[$pair])['fit']==='unknown',
    'a direct request checks the actual party before accepting a matching date or length');
foreach (['2 или 4 взрослых','нас 2 взрослых, либо 3 взрослых','4 взрослых и','4 взрослых + 1',
    '2–4 взрослых','на 4 взрослых и 7 детей','на 4 взрослых с детьми','на 4 взрослых, дети 7 и 10 лет',
    '4 взрослых, 2 взрослых','не на 4 взрослых','если на 4 взрослых','цена на 4 взрослых?',
    'Тариф на 4 взрослых','номер на 4 взрослых','за 2 взрослых','доплата за 2 взрослых',
    'В прошлый раз 4 взрослых','Нас 4 человека','4','Взрослых','на 0 взрослых','на 11 взрослых',
    'Вылет 02.01 на 8 ночей, 2 взрослых + 1','Тур на 8 ночей, тариф на 4 взрослых'] as $i=>$text) {
    $unclear=$ask($text);
    $check(!isset($unclear['adults']) && !isset($unclear['children']) && $fit($unclear,[$best+$group])['fit']!=='match',
        'alternatives, tariffs, ages and party fragments never confirm a fit '.$i);
}
$wrongParty=$fit($askFull+$group,[$pair]);
$check($wrongParty===['fit'=>'mismatch','departure'=>$best['departure'],'amount'=>230000,'wrong_party'=>true],
    'the dates, nights and price of a package for two never match a request for four');
$double=$fit($askFull+$egypt+$group,[$wrong+['adults'=>2]]);
$check($double['fit']==='mismatch' && !empty($double['wrong_destination']) && !empty($double['wrong_party']),
    'both the wrong country and the wrong party are reported');
foreach ([[$pair,$groupOffer],[$groupOffer,$pair],[$best,$pair,$groupOffer]] as $i=>$batch) {
    $check($fit($askFull+$group,$batch)===['fit'=>'match','departure'=>$just['departure'],'amount'=>240000],
        'verified party beats a cheaper wrong or unspecified party in batch '.$i);
}
$check($fit($askFull+$group,[$pair,$costly+$group])===
    ['fit'=>'partial','departure'=>$costly['departure'],'amount'=>250000],
    'a quote for four above budget is more relevant than a cheaper package for two');
$check($fit($askFull+$group,[$groupOffer+['children'=>0]])['fit']==='match'
    && $fit($askFull+$group,[$groupOffer+['children'=>1]])['fit']==='mismatch'
    && $fit($askFull+$group,[$best+['children'=>0]])['fit']==='unknown'
    && $fit($askFull+$group,[$best+['adults'=>null,'children'=>null]])['fit']==='unknown',
    'no children can be implicit only in a package naming its adult count');
$check($fit($askFull+$family,[$pair])['fit']==='unknown'
    && $fit($askFull+$family,[$best+['adults'=>2]])['fit']==='unknown'
    && $fit($askFull+$family,[$best+$family])['fit']==='match'
    && $fit($askFull+$family,[$best+['adults'=>2,'children'=>0]])['wrong_party']===true,
    'missing children are distinct from a confirmed count of zero');
$check($fit($askFull+$family,[$pair,$just+$family])['amount']===240000
    && $fit($askFull+$family,[$pair,$just+['adults'=>1,'children'=>1]])['fit']==='unknown',
    'never combine the adult and child counts of different offers');
$city=['city_key'=>hash('sha256','Самара')];
$wrongCity=['city_key'=>hash('sha256','Казань')];
$check($fit($askFull+$city,[$best+$wrongCity])['fit']==='mismatch'
    && $fit($askFull+$city,[$best+$wrongCity])['wrong_origin']===true
    && $fit($askFull+$city,[$best])['fit']==='unknown'
    && $fit($askFull+$city,[$best+$city])['fit']==='match',
    'a confirmed departure city must match the same verified option');
$check($fit($askFull+$city,[$best+$wrongCity,$just+$city])['amount']===$just['amount']
    && $fit($askFull+$city,[$best,$just+$city])['amount']===$just['amount']
    && $fit($askFull+$city,[$best+['city_key'=>'?']])['fit']==='unknown',
    'unknown or cheaper wrong departure cannot win over the requested city');
$unresolved=['unresolved'=>true];
$check($fit($askFull+$unresolved,[$best])['fit']==='unknown'
    && $fit($askFull+$unresolved,[$short])['fit']==='partial'
    && $fit($start+$unresolved,[$outside])['fit']==='mismatch'
    && $fit($egypt+$unresolved,[$wrong])['wrong_destination']===true
    && $fit($askFull+$group+$unresolved,[$pair])['wrong_party']===true
    && $fit($askFull+['unresolved'=>false],[$best])['fit']==='match',
    'an unresolved reference withholds only the positive fit bonus');
$limit=['adults'=>10,'children'=>10];
$check($fit($askFull+$limit,[$best+$limit])['fit']==='match'
    && $fit($askFull+['adults'=>1],[$best+['adults'=>1]])['fit']==='match','valid party count endpoints');
foreach ([['adults'=>0],['adults'=>11],['children'=>-1],['children'=>11],['adults'=>'4'],['children'=>false]] as $idx=>$bad) {
    $check($fit($askFull+$bad,[$best])===[] && $fit($askFull,[$best+$bad])===[],
        'invalid party counts are not converted or silently discarded '.$idx);
}
$check($fit([],[$option('2027-12-27',8,10000000)])['amount']===10000000
    && $fit([],[$option('2026-12-28',8,10000)])['amount']===10000,
    'accepted prices and departure horizon include both valid endpoints');
$check($fit($askFull,[$option('2026-12-27',8,10000),$option('2026-12-26',8,10000),
    $option('2027-01-03',8,9999),$option('2027-01-03',8,10000001),$option('2027-12-28',8,100000),
    $option('2027-01-02',0,200000),$option('2027-01-02',9,0),['amount'=>200000],null])===[],
    'missing, malformed and departed packages cannot price a new opportunity');
