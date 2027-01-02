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
require_once __DIR__.'/Manager3DialogueActivity.php';
require_once __DIR__.'/Manager3LeadActivity.php';
require_once __DIR__.'/Manager3TurnSignals.php';
require_once __DIR__.'/ManagerGhostHandoff.php';

/** Private ranking only. Never return the amounts or the underlying forecasts to the browser. */
final class Manager3IdeaValue
{
    // Same illustrative priors as ModeledConversionSemanticPrediction::PRIORS.
    private const DIALOGUE = 0.05;
    private const REQUEST = 0.083333;
    private const OFFER = 0.166667;
    private const INTENT = 0.333333;
    public const ACTIVITY_WINDOW = 14*86400;

    /** @return array<int,int> Admitted conversation id => estimated commission in whole RUB. */
    public static function read(PDO $pdo, array $rows, array $inputs, int $now): array
    {
        return array_map(static fn(array $f): int => $f['value_rub'], self::project($pdo,$rows,$inputs,$now,false));
    }

    /**
     * Caller admits the rows. Context can refine a heuristic without making it a saved prediction.
     * @param array<int,true>|null $settled Only verified known outcomes and observed payment holds.
     * @return array<int,array{value_rub:int,probability:float,base_rub:int,source:string,horizon_unix?:int,contextual?:true,behavioural?:true,aged?:true,priced?:true,fit?:string,days?:int,deadline_days?:int,confirmed_request?:true,offer_date_changed?:true}>
     */
    public static function forecasts(PDO $pdo, array $rows, array $inputs, int $now, ?array &$settled=null, array $packages=[], ?array &$gaps=null,bool $pair=false,
        ?array &$unsupported=null,array $checks=[]): array
    {
        $settled = [];
        $values=self::project($pdo,$rows,$inputs,$now,true,$settled,$packages,$gaps,$pair,$unsupported);
        // A completed form can have a short last answer ("7") and no
        // active reply flag. Its verified departure belongs to the same
        // estimate in both views and in the observation journal.
        foreach ($checks as $id=>$check) {
            $v=$values[$id]??null;
            $left=$check['departure_days']??null;
            if (($check['kind']??null)!=='first_check' || !is_int($left) || $left<0 || $left>7
                || ($v['source']??null)!=='baseline' || isset($v['days']) || isset($v['fit'])
                || !empty($v['priced']) || !empty($v['offer_date_changed'])
                || $check['at']<=$now-self::ACTIVITY_WINDOW || $check['at']>$now) continue;
            $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
            $departure=$today+$left*86400;
            $item=['context'=>['age'=>$now-$check['at'],'interest'=>'request',
                'trip'=>['from'=>$departure,'until'=>$departure]],'fresh'=>true];
            // The adjustment already limits the lifetime of an unanswered request.
            if ($item['context']['age']>=7*86400) continue;
            $v['probability']=max($v['probability'],self::REQUEST);
            $values[$id]=self::adjust($v,$item,$now);
            unset($values[$id]['history_only'],$values[$id]['behavioural'],$gaps[$id]);
        }
        return $values;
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
        array $packages=[],?array &$gaps=null,bool $pair=false,?array &$unsupported=null): array
    {
        if ($unsupported!==null) $unsupported=[];
        if ($gaps!==null) $gaps=[];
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
                if ($cover) {
                    $pending=[];
                    foreach ($current as $id=>$item) {
                        if (!$item['excluded'] && isset($item['reply_at'],$item['review'],$item['options'])
                            && array_keys($item['context']['trip'] ?? [])===['destination']
                            && (!empty($item['review']['wrong_destination']) || ($item['review']['fit']??null)==='unknown')
                            && ($inputs[$id]??null)!==[] && !self::blocked($inputs[$id]??[])) $pending[$id]=$item;
                    }
                    if ($pending) {
                        require_once __DIR__.'/Manager3OfferHistory.php';
                        // Two verified alternatives do not justify a price or a
                        // country veto from the final customer message alone.
                        foreach (Manager3OfferHistory::parallelLimits($pdo,$pending,$now) as $id) unset($current[$id]['review']);
                    }
                }
                $profiles = $native = $saved = $documentChecks = [];
                foreach ($current as $id=>$item) {
                    $input = $inputs[$id] ?? [];
                    if ($cover) {
                        if (self::blocked($input)) continue;
                        // No usable authorization or no eligible current profile: do not
                        // use any old price, private signal or trip-specific stage.
                        $out[$id] = self::general();
                    }
                    if ($item['excluded']) continue;
                    if ($cover && $item['profile_id'] === null) {
                        $base=self::baseline($item['stage'], $item['fresh'] && ($input['ready_to_book'] ?? false) === true,
                            $item['context']);
                        $out[$id]=isset($item['reply_at'])
                            ? self::answered($item,$now) : self::adjust($base,$item,$now);
                    }
                    if ((!$item['fresh'] && !isset($item['review']) && !isset($item['reply_at']) && !isset($item['activity']) && !isset($item['history_only'])) || $item['channel'] === 'website') continue;
                    if ($item['profile_id'] !== null) {
                        $profiles[$id] = $item;
                        continue;
                    }
                    if ($item['fresh'] && ($value=self::fallback($input))!==null) {
                        $out[$id]=$cover ? self::adjust($value,$item,$now) : $value;
                    }
                    if (isset($item['handoff_at']) && !isset($item['package_journal'])) $native[$id]=$item;
                }
                foreach (self::nativeForms($pdo,$native,$now) as $id=>$dates) {
                    $item=$native[$id];
                    $item['context']['interest']='request';
                    $item['context']['trip']=$dates;
                    $base=self::fallback($inputs[$id]) ?? self::baseline('new',false,$item['context']);
                    $out[$id]=self::adjust($base,$item,$now,false);
                    if (!empty($dates['request_only']) || ($out[$id]['days'] ?? -1)>=0) $out[$id]['confirmed_request']=true;
                }
                if ($profiles) {
                    $saved=self::saved($pdo, $profiles, $inputs, $now, $cover,$documentChecks);
                    foreach ($saved as $id=>$value) {
                        if ($value === null) {
                            unset($out[$id]);
                            if ($settled !== null) $settled[$id] = true;
                        } else {
                            unset($value['form_match']);
                            $out[$id] = $value;
                        }
                    }
                }
                // Only a verified, current answer may carry a private sales check.
                // A restart is not financial evidence. It can leave the operational
                // status check intact without altering the underlying prior.
                if ($cover) foreach ($current as $id=>$item) {
                    $package=$packages[$id] ?? null;
                    if (!isset($package['sales_check'],$out[$id]) || $item['excluded'] || !$item['manager_tail']
                        || $item['status']!=='manager' || !empty($item['receipt_failed'])
                        || $package['id']!==(int)$item['latest_message_id']
                        || ($item['profile_id']!==null && !isset($saved[$id]))) continue;
                    $restart=$item['restart'] && $package['sales_check']==='checkout' && $item['profile_id']===null
                        && !isset($item['package_journal']);
                    if (!$restart && ($item['reply_at'] ?? null)!==$package['at']) continue;
                    if (isset($package['form_city']) && empty($saved[$id]['form_match'])) continue;
                    $out[$id]['sales_check']=$package['sales_check'];
                    // This is a proved mismatch across the entire delivery.
                    // An unsuitable price cannot be borrowed for its forecast.
                    if (in_array($package['sales_check'],['origin','party','date'],true)) {
                        $out[$id]=self::withoutQuote($out[$id]);
                        $out[$id]['fit']='mismatch';
                    }
                }
                if ($cover) $out=Manager3DialogueActivity::refine($pdo,$current,$inputs,$out,$now)+$out;
                if ($cover) self::attachOffers($pdo,$current,$inputs,$out,$now,$gaps!==null,$pair);
                // Only the current unanswered turn. An answered or historical
                // exchange already has its own clock. Raw reads stay frozen.
                if ($cover) foreach ($current as $id=>$item) {
                    if (!$item['fresh'] || $item['excluded'] || (int)$item['input_id']!==(int)$item['latest_message_id']
                        || !in_array($out[$id]['source']??null,['saved','sol'],true)) continue;
                    $v=$out[$id];
                    $p=$v['probability'];
                    if (in_array($item['context']['interest']??null,['decline','pause','price'],true)) {
                        $p=min($p,self::baseline('new',false,$item['context'])['probability']);
                    }
                    // A long wait never raises expected commission. Preserve
                    // the first day and discount only the remaining probability.
                    $age=max(0,$now-(int)$item['input_at']-86400);
                    if ($age) $p=round($p*pow(0.5,$age/(5*86400)),6);
                    if ($p!==$v['probability']) $out[$id]=self::estimate($p,$v['source'],$v['base_rub'])+$v;
                }
                // Aggregate cause of a remaining general estimate, for the
                // private inventory audit only. Never change its eligibility.
                if ($gaps!==null) {
                    foreach ($current as $id=>$item) {
                        if (!isset($out[$id]) || $out[$id]['source']!=='baseline' || !empty($out[$id]['contextual'])) continue;
                        $gaps[$id]=match(true) {
                            (bool)$item['excluded']=>'blocked',
                            !$item['input_id']=>'no_input',
                            !$item['input_at'] || $item['input_at']>$now=>'clock',
                            isset($item['receipt_failed'])=>'receipt',
                            isset($profiles[$id])=>'profile',
                            default=>'other',
                        };
                    }
                }
                // Save the original reason for audit before the deeper pass.
                if ($cover) {
                    // A current frozen outcome stays settled unless the
                    // original procedure and a later turn are both proven.
                    $reviewed=Manager3DialogueActivity::supplement($pdo,$current,$inputs,
                        $out+array_fill_keys(array_keys($documentChecks),self::general()),$now,$crmChecks);
                    foreach ($documentChecks as $id=>$_) {
                        if (($reviewed[$id]['refinement']??null)==='procedure') unset($settled[$id]);
                        else unset($reviewed[$id]);
                    }
                    $out=$reviewed+$out;
                    foreach ($crmChecks as $id=>$review) {
                        if (empty($review['documents_sent'])) continue;
                        unset($out[$id]);
                        if ($settled!==null) $settled[$id]=true;
                        if ($unsupported!==null) $unsupported[$id]='documents_sent';
                    }
                    $out=Manager3LeadActivity::refine($pdo,$current,$inputs,$out,$now,$crmChecks,$unsupported)+$out;
                }
            } catch (PDOException $ignored) {
                // Incomplete or unavailable analytical storage is not a zero or an invitation
                // to substitute another forecast for a known profile.
            }
        }
        return $out;
    }

    /** One decision per dialogue. The current verified review takes precedence.
     * A historical delivery never supplies a price, deadline, task or receipt.
     * Only the private inventory needs the reason a comparison was unavailable.
     */
    private static function attachOffers(PDO $pdo,array $current,array $inputs,array &$out,int $now,bool $audit,bool $pair): void
    {
        $check=[];
        foreach ($current as $id=>$item) {
            if (!isset($out[$id]) || $item['excluded']
                || in_array($out[$id]['fit'] ?? null,['match','partial','mismatch'],true)) continue;
            if (($inputs[$id] ?? null)===[]) $item['new_handoff']=true;
            $check[$id]=$item;
        }
        if (!$check) return;
        require_once __DIR__.'/Manager3OfferHistory.php';
        try {
            $evidence=($pair || $audit) ? [] : null;
            $history=Manager3OfferHistory::read($pdo,$check,$now,false,$evidence);
            if ($pair) {
                $before=Manager3OfferHistory::read($pdo,$check,$now,true);
                foreach ($history as $id=>$row) {
                    $old=$before[$id] ?? [];
                    if (($old['offer_id'] ?? null)!==$row['offer_id'] || $old['latest_id']!==$row['latest_id'])
                        throw new Manager3IdeaChanged();
                    $out[$id]['before_fit']=$old['fit'] ?? $old['status'];
                    $out[$id]['before_sent_fit']=$old['sent_fit'] ?? 'none';
                    $out[$id]['offer_evidence']=$evidence[$id] ?? 'unknown';
                    $out[$id]['offer_reason']=match(true) {
                        ($row['gap'] ?? null)==='date'=>'date_change',
                        $row['status']==='no_options' && ($evidence[$id] ?? '')==='link'=>'no_snapshot',
                        $row['status']==='unverified'=>$evidence['reason'][$id] ?? 'unverified',
                        default=>$row['status'],
                    };
                }
                if (array_diff_key($before,$history)) throw new Manager3IdeaChanged();
            }
        } catch (Throwable $unavailable) {
            // An optional sales check must never take down the reply queue
            // or imply that no offers exist when the reader failed.
            if ($audit) foreach ($check as $id=>$_) $out[$id]['offer_status']='unavailable';
            return;
        }
        foreach ($history as $id=>$record) {
            if (!isset($check[$id]) || $record['latest_id']!==(int)$check[$id]['latest_message_id']) continue;
            if ($record['status']!=='compared') {
                // A verified, incompatible date changes the order of an already
                // open request only. Never transfer the earlier quote or odds.
                if (($record['gap'] ?? null)==='date') {
                    $out[$id]=self::withoutQuote($out[$id]);
                    $out[$id]['offer_date_changed']=true;
                }
                if ($audit) {
                    $out[$id]['offer_status']=$record['status'];
                    if ($record['status']==='unverified') {
                        $out[$id]['offer_gap']=!empty($evidence['missing_clock'][$id]) ? 'clock'
                            : ($evidence['reason'][$id] ?? 'other');
                    }
                    if (isset($record['sent_fit'])) $out[$id]['sent_fit']=$record['sent_fit'];
                }
                continue;
            }
            $fit=$record['fit'];
            $out[$id]['fit']=$fit;
            $item=$check[$id];
            // An uncertain child tariff can withhold a positive comparison
            // even when a different origin is certain. The latest verified
            // reply still documents demand, but its incompatible package
            // cannot supply either a price or a countdown. Recompute from
            // the customer's own facts without reviving an earlier quote.
            if ($fit==='mismatch' && $record['offer_id']===$record['latest_id']
                && !empty($out[$id]['priced']) && $out[$id]['source']==='baseline'
                && isset($item['review'],$item['reply_at'],$item['context'])
                && $item['reply_at']>=$now-self::ACTIVITY_WINDOW && $item['reply_at']<=$now) {
                // Keep the observed request for a review, erase the quote.
                $item['review']=[];
                $request=self::answered($item,$now);
                $p=min($out[$id]['probability'],$request['probability']);
                unset($out[$id]['priced'],$out[$id]['days'],$out[$id]['deadline_days']);
                $out[$id]=self::estimate($p,'baseline',$request['base_rub'])
                    + ['offer_window_conflict'=>true]+$request+$out[$id];
            }
            if ($record['fresh'] && in_array($fit,['partial','mismatch'],true)) $out[$id]=self::withoutQuote($out[$id]);
            if (!$record['fresh']) $out[$id]['historical_fit']=true;
            // A fresh answer may amend suitability, but a change of topic,
            // a refusal or a pause cannot revive the sales opportunity.
            if (!empty($item['new_handoff']) || isset($inputs[$id]['idea_preview'])
                || in_array($item['context']['interest'] ?? null,['decline','pause','price','ping','courtesy'],true)
                || !empty($out[$id]['aged']) || isset($out[$id]['sales_check'])) continue;
            if (!empty($record['review_soon']) && $fit==='mismatch' && $record['offer_id']===$record['latest_id']
                && isset($item['reply_at'],$item['review']) && !empty($out[$id]['offer_window_conflict'])
                && empty($out[$id]['priced'])) {
                $out[$id]['review_soon']=true;
                if (!$record['fresh']) $out[$id]['route_review']=true;
            }
            if (!$record['fresh']) continue;
            $f=$out[$id];
            $p=$f['probability'];
            $odds=self::fitFactor($fit);
            $p=round($odds*$p/(1-$p+$odds*$p),6);
            if (($item['context']['age'] ?? 0)>=7*86400) $p=min($p,$f['probability']);
            if ($p===$f['probability']) continue;
            $out[$id]=self::estimate($p,$f['source'],$f['base_rub'])+$f;
            unset($out[$id]['history_only'],$out[$id]['behavioural']);
            if ($f['source']==='baseline') $out[$id]['contextual']=true;
        }
    }

    // A subsequently proven conflict must not leave the old commission
    // in the ordering key. A separately confirmed budget is unaffected.
    private static function withoutQuote(array $value): array
    {
        if (empty($value['priced'])) return $value;
        unset($value['priced']);
        $value['offer_window_conflict']=true;
        return self::estimate($value['probability'],$value['source'])+$value;
    }

    private static function fitFactor(string $fit): float
    {
        return match ($fit) {
            'match'=>1.25, 'partial'=>0.80, 'mismatch'=>0.50, default=>1.0,
        };
    }

    private static function fallback(array $input): ?array
    {
        $sol = $input['sol'] ?? null;
        if (!is_array($sol) || !SolAssessment::valid($sol)) return null;
        return self::estimate($sol['purchase_30d_pct'] / 100, 'sol');
    }

    /** A manager response ends the pending turn, not the opportunity. Only
     * use the verified current exchange. Older frozen prices and probabilities
     * are deliberately unavailable here. This never manufactures a task. */
    private static function answered(array $item,int $now,array $answers=[],int $turns=0): array
    {
        $context=$item['context'];
        $context['trip']+=$answers;
        $trip=$context['trip'];
        $kind=$context['interest'];
        if ($kind===null && (isset($item['review']) || isset($trip['min_nights']) || isset($trip['budget'])
            || isset($trip['from'],$trip['destination']))) $context['interest']=$kind='request';
        $item['context']=$context;
        $base=self::baseline('new',false,$context);
        $estimate=self::adjust($base,$item,$now);
        // Distinguish readiness from a price objection, a pause and a bare
        // acknowledgement even when a one-week age cap would flatten them.
        $factor=match ($kind) {
            'decline'=>0.10, 'pause','price'=>0.45, 'ping','courtesy'=>0.55,
            'booking'=>1.25, 'offer'=>1.12, 'request'=>1.0, default=>0.75,
        };
        $delay=$item['reply_at']-(int)$item['input_at'];
        $silence=$now-$item['reply_at'];
        // A slow response and subsequent silence are distinct observations.
        // Repeated questionnaire fields help modestly, never without limit.
        $factor*=1/(1+min(4.0,$delay/21600)*0.20);
        // Fit already sets the initial odds. Its effect on the lifetime of a
        // verified reply is separate. These half-lives are ranking assumptions.
        $halfLife=match (true) {
            in_array($kind,['decline','pause','price','ping','courtesy'],true)=>2,
            !empty($estimate['offer_window_conflict']) || in_array($estimate['fit']??null,['partial','mismatch'],true)=>3,
            !empty($estimate['priced']) && ($estimate['fit']??null)==='match'=>7,
            default=>5,
        };
        $factor*=pow(0.5,$silence/($halfLife*86400));
        if (in_array($kind,[null,'request','offer','booking'],true)) {
            $factor*=1+0.035*min(5,max(0,$turns-1));
            if (isset($trip['adults'],$trip['min_nights'])) $factor*=1.08;
        }
        $p=$estimate['probability'];
        $p=round(min($context['age']>=7*86400 ? 0.025 : 1.0,$factor*$p/(1-$p+$factor*$p)),6);
        unset($estimate['aged']);
        $out=self::estimate($p,'baseline',$estimate['base_rub'])+['contextual'=>true]+$estimate;
        // Report interaction-only estimates separately from offers, budgets
        // and requests. A clock by itself is never an individual forecast.
        if ($kind===null && !isset($estimate['days']) && !isset($trip['budget'])) {
            $out['behavioural']=true;
        }
        return $out;
    }

    /** Already authorised, journalled input. A button or a system tail
     * may describe participation, never a price or a new buying request. */
    private static function interaction(array $item,int $now,array $answers,int $turns): array
    {
        $activity=$item['activity'];
        $age=$now-(int)$item['input_at'];
        $role=$activity['role'];
        // Only Manager3IdeaSignals can bind a handoff to an input. An
        // arbitrary later AI message can never grant access to trip facts.
        $direct=$item['fresh'] && !$activity['button'] && in_array($role,['ai','customer'],true)
            && $age<=self::ACTIVITY_WINDOW;
        $context=$direct ? $item['context'] : null;
        $kind=$context['interest'] ?? null;
        $trip=($context['trip'] ?? [])+($direct ? $answers : []);
        $facts=isset($trip['min_nights']) || isset($trip['budget']) || isset($trip['from']) || isset($trip['target']);
        if (!$kind && (isset($trip['adults'],$trip['min_nights']) || isset($trip['budget'])
            || isset($trip['destination'],$trip['from']))) $kind='request';
        $base=self::general();
        if ($context) {
            $item['context']=['trip'=>$trip,'interest'=>$kind,'age'=>$age];
            $base=self::baseline('new',false,$item['context']);
            if ($kind!==null && $facts && $age<7*86400) $base=self::adjust($base,$item,$now);
        }
        // Model the specific last action and the customer's participation.
        // A system notice cannot restart the customer's clock. An unanswered
        // handoff differs from a customer returning with a concrete question.
        $factor=match (true) {
            $activity['button']=>0.32,
            $role==='system'=>0.40,
            $kind==='decline'=>0.10,
            in_array($kind,['pause','price','courtesy','ping'],true)=>0.44,
            $kind==='booking'=>1.20,
            $kind==='request' || $kind==='offer'=>1.0,
            $role==='ai'=>0.72,
            default=>0.62,
        };
        if (!in_array($kind,['decline','pause','price','courtesy','ping'],true)) {
            $factor*=1+0.05*min(6,max(0,$turns-1));
            if (isset($trip['adults'],$trip['min_nights'])) $factor*=1.08;
        }
        if ($role==='ai' && !$activity['button']) {
            $factor/=1+min(3,($activity['at']-(int)$item['input_at'])/3600)*0.1;
        }
        $factor*=pow(0.5,min(60*86400,$age)/(5*86400));
        $p=$base['probability'];
        $p=round(min($age>=7*86400 ? 0.025 : 1.0,$factor*$p/(1-$p+$factor*$p)),6);
        unset($base['aged']);
        $out=self::estimate($p,'baseline',$base['base_rub'])+['contextual'=>true]+$base;
        if ($kind===null) $out['behavioural']=true;
        return $out;
    }

    /** A private projection for this read. Never rewrite a frozen prediction or its horizon.
     *  Expert odds factors are bounded assumptions until there are matched outcomes. */
    private static function adjust(array $forecast,array $item,int $now,bool $provisional=true): array
    {
        $context=$item['context'];
        if (!$context || ($context['age']>=7*86400 && !isset($item['reply_at'])) || in_array($context['interest'],
            ['decline','pause','price','ping','courtesy'],true)) return $forecast;
        $trip=$context['trip'];
        $current=$item['fresh'] || (isset($item['reply_at']) && $context['age']<=self::ACTIVITY_WINDOW);
        $option=$item['review'] ?? [];
        // An unconfirmed resort supplies neither a price nor a departure.
        // Keep the fit and the customer's own calendar and budget.
        if (!empty($option['unconfirmed_resort'])) unset($option['amount'],$option['departure']);
        $amount=$option['amount'] ?? null;
        $base=$forecast['base_rub'];
        $odds=1.0;
        $extra=[];
        if (isset($option['fit']) && ($amount!==null || !empty($option['unconfirmed_resort']))) {
            $extra['fit']=$option['fit'];
            $odds*=self::fitFactor($option['fit']);
        }
        if ($amount!==null) {
            $extra['priced']=true;
            // A quote above a stated total ceiling is not evidence that the customer will pay more.
            if (isset($option['fit'])) $amount=min($amount,$trip['budget'] ?? $amount);
        } elseif ($provisional && $current && isset($trip['budget'])) {
            $amount=$trip['budget'];
            $extra['budgeted']=true;
        }
        if ($amount!==null && $amount>=10000 && $amount<=10000000) {
            $base=min(ModeledConversionDealValue::CAP,(int)round($amount*ModeledConversionDealValue::COMMISSION_RATE));
        }
        // A cheap but unsuitable last-minute alternative cannot create urgency on a distant request.
        $departure=$trip['from'] ?? $trip['target'] ?? $option['departure'] ?? null;
        if ($departure!==null && ($option || ($current && ($context['interest']!==null || isset($item['reply_at']))))) {
            $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
            $left=intdiv($departure-$today,86400);
            if ($left<0 && ($trip['until'] ?? $trip['target_until'] ?? 0)>=$today) $left=0;
            $extra['days']=$left;
            // Timing can inform a projection without establishing a deadline.
            // Use the original interval before clamping a past start to today.
            if ($current && $context['interest']==='request' && isset($trip['from'],$trip['until'])
                && empty($trip['unresolved']) && $trip['from']>=$today && $trip['until']>=$trip['from']
                && $trip['until']<=$today+7*86400) {
                // A flexible window closes on the last feasible departure.
                // Fixed travel periods are reduced to a single departure by the form reader.
                $extra['deadline_days']=intdiv($trip['until']-$today,86400);
            }
            $deadline=$extra['deadline_days']??null;
            // Bounded ranking priors, not conversion rates measured from CRM.
            $timeFactor=match (true) {
                $left<0=>0.1,
                $deadline!==null && $deadline<=1=>2.20,
                $deadline!==null && $deadline<=3=>1.85,
                $left<=7=>1.60, $left<=14=>1.35, $left<=30=>1.15,
                $left<=60=>1.0, $left<=90=>0.90, default=>0.65,
            };
            $outside=isset($option['departure'],$trip['from'])
                && ($option['departure']<$trip['from'] || $option['departure']>$trip['until']);
            // Two close departures can still be different trips. Partial
            // matches on nights or destination cannot override a known date.
            if ($outside || !empty($trip['unresolved'])
                || (isset($option['amount'],$trip['budget']) && $option['amount']>$trip['budget'])) {
                $extra['offer_window_conflict']=true;
            }
            // A quote that cannot serve this request is not its price. Keep
            // a confirmed total budget if present, never the incompatible amount.
            // TripFit reports a partial match only for a known conflict
            // (including the number of nights). Missing evidence is unknown.
            if ($outside || in_array($option['fit']??null,['partial','mismatch'],true)) {
                unset($extra['priced']);
                $extra['offer_window_conflict']=true;
                // A short final answer (e.g. number of nights) need not
                // repeat a complete, verified request. This flag is private
                // to the internal review and never opens a customer turn.
                if ($current && isset($item['reply_at'],$trip['from'],$trip['until'],$trip['min_nights'],$trip['adults'])
                    && $trip['from']>$now && $trip['until']>=$trip['from'] && empty($trip['unresolved'])
                    && $trip['adults']>0 && $trip['min_nights']>0) $extra['review_request']=true;
                if ($current && isset($item['reply_at']) && !isset($extra['deadline_days']) && !empty($option['wrong_origin'])
                    && Manager3TripAnswers::reviewSoon($trip,$now)) $extra['review_soon']=true;
                $base=ModeledConversionDealValue::UNKNOWN_BASE;
                if ($current && $provisional && isset($trip['budget']) && $trip['budget']>=10000
                    && $trip['budget']<=10000000) {
                    $base=min(ModeledConversionDealValue::CAP,(int)round($trip['budget']*ModeledConversionDealValue::COMMISSION_RATE));
                    $extra['budgeted']=true;
                }
            }
            $odds*=!empty($extra['offer_window_conflict']) ? min(1.0,$timeFactor) : $timeFactor;
        }
        if (!empty($option['wrong_destination']) || !empty($option['wrong_party']) || !empty($option['wrong_origin'])) {
            // A high price for another route or party is not this customer's budget.
            $base=min($base,ModeledConversionDealValue::UNKNOWN_BASE);
            $odds=min($odds,0.25);
            if (!empty($option['wrong_party']) || !empty($option['wrong_origin'])) {
                unset($extra['priced'],$extra['budgeted']);
                $base=ModeledConversionDealValue::UNKNOWN_BASE;
            }
        }
        if (!empty($option['unknown_origin']) || !empty($option['unknown_children'])) {
            unset($extra['priced']);
            if (empty($extra['budgeted'])) $base=ModeledConversionDealValue::UNKNOWN_BASE;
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
    public static function profileScopeSql(bool $mysql,bool $allSources=false): array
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
            AND ps.platform=$platform AND ps.customer_key=$customer AND ps.conversation_id=$conversation"
            .($allSources ? '' : " AND ps.source_status='scope_excluded'").')';
        return [$latest,$denied];
    }

    private static function blocked(array $input): bool
    {
        return !empty($input['support']) || !empty($input['restricted'])
            || ($input['sol']['reason_code'] ?? null)==='support' || ($input['next_action'] ?? null)==='no_contact';
    }

    private static function pendingForm(array $item,array $input): bool
    {
        return $item['fresh'] && isset($input['input_id'],$item['context']) && !isset($input['idea_preview'])
            && $item['context']['age']<3*86400 && $item['context']['interest']===null
            && empty($item['context']['trip']['unresolved']);
    }

    private static function handoffAt(array $item,?string $json,int $now): ?int
    {
        $at=ConversationRecordClock::read($json);
        if ($at===null) return null;
        $meta=json_decode($json,true,32);
        if (isset($item['form_dispatch'])) {
            if ($item['form_dispatch']['at']!==$at || $item['form_dispatch']['id']!==(int)$item['input_id']
                || array_key_exists('ghost_handoff_ack_for',$meta) || array_key_exists('ghost_bot_reply_for',$meta)
                || ($meta['has_buttons'] ?? null)!==true) return null;
        } elseif (ManagerGhostHandoff::target($json,(int)$item['latest_message_id'])!==(int)$item['input_id']) return null;
        if ($at<$item['input_at'] || $at>$now || !empty($meta['is_deleted']) || !empty($meta['is_spam'])
            || !empty($meta['is_hidden']) || !empty($meta['is_forwarded']) || !empty($meta['forwarded'])
            || isset($meta['edited_at']) || ($meta['project_key'] ?? 'anytour')!=='anytour') return null;
        return $at;
    }

    /** One bounded read per admitted page. A partial journal, missing table or
     * changed owner never grants permission to bypass profile verification. */
    private static function nativeForms(PDO $pdo,array $permitted,int $now): array
    {
        if (!$permitted) return [];
        [$latest,$anySource]=self::profileScopeSql($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql',true);
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $recent='SELECT * FROM (SELECT id,conversation_id FROM messages WHERE conversation_id=? ORDER BY id DESC LIMIT 17) recent';
        $batch=implode(' UNION ALL ',array_fill(0,count($permitted),$recent));
        $rows=[];
        try {
            $q=$pdo->prepare("SELECT c.id cid,c.channel,c.customer_id,c.customer_channel_id,c.source_id,c.status,c.manager_id,
                s.id,s.sender_type,s.sender_id,s.direction,s.channel message_channel,
                CASE WHEN LENGTH(s.text)<=1024 THEN s.text END body,
                CASE WHEN LENGTH(s.metadata_json)<=4096 THEN s.metadata_json END meta
                FROM ($batch) turns JOIN conversations c ON c.id=turns.conversation_id
                LEFT JOIN messages s ON s.id=turns.id
                    AND NOT EXISTS (SELECT 1 FROM modeled_conversion_profile_sources x WHERE x.project_key='anytour'
                        AND x.source_kind='message' AND x.source_id=turns.id)
                    AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions j WHERE j.project_key='anytour'
                        AND j.source_kind='message' AND j.source_id=turns.id)
                WHERE $open AND NOT $owner AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                    AND $latest IS NULL AND NOT $anySource
                ORDER BY c.id,turns.id DESC");
            $q->execute(array_keys($permitted));
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['cid'];
                if (!isset($permitted[$id])) continue;
                $item=$permitted[$id];
                foreach (['channel','customer_id','customer_channel_id','source_id','status','manager_id'] as $field) {
                    if ((string)$item[$field] !== (string)$r[$field]) {
                        unset($permitted[$id]);
                        continue 2;
                    }
                }
                if ($r['id']===null || $r['message_channel']!==$item['channel']) {
                    unset($permitted[$id]);
                    continue;
                }
                $rows[$id][]=$r;
            }
        } catch (PDOException $unavailable) {
            return [];
        }
        $out=[];
        foreach ($rows as $id=>$list) {
            if (!isset($permitted[$id])) continue;
            $item=$permitted[$id];
            $ack=array_shift($list);
            if ((int)$ack['id']!==(int)$item['latest_message_id'] || $ack['sender_type']!=='ai'
                || $ack['sender_id']!==null || $ack['direction']!=='outbound'
                || self::handoffAt($item,$ack['meta'],$now)!==$item['handoff_at']
                || (int)($list[0]['id'] ?? 0)!==(int)$item['input_id']) continue;
            $dates=Manager3TripAnswers::nativeDates($list,(int)$item['input_at'],$ack['body']);
            if ($dates) $out[$id]=$dates;
        }
        return $out;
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
        $journal=$cover ? "(SELECT y.journal_id FROM modeled_conversion_profile_sources y
            WHERE y.project_key='anytour' AND y.source_kind='message' AND y.source_id=t.id)" : 'NULL';
        $latest = "$profileId AS profile_id, $journal AS package_journal,
            (EXISTS (SELECT 1 FROM modeled_conversion_profile_sources x WHERE x.project_key='anytour'
                AND x.source_kind='message' AND x.source_id=s.id AND x.source_status<>'present')
             OR $denied) AS excluded";
        $stage = $cover ? "COALESCE(c.lead_stage_key,'new')" : "'new'";
        $open = Manager3ReadAccess::openPredicate($pdo);
        // Resolve both frontiers together. A correlated lookup for each newer
        // inbound can scan the entire message table per row with cold MySQL statistics.
        $restart=str_replace('m.text','s.text',Manager3TurnSignals::notRestartSql('m'));
        $tail=$cover ? "CASE WHEN NOT $restart THEN 1 ELSE 0 END AS restart,
            t.sender_type AS last_role,t.channel AS last_channel,t.direction AS last_direction,
            CASE WHEN LENGTH(t.metadata_json)<=8192
            THEN t.metadata_json END AS reply_meta,CASE WHEN LENGTH(s.metadata_json)<=4096
            THEN s.metadata_json END AS input_meta," : '';
        $sql = "SELECT c.id,c.channel,c.customer_id,c.customer_channel_id,c.manager_id,c.status,c.source_id,$stage stage,
                last_turn.inbound_id AS inbound_id,s.id input_id,$clock input_at,__PROFILE__,$tail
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
            // A queue event may establish a form-only boundary. It is local to
            // this projection, never a draft ID or a key to a frozen estimate.
            if ($cover && $matches && !$item['excluded'] && $item['last_role']==='ai' && !isset($input['input_id'])
                && ($input['form_dispatch']['id'] ?? null)===(int)$item['input_id']
                && is_int($input['form_dispatch']['at'] ?? null) && ($hint['id'] ?? null)===(int)$item['input_id']) {
                $item['form_dispatch']=$input['form_dispatch'];
                $input['input_id']=$item['form_dispatch']['id'];
            }
            $hasSignal = isset($inputs[$id]) && ($hint===null || $input!==[]);
            $verified = $hasSignal ? isset($input['input_id']) && ($input['input_at'] ?? null) === $at
                : $messages[$id] === (int)$item['latest_message_id'];
            $item['fresh'] = $matches && $verified && $at > $now - ModeledConversionSemanticPrediction::HORIZON_SECONDS;
            $item['context'] = null;
            $package=$packages[$id] ?? null;
            if ($cover && $matches && ($verified || (!$hasSignal && $item['manager_tail'] && $item['status']==='manager'))
                && ($hint['id'] ?? null) === $messages[$id] && ($hint['at'] ?? null) === $at) {
                $item['context'] = ['interest'=>$hint['interest'] ?? null,'age'=>$now-$at,'trip'=>$hint['trip'] ?? []];
                // A delivered private review cannot change another turn, a
                // denied source or any saved prediction. No price goes on the wire.
                // A short quote is never a review. Only the verified reply
                // path below may link it to a customer and a delivery.
                if ($package && empty($package['estimate_only']) && !$hasSignal && !$item['excluded'] && $item['manager_tail'] && $item['status']==='manager'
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
            // A recorded manager reply may be younger than 24h or older than
            // the seven-day offer-review limit. Neither limit defines demand.
            if ($cover && !$hasSignal && !$item['excluded'] && $item['manager_tail'] && $item['status']==='manager'
                && $item['input_id'] && $at>0 && $at<=$now && $item['latest_message_id']>$item['input_id']) {
                $replyAt=ConversationRecordClock::read($item['reply_meta']);
                $reply=json_decode($item['reply_meta'] ?? '',true,32);
                $origin=json_decode($item['input_meta'] ?? '',true,32);
                $action=($origin['type'] ?? null)==='callback';
                if ($replyAt!==null && $replyAt>=$at && $replyAt<=$now && $replyAt>=$now-self::ACTIVITY_WINDOW
                    && is_array($origin) && is_array($reply) && empty($origin['is_deleted']) && empty($origin['is_bot'])
                    && empty($origin['is_spam']) && !isset($origin['edited_at']) && !isset($reply['edited_at'])
                    && empty($reply['is_deleted']) && empty($reply['is_bot'])
                    && ($reply['project_key'] ?? 'anytour')==='anytour' && ($origin['project_key'] ?? 'anytour')==='anytour'
                    && ($item['context'] || ($action && isset($item['profile_id'],$item['package_journal'])))
                    && (!array_key_exists('_manager_reply_boundary',$reply)
                        || (($reply['_manager_reply_boundary']['version'] ?? null)===1
                            && ($action || ($reply['_manager_reply_boundary']['customer_message_id'] ?? null)===(int)$item['input_id'])))) {
                    if (isset($item['review']) && $packages[$id]['at']!==$replyAt) unset($item['review'],$item['options']);
                    $item['reply_at']=$replyAt;
                    if (isset($package['sales_check']) && $package['id']===(int)$item['latest_message_id']
                        && $package['at']===$replyAt && !$action && $item['context'] && !$item['restart']) {
                        $item['check_reply']=true;
                        if (isset($package['form_city'])) $item['form_city']=$package['form_city'];
                        // A proven constraint across the request and all of
                        // our offers is specific demand. The wrong quote
                        // supplies neither the budget nor the commission.
                        elseif (in_array($package['sales_check'],['origin','party','date'],true)
                            && $item['context']['interest']===null && $at>=$now-4*86400) {
                            $item['context']['interest']='request';
                        }
                    }
                    if (($package['sales_check'] ?? null)==='checkout' && $package['id']===(int)$item['latest_message_id']
                        && $package['at']===$replyAt && !$action && $item['context'] && !$item['restart']) {
                        $item['context']['interest']='booking';
                    }
                    if ($action) $item['button']=true;
                    if ($action || $at<$now-self::ACTIVITY_WINDOW) {
                        // A button or an old request carries no transferable
                        // intent, price, criteria or permission to contact.
                        $item['metadata_only']=true;
                        $item['context']=['interest'=>null,'age'=>$now-$at,'trip'=>[]];
                        unset($item['review'],$item['options']);
                    } elseif (isset($packages[$id]['options']) && !isset($item['review'])) {
                        // Only the latest verified delivery. No contact window
                        // is extended by this private calculation.
                        $offer=$packages[$id];
                        if ($offer['id']===(int)$item['latest_message_id'] && $offer['at']===$replyAt
                            && ($fit=Manager3TripFit::compare($item['context']['trip'],$offer['options'],$now))) {
                            $item['review']=$fit;
                            $item['options']=$offer['options'];
                        }
                    }
                    // The same reply-source validation may admit a complete
                    // current questionnaire and its own confirmed delivery.
                    // This flag never creates an action or a contact window.
                    if (isset($item['review'],$item['options'],$item['package_journal'],$item['profile_id'])
                        && $item['options'] && !isset($package['sales_check']) && !$item['restart'] && !$action
                        && ($reply['type'] ?? 'message')==='message' && empty($reply['is_hidden']) && empty($reply['is_spam'])
                        && empty($reply['linked_message']) && empty($reply['attachments']) && empty($reply['forwarded'])
                        && empty($reply['is_forwarded']) && empty($reply['forward_origin'])
                        && $replyAt-$at<=86400 && empty($item['context']['trip']['unresolved'])) {
                        $item['check_reply']=true;
                        $item['quote_reply']=true;
                    }
                }
                // An explicit reply boundary must agree for routed offers too.
                if (isset($item['review']) && !isset($item['reply_at']) && is_array($reply)
                    && array_key_exists('_manager_reply_boundary',$reply)) unset($item['review'],$item['options']);
            }
            // A customer's last action can be followed by a bot handoff,
            // a system notice or a manual resolution. Only use the current
            // input, never a displaced question, quote or older saved score.
            // The queue retains only the question clock behind a system
            // notice. Keep the question non-fresh and require its journal
            // evidence on the interaction-only path below.
            $pendingNotice=$cover && $hasSignal && !$verified && $matches && !$item['restart']
                && $item['last_role']==='system' && $item['last_direction']==='outbound'
                && $item['input_id']<$item['latest_message_id'] && $at>=$now-self::ACTIVITY_WINDOW
                && !isset($input['input_id']) && !isset($input['sol']) && !isset($input['idea_preview'])
                && ($input['input_at'] ?? null)===$at;
            if ($cover && !$item['excluded'] && isset($item['profile_id'],$item['input_id'])
                && $item['last_channel']===$item['channel'] && $at>0 && $at<=$now
                && (!$hasSignal || $verified || $pendingNotice) && (!$item['manager_tail'] || isset($item['reply_at']))) {
                $active=ConversationRecordClock::read($item['reply_meta']);
                $origin=json_decode($item['input_meta'] ?? '',true,32);
                $last=json_decode($item['reply_meta'] ?? '',true,32);
                $button=($origin['type'] ?? null)==='callback';
                $direct=($origin['type'] ?? 'message')==='message' && $matches
                    && ($hint['id'] ?? null)===(int)$item['input_id'] && ($hint['at'] ?? null)===$at;
                $role=$item['last_role'];
                $admitted=$pendingNotice
                    ? $direct && empty($origin['is_hidden']) && empty($last['is_hidden']) && empty($last['is_spam'])
                        && empty($last['forwarded']) && empty($last['is_forwarded']) && empty($last['forward_origin'])
                        && empty($last['linked_message'])
                    : $direct || ($button && isset($item['package_journal']));
                if ($admitted && $active!==null && $active>=$at && $active<=$now
                    && $active>=$now-self::ACTIVITY_WINDOW && is_array($origin) && is_array($last)
                    && !isset($origin['edited_at']) && empty($origin['is_deleted']) && empty($origin['is_bot'])
                    && empty($origin['is_spam']) && empty($origin['forwarded']) && empty($origin['is_forwarded'])
                    && empty($origin['forward_origin']) && empty($last['is_deleted']) && !isset($last['edited_at'])
                    && ($origin['project_key'] ?? 'anytour')==='anytour' && ($last['project_key'] ?? 'anytour')==='anytour'
                    && in_array($role,['customer','manager','ai','system'],true)
                    && ($role!=='customer' || (int)$item['input_id']===(int)$item['latest_message_id'])) {
                    $item['activity']=['at'=>$active,'role'=>$role,'button'=>$button];
                    if (!isset($item['reply_at']) && ($button || !$item['fresh'])) {
                        $item['activity_only']=true;
                        if ($button) {
                            $item['button']=true;
                            $item['metadata_only']=true;
                            $item['context']=null;
                        }
                    }
                }
            }
            // A navigation event can be the latest inbound even though the
            // last human evidence points elsewhere. For historical callbacks
            // the bot flag can describe the message containing the button.
            // Never infer who clicked. Ignore the event as a buying signal.
            // An unanswered question may be followed by navigation and then
            // a system notice. The pending queue retains the question clock
            // without granting a current input, a saved probability or price.
            $interrupted=$cover && $hasSignal && $item['last_role']==='system'
                && !isset($input['input_id']) && !isset($input['sol']) && !isset($input['idea_preview'])
                && is_int($hint['id'] ?? null) && $hint['id']>0 && $hint['id']<(int)$item['input_id']
                && (int)$item['input_id']<(int)$item['latest_message_id']
                && is_int($hint['at'] ?? null) && $hint['at']===($input['input_at'] ?? null)
                && $hint['at']>=$now-self::ACTIVITY_WINDOW && $hint['at']<=$at;
            if ($cover && (!$hasSignal || $interrupted) && !$item['excluded']
                && !isset($item['reply_at']) && !isset($item['review']) && !isset($item['activity'])
                && isset($item['profile_id'],$item['package_journal'],$item['input_id'])
                && $at>0 && $at<=$now && $item['last_channel']===$item['channel']) {
                $active=ConversationRecordClock::read($item['reply_meta']);
                $origin=json_decode($item['input_meta'] ?? '',true,32);
                $last=json_decode($item['reply_meta'] ?? '',true,32);
                $control=in_array($origin['type'] ?? null,['callback','start','bot_started'],true) || $item['restart'];
                if ($control && (!$interrupted || ($origin['type'] ?? null)==='callback')
                    && $active!==null && $active>=$at && $active<=$now && $active>=$now-self::ACTIVITY_WINDOW
                    && is_array($origin) && is_array($last) && empty($origin['is_deleted']) && empty($origin['is_spam'])
                    && !isset($origin['edited_at']) && empty($last['is_deleted']) && !isset($last['edited_at'])
                    && ($origin['project_key'] ?? 'anytour')==='anytour' && ($last['project_key'] ?? 'anytour')==='anytour') {
                    if ($interrupted) $item['question']=['id'=>$hint['id'],'at'=>$hint['at']];
                    $item['history_only']=true;
                    $item['metadata_only']=true;
                    $item['context']=null;
                    if ($item['manager_tail'] && $item['status']==='manager' && empty($last['is_bot'])
                        && (!isset($last['_manager_reply_boundary']) || ($last['_manager_reply_boundary']['version'] ?? null)===1)) {
                        $item['reply_at']=$active;
                    }
                }
            }
            if ($cover && !$item['excluded'] && $item['last_role']==='ai' && !self::blocked($input)
                && self::pendingForm($item,$input)) {
                $item['handoff_at']=self::handoffAt($item,$item['reply_meta'],$now);
            }
            unset($item['input_meta'],$item['reply_meta']);
            $current[$id] = $item;
        }
        $replies=array_filter($current,static fn($r)=>isset($r['reply_at']));
        if ($replies) {
            // A stored outbound row alone is not a delivery. Recheck the
            // recipient's current owner and external send before using its
            // interval. Withhold uplift across an unresolved booking history.
            $sent=self::receipts($pdo,$replies,$mysql);
            foreach (array_diff_key($replies,$sent) as $id=>$_) {
                $current[$id]['receipt_failed']=true;
                unset($current[$id]['reply_at'],$current[$id]['review'],$current[$id]['activity'],$current[$id]['history_only']);
                $current[$id]['context']=null;
                $current[$id]['stage']='new';
            }
        }
        $tracked=array_filter($current,static fn($r)=>isset($r['package_journal']) && (isset($r['review']) || isset($r['reply_at'])
            || isset($r['handoff_at'],$r['profile_id'])));
        if ($tracked) {
            $ok=self::verifiedOutbound($pdo,$tracked,$packages,$now,$mysql);
            foreach ($ok as $id=>$source) {
                if (is_array($source)) $current[$id]['reply_source']=$source;
                elseif (is_int($source)) $current[$id]['handoff_observed_at']=$source;
            }
            foreach (array_diff_key($tracked,$ok) as $id=>$_) {
                if (isset($current[$id]['handoff_at'])) {
                    unset($current[$id]['handoff_at']);
                    continue;
                }
                $current[$id]['receipt_failed']=true;
                if (isset($current[$id]['reply_at'])) {
                    $current[$id]['context']=null;
                    $current[$id]['stage']='new';
                }
                unset($current[$id]['review'],$current[$id]['reply_at'],$current[$id]['activity'],$current[$id]['history_only']);
            }
        }
        return $current;
    }

    private static function receipts(PDO $pdo,array $replies,bool $mysql): array
    {
        $marks=implode(',',array_fill(0,count($replies),'?'));
        $owner=$mysql ? 'CAST(c.manager_id AS BINARY)' : 'CAST(c.manager_id AS TEXT)';
        $open=Manager3ReadAccess::openPredicate($pdo);
        try {
            $q=$pdo->prepare("SELECT c.id,m.id AS mid,c.manager_id FROM conversations c
                JOIN messages m ON m.conversation_id=c.id AND m.channel=c.channel
                WHERE m.id IN ($marks) AND m.direction='outbound' AND m.sender_type='manager'
                  AND m.sender_id=$owner AND TRIM(m.external_message_id)<>'' AND $open AND c.status='manager'
                  AND NOT EXISTS (SELECT 1 FROM messages later WHERE later.conversation_id=c.id AND later.id>m.id)
                  AND NOT EXISTS (SELECT 1 FROM conversation_events e
                      WHERE e.conversation_id=c.id AND e.event_type='tour_booking_record')");
            $q->execute(array_column($replies,'latest_message_id'));
            $out=[];
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $item=$replies[$r['id']] ?? null;
                if ($item && (int)$item['manager_id']===(int)$r['manager_id']
                    && (int)$item['latest_message_id']===(int)$r['mid']) $out[$r['id']]=true;
            }
            return $out;
        } catch (PDOException $unavailable) {
            return [];
        }
    }

    /** One bounded check for journalled offers and handoff receipts.
     *  A broken or superseded source cannot establish either. */
    private static function verifiedOutbound(PDO $pdo,array $tracked,array $packages,int $now,bool $mysql): array
    {
        if (!$mysql) new ModeledConversionStream($pdo);
        $hash=ModeledConversionStream::payloadHashSql($mysql,'message');
        $marks=implode(',',array_fill(0,count($tracked),'?'));
        $fields=Manager3TripAnswers::journalFields($mysql);
        $checkIds=array_map('intval',array_column(array_filter($tracked,static fn($r)=>isset($r['check_reply'])),'latest_message_id'));
        $snapshot=$checkIds ? 'CASE WHEN s.id IN ('.implode(',',$checkIds).') AND j.version_no=1
            AND LENGTH(j.snapshot_json)<=16384 THEN j.snapshot_json END' : 'NULL';
        try {
            $q=$pdo->prepare("SELECT s.conversation_id cid,s.sender_type,y.journal_id,j.version_no,y.platform channel,y.customer_key customer,
                y.conversation_id scope_id,j.observed_at_unix,$hash digest,$fields,$snapshot reply_snapshot
                FROM messages s JOIN modeled_conversion_profile_sources y ON y.project_key='anytour'
                    AND y.source_kind='message' AND y.source_id=s.id AND y.source_status='present'
                JOIN modeled_conversion_stream_versions j ON j.id=y.journal_id AND j.project_key=y.project_key
                    AND j.source_kind=y.source_kind AND j.source_id=s.id
                WHERE s.id IN ($marks) AND s.sender_type IN ('manager','ai') AND s.direction='outbound'
                    AND NOT EXISTS (SELECT 1 FROM modeled_conversion_stream_versions v WHERE v.project_key=j.project_key
                        AND v.source_kind=j.source_kind AND v.source_id=j.source_id AND v.version_no>j.version_no)");
            $q->execute(array_column($tracked,'latest_message_id'));
            $ok=[];
            while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
                $id=(int)$r['cid'];
                $item=$tracked[$id] ?? null;
                $at=$item['handoff_at'] ?? $item['reply_at'] ?? $packages[$id]['at'] ?? null;
                if (!$item || !is_int($at) || (string)$item['package_journal']!==(string)$r['journal_id']
                    || $r['sender_type']!==(isset($item['handoff_at']) ? 'ai' : 'manager')
                    || $r['source_status']!=='present' || $r['payload_status']!=='copied'
                    || $r['project_key']!=='anytour' || $r['source_kind']!=='message'
                    || (string)$r['source_id']!==(string)$item['latest_message_id']
                    || $r['channel']!==$item['channel'] || $r['platform']!==$item['channel']
                    || (string)$r['customer']!==(string)$item['customer_id'] || (string)$r['customer_key']!==(string)$item['customer_id']
                    || (string)$r['scope_id']!==(string)$id || (string)$r['conversation_id']!==(string)$id
                    || (int)$r['source_created_at_unix']!==$at || (int)$r['observed_at_unix']>$now
                    || (int)$r['observed_at_unix']<$at || $r['digest']!==$r['payload_sha256']) continue;
                $ok[$id]=$r['reply_snapshot']===null ? true : [(int)$r['observed_at_unix'],$r['reply_snapshot']];
                if (isset($item['handoff_at']) && (int)$r['version_no']===1) $ok[$id]=(int)$r['observed_at_unix'];
            }
            return $ok;
        } catch (PDOException $missingJournal) {
            return [];
        }
    }

    private static function saved(PDO $pdo, array $profiles, array $inputs, int $now, bool $cover,array &$documentChecks): array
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
        $checkAnswers=$cover && array_filter($profiles,static fn($r)=>isset($r['review']) || isset($r['reply_at'])
            || isset($r['activity']) || ($r['context'] && $r['fresh'] && $r['context']['age']<86400 && $r['context']['interest']===null));
        $references=$checkAnswers ? $evidence : 'NULL';
        // Button actions are not customer_message evidence. Only the time
        // and type of a fully journalled customer action can be used.
        // Never expose profile evidence, use a stored amount or read answers
        // for an action. Subject, access, version and outcome checks still apply.
        $timing=$history=$extraInputs=[];
        foreach ($profiles as $id=>$item) {
            if ($cover && isset($item['reply_at'],$item['reply_source'],$item['activity'],$item['check_reply'])
                && !isset($item['metadata_only']) && $item['context'] && !$item['restart']) {
                $extraInputs[]=(int)$item['input_id'];
            }
            if ($cover && isset($item['handoff_at'],$item['package_journal'],$item['activity'])) {
                $extraInputs[]=(int)$item['input_id'];
            }
            if (isset($item['history_only'])) $history[]=(int)$item['input_id'];
            if (isset($item['button'],$item['metadata_only'],$item['package_journal'])
                && (isset($item['reply_at']) || isset($item['activity_only']))) {
                $timing[]=(int)$item['input_id'];
            }
        }
        if ($timing) {
            $only='s.id IN ('.implode(',',$timing).')';
            $admitted="($admitted OR $only)";
            $references="CASE WHEN $only THEN NULL ELSE $references END";
        }
        if ($history) {
            // Validate the navigation event and profile, without treating it
            // as a textual answer. Only prior, independently admitted customer
            // messages may contribute to the activity count.
            $only='s.id IN ('.implode(',',$history).')';
            $admitted="($admitted OR $only)";
            $references="CASE WHEN $only THEN $evidence ELSE $references END";
        }
        // A missing or partially populated observation is not permission to
        // reconstruct a profile. Only an explicitly empty list may take the
        // separate, source-bound path for a verified current exchange.
        $sources=$sourceSnapshot='NULL';
        if ($extraInputs) {
            $empty=$mysql ? "JSON_TYPE($evidence)='ARRAY' AND JSON_LENGTH($evidence)=0"
                : "json_type($profile,'$.profile.observation_input.evidence')='array' AND json_array_length($evidence)=0";
            $only="(s.id IN (".implode(',',$extraInputs).") AND j.version_no=1 AND $empty
                AND ".$scalar($profile,'semantic_prediction.status')."='insufficient_context')";
            $admitted="($admitted OR $only)";
            $sources="CASE WHEN $only THEN COALESCE(JSON_EXTRACT($profile,'$.source_references'),'[]') END";
            $sourceSnapshot="CASE WHEN $only AND LENGTH(j.snapshot_json)<=16384 THEN j.snapshot_json END";
        }
        $q = $pdo->prepare("SELECT p.id,p.platform,p.customer_key,p.conversation_id,p.journal_cursor,p.observed_at_unix,
                $references refs_json,$sources sources_json,$sourceSnapshot source_snapshot,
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
        $permitted=$engaged=$contacts=[];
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
                if (isset($item['form_dispatch'])) continue;
                if (!$item['fresh'] || isset($item['activity_only']) || isset($item['history_only'])) continue;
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
            // A dispatch event may reset the semantic context without erasing
            // admitted customer messages in profile.observation_input.
            $emptyContext=$prediction['status']==='insufficient_context' && $prediction['current_customer_turn_count']===0
                && !$prediction['evidence'] && !$prediction['outcome_observations'] && $prediction['current_request_anchor']===null;
            if ($emptyContext && isset($item['handoff_observed_at'],$item['package_journal'],$item['activity'])
                && $item['package_journal']<=(int)$row['journal_cursor']
                && $item['handoff_observed_at']<=strtotime($prediction['input_cutoff_at'])) {
                $item['family_handoff']=true;
            }
            if ($prediction['status']==='known_outcome' || ($money['payment_hold_observed'] ?? false)) {
                $out[$id] = null;
                if ($cover && $money && !$money['payment_hold_observed'] && $prediction['status']==='known_outcome'
                    && count($prediction['outcome_observations'])===1
                    && $prediction['outcome_observations'][0]['kind']==='document_issuance') $documentChecks[$id]=true;
            } elseif (!$money || $prediction['status']==='access_denied') {
                continue;
            } elseif ($row['sources_json']!==null) {
                if (!$emptyContext) continue;
                $cursor=(int)$row['journal_cursor'];
                $cutoff=strtotime($prediction['input_cutoff_at']);
                $refs=Manager3TripAnswers::sourceRefs($row['sources_json'],$cursor,$cutoff);
                if (!Manager3TripAnswers::matchesSource($refs,(int)$row['journal_id'],(int)$item['input_id'],
                    (int)$row['available_at'],$row['source_snapshot'])) continue;
                if (isset($item['check_reply'],$item['reply_source'],$item['reply_at'])
                    && $item['reply_at']<=$cutoff && Manager3TripAnswers::matchesSource($refs,
                        (int)$item['package_journal'],(int)$item['latest_message_id'],...$item['reply_source'])) {
                    if (isset($item['quote_reply'])) {
                        // The first pass read may predate a concurrent edit.
                        // Require exactly the options from the verified copy.
                        require_once __DIR__.'/Manager3IdeaOutreach.php';
                        $body=json_decode($item['reply_source'][1],true,8)['payload']['text'] ?? null;
                        if (!is_string($body) || !Manager3IdeaOutreach::matchesQuote($body,$item['options'],$item['reply_at'],$now)) continue;
                    } else {
                        // An operational check supplies no price.
                        unset($item['review'],$item['options']);
                    }
                    unset($item['reply_source']);
                    $permitted[$id]=$item+['cursor'=>$cursor,'cutoff'=>$cutoff,'reply_sources'=>$refs,
                        'refs'=>array_fill_keys(array_map(static fn($j)=>'message:journal:'.$j,array_keys($refs)),true)];
                }
                if (isset($item['handoff_at'],$item['package_journal'],$item['activity'])
                    && $item['handoff_at']<=$cutoff && isset($refs[$item['package_journal']])) {
                    $permitted[$id]=$item+['cursor'=>$cursor,'cutoff'=>$cutoff,'handoff_sources'=>$refs];
                }
                continue;
            } elseif (isset($item['form_dispatch'])) {
                if (!isset($item['handoff_at'],$item['package_journal'],$item['activity'])
                    || $item['handoff_at']>strtotime($prediction['input_cutoff_at'])) continue;
                $refs=[];
                foreach (json_decode((string)$row['refs_json'],true,16) ?: [] as $ref) {
                    if (($ref['kind'] ?? '')==='customer_message' && is_string($ref['id'] ?? null)) $refs[$ref['id']]=true;
                }
                if ($refs) $permitted[$id]=$item+['cursor'=>(int)$row['journal_cursor'],'refs'=>$refs,
                    'cutoff'=>strtotime($prediction['input_cutoff_at'])];
                continue;
            } elseif (isset($item['history_only'])) {
                $refs=[];
                foreach (json_decode((string)$row['refs_json'],true,16) ?: [] as $ref) {
                    if (($ref['kind'] ?? '')==='customer_message' && is_string($ref['id'] ?? null)) $refs[$ref['id']]=true;
                }
                $contacts[$id]=$item+['cursor'=>(int)$row['journal_cursor'],'refs'=>$refs,
                    'cutoff'=>strtotime($prediction['input_cutoff_at'])];
                continue;
            } elseif (isset($item['reply_at'])) {
                $out[$id]=self::answered($item,$now);
            } elseif (isset($item['review'])) {
                // This was an answered question. Use only its admitted evidence and the
                // confirmed new itinerary, never a saved price or probability for the old turn.
                $base=self::baseline('offer_sent',false,$item['context']);
                $out[$id]=self::adjust($base,$item,$now);
            } elseif (isset($item['activity_only'])) {
                $out[$id]=self::general();
            } elseif (($money['status'] ?? null) === 'estimated' && is_int($money['value_rub'])) {
                $saved = self::estimate($money['estimated_probability'], 'saved', $money['full_value_base_rub'])
                    + ['horizon_unix'=>strtotime($prediction['horizon_end_at'])];
                if ($money['commission_estimate_rub']!==null) $saved['priced']=true;
                $out[$id]=$cover ? self::adjust($saved,$item,$now,$money['commission_estimate_rub']===null) : $saved;
            } elseif ($cover && $prediction['status']==='insufficient_context' && $item['context']) {
                $out[$id]=self::adjust(self::baseline('new',false,$item['context']),$item,$now);
            }
            if ($cover && isset($item['activity']) && !isset($item['reply_at']) && !isset($item['review'])
                && ($prediction['status']==='insufficient_context' || isset($item['activity_only']))
                && $prediction['status']!=='known_outcome' && empty($money['payment_hold_observed'])) {
                $engaged[$id]=$item;
            }
            // Only a bound unanswered turn may use a complete questionnaire for
            // priority. A generic bot message or later restart has no input ID.
            if ($cover && isset($item['activity']) && self::pendingForm($item,$inputs[$id] ?? [])
                && ($item['activity']['role']==='customer' || isset($item['handoff_at']))) {
                $item['pending_form']=true;
            }
            if ($checkAnswers && isset($out[$id]) && $item['context'] && $item['context']['age']<=self::ACTIVITY_WINDOW
                && !isset($item['metadata_only']) && empty($item['context']['trip']['unresolved'])
                && (isset($item['pending_form']) || isset($item['reply_at']) || isset($engaged[$id]) || (!empty($item['options']) && isset($item['review']))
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
        $turns=[];
        $details=Manager3TripAnswers::read($pdo,$permitted,$turns);
        foreach ($permitted as $id=>$item) {
            $answers=$details[$id] ?? [];
            if (isset($item['handoff_sources']) || isset($item['form_dispatch']) || isset($answers['handoff_dates'])) {
                $dates=isset($item['handoff_sources']) ? $answers : ($answers['handoff_dates'] ?? Manager3TripAnswers::confirmedDates($answers));
                if (!$dates) continue;
                $item['context']['interest']='request';
                $item['context']['trip']=$dates;
                $out[$id]=self::adjust(self::baseline('new',false,$item['context']),$item,$now,false);
                if (!empty($dates['request_only']) || ($out[$id]['days'] ?? -1)>=0) $out[$id]['confirmed_request']=true;
                continue;
            }
            if (isset($item['reply_at'])) {
                if (isset($item['quote_reply'],$item['reply_sources'])
                    && (!isset($answers['city_key']) || !Manager3TripAnswers::confirmedDates($answers)
                        || $answers['until']<=$now)) continue;
                if ($answers && isset($item['review']) && !empty($item['options'])) {
                    $item['review']=Manager3TripFit::compare($item['context']['trip']+$answers,$item['options'],$now);
                }
                $out[$id]=self::answered($item,$now,$answers,$turns[$id] ?? 0);
                if (isset($item['form_city']) && ($answers['city_key'] ?? null)===$item['form_city']
                    && Manager3TripAnswers::confirmedDates($answers) && $answers['until']>$now) {
                    $out[$id]['form_match']=true;
                }
                continue;
            }
            if (isset($item['pending_form'])) {
                if ($dates=Manager3TripAnswers::confirmedDates($answers)) {
                    $item['context']['interest']='request';
                    $item['context']['trip']=$dates;
                    // Retain a saved probability and its original horizon. A
                    // provisional estimate still receives the participation discount.
                    $out[$id]=$out[$id]['source']==='saved'
                        ? self::adjust($out[$id],$item,$now,false)
                        : self::interaction($item,$now,$answers,$turns[$id] ?? 0);
                    if (($out[$id]['days'] ?? -1)>=0) $out[$id]['confirmed_request']=true;
                    continue;
                }
                if ($out[$id]['source']==='saved') continue;
            }
            if (!$answers || isset($engaged[$id])) continue;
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
        // Only a confirmed outbound with no later response, or separately
        // verified participation. Silence is measured from that real event,
        // never from the click, bot, campaign restart or system timestamp.
        $participation=Manager3TripAnswers::participation($pdo,$contacts,$now-self::ACTIVITY_WINDOW);
        foreach ($contacts as $id=>$item) {
            $count=$participation[$id]['count'] ?? 0;
            $last=$item['reply_at'] ?? $participation[$id]['last'] ?? null;
            if ($last===null) continue;
            $factor=isset($item['reply_at']) ? 0.30 : 0.20;
            $factor*=1+min(5,$count)*0.07;
            $p=round(self::DIALOGUE*$factor*pow(0.5,($now-$last)/(5*86400)),6);
            $out[$id]=self::estimate($p,'baseline')+['contextual'=>true,'behavioural'=>true,'history_only'=>true];
        }
        foreach ($engaged as $id=>$item) {
            $value=$out[$id] ?? self::general();
            if ($value['source']!=='baseline' || !empty($value['contextual'])) continue;
            $out[$id]=self::interaction($item,$now,$details[$id] ?? [],$turns[$id] ?? 0);
        }
        return $out;
    }
}
