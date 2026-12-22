<?php
declare(strict_types=1);

require_once dirname(__DIR__,2).'/tools/import_ghost_astra.php';

// Isolate the CLI transaction and wire contract. The real matcher has separate domain tests.
final class ManagerGhostAstraService
{
    public static array $received=[];
    public static bool $fail=false;

    public static function counts(PDO $pdo): array
    {
        return ['total'=>(int)$pdo->query('SELECT COUNT(*) FROM fixture_ratings')->fetchColumn(),
            'shared'=>0,'differing'=>0,'private'=>'PRIVATE'];
    }

    public static function ingest(PDO $pdo,array $ratings): array
    {
        if(!$pdo->inTransaction())throw new LogicException('missing transaction');
        self::$received=$ratings;
        $pdo->exec('INSERT INTO fixture_ratings DEFAULT VALUES');
        if(self::$fail)throw new RuntimeException('PRIVATE');
        return ['inserted'=>1,'duplicates'=>count($ratings)-3,'rejected'=>1,'conflicts'=>1,'private'=>'PRIVATE'];
    }
}

final class ManagerGhostAnalysisService
{
    public static array $received=[];

    public static function ingest(PDO $pdo,array $analyses): array
    {
        if(!$pdo->inTransaction())throw new LogicException('missing transaction');
        self::$received=$analyses;
        $pdo->exec('INSERT INTO fixture_analyses DEFAULT VALUES');
        return ['inserted'=>1,'duplicates'=>count($analyses)-1,'rejected'=>0,'conflicts'=>0,'private'=>'PRIVATE'];
    }
}

(static function(): void {
    $pdo=new SetupFixture('sqlite::memory:');
    $pdo->exec('CREATE TABLE fixture_ratings(id INTEGER PRIMARY KEY);
        CREATE TABLE fixture_analyses(id INTEGER PRIMARY KEY);
        CREATE TABLE manager_ghost_astra_import(id INTEGER PRIMARY KEY,setup_key TEXT,setup_until TEXT,setup_sha TEXT,
            last_batch TEXT,last_inserted INTEGER DEFAULT 0,last_duplicates INTEGER DEFAULT 0,
            last_rejected INTEGER DEFAULT 0,last_conflicts INTEGER DEFAULT 0);
        INSERT INTO manager_ghost_astra_import(id) VALUES(1)');
    $sha=str_repeat('a',40);
    $other=str_repeat('f',40);
    $ratings=array_fill(0,4,[str_repeat('c',64),str_repeat('d',64),str_repeat('e',64),'ok','none']);
    $payload=['sha'=>$sha,'batch'=>str_repeat('b',32),'model'=>'gpt-6.3-astra','rubric'=>'ghost-v1','ratings'=>$ratings];
    $run=static fn(string $mode,string $input='',?string $release=null):array=>GhostAstraImport::run($pdo,$mode,$release??$sha,$input);
    $seal=static function(array $key,array $batch,int $pad=0):string {
        $raw=json_encode($batch,JSON_THROW_ON_ERROR);
        return base64_encode(sodium_crypto_box_seal(str_pad($raw,$pad),base64_decode($key['public_key'],true)));
    };
    $state=static fn():array=>$pdo->query('SELECT * FROM manager_ghost_astra_import')->fetch(PDO::FETCH_ASSOC);
    $spent=static fn():bool=>$state()['setup_key']===null&&$state()['setup_sha']===null&&$state()['setup_until']===null;
    $initial=['ok'=>true,'state'=>'status','total'=>0,'shared'=>0,'differing'=>0,'setup_state'=>'not_prepared',
        'last_batch'=>null,'inserted'=>0,'duplicates'=>0,'rejected'=>0,'conflicts'=>0];
    setupCheck($run('status')===$initial&&$run('apply')['state']==='not_prepared'&&$spent(),'Astra import has a separate empty receipt');
    ProjectConfig::$project='other';
    setupCheck(!$run('prepare')['ok']&&$spent(),'Astra import refuses another project');
    ProjectConfig::$project='anytour';
    setupCheck(is_callable([GhostReviewTeamSetup::class,'installed'])&&!$run('prepare','','bad')['ok']
        &&!GhostAstraImport::cli(['import','apply','--expected-sha='.$sha,'extra'])['ok']
        &&$spent(),'Astra import rejects extra arguments or a malformed SHA');
    $key=$run('prepare');
    $expiry=strtotime($key['setup_until']);
    setupCheck(array_keys($key)===['ok','state','public_key','setup_until']&&$key['ok']&&$key['state']==='prepared'
        &&strlen(base64_decode($key['public_key'],true))===32&&$expiry>=time()+895&&$expiry<=time()+900
        &&$key===$run('prepare')&&$run('status')['setup_state']==='prepared','Astra public key survives a repeated prepare for 15 minutes');
    $old=$seal($key,$payload);
    setupCheck($run('apply',$old,$other)['state']==='setup_sha_mismatch'&&$run('prepare')===$key,'Astra key bound to installed release');
    $pdo->exec("UPDATE manager_ghost_astra_import SET setup_until='2000-01-01 00:00:00'");
    setupCheck($run('status')['setup_state']==='expired'&&$run('apply',$old)['state']==='expired'&&$spent(),'Astra key expires');
    foreach(['plaintext','old key','extra byte','oversized','sha','batch','model','rubric','extra field','empty','too many'] as $name){
        $key=$run('prepare');
        $input=match($name){
            'plaintext'=>json_encode($payload,JSON_THROW_ON_ERROR),
            'old key'=>$old,
            'extra byte'=>$seal($key,$payload).'!',
            'oversized'=>str_repeat('A',60001),
            'sha'=>$seal($key,['sha'=>$other]+$payload),
            'batch'=>$seal($key,['batch'=>str_repeat('A',32)]+$payload),
            'model'=>$seal($key,['model'=>'other']+$payload),
            'rubric'=>$seal($key,['rubric'=>'other']+$payload),
            'extra field'=>$seal($key,['PRIVATE'=>1]+$payload),
            'empty'=>$seal($key,['ratings'=>[]]+$payload),
            'too many'=>$seal($key,['ratings'=>array_fill(0,176,$ratings[0])]+$payload),
        };
        setupCheck($run('apply',$input)===['ok'=>false,'state'=>'invalid_envelope']&&$spent()
            &&!ManagerGhostAstraService::$received&&$run('status')===$initial,'Astra rejects and consumes key for '.$name);
    }
    $key=$run('prepare');
    $box=$seal($key,$payload);
    $outcome=['inserted'=>1,'duplicates'=>1,'rejected'=>1,'conflicts'=>1];
    $receipt=array_replace($initial,['total'=>1,'last_batch'=>$payload['batch']],$outcome);
    setupCheck($run('apply',$box)===['ok'=>true,'state'=>'applied']+$outcome&&ManagerGhostAstraService::$received===$ratings
        &&$spent()&&$run('status')===$receipt,'Astra ratings forwarded intact, only counters and batch retained in status');
    setupCheck($run('apply',$box)['state']==='not_prepared'
        &&$run('apply',$seal($run('prepare'),$payload))===['ok'=>false,'state'=>'batch_replayed']
        &&$spent()&&$run('status')===$receipt,'Astra rejects replay even with a fresh key');
    $payload['batch']=str_repeat('1',32);
    ManagerGhostAstraService::$fail=true;
    setupCheck($run('apply',$seal($run('prepare'),$payload))===['ok'=>false,'state'=>'setup_unavailable']
        &&$spent()&&$run('status')===$receipt,'Astra partial ingest rolled back, previous receipt preserved');
    ManagerGhostAstraService::$fail=false;
    $payload['ratings']=array_fill(0,175,$ratings[0]);
    $box=$seal($run('prepare'),$payload,45000-SODIUM_CRYPTO_BOX_SEALBYTES);
    $pdo->lostReceipt=true;
    setupCheck(strlen($box)===60000&&$run('apply',$box)===['ok'=>false,'state'=>'outcome_unknown'],'Astra handles maximum envelope and ambiguous commit');
    $pdo->lostReceipt=false;
    setupCheck($spent()&&$run('status')===array_replace($receipt,['total'=>2,'last_batch'=>$payload['batch'],'duplicates'=>172])
        &&ManagerGhostAstraService::$received===$payload['ratings'],'Astra readback confirms all 175 items without repeating the batch');

    $previous=$run('status');
    $record=[...array_slice($ratings[0],0,3),str_repeat('f',64),'minor','Клиент уже указал город.','Уточнить только даты.'];
    $analysis=['sha'=>$sha,'batch'=>str_repeat('9',32),'kind'=>'ghost-analysis-v1','analyses'=>[$record]];
    foreach([
        'unknown kind'=>['kind'=>'ghost-analysis-v2']+$analysis,
        'mixed envelopes'=>$analysis+$payload,
        'wrong collection'=>['sha'=>$sha,'batch'=>$analysis['batch'],'kind'=>$analysis['kind'],'ratings'=>[$record]],
        'extra field'=>['extra'=>1]+$analysis,
        'not a list'=>['analyses'=>['record'=>$record]]+$analysis,
        'empty'=>['analyses'=>[]]+$analysis,
        'over limit'=>['analyses'=>array_fill(0,26,$record)]+$analysis,
        'wrong release'=>['sha'=>$other]+$analysis,
    ] as $name=>$invalid){
        setupCheck($run('apply',$seal($run('prepare'),$invalid))===['ok'=>false,'state'=>'invalid_envelope']&&$spent()
            &&!ManagerGhostAnalysisService::$received&&$run('status')===$previous,'Analysis rejects '.$name);
    }
    $outcome=['inserted'=>1,'duplicates'=>0,'rejected'=>0,'conflicts'=>0];
    $receipt=array_replace($previous,['last_batch'=>$analysis['batch']],$outcome);
    setupCheck($run('apply',$seal($run('prepare'),$analysis))===['ok'=>true,'state'=>'applied']+$outcome
        &&ManagerGhostAnalysisService::$received===[$record]&&ManagerGhostAstraService::$received===$payload['ratings']
        &&$spent()&&$run('status')===$receipt,'Analysis uses only its own writer and returns only aggregate counters');
    setupCheck($run('apply',$seal($run('prepare'),$analysis))===['ok'=>false,'state'=>'batch_replayed']
        &&$spent()&&$run('status')===$receipt,'Analysis rejects replay without losing the receipt');
    $analysis['batch']=str_repeat('2',32);
    $analysis['analyses']=array_fill(0,25,$record);
    $box=$seal($run('prepare'),$analysis);
    $pdo->lostReceipt=true;
    setupCheck($run('apply',$box)===['ok'=>false,'state'=>'outcome_unknown']
        &&$spent()&&$run('status')===array_replace($receipt,['last_batch'=>$analysis['batch'],'duplicates'=>24])
        &&(int)$pdo->query('SELECT COUNT(*) FROM fixture_analyses')->fetchColumn()===2,
        'Analysis confirms a full batch after a lost response without replaying it');
})();
