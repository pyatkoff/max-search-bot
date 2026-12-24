<?php

require_once __DIR__ . '/IntegrationRegistry.php';
require_once __DIR__ . '/TripBudgetPolicy.php';
require_once __DIR__ . '/BudgetParser.php';

/**
 * Optional post-qualification budget UX.
 *
 * This service never creates a required dialogue field or changes search parameters.
 * It only offers a skippable budget clarification after the ordinary required needs
 * are complete, and confirms a budget that was already persisted by the canonical
 * resolver/application path.
 */
final class OptionalBudgetPromptService
{
    public static function sendIfMissing($chatId): bool
    {
        try {
            $context = class_exists('MaxSearchApi') ? (array)MaxSearchApi::getAiSearchContext($chatId) : [];
        } catch (Throwable $e) {
            return false;
        }

        if (self::budgetLine($context) !== null) return false;

        return (bool)IntegrationRegistry::messenger()->send(
            $chatId,
            "💰 Бюджет — необязательно.\n\nНа какой бюджет примерно ориентироваться? Укажите валюту и на кого рассчитана сумма. Например, «примерно 250 тыс. ₽ на всех» или «около 90 тыс. ₽ на человека». Можно сразу посмотреть туры или обратиться к менеджеру кнопками выше."
        );
    }

    /** A standalone estimate in the optional check is not an instruction to set budget.max. */
    public static function isEstimateText(string $text): bool
    {
        if (strlen($text)>256 || !preg_match('/\A(?:бюджет\s*:?\s*)?(?:примерно|приблизительно|ориентировочно|около)\s+([1-9].*)\z/iuD', trim($text), $m)) return false;
        $amount = BudgetParser::parse($m[1]);
        return !empty($amount['only_budget']) && isset($amount['changes']['budget.max']);
    }

    public static function sendEstimateConfirmation($chatId): bool
    {
        return (bool)IntegrationRegistry::messenger()->send(
            $chatId,
            'Спасибо! Сумма останется в переписке как ориентир. На сайте фильтр цены можно задать отдельно.'
        );
    }

    public static function sendSavedConfirmation($chatId, bool $cleared = false): bool
    {
        try {
            $context = MaxSearchApi::getAiSearchContext($chatId);
        } catch (Throwable $e) {
            $context = null;
        }

        $line = is_array($context) ? self::budgetLine($context) : null;
        $text = $line !== null
            ? $line . '. Это пожелание для подбора. На сайте задайте фильтр цены отдельно.'
            : ($cleared && is_array($context) && !isset($context['budget'])
                ? '💰 Ограничение по бюджету снято. Можно сразу открыть туры или обратиться к менеджеру кнопками в сообщении с параметрами.'
                : 'Не удалось подтвердить сохранение бюджета. Пожалуйста, повторите сумму или сообщите её менеджеру.');

        return (bool)IntegrationRegistry::messenger()->send($chatId, $text);
    }

    public static function sendUnitClarification($chatId, array $pending): bool
    {
        $amount = $pending['amount'];
        $basis = ($pending['basis'] ?? '') === 'per_person' ? 'на человека' : 'на всех';
        if (isset($pending['scale'])) {
            $amount = number_format($amount * $pending['scale'], is_int($amount)?0:2, ',', ' ');
            $text = isset($pending['basis'])
                ? "До $amount $basis — в какой валюте указана сумма?"
                : "До $amount — в какой валюте? Это на всех или на человека?";
            return (bool)IntegrationRegistry::messenger()->send($chatId, $text);
        }
        $text = isset($pending['basis'])
            ? "До $amount $basis — в каких единицах и валюте указана сумма? Например, в тысячах рублей."
            : "До $amount — в каких единицах и валюте? Это на всех или на человека?";
        return (bool)IntegrationRegistry::messenger()->send($chatId, $text);
    }

    /**
     * A tourist may explicitly decline this one optional clarification without
     * creating another dialogue field or silently changing the search contract.
     * Keep the classifier deliberately narrow: generic preference retractions
     * such as "не важно" belong to their own owner and are not budget skips.
     */
    public static function isExplicitSkipText(string $text): bool
    {
        if (!preg_match('//u', $text)) return false;
        $normalized = trim($text);
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($normalized, 'UTF-8')
            : strtolower($normalized);
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?: $normalized;
        $normalized = trim($normalized, " \t\n\r\0\x0B.,!?…");

        return in_array($normalized, [
            'не знаю',
            'пока не знаю',
            'бюджет не знаю',
            'бюджет пока не знаю',
            'не определился',
            'не определилась',
            'не определились',
            'пока не определился',
            'пока не определилась',
            'пока не определились',
            'не определился с бюджетом',
            'не определилась с бюджетом',
            'не определились с бюджетом',
            'с бюджетом не определился',
            'с бюджетом не определилась',
            'с бюджетом не определились',
            'по бюджету не определился',
            'по бюджету не определилась',
            'по бюджету не определились',
        ], true);
    }

    public static function sendSkippedConfirmation($chatId): bool
    {
        return (bool)IntegrationRegistry::messenger()->send(
            $chatId,
            "💰 Хорошо, бюджет пока не фиксируем. Можно сразу открыть туры или обратиться к менеджеру кнопками в сообщении с параметрами."
        );
    }

    public static function budgetLine(array $context): ?string
    {
        $budget = is_array($context['budget'] ?? null) ? $context['budget'] : [];
        $amount = TripBudgetPolicy::amount($budget['max'] ?? null);
        if ($amount === null) return null;

        $currency = TripBudgetPolicy::currency($budget['currency'] ?? 'RUB');
        $basis = TripBudgetPolicy::basis($budget);
        if ($currency === null || $basis === null) return null;

        $precision = floor((float)$amount) == $amount ? 0 : 2;
        $basisLabel = $basis === 'per_person' ? 'на человека' : 'на всех';

        $defaultTotal = $basis === 'total' && ($budget['basis_source'] ?? 'product_default') === 'product_default';
        return ($defaultTotal ? '💰 Для подбора по умолчанию считаю до ' : '💰 Бюджет сохранён: до ')
            . number_format((float)$amount, $precision, '.', ' ')
            . ' ' . $currency . ' ' . $basisLabel;
    }
}
