<?php
declare(strict_types=1);

/** Wire format for snapshots already admitted by the APP. No session or database access. */
final class Manager3ReadV1
{
    public const VERSION = '1';
    private const NEW_CHECKS = ['decision','changes','opportunity','first_check','terms'];
    private const FEEDS = ['all','urgent','sale','watch','review'];

    /** The v1 port can be older than this independently loaded HTTP handler. */
    public static function supportsIdeas(Manager3ReadPortV1 $app): bool
    {
        return method_exists($app, 'ideas') && is_callable([$app, 'ideas']);
    }

    public static function supportsFeeds(Manager3ReadPortV1 $app): bool
    {
        return self::VERSION === Manager3ReadPortV1::VERSION && self::supportsIdeas($app)
            && method_exists($app, 'feeds') && is_callable([$app, 'feeds']);
    }

    public static function validFeed(mixed $feed): bool
    {
        return in_array($feed, self::FEEDS, true);
    }

    public static function supportsPerspective(Manager3ReadPortV1 $app): bool
    {
        return self::VERSION === Manager3ReadPortV1::VERSION && self::supportsIdeas($app)
            && method_exists($app, 'perspective') && is_callable([$app, 'perspective'])
            && method_exists($app, 'canSelectManager') && is_callable([$app, 'canSelectManager']);
    }

    public static function supportsReason(Manager3ReadPortV1 $app): bool
    {
        return self::supportsPerspective($app) && method_exists($app, 'perspectiveReason')
            && is_callable([$app, 'perspectiveReason']);
    }

    /** The optional v1 reason response never includes messages, tasks or forecasts. */
    public static function perspectiveReason(Manager3ReadPortV1 $app, string $csrf, string $binding,
        int $manager, int $id): array
    {
        if (!self::supportsReason($app) || $manager<1 || $manager>9007199254740991
            || $id<1 || $id>9007199254740991) throw new Manager3ReadDenied('unavailable', 400);
        $data = self::fields($app->perspectiveReason($csrf, $binding, $manager, $id),
            ['ok','viewer_id','view_manager_id','conversation_id','reason']);
        $viewer = $data['viewer_id'];
        if ($data['ok']!==true || !is_int($viewer) || $viewer<1 || $viewer>9007199254740991
            || $viewer===$manager || $data['view_manager_id']!==$manager || $data['conversation_id']!==$id
            || !in_array($data['reason'], ['active','backlog','deferred','restricted','settled','declined',
                'waiting_customer','no_action','unassigned','stale_promise','manual','no_message','no_contact',
                'closed_stage','recent_offer','quiet','unavailable','booking_record','no_clock','no_receipt','pending_send'], true)) {
            throw new UnexpectedValueException('invalid_manager3_reason');
        }
        return $data;
    }

    /** A directory or a read-only projection of an independently authorized Ideas page. */
    public static function perspective(Manager3ReadPortV1 $app, string $csrf, string $binding,
        ?int $manager, int $page, bool $salesChecks=false, ?string $feed=null): array
    {
        if (!self::supportsPerspective($app) || $page<1 || $page>9007199254740991
            || ($feed !== null && ($manager === null || !self::supportsFeeds($app) || !self::validFeed($feed)))
            || ($manager === null ? $page!==1 : ($manager<1 || $manager>9007199254740991))) {
            throw new Manager3ReadDenied('unavailable', 400);
        }
        $snapshot = $feed === null ? $app->perspective($csrf, $binding, $manager, $page)
            : $app->feeds($csrf, $binding, $feed, $page, $manager);
        $viewer = $snapshot['viewer_id'] ?? null;
        if (($snapshot['ok'] ?? null)!==true || !is_int($viewer) || $viewer<1 || $viewer>9007199254740991
            || $viewer===$manager || ($snapshot['view_manager_id'] ?? null)!==$manager) {
            throw new UnexpectedValueException('invalid_manager3_perspective');
        }
        if ($manager === null) {
            $managers = self::rows($snapshot['managers'], static function(array $row) use ($viewer) {
                $item = self::fields($row, ['id','name']);
                if (!is_int($item['id']) || $item['id']<1 || $item['id']>9007199254740991 || $item['id']===$viewer
                    || !is_string($item['name']) || trim($item['name'])==='') {
                    throw new UnexpectedValueException('invalid_manager3_manager');
                }
                return $item;
            });
            return ['ok'=>true, 'viewer_id'=>$viewer, 'managers'=>$managers];
        }
        [$data] = self::project('ideas', $snapshot, $binding, '', $salesChecks, $feed, $page);
        foreach ($data['conversations'] as &$row) {
            unset($row['fresh_question'], $row['fresh_deadline']);
            if (!empty($row['review']['until'])) $row['review']['version']=str_repeat('0',64);
            else unset($row['review']);
            if (!empty($row['defer_until'])) {
                // Preserve the v1 timer shape without exposing the owner's write revision.
                $row['defer_version'] = str_repeat('0',64);
            } else {
                unset($row['latest_message_id'], $row['defer_version'], $row['defer_now'], $row['defer_until']);
            }
        }
        return $data + ['view_manager_id'=>$manager];
    }

    /** A profile changes only representation, never authorization or the transcript identity. */
    public static function read(Manager3ReadPortV1 $app, string $csrf, string $binding,
        ?int $conversation, ?string $profile, string $previous, ?bool &$ghostOwner=null, bool $ideas=false, int $page=1,
        bool $salesChecks=false, ?string $feed=null): array
    {
        $ghostOwner=false;
        if (self::VERSION !== Manager3ReadPortV1::VERSION) throw new LogicException('manager3_contract');
        if ($feed !== null && (!$ideas || !self::supportsFeeds($app) || !self::validFeed($feed))) {
            throw new Manager3ReadDenied('unavailable', 400);
        }
        if ($ideas) {
            if ($conversation !== null || $profile !== null || !self::supportsIdeas($app)
                || $page < 1 || $page > 9007199254740991) {
                throw new Manager3ReadDenied('unavailable', 400);
            }
            $snapshot = $feed === null ? $app->ideas($csrf, $binding, $page) : $app->feeds($csrf, $binding, $feed, $page);
            if ($feed !== null && array_key_exists('view_manager_id',$snapshot)) {
                throw new UnexpectedValueException('invalid_manager3_perspective');
            }
            return self::project('ideas', $snapshot, $binding, '', $salesChecks, $feed, $page);
        }
        if ($conversation === null && $profile === null) {
            return self::project('inbox', $app->inbox($csrf, $binding), $binding, '');
        }
        if ($conversation === null || $conversation < 1 || !in_array($profile, ['full','conditional'], true)) {
            throw new UnexpectedValueException('manager3_profile');
        }
        $data = $app->conversation($csrf, $binding, $conversation);
        if (($data['conversation']['id'] ?? null) !== $conversation) {
            throw new UnexpectedValueException('manager3_conversation');
        }
        $projection=self::project('conversation', $data, $binding, $profile === 'conditional' ? $previous : '');
        // Authorization may change independently of the transcript and its digest.
        $ghostOwner=($data['_ghost_owner']??false)===true;
        return $projection;
    }

    /** Keep source order for existing hashes. An object in a scalar slot is not a v1 value. */
    private static function fields(array $row, array $required, array $optional = []): array
    {
        if (array_diff($required, array_keys($row))) throw new UnexpectedValueException('missing_manager3_field');
        $result = array_intersect_key($row, array_flip(array_merge($required, $optional)));
        foreach ($result as $value) {
            if ($value !== null && !is_scalar($value)) throw new UnexpectedValueException('invalid_manager3_field');
        }
        return $result;
    }

    /** Optional guidance is independent of the action and cannot grant a reply. */
    private static function salesPlan(mixed $p): ?array
    {
        if (!is_array($p) || !in_array($p['reason']??null,
                ['first','booking','correct','terms','near','reply','confirm','match','request'],true)
            || !is_int($p['next_at']??null) || $p['next_at']<1 || $p['next_at']>253402300799 || $p['next_at']%3600
            || !in_array($p['fit']??null,['unknown','match','partial','mismatch'],true)
            || !in_array($p['commission']??null,
                ['unknown','under500','500-999','1000-2999','3000-4999','5000-9999','10000+'],true)
            || !in_array($p['chance']??null,['unknown','under5','5-9','10-19','20-39','40+'],true)
            || ($p['commission']==='unknown')!==($p['chance']==='unknown')
            || ($p['commission']!=='unknown' && $p['fit']!=='match')) return null;
        return self::fields($p,['reason','next_at','fit','commission','chance']);
    }

    private static function idea(mixed $value): array
    {
        if (!is_array($value)) throw new UnexpectedValueException('invalid_manager3_idea');
        $idea = self::fields($value, ['action','reason','ghost'],
            ['at','since','day','profit','baseline','long_wait','backlog','contextual','offer_at','sales_check',
                'unanswered','departure_soon']);
        if (array_key_exists('sales_check',$idea)) {
            $check=$idea['sales_check'];
            if (!in_array($check,['checkout','party','origin','date',...self::NEW_CHECKS],true) || $idea['reason']!=='review'
                || $idea['action']!==(in_array($check,['checkout','decision'],true)?'check_booking':'check_offer')
                || $idea['ghost']!==false || count($idea)!==4) throw new UnexpectedValueException('invalid_manager3_sales_check');
        }
        foreach (['profit','baseline','long_wait','backlog','contextual','unanswered','departure_soon'] as $flag) {
            if (array_key_exists($flag, $idea) && $idea[$flag] !== true) {
                throw new UnexpectedValueException('invalid_manager3_idea_flag');
            }
        }
        if (isset($idea['contextual']) && (!isset($idea['baseline']) || isset($idea['profit']))) {
            throw new UnexpectedValueException('invalid_manager3_context');
        }
        if (isset($idea['unanswered']) && !isset($idea['backlog'])) throw new UnexpectedValueException('invalid_manager3_pending');
        if (isset($idea['departure_soon']) && ($idea['reason']!=='urgent' || $idea['ghost']!==false
            || !in_array($idea['action'],['prepare_selection','assign'],true))) {
            throw new UnexpectedValueException('invalid_manager3_departure');
        }
        if (isset($idea['backlog']) || array_key_exists('offer_at',$idea)) {
            $review = isset($idea['backlog']);
            if ($idea['action']!==($review?'review':'check_offer') || $idea['reason']!=='review'
                || $idea['ghost']!==false || count($idea)!==(isset($idea['unanswered']) ? 5 : 4)) {
                throw new UnexpectedValueException('invalid_manager3_review');
            }
        }
        $tripReasons = match ($idea['action']) {
            'reprice' => ['near_departure','later_departure'],
            'ask_review' => ['returned'],
            'early_booking' => ['early_interest','past_early'],
            'new_year' => ['holiday_interest'],
            default => null,
        };
        $hasDay = array_key_exists('day', $idea);
        if ($tripReasons !== null) {
            $needsDay = in_array($idea['action'], ['reprice','ask_review'], true);
            if (!in_array($idea['reason'], $tripReasons, true) || $hasDay !== $needsDay
                || $idea['ghost'] !== false || array_key_exists('at', $idea) || array_key_exists('since', $idea)) {
                throw new UnexpectedValueException('invalid_manager3_idea');
            }
            // This is the trip's Moscow calendar day, independent of the UTC task clock.
            if ($hasDay && (!is_string($idea['day']) || !preg_match('/\A(\d{4})-(\d\d)-(\d\d)\z/', $idea['day'], $m)
                || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]))) {
                throw new UnexpectedValueException('invalid_manager3_idea_day');
            }
            return $idea;
        }
        if ($hasDay || !in_array($idea['action'], ['reply','clarify','check_offer','prepare_selection','check_booking',
                'promise','task','assign','review'], true)
            || !in_array($idea['reason'], ['overdue','due','soon','planned','booking','urgent','waiting',
                'incoming','restricted','review','unassigned','new_request'], true)
            || !is_bool($idea['ghost'])) throw new UnexpectedValueException('invalid_manager3_idea');
        foreach (['at','since','offer_at'] as $key) {
            if (!array_key_exists($key, $idea)) continue;
            if (!self::validTime($idea[$key])) {
                throw new UnexpectedValueException('invalid_manager3_idea_time');
            }
        }
        return $idea;
    }

    private static function validTime(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/\A(\d{4})-(\d\d)-(\d\d)T(?:[01]\d|2[0-3]):[0-5]\d:[0-5]\dZ\z/', $value, $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private static function message(array $message): array
    {
        $row = self::fields($message, ['id','conversation_id','sender_type','created_at','text'], ['is_bot','event_type']);
        if (isset($message['service_action'])) {
            $row['service_action'] = self::fields($message['service_action'], ['type','label']);
        }
        if (isset($message['attachments'])) {
            $row['attachments'] = self::rows($message['attachments'], static fn($file) =>
                $file === true ? true : self::fields($file, ['type','index','revision']));
        }
        return $row;
    }

    private static function rows(array $rows, Closure $project): array
    {
        if (!array_is_list($rows)) throw new UnexpectedValueException('invalid_manager3_list');
        return array_map($project, $rows);
    }

    private static function inboxEntry(array $row): array
    {
        $entry = self::fields($row,
            ['id','project_key','channel','display_name','last_preview_text','priority_reason','next_action'],
            ['queue_reason','waiting_since','recorded_at','message_day','task_due_at','fresh_question','fresh_deadline','latest_message_id','portrait']);
        // Old snapshots have no preference fields. Never project a partial decision.
        $version = $row['defer_version'] ?? null;
        $until = $row['defer_until'] ?? null;
        $now = $row['defer_now'] ?? null;
        if ($entry['priority_reason'] === 'recent' && $entry['next_action'] === 'reply'
            && is_int($entry['latest_message_id'] ?? null) && $entry['latest_message_id'] > 0
            && is_string($version) && preg_match('/\A[0-9a-f]{64}\z/', $version)
            && is_int($now) && $now > 0 && is_int($until)
            && ($until === 0 || ($until > $now && $until <= $now + 900))) {
            $entry += ['defer_version'=>$version, 'defer_until'=>$until, 'defer_now'=>$now];
        }
        return $entry;
    }

    /** Older APP snapshots omit the entire pagination group. A partial page is never valid. */
    private static function pagination(array $snapshot, int $active, int $held): array
    {
        $meta = array_intersect_key($snapshot, array_flip(['ideas_page','ideas_pages','ideas_total','deferred_total']));
        if (!$meta) return [];
        foreach ($meta as $value) {
            if (!is_int($value) || $value < 0 || $value > 9007199254740991) {
                throw new UnexpectedValueException('invalid_manager3_pagination');
            }
        }
        if (count($meta) !== 4) throw new UnexpectedValueException('invalid_manager3_pagination');
        $page = $meta['ideas_page'];
        $total = $meta['ideas_total'];
        $deferred = $meta['deferred_total'];
        $pages = max(1, intdiv(max($total, $deferred) + 99, 100));
        $offset = ($page - 1) * 100;
        if ($page < 1 || $page > $pages || $meta['ideas_pages'] !== $pages
            || $active !== min(100, max(0, $total - $offset))
            || $held !== min(100, max(0, $deferred - $offset))
            || $snapshot['has_more'] !== ($total > $offset + 100)) {
            throw new UnexpectedValueException('invalid_manager3_pagination');
        }
        return $meta;
    }

    /** The watch list supplies only a time, channel and reference. No conversation capability. */
    private static function feeds(array $snapshot, array $data, string $feed, ?int $requested): array
    {
        $counts = self::fields($snapshot['feeds'] ?? [], ['selected', ...self::FEEDS]);
        foreach (self::FEEDS as $key) {
            if (!is_int($counts[$key]) || $counts[$key]<0 || $counts[$key]>9007199254740991) {
                throw new UnexpectedValueException('invalid_manager3_feed_count');
            }
        }
        $work = $counts['all'] - $counts['watch'];
        $page = $data['ideas_page'] ?? null;
        if (!self::validFeed($feed) || $counts['selected']!==$feed || $page===null
            || ($requested!==null && $page!==min($requested,$data['ideas_pages']))
            || $data['ideas_total']!==$counts[$feed] || max($counts['sale'],$counts['urgent'])>$work
            || ($feed==='review' ? ($data['backlog_total']??0)!==$counts['review'] : array_key_exists('backlog_total',$data))) {
            throw new UnexpectedValueException('inconsistent_manager3_feed');
        }

        $seen = [];
        $sales = $urgent = $shown = 0;
        foreach ($data['conversations'] as $entry) {
            $id = $entry['id'];
            if (!is_int($id) || $id<1 || $id>9007199254740991 || isset($seen[$id])) {
                throw new UnexpectedValueException('invalid_manager3_feed_id');
            }
            $seen[$id]=true;
            if (!empty($entry['defer_until'])) continue;
            $review = isset($entry['idea']['backlog']);
            if ($review!==($feed==='review')) throw new UnexpectedValueException('invalid_manager3_feed_review');
            if ($review) continue;
            $lane = $entry['idea_lane'] ?? null;
            $sale = $lane==='both' || $lane==='sale';
            $reply = $lane==='both' || $lane==='urgent';
            if ($lane===null || $feed==='watch' || ($feed==='sale' && !$sale) || ($feed==='urgent' && !$reply)) {
                throw new UnexpectedValueException('invalid_manager3_feed_lane');
            }
            ++$shown;
            if ($sale) ++$sales;
            if ($reply) ++$urgent;
        }
        // A dual-purpose row counts in both sublists but occupies just one place in All.
        // Unseen members must still fit outside the current slice.
        if ($sales>$counts['sale'] || $urgent>$counts['urgent']
            || max($counts['sale']-$sales,$counts['urgent']-$urgent)>$work-$shown) {
            throw new UnexpectedValueException('inconsistent_manager3_feed_count');
        }
        $offset = 100*($page-1);
        $expected = match ($feed) {
            'all' => max(0,min($offset+100,$counts['all'])-max($offset,$work)),
            'watch' => min(100,max(0,$counts['watch']-$offset)),
            default => 0,
        };
        $items = $snapshot['observations'] ?? null;
        if (!is_array($items) || !array_is_list($items) || count($items)!==$expected) {
            throw new UnexpectedValueException('inconsistent_manager3_observations');
        }
        $observations = [];
        foreach ($items as $item) {
            $entry = self::fields($item,['id','channel','at']);
            $id = $entry['id'];
            if (!is_int($id) || $id<1 || $id>9007199254740991 || isset($seen[$id])
                || !in_array($entry['channel'],['max','telegram'],true) || !self::validTime($entry['at'])) {
                throw new UnexpectedValueException('invalid_manager3_observation');
            }
            $seen[$id]=true;
            $observations[]=$entry;
        }
        return ['feeds'=>$counts,'observations'=>$observations];
    }

    /** The APP owns suggestion selection. Check only the returned snapshot's internal links. */
    private static function checkConversation(array $data): void
    {
        $id = $data['conversation']['id'];
        $latest = null;
        foreach ($data['messages'] as $message) {
            if ($message['conversation_id'] !== $id) {
                throw new UnexpectedValueException('inconsistent_manager3_snapshot');
            }
            $latest = $message['id'];
        }
        $source = $data['current_source_id'];
        $ghost = $data['ghost_audit'];
        if ($ghost === null && $source === null) return;
        if ($ghost === null || $ghost['state'] !== 'ready'
            || $ghost['viewer_id'] !== $data['viewer_id'] || $ghost['conversation_id'] !== $id
            || $source === null || $source < 1 || $ghost['last_tourist_message_id'] !== $source
            || !is_int($latest) || $latest < 1 || $ghost['latest_message_id'] !== $latest) {
            throw new UnexpectedValueException('inconsistent_manager3_snapshot');
        }
    }

    /** @return array{array, ?string} JSON body and optional transcript digest */
    public static function project(string $action, array $snapshot, string $binding, string $previous,
        bool $salesChecks=false, ?string $feed=null, ?int $requested=null): array
    {
        if ($feed!==null && $action!=='ideas') throw new UnexpectedValueException('invalid_manager3_feed');
        $fields = match ($action) {
            'inbox', 'ideas' => ['ok', 'viewer_id', 'has_more', 'conversations'],
            'conversation' => ['ok', 'viewer_id', 'conversation', 'current_source_id', 'ghost_audit',
                'history', 'messages'],
        };
        // Additional APP envelope fields must not change the v1 response or its digest.
        $data = array_intersect_key($snapshot, array_flip($fields));
        if (count($data) !== count($fields) || $data['ok'] !== true) {
            throw new UnexpectedValueException('incomplete_manager3_snapshot');
        }
        if (!is_int($data['viewer_id']) || $data['viewer_id'] < 1) {
            throw new UnexpectedValueException('inconsistent_manager3_snapshot');
        }
        if ($action === 'inbox' || $action === 'ideas') {
            if (!is_bool($data['has_more']) || count($data['conversations']) > ($action === 'ideas' ? 200 : 100)) {
                throw new UnexpectedValueException('invalid_manager3_page');
            }
            $data['conversations'] = self::rows($data['conversations'], static function(array $row) use ($action, $salesChecks, $feed) {
                $entry = self::inboxEntry($row);
                if ($action === 'ideas') {
                    $idea = self::idea($row['idea'] ?? null);
                    // This optional row marker cannot change the legacy idea shape,
                    // grant a reply shortcut or carry a private score.
                    if (array_key_exists('idea_lane',$row)) {
                        if (isset($idea['backlog']) || !in_array($row['idea_lane'],['sale','both','urgent','service'],true)) {
                            throw new UnexpectedValueException('invalid_manager3_idea_lane');
                        }
                        $entry['idea_lane']=$row['idea_lane'];
                    }
                    if ((isset($idea['backlog']) || isset($idea['offer_at']) || isset($idea['sales_check'])) && $entry['next_action']!=='review') {
                        throw new UnexpectedValueException('invalid_manager3_review');
                    }
                    // This optional row label conveys neither dates nor financial evidence.
                    // Preserve the v1 idea shape, including its legacy check fallback.
                    if (array_key_exists('offer_review_reason',$row)) {
                        $why=$row['offer_review_reason'];
                        $kind=$idea['sales_check']??null;
                        if (!in_array($why,['requested','quoted','mismatch','mismatch_soon'],true)
                            || ($entry['idea_lane']??null)!==($why==='mismatch'?'sale':'both')
                            || $entry['next_action']!=='review' || $entry['priority_reason']!=='recent'
                            || $idea['action']!=='check_offer' || $idea['reason']!=='review' || $idea['ghost']!==false
                            || (!isset($idea['offer_at']) && !in_array($kind,['changes','opportunity'],true)
                                && !($why==='mismatch_soon' && in_array($kind,['date','origin','party'],true)))) {
                            throw new UnexpectedValueException('invalid_manager3_offer_review');
                        }
                        // A selected feed must keep the actual lane, its label and
                        // the count. Older single-list clients keep a quiet sale.
                        if ($salesChecks || $feed!==null) $entry['offer_review_reason']=$why;
                        else $entry['idea_lane']='sale';
                        unset($entry['fresh_question'],$entry['latest_message_id'],$entry['fresh_deadline']);
                    }
                    // Older v1 readers reject unknown sales_check values. They
                    // can safely show an ordinary review with no reply shortcut.
                    $check=$idea['sales_check'] ?? null;
                    if ($check==='date' || in_array($check,self::NEW_CHECKS,true)) {
                        if ($check==='date' || !$salesChecks) unset($idea['sales_check']);
                        if ($check==='date') $idea['date_conflict']=true;
                        unset($entry['fresh_question'],$entry['latest_message_id'],$entry['fresh_deadline'],
                            $entry['defer_version'],$entry['defer_now'],$entry['defer_until']);
                    }
                    // Legacy readers require exactly five idea keys for an unanswered review.
                    // Keep the independent delivery marker on the row, without provider details.
                    if (array_key_exists('delivery_check',$row)) {
                        if ($row['delivery_check']!==true || !isset($idea['backlog'])) {
                            throw new UnexpectedValueException('invalid_manager3_delivery_check');
                        }
                        $entry['delivery_check']=true;
                        unset($entry['fresh_question'],$entry['latest_message_id']);
                    }
                    if (isset($idea['departure_soon'])) {
                        if ($entry['next_action']!==($idea['action']==='assign' ? 'assign' : 'reply')) {
                            throw new UnexpectedValueException('invalid_manager3_departure');
                        }
                        // Older readers must also require opening the conversation first.
                        unset($entry['fresh_question'],$entry['latest_message_id']);
                    }
                    if ($idea['reason'] === 'urgent' || isset($idea['at'])
                        || in_array($idea['action'], ['promise','task','assign','review'], true)) {
                        unset($entry['defer_version'], $entry['defer_now'], $entry['defer_until']);
                    }
                    $modern=$salesChecks || $feed!==null;
                    if ($modern && in_array($entry['idea_lane']??null,['sale','both'],true)
                        && empty($entry['defer_until']) && ($plan=self::salesPlan($row['sales_plan']??null))!==null) {
                        $entry['sales_plan']=$plan;
                    }
                    // This is a private review of an existing offer, never a reply turn.
                    $review=$row['review']??null;
                    if (is_array($review) && $entry['next_action']==='review' && $entry['priority_reason']==='recent'
                        && !isset($entry['delivery_check']) && !isset($idea['unanswered'])
                        && is_string($review['version']??null) && preg_match('/\A[0-9a-f]{64}\z/',$review['version'])
                        && is_int($review['now']??null) && $review['now']>0 && is_int($review['deadline']??null)
                        && $review['deadline']>$review['now'] && $review['deadline']<=$review['now']+86400) {
                        $until=$review['until']??null;
                        $keys=['version','until','now','deadline'];
                        if (!array_key_exists('outcome',$review)) {
                            if (($until===0 && ($entry['idea_lane']??null)==='sale' && $idea['action']==='check_offer')
                                || ($until===$review['deadline'] && isset($idea['backlog']))) {
                                $entry['review']=self::fields($review,$keys);
                            }
                        } elseif ($modern && isset($idea['backlog']) && $review['deadline']%86400===28800
                            && is_int($until) && $until>=$review['deadline'] && $until<=$review['deadline']+6*86400
                            && $until<=253402300799 && $until%86400===28800
                            && in_array($review['outcome'],['sent','waiting','booking','irrelevant','revisit'],true)) {
                            $entry['review']=self::fields($review,[...$keys,'outcome']);
                        }
                    }
                    $entry['idea'] = $idea;
                }
                return $entry;
            });
            if ($action === 'ideas') {
                $held = count(array_filter(array_column($data['conversations'], 'defer_until')));
                $active = count($data['conversations']) - $held;
                if ($feed!==null) {
                    if (!is_array($snapshot['observations']??null)) throw new UnexpectedValueException('missing_manager3_observations');
                    $active += count($snapshot['observations']);
                }
                if ($held > 100 || $active > 100) {
                    throw new UnexpectedValueException('invalid_manager3_page');
                }
                $data += self::pagination($snapshot, $active, $held);
                if (array_key_exists('backlog_total',$snapshot)) {
                    $backlog=$snapshot['backlog_total'];
                    if (!isset($data['ideas_total']) || !is_int($backlog) || $backlog<0 || $backlog>$data['ideas_total']) {
                        throw new UnexpectedValueException('invalid_manager3_backlog');
                    }
                    $today=max(0,$data['ideas_total']-$backlog-100*($data['ideas_page']-1));
                    foreach ($data['conversations'] as $index=>$entry) {
                        if (isset($entry['idea']['backlog'])!==($index>=$today && $index<$active)) {
                            throw new UnexpectedValueException('inconsistent_manager3_backlog');
                        }
                    }
                    $data['backlog_total']=$backlog;
                }
                if ($feed!==null) $data += self::feeds($snapshot, $data, $feed, $requested);
                if (array_key_exists('ideas_previous_revision',$snapshot)
                    && (!isset($snapshot['ideas_revision']) || ($data['ideas_page'] ?? 1)===1)) {
                    throw new UnexpectedValueException('invalid_manager3_revision');
                }
                foreach (['ideas_revision','ideas_previous_revision'] as $field) {
                    if (!array_key_exists($field,$snapshot)) continue;
                    if (!isset($data['ideas_page']) || !is_string($snapshot[$field])
                        || !preg_match('/\A[a-f0-9]{64}\z/D',$snapshot[$field])) {
                        throw new UnexpectedValueException('invalid_manager3_revision');
                    }
                    $data[$field]=$snapshot[$field];
                }
            }
            return [$data, null];
        }
        $data['conversation'] = self::fields($data['conversation'], ['id','project_key','channel','display_name']);
        $data['history'] = self::fields($data['history'], ['mode','has_more']);
        $data['messages'] = self::rows($data['messages'], self::message(...));
        if ($data['current_source_id'] !== null && !is_int($data['current_source_id'])) {
            throw new UnexpectedValueException('invalid_manager3_source');
        }
        if ($data['ghost_audit'] !== null) {
            $data['ghost_audit'] = self::fields($data['ghost_audit'], ['viewer_id','conversation_id','state',
                'draft','expires_at','latest_message_id','last_tourist_message_id'], ['ghost_id']);
            if (array_key_exists('ghost_id', $data['ghost_audit'])
                && (!is_string($data['ghost_audit']['ghost_id']) || !preg_match('/\A[a-f0-9]{64}\z/', $data['ghost_audit']['ghost_id']))) {
                throw new UnexpectedValueException('invalid_manager3_ghost_id');
            }
        }

        self::checkConversation($data);
        // Optional MAX system events participate in the digest, never the message ID sequence.
        if ($data['conversation']['channel'] === 'max' && !empty($snapshot['catalog_entries'])) {
            $data['catalog_entries'] = self::rows($snapshot['catalog_entries'], static function (array $row) use ($data) {
                if (($row['conversation_id'] ?? null) !== $data['conversation']['id']) {
                    throw new UnexpectedValueException('inconsistent_manager3_snapshot');
                }
                return self::fields($row, ['conversation_id','tvid','name','created_at']);
            });
        }

        // Preserve the digest of already open v1 tabs. Ghost may change independently.
        $transcript = $data;
        unset($transcript['ghost_audit'], $transcript['current_source_id']);
        $digest = hash('sha256', json_encode([$binding, $transcript],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if (hash_equals($digest, $previous)) {
            $data = ['ok'=>true, 'viewer_id'=>$data['viewer_id'], 'same_transcript'=>true,
                'current_source_id'=>$data['current_source_id'], 'ghost_audit'=>$data['ghost_audit']];
        }
        return [$data, $digest];
    }
}
