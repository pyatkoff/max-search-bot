<?php
declare(strict_types=1);
require_once __DIR__.'/ModeledConversionQuestionnaireContext.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/Manager3TripFit.php';
require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/ModeledConversionStream.php';

/** Project adjacent questions and answers for an already admitted live conversation.
 *  No transcript, customer identity or answer references leave this read. */
final class Manager3TripAnswers
{
    /** Journal identity and payload verification fields for the joined message j. */
    public static function journalFields(bool $mysql): string
    {
        $doc="CASE WHEN JSON_VALID(j.snapshot_json) THEN j.snapshot_json ELSE '{}' END";
        $fields=[];
        foreach (['source_status','payload_status','source_id','source_kind','project_key','platform','customer_key',
            'conversation_id','source_created_at_unix','payload_sha256'] as $name) {
            $value="JSON_EXTRACT($doc,'$.$name')";
            $fields[]=($mysql ? "JSON_UNQUOTE($value)" : $value)." AS $name";
        }
        return implode(',',$fields);
    }

    /** The participation projection requests presence bits instead of
     * returning text or interpreting any previous trip. */
    private static function rows(PDO $pdo,array $permitted,?int $from=null): array
    {
        if (!$permitted) return [];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $parts=$params=[];
        foreach ($permitted as $id=>$item) {
            $parts[]='SELECT * FROM (SELECT id FROM messages WHERE conversation_id=? AND id<=? ORDER BY id DESC LIMIT 16) recent';
            array_push($params,$id,$item['input_id']);
        }
        // Keep an invalid row as a barrier. Filtering it out could join an old
        // questionnaire to a new answer. Never search behind the first broken pair.
        $batch=implode(' UNION ALL ',$parts);
        $fields=self::journalFields($mysql);
        $body=$from===null ? 'CASE WHEN LENGTH(s.text)<=1024 THEN s.text END'
            : "CASE WHEN TRIM(s.text)<>'' AND SUBSTR(TRIM(s.text),1,1)<>'/' THEN '1' END";
        $rows=[];
        try {
            $q=$pdo->prepare("SELECT s.id,s.conversation_id cid,s.direction,s.sender_type,s.channel,
                $body AS body,
                CASE WHEN LENGTH(s.metadata_json)<=4096 THEN s.metadata_json END meta,
                y.customer_key customer,y.conversation_id scope_id,y.platform source_channel,y.journal_id,j.observed_at_unix,
                $hash digest,$fields
                FROM ($batch) turns JOIN messages s ON s.id=turns.id
                LEFT JOIN modeled_conversion_profile_sources y ON y.project_key='anytour'
                    AND y.source_kind='message' AND y.source_id=s.id AND y.source_status='present'
                LEFT JOIN modeled_conversion_stream_versions j ON j.id=y.journal_id AND j.project_key=y.project_key
                    AND j.source_kind='message' AND j.source_id=s.id AND j.version_no=1
                    AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions next_j
                        WHERE next_j.project_key=j.project_key AND next_j.source_kind=j.source_kind
                            AND next_j.source_id=s.id AND next_j.version_no>1)
                ORDER BY s.conversation_id,s.id DESC");
            $q->execute($params);
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['cid'];
                if (!isset($permitted[$id])) continue;
                $item=$permitted[$id];
                $at=ConversationRecordClock::read($r['meta']);
                $valid=$at!==null && $at<=$item['input_at'] && $at>=($from ?? $item['input_at']-7200)
                    && $r['journal_id']<=$item['cursor'] && $r['observed_at_unix']>=$at
                    && $r['observed_at_unix']<=$item['cutoff'] && $r['source_status']==='present'
                    && $r['payload_status']==='copied' && $r['source_kind']==='message' && $r['project_key']==='anytour'
                    && (string)$r['source_id']===(string)$r['id'] && $r['channel']===$item['channel']
                    && $r['platform']===$item['channel'] && $r['source_channel']===$item['channel']
                    && (string)$r['customer']===(string)$item['customer_id']
                    && (string)$r['customer_key']===(string)$item['customer_id'] && (int)$r['scope_id']===$id
                    && (string)$r['conversation_id']===(string)$id && (int)$r['source_created_at_unix']===$at
                    && $r['digest']===$r['payload_sha256'] && is_string($r['body']);
                $rows[$id][]=$valid ? $r+['at'=>$at] : null;
            }
        } catch (PDOException $unavailable) {
            return [];
        }
        return $rows;
    }

    /** Count only independently admitted human turns preceding a control.
     * No inference about the author of the control itself. */
    public static function participation(PDO $pdo,array $permitted,int $from): array
    {
        $out=[];
        foreach (self::rows($pdo,$permitted,$from) as $id=>$list) {
            $item=$permitted[$id];
            foreach ($list as $message) {
                if (!$message || (int)$message['id']>=(int)$item['input_id']
                    || $message['sender_type']!=='customer' || $message['direction']!=='inbound'
                    || !isset($item['refs']['message:journal:'.$message['journal_id']])) continue;
                $meta=json_decode($message['meta'],true,32);
                if (!is_array($meta) || ($meta['type'] ?? 'message')!=='message' || !empty($meta['is_bot'])
                    || !empty($meta['is_deleted']) || !empty($meta['is_spam']) || isset($meta['edited_at'])
                    || !empty($meta['forwarded']) || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])
                    || !empty($meta['linked_message']) || ($meta['project_key'] ?? 'anytour')!=='anytour') continue;
                if (!isset($out[$id]) && isset($item['question'])
                    && ($item['question']['id']!==(int)$message['id'] || $item['question']['at']!==$message['at'])) break;
                $out[$id] ??= ['last'=>$message['at'],'count'=>0];
                ++$out[$id]['count'];
            }
        }
        return $out;
    }

    public static function read(PDO $pdo,array $permitted,?array &$turns=null): array
    {
        $turns=[];
        $rows=self::rows($pdo,$permitted);
        $out=[];
        foreach ($rows as $id=>$list) {
            if ((int)($list[0]['id'] ?? 0)!==(int)$permitted[$id]['input_id']) continue;
            // A short answer such as "7" may still represent a substantial
            // verified exchange. Count participation separately from trip facts.
            $count=0;
            $last=PHP_INT_MAX;
            foreach ($list as $message) {
                if (!$message || $message['at']>$last) break;
                $last=$message['at'];
                $meta=json_decode($message['meta'],true,32);
                if (!is_array($meta) || !empty($meta['is_deleted']) || isset($meta['edited_at'])
                    || !empty($meta['forwarded']) || !empty($meta['is_forwarded']) || !empty($meta['forward_origin'])
                    || !empty($meta['linked_message']) || !empty($meta['attachments']) || ($meta['project_key'] ?? 'anytour')!=='anytour') break;
                if ($message['sender_type']==='ai' && $message['direction']==='outbound') continue;
                if ($message['sender_type']!=='customer' || $message['direction']!=='inbound'
                    || !isset($permitted[$id]['refs']['message:journal:'.$message['journal_id']])
                    || ($meta['type'] ?? 'message')!=='message' || !empty($meta['is_bot'])
                    || trim($message['body'])==='' || str_starts_with(ltrim($message['body']),'/')) break;
                ++$count;
            }
            if ($count) $turns[$id]=$count;
            $answers=self::pairs($list,$permitted[$id]['refs']);
            if ($answers) $out[$id]=$answers;
        }
        return $out;
    }

    /** A complete form may establish a pending request and its timing only. */
    public static function confirmedDates(array $answers): array
    {
        if (!isset($answers['adults'],$answers['children'],$answers['min_nights'],$answers['destination'],
            $answers['from'],$answers['until'])) return [];
        return ['from'=>$answers['from'],'until'=>$answers['until']];
    }

    /** Only for an admitted, explicitly acknowledged turn with no profile or
     * journal at all. Never skip a broken pair to recover earlier dates. */
    public static function nativeDates(array $list,int $inputAt): array
    {
        $rows=[];
        foreach ($list as $message) {
            $at=ConversationRecordClock::read($message['meta']);
            if ($at===null || (!$rows && $at!==$inputAt) || $at>$inputAt || $at<$inputAt-7200
                || ($message['sender_type']==='ai' && isset($message['sender_id']))
                || !is_string($message['body'])) break;
            $rows[]=$message+['at'=>$at];
        }
        return self::confirmedDates(self::pairs($rows,null));
    }

    private static function pairs(array $rows,?array $refs): array
    {
        $out=[];
        $last=PHP_INT_MAX;
        $seen=[];
        $ageCount=null;
        for ($i=0; $i+1<count($rows); $i+=2) {
            $a=$rows[$i];
            $q=$rows[$i+1];
            if (!$a || !$q || $a['sender_type']!=='customer' || $a['direction']!=='inbound'
                || $q['sender_type']!=='ai' || $q['direction']!=='outbound' || $q['at']>$a['at'] || $a['at']>$last
                || ($refs!==null && !isset($refs['message:journal:'.$a['journal_id']]))) break;
            $last=$q['at'];
            foreach ([$q,$a] as $message) {
                $meta=json_decode($message['meta'],true,32);
                if (!is_array($meta) || !empty($meta['is_deleted']) || !empty($meta['is_spam'])
                    || !empty($meta['is_hidden']) || isset($meta['edited_at'])
                    || ($message['sender_type']==='customer' && (!empty($meta['is_bot']) || ($meta['type'] ?? 'message')!=='message'))
                    || !empty($meta['linked_message']) || !empty($meta['forwarded']) || !empty($meta['is_forwarded'])
                    || !empty($meta['forward_origin']) || !empty($meta['attachments'])
                    || ($meta['project_key'] ?? 'anytour')!=='anytour') break 2;
            }
            $question=trim($q['body']);
            $field=ModeledConversionQuestionnaireContext::field($question);
            if (!$field && $question==='Из какого города вам удобно вылететь?') $field='city';
            // Count an exact age list only to reconcile the adjacent explicit
            // child count. Never store ages or infer a party from ages alone.
            if ($question==='Сколько лет детям?') {
                $age='(?:1[0-7]|[0-9])';
                $answer=trim($a['body']);
                if ($ageCount!==null || !preg_match('~\\A'.$age.'(?:\\s*(?:,|и)\\s*'.$age.'){0,2}(?:\\s+лет)?[.]?\\z~iu',$answer)) break;
                $ageCount=preg_match_all('~[0-9]+~',$answer);
                continue;
            }
            if ($ageCount!==null) {
                if ($field!=='children' || (int)trim($a['body'])!==$ageCount) break;
                $ageCount=null;
            }
            if (!$field && trim($q['body'])==='Сколько ночей вы хотите провести в отеле? Ночи в дороге не учитывайте.') $field='nights';
            if (!$field || isset($seen[$field])) break;
            $text=trim($a['body']);
            if (!ModeledConversionQuestionnaireContext::accepts($field,$text,$a['at'])) break;
            if (($field==='country' || $field==='city')
                && Manager3TurnSignals::classify($text,json_decode($a['meta'],true,32))!=='reply') break;
            $seen[$field]=true;
            if ($field==='adults' || $field==='children') $out[$field]=(int)$text;
            elseif ($field==='nights') {
                preg_match_all('/[0-9]+/',$text,$n);
                $out['min_nights']=(int)$n[0][0];
                $out['max_nights']=(int)end($n[0]);
            } elseif ($field==='date') {
                $out+=Manager3TripFit::request($text,$a['at']);
            } elseif ($field==='country') {
                $country=Manager3TripFit::destination($text);
                if ($country!==null) $out['destination']=$country;
            }
        }
        return $out;
    }
}
