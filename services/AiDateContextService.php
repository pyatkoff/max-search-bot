<?php

require_once __DIR__ . '/../handlers/AiDateHandler.php';

/**
 * AI-facing policy around the shared stateful date context.
 * Keeps month-only clarification and the AI date guard out of AiMessageHandler.
 */
class AiDateContextService
{
    /** A preview day unlocks the scalar search without narrowing the manager's brief. */
    public static function applyDepartureChoice($chatId, string $text, string $previous, string $missing): ?array
    {
        $choice = DateContextResolver::departureTurn($chatId, $text, $previous, $missing);
        if (isset($choice['date'])) {
            $applied = NeedApplicationService::applyParameters($chatId, ['date'=>$choice['date']]);
            if (empty($applied['date'])
                || (MaxSearchApi::getSavedData($chatId)[MaxSearchApi::$statusDate] ?? '') !== $choice['date']) {
                return ['ask'=>true];
            }
            if (isset($choice['preview_for'])) {
                $preview = $choice['preview_for'];
                $preview['preview'] = $choice['date'];
                PendingMonthStore::set($chatId, 0, 0, false, $preview);
                if (PendingMonthStore::currentChoice($chatId, $choice['date']) !== $preview) return ['ask'=>true];
            } else {
                AiDateHandler::clear($chatId);
            }
        }
        return $choice;
    }

    /** A country can follow the date before the older Sol turn has collected it. */
    public static function precedingSourceDate($chatId, string $inputId): string
    {
        if (PendingMonthStore::get($chatId) !== []) return '';
        require_once __DIR__.'/SourceQualificationPrompt.php';
        $answer = ConversationRecorder::precedingSourceAnswer($chatId, $inputId, SourceQualificationPrompt::DATE_QUESTION);
        $reply = $answer !== null ? DateParser::datedDayCount($answer) : null;
        if (!$reply) return '';
        $date = DateParser::resolveDate($reply['date_text'])['date'] ?? '';
        return NativeDateService::isTodayOrFuture($date) ? $date : '';
    }

    /** Complete a day only across the immediately recorded month question. */
    public static function monthReply($chatId, string $input, string $text): string
    {
        if (PendingMonthStore::get($chatId) !== []
            || !preg_match('/\A(?:в\h+)?((?:(?:январ|феврал|апрел|июн|июл|сентябр|октябр|ноябр|декабр)[ьяе]|'
                .'март[ае]?|ма[йея]|август[ае]?)(?:\h+20\d{2})?)[.!]?\z/iu',$text,$month)) return '';
        $history = ConversationRecorder::solHistory($chatId,$input)['messages'] ?? [];
        $prompt = array_pop($history);
        $answer = array_pop($history);
        if (($prompt['role'] ?? '') !== 'assistant' || ($answer['role'] ?? '') !== 'customer'
            || !preg_match('/\A(?:с\h*)?(\d{1,2})[.!?]*\z/iu',$answer['text'],$day)) return '';
        require_once __DIR__.'/SolDialogueText.php';
        if (SolDialogueText::question('date',['sol_field'=>'date','sol_question'=>$prompt['text'],'day_only'=>true]) === null) return '';
        $date = DateParser::resolveDate($day[1].' '.$month[1])['date'] ?? '';
        return NativeDateService::isTodayOrFuture($date) ? $date : '';
    }

    public static function resolveLocal($chatId, string $text): array
    {
        $resolved = AiDateHandler::rememberMonthFromText($chatId, $text);
        $pending = !$resolved ? PendingMonthStore::get($chatId) : [];
        $dayOnly = !$resolved && empty($pending['month']) && empty($pending['departure_choice'])
            && preg_match('/\A(?:с\h*)?([0-9]{1,2})[.!?]*\z/iu', $text, $number)
            ? DateParser::parseShortDay($number[1]) : 0;

        return [
            'day_only' => $dayOnly,
            'date' => !empty($resolved['date']) ? (string)$resolved['date'] : '',
            'month_only' => !empty($resolved['month']) && empty($resolved['date']),
            'pending_month' => !empty($pending['month']) && empty($pending['requires_clarification']),
            'ambiguous_months' => !empty($resolved['ambiguous_months']),
            'ambiguous_range' => !empty($resolved['ambiguous_range']),
        ];
    }

    public static function applyAiGuard($chatId, string $text, array $params, bool $pendingMonth = false): array
    {
        $resolved = AiDateHandler::rememberMonthFromText($chatId, $text);

        if (!empty($resolved['date'])) {
            $params['date'] = $resolved['date'];
        } elseif (DateParser::arrivalAnswer($text) !== null || $pendingMonth || !empty($resolved['month']) || !empty($resolved['ambiguous_months']) || PendingMonthStore::requiresClarification($chatId)
            || isset(PendingMonthStore::get($chatId)['departure_choice']['preview'])) {
            $params['date'] = null;
        } elseif (!empty($params['date'])) {
            AiDateHandler::clear($chatId);
        }

        return $params;
    }
}
