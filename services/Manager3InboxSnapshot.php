<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/Manager3InboxPriority.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerCustomerAvatarService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** Read-only Dialogues or paginated Ideas. No drafts or read receipts. */
final class Manager3InboxSnapshot
{
    public const DEFERRAL_SECONDS = 900;
    public const REVIEW_OUTCOMES = ['sent','waiting','booking','irrelevant','revisit'];

    public static function fromSession(string $csrf, bool $ideas=false, int $page=1, ?int $target=null,
        ?int $viewManager=null, ?string $feed=null): ?array
    {
        $sessionActor = Manager3ReadAccess::sessionActor($csrf);
        return $sessionActor ? self::read($sessionActor, null, $ideas, $page, $target, $viewManager, $feed) : null;
    }

    /** @param Closure():int $sessionActor Trusted session adapter, never request input. */
    public static function read(Closure $sessionActor, ?ManagerCustomerAvatarService $avatars=null,
        bool $ideas=false, int $page=1, ?int $target=null, ?int $viewManager=null, ?string $feed=null): ?array
    {
        try {
            if ($feed!==null && (!$ideas || $target!==null || !in_array($feed,['all','urgent','sale','watch','review'],true))) return null;
            ProjectAccessService::initializeReadOnly();
            $actor = $sessionActor();
            $pdo = ConversationDb::connection();
            if (!is_int($actor) || $pdo->inTransaction()) return null;
            $role = Manager3ReadAccess::role($actor);
            if ($role === null) return null;
            // A manager is a filter for the ranked read only. The session, viewer,
            // binding and checks on every unlocked wait belong to the administrator.
            if ($viewManager !== null) {
                if (!$ideas || $target !== null || $role !== 'admin') return null;
                require_once __DIR__.'/Manager3Perspective.php';
            }
            $allowed = static fn():bool => $viewManager === null
                ? !$pdo->inTransaction() && Manager3ReadAccess::role($actor) === $role
                : Manager3Perspective::allowed($pdo, $actor, $viewManager);

            // Check the unlocked session before reading any conversation and again after I/O.
            if ($sessionActor() !== $actor || !$allowed()) return null;
            $pagination = [];
            if ($ideas) {
                require_once __DIR__.'/Manager3IdeaFeed.php';
                $owner = $viewManager ?? $actor;
                $scope = $viewManager === null ? $role : 'manager';
                $start=static function(bool $retry) use ($sessionActor,$actor,$allowed):int {
                    if ($retry && ($sessionActor()!==$actor || !$allowed())) {
                        throw new RuntimeException('access_changed');
                    }
                    return time();
                };
                $visible = Manager3IdeaFeed::livePage($pdo,$owner,$scope,$page,$start,$now,$pagination,$feed);
                $watch=$pagination['watch_rows']??[];
                unset($pagination['watch_rows']);
                unset($pagination['lane_offsets']); // Private review cursors only.
                $cutoff = gmdate('Y-m-d H:i:s', $now);
                $more = $pagination['ideas_total'] > $pagination['ideas_page'] * 100;
            } else {
                $now = time();
                // A write rechecks one previously admitted Ideas turn, even
                // when it is outside the first page of Dialogues.
                $visible = $target === null ? self::page($pdo, $actor, $role, $now)
                    : self::batch($pdo, $actor, $role, $now, 0, [$target]);
                $more = count($visible) > 100;
                $visible = self::withDeferrals($pdo, $actor, $role, $visible, $now, false);
                $names = self::names($pdo, array_values(array_unique(array_column($visible, 'customer_id'))));
            }
            $portraits = ($avatars ?? new ManagerCustomerAvatarService())->cachedThumbnails($visible);
            // Revalidate the chosen page after the unlocked wait. Dialogue and
            // Ideas orderings differ but both recheck the exact selected turn.
            if ($sessionActor() !== $actor || !$allowed()) return null;
            if ($ideas) {
                if ($feed!==null) {
                    if ($watch!==Manager3SelfSearch::rows($pdo,$owner,$scope,$now)) throw new Manager3IdeaChanged();
                    if ($viewManager!==null && $watch) {
                        $admin=array_column(Manager3SelfSearch::rows($pdo,$actor,'admin',$now),null,'id');
                        foreach ($watch as $signal) if (($admin[$signal['id']]??null)!==$signal) return null;
                    }
                }
                if (!Manager3IdeaFeed::stillOpen($pdo, $visible, $owner, $scope, $cutoff)) return null;
                if ($viewManager !== null && ManagerConversationAccessPolicy::visibleRows($actor, $visible) !== $visible) return null;
            } elseif ($visible) {
                $fresh = self::batch($pdo, $actor, $role, $now, 0, array_column($visible,'id'));
                $fresh = self::withDeferrals($pdo, $actor, $role, $fresh, $now, false);
                $expected = array_column($visible, null, 'id');
                ksort($expected);
                if (array_column($fresh, null, 'id') !== $expected) return null;
            }
            if (!$allowed()) return null;
            $rows = [];
            if (!$ideas) {
                $today = (new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone(ManagerAvailabilityService::BUSINESS_TIMEZONE));
                $yesterday = $today->modify('-1 day')->setTime(0,0);
                $tomorrow = $today->modify('+1 day')->setTime(0,0);
                $visible = array_slice($visible, 0, 100);
            }
            foreach ($visible as $row) {
                $reason = $row['due'] !== null ? 'task_due' : ($row['manager_id'] === null ? 'unassigned' : 'recent');
                if ($ideas) {
                    $next = $row['idea_next'];
                    $turn = $row['turn'];
                    [$preview, $reply] = self::preview($row);
                    if ($turn === null && isset($row['idea_preview'])) $preview = mb_substr($row['idea_preview'],0,240,'UTF-8');
                    $name = $row['display_name'];
                } else {
                    if (!array_key_exists($row['customer_id'], $names)) return null;
                    $next = $row['next_action'];
                    $turn = $row['message_id'];
                    if ($target !== null && $turn !== $row['tail_id']) continue;
                    $preview = $row['preview'];
                    $name = $names[$row['customer_id']];
                }
                $entry = ['id'=>(int)$row['id'], 'project_key'=>'anytour', 'channel'=>$row['channel'],
                    'display_name'=>$name, 'last_preview_text'=>$preview, 'priority_reason'=>$reason, 'next_action'=>$next];
                if (!$ideas) {
                    $entry['queue_reason'] = $row['queue_reason'];
                    if ($row['since'] !== null) $entry['waiting_since'] = gmdate('Y-m-d\TH:i:s\Z', $row['since']);
                }
                // A legacy DATETIME has a calendar date, but its offset is unknown.
                $recorded = ConversationRecordClock::read($row['metadata_json']);
                if ($recorded !== null) $entry['recorded_at'] = gmdate('Y-m-d\TH:i:s\Z', $recorded);
                elseif (is_string($row['created_at'])) $entry['message_day'] = substr($row['created_at'], 0, 10);
                if ($row['due'] !== null) $entry['task_due_at'] = str_replace(' ', 'T', $row['due']).'Z';
                if ($ideas) {
                    $entry['idea'] = $row['idea'];
                    if (isset($row['review'])) {
                        if ($viewManager===null) $entry['review']=$row['review'];
                        elseif ($row['review']['until']) $entry['review']=['version'=>str_repeat('0',64)]+$row['review'];
                    }
                    if (isset($row['idea_lane'])) $entry['idea_lane']=$row['idea_lane'];
                    if (isset($row['sales_plan'],$row['idea_lane']) && empty($row['deferral']['defer_until'])
                        && in_array($row['idea_lane'],['sale','both'],true)) $entry['sales_plan']=$row['sales_plan'];
                    if (isset($row['offer_review_reason'])) $entry['offer_review_reason']=$row['offer_review_reason'];
                    if ($scope==='admin' && $next==='review' && !empty($row['idea']['backlog']) && !empty($row['delivery_check'])) {
                        $entry['delivery_check']=true;
                    }
                    // An interrupted turn can explain priority but cannot
                    // authorize a shortcut, draft or deferral.
                    if (isset($row['idea']['departure_soon'])) $turn=null;
                    if ($next === 'reply' && $reply && (int)$turn === (int)$row['message_id']) {
                        $entry['fresh_question'] = true;
                        $entry += $row['deferral'] ?? [];
                    }
                } else {
                    $recent = $recorded !== null ? $recorded >= $yesterday->getTimestamp() && $recorded <= $now
                        : $row['last_message_at'] >= $yesterday->format('Y-m-d H:i:s')
                            && $row['last_message_at'] < $tomorrow->format('Y-m-d H:i:s');
                    if ($recent && $next === 'reply' && $turn && $row['queue_reason'] !== 'courtesy') {
                        $entry['fresh_question'] = true;
                    }
                    if ($next === 'task' && $row['due'] >= gmdate('Y-m-d H:i:s',$now-86400)) $entry['fresh_deadline'] = true;
                    $entry += $row['deferral'] ?? [];
                }
                if ($next === 'reply' && (int)$turn > 0 && (int)$turn <= 9007199254740991) {
                    $entry['latest_message_id'] = (int)$turn;
                }
                if (isset($portraits[$entry['id']])) $entry['portrait']=$portraits[$entry['id']];
                $rows[]=$entry;
            }
            if ($viewManager !== null) $pagination['view_manager_id'] = $viewManager;
            return ['ok'=>true, 'viewer_id'=>$actor, 'has_more'=>$more, 'conversations'=>$rows] + $pagination;
        } catch (Manager3IdeaChanged $changed) {
            if (!isset($allowed) || !$allowed()) return null;
            throw $changed;
        } catch (PDOException $failure) {
            // A lock timeout or transaction retry is not a revoked session.
            // Only an already admitted Ideas read with fresh identity/role
            // confirmation may surface as temporarily unavailable (HTTP 503).
            if ($ideas && isset($allowed) && !$pdo->inTransaction()
                && in_array((int)($failure->errorInfo[1] ?? 0),[1205,1213,3024],true)
                && $sessionActor()===$actor && $allowed()) {
                throw new Manager3IdeaChanged();
            }
            return null;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Read preferences before truncating a ranked batch, without loading previews for the whole queue. */
    public static function withDeferrals(PDO $pdo, int $actor, string $role, array $ranked, int $now, bool $ideas=true): array
    {
        $positions = $ids = [];
        $reviews = false;
        foreach ($ranked as $i=>$row) {
            if ($row['manager_id'] === null || $row['due'] !== null) continue;
            if ($ideas && isset($row['review_key'])) {
                $reviews=true;
                $turn=$tail=$row['latest_message_id'];
            } elseif ($ideas) {
                if ($row['idea_next'] !== 'reply' || $row['task_id'] !== null || $row['urgent_signal']
                    || $row['idea']['reason'] === 'urgent' || isset($row['idea']['at'])) continue;
                $turn = $row['turn'];
                $tail = $row['latest_message_id'];
            } else {
                if ($row['next_action'] !== 'reply') continue;
                $turn = $row['message_id'];
                $tail = $row['tail_id'];
            }
            if ((int)$turn < 1 || (int)$turn > 9007199254740991 || (int)$turn !== (int)$tail) continue;
            $ids[] = $turn;
            $positions[$row['id']] = $i;
        }
        if (!$ids) return $ranked;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $columns = self::messageColumns($pdo);
        if ($reviews) $columns.=', (SELECT e.id FROM conversation_events e
            WHERE e.conversation_id=m.conversation_id ORDER BY e.id DESC LIMIT 1) AS review_event';
        // Ideas has already excluded every current task. Keep the legacy
        // fingerprint of the next visible deadline for the ordinary inbox.
        $owner = $role === 'manager' ? ' AND lt.assigned_manager_id=?' : '';
        $deadline = $ideas ? 'NULL' : "(SELECT MIN(lt.due_at_utc) FROM lead_tasks lt
            WHERE lt.conversation_id=m.conversation_id AND lt.status='open'$owner)";
        $args = !$ideas && $owner !== '' ? [$actor, $actor] : [$actor];
        try {
            // The private preference may predate the optional review_outcome
            // column. Read it in the same batch, without probing the schema.
            $preferences=$reviews ? 'd.*' : 'd.question_hash,d.revision,d.until_utc';
            $q = $pdo->prepare("SELECT m.conversation_id AS selected_id,$columns,$preferences,
                    $deadline AS next_deadline
                FROM messages m LEFT JOIN manager3_idea_deferrals d
                    ON d.manager_id=? AND d.conversation_id=m.conversation_id
                WHERE m.id IN ($marks)");
            $q->execute([...$args, ...$ids]);
            $messages = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02'
                || str_contains($error->getMessage(), 'no such table: manager3_idea_deferrals')) return $ranked;
            throw $error;
        }
        foreach ($messages as $message) {
            $i = $positions[$message['selected_id']] ?? null;
            $review=isset($ranked[$i]['review_key']);
            if ($i === null || (int)$ranked[$i][$review ? 'latest_message_id' : ($ideas ? 'turn' : 'message_id')] !== (int)$message['message_id']) {
                if ($ideas) throw new Manager3IdeaChanged();
                throw new RuntimeException('access_changed');
            }
            if (strlen($message['metadata_json'] ?? '') > 4096
                || (!isset($message['question_digest']) && !isset($message['question_body']))) continue;
            if ($review && ($message['sender_type']!=='manager' || $message['direction']!=='outbound')) continue;
            [, $fields] = self::deferral($actor, $role, $ranked[$i] + $message, $message, $now);
            if ($review) {
                $ranked[$i]['review']=$fields['review'];
                if ($fields['review']['until']) {
                    // Still reachable on the same paginated list, including for older readers.
                    $ranked[$i]['idea']=['action'=>'review','reason'=>'review','ghost'=>false,'backlog'=>true];
                    unset($ranked[$i]['idea_lane'],$ranked[$i]['offer_review_reason']);
                    $ranked[$i]['sort']=[21,$fields['review']['until'],(int)$ranked[$i]['id']];
                }
                continue;
            }
            $ranked[$i]['deferral'] = $fields;
        }
        return $ranked;
    }

    /** Shared with the locking read. Only SQLite fixtures hash long text in PHP. */
    public static function messageColumns(PDO $pdo): string
    {
        $digest = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'm.text AS question_body' : 'SHA2(m.text,256) AS question_digest';
        return "m.id AS message_id,m.created_at,m.direction,m.sender_type,m.channel AS message_channel,
            SUBSTR(m.metadata_json,1,4097) AS metadata_json,$digest";
    }

    /** The next seven daily Moscow openings, including the displayed one. */
    public static function reviewOpening(int $until,int $deadline): bool
    {
        return $until>=$deadline && $until<=$deadline+6*86400 && ($until-$deadline)%86400===0;
    }

    /** The outcome and date belong to this particular review only. */
    public static function planQuestion(string $question,string $outcome,int $until): string
    {
        return hash('sha256',"offer-plan-v1|$question|$outcome|$until");
    }

    /** @return array{string,array} Private durable fingerprint and a session-bound wire projection. */
    public static function deferral(int $actor, string $role, array $row, ?array $decision, int $now): array
    {
        // Eligible metadata is complete: preview() rejects anything over 4096 bytes.
        $digest = $row['question_digest'] ?? hash('sha256', $row['question_body']);
        $question = hash('sha256', json_encode(['manager3-question-v1', $actor, $role,
            $row['id'], $row['project_key'], $row['channel'], $row['manager_id'], $row['source_id'],
            $row['customer_id'], $row['customer_channel_id'], $row['message_id'], $row['message_channel'],
            $row['direction'], $row['sender_type'], $row['created_at'], $digest, $row['metadata_json'],
            $row['next_deadline']], JSON_THROW_ON_ERROR));
        $until = (int)($decision['until_utc'] ?? 0);
        $revision = (int)($decision['revision'] ?? 0);
        if (isset($row['review_key'])) {
            // A distinct purpose in the same personal preference slot. Bind the button
            // to the displayed opening time so a delayed click cannot buy another day.
            $opening=(new DateTimeImmutable('@'.$now))->setTimezone(new DateTimeZone(ManagerAvailabilityService::BUSINESS_TIMEZONE))
                ->setTime(ManagerAvailabilityService::WORKDAY_START_HOUR,0);
            $deadline=($opening->getTimestamp()>$now ? $opening : $opening->modify('+1 day'))->getTimestamp();
            $question=hash('sha256',json_encode(['offer-check-v1',$question,$row['review_key'],$row['review_event'],
                $row['lead_stage_key'],$row['lead_outcome']],JSON_THROW_ON_ERROR));
            $outcome=$decision['review_outcome']??null;
            if (in_array($outcome,self::REVIEW_OUTCOMES,true) && self::reviewOpening($until,$deadline)
                && self::planQuestion($question,$outcome,$until)===($decision['question_hash']??null)) {
                $version=hash_hmac('sha256',"manager3-plan-v1|$question|$revision|$deadline|$until|$outcome",session_id());
                return [$question,['review'=>compact('version','until','now','deadline','outcome')]];
            }
            if ($until!==$deadline || $question!==($decision['question_hash']??null)) $until=0;
            $version=hash_hmac('sha256',"manager3-check-v1|$question|$revision|$deadline|$until",session_id());
            return [$question,['review'=>compact('version','until','now','deadline')]];
        }
        if ($until <= $now || $until > $now + self::DEFERRAL_SECONDS
            || $question !== $decision['question_hash']) $until = 0;
        // Retain the revision after restore, expiration and a new question (no ABA).
        $version = hash_hmac('sha256', "manager3-idea-v1|$question|$revision|$until", session_id());
        return [$question, ['defer_version'=>$version, 'defer_until'=>$until, 'defer_now'=>$now]];
    }

    private const BATCH = 200;

    /** Scan by immutable ID. Retain one authorized batch and at most one page plus overflow. */
    private static function page(PDO $pdo,int $actor,string $role,int $now): array
    {
        $best = [];
        $cursor = 0;
        do {
            $batch = self::batch($pdo,$actor,$role,$now,$cursor,[],$last);
            $best = array_merge($best,$batch);
            usort($best, static function(array $left,array $right): int {
                $a = $left['sort'];
                $b = $right['sort'];
                return $a[0]===6 && $b[0]===6 ? $b <=> $a : $a <=> $b;
            });
            $best = array_slice($best,0,101);
            $cursor = $last;
        } while ($cursor!==null);
        return $best;
    }

    private static function batch(PDO $pdo,int $actor,string $role,int $now,int $cursor,array $ids,?int &$last=null): array
    {
        $open = Manager3ReadAccess::openPredicate($pdo);
        $args = [$cursor];
        if ($role==='manager') {
            $args[] = $actor;
            $open .= ' AND (c.manager_id IS NULL OR c.manager_id=?) AND '
                .RegionalRoutingScopeService::candidatePredicate($actor,'c',$args);
        }
        if ($ids) {
            $open .= ' AND c.id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
            array_push($args,...$ids);
        }
        $query = $pdo->prepare("SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                c.started_at,c.last_message_at,c.customer_channel_id,cc.external_user_id
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id
            LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            WHERE c.id>? AND $open ORDER BY c.id LIMIT ".self::BATCH);
        $query->execute($args);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        $last = count($rows)===self::BATCH ? (int)end($rows)['id'] : null;
        $allowed = ManagerConversationAccessPolicy::visibleRows($actor,$rows);
        if ($role==='admin' && count($allowed)!==count($rows)) throw new RuntimeException('access_changed');
        $signals = Manager3InboxPriority::evidence($pdo,$allowed,$actor,$role,$now);
        $ranked = [];
        foreach ($allowed as $row) {
            $work = $signals[$row['id']] ?? null;
            if (!$work || $work['manager_id']!==$row['manager_id'] || $work['status']!==$row['status']) {
                throw new RuntimeException('access_changed');
            }
            $row += $work;
            [$preview,$reply,$attachment] = self::preview($row);
            // Do not turn a renewed manager request into a reply to the
            // last *resolved* message. Keep the actual last preview in history.
            if ($row['needed'] && $row['input_id']<=$row['answered']) {
                $row['message_id']=null;
                $reply=$attachment=false;
            }
            if (isset($row['previous'])) {
                $prior = array_replace($row,$row['previous'],['version'=>null]);
                [$priorText,$priorReply,$priorFile] = self::preview($prior);
                if ($priorReply || $priorFile) {
                    $row=$prior;
                    [$preview,$reply,$attachment]=[$priorText,$priorReply,$priorFile];
                }
            }
            $row += Manager3InboxPriority::rank($row,$reply,$attachment,$now);
            $row['preview']=mb_substr($preview,0,240,'UTF-8');
            $ranked[]=$row;
        }
        return $ranked;
    }

    /** Resolve sensitive customer labels only on the chosen page. */
    private static function names(PDO $pdo,array $ids): array
    {
        if (!$ids) return [];
        $slots = implode(',',array_fill(0,count($ids),'?'));
        $query = $pdo->prepare("SELECT cu.id,COALESCE(cn.working_name,cu.display_name) AS display_name
            FROM customers cu LEFT JOIN manager_customer_names cn ON cn.customer_id=cu.id WHERE cu.id IN ($slots)");
        $query->execute($ids);
        return $query->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return array{string,bool,bool} Safe preview, reply candidate and attachment-only flag. */
    private static function preview(array $row): array
    {
        $raw = $row['metadata_json'];
        if ($raw !== null && strlen($raw)>4096) return ['', false, false];
        $metadata = $raw === null ? [] : json_decode($raw, true);
        if (!is_array($metadata)) return ['', false, false];
        $action = ManagerCallbackPresentationService::fromMessage($row, $metadata);
        if ($action) return [$action['label'], false, false];
        $text = (string)$row['text'];
        if ($row['sender_type']==='manager') $text = html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8');
        $attachments = $metadata['attachments'] ?? null;
        $customer = $row['direction']==='inbound' && $row['sender_type']==='customer'
            && ($metadata['type']??'message')==='message' && empty($metadata['is_bot']) && empty($metadata['is_deleted']);
        $empty = preg_match('/^\s*$/uD',$text)===1;
        if (is_array($attachments) && array_is_list($attachments) && ($empty || str_starts_with($text,'📎 '))) {
            foreach ($attachments as $file) {
                if (is_array($file) && in_array($file['type']??null,['image','video','audio','file'],true)) {
                    return [$empty ? 'Вложение' : $text, false, $customer];
                }
            }
        }
        // Never promote a service event or a recorder-generated attachment description.
        $reply = $customer
            && !($attachments && str_starts_with($text, '📎 '))
            && preg_match('/[\p{L}\p{N}]/u', $text) === 1
            && preg_match('~\A\s*/start(?:\s+\S+)?\s*\z~iu', $text) === 0;
        return [$text, $reply, false];
    }
}
