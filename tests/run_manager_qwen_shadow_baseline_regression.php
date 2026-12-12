<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__.'/fixtures/regional_access_schema.php';
require_once dirname(__DIR__).'/services/ManagerQwenShadowBaselineReader.php';

function baselineCheck(string $name, bool $result): void
{
    if (!$result) throw new RuntimeException('FAIL '.$name);
    echo 'PASS '.$name."\n";
}

$noSeen = static fn(array $candidate): bool => false;
$now = time();
$empty = new ManagerQwenShadowBaselineReader(new PDO('sqlite::memory:'), []);
baselineCheck('default empty allowlist does not query any source table', $empty->next($noSeen, $now) === null);

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
(new ReflectionProperty(ConversationDb::class, 'pdo'))->setValue(null, $pdo);
ProjectConfig::resetForTests(['id' => 'anytour', 'brand' => ['name' => 'AnyTour']]);
regionalAccessFixtureSchema($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
CREATE TABLE managers(id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
CREATE TABLE conversations(id INTEGER PRIMARY KEY,project_key TEXT,source_id INTEGER,channel TEXT,status TEXT,manager_id INTEGER,
    started_at TEXT,last_message_at TEXT,is_test INTEGER);
CREATE TABLE conversation_sources(id INTEGER,primary_group_id INTEGER,fallback_mode TEXT,fallback_group_id INTEGER,fallback_after_minutes INTEGER,is_active INTEGER);
CREATE TABLE manager_group_members(manager_id INTEGER,group_id INTEGER);
CREATE TABLE manager_personal_workspace_states(manager_id INTEGER,state_json TEXT);
CREATE TABLE manager_ai_drafts(draft_id TEXT PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,project_key TEXT,context_revision TEXT,
    instruction_revision TEXT,latest_message_id INTEGER,created_at TEXT,proposal_json BLOB,preparation_job_id TEXT);
CREATE TABLE manager_ai_draft_inputs(draft_id TEXT PRIMARY KEY,input_json BLOB,input_sha256 TEXT);
CREATE TABLE manager_prepared_replies(job_id TEXT PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,project_key TEXT,
    context_revision TEXT,instruction_revision TEXT,latest_message_id INTEGER,status TEXT,proposal_json BLOB,proposal_sha256 TEXT,
    created_at TEXT,prepared_at TEXT,purpose TEXT);
CREATE TABLE manager_prepared_reply_inputs(receipt_id TEXT PRIMARY KEY,job_id TEXT,packet_json BLOB,packet_sha256 TEXT,issued_at TEXT);
CREATE TABLE manager_prepared_reply_input_links(job_id TEXT PRIMARY KEY,receipt_id TEXT);
INSERT INTO projects VALUES(1,'anytour','AnyTour',1),(2,'neighbor','Neighbor',1);
INSERT INTO managers VALUES(7,'fixture','','manager','',1,1),(8,'other','','manager','',1,1),
    (9,'inactive','','manager','',0,1),(10,'neighbor','','manager','',1,1),(11,'unassigned_project','','manager','',1,1);
INSERT INTO manager_projects VALUES(7,1),(8,1),(9,1),(10,2),(11,2);
INSERT INTO conversation_sources VALUES(1,1,'none',NULL,0,1);
INSERT INTO manager_group_members VALUES(7,1),(8,1),(9,1),(10,1),(11,1);
INSERT INTO conversations VALUES
    (1,'anytour',1,'telegram','manager',7,'2026-10-25 09:59:00','2026-10-25 10:00:00',0),
    (101,'anytour',1,'telegram','manager',7,'2026-10-25 09:59:00','2026-10-25 10:00:00',0),
    (102,'anytour',1,'telegram','manager',7,'2026-10-25 09:59:00','2026-10-25 10:00:00',1),
    (103,'anytour',1,'telegram','manager',8,'2026-10-25 09:59:00','2026-10-25 10:00:00',0),
    (104,'anytour',1,'telegram','manager',9,'2026-10-25 09:59:00','2026-10-25 10:00:00',0),
    (105,'neighbor',1,'telegram','manager',10,'2026-10-25 09:59:00','2026-10-25 10:00:00',0),
    (106,'anytour',1,'telegram','manager',11,'2026-10-25 09:59:00','2026-10-25 10:00:00',0);
SQL);

$revision = str_repeat('c', 64);
$instructions = str_repeat('b', 64);
$proposal = ['ok'=>true,'should_draft'=>true,'draft'=>'Synthetic answer','next_action'=>'answer_question',
    'reason'=>'Synthetic reason','checks'=>[],'evidence_message_ids'=>[29],'history_incomplete'=>false];
$proposalJson = ManagerAiDraftProposal::json($proposal);
$context = ['conversation_id'=>101,'as_of_message_id'=>29,'history_incomplete'=>false,
    'media_unread'=>false,'selections_link_unread'=>false,'verified_company_facts'=>[],
    'messages'=>[['id'=>29,'sender_type'=>'customer','text'=>'Synthetic question']]];
$utc = static fn(int $time): string => gmdate('Y-m-d H:i:s', $time);
$id = static fn(int $i): string => sprintf('%032x', $i);
$manual = static function(int $i, int $at, array $overrides = [], array $images = [], ?string $mirror = null,
    int $manager = 7, string $project = 'anytour')
    use ($pdo, $id, $utc, $context, $proposalJson, $revision, $instructions): void {
    $bound = array_replace($context, $overrides);
    $input = ManagerAiDraftInputEvidence::capture($bound, 'Synthetic manual instructions', $images);
    if ($input === null) throw new RuntimeException('invalid_fixture_manual_input');
    $pdo->prepare('INSERT INTO manager_ai_drafts VALUES(?,?,?,?,?,?,29,?,?,?)')
        ->execute([$id($i),$bound['conversation_id'],$manager,$project,$revision,$instructions,$utc($at),$proposalJson,$mirror]);
    $pdo->prepare('INSERT INTO manager_ai_draft_inputs VALUES(?,?,?)')->execute([$id($i),$input->json(),$input->hash()]);
};
$prepared = static function(string $job, string $purpose, int $at, bool $linked = true,
    int $manager = 7, int $conversation = 101, string $project = 'anytour')
    use ($pdo, $utc, $context, $proposalJson, $revision, $instructions): array {
    $packet = ['ok'=>true,'job_id'=>$job,'revision'=>$revision,'preparation_scope'=>$purpose==='background'?'assigned_manager':'opened_chat',
        'latest_message_id'=>29,'context'=>array_replace($context, ['conversation_id'=>$conversation]),
        'company_knowledge'=>['facts'=>[],'revision'=>str_repeat('a',64)],
        'instructions'=>'Initial receipt, never selected','instruction_revision'=>$instructions];
    $older = ManagerPreparedInputEvidence::capture($packet);
    $packet['instructions'] = 'Winning receipt instructions';
    $winner = ManagerPreparedInputEvidence::capture($packet);
    if (!$older || !$winner) throw new RuntimeException('invalid_fixture_prepared_input');
    $winnerId = hash('sha256', $job.'winner');
    $pdo->prepare("INSERT INTO manager_prepared_replies VALUES(?,?,?,?,?,?,29,'ready',?,?,?,?,?)")
        ->execute([$job, $conversation, $manager, $project, $revision, $instructions, $proposalJson,
            hash('sha256', $proposalJson), $utc($at-3), $utc($at), $purpose]);
    $insert = $pdo->prepare('INSERT INTO manager_prepared_reply_inputs VALUES(?,?,?,?,?)');
    $insert->execute([hash('sha256', $job.'early'), $job, $older->json(), $older->hash(), $utc($at-2)]);
    $insert->execute([$winnerId, $job, $winner->json(), $winner->hash(), $utc($at-1)]);
    if ($linked) $pdo->prepare('INSERT INTO manager_prepared_reply_input_links VALUES(?,?)')->execute([$job, $winnerId]);
    return [$winnerId, $winner->hash()];
};

$job = str_repeat('d', 64);
[$winningReceipt, $winningHash] = $prepared($job,'background',$now-10);
$prepared(str_repeat('e',64),'background',$now-32,false);
$prepared(str_repeat('f',64),'open_chat',$now-33);
$otherJob = str_repeat('a',64);
[, $otherWinningHash] = $prepared($otherJob,'background',$now-20,true,8,103);
$foreignJob = str_repeat('1',64);
$prepared($foreignJob,'background',$now-40,true,10,105,'neighbor');
$inactiveJob = str_repeat('2',64);
$prepared($inactiveJob,'background',$now-39,true,9,104);
$lostProjectJob = str_repeat('3',64);
$prepared($lostProjectJob,'background',$now-38,true,11,106);
$manual(1,$now-38,['conversation_id'=>1]);
$manual(2,$now-37,['conversation_id'=>102]);
$manual(3,$now-36,['conversation_id'=>103],[],null,8);
$manual(4,$now-35,[],[],$job);
$manual(5,$now-34,['history_incomplete'=>true]);
$manual(6,$now-33,['media_unread'=>true]);
$manual(7,$now-32,[],[['type'=>'input_image','image_url'=>'data:image/png;base64,QQ==','detail'=>'high']]);
$manual(8,$now-31);
$manual(9,$now-86500);
$pdo->prepare('UPDATE manager_ai_draft_inputs SET input_sha256=? WHERE draft_id=?')->execute([str_repeat('0',64),$id(8)]);
$manual(10,$now-7);
$manual(11,$now-6,[
    'origin_posts'=>['current'=>['entry_id'=>77,'version_id'=>9,'media_unread'=>false]],
    'photo_evidence'=>[['kind'=>'origin_post','status'=>'attached','entry_id'=>77,'version_id'=>9,'image_index'=>1]],
], [['type'=>'input_image','image_url'=>'data:image/png;base64,QQ==','detail'=>'high']]);
$manual(12,$now-48,['conversation_id'=>104],[],null,9);
$manual(13,$now-47,['conversation_id'=>105],[],null,10,'neighbor');
$manual(14,$now-46,['conversation_id'=>106],[],null,11);
$pdo->exec('PRAGMA query_only=ON');
$reader = new ManagerQwenShadowBaselineReader($pdo,[7]);
$first = $reader->next($noSeen,$now,[],$afterFirst);
baselineCheck('manual comparison is first, after rejecting corrupt, mirrored, partial, fixture and foreign inputs',
    $first['lane']==='manual' && $first['baseline_id']===$id(10) && $first['external_model_input']==='unknown'
    && $first['coverage']===['text_complete'=>true,'baseline_image_count'=>0,'images_supplied'=>0,'images_omitted'=>false]
    && $reader->stillAdmitted($first,$now));
$second = $reader->next($noSeen,$now,$afterFirst,$afterSecond);
baselineCheck('lane fairness selects only the winning receipt of the minute preparation',
    $second['lane']==='prepared' && $second['baseline_id']===$job && $second['input_sha256']===$winningHash
    && $second['context']['instructions']==='Winning receipt instructions' && $reader->stillAdmitted($second,$now));
baselineCheck('cursor contains no baseline dialogue content', !str_contains(json_encode($afterSecond), 'Synthetic'));
$caption = $reader->next($noSeen,$now,$afterSecond,$afterCaption);
baselineCheck('bound publication caption can compare in text mode; only its image manifest is retained',
    $caption['baseline_id']===$id(11)
    && $caption['coverage']===['text_complete'=>true,'baseline_image_count'=>1,'images_supplied'=>0,'images_omitted'=>true]
    && count($caption['context']['image_manifest'])===1
    && !str_contains(json_encode($caption), 'base64,') && $reader->stillAdmitted($caption,$now));
$allReader = new ManagerQwenShadowBaselineReader($pdo,'all');
$allManual = $allReader->next($noSeen,$now,[],$allManualAfter);
$allPrepared = $allReader->next($noSeen,$now,$allManualAfter,$allPreparedAfter);
baselineCheck('all scope finds an eligible manager outside the explicit list in both lanes',
    $allManual['lane']==='manual' && $allManual['manager_id']===8 && $allManual['baseline_id']===$id(3)
    && $allPrepared['lane']==='prepared' && $allPrepared['manager_id']===8 && $allPrepared['baseline_id']===$otherJob
    && $allPrepared['input_sha256']===$otherWinningHash && $allReader->stillAdmitted($allManual,$now)
    && $allReader->stillAdmitted($allPrepared,$now));
$ineligible = [$id(12), $id(13), $id(14), $foreignJob, $inactiveJob, $lostProjectJob];
baselineCheck('all scope excludes inactive accounts, a different project and missing AnyTour grants across both lanes',
    $allReader->next(static fn(array $row):bool=>!in_array($row['baseline_id'],$ineligible,true),$now)===null);
$pdo->exec('PRAGMA query_only=OFF');
$pdo->exec('DELETE FROM manager_projects WHERE manager_id=8 AND project_id=1');
baselineCheck('same all-scope reader observes revoked membership for both selected lanes',
    !$allReader->stillAdmitted($allManual,$now) && !$allReader->stillAdmitted($allPrepared,$now));
$pdo->exec('INSERT INTO manager_projects VALUES(8,1)');
baselineCheck('all scope re-admits a currently authorized member without a configured ID list',
    $allReader->stillAdmitted($allManual,$now) && $allReader->stillAdmitted($allPrepared,$now));
$pdo->exec('DELETE FROM manager_group_members WHERE manager_id=8');
baselineCheck('all scope still enforces current routing for both lanes',
    !$allReader->stillAdmitted($allManual,$now) && !$allReader->stillAdmitted($allPrepared,$now));
$pdo->exec('INSERT INTO manager_group_members VALUES(8,1)');
$stop = ManagerPreparationPolicy::apply(null,['scope'=>'stop_all'],$now);
$pdo->prepare('INSERT INTO manager_personal_workspace_states VALUES(8,?)')->execute([json_encode(['ai_preparation'=>$stop])]);
baselineCheck('all scope still enforces the manager personal pause for both lanes',
    !$allReader->stillAdmitted($allManual,$now) && !$allReader->stillAdmitted($allPrepared,$now));
$pdo->exec('DELETE FROM manager_personal_workspace_states WHERE manager_id=8');
$pdo->prepare('UPDATE manager_prepared_reply_inputs SET packet_sha256=? WHERE receipt_id=?')->execute([str_repeat('0',64),$winningReceipt]);
baselineCheck('an invalid winner never selects an earlier issued receipt',
    !$reader->stillAdmitted($second,$now) && $reader->next(static fn(array $row):bool=>$row['lane']==='manual',$now)===null);
$pdo->exec('DELETE FROM manager_group_members WHERE manager_id=7');
baselineCheck('source access loss invalidates a selected baseline', !$reader->stillAdmitted($first,$now));
$pdo->exec('INSERT INTO manager_group_members VALUES(7,1)');
$stop = ManagerPreparationPolicy::apply(null,['scope'=>'stop_all'],$now);
$pdo->prepare('INSERT INTO manager_personal_workspace_states VALUES(7,?)')->execute([json_encode(['ai_preparation'=>$stop])]);
baselineCheck('a personal pause prevents current shadow admission', !$reader->stillAdmitted($first,$now));
$pdo->exec('DELETE FROM manager_personal_workspace_states');
$pdo->exec('DELETE FROM manager_ai_draft_inputs; DELETE FROM manager_ai_drafts;');
for ($i=20; $i<=38; ++$i) $manual($i,$now-60);
$skipped = static fn(array $row): bool => $row['baseline_id'] !== $id(38);
$pdo->exec('PRAGMA query_only=ON');
baselineCheck('a bounded page with unseen work behind already processed rows keeps a cursor',
    $reader->next($skipped,$now,[],$nextPage)===null && isset($nextPage['manual']['baseline_id']));
$last = $reader->next($skipped,$now,$nextPage,$end);
baselineCheck('next page reaches an unseen row with equal capture timestamps',
    $last['lane']==='manual' && $last['baseline_id']===$id(38));
$pdo->exec('PRAGMA query_only=OFF');
$pdo->exec("UPDATE conversations SET manager_id=8 WHERE id=101");
baselineCheck('owner reassignment invalidates an already admitted case', !$reader->stillAdmitted($last,$now));
