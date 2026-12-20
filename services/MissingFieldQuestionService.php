<?php
require_once __DIR__ . '/IntegrationRegistry.php';

/**
 * Single source of truth for deterministic follow-up questions.
 * Keeps wording and transport out of AI handlers.
 */
class MissingFieldQuestionService
{
    public static function question(string $field, array $options = []): string
    {
        $countryQuestion = !empty($options['country_explicit'])
            ? 'В какую страну хотите поехать?'
            : 'Куда хотите поехать?';

        $questions = [
            'city' => !empty($options['departure_alternatives'])
                ? 'Вы указали два города вылета. Какой из них взять для первого подбора?'
                : (!empty($options['unresolved_city'])
                ? 'Не удалось проверить вылет из этого города онлайн. Напишите «Позвать менеджера», чтобы уточнить варианты вылета.'
                : 'Из какого города планируете вылет?'),
            'country' => !empty($options['country_help'])
                ? 'Если пока не выбрали страну, можем обсудить варианты. Можно рассказать, какой отдых вам хочется, или написать «Позвать менеджера» — он поможет с выбором направления.'
                : $countryQuestion,
            'adults' => !empty($options['unsupported_format'])
                ? 'Не получилось прочитать количество взрослых в таком формате. Подтвердите число взрослых цифрой, без сокращений.'
                : 'Сколько будет взрослых туристов?',
            'children' => 'Будут дети? Если да — сколько?',
            'child_ages' => 'Сколько лет детям?',
            'stars' => 'Какая минимальная категория отеля нужна — 3, 4 или 5 звёзд?',
            'meal' => 'Какое питание предпочитаете?',
            'nights' => !empty($options['days_only'])
                ? 'Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».'
                : (!empty($options['unsupported_format'])
                ? 'Не получилось прочитать диапазон ночей: в нём есть буква. Подтвердите количество ночей цифрами, например «7» или «7-9».'
                : 'На сколько ночей планируете поездку?'),
            'date' => !empty($options['ambiguous_months'])
                ? 'Поняла, подходят разные месяцы. Для первого поиска на сайте напишите, с какого месяца начать, или «Позвать менеджера», чтобы сравнить варианты.'
                : (!empty($options['ambiguous_range'])
                ? 'Поняла, подходят даты в указанном диапазоне. Не буду выбирать день за вас. Для первого просмотра на сайте напишите удобное число из диапазона; для сравнения дат — «Позвать менеджера».'
                : (!empty($options['flexible_month'])
                ? 'Поняла, подойдёт любой день указанного месяца. Для первого просмотра на сайте нужна ориентировочная дата, а не окончательное ограничение поездки. Напишите «начало», «середина» или «конец» месяца. Для сравнения цен за весь месяц — «Позвать менеджера».'
                : (!empty($options['month_only'])
                ? 'Подскажите ориентировочную дату вылета в этом месяце — например, в начале, середине или конце.'
                : 'Какая ориентировочная дата вылета?'))),
        ];

        return $questions[$field] ?? 'Уточните, пожалуйста, параметры поездки.';
    }

    public static function send($chatId, string $field, array $options = []): bool
    {
        if (class_exists('SourceHandlingService', false)
            && SourceHandlingService::askHotelIntentIfPending($chatId)) return true;
        if (class_exists('MaxSearchApi')) {
            MaxSearchApi::setStatus($chatId, MaxSearchApi::$statusAi);
        }
        if ($field === 'date' && !empty($options['invalid_period'])) {
            return self::sendText($chatId, 'Уточните, пожалуйста, даты поездки. Напишите обе даты с годом.');
        }
        if ($field === 'date' && class_exists('PendingMonthStore', false)
            && ($choice = PendingMonthStore::get($chatId)['departure_choice'] ?? null)) {
            $from = $choice['from'];
            $to = $choice['to'];
            if ($choice['kind'] === 'undecided') {
                $key = class_exists('SourceHandlingService', false) ? SourceHandlingService::dateChoiceKey($chatId, $choice) : '';
                if ($key !== '') return self::sendPeriodButtons($chatId,$choice,$key,$options);
                if (!empty($options['ambiguous_day'])) {
                    $day = (int)$options['ambiguous_day'];
                    return self::sendText($chatId, "Если подходит вылет только {$day}-го, напишите «Только {$day}». Если это срок поездки, укажите число ночей.\nМожно также написать «Даты поездки», «Любой вылет» или «Позвать менеджера».");
                }
                if (!empty($options['new_period']) || !empty($options['ambiguous_range'])) {
                    return self::sendText($chatId, "Что означают эти даты?\n«Даты поездки» — нужно вылететь $from и вернуться $to.\n«Любой вылет» — можно вылететь в любой день с $from по $to.\nНапишите подходящий вариант или «Позвать менеджера».");
                }
                $duration = !empty($options['duration_answer']) ? (MaxSearchApi::getAiSearchContext($chatId)['nights'] ?? '') : '';
                $intro = $duration !== '' ? "Ночей в отеле — {$duration}. " : '';
                return self::sendText($chatId, $intro."Если нужно вернуться $to, напишите «Даты поездки». Если с $from по $to выбираем день вылета, напишите «Любой вылет». Для помощи — «Позвать менеджера».");
            }
            if ($choice['kind'] === 'trip') {
                [$from,$to] = PendingMonthStore::tripLabels($choice);
                return self::sendText($chatId, "Вылет $from, вернуться нужно $to. Поиск по числу ночей не гарантирует дату прилёта. Чтобы проверить обратный рейс, напишите «Позвать менеджера».");
            }
            $dates = $choice['kind'] === 'either' ? "$from или $to" : "с $from по $to";
            return self::sendText($chatId, "Вылет $dates. Какую дату выберем для первого просмотра на сайте? Если хотите сравнить даты с менеджером, напишите «Позвать менеджера».");
        }
        if ($field === 'city' && empty($options['suppress_departure_suggestion']) && empty($options['unresolved_city']) && empty($options['departure_alternatives'])) {
            require_once __DIR__ . '/DepartureSuggestionService.php';
            require_once __DIR__ . '/DialogueView.php';
            $suggestion = DepartureSuggestionService::forChat($chatId);
            if ($suggestion !== []) return DialogueView::departureSuggestion($chatId, $suggestion);
        }
        // A suggested phrasing can replace ordinary text only after checking
        // actual saved needs. Special clarifications and buttons take precedence.
        $text = self::question($field, $options);
        if (isset($options['sol_input'])) {
            if (($options['sol_field'] ?? '') === $field && isset($options['sol_question'])) {
                require_once __DIR__.'/SolDialogueText.php';
                $text = SolDialogueText::question($field, $options) ?? $text;
            }
            if (!ConversationRecorder::solTurnCurrent($chatId, $options['sol_input'])) return false;
        }
        return IntegrationRegistry::messenger()->send($chatId, $text);
    }

    public static function sendPeriodButtons($chatId, array $period, string $key, array $options=[]): bool
    {
        $from = $period['from'];
        $to = $period['to'];
        $day = (int)($options['ambiguous_day'] ?? 0);
        $duration = !empty($options['duration_answer']) ? (MaxSearchApi::getAiSearchContext($chatId)['nights'] ?? '') : '';
        $intro = $day ? "Если вылет только {$day}-го, напишите «Только {$day}». Если это длительность, укажите число ночей.\n"
            : ($duration !== '' ? "Ночей в отеле — {$duration}.\n" : '');
        return (bool)IntegrationRegistry::messenger()->sendWithButtons($chatId,
            $intro."С $from по $to — это даты поездки или можно вылететь в любой день этого периода?", [
                [['text'=>'Даты поездки','callback_data'=>'hotel_intent_trip:'.$key]],
                [['text'=>'Любой вылет','callback_data'=>'hotel_intent_window:'.$key]],
                [['text'=>'Позвать менеджера','callback_data'=>'source_choice_manager']],
            ]);
    }

    public static function sendForMissing($chatId, array $missing, array $options = []): bool
    {
        $field = (string)($missing[0] ?? '');
        return self::send($chatId, $field, $options);
    }

    /** Explain a known count without changing needs, status or manager ownership. */
    public static function sendUnsupportedChildren($chatId, int $count): bool
    {
        return self::sendText($chatId,
            "Вы указали {$count} детей. Онлайн-подбор поддерживает до 3 детей, поэтому для такого состава нужен подбор с менеджером.\n\nЧтобы подключить менеджера, напишите «Позвать менеджера»."
        );
    }

    public static function sendText($chatId, string $text): bool
    {
        return IntegrationRegistry::messenger()->send($chatId, $text);
    }
}
