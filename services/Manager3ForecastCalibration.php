<?php
declare(strict_types=1);

/** Private, aggregate adjustment to the Ideas order. Never changes the source predictions. */
final class Manager3ForecastCalibration
{
    private const DAY = 86400;
    private const SOURCES = ['saved','sol','baseline'];
    private const VERSION = 1;
    public const MAX_LEDGER_BYTES = 1048576;

    public static function value(array $f,array $factors): int
    {
        $factor=$factors[$f['source']] ?? 1;
        if ($factor==1) return $f['value_rub'];
        return (int)round($f['base_rub'] * min(1,$f['probability']*$factor));
    }

    /** One small read per projection. Never query outcomes or train on the request path. */
    public static function current(PDO $pdo,int $now): array
    {
        try {
            $r=$pdo->query('SELECT refreshed_unix,report_json FROM manager3_forecast_calibration
                WHERE id=1 AND LENGTH(report_json)<=16384')->fetch(PDO::FETCH_ASSOC);
            if (!$r || (int)$r['refreshed_unix']>$now || (int)$r['refreshed_unix']<=$now-2*self::DAY) return [];
            $report=json_decode($r['report_json'],true,16,JSON_THROW_ON_ERROR);
            if (($report['version'] ?? null)!==self::VERSION || ($report['as_of'] ?? null)!==(int)$r['refreshed_unix']) return [];
            $out=[];
            foreach (self::SOURCES as $source) {
                $part=$report['sources'][$source] ?? null;
                if (($part['decision'] ?? null)!=='validated') continue;
                $factor=$part['factor'] ?? null;
                if (is_float($factor) && $factor===self::candidate($part['train']??null,$part['check']??null)
                    && self::improved($part['check'],$part['adjusted_check']??null)) $out[$source]=$factor;
            }
            return $out;
        } catch (PDOException|JsonException $ignored) {
            return [];
        }
    }

    /** Rebuild from immutable first observations. Raw forecasts prevent feedback drift.
     *  Outcomes for the older set must be observable before the check period starts. */
    public static function report(PDO $pdo,int $now,bool $save=false): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1) throw new LogicException('cli_only');
        require_once __DIR__.'/Manager3ForecastObservations.php';
        require_once __DIR__.'/Manager3ObservationQuality.php';
        $groups=[];
        foreach (self::SOURCES as $key) $groups[$key]=['train'=>[],'check'=>[]];
        foreach (self::history($pdo,$now) as $row) {
            $key=$row['source'];
            if (!isset($groups[$key])) continue;
            $sample=(int)$row['observed_unix']<=$now-90*self::DAY ? 'train' : 'check';
            $groups[$key][$sample][]=self::verified($pdo,$row);
        }
        $report=['version'=>self::VERSION,'as_of'=>$now,'horizon_days'=>30,'sources'=>[]];
        foreach ($groups as $key=>$sets) $report['sources'][$key]=self::evaluate($sets);
        if ($save) {
            $sql='INSERT INTO manager3_forecast_calibration (id,refreshed_unix,report_json) VALUES (1,?,?) ';
            $sql.=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
                ? 'ON DUPLICATE KEY UPDATE report_json=IF(refreshed_unix<=?, ?,report_json), refreshed_unix=GREATEST(refreshed_unix,?)'
                : 'ON CONFLICT(id) DO UPDATE SET report_json=excluded.report_json,refreshed_unix=excluded.refreshed_unix
                    WHERE refreshed_unix<=excluded.refreshed_unix';
            $json=json_encode($report,JSON_THROW_ON_ERROR);
            $args=[$now,$json];
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') array_push($args,$now,$json,$now);
            $pdo->prepare($sql)->execute($args);
        }
        return $report;
    }

    /**
     * Private, read-only reconciliation of owner-supplied gross commissions.
     * JSON rows: [conversation_id, trip_id, binding_operation_id, gross_kopecks].
     * One final RUB figure per sale. No names, messages, estimates or rates.
     * Neither a missing row nor the CRM sale amount represents a commission.
     */
    public static function commissionReport(PDO $pdo,int $now,string $json): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1) throw new LogicException('cli_only');
        require_once __DIR__.'/Manager3ForecastObservations.php';
        require_once __DIR__.'/Manager3ObservationQuality.php';
        $rows=strlen($json)<=self::MAX_LEDGER_BYTES ? json_decode($json,false,4) : null;
        if (!is_array($rows) || !$rows || count($rows)>10000) throw new InvalidArgumentException('invalid_commissions');
        $ledger=$operations=[];
        foreach ($rows as $line) {
            if (!is_array($line) || count($line)!==4 || !is_int($line[0]) || $line[0]<1
                || !SalesOutcomeTripBinding::hex($line[1],32) || !SalesOutcomeTripBinding::hex($line[2],32)
                || !is_int($line[3]) || $line[3]<0 || $line[3]>999999999999
                || isset($ledger[$line[0]]) || isset($operations[$line[2]])) throw new InvalidArgumentException('invalid_commissions');
            $ledger[$line[0]]=$line;
            $operations[$line[2]]=true;
        }
        $count=$sales=$losses=$paired=$actual=$expected=0;
        foreach (self::history($pdo,$now,true) as $row) {
            if (!in_array($row['source'],self::SOURCES,true)) continue;
            ++$count;
            $outcome=self::verified($pdo,$row,$operation);
            if (!$outcome) continue;
            if ($outcome[2]) {
                ++$sales;
                $line=$ledger[$row['id']]??null;
                if (!$line || $line[1]!==$row['trip_id'] || $line[2]!==$operation) continue;
                $amount=$row['lead_sale_amount'];
                if ($amount!==null && (!preg_match('/\A[0-9]{1,10}\.[0-9]{2}\z/D',$amount)
                    || $line[3]>(int)str_replace('.','',$amount))) continue;
                ++$paired;
                $actual+=$line[3];
            } else ++$losses;
            // Compare the frozen estimate (including confirmed losses) to
            // the actual gross total. Never cap or infer an actual payment.
            $expected+=(int)$row['value_rub']*100;
        }
        $ready=$paired>=10 && $losses>=10 && $paired*5>=$sales*4 && ($sales+$losses)*5>=$count*4;
        return ['observations'=>$count,'sales'=>$sales,'losses'=>$losses,'submitted'=>count($ledger),'paired_sales'=>$paired,
            'ready'=>$ready,'gross_commission_error_bps'=>$ready
                ? (int)round(10000*abs($expected-$actual)/max(1,$expected,$actual)) : null];
    }

    /** A closed conversation can have a valid result. Recheck scope and exclude owner/test data. */
    private static function history(PDO $pdo,int $now,bool $allMature=false): Generator
    {
        [$join,$access]=Manager3ForecastObservations::accessSql($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        // The separate ledger review can include the gap. It never writes
        // factors or changes the independent train and check windows.
        $period=$allMature ? 'o.observed_unix BETWEEN ? AND ? AND o.horizon_unix<=?'
            : '((o.observed_unix BETWEEN ? AND ?) OR (o.observed_unix BETWEEN ? AND ?))';
        $times=$allMature ? [$now-150*self::DAY,$now,$now]
            : [$now-150*self::DAY,$now-90*self::DAY,$now-60*self::DAY,$now-30*self::DAY];
        $q=$pdo->prepare("SELECT o.trip_id,o.profile_version,o.profile_sha256,o.observed_unix,o.horizon_unix,o.scope_sha256,
                o.source,o.probability_ppm,o.value_rub,o.base_rub,c.id,c.customer_id,c.customer_channel_id,
                c.project_key,c.channel,c.external_chat_id,c.lead_outcome,c.lead_sale_date,c.lead_sale_amount,
                c.lead_close_reason,c.lead_outcome_note,c.lead_outcome_updated_at,c.lead_outcome_manager_id,
                h.created_at AS result_time,h.id AS result_id,
                CASE WHEN LENGTH(e.payload_json)<=4096 THEN e.payload_json END receipt
            FROM manager3_forecast_observations o JOIN conversations c ON c.id=o.conversation_id
            LEFT JOIN lead_outcome_trip_bindings h ON h.conversation_id=c.id AND h.trip_id=o.trip_id
                AND h.manager_id=c.lead_outcome_manager_id AND h.manager_id>0
                AND NOT EXISTS (SELECT 1 FROM lead_outcome_trip_bindings b WHERE b.conversation_id=c.id AND b.id<>h.id)
            LEFT JOIN conversation_events e ON e.conversation_id=h.conversation_id AND e.event_type='sales_pipeline_outcome_observed'
                AND HEX(e.event_type)=HEX('sales_pipeline_outcome_observed')
                AND HEX(e.actor_type)=HEX('manager') AND HEX(e.actor_id)=HEX(CAST(h.manager_id AS CHAR))
                AND NOT EXISTS (SELECT 1 FROM conversation_events t WHERE t.conversation_id=c.id AND t.event_type=e.event_type AND t.id<>e.id)
            $join
            WHERE (o.conversation_id>? OR (o.conversation_id=? AND o.trip_id>?))
                AND $period
                AND c.project_key='anytour' AND c.is_test=0 AND NOT $owner
                AND o.channel=c.channel AND o.customer_id=c.customer_id AND o.customer_channel_id=c.customer_channel_id
                $access
            ORDER BY o.conversation_id,o.trip_id LIMIT 200");
        $cursor=0;
        $trip='';
        do {
            $q->execute([$cursor,$cursor,$trip,...$times]);
            $rows=$q->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $cursor=(int)$row['id'];
                $trip=$row['trip_id'];
                yield $row;
            }
        } while (count($rows)===200);
    }

    private static function verified(PDO $pdo,array $r,?string &$operation=null): ?array
    {
        $operation=null;
        try {
            return self::matched($pdo,$r,$operation);
        } catch (JsonException $ignored) {
            return null;
        } catch (RuntimeException $invalid) {
            if (!in_array($invalid->getMessage(),['outcome_profile_invalid','outcome_binding_invalid'],true)) throw $invalid;
            return null;
        }
    }

    /** Unmatched, unresolved, revised or reopened cases are unknown, never negative examples. */
    private static function matched(PDO $pdo,array $r,?string &$operation): ?array
    {
        $start=(int)$r['observed_unix'];
        $end=(int)$r['horizon_unix'];
        if ($end<=$start || $end>$start+30*self::DAY) return null;
        $amount=$r['lead_sale_amount'];
        $won=$r['lead_outcome']==='won';
        $base=(int)$r['base_rub'];
        $p=(int)$r['probability_ppm']/1000000;
        if (!$r['result_id'] || (!$won && $r['lead_outcome']!=='lost')
            || $p<0 || $p>1 || $base<1 || $base>ModeledConversionDealValue::CAP
            || abs((int)$r['value_rub']-round($p*$base))>1
            || !hash_equals($r['scope_sha256'],Manager3ForecastObservations::scopeHash($r))) return null;
        $at=strtotime($r['result_time'].' UTC');
        if (!$at || $at<=$start || $at>$end || gmdate('Y-m-d H:i:s',$at)!==$r['result_time']
            || !Manager3ObservationQuality::confirmedResult($r,$at,$end)) return null;
        $head=SalesOutcomeTripBinding::head($pdo,(int)$r['id']);
        if (!$head || (int)$head['id']!==(int)$r['result_id'] || $head['trip_id']!==$r['trip_id']
            || !hash_equals($r['scope_sha256'],hash('sha256',$head['scope_json']))
            || !hash_equals($head['outcome_sha256'],SalesOutcomeTripBinding::hash(SalesOutcomeTripBinding::outcome($r)))
            || (int)$head['profile_version']<(int)$r['profile_version']) return null;
        $profile=SalesOutcomeTripBinding::profile($pdo,(int)$r['id'],$r['trip_id'],(int)$r['profile_version']);
        if (!$profile || !hash_equals($r['profile_sha256'],$profile['profile_sha256'])) return null;
        if ((int)$head['profile_version']!==(int)$r['profile_version']) {
            $profile=SalesOutcomeTripBinding::profile($pdo,(int)$r['id'],$r['trip_id'],(int)$head['profile_version']);
        }
        if (!$profile || !hash_equals($head['profile_sha256'],$profile['profile_sha256'])) return null;
        $commission=0;
        if ($won) {
            $date=$r['lead_sale_date'];
            $zone=new DateTimeZone('Europe/Moscow');
            $when=DateTimeImmutable::createFromFormat('!Y-m-d',(string)$date,$zone);
            $day=static fn(int $t)=>(new DateTimeImmutable('@'.$t))->setTimezone($zone)->format('Y-m-d');
            // CRM stores a calendar day. A sale on the forecast day may predate the forecast.
            if (!$when || $when->format('Y-m-d')!==$date || $date<=$day($start) || $date>$day($at)) return null;
            // CRM sale amount is a proxy for commission. A missing amount has no monetary label.
            $commission=is_numeric($amount) && (float)$amount>0
                ? (int)min(ModeledConversionDealValue::CAP,round((float)$amount*ModeledConversionDealValue::COMMISSION_RATE))
                : null;
        } elseif ($amount!==null || $r['lead_sale_date']!==null || trim((string)$r['lead_close_reason'])==='') return null;
        $operation=$head['operation_id'];
        return [$p,$base,(int)$won,$commission];
    }

    private static function metrics(array $rows,float $factor=1.0): array
    {
        $count=$won=$priced=$expected=$actual=$pricedWins=0;
        $predicted=$error=0.0;
        foreach ($rows as $row) {
            if ($row===null) continue;
            [$raw,$base,$y,$commission]=$row;
            $p=min(1,$raw*$factor);
            ++$count;
            $won+=$y;
            $predicted+=$p;
            $error+=($p-$y)**2;
            if ($commission!==null) {
                ++$priced;
                $pricedWins+=$y;
                $expected+=(int)round($p*$base);
                $actual+=$commission;
            }
        }
        return ['observations'=>count($rows),'matched'=>$count,'sales'=>$won,'predicted_sales'=>round($predicted,6),
            'brier'=>$count ? round($error/$count,8) : null,'amount_pairs'=>$priced,'priced_sales'=>$pricedWins,
            'expected_rub'=>$expected,'crm_commission_proxy_rub'=>$actual];
    }

    private static function enough(array $m,int $min): bool
    {
        foreach (['observations','matched','sales','priced_sales'] as $name) {
            if (!is_int($m[$name]??null) || $m[$name]<0) return false;
        }
        return $m['matched']>=$min && $m['observations']>=$m['matched'] && $m['matched']*5 >= $m['observations']*4
            && $m['sales']>0 && $m['sales']<$m['matched'] && $m['priced_sales']<=$m['sales']
            && (is_float($m['predicted_sales']??null) || is_int($m['predicted_sales']??null))
            && $m['predicted_sales']>0 && $m['predicted_sales']<=$m['matched'];
    }

    // Both computation and use enforce the same evidence thresholds. A saved
    // "validated" label alone cannot activate an incomplete projection.
    private static function candidate(mixed $train,mixed $check): ?float
    {
        if (!is_array($train) || !is_array($check) || !self::enough($train,50) || !self::enough($check,25)
            || $check['priced_sales']*5 < $check['sales']*4) return null;
        return round(max(0.8,min(1.2,$train['sales']/$train['predicted_sales'])),6);
    }

    private static function improved(array $check,mixed $after): bool
    {
        if (!is_array($after)) return false;
        foreach (['observations','matched','sales','priced_sales','crm_commission_proxy_rub'] as $key) {
            if (!is_int($check[$key]??null) || $check[$key]<0 || ($after[$key]??null)!==$check[$key]) return false;
        }
        foreach ([$check,$after] as $set) {
            if (!is_int($set['expected_rub']??null) || $set['expected_rub']<0
                || !(is_float($set['brier']??null) || is_int($set['brier']??null))
                || $set['brier']<0 || $set['brier']>1) return false;
        }
        $gap=static fn(array $m)=>abs($m['expected_rub']-$m['crm_commission_proxy_rub']);
        return $after['brier']<$check['brier'] && $gap($after)<$gap($check);
    }

    private static function evaluate(array $sets): array
    {
        $train=self::metrics($sets['train']);
        $check=self::metrics($sets['check']);
        $result=['train'=>$train,'check'=>$check,'decision'=>'insufficient','factor'=>1.0];
        $factor=self::candidate($train,$check);
        if ($factor===null) return $result;
        $after=self::metrics($sets['check'],$factor);
        $result['candidate']=$factor;
        $result['adjusted_check']=$after;
        if (self::improved($check,$after)) {
            $result['factor']=$factor;
            $result['decision']='validated';
        } else $result['decision']='no_improvement';
        return $result;
    }
}
