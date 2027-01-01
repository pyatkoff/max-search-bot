<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3ForecastCalibration.php';
require_once __DIR__.'/Manager3ForecastObservations.php';
require_once __DIR__.'/Manager3ObservationQuality.php';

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
     * Read-only audit of frozen V3 and Manager3 values on CRM results. Each cohort measures
     * its saved estimates independently. All outcomes in scope
     * are counted. The latest hundred are checked for a single verified trip and result.
     */
    public static function crm(PDO $pdo,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1) throw new LogicException('cli_only');
        $start=microtime(true);
        $out=['crm_total'=>0,'crm_total_sales'=>0,'crm_closed'=>0,'crm_sales'=>0,'crm_priced_sales'=>0,
            'crm_bound'=>0,'crm_bound_sales'=>0,'crm_forecasted'=>0,'crm_matched'=>0,'crm_matched_sales'=>0,
            'crm_amount_pairs'=>0,'crm_quality_ready'=>0,'crm_brier_ppm'=>0,'crm_proxy_ready'=>0,'crm_proxy_error_bps'=>0,'crm_limited'=>0];
        $out+=['crm_trip_pending'=>0,'crm_trip_pending_sales'=>0,'crm_trip_matched'=>0,'crm_trip_sales'=>0,'crm_trip_priced'=>0];
        $quality=new Manager3ObservationQuality();
        $trips=new Manager3ObservationQuality();
        foreach (self::crmRows($pdo) as $row) {
            if (microtime(true)-$start>2 || $out['crm_closed']>=100) throw new RuntimeException('validation_limit');
            $out['crm_total']=(int)$row['total'];
            $out['crm_total_sales']=(int)$row['total_sales'];
            $sold=(int)($row['lead_outcome']==='won');
            $amount=$row['lead_sale_amount'];
            $priced=$sold && preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/D',(string)$amount) && (float)$amount>0;
            ++$out['crm_closed'];
            $out['crm_sales']+=$sold;
            $out['crm_priced_sales']+=(int)$priced;
            if (!$row['input_id'] || !self::bound($pdo,$row)) continue;
            ++$out['crm_bound'];
            $out['crm_bound_sales']+=$sold;
            // The first recorded Manager3 estimate and the archive V3 estimate
            // are separate cohorts. Neither supplies missing evidence to the other.
            if (self::tripPair($row,$now)) {
                if ($row['horizon_unix']>$now) {
                    ++$out['crm_trip_pending'];
                    $out['crm_trip_pending_sales']+=$sold;
                } else {
                    ++$out['crm_trip_matched'];
                    $out['crm_trip_sales']+=$sold;
                    $out['crm_trip_priced']+=(int)$priced;
                    $trips->add((int)$row['probability_ppm']/1000000,(int)$row['value_rub'],(bool)$sold,$amount);
                }
            }
            try {
                $prediction=self::firstValue($row);
            } catch (JsonException) {
                continue;
            }
            if (!$prediction) continue;
            $at=strtotime($row['result_time'].' UTC'); // SalesOutcomeTripBinding::append writes UTC.
            $frozen=strtotime($prediction['frozen_at']);
            if (!$at || gmdate('Y-m-d H:i:s',$at)!==$row['result_time'] || $at>$now || $frozen>=$at
                || ($sold && !self::saleAfter($row['lead_sale_date'],$frozen,$at))) continue;
            ++$out['crm_forecasted'];
            $end=$frozen+30*86400;
            if ($end>$now || $at>$end || !self::confirmedResult($row,$at,min($now,$end))) continue;
            if ($sold ? ($row['lead_close_reason']!==null || ($amount!==null && !$priced))
                : ($amount!==null || $row['lead_sale_date']!==null
                    || !preg_match('/\A[a-z0-9_-]{1,64}\z/D',(string)$row['lead_close_reason']))) continue;
            ++$out['crm_matched'];
            $out['crm_matched_sales']+=$sold;
            $quality->add($prediction['estimated_probability'],$prediction['value_rub'],(bool)$sold,$amount);
            if (!$sold || $priced) ++$out['crm_amount_pairs'];
        }
        if (microtime(true)-$start>2 || $out['crm_closed']!==min(100,$out['crm_total'])) throw new RuntimeException('validation_limit');
        $out['crm_limited']=(int)($out['crm_total']>100);
        return array_replace($out,$quality->scores('crm'))+$trips->scores('crm_trip');
    }

    /** A pre-outcome immutable trip pin and one current, contemporaneous
     * business assertion are mandatory even when a CRM note mentions payment. */
    private static function tripPair(array $r,int $now): bool
    {
        if (!$r['observed_unix'] || !$r['boundary'] || !$r['event_id']
            || !hash_equals(Manager3ForecastObservations::scopeHash($r),$r['scope_sha256'])) return false;
        $profile=strtotime($r['trip_created'].' UTC');
        $at=strtotime($r['result_time'].' UTC');
        if (!$profile || $profile>$r['observed_unix'] || gmdate('Y-m-d H:i:s',$profile)!==$r['trip_created']
            || !$at || $at<=$r['observed_unix'] || gmdate('Y-m-d H:i:s',$at)!==$r['result_time']
            || !self::confirmedResult($r,$at,$now)) return false;
        // Both anti-joins in crmRows reject any second event or binding.
        $window=self::resultWindow($r+['repeated_event'=>false,'repeated_binding'=>false],$now);
        $receipt=ConversationRecordClock::read($r['receipt']);
        return $window && $receipt && Manager3ObservationQuality::valid($r,$window,$receipt,$r['lead_sale_amount']);
    }

    /**
     * Dialogue-only trial. No inferred trip identity, training, amounts or small-group scores.
     * Reconcile every dated result with recording coverage, V3 and today's opening-turn rule.
     */
    public static function dialogue(PDO $pdo,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1) throw new LogicException('cli_only');
        $start=microtime(true);
        $out=[];
        foreach (['closed','dated','v3','v3_strong','replay','replay_strong',
            'v3_missing','v3_invalid','v3_late','v3_expired',
            'replay_no_input','replay_clock','replay_late','replay_unverified',
            'before_records','no_prior','prior_unverified','prior_confirmed'] as $name) {
            $out['dialogue_'.$name]=0;
            $out['dialogue_'.$name.'_sales']=0;
        }
        $count=static function(string $name,bool $sold)use(&$out):void{
            ++$out['dialogue_'.$name];
            $out['dialogue_'.$name.'_sales']+=(int)$sold;
        };
        $sample=self::closedSql($pdo);
        $rows=self::dialogueRows($pdo,$sample);
        $ids=$dated=[];
        foreach ($rows as $r) {
            $sold=$r['lead_outcome']==='won';
            $count('closed',$sold);
            $window=self::resultWindow($r,$now);
            if (!$window) continue;
            $count('dated',$sold);
            $dated[]=[$r,$sold,$window];
            foreach (['anchor_id','first_id','second_id','third_id'] as $key) if ($r[$key]) $ids[(int)$r[$key]]=true;
        }
        if (microtime(true)-$start>1.5 || count($rows)>100) throw new RuntimeException('validation_limit');
        $coverage=Manager3ObservationQuality::coverage($pdo,$dated,$now);
        $messages=$ids ? self::openingMessages($pdo,$sample,array_keys($ids)) : [];
        foreach ($dated as [$r,$sold,[$before,$through]]) {
            $count($coverage[$r['id']],$sold);
            $turns=$messages[$r['id']] ?? [];
            foreach ($turns as $id=>$m) {
                if ($m['latest']!==$r['latest'] || $m['channel']!==$r['channel'] || $m['customer_id']!==$r['customer_id']
                    || $m['customer_channel_id']!==$r['customer_channel_id'] || $m['external_chat_id']!==$r['external_chat_id']
                    || $m['lead_outcome_updated_at']!==$r['lead_outcome_updated_at']) unset($turns[$id]);
            }
            $anchor=$turns[$r['anchor_id']] ?? null;
            if (!$r['forecast_id']) {
                $count('v3_missing',$sold);
            } elseif ((int)$r['observed_at_unix']>=$before) {
                $count('v3_late',$sold);
            } else {
                try {
                    $v=$anchor ? self::firstValue($r+$anchor) : null;
                } catch (JsonException) {
                    $v=null;
                }
                if (!$v) $count('v3_invalid',$sold);
                elseif (($at=strtotime($v['frozen_at']))>=$before) $count('v3_late',$sold);
                elseif ($at+30*86400<$through) $count('v3_expired',$sold);
                else {
                    $count('v3',$sold);
                    // The model's prior for discussion of a particular offer.
                    if ($v['estimated_probability']>=0.166667) $count('v3_strong',$sold);
                }
            }
            $signal=self::openingSignal($r,$turns,$before);
            if (is_bool($signal)) {
                $count('replay',$sold);
                if ($signal) $count('replay_strong',$sold);
            } else $count('replay_'.$signal,$sold);
        }
        if (microtime(true)-$start>2) throw new RuntimeException('validation_limit');
        return $out;
    }

    /** One immutable first live estimate per subject. Never pick the best or the most recent version. */
    private static function dialogueRows(PDO $pdo,string $sample): array
    {
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $index=$mysql ? ' FORCE INDEX (ix_profile_scope_time)' : '';
        // Most historical outcomes have no event. Bound each ordered lookup
        // to the current conversation even when no matching row exists.
        $messages=$mysql ? ' FORCE INDEX (idx_messages_conversation)' : '';
        $events=$mysql ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $scalar=static function(string $alias,string $path)use($mysql):string{
            $get="JSON_EXTRACT(CASE WHEN LENGTH($alias.profile_json)<=131072 AND JSON_VALID($alias.profile_json)
                THEN $alias.profile_json ELSE '{}' END,'$.$path')";
            return $mysql ? "JSON_UNQUOTE($get)" : $get;
        };
        $version=$scalar('q','deal_value_prediction.version');
        $status=$scalar('q','semantic_prediction.status');
        $access=$scalar('f','access_status');
        $anchor=$scalar('f','semantic_prediction.current_request_anchor');
        $human=ManagerReplyQueueService::humanSql('h',$mysql).' AND '.Manager3TurnSignals::notRestartSql('h');
        $turn="SELECT h.id FROM messages h$messages WHERE h.conversation_id=c.id AND $human
            AND (r.id IS NULL OR h.id<r.id) ORDER BY h.id LIMIT 1";
        $q=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(1000) */ a.latest,c.id,c.customer_id,c.customer_channel_id,
                c.project_key,c.channel,c.external_chat_id,c.lead_outcome,c.lead_sale_date,c.lead_sale_amount,
                c.lead_close_reason,c.lead_outcome_note,c.lead_outcome_updated_at,c.lead_outcome_manager_id,
                e.id event_id,CASE WHEN LENGTH(e.payload_json)<=4096 AND HEX(e.actor_type)=HEX('manager')
                    AND HEX(e.event_type)=HEX('sales_pipeline_outcome_observed')
                    AND HEX(e.actor_id)=HEX(CAST(c.lead_outcome_manager_id AS CHAR)) THEN e.payload_json END receipt,
                EXISTS (SELECT 1 FROM conversation_events t WHERE t.conversation_id=c.id
                    AND t.event_type=e.event_type AND t.id<>e.id) repeated_event,
                b.id binding_id,b.outcome_sha256,CASE WHEN LENGTH(b.scope_json)<=2048 THEN b.scope_json END scope_json,
                EXISTS (SELECT 1 FROM lead_outcome_trip_bindings t WHERE t.conversation_id=c.id AND t.id<>b.id) repeated_binding,
                f.id forecast_id,f.journal_cursor,f.observed_at_unix,
                CASE WHEN HEX($access)=HEX('allowed') THEN f.profile_json END packet,
                j.source_id anchor_id,($turn) first_id,($turn OFFSET 1) second_id,($turn OFFSET 2) third_id,
                r.id reply_id,r.channel reply_channel,SUBSTR(r.metadata_json,1,16385) reply_meta
            FROM ($sample) a JOIN conversations c ON c.id=a.id
            LEFT JOIN conversation_events e ON e.id=(SELECT t.id FROM conversation_events t$events WHERE t.conversation_id=c.id
                AND t.event_type='sales_pipeline_outcome_observed' ORDER BY t.id LIMIT 1)
            LEFT JOIN lead_outcome_trip_bindings b ON b.id=(SELECT t.id FROM lead_outcome_trip_bindings t
                WHERE t.conversation_id=c.id ORDER BY t.id LIMIT 1)
            LEFT JOIN messages r ON r.id=(SELECT m.id FROM messages m$messages WHERE m.conversation_id=c.id
                AND m.direction='outbound' AND m.sender_type='manager' ORDER BY m.id LIMIT 1)
            LEFT JOIN modeled_conversion_profile_versions v ON v.id=a.latest
            LEFT JOIN modeled_conversion_profile_versions f ON f.id=(SELECT q.id FROM modeled_conversion_profile_versions q$index
                WHERE q.project_key=v.project_key AND q.platform=v.platform AND q.customer_key=v.customer_key
                    AND q.conversation_id=v.conversation_id AND q.assessment_kind='live'
                    AND $version=? AND $status='predicted' ORDER BY q.id LIMIT 1)
            LEFT JOIN modeled_conversion_stream_versions j ON j.project_key='anytour' AND j.source_kind='message'
                AND j.id=CAST(SUBSTR($anchor,9) AS UNSIGNED) AND j.version_no=1");
        $q->execute([ModeledConversionDealValue::VERSION]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** Up to four exact inputs per permitted dialogue. No text from managers, other customers or denied sources. */
    private static function openingMessages(PDO $pdo,string $sample,array $ids): array
    {
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if (!$mysql) new ModeledConversionStream($pdo);
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(500) */ a.latest,c.id,c.customer_id,c.customer_channel_id,c.channel,
                c.external_chat_id,c.lead_outcome_updated_at,
                s.id input_id,s.created_at,SUBSTR(s.text,1,257) input_text,SUBSTR(s.metadata_json,1,16385) input_meta,
                $hash input_hash,j.id journal_id,j.observed_at_unix journal_at,
                CASE WHEN LENGTH(j.snapshot_json)<=16384 THEN j.snapshot_json END snapshot
            FROM ($sample) a JOIN conversations c ON c.id=a.id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id
            JOIN messages s ON s.conversation_id=c.id AND s.channel=c.channel AND s.direction='inbound' AND s.sender_type='customer'
                AND HEX(s.sender_id)=HEX(cc.external_user_id) AND TRIM(s.external_message_id)<>''
            LEFT JOIN modeled_conversion_profile_versions v ON v.id=a.latest
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key='anytour' AND x.source_kind='message' AND x.source_id=s.id
            LEFT JOIN modeled_conversion_stream_versions j ON j.id=x.journal_id AND j.project_key=x.project_key
                AND j.source_kind=x.source_kind AND j.source_id=s.id AND j.version_no=1
            WHERE s.id IN ($marks) AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions n
                WHERE n.project_key='anytour' AND n.source_kind='message' AND n.source_id=s.id
                    AND (x.source_id IS NULL OR n.version_no>1))
                AND (x.source_id IS NULL OR (x.source_status='present' AND x.platform=v.platform AND x.customer_key=v.customer_key
                    AND x.conversation_id=v.conversation_id AND j.id<=v.journal_cursor))");
        $q->execute($ids);
        $messages=[];
        while ($m=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($m['journal_id']) {
                $j=json_decode($m['snapshot'] ?? '',true,16);
                if (!is_array($j) || ($j['payload_sha256'] ?? null)!==$m['input_hash']
                    || ($j['platform'] ?? null)!==$m['channel'] || ($j['project_key'] ?? null)!=='anytour'
                    || ($j['source_kind'] ?? null)!=='message' || ($j['source_status'] ?? null)!=='present'
                    || ($j['payload_status'] ?? null)!=='copied') continue;
                foreach (['customer_key'=>'customer_id','conversation_id'=>'id','source_id'=>'input_id'] as $name=>$key) {
                    $value=$j[$name] ?? null;
                    if ((!is_string($value) && !is_int($value)) || (string)$value!==(string)$m[$key]) continue 2;
                }
            }
            $messages[$m['id']][$m['input_id']]=$m;
        }
        return $messages;
    }

    /** A bare database DATETIME has no zone. Use an envelope covering every UTC offset,
     * never assign a particular instant to this wall time. Malformed clocks have no fallback. */
    private static function wallBounds(?string $value): ?array
    {
        if (!$value || !preg_match('/\A20\d\d-\d\d-\d\d \d\d:\d\d:\d\d\z/D',$value)) return null;
        $wall=strtotime($value.' UTC');
        if (!$wall || gmdate('Y-m-d H:i:s',$wall)!==$value) return null;
        return [$wall-14*3600,$wall+14*3600];
    }

    /** Earliest possible Moscow midnight and latest possible resolution. Date-only wins must
     * fit entirely within a forecast horizon. A conflicting, repeated or undated result is unknown. */
    public static function resultWindow(array $r,int $now): ?array
    {
        if (!$r['lead_outcome_manager_id'] || $r['repeated_event'] || $r['repeated_binding']) return null;
        if ($r['binding_id'] && (!$r['scope_json']
            || !hash_equals(Manager3ForecastObservations::scopeHash($r),hash('sha256',$r['scope_json']))
            || SalesOutcomeTripBinding::hash(SalesOutcomeTripBinding::outcome($r))!==$r['outcome_sha256'])) return null;
        $zone=new DateTimeZone('Europe/Moscow');
        $midnight=static fn(int $at)=>(new DateTimeImmutable('@'.$at))->setTimezone($zone)->setTime(0,0)->getTimestamp();
        $bounds=self::wallBounds($r['lead_outcome_updated_at']);
        if ($r['event_id']) {
            $at=ConversationRecordClock::read($r['receipt']);
            if (!$at || !self::confirmedResult($r,$at,$now)) return null;
            $bounds=[$at,$at];
        }
        if ($r['lead_outcome']==='won') {
            $date=$r['lead_sale_date'];
            if (!is_string($date) || !preg_match('/\A20\d\d-\d\d-\d\d\z/D',$date) || $r['lead_close_reason']!==null) return null;
            $sale=DateTimeImmutable::createFromFormat('!Y-m-d',$date,$zone);
            if (!$sale || $sale->format('Y-m-d')!==$date || $sale->getTimestamp()>min($now,$bounds[1] ?? $now)) return null;
            return [$sale->getTimestamp(),$sale->modify('+1 day')->getTimestamp()-1];
        }
        if (!$bounds || $bounds[1]>$now || $r['lead_sale_date']!==null || $r['lead_sale_amount']!==null
            || !preg_match('/\A[a-z0-9_-]{1,64}\z/D',(string)$r['lead_close_reason'])) return null;
        return [$midnight($bounds[0]),$bounds[1]];
    }

    /** Current interest rule on up to three first human texts before the first manager reply.
     * Native order is authoritative on legacy replies. Do not feed date guesses to trip parsing. */
    private static function openingSignal(array $r,array $turns,int $before): bool|string
    {
        if (!$r['first_id']) return 'no_input';
        $reply=ConversationRecordClock::read($r['reply_meta']);
        $meta=json_decode($r['reply_meta'] ?? '{}',true,32);
        if ($r['reply_id'] && ($r['reply_channel']!==$r['channel'] || !is_array($meta)
            || (isset($meta['_recorded_clock']) && !$reply))) return 'unverified';
        $boundary=$meta[ManagerReplyQueueService::SEND_BOUNDARY] ?? null;
        $known=$strong=false;
        foreach (['first_id','second_id','third_id'] as $key) {
            $id=$r[$key];
            if (!$id) break;
            if ($boundary!==null && (($boundary['version'] ?? null)!==1 || !is_int($boundary['customer_message_id'] ?? null)
                || $id>$boundary['customer_message_id'])) break;
            $m=$turns[$id] ?? null;
            if (!$m) return 'unverified';
            $data=json_decode($m['input_meta'] ?? '',true,32);
            if (!is_array($data)) return 'unverified';
            $clock=ConversationRecordClock::read($m['input_meta']);
            $upper=$clock ?? self::wallBounds($m['created_at'])[1] ?? null;
            if (!$upper || (!$clock && array_key_exists('_recorded_clock',$data))) return 'clock';
            if ($upper>=$before || ($clock && $reply && $clock>=$reply)) return $known ? $strong : 'late';
            $text=trim((string)$m['input_text']);
            if ($text==='' || mb_strlen((string)$m['input_text'],'UTF-8')>256
                || ($data['type'] ?? 'message')!=='message' || isset($data['edited_at'])) return 'unverified';
            foreach (['attachments','linked_message','is_bot','is_deleted','is_spam','forwarded','is_forwarded','forward_origin'] as $flag) {
                if (!empty($data[$flag])) return 'unverified';
            }
            $interest=Manager3IdeaInterest::classify($text,$data);
            $known=true;
            if (in_array($interest,['booking','request','offer'],true)) $strong=true;
            if (in_array($interest,['decline','pause'],true)) $strong=false;
        }
        return $known ? $strong : 'no_input';
    }

    private static function closedSql(PDO $pdo): string
    {
        [$join,$access]=Manager3ForecastObservations::accessSql($pdo);
        if (!$join) throw new RuntimeException('journal_unavailable');
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        return "SELECT c.id,v.id latest,COUNT(*) OVER () total,SUM(c.lead_outcome='won') OVER () total_sales
                FROM conversations c
                JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                    AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)
                    AND HEX(cc.external_chat_id)=HEX(c.external_chat_id) AND cc.external_chat_id<>'' AND cc.external_user_id<>''
                $join
                WHERE c.project_key='anytour' AND c.channel IN ('max','telegram') AND c.lead_outcome IN ('won','lost')
                    AND HEX(c.project_key)=HEX('anytour') AND HEX(c.channel) IN (HEX('max'),HEX('telegram'))
                    AND HEX(c.lead_outcome) IN (HEX('won'),HEX('lost')) AND c.customer_id>0 AND c.is_test=0 AND NOT $owner $access
                ORDER BY c.lead_outcome_updated_at DESC,c.id DESC LIMIT 100";
    }

    private static function crmRows(PDO $pdo): PDOStatement
    {
        $sample=self::closedSql($pdo);
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if (!$mysql) new ModeledConversionStream($pdo);
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $index=$mysql ? ' FORCE INDEX (ix_profile_scope_time)' : '';
        $status="JSON_EXTRACT(CASE WHEN LENGTH(f.profile_json)<=131072 AND JSON_VALID(f.profile_json)
            THEN f.profile_json ELSE '{}' END,'$.access_status')";
        if ($mysql) $status="JSON_UNQUOTE($status)";
        // Window counts precede the limit. Only the bounded sample touches the evidence tables.
        // Never skip an invalid/denied/repair first profile to pick a more favourable later one.
        return $pdo->query("SELECT /*+ MAX_EXECUTION_TIME(1250) */ a.total,a.total_sales,c.id,c.customer_id,
                c.customer_channel_id,c.project_key,c.channel,c.external_chat_id,c.lead_outcome,c.lead_sale_date,c.lead_sale_amount,
                c.lead_close_reason,c.lead_outcome_note,c.lead_outcome_updated_at,c.lead_outcome_manager_id,
                b.id result_id,b.created_at result_time,b.trip_id,b.profile_version,p.boundary_message_id input_id,
                e.id event_id,CASE WHEN LENGTH(e.payload_json)<=4096 THEN e.payload_json END receipt,
                b.id binding_id,b.outcome_sha256,CASE WHEN LENGTH(b.scope_json)<=2048 THEN b.scope_json END scope_json,
                boundary_row.id boundary,p.created_at trip_created,o.observed_unix,o.horizon_unix,o.scope_sha256,o.source,
                o.probability_ppm,o.base_rub,o.value_rub,
                $hash input_hash,SUBSTR(s.metadata_json,1,16385) input_meta,
                j.id journal_id,j.observed_at_unix journal_at,CASE WHEN LENGTH(j.snapshot_json)<=16384 THEN j.snapshot_json END snapshot,
                f.journal_cursor,f.observed_at_unix,
                CASE WHEN f.assessment_kind='live' AND HEX($status)=HEX('allowed') THEN f.profile_json END packet
            FROM ($sample) a
            JOIN conversations c ON c.id=a.id
            LEFT JOIN modeled_conversion_profile_versions v ON v.id=a.latest
            LEFT JOIN lead_outcome_trip_bindings b ON b.conversation_id=c.id AND b.trip_id IS NOT NULL
                AND b.manager_id=c.lead_outcome_manager_id AND b.manager_id>0
                AND NOT EXISTS (SELECT 1 FROM lead_outcome_trip_bindings t WHERE t.conversation_id=c.id AND t.id<>b.id)
            LEFT JOIN manager_request_profiles p ON p.conversation_id=b.conversation_id AND p.version=b.profile_version AND p.trip_id=b.trip_id
                AND NOT EXISTS (SELECT 1 FROM manager_request_profiles t WHERE t.conversation_id=c.id AND t.trip_id<>b.trip_id)
            LEFT JOIN manager3_forecast_observations o ON o.conversation_id=p.conversation_id AND o.trip_id=p.trip_id
                AND o.profile_version=p.version AND o.profile_sha256=p.profile_sha256
                AND HEX(o.channel)=HEX(c.channel) AND o.customer_id=c.customer_id AND o.customer_channel_id=c.customer_channel_id
            LEFT JOIN messages boundary_row ON boundary_row.id=p.boundary_message_id AND boundary_row.conversation_id=c.id
                AND boundary_row.channel=c.channel AND boundary_row.sender_type IN ('customer','manager')
            LEFT JOIN conversation_events e ON e.conversation_id=p.conversation_id AND e.event_type='sales_pipeline_outcome_observed'
                AND HEX(e.event_type)=HEX('sales_pipeline_outcome_observed')
                AND HEX(e.actor_type)=HEX('manager') AND HEX(e.actor_id)=HEX(CAST(b.manager_id AS CHAR))
                AND NOT EXISTS (SELECT 1 FROM conversation_events t WHERE t.conversation_id=c.id AND t.event_type=e.event_type AND t.id<>e.id)
            LEFT JOIN messages s ON s.id=p.boundary_message_id AND s.conversation_id=c.id AND s.channel=c.channel
                AND s.direction='inbound' AND s.sender_type='customer'
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key='anytour' AND x.source_kind='message'
                AND x.source_id=s.id AND x.source_status='present' AND x.platform=v.platform
                AND x.customer_key=v.customer_key AND x.conversation_id=v.conversation_id AND x.journal_id<=v.journal_cursor
            LEFT JOIN modeled_conversion_stream_versions j ON j.id=x.journal_id AND j.project_key=x.project_key
                AND j.source_kind=x.source_kind AND j.source_id=s.id AND j.version_no=1
                AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions n WHERE n.project_key=j.project_key
                    AND n.source_kind=j.source_kind AND n.source_id=s.id AND n.version_no>1)
            LEFT JOIN modeled_conversion_profile_versions f ON f.id=(SELECT q.id FROM modeled_conversion_profile_versions q$index
                WHERE q.project_key=x.project_key AND q.platform=x.platform AND q.customer_key=x.customer_key
                    AND q.conversation_id=x.conversation_id AND q.journal_cursor>=j.id ORDER BY q.id LIMIT 1)");
    }

    private static function firstValue(array $r): ?array
    {
        $packet=json_decode($r['packet'] ?? '',true,64);
        $input=ConversationRecordClock::read($r['input_meta']);
        if (!$input || !is_array($packet) || ($packet['access_status'] ?? null)!=='allowed') return null;
        $subject=['project_key'=>'anytour','platform'=>$r['channel'],'customer_key'=>(string)$r['customer_id'],
            'conversation_id'=>(string)$r['id']];
        $checked=ModeledConversionValueRegistry::predictionFields($packet);
        $p=$checked['semantic_prediction']['value'];
        $journal=(int)$r['journal_id'];
        $available=(int)$r['journal_at'];
        if ($checked['prediction_subject']!==$subject || !$p || $p['status']!=='predicted'
            || $p['journal_cursor']!==(string)$r['journal_cursor'] || $p['current_request_anchor']!=='journal:'.$journal
            || $p['anchor_source_version_no']!==1 || strtotime($p['profile_prediction_at'])!==(int)$r['observed_at_unix']
            || $available<$input || $available>strtotime($p['input_cutoff_at'])) return null;
        $refs=Manager3TripAnswers::sourceRefs(json_encode($packet['source_references'] ?? [],JSON_THROW_ON_ERROR),
            (int)$r['journal_cursor'],strtotime($p['input_cutoff_at']));
        if (!Manager3TripAnswers::matchesSource($refs,$journal,(int)$r['input_id'],$available,$r['snapshot'])) return null;
        $snapshot=json_decode($r['snapshot'],true,8);
        foreach ($subject as $k=>$value) {
            $actual=$snapshot[$k] ?? null;
            if ((!is_string($actual) && !is_int($actual)) || (string)$actual!==$value) return null;
        }
        if (($snapshot['source_created_at_unix'] ?? null)!==$input || ($snapshot['payload_sha256'] ?? null)!==$r['input_hash']) return null;
        $money=ModeledConversionDealValue::saved($packet);
        return $money && $money['version']===ModeledConversionDealValue::VERSION && $money['status']==='estimated'
            && !$money['payment_hold_observed'] ? $money : null;
    }

    /** A binding may have been added to an older outcome. Require one contemporaneous manager assertion. */
    private static function confirmedResult(array $r,int $at,int $end): bool
    {
        $receipt=json_decode($r['receipt'] ?? '',true,16);
        $when=ConversationRecordClock::read($r['receipt']);
        if (!$when || $when<$at || $when>$end || $when>$at+60) return false;
        $subject=['project_key'=>'anytour','platform'=>$r['channel'],'customer_key'=>(string)$r['customer_id'],
            'conversation_id'=>(string)$r['id']];
        foreach (['version'=>1,'origin'=>'existing_sales_pipeline','producer'=>'sales_pipeline_manager_assertion',
            'evidence_basis'=>'manager_operational_assertion','scope'=>$subject,'actor_role'=>'manager',
            'outcome'=>$r['lead_outcome'],'sale_date'=>$r['lead_sale_date'],'sale_amount'=>$r['lead_sale_amount'],
            'reason_key'=>$r['lead_close_reason']] as $key=>$value) {
            if (!array_key_exists($key,$receipt) || $receipt[$key]!==$value) return false;
        }
        return true;
    }

    private static function saleAfter(?string $date,int $start,int $result): bool
    {
        $zone=new DateTimeZone('Europe/Moscow');
        $day=static fn(int $at)=>(new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');
        $sale=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$date,$zone);
        // Only a date is known. A same-day sale might have preceded the message.
        return $sale && $sale->format('Y-m-d')===$date && $date>$day($start) && $date<=$day($result);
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
            if (!$evidence || !self::bound($pdo,$row)) continue;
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

    private static function bound(PDO $pdo,array $row): bool
    {
        try {
            $id=(int)$row['id'];
            $head=SalesOutcomeTripBinding::head($pdo,$id);
            $profile=SalesOutcomeTripBinding::profile($pdo,$id,$row['trip_id'],(int)$row['profile_version']);
        } catch (JsonException) {
            return false;
        } catch (RuntimeException $error) {
            if (!in_array($error->getMessage(),['outcome_profile_invalid','outcome_binding_invalid'],true)) throw $error;
            return false;
        }
        return $head && $profile && $head['id']===$row['result_id'] && $head['trip_id']===$row['trip_id']
            && $head['profile_version']===$row['profile_version'] && $profile['boundary_message_id']===$row['input_id']
            && hash_equals($head['profile_sha256'],$profile['profile_sha256'])
            && hash_equals(Manager3ForecastObservations::scopeHash($row),hash('sha256',$head['scope_json']))
            && hash_equals($head['outcome_sha256'],SalesOutcomeTripBinding::hash(SalesOutcomeTripBinding::outcome($row)));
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
            if (!self::saleAfter($row['lead_sale_date'],(int)$row['journal_at'],$result)) return null;
        } elseif ($row['lead_sale_date']!==null || $row['lead_sale_amount']!==null || trim((string)$row['lead_close_reason'])==='') return null;
        return $input;
    }
}
