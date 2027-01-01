<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__).'/services/ManagerSelectionSnapshot.php';
require_once dirname(__DIR__).'/services/ManagerSentSelectionSnapshot.php';

const PRICE = '120 000 ₽ за весь тур';
const DISTANCE = '500 м от пляжа';
function card(string $note = '', string $price = PRICE, string $room = 'Standard, 2 взрослых',
              string $city = 'Москва', string $extra = ''): string
{
    return '<div class="tour"><span class="name">Demo Resort</span><div class="country">'.$note.'</div>'
        .'<div class="details"><div class="room">'.$room.'</div><div class="depcity">'.$city.'</div>'
        .'<span class="price">'.$price.'</span>'.$extra.'</div></div>';
}
function capture(string $html): ?array
{
    // All responses are synthetic. The test runner disables URL streams, DNS and curl.
    $calls = 0;
    $result = ManagerSentSelectionPage::capture(1, 1, 'https://qui-quo.ru/test-demo',
        static function (array $urls) use ($html, &$calls): array {
            ++$calls;
            return [$urls[0] => ['status'=>200, 'html'=>$html, 'type'=>'text/html']];
        });
    if ($calls !== 1) throw new RuntimeException('fixture transport not used');
    return $result;
}
function check(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}

$distance = [120000];
$cases = [
    'reference' => [card(), [120000]],
    'distance' => [card(DISTANCE), $distance],
    'nbsp' => [card(" 500&nbsp;м&#8239;ОТ ПЛЯЖА. "), $distance],
    'sea' => [card('200м от моря'), $distance],
    'two cards' => [card(DISTANCE).card('', '140 000 ₽ за двоих'), [120000,140000]],
    'bare amount' => [card(DISTANCE, '120 000 ₽'), []],
    'missing basis' => [card(DISTANCE, '120 000'), []],
    'price prefix' => [card(DISTANCE, 'от '.PRICE), []],
    'price suffix' => [card(DISTANCE, PRICE.' от'), []],
    'price with distance' => [card('', PRICE.' '.DISTANCE), []],
    'single traveller rate' => [card(DISTANCE, '120 000 ₽ за человека'), []],
    'missing party' => [card(DISTANCE, PRICE, 'Standard'), []],
    'wrong party' => [card(DISTANCE, '120 000 ₽ за троих'), []],
    'missing city' => [card(DISTANCE, PRICE, '2 взрослых', ''), []],
    'family mismatch' => [card(DISTANCE, '120 000 ₽ за двоих', '2 взрослых + 1 ребёнок'), []],
    'mixed parties' => [card(DISTANCE).card('', PRICE, '2 взрослых + 1 ребёнок'), []],
    'currency' => [card(DISTANCE, '120 000 USD за весь тур'), []],
    'second amount' => [card(DISTANCE, '120 000 ₽ за весь тур, 130 000 ₽ за всех'), []],
    'different cities' => [card(DISTANCE).card('', PRICE, '2 взрослых', 'Сочи'), []],
    'partial group' => [card(DISTANCE).card('', '140 000 ₽'), []],
    'too cheap' => [card(DISTANCE, '9 999 ₽ за весь тур'), []],
    'too expensive' => [card(DISTANCE, '10 000 001 ₽ за весь тур'), []],
    'duplicate' => [card(DISTANCE, PRICE, '2 взрослых', 'Москва', '<div class="price">'.PRICE.'</div>'), null],
    'over limit' => [str_repeat(card(DISTANCE), 13), null],
];
foreach (['цена от', 'от', 'примерно', 'около', 'ориентировочно', 'за ночь', 'за человека',
          'на 1 туриста', 'per person', 'per night', 'от 500 м от пляжа', '500 м от пляжа от',
          '500 м от пляжа за человека', '500 м от', '500 м от цены', '500 м <em>от</em> пляжа',
          '500 м от <span class="price">100 000 ₽</span> пляжа'] as $i=>$unsafe) {
    $cases["guard $i"] = [card('<span>'.DISTANCE.'</span><span>'.$unsafe.'</span>'),
        str_contains($unsafe, 'class="price"') ? null : []];
}
foreach ($cases as $name => [$html, $expected]) {
    $snap = capture($html);
    if ($expected === null) {
        check($snap === null, "$name was not rejected");
        continue;
    }
    check($snap !== null, "$name unexpected capture failure");
    check(ManagerSentSelectionSnapshot::comparableTotals($snap) === $expected, "$name wrong comparable totals");
    if (in_array($name, ['different cities', 'missing city', 'mixed parties'], true)) {
        foreach ($snap['offers'] as $entry) check($entry['amount'] === 120000, "$name incomplete fixture");
    }
    if (str_starts_with($name,'guard')) check($snap['offers'][0]['amount'] === null, "$name accepted amount");
    if ($name === 'bare amount') {
        check($snap['offers'][0]['amount'] === null, 'bare amount has basis');
        check($snap['offers'][0]['display_rub'] === 120000, 'wrong display diagnostic');
    }
}
foreach ([true,false] as $strict) {
    $offer = ManagerSelectionPageParser::parse(card(DISTANCE), $strict)['offers'][0];
    check($offer['location'] === ($strict ? '' : DISTANCE), 'original field changed');
    check($offer['price_text'] === PRICE, 'unexpected field value');
}
printf("%s: %d cases passed, comparable totals for distance %s, draft unchanged\n",
    'after', count($cases), json_encode($distance));
$bare = card('', '120 000 ₽');
$adj = static fn($cap,$attrs='',$between='')=>str_replace('<span class="price">','<span class="price-label" '.$attrs.'>'.$cap.'</span>'.$between.'<span class="price">',$bare);
foreach ([
 [card('', 'Итого за весь тур: 120 000 ₽'),true],
 [$adj('Общая стоимость тура:'),true],
 [$adj('Итого за тур'),true],
 [$bare,false], [$adj('Цена за ночь'),false], [$adj('Итого за тур','hidden'),false],
 [$adj('Итого за тур','','<i>от</i>'),false],
 [$adj('Итого за тур','','<b class="price-label">за день</b>'),false],
 [$adj('Итого за тур','','<span>Другое</span>'),false],
 [card('Итого за тур','120 000 ₽'),false],
 [card('', 'Итого за тур от 120 000 ₽'),false],
 [$adj('Итого за тур').$bare,false]
] as [$html,$yes]) {
 $snap=capture($html);
 check($snap!==null && ManagerSentSelectionSnapshot::comparableTotals($snap)===($yes?[120000]:[]),'basis failure');
}
 foreach ([[404,'',24],[200,'bad',25],[200,card(),0],[0,'',23]] as [$status,$html,$code]){
  $reason=null;
  $snap=ManagerSentSelectionPage::capture(1,1,'https://qui-quo.ru/test-demo',
      static fn($urls)=>[$urls[0]=>['status'=>$status,'html'=>$html,'type'=>'text/html']],null,$reason);
  check($reason===$code && ($snap!==null)===($code===0),'stage '.$code.' got '.$reason);
 }
echo "Extended tests OK\n";
