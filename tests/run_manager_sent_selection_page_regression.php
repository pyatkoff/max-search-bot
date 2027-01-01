<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/services/ManagerSentSelectionPage.php';

$checks=0;
$check=static function(bool $ok,string $label)use(&$checks):void{
    if(!$ok)throw new RuntimeException('FAIL '.$label);
    ++$checks;
};
$message='Подборка https://www.qui-quo.ru/AB12-CD34).';
$check(ManagerSentSelectionPage::eligible($message),'supported selection');
$check(!class_exists('ManagerSelectionSnapshot',false),'pure link admission loads no transport');
require_once dirname(__DIR__).'/services/ManagerDraftMaterialBudget.php';
$attempts=0;
$never=static function()use(&$attempts):array{++$attempts;return [];};
foreach(['','https://qui-quo.ru/AB12-CD34?private=1','https://qui-quo.ru/AB12-CD34/',
    htmlspecialchars('https://qui-quo.ru/AB12-CD34?utm_source=synthetic&utm_medium=share', ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'),'https://qui-quo.ru/AB12-CD34#token',
    'https://qui-quo.ru.example.test/AB12-CD34','https://x@qui-quo.ru/AB12-CD34',
    'https://qui-quo.ru:80/AB12-CD34','https://qui-quo.ru/synthetic','https://qui-quo.ru/AB12-CD34/other',
    $message.' '.$message,$message.' https://qui-quo.ru/EF56-GH78',$message.' https://example.test/x',
    $message.' qui-quo.ru/AB12-CD34',$message.' ftp://example.test',
    str_repeat('X',32769).' '.$message,"\xff".$message]as$i=>$text){
    $check(!ManagerSentSelectionPage::eligible($text)
        &&ManagerSentSelectionPage::capture(1,2,$text,$never)===null,'ineligible source '.$i);
}
$check(ManagerSentSelectionPage::capture(0,2,$message,$never)===null
    &&ManagerSentSelectionPage::capture(1,0,$message,$never)===null
    &&ManagerSentSelectionPage::capture(1,2,$message,$never,new ManagerDraftMaterialBudget(0))===null&&$attempts===0,
    'no I/O on invalid scope or spent budget');

$detail=static fn(string $price,string $room='2 взрослых, стандарт')=>
    '<div class="details"><span class="depcity">Самара</span><span class="dates">20.10.2026 — 27.10.2026</span>'
    .'<span class="nights">7 ночей</span><span class="board">Всё включено</span><span class="room">'.$room.'</span>'
    .'<span class="price">'.$price.'</span><div class="flight-direction">PRIVATE_FLIGHT</div></div>';
$card=static fn(string $hotel,string $details)=>'<div class="tour"><div class="name">'.$hotel.'</div>'
    .'<span class="country">PRIVATE_CITY</span>'.$details.'</div>';
$read=static function(string $html)use($message,&$attempts):?array{
    $urlsSeen=[];
    $transport=static function(array $urls)use($html,&$attempts,&$urlsSeen):array{
        ++$attempts;$urlsSeen[]=$urls;
        return [$urls[0]=>['status'=>200,'type'=>'text/html; charset=utf-8','html'=>$html]];
    };
    $result=ManagerSentSelectionPage::capture(1,2,$message,$transport);
    if($urlsSeen!==[['https://qui-quo.ru/AB12-CD34']])throw new RuntimeException('unexpected source or retry');
    return $result;
};
$html=$card('Synthetic Hotel 5*',$detail('125 000 RUB'));
$start=time();
$first=$read('<script>PRIVATE_SCRIPT</script><div>+7 999 111-22-33 test@example.test</div>'.$html);
$check(ManagerSentSelectionPage::valid($first)&&$first['version']===1&&$first['ordinal_safe']
    &&$first['observed_at_unix']>=$start&&$first['observed_at_unix']<=time(),'bounded server observation');
$check($first['offers']===[['hotel'=>'Synthetic Hotel 5★','amount'=>null,'display_rub'=>125000,'departure'=>'Самара','date_from'=>'2026-10-20',
    'nights'=>7,'adults'=>2,'children'=>0,'room'=>'стандарт','meal'=>'AI']],'only typed facts and no inferred price basis');
$serialized=json_encode($first,JSON_THROW_ON_ERROR);
foreach(['AB12','qui-quo','PRIVATE','http','999 111','test@','<div','message_id','source_messages']as$token)
    $check(!str_contains($serialized,$token),'no private field or raw text '.$token);
$second=$read($card('Synthetic Hotel',$detail('Общая стоимость: 215&nbsp;000 ₽','Deluxe Sea View / 2 взрослых + 1 ребёнок'))
    .$card('Example Beach',$detail('235 500 руб. за тур')));
$check($second['ordinal_safe']&&array_column($second['offers'],'amount')===[215000,235500]
    &&$second['offers'][0]['room']==='Deluxe Sea View'&&$second['offers'][0]['children']===1,'separate variants and explicit group totals');
$check(json_encode($first,JSON_THROW_ON_ERROR)===$serialized,'another read cannot reprice the first observation');
$multiple=$read($card('Example Beach',$detail('120000 RUB за двоих').$detail('130 000,00 руб. за всех')));
$check(!$multiple['ordinal_safe']&&array_column($multiple['offers'],'amount')===[120000,130000],
    'multiple variants of one hotel keep both amounts without ordinal matching');
$mixed=$read($card('Example Beach',$detail('от 120000 RUB за двоих').$detail('130 000,00 руб. за всех')));
$check(!$mixed['ordinal_safe']&&array_column($mixed['offers'],'amount')===[null,130000],
    'a qualifier inside one price field applies only to its own variant');
$check(!$read($html.$card('SYNTHETIC HOTEL 4★',$detail('158000 RUB за всех')))['ordinal_safe'],
    'case and star changes cannot hide a repeated hotel');
$duplicate=str_replace('</span><div class="flight-direction">','</span><span class="price">135000 RUB за тур</span><div class="flight-direction">',
    str_replace('125 000 RUB','125 000 RUB за тур',$html));
$check(ManagerSelectionPageParser::parse($duplicate)['offers'][0]['price_text']==='125 000 RUB за тур',
    'ordinary draft context still uses the first field');
foreach([$duplicate,str_replace('2 взрослых, стандарт</span>','2 взрослых, стандарт</span><span class="room">другой номер</span>',$html),
    str_replace('Synthetic Hotel 5*</div>','Synthetic Hotel 5*</div><div class="name">Другой</div>',$html),
    $card('Outer Hotel',$html),$card('Outer Hotel','<div class="details">'.$detail('135000 RUB за тур').'</div>'),
    $card('Example Beach','<span class="price">135000 RUB за тур</span>'.$detail('125000 RUB за тур'))]as$i=>$ambiguous)
    $check($read($ambiguous)===null,'no first-field fallback for conflicting markup '.$i);
$numbered=$read($card('Sample Hotel',$detail('120 000 ₽ за 2 туристов')));
$check($numbered['offers'][0]['amount']===120000,'party count explicitly matches numerical basis');
foreach(['120 000 ₽ за 3 туристов','от 120 000 RUB за тур','120000 ₽ за одного','120000 RUB/чел','120000 ₽ за ночь','120000 ₽ за номер',
    '120000 USD за тур','120000 ₽ за троих','120000 ₽ + сбор 500 ₽ за всех','120 000,50 RUB за всех',
    '1 20 000 ₽ за тур','120000–150000 ₽ за всех','Около 120000 RUB за тур','Скидка 120000 ₽ за тур',
    '120000 или 135000 ₽ за всех','120000 ₽ за тур на человека','1200 ₽ за тур','10000001 ₽ за тур',
    'Общая стоимость -120000 руб','Общая стоимость115000 руб.']as$i=>$price){
    $item=$read($card('Synthetic Hotel',$detail($price)));
    $check(count($item['offers'])===1&&$item['offers'][0]['amount']===null,'price ambiguity '.$i);
}
$check($read($card('Example Beach',$detail('130000 ₽ за тур','стандарт')))['offers'][0]['amount']===null,
    'no verified party');
foreach(['от','на человека','За 1 туриста','за ночь','примерно']as$qualifier){
    $item=$read($card('Example Beach','<span>'.$qualifier.'</span>'.$detail('130000 ₽ за тур')));
    $check($item['offers'][0]['amount']===null,'contradictory card-level qualifier '.$qualifier);
}
$badDate=$read(str_replace('20.10.2026','31.02.2026',$html));
$check($badDate['offers'][0]['date_from']===null,'invalid calendar dates are not corrected');
foreach(['Hotel +7 999 555-44-33','Hotel test@example.test','Hotel https://example.test','Hotel @private',
    'Hotel PRIVATE.test','Hotel 123456789','Hotel [телефон скрыт]','Hotel &lt;script&gt;',
    'Hotel AB12-CD34','Иван Иванов','Имя Анна','Hotel +123']as$i=>$name)
    $check($read($card($name,$detail('120000 ₽ за тур')))===null,'reject unsafe hotel '.$i);
$redacted=$read(str_replace(['Самара','Всё включено','2 взрослых, стандарт'],
    ['secret@example.test','https://example.test','2 взрослых, +7 999 111-22-33'],$html));
$check($redacted['offers'][0]['departure']===null&&$redacted['offers'][0]['meal']===null
    &&$redacted['offers'][0]['room']===null,'unsafe optional labels unavailable');
foreach(['',str_repeat($html,13),str_repeat('x',1048577),'<div class="tour"><p>private</p></div>',substr($html,0,-6),
    '<section hidden>'.$html.'</section>',$html.$card(str_repeat('x',200),$detail('120000 RUB'))]as$i=>$bad)
    $check($read($bad)===null,'reject incomplete page '.$i);
foreach([static fn($urls)=>[],static fn($urls)=>throw new RuntimeException('PRIVATE_FAILURE'),
    static fn($urls)=>[$urls[0]=>['status'=>302,'type'=>'text/html','html'=>$html]],
    static fn($urls)=>[$urls[0]=>['status'=>200,'type'=>'application/json','html'=>$html]]]as$i=>$transport)
    $check(ManagerSentSelectionPage::capture(1,2,$message,$transport)===null,'read failure '.$i);
$slow=static function(array $urls)use($html):array{
    usleep(30000);return [$urls[0]=>['status'=>200,'type'=>'text/html','html'=>$html]];
};
$check(ManagerSentSelectionPage::capture(1,2,$message,$slow,new ManagerDraftMaterialBudget(10))===null,
    'late successful read is discarded');
foreach([null,[],['version'=>1],$first+['url'=>'example.test'],array_replace($first,['version'=>true]),
    array_replace($first,['offers'=>[]]),array_replace($first,['observed_at_unix'=>0]),
    array_replace($multiple,['ordinal_safe'=>true])]as$i=>$invalid)
    $check(!ManagerSentSelectionPage::valid($invalid),'snapshot validation '.$i);
foreach(['hotel'=>'Hotel https://example.test','room'=>'[телефон скрыт]','departure'=>'@private','date_from'=>'2027-02-29',
    'nights'=>0,'adults'=>-1,'children'=>false,'meal'=>'PRIVATE','amount'=>'120000','operator'=>'private']as$field=>$value){
    $bad=$first;$bad['offers'][0][$field]=$value;
    $check(!ManagerSentSelectionPage::valid($bad),'reject modified field '.$field);
}
require_once dirname(__DIR__).'/services/ManagerSentSelectionSnapshot.php';
$adultPair = '2 взрослых, стандарт';
$withChild = 'Deluxe / 2 взр. + 1 реб.';
$explicitRates=[
    [$adultPair,'Стоимость тура: 120 000 руб.'],
    [$adultPair,'Цена тура — 120&nbsp;000 ₽'],
    [$adultPair,'120 000 ₽ за 2 взрослых'],
    [$withChild,'Цена за 2 взрослых и 1 ребёнка: 120 000 ₽'],
    [$withChild,'120 000 ₽ за 2 взр. + 1 реб.'],
    [$withChild,'Тур на 2 взр. + 1 реб. — 120 000 ₽'],
    ['2 взрослых и 1 ребёнок, стандарт','120 000 ₽ за троих'],
    ['2 взрослых и 1 ребёнок, стандарт','Стоимость тура на 2 взрослых и 1 ребёнка: 120 000,00 RUB'],
];
$excludedRates=[
    [$adultPair,'120 000 ₽ за 3 взрослых'],
    [$adultPair,'120 000 ₽ за 1 взрослого + 1 ребёнка'],
    [$withChild,'120 000 ₽ за 2 взрослых'],
    [$withChild,'120 000 ₽ за 3 взрослых'],
    [$withChild,'Тур на 2 взрослых и 2 детей: 120 000 ₽'],
    [$adultPair,'Цена тура от 120 000 ₽'],
    [$adultPair,'Цена тура: 120 000 ₽ за ночь'],
    [$adultPair,'Тур на 2 взрослых: 120 000 ₽ /чел.'],
    [$adultPair,'Цена тура: 120 000 ₽ + сбор 15 000 ₽'],
    [$adultPair,'Цена тура: 120 000 ₽ на 2 взрослых без перелёта'],
    [$adultPair,'Цена тура: 120 000 ₽/номер'],
    [$adultPair,'120 000 ₽'],
    ['стандарт','Цена тура: 120 000 ₽'],
    ['2 взрослых, 1 младенец','Цена тура: 120 000 ₽'],
    ['1 взрослый','120 000 ₽ за 1 взрослого'],
];

foreach ($explicitRates as $i=>[$party,$rate]) {
    $observed=$read($card('Sample Hotel',$detail($rate,$party)));
    $check(ManagerSentSelectionSnapshot::comparableTotals($observed)===[120000], 'exact tour total '.$i);
}
foreach ($excludedRates as $i=>[$party,$rate]) {
    $observed=$read($card('Sample Hotel',$detail($rate,$party)));
    $check(ManagerSentSelectionSnapshot::comparableTotals($observed)===[], 'partial or conflicting total '.$i);
}
foreach ([$detail('120 000 ₽ за троих',$withChild),
    str_replace('Самара','Казань',$detail('120 000 ₽ за двоих')),
    $detail('130 000 ₽')] as $i=>$other) {
    $observed=$read($card('Sample Hotel',$detail('120 000 ₽ за двоих')).$card('Second Hotel',$other));
    $check(ManagerSentSelectionSnapshot::comparableTotals($observed)===[], 'mixed or uncovered variant '.$i);
}
$valid=$read($card('Sample Hotel',$detail('125 000 ₽ за двоих'))
    .$card('Sun Resort',$detail('Общая стоимость: 235 500 руб.')));
$at=$valid['observed_at_unix'];
$check(ManagerSentSelectionSnapshot::comparableTotals($valid)===[125000,235500], 'all prices in display order');
$check(ManagerSentSelectionSnapshot::chosenTotal($valid,'Выбрали второй вариант.',$at+1)===235500
    &&ManagerSentSelectionSnapshot::chosenTotal($valid,'Берём Sample Hotel',$at+2)===125000,
    'unambiguous ordinal and name select the matching original prices');
$check(ManagerSentSelectionSnapshot::chosenTotal($valid,'Берём второй вариант',$at-1)===null,
    'no early reply gets matched to a later observation');
foreach (['Второй вариант?', 'Берём первый или второй вариант', 'Второй вариант не подходит',
    'Берём второй вариант на 9 ночей','Берём второй вариант на 3 взрослых','Берём Sun Resort за 125 000 ₽',
    'Берём Sun Resort и Sample Hotel','Берём второй вариант с вылетом из Омска',
    'Пересчитайте второй вариант подешевле','Бронируйте второй вариант на другие даты'] as $i=>$text) {
    $check(ManagerSentSelectionSnapshot::chosenTotal($valid,$text,$at+1)===null, 'ambiguous or conflicting response '.$i);
}
foreach ([$second,$mixed,$first] as $i=>$variant) {
    $check(ManagerSentSelectionSnapshot::comparableTotals($variant)===[], 'do not mix parties, qualifiers or unknown bases '.$i);
}
$foreign=$valid;
$foreign['offers'][1]['departure']='Москва';
$check(ManagerSentSelectionSnapshot::comparableTotals($foreign)===[], 'do not merge two departure cities');
$check(ManagerSentSelectionSnapshot::chosenTotal($multiple,'Выбрали первый вариант',$at+1)===null,
    'protect against ambiguous order in repeated hotel');
$check(ManagerSentSelectionSnapshot::chosenTotal($multiple,'Берём Example Beach за 130 000 ₽',$at+1)===130000,
    'exact named variant can be disambiguated by its listed amount');
$pkg="Москва → Турция\n📅 19.01 на 🌙 7+1 ночей\n🌴 Example Beach 5*\n🔥 243 000 RUB";
$check(array_column(ManagerSentSelectionSnapshot::textPackages($pkg),'amount')===[243000],
    'complete standalone manager itinerary');
foreach (['от 243 000 RUB','243 000 RUB за человека','243 000 RUB/ночь','243 000 RUB + сбор 500 ₽',
    '243 000 RUB доплата','243 000 RUB за номер','243 000 RUB без перелета'] as $i=>$replacement){
    $x=ManagerSentSelectionSnapshot::textPackages(str_replace('243 000 RUB',$replacement,$pkg));
    $check(!array_filter(array_column($x,'amount')), 'no partial manager amount '.$i);
}
// A concise, explicitly dated range can span the New Year. The return
// labels in the page do not establish the flight's actual time.
foreach (['20.10 — 27.10.2026'=>'2026-10-20','20.10.26 — 27.10.26'=>'2026-10-20',
    '27.12 – 03.01.2027'=>'2026-12-27','20.10.2026 (вт) — 27.10.2026 (вт)'=>'2026-10-20',
    '20 октября 2026 — 27 октября 2026'=>'2026-10-20'] as $dates=>$expected) {
    $s=$read(str_replace('20.10.2026 — 27.10.2026',$dates,$html));
    $check($s['offers'][0]['date_from']===$expected,'supported date range '.$dates);
}
foreach (['31.02 — 07.03.2027','20.10 — 27.10','20.10 — 17.10.2026','5.11.2026 — 04.11.2026',
    '20.10.2026 (ср) — 27.10.2026 (вт)','20.10.26 — 27.10.26 или 28.10.26','вылет 20.10.2026'] as $i=>$dates) {
    $s=$read(str_replace('20.10.2026 — 27.10.2026',$dates,$html));
    $check($s['offers'][0]['date_from']===null,'unproven date range '.$i);
}
$s=$read(str_replace(['7 ночей','Synthetic Hotel 5*'],['7+1 ночей','Synthetic Hotel (ex. Other Hotel) 5*'],$html));
$check(($s['offers'][0]['nights']??null)===7,'flight nights excluded and previous hotel label normalized');
$s=$read(str_replace('PRIVATE_FLIGHT',str_repeat('synthetic ',32),$html));
$check(($s['offers'][0]['date_from']??null)==='2026-10-20' && !str_contains(json_encode($s),'synthetic'),
    'long unused flight label cannot discard a complete observation');
echo 'Sent selection page regression: '.$checks." passed\n";

define('QQ_PRICE', '120 000 ₽ за весь тур');
define('QQ_DISTANCE', '500 м от пляжа');
function qqFixtureCard(string $note = '', string $price = QQ_PRICE, string $room = 'Standard, 2 взрослых',
              string $city = 'Москва', string $extra = ''): string
{
    return '<div class="tour"><span class="name">Demo Resort</span><div class="country">'.$note.'</div>'
        .'<div class="details"><div class="room">'.$room.'</div><div class="depcity">'.$city.'</div>'
        .'<span class="price">'.$price.'</span>'.$extra.'</div></div>';
}
function qqFixtureCapture(string $html): ?array
{
    // The injected transport returns synthetic pages only.
    $calls = 0;
    $result = ManagerSentSelectionPage::capture(1, 1, 'https://qui-quo.ru/test-demo',
        static function (array $urls) use ($html, &$calls): array {
            ++$calls;
            return [$urls[0] => ['status'=>200, 'html'=>$html, 'type'=>'text/html']];
        });
    if ($calls !== 1) throw new RuntimeException('fixture transport not used');
    return $result;
}
function qqFixtureCheck(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$distance = [120000];
$cases = [
    'reference' => [qqFixtureCard(), [120000]],
    'distance' => [qqFixtureCard(QQ_DISTANCE), $distance],
    'nbsp' => [qqFixtureCard(" 500&nbsp;м&#8239;ОТ ПЛЯЖА. "), $distance],
    'sea' => [qqFixtureCard('200м от моря'), $distance],
    'two cards' => [qqFixtureCard(QQ_DISTANCE).qqFixtureCard('', '140 000 ₽ за двоих'), [120000,140000]],
    'bare amount' => [qqFixtureCard(QQ_DISTANCE, '120 000 ₽'), []],
    'missing basis' => [qqFixtureCard(QQ_DISTANCE, '120 000'), []],
    'price prefix' => [qqFixtureCard(QQ_DISTANCE, 'от '.QQ_PRICE), []],
    'price suffix' => [qqFixtureCard(QQ_DISTANCE, QQ_PRICE.' от'), []],
    'price with distance' => [qqFixtureCard('', QQ_PRICE.' '.QQ_DISTANCE), []],
    'single traveller rate' => [qqFixtureCard(QQ_DISTANCE, '120 000 ₽ за человека'), []],
    'missing party' => [qqFixtureCard(QQ_DISTANCE, QQ_PRICE, 'Standard'), []],
    'wrong party' => [qqFixtureCard(QQ_DISTANCE, '120 000 ₽ за троих'), []],
    'missing city' => [qqFixtureCard(QQ_DISTANCE, QQ_PRICE, '2 взрослых', ''), []],
    'family mismatch' => [qqFixtureCard(QQ_DISTANCE, '120 000 ₽ за двоих', '2 взрослых + 1 ребёнок'), []],
    'mixed parties' => [qqFixtureCard(QQ_DISTANCE).qqFixtureCard('', QQ_PRICE, '2 взрослых + 1 ребёнок'), []],
    'currency' => [qqFixtureCard(QQ_DISTANCE, '120 000 USD за весь тур'), []],
    'second amount' => [qqFixtureCard(QQ_DISTANCE, '120 000 ₽ за весь тур, 130 000 ₽ за всех'), []],
    'different cities' => [qqFixtureCard(QQ_DISTANCE).qqFixtureCard('', QQ_PRICE, '2 взрослых', 'Сочи'), []],
    'partial group' => [qqFixtureCard(QQ_DISTANCE).qqFixtureCard('', '140 000 ₽'), []],
    'too cheap' => [qqFixtureCard(QQ_DISTANCE, '9 999 ₽ за весь тур'), []],
    'too expensive' => [qqFixtureCard(QQ_DISTANCE, '10 000 001 ₽ за весь тур'), []],
    'duplicate' => [qqFixtureCard(QQ_DISTANCE, QQ_PRICE, '2 взрослых', 'Москва', '<div class="price">'.QQ_PRICE.'</div>'), null],
    'over limit' => [str_repeat(qqFixtureCard(QQ_DISTANCE), 13), null],
];
foreach (['цена от', 'от', 'примерно', 'около', 'ориентировочно', 'за ночь', 'за человека',
          'на 1 туриста', 'per person', 'per night', 'от 500 м от пляжа', '500 м от пляжа от',
          '500 м от пляжа за человека', '500 м от', '500 м от цены', '500 м <em>от</em> пляжа',
          '500 м от <span class="price">100 000 ₽</span> пляжа'] as $i=>$unsafe) {
    $cases["guard $i"] = [qqFixtureCard('<span>'.QQ_DISTANCE.'</span><span>'.$unsafe.'</span>'),
        str_contains($unsafe, 'class="price"') ? null : []];
}
foreach ($cases as $name => [$html, $expected]) {
    $snap = qqFixtureCapture($html);
    if ($expected === null) {
        qqFixtureCheck($snap === null, "$name was not rejected");
        continue;
    }
    qqFixtureCheck($snap !== null, "$name unexpected capture failure");
    qqFixtureCheck(ManagerSentSelectionSnapshot::comparableTotals($snap) === $expected, "$name wrong comparable totals");
    if (in_array($name, ['different cities', 'missing city', 'mixed parties'], true)) {
        foreach ($snap['offers'] as $entry) qqFixtureCheck($entry['amount'] === 120000, "$name incomplete fixture");
    }
    if (str_starts_with($name,'guard')) qqFixtureCheck($snap['offers'][0]['amount'] === null, "$name accepted amount");
    if ($name === 'bare amount') {
        qqFixtureCheck($snap['offers'][0]['amount'] === null, 'bare amount has basis');
        qqFixtureCheck($snap['offers'][0]['display_rub'] === 120000, 'wrong display diagnostic');
    }
}
foreach ([true,false] as $strict) {
    $offer = ManagerSelectionPageParser::parse(qqFixtureCard(QQ_DISTANCE), $strict)['offers'][0];
    qqFixtureCheck($offer['location'] === ($strict ? '' : QQ_DISTANCE), 'original field changed');
    qqFixtureCheck($offer['price_text'] === QQ_PRICE, 'unexpected field value');
}
printf("Distance and amount guards: %d passed\n", count($cases));
$bare = qqFixtureCard('', '120 000 ₽');
$adj = static fn($cap,$attrs='',$between='')=>str_replace('<span class="price">','<span class="price-label" '.$attrs.'>'.$cap.'</span>'.$between.'<span class="price">',$bare);
foreach ([
 [qqFixtureCard('', 'Итого за весь тур: 120 000 ₽'),true],
 [$adj('Общая стоимость тура:'),true],
 [$adj('Итого за тур'),true],
 [$bare,false], [$adj('Цена за ночь'),false], [$adj('Итого за тур','hidden'),false],
 [$adj('Итого за тур','','<i>от</i>'),false],
 [$adj('Итого за тур','','<b class="price-label">за день</b>'),false],
 [$adj('Итого за тур','','<span>Другое</span>'),false],
 [qqFixtureCard('Итого за тур','120 000 ₽'),false],
 [qqFixtureCard('', 'Итого за тур от 120 000 ₽'),false],
 [$adj('Итого за тур').$bare,false]
] as [$html,$yes]) {
 $snap=qqFixtureCapture($html);
 qqFixtureCheck($snap!==null && ManagerSentSelectionSnapshot::comparableTotals($snap)===($yes?[120000]:[]),'basis failure');
}
 foreach ([[404,'',24],[200,'bad',25],[200,qqFixtureCard(),0],[0,'',23]] as [$status,$html,$code]){
  $reason=null;
  $snap=ManagerSentSelectionPage::capture(1,1,'https://qui-quo.ru/test-demo',
      static fn($urls)=>[$urls[0]=>['status'=>$status,'html'=>$html,'type'=>'text/html']],null,$reason);
  qqFixtureCheck($reason===$code && ($snap!==null)===($code===0),'stage '.$code.' got '.$reason);
 }
echo "Extended tests OK\n";
