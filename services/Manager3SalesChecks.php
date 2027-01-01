<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3OfferComparison.php';
require_once __DIR__.'/Manager3IdeaSignals.php';

/** Bounded, read-only follow-through. A private check does not reopen a reply,
 * authorize contact, set a CRM stage or supply a price to a forecast. */
final class Manager3SalesChecks
{
    private const DAY=86400;

    public static function reason(array $row,array $work,array $input,bool $settled,int $now,?string $detail): string
    {
        $at=$work['evidence']['at']??null;
        $interest=$work['evidence']['interest']??null;
        return match (true) {
            $work['restricted']=>'restricted',
            ($input['next_action']??null)==='no_contact'=>'no_contact',
            !in_array($row['lead_outcome'],[null,'open'],true),
            in_array($row['lead_stage_key'],['booking','lost','won'],true)=>'closed_stage',
            $settled=>'settled',
            $work['promise'] && $work['due']!==null && $work['due']<=gmdate('Y-m-d H:i:s',$now-Manager3IdeaObligations::PROMISE_AGE)=>'stale_promise',
            !$row['latest_message_id']=>'no_message',
            $interest==='decline'=>'declined',
            $detail!==null=>$detail,
            !$row['manager_id']=>'unassigned',
            !empty($work['unknown_clock'])=>'no_clock',
            $at!==null && $at<=$now-7*self::DAY=>'quiet',
            default=>'no_action'
        };
    }

    /** Source records and exact clocks are discarded within the batch. */
    public static function read(PDO $pdo,array $rows,array $work,int $now,?array &$reasons,array $reminders,array $inputs): array
    {
        $allowed=$pendingDays=$waitingForms=$questions=$links=[];
        foreach ($rows as $row) {
            $w=$work[$row['id']];
            $ack=($w['evidence']['interest']??null)==='courtesy';
            if ($w['needed'] && !$ack) {
                // A genuine unanswered turn keeps its own service clock.
                $input=$inputs[$row['id']]??[];
                $day=$input['booking_day']??null;
                if (($input['next_action']??null)==='no_contact') continue;
                if ($day!==null && $now>=$day+self::DAY
                    && ($input['input_id']??null)===$row['latest_message_id']
                    && ($input['input_id']??null)===($w['evidence']['id']??0)
                    && ($input['input_at']??null)===($w['evidence']['at']??0)
                    && in_array($w['series_reason']??null,[null,'booking'],true)) {
                    $pendingDays[$row['id']]=$day;
                } elseif (!empty($w['evidence']['booking_question']) && $w['evidence']['interest']==='offer'
                    && isset($w['since']) && $w['since']<=$w['evidence']['at'] && $w['evidence']['at']<=$now-3*self::DAY
                    && $w['evidence']['at']>$now-366*self::DAY
                    && ($input['input_id']??null)===$row['latest_message_id'] && $row['latest_message_id']===$w['evidence']['id']
                    && ($input['input_at']??null)===$w['evidence']['at'] && !isset($input['idea_preview'])
                    && empty($input['support']) && in_array($w['series_reason']??null,[null,'reply'],true)) {
                    $questions[$row['id']]=true;
                } elseif (!empty($w['may_need_links']) && !$row['first_reply'] && isset($w['since'],$w['evidence']['at'])
                    && $w['since']===$w['evidence']['at'] && $w['since']>$now-14*self::DAY
                    && ($input['input_id']??null)===$row['latest_message_id'] && $row['latest_message_id']===$w['evidence']['id']
                    && ($input['input_at']??null)===$w['since'] && !isset($input['idea_preview'])
                    && empty($input['support']) && empty($input['ready_to_book'])
                    && in_array($w['series_reason']??null,[null,'reply'],true)) {
                    $links[$row['id']]=true;
                } elseif ($row['first_reply'] && isset($w['since'],$w['evidence']['at'])
                    && max($w['since'],$w['evidence']['at'])<=$now-3*self::DAY
                    && $w['evidence']['at']>=$now-14*self::DAY && empty($w['series_reason'])
                    && empty($input['support']) && empty($input['ready_to_book']) && !isset($input['idea_preview'])
                    && !in_array($input['sol']['reason_code']??null,['support','urgent','booking'],true)
                    && ($input['sol']['priority']??null)!=='high') {
                    // At three days the normal first reply is in backlog. A
                    // complete handoff can still have an imminent departure.
                    $waitingForms[$row['id']]=true;
                } else continue;
            }
            // Before assignment a direct question keeps its assign action.
            // A complete form with a later confirmation remains review-only.
            $unassigned=(isset($waitingForms[$row['id']]) || isset($questions[$row['id']])) && $row['status']==='waiting_manager'
                && $row['manager_id']===null;
            if ($w['restricted'] || !$row['customer_channel_id']
                || (!$unassigned && (!$row['manager_id'] || $row['status']!=='manager'))
                || !in_array($row['channel'],['max','telegram'],true)
                || !in_array($row['lead_outcome'],[null,'open'],true)
                || in_array($row['lead_stage_key'],['booking','won','lost'],true)
                || (empty($w['may_have_decision']) && !isset($reminders[$row['id']]['idea']['offer_at']) && !isset($questions[$row['id']])
                    && ($w['evidence']['at']??0)<=$now-30*self::DAY)
                || ($w['evidence']['at']??0)>$now
                || in_array($w['evidence']['interest'],['decline','pause'],true)) continue;
            $allowed[$row['id']]=$row;
        }
        if (!$allowed) return [];
        $out=[];
        foreach (array_chunk($allowed,50,true) as $page) {
            $ids=array_keys($page);
            $marks=implode(',',array_fill(0,count($ids),'?'));
            $open=Manager3ReadAccess::openPredicate($pdo);
            try {
                $q=$pdo->prepare("SELECT page.*,
                    m.id mid,m.sender_type,m.direction,m.sender_id,m.external_message_id,m.channel message_channel,
                    CASE WHEN LENGTH(m.text)<=16384 THEN m.text END body,
                    CASE WHEN LENGTH(m.metadata_json)<=8192 THEN m.metadata_json END meta
                    FROM (
                    SELECT c.id,c.manager_id,c.customer_id,c.customer_channel_id,c.channel,cc.external_user_id AS peer,
                    (SELECT t.id FROM messages t WHERE t.conversation_id=c.id ORDER BY t.id DESC LIMIT 1 OFFSET 15) oldest,
                    EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id AND e.event_type='tour_booking_record') has_sale,
                    EXISTS (SELECT 1 FROM manager_send_attempts a WHERE a.conversation_id=c.id AND (a.state IS NULL OR a.state NOT IN ('confirmed','cancelled','rejected') OR (a.state='confirmed' AND a.updated_at IS NULL))) uncertain,
                    (SELECT SUBSTR(e.payload_json,1,4096) FROM conversation_events e WHERE e.conversation_id=c.id
                     AND e.event_type='manager_reply_queue' ORDER BY e.id DESC LIMIT 1) resolution,
                    (SELECT e.id FROM conversation_events e WHERE e.conversation_id=c.id AND e.event_type='waiting_manager'
                        ORDER BY e.id DESC LIMIT 1) handoff
                    FROM conversations c JOIN customer_channels cc ON cc.id=c.customer_channel_id
                        AND cc.customer_id=c.customer_id AND cc.channel=c.channel AND cc.project_key=c.project_key AND cc.external_user_id<>''
                    WHERE c.id IN ($marks) AND $open LIMIT 50
                    ) page JOIN messages m ON m.conversation_id=page.id AND m.id>=COALESCE(page.oldest,0)
                    ORDER BY page.id,m.id DESC");
                $q->execute($ids);
                $batches=$q->fetchAll(PDO::FETCH_GROUP|PDO::FETCH_ASSOC);
            } catch (PDOException $error) {
                if (($error->getCode()==='42S02' && str_contains($error->getMessage(),'manager_send_attempts')) || str_contains($error->getMessage(),'no such table: manager_send_attempts')) return [];
                throw $error;
            }
            foreach ($batches as $id=>$list) {
                $row=$page[$id];
                $tail=$list[0];
                if ($tail['mid']!==$row['latest_message_id'] || $tail['manager_id']!==$row['manager_id']
                    || $tail['customer_id']!==$row['customer_id'] || $tail['customer_channel_id']!==$row['customer_channel_id']
                    || $tail['channel']!==$row['channel']) throw new Manager3IdeaChanged();
                if ($tail['has_sale'] || $tail['uncertain']) {
                    if ($reasons!==null) $reasons[$id]=$tail['has_sale']?'booking_record':'pending_send';
                    continue;
                }
                $resolution=json_decode($tail['resolution']??'',true,32)['current']??[];
                // A delivered selection is already visible. If form navigation
                // displaced the old human turn, refine only its existing review
                // using the sender's own substitution, never a button as consent.
                $offered=$reminders[$id]['idea']['offer_at']??null;
                if ($offered && $tail['sender_type']==='manager' && $tail['direction']==='outbound'
                    && (string)$tail['sender_id']===(string)$row['manager_id'] && trim((string)$tail['external_message_id'])
                    && ($delivery=self::clean($tail,$now)) && gmdate('Y-m-d\TH:i:s\Z',$delivery[0])===$offered
                    && $now-$delivery[0]>=1800 && $now-$delivery[0]<=14*self::DAY
                    && empty($delivery[1]['attachments']) && ($delivery[1]['type']??'message')==='message'
                    && !self::stopped($delivery[2]) && Manager3OfferComparison::declaredChange($tail['body'])) {
                    $out[$id]=['kind'=>'changes','at'=>$delivery[0],'priority'=>0];
                }
                $evidence=$work[$id]['evidence']??null;
                if (!$evidence || !empty($work[$id]['new_handoff'])) continue;
                if (($evidence['interest']??null)==='courtesy' && ($kept=self::acknowledgedDecision($row,$list,$evidence,$now))) {
                    $out[$id]=$kept+['acknowledged'=>true];
                    continue;
                }
                if (isset($pendingDays[$id])) {
                    $pending=self::review($row,$list,$evidence,false,$now,$reason,$pendingDays[$id]);
                    if (!empty($pending['follow_up'])) $out[$id]=$pending;
                    continue;
                }
                if (isset($questions[$id])) {
                    if (($resolution['through_message_id']??0)<$evidence['id']
                        && ($since=self::questionSince($list,$evidence['at'],$now))!==null)
                        $out[$id]=['kind'=>'checkout','at'=>$evidence['at'],'priority'=>2,'unresolved'=>true,'question_since'=>$since];
                    continue;
                }
                if (isset($links[$id])) {
                    if (($resolution['through_message_id']??0)<$evidence['id']
                        && ($sent=self::hotelLinksSince($list,$evidence['at'],$now))!==null)
                        $out[$id]=['kind'=>'links','at'=>$evidence['at'],'priority'=>2,'unresolved'=>true,'question_since'=>$sent];
                    continue;
                }
                if (isset($waitingForms[$id])) {
                    $form=self::firstCheck($list,$evidence,$now,false);
                    if (($form['departure_days']??PHP_INT_MAX)<=3) $out[$id]=$form;
                    continue;
                }
                if ($work[$id]['needed']) continue;
                $manual=is_int($resolution['through_message_id']??null) && $resolution['through_message_id']>=$evidence['id'];
                $reason=$manual?'manual':null;
                $signal=self::review($row,$list,$evidence,$manual,$now,$reason);
                if ($signal!==null) $out[$id]=$signal;
                if ($reasons!==null && $reason!==null) $reasons[$id]=$reason;
            }
        }
        // A restart or reopening may not append a message. Recheck the
        // latest session boundary only for retained decisions and unanswered
        // requests. A legacy wall date must clearly predate the request.
        $retained=array_filter($out,static fn(array $v)=>!empty($v['unresolved']) || $v['kind']==='first_check');
        if ($retained) {
            $marks=implode(',',array_fill(0,count($retained),'?'));
            $bound=array_keys(array_intersect_key($links,$retained));
            $boundary=$bound ? " OR (e.event_type IN ('waiting_manager','manager_reassigned','manager_released')
                AND e.conversation_id IN (".implode(',',array_fill(0,count($bound),'?'))."))" : '';
            $greeted=array_keys(array_filter($retained,static fn(array $v,int $id)=>
                $v['kind']==='first_check' && !$allowed[$id]['first_reply'],ARRAY_FILTER_USE_BOTH));
            if ($greeted) $boundary.=" OR (e.event_type IN ('manager_reassigned','manager_released')
                AND e.conversation_id IN (".implode(',',array_fill(0,count($greeted),'?'))."))";
            $clock=ConversationRecordClock::sql('s.payload_json',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql');
            $q=$pdo->prepare("SELECT c.id conversation_id,s.id boundary_id,s.created_at,$clock AS boundary_unix,
                    (SELECT m.id FROM messages m WHERE m.conversation_id=c.id
                        AND m.sender_type='manager' AND m.direction='outbound' ORDER BY m.id LIMIT 1) first_send
                FROM conversations c LEFT JOIN conversation_events s ON s.id=(SELECT e.id FROM conversation_events e
                    WHERE e.conversation_id=c.id AND (e.event_type IN
                    ('bot_started','ai_resumed','conversation_closed','conversation_reopened')$boundary) ORDER BY e.id DESC LIMIT 1)
                WHERE c.id IN ($marks)");
            $q->execute([...$bound,...$greeted,...array_keys($retained)]);
            $zone=new DateTimeZone('Europe/Moscow');
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['conversation_id'];
                if ($retained[$id]['kind']==='first_check' && $r['first_send']!==null
                    && $r['first_send']!==$allowed[$id]['latest_message_id']) {
                    unset($out[$id]);
                    continue;
                }
                if ($r['boundary_id']===null) continue;
                $at=$retained[$id]['question_since']??$retained[$id]['at'];
                if ($r['boundary_unix']!==null) {
                    if ((int)$r['boundary_unix']<$at) continue;
                } else {
                    $day=Manager3IdeaObligations::calendarDay($r['created_at']);
                    if ($day && $day<(new DateTimeImmutable('@'.$at))->setTimezone($zone)->modify('-1 day')->format('Y-m-d')) continue;
                }
                unset($out[$id]);
            }
        }
        return $out;
    }

    /** A single thank-you after a receipted quote cannot move a customer's
     * chosen booking day. Recheck only the immediately preceding exchange. */
    private static function acknowledgedDecision(array $row,array $list,array $evidence,int $now): ?array
    {
        if (count($list)<3 || (int)$list[0]['mid']!==$evidence['id'] || $list[0]['sender_type']!=='customer'
            || $list[0]['direction']!=='inbound' || !($ack=self::clean($list[0],$now))
            || ($ack[1]['type']??'message')!=='message' || !empty($ack[1]['attachments'])
            || !preg_match('~^(?:спасибо(?: большое)?[! .]*|👍|👌)$~iuD',$ack[2])
            || !($reply=self::clean($list[1],$now)) || $reply[0]>$ack[0]
            || !preg_match('~\d[\d ]* *(?:RUB|₽|руб)~iu',$reply[2])
            || $list[2]['sender_type']!=='customer' || $list[2]['direction']!=='inbound'
            || !($prior=self::clean($list[2],$now))) return null;
        $candidate=self::review($row,array_slice($list,1),['id'=>(int)$list[2]['mid'],'at'=>$prior[0]],false,$now,$reason);
        return ($candidate['kind']??null)==='decision' ? $candidate : null;
    }

    /** Return the oldest clock needed to prove an unanswered question within
     * this session. A shared itinerary can limit a review, never price or date the request. */
    private static function questionSince(array $list,int $at,int $now): ?int
    {
        $last=$list[0];
        if ($last['sender_type']!=='customer' || $last['direction']!=='inbound' || $last['channel']!==$last['message_channel'])
            return null;
        $direct=Manager3IdeaInterest::evidence(['input_id'=>$last['mid'],'input_text'=>$last['body'],'input_meta'=>$last['meta']]);
        if (empty($direct['booking_question']) || $direct['at']!==$at) return null;
        $before=$list[1]??null;
        $week=$at>$now-7*self::DAY ? $at : null;
        if (!$before || $before['sender_type']!=='customer' || $before['direction']!=='inbound'
            || $before['sender_id']!==$last['sender_id'] || !($copy=self::clean($before,$now,shared:true))
            || $copy[0]>$at || $at-$copy[0]>120 || !empty($copy[1]['is_bot'])
            || ($copy[1]['type']??'message')!=='message') return $week;
        if (self::stopped($copy[2]) || in_array(Manager3IdeaInterest::classify($copy[2],[]),['decline','pause'],true)) return null;
        if (!preg_match_all('~(?<![\d.])(\d{1,2}\.\d\d(?:\.20\d\d)?)(?:,\s*| на )[1-9]\d?(?:\+\d)? ноч(?:ь|и|ей)\b~iu',$copy[2],$dates))
            return $week;
        if (count(array_unique($dates[1]))!==1) return null;
        $trip=Manager3TripFit::request('с '.$dates[1][0],$copy[0]);
        return ($trip['from']??0)>$now ? ($week??$copy[0]) : null;
    }

    /** Admit the direct question only with the adjacent owner's receipted
     * selection. The calendar limits the check. It cannot establish request fit. */
    private static function hotelLinksSince(array $list,int $at,int $now): ?int
    {
        if (!isset($list[1])) return null;
        [$last,$offer]=$list;
        if ($last['sender_type']!=='customer' || $last['direction']!=='inbound'
            || (string)$last['sender_id']!==(string)$last['peer'] || !trim((string)$last['external_message_id'])
            || $offer['sender_type']!=='manager' || $offer['direction']!=='outbound'
            || (string)$offer['sender_id']!==(string)$last['manager_id'] || !trim((string)$offer['external_message_id'])
            || !($q=self::clean($last,$now)) || $q[0]!==$at || !($sent=self::clean($offer,$now))
            || $sent[0]>$at || $at-$sent[0]>3*3600 || !$sent[2] || self::stopped($sent[2])) return null;
        foreach ([$q[1],$sent[1]] as $meta) {
            if (($meta['type']??'message')!=='message' || !empty($meta['attachments'])
                || !empty($meta['is_bot']) || ($meta['project_key']??'anytour')!=='anytour') return null;
        }
        $links='ссылк[уи] на (?:эти |этот |предложенные )?от[еэ]л[ьи](?: из (?:вашей |этой )?подборки)?';
        if (!preg_match('~\A(?:(?:добрый день|здравствуйте|спасибо|а)[,.! ]+){0,2}(?:'
            .'(?:можно|пришлите|отправьте|скиньте|можете (?:прислать|отправить|скинуть))(?:,? пожалуйста,?)? '.$links
            .'|'.$links.' можно)(?:,? пожалуйста)?[.!? ]*\z~iu',$q[2])) return null;
        // A flight schedule after the final total contains a second, return
        // date. Validate all the hotel rows and discard amounts within this read.
        $body=html_entity_decode($offer['body'],ENT_QUOTES|ENT_HTML5,'UTF-8');
        $price=strrpos($body,'🔥');
        if ($price===false || !str_contains($body,'📅')) return null;
        $end=strpos($body,"\n",$price);
        $options=Manager3IdeaOutreach::comparisonOptions($end===false?$body:substr($body,0,$end),$sent[0]);
        if (!$options || count($options)!==substr_count($body,'📅') || count($options)!==substr_count($body,'🔥')
            || min(array_column($options,'departure'))<=$now) return null;
        return $sent[0];
    }

    private static function clean(array $m, int $now, bool $shared=false): ?array
    {
        $meta=json_decode($m['meta']??'',true,32);
        $at=ConversationRecordClock::read($m['meta']);
        if (!$at || $at>$now || !is_array($meta) || $m['channel']!==$m['message_channel']
            || !empty($meta['is_deleted']) || !empty($meta['is_spam']) || !empty($meta['is_hidden'])
            || isset($meta['edited_at']) || (!$shared && (!empty($meta['is_forwarded']) || !empty($meta['forwarded'])
                || !empty($meta['forward_origin']) || !empty($meta['linked_message'])))) return null;
        return [$at,$meta,trim(preg_replace('~\s+~u',' ',(string)$m['body'])??'')];
    }

    private static function stopped(string $text): bool
    {
        return Manager3TurnSignals::resolved($text) || preg_match('~\b(?:отмен\pL*|не ?актуальн\pL*|отказ\pL*|передумал\pL*'
            .'|забронировал\pL*|забронирован\pL*|оформили|оформлен[аоы]?|купил[аи]?|оплатил[аи]?|оплачено|оплата (?:получена|прошла|поступила)'
            .'|бронь подтверждена|бронирование подтверждено|мест нет|нет мест|распродан\pL*|не (?:поедем|пишите|надо|беспокойте))\b~iu',$text)===1;
    }

    /** A question about purchasing must follow a delivered selection and be
     * answered by the same manager. An acknowledgement cannot reset the clock. */
    private static function terms(array $list, int $now, int $manager): ?array
    {
        if (count($list)<3) return null;
        $i=0;
        if ($list[0]['sender_type']==='customer') {
            $ack=self::clean($list[0],$now);
            if (!$ack || !empty($ack[1]['attachments']) || ($ack[1]['type']??'message')!=='message'
                || !preg_match('~^(?:👌|👍|спасибо[!.]?)$~iuD',$ack[2])) return null;
            ++$i;
        }
        if (!isset($list[$i+2])) return null;
        [$answer,$question,$offer]=array_slice($list,$i,3);
        $bookingQuestion=Manager3IdeaInterest::evidence(['input_id'=>$question['mid'],'input_text'=>$question['body'],
            'input_meta'=>$question['meta']])['booking_question']??false;
        $direct=Manager3OfferComparison::candidate((string)$offer['body']);
        $items=[];
        // A single short clarification between a delivered selection and a
        // direct question about booking can belong to the same conversation.
        // Never skip an attachment, a new offer, a refusal or a sender change.
        if (!$direct) {
            if (!$bookingQuestion || !isset($list[$i+4])) return null;
            [$detail,$ask,$offer]=array_slice($list,$i+2,3);
            if ($ask['sender_type']!=='customer' || $ask['direction']!=='inbound'
                || !($clarify=self::clean($ask,$now)) || !($explain=self::clean($detail,$now))) return null;
            $items=[$clarify,$explain];
            foreach ($items as $item) {
                if (!$item[2] || mb_strlen($item[2],'UTF-8')>160
                    || preg_match('~[«»">]|https?:|\b(?:не|нет|если|отказ|друго\pL*|передум\pL*|вместо|замен\pL*|оплат\pL*|брон\pL*)\b~iu',$item[2])
                    || in_array(Manager3TurnSignals::classify($item[2],$item[1]),['support','declined'],true)) return null;
            }
        }
        foreach ($direct?[$answer,$offer]:[$answer,$detail,$offer] as $m) {
            if ($m['sender_type']!=='manager' || $m['direction']!=='outbound' || (string)$m['sender_id']!==(string)$manager
                || !trim((string)$m['external_message_id'])) return null;
        }
        if ($question['sender_type']!=='customer' || $question['direction']!=='inbound'
            || !($q=self::clean($question,$now)) || $now-$q[0]>14*self::DAY
            || (!$bookingQuestion && !preg_match('~\b(?:как (?:происходит |проходит |вс[её] происходит.{0,30})?(?:оплат\pL*|бронирова\pL*)|бронирую.{0,34}как (?:вс[её] )?происходит|(?:какая|сколько) предоплат\pL*)\b~iu',$q[2]))
            || preg_match('~[«»">]|https?:|\b(?:не|нет|если|возможно|позже|доплат\pL*|возврат\pL*|отмен\pL*)\b~iu',$q[2])
            || !($a=self::clean($answer,$now)) || $now-$a[0]<2*self::DAY || $a[0]<$q[0] || ($i && $ack[0]<$a[0])
            || !preg_match('~\b(?:предоплат\pL*|договор\pL*|оформления|аванс\pL*|^[1-9]\d? *% (?:для|при) бронировани[ия])\b~iu',$a[2])
            || !($o=self::clean($offer,$now)) || $o[0]>$q[0] || $q[0]-$o[0]>7*self::DAY
            || (!$direct && ($q[0]-$o[0]>3600 || $o[0]>$clarify[0] || $clarify[0]>$explain[0] || $explain[0]>$q[0]))
            || !Manager3OfferComparison::candidate((string)$offer['body'])) return null;
        foreach ([$o,$q,$a,...$items] as $item) {
            if (!empty($item[1]['attachments']) || ($item[1]['type']??'message')!=='message' || self::stopped($item[2])) return null;
        }
        $selected=$direct && $now-$q[0]<=7*self::DAY
            && preg_match('~\b(?:(?:(?:первый|второй|третий|этот) )?вариант (?:мне |нам )?(?:понравился|подходит)|'
                .'(?:выбрали|выбираем|бер[её]м) (?:первый|второй|третий|этот) вариант)\b~iu',$q[2])
            && preg_match('~\b(?:брон\pL*|заброни\pL*|предоплат\pL*)\b~iu',$q[2])
            && !preg_match('~\b(?:но|однако|подума\pL*|сомнев\pL*|пока|друг\pL*|дорог\pL*)\b~iu',$q[2]);
        return ['kind'=>'terms','at'=>$q[0],'priority'=>2]+($selected?['selected'=>true]:[]);
    }

    /** A holding reply confirms receipt only. Never match a prefix of a
     * selection, a clarification or a conditional offer. No task is inferred. */
    private static function holdingReply(string $answer): bool
    {
        return preg_match('~\A(?:(?:здравствуйте|добрый (?:день|вечер)|доброе утро)[ .,!–—-]+'
            .'(?:менеджер подключил(?:ся|ась)[ .,!–—-]+)?)?'
            .'(?:я подключил(?:ся|ась) к вашему запросу и сейчас помогу с подбором'
            .'|сейчас (?:подберу (?:подходящие )?варианты|проверю (?:подходящие )?варианты и вернусь с предложениями))'
            .'[.!…]*\z~iuD',$answer)===1;
    }

    /** A greeting is a receipt, never a selection. The first actual send
     * and session boundary are checked for all retained rows in one query.
     * Only a single unambiguous customer date can affect the private estimate. */
    private static function firstCheck(array $list,array $evidence,int $now,bool $manual,?array $reply=null): ?array
    {
        $at=$evidence['at'];
        $last=$list[0];
        if (!$last['handoff'] || $now-$at<self::DAY || (!$manual && $now-$at>14*self::DAY)
            || in_array($evidence['interest']??null,['decline','pause','ping','courtesy'],true)) return null;
        if ($reply) {
            if (!empty($reply[1]['is_bot']) || ($reply[1]['project_key']??'anytour')!=='anytour') return null;
            if (array_key_exists(ManagerReplyQueueService::SEND_BOUNDARY,$reply[1])) {
                $boundary=$reply[1][ManagerReplyQueueService::SEND_BOUNDARY];
                if (($boundary['version']??null)!==1 || ($boundary['customer_message_id']??null)!==$evidence['id']
                    || ($boundary['request_event_id']??null)!==(int)$last['handoff']) return null;
            }
            array_shift($list);
        }
        // Never skip another statement or a restart between request and greeting.
        if (($list[0]['sender_type']??null)==='ai') {
            $ack=array_shift($list);
            if ($ack['direction']!=='outbound' || trim((string)$ack['sender_id'])!==''
                || !($v=self::clean($ack,$now)) || $v[0]<$at || $v[0]>($reply[0]??$now)
                || ($v[1]['type']??'message')!=='message' || !empty($v[1]['attachments'])
                || ($v[1]['project_key']??'anytour')!=='anytour'
                || (!$manual && !ManagerRequestService::isConfirmation($ack['body'],true) && $v[2]!=='Заявка передана')) return null;
        } elseif (!$reply || !isset($boundary)) return null;
        if (($list[0]['mid']??null)!==$evidence['id']) return null;
        $answers=0;$date=false;$departure=null;$complete=false;$fields=[];
        $greeting=$reply && isset($boundary) && !self::holdingReply($reply[2]);
        $request=null;$previous=$at;$single=false;
        $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
        foreach ($list as $i=>$m) {
            if ($m['sender_type']!=='customer' || $m['direction']!=='inbound') continue;
            $v=self::clean($m,$now);
            if (!$v || $v[0]>$at || $at-$v[0]>3600 || ($v[1]['type']??'message')!=='message'
                || !empty($v[1]['is_bot']) || !empty($v[1]['attachments']) || ($v[1]['project_key']??'anytour')!=='anytour'
                || !$v[2] || $v[2][0]==='/') break;
            if ((!$i && $v[0]!==$at) || self::stopped($v[2])
                || in_array(Manager3TurnSignals::classify($v[2],$v[1]),['support','declined'],true)) return null;
            ++$answers;
            $prompt=$list[$i+1]??null;
            $field=$prompt && $prompt['sender_type']==='ai' && $prompt['direction']==='outbound'
                && trim((string)$prompt['sender_id'])==='' && ($q=self::clean($prompt,$now))
                && $q[0]<=$v[0] && $v[0]-$q[0]<=3600 && ($q[1]['type']??'message')==='message'
                && empty($q[1]['attachments']) && ($q[1]['project_key']??'anytour')==='anytour'
                ? Manager3TripAnswers::prompt((string)$prompt['body']) : null;
            if ($request!==null) {
                // Older turns can disqualify a check but cannot supply its date.
                if ($field==='date' || preg_match('~\b(?:с|со|вылет|на) \d~iu',$v[2])) return null;
                continue;
            }
            // Month-only answers support an internal review, never a countdown.
            $monthOnly=(($manual && !$field) || (($manual || $greeting) && $field==='date'))
                && preg_match('~\A(\pL+) (20\d\d)[.]?\z~iu',$v[2],$month);
            if ($monthOnly) {
                $names=explode(' ','январь февраль март апрель май июнь июль август сентябрь октябрь ноябрь декабрь');
                $index=array_search(mb_strtolower($month[1],'UTF-8'),$names,true);
                $local=(new DateTimeImmutable('@'.$today))->setTimezone(new DateTimeZone('Europe/Moscow'));
                $period=(int)$month[2]*100+$index+1;
                if ($index===false || $date || $period<(int)$local->format('Ym')
                    || (!$manual && $period>(int)$local->modify('+1 year')->format('Ym'))) return null;
                $date=true;
                if ($manual) continue;
            }
            $accepted=$monthOnly || ($field && ModeledConversionQuestionnaireContext::accepts($field,$v[2],$v[0]));
            // From the last customer turn walk only adjacent verified pairs
            // back to a direct request. An isolated number is not a request.
            if ($greeting) {
                $direct=$i===2*($answers-1) && $v[0]<=$previous && $v[0]>$now-14*self::DAY
                    && (string)$m['sender_id']===(string)$last['peer'] && trim((string)$m['external_message_id'])
                    && !preg_match('~\b(?:не|если|возможно|уже|пока|позже|отлож\pL*|обсуди\pL*|(?:по)?дума\pL*)\b~iu',$v[2])
                    && !in_array(Manager3IdeaInterest::classify($v[2],$v[1]),['decline','pause','courtesy'],true);
                if (!$i) $single=$direct;
                if ($direct && self::searchRequest($v[2])) $request=$v[0];
                $greeting=$direct && $accepted && !isset($fields[$field]);
                if ($greeting) $previous=$q[0];
            }
            if ($accepted) $fields[$field]=true;
            if ($monthOnly) continue;
            if ($field!=='date' && !preg_match('~\b(?:с|со|вылет) +\d~iu',$v[2])
                && !($request!==null && preg_match('~\bна \d~iu',$v[2]))
                && !($manual && self::future($v[2],$v[0],$now)!==null)) continue;
            $trip=Manager3TripFit::request($v[2],$v[0]);
            if (!isset($trip['from'],$trip['until']) || !empty($trip['unresolved'])
                || $trip['until']<$today || $date) return null;
            $date=true;
            if ($trip['from']===$trip['until']) $departure=intdiv($trip['from']-$today,self::DAY);
            // A self-contained request can replace four individual form answers.
            $complete=!$i && isset($trip['min_nights'],$trip['adults'])
                && preg_match('~\bвылет из \pL{2,}~iu',$v[2]);
        }
        // The old manually reviewed form can be incomplete. Never use a
        // count of arbitrary messages alone to promote a new waiting form.
        $full=$complete || isset($fields['date'],$fields['adults'],$fields['children'],$fields['nights']);
        $form=$full && ($departure!==null || $greeting || ($single && $complete));
        if ($request===null && !($date && ($form || ($manual && ($full || $answers>=4))))) return null;
        return ['kind'=>'first_check','at'=>$request??$at,'priority'=>1]+($departure===null?[]:['departure_days'=>$departure]);
    }

    /** A literal search request can stand on its own. Leave all dates to
     * the trip reader and never reinterpret a fragment or other response. */
    private static function searchRequest(string $text): bool
    {
        $day='\d{1,2}(?:[./]\d\d(?:[./](?:20)?\d\d)?| \pL+(?: 20\d\d)?)?';
        return preg_match('~\A(?:(?:здравствуйте|добрый день|пожалуйста)[ ,.!]+){0,2}'
            .'(?:подберите|рассчитайте|найдите|можете подобрать|можно подобрать|ищу|ищем)'
            .'(?:,? пожалуйста,?)? (?:(?:нам|мне) )?(?:тур|туры|пут[её]вку|варианты)'
            .'(?: (?:в|на) ((?!двоих|троих|четверых)[\pL-]{2,30}))?'
            .'(?: на (?:двоих|троих|четверых))?'
            .'(?:[,;.]? (?:с|со|вылет|на) '.$day.'(?:(?: по | до | *[-–—] *)'.$day.')?)?'
            .'[.?! ]*\z~iu',$text,$m)===1 && (!isset($m[1]) || Manager3TripFit::destination($m[1])!==null);
    }

    /** The tourist checked the price validity and where to book. Review only
     * a single short, receipted exchange. This is not a booking decision. */
    private static function considering(array $list,int $actor,int $now,string $text,string $answer): bool
    {
        if (!preg_match('~\b(?:забронировать|бронировать|для бронирования)\b~iu',$text)
            || !preg_match('~\b(?:сюда|в этот чат|здесь|куда)\b~iu',$text)
            || !preg_match('~\b(?:писать|написать|обращаться|обратиться)\b~iu',$text)
            || !preg_match('~\A(?:да|конечно|да,? сюда|пишите сюда)[ .!]*\z~iu',$answer)
            || preg_match('~[«»">]|https?:|\b(?:не|нет|друг\pL*|позже|отмен\pL*|уже)\b~iu',$text)) return false;
        $limit=$list[0]['mid'];
        $last=$now;
        $start=null;
        $price=false;
        foreach (array_slice($list,0,7) as $i=>$m) {
            $sent=$i%2===0;
            if (($i && $m['mid']>=$limit) || !($value=self::clean($m,$now))
                || $value[0]>$last || $value[0]<($start??$value[0])-3600
                || ($value[1]['type']??'message')!=='message' || !empty($value[1]['attachments'])
                || ($value[1]['project_key']??'anytour')!=='anytour' || !empty($value[1]['is_bot'])
                || $m['direction']!==($sent?'outbound':'inbound') || $m['sender_type']!==($sent?'manager':'customer')
                || ($sent && ((string)$m['sender_id']!==(string)$actor || !trim((string)$m['external_message_id'])))
                || (!$sent && (string)$m['sender_id']!==(string)$list[1]['sender_id'])
                || !$value[2] || self::stopped($value[2])) return false;
            $start??=$value[0];
            $last=$value[0];
            $limit=$m['mid'];
            if ($i<2) continue;
            if ($sent && Manager3OfferComparison::candidate($m['body'])) return $price;
            if (mb_strlen($value[2],'UTF-8')>160 || preg_match('~[«»">]|https?:|\b(?:друг\pL*|позже|дорог\pL*|замен\pL*|купил\pL*|не подходит|отлож\pL*)\b~iu',$value[2])
                || in_array(Manager3TurnSignals::classify($value[2],$value[1]),['support','declined'],true)) return false;
            if (!$sent && preg_match('~\b(?:до какого (?:времени|числа)|как долго|сколько времени|до когда)\b~iu',$value[2])
                && preg_match('~\b(?:цен[ауыое]|стоимост[ьи])\b~iu',$value[2])) $price=true;
        }
        return false;
    }

    private static function review(array $row,array $list,array $evidence,bool $manual,int $now,?string &$reason,
        ?int $pendingDay=null): ?array
    {
        $last=$list[0];
        $sent=$last['sender_type']==='manager';
        $at=$evidence['at'];
        $pos=null;
        foreach ($list as $i=>$m) if ((int)$m['mid']===$evidence['id']) { $pos=$i;break; }
        if ($pos===null || !($input=self::clean($list[$pos],$now)) || $input[0]!==$at
            || ($input[1]['type']??'message')!=='message') return null;
        if ($pendingDay!==null) {
            if ($pos!==0 || $last['sender_type']!=='customer' || $last['direction']!=='inbound') return null;
        } elseif ($sent) {
            $reason='no_receipt';
            if (!$pos || $last['direction']!=='outbound' || (string)$last['sender_id']!==(string)$row['manager_id']
                || !trim((string)$last['external_message_id']) || !$last['body'] || !($reply=self::clean($last,$now))
                || $reply[0]<$at || !empty($reply[1]['attachments']) || ($reply[1]['type']??'message')!=='message') return null;
            if (self::stopped($reply[2])) { $reason='no_action';return null; }
            $age=$now-$reply[0];
            $reason=$age>=7*self::DAY?'quiet':'waiting_customer';
        } elseif (!$manual || $pos>0 && !$row['first_reply']) return null;
        // A single adjacent photo can illustrate the chosen hotel. Never infer
        // text from it or skip over another statement, operator or new handoff.
        $photo=$input[1]['attachments']??[];
        if ($photo) {
            if (!is_array($photo) || count($photo)!==1 || !in_array($photo[0]['type']??null,['image','photo'],true)
                || !in_array($input[2],['','📎 Фото'],true) || !isset($list[$pos+1])
                || $list[$pos+1]['sender_type']!=='customer' || $list[$pos+1]['direction']!=='inbound'
                || !($previous=self::clean($list[$pos+1],$now)) || $at<$previous[0] || $at-$previous[0]>120
                || !empty($previous[1]['attachments'])) return null;
            $input=$previous;
        }
        [$stamp,$meta,$text]=$input;
        if ($text==='' || self::stopped($text) || mb_strlen($text,'UTF-8')>512) return null;
        $intent=Manager3IdeaSignals::timedIntent($text,$meta,$stamp);
        if ($intent['support']) return null;
        $day=$intent['booking_day']??null;
        if ($pendingDay!==null && $day!==$pendingDay) return null;
        if ($day!==null && ($pos===0 || ($sent && $pos===1))) {
            // The booking day is not a departure or an outcome. Only the
            // original turn can establish the end of the requested window.
            $trip=Manager3TripFit::request($text,$stamp);
            if (isset($trip['until']) && empty($trip['unresolved']) && $now>=$trip['until']+self::DAY) return null;
            if ($now>=$day+self::DAY) {
                // One high-priority day, then a lower review. The date,
                // never a refresh or a courtesy, determines its age.
                $result=['kind'=>'decision','at'=>$stamp,'priority'=>2,'follow_up'=>true];
                if ($now>=$day+2*self::DAY) {
                    $result+=['unresolved'=>true,'recent_decision'=>$now<$day+8*self::DAY];
                }
                return $result;
            }
            return ['kind'=>'decision','at'=>$stamp,'priority'=>$now>=$day?0:1];
        }
        // The narrow exception for dated decisions cannot revive other
        // classes of old work (including an unacknowledged questionnaire).
        if ($photo || $at<=$now-30*self::DAY) return null;
        if (($sent && $pos===1 || !$sent && $pos===0) && ($terms=self::terms($list,$now,(int)$row['manager_id']))) return $terms;
        if (!$sent && $row['first_reply']) return self::firstCheck($list,$evidence,$now,true);
        if ($sent && $age>=self::DAY && $age<=14*self::DAY && !$manual
            && (preg_match('~\A(?:здравствуйте|добрый (?:день|вечер)|доброе утро)[ .,!–—-]*(?:менеджер подключил(?:ся|ась)[.!]*)?\z~iu',$reply[2])
                || ($age<Manager3IdeaObligations::PROMISE_AGE && self::holdingReply($reply[2])))) {
            return self::firstCheck($list,$evidence,$now,false,$reply);
        }
        if (!$sent) {
            $prior=$list[$pos+1]??null;
            if (!$prior || $prior['sender_type']!=='manager' || (string)$prior['sender_id']!==(string)$row['manager_id']
                || $prior['direction']!=='outbound' || !($delivery=self::clean($prior,$now)) || $delivery[0]>$at
                || !trim((string)$prior['external_message_id']) || !Manager3OfferComparison::candidate((string)$prior['body'])) return null;
            if (self::changed($text,$at,$now)) return ['kind'=>'changes','at'=>$at,'priority'=>-1];
            return null;
        }
        if ($age<self::DAY && Manager3OfferComparison::candidate($last['body'])) $reason='recent_offer';
        if ($age>14*self::DAY) return null;
        // A substitution explicitly stated by the manager belongs to this
        // delivery even when a bot acknowledgement separates it from the form.
        // Never tie a customer's older budget or dates across that gap.
        if ($age>=1800 && Manager3OfferComparison::declaredChange($last['body'])) {
            return ['kind'=>'changes','at'=>$at,'priority'=>0];
        }
        if ($pos!==1 || $age<self::DAY) return null;
        if (!$manual && $age<7*self::DAY && self::considering($list,(int)$row['manager_id'],$now,$text,$reply[2]))
            return ['kind'=>'terms','at'=>$at,'priority'=>2];
        $departure=self::future($text,$at,$now);
        // A link may be the only trace of a revised selection. Keep the
        // review tied to the actual request. Never assume a price or fit.
        if (!$manual && $departure!==null && $departure<=21 && $at>$now-14*self::DAY
            && preg_match('~\b(?:хочу|хотим|ищу|нужен|подберите|предложите)\b~iu',$text)
            && preg_match('~\b\d{1,2} *(?:дн(?:я|ей)|ноч(?:ь|и|ей))\b~iu',$text)
            && Manager3TripFit::destination($text)!==null
            && !preg_match('~[«»">]|https?:|\b(?:не|нет|если|может|возможно|позже|отлож\pL*|подума\pL*)\b~iu',$text)
            && preg_match('~\b(?:подборк\pL*|рассмотреть варианты (?:вашего )?отдыха)\b~iu',$reply[2])
            && preg_match('~https://[^\s<>]+~iu',$reply[2])
            && !ManagerSelectionPackagePrice::parse($last['body'])) {
            return ['kind'=>'opportunity','at'=>$at,'priority'=>0];
        }
        // Asking for cheaper alternatives with new, imminent dates can
        // outlive a generic answer about the price floor. Require the exact
        // preceding selection. No quoted amount or consent is carried over.
        if ($departure!==null && $departure<=7 && $age<7*self::DAY
            && preg_match('~\b(?:дешевле|подешевле)\b~iu',$text)
            && !preg_match('~[«»"“”>]|https?:|\b(?:не|нет|если|может|возможно|позже|подума\pL*)\b~iu',$text)
            && preg_match('~^(?:это )?нижняя граница (?:бюджета|цены)(?: для выбранного направления)?[.!]?$~iuD',$reply[2])
            && ($prior=$list[2]??null) && $prior['sender_type']==='manager' && $prior['direction']==='outbound'
            && (string)$prior['sender_id']===(string)$row['manager_id'] && trim((string)$prior['external_message_id'])
            && ($proposal=self::clean($prior,$now)) && $proposal[0]<=$at && $at-$proposal[0]<=self::DAY
            && ($proposal[1]['type']??'message')==='message' && empty($proposal[1]['attachments'])
            && !self::stopped($proposal[2]) && Manager3OfferComparison::candidate((string)$prior['body'])) {
            return ['kind'=>'changes','at'=>$at,'priority'=>0,'floor'=>true];
        }
        if (!Manager3OfferComparison::candidate($last['body'])) return null;
        $budget=self::budget($text);
        if ($budget===null && preg_match('~\b(?:ещ[её]|друг\pL*|вместо|лучше|поменя\pL*)\b~iu',$text)) {
            foreach (array_slice($list,2) as $m) {
                if (!($older=self::clean($m,$now)) || $older[0]>$at || $at-$older[0]>self::DAY) break;
                if ($m['sender_type']!=='customer') continue;
                if (($older[1]['type']??'message')!=='message' || !empty($older[1]['attachments']) || self::stopped($older[2])) break;
                if (preg_match('~\bбюджет~iu',$older[2])) { $budget=self::budget($older[2]);break; }
            }
        }
        if ($budget!==null) {
            // The sender explicitly proposed expanding the stated total.
            // No amount is inferred from free-form hotel descriptions.
            if (preg_match('~\b(?:рассмотреть увеличени[ея] бюджета|увеличить бюджет|выше вашего бюджета)\b~iu',$reply[2])
                && preg_match('~\d\s*(?:₽|RUB|руб)~iu',$reply[2])) return ['kind'=>'changes','at'=>$at,'priority'=>0];
            $prices=[];
            foreach (ManagerSelectionPackagePrice::parse($last['body']) as $o) {
                if (!$o['amount']) { $prices=[];break; }
                $prices[]=$o['amount'];
            }
            if (!$prices && $departure!==null && self::budgetReview($last['body'],$reply[0],$now,$budget,$departure))
                return ['kind'=>'opportunity','at'=>$at,'priority'=>-1];
            if ($prices && min($prices)>$budget*1.05) return ['kind'=>'changes','at'=>$at,'priority'=>0];
            if ($prices && $departure!==null && $departure<=21 && min($prices)<=$budget*1.05)
                return ['kind'=>'opportunity','at'=>$at,'priority'=>-1];
        }
        // Priced, structured trips already have a stricter route, fit and date check.
        if ($departure!==null && $departure<=3 && $age<7*self::DAY
            && !ManagerSelectionPackagePrice::parse($last['body'])
            && preg_match('~\b(?:стоимость|стоит|стоить|цен[ау]|вылет|подберите)\b~iu',$text))
            return ['kind'=>'opportunity','at'=>$at,'priority'=>-2];
        return null;
    }

    /** The preliminary budget paragraph contains "если" and "от", both
     * ambiguous in prices. Admit only complete hotel/date/total blocks after
     * that exact introduction. Never relax the shared package parser. */
    private static function budgetReview(string $body,int $sent,int $now,int $budget,int $departure): bool
    {
        $text=preg_replace('~\h+~u',' ',trim($body))??'';
        $start='~\A(?:Направляю варианты с минимальной стоимостью на данный момент\. '
            .'Это нижняя граница бюджета для выбранного направления\. )?'
            .'Если рассматриваете только этот бюджет, можем отталкиваться от этих вариантов: *\R\s*(?=🌴)~iu';
        $blocks=preg_replace($start,'',$text,1,$removed);
        if (!$removed || !$blocks || $departure>21) return false;
        if (ManagerSentSelectionPage::eligible($body)) {
            $blocks=preg_replace('~\s+Подробнее здесь: https?://(?:www\.)?qui-quo\.ru/[a-z0-9]{4}-[a-z0-9]{4}\z~iu','',$blocks);
        }
        $lines=preg_split('~\s*\R\s*~u',$blocks,-1,PREG_SPLIT_NO_EMPTY);
        if (!$lines || count($lines)%3!==0 || count($lines)>90) return false;
        foreach ($lines as $i=>$line) {
            $pattern=match($i%3) {
                0=>'~^🌴 [\pL\pM\d .&’\'()/-]{2,96} [1-5][*★⭐]$~uD',
                1=>'~^📅 \d\d\.\d\d на [1-9]\d?(?:\+[1-3])? ноч(?:ь|и|ей)$~uD',
                2=>'~^🔥 [1-9][\d ]{4,9} (?:RUB|₽)$~uD',
            };
            if (!preg_match($pattern,$line)) return false;
        }
        $offers=ManagerSelectionPackagePrice::parse($blocks);
        if (count($offers)*3!==count($lines)) return false;
        $close=false;
        foreach ($offers as $o) {
            if (!$o['amount'] || !$o['date_from'] || !$o['nights']) return false;
            $days=self::future('с '.$o['date_from'],$sent,$now);
            if ($days!==null && $days<=21 && abs($days-$departure)<=3 && $o['amount']<=$budget*1.05) $close=true;
        }
        return $close;
    }

    private static function future(string $text,int $at,int $now): ?int
    {
        if (!preg_match('~\b(?:с|со|вылет|на|после) +(\d{1,2}(?:-?(?:ого|го))? (?:января|февраля|марта|апреля|мая|июня|июля|августа|сентября|октября|ноября|декабря)(?: 20\d\d)?|\d{1,2}[./]\d\d(?:[./]20\d\d)?)(?![\d./]\d)~iu',$text,$m)) return null;
        $date=Manager3TripFit::request('с '.preg_replace('~-?(?:ого|го) ~iu',' ',$m[1]),$at)['from']??null;
        if (!$date || $date+self::DAY<=$now) return null;
        return (int)ceil(($date-$now)/self::DAY);
    }

    private static function changed(string $text,int $at,int $now): bool
    {
        if (preg_match('~[«»"“”>]|https?:|\b(?:если|может|возможно|позже|подума\pL*)\b~iu',$text)) return false;
        if (!preg_match('~\b(?:теперь|поменя\pL*|измен\pL*|вместо|перен\pL*|новы[йе]|нужен|нужна|нужно|только)\b~iu',$text)) return false;
        return self::future($text,$at,$now)!==null || self::budget($text)!==null
            || preg_match('~\b(?:прямой (?:рейс|перел[её]т)|без пересад\pL*|перв\pL* лини\pL*|собственн\pL* пляж|вс[её] включено|[1-5] зв[её]зд\pL*|без детей|[1-9] взросл\pL*)\b~iu',$text)===1;
    }

    private static function budget(string $text): ?int
    {
        if (preg_match('~\b(?:на (?:одного|человека)|за (?:день|ночь)|доллар\pL*|евро|USD|EUR)\b|[$€]~iu',$text)) return null;
        if (!preg_match('~\bбюджет\w* *[:–—-]? *(?:до|[+±]-?)? *(\d{2,4})(?: *[-–—] *(\d{2,4}))? *(тыс\pL*|000|т\.?р\.?)?(?!\d)~iu',$text,$m)) return null;
        $max=(int)(($m[2]??'')!==''?$m[2]:$m[1]);
        if (empty($m[3]) && empty($m[2])) return null;
        return $max>=20 && $max<=3000 ? $max*1000 : null;
    }

    public static function card(array $check,int $id,int $value): array
    {
        $decision=$check['kind']==='decision';
        $kind=$decision && !empty($check['follow_up'])?'checkout':$check['kind'];
        $idea=['action'=>in_array($kind,['decision','checkout'],true)?'check_booking':'check_offer','reason'=>'review','ghost'=>false];
        if ($kind!=='links') $idea['sales_check']=$kind;
        return ['idea'=>$idea,
            'idea_next'=>'review','turn'=>null,'due'=>null,'task_id'=>null,'sales_review'=>true,
            'sort'=>[$decision?1:5,$check['priority'],-$value,-$check['at'],1,PHP_INT_MAX,1,1,1,$id]];
    }
}
