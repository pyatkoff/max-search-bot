<?php
declare(strict_types=1);

// MAX2 receipts: #211/7027609527 (19), #1566/7031997542 (4), #1566/7049044623 (11).
// The URL pin preserves the original entry and all of its advertising parameters.
const ANYTOUR_MAIN_MAX = [
    'max_132' => '2482a1cfe5be0020739ff0380bf7f0d249097a170daed7589f8928065703bd5a',
    'max_174' => '22abc8977417fc002a01c8932f54387e7b6a81fd8eddf75fc7ef9e3f3e4c44a4',
    'max_218' => 'a5d844b3df3e923d746428c4d31b183219bd018d6610a911e675124e3bc2622f',
    'max_240' => 'ffadd267f62cd53b650083e90580c40a436fa0d7c5f513e512de2636d3c4037e',
    'max_245' => 'ac420bd48776149729b64a493886283fbd786641a0ad9a49b6f8491d145e00ee',
    'max_253' => 'ea47f0ec9800bf4e9dcc563efa405f4c0233b380431b0b35e468f6edc36f1365',
    'max_260' => 'd579427e2832abc12c9e2426f1dcdef5384cbcee8ca7c2ebefe16400ad1e98d4',
    'max_325' => '8868187b3a480935b2976632f166e51001f161cd6cf894aa94edf245717db64f',
    'max_341' => 'c584f3257bf1cf22f5b34f28faeac2758bd444b736107ccaf7a814a1e017d135',
    'max_415' => 'a2c718776753c3c6780eceb28e73deed367ddf33271485256e6bacd58cc25d97',
    'max_418' => 'f1e1d704ba7a97032c82bdcb6992545aa7c4b040a42124418565ce575009adcc',
    'max_469' => '219f70405ac82399e1a1fdcc9304e88e4ce1624ed58513dfd630469e73f75335',
    'max_547' => '8bb15ab914d4d1849e33e694836c3d8bf18c694c63c6384906fd1b2552e87dd1',
    'max_1042' => '89ab7b1355fd011a3e1c246cfb0b636ac337915897d54f0fc7b4d8d8466b1bfa',
    'max_1344' => '16e557578a0856cbe6ff962085aea60e5cfd4838f055395eef5933a309126210',
    'max_1422' => 'f2a73205d3655a4a2fac6f97c0695023d5e00d0abd0d8e0a25c1fd4d4f5b63f7',
    'max_2493' => '75f5f1bd866556ab5f5db7458fe5e519c10ce418c014b3cbf890b43dbecaafae',
    'max_3452' => 'c4be9a348e60688e0e284dde4c9a7b5e66b3c9887d84c8855331ad81d9ce32cf',
    'max_4079' => '404d4966fc58dc53df86ef8f58c2c0b7dda5b9618c90f4cbc50f25f24af317b0',
    'max_4181' => 'fc98e41d68208989689c2c3701ddb0e5e1559a1d7aacd5fa1b64b069b04ffdc2',
    'max_12107' => '016dd6af2f55c2bc9833970664521d8861fec0062150c22df1b5ad231789ad84',
    'max_12111' => 'd092001f7ff04607f8713ef57e8d394ba468268213fcd107abec65f585ac07cb',
    'max_12125' => '0061a241d7e2138a8aae09f6879f42e4b3e5f54e17e4d0af070b4e4af22ed095',
    'max_28581' => '688af2e0033e674f6757ae60776905a4c5301bae303aedcf8e6d507f32f65b12',
    'max_37668' => '4e7e255c172494a81b4eb505c77e2b7c436e14983931ae2103ce7f0192de758a',
    'max_43676' => '4e98b87024ef36a7308bf490df141efa5dda3fa905bff77a085b28dcec6464b7',
    'max_50869' => '2956762dec83f32176b85326e17933dba26354a84aa4d8495dd930017704fc5a',
    'max_64895' => '33ea6645365f74222728b0ae1483e1397d7af69cd2a38d5d0392e7eadf1becd6',
    'max_70048' => 'c7598e2ee23a6ccc17cbadb4115928a903f0bcf61f7f90f78a79f6cbed663bfb',
    'max_73974' => '46b7c5da086d29d333d8373f564d2698a09a2fbccee263cf5ba6b9fc6bb25c1f',
    'max_74503' => 'c3374c8c062350744ea9c86cf68df618417da092ddd68f58068fb9d92993ea4f',
    'max_82606' => '5013f8f9ce13c4c73d48a2c9f318e14d082fbf336bdb854fd5dab2455c2d7d29',
    'max_99713' => '0967da5d23c0af529c68034420d3898bba876f48487dda4f0dcd94958344f7fb',
    'max_132016' => 'dcf691c7b5fd5bede3e961b9834267cb506162d04706934e77f632373e6306f8',
];
// The reviewed big-post assignments in hotel-posts-telegram-main19.php.
// The two conditional routes with last-confirmed small-post targets are excluded.
const ANYTOUR_MAIN_TELEGRAM = [
    'tg_106' => ['468', '928'],
    'tg_109' => ['82', '819'],
    'tg_114' => ['469', '948'],
    'tg_125' => ['77', '852'],
    'tg_132' => ['78', '17'],
    'tg_133' => ['735', '867'],
    'tg_139' => ['140', '905'],
    'tg_140' => ['209', '949'],
    'tg_150' => ['71', '1034'],
    'tg_174' => ['67', '1792'],
    'tg_195' => ['617', '952'],
    'tg_206' => ['622', '963'],
    'tg_218' => ['673', '579'],
    'tg_231' => ['598', '969'],
    'tg_232' => ['55', '831'],
    'tg_236' => ['1110', '1074'],
    'tg_237' => ['46', '1021'],
    'tg_240' => ['22', '501'],
    'tg_246' => ['106', '970'],
    'tg_247' => ['206', '889'],
    'tg_260' => ['118', '192'],
    'tg_262' => ['50', '1080'],
    'tg_263' => ['90', '999'],
    'tg_266' => ['757', '1003'],
    'tg_272' => ['117', '894'],
    'tg_280' => ['59', '292'],
    'tg_287' => ['95', '964'],
    'tg_288' => ['471', '1128'],
    'tg_293' => ['83', '249'],
    'tg_302' => ['222', '972'],
    'tg_325' => ['599', '208'],
    'tg_352' => ['346', '540'],
    'tg_358' => ['65', '328'],
    'tg_371' => ['80', '1037'],
    'tg_393' => ['85', '1083'],
    'tg_408' => ['120', '997'],
    'tg_415' => ['472', '1754'],
    'tg_416' => ['42', '1051'],
    'tg_418' => ['566', '300'],
    'tg_435' => ['96', '906'],
    'tg_441' => ['121', '1001'],
    'tg_454' => ['62', '956'],
    'tg_456' => ['60', '476'],
    'tg_465' => ['116', '1052'],
    'tg_466' => ['473', '925'],
    'tg_469' => ['12', '19'],
    'tg_483' => ['575', '603'],
    'tg_497' => ['597', '1057'],
    'tg_513' => ['217', '908'],
    'tg_599' => ['839', '995'],
    'tg_632' => ['928', '955'],
    'tg_706' => ['853', '355'],
    'tg_713' => ['297', '731'],
    'tg_768' => ['855', '516'],
    'tg_932' => ['574', '1059'],
    'tg_948' => ['582', '1087'],
    'tg_954' => ['393', '1055'],
    'tg_955' => ['392', '1095'],
    'tg_961' => ['348', '971'],
    'tg_964' => ['259', '1110'],
    'tg_975' => ['254', '1131'],
    'tg_996' => ['325', '1063'],
    'tg_1013' => ['591', '920'],
    'tg_1014' => ['345', '1604'],
    'tg_1015' => ['368', '1526'],
    'tg_1026' => ['263', '676'],
    'tg_1032' => ['387', '1069'],
    'tg_1033' => ['212', '698'],
    'tg_1035' => ['185', '610'],
    'tg_1055' => ['419', '1090'],
    'tg_1067' => ['273', '1066'],
    'tg_1074' => ['189', '232'],
    'tg_1096' => ['302', '743'],
    'tg_1100' => ['173', '1072'],
    'tg_1105' => ['349', '1018'],
    'tg_1142' => ['343', '1081'],
    'tg_1143' => ['235', '738'],
    'tg_1149' => ['741', '890'],
    'tg_1151' => ['152', '1102'],
    'tg_1196' => ['440', '860'],
    'tg_1221' => ['238', '1078'],
    'tg_1246' => ['351', '885'],
    'tg_1257' => ['251', '865'],
    'tg_1258' => ['280', '418'],
    'tg_1260' => ['548', '288'],
    'tg_1273' => ['355', '1098'],
    'tg_1334' => ['169', '664'],
    'tg_1336' => ['453', '1032'],
    'tg_1344' => ['411', '82'],
    'tg_1354' => ['197', '453'],
    'tg_1362' => ['191', '950'],
    'tg_1402' => ['312', '1085'],
    'tg_1420' => ['540', '769'],
    'tg_1421' => ['552', '1076'],
    'tg_1429' => ['285', '1125'],
    'tg_1433' => ['350', '1314'],
    'tg_1439' => ['300', '954'],
    'tg_1451' => ['151', '702'],
    'tg_1456' => ['362', '919'],
    'tg_1569' => ['571', '674'],
    'tg_1649' => ['369', '882'],
    'tg_1702' => ['515', '953'],
    'tg_1716' => ['371', '1250'],
    'tg_1959' => ['470', '526'],
    'tg_1960' => ['203', '578'],
    'tg_1963' => ['64', '587'],
    'tg_1972' => ['391', '316'],
    'tg_2470' => ['658', '914'],
    'tg_2490' => ['685', '912'],
    'tg_2493' => ['661', '196'],
    'tg_2522' => ['1049', '1120'],
    'tg_2588' => ['689', '346'],
    'tg_2651' => ['424', '605'],
    'tg_2673' => ['425', '1534'],
    'tg_2794' => ['1056', '768'],
    'tg_3415' => ['258', '755'],
    'tg_3452' => ['220', '1148'],
    'tg_4060' => ['289', '916'],
    'tg_4091' => ['264', '1092'],
    'tg_4181' => ['555', '204'],
    'tg_4270' => ['857', '911'],
    'tg_8020' => ['899', '839'],
    'tg_8094' => ['905', '567'],
    'tg_11791' => ['1047', '560'],
    'tg_12107' => ['556', '809'],
    'tg_12111' => ['24', '23'],
    'tg_12112' => ['43', '1046'],
    'tg_12119' => ['52', '1039'],
    'tg_13872' => ['57', '842'],
    'tg_13873' => ['58', '774'],
    'tg_14140' => ['593', '909'],
    'tg_15693' => ['532', '224'],
    'tg_17595' => ['455', '862'],
    'tg_21475' => ['63', '445'],
    'tg_21695' => ['166', '727'],
    'tg_24909' => ['188', '372'],
    'tg_26044' => ['53', '1528'],
    'tg_26844' => ['1048', '799'],
    'tg_28326' => ['347', '967'],
    'tg_28448' => ['370', '1434'],
    'tg_28460' => ['743', '1570'],
    'tg_28512' => ['353', '1461'],
    'tg_28581' => ['326', '270'],
    'tg_32322' => ['682', '1603'],
    'tg_32575' => ['47', '596'],
    'tg_37668' => ['66', '402'],
    'tg_42647' => ['718', '957'],
    'tg_43676' => ['642', '414'],
    'tg_43689' => ['878', '884'],
    'tg_47025' => ['271', '901'],
    'tg_51238' => ['514', '431'],
    'tg_54605' => ['431', '892'],
    'tg_55828' => ['268', '1121'],
    'tg_56092' => ['99', '915'],
    'tg_57028' => ['76', '626'],
    'tg_59114' => ['619', '917'],
    'tg_63191' => ['674', '918'],
    'tg_63833' => ['422', '1093'],
    'tg_64895' => ['49', '993'],
    'tg_64914' => ['426', '938'],
    'tg_64918' => ['1046', '1020'],
    'tg_65877' => ['227', '646'],
    'tg_66150' => ['54', '1736'],
    'tg_70030' => ['517', '982'],
    'tg_70048' => ['523', '37'],
    'tg_73055' => ['510', '927'],
    'tg_73082' => ['1025', '588'],
    'tg_73974' => ['207', '455'],
    'tg_74503' => ['146', '474'],
    'tg_75100' => ['726', '1380'],
    'tg_77914' => ['45', '924'],
    'tg_78905' => ['354', '1510'],
    'tg_79071' => ['234', '846'],
    'tg_82106' => ['754', '983'],
    'tg_82606' => ['248', '48'],
    'tg_85417' => ['638', '737'],
    'tg_88750' => ['356', '926'],
    'tg_91404' => ['476', '913'],
    'tg_99713' => ['641', '483'],
    'tg_107938' => ['224', '783'],
    'tg_108146' => ['190', '937'],
    'tg_112914' => ['48', '876'],
];
const ANYTOUR_MAIN_XML_LIMIT = 4000000;

function anytourMainFeedHasFreshPrice(DOMElement $offer, DateTimeImmutable $now): bool
{
    $price = $offer->getElementsByTagName('price')->item(0)?->textContent ?? '';
    $picture = $offer->getElementsByTagName('picture')->item(0)?->textContent ?? '';
    if (preg_match('/\A[1-9][0-9]*(?:\.[0-9]{1,2})?\z/D', $price) !== 1
        || !str_starts_with($picture, 'https://') || filter_var($picture, FILTER_VALIDATE_URL) === false
    ) {
        return false;
    }

    $description = $offer->getElementsByTagName('description')->item(0)?->textContent ?? '';
    if (preg_match('/Цена найдена мониторингом\s+(\d{2}\.\d{2}\.\d{4}),\s*(\d{2}:\d{2})\s+МСК/u',
        $description, $match) !== 1
    ) {
        return false;
    }
    $stamp = $match[1].' '.$match[2];
    $observed = DateTimeImmutable::createFromFormat('!d.m.Y H:i', $stamp, new DateTimeZone('Europe/Moscow'));
    if ($observed === false || $observed->format('d.m.Y H:i') !== $stamp) {
        return false;
    }
    $age = $now->getTimestamp() - $observed->getTimestamp();
    return $age >= 0 && $age < 36 * 3600;
}

function anytourMainFeedProject(string $source, string $platform, DateTimeImmutable $now): string
{
    $admission = match ($platform) {
        'max' => ANYTOUR_MAIN_MAX,
        'telegram' => ANYTOUR_MAIN_TELEGRAM,
        default => throw new InvalidArgumentException('Unsupported feed platform'),
    };
    $prefix = $platform === 'max' ? 'max' : 'tg';
    if ($source === '' || strlen($source) > ANYTOUR_MAIN_XML_LIMIT
        || preg_match('/<!\s*(?:DOCTYPE|ENTITY)\b/i', $source)
    ) {
        throw new RuntimeException('Invalid feed input');
    }

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    try {
        if (!$document->loadXML($source, LIBXML_NONET) || $document->doctype !== null) {
            throw new RuntimeException('Invalid feed XML');
        }
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }

    $xpath = new DOMXPath($document);
    $containers = $xpath->query('/yml_catalog/shop/offers');
    $offers = $xpath->query('/yml_catalog/shop/offers/offer');
    if ($containers->length !== 1 || $offers->length < 1
        || $offers->length !== $document->getElementsByTagName('offer')->length
    ) {
        throw new RuntimeException('Invalid feed structure');
    }

    $seen = [];
    foreach (iterator_to_array($offers) as $offer) {
        $id = $offer->getAttribute('id');
        $urlNodes = $xpath->query('./url', $offer);
        if (preg_match('/\A'.$prefix.'_[1-9][0-9]{0,11}\z/D', $id) !== 1 || isset($seen[$id]) || $urlNodes->length !== 1) {
            throw new RuntimeException('Invalid offer identity');
        }
        $seen[$id] = true;
        $url = $urlNodes->item(0);
        if (!isset($admission[$id]) || !anytourMainFeedHasFreshPrice($offer, $now)) {
            $offer->parentNode->removeChild($offer);
            continue;
        }
        if ($platform === 'max') {
            if (!hash_equals($admission[$id], hash('sha256', $url->textContent))) {
                $offer->parentNode->removeChild($offer);
            }
            continue;
        }
        [$smallMid, $bigMid] = $admission[$id];
        if (!in_array($url->textContent, ['https://t.me/any_toour/'.$smallMid, 'https://t.me/anytour/'.$bigMid], true)) {
            $offer->parentNode->removeChild($offer);
            continue;
        }
        // Use the existing tracked Mini App link. The verified resolver selects the big post.
        $url->nodeValue = 'https://t.me/Any_tour_bot?startapp={yclid}_'.$id;
    }
    $result = $document->saveXML();
    if ($result === false) {
        throw new RuntimeException('Cannot serialize feed');
    }
    return $result;
}

if (PHP_SAPI === 'cli') {
    return;
}

$method = $_SERVER['REQUEST_METHOD'] ?? '';
if (!in_array($method, ['GET', 'HEAD'], true)) {
    header('Allow: GET, HEAD');
    http_response_code(405);
    return;
}
$platform = $_GET['platform'] ?? null;
if (!in_array($platform, ['max', 'telegram'], true)) {
    http_response_code(404);
    return;
}

try {
    $source = @file_get_contents(__DIR__.'/feed/hotel-posts-'.$platform.'.xml', false, null, 0,
        ANYTOUR_MAIN_XML_LIMIT + 1);
    if ($source === false) {
        throw new RuntimeException('Feed source unavailable');
    }
    $xml = anytourMainFeedProject($source, $platform, new DateTimeImmutable());
} catch (Throwable $error) {
    error_log('AnyTour main-channel feed: '.$error::class.' '.$error->getMessage());
    http_response_code(503);
    header('Cache-Control: no-store');
    return;
}
header('Content-Type: application/xml; charset=UTF-8');
header('Cache-Control: public, max-age=60');
header('X-Content-Type-Options: nosniff');
if ($method === 'GET') {
    echo $xml;
}
