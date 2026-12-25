<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadApp.php';
require_once __DIR__.'/Manager3InboxSnapshot.php';

/** Personal Ideas preference. The dialogue, messages and tasks are only read. */
final class Manager3IdeaDeferral
{
    public static function change(string $csrf, string $binding, int $id, string $action, string $version): array
    {
        // Use the canonical page, including its ranking, sanitized message classifier
        // and actor-specific task eligibility. An old option is never a grant.
        $inbox = (new Manager3ReadHost(ManagerHttp::startJson(...)))->connect()->inbox($csrf, $binding);
        $actor = $inbox['viewer_id'];
        $entry = array_column($inbox['conversations'], null, 'id')[$id] ?? null;
        if (!$entry || $entry['priority_reason'] !== 'recent' || $entry['next_action'] !== 'reply'
            || !isset($entry['latest_message_id'])) self::deny(409);
        if (!isset($entry['defer_version'])) self::deny(503);
        if (!hash_equals($entry['defer_version'], $version)) self::deny(409);

        // The inbox releases the PHP session. Reacquire it before opening the
        // transaction and hold it through commit so logout serializes with this write.
        ManagerHttp::startJson();
        try {
            if (ManagerHttp::managerId() !== $actor
                || !hash_equals($_COOKIE['anytour_manager_panel'], session_id())) self::deny(401);
            if (!ManagerHttp::validCsrf($csrf)) self::deny(403);
            $pdo = ConversationDb::connection();
            if ($pdo->inTransaction() || !$pdo->beginTransaction()) self::deny(503);
            try {
                $fields = self::save($pdo, $actor, $id, $binding, $action, $version);
                if (!$pdo->commit()) self::deny(503);
                return ['ok'=>true, 'viewer_id'=>$actor] + $fields;
            } finally {
                if ($pdo->inTransaction()) $pdo->rollBack();
            }
        } finally {
            session_abort();
        }
    }

    private static function save(PDO $pdo, int $actor, int $id, string $binding, string $action, string $version): array
    {
        $lock = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
        $q = $pdo->prepare("SELECT c.id,c.project_key,c.source_id,c.channel,c.manager_id,c.customer_id,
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

        $q = $pdo->prepare('SELECT '.Manager3InboxSnapshot::messageColumns($pdo)."
            FROM messages m WHERE m.conversation_id=? ORDER BY m.id DESC LIMIT 1$lock");
        $q->execute([$id]);
        $message = $q->fetch(PDO::FETCH_ASSOC);
        if (!$message || !isset($message['question_digest']) && !isset($message['question_body'])) self::deny(409);
        $row += $message;
        $owner = $role === 'manager' ? ' AND assigned_manager_id=?' : '';
        $q = $pdo->prepare("SELECT due_at_utc FROM lead_tasks WHERE conversation_id=?
            AND status='open' AND due_at_utc IS NOT NULL$owner ORDER BY due_at_utc LIMIT 1$lock");
        $q->execute($owner === '' ? [$id] : [$id, $actor]);
        $row['next_deadline'] = $q->fetchColumn() ?: null;

        $q = $pdo->prepare("SELECT question_hash,revision,until_utc FROM manager3_idea_deferrals
            WHERE manager_id=? AND conversation_id=?$lock");
        $q->execute([$actor, $id]);
        $previous = $q->fetch(PDO::FETCH_ASSOC) ?: null;
        $now = time();
        if ($row['next_deadline'] !== null && $row['next_deadline'] <= gmdate('Y-m-d H:i:s', $now)) self::deny(409);
        [$question, $current] = Manager3InboxSnapshot::deferral($actor, $role, $row, $previous, $now);
        $active = $current['defer_until'] !== 0;
        if (!hash_equals($current['defer_version'], $version)
            || $action !== ($active ? 'restore' : 'defer')) self::deny(409);

        $until = $active ? 0 : $now + Manager3InboxSnapshot::DEFERRAL_SECONDS;
        $revision = (int)($previous['revision'] ?? 0) + 1;
        if ($previous) {
            $q = $pdo->prepare('UPDATE manager3_idea_deferrals SET question_hash=?,revision=?,until_utc=?
                WHERE manager_id=? AND conversation_id=? AND revision=?');
            $q->execute([$question, $revision, $until, $actor, $id, $previous['revision']]);
        } else {
            $q = $pdo->prepare('INSERT INTO manager3_idea_deferrals
                (manager_id,conversation_id,question_hash,revision,until_utc) VALUES (?,?,?,?,?)');
            try {
                $q->execute([$actor, $id, $question, $revision, $until]);
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) === 1062
                    || str_contains($error->getMessage(), 'UNIQUE constraint failed')) self::deny(409);
                throw $error;
            }
        }
        if ($q->rowCount() !== 1) self::deny(409);
        [, $fields] = Manager3InboxSnapshot::deferral($actor, $role, $row,
            ['question_hash'=>$question, 'revision'=>$revision, 'until_utc'=>$until], $now);
        return $fields;
    }

    private static function deny(int $status): never
    {
        throw new Manager3ReadDenied('unavailable', $status);
    }
}
