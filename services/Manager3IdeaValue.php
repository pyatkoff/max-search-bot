<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';
require_once __DIR__.'/ModeledConversionDealValue.php';
require_once __DIR__.'/ModeledConversionValueRegistry.php';
require_once __DIR__.'/ModeledConversionStream.php';
require_once __DIR__.'/SolAssessment.php';
require_once __DIR__.'/Manager3TripFit.php';
require_once __DIR__.'/Manager3TripAnswers.php';

/** Private ranking only. Never return the amounts or the underlying forecasts to the browser. */
final class Manager3IdeaValue
{
    // Same illustrative priors as ModeledConversionSemanticPrediction::PRIORS.
    private const DIALOGUE = 0.05;
    private const REQUEST = 0.083333;
    private const OFFER = 0.166667;
    private const INTENT = 0.333333;

    /** @return array<int,int> Admitted conversation id => estimated commission in whole RUB. */
    public static function read(PDO $pdo, array $rows, array $inputs, int $now): array
    {
        return array_map(static fn(array $f): int => $f['value_rub'], self::project($pdo,$rows,$inputs,$now,false));
    }

    /**
     * Caller admits the rows. Context can refine a heuristic without making it a saved prediction.
     * @param array<int,true>|null $settled Only verified known outcomes and observed payment holds.
     * @return array<int,array{value_rub:int,probability:float,base_rub:int,source:string,horizon_unix?:int,contextual?:true,aged?:true,priced?:true,fit?:string,days?:int}>
     */
    public static function forecasts(PDO $pdo, array $rows, array $inputs, int $now, ?array &$settled=null, array $packages=[]): array
    {
        $settled = [];
        return self::project($pdo,$rows,$inputs,$now,true,$settled,$packages);
    }

    private static function estimate(float $probability, string $source, int $base=ModeledConversionDealValue::UNKNOWN_BASE): array
    {
        return ['value_rub'=>(int)round($base*$probability),'probability'=>$probability,'base_rub'=>$base,'source'=>$source];
    }

    /** A fresh handoff with no admissible evidence must not inherit an older deal. */
    public static function general(): array
    {
        return self::estimate(self::DIALOGUE,'baseline');
    }

    private static function baseline(string $stage, bool $ready, ?array $context): array
    {
        $stagePrior = match (true) {
            $stage === 'booking' => self::INTENT,
            in_array($stage,['selecting','offer_sent'], true) => self::REQUEST,
            default => self::DIALOGUE,
        };
        $prior = $ready ? self::INTENT : $stagePrior;
        if ($context === null) return self::estimate($prior, 'baseline');
        // These discounts are conservative ranking assumptions, not measured conversion rates.
        // A fresh objection supersedes an old stage. A new search for a cheaper option is a request.
        $p = match ($context['interest']) {
            'decline' => self::DIALOGUE/10,
            'pause','price' => self::DIALOGUE/2,
            'booking' => self::INTENT,
            'offer' => $ready ? self::INTENT : self::OFFER,
            'request' => $ready ? self::INTENT : self::REQUEST,
            default => $prior,
        };
        // An old booking instruction alone cannot sustain a high chance of payment today.
        $cap = match (true) {
            $context['age'] >= 7*86400 => self::DIALOGUE/2,
            $context['age'] >= 86400 => self::REQUEST,
            default => 1.0,
        };
        $p = min($p,$cap);
        $out = self::estimate($p,'baseline');
        if ($p !== $stagePrior) {
            // Count only differences that survive the cap. A stale timestamp
            // alone is not evidence that the conversation was understood.
            if ($p === min($stagePrior,$cap)) $out['aged'] = true;
            else $out['contextual'] = true;
        }
        return $out;
    }

    private static function project(PDO $pdo, array $rows, array $inputs, int $now, bool $cover, ?array &$settled=null,
        array $packages=[]): array
    {
        if (!$rows || $pdo->inTransaction()) return [];
        $out = [];
        $channels = $cover ? ['max','telegram','website'] : ['max','telegram'];
        foreach (array_chunk($rows, 200) as $page) {
            $allowed = $messages = [];
            foreach ($page as $row) {
                $id = (int)$row['id'];
                if ($row['project_key'] !== 'anytour' || !in_array($row['channel'], $channels, true)
                    || !in_array($row['lead_outcome'] ?? null, [null,'open'], true)
                    || (!$cover && (!$row['latest_message_id'] || (isset($inputs[$id]) && !isset($inputs[$id]['input_id']))))) continue;
                $allowed[$id] = $row;
                // Evidence after an answer can refine a baseline only. It never grants access
                // to a price or Sol estimate for the older turn.
                $messages[$id] = (int)($inputs[$id]['input_id']
                    ?? ($cover ? ($inputs[$id]['evidence']['id'] ?? null) : null) ?? $row['latest_message_id']);
            }
            if (!$allowed) continue;
            try {
                $current = self::current($pdo, $allowed, $messages, $inputs, $now, $cover, array_intersect_key($packages,$allowed));
                $profiles = [];
                foreach ($current as $id=>$item) {
                    $input = $inputs[$id] ?? [];
                    if ($cover) {
                        if (!empty($input['support']) || !empty($input['restricted'])
                            || ($input['sol']['reason_code'] ?? null) === 'support'
                            || ($input['next_action'] ?? null) === 'no_contact') continue;
                        // No usable authorization or no eligible current profile: do not
                        // use any old price, private signal or trip-specific stage.
                        $out[$id] = self::general();
                    }
                    if ($item['excluded']) continue;
                    if ($cover && $item['profile_id'] === null) {
                        $base=self::baseline($item['stage'], $item['fresh'] && ($input['ready_to_book'] ?? false) === true,
                            $item['context']);
                        $out[$id]=self::adjust($base,$item,$now);
                    }
                    if ((!$item['fresh'] && !isset($item['review'])) || $item['channel'] === 'website') continue;
                    if ($item['profile_id'] !== null) {
                        $profiles[$id] = $item;
                        continue;
                    }
                    if ($item['fresh'] && ($value=self::fallback($input))!==null) {
                        $out[$id]=$cover ? self::adjust($value,$item,$now) : $value;
                    }
                }
                if ($profiles) {
                    foreach (self::saved($pdo, $profiles, $inputs, $now, $cover) as $id=>$value) {
                        if ($value === null) {
                            unset($out[$id]);
                            if ($settled !== null) $settled[$id] = true;
                        } else $out[$id] = $value;
                    }
                }
            } catch (PDOException $ignored) {
                // Incomplete or unavailable analytical storage is not a zero or an invitation
                // to substitute another forecast for a known profile.
            }
        }
        return $out;
    }

    private static function fallback(array $input): ?array
    {
        $sol = $input['sol'] ?? null;
        if (!is_array($sol) || !SolAssessment::valid($sol)) return null;
        return self::estimate($sol['purchase_30d_pct'] / 100, 'sol');
    }

    /** A private projection for this read. Never rewrite a frozen prediction or its horizon.
     *  Expert odds factors are bounded assumptions until there are matched outcomes. */
    private static function adjust(array $forecast,array $item,int $now,bool $provisional=true): array
    {
        $context=$item['context'];
        if (!$context || $context['age']>=7*86400 || in_array($context['interest'],
            ['decline','pause','price','ping','courtesy'],true)) return $forecast;
        $trip=$context['trip'];
        $option=$item['review'] ?? [];
        $amount=$option['amount'] ?? null;
        $base=$forecast['base_rub'];
        $odds=1.0;
        $extra=[];
        if ($amount!==null) {
            $extra['priced']=true;
            // A quote above a stated total ceiling is not evidence that the customer will pay more.
            if (isset($option['fit'])) {
                $amount=min($amount,$trip['budget'] ?? $amount);
                $extra['fit']=$option['fit'];
                $odds*=match ($option['fit']) {
                    'match'=>1.25, 'partial'=>0.80, 'mismatch'=>0.50, default=>1.0,
                };
            }
        } elseif ($provisional && $item['fresh'] && isset($trip['budget'])) {
            $amount=$trip['budget'];
        }
        if ($amount!==null && $amount>=10000 && $amount<=10000000) {
            $base=min(ModeledConversionDealValue::CAP,(int)round($amount*ModeledConversionDealValue::COMMISSION_RATE));
        }
        // A cheap but unsuitable last-minute alternative cannot create urgency on a distant request.
        $departure=$trip['from'] ?? $trip['target'] ?? $option['departure'] ?? null;
        if ($departure!==null && ($option || ($item['fresh'] && $context['interest']!==null))) {
            $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
            $left=intdiv($departure-$today,86400);
            if ($left<0 && ($trip['until'] ?? $trip['target_until'] ?? 0)>=$today) $left=0;
            $extra['days']=$left;
            $timeFactor=match (true) {
                $left<0=>0.1, $left<=7=>1.60, $left<=14=>1.35, $left<=30=>1.15,
                $left<=60=>1.0, $left<=90=>0.90, default=>0.65,
            };
            $outside=isset($option['departure'],$trip['from'])
                && ($option['departure']<$trip['from'] || $option['departure']>$trip['until']);
            $odds*=($outside || !empty($trip['unresolved'])) ? min(1.0,$timeFactor) : $timeFactor;
        }
        if (!empty($option['wrong_destination']) || !empty($option['wrong_party'])) {
            // A high price for another country or party is not this customer's budget.
            $base=min($base,ModeledConversionDealValue::UNKNOWN_BASE);
            $odds=min($odds,0.25);
            if (!empty($option['wrong_party'])) {
                unset($extra['priced']);
                $base=ModeledConversionDealValue::UNKNOWN_BASE;
            }
        }
        if (!$extra && $amount===null) return $forecast;
        $p=$forecast['probability'];
        $p=round(($odds*$p)/(1-$p+$odds*$p),6);
        $adjusted=self::estimate($p,$forecast['source'],$base)+$forecast;
        if ($forecast['source']==='baseline') {
            unset($adjusted['aged']);
            $adjusted['contextual']=true;
        }
        return $adjusted+$extra;
    }

    /** Latest version and scope denial for native conversations alias c, shared by live and offline reads. */
    public static function profileScopeSql(bool $mysql): array
    {
        // Migration 066 indexes ASCII keys. Converting the indexed side to
        // utf8mb4 can scan the whole project for each native conversation.
        $platform = $mysql ? 'CAST(c.channel AS CHAR CHARACTER SET ascii) COLLATE ascii_bin' : 'c.channel';
        $customer = $mysql ? 'CAST(c.customer_id AS CHAR CHARACTER SET ascii) COLLATE ascii_bin' : 'CAST(c.customer_id AS TEXT)';
        $conversation = $mysql ? 'CAST(c.id AS CHAR CHARACTER SET ascii) COLLATE ascii_bin' : 'CAST(c.id AS TEXT)';
        // Even with matching collations, a backward PRIMARY scan for LIMIT 1
        // can walk the entire history when this particular scope is missing.
        $timeIndex = $mysql ? ' FORCE INDEX (ix_profile_scope_time)' : '';
        $latest = "(SELECT pv.id FROM modeled_conversion_profile_versions pv$timeIndex WHERE pv.project_key='anytour'
            AND pv.platform=$platform AND pv.customer_key=$customer AND pv.conversation_id=$conversation
            ORDER BY pv.id DESC LIMIT 1)";
        $denied = "EXISTS (SELECT 1 FROM modeled_conversion_profile_sources ps WHERE ps.project_key='anytour'
            AND ps.platform=$platform AND ps.customer_key=$customer AND ps.conversation_id=$conversation
            AND ps.source_status='scope_excluded')";
        return [$latest,$denied];
    }

    private static function current(PDO $pdo, array $allowed, array $messages, array $inputs, int $now, bool $cover,
        array $packages): array
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $clock = ConversationRecordClock::sql('s.metadata_json', $mysql);
        $owner = InternalOwnerDialogueScope::conversationSql('c');
        $marks = implode(',', array_fill(0, count($allowed), '?'));
        // Select the latest version BEFORE checking validity. Never resurrect an older
        // trip when the new profile is denied, unpriced, corrupt or not yet processed.
        [$profileId,$denied] = self::profileScopeSql($mysql);
        $journal=$packages ? "(SELECT y.journal_id FROM modeled_conversion_profile_sources y
            WHERE y.project_key='anytour' AND y.source_kind='message' AND y.source_id=t.id)" : 'NULL';
        $latest = "$profileId AS profile_id, $journal AS package_journal,
            (EXISTS (SELECT 1 FROM modeled_conversion_profile_sources x WHERE x.project_key='anytour'
                AND x.source_kind='message' AND x.source_id=s.id AND x.source_status<>'present')
             OR $denied) AS excluded";
        $stage = $cover ? "COALESCE(c.lead_stage_key,'new')" : "'new'";
        $open = Manager3ReadAccess::openPredicate($pdo);
        // Resolve both frontiers together. A correlated lookup for each newer
        // inbound can scan the entire message table per row with cold MySQL statistics.
        $sql = "SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.manager_id,c.status,c.source_id,$stage stage,
                s.id input_id,$clock input_at,__PROFILE__,
                t.id latest_message_id,
                CASE WHEN t.channel=c.channel AND t.sender_type='manager' AND t.direction='outbound' THEN 1 ELSE 0 END manager_tail
            FROM conversations c
            LEFT JOIN (
                SELECT m.conversation_id, MAX(m.id) tail_id, MAX(CASE WHEN m.direction='inbound' THEN m.id END) inbound_id
                FROM messages m WHERE m.conversation_id IN ($marks) GROUP BY m.conversation_id
            ) last_turn ON last_turn.conversation_id=c.id
            LEFT JOIN messages s ON s.id=last_turn.inbound_id AND s.channel=c.channel AND s.sender_type='customer'
            LEFT JOIN messages t ON t.id=last_turn.tail_id
            WHERE c.id IN ($marks) AND $open AND (c.lead_outcome IS NULL OR c.lead_outcome='open') AND NOT $owner";
        $params = [...array_keys($allowed), ...array_keys($allowed)];
        try {
            $q = $pdo->prepare(str_replace('__PROFILE__', $latest, $sql));
            $q->execute($params);
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02' && !str_contains($e->getMessage(), 'no such table:')) throw $e;
            $missing = str_contains($e->getMessage(), 'modeled_conversion_profile_versions');
            if (!$missing && !str_contains($e->getMessage(), 'modeled_conversion_profile_sources')) throw $e;
            // Only a genuinely pre-migration installation can use Sol without a
            // scope check. A lone remaining table may still contain a denial.
            $bothMissing = false;
            $other = $missing ? 'modeled_conversion_profile_sources' : 'modeled_conversion_profile_versions';
            try {
                $pdo->query("SELECT project_key FROM $other LIMIT 0")->closeCursor();
            } catch (PDOException $probe) {
                if (!str_contains($probe->getMessage(),$other)
                    || ($probe->getCode() !== '42S02' && !str_contains($probe->getMessage(),'no such table:'))) throw $probe;
                $bothMissing = true;
            }
            $q = $pdo->prepare(str_replace('__PROFILE__', 'NULL AS profile_id,NULL AS package_journal,'.($bothMissing ? '0' : '1').' AS excluded', $sql));
            $q->execute($params);
        }
        $current = [];
        while ($item = $q->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$item['id'];
            $row = $allowed[$id] ?? null;
            if (!$row || !in_array($item['stage'], ['new','working','clarifying','selecting','offer_sent',
                'waiting_customer','follow_up','booking'], true)) continue;
            foreach (['channel','customer_id','customer_channel_id','manager_id','status','source_id','latest_message_id'] as $field) {
                if ((string)$item[$field] !== (string)$row[$field]) continue 2;
            }
            $at = (int)$item['input_at'];
            $input = $inputs[$id] ?? [];
            $hint = $input['evidence'] ?? null;
            unset($input['evidence']);
            $matches = $item['input_id'] !== null && $messages[$id] === (int)$item['input_id'] && $at > 0 && $at <= $now;
            $hasSignal = isset($inputs[$id]) && ($hint===null || $input!==[]);
            $verified = $hasSignal ? isset($input['input_id']) && ($input['input_at'] ?? null) === $at
                : $messages[$id] === (int)$item['latest_message_id'];
            $item['fresh'] = $matches && $verified && $at > $now - ModeledConversionSemanticPrediction::HORIZON_SECONDS;
            $item['context'] = null;
            if ($cover && $matches && ($verified || (!$hasSignal && $item['manager_tail'] && $item['status']==='manager'))
                && ($hint['id'] ?? null) === $messages[$id] && ($hint['at'] ?? null) === $at) {
                $item['context'] = ['interest'=>$hint['interest'] ?? null,'age'=>$now-$at,'trip'=>$hint['trip'] ?? []];
                // A delivered private review cannot change another turn, a
                // denied source or any saved prediction. No price goes on the wire.
                $package=$packages[$id] ?? null;
                if ($package && !$hasSignal && !$item['excluded'] && $item['manager_tail'] && $item['status']==='manager'
                    && $package['id']===(int)$item['latest_message_id'] && $package['at']>=$at
                    && $package['at']<=$now-86400 && $package['at']>$now-7*86400
                    && $at>$now-ModeledConversionSemanticPrediction::HORIZON_SECONDS
                    && is_int($package['rub']) && $package['rub']>=10000 && $package['rub']<=10000000) {
                    $match=isset($package['options']) ? Manager3TripFit::compare($item['context']['trip'],$package['options'],$now)
                        : ['amount'=>$package['rub']];
                    if ($match) {
                        $item['review']=$match;
                        $item['options']=$package['options'] ?? [];
                    }
                }
            }
            $current[$id] = $item;
        }
        $tracked=array_filter($current,static fn($r)=>isset($r['review'],$r['package_journal']));
        if ($tracked) {
            $ok=self::verifiedOffers($pdo,$tracked,$packages,$now,$mysql);
            foreach (array_diff_key($tracked,$ok) as $id=>$_) unset($current[$id]['review']);
        }
        return $current;
    }

    /** One bounded check for already journalled offers. A broken or superseded source
     *  withholds its price without affecting the other inbox rows or granting contact. */
    private static function verifiedOffers(PDO $pdo,array $tracked,array $packages,int $now,bool $mysql): array
    {
        if (!$mysql) new ModeledConversionStream($pdo);
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $marks=implode(',',array_fill(0,count($tracked),'?'));
        $fields=Manager3TripAnswers::journalFields($mysql);
        try {
            $q=$pdo->prepare("SELECT s.conversation_id cid,y.journal_id,y.platform channel,y.customer_key customer,
                y.conversation_id scope_id,j.observed_at_unix,$hash digest,$fields
                FROM messages s JOIN modeled_conversion_profile_sources y ON y.project_key='anytour'
                    AND y.source_kind='message' AND y.source_id=s.id AND y.source_status='present'
                JOIN modeled_conversion_stream_versions j ON j.id=y.journal_id AND j.project_key=y.project_key
                    AND j.source_kind=y.source_kind AND j.source_id=s.id
                WHERE s.id IN ($marks) AND s.sender_type='manager' AND s.direction='outbound'
                    AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions v WHERE v.project_key=j.project_key
                        AND v.source_kind=j.source_kind AND v.source_id=j.source_id AND v.version_no>j.version_no)");
            $q->execute(array_column($tracked,'latest_message_id'));
            $ok=[];
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['cid'];
                $item=$tracked[$id] ?? null;
                if (!$item || (string)$item['package_journal']!==(string)$r['journal_id']
                    || $r['source_status']!=='present' || $r['payload_status']!=='copied'
                    || $r['project_key']!=='anytour' || $r['source_kind']!=='message'
                    || (string)$r['source_id']!==(string)$item['latest_message_id']
                    || $r['channel']!==$item['channel'] || $r['platform']!==$item['channel']
                    || (string)$r['customer']!==(string)$item['customer_id'] || (string)$r['customer_key']!==(string)$item['customer_id']
                    || (string)$r['scope_id']!==(string)$id || (string)$r['conversation_id']!==(string)$id
                    || (int)$r['source_created_at_unix']!==$packages[$id]['at'] || (int)$r['observed_at_unix']>$now
                    || (int)$r['observed_at_unix']<$packages[$id]['at'] || $r['digest']!==$r['payload_sha256']) continue;
                $ok[$id]=true;
            }
            return $ok;
        } catch (PDOException $missingJournal) {
            return [];
        }
    }

    private static function saved(PDO $pdo, array $profiles, array $inputs, int $now, bool $cover): array
    {
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        if (!$mysql) new ModeledConversionStream($pdo); // Registers the SQLite equivalent of SHA2.
        $hash = ModeledConversionStream::payloadHashSql($mysql, 'message');
        $marks = implode(',', array_fill(0, count($profiles), '?'));
        $profile = "CASE WHEN LENGTH(p.profile_json)<=131072 AND JSON_VALID(p.profile_json) THEN p.profile_json ELSE '{}' END";
        $snapshot = "CASE WHEN JSON_VALID(j.snapshot_json) THEN j.snapshot_json ELSE '{}' END";
        $scalar = static function(string $doc, string $path) use ($mysql): string {
            $value = "JSON_EXTRACT($doc,'$.$path')";
            return $mysql ? "JSON_UNQUOTE($value)" : $value;
        };
        // The global journal cursor alone cannot prove this message was admitted.
        $evidence = "JSON_EXTRACT($profile,'$.profile.observation_input.evidence')";
        $admitted = $mysql
            ? "JSON_CONTAINS($evidence,JSON_OBJECT('id',CONCAT('message:journal:',j.id),'kind','customer_message'))"
            : "EXISTS (SELECT 1 FROM json_each($profile,'$.profile.observation_input.evidence') e
                WHERE CASE WHEN e.type='object' THEN json_extract(e.value,'$.id')='message:journal:'||j.id
                    AND json_extract(e.value,'$.kind')='customer_message' ELSE 0 END)";
        $checkAnswers=$cover && array_filter($profiles,static fn($r)=>isset($r['review'])
            || ($r['context'] && $r['fresh'] && $r['context']['age']<86400 && $r['context']['interest']===null));
        $references=$checkAnswers ? $evidence : 'NULL';
        $q = $pdo->prepare("SELECT p.id,p.platform,p.customer_key,p.conversation_id,p.journal_cursor,p.observed_at_unix,
                $references refs_json,
                s.id input_id,x.journal_id,j.observed_at_unix available_at,".$scalar($snapshot,'source_created_at_unix')." input_at,
                ".$scalar($profile,'profile.prediction_at')." predicted_at,
                JSON_EXTRACT($profile,'$.subject') subject_json,
                JSON_EXTRACT($profile,'$.semantic_prediction') semantic_json,
                JSON_EXTRACT($profile,'$.deal_value_prediction') money_json
            FROM modeled_conversion_profile_versions p
            JOIN messages s ON s.conversation_id=p.conversation_id AND s.channel=p.platform
            LEFT JOIN modeled_conversion_profile_sources x ON x.project_key=p.project_key
                AND x.source_kind='message' AND x.source_id=s.id
            LEFT JOIN modeled_conversion_stream_versions j ON j.id=x.journal_id AND j.project_key=x.project_key
                AND j.source_kind=x.source_kind AND j.source_id=x.source_id
            WHERE p.id IN ($marks) AND s.id IN ($marks) AND p.project_key='anytour'
                AND ".$scalar($profile,'access_status')."='allowed'
                AND (x.source_id IS NULL OR (x.source_status='present' AND x.platform=p.platform
                AND x.customer_key=p.customer_key AND x.conversation_id=p.conversation_id AND x.journal_id<=p.journal_cursor
                AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions v WHERE v.project_key=j.project_key
                    AND v.source_kind=j.source_kind AND v.source_id=j.source_id AND v.version_no>j.version_no)
                AND ".$scalar($snapshot,'source_status')."='present' AND ".$scalar($snapshot,'payload_status')."='copied'
                AND ".$scalar($snapshot,'source_kind')."='message' AND ".$scalar($snapshot,'source_id')."=s.id
                AND ".$scalar($snapshot,'project_key')."=p.project_key AND ".$scalar($snapshot,'platform')."=p.platform
                AND ".$scalar($snapshot,'customer_key')."=p.customer_key AND ".$scalar($snapshot,'conversation_id')."=p.conversation_id
                AND ".$scalar($snapshot,'payload_sha256')."=$hash AND $admitted))");
        $q->execute([...array_column($profiles,'profile_id'), ...array_column($profiles,'input_id')]);
        $out = [];
        $permitted=[];
        while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
            $id = (int)$row['conversation_id'];
            $item = $profiles[$id] ?? null;
            if (!$item || (string)$item['profile_id'] !== (string)$row['id'] || (string)$item['input_id'] !== (string)$row['input_id']) continue;
            $subject = ['project_key'=>'anytour','platform'=>$item['channel'],'customer_key'=>(string)$item['customer_id'],
                'conversation_id'=>(string)$id];
            $packet = ['subject'=>json_decode((string)$row['subject_json'],true,16),'access_status'=>'allowed',
                'profile'=>['prediction_at'=>$row['predicted_at']],
                'semantic_prediction'=>json_decode((string)$row['semantic_json'],true,32),
                'deal_value_prediction'=>json_decode((string)$row['money_json'],true,32)];
            $checked = ModeledConversionValueRegistry::predictionFields($packet);
            $prediction = $checked['semantic_prediction']['value'];
            if ($checked['prediction_subject'] !== $subject || !is_array($prediction)
                || $prediction['journal_cursor'] !== (string)$row['journal_cursor']
                || strtotime($prediction['profile_prediction_at']) !== (int)$row['observed_at_unix']
                || strtotime($prediction['frozen_at']) > $now) continue;
            if ($row['journal_id'] === null) {
                if (!$item['fresh']) continue;
                // A new question can reach Sol before the next analytical tick. Only
                // the fresh Sol input qualifies, never the older price or probability.
                if ($prediction['status']==='predicted' && strtotime($prediction['frozen_at']) < (int)$item['input_at']) {
                    $value = self::fallback($inputs[$id] ?? []);
                    if ($cover) {
                        $base=$value ?? self::baseline('new', ($inputs[$id]['ready_to_book'] ?? false) === true,$item['context']);
                        $out[$id]=self::adjust($base,$item,$now);
                    } elseif ($value !== null) $out[$id] = $value;
                }
                continue;
            }
            if ((int)$item['input_at'] !== (int)$row['input_at'] || (int)$row['available_at'] < (int)$item['input_at']
                || strtotime($prediction['input_cutoff_at']) < (int)$row['available_at']
                || strtotime($prediction['horizon_end_at']) <= $now) continue;
            $money = ModeledConversionDealValue::saved($packet);
            if ($prediction['status']==='known_outcome' || ($money['payment_hold_observed'] ?? false)) {
                $out[$id] = null;
            } elseif (!$money || $prediction['status']==='access_denied') {
                continue;
            } elseif (isset($item['review'])) {
                // This was an answered question. Use only its admitted evidence and the
                // confirmed new itinerary, never a saved price or probability for the old turn.
                $base=self::baseline('offer_sent',false,$item['context']);
                $out[$id]=self::adjust($base,$item,$now);
            } elseif (($money['status'] ?? null) === 'estimated' && is_int($money['value_rub'])) {
                $saved = self::estimate($money['estimated_probability'], 'saved', $money['full_value_base_rub'])
                    + ['horizon_unix'=>strtotime($prediction['horizon_end_at'])];
                $out[$id]=$cover ? self::adjust($saved,$item,$now,$money['commission_estimate_rub']===null) : $saved;
            } elseif ($cover && $prediction['status']==='insufficient_context' && $item['context']) {
                $out[$id]=self::adjust(self::baseline('new',false,$item['context']),$item,$now);
            }
            if ($checkAnswers && isset($out[$id]) && $item['context'] && $item['context']['age']<7*86400
                && empty($item['context']['trip']['unresolved']) && (!empty($item['options']) && isset($item['review'])
                    || ($item['fresh'] && $item['context']['age']<86400 && $item['context']['interest']===null
                        && $prediction['status']==='insufficient_context'))) {
                $refs=[];
                foreach (json_decode((string)$row['refs_json'],true,16) ?: [] as $ref) {
                    if (($ref['kind'] ?? '')==='customer_message' && is_string($ref['id'] ?? null)) $refs[$ref['id']]=true;
                }
                if ($refs) $permitted[$id]=$item+['cursor'=>(int)$row['journal_cursor'],'refs'=>$refs,
                    'cutoff'=>strtotime($prediction['input_cutoff_at'])];
            }
        }
        // Only after validating the exact current input, subject, horizon and outcome.
        // No questionnaire data can supply permission to send or revive a saved price.
        foreach (Manager3TripAnswers::read($pdo,$permitted) as $id=>$answers) {
            $item=$permitted[$id];
            $item['context']['trip']+=$answers;
            if (isset($item['review'])) {
                $item['review']=Manager3TripFit::compare($item['context']['trip'],$item['options'],$now);
                $base=self::baseline('offer_sent',false,$item['context']);
            } else {
                if (!isset($answers['adults'],$answers['min_nights'])) continue;
                $item['context']['interest']='request';
                $base=self::baseline('new',false,$item['context']);
            }
            $out[$id]=self::adjust($base,$item,$now);
        }
        return $out;
    }
}
