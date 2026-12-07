<?php
declare(strict_types=1);

/** Exact button-only continuation for media already accepted in Telegram Web. */
final class AnyTourPublisherHotelButtonWave
{
    public const PATH = 'config/anytour_publisher_hotel_button_wave_20261207.json';
    public const DIGEST = '14e41502a9d93138ff1c8917faf933df985c031f2ff2874cabfdd310331b1753';
    public const OPERATION = 'hotel_publisher_button_wave';
    public const BUTTON = '✈️ Рассчитать на мои даты';

    public static function supports(string $digest): bool
    {
        return hash_equals(self::DIGEST, $digest);
    }

    public static function plan(string $digest): array
    {
        if (!self::supports($digest)) throw new RuntimeException('publisher_button_wave_not_approved');
        $raw = file_get_contents(dirname(__DIR__).'/'.self::PATH, false, null, 0, 64_001);
        if (!is_string($raw) || !hash_equals($digest, hash('sha256', $raw))) {
            throw new RuntimeException('publisher_button_wave_plan_changed');
        }
        $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (($plan['schema'] ?? null) !== 1 || ($plan['operation'] ?? null) !== self::OPERATION
            || !is_array($plan['rows'] ?? null) || !array_is_list($plan['rows'])
            || count($plan['rows']) !== 4
            || count(array_unique(array_column($plan['rows'], 'hotel_id'))) !== 4
            || count(array_unique(array_column($plan['rows'], 'target_message_id'))) !== 4) {
            throw new RuntimeException('publisher_button_wave_plan_invalid');
        }
        foreach ($plan['rows'] as $row) {
            if (!is_int($row['hotel_id'] ?? null) || !is_int($row['source_publication_id'] ?? null)
                || !is_int($row['target_published_unixtime'] ?? null)
                || preg_match('/\A[1-9][0-9]{0,9}\z/D', $row['source_message_id'] ?? '') !== 1
                || preg_match('/\A[1-9][0-9]{0,9}\z/D', $row['target_message_id'] ?? '') !== 1
                || !is_string($row['next_caption'] ?? null)
                || !hash_equals(hash('sha256', $row['next_caption']), $row['next_caption_sha256'] ?? '')
                || !is_array($row['prior_keyboard'] ?? null)
                || preg_match('~\Ahttps://t\.me/anyru_bot\?start=p_[A-Za-z0-9_-]{24}\z~D', $row['button_url'] ?? '') !== 1) {
                throw new RuntimeException('publisher_button_wave_plan_invalid');
            }
        }
        return $plan;
    }

    public static function row(string $digest, string $mid): ?array
    {
        foreach (self::plan($digest)['rows'] as $row) {
            if ($row['target_message_id'] === $mid) return $row;
        }
        return null;
    }
}
