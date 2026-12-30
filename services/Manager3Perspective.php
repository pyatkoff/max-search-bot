<?php
declare(strict_types=1);

require_once __DIR__.'/Manager3ReadAccess.php';

/** The viewer is always the authenticated admin. A subject is only a read filter. */
final class Manager3Perspective
{
    private static function admin(PDO $pdo,int $viewer): bool
    {
        return $viewer>0 && $pdo===ConversationDb::connection() && !$pdo->inTransaction()
            && ProjectConfig::projectId()==='anytour' && Manager3ReadAccess::role($viewer)==='admin';
    }

    public static function allowed(PDO $pdo,int $admin,int $manager): bool
    {
        return $manager>0 && $manager<=9007199254740991 && $manager!==$admin
            && self::admin($pdo,$admin) && Manager3ReadAccess::role($manager)==='manager';
    }

    /** Active project members, including managers off shift. No logins or contact fields.
     * @return list<array{id:int,name:string}> */
    public static function managers(PDO $pdo,int $admin): array
    {
        if (!self::admin($pdo,$admin)) throw new RuntimeException('perspective_unavailable');
        $q=$pdo->query("SELECT DISTINCT m.id,m.display_name,m.role,p.project_key
            FROM managers m JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id
            WHERE m.is_active=1 AND m.role='manager' AND p.project_key='anytour' AND p.is_active=1
            AND m.id BETWEEN 1 AND 9007199254740991 ORDER BY m.display_name,m.id");
        $list=[];
        while ($r=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($r['role']!=='manager' || $r['project_key']!=='anytour' || (int)$r['id']===$admin) continue;
            $name=trim(preg_replace('/[\p{C}\s]+/u',' ',(string)$r['display_name']) ?? '');
            $list[]=['id'=>(int)$r['id'],'name'=>$name===''?'Менеджер':mb_substr($name,0,120,'UTF-8')];
        }
        if (!self::admin($pdo,$admin)) throw new RuntimeException('perspective_unavailable');
        return $list;
    }
}
