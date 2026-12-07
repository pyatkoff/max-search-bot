<?php
declare(strict_types=1);

/** Reviewable installed scope for an initial edit of a historical photo post. */
final class AnyTourPublisherLegacyPhotoWave
{
    public const PATH = 'config/anytour_publisher_legacy_photo_wave_20261207.json';
    public const DIGEST = 'ef66a13cc404131c79b0dd57fc7c8e5bc8479b0883182cf9225e3276de743654';
    public const NEXT_PATH = 'config/anytour_publisher_legacy_photo_wave_next_20261207.json';
    public const NEXT_DIGEST = '8e8ef7b799fa0fe102c346f3466f3f2a0eedc06bbd894fa1e250a94747f6a592';
    public const OPERATION = 'hotel_publisher_legacy_photo_wave';
    public const BUTTON = '✈️ Рассчитать на мои даты';

    public static function supports(string $digest): bool
    {
        return $digest === self::DIGEST || $digest === self::NEXT_DIGEST;
    }

    public static function plan(string $digest): array
    {
        if (!self::supports($digest)) throw new RuntimeException('publisher_wave_not_approved');
        $path = $digest === self::DIGEST ? self::PATH : self::NEXT_PATH;
        $raw = file_get_contents(dirname(__DIR__).'/'.$path, false, null, 0, 64_001);
        if (!is_string($raw) || !hash_equals($digest, hash('sha256', $raw))) {
            throw new RuntimeException('publisher_wave_plan_changed');
        }
        $plan = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (($plan['schema'] ?? null) !== 1 || ($plan['operation'] ?? null) !== self::OPERATION
            || !is_array($plan['rows'] ?? null) || !array_is_list($plan['rows'])
            || count($plan['rows']) < 1 || count($plan['rows']) > 100
            || count(array_unique(array_column($plan['rows'], 'hotel_id'))) !== count($plan['rows'])
            || count(array_unique(array_column($plan['rows'], 'target_message_id'))) !== count($plan['rows'])) {
            throw new RuntimeException('publisher_wave_plan_invalid');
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
