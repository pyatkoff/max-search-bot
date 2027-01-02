<?php
require_once __DIR__ . '/IntegrationRegistry.php';
require_once __DIR__ . '/../contracts/OutboundMetadataMessengerInterface.php';

/**
 * Single source of truth for deterministic follow-up questions.
 * Keeps wording and transport out of AI handlers.
 */
class MissingFieldQuestionService
{
    public const DEPARTURE_SUGGESTION = 'Из какого города планируете вылет? Можно выбрать один из этих вариантов или написать другой город.';

    /** The same single-field validation used before sending a rephrased question. */
    public static function asksDeparture(string $text): bool
    {
        if ($text === self::DEPARTURE_SUGGESTION || $text === self::question('city')) return true;
        require_once __DIR__.'/SolDialogueText.php';
        return preg_match('~\b(?:из какого города|из каких городов|откуда)\b.*\b(?:вылет(?:а|еть|аете)?|лететь|полететь|полетите)\b~iu', $text)
            && SolDialogueText::question('city',['sol_field'=>'city','sol_question'=>$text]) !== null;
    }

    /** A fixed return is distinct from a window of possible departures. */
    public static function hasTripDates($chatId): bool
    {
        if (!class_exists('PendingMonthStore', false)) return false;
        $period = PendingMonthStore::get($chatId)['departure_choice'] ?? null;
        if (($period['kind'] ?? '') !== 'trip') return false;
        require_once __DIR__.'/NativeDateService.php';
        return NativeDateService::isTodayOrFuture($period['from']) && NativeDateService::isTodayOrFuture($period['to']);
    }

    public static function question(string $field, array $options = []): string
    {
        if ($field === 'date' && !empty($options['day_only'])) {
            $day = (int)$options['day_only'];
            return "К какому месяцу относится число $day? Напишите дату вылета в формате ДД.ММ.";
        }
        if ($field === 'date' && !empty($options['departure_month'])) {
            $month = $options['departure_month'];
            if (!empty($options['month_only'])) {
                return "Поняла, вылет в $month. Когда удобнее — начало, середина или конец месяца?";
            }
            if (!empty($options['date_later'])) {
                return "Оставим вылет в $month. Число можно уточнить позже. Для сравнения дат напишите «Позвать менеджера».";
            }
            $country = !empty($options['confirmed_country'])
                ? 'Направление — '.htmlspecialchars($options['confirmed_country'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'. ' : '';
            return $country."Вылет в $month. Когда определитесь с днём, напишите число для поиска на сайте.";
        }
        if ($field === 'city' && !empty($options['unresolved_city'])) {
            if (isset($options['city_choices'])) {
                return 'Подскажите, какой город вылета вы имели в виду — '.implode(' или ', $options['city_choices']).'?';
            }
            if (isset($options['airport_code'])) {
                $city = $options['airport_city'] ?? null;
                $broader = $city ? ' Если подойдёт любой аэропорт города, напишите «'.$city.'».' : '';
                return 'Для проверки вылета именно из аэропорта '.$options['airport_code'].' напишите «Позвать менеджера».'.$broader;
            }
        }
        if ($field === 'city' && (!empty($options['departure_choices']) || !empty($options['flexible_departure']))) {
            $cities = htmlspecialchars(implode(', ', $options['departure_choices'] ?? []), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if (!empty($options['flexible_departure'])) {
                $intro = $cities === '' ? 'Поняла, по городу вылета нет предпочтений.' : "Среди этих городов нет предпочтений — $cities.";
                return $intro.' Чтобы сравнить вылеты с учётом дороги до аэропорта, напишите «Позвать менеджера». '
                    .'Для самостоятельного поиска на сайте нужен один город.';
            }
            return "Варианты вылета — $cities. Для первого поиска на сайте нужен один город. С какого начнём? "
                .'Чтобы сравнить все варианты, напишите «Позвать менеджера».';
        }
        if ($field === 'city' && !empty($options['known_departure'])) {
            $city = htmlspecialchars($options['known_departure'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            return "Какой город вылета проверить первым? Напишите «{$city}» или полное название другого города.";
        }
        if ($field === 'adults' && !empty($options['ask_party'])) {
            $duration = !empty($options['ask_nights']) ? ' и на сколько ночей' : '';
            $prefix = !empty($options['clarify_count']) ? 'Уточните, пожалуйста, к чему относится число. ' : '';
            return $prefix."Сколько взрослых и детей поедет$duration? Если будут дети, укажите их возраст на момент поездки.";
        }
        if ($field === 'country' && !empty($options['destination_list'])) {
            return 'С какого направления начнём поиск?';
        }
        if ($field === 'country' && !empty($options['destination_alternatives'])) {
            return 'Какое из двух направлений проверить первым? Напишите название.';
        }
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
            'nights' => match (true) {
                !empty($options['days_only']) => 'Вы указали срок поездки в днях. Сколько ночей нужно в отеле? Напишите, например, «6 ночей».',
                !empty($options['unsupported_format']) => 'Не получилось прочитать диапазон ночей: в нём есть буква. Подтвердите количество ночей цифрами, например «7» или «7-9».',
                !empty($options['split_nights']) => 'Сколько из этих ночей вы проведёте в отеле? Напишите одно число без учёта ночей в дороге.',
                !empty($options['trip_dates']) => 'Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.',
                default => 'На сколько ночей планируете поездку?',
            },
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
        if ($field === 'adults' && class_exists('RuntimeStorage', false) && RuntimeStorage::usesMysql()
            && ($total = MaxSearchApi::getSavedData($chatId)['_pending_party_total'] ?? null)) {
            if (isset($options['sol_input']) && !ConversationRecorder::solTurnCurrent($chatId,$options['sol_input'])) return false;
            $limits = !empty($options['party_limits'])
                ? 'Онлайн можно искать для 1–6 взрослых и до 3 детей. Для другого состава напишите «Позвать менеджера». ' : '';
            return self::sendText($chatId, $limits."Всего туристов — $total. Сколько из них взрослых?");
        }
        if ($field === 'date' && !empty($options['invalid_period'])) {
            return self::sendText($chatId, 'Уточните, пожалуйста, даты поездки. Напишите обе даты с годом.');
        }
        $pending = $field === 'date' && class_exists('PendingMonthStore', false) ? PendingMonthStore::get($chatId) : [];
        if ($field === 'date' && !empty($options['unclear_arrival'])) {
            return self::sendText($chatId, 'Уточните, пожалуйста, дату вылета и дату возвращения домой. Напишите обе даты с месяцем или «Позвать менеджера».');
        }
        if ($choice = $pending['departure_choice'] ?? null) {
            $from = $choice['from'];
            $to = $choice['to'];
            if ($choice['kind'] === 'undecided') {
                $key = class_exists('SourceHandlingService', false) ? SourceHandlingService::dateChoiceKey($chatId, $choice) : '';
                if ($key !== '') return self::sendPeriodButtons($chatId,$choice,$key,$options);
                if (!empty($options['restated_start'])) {
                    return self::sendText($chatId, "Если вылет $from, укажите дату возврата, например «Возврат {$to}». Если подходит любой день с $from по $to, напишите «Любой вылет».");
                }
                if (!empty($options['possible_option'])) {
                    return self::sendText($chatId, self::periodHint($choice,$options['possible_option'],'напишите')
                        .' Для помощи напишите «Позвать менеджера».');
                }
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
            if ($choice['kind'] === 'window') {
                if (!empty($options['repeat_window'])) {
                    return self::sendText($chatId, "Сохранила весь период с $from по $to. Чтобы сравнить все даты, напишите «Позвать менеджера». Для первого просмотра на сайте укажите день и месяц вылета.");
                }
                return self::sendText($chatId, "Подходит вылет в любой день с $from по $to. Для первого просмотра на сайте выберите одну дату. Чтобы сравнить весь период, напишите «Позвать менеджера».");
            }
            $dates = "$from или $to";
            return self::sendText($chatId, "Вылет $dates. Какую дату выберем для первого просмотра на сайте? Если хотите сравнить даты с менеджером, напишите «Позвать менеджера».");
        }
        if (!empty($pending['month']) && empty($pending['requires_clarification'])
            && empty($options['flexible_month']) && empty($options['ambiguous_range']) && empty($options['ambiguous_months'])
            && $pending['year'] * 100 + $pending['month'] >= (int)date('Ym')) {
            $months = [1=>'январе','феврале','марте','апреле','мае','июне','июле','августе','сентябре','октябре','ноябре','декабре'];
            $options['departure_month'] = $months[$pending['month']];
            unset($options['sol_question']);
        }
        if ($field === 'nights') $options['trip_dates'] = self::hasTripDates($chatId);
        $proposal = null;
        if (class_exists(ConversationRecorder::class,false) && method_exists(ConversationRecorder::class,'takeSolText')) {
            require_once __DIR__.'/SolDialogueText.php';
            $options = SolDialogueText::followUp($chatId, $field, $options);
            if ($options === null) return false;
            if (isset($options['sol_input'])) $proposal = SolDialogueText::question($field, $options);
        }
        if ($field === 'city' && empty($options['suppress_departure_suggestion']) && empty($options['unresolved_city']) && empty($options['departure_alternatives'])) {
            require_once __DIR__ . '/DepartureSuggestionService.php';
            require_once __DIR__ . '/DialogueView.php';
            $suggestion = DepartureSuggestionService::forChat($chatId);
            if ($suggestion !== []) {
                if (isset($options['sol_input']) && !ConversationRecorder::solTurnCurrent($chatId,$options['sol_input'])) return false;
                return DialogueView::departureSuggestion($chatId, $suggestion, $proposal, $options['sol_input'] ?? null);
            }
        }
        // A suggested phrasing can replace ordinary text only after checking
        // actual saved needs. Special clarifications and buttons take precedence.
        $text = $proposal ?? self::question($field, $options);
        if (isset($options['sol_input'])) {
            if (!ConversationRecorder::solTurnCurrent($chatId, $options['sol_input'])) return false;
            if (!empty($options['destination_list']) && in_array($field, ['adults','children','child_ages','nights'], true)) {
                ConversationRecorder::expectDestinationQuestion($chatId, $options['sol_input'], $text);
            }
        }
        if ($field === 'adults' && !empty($options['confirmed_resort'])) {
            $place = htmlspecialchars($options['confirmed_resort'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $text = "Место отдыха — $place. ".$text;
        }
        if (isset($options['sol_input']) && method_exists(ConversationRecorder::class,'expectSolReply')
            && AiInvocationService::solDialogueEligible($chatId)) {
            ConversationRecorder::expectSolReply($chatId,$options['sol_input'],$text,
                $proposal !== null ? 'sol_question' : 'local_fallback');
        }
        return IntegrationRegistry::messenger()->send($chatId, $text);
    }

    private static function periodHint(array $period, int $option, string $action): string
    {
        return $option === 1
            ? "Если нужно вылететь {$period['from']} и вернуться {$period['to']}, вместо цифры $action «Даты поездки»."
            : "Если можно вылететь в любой день с {$period['from']} по {$period['to']}, вместо цифры $action «Любой вылет».";
    }

    public static function sendPeriodButtons($chatId, array $period, string $key, array $options=[]): bool
    {
        $from = $period['from'];
        $to = $period['to'];
        $day = (int)($options['ambiguous_day'] ?? 0);
        $duration = !empty($options['duration_answer']) ? (MaxSearchApi::getAiSearchContext($chatId)['nights'] ?? '') : '';
        $intro = $day ? "Если вылет только {$day}-го, напишите «Только {$day}». Если это длительность, укажите число ночей.\n"
            : ($duration !== '' ? "Ночей в отеле — {$duration}.\n" : '');
        $text=!empty($options['possible_option'])
            ? self::periodHint($period,$options['possible_option'],'нажмите')
            : $intro."С $from по $to — это даты поездки или можно вылететь в любой день этого периода?";
        $buttons=[
            [['text'=>'Даты поездки','callback_data'=>'hotel_intent_trip:'.$key]],
            [['text'=>'Любой вылет','callback_data'=>'hotel_intent_window:'.$key]],
            [['text'=>'Позвать менеджера','callback_data'=>'source_choice_manager']],
        ];
        $messenger=IntegrationRegistry::messenger();
        // Local mirror only. The model never sees the period key or its fingerprint.
        return $messenger instanceof OutboundMetadataMessengerInterface
            ? $messenger->sendWithButtonsAndMetadata($chatId,$text,$buttons,['period_button_hash'=>hash('sha256',$key)])
            : $messenger->sendWithButtons($chatId,$text,$buttons);
    }

    /** Keep the destination open until a single country is needed for search. */
    public static function destinationListPrompt($chatId, array $missing): array
    {
        $shared = array_intersect($missing, ['city','adults','children','child_ages','nights']);
        $field = reset($shared) ?: 'country';
        $trip = self::hasTripDates($chatId);
        return [$field, [
            'destination_list'=>true, 'trip_dates'=>$trip,
            'ask_party'=>in_array('children', $shared, true),
            'ask_nights'=>in_array('nights', $shared, true) && !$trip,
        ]];
    }

    public static function sendForDestinationList($chatId, array $missing, ?string $input): bool
    {
        [$field, $options] = self::destinationListPrompt($chatId, $missing);
        return self::send($chatId, $field, $options + ['sol_input'=>$input]);
    }

    public static function sendForMissing($chatId, array $missing, array $options = []): bool
    {
        $field = (string)($missing[0] ?? '');
        if ($field === 'country' && !empty($options['destination_list'])) {
            return self::sendForDestinationList($chatId, $missing, $options['sol_input'] ?? null);
        }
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
