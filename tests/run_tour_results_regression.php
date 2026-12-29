<?php

declare(strict_types=1);

require_once __DIR__ . '/../services/ProjectConfig.php';
require_once __DIR__ . '/../services/TourResultsService.php';
require_once __DIR__ . '/../services/ChannelOfferService.php';

$passed = 0;
$failed = 0;
function trCheck(string $name, $actual, $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { echo "PASS  {$name}\n"; $passed++; return; }
    echo "FAIL  {$name}\n";
    echo '      expected: '.json_encode($expected, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
    echo '      actual:   '.json_encode($actual, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
    $failed++;
}

if (!class_exists('MaxSearchApi')) {
    class MaxSearchApi {
        public static array $saved=[65=>1,66=>4,67=>3,68=>2,69=>'5, 8',70=>4,71=>7,72=>'9-11',73=>'15.09.2026'];
        public static function getSavedData($chatId): array { return self::$saved; }
        public static $statusStart=64,$statusCityChoose=65,$statusContryChoose=66,$statusAdults=67,$statusChild=68,$statusAge=69,$statusStars=70,$statusMeal=71,$statusNights=72,$statusDate=73,$statusCheck=74,$statusPhone=75,$statusAi=76;
        public static string $lastClaimDate='15.09.2026';
        public static int $claims=0,$deletes=0,$links=0;
        public static array $events=[],$statuses=[];
        public static function setStatus($chatId,$status){self::$statuses[]=$status;}
        public static function deletePrevMessage($chatId){self::$deletes++;}
        public static function funnelLog($chatId,$event){self::$events[]=$event;}
        public static function linkSentYclid($chatId){self::$links++;}
        public static function saveClaim($chatId, $savedData): string { self::$claims++; return 'https://legacy.test/search/abc/?yclid=777'; }
        public static function getLastClaimForChat($chatId): array {
            return ['UF_CITY'=>1,'UF_COUNTRY'=>4,'UF_ADULTS'=>3,'UF_CHILD'=>2,'UF_AGE'=>'5, 8','UF_STARS'=>4,'UF_MEAL'=>7,'UF_NIGHTS'=>'9-11','UF_DATE_DEPART'=>self::$lastClaimDate,'UF_CODE'=>'abc'];
        }
        public static function getLatestYclid($chatId): string { return '777'; }
    }
}

ProjectConfig::resetForTests(['id'=>'test','search'=>['base_domain'=>'https://public-search.test','search_path'=>'/poisk-turov/','tracking_base_domain'=>'https://tracker.test','open_tours_path'=>'/track/tours.php']]);
$model = TourResultsService::build(-123, 'Pavel');
$canonical = 'https://public-search.test/poisk-turov/?from=1&country=4&dateFrom=2026-09-15&dateTo=2026-09-15&daysFrom=9&daysTill=11&count_people=3&child_count=2&child_age%5B%5D=5&child_age%5B%5D=8&stars=4&food=7&yclid=777';
trCheck('claim url canonicalized with full collected search fields',$model['claim_url'],$canonical);
trCheck('site button label',$model['buttons'][0][0]['text'],'🔥 Посмотреть на сайте');
trCheck('manager button label',$model['buttons'][1][0]['text'],'👩‍💼 Подобрать тур с менеджером');
trCheck('manager callback',$model['buttons'][1][0]['callback_data'],'manager_after_tours');
trCheck('edit callback',$model['buttons'][2][0]['callback_data'],'edit_params');
trCheck('final results do not duplicate channel offer',count($model['buttons']),3);
trCheck('tour button opens canonical target directly',$model['buttons'][0][0]['url'],$canonical);
trCheck('tour button preserves YCLID on direct target',parse_url($model['buttons'][0][0]['url'],PHP_URL_QUERY),'from=1&country=4&dateFrom=2026-09-15&dateTo=2026-09-15&daysFrom=9&daysTill=11&count_people=3&child_count=2&child_age%5B%5D=5&child_age%5B%5D=8&stars=4&food=7&yclid=777');
trCheck('tour button bypasses open_tours redirect',str_contains($model['buttons'][0][0]['url'],'open_tours.php'),false);
$expectedMessage = "🔥 <b>Поиск туров готов</b>\n\n"
    . "На сайте автоматически подставятся город вылета, направление, дата, ночи и количество взрослых. "
    . "Если едут дети, проверьте их количество и возраст; категорию отеля, питание и бюджет тоже при необходимости проверьте в форме. Эти условия сохранены для менеджера.\n\n"
    . "Можно посмотреть варианты самостоятельно или продолжить подбор с менеджером.";
trCheck('final message wording is truthful about receiver hydration',$model['text'],$expectedMessage);
trCheck('final message does not claim already matching tours',str_contains($model['text'],'Подходящие туры готовы'),false);
trCheck('final message names proven auto-filled base fields',str_contains($model['text'],'город вылета, направление, дата, ночи и количество взрослых'),true);
trCheck('final message keeps unproven filters explicit',str_contains($model['text'],'дети')&&str_contains($model['text'],'категорию отеля')&&str_contains($model['text'],'питание')&&str_contains($model['text'],'бюджет'),true);
$legacySource = (string)file_get_contents(__DIR__ . '/../maxsearchbaseclass.php');
trCheck('legacy tour button also bypasses open_tours redirect',str_contains($legacySource,"['text'=>'🔥 Открыть туры на сайте','url'=>'https://app.anytoour.ru/open_tours.php"),false);
trCheck('legacy tour button uses generated canonical target',str_contains($legacySource,"['text'=>'🔥 Открыть туры на сайте','url'=>\$link]"),true);

ProjectConfig::resetForTests(['messenger'=>['channel_offer'=>[
    'telegram_url'=>'https://t.me/Any_tour_bot?startapp={yclid}',
    'max_url'=>'https://max.ru/id9704048781_2_bot?startapp={yclid}_region_{region_id}',
]]]);
$unknown=ChannelOfferService::model(['yclid'=>'123456','region_id'=>'7','entry_channel'=>'']);
trCheck('website model with unknown source sees both channels',count($unknown['buttons']),2);
trCheck('MAX offer preserves yclid and region',$unknown['buttons'][0][0]['url'],'https://max.ru/id9704048781_2_bot?startapp=123456_region_7');
trCheck('Telegram offer preserves yclid',$unknown['buttons'][1][0]['url'],'https://t.me/Any_tour_bot?startapp=123456');
$maxTransport=ChannelOfferService::model(['yclid'=>'123456','region_id'=>'7','entry_channel'=>'max_paid_yandex']);
trCheck('MAX attribution tag does not hide website choices',count($maxTransport['buttons']),2);
$tgTransport=ChannelOfferService::model(['yclid'=>'123456','region_id'=>'7','entry_channel'=>'telegram_paid_yandex']);
trCheck('Telegram attribution tag does not hide website choices',count($tgTransport['buttons']),2);
$suppressed=ChannelOfferService::model(['yclid'=>'123456','region_id'=>'7','entry_channel'=>'max_anytour_msk'],'',true);
trCheck('explicit source policy suppresses all channel buttons',count($suppressed['buttons']),0);
trCheck('suppressed model records source key',$suppressed['source_key'],'max_anytour_msk');
trCheck('suppressed model records policy',$suppressed['suppressed'],true);
trCheck('offer copy',$unknown['text'],'А пока можете подписаться на наш канал — там публикуем горящие туры и интересные снижения цен 🔥');

ProjectConfig::resetForTests(['search'=>['base_domain'=>'https://public-search.test','search_path'=>'/poisk-turov/']]);
$savedMap = [
    'city'=>10,'country'=>11,'date'=>12,'nights'=>13,'adults'=>14,'children'=>15,'child_ages'=>16,'stars'=>17,'meal'=>18,
];
$savedUrl = ProjectConfig::searchUrlFromSavedData([10=>2,11=>8,12=>'2026-10-03',13=>'7-9',14=>2,15=>1,16=>'6',17=>5,18=>3],$savedMap, 'yclid-test');
trCheck('saved dialogue data preserves full supported search context',$savedUrl,'https://public-search.test/poisk-turov/?from=2&country=8&dateFrom=2026-10-03&dateTo=2026-10-03&daysFrom=7&daysTill=9&count_people=2&child_count=1&child_age%5B%5D=6&stars=5&food=3&yclid=yclid-test');
$staleAgesUrl = ProjectConfig::searchUrlFromSavedData([10=>2,11=>8,12=>'2026-10-03',13=>'7-9',14=>2,15=>1,16=>'6, 9',17=>5,18=>3],$savedMap, 'yclid-test');
trCheck('search handoff does not guess which stale child age remains after count correction',$staleAgesUrl,'https://public-search.test/poisk-turov/?from=2&country=8&dateFrom=2026-10-03&dateTo=2026-10-03&daysFrom=7&daysTill=9&count_people=2&child_count=1&stars=5&food=3&yclid=yclid-test');
$anyMealSavedUrl = ProjectConfig::searchUrlFromSavedData([10=>2,11=>8,12=>'2026-10-03',13=>'7',14=>2,15=>0,17=>4,18=>999],$savedMap, 'yclid-test');
trCheck('saved any-meal choice does not become a website meal filter',$anyMealSavedUrl,'https://public-search.test/poisk-turov/?from=2&country=8&dateFrom=2026-10-03&dateTo=2026-10-03&daysFrom=7&daysTill=7&count_people=2&stars=4&yclid=yclid-test');
$anyMealClaimUrl = ProjectConfig::searchUrlFromClaim(['UF_CITY'=>2,'UF_COUNTRY'=>8,'UF_DATE_DEPART'=>'2026-10-03','UF_NIGHTS'=>'7','UF_ADULTS'=>2,'UF_STARS'=>4,'UF_MEAL'=>999], 'yclid-test');
trCheck('claim any-meal choice does not become a website meal filter',$anyMealClaimUrl,'https://public-search.test/poisk-turov/?from=2&country=8&dateFrom=2026-10-03&dateTo=2026-10-03&daysFrom=7&daysTill=7&count_people=2&stars=4&yclid=yclid-test');

// Channel choice belongs to the website consultant, not messenger delivery.
// All cases intentionally retain the same project configuration (provider=max).
require_once __DIR__ . '/../integrations/WebsiteMessengerAdapter.php';
ProjectConfig::resetForTests(null);
$nativeMessages = [];
$maxMessenger = new MaxMessengerAdapter(null, static function ($chatId, $text, $buttons) use (&$nativeMessages): bool {
    $nativeMessages[] = ['text'=>$text,'buttons'=>$buttons]; return true;
}, 'ai', null, false);
$telegramMessenger = new TelegramMessengerAdapter(static function ($method, $payload) use (&$nativeMessages): bool {
    $nativeMessages[] = ['method'=>$method,'payload'=>$payload]; return true;
}, 'ai', false);
foreach (['max'=>$maxMessenger,'telegram'=>$telegramMessenger] as $transport => $adapter) {
    $nativeMessages = [];
    IntegrationRegistry::useMessenger($adapter);
    trCheck($transport . ' does not allow repeat promotion',ChannelOfferService::allowsRepeatOffer(),false);
    trCheck($transport . ' promotion skip succeeds',ChannelOfferService::sendOffer(-123),true);
    trCheck($transport . ' sends no repeat channel message',count($nativeMessages),0);
    ChannelOfferService::runBeforeResults(-123,5);
    trCheck($transport . ' keeps only preparation message',count($nativeMessages),1);
}
$websiteMessenger = new WebsiteMessengerAdapter('ai',false);
IntegrationRegistry::useMessenger($websiteMessenger);
trCheck('website transport allows channel choice',ChannelOfferService::allowsRepeatOffer(),true);
trCheck('website offer is delivered',ChannelOfferService::sendOffer(-123),true);
$websiteOffer = $websiteMessenger->drain();
trCheck('website receives one channel invitation',count($websiteOffer),1);
trCheck('website retains both channel choices',array_column(array_merge(...$websiteOffer[0]['buttons']),'text'),['Подписаться в MAX','Подписаться в Telegram']);
IntegrationRegistry::resetForTests();

// Production application origin must not replace the customer search website.
define('MAX_SEARCH_PUBLIC_BASE_URL', 'https://app.anytoour.ru/');
define('MAX_SEARCH_TRACKING_BASE_URL', 'https://app.anytoour.ru/');
ProjectConfig::resetForTests(null);
$productionClaim = ['UF_CITY'=>1,'UF_COUNTRY'=>4,'UF_DATE_DEPART'=>'05.10.2026','UF_NIGHTS'=>'7','UF_ADULTS'=>2,'UF_STARS'=>4,'UF_MEAL'=>7];
$expectedProductionUrl = 'https://anytoour.ru/poisk-turov/?from=1&country=4&dateFrom=2026-10-05&dateTo=2026-10-05&daysFrom=7&daysTill=7&count_people=2&stars=4&food=7&yclid=7654321';
trCheck('production application base remains independent',ProjectConfig::baseDomain(),'https://app.anytoour.ru');
trCheck('production tracking base remains independent',ProjectConfig::trackingBaseDomain(),'https://app.anytoour.ru');
trCheck('owner reported claim uses exact website destination',ProjectConfig::searchUrlFromClaim($productionClaim,'7654321'),$expectedProductionUrl);
trCheck('claim fallback also uses website destination',ProjectConfig::claimUrl('abc','7654321'),'https://anytoour.ru/poisk-turov/?claim=abc&yclid=7654321');
$productionModel = TourResultsService::build(-123);
$expectedModelUrl = str_replace('https://public-search.test','https://anytoour.ru',$canonical);
trCheck('result button ignores application origin override',$productionModel['buttons'][0][0]['url'],$expectedModelUrl);
require_once __DIR__ . '/../services/MaxTransport.php';
$wireButtons = MaxTransport::convertButtons($productionModel['buttons']);
$wire = json_decode(json_encode($wireButtons,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),true);
trCheck('MAX wire button retains website origin and all parameters',$wire[0][0]['url'],$expectedModelUrl);

// Exercise the actual canonical API methods without loading production config.
// Extract whole adjacent methods verbatim; no copy of their readiness logic.
require_once __DIR__ . '/../services/AiSearchContextService.php';
require_once __DIR__ . '/../services/PendingMonthStore.php';
require_once __DIR__ . '/../services/SourceHandlingService.php';
require_once __DIR__ . '/../services/DialogueView.php';
$apiSource = (string)file_get_contents(__DIR__ . '/../maxsearchclass.php');
function trMethods(string $source, string $first, string $next): string {
    $start = strpos($source, $first);
    $end = $start === false ? false : strpos($source, $next, $start);
    if ($start === false || $end === false) throw new RuntimeException('Canonical API method boundary changed');
    return substr($source, $start, $end - $start);
}
$methods = trMethods($apiSource, 'private static function statusMap()', 'public static function showStart(')
    . trMethods($apiSource, 'public static function showToursChoice(', 'public static function showChannelOffer(')
    . trMethods($apiSource, 'public static function getAiMissingFields(', 'public static function applyAiParameters(');
eval('class CurrentSearchApiProbe extends MaxSearchApi { ' . $methods . '}');
$ready = [65=>1,66=>4,67=>2,68=>0,72=>'7',73=>date('d.m.Y', strtotime('+1 day'))];
$messages = [];
$captureReadiness = static function ($chatId, $text, array $buttons = []) use (&$messages): bool {
    $messages[] = ['text'=>$text,'buttons'=>$buttons]; return true;
};
$readinessMessenger = new MaxMessengerAdapter($captureReadiness, $captureReadiness, 'ai', null, false);
IntegrationRegistry::useMessenger($readinessMessenger);
foreach ([
    'empty'=>[],
    'missing_country'=>array_diff_key($ready,[66=>true]),
    'past'=>array_replace($ready,[73=>date('d.m.Y',strtotime('-1 day'))]),
    'invalid'=>array_replace($ready,[73=>'31.02.2030']),
    'unanswered_children'=>array_replace($ready,[68=>null]),
    'missing_child_age'=>array_replace($ready,[68=>1]),
    'date_clarification'=>$ready,
] as $label=>$needs) {
    PendingMonthStore::clear(-930001);
    if ($label === 'date_clarification') PendingMonthStore::set(-930001, 7, 2030, true);
    foreach (['showToursChoice','showFinishButtons'] as $method) {
        CurrentSearchApiProbe::$saved=$needs;
        $messages=[];
        $claimsBefore=MaxSearchApi::$claims;
        $linksBefore=MaxSearchApi::$links;
        $deletesBefore=MaxSearchApi::$deletes;
        $eventsBefore=MaxSearchApi::$events;
        trCheck($label.' '.$method.' cannot open a search',CurrentSearchApiProbe::$method(-930001),'');
        trCheck($label.' '.$method.' creates no claim',MaxSearchApi::$claims,$claimsBefore);
        trCheck($label.' '.$method.' records no link',MaxSearchApi::$links,$linksBefore);
        trCheck($label.' '.$method.' preserves previous message',MaxSearchApi::$deletes,$deletesBefore);
        trCheck($label.' '.$method.' emits no search event',MaxSearchApi::$events,$eventsBefore);
        trCheck($label.' '.$method.' asks only one missing need',count($messages),1);
        trCheck($label.' '.$method.' emits no search buttons',$messages[0]['buttons']??[],[]);
    }
}
PendingMonthStore::clear(-930001);
CurrentSearchApiProbe::$saved=$ready;
$claimsBefore=MaxSearchApi::$claims;
$linksBefore=MaxSearchApi::$links;
$readyDate=DateTimeImmutable::createFromFormat('!d.m.Y',$ready[73])->format('Y-m-d');
$readyUrl=ProjectConfig::searchUrl(['from'=>1,'country'=>4,'dateFrom'=>$readyDate,'dateTo'=>$readyDate,
    'daysFrom'=>7,'daysTill'=>7,'count_people'=>2,'yclid'=>'777']);
trCheck('complete current search keeps canonical target',CurrentSearchApiProbe::showToursChoice(-930001),$readyUrl);
trCheck('complete current search creates one claim',MaxSearchApi::$claims,$claimsBefore+1);
trCheck('complete current search records delivered link once',MaxSearchApi::$links,$linksBefore+1);

// The simulated save returns a link but deliberately leaves a previous claim
// on the 5th. Neither "4 or 6 April" choice may inherit that day or party.
$year=(int)date('Y')+2;
MaxSearchApi::$lastClaimDate="05.04.$year";
foreach (['max'=>$maxMessenger, 'telegram'=>$telegramMessenger] as $transport=>$adapter) {
    IntegrationRegistry::useMessenger($adapter);
    foreach (['04','06'] as $day) {
        $nativeMessages=[];
        $chat=$transport==='max' ? -930001 : 930001;
        CurrentSearchApiProbe::$saved=array_replace($ready,[73=>"$day.04.$year"]);
        $expected=ProjectConfig::searchUrl(['from'=>1,'country'=>4,'dateFrom'=>"$year-04-$day",
            'dateTo'=>"$year-04-$day",'daysFrom'=>7,'daysTill'=>7,'count_people'=>2,'yclid'=>'777']);
        $before=MaxSearchApi::$claims;
        $target=CurrentSearchApiProbe::showToursChoice($chat);
        $wire=$transport==='max' ? MaxTransport::convertButtons($nativeMessages[0]['buttons']??[])
            : json_decode($nativeMessages[0]['payload']['reply_markup']??'{}',true)['inline_keyboard']??[];
        $button=$wire[0][0]['url']??'';
        parse_str((string)parse_url($button,PHP_URL_QUERY),$query);
        trCheck("$transport day $day bypasses stale claim on intermediate date",
            [$target,$button,$query['dateFrom']??null,$query['dateTo']??null,MaxSearchApi::$claims-$before],
            [$expected,$expected,"$year-04-$day","$year-04-$day",1]);
    }
}
$capturing=new class(null,null,'ai',null,false) extends MaxMessengerAdapter {
    public array $mirror=[];
    public function sendWithButtonsAndMetadata($chatId,string $text,array $buttons,array $metadata): bool {
        $this->mirror=$metadata;
        return true;
    }
};
IntegrationRegistry::useMessenger($capturing);
DialogueView::tourResults(-123,$productionModel);
trCheck('search receipt contains no address or parameters',$capturing->mirror,[
    'quality_reply'=>['version'=>1,'text_sha256'=>hash('sha256',$productionModel['text']),
        'kind'=>'search_results','search_button'=>true],
]);
foreach (['wrong_target','missing_url','callback','null_callback','empty_label','contact','wrong_screen'] as $case) {
    $model=$productionModel;
    switch ($case) {
        case 'wrong_target': $model['buttons'][0][0]['url'].='-changed'; break;
        case 'missing_url': unset($model['buttons'][0][0]['url']); break;
        case 'callback': $model['buttons'][0][0]['callback_data']='start'; break;
        case 'null_callback': $model['buttons'][0][0]['callback_data']=null; break;
        case 'empty_label': $model['buttons'][0][0]['text']='0'; break;
        case 'contact': $model['buttons'][]=[['text'=>'Телефон','request_contact'=>true]]; break;
        case 'wrong_screen': $model['text']=TourResultsService::PREPARING_TEXT; break;
    }
    DialogueView::tourResults(-123,$model);
    trCheck('no receipt when search button is not verified: '.$case,$capturing->mirror,[]);
}
IntegrationRegistry::resetForTests();

$total=$passed+$failed;echo "\n--------------------------\nTOTAL {$total} | PASS {$passed} | FAIL {$failed}\n";exit($failed>0?1:0);
