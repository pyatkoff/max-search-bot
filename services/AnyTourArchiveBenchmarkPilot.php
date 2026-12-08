<?php

declare(strict_types=1);

require_once __DIR__ . '/ManagerExternalBenchmarkTextRedactor.php';
require_once __DIR__ . '/ManagerQwenShadowService.php';

final class AnyTourArchiveBenchmarkPilot
{
    private const SOURCE = 'telegram_archive';
    private const PAGE = 32;
    private const ROW_LIMIT = 2400;
    private const TIME_LIMIT_NS = 30_000_000_000;
    public const INELIGIBLE_REASONS = [
        'ineligible_snapshot', 'ineligible_missing_or_deleted', 'ineligible_not_customer_text',
        'ineligible_timestamp', 'ineligible_permission', 'ineligible_source', 'ineligible_live_source',
        'ineligible_identity', 'ineligible_revised_question', 'ineligible_focal_text',
    ];
    public const NO_PAIR_REASONS = [
        'no_pair_no_outbound', 'no_pair_bot_reply', 'no_pair_non_text', 'no_pair_unverified_sender',
        'no_pair_unverified_customer', 'no_pair_sampling_permission', 'no_pair_reply_permission',
        'no_pair_unavailable', 'no_pair_timestamp', 'no_pair_reply_window', 'no_pair_revised_reply',
        'no_pair_scan_limit', 'no_pair_unspecified',
    ];
    public const CATEGORIES = ['initial_request', 'changed_requirements', 'details', 'incomplete', 'no_contact'];

    public static function evalPeer(string $peer, string $secret): bool
    {
        if (strlen($secret) !== 32) throw new InvalidArgumentException('benchmark_secret_invalid');
        $digest = hash_hmac('sha256', "anytour.archive.benchmark.split.v1\n" . $peer, $secret);
        return hexdec(substr($digest, 0, 2)) < 51;
    }

    /** Source positions and the withheld comparison answer never enter model messages. */
    public static function collect(callable $scan, callable $read, string $secret, int $target, int $after = 0,
        array $cases = [], ?callable $clock = null
    ): array
    {
        if ($target < 20 || $target > 50 || $target % count(self::CATEGORIES) !== 0 || $after < 0) {
            throw new InvalidArgumentException('benchmark_pilot_limits');
        }
        $quota = intdiv($target, count(self::CATEGORIES));
        $counts = array_fill_keys(self::CATEGORIES, 0);
        $totals = $counts;
        $seen = [];
        $fallback = 0;
        $unresolved = 0;
        foreach ($cases as $entry) {
            $totals[$entry['category']]++;
            $fallback += (int)$entry['fallback'];
            if ($entry['peer'] === null) {
                $unresolved++;
            } else {
                $seen[$entry['peer']] = true;
            }
        }
        $recovering = $unresolved > 0;
        $addedFallback = 0;
        $rejected = array_fill_keys(['ineligible', 'future_train', 'no_pair', 'duplicate_peer', 'uncategorized',
            'redaction', 'quota_full', 'source_changed', 'legacy_lookup', 'greeting_only_reply'], 0);
        $rejectionDetails = array_fill_keys([...self::INELIGIBLE_REASONS, ...self::NO_PAIR_REASONS], 0);
        $rows = [];
        $scanned = 0;
        $clock ??= static fn(): int => hrtime(true);
        $started = $clock();
        $stop = count($cases) === $target && !$recovering ? 'quota_reached' : 'source_exhausted';
        $hasMore = $stop !== 'quota_reached';
        while ($hasMore) {
            if ($clock() - $started >= self::TIME_LIMIT_NS || $scanned >= self::ROW_LIMIT) {
                $stop = 'scan_budget';
                break;
            }
            $page = $scan($after, self::PAGE);
            $hasMore = $page['source_ids'] && $page['has_more'];
            foreach ($page['source_ids'] as $id) {
                if ($clock() - $started >= self::TIME_LIMIT_NS || $scanned >= self::ROW_LIMIT) {
                    $stop = 'scan_budget';
                    break 2;
                }
                if (!is_int($id) || $id <= $after) throw new RuntimeException('benchmark_scan_order');
                $after = $id;
                $scanned++;
                $source = $read($id);
                $identity = self::identity($source, $id);
                if (is_string($identity)) {
                    $rejected['ineligible']++;
                    $rejectionDetails[$identity]++;
                    continue;
                }
                [$peer, $step] = $identity;
                if (!self::evalPeer($peer, $secret)) {
                    $rejected['future_train']++;
                    continue;
                }
                $caseId = self::caseId($peer, $step, $secret);
                if ($recovering) {
                    if (isset($cases[$caseId]) && $cases[$caseId]['peer'] === null) {
                        if (isset($seen[$peer]) || $source !== $read($id)) {
                            throw new RuntimeException('benchmark_legacy_identity_conflict');
                        }
                        $cases[$caseId]['peer'] = $peer;
                        $seen[$peer] = true;
                        $unresolved--;
                    }
                    $rejected['legacy_lookup']++;
                    if ($unresolved === 0) {
                        $stop = 'legacy_reconciled';
                        break 2;
                    }
                    continue;
                }
                if (isset($seen[$peer]) || isset($cases[$caseId])) {
                    $rejected['duplicate_peer']++;
                    continue;
                }
                $answer = $source['human_manager_reply'] ?? null;
                if (!is_string($answer)) {
                    $rejected['no_pair']++;
                    $reason = $source['benchmark_pair_reason'] ?? null;
                    $rejectionDetails[in_array($reason, self::NO_PAIR_REASONS, true) ? $reason : 'no_pair_unspecified']++;
                    continue;
                }
                if (self::greetingOnly($answer)) {
                    $rejected['greeting_only_reply']++;
                    continue;
                }
                $classified = self::category($source);
                $category = $classified ?? 'details';
                if ($totals[$category] >= $quota) {
                    $rejected['quota_full']++;
                    continue;
                }
                try {
                    $row = self::project($source, $category, $caseId);
                } catch (InvalidArgumentException $invalidText) {
                    $row = null;
                }
                if ($row === null) {
                    $rejected['redaction']++;
                    continue;
                }
                if ($source !== $read($id)) {
                    $rejected['source_changed']++;
                    continue;
                }
                $seen[$peer] = true;
                $rows[] = $row;
                $counts[$category]++;
                $totals[$category]++;
                $cases[$caseId] = ['category' => $category, 'peer' => $peer, 'fallback' => $classified === null];
                $addedFallback += (int)($classified === null);
                if (count($cases) === $target) {
                    $stop = 'quota_reached';
                    break 2;
                }
            }
        }
        if ($recovering && $stop === 'source_exhausted') {
            throw new RuntimeException('benchmark_legacy_identity_unresolved');
        }
        return [
            'rows' => $rows,
            'after' => $after,
            'cases' => $cases,
            'summary' => [
                'target' => $target, 'per_category_quota' => $quota, 'scanned' => $scanned,
                'accepted' => count($rows), 'categories' => $counts, 'rejected' => $rejected,
                'rejection_details' => $rejectionDetails, 'stop' => $stop,
                'details_fallback' => $addedFallback,
                'total_details_fallback' => $fallback + $addedFallback,
                'total_categories' => $totals,
                'total_accepted' => count($cases),
                'elapsed_ms' => intdiv($clock() - $started, 1_000_000),
            ],
        ];
    }

    private static function identity(?array $source, int $id): array|string
    {
        if ($source === null) return 'ineligible_snapshot';
        $reason = $source['benchmark_ineligible_reason'] ?? null;
        if (in_array($reason, self::INELIGIBLE_REASONS, true)) return $reason;
        if (($source['project_key'] ?? null) !== 'anytour' || ($source['source_kind'] ?? null) !== self::SOURCE
            || ($source['source_id'] ?? null) !== $id) return 'ineligible_source';
        if (($source['mode'] ?? null) !== 'historical_replay') return 'ineligible_live_source';

        $payload = $source['payload'] ?? [];
        $sampling = $source['sampling'] ?? [];
        $peer = $sampling['identity_keys'][0] ?? null;
        $step = $payload['cutoff']['native_message_id'] ?? null;
        if (($sampling['identity_complete'] ?? null) !== true
            || !is_string($peer) || preg_match('/\A[a-f0-9]{64}\z/D', $peer) !== 1
            || !is_string($step) || preg_match('/\A[1-9][0-9]{0,18}\z/D', $step) !== 1) return 'ineligible_identity';
        if (($payload['revised_question'] ?? null) !== false) return 'ineligible_revised_question';
        $messages = $payload['messages'] ?? [];
        $focal = $messages ? $messages[array_key_last($messages)] : null;
        if (($focal['id'] ?? null) !== $id || ($focal['sender_type'] ?? null) !== 'tourist'
            || ($focal['source_text_unavailable'] ?? true) || !empty($focal['text_truncated'])
            || !is_string($focal['text'] ?? null)) return 'ineligible_focal_text';
        return [$peer, $step];
    }

    private static function greetingOnly(string $answer): bool
    {
        $bare = preg_replace(
            '~(?<![\p{L}\p{N}])(?:здравствуйте|здравствуй|доброго\s+(?:дня|утра|вечера)|добрый\s+(?:день|вечер)|'
            . 'доброе\s+утро|привет|приветствую(?:\s+вас)?|благодарю(?:\s+вас)?|спасибо|да|нет|угу|ага|ок(?:ей)?|'
            . 'hello|hi|hey|good\s+(?:morning|afternoon|evening)|ok(?:ay)?|merhaba)(?![\p{L}\p{N}])~iu',
            '',
            $answer
        );
        return $bare !== null && preg_match('~[\p{L}\p{N}]~u', $bare) === 0;
    }

    private static function category(array $source): ?string
    {
        $payload = $source['payload'];
        $focal = $payload['messages'][array_key_last($payload['messages'])];
        $text = $focal['text'];
        if ($source['sampling']['kind'] === 'social' || preg_match('/[\p{L}\p{N}]/u', $text) === 0) return 'no_contact';
        if (preg_match('/\b(?:вместо|перенес\pL*|измен\pL*|поменя\pL*|другие\s+даты|новый\s+бюджет|с\s+нами\s+поед\pL*|теперь\s+(?:хотим|нужен|нужно))\b/iu', $text) === 1) {
            return 'changed_requirements';
        }
        if ($payload['history_incomplete'] || $focal['media_unread'] || $focal['links_redacted']) return 'incomplete';
        if (preg_match('/(?:\?|\b(?:уточните|подскажите|сколько|входит|доплат\pL*|питание|трансфер)\b)/iu', $text) === 1) {
            return 'details';
        }
        if (preg_match('/\b(?:тур\pL*|подбер\pL*|подбор\pL*|отдохн\pL*|отпуск\pL*|пут[её]вк\pL*)\b/iu', $text) === 1) {
            return 'initial_request';
        }
        return null;
    }

    private static function caseId(string $peer, string $step, string $secret): string
    {
        return hash_hmac('sha256', "anytour.archive.benchmark.case.v1\n" . $peer . "\n" . $step, $secret);
    }

    private static function project(array $source, string $category, string $caseId): ?array
    {
        $payload = $source['payload'];
        $messages = [];
        $imagesOmitted = false;
        foreach ($payload['messages'] as $message) {
            if (!in_array($message['sender_type'], ['tourist', 'manager', 'bot', 'unknown'], true)) return null;
            $text = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($message['text']);
            if ($text === null) return null;
            $imagesOmitted = $imagesOmitted || $message['media_unread'];
            $messages[] = [
                'role' => $message['sender_type'], 'text' => $text,
                'created_on' => substr($message['created_at'], 0, 10),
                'media_unread' => $message['media_unread'], 'links_redacted' => $message['links_redacted'],
                'text_unavailable' => $message['source_text_unavailable'],
            ];
        }
        $reply = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($source['human_manager_reply']);
        if ($reply === null) return null;

        $facts = [];
        foreach (($payload['verified_company_facts'] ?? []) as $fact) {
            $text = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($fact['text']);
            if ($text === null) return null;
            $facts[] = $text;
        }
        $post = null;
        if (isset($payload['origin_post'])) {
            $title = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($payload['origin_post']['title']);
            $caption = ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($payload['origin_post']['caption']);
            if ($title === null || $caption === null) return null;
            $post = ['title' => $title, 'caption' => $caption, 'current_offer_verified' => false];
        }
        $input = [
            'reference_date' => substr($source['reference_time'], 0, 10),
            'history_incomplete' => $payload['history_incomplete'],
            'images_omitted' => $imagesOmitted,
            'messages' => $messages, 'origin_post' => $post, 'verified_company_facts' => $facts,
        ];
        return [
            'case_id' => $caseId,
            'category' => $category,
            'frozen_payload' => [
                ['role' => 'system', 'content' => ManagerQwenShadowService::systemInstruction()],
                ['role' => 'user', 'content' => ManagerQwenShadowLedger::json($input)],
            ],
            'human_manager_reply' => $reply,
        ];
    }
}
