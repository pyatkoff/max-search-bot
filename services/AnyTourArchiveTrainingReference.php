<?php

declare(strict_types=1);

require_once __DIR__ . '/AnyTourArchiveQwenReplayReader.php';
require_once __DIR__ . '/ManagerExternalBenchmarkTextRedactor.php';

/** Save one owner-reviewed training example using existing private replay receipts. */
final class AnyTourArchiveTrainingReference
{
    private const CRITERIA = ['conditions', 'grounding', 'helpfulness', 'next_step', 'sendable'];

    public static function save(string $directory, array $review, callable $loadPair,
        callable $allowsTrainingPeer, int $now): string
    {
        $step = $review['step_key'] ?? null;
        $revision = $review['source_revision'] ?? null;
        $inputHash = $review['input_sha256'] ?? null;
        $evidence = $review['review_evidence_sha256'] ?? null;
        $corrected = $review['corrected_answer'] ?? null;
        if (!ManagerQwenShadowLedger::digest($step) || !ManagerQwenShadowLedger::digest($revision)
            || !ManagerQwenShadowLedger::digest($inputHash) || !ManagerQwenShadowLedger::digest($evidence)
            || !is_string($corrected) || strlen($corrected) > 4000 || self::text($corrected) !== $corrected
            || !ManagerQwenShadowLedger::privateDirectory($directory)) {
            throw new RuntimeException('training_reference_invalid');
        }
        $scores = self::scores($review['scores'] ?? null);
        $ledger = new ManagerQwenShadowLedger($directory);
        $lock = $ledger->lock();
        if ($lock === false) throw new RuntimeException('training_reference_busy');
        try {
            $baseline = $ledger->claimMetadata($step);
            $sourceId = $baseline['source_id'] ?? null;
            if (!is_int($sourceId) || $sourceId < 1 || ($baseline['source_revision'] ?? null) !== $revision
                || ($baseline['input_sha256'] ?? null) !== $inputHash
                || !ManagerQwenShadowLedger::digest($baseline['instruction_sha256'] ?? null)) {
                throw new RuntimeException('training_reference_stale');
            }
            $pair = $loadPair($sourceId, $allowsTrainingPeer);
            $manager = $pair['human_manager_reply'] ?? null;
            if (!is_string($manager) || !AnyTourArchiveQwenReplay::caseSourceMatches(
                $step, $baseline, $pair, $allowsTrainingPeer
            )) throw new RuntimeException('training_reference_source_unavailable');

            $reader = new AnyTourArchiveQwenReplayReader($directory);
            $context = null;
            $answers = [];
            foreach (AnyTourArchiveQwenReplay::localCaseKeys($step) as $model => $key) {
                $case = $reader->readRetainedCase($key, $now, static function (string $caseKey, array $claim)
                    use ($baseline, $pair, $sourceId, $allowsTrainingPeer): bool {
                    return ($claim['source_id'] ?? null) === $sourceId
                        && ($claim['instruction_sha256'] ?? null) === $baseline['instruction_sha256']
                        && AnyTourArchiveQwenReplay::caseSourceMatches($caseKey, $claim, $pair, $allowsTrainingPeer);
                });
                if (($case['status'] ?? null) !== 'ready' || ($case['model'] ?? null) !== $model
                    || ($context !== null && $context !== $case['context'])) {
                    throw new RuntimeException('training_reference_unpaired');
                }
                $context = $case['context'];
                $draft = $case['proposal']['draft'];
                $answers[$model] = ['next_action'=>$case['proposal']['next_action'],
                    'draft'=>$draft === null ? null : self::text($draft)];
            }
            $record = ['schema'=>'archive-training-reference-v1', 'step_key'=>$step, 'source_revision'=>$revision,
                'instruction_sha256'=>$baseline['instruction_sha256'], 'input_sha256'=>$inputHash,
                'context'=>self::context($context), 'model_answers'=>$answers, 'manager_reply'=>self::text($manager),
                'scores'=>$scores, 'corrected_answer'=>$corrected, 'review_evidence_sha256'=>$evidence];
            if ($loadPair($sourceId, $allowsTrainingPeer) !== $pair) {
                throw new RuntimeException('training_reference_source_changed');
            }
            return $ledger->saveArchiveTrainingReference($step, $record);
        } finally {
            fclose($lock);
        }
    }

    private static function scores(mixed $scores): array
    {
        if (!is_array($scores) || count($scores) !== count(AnyTourArchiveQwenReplay::MODELS)) {
            throw new RuntimeException('training_reference_scores_invalid');
        }
        $normalized = [];
        foreach (AnyTourArchiveQwenReplay::MODELS as $model) {
            $row = $scores[$model] ?? null;
            if (!is_array($row) || count($row) !== count(self::CRITERIA)) {
                throw new RuntimeException('training_reference_scores_invalid');
            }
            foreach (self::CRITERIA as $criterion) {
                $value = $row[$criterion] ?? null;
                if ($value !== 0 && $value !== 1) throw new RuntimeException('training_reference_scores_invalid');
                $normalized[$model][$criterion] = $value;
            }
        }
        return $normalized;
    }

    private static function text(string $text): string
    {
        $value = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($text);
        if ($value === null || trim($value) === '' || preg_match(
            '~\[(?:ссылка на подборку не прочитана|(?:цена|стоимость|сумма) (?:скрыта|не прочитана))\]~iu', $value
        ) !== 0) throw new RuntimeException('training_reference_unresolved_text');
        return $value;
    }

    private static function context(array $input): array
    {
        $messages = [];
        foreach ($input['messages'] as $message) {
            if (!in_array($message['role'] ?? null, ['tourist', 'manager', 'bot', 'unknown'], true)
                || !is_string($message['text'] ?? null)
                || !is_string($message['created_at'] ?? null)) {
                throw new RuntimeException('training_reference_context_invalid');
            }
            $messages[] = ['role'=>$message['role'], 'text'=>self::text($message['text']),
                'created_on'=>substr($message['created_at'], 0, 10),
                'media_unread'=>($message['media_unread'] ?? false) === true,
                'links_redacted'=>($message['links_redacted'] ?? false) === true,
                'text_unavailable'=>($message['text_unavailable'] ?? false) === true];
        }
        $referenceTime = $input['reference_time'] ?? null;
        if (!is_string($referenceTime) || !is_bool($input['history_incomplete'] ?? null)) {
            throw new RuntimeException('training_reference_context_invalid');
        }
        return ['reference_date'=>substr($referenceTime, 0, 10),
            'history_incomplete'=>$input['history_incomplete'], 'messages'=>$messages];
    }
}
