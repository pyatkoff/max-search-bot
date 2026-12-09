<?php
declare(strict_types=1);

/** A CLI-only scope from the authenticated v36 deployment input. */
final class AnyTourPublisherV36WavePlan
{
    public const OPERATION = 'hotel_publisher_v36_split';
    public const BUTTON = '✈️ Рассчитать на мои даты';
    public const PHOTO = 'photo';
    public const VIDEO = 'video_caption';
    public const BUTTON_ONLY = 'button_only';
    public const MAX_BYTES = 1000000;
    private const JOURNAL_ROOT = '/var/www/anytoour/data/channel-post-operations';

    private static ?string $digest = null;
    private static array $ready = [];

    public static function open(string $raw, string $digest): array
    {
        if (PHP_SAPI !== 'cli' || !self::hash($digest) || strlen($raw) > self::MAX_BYTES
            || !hash_equals($digest, hash('sha256', $raw))
            || (self::$digest !== null && !hash_equals(self::$digest, $digest))) {
            throw new RuntimeException('telegram_v36_unapproved_packet');
        }
        $plan = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($plan) || ($plan['schema'] ?? null) !== 1 || ($plan['operation'] ?? null) !== self::OPERATION
            || ($plan['map_version'] ?? null) !== 'v36' || !is_string($plan['application_sha'] ?? null)
            || !preg_match('/\A[a-f0-9]{40}\z/D', $plan['application_sha'])
            || !is_array($plan['rows'] ?? null) || !array_is_list($plan['rows'])
            || count($plan['rows']) < 50 || count($plan['rows']) > 100) {
            throw new RuntimeException('telegram_v36_invalid_packet');
        }

        $ready = $positions = $hotels = [];
        foreach ($plan['rows'] as $entry) {
            if (!is_array($entry) || !is_int($entry['position'] ?? null) || $entry['position'] < 1
                || isset($positions[$entry['position']]) || !self::mid($entry['target_message_id'] ?? null)
                || !in_array($entry['state'] ?? null, ['ready', 'held'], true)) {
                throw new RuntimeException('telegram_v36_invalid_row');
            }
            $positions[$entry['position']] = true;
            if ($entry['state'] === 'held') {
                if (!is_string($entry['reason'] ?? null) || !preg_match('/\A[a-z0-9_]{3,100}\z/D', $entry['reason'])) {
                    throw new RuntimeException('telegram_v36_invalid_row');
                }
                continue;
            }

            self::validateReady($entry);
            $mid = $entry['target_message_id'];
            $hotel = $entry['hotel_id'];
            if (isset($ready[$mid]) || isset($hotels[$hotel])) {
                throw new RuntimeException('telegram_v36_duplicate_approved_row');
            }
            $ready[$mid] = ['photo_from_current_source'=>self::method($entry) === self::PHOTO] + $entry;
            $hotels[$hotel] = true;
        }

        self::$digest = $digest;
        self::$ready = $ready;
        return $plan;
    }

    public static function method(array $row): string
    {
        return $row['edit_method'] ?? self::PHOTO;
    }

    private static function validateReady(array $row): void
    {
        $method = $row['edit_method'] ?? self::PHOTO;
        if (!in_array($method, [self::PHOTO, self::VIDEO, self::BUTTON_ONLY], true)
            || (array_key_exists('edit_method', $row) && $row['edit_method'] !== $method)) {
            throw new RuntimeException('telegram_v36_invalid_row');
        }
        $video = $method === self::VIDEO || array_key_exists('target_video_preimage_sha256', $row)
            || array_key_exists('target_video_duration', $row);
        if ($video && (!self::hash($row['target_video_preimage_sha256'] ?? null)
            || !is_int($row['target_video_duration'] ?? null) || $row['target_video_duration'] < 1
            || ($row['target_photo_marker_sha256'] ?? null) !== $row['target_video_preimage_sha256'])) {
            throw new RuntimeException('telegram_v36_invalid_row');
        }
        if ($method === self::BUTTON_ONLY && (!self::hash($row['target_caption_markup_sha256'] ?? null)
            || ($row['next_caption_sha256'] ?? null) !== ($row['target_caption_sha256'] ?? null))) {
            throw new RuntimeException('telegram_v36_invalid_row');
        }
        if (($row['advertising'] ?? null) !== 'clear_exact'
            || !is_int($row['hotel_id'] ?? null) || $row['hotel_id'] < 1
            || !is_int($row['source_publication_id'] ?? null) || $row['source_publication_id'] < 1
            || !is_int($row['source_version_id'] ?? null) || $row['source_version_id'] < 1
            || !self::mid($row['source_message_id'] ?? null)
            || !is_int($row['target_published_unixtime'] ?? null) || $row['target_published_unixtime'] < 1
            || !is_string($row['next_caption'] ?? null) || trim($row['next_caption']) === ''
            || !mb_check_encoding($row['next_caption'], 'UTF-8')
            || strlen(mb_convert_encoding($row['next_caption'], 'UTF-16LE', 'UTF-8')) > 2048
            || ($method !== self::BUTTON_ONLY && preg_match('/₽|💰\s*От\s+\d|Цена найдена мониторингом/iu', $row['next_caption']) !== 0)
            || !is_array($row['prior_keyboard'] ?? null) || !array_is_list($row['prior_keyboard'])
            || count($row['prior_keyboard']) > 3) {
            throw new RuntimeException('telegram_v36_invalid_row');
        }
        foreach (['source_content_hash', 'source_caption_sha256', 'source_file_id_sha256',
            'source_file_unique_id_sha256', 'target_caption_sha256', 'target_photo_marker_sha256',
            'next_caption_sha256'] as $key) {
            if (!self::hash($row[$key] ?? null)) {
                throw new RuntimeException('telegram_v36_invalid_row');
            }
        }
        if (!hash_equals($row['next_caption_sha256'], hash('sha256', $row['next_caption']))) {
            throw new RuntimeException('telegram_v36_invalid_row');
        }

        $buttons = 0;
        foreach ($row['prior_keyboard'] as $line) {
            if (!is_array($line) || !array_is_list($line) || count($line) < 1 || count($line) > 3) {
                throw new RuntimeException('telegram_v36_invalid_keyboard');
            }
            foreach ($line as $button) {
                $buttons++;
                if ($buttons > 3 || !is_array($button) || array_keys($button) !== ['text', 'url']
                    || !is_string($button['text']) || trim($button['text']) === ''
                    || !mb_check_encoding($button['text'], 'UTF-8') || mb_strlen($button['text'], 'UTF-8') > 120
                    || !is_string($button['url']) || !preg_match('~\Ahttps://[^\s<>"\x00-\x1f]{1,2000}\z~uD', $button['url'])) {
                    throw new RuntimeException('telegram_v36_invalid_keyboard');
                }
                $url = parse_url($button['url']);
                if (!is_array($url) || !isset($url['host']) || isset($url['user']) || isset($url['pass']) || isset($url['port'])) {
                    throw new RuntimeException('telegram_v36_invalid_keyboard');
                }
            }
        }
    }

    public static function transferJournalPath(string $mid, string $root = self::JOURNAL_ROOT): string
    {
        return $root.'/anytour-issue1566-historical-tg-media-'.$mid.'-v1/receipt.jsonl';
    }

    /** The publisher will register the second edit with the native keyboard. */
    public static function isIntermediatePhotoObservation(array $update, string $root = self::JOURNAL_ROOT): bool
    {
        $message = $update['edited_channel_post'] ?? null;
        if (!is_array($message) || ($message['chat']['type'] ?? null) !== 'channel'
            || (string)($message['chat']['id'] ?? '') !== '-1001845835645'
            || ($message['chat']['username'] ?? null) !== 'anytour'
            || !self::mid($mid = (string)($message['message_id'] ?? ''))
            || !is_int($message['edit_date'] ?? null) || !is_array($message['photo'] ?? null)
            || $message['photo'] === [] || !empty($message['media_group_id'])) {
            return false;
        }
        $path = self::transferJournalPath($mid, $root);
        if (realpath($path) !== $path || !is_file($path)) return false;
        $file = @fopen($path, 'rb');
        if (!is_resource($file)) return false;
        try {
            // Each record is written and flushed before the associated provider
            // call. Readers only use complete, ordered records.
            $records = [];
            foreach (['split_intent', 'identity_reserved', 'photo_write_started'] as $state) {
                $line = fgets($file, 65536);
                $record = is_string($line) && str_ends_with($line, "\n") ? json_decode($line, true, 32) : null;
                if (($record['state'] ?? null) !== $state) return false;
                $records[$state] = $record;
            }
            $intent = $records['split_intent'];
            $row = $intent['row'] ?? [];
            $attempt = $records['photo_write_started'];
            $reserved = $records['identity_reserved']['reservation'] ?? [];
            if (($row['target_message_id'] ?? null) !== $mid
                || ($reserved['target_message_id'] ?? null) !== $mid
                || ($intent['plan_sha256'] ?? null) !== ($reserved['plan_digest'] ?? null)
                || ($message['date'] ?? null) !== ($row['target_published_unixtime'] ?? null)
                || !is_string($message['caption'] ?? null) || $message['caption'] !== ($row['next_caption'] ?? null)
                || ($message['reply_markup']['inline_keyboard'] ?? []) !== ($intent['prior_keyboard'] ?? null)
                || !is_int($attempt['started_at'] ?? null)
                || $message['edit_date'] < $attempt['started_at'] - 3
                || $message['edit_date'] > $attempt['started_at'] + 30) {
                return false;
            }
            $line = fgets($file, 65536);
            if (!is_string($line) || !str_ends_with($line, "\n")) return true;
            $saved = json_decode($line, true, 32);
            $result = $saved['response']['data']['result'] ?? null;
            if (($saved['state'] ?? null) !== 'photo_response_saved' || !is_array($result)) {
                // Transport loss does not let the ordinary writer repeat the
                // prepared edit. A definite provider rejection releases it.
                return ($saved['state'] ?? null) === 'photo_response_saved'
                    && ($saved['response']['transport_error'] ?? null) === true;
            }
            if (!is_array($result['photo'] ?? null)) return false;
            $expected = array_column($result['photo'], 'file_unique_id');
            return $expected !== [] && ($result['edit_date'] ?? null) === $message['edit_date']
                && array_column($message['photo'], 'file_unique_id') === $expected;
        } finally {
            fclose($file);
        }
    }

    /** The public player truncates fractions that the Bot API can round up. */
    public static function matchesNativeVideoDuration(mixed $native, mixed $public): bool
    {
        return is_int($native) && is_int($public) && $public > 0
            && $native >= $public && $native - $public <= 1;
    }

    /** Admit the webhook observation only for the exact journaled one-shot edit. */
    public static function matchesPreservingVideoObservation(array $message): bool
    {
        if (($message['chat']['type'] ?? null) !== 'channel'
            || (string)($message['chat']['id'] ?? '') !== '-1001845835645'
            || ($message['chat']['username'] ?? null) !== 'anytour'
            || !self::mid($mid = (string)($message['message_id'] ?? ''))
            || !is_int($message['edit_date'] ?? null)) return false;
        $path = self::transferJournalPath($mid);
        if (realpath($path) !== $path || !is_file($path)) return false;
        $file = @fopen($path, 'rb');
        if (!is_resource($file)) return false;
        try {
            $records = [];
            foreach (['split_intent', 'identity_reserved', 'preserving_write_started'] as $state) {
                $line = fgets($file, 65536);
                $record = is_string($line) && str_ends_with($line, "\n") ? json_decode($line, true, 32) : null;
                if (($record['state'] ?? null) !== $state) return false;
                $records[$state] = $record;
            }
            $intent = $records['split_intent'];
            $row = $intent['row'] ?? [];
            $reservation = $records['identity_reserved']['reservation'] ?? [];
            $started = $records['preserving_write_started'];
            return self::hash($intent['plan_sha256'] ?? null)
                && $intent['plan_sha256'] === ($reservation['plan_digest'] ?? null)
                && ($row['target_message_id'] ?? null) === $mid && ($reservation['target_message_id'] ?? null) === $mid
                && self::matchesNativeVideoDuration($message['video']['duration'] ?? null, $started['video_duration'] ?? null)
                && ($message['date'] ?? null) === ($row['target_published_unixtime'] ?? null)
                && is_string($message['caption'] ?? null) && $message['caption'] === ($row['next_caption'] ?? null)
                && is_int($started['started_at'] ?? null)
                && $message['edit_date'] >= $started['started_at'] - 3 && $message['edit_date'] <= $started['started_at'] + 30
                && is_string($reservation['button_url'] ?? null)
                && ($message['reply_markup']['inline_keyboard'] ?? []) === [[[
                    'text'=>self::BUTTON, 'url'=>$reservation['button_url'],
                ]]];
        } finally {
            fclose($file);
        }
    }

    private static function mid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,9}\z/D', $value) === 1;
    }

    private static function hash(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[a-f0-9]{64}\z/D', $value) === 1;
    }

    public static function supports(string $digest): bool
    {
        return self::$digest !== null && hash_equals(self::$digest, $digest);
    }

    public static function row(string $digest, string $mid): ?array
    {
        return self::supports($digest) ? (self::$ready[$mid] ?? null) : null;
    }
}
