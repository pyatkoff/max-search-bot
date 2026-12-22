<?php
declare(strict_types=1);

require_once __DIR__.'/ManagerExternalBenchmarkTextRedactor.php';

/** Read only inside an authorized report transaction, never in the personal queue. */
final class ManagerGhostAnalysisService
{
    /** Internal rows for the administrator report, private quality reader and installed importer.
     *  One pair of queries per page. The version excludes display names and includes every actual vote.
     */
    public static function read(PDO $pdo,array $jobs,bool $names=false): array
    {
        if(!$pdo->inTransaction()||ProjectConfig::projectId()!=='anytour'||!$jobs||count($jobs)>25)
            throw new LogicException('invalid_analysis_read');
        $marks=implode(',',array_fill(0,count($jobs),'?'));
        $result=[];
        $q=$pdo->prepare("SELECT r.job_id,r.reviewer_id,r.case_revision,r.verdict,r.reason,r.comment_text,r.improvement,
            r.participant,r.reviewed_at".($names?',m.display_name':'')." FROM manager_ghost_reviews r
            JOIN managers m ON m.id=r.reviewer_id WHERE r.job_id IN ($marks) ORDER BY r.reviewed_at,r.reviewer_id");
        $q->execute($jobs);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$result[$row['job_id']]['ratings'][]=$row;
        $q=$pdo->prepare("SELECT a.job_id,a.case_revision,a.verdict,a.reason,a.model,a.graded_at,
            d.analysis_version,d.verdict AS decision,d.explanation,d.advice,d.analyzed_at
            FROM manager_ghost_astra_reviews a LEFT JOIN manager_ghost_analyses d
              ON d.job_id=a.job_id AND d.case_revision=a.case_revision
            WHERE a.job_id IN ($marks) AND EXISTS (SELECT 1 ".ManagerGhostReviewService::archive()." AND ".ManagerGhostAstraService::CURRENT.")");
        $q->execute($jobs);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row){
            $job=$row['job_id'];
            $revision=$row['case_revision'];
            $grade=array_intersect_key($row,array_flip(['verdict','reason','model','graded_at']));
            $votes=[];$reviewers=[];
            foreach($result[$job]['ratings']??[] as $r){
                if($r['case_revision']!==$revision||$r['reviewed_at']===null||$r['verdict']===null)continue;
                $reviewers[]=(string)$r['reviewer_id'];
                $votes[]=['verdict'=>$r['verdict'],'reason'=>$r['reason'],'comment'=>$r['comment_text'],
                    'improvement'=>$r['improvement'],'participant'=>(bool)$r['participant'],'reviewed_at'=>$r['reviewed_at']];
            }
            $report=ManagerGhostAstraService::compare(['votes'=>$votes],$grade);
            $version=null;$analysis=null;
            if($report['astra']['different']>0){
                $version=hash('sha256',json_encode(['ghost-analysis-v1',$job,$revision,$grade,$reviewers,$votes],JSON_THROW_ON_ERROR));
                if($version===$row['analysis_version']){
                    $analysis=['verdict'=>$row['decision'],'explanation'=>$row['explanation'],'advice'=>$row['advice'],
                        'analyzed_at'=>$row['analyzed_at'],'side'=>self::side($row['decision'],$grade['verdict'],$votes)];
                }
            }
            $result[$job]['cases'][$revision]=['report'=>$report,'version'=>$version,'analysis'=>$analysis,
                'stored_version'=>$row['analysis_version']];
        }
        // Archive UI uses roster order. The private evidence and version always use vote chronology.
        if($names){
            foreach($result as $job=>$entry){
                if(isset($entry['ratings']))usort($result[$job]['ratings'],
                    static fn(array $a,array $b):int=>(int)$a['reviewer_id']<=>(int)$b['reviewer_id']);
            }
        }
        return $result;
    }

    /** The model chooses a grade, never which person to endorse. */
    private static function side(string $decision,string $astra,array $votes): string
    {
        if($decision==='insufficient')return 'insufficient';
        $human=in_array($decision,array_column($votes,'verdict'),true);
        return $decision===$astra?($human?'both':'astra'):($human?'team':'neither');
    }

    private static function safe(mixed $value,int $min,int $max): bool
    {
        if(!is_string($value)||trim($value)!==$value||!preg_match('/[а-яё]/iu',$value))return false;
        $n=mb_strlen($value,'UTF-8');
        return $n>=$min&&$n<=$max
            &&!preg_match('~[<>@\p{Cc}\p{Cf}]|(?:\d[\s().+–-]*){7}|://|www\.|[\p{L}\d-]+\.[a-zа-яё]{2,}\b~iu',$value)
            &&ManagerExternalBenchmarkTextRedactor::redactForExternalBenchmark($value)===$value;
    }

    private static function valid(mixed $row): bool
    {
        if(!is_array($row)||!array_is_list($row)||count($row)!==7)return false;
        foreach(array_slice($row,0,4) as $hash){
            if(!is_string($hash)||!preg_match('/\A[a-f0-9]{64}\z/D',$hash))return false;
        }
        return in_array($row[4],['ok','minor','major','critical','insufficient'],true)
            &&self::safe($row[5],8,550)&&self::safe($row[6],5,350);
    }

    /** Serialized with the Astra import lock. A new review invalidates the displayed result immediately. */
    public static function ingest(PDO $pdo,array $rows): array
    {
        if(PHP_SAPI!=='cli'||ProjectConfig::projectId()!=='anytour'||!$pdo->inTransaction())
            throw new LogicException('analysis_import_only');
        if(!array_is_list($rows)||!$rows||count($rows)>25)throw new InvalidArgumentException('batch_size');
        $counts=['inserted'=>0,'duplicates'=>0,'rejected'=>0,'conflicts'=>0];
        $insert=$pdo->prepare('INSERT INTO manager_ghost_analyses
            (analysis_version,verdict,explanation,advice,analyzed_at,job_id,case_revision) VALUES(?,?,?,?,?,?,?)');
        $update=$pdo->prepare('UPDATE manager_ghost_analyses SET analysis_version=?,verdict=?,explanation=?,advice=?,analyzed_at=?
            WHERE job_id=? AND case_revision=? AND analysis_version=?');
        foreach($rows as $row){
            if(!self::valid($row)||ManagerGhostAstraService::evidence($pdo,$row[0])!==array_slice($row,0,3)){
                ++$counts['rejected'];
                continue;
            }
            [$job,,, $version,$verdict,$explanation,$advice]=$row;
            $revision=ManagerGhostReviewService::reviewRevision($pdo,$job);
            $case=self::read($pdo,[$job])[$job]['cases'][$revision]??null;
            if(!$case||$case['version']!==$version){
                ++$counts['rejected'];
                continue;
            }
            if($case['analysis']){
                $a=$case['analysis'];
                ++$counts[[$a['verdict'],$a['explanation'],$a['advice']]===[$verdict,$explanation,$advice]?'duplicates':'conflicts'];
                continue;
            }
            $args=[$version,$verdict,$explanation,$advice,gmdate('Y-m-d H:i:s'),$job,$revision];
            $write=$insert;
            if($case['stored_version']!==null){
                $write=$update;
                $args[]=$case['stored_version'];
            }
            $write->execute($args);
            if($write->rowCount()!==1)throw new RuntimeException('analysis_changed');
            ++$counts['inserted'];
        }
        return $counts;
    }
}
