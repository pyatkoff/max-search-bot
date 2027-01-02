<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3IdeaValue.php';
require_once __DIR__.'/Manager3OfferComparison.php';
require_once __DIR__.'/ManagerSentSelectionSnapshot.php';

/**
 * Private annotation of an already admitted open forecast. A later question,
 * acknowledgement or manager reply can follow the selection. Nothing here
 * establishes a new action, customer intent, permission to send or a price.
 */
final class Manager3OfferHistory
{
    /** @param array<int,array> $current current authorized conversations from Manager3IdeaValue
     *  @return array<int,array> one outcome per detected selection, no text or identities
     */
    public static function read(PDO $pdo,array $current,int $now,bool $legacy=false,?array &$evidence=null): array
    {
        if (!$current || count($current)>200 || $pdo->inTransaction()) return [];
        $allowed=[];
        foreach ($current as $id=>$row) {
            if ($id!==(int)$row['id'] || $id<1 || !$row['latest_message_id'] || $row['excluded']
                || !in_array($row['channel'],['telegram','max','website'],true)) continue;
            $allowed[$id]=$row;
        }
        if (!$allowed) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $hints=self::hints($pdo,array_keys($allowed),$mysql);
        if (!$hints) return [];
        $markers=$out=[];
        $scopes=Manager3DialogueActivity::scopes($pdo,array_intersect_key($allowed,$hints),$mysql,$now,$markers);
        foreach (array_diff_key($markers,$scopes) as $id=>$_) {
            if ($hints[$id]['offer_id']) {
                if ($evidence!==null) $evidence['reason'][$id]='scope';
                $out[$id]=['status'=>'unverified','fresh'=>false,'offer_id'=>(int)$hints[$id]['offer_id'],
                    'latest_id'=>(int)$allowed[$id]['latest_message_id']];
            }
        }
        foreach (array_chunk($scopes,16,true) as $page) {
            $published=$links=[];
            foreach (Manager3DialogueActivity::recent($pdo,$page,$mysql,true) as $id=>$rows) {
                if (!isset($page[$id])) continue;
                $result=self::review($page[$id],$hints[$id],$rows,$now,$published,$links,$legacy,$evidence);
                if ($result) $out[$id]=$result;
            }
            if ($links) self::applySnapshots($pdo,$links,$out,$now,$legacy,$evidence);
            if ($published) {
                require_once __DIR__.'/Manager3PublishedOffers.php';
                foreach (Manager3PublishedOffers::read($pdo,$published) as $id=>$options) {
                    $turns=$published[$id]['turns'];
                    $turns[$published[$id]['index']]['options']=$options;
                    $out[$id]=self::compare($turns,$published[$id]['index'],$now,$legacy,null,$reason)+$out[$id];
                    if ($evidence!==null) $evidence['reason'][$id]=$reason;
                }
            }
        }
        return $out;
    }

    /** Recheck a bounded batch through the same receipt and conversation guards.
     * An unrelated no_request status never overrides a direct comparison. */
    public static function parallelLimits(PDO $pdo,array $pending,int $now): array
    {
        $evidence=$ids=[];
        try {
            $history=self::read($pdo,$pending,$now,false,$evidence);
        } catch (Throwable $unavailable) {
            return [];
        }
        foreach ($history as $id=>$row) {
            if (($evidence['reason'][$id] ?? null)==='parallel_limits' && $row['status']==='no_request'
                && $row['offer_id']===$row['latest_id'] && $row['latest_id']===(int)$pending[$id]['latest_message_id']) $ids[]=$id;
        }
        return $ids;
    }

    /** One existence check per page. For hits only, the canonical reader
     * verifies the original private observation against the exact send.
     * Never refresh a selection link or trust its current remote contents. */
    private static function applySnapshots(PDO $pdo,array $links,array &$out,int $now,bool $legacy,?array &$evidence): void
    {
        $marks=implode(',',array_fill(0,count($links),'?'));
        try {
            $q=$pdo->prepare("SELECT message_id FROM manager_sent_selection_snapshots WHERE message_id IN ($marks)");
            $q->execute(array_keys($links));
            $ids=$q->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $e) {
            if ((int)($e->errorInfo[1] ?? 0)===1146 || str_contains($e->getMessage(),'no such table:')) return;
            throw $e;
        }
        foreach ($ids as $mid) {
            [$id,$turns,$index]=$links[$mid];
            $send=$turns[$index];
            $snapshot=ManagerSentSelectionSnapshot::forMessage($pdo,$id,(int)$mid,$send['text'],$send['at'],$now);
            if (!$snapshot) continue;
            // A customer may have answered before the worker observed the
            // page. Such a page cannot even explain the original choice.
            foreach (array_slice($turns,$index+1) as $later) {
                if ($later['role']!=='customer') continue;
                if ($later['at']===null || $later['at']<$snapshot['observed_at_unix']) continue 2;
                break;
            }
            $options=Manager3OfferComparison::snapshotOptions($snapshot);
            if (!$options) continue;
            $turns[$index]['options']=$options;
            if ($evidence!==null) $evidence[$id]='snapshot';
            $out[$id]=self::compare($turns,$index,$now,$legacy,$snapshot['observed_at_unix'],$reason)+$out[$id];
            if ($evidence!==null) $evidence['reason'][$id]=$reason;
        }
    }

    /** Scan manager sends in every dialogue, including older ones. Only
     * an unmistakable selection outside the bounded window can count as
     * unverified. A loose hint (currency, hotel, link) never counts by itself.
     * Do not retrieve a single message body until admission is rechecked. */
    private static function hints(PDO $pdo,array $ids,bool $mysql): array
    {
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $idx=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $events=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        // Binary markers work even on an utf8mb3 connection and avoid loose
        // collations equating unrelated supplementary-plane characters.
        $binary=$mysql ? 'BINARY' : 'BLOB';
        $has=static fn(string $literal):string=>"INSTR(CAST(m.text AS $binary),X'".bin2hex($literal)."')>0";
        $card="INSTR(m.metadata_json,'\"tour_selection\"')>0";
        $fast="$card OR ".implode(' OR ',array_map($has,['🔥','📅','✈','→','➜','🏨','🌴','*','★','⭐','₽','руб',
            'Руб','РУБ','отель','Отель','ОТЕЛЬ']))." OR INSTR(LOWER(m.text),'rub')>0 OR INSTR(LOWER(m.text),'http')>0";
        $certain="$card OR INSTR(LOWER(m.text),'://qui-quo.ru/')>0 OR INSTR(LOWER(m.text),'://www.qui-quo.ru/')>0 OR (".$has('📅').' AND '.$has('🔥').") OR
            (INSTR(LOWER(m.text),'http')>0 AND (".$has('подборк').' OR '.$has('Подборк').'))';
        $q=$pdo->prepare("SELECT a.cid,a.offer_id,ev.event_type,w.id AS waiting_id,
                CASE WHEN LENGTH(w.payload_json)<=8192 THEN w.payload_json END AS waiting_meta,
                CASE WHEN LENGTH(ev.payload_json)<=8192 THEN ev.payload_json END AS event_meta
            FROM (SELECT m.conversation_id cid,MAX(CASE WHEN $certain THEN m.id END) offer_id
                FROM messages m$idx WHERE m.conversation_id IN ($marks)
                AND m.sender_type='manager' AND m.direction='outbound' AND ($fast) GROUP BY m.conversation_id) a
            LEFT JOIN conversation_events ev ON ev.id=(SELECT e.id FROM conversation_events e$events
                WHERE e.conversation_id=a.cid AND e.event_type IN
                    ('manager_reassigned','manager_released','ai_resumed','conversation_closed','conversation_reopened')
                ORDER BY e.id DESC LIMIT 1)
            LEFT JOIN conversation_events w ON w.id=(SELECT v.id FROM conversation_events v$events
                WHERE v.conversation_id=a.cid AND v.event_type='waiting_manager' ORDER BY v.id DESC LIMIT 1)");
        $q->execute($ids);
        $out=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) $out[(int)$row['cid']]=$row;
        return $out;
    }

    private static function review(array $item,array $hint,array $rows,int $now,array &$published,array &$links,bool $legacy,?array &$evidence): array
    {
        ksort($rows,SORT_NUMERIC);
        $latest=(int)$item['latest_message_id'];
        $tail=$rows[$latest] ?? null;
        if (!$tail || array_key_last($rows)!==$latest || $item['channel']!==$tail['platform_now']
            || !$tail['recipient']) return [];
        foreach (['customer_id','customer_channel_id','manager_id','status','source_id'] as $name) {
            if ((string)$item[$name] !== (string)$tail[$name]) return [];
        }
        $first=array_key_first($rows);
        $older=(int)$hint['offer_id'];
        $offer=$older>0 && $older<$first ? $older : null;
        $turns=$cards=[];
        $previous=$customer=0;
        $boundary=$hint['event_type']!==null ? ConversationRecordClock::read($hint['event_meta']) : 0;
        $waiting=(int)$hint['waiting_id'];
        $requested=$waiting ? ConversationRecordClock::read($hint['waiting_meta']) : 0;
        $sent=null;
        foreach ($rows as $id=>$r) {
            $meta=json_decode($r['meta'] ?? '',true,32);
            $at=ConversationRecordClock::read($r['meta']);
            $role=$r['sender_type'];
            $text=$r['body'];
            $candidate=$role==='manager' && $r['direction']==='outbound'
                && ((is_string($meta['tour_selection'] ?? null) && preg_match('/\A[a-f0-9]{32}\z/D',$meta['tour_selection']))
                    || ($text===null && $id===$older) || (is_string($text) && Manager3OfferComparison::candidate($text)));
            if ($candidate) {
                $offer=$id;
                $sent=$at;
                if (isset($meta['tour_offer_id'])) $cards[count($turns)]=$meta;
                $index=count($turns);
            }
            $verified=$at!==null && $at>=$previous && $at<=$now && $boundary!==null && $at>$boundary
                && is_array($meta) && is_string($text) && preg_match('//u',$text)
                && self::valid($item,$r,$meta,$customer,$waiting,$requested,$at)
                && Manager3DialogueActivity::verified($item,$r,$at);
            if ($role==='customer' && ($meta['type'] ?? 'message')!=='callback') $customer=$id;
            if ($at!==null) $previous=max($previous,$at);
            $turns[]=['id'=>$id,'at'=>$at,'role'=>$role,'text'=>$verified ? $text : '',
                'verified'=>$verified,'offer'=>$candidate,'questionnaire_only'=>$role==='customer' && !empty($item['empty_observation'])];
        }
        if (!$offer) return [];
        $base=['offer_id'=>$offer,'latest_id'=>$latest,'fresh'=>false];
        // A handoff before the manager replies may follow a completed form.
        // Only a new request after the selection severs that link.
        if (!empty($item['new_handoff']) || !empty($item['restart']) || $item['status']!=='manager'
            || ($sent!==null && $requested!==null && $requested>$sent)) {
            return ['status'=>'changed']+$base;
        }
        if ($offer<$first || !empty($item['receipt_failed']) || $item['channel']==='website') {
            if ($evidence!==null) $evidence['reason'][$item['id']]=$offer<$first ? 'history_window'
                : (!empty($item['receipt_failed']) ? 'receipt' : 'scope');
            return ['status'=>'unverified']+$base;
        }
        // Distinguish an undated legacy send from a dated send rejected
        // by the delivery checks. Neither is permission to infer a date.
        if ($evidence!==null && $sent===null) $evidence['missing_clock'][$item['id']]=true;
        if ($evidence!==null && $turns[$index]['verified']) {
            $evidence[$item['id']]=isset($cards[$index]) ? 'cards'
                : (ManagerSentSelectionPage::eligible($turns[$index]['text']) ? 'link' : 'text');
        }
        if (isset($cards[$index])) {
            if ($evidence!==null) $evidence['reason'][$item['id']]='cards';
            // A card ordinal is meaningful only across one uninterrupted,
            // fully delivered publication, with the original reply frontier.
            $publication=$cards[$index]['tour_selection'] ?? null;
            if (is_string($publication) && preg_match('/\A[a-f0-9]{32}\z/D',$publication)) {
                $group=[];
                for ($i=$index; $i>=0 && ($cards[$i]['tour_selection'] ?? null)===$publication; --$i) {
                    if (!$turns[$i]['verified'] || count($group)>=20) return ['status'=>'unverified']+$base;
                    $group[]=['offer'=>$cards[$i]['tour_offer_id'],'mid'=>$turns[$i]['id'],
                        'body'=>$turns[$i]['text'],'meta'=>$rows[$turns[$i]['id']]['meta'],
                        'boundary'=>$cards[$i]['_manager_reply_boundary'] ?? null];
                }
                $published[(int)$item['id']]=compact('publication','turns','index','latest')
                    + ['cards'=>array_reverse($group),'manager'=>(int)$item['manager_id'],'channel'=>$item['channel'],
                        'customer'=>(int)$item['customer_id'],'recipient'=>(int)$item['customer_channel_id']];
            }
            return ['status'=>'unverified']+$base;
        }
        $link=$turns[$index]['verified'] && ManagerSentSelectionPage::eligible($turns[$index]['text']);
        if ($legacy && $link && !(str_contains($turns[$index]['text'],'🔥') && str_contains($turns[$index]['text'],'📅'))) {
            $links[$offer]=[(int)$item['id'],$turns,$index];
            return ['status'=>'no_options']+$base;
        }
        $result=self::compare($turns,$index,$now,$legacy,null,$reason);
        if (!$legacy && $link) {
            if (($result['status'] ?? '')==='no_options') $links[$offer]=[(int)$item['id'],$turns,$index];
            if ($evidence!==null && (($result['status'] ?? '')!=='no_options'
                || preg_match('~🔥|📅|₽|\bRUB\b|\bруб~iu',$turns[$index]['text']))) $evidence[$item['id']]='text';
        }
        if ($evidence!==null && $reason==='calendar') $evidence[$item['id']]='calendar';
        if ($evidence!==null && $reason!==null) $evidence['reason'][$item['id']]=$reason;
        return ($result ?: ['status'=>'unverified'])+$base;
    }

    /** A later change may invalidate the live offer without making the
     * original delivery unknowable. Replay only the authorized prefix.
     * Never pass a historical fit to the live odds or the observation job. */
    private static function compare(array $turns,int $index,int $now,bool $legacy,?int $observed=null,?string &$reason=null): array
    {
        $result=Manager3OfferComparison::evaluate($turns,$now,$legacy,$reason);
        $offer=$turns[$index];
        if ($offer['verified'] && $offer['at']!==null && $offer['at']<=$now
            && in_array($result['status'] ?? null,['expired','changed','unverified'],true)) {
            $atSend=Manager3OfferComparison::evaluate(array_slice($turns,0,$index+1),$observed ?? $offer['at'],$legacy);
            if (($atSend['status'] ?? null)==='compared' && $atSend['offer_id']===$offer['id']) {
                $result['sent_fit']=$atSend['fit'];
            }
        }
        return $result;
    }

    /** Only the sender's own words. Do not copy contact cards, quoted bodies,
     * commands, edited versions or the bot behind a navigation button. */
    private static function valid(array $item,array $r,array $meta,int $customer,int $waiting,?int $requested,int $at): bool
    {
        if (($meta['project_key'] ?? 'anytour')!=='anytour' || ($meta['type'] ?? 'message')!=='message'
            || !empty($meta['is_deleted']) || !empty($meta['is_hidden']) || !empty($meta['is_spam'])
            || !empty($meta['is_bot']) || isset($meta['edited_at']) || !empty($meta['forwarded'])
            || !empty($meta['is_forwarded']) || !empty($meta['forward_origin']) || !empty($meta['linked_message'])) return false;
        if ($r['sender_type']==='customer') {
            if (!$r['peer'] || !$r['delivered'] || $r['direction']!=='inbound' || !empty($meta['attachments'])
                || !$r['substantive'] || $r['restart']) return false;
            return $item['profile_id']===null || $item['empty_observation'] ||
                isset($item['evidence']['message:journal:'.$r['journal_id']]);
        }
        if ($r['direction']!=='outbound') return false;
        if ($r['sender_type']!=='manager') return $r['automated'] && in_array($r['sender_type'],['ai','system'],true);
        if (!$r['owned'] || !$r['delivered']) return false;
        if (!array_key_exists('_manager_reply_boundary',$meta)) return $requested!==null && $requested<$at;
        $proof=$meta['_manager_reply_boundary'];
        return $customer>0 && ($proof['version'] ?? null)===1 && ($proof['customer_message_id'] ?? null)===$customer
            && ($proof['request_event_id'] ?? null)===$waiting;
    }
}
