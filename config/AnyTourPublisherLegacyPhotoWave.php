<?php
declare(strict_types=1);

require_once __DIR__.'/AnyTourPublisherV36WavePlan.php';

/** Reviewable installed scope for an initial edit of a historical photo post. */
final class AnyTourPublisherLegacyPhotoWave
{
    public const PATH = 'config/anytour_publisher_legacy_photo_wave_20261207.json';
    public const DIGEST = 'ef66a13cc404131c79b0dd57fc7c8e5bc8479b0883182cf9225e3276de743654';
    public const NEXT_PATH = 'config/anytour_publisher_legacy_photo_wave_next_20261207.json';
    public const NEXT_DIGEST = '8e8ef7b799fa0fe102c346f3466f3f2a0eedc06bbd894fa1e250a94747f6a592';
    public const CONTINUATION_PATH = 'config/anytour_publisher_legacy_photo_wave_continue_20261207.json';
    public const CONTINUATION_DIGEST = 'f5430d92dd4cf3cd7f9f776088193172674435b67de39c147a38eab73019157e';
    public const PRIORITY_TWO_PATH = 'config/anytour_publisher_legacy_photo_wave_priority_two_20261207.json';
    public const PRIORITY_TWO_DIGEST = 'b5344897de085eca814a8e94f5a9a4bb26e81e62fde0d9633b08bd927d8f398d';
    public const OPERATION = 'hotel_publisher_legacy_photo_wave';
    public const BUTTON = '✈️ Рассчитать на мои даты';

    public static function supports(string $digest): bool
    {
        return self::path($digest) !== null || AnyTourPublisherV36WavePlan::supports($digest);
    }

    private static function path(string $digest): ?string
    {
        return match ($digest) {
            self::DIGEST => self::PATH,
            self::NEXT_DIGEST => self::NEXT_PATH,
            self::CONTINUATION_DIGEST => self::CONTINUATION_PATH,
            self::PRIORITY_TWO_DIGEST => self::PRIORITY_TWO_PATH,
            default => null,
        };
    }

    public static function plan(string $digest): array
    {
        $path = self::path($digest);
        if ($path === null) throw new RuntimeException('publisher_wave_not_approved');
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
        if (AnyTourPublisherV36WavePlan::supports($digest)) {
            return AnyTourPublisherV36WavePlan::row($digest, $mid);
        }
        foreach (self::plan($digest)['rows'] as $row) {
            if ($row['target_message_id'] === $mid) return $row;
        }
        return null;
    }
}
