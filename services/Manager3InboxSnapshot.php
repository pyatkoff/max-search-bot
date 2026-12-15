<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerCustomerAvatarService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** One ranked, read-only first page. No personal filters, tickets, drafts or read receipts. */
final class Manager3InboxSnapshot
{
    public static function fromSession(string $csrf): ?array
    {
        $sessionActor = Manager3ReadAccess::sessionActor($csrf);
        return $sessionActor ? self::read($sessionActor) : null;
    }

    /** @param Closure():int $sessionActor Trusted session adapter, never request input. */
    public static function read(Closure $sessionActor, ?ManagerCustomerAvatarService $avatars=null): ?array
    {
        try {
            ProjectAccessService::initializeReadOnly();
            $actor = $sessionActor();
            $pdo = ConversationDb::connection();
            if (!is_int($actor) || $pdo->inTransaction()) return null;
            $role = Manager3ReadAccess::role($actor);
            if ($role === null) return null;

            // Check the unlocked session before reading any conversation and again after I/O.
            if ($sessionActor() !== $actor || $pdo->inTransaction() || Manager3ReadAccess::role($actor) !== $role) return null;
            $now = time();
            $cutoff = gmdate('Y-m-d H:i:s', $now);
            $recent = gmdate('Y-m-d H:i:s', $now - 86400);
            $visible = self::page($pdo, $actor, $role, $cutoff, $recent);
            $portraits=($avatars ?? new ManagerCustomerAvatarService())->cachedThumbnails($visible);
            if ($sessionActor() !== $actor
                || $pdo->inTransaction() || !self::stillOpen($pdo, $visible, $role === 'manager' ? $actor : null, $cutoff)
                || ($role === 'manager' && ManagerConversationAccessPolicy::visibleRows($actor, $visible) !== $visible)
                || Manager3ReadAccess::role($actor) !== $role) return null;
            // Keep the original dialogue order. Ideas ranks this same admitted page locally.
            $rows = [];
            foreach (array_slice($visible, 0, 100) as $row) {
                $reason = $row['due'] !== null ? 'task_due' : ($row['manager_id'] === null ? 'unassigned' : 'recent');
                [$preview, $reply] = self::preview($row);
                $next = match (true) {
                    $reason === 'task_due' => 'task',
                    $reply => 'reply',
                    $reason === 'unassigned' => 'assign',
                    default => 'review',
                };
                $entry = ['id'=>(int)$row['id'], 'project_key'=>'anytour', 'channel'=>$row['channel'],
                    'display_name'=>$row['display_name'], 'last_preview_text'=>$preview,
                    'priority_reason'=>$reason, 'next_action'=>$next];
                // A legacy DATETIME has a calendar date, but its offset is unknown.
                $recorded = ConversationRecordClock::read($row['metadata_json']);
                if ($recorded !== null) $entry['recorded_at'] = gmdate('Y-m-d\TH:i:s\Z', $recorded);
                elseif (is_string($row['created_at'])) $entry['message_day'] = substr($row['created_at'], 0, 10);
                if ($row['due'] !== null) {
                    $entry['task_due_at'] = $row['tasks'][0]['due_at'];
                    $entry['due_tasks'] = $row['tasks'];
                    $entry['due_count'] = $row['task_count'];
                }
                // Use the sanitized classification, never a button or service event.
                if ((int)$row['activity_band'] === 0 && $reply) $entry['fresh_question'] = true;
                // The same dialogue may have both a new message and a deadline.
                if ($row['due'] !== null && $row['due'] >= $recent) $entry['fresh_deadline'] = true;
                // An identical question sent again is a new turn. No extra query.
                if ($next === 'reply' && (int)$row['message_id'] > 0 && (int)$row['message_id'] <= 9007199254740991) {
                    $entry['latest_message_id'] = (int)$row['message_id'];
                }
                if (isset($portraits[$entry['id']])) $entry['portrait']=$portraits[$entry['id']];
                $rows[]=$entry;
            }
            return ['ok'=>true, 'viewer_id'=>$actor, 'has_more'=>count($visible)>100, 'conversations'=>$rows];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    private static function page(PDO $pdo, int $actor, string $role, string $cutoff, string $recent): array
    {
        // Customer existence affects eligibility. Only resolve the optional working
        // name and last message for the ranked page, including its overflow row.
        // Use one snapshot for task state, overflow and content. Activity is not wait time.
        $open = Manager3ReadAccess::openPredicate($pdo);
        $taskOwner = '';
        $params = [];
        if ($role === 'manager') {
            // Restrict both the work and the conversation before ranking.
            $taskOwner = ' AND assigned_manager_id=?';
            $params = [$actor, $actor];
            $open .= ' AND (c.manager_id IS NULL OR c.manager_id=?) AND '
                .RegionalRoutingScopeService::candidatePredicate($actor, 'c', $params);
        }
        $order = "activity_band, CASE WHEN due IS NOT NULL THEN 0 WHEN c.manager_id IS NULL THEN 1 ELSE 2 END,
            due DESC, CASE WHEN c.manager_id IS NULL THEN c.started_at END,
            COALESCE(c.last_message_at,c.started_at) DESC, c.id DESC";
        $sql = "SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                c.started_at,c.last_message_at,c.due,c.customer_channel_id,cc.external_user_id,COALESCE(cn.working_name,c.display_name) AS display_name,
                c.activity_band, m.id AS message_id,m.created_at,m.direction,m.sender_type,SUBSTR(m.text,1,240) AS text,
                SUBSTR(m.metadata_json,1,4097) AS metadata_json
            FROM (
                SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                    c.started_at,c.last_message_at,t.due,c.customer_channel_id,cu.display_name,
                    CASE WHEN c.last_message_at >= ? AND c.last_message_at < ? AND
                        (SELECT CASE WHEN x.direction='inbound' AND x.sender_type='customer' THEN 1 ELSE 0 END
                         FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1)=1 THEN 0
                        WHEN t.due >= ? THEN 1 ELSE 2 END AS activity_band
                FROM conversations c JOIN customers cu ON cu.id=c.customer_id
                LEFT JOIN (SELECT conversation_id, MAX(due_at_utc) AS due FROM lead_tasks
                    WHERE status='open' AND due_at_utc<=?$taskOwner GROUP BY conversation_id) t ON t.conversation_id=c.id
                WHERE $open ORDER BY $order LIMIT 101 OFFSET __OFFSET__
            ) c
            LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            LEFT JOIN manager_customer_names cn ON cn.customer_id=c.customer_id
            LEFT JOIN messages m ON m.id=(SELECT lm.id FROM messages lm
                WHERE lm.conversation_id=c.id ORDER BY lm.id DESC LIMIT 1)
            ORDER BY $order";
        // Rank before LIMIT so a backlog of old tasks cannot crowd out today's
        // incoming questions. Compare calendar days, never infer UTC wait times.
        $today = new DateTimeImmutable('today', new DateTimeZone('Europe/Moscow'));
        $args = [$today->modify('-1 day')->format('Y-m-d H:i:s'),
            $today->modify('+1 day')->format('Y-m-d H:i:s'),$recent,$cutoff, ...$params];
        // SQL knows the direction but not whether the last turn is a real
        // question. Keep bounded candidates until no later band can displace
        // a row. Rank only admitted messages, before loading portraits/tasks.
        $visible = [];
        $buckets = [[], [], []];
        // A group filter can leave an entire candidate page invisible.
        // Only authorized rows count toward the page and its overflow flag.
        for ($offset = 0; ; $offset += 101) {
            $q = $pdo->prepare(str_replace('__OFFSET__', (string)$offset, $sql));
            $q->execute($args);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $allowed = ManagerConversationAccessPolicy::visibleRows($actor, $rows);
            if ($role === 'admin' && count($allowed) !== count($rows)) throw new RuntimeException('access_changed');
            foreach ($allowed as $row) {
                $id = $row['id'];
                if (isset($visible[$id])) continue;
                $rank = self::pageRank($row, $recent);
                if (count($buckets[$rank]) < 101) {
                    $visible[$id] = $row;
                    $buckets[$rank][$id] = true;
                }
            }
            if (count($rows) < 101) break;
            if (count($visible) < 101) continue;
            // Only the SQL band bounds what can follow, even if the end
            // of this batch was invisible to the manager.
            $band = (int)$rows[array_key_last($rows)]['activity_band'];
            if (count($buckets[0]) >= 100 || $band === 2
                || ($band === 1 && count($buckets[0]) + count($buckets[1]) >= 100)) break;
        }
        if (count($visible) <= 100) return array_values($visible);
        // Preserve dialogue order within the selected set. Keep the overflow
        // witness separate so restoring that order cannot hide the last winner.
        $ids = array_keys($buckets[0] + $buckets[1] + $buckets[2]);
        $page = array_intersect_key($visible, array_flip(array_slice($ids, 0, 100)));
        $page[] = $visible[$ids[100]];
        return array_values($page);
    }

    private static function pageRank(array $row, string $recent): int
    {
        if ((int)$row['activity_band'] === 0) {
            [$text, $reply] = self::preview($row);
            // Match thanksOnly in Manager3. A follow-up question is a new
            // request. A courtesy alone must not outrank today's commitments.
            $normalized = preg_replace('/[ \t\x{a0}\x{2009}\x{202f}]+/u', ' ', $text);
            $thanks = preg_match('/\A\s*(?:спасибо(?: большое)?|большое спасибо|благодарю|и вам)[!.… ]*\s*\z/iu', $normalized ?? '');
            if ($reply && !$thanks) return 0;
        }
        return $row['due'] !== null && $row['due'] >= $recent ? 1 : 2;
    }

    /** A reassignment, closure or change of customer during the read invalidates this page. */
    private static function stillOpen(PDO $pdo, array &$page, ?int $owner, string $cutoff): bool
    {
        if (!$page) return true;
        $ids = array_column($page, 'id');
        $params = implode(',', array_fill(0, count($ids), '?'));
        // One final read, at most one result row per admitted conversation.
        // Ordered scalar lookups work without window functions. Use the exact
        // same assignee, cutoff and open state for the count and all three IDs.
        $scope = "lt.conversation_id=c.id AND lt.status='open' AND lt.due_at_utc<=?";
        $bind = [$cutoff];
        if ($owner !== null) {
            $scope .= ' AND lt.assigned_manager_id=?';
            $bind[] = $owner;
        }
        $latest = "SELECT lt.id FROM lead_tasks lt WHERE $scope ORDER BY lt.due_at_utc DESC,lt.id DESC LIMIT 1";
        $oldest = "SELECT lt.id FROM lead_tasks lt WHERE $scope ORDER BY lt.due_at_utc ASC,lt.id ASC LIMIT 1";
        $q = $pdo->prepare("SELECT c.id,c.customer_id,c.manager_id,c.source_id,c.channel,c.status,c.started_at,c.last_message_at,
                c.customer_channel_id,cc.external_user_id,
                CASE WHEN recent.id IS NULL THEN 0 WHEN prior_task.id IS NULL THEN 1
                    ELSE (SELECT COUNT(*) FROM lead_tasks lt WHERE $scope) END AS task_count,
                recent.due_at_utc AS due,recent.title AS latest_title,
                prior_task.due_at_utc AS second_due,prior_task.title AS second_title,
                earliest.due_at_utc AS oldest_due,earliest.title AS oldest_title
            FROM conversations c LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            LEFT JOIN lead_tasks recent ON recent.id=($latest)
            LEFT JOIN lead_tasks prior_task ON prior_task.id=CASE WHEN recent.id IS NOT NULL THEN ($latest OFFSET 1) END
            LEFT JOIN lead_tasks earliest ON earliest.id=CASE WHEN prior_task.id IS NOT NULL THEN ($oldest) END
            WHERE c.id IN ($params) AND ".Manager3ReadAccess::openPredicate($pdo));
        $q->execute([...$bind, ...$bind, ...$bind, ...$bind, ...$ids]);
        $fresh = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        foreach ($page as $index=>$row) {
            $now = $fresh[$row['id']] ?? null;
            if (!$now) return false;
            $count = (int)$now['task_count'];
            $titles = [$now['latest_title'], $now['second_title'], $now['oldest_title']];
            $deadlines = [$now['due'], $now['second_due'], $now['oldest_due']];
            unset($now['task_count'], $now['latest_title'], $now['second_title'], $now['oldest_title'], $now['second_due'], $now['oldest_due']);
            foreach ($now as $field=>$value) {
                if ($row[$field] !== $value) return false;
            }
            if ($count === 0) continue;
            $page[$index]['task_count'] = $count;
            // For one or two tasks the oldest is already in the leading pair.
            for ($i=0; $i<min(3, $count); $i++) {
                if ($deadlines[$i] === null) return false;
                $page[$index]['tasks'][] = [
                    'title'=>(string)$titles[$i],
                    'due_at'=>str_replace(' ', 'T', $deadlines[$i]).'Z',
                ];
            }
        }
        return true;
    }

    /** @return array{string,bool} Safe preview and whether the last row is a customer text to answer. */
    private static function preview(array $row): array
    {
        $raw = $row['metadata_json'];
        if ($raw !== null && strlen($raw)>4096) return ['', false];
        $metadata = $raw === null ? [] : json_decode($raw, true);
        if (!is_array($metadata)) return ['', false];
        $action = ManagerCallbackPresentationService::fromMessage($row, $metadata);
        if ($action) return [$action['label'], false];
        $text = (string)$row['text'];
        if ($row['sender_type']==='manager') $text = html_entity_decode($text, ENT_QUOTES|ENT_HTML5, 'UTF-8');
        $attachments = $metadata['attachments'] ?? null;
        if (is_array($attachments) && array_is_list($attachments) && preg_match('/^\s*$/uD', $text)) {
            foreach ($attachments as $file) {
                if (is_array($file) && in_array($file['type'] ?? null, ['image','video','audio','file'], true)) return ['Вложение', false];
            }
        }
        // Never promote a service event or a recorder-generated attachment description.
        $reply = $row['direction'] === 'inbound' && $row['sender_type'] === 'customer'
            && ($metadata['type'] ?? 'message') === 'message'
            && empty($metadata['is_bot']) && empty($metadata['is_deleted'])
            && !($attachments && str_starts_with($text, '📎 '))
            && preg_match('/[\p{L}\p{N}]/u', $text) === 1
            && preg_match('~\A\s*/start(?:\s+\S+)?\s*\z~iu', $text) === 0;
        return [$text, $reply];
    }
}
