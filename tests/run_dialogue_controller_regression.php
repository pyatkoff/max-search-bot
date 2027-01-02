<?php

declare(strict_types=1);

// Isolate real entry/controller/view behavior from the envelope-only checks below.
// Storage, catalog, model responses and transport are synthetic; dialogue decisions use production code.
$dateCityOnly = in_array('--date-city-clarifications-only', $argv ?? [], true);
$departureRetryOnly = in_array('--departure-retry-only', $argv ?? [], true);
$clarificationOnly = in_array('--useful-clarifications-only', $argv ?? [], true);
$overlapOnly = in_array('--overlapping-turn-only', $argv ?? [], true);
$redundantOverlapOnly = in_array('--redundant-fact-overlap-only', $argv ?? [], true);
$jointHandoff = in_array('--compound-handoff-only', $argv ?? [], true);
$jointOnly = $dateCityOnly || $redundantOverlapOnly || $overlapOnly || $clarificationOnly || $departureRetryOnly || $jointHandoff || in_array('--compound-joint-only', $argv ?? [], true);
if ($jointOnly || in_array('--start-parity-fixture', $argv ?? [], true)) {
    $root = dirname(__DIR__);
    $tmp = sys_get_temp_dir() . '/dialogue-start-parity-' . bin2hex(random_bytes(8));
    mkdir($tmp, 0700);
    $chats = [];
    $passed = 0;
    $failed = 0;
    $check = static function (string $name, $actual, $expected) use (&$passed, &$failed): void {
        if ($actual === $expected) { echo 'PASS  ' . $name . PHP_EOL; $passed++; return; }
        echo 'FAIL  ' . $name . ' expected=' . json_encode($expected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            . ' actual=' . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
        $failed++;
    };
    try {
        foreach (['services', 'handlers', 'integrations', 'actions', 'contracts', 'ai'] as $directory) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->getExtension() !== 'php') continue;
                $destination = $tmp . substr($file->getPathname(), strlen($root));
                if (!is_dir(dirname($destination))) mkdir(dirname($destination), 0700, true);
                copy($file->getPathname(), $destination);
            }
        }
        foreach (['project.php', 'maxsearchbaseclass.php', 'DepartureRouteResolver.php', 'DepartureRouteAdvisor.php'] as $name) {
            copy($root . '/' . $name, $tmp . '/' . $name);
        }
        mkdir($tmp . '/resources', 0700);
        copy($root . '/resources/travel_names.json', $tmp . '/resources/travel_names.json');
        copy($root . '/resources/yandex_regions.json', $tmp . '/resources/yandex_regions.json');
        if (is_file($root . '/resources/regional_departure_rules.json')) {
            copy($root . '/resources/regional_departure_rules.json', $tmp . '/resources/regional_departure_rules.json');
        }
        if (is_dir($root . '/resources/yandex_regions')) {
            mkdir($tmp . '/resources/yandex_regions', 0700);
            foreach (glob($root . '/resources/yandex_regions/*.json') ?: [] as $bucket) {
                copy($bucket, $tmp . '/resources/yandex_regions/' . basename($bucket));
            }
        }
        if ($dateCityOnly || $jointHandoff || $departureRetryOnly || $clarificationOnly || $overlapOnly || $redundantOverlapOnly) {
            foreach (['tests/fixtures/channel_post_entry_fixture.php','tests/fixtures/channel_post_registry_fixture.php',
                'migrations/033_channel_post_context.sql','migrations/036_channel_post_member_delivery.sql',
                'migrations/040_channel_post_reconciliation.sql'] as $path) {
                if (!is_dir(dirname($tmp . '/' . $path))) mkdir(dirname($tmp . '/' . $path),0700,true);
                copy($root . '/' . $path,$tmp . '/' . $path);
            }
        }
        // Handoff mode injects SQLite through the existing DB fixture. Other
        // modes reject DB access entirely; neither mode uses an external DB.
        if (!$dateCityOnly && !$jointHandoff && !$departureRetryOnly && !$clarificationOnly && !$overlapOnly && !$redundantOverlapOnly) file_put_contents($tmp . '/services/ConversationDb.php', <<<'PHP'
<?php
class ConversationDb {
    public static function isConfigured(): bool { return false; }
    public static function connection(): PDO { throw new RuntimeException('Fixture forbids database connections'); }
}
PHP
        );
        file_put_contents($tmp . '/services/DiagnosticLogger.php', <<<'PHP'
<?php
class DiagnosticLogger {
    public static array $events = [];
    public static function log(...$args): void { self::$events[] = $args; }
    public static function error(...$args): void { self::$events[] = $args; }
}
PHP
        );
        file_put_contents($tmp . '/services/AiRuntimeLogger.php', <<<'PHP'
<?php
class AiRuntimeLogger {
    public static function debug(string $message): bool { return true; }
    public static function error(string $message): bool { return true; }
}
PHP
        );
        file_put_contents($tmp . '/services/TravelDirectoryRepository.php', <<<'PHP'
<?php
class TravelDirectoryRepository {
    public static bool $includeMinsk = false;
    public static ?array $overrideDepartures = null;
    public static function activeDepartures(): array {
        if (self::$overrideDepartures !== null) return self::$overrideDepartures;
        return array_merge([
            ['id'=>1, 'name'=>'Казань', 'name_genitive'=>'Казани'],
            ['id'=>2, 'name'=>'Ростов-на-Дону', 'name_genitive'=>'Ростова-на-Дону'],
            ['id'=>3, 'name'=>'Минеральные Воды', 'name_genitive'=>'Минеральных Вод'],
            ['id'=>4, 'name'=>'Самара', 'name_genitive'=>'Самары'],
            ['id'=>5, 'name'=>'Москва', 'name_genitive'=>'Москвы'],
            ['id'=>10, 'name'=>'Санкт Город', 'name_genitive'=>'Санкт Города'],
            ['id'=>11, 'name'=>'Санаторный Город', 'name_genitive'=>'Санаторного Города'],
        ], self::$includeMinsk ? [['id'=>100, 'name'=>'Минск', 'name_genitive'=>'Минска']] : []);
    }
}
PHP
        );
        file_put_contents($tmp . '/services/DestinationCatalogRepository.php', <<<'PHP'
<?php
class DestinationCatalogRepository {
    public static array $queries = [];
    public static function query(int $id, array $filter, array $select, int $limit=20): array {
        self::$queries[] = [$id, $filter, $select, $limit];
        if (MaxSearchApi::$canonicalStorage) {
            $rows = $id === 2 ? [
                ['UF_CID'=>1,'UF_NAME'=>'Египет'],['UF_CID'=>4,'UF_NAME'=>'Турция'],['UF_CID'=>47,'UF_NAME'=>'Россия'],
                ['UF_CID'=>991,'UF_NAME'=>'Индонезия'],['UF_CID'=>993,'UF_NAME'=>'Шри-Ланка'],
                ['UF_CID'=>5,'UF_NAME'=>'Вьетнам'],['UF_CID'=>994,'UF_NAME'=>'Китай'],
            ] : ($id === 3 ? [
                ['UF_TID'=>100,'UF_CID'=>47,'UF_NAME'=>'Самара','UF_PARENT_TID'=>0],
                ['UF_TID'=>992,'UF_CID'=>991,'UF_NAME'=>'о. Бали','UF_PARENT_TID'=>0],
                ['UF_TID'=>995,'UF_CID'=>994,'UF_NAME'=>'о. Хайнань','UF_PARENT_TID'=>0],
                ['UF_TID'=>996,'UF_CID'=>4,'UF_NAME'=>'Кемер','UF_PARENT_TID'=>0],
            ] : []);
            return array_values(array_filter($rows,static function(array $row) use($filter): bool {
                foreach ($filter as $key=>$value) {
                    if ($key[0] === '=' && ($row[substr($key,1)] ?? null) != $value) return false;
                    if ($key[0] === '%' && mb_stripos((string)($row[substr($key,1)] ?? ''),(string)$value) === false) return false;
                }
                return true;
            }));
        }
        // If the departure leaks into destination inference, reproduce its
        // plausible Russian resort match instead of silently returning nothing.
        if ($id === 3 && preg_match('/самар/ui', (string)($filter['%UF_NAME'] ?? ''))) {
            return [['UF_TID'=>100, 'UF_CID'=>1, 'UF_NAME'=>'Самара', 'UF_PARENT_TID'=>0]];
        }
        if ($id === 2 && (int)($filter['=UF_CID'] ?? 0) === 1) {
            return [['UF_CID'=>1, 'UF_NAME'=>'Россия']];
        }
        return [];
    }
}
PHP
        );
        file_put_contents($tmp . '/services/AiInvocationService.php', <<<'PHP'
<?php
class AiInvocationService {
    public static array $calls = [];
    public static ?array $answer = null;
    public static $duringInvoke = null;
    public static bool $sol = false;
    public static function solDialogueEligible($chat): bool {
        return self::$sol && ConversationRecorder::solInputId($chat)!==null;
    }
    public static function invoke($route, $chat, $text, $context): array {
        self::$calls[] = [$route, $chat, $text, $context];
        if (self::$duringInvoke !== null) {
            $callback = self::$duringInvoke; self::$duringInvoke = null;
            $callback();
        }
        if (self::$answer !== null) return self::$answer;
        throw new RuntimeException('Fixture forbids external model calls');
    }
}
PHP
        );
        class DialogueStartAiReached extends RuntimeException {}
        require_once $tmp . '/maxsearchbaseclass.php';
        function put_log_out($data): void {}
        class MaxSearchApi extends MaxSearchBase {
            public static $statusStart=64, $statusCityChoose=65, $statusContryChoose=66, $statusAdults=67,
                $statusChild=68, $statusAge=69, $statusStars=70, $statusMeal=71, $statusNights=72,
                $statusDate=73, $statusCheck=74, $statusPhone=75, $statusAi=76;
            public static array $statuses=[], $needs=[], $edits=[], $followups=[], $writes=[], $events=[], $searchIntros=[];
            public static array $aiContexts=[], $missingFields=[], $parameterWrites=[];
            public static string $testBaseDir='';
            public static ?int $resetFailureChat=null;
            public static bool $probeAi=false;
            public static function getLastClaimForChat($chat): array { return ['CODE'=>'fixture-existing-claim']; }
            public static ?int $previewChat=null;
            public static function saveClaim($chat,$data): bool {
                if ($chat!==self::$previewChat || $data!==self::getSavedData($chat)+['NAME'=>'']) {
                    throw new RuntimeException('Fixture forbids legacy claim writes');
                }
                return true;
            }
            public static function getLatestYclid($chat): string { return 'fixture'; }
            public static function queueMetrikaGoal(...$args): bool { return true; }
            public static function answerCallback(...$args): void {}

            public static bool $canonicalStorage=false;
            public static bool $exposeInsertedNeedStatus=false;
            public static ?string $nextPartyFailure=null;
            public static array $lastValues=[];
            public static function statusMap(): array {
                return ['city'=>65,'country'=>66,'adults'=>67,'children'=>68,'child_ages'=>69,
                    'stars'=>70,'meal'=>71,'nights'=>72,'date'=>73];
            }
            public static function getCityByID($id) { return [1=>'Москва',4=>'Самара',5=>'С.Петербург',10=>'Казань',100=>'Минск'][$id] ?? false; }
            public static function getCountryByID($id) { return [1=>'Египет',4=>'Турция',12=>'Шри-Ланка',47=>'Россия',991=>'Индонезия',994=>'Китай'][$id] ?? false; }
            public static function getCountryByName($name) {
                if ($name === 'Китай' && self::$canonicalStorage) return ['ID'=>994,'NAME'=>'Китай'];
                return $name === 'Турция' ? ['ID'=>4,'NAME'=>'Турция'] : false;
            }
            public static function getMealArr(): array { return ['3'=>'Завтрак','7'=>'Всё включено']; }
            public static function saveLastValue($chat,$status,$value): void { self::$lastValues[$chat][$status]=$value; }
            public static function getLastValue($chat,$status) { return self::$lastValues[$chat][$status] ?? false; }

            public static bool $rejectParameters=false, $staleParameterReadback=false;
            public static function cancelToursFollowup($chat): void { unset(self::$followups[$chat]); }
            public static function deleteAllStatus($chat): void {
                if (self::$resetFailureChat === $chat) throw new RuntimeException('Synthetic reset failure');
                unset(self::$statuses[$chat], self::$needs[$chat]);
            }
            public static function setEditMode($chat, $field=''): void { self::$edits[$chat] = $field; }
            public static function getEditMode($chat): string { return self::$edits[$chat] ?? ''; }
            public static function getSavedData($chat): array {
                $needs = self::$needs[$chat] ?? [];
                if (!RuntimeStorage::usesMysql()) return $needs;
                $saved=ConversationStateRepository::savedData(0, $chat, self::$statusStart, self::$statusCheck, self::$statusAge);
                return AiSearchContextService::activeSavedData($saved + $needs, self::statusMap());
            }
            public static function getCurentStatus($chat) { return self::$statuses[$chat] ?? 0; }
            public static function setStatus($chat, $status, $message=false): void {
                self::$writes[] = [$chat, $status]; self::$statuses[$chat] = $status;
            }
            public static function getTrafficMeta($chat): array { return TrafficAttributionService::get(self::$testBaseDir, $chat); }
            public static function getAiSearchContext($chat): array {
                if (self::$canonicalStorage) return AiSearchContextService::contextFromSaved(
                    self::getSavedData($chat),self::statusMap(),[self::class,'getCityByID'],[self::class,'getCountryByID'],
                    PendingMonthStore::requiresClarification($chat));
                return self::$aiContexts[$chat] ?? [];
            }
            public static function getCityByName($text) { return false; }
            public static function getAiMissingFields($chat,bool $forSearch=false): array {
                $missing=self::$canonicalStorage
                    ? AiSearchContextService::missingForCurrentSearch(self::getSavedData($chat),self::statusMap(),null,
                        PendingMonthStore::requiresClarification($chat))
                    : (self::$missingFields[$chat] ?? ['city']);
                return $forSearch?$missing:SourceHandlingService::qualificationMissingFields($chat,$missing);
            }
            public static function applyAiParameters($chat, array $params): array {
                self::$parameterWrites[] = [$chat, $params];
                if (self::$rejectParameters) return [];
                if (self::$canonicalStorage) {
                    $normalized=AiSearchContextService::normalizeParameters($params,
                        static fn($name)=>$name==='Самара'?4:($name==='Минск' && TravelDirectoryRepository::$includeMinsk?100:null),
                        static fn($name)=>['Россия'=>47,'Индонезия'=>991,'Турция'=>4,'Китай'=>994][$name] ?? null,
                        static fn($date)=>NativeDateService::isTodayOrFuture($date));
                    $partyFailure = array_key_exists('adults',$normalized) ? self::$nextPartyFailure : null;
                    if ($partyFailure !== null) self::$nextPartyFailure = null;
                    $partyKeys = array_fill_keys(['adults','children','child_ages'],true);
                    $writeValues = $partyFailure !== null ? array_diff_key($normalized,$partyKeys) : $normalized;
                    if (!self::$staleParameterReadback) {
                        foreach (AiSearchContextService::storageMap(self::statusMap()) as $field=>$status) {
                            if (array_key_exists($field,$writeValues)) {
                                // A newly inserted value row becomes currentStatus in the real repository.
                                if (self::$exposeInsertedNeedStatus && !array_key_exists($status,self::$needs[$chat] ?? [])) {
                                    self::$statuses[$chat]=$status;
                                }
                                if (self::$exposeInsertedNeedStatus) self::$lastValues[$chat][$status]=$writeValues[$field];
                                if (RuntimeStorage::usesMysql()) {
                                    ConversationStateRepository::upsertValue(0,$chat,$status,$writeValues[$field]);
                                }
                                self::$needs[$chat][$status]=$writeValues[$field];
                            }
                        }
                    }
                    return array_fill_keys(array_keys($partyFailure === 'reject' ? $writeValues : $normalized),true);
                }
                if (!self::$staleParameterReadback) {
                    self::$aiContexts[$chat] = array_merge(self::getAiSearchContext($chat), $params);
                    self::$missingFields[$chat] = array_values(array_diff(self::getAiMissingFields($chat), array_keys($params)));
                }
                return array_fill_keys(array_keys($params), true);
            }
            public static function deletePrevMessage(...$args): void {}
            public static function funnelLog($chat, $event, $details=[]): void {
                self::$events[] = [$chat, $event, $details];
                if (self::$probeAi && $event === 'ai_text') throw new DialogueStartAiReached((string)($details['text'] ?? ''));
            }
            public static function scheduleSearchIntroFollowup($chat, $delay=60): bool {
                self::$searchIntros[] = [$chat, $delay]; return true;
            }
            public static function addYclid(...$args): void { throw new RuntimeException('Unexpected legacy attribution write'); }
        }
        define('AI_SHADOW_V2', false);
        MaxSearchApi::$testBaseDir = $tmp;
        require_once $tmp . '/handlers/MaxUpdateHandler.php';
        require_once $tmp . '/handlers/TelegramWebhookHandler.php';
        $config = ['id'=>'anytour', 'messenger'=>['provider'=>'max', 'miniapp_bot_url'=>'https://max.ru/fixture_bot',
            'telegram'=>['source_key'=>'telegram:fixture']], 'state'=>['v2_store_dir'=>'runtime/trip_state']];
        ProjectConfig::resetForTests($config);
        $sent = [];
        $sendOk = true;
        $maxMessenger = new MaxMessengerAdapter(
            static function ($chat, string $text) use (&$sent, &$sendOk): bool {
                $sent[] = ['chat'=>$chat, 'text'=>$text, 'buttons'=>[]]; return $sendOk;
            },
            static function ($chat, string $text, array $buttons) use (&$sent, &$sendOk): bool {
                $sent[] = ['chat'=>$chat, 'text'=>$text, 'buttons'=>$buttons]; return $sendOk;
            }, 'ai', null, false
        );
        $telegramMessenger = new TelegramMessengerAdapter(
            static function (string $method, array $payload) use (&$sent, &$sendOk): bool {
                if ($method !== 'sendMessage') throw new RuntimeException('Unexpected Telegram transport method ' . $method);
                $markup = json_decode((string)($payload['reply_markup'] ?? '{}'), true);
                $sent[] = ['chat'=>$payload['chat_id'], 'text'=>$payload['text'], 'buttons'=>$markup['inline_keyboard'] ?? []];
                return $sendOk;
            }, 'ai', false
        );
        $chatBase = 8000000000 + random_int(100000, 999999);
        $seed = static function (int $chat) use (&$chats): void {
            $chats[] = $chat;
            MaxSearchApi::$needs[$chat] = [MaxSearchApi::$statusContryChoose=>'4', MaxSearchApi::$statusDate=>'14.12.2030'];
            MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusCheck;
            MaxSearchApi::$edits[$chat] = 'date';
            MaxSearchApi::$followups[$chat] = 'old-followup';
            AiDateHandler::rememberMonth($chat, 12, 2030);
            EditFlowService::captureSnapshot($chat, true);
        };
        $enter = static function (string $platform, int $external, string $payload='') use ($maxMessenger, $telegramMessenger): void {
            if ($platform === 'max') {
                IntegrationRegistry::useMessenger($maxMessenger);
                MaxUpdateHandler::handleStarted(['update_type'=>'bot_started', 'payload'=>$payload, 'user'=>['user_id'=>$external, 'first_name'=>'Synthetic']]);
                return;
            }
            TelegramWebhookHandler::dispatchUpdate(['update_id'=>$external, 'message'=>[
                'message_id'=>1, 'from'=>['id'=>$external, 'first_name'=>'Synthetic'], 'chat'=>['id'=>$external],
                'text'=>'/start' . ($payload !== '' ? ' ' . $payload : ''),
            ]], null, $telegramMessenger);
        };
        if (!$jointOnly) {
        $welcomes = [];
        foreach (['max', 'telegram'] as $index=>$platform) {
            $external = $chatBase + $index;
            $chat = $platform === 'max' ? -$external : $external;
            $seed($chat);
            $check($platform . ' fixture starts with a remembered month', PendingMonthStore::get($chat), ['month'=>12, 'year'=>2030]);
            $before = count($sent); $writesBefore = count(MaxSearchApi::$writes);
            $enter($platform, $external);
            $check($platform . ' organic start sends one welcome', count($sent), $before + 1);
            $welcome = $sent[$before] ?? [];
            unset($welcome['chat']); $welcomes[] = $welcome;
            $check($platform . ' organic start offers the same search actions', array_column(array_merge(...($welcome['buttons'] ?? [])), 'callback_data'), ['ai_start', 'start_search']);
            $check($platform . ' organic start writes only the delivered start state', array_slice(MaxSearchApi::$writes, $writesBefore), [[$chat, MaxSearchApi::$statusStart]]);
            $check($platform . ' organic start clears old trip values', MaxSearchApi::getSavedData($chat), []);
            $check($platform . ' organic start clears edit mode', MaxSearchApi::getEditMode($chat), '');
            $check($platform . ' organic start cancels old followup', isset(MaxSearchApi::$followups[$chat]), false);
            $check($platform . ' organic start clears pending month', PendingMonthStore::get($chat), []);
            $check($platform . ' short day cannot inherit the previous trip month', AiDateHandler::resolvePendingShortDate($chat, '14'), '');
            $check($platform . ' organic start clears previous edit snapshot', EditFlowService::captureSnapshot($chat), []);
            EditFlowService::clearSnapshot($chat);

            // Both real incoming adapters must reach the canonical AI handler before a mode button.
            $phrase = 'Хочу отдохнуть у моря'; $reached = null; $messagesBefore = count($sent);
            MaxSearchApi::$probeAi = true;
            try {
                if ($platform === 'max') {
                    $incoming = MaxIncomingAdapter::fromUpdate(['update_type'=>'message_created', 'message'=>[
                        'sender'=>['user_id'=>$external], 'body'=>['mid'=>'fixture-text', 'text'=>$phrase],
                    ]]);
                    (new IncomingUpdateDispatcher())->dispatch($incoming);
                } else {
                    TelegramWebhookHandler::dispatchUpdate(['update_id'=>$external + 100, 'message'=>[
                        'message_id'=>2, 'from'=>['id'=>$external], 'chat'=>['id'=>$external], 'text'=>$phrase,
                    ]], null, $telegramMessenger);
                }
            } catch (DialogueStartAiReached $e) { $reached = $e->getMessage(); }
            finally { MaxSearchApi::$probeAi = false; }
            $check($platform . ' immediate free text reaches real AI unchanged', $reached, $phrase);
            $check($platform . ' free text needs no intermediate chooser response', count($sent), $messagesBefore);
        }
        $check('MAX and Telegram organic welcome text and buttons match', $welcomes[0], $welcomes[1]);

        }

        // Exercise the real controller/resolver/application/progression route.
        // Stop unmatched turns at the existing AI log boundary before any model call.
        $cityTurn = static function (int $chat, string $platform, string $text, array $context, array $missing, int $status, bool $probeAi = true)
            use (&$chats, &$sent, $maxMessenger, $telegramMessenger): array {
            $chats[] = $chat;
            MaxSearchApi::$statuses[$chat] = $status;
            MaxSearchApi::$aiContexts[$chat] = $context;
            MaxSearchApi::$missingFields[$chat] = $missing;
            if (MaxSearchApi::$canonicalStorage) {
                MaxSearchApi::$needs[$chat] = [MaxSearchApi::$statusStars=>null,MaxSearchApi::$statusMeal=>null];
                MaxSearchApi::applyAiParameters($chat,$context);
            }
            MaxSearchApi::$parameterWrites = [];
            DestinationCatalogRepository::$queries = [];
            AiInvocationService::$calls = [];
            IntegrationRegistry::useMessenger($platform === 'max' ? $maxMessenger : $telegramMessenger);
            $before = count($sent); $eventsBefore = count(MaxSearchApi::$events);
            $reached = null; $handled = null;
            MaxSearchApi::$probeAi = $probeAi;
            try {
                $handled = (new DialogueController())->handleIncomingMessage(IncomingMessage::text(
                    $platform, abs($chat), $chat, 'fixture-city', $text
                ));
            } catch (DialogueStartAiReached $e) { $reached = $e->getMessage(); }
            finally { MaxSearchApi::$probeAi = false; }
            return [
                'handled'=>$handled, 'ai_text'=>$reached,
                'messages'=>array_slice($sent, $before),
                'events'=>array_column(array_slice(MaxSearchApi::$events, $eventsBefore), 1),
                'context'=>MaxSearchApi::getAiSearchContext($chat),
                'missing'=>MaxSearchApi::getAiMissingFields($chat),
                'writes'=>MaxSearchApi::$parameterWrites,
                'destination_queries'=>count(DestinationCatalogRepository::$queries),
                'destination_filters'=>DestinationCatalogRepository::$queries,
                'model_calls'=>AiInvocationService::$calls,
            ];
        };
        if ($dateCityOnly) {
            require_once $tmp . '/tests/fixtures/channel_post_entry_fixture.php';
            [$pdo, $registry, $publications] = createChannelPostEntryFixture();
            $pdo->exec('ALTER TABLE conversations ADD COLUMN is_test INTEGER NOT NULL DEFAULT 0');
            MaxSearchApi::$canonicalStorage = true;
            $year = (int)date('Y') + 2;
            $help = 'Вы указали два города вылета. Какой из них взять для первого подбора?';
            foreach (['Самара или Нет', 'Самара или май', 'Самара либо неизвестно', 'казь или Москвв',
                'не казь, а Самара', 'не Самара или казь', 'казь или Самара?', 'казь или Самара на неделю',
                'казь или Самара или Москва', 'казь или Самара, позовите менеджера', '/start или Самара',
                'SVO или Самара', 'Владик или Самара'] as $other) {
                $check('only a partial departure pair can prompt for a full city: '.$other,
                    DepartureCityResolver::resolveFieldAlternatives($other), []);
            }
            $recordingMessenger=static function(string $platform,callable $onSend): MessengerInterface {
                if ($platform==='max') return new MaxMessengerAdapter($onSend,$onSend);
                return new TelegramMessengerAdapter(
                    static fn(string $method,array $payload): bool => $onSend($payload['chat_id'],$payload['text'],
                        json_decode($payload['reply_markup']??'{}',true)['inline_keyboard']??[]));
            };
            $native = static function (string $platform, int $user, int $mid, string $text, ?callable $onSend=null) use ($maxMessenger, $telegramMessenger, $recordingMessenger): void {
                $messenger=$onSend ? $recordingMessenger($platform,$onSend) : ($platform==='max'?$maxMessenger:$telegramMessenger);
                IntegrationRegistry::useMessenger($messenger);
                if ($platform === 'max') {
                    (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                        'update_type'=>'message_created', 'message'=>['sender'=>['user_id'=>$user],
                            'body'=>['mid'=>(string)$mid, 'text'=>$text]],
                    ]));
                } else {
                    TelegramWebhookHandler::dispatchUpdate(['update_id'=>$mid, 'message'=>[
                        'message_id'=>$mid, 'from'=>['id'=>$user], 'chat'=>['id'=>$user, 'type'=>'private'], 'text'=>$text,
                    ]], null, $messenger);
                }
            };
            $mid = 960000;
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+850+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                $intent=SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($intent['token']??''),'callback_id'=>'date-city.'.$user,
                    'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $cityNeeds=[66=>'4',70=>'4',71=>'7',72=>'8',73=>'17.12.'.$year];
                MaxSearchApi::$needs[$chat]=$cityNeeds; MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                $partialHelp = 'Какой город вылета проверить первым? Напишите «Самара» или полное название другого города.';
                foreach (['Самара или Минеральные Воды'=>$help, 'из Самары либо из Минеральных Вод'=>$help,
                    'казь или Самара'=>$partialHelp, 'из Самары либо из Москвв'=>$partialHelp,
                    'Самара или КАЗЬ.'=>$partialHelp] as $text=>$expected) {
                    $sentBefore=count($sent); MaxSearchApi::$parameterWrites=[]; AiInvocationService::$calls=[];
                    DestinationCatalogRepository::$queries=[];
                    $native($platform,$user,++$mid,$text);
                    $check($platform.' alternate departures ask one clear choice: '.$text,
                        array_column(array_slice($sent,$sentBefore),'text'),[$expected]);
                    $check($platform.' alternatives do not alter any trip need',MaxSearchApi::getSavedData($chat),$cityNeeds);
                    $check($platform.' alternatives do not infer a destination or invoke the model',
                        [DestinationCatalogRepository::$queries,AiInvocationService::$calls,MaxSearchApi::$parameterWrites],[[],[],[]]);
                }
                $check($platform.' alternatives neither assign nor queue a manager',
                    [(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
                     $pdo->query("SELECT manager_id FROM conversations WHERE id={$id}")->fetchColumn()],[0,null]);
                // A missing city alone cannot tell us what "any" refers to. Mirror the
                // actual preceding bot prompt and a distinct, earlier post entry.
                $pdo->prepare("UPDATE post_entries SET created_at='2025-01-01 00:00:00' WHERE conversation_id=?")->execute([$id]);
                $cityPrompt=MissingFieldQuestionService::question('city');
                foreach (['Казань, Самара, Москва','из Казани / из Самары или из Москвы',
                    'Казань или Самара или Москва','Без разницы','Мне неважно','Из любого города'] as $i=>$answer) {
                    $check($platform.' recorded departure prompt '.$i,ConversationRecorder::outbound($platform,$chat,$cityPrompt),true);
                    $before=count($sent);
                    MaxSearchApi::$parameterWrites=[]; AiInvocationService::$calls=[]; DestinationCatalogRepository::$queries=[];
                    $native($platform,$user,++$mid,$answer);
                    $reply=end($sent)['text']??'';
                    $check($platform.' acknowledge flexibility and explain the first search '.$i,
                        [count($sent)-$before,$reply!==$cityPrompt,str_contains($reply,'один город'),
                         str_contains($reply,'«Позвать менеджера»'),str_contains($reply,'Казань, Самара, Москва'),
                         str_contains($reply,'нет предпочтений')],
                        [1,true,true,true,$i<3,$i>=3]);
                    $check($platform.' no defaults, extractions or invented manager assignment '.$i,
                        [MaxSearchApi::getSavedData($chat),DestinationCatalogRepository::$queries,
                         AiInvocationService::$calls,MaxSearchApi::$parameterWrites,
                         (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn()],
                        [$cityNeeds,[],[],[],0]);
                }
                foreach ([$cityPrompt, 'Из какого города вам удобно вылететь?', 'Откуда вы вылетаете?',
                    'Из какого города планируете вылет? Можно выбрать один из этих вариантов или написать другой город.'] as $i=>$prompt) {
                    ConversationRecorder::outbound($platform,$chat,$prompt);
                    $before=count($sent);
                    MaxSearchApi::$parameterWrites=[]; AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,'Казань, Минеральные Воды, Самара');
                    $choice=end($sent)['text']??'';
                    $check($platform.' actual city prompt recognises multiword names '.$i,
                        [count($sent)-$before,str_contains($choice,'Казань, Минеральные Воды, Самара')],[1,true]);
                    // Two inbound updates can be recorded before the first clarification is sent.
                    if ($i!==1) ConversationRecorder::outbound($platform,$chat,$choice);
                    $native($platform,$user,++$mid,'Без разницы');
                    $reply=end($sent)['text']??'';
                    $check($platform.' flexibility applies only to the listed cities '.$i,
                        [count($sent)-$before,str_contains($reply,'Казань, Минеральные Воды, Самара'),
                         str_contains($reply,'нет предпочтений'),str_contains($reply,'«Позвать менеджера»'),
                         str_contains($reply,'?'),MaxSearchApi::getSavedData($chat),AiInvocationService::$calls,
                         MaxSearchApi::$parameterWrites],[2,true,true,true,false,$cityNeeds,[],[]]);
                }
                foreach (['Самара, @Казань','Самара, не Казань','Казань, Казань','Самара, Москва 25.11',
                    'Самара, SVO','Самара, Москва?','Казань или Самара, позвать менеджера','Москва, без перелёта'] as $bad) {
                    $check($platform.' reject non-list or ambiguous input '.$bad,DepartureCityResolver::flexibleAnswer($bad),null);
                }
                ConversationRecorder::outbound($platform,$chat,MissingFieldQuestionService::question('country'));
                AiInvocationService::$answer=['intent'=>'question','parameters'=>[],'reply'=>'Synthetic question route'];
                $before=count($sent);
                $native($platform,$user,++$mid,'Без разницы');
                $check($platform.' no departure inference after a different question',
                    array_column(array_slice($sent,$before),'text'),['Synthetic question route']);
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                $sentBefore=count($sent);
                $native($platform,$user,++$mid,'Самара');
                $check($platform.' scalar departure still uses the existing next field',
                    array_column(array_slice($sent,$sentBefore),'text'),[MissingFieldQuestionService::question('adults')]);
                $check($platform.' scalar departure keeps the destination',
                    [MaxSearchApi::getAiSearchContext($chat)['city']??null,MaxSearchApi::getAiSearchContext($chat)['country']??null],['Самара','Турция']);
                AiInvocationService::$answer=['intent'=>'question','parameters'=>[],'reply'=>'Synthetic question route'];
                AiInvocationService::$calls=[]; $sentBefore=count($sent);
                $native($platform,$user,++$mid,'Самара или Минеральные Воды');
                $check($platform.' another missing field keeps the existing interpretation route',
                    [array_column(array_slice($sent,$sentBefore),'text'),count(AiInvocationService::$calls)],[['Synthetic question route'],1]);

                // Sequential native inputs, not the accepted overlapping-turn scenario.
                MaxSearchApi::$needs[$chat]=[66=>'4',67=>'2',68=>'0',70=>'4',71=>'7',72=>'8'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                $native($platform,$user,++$mid,'16-18 июля '.$year);
                $check($platform.' a range first requires one confirmed departure date',
                    PendingMonthStore::requiresClarification($chat),true);
                $sentBefore=count($sent);
                $native($platform,$user,++$mid,'17 12 '.$year);
                $check($platform.' complete spaced date is saved before asking departure city',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,PendingMonthStore::get($chat)],
                    ['17.12.'.$year,[]]);
                $check($platform.' complete date asks only the still missing city',
                    array_column(array_slice($sent,$sentBefore),'text'),[MissingFieldQuestionService::question('city')]);
                $sentBefore=count($sent);
                $native($platform,$user,++$mid,'Самара');
                $check($platform.' city answer keeps the confirmed date and independent needs',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,
                     MaxSearchApi::getAiSearchContext($chat)['country']??null,
                     MaxSearchApi::getAiSearchContext($chat)['adults']??null,
                     MaxSearchApi::getAiSearchContext($chat)['nights']??null],['17.12.'.$year,'Турция',2,'8']);
                $check($platform.' completed needs reach one canonical handoff without repeating date',
                    [(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
                     count(array_slice($sent,$sentBefore)),str_contains(implode(' ',array_column(array_slice($sent,$sentBefore),'text')),'Какая ориентировочная дата вылета')],[1,1,false]);
            }

            // Acknowledging a pair of dates does not identify a departure city or choose a period.
            V2FeatureGate::resetForTests(['ai_v2'=>['manager_request'=>true]]);
            AiInvocationService::$sol=true;
            AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
            $from="28.12.$year"; $to='06.01.'.($year+1);
            $period=['from'=>$from,'to'=>$to,'kind'=>'undecided'];
            foreach (['max','telegram'] as $index=>$platform) {
                foreach ([
                    ['dates','Позвать',true],['city','Позвать',true],['period buttons','Позвать',true],
                    ['source start button','Позвать',true],['silent restart','Позвать',false],
                    ['no offer','Позвать',false],['later reply','Позвать',false],['expired offer','Позвать',false],
                    ['negation','Не позвать',false],['question','Позвать?',false],
                    ['city comparison','Позвать менеджера',true],['flexible city','Позвать',true],
                    ['full negation','Не позвать менеджера',false],['full question','Позвать менеджера?',false],
                ] as $case=>[$scenario,$request,$shouldQueue]) {
                    $user=$chatBase+2050+2*$case+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                    $buttonOffer=in_array($scenario,['period buttons','source start button'],true);
                    $cityOffer=in_array($scenario,['city comparison','flexible city'],true);
                    $enter($platform,$user,($buttonOffer||$cityOffer)?$publications[$platform]['start_payload']:'');
                    if ($buttonOffer||$cityOffer) {
                        $intent=SourceHotelIntentService::current(ConversationControlService::statusByChat($platform,$chat)['id']);
                        (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                            'callback_data'=>'hotel_intent_same:'.$intent['token'],'callback_id'=>'date.offer.'.(++$mid),
                            'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                    }
                    $seed=[66=>'4',67=>'2',68=>'0',70=>'4',71=>'7',72=>'9'];
                    MaxSearchApi::$needs[$chat]=$seed;
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    $label=$platform.' «'.$request.'» ('.$scenario.')';
                    if ($scenario==='dates') {
                        ConversationRecorder::inbound(IncomingMessage::text($platform,$user,$chat,(string)++$mid,'Тур в Турцию'));
                        $check($platform.' date question is recorded before the interval',
                            ConversationRecorder::outbound($platform,$chat,MissingFieldQuestionService::question('date')),true);
                        foreach (["$from - $to",'Верно!'] as $text) {
                            $before=count($sent);
                            $native($platform,$user,++$mid,$text);
                            $reply=end($sent)['text'];
                            $check($platform.' both date meanings remain open after '.$text,
                                [count($sent)-$before,PendingMonthStore::get($chat)['departure_choice']??null,
                                 MaxSearchApi::getSavedData($chat),str_contains($reply,'Даты поездки'),
                                 str_contains($reply,'Любой вылет'),str_contains($reply,'Позвать менеджера'),
                                 str_contains($reply,$from),str_contains($reply,$to),str_contains($reply,'город'),
                                 ConversationRecorder::outbound($platform,$chat,$reply)],
                                [1,$period,$seed,true,true,true,true,true,false,true]);
                        }
                    } elseif ($cityOffer) {
                        $id=(int)ConversationControlService::statusByChat($platform,$chat)['id'];
                        $pdo->prepare("UPDATE post_entries SET created_at='2025-01-01 00:00:00' WHERE conversation_id=?")->execute([$id]);
                        MaxSearchApi::$needs[$chat][73]=$from;
                        ConversationRecorder::outbound($platform,$chat,MissingFieldQuestionService::question('city'));
                        $native($platform,$user,++$mid,'Казань, Самара, Минеральные Воды');
                        ConversationRecorder::outbound($platform,$chat,end($sent)['text']);
                        if ($scenario==='flexible city') {
                            $native($platform,$user,++$mid,'Нам всё равно');
                            ConversationRecorder::outbound($platform,$chat,end($sent)['text']);
                        }
                        $check($label.' comparison stays optional until an explicit request',
                            [str_contains(end($sent)['text'],'Казань, Самара, Минеральные Воды'),
                             ConversationControlService::statusByChat($platform,$chat)['status'],
                             MaxSearchApi::getSavedData($chat)],[true,'ai',$seed+[73=>$from]]);
                    } elseif ($buttonOffer) {
                        // Mirror real button metadata. The text alone contains no invitation.
                        $offers=[];
                        $capture=static function($destination,string $text,array $buttons=[]) use (&$offers): bool {
                            $offers[]=[str_contains($text,'Позвать менеджера'),end($buttons)[0]['text']??null];
                            return true;
                        };
                        if ($scenario==='period buttons') {
                            $native($platform,$user,++$mid,"$from - $to",$capture);
                        } else {
                            MaxSearchApi::$needs[$chat][73]=$from;
                            IntegrationRegistry::useMessenger($recordingMessenger($platform,$capture));
                            DialogueView::sourceQualificationStart($chat,['city']);
                        }
                        $check($label.' has a button-only invitation',$offers,[[false,'Позвать менеджера']]);
                    } elseif ($scenario!=='no offer') {
                        MaxSearchApi::$needs[$chat][73]=$from;
                        $before=count($sent);
                        $native($platform,$user,++$mid,'Минск');
                        $check($label.' has a real city recovery prompt',
                            [array_column(array_slice($sent,$before),'text'),ConversationRecorder::outbound($platform,$chat,end($sent)['text'])],
                            [[MissingFieldQuestionService::question('city',['unresolved_city'=>true])],true]);
                        if ($scenario==='later reply') {
                            $check($label.' records the intervening message',ConversationRecorder::outbound($platform,$chat,'Что ещё уточнить?'),true);
                        }
                        if ($scenario==='silent restart') {
                            $check($label.' records a new start without a message',
                                ConversationRecorder::eventByChat($platform,$chat,'bot_started',[],'system'),true);
                        }
                        if ($scenario==='expired offer') {
                            $id=(int)ConversationControlService::statusByChat($platform,$chat)['id'];
                            $last=$pdo->query("SELECT id,metadata_json FROM messages WHERE conversation_id={$id} ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                            $metadata=json_decode($last['metadata_json'],true);
                            $stale=$pdo->prepare("UPDATE messages SET metadata_json=? WHERE id=? AND direction='outbound'");
                            $stale->execute([json_encode(ConversationRecordClock::stamp($metadata,time()-1801)),$last['id']]);
                            $check($label.' exceeds the 30 minute window',$stale->rowCount(),1);
                        }
                    }
                    // Inspect the persisted queue at the transport boundary, before confirming to the customer.
                    $sends=[];
                    $onSend=static function($destination,string $text) use (&$sends,$platform): bool {
                        $sends[]=[(int)$destination,ConversationControlService::statusByChat($platform,$destination)['status']??null,
                            str_contains($text,'Запрос передан менеджеру')];
                        return true;
                    };
                    AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,$request,$onSend);
                    $status=ConversationControlService::statusByChat($platform,$chat);
                    $id=(int)$status['id'];
                    $eventCount=static fn(string $type): int => (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='{$type}'")->fetchColumn();
                    if (!$shouldQueue) {
                        $check($label.' does not queue or confirm',
                            [$status['status'],$eventCount('manager_request'),$eventCount('waiting_manager'),in_array(true,array_column($sends,2),true)],
                            ['ai',0,0,false]);
                        continue;
                    }
                    $check($label.' queues before confirmation via ManagerAction',
                        [$sends,$status['status'],$eventCount('manager_request'),$eventCount('waiting_manager'),
                         in_array([$chat,'manager_request',['source'=>'ai_v2_action']],MaxSearchApi::$events,true),AiInvocationService::$calls],
                        [[[$chat,'waiting_manager',true]],'waiting_manager',1,1,true,[]]);
                    $native($platform,$user,++$mid,'Позвать',$onSend);
                    $check($label.' is not repeated',[$eventCount('manager_request'),$eventCount('waiting_manager'),count($sends)],[1,1,1]);
                }
            }
            AiInvocationService::$sol=false;
            V2FeatureGate::resetForTests();

            // Organic MAX and Telegram: explicit flexibility is not a date
            // selection or permission to substitute an invented departure.
            foreach (['max', 'telegram'] as $index=>$platform) {
                $user=$chatBase+920+$index;
                $chat=$platform==='max' ? -$user : $user;
                $chats[]=$chat;
                $enter($platform, $user);
                $seed=[65=>'4',66=>'1',67=>'2',68=>'0',70=>'4',71=>'7',72=>'8'];
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                $before=count($sent);
                $native($platform,$user,970000+$index*100,'Февраль 2030, любой день');
                $check($platform.' flexible month asks for approximate search anchor, not an exact commitment',
                    array_column(array_slice($sent,$before),'text'),
                    [MissingFieldQuestionService::question('date',['flexible_month'=>true])]);
                $check($platform.' flexible month preserves previously accepted needs',MaxSearchApi::getSavedData($chat),$seed);
                $check($platform.' flexible month stores no made-up date',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,PendingMonthStore::get($chat)],
                    [null,['month'=>2,'year'=>2030]]);
                $check($platform.' flexible month never invokes model',count(AiInvocationService::$calls),0);
                $before=count($sent);
                $native($platform,$user,970001+$index*100,'Без разницы');
                $check($platform.' repeated flexibility does not trigger the old date loop',
                    array_column(array_slice($sent,$before),'text'),
                    [MissingFieldQuestionService::question('date',['flexible_month'=>true])]);
                $check($platform.' repeated flexibility still has no date',
                    MaxSearchApi::getAiSearchContext($chat)['date']??null,null);
                $native($platform,$user,970002+$index*100,'середина');
                $check($platform.' accepted approximate date uses the remembered month',
                    MaxSearchApi::getAiSearchContext($chat)['date']??null,'15.02.2030');
                $check($platform.' accepted approximate date clears pending month',
                    PendingMonthStore::get($chat),[]);

                // A month can be the only known preference. A correction to
                // another field does not consent to a model-selected first day.
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$sol=true;
                AiInvocationService::$answer=['_error'=>'synthetic timeout'];
                $before=count($sent);
                $native($platform,$user,970003+$index*100,'Сентябрь');
                $check($platform.' a bare month narrows the question even on timeout',
                    [count($sent)-$before,preg_match('/сентябр/iu',end($sent)['text']),
                        PendingMonthStore::get($chat)['month']??null,MaxSearchApi::getSavedData($chat)],
                    [1,1,9,$seed]);
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['date'=>"01.08.$year"],
                    'sol_dialogue'=>true,'dialogue_style'=>'clarification','question_field'=>'date',
                    'question'=>MissingFieldQuestionService::question('date')];
                $before=count($sent);
                $native($platform,$user,970004+$index*100,"В августе $year");
                $text=end($sent)['text'];
                $check($platform.' named month narrows the question even with a generic model suggestion',
                    [count(AiInvocationService::$calls),count($sent)-$before,preg_match('/август/iu',$text),str_contains($text,'начало'),
                        str_contains($text,'середина'),str_contains($text,'конец'),MaxSearchApi::getSavedData($chat)],
                    [1,1,1,true,true,true,$seed]);
                AiInvocationService::$calls=[];
                $before=count($sent);
                $native($platform,$user,970005+$index*100,'Точнее пока не знаю');
                $check($platform.' not knowing a day neither means any date nor requires an immediate answer',
                    [count($sent)-$before,str_contains(end($sent)['text'],'позже'),str_contains(end($sent)['text'],'?'),
                        MaxSearchApi::getSavedData($chat),AiInvocationService::$calls],[1,true,false,$seed,[]]);
                $before=count($sent);
                $native($platform,$user,970006+$index*100,'Россия');
                $text=end($sent)['text'];
                $check($platform.' changing only the destination keeps the month and allows a later day',
                    [count($sent)-$before,str_contains($text,'Россия'),preg_match('/август/iu',$text),
                        str_contains($text,'?'),MaxSearchApi::getAiSearchContext($chat)['country'],
                        PendingMonthStore::get($chat),MaxSearchApi::getAiMissingFields($chat)],
                    [1,true,1,false,'Россия',['month'=>8,'year'=>$year],['date']]);
                AiInvocationService::$calls=[];
                $native($platform,$user,970007+$index*100,'11 ночей');
                $check($platform.' a model guess during a duration correction cannot select a day',
                    [count(AiInvocationService::$calls),MaxSearchApi::getAiSearchContext($chat)['nights'],
                        PendingMonthStore::get($chat),MaxSearchApi::getAiMissingFields($chat)],
                    [1,'11',['month'=>8,'year'=>$year],['date']]);
                // A missing breakdown can come before date in the same trip.
                $beforeParty=MaxSearchApi::$needs[$chat];
                unset(MaxSearchApi::$needs[$chat][67],MaxSearchApi::$needs[$chat][68]);
                AiInvocationService::$calls=[];
                $native($platform,$user,970021+$index*100,'12 ночей');
                $check($platform.' an earlier missing field does not let the model choose a day',
                    [count(AiInvocationService::$calls),MaxSearchApi::getAiSearchContext($chat)['nights'],
                        PendingMonthStore::get($chat),MaxSearchApi::getAiMissingFields($chat)],
                    [1,'12',['month'=>8,'year'=>$year],['adults','children','date']]);
                MaxSearchApi::$needs[$chat]=$beforeParty;
                AiDateHandler::rememberMonth($chat,8,$year);
                AiInvocationService::$sol=false;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                $before=count($sent);
                $native($platform,$user,970008+$index*100,'4 взрослых');
                $check($platform.' party correction does not reopen the initial date question',
                    [count($sent)-$before,preg_match('/август/iu',end($sent)['text']),str_contains(end($sent)['text'],'?'),
                        MaxSearchApi::getAiSearchContext($chat)['adults'],MaxSearchApi::getAiMissingFields($chat)],
                    [1,1,false,4,['date']]);
                $native($platform,$user,970009+$index*100,'18');
                $check($platform.' a later short day completes the remembered month and corrected trip',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,PendingMonthStore::get($chat),
                        MaxSearchApi::getAiSearchContext($chat)['country'],MaxSearchApi::getAiSearchContext($chat)['adults']],
                    ["18.08.$year",[],'Россия',4]);
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $before=count($sent);
                $native($platform,$user,970020+$index*100,'Точнее пока не знаю');
                $check($platform.' a deferral without a month cannot confirm a previous month',
                    array_column(array_slice($sent,$before),'text'),[MissingFieldQuestionService::question('date')]);

                $savedReply=AiInvocationService::$answer;
                AiInvocationService::$sol=true;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['date'=>"13.08.$year",'nights'=>'13'],'sol_dialogue'=>true];
                foreach (['nights'=>'29-31','date'=>'12–15?','unknown month'=>'12–15'] as $field=>$pair) {
                    MaxSearchApi::$needs[$chat]=$seed;
                    if ($field==='nights') unset(MaxSearchApi::$needs[$chat][72]);
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    if ($field!=='unknown month') AiDateHandler::rememberMonth($chat,8,$year);
                    $unchanged=[MaxSearchApi::$needs[$chat],PendingMonthStore::get($chat)];
                    $native($platform,$user,++$mid,$pair);
                    $check($platform.' no midpoint for an unconfirmed range while asking '.$field,
                        [MaxSearchApi::$needs[$chat],PendingMonthStore::get($chat)],$unchanged);
                    AiDateHandler::clear($chat);
                }
                AiInvocationService::$sol=false;
                AiInvocationService::$answer=$savedReply;
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                // A number in the departure slot is incomplete, not a new party size.
                foreach (['17','3','3.','3?'] as $day) {
                    $before=count($sent);
                    AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,$day);
                    $reply=end($sent)['text'];
                    $check($platform.' narrow a day without month instead of repeating the date question '.$day,
                        [count($sent)-$before,str_contains($reply,rtrim($day,'.?')),str_contains($reply,'месяц'),
                         MaxSearchApi::getSavedData($chat),PendingMonthStore::get($chat),AiInvocationService::$calls],
                        [1,true,true,$seed,[],[]]);
                }
                $native($platform,$user,++$mid,"03.06.$year");
                $check($platform.' explicit departure completes the incomplete date',
                    MaxSearchApi::getAiSearchContext($chat)['date']??null,"03.06.$year");

                MaxSearchApi::$needs[$chat]=$seed;
                unset(MaxSearchApi::$needs[$chat][72]);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                $before=count($sent);
                $native($platform,$user,++$mid,"11–13 сентября $year вылет");
                $native($platform,$user,++$mid,'8');
                $sequence=implode(' ',array_column(array_slice($sent,$before),'text'));
                $check($platform.' an explicit departure window survives the nights answer without asking about return',
                    [PendingMonthStore::get($chat)['departure_choice']??null,
                     MaxSearchApi::getAiSearchContext($chat)['nights']??null,
                     str_contains($sequence,'вернуться'),str_contains($sequence,'первого просмотра'),AiInvocationService::$calls],
                    [['from'=>"11.09.$year",'to'=>"13.09.$year",'kind'=>'window'],'8',false,true,[]]);
                $native($platform,$user,++$mid,'12');
                $check($platform.' first search can use an interior day',
                    MaxSearchApi::getAiSearchContext($chat)['date']??null,"12.09.$year");

                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                PendingMonthStore::clear($chat);
                AiInvocationService::$calls=[];
                $before=count($sent);
                $native($platform,$user,970010+$index*100,'с 5 по 7 июля 2030');
                $check($platform.' a named interval asks whether the last day is a return',
                    [count($sent)-$before, str_contains(end($sent)['text'],'вернуться 07.07.2030'),
                     str_contains(end($sent)['text'],'с 05.07.2030 по 07.07.2030')], [1,true,true]);
                $check($platform.' date interval preserves needs and no date',
                    MaxSearchApi::getSavedData($chat),$seed);
                $check($platform.' date interval retains scoped clarification',
                    PendingMonthStore::get($chat),['month'=>0,'year'=>0,'requires_clarification'=>true,
                        'departure_choice'=>['from'=>'05.07.2030','to'=>'07.07.2030','kind'=>'undecided']]);
                $before=count($sent);
                $native($platform,$user,970011+$index*100,'Без разницы');
                $check($platform.' range flexibility retains accurate recovery',
                    [count($sent)-$before, str_contains(end($sent)['text'],'с 05.07.2030 по 07.07.2030'),
                     str_contains(end($sent)['text'],'первого просмотра')], [1,true,true]);
                $native($platform,$user,970012+$index*100,'6');
                $check($platform.' named range accepts an explicitly chosen day',
                    MaxSearchApi::getAiSearchContext($chat)['date']??null,'06.07.2030');
                $check($platform.' range does not invoke the model or invent a manager handoff',
                    count(AiInvocationService::$calls),0);

                // The day numbers refer to the pending endpoints, not a new month or a preview.
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                PendingMonthStore::clear($chat);
                $native($platform,$user,++$mid,"03.09.$year — 08.09.$year");
                $interval=['from'=>"03.09.$year",'to'=>"08.09.$year"];
                $native($platform,$user,++$mid,'Вылет с 3 до 9');
                $check($platform.' a changed day cannot confirm the old departure window',
                    [PendingMonthStore::get($chat)['departure_choice']??null,MaxSearchApi::getSavedData($chat)],
                    [$interval+['kind'=>'undecided'],$seed]);
                $before=count($sent);
                $native($platform,$user,++$mid,$platform==='max'?'Вылет с 3 до 8':'Вылет с 03 по 08.');
                $check($platform.' matching short departure bounds advance to preview without a guessed date',
                    [PendingMonthStore::get($chat)['departure_choice']??null,MaxSearchApi::getSavedData($chat),
                     count($sent)-$before,str_contains(end($sent)['text'],'первого просмотра'),
                     str_contains(end($sent)['text'],'Даты поездки'),AiInvocationService::$calls],
                    [$interval+['kind'=>'window'],$seed,1,true,false,[]]);

                // A bare number could be a day or duration. Explain how to
                // choose instead of replaying the question for every reply.
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"с 5 по 9 июля $year");
                $first=end($sent)['text'];
                foreach (['1'=>'Даты поездки','2'=>'Любой вылет'] as $number=>$label) {
                    $before=count($sent);
                    $native($platform,$user,++$mid,(string)$number);
                    $reply=end($sent)['text'];
                    $check($platform.' a possible option gets an actionable text alternative: '.$number,
                        [count($sent)-$before,$reply!==$first,str_contains($reply,"напишите «{$label}»"),
                         str_contains($reply,'Позвать менеджера'),MaxSearchApi::getSavedData($chat),
                         PendingMonthStore::get($chat)['departure_choice']['kind']??null],
                        [1,true,true,true,$seed,'undecided']);
                }
                foreach ([6,7,8,9] as $number) {
                    $before=count($sent);
                    $native($platform,$user,++$mid,(string)$number);
                    $reply=end($sent)['text'];
                    $check($platform.' ambiguous number gets a usable correction and no guess: '.$number,
                        [count($sent)-$before,$reply!==$first,str_contains($reply,"«Только {$number}»"),
                         str_contains($reply,'Позвать менеджера'),MaxSearchApi::getSavedData($chat),
                         PendingMonthStore::get($chat)['departure_choice']['kind']??null],
                        [1,true,true,true,$seed,'undecided']);
                }
                $native($platform,$user,++$mid,'Только 9');
                $check($platform.' explicit follow-up alone releases the exact departure',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,PendingMonthStore::get($chat),AiInvocationService::$calls],
                    ["09.07.$year",[],[]]);

                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                $native($platform,$user,++$mid,"Хотим отдохнуть с 5 по 9 июля $year, на 7 ночей");
                $check($platform.' embedded interval keeps both endpoints and the independent duration',
                    [MaxSearchApi::getAiSearchContext($chat)['nights']??null,
                     PendingMonthStore::get($chat)['departure_choice']??null,
                     str_contains(end($sent)['text'],'Даты поездки'),str_contains(end($sent)['text'],'Любой вылет')],
                    ['7',['from'=>"05.07.$year",'to'=>"09.07.$year",'kind'=>'undecided'],true,true]);
                $first=end($sent)['text'];
                $native($platform,$user,++$mid,'На 9 ночей');
                $check($platform.' a labelled duration correction is saved without repeating the original question',
                    [MaxSearchApi::getAiSearchContext($chat)['nights']??null,end($sent)['text']!==$first,
                     str_contains(end($sent)['text'],'9'),str_contains(end($sent)['text'],'Даты поездки'),
                     str_contains(end($sent)['text'],'Любой вылет'),str_contains(end($sent)['text'],'Позвать менеджера')],
                    ['9',true,true,true,true,true]);
                $native($platform,$user,++$mid,'Можно в любой день');
                $check($platform.' clarified window excludes a guessed day and asks for a preview',
                    [PendingMonthStore::get($chat)['departure_choice']['kind']??null,
                     MaxSearchApi::getAiMissingFields($chat,true),str_contains(end($sent)['text'],'первого просмотра'),
                     AiInvocationService::$calls],['window',['date'],true,[]]);
                $native($platform,$user,++$mid,'8');
                $check($platform.' preview retains stated year and corrected duration',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,MaxSearchApi::getAiSearchContext($chat)['nights']??null],
                    ["08.07.$year",'9']);

                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"с 5 по 9 июля $year");
                $native($platform,$user,++$mid,"Хотим с 16 по 22 августа $year на 7 ночей");
                $check($platform.' new interval ending in nights replaces both old endpoints',
                    [PendingMonthStore::get($chat)['departure_choice']??null,
                     MaxSearchApi::getAiSearchContext($chat)['nights']??null],
                    [['from'=>"16.08.$year",'to'=>"22.08.$year",'kind'=>'undecided'],'7']);
                MaxSearchApi::$staleParameterReadback=true;
                $native($platform,$user,++$mid,'Можно в любой день, на 8 ночей');
                MaxSearchApi::$staleParameterReadback=false;
                $check($platform.' duration write must be visible before advancing the date choice',
                    [PendingMonthStore::get($chat)['departure_choice']['kind']??null,
                     MaxSearchApi::getAiSearchContext($chat)['nights']??null,end($sent)['text']],
                    ['undecided','7',MissingFieldQuestionService::question('nights')]);
                $native($platform,$user,++$mid,'Можно в любой день, на 8 ночей');
                $check($platform.' clarification and duration in one reply preserve the new interval',
                    [PendingMonthStore::get($chat)['departure_choice']??null,
                     MaxSearchApi::getAiSearchContext($chat)['nights']??null,
                     MaxSearchApi::getAiMissingFields($chat,true),AiInvocationService::$calls],
                    [['from'=>"16.08.$year",'to'=>"22.08.$year",'kind'=>'window'],'8',['date'],[]]);

                // Two numeric endpoints do not establish which day to search.
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['date'=>'10.02.'.$year]];
                AiInvocationService::$calls=[];
                require_once $tmp . '/services/ManagerHandoffContextService.php';
                $brief = static fn() => ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat), [], [], $chat);
                $native($platform,$user,++$mid,"06.03.$year – 16.03.$year");
                $native($platform,$user,++$mid,"06.03.$year");
                $check($platform.' restating the start prompts specifically for the return without choosing a preview',
                    [isset(MaxSearchApi::$needs[$chat][73]),str_contains(end($sent)['text'],"вылет 06.03.$year"),
                     str_contains(end($sent)['text'],'дату возврата')],[false,true,true]);
                $native($platform,$user,++$mid,"Прилет 16.03.$year");
                $check($platform.' an arrival is never written to the outbound filter or sent to the model',
                    [isset(MaxSearchApi::$needs[$chat][73]),MaxSearchApi::getAiMissingFields($chat,true),
                     str_contains($brief(),"Вылет: 06.03.$year, возврат: 16.03.$year"),
                     str_contains(end($sent)['text'],"вернуться нужно 16.03.$year"),end($sent)['buttons'],
                     AiInvocationService::$calls],[false,['date'],true,true,[],[]]);

                PendingMonthStore::clear($chat);
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"04.04.$year – 05.04.$year");
                $native($platform,$user,++$mid,'Любой день вылета');
                $prompt=end($sent)['text'];
                $check($platform.' a flexible day reply confirms the window on the first attempt',
                    [str_contains($brief(),"Вылет: в любой день с 04.04.$year по 05.04.$year"),
                     str_contains($prompt,'одну дату'),str_contains($prompt,'Позвать менеджера'),
                     isset(MaxSearchApi::$needs[$chat][73]),AiInvocationService::$calls],[true,true,true,false,[]]);
                $native($platform,$user,++$mid,'Любой вылет');
                $check($platform.' repeating flexibility explains comparison instead of looping or guessing',
                    [end($sent)['text']!==$prompt,str_contains(end($sent)['text'],'Позвать менеджера'),
                     isset(MaxSearchApi::$needs[$chat][73])],[true,true,false]);
                $native($platform,$user,++$mid,'5');
                require_once $tmp.'/services/TourSearchHandoffService.php';
                $query=TourSearchHandoffService::queryFromSavedData(MaxSearchApi::getSavedData($chat),MaxSearchApi::statusMap());
                $check($platform.' the selected preview alone enters search without narrowing the brief',
                    [$query['dateFrom'],$query['dateTo'],str_contains($brief(),"Вылет: в любой день с 04.04.$year по 05.04.$year"),
                     AiInvocationService::$calls],["$year-04-05","$year-04-05",true,[]]);
                PendingMonthStore::clear($chat);
                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,'10.02.-25.02');
                $check($platform.' an unresolved interval asks the manager to clarify its meaning',
                    str_contains($brief(), 'Уточнить смысл дат'), true);
                $check($platform.' asks for the meaning of the interval before committing a day',
                    [isset(MaxSearchApi::$needs[$chat][73]),str_contains(end($sent)['text'],'вернуться'),
                     str_contains(end($sent)['text'],'любой день')],[false,true,true]);
                $native($platform,$user,++$mid,'В любой день');
                $check($platform.' keeps both endpoints and asks which day to preview',
                    [MaxSearchApi::getAiMissingFields($chat,true),str_contains(end($sent)['text'],'10.02'),
                     str_contains(end($sent)['text'],'25.02'),str_contains(end($sent)['text'],'первого просмотра')],
                    [['date'],true,true,true]);
                $native($platform,$user,++$mid,'17');
                $check($platform.' only the chosen preview day enters the saved search',
                    [substr(MaxSearchApi::$needs[$chat][73]??'',0,5),MaxSearchApi::getAiMissingFields($chat,true),
                     AiInvocationService::$calls],['17.02',[],[]]);
                $check($platform.' the check and manager panel keep the departure window after preview',
                    [str_contains(end($sent)['text'],'в любой день с 10.02.'),str_contains(end($sent)['text'],'по 25.02.'),
                     str_contains($brief(),'Вылет: в любой день с 10.02.'),str_contains($brief(),'по 25.02.'),
                     str_contains($brief(),'Для первого просмотра: 17.02.')],[true,true,true,true,true]);

                MaxSearchApi::$needs[$chat]=$seed+[73=>'01.02.'.$year];
                unset(MaxSearchApi::$needs[$chat][68]);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                $native($platform,$user,++$mid,'Нет, можно и 3 февраля');
                $check($platform.' panel lists two alternatives instead of the original date or an interval',
                    [str_contains($brief(), "Вылет: 01.02.$year или 03.02.$year"),str_contains($brief(), 'дата вылета')],
                    [true,false]);
                $check($platform.' adding another day keeps both choices and the answer about children',
                    [MaxSearchApi::$needs[$chat][73]??null,MaxSearchApi::getAiSearchContext($chat)['children']??null,
                     MaxSearchApi::getAiMissingFields($chat,true),str_contains(end($sent)['text'],'01.02.'.$year.' или 03.02.'.$year)],
                    ['01.02.'.$year,0,['date'],true]);
                $native($platform,$user,++$mid,'2');
                $check($platform.' does not search an intervening day',MaxSearchApi::getAiMissingFields($chat,true),['date']);
                MaxSearchApi::$rejectParameters=true;
                $native($platform,$user,++$mid,'3');
                MaxSearchApi::$rejectParameters=false;
                $check($platform.' failed date write cannot expose the previous search',
                    [MaxSearchApi::getAiMissingFields($chat,true),PendingMonthStore::requiresClarification($chat)],[['date'],true]);
                $native($platform,$user,++$mid,'3');
                $check($platform.' the explicit second date is now the selected date',
                    [MaxSearchApi::$needs[$chat][73]??null,MaxSearchApi::getAiMissingFields($chat,true),AiInvocationService::$calls],
                    ['03.02.'.$year,[],[]]);
                $check($platform.' both alternatives remain visible after choosing the second date',
                    [str_contains($brief(),"Вылет: 01.02.$year или 03.02.$year"),
                     str_contains(end($sent)['text'],"01.02.$year или 03.02.$year")],[true,true]);
                $oldButton=CallbackGeneration::wrap('show_tours',MaxSearchApi::getLastValue($chat,MaxSearchApi::$statusCheck));
                $native($platform,$user,++$mid,"4 или 6 апреля $year");
                $check($platform.' a new pair on the check screen hides the obsolete scalar date',
                    [MaxSearchApi::getAiMissingFields($chat,true),str_contains($brief(),"04.04.$year или 06.04.$year"),
                     str_contains($brief(),'03.02.')],[['date'],true,false]);
                $before=count($sent);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>$oldButton,'callback_id'=>'old.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $check($platform.' stale search button before clarification has no result',
                    [count($sent)-$before, str_contains(end($sent)['text'],"04.04.$year или 06.04.$year"),
                     end($sent)['buttons'], MaxSearchApi::getAiMissingFields($chat,true)],[1,true,[],['date']]);
                $native($platform,$user,++$mid,'6');
                $native($platform,$user,++$mid,'Только 7');
                $check($platform.' only seven replaces both preview alternatives with the same month and year',
                    [MaxSearchApi::$needs[$chat][73]??null,PendingMonthStore::get($chat),
                     str_contains($brief(),"Вылет: 07.04.$year"),str_contains($brief(),'06.04.')],["07.04.$year",[],true,false]);

                MaxSearchApi::$needs[$chat]=$seed;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,'10.02.'.$year.' - 15.02.'.$year);
                $native($platform,$user,++$mid,'Вылет и возвращение');
                $check($platform.' panel separates return from departure',
                    str_contains($brief(), "Вылет: 10.02.$year, возврат: 15.02.$year"), true);
                $check($platform.' conflicting eight nights and return in five days require checking the return',
                    [MaxSearchApi::getAiMissingFields($chat,true),str_contains(end($sent)['text'],'вернуться нужно 15.02.'.$year),
                     end($sent)['buttons']],[['date'],true,[]]);
                $native($platform,$user,++$mid,'Только 16 февраля');
                $check($platform.' panel drops the superseded return after explicit replacement',
                    [str_contains($brief(), "Вылет: 16.02.$year"), str_contains($brief(), '15.02.')], [true,false]);
                $check($platform.' only explicitly replaces the pending window without changing the year',
                    [MaxSearchApi::$needs[$chat][73]??null,PendingMonthStore::get($chat)],['16.02.'.$year,[]]);

                $native($platform,$user,++$mid,"10.02.$year - 25.02.$year");
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'manager_request','callback_id'=>'pending.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $q=$pdo->prepare('SELECT status FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]);
                $check($platform.' manager handoff before clarification carries both dates and hides the old day',
                    [$q->fetchColumn(), str_contains($brief(),"Уточнить смысл дат 10.02.$year и 25.02.$year"),
                     str_contains($brief(),'16.02.'),MaxSearchApi::getAiMissingFields($chat,true)],
                    ['waiting_manager',true,false,['date']]);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'back_check','callback_id'=>'pending.back.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $check($platform.' re-entry before clarification repeats only the unresolved choice',
                    [str_contains(end($sent)['text'],"вернуться 25.02.$year"),end($sent)['buttons']], [true,[]]);

            }
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+958+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                // Only additions strictly within the current wait may be applied,
                // and only if the customer explicitly returns to self-service.
                $back=static function(string $payload) use($platform,&$chat,&$user,&$mid): void {
                    (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                        'callback_data'=>$payload,'callback_id'=>'resume.'.(++$mid),
                        'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                };
                MaxSearchApi::$needs[$chat]=[66=>'4',70=>'4',71=>'7'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"10.02.$year - 25.02.$year");
                $back('manager_request');
                $beforeWait=MaxSearchApi::$needs[$chat];
                $sentBefore=count($sent);
                $native($platform,$user,++$mid,'Любые даты');
                $native($platform,$user,++$mid,'Вылет из Самары');
                $native($platform,$user,++$mid,'2 взрослых, 1 ребёнок 8 лет');
                $native($platform,$user,++$mid,'На 9 ночей');
                $native($platform,$user,++$mid,'А если на 11 ночей?');
                $native($platform,$user,++$mid,'В прошлый раз летали из Москвы');
                $native($platform,$user,++$mid,'В прошлом году ездили в Египет, 3 взрослых');
                $native($platform,$user,++$mid,'Нужен бассейн для ребёнка');
                $native($platform,$user,++$mid,'3');
                $native($platform,$user,++$mid,'Только 3');
                $check($platform.' while waiting additions neither trigger a bot reply nor edit the wizard',
                    [count($sent),MaxSearchApi::$needs[$chat]],[$sentBefore,$beforeWait]);
                $back('back_check');
                $saved=MaxSearchApi::getSavedData($chat);
                $check($platform.' self-service resumes with wait-only additions and no guessed day',
                    [array_map(static fn($k)=>(string)($saved[$k]??''),[65,67,68,69,72]),
                     MaxSearchApi::getAiMissingFields($chat,true),str_contains(end($sent)['text'],'первого просмотра')],
                    [['4','2','1','8','9'],['date'],true]);
                $user=$chatBase+956+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                MaxSearchApi::$needs[$chat]=[65=>'4',66=>'4',67=>'2',68=>'0',70=>'4',71=>'7',72=>'10'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"06.03.$year – 16.03.$year");
                $back('manager_request');
                $sentBefore=count($sent);
                $native($platform,$user,++$mid,"06.03.$year");
                $native($platform,$user,++$mid,"Прилёт 16.03.$year");
                $check($platform.' no bot reply to arrival during handoff',count($sent),$sentBefore);
                $back('back_check');
                $check($platform.' a return confirmed while waiting blocks a one-day search on re-entry',
                    [MaxSearchApi::getAiMissingFields($chat,true),isset(MaxSearchApi::$needs[$chat][73]),
                     str_contains(end($sent)['text'],"Вылет 06.03.$year, вернуться нужно 16.03.$year"),
                     end($sent)['buttons']],[['date'],false,true,[]]);

                $user=$chatBase+960+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                MaxSearchApi::$needs[$chat]=[65=>'4',66=>'4',67=>'2',68=>'1',69=>'8',70=>'4',71=>'7',72=>'9'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"4 или 6 апреля $year");
                $back('manager_request');
                $native($platform,$user,++$mid,'Не из Самары, а из Казани');
                $native($platform,$user,++$mid,'6 апреля');
                $back('back_check');
                $saved=MaxSearchApi::getSavedData($chat);
                $check($platform.' accepts a positive replacement and a named day in the new wait',
                    [array_map(static fn($k)=>(string)($saved[$k]??''),[65,67,68,69,72,73]),
                     MaxSearchApi::getAiMissingFields($chat,true),str_contains(end($sent)['text'],"04.04.$year или 06.04.$year")],
                    [['10','2','1','8','9',"06.04.$year"],[],true]);

                $user=$chatBase+962+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                MaxSearchApi::$needs[$chat]=[65=>'4',66=>'4',67=>'2',68=>'1',69=>'8',70=>'4',71=>'7',72=>'9'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"4 или 6 апреля $year");
                $back('manager_request');
                $native($platform,$user,++$mid,'6 апреля');
                $native($platform,$user,++$mid,'Вылет 5 апреля');
                $back('back_check');
                $check($platform.' a conflicting day during the wait suspends the preview and search',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,MaxSearchApi::getAiMissingFields($chat,true),
                     PendingMonthStore::get($chat)['departure_choice']??null,end($sent)['buttons'],
                     str_contains(end($sent)['text'],"04.04.$year или 06.04.$year")],
                    [null,['date'],['from'=>"04.04.$year",'to'=>"06.04.$year",'kind'=>'either'],[],true]);
                $before=count($sent);
                $native($platform,$user,++$mid,'Только 5 апреля');
                $summary=$sent[$before]??[]; // An optional budget prompt may follow the check.
                $check($platform.' explicit replacement after the conflict releases only the corrected day',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,MaxSearchApi::getAiMissingFields($chat,true),
                     PendingMonthStore::get($chat),str_contains($summary['text']??'',"Вылет 05.04.$year"),
                     str_ends_with($summary['buttons'][0][0]['callback_data']??'','show_tours')],
                    ["05.04.$year",[],[],true,true]);

                foreach (['Вылет 5 апреля','Вылет только 5 апреля','Не 6 апреля, а 5 апреля',
                    'Вернуться нужно 15 апреля','Вылет 31 апреля','Вернуться до 15 апреля'] as $case=>$correction) {
                    $user=$chatBase+964+2*$case+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                    $fixed=in_array($case,[0,4],true);
                    MaxSearchApi::$needs[$chat]=[65=>'4',66=>'4',67=>'2',68=>'1',69=>'8',70=>'4',71=>'7',72=>'9'];
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    $native($platform,$user,++$mid,$fixed?"06.04.$year":"4 или 6 апреля $year");
                    $back('manager_request');
                    if (!$fixed) $native($platform,$user,++$mid,'6 апреля');
                    $native($platform,$user,++$mid,$correction);
                    $back('back_check');
                    $ctx=MaxSearchApi::getAiSearchContext($chat);
                    $blocked=$case>=3;
                    $check($platform.' wait correction keeps trip year or blocks stale search: '.$correction,
                        [$ctx['date']??null,MaxSearchApi::getAiMissingFields($chat,true),empty(end($sent)['buttons'])],
                        [$blocked?null:"05.04.$year",$blocked?['date']:[],$blocked]);
                    if ($case===3 || $case===5) {
                        $brief=ManagerHandoffContextService::build($ctx,[],[],$chat);
                        $return=($case===5?'до ':'')."15.04.$year";
                        $check($platform.' preserves both possible flights and the return condition: '.$correction,
                            [str_contains($brief,"04.04.$year или 06.04.$year"),str_contains($brief,$return),
                             str_contains(end($sent)['text'],$return)],[true,true,true]);
                    }
                }
                // Returning to the summary cancels the previous wait. A new
                // explicit call window is a request, never a trip correction.
                $user=$chatBase+1946+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                MaxSearchApi::$needs[$chat]=[65=>'4',66=>'4',67=>'2',68=>'0',70=>'4',71=>'7',72=>'9'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,"06.04.$year");
                $trip=MaxSearchApi::getAiSearchContext($chat);
                $id=(int)ConversationControlService::statusByChat($platform,$chat)['id'];
                $waits=static fn() => (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id=$id AND event_type='waiting_manager'")->fetchColumn();
                $brief=static fn() => ManagerHandoffContextService::build($trip,
                    $pdo->query("SELECT direction,sender_type,text FROM messages WHERE conversation_id=$id ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
                V2FeatureGate::resetForTests(['ai_v2'=>['manager_request'=>false]]);
                $native($platform,$user,++$mid,'Звонить с 16:00');
                $check($platform.' call requests respect the manager feature gate',$waits(),0);
                V2FeatureGate::resetForTests(['ai_v2'=>['manager_request'=>true]]);
                foreach (['Не звоните после 16:00','Звонить с 16:00 не надо','Звонить с 16:00?','Звонить с 25:60','Вылет после 16:00'] as $other) {
                    $native($platform,$user,++$mid,$other);
                    $check($platform.' no handoff for '.$other,$waits(),0);
                }
                $back('manager_request');
                $back('back_check');
                $check($platform.' return from manager restores the completed summary',
                    [ConversationControlService::statusByChat($platform,$chat)['status'],$waits(),MaxSearchApi::getCurentStatus($chat)],
                    ['ai',1,MaxSearchApi::$statusCheck]);
                $request=$platform==='max'?'Звонить с 16:00.':'Перезвоните после 9:15';
                $before=count($sent);
                AiInvocationService::$calls=[];
                $native($platform,$user,++$mid,$request);
                $reply=end($sent)['text']??'';
                $check($platform.' a call window reopens the queue without a call promise or a price hint',
                    [ConversationControlService::statusByChat($platform,$chat)['status'],$waits(),count($sent)-$before,
                     str_contains($reply,'Запрос передан менеджеру'),str_contains($reply,'Время для звонка: '.($platform==='max'?'с 16:00':'после 9:15').'.'),
                     str_contains($reply,'Параметры пока')||str_contains($reply,'позвонит'),
                     MaxSearchApi::getAiSearchContext($chat),AiInvocationService::$calls],
                    ['waiting_manager',2,1,true,true,false,$trip,[]]);
                $check($platform.' manager sees the original time in the customer note',
                    str_contains($brief(),'Пожелание по связи: '.$request),true);
                $native($platform,$user,++$mid,'Звонить с 17:00');
                $check($platform.' a new window reaches the same queue quietly',
                    [$waits(),count($sent)-$before,str_contains($brief(),'Пожелание по связи: Звонить с 17:00')],[2,1,true]);
                $pdo->prepare("UPDATE conversations SET status='manager',manager_id=7 WHERE id=?")->execute([$id]);
                $native($platform,$user,++$mid,'Не звоните.');
                $owner=ConversationControlService::statusByChat($platform,$chat);
                $check($platform.' the refusal supersedes the call window without changing owner or sending a bot reply',
                    [$owner['status'],(int)$owner['manager_id'],$waits(),count($sent)-$before,str_contains($brief(),'Пожелание по связи: Не звоните.')],
                    ['manager',7,2,1,true]);
                V2FeatureGate::resetForTests();
            }
            // A number alone does not establish which meaning was intended.
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+1940+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.SourceHotelIntentService::current($id)['token'],
                    'callback_id'=>'date.option.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                MaxSearchApi::$needs[$chat]=$complete=[65=>'4',66=>'4',67=>'2',68=>'0',72=>'7'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                $native($platform,$user,++$mid,"с 5 по 9 июля $year");
                $periodPrompt=end($sent);
                $label=$index?'Даты поездки':'Любой вылет';
                $before=count($sent);
                $native($platform,$user,++$mid,$index?'1':'2');
                $reply=end($sent);
                $check($platform.' a possible option gets a precise hint with the same live buttons',
                    [count($sent)-$before,$reply['text']!==$periodPrompt['text'],str_contains($reply['text'],"нажмите «{$label}»"),
                     $reply['buttons']===$periodPrompt['buttons'],count($reply['buttons']),MaxSearchApi::getSavedData($chat),
                     PendingMonthStore::get($chat)['departure_choice']['kind']??null,
                     ConversationControlService::statusByChat($platform,$chat)['status'],AiInvocationService::$calls],
                    [1,true,true,true,3,$complete,'undecided','ai',[]]);
                $native($platform,$user,++$mid,$index?'1-й вариант':'вариант 2');
                $check($platform.' explicit option hands off once, preserving the pair and avoiding a guessed day',
                    [PendingMonthStore::get($chat)['departure_choice']??null,MaxSearchApi::getSavedData($chat),
                     ConversationControlService::statusByChat($platform,$chat)['status'],AiInvocationService::$calls,
                     (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn()],
                    [['from'=>"05.07.$year",'to'=>"09.07.$year",'kind'=>$index?'trip':'window'],$complete,'waiting_manager',[],1]);
            }
            // A real tap clarifies this interval only. No simulated tourist
            // message, date guess, second handoff or stale keyboard effect.
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+1942+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                $tap=static function(string $data) use($platform,$chat,$user,&$mid): void {
                    if ($data==='') return;
                    (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                        'callback_data'=>$data,'callback_id'=>'date.tap.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                };
                $tap('hotel_intent_same:'.SourceHotelIntentService::current($id)['token']);
                MaxSearchApi::$needs[$chat]=[66=>'4',67=>'2',68=>'2',69=>'7, 2',70=>'4',71=>'7',72=>'12'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                $native($platform,$user,++$mid,"с 5 по 9 июля $year");
                $old=end($sent)['buttons'][0][0]['callback_data']??'';
                $native($platform,$user,++$mid,"с 10 по 25 июля $year");
                if ($platform==='max') {
                    $beforeReturn=end($sent)['buttons'][0][0]['callback_data']??'';
                    $link='m2h_'.substr($publications['max']['start_payload'],2).'_'.str_repeat('c',30);
                    MaxUpdateHandler::handleStarted(['update_type'=>'bot_started','payload'=>$link,'timestamp'=>1800000000111,
                        'user'=>['user_id'=>$user,'first_name'=>'Synthetic']]);
                    $new=end($sent)['buttons'][0][0]['callback_data']??'';
                    $check('MAX return refreshes unresolved period buttons and keeps both dates',
                        [$new!=='',$new!==$beforeReturn,str_contains(end($sent)['text'],"10.07.$year"),
                         str_contains(end($sent)['text'],"25.07.$year")],[true,true,true,true]);
                    $tap($beforeReturn);
                }
                $buttons=array_merge(...end($sent)['buttons']);
                $check($platform.' ambiguous hotel period offers three actual actions',
                    [array_column($buttons,'text'),$buttons[2]['callback_data']??null,$old!==''],
                    [['Даты поездки','Любой вылет','Позвать менеджера'],'source_choice_manager',true]);
                $before=count($sent);
                $tap($old);
                $check($platform.' obsolete interval keyboard is ignored',
                    [count($sent),PendingMonthStore::get($chat)['departure_choice']['kind']??null],[$before,'undecided']);
                $tap($buttons[$index]['callback_data']??'');
                $tap($buttons[1-$index]['callback_data']??'');
                $check($platform.' date action advances once and keeps the remaining departure city',
                    [count($sent)-$before,PendingMonthStore::get($chat)['departure_choice']['kind']??null,
                     end($sent)['text']===MissingFieldQuestionService::question('city'),AiInvocationService::$calls],
                    [1,$index?'window':'trip',true,[]]);
                $native($platform,$user,++$mid,'Самара');
                $check($platform.' date action qualifies a single handoff once all needs are known',
                    [(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
                     MaxSearchApi::getAiMissingFields($chat,true)],[1,['date']]);
            }
            // A return date bounds travel, not the number of nights spent at the hotel.
            $hotelNights='Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.';
            $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
            foreach (['max','telegram'] as $index=>$platform) {
                foreach (['trip','window','trip_after_party'] as $case=>$scenario) {
                    $user=$chatBase+1970+2*$case+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                    $enter($platform,$user,$publications[$platform]['start_payload']);
                    $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                    $tap=static function(string $data) use($platform,$chat,$user,&$mid): void {
                        (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                            'callback_data'=>$data,'callback_id'=>'nights.tap.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                    };
                    $tap('hotel_intent_same:'.SourceHotelIntentService::current($id)['token']);
                    $withParty=$scenario==='trip_after_party';
                    $window=$scenario==='window';
                    $seed=[65=>'4',66=>'4']+($withParty?[]:[67=>'2',68=>'0']);
                    MaxSearchApi::$needs[$chat]=$seed;
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    AiInvocationService::$sol=true;
                    AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,"с 10 по 21 июля $year");
                    $choice=end($sent)['buttons'][$window?1:0][0]['callback_data']??'';
                    $before=count($sent);
                    $tap($choice);
                    if ($withParty) {
                        $check($platform.' earlier party question retains precedence',
                            array_column(array_slice($sent,$before),'text'),[MissingFieldQuestionService::question('adults')]);
                        AiInvocationService::$answer=['intent'=>'search','parameters'=>['adults'=>2,'children'=>0],
                            'sol_dialogue'=>true,'dialogue_style'=>'clarification','question_field'=>'nights',
                            'question'=>'На сколько ночей планируете поездку?'];
                        $before=count($sent);
                        $native($platform,$user,++$mid,'Едем вдвоём, без детей');
                    }
                    $period=['from'=>"10.07.$year",'to'=>"21.07.$year",'kind'=>$window?'window':'trip'];
                    $check($platform.' asks for the right duration once after '.$scenario,
                        [array_column(array_slice($sent,$before),'text'),count(AiInvocationService::$calls),
                         PendingMonthStore::get($chat)['departure_choice']??null,MaxSearchApi::getAiMissingFields($chat,true)],
                        [[$window?'На сколько ночей планируете поездку?':$hotelNights],$withParty?1:0,$period,['nights','date']]);
                    if ($withParty && $platform==='max') {
                        $before=count($sent);
                        $link='m2h_'.substr($publications['max']['start_payload'],2).'_'.str_repeat('d',30);
                        MaxUpdateHandler::handleStarted(['update_type'=>'bot_started','payload'=>$link,'timestamp'=>1800000000112,
                            'user'=>['user_id'=>$user,'first_name'=>'Synthetic']]);
                        $check('MAX return asks only for the still missing hotel nights',
                            [count($sent)-$before,substr_count(end($sent)['text'],'?'),str_contains(end($sent)['text'],$hotelNights)],
                            [1,1,true]);
                    }
                    if ($scenario==='trip') {
                        // Even a model willing to add the two numbers cannot choose for the customer.
                        AiInvocationService::$answer=['sol_dialogue'=>true,'intent'=>'search','parameters'=>['nights'=>'11']];
                        $before=count($sent);
                        $native($platform,$user,++$mid,$platform==='max'?'10+1':'10 + 1');
                        $check($platform.' ambiguous split keeps the trip and requests hotel nights only',
                            [array_column(array_slice($sent,$before),'text'),
                             MaxSearchApi::getSavedData($chat),PendingMonthStore::get($chat)['departure_choice']??null,
                             ConversationControlService::statusByChat($platform,$chat)['status'],AiInvocationService::$calls],
                            [['Сколько из этих ночей вы проведёте в отеле? Напишите одно число без учёта ночей в дороге.'],
                             $seed,$period,'ai',[]]);
                    }
                    $before=count($sent); AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,'10');
                    $check($platform.' one scalar duration completes '.$scenario.' without re-asking dates',
                        [count($sent)-$before,MaxSearchApi::getAiSearchContext($chat)['nights']??null,
                         PendingMonthStore::get($chat)['departure_choice']??null,MaxSearchApi::getAiMissingFields($chat,true),
                         ConversationControlService::statusByChat($platform,$chat)['status'],AiInvocationService::$calls,
                         (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn()],
                        [1,'10',$period,['date'],'waiting_manager',[],1]);
                    $brief=ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),[],[],$chat);
                    $dates=$window?"Вылет: в любой день с 10.07.$year по 21.07.$year":"Вылет: 10.07.$year, возврат: 21.07.$year";
                    $check($platform.' manager sees the stated travel dates and independent duration for '.$scenario,
                        [str_contains($brief,$dates),str_contains($brief,'Ночей: 10')],[true,true]);
                    AiInvocationService::$sol=false;
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                }
            }
            require __DIR__.'/departure_alternative_checks.php';
            // A confirmed departure window can qualify a manager request.
            // Self-service still needs a single explicit day after back_check.
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+942+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                $intent=SourceHotelIntentService::current($id);
                $callback=static function(string $payload) use($platform,$chat,$user,&$mid): void {
                    (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                        'callback_data'=>$payload,'callback_id'=>'window.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                };
                $callback('hotel_intent_same:'.($intent['token']??''));
                MaxSearchApi::$needs[$chat]=[66=>'4',67=>'2',68=>'2',69=>'7, 2',70=>'4',71=>'7',72=>'12'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                $native($platform,$user,++$mid,'10.02.'.$year.' - 25.02.'.$year);
                $native($platform,$user,++$mid,$platform==='max'?'Мне без разницы':'В любой день в этом интервале');
                $check($platform.' flexible departure continues with the remaining city',
                    [end($sent)['text'],isset(MaxSearchApi::$needs[$chat][73])],[MissingFieldQuestionService::question('city'),false]);
                $pdo->prepare("UPDATE post_entries SET created_at='2025-01-01 00:00:00' WHERE conversation_id=?")->execute([$id]);
                ConversationRecorder::outbound($platform,$chat,end($sent)['text']);
                $window=PendingMonthStore::get($chat);
                $native($platform,$user,++$mid,'Мне без разницы');
                $check($platform.' a second flexible answer now concerns the city, preserving the window',
                    [str_contains(end($sent)['text'],'по городу вылета нет предпочтений'),
                     isset(MaxSearchApi::$needs[$chat][65]),PendingMonthStore::get($chat)===$window],[true,false,true]);
                $native($platform,$user,++$mid,'Самара');
                $check($platform.' one qualified handoff without a fabricated fixed date',
                    [(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
                     MaxSearchApi::getAiMissingFields($chat,true),AiInvocationService::$calls],[1,['date'],[]]);
                $brief = ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat), [], [], $chat);
                $check($platform.' flexible departure reaches the manager without a repeat date request',
                    [str_contains($brief, "Вылет: в любой день с 10.02.$year по 25.02.$year"), str_contains($brief, 'дата вылета')],
                    [true,false]);
                $callback('back_check');
                $check($platform.' returning to self-service offers the original interval and no instant search',
                    [str_contains(end($sent)['text'],'10.02.'.$year),str_contains(end($sent)['text'],'25.02.'.$year),
                    str_contains(end($sent)['text'],'первого просмотра'),end($sent)['buttons']],[true,true,true,[]]);
                $native($platform,$user,++$mid,'15 февраля '.$year);
                $check($platform.' explicit preview date retains party and nights after return',
                    [MaxSearchApi::$needs[$chat][73]??null,MaxSearchApi::$needs[$chat][69],MaxSearchApi::$needs[$chat][72]],
                    ['15.02.'.$year,'7, 2','12']);
                $brief = ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat), [], [], $chat);
                $check($platform.' re-entered search and handoff still distinguish date window and preview',
                    [str_contains($brief,"Вылет: в любой день с 10.02.$year по 25.02.$year"),
                     str_contains($brief,"Для первого просмотра: 15.02.$year"), MaxSearchApi::getAiMissingFields($chat,true)],
                    [true,true,[]]);
                $native($platform,$user,++$mid,'Вылет и возвращение');
                $brief = ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat), [], [], $chat);
                $check($platform.' a hard return revokes the previous preview on re-entry',
                    [str_contains($brief,"Вылет: 10.02.$year, возврат: 25.02.$year"),
                     str_contains($brief,'Для первого просмотра'), MaxSearchApi::getAiMissingFields($chat,true)],
                    [true,false,['date']]);
            }
            // A range can first answer nights and then, after the month question, departure.
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+946+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                $intent=SourceHotelIntentService::current($id);
                $callback=static function(string $payload) use($platform,$chat,$user,&$mid): void {
                    (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                        'callback_data'=>$payload,'callback_id'=>'short-window.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                };
                $callback('hotel_intent_same:'.($intent['token']??''));
                MaxSearchApi::$needs[$chat]=[65=>'4',66=>'1',67=>'2',68=>'0',70=>'4',71=>'7'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                AiDateHandler::rememberMonth($chat,8,$year);
                AiInvocationService::$calls=[];
                $native($platform,$user,++$mid,'8–11');
                $check($platform.' night range leaves the departure month available',
                    [MaxSearchApi::$needs[$chat][72]??null,PendingMonthStore::get($chat)['month']??null,
                     MaxSearchApi::getAiMissingFields($chat,true)],['8-11',8,['date']]);
                // Both requests may have been recorded before the first handler
                // finishes. Only the newer bounds may qualify the trip.
                $older=IncomingMessage::text($platform,$user,$chat,(string)++$mid,'12-14');
                $newer=IncomingMessage::text($platform,$user,$chat,(string)++$mid,$index?'с 16 по 18 числа':'16–18');
                $scope=new ReflectionProperty(ConversationRecorder::class,'solInput');
                ConversationRecorder::inbound($older);
                SourceHandlingService::handle($older);
                $firstScope=$scope->getValue();
                ConversationRecorder::inbound($newer);
                $secondScope=$scope->getValue();
                $before=count($sent);
                $scope->setValue(null,$firstScope);
                (new DialogueController())->handleIncomingMessage($older);
                $check($platform.' superseded short window cannot qualify or replace the pending month',
                    [count($sent)-$before,PendingMonthStore::get($chat),ConversationControlService::statusByChat($platform,$chat)['status']],
                    [0,['month'=>8,'year'=>$year],'ai']);
                $scope->setValue(null,$secondScope);
                SourceHandlingService::handle($newer);
                (new DialogueController())->handleIncomingMessage($newer);
                $window="Вылет: в любой день с 16.08.$year по 18.08.$year";
                $brief=ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),[],[],$chat);
                $check($platform.' month and days reach one handoff without an invented midpoint',
                    [str_contains($brief,$window),isset(MaxSearchApi::$needs[$chat][73]),AiInvocationService::$calls,
                     (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn()],
                    [true,false,[],1]);
                $callback('back_check');
                $prompt=end($sent)['text'];
                $check($platform.' returning to search offers the original bounds and asks for a preview',
                    [str_contains($prompt,"16.08.$year"),str_contains($prompt,"18.08.$year"),
                     str_contains($prompt,'первого просмотра'),end($sent)['buttons']],[true,true,true,[]]);
                $native($platform,$user,++$mid,'18');
                $brief=ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),[],[],$chat);
                $check($platform.' preview day chosen by the user coexists with both ranges',
                    [MaxSearchApi::$needs[$chat][73]??null,MaxSearchApi::$needs[$chat][72]??null,
                     str_contains($brief,$window),str_contains($brief,"Для первого просмотра: 18.08.$year")],
                    ["18.08.$year",'8-11',true,true]);
            }
            // Exercise the real session metadata and both native adapters. Keep
            // simulated need writes so an acknowledged but lost write is testable.
            define('MAX_SEARCH_RUNTIME_STORAGE','mysql');
            $pdo->exec('CREATE TABLE runtime_dialogue_state(id INTEGER PRIMARY KEY AUTOINCREMENT,
                project_key TEXT, chat_id TEXT, status_id INTEGER, value_text TEXT, message_id TEXT)');
            $originalConfig=ProjectConfig::all();
            ProjectConfig::resetForTests($originalConfig+['search'=>['base_domain'=>'https://fixture.test']]);
            foreach (['Кемер, Турция','Турция Кемер','Турция, Кемер.','Кемер. Турция'] as $label) {
                $check('one qualified destination '.$label,DestinationResolver::requestedResort($label),['name'=>'Кемер','country'=>'Турция']);
            }
            foreach (['Хайнан','на Хайнань','о. Хайнань','Китай, остров Хайнань'] as $label) {
                $check('one island '.$label,DestinationResolver::requestedResort($label),['name'=>'Хайнань','country'=>'Китай']);
            }
            foreach (['Кемер Египет','Турция или Кемер','Кемер и Белек','Хайнань или Бали','из Кемера',
                'не Хайнань','отель Кемер','Хайнань?','Кемер 5*','<b>Кемер</b>','Китай Хайнань Турция'] as $label) {
                $check('not a resort selection '.$label,DestinationResolver::requestedResort($label),null);
            }
            $check('island alternatives retain the choice',DestinationResolver::isDestinationPair('Хайнань или Бали'),true);
            foreach (['из Стамбула','через Стамбул','не Стамбул','отель Стамбул','Стамбул или Белек',
                'Стамбул, 2 часа ожидания рейса','Кемер, 2 взрослых, Стамбул','Стамбул, 8 ночей, Египет',
                'Стамбул, 2 взрослых с пересадкой','В Стамбул на 8 ночей?','вылет из Стамбула на 8 ночей'] as $label) {
                $check('no unconfirmed city filter '.$label,
                    [DestinationResolver::requestedResort($label),DestinationResolver::tripResort($label)],[null,null]);
            }
            foreach (['max','telegram'] as $index=>$platform) {
                $user = $chatBase + 12100 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $enter($platform, $user, $publications[$platform]['start_payload']);
                $q = $pdo->prepare('SELECT id FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute(['anytour', $platform, (string)$chat]);
                $id = (int)$q->fetchColumn();
                $intent = SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform, 'type'=>'callback',
                    'callback_data'=>'hotel_intent_other:'.($intent['token'] ?? ''), 'callback_id'=>'country-help.'.$user,
                    'user'=>['chat_id'=>$chat, 'external_user_id'=>$user]]);
                $check($platform.' other hotel asks for a destination before departure', end($sent)['text'] ?? null, 'Куда хотите поехать?');
                // The fixture only simulates setStatus. Use the actual trip boundary.
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                $native($platform, $user, ++$mid, 'Кемер Турция');
                $check($platform.' other hotel destination before departure keeps resort and asks for city',
                    [MaxSearchApi::getAiSearchContext($chat),DestinationResolver::summaryResort($chat,4),end($sent)['text']??null],
                    [['country'=>'Турция'],'Кемер',MissingFieldQuestionService::question('city')]);
                $previousAnswer=AiInvocationService::$answer;
                $chosenDate=new DateTimeImmutable('+40 days');
                foreach (['refine','compound','explicit'] as $i=>$scenario) {
                    $user=$chatBase+12500+10*$index+$i;
                    $chat=$platform==='max'?-$user:$user;
                    $chats[]=$chat;
                    $enter($platform,$user);
                    ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                    MaxSearchApi::$needs[$chat]=$scenario==='explicit'?[]:[65=>'4'];
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>['country'=>'Турция']];
                    if ($scenario!=='explicit') $native($platform,$user,++$mid,'Турция');
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                    if ($scenario==='compound') {
                        AiInvocationService::$answer=['intent'=>'search','parameters'=>['city'=>'Минск','country'=>'Египет']];
                        $native($platform,$user,++$mid,'Хочу в Стамбул на 8 ночей, 2 взрослых без детей');
                    } elseif ($scenario==='explicit') {
                        AiInvocationService::$answer=['intent'=>'search','parameters'=>['stars'=>3,'meal'=>'breakfast']];
                        $native($platform,$user,++$mid,'Турция, Стамбул из Самары, 2 взрослых без детей, 8 ночей, 3*, завтраки');
                    } else {
                        $before=count($sent);
                        $native($platform,$user,++$mid,'Стамбул');
                        $check("$platform city refinement acknowledges destination and asks for party once",
                            [count($sent)-$before,str_contains(end($sent)['text'],'Стамбул'),
                             str_contains(end($sent)['text'],'взросл')],[1,true,true]);
                        $native($platform,$user,++$mid,'2');
                        $native($platform,$user,++$mid,'Без детей');
                        $native($platform,$user,++$mid,'8 ночей');
                    }
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                    $native($platform,$user,++$mid,$chosenDate->format('d.m.Y'));
                    DialogueView::check($chat);
                    $ctx=MaxSearchApi::getAiSearchContext($chat);
                    $brief=ManagerHandoffContextService::build($ctx,[],[],$chat);
                    $check("$platform $scenario city and full trip survive in summary and manager context",
                        [str_contains(end($sent)['text'],'Стамбул'),str_contains($brief,'Стамбул'),
                         $ctx['city']??null,$ctx['country']??null,$ctx['adults']??null,$ctx['children']??null,
                         (int)($ctx['nights']??0),$ctx['date']??null],
                        [true,true,'Самара','Турция',2,0,8,$chosenDate->format('d.m.Y')]);
                    $native($platform,$user,++$mid,'Хочу посмотреть варианты');
                    $check("$platform $scenario browsing guidance retains destination",
                        str_contains(end($sent)['text'],'Стамбул'),true);
                    if (MaxSearchApi::getAiMissingFields($chat,true)!==[]) continue;
                    $state=TripStateService::fromSaved(MaxSearchApi::getSavedData($chat), MaxSearchApi::statusMap(),
                        [MaxSearchApi::class,'getCityByID'],[MaxSearchApi::class,'getCountryByID']);
                    $plan=SearchAction::plan($state,['chat_id'=>$chat]);
                    $check("$platform $scenario provider plan preserves the destination without inferring an ID",
                        [$plan['ready'],$plan['provider_plan']['request']['resort']??null,
                         DestinationResolver::getStored($chat)['region_id']??null],[true,'Стамбул',0]);
                    MaxSearchApi::$previewChat=$chat;
                    $model=TourResultsService::build($chat);
                    MaxSearchApi::$previewChat=null;
                    parse_str(parse_url($model['claim_url'],PHP_URL_QUERY),$query);
                    $check("$platform $scenario website request retains city without inventing beach preferences",
                        [$query['from']??null,$query['country']??null,$query['resortName']??null,$query['dateFrom']??null,
                         $query['count_people']??null,$query['daysFrom']??null,$query['stars']??null,$query['food']??null,
                         str_contains($model['text'],'Стамбул')],
                        ['4','4','Стамбул',$chosenDate->format('Y-m-d'),'2','8',$i===2?'3':null,$i===2?'3':null,true]);
                    ConversationStateRepository::upsertValue(0,$chat,73,(new DateTimeImmutable('+200 days'))->format('d.m.Y'));
                    foreach (['checkTextGuidance','checkPriceGuidance','checkHotelInterestGuidance','checkTourGuidance'] as $method) {
                        DialogueView::$method($chat);
                        $guidance=end($sent)['text'];
                        $check("$platform $scenario $method does not promise an unavailable button",
                            [str_contains($guidance,'Стамбул'),str_contains($guidance,'Показать туры'),
                             str_contains($guidance,'Подобрать с менеджером')],[true,false,true]);
                    }
                }
                $user=$chatBase+12505+10*$index;
                $chat=$platform==='max'?-$user:$user;
                $chats[]=$chat;
                $enter($platform,$user);
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                MaxSearchApi::$needs[$chat]=[65=>'4',66=>'4',70=>'4',71=>'7'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAdults;
                $native($platform,$user,++$mid,'Стамбул');
                $check("$platform wizard confirms a refinement without losing deliberate 4-star and AI settings",
                    [str_contains(end($sent)['text'],'Стамбул'),DestinationResolver::summaryResort($chat,4),
                     MaxSearchApi::getCurentStatus($chat),MaxSearchApi::$needs[$chat]],
                    [true,'Стамбул',MaxSearchApi::$statusAdults,[65=>'4',66=>'4',70=>'4',71=>'7']]);
                $user=$chatBase+12506+10*$index;
                $chat=$platform==='max'?-$user:$user;
                $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]);
                $id=(int)$q->fetchColumn();
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_other:'.SourceHotelIntentService::current($id)['token'],
                    'callback_id'=>'city-trip.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['meal'=>'breakfast','stars'=>3,'nights'=>9]];
                $native($platform,$user,++$mid,'Турция Стамбул из Самары с '.$chosenDate->format('d.m.Y').', 9 дней, 2 взрослых без детей, 3*, завтраки');
                $check("$platform city trip with days still needs hotel nights before handoff",
                    [DestinationResolver::summaryResort($chat,4),MaxSearchApi::getAiMissingFields($chat,true),
                     ConversationControlService::statusByChat($platform,$chat)['status']??null],
                    ['Стамбул',['nights'],'ai']);
                $before=count($sent);
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                $native($platform,$user,++$mid,'8 ночей');
                $ctx=MaxSearchApi::getAiSearchContext($chat);
                $brief=ManagerHandoffContextService::build($ctx,[],[],$chat);
                $reply=end($sent)['text'];
                $check("$platform one handoff conveys the next step and retains the urban trip",
                    [count($sent)-$before,ConversationControlService::statusByChat($platform,$chat)['status']??null,
                     (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
                     str_contains($reply,'за всех'),str_contains($reply,'доплат'),str_contains($brief,'Стамбул'),
                     $ctx['city']??null,$ctx['country']??null,$ctx['adults']??null,$ctx['children']??null,
                     $ctx['stars']??null,$ctx['meal']??null,(int)($ctx['nights']??0),$ctx['date']??null],
                    [1,'waiting_manager',1,true,true,true,'Самара','Турция',2,0,3,'breakfast',8,$chosenDate->format('d.m.Y')]);
                $user=$chatBase+12507+10*$index;
                $chat=$platform==='max'?-$user:$user;
                $chats[]=$chat;
                $enter($platform,$user);
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                MaxSearchApi::$needs[$chat]=[65=>'4'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                foreach (['Турция','2','без детей','8 ночей',$chosenDate->format('d.m.Y')] as $turn) $native($platform,$user,++$mid,$turn);
                $ctx=MaxSearchApi::getAiSearchContext($chat);
                $check("$platform standard Turkey search retains ordinary business defaults",
                    [$ctx['stars']??null,$ctx['meal']??null,MaxSearchApi::getAiMissingFields($chat,true)],
                    [4,'all_inclusive',[]]);
                $user=$chatBase+12508+10*$index;
                $chat=$platform==='max'?-$user:$user;
                $chats[]=$chat;
                $enter($platform,$user);
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native($platform,$user,++$mid,'Из Самары в Стамбул');
                $check("$platform a verified departure and a destination alone are different places",
                    [MaxSearchApi::getAiSearchContext($chat)['city']??null,DestinationResolver::summaryResort($chat,4)],
                    ['Самара','Стамбул']);
                AiInvocationService::$answer=$previousAnswer;
                foreach ([['Хайнань','Китай','Хайнань',994],['Кемер Турция','Турция','Кемер',4]] as $i=>[$input,$country,$name,$countryId]) {
                    $user=$chatBase+12000+10*$index+$i;
                    $chat=$platform==='max'?-$user:$user;
                    $chats[]=$chat;
                    $enter($platform,$user);
                    ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                    $chosenDate=new DateTimeImmutable('+40 days');
                    MaxSearchApi::$needs[$chat]=[65=>'4',73=>$chosenDate->format('d.m.Y'),70=>'4',71=>'7'];
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    $previousAnswer=AiInvocationService::$answer;
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>['country'=>$country]];
                    $native($platform,$user,++$mid,$input);
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                    $native($platform,$user,++$mid,'Трое взрослых без детей');
                    $native($platform,$user,++$mid,'8 ночей');
                    AiInvocationService::$answer=$previousAnswer;
                    DialogueView::check($chat);
                    $text=end($sent)['text'];
                    $check("$platform $name summary after party and nights",
                        [str_contains($text,$country),str_contains($text,$name),DestinationResolver::summaryResort($chat,$countryId)],
                        [true,true,$name]);
                    $stored=DestinationResolver::getStored($chat);
                    $brief=ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),[],[],$chat);
                    $state=TripStateService::fromSaved(MaxSearchApi::getSavedData($chat), MaxSearchApi::statusMap(),
                        [MaxSearchApi::class,'getCityByID'],[MaxSearchApi::class,'getCountryByID']);
                    $plan=SearchAction::plan($state,['chat_id'=>$chat]);
                    $check("$platform $name catalog, manager and search provider agree",
                        [$stored['region_id']??null,str_contains($brief,$name),$plan['provider_plan']['request']['resort']??null,
                         $plan['ready'],DestinationResolver::summaryResort($chat,$countryId===4?994:4)],
                        [$i===0?995:996,true,$name,true,'']);
                    $other=$state;
                    $other['destination']['resort']='Другой курорт';
                    $check("$platform $name cannot displace an explicit search value",
                        SearchAction::plan($other,['chat_id'=>$chat])['request']['resort']??null,'Другой курорт');
                    MaxSearchApi::$previewChat=$chat;
                    $model=TourResultsService::build($chat);
                    MaxSearchApi::$previewChat=null;
                    parse_str(parse_url($model['claim_url'],PHP_URL_QUERY),$query);
                    $check("$platform $name search preserves the destination and current trip",
                        [str_contains($model['text'],$name),$query['from']??null,$query['country']??null,$query['dateFrom']??null,
                         $query['count_people']??null,$query['daysFrom']??null,$query['yclid']??null,TourResultsService::hasSearchButton($model)],
                        [true,'4',(string)$countryId,$chosenDate->format('Y-m-d'),'3','8','fixture',true]);
                    $check("$platform $name carries an explicit resort in the Search3 handoff",
                        [$query['resortName']??null,$query['stars']??null,$query['food']??null,
                         $model['buttons'][0][0]['text'],$model['buttons'][0][0]['url']===$model['claim_url']],
                        [$name,'4','7','Искать на курорте',true]);
                    $claim=['UF_COUNTRY'=>$countryId,'UF_CHAT_ID'=>$chat,'UF_CODE'=>'fixture','UF_DATE_DEPART'=>$chosenDate];
                    DestinationResolver::bindClaim($chat,$countryId,'fixture');
                    $plainReturn = ProjectConfig::searchUrlFromClaim($claim, 'fixture');
                    $check("$platform $name return link preserves yclid and adds the resort only for the bound claim",
                        [TourResultsService::returnUrl($chat, $claim),
                         TourResultsService::returnUrl($chat, ['UF_CODE'=>'previous'] + $claim),
                         DestinationResolver::claimResort($chat, ['UF_CODE'=>'previous'] + $claim),
                         DestinationResolver::claimResort($chat, ['UF_CHAT_ID'=>0] + $claim)],
                        [$plainReturn . '&resortName=' . rawurlencode($name), $plainReturn, '', '']);
                    MaxSearchApi::$needs[$chat][73]=(new DateTimeImmutable('+220 days'))->format('d.m.Y');
                    DialogueView::check($chat);
                    $late=end($sent);
                    $check("$platform $name summary offers manager or edit for a date outside the website window",
                        [str_contains($late['text'],$name),str_contains($late['text'],'вне периода'),count($late['buttons'])],
                        [true,true,2]);
                    MaxSearchApi::$previewChat=$chat;
                    $outside=TourResultsService::build($chat);
                    MaxSearchApi::$previewChat=null;
                    MaxSearchApi::$needs[$chat][73]=$chosenDate->format('d.m.Y');
                    $check("$platform $name avoids a broken link or a silent date change outside Search3",
                        [str_contains($outside['text'],$name),$outside['claim_url'],TourResultsService::hasSearchButton($outside),
                         $outside['buttons'][0][0]['callback_data']??null],[true,'',false,'manager_after_tours']);
                    $meta=NativeReviewEvidence::searchResults($model)+['has_buttons'=>true];
                    $proof=NativeReviewEvidence::reply($platform,$model['text'],$meta);
                    $check("$platform $name recorded button does not imply a fetched page",
                        [$proof['basis']??null,$proof['page_fetched']??null,
                         NativeReviewEvidence::reply($platform,$model['text'].'!',$meta),isset($query['region_id'])],
                        ['recorded_send',false,null,false]);
                    DestinationResolver::resolveAndStore($chat,"$country, $name",destinationAnswer:true);
                    $check("$platform $name with country resolved earlier in this turn",
                        DestinationResolver::summaryResort($chat,$countryId),$name);
                    DestinationResolver::resolveAndStore($chat, $name);
                    $check("$platform $name repeated while another field is current",
                        DestinationResolver::summaryResort($chat,$countryId),$name);
                    DestinationResolver::resolveAndStore($chat, "не $input");
                    $check("$platform $name excluded even with country",
                        DestinationResolver::summaryResort($chat,$countryId),'');
                    DestinationResolver::resolveAndStore($chat,$input,destinationAnswer:true);
                    $check("$platform $name request restored only on explicit answer",
                        DestinationResolver::summaryResort($chat,$countryId),$name);
                    ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                    $fresh=SearchAction::plan($state,['chat_id'=>$chat]);
                    $check("$platform $name stays with the original trip",
                        [DestinationResolver::summaryResort($chat,$countryId),isset($fresh['request']['resort'])],['',false]);
                    MaxSearchApi::$needs[$chat][66]=$countryId===4?'994':'4';
                    EditFlowService::begin($chat,'country');
                    ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusContryChoose);
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusContryChoose;
                    $native($platform,$user,++$mid,$input);
                    $check("$platform $name selected in the country edit",
                        [MaxSearchApi::getEditMode($chat),DestinationResolver::summaryResort($chat,$countryId),
                         str_contains(end($sent)['text'],$name)],['',$name,true]);
                    EditFlowService::clearSnapshot($chat);
                    foreach (['1',(string)$countryId] as $choice) {
                        ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusContryChoose);
                        ExistingWizardStepApplicationService::apply($chat,MaxSearchApi::$statusContryChoose,$choice,true);
                    }
                    $check("$platform $name cannot revive after a different wizard country and back",
                        DestinationResolver::summaryResort($chat,$countryId),'');
                }
            }
            ProjectConfig::resetForTests($originalConfig);
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+1140+$index;
                $chat=$platform==='max'?-$user:$user;
                $chats[]=$chat;
                $enter($platform,$user);
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                MaxSearchApi::$needs[$chat]=[65=>'4',67=>'3',68=>'0',70=>'4',71=>'7',72=>'8'];
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $previousAnswer=AiInvocationService::$answer;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['country'=>'Турция']];
                $native($platform,$user,++$mid,'Белек');
                AiInvocationService::$answer=$previousAnswer;
                $before=count($sent);
                $native($platform,$user,++$mid,"07.06.$year");
                $text=implode(' ',array_column(array_slice($sent,$before),'text'));
                $check($platform.' summary preserves a standalone resort and points to site filters',
                    [str_contains($text,'Турция'),str_contains($text,'Белек'),str_contains($text,'на сайте'),
                     MaxSearchApi::getAiSearchContext($chat)['country']??null],[true,true,true,'Турция']);
                $check($platform.' no resort from an alternative, departure or hotel mention',
                    array_map([DestinationResolver::class,'standaloneResortCountry'],
                        ['Кемер или Белек','из Белека','отель Белек','не Белек']),['','','','']);
                if ($platform==='telegram') {
                    foreach (['1','4'] as $id) {
                        EditFlowService::begin($chat,'country');
                        ConversationStateRepository::upsertValue(0,$chat,66,$id);
                        EditFlowService::finishIfNeeded($chat,'country');
                        $check('country edit cannot revive the old resort '.$id,str_contains(end($sent)['text'],'Белек'),false);
                    }
                }
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                MaxSearchApi::$needs[$chat]+=[66=>'4',73=>"07.06.$year"];
                DialogueView::check($chat);
                $check($platform.' new trip to the same country cannot inherit a resort',
                    str_contains(end($sent)['text'],'Белек'),false);
                DestinationResolver::resolveAndStore($chat,'Белек',null,true);
                $check($platform.' explicit resort is bound to this start',DestinationResolver::summaryResort($chat,4),'Белек');
                DestinationResolver::resolveAndStore($chat,$platform==='max'?'Кемер':'не Белек');
                $check($platform.' replaced or excluded preference disappears without a region match',
                    DestinationResolver::summaryResort($chat,4),'');
                DestinationResolver::resolveAndStore($chat,'Белек',null,true);
                DestinationResolver::resolveAndStore($chat,'Кемер Турция');
                $check($platform.' a different qualified resort on a later step invalidates the previous choice',
                    DestinationResolver::summaryResort($chat,4),'');
            }
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+1104+$index;
                $chat=$platform==='max'?-$user:$user;
                $chats[]=$chat;
                $enter($platform,$user);
                $start=static function()use($chat):void{
                    ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusStart);
                    MaxSearchApi::$needs[$chat]=[65=>'4',66=>'1',67=>'2',68=>'0',70=>'4',71=>'7',72=>'9'];
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    AiInvocationService::$calls=[];
                };
                $start();
                $say=static function(string $text)use($native,$platform,$user,&$mid,&$sent):array{
                    $before=count($sent);
                    $native($platform,$user,++$mid,$text);
                    return array_column(array_slice($sent,$before),'text');
                };
                // Simulate a partial extraction that returned counts but omitted the ages.
                unset(MaxSearchApi::$needs[$chat][67], MaxSearchApi::$needs[$chat][68], MaxSearchApi::$needs[$chat][72]);
                MaxSearchApi::$needs[$chat][73] = "18.09.$year";
                $previousAnswer = AiInvocationService::$answer;
                AiInvocationService::$sol = true;
                AiInvocationService::$answer = ['intent'=>'search','parameters'=>['adults'=>2,'children'=>2],
                    'sol_dialogue'=>true,'dialogue_style'=>'clarification','question_field'=>'child_ages',
                    'question'=>MissingFieldQuestionService::question('child_ages')];
                $reply = $say('2 и двое детей 5 и 8 лет');
                $party = MaxSearchApi::getAiSearchContext($chat);
                $check($platform.' adult answer preserves both ages and advances once',
                    [$party['adults']??null,$party['children']??null,$party['child_ages']??null,
                     MaxSearchApi::getAiMissingFields($chat,true),$reply],
                    [2,2,'5, 8',['nights'],[MissingFieldQuestionService::question('nights')]]);
                AiInvocationService::$sol = false;
                AiInvocationService::$answer = $previousAnswer;
                $start();
                MaxSearchApi::saveLastValue($chat, MaxSearchApi::$statusCheck, CallbackGeneration::token());
                $oldButton=CallbackGeneration::wrap('show_tours',MaxSearchApi::getLastValue($chat,MaxSearchApi::$statusCheck));
                AiDateHandler::rememberMonth($chat,11,$year);
                $reply=$say('на 5 х');
                $check($platform.' a revised total needs a breakdown and preserves the month',
                    [count($reply),str_contains($reply[0]??'','5'),str_contains($reply[0]??'','взросл'),
                     MaxSearchApi::getAiSearchContext($chat)['adults']??null,
                     PendingMonthStore::get($chat),MaxSearchApi::getAiMissingFields($chat,true)],
                    [1,true,true,null,['month'=>11,'year'=>$year],['adults','children','date']]);
                $reply=$say("17 ноября $year");
                $check($platform.' the next date is saved without admitting the superseded party',
                    [MaxSearchApi::getAiSearchContext($chat)['date']??null,MaxSearchApi::getAiMissingFields($chat,true),
                     count($reply),str_contains($reply[0]??'','взросл'),str_contains($reply[0]??'','Проверьте параметры')],
                    ["17.11.$year",['adults','children'],1,true,false]);
                $before=count($sent);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>$oldButton,'callback_id'=>'old.party.'.(++$mid),'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $check($platform.' a valid old button only asks about the revised party, without preparing a link',
                    [count($sent)-$before,str_contains(end($sent)['text'],'взросл'),end($sent)['buttons'],
                     MaxSearchApi::getAiMissingFields($chat,true)], [1,true,[],['adults','children']]);
                MaxSearchApi::$nextPartyFailure='stale';
                $say('5 взрослых');
                MaxSearchApi::$nextPartyFailure=null;
                $check($platform.' false acknowledgement cannot release the old search',
                    MaxSearchApi::getAiMissingFields($chat,true),['adults','children']);
                $say('4 взрослых и 1 ребёнок');
                $check($platform.' five travellers can include a child',
                    [MaxSearchApi::getAiMissingFields($chat,true),MaxSearchApi::getAiSearchContext($chat)['children']??null],
                    [['child_ages'],1]);
                $reply=$say('8 лет');
                $check($platform.' only confirmed composition admits the summary',
                    [MaxSearchApi::getAiMissingFields($chat,true),MaxSearchApi::getAiSearchContext($chat)['child_ages']??null,
                     str_contains($reply[0]??'','4 взр. + 1 реб.'),AiInvocationService::$calls],
                    [[],'8',true,[]]);
                // A former wizard edit may have left more than one age row.
                ConversationStateRepository::addStatus(0,$chat,MaxSearchApi::$statusAge);
                ConversationStateRepository::saveLastValue(0,$chat,MaxSearchApi::$statusAge,'8');
                $reply=$say('на 6-х');
                $check($platform.' a change on the summary hides the whole previous party from claim creation',
                    [array_intersect_key(MaxSearchApi::getSavedData($chat),array_flip([67,68,69])),
                     MaxSearchApi::getAiMissingFields($chat,true),str_contains($reply[0]??'','взросл')],
                    [[],['adults','children'],true]);
                $reply=$say('2 взрослых');
                $check($platform.' four children need an explicit manager option without an automatic handoff',
                    [str_contains($reply[0]??'','Позвать менеджера'),MaxSearchApi::getAiMissingFields($chat,true),
                     ConversationControlService::statusByChat($platform,$chat)['status']],[true,['adults','children'],'ai']);
                $say('на 7-х');
                $reply=$say('все взрослые');
                $check($platform.' seven adults cannot silently enter the online search',
                    [str_contains($reply[0]??'','Позвать менеджера'),MaxSearchApi::getAiMissingFields($chat,true)],
                    [true,['adults','children']]);
                $say('на 3-х');
                $say('без детей');
                $check($platform.' confirmed child-free composition clears the former age',
                    [MaxSearchApi::getSavedData($chat)[69]??'',MaxSearchApi::getAiMissingFields($chat,true)],['',[]]);
                $say('на 5-х');
                $say('4 взрослых');
                $check($platform.' a new child does not inherit the previous child age',
                    [MaxSearchApi::getAiSearchContext($chat)['child_ages']??null,MaxSearchApi::getAiMissingFields($chat,true)],
                    [null,['child_ages']]);
                $start();
                $say('на 4-х');
                $say('все взрослые');
                $check($platform.' explicit confirmation applies adults only and keeps nights',
                    [MaxSearchApi::getAiSearchContext($chat)['adults']??null,MaxSearchApi::getAiSearchContext($chat)['children']??null,
                     MaxSearchApi::getAiSearchContext($chat)['nights']??null,MaxSearchApi::getAiMissingFields($chat,true)],
                    [4,0,'9',['date']]);
                $say('нас пятеро');
                $say('оставить как было');
                $check($platform.' cancel returns to the confirmed composition',
                    [MaxSearchApi::getAiSearchContext($chat)['adults']??null,MaxSearchApi::getAiMissingFields($chat,true)],[4,['date']]);
                $say('на 3-х');
                $start();
                $check($platform.' a new start leaves the pending total behind',
                    MaxSearchApi::getAiMissingFields($chat,true),['date']);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusNights;
                unset(MaxSearchApi::$needs[$chat][72]);
                MaxSearchApi::$needs[$chat][68]='1';
                MaxSearchApi::$needs[$chat][69]='11';
                $say('на 6-х');
                $check($platform.' a wizard correction does not change nights or expose the previous child age',
                    [MaxSearchApi::getAiMissingFields($chat,true),MaxSearchApi::getAiSearchContext($chat)['child_ages']??null],
                    [['adults','children','nights','date'],null]);
                $say('4 взрослых и 1 ребёнок');
                $check($platform.' a contradictory breakdown does not release the pending total',
                    MaxSearchApi::getAiMissingFields($chat,true),['adults','children','nights','date']);
                $say('5');
                $check($platform.' scalar adult confirmation keeps the known age for the same child count',
                    [MaxSearchApi::getAiMissingFields($chat,true),MaxSearchApi::getAiSearchContext($chat)['adults']??null,
                     MaxSearchApi::getAiSearchContext($chat)['child_ages']??null],[['nights','date'],5,'11']);
                $say('на 4 ночи');
                $check($platform.' ordinary night correction retains the confirmed party',
                    [MaxSearchApi::getAiSearchContext($chat)['nights']??null, MaxSearchApi::getAiMissingFields($chat,true),
                     AiInvocationService::$calls],['4',['date'],[]]);
                ConversationStateRepository::deleteAll(0,$chat);
                $say('на 3-х');
                $check($platform.' sessions without a start row return to the adults wizard',
                    MaxSearchApi::getCurentStatus($chat),MaxSearchApi::$statusAdults);
            }
        } elseif ($redundantOverlapOnly) {
            require_once $tmp . '/tests/fixtures/channel_post_entry_fixture.php';
            [$pdo, $registry, $publications] = createChannelPostEntryFixture();
            MaxSearchApi::$canonicalStorage = true;
            foreach (['max', 'telegram'] as $index=>$platform) {
                $user = $chatBase + 770 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $enter($platform, $user, $publications[$platform]['start_payload']);
                $q = $pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform, (string)$chat]);
                $id = (int)$q->fetchColumn();
                $intent = SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform, 'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($intent['token'] ?? ''), 'callback_id'=>'redundant.'.$user,
                    'user'=>['chat_id'=>$chat, 'external_user_id'=>$user]]);
                // The date was already confirmed in an earlier turn. No party
                // count is inferred from a generic number of people.
                $date = '18.12.'.((int)date('Y') + 1);
                $seedNeeds = [70=>'4', 71=>'7', 72=>'8', 73=>$date];
                MaxSearchApi::$needs[$chat] = $seedNeeds;
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                $native = static function (int $mid, string $text) use ($user, $platform, $maxMessenger, $telegramMessenger): void {
                    IntegrationRegistry::useMessenger($platform === 'max' ? $maxMessenger : $telegramMessenger);
                    if ($platform === 'max') {
                        (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                            'update_type'=>'message_created', 'message'=>['sender'=>['user_id'=>$user],
                                'body'=>['mid'=>(string)$mid, 'text'=>$text]],
                        ]));
                    } else {
                        TelegramWebhookHandler::dispatchUpdate(['update_id'=>$mid, 'message'=>[
                            'message_id'=>$mid, 'from'=>['id'=>$user], 'chat'=>['id'=>$user, 'type'=>'private'], 'text'=>$text,
                        ]], null, $telegramMessenger);
                    }
                };
                $mid = 950000 + $index * 100;
                $sentBefore = count($sent);
                AiInvocationService::$calls = [];
                MaxSearchApi::$parameterWrites = [];
                // Deliberately synthetic payload: the real model payload is unknown.
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>['date'=>$date]];
                AiInvocationService::$duringInvoke = static function () use ($native, $mid): void {
                    $native($mid + 2, 'Самара');
                };
                $native($mid + 1, 'Декабря');
                $check($platform.' delayed redundant date invokes only the old model boundary',
                    array_map(static fn(array $call): array => [$call[2], $call[3]['date'] ?? null], AiInvocationService::$calls), [['Декабря', $date]]);
                $check($platform.' delayed redundant date does not repeat the newer adults question',
                    array_column(array_slice($sent, $sentBefore), 'text'), [MissingFieldQuestionService::question('adults')]);
                $expected = $seedNeeds;
                $expected[65] = 4;
                $check($platform.' delayed redundant date preserves the new city and independent needs', MaxSearchApi::getSavedData($chat), $expected);
                $check($platform.' overlap never invents adults or destination',
                    [MaxSearchApi::getAiSearchContext($chat)['adults'] ?? null, MaxSearchApi::getAiSearchContext($chat)['country'] ?? null], [null, null]);
                $check($platform.' redundant model echo performs no extra parameter write',
                    MaxSearchApi::$parameterWrites, [[$chat, ['city'=>'Самара']]]);
                $q = $pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction='inbound' AND external_message_id IN (?,?)");
                $q->execute([$id, (string)($mid + 1), (string)($mid + 2)]);
                $check($platform.' redundant-date overlap records both distinct native inputs', (int)$q->fetchColumn(), 2);

                $mid += 10;
                $run = static function (string $text, array $answer, bool $overlap = true)
                    use ($chat, $seedNeeds, $native, &$mid, &$sent): array {
                    MaxSearchApi::$needs[$chat] = $seedNeeds;
                    MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                    PendingMonthStore::clear($chat);
                    AiInvocationService::$calls = [];
                    MaxSearchApi::$parameterWrites = [];
                    AiInvocationService::$answer = $answer;
                    $oldMid = ($mid += 2);
                    AiInvocationService::$duringInvoke = $overlap
                        ? static function () use ($native, $oldMid): void { $native($oldMid + 1, 'Самара'); }
                        : null;
                    $before = count($sent);
                    $native($oldMid, $text);
                    return array_column(array_slice($sent, $before), 'text');
                };
                $check($platform.' redundant correction has the same overlap guard',
                    $run('Декабря', ['intent'=>'correction', 'parameters'=>['date'=>$date]]),
                    [MissingFieldQuestionService::question('adults')]);
                $check($platform.' redundant correction also writes only the newer city',
                    MaxSearchApi::$parameterWrites, [[$chat, ['city'=>'Самара']]]);

                $check($platform.' without overlap a repeated date keeps ordinary progression',
                    $run('Декабря', ['intent'=>'search', 'parameters'=>['date'=>$date]], false),
                    [MissingFieldQuestionService::question('city')]);
                $check($platform.' ordinary repeated date preserves all saved needs', MaxSearchApi::getSavedData($chat), $seedNeeds);

                $run('Декабря', ['intent'=>'correction', 'parameters'=>['date'=>$date, 'stars'=>5]]);
                $withStars = $expected;
                $withStars[70] = 5;
                $check($platform.' mixed redundant and new facts still apply the new fact', MaxSearchApi::getSavedData($chat), $withStars);
                $newDate = '19.12.'.((int)date('Y') + 1);
                $run('Перенесём поездку', ['intent'=>'correction', 'parameters'=>['date'=>$newDate]]);
                $withDate = $expected;
                $withDate[73] = $newDate;
                $check($platform.' a genuinely changed delayed date is not discarded', MaxSearchApi::getSavedData($chat), $withDate);

                foreach ([
                    ['question', 'Есть ли бассейн?', 'Условия посещения бассейна можно уточнить у менеджера.'],
                    ['stop', 'Пока не буду выбирать', 'Хорошо, можно вернуться к подбору позже.'],
                ] as [$intentName, $text, $reply]) {
                    $check($platform.' nonempty delayed '.$intentName.' retains its reply',
                        $run($text, ['intent'=>$intentName, 'parameters'=>['date'=>$date], 'reply'=>$reply]),
                        [MissingFieldQuestionService::question('adults'), $reply]);
                    $check($platform.' delayed '.$intentName.' preserves independent needs and newer city',
                        MaxSearchApi::getSavedData($chat), $expected);
                }
                $check($platform.' delayed error remains on its existing error path',
                    $run('Декабря', ['_error'=>'synthetic timeout', 'intent'=>'search', 'parameters'=>['date'=>$date]]),
                    [MissingFieldQuestionService::question('adults'), MissingFieldQuestionService::question('adults')]);
                $check($platform.' delayed error preserves all saved needs', MaxSearchApi::getSavedData($chat), $expected);
            }
        } elseif ($overlapOnly) {
            require_once $tmp . '/tests/fixtures/channel_post_entry_fixture.php';
            [$pdo, $registry, $publications] = createChannelPostEntryFixture();
            $pdo->exec('ALTER TABLE conversations ADD COLUMN is_test INTEGER NOT NULL DEFAULT 0');
            MaxSearchApi::$canonicalStorage = true;
            foreach (['max','telegram'] as $index=>$platform) {
                $user=$chatBase+750+$index; $chat=$platform==='max'?-$user:$user; $chats[]=$chat;
                $enter($platform,$user,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$chat]); $id=(int)$q->fetchColumn();
                $intent=SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($intent['token']??''),'callback_id'=>'overlap.'.$user,
                    'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $seedNeeds=[65=>'4',66=>'1',70=>'4',71=>'7',72=>'8',73=>'05.04.'.((int)date('Y')+1)];
                MaxSearchApi::$needs[$chat]=$seedNeeds; MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                $native=static function(int $mid,string $text)use($user,$platform,$maxMessenger,$telegramMessenger):void {
                    IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$telegramMessenger);
                    if ($platform==='max') {
                        (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                            'update_type'=>'message_created','message'=>['sender'=>['user_id'=>$user],
                                'body'=>['mid'=>(string)$mid,'text'=>$text]],
                        ]));
                    } else {
                        TelegramWebhookHandler::dispatchUpdate(['update_id'=>$mid,'message'=>[
                            'message_id'=>$mid,'from'=>['id'=>$user],'chat'=>['id'=>$user,'type'=>'private'],'text'=>$text,
                        ]],null,$telegramMessenger);
                    }
                };
                $mid=940000+$index*100;
                $sentBefore=count($sent);AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                AiInvocationService::$duringInvoke=static function()use($native,$mid):void { $native($mid+2,'3'); };
                $native($mid+1,'8 дней');
                $check($platform.' nested newer input reaches the canonical handler during the old model call',MaxSearchApi::getAiSearchContext($chat)['adults']??null,3);
                $check($platform.' overlap invokes only the old synthetic model boundary',count(AiInvocationService::$calls),1);
                $check($platform.' old no-fact result does not repeat the newer question',array_column(array_slice($sent,$sentBefore),'text'),[MissingFieldQuestionService::question('children')]);
                $expected=$seedNeeds;$expected[67]=3;
                $check($platform.' overlap preserves newer adults and all independent needs',MaxSearchApi::getSavedData($chat),$expected);
                $q=$pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction='inbound' AND external_message_id IN (?,?)");
                $q->execute([$id,(string)($mid+1),(string)($mid+2)]);
                $check($platform.' both distinct native inputs were recorded',(int)$q->fetchColumn(),2);

                // Negative controls keep this a no-fact completion guard, not a
                // global cancellation of delayed interpretation or ordinary turns.
                MaxSearchApi::$needs[$chat]=$seedNeeds; $sentBefore=count($sent);
                $native($mid+3,'8 дней');
                $check($platform.' unchanged context still asks the ordinary next question',array_column(array_slice($sent,$sentBefore),'text'),[MissingFieldQuestionService::question('adults')]);
                MaxSearchApi::$needs[$chat]=$seedNeeds;
                AiInvocationService::$answer=['intent'=>'correction','parameters'=>['stars'=>5]];
                AiInvocationService::$duringInvoke=static function()use($native,$mid):void { $native($mid+5,'3'); };
                $native($mid+4,'8 дней');
                $expected[70]=5;
                $check($platform.' nonempty delayed result retains its independent fact and newer adults',MaxSearchApi::getSavedData($chat),$expected);
                MaxSearchApi::$needs[$chat]=$seedNeeds; $sentBefore=count($sent);
                AiInvocationService::$answer=['intent'=>'question','parameters'=>[],'reply'=>'Описание бассейна можно уточнить у менеджера.'];
                AiInvocationService::$duringInvoke=static function()use($native,$mid):void { $native($mid+7,'3'); };
                $native($mid+6,'Есть ли бассейн?');
                $check($platform.' delayed FAQ remains outside the no-fact search guard',array_column(array_slice($sent,$sentBefore),'text'),[MissingFieldQuestionService::question('children'),'Описание бассейна можно уточнить у менеджера.']);

                // A synthetic customer model answer traverses the actual dispatcher,
                // post qualification, state read-back and delivery path exactly once.
                AiInvocationService::$sol=true;
                $solMid=$mid+600;
                $solTurn=static function(string $text,array $answer,?callable $during=null)
                    use($chat,$native,$seedNeeds,&$sent,&$solMid):array {
                    MaxSearchApi::$needs[$chat]=$seedNeeds;
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    AiInvocationService::$answer=$answer+['parameters'=>[], 'sol_dialogue'=>true,
                        'sol_assessment'=>['purchase_30d_pct'=>70,'priority'=>'high']];
                    AiInvocationService::$duringInvoke=$during;
                    AiInvocationService::$calls=[];
                    $before=count($sent);
                    $native(++$solMid,$text);
                    return [array_column(array_slice($sent,$before),'text'), count(AiInvocationService::$calls)];
                };
                $ask='Подскажите, сколько взрослых поедет с вами?';
                $proposal=['intent'=>'search','dialogue_style'=>'clarification','question_field'=>'adults','question'=>$ask];
                $check($platform.' Sol asks just the missing need in one message and one call',
                    $solTurn('Хочу тихий номер',$proposal),[[$ask],1]);
                $before=count($sent);
                $native($solMid,'Хочу тихий номер');
                $check($platform.' delayed redelivery cannot call or speak twice',[count($sent)-$before,count(AiInvocationService::$calls)],[0,1]);
                $advice='Можно сравнить соседние даты и сохранить длительность поездки.';
                $check($platform.' Sol responds to a price objection without inventing a price',
                    $solTurn('Очень дорого',['intent'=>'question','reply'=>$advice]),[[$advice],1]);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusCheck;
                $before=count($sent);
                $saved=MaxSearchApi::getSavedData($chat);
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'question','parameters'=>['nights'=>'20'],'reply'=>$advice,'sol_dialogue'=>true];
                $native(++$solMid,'Что можно изменить, чтобы сэкономить?');
                $check($platform.' Sol can advise on a completed selection without silently editing it',
                    [count($sent)-$before, str_contains($sent[$before]['text']??'', $advice),
                        count(AiInvocationService::$calls), MaxSearchApi::getSavedData($chat), MaxSearchApi::getCurentStatus($chat)],
                    [1,true,1,$saved,MaxSearchApi::$statusCheck]);
                $before=count($sent);
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'question','reply'=>'Переведите деньги на карту.','sol_dialogue'=>true];
                $native(++$solMid,'Как проходит покупка тура?');
                $check($platform.' a completed selection still gives safe purchase steps, keeps the summary and never transfers money',
                    [count($sent)-$before, str_contains($sent[$before]['text']??'', 'условия отмены'),
                        str_contains($sent[$before]['text']??'', 'Параметры пока не изменены'),
                        str_contains($sent[$before]['text']??'', 'на карту'), count(AiInvocationService::$calls),
                        MaxSearchApi::getSavedData($chat), MaxSearchApi::getCurentStatus($chat)],
                    [1,true,true,false,1,$saved,MaxSearchApi::$statusCheck]);
                $check($platform.' Sol also leads a routine form turn',
                    $solTurn('Семь ночей',['dialogue_style'=>'form']+$proposal),[[$ask],1]);
                $askChildren='С вами поедут дети?';
                $childrenTurn=['intent'=>'search','dialogue_style'=>'form','question_field'=>'children',
                    'question'=>$askChildren,'parameters'=>['adults'=>5,'children'=>0,'nights'=>'20']];
                $check($platform.' a scalar uses one Sol question after the verified write',
                    $solTurn('3',$childrenTurn),[[$askChildren],1]);
                $check($platform.' wording cannot change the confirmed party or nights',
                    MaxSearchApi::getSavedData($chat),$seedNeeds+[67=>3]);
                $check($platform.' Sol sees the new party and only the outstanding question',
                    [AiInvocationService::$calls[0][3]['adults']??null,AiInvocationService::$calls[0][3]['_ask_only']??null],
                    [3,'children']);
                $check($platform.' a scalar timeout has one fallback and no retry',
                    $solTurn('3',['_error'=>true]),[[MissingFieldQuestionService::question('children')],1]);
                $check($platform.' a scalar cannot repeat a saved field',
                    $solTurn('3',$proposal),[[MissingFieldQuestionService::question('children')],1]);
                $check($platform.' a check price question reaches Sol before the local hint',
                    (static function()use($chat,&$sent,&$solMid,$native,$advice):array {
                        MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusCheck;
                        $saved=MaxSearchApi::getSavedData($chat);
                        $before=count($sent);
                        AiInvocationService::$calls=[];
                        AiInvocationService::$answer=['intent'=>'question','sol_dialogue'=>true,'parameters'=>['nights'=>'18'],'reply'=>$advice];
                        $native(++$solMid,'Сколько стоит?');
                        return [count($sent)-$before,str_contains($sent[$before]['text']??'', $advice),
                            count(AiInvocationService::$calls),MaxSearchApi::getSavedData($chat)===$saved];
                    })(),[1,true,1,true]);
                $check($platform.' Sol uses actual missing field after applying the answer',
                    $solTurn('Взрослых будет трое',['parameters'=>['adults'=>3]]+$proposal),
                    [[MissingFieldQuestionService::question('children')],1]);
                foreach (['Из какого города планируете вылет?', 'Есть места! Сколько взрослых?', 'Сколько взрослых? Куда летите?',
                    'Цена 80000 ₽. Сколько взрослых?', 'Приоритет высокий. Сколько взрослых?', ['Сколько взрослых?']] as $bad) {
                    $check($platform.' unsupported, conflicting or internal question keeps the safe prompt',
                        $solTurn('Рассматриваю тихое место',['question'=>$bad]+$proposal),
                        [[MissingFieldQuestionService::question('adults')],1]);
                }
                $faq='В публикации нет информации о бассейне.';
                $verify=' Чтобы проверить условия, напишите «Позвать менеджера».';
                $unknown='У меня нет подтверждённых данных об этих условиях.'.$verify;
                $check($platform.' Sol answers FAQ without a second questionnaire',
                    $solTurn('А там есть бассейн?',['intent'=>'question','reply'=>$faq]),[[$faq.$verify],1]);
                $check($platform.' exact publication fact can be quoted without claiming current availability',
                    SolDialogueText::reply('В публикации указано: «Есть бассейн».',false,'Есть бассейн?', "Описание. Есть бассейн. Рядом пляж."),
                    'В публикации указано: «Есть бассейн».');
                $check($platform.' do not quote a negated fragment as fact',
                    SolDialogueText::reply('В публикации указано: «Есть бассейн».',false,'Есть бассейн?', 'Не сказано, что есть бассейн.'),$unknown);
                $check($platform.' a price inquiry cannot silently supply an invented party',
                    $solTurn('Сколько стоит?',['intent'=>'question','parameters'=>['adults'=>5,'nights'=>'20'],'reply'=>$advice]),
                    [[$advice],1]);
                $check($platform.' advice cannot overwrite a saved need',MaxSearchApi::getSavedData($chat),$seedNeeds);
                $check($platform.' price verification gives an actionable option',
                    $solTurn('Сколько стоит?',['intent'=>'question','reply'=>'Стоимость 120000 руб.']),
                    [['Актуальную цену на ваши даты нужно уточнить у туроператора.'.$verify],1]);
                [$buyReplies,$buyCalls]=$solTurn('Как купить тур?',['intent'=>'question','reply'=>'Бронь оформлена.']);
                $check($platform.' Sol replaces an unsafe purchase claim once without changing trip needs',
                    [$buyCalls,count($buyReplies),str_contains($buyReplies[0]??'', 'условия отмены'),
                        str_contains($buyReplies[0]??'', 'Бронь'),MaxSearchApi::getSavedData($chat)],
                    [1,1,true,false,$seedNeeds]);
                foreach (['Номер доступен за 85000 ₽.', 'Менеджеру уже передала.', 'Ваш приоритет высокий, вероятность 70%.',
                    'В публикации указано: «Есть бассейн».', 'В отеле есть бассейн.', 'Конечно, есть.',
                    'Да, места точно есть.', 'Заявка уже у менеджера.', 'Бронь оформлена.', 'Да, этот тур стоит восемьдесят евро.',
                    'Напишите в https://example.invalid/', ['invalid']] as $bad) {
                    $check($platform.' unsafe FAQ does not expose a claim or rating',
                        $solTurn('Есть ли бассейн?',['intent'=>'question','reply'=>$bad]),
                        [[$unknown],1]);
                }
                $check($platform.' Sol respects refusal without asking another question',
                    $solTurn('Пока не буду выбирать',['intent'=>'stop','reply'=>'Хорошо. Сколько взрослых?']),[['Хорошо.'],1]);
                foreach (['waiting_manager','manager'] as $owner) {
                    $change=static function()use($pdo,$id,$owner):void {
                        $pdo->prepare('UPDATE conversations SET status=?,manager_id=? WHERE id=?')
                            ->execute([$owner,$owner==='manager'?1:null,$id]);
                    };
                    $check($platform.' no scalar reply after a concurrent '.$owner,
                        $solTurn('3',$childrenTurn,$change),[[],1]);
                    $pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL WHERE id={$id}");
                    foreach ([$proposal,['intent'=>'question','reply'=>$faq],['_error'=>true]] as $race) {
                        $check($platform.' Sol is silent after a concurrent '.$owner,
                            $solTurn('А там есть бассейн?',$race,$change),[[],1]);
                        $pdo->exec("UPDATE conversations SET status='ai',manager_id=NULL WHERE id={$id}");
                    }
                }
                $check($platform.' newer recorded turn prevents stale Sol FAQ',
                    $solTurn('А там есть бассейн?',['intent'=>'question','reply'=>$faq],
                        static function()use($platform,$user,$chat,$solMid):void {
                            ConversationRecorder::inbound(IncomingMessage::text($platform,$user,$chat,(string)($solMid+100),'Стоп'));
                        }),[[],1]);
                // A short question in an ordinary native conversation used to
                // skip inference and set Moscow as a silent departure default.
                $plainUser=$user+20000;
                $plainChat=$platform==='max'?-$plainUser:$plainUser;
                $chats[]=$plainChat;
                MaxSearchApi::$statuses[$plainChat]=MaxSearchApi::$statusAi;
                $plainReply='Сначала сравним варианты. Какой отдых вы предпочитаете?';
                AiInvocationService::$answer=['intent'=>'question','sol_dialogue'=>true,'parameters'=>[],'reply'=>$plainReply];
                AiInvocationService::$calls=[];
                $before=count($sent);
                (new IncomingUpdateDispatcher())->dispatch(
                    IncomingMessage::text($platform,$plainUser,$plainChat,(string)(++$solMid),'С чего начать?'));
                $check($platform.' short non-hotel question uses Sol once without a default departure',
                    [SourceHandlingService::qualifyingTurn($plainChat),array_column(array_slice($sent,$before),'text'),
                        count(AiInvocationService::$calls),MaxSearchApi::getAiSearchContext($plainChat)],
                    [false,[$plainReply],1,[]]);
                $askCity='Из какого города вам удобно вылететь?';
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['country'=>'Египет'],
                    'sol_dialogue'=>true,'dialogue_style'=>'clarification','question'=>$askCity,'question_field'=>'city'];
                $before=count($sent);
                (new IncomingUpdateDispatcher())->dispatch(
                    IncomingMessage::text($platform,$plainUser,$plainChat,(string)(++$solMid),'Хочу в Египет'));
                $check($platform.' ordinary intake keeps confirmed country and asks for departure once',
                    [array_column(array_slice($sent,$before),'text'), count(AiInvocationService::$calls),
                        MaxSearchApi::getAiSearchContext($plainChat)['country']??null],
                    [[$askCity],2,'Египет']);
                // The transport stub does not normally mirror a synthetic send.
                $check($platform.' mirror the delivered question',ConversationRecorder::outbound($platform,$plainChat,$askCity),true);
                $q=$pdo->prepare('SELECT text,metadata_json FROM messages WHERE conversation_id=(SELECT id FROM conversations WHERE channel=? AND external_chat_id=? LIMIT 1) ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$plainChat]);
                $record=$q->fetch(PDO::FETCH_ASSOC);
                $receipt=json_decode($record['metadata_json'],true);
                $check($platform.' only the rendered message has Sol authorship',
                    [NativeReviewEvidence::reply($platform,$record['text'],$receipt),
                     NativeReviewEvidence::reply($platform,'Другая реплика',$receipt)],
                    [['kind'=>'sol_question','basis'=>'recorded_send'],null]);
                $recordInput=static function()use($platform,$plainUser,$plainChat,&$solMid):array {
                    ConversationRecorder::inbound(IncomingMessage::text($platform,$plainUser,$plainChat,(string)(++$solMid),'А почему?'));
                    $input=ConversationRecorder::solInputId($plainChat);
                    return ConversationRecorder::solHistory($plainChat,$input);
                };
                $check($platform.' an ordinary chat has its own preceding verified pair',
                    $recordInput()['messages']??[],[['role'=>'customer','text'=>'Хочу в Египет'],['role'=>'assistant','text'=>$askCity]]);
                $check($platform.' no skipping across another input',$recordInput(),[]);
                $budgetQuestion='Какой общий бюджет на всех вы рассматриваете?';
                $ready=array_diff_key($seedNeeds,[72=>true])+[67=>2,68=>0];
                MaxSearchApi::$needs[$plainChat]=$ready;
                MaxSearchApi::$statuses[$plainChat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['sol_dialogue'=>true,'intent'=>'search','parameters'=>['nights'=>'21'],
                    'question_field'=>'budget','question'=>$budgetQuestion,'dialogue_style'=>'form'];
                $before=count($sent);
                (new IncomingUpdateDispatcher())->dispatch(
                    IncomingMessage::text($platform,$plainUser,$plainChat,(string)(++$solMid),'7'));
                $check($platform.' optional Sol budget stays in one actionable summary after a short final answer',
                    [count($sent)-$before,count(AiInvocationService::$calls),str_contains(end($sent)['text'],$budgetQuestion),
                     str_contains(end($sent)['text'],'можно не указывать'),count(end($sent)['buttons']),
                     MaxSearchApi::getAiSearchContext($plainChat)['nights']??null],[1,1,true,true,3,'7']);
                $before=count($sent);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAdults;
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'question','sol_dialogue'=>true,'parameters'=>['adults'=>6],'reply'=>$advice];
                $native(++$solMid,'Как сэкономить?');
                $check($platform.' a question during a wizard gets advice without advancing it',
                    [array_column(array_slice($sent,$before),'text'), count(AiInvocationService::$calls),MaxSearchApi::getCurentStatus($chat)],
                    [[$advice],1,MaxSearchApi::$statusAdults]);
                foreach ([['_error'=>'TIMEOUT'],['intent'=>'search','parameters'=>['adults'=>6]],
                    ['intent'=>'question','reply'=>'Подборка готова.']] as $failure) {
                    $before=count($sent);
                    $saved=MaxSearchApi::getSavedData($chat);
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusContryChoose;
                    AiInvocationService::$calls=[];
                    AiInvocationService::$answer=$failure+['sol_dialogue'=>true,'parameters'=>[]];
                    $native(++$solMid,'Как подобрать тур с детьми?');
                    $check($platform.' failed advice cannot fall through to a second inference or leave the wizard',
                        [count($sent)-$before, count(AiInvocationService::$calls),MaxSearchApi::getCurentStatus($chat),
                         MaxSearchApi::getSavedData($chat)===$saved,str_contains(end($sent)['text'],'Подборка готова')],
                        [1,1,MaxSearchApi::$statusContryChoose,true,false]);
                }
                // Finish a different conversation. This test deliberately hands
                // off and the overlap cases below still need the original AI owner.
                $dateUser=$user+40000;
                $dateChat=$platform==='max'?-$dateUser:$dateUser;
                $chats[]=$dateChat;
                $enter($platform,$dateUser,$publications[$platform]['start_payload']);
                $dateId=ConversationControlService::statusByChat($platform,$dateChat)['id'];
                $dateHotel=SourceHotelIntentService::current((int)$dateId);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.$dateHotel['token'],'callback_id'=>'sol.date.'.$dateUser,
                    'user'=>['chat_id'=>$dateChat,'external_user_id'=>$dateUser]]);
                $dateTurn=static function(string $text)use($platform,$dateUser,$dateChat,&$solMid):void {
                    (new IncomingUpdateDispatcher())->dispatch(
                        IncomingMessage::text($platform,$dateUser,$dateChat,(string)(++$solMid),$text));
                };
                MaxSearchApi::$needs[$dateChat]=array_diff_key($seedNeeds,[73=>true])+[67=>2,68=>0];
                MaxSearchApi::$statuses[$dateChat]=MaxSearchApi::$statusAi;
                $monthQuestion='В каком месяце планируете вылет?';
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'search','sol_dialogue'=>true,'parameters'=>['date'=>'10.02.2031'],
                    'question_field'=>'date','question'=>$monthQuestion,'dialogue_style'=>'form'];
                $before=count($sent);
                $dateTurn('с10');
                $check($platform.' an incomplete date needs only the month and never a guessed departure',
                    [array_column(array_slice($sent,$before),'text'),count(AiInvocationService::$calls),
                     AiInvocationService::$calls[0][3]['_ask_month']??null,MaxSearchApi::getAiMissingFields($dateChat)],
                    [[$monthQuestion],1,true,['date']]);
                $check($platform.' mirror month question',ConversationRecorder::outbound($platform,$dateChat,$monthQuestion),true);
                $year=(int)date('Y')+1;
                $before=count($sent);
                $dateTurn("В августе $year");
                $check($platform.' a month directly after a day completes that date once',
                    [MaxSearchApi::getAiSearchContext($dateChat)['date']??null,count($sent)-$before,
                        count(AiInvocationService::$calls),ConversationControlService::statusByChat($platform,$dateChat)['status']],
                    ["10.08.$year",1,1,'waiting_manager']);
                // A question can also contain the last real need for the hotel
                // request. Pure FAQs never authorize queue entry on their own.
                $mixUser=$user+30000;
                $mixChat=$platform==='max'?-$mixUser:$mixUser;
                $chats[]=$mixChat;
                $enter($platform,$mixUser,$publications[$platform]['start_payload']);
                $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute([$platform,(string)$mixChat]);
                $mixId=(int)$q->fetchColumn();
                $mixHotel=SourceHotelIntentService::current($mixId);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($mixHotel['token']??''),'callback_id'=>'sol.mix.'.$mixUser,
                    'user'=>['chat_id'=>$mixChat,'external_user_id'=>$mixUser]]);
                $mixTurn=static function(array $needs,string $text,?array $parameters)
                    use($platform,$mixUser,$mixChat,$mixId,$pdo,&$solMid,&$sent):array {
                    MaxSearchApi::$needs[$mixChat]=$needs;
                    MaxSearchApi::$statuses[$mixChat]=MaxSearchApi::$statusAi;
                    AiInvocationService::$answer=$parameters===null?['_error'=>true]:
                        ['intent'=>'question','sol_dialogue'=>true,'parameters'=>$parameters,'reply'=>'Какой вариант вам подходит?'];
                    AiInvocationService::$calls=[];
                    $before=count($sent);
                    (new IncomingUpdateDispatcher())->dispatch(
                        IncomingMessage::text($platform,$mixUser,$mixChat,(string)(++$solMid),$text));
                    return [count($sent)-$before, count(AiInvocationService::$calls),
                        (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$mixId} AND event_type='manager_request'")->fetchColumn(),
                        ConversationControlService::statusByChat($platform,$mixChat)['status']];
                };
                $allNeeds=$seedNeeds+[67=>2,68=>1,69=>'5'];
                $check($platform.' previous complete trip cannot hand off on an FAQ',
                    $mixTurn($allNeeds,'А какие есть варианты?',[]),[1,1,0,'ai']);
                $check($platform.' age in a hotel FAQ alone cannot hand off',
                    $mixTurn(array_diff_key($allNeeds,[69=>true]),'Есть ли в отеле детский клуб для ребёнка 5 лет?',
                        ['child_ages'=>[5]]),[1,1,0,'ai']);
                $check($platform.' hotel FAQ with an age stays out of the queue even on timeout',
                    $mixTurn(array_diff_key($allNeeds,[69=>true]),'Есть ли в отеле детский клуб для ребёнка 5 лет?',
                        null),[1,1,0,'ai']);
                $check($platform.' mixed question completing the hotel request hands off exactly once',
                    $mixTurn(array_diff_key($allNeeds,[72=>true]),'На семь ночей, какие есть варианты?',
                        ['nights'=>'7']),[1,1,1,'waiting_manager']);
                AiInvocationService::$sol=false;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];

                // Separate, fully synthetic source-qualified conversation:
                // the terminal manager handoff must not alter the pre-existing
                // overlap fixture's dialogue or its later negative controls.
                // Use explicit nights; the observed "7 days" is not permission
                // to assume seven nights.
                $quickUser=$user+10000;
                $quickChat=$platform==='max' ? -$quickUser : $quickUser;
                $chats[]=$quickChat;
                $enter($platform,$quickUser,$publications[$platform]['start_payload']);
                $query=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $query->execute([$platform,(string)$quickChat]);
                $quickId=(int)$query->fetchColumn();
                $quickIntent=SourceHotelIntentService::current($quickId);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($quickIntent['token']??''),
                    'callback_id'=>'quick-children.'.$quickUser,
                    'user'=>['chat_id'=>$quickChat,'external_user_id'=>$quickUser]]);
                $quickNative=static function(int $msgId,string $text)use($quickUser,$platform,$maxMessenger,$telegramMessenger):void {
                    IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$telegramMessenger);
                    if ($platform==='max') {
                        (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                            'update_type'=>'message_created',
                            'message'=>['sender'=>['user_id'=>$quickUser],
                                'body'=>['mid'=>(string)$msgId,'text'=>$text]],
                        ]));
                    } else {
                        TelegramWebhookHandler::dispatchUpdate(['update_id'=>$msgId,'message'=>[
                            'message_id'=>$msgId,'from'=>['id'=>$quickUser],
                            'chat'=>['id'=>$quickUser,'type'=>'private'],'text'=>$text,
                        ]],null,$telegramMessenger);
                    }
                };
                $quickNeeds=$seedNeeds;
                $quickNeeds[67]=2;
                unset($quickNeeds[68],$quickNeeds[72]);
                $quickMid=$mid+300;
                MaxSearchApi::$needs[$quickChat]=$quickNeeds;
                MaxSearchApi::$statuses[$quickChat]=MaxSearchApi::$statusAi;
                AiInvocationService::$calls=[];
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['nights'=>'7']];
                AiInvocationService::$duringInvoke=null;
                $ordinaryBefore=count($sent);
                $quickNative($quickMid,'7 ночей');
                $check($platform.' ordinary child question remains without newer input',
                    array_column(array_slice($sent,$ordinaryBefore),'text'),
                    [MissingFieldQuestionService::question('children')]);

                MaxSearchApi::$needs[$quickChat]=$quickNeeds;
                MaxSearchApi::$statuses[$quickChat]=MaxSearchApi::$statusAi;
                $queuedChild=IncomingMessage::text($platform,$quickUser,$quickChat,(string)($quickMid+2),'Дети нет');
                $queuedRecorded=false;
                AiInvocationService::$answer=['intent'=>'search','parameters'=>['nights'=>'7']];
                AiInvocationService::$calls=[];
                AiInvocationService::$duringInvoke=static function()use($queuedChild,&$queuedRecorded):void {
                    $queuedRecorded=ConversationRecorder::inbound($queuedChild);
                };
                $beforeQuestion=count($sent);
                $eventsBefore=(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$quickId} AND event_type='manager_request'")->fetchColumn();
                $quickNative($quickMid+1,'7 ночей');
                $check($platform.' newer child input recorded during older model boundary',$queuedRecorded,true);
                $check($platform.' old duration response suppresses stale child question',
                    array_column(array_slice($sent,$beforeQuestion),'text'),[]);
                $quickContext=MaxSearchApi::getAiSearchContext($quickChat);
                $check($platform.' older turn leaves queued child input unapplied',
                    [$quickContext['nights']??null,$quickContext['children']??null],['7',null]);
                $check($platform.' queued child input does not prematurely hand off',
                    (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$quickId} AND event_type='manager_request'")->fetchColumn(),$eventsBefore);

                // Resume exactly this already recorded native message; no replay
                // of the recorder or second customer-message insertion.
                AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                SourceHandlingService::handle($queuedChild);
                (new DialogueController())->handleIncomingMessage($queuedChild);
                $quickContext=MaxSearchApi::getAiSearchContext($quickChat);
                $check($platform.' newer answer retains nights, date and zero children',
                    [$quickContext['nights']??null,$quickContext['date']??null,$quickContext['children']??null],
                    ['7','05.04.'.((int)date('Y')+1),0]);
                $quickReplies=array_column(array_slice($sent,$beforeQuestion),'text');
                $check($platform.' no stale child question around single handoff',
                    [count($quickReplies),str_contains(implode(' ',$quickReplies),'Будут дети?')],[1,false]);
                $check($platform.' newer child answer hands off once',
                    (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$quickId} AND event_type='manager_request'")->fetchColumn(),$eventsBefore+1);

                // Two native messages can overlap after the first inserts a value
                // row and before its collector restores the free-text boundary.
                MaxSearchApi::$exposeInsertedNeedStatus=true;
                // The first message names no year. March 7 itself still counts.
                $today=new DateTimeImmutable('today');
                $date='07.03.'.((int)$today->format('Y')+(int)($today->format('md')>'0307'));
                MaxSearchApi::$needs[$chat]=$seedNeeds;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusDate;
                MaxSearchApi::$lastValues[$chat][MaxSearchApi::$statusDate]='';
                AiInvocationService::$calls=[]; $sentBefore=count($sent);
                $native($mid+10,'Одна');
                $check($platform.' an actual empty date prompt keeps its wizard owner',
                    [MaxSearchApi::getSavedData($chat),count(AiInvocationService::$calls),
                        str_contains(implode("\n",array_column(array_slice($sent,$sentBefore),'text')),'Не получилось распознать дату')],
                    [$seedNeeds,0,true]);
                $editNeeds=[66=>1,67=>2,68=>0,72=>'8',73=>$date];
                MaxSearchApi::$needs[$chat]=$editNeeds;
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAdults;
                MaxSearchApi::$lastValues[$chat][MaxSearchApi::$statusAdults]=2;
                MaxSearchApi::setEditMode($chat,'adults');
                $native($mid+11,'Самара');
                $check($platform.' explicit editing keeps its strict field owner',MaxSearchApi::getSavedData($chat),$editNeeds);
                MaxSearchApi::setEditMode($chat,'');
                foreach ([
                    ['seed'=>[66=>'1',70=>'4',71=>'7',72=>'6'],
                        'first'=>'С 7 марта из Самары, хочу спокойный отдых','second'=>'Одна',
                        'transient'=>MaxSearchApi::$statusDate,'adults'=>1,'children'=>null],
                    ['seed'=>[66=>'1',68=>0,70=>'4',71=>'7',72=>'9',73=>$date],
                        'first'=>'3 взрослых','second'=>'Самара',
                        'transient'=>MaxSearchApi::$statusAdults,'adults'=>3,'children'=>0],
                ] as $caseIndex=>$case) {
                    $caseMid=$mid+20+$caseIndex*10;
                    MaxSearchApi::$needs[$chat]=$case['seed'];
                    MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    PendingMonthStore::clear($chat);
                    AiInvocationService::$calls=[];
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                    $observedStatus=null;
                    AiInvocationService::$duringInvoke=static function()use($native,$caseMid,$case,$chat,&$observedStatus):void {
                        $observedStatus=MaxSearchApi::getCurentStatus($chat);
                        $native($caseMid+1,$case['second']);
                    };
                    $sentBefore=count($sent);
                    $native($caseMid,$case['first']);
                    $label=$platform.' split source input '.$caseIndex;
                    $check($label.' exposes the inserted field while the first model call is pending',$observedStatus,$case['transient']);
                    $context=MaxSearchApi::getAiSearchContext($chat);
                    $check($label.' retains both messages as current trip facts',
                        [$context['city']??null,$context['date']??null,$context['adults']??null,$context['children']??null],
                        ['Самара',$date,$case['adults'],$case['children']]);
                    $texts=array_column(array_slice($sent,$sentBefore),'text');
                    $check($label.' never treats the second fact as a wizard format error',
                        preg_match('/Не получилось распознать|Введите количество|Укажите количество/ui',implode("\n",$texts)),0);
                    $check($label.' needs no second model call',count(AiInvocationService::$calls),1);
                    $q=$pdo->prepare("SELECT COUNT(*) FROM messages WHERE conversation_id=? AND direction='inbound' AND external_message_id IN (?,?)");
                    $q->execute([$id,(string)$caseMid,(string)($caseMid+1)]);
                    $check($label.' records both distinct native messages',(int)$q->fetchColumn(),2);
                    $q=$pdo->prepare("SELECT COUNT(*) FROM conversation_events WHERE conversation_id=? AND event_type='manager_request'");
                    $q->execute([$id]);
                    $check($label.' hands off once only when all essential needs are known',(int)$q->fetchColumn(),$caseIndex);
                }
                MaxSearchApi::$exposeInsertedNeedStatus=false;
            }
        } elseif ($clarificationOnly) {
            require_once $tmp . '/tests/fixtures/channel_post_entry_fixture.php';
            [$pdo, $registry, $publications] = createChannelPostEntryFixture();
            $pdo->exec('ALTER TABLE conversations ADD COLUMN is_test INTEGER NOT NULL DEFAULT 0');
            MaxSearchApi::$canonicalStorage = true;
            $countryHelp = 'Если пока не выбрали страну, можем обсудить варианты. Можно рассказать, какой отдых вам хочется, или написать «Позвать менеджера» — он поможет с выбором направления.';
            $choiceQuestion = 'Какое из двух направлений проверить первым? Напишите название.';
            foreach (['Где дешевле, Пхукет или Турция?', 'Пхукет или Турция?', 'Пхукет или Турция на 8 ночей',
                'Не Пхукет, а Турция', 'Пхукет или Турция, позовите менеджера', 'Пхукет или отель в Турции',
                'Пхукет или Турция или Индонезия', 'Пхукет или пхукет', 'Неизвестно или Турция',
                'Самара или Минск', 'Пхукет или Турция, не пишите', 'Бали или на Бали', 'Као-Лак либо Каолак',
                'Египет, не Турция', 'Не Египет, а Турция', 'Египет и Турция, позовите менеджера',
                'Египет и Турция?', 'Турция, Египет, Индонезия', 'Шри-Ланка и Шри Ланка',
                'Египет, /start', 'вылет из Египта и Турция', 'Египет и Турция на неделю',
                'Шри Ланка', 'Турция, Белек', 'Египет и Хургада'] as $notPair) {
                $check('only a complete destination pair can trigger a choice: '.$notPair,
                    DestinationResolver::isDestinationPair($notPair), false);
            }
            $tourHelp = 'Посмотреть варианты по вашим условиям можно кнопкой «Показать туры» в сообщении с итогами. Если нужна помощь с выбором, нажмите «Подобрать с менеджером» там же.';
            $native = static function (string $platform, int $user, int $mid, string $text) use ($maxMessenger, $telegramMessenger): void {
                IntegrationRegistry::useMessenger($platform === 'max' ? $maxMessenger : $telegramMessenger);
                if ($platform === 'max') {
                    (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                        'update_type'=>'message_created', 'message'=>['sender'=>['user_id'=>$user],
                            'body'=>['mid'=>(string)$mid, 'text'=>$text]],
                    ]));
                } else {
                    TelegramWebhookHandler::dispatchUpdate(['update_id'=>$mid, 'message'=>[
                        'message_id'=>$mid, 'from'=>['id'=>$user], 'chat'=>['id'=>$user, 'type'=>'private'], 'text'=>$text,
                    ]], null, $telegramMessenger);
                }
            };
            $mid = 930000;
            foreach (['max','telegram'] as $index=>$platform) {
                $user = $chatBase + 8000 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $enter($platform, $user);
                MaxSearchApi::$needs[$chat] = [65=>'4'];
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                AiInvocationService::$calls = [];
                $sentBefore = count($sent);
                $native($platform, $user, ++$mid, 'Пхукет или Индонезия');
                $check($platform.' ordinary country turn keeps the departure and asks which destination first',
                    [array_column(array_slice($sent,$sentBefore),'text'), MaxSearchApi::getAiSearchContext($chat), AiInvocationService::$calls],
                    [[$choiceQuestion], ['city'=>'Самара'], []]);
                $native($platform, $user, ++$mid, 'Индонезия');
                $check($platform.' explicit destination after the pair advances to party size',
                    [MaxSearchApi::getAiSearchContext($chat), end($sent)['text'] ?? null],
                    [['city'=>'Самара','country'=>'Индонезия'], MissingFieldQuestionService::question('adults')]);
            }
            foreach (['Рассматриваю Турцию и Гоа', 'Мы рассмотрим: Египет, Вьетнам или Шри Ланка.',
                'Гоа, Шри-Ланка, Вьетнам, Египет', 'Бали / Египет / Као Лак',
                'Турция либо Вьетнам либо Индонезия'] as $list) {
                $check('recognize complete destination list: '.$list, DestinationResolver::isDestinationList($list), true);
            }
            foreach (['Турция или Египет', 'Рассматриваем Египет, Хургада', 'Шри-Ланка, Шри Ланка, Шри-Ланку',
                'Египет, Индонезия, не Турция', 'Египет, Турция, Шри-Ланка?', 'Бали, Индонезия, отель',
                'Рассматриваем Египет, Гоа, сколько стоит', 'Египет, Вьетнам, Гоа, на 7 ночей',
                'Египет, Вьетнам, Гоа, позовите менеджера', 'Египет, Гоа, Турция, не пишите',
                'Сравните Египет, Вьетнам и Турцию', 'Египет, Самара, Турция', 'из Самары, Бали, Египет',
                'Египет, Вьетнам, Гоа, бронь', 'Египет, Вьетнам, Гоа, /start'] as $other) {
                $check('leave mixed or ambiguous reply with its owner: '.$other, DestinationResolver::isDestinationList($other), false);
            }
            // A list of possible destinations is a qualification answer. A rejected
            // model reply would otherwise send the generic verification fallback.
            foreach (['max','telegram'] as $index=>$platform) {
                $user = $chatBase + 8110 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $base = $publications[$platform];
                $post = $registry->registerPublication('anytour', $platform, $base['bot_key'], $base['channel_id'],
                    $platform === 'max' ? 'mid.multi.destinations' : '993', ['text'=>'Отдых на море в мае','format'=>'native']);
                $messenger = $platform === 'max' ? $maxMessenger : $telegramMessenger;
                $mirror = new ReflectionProperty($messenger, 'recordOutbound');
                $mirror->setValue($messenger, true);
                $enter($platform, $user, $post['start_payload']);
                // The native tail must be strictly newer than the publication entry.
                $pdo->exec("UPDATE post_entries SET created_at=datetime('now','-1 minute') WHERE conversation_id IN
                    (SELECT id FROM conversations WHERE external_chat_id='$chat')");
                MaxSearchApi::$needs[$chat] = [65=>'4'];
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                $year = (int)date('Y')+1;
                PendingMonthStore::set($chat, 5, $year, true, ['kind'=>'window','from'=>"02.05.$year",'to'=>"05.05.$year"]);
                $period = PendingMonthStore::get($chat);
                $savedSol = AiInvocationService::$sol;
                $savedAnswer = AiInvocationService::$answer;
                AiInvocationService::$sol = true;
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'question', 'parameters'=>[], 'reply'=>''];
                $sentBefore = count($sent);
                AiInvocationService::$calls = []; MaxSearchApi::$parameterWrites = [];
                $optionsText = 'Рассматриваем Шри-Ланка, Гоа, Вьетнам, Египет';
                $native($platform, $user, ++$mid, $optionsText);
                $check($platform.' several destinations advance to shared trip needs without choosing one',
                    [array_column(array_slice($sent,$sentBefore),'text'), count(AiInvocationService::$calls),
                     MaxSearchApi::$parameterWrites, MaxSearchApi::getSavedData($chat), DestinationResolver::getStored($chat),
                     PendingMonthStore::get($chat)===$period],
                    [['Сколько взрослых и детей поедет и на сколько ночей? Если будут дети, укажите их возраст на момент поездки.'],
                     0, [], [65=>'4'], [], true]);
                $native($platform, $user, $mid, $optionsText);
                $check($platform.' redelivery of an options list is silent', count($sent)-$sentBefore, 1);
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'search',
                    'parameters'=>['country'=>'Турция']];
                $native($platform, $user, ++$mid, '2 взрослых, без детей, на 7 ночей');
                $needs = MaxSearchApi::getAiSearchContext($chat);
                $check($platform.' party and nights after a list do not select a destination',
                    [$needs['adults']??null, $needs['children']??null, $needs['nights']??null, $needs['country']??null,
                     $needs['city']??null, PendingMonthStore::get($chat), end($sent)['text']??null, count(AiInvocationService::$calls)],
                    [2,0,'7',null,'Самара',$period,'С какого направления начнём поиск?',0]);
                MaxSearchApi::$needs[$chat] = [65=>'4'];
                $native($platform, $user, ++$mid, $optionsText);
                $native($platform, $user, ++$mid, '2 взрослых, 1 ребёнок 6 лет, 9 ночей');
                $needs = MaxSearchApi::getAiSearchContext($chat);
                $check($platform.' labelled family reply keeps the age and nights separate from dates and countries',
                    [$needs['adults']??null, $needs['children']??null, $needs['child_ages']??null, $needs['nights']??null,
                     $needs['country']??null, PendingMonthStore::get($chat), count(AiInvocationService::$calls)],
                    [2,1,'6','9',null,$period,0]);
                foreach ([
                    ['7 ночей', 'Сколько взрослых и детей поедет? Если будут дети, укажите их возраст на момент поездки.', '2 взрослых, без детей'],
                    ['на 7 ночей', 'Сколько взрослых и детей поедет? Если будут дети, укажите их возраст на момент поездки.', '2 взрослых, детей нет'],
                    ['2 взрослых, без детей', MissingFieldQuestionService::question('nights'), '7'],
                ] as [$partial, $ask, $rest]) {
                    MaxSearchApi::$needs[$chat] = [65=>'4'];
                    AiInvocationService::$calls = [];
                    $native($platform, $user, ++$mid, $optionsText);
                    $native($platform, $user, ++$mid, $partial);
                    $prompt = end($sent)['text'] ?? null;
                    $native($platform, $user, ++$mid, $rest);
                    $needs = MaxSearchApi::getAiSearchContext($chat);
                    $check($platform.' partial answer after alternatives asks only the remaining question: '.$partial,
                        [$prompt, $needs['adults']??null, $needs['children']??null, $needs['nights']??null,
                         $needs['country']??null, PendingMonthStore::get($chat)===$period, count(AiInvocationService::$calls),
                         end($sent)['text']??null],
                        [$ask,2,0,'7',null,true,0,'С какого направления начнём поиск?']);
                }
                AiInvocationService::$calls = [];
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'question', 'parameters'=>[], 'reply'=>'Цена 90000 рублей.'];
                foreach ([
                    [[72=>'7'], 'Сколько взрослых и детей поедет? Если будут дети, укажите их возраст на момент поездки.'],
                    [[67=>'2',68=>'1'], MissingFieldQuestionService::question('child_ages')],
                    [[67=>'2',68=>'0',72=>'7'], 'С какого направления начнём поиск?'],
                    [[67=>'2',68=>'0'], MissingFieldQuestionService::question('nights')],
                ] as [$known, $expected]) {
                    $before = MaxSearchApi::$needs[$chat] = [65=>'4'] + $known;
                    $sentBefore = count($sent);
                    $native($platform, $user, ++$mid, 'Турция, Шри Ланка или Гоа');
                    $check($platform.' list asks only an open need: '.$expected,
                        [array_column(array_slice($sent,$sentBefore),'text'), count(AiInvocationService::$calls),
                         MaxSearchApi::getSavedData($chat), PendingMonthStore::get($chat)],
                        [[$expected], 0, $before, $period]);
                }
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'search', 'parameters'=>[]];
                $native($platform, $user, ++$mid, 'Турция');
                $check($platform.' explicit follow-up selection is accepted and retains the original window',
                    [MaxSearchApi::getAiSearchContext($chat)['country'] ?? null, PendingMonthStore::get($chat)],
                    ['Турция', $period]);
                MaxSearchApi::$needs[$chat] = [65=>'4'];
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'search', 'parameters'=>['country'=>'Турция']];
                $native($platform, $user, ++$mid, $optionsText);
                $native($platform, $user, ++$mid, '2 взрослых, 1 ребёнок, на 7 ночей');
                $agesPrompt = end($sent)['text'] ?? null;
                $native($platform, $user, ++$mid, '1 ребёнок');
                $check($platform.' repeated child count never supplies a missing age',
                    [MaxSearchApi::getAiSearchContext($chat)['child_ages']??null, end($sent)['text']??null],
                    [null, MissingFieldQuestionService::question('child_ages')]);
                $native($platform, $user, ++$mid, '6');
                $needs = MaxSearchApi::getAiSearchContext($chat);
                $check($platform.' child age still open after family count and duration',
                    [$agesPrompt, $needs['adults']??null, $needs['children']??null, $needs['child_ages']??null,
                     $needs['nights']??null, $needs['country']??null, PendingMonthStore::get($chat)===$period],
                    [MissingFieldQuestionService::question('child_ages'),2,1,'6','7',null,true]);
                MaxSearchApi::$needs[$chat] = [65=>'4'];
                $native($platform, $user, ++$mid, $optionsText);
                $native($platform, $user, ++$mid, '2');
                $native($platform, $user, ++$mid, '2 взрослых');
                $childPrompt = end($sent)['text'] ?? null;
                $native($platform, $user, ++$mid, '1 ребёнок');
                $native($platform, $user, ++$mid, '6 лет');
                $native($platform, $user, ++$mid, 'на 7 ночей');
                $needs = MaxSearchApi::getAiSearchContext($chat);
                $check($platform.' clarification then one field per turn does not infer a country, date or missing age',
                    [$childPrompt, $needs['adults']??null, $needs['children']??null, $needs['child_ages']??null,
                     $needs['nights']??null, $needs['country']??null, PendingMonthStore::get($chat)===$period],
                    [MissingFieldQuestionService::question('children'),2,1,'6','7',null,true]);
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'search', 'parameters'=>[]];
                PendingMonthStore::set($chat, 5, $year);
                foreach ([
                    [[67=>'2',68=>'0'], '7', 'nights', '7'],
                    [[67=>'2',68=>'1'], '5', 'child_ages', '5'],
                    [[], '4', 'adults', null],
                ] as [$known, $number, $field, $expected]) {
                    MaxSearchApi::$needs[$chat] = [65=>'4'] + $known;
                    $native($platform, $user, ++$mid, $optionsText);
                    $native($platform, $user, ++$mid, $number);
                    $context = MaxSearchApi::getAiSearchContext($chat);
                    $check($platform.' bare number after list clarification preserves month: '.$field,
                        [$context[$field]??null, $context['date']??null, $context['country']??null, PendingMonthStore::get($chat)],
                        [$expected,null,null,['month'=>5,'year'=>$year]]);
                }
                MaxSearchApi::$needs[$chat] = [65=>'4',67=>'2',68=>'0'];
                $native($platform, $user, ++$mid, $optionsText);
                ConversationRecorder::outbound($platform, $chat, 'Какого числа планируете вылет?');
                $native($platform, $user, ++$mid, '8');
                $context = MaxSearchApi::getAiSearchContext($chat);
                $check($platform.' intervening question invalidates destination-list context',
                    [$context['nights']??null,$context['date']??null], [null,"08.05.$year"]);
                foreach (['restart','unmarked'] as $barrier) {
                    MaxSearchApi::$needs[$chat] = [65=>'4',67=>'2',68=>'0'];
                    PendingMonthStore::set($chat, 5, $year);
                    $native($platform, $user, ++$mid, $optionsText);
                    $recorded = $barrier === 'restart'
                        ? ConversationRecorder::eventByChat($platform, $chat, 'bot_started')
                        : ConversationRecorder::outbound($platform, $chat, MissingFieldQuestionService::question('nights'));
                    $native($platform, $user, ++$mid, '8');
                    $context = MaxSearchApi::getAiSearchContext($chat);
                    $check($platform.' do not reuse destination-list question after '.$barrier,
                        [$recorded, $context['nights']??null, $context['date']??null], [true,null,"08.05.$year"]);
                }
                foreach ([true,false] as $withPost) {
                    if (!$withPost) {
                        $user += 1000;
                        $chat = $platform === 'max' ? -$user : $user;
                        $chats[] = $chat;
                        $enter($platform, $user);
                    }
                    MaxSearchApi::$needs[$chat] = [65=>'4',67=>'2',68=>'1'];
                    PendingMonthStore::set($chat, 5, $year);
                    $native($platform, $user, ++$mid, $optionsText);
                    $native($platform, $user, ++$mid, '5');
                    $native($platform, $user, ++$mid, '7');
                    $context = MaxSearchApi::getAiSearchContext($chat);
                    $check($platform.' age then duration keep month, post='.(int)$withPost,
                        [$context['child_ages']??null,$context['nights']??null,$context['date']??null,
                         $context['country']??null,PendingMonthStore::get($chat)], ['5','7',null,null,['month'=>5,'year'=>$year]]);
                }
                $mirror->setValue($messenger, false);
                AiInvocationService::$sol = $savedSol;
                AiInvocationService::$answer = $savedAnswer;
            }
            // A second, distinct button click can replace the source hotel after
            // the date question. Use the actual keyboard and both native adapters.
            foreach (['max','telegram'] as $index=>$platform) {
                $base = $publications[$platform];
                $post = $registry->registerPublication('anytour', $platform, $base['bot_key'], $base['channel_id'],
                    $platform === 'max' ? 'mid.hotel.change' : '991', ['text'=>'🏖 Side Star Resort 5★', 'format'=>'native']);
                foreach (['unknown','resort','different_hotel'] as $variant=>$kind) {
                    $user = $chatBase + 1800 + 10*$index + $variant;
                    $chat = $platform === 'max' ? -$user : $user;
                    $chats[] = $chat;
                    $needs = [65=>'4',67=>'2',68=>'1',69=>'6',70=>'4',71=>'7',72=>'8'];
                    $destination = [];
                    if ($kind !== 'unknown') {
                        $needs[66] = '4';
                        $destination = ['country'=>'Турция','country_id'=>4,'region'=>'Сиде','region_id'=>123,
                            'hotel'=>$kind === 'resort' ? ($platform === 'max' ? 'Side Star Resort 5*' : 'Side Star Resort') : 'Side Star Resort Annex', 'hotel_id'=>456,
                            'hotel_matches'=>1,'hotel_ambiguous'=>false];
                        if (!is_dir($tmp.'/ai_destination')) mkdir($tmp.'/ai_destination',0700);
                        file_put_contents($tmp.'/ai_destination/'.$chat.'.json',json_encode($destination));
                    }
                    MaxSearchApi::$needs[$chat] = $needs;
                    $enter($platform,$user,$post['start_payload']);
                    $buttons = end($sent)['buttons'];
                    $q = $pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=?');
                    $q->execute([$platform,(string)$chat]);
                    $id = (int)$q->fetchColumn();
                    $press = static function(int $button,int $event) use ($buttons,$user,$platform): void {
                        $data = $buttons[$button][0]['callback_data'];
                        $key = 'hotel.'.$user.'.'.$event;
                        $incoming = $platform === 'max'
                            ? MaxIncomingAdapter::fromUpdate(['update_type'=>'message_callback','callback'=>[
                                'user'=>['user_id'=>$user],'callback_id'=>$key,'payload'=>$data]])
                            : TelegramIncomingAdapter::fromUpdate(['callback_query'=>[
                                'from'=>['id'=>$user],'id'=>$key,'data'=>$data]]);
                        (new IncomingUpdateDispatcher())->dispatch($incoming);
                    };
                    $label = $platform.' hotel change '.$kind;
                    $press(0,1);
                    $check($label.' starts with the actual hotel and date question',
                        str_contains(end($sent)['text'],'Side Star Resort') && str_contains(end($sent)['text'],'Когда планируете отдых?'),true);
                    $before = count($sent);
                    $press(0,1); $press(0,2); $press(1,1);
                    $check($label.' delivery replay and same choice are silent',count($sent),$before);
                    $press(1,3);
                    $expected = $kind === 'unknown' ? 'Куда хотите поехать?' : 'Когда планируете отдых? Можно указать примерные даты.';
                    $check($label.' acknowledges the correction and asks only what is missing',
                        array_column(array_slice($sent,$before),'text'),['Подберём другой отель. '.$expected]);
                    $press(1,3); $press(1,4); $press(0,5);
                    $check($label.' no duplicate or restoration by the initial keyboard',
                        [count($sent)-$before,SourceHotelIntentService::projection($id)['status']??null],[1,'custom_request']);
                    if ($kind === 'resort') {
                        $destination['hotel']=''; $destination['hotel_id']=0; $destination['hotel_matches']=0;
                    }
                    $check($label.' drops only the rejected property, keeps resort and explicit trip',
                        [MaxSearchApi::getSavedData($chat),DestinationResolver::getStored($chat)],[$needs,$destination]);
                    $q = $pdo->prepare("SELECT COUNT(*) FROM conversation_events WHERE conversation_id=? AND event_type='manager_request'");
                    $q->execute([$id]);
                    $check($label.' no premature queue event',(int)$q->fetchColumn(),0);
                }
            }
            foreach (['max', 'telegram'] as $index=>$platform) {
                $user = $chatBase + 700 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $enter($platform, $user, $publications[$platform]['start_payload']);
                $q = $pdo->prepare('SELECT id FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute(['anytour', $platform, (string)$chat]);
                $id = (int)$q->fetchColumn();
                $intent = SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform, 'type'=>'callback',
                    'callback_data'=>'hotel_intent_other:'.($intent['token'] ?? ''), 'callback_id'=>'country-help.'.$user,
                    'user'=>['chat_id'=>$chat, 'external_user_id'=>$user]]);
                $check($platform.' other hotel asks for a destination before departure', end($sent)['text'] ?? null, 'Куда хотите поехать?');
                $savedSol = AiInvocationService::$sol;
                AiInvocationService::$sol = true;
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'question', 'parameters'=>[], 'reply'=>'Цена 90000 рублей.'];
                AiInvocationService::$calls = []; MaxSearchApi::$parameterWrites = [];
                $sentBefore = count($sent);
                $native($platform, $user, ++$mid, 'Пхукет или Турция');
                $check($platform.' two holiday options after another hotel clarify the destination, not the departure',
                    [array_column(array_slice($sent,$sentBefore),'text'), MaxSearchApi::getAiSearchContext($chat),
                     DestinationResolver::getStored($chat), MaxSearchApi::$parameterWrites, count(AiInvocationService::$calls)],
                    [[$choiceQuestion], [], [], [], 0]);
                AiInvocationService::$sol = $savedSol;
                $sentBefore = count($sent); AiInvocationService::$calls = []; MaxSearchApi::$parameterWrites = [];
                DestinationCatalogRepository::$queries = [];
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>['city'=>'Москва']];
                $native($platform, $user, ++$mid, 'Бали');
                $resort = DestinationResolver::getStored($chat);
                $check($platform.' standalone resort stores the destination, never a default departure',
                    [MaxSearchApi::getAiSearchContext($chat), $resort['region'] ?? null, $resort['region_id'] ?? null],
                    [['country'=>'Индонезия'], 'о. Бали', 992]);
                $check($platform.' confirmed resort asks only for departure, without a city error or inference',
                    [array_column(array_slice($sent, $sentBefore), 'text'), AiInvocationService::$calls],
                    [[MissingFieldQuestionService::question('city')], []]);
                $check($platform.' island response skips the hotel catalog', in_array(6, array_column(DestinationCatalogRepository::$queries, 0), true), false);
                $native($platform, $user, ++$mid, 'Самара');
                $check($platform.' actual departure keeps the resort and advances to the party',
                    [MaxSearchApi::getAiSearchContext($chat), DestinationResolver::getStored($chat)['region_id'] ?? null, end($sent)['text'] ?? null],
                    [['city'=>'Самара','country'=>'Индонезия'], 992, MissingFieldQuestionService::question('adults')]);
                DestinationResolver::clear($chat);
                MaxSearchApi::$needs[$chat] = [];
                MaxSearchApi::$staleParameterReadback = true;
                $sentBefore = count($sent);
                $native($platform, $user, ++$mid, 'На Бали');
                MaxSearchApi::$staleParameterReadback = false;
                $check($platform.' unconfirmed destination offers help without a false selection or departure error',
                    [MaxSearchApi::getAiSearchContext($chat), DestinationResolver::getStored($chat), count($sent) - $sentBefore,
                        str_contains(end($sent)['text'] ?? '', 'проверить направление'), AiInvocationService::$calls],
                    [[], [], 1, true, []]);
                $sentBefore = count($sent);
                $native($platform, $user, ++$mid, 'Индонезия');
                $check($platform.' confirmed ordinary catalog country also bypasses the unknown-departure warning',
                    [MaxSearchApi::getAiSearchContext($chat), array_column(array_slice($sent, $sentBefore), 'text'), AiInvocationService::$calls],
                    [['country'=>'Индонезия'], [MissingFieldQuestionService::question('city')], []]);
                $native($platform, $user, ++$mid, 'Несуществующий');
                $check($platform.' subsequent unknown departure still needs clarification',
                    [MaxSearchApi::getAiSearchContext($chat), end($sent)['text'] ?? null],
                    [['country'=>'Индонезия'], MissingFieldQuestionService::question('city', ['unresolved_city'=>true])]);
                DestinationResolver::clear($chat);
                MaxSearchApi::$needs[$chat] = [65=>'4', 67=>'2', 68=>'1', 69=>'6', 70=>'4', 71=>'7', 72=>'8'];
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                $before = MaxSearchApi::getAiSearchContext($chat);
                AiInvocationService::$sol = true;
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'question', 'parameters'=>[], 'reply'=>'Цена 90000 рублей.'];
                foreach (['Пхукет или Турция', 'Турция либо Пхукет.', 'Индонезия или Турция', 'Као Лак или Бали',
                    'Египет, Шри-Ланка', 'Шри Ланка и Турция', 'Египет/Индонезия', 'Египет Турция',
                    "Индонезия\nЕгипет", 'Шри Ланка Египет'] as $pair) {
                    $sentBefore = count($sent); AiInvocationService::$calls = []; MaxSearchApi::$parameterWrites = [];
                    $native($platform, $user, ++$mid, $pair);
                    $check($platform.' a pair of destinations keeps both choices open: '.$pair,
                        [array_column(array_slice($sent,$sentBefore),'text'), MaxSearchApi::getAiSearchContext($chat),
                         DestinationResolver::getStored($chat), MaxSearchApi::$parameterWrites, count(AiInvocationService::$calls)],
                        [[$choiceQuestion], $before, [], [], 0]);
                }
                $sentBefore = count($sent);
                AiInvocationService::$answer = ['sol_dialogue'=>true, 'intent'=>'question', 'parameters'=>[], 'reply'=>'Сравним условия поездки.'];
                $native($platform, $user, ++$mid, 'Где дешевле, Пхукет или Турция?');
                $check($platform.' price comparison keeps its question route',
                    [count(AiInvocationService::$calls), count($sent)-$sentBefore, end($sent)['text'] !== $choiceQuestion,
                     MaxSearchApi::getAiSearchContext($chat)], [1, 1, true, $before]);
                AiInvocationService::$sol = $savedSol;
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>[]];
                foreach (['Не знаю', 'Пока не знаю.'] as $text) {
                    $sentBefore = count($sent); AiInvocationService::$calls = []; MaxSearchApi::$parameterWrites = [];
                    $native($platform, $user, ++$mid, $text);
                    $check($platform.' undecided country gets choice help', array_column(array_slice($sent, $sentBefore), 'text'), [$countryHelp]);
                    $check($platform.' choice help preserves all trip facts', MaxSearchApi::getAiSearchContext($chat), $before);
                    $check($platform.' choice help leaves the same missing fields', MaxSearchApi::getAiMissingFields($chat), ['country','date']);
                    $check($platform.' choice help neither writes needs nor invokes the model', [MaxSearchApi::$parameterWrites, AiInvocationService::$calls], [[], []]);
                }
                foreach ([
                    ['Не знаю, есть ли в отеле бассейн?', 'question', 'В описании указан бассейн.'],
                    ['Не хочу выбирать страну сейчас', 'stop', 'Хорошо, можно вернуться к подбору позже.'],
                ] as [$text, $intentName, $reply]) {
                    AiInvocationService::$answer = ['intent'=>$intentName, 'parameters'=>[], 'reply'=>$reply];
                    AiInvocationService::$calls = []; $sentBefore = count($sent);
                    $native($platform, $user, ++$mid, $text);
                    $check($platform.' country help preserves '.$intentName.' route', array_column(array_slice($sent, $sentBefore), 'text'), [$reply]);
                    $check($platform.' '.$intentName.' reaches existing model boundary', count(AiInvocationService::$calls), 1);
                    $check($platform.' '.$intentName.' preserves saved needs', MaxSearchApi::getAiSearchContext($chat), $before);
                }
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>['country'=>'Турция']];
                $native($platform, $user, ++$mid, 'Турция');
                $expectedCountry = ['city'=>$before['city'], 'country'=>'Турция'] + $before;
                $check($platform.' valid country still uses canonical application', MaxSearchApi::getAiSearchContext($chat), $expectedCountry);
                $check($platform.' valid country moves to the existing next field', MaxSearchApi::getAiMissingFields($chat), ['date']);
                unset(MaxSearchApi::$needs[$chat][65], MaxSearchApi::$needs[$chat][66]);
                AiInvocationService::$answer = ['_error'=>'synthetic model failure'];
                AiInvocationService::$calls = []; $sentBefore = count($sent);
                $native($platform, $user, ++$mid, 'Не знаю');
                $check($platform.' later missing country does not intercept current city',
                    array_column(array_slice($sent, $sentBefore), 'text'), [MissingFieldQuestionService::question('city')]);
                $check($platform.' another first field keeps existing inference', count(AiInvocationService::$calls), 1);
                $check($platform.' choice help never queues or assigns a manager',
                    [(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(),
                     $pdo->query("SELECT manager_id FROM conversations WHERE id={$id}")->fetchColumn()], [0, null]);

                foreach ([
                    ['adults','4ч.',4,'4',[65=>'4',66=>'1',70=>'4',71=>'7',72=>'8'],['children','date']],
                    ['nights','2о-24','20-24','9',[65=>'4',66=>'1',67=>'3',68=>'1',69=>'6',70=>'4',71=>'7'],['date']],
                ] as [$field,$shortAnswer,$canonicalValue,$confirmed,$saved,$afterMissing]) {
                    MaxSearchApi::$needs[$chat]=$saved; MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[]];
                    $sentBefore=count($sent);MaxSearchApi::$parameterWrites=[];AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,$shortAnswer);
                    $fieldStatus=$field==='adults'?67:72;
                    $expectedSaved=$saved; $expectedSaved[$fieldStatus]=$canonicalValue;
                    $check($platform.' canonical short '.$field.' asks only the next question',
                        array_column(array_slice($sent,$sentBefore),'text'),[MissingFieldQuestionService::question($afterMissing[0])]);
                    $check($platform.' canonical short '.$field.' preserves all independent needs',MaxSearchApi::getSavedData($chat),$expectedSaved);
                    $check($platform.' canonical short '.$field.' writes once without model guessing',
                        [MaxSearchApi::$parameterWrites,AiInvocationService::$calls],[[[$chat,[$field=>$canonicalValue]]],[]]);
                    MaxSearchApi::$needs[$chat]=$saved; MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                    $native($platform,$user,++$mid,$confirmed);
                    $check($platform.' confirmed numeric '.$field.' advances normally',MaxSearchApi::getAiMissingFields($chat),$afterMissing);
                    $expectedSaved=$saved; $expectedSaved[$fieldStatus]=$field==='adults'?(int)$confirmed:$confirmed;
                    $check($platform.' numeric '.$field.' changes only its canonical field',MaxSearchApi::getSavedData($chat),$expectedSaved);
                }
                // A leading Cyrillic letter is still not a digit-adjacent zero.
                MaxSearchApi::$needs[$chat]=$saved; MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                for ($attempt=0;$attempt<2;$attempt++) {
                    $sentBefore=count($sent);MaxSearchApi::$parameterWrites=[];AiInvocationService::$calls=[];
                    $native($platform,$user,++$mid,'о2-24');
                    $check($platform.' unresolved nights still explains numeric confirmation',
                        array_column(array_slice($sent,$sentBefore),'text'),
                        ['Не получилось прочитать диапазон ночей: в нём есть буква. Подтвердите количество ночей цифрами, например «7» или «7-9».']);
                    $check($platform.' unresolved nights preserves exact independent needs',MaxSearchApi::getSavedData($chat),$saved);
                    $check($platform.' unresolved nights never writes or asks model to guess',
                        [MaxSearchApi::$parameterWrites,AiInvocationService::$calls],[[],[]]);
                }

                $tourUser = $chatBase + 710 + $index;
                $tourChat = $platform === 'max' ? -$tourUser : $tourUser;
                $chats[] = $tourChat;
                $enter($platform, $tourUser);
                MaxSearchApi::$needs[$tourChat] = [65=>'4', 66=>'1', 67=>'2', 68=>'1', 69=>'6', 70=>'4', 71=>'7', 72=>'8', 73=>'05.04.'.((int)date('Y')+1)];
                MaxSearchApi::$statuses[$tourChat] = MaxSearchApi::$statusCheck;
                MaxSearchApi::saveLastValue($tourChat, MaxSearchApi::$statusCheck, '1234abcd');
                foreach (['', 'menu'] as $mode) {
                    MaxSearchApi::setEditMode($tourChat, $mode);
                    foreach (['горящие туры', 'Горячие туры!'] as $text) {
                        $saved = MaxSearchApi::getSavedData($tourChat); $sentBefore = count($sent);
                        $writesBefore = count(MaxSearchApi::$writes); $eventsBefore = count(MaxSearchApi::$events);
                        MaxSearchApi::$parameterWrites = []; AiInvocationService::$calls = [];
                        $native($platform, $tourUser, ++$mid, $text);
                        $label = $platform.' tour help edit='.($mode ?: 'closed').' '.$text;
                        $check($label.' points to existing customer actions', array_column(array_slice($sent, $sentBefore), 'text'), [$tourHelp]);
                        $check($label.' preserves needs, status, edit mode and button generation',
                            [MaxSearchApi::getSavedData($tourChat), MaxSearchApi::getCurentStatus($tourChat), MaxSearchApi::getEditMode($tourChat), MaxSearchApi::getLastValue($tourChat, 74)],
                            [$saved, MaxSearchApi::$statusCheck, $mode, '1234abcd']);
                        $check($label.' has no application, progression, search or model effects',
                            [MaxSearchApi::$parameterWrites, array_slice(MaxSearchApi::$writes, $writesBefore), array_slice(MaxSearchApi::$events, $eventsBefore), AiInvocationService::$calls], [[], [], [], []]);
                    }
                    $saved = MaxSearchApi::getSavedData($tourChat); $sentBefore = count($sent);
                    $native($platform, $tourUser, ++$mid, 'Горящие туры в Турцию на 8 ночей');
                    $check($platform.' mixed tour correction is not partly consumed in '.$mode,
                        str_contains($sent[$sentBefore]['text'] ?? '', 'Параметры пока не изменены'), true);
                    $check($platform.' mixed tour correction preserves needs and edit mode in '.$mode,
                        [MaxSearchApi::getSavedData($tourChat), MaxSearchApi::getEditMode($tourChat)], [$saved, $mode]);
                }
            }
            $check('clarification turns never create manager requests', (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='manager_request'")->fetchColumn(), 0);
            // The first customer answer can arrive immediately before the destination.
            // Record both native turns with independent request-local Sol snapshots.
            foreach (['max','telegram'] as $index=>$platform) {
                $messenger=$platform==='max'?$maxMessenger:$telegramMessenger;
                (new ReflectionProperty($messenger,'recordOutbound'))->setValue($messenger,true);
                $base=$publications[$platform];
                $post=$registry->registerPublication('anytour',$platform,$base['bot_key'],$base['channel_id'],
                    $platform==='max'?'mid.travel.days':'992',['text'=>'Тур с вылетом 3 июня','format'=>'native']);
                $valid=['ordinary','attached','overlap','compact','correction','feed','saved','preposition','accusative','island','old_trip'];
                $invalid=['restart','forward','past','ambiguous','other_author','intervening','extra_question','expired','bad_day','return',
                    'other_publication','new_post'];
                foreach (array_merge($valid,$invalid) as $variant=>$kind) {
                    $user=$chatBase+8250+30*$index+$variant;
                    $chat=$platform==='max'?-$user:$user;
                    $chats[]=$chat;
                    if ($kind==='old_trip') MaxSearchApi::$needs[$chat][73]='05.02.2001';
                    if ($kind==='feed') {
                        $entry=IncomingMessage::text($platform,$user,$chat,(string)++$mid,'/start');
                        $entry['source_key']=$platform==='max'?'max_anytour_msk1':'tg_anytour_msk';
                        if ($platform==='max') $entry['type']='bot_started';
                        IntegrationRegistry::useMessenger($messenger);
                        ConversationRecorder::inbound($entry);
                        SourceHandlingService::handle($entry);
                    } else {
                        $enter($platform,$user,$post['start_payload']);
                    }
                    $q=$pdo->prepare('SELECT id FROM conversations WHERE channel=? AND external_chat_id=?');
                    $q->execute([$platform,(string)$chat]);
                    $id=(int)$q->fetchColumn();
                    $label=$platform.' trip date and days '.$kind;
                    $check($label.' asks for approximate dates',str_contains(end($sent)['text'],'Можно указать примерные даты.'),true);
                    if ($kind==='extra_question') {
                        $pdo->exec("UPDATE messages SET text=text||' Сколько вас?' WHERE conversation_id=$id AND direction='outbound'");
                    }
                    if ($kind==='expired') {
                        $pdo->exec("UPDATE messages SET metadata_json=json_set(metadata_json,'$._recorded_clock.unix',".(time()-1801).") WHERE conversation_id=$id AND direction='outbound'");
                    }
                    if ($kind==='other_publication') {
                        $pdo->exec("UPDATE conversation_events SET payload_json=json_set(payload_json,'$.publication_id',-1) WHERE conversation_id=$id AND event_type='channel_post_entry'");
                    }
                    AiInvocationService::$sol=true;
                    AiInvocationService::$calls=[];
                    AiInvocationService::$answer=['intent'=>'search','parameters'=>[],'sol_dialogue'=>true];
                    $text=match($kind) {
                        'attached'=>"19апреля,\n8дней",
                        'compact'=>'19апреля на 8дней',
                        'feed'=>'19 апреля на 8 дн',
                        'past'=>'19 апреля 2001 на 8 дней',
                        'bad_day'=>'31 апреля на 8 дней',
                        'return'=>'Обратно 19 апреля на 8 дней',
                        'ambiguous'=>'19 или 23 апреля на 8 дней',
                        default=>'19 апреля на 8 дней',
                    };
                    $date=DateParser::resolveDate('19 апреля')['date'];
                    $country=match($kind) {
                        'preposition'=>'Египет',
                        'island'=>'Шри-Ланка',
                        default=>'Турция',
                    };
                    $before=count($sent);
                    if (!in_array($kind,['ordinary','attached'],true)) {
                        $first=IncomingMessage::text($platform,$user,$chat,(string)++$mid,$text);
                        $destination=match($kind) {
                            'preposition'=>'В Египет',
                            'accusative'=>'в Турцию.',
                            'island'=>'на Шри-Ланку',
                            default=>$country,
                        };
                        $next=IncomingMessage::text($platform,$user,$chat,(string)++$mid,$destination);
                        if ($kind==='forward') $first['linked_message']=['type'=>'forward','mid'=>'forwarded'];
                        $scope=new ReflectionProperty(ConversationRecorder::class,'solInput');
                        ConversationRecorder::inbound($first);
                        SourceHandlingService::handle($first);
                        $firstScope=$scope->getValue();
                        if ($kind==='other_author') $pdo->exec("UPDATE messages SET sender_id='foreign' WHERE id=".(int)$firstScope['input_message_id']);
                        if ($kind==='restart') ConversationRecorder::eventByChat($platform,$chat,'bot_started',[],'system');
                        if ($kind==='new_post') ConversationRecorder::eventByChat($platform,$chat,'channel_post_entry',['publication_id'=>1],'customer');
                        if ($kind==='saved') {
                            $date=DateParser::resolveDate('25 апреля')['date'];
                            MaxSearchApi::$needs[$chat][73]=$date;
                        }
                        if ($kind==='intervening') ConversationRecorder::outbound($platform,$chat,'Подберём другой тур.');
                        ConversationRecorder::inbound($next);
                        $nextScope=$scope->getValue();
                        if ($kind==='overlap' || $kind==='compact') {
                            $scope->setValue(null,$firstScope);
                            (new DialogueController())->handleIncomingMessage($first);
                            $check($label.' stale turn cannot talk or call model',[count($sent)-$before,AiInvocationService::$calls],[0,[]]);
                        }
                        $scope->setValue(null,$nextScope);
                        SourceHandlingService::handle($next);
                        // The publication date and an inferred duration are both wrong.
                        if ($kind!=='overlap') AiInvocationService::$answer['parameters']=['date'=>DateParser::resolveDate('3 июня')['date'],'nights'=>'8'];
                        (new DialogueController())->handleIncomingMessage($next);
                        AiInvocationService::$answer['parameters']=[];
                        if (in_array($kind,$invalid,true)) {
                            $ctx=MaxSearchApi::getAiSearchContext($chat);
                            $check($label.' cannot supply a departure or nights',
                                [$ctx['country']??null,$ctx['date']??null,$ctx['nights']??null],['Турция',null,null]);
                            continue;
                        }
                        if ($kind==='correction') {
                            $native($platform,$user,++$mid,'Не 19 апреля, а 23 апреля');
                            $date=DateParser::resolveDate('23 апреля')['date'];
                        }
                    } else {
                        $native($platform,$user,++$mid,$text);
                        $native($platform,$user,++$mid,'Турция');
                    }
                    $ctx=MaxSearchApi::getAiSearchContext($chat);
                    $check($label.' uses at most one model call per active turn',
                        count(AiInvocationService::$calls)<= (in_array($kind,['ordinary','attached','correction'],true)?2:1),true);
                    $check($label.' saves only the customer date and country, no guessed nights',
                        [$ctx['date']??null,$ctx['country']??null,$ctx['nights']??null],[$date,$country,null]);
                    foreach (['Самара','2','Нет'] as $answer) $native($platform,$user,++$mid,$answer);
                    $check($label.' still asks for hotel nights',end($sent)['text'],MissingFieldQuestionService::question('nights'));
                    $native($platform,$user,++$mid,'7 ночей');
                    $ctx=MaxSearchApi::getAiSearchContext($chat);
                    $check($label.' completion does not ask for the date again',
                        [$ctx['date']??null,$ctx['nights']??null,
                         in_array(MissingFieldQuestionService::question('date'),array_column(array_slice($sent,$before),'text'),true),
                         (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id=$id AND event_type='manager_request'")->fetchColumn()],
                        [$date,'7',false,1]);
                }
                (new ReflectionProperty($messenger,'recordOutbound'))->setValue($messenger,false);
            }
            AiInvocationService::$sol=false;
            AiInvocationService::$answer=null;
        } elseif ($departureRetryOnly) {
            require_once $tmp . '/tests/fixtures/channel_post_entry_fixture.php';
            [$pdo, $registry, $publications] = createChannelPostEntryFixture();
            MaxSearchApi::$canonicalStorage = true;
            $year = (int)date('Y') + 1;
            $recovery = 'Не удалось проверить вылет из этого города онлайн. Напишите «Позвать менеджера», чтобы уточнить варианты вылета.';
            $native = static function (string $platform, int $user, int $mid, string $text) use ($maxMessenger, $telegramMessenger): void {
                IntegrationRegistry::useMessenger($platform === 'max' ? $maxMessenger : $telegramMessenger);
                if ($platform === 'max') {
                    (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                        'update_type'=>'message_created', 'message'=>['sender'=>['user_id'=>$user],
                            'body'=>['mid'=>(string)$mid, 'text'=>$text]],
                    ]));
                } else {
                    TelegramWebhookHandler::dispatchUpdate(['update_id'=>$mid, 'message'=>[
                        'message_id'=>$mid, 'from'=>['id'=>$user], 'chat'=>['id'=>$user, 'type'=>'private'],
                        'text'=>$text,
                    ]], null, $telegramMessenger);
                }
            };
            foreach (['max', 'telegram'] as $index=>$platform) {
                $user = $chatBase + 600 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                // Enter through the existing source and customer identity path;
                // only the preceding accepted trip values are synthetic storage.
                $enter($platform, $user, $publications[$platform]['start_payload']);
                $q = $pdo->prepare('SELECT id FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute(['anytour', $platform, (string)$chat]);
                $id = (int)$q->fetchColumn();
                $intent = SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform, 'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($intent['token'] ?? ''), 'callback_id'=>'departure-retry.'.$user,
                    'user'=>['chat_id'=>$chat, 'external_user_id'=>$user]]);
                MaxSearchApi::$needs[$chat] = [65=>null, 66=>'1', 67=>'2', 68=>'1', 69=>'5', 70=>'4', 71=>'7', 72=>'9-10', 73=>'05.04.'.$year];
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                $before = MaxSearchApi::getAiSearchContext($chat);
                unset(MaxSearchApi::$needs[$chat][73]);
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>[]];
                $sentBefore = count($sent);
                $native($platform, $user, 909900 + $index * 100, '05.04.'.$year);
                $check($platform . ' first city question after a date answer stays ordinary',
                    array_column(array_slice($sent, $sentBefore), 'text'), [MissingFieldQuestionService::question('city')]);
                $check($platform . ' date answer preserves the accepted family and duration', MaxSearchApi::getAiSearchContext($chat), $before);
                TravelDirectoryRepository::$includeMinsk = false;
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>['city'=>'Минск']];
                for ($attempt = 1; $attempt <= 3; $attempt++) {
                    if ($attempt === 3) {
                        ConversationEntryRegionService::record($id, 'anytour', [
                            'platform'=>$platform, 'entry_attribution'=>['region_id'=>'213', 'source'=>'incoming_attribution'],
                            'message_id'=>'departure-retry-region.'.$user,
                        ], $pdo, time());
                        $check($platform . ' recovery has a real regional suggestion control',
                            array_column(DepartureSuggestionService::forChat($chat, null, $platform)['candidates'] ?? [], 'name'), ['Москва']);
                    }
                    $sentBefore = count($sent);
                    $native($platform, $user, 910000 + $index * 100 + $attempt, 'Минск');
                    $label = $platform . ' unresolved departure attempt ' . $attempt;
                    $check($label . ' exercises the source qualification route', SourceHandlingService::qualifyingTurn($chat), true);
                    $check($label . ' explains recovery instead of repeating the question',
                        array_column(array_slice($sent, $sentBefore), 'text'), [$recovery]);
                    $check($label . ' retains all accepted trip facts', MaxSearchApi::getAiSearchContext($chat), $before);
                    $check($label . ' never substitutes an unsupported city', MaxSearchApi::getAiMissingFields($chat), ['city']);
                }
                $check($platform . ' recovery does not queue a manager automatically',
                    (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(), 0);
                AiInvocationService::$answer = ['intent'=>'question', 'parameters'=>[], 'reply'=>'В публикации указан детский клуб.'];
                $sentBefore = count($sent);
                $native($platform, $user, 910010 + $index * 100, 'Есть ли в отеле детский клуб?');
                $check($platform . ' hotel question keeps its answer while departure is unresolved',
                    array_column(array_slice($sent, $sentBefore), 'text'), ['В публикации указан детский клуб.']);

                // A supported catalogue entry must keep the successful scalar
                // path: same text, no model call, no exception for a city name.
                TravelDirectoryRepository::$includeMinsk = true;
                $callsBefore = count(AiInvocationService::$calls);
                $sentBefore = count($sent);
                $native($platform, $user, 910020 + $index * 100, 'Минск');
                $check($platform . ' active catalogue city is accepted', MaxSearchApi::getAiSearchContext($chat), ['city'=>'Минск'] + $before);
                $check($platform . ' accepted city does not call the model', count(AiInvocationService::$calls), $callsBefore);
                $check($platform . ' accepted last city completes through the existing handoff',
                    (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(), 1);
                $check($platform . ' accepted city does not send recovery guidance',
                    in_array($recovery, array_column(array_slice($sent, $sentBefore), 'text'), true), false);
                TravelDirectoryRepository::$includeMinsk = false;
            }
            // A hotel request can be complete except for its departure. Check
            // both the real abbreviated name and a conflicting catalogue ID.
            foreach (['max'=>'Санкт-Петербург', 'telegram'=>'СПб'] as $platform=>$name) {
                $user = $chatBase + ($platform === 'max' ? 660 : 661);
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $enter($platform, $user, $publications[$platform]['start_payload']);
                $q->execute(['anytour', $platform, (string)$chat]);
                $id = (int)$q->fetchColumn();
                $intent = SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform, 'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($intent['token'] ?? ''), 'callback_id'=>'city-alias.'.$user,
                    'user'=>['chat_id'=>$chat, 'external_user_id'=>$user]]);
                MaxSearchApi::$needs[$chat] = [66=>'1',67=>'2',68=>'1',69=>'10',72=>'6',73=>'30.12.'.$year];
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                $before = MaxSearchApi::getAiSearchContext($chat);
                $callsBefore = count(AiInvocationService::$calls);
                $sentBefore = count($sent);
                TravelDirectoryRepository::$overrideDepartures = [['id'=>88,'name'=>'С.Петербург']];
                $native($platform, $user, 915000, $name);
                $check($platform.' stale departure alias cannot select a different fixed ID',
                    [MaxSearchApi::getAiSearchContext($chat), array_column(array_slice($sent, $sentBefore), 'text')],
                    [$before, [$recovery]]);
                TravelDirectoryRepository::$overrideDepartures = [['id'=>5,'name'=>'С.Петербург']];
                $native($platform, $user, 915001, $name);
                $check($platform.' departure alias keeps family, hotel trip dates and duration',
                    MaxSearchApi::getAiSearchContext($chat), ['city'=>'С.Петербург'] + $before);
                $check($platform.' departure alias stays local', count(AiInvocationService::$calls), $callsBefore);
                $check($platform.' accepted alias hands off once through the existing flow',
                    (int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE conversation_id={$id} AND event_type='manager_request'")->fetchColumn(), 1);
                TravelDirectoryRepository::$overrideDepartures = null;
            }
            // Organic (non-hotel-source) intake must not turn a named unsupported
            // departure into Moscow when the bot is collecting the departure.
            foreach (['max', 'telegram'] as $index => $platform) {
                $user = $chatBase + 680 + $index;
                $chat = $platform === 'max' ? -$user : $user;
                $chats[] = $chat;
                $enter($platform, $user);
                MaxSearchApi::$needs[$chat] = [
                    66=>'4', 67=>'2', 68=>'0', 70=>'4', 71=>'7', 72=>'9-10', 73=>'05.04.'.$year,
                ];
                MaxSearchApi::$statuses[$chat] = MaxSearchApi::$statusAi;
                TravelDirectoryRepository::$includeMinsk = false;
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>[]];
                AiInvocationService::$calls = [];
                $before = MaxSearchApi::getAiSearchContext($chat);
                $beforeSent = count($sent);
                $native($platform, $user, 920000 + $index * 100, 'Минск');
                $check($platform.' ordinary unresolved city tells the customer how to recover',
                    array_column(array_slice($sent, $beforeSent), 'text'), [$recovery]);
                $check($platform.' ordinary unresolved city never becomes Moscow',
                    MaxSearchApi::getAiSearchContext($chat), $before);
                $check($platform.' ordinary unresolved city stays the only missing field',
                    MaxSearchApi::getAiMissingFields($chat), ['city']);
                $check($platform.' ordinary unresolved city does not invoke the model',
                    count(AiInvocationService::$calls), 0);
                $beforeSent = count($sent);
                $native($platform, $user, 920001 + $index * 100, 'Санкт Петербург');
                $check($platform.' inactive Petersburg cannot fall back to Moscow or a fixed ID',
                    [MaxSearchApi::getAiSearchContext($chat), array_column(array_slice($sent, $beforeSent), 'text'), count(AiInvocationService::$calls)],
                    [$before, [$recovery], 0]);
                $beforeSent = count($sent);
                $native($platform, $user, 920002 + $index * 100, 'Самара');
                $check($platform.' subsequently confirmed active departure is used',
                    MaxSearchApi::getAiSearchContext($chat)['city'] ?? null, 'Самара');
                $check($platform.' confirmed departure avoids unsupported-city warning',
                    in_array($recovery, array_column(array_slice($sent, $beforeSent), 'text'), true), false);
                $check($platform.' simple city answers never invoke the model',
                    count(AiInvocationService::$calls), 0);
            }
            $check('bare city-like answer recognized', DepartureCityResolver::isUnresolvedCityLikeAnswer('Минск'), true);
            $check('unsupported explicit departure recognized', DepartureCityResolver::isUnresolvedCityLikeAnswer('из Минска'), true);
            $check('greeting is not a city answer', DepartureCityResolver::isUnresolvedCityLikeAnswer('Здравствуйте'), false);
            $check('month is not a city answer', DepartureCityResolver::isUnresolvedCityLikeAnswer('Февраль'), false);
            $check('inflected month is not a city answer', DepartureCityResolver::isUnresolvedCityLikeAnswer('Декабря'), false);
            $check('free-form correction is not a city answer', DepartureCityResolver::isUnresolvedCityLikeAnswer('Перенесём поездку'), false);
            $check('compound trip is not a bare city', DepartureCityResolver::isUnresolvedCityLikeAnswer('Минск на 7 ночей'), false);
        } elseif ($jointHandoff) {
            require_once $tmp . '/tests/fixtures/channel_post_entry_fixture.php';
            require_once $tmp . '/services/ManagerHandoffContextService.php';
            require_once $tmp . '/services/ManagerHandoffEventContextService.php';
            [$pdo,$registry,$publications] = createChannelPostEntryFixture();
            MaxSearchApi::$canonicalStorage = true;
            $year = (int)date('Y') + 1;
            $phrase = "Из Самары с 12 декабря {$year} на 10 ночей, 2 взрослых и 1 ребёнок 5 лет";
            $expected = ['city'=>'Самара','adults'=>2,'children'=>1,'child_ages'=>'5','nights'=>'10','date'=>"12.12.{$year}"];
            $answers = [
                'conflict'=>['intent'=>'search','parameters'=>['adults'=>3,'children'=>2,'child_ages'=>[7,9]]],
                'timeout'=>['_error'=>'timeout'],
                'region-conflict'=>['intent'=>'search','parameters'=>[
                    'city'=>'Москва','adults'=>3,'children'=>2,'child_ages'=>[7,9],'nights'=>'7','date'=>"15.12.{$year}"]],
            ];
            $readConversation = static function(string $platform,int $chat) use($pdo): array {
                $q=$pdo->prepare('SELECT * FROM conversations WHERE project_key=? AND channel=? AND external_chat_id=? ORDER BY id DESC LIMIT 1');
                $q->execute(['anytour',$platform,(string)$chat]); return $q->fetch() ?: [];
            };
            $eventCount = static function(int $id,string $type) use($pdo): int {
                $q=$pdo->prepare('SELECT COUNT(*) FROM conversation_events WHERE conversation_id=? AND event_type=?');
                $q->execute([$id,$type]);return (int)$q->fetchColumn();
            };
            $nativeMessage = static function(string $platform,int $user,string $id,string $text) use($maxMessenger,$telegramMessenger): void {
                IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$telegramMessenger);
                if($platform==='max') {
                    (new IncomingUpdateDispatcher())->dispatch(MaxIncomingAdapter::fromUpdate([
                        'update_type'=>'message_created','message'=>['sender'=>['user_id'=>$user,'first_name'=>'Fixture'],
                        'body'=>['mid'=>$id,'text'=>$text]]
                    ]));
                } else {
                    TelegramWebhookHandler::dispatchUpdate(['update_id'=>(int)$id,'message'=>['message_id'=>(int)$id,
                        'from'=>['id'=>$user,'first_name'=>'Fixture'],'chat'=>['id'=>$user,'type'=>'private'],'text'=>$text]],null,$telegramMessenger);
                }
            };
            $i=0;
            foreach(['max','telegram'] as $platform) foreach($answers as $outcome=>$answer) {
                $user=$chatBase+400+$i++;$chat=$platform==='max'?-$user:$user;$chats[]=$chat;
                $name=$platform . ' DB handoff ' . $outcome;
                MaxSearchApi::$needs[$chat]=[MaxSearchApi::$statusStars=>null,MaxSearchApi::$statusMeal=>null];
                MaxSearchApi::applyAiParameters($chat,['country'=>'Египет']);
                MaxSearchApi::$statuses[$chat]=MaxSearchApi::$statusAi;
                IntegrationRegistry::useMessenger($platform==='max'?$maxMessenger:$telegramMessenger);
                if($platform==='max') {
                    MaxUpdateHandler::handleStarted(['update_type'=>'bot_started','timestamp'=>1791960000000+$i,
                        'payload'=>$publications[$platform]['start_payload'],'user'=>['user_id'=>$user,'name'=>'Fixture Tourist']]);
                } else {
                    TelegramWebhookHandler::dispatchUpdate(['update_id'=>800000+$i,'message'=>['message_id'=>800000+$i,
                        'from'=>['id'=>$user,'first_name'=>'Fixture'],'chat'=>['id'=>$user,'type'=>'private'],
                        'text'=>'/start '.$publications[$platform]['start_payload']]],null,$telegramMessenger);
                }
                $before=$readConversation($platform,$chat);$id=(int)($before['id']??0);
                $check($name . ' publication entry stays in needs collection',$before['status']??null,'ai');
                $check($name . ' publication entry does not queue',$eventCount($id,'manager_request'),0);
                $intent=SourceHotelIntentService::current($id);
                (new IncomingUpdateDispatcher())->dispatch(['platform'=>$platform,'type'=>'callback',
                    'callback_data'=>'hotel_intent_same:'.($intent['token']??''),'callback_id'=>'joint-hotel.'.$user,
                    'user'=>['chat_id'=>$chat,'external_user_id'=>$user]]);
                $check($name . ' hotel consent persists',SourceHotelIntentService::projection($id)['status']??null,'post_hotel');
                $before=$readConversation($platform,$chat);
                $check($name . ' consent alone cannot complete missing needs',$before['status']??null,'ai');
                if ($outcome === 'region-conflict') {
                    $check($name . ' records advertising region',ConversationEntryRegionService::record($id,'anytour',[
                        'platform'=>$platform,'entry_attribution'=>['region_id'=>'213','source'=>'incoming_attribution'],
                        'message_id'=>'joint-region.'.$user,
                    ],$pdo,1794300000),true);
                    $suggestion=DepartureSuggestionService::forChat($chat,null,$platform);
                    $check($name . ' advertising region suggests Moscow',array_column($suggestion['candidates']??[],'name'),['Москва']);
                    $check($name . ' suggestion does not save departure',MaxSearchApi::getAiSearchContext($chat)['city']??null,null);
                }
                AiInvocationService::$answer=$answer;AiInvocationService::$calls=[];
                MaxSearchApi::$parameterWrites=[];
                $sentBefore=count($sent);
                $nativeMessage($platform,$user,(string)(810000+$i),$phrase);
                $after=$readConversation($platform,$chat);
                $context=MaxSearchApi::getAiSearchContext($chat);
                $check($name . ' native message reaches complete collector',count(AiInvocationService::$calls),1);
                $check($name . ' queue state saved in database',$after['status']??null,'waiting_manager');
                $check($name . ' queues exactly once',$eventCount($id,'waiting_manager'),1);
                $check($name . ' records one manager request',$eventCount($id,'manager_request'),1);
                $check($name . ' retains routing source',$after['source_id']??null,$before['source_id']??null);
                foreach($expected as $field=>$value)$check($name . ' saved '.$field,$context[$field]??null,$value);
                $check($name . ' does not lose direction',$context['country']??null,'Египет');
                if ($outcome === 'region-conflict') {
                    $check($name . ' explicit departure suppresses regional suggestion',DepartureSuggestionService::forChat($chat,$context,$platform),[]);
                    $check($name . ' retains advertising region separately',ConversationEntryRegionService::forChat($chat,$platform)['yandex_region_id']??null,'213');
                }
                $q=$pdo->prepare('SELECT * FROM messages WHERE conversation_id=? ORDER BY id');$q->execute([$id]);$messages=$q->fetchAll();
                $check($name . ' tourist text reaches manager transcript',count(array_filter($messages,
                    static fn($m)=>$m['direction']==='inbound'&&$m['sender_type']==='customer'&&$m['text']===$phrase)),1);
                $handoff=ManagerHandoffEventContextService::latestManagerRequest($id);
                $summary=ManagerHandoffContextService::build($context,$messages,$handoff);
                $check($name . ' manager reads persisted hotel intent',$handoff['hotel_request_intent']['status']??null,'post_hotel');
                foreach(['Маршрут: Самара → Египет',"Вылет: 12.12.{$year}",'Ночей: 10','Туристы: 2 взр. + 1 реб. + возраст: 5'] as $line)
                    $check($name . ' manager summary '.$line,str_contains($summary,$line),true);
                $newMessages=array_slice($sent,$sentBefore);
                $check($name . ' sends one handoff acknowledgement',count($newMessages),1);
                $check($name . ' acknowledges actual handoff',str_contains($newMessages[0]['text']??'','Запрос передан менеджеру'),true);
                $sentBefore=count($sent);$callsBefore=count(AiInvocationService::$calls);
                $nativeMessage($platform,$user,(string)(820000+$i),'Спасибо');
                $check($name . ' subsequent reply is quiet',[count($sent),count(AiInvocationService::$calls)],[$sentBefore,$callsBefore]);
                $check($name . ' subsequent reply creates no duplicate queue',[$eventCount($id,'waiting_manager'),$eventCount($id,'manager_request')],[1,1]);
                echo 'TRACE '.json_encode(['case'=>$name,'conversation'=>$after,'context'=>$context,
                    'handoff'=>$handoff,'summary'=>$summary,'sent'=>$newMessages],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
            }

        } elseif ($jointOnly) {
            require_once $tmp . '/services/ManagerHandoffContextService.php';
            MaxSearchApi::$canonicalStorage = true;
            $year = (int)date('Y') + 1;
            foreach ([
                ['1','4','7','Оба фильтра совпадают', 'от 4★','Всё включено'],
                ['4','4','7','Оба фильтра совпадают', 'от 4★','Всё включено'],
                ['4','5','3','', '5★','Завтрак'],
                ['1','5','7','Питание совпадает', '5★','Всё включено'],
                ['4','4','3','Категория совпадает', 'от 4★','Завтрак'],
            ] as $i=>[$country,$stars,$meal,$note,$category,$food]) {
                $chat=-($chatBase + 550 + $i);
                $chats[]=$chat;
                IntegrationRegistry::useMessenger($maxMessenger);
                $saved=[65=>'4',66=>$country,67=>'2',68=>'0',70=>$stars,71=>$meal,72=>'7',73=>"10.12.$year"];
                MaxSearchApi::$needs[$chat]=$saved;
                DialogueView::check($chat);
                $screen=end($sent)['text'];
                $panel=ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat), []);
                $check("hotel filters $i are editable search parameters",
                    [str_contains($screen, 'Фильтры поиска (можно изменить)'), str_contains($screen, $category),
                     mb_stripos($screen, $food) !== false, MaxSearchApi::getSavedData($chat)], [true,true,true,$saved]);
                $check("hotel filters $i preserve both values without inferring their source",
                    [str_contains($panel, 'Фильтры поиска'),str_contains($panel,$category),str_contains($panel,$food),
                     $note === '' ? !str_contains($panel, 'по умолчанию') : str_contains($panel,$note),
                     preg_match('/не подтвержден|не подтверждён|турист выбрал|выбраны автоматически/ui',$panel.$screen)],
                    [true,true,true,true,0]);
            }
            $phrase = "Из Самары с 12 декабря {$year} на 10 ночей, 2 взрослых и 1 ребёнок 5 лет";
            $expected = ['city'=>'Самара','adults'=>2,'children'=>1,'child_ages'=>'5','nights'=>'10','date'=>"12.12.{$year}"];
            $answers = [
                'success'=>['intent'=>'search','parameters'=>[]],
                'conflict'=>['intent'=>'search','parameters'=>[
                    'city'=>'Москва','adults'=>3,'children'=>2,'child_ages'=>[7,9],'nights'=>'7','date'=>"15.12.{$year}"]],
                'timeout'=>['_error'=>true],
            ];
            $caseIndex = 0;
            foreach (['max','telegram'] as $platform) foreach ($answers as $outcome=>$answer) {
                $chat = ($platform === 'max' ? -1 : 1) * ($chatBase + 200 + $caseIndex++);
                AiInvocationService::$answer = $answer;
                $turn = $cityTurn($chat,$platform,$phrase,['country'=>'Египет'],[],MaxSearchApi::$statusAi,false);
                $name = $platform . ' joint ' . $outcome;
                $check($name . ' reaches whole-turn handler', in_array('ai_text',$turn['events'],true), true);
                $check($name . ' short handler performs no partial completion', in_array('ai_short_answer',$turn['events'],true), false);
                $check($name . ' invokes model once', count($turn['model_calls']), 1);
                $check($name . ' uses rich route', $turn['model_calls'][0][0] ?? null, 'RICH_AI');
                $beforeModel = $turn['model_calls'][0][3] ?? [];
                foreach ($expected as $field=>$value) {
                    $check($name . ' pre-model ' . $field, $beforeModel[$field] ?? null, $value);
                    $check($name . ' final ' . $field, $turn['context'][$field] ?? null, $value);
                }
                $check($name . ' retains direction', $turn['context']['country'] ?? null, 'Египет');
                $check($name . ' has no missing needs', $turn['missing'], []);
                $check($name . ' completes once', count(array_filter($turn['events'],static fn($e)=>$e==='search_ready')), 1);
                $messages = implode("\n",array_column($turn['messages'],'text'));
                $check($name . ' shows confirmed summary once', substr_count($messages,'Готово! Проверьте параметры'), 1);
                $check($name . ' never asks parameters again', preg_match('/Уточните, пожалуйста, параметры поездки|Сколько.*(?:взросл|дет|ноч)|возраст.*реб/iu',$messages), 0);
                $manager = ManagerHandoffContextService::build(MaxSearchApi::getAiSearchContext($chat),[]);
                foreach (['Маршрут: Самара → Египет',"Вылет: 12.12.{$year}",'Ночей: 10','Туристы: 2 взр. + 1 реб. + возраст: 5'] as $line) {
                    $check($name . ' manager projection ' . $line, str_contains($manager,$line), true);
                }
                echo 'TRACE ' . json_encode(['case'=>$name,'writes'=>$turn['writes'],'final'=>$turn['context'],
                    'events'=>$turn['events'],'messages'=>$turn['messages'],'manager'=>$manager],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . PHP_EOL;
            }

            foreach (['max','telegram'] as $platform) {
                $chat = ($platform === 'max' ? -1 : 1) * ($chatBase + 220 + $caseIndex++);
                AiInvocationService::$answer = ['_error'=>true];
                $turn = $cityTurn($chat,$platform,$phrase,[],[],MaxSearchApi::$statusAi,false);
                $name = $platform . ' joint unknown destination';
                $check($name . ' does not infer country from departure', $turn['context']['country'] ?? null, null);
                $check($name . ' asks only destination', $turn['missing'], ['country']);
                $check($name . ' cannot complete before destination is chosen', in_array('search_ready',$turn['events'],true), false);
                echo 'TRACE ' . json_encode(['case'=>$name,'writes'=>$turn['writes'],'final'=>$turn['context'],
                    'events'=>$turn['events'],'messages'=>$turn['messages']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES) . PHP_EOL;
            }

            // A duration in days is not a count of nights, even if the
            // synthetic model would turn it into the same integer.
            foreach (['через 7 дней', 'на неделю', 'на 7 дней / 6 ночей', 'ребёнку 7 дней'] as $control) {
                $check('no day clarification for '.$control, NightsParser::dayDuration($control), null);
            }
            $check('separate a relative departure from the length of stay',
                NightsParser::dayDuration('через 7 дней на 10 дней'), 'на 10 дней');
            foreach (['max', 'telegram'] as $index=>$platform) {
                $chat = ($platform === 'max' ? -1 : 1) * ($chatBase + 260 + $index);
                $date = "12.12.{$year}";
                $dayQuestion = 'Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».';
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>['nights'=>'7']];
                foreach (['На 7дней', 'на 7 дней'] as $text) {
                    $turn = $cityTurn($chat,$platform,$text,['date'=>$date],[],MaxSearchApi::$statusAi,false);
                    $check($platform.' clarifies '.$text.' while awaiting departure',
                        array_column($turn['messages'],'text'), [$dayQuestion]);
                    $check($platform.' preserves date without guessing departure or nights',
                        [$turn['context'],$turn['writes'],$turn['model_calls']], [['date'=>$date],[],[]]);
                }
                $turn = $cityTurn($chat,$platform,'7 ночей',$turn['context'],[],MaxSearchApi::$statusAi,false);
                $check($platform.' labelled nights return to missing departure',
                    [$turn['context'],array_column($turn['messages'],'text')],
                    [['nights'=>'7','date'=>$date],[MissingFieldQuestionService::question('city')]]);
                $turn = $cityTurn($chat,$platform,'на 7 дней',['city'=>'Самара','country'=>'Египет'],[],MaxSearchApi::$statusAi,false);
                $check($platform.' does not ask an out-of-order number while awaiting party size',
                    [$turn['missing'],array_column($turn['messages'],'text')],
                    [['adults','children','nights','date'],[MissingFieldQuestionService::question('adults')]]);
                $turn = $cityTurn($chat,$platform,"Из Самары с 12 декабря {$year} на 7 дней, 2 взрослых без детей",
                    ['country'=>'Египет'],[],MaxSearchApi::$statusAi,false);
                $check($platform.' discards model night guess but keeps independent facts',
                    [$turn['context']['city']??null,$turn['context']['adults']??null,$turn['context']['children']??null,
                     $turn['context']['date']??null,$turn['missing'],array_column($turn['messages'],'text')],
                    ['Самара',2,0,$date,['nights'],[$dayQuestion]]);
                $turn = $cityTurn($chat,$platform,'6',$turn['context'],[],MaxSearchApi::$statusAi,false);
                $check($platform.' numeric nights answer after clarification completes once',
                    [$turn['context']['nights']??null,$turn['model_calls'],array_count_values($turn['events'])['search_ready']??0],
                    ['6',[],1]);
                AiInvocationService::$answer = ['intent'=>'search', 'parameters'=>['nights'=>'6']];
                $turn = $cityTurn($chat,$platform,'2 взрослых, на 7 дней / 6 ночей',['city'=>'Самара'],[],MaxSearchApi::$statusAi,false);
                $check($platform.' explicit night count beside days stays available', $turn['context']['nights']??null, '6');
            }

            // Controls for the candidate guards, not another broad regression run.
            $chat = -($chatBase + 250);
            AiInvocationService::$answer = ['intent'=>'search','parameters'=>['adults'=>3,'children'=>2,'child_ages'=>[7,9]]];
            $turn = $cityTurn($chat,'max',"Из Самары с 12 декабря {$year} на 10 ночей, 2 взрослых без детей",
                ['country'=>'Египет'] + $expected,[],MaxSearchApi::$statusAi,false);
            $check('control tourist correction replaces prior party', array_intersect_key($turn['context'],array_flip(['adults','children','child_ages'])),
                ['adults'=>2,'children'=>0]);
            $check('control tourist correction completes once',count(array_filter($turn['events'],static fn($e)=>$e==='search_ready')),1);

            AiInvocationService::$answer = ['intent'=>'correction','parameters'=>['adults'=>3]];
            $turn = $cityTurn($chat - 1,'max',"Из Самары с 12 декабря {$year} на 10 ночей, подберите подходящий тур",
                ['country'=>'Египет'] + $expected,[],MaxSearchApi::$statusAi,false);
            $check('control party not explicit in this turn remains available to model interpretation',$turn['context']['adults'] ?? null,3);

            foreach (['reject','stale'] as $index=>$failure) {
                AiInvocationService::$answer = ['intent'=>'search','parameters'=>['adults'=>2,'children'=>1,'child_ages'=>[5]]];
                MaxSearchApi::$nextPartyFailure = $failure;
                $turn = $cityTurn($chat - 2 - $index,'max',$phrase,['country'=>'Египет'],[],MaxSearchApi::$statusAi,false);
                $check('control ' . $failure . ' local write does not block valid model party',
                    array_intersect_key($turn['context'],array_flip(['adults','children','child_ages'])),
                    ['adults'=>2,'children'=>1,'child_ages'=>'5']);
                $check('control ' . $failure . ' completes after model save',count(array_filter($turn['events'],static fn($e)=>$e==='search_ready')),1);
            }

            AiInvocationService::$answer = ['intent'=>'search','parameters'=>[]];
            $turn = $cityTurn($chat - 4,'max',str_replace('Из Самары','Из Самары в Египет',$phrase),[],[],MaxSearchApi::$statusAi,false);
            $check('control explicit destination remains readable',$turn['context']['country'] ?? null,'Египет');
            $check('control explicit destination keeps departure',$turn['context']['city'] ?? null,'Самара');
            $check('control explicit destination completes once',count(array_filter($turn['events'],static fn($e)=>$e==='search_ready')),1);

            AiInvocationService::$answer = ['_error'=>true];
            $turn = $cityTurn($chat - 7,'max',$phrase,
                array_diff_key(['country'=>'Египет'] + $expected,['city'=>true]),[],MaxSearchApi::$statusAi,false);
            $check('control timeout completes the last missing departure resolved by controller',
                count(array_filter($turn['events'],static fn($e)=>$e==='search_ready')),1);
            $check('control last departure completion retains all trip facts',array_intersect_key($turn['context'],$expected),$expected);

            foreach (['max','telegram'] as $index=>$platform) {
                AiInvocationService::$answer = ['_error'=>true];
                $turn = $cityTurn(($platform === 'max' ? -1 : 1) * (abs($chat) + 5 + $index),$platform,
                    'Есть ли в отеле детский клуб для ребёнка 5 лет?',
                    ['country'=>'Египет'] + $expected,[],MaxSearchApi::$statusAi,false);
                $name = $platform . ' FAQ timeout with recognized child age';
                $check($name . ' reaches model',count($turn['model_calls']),1);
                $check($name . ' exercises redundant local age write',count(array_filter($turn['writes'],
                    static fn($write)=>array_key_exists('child_ages',$write[1]??[]))) > 0,true);
                $check($name . ' does not complete a previously saved trip',in_array('search_ready',$turn['events'],true),false);
                $check($name . ' preserves saved trip',array_intersect_key($turn['context'],$expected),$expected);
                $check($name . ' does not ask trip parameters again',preg_match('/Уточните, пожалуйста, параметры поездки|Сколько.*(?:взросл|дет|ноч)|Сколько лет детям/iu',
                    implode("\n",array_column($turn['messages'],'text'))),0);
                echo 'TRACE '.json_encode(['case'=>$name,'context'=>$turn['context'],'events'=>$turn['events'],
                    'messages'=>$turn['messages'],'writes'=>$turn['writes']],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
            }

        } else {
        foreach ([
            ['max', 'Казань', 'Казань', MaxSearchApi::$statusAi],
            ['telegram', 'Ростов-на-Дону', 'Ростов-на-Дону', MaxSearchApi::$statusStart],
            ['max', 'Мин. Воды', 'Минеральные Воды', MaxSearchApi::$statusAi],
        ] as $index=>[$platform, $text, $city, $status]) {
            $chat = $platform === 'max' ? -($chatBase + 100 + $index) : $chatBase + 100 + $index;
            $result = $cityTurn($chat, $platform, $text, ['country'=>'Турция'], ['city', 'date'], $status);
            $label = $platform . ' current city answer ' . $text;
            $check($label . ' is handled without AI', [$result['handled'], $result['ai_text']], [true, null]);
            $check($label . ' saves only the canonical departure', $result['writes'], [[$chat, ['city'=>$city]]]);
            $check($label . ' preserves the destination', $result['context'], ['country'=>'Турция', 'city'=>$city]);
            $check($label . ' bypasses destination inference', $result['destination_queries'], 0);
            $check($label . ' asks the next missing field once', array_column($result['messages'], 'text'),
                [MissingFieldQuestionService::question('date')]);
        }
        $chat = -($chatBase + 109);
        MaxSearchApi::setEditMode($chat, 'city');
        $edit = $cityTurn($chat, 'max', 'казь или Самара', ['country'=>'Турция'], ['city','date'], MaxSearchApi::$statusAi);
        $check('a partial pair leaves explicit departure editing with its existing owner',
            [MaxSearchApi::getEditMode($chat), $edit['ai_text'], $edit['writes']], ['city', 'казь или Самара', []]);
        MaxSearchApi::setEditMode($chat, '');
        foreach ([
            ['unknown city', 'Неизвестноград', [], ['city', 'date']],
            ['ambiguous abbreviation', 'Сан. Город', [], ['city', 'date']],
            ['city question', 'Казань?', [], ['city', 'date']],
            ['mixed trip text', 'Казань в Египет', [], ['city', 'date']],
            ['known departure', 'Казань', ['city'=>'Москва'], ['country', 'date']],
            ['city is not the current question', 'Казань', [], ['date', 'city']],
        ] as $index=>[$label, $text, $context, $missing]) {
            $chat = -($chatBase + 110 + $index);
            $result = $cityTurn($chat, 'max', $text, $context, $missing, MaxSearchApi::$statusAi);
            $check($label . ' retains the ordinary AI route', $result['ai_text'], $text);
            $check($label . ' does not save a bare departure', $result['writes'], []);
            $check($label . ' does not advance the field question', $result['messages'], []);
        }
        $chat = -($chatBase + 120);
        $text = 'из Казани в Египет';
        $result = $cityTurn($chat, 'max', $text, [], ['city', 'date'], MaxSearchApi::$statusAi);
        $check('explicit rich departure still saves its city', $result['writes'], [[$chat, ['city'=>'Казань']]]);
        $check('explicit rich departure continues destination inference', $result['destination_queries'] > 0, true);
        $check('explicit rich departure reaches AI unchanged', $result['ai_text'], $text);
        $check('explicit rich departure is not consumed as a field answer', $result['messages'], []);

        // Exercise the complete local collector with the real date/night
        // parsers, application and progression, on both messenger paths.
        $tripYear = (int)date('Y') + 1;
        $compoundText = 'Самара с 12 декабря ' . $tripYear . ' на 10 ночей';
        foreach (['max', 'telegram'] as $index=>$platform) {
            $chat = $platform === 'max' ? -($chatBase + 140 + $index) : $chatBase + 140 + $index;
            $result = $cityTurn($chat, $platform, $compoundText, ['country'=>'Египет'],
                ['city', 'adults', 'children', 'nights', 'date'], MaxSearchApi::$statusAi, false);
            $check($platform . ' compound answer retains all explicit trip facts', $result['context'],
                ['country'=>'Египет', 'city'=>'Самара', 'nights'=>'10', 'date'=>'12.12.' . $tripYear, 'meal'=>'all_inclusive', 'stars'=>4]);
            $check($platform . ' compound answer asks only the next missing fact', array_column($result['messages'], 'text'),
                [MissingFieldQuestionService::question('adults')]);
            $check($platform . ' compound answer is handled without model inference', [$result['handled'], $result['model_calls']], [true, []]);
            $check($platform . ' departure name never reaches destination lookup',
                strpos(json_encode($result['destination_filters'], JSON_UNESCAPED_UNICODE), 'Самар') === false
                    && strpos(json_encode($result['destination_filters'], JSON_UNESCAPED_UNICODE), 'самар') === false, true);
        }
        $result = $cityTurn(-($chatBase + 145), 'max', $compoundText, [],
            ['city', 'country', 'adults', 'children', 'nights', 'date'], MaxSearchApi::$statusAi, false);
        $check('compound departure never invents a holiday country', $result['context'],
            ['city'=>'Самара', 'nights'=>'10', 'date'=>'12.12.' . $tripYear]);
        $check('unknown destination is clarified through the existing question', array_column($result['messages'], 'text'),
            [MissingFieldQuestionService::question('country')]);
        $check('unknown destination does not invoke inference on the departure name', $result['model_calls'], []);
        $result = $cityTurn(-($chatBase + 146), 'max', $compoundText, ['country'=>'Египет'],
            ['city', 'adults', 'children', 'nights', 'date'], MaxSearchApi::$statusCityChoose, false);
        $check('wizard compound departure reaches the same complete local collector', $result['context'],
            ['country'=>'Египет', 'city'=>'Самара', 'nights'=>'10', 'date'=>'12.12.' . $tripYear, 'meal'=>'all_inclusive', 'stars'=>4]);
        $check('wizard compound departure asks the next missing field once', array_column($result['messages'], 'text'),
            [MissingFieldQuestionService::question('adults')]);
        $check('wizard compound departure performs no model call', $result['model_calls'], []);
        $result = $cityTurn(-($chatBase + 147), 'max', $compoundText,
            ['country'=>'Египет', 'adults'=>2, 'children'=>2],
            ['city', 'child_ages', 'nights', 'date'], MaxSearchApi::$statusAi, false);
        $check('date and duration numbers never become missing child ages',
            array_key_exists('child_ages', $result['context']), false);
        $check('known children retain the same compound trip facts', $result['context'],
            ['country'=>'Египет', 'adults'=>2, 'children'=>2, 'city'=>'Самара',
                'nights'=>'10', 'date'=>'12.12.' . $tripYear, 'meal'=>'all_inclusive', 'stars'=>4]);
        $check('only the actual child ages remain to be clarified',
            [$result['missing'], count($result['messages']), $result['model_calls']], [['child_ages'], 1, []]);
        foreach (['max', 'telegram'] as $index=>$platform) {
            $chat = $platform === 'max' ? -($chatBase + 150 + $index) : $chatBase + 150 + $index;
            $text = 'Самара 2 взрослых и 1 ребёнок 5 лет с 12 декабря ' . $tripYear . ' на 10 ночей';
            $result = $cityTurn($chat, $platform, $text, ['country'=>'Таиланд'],
                ['city', 'adults', 'children', 'child_ages', 'nights', 'date', 'stars'], MaxSearchApi::$statusAi, false);
            $check($platform . ' compound party bypasses scalar-answer consumption', $result['context'],
                ['country'=>'Таиланд', 'city'=>'Самара', 'adults'=>2, 'children'=>1,
                    'child_ages'=>[5], 'nights'=>'10', 'date'=>'12.12.' . $tripYear]);
            $check($platform . ' compound party advances once after all facts', array_column($result['messages'], 'text'),
                [MissingFieldQuestionService::question('stars')]);
            $check($platform . ' compound party stays local despite rich classification', $result['model_calls'], []);
        }

        foreach (['rejectParameters', 'staleParameterReadback'] as $index=>$failure) {
            MaxSearchApi::${$failure} = true;
            try {
                $result = $cityTurn(-($chatBase + 130 + $index), 'max', 'Казань', [], ['city', 'date'], MaxSearchApi::$statusAi);
            } finally { MaxSearchApi::${$failure} = false; }
            $check($failure . ' does not report a confirmed departure', in_array('departure_city_resolved', $result['events'], true), false);
            $check($failure . ' does not advance the field question', $result['messages'], []);
            $check($failure . ' retains the ordinary AI route', $result['ai_text'], 'Казань');
        }
        TravelDirectoryRepository::$overrideDepartures = [['id'=>1,'name'=>'Москва','name_genitive'=>'Москвы']];
        try {
            foreach (['max','telegram'] as $index=>$platform) {
                $chat=($index ? 1 : -1)*($chatBase + 1220 + $index);
                $alias=$cityTurn($chat,$platform,'Мск',['country'=>'Турция'],['city','date'],MaxSearchApi::$statusAi);
                $check($platform.' Moscow alias advances without another city question or model call',
                    [$alias['writes'],array_column($alias['messages'],'text'),$alias['ai_text']],
                    [[[$chat,['city'=>'Москва']]],[MissingFieldQuestionService::question('date')],null]);
                foreach (['SVO'=>['SVO','Москва','Позвать менеджера'],'Владик'=>['Владивосток','Владикавказ']] as $text=>$expected) {
                    $turn=$cityTurn($chat,$platform,$text,['country'=>'Турция'],['city','date'],MaxSearchApi::$statusAi,false);
                    $answer=$turn['messages'][0]['text']??'';
                    $check($platform.' clarifies '.$text.' without choosing a departure',
                        [$turn['writes'],$turn['model_calls'],count($turn['messages']),
                            array_values(array_filter($expected,static fn($word)=>!str_contains($answer,$word)))],
                        [[],[],1,[]]);
                }
            }
        } finally { TravelDirectoryRepository::$overrideDepartures=null; }
        $check('bare departure remains disabled for existing callers', DepartureCityResolver::resolveAndStore($chat, 'Казань'), false);

        $paidChat = -($chatBase + 10); $seed($paidChat);
        $before = count($sent);
        $enter('max', -$paidChat, '1234567890123456_region_213_campaign_42');
        $check('paid MAX entry retains exact Mini App attribution', $sent[$before]['buttons'][0][0]['url'] ?? null,
            'https://max.ru/fixture_bot?startapp=1234567890123456_region_213_campaign_42');
        $check('paid MAX entry retains subscription-first screen', count($sent[$before]['buttons'] ?? []), 1);
        $check('paid MAX entry retains delayed search introduction', end(MaxSearchApi::$searchIntros), [$paidChat, 60]);
        $check('paid MAX entry also clears remembered date', PendingMonthStore::get($paidChat), []);

        $payloadChat = $chatBase + 20; $seed($payloadChat);
        $enter('telegram', $payloadChat, 'tg_fixture');
        $check('Telegram payload start clears remembered date', PendingMonthStore::get($payloadChat), []);
        $check('Telegram payload start clears old edit snapshot', EditFlowService::captureSnapshot($payloadChat), []);
        EditFlowService::clearSnapshot($payloadChat);

        $sendOk = false;
        foreach (['max', 'telegram'] as $index=>$platform) {
            $external = $chatBase + 30 + $index; $chat = $platform === 'max' ? -$external : $external;
            $seed($chat); $writesBefore = count(MaxSearchApi::$writes);
            $enter($platform, $external);
            $check($platform . ' failed welcome does not write start state', count(MaxSearchApi::$writes), $writesBefore);
            $check($platform . ' failed welcome leaves no false active start state', MaxSearchApi::getCurentStatus($chat), 0);
        }
        $sendOk = true;
        $failureChat = $chatBase + 40; $chats[] = $failureChat; MaxSearchApi::$resetFailureChat = $failureChat;
        $before = count($sent);
        $enter('telegram', $failureChat);
        $check('Telegram reset failure still delivers welcome', count($sent), $before + 1);
        $check('Telegram reset failure remains observable', count(array_filter(DiagnosticLogger::$events,
            static fn(array $event): bool => ($event[1] ?? '') === 'reset_failed')), 1);
        MaxSearchApi::$resetFailureChat = null;
        }
    } catch (Throwable $e) {
        $failed++;
        echo 'FAIL  start parity fixture: ' . get_class($e) . ': ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine() . PHP_EOL;
    } finally {
        if (class_exists('EditFlowService')) foreach ($chats as $chat) EditFlowService::clearSnapshot($chat);
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tmp, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) { if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
        rmdir($tmp);
    }
    echo ($dateCityOnly ? "DATE AND CITY CLARIFICATIONS" : ($redundantOverlapOnly ? "REDUNDANT FACT OVERLAP" : ($overlapOnly ? "OVERLAPPING TURN" : ($clarificationOnly ? "USEFUL CLARIFICATIONS" : ($departureRetryOnly ? "DEPARTURE RETRY" : ($jointHandoff ? "COMPOUND HANDOFF" : ($jointOnly ? "COMPOUND JOINT" : "DIALOGUE START PARITY"))))))) . ": PASS {$passed} FAIL {$failed}\n";
    exit($failed > 0 ? 1 : 0);
}

require_once __DIR__ . '/../services/IncomingMessage.php';
require_once __DIR__ . '/../services/DialogueController.php';

$passed = 0;
$failed = 0;
function dcCheck(string $name, $actual, $expected): void {
    global $passed, $failed;
    if ($actual === $expected) { echo "PASS  {$name}\n"; $passed++; return; }
    echo "FAIL  {$name}\n";
    echo '      expected: '.json_encode($expected, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
    echo '      actual:   '.json_encode($actual, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n";
    $failed++;
}

$incoming = IncomingMessage::text(
    'telegram',
    77,
    77,
    'm1',
    'Хочу Турцию',
    ['first_name'=>'Ivan','last_name'=>'Petrov','username'=>'ivan']
);
$message = DialogueController::messageEnvelope($incoming);
dcCheck('message chat id preserved', $message['chat']['id'], 77);
dcCheck('message user first name preserved', $message['from']['first_name'], 'Ivan');
dcCheck('message platform preserved', $message['_platform'], 'telegram');
dcCheck('message text preserved', $message['text'], 'Хочу Турцию');

$callback = IncomingMessage::callback(
    'max',
    123,
    -123,
    'cb1',
    'manager_request',
    ['first_name'=>'Pavel']
);
$query = DialogueController::queryEnvelope($callback);
dcCheck('callback internal id preserved', $query['from']['id'], -123);
dcCheck('callback payload preserved', $query['data'], 'manager_request');
dcCheck('callback platform preserved', $query['_platform'], 'max');

$reply = DialogueController::objectionReply('очень дорого!');
dcCheck('price objection detected', is_string($reply), true);
dcCheck('normal message not objection', DialogueController::objectionReply('Турция на 7 ночей'), null);
dcCheck('objection response suggests dates', mb_strpos((string)$reply, 'сдвинуть даты') !== false, true);

$fixtureOutput = [];
$fixtureStatus = 0;
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --start-parity-fixture 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('real MAX/Telegram entry and start parity fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --compound-joint-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('joint compound MAX/Telegram fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --compound-handoff-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('joint compound DB handoff fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --departure-retry-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('unresolved departure recovery MAX/Telegram fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --useful-clarifications-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('useful clarification MAX/Telegram fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --overlapping-turn-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('overlapping native input fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --redundant-fact-overlap-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('redundant fact overlapping native input fixture', $fixtureStatus, 0);

$fixtureOutput = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' --date-city-clarifications-only 2>&1', $fixtureOutput, $fixtureStatus);
foreach ($fixtureOutput as $line) echo $line . PHP_EOL;
dcCheck('sequential complete date and departure alternatives native fixture', $fixtureStatus, 0);

$total = $passed + $failed;
echo "\n--------------------------\n";
echo "TOTAL {$total} | PASS {$passed} | FAIL {$failed}\n";
exit($failed > 0 ? 1 : 0);
