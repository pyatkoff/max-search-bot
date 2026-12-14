<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';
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
            if (!is_int($actor) || $pdo->inTransaction() || !Manager3ReadAccess::admitted($actor)) return null;

            // Check the unlocked session before reading any conversation and again after I/O.
            if ($sessionActor() !== $actor || $pdo->inTransaction() || !Manager3ReadAccess::admitted($actor)) return null;
            $page = self::page($pdo);
            $visible = ManagerConversationAccessPolicy::visibleRows($actor, $page);
            if (count($visible) !== count($page)) return null;
            $questions=self::unanswered($pdo, array_slice($visible, 0, 100));
            $portraits=($avatars ?? new ManagerCustomerAvatarService())->cachedThumbnails($visible);
            if ($sessionActor() !== $actor
                || $pdo->inTransaction() || !self::stillOpen($pdo, $page)
                || !Manager3ReadAccess::admitted($actor)) return null;
            // Keep the original dialogue order. Ideas ranks this same admitted page locally.
            $rows = [];
            foreach (array_slice($visible, 0, 100) as $row) {
                $reason = $row['due'] !== null ? 'task_due' : ($row['manager_id'] === null ? 'unassigned' : 'recent');
                [$preview, $reply] = self::preview($row);
                $context = $questions[$row['id']] ?? null;
                $next = match (true) {
                    $reason === 'task_due' => 'task',
                    $reply || $context !== null => 'reply',
                    $reason === 'unassigned' => 'assign',
                    default => 'review',
                };
                $entry = ['id'=>(int)$row['id'], 'project_key'=>'anytour', 'channel'=>$row['channel'],
                    'display_name'=>$row['display_name'], 'last_preview_text'=>$preview,
                    'priority_reason'=>$reason, 'next_action'=>$next];
                // The same question can be sent twice. Reuse the internal
                // message ID from this page, never the provider's identifier.
                if ($reply || $context !== null) $entry['latest_message_id']=(int)$row['message_id'];
                // Keep the task primary. Older readers accept reply_context only
                // on reply rows, so scope this context to the due task.
                if ($next === 'task') {
                    $entry['task_due_at']=str_replace(' ', 'T', $row['due']).'Z';
                    if ($context !== null) $entry['task_question']=$context;
                } elseif ($context !== null) $entry['reply_context']=$context;
                if (isset($portraits[$entry['id']])) $entry['portrait']=$portraits[$entry['id']];
                $rows[]=$entry;
            }
            return ['ok'=>true, 'viewer_id'=>$actor, 'has_more'=>count($visible)>100, 'conversations'=>$rows];
        } catch (Throwable $ignored) {
            return null;
        }
    }

    private static function page(PDO $pdo): array
    {
        // Customer existence affects eligibility. Only resolve the optional working
        // name and last message for the ranked page, including its overflow row.
        // Use one snapshot for task state, overflow and content. Activity is not wait time.
        $open = Manager3ReadAccess::openPredicate($pdo);
        $order = "CASE WHEN due IS NOT NULL THEN 0 WHEN c.manager_id IS NULL THEN 1 ELSE 2 END,
            due, CASE WHEN c.manager_id IS NULL THEN c.started_at END,
            COALESCE(c.last_message_at,c.started_at) DESC, c.id DESC";
        $q = $pdo->prepare("SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                c.started_at,c.last_message_at,c.due,c.customer_channel_id,cc.external_user_id,COALESCE(cn.working_name,c.display_name) AS display_name,
                m.id AS message_id,m.direction,m.sender_type,SUBSTR(m.text,1,240) AS text,
                SUBSTR(m.metadata_json,1,4097) AS metadata_json
            FROM (
                SELECT c.id,c.project_key,c.channel,c.source_id,c.customer_id,c.manager_id,c.status,
                    c.started_at,c.last_message_at,t.due,c.customer_channel_id,cu.display_name
                FROM conversations c JOIN customers cu ON cu.id=c.customer_id
                LEFT JOIN (SELECT conversation_id, MIN(due_at_utc) AS due FROM lead_tasks
                    WHERE status='open' AND due_at_utc<=? GROUP BY conversation_id) t ON t.conversation_id=c.id
                WHERE $open ORDER BY $order LIMIT 101
            ) c
            LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel
            LEFT JOIN manager_customer_names cn ON cn.customer_id=c.customer_id
            LEFT JOIN messages m ON m.id=(SELECT lm.id FROM messages lm
                WHERE lm.conversation_id=c.id ORDER BY lm.id DESC LIMIT 1)
            ORDER BY $order");
        $q->execute([gmdate('Y-m-d H:i:s')]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    /** A reaction can follow an open question. Never skip a human reply, file or unknown event. */
    private static function reaction(array $row): bool
    {
        if ($row['direction'] !== 'inbound' || $row['sender_type'] !== 'customer') return false;
        $raw=$row['metadata_json'];
        if (!is_string($raw) || strlen($raw)>4096) return false;
        $metadata=json_decode($raw,true);
        return is_array($metadata) && ($metadata['type'] ?? null)==='callback'
            && empty($metadata['is_deleted']) && empty($metadata['is_bot']);
    }

    /** At most one extra round trip, only for admitted conversations ending in a reaction.
     * Each indexed lookup stops after six messages, independent of transcript length.
     * @return array<int,string>
     */
    private static function unanswered(PDO $pdo, array $rows): array
    {
        $parts=$params=[];
        foreach ($rows as $row) {
            if (!self::reaction($row)) continue;
            $parts[]="SELECT * FROM (SELECT id,conversation_id,direction,sender_type,
                SUBSTR(text,1,240) AS text,SUBSTR(metadata_json,1,4097) AS metadata_json
                FROM messages WHERE conversation_id=? AND id<? ORDER BY id DESC LIMIT 6) AS recent";
            $params[]=$row['id'];
            $params[]=$row['message_id'];
        }
        if (!$parts) return [];
        $q=$pdo->prepare(implode(' UNION ALL ',$parts).' ORDER BY id DESC');
        $q->execute($params);
        $seen=$questions=[];
        while ($prior=$q->fetch(PDO::FETCH_ASSOC)) {
            $id=$prior['conversation_id'];
            if (isset($seen[$id]) || self::reaction($prior)) continue;
            $seen[$id]=true;
            [$text,$reply]=self::preview($prior);
            if ($reply) $questions[$id]=$text;
        }
        return $questions;
    }

    /** A reassignment, closure or change of customer during the read invalidates this page. */
    private static function stillOpen(PDO $pdo, array $page): bool
    {
        if (!$page) return true;
        $ids = array_column($page, 'id');
        $params = implode(',', array_fill(0, count($ids), '?'));
        $q = $pdo->prepare("SELECT c.id,c.customer_id,c.manager_id,c.source_id,c.channel,c.status,
                c.customer_channel_id,cc.external_user_id
            FROM conversations c LEFT JOIN customer_channels cc ON cc.id=c.customer_channel_id AND cc.customer_id=c.customer_id
                AND cc.project_key=c.project_key AND cc.channel=c.channel WHERE c.id IN ($params) AND ".Manager3ReadAccess::openPredicate($pdo));
        $q->execute($ids);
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
