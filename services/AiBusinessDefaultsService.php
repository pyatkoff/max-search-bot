<?php
require_once __DIR__ . '/DestinationHintService.php';

class AiBusinessDefaultsService
{
    /** A first country reply can still be refined by a city. Saved filters
     * have no provenance, so never remove a 4-star or meal choice by value. */
    public static function allowHotelDefaults($chatId, array $current, string $nextField, string $text): bool
    {
        if (($current['country'] ?? '') !== 'Турция' || !is_callable([DestinationResolver::class, 'resortForCountry'])
            || ProjectConfig::projectId() !== 'anytour') return true;
        $place = DestinationResolver::resortForCountry($chatId, 'Турция');
        if ($place === 'Стамбул') return false;
        return $place !== '' || $nextField !== 'adults' || !preg_match('/\A(?:в\h+)?турци[яю][.!]?\z/iuD', $text);
    }

    public static function apply(array $ai, string $userText, array $current, bool $hotelDefaults = true): array
    {
        if (!empty($ai['_error'])) {
            return $ai;
        }

        if (!isset($ai['parameters']) || !is_array($ai['parameters'])) {
            $ai['parameters'] = [];
        }

        $p =& $ai['parameters'];

        if (empty($p['city']) && empty($current['city'])) {
            $p['city'] = 'Москва';
        }

        $text = self::lower($userText);
        if (
            strpos($text, 'вдвоём') !== false ||
            strpos($text, 'вдвоем') !== false ||
            strpos($text, 'на двоих') !== false
        ) {
            if (empty($p['adults']) && empty($current['adults'])) {
                $p['adults'] = 2;
            }
            if (
                (!isset($p['children']) || $p['children'] === null || $p['children'] === '') &&
                !array_key_exists('children', $current)
            ) {
                $p['children'] = 0;
            }
        }

        // Rich requests bypass the short local fallback. Seed a country only from
        // conservative resort hints when neither AI nor current state supplied one.
        $p = DestinationHintService::seedCountry($p, $userText, $current);

        $country = trim((string)($p['country'] ?? ($current['country'] ?? '')));
        $countryKey = self::lower($country);
        if ($hotelDefaults && in_array($countryKey, ['турция', 'египет'], true)) {
            if (empty($p['meal']) && empty($current['meal'])) {
                $p['meal'] = 'all_inclusive';
            }
            if (empty($p['stars']) && empty($current['stars'])) {
                $p['stars'] = 4;
            }
        }

        return $ai;
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower')
            ? mb_strtolower($value, 'UTF-8')
            : strtolower($value);
    }
}
