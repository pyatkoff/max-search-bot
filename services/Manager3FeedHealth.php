<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3IdeaFeed.php';
require_once __DIR__.'/InternalOwnerDialogueScope.php';

/** CLI only. Reconcile one actual administrator projection against the canonical
 * open and unanswered sets. Never serialize identities, previews or scores. */
final class Manager3FeedHealth
{
    private const LIMIT = 10000;
    private const SECONDS = 15;

    public static function collect(PDO $pdo,?array $firstReplyIds=null): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $pdo!==ConversationDb::connection()
            || ProjectConfig::projectId()!=='anytour') throw new LogicException('invalid_audit_context');
        $start=microtime(true);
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
        $query=$pdo->query("SELECT c.id,c.manager_id,CASE WHEN $needed THEN 1 ELSE 0 END pending,
            CASE WHEN NOT $owner AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND COALESCE(c.lead_stage_key,'new') NOT IN ('won','lost') THEN 1 ELSE 0 END commercial
            FROM conversations c WHERE $open LIMIT ".(self::LIMIT+1));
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
            'top_departures'=>0,'top_fit_checked'=>0,'top_individual'=>0];
        $priced=$requests=$legacyWaits=$individual=$departures=$compared=[];
        $observe=static function(array $rows,array $work,array $signals,array $values,array $settled,array $entries)
            use ($now,$start,$pending,&$eligible,&$excluded,&$seen,&$forecasts,&$baseline,&$expected,&$duplicates,&$batches,
                &$focus,&$priced,&$requests,&$legacyWaits,&$individual,&$departures,&$compared): void {
            if (microtime(true)-$start>self::SECONDS || count($seen)+count($rows)>self::LIMIT) {
                throw new RuntimeException('audit_limit');
            }
            foreach ($rows as $row) {
                $id=(int)$row['id'];
                if (isset($seen[$id])) ++$duplicates;
                $seen[$id]=true;
                $signal=$signals[$id] ?? [];
                $w=$work[$id];
                if ($w['restricted'] || !empty($signal['support']) || ($signal['sol']['reason_code'] ?? '')==='support'
                    || ($signal['next_action'] ?? '')==='no_contact' || isset($settled[$id])) {
                    unset($eligible[$id]);
                }
                if (isset($eligible[$id],$values[$id])) {
                    $forecasts[$id]=true;
                    if ($values[$id]['source']==='baseline') ++$baseline;
                    if (!empty($values[$id]['contextual'])) ++$focus['contextual'];
                    if (!empty($values[$id]['aged'])) ++$focus['aged'];
                    if ($values[$id]['source']!=='baseline' || !empty($values[$id]['contextual'])) $individual[$id]=true;
                    if (isset($values[$id]['days'])) $departures[$id]=true;
                    $metric=match ($values[$id]['fit'] ?? null) {
                        'match'=>'fit_matches','partial'=>'fit_partial','mismatch'=>'fit_mismatches',default=>null,
                    };
                    if ($metric) {
                        ++$focus[$metric];
                        $compared[$id]=true;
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
                if (!empty($entry['idea']['backlog'])) {
                    ++$focus['backlog'];
                    if (isset($pending[$id])) ++$focus['pending_backlog'];
                }
                if (isset($entry['idea']['offer_at'])) {
                    ++$focus['offer_reviews'];
                    if (!empty($values[$id]['priced'])) $priced[$id]=true;
                } elseif (in_array($signals[$id]['evidence']['interest'] ?? null,['offer','request'],true)
                    && !isset($signals[$id]['idea_preview'])) $requests[$id]=true;
                $keys[]=['id'=>$id,'sort'=>$entry['sort'],'idea'=>array_intersect_key($entry['idea'],['long_wait'=>1,'since'=>1,'backlog'=>1]),
                    'deferral'=>['defer_until'=>$entry['deferral']['defer_until'] ?? 0]];
            }
            $batches[]=$keys;
        };
        $first=Manager3IdeaFeed::page($pdo,$actor,'admin',gmdate('Y-m-d H:i:s',$now),1,$meta,$observe);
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
        foreach (array_slice($first,0,min(10,max(0,$active))) as $card) {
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
        $ok=$consistent && !$ownerMissing && !$missing && !$gap && !$duplicates && !array_diff_key($inventory,$seen)
            && !array_diff_key($seen,$inventory) && !array_diff_key($expected,$shown) && !array_diff_key($shown,$expected)
            && count($shown)===$meta['ideas_total']+$meta['deferred_total'];
        $cross=[];
        if ($firstReplyIds!==null) {
            $cross=self::reconcile($pdo,$firstReplyIds,$inventory,$pending,$shown,$start);
            $ok=$ok && !$cross['first_unexplained'] && !$cross['unassigned_unexplained'];
        }
        return ['ok'=>$ok,'open'=>count($inventory),'eligible'=>count($eligible),'forecasted'=>count($forecasts),
            'baseline'=>$baseline,'missing_forecast'=>$gap,'pending'=>count($pending),
            'covered_pending'=>count(array_intersect_key($pending,$shown)),
            'active'=>$active,'deferred'=>$meta['deferred_total'],'excluded'=>count($excluded),
            'assigned_pending'=>$assigned,'owner_missing'=>$ownerMissing,
            'missing'=>$missing,'duplicates'=>$duplicates,'pages'=>$meta['ideas_pages']]+$cross+$focus;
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
