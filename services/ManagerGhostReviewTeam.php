<?php
declare(strict_types=1);

/** Private membership for independent ratings. No change to shifts, ownership or chat grants. */
final class ManagerGhostReviewTeam
{
    private static function lock(PDO $pdo,bool $write): string
    {
        if(!$write)return '';
        if(!$pdo->inTransaction())throw new LogicException('missing_review_transaction');
        return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
    }

    private static function directory(PDO $pdo,bool $write): array
    {
        $rows=$pdo->query("SELECT m.id,m.display_name,m.login FROM managers m
            JOIN manager_projects mp ON mp.manager_id=m.id
            JOIN projects p ON p.id=mp.project_id WHERE m.is_active=1 AND m.role='manager'
            AND p.project_key='anytour' AND p.is_active=1 ORDER BY m.id".self::lock($pdo,$write));
        return $rows->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function selection(PDO $pdo,bool $write): array
    {
        $row=$pdo->query('SELECT revision,selection_kind,reviewer_1,reviewer_2,reviewer_3,reviewer_4
            FROM manager_ghost_review_team WHERE id=1'.self::lock($pdo,$write))->fetch(PDO::FETCH_ASSOC);
        if(!$row)throw new RuntimeException('missing_review_team');
        return $row;
    }

    public static function read(PDO $pdo): array
    {
        $row=self::selection($pdo,false);
        $selected=self::ids($row);
        $roster=[];
        $size=0;
        foreach(self::directory($pdo,false) as $manager){
            $id=(int)$manager['id'];
            $name=trim((string)$manager['display_name'])?:'Менеджер №'.$id;
            $chosen=in_array($id,$selected,true);
            if($chosen)++$size;
            $roster[]=['id'=>$id,'name'=>$name,'selected'=>$chosen];
        }
        $revision=(int)$row['revision'];
        return ['team_size'=>$size,'team_revision'=>$revision,'roster'=>$roster,
            'team_state'=>$revision>0&&$size!==4?'incomplete':$row['selection_kind']];
    }

    private static function ids(array $row): array
    {
        return array_map('intval',[$row['reviewer_1'],$row['reviewer_2'],$row['reviewer_3'],$row['reviewer_4']]);
    }

    /** Session role, active account and project membership are checked separately. */
    public static function selected(PDO $pdo,int $actor,bool $write=false): bool
    {
        return $actor>0&&in_array($actor,self::ids(self::selection($pdo,$write)),true);
    }

    private static function store(PDO $pdo,array $ids,int $expected,?int $actor): bool
    {
        sort($ids,SORT_NUMERIC);
        $q=$pdo->prepare('UPDATE manager_ghost_review_team SET reviewer_1=?,reviewer_2=?,reviewer_3=?,reviewer_4=?,
            revision=revision+1,selection_kind=?,changed_by=?,changed_at=?,setup_key=NULL,setup_until=NULL,setup_sha=NULL
            WHERE id=1 AND revision=?');
        $q->execute([...$ids,$actor===null?'auto':'manual',$actor,gmdate('Y-m-d H:i:s'),$expected]);
        return $q->rowCount()===1;
    }

    /** Authenticated administrator, inside the caller's transaction. */
    public static function save(PDO $pdo,int $actor,array $input): ?string
    {
        $ids=$input['reviewer_ids']??null;
        $expected=$input['team_revision']??null;
        if(!is_int($expected)||$expected<0||!is_array($ids)||!array_is_list($ids)||count($ids)!==4)return 'invalid_request';
        foreach($ids as $id)if(!is_int($id)||$id<1)return 'invalid_request';
        if(count(array_unique($ids))!==4)return 'invalid_request';
        $available=array_column(self::directory($pdo,true),'id');
        if(array_diff($ids,$available))return 'invalid_request';
        return self::store($pdo,$ids,$expected,$actor)?null:'conflict';
    }

    /** Initial, owner-authorized import only. Never infer a reviewer from their role or list position. */
    public static function initialize(PDO $pdo,array $names): bool
    {
        if(PHP_SAPI!=='cli'||ProjectConfig::projectId()!=='anytour'||!array_is_list($names)||count($names)!==4)return false;
        $labels=[];
        foreach(self::directory($pdo,true) as $m){
            foreach([$m['display_name'],$m['login']] as $value){
                $label=mb_strtolower(trim((string)$value),'UTF-8');
                if($label!=='')$labels[$label][(int)$m['id']]=true;
            }
        }
        $ids=[];
        foreach($names as $value){
            if(!is_string($value))return false;
            $matches=$labels[mb_strtolower(trim($value),'UTF-8')]??[];
            if(count($matches)!==1)return false;
            $ids[]=array_key_first($matches);
        }
        return count(array_unique($ids))===4&&self::store($pdo,$ids,0,null);
    }
}
