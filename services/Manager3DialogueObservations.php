<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3ForecastValidation.php';

/**
 * Private CLI cohort for the first raw score of a conversation. A conversation
 * can cover several trips. These rows never feed calibration or attribution.
 */
final class Manager3DialogueObservations
{
    private const HALF_PAGE=24;

    private static function guard(PDO $pdo,int $now): void
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1 || ProjectConfig::projectId()!=='anytour'
            || $pdo!==ConversationDb::connection()) throw new LogicException('invalid_audit_context');
    }

    private static function open(PDO $pdo): string
    {
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        return "$open AND NOT $owner AND c.customer_id>0 AND c.customer_channel_id>0
            AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
            AND COALESCE(c.lead_stage_key,'new') NOT IN ('won','lost')
            AND c.lead_outcome_updated_at IS NULL AND c.lead_outcome_manager_id IS NULL
            AND c.lead_sale_date IS NULL AND c.lead_sale_amount IS NULL AND c.lead_close_reason IS NULL
            AND NOT EXISTS (SELECT 1 FROM manager3_dialogue_observations done
                WHERE done.conversation_id=c.id AND done.individual=1 AND done.after_offer=1)";
    }

    /** Reserve half of each batch for progress beyond the newest enquiries.
     * The cursor advances over denied and unscorable rows too. A later pass
     * can pick up late assessments even when the last message did not change. */
    private static function candidateRows(PDO $pdo,array $policy,int $now): array
    {
        $cursor=$pdo->query('SELECT last_id FROM manager3_dialogue_observation_cursor WHERE id=1')->fetchColumn();
        if ($cursor===false) throw new RuntimeException('forecast_cursor_unavailable');
        $open=self::open($pdo);
        $recent=$pdo->query("SELECT /*+ MAX_EXECUTION_TIME(300) */ c.id FROM conversations c
            LEFT JOIN manager3_dialogue_observations g ON g.conversation_id=c.id AND g.individual=0 AND g.after_offer=0
            LEFT JOIN manager3_dialogue_observations p ON p.conversation_id=c.id AND p.individual=1 AND p.after_offer=0
            WHERE $open AND (COALESCE(p.conversation_id,g.conversation_id) IS NULL OR EXISTS (SELECT 1 FROM messages m
                WHERE m.conversation_id=c.id AND m.id>COALESCE(p.latest_message_id,g.latest_message_id)))
            ORDER BY c.last_message_at DESC,c.id DESC LIMIT ".(2*self::HALF_PAGE))->fetchAll(PDO::FETCH_COLUMN);
        // Check a bounded reserve before assigning fresh slots. Already booked,
        // inaccessible or mismatched rows must not consume the entire first half.
        // Keep profile and receipt checks off the full archive sort.
        $admitted=$recent ? self::page($pdo,$recent,$policy,$now) : [];
        $fresh=array_slice(array_intersect($recent,array_keys($admitted)),0,self::HALF_PAGE);
        $rows=array_intersect_key($admitted,array_flip($fresh));
        $count=2*self::HALF_PAGE-count($fresh);
        $skip=$fresh ? 'AND c.id NOT IN ('.implode(',',array_fill(0,count($fresh),'?')).')' : '';
        $q=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(300) */ c.id FROM conversations c
            WHERE c.id>? AND $open $skip ORDER BY c.id LIMIT $count");
        $q->execute([$cursor,...$fresh]);
        $other=$q->fetchAll(PDO::FETCH_COLUMN);
        $next=count($other)===$count ? (int)end($other) : 0;
        if ((int)$cursor!==$next) {
            $q=$pdo->prepare('UPDATE manager3_dialogue_observation_cursor SET last_id=? WHERE id=1 AND last_id=?');
            $q->execute([$next,$cursor]);
        }
        if ($other) $rows+=self::page($pdo,$other,$policy,$now);
        ksort($rows,SORT_NUMERIC);
        return $rows;
    }

    private static function channel(): string
    {
        return "JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
            AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)
            AND HEX(cc.external_chat_id)=HEX(c.external_chat_id) AND cc.external_chat_id<>'' AND cc.external_user_id<>''";
    }

    /** Same subject, message, event, owner, profile and permissions on both reads.
     * Message digests stay in memory only. Do not start a new cohort after a reopening. */
    private static function page(PDO $pdo,array $ids,array $policy,int $now): array
    {
        [$join,$access,$version]=$policy;
        $open=self::open($pdo);
        $channel=self::channel();
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $clock=ConversationRecordClock::sql('s.metadata_json',$mysql);
        $q=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(350) */ c.id,c.project_key,c.customer_id,c.customer_channel_id,
                c.channel,c.external_chat_id,c.source_id,c.manager_id,c.status,c.lead_stage_key,c.lead_outcome,
                s.id latest_message_id,s.sender_id,s.external_message_id,cc.external_user_id,
                $hash tail_hash,$clock tail_clock,
                (SELECT MAX(e.id) FROM conversation_events e WHERE e.conversation_id=c.id) latest_event_id,
                COALESCE(p.observed_unix,g.observed_unix) prior_at,COALESCE(p.scope_sha256,g.scope_sha256) prior_scope,
                p.latest_message_id prior_personal $version
            FROM conversations c $channel
            JOIN messages s ON s.id=(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id)
                AND s.channel=c.channel
            LEFT JOIN manager3_dialogue_observations g ON g.conversation_id=c.id AND g.individual=0 AND g.after_offer=0
            LEFT JOIN manager3_dialogue_observations p ON p.conversation_id=c.id AND p.individual=1 AND p.after_offer=0
            $join
            WHERE c.id IN ($marks) AND $open $access
                AND NOT EXISTS (SELECT 1 FROM lead_outcome_trip_bindings b WHERE b.conversation_id=c.id)
                AND NOT EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id
                    AND e.event_type IN ('tour_booking_record','sales_pipeline_outcome_observed'))
            ORDER BY c.id");
        $q->execute($ids);
        $out=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
            if ((int)$row['tail_clock']>$now || (int)$row['prior_at']>$now
                || ($row['prior_scope']!==null && !hash_equals($row['prior_scope'],Manager3ForecastObservations::scopeHash($row)))) continue;
            $out[(int)$row['id']]=$row;
        }
        return $out;
    }

    /** One bounded batch. Forecast outside the transaction and skip active writers. */
    public static function capture(PDO $pdo,int $now): int
    {
        self::guard($pdo,$now);
        $deadline=hrtime(true)+1800000000;
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if (!$mysql) new ModeledConversionStream($pdo);
        $policy=Manager3ForecastObservations::accessSql($pdo);
        $rows=self::candidateRows($pdo,$policy,$now);
        if (!$rows || hrtime(true)>$deadline) return 0;
        [$signals,$packages]=Manager3ForecastObservations::inputs($pdo,array_values($rows),$now);
        if (hrtime(true)>$deadline) return 0;
        $values=Manager3IdeaValue::forecasts($pdo,array_values($rows),$signals,$now,$settled,$packages);
        $writes=[];
        foreach ($values as $id=>$v) {
            $r=$rows[$id];
            $individual=(int)($v['source']!=='baseline' || !empty($v['contextual']));
            if (isset($settled[$id]) || (!$individual && $r['prior_at']!==null)) continue;
            $end=match ($v['source']) {
                'saved'=>$v['horizon_unix'],
                'sol'=>($signals[$id]['input_at'] ?? 0)+ModeledConversionSemanticPrediction::HORIZON_SECONDS,
                'baseline'=>$now+ModeledConversionSemanticPrediction::HORIZON_SECONDS,
            };
            if ($end<=$now || $end>$now+ModeledConversionSemanticPrediction::HORIZON_SECONDS) continue;
            $fit=in_array($v['fit'] ?? null,['match','partial','mismatch'],true) ? $v['fit'] : null;
            // A request usually predates its selection. Preserve both stages,
            // including the case where the first ever score already has a fit.
            $compared=(int)($individual && $fit!==null && empty($v['historical_fit']));
            if ($r['prior_personal']!==null && (!$compared || (int)$r['latest_message_id']<=(int)$r['prior_personal'])) continue;
            $writes[$id]=[$id,$individual,$compared,Manager3ForecastObservations::scopeHash($r),$r['latest_message_id'],$v['source'],
                (int)!empty($v['history_only']),$fit,(int)round($v['probability']*1000000),$v['base_rub'],$v['value_rub'],$now,$end];
        }
        if (!$writes || hrtime(true)>$deadline) return 0;
        if ($mysql) $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $pdo->beginTransaction();
        try {
            $ids=array_keys($writes);
            if ($mysql) {
                $marks=implode(',',array_fill(0,count($ids),'?'));
                $q=$pdo->prepare("SELECT id FROM conversations WHERE id IN ($marks) ORDER BY id FOR UPDATE SKIP LOCKED");
                $q->execute($ids);
                $ids=$q->fetchAll(PDO::FETCH_COLUMN);
            }
            $batch=[];
            if ($ids) foreach (self::page($pdo,$ids,$policy,$now) as $id=>$r) {
                if ($r===$rows[$id]) $batch[]=$writes[$id];
            }
            if (!$batch || hrtime(true)>$deadline) {
                $pdo->rollBack();
                return 0;
            }
            $tuples=implode(',',array_fill(0,count($batch),'(?,?,?,?,?,?,?,?,?,?,?,?,?)'));
            $q=$pdo->prepare("INSERT INTO manager3_dialogue_observations
                (conversation_id,individual,after_offer,scope_sha256,latest_message_id,source,history_only,fit,
                 probability_ppm,base_rub,value_rub,observed_unix,horizon_unix) VALUES $tuples");
            $q->execute(array_merge(...$batch));
            if ($q->rowCount()!==count($batch)) throw new RuntimeException('forecast_capture_unconfirmed');
            $pdo->commit();
            return count($batch);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $e;
        }
    }

    /** No training or amounts on this read path. Count verified early outcomes
     * separately until their horizon closes. Never include them in quality pairs. */
    public static function report(PDO $pdo,int $now): array
    {
        self::guard($pdo,$now);
        $deadline=hrtime(true)+6_000_000_000;
        // Use the same committed view for the ID list, access checks and
        // outcomes. Never return a partial cohort on a timeout or failed page.
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        if ($mysql) {
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT m3_observation_report');
        }
        try {
            $out=self::totals(self::observations($pdo,$now,$deadline),$now,$deadline);
            if (hrtime(true)>$deadline) throw new RuntimeException('validation_limit');
            return $out;
        } finally {
            if (!$mysql) $pdo->exec('RELEASE m3_observation_report');
            elseif ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /** Page by dialogue, so its general, personal and offer observations
     * never straddle pages. Keep the 1.5 s execution cap on each statement. */
    private static function observations(PDO $pdo,int $now,int $deadline): Generator
    {
        $period=[$now-150*86400,$now];
        $ids=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(1500) */ DISTINCT conversation_id
            FROM manager3_dialogue_observations WHERE observed_unix BETWEEN ? AND ?
            ORDER BY conversation_id DESC LIMIT 30001");
        $ids->execute($period);
        $keys=$ids->fetchAll(PDO::FETCH_COLUMN);
        if (count($keys)>30000) throw new RuntimeException('validation_limit');
        [$join,$access]=Manager3ForecastObservations::accessSql($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $channel=self::channel();
        $index=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? ' FORCE INDEX (idx_conversation_events_conversation)' : '';
        $q=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(1500) */ o.*,c.id,c.customer_id,c.customer_channel_id,
                c.project_key,c.channel,c.external_chat_id,c.lead_outcome,c.lead_sale_date,c.lead_sale_amount,
                c.lead_close_reason,c.lead_outcome_note,c.lead_outcome_updated_at,c.lead_outcome_manager_id,
                e.id event_id,CASE WHEN LENGTH(e.payload_json)<=4096 AND HEX(e.actor_type)=HEX('manager')
                    AND HEX(e.event_type)=HEX('sales_pipeline_outcome_observed')
                    AND HEX(e.actor_id)=HEX(CAST(c.lead_outcome_manager_id AS CHAR)) THEN e.payload_json END receipt,
                CASE WHEN e.id IS NOT NULL THEN EXISTS (SELECT 1 FROM conversation_events t WHERE t.conversation_id=c.id
                    AND t.event_type=e.event_type AND t.id<>e.id) ELSE 0 END repeated_event,
                b.id binding_id,b.outcome_sha256,CASE WHEN LENGTH(b.scope_json)<=2048 THEN b.scope_json END scope_json,
                CASE WHEN b.id IS NOT NULL THEN EXISTS (SELECT 1 FROM lead_outcome_trip_bindings t
                    WHERE t.conversation_id=c.id AND t.id<>b.id) ELSE 0 END repeated_binding
            FROM manager3_dialogue_observations o JOIN conversations c ON c.id=o.conversation_id $channel $join
            LEFT JOIN conversation_events e ON e.id=CASE WHEN c.lead_outcome IN ('won','lost') THEN
                (SELECT t.id FROM conversation_events t$index WHERE t.conversation_id=c.id
                    AND t.event_type='sales_pipeline_outcome_observed' ORDER BY t.id LIMIT 1) END
            LEFT JOIN lead_outcome_trip_bindings b ON b.id=CASE WHEN e.id IS NOT NULL THEN
                (SELECT t.id FROM lead_outcome_trip_bindings t WHERE t.conversation_id=c.id ORDER BY t.id LIMIT 1) END
            WHERE c.project_key='anytour' AND c.is_test=0 AND NOT $owner $access AND o.observed_unix BETWEEN ? AND ?
                AND o.conversation_id BETWEEN ? AND ?
            ORDER BY o.conversation_id DESC,o.individual DESC,o.after_offer ASC LIMIT 30001");
        foreach (array_chunk($keys,256) as $page) {
            if (hrtime(true)>$deadline) throw new RuntimeException('validation_limit');
            $q->execute([...$period,end($page),$page[0]]);
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) yield $r;
            $q->closeCursor();
        }
    }

    private static function totals(Generator $rows,int $now,int $deadline): array
    {
        $out=['observations_total'=>0,'observations_individual'=>0,'observations_matched'=>0,
            'observations_sales'=>0,'observations_priced'=>0,'observations_compared'=>0,
            'observations_compared_matched'=>0,'observations_compared_sales'=>0,
            'observations_closed'=>0,'observations_closed_sales'=>0,'observations_pending'=>0,'observations_pending_sales'=>0];
        $last=$matched=$pending=$count=0;
        foreach ($rows as $r) {
            if (++$count>30000 || hrtime(true)>$deadline) throw new RuntimeException('validation_limit');
            if (!hash_equals($r['scope_sha256'],Manager3ForecastObservations::scopeHash($r))
                || !in_array($r['source'],['saved','sol','baseline'],true)
                || !in_array((int)$r['individual'],[0,1],true)
                || !in_array((int)$r['after_offer'],[0,1],true)) continue;
            $post=(bool)$r['after_offer'];
            if ($post && (!$r['individual'] || !in_array($r['fit'],['match','partial','mismatch'],true))) continue;
            $out['observations_compared']+=(int)$post;
            $id=(int)$r['id'];
            $closed=in_array($r['channel'],['max','telegram'],true) && in_array($r['lead_outcome'],['won','lost'],true);
            $sold=(int)($r['lead_outcome']==='won');
            if ($id!==$last) {
                $last=$id;
                ++$out['observations_total'];
                $out['observations_individual']+=(int)$r['individual'];
                // Intersection of the retained observation cohort with CRM.
                // A closure alone proves neither timing nor a valid pair.
                $out['observations_closed']+=(int)$closed;
                $out['observations_closed_sales']+=$closed ? $sold : 0;
            }
            // Count at most one pair. Prefer the first individual forecast when
            // eligible, retaining an earlier general forecast if that one is late.
            if (($matched===$id && !$post) || !$r['event_id'] || !$closed) continue;
            $from=(int)$r['observed_unix'];
            $end=(int)$r['horizon_unix'];
            $at=ConversationRecordClock::read($r['receipt']);
            $base=(int)$r['base_rub'];
            $p=(int)$r['probability_ppm']/1000000;
            if ($end<=$from || $end>$from+ModeledConversionSemanticPrediction::HORIZON_SECONDS
                || !$at || $at<=$from || $at>$end || $p<0 || $p>1 || $base<1 || $base>ModeledConversionDealValue::CAP
                || abs((int)$r['value_rub']-round($p*$base))>1) continue;
            $window=Manager3ForecastValidation::resultWindow($r,$now);
            if (!$window || $from>=$window[0] || $end<$window[1]) continue;
            $amount=$r['lead_sale_amount'];
            if ($amount!==null && (!preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/D',(string)$amount) || (float)$amount<=0)) continue;
            if ($end>$now) {
                if ($matched!==$id && $pending!==$id) {
                    $pending=$id;
                    ++$out['observations_pending'];
                    $out['observations_pending_sales']+=$sold;
                }
                continue;
            }
            if ($post) {
                ++$out['observations_compared_matched'];
                $out['observations_compared_sales']+=$sold;
            }
            if ($matched===$id) continue;
            $matched=$id;
            if ($pending===$id) {
                // A later row for this same conversation has a mature horizon.
                --$out['observations_pending'];
                $out['observations_pending_sales']-=$sold;
            }
            ++$out['observations_matched'];
            $out['observations_sales']+=$sold;
            $out['observations_priced']+=(int)($sold && $amount!==null);
        }
        return $out;
    }
}
