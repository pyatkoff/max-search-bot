<?php
declare(strict_types=1);

require_once __DIR__.'/ConversationDb.php';
require_once __DIR__.'/ManagerConversationAccessPolicy.php';

/** Read just the fields needed by media routing and the existing direct ACL. */
final class ManagerMediaConversation
{
    public static function visible(int $conversationId, int $managerId): ?array
    {
        if ($conversationId < 1 || $managerId < 1) return null;
        RoutingAccessService::ensureSchema();
        $q = ConversationDb::connection()->prepare('SELECT c.id,c.project_key,c.source_id,c.channel,
            c.manager_id,c.status,c.started_at,c.last_message_at,c.customer_id,c.external_chat_id
            FROM conversations c JOIN customers cu ON cu.id=c.customer_id WHERE c.id=? LIMIT 1');
        $q->execute([$conversationId]);
        $row = $q->fetch();
        // Files never inherit the transcript-only supervisor exception.
        return $row && ManagerConversationAccessPolicy::canView($managerId, $row) ? $row : null;
    }
}
