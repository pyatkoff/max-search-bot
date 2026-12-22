<?php

declare(strict_types=1);
require_once __DIR__ . '/../services/NeedValueResolver.php';

$passed=0;$failed=0;
function livePartyCheck(string $name,$actual,$expected):void{global$passed,$failed;if($actual===$expected){echo "PASS  {$name}\n";$passed++;return;}echo "FAIL  {$name}\n";echo '      expected: '.json_encode($expected,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";echo '      actual:   '.json_encode($actual,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";$failed++;}

$rich=NeedValueResolver::resolve('adults','Два взрослых двое детей 13-9 лет');
livePartyCheck('conversation 499 rich party answer recovers adults',$rich['recognized'],true);
livePartyCheck('conversation 499 rich party answer adult count',$rich['value'],2);

foreach(['Двое детей','Детей двое'] as $phrase){
    $r=NeedValueResolver::resolve('children',$phrase);
    livePartyCheck("conversation 499 child phrase {$phrase} recognized",$r['recognized'],true);
    livePartyCheck("conversation 499 child phrase {$phrase} count",$r['value'],2);
}

livePartyCheck('age-only phrase is not mistaken for adults',NeedValueResolver::resolve('adults','13-9 лет')['recognized'],false);
livePartyCheck('bare affirmative still does not invent children',NeedValueResolver::resolve('children','Да')['recognized'],false);
livePartyCheck('four children stays outside supported range',NeedValueResolver::resolve('children','4 детей')['recognized'],false);

// Complete short replies to the adult question retain the canonical resolver.
foreach ([
    ['2ч.',2], ['2ч',2], ['2 ч.',2], ['2 чел.',2], ['2чел',2], ['1Ч.',1], ['6ч.',6],
] as [$phrase,$expected]) {
    $resolved=NeedValueResolver::resolve('adults',$phrase);
    livePartyCheck('short adult reply resolves canonically: '.$phrase,
        [$resolved['recognized'],$resolved['value'],$resolved['source']],
        [true,$expected,'deterministic:adults_parser']);
}
foreach ([
    '0ч.','7ч.','12ч.','2 часа','2ч30мин','2ч. и ребенок','ребёнку 2ч.',
    '2ч-3ч','не 2ч., а 3ч.','до 2ч.',
] as $phrase) {
    livePartyCheck('unsupported adult shorthand stays unrecognized: '.$phrase,
        NeedValueResolver::resolve('adults',$phrase)['recognized'],false);
}
foreach (['2ч.','2 чел.'] as $phrase) {
    livePartyCheck('context-free adult consumers do not infer shorthand: '.$phrase,
        AdultsParser::parse($phrase),null);
}
livePartyCheck('adult shorthand is not a night duration',
    NeedValueResolver::resolve('nights','2ч.')['recognized'],false);

foreach ([
    'на 4 х'=>4, 'на 5-х'=>5, 'На 4х!'=>4, 'на 3 x'=>3, 'нас 6'=>6,
    'Нас четверо'=>4, 'на пятерых'=>5, '7 человек'=>7, 'на 8 туристов'=>8, '9 чел.'=>9,
] as $text=>$total) {
    livePartyCheck('unambiguous party total '.$text,
        NeedValueResolver::resolve('party_total', $text)['value'], $total);
}
foreach (['4', 'на 4', '4 взрослых', '4 детей', '4 года', '4★', 'от 4 звезд', 'на 4 х звёздочный отель',
    'на 4 ночи', 'на 4-5 ночей', 'на 4 дня', 'на 4 декабря', 'на 4-е', 'на 4.12', '4 х 5',
    'на 4 х?', 'а если нас пятеро', 'не на 4-х', 'на 3-х или 4-х', 'на 10-х', 'нас 0', '4 часа'] as $text) {
    livePartyCheck('not a complete party correction '.$text,
        NeedValueResolver::resolve('party_total', $text)['recognized'], false);
}
foreach ([
    ['4',4,['adults'=>4,'children'=>0]],
    ['Двое',4,['adults'=>2,'children'=>2]],
    ['3 взрослых и 1 ребёнок 8 лет',4,['adults'=>3,'children'=>1,'child_ages'=>[8]]],
    ['2 взрослых, 2 детей 7 и 11 лет',4,['adults'=>2,'children'=>2,'child_ages'=>[7,11]]],
    ['2 и двое детей 5 и 8 лет',4,['adults'=>2,'children'=>2,'child_ages'=>[5,8]]],
    ['2 взрослых и 2 детей 5, и 8 лет',4,['adults'=>2,'children'=>2,'child_ages'=>[5,8]]],
    ['2 и двое детей 5 и 8 лет',3,null],
    ['6 взрослых',9,['adults'=>6,'children'=>3]],
    ['3 взрослых и 2 детей',4,null],['3 взрослых без детей',4,null],['4 взрослых?',4,null],
    ['вс взрослые',4,null],['все взрослые',7,null],['2',6,null],['5 ноября',5,null],
    ['5 ночей',5,null],['4 звезды',5,null],['4 взрослых и 1 ребёнок 19 лет',5,null],
] as [$text,$total,$party]) {
    livePartyCheck("breakdown for $total travellers $text",NeedValueResolver::partyBreakdown($text,$total),$party);
}
foreach ([
    ['3 и два ребёнка 6 и 9 лет',['adults'=>3,'children'=>2,'child_ages'=>[6,9]]],
    ['2 и трое детей 4, 8 и 11 лет',['adults'=>2,'children'=>3,'child_ages'=>[4,8,11]]],
    ['2',null], ['все взрослые',null], ['2 и двое детей',null],
    ['2 и двое детей 8 лет',null], ['2 и двое детей 6 и 18 лет',null],
    ['2 и двое детей 5-8 лет',null], ['2 и двое детей 05.08',null],
    ['2 и двое детей 5 и 8 ночей',null], ['не 2 и двое детей 5 и 8 лет',null],
] as [$text,$party]) {
    livePartyCheck('adult step without a prior total: '.$text,NeedValueResolver::partyBreakdown($text,null),$party);
}

echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed?1:0);
