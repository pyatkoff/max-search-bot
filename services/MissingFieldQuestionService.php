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
                return self::sendText($chatId, "Вам нужно вылететь $from и вернуться $to или можно вылететь в любой день с $from по $to?");
            }
            if ($choice['kind'] === 'trip') {
                [$from,$to] = PendingMonthStore::tripLabels($choice);
                return self::sendText($chatId, "Вылет $from, вернуться нужно $to. Поиск по числу ночей не гарантирует дату прилёта. Чтобы проверить обратный рейс, напишите «Позвать менеджера».");
            }
            $dates = $choice['kind'] === 'either' ? "$from или $to" : "с $from по $to";
            return self::sendText($chatId, "Вылет $dates. Какую дату выберем для первого просмотра на сайте? Если хотите сравнить даты с менеджером, напишите «Позвать менеджера».");
        }
        if ($field === 'city' && class_exists(WaitingTripUpdates::class, false)
            && WaitingTripUpdates::returningWithUnresolvedCity($chatId)) {
            return self::sendText($chatId, 'Указанный город вылета остался в переписке. Для него нужен подбор с менеджером. Если готовы вылететь из другого города, напишите его для онлайн-поиска.');
        }
        if ($field === 'city' && empty($options['suppress_departure_suggestion']) && empty($options['unresolved_city']) && empty($options['departure_alternatives'])) {
            require_once __DIR__ . '/DepartureSuggestionService.php';
            require_once __DIR__ . '/DialogueView.php';
            $suggestion = DepartureSuggestionService::forChat($chatId);
            if ($suggestion !== []) return DialogueView::departureSuggestion($chatId, $suggestion);
        }
        return IntegrationRegistry::messenger()->send($chatId, self::question($field, $options));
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
