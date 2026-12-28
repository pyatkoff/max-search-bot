<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/ManagerHandoffContextService.php';

$passed=0;$failed=0;
function mhjCheck(string $name,$actual,$expected):void{global$passed,$failed;if($actual===$expected){echo"PASS  {$name}\n";$passed++;return;}echo"FAIL  {$name}\n";echo'      expected: '.json_encode($expected,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";echo'      actual:   '.json_encode($actual,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";$failed++;}

$context=[
    'city'=>'Москва','country'=>'Турция','adults'=>2,'children'=>0,
    'stars'=>5,'meal'=>'all_inclusive','nights'=>'7','date'=>'10.10.2026',
    'budget'=>['max'=>250000,'currency'=>'RUB','basis'=>'total'],
    'preferences'=>['спокойный отель'],
    'negative_preferences'=>['шумные вечеринки'],
];
$messages=[
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Нужен спокойный отель, без шумных вечеринок'],
];

$before=ManagerHandoffContextService::build($context,$messages,[]);
mhjCheck('before-results handoff does not invent shown tours',strpos($before,'Показано/реакция:')===false,true);
mhjCheck('before-results handoff does not invent a reaction step',strpos($before,'Следующее действие: продолжить от уже показанной выдачи')===false,true);
mhjCheck('before-results handoff gives a concrete no-repeat next action',strpos($before,'Следующее действие: не повторять известное; уточнить только перечисленное в «Не указано для поиска», если оно есть, и перейти к первому подходящему предложению.')!==false,true);

$correctedMessages=[
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Нужен спокойный отель, без шумных вечеринок'],
    ['direction'=>'inbound','sender_type'=>'customer','text'=>'Нет, неважно'],
];
$corrected=ManagerHandoffContextService::build($context,$correctedMessages,[]);
mhjCheck('newer short correction prevents stale long note from being relabeled as current addition',strpos($corrected,'Дополнение туриста: Нужен спокойный отель, без шумных вечеринок')===false,true);
mhjCheck('newer short correction remains visible in customer transcript',strpos($corrected,'• Нет, неважно')!==false,true);

$brief=static fn(string ...$texts)=>ManagerHandoffContextService::build([],array_map(
    static fn(string $text)=>['direction'=>'inbound','sender_type'=>'customer','text'=>$text],$texts));
foreach(['Звонки запрещены','Только переписка','Не надо звонков','Пишите в чат','Не перезванивайте',
    'Не надо созваниваться, пишите здесь','Без созвона','Только письменно','Лучше пишите сюда'] as $refusal){
    $updated=$brief('Перезвоните с 14:30',$refusal);
    mhjCheck('contact preference superseded by '.$refusal,
        str_contains($updated,'Пожелание по связи: '.$refusal)&&!str_contains($updated,'Пожелание по связи: Перезвоните'),true);
}
foreach(['Передумала','Уже не надо','Давайте обойдёмся без этого','/start'] as $change){
    mhjCheck('ambiguous follow-up does not reaffirm a prior call request '.$change,
        !str_contains($brief('Перезвоните с 14:30',$change),'Пожелание по связи: Перезвоните'),true);
}
$newDate=$brief('Перезвоните с 14:30','Только 12 февраля','Вылет 15.02.2027');
mhjCheck('date-only edits do not erase the contact preference',str_contains($newDate,'Пожелание по связи: Перезвоните с 14:30'),true);
$combined=$brief('Вылет только 10 февраля','Вылет только 12 февраля, звоните с 16:00');
mhjCheck('combined correction cannot revive an earlier departure as current',
    !str_contains($combined,'Дополнение туриста: Вылет только 10')&&str_contains($combined,'Пожелание по связи: Вылет только 12'),true);

$after=ManagerHandoffContextService::build($context,$messages,['from_tours'=>true]);
mhjCheck('post-results handoff is explicit',strpos($after,'Показано/реакция: запрос менеджера сделан после экрана с турами')!==false,true);
mhjCheck('post-results handoff keeps exact viewed variant unknown',strpos($after,'конкретный просмотр, выбор или реакция не зафиксированы')!==false,true);
mhjCheck('post-results next action is conditional, not a mandatory new questionnaire item',strpos($after,'реакцию на варианты уточнять только если она нужна')!==false,true);
mhjCheck('post-results handoff does not fall back to pre-results next action',strpos($after,'уточнить только перечисленное в «Не указано для поиска»')===false,true);
mhjCheck('known budget remains visible alongside journey context',strpos($after,'Бюджет: до 250 000 RUB на всех')!==false,true);
mhjCheck('positive preference remains separate',strpos($after,'Пожелания: спокойный отель')!==false,true);
mhjCheck('negative preference remains separate',strpos($after,'Не подходит: шумные вечеринки')!==false,true);

$partial=ManagerHandoffContextService::build(['city'=>'Москва','children'=>0],[],[]);
mhjCheck('early handoff lists only genuinely missing required search essentials',strpos($partial,'Не указано для поиска: направление, дата вылета, количество ночей, количество взрослых')!==false,true);
mhjCheck('known child count is not hidden behind a generic party gap',strpos($partial,'Не указано для поиска: направление, дата вылета, количество ночей, состав туристов')===false,true);
mhjCheck('early handoff does not turn optional hotel wishes into mandatory unknowns',strpos($partial,'звёз')===false&&strpos($partial,'питани')===false,true);
mhjCheck('early handoff next action refers only to required-search gap',strpos($partial,'уточнить только перечисленное в «Не указано для поиска»')!==false,true);
mhjCheck('optional budget stays separate from required-search gap',strpos($partial,'Не указано: бюджет (необязательно; уточнять только если нужен до первого предложения)')!==false,true);

$missingChildren=ManagerHandoffContextService::build([
    'city'=>'Москва','country'=>'Турция','adults'=>2,
    'nights'=>'7','date'=>'10.10.2026',
],[],[]);
mhjCheck('known adults expose only missing child count',strpos($missingChildren,'Не указано для поиска: количество детей')!==false,true);
mhjCheck('known adults are not relabeled as wholly unknown party',strpos($missingChildren,'Не указано для поиска: состав туристов')===false,true);

$missingParty=ManagerHandoffContextService::build([
    'city'=>'Москва','country'=>'Турция','nights'=>'7','date'=>'10.10.2026',
],[],[]);
mhjCheck('fully unknown party keeps concise composition label',strpos($missingParty,'Не указано для поиска: состав туристов')!==false,true);

$missingAges=ManagerHandoffContextService::build([
    'city'=>'Москва','country'=>'Турция','adults'=>2,'children'=>1,
    'nights'=>'7','date'=>'10.10.2026',
],[],[]);
mhjCheck('positive child count exposes only missing current ages',strpos($missingAges,'Не указано для поиска: возраст детей')!==false,true);
mhjCheck('known party with missing ages is not mislabeled as wholly unknown',strpos($missingAges,'Не указано для поиска: состав туристов')===false,true);

foreach([
    ['post_hotel','Хочет тур в Side Star Resort'],
    ['custom_request','Нужен подбор по пожеланиям'],
    ['unconfirmed','Выбор отеля пока не подтверждён'],
] as [$status,$label]){
    $intent=['status'=>$status,'label'=>$label,'source_hotel_name'=>'Side Star Resort'];
    $summary=ManagerHandoffContextService::build($context,$messages,['hotel_request_intent'=>$intent]);
    mhjCheck('manager separates choice from advert: '.$status,str_contains($summary,'Запрос: '.$label."\nИсточник: публикация Side Star Resort"),true);
    mhjCheck('choice keeps known party and budget: '.$status,str_contains($summary,'Туристы: 2 взр. + 0 реб.')&&str_contains($summary,'250 000 RUB на всех'),true);
}

$rawChoice='hotel_intent_same:'.str_repeat('a',32);
foreach([$rawChoice,'g1_1234abcd_'.$rawChoice] as $payload){
    $rawMessages=[['direction'=>'inbound','sender_type'=>'customer','text'=>$payload]];
    mhjCheck('raw hotel token never appears as tourist prose: '.$payload,ManagerHandoffContextService::customerTranscript($rawMessages),'');
}

$eventSource=(string)file_get_contents(__DIR__ . '/../services/ManagerHandoffEventContextService.php');
$apiSource=(string)file_get_contents(__DIR__ . '/../manager/api.php');
$callbackSource=(string)file_get_contents(__DIR__ . '/../actions/callbacks/ManagerCallbackAction.php');
$aiManagerSource=(string)file_get_contents(__DIR__ . '/../actions/ManagerAction.php');

mhjCheck('projection reads only latest waiting-manager event',strpos($eventSource,"event_type='waiting_manager' ORDER BY id DESC LIMIT 1")!==false,true);
mhjCheck('projection consumes existing from_tours payload',strpos($eventSource,"'from_tours'=>!empty(\$payload['from_tours'])")!==false,true);
mhjCheck('projection is read-only',preg_match('/\b(?:UPDATE|INSERT|DELETE|REPLACE)\b/i',$eventSource)===0,true);
mhjCheck('callback handoff already records from_tours',strpos($callbackSource,"'from_tours'=>\$afterTours")!==false,true);
mhjCheck('AI handoff already records from_tours',strpos($aiManagerSource,"'from_tours'=>\$fromTours")!==false,true);
mhjCheck('manager detail reads latest journey context',strpos($apiSource,'ManagerHandoffEventContextService::latestManagerRequest($conversationId)')!==false,true);
mhjCheck('manager detail passes journey context into summary builder',strpos($apiSource,'$d[\'messages\'],$handoffContext')!==false,true);

$total=$passed+$failed;echo"\n--------------------------\n";echo"TOTAL {$total} | PASS {$passed} | FAIL {$failed}\n";exit($failed>0?1:0);
