<?php
declare(strict_types=1);

/** A CLI-only scope from the authenticated v36 deployment input. */
final class AnyTourPublisherV36WavePlan
{
    public const OPERATION = 'hotel_publisher_v36_split';
    public const BUTTON = '✈️ Рассчитать на мои даты';
    public const MAX_BYTES = 1000000;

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
            $ready[$mid] = ['photo_from_current_source'=>true] + $entry;
            $hotels[$hotel] = true;
        }

        self::$digest = $digest;
        self::$ready = $ready;
        return $plan;
    }

    private static function validateReady(array $row): void
    {
        if (($row['advertising'] ?? null) !== 'clear_exact'
            || !is_int($row['hotel_id'] ?? null) || $row['hotel_id'] < 1
            || !is_int($row['source_publication_id'] ?? null) || $row['source_publication_id'] < 1
            || !is_int($row['source_version_id'] ?? null) || $row['source_version_id'] < 1
            || !self::mid($row['source_message_id'] ?? null)
            || !is_int($row['target_published_unixtime'] ?? null) || $row['target_published_unixtime'] < 1
            || !is_string($row['next_caption'] ?? null) || trim($row['next_caption']) === ''
            || !mb_check_encoding($row['next_caption'], 'UTF-8')
            || strlen(mb_convert_encoding($row['next_caption'], 'UTF-16LE', 'UTF-8')) > 2048
            || preg_match('/₽|💰\s*От\s+\d|Цена найдена мониторингом/iu', $row['next_caption']) !== 0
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
