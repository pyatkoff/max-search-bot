<?php
declare(strict_types=1);

/** Customer wording only. No state changes, parameter inference or model metadata. */
final class SolDialogueText
{
    public static function needsAnswer(string $text): bool
    {
        return preg_match('/[?？]|\b(?:ли|как|какие|какой|какая|сколько|где|есть|подскажите)\b/iu',$text) === 1;
    }

    /** Explicit request for offers, not a question about a hotel feature. */
    public static function asksForOffer(string $text): bool
    {
        if (preg_match('/\b(?:не надо|не нужно|не хочу|не хотим|не подбирайте|не предлагайте|не считайте|отмена)\b/iu',$text)) return false;
        // A whole request for a low-cost package, optionally completing the
        // nights question. "Что есть" alone could be about the hotel buffet.
        $meal = '(?:вс[её]\s+включено|«вс[её]\s+включено»)';
        if (preg_match('/\A(?:(.{1,56}\s+ноч(?:ь|и|ей))[,.]?\s+)?(?:а\s+)?(?:'
            .'что\s+есть\s+из\s+(?:недорогих|бюджетных)\s+туров(?:\s+на\s+'.$meal.')?'
            .'|что\s+есть\s+не\s?дорого\s+на\s+'.$meal
            .'|не\s?дорого\s+и\s+'.$meal.',?\s+есть\s+что'
            .')\s*[?？!.]?\z/iu', trim($text), $ask)) {
            if (!isset($ask[1])) return true;
            require_once __DIR__.'/NightsParser.php';
            return NightsParser::parse($ask[1]) !== '';
        }
        return preg_match('/\b(?:(?:какие|есть|предложите|покажите|пришлите)\s+(?:есть\s+|ли\s+)?варианты\b(?=\s*(?:[?!.]|$|туров\b))'
            .'|(?:подберите|предложите|покажите|рассчитайте|посчитайте)\s+(?:(?:нам|мне)\s+)?(?:тур(?:ы)?|стоимость)'
            .'|какие\s+(?:есть\s+)?туры|что\s+(?:можете\s+)?предложи(?:те|ть)|сколько\s+(?:будет\s+стоить|стоит|выйдет)\s+тур)\b/iu',$text) === 1;
    }

    /** A general question, never a request to book or a question about specific terms. */
    public static function asksHowToBuy(string $text): bool
    {
        return preg_match('/\A(?:а\h+)?как\h+(?:(?:можно\h+)?(?:купить|забронировать)\h+(?:этот\h+)?тур'
            .'|проходит\h+покупка(?:\h+тура)?)\h*[?？.]?\z/iu', trim($text)) === 1;
    }

    /** Complete a locally parsed turn using the same customer model. Never
     * apply parameters from this call. Buttons, errors and disambiguation
     * protocols are rendered by their technical owners. */
    public static function followUp($chatId, string $field, array $options): ?array
    {
        if (!is_callable([AiInvocationService::class,'solDialogueEligible'])
            || !AiInvocationService::solDialogueEligible($chatId)) return $options;
        $input = $options['sol_input'] ?? ConversationRecorder::solInputId($chatId);
        if ($input === null || !ConversationRecorder::solTurnCurrent($chatId,$input)) return null;
        $options['sol_input'] = $input;
        foreach (['destination_list','ask_party','destination_alternatives','departure_alternatives',
            'unresolved_city','flexible_departure','departure_choices','known_departure','country_help',
            'month_only','departure_month','flexible_month','ambiguous_range','ambiguous_months',
            'unsupported_format','split_nights','trip_dates','days_only'] as $protocol) {
            if (!empty($options[$protocol])) {
                unset($options['sol_question']);
                return $options;
            }
        }
        if (isset($options['sol_question'])) return $options;
        $text = ConversationRecorder::takeSolText($chatId,$input);
        if ($text === null) return $options;
        $current = MaxSearchApi::getAiSearchContext($chatId);
        $expected = $field === 'budget' ? '' : $field;
        if ((MaxSearchApi::getAiMissingFields($chatId)[0] ?? '') !== $expected) return $options;
        $current['_ask_only'] = $field;
        if ($field === 'date' && !empty($options['day_only'])) $current['_ask_month'] = true;
        try {
            $answer = AiInvocationService::invoke('SHORT_AI',$chatId,$text,$current);
        } catch (Throwable $ignored) {
            $answer = [];
        }
        if (!ConversationRecorder::solTurnCurrent($chatId,$input)
            || (MaxSearchApi::getAiMissingFields($chatId)[0] ?? '') !== $expected) return null;
        if (($answer['sol_dialogue'] ?? false) === true && empty($answer['_error'])
            && in_array($answer['intent'] ?? '', ['search','correction'], true)
            && ($answer['question_field'] ?? null) === $field && is_string($answer['question'] ?? null)) {
            $options['sol_field'] = $field;
            $options['sol_question'] = $answer['question'];
        }
        return $options;
    }

    public static function question(string $field, array $options): ?string
    {
        if (($options['sol_field'] ?? null) !== $field || !is_string($options['sol_question'] ?? null)
            || ($field === 'city' && (!empty($options['unresolved_city']) || !empty($options['departure_alternatives'])))
            || ($field === 'nights' && !empty($options['days_only']))
            || ($field === 'date' && (!empty($options['month_only']) || !empty($options['flexible_month'])
                || !empty($options['ambiguous_range']) || !empty($options['ambiguous_months'])))
            || !empty($options['unsupported_format'])) return null;

        // Pure questions: no quoted values, extra needs, promises, prices or
        // unsupported recap. The field label alone is not evidence of the text.
        $topic = match ($field) {
            'city' => 'город(?:а|ов)?|откуда',
            'country' => 'куда|стран(?:а|у|е|ы)|направлени[ея]',
            'adults' => 'взрослых|взрослые',
            'children' => 'дет(?:и|ей|ьми)|реб[её]нок|реб[её]нка',
            'child_ages' => 'лет|возраст[ае]?',
            'nights' => 'ноч(?:ь|и|ей)',
            'date' => 'когда|дат[ауые]|числ[оа]|период',
            'budget' => 'бюджет',
            default => null,
        };
        $text = trim($options['sol_question']);
        if ($field === 'date' && !empty($options['day_only'])) {
            if (!preg_match('/\bмесяц(?:у|е|а)?\b/iu',$text)) return null;
            $topic = 'месяц(?:у|е|а)?';
        }
        if (!$topic || strlen($text) > 360
            || !preg_match('/\A(?:(?:Спасибо(?: за уточнение)?|Поняла?|Хорошо|Отлично)[.!] +)?[а-яё][а-яё ,—–-]+\?\z/iuD', $text)
            || !preg_match('/\b(?:'.$topic.')\b/iu', $text)) return null;
        $common = 'спасибо|уточнение|поняла?|хорошо|отлично|уточню|уточните|подскажите|пожалуйста|ещ[её]|'
            .'а|и|вы|вас|вам|ваш(?:а|ей)?|с|вами|из|на|для|за|в|к|по|ли|или|у|от|сколько|како[йем]|какого|какую|какая|какие|'
            .'удобн(?:о|ее)|хотите|предпочитаете|сможете|планируете|подойд[её]т|подойдут|рассматриваете|выберем|'
            .'поехать|отдохнуть|поездк[ауеи]|отдыха?|полететь|лететь|вылет(?:а|еть)?|поед(?:ет|ут|ете)|ед(?:ут|ете)|'
            .'полет(?:ит|ят|ите)|буд(?:ет|ут|ете)|нужно|ориентировочно|примерно|примерн(?:ую|ая|ые)|туристов|тур[ае]?';
        if ($field === 'budget') {
            if (!preg_match('/\b(?:общий|на всех|всю поездку)\b/iu',$text)) return null;
            $common .= '|общий|всех|всю|ориентироваться|ориентируетесь|группу|семью';
        }
        if ($field === 'city') $common .= '|вылетаете';
        if ($field === 'child_ages') $common .= '|детям|детей|реб[её]нку|реб[её]нка|момент|каждому';
        if ($field === 'nights') $common .= '|отеле|провести';
        if ($field === 'date') $common .= '|ориентировочн(?:ую|ая|ые)|начать|вылетаете|какому|каком|относится|это|число';
        foreach (preg_split('/[ ,.!?—–-]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            if (!preg_match('/\A(?:'.$common.'|'.$topic.')\z/iuD', $word)) return null;
        }
        return $text;
    }

    /** A hotel fact may be quoted only as a complete extract of this post. */
    public static function reply(
        string $text, bool $stopped, string $userText, string $postText = '', bool $withFallback = true
    ): string {
        $text = trim($text);
        if ($stopped) {
            return preg_match('/\A(?:Хорошо|Поняла?|Договорились|Спасибо)(?:, (?:поняла?|спасибо))?[.!]?(?: (?:Остановимся|Не буду беспокоить|Можно вернуться к подбору позже)\.)?\z/iuD', $text)
                ? $text : 'Хорошо.';
        }

        $verify = ' Чтобы проверить условия, напишите «Позвать менеджера».';
        $safe = preg_match('/цен[аыуе]|стоит|стоимост|поч[её]м|сколько.+(?:тур|выйдет)/iu',$userText)
            ? 'Актуальную цену на ваши даты нужно уточнить у туроператора.'
            : 'У меня нет подтверждённых данных об этих условиях.';
        $fallback = $withFallback ? $safe.$verify : '';
        if ($withFallback && self::asksHowToBuy($userText)) {
            $fallback = 'Попросите менеджера проверить выбранный вариант, даты, состав группы, наличие мест и полную цену со всеми сборами и дополнительными расходами. '
                .'Затем сверьте договор и условия отмены. Дождитесь ответа туроператора и проверьте документы на поездку.';
        }
        if (!self::plain($text)) return $fallback;
        // A conversational turn has no receipt from search, inventory,
        // checkout or a manager. Only their owners may report an outcome.
        if (preg_match('/\b(?:наш(?:ла|ли|ёл)|подобрал[аи]?|проверил[аи]?|оформил[аи]?|запустил[аи]?|сохранил[аи]?|изменил[аи]?|'
            .'проверю|подберу|пришлю|отправлю|подтверждаю|гарантирую)\b|'
            .'(?:поиск|подборк|вариант|тур[ыа]?|ссылк|расч[её]т)\w*\h+(?:уже\h+)?(?:готов|сформирован|выполнен|запущен|найден|заверш[её]н|есть)|'
            .'(?:готов[аы]?|найден[аы]?)\h+(?:тур|подборк|вариант|ссылк)|'
            .'(?:стоимость|цена)\h+(?:уже\h+)?(?:окончательн|фиксирован|актуальн|составляет|включает)|'
            .'менеджер\h+(?:уже\h+)?(?:в\h+чат|на\h+связи|принял|видит|получил|работает)|'
            .'(?:рейс|вылет|чартер)\w*\h+(?:точно\h+)?(?:есть|нет|выполня|запланирован)|'
            .'(?:нет|есть)\h+(?:прям\w+\h+)?(?:рейс|чартер|вылет|тур[ыа]?\b)|'
            .'(?:нажмите|перейдите|откройте)\h+(?:на\h+)?(?:кнопк|ссылк|«)/iu',$text)) return $fallback;

        if (preg_match('/\AВ публикации указано[:,]? (?:«([^»]+)»|([^«»]+?))\.?\z/iuD', $text, $quote)) {
            $fact = trim($quote[1] !== '' ? $quote[1] : $quote[2], " .");
            // Do not turn a substring of a negation or conditional into a fact.
            if ($fact === '' || !preg_match('/(?:\A|[.!?\n])\h*(?:[-•]\h*)?'.preg_quote($fact,'/').'(?=\h*(?:[.!?\n]|\z))/iu', $postText)) return $fallback;
            return $text;
        }
        if ($postText !== '' && preg_match('/\AВ публикации нет информации (?:о|об) (бассейн|питан|пляж|трансфер|аквапарк|анимаци|детск|номер|сервис|услуг)[а-яё -]{0,40}\.\z/iuD', $text, $unknown)
            && !preg_match('/'.preg_quote($unknown[1],'/').'/iu',$postText)) return $text.$verify;
        // A feature not listed in a vocabulary still needs evidence.
        if (preg_match('/\b(?:есть ли|имеется ли|включ[её]н|входит ли|в номере|в отеле|кондиционер)\b/iu',$userText)
            && !preg_match('/\A(?:Нужно|Стоит|Лучше|Можно)\h+(?:уточнить|проверить|сверить)\b[^.!?]+\.\z/iu',$text)) return $fallback;
        // A bare "yes" is also a claim when the tourist named the feature.
        if (preg_match('/публикаци|в посте|бассейн|аквапарк|пляж|трансфер|питани|вс[её] включено|завтрак|анимаци|детский клуб|wi-?fi|вай-?фай|в отеле есть/iu',
            $text."\n".$userText)) return $fallback;
        return $text;
    }

    private static function plain(string $text): bool
    {
        // Block links, amounts, contact details, service fields, ratings and
        // unsupported claims about availability, handoff or action taken.
        return strlen($text) <= 1200 && substr_count($text,'?') <= 1
            && preg_match('/\A[\p{L} ,.!?…«»():—–\n-]{1,560}\z/uD',$text) === 1
            && preg_match('/[а-яё]/iu',$text) === 1
            && preg_match('/\p{L}\.\p{L}|приоритет|вероятност|оценк[аиу] (?:заявки|лида|покупки)|рейтинг клиента|'
                .'прогноз|инструкци|служебн|системн|промпт|черновик|priority|purchase|assessment|manager|intent|'
                .'брон[ьи]|заброн|заявк|оплат|гаранти|переда[лмн]|передаю|передад|отправ[ил]|подключ[иеё]|пригла[сш]|'
                .'\b(?:перевод|перевести|переведите|переводите|перечислите|перечисляйте|внесите|вносите|пришлите)\b'
                .'.{0,48}\b(?:на\s+карту|деньг|сумм|плат[её]ж|аванс|задат|средств|депозит|взнос)|'
                .'\b(?:заплатите|платите)\b|(?:данные|номер)\s+карты\b|'
                .'\b(?:тур|заказ|договор)\s+(?:уже\s+)?оформлен\b|\bоформил[аи]?\s+(?:вам\s+)?тур\b|'
                .'мест[ао]\s+(?:точно\s+)?есть|мест[ао]\s+свободн|наличие подтверж|евро|доллар|валют|свободн(?:ые|ый) номер|'
                .'перезвон|свяжется|ответит|напишет|подтвержд[её]н|есть места|места есть|в наличии|'
                .'доступ(?:ен|на|ны|но)\b|рубл|тысяч|миллион|бесплатн|парол|паспорт|реквизит|телефон|код из/iu',$text) === 0;
    }
}
