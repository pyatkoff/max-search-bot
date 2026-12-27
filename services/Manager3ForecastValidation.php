<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3ForecastCalibration.php';
require_once __DIR__.'/Manager3ForecastObservations.php';

/** Snapshot only. Never capture, train, apply adjustments or export money here. */
final class Manager3ForecastValidation
{
    private const LIMIT = 1000;

    public static function collect(PDO $pdo,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1) throw new LogicException('cli_only');
        $out=['validation_recorded'=>0,'validation_observations'=>0,'validation_matched'=>0,'validation_sales'=>0];
        // Bound both cohorts read by report(). Overflow is unavailable, never a partial sample.
        [$join,$access]=Manager3ForecastObservations::accessSql($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $q=$pdo->prepare("SELECT o.observed_unix FROM manager3_forecast_observations o
            JOIN conversations c ON c.id=o.conversation_id $join
            WHERE o.observed_unix BETWEEN ? AND ? AND c.project_key='anytour' AND c.is_test=0 AND NOT $owner
                AND o.channel=c.channel AND o.customer_id=c.customer_id AND o.customer_channel_id=c.customer_channel_id
                $access LIMIT ".(self::LIMIT+1));
        $q->execute([$now-150*86400,$now]);
        $dates=$q->fetchAll(PDO::FETCH_COLUMN);
        if (count($dates)>self::LIMIT) throw new RuntimeException('validation_limit');
        $out['validation_recorded']=(int)(bool)$dates;
        if (!array_filter($dates,static fn($at)=>$at>=$now-60*86400 && $at<=$now-30*86400)) return $out;

        // Only the check period. Missing outcomes do not count as losses.
        foreach (Manager3ForecastCalibration::report($pdo,$now,false)['sources'] as $source) {
            foreach (['observations','matched','sales'] as $key) $out['validation_'.$key]+=$source['check'][$key];
        }
        return $out;
    }

    /**
     * Separate retrospective on the latest 100 CRM records. Compare a fixed message rule
     * on resolved cases only. These are not historical predictions or an all-lead rate.
     */
    public static function retrospective(PDO $pdo,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1) throw new LogicException('cli_only');
        $start=microtime(true);
        $out=['retro_closed'=>0,'retro_matched'=>0,'retro_sales'=>0,'retro_signals'=>0,'retro_signal_sales'=>0];
        [$join,$access]=Manager3ForecastObservations::accessSql($pdo);
        if (!$join) throw new RuntimeException('journal_unavailable');
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if (!$mysql) new ModeledConversionStream($pdo); // Register the SQLite payload fingerprint.
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $human=ManagerReplyQueueService::humanSql('h',$mysql).' AND '.Manager3TurnSignals::notRestartSql('h');
        $rows=$pdo->query("SELECT c.id,c.customer_id,c.customer_channel_id,c.project_key,c.channel,c.external_chat_id,
                c.lead_outcome,c.lead_sale_date,c.lead_sale_amount,c.lead_close_reason,c.lead_outcome_note,
                c.lead_outcome_updated_at,c.lead_outcome_manager_id,b.id result_id,b.created_at result_time,
                b.trip_id,b.profile_version,s.id input_id,SUBSTR(s.text,1,257) input_text,
                SUBSTR(s.metadata_json,1,4097) input_meta,$hash input_hash,
                SUBSTR(r.metadata_json,1,16385) reply_meta,j.observed_at_unix journal_at,
                CASE WHEN LENGTH(j.snapshot_json)<=65536 THEN j.snapshot_json END snapshot
            FROM (SELECT id,conversation_id,trip_id,profile_version,created_at FROM lead_outcome_trip_bindings
                ORDER BY id DESC LIMIT 100) b
            JOIN conversations c ON c.id=b.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)
                AND HEX(cc.external_chat_id)=HEX(c.external_chat_id) AND cc.external_chat_id<>'' AND cc.external_user_id<>''
            $join
            LEFT JOIN manager_request_profiles p ON p.conversation_id=c.id AND p.version=b.profile_version AND p.trip_id=b.trip_id
                AND NOT EXISTS (SELECT 1 FROM manager_request_profiles a WHERE a.conversation_id=c.id AND a.trip_id<>b.trip_id)
            LEFT JOIN messages s ON s.id=p.boundary_message_id AND s.conversation_id=c.id AND s.channel=c.channel
                AND s.direction='inbound' AND s.sender_type='customer'
                AND NOT EXISTS (SELECT 1 FROM messages h WHERE h.conversation_id=c.id AND h.id<s.id AND $human)
            LEFT JOIN messages r ON r.id=(SELECT m.id FROM messages m WHERE m.conversation_id=c.id
                AND m.direction='outbound' AND m.sender_type='manager' ORDER BY m.id LIMIT 1)
                AND r.id>s.id AND r.channel=c.channel
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key='anytour' AND x.source_kind='message'
                AND x.source_id=s.id AND x.source_status='present' AND x.platform=v.platform
                AND x.customer_key=v.customer_key AND x.conversation_id=v.conversation_id AND x.journal_id<=v.journal_cursor
            LEFT JOIN modeled_conversion_stream_versions j ON j.id=x.journal_id AND j.project_key=x.project_key
                AND j.source_kind=x.source_kind AND j.source_id=s.id AND j.version_no=1
                AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions n WHERE n.project_key=j.project_key
                    AND n.source_kind=j.source_kind AND n.source_id=s.id AND n.version_no>1)
            WHERE c.project_key='anytour' AND c.channel IN ('max','telegram') AND c.lead_outcome IN ('won','lost')
                AND c.is_test=0 AND NOT $owner AND v.id IS NOT NULL $access
                AND NOT EXISTS (SELECT 1 FROM lead_outcome_trip_bindings other
                    WHERE other.conversation_id=c.id AND other.id<>b.id)")->fetchAll(PDO::FETCH_ASSOC);
        $out['retro_closed']=count($rows);
        foreach ($rows as $row) {
            if (microtime(true)-$start>2) throw new RuntimeException('validation_limit');
            $evidence=self::earlyInput($row,$now);
            if (!$evidence) continue;
            try {
                $id=(int)$row['id'];
                $head=SalesOutcomeTripBinding::head($pdo,$id);
                $profile=SalesOutcomeTripBinding::profile($pdo,$id,$row['trip_id'],(int)$row['profile_version']);
            } catch (JsonException) {
                continue;
            } catch (RuntimeException $error) {
                if (!in_array($error->getMessage(),['outcome_profile_invalid','outcome_binding_invalid'],true)) throw $error;
                continue;
            }
            if (!$head || !$profile || $head['id']!==$row['result_id'] || $head['trip_id']!==$row['trip_id']
                || $head['profile_version']!==$row['profile_version'] || $profile['boundary_message_id']!==$row['input_id']
                || !hash_equals($head['profile_sha256'],$profile['profile_sha256'])
                || !hash_equals(Manager3ForecastObservations::scopeHash($row),hash('sha256',$head['scope_json']))
                || !hash_equals($head['outcome_sha256'],SalesOutcomeTripBinding::hash(SalesOutcomeTripBinding::outcome($row)))) continue;
            $sold=(int)($row['lead_outcome']==='won');
            ++$out['retro_matched'];
            $out['retro_sales']+=$sold;
            if (in_array($evidence['interest'],['booking','request','offer'],true)) {
                ++$out['retro_signals'];
                $out['retro_signal_sales']+=$sold;
            }
        }
        if (microtime(true)-$start>2) throw new RuntimeException('validation_limit');
        return $out;
    }

    private static function earlyInput(array $row,int $now): ?array
    {
        $j=json_decode($row['snapshot'] ?? '',true,32);
        if (!is_array($j) || mb_strlen((string)$row['input_text'],'UTF-8')>256) return null;
        $meta=json_decode($row['input_meta'] ?? '',true,32);
        if (!is_array($meta) || isset($meta['edited_at']) || !empty($meta['attachments'])
            || !empty($meta['linked_message']) || trim((string)$row['input_text'])==='') return null;
        $input=Manager3IdeaInterest::evidence($row);
        if (!$input) return null;
        $start=$input['at'];
        $reply=ConversationRecordClock::read($row['reply_meta']);
        $result=strtotime($row['result_time'].' UTC');
        if (!$reply || (int)$row['journal_at']<$start || (int)$row['journal_at']>=$reply
            || !$result || gmdate('Y-m-d H:i:s',$result)!==$row['result_time'] || $reply>=$result
            || $result>$start+30*86400 || $start>$now-30*86400) return null;
        // Native BIGINT keys in older journal snapshots may be integers or decimal strings.
        foreach (['customer_key'=>'customer_id','conversation_id'=>'id','source_id'=>'input_id'] as $name=>$key) {
            $id=$j[$name] ?? null;
            if ((!is_string($id) && !is_int($id)) || (string)$id!==(string)$row[$key]) return null;
        }
        foreach (['source_status'=>'present','payload_status'=>'copied','source_kind'=>'message',
            'project_key'=>'anytour','platform'=>$row['channel'],
            'source_timestamp_basis'=>'canonical_recording_unix_v1','source_created_at_unix'=>$start,
            'payload_sha256'=>$row['input_hash']] as $key=>$value) if (($j[$key] ?? null)!==$value) return null;
        if ($row['lead_outcome']==='won') {
            $date=(string)$row['lead_sale_date'];
            $zone=new DateTimeZone('Europe/Moscow');
            $day=static fn(int $at)=>(new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');
            $sale=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone);
            // Only a date is known. A same-day sale might have preceded the message.
            if (!$sale || $sale->format('Y-m-d')!==$date || $date<=$day((int)$row['journal_at']) || $date>$day($result)) return null;
        } elseif ($row['lead_sale_date']!==null || $row['lead_sale_amount']!==null || trim((string)$row['lead_close_reason'])==='') return null;
        return $input;
    }
}
