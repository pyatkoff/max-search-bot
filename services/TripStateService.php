<?php
require_once __DIR__ . '/ChildAgeValueContract.php';
require_once __DIR__ . '/TravelRequestGeography.php';

class TripStateService
{
    public static function fromSaved(
        array $saved,
        array $status,
        callable $cityById,
        callable $countryById
    ): array {
        $cityId = self::intOrNull($saved[$status['city']] ?? null);
        $countryId = self::intOrNull($saved[$status['country']] ?? null);

        $city = null;
        if ($cityId !== null) {
            $resolved = $cityById($cityId);
            if ($resolved !== false && trim((string)$resolved) !== '') $city = (string)$resolved;
        }

        $country = null;
        if ($countryId !== null) {
            $resolved = $countryById($countryId);
            if ($resolved !== false && trim((string)$resolved) !== '') $country = (string)$resolved;
        }

        return self::buildState([
            'city_id'=>$cityId,
            'city'=>$city,
            'country_id'=>$countryId,
            'country'=>$country,
            'date'=>self::stringOrNull($saved[$status['date']] ?? null),
            'nights'=>$saved[$status['nights']] ?? null,
            'adults'=>self::intOrNull($saved[$status['adults']] ?? null),
            'children'=>array_key_exists($status['children'], $saved) ? (int)$saved[$status['children']] : null,
            'child_ages'=>$saved[$status['child_ages']] ?? null,
            'stars'=>self::intOrNull($saved[$status['stars']] ?? null),
            'meal'=>self::mealFromStorage($saved[$status['meal']] ?? null),
            'budget'=>is_array($saved['_budget'] ?? null) ? $saved['_budget'] : null,
            'preferences'=>$saved['_preferences'] ?? [],
            'negative_preferences'=>$saved['_negative_preferences'] ?? [],
            'storage'=>'legacy_hl',
        ]);
    }

    /** Build TripState from the current flat AiSearchContext without writing anything. */
    public static function fromLegacyAiContext(array $current, ?callable $resolveCity = null, ?callable $resolveCountry = null): array
    {
        $city = self::stringOrNull($current['city'] ?? null);
        $departure = $city === null ? [] : TravelRequestGeography::departure($city);
        $city = $departure['city'] ?? null;
        if (!isset($departure['airport_iata']) && is_string($current['departure_airport'] ?? null)) {
            $airport = TravelNames::field($current['departure_airport']);
            if (($airport['kind'] ?? '') === 'airport') {
                $departure['airport_iata'] = $airport['iata'];
                if (!in_array($city, $airport['catalog_candidates'], true)) $city = null;
            }
        }
        $country = self::stringOrNull($current['country'] ?? null);
        $cityId = null;
        $countryId = null;

        if ($city && $resolveCity && !isset($departure['airport_iata'])) {
            try {
                $row = $resolveCity($city);
                if (is_array($row) && !empty($row['ID'])) $cityId = (int)$row['ID'];
            } catch (Throwable $e) {}
        }
        if ($country && $resolveCountry) {
            try {
                $row = $resolveCountry($country);
                if (is_array($row) && !empty($row['ID'])) $countryId = (int)$row['ID'];
            } catch (Throwable $e) {}
        }

        return self::buildState([
            'city_id'=>$cityId,
            'city'=>$city,
            'country_id'=>$countryId,
            'country'=>$country,
            'date'=>self::stringOrNull($current['date'] ?? null),
            'nights'=>$current['nights'] ?? null,
            'adults'=>array_key_exists('adults', $current) ? self::intOrNull($current['adults']) : null,
            'children'=>array_key_exists('children', $current) ? (int)$current['children'] : null,
            'child_ages'=>$current['child_ages'] ?? null,
            'stars'=>array_key_exists('stars', $current) ? self::intOrNull($current['stars']) : null,
            'meal'=>self::stringOrNull($current['meal'] ?? null),
            'budget'=>is_array($current['budget'] ?? null) ? $current['budget'] : null,
            'preferences'=>$current['preferences'] ?? [],
            'negative_preferences'=>$current['negative_preferences'] ?? [],
            'airport_iata'=>$departure['airport_iata'] ?? null,
            'storage'=>'legacy_ai_context',
        ]);
    }

    private static function buildState(array $v): array
    {
        $date = $v['date'] ?? null;
        $nights = self::parseRange($v['nights'] ?? null, 1, 28);
        $children = array_key_exists('children', $v) ? $v['children'] : null;
        if ($children !== null) {
            $childAges = ChildAgeValueContract::fromStorage($v['child_ages'] ?? null, (int)$children);
            if ($childAges === null) $childAges = [];
        } else {
            $childAges = self::parseAges($v['child_ages'] ?? null);
        }
        return [
            'departure'=>['city_id'=>$v['city_id'] ?? null,'city'=>$v['city'] ?? null]
                + (isset($v['airport_iata']) ? ['airport_iata'=>$v['airport_iata']] : []),
            'destination'=>['country_id'=>$v['country_id'] ?? null,'country'=>$v['country'] ?? null,'region'=>null,'resort'=>null],
            'dates'=>['from'=>$date,'to'=>$date,'month'=>self::monthFromDate($date),'flexible_days'=>null],
            'nights'=>['min'=>$nights['min'],'max'=>$nights['max']],
            'tourists'=>[
                'adults'=>$v['adults'] ?? null,
                'children'=>$children,
                'children_ages'=>$childAges,
            ],
            'budget'=>$v['budget'] ?? ['max'=>null,'currency'=>'RUB'],
            'hotel'=>['stars_min'=>$v['stars'] ?? null,'meal'=>$v['meal'] ?? null,'line'=>null],
            'preferences'=>self::stringList($v['preferences'] ?? []),
            'negative_preferences'=>self::stringList($v['negative_preferences'] ?? []),
            'meta'=>['storage'=>$v['storage'] ?? 'unknown','version'=>1],
        ];
    }

    public static function toLegacyAiContext(array $state): array
    {
        $out = [];
        if (!empty($state['departure']['city'])) $out['city'] = $state['departure']['city'];
        if (!empty($state['departure']['airport_iata'])) $out['departure_airport'] = $state['departure']['airport_iata'];
        if (!empty($state['destination']['country'])) $out['country'] = $state['destination']['country'];
        if ($state['tourists']['adults'] !== null) $out['adults'] = (int)$state['tourists']['adults'];
        if ($state['tourists']['children'] !== null) $out['children'] = (int)$state['tourists']['children'];
        if (!empty($state['tourists']['children_ages'])) $out['child_ages'] = implode(', ', $state['tourists']['children_ages']);
        if ($state['hotel']['stars_min'] !== null) $out['stars'] = (int)$state['hotel']['stars_min'];
        if (!empty($state['hotel']['meal'])) $out['meal'] = $state['hotel']['meal'];
        if ($state['nights']['min'] !== null) {
            $out['nights'] = $state['nights']['min'] === $state['nights']['max']
                ? (string)$state['nights']['min']
                : ($state['nights']['min'] . '-' . $state['nights']['max']);
        }
        if (!empty($state['dates']['from'])) $out['date'] = $state['dates']['from'];
        if (!empty($state['preferences'])) $out['preferences'] = array_values($state['preferences']);
        if (!empty($state['negative_preferences'])) $out['negative_preferences'] = array_values($state['negative_preferences']);
        return $out;
    }

    public static function searchMissing(array $state): array
    {
        $missing = [];
        if (empty($state['departure']['city_id'])) $missing[] = 'departure_city';
        if (empty($state['destination']['country_id'])) $missing[] = 'destination';
        if (empty($state['dates']['from'])) $missing[] = 'dates';
        if ($state['nights']['min'] === null) $missing[] = 'nights';
        if ($state['tourists']['adults'] === null) $missing[] = 'adults';
        if ($state['tourists']['children'] === null) {
            $missing[] = 'children';
        } elseif ((int)$state['tourists']['children'] > 0 && count($state['tourists']['children_ages']) < (int)$state['tourists']['children']) {
            $missing[] = 'children_ages';
        }
        return $missing;
    }

    public static function isSearchReady(array $state): bool
    {
        return self::searchMissing($state) === [];
    }

    private static function mealFromStorage($value): ?string
    {
        if ($value === null || $value === '') return null;
        $map = ['999'=>'any','7'=>'all_inclusive','3'=>'breakfast','4'=>'half_board','5'=>'full_board'];
        return $map[(string)$value] ?? null;
    }

    private static function parseRange($value, int $minAllowed, int $maxAllowed): array
    {
        $empty = ['min'=>null, 'max'=>null];
        if ($value === null || trim((string)$value) === '') return $empty;
        if (!preg_match('/^(\d{1,2})(?:\s*[-–—]\s*(\d{1,2}))?$/u', trim((string)$value), $m)) return $empty;
        $a = (int)$m[1];
        $b = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : $a;
        if ($a < $minAllowed || $b > $maxAllowed || $a > $b) return $empty;
        return ['min'=>$a, 'max'=>$b];
    }

    private static function parseAges($value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) return [];
        if (is_array($value)) {
            $ages = [];
            foreach ($value as $age) {
                $age = (int)$age;
                if ($age >= 0 && $age <= 17) $ages[] = $age;
            }
            return $ages;
        }
        preg_match_all('/\b(\d{1,2})\b/u', (string)$value, $m);
        $ages = [];
        foreach ($m[1] ?? [] as $age) {
            $age = (int)$age;
            if ($age >= 0 && $age <= 17) $ages[] = $age;
        }
        return $ages;
    }

    private static function stringList($value): array
    {
        if (!is_array($value)) $value = [$value];
        $out = [];
        foreach ($value as $item) {
            if (!is_scalar($item)) continue;
            $item = trim((string)$item);
            if ($item !== '' && !in_array($item, $out, true)) $out[] = $item;
        }
        return $out;
    }

    private static function monthFromDate(?string $date): ?string
    {
        if (!$date || !preg_match('/^\d{2}\.(\d{2})\.(\d{4})$/', $date, $m)) return null;
        return $m[2] . '-' . $m[1];
    }

    private static function intOrNull($value): ?int
    {
        if ($value === null || $value === '') return null;
        return (int)$value;
    }

    private static function stringOrNull($value): ?string
    {
        if ($value === null) return null;
        $value = trim((string)$value);
        return $value === '' ? null : $value;
    }
}
