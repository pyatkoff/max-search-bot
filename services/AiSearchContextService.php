<?php
require_once __DIR__ . '/ChildAgeValueContract.php';
require_once __DIR__ . '/DateValueContract.php';
require_once __DIR__ . '/NativeDateService.php';

class AiSearchContextService
{
    /** Claims and search must see the same effective trip while the split is unknown. */
    public static function activeSavedData(array $saved, array $status): array
    {
        if (isset($saved['_pending_party_total'])) {
            unset($saved[$status['adults']], $saved[$status['children']], $saved[$status['child_ages']]);
        }
        return $saved;
    }

    public static function contextFromSaved(array $saved, array $status, callable $cityById, callable $countryById, bool $dateNeedsClarification = false): array
    {
        $out = [];
        $saved = self::activeSavedData($saved, $status);

        if (!empty($saved[$status['city']])) {
            $city = $cityById($saved[$status['city']]);
            if ($city !== false && $city !== '') $out['city'] = $city;
        }
        if (!empty($saved[$status['country']])) {
            $country = $countryById($saved[$status['country']]);
            if ($country !== false && $country !== '') $out['country'] = $country;
        }
        if (!empty($saved[$status['adults']])) $out['adults'] = (int)$saved[$status['adults']];

        $children = null;
        if (array_key_exists($status['children'], $saved)) {
            $children = (int)$saved[$status['children']];
            $out['children'] = $children;
        }
        if (array_key_exists($status['child_ages'], $saved)
            && $saved[$status['child_ages']] !== null && $saved[$status['child_ages']] !== '') {
            if ($children === null) {
                // Preserve legacy context when the child count itself is not yet known.
                $out['child_ages'] = (string)$saved[$status['child_ages']];
            } else {
                $ages = ChildAgeValueContract::fromStorage($saved[$status['child_ages']], $children);
                if (is_array($ages) && $ages !== []) $out['child_ages'] = implode(', ', $ages);
            }
        }
        if (!empty($saved[$status['stars']])) $out['stars'] = (int)$saved[$status['stars']];
        if (!empty($saved[$status['meal']])) {
            $mealMap = ['999'=>'any','7'=>'all_inclusive','3'=>'breakfast','4'=>'half_board','5'=>'full_board'];
            $out['meal'] = $mealMap[(string)$saved[$status['meal']]] ?? null;
        }
        if (!empty($saved[$status['nights']])) $out['nights'] = (string)$saved[$status['nights']];
        if (!empty($saved[$status['date']])) $out['date'] = (string)$saved[$status['date']];

        if (is_array($saved['_budget'] ?? null)) $out['budget'] = $saved['_budget'];
        if (is_array($saved['_preferences'] ?? null) && $saved['_preferences'] !== []) {
            $out['preferences'] = array_values($saved['_preferences']);
        }
        if (is_array($saved['_negative_preferences'] ?? null) && $saved['_negative_preferences'] !== []) {
            $out['negative_preferences'] = array_values($saved['_negative_preferences']);
        }

        if ($dateNeedsClarification) {
            unset($out['date']);
            $out['date_requires_clarification'] = true;
        }
        return $out;
    }

    public static function missingFromSaved(array $saved, array $status): array
    {
        $missing = [];
        $saved = self::activeSavedData($saved, $status);
        if (empty($saved[$status['city']])) $missing[] = 'city';
        if (empty($saved[$status['country']])) $missing[] = 'country';
        if (empty($saved[$status['adults']])) $missing[] = 'adults';
        if (!array_key_exists($status['children'], $saved)) {
            $missing[] = 'children';
        } else {
            $children = (int)$saved[$status['children']];
            if ($children > 0
                && ChildAgeValueContract::fromStorage($saved[$status['child_ages']] ?? null, $children) === null) {
                $missing[] = 'child_ages';
            }
        }
        // Stars and meal are useful refinements, not search prerequisites. The
        // explicit step-by-step wizard may still ask them, while the AI path
        // should finish once the parameters required to open a valid search are known.
        if (empty($saved[$status['nights']])) $missing[] = 'nights';
        if (empty($saved[$status['date']])) $missing[] = 'date';
        return $missing;
    }

    /**
     * Current search admission is separate from historical context projection.
     * Reuse the existing runtime future-date policy; never rewrite saved needs.
     */
    public static function missingForCurrentSearch(array $saved, array $status, ?DateTimeImmutable $today = null, bool $dateNeedsClarification = false): array
    {
        $required = $saved;
        if ($dateNeedsClarification) unset($required[$status['date']]);
        // An unanswered wizard row is not an explicit "no children".
        if (array_key_exists($status['children'], $required)
            && ($required[$status['children']] === null || $required[$status['children']] === '')) {
            unset($required[$status['children']]);
        }
        $missing = self::missingFromSaved($required, $status);
        $date = DateValueContract::fromStorageValue($saved[$status['date']] ?? null);
        if (!in_array('date', $missing, true)
            && ($date === null || !NativeDateService::isTodayOrFuture($date, $today))) {
            $missing[] = 'date';
        }
        return $missing;
    }

    /**
     * Convert AI/router parameters to validated storage-ready values.
     * City/country resolution is injected so this service stays independent of Bitrix.
     */
    public static function normalizeParameters(array $p, callable $resolveCity, callable $resolveCountry, ?callable $dateValidator = null): array
    {
        $out = [];

        if (!empty($p['city'])) {
            $cityName = trim((string)$p['city']);
            $aliases = [
                'москва'=>1, 'санкт-петербург'=>5, 'с.петербург'=>5, 'спб'=>5,
                'казань'=>10, 'красноярск'=>12, 'без перелета'=>99, 'без перелёта'=>99
            ];
            $key = self::lower($cityName);
            $cityId = $aliases[$key] ?? null;
            if (!$cityId) $cityId = $resolveCity($cityName);
            if ($cityId) $out['city'] = (int)$cityId;
        }

        if (!empty($p['country'])) {
            $countryName = trim((string)$p['country']);
            $aliases = [
                'турция'=>4,'египет'=>1,'таиланд'=>2,'оаэ'=>9,
                'объединенные арабские эмираты'=>9,'объединённые арабские эмираты'=>9,
                'мальдивы'=>8,'шри-ланка'=>12
            ];
            $key = self::lower($countryName);
            $countryId = $aliases[$key] ?? null;
            if (!$countryId) $countryId = $resolveCountry($countryName);
            if ($countryId) $out['country'] = (int)$countryId;
        }

        if (isset($p['adults'])) {
            $value = (int)$p['adults'];
            if ($value >= 1 && $value <= 6) $out['adults'] = $value;
        }
        if (isset($p['children'])) {
            $value = (int)$p['children'];
            if ($value >= 0 && $value <= 3) $out['children'] = $value;
        }

        if (!empty($p['child_ages'])) {
            $ages = is_array($p['child_ages']) ? $p['child_ages'] : preg_split('/[\s,;]+/', (string)$p['child_ages']);
            $clean = [];
            foreach ((array)$ages as $age) {
                if ($age === '' || $age === null) continue;
                $age = (int)$age;
                if ($age >= 0 && $age <= 17) $clean[] = $age;
            }
            if ($clean) $out['child_ages'] = implode(', ', $clean);
        }

        if (isset($p['stars'])) {
            $value = (int)$p['stars'];
            if ($value >= 1 && $value <= 5) $out['stars'] = $value;
        }

        if (!empty($p['meal'])) {
            $mealMap = ['any'=>'999','all_inclusive'=>'7','breakfast'=>'3','half_board'=>'4','full_board'=>'5'];
            if (isset($mealMap[$p['meal']])) $out['meal'] = $mealMap[$p['meal']];
        }

        if (!empty($p['nights']) && preg_match('/^(\d{1,2})(?:-(\d{1,2}))?$/', trim((string)$p['nights']), $m)) {
            $a = (int)$m[1];
            $b = isset($m[2]) && $m[2] !== '' ? (int)$m[2] : $a;
            if ($a >= 1 && $a <= 28 && $b >= 1 && $b <= 28 && $a <= $b) {
                $out['nights'] = $a === $b ? (string)$a : ($a . '-' . $b);
            }
        }

        if (!empty($p['date'])) {
            $date = trim((string)$p['date']);
            if (preg_match('/^\d{2}\.\d{2}\.\d{4}$/', $date)) {
                $valid = $dateValidator ? (bool)$dateValidator($date) : true;
                if ($valid) $out['date'] = $date;
            }
        }

        return $out;
    }

    public static function storageMap(array $status): array
    {
        return [
            'city'=>$status['city'],
            'country'=>$status['country'],
            'adults'=>$status['adults'],
            'children'=>$status['children'],
            'child_ages'=>$status['child_ages'],
            'stars'=>$status['stars'],
            'meal'=>$status['meal'],
            'nights'=>$status['nights'],
            'date'=>$status['date'],
        ];
    }

    private static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower(trim($value), 'UTF-8') : strtolower(trim($value));
    }
}
