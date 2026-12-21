<?php
declare(strict_types=1);

if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once dirname(__DIR__).'/tools/setup_ghost_review_team.php';
require_once dirname(__DIR__).'/services/ManagerGhostReviewTeam.php';

final class ProjectConfig
{
    public static string $project='anytour';
    public static function projectId(): string {return self::$project;}
}
// The archive has its own integration suite. Verify only the aggregate crossing this boundary.
final class ManagerGhostReviewService
{
    public static function readiness(PDO $pdo): array
    {
        $size=ManagerGhostReviewTeam::read($pdo)['team_size'];
        return ['ready_reviewers'=>$size,'distinct_next'=>$size?1:0];
    }
    public static function archiveCount(PDO $pdo): int {return $pdo->inTransaction()?23:0;}
}
final class SetupFixture extends PDO
{
    public bool $lostReceipt=false;
    public function commit(): bool
    {
        $ok=parent::commit();
        if($this->lostReceipt)throw new RuntimeException('fixture_lost_receipt');
        return $ok;
    }
}

function setupCheck(bool $ok,string $label): void
{
    if(!$ok){fwrite(STDERR,"FAIL ".$label."\n");exit(1);}
    echo "PASS ".$label."\n";
}

$pdo=new SetupFixture('sqlite::memory:');
$pdo->exec("PRAGMA foreign_keys=ON;
    CREATE TABLE managers(id INTEGER PRIMARY KEY,display_name TEXT,login TEXT,role TEXT,is_active INTEGER);
    CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,is_active INTEGER);
    CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
    INSERT INTO projects VALUES(1,'anytour',1)");
$migration=file_get_contents(dirname(__DIR__).'/migrations/124_manager_ghost_review_team.sql');
$pdo->exec(preg_replace('/\) ENGINE=.*$/m',');',$migration));
$labels=[];
foreach(range(1,7) as $id){
    $labels[$id]='Тестовый сотрудник '.$id;
    $pdo->prepare("INSERT INTO managers VALUES(?,?,?,'manager',1)")->execute([$id,$labels[$id],'fixture-'.$id]);
    $pdo->prepare('INSERT INTO manager_projects VALUES(?,1)')->execute([$id]);
}
$sha=str_repeat('b',40);
$other=str_repeat('d',40);
$names=[$labels[7],$labels[2],$labels[4],$labels[6]];
$run=static fn(string $mode,string $input='',?string $release=null):array=>GhostReviewTeamSetup::run($pdo,$mode,$release??$sha,$input);
$seal=static fn(array $key,array $batch,?string $release=null):string=>base64_encode(sodium_crypto_box_seal(
    json_encode(['sha'=>$release??$sha,'names'=>$batch],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),base64_decode($key['public_key'],true)));
$row=static fn():array=>$pdo->query('SELECT * FROM manager_ghost_review_team WHERE id=1')->fetch(PDO::FETCH_ASSOC);
$spent=static fn():bool=>$row()['setup_key']===null&&$row()['setup_sha']===null&&$row()['setup_until']===null;

setupCheck($run('status')===['ok'=>true,'state'=>'status','setup_state'=>'not_prepared','team_size'=>0,
    'team_revision'=>0,'team_state'=>'pending','active_managers'=>7,'active_admins'=>0,'archive_count'=>23,'ready_reviewers'=>0,'distinct_next'=>0]&&$spent(),'aggregate status, seven active accounts');
ProjectConfig::$project='other';
setupCheck(!$run('prepare')['ok']&&$spent(),'other project denied');
ProjectConfig::$project='anytour';
setupCheck(!$run('prepare','','bad')['ok']&&!GhostReviewTeamSetup::cli(['setup','apply','--expected-sha='.$sha,'extra'])['ok']
    &&$spent(),'invalid release or additional CLI arguments rejected');

$key=$run('prepare');
$deadline=strtotime($key['setup_until']);
setupCheck(array_keys($key)===['ok','state','public_key','setup_until']&&$key['ok']&&$key['state']==='prepared'
    &&strlen(base64_decode($key['public_key'],true))===32&&$deadline>=time()+895&&$deadline<=time()+900
    &&$run('prepare')===$key&&$run('status')['setup_state']==='prepared','one public key, stable for fifteen minutes');
$box=$seal($key,$names);
setupCheck($run('apply',$box,$other)['state']==='setup_sha_mismatch'&&$run('prepare')===$key,'release binding under lock');
$pdo->exec("UPDATE manager_ghost_review_team SET setup_until='2000-01-01 00:00:00'");
setupCheck($run('apply',$box)['state']==='expired'&&$spent(),'expired key is consumed');
foreach(['plaintext','wrong release','old key','wrong cardinality','duplicate','unknown','oversized'] as $case){
    $key=$run('prepare');
    $input=match($case){
        'plaintext'=>json_encode($names,JSON_THROW_ON_ERROR),
        'wrong release'=>$seal($key,$names,$other),
        'old key'=>$box,
        'wrong cardinality'=>$seal($key,array_slice($names,0,3)),
        'duplicate'=>$seal($key,[$names[0],...array_slice($names,0,3)]),
        'unknown'=>$seal($key,['missing',...array_slice($names,0,3)]),
        'oversized'=>str_repeat('A',8193),
    };
    setupCheck($run('apply',$input)===['ok'=>false,'state'=>$case==='unknown'?'team_mismatch':'invalid_envelope']
        &&$spent()&&(int)$row()['revision']===0,'reject and consume key: '.$case);
}
// Preserve existing label-only imports and accept an exact mix of roles and staff numbers.
$pdo->exec("UPDATE managers SET role='admin' WHERE id IN (2,4,7);
    UPDATE managers SET display_name='fixture-7' WHERE id=1");
$targets=[['role'=>'admin','name'=>'Fixture-7'],['role'=>'admin','name'=>$labels[2]],
    ['role'=>'admin','name'=>$labels[4]],['role'=>'manager','id'=>6]];
$typed=static fn(array $key,array $batch):string=>base64_encode(sodium_crypto_box_seal(
    json_encode(['sha'=>$sha,'reviewers'=>$batch],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),base64_decode($key['public_key'],true)));
foreach([['role'=>'admin','id'=>6],['role'=>'manager','id'=>71],['role'=>'admin','id'=>7],
    ['role'=>'manager','id'=>'6'],['role'=>'manager','id'=>6,'name'=>'other'],['role'=>'other','id'=>6]] as $bad){
    $key=$run('prepare');
    $badInput=$typed($key,[...array_slice($targets,0,3),$bad]);
    setupCheck(!$run('apply',$badInput)['ok']&&$spent()&&(int)$row()['revision']===0,
        'typed selection rejects wrong roles, unknown or duplicate IDs and ambiguous inputs');
}
$key=$run('prepare');
$box=$typed($key,$targets);
$pdo->lostReceipt=true;
setupCheck($run('apply',$box."\n")===['ok'=>false,'state'=>'outcome_unknown'],'ambiguous commit has no retry');
$pdo->lostReceipt=false;
setupCheck($run('status')===['ok'=>true,'state'=>'status','setup_state'=>'already_configured','team_size'=>4,
    'team_revision'=>1,'team_state'=>'auto','active_managers'=>4,'active_admins'=>3,'archive_count'=>23,'ready_reviewers'=>4,'distinct_next'=>1]&&$spent()
    &&array_column(array_filter(ManagerGhostReviewTeam::read($pdo)['roster'],static fn($r)=>$r['selected']),'id')===[2,4,6,7],
    'status recovers the committed selection without disclosing names');
setupCheck(!$run('apply',$box)['ok']&&!$run('prepare')['ok']&&(int)$row()['revision']===1,'replay cannot overwrite the team');
$pdo->beginTransaction();
setupCheck(ManagerGhostReviewTeam::save($pdo,1,['reviewer_ids'=>[1,2,3,4],'team_revision'=>1])===null,'manual selection after bootstrap');
$pdo->commit();
$before=$row();
setupCheck(!$run('prepare')['ok']&&!$run('apply',$box)['ok']&&$run('status')['team_state']==='manual'
    &&$row()===$before,'administrator selection remains authoritative');

require_once __DIR__.'/support/ghost-astra-import.php';
