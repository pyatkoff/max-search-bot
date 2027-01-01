<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/Manager3IdeaObligations.php';
require_once __DIR__.'/Manager3IdeaSignals.php';
require_once __DIR__.'/Manager3IdeaReminders.php';
require_once __DIR__.'/Manager3IdeaOrder.php';
require_once __DIR__.'/Manager3SalesChecks.php';
require_once __DIR__.'/Manager3SalesCoverage.php';
require_once __DIR__.'/Manager3ForecastCalibration.php';

/** A concurrent edit is transient. It must not revoke the current chat's session. */
final class Manager3IdeaChanged extends RuntimeException {}

/** Read-time projection only. Neither generating nor accepting a draft resolves a turn. */
final class Manager3IdeaFeed
{
    public const EXPLANATIONS = ['active','backlog','deferred','restricted','settled','declined','waiting_customer',
        'no_action','unassigned','stale_promise','manual','no_message','no_contact','closed_stage','recent_offer','quiet','unavailable',
        'booking_record','no_clock','no_receipt','pending_send'];
    private const BATCH = 200;
    private const SOON = 15 * 60;
    private const WAIT_RISK = 5 * 60;
    private const PROTECTED_WAIT = 15 * 60;
    private const DAY = 86400;

    /** Never synthesize a receipt from an imported wall time. Leave a full
     * extra calendar day for mixed historical time zones around the week. */
    public static function oldCalendarDay(?string $date, int $now): bool
    {
        $day=Manager3IdeaObligations::calendarDay($date);
        return $day!==null && $day<(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))
            ->modify('-8 days')->format('Y-m-d');
    }

    /** Keep one action and a private, deterministic sort key, never a cumulative customer score. */
    public static function rank(array $row, array $work, ?array $input, int $now, ?int $valueRub=null, bool $baseline=false,
        bool $confirmedRequest=false, ?int $departureDays=null, bool $offerDateChanged=false): ?array
    {
        $assigned = $row['manager_id'] !== null;
        $pending = $work['needed'] && !$work['restricted'];
        $task = $work['task_id'] !== null;
        if (!$pending && !$task) return null;
        $due = $work['due'];
        $at = $due === null ? null : strtotime($due.' UTC');
        if ($at === false || ($at !== null && gmdate('Y-m-d H:i:s', $at) !== $due)) {
            throw new UnexpectedValueException('invalid_task_clock');
        }
        $since = $pending ? $work['since'] : null;
        // An old promise stays open in the task system. It cannot manufacture a
        // new reason to contact someone, or change the deadline of a new turn.
        if ($work['promise'] && $at !== null && $at <= $now - Manager3IdeaObligations::PROMISE_AGE) {
            if (!$pending) return null;
            // A still-open wait from the same historical turn is not fresh
            // demand. Only suppress it when the actual last input proves this.
            if (isset($input['input_at']) && $input['input_at'] <= $at) {
                if ($since === null || $since <= $at) return null;
                // A new explicit handoff can start after the last text.
                // Keep that work without reusing the historical question.
                $input = null;
                if ($valueRub!==null) {
                    require_once __DIR__.'/Manager3IdeaValue.php';
                    $valueRub=Manager3IdeaValue::general()['value_rub'];
                    $baseline=true;
                }
            }
            if (isset($input['input_at']) && $since !== null && $since <= $at) $since = $input['input_at'];
            $task = false;
            $at = $due = null;
            $work['promise'] = false;
        }
        // The first unresolved message measures service delay. The last real turn
        // determines whether there is still a live sales opportunity.
        $evidence=$input['evidence'] ?? null;
        $latest=$input['input_at'] ?? $evidence['at'] ?? null;
        $interest=isset($input['idea_preview']) || ($since!==null && $latest!==null && $since>$latest)
            || ($latest!==null && $latest!==($evidence['at'] ?? null))
            ? null : ($evidence['interest'] ?? null);
        // A verified handoff can start just after the final numeric answer.
        // Its questionnaire changes only the priority of that same pending turn.
        $requestId=$input['input_id'] ?? $input['form_dispatch']['id'] ?? null;
        $bound=$pending && $requestId!==null && isset($input['input_at']) && $requestId===($evidence['id'] ?? null)
            && $latest===($evidence['at'] ?? null) && $latest<=$now && $latest>$now-3*self::DAY;
        // A later tail with a bound input ID is a verified handoff acknowledgement.
        // An unrelated new wait, preview or form-only dispatch cannot revive a question.
        $bookingQuestion=$bound && isset($input['input_id']) && $latest>$now-self::DAY && !isset($input['idea_preview'])
            && !empty($evidence['booking_question']) && ($evidence['interest'] ?? null)==='offer'
            && ($interest==='offer' || ($row['latest_message_id'] ?? 0)>$requestId);
        if ($bookingQuestion) $interest='offer';
        if ($confirmedRequest && $bound
            && ($evidence['interest'] ?? null)===null && !isset($input['idea_preview'])
            && ($input['next_action'] ?? null)!=='no_contact') $interest='request';
        $olderQuestion = $since !== null && $since < ($input['input_at'] ?? 0);
        $acknowledgement = !$olderQuestion && ($interest==='courtesy' || !empty($input['courtesy']));
        if ($latest!==null && $latest<=$now && $since!==null && $latest-$since>=self::DAY) $since=$latest;
        $activity=max($since ?? 0,$latest ?? 0);
        $age=$activity>0 && $activity<=$now ? $now-$activity : 0;
        $undated=$activity===0 || $activity>$now;
        $legacyOld=$undated && self::oldCalendarDay($work['activity_day'] ?? $row['last_message_at'] ?? null,$now);
        $sol = $pending ? ($input['sol'] ?? null) : null;
        $code = $sol['reason_code'] ?? '';
        $action = $pending ? ($input['next_action'] ?? null) : null;
        $support = $pending && ($code === 'support' || ($input['support'] ?? false));
        $urgent = $support || $code === 'urgent' || ($sol['priority'] ?? '') === 'high';
        // A customer's named booking day is a priority hint, never a task,
        // departure date, receipt, draft or permission to contact them.
        $day=$input['booking_day'] ?? null;
        $decisionCurrent=$day===null || ($now<$day+self::DAY && isset($input['input_at'])
            && $input['input_at']<=$now && $action!=='no_contact');
        $photo=!empty($input['photo_decision']) && !$undated && $action!=='no_contact'
            && ($age<self::DAY || ($day!==null && $now>=$day));
        $booking = $pending && !$support && ($code === 'booking'
            || ($decisionCurrent && (!empty($input['ready_to_book']) || $photo)));
        // Use the shared full-series category only for ranking. It cannot confer
        // a draft, a new turn ID, financial evidence or a contact permission.
        $series=$pending ? ($work['series_reason']??null) : null;
        if ($series!==null) {
            $support=$series==='support';
            $booking=!$support&&$series==='booking';
            $urgent=$support;
        }
        $review = !$support && ($action === 'no_contact' || ($series!=='booking' && $acknowledgement));
        $dueNow = $at !== null && $at <= $now;
        $soon = !$dueNow && $at !== null && $at <= $now + self::SOON;
        // A later commitment never hides a new question. A thank-you cannot complete it.
        // Historical housekeeping cannot fill the whole page ahead of a live request.
        $backlog = $dueNow && $at < $now - Manager3IdeaObligations::ACTIVE_OVERDUE;
        $quiet=$pending && !$support && !$booking && !$urgent
            && (in_array($interest,['decline','pause'],true) || $acknowledgement);
        $expired=isset($evidence['end']) && $evidence['end']<=$now && $activity===$evidence['at']
            && !isset($input['idea_preview']);
        $stale=$pending && ($legacyOld || $age>=7*self::DAY
            || (!$support && !$booking && !$urgent && (($age>=3*self::DAY && empty($work['open_question']))
                || $expired || ($age>=self::DAY && in_array($interest,['price','ping'],true)))));
        $currentTask=$task && $at!==null && $at>$now-7*self::DAY && $at<=$now+self::DAY;
        if (($quiet || $stale || !$pending) && !$currentTask) {
            // Still part of the complete paged inventory. Never promote this
            // group via an old Ghost, a prior buying signal or a reserved slot.
            return ['idea'=>['action'=>'review','reason'=>'review','ghost'=>false,'backlog'=>true],
                'idea_next'=>'review','turn'=>null,'due'=>null,'task_id'=>$work['task_id'],
                'sort'=>[20,-max($activity,$at ?? 0),(int)$row['id']]];
        }
        if ($quiet || $stale) {
            $review=true;
            $since=null;
        }
        $useTask = $task && (!$pending || $review || (!$booking && !$support
            && (($dueNow && !$backlog) || ($soon && !$urgent))));
        $ghost = $pending && !$review && $assigned && ($input['ghost_ready'] ?? false);
        $turn = $pending ? ($input['input_id'] ?? null) : null;
        $first = !empty($row['first_reply']) && ($turn !== null || !$assigned);
        // Only the requested departure counts. A quoted date, approximate
        // target, open-ended month or old trip cannot create a deadline.
        $trip=$evidence['trip'] ?? [];
        $week=$bound && $interest==='request' && !$review && !$useTask && !$urgent && !$booking
            && $departureDays!==null && $departureDays>=0 && $departureDays<=7
            && ($confirmedRequest || (isset($trip['from'],$trip['until']) && empty($trip['unresolved'])
                && $trip['until']-$trip['from']<=14*self::DAY
                && $trip['from']>=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))
                    ->setTime(0,0)->getTimestamp()));
        $imminent=$week && $departureDays<=3;
        if ($imminent) {
            $urgent=true;
            $ghost=false;
        }
        if ($useTask) {
            $band = match (true) { $backlog => 10, $dueNow => 2, $soon => 4, $at === null => 10, default => 13 };
            $why = match (true) {
                $work['restricted'] => 'restricted',
                $dueNow => $at < $now ? 'overdue' : 'due',
                $soon => 'soon',
                $at !== null => 'planned',
                default => 'review',
            };
            $next = 'task';
            $what = $work['promise'] ? 'promise' : 'task';
        } elseif ($review) {
            // A model's no_contact is a suggestion for review, not a verified prohibition.
            [$band, $next, $what, $why] = [14, 'review', 'review', 'review'];
        } else {
            $band = match (true) {
                $support => 0,
                $undated => 9,
                $booking => 1, $urgent => 3,
                in_array($interest,['request','offer'],true) => 5,
                // Yesterday's generic fragment should not displace a delivered
                // selection. Keep the question in the active, pageable list.
                $age >= self::DAY => 9,
                $since !== null && $since <= $now - self::WAIT_RISK => 5, default => 6,
            };
            $why = match (true) {
                $booking => 'booking',
                $urgent => 'urgent',
                $first => 'new_request',
                !$assigned => 'unassigned',
                $since !== null => 'waiting',
                default => 'incoming',
            };
            $next = $assigned ? 'reply' : 'assign';
            $what = match (true) {
                !$assigned => 'assign',
                $booking => 'check_booking',
                $imminent || ($confirmedRequest && $bound && $interest==='request' && $turn===null) => 'prepare_selection',
                $ghost && in_array($action, ['clarify','check_offer','prepare_selection'], true) => $action,
                $turn === null => 'review',
                !$urgent && in_array($interest,['price','offer'],true) => 'check_offer',
                !$urgent && $interest==='request' && !$review => 'prepare_selection',
                default => 'reply',
            };
        }
        $idea = ['action'=>$what, 'reason'=>$why, 'ghost'=>$ghost];
        if ($imminent) $idea['departure_soon']=true;
        if ($at !== null) $idea['at'] = gmdate('Y-m-d\TH:i:s\Z', $at);
        if ($since !== null) $idea['since'] = gmdate('Y-m-d\TH:i:s\Z', $since);

        // Commercial work uses expected commission ahead of elapsed minutes.
        // Protect a genuinely unanswered question, never a month-old transcript.
        $commercial = $imminent || in_array($band,[1,5,6,9],true);
        if ($commercial && $valueRub !== null) $idea[$baseline ? 'baseline' : 'profit'] = true;
        // The service clock is displayed independently from sales priority.
        $waiting = $pending && !$undated && $since !== null && $age<self::DAY && !$acknowledgement;
        $waitIntervals = $waiting ? intdiv(max(0,$now-$since),self::PROTECTED_WAIT) : 0;
        if ($waitIntervals > 0) $idea['long_wait'] = true;
        // A missing price must never outrank every measured sale. For an
        // established wait use at most the general dialogue prior.
        $sortValue=$valueRub;
        if ($commercial && $waitIntervals>0 && $valueRub===null) {
            require_once __DIR__.'/Manager3IdeaValue.php';
            $sortValue=Manager3IdeaValue::general()['value_rub'];
        }
        // The forecast already discounts older requests. A clock boundary must
        // not bury a concrete recalculation beneath every recent fragment.
        // A current request for a different departure competes on expected
        // commission with checkout checks. It is not a booking instruction.
        $recalculate=$offerDateChanged && $bound && $interest==='request' && $latest>$now-self::DAY
            && $since!==null && $latest>=$since && isset($input['input_id']) && !isset($input['idea_preview'])
            && (int)($row['latest_message_id'] ?? 0)===$requestId && !$review && !$week
            && in_array($row['lead_outcome'] ?? null,[null,'open'],true)
            && !in_array($row['lead_stage_key'] ?? null,['won','lost','booking'],true);
        $priority=$week && !$imminent ? -2 : (int)($commercial && !$imminent && $age>=self::DAY && $band!==5);
        // A complete handoff can end with the bot's acknowledgement, without
        // a reply shortcut. Protect its first staffed response while the
        // customer is still waiting, without labelling the form a booking.
        $firstSelection=$confirmedRequest && $bound && $interest==='request' && !empty($row['first_reply'])
            && $waiting && $waitIntervals>0 && !$week && !isset($input['idea_preview'])
            && in_array($row['lead_outcome'] ?? null,[null,'open'],true)
            && !in_array($row['lead_stage_key'] ?? null,['won','lost','booking'],true);
        if ($band===5 && ($bookingQuestion || $recalculate || $firstSelection) && $valueRub>0) $priority=-1;
        // A button-only handoff is still real work with a protected wait.
        // A baseline score for a click alone cannot outrank concrete requests.
        if ($band===5 && !$assigned && !$confirmedRequest && !$urgent && !$booking
            && $interest===null && !$evidence && !$turn) $priority=1;
        $key = [$band, $priority,
            $commercial ? -($sortValue ?? 0) : 0,
            $useTask ? ($at ?? PHP_INT_MAX) : ($since ?? PHP_INT_MAX), $first ? 0 : 1,
            $backlog && !$useTask ? PHP_INT_MAX : ($at ?? PHP_INT_MAX), $work['promise'] ? 0 : 1,
            ($sol['priority'] ?? null) === 'low' ? 1 : 0,
            $ghost ? 0 : 1, (int)$row['id']];
        return ['idea'=>$idea, 'idea_next'=>$next, 'turn'=>$turn, 'due'=>$dueNow ? $due : null,
            'task_id'=>$work['task_id'], 'sort'=>$key];
    }

    // The profiler updates this marker in the transaction that publishes its
    // sources and forecasts. A page may span many independent, unlocked reads.
    private static function profileTick(PDO $pdo): ?string
    {
        try {
            $tick=$pdo->query("SELECT ticks FROM modeled_conversion_profiles_state WHERE project_key='anytour'")->fetchColumn();
            return $tick===false ? null : (string)$tick;
        } catch (PDOException $e) {
            // Before migration 066 there is no profile producer to race with.
            if ($e->getCode()==='42S02' || str_contains($e->getMessage(),'no such table: modeled_conversion_profiles_state')) return null;
            throw $e;
        }
    }

    /** @param Closure(bool):int $start Recheck the caller on retry and take a new cutoff. */
    public static function livePage(PDO $pdo,int $actor,string $role,int $page,Closure $start,
        ?int &$now,?array &$pagination,?string $feed=null): array
    {
        $before=self::profileTick($pdo);
        for ($attempt=0;$attempt<2;++$attempt) {
            $asOf=$start($attempt>0);
            require_once __DIR__.'/Manager3IdeaIndex.php';
            $ids=Manager3IdeaIndex::liveIds($pdo,$actor,$role,$asOf);
            $cards=self::page($pdo,$actor,$role,gmdate('Y-m-d H:i:s',$asOf),$page,$meta,null,$ids,$feed);
            $after=self::profileTick($pdo);
            if ($after===$before) {
                $now=$asOf;
                $pagination=$meta;
                return $cards;
            }
            // A new profile can be newer than the cutoff or replace the
            // source between reads, producing a spurious general forecast.
            // Discard the whole order, including candidates outside the page.
            $before=$after;
        }
        throw new Manager3IdeaChanged();
    }

    /** The first page keeps bounded candidates. Deeper pages retain sort keys
     * only, then read the selected rows again with the same access checks. */
    public static function page(PDO $pdo, int $actor, string $role, string $cutoff,
        int $page=1, ?array &$pagination=null, ?Closure $audit=null, ?array $liveIds=null, ?string $feed=null): array
    {
        if ($audit && (PHP_SAPI!=='cli' || $role!=='admin' || $page!==1)) throw new LogicException('invalid_audit');
        $now = strtotime($cutoff.' UTC');
        $watch=$feed===null ? [] : Manager3SelfSearch::rows($pdo,$actor,$role,$now);
        $order = new Manager3IdeaOrder($page,$feed,$watch);
        $cache = [];
        $cursor = 0;
        $calibration = Manager3ForecastCalibration::current($pdo,$now);
        if ($audit) $liveIds=null; // Independent whole-inventory reference.
        $offset=0;
        do {
            $ids=$liveIds===null ? [] : array_slice($liveIds,$offset,self::BATCH);
            if ($liveIds!==null && !$ids) break;
            $rows = self::candidates($pdo, $actor, $role, $cursor,$ids);
            if ($ids && count($rows)!==count($ids)) throw new Manager3IdeaChanged();
            $offset+=self::BATCH;
            if (!$rows) break;
            $cursor = (int)end($rows)['id'];
            $allowed = ManagerConversationAccessPolicy::visibleRows($actor, $rows);
            if ($role === 'admin' && count($allowed) !== count($rows)) throw new RuntimeException('access_changed');
            $entries = self::ranked($pdo,$actor,$role,$allowed,$now,$calibration,$audit);
            $order->add($entries);
            if ($page===1) $cache = array_intersect_key($cache + array_column($entries,null,'id'),$order->keep());
        } while (count($rows) === self::BATCH);

        $keys = $order->window($pagination,session_id());
        if ($page!==1 && $keys) {
            $rows=self::candidates($pdo,$actor,$role,0,array_keys($keys));
            $allowed=ManagerConversationAccessPolicy::visibleRows($actor,$rows);
            if (count($allowed)!==count($keys)) throw new Manager3IdeaChanged();
            $cache=array_column(self::ranked($pdo,$actor,$role,$allowed,$now,$calibration),null,'id');
        }
        $selected=[];
        foreach ($keys as $id=>$sort) {
            $row=$cache[$id] ?? null;
            if (!$row) throw new Manager3IdeaChanged();
            if ($page!==1) {
                $until=$row['deferral']['defer_until'] ?? 0;
                $key=$feed==='urgent' ? ($row['urgent_sort']??$row['sort']) : $row['sort'];
                if (($until ? [$until,$id] : $key)!==$sort) throw new Manager3IdeaChanged();
            }
            $selected[]=$row;
        }
        if ($feed!==null && $feed!=='audit') {
            // Held only inside the snapshot, for fresh authorization after the unlocked wait.
            $pagination['watch_rows']=$watch;
        }
        return self::details($pdo,$selected);
    }

    private static function details(PDO $pdo, array $best): array
    {
        if (!$best) return [];
        // Never load working names, previews or portraits for the rest of the queue.
        $ids = array_column($best, 'id');
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT c.id, COALESCE(cn.working_name,cu.display_name) AS display_name,
                cc.external_user_id, m.id AS message_id,m.created_at,m.direction,m.sender_type,
                SUBSTR(m.text,1,240) AS text,SUBSTR(m.metadata_json,1,4097) AS metadata_json
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id
            LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            LEFT JOIN manager_customer_names cn ON cn.customer_id=c.customer_id
            LEFT JOIN messages m ON m.id=(SELECT x.id FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1)
            WHERE c.id IN ($marks)");
        $q->execute($ids);
        $details = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        foreach ($best as &$row) {
            $detail = $details[$row['id']] ?? null;
            if (!$detail || $detail['message_id'] !== $row['latest_message_id']) throw new Manager3IdeaChanged();
            $row += $detail;
        }
        return $best;
    }

    /** Same candidate scope for the feed and its independent private inventory check. */
    public static function managerPredicate(int $manager,array &$params): string
    {
        $params[]=$manager;
        return '(c.manager_id IS NULL OR c.manager_id=?) AND '
            .RegionalRoutingScopeService::candidatePredicate($manager,'c',$params);
    }

    private static function candidates(PDO $pdo, int $actor, string $role, int $cursor, array $ids=[]): array
    {
        $where = Manager3ReadAccess::openPredicate($pdo);
        $params = [$cursor];
        if ($role === 'manager') $where.=' AND '.self::managerPredicate($actor,$params);
        if ($ids) {
            $where .= ' AND c.id IN ('.implode(',', array_fill(0, count($ids), '?')).')';
            array_push($params, ...$ids);
        }
        $q = $pdo->prepare("SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                c.customer_channel_id,c.started_at,c.last_message_at,c.lead_stage_key,c.lead_outcome,
                NOT EXISTS (SELECT 1 FROM messages mr WHERE mr.conversation_id=c.id
                    AND mr.direction='outbound' AND mr.sender_type='manager') AS first_reply,
                (SELECT x.id FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1) AS latest_message_id
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id
            WHERE c.id>? AND $where ORDER BY c.id LIMIT ".self::BATCH);
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A send can fail without leaving a manager message. Only inspect
     * admitted rows. Never infer non-delivery or a right to retry from a timeout. */
    private static function deliveryChecks(PDO $pdo,int $actor,array $rows,array $work,int $now): array
    {
        $page=[];
        foreach ($rows as $row) {
            $id=$row['id'];
            if ($row['status']!=='manager' || !isset($work[$id])
                || (!$row['first_reply'] && ($work[$id]['last_human'] ?? 0)!==(int)$row['latest_message_id'])
                || isset($work[$id]['task_id']) || ($work[$id]['restricted'] && empty($work[$id]['suspended']))
                || !in_array($row['channel'],['max','telegram'],true)
                || !in_array($row['lead_outcome'],[null,'open'],true)
                || in_array($row['lead_stage_key'],['won','lost','booking'],true)) continue;
            $page[$id]=$row;
        }
        if (!$page || $pdo!==ConversationDb::connection() || Manager3ReadAccess::role($actor)!=='admin') return [];
        $marks=implode(',',array_fill(0,count($page),'?'));
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $human=ManagerReplyQueueService::humanSql('h',$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
            .' AND '.Manager3TurnSignals::notRestartSql('h');
        try {
            $query=$pdo->prepare("SELECT c.id,c.manager_id,c.customer_id,c.customer_channel_id,c.channel,
                    c.lead_outcome,c.lead_stage_key,m.id latest_message_id,f.id failure_id,f.actor_id,
                    CASE WHEN LENGTH(f.payload_json)<=8192 THEN f.payload_json END failure_json,
                    CASE WHEN LENGTH(m.metadata_json)<=8192 THEN m.metadata_json END tail_json,
                    (SELECT MAX(a.updated_at) FROM manager_send_attempts a
                        WHERE a.conversation_id=c.id AND a.state='confirmed') last_confirmation,
                    EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id
                        AND e.event_type='manager_message' AND e.id<f.id) previous_send
                FROM conversations c
                JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                    AND cc.project_key=c.project_key AND cc.channel=c.channel AND HEX(cc.external_chat_id)=HEX(c.external_chat_id)
                    AND cc.external_chat_id<>'' AND cc.external_user_id<>''
                JOIN conversation_events f ON f.id=(SELECT x.id FROM conversation_events x
                    WHERE x.conversation_id=c.id AND x.event_type='manager_message_failed' ORDER BY x.id DESC LIMIT 1)
                    AND f.actor_type='manager'
                JOIN messages m ON m.id=(SELECT t.id FROM messages t WHERE t.conversation_id=c.id ORDER BY t.id DESC LIMIT 1)
                    AND m.channel=c.channel
                WHERE c.id IN ($marks) AND $open AND NOT $owner
                    AND (EXISTS (SELECT 1 FROM messages h WHERE h.conversation_id=c.id AND $human)
                        OR EXISTS (SELECT 1 FROM conversation_events w WHERE w.conversation_id=c.id
                            AND w.event_type='waiting_manager' AND w.actor_type='customer' AND w.id<f.id))
                    AND NOT EXISTS (SELECT 1 FROM conversation_events e WHERE e.conversation_id=c.id
                        AND (e.event_type='tour_booking_record' OR
                            (e.id>f.id AND e.event_type IN ('manager_message','bot_started','waiting_manager','manager_taken','manager_reassigned',
                                'manager_released','ai_resumed','conversation_closed','conversation_reopened'))))
                    AND NOT EXISTS (SELECT 1 FROM manager_send_attempts a WHERE a.conversation_id=c.id
                        AND (a.state IS NULL OR a.state NOT IN ('cancelled','rejected','confirmed')
                            OR (a.state='confirmed' AND a.updated_at IS NULL)))");
            $query->execute(array_keys($page));
            $result=$query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            // A legacy database without this ledger cannot authorize even a delivery flag.
            if (($error->getCode()==='42S02' && str_contains($error->getMessage(),'manager_send_attempts'))
                || str_contains($error->getMessage(),'no such table: manager_send_attempts')) return [];
            throw $error;
        }
        $checks=[];
        foreach ($result as $r) {
            $id=$r['id'];
            foreach (['manager_id','customer_id','customer_channel_id','channel','lead_outcome','lead_stage_key','latest_message_id'] as $key) {
                if ($r[$key]!==$page[$id][$key]) continue 2;
            }
            $meta=json_decode($r['failure_json'] ?? '',true,16);
            $tail=ConversationRecordClock::read($r['tail_json']);
            $at=ConversationRecordClock::read($r['failure_json']);
            if ($tail===null || $at===null || $at<=$tail || $at>$now || $at<$now-Manager3IdeaValue::ACTIVITY_WINDOW
                || (string)$r['actor_id']!==(string)$r['manager_id'] || ($meta['project_key'] ?? null)!=='anytour'
                || ($meta['channel'] ?? null)!==$r['channel']
                || !in_array($meta['category'] ?? null,['unknown','blocked','suspended','unavailable','temporary',
                    'provider_rejected','connection_unavailable'],true)
                || !empty($meta['suppressed_retry'])) continue;
            // Confirmations use UTC in ManagerSendAttemptService. A successful
            // earlier turn can coexist with a failure only after another input.
            if ($page[$id]['first_reply'] && ($r['previous_send'] || $r['last_confirmation']!==null)) continue;
            if ($r['last_confirmation']!==null) {
                $confirmed=strtotime($r['last_confirmation'].' UTC');
                if (!$confirmed || gmdate('Y-m-d H:i:s',$confirmed)!==$r['last_confirmation'] || $confirmed>=$tail) continue;
            }
            $checks[$id]=['id'=>(int)$r['failure_id'],'at'=>$at];
        }
        return $checks;
    }

    /** Prioritise a closing window for reviewing an existing delivery.
     * Never infer a customer deadline, repricing or contact permission from
     * an offer. A cheaper alternative on the wrong route cannot qualify. */
    private static function shortOfferWindow(array $forecast,?array $package,int $now): bool
    {
        if (empty($forecast['priced']) || !in_array($forecast['days'] ?? null,[1,2,3],true)
            || !empty($forecast['offer_window_conflict']) || !in_array($forecast['fit'] ?? null,['match','partial'],true)
            || !empty($forecast['historical_fit']) || !empty($forecast['offer_date_changed'])
            || !empty($package['estimate_only'])) return false;
        return Manager3IdeaReminders::closeDepartures($package['options']??[],$now);
    }

    /** A task, a recorded handoff and a private offer do not override a
     * verified restriction. Keep this boundary identical in the index and UI. */
    private static function commercial(array $row,array $work,array $input,bool $settled): bool
    {
        return !$settled && !$work['restricted'] && empty($input['support'])
            && ($input['sol']['reason_code']??'')!=='support' && ($work['series_reason']??'')!=='support'
            && in_array($row['lead_outcome'],[null,'open'],true)
            && !in_array($row['lead_stage_key'],['won','lost'],true);
    }

    /** Identical four-part key for every sale, regardless of who opens
     * the feed. A wait, a draft or a task never supplies commercial evidence. */
    private static function salesKey(int $id,?array $pending,?array $sale,array $input,array $forecast,
        int $value,?array $package,int $now,?array $check): ?array
    {
        $kind=$sale['idea']['sales_check']??null;
        $proof=$input['evidence']??[];
        $at=$proof['at']??$input['input_at']??0;
        if ($sale) {
            $decision=$kind==='decision';
            $unresolved=$kind==='checkout' && !empty($check['unresolved']);
            if ($unresolved) $at=$check['at'];
            $imminent=isset($sale['idea']['offer_at']) && self::shortOfferWindow($forecast,$package,$now);
            $priority=match(true) {
                $decision=>1,
                $unresolved=>!empty($check['recent_decision']) ? 7 : 8,
                !empty($check['follow_up']) && $kind==='checkout'=>2,
                // A verified choice followed by deposit terms is stronger
                // than a generic purchase question. A price floor without a
                // substitute remains a review, even before a close departure.
                $kind==='terms' && !empty($check['selected'])=>3,
                $kind==='checkout'=>4,
                $kind==='first_check' || ($kind==='changes' && !empty($check['floor']))=>8,
                $imminent, $kind!==null=>5,
                default=>8,
            };
        } else {
            if (!in_array($pending['idea_next']??null,['reply','assign'],true)) return null;
            $decision=$pending['idea']['reason']==='booking';
            $interest=$proof['interest']??null;
            // Pure navigation, acknowledgements and button-only handoffs
            // remain visible in replies without becoming buying intent.
            $concrete=!empty($forecast['confirmed_request']) || !empty($forecast['priced'])
                || !empty($forecast['budgeted']) || isset($forecast['deadline_days'])
                || in_array($interest,['request','offer','booking','price'],true)
                || (isset($proof['trip']['destination']) && !empty($forecast['contextual']) && empty($forecast['refinement']))
                || ($forecast['source']!=='baseline' && isset($input['input_id']));
            if (!$decision && (!$concrete || in_array($interest,['decline','pause','ping','courtesy'],true))) return null;
            $purchase=!empty($proof['booking_question']) && $interest==='offer' && !isset($input['idea_preview'])
                && $at>$now-self::DAY && $at<=$now && ($input['input_id']??null)===($proof['id']??0);
            $priority=$decision ? 1 : ($purchase?4:5);
        }
        // The calibrated forecast leads every sale. Only an exact ruble
        // tie uses the stage, then the customer evidence and dialogue ID.
        return [-$value,$priority,-$at,$id];
    }

    /** The caller admits the administrator separately. Never manufacture a reason for a hidden row. */
    public static function explain(PDO $pdo,int $actor,array $ids,int $now): array
    {
        if (!$ids) return [];
        if ($pdo!==ConversationDb::connection() || $pdo->inTransaction() || $now<1 || count($ids)>self::BATCH
            || ProjectConfig::projectId()!=='anytour' || Manager3ReadAccess::role($actor)!=='manager') throw new Manager3IdeaChanged();
        $rows=self::candidates($pdo,$actor,'manager',0,$ids);
        $visible=ManagerConversationAccessPolicy::visibleRows($actor,$rows);
        $reasons=[];
        self::ranked($pdo,$actor,'manager',$visible,$now,Manager3ForecastCalibration::current($pdo,$now),reasons:$reasons);
        if (Manager3ReadAccess::role($actor)!=='manager') throw new Manager3IdeaChanged();
        return $reasons;
    }

    private static function ranked(PDO $pdo, int $actor, string $role, array $rows, int $now, array $calibration,
        ?Closure $audit=null,bool $pair=false,?array &$reasons=null): array
    {
        if (!$rows) return [];
        $work = Manager3IdeaObligations::read($pdo, $actor, $role, $rows, $now);
        $inputs = Manager3IdeaSignals::actionable($pdo,$actor,$rows,$role,$work,$now);
        require_once __DIR__.'/Manager3IdeaValue.php';
        $packages=[];
        $reminders=Manager3IdeaReminders::forFeed($pdo,$actor,$role,$rows,$work,$now,$packages,$deliveries);
        $sales=Manager3SalesChecks::read($pdo,$rows,$work,$now,$reasons,$deliveries,$inputs);
        // The worker and inventory audit price the entire population. Interactive
        // reads reprice every possible action, including those outside page one.
        $candidates=$audit || $reasons!==null ? $rows : array_filter($rows,static fn(array $r)=>
            isset($sales[$r['id']]) || isset($deliveries[$r['id']]) ||
            !empty($work[$r['id']]['needed']) || isset($work[$r['id']]['task_id']) || isset($reminders[$r['id']])
            || !empty($packages[$r['id']]['potential']));
        // A private draft can withhold an action for its owner. It is not
        // a customer fact. Real opt-outs and service incidents remain blocked.
        $facts=$inputs;
        foreach ($facts as $id=>$input) unset($facts[$id]['next_action'],$facts[$id]['ghost_ready']);
        $unsupported=$gaps=$audit ? [] : null;
        $values = Manager3IdeaValue::forecasts($pdo,$candidates,$facts,$now,$settled,$packages,$gaps,$pair,$unsupported,$sales);
        if ($pair && $audit) {
            $audit($rows,$work,$inputs,$values,$settled);
            return [];
        }
        $checks=$role==='admin' ? self::deliveryChecks($pdo,$actor,$rows,$work,$now) : [];
        $ranked = $afterHold = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if (!isset($work[$id])) throw new Manager3IdeaChanged();
            $forecast = $values[$id] ?? null;
            $value = $forecast ? Manager3ForecastCalibration::value($forecast,$calibration) : null;
            $w=$work[$id];
            $input=$inputs[$id] ?? [];
            // Until day seven keep the real turn, its original service clock
            // and its ordinary sales key. Afterwards only a dated review can remain.
            if (isset($sales[$id]['question_since'])) {
                $links=$sales[$id]['kind']==='links';
                if (!$forecast || isset($settled[$id]) || ($forecast['days']??0)<0 || (!$links
                    && (!empty($forecast['offer_window_conflict']) || !empty($forecast['offer_date_changed'])
                        || ($forecast['fit']??null)==='mismatch'))) {
                    unset($sales[$id]);
                } elseif ($sales[$id]['at']>$now-7*self::DAY) {
                    $w['open_question']=true;
                    // A request for links has no standalone purchase category.
                    // Keep the private sales key without replacing a live reply.
                    if (!$links) unset($sales[$id]);
                }
            }
            $priceArgs=[$now,$value,($forecast['source'] ?? null)==='baseline',!empty($forecast['confirmed_request']),
                $forecast['deadline_days'] ?? null,!empty($forecast['offer_date_changed'])];
            $entry=self::rank($row,$w,$input,...$priceArgs);
            $pending=$entry;
            if ($w['task_id']!==null) {
                // A personal task can own the next step, but cannot supply a
                // booking signal or priority to an otherwise unchanged sale.
                $pending=$w['needed'] ? self::rank($row,array_replace($w,['task_id'=>null,'due'=>null,'promise'=>false]),$input,...$priceArgs) : null;
            }
            // A private hold on answering a thank-you still permits the
            // internal check of a separately verified, dated booking decision.
            $acknowledged=!empty($sales[$id]['acknowledged']);
            $commercial=$forecast && self::commercial($row,$w,$input,isset($settled[$id]))
                && (($input['next_action']??'')!=='no_contact' || $acknowledged);
            $delivery=$deliveries[$id]??null;
            $kind=$delivery['idea']['sales_check']??null;
            if ($kind!==null && ($forecast['sales_check']??null)!==$kind) $delivery=null;
            if ($commercial && !$delivery && !empty($packages[$id]['potential'])) {
                $delivery=Manager3IdeaReminders::potential($row,array_replace($w,['task_id'=>null]),$forecast,$packages[$id],false,$now);
            }
            $sale=$delivery;
            if ($commercial && isset($sales[$id]) && (!$sale || isset($sale['idea']['offer_at']) || $sales[$id]['kind']==='decision')) {
                $sale=Manager3SalesChecks::card($sales[$id],$id,$value);
            }
            $reminder=$reminders[$id]??null;
            if (isset($reminder['idea']['sales_check']) && !$delivery) $reminder=null;
            if (isset($reminder['idea']['offer_at']) && (!$forecast || isset($settled[$id]))) $reminder=null;
            $entry??=$reminder;
            if ($commercial && $sale && (!$entry || !empty($entry['idea']['backlog']) || isset($entry['idea']['offer_at'])
                || ($w['task_id']===null && ($sales[$id]['kind']??null)==='decision'))) {
                // Check the existing personal hold on the exact pending turn
                // before replacing it with a non-contactable booking review.
                if (!empty($sales[$id]['follow_up']) && !$acknowledged && ($entry['idea_next']??null)==='reply') {
                    $afterHold[count($ranked)]=$sale;
                } else $entry=$sale;
            }
            if (isset($checks[$id]) && ($entry===null || !empty($entry['idea']['backlog']))) {
                $entry ??= ['idea'=>['action'=>'review','reason'=>'review','ghost'=>false,'backlog'=>true],
                    'idea_next'=>'review','turn'=>null,'due'=>null,'task_id'=>null];
                $entry['delivery_check']=true;
                $entry['delivery_event']=$checks[$id]['id'];
                $entry['sort']=[20,-$checks[$id]['at'],(int)$id];
            }
            if ($entry !== null) {
                if (!empty($entry['idea']['backlog'])) {
                    if ($w['needed'] && !$w['restricted']) $entry['idea']['unanswered']=true;
                } else {
                    $key=$commercial ? self::salesKey($id,$pending,$sale,$input,$forecast,$value,$packages[$id]??null,$now,$sales[$id]??null) : null;
                    $reply=!($commercial && $acknowledged) && in_array($pending['idea_next']??null,['reply','assign'],true);
                    $urgent=$reply && (!$key || !empty($sales[$id]['follow_up']) || !empty($row['first_reply']) || $pending['sort'][0]<=3
                        || ($w['since']!==null && $w['since']<=$now-self::WAIT_RISK));
                    $entry['idea_lane']=$key ? ($urgent?'both':'sale') : ($urgent?'urgent':'service');
                    // A standalone service key never participates in the sales comparison.
                    $dueSoon=in_array($entry['sort'][0],[2,4],true);
                    if ($urgent) $entry['urgent_sort']=[0,$pending['sort'][0]===0 ? 0 : ($dueSoon ? 1 : 2),
                        $dueSoon ? $w['due'] : ($w['since']??PHP_INT_MAX),(int)$id];
                    if ($key && !$reply && $row['manager_id']!==null && $entry['due']===null
                        && $entry['idea_next']==='review' && $entry['idea']['action']==='check_offer'
                        && !isset($input['idea_preview']) && ($why=Manager3IdeaReminders::reviewReason(
                            $row,$entry['idea'],$w,$forecast,$packages[$id]??null,$now))!==null) {
                        $entry['offer_review_reason']=$why;
                        if ($why!=='mismatch') {
                            // Private checks follow all actual replies in Urgent.
                            // Reuse the sale key within this group and in Sales.
                            $entry['idea_lane']='both';
                            $entry['urgent_sort']=[0,3,...$key];
                        }
                    }
                    $entry['sort']=$key ?? ($entry['urgent_sort'] ?? [1,...$entry['sort']]);
                }
                if (!empty($entry['idea']['baseline']) && !empty($forecast['contextual'])) $entry['idea']['contextual']=true;
                if ($entry['turn']===null && isset($inputs[$id]['idea_preview'])) {
                    $entry['idea_preview']=$inputs[$id]['idea_preview'];
                }
                $entry['urgent_signal'] = isset($work[$id]['series_reason'])
                    ? in_array($work[$id]['series_reason'],['support','booking'],true)
                    : Manager3IdeaSignals::blocksDeferral($inputs[$id]['sol'] ?? null);
                // Only a quiet review of our own delivered selection can be checked.
                // Never silence an unanswered turn, first contact, checkout or short departure.
                if ($role==='manager' && (int)$row['manager_id']===$actor && ($entry['idea_lane']??null)==='sale'
                    && $entry['idea']['action']==='check_offer' && !$w['needed'] && !$w['restricted']
                    && !$entry['urgent_signal'] && $w['task_id']===null && empty($w['new_handoff'])
                    && min($forecast['deadline_days']??PHP_INT_MAX,$forecast['days']??PHP_INT_MAX)>3
                    && (isset($entry['idea']['offer_at']) || in_array($entry['idea']['sales_check']??null,
                        ['changes','opportunity','date','origin','party'],true))) {
                    $entry['review_key']=[$entry['idea']['sales_check']??'offer',$entry['idea']['offer_at']??null,
                        $forecast['fit']??null,$w['evidence']['id']??null];
                }
                // A verified decision can replace a pending reply after its
                // private hold is checked. Describe the final action in that case.
                $planned=$afterHold[count($ranked)]??[];
                if ($forecast && $value!==null && ($plan=Manager3SalesCoverage::plan($planned+$entry,$forecast,$value,$now))) {
                    $entry['sales_plan']=$plan;
                }
                $ranked[] = $row + $entry;
            }
        }
        require_once __DIR__.'/Manager3InboxSnapshot.php';
        $entries = Manager3InboxSnapshot::withDeferrals($pdo, $actor, $role, $ranked, $now);
        foreach ($afterHold as $i=>$review) {
            if (!empty($entries[$i]['deferral']['defer_until'])) continue;
            unset($review['sort'],$entries[$i]['deferral']);
            $entries[$i]=array_replace($entries[$i],$review);
        }
        if ($reasons!==null) {
            foreach ($rows as $item) {
                $id=(int)$item['id'];
                $reasons[$id]=Manager3SalesChecks::reason($item,$work[$id],$inputs[$id]??[],isset($settled[$id]),$now,$reasons[$id]??null);
            }
            foreach ($entries as $entry) {
                $reasons[$entry['id']]=!empty($entry['deferral']['defer_until'])?'deferred':
                    (!empty($entry['idea']['backlog'])?'backlog':'active');
            }
        }
        if ($audit) $audit($rows,$work,$inputs,$values,$settled ?? [],$entries,$gaps,$unsupported,$calibration);
        return $entries;
    }

    /** Same whole-cohort scoring as the audit, with no viewer state in storage. */
    public static function indexBatch(PDO $pdo,int $actor,array $ids,int $now): array
    {
        if (PHP_SAPI!=='cli' || $pdo->inTransaction() || $pdo!==ConversationDb::connection()
            || ProjectConfig::projectId()!=='anytour' || Manager3ReadAccess::role($actor)!=='admin'
            || !$ids || count($ids)>self::BATCH) throw new LogicException('invalid_index_context');
        $rows=self::candidates($pdo,$actor,'admin',0,$ids);
        if (ManagerConversationAccessPolicy::visibleRows($actor,$rows)!==$rows) throw new Manager3IdeaChanged();
        $calibration=Manager3ForecastCalibration::current($pdo,$now);
        $out=[];
        $collect=static function($rows,$work,$signals,$values,$settled,$entries)use(&$out,$calibration,$now):void {
            $cards=array_column($entries,null,'id');
            foreach ($rows as $row) {
                $id=(int)$row['id'];
                $w=$work[$id];
                $signal=$signals[$id]??[];
                $commercial=isset($values[$id]) && self::commercial($row,$w,$signal,isset($settled[$id]));
                $card=$cards[$id]??null;
                $band=match($card['idea_lane']??null) {
                    'both','sale'=>$card['sort'][1],
                    'urgent','service'=>19,
                    default=>$card ? 20 : 255,
                };
                // A shared review is never a personal hold or permission to contact.
                // Reuse the sale plan. Also schedule independent attention signals
                // that fell outside Sales, without promoting them into that lane.
                $interest=$w['evidence']['interest']??null;
                $blocked=match(true) {
                    $w['restricted'],($signal['next_action']??null)==='no_contact'=>'restricted',
                    $interest==='decline'=>'declined',
                    $interest==='pause'=>'pause',
                    isset($settled[$id]),!in_array($row['lead_outcome'],[null,'open'],true),
                    in_array($row['lead_stage_key'],['won','lost'],true)=>'settled',
                    default=>null,
                };
                $plan=$card['sales_plan']??null;
                $reason=$blocked??$plan['reason']??match(true) {
                    !$commercial=>'service',
                    ($card['idea_lane']??null)==='urgent'=>'reply',
                    isset($card['delivery_check'])=>'delivery',
                    default=>Manager3SalesCoverage::attention($w,$signal,$values[$id],$card??[],$now)
                        ?: ($w['needed']?'unanswered':($card?'review':'quiet')),
                };
                $review=$blocked!==null ? null : ($plan['next_at']??Manager3SalesCoverage::next($now,
                    in_array($reason,['reply','delivery','service','booking','soon','handoff','quote'],true)));
                $out[$id]=[$band,$commercial ? Manager3ForecastCalibration::value($values[$id],$calibration) : null,$reason,$review];
            }
        };
        self::ranked($pdo,$actor,'admin',$rows,$now,$calibration,$collect);
        if (Manager3ReadAccess::role($actor)!=='admin') throw new Manager3IdeaChanged();
        return $out;
    }

    /** Re-evaluate the exact native scope supplied by the private reader.
     * Before and after use the same cutoff and inputs. No offer, amount,
     * evidence, profile identity or sort key may cross this boundary. */
    public static function forecastAudit(PDO $pdo,int $admin,array $ids,int $now,?array &$attention=null): array
    {
        if (!$ids || !array_is_list($ids) || count($ids)>50 || $now<1
            || $pdo!==ConversationDb::connection() || $pdo->inTransaction()
            || ProjectConfig::projectId()!=='anytour' || Manager3ReadAccess::role($admin)!=='admin'
            || array_filter($ids,static fn($id)=>!is_int($id) || $id<1)
            || count(array_unique($ids))!==count($ids)) throw new Manager3IdeaChanged();
        $rows=self::candidates($pdo,$admin,'admin',0,$ids);
        if (count($rows)!==count($ids) || ManagerConversationAccessPolicy::visibleRows($admin,$rows)!==$rows
            || array_diff(array_column($rows,'channel'),['max','telegram'])) throw new Manager3IdeaChanged();
        $out=[];
        $flags=[];
        $collect=static function($batch,$work,$inputs,$values,$settled,$entries,$gaps,$unsupported) use (&$out,&$flags,$now): void {
            $cards=array_column($entries,null,'id');
            foreach ($batch as $row) {
                $id=(int)$row['id'];
                if (!self::commercial($row,$work[$id],$inputs[$id]??[],isset($settled[$id]))) {
                    $sent=isset($settled[$id]) && ($unsupported[$id]??null)==='documents_sent';
                    $out[$id]=['before'=>$sent?($gaps[$id]??'other'):'excluded',
                        'after'=>$sent?'documents_sent':'excluded','priority'=>'excluded'];
                    continue;
                }
                $value=$values[$id]??null;
                if (!$value) throw new Manager3IdeaChanged();
                $card=$cards[$id]??null;
                $flags[$id]=Manager3SalesCoverage::attention($work[$id],$inputs[$id]??[],$value,$card??[],$now);
                $individual=$value['source']!=='baseline' || !empty($value['contextual']);
                $before=$gaps[$id]??($individual?'individual':'other');
                $after=match($value['refinement']??null) {
                    'legacy_exchange','exchange'=>'exchange',
                    'legacy_customer','customer'=>'customer',
                    'delivery','outbound'=>'outbound',
                    'inquiry'=>'inquiry','entry'=>'entry','attempt'=>'attempt','recency'=>'recency','procedure'=>'procedure',
                    'history'=>'history','contact'=>'contact','assigned'=>'assigned','stage'=>'stage','handoff'=>'handoff','request'=>'request',
                    default=>!$individual?($unsupported[$id]??'general'):($before==='individual'?'individual':'activity'),
                };
                $priority=match(true) {
                    !$card=>'quiet',
                    !empty($card['deferral']['defer_until'])=>'deferred',
                    !empty($card['idea']['backlog'])=>'backlog',
                    !in_array($card['idea_lane']??null,['sale','both'],true)=>
                        ($card['idea_lane']??null)==='urgent'?'urgent':'service',
                    default=>match($card['sort'][1]) {
                        1=>'decision',2,3,4=>'checkout',5=>'request',7,8=>'review',default=>'sale',
                    },
                };
                $out[$id]=compact('before','after','priority');
            }
        };
        self::ranked($pdo,$admin,'admin',$rows,$now,Manager3ForecastCalibration::current($pdo,$now),$collect);
        if (count($out)!==count($ids) || Manager3ReadAccess::role($admin)!=='admin'
            || self::candidates($pdo,$admin,'admin',0,$ids)!==$rows) throw new Manager3IdeaChanged();
        $attention=array_map(static fn($id)=>$flags[$id]??'',$ids);
        return $out;
    }

    /** Closed review only. Compare the exact ranking including calibrated
     * commission at the same instant, within the already selected intersection.
     * Do not disclose a number, a sort key or a second set of contacts. */
    public static function compareSales(PDO $pdo,int $admin,array $cards,int $asOf): array
    {
        if (!$cards) return [];
        if ($pdo!==ConversationDb::connection() || $pdo->inTransaction() || $asOf<1 || count($cards)>50
            || ProjectConfig::projectId()!=='anytour' || Manager3ReadAccess::role($admin)!=='admin') {
            throw new Manager3IdeaChanged();
        }
        $ids=array_column($cards,'id');
        if (count(array_unique($ids))!==count($cards)) throw new Manager3IdeaChanged();
        $rows=self::candidates($pdo,$admin,'admin',0,$ids);
        if (count($rows)!==count($ids) || ManagerConversationAccessPolicy::visibleRows($admin,$rows)!==$rows) {
            throw new Manager3IdeaChanged();
        }
        $current=array_column($rows,null,'id');
        $again=self::ranked($pdo,$admin,'admin',$rows,$asOf,Manager3ForecastCalibration::current($pdo,$asOf));
        $team=array_column($again,null,'id');
        $out=[];
        foreach ($cards as $card) {
            $id=$card['id'];
            $r=$team[$id]??null;
            $out[$id]=match(true) {
                !isset($current[$id]) || array_intersect_key($card,$current[$id])!==$current[$id]=>'changed',
                !in_array($r['idea_lane']??null,['sale','both'],true)=>'absent',
                !empty($r['deferral']['defer_until'])=>'deferred',
                $r['sort']===$card['sort']=>'same',
                default=>'different',
            };
        }
        if (Manager3ReadAccess::role($admin)!=='admin') throw new Manager3IdeaChanged();
        return $out;
    }

    /** Count assigned requests that survive the owner's actual ACL, task and
     * deferral projection. Both active and deferred cards are reachable. */
    public static function assignedCoverage(PDO $pdo,int $owner,array $ids,int $now): int
    {
        if (PHP_SAPI!=='cli' || $pdo!==ConversationDb::connection() || !$ids || count($ids)>self::BATCH) {
            throw new LogicException('invalid_owner_audit');
        }
        $role=Manager3ReadAccess::role($owner);
        if ($role===null) return 0;
        $rows=self::candidates($pdo,$owner,$role,0,$ids);
        $visible=ManagerConversationAccessPolicy::visibleRows($owner,$rows);
        $assigned=array_filter($visible,static fn($r)=>(int)$r['manager_id']===$owner);
        $ranked=self::ranked($pdo,$owner,$role,array_values($assigned),$now,Manager3ForecastCalibration::current($pdo,$now));
        if ($role!==Manager3ReadAccess::role($owner)) throw new Manager3IdeaChanged();
        return count(array_intersect($ids,array_column($ranked,'id')));
    }

    /** Private, current-dialogue review only. Use the same activity clocks
     * as the CLI inventory, including an old conversation with a new input.
     * The cursor advances over every inspected row, including non-offers. */
    public static function offerReviewPage(PDO $pdo,int $actor,int $after,int $limit,int $now,int $fence): array
    {
        if ($pdo!==ConversationDb::connection() || $pdo->inTransaction() || $after<0 || $fence<$after
            || $limit<1 || $limit>50 || ProjectConfig::projectId()!=='anytour'
            || Manager3ReadAccess::role($actor)!=='admin') throw new Manager3IdeaChanged();
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $open=Manager3ReadAccess::openPredicate($pdo);
        $owner=InternalOwnerDialogueScope::conversationSql('c');
        $human=ManagerReplyQueueService::humanSql('last_input',$mysql).' AND '.Manager3TurnSignals::notRestartSql('last_input');
        $clock=ConversationRecordClock::sql('s.metadata_json',$mysql);
        $tail=str_replace('s.metadata_json','tail.metadata_json',$clock);
        $start=$now-Manager3IdeaValue::ACTIVITY_WINDOW;
        $sql="SELECT c.id,cc.external_user_id FROM conversations c
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            LEFT JOIN messages s ON s.id=(SELECT last_input.id FROM messages last_input
                WHERE last_input.conversation_id=c.id AND $human ORDER BY last_input.id DESC LIMIT 1)
            LEFT JOIN messages tail ON tail.id=(SELECT x.id FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1)
            WHERE c.id>? AND c.id<=? AND $open AND NOT $owner AND c.channel IN ('max','telegram')
                AND (c.lead_outcome IS NULL OR c.lead_outcome='open')
                AND COALESCE(c.lead_stage_key,'new') NOT IN ('won','lost')
                AND (($clock) BETWEEN $start AND $now OR ($tail) BETWEEN $start AND $now)
            ORDER BY c.id LIMIT ".($limit+1);
        $q=$pdo->prepare($sql);
        $q->execute([$after,$fence]);
        $ids=$q->fetchAll(PDO::FETCH_KEY_PAIR);
        $more=count($ids)>$limit;
        if ($more) array_pop($ids);
        $rows=self::offerResults($pdo,$actor,$ids,$now);
        return ['rows'=>$rows,'more'=>$more,'after'=>$ids?(int)array_key_last($ids):$after];
    }

    private static function offerResults(PDO $pdo,int $actor,array $ids,int $now): array
    {
        if (!$ids) return [];
        $rows=self::candidates($pdo,$actor,'admin',0,array_keys($ids));
        if (count($rows)!==count($ids) || ManagerConversationAccessPolicy::visibleRows($actor,$rows)!==$rows)
            throw new Manager3IdeaChanged();
        $out=[];
        $collect=static function($batch,$work,$inputs,$values,$settled) use (&$out,$ids): void {
            foreach ($batch as $row) {
                $id=$row['id'];
                $v=$values[$id] ?? [];
                if (isset($settled[$id]) || !empty($work[$id]['restricted']) || !empty($inputs[$id]['support'])
                    || ($inputs[$id]['sol']['reason_code'] ?? '')==='support' || ($inputs[$id]['next_action'] ?? '')==='no_contact'
                    || !in_array($row['lead_outcome'],[null,'open'],true) || in_array($row['lead_stage_key'],['won','lost'],true)) continue;
                if (!$v || ($v['offer_status'] ?? '')==='unavailable') throw new Manager3IdeaChanged();
                $after=$v['offer_status'] ?? $v['fit'] ?? 'none';
                if (in_array($after,['unknown','none'],true)) continue;
                $prior=$v['sent_fit'] ?? 'none';
                $row['external_user_id']=$ids[$id];
                $row['offer_review']=['before'=>$v['before_fit'] ?? $after,'after'=>$after,
                    'prior_before'=>$v['before_sent_fit'] ?? $prior,'prior_after'=>$prior,
                    'reason'=>$v['offer_reason'] ?? 'compared','evidence'=>$v['offer_evidence'] ?? 'unknown'];
                $out[]=$row;
            }
        };
        self::ranked($pdo,$actor,'admin',$rows,$now,[],$collect,true);
        if (Manager3ReadAccess::role($actor)!=='admin') throw new Manager3IdeaChanged();
        return $out;
    }

    public static function stillOfferReview(PDO $pdo,array $cards,int $actor,int $now): bool
    {
        if ($pdo!==ConversationDb::connection() || $pdo->inTransaction() || count($cards)>50
            || ProjectConfig::projectId()!=='anytour' || Manager3ReadAccess::role($actor)!=='admin') return false;
        return self::offerResults($pdo,$actor,array_column($cards,'external_user_id','id'),$now)===$cards;
    }

    /** Recheck after the unlocked session wait, including same-second changes of turn or task owner. */
    public static function stillOpen(PDO $pdo, array $page, int $actor, string $role, string $cutoff): bool
    {
        if (!$page) return true;
        if (count($page) > self::BATCH) {
            foreach (array_chunk($page,self::BATCH) as $batch) {
                if (!self::stillOpen($pdo,$batch,$actor,$role,$cutoff)) return false;
            }
            return true;
        }
        $rows = self::candidates($pdo, $actor, $role, 0, array_column($page, 'id'));
        if (count($rows) !== count($page) || ManagerConversationAccessPolicy::visibleRows($actor, $rows) !== $rows) return false;
        $admitted = array_column($page, null, 'id');
        foreach ($rows as $row) {
            foreach (['customer_id','manager_id','source_id','channel','status','customer_channel_id'] as $field) {
                if ($row[$field] !== $admitted[$row['id']][$field]) return false;
            }
        }
        $ranked = self::ranked($pdo, $actor, $role, $rows, strtotime($cutoff.' UTC'),Manager3ForecastCalibration::current($pdo,strtotime($cutoff.' UTC')));
        $fresh = array_column(self::details($pdo, $ranked), null, 'id');
        foreach ($page as $row) {
            $now = $fresh[$row['id']] ?? null;
            if ($now && $row['external_user_id'] !== $now['external_user_id']) return false;
            if ($row !== $now) throw new Manager3IdeaChanged();
        }
        return true;
    }
}
