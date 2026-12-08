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
    private const CATEGORIES = ['initial_request', 'changed_requirements', 'details', 'incomplete', 'no_contact'];

    public static function evalPeer(string $peer, string $secret): bool
    {
        if (strlen($secret) !== 32) throw new InvalidArgumentException('benchmark_secret_invalid');
        $digest = hash_hmac('sha256', "anytour.archive.benchmark.split.v1\n" . $peer, $secret);
        return hexdec(substr($digest, 0, 2)) < 51;
    }

    /** Source positions and the withheld comparison answer never enter model messages. */
    public static function collect(callable $scan, callable $read, string $secret, int $target, int $after = 0): array
    {
        if ($target < 20 || $target > 50 || $target % count(self::CATEGORIES) !== 0 || $after < 0) {
            throw new InvalidArgumentException('benchmark_pilot_limits');
        }
        $quota = intdiv($target, count(self::CATEGORIES));
        $counts = array_fill_keys(self::CATEGORIES, 0);
        $rejected = array_fill_keys(['ineligible', 'future_train', 'no_pair', 'duplicate_peer', 'uncategorized',
            'redaction', 'quota_full', 'source_changed'], 0);
        $rows = [];
        $seen = [];
        $scanned = 0;
        $started = hrtime(true);
        $stop = 'source_exhausted';
        do {
            $page = $scan($after, self::PAGE);
            foreach ($page['source_ids'] as $id) {
                if (hrtime(true) - $started >= self::TIME_LIMIT_NS || $scanned >= self::ROW_LIMIT) {
                    $stop = 'scan_budget';
                    break 2;
                }
                if (!is_int($id) || $id <= $after) throw new RuntimeException('benchmark_scan_order');
                $after = $id;
                $scanned++;
                $source = $read($id);
                $identity = self::identity($source, $id);
                if ($identity === null) {
                    $rejected['ineligible']++;
                    continue;
                }
                [$peer, $step] = $identity;
                if (!self::evalPeer($peer, $secret)) {
                    $rejected['future_train']++;
                    continue;
                }
                if (isset($seen[$peer])) {
                    $rejected['duplicate_peer']++;
                    continue;
                }
                if (!is_string($source['human_manager_reply'] ?? null)) {
                    $rejected['no_pair']++;
                    continue;
                }
                $category = self::category($source);
                if ($category === null) {
                    $rejected['uncategorized']++;
                    continue;
                }
                if ($counts[$category] >= $quota) {
                    $rejected['quota_full']++;
                    continue;
                }
                try {
                    $row = self::project($source, $category, $peer, $step, $secret);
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
                if (count($rows) === $target) {
                    $stop = 'quota_reached';
                    break 2;
                }
            }
        } while ($page['source_ids'] && $page['has_more']);
        return [
            'rows' => $rows,
            'summary' => [
                'target' => $target, 'per_category_quota' => $quota, 'scanned' => $scanned,
                'accepted' => count($rows), 'categories' => $counts, 'rejected' => $rejected, 'stop' => $stop,
                'elapsed_ms' => intdiv(hrtime(true) - $started, 1_000_000),
            ],
        ];
    }

    private static function identity(?array $source, int $id): ?array
    {
        $payload = $source['payload'] ?? [];
        $sampling = $source['sampling'] ?? [];
        $peer = $sampling['identity_keys'][0] ?? null;
        $step = $payload['cutoff']['native_message_id'] ?? null;
        $messages = $payload['messages'] ?? [];
        $focal = $messages ? $messages[array_key_last($messages)] : null;
        if (($source['project_key'] ?? null) !== 'anytour' || ($source['source_kind'] ?? null) !== self::SOURCE
            || ($source['source_id'] ?? null) !== $id || ($source['mode'] ?? null) !== 'historical_replay'
            || ($sampling['identity_complete'] ?? null) !== true || ($payload['revised_question'] ?? null) !== false
            || ($focal['id'] ?? null) !== $id || ($focal['sender_type'] ?? null) !== 'tourist'
            || ($focal['source_text_unavailable'] ?? true) || !empty($focal['text_truncated'])
            || !is_string($focal['text'] ?? null) || !is_string($peer) || preg_match('/\A[a-f0-9]{64}\z/D', $peer) !== 1
            || !is_string($step) || preg_match('/\A[1-9][0-9]{0,18}\z/D', $step) !== 1) return null;
        return [$peer, $step];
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

    private static function project(array $source, string $category, string $peer, string $step, string $secret): ?array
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
            'case_id' => hash_hmac('sha256', "anytour.archive.benchmark.case.v1\n" . $peer . "\n" . $step, $secret),
            'category' => $category,
            'frozen_payload' => [
                ['role' => 'system', 'content' => ManagerQwenShadowService::systemInstruction()],
                ['role' => 'user', 'content' => ManagerQwenShadowLedger::json($input)],
            ],
            'human_manager_reply' => $reply,
        ];
    }
}
