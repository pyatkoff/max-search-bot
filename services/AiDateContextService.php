<?php

require_once __DIR__ . '/../handlers/AiDateHandler.php';

/**
 * AI-facing policy around the shared stateful date context.
 * Keeps month-only clarification and the AI date guard out of AiMessageHandler.
 */
class AiDateContextService
{
    /** A search day replaces a pending choice only after its canonical write is visible. */
    public static function applyDepartureChoice($chatId, string $text, string $previous, string $missing): ?array
    {
        $choice = DateContextResolver::departureTurn($chatId, $text, $previous, $missing);
        if (isset($choice['date'])) {
            $applied = NeedApplicationService::applyParameters($chatId, ['date'=>$choice['date']]);
            if (empty($applied['date'])
                || (MaxSearchApi::getSavedData($chatId)[MaxSearchApi::$statusDate] ?? '') !== $choice['date']) {
                return ['ask'=>true];
            }
            AiDateHandler::clear($chatId);
        }
        return $choice;
    }

    public static function resolveLocal($chatId, string $text): array
    {
        $resolved = AiDateHandler::rememberMonthFromText($chatId, $text);

        return [
            'date' => !empty($resolved['date']) ? (string)$resolved['date'] : '',
            'month_only' => !empty($resolved['month']) && empty($resolved['date']),
            'ambiguous_months' => !empty($resolved['ambiguous_months']),
            'ambiguous_range' => !empty($resolved['ambiguous_range']),
        ];
    }

    public static function applyAiGuard($chatId, string $text, array $params): array
    {
        $resolved = AiDateHandler::rememberMonthFromText($chatId, $text);

        if (!empty($resolved['date'])) {
            $params['date'] = $resolved['date'];
        } elseif (!empty($resolved['month']) || !empty($resolved['ambiguous_months']) || PendingMonthStore::requiresClarification($chatId)) {
            $params['date'] = null;
        } elseif (!empty($params['date'])) {
            AiDateHandler::clear($chatId);
        }

        return $params;
    }
}
