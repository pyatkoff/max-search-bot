<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3IdeaFeed.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';

/** CLI only. Reconcile one actual administrator projection against the canonical
 * open and unanswered sets. Never serialize identities, previews or scores. */
final class Manager3FeedHealth
{
    private const LIMIT = 10000;
    // The full audit also checks inactive conversations and their source
    // journals. This clock is never used by interactive feed reads.
    private const SECONDS = 30;

    /** A probe has its own time and outcome. No exception messages, user
     * data or query text may enter either successful or partial snapshots. */
    public static function snapshot(Closure $read): array
    {
        if (PHP_SAPI!=='cli') throw new LogicException('invalid_audit_context');
        $out=['ok'=>false,'checks'=>[]];
        foreach (['inventory','collect','retrospective','crm','dialogue','observations'] as $name) {
            $start=hrtime(true);
            try {
                $values=$read($name);
                if (!is_array($values)) throw new UnexpectedValueException();
                if ($name==='inventory') $out['ok']=($values['ok'] ?? false)===true;
                $out+=$values;
                $status='complete';
            } catch (Throwable $e) {
                $status=match (true) {
                    $e instanceof PDOException=>'database',
                    $e instanceof Manager3IdeaChanged=>'changed',
                    $e instanceof TypeError=>'type',
                    $e instanceof JsonException=>'json',
                    in_array($e->getMessage(),['audit_limit','validation_limit'],true)=>'limit',
                    in_array($e->getMessage(),['audit_unavailable','invalid_audit_context','access_changed'],true)=>'access',
                    default=>'unavailable',
                };
            }
            $out['checks'][$name]=[$status,min(60000,(int)((hrtime(true)-$start)/1000000))];
        }
        return $out;
    }

    public static function collect(PDO $pdo,?array $firstReplyIds=null): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $pdo!==ConversationDb::connection()
            || ProjectConfig::projectId()!=='anytour') throw new LogicException('invalid_audit_context');
        return self::attempt($pdo,$firstReplyIds,microtime(true),true);
    }

    private static function attempt(PDO $pdo,?array $firstReplyIds,float $start,bool $retry): array
    {
        $now=time();
        ProjectAccessService::initializeReadOnly();
        $actor=(int)$pdo->query("SELECT m.id FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id WHERE m.role='admin' AND m.is_active=1
            AND p.project_key='anytour' AND p.is_active=1 ORDER BY m.id LIMIT 1")->fetchColumn();
        if (Manager3ReadAccess::role($actor)!=='admin') throw new RuntimeException('audit_unavailable');

        // Deliberately do not join customers, profiles, tasks or message previews.
        // Missing linked records must be visible as holes in the projection.
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $needed=ManagerReplyQueueService::neededSql('c',$mysql,$mysql && ManagerReplyQueueService::supportsCorrelatedBoundary($pdo));
        // Measure the denominator independently of the forecast, reminder and
        // profile joins. Read only the two recording clocks, never raw bodies.
        $human=ManagerReplyQueueService::humanSql('last_input',$mysql).' AND '.Manager3TurnSignals::notRestartSql('last_input');
        $clock=ConversationRecordClock::sql('s.metadata_json',$mysql);
        $tailClock=str_replace('s.metadata_json','tail.metadata_json',$clock);
        $query=$pdo->query("SELECT c.id,c.manager_id,CASE WHEN $needed THEN 1 ELSE 0 END pending,
            $clock AS customer_at,$tailClock AS active_at,
            CASE WHEN tail.sender_type='manager' AND tail.direction='outbound' THEN 1 ELSE 0 END AS answered,
            CASE WHEN NOT $owner AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND COALESCE(c.lead_stage_key,'new') NOT IN ('won','lost') THEN 1 ELSE 0 END commercial
            FROM conversations c
            LEFT JOIN messages s ON s.id=(SELECT last_input.id FROM messages last_input
                WHERE last_input.conversation_id=c.id AND $human ORDER BY last_input.id DESC LIMIT 1)
            LEFT JOIN messages tail ON tail.id=(SELECT x.id FROM messages x
                WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1)
            WHERE $open LIMIT ".(self::LIMIT+1));
        $inventory=$query->fetchAll(PDO::FETCH_UNIQUE|PDO::FETCH_ASSOC);
        if (count($inventory)>self::LIMIT) throw new RuntimeException('audit_limit');
        $eligible=array_filter($inventory,static fn($r)=>$r['commercial']);
        $pending=array_filter($inventory,static fn($r)=>$r['pending']);
        $batches=$excluded=$seen=$forecasts=$expected=[];
        $baseline=$duplicates=0;
        $focus=['contextual'=>0,'aged'=>0,'backlog'=>0,'pending_backlog'=>0,'offer_reviews'=>0,
            'top_replies'=>0,'top_bookings'=>0,'top_urgent'=>0,'top_tasks'=>0,'top_offers'=>0,
            'top_other'=>0,'top_old_waits'=>0,'top_under_day'=>0,
            'priced_reviews'=>0,'top_priced_offers'=>0,'top_requests'=>0,
            'departure_estimates'=>0,'fit_matches'=>0,'fit_partial'=>0,'fit_mismatches'=>0,
            'top_departures'=>0,'top_fit_checked'=>0,'top_individual'=>0,'delivery_checks'=>0];
        $behavioural=$historyOnly=$valued=$gapReasons=$offers=[];
        $offerGaps=array_fill_keys(['history_window','scope','receipt','clock','delivery','cards',
            'request_context','reply_context','form','other'],0);
        $offerFailures=$topOffers=$dateChanges=0;
        $priorFits=$salesKeys=$attention=[];
        $priced=$requests=$legacyWaits=$individual=$departures=$compared=[];
        $observe=static function(array $rows,array $work,array $signals,array $values,array $settled,array $entries,
            array $gaps,array $unsupported,array $calibration)
            use ($now,$start,$pending,&$eligible,&$excluded,&$seen,&$forecasts,&$baseline,&$expected,&$duplicates,&$batches,
                &$focus,&$gapReasons,&$behavioural,&$historyOnly,&$valued,&$priced,&$requests,&$legacyWaits,&$individual,&$departures,&$compared,
                &$offers,&$offerGaps,&$offerFailures,&$priorFits,&$dateChanges,&$salesKeys,&$attention): void {
            if (microtime(true)-$start>self::SECONDS || count($seen)+count($rows)>self::LIMIT) {
                throw new RuntimeException('audit_limit');
            }
            $gapReasons+=$gaps;
            $cards=array_column($entries,null,'id');
            foreach ($rows as $row) {
                $id=(int)$row['id'];
                if (isset($seen[$id])) ++$duplicates;
                $seen[$id]=true;
                $signal=$signals[$id] ?? [];
                $w=$work[$id];
                if ($w['restricted'] || !empty($signal['support']) || ($signal['sol']['reason_code'] ?? '')==='support'
                    || ($w['series_reason']??'')==='support' || isset($settled[$id])) {
                    unset($eligible[$id]);
                }
                if (isset($eligible[$id],$values[$id])) {
                    $flag=Manager3SalesCoverage::attention($w,$signal,$values[$id],$cards[$id]??[],$now);
                    if ($flag!=='') $attention[$id]=$flag;
                    $forecasts[$id]=true;
                    if ($values[$id]['source']==='baseline') ++$baseline;
                    if (!empty($values[$id]['contextual'])) ++$focus['contextual'];
                    if (!empty($values[$id]['aged'])) ++$focus['aged'];
                    if ($values[$id]['source']!=='baseline' || !empty($values[$id]['contextual'])) $individual[$id]=true;
                    if (!empty($values[$id]['history_only'])) $historyOnly[$id]=true;
                    if (!empty($values[$id]['behavioural'])) $behavioural[$id]=true;
                    if (!empty($values[$id]['priced']) || !empty($values[$id]['budgeted'])) {
                        $valued[$id]=true;
                    }
                    if (isset($values[$id]['days'])) $departures[$id]=true;
                    $metric=match ($values[$id]['fit'] ?? null) {
                        'match'=>'fit_matches','partial'=>'fit_partial','mismatch'=>'fit_mismatches',default=>null,
                    };
                    if ($metric) {
                        ++$focus[$metric];
                        $compared[$id]=true;
                        $offers[$id]='compared';
                    } elseif (isset($values[$id]['offer_status'])) {
                        $status=$values[$id]['offer_status'];
                        if ($status==='unavailable') ++$offerFailures;
                        else $offers[$id]=$status;
                        if ($status==='unverified') {
                            $reason=$values[$id]['offer_gap'] ?? 'other';
                            ++$offerGaps[isset($offerGaps[$reason]) ? $reason : 'other'];
                        }
                        if (isset($values[$id]['sent_fit'])) $priorFits[$id]=$values[$id]['sent_fit'];
                        if (!empty($values[$id]['offer_date_changed'])) ++$dateChanges;
                    }
                }
                if (!isset($pending[$id])) continue;
                if ($w['since']===null && !isset($signal['input_at']) && !isset($signal['evidence']['at'])
                    && Manager3IdeaFeed::oldCalendarDay($w['activity_day'] ?? $row['last_message_at'] ?? null,$now)) {
                    $legacyWaits[$id]=true;
                }
                $due=$w['promise'] && $w['due']!==null ? strtotime($w['due'].' UTC') : null;
                if ($w['restricted'] || ($due!==null && $due<=$now-Manager3IdeaObligations::PROMISE_AGE
                    && isset($signal['input_at']) && $signal['input_at']<=$due
                    && ($w['since']===null || $w['since']<=$due))) $excluded[$id]=true;
            }
            $keys=[];
            foreach ($entries as $entry) {
                $id=(int)$entry['id'];
                if (isset($expected[$id])) ++$duplicates;
                $expected[$id]=true;
                if (empty($entry['deferral']['defer_until']) && in_array($entry['idea_lane']??null,['sale','both'],true)) {
                    // Reconstruct the reference order from the original forecasts
                    // and the same calibration snapshot, independently of the
                    // leading field in the actual page key.
                    $salesKeys[$id]=[0=>-Manager3ForecastCalibration::value($values[$id],$calibration)]+$entry['sort'];
                }
                if (!empty($entry['idea']['backlog'])) {
                    ++$focus['backlog'];
                    if (!empty($entry['delivery_check'])) ++$focus['delivery_checks'];
                    if (isset($pending[$id])) ++$focus['pending_backlog'];
                }
                if (isset($entry['idea']['offer_at'])) {
                    ++$focus['offer_reviews'];
                    if (!empty($values[$id]['priced'])) $priced[$id]=true;
                } elseif (in_array($signals[$id]['evidence']['interest'] ?? null,['offer','request'],true)
                    && !isset($signals[$id]['idea_preview'])) $requests[$id]=true;
                $keys[]=['id'=>$id,'sort'=>$entry['sort'],'idea_lane'=>$entry['idea_lane']??null,
                    'idea'=>array_intersect_key($entry['idea'],['backlog'=>1]),
                    'deferral'=>['defer_until'=>$entry['deferral']['defer_until'] ?? 0]];
            }
            $batches[]=$keys;
        };
        $first=Manager3IdeaFeed::page($pdo,$actor,'admin',gmdate('Y-m-d H:i:s',$now),1,$meta,$observe);
        // A live handoff can join between the independent inventory and
        // the page scan. Prove that the open set actually changed before
        // repeating the entire audit once, inside the original time limit.
        // Never patch the denominator to match a broken projection.
        if ($retry && microtime(true)-$start<self::SECONDS/2
            && (array_diff_key($seen,$inventory) || array_diff_key($inventory,$seen))) {
            $ids=$pdo->query("SELECT c.id FROM conversations c WHERE $open LIMIT ".(self::LIMIT+1));
            $after=array_fill_keys($ids->fetchAll(PDO::FETCH_COLUMN),true);
            if (count($after)>self::LIMIT) throw new RuntimeException('audit_limit');
            if (!array_diff_key($after,$seen) && !array_diff_key($seen,$after)) {
                return self::attempt($pdo,$firstReplyIds,$start,false);
            }
        }
        // Replay the exact paging algorithm over the same read. No second DB
        // scan per page, no chance for a change of rank between two requests.
        $shown=[];
        $consistent=Manager3ReadAccess::role($actor)==='admin';
        $active=$meta['ideas_total']-$focus['backlog'];
        $consistent=$consistent && $active>=0 && ($meta['backlog_total'] ?? 0)===$focus['backlog'];
        // Inspect the actual selected prefix, independently of the coverage
        // counts. No text, identities, per-card sequence or amounts leave here.
        $focus['priced_reviews']=count($priced);
        $focus['departure_estimates']=count($departures);
        $selling=array_filter($first,static fn($r)=>empty($r['deferral']['defer_until'])
            && in_array($r['idea_lane']??null,['sale','both'],true));
        $focus+=Manager3SalesCoverage::summary($salesKeys,$attention,array_map('intval',array_column(array_slice($selling,0,50),'id')));
        if ($focus['sales_order_errors'] || $focus['sales_above_floor']) $consistent=false;
        foreach (array_slice($selling,0,10) as $card) {
            $idea=$card['idea'];
            if (isset($idea['backlog']) || !empty($card['deferral']['defer_until'])) $consistent=false;
            $kind=match(true) {
                isset($idea['offer_at'])=>'offers',
                $idea['reason']==='booking'=>'bookings',
                $idea['reason']==='urgent'=>'urgent',
                $card['idea_next']==='task'=>'tasks',
                in_array($card['idea_next'],['reply','assign'],true)=>'replies',
                default=>'other',
            };
            ++$focus['top_'.$kind];
            if (isset($individual[$card['id']])) ++$focus['top_individual'];
            if (isset($departures[$card['id']])) ++$focus['top_departures'];
            if (isset($compared[$card['id']])) ++$focus['top_fit_checked'];
            if (isset($offers[$card['id']])) ++$topOffers;
            if ($kind==='offers' && isset($priced[$card['id']])) ++$focus['top_priced_offers'];
            if ($kind==='replies' && isset($requests[$card['id']])) ++$focus['top_requests'];
            if (isset($idea['since'])) {
                $elapsed=$now-strtotime($idea['since']);
                if ($elapsed>=7*86400) ++$focus['top_old_waits'];
                if ($elapsed>=0 && $elapsed<86400) ++$focus['top_under_day'];
            } elseif (isset($legacyWaits[$card['id']]) && in_array($card['idea_next'],['assign','reply'],true)) {
                // The old wait counter must also catch a legacy reply promoted
                // as fresh without a clock. Do not invent a wait duration.
                ++$focus['top_old_waits'];
            }
        }
        if ($focus['top_old_waits']) $consistent=false;
        for ($page=1;$page<=$meta['ideas_pages'];++$page) {
            if (microtime(true)-$start>self::SECONDS) throw new RuntimeException('audit_limit');
            $order=new Manager3IdeaOrder($page);
            foreach ($batches as $batch) $order->add($batch);
            $keys=$order->window($pageMeta);
            if ($page===1 && array_keys($keys)!==array_map('intval',array_column($first,'id'))) $consistent=false;
            $duplicates+=count(array_intersect_key($shown,$keys));
            $shown+=$keys;
        }
        $excluded=array_diff_key($excluded,$shown);
        $byOwner=[];
        foreach (array_diff_key($pending,$excluded) as $id=>$row) {
            if ($row['manager_id']!==null) $byOwner[(int)$row['manager_id']][]=$id;
        }
        $assigned=$ownerMissing=0;
        foreach ($byOwner as $owner=>$ids) {
            $assigned+=count($ids);
            foreach (array_chunk($ids,200) as $batch) {
                if (microtime(true)-$start>self::SECONDS) throw new RuntimeException('audit_limit');
                $ownerMissing+=count($batch)-Manager3IdeaFeed::assignedCoverage($pdo,$owner,$batch,$now);
            }
        }
        $missing=count(array_diff_key($pending,$shown,$excluded));
        $gap=count(array_diff_key($eligible,$forecasts));
        $ok=$consistent && !$ownerMissing && !$missing && !$gap && !$duplicates && !$offerFailures && !array_diff_key($inventory,$seen)
            && !array_diff_key($seen,$inventory) && !array_diff_key($expected,$shown) && !array_diff_key($shown,$expected)
            && count($shown)===$meta['ideas_total']+$meta['deferred_total'];
        $cross=[];
        if ($firstReplyIds!==null) {
            $cross=self::reconcile($pdo,$firstReplyIds,$inventory,$pending,$shown,$start);
            $ok=$ok && !$cross['first_unexplained'] && !$cross['unassigned_unexplained'];
        }
        $inWindow=static fn($at)=>$at!==null && $at>=$now-Manager3IdeaValue::ACTIVITY_WINDOW && $at<=$now;
        $activity=array_filter($inventory,static fn($r)=>$inWindow($r['active_at']) || $inWindow($r['customer_at']));
        $recent=array_intersect_key($activity,$eligible);
        $customers=array_filter($recent,static fn($r)=>$inWindow($r['customer_at']));
        $answered=array_filter($recent,static fn($r)=>$r['answered'] && $inWindow($r['active_at']));
        $waiting=array_intersect_key($recent,$pending);
        $window=[
            'recent14_open'=>count($activity),'recent14_eligible'=>count($recent),
            'recent14_forecasted'=>count(array_intersect_key($recent,$forecasts)),
            'recent14_individual'=>count(array_intersect_key($recent,$individual)),
            'recent14_behavioural'=>count(array_intersect_key($recent,$behavioural)),
            'recent14_general'=>count(array_diff_key(array_intersect_key($recent,$forecasts),$individual)),
            'recent14_missing'=>count(array_diff_key($recent,$forecasts)),
            'recent14_valued'=>count(array_intersect_key($recent,$valued)),
            'recent14_departures'=>count(array_intersect_key($recent,$departures)),
            'recent14_compared'=>count(array_intersect_key($recent,$compared)),
            'recent14_customers'=>count($customers),'recent14_customer_individual'=>count(array_intersect_key($customers,$individual)),
            'recent14_answered'=>count($answered),'recent14_answered_individual'=>count(array_intersect_key($answered,$individual)),
            'recent14_pending'=>count($waiting),'recent14_pending_individual'=>count(array_intersect_key($waiting,$individual)),
            'unknown_activity_clock'=>count(array_filter($eligible,static fn($r)=>$r['active_at']===null || $r['active_at']>$now)),
        ];
        $general=array_diff_key($forecasts,$individual);
        $window+=self::generalReasons('recent14',array_intersect_key($general,$recent),$gapReasons);
        $window['recent14_history_only']=count(array_intersect_key($recent,$historyOnly));
        // Keep the entire denominator, even when the last activity is undated.
        // A missing projection is neither an individual nor a general estimate.
        $window+=['all_individual'=>count($individual),'all_general'=>count($general),
            'all_behavioural'=>count($behavioural),'all_history_only'=>count($historyOnly)];
        $window+=self::generalReasons('all',$general,$gapReasons);
        try {
            require_once __DIR__.'/Manager3SentRequest.php';
            $window+=Manager3SentRequest::counts($pdo,$now);
        } catch (Throwable $unavailable) { /* Older installations have no delivery archive. */ }
        $window['offers_total']=count($offers);
        $byReason=array_count_values($offers);
        foreach (['compared','no_options','no_request','changed','expired','unverified'] as $reason) {
            $window['offers_'.$reason]=$byReason[$reason] ?? 0;
        }
        $window['offer_scan_failed']=$offerFailures;
        $window['recent14_offers_detected']=count(array_intersect_key($recent,$offers));
        $window['top_offers_detected']=$topOffers;
        $window['offers_prior_only']=count($priorFits);
        $window['recent14_prior_only']=count(array_intersect_key($recent,$priorFits));
        $window['offers_date_changed']=$dateChanges;
        foreach ($offerGaps as $reason=>$count) $window['offers_gap_'.$reason]=$count;
        require_once __DIR__.'/Manager3IdeaIndex.php';
        $live=Manager3IdeaIndex::liveIds($pdo,$actor,'admin',$now,$stats);
        if ($live!==null) {
            $window+=$stats;
            $window['index_missed']=count(array_diff(array_keys($expected),$live));
            if ($window['index_missed']) $ok=false;
        }
        return ['ok'=>$ok,'open'=>count($inventory),'eligible'=>count($eligible),'forecasted'=>count($forecasts),
            'baseline'=>$baseline,'missing_forecast'=>$gap,'pending'=>count($pending),
            'covered_pending'=>count(array_intersect_key($pending,$shown)),
            'active'=>$active,'deferred'=>$meta['deferred_total'],'excluded'=>count($excluded),
            'assigned_pending'=>$assigned,'owner_missing'=>$ownerMissing,
            'missing'=>$missing,'duplicates'=>$duplicates,'pages'=>$meta['ideas_pages']]+$cross+$focus+$window;
    }

    private static function generalReasons(string $prefix,array $general,array $reasons): array
    {
        $counts=array_fill_keys(['no_input','clock','blocked','receipt','profile','other'],0);
        foreach ($general as $id=>$_) {
            $reason=$reasons[$id] ?? 'other';
            ++$counts[isset($counts[$reason]) ? $reason : 'other'];
        }
        $out=[];
        foreach ($counts as $name=>$value) $out[$prefix.'_general_'.$name]=$value;
        return $out;
    }

    /** Compare two independent inventories. A first-response event, a waiting
     * status and a currently unanswered turn are different facts. */
    private static function reconcile(PDO $pdo,array $ids,array $inventory,array $pending,array $shown,float $start): array
    {
        require_once __DIR__.'/DialogueReviewReadService.php';
        [$from,$scope]=DialogueReviewReadService::currentNativeScope();
        $q=$pdo->prepare("SELECT c.id FROM $from WHERE $scope AND c.status='waiting_manager'
            AND c.manager_id IS NULL LIMIT ".(self::LIMIT+1));
        $q->execute(['anytour']);
        $waiting=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        $sets=[];
        foreach (['first'=>$ids,'unassigned'=>$waiting] as $name=>$list) {
            if (count($list)>self::LIMIT) throw new RuntimeException('audit_limit');
            $sets[$name]=[];
            foreach ($list as $id) {
                if (!is_int($id) || $id<1 || isset($sets[$name][$id])) throw new RuntimeException('invalid_inventory');
                $sets[$name][$id]=true;
            }
        }
        // Recheck only mismatches. Do not infer completion by subtracting
        // totals, from an old resolution event, or from the absence of a task.
        $check=array_diff_key(array_intersect_key($sets['first']+$sets['unassigned'],$inventory),$pending);
        $manual=$suspended=[];
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $resolved=ManagerReplyQueueService::manualRequestCoveredSql('c',$mysql);
        $blocked=ManagerDeliveryStateService::activeSuspensionSql('c');
        if (!$mysql) $blocked=str_replace('JSON_UNQUOTE(', '(', $blocked);
        $open=Manager3ReadAccess::openPredicate($pdo);
        $needed=ManagerReplyQueueService::neededSql('c',$mysql,$mysql && ManagerReplyQueueService::supportsCorrelatedBoundary($pdo));
        foreach (array_chunk(array_keys($check),200) as $batch) {
            if (microtime(true)-$start>self::SECONDS) throw new RuntimeException('audit_limit');
            $marks=implode(',',array_fill(0,count($batch),'?'));
            $q=$pdo->prepare("SELECT c.id,CASE WHEN $blocked THEN 1 WHEN $resolved THEN 2 ELSE 0 END reason
                FROM conversations c WHERE c.id IN ($marks) AND $open AND NOT ($needed)");
            $q->execute($batch);
            while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
                if ((int)$row['reason']===1) $suspended[$row['id']]=true;
                if ((int)$row['reason']===2) $manual[$row['id']]=true;
            }
        }
        $out=[];
        foreach ($sets as $name=>$members) {
            $out[$name.'_total']=count($members);
            $out[$name.'_shown']=count(array_intersect_key($members,$shown));
            $out[$name.'_outside']=count(array_diff_key($members,$inventory));
            $out[$name.'_queued']=count(array_intersect_key($members,$pending));
            $out[$name.'_manual']=count(array_intersect_key($members,$manual));
            $out[$name.'_suspended']=count(array_intersect_key($members,$suspended));
            $out[$name.'_unexplained']=count(array_diff_key(array_intersect_key($members,$check),$manual,$suspended));
        }
        return $out;
    }
}
