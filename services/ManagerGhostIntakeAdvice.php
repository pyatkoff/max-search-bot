<?php
declare(strict_types=1);

require_once __DIR__.'/MissingFieldQuestionService.php';
require_once __DIR__.'/SourceQualificationPrompt.php';
require_once __DIR__.'/TravelNames.php';
require_once __DIR__.'/DateNoiseGuard.php';
require_once __DIR__.'/DateParser.php';
require_once __DIR__.'/NativeDateService.php';
require_once __DIR__.'/NightsParser.php';

/** Read only the first bot intake. A manager, correction or another trip needs contextual review. */
final class ManagerGhostIntakeAdvice
{
    private const MONTHS = [1=>'января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];

    /** Only an empty check_offer after the handoff. Never use a price or a flight from the catalogue. */
    public static function newQuote(array $context, int $input, array $post): ?array
    {
        $handoff = $context['messages'][count($context['messages'])-2] ?? [];
        $intent = $context['hotel_request_intent'] ?? null;
        if (!in_array($handoff['sender_type'] ?? '', ['ai','system'], true)
            || ($intent && (($intent['status'] ?? '')!=='post_hotel' || ($intent['version_id'] ?? null)!==$post['version_id']))
            || !empty($post['current_price_verified']) || !empty($post['requires_explicit_reuse_for_message_id'])) return null;
        if (!ManagerRequestService::isConfirmation(trim($handoff['text']), allowPlain:true)) return null;

        $text = $post['text'];
        if (!preg_match('~\d[\d\h]{3,}(?:,\d{1,2})?\h*(?:₽|руб\b|рублей\b|rub\b)~iu',$text)) return null;
        $fields = self::intake($context,$input,price:true);
        if ($fields===null) return null;
        $ids = [$handoff['id'],$input];
        $explanation = 'Цена в публикации — ориентир. Для вашей поездки нужно пересчитать итоговую стоимость с учётом города вылета, дат, числа ночей и обязательных доплат.';
        // A button, an ambiguous caption or a missing city can never support a specific comparison.
        if (isset($fields['city']) && !isset($fields['uncertain'])
            && preg_match_all('~\bвылет(?:ом)?\h+из\h+~iu',$text)===1
            && preg_match('~^\h*(?:✈\x{FE0F}?\h*|предложени[ея] для двоих взрослых с )?вылет(?:ом)? из ([а-яё-]+(?: [а-яё-]+)?)(?=\h*(?:\d|[.,·]|$))~imu',$text,$m)) {
            $origin = TravelNames::field($m[1]);
            if (($origin['kind'] ?? '')==='city' && $origin['catalog']!==$fields['city']) {
                $from = TravelNames::genitive($origin['catalog']);
                $requested = TravelNames::genitive($fields['city']);
                if ($from && $requested) {
                    $explanation = "В публикации указана цена с вылетом из $from. Для вылета из $requested нужен отдельный расчёт итоговой стоимости на ваши даты и число ночей.";
                    array_unshift($ids,$fields['city_id']);
                }
            }
        }
        return [$explanation,$ids];
    }

    /** A publication is not consent to its flight. Only the opening question asks about the holiday in general. */
    public static function openingPeriod(array $context, int $input, array $proposal): ?array
    {
        $rows = $context['messages'];
        $posts = $context['origin_posts'] ?? [];
        if ($proposal['next_action']!=='clarify' || !$proposal['should_draft'] || !empty($proposal['checks'])
            || !empty($proposal['manager_promises']) || count($rows)>3 || count($rows)<2
            || ($posts['status'] ?? '')!=='available' || empty($posts['current']['version_id'])
            || ($posts['current']['unavailable'] ?? true) || ($posts['current']['text_truncated'] ?? true)
            || !empty($posts['history']) || !empty($posts['history_truncated']) || !empty($context['hotel_request_intent'])
            || self::intake($context,$input)!==[]) return null;
        $answer = array_pop($rows);
        $ask = array_pop($rows);
        if ($ask['sender_type']!=='ai' || !in_array(trim($ask['text']),
            [SourceQualificationPrompt::DATE_QUESTION,SourceQualificationPrompt::text(['date'])],true)) return null;
        if ($rows && ($rows[0]['sender_type']!=='customer' || !in_array($rows[0]['event_type'] ?? 'message',['start','message'],true)
            || !preg_match('~\A/start(?:@\w+)?(?: [\w-]+)?\z~iD',trim($rows[0]['text'])))) return null;
        $text = trim($answer['text']);
        $range = DateParser::numericPeriod($text) ?? DateParser::departurePair($text);
        if (($range['kind'] ?? '')!=='undecided' || !NativeDateService::isTodayOrFuture($range['from'])) return null;
        $from = new DateTimeImmutable($range['from']);
        $to = new DateTimeImmutable($range['to']);
        if ($from->diff($to)->days>31) return null;

        // Match entire intake questions. A useful answer, a date clarification or any other content must survive.
        $city = '(?:из какого города|откуда) (?:вы )?(?:(?:планируете|хотите|вам удобно) (?:вылет|вылететь|вылетать|лететь|полететь)'
            .'|вылетаете|летите|нужен вылет)';
        // A date recap and a property name inside a question still do not resolve the ambiguity.
        // Do not copy the property or dates from the model. The range comes from the inbound alone.
        $date = '(?:на (?:даты )?\d{1,2}(?:\.\d{1,2})? ?[-–—] ?\d{1,2}(?:\.\d{1,2}| (?:'
            .implode('|',self::MONTHS).'))(?:[. ]20\d{2}(?: года)?)? )?';
        $name = '(?:отель |тур в )?[a-z][a-z0-9 &\x27-]{1,110}(?: [1-5][★⭐*])?';
        $hotel = $date.'(?:(?:вас )?интересует(?: ли вас)?|(?:вы )?рассматриваете(?: ли вы)?) '
            ."(?:именно )?(?:отель|$name) из (?:поста|публикации|объявления)";
        $join = '(?:,? и |\? (?:и )?)';
        $draft = preg_replace('~\s+~u',' ',trim($proposal['draft']));
        if (!preg_match("~\A(?:подскажите,? (?:пожалуйста,? )?)?(?:$city(?:$join$hotel)?|$hotel$join$city)\?\z~iuD",$draft)) return null;
        $format = preg_match('~\b20\d{2}\b|\d{1,2}[./]\d{1,2}[./]\d{2}\b~u',$text) ? 'd.m.Y' : 'd.m';
        $period = $from->format($format).'–'.$to->format($format);
        $proposal['draft'] = "$period — это даты всей поездки или в любой из этих дней можно вылететь?";
        $proposal['reason'] = 'После общего вопроса об отдыхе нужно уточнить смысл периода.';
        $proposal['evidence_message_ids'] = [$ask['id'],$input];
        return $proposal;
    }

    /** A short range is outbound only when the preceding question names that month and asks for departure. */
    public static function departureWindow(array $context, int $input, array $proposal): ?array
    {
        if ($proposal['next_action']!=='clarify' || !$proposal['should_draft'] || !empty($proposal['checks'])
            || !empty($proposal['manager_promises']) || !empty($context['photo_evidence'])) return null;
        $rows = $context['messages'];
        $answer = array_pop($rows);
        $ask = array_pop($rows);
        if (($ask['sender_type'] ?? '')!=='ai' || !preg_match('~\A(?:Направление — ([\pL -]+)\. )?Вылет в ([а-я]+)\.~u',trim($ask['text']),$m)
            || !DateNoiseGuard::isMonthWord($m[2]) || preg_match('~[?？]~u',$answer['text'])) return null;
        $prompt = MissingFieldQuestionService::question('date',['departure_month'=>$m[2],'confirmed_country'=>$m[1]]);
        if (trim($ask['text'])!==$prompt) return null;
        $fields = self::intake($context,$input);
        $date = DateParser::detectMonth($m[2]);
        if (!isset($fields['nights'],$fields['month']) || $fields['month']!==$date['month']) return null;
        $range = DateParser::departureWindow(trim($answer['text']),$date['month'],$date['year']);
        if (!$range || !NativeDateService::isTodayOrFuture($range['from'])) return null;
        $from = (int)$range['from'];
        $to = (int)$range['to'];
        $month = self::MONTHS[$date['month']];
        $nights = str_replace('-','–',$fields['nights']);
        $length = explode('-',$fields['nights']);
        $unit = ManagerGhostQuickReply::nightUnit((int)end($length));
        $draft = preg_replace('~\s+~u',' ',trim($proposal['draft']));
        // Only a single recap. Preserve questions about an alternative, return, flight time, budget, etc.
        if (!preg_match('~\bвылет(?:еть|ать|а|ом|ы)?\b~iu',$draft)
            || !preg_match("~\b(?:с )?0?$from(?: $month)?(?: по | *[-–—] *)0?$to $month\b~iu",$draft,$days)) return null;
        $rest = str_replace($days[0],' ',$draft);
        $rest = preg_replace('~\b'.str_replace('–',' *[-–—] *',$nights).' ноч(?:ь|и|ей)\b~iu',' ',$rest,1);
        if (isset($fields['city']) && ($city=TravelNames::genitive($fields['city']))) {
            $rest = preg_replace('~\bиз '.preg_quote($city,'~').'\b~iu',' ',$rest,1);
        }
        if (isset($fields['country'])) $rest = preg_replace('~\b'.preg_quote($fields['country'],'~').'\b~iu',' ',$rest,1);
        $words = 'правильно|верно|понимаю|понял[аи]?|ли|что|я|вы|вам|уточните|подтвердите|подскажите|пожалуйста'
            .'|вылет(?:еть|ать|а|ом|ы)?|планируете|рассматривае(?:те|м)|хотите|нужен|тур|на|с|в|во|период'
            .'|именно|подходит|любой день|вс[её]|ориентируемся|имеете в виду|это|дат[ыа]';
        if (!preg_match('~\A(?:(?:'.$words.')\b|[ ,:–—-])+\?\z~iu',$rest)) return null;
        $proposal['draft'] = "Вылет с $from по $to $month, тур на $nights $unit. При сравнении вариантов важно учесть итоговую цену с багажом и время обратного рейса.";
        $proposal['next_action'] = 'prepare_selection';
        $proposal['reason'] = 'Турист уже указал период вылета и продолжительность отдыха.';
        $proposal['evidence_message_ids'] = [$fields['month_id'],$fields['nights_id'],$ask['id'],$input];
        return $proposal;
    }

    /** A single redundant choice at the end of the first intake. Never infer consent from a tap. */
    public static function selectedHotel(array $context, int $input, array $proposal): ?array
    {
        $intent=$context['hotel_request_intent'] ?? [];
        $post=$context['origin_posts']['current'] ?? null;
        if (!in_array($intent['status'] ?? '',['post_hotel','catalog_hotel'],true)
            || empty($intent['source_hotel_name']) || !empty($post['requires_explicit_reuse_for_message_id'])
            || ($intent['status']==='post_hotel' && (empty($post['version_id']) || $post['version_id']!==($intent['version_id'] ?? null)))
            || ($intent['status']==='catalog_hotel' && $post!==null)
            || empty($context['ghost_trip_state']['customer_turn']['first_manager_reply'])
            || $proposal['next_action']!=='clarify' || !$proposal['should_draft']
            || !empty($proposal['checks']) || !empty($proposal['manager_promises'])) return null;
        // The post photo is not needed to check the choice. Never discard a customer attachment.
        foreach ($context['photo_evidence'] ?? [] as $photo) {
            if (($photo['kind'] ?? '')!=='origin_post' || !$post || ($photo['entry_id'] ?? null)!==$post['entry_id']
                || ($photo['version_id'] ?? null)!==$post['version_id']) return null;
        }
        $fields=self::intake($context,$input,hotel:true);
        if (!isset($fields['chosen'],$fields['date'],$fields['city'],$fields['adults'],$fields['children'],$fields['nights'])
            || $fields['nights_id']!==$input || isset($fields['country']) || isset($fields['month'])) return null;

        // Match a whole question, including an optional recap. Leave other questions and offers intact.
        $draft=preg_replace('~\s+~u',' ',trim($proposal['draft']));
        $name=preg_quote($intent['source_hotel_name'],'~');
        $city=preg_quote(TravelNames::genitive($fields['city']) ?? $fields['city'],'~');
        $recap='(?:тур|поездк[ау]|отдых|на|ночь|ночи|ночей|из|'.$city.'|с|вылет(?:ом)?|'
            .implode('|',self::MONTHS).'|для|двоих|двух|троих|взрослых|человек|без|детей|\d{1,4})';
        $question='(?:(?:вы|вас|вам|мы|интересует|рассматриваете|рассматриваем|смотрим|нужен|подбираем|именно|только|в|отель) )+';
        if (!preg_match("~\A(?:здравствуйте[!,.] )?(?:$recap,? )*(?:[—–-] )?$question(?:$name|«{$name}»|этот отель),? или "
            .'(?:(?:вам|можно|готовы|рассмотреть|подойдут|рассматриваете|также|и) )*другие отели\?\z~iuD',$draft)) return null;
        $proposal['draft']='Здравствуйте! По выбранному отелю на ваши даты нужно проверить наличие номеров и полную стоимость тура на всех с обязательными доплатами.';
        $proposal['next_action']='check_offer';
        $proposal['reason']='Отель уже выбран, основные условия поездки получены.';
        $proposal['checks']=['Сверить наличие, перелёт и итог на весь состав с обязательными доплатами по выбранному отелю.'];
        $proposal['evidence_message_ids']=[$fields['chosen'],$fields['date_id'],$fields['city_id'],$fields['adults_id'],$fields['children_id'],$input];
        return $proposal;
    }

    /** Treat clicks as context only. Read facts from complete customer messages, never from prompts or examples. */
    private static function intake(array $context, int $input, bool $price=false, bool $hotel=false): ?array
    {
        $state = $context['ghost_trip_state'] ?? [];
        $boundary = (int)($state['boundary_message_id'] ?? 0);
        if (($context['as_of_message_id'] ?? null)!==$input || $boundary>=$input || ($context['history_incomplete'] ?? true)
            || ($context['media_unread'] ?? true) || ($context['selections_link_unread'] ?? true)
            || !empty($context['request_profile']) || !empty($context['working_selection']) || !empty($context['selection_snapshots'])
            || !empty($context['manager_promises']) || !empty($context['promise_sources']) || !empty($context['search3_inquiry'])
            || !empty($state['sent_card_message_ids']) || !empty($state['sent_link_message_ids']) || !empty($state['priced_draft_variants'])
            || !in_array($state['crm_stage'] ?? '',['new','working','clarifying'],true)) return null;
        $rows = $context['messages'];
        $last = array_key_last($rows);
        $previous = 0;
        $fields = [];
        foreach ($rows as $i=>$row) {
            $id = $row['id'];
            $type = $row['event_type'] ?? 'message';
            $text = trim($row['text']);
            if ($id<=$previous || !empty($row['text_truncated']) || !empty($row['links_redacted'])
                || !empty($row['media_unread']) || !empty($row['selections_link_unread'])) return null;
            $previous = $id;
            if ($i===$last) {
                if ($id!==$input || $row['sender_type']!=='customer' || $type!=='message') return null;
                if (!$hotel) return $fields;
            }
            if ($row['sender_type']==='ai' || ($i===$last-1 && $row['sender_type']==='system')) {
                if ($type!=='message') return null;
                continue;
            }
            if ($row['sender_type']!=='customer') return null;
            if (in_array($type,['start','bot_started'],true) || preg_match('~\A/start(?:\s|@|\z)~i',$text)) {
                if ($i) return null;
                continue;
            }
            if ($type==='callback') {
                if ($hotel) {
                    if ($id!==$boundary || !str_starts_with($text,'Нажата кнопка «В этот отель»')) return null;
                    $fields['chosen']=$id;
                    continue;
                }
                if (preg_match('~\AНажата кнопка(?: «В этот отель»|: (?:ai_start|manager_request)\z)~u',$text)) continue;
                if (!$price || !preg_match('~\AНажата кнопка: (?:pick_(?:city|country|date)_|adults_|child_|nights_|meal_|star_)[\d_.]+\z~u',$text)) return null;
                $fields['uncertain'] = true;
                continue;
            }
            if ($type!=='message' || preg_match('~[?？]~u',$text) || ManagerGhostQuickReply::possibleContactRestriction($text)
                || preg_match('~\b(?:вместо|уже|передумал\pL*|друг\pL*|купил\pL*|заброниров\pL*|закро\pL*|прекрат\pL*|убери\pL*|отстан\pL*)\b~iu',$text)) return null;
            // A later click may be harmless, but never use earlier values to make a specific assertion.
            if ($id<=$boundary) continue;
            $prompt = ($rows[$i-1]['sender_type'] ?? '')==='ai' ? $rows[$i-1]['text'] : '';
            $value = mb_strtolower(rtrim($text,' .!'),'UTF-8');
            $word = preg_replace('~\Aв ~u','',$value);
            if ($hotel && preg_match('~\b(?:когда|дат[ыуа])\b~iu',$prompt)
                && preg_match('~\A\d{1,2}(?: [а-яё]+|[./]\d{1,2})(?:[. /]20\d\d)?\z~u',$value)
                && ($date=DateParser::resolveDate($value)['date'] ?? null) && NativeDateService::isTodayOrFuture($date)) {
                $field='date';
                $value=$date;
            } elseif ($hotel && preg_match('~взросл~iu',$prompt) && preg_match('~\A[1-6]\z~',$value)) {
                $field='adults';
            } elseif ($hotel && preg_match('~\bдет[ие]\b~iu',$prompt) && $value==='нет') {
                $field='children';
            } elseif (DateNoiseGuard::isMonthWord($word)) {
                $field = 'month';
                $value = DateParser::detectMonth($word)['month'];
            } elseif (preg_match('~\b(?:из какого города|откуда|город вылета)\b~iu',$prompt)
                && ($place=TravelNames::field(preg_replace('~\Aиз ~u','',$value))) && $place['kind']==='city') {
                $field = 'city';
                $value = $place['catalog'];
            } elseif (preg_match('~\bноч(?:ь|и|ей)\b~iu',$prompt)
                && (!$hotel || preg_match('~\A\d{1,2}(?:\s*[-–—]\s*\d{1,2})?(?:\s*ноч(?:ь|и|ей))?\z~u',$value))
                // The short-answer parser accepts day ranges for search. Never quote them as nights.
                && NightsParser::dayDuration($value)===null && !preg_match('~(?<!\pL)д(?:н(?:я|ей)?)?[\s.!?,]*\z~u',$value)
                && ($length=NightsParser::parse($value))!=='') {
                $field = 'nights';
                $value = $length;
            } elseif ($hotel) {
                return null;
            } elseif ($country=ManagerGhostQuickReply::flightDestination($value)) {
                $field = 'country';
                $value = $country;
            } elseif (preg_match('~\b(?:куда|стран[ауые]|направлени[ея])\b~iu',$prompt)
                && preg_match('~\A(?:в |во |на )?[а-яё-]{3,}(?: [а-яё-]{3,})?\z~u',$value)) {
                // May verify the exact same spelling in the recap, never insert it in a reply.
                $field = 'country';
            } elseif ((preg_match('~\b(?:дет[ие]|реб[её]н)~iu',$prompt) && $value==='нет')
                || preg_match('~\A(?:[0-6]|без детей|детей нет|двое|два|(?:[2-6]|двое|два) взрослых(?:,? без детей)?|в этот отель|позвать менеджера)\z~u',$value)
                || ($price && preg_match('~\A\d{1,2}\.\d{1,2}(?:\.\d{2,4})?\z~',$value)) || !empty(BudgetParser::parse($text)['only_budget'])) {
                continue;
            } elseif ($price && !preg_match('~\bнет\b~u',$value)) {
                $fields['uncertain'] = true;
                continue;
            } else return null;
            if (isset($fields[$field])) return null;
            $fields[$field] = $value;
            $fields[$field.'_id'] = $id;
            if ($i===$last) return $fields;
        }
        return null;
    }
}
