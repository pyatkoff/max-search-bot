<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerGhostQuickReply.php';
require_once __DIR__.'/MissingFieldQuestionService.php';
require_once __DIR__.'/ChildAgesParser.php';
require_once __DIR__.'/NightsParser.php';
require_once __DIR__.'/PartySizeParser.php';

/** Only replace a redundant final question in a private Ghost suggestion. */
final class ManagerGhostPartyClarification
{
    public static function correct(array $context, int $input, array $proposal): ?array
    {
        $state = $context['ghost_trip_state'] ?? [];
        if ($proposal['next_action'] !== 'clarify' || !$proposal['should_draft']
            || !empty($proposal['manager_promises']) || !empty($proposal['checks'])
            || ($context['as_of_message_id'] ?? null) !== $input
            || ($context['history_incomplete'] ?? true) || ($context['media_unread'] ?? true)
            || ($context['selections_link_unread'] ?? true) || !empty($context['manager_promises'])
            || !empty($context['request_profile']) || !empty($context['working_selection']) || !empty($context['selection_snapshots'])
            || !empty($state['sent_card_message_ids']) || !empty($state['sent_link_message_ids'])
            || !in_array($state['crm_stage'] ?? '', ['new','clarifying','working'], true)) return null;

        $text = trim($proposal['draft']);
        if (!str_ends_with($text, '?')) return null;
        $rows = [];
        $boundary = $lastId = (int)($state['boundary_message_id'] ?? 0);
        foreach ($context['messages'] as $row) {
            if ($row['id'] <= $boundary) continue;
            if ($row['id'] <= $lastId || ($row['event_type'] ?? 'message') !== 'message'
                || !empty($row['text_truncated']) || !empty($row['media_unread']) || !empty($row['links_redacted'])) return null;
            $lastId = $row['id'];
            $rows[] = $row;
        }
        $latest = array_pop($rows);
        if ($lastId !== $input || ($latest['sender_type'] ?? '') !== 'customer') return null;
        $ids = [$input];

        $count = PartySizeParser::parse($latest['text']);
        if ($count !== null && $count > 1) {
            // A whole correction of party size cannot be a choice of duration.
            if (!preg_match('~(?:^|(?<=[.!?])\s+)([^.!?]{1,140})\?\z~u', $text, $question, PREG_OFFSET_CAPTURE)) return null;
            $tail = preg_replace('~\s+~u', ' ', trim($question[1][0]));
            $tail = str_replace(['«','»','“','”','"'], '', $tail);
            if (!preg_match('~\A(?:[аи] )?(?:(?:вы имеете в виду|речь|это|уточните,? пожалуйста,?) |'
                .$count.'\s*[-—–]\s*это )?(?:о |на |про )?([а-яё]+|\d+ (?:человека?|турист[а-я]*))'
                .' или (?:о |на |про )?'.$count.' ноч(?:и|ей|ах)\z~iu', $tail, $pair)
                || PartySizeParser::parse('на '.$pair[1]) !== $count) return null;
            $replacement = "Вас будет $count. Сколько из вас взрослых? Если едут дети, укажите возраст каждого на дату поездки.";
            $prefix = rtrim(substr($text, 0, $question[1][1]));
        } else {
            // Only the age clause, never a question about a birthday, fare or documents.
            if (!preg_match('~(?:^|(?<=[.!?])\s+|(?<=[а-яё0-9])(?:,? и |, ))'
                .'(?:подскажите,? (?:пожалуйста,? )?)?сколько (?:лет (?:будет )?реб[её]нку|реб[её]нку (?:будет )?лет)'
                .'(?: (?:на (?:дат[уы]|момент)|к (?:дате|моменту)) (?:вылета|поездки|отдыха))?\?\z~iu', $text, $question, PREG_OFFSET_CAPTURE)) return null;
            $age = self::knownAge($rows, $latest['text']);
            if ($age === null) return null;
            [$value, $ids] = $age;
            $ids[] = $input;
            $prefix = rtrim(substr($text, 0, $question[0][1]));
            if (!preg_match('~[.?!]\z~u', $prefix)) {
                if (preg_match('~(?:^|[.!?]\s+)(?:если|чтобы|когда)\b[^!?]*\z~iu', $prefix)
                    || !preg_match('~(?:дат[ыау]|период|числа|сроки)[^.!?]{0,80}(?:остаются|остается|оставляем|прежн|те же|тот же)~iu', $prefix)) return null;
                $prefix .= '?';
            }
            $unit = $value === 1 ? 'год' : ($value >= 2 && $value <= 4 ? 'года' : 'лет');
            $replacement = "Учту указанный возраст ребёнка — $value $unit.";
        }
        $proposal['draft'] = trim($prefix.' '.$replacement);
        $proposal['reason'] = 'Уточнение с учётом уже указанного состава поездки.';
        $proposal['evidence_message_ids'] = $ids;
        return $proposal;
    }

    /** Same single child, an intervening quote and only a new route. Do not cross a fresh intake. */
    private static function knownAge(array $rows, string $input): ?array
    {
        $route = mb_strtolower(trim($input, " \t\r\n.?!"), 'UTF-8');
        $route = preg_replace('~\s+~u', ' ', $route);
        $intro = '(?:а )?(?:можно )?(?:ещ[её] )?(?:посмотреть |рассмотреть |тур |вылет )?';
        $country = '((?:(?:в|на|во) )?[а-яё-]+)';
        $city = 'из ([а-яё-]+(?: [а-яё-]+)??)';
        if (preg_match('~\A'.$intro.$country.' (?:с вылетом |вылет )?'.$city.'(?: возможен| можно)?\z~u', $route, $parts)) {
            [, $destination, $origin] = $parts;
        } elseif (preg_match('~\A'.$intro.$city.' (?:можно )?'.$country.'\z~u', $route, $parts)) {
            [, $origin, $destination] = $parts;
        } else {
            return null;
        }
        if (ManagerGhostQuickReply::flightDestination($destination) === null
            || (TravelNames::field($origin)['kind'] ?? '') !== 'city') return null;
        $recent = array_slice($rows, -10);
        $quote = array_pop($recent);
        $request = array_pop($recent);
        if (($quote['sender_type'] ?? '') !== 'manager' || ($request['sender_type'] ?? '') !== 'customer'
            || !preg_match('~\b(?:1|один|одного)\s+реб[её]н(?:ок|ка)[.!?\s]*\z~iu', $request['text'])
            || preg_match_all('~\bреб[её]н~iu', $request['text']) !== 1
            || preg_match('~[.?!]\s*\S|\bдля\s+(?!нас\b|\d|дв|тр|чет|пят|шест)|\bнов(?:ый|ая|ую|ое)\b|семь[ияю]'
                .'|\bдет|\bлет\b|возраст|друг|рождени|исполн|младш|старш|доч|сын~iu', $request['text'])) return null;
        // A manager may have questioned the age without writing the unit.
        $ageChange = '~рождени|исполн|возраст|реб[её]н|\bдет(?:и|ей|ям)|\d+\s*(?:лет|год[а]?|мес)\b~iu';
        if (preg_match($ageChange, $quote['text'])) return null;
        for ($i=count($recent)-1; $i>=1; --$i) {
            $row = $recent[$i];
            if ($row['sender_type'] !== 'customer') {
                if (preg_match($ageChange, $row['text'])) return null;
                continue;
            }
            $ask = $recent[$i-1];
            if (($ask['sender_type'] ?? '') !== 'ai') return null;
            if ($ask['text'] === MissingFieldQuestionService::question('nights') && NightsParser::parse($row['text']) !== '') continue;
            if ($ask['text'] !== MissingFieldQuestionService::question('child_ages')
                || !preg_match('~^\s*\d{1,2}\s*(?:лет|год[а]?)?[.!]?\s*$~iu', $row['text'])) return null;
            $age = ChildAgesParser::parse($row['text'], 1)[0] ?? null;
            if (!$age) return null;
            return [$age, [$ask['id'], $row['id'], $request['id'], $quote['id']]];
        }
        return null;
    }
}
