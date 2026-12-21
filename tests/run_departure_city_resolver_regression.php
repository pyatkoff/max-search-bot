<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/DepartureCityResolver.php';

$passed = 0; $failed = 0;
function rcheck(string $name, $actual, $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { echo "PASS  {$name}\n"; $passed++; return; }
    echo "FAIL  {$name}\n"; $failed++;
}

$rows = [
    ['id'=>1,'name'=>'Москва','name_genitive'=>'Москвы'],
    ['id'=>2,'name'=>'Санкт-Петербург','name_genitive'=>'Санкт-Петербурга'],
    ['id'=>3,'name'=>'Калининград','name_genitive'=>'Калининграда'],
    ['id'=>4,'name'=>'Минеральные Воды','name_genitive'=>'Минеральных Вод'],
    ['id'=>5,'name'=>'Самара','name_genitive'=>'Самары'],
];

rcheck('matches canonical departure name', DepartureCityResolver::bestMatch('хочу тур с вылетом из москва', $rows), ['city'=>'Москва','city_id'=>1,'matched'=>'Москва']);
rcheck('matches genitive departure name', DepartureCityResolver::bestMatch('хочу тур из калининграда', $rows), ['city'=>'Калининград','city_id'=>3,'matched'=>'Калининграда']);
rcheck('does not match city without departure marker', DepartureCityResolver::bestMatch('живу в калининграде', $rows), false);
rcheck('does not invent unknown departure', DepartureCityResolver::bestMatch('вылет из омска', $rows), false);

rcheck('field match ignores case for live full city', DepartureCityResolver::bestFieldMatch('Минеральные воды', $rows), ['city'=>'Минеральные Воды','city_id'=>4,'matched'=>'Минеральные Воды']);
rcheck('field match accepts live abbreviated city', DepartureCityResolver::bestFieldMatch('Мин. Воды', $rows), ['city'=>'Минеральные Воды','city_id'=>4,'matched'=>'Минеральные Воды']);
rcheck('field match does not treat bare prefix as abbreviation', DepartureCityResolver::bestFieldMatch('Мин Воды', $rows), false);
rcheck('field match does not invent unknown city', DepartureCityResolver::bestFieldMatch('Мин. Озёра', $rows), false);
rcheck('field match rejects ambiguous abbreviation', DepartureCityResolver::bestFieldMatch('Сан. Город', [
    ['id'=>10,'name'=>'Санкт Город','name_genitive'=>'Санкт Города'],
    ['id'=>11,'name'=>'Санаторный Город','name_genitive'=>'Санаторного Города'],
]), false);

// The active departure catalogue also spells the city «С.Петербург».
$shortDirectory = [['id'=>'5','name'=>'С.Петербург','name_genitive'=>'С.Петербурга']];
foreach (['Санкт-Петербург','санкт петербург','СПб','Питер','Петербург','С. Петербург','Санкт‑Петербург'] as $name) {
    $city = DepartureCityResolver::bestFieldMatch($name, $shortDirectory);
    rcheck('departure alias uses the catalogue value: '.$name, [$city['city'] ?? null, $city['city_id'] ?? null], ['С.Петербург',5]);
    rcheck('inactive alias stays a departure clarification: '.$name, DepartureCityResolver::isUnresolvedCityLikeAnswer($name), true);
}
rcheck('short alias also works against full name', DepartureCityResolver::bestFieldMatch('питер', $rows)['city'] ?? null, 'Санкт-Петербург');
rcheck('explicit departure retains the form for destination exclusion',
    DepartureCityResolver::bestMatch('из питера в египет', $shortDirectory),
    ['city'=>'С.Петербург','city_id'=>5,'matched'=>'Питера']);
rcheck('alias without an explicit departure marker does not select a city',
    DepartureCityResolver::bestMatch('хочу в питер', $shortDirectory), false);
rcheck('departure alias retains independent trip facts',
    DepartureCityResolver::bestCompoundFieldMatch('Санкт Петербург на 6 ночей', $shortDirectory)['remaining_text'] ?? null, 'на 6 ночей');
rcheck('no active record cannot produce a departure alias', DepartureCityResolver::bestFieldMatch('СПб', array_slice($rows, 0, 1)), false);
rcheck('two matching IDs require clarification', DepartureCityResolver::bestFieldMatch('СПб', array_merge($shortDirectory, $rows)), false);
foreach (['Питерская','из Питера или из Москвы','не из Питера','Петербургский','в Санкт-Петербург'] as $text) {
    rcheck('do not infer a departure from '.$text, DepartureCityResolver::bestMatch($text, $shortDirectory), false);
    rcheck('reject non-scalar departure answer '.$text, DepartureCityResolver::bestFieldMatch($text, $shortDirectory), false);
}
foreach ([0, -5, '5x', '05', '99', 5.3, true, str_repeat('5', 30)] as $id) {
    $directory = [['id'=>$id,'name'=>'С.Петербург']];
    rcheck('invalid departure ID cannot select an alias: '.json_encode($id), DepartureCityResolver::bestFieldMatch('СПб', $directory), false);
    rcheck('invalid departure ID cannot select a marked city: '.json_encode($id), DepartureCityResolver::bestMatch('из С.Петербург', $directory), false);
}

$geoRows = array_merge($rows, [
    ['id'=>'871','name'=>'Екатеринбург'],
    ['id'=>872,'name'=>'Новосибирск'],
    ['id'=>873,'name'=>'Н.Новгород'],
    ['id'=>874,'name'=>'Нижнекамск'],
    ['id'=>875,'name'=>'Ростов-на-Дону','name_genitive'=>'Ростова-на-Дону'],
]);
foreach ([
    'Вылет из Мск в Турцию'=>1, 'из мск в 14:00 МСК'=>1, 'из MOW'=>1, 'в DXB из Мск'=>1,
    'из Екб в 12:00 МСК'=>871, 'не из МСК, а из Екб'=>871, 'из Нск в Мск'=>872,
    'Вылет из Москвы не раньше 10 июля'=>1, 'Вылет из Москвы, не менее 7 ночей'=>1,
    'из Москвы с ребёнком, бюджет не больше 180 тысяч'=>1, 'из Екатеринбурга в 10:00 (МСК)'=>871,
    'из НН'=>873, 'из Минвод'=>4, 'из Кёнига'=>3, 'из Ростова-на-Дону'=>875,
] as $text=>$id) {
    rcheck('origin resolves to one active ID: '.$text, DepartureCityResolver::bestMatch($text, $geoRows)['city_id'] ?? null, $id);
}
rcheck('retain departure spelling for destination exclusion',
    DepartureCityResolver::bestMatch('из Мск в Сочи', $geoRows)['matched'] ?? null, 'МСК');
rcheck('retain ё for destination exclusion', DepartureCityResolver::bestMatch('из Кёнига', $geoRows)['matched'] ?? null, 'Кёнига');
rcheck('legacy Petersburg directory spelling stays valid',
    DepartureCityResolver::bestMatch('из Питера', [['id'=>5,'name'=>'Санкт Петербург']])['city_id'] ?? null, 5);
rcheck('matching an unrelated short directory label cannot replace an inactive city',
    DepartureCityResolver::bestFieldMatch('Мск', [['id'=>991,'name'=>'Мск']]), false);
rcheck('field alias binds the actual row', DepartureCityResolver::bestFieldMatch('Екб', $geoRows)['city_id'] ?? null, 871);
rcheck('field alias keeps trip facts', DepartureCityResolver::bestCompoundFieldMatch('Нск на 7 ночей', $geoRows)['remaining_text'] ?? null, 'на 7 ночей');
rcheck('aliases can be clarified without selecting either',
    array_column(DepartureCityResolver::bestFieldAlternatives('МСК или Екб', $geoRows), 'city_id'), [1,871]);
foreach (['SVO','ШРМ','Шереметьево','Бегишево','Шарик','Владик','NSK','MSK','EKB','MСК','МСК+3','МСК?','из Мск в Египет'] as $text) {
    rcheck('no scalar city: '.$text, DepartureCityResolver::bestFieldMatch($text, $geoRows), false);
}
foreach ([
    'по МСК','из МСК +3','в Мск','до Мск','через Мск','из мск через Стамбул','из Москвы через Стамбул',
    'из Мск или Екб','из Москвы, Екб','из Москвы/Екб','из Москвы, из Неизвестного','из Москвы и Екб',
    'из Москвы, только SVO','только SVO, вылет из Москвы','из Москвы аэропорт Шереметьево','из Мск ДМД','из SVO','из Шереметьево',
    'из Владика','из NSK','из MSK','из МCК','я родом из Москвы','мы сами из Москвы','не из Мск',
    'трансфер из Москвы','такси из Мск','обратно из Москвы','из Ростова-на-Дону и Екб','из Ростова-на-Дону только SVO','из Мск плюс 3','из МСК минус 2',
    'из Москвы, нет, из МСК','можно ли из Екб','из Мск?','из Мск-2','из МСКТ','из Москвы https://example.test/Екб',
] as $text) {
    rcheck('no automatic departure: '.$text, DepartureCityResolver::bestMatch($text, $geoRows), false);
}
foreach ([[], [['id'=>99,'name'=>'Москва']], [['id'=>'002','name'=>'Москва']],
    [['id'=>1,'name'=>'Москва'],['id'=>299,'name'=>'Москва']]] as $invalidRows) {
    rcheck('no unique active city for Мск', DepartureCityResolver::bestFieldMatch('Мск', $invalidRows), false);
    rcheck('no unique active origin for Мск', DepartureCityResolver::bestMatch('из Мск', $invalidRows), false);
}

rcheck('no conversation context for Мск', TravelNames::lookup('Мск'), null);
rcheck('field mode is explicit', TravelNames::lookup('Мск', true), ['kind'=>'city','catalog'=>'Москва','name'=>'Москва']);
rcheck('a scalar airport field retains the specific airfield', TravelNames::field('Аэропорт Шереметьево'),
    ['kind'=>'airport','iata'=>'SVO','catalog_candidates'=>['Москва']]);
rcheck('a transfer from an airport is not a departure', TravelNames::lookup('Трансфер из аэропорта Шереметьево'), null);
rcheck('airport constraint stays separate', TravelNames::lookup('из SVO'),
    ['kind'=>'airport','iata'=>'SVO','catalog_candidates'=>['Москва']]);
rcheck('origin preserves the actual airport spelling for exclusion', TravelNames::origin('Вылет из SVO в Турцию')['matched'] ?? null, 'SVO');
rcheck('a route can contain otherwise ambiguous codes', TravelNames::airportHints('SVO-LED'),
    ['SVO — Шереметьево (Москва)','LED — Пулково (Санкт-Петербург)']);
rcheck('a code next to the city is retained even without an airport marker', TravelNames::airportHints('Из Мск, ДМД'),
    ['DME — Домодедово (Москва)']);
rcheck('airport city is a read-only hint with its code',
    DepartureCityResolver::airportCity(TravelNames::lookup('из Шереметьево'), $geoRows),
    ['city'=>'Москва','city_id'=>1,'iata'=>'SVO']);
rcheck('airport cannot select an inactive city',
    DepartureCityResolver::airportCity(TravelNames::lookup('из SVO'), array_slice($geoRows, 1)), false);
rcheck('a shared airport stays ambiguous even with one active row',
    DepartureCityResolver::airportCity(TravelNames::lookup('из Бегишево'), $geoRows), false);
rcheck('airport outside local catalogue', TravelNames::lookup('из DXB'),
    ['kind'=>'airport','iata'=>'DXB','catalog_candidates'=>[]]);
rcheck('route hints keep both airports', TravelNames::airportHints('Из SVO в DXB, вылет из Шереметьево'),
    ['SVO — Шереметьево (Москва)','DXB — Дубай']);
rcheck('airport names in context', TravelNames::airportHints('Прилёт в аэропорт Сабиха Гёкчен'),
    ['SAW — Сабиха Гёкчен (Стамбул)']);
rcheck('distinctive international name in flight context', TravelNames::airportHints('Прилетаем в Хитроу'),
    ['LHR — Хитроу (Лондон)']);
rcheck('no airport inferred from a destination name', TravelNames::airportHints('В Дубай через Стамбул'), []);
rcheck('ambiguous name is for review only', TravelNames::lookup('из Владика'),
    ['kind'=>'review','options'=>['Владивосток','Владикавказ']]);
rcheck('nicknames need flight context', TravelNames::lookup('Вылет из Шарика'), ['kind'=>'review','options'=>['SVO']]);
foreach (['по МСК','МСК − 2','14:00 MSK','дедушка с внучкой','из домика к пляжу','из Нур Султана',
    'через Мск','до Москвы','прилёт в аэропорт Пулково','из Мск только SVO','из SVO/DME','из SVO, DME',
    'из Мск и Екб','из Мск через Стамбул','из Мск в 12 или в 13','из MСК','из Мск-2','из Мск?','из МСК +3',
    'из Мск '.str_repeat('а',2100), 'из Мск'.chr(255)] as $case=>$text) {
    rcheck('lookup abstains: '.$case, TravelNames::lookup($text,true), null);
}
foreach (['из МСК и обратно','из МСК через неделю','из МСК через 2 недели'] as $text) {
    rcheck('time interval is not a connection: '.$text, TravelNames::lookup($text)['catalog'] ?? null, 'Москва');
}
foreach (['Летим с внучкой','домик на пляже','Жук в номере','требуется полис ОМС','LED телевизор','из Нур Султана','из аэропорта Нур Султана',
    'рейс №SVO777','https://example.test/SVO','svo@example.test','SVO123','дом в Уфе'] as $text) {
    rcheck('no airport hint: '.$text, TravelNames::airportHints($text), []);
}

// Exercise the whole offline dictionary, including overlaps such as Уфа.
$names = json_decode(file_get_contents(__DIR__.'/../resources/travel_names.json'), true, 64, JSON_THROW_ON_ERROR);
$snapshot = json_decode(file_get_contents(__DIR__.'/../resources/regional_departure_rules.json'), true, 64, JSON_THROW_ON_ERROR);
rcheck('city keys match the reference snapshot', array_keys($names['cities']), $snapshot['active_catalog']['departure_names']);
rcheck('domestic, foreign, review and collision entries',
    [count(array_column($names['airports'], 'catalog_candidates')), count(array_column($names['airports'], 'iso')),
        count($names['review_only']), count($names['latin_collisions'])], [67,73,30,4]);
$failures = [];
foreach ($names['cities'] as $catalog=>$row) {
    foreach ([$catalog, $row['name'], $row['genitive'], ...($row['forms'] ?? [])] as $form) {
        if ((TravelNames::lookup($form, true)['catalog'] ?? null) !== $catalog
            || (TravelNames::lookup('Вылет из '.mb_strtolower($form).' в Египет')['catalog'] ?? null) !== $catalog) {
            $failures[] = $form;
        }
    }
}
foreach ($names['airports'] as $iata=>$row) {
    $expected = ['kind'=>'airport','iata'=>$iata,'catalog_candidates'=>$row['catalog_candidates'] ?? []];
    foreach (array_filter([$iata, $row['ru_code'] ?? null, ...($row['forms'] ?? [])]) as $form) {
        if (TravelNames::lookup('из аэропорта '.$form) !== $expected) $failures[] = $form;
    }
    if (!str_starts_with(TravelNames::airportHints($iata)[0] ?? '', $iata.' — '.$row['name'])) $failures[] = $iata;
}
foreach ($names['review_only'] as $form=>$options) {
    if (TravelNames::lookup('вылет из '.$form) !== ['kind'=>'review','options'=>$options]) $failures[] = $form;
}
foreach ($names['latin_collisions'] as $form=>$note) {
    if (TravelNames::lookup('вылет из '.$form) !== ['kind'=>'review','note'=>$note]) $failures[] = $form;
}
rcheck('all city, airport and review forms: '.implode(', ', $failures), $failures, []);

$compoundCases = [
    ['Самара с 12 декабря на 10 ночей', 'Самара', 5, 'Самара', 'с 12 декабря на 10 ночей'],
    ['Самара, на 10 ночей с 12.12.2026', 'Самара', 5, 'Самара', 'на 10 ночей с 12.12.2026'],
    ['Самара 10 ночей с 12 декабря', 'Самара', 5, 'Самара', '10 ночей с 12 декабря'],
    ['Самара 12 декабря 2026', 'Самара', 5, 'Самара', '12 декабря 2026'],
    ['Самара на 10-12 ночей', 'Самара', 5, 'Самара', 'на 10-12 ночей'],
    ['Самара на неделю', 'Самара', 5, 'Самара', 'на неделю'],
    ['Самара 2 взрослых и 1 ребёнок 5 лет, с 12 декабря на 10 ночей', 'Самара', 5, 'Самара', '2 взрослых и 1 ребёнок 5 лет, с 12 декабря на 10 ночей'],
    ['Самара 2 взрослых и 2 детей', 'Самара', 5, 'Самара', '2 взрослых и 2 детей'],
    ['Самара 1 ребёнок (5 лет) и 2 взрослых', 'Самара', 5, 'Самара', '1 ребёнок (5 лет) и 2 взрослых'],
    ['Самара 2 взрослых и 0 детей, с 12 декабря', 'Самара', 5, 'Самара', '2 взрослых и 0 детей, с 12 декабря'],
    ['Мин. Воды, с 12 декабря на 10 ночей', 'Минеральные Воды', 4, 'Минеральные Воды', 'с 12 декабря на 10 ночей'],
    ['Калининграда на 10 ночей', 'Калининград', 3, 'Калининграда', 'на 10 ночей'],
];
foreach ($compoundCases as [$text, $city, $id, $matched, $remaining]) {
    rcheck('compound departure keeps facts: '.$text,
        DepartureCityResolver::bestCompoundFieldMatch($text, $rows),
        ['city'=>$city, 'city_id'=>$id, 'matched'=>$matched, 'remaining_text'=>$remaining]);
}

foreach ([
    'Самара',
    'Самара с 12 декабря на 10 ночей?',
    'Самара с 12 декабря на 10 ночей？',
    'не Самара с 12 декабря на 10 ночей',
    'Самара не на 10 ночей',
    'Самара или Москва с 12 декабря',
    'Самара, Москва с 12 декабря',
    'Самара на 10 либо 12 ночей',
    'если Самара с 12 декабря',
    'Самара возможно с 12 декабря',
    'Самара на 10 ночей если получится',
    'в Самару с 12 декабря на 10 ночей',
    'прилёт в Самару с 12 декабря',
    'Самара прилёт 12 декабря',
    'Омск с 12 декабря на 10 ночей',
    'Мин Воды с 12 декабря',
    'Самара в Египет с 12 декабря',
    'Самара с 12 декабря, нужен песчаный пляж',
    'Самара с 12 декабря, расскажите об отеле',
    'Самара на 10 ночей и',
    'Самара на 10 ночей +',
    'Самара на 10 ночей + 2 взрослых',
    'Самара неделю',
    'Самара с 12.12.2027 10 ночей',
    'Самара 2 взр. на 10 ночей',
    'Самара 2взрослых на 10 ночей',
    'Самара 2 взрослых, на 10 ночей',
    'Самара,2 взрослых на 10 ночей',
    'Самара 7 взрослых на 10 ночей',
    'Самара вдвоём на 10 ночей',
    'Самара 1 ребёнок 5 и 8 лет',
    'Самара 2 детей 5 лет',
    'Самара 2 детей 5 и 8 лет',
    'Самара 0 детей 5 лет',
    'Самара 1 ребёнок 18 лет',
    'Самара 1 ребёнок 5лет',
    'Самара на 29 ночей',
    'Самара на 12-10 ночей',
    'Самара на 10 ночей, на 12 ночей',
    'Самара 2 взрослых, 3 взрослых',
    'Самара с 12 декабря с 15 декабря',
    'Самара из Москвы с 12 декабря',
] as $text) {
    rcheck('compound departure leaves non-fact or uncertain input: '.$text,
        DepartureCityResolver::bestCompoundFieldMatch($text, $rows), false);
}
rcheck('compound departure rejects ambiguous leading abbreviation',
    DepartureCityResolver::bestCompoundFieldMatch('Сан. Город с 12 декабря', [
        ['id'=>10,'name'=>'Санкт Город','name_genitive'=>'Санкт Города'],
        ['id'=>11,'name'=>'Санаторный Город','name_genitive'=>'Санаторного Города'],
    ]), false);
rcheck('compound departure does not match a city outside the active directory',
    DepartureCityResolver::bestCompoundFieldMatch('Самара с 12 декабря', array_slice($rows, 0, 4)), false);
rcheck('compound answer does not loosen the scalar city matcher',
    DepartureCityResolver::bestFieldMatch('Самара с 12 декабря на 10 ночей', $rows), false);
rcheck('compound answer is not stored without current-field permission',
    DepartureCityResolver::resolveAndStore(0, 'Самара с 12 декабря на 10 ночей'), false);
rcheck('explicitly disabled field answers do not select a leading city',
    DepartureCityResolver::resolveAndStore(0, 'Самара 2 взрослых', false), false);
rcheck('explicit departure marker takes precedence over a leading arrival city',
    DepartureCityResolver::bestMatch('Самара из Москвы с 12 декабря', $rows),
    ['city'=>'Москва','city_id'=>1,'matched'=>'Москвы']);

rcheck('rejected longer departure cannot beat the explicit replacement',
    DepartureCityResolver::bestMatch('не из санкт-петербурга, а из москвы', $rows),
    ['city'=>'Москва','city_id'=>1,'matched'=>'Москвы']);
rcheck('repeated positive occurrence of the same city remains valid',
    DepartureCityResolver::bestMatch('не из москвы, а из москвы', $rows),
    ['city'=>'Москва','city_id'=>1,'matched'=>'Москвы']);
rcheck('negated departure alone is not a selection',
    DepartureCityResolver::bestMatch('не из санкт-петербурга', $rows), false);
rcheck('availability question does not replace departure',
    DepartureCityResolver::bestMatch('а из москвы есть вылет?', $rows), false);
rcheck('two positive departure choices are not resolved by name length',
    DepartureCityResolver::bestMatch('из москвы или из санкт-петербурга', $rows), false);
rcheck('two positive cities without an alternative marker still need clarification',
    DepartureCityResolver::bestMatch('из москвы, из санкт-петербурга', $rows), false);
rcheck('hypothetical departure is not applied',
    DepartureCityResolver::bestMatch('если из москвы', $rows), false);

// Clarification is read-only and uses exactly the same active directory forms.
foreach (['Самара или Калининград', 'из Самары либо из Калининграда', 'САМАРА или Калининград.'] as $alternatives) {
    rcheck('two distinct complete departures can be clarified: '.$alternatives,
        array_column(DepartureCityResolver::bestFieldAlternatives($alternatives, $rows), 'city'),
        ['Самара','Калининград']);
    rcheck('clarification does not loosen scalar selection: '.$alternatives,
        DepartureCityResolver::bestFieldMatch($alternatives, $rows), false);
}
foreach ([
    'Самара', 'Самара или Самара', 'Самара или Самары',
    'Самара или Неизвестный', 'Самара или Калининград или Москва',
    'в Самару или Калининград', 'не Самара или Калининград',
    'если Самара или Калининград', 'Самара или Калининград?',
    'Самара или Калининград на 8 ночей', "Самара или\nКалининград",
] as $notAnAlternativeAnswer) {
    rcheck('clarification rejects non-confirmed whole departures: '.$notAnAlternativeAnswer,
        DepartureCityResolver::bestFieldAlternatives($notAnAlternativeAnswer, $rows), []);
}
rcheck('clarification cannot admit an inactive second departure',
    DepartureCityResolver::bestFieldAlternatives('Самара или Калининград',
        array_values(array_filter($rows, static fn(array $row): bool => $row['id'] !== 3))), []);
rcheck('ambiguous abbreviation cannot create a second departure',
    DepartureCityResolver::bestFieldAlternatives('Самара или Сан. Город', array_merge($rows, [
        ['id'=>10,'name'=>'Санкт Город','name_genitive'=>'Санкт Города'],
        ['id'=>11,'name'=>'Санаторный Город','name_genitive'=>'Санаторного Города'],
    ])), []);

$source = (string) file_get_contents(__DIR__ . '/../services/DepartureCityResolver.php');
rcheck('resolver has no Bitrix dependency', strpos($source, 'Bitrix') === false, true);
rcheck('resolver owns no HL block lookup', strpos($source, 'HighloadBlock') === false, true);
rcheck('resolver reads through directory repository', strpos($source, 'TravelDirectoryRepository::activeDepartures()') !== false, true);

$handlerSource = (string) file_get_contents(__DIR__ . '/../handlers/StateMessageHandler.php');
rcheck('city wizard reuses departure field resolver', strpos($handlerSource, 'DepartureCityResolver::resolveFieldValue($city)') !== false, true);

echo "\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed > 0 ? 1 : 0);
