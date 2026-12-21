<?php

require_once __DIR__ . '/TripBudgetPolicy.php';

class ManagerSummaryService
{
    public static function build(array $state, array $userContext = []): string
    {
        $lines = [];
        $unknown = [];

        $from = trim((string)($state['departure']['city'] ?? ''));
        $airport = $state['departure']['airport_iata'] ?? null;
        if (is_string($airport) && preg_match('/^[A-Z]{3}$/D', $airport)) {
            $from = $from === '' ? $airport : "$from ($airport)";
        }
        $to = trim((string)($state['destination']['country'] ?? ''));
        if ($from !== '' || $to !== '') $lines[] = 'Маршрут: ' . ($from !== '' ? $from : 'не указан') . ' → ' . ($to !== '' ? $to : 'не указано');
        if ($from === '') $unknown[] = 'город вылета';
        if ($to === '') $unknown[] = 'направление';

        $dateFrom = trim((string)($state['dates']['from'] ?? ''));
        $dateTo = trim((string)($state['dates']['to'] ?? ''));
        $month = trim((string)($state['dates']['month'] ?? ''));
        $choice = $state['dates']['departure_choice'] ?? null;
        if ($choice) {
            $start = $choice['from'];
            $end = $choice['to'];
            if ($choice['kind']==='trip') {
                require_once __DIR__ . '/PendingMonthStore.php';
                [$start,$end] = PendingMonthStore::tripLabels($choice);
            }
            $lines[] = match ($choice['kind']) {
                'window' => "Вылет: в любой день с $start по $end",
                'either' => "Вылет: $start или $end",
                'trip' => "Вылет: $start, возврат: $end. Проверить дату обратного прилёта.",
                default => "Уточнить смысл дат $start и $end — вылет и возврат или диапазон вылета.",
            };
            if (isset($choice['preview'])) $lines[] = "Для первого просмотра: {$choice['preview']}. Сравнить подходящие даты.";
        } elseif ($dateFrom !== '') {
            $lines[] = 'Вылет: ' . $dateFrom . ($dateTo !== '' && $dateTo !== $dateFrom ? ' — ' . $dateTo : '');
        } else {
            if ($month !== '') $lines[] = 'Период: ' . $month;
            $unknown[] = 'дата вылета';
        }

        $nMin = $state['nights']['min'] ?? null;
        $nMax = $state['nights']['max'] ?? null;
        if ($nMin !== null) $lines[] = 'Ночей: ' . ($nMax !== null && $nMax != $nMin ? $nMin . '–' . $nMax : $nMin);
        else $unknown[] = 'количество ночей';

        $adults = $state['tourists']['adults'] ?? null;
        $children = $state['tourists']['children'] ?? null;
        $ages = (array)($state['tourists']['children_ages'] ?? []);
        if ($adults !== null || $children !== null) {
            $people = [];
            if ($adults !== null) $people[] = (int)$adults . ' взр.';
            if ($children !== null) $people[] = (int)$children . ' реб.';
            if ($ages) $people[] = 'возраст: ' . implode(', ', $ages);
            $lines[] = 'Туристы: ' . implode(' + ', $people);
        }
        if ($adults === null && $children === null) {
            $unknown[] = 'состав туристов';
        } elseif ($adults === null) {
            $unknown[] = 'количество взрослых';
        } elseif ($children === null) {
            $unknown[] = 'количество детей';
        } elseif ((int)$children > 0 && count($ages) !== (int)$children) {
            $unknown[] = 'возраст детей';
        }

        if ($unknown !== []) $lines[] = 'Не указано для поиска: ' . implode(', ', $unknown);

        $budget = is_array($state['budget'] ?? null) ? $state['budget'] : [];
        $amount = TripBudgetPolicy::amount($budget['max'] ?? null);
        if ($amount !== null) {
            $currency = TripBudgetPolicy::currency($budget['currency'] ?? 'RUB');
            $basis = TripBudgetPolicy::basis($budget);
            $basisLabel = $basis === 'total' ? 'на всех' : ($basis === 'per_person' ? 'на человека' : '(основание требует уточнения)');
            $precision = floor((float)$amount) == $amount ? 0 : 2;
            $lines[] = 'Бюджет: до ' . number_format((float)$amount, $precision, '.', ' ') . ' '
                . ($currency ?? '(валюта требует уточнения)') . ' ' . $basisLabel;
        } else {
            $lines[] = 'Не указано: бюджет (необязательно; уточнять только если нужен до первого предложения)';
        }
        $stars = (int)($state['hotel']['stars_min'] ?? 0);
        $meal = (string)($state['hotel']['meal'] ?? '');
        if ($stars || $meal !== '') {
            $lines[] = 'Фильтры поиска';
            if ($stars) $lines[] = $stars === 1 ? 'Категория отеля: не важна' : 'Отель: от ' . $stars . '★';
            if ($meal !== '') $lines[] = 'Питание: ' . self::mealLabel($meal);
            // Legacy values contain no provenance. A match does not establish who selected the filter.
            if (preg_match('/\A(?:турция|египет)\z/ui', $to)) {
                if ($stars === 4 && $meal === 'all_inclusive') $lines[] = 'Оба фильтра совпадают с настройками по умолчанию.';
                elseif ($stars === 4) $lines[] = 'Категория совпадает с настройкой по умолчанию.';
                elseif ($meal === 'all_inclusive') $lines[] = 'Питание совпадает с настройкой по умолчанию.';
            }
        }
        if (!empty($state['preferences'])) $lines[] = 'Пожелания: ' . implode(', ', (array)$state['preferences']);
        if (!empty($state['negative_preferences'])) $lines[] = 'Не подходит: ' . implode(', ', (array)$state['negative_preferences']);

        $tracking = [];
        foreach (['region_id'=>'region','campaign_id'=>'campaign','source'=>'source'] as $key=>$label) {
            if (isset($userContext[$key]) && $userContext[$key] !== '') $tracking[] = $label . '=' . $userContext[$key];
        }
        if ($tracking) $lines[] = 'Источник: ' . implode(', ', $tracking);

        return implode("\n", $lines);
    }

    private static function mealLabel(string $value): string
    {
        $value = trim($value);
        $labels = [
            'any'=>'Любое',
            'all_inclusive'=>'Всё включено',
            'breakfast'=>'Завтрак',
            'half_board'=>'Полупансион',
            'full_board'=>'Полный пансион',
        ];
        return $labels[$value] ?? $value;
    }
}
