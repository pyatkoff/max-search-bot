<?php
declare(strict_types=1);
require_once __DIR__.'/Manager3IdeaSignals.php';
require_once __DIR__.'/Manager3IdeaValue.php';
require_once __DIR__.'/Manager3IdeaReminders.php';
require_once __DIR__.'/Manager3SalesChecks.php';
require_once __DIR__.'/ManagerRequestProfileService.php';
require_once __DIR__.'/SalesOutcomeTripBinding.php';

/** CLI only. Keep the first raw forecast for a single verified trip, never an updated score. */
final class Manager3ForecastObservations
{
    private const PAGE = 50;

    /** Same exact identity as the sales binding, without persisting external chat IDs here. */
    public static function scopeHash(array $c): string
    {
        return SalesOutcomeTripBinding::hash(['conversation_id'=>(int)$c['id'],'project_key'=>$c['project_key'],
            'customer_id'=>(int)$c['customer_id'],'customer_channel_id'=>(int)$c['customer_channel_id'],
            'channel'=>$c['channel'],'external_chat_id'=>(string)$c['external_chat_id']]);
    }

    /** On-demand coverage audit across the two handoff states, including unprofiled leads.
     *  Unlike capture this never requires a verified trip or writes any observation. */
    public static function coverage(PDO $pdo,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction()) throw new LogicException('cli_only');
        $totals=array_fill_keys(['open','restricted','support','saved','sol','baseline','without_forecast'],0);
        $counts=['waiting_manager'=>$totals,'manager'=>$totals];
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $q=$pdo->prepare("SELECT c.id,c.project_key,c.customer_id,c.customer_channel_id,c.channel,
                c.source_id,c.manager_id,c.status,c.lead_outcome,c.lead_stage_key,
                (SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id) latest_message_id,
                NOT EXISTS (SELECT 1 FROM messages mr WHERE mr.conversation_id=c.id
                    AND mr.direction='outbound' AND mr.sender_type='manager') first_reply
            FROM conversations c WHERE c.id>? AND $open AND NOT $owner
                AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND COALESCE(c.lead_stage_key,'new') NOT IN ('won','lost')
            ORDER BY c.id LIMIT 200");
        $cursor=0;
        do {
            $q->execute([$cursor]);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            [$signals,$packages,$checks]=self::inputs($pdo,$rows,$now);
            $values=Manager3IdeaValue::forecasts($pdo,$rows,$signals,$now,$settled,$packages,checks:$checks);
            foreach ($rows as $row) {
                $cursor=(int)$row['id'];
                $signal=$signals[$cursor] ?? [];
                $reason=match (true) {
                    !empty($signal['restricted']) => 'restricted',
                    !empty($signal['support']) || ($signal['sol']['reason_code'] ?? null)==='support' => 'support',
                    default => $values[$cursor]['source'] ?? 'without_forecast',
                };
                ++$counts[$row['status']]['open'];
                ++$counts[$row['status']][$reason];
            }
        } while (count($rows)===200);
        return $counts;
    }

    /** Score the admitted batch with the same package evidence as the feed. */
    public static function inputs(PDO $pdo,array $rows,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction()) throw new LogicException('cli_only');
        $work=Manager3IdeaObligations::forForecast($pdo,$rows,$now);
        $signals=Manager3IdeaSignals::actionable($pdo,null,$rows,'admin',$work,$now);
        $packages=Manager3IdeaReminders::forecastPackages($pdo,$rows,$work,$now);
        $recent=array_filter($rows,static fn($r)=>isset($r['first_reply']) && !isset($packages[$r['id']])
            && ($work[$r['id']]['evidence']['at']??0)>$now-7*86400
            && ($work[$r['id']]['evidence']['at']??0)<=$now-86400);
        $reasons=null;
        $checks=$recent ? Manager3SalesChecks::read($pdo,$recent,$work,$now,$reasons,[],$signals) : [];
        return [$signals,$packages,$checks];
    }

    public static function capture(PDO $pdo, int $now): int
    {
        return self::scan($pdo,$now,false);
    }

    /** Scheduled work is limited to one page, even when every row is stale. */
    public static function captureNext(PDO $pdo,int $now): int
    {
        return self::scan($pdo,$now,true);
    }

    private static function scan(PDO $pdo,int $now,bool $single): int
    {
        if (PHP_SAPI !== 'cli' || $pdo->inTransaction() || $now < 1) throw new LogicException('forecast_capture_unavailable');
        $policy = self::accessSql($pdo);
        $count = $cursor = $next = 0;
        if ($single) {
            $start=$pdo->query('SELECT last_id FROM manager3_dialogue_observation_cursor WHERE id=2')->fetchColumn();
            if ($start===false) throw new LogicException('forecast_capture_unavailable');
            $cursor=(int)$start;
        }
        $visited=false;
        while ((!$single || !$visited) && ($rows = self::page($pdo,$cursor,$now,$policy))) {
            $visited=true;
            $cursor = (int)array_key_last($rows);
            if ($single && count($rows)===self::PAGE) $next=$cursor;
            [$signals,$packages,$checks] = self::inputs($pdo,array_values($rows),$now);
            $forecasts = Manager3IdeaValue::forecasts($pdo,array_values($rows),$signals,$now,$settled,$packages,checks:$checks);
            if (!$forecasts) continue;

            // Profiles and sales outcomes use the same conversation lock. Only
            // recheck and append once the comparatively expensive ranking is done.
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $pdo->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $pdo->beginTransaction();
            try {
                $fresh = self::page($pdo,0,$now,$policy,array_keys($forecasts),$single);
                $insert = $pdo->prepare('INSERT INTO manager3_forecast_observations
                    (conversation_id,trip_id,customer_id,customer_channel_id,channel,scope_sha256,
                     profile_version,profile_sha256,source,probability_ppm,base_rub,value_rub,observed_unix,horizon_unix)
                    VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
                foreach ($fresh as $id=>$row) {
                    if ($row !== $rows[$id] || !self::confirmed($pdo,$row,$now)) continue;
                    $value = $forecasts[$id];
                    // A late capture never extends the original payment window.
                    $horizon = match ($value['source']) {
                        'saved' => $value['horizon_unix'],
                        'sol' => $signals[$id]['input_at'] + ModeledConversionSemanticPrediction::HORIZON_SECONDS,
                        'baseline' => $now + ModeledConversionSemanticPrediction::HORIZON_SECONDS,
                    };
                    if ($horizon <= $now) continue;
                    $insert->execute([$id,$row['trip_id'],$row['customer_id'],$row['customer_channel_id'],
                        $row['channel'],self::scopeHash($row),$row['version'],$row['profile_sha256'],
                        $value['source'],(int)round($value['probability']*1000000),$value['base_rub'],$value['value_rub'],$now,$horizon]);
                    if ($insert->rowCount() !== 1) throw new RuntimeException('forecast_capture_unconfirmed');
                    ++$count;
                }
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                throw $e;
            }
        }
        if ($single && $next!==(int)$start) {
            $pdo->prepare('UPDATE manager3_dialogue_observation_cursor SET last_id=? WHERE id=2 AND last_id=?')
                ->execute([$next,$start]);
        }
        return $count;
    }

    /** Both optional tables may be absent on older installations. A partial rollout is ambiguous. */
    private static function shadow(PDO $pdo): bool
    {
        $missing = 0;
        foreach (['modeled_conversion_profile_versions','modeled_conversion_profile_sources'] as $table) {
            try {
                $pdo->query("SELECT project_key FROM $table LIMIT 0")->closeCursor();
            } catch (PDOException $e) {
                if (!str_contains($e->getMessage(),$table)
                    || ((int)($e->errorInfo[1] ?? 0)!==1146 && !str_contains($e->getMessage(),'no such table:'))) throw $e;
                ++$missing;
            }
        }
        if ($missing === 1) throw new RuntimeException('forecast_profile_scope_unavailable');
        return $missing === 0;
    }

    /** Join, additional predicate and optional version for the native conversations alias c. */
    public static function accessSql(PDO $pdo): array
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $join = $access = $version = '';
        if (self::shadow($pdo)) {
            [$profileId,$denied] = Manager3IdeaValue::profileScopeSql($mysql);
            $version = ',v.id AS analysis_id';
            $join = "LEFT JOIN modeled_conversion_profile_versions v ON v.id=$profileId";
            $status = "JSON_EXTRACT(CASE WHEN LENGTH(v.profile_json)<=131072 AND JSON_VALID(v.profile_json)
                THEN v.profile_json ELSE '{}' END,'$.access_status')";
            if ($mysql) $status = "JSON_UNQUOTE($status)";
            $access = "AND (v.id IS NULL OR HEX($status)=HEX('allowed')) AND NOT $denied";
        }
        return [$join,$access,$version];
    }

    private static function page(PDO $pdo, int $cursor, int $now, array $policy, array $lock=[],bool $skipBusy=false): array
    {
        [$join,$access,$version] = $policy;
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $open = Manager3ReadAccess::openPredicate($pdo);
        $owner = InternalOwnerDialogueScope::conversationSql('c');
        $filter = $lock ? 'c.id IN ('.implode(',',array_fill(0,count($lock),'?')).')' : 'c.id>?';
        $sql = "SELECT c.id,c.project_key,c.customer_id,c.customer_channel_id,c.channel,c.external_chat_id,
                c.source_id,c.manager_id,c.status,c.lead_outcome,c.lead_stage_key,
                s.id latest_message_id,p.trip_id,p.version,p.profile_sha256,p.created_at,
                NOT EXISTS (SELECT 1 FROM messages mr WHERE mr.conversation_id=c.id
                    AND mr.direction='outbound' AND mr.sender_type='manager') first_reply $version
            FROM conversations c
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND HEX(cc.project_key)=HEX(c.project_key) AND HEX(cc.channel)=HEX(c.channel)
                AND HEX(cc.external_chat_id)=HEX(c.external_chat_id) AND cc.external_chat_id<>'' AND cc.external_user_id<>''
            JOIN manager_request_profiles p ON p.conversation_id=c.id AND p.version=(
                SELECT MAX(t.version) FROM manager_request_profiles t WHERE t.conversation_id=c.id)
            JOIN messages s ON s.id=(SELECT MAX(m.id) FROM messages m WHERE m.conversation_id=c.id)
                AND s.channel=c.channel
            JOIN messages b ON b.id=p.boundary_message_id AND b.conversation_id=c.id AND b.channel=c.channel
                AND b.sender_type IN ('customer','manager')
            $join
            WHERE $filter AND $open AND NOT $owner AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND c.lead_sale_date IS NULL AND c.lead_sale_amount IS NULL
                AND p.manager_id>0 AND p.created_at<=?
                AND NOT EXISTS (SELECT 1 FROM manager_request_profiles other WHERE other.conversation_id=c.id
                    AND other.trip_id<>p.trip_id)
                AND NOT EXISTS (SELECT 1 FROM manager3_forecast_observations o WHERE o.conversation_id=c.id AND o.trip_id=p.trip_id)
                AND NOT EXISTS (SELECT 1 FROM lead_outcome_trip_bindings h WHERE h.conversation_id=c.id)
                AND NOT EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id
                    AND e.event_type IN ('tour_booking_record','sales_pipeline_outcome_observed'))
                $access
            ORDER BY c.id LIMIT ".self::PAGE.($lock && $mysql ? ($skipBusy ? ' FOR UPDATE SKIP LOCKED' : ' FOR UPDATE') : '');
        $q = $pdo->prepare($sql);
        $q->execute([...($lock ?: [$cursor]),gmdate('Y-m-d H:i:s',$now)]);
        return array_column($q->fetchAll(PDO::FETCH_ASSOC),null,'id');
    }

    private static function confirmed(PDO $pdo, array $row, int $now): bool
    {
        $created = strtotime($row['created_at'].' UTC');
        if (!$created || $created > $now || gmdate('Y-m-d H:i:s',$created) !== $row['created_at']) return false;
        try {
            $p = SalesOutcomeTripBinding::profile($pdo,(int)$row['id'],$row['trip_id'],(int)$row['version']);
        } catch (JsonException $e) {
            return false;
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'outcome_profile_invalid') throw $e;
            return false;
        }
        if (!$p || !hash_equals($row['profile_sha256'],$p['profile_sha256'])) return false;
        // A valid historical version can still be stale after a new or edited message.
        $current = ManagerRequestProfileService::forContext($pdo,$row,['as_of_message_id'=>(int)$row['latest_message_id']]);
        return ($current['status'] ?? null)==='fresh' && $current['trip_id']===$row['trip_id']
            && $current['version']===(int)$row['version'] && $current['profile_sha256']===$row['profile_sha256'];
    }
}
