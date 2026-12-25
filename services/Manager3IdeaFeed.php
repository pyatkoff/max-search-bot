<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
require_once __DIR__.'/Manager3IdeaObligations.php';
require_once __DIR__.'/Manager3IdeaSignals.php';
require_once __DIR__.'/Manager3IdeaReminders.php';

/** A concurrent edit is transient. It must not revoke the current chat's session. */
final class Manager3IdeaChanged extends RuntimeException {}

/** Read-time projection only. Neither generating nor accepting a draft resolves a turn. */
final class Manager3IdeaFeed
{
    private const BATCH = 200;
    private const SOON = 15 * 60;
    private const WAIT_RISK = 5 * 60;

    /** Keep one action and a private, deterministic sort key, never a cumulative customer score. */
    public static function rank(array $row, array $work, ?array $input, int $now, ?int $valueRub=null): ?array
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
                $valueRub = null;
            }
            if (isset($input['input_at']) && $since !== null && $since <= $at) $since = $input['input_at'];
            $task = false;
            $at = $due = null;
            $work['promise'] = false;
        }
        $sol = $pending ? ($input['sol'] ?? null) : null;
        $code = $sol['reason_code'] ?? '';
        $action = $pending ? ($input['next_action'] ?? null) : null;
        $support = $pending && ($code === 'support' || ($input['support'] ?? false));
        $urgent = $support || $code === 'urgent' || ($sol['priority'] ?? '') === 'high';
        $booking = $pending && !$support && ($code === 'booking' || ($input['ready_to_book'] ?? false));
        $olderQuestion = $since !== null && $since < ($input['input_at'] ?? 0);
        $review = !$support && ($action === 'no_contact' || (($input['courtesy'] ?? false) && !$olderQuestion));
        $dueNow = $at !== null && $at <= $now;
        $soon = !$dueNow && $at !== null && $at <= $now + self::SOON;
        // A later commitment never hides a new question. A thank-you cannot complete it.
        // Historical housekeeping cannot fill the whole page ahead of a live request.
        $backlog = $dueNow && $at < $now - Manager3IdeaObligations::ACTIVE_OVERDUE;
        $useTask = $task && (!$pending || $review || (!$booking && !$support
            && (($dueNow && !$backlog) || ($soon && !$urgent))));
        $ghost = $pending && !$review && $assigned && ($input['ghost_ready'] ?? false);
        $turn = $pending ? ($input['input_id'] ?? null) : null;
        $first = !empty($row['first_reply']) && ($turn !== null || !$assigned);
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
                $support => 0, $booking => 1, $urgent => 3,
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
                $ghost && in_array($action, ['clarify','check_offer','prepare_selection'], true) => $action,
                $turn === null => 'review',
                default => 'reply',
            };
        }
        $idea = ['action'=>$what, 'reason'=>$why, 'ghost'=>$ghost];
        if ($at !== null) $idea['at'] = gmdate('Y-m-d\TH:i:s\Z', $at);
        if ($since !== null) $idea['since'] = gmdate('Y-m-d\TH:i:s\Z', $since);

        // Commercial work uses expected commission BEFORE wait time. No
        // monetary override of emergencies, promises or the five-minute guard.
        $commercial = in_array($band,[1,5,6],true);
        if ($commercial && $valueRub !== null) $idea['profit'] = true;
        $key = [$band, $commercial ? -($valueRub ?? 0) : 0,
            $useTask ? ($at ?? PHP_INT_MAX) : ($since ?? PHP_INT_MAX), $first ? 0 : 1,
            $backlog && !$useTask ? PHP_INT_MAX : ($at ?? PHP_INT_MAX), $work['promise'] ? 0 : 1,
            ($sol['priority'] ?? null) === 'low' ? 1 : 0,
            $ghost ? 0 : 1, (int)$row['id']];
        return ['idea'=>$idea, 'idea_next'=>$next, 'turn'=>$turn, 'due'=>$dueNow ? $due : null,
            'task_id'=>$work['task_id'], 'sort'=>$key];
    }

    /** Keyset scan. Keep at most one batch and the best page plus one overflow row. */
    public static function page(PDO $pdo, int $actor, string $role, string $cutoff): array
    {
        $now = strtotime($cutoff.' UTC');
        $best = $deferred = [];
        $cursor = 0;
        do {
            $rows = self::candidates($pdo, $actor, $role, $cursor);
            if (!$rows) break;
            $cursor = (int)end($rows)['id'];
            $allowed = ManagerConversationAccessPolicy::visibleRows($actor, $rows);
            if ($role === 'admin' && count($allowed) !== count($rows)) throw new RuntimeException('access_changed');
            foreach (self::ranked($pdo, $actor, $role, $allowed, $now) as $entry) {
                if (!empty($entry['deferral']['defer_until'])) $deferred[] = $entry;
                else $best[] = $entry;
            }
            // A personal timer never occupies a slot in the active queue.
            if ($deferred) {
                usort($deferred, static fn(array $a, array $b) =>
                    ($a['deferral']['defer_until'] <=> $b['deferral']['defer_until']) ?: ($a['id'] <=> $b['id']));
                $deferred = array_slice($deferred, 0, 100);
            }
            // PHP compares array lengths first. Calendar reminders have fewer
            // tie breakers, so compare the common priority before the rest.
            usort($best, static fn(array $a, array $b) =>
                ($a['sort'][0] <=> $b['sort'][0]) ?: ($a['sort'] <=> $b['sort']));
            $best = array_slice($best, 0, 101);
        } while (count($rows) === self::BATCH);

        return self::details($pdo, array_merge($best, $deferred));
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

    private static function candidates(PDO $pdo, int $actor, string $role, int $cursor, array $ids=[]): array
    {
        $where = Manager3ReadAccess::openPredicate($pdo);
        $params = [$cursor];
        if ($role === 'manager') {
            $params[] = $actor;
            $where .= ' AND (c.manager_id IS NULL OR c.manager_id=?) AND '
                .RegionalRoutingScopeService::candidatePredicate($actor, 'c', $params);
        }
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

    private static function ranked(PDO $pdo, int $actor, string $role, array $rows, int $now): array
    {
        if (!$rows) return [];
        $work = Manager3IdeaObligations::read($pdo, $actor, $role, $rows, $now);
        $pending = array_filter($rows, static fn(array $row) => $work[$row['id']]['needed'] ?? false);
        $inputs = $pending ? Manager3IdeaSignals::read($pdo, $actor, array_values($pending), $role) : [];
        $inputs += Manager3IdeaSignals::interrupted($pdo, array_filter($pending,
            static fn(array $row)=>!isset($inputs[$row['id']])));
        require_once __DIR__.'/Manager3IdeaValue.php';
        $values = Manager3IdeaValue::read($pdo, $pending, $inputs, $now);
        $reminders = Manager3IdeaReminders::read($pdo, $actor, $rows, $work, $now);
        $ranked = [];
        foreach ($rows as $row) {
            $id = $row['id'];
            if (!isset($work[$id])) throw new Manager3IdeaChanged();
            $entry = self::rank($row, $work[$id], $inputs[$id] ?? null, $now, $values[$id] ?? null) ?? $reminders[$id] ?? null;
            if ($entry !== null) {
                $entry['urgent_signal'] = Manager3IdeaSignals::blocksDeferral($inputs[$id]['sol'] ?? null);
                $ranked[] = $row + $entry;
            }
        }
        require_once __DIR__.'/Manager3InboxSnapshot.php';
        return Manager3InboxSnapshot::withDeferrals($pdo, $actor, $role, $ranked, $now);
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
        $ranked = self::ranked($pdo, $actor, $role, $rows, strtotime($cutoff.' UTC'));
        $fresh = array_column(self::details($pdo, $ranked), null, 'id');
        foreach ($page as $row) {
            $now = $fresh[$row['id']] ?? null;
            if ($now && $row['external_user_id'] !== $now['external_user_id']) return false;
            if ($row !== $now) throw new Manager3IdeaChanged();
        }
        return true;
    }
}
