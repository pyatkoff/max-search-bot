<?php

declare(strict_types=1);

require_once __DIR__ . '/ManagerQwenShadowService.php';

/** Read-only archive replay using the private local-model bridge and a dedicated ledger. */
final class AnyTourArchiveQwenReplay
{
    public const MODELS = ['qwen4-anytour', 'qwen35-4B', 'qwen35-9B'];
    private const MODEL = self::MODELS[0];
    private const SOURCE = 'telegram_archive';
    private const SCAN_LIMIT = 24;
    private const SCAN_BUDGET_NS = 8_000_000_000;
    private const MAX_PAYLOAD_BYTES = 10000;
    private const PRIVATE_TEXT = '~(?:паспорт\pL*|снилс|реквизит\pL*|квитанц\pL*|код\s+(?:подтверждения|из\s+смс)|серия\s+и\s+номер|дата\s+рождения|номер\s+карты|(?<!\d)(?:\d[ -]?){12,19}(?!\d))~iu';
    private const HISTORICAL_CONTEXT = <<<'PROMPT'
Срез заканчивается репликой туриста. История может быть неполной, а ссылки и вложения не прочитаны. Не цитируй персональные сведения. В одном сообщении задай один или два самых важных для следующего действия вопроса. Не ограничивай звёздность, питание или другие фильтры без просьбы туриста или подтверждённого ограничения.
PROMPT;

    private static function instruction(): string
    {
        return ManagerQwenShadowService::systemInstruction() . "\n\n" . self::HISTORICAL_CONTEXT;
    }

    public static function nightWindow(int $now): bool
    {
        $hour = (int)gmdate('G', $now);
        return $hour < 3 || $hour >= 22;
    }

    public static function comparisonEnabled(string $ledgerDirectory): bool
    {
        $path = $ledgerDirectory . '/local-comparison.json';
        if (!ManagerQwenShadowLedger::present($path)) return false;
        $config = ManagerQwenShadowLedger::read($path, 128);
        if (array_keys($config) !== ['enabled'] || !is_bool($config['enabled'])) {
            throw new RuntimeException('archive_comparison_config_invalid');
        }
        return $config['enabled'];
    }

    public static function tick(ManagerQwenShadowLedger $ledger, callable $scan, callable $snapshot,
        callable $allowsReplay, callable $request, int $now, bool $compareLocal = false): array
    {
        if (!self::nightWindow($now)) return ['state'=>'outside_window'];
        $lock = $ledger->lock();
        if ($lock === false) return ['state'=>'busy'];
        try {
            $contract = hash('sha256', self::instruction());
            $progress = $ledger->progress($contract);
            $recovery = $ledger->recover($progress['last_key'], $now) ? ['recovered_unknown'=>true] : [];
            $slot = intdiv($now, 120);
            if ($progress['minute'] >= $slot) return ['state'=>'slot_consumed'] + $recovery;
            $ledger->prune($now);

            // The whole 22:00–03:00 UTC window uses one scan cycle. A new
            // cycle only starts after exhausting the last one.
            $night = intdiv($now + 7200, 86400);
            $after = $progress['after']['source_id'] ?? 0;
            $exhausted = $progress['after']['exhausted_night'] ?? null;
            if ($exhausted === $night) return ['state'=>'archive_caught_up'] + $recovery;
            if ($exhausted !== null) $after = 0;
            $progress = ['minute'=>$slot, 'last_key'=>null, 'contract'=>$contract, 'after'=>['source_id'=>$after]];
            $started = hrtime(true);
            $page = $scan($after, self::SCAN_LIMIT);
            $scanned = 0;
            foreach ($page['source_ids'] as $id) {
                if (hrtime(true) - $started > self::SCAN_BUDGET_NS) break;
                if (!is_int($id) || $id <= $progress['after']['source_id']) {
                    throw new RuntimeException('archive_scan_order_invalid');
                }
                $scanned++;
                $source = $snapshot($id);
                $identity = self::identity($source, $id);
                if ($identity !== null) {
                    [$peer, $step, $revision] = $identity;
                    $key = self::caseKey($peer, $step);
                    $models = $compareLocal ? self::MODELS : [self::MODEL];
                    $pending = [];
                    foreach ($models as $model) {
                        $modelKey = self::modelKey($key, $model);
                        if (!$ledger->seen($modelKey)) $pending[$modelKey] = $model;
                    }
                    if ($pending && $allowsReplay($peer)) {
                        $payload = self::payload($source);
                        $attemptKey = array_key_first($pending);
                        $model = $pending[$attemptKey];
                        if ($payload !== null && ($model === self::MODEL
                                || self::matchesBaseline($ledger, $key, $id, $revision, $payload))) {
                            if ($model !== self::MODEL) {
                                $requestBody = json_decode($payload, true, 12, JSON_THROW_ON_ERROR);
                                $requestBody['model'] = $model;
                                $payload = ManagerQwenShadowLedger::json($requestBody);
                            }
                            $claim = ['source_id'=>$id, 'source_revision'=>$revision, 'dialogue_key'=>$peer,
                                'step_key'=>$key, 'claimed_at'=>$now, 'model'=>$model, 'instruction_sha256'=>$contract,
                                'input_sha256'=>hash('sha256', $payload)];
                            return self::attempt($ledger, $progress, $snapshot, $allowsReplay,
                                $request, $payload, $attemptKey, $claim, $scanned, count($pending) === 1, $compareLocal)
                                + $recovery;
                        }
                    }
                }
                $progress['after']['source_id'] = $id;
            }
            if ($scanned === count($page['source_ids']) && !$page['has_more']) {
                $progress['after']['exhausted_night'] = $night;
            }
            $ledger->writeProgress($progress);
            return ['state'=>'no_candidate', 'scanned'=>$scanned] + $recovery;
        } finally {
            fclose($lock);
        }
    }

    /** Recheck a retained result against the current source, not a stored permission decision. */
    public static function caseSourceMatches(string $key, array $claim, ?array $source, callable $allowsReplay): bool
    {
        $id = $claim['source_id'] ?? null;
        if (!is_int($id) || $id < 1) return false;
        $identity = self::identity($source, $id);
        if ($identity === null) return false;
        [$peer, $step, $revision] = $identity;
        $model = $claim['model'] ?? null;
        $stepKey = self::caseKey($peer, $step);
        return in_array($model, self::MODELS, true) && ($claim['dialogue_key'] ?? null) === $peer
            && ($claim['source_revision'] ?? null) === $revision && ($claim['step_key'] ?? $stepKey) === $stepKey
            && hash_equals(self::modelKey($stepKey, $model), $key) && $allowsReplay($peer);
    }

    private static function caseKey(string $peer, string $step): string
    {
        return hash('sha256', "anytour-archive-qwen-replay-v1\n" . $peer . "\n" . $step);
    }

    private static function modelKey(string $stepKey, string $model): string
    {
        if ($model === self::MODEL) return $stepKey; // Preserve existing Qwen4 claims and review links.
        return hash('sha256', "anytour-archive-replay-model-v1\n" . $stepKey . "\n" . $model);
    }

    public static function localCaseKeys(string $stepKey): array
    {
        return array_combine(self::MODELS,
            array_map(static fn(string $model): string => self::modelKey($stepKey, $model), self::MODELS));
    }

    private static function matchesBaseline(ManagerQwenShadowLedger $ledger, string $key, int $id,
        string $revision, string $payload): bool
    {
        $claim = $ledger->claimMetadata($key);
        return ($claim['source_id'] ?? null) === $id && ($claim['source_revision'] ?? null) === $revision
            && ($claim['model'] ?? null) === self::MODEL
            && ($claim['input_sha256'] ?? null) === hash('sha256', $payload);
    }

    private static function identity(?array $source, int $id): ?array
    {
        $sample = $source['sampling'] ?? [];
        $payload = $source['payload'] ?? [];
        $step = $payload['cutoff']['native_message_id'] ?? null;
        $peer = $sample['identity_keys'][0] ?? null;
        $revision = $source['source_revision'] ?? null;
        if (($source['project_key'] ?? null) !== 'anytour' || ($source['source_kind'] ?? null) !== self::SOURCE
            || ($source['source_id'] ?? null) !== $id || ($source['mode'] ?? null) !== 'historical_replay'
            || ($payload['revised_question'] ?? null) !== false || ($sample['identity_complete'] ?? null) !== true
            || ($sample['kind'] ?? null) !== 'substantive' || !ManagerQwenShadowLedger::digest($peer)
            || !ManagerQwenShadowLedger::digest($revision) || !is_string($step)
            || preg_match('/\A[1-9][0-9]{0,18}\z/D', $step) !== 1) {
            return null;
        }
        return [$peer, $step, $revision];
    }

    private static function payload(array $source): ?string
    {
        $context = $source['payload'];
        $messages = $context['messages'];
        $focal = end($messages);
        if (($focal['id'] ?? null) !== $source['source_id'] || ($focal['sender_type'] ?? null) !== 'tourist'
            || ($focal['source_text_unavailable'] ?? true) || !empty($focal['text_truncated'])
            || self::containsPrivateText($focal['text'])) return null;

        $history = [];
        foreach ($messages as $row) {
            $text = self::containsPrivateText($row['text']) ? '[чувствительные сведения скрыты]' : $row['text'];
            $text = preg_replace(
                '/(?:меня\s+зовут|мо[её]\s+имя)\s+[\pL\pM-]+|(?<=\A)[А-ЯЁ][а-яё-]{2,20}(?=,\s)/u',
                '[имя скрыто]',
                $text
            ) ?? '[текст скрыт]';
            $history[] = ['role'=>$row['sender_type'], 'text'=>$text, 'created_at'=>$row['created_at'],
                'media_unread'=>$row['media_unread'], 'links_redacted'=>$row['links_redacted'],
                'text_unavailable'=>$row['source_text_unavailable']];
        }

        $incomplete = $context['history_incomplete'];
        do {
            $user = ManagerQwenShadowLedger::json(['reference_time'=>$source['reference_time'],
                'history_incomplete'=>$incomplete, 'messages'=>$history]);
            $payload = ManagerQwenShadowLedger::json([
                'model'=>self::MODEL, 'stream'=>false, 'temperature'=>0, 'max_tokens'=>420,
                'response_format'=>['type'=>'json_object'],
                'chat_template_kwargs'=>['enable_thinking'=>false],
                'messages'=>[
                    ['role'=>'system', 'content'=>self::instruction()],
                    ['role'=>'user', 'content'=>$user],
                ],
            ]);
            if (strlen($payload) <= self::MAX_PAYLOAD_BYTES) return $payload;
            array_shift($history);
            $incomplete = true;
        } while ($history);
        return null;
    }

    private static function attempt(ManagerQwenShadowLedger $ledger, array $progress, callable $snapshot,
        callable $allowsReplay, callable $request, string $payload, string $key, array $claim,
        int $scanned, bool $advanceCursor, bool $compareLocal): array
    {
        ['source_id'=>$id, 'dialogue_key'=>$peer, 'source_revision'=>$revision, 'model'=>$model] = $claim;
        $progress['last_key'] = $key;
        $ledger->writeProgress($progress);
        // Keep the cursor behind this ID until the claim is durable.
        $ledger->claim($key, $claim);
        // Unclaimed models revisit the same row on later ticks. A claimed call is never repeated.
        if ($advanceCursor) {
            $progress['after']['source_id'] = $id;
            $ledger->writeProgress($progress);
        }

        $proposal = null;
        $inferenceMetrics = [];
        $state = 'source_changed';
        $started = hrtime(true);
        if (self::stillAllowed($snapshot, $allowsReplay, $id, $peer, $revision)) {
            $startedRequest = hrtime(true);
            $raw = $request($payload);
            $inferenceMetrics['request_ms'] = (int)((hrtime(true) - $startedRequest) / 1_000_000);
            if (self::stillAllowed($snapshot, $allowsReplay, $id, $peer, $revision)) {
                $proposal = is_string($raw) ? ManagerQwenShadowService::proposal($raw, $model) : null;
                if ($proposal !== null && (self::containsPrivateText($proposal['draft'] ?? '')
                        || self::containsPrivateText($proposal['rationale']))) {
                    $proposal = null;
                }
                $state = $proposal !== null ? 'ready' : ($raw === null ? 'unknown' : 'invalid_response');
            }
        }
        // For later review keep exactly the admitted input, even if the prompt changes.
        if ($proposal !== null) $proposal['archive_model_input'] = $payload;
        $elapsedMs = (int)((hrtime(true) - $started) / 1_000_000);
        if ($proposal !== null) $inferenceMetrics += self::providerMetrics($raw);
        $ledger->finish($key, $state, time(), $elapsedMs, $proposal, inferenceMetrics: $inferenceMetrics);
        $result = ['state'=>$state, 'scanned'=>$scanned];
        if ($compareLocal) $result['model'] = $model;
        return $result;
    }

    /** Read only numeric fields from a validated, non-streaming provider response. */
    private static function providerMetrics(string $raw): array
    {
        $response = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        $metrics = [];
        $completion = $response['usage']['completion_tokens'] ?? null;
        if (is_int($completion) && $completion > 0) $metrics['completion_tokens'] = $completion;
        $rate = $response['timings']['predicted_per_second'] ?? null;
        if ((is_int($rate) || is_float($rate)) && is_finite($rate) && $rate > 0) {
            $metrics['generation_tokens_per_second'] = round($rate, 3);
        }
        return $metrics;
    }

    private static function stillAllowed(callable $snapshot, callable $allowsReplay, int $id, string $peer, string $revision): bool
    {
        $identity = self::identity($snapshot($id), $id);
        return $identity !== null && $identity[0] === $peer && hash_equals($revision, $identity[2]) && $allowsReplay($peer);
    }

    private static function containsPrivateText(string $text): bool
    {
        return preg_match(self::PRIVATE_TEXT, $text) !== 0;
    }
}
