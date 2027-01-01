<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadApp.php';
require_once __DIR__.'/Manager3InboxSnapshot.php';
require_once __DIR__.'/Manager3IdeaSignals.php';

/** Personal Ideas preference. The dialogue, messages and tasks are only read. */
final class Manager3IdeaDeferral
{
    public static function change(Closure $start, string $csrf, string $binding, int $id,
        string $action, string $version, ?string $outcome=null, ?int $opening=null): array
    {
        // The ranked Ideas turn may be outside the first page of Dialogues.
        // Apply the inbox predicates and classifier to that one conversation.
        $inbox = (new Manager3ReadHost($start))->connect()->inbox($csrf, $binding, $id);
        $actor = $inbox['viewer_id'];
        $entry = array_column($inbox['conversations'], null, 'id')[$id] ?? null;
        $reviewKey=null;
        if (in_array($action,['check','reopen','plan'],true)) {
            // Recompute the exact owner's offer, including its delivery and deadlines.
            // The classifier runs before taking any locks. The transaction below
            // independently rechecks the identity, tail, event, task and revision.
            if (!$entry || Manager3ReadAccess::role($actor)!=='manager') self::deny(409);
            require_once __DIR__.'/Manager3IdeaFeed.php';
            try {
                $cards=Manager3IdeaFeed::page(ConversationDb::connection(),$actor,'manager',gmdate('Y-m-d H:i:s'),liveIds:[$id]);
            } catch (Manager3IdeaChanged $changed) {
                self::deny(409);
            }
            if (!isset($cards[0]['review']) || (int)$cards[0]['id']!==$id
                || !hash_equals($cards[0]['review']['version'],$version)) self::deny(409);
            $reviewKey=$cards[0]['review_key'];
        } else {
            if (!$entry || $entry['priority_reason'] !== 'recent' || $entry['next_action'] !== 'reply'
                || !isset($entry['latest_message_id'])) self::deny(409);
            if (($entry['queue_reason'] ?? null)==='support') self::deny(409);
            if (!isset($entry['defer_version'])) self::deny(503);
            if (!hash_equals($entry['defer_version'], $version)) self::deny(409);
        }

        // The inbox releases the PHP session. Reacquire it before opening the
        // transaction and hold it through commit so logout serializes with this write.
        $start();
        try {
            if (ManagerHttp::managerId() !== $actor
                || !hash_equals($_COOKIE['anytour_manager_panel'], session_id())) self::deny(401);
            if (!ManagerHttp::validCsrf($csrf)) self::deny(403);
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction() || !$pdo->beginTransaction()) self::deny(503);
            try {
                $fields = self::save($pdo, $actor, $id, $binding, $action, $version, $reviewKey, $outcome, $opening);
                if (!$pdo->commit()) self::deny(503);
                return ['ok'=>true, 'viewer_id'=>$actor] + $fields;
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        } finally {
            session_abort();
        }
    }

    private static function save(PDO $pdo, int $actor, int $id, string $binding, string $action, string $version,
        ?array $reviewKey, ?string $outcome, ?int $opening): array
    {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $extra=$reviewKey===null ? '' : 'c.lead_stage_key,c.lead_outcome,';
        $q = $pdo->prepare("SELECT $extra c.id,c.project_key,c.source_id,c.channel,c.manager_id,c.customer_id,
                c.customer_channel_id,c.status,c.started_at,c.last_message_at
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id
            WHERE c.id=? AND ".Manager3ReadAccess::openPredicate($pdo).$lock);
        $q->execute([$id]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row || $row['manager_id'] === null) self::deny(409);
        // Pin grants before the first consistent read in a MySQL transaction.
        if (!RoutingAccessService::lockConversationVisibilityInputs($actor, $row)
            || !ManagerConversationAccessPolicy::canView($actor, $row, true)) self::deny(403);
        $role = Manager3ReadAccess::role($actor);
        if (!$role || ($role === 'manager' && (int)$row['manager_id'] !== $actor)
            || !hash_equals($binding, Manager3ReadApp::binding() ?? '')) self::deny(403);

        $q = $pdo->prepare('SELECT SUBSTR(m.text,1,241) AS text,'.Manager3InboxSnapshot::messageColumns($pdo)."
            FROM messages m WHERE m.conversation_id=? ORDER BY m.id DESC LIMIT 1$lock");
        $q->execute([$id]);
        $message = $q->fetch(PDO::FETCH_ASSOC);
        $meta = json_decode($message['metadata_json'] ?? '{}',true,32);
        if (!$message || !is_string($message['text']) || !is_array($meta)
            || Manager3IdeaSignals::intent($message['text'],$meta)['support']
            || self::urgentSignal($pdo, $id, $message, $lock)) self::deny(409);
        $row += $message;
        if ($reviewKey!==null) {
            if ($role!=='manager' || $message['sender_type']!=='manager' || $message['direction']!=='outbound') self::deny(409);
            $q=$pdo->prepare("SELECT id FROM conversation_events WHERE conversation_id=? ORDER BY id DESC LIMIT 1$lock");
            $q->execute([$id]);
            $row['review_event']=$q->fetchColumn() ?: null;
            $row['review_key']=$reviewKey;
        }
        // A task without a date can also represent a promise. Pin the task
        // range and reject the decision even if it appeared after admission.
        $owner = $role === 'manager' ? ' AND assigned_manager_id=?' : '';
        $q = $pdo->prepare("SELECT 1 FROM lead_tasks WHERE conversation_id=? AND status='open'$owner LIMIT 1$lock");
        $q->execute($owner === '' ? [$id] : [$id, $actor]);
        if ($q->fetchColumn() !== false) self::deny(409);
        $row['next_deadline'] = null;

        // A pre-migration table still supports all four legacy decisions.
        $q = $pdo->prepare("SELECT * FROM manager3_idea_deferrals
            WHERE manager_id=? AND conversation_id=?$lock");
        $q->execute([$actor, $id]);
        $previous = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $now = time();
        [$question, $current] = Manager3InboxSnapshot::deferral($actor, $role, $row, $previous, $now);
        if ($reviewKey!==null) {
            $active=$current['review']['until']!==0;
            if (!hash_equals($current['review']['version'],$version)
                || ($active ? $action!=='reopen' : !in_array($action,['check','plan'],true))) self::deny(409);
            $until=$active ? 0 : $current['review']['deadline'];
            if ($action==='plan') {
                if (!in_array($outcome,Manager3InboxSnapshot::REVIEW_OUTCOMES,true)
                    || $opening===null || !Manager3InboxSnapshot::reviewOpening($opening,$until)) self::deny(400);
                $until=$opening;
                $question=Manager3InboxSnapshot::planQuestion($question,$outcome,$until);
            }
        } else {
            $active = $current['defer_until'] !== 0;
            if (!hash_equals($current['defer_version'], $version)
                || $action !== ($active ? 'restore' : 'defer')) self::deny(409);
            $until = $active ? 0 : $now + Manager3InboxSnapshot::DEFERRAL_SECONDS;
        }
        $revision = (int)($previous['revision'] ?? 0) + 1;
        $result=$action==='plan' ? $outcome : null;
        if ($previous) {
            $set=$result!==null || isset($previous['review_outcome']);
            $column=$set ? ',review_outcome=?' : '';
            $q = $pdo->prepare("UPDATE manager3_idea_deferrals SET question_hash=?,revision=?,until_utc=?$column
                WHERE manager_id=? AND conversation_id=? AND revision=?");
            $q->execute([$question, $revision, $until, ...($set ? [$result] : []), $actor, $id, $previous['revision']]);
        } else {
            $column=$result===null ? '' : ',review_outcome';
            $value=$result===null ? '' : ',?';
            $q = $pdo->prepare("INSERT INTO manager3_idea_deferrals
                (manager_id,conversation_id,question_hash,revision,until_utc$column) VALUES (?,?,?,?,?$value)");
            try {
                $q->execute([$actor, $id, $question, $revision, $until, ...($result===null ? [] : [$result])]);
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062
                    || str_contains($error->getMessage(), 'UNIQUE constraint failed')) self::deny(409);
                throw $error;
            }
        }
        if ($q->rowCount() !== 1) self::deny(409);
        [, $fields] = Manager3InboxSnapshot::deferral($actor, $role, $row,
            ['question_hash'=>$question, 'revision'=>$revision, 'until_utc'=>$until, 'review_outcome'=>$result], $now);
        return $fields;
    }

    /** A support assessment may have arrived after the original page was read. */
    private static function urgentSignal(PDO $pdo, int $id, array $message, string $lock): bool
    {
        $at = ConversationRecordClock::read($message['metadata_json']);
        if ($at === null) return false;
        try {
            $q = $pdo->prepare("SELECT version,recorded_at_unix,priority,reason_code,purchase_30d_pct
                FROM sol_dialogue_assessments WHERE input_message_id=? AND conversation_id=?$lock");
            $q->execute([$message['message_id'], $id]);
            $signal = $q->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02'
                || str_contains($error->getMessage(), 'no such table: sol_dialogue_assessments')) return false;
            throw $error;
        }
        return $signal && Manager3IdeaSignals::blocksDeferral(Manager3IdeaSignals::currentAssessment($signal,$at,time()));
    }

    private static function deny(int $status): never
    {
        throw new Manager3ReadDenied('unavailable', $status);
    }
}
