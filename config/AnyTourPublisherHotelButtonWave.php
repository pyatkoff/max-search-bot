<?php
declare(strict_types=1);

/** Exact button-only continuation for media already accepted in Telegram Web. */
final class AnyTourPublisherHotelButtonWave
{
    public const PATH = 'config/anytour_publisher_hotel_button_wave_20261207.json';
    public const DIGEST = '14e41502a9d93138ff1c8917faf933df985c031f2ff2874cabfdd310331b1753';
    public const REGISTERED_PATH = 'config/anytour_publisher_hotel_registered_buttons_20261208.json';
    public const REGISTERED_DIGEST = 'f869a7b88ebabf7464228533019c7ea8f48938be618abe12728c2eb305d519b1';
    public const OPERATION = 'hotel_publisher_button_wave';
    public const BUTTON = '✈️ Рассчитать на мои даты';

    public static function supports(string $digest): bool
    {
        return hash_equals(self::DIGEST, $digest) || self::registered($digest);
    }

    public static function registered(string $digest): bool
    {
        return hash_equals(self::REGISTERED_DIGEST, $digest);
    }

    public static function plan(string $digest): array
    {
        if (!self::supports($digest)) throw new RuntimeException('publisher_button_wave_not_approved');
        $registered = self::registered($digest);
        $count = $registered ? 2 : 4;
        $raw = file_get_contents(dirname(__DIR__).'/'.($registered ? self::REGISTERED_PATH : self::PATH), false, null, 0, 64_001);
        if (!is_string($raw) || !hash_equals($digest, hash('sha256', $raw))) {
            throw new RuntimeException('publisher_button_wave_plan_changed');
        }
        $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (($plan['schema'] ?? null) !== 1 || ($plan['operation'] ?? null) !== self::OPERATION
            || !is_array($plan['rows'] ?? null) || !array_is_list($plan['rows'])
            || count($plan['rows']) !== $count
            || count(array_unique(array_column($plan['rows'], 'hotel_id'))) !== $count
            || count(array_unique(array_column($plan['rows'], 'target_message_id'))) !== $count) {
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
            if ($registered) {
                $pin = $row['registered_target'] ?? [];
                foreach (['publication_id', 'version_id', 'edit_time'] as $key) {
                    if (!is_int($pin[$key] ?? null) || $pin[$key] <= 0) {
                        throw new RuntimeException('publisher_button_wave_plan_invalid');
                    }
                }
                foreach (['content_hash', 'rejection_sha256', 'photo_unique_id_sha256', 'public_photo_marker_sha256'] as $key) {
                    if (preg_match('/\A[a-f0-9]{64}\z/D', $pin[$key] ?? '') !== 1) {
                        throw new RuntimeException('publisher_button_wave_plan_invalid');
                    }
                }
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
