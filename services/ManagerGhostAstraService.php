<?php
declare(strict_types=1);

/** Independent grades are write-once. Only the installed CLI can submit them. */
final class ManagerGhostAstraService
{
    private const MODEL='gpt-6.3-astra';
    private const RUBRIC='ghost-v1';
    private const ISSUES=['context','missed','repeat','facts','promise','contact','handoff','step','style','other'];

    private static function authorize(PDO $pdo): void
    {
        if(PHP_SAPI!=='cli'||ProjectConfig::projectId()!=='anytour'||!$pdo->inTransaction())
            throw new LogicException('astra_import_only');
    }

    private static function valid(mixed $row): bool
    {
        if(!is_array($row)||!array_is_list($row)||count($row)!==5)return false;
        foreach(array_slice($row,0,3) as $hex){
            if(!is_string($hex)||!preg_match('/\A[a-f0-9]{64}\z/D',$hex))return false;
        }
        return match($row[3]){
            'ok'=>$row[4]==='none',
            'insufficient'=>$row[4]==='evidence',
            'minor','major','critical'=>in_array($row[4],self::ISSUES,true),
            default=>false,
        };
    }

    private static function bound(PDO $pdo,string $job): ?array
    {
        if(!preg_match('/\A[a-f0-9]{64}\z/D',$job))return null;
        $version=ManagerGhostReviewService::retained($pdo,$job);
        if(!$version)return null;
        require_once __DIR__.'/MonthlyReplyQualityReadService.php';
        $digests=MonthlyReplyQualityReadService::preparedDigests($pdo,$job);
        return $digests?[$version,[$job,...$digests]]:null;
    }

    public static function evidence(PDO $pdo,string $job): ?array
    {
        self::authorize($pdo);
        return self::bound($pdo,$job)[1]??null;
    }

    /** Serialized by the singleton import lock. A retry never changes a previous grade. */
    public static function ingest(PDO $pdo,array $ratings): array
    {
        self::authorize($pdo);
        if(!array_is_list($ratings)||!$ratings||count($ratings)>175)throw new InvalidArgumentException('batch_size');
        $counts=['inserted'=>0,'duplicates'=>0,'rejected'=>0,'conflicts'=>0];
        $read=$pdo->prepare('SELECT verdict,reason,model,rubric FROM manager_ghost_astra_reviews
            WHERE job_id=? AND case_revision=?');
        $write=$pdo->prepare('INSERT INTO manager_ghost_astra_reviews
            (job_id,case_revision,proposal_sha256,packet_sha256,instruction_revision,source_id,channel,model,rubric,verdict,reason,graded_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach($ratings as $row){
            $binding=self::valid($row)?self::bound($pdo,$row[0]):null;
            if(!$binding||$binding[1]!==array_slice($row,0,3)){
                ++$counts['rejected'];
                continue;
            }
            $v=$binding[0];
            $key=[$row[0],$v['revision']];
            $read->execute($key);
            $previous=$read->fetch(PDO::FETCH_NUM);
            $read->closeCursor();
            if($previous){
                ++$counts[$previous===[$row[3],$row[4],self::MODEL,self::RUBRIC]?'duplicates':'conflicts'];
                continue;
            }
            $write->execute([...$key,$v['proposal_sha256'],$v['packet_sha256'],$v['instruction_revision'],
                (int)$v['source_id'],$v['channel'],self::MODEL,self::RUBRIC,$row[3],$row[4],gmdate('Y-m-d H:i:s')]);
            ++$counts['inserted'];
        }
        return $counts;
    }

    // Only metadata is used for pagination. The rendered version must also match case_revision.
    public const CURRENT="a.job_id=p.job_id AND a.proposal_sha256=p.proposal_sha256 AND a.packet_sha256=i.packet_sha256
        AND a.instruction_revision=p.instruction_revision AND a.source_id=COALESCE(c.source_id,0) AND a.channel=c.channel
        AND a.model='gpt-6.3-astra' AND a.rubric='ghost-v1'";
    private const PAIR="r.job_id=a.job_id AND r.case_revision=a.case_revision AND r.reviewed_at IS NOT NULL
        AND r.verdict<>'insufficient' AND a.verdict<>'insufficient'";

    public static function differences(bool $blind): string
    {
        $own=$blind?' AND EXISTS (SELECT 1 FROM manager_ghost_reviews mine WHERE mine.job_id=a.job_id
            AND mine.case_revision=a.case_revision AND mine.reviewer_id=? AND mine.reviewed_at IS NOT NULL AND mine.verdict IS NOT NULL)':'';
        return ' AND EXISTS (SELECT 1 FROM manager_ghost_astra_reviews a JOIN manager_ghost_reviews r ON '.self::PAIR
            .' WHERE '.self::CURRENT.' AND r.verdict<>a.verdict'.$own.')';
    }

    public static function counts(PDO $pdo): array
    {
        self::authorize($pdo);
        $sql='SELECT COUNT(DISTINCT a.job_id) AS total,COUNT(DISTINCT r.job_id) AS shared,
            COUNT(DISTINCT CASE WHEN r.verdict<>a.verdict THEN r.job_id END) AS differing
            FROM manager_ghost_astra_reviews a LEFT JOIN manager_ghost_reviews r ON '.self::PAIR
            .' WHERE EXISTS (SELECT 1 '.ManagerGhostReviewService::archive().' AND '.self::CURRENT.')';
        return array_map('intval',$pdo->query($sql)->fetch(PDO::FETCH_ASSOC));
    }

    public static function compare(array $summary,?array $grade): array
    {
        $summary['astra']=null;
        $compared=$different=$insufficient=0;
        foreach($summary['votes'] as $index=>$vote){
            $agree=null;
            if($vote['verdict']==='insufficient')++$insufficient;
            elseif($grade&&$grade['verdict']!=='insufficient'){
                ++$compared;
                $agree=$vote['verdict']===$grade['verdict'];
                if(!$agree)++$different;
            }
            $summary['votes'][$index]['agrees_astra']=$agree;
        }
        if($grade)$summary['astra']=['verdict'=>$grade['verdict'],'reason'=>$grade['reason'],'model'=>$grade['model'],
            'graded_at'=>$grade['graded_at'],'compared'=>$compared,'different'=>$different,'insufficient'=>$insufficient];
        return $summary;
    }
}
