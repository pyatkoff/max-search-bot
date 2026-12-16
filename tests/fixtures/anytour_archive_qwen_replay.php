<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/services/AnyTourArchiveQwenReplayReader.php';
require_once dirname(__DIR__, 2) . '/services/AnyTourArchiveTrainingReference.php';

function archiveReplayExpect(bool $condition, string $test): void
{
    if (!$condition) throw new RuntimeException($test);
}

function archiveReplayFixture(int $id, string $native, string $text = 'Нужен тур в Бодрум на двоих'): array
{
    $time = '2024-07-12T10:00:00Z';
    return [
        'project_key'=>'anytour', 'source_kind'=>'telegram_archive', 'source_id'=>$id,
        'mode'=>'historical_replay', 'source_revision'=>hash('sha256', (string)$id),
        'reference_time'=>$time,
        'sampling'=>['kind'=>'substantive', 'identity_complete'=>true, 'identity_keys'=>[str_repeat('a',64)]],
        'payload'=>['revised_question'=>false, 'history_incomplete'=>true, 'cutoff'=>['native_message_id'=>$native],
            'messages'=>[['id'=>$id, 'sender_type'=>'tourist', 'created_at'=>$time, 'text'=>$text,
                'media_unread'=>false, 'links_redacted'=>false, 'source_text_unavailable'=>false]]],
    ];
}

function archiveReplayRemove(string $directory): void
{
    foreach (new FilesystemIterator($directory) as $entry) {
        if ($entry->isDir()) archiveReplayRemove($entry->getPathname());
        else unlink($entry->getPathname());
    }
    rmdir($directory);
}

$archiveReplayOldUmask = umask(0077);
$directory = sys_get_temp_dir() . '/archive-replay-regression-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700)) throw new RuntimeException('fixture_directory');
try {
    $night = strtotime('today 22:00 UTC');
    $ledger = new ManagerQwenShadowLedger($directory);
    $fixtures = [
        1=>archiveReplayFixture(1, '12', 'Номер карты 1234 5678 9012 3456'),
        2=>archiveReplayFixture(2, '13'),
        3=>archiveReplayFixture(3, '13'), // Same private peer and native step, imported twice.
        4=>archiveReplayFixture(4, '14'),
        5=>archiveReplayFixture(5, '15'),
    ];
    $fixtures[5]['sampling']['identity_keys'] = [str_repeat('b', 64)]; // Reserved cohort.
    $fixtures[2]['payload']['messages'] = array_merge(
        array_fill(0, 3, ['id'=>1, 'sender_type'=>'manager', 'created_at'=>'2024-07-12T09:00:00Z',
            'text'=>str_repeat('Старое сообщение. ', 500), 'media_unread'=>false,
            'links_redacted'=>false, 'source_text_unavailable'=>false]),
        $fixtures[2]['payload']['messages']
    );
    $scan = static function (int $after, int $limit) use ($fixtures): array {
        $ids = array_values(array_filter(array_keys($fixtures), static fn(int $id): bool => $id > $after));
        return ['source_ids'=>array_slice($ids, 0, $limit), 'has_more'=>count($ids)>$limit];
    };
    $snapshot = static function (int $id) use (&$fixtures): ?array { return $fixtures[$id] ?? null; };
    $allows = static fn(string $identity): bool => $identity === str_repeat('a', 64);
    $requests = 0;
    $request = static function (string $encoded) use (&$requests, &$fixtures): string {
        $requests++;
        $transport = json_decode($encoded, true, 32, JSON_THROW_ON_ERROR);
        $input = json_decode($transport['messages'][1]['content'], true, 32, JSON_THROW_ON_ERROR);
        archiveReplayExpect(strlen($encoded) <= 10000, 'bridge byte limit');
        archiveReplayExpect($input['history_incomplete'] === true && count($input['messages']) === 1,
            'oversized prefix retained focal question only');
        archiveReplayExpect(!str_contains($encoded, '1234 5678') && !str_contains($encoded, 'Старое сообщение'),
            'omitted private and oversized text');
        if ($requests === 2) {
            $fixtures[4]['source_revision'] = str_repeat('f', 64); // Revoked/changed in flight.
        }
        $reply = json_encode(['next_action'=>'clarify', 'draft'=>'Из какого города вылет?', 'rationale'=>'Город вылета неизвестен.']);
        return json_encode(['model'=>'qwen4-anytour', 'choices'=>[['finish_reason'=>'stop','message'=>['content'=>$reply]]]]);
    };
    $tick = static fn(int $now): array => AnyTourArchiveQwenReplay::tick($ledger, $scan, $snapshot, $allows, $request, $now);
    archiveReplayExpect($tick($night-60)['state']==='outside_window' && $requests===0, 'outside window');
    archiveReplayExpect($tick($night)===['state'=>'ready','scanned'=>2] && $requests===1, 'skip private focal step');
    $reviewKey = str_repeat('r', 32);
    $readyKey = hash('sha256', "anytour-archive-qwen-replay-v1\n" . str_repeat('a',64) . "\n13");
    $reference = $readyKey . '.' . hash_hmac('sha256', "anytour.archive.qwen.review.v1\n" . $readyKey, $reviewKey);
    $readback = new AnyTourArchiveQwenReplayReader($directory);
    $sourceMatches = static fn(string $id,array $claim):bool =>
        AnyTourArchiveQwenReplay::caseSourceMatches($id,$claim,$snapshot($claim['source_id']),$allows);
    $readyReceipt = ManagerQwenShadowLedger::read($directory.'/'.$readyKey.'.receipt.json',2048);
    $checkedAt = $readyReceipt['finished_at'] + 1;
    $detail = $readback->readCase($reference,$checkedAt,$reviewKey,$sourceMatches);
    archiveReplayExpect($detail['status']==='ready'
        && $detail['proposal']['draft']==='Из какого города вылет?'
        && $detail['context']['messages'][0]['text']===$fixtures[2]['payload']['messages'][3]['text']
        && count($detail['context']['messages'])===1 && !isset($detail['archive_model_input']), 'exact retained proposal and context');
    archiveReplayExpect($readback->readCase($reference,$checkedAt,'different authorization',$sourceMatches)['status']==='case_unavailable',
        'references bound to current authorization');
    archiveReplayExpect($readback->readCase($reference,$readyReceipt['result_expires_at'],$reviewKey,$sourceMatches)['status']==='case_unavailable',
        'expired context cannot be returned');
    $sourceReads = 0;
    $changedWhileReading = static function(string $id,array $claim)use(&$sourceReads,$sourceMatches):bool {
        return ++$sourceReads===1 && $sourceMatches($id,$claim);
    };
    archiveReplayExpect($readback->readCase($reference,$checkedAt,$reviewKey,$changedWhileReading)['status']==='case_unavailable'
        && $sourceReads===2, 'recheck source before returning');

    $statusDirectory = $directory.'/status-fixture';
    mkdir($statusDirectory,0700);
    $statusLedger = new ManagerQwenShadowLedger($statusDirectory);
    $statusLedger->claim($readyKey,['dialogue_key'=>str_repeat('a',64)]);
    $statusLedger->finish($readyKey,'ready',$night+10,600,$detail['proposal']);
    $log = $statusDirectory.'/cron.log';
    file_put_contents($log, ManagerQwenShadowLedger::json(['observed_at'=>$night,'state'=>'ready','scanned'=>2])."\n"
        .ManagerQwenShadowLedger::json(['observed_at'=>$night+120,'state'=>'no_candidate','scanned'=>3,'recovered_unknown'=>true])."\n"
        .ManagerQwenShadowLedger::json(['observed_at'=>$night+240,'state'=>'unknown']));
    $statusReader = new AnyTourArchiveQwenReplayReader($statusDirectory);
    $status = $statusReader->status($night+240,$reviewKey,1);
    archiveReplayExpect($status['status']==='observed' && $status['ready_steps']===1 && $status['dialogues_with_ready_steps']===1
        && $status['tick_states']['ready']===1 && $status['tick_states']['unknown']===0
        && $status['archive_rows_scanned']===5 && $status['interrupted_attempts_recovered']===1
        && $status['recent_ready'][0]['review_ref']===$reference && $status['quality_reviews']['count']===null,
        'bounded nightly status separates a ready step from a quality review and ignores incomplete lines');
    archiveReplayExpect($tick($night+10)['state']==='slot_consumed' && $requests===1, 'one attempt per slot');
    archiveReplayExpect($tick($night+120)===['state'=>'source_changed','scanned'=>2] && $requests===2,
        'dedupe import, discard in-flight edited source');
    archiveReplayExpect($tick($night+240)===['state'=>'no_candidate','scanned'=>1] && $requests===2,
        'reserved cohort excluded');
    archiveReplayExpect($tick($night+360)['state']==='archive_caught_up' && $requests===2, 'empty archive remains quiet');

    $fixtures[6] = archiveReplayFixture(6, '16');
    $discover = static fn(int $after, int $limit): array => ['source_ids'=>$after<6?[6]:[], 'has_more'=>false];
    $interrupt = static fn(string $payload): never => throw new RuntimeException('fixture_interruption');
    $nextNight = $night + 86400;
    try {
        AnyTourArchiveQwenReplay::tick($ledger, $discover, $snapshot, $allows, $interrupt, $nextNight);
        throw new LogicException('interrupted inference was swallowed');
    } catch (RuntimeException $error) {
        archiveReplayExpect($error->getMessage()==='fixture_interruption', 'interrupted inference');
    }
    $again = AnyTourArchiveQwenReplay::tick($ledger, $discover, $snapshot, $allows, $request, $nextNight+120);
    archiveReplayExpect($again===['state'=>'no_candidate','scanned'=>0,'recovered_unknown'=>true] && $requests===2, 'no inference retry');
    $key = hash('sha256', "anytour-archive-qwen-replay-v1\n" . str_repeat('a',64) . "\n16");
    archiveReplayExpect(count(glob($directory . '/results-*/*.json') ?: []) <= 1, 'changed result not stored');
    $receipt = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS));
    $unknown = false;
    foreach ($receipt as $file) {
        if (!str_contains($file->getFilename(), $key) || !str_contains($file->getFilename(), 'receipt')) continue;
        $unknown = ManagerQwenShadowLedger::read($file->getPathname(), 2048)['state']==='unknown';
    }
    archiveReplayExpect($unknown, 'unknown receipt retained');
    $compareDirectory = $directory . '/local-comparison';
    mkdir($compareDirectory, 0700);
    $compareLedger = new ManagerQwenShadowLedger($compareDirectory);
    $modeFile = $compareDirectory . '/local-comparison.json';
    archiveReplayExpect(!AnyTourArchiveQwenReplay::comparisonEnabled($compareDirectory), 'comparison off by default');
    file_put_contents($modeFile, '{"enabled":true}');
    archiveReplayExpect(AnyTourArchiveQwenReplay::comparisonEnabled($compareDirectory), 'private comparison opt-in');
    file_put_contents($modeFile, '{"enabled":false}');
    archiveReplayExpect(!AnyTourArchiveQwenReplay::comparisonEnabled($compareDirectory), 'comparison switch off');
    chmod($modeFile, 0644);
    try {
        AnyTourArchiveQwenReplay::comparisonEnabled($compareDirectory);
        throw new LogicException('non-private comparison configuration was accepted');
    } catch (RuntimeException $error) {
        archiveReplayExpect($error->getMessage() === 'shadow_file_invalid', 'comparison flag must be private');
    }
    unlink($modeFile);
    $cases = [1=>archiveReplayFixture(1, '31'), 2=>archiveReplayFixture(2, '31'), 3=>archiveReplayFixture(3, '32')];
    $compareScan = static fn(int $after, int $limit): array => [
        'source_ids'=>array_values(array_filter(array_keys($cases), static fn(int $id): bool => $id > $after)),
        'has_more'=>false,
    ];
    $compareSnapshot = static function(int $id) use (&$cases): ?array { return $cases[$id] ?? null; };
    $calls = [];
    $compareRequest = static function (string $encoded) use (&$calls): ?string {
        $message = json_decode($encoded, true, 12, JSON_THROW_ON_ERROR);
        $model = $message['model'];
        unset($message['model']);
        $calls[] = [$model, $message];
        if ($model === 'qwen35-4B') throw new RuntimeException('fixture_compact_interruption');
        $draft = json_encode(['next_action'=>'clarify', 'draft'=>'Когда хотите вылететь?', 'rationale'=>'Дат нет.']);
        return json_encode(['model'=>$model, 'choices'=>[['finish_reason'=>'stop','message'=>['content'=>$draft]]],
            'usage'=>['completion_tokens'=>122], 'timings'=>['predicted_per_second'=>9.25, 'prompt_ms'=>1600]]);
    };
    $compareTick = static fn(int $now, bool $enabled = true): array => AnyTourArchiveQwenReplay::tick(
        $compareLedger, $compareScan, $compareSnapshot, $allows, $compareRequest, $now, $enabled
    );

    // A previous Qwen4-only claim is reused after the existing archive cursor wraps.
    archiveReplayExpect($compareTick($night, false)['state'] === 'ready', 'pre-existing Qwen4');
    archiveReplayExpect($compareTick($night+120, false)['state'] === 'ready', 'old worker reaches the next step');
    archiveReplayExpect($compareTick($night+240, false)['state'] === 'no_candidate', 'old worker reaches archive end');
    array_splice($calls, 1, 1); // The second baseline belongs to another step.
    try {
        $compareTick($night + 86400);
        throw new LogicException('interrupted compact inference was swallowed');
    } catch (RuntimeException $error) {
        archiveReplayExpect($error->getMessage() === 'fixture_compact_interruption', 'compact interruption');
    }
    $compact = $compareTick($night + 86400 + 120);
    archiveReplayExpect($compact['state'] === 'ready' && $compact['model'] === 'qwen35-9B'
        && $compact['recovered_unknown'] === true && count($calls) === 3, 'one unknown does not prevent other models');
    archiveReplayExpect(array_column($calls, 0) === AnyTourArchiveQwenReplay::MODELS
        && $calls[0][1] === $calls[1][1] && $calls[1][1] === $calls[2][1], 'same frozen input and independent calls');

    $stepKey = hash('sha256', "anytour-archive-qwen-replay-v1\n" . str_repeat('a',64) . "\n31");
    $compactKey = hash('sha256', "anytour-archive-replay-model-v1\n" . $stepKey . "\nqwen35-9B");
    $compactRef = $compactKey . '.' . hash_hmac('sha256', "anytour.archive.qwen.review.v1\n" . $compactKey, $reviewKey);
    $compactReceipt = ManagerQwenShadowLedger::read($compareDirectory.'/'.$compactKey.'.receipt.json',2048);
    archiveReplayExpect($compactReceipt['inference_metrics'] === [
        'request_ms'=>$compactReceipt['inference_metrics']['request_ms'],
        'completion_tokens'=>122, 'generation_tokens_per_second'=>9.25,
    ] && is_int($compactReceipt['inference_metrics']['request_ms']),
        'capture only explicit generation throughput and completion tokens');
    $compareReader = new AnyTourArchiveQwenReplayReader($compareDirectory);
    $compareAllowed = static fn(string $id, array $claim): bool =>
        AnyTourArchiveQwenReplay::caseSourceMatches($id, $claim, $compareSnapshot($claim['source_id']), $allows);
    $compactRead = $compareReader->readCase($compactRef, $compactReceipt['finished_at']+1, $reviewKey, $compareAllowed);
    archiveReplayExpect(($compactRead['model'] ?? null) === 'qwen35-9B'
        && $compactRead['proposal']['draft'] === 'Когда хотите вылететь?', 'read exact compact proposal through original scope');

    $cases[3]['source_revision'] = str_repeat('e', 64);
    $next = $compareTick($night+86400+240);
    archiveReplayExpect($next['state'] === 'no_candidate' && $next['scanned'] === 2 && count($calls) === 3,
        'skip duplicate archive copy and refuse to pair a changed prefix');

    $localStatusDirectory = $directory . '/local-status';
    mkdir($localStatusDirectory, 0700);
    $localStatusLedger = new ManagerQwenShadowLedger($localStatusDirectory);
    $localStatusLedger->claim($stepKey, ['dialogue_key'=>str_repeat('a',64), 'model'=>'qwen4-anytour']);
    $localStatusLedger->claim($compactKey, ['dialogue_key'=>str_repeat('a',64), 'step_key'=>$stepKey, 'model'=>'qwen35-9B']);
    $localStatusLedger->finish($stepKey, 'ready', $night+10, 600, $detail['proposal']);
    $localStatusLedger->finish($compactKey, 'ready', $night+120, 700, $compactRead['proposal'],
        inferenceMetrics: ['request_ms'=>610, 'completion_tokens'=>122, 'generation_tokens_per_second'=>9.25]);
    file_put_contents($localStatusDirectory.'/cron.log', ManagerQwenShadowLedger::json([
        'observed_at'=>$night+120, 'state'=>'invalid_response', 'model'=>'qwen35-4B',
    ])."\n");
    $localStatus = (new AnyTourArchiveQwenReplayReader($localStatusDirectory))->status($night+240, $reviewKey);
    archiveReplayExpect($localStatus['ready_steps'] === 1 && count($localStatus['recent_ready']) === 2
        && $localStatus['models']['qwen35-9B']['ready_elapsed_ms_p90'] === 700
        && $localStatus['models']['qwen35-4B']['recorded_terminal_ticks']['invalid_response'] === 1
        && $localStatus['models']['qwen35-4B']['ready_elapsed_ms_p50'] === null
        && $localStatus['ready_steps_all_local_models'] === 0
        && $localStatus['models']['qwen4-anytour']['generation_tokens_per_second']['samples'] === 0
        && $localStatus['models']['qwen35-9B']['generation_tokens_per_second'] === [
            'samples'=>1, 'p50'=>9.25, 'p90'=>9.25,
        ], 'partial step coverage and timing samples keep missing provider data explicit');

    $mediumKey = hash('sha256', "anytour-archive-replay-model-v1\n" . $stepKey . "\nqwen35-4B");
    $localStatusLedger->claim($mediumKey, ['dialogue_key'=>str_repeat('a',64), 'step_key'=>$stepKey, 'model'=>'qwen35-4B']);
    $localStatusLedger->finish($mediumKey, 'ready', $night+180, 800, $detail['proposal']);
    $fullStatus = (new AnyTourArchiveQwenReplayReader($localStatusDirectory))->status($night+240, $reviewKey);
    archiveReplayExpect($fullStatus['ready_steps'] === 1 && $fullStatus['ready_steps_all_local_models'] === 1,
        'complete coverage requires ready receipts from all three models on the same step');

    $trainingDirectory = $directory . '/training';
    mkdir($trainingDirectory, 0700);
    $trainingLedger = new ManagerQwenShadowLedger($trainingDirectory);
    $trainingPair = archiveReplayFixture(21, '81');
    $trainingPair['human_manager_reply'] = 'Анна, укажите город вылета. Контакт +7 (900) 000-00-00.';
    $trainingStep = hash('sha256', "anytour-archive-qwen-replay-v1\n" . str_repeat('a',64) . "\n81");
    $context = ManagerQwenShadowLedger::json([
        'reference_time'=>'2024-07-12T10:00:00Z', 'history_incomplete'=>false, 'messages'=>[
            ['role'=>'tourist', 'created_at'=>'2024-07-12T10:00:00Z', 'text'=>'Нужен тур в Бодрум на двоих.'],
        ],
    ]);
    $instruction = hash('sha256', 'fixture instruction');
    foreach (AnyTourArchiveQwenReplay::localCaseKeys($trainingStep) as $model=>$key) {
        $wire = ManagerQwenShadowLedger::json(['model'=>$model, 'messages'=>[
            ['role'=>'system', 'content'=>'fixture instruction'], ['role'=>'user', 'content'=>$context],
        ]]);
        $trainingLedger->claim($key, ['source_id'=>21, 'source_revision'=>$trainingPair['source_revision'],
            'dialogue_key'=>str_repeat('a', 64), 'step_key'=>$trainingStep, 'model'=>$model,
            'instruction_sha256'=>$instruction, 'input_sha256'=>hash('sha256', $wire)]);
        $trainingLedger->finish($key, 'ready', $night, 500, ['next_action'=>'clarify',
            'draft'=>'Из какого города вылет?', 'rationale'=>'Missing departure city.', 'archive_model_input'=>$wire]);
    }
    $trainingReview = ['step_key'=>$trainingStep, 'source_revision'=>$trainingPair['source_revision'],
        'input_sha256'=>$trainingLedger->claimMetadata($trainingStep)['input_sha256'],
        'review_evidence_sha256'=>hash('sha256', 'fixture approved independent review'),
        'corrected_answer'=>'Из какого города вам удобно вылететь?',
        'scores'=>array_fill_keys(AnyTourArchiveQwenReplay::MODELS,
            array_fill_keys(['conditions','grounding','helpfulness','next_step','sendable'], 1)),
    ];
    $loadTraining = static fn(int $id, callable $scope): ?array =>
        $id === 21 && $scope(str_repeat('a', 64)) ? $trainingPair : null;
    $referencePath = $trainingDirectory . '/' . $trainingStep . '.reference.json';
    try {
        AnyTourArchiveTrainingReference::save($trainingDirectory, $trainingReview, $loadTraining,
            static fn(string $peer): bool => false, $night+1);
        throw new LogicException('held-out group was admitted for training');
    } catch (RuntimeException $error) {
        archiveReplayExpect($error->getMessage() === 'training_reference_source_unavailable'
            && !file_exists($referencePath), 'out-of-scope step remains absent');
    }
    $reads = 0;
    $changingPair = static function(int $id, callable $scope) use ($loadTraining, &$reads): ?array {
        $pair = $loadTraining($id, $scope);
        if ($pair !== null && ++$reads > 1) $pair['human_manager_reply'] = 'Поездка перенесена.';
        return $pair;
    };
    try {
        AnyTourArchiveTrainingReference::save($trainingDirectory, $trainingReview, $changingPair, $allows, $night+1);
        throw new LogicException('changing manager reference was admitted for training');
    } catch (RuntimeException $error) {
        archiveReplayExpect($error->getMessage() === 'training_reference_source_changed'
            && !file_exists($referencePath), 'recheck the later reply before writing');
    }
    archiveReplayExpect(AnyTourArchiveTrainingReference::save(
        $trainingDirectory, $trainingReview, $loadTraining, $allows, $night+1
    ) === 'saved', 'save a complete reviewed step');
    archiveReplayExpect(AnyTourArchiveTrainingReference::save(
        $trainingDirectory, $trainingReview, $loadTraining, $allows, $night+1
    ) === 'already_saved', 'identical reviewed step is idempotent');
    $referenceRow = ManagerQwenShadowLedger::read($referencePath, 65536);
    archiveReplayExpect(count($referenceRow['model_answers']) === 3
        && count($referenceRow['context']['messages']) === 1
        && !str_contains($referenceRow['manager_reply'], 'Анна')
        && !str_contains($referenceRow['manager_reply'], '900')
        && !isset($referenceRow['source_id'])
        && $referenceRow['corrected_answer'] === $trainingReview['corrected_answer'],
        'private reference separates the redacted prefix, candidates, manager and corrected answer');
    $trainingReview['corrected_answer'] = 'Уточните даты поездки.';
    try {
        AnyTourArchiveTrainingReference::save($trainingDirectory, $trainingReview, $loadTraining, $allows, $night+1);
        throw new LogicException('different review overwrote a saved reference');
    } catch (RuntimeException $error) {
        archiveReplayExpect($error->getMessage() === 'ledger_reference_conflict'
            && ManagerQwenShadowLedger::read($referencePath, 65536) === $referenceRow,
            'conflicting review leaves the existing reference intact');
    }

    // Exercise the real entry point with a configuration file that loads no PHP classes.
    $cliRoot = $directory . '/www/app';
    $cliLedger = $directory . '/private/anytour-archive-qwen-replay';
    mkdir($cliRoot . '/tools', 0700, true);
    mkdir($cliRoot . '/services', 0700);
    mkdir($cliLedger, 0700, true);
    $repo = dirname(__DIR__, 2);
    copy($repo . '/tools/anytour_archive_qwen_replay.php', $cliRoot . '/tools/anytour_archive_qwen_replay.php');
    file_put_contents($cliRoot . '/config.php', "<?php\n");
    file_put_contents($cliRoot . '/services/AnyTourArchiveQwenReplay.php',
        '<?php require ' . var_export($repo . '/services/AnyTourArchiveQwenReplay.php', true) . ';');
    file_put_contents($cliRoot . '/services/ManagerQwenSshTransport.php', <<<'PHP'
<?php
final class ManagerQwenSshTransport {
    public static function fromFiles(string $key, string $hosts): self { return new self(); }
    public function __invoke(): never { throw new RuntimeException('Unexpected fixture inference'); }
}
PHP);
    file_put_contents($cliRoot . '/services/ProjectAccessService.php', <<<'PHP'
<?php
final class ProjectConfig { public static function projectId(): string { return 'anytour'; } }
final class ProjectAccessService { public static function initializeReadOnly(): void {} }
final class ConversationDb { public static function connection(): object { return new stdClass(); } }
PHP);
    file_put_contents($cliRoot . '/services/VirtualReplySampling.php', <<<'PHP'
<?php
final class VirtualReplySampling {
    public function __construct(object $db, callable $clock) {}
    public function available(): bool { return true; }
}
PHP);
    file_put_contents($cliRoot . '/services/VirtualReplySourceReader.php', <<<'PHP'
<?php
final class VirtualReplySourceReader {
    public function __construct(object $db) {}
    public function scan(string $source, int $after, int $limit): array {
        if (is_file(__DIR__ . '/fail')) throw new RuntimeException('PRIVATE FIXTURE EXCEPTION');
        if ([$source, $after, $limit] !== ['telegram_archive', 0, 1]) throw new LogicException('Unbounded scan');
        return ['source_ids'=>[1]];
    }
}
PHP);
    $preflightCommand = escapeshellarg(PHP_BINARY) . ' '
        . escapeshellarg($cliRoot . '/tools/anytour_archive_qwen_replay.php') . ' --preflight 2>/dev/null';
    $preflightOutput = [];
    exec($preflightCommand, $preflightOutput, $exit);
    archiveReplayExpect($exit === 0 && json_decode(implode("\n", $preflightOutput), true) === [
        'state'=>'preflight_ok', 'comparison_enabled'=>false, 'scanned'=>1,
    ], 'cron CLI must load project services and run a bounded read-only preflight');
    archiveReplayExpect(iterator_count(new FilesystemIterator($cliLedger)) === 0, 'preflight does not create claims');
    touch($cliRoot . '/services/fail');
    $preflightOutput = [];
    exec($preflightCommand, $preflightOutput, $exit);
    $failure = json_decode(implode("\n", $preflightOutput), true);
    archiveReplayExpect($exit === 1 && ($failure['state'] ?? null) === 'tick_failed'
        && ($failure['stage'] ?? null) === 'source_scan'
        && !str_contains(implode("\n", $preflightOutput), 'PRIVATE'), 'preflight failure stage and redaction');

    file_put_contents($localStatusDirectory . '/cron.log',
        ManagerQwenShadowLedger::json(['observed_at'=>$night+120, 'state'=>'tick_failed', 'stage'=>'project']) . "\n"
        . ManagerQwenShadowLedger::json(['observed_at'=>$night+240, 'state'=>'tick_failed', 'stage'=>'private']) . "\n",
        FILE_APPEND);
    $status = (new AnyTourArchiveQwenReplayReader($localStatusDirectory))->status($night+240, $reviewKey);
    archiveReplayExpect($status['tick_states']['tick_failed'] === 2
        && $status['tick_failures_by_stage']['project'] === 1
        && $status['tick_failures_by_stage']['unclassified'] === 1
        && !isset($status['tick_failures_by_stage']['private']), 'only fixed failure stages appear in status');

    echo "ANYTOUR_ARCHIVE_QWEN_REPLAY_REGRESSION_OK\n";
} finally {
    archiveReplayRemove($directory);
    umask($archiveReplayOldUmask);
}
