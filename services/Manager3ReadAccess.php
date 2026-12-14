<?php
declare(strict_types=1);

require_once __DIR__.'/../manager/lib/ManagerHttp.php';
require_once __DIR__.'/Manager3PreviewAccess.php';
require_once __DIR__.'/ConversationDb.php';
require_once __DIR__.'/ProjectAccessService.php';
require_once __DIR__.'/ManagerConversationAccessPolicy.php';

final class Manager3ReadAccess
{
    /** Caller starts the existing authenticated session and sets no-store. */
    public static function sessionActor(string $csrf): ?Closure
    {
        if (session_status() !== PHP_SESSION_ACTIVE || !ManagerHttp::validCsrf($csrf)) return null;
        $actor = ManagerHttp::managerId();
        $session = session_id();
        if (!session_abort() || $session === '' || $actor < 1) return null;
        $first = true;
        return static function() use ($actor, $session, $csrf, &$first): int {
            if ($first) {
                $first = false;
                return $actor;
            }
            ManagerHttp::revalidateSession($actor, $csrf);
            return hash_equals($session, session_id()) ? $actor : 0;
        };
    }

    public static function admitted(int $actor): bool
    {
        return self::role($actor) !== null;
    }

    /** Read the exact current role, never infer it from a login or a previous request. */
    public static function role(int $actor): ?string
    {
        if ($actor < 1) return null;
        // Role and membership must come from the same committed state.
        $q = ConversationDb::connection()->prepare("SELECT m.id,m.role,m.is_active,p.project_key
            FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id AND p.is_active=1
            WHERE m.id=? AND p.project_key='anytour'");
        $q->execute([$actor]);
        $manager = $q->fetch(PDO::FETCH_ASSOC);
        return $manager && Manager3PreviewAccess::allowed($manager + ['projects'=>[$manager]], $actor)
            ? $manager['role'] : null;
    }

    /** Both projections use alias c. Keep the indexable filter and reject loose MySQL matches. */
    public static function openPredicate(PDO $pdo): string
    {
        $filter = "c.id BETWEEN 1 AND 9007199254740991 AND c.project_key='anytour' AND c.channel IN ('telegram','max','website')
            AND c.is_test=0 AND c.closed_at IS NULL
            AND ((c.status='manager' AND c.manager_id>0) OR (c.status='waiting_manager' AND c.manager_id IS NULL))";
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $filter .= " AND CAST(c.project_key AS BINARY)='anytour'
                AND CAST(c.channel AS BINARY) IN ('telegram','max','website')
                AND CAST(c.status AS BINARY) IN ('manager','waiting_manager')";
        }
        return $filter;
    }
}
