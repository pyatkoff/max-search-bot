<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/DateContextResolver.php';
require_once __DIR__ . '/../services/AiDateContextService.php';

$passed = 0;
$failed = 0;
function dcrCheck(string $name, bool $ok): void {
    global $passed, $failed;
    if ($ok) { echo "PASS  {$name}\n"; $passed++; return; }
    echo "FAIL  {$name}\n"; $failed++;
}

$chatId = -926082702;
DateContextResolver::clear($chatId);

// The AI conversation owns the meaning of two endpoints. The legacy scalar
// parser below still serves wizard and compatibility callers.
$turn = static fn(string $text, string $field='date', string $previous='') =>
    DateContextResolver::departureTurn($chatId, $text, $previous, $field);
dcrCheck('bare range needs a known month', $turn('12–15') === null);
foreach (['12-15','12 – 15','с 12 по 15 числа.'] as $short) {
    DateContextResolver::clear($chatId);
    DateContextResolver::rememberMonth($chatId, 6, 2031);
    $month = PendingMonthStore::get($chatId);
    dcrCheck('duration and questions do not select a departure: '.$short,
        $turn($short, 'nights') === null && $turn($short.'?') === null
        && PendingMonthStore::get($chatId) === $month);
    $window = ['from'=>'12.06.2031','to'=>'15.06.2031','kind'=>'window'];
    dcrCheck('month follow-up preserves the complete outbound window: '.$short,
        ($turn($short)['ask'] ?? null) === false && PendingMonthStore::currentChoice($chatId, '') === $window
        && !empty($turn('16')['ask']) && $turn('13') === ['date'=>'13.06.2031','preview_for'=>$window]);
}
foreach (['26–31', '20–18', '0-3'] as $invalid) {
    DateContextResolver::clear($chatId);
    DateContextResolver::rememberMonth($chatId, 6, 2031);
    dcrCheck('invalid short interval creates no preview: '.$invalid,
        !empty($turn($invalid)['invalid']) && PendingMonthStore::currentChoice($chatId, '') === null);
}
foreach (['11–12 сентября 2031 вылет','Вылет с 11 по 12 сентября 2031','11.09–12.09.2031 вылет'] as $marked) {
    DateContextResolver::clear($chatId);
    dcrCheck('outbound label identifies the window: '.$marked,
        ($turn($marked)['ask']??null) === false
        && PendingMonthStore::get($chatId)['departure_choice'] === ['from'=>'11.09.2031','to'=>'12.09.2031','kind'=>'window']);
}
DateContextResolver::clear($chatId);
dcrCheck('unlabelled pair still needs clarification', !empty($turn('11–12 сентября 2031')['ask']));
$pending = PendingMonthStore::get($chatId);
foreach (['Верно', 'Да, всё верно!', 'да', 'Правильно.'] as $confirmation) {
    dcrCheck('acknowledging the pair leaves both meanings open: '.$confirmation,
        !empty($turn($confirmation,'city')['ask']) && !empty($turn($confirmation)['ask'])
        && PendingMonthStore::get($chatId)===$pending);
}
dcrCheck('other answers remain with their field',
    $turn('Да','children')===null && $turn('Москва','city')===null && $turn('Не верно','city')===null
    && $turn('Верно?','city')===null && PendingMonthStore::get($chatId)===$pending);
$turn('Даты поездки');
$fixed = PendingMonthStore::get($chatId);
dcrCheck('a new outbound range cannot erase a confirmed return',
    !empty($turn('7–9 сентября 2031 вылет')['ask']) && PendingMonthStore::get($chatId)===$fixed);
dcrCheck('outbound alternatives cannot erase a confirmed return',
    !empty($turn('7 или 9 сентября 2031 вылет')['ask']) && PendingMonthStore::get($chatId)===$fixed);
dcrCheck('invalid outbound days cannot erase a confirmed return',
    !empty($turn('31–32 сентября 2031 вылет')['invalid']) && PendingMonthStore::get($chatId)===$fixed);
DateContextResolver::clear($chatId);
dcrCheck('a return or a question does not assert an outbound window',
    (DateParser::departurePair('Вылет 11 сентября 2031, обратно 18 сентября 2031')['kind']??null)==='trip'
    && DateParser::departurePair('11–12 сентября 2031 вылет?')===null
    && DateParser::departurePair('11–12 сентября 2031 не вылет')===null);
foreach (['Вылет и обратно','Вылет и прилёт','Вылет 5, возврат 9','Даты поездки','Вариант 1','1-й вариант.'] as $reply) {
    $turn('с 5 по 9 июля 2030');
    dcrCheck('clarifies exact return without creating a departure preview: '.$reply,
        ($turn($reply)['ask']??null)===false
        && PendingMonthStore::get($chatId)['departure_choice']===['from'=>'05.07.2030','to'=>'09.07.2030','kind'=>'trip']);
}
foreach (['Можно в любой день','Мне без разницы','Любой вылет','В любой день в этом интервале',
    'Любой день вылета', 'Вылет в любой день!', 'Подойдёт любой день для вылета.',
    'Вылет с 5 до 9', 'Вылет с 05 по 09.', 'Вариант 2', '2-й вариант', '2‑й вариант!'] as $reply) {
    $turn('с 5 по 9 июля 2030');
    dcrCheck('clarifies window without narrowing to a single date: '.$reply,
        ($turn($reply)['ask']??null)===false
        && PendingMonthStore::get($chatId)['departure_choice']===['from'=>'05.07.2030','to'=>'09.07.2030','kind'=>'window']);
}
$turn('с 5 по 9 июля 2030');
$unresolved = PendingMonthStore::get($chatId);
foreach (['1','2'] as $number) {
    dcrCheck('possible menu number needs an explicit answer: '.$number,
        $turn($number)===['ask'=>true,'possible_option'=>(int)$number] && PendingMonthStore::get($chatId)===$unresolved);
    foreach (['adults','children','child_ages','nights','city',''] as $field) {
        dcrCheck("pending interval cannot intercept $field count $number",
            $turn($number,$field)===null && PendingMonthStore::get($chatId)===$unresolved);
    }
}
foreach (['Не в любой день','Мне без разницы какой отель','Вылет 5, возврат 4','Вылет и прилёт?','Любой день, но только до 7',
    'Не любой день вылета', 'Любой день вылета?', 'Любой день вылета, кроме среды',
    'Вылет с 6 до 9','Вылет с 9 до 5','Вылет с 5 по 9?','С 5 до 9','Вылет с 5 до 9 утра',
    'вариант 2?', 'не 1-й вариант', 'вариант 2 на 7 ночей', '2 взрослых'] as $reply) {
    $turn($reply);
    dcrCheck('ambiguous replies cannot silently confirm the original endpoints: '.$reply,
        (PendingMonthStore::get($chatId)['departure_choice']['kind']??null)==='undecided');
}
$turn('с 1 по 9 июля 2030');
dcrCheck('a day inside the ambiguous period keeps the explicit day correction',
    $turn('2')===['ask'=>true,'ambiguous_day'=>2]);
$turn('29.12.2030 - 02.01.2031');
dcrCheck('a possible January day is not an ordinal when the period spans New Year',
    $turn('2')===['ask'=>true] && PendingMonthStore::get($chatId)['departure_choice']['kind']==='undecided');
$turn('29.12.2030 - 01.01.2031');
dcrCheck('a digit outside the New Year period can prompt for clarification but cannot choose',
    $turn('2')===['ask'=>true,'possible_option'=>2] && PendingMonthStore::get($chatId)['departure_choice']['kind']==='undecided');
$turn('Даты поездки');
dcrCheck('a number cannot change a confirmed return',
    $turn('вариант 2')===null && PendingMonthStore::get($chatId)['departure_choice']['kind']==='trip');
DateContextResolver::clear($chatId);
dcrCheck('an option without a pending period does not create one', $turn('вариант 2')===null);
dcrCheck('bare departure bounds need a pending period', $turn('Вылет с 5 до 9') === null);
dcrCheck('two valid dates split over the new year need clarification',
    !empty($turn('28.12.2030 – 06.01')['ask']) &&
    PendingMonthStore::get($chatId)['departure_choice']['to'] === '06.01.2031');
dcrCheck('unqualified day numbers do not establish a cross-year window',
    !empty($turn('Вылет с 28 до 6')['ask'])
    && PendingMonthStore::get($chatId)['departure_choice']['kind'] === 'undecided');
dcrCheck('a flexible answer clarifies what those dates mean', empty($turn('Второй вариант')['ask'])
    && PendingMonthStore::get($chatId)['departure_choice']['kind'] === 'window');
dcrCheck('cross-year selection needs a month and inherits its year',
    $turn('4') === ['ask'=>true] && $turn('4 января') === ['date'=>'04.01.2031',
        'preview_for'=>['from'=>'28.12.2030','to'=>'06.01.2031','kind'=>'window']]);
dcrCheck('a confirmed window does not consume answers to other questions',
    $turn('Без разницы', 'city') === null && $turn('7 ночей') === null && $turn('2 взрослых') === null);
dcrCheck('impossible and reversed periods never commit their first endpoint',
    !empty($turn('31.02.2030-10.03.2030')['invalid']) && !empty($turn('20.03.2030 - 10.03.2030')['invalid']));
DateContextResolver::clear($chatId);
$turn('10.02.2030 - 25.02.2030');
$turn('Второй вариант');
dcrCheck('only plus a plain count is not a departure while collecting the party size',
    $turn('только 2', 'adults') === null && $turn('Только 16 февраля', 'adults') === ['date'=>'16.02.2030']
    && $turn('Только 16', 'date') === ['date'=>'16.02.2030']);
$turn('10.02.2030 - 25.02.2030');
$turn('Вылет и возвращение');
dcrCheck('a return deadline is retained, not used as another possible departure',
    PendingMonthStore::get($chatId)['departure_choice'] === ['from'=>'10.02.2030','to'=>'25.02.2030','kind'=>'trip']
    && $turn('Вылет с 10 до 25') === null
    && $turn('25 февраля') === ['ask'=>true]);
DateContextResolver::clear($chatId);
dcrCheck('a replacement is not an additional date',
    $turn('Только 3 февраля', 'date', '01.02.2030') === null
    && $turn('Не 1 февраля, а 3 февраля', 'date', '01.02.2030') === null);
$turn('Можно и 3 февраля', 'date', '01.02.2030');
dcrCheck('an added day inherits the trip year and does not include intervening days',
    $turn('2') === ['ask'=>true] && $turn('3 февраля') === ['date'=>'03.02.2030',
        'preview_for'=>['from'=>'01.02.2030','to'=>'03.02.2030','kind'=>'either']]);
DateContextResolver::clear($chatId);
foreach (['4 или 6 апреля 2030','04.04 или 06.04.2030','4 апреля 2030 либо 6 апреля'] as $alternatives) {
    $turn($alternatives);
    dcrCheck('only two discrete days can be previewed: '.$alternatives,
        $turn('5') === ['ask'=>true] && ($turn('6')['date'] ?? '') === '06.04.2030'
        && ($turn('4')['date'] ?? '') === '04.04.2030');
    DateContextResolver::clear($chatId);
}
$year = (int)date('Y');
dcrCheck('yearless alternatives straddle the upcoming New Year',
    DateParser::departurePair('28 декабря или 3 января')
        === ['from'=>'28.12.'.$year,'to'=>'03.01.'.($year+1),'kind'=>'either']
    && DateParser::departurePair('3 января или 28 декабря')
        === ['from'=>'03.01.'.($year+1),'to'=>'28.12.'.$year,'kind'=>'either']);
foreach ([
    ['28 декабря 2030 или 3 января', '28.12.2030', '03.01.2031'],
    ['28.12 или 03.01.2031', '28.12.2030', '03.01.2031'],
    ['3 января 2031 либо 28 декабря', '03.01.2031', '28.12.2030'],
    ['03.01 или 28.12.2030', '03.01.2031', '28.12.2030'],
    ['3 января 2031 или 28 декабря 2031', '03.01.2031', '28.12.2031'],
    ['6 или 4 апреля 2030', '06.04.2030', '04.04.2030'],
] as [$text,$from,$to]) {
    $turn($text);
    dcrCheck('alternatives preserve their order and the stated years: '.$text,
        (PendingMonthStore::get($chatId)['departure_choice'] ?? null) === ['from'=>$from,'to'=>$to,'kind'=>'either']
        && ($turn(substr($from,0,5))['date'] ?? null) === $from
        && ($turn(substr($to,0,5))['date'] ?? null) === $to);
    DateContextResolver::clear($chatId);
}
$turn('Можно и 3 января', 'date', '28.12.2030');
dcrCheck('a later January alternative follows the original December',
    $turn('1 января') === ['ask'=>true] && ($turn('3 января')['date'] ?? null) === '03.01.2031');
DateContextResolver::clear($chatId);
$turn('Можно и 28 декабря', 'date', '03.01.2031');
dcrCheck('a December alternative precedes the original January',
    ($turn('28 декабря')['date'] ?? null) === '28.12.2030');
DateContextResolver::clear($chatId);
dcrCheck('a duration is not a departure pair', $turn('4 или 6 ночей') === null);
$turn('Вылет 4 апреля, возврат 12 апреля 2030');
dcrCheck('explicit return stays distinct from a window',
    (PendingMonthStore::get($chatId)['departure_choice'] ?? null) === ['from'=>'04.04.2030','to'=>'12.04.2030','kind'=>'trip']
    && $turn('4 апреля') === ['ask'=>true]);
dcrCheck('a scalar guess cannot supersede a hard return',
    AiDateContextService::applyAiGuard($chatId, 'вылет 4 апреля', ['date'=>'04.04.2030']) === ['date'=>null]
    && PendingMonthStore::requiresClarification($chatId));
DateContextResolver::clear($chatId);
foreach (['Прилёт 16.03.2031', 'Прилет 16 марта', 'Прилёт: 16.03!', 'Прилёт 16'] as $reply) {
    $turn('06.03.2031 - 16.03.2031');
    $turn('06.03.2031');
    dcrCheck('separate arrival completes the original travel dates: '.$reply,
        !empty($turn($reply)['ask']) && PendingMonthStore::requiresClarification($chatId)
        && (PendingMonthStore::get($chatId)['departure_choice']??[])===
            ['kind'=>'trip','from'=>'06.03.2031','to'=>'16.03.2031','separate_return'=>true]
        && AiDateContextService::applyAiGuard($chatId,$reply,['date'=>'16.03.2031'])===['date'=>null]);
    DateContextResolver::clear($chatId);
}
dcrCheck('an arrival on its own cannot seed a departure, even via the model',
    DateParser::resolveDate('Прилет 16.03.2031')===[]
    && AiDateContextService::applyAiGuard($chatId,'Прилёт 16.03.2031',['date'=>'16.03.2031'])===['date'=>null]
    && !empty($turn('Прилёт 16.03.2031')['ask']) && PendingMonthStore::requiresClarification($chatId));
$turn('06.03.2031 - 16.03.2031');
$unresolved=PendingMonthStore::get($chatId);
dcrCheck('restating the full first day while city is missing cannot discard the unresolved pair',
    !empty($turn('06.03.2031','city')['restated_start']) && PendingMonthStore::get($chatId)===$unresolved);
foreach (['Прилёт 06.03.2031','Прилёт 05.03.2031','Прилет 31.02.2031','Прилёт в отель 07.03.2031'] as $arrival) {
    dcrCheck('unclear or invalid arrival preserves the open pair: '.$arrival,
        !empty($turn($arrival)['ask']) && PendingMonthStore::get($chatId)===$unresolved);
}
DateContextResolver::clear($chatId);
$turn('29.12.2030 – 08.01.2031');
dcrCheck('a repeated outbound day and a labelled arrival retain the year boundary',
    !empty($turn('Вылет 29.12.2030')['restated_start']) && !empty($turn('Прилёт 8')['unclear_arrival'])
    && !empty($turn('Прилёт 08.01')['ask'])
    && PendingMonthStore::tripLabels(PendingMonthStore::get($chatId)['departure_choice'])===['29.12.2030','08.01.2031']);
$bound=PendingMonthStore::get($chatId);
dcrCheck('a conflicting arrival cannot erase a fixed return',
    !empty($turn('Прилёт 12.01.2031')['unclear_arrival']) && PendingMonthStore::get($chatId)===$bound);
DateContextResolver::clear($chatId);
dcrCheck('a complete labelled pair also protects the return',
    (DateParser::departurePair('Вылет 06.03.2031, прилёт 16.03.2031')['kind']??null)==='trip');
dcrCheck('same-day flight arrival alone does not establish a return home',
    DateParser::departurePair('Вылет 06.03.2031, прилёт 06.03.2031')===[]);
dcrCheck('arrival time and terminal number do not revoke an existing search',
    $turn('Прилёт в 09:30?','','06.03.2031')===null && $turn('Прилет в терминал 2','','06.03.2031')===null
    && PendingMonthStore::get($chatId)===[]);
$preview = ['from'=>'04.04.2030','to'=>'06.04.2030','kind'=>'either','preview'=>'06.04.2030'];
PendingMonthStore::set($chatId,0,0,false,$preview);
dcrCheck('arrival during waiting suspends the preview and preserves the alternatives',
    !empty($turn('Прилёт 6 апреля','','06.04.2030')['unclear_arrival']) && PendingMonthStore::requiresClarification($chatId)
    && PendingMonthStore::currentChoice($chatId,'')===['from'=>'04.04.2030','to'=>'06.04.2030','kind'=>'either']);
PendingMonthStore::set($chatId,0,0,false,$preview);
$turn('Вернуться нужно до 15 апреля','','06.04.2030');
$trip=PendingMonthStore::get($chatId)['departure_choice']??[];
dcrCheck('adding a separate return keeps both options and revokes self-service search',
    !empty($trip) && PendingMonthStore::requiresClarification($chatId) && !isset($trip['preview'])
    && PendingMonthStore::tripLabels($trip)===['04.04.2030 или 06.04.2030','до 15.04.2030']);
$turn('Только 7 апреля');
$trip=PendingMonthStore::get($chatId)['departure_choice']??[];
dcrCheck('replacing outbound options cannot cancel an independent deadline',
    !empty($trip) && PendingMonthStore::requiresClarification($chatId)
    && PendingMonthStore::tripLabels($trip)===['07.04.2030','до 15.04.2030']);
DateContextResolver::clear($chatId);
PendingMonthStore::set($chatId, 0, 0, false, $preview);
dcrCheck('a preview belongs only to its own selected day',
    PendingMonthStore::currentChoice($chatId, '06.04.2030') === $preview
    && PendingMonthStore::currentChoice($chatId, '07.04.2030') === null);
dcrCheck('a later unrelated answer cannot discard the preview',
    AiDateContextService::applyAiGuard($chatId, 'два взрослых', ['date'=>'04.04.2030']) === ['date'=>null]
    && PendingMonthStore::currentChoice($chatId, '06.04.2030') === $preview);
DateContextResolver::clear($chatId);
dcrCheck('reset clears the preview with the rest of the trip', PendingMonthStore::get($chatId) === []);

// Synthetic reproduction: a month at the end of a full numeric date must not
// become the first day of a shorthand range (24.11-29.11 -> 11-29.11).
// Unsupported full-endpoint ranges retain the existing first-literal-date
// fallback; this repair does not introduce a new range or search-window policy.
foreach ([
    ['24.11-29.11', '24.11'],
    ['24.11–29.11', '24.11'],
    ['24.11—29.11', '24.11'],
    ['24/11-29/11', '24/11'],
    ['24. 11 - 29.11', '24.11'],
    ["24.\u{00A0}11–29.11", '24.11'],
    ['24.11.28-29.11.28', '24.11.28'],
    ['24.11.2030-29.11.2030', '24.11.2030'],
    ['24.11-03.12', '24.11'],
    ['Из Москвы в Египет, 24.11-29.11, 2 взрослых без детей', '24.11'],
] as [$input, $firstDate]) {
    $expected = DateParser::resolveDate($firstDate);
    dcrCheck('numeric range cannot start inside a date: ' . $input,
        DateParser::resolveDate($input) === $expected);
}
foreach (['24-29.11.2030', 'туры 24–29/11/2030', "Вылет\n24 — 29.11.2030"] as $input) {
    $range = DateParser::resolveDate($input);
    dcrCheck('standalone shorthand range retains midpoint and endpoints: ' . $input,
        ($range['date'] ?? '') === '27.11.2030'
        && ($range['range_from'] ?? '') === '24.11.2030'
        && ($range['range_to'] ?? '') === '29.11.2030');
}
DateContextResolver::rememberMonth($chatId, 12, 2030);
$numericLocal = AiDateContextService::resolveLocal($chatId, '24.11.28-29.11.28');
dcrCheck('AI local parsing does not seed a suffix-derived date', ($numericLocal['date'] ?? '') === '24.11.2028');
dcrCheck('literal numeric date clears obsolete pending month', PendingMonthStore::get($chatId) === []);
$numericGuard = AiDateContextService::applyAiGuard($chatId, '24.11.28-29.11.28', ['date'=>'20.11.2028', 'nights'=>'5']);
dcrCheck('AI guard preserves literal date instead of an invented range midpoint', ($numericGuard['date'] ?? '') === '24.11.2028');
dcrCheck('numeric date guard does not change other trip values', ($numericGuard['nights'] ?? '') === '5');

// Synthetic reproduction of the observed spaced numeric-date rejection.
// Formatting must not alter the explicit year, calendar validation or AI guard.
foreach ([
    ['18 . 11.2030', '18.11.2030'],
    ['18.11 . 2030', '18.11.2030'],
    [' 18 . 11 . 2030 ', '18.11.2030'],
    ["18\u{00A0}.\u{00A0}11 . 2030", '18.11.2030'],
    ['18 / 11 / 30', '18/11/30'],
    ['18 . 11 . 2020', '18.11.2020'],
    ['29 . 02 . 2032', '29.02.2032'],
    ['29 . 02 . 2030', '29.02.2030'],
    ['31 . 11 . 2030', '31.11.2030'],
] as [$spaced, $compact]) {
    dcrCheck('explicit numeric date spacing: ' . $compact,
        DateParser::resolveDate($spaced) === DateParser::resolveDate($compact));
}
DateContextResolver::rememberMonth($chatId, 12, 2030);
$spacedLocal = AiDateContextService::resolveLocal($chatId, '18 . 11.2030');
dcrCheck('AI local date recognizes spaced explicit input', ($spacedLocal['date'] ?? '') === '18.11.2030');
dcrCheck('spaced explicit date clears obsolete month context', PendingMonthStore::get($chatId) === []);
$spacedGuard = AiDateContextService::applyAiGuard($chatId, '18 . 11.2030', ['date'=>'20.12.2030']);
dcrCheck('spaced explicit user date wins over AI guess', ($spacedGuard['date'] ?? '') === '18.11.2030');

// A complete whitespace-delimited date confirms its own month and year.
// Synthetic values are independent of the private dialogue that exposed this.
$explicitYear = (int)date('Y') + 2;
foreach ([
    '17 12 '.$explicitYear,
    ' 17  12  '.$explicitYear.' ',
    "17\t12\t".$explicitYear,
    "17\u{00A0}12\u{00A0}".$explicitYear,
    "17\u{202F}12\u{202F}".$explicitYear,
] as $completeDate) {
    dcrCheck('whole spaced date retains the exact explicit calendar value',
        DateParser::resolveDate($completeDate) === DateParser::resolveDate('17.12.'.$explicitYear));
}
foreach ([
    '31 04 '.$explicitYear, '29 02 2030', '17 13 '.$explicitYear,
    '17 12', '17 12 30', '17 12 0000', '17 12 0030',
    '17 12 '.$explicitYear.'?', 'не 17 12 '.$explicitYear,
    'вылет 17 12 '.$explicitYear, '17 12 '.$explicitYear.' на 8 ночей',
    '17-18 12 '.$explicitYear, '17 12 '.$explicitYear.' или 18 12 '.$explicitYear,
    "17\n12\n".$explicitYear, '2 взрослых 12 лет 2030',
] as $notAConfirmedDate) {
    dcrCheck('unsupported spaced numeric text cannot invent a departure',
        empty(DateParser::resolveDate($notAConfirmedDate)['date']));
}
dcrCheck('whole explicit correction retains only the positive replacement',
    (DateParser::resolveDate('не 17 12 '.$explicitYear.', а 18 12 '.$explicitYear)['date'] ?? '') === '18.12.'.$explicitYear);
PendingMonthStore::set($chatId, 7, $explicitYear, true);
$completeLocal = AiDateContextService::resolveLocal($chatId, '17 12 '.$explicitYear);
dcrCheck('complete spaced date clears another months pending range',
    $completeLocal['date'] === '17.12.'.$explicitYear && PendingMonthStore::get($chatId) === []);
$completeGuard = AiDateContextService::applyAiGuard($chatId, '17 12 '.$explicitYear,
    ['date'=>'18.07.'.$explicitYear, 'nights'=>'8']);
dcrCheck('complete literal date wins over model guess without changing duration',
    $completeGuard['date'] === '17.12.'.$explicitYear && $completeGuard['nights'] === '8');
PendingMonthStore::set($chatId, 7, $explicitYear, true);
$pastComplete = AiDateContextService::resolveLocal($chatId, '17 12 2001');
dcrCheck('explicit past year is not advanced or allowed to clear clarification',
    $pastComplete['date'] === '17.12.2001' && PendingMonthStore::requiresClarification($chatId));
DateContextResolver::clear($chatId);

// A missing space in a complete short date retains the ordinary date contract.
foreach ([
    ['9апреля 2030', '9 апреля 2030'],
    ['9АПРЕЛЯ 2030', '9 апреля 2030'],
    ['29февраля 2032', '29 февраля 2032'],
    ['31января 2030.', '31 января 2030'],
    ['9апреля', '9 апреля'],
] as [$attached, $spaced]) {
    dcrCheck('attached named date equals ordinary spelling: '.$attached,
        DateParser::resolveDate($attached) === DateParser::resolveDate($spaced));
}
foreach (['31апреля 2030', '29февраля 2030', '9апреля 2030?', 'ребёнку9апреля 2030', '9апреля или 10апреля 2030'] as $unsupportedAttached) {
    dcrCheck('attached spelling cannot invent an invalid or ambiguous day: '.$unsupportedAttached,
        empty(DateParser::resolveDate($unsupportedAttached)['date']));
}
DateContextResolver::rememberMonth($chatId, 12, 2030);
$attachedLocal = AiDateContextService::resolveLocal($chatId, '9апреля 2030');
dcrCheck('attached date completes actual local parsing and clears stale month',
    $attachedLocal['date'] === '09.04.2030' && PendingMonthStore::get($chatId) === []);
$attachedGuard = AiDateContextService::applyAiGuard($chatId, '9апреля 2030', ['date'=>'20.12.2030','nights'=>'11']);
dcrCheck('attached date overrides conflicting model date without losing nights',
    $attachedGuard['date'] === '09.04.2030' && $attachedGuard['nights'] === '11');
DateContextResolver::rememberMonth($chatId, 7, 2030);
PendingMonthStore::set($chatId, 7, 2030, true);
$attachedClarification = AiDateContextService::resolveLocal($chatId, '9апреля 2030');
dcrCheck('attached explicit date also completes pending window clarification',
    $attachedClarification['date'] === '09.04.2030' && PendingMonthStore::get($chatId) === []);
// A failed negative control must not leak its pending month into later cases.
DateContextResolver::clear($chatId);

// Synthetic cross-month windows cannot borrow a phase from another month.
foreach (['конец июня — начало июля', 'июль или июнь', 'с середины августа до начала сентября'] as $window) {
    DateContextResolver::rememberMonth($chatId, 12, 2030);
    $windowLocal = AiDateContextService::resolveLocal($chatId, $window);
    dcrCheck('two-month window requires clarification: ' . $window,
        !empty($windowLocal['ambiguous_months']) && $windowLocal['date'] === '' && !$windowLocal['month_only']);
    dcrCheck('two-month window discards stale pending month', PendingMonthStore::get($chatId) === []);
    $windowGuard = AiDateContextService::applyAiGuard($chatId, $window, ['date'=>'05.06.2030', 'nights'=>'8']);
    dcrCheck('AI cannot invent one departure for two months', $windowGuard['date'] === null && $windowGuard['nights'] === '8');
}
dcrCheck('single-month phase still resolves in its own month',
    (DateParser::resolveDate('начало июля 2030')['date'] ?? '') === '05.07.2030');
$clarified = AiDateContextService::resolveLocal($chatId, '29.06.2030');
dcrCheck('explicit clarification resolves without a stale pending month', $clarified['date'] === '29.06.2030');


// Synthetic spellings and replacements; no real tourist transcript in fixtures.
foreach (['17ое августа 2030', '17ого августа 2030', '17-го августа 2030', '17-е августа 2030'] as $ordinal) {
    dcrCheck('ordinal day before named month: ' . $ordinal,
        (DateParser::resolveDate($ordinal)['date'] ?? '') === '17.08.2030');
}
dcrCheck('ordinal parsing still rejects an impossible calendar day',
    empty(DateParser::resolveDate('31ое февраля 2030')['date']));
dcrCheck('ordinal date does not turn a child age into a departure day',
    empty(DateParser::resolveDate('ребёнку 5 лет, август 2030')['date']));
foreach ([
    ['не 12.03.2030, а 19.04.2030', '19.04.2030'],
    ['Не 12 марта 2030 а 19 апреля 2030', '19.04.2030'],
    ['не 12 марта, а 19ое апреля 2030', '19.04.2030'],
] as [$correction, $expectedDate]) {
    dcrCheck('replacement date wins over rejected first literal: ' . $correction,
        (DateParser::resolveDate($correction)['date'] ?? '') === $expectedDate);
    $guard = AiDateContextService::applyAiGuard($chatId, $correction, ['date'=>'12.03.2030', 'nights'=>'9']);
    dcrCheck('canonical guard keeps replacement and unrelated nights',
        ($guard['date'] ?? '') === $expectedDate && $guard['nights'] === '9');
}
dcrCheck('invalid replacement never falls back to rejected old date',
    empty(DateParser::resolveDate('не 12.03.2030, а 31.02.2030')['date']));
DateContextResolver::rememberMonth($chatId, 12, 2030);
$ordinalLocal = AiDateContextService::resolveLocal($chatId, '17ое августа 2030');
dcrCheck('ordinal day passes through actual local date boundary',
    $ordinalLocal['date'] === '17.08.2030' && PendingMonthStore::get($chatId) === []);

// Keep remembered-month checks independent of today's day in December.
$pendingYear = (int)date('Y') + 1;
$monthOnly = DateContextResolver::resolveFromText($chatId, 'в декабре '.$pendingYear);
dcrCheck('month-only text is recognized without inventing a day', empty($monthOnly['date']) && ($monthOnly['month'] ?? null) === 12 && ($monthOnly['year'] ?? null) === $pendingYear);
$pending = PendingMonthStore::get($chatId);
dcrCheck('month-only recognition stores pending context', ($pending['month'] ?? null) === 12 && ($pending['year'] ?? null) === $pendingYear);
$flexibleLiteral = DateParser::resolveDate('февраль 2030, любой день');
dcrCheck('explicit flexibility does not invent any calendar day', empty($flexibleLiteral['date']) && $flexibleLiteral['month'] === 2 && $flexibleLiteral['year'] === 2030);
$shortRange = DateParser::resolveDate('28–29 ноября 2030');
dcrCheck('named short range requires a choice, not a guessed midpoint', !empty($shortRange['ambiguous_range']) && empty($shortRange['date']));

dcrCheck('pending short day resolves against remembered month', DateContextResolver::resolvePendingShortDate($chatId, '14') === '14.12.'.$pendingYear);
dcrCheck('successful short day clears pending context', PendingMonthStore::get($chatId) === []);

// A past day of the current month moves to the next year. The first
// day has no earlier day, so the same input still means today.
$now = new DateTimeImmutable('today');
DateContextResolver::rememberMonth($chatId, (int)$now->format('n'), (int)$now->format('Y'));
$expectedFirst = $now->format('j') === '1' ? $now : $now->modify('first day of this month')->modify('+1 year');
dcrCheck('pending first day advances only after it has passed',
    DateContextResolver::resolvePendingShortDate($chatId, '1') === $expectedFirst->format('d.m.Y'));
dcrCheck('resolved first day clears pending context', PendingMonthStore::get($chatId) === []);

DateContextResolver::resolveFromText($chatId, 'декабрь '.$pendingYear);
dcrCheck('pending day range keeps existing midpoint semantics', DateContextResolver::resolvePendingShortDate($chatId, '28-31') === '30.12.'.$pendingYear);

DateContextResolver::resolveFromText($chatId, 'декабрь '.$pendingYear);
dcrCheck('pending end-of-month keeps existing anchor semantics', DateContextResolver::resolvePendingShortDate($chatId, 'конец месяца') === '28.12.'.$pendingYear);

DateContextResolver::resolveFromText($chatId, 'декабрь '.$pendingYear);
dcrCheck('invalid short day is rejected', DateContextResolver::resolvePendingShortDate($chatId, '99') === '');
$pendingAfterInvalid = PendingMonthStore::get($chatId);
dcrCheck('invalid clarification does not discard pending month', ($pendingAfterInvalid['month'] ?? null) === 12 && ($pendingAfterInvalid['year'] ?? null) === $pendingYear);

$exact = DateContextResolver::resolveFromText($chatId, '15.11.2026');
dcrCheck('explicit full date keeps DateParser canonical value', ($exact['date'] ?? '') === '15.11.2026');
dcrCheck('explicit full date clears older pending context', PendingMonthStore::get($chatId) === []);

DateContextResolver::clear($chatId);
$local = AiDateContextService::resolveLocal($chatId, 'в декабре 2026');
dcrCheck('AI local date policy exposes month-only clarification', ($local['date'] ?? null) === '' && !empty($local['month_only']));
$guarded = AiDateContextService::applyAiGuard($chatId, 'в декабре 2026', ['date'=>'15.11.2026']);
dcrCheck('AI date guard rejects invented date when user named only month', array_key_exists('date', $guarded) && $guarded['date'] === null);
$guarded = AiDateContextService::applyAiGuard($chatId, '15.11.2026', ['date'=>'20.12.2026']);
dcrCheck('explicit user date overrides conflicting AI date', ($guarded['date'] ?? '') === '15.11.2026');
DateContextResolver::resolveFromText($chatId, 'декабрь 2026');
$guarded = AiDateContextService::applyAiGuard($chatId, 'без даты в тексте', ['date'=>'20.12.2026']);
dcrCheck('AI date without user month remains allowed', ($guarded['date'] ?? '') === '20.12.2026');
dcrCheck('allowed AI date clears older pending month', PendingMonthStore::get($chatId) === []);


// Synthetic named-month windows must not become their last endpoint or midpoint.
// Only the new clarification flow is stateful; ordinary numeric policies above stay intact.
DateContextResolver::clear($chatId);
foreach (['с 17 по 26 июля 2030', 'с17по26 июля 2030', '17–26 июля 2030', '17 - 26 июля 2030', 'с 17-го по 26ое июля 2030', '2 взрослых, с 17 до 26 июля 2030 на 9 ночей'] as $window) {
    $parsed = DateParser::resolveDate($window);
    dcrCheck('named window needs clarification: ' . $window,
        !empty($parsed['ambiguous_range']) && empty($parsed['date']) && $parsed['month'] === 7 && $parsed['year'] === 2030);
}
foreach (['с 26 по 17 июля 2030', 'с 31 по 35 февраля 2030'] as $invalidWindow) {
    dcrCheck('invalid/reversed named interval cannot select an endpoint',
        !empty(DateParser::resolveDate($invalidWindow)['ambiguous_range'])
        && empty(DateParser::resolveDate($invalidWindow)['date']));
}
dcrCheck('same-day named interval stays unambiguous',
    (DateParser::resolveDate('17–17 июля 2030')['date'] ?? '') === '17.07.2030');
DateContextResolver::rememberMonth($chatId, 12, 2030);
$rangeLocal = AiDateContextService::resolveLocal($chatId, 'с 17 по 26 июля 2030');
dcrCheck('range replaces an obsolete pending month without guessing a departure',
    !empty($rangeLocal['ambiguous_range']) && $rangeLocal['date'] === ''
    && PendingMonthStore::get($chatId) === ['month'=>0,'year'=>0,'requires_clarification'=>true,
        'departure_choice'=>['from'=>'17.07.2030','to'=>'26.07.2030','kind'=>'undecided']]);
$guardedWindow = AiDateContextService::applyAiGuard($chatId, '2 взрослых', ['date'=>'26.07.2030','adults'=>2,'nights'=>'9']);
dcrCheck('later unrelated answer cannot restore an AI-guessed departure',
    $guardedWindow === ['date'=>null,'adults'=>2,'nights'=>'9'] && PendingMonthStore::requiresClarification($chatId));
$questionContext = AiDateContextService::resolveLocal($chatId, 'Есть ли бассейн?');
dcrCheck('pending clarification does not misclassify a later FAQ as another literal range',
    empty($questionContext['ambiguous_range']) && PendingMonthStore::requiresClarification($chatId));
dcrCheck('repeating a short interval does not turn it into a midpoint in this flow',
    DateContextResolver::resolvePendingShortDate($chatId, '17-26') === '' && PendingMonthStore::requiresClarification($chatId));
dcrCheck('clarification state remains scoped to its own dialogue',
    !PendingMonthStore::requiresClarification($chatId - 1));
DateContextResolver::rememberMonth($chatId, 8, 2030);
dcrCheck('compatibility month updates retain the unresolved departure',
    PendingMonthStore::get($chatId) === ['month'=>8,'year'=>2030,'requires_clarification'=>true]);
$severalMonths = AiDateContextService::resolveLocal($chatId, 'июль или август 2030');
dcrCheck('later multiple months cannot inherit the previous range month',
    !empty($severalMonths['ambiguous_months'])
    && PendingMonthStore::get($chatId) === ['month'=>0,'year'=>0,'requires_clarification'=>true]);
dcrCheck('bare day with an unresolved month does not acquire the previous month',
    DateContextResolver::resolvePendingShortDate($chatId, '18') === '');
AiDateContextService::resolveLocal($chatId, 'август 2030');
dcrCheck('a newly specified month retains the unresolved day',
    PendingMonthStore::get($chatId) === ['month'=>8,'year'=>2030,'requires_clarification'=>true]);
dcrCheck('explicit day finishes the clarified month once',
    DateContextResolver::resolvePendingShortDate($chatId, '18') === '18.08.2030' && PendingMonthStore::get($chatId) === []);
AiDateContextService::resolveLocal($chatId, 'с 17 по 26 июля 2030');
$exactGuard = AiDateContextService::applyAiGuard($chatId, '17.07.2030', ['date'=>'26.07.2030']);
dcrCheck('explicit full date clears range clarification and overrides the model',
    $exactGuard['date'] === '17.07.2030' && PendingMonthStore::get($chatId) === []);
AiDateContextService::resolveLocal($chatId, 'с 17 по 26 июля 2030');
$rejectedPast = AiDateContextService::applyAiGuard($chatId, '17.07.2020', ['date'=>'26.07.2030']);
dcrCheck('a past full date rejected by current admission does not expose old saved needs',
    $rejectedPast['date'] === '17.07.2020' && PendingMonthStore::requiresClarification($chatId));
AiDateContextService::resolveLocal($chatId, 'с 17 по 26 июля 2020');
dcrCheck('a past short date retains clarification until an admissible departure is supplied',
    DateContextResolver::resolvePendingShortDate($chatId, '18') === '18.07.2020'
    && PendingMonthStore::requiresClarification($chatId));
DateContextResolver::clear($chatId);
dcrCheck('existing date/reset clearing removes the new pending state', PendingMonthStore::get($chatId) === []);
$routeHandler = (string)file_get_contents(dirname(__DIR__).'/handlers/DepartureRouteAdviceHandler.php');
$rangeDecline = strpos($routeHandler, "if (!empty(\$dateInfo['ambiguous_range'])) return false;");
dcrCheck('route advice leaves named-window clarification to its canonical owner before constructing advice',
    $rangeDecline !== false && $rangeDecline < strpos($routeHandler, 'new DepartureRouteResolver()'));

$handler = (string)file_get_contents(__DIR__ . '/../handlers/AiDateHandler.php');
dcrCheck('AI date handler delegates to shared date context resolver', strpos($handler, 'DateContextResolver::resolveFromText') !== false && strpos($handler, 'DateContextResolver::resolvePendingShortDate') !== false);
dcrCheck('AI date handler no longer owns pending store directly', strpos($handler, 'PendingMonthStore::') === false);

$messageHandler = (string)file_get_contents(__DIR__ . '/../handlers/AiMessageHandler.php');
dcrCheck('message handler routes local date policy through service', strpos($messageHandler, 'AiDateContextService::resolveLocal') !== false);
dcrCheck('message handler routes AI date guard through service', strpos($messageHandler, 'AiDateContextService::applyAiGuard') !== false);
dcrCheck('message handler no longer owns resolveFromText date policy', strpos($messageHandler, 'AiDateHandler::rememberMonthFromText') === false);
dcrCheck('pending short date uses canonical application boundary', strpos($messageHandler, 'NeedApplicationService::applyParameters') !== false && strpos($messageHandler, "['date'=>\$shortDateValue]") !== false);
dcrCheck('pending short date uses canonical progression boundary', strpos($messageHandler, 'NeedProgressionService::advance($chat_id)') !== false);
dcrCheck('message handler no longer writes pending date directly', strpos($messageHandler, 'MaxSearchApi::saveLastValue') === false && strpos($messageHandler, 'MaxSearchApi::$statusDate') === false);

$stateHandler = (string)file_get_contents(__DIR__ . '/../handlers/StateMessageHandler.php');
$dateBranchStart = strpos($stateHandler, 'elseif($status==MaxSearchApi::$statusDate)');
$dateBranchEnd = $dateBranchStart === false ? false : strpos($stateHandler, 'elseif($status==MaxSearchApi::$statusPhone)', $dateBranchStart);
$dateBranch = ($dateBranchStart === false || $dateBranchEnd === false) ? '' : substr($stateHandler, $dateBranchStart, $dateBranchEnd - $dateBranchStart);
dcrCheck('explicit wizard date branch exists', $dateBranch !== '');
dcrCheck('explicit wizard date completion uses canonical progression', strpos($dateBranch, 'NeedProgressionService::advance($chat_id);') !== false);
dcrCheck('explicit wizard date completion no longer bypasses optional-budget progression', strpos($dateBranch, 'DialogueView::check($chat_id);') === false);

DateContextResolver::clear($chatId);
echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed ? 1 : 0);
