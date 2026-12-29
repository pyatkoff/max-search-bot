<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/services/ManagerQwenShadowService.php';
require_once dirname(__DIR__) . '/services/ManagerExternalBenchmarkTextRedactor.php';

final class QwenShadowFixtureReader
{
    public array $candidates = [];
    public array $receivedAfter = [];
    public int $admissionChecks = 0;
    public bool $crashAfterRequest = false;
    public ?int $revokedAt = null;

    public function next(callable $seen, int $now, array $after, ?array &$scanned): ?array
    {
        $this->receivedAfter = $after;
        $scanned = $after;
        foreach ($this->candidates as $candidate) {
            if ($seen($candidate)) continue;
            $lane = $candidate['lane'];
            $scanned[$lane] = ['captured_at'=>$candidate['captured_at'], 'baseline_id'=>$candidate['baseline_id']];
            $scanned['next_lane'] = $lane === 'manual' ? 'prepared' : 'manual';
            return $candidate;
        }
        return null;
    }

    public function stillAdmitted(array $candidate, int $now): bool
    {
        $this->admissionChecks++;
        if ($this->crashAfterRequest && $this->admissionChecks === 2) throw new RuntimeException('fixture interrupted');
        return $this->revokedAt === null || $this->admissionChecks < $this->revokedAt;
    }
}

function qwenShadowAssert(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function qwenShadowReject(callable $work, string $message): void
{
    try {
        $work();
    } catch (RuntimeException $error) {
        return;
    }
    throw new RuntimeException($message);
}

function qwenShadowCandidate(string $lane, int $n): array
{
    return [
        'lane'=>$lane,
        'baseline_id'=>hash($lane === 'manual' ? 'md5' : 'sha256', 'baseline-' . $n),
        'input_sha256'=>hash('sha256', 'fixture-input-' . $n),
        'context_revision'=>hash('sha256', 'fixture-context-' . $n),
        'input_provenance'=>$lane === 'manual' ? 'captured_manual_arguments' : 'server_issued_context',
        'external_model_input'=>'unknown',
        'manager_id'=>7, 'conversation_id'=>123, 'captured_at'=>1799999900,
        'context'=>[
            'instructions'=>'BASELINE_ONLY_INSTRUCTIONS',
            'image_manifest'=>[],
            'context'=>[
                'history_incomplete'=>false, 'media_unread'=>false, 'selections_link_unread'=>false,
                'messages'=>[
                    ['id'=>789, 'sender_type'=>'customer', 'text'=>'Хочу в Египет. Почта fixture@example.test.'],
                    ['id'=>790, 'sender_type'=>'manager', 'text'=>'Вижу запрос.'],
                ],
                'verified_company_facts'=>[['text'=>'Подбор туров.', 'provenance'=>'UNUSED_FIXTURE_SOURCE']],
            ],
        ],
        'baseline_proposal'=>['next_action'=>'clarify', 'draft'=>'PRIMARY_DRAFT_FIXTURE'],
    ];
}

function qwenShadowResponse(string|array $content, string $model = 'qwen4-anytour', string $finish = 'stop'): string
{
    return ManagerQwenShadowLedger::json([
        'model'=>$model, 'choices'=>[['finish_reason'=>$finish, 'message'=>[
            'content'=>is_string($content) ? $content : ManagerQwenShadowLedger::json($content),
        ]]],
    ]);
}

function qwenShadowReceipt(string $dir, array $candidate): array
{
    foreach (glob($dir . '/*.claim.json') ?: [] as $path) {
        $claim = ManagerQwenShadowLedger::read($path, 8192);
        if ($claim['baseline_id'] === $candidate['baseline_id']) {
            $receipt = substr($path, 0, -strlen('.claim.json')) . '.receipt.json';
            return [$claim, ManagerQwenShadowLedger::present($receipt) ? ManagerQwenShadowLedger::read($receipt, 8192) : null, $path];
        }
    }
    throw new RuntimeException('claim not found');
}

function qwenShadowRemove(string $directory): void
{
    foreach (scandir($directory) ?: [] as $file) {
        if ($file === '.' || $file === '..') continue;
        $path = $directory . '/' . $file;
        if (is_dir($path)) qwenShadowRemove($path);
        else unlink($path);
    }
    rmdir($directory);
}

$modelList = '{"data":[{"id":"qwen4-anytour"}]}';
$probePaths = [];
$qwenProbe = static function (string $path) use (&$modelList, &$probePaths): ?string {
    $probePaths[] = $path;
    return match ($path) {
        '/health' => '{"status":"ok"}',
        '/v1/models' => $modelList,
        default => null,
    };
};
qwenShadowAssert(ManagerQwenShadowService::probe($qwenProbe) === 'ready'
    && $probePaths === ['/health', '/v1/models'], 'probe checks the expected alias using only health and model reads');
$modelList = '{"data":[{"id":"another-model"}]}';
qwenShadowAssert(ManagerQwenShadowService::probe($qwenProbe) === 'model_mismatch', 'another model is not ready');
$noHealth = static function (string $path): ?string {
    if ($path !== '/health') throw new RuntimeException('probe queried models without health');
    return null;
};
qwenShadowAssert(ManagerQwenShadowService::probe($noHealth) === 'unavailable', 'missing service stays unavailable');

$oldUmask = umask(0077);
$private = realpath(sys_get_temp_dir()) . '/manager-qwen-fixture-' . bin2hex(random_bytes(6));
mkdir($private, 0700);
try {
    $app = $private . '/app';
    $ledger = $private . '/ledger';
    mkdir($app, 0700);
    mkdir($ledger, 0700);
    $primary = $app . '/existing-preparation-queue.json';
    file_put_contents($primary, '{"prepared":"PRIMARY_DRAFT_FIXTURE","manual":"PRIMARY_MANUAL_FIXTURE"}');
    $primaryBefore = hash_file('sha256', $primary);
    $config = $private . '/manager-qwen-shadow.json';
    $settings = [
        'enabled'=>true, 'model_id'=>'qwen4-anytour', 'ledger_dir'=>$ledger, 'manager_ids'=>[7],
    ];
    $failIfCalled = static function (): never { throw new RuntimeException('disabled tick initialized a dependency'); };
    ManagerQwenShadowService::tick(ManagerQwenShadowService::settings(false, $app), $failIfCalled, $failIfCalled);
    file_put_contents($config, ManagerQwenShadowLedger::json(array_replace($settings, ['enabled'=>false, 'manager_ids'=>[]])));
    $disabled = ManagerQwenShadowService::tick(ManagerQwenShadowService::settings($config, $app), $failIfCalled, $failIfCalled);
    qwenShadowAssert($disabled === ['ok'=>true, 'state'=>'disabled', 'provider_calls'=>0], 'opt-out is inert');
    qwenShadowAssert(count(scandir($ledger)) === 2, 'opt-out creates no ledger');

    file_put_contents($config, ManagerQwenShadowLedger::json($settings + ['endpoint'=>'http://example.test/']));
    qwenShadowReject(static fn()=>ManagerQwenShadowService::settings($config, $app), 'arbitrary transport accepted');
    file_put_contents($config, ManagerQwenShadowLedger::json(array_replace($settings, ['manager_ids'=>range(1, 21)])));
    qwenShadowReject(static fn()=>ManagerQwenShadowService::settings($config, $app), 'oversized cohort exceeds reader bounds');
    $allSettings = array_replace($settings, ['manager_ids'=>'all']);
    file_put_contents($config, ManagerQwenShadowLedger::json($allSettings));
    qwenShadowAssert(ManagerQwenShadowService::settings($config, $app) === $allSettings, 'explicit all-manager scope accepted');
    foreach (['ALL', '*', true, [], [7, 7]] as $invalidScope) {
        file_put_contents($config, ManagerQwenShadowLedger::json(array_replace($settings, ['manager_ids'=>$invalidScope])));
        qwenShadowReject(static fn()=>ManagerQwenShadowService::settings($config, $app), 'invalid scope must never widen the pilot');
    }
    file_put_contents($config, ManagerQwenShadowLedger::json($settings));
    chmod($config, 0644);
    qwenShadowReject(static fn()=>ManagerQwenShadowService::settings($config, $app), 'public config accepted');
    chmod($config, 0600);
    qwenShadowAssert(ManagerQwenShadowService::settings($config, $app) === $settings, 'valid private settings rejected');

    $now = 1800000000;
    $clock = static function () use (&$now): int { return $now; };
    $reader = new QwenShadowFixtureReader();
    $manual = qwenShadowCandidate('manual', 1);
    $manual['context']['image_manifest'] = [['payload_sha256'=>hash('sha256', 'fixture-omitted-image')]];
    $manual['context']['context']['origin_posts']['current'] = [
        'entry_id'=>456, 'title'=>'Публикация', 'text'=>'Отель у моря. Ссылка https://example.test/full-image.',
        'unavailable'=>false, 'text_truncated'=>false,
    ];
    $prepared = qwenShadowCandidate('prepared', 2);
    $prepared['context']['context']['selection_snapshots'] = [['fixture'=>'excluded from projection']];
    $reader->candidates = [$manual, $prepared];
    $maker = static fn()=> $reader;
    $calls = [];
    $success = ['next_action'=>'clarify', 'draft'=>'Какие даты вам подходят?', 'rationale'=>'Нужно уточнить даты: диапазон неизвестен.'];
    $responder = static function (string $body) use (&$calls, $success): string {
        $calls[] = json_decode($body, true, 12, JSON_THROW_ON_ERROR);
        return qwenShadowResponse($success);
    };

    $first = ManagerQwenShadowService::tick($settings, $maker, $responder, $clock);
    qwenShadowAssert($first === ['ok'=>true, 'state'=>'ready', 'provider_calls'=>1], 'manual baseline result');
    qwenShadowAssert(count($calls) === 1 && $calls[0]['model'] === 'qwen4-anytour'
        && $calls[0]['chat_template_kwargs'] === ['enable_thinking'=>false]
        && $calls[0]['response_format'] === ['type'=>'json_object'], 'bounded model request');
    $observation = json_decode($calls[0]['messages'][1]['content'], true, 12, JSON_THROW_ON_ERROR);
    qwenShadowAssert($observation['images_omitted'] === true && $observation['origin_post']['title'] === 'Публикация'
        && str_contains($observation['origin_post']['caption'], 'Отель у моря')
        && !str_contains($observation['origin_post']['caption'], 'https://'), 'admitted caption and omitted image');
    $wire = ManagerQwenShadowLedger::json($calls[0]);
    foreach (['fixture@example.test', 'BASELINE_ONLY_INSTRUCTIONS', 'UNUSED_FIXTURE_SOURCE',
        'PRIMARY_DRAFT_FIXTURE', 'payload_sha256', 'conversation_id'] as $privateString) {
        qwenShadowAssert(!str_contains($wire, $privateString), 'unnecessary private field in model request');
    }
    [$claim, $receipt, $claimPath] = qwenShadowReceipt($ledger, $manual);
    qwenShadowAssert($claim['images_omitted'] === true && $claim['omitted_image_count'] === 1
        && $claim['external_model_input'] === 'unknown' && $claim['input_sha256'] === $manual['input_sha256']
        && $claim['baseline_next_action'] === 'clarify' && $receipt['qwen_next_action'] === 'clarify'
        && $receipt['action_matches_baseline'] === true && $receipt['state'] === 'ready', 'complete immutable linkage');
    $bodyPath = $ledger . '/results-' . $receipt['result_day'] . '/' . basename($claimPath, '.claim.json') . '.json';
    qwenShadowAssert(ManagerQwenShadowLedger::read($bodyPath, 8192) === $success, 'private review result stores only validated schema');
    qwenShadowAssert(!str_contains(file_get_contents($claimPath), $success['draft']), 'no reply in metadata');
    $same = ManagerQwenShadowService::tick($settings, $failIfCalled, $failIfCalled, $clock);
    qwenShadowAssert($same['state'] === 'minute_consumed', 'same minute cannot reach another lane');

    $now += 60;
    $existingLock = (new ManagerQwenShadowLedger($ledger))->lock();
    qwenShadowAssert(is_resource($existingLock), 'fixture obtained worker lock');
    try {
        $concurrent = ManagerQwenShadowService::tick($settings, $failIfCalled, $failIfCalled, $clock);
        qwenShadowAssert($concurrent['state'] === 'busy', 'overlap must not claim or call');
    } finally {
        fclose($existingLock);
    }
    $second = ManagerQwenShadowService::tick($settings, $maker, $responder, $clock);
    qwenShadowAssert($second['state'] === 'ready' && count($calls) === 2, 'prepared lane runs in a later minute');
    [$preparedClaim, $preparedReceipt] = qwenShadowReceipt($ledger, $prepared);
    qwenShadowAssert($preparedClaim['input_provenance'] === 'server_issued_context'
        && $preparedClaim['images_omitted'] === false && $preparedClaim['selection_context_omitted'] === true
        && $preparedReceipt['state'] === 'ready', 'prepared provenance and omitted selection retained');

    $now += 60;
    $noReplay = ManagerQwenShadowService::tick($settings, $maker, $failIfCalled, $clock);
    qwenShadowAssert($noReplay['state'] === 'no_candidate', 'existing claims are never dispatched again');

    $now += 60;
    $unread = qwenShadowCandidate('manual', 3);
    $unread['context']['context']['media_unread'] = true;
    $reader->candidates[] = $unread;
    $skipped = ManagerQwenShadowService::tick($settings, $maker, $failIfCalled, $clock);
    qwenShadowAssert($skipped['state'] === 'unsupported_input' && $skipped['provider_calls'] === 0, 'genuinely unread input excluded');

    $invalidCases = [
        [qwenShadowResponse(['next_action'=>'clarify', 'draft'=>null, 'rationale'=>'Отсутствует нужное вложение.']), 'draft_rejected'],
        [qwenShadowResponse($success, 'another-model'), 'response_envelope_invalid'],
        [qwenShadowResponse($success, 'qwen4-anytour', 'length'), 'output_limit'],
        [qwenShadowResponse('{"next_action":"clarify","next_action":"clarify","draft":"Даты?","rationale":"Уточнить."}'),
            'proposal_schema_invalid'],
        [qwenShadowResponse(array_replace($success, ['draft'=>'fixture@example.test'])), 'draft_rejected'],
        ["\xFF", 'response_json_invalid'],
        [str_repeat('x', 24577), 'response_too_large'],
    ];
    $rejectionPaths = [];
    foreach ($invalidCases as $index => [$response, $reason]) {
        $now += 60;
        $bad = qwenShadowCandidate('prepared', 10 + $index);
        $reader->candidates[] = $bad;
        $invalid = ManagerQwenShadowService::tick($settings, $maker, static fn()=>$response, $clock);
        [, $invalidReceipt, $invalidClaimPath] = qwenShadowReceipt($ledger, $bad);
        qwenShadowAssert($invalid['state'] === 'invalid_response' && !isset($invalidReceipt['result_day'])
            && !isset($invalidReceipt['qwen_next_action']) && $invalidReceipt['rejection_reason'] === $reason
            && $invalidReceipt['rejection_response_bytes'] === strlen($response),
            'rejected output keeps its reason without becoming a draft');
        $day = intdiv($now, 86400);
        $key = basename($invalidClaimPath, '.claim.json');
        $path = $ledger . '/results-' . $day . '/' . $key . '.rejected.json';
        qwenShadowAssert(!file_exists($ledger . '/results-' . $day . '/' . $key . '.json'),
            'unvalidated output not retained as a proposal');
        if ($reason === 'response_too_large') {
            qwenShadowAssert(!$invalidReceipt['rejection_raw_saved'] && !file_exists($path),
                'oversized diagnostic body not retained');
            continue;
        }
        qwenShadowAssert($invalidReceipt['rejection_raw_saved'] && $invalidReceipt['rejection_day'] === $day
            && $invalidReceipt['rejection_expires_at'] === ($day + 7) * 86400,
            'bounded rejection evidence has the existing private retention');
        $rejected = ManagerQwenShadowLedger::read($path, 65536);
        qwenShadowAssert($rejected['reason'] === $reason && base64_decode($rejected['response_base64'], true) === $response,
            'private diagnostic retains the exact bounded body');
        $rejectionPaths[] = $path;
    }

    $now += 60;
    $interrupted = qwenShadowCandidate('manual', 20);
    $reader->candidates[] = $interrupted;
    $reader->admissionChecks = 0;
    $reader->crashAfterRequest = true;
    qwenShadowReject(static fn()=>ManagerQwenShadowService::tick($settings, $maker, $responder, $clock), 'crash fixture did not interrupt');
    [, $pendingReceipt] = qwenShadowReceipt($ledger, $interrupted);
    qwenShadowAssert($pendingReceipt === null, 'interrupted claim included no terminal proof');
    $now += 60;
    $reader->crashAfterRequest = false;
    $recovered = ManagerQwenShadowService::tick($settings, $maker, $failIfCalled, $clock);
    [, $unknown] = qwenShadowReceipt($ledger, $interrupted);
    qwenShadowAssert($recovered['state'] === 'no_candidate' && $unknown['state'] === 'unknown', 'recovery never retries unknown dispatch');

    $now += 60;
    $revoked = qwenShadowCandidate('prepared', 21);
    $reader->candidates[] = $revoked;
    $reader->admissionChecks = 0;
    $reader->revokedAt = 2;
    $afterAuth = ManagerQwenShadowService::tick($settings, $maker, $responder, $clock);
    [, $revokedReceipt] = qwenShadowReceipt($ledger, $revoked);
    qwenShadowAssert($afterAuth['state'] === 'revoked' && !isset($revokedReceipt['result_day']), 'revoked result is dropped');

    $now += 60;
    $reader->revokedAt = null;
    $transportUnknown = qwenShadowCandidate('manual', 22);
    $reader->candidates[] = $transportUnknown;
    $failure = ManagerQwenShadowService::tick($settings, $maker, static fn()=>null, $clock);
    [, $transportReceipt] = qwenShadowReceipt($ledger, $transportUnknown);
    qwenShadowAssert($failure['state'] === 'unknown' && $failure['provider_calls'] === 1
        && $transportReceipt['state'] === 'unknown' && !isset($transportReceipt['result_day']), 'ambiguous transport commits terminal metadata only');

    $now += 60;
    $priceObjection = qwenShadowCandidate('prepared', 23);
    $priceObjection['baseline_proposal']['next_action'] = 'check_offer';
    $reader->candidates[] = $priceObjection;
    $checkOffer = array_replace($success, ['next_action'=>'check_offer', 'draft'=>'Какой бюджет вам подходит?']);
    $actualCheck = ManagerQwenShadowService::tick($settings, $maker, static fn()=>qwenShadowResponse($checkOffer), $clock);
    [, $offerReceipt] = qwenShadowReceipt($ledger, $priceObjection);
    qwenShadowAssert($actualCheck['state'] === 'ready' && $offerReceipt['action_matches_baseline'] === true
        && $offerReceipt['qwen_next_action'] === 'check_offer', 'permitted verification can include a client draft');

    $newManual = array_replace(qwenShadowCandidate('manual', 24), ['manager_id'=>101]);
    $newPrepared = array_replace(qwenShadowCandidate('prepared', 25), ['manager_id'=>102]);
    array_push($reader->candidates, $newManual, $newPrepared);
    $callsBeforeScopeChange = count($calls);
    $sameMinute = ManagerQwenShadowService::tick($allSettings, $failIfCalled, $failIfCalled, $clock);
    qwenShadowAssert($sameMinute['state'] === 'minute_consumed', 'widening cannot run another comparison in the same minute');
    $now += 60;
    $reader->admissionChecks = 0;
    $allManual = ManagerQwenShadowService::tick($allSettings, $maker, $responder, $clock);
    [, $allManualReceipt] = qwenShadowReceipt($ledger, $newManual);
    qwenShadowAssert($allManual['state'] === 'ready' && $allManualReceipt['state'] === 'ready'
        && $reader->receivedAfter === [] && $reader->admissionChecks === 2
        && count($calls) === $callsBeforeScopeChange + 1, 'widened scope scans from the start without replay or permission bypass');
    $now += 60;
    $allPrepared = ManagerQwenShadowService::tick($allSettings, $maker, $responder, $clock);
    [, $allPreparedReceipt] = qwenShadowReceipt($ledger, $newPrepared);
    qwenShadowAssert($allPrepared['state'] === 'ready' && $allPreparedReceipt['state'] === 'ready'
        && $reader->admissionChecks === 4 && count($calls) === $callsBeforeScopeChange + 2,
        'widened scope includes the prepared lane with current admission checks');
    $now += 60;
    $narrowed = ManagerQwenShadowService::tick($settings, $maker, $failIfCalled, $clock);
    qwenShadowAssert($narrowed['state'] === 'no_candidate' && $reader->receivedAfter === [],
        'restoring allowlist resets the cursor without replay');

    $now += 7 * 86400;
    ManagerQwenShadowService::tick($settings, $maker, $failIfCalled, $clock);
    qwenShadowAssert(!file_exists($bodyPath) && is_file($claimPath), 'review text expires and deduplication remains intact');
    foreach ($rejectionPaths as $path) {
        qwenShadowAssert(!file_exists($path), 'rejected bodies expire with private review text');
    }
    qwenShadowAssert(hash_file('sha256', $primary) === $primaryBefore, 'shadow never changes existing prepared and manual drafts');
    echo "Manager Qwen shadow regression: ok\n";
} finally {
    qwenShadowRemove($private);
    umask($oldUmask);
}

require __DIR__ . '/qwen_ssh_transport_checks.php';
require __DIR__ . '/fixtures/manager_qwen_shadow_pilot.php';
require __DIR__ . '/fixtures/manager_qwen_pilot_status.php';

require __DIR__ . '/fixtures/anytour_archive_qwen_replay.php';

$externalRedactionCases = [
    [
        'Анна, проверьте бронь №AB-123456. Пишите @anytour_fixture или t.me/anytour_fixture',
        '[имя скрыто], проверьте бронь [номер скрыт]. Пишите [аккаунт скрыт] или [ссылка не прочитана]',
    ],
    [
        'ФИО: Иванов Иван Иванович. Паспорт серия и номер 12 34 567890. Карта: № 1234 5678 9012 3456.',
        'ФИО: [имя скрыто]. Паспорт [номер скрыт]. Карта [номер скрыт].',
    ],
    [
        "Меня зовут Жанна-Софи Дюпон.\nДоговор ZX_876543, почта person@example.test, тел. +7 (900) 000-00-00",
        "Меня зовут [имя скрыто].\nДоговор [номер скрыт], почта [email скрыт], тел. [телефон скрыт]",
    ],
    [
        'Новые даты 12.06.2027–19.06.2027, 7–9 ночей, двое взрослых и ребёнок 8 лет, до 180 000 ₽. Отель Rixos Premium Belek.',
        'Новые даты 12.06.2027–19.06.2027, 7–9 ночей, двое взрослых и ребёнок 8 лет, до 180 000 ₽. Отель Rixos Premium Belek.',
    ],
    [
        'ФИО: иванов иван иванович. Бронь 2027-06-18. Бронь 120000 ₽.',
        'ФИО: [имя скрыто]. Бронь 2027-06-18. Бронь 120000 ₽.',
    ],
    [
        'Паспорт 12 3456789. СНИЛС 123-456-789 00. Оплату по заявке #ZX12345 проверим.',
        'Паспорт [номер скрыт]. СНИЛС [номер скрыт]. Оплату по заявке [номер скрыт] проверим.',
    ],
    [
        "Здравствуйте, Ayşe! ФИО: IVANOV IVAN, дата рождения 12.04.1988.\nС уважением, Sarah Jones",
        "Здравствуйте, [имя скрыто]! ФИО: [имя скрыто], дата рождения [дата рождения скрыта].\nС уважением, [имя скрыто]",
    ],
    [
        'Rixos Sungate, Barut Hemera, Анталья, Кемер, Пхукет. Вылет 15.06.2027, 2 взр + 1 реб 5 лет, 150 000 руб или 2500$; предел 2000000 ₽.',
        'Rixos Sungate, Barut Hemera, Анталья, Кемер, Пхукет. Вылет 15.06.2027, 2 взр + 1 реб 5 лет, 150 000 руб или 2500$; предел 2000000 ₽.',
    ],
    [
        'Бронь на 18.06.2027; заявка от 27.01; подборка https://qui-quo.ru/s/example.',
        'Бронь на 18.06.2027; заявка от 27.01; подборка [ссылка на подборку не прочитана]',
    ],
];
foreach ($externalRedactionCases as [$raw, $expected]) {
    $projected = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($raw);
    qwenShadowAssert($projected === $expected, 'benchmark text masks personal data and preserves trip facts');
    qwenShadowAssert(ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($projected) === $projected, 'benchmark projection is idempotent');
}
foreach ([
    'Контакт @ab',
    'Код 1234567',
    'Здесь 12 34 567890',
    'IVANOV IVAN',
    'Иванов Иван Иванович 12.04.1988',
] as $unresolved) {
    qwenShadowAssert(
        ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($unresolved) === null,
        'benchmark candidate with unresolved identifying patterns must stay for review'
    );
}
try {
    ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark("\xff");
    throw new RuntimeException('benchmark projection accepted invalid UTF-8');
} catch (InvalidArgumentException $expected) {
    // Invalid text has no exportable projection.
}
$selectionUnread = $linksRedacted = false;
qwenShadowAssert(
    ManagerAiTextRedactor::redact('Анна, бронь AB-123456.', $selectionUnread, $linksRedacted) === 'Анна, бронь AB-123456.',
    'the existing live projection retains its current behavior'
);
echo "Manager external benchmark redaction: ok\n";

foreach (['trip','review','router'] as $test) {
    (static function (string $name): void {
        require __DIR__.'/ghost_lab/'.$name.'.php';
    })($test);
}
