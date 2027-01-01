<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3IdeaBookings.php';
require_once __DIR__.'/Manager3IdeaFollowUps.php';
require_once __DIR__.'/Manager3IdeaOutreach.php';

/** Calendar suggestions for a human. No model calls, price claims, sends or new task records. */
final class Manager3IdeaReminders
{
    private const DAY = 86400;

    /** Reuse one verified delivery read per conversation. A task or calendar
     * can change the owner's action, never the evidence used to price it. */
    public static function forFeed(PDO $pdo,int $actor,string $role,array $rows,array $work,int $now,
        array &$estimates,?array &$commercialChecks=null): array
    {
        $estimates=$commercialChecks=[];
        $out=self::read($pdo,$actor,$rows,$work,$now,$estimates,$commercialChecks);
        if ($role==='admin') $out+=self::teamInputs($pdo,$actor,$rows,$work,$now,$estimates,$commercialChecks);
        return $out;
    }

    public static function read(PDO $pdo, int $actor, array $rows, array $work, int $now,
        ?array &$estimates=null, ?array &$commercialChecks=null): array
    {
        $quiet = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            $w = $work[$id] ?? null;
            // Scheduled contact, unanswered messages and contact restrictions all take precedence.
            if (!$w || $w['restricted'] || $w['needed'] || ($w['task_id'] !== null && $estimates===null)
                || (int)$row['manager_id'] !== $actor || $row['status'] !== 'manager'
                || !$row['customer_channel_id'] || !$row['latest_message_id']
                || !in_array($row['lead_outcome'], [null,'open','won'], true)
                || in_array($row['lead_stage_key'], ['booking','lost'], true)) continue;
            $quiet[$id] = $row;
        }
        if (!$quiet) return [];
        try {
            // Reuse the same verified sends. A forecast never grants permission to contact.
            $forecast=$estimates!==null;
            $contacts = Manager3IdeaOutreach::read($pdo,$actor,$quiet,$now,$forecast ? 0 : self::DAY,$forecast);
            $eligible = array_intersect_key($quiet, $contacts);
            if (!$eligible) return [];
            $bookings = Manager3IdeaBookings::read($pdo, $actor, $eligible, $now);
            $offers = Manager3IdeaFollowUps::read($pdo, $actor, $eligible, $now);
        } catch (PDOException $unavailable) {
            // An incomplete history cannot authorize outreach or empty the operational inbox.
            return [];
        }
        $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0);
        $out = [];
        foreach ($eligible as $id=>$row) {
            // The common projection cannot price a delivery with any attached
            // booking record. Its status and dates belong to the owner calendar.
            if ($forecast && !isset($bookings[$id]) && ($row['lead_outcome'] ?? null)!=='won'
                && ($row['lead_stage_key'] ?? null)!=='won') {
                $check=self::delivery($row,$contacts[$id],$now,$estimates);
                if ($check) {
                    $commercialChecks[$id]=$check;
                    if ($work[$id]['task_id']===null && isset($check['idea']['sales_check'])) {
                        $out[$id]=$check;
                        continue;
                    }
                }
            }
            if (!empty($contacts[$id]['contact_blocked']) || $work[$id]['task_id']!==null || $contacts[$id]['last_touch']>$now-self::DAY) continue;
            $entry = self::choose($row, $contacts[$id], $bookings[$id] ?? [], $offers[$id] ?? null, $today, $now);
            if ($entry !== null) $out[$id] = $entry;
        }
        return $out;
    }

    private static function entry(array $row, string $action, string $reason, int $band, int $order, ?string $day=null): array
    {
        $idea = ['action'=>$action, 'reason'=>$reason, 'ghost'=>false];
        if ($day !== null) $idea['day'] = $day;
        return ['idea'=>$idea, 'idea_next'=>'review', 'turn'=>null, 'due'=>null, 'task_id'=>null,
            'sort'=>[$band, $order, (int)$row['id']]];
    }

    /** Trip dates are calendar days in Moscow. A server clock is required for actual contact intervals. */
    private static function choose(array $row, array $contact, array $booking, ?array $offer, DateTimeImmutable $today, int $now): ?array
    {
        $midnight = $today->getTimestamp();
        $zone = $today->getTimezone();
        $last = $contact['last_touch'];
        $quietDays = intdiv($now - $last, self::DAY);
        $returned = $booking['return_day'] ?? null;
        $returnTime = $after = null;
        if ($returned !== null) {
            $returnTime = (new DateTimeImmutable($returned, $zone))->getTimestamp();
            $after = intdiv($midnight - $returnTime, self::DAY);
            if (in_array($after,[2,3],true) && ($contact['review_sent'] ?? 0) < $returnTime && $quietDays >= 1) {
                return self::entry($row, 'ask_review', 'returned', 8, $returnTime, $returned);
            }
        }
        if (!empty($booking['active'])) return null;
        $sold = $row['lead_outcome'] === 'won' || $row['lead_stage_key'] === 'won' || !empty($booking['confirmed']);
        if (!$sold && $offer && $offer['last_touch'] === $last) {
            $departure = (new DateTimeImmutable($offer['departure'], $zone))->getTimestamp();
            $left = intdiv($departure - $midnight, self::DAY);
            if ($left < 1) return null;
            $interval = match (true) { $left <= 7 => 2, $left <= 21 => 3, $left <= 60 => 7, default => 14 };
            if ($quietDays < $interval) return null;
            return self::entry($row, 'reprice', $left <= 21 ? 'near_departure' : 'later_departure',
                $left <= 21 ? 7 : 9, $departure, $offer['departure']);
        }

        if (!$sold && !empty($contact['selection_sent']) && $quietDays>=1 && $quietDays<7) {
            return self::review($row,$contact);
        }

        // Do not turn another open sales process or an unverified sale date into a new campaign.
        if (in_array($row['lead_stage_key'], ['waiting_customer','offer_sent','selecting','clarifying'], true)
            || ($sold && ($after === null || $after < 30))) return null;

        $season = $today->format('m-d');
        $holiday = $contact['new_year'];
        if ($holiday !== null && $season >= '09-01' && $season <= '12-30' && $quietDays >= 7
            && ($contact['holiday_sent'] ?? 0) < $holiday && (!$sold || $holiday >= $returnTime)) {
            return self::entry($row, 'new_year', 'holiday_interest', 11, $holiday);
        }
        if ($quietDays < 30) return null;
        $interest = $contact['early_interest'];
        $prior = $booking['early_day'] ?? null;
        $sent = $contact['early_sent'] ?? 0;
        if ($interest !== null && $interest >= $midnight - 365*self::DAY
            && $sent < $interest && (!$sold || $interest >= $returnTime)) {
            return self::entry($row, 'early_booking', 'early_interest', 12, $interest);
        }
        if ($prior !== null && $after !== null && $after >= 30 && $sent < $returnTime) {
            return self::entry($row, 'early_booking', 'past_early', 12, $returnTime);
        }
        return null;
    }

    private static function package(array $row,array $contact,bool $candidate=false): array
    {
        $package=['id'=>(int)$row['latest_message_id'],'at'=>$contact['last_touch'],'rub'=>$contact['package_rub'],
            'options'=>$contact['options'] ?? [],'estimate_only'=>!empty($contact['estimate_only'])];
        if ($candidate && !$package['estimate_only'] && $package['options']) $package['potential']=true;
        if (!empty($contact['inspection']) && $package['options']) {
            $package['inspection']=true;
            $package['potential']=true;
        }
        return $package;
    }

    private static function closingConflict(?array $forecast): bool
    {
        return !empty($forecast['review_soon']) && !empty($forecast['offer_window_conflict'])
            && empty($forecast['priced']) && ($forecast['fit']??null)==='mismatch'
            && (empty($forecast['historical_fit']) || !empty($forecast['route_review']));
    }

    /** Last resort for quiet conversations only. The caller has already checked
     * operational work, the owner's calendar and delivery issues. Neither an old
     * price nor a matching historical offer is a reason to interrupt the manager. */
    public static function potential(array $row,array $work,?array $forecast,?array $estimate,bool $settled,int $now): ?array
    {
        if ($settled || empty($estimate['potential']) || empty($estimate['options'])
            || (($estimate['estimate_only'] ?? true) && empty($estimate['inspection']))
            || ($estimate['id'] ?? null)!==(int)$row['latest_message_id'] || $row['status']!=='manager'
            || !in_array($row['lead_outcome'],[null,'open'],true) || in_array($row['lead_stage_key'],['won','lost','booking'],true)
            || $work['restricted'] || $work['needed'] || $work['task_id']!==null || !empty($work['new_handoff'])) return null;

        $last=$estimate['at'] ?? null;
        $input=$work['evidence'] ?? [];
        if (!is_int($last) || !is_int($input['at'] ?? null) || $input['at']<$now-Manager3IdeaValue::ACTIVITY_WINDOW
            || $input['at']>$last || ($input['id'] ?? 0)<1 || $input['id']>=$estimate['id']
            || !in_array($input['interest'] ?? null,[null,'request','offer','booking'],true)
            || !empty($input['trip']['unresolved']) || ($input['end'] ?? PHP_INT_MAX)<=$now) return null;

        $closing=self::closingConflict($forecast);
        if (($forecast['source'] ?? null)!=='baseline' || empty($forecast['contextual'])
            || (!$closing && ($forecast['days'] ?? 0)<1) || ($forecast['value_rub'] ?? 0)<1
            || (!$closing && !empty($forecast['historical_fit'])) || !empty($forecast['offer_date_changed']) || isset($forecast['sales_check'])
            || !empty($forecast['aged']) || !empty($forecast['behavioural']) || !empty($forecast['history_only'])) return null;

        // The 1–7 day delivery calendar runs first. An otherwise quiet
        // opportunity must not disappear simply because its expected value
        // is smaller than the generic prior. The shared sort handles that.
        $quiet=$now-$last;
        if ($quiet<6*3600 || $quiet>Manager3IdeaValue::ACTIVITY_WINDOW) return null;
        $fit=$forecast['fit']??'unknown';
        // A genuine request can still need a corrected selection. Only a
        // verified recent delivery with the conflicting price already removed
        // can produce this internal review. Never copy a deadline or an amount.
        if (!empty($forecast['offer_window_conflict']) || empty($forecast['priced'])) {
            if ($quiet<self::DAY || empty($estimate['inspection']) || empty($forecast['offer_window_conflict'])
                || !empty($forecast['priced']) || !in_array($fit,['partial','mismatch'],true)
                || (!in_array($input['interest']??null,['request','offer','booking'],true)
                    && empty($forecast['review_request']) && !$closing)) return null;
            foreach ($estimate['options'] as $option) {
                if (is_int($option['departure']??null) && $option['departure']>$now
                    && is_int($option['amount']??null) && $option['amount']>=10000)
                    return self::review($row,['last_touch'=>$last]);
            }
            return null;
        }
        if ($quiet<self::DAY && ($forecast['days']>7 || $fit!=='match' || !empty($estimate['estimate_only'])
            || $forecast['value_rub']<=Manager3IdeaValue::general()['value_rub'])) return null;
        // Without confirmed fit, only inspect the manager's own delivery
        // immediately before departure. Never merge dates and sums across
        // two different options. No repricing, drafting or contact action.
        $uncertain=$fit==='unknown';
        if ($uncertain && $forecast['days']>3) return null;
        if (!$uncertain && !in_array($fit,['match','partial'],true)) return null;
        $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
        $matched=false;
        foreach ($estimate['options'] as $option) {
            if (!is_int($option['amount']??null)) continue;
            $base=min(ModeledConversionDealValue::CAP,(int)round($option['amount']*ModeledConversionDealValue::COMMISSION_RATE));
            if ($base!==($forecast['base_rub']??null)) continue;
            // Equal rounded (or capped) commissions cannot identify a date.
            if ($uncertain && ($option['departure']??null)!==$today+$forecast['days']*self::DAY) return null;
            if (($option['departure']??0)>$now) $matched=true;
        }
        return $matched ? self::review($row,['last_touch'=>$last]) : null;
    }

    /** A closing window in the quoted options never sets a customer's deadline. */
    public static function closeDepartures(array $options,int $now): bool
    {
        if (!$options) return false;
        $today=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone('Europe/Moscow'))->setTime(0,0)->getTimestamp();
        foreach ($options as $option) {
            $day=$option['departure'] ?? null;
            if (!is_int($day) || $day<=$now || $day>$today+3*self::DAY) return false;
        }
        return true;
    }

    /** Annotate an existing private review only. Use the final day of a verified
     * request even when the response has a different date, route or price. */
    public static function reviewReason(array $row,array $idea,array $work,array $forecast,?array $estimate,int $now): ?string
    {
        $input=$work['evidence']??[];
        $at=$input['at']??0;
        $kind=$idea['sales_check']??null;
        $specific=in_array($kind,['date','origin','party'],true);
        if ((!isset($idea['offer_at']) && !$specific && !in_array($kind,['changes','opportunity'],true))
            || $work['task_id']!==null || $work['needed'] || $work['restricted'] || !empty($work['new_handoff'])
            || $at<$now-Manager3IdeaValue::ACTIVITY_WINDOW || $at>$now || ($input['end']??PHP_INT_MAX)<=$now
            || !in_array($input['interest']??null,[null,'request','offer','booking'],true)
            || !empty($input['trip']['unresolved']) || !empty($forecast['offer_date_changed'])
            || (!empty($forecast['historical_fit']) && !self::closingConflict($forecast))
            || !empty($forecast['history_only']) || !empty($forecast['aged'])) return null;
        $requested=in_array($forecast['deadline_days']??null,[0,1,2,3],true);
        if ($specific) return $requested && ($forecast['sales_check']??null)===$kind ? 'mismatch_soon' : null;
        $conflict=!empty($forecast['offer_window_conflict']) && empty($forecast['priced'])
            && in_array($forecast['fit']??null,['partial','mismatch'],true);
        if ($requested) return $conflict ? 'mismatch_soon' : 'requested';
        // The delivery calendar also admits links. For a conflict or a quote
        // without a request deadline, reuse the stricter direct-package check.
        if (empty($estimate['inspection']) || (!$conflict && !in_array($forecast['days']??null,[1,2,3],true))
            || !self::potential($row,$work,$forecast,$estimate,false,$now)) return null;
        if ($conflict) return !empty($forecast['review_soon']) ? 'mismatch_soon' : 'mismatch';
        return self::closeDepartures($estimate['options'],$now) ? 'quoted' : null;
    }

    /** A check of our own answer, not a contact reminder. No earlier price,
     * mismatched total, Ghost, customer turn, task or reply shortcut. */
    private static function salesCheck(array $row,array $contact): ?array
    {
        $check=isset($contact['checkout']) ? 'checkout' : ($contact['offer_gap'] ?? null);
        // A provisional route requires a matching, independently admitted
        // questionnaire in IdeaValue before it can ever appear in the feed.
        if ($check===null && isset($contact['form_city'])) $check='origin';
        if ($check===null) return null;
        $last=$contact['last_touch'];
        $entry=self::entry($row,$check==='checkout' ? 'check_booking' : 'check_offer','review',5,-$last);
        $entry['idea']['sales_check']=$check;
        $entry['package']=['id'=>(int)$row['latest_message_id'],'at'=>$last,'estimate_only'=>true,'sales_check'=>$check];
        if (isset($contact['form_city'])) $entry['package']['form_city']=$contact['form_city'];
        return $entry;
    }

    private static function review(array $row,array $contact): array
    {
        $last=$contact['last_touch'];
        $entry=self::entry($row,'check_offer','review',8,-$last);
        $entry['idea']['offer_at']=gmdate('Y-m-d\TH:i:s\Z',$last);
        return $entry;
    }

    /** The owner, authorized supervisor and observer must agree even if only
     * one sees an open task. Never fall through to a price for a proven mismatch. */
    private static function delivery(array $row,array $contact,int $now,array &$estimates): ?array
    {
        $id=(int)$row['id'];
        $check=self::salesCheck($row,$contact);
        if ($check) {
            $estimates[$id]=$check['package'];
            unset($check['package']);
            return $check;
        }
        $candidate=!empty($contact['selection_sent']) && empty($contact['estimate_only']);
        if (isset($contact['package_rub'])) $estimates[$id]=self::package($row,$contact,$candidate);
        if (!$candidate || $contact['last_touch']>$now-self::DAY || $contact['last_touch']<=$now-7*self::DAY) return null;
        return self::review($row,$contact);
    }

    /** Same verified price and checkout evidence as the feed, no reminders. */
    public static function forecastPackages(PDO $pdo,array $rows,array $work,int $now): array
    {
        $packages=$checks=[];
        self::teamInputs($pdo,null,$rows,$work,$now,$packages,$checks);
        return $packages;
    }

    /** A supervisor can review a delivered team offer, never another owner's
     * personal seasonal reminders, draft or contact shortcuts. */
    private static function teamInputs(PDO $pdo,?int $actor,array $rows,array $work,int $now,
        array &$estimates,array &$commercialChecks): array
    {
        $eligible=[];
        foreach ($rows as $row) {
            $id=(int)$row['id'];
            $w=$work[$id] ?? null;
            if ($w && !$w['needed'] && !$w['restricted'] && $row['status']==='manager'
                && (int)$row['manager_id']!==$actor && (int)$row['manager_id']>0
                && in_array($row['lead_outcome'],[null,'open'],true)
                && !in_array($row['lead_stage_key'],['won','lost','booking'],true)) $eligible[$id]=$row;
        }
        $out=[];
        $offers=$actor===null ? Manager3IdeaOutreach::forecastOffers($pdo,$eligible,$now)
            : Manager3IdeaOutreach::teamOffers($pdo,$actor,$eligible,$now,true);
        foreach ($offers as $id=>$contact) {
            $check=self::delivery($eligible[$id],$contact,$now,$estimates);
            if (!$check) continue;
            $commercialChecks[$id]=$check;
            if ($actor!==null && $work[$id]['task_id']===null) $out[$id]=$check;
        }
        return $out;
    }
}

/** Private observation only. Cancellation ends the human queue. Neither a
 * search click nor a bot receipt authorizes a reply, assignment or draft. */
final class Manager3SelfSearch
{
    private const WINDOW=7*86400;

    /** @return list<array{id:int,channel:string,at:string}> */
    public static function rows(PDO $pdo,int $actor,string $role,int $now): array
    {
        if ($actor<1 || !in_array($role,['manager','admin'],true) || $pdo->inTransaction()) return [];
        try {
            if ($pdo!==ConversationDb::connection()) return [];
            ProjectAccessService::initializeReadOnly();
            if (Manager3ReadAccess::role($actor)!==$role) return [];
            $candidates=self::recent($pdo,$now);
            if (!$candidates) return [];
            require_once __DIR__.'/NativeReviewEvidence.php';
            $out=[];
            foreach (array_chunk($candidates,200) as $batch) {
                // Use the real AI state, including source fallback and regional
                // checks. Read no messages before the subject passes the ACL.
                $allowed=ManagerConversationAccessPolicy::visibleRows($actor,$batch);
                if (!$allowed) continue;
                $tails=self::tails($pdo,array_column($allowed,'id'));
                $inProgress=[];
                foreach ($allowed as $row) {
                    $id=(int)$row['id'];
                    $at=self::continued($row,$tails[$id]??[],$now,$inProgress);
                    if ($at!==null) $out[]=['id'=>$id,'channel'=>$row['channel'],'at'=>gmdate('Y-m-d\TH:i:s\Z',$at)];
                }
                if ($inProgress) array_push($out,...self::applied($pdo,$inProgress,$now));
            }
            usort($out,static fn($a,$b)=>[$b['at'],$b['id']]<=>[$a['at'],$a['id']]);
            return $out;
        } catch (PDOException $unavailable) {
            // An incomplete optional history must not drop the human queue.
            return [];
        }
    }

    private static function recent(PDO $pdo,int $now): array
    {
        // Drive the sparse read by (event_type,created_at). The extra day
        // tolerates server timezone differences. Only stamped times qualify.
        $mysql=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql';
        $recent=$mysql?' FORCE INDEX (idx_conversation_events_type)':'';
        $history=$mysql?' FORCE INDEX (idx_conversation_events_conversation)':'';
        $demo=InternalOwnerDialogueScope::conversationSql('c');
        require_once __DIR__.'/ManagerHandoffCancellationViewService.php';
        $q=$pdo->prepare("SELECT c.id,c.project_key,c.source_id,c.channel,c.manager_id,c.status,c.started_at,c.last_message_at,
                cc.project_key AS recipient_project,cc.channel AS recipient_channel,
                c.external_chat_id,cc.external_chat_id AS recipient,cc.external_user_id,
                r.id AS event_id,r.event_type,r.actor_type,r.created_at,SUBSTR(r.payload_json,1,4097) AS payload_json,
                w.event_type AS prior,w.actor_type AS requester,SUBSTR(w.payload_json,1,4097) AS request_payload
            FROM conversation_events r$recent JOIN conversations c ON c.id=r.conversation_id
            JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            JOIN conversation_events w ON w.id=(SELECT prev.id FROM conversation_events prev$history
                WHERE prev.conversation_id=c.id AND prev.id<r.id AND prev.event_type='waiting_manager'
                ORDER BY prev.id DESC LIMIT 1)
            WHERE r.event_type='ai_resumed' AND r.created_at>=? AND r.actor_type='customer' AND r.actor_id IS NULL
                AND w.actor_type='customer' AND w.actor_id IS NULL AND c.id BETWEEN 1 AND 9007199254740991
                AND c.project_key='anytour' AND c.channel IN ('telegram','max') AND c.status='ai'
                AND c.closed_at IS NULL AND c.manager_id IS NULL AND c.is_test=0 AND NOT $demo
                AND (c.lead_outcome IS NULL OR c.lead_outcome='open') AND c.lead_stage_key NOT IN ('won','lost','booking')
                AND NOT EXISTS (SELECT 1 FROM manager_send_attempts a WHERE a.conversation_id=c.id AND a.state<>'cancelled')
                AND NOT EXISTS (SELECT 1 FROM conversation_events e$history WHERE e.conversation_id=c.id
                    AND (e.event_type='tour_booking_record' OR (e.id>w.id AND e.id<>r.id AND e.event_type IN
                    ('waiting_manager','ai_resumed','bot_started','channel_post_entry','max2_catalog_entry','manager_taken',
                    'manager_reassigned','manager_released','manager_selection_referral','manager_message','manager_message_failed',
                    'conversation_closed','conversation_reopened'))))");
        $q->execute([gmdate('Y-m-d H:i:s',$now-self::WINDOW-86400)]);
        $rows=[];
        while ($row=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($row['project_key']!=='anytour' || $row['status']!=='ai' || !in_array($row['channel'],['max','telegram'],true)
                || $row['recipient_project']!==$row['project_key'] || $row['recipient_channel']!==$row['channel']
                || !trim((string)$row['external_user_id']) || !trim((string)$row['recipient'])
                || $row['external_chat_id']!==$row['recipient'] || $row['prior']!=='waiting_manager'
                || $row['requester']!=='customer' || strlen($row['payload_json']??'')>4096 || strlen($row['request_payload']??'')>4096
                || !ManagerHandoffCancellationViewService::project(['id'=>$row['event_id']]+$row)) continue;
            $wait=ConversationRecordClock::read($row['request_payload']);
            $resume=ConversationRecordClock::read($row['payload_json']);
            $event=json_decode($row['request_payload'],true,32);
            $start=$event['trip_after_message_id']??null;
            if ($wait===null || $resume===null || $wait>$resume || $resume>$now || $wait<=$now-self::WINDOW
                || ($event['source']??null)!=='manager_dispatch' || !is_int($start) || $start<1) continue;
            $rows[]=$row+compact('wait','resume','start');
        }
        return $rows;
    }

    private static function tails(PDO $pdo,array $ids): array
    {
        $slots=implode(',',array_fill(0,count($ids),'?'));
        // Missing the original input in the last 64 messages is inconclusive.
        $q=$pdo->prepare("SELECT m.conversation_id,m.id,m.direction,m.sender_type,m.sender_id,m.channel,
                CASE WHEN LENGTH(TRIM(m.external_message_id))>0 THEN 1 ELSE 0 END AS external_id_present,
                CASE WHEN LENGTH(m.text)<=4096 THEN m.text END AS body,
                CASE WHEN LENGTH(m.metadata_json)<=8192 THEN m.metadata_json END AS metadata_json
            FROM (SELECT c.id,(SELECT x.id FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1 OFFSET 63) AS floor_id
                FROM conversations c WHERE c.id IN ($slots) AND c.status='ai' AND c.manager_id IS NULL AND c.closed_at IS NULL
                LIMIT 200) page
            JOIN messages m ON m.conversation_id=page.id AND m.id>=COALESCE(page.floor_id,0)
            ORDER BY m.conversation_id,m.id");
        $q->execute($ids);
        $out=[];
        while ($m=$q->fetch(PDO::FETCH_ASSOC)) $out[$m['conversation_id']][]=$m;
        return $out;
    }

    /** Parameter navigation is not a new search. Only a subsequent result
     * or accepted show control can place the dialogue back in observation. */
    private static function editing(string $raw): bool
    {
        $wrapped=CallbackGeneration::parse($raw);
        if ($wrapped && CallbackGeneration::wrap($wrapped['payload'],$wrapped['generation'])!==$raw) return false;
        $key=$wrapped['payload']??$raw;
        if ($wrapped) return $key==='edit_params';
        if (in_array($key,['back_check','edit_params','edit_date','edit_meal','meal_3','meal_4','meal_5','meal_7','meal_999'],true)) return true;
        require_once __DIR__.'/DateValueContract.php';
        return DateValueContract::fromCallbackPayload($key)!==null
            || (preg_match('/\Amonth_change_(\d{2}\.\d{4})\z/D',$key,$m)
                && DateValueContract::fromStorageValue('01.'.$m[1])!==null);
    }

    /** A search may still be in the wizard. Require two independently
     * applied fields, never just a pair of messages or a section visit. */
    private static function applied(PDO $pdo,array $pending,int $now): array
    {
        $slots=implode(',',array_fill(0,count($pending),'?'));
        $q=$pdo->prepare("SELECT e.id,e.conversation_id,SUBSTR(e.payload_json,1,4097) AS payload_json
            FROM conversation_events e
            WHERE e.conversation_id IN ($slots) AND e.event_type='wizard_value_applied'
              AND e.actor_type='system' AND e.actor_id IS NULL AND e.id>?
              AND e.id>=COALESCE((SELECT h.id FROM conversation_events h
                WHERE h.conversation_id=e.conversation_id ORDER BY h.id DESC LIMIT 1 OFFSET 63),0)
            ORDER BY e.id");
        $q->execute([...array_keys($pending),min(array_column($pending,'event'))]);
        $out=$fields=$inputs=[];
        while ($e=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=(int)$e['conversation_id'];
            $item=$pending[$id];
            if ((int)$e['id']<=$item['event'] || strlen($e['payload_json']??'')>4096) continue;
            $at=ConversationRecordClock::read($e['payload_json']);
            if ($at===null || $at>$now) continue;
            $p=json_decode($e['payload_json'],true,32);
            $mid=$p['input_message_id']??null;
            $field=$p['field']??null;
            if (($p['version']??null)!==1 || ($p['origin']??null)!=='existing_wizard_step_application'
                || ($p['input_kind']??null)!=='message' || !is_string($mid) || !isset($item['turns'][$mid])
                || !in_array($field,['city','country','adults','children','child_ages','stars','meal','nights','date'],true)
                || !is_string($p['storage_value']??null) || $p['storage_value']==='' || strlen($p['storage_value'])>160
                || $at<$item['turns'][$mid][0] || ($p['input_text_sha256']??null)!==$item['turns'][$mid][1]) continue;
            $fields[$id][$field]=$inputs[$id][$mid]=true;
            if (count($fields[$id])>=2 && count($inputs[$id])>=2) {
                $out[$id]=['id'=>$id,'channel'=>$item['channel'],'at'=>gmdate('Y-m-d\TH:i:s\Z',$at)];
            }
        }
        return array_values($out);
    }

    /** The AI questionnaire does not write step-by-step wizard receipts.
     * Use only consecutive owned questions with distinct, validated replies.
     * They establish activity, never a saved value, offer or right to reply. */
    private static function questionnaire(array $tail,array $turns,string $source): ?int
    {
        require_once __DIR__.'/Manager3TripAnswers.php';
        $fields=[];
        $last=$question=null;
        foreach ($tail as $m) {
            $id=(int)$m['id'];
            if ($m['sender_type']==='ai') {
                if ($question!==null) $fields=[];
                $question=Manager3TripAnswers::prompt((string)$m['body']);
                if ($question===null) $fields=[];
                continue;
            }
            $at=$turns[$id][0]??null;
            if (!$at || !$question || isset($fields[$question])
                || (json_decode($m['metadata_json'],true,32)['source_key']??null)!==$source
                || ($question==='city' && Manager3OfferGap::cityKey($m['body'])===null)
                || ($question==='country' && Manager3TripFit::destination($m['body'])===null)
                || !ModeledConversionQuestionnaireContext::accepts($question,$m['body'],$at)) {
                $fields=[];
            } else {
                $fields[$question]=true;
                if (count($fields)>=3 && array_intersect(['adults','children','nights'],array_keys($fields))) $last=$at;
            }
            $question=null;
        }
        return $last;
    }

    private static function continued(array $row,array $tail,int $now,array &$inProgress=[]): ?int
    {
        $bound=$back=false;
        $first=$source=null;
        $repeat=false;
        $show=false;
        $turns=[];
        $previous=$found=null;
        foreach ($tail as $m) {
            $mid=(int)$m['id'];
            if ($mid<$row['start']) continue;
            $at=ConversationRecordClock::read($m['metadata_json']);
            $body=$m['body'];
            if ($at===null || $at>$now || ($previous!==null && $at<$previous) || $m['channel']!==$row['channel']
                || !is_string($body) || trim($body)==='') return null;
            $previous=$at;
            $meta=json_decode($m['metadata_json'],true,32);
            // MAX callback.user is the sender. The enclosing message may
            // belong to the bot. Never apply this exception to message text.
            $control=$row['channel']==='max' && ($meta['type']??null)==='callback'
                && ($meta['is_bot']??null)===true && $m['direction']==='inbound' && $m['sender_type']==='customer'
                && (int)$m['external_id_present']===1 && is_string($meta['source_key']??null) && trim($meta['source_key'])!=='';
            // A reply after the search cannot supply a new signal. Inspect
            // only the customer's own words, including any later refusal.
            $reply=$found!==null && $m['direction']==='inbound' && $m['sender_type']==='customer'
                && ($meta['type']??null)==='message' && ($meta['linked_message']['type']??null)==='reply';
            if (!empty($meta['is_deleted']) || (!empty($meta['is_bot']) && !$control) || !empty($meta['is_hidden'])
                || !empty($meta['is_spam']) || !empty($meta['attachments']) || isset($meta['edited_at'])
                || (!empty($meta['linked_message']) && !$reply) || !empty($meta['is_forwarded']) || !empty($meta['forwarded'])
                || !empty($meta['forward_origin']) || ($meta['project_key']??'anytour')!=='anytour') return null;
            if ($m['sender_type']==='ai' && $m['direction']==='outbound' && trim((string)$m['sender_id'])==='') {
                if (!$bound) return null;
                if ($back && $at>=$row['resume']) {
                    $receipt=NativeReviewEvidence::reply($row['channel'],$body,$meta);
                    if ((!$repeat || $show) && ($receipt['kind']??null)==='search_results' && $receipt['basis']==='recorded_send') $found=$at;
                }
                continue;
            }
            if ($m['direction']!=='inbound' || $m['sender_type']!=='customer'
                || $m['sender_id']!==$row['external_user_id'] || !in_array($meta['type']??null,['callback','message'],true)) return null;
            $callback=$meta['type']==='callback';
            if (!$callback && (str_starts_with(trim($body),'/') || Manager3TurnSignals::resolved($body)
                || in_array(Manager3TurnSignals::classify($body,$meta),['declined','support'],true)
                || in_array(Manager3IdeaInterest::classify($body,$meta),['pause','decline'],true)
                || preg_match('~\b(?:передумал\pL*|не ?актуальн\pL*|купил[аи]?|оплатил[аи]?|забронировал[аи]?|оформил[аи]?'
                    .'|отказ\pL*|отменил\pL*|прекрат\pL*|не (?:хочу|надо|нужн[аоы]?|звоните|пишите|беспокойте|поедем))\b~iu',$body))) return null;
            if ($mid===$row['start']) {
                if ($at>$row['wait'] || ($callback && in_array($body,['back_check','tours_checked'],true))) return null;
                if ($control && !in_array(NativeReviewEvidence::click($body)['action']??null,
                    ['request_manager','manager_request','manager_after_tours'],true)) return null;
                $bound=true;
                if ($control) $first=[$body,$meta['source_key']];
            } elseif (!$bound) return null;
            // The waiting dispatcher ignores another press on the entry
            // message. It cannot replace the cancellation or prove activity.
            elseif (!$back && !$repeat && $control && $at>=$row['wait'] && $at<=$row['resume']
                && ($first===[$body,$meta['source_key']] || ($first===['source_choice_manager',$meta['source_key']]
                    && $body==='source_choice_ai'))) $repeat=true;
            elseif (!$back && $callback && in_array($body,['back_check','tours_checked'],true)) {
                if ($at<$row['wait'] || $at>$row['resume']) return null;
                if ($repeat && (!$control || $meta['source_key']!==$first[1])) return null;
                $back=true;
                $source=$meta['source_key']??null;
            } elseif ($callback) {
                if (!$back || $at<$row['resume']) return null;
                if ($repeat && (!$control || $meta['source_key']!==$first[1])) return null;
                if (self::editing($body)) {
                    $show=false;
                    $found=null;
                    $turns=[];
                    continue;
                }
                if ((NativeReviewEvidence::click($body)['action']??null)!=='show_tours') return null;
                // With ambiguous authorship require the separate, verified
                // outbound result above. A flagged click alone is insufficient.
                $show=true;
                $found=($control || $repeat) ? null : $at;
                $turns=[];
            } elseif ($back && $at>=$row['resume'] && !$reply && (int)$m['external_id_present']===1) {
                $turns[$mid]=[$at,hash('sha256',$body)];
            }
        }
        if (!$repeat && $found===null && count($turns)>=2) {
            if (count($turns)>=3 && is_string($source) && trim($source)!=='') {
                $matched=self::questionnaire($tail,$turns,$source);
                if ($matched!==null) return $matched;
            }
            $inProgress[(int)$row['id']]=['event'=>(int)$row['event_id'],'channel'=>$row['channel'],'turns'=>$turns];
        }
        return $found;
    }
}
