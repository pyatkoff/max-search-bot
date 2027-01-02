<?php

declare(strict_types=1);

$handler = (string)file_get_contents(dirname(__DIR__) . '/handlers/AiMessageHandler.php');
$service = (string)file_get_contents(dirname(__DIR__) . '/services/AiInvocationService.php');
$passed = 0;
$failed = 0;

function aiInvocationCheck(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        echo "PASS  {$name}\n";
        $passed++;
        return;
    }
    echo "FAIL  {$name}\n";
    $failed++;
}

aiInvocationCheck('handler routes rich requests through invocation service', strpos($handler, "AiInvocationService::invoke('RICH_AI', \$chat_id, \$userText, \$current)") !== false);
aiInvocationCheck('handler routes short AI fallback through invocation service', strpos($handler, "AiInvocationService::invoke('SHORT_AI', \$chat_id, \$userText, \$current)") !== false);
aiInvocationCheck('handler no longer invokes AiRouter directly', strpos($handler, 'AiRouter::parseTourRequest') === false);
aiInvocationCheck('service owns router invocation', strpos($service, 'AiRouter::parseTourRequest($userText, $aiCurrent)') !== false);
aiInvocationCheck('service decorates a copy of search context for invocation only', strpos($service, '$aiCurrent = $current;') !== false && strpos($service, '$aiCurrent[\'_page_context\'] = $pageContext') !== false);
aiInvocationCheck('service preserves route diagnostics', strpos($service, '"ROUTE: " . $route') !== false && strpos($service, '"AI RAW: "') !== false);
aiInvocationCheck('service converts thrown AI failures into error payload', strpos($service, 'catch (\\Throwable $e)') !== false && strpos($service, "return ['_error'=>true];") !== false);
aiInvocationCheck('date handling stays outside invocation service boundary', strpos($service, 'AiDateHandler') === false && strpos($service, 'AiDateContextService') === false && strpos($handler, 'AiDateContextService::resolveLocal') !== false && strpos($handler, 'AiDateContextService::applyAiGuard') !== false);


require_once dirname(__DIR__).'/services/SolDialogueText.php';
foreach ([
    'Что есть из недорогих туров?',
    'На 8 ночей, что есть недорого на всё включено?',
    'А что есть из бюджетных туров на «все включено»?',
    'Недорого и всё включено, есть что?',
    'На семь ночей. Что есть из недорогих туров?',
] as $i=>$request) {
    aiInvocationCheck('explicit inexpensive tour request '. $i,
        SolDialogueText::needsAnswer($request) && SolDialogueText::asksForOffer($request));
}
foreach ([
    'Что есть в отеле?',
    'Что есть недорого?',
    'Что есть из недорогих блюд на всё включено?',
    'В ресторане что есть недорого на всё включено?',
    'В кафе после семи ночей, что есть недорого на всё включено?',
    'Что есть из недорогих сувениров?',
    'Есть что-нибудь в номере на всё включено?',
    'Не предлагайте туры. Что есть из недорогих туров?',
    'Что есть из недорогих туров? Передумали.',
] as $i=>$question) {
    aiInvocationCheck('hotel question, ambiguous text or refusal stays outside offer intent '. $i,
        !SolDialogueText::asksForOffer($question));
}

$buyQuestion = 'Как купить тур?';
$buySteps = SolDialogueText::reply('', false, $buyQuestion);
aiInvocationCheck('an empty purchase answer gives an actionable sequence that passes the ordinary text guard',
    str_contains($buySteps, 'менеджера проверить выбранный вариант, даты, состав группы')
    && str_contains($buySteps, 'наличие мест и полную цену со всеми сборами и дополнительными расходами')
    && str_contains($buySteps, 'договор и условия отмены')
    && str_contains($buySteps, 'Дождитесь ответа туроператора и проверьте документы')
    && SolDialogueText::reply($buySteps, false, $buyQuestion, '', false) === $buySteps);
foreach (['Бронь оформлена.', 'Оплатите по ссылке.', 'Цена 70000 рублей.', 'https://example.invalid/'] as $i=>$unsafe) {
    aiInvocationCheck('blocked purchase claim gets only safe general steps '. $i,
        SolDialogueText::reply($unsafe, false, ' Как купить тур? ') === $buySteps
        && SolDialogueText::reply($unsafe, false, $buyQuestion, '', false) === '');
}
foreach (['Как проходит покупка?', 'Как проходит покупка тура?', 'Как можно забронировать этот тур?'] as $i=>$process) {
    aiInvocationCheck('an unambiguous purchase question gets the same safe next step '.$i,
        SolDialogueText::reply('', false, $process) === $buySteps);
}
foreach (['Переведите деньги на карту.', 'Тур уже оформлен.', 'Внесите предоплату.', 'Пришлите данные карты.'] as $i=>$unsafe) {
    aiInvocationCheck('purchase advice cannot instruct a transfer, ask for card data or claim completion '.$i,
        SolDialogueText::reply($unsafe, false, $buyQuestion) === $buySteps
        && SolDialogueText::reply($unsafe, false, $buyQuestion, '', false) === '');
}
$useful = 'Сверьте даты и полную цену выбранного тура с менеджером.';
aiInvocationCheck('purchase advice preserves useful text, refusal and disabled fallback',
    SolDialogueText::reply($useful, false, $buyQuestion) === $useful
    && SolDialogueText::reply($useful, false, $buyQuestion, '', false) === $useful
    && SolDialogueText::reply('', true, $buyQuestion) === 'Хорошо.'
    && SolDialogueText::reply('', false, $buyQuestion, '', false) === '');
$preferences = 'Перечислите важные для вас удобства в номере.';
aiInvocationCheck('asking for priorities does not resemble a payment instruction',
    SolDialogueText::reply($preferences, false, 'Как выбрать отель?') === $preferences);
$mapAdvice = 'Посмотрите на карту курорта и сравните расстояние до центра.';
aiInvocationCheck('a resort map is not a request for a card transfer',
    SolDialogueText::reply($mapAdvice, false, 'Как сравнить расположение?') === $mapAdvice);
aiInvocationCheck('a bare request for a card transfer still fails closed',
    SolDialogueText::reply('Переведите на карту.', false, $buyQuestion) === $buySteps);
foreach (['Поиск выполнен. Подборка готова.', 'Цена окончательная.', 'Менеджер уже в чате.',
    'Туры найдены.', 'Я проверила наличие.', 'Есть прямой рейс.', 'Ссылка сформирована.'] as $i=>$unsafe) {
    aiInvocationCheck('an unverified operational claim cannot reach the customer '.$i,
        SolDialogueText::reply($unsafe,false,'Сколько стоит?', '',false)==='');
}
aiInvocationCheck('an unverified room feature cannot be confirmed by assent',
    SolDialogueText::reply('Да, есть.',false,'В номере есть кондиционер?', '',false)==='');
$ordinaryFallback = SolDialogueText::reply('', false, 'Можно подробнее?');
foreach (['Как купить тур в рассрочку?', 'Как купить тур? А если отменю?', 'Не пишите. Как купить тур?',
    'Как купить тур у вас?', 'Как купить турстраховку?', 'Как купить билет?'] as $i=>$other) {
    aiInvocationCheck('specific terms, additional requests and unrelated products keep their own fallback '. $i,
        SolDialogueText::reply('', false, $other) === $ordinaryFallback);
}

// Decode the captured append boundary; never search payload text for headers.
function aiInvocationFrame(array $attempt): array
{
    $text = $attempt['text'];
    $lineEnd = strpos($text, "\n");
    if ($lineEnd === false || !str_starts_with($text, 'AI INVOCATION: ')) {
        throw new RuntimeException('Missing invocation frame at append boundary');
    }
    $metadata = json_decode(substr($text, strlen('AI INVOCATION: '), $lineEnd - strlen('AI INVOCATION: ')), true, 512, JSON_THROW_ON_ERROR);
    $keys = array_keys($metadata); sort($keys);
    $expectedKeys = ['schema','invocation_id','stage','recorded_at_utc','payload_bytes','payload_sha256']; sort($expectedKeys);
    $payload = substr($text, $lineEnd + 1);
    if ($keys !== $expectedKeys || $metadata['schema'] !== 'anytour.ai_invocation.v1'
        || !in_array($metadata['stage'], ['input','result','exception'], true)
        || ($metadata['invocation_id'] !== null && (!is_string($metadata['invocation_id']) || preg_match('/\A[0-9a-f]{32}\z/', $metadata['invocation_id']) !== 1))
        || !is_int($metadata['payload_bytes']) || $metadata['payload_bytes'] !== strlen($payload)
        || !is_string($metadata['payload_sha256']) || !hash_equals(hash('sha256', $payload), $metadata['payload_sha256'])) {
        throw new RuntimeException('Invalid metadata, exact byte length or payload digest');
    }
    return ['metadata'=>$metadata,'payload'=>$payload,'stream'=>$attempt['stream']];
}

function aiInvocationReadFramedStream(string $bytes): array
{
    $frames = []; $offset = 0;
    while ($offset < strlen($bytes)) {
        $end = strpos($bytes, "\n", $offset);
        if ($end === false || substr($bytes, $offset, strlen('AI INVOCATION: ')) !== 'AI INVOCATION: ') {
            throw new RuntimeException('Missing frame at exact next byte offset');
        }
        $metadata = json_decode(substr($bytes, $offset + strlen('AI INVOCATION: '), $end - $offset - strlen('AI INVOCATION: ')), true, 512, JSON_THROW_ON_ERROR);
        $length = $metadata['payload_bytes'] ?? null;
        if (!is_int($length) || $length < 0 || strlen($bytes) - $end - 1 < $length) {
            throw new RuntimeException('Incomplete framed payload');
        }
        $size = $end + 1 - $offset + $length;
        $frames[] = aiInvocationFrame(['stream'=>'combined','text'=>substr($bytes, $offset, $size)]);
        $offset += $size;
    }
    return $frames;
}

function aiInvocationOriginalInput(string $payload, string $route, int $chat, string $message, array $context): bool
{
    aiInvocationContextOutcome($payload);
    $payload = substr($payload, strpos($payload, "\n") + 1);
    if (preg_match('/\A\n\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}--- chat=' . preg_quote((string)$chat, '/') . ' ---\n/', $payload, $prefix) !== 1) {
        return false;
    }
    return $payload === $prefix[0] . 'ROUTE: ' . $route . "\nAI INPUT: " . $message
        . "\nAI CONTEXT BEFORE: " . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n";
}

function aiInvocationContextOutcome(string $payload): string
{
    $end = strpos($payload, "\n");
    $prefix = 'AI CONTEXT READ: ';
    if ($end === false || !str_starts_with($payload, $prefix)) throw new RuntimeException('Missing typed context read at payload byte zero');
    $header = substr($payload, strlen($prefix), $end - strlen($prefix));
    $data = json_decode($header, true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($data) || array_keys($data) !== ['schema', 'website_page'] || $data['schema'] !== 'anytour.ai_context_read.v1'
        || !in_array($data['website_page'], ['available', 'empty', 'not_found', 'read_failed', 'not_attempted_invalid_chat', 'load_failed', 'not_recorded'], true)
        || $header !== json_encode($data, JSON_UNESCAPED_SLASHES)) throw new RuntimeException('Invalid typed context read header');
    return $data['website_page'];
}

function aiInvocationNoMetadataLeak(array $values, array $ids): bool
{
    $text = json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    foreach (array_merge(['AI INVOCATION:', 'anytour.ai_invocation.v1', 'invocation_id', 'recorded_at_utc', 'payload_sha256', 'AI CONTEXT READ:', 'anytour.ai_context_read.v1'], $ids) as $needle) {
        if (is_string($needle) && $needle !== '' && strpos($text, $needle) !== false) return false;
    }
    return true;
}

// Execute the actual invocation and router against a captured model boundary.
// No provider, production database, customer transport or current dialogue is used.
$tmp = sys_get_temp_dir() . '/ai-reference-payload-' . bin2hex(random_bytes(8));
try {
    mkdir($tmp . '/ai', 0700, true); mkdir($tmp . '/services', 0700);
    copy(dirname(__DIR__) . '/services/AiInvocationService.php', $tmp . '/services/AiInvocationService.php');
    copy(dirname(__DIR__) . '/ai/AiRouter.php', $tmp . '/ai/AiRouter.php');
    file_put_contents($tmp . '/ai/AiClient.php', <<<'PHP'
<?php
class AiClient {
    public static string $model = 'gpt-6.2-sol';
    public static function requestBody(string $instructions, array $payload): array {
        return ['model' => self::$model];
    }
    public static array $payloads = [];
    public static string $instructions = '';
    public static array $instructionHistory = [];
    public static $onRequest = null;
    public static function requestJson(string $instructions, array $payload): array {
        self::$instructions = $instructions; self::$payloads[] = $payload;
        self::$instructionHistory[] = $instructions;
        if (is_callable(self::$onRequest)) return (self::$onRequest)($instructions, $payload);
        return ['intent'=>'question','parameters'=>[],'reply'=>'fixture response'];
    }
    public static function reset(): void {
        self::$payloads = []; self::$instructions = ''; self::$instructionHistory = []; self::$onRequest = null;
    }
}
PHP
    );
    file_put_contents($tmp . '/services/SourceHandlingService.php', <<<'PHP'
<?php
class SourceHandlingService {
    public static array $recent = [];
    public static array $post = ['historical_publication'=>true,'text'=>'Synthetic unrelated publication'];
    public static function sourcePostContext($chat): array { return $chat === 41001 ? self::$post : []; }
    public static function confirmedCatalogHotel($chat): ?string { return $chat === 46100 ? 'Fixture Resort' : null; }
    public static function recentDialogueContext($chat): array { return $chat === 41001 ? self::$recent : []; }
}
class ConversationRecorder {
    public static array $predictions = [];
    public static bool $failWrite = false;
    public static function solInputId($chatId): ?string { return $chatId === 46100 ? '704' : null; }
    public static function solPrediction($chatId, array $value, string $inputId): bool {
        if (self::$failWrite) throw new RuntimeException('fixture database unavailable');
        self::$predictions[] = [$chatId, $value, $inputId];
        return true;
    }
}
class MaxSearchApi {
    public static function getAiMissingFields($chatId): array { return ['adults', 'children', 'nights']; }
}
PHP
    );
    copy(dirname(__DIR__) . '/services/WebsitePageContextService.php', $tmp . '/services/WebsitePageContextService.php');
    // Real service, controlled PDO methods: every connection/query/read attempt
    // is counted, and no database driver or production bootstrap is invoked.
    file_put_contents($tmp . '/services/ConversationDb.php', <<<'PHP'
<?php
class ConversationDb {
    public static string $mode = 'ok';
    public static $row = false;
    public static ?string $sqlState = '00000';
    public static array $calls = ['connection'=>0,'prepare'=>0,'execute'=>0,'fetch'=>0,'errorCode'=>0];
    public static array $queries = [];
    public static array $parameters = [];
    public static function reset($row = false, string $mode = 'ok', ?string $sqlState = '00000'): void {
        self::$row = $row; self::$mode = $mode; self::$sqlState = $sqlState;
        self::$calls = ['connection'=>0,'prepare'=>0,'execute'=>0,'fetch'=>0,'errorCode'=>0];
        self::$queries = []; self::$parameters = [];
    }
    public static function connection(): PDO {
        self::$calls['connection']++;
        if (self::$mode === 'connection_throw') throw new RuntimeException('PRIVATE_CONTEXT_CONNECTION_FAILURE');
        return new ContextReadFixturePDO();
    }
}
class ContextReadFixturePDO extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        ConversationDb::$calls['prepare']++; ConversationDb::$queries[] = $query;
        if (ConversationDb::$mode === 'prepare_throw') throw new RuntimeException('PRIVATE_CONTEXT_PREPARE_FAILURE');
        return new ContextReadFixtureStatement();
    }
}
class ContextReadFixtureStatement extends PDOStatement {
    public function __construct() {}
    public function execute(?array $params = null): bool {
        ConversationDb::$calls['execute']++; ConversationDb::$parameters[] = $params;
        if (ConversationDb::$mode === 'execute_throw') throw new RuntimeException('PRIVATE_CONTEXT_EXECUTE_FAILURE');
        return ConversationDb::$mode !== 'execute_false';
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        ConversationDb::$calls['fetch']++;
        if (ConversationDb::$mode === 'fetch_throw') throw new RuntimeException('PRIVATE_CONTEXT_FETCH_FAILURE');
        if (ConversationDb::$mode === 'fetch_error') return false;
        return ConversationDb::$row;
    }
    public function errorCode(): ?string {
        ConversationDb::$calls['errorCode']++;
        if (ConversationDb::$mode === 'status_throw') throw new RuntimeException('PRIVATE_CONTEXT_STATUS_FAILURE');
        return ConversationDb::$sqlState;
    }
}
PHP
    );
    file_put_contents($tmp . '/services/WebsiteOriginPolicy.php', <<<'PHP'
<?php
class WebsiteOriginPolicy {
    public static function configuredOrigins(): array { return ['https://synthetic.invalid']; }
}
PHP
    );
    file_put_contents($tmp . '/services/AiRuntimeLogger.php', <<<'PHP'
<?php
class AiRuntimeLogger {
    // These are append attempts, not claims that a failed logger persisted them.
    public static array $attempts = [];
    public static string $behavior = 'ok';
    private static function append(string $stream, string $text): bool {
        self::$attempts[] = ['stream'=>$stream,'text'=>$text];
        if (self::$behavior === 'throw') throw new RuntimeException('fixture logger failure');
        return self::$behavior !== 'false';
    }
    public static function debug(string $text): bool { return self::append('debug', $text); }
    public static function error(string $text): bool { return self::append('error', $text); }
    public static function reset(): void { self::$attempts = []; self::$behavior = 'ok'; }
}
PHP
    );
    foreach (['TravelNames','TravelRequestGeography'] as $helper) {
        $path = dirname(__DIR__).'/services/'.$helper.'.php';
        copy($path, $tmp.'/services/'.$helper.'.php');
    }
    mkdir($tmp.'/resources',0700);
    copy(dirname(__DIR__).'/resources/travel_names.json',$tmp.'/resources/travel_names.json');
    require $tmp . '/services/AiInvocationService.php';

    AiRouter::parseTourRequest('МСК', ['_missing_needs'=>['city','date']], true);
    AiRouter::parseTourRequest('Вылет из SVO', [], true);
    AiRouter::parseTourRequest('В 14:00 мск', ['_missing_needs'=>['city']], true);
    $solGeo = AiClient::$payloads;
    aiInvocationCheck('Sol receives scoped city and airport evidence without replacing the input',
        ($solGeo[0]['current']['request_state']['geography'][0]['departure_city']??null)==='Москва'
        && $solGeo[0]['message']==='МСК'
        && ($solGeo[1]['current']['request_state']['geography'][0]['departure_airport']??null)==='SVO'
        && !isset($solGeo[2]['current']['request_state']));
    AiClient::reset();

    // D2: distinguish outcomes of the same real getter while preserving its
    // business values and exact original connection/prepare/execute/fetch path.
    require_once $tmp . '/services/WebsitePageContextService.php';
    $emptyPage = ['page_url'=>" \t",'page_title'=>'','context_json'=>'[]','updated_at'=>'2026-11-23 17:00:00'];
    $emptyResult = ['page_url'=>" \t",'page_title'=>'','updated_at'=>'2026-11-23 17:00:00'];
    $fullPage = ['page_url'=>'https://synthetic.invalid/PRIVATE_PAGE','page_title'=>'PRIVATE_TITLE','context_json'=>'{"hotel_name":"PRIVATE_HOTEL"}','updated_at'=>'2026-11-23 17:00:00'];
    $fullResult = ['page_url'=>'https://synthetic.invalid/PRIVATE_PAGE','page_title'=>'PRIVATE_TITLE','updated_at'=>'2026-11-23 17:00:00','structured'=>['hotel_name'=>'PRIVATE_HOTEL']];
    $lookupCases = [
        ['invalid chat',0,false,'ok','00000','not_attempted_invalid_chat',[],[0,0,0,0]],
        ['missing row',43001,false,'ok','00000','not_found',[],[1,1,1,1]],
        ['no-data SQLSTATE',43001,false,'ok','02000','not_found',[],[1,1,1,1]],
        ['missing SQLSTATE does not invent a missing row',43001,false,'ok',null,'not_recorded',[],[1,1,1,1]],
        ['empty row retains timestamp and whitespace',43001,$emptyPage,'ok','00000','empty',$emptyResult,[1,1,1,1]],
        ['unusable structured JSON is not a failed database read',43001,array_replace($emptyPage,['context_json'=>'{PRIVATE_INVALID_JSON']),'ok','00000','empty',$emptyResult,[1,1,1,1]],
        ['populated row',43001,$fullPage,'ok','00000','available',$fullResult,[1,1,1,1]],
        ['missing SQLSTATE preserves a returned row without claiming available',43001,$fullPage,'ok',null,'not_recorded',$fullResult,[1,1,1,1]],
        ['warning does not invent failed read',43001,$fullPage,'ok','01004','available',$fullResult,[1,1,1,1]],
        ['connection failure',43001,false,'connection_throw','HY000','read_failed',[],[1,0,0,0]],
        ['prepare failure',43001,false,'prepare_throw','HY000','read_failed',[],[1,1,0,0]],
        ['execute failure',43001,false,'execute_throw','HY000','read_failed',[],[1,1,1,0]],
        ['false execution still follows original fetch',43001,false,'execute_false','HY000','read_failed',[],[1,1,1,1]],
        ['known false execution stays failed without SQLSTATE',43001,false,'execute_false',null,'read_failed',[],[1,1,1,1]],
        ['false execution preserves any original fetched row',43001,$fullPage,'execute_false','HY000','read_failed',$fullResult,[1,1,1,1]],
        ['fetch exception',43001,false,'fetch_throw','HY000','read_failed',[],[1,1,1,1]],
        ['silent fetch error is not missing data',43001,false,'fetch_error','HY000','read_failed',[],[1,1,1,1]],
        ['unavailable diagnostic status preserves row',43001,$fullPage,'status_throw','00000','not_recorded',$fullResult,[1,1,1,1]],
        ['invalid diagnostic SQLSTATE preserves row',43001,$fullPage,'ok','PRIVATE_SQLSTATE','not_recorded',$fullResult,[1,1,1,1]],
    ];
    foreach ($lookupCases as [$label, $chat, $row, $mode, $sqlState, $outcome, $expectedContext, $expectedCalls]) {
        ConversationDb::reset($row, $mode, $sqlState);
        $legacyContext = WebsitePageContextService::forChat($chat);
        $legacyCalls = array_values(array_intersect_key(ConversationDb::$calls, array_flip(['connection','prepare','execute','fetch'])));
        ConversationDb::reset($row, $mode, $sqlState);
        $observed = null;
        $observedContext = WebsitePageContextService::forChat($chat, $observed);
        $observedCalls = array_values(array_intersect_key(ConversationDb::$calls, array_flip(['connection','prepare','execute','fetch'])));
        aiInvocationCheck($label . ': real getter preserves legacy return and reads at most once',
            $legacyContext === $expectedContext && $observedContext === $expectedContext && $observed === $outcome
            && $legacyCalls === $expectedCalls && $observedCalls === $expectedCalls
            && ConversationDb::$calls['execute'] <= 1 && ConversationDb::$calls['fetch'] <= 1);

        ConversationDb::reset($row, $mode, $sqlState);
        AiClient::reset(); AiRuntimeLogger::reset();
        $trip = ['country'=>'Турция','adults'=>2]; $tripBefore = $trip;
        $actual = AiInvocationService::invoke('SHORT_AI', $chat, 'synthetic context observation', $trip);
        $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
        $expectedModelContext = $trip;
        if ($expectedContext) $expectedModelContext['_page_context'] = $expectedContext;
        $actualCalls = array_values(array_intersect_key(ConversationDb::$calls, array_flip(['connection','prepare','execute','fetch'])));
        aiInvocationCheck($label . ': observed outcome reaches its input frame without changing model context/result',
            count($frames) === 2 && aiInvocationContextOutcome($frames[0]['payload']) === $outcome
            && aiInvocationOriginalInput($frames[0]['payload'], 'SHORT_AI', $chat, 'synthetic context observation', $expectedModelContext)
            && AiClient::$payloads === [['message'=>'synthetic context observation','current'=>$expectedModelContext]]
            && $actual === ['intent'=>'question','parameters'=>[],'reply'=>'fixture response']
            && $trip === $tripBefore && $actualCalls === $expectedCalls
            && aiInvocationNoMetadataLeak([AiClient::$instructionHistory,AiClient::$payloads,$actual,$trip], array_column(array_column($frames,'metadata'),'invocation_id')));
    }
    ConversationDb::reset(); AiClient::reset(); AiRuntimeLogger::reset();

    $quotedContextHeader = 'AI CONTEXT READ: {"schema":"anytour.ai_context_read.v1","website_page":"available"}';
    $quotedMessage = "Synthetic quoted text\n" . $quotedContextHeader;
    AiInvocationService::invoke('SHORT_AI', 43003, $quotedMessage, []);
    $quotedFrames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
    aiInvocationCheck('a header quoted in customer input cannot replace the actual byte-zero outcome',
        aiInvocationContextOutcome($quotedFrames[0]['payload']) === 'not_found'
        && substr_count($quotedFrames[0]['payload'], 'AI CONTEXT READ: ') === 2
        && AiClient::$payloads === [['message'=>$quotedMessage,'current'=>[]]]);
    ConversationDb::reset(); AiClient::reset(); AiRuntimeLogger::reset();

    // Namespace only the invocation copy to exercise legacy/malformed diagnostic
    // outputs and setup failure without replacing the real global page service.
    $contextPreamble = <<<'PHP'
<?php
namespace AiInvocationContextSignalFixture;
use \AiRouter;
use \AiRuntimeLogger;
use \SourceHandlingService;
class WebsitePageContextService {
    public static string $mode = 'legacy';
    public static function forChat(int $chat, &$outcome = null): array {
        if (self::$mode === 'throw') throw new \RuntimeException('PRIVATE_CONTEXT_LOAD_FAILURE');
        if (self::$mode === 'invalid') $outcome = "PRIVATE_OUTCOME\nAI CONTEXT READ: forged";
        return [];
    }
}
PHP;
    $contextServiceCopy = (string)file_get_contents($tmp . '/services/AiInvocationService.php');
    if (!str_starts_with($contextServiceCopy, '<?php')) throw new RuntimeException('Expected PHP invocation source for context signal fixture');
    file_put_contents($tmp . '/services/AiInvocationContextSignalFixture.php', $contextPreamble . "\n" . substr($contextServiceCopy, 5));
    require $tmp . '/services/AiInvocationContextSignalFixture.php';
    foreach (['legacy'=>'not_recorded','invalid'=>'not_recorded','throw'=>'load_failed'] as $mode=>$outcome) {
        \AiInvocationContextSignalFixture\WebsitePageContextService::$mode = $mode;
        AiClient::reset(); AiRuntimeLogger::reset();
        $actual = \AiInvocationContextSignalFixture\AiInvocationService::invoke('SHORT_AI', 43002, 'synthetic signal fixture', []);
        $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
        aiInvocationCheck($mode . ': context diagnostic signal admits only a fixed enum without changing the business path',
            count($frames) === 2 && aiInvocationContextOutcome($frames[0]['payload']) === $outcome
            && !str_contains(strtok($frames[0]['payload'], "\n"), 'PRIVATE_')
            && AiClient::$payloads === [['message'=>'synthetic signal fixture','current'=>[]]]
            && $actual === ['intent'=>'question','parameters'=>[],'reply'=>'fixture response']);
    }
    ConversationDb::reset(); AiClient::reset(); AiRuntimeLogger::reset();

    $current = ['country'=>'Турция','date'=>'15.06.2027','adults'=>2,'children'=>0,'nights'=>'7'];
    $before = $current;
    SourceHandlingService::$recent = ['messages'=>[
        ['role'=>'customer','text'=>'Казань или Самара'],
        ['role'=>'assistant','text'=>'Какой город взять для первого подбора?'],
    ],'complete_history'=>false];
    $reply = AiInvocationService::invoke('SHORT_AI',41001,'Какой вариант дешевле?',$current);
    $payload = AiClient::$payloads[0] ?? [];
    aiInvocationCheck('actual model payload retains the latest question', ($payload['message'] ?? null) === 'Какой вариант дешевле?');
    aiInvocationCheck('actual model payload carries the bounded preceding subject', ($payload['current']['_recent_dialogue'] ?? null) === SourceHandlingService::$recent);
    aiInvocationCheck('reference context never mutates canonical trip input', $current === $before && array_intersect_key($payload['current'] ?? [],$current) === $current);
    aiInvocationCheck('immutable publication remains separately labelled reference data', ($payload['current']['_source_post'] ?? null) === SourceHandlingService::$post);
    aiInvocationCheck('the same model boundary returns the captured result once', count(AiClient::$payloads) === 1 && ($reply['reply'] ?? '') === 'fixture response');
    aiInvocationCheck('router limits prior messages to question reference, not new facts',
        str_contains(AiClient::$instructions,'Новые parameters извлекай из последнего message')
        && str_contains(AiClient::$instructions,'Старые реплики assistant не подтверждают факты'));
    SourceHandlingService::$recent = [];
    AiInvocationService::invoke('SHORT_AI',41001,'Новый вопрос',$current);
    aiInvocationCheck('unavailable history is omitted rather than reconstructed', !array_key_exists('_recent_dialogue',AiClient::$payloads[1]['current'] ?? []));
    SourceHandlingService::$recent = ['messages'=>[['role'=>'customer','text'=>'Other subject']],'complete_history'=>false];
    AiInvocationService::invoke('SHORT_AI',41002,'Вопрос в другом диалоге',$current);
    aiInvocationCheck('another dialogue receives neither source nor recent context',
        !array_key_exists('_recent_dialogue',AiClient::$payloads[2]['current'] ?? [])
        && !array_key_exists('_source_post',AiClient::$payloads[2]['current'] ?? []));


    // Re-enter the real service while the outer model boundary is still active.
    // Same-chat interleaving is deliberately ambiguous without invocation IDs.
    $nestedCurrent = ['country'=>'Египет','adults'=>2,'children'=>0];
    foreach ([['same chat', 42001, 42001], ['different chats', 42002, 42003]] as [$label, $outerChat, $innerChat]) {
        AiClient::reset(); AiRuntimeLogger::reset();
        $innerReply = null; $beforeNested = $nestedCurrent;
        $outerExpected = ['intent'=>'question','parameters'=>[],'reply'=>'outer fixture response'];
        $innerExpected = ['intent'=>'question','parameters'=>[],'reply'=>'inner fixture response'];
        AiClient::$onRequest = static function(string $instructions, array $payload) use (&$innerReply, $innerChat, $nestedCurrent, $outerExpected, $innerExpected): array {
            if ($payload['message'] === 'outer request') {
                $innerReply = AiInvocationService::invoke('RICH_AI', $innerChat, 'inner request', $nestedCurrent);
                return $outerExpected;
            }
            return $innerExpected;
        };
        $outerReply = AiInvocationService::invoke('SHORT_AI', $outerChat, 'outer request', $nestedCurrent);
        $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
        $metadata = array_column($frames, 'metadata');
        $ids = array_column($metadata, 'invocation_id');
        aiInvocationCheck($label . ': real append order is input A, input B, result B, result A',
            count($frames) === 4 && array_column($metadata, 'stage') === ['input','input','result','result']
            && array_column($frames, 'stream') === ['debug','debug','debug','debug']);
        aiInvocationCheck($label . ': independent invocation IDs pair both nested completions correctly',
            count($ids) === 4 && is_string($ids[0]) && is_string($ids[1])
            && $ids[0] !== $ids[1] && $ids[0] === $ids[3] && $ids[1] === $ids[2]);
        aiInvocationCheck($label . ': original input and raw-result payload bytes remain unchanged',
            count($frames) === 4
            && aiInvocationOriginalInput($frames[0]['payload'], 'SHORT_AI', $outerChat, 'outer request', $nestedCurrent)
            && aiInvocationOriginalInput($frames[1]['payload'], 'RICH_AI', $innerChat, 'inner request', $nestedCurrent)
            && $frames[2]['payload'] === 'AI RAW: ' . json_encode($innerExpected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n"
            && $frames[3]['payload'] === 'AI RAW: ' . json_encode($outerExpected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        aiInvocationCheck($label . ': metadata cannot enter model instructions, payload, return or canonical current',
            AiClient::$payloads === [['message'=>'outer request','current'=>$nestedCurrent],['message'=>'inner request','current'=>$nestedCurrent]]
            && $outerReply === $outerExpected && $innerReply === $innerExpected && $nestedCurrent === $beforeNested
            && count(AiClient::$instructionHistory) === 2
            && aiInvocationNoMetadataLeak([AiClient::$instructionHistory, AiClient::$payloads, $outerReply, $innerReply, $nestedCurrent], $ids));
    }

    AiClient::reset(); AiRuntimeLogger::reset();
    $providerError = "fixture provider failure\nВторая строка";
    AiClient::$onRequest = static function(string $instructions, array $payload) use ($providerError): array {
        throw new RuntimeException($providerError);
    };
    $errorReply = AiInvocationService::invoke('RICH_AI', 42004, 'throw from provider fixture', $nestedCurrent);
    $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
    aiInvocationCheck('thrown model failure retains the correct invocation ID across debug and error streams',
        count($frames) === 2 && array_column($frames, 'stream') === ['debug','error']
        && array_column(array_column($frames, 'metadata'), 'stage') === ['input','exception']
        && is_string($frames[0]['metadata']['invocation_id'])
        && $frames[0]['metadata']['invocation_id'] === $frames[1]['metadata']['invocation_id']);
    aiInvocationCheck('thrown model failure preserves original exception payload and error return',
        $errorReply === ['_error'=>true] && count(AiClient::$payloads) === 1 && count($frames) === 2
        && preg_match('/\A\d{2}\.\d{2}\.\d{4} \d{2}:\d{2}:\d{2}--- chat=42004 --- '
            . preg_quote($providerError . PHP_EOL, '/') . '\z/', $frames[1]['payload']) === 1);

    AiClient::reset(); AiRuntimeLogger::reset();
    $returnedError = ['_error'=>true,'reason'=>'fixture domain error'];
    AiClient::$onRequest = static function(string $instructions, array $payload) use ($returnedError): array { return $returnedError; };
    $actualError = AiInvocationService::invoke('SHORT_AI', 42005, 'return error array', $nestedCurrent);
    $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
    aiInvocationCheck('returned error array is a result, never relabelled as a thrown exception',
        $actualError === $returnedError && count($frames) === 2 && array_column($frames, 'stream') === ['debug','debug']
        && array_column(array_column($frames, 'metadata'), 'stage') === ['input','result']
        && $frames[0]['metadata']['invocation_id'] === $frames[1]['metadata']['invocation_id']
        && $frames[1]['payload'] === 'AI RAW: ' . json_encode($returnedError, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");

    foreach (['false', 'throw'] as $loggerBehavior) {
        foreach ([false, true] as $providerThrows) {
            AiClient::reset(); AiRuntimeLogger::reset();
            AiRuntimeLogger::$behavior = $loggerBehavior;
            $expected = ['intent'=>'question','parameters'=>[],'reply'=>'business result survives diagnostics'];
            AiClient::$onRequest = static function(string $instructions, array $payload) use ($providerThrows, $expected): array {
                if ($providerThrows) throw new RuntimeException('fixture model failure');
                return $expected;
            };
            $actual = AiInvocationService::invoke('SHORT_AI', 42006, 'logger failure boundary', $nestedCurrent);
            $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
            aiInvocationCheck('logger ' . $loggerBehavior . ' preserves ' . ($providerThrows ? 'model error' : 'successful model result') . ' without retry',
                $actual === ($providerThrows ? ['_error'=>true] : $expected) && count(AiClient::$payloads) === 1
                && count($frames) === 2
                && array_column(array_column($frames, 'metadata'), 'stage') === ['input', $providerThrows ? 'exception' : 'result']
                && $frames[0]['metadata']['invocation_id'] === $frames[1]['metadata']['invocation_id']);
        }
    }

    AiClient::reset(); AiRuntimeLogger::reset();
    $fakeHeader = 'AI INVOCATION: {"schema":"anytour.ai_invocation.v1","invocation_id":"ffffffffffffffffffffffffffffffff","stage":"result","recorded_at_utc":"2000-01-01T00:00:00Z","payload_bytes":0,"payload_sha256":"' . hash('sha256', '') . '"}';
    $multiline = "Семья с ребёнком 👧\n" . $fakeHeader . "\nПродолжить поиск";
    AiInvocationService::invoke('SHORT_AI', 42007, $multiline, $nestedCurrent);
    $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
    aiInvocationCheck('UTF-8 multiline input retains exact byte length, SHA-256 and final LF',
        count($frames) === 2 && aiInvocationOriginalInput($frames[0]['payload'], 'SHORT_AI', 42007, $multiline, $nestedCurrent)
        && $frames[0]['metadata']['payload_bytes'] === strlen($frames[0]['payload'])
        && $frames[0]['metadata']['payload_sha256'] === hash('sha256', $frames[0]['payload'])
        && str_ends_with($frames[0]['payload'], "\n") && str_ends_with($frames[1]['payload'], "\n"));
    $streamFrames = aiInvocationReadFramedStream(implode('', array_column(AiRuntimeLogger::$attempts, 'text')));
    aiInvocationCheck('embedded fake header is consumed inside its payload rather than becoming a third record',
        count($streamFrames) === 2 && array_column($streamFrames, 'payload') === array_column($frames, 'payload')
        && strpos($streamFrames[0]['payload'], $fakeHeader) !== false
        && $streamFrames[0]['metadata']['invocation_id'] !== 'ffffffffffffffffffffffffffffffff');

    AiClient::reset(); AiRuntimeLogger::reset();
    $originalTimezone = date_default_timezone_get();
    try {
        date_default_timezone_set('Pacific/Kiritimati');
        $earliest = time();
        AiInvocationService::invoke('SHORT_AI', 42008, 'recording clock fixture', $nestedCurrent);
        $latest = time();
    } finally {
        date_default_timezone_set($originalTimezone);
    }
    $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
    $utcValid = count($frames) === 2;
    foreach ($frames as $frame) {
        $stamp = $frame['metadata']['recorded_at_utc'];
        $parsed = is_string($stamp) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $stamp, new DateTimeZone('UTC')) : false;
        $utcValid = $utcValid && $parsed !== false && $parsed->format('Y-m-d\TH:i:s\Z') === $stamp
            && $parsed->getTimestamp() >= $earliest && $parsed->getTimestamp() <= $latest;
    }
    aiInvocationCheck('recording metadata is a bounded UTC instant despite a non-UTC default timezone', $utcValid);

    // A customer answer and a private, immediately recorded forecast share one request.
    $assessment = ['purchase_30d_pct'=>0, 'priority'=>'high', 'reason_code'=>'support'];
    $answer = ['intent'=>'question','parameters'=>[], 'reply'=>'Уточните, что случилось?'];
    $solFixture = static fn() => $answer + ['sol_assessment'=>$assessment, 'sol_dialogue'=>true];
    AiClient::reset(); AiRuntimeLogger::reset(); ConversationDb::reset();
    AiClient::$onRequest = $solFixture;
    $result = AiInvocationService::invoke('SHORT_AI', 46100, 'Срочный вопрос по действующему туру', []);
    aiInvocationCheck('eligible native text requests dialogue, missing needs and both scores in one turn',
        count(AiClient::$payloads) === 1 && str_contains(AiClient::$instructions, 'purchase_30d_pct')
        && str_contains(AiClient::$instructions, 'question_field') && str_contains(AiClient::$instructions, 'dialogue_style')
        && (AiClient::$payloads[0]['current']['_missing_needs'] ?? null) === ['adults','children','nights']
        && (AiClient::$payloads[0]['current']['_selected_catalog_hotel'] ?? null) === 'Fixture Resort'
        && !isset(AiClient::$payloads[0]['current']['_source_post']));
    aiInvocationCheck('native Sol separates search assumptions from confirmed facts and skips resolved questions',
        str_contains(AiClient::$instructions, 'Условия публикации и настройки поиска по умолчанию')
        && str_contains(AiClient::$instructions, 'не угадывай валюту')
        && str_contains(AiClient::$instructions, 'на всех или на человека')
        && str_contains(AiClient::$instructions, 'Не переспрашивай уже выбранный вариант'));
    aiInvocationCheck('urgent support can have zero purchase forecast, separated from reply and logs',
        ConversationRecorder::$predictions === [[46100, $assessment, '704']]
        && $result === $answer + ['sol_dialogue'=>true]
        && !str_contains(json_encode(AiRuntimeLogger::$attempts), 'purchase_30d_pct'));
    foreach ([[46101,'gpt-6.2-sol'], [46100,'fixture-other-model']] as [$chat, $model]) {
        AiClient::$model = $model;
        $result = AiInvocationService::invoke('RICH_AI', $chat, 'Вопрос', []);
        aiInvocationCheck('unsupported turn or model cannot forge a forecast or dialogue switch '. $chat,
            count(ConversationRecorder::$predictions) === 1 && $result === $answer
            && !str_contains(AiClient::$instructions,'purchase_30d_pct'));
    }
    AiClient::$model = 'gpt-6.2-sol';
    $solRules = AiClient::$instructionHistory[0];
    aiInvocationCheck('native Sol receives choice, purchase and recalculation advice only on eligible turns',
        str_contains($solRules, 'сопоставь варианты с пожеланиями и бюджетом')
        && str_contains($solRules, 'Не заменяй совет анкетой')
        && str_contains($solRules, 'новый расчёт того же варианта на всю группу')
        && str_contains($solRules, 'Старую цену не умножай и не дели')
        && str_contains($solRules, 'Сохрани город вылета')
        && str_contains($solRules, 'только с согласия туриста')
        && str_contains($solRules, 'Неполные данные не доказывают отсутствие рейсов')
        && str_contains($solRules, 'договор и условия отмены')
        && str_contains($solRules, 'ответа туроператора')
        && str_contains($solRules, 'проверьте документы')
        && str_contains($solRules, 'Как купить тур?')
        && !str_contains(implode("\n", array_slice(AiClient::$instructionHistory, 1)), 'Как купить тур?'));
    AiClient::$onRequest = static fn() => ['_error'=>'TIMEOUT','sol_assessment'=>$assessment,'sol_dialogue'=>true];
    $failure = AiInvocationService::invoke('RICH_AI', 46100, 'Вопрос', []);
    aiInvocationCheck('model errors cannot produce forecasts or generated answers',
        count(ConversationRecorder::$predictions) === 1 && $failure === ['_error'=>'TIMEOUT']);
    ConversationRecorder::$failWrite = true;
    AiClient::$onRequest = $solFixture;
    $result = AiInvocationService::invoke('RICH_AI', 46100, 'Вопрос', []);
    aiInvocationCheck('failed private forecast cannot suppress the customer response',
        $result === $answer + ['sol_dialogue'=>true] && count(AiClient::$payloads) === 5);
    ConversationRecorder::$failWrite = false;

    AiClient::$onRequest = static fn() => ['intent'=>'search', 'parameters'=>[
        'adults'=>2,'children'=>[1],'child_ages'=>['x'],'date'=>['bad'],'budget_update'=>['budget.max'=>1],
        'preferences_update'=>['preferences'=>['bad']], 'manager_request'=>true,
    ]];
    $limited = AiInvocationService::invoke('SHORT_AI',46100,'Двое взрослых',[]);
    aiInvocationCheck('only typed travel facts reach the technical collectors', $limited['parameters'] === ['adults'=>2]);
    $wording = AiInvocationService::invoke('SHORT_AI',46100,'Двое взрослых',['_ask_only'=>'children']);
    aiInvocationCheck('Sol wording after a saved answer cannot write any parameters', $wording['parameters'] === []);
    AiClient::$onRequest = static fn() => ['intent'=>'question','parameters'=>[], 'reply'=>'Какой отель выберем?'];
    $repeat = AiInvocationService::invoke('SHORT_AI',46100,'Сколько будет стоить?',[]);
    aiInvocationCheck('a confirmed catalog hotel cannot be replaced by a repeat selection prompt', $repeat['reply'] === '');

    // Fixture-only fault injection: namespace a copy of the actual service and
    // shadow random_bytes there. The production class and public API are unchanged.
    $entropyPreamble = <<<'PHP'
<?php
namespace AiInvocationEntropyFixture;
use \AiRouter;
use \AiRuntimeLogger;
use \SourceHandlingService;
use \WebsitePageContextService;
function random_bytes(int $length): string { throw new \RuntimeException('fixture entropy unavailable'); }
PHP;
    $serviceCopy = (string)file_get_contents($tmp . '/services/AiInvocationService.php');
    if (!str_starts_with($serviceCopy, '<?php')) throw new RuntimeException('Expected PHP service source for entropy fixture');
    file_put_contents($tmp . '/services/AiInvocationEntropyFixture.php', $entropyPreamble . "\n" . substr($serviceCopy, 5));
    require $tmp . '/services/AiInvocationEntropyFixture.php';
    AiClient::reset(); AiRuntimeLogger::reset();
    $entropyReply = \AiInvocationEntropyFixture\AiInvocationService::invoke('SHORT_AI', 42009, 'entropy failure fixture', $nestedCurrent);
    $frames = array_map('aiInvocationFrame', AiRuntimeLogger::$attempts);
    aiInvocationCheck('entropy failure leaves invocation IDs null instead of inventing a replacement identity',
        count($frames) === 2 && array_column(array_column($frames, 'metadata'), 'invocation_id') === [null, null]
        && array_column(array_column($frames, 'metadata'), 'stage') === ['input','result']);
    aiInvocationCheck('entropy failure preserves one model call, its result and the unmodified payload',
        count(AiClient::$payloads) === 1 && $entropyReply === ['intent'=>'question','parameters'=>[],'reply'=>'fixture response']
        && AiClient::$payloads[0] === ['message'=>'entropy failure fixture','current'=>$nestedCurrent]
        && aiInvocationNoMetadataLeak([AiClient::$instructions, AiClient::$payloads, $entropyReply], []));

} catch (Throwable $e) {
    aiInvocationCheck('captured model payload fixture completes', false);
    echo 'Fixture error: ' . $e->getMessage() . PHP_EOL;
} finally {
    if (is_dir($tmp)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
        rmdir($tmp);
    }
}

echo "\n--------------------------\nTOTAL " . ($passed + $failed) . " | PASS {$passed} | FAIL {$failed}\n";
exit($failed ? 1 : 0);
