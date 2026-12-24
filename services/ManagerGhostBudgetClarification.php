<?php
declare(strict_types=1);

require_once __DIR__.'/BudgetParser.php';
require_once __DIR__.'/DateParser.php';
require_once __DIR__.'/DateNoiseGuard.php';

/** Correct unsupported budget terms in a private draft. Never change the stored search budget. */
final class ManagerGhostBudgetClarification
{
    private const MONEY = '~бюджет|сумм|тыс|руб|доллар|евро|валют|тенге|юан|дирхам|млн|[₽$€₸]'
        . '|\b(?:rub|usd|eur|kzt|aed|на (?:человека|всех|одного|каждого)|с каждого|\d{5,}|\d{1,3}(?:\h\d{3})+)\b~iu';

    public static function correct(array $context, int $input, array $proposal): ?array
    {
        $state = $context['ghost_trip_state'] ?? [];
        if (empty($proposal['should_draft']) || !in_array($proposal['next_action'], ['prepare_selection','clarify'], true)
            || !empty($proposal['manager_promises']) || !empty($proposal['checks'])
            || ($context['as_of_message_id'] ?? null) !== $input || ($context['history_incomplete'] ?? true)
            || ($context['media_unread'] ?? true) || ($context['selections_link_unread'] ?? true)
            || !empty($context['manager_promises']) || !empty($context['request_profile'])
            || !empty($context['working_selection']) || !empty($context['selection_snapshots'])
            || !empty($state['sent_card_message_ids']) || !empty($state['sent_link_message_ids'])
            || !in_array($state['crm_stage'] ?? '', ['new','clarifying','working'], true)) return null;

        $messages = $context['messages'];
        $last = array_pop($messages);
        $boundary = (int)($state['boundary_message_id'] ?? 0);
        if (($last['id'] ?? null) !== $input || $input <= $boundary || $last['sender_type'] !== 'customer'
            || ($last['event_type'] ?? 'message') !== 'message' || !empty($last['text_truncated'])
            || !empty($last['links_redacted']) || !empty($last['media_unread'])) return null;

        $text = trim($last['text']);
        $short = BudgetParser::unitlessCeiling($text);
        $recap = self::recap($proposal['draft']);
        if (!$short && $recap === null) {
            return self::earlierTotal($messages,$last,$boundary,$proposal);
        }
        // With prior monetary context or a correction, leave reconciliation to the full dialogue.
        foreach ($messages as $row) {
            if ($row['id'] >= $input || !empty($row['text_truncated'])) return null;
            if (in_array($row['sender_type'], ['customer','manager'], true)
                && preg_match(self::MONEY,$row['text'])) return null;
        }
        $ask = end($messages);
        $choice = $ask && $ask['id'] > $boundary && $ask['sender_type'] === 'ai'
            && preg_match('~бюджет~iu',$ask['text']) && preg_match('~на всех~iu',$ask['text'])
            && preg_match('~на (?:человека|одного)~iu',$ask['text']);
        $ids = $choice ? [$ask['id'],$input] : [$input];
        if ($short) {
            if ($short['amount'] < 10
                || ($choice && preg_match('~числ|дат[аыуе]|ноч[ье]|когда|вернут~iu',$ask['text']))
                || (!$choice && !self::afterBudgetButton($messages,$boundary))) return null;
            $askCity = true;
            foreach ($context['request_state']['geography'] ?? [] as $fact) {
                if (($fact['message_id'] ?? 0) > $boundary && $fact['message_id'] <= $input
                    && empty($fact['question']) && empty($fact['clarify'])
                    && (!empty($fact['departure_city']) || !empty($fact['departure_airport']))) $askCity = false;
            }
            return self::scaledAmount($short,$proposal,$ids,$askCity);
        }
        // A bare number is not money without an immediately preceding budget question.
        if ($choice && preg_match('~\A[1-9]\d{3,6}\z~D',$text)) $text = 'Бюджет '.$text;
        $parsed = BudgetParser::parse($text);
        $terms = $parsed['changes'] ?? [];
        if (empty($parsed['only_budget']) || ($terms['budget.max'] ?? null) !== $recap) return null;
        $currency = !isset($terms['budget.currency']);
        $basis = !isset($terms['budget.basis']) && ($choice || $currency);
        if (!$currency && !$basis) return null;

        $draft = $currency
            ? ($basis ? 'В какой валюте указан бюджет и это сумма на всех или на человека?' : 'В какой валюте указан бюджет?')
            : 'Это бюджет на всех или на человека?';
        return self::clarify($proposal,$draft,$ids);
    }

    private static function clarify(array $proposal,string $draft,array $ids): array
    {
        $proposal['draft'] = $draft;
        $proposal['next_action'] = 'clarify';
        $proposal['reason'] = 'Уточнить только недостающие условия бюджета.';
        $proposal['evidence_message_ids'] = $ids;
        return $proposal;
    }

    /** Only recognize navigation out of the optional budget prompt. No terms cross the callback. */
    private static function afterBudgetButton(array $messages,int $boundary): bool
    {
        $button = false;
        foreach (array_reverse($messages) as $row) {
            if ($row['id'] > $boundary) {
                if ($row['sender_type'] !== 'ai' || str_contains($row['text'],'?')) return false;
            } elseif ($row['id'] === $boundary) {
                if ($row['sender_type'] !== 'customer' || ($row['event_type'] ?? '') !== 'callback'
                    || !preg_match('~\A(?:нажата кнопка:\h*)?show_tours\z~iuD',$row['text'])) return false;
                $button = true;
            } else {
                return $button && $row['sender_type'] === 'ai' && preg_match('~бюджет~iu',$row['text'])
                    && preg_match('~на (?:человека|одного)~iu',$row['text']);
            }
        }
        return false;
    }

    private static function scaledAmount(array $short,array $proposal,array $ids,bool $askCity): ?array
    {
        $pattern = '~\A(?:(?:понял[аи]?|принял[аи]?|хорошо)[,:.!] )?(?:бюджет )?до ([1-9]\d{1,2} ?000) *(?:₽|рублей|руб\.?|rub)'
            .' (?:на|за) (?:всех|двоих|троих|четверых|человека)\.'
            .'(?: ((?:из какого города|откуда)(?: вам)?(?: удобно| удобнее| планируете| хотите| будет удобно)?'
            .' (?:вылетать|вылететь|лететь|вылет)\?))?\z~iuD';
        if (!preg_match($pattern,preg_replace('~\s+~u',' ',trim($proposal['draft'])),$m)
            || (int)str_replace(' ','',$m[1]) !== $short['amount'] * 1000) return null;
        $draft = 'Уточните, пожалуйста, полную сумму и валюту.';
        if (!isset($short['basis'])) $draft .= ' Это бюджет на всех или на человека?';
        return self::clarify($proposal,$draft.($askCity && isset($m[2]) ? ' '.$m[2] : ''),$ids);
    }

    /** Compare months without filling in years or treating destinations as dates. */
    private static function months(string $text,bool $dateOnly=false): array
    {
        $months = [];
        if ($dateOnly && preg_match('~[^\p{L}\d\s.,/–—-]~u',$text)) return [];
        preg_match_all('~\p{L}+~u',$text,$words);
        foreach ($words[0] as $word) {
            if (DateNoiseGuard::isMonthWord($word)) $months[DateParser::detectMonth($word)['month']] = true;
            elseif ($dateOnly && !preg_match('~\A(?:вылет|вылететь|в|с|со|по|до|и|или|примерно|промежутке|начале|конце|середине|числа|года|г)\z~iuD',$word)) return [];
        }
        preg_match_all('~\b(\d{1,2})[./](\d{2})\b~u',$text,$dates,PREG_SET_ORDER);
        foreach ($dates as $date) {
            if (!checkdate((int)$date[2],(int)$date[1],2000)) return [];
            $months[(int)$date[2]] = true;
        }
        return array_keys($months);
    }

    /** A date follow-up can trigger an itinerary recap of a previously stated group total. */
    private static function earlierTotal(array $messages,array $last,int $boundary,array $proposal): ?array
    {
        if ($proposal['next_action'] !== 'prepare_selection' || str_contains($last['text'],'?')
            || preg_match(self::MONEY,$last['text'])) return null;
        $amount = '([1-9]\d{1,2}\h?\d{3})';
        $basis = '(?:на|за)\h+(двоих|троих|четверых)';
        $summary = '~\A((?:понял[аи]?|принял[аи]?|хорошо)[,:.!]\h+вылет из [^?.!]{3,150}\. '
            .'На \S+ ноч(?:ь|и|ей), [^?.!]{1,130}), до '.$amount.'\h*(?:₽|рублей|rub)\h+'.$basis.'[.!]?\z~iuD';
        if (!preg_match($summary,trim($proposal['draft']),$recap) || preg_match(self::MONEY,$recap[1])
            || preg_match('~если|цен[ауые]|стоим|провер|подбер|оплат|найд|брон|подтвер|вариант|поищ|гарант|мест[оа]|наличи|обеща|\bесть\b|свобод~iu',$recap[1])) return null;
        $months = self::months($last['text'],true);
        if (!$months || $months !== self::months($recap[1])) return null;
        $party = mb_strtolower($recap[3],'UTF-8');
        $adults = ['двоих'=>'2|два|двое|двух', 'троих'=>'3|три|трое|тр[её]х', 'четверых'=>'4|четыре|четверо|четыр[её]х'];
        if (!preg_match('~\b(?:'.$party.'|'.$adults[$party].')\h+взросл~iu',$recap[1])
            || preg_match('~реб[её]н|дет[иеья]~iu',$recap[1])) return null;

        $clause = '~\bбюджет\h*:?\h*(?:до|максимум|не более)\h+'.$amount.'\h+'.$basis.'[.!]?\s*\z~iuD';
        $revision = '~передум|изменил|поменя|вместо|теперь|отмен|увелич|уменьш|сниз|друг(?:ая|ой) поездк|\bдо\h*\d{3}\b~iu';
        if (preg_match($revision,$last['text'])) return null;
        $source = null;
        foreach ($messages as $row) {
            if ($row['id'] >= $last['id'] || !empty($row['text_truncated']) || !empty($row['media_unread'])
                || !empty($row['links_redacted']) || $row['sender_type'] === 'manager') return null;
            if ($source !== null && $row['sender_type'] === 'customer' && preg_match($revision,$row['text'])) return null;
            if (!preg_match(self::MONEY,$row['text'])) continue;
            if ($source !== null || $row['id'] <= $boundary || $row['sender_type'] !== 'customer'
                || !preg_match($clause,$row['text'],$terms,PREG_OFFSET_CAPTURE)
                || preg_match(self::MONEY,substr($row['text'],0,$terms[0][1]))
                || preg_match('~\?|\b(?:если|пример|например|допустим|раньше|был|вместо)\b|\b(?:не|или)\h+бюджет~iu',$row['text'])
                || preg_replace('~\h~u','',$terms[1][0]) !== preg_replace('~\h~u','',$recap[2])
                || mb_strtolower($terms[2][0],'UTF-8') !== $party) return null;
            $source = $row['id'];
        }
        if ($source === null) return null;
        // Matching months do not establish the model's date, route, duration or fare.
        return self::clarify($proposal,'В какой валюте указан бюджет на '.$party.'?',[$source,$last['id']]);
    }

    /** Match a single affirmative recap, never a confirmation question or a substantive answer. */
    private static function recap(string $text): ?int
    {
        $place = '\p{L}[\p{L}-]{1,30}';
        $date = '\d{1,2} (?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?: \d{4}(?: года)?)?';
        $pattern = '~\A(?:(?:спасибо|хорошо|понял[аи]?)[!.,]? )?'
            .'(?:ориентир(?: по бюджету)?|бюджет|учту бюджет|бер(?:у|[её]м) в расч[её]т)[ :—–-]+(?:до )?'
            .'([1-9]\d{0,2}(?: \d{3})+|[1-9]\d{3,6}) *(?:₽|рублей|руб\.?|rub|евро|долларов|usd|eur|[$€])'
            .' (?:на|за) (?:двоих|троих|четверых|всех|человека)'
            .'(?: (?:на|за) тур (?:в|на) '.$place.')?'
            .'(?:,? (?:на )?\d{1,2}(?:[-–—]\d{1,2})? ноч(?:ь|и|ей))?'
            .'(?: с вылетом из '.$place.'(?: '.$date.')?)?[.!]?\z~iuD';
        if (!preg_match($pattern, preg_replace('~\s+~u',' ',trim($text)), $m)) return null;
        return (int)str_replace(' ','',$m[1]);
    }
}
