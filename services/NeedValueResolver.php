<?php
require_once __DIR__ . '/AdultsParser.php';
require_once __DIR__ . '/PartySizeParser.php';
require_once __DIR__ . '/ChildrenParser.php';
require_once __DIR__ . '/ChildAgesParser.php';
require_once __DIR__ . '/StarsParser.php';
require_once __DIR__ . '/MealParser.php';
require_once __DIR__ . '/NightsParser.php';
require_once __DIR__ . '/BudgetParser.php';
require_once __DIR__ . '/DateValueContract.php';

/**
 * Canonical deterministic need-value resolution boundary.
 *
 * Result contract:
 * - recognized: whether this resolver confidently recognized the value
 * - value: canonical value suitable for the existing application layer
 * - source: stable resolver identifier for diagnostics
 * - confidence: deterministic confidence in the recognized value
 *
 * Fields are migrated here incrementally so existing parser behavior can remain
 * unchanged while callers stop owning parallel parsing decisions.
 */
class NeedValueResolver
{
    public static function resolve(string $field, string $text, array $context = []): array
    {
        $field = trim($field);

        if ($field === 'budget') {
            $parsed = BudgetParser::parse($text);
            return array_merge(self::result($parsed !== null, $parsed['changes'] ?? null, 'deterministic:budget_parser'),
                ['only_budget'=>$parsed['only_budget'] ?? false],
                isset($parsed['remaining_text']) ? ['remaining_text'=>$parsed['remaining_text']] : []);
        }

        if ($field === 'party_total') {
            $value = PartySizeParser::parse($text);
            return self::result($value !== null, $value, 'deterministic:party_size_parser');
        }

        if ($field === 'adults') {
            $value = AdultsParser::parse($text, true);
            return self::result($value !== null, $value, 'deterministic:adults_parser');
        }

        if ($field === 'children') {
            $value = ChildrenParser::parse($text);
            $result = self::result($value !== null, $value, 'deterministic:children_parser');
            $unsupported = $value === null ? ChildrenParser::unsupportedCount($text) : null;
            if ($unsupported !== null) $result['unsupported_count'] = $unsupported;
            return $result;
        }

        if ($field === 'child_ages') {
            $childrenCount = (int)($context['children'] ?? 0);
            $value = ChildAgesParser::parse($text, $childrenCount);
            return self::result($value !== null, $value, 'deterministic:child_ages_parser');
        }

        if ($field === 'stars') {
            $value = StarsParser::parse($text);
            return self::result($value !== null, $value, 'deterministic:stars_parser');
        }

        if ($field === 'meal') {
            $value = MealParser::parse($text);
            return self::result($value !== null, $value, 'deterministic:meal_parser');
        }

        if ($field === 'nights') {
            $value = NightsParser::parse($text);
            return self::result($value !== '', $value !== '' ? $value : null, 'deterministic:nights_parser');
        }

        if ($field === 'date') {
            $value = DateValueContract::fromStorageValue($text);
            return self::result($value !== null, $value, 'deterministic:date_value_contract');
        }

        return self::result(false, null, 'unsupported');
    }

    /** Labelled counts and/or duration only. Never discard leftover clauses or assume zero children. */
    public static function labelledTripDetails(string $text): ?array
    {
        if (strlen($text) > 256) return null;
        $duration = [];
        if (preg_match('/\A(?:(.+?)[,\h]+)??(?:на\h+)?(\d{1,2}\h*ноч(?:ь|и|ей))[.!]?\z/iuD', $text, $m)) {
            $duration['nights'] = self::resolve('nights', $m[2])['value'];
            if ($duration['nights'] === null) return null;
            if ($m[1] === '') return $duration;
            $text = $m[1];
        }
        if (preg_match('/\A([1-6]\h*взросл(?:ых|ый|ая|ые))(?:[,\h]+(без детей|детей нет|[0-3]\h*(?:реб[её]н(?:ок|ка)|детей)))?[.!]?\z/iuD', $text, $counts)) {
            $adults = self::resolve('adults', $counts[1])['value'];
            if ($adults === null) return null;
            if (!isset($counts[2])) return ['adults'=>$adults] + $duration;
            $children = self::resolve('children', $counts[2])['value'];
            if ($children === null) return null;
            return ['adults'=>$adults, 'children'=>$children] + $duration;
        }
        $party = self::partyBreakdown($text, null);
        return $party === null ? null : $party + $duration;
    }

    /** At the adults step, require a complete labelled child count and ages unless a total is pending. */
    public static function partyBreakdown(string $text, ?int $total): ?array
    {
        $text = trim($text);
        $ages = null;
        if (preg_match('/\A(?:все\h+взрослые|без\h+детей|детей\h+нет)[.!]?\z/ui', $text)) {
            if ($total === null) return null;
            $adults = $total;
        } elseif (preg_match('/\A([1-6]|один|одна|два|двое|три|трое|четыре|четверо|пять|пятеро|шесть|шестеро)'
            .'(?:\h*взросл(?:ых|ый|ая|ые|ого))?'
            .'(?:(?:\h*[, +]\h*|\h+и\h+)(без\h+детей|(?:[0-3]\h*|(?:один|два|двое|три|трое)\h+)(?:реб[её]н(?:ок|ка)|детей))'
            .'(?:[,\h]+(\d{1,2}(?:(?:\h*,\h*(?:и\h+)?|\h+и\h+|\h+)\d{1,2}){0,2})\h*(?:лет|года?))?)?[.!]?\z/ui', $text, $m)) {
            $adults = self::resolve('adults', $m[1])['value'];
            if ($adults === null) return null;
            if ($total === null && !isset($m[3])) return null;
            if (isset($m[2])) {
                $count = self::resolve('children', $m[2])['value'];
                if ($count === null) return null;
                $total ??= $adults + $count;
                if ($count !== $total - $adults) return null;
            }
            if (isset($m[3])) {
                $ages = self::resolve('child_ages', $m[3], ['children'=>$total-$adults])['value'];
                if ($ages === null) return null;
            }
        } else {
            return null;
        }
        $children = $total - $adults;
        if ($adults < 1 || $adults > 6 || $children < 0 || $children > 3) return null;
        $party = ['adults'=>$adults, 'children'=>$children];
        if ($ages !== null) $party['child_ages'] = $ages;
        return $party;
    }

    private static function result(bool $recognized, $value, string $source): array
    {
        return [
            'recognized' => $recognized,
            'value' => $recognized ? $value : null,
            'source' => $source,
            'confidence' => $recognized ? 1.0 : 0.0,
        ];
    }
}
