<?php
declare(strict_types=1);

/** Reuse explicit trip facts only after a successful customer-initiated return. */
final class WaitingTripUpdates
{
    private static ?array $unresolved = null;

    public static function returningWithUnresolvedCity($chatId): bool
    {
        $turn = self::$unresolved;
        return $turn && $turn['chat'] === (string)$chatId
            && ConversationRecorder::currentInputId($turn['conversation']) === $turn['input'];
    }

    public static function onReturn(int $conversationId, string $platform, $chatId): void
    {
        self::$unresolved = null;
        try {
            $end = ConversationRecorder::currentInputId($conversationId);
            if (!$end || !is_callable(['MaxSearchApi','getAiSearchContext'])) return;
            $db = ConversationDb::connection();
            $event = $db->prepare("SELECT event_type,payload_json FROM conversation_events
                WHERE conversation_id=? AND event_type IN ('waiting_manager','bot_started','manager_taken','conversation_closed')
                ORDER BY id DESC LIMIT 1");
            $event->execute([$conversationId]);
            $row = $event->fetch(PDO::FETCH_ASSOC);
            if (($row['event_type'] ?? '') !== 'waiting_manager') return;
            $start = json_decode((string)$row['payload_json'],true)['trip_after_message_id'] ?? null;
            if (!is_int($start) || $start < 1 || $start >= $end) return;

            // Both bounds belong to this conversation. Legacy waits without a
            // binding and overly long or interrupted trips stay with the transcript.
            $q = $db->prepare('SELECT direction,sender_type,text,metadata_json FROM messages
                WHERE conversation_id=? AND channel=? AND id>? AND id<? ORDER BY id LIMIT 26');
            $q->execute([$conversationId,$platform,$start,$end]);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            if (count($rows)>25) return;
            $inputs=[];
            foreach ($rows as $item) {
                if ($item['sender_type']==='manager') return;
                if ($item['sender_type']!=='customer' || $item['direction']!=='inbound') continue;
                $meta=json_decode((string)$item['metadata_json'],true);
                $text=trim((string)$item['text']);
                if (preg_match('~^/(?:start|restart)\b~iu',$text)) return;
                if (($meta['type']??'')!=='message'||!empty($meta['linked_message'])||!empty($meta['attachments'])
                    || $text===''||strlen($text)>800) continue;
                $inputs[]=$text;
            }
            foreach ($inputs as $text) self::apply($chatId,$text);
            if (empty(MaxSearchApi::getAiSearchContext($chatId)['city'])) {
                // Only an immediately preceding bot recovery counts, never quoted customer text.
                $prior = $db->prepare('SELECT direction,sender_type,text FROM messages
                    WHERE conversation_id=? AND channel=? AND id<? ORDER BY id DESC LIMIT 1');
                $prior->execute([$conversationId,$platform,$start]);
                $last = $prior->fetch(PDO::FETCH_ASSOC);
                if (($last['direction'] ?? '') === 'outbound' && $last['sender_type'] === 'ai'
                    && $last['text'] === MissingFieldQuestionService::question('city',['unresolved_city'=>true])) {
                    self::$unresolved = ['chat'=>(string)$chatId,'conversation'=>$conversationId,'input'=>$end];
                }
            }
        } catch (Throwable $ignored) {
            // A missing projection must not suppress the ordinary return screen.
            DiagnosticLogger::log('incoming_dispatch','waiting_trip_unavailable',[],$chatId,'warning');
        }
    }

    private static function apply($chatId, string $text): void
    {
        require_once __DIR__.'/AiDateContextService.php';
        require_once __DIR__.'/NeedApplicationService.php';
        require_once __DIR__.'/LocalAiFallbackService.php';
        require_once __DIR__.'/DepartureCityResolver.php';
        // No callback replay, speculative defaults, model, customer message or search.
        if (preg_match('~[?？«»"“”]|https?://|(?<!\p{L})(?:если|ли|например|возможно|раньше|уже|были|летали|ездили|отдыхали|прошл\p{L}*|хотели бы узнать)(?!\p{L})~iu',$text)) return;
        if (preg_match('/\A(?:вылет\s+)?не\s+из\s+[\p{L}.\s-]+,?\s+а\s+из\s+[\p{L}.\s-]+\z/iu',$text)) {
            DepartureCityResolver::resolveAndStore($chatId,$text);
            return;
        }
        if (preg_match('/\A(?:вылет\s+)?не\s+(.+?),?\s+а\s+(.+)\z/iu',$text,$change)
            && DateParser::namesDay($change[1]) && DateParser::namesDay($change[2])) {
            $text='Только '.$change[2];
        }
        if (preg_match('/(?<!\p{L})не(?!\p{L}|\s+(?:более|больше|позднее)\s+\d)/iu',$text)) return;
        $current=MaxSearchApi::getAiSearchContext($chatId);
        $previous=(string)($current['date']??'');
        $budget=NeedValueResolver::resolve('budget',$text);
        if (!empty($budget['recognized'])) {
            NeedApplicationService::resolveAndApply($chatId,'budget',$text);
            $text=trim((string)($budget['remaining_text']??''));
            if ($text==='') return;
        }
        // A complete date can select an existing preview, a bare number cannot.
        $departure=preg_replace('/\Aвылет\s+/iu','',$text);
        $day=preg_replace('/\A(?:только|вместо этого)\s+/iu','',$departure);
        if (preg_match('/\A\d{1,2}[.!]*\z/u',$day)) return;
        if (preg_match('/\Aпосл(?:е|\.)?\s+(.+)\z/iu',$departure,$after) && DateParser::namesDay($after[1])) {
            if (PendingMonthStore::currentChoice($chatId,$previous)) return;
            $first = DateParser::resolveDate($departure)['date'] ?? '';
            if (!$first || !NativeDateService::isTodayOrFuture($first)
                || empty(NeedApplicationService::applyParameters($chatId,['date'=>$first])['date'])) {
                PendingMonthStore::set($chatId,0,0,true);
            }
            return;
        }
        $namedDay=DateParser::namesDay($day);
        $turn=AiDateContextService::applyDepartureChoice($chatId,$namedDay ? $departure : $text,$previous,$namedDay ? 'date' : '');
        if ($turn!==null) {
            // The return screen reads stored state, not the resolver's request to clarify.
            if ($namedDay && !empty($turn['ask'])) {
                $choice=PendingMonthStore::currentChoice($chatId,$previous);
                if (isset($choice['preview'])) {
                    unset($choice['preview']);
                    PendingMonthStore::set($chatId,0,0,true,$choice);
                }
            }
            return;
        }
        if ($namedDay) {
            if (PendingMonthStore::requiresClarification($chatId)) return;
            $date=$previous!==''
                ? DateParser::choiceDay($day,$previous,$previous)
                : (DateParser::resolveDate($day)['date']??'');
            if (!$date || !NativeDateService::isTodayOrFuture($date)
                || empty(NeedApplicationService::applyParameters($chatId,['date'=>$date])['date'])) {
                PendingMonthStore::set($chatId,0,0,true);
            }
            return;
        }
        if (preg_match('/(?<!\p{L})(?:или|либо|вернуться|обратно|возврат|возвращение)(?!\p{L})/iu',$text)) return;
        if (preg_match('/\A[\d\s+().-]+\z/u',$text)) return;
        $facts=preg_replace('/(?<=\p{L})[,;](?=\s|$)/u',' ',$text);
        $params=LocalAiFallbackService::parameters($facts,$current);
        // The local fallback may synthesize Moscow. Only the directory resolver
        // is allowed to supply a city on return, and only from a departure clause.
        unset($params['city']);
        if (!preg_match('/взросл|я и жена/iu',$text)) unset($params['adults']);
        $family = LocalAiFallbackService::familyAnswer($facts);
        if (!$family && !preg_match('/без детей|дет(?:ей|и) нет|\d\s*(?:дет|реб[её]н)|реб[её]н(?:ок|ку)\s+\d/iu',$text)) {
            unset($params['children']);
        }
        DepartureCityResolver::resolveAndStore($chatId,$text, $family && $family['prefix'] !== '' && empty($current['city']));
        if ($params) NeedApplicationService::applyParameters($chatId,$params);
    }
}
