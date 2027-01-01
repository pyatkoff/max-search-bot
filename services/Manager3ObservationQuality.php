<?php
declare(strict_types=1);

/** Anonymous assessment of mature frozen predictions. One instance per
 * cohort. Never train from a dialogue score or count missing prices as zero. */
final class Manager3ObservationQuality
{
    private int $wins=0, $losses=0, $priced=0, $expected=0, $commission=0;
    private float $squared=0;

    /** A binding may have been added to an older outcome. Require one contemporaneous manager assertion. */
    public static function confirmedResult(array $r,int $at,int $end): bool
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

    /** The caller verifies the exact current scope, manager receipt and the
     * whole possible result interval. Only the pre-outcome row supplies a score. */
    public static function valid(array $o, array $window, int $receipt, ?string $amount): bool
    {
        $from=(int)$o['observed_unix'];
        $end=(int)$o['horizon_unix'];
        $p=(int)$o['probability_ppm']/1000000;
        $base=(int)$o['base_rub'];
        return $from>0 && $from<$window[0] && $end>=$window[1] && $from<$receipt && $receipt<=$end
            && $end<=$from+ModeledConversionSemanticPrediction::HORIZON_SECONDS
            && in_array($o['source'],['saved','sol','baseline'],true)
            && $p>=0 && $p<=1 && $base>0 && $base<=ModeledConversionDealValue::CAP
            && abs((int)$o['value_rub']-round($p*$base))<=1
            && ($amount===null || (preg_match('/\A(?:0|[1-9][0-9]{0,9})\.[0-9]{2}\z/D',$amount) && (float)$amount>0));
    }

    /** Latest closed CRM sample only. The earliest retained record is a
     * lower bound for this registry, not a reconstruction of past coverage. */
    public static function coverage(PDO $pdo,array $dated,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $now<1 || count($dated)>100) throw new LogicException('invalid_audit_context');
        if (!$dated) return [];
        $first=$pdo->query('SELECT /*+ MAX_EXECUTION_TIME(200) */ MIN(observed_unix)
            FROM manager3_dialogue_observations WHERE observed_unix>0')->fetchColumn();
        $ids=array_map(static fn(array $item)=>$item[0]['id'],$dated);
        $marks=implode(',',array_fill(0,count($ids),'?'));
        $q=$pdo->prepare("SELECT /*+ MAX_EXECUTION_TIME(250) */ conversation_id,scope_sha256,source,observed_unix,
                horizon_unix,probability_ppm,base_rub,value_rub
            FROM manager3_dialogue_observations WHERE conversation_id IN ($marks) AND observed_unix BETWEEN 1 AND ?
                AND individual IN (0,1) AND (after_offer=0 OR (individual=1 AND after_offer=1 AND fit IN ('match','partial','mismatch')))");
        $q->execute([...$ids,$now]);
        $seen=$out=[];
        while ($o=$q->fetch(PDO::FETCH_ASSOC)) $seen[$o['conversation_id']][]=$o;
        foreach ($dated as [$r,,$window]) {
            $id=$r['id'];
            $out[$id]=$first && $first<=$now && $window[1]<$first ? 'before_records' : 'no_prior';
            $scope=Manager3ForecastObservations::scopeHash($r);
            $receipt=ConversationRecordClock::read($r['receipt']);
            foreach ($seen[$id]??[] as $o) {
                if (!hash_equals($scope,$o['scope_sha256']) || $o['observed_unix']>=$window[0]) continue;
                $out[$id]='prior_unverified';
                if ($receipt && self::valid($o,$window,$receipt,$r['lead_sale_amount'])) {
                    $out[$id]='prior_confirmed';
                    break;
                }
            }
        }
        return $out;
    }

    public function add(float $probability,int $value,bool $won,?string $amount): void
    {
        $this->squared+=($probability-(int)$won)**2;
        if ($won) {
            ++$this->wins;
            if ($amount===null) return;
            ++$this->priced;
            $this->commission+=(int)min(ModeledConversionDealValue::CAP,
                round((float)$amount*ModeledConversionDealValue::COMMISSION_RATE));
        } else ++$this->losses;
        $this->expected+=$value;
    }

    public function scores(string $prefix): array
    {
        $quality=$this->losses>=10 && $this->wins>=10;
        $proxy=$this->losses>=10 && $this->priced>=10;
        return [
            $prefix.'_quality_ready'=>(int)$quality,
            $prefix.'_brier_ppm'=>$quality ? (int)round(1000000*$this->squared/($this->wins+$this->losses)) : 0,
            $prefix.'_proxy_ready'=>(int)$proxy,
            $prefix.'_proxy_error_bps'=>$proxy ? (int)round(10000*abs($this->expected-$this->commission)
                /max(1,$this->expected,$this->commission)) : 0,
        ];
    }
}
