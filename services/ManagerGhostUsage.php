<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerPreparedReplyService.php';

/** Bounded operational counters only. No draft text or delivery actions. */
final class ManagerGhostUsage
{
    public static function record(int $cid, int $manager, int $message, string $event): bool
    {
        if ($cid < 1 || $manager < 1 || $message < 1 || !in_array($event, ['shown','accepted','edited'], true)) return false;
        $pdo = ConversationDb::connection();
        if ($pdo->inTransaction()) return false;
        $mysql = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $job = ManagerPreparedReplyService::automaticJobId($cid, $message);
        $now = gmdate('Y-m-d H:i:s');
        try {
            $pdo->beginTransaction();
            $q = $pdo->prepare("SELECT j.proposal_json FROM manager_prepared_replies j
                JOIN conversations c ON c.id=j.conversation_id AND c.manager_id=j.manager_id
                WHERE j.job_id=? AND c.id=? AND c.manager_id=? AND c.project_key='anytour'
                  AND c.status='manager' AND c.is_test=0 AND j.project_key='anytour'
                  AND j.status='ready' AND j.expires_at>? AND j.latest_message_id=?
                  AND j.latest_message_id=(SELECT id FROM messages m WHERE m.conversation_id=c.id ORDER BY id DESC LIMIT 1)"
                .($mysql ? ' FOR UPDATE' : ''));
            $q->execute([$job, $cid, $manager, $now, $message]);
            $json = $q->fetchColumn();
            $q->closeCursor();
            $proposal = is_string($json) ? json_decode($json, true) : null;
            if (($proposal['should_draft'] ?? false) !== true || ($proposal['next_action'] ?? null) === 'no_contact'
                || !is_string($proposal['draft'] ?? null) || trim($proposal['draft']) === '') return false;

            if ($event === 'edited') {
                $q = $pdo->prepare('UPDATE manager_ghost_usage SET edited_at=COALESCE(edited_at,?)
                    WHERE job_id=? AND manager_id=? AND accepted_at IS NOT NULL');
                $q->execute([$now, $job, $manager]);
            } else {
                $column = $event === 'shown' ? 'shown_at' : 'accepted_at';
                $suffix = $mysql ? "ON DUPLICATE KEY UPDATE $column=COALESCE($column,?)"
                    : "ON CONFLICT(job_id,manager_id) DO UPDATE SET $column=COALESCE($column,?)";
                $q = $pdo->prepare("INSERT INTO manager_ghost_usage (job_id,manager_id,$column) VALUES (?,?,?) $suffix");
                $q->execute([$job, $manager, $now, $now]);
            }
            $pdo->commit();
            return true;
        } catch (Throwable $ignored) {
            return false;
        } finally {
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
    }

    /** The denominator contains only proven impressions in the stated UTC window. */
    public static function summary(PDO $pdo, string $from, string $to): array
    {
        $q = $pdo->prepare('SELECT COUNT(*) AS shown, COUNT(accepted_at) AS accepted,
            COUNT(edited_at) AS edited FROM manager_ghost_usage WHERE shown_at>=? AND shown_at<?');
        $q->execute([$from, $to]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $counts = array_map('intval', $row);
        return $counts + [
            'accepted_share'=>$counts['shown'] > 0 ? (float)$counts['accepted'] / $counts['shown'] : null,
            'edited_share'=>$counts['accepted'] > 0 ? (float)$counts['edited'] / $counts['accepted'] : null,
        ];
    }
}
