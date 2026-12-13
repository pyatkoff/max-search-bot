<?php
require_once __DIR__ . '/AdultsParser.php';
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
