<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/ConversationRecordClock.php';
require_once __DIR__.'/ManagerCustomerAvatarService.php';
require_once __DIR__.'/ManagerCallbackPresentationService.php';

/** Read-only first page for either Dialogues or Ideas. No drafts or read receipts. */
final class Manager3InboxSnapshot
{
    public const DEFERRAL_SECONDS = 900;

    public static function fromSession(string $csrf, bool $ideas=false, ?int $target=null): ?array
    {
        $sessionActor = Manager3ReadAccess::sessionActor($csrf);
        return $sessionActor ? self::read($sessionActor, null, $ideas, $target) : null;
    }

    /** @param Closure():int $sessionActor Trusted session adapter, never request input. */
    public static function read(Closure $sessionActor, ?ManagerCustomerAvatarService $avatars=null,
        bool $ideas=false, ?int $target=null): ?array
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
            $cutoff = gmdate('Y-m-d H:i:s');
            if ($ideas) require_once __DIR__.'/Manager3IdeaFeed.php';
            $visible = $ideas ? Manager3IdeaFeed::page($pdo, $actor, $role, $cutoff)
                : self::page($pdo, $actor, $role, $cutoff, $target);
            $portraits=($avatars ?? new ManagerCustomerAvatarService())->cachedThumbnails($visible);
            $decisions = $ideas ? null : self::decisions($pdo, $actor, $visible);
            if ($sessionActor() !== $actor
                || $pdo->inTransaction()
                || ($ideas ? !Manager3IdeaFeed::stillOpen($pdo, $visible, $actor, $role, $cutoff)
                    : !self::stillOpen($pdo, $visible, $role === 'manager' ? $actor : null, $cutoff))
                || ($role === 'manager' && ManagerConversationAccessPolicy::visibleRows($actor, $visible) !== $visible)
                || Manager3ReadAccess::role($actor) !== $role) return null;
            // Deferred entries remain available for undo without displacing active work.
            $rows = [];
            $active = 0;
            $held = 0;
            $now = time();
            foreach ($visible as $row) {
                if ($ideas && !empty($row['deferral']['defer_until'])) {
                    if (++$held > 100) continue;
                } elseif (++$active > 100) continue;
                $reason = $row['due'] !== null ? 'task_due' : ($row['manager_id'] === null ? 'unassigned' : 'recent');
                [$preview, $reply] = self::preview($row);
                $next = $row['idea_next'] ?? match (true) {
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
                if ($row['due'] !== null) $entry['task_due_at'] = str_replace(' ', 'T', $row['due']).'Z';
                // Use the sanitized classification, never a button or service event.
                $turn = $ideas ? $row['turn'] : $row['message_id'];
                if ($ideas) {
                    $entry['idea'] = $row['idea'];
                    // A handoff confirmation may follow the customer input. Its
                    // preview must never be treated as the customer's question.
                    if ($next === 'reply' && $reply && (int)$turn === (int)$row['message_id']) {
                        $entry['fresh_question'] = true;
                        $entry += $row['deferral'] ?? [];
                    }
                } elseif ((int)$row['activity_band'] === 0 && $reply) $entry['fresh_question'] = true;
                elseif ((int)$row['activity_band'] === 1) $entry['fresh_deadline'] = true;
                // An identical question sent again is a new turn. No extra query.
                if ($next === 'reply' && (int)$turn > 0 && (int)$turn <= 9007199254740991) {
                    $entry['latest_message_id'] = (int)$turn;
                    if ($reason === 'recent' && $decisions !== null) {
                        [, $fields] = self::deferral($actor, $role, $row, $decisions[$entry['id']] ?? null, $now);
                        $entry += $fields;
                    }
                }
                if (isset($portraits[$entry['id']])) $entry['portrait']=$portraits[$entry['id']];
                $rows[]=$entry;
            }
            return ['ok'=>true, 'viewer_id'=>$actor, 'has_more'=>$active>100, 'conversations'=>$rows];
        } catch (Manager3IdeaChanged $changed) {
            if (Manager3ReadAccess::role($actor) !== $role) return null;
            throw $changed;
        } catch (Throwable $ignored) {
            return null;
        }
    }

    /** Read preferences before truncating a ranked batch, without loading previews for the whole queue. */
    public static function withDeferrals(PDO $pdo, int $actor, string $role, array $ranked, int $now): array
    {
        $ids = [];
        foreach ($ranked as $row) {
            if ($row['idea_next'] === 'reply' && $row['manager_id'] !== null && $row['task_id'] === null
                && !$row['urgent_signal'] && $row['idea']['reason'] !== 'urgent' && !isset($row['idea']['at'])
                && (int)$row['turn'] > 0 && (int)$row['turn'] <= 9007199254740991
                && (int)$row['turn'] === (int)$row['latest_message_id']) $ids[] = $row['turn'];
        }
        if (!$ids) return $ranked;
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $columns = self::messageColumns($pdo);
        try {
            $q = $pdo->prepare("SELECT m.conversation_id,$columns,d.question_hash,d.revision,d.until_utc
                FROM messages m LEFT JOIN manager3_idea_deferrals d
                    ON d.manager_id=? AND d.conversation_id=m.conversation_id
                WHERE m.id IN ($marks)");
            $q->execute([$actor, ...$ids]);
            $messages = $q->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if (self::unmigrated($error)) return $ranked;
            throw $error;
        }
        $index = array_flip(array_column($ranked, 'id'));
        foreach ($messages as $message) {
            $i = $index[$message['conversation_id']] ?? null;
            if ($i === null || (int)$ranked[$i]['turn'] !== (int)$message['message_id']) throw new Manager3IdeaChanged();
            if (strlen($message['metadata_json'] ?? '') > 4096
                || (!isset($message['question_digest']) && !isset($message['question_body']))) continue;
            [, $fields] = self::deferral($actor, $role,
                $ranked[$i] + $message + ['next_deadline'=>null], $message, $now);
            $ranked[$i]['deferral'] = $fields;
        }
        return $ranked;
    }

    private static function unmigrated(PDOException $error): bool
    {
        return $error->getCode() === '42S02'
            || str_contains($error->getMessage(), 'no such table: manager3_idea_deferrals');
    }

    /** One optional read per page. Never create or expire preferences on a read. */
    private static function decisions(PDO $pdo, int $actor, array $page): ?array
    {
        $ids = array_column(array_slice($page, 0, 100), 'id');
        if (!$ids) return [];
        $marks = implode(',', array_fill(0, count($ids), '?'));
        try {
            $q = $pdo->prepare("SELECT conversation_id,question_hash,revision,until_utc
                FROM manager3_idea_deferrals WHERE manager_id=? AND conversation_id IN ($marks)");
            $q->execute([$actor, ...$ids]);
            return array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'conversation_id');
        } catch (PDOException $error) {
            // An APP upgrade may precede the additive migration.
            if (self::unmigrated($error)) return null;
            throw $error;
        }
    }

    /** Shared with the locking read. Only SQLite fixtures hash long text in PHP. */
    public static function messageColumns(PDO $pdo): string
    {
        $digest = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? 'm.text AS question_body' : 'SHA2(m.text,256) AS question_digest';
        return "m.id AS message_id,m.created_at,m.direction,m.sender_type,m.channel AS message_channel,
            SUBSTR(m.metadata_json,1,4097) AS metadata_json,$digest";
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
        if ($until <= $now || $until > $now + self::DEFERRAL_SECONDS
            || $question !== $decision['question_hash']) $until = 0;
        // Retain the revision after restore, expiration and a new question (no ABA).
        $revision = (int)($decision['revision'] ?? 0);
        $version = hash_hmac('sha256', "manager3-idea-v1|$question|$revision|$until", session_id());
        return [$question, ['defer_version'=>$version, 'defer_until'=>$until, 'defer_now'=>$now]];
    }

    private static function page(PDO $pdo, int $actor, string $role, string $cutoff, ?int $target): array
    {
        // Customer existence affects eligibility. Only resolve the optional working
        // name and last message for the ranked page, including its overflow row.
        // Use one snapshot for task state, overflow and content. Activity is not wait time.
        $open = Manager3ReadAccess::openPredicate($pdo);
        $message = self::messageColumns($pdo);
        $deadlineOwner = $role === 'manager' ? ' AND lt.assigned_manager_id=c.manager_id' : '';
        $taskOwner = '';
        $params = [];
        if ($role === 'manager') {
            // Restrict both the work and the conversation before ranking.
            $taskOwner = ' AND assigned_manager_id=?';
            $params = [$actor, $actor];
            $open .= ' AND (c.manager_id IS NULL OR c.manager_id=?) AND '
                .RegionalRoutingScopeService::candidatePredicate($actor, 'c', $params);
        }
        if ($target !== null) {
            $open .= ' AND c.id=?';
            $params[] = $target;
        }
        $order = "activity_band, CASE WHEN due IS NOT NULL THEN 0 WHEN c.manager_id IS NULL THEN 1 ELSE 2 END,
            due DESC, CASE WHEN c.manager_id IS NULL THEN c.started_at END,
            COALESCE(c.last_message_at,c.started_at) DESC, c.id DESC";
        $sql = "SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                c.started_at,c.last_message_at,c.due,c.customer_channel_id,cc.external_user_id,COALESCE(cn.working_name,c.display_name) AS display_name,
                c.activity_band,$message,SUBSTR(m.text,1,240) AS text,
                (SELECT MIN(lt.due_at_utc) FROM lead_tasks lt WHERE lt.conversation_id=c.id
                    AND lt.status='open'$deadlineOwner) AS next_deadline
            FROM (
                SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                    c.started_at,c.last_message_at,t.due,c.customer_channel_id,cu.display_name,
                    CASE WHEN c.last_message_at >= ? AND c.last_message_at < ? AND
                        (SELECT CASE WHEN x.direction='inbound' AND x.sender_type='customer' THEN 1 ELSE 0 END
                         FROM messages x WHERE x.conversation_id=c.id ORDER BY x.id DESC LIMIT 1)=1 THEN 0
                        WHEN t.due >= ? THEN 1 ELSE 2 END AS activity_band
                FROM conversations c JOIN customers cu ON cu.id=c.customer_id
                LEFT JOIN (SELECT conversation_id, MIN(due_at_utc) AS due FROM lead_tasks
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
            $today->modify('+1 day')->format('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s',time()-86400),$cutoff, ...$params];
        $visible = [];
        // A group filter can leave an entire candidate page invisible.
        // Only authorized rows count toward the page and its overflow flag.
        for ($offset = 0; ; $offset += 101) {
            $q = $pdo->prepare(str_replace('__OFFSET__', (string)$offset, $sql));
            $q->execute($args);
            $rows = $q->fetchAll(PDO::FETCH_ASSOC);
            $allowed = ManagerConversationAccessPolicy::visibleRows($actor, $rows);
            if ($role === 'admin' && count($allowed) !== count($rows)) throw new RuntimeException('access_changed');
            foreach ($allowed as $row) {
                $visible[$row['id']] = $row;
                if (count($visible) === 101) break 2;
            }
            if (count($rows) < 101) break;
        }
        return array_values($visible);
    }

    /** A reassignment, closure or change of customer during the read invalidates this page. */
    private static function stillOpen(PDO $pdo, array $page, ?int $owner, string $cutoff): bool
    {
        if (!$page) return true;
        $ids = array_column($page, 'id');
        $params = implode(',', array_fill(0, count($ids), '?'));
        // Tasks can be reassigned independently of the conversation. Compare
        // the same deadline at the original cutoff in the final read.
        $due = $owner === null ? '' : ", (SELECT MIN(lt.due_at_utc) FROM lead_tasks lt
            WHERE lt.conversation_id=c.id AND lt.assigned_manager_id=? AND lt.status='open'
                AND lt.due_at_utc<=?) AS due";
        $q = $pdo->prepare("SELECT c.id,c.customer_id,c.manager_id,c.source_id,c.channel,c.status,c.started_at,c.last_message_at,
                c.customer_channel_id,cc.external_user_id$due
            FROM conversations c LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel WHERE c.id IN ($params) AND ".Manager3ReadAccess::openPredicate($pdo));
        $q->execute($owner === null ? $ids : [$owner, $cutoff, ...$ids]);
        $fresh = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        foreach ($page as $row) {
            $now = $fresh[$row['id']] ?? null;
            if (!$now) return false;
            foreach ($now as $field=>$value) {
                if ($row[$field] !== $value) return false;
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
