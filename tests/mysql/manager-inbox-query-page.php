<?php
declare(strict_types=1);
require_once __DIR__.'/../fixtures/regional_access_schema.php';

// Actual native MySQL only, in an explicitly empty loopback fixture schema.
// No application configuration, credentials, production connections or sends.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dsn = getenv('MANAGER_INBOX_QUERY_TEST_MYSQL_DSN');
if (!is_string($dsn) || !preg_match('/\Amysql:host=(127\.0\.0\.1|localhost|mysql);(?:port=([0-9]{1,5});)?dbname=manager_inbox_query_page_test;charset=utf8mb4\z/D', $dsn)) {
    fwrite(STDERR, "Explicit ephemeral native inbox fixture configuration is required\n"); exit(1);
}
$user = getenv('MANAGER_INBOX_QUERY_TEST_MYSQL_USER');
$password = getenv('MANAGER_INBOX_QUERY_TEST_MYSQL_PASSWORD');
if (!is_string($user) || $user === '' || !is_string($password)) { fwrite(STDERR, "Explicit native fixture credentials are required\n"); exit(1); }

require_once dirname(__DIR__, 2) . '/services/ManagerConversationService.php';
require_once dirname(__DIR__, 2) . '/services/ManagerQueueProjectionService.php';
require_once dirname(__DIR__, 2) . '/services/MigrationRunner.php';

final class InboxPageNativePdo extends PDO
{
    public int $executeCount = 0;
    public int $queryCount = 0;
    public ?string $listSql = null;
    public ?array $listArgs = null;
    public float $listExecuteMs = 0.0;
    public array $listWork = [];
    public bool $detailProfile = false;
    public int $detailVisibilityCount = 0;
    public float $detailExecuteMs = 0.0;
    public float $detailFetchMs = 0.0;
    public array $detailWork = [];

    public function resetEvidence(): void
    {
        $this->executeCount = $this->queryCount = 0;
        $this->listSql = null; $this->listArgs = null; $this->listExecuteMs = 0.0;
        $this->listWork = [];
        $this->detailExecuteMs = $this->detailFetchMs = 0.0;
        $this->detailVisibilityCount = 0;
        $this->detailWork = [];
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        ++$this->queryCount;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

final class InboxPageNativeStatement extends PDOStatement
{
    protected function __construct(private InboxPageNativePdo $database) {}

    public function execute(?array $params = null): bool
    {
        ++$this->database->executeCount;
        $isList = str_starts_with($this->queryString, 'SELECT c.id,c.project_key');
        if ($isList) { $this->database->listSql = $this->queryString; $this->database->listArgs = $params; }
        if ($isList && $this->database->detailProfile) ++$this->database->detailVisibilityCount;
        $started = hrtime(true);
        try { return parent::execute($params); }
        finally {
            $elapsed = (hrtime(true) - $started) / 1e6;
            if ($isList) $this->database->listExecuteMs += $elapsed;
            if ($this->database->detailProfile) $this->database->detailExecuteMs += $elapsed;
        }
    }

    public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
    {
        $started=hrtime(true);$rows=parent::fetchAll($mode,...$args);
        if($this->database->detailProfile){
            $this->database->detailFetchMs+=(hrtime(true)-$started)/1e6;
            $page=str_starts_with($this->queryString,'SELECT id,direction,sender_type,text,created_at,sender_id');
            $metadata=str_starts_with($this->queryString,'SELECT id,channel,direction,metadata_json FROM messages');
            if($page||$metadata){
                $bytes=0;$metadataSlots=0;$metadataRows=0;$metadataBytes=0;
                foreach($rows as $row){
                    foreach($row as $value)$bytes+=strlen((string)$value);
                    if(array_key_exists('metadata_json',$row)){$metadataSlots++;if($row['metadata_json']!==null){$metadataRows++;$metadataBytes+=strlen((string)$row['metadata_json']);}}
                }
                $this->database->detailWork[]=['kind'=>$page?'page':'metadata','rows'=>count($rows),'value_bytes'=>$bytes,'metadata_slots'=>$metadataSlots,'metadata_rows'=>$metadataRows,'metadata_bytes'=>$metadataBytes];
            }
        }
        if(str_starts_with($this->queryString,'SELECT c.id,c.project_key')){
            $bytes=0;foreach($rows as $row)foreach($row as $value)$bytes+=strlen((string)$value);
            $this->database->listWork[]=['rows'=>count($rows),'columns'=>$rows?count($rows[0]):0,'value_bytes'=>$bytes];
        }
        return$rows;
    }
}

$passed = 0;
function inboxNativeCheck(string $label, bool $condition): void
{
    global $passed;
    if (!$condition) throw new RuntimeException('FAIL ' . $label);
    ++$passed; echo 'PASS ' . $label . "\n";
}

/** Load only the pinned, repository-owned production source under a test name. */
function inboxNativeBaseline(): void
{
    $path = getenv('MANAGER_INBOX_QUERY_BASELINE_FILE');
    if (!is_string($path) || !is_file($path) || !is_readable($path)) throw new RuntimeException('baseline_missing');
    $source = (string)file_get_contents($path);
    if (hash('sha256', $source) !== 'ecbd74848d10d0c4c3d91fcd8a38af63b490ee3793c6e9b1e5e987f23140e636') throw new RuntimeException('baseline_identity_mismatch');
    $source = str_replace('class ManagerConversationService', 'class BaselineManagerConversationService', $source, $replacements);
    if ($replacements !== 1) throw new RuntimeException('baseline_class_mismatch');
    $code = '';
    foreach (token_get_all($source) as $token) {
        if (!is_array($token)) { $code .= $token; continue; }
        if ($token[0] === T_OPEN_TAG) continue;
        $code .= $token[0] === T_DIR ? var_export(dirname(__DIR__, 2) . '/services', true) : $token[1];
    }
    eval($code);
}

function inboxNativeRun(InboxPageNativePdo $pdo, string $class, array $arguments): array
{
    $pdo->resetEvidence(); $metadata = null;
    $started = hrtime(true);
    $callArguments = $arguments; $callArguments[] =& $metadata;
    $rows = $class::list(...$callArguments);
    $elapsed = (hrtime(true) - $started) / 1e6;
    return ['rows'=>$rows,'metadata'=>$metadata,'ms'=>$elapsed,'sql_count'=>$pdo->executeCount + $pdo->queryCount,
        'list_execute_ms'=>$pdo->listExecuteMs,'sql'=>$pdo->listSql,'args'=>$pdo->listArgs];
}

function inboxNativePair(InboxPageNativePdo $pdo, string $label, array $arguments, ?int $redactedLikeFixtureId = null): array
{
    global $fixtures;
    $before = inboxNativeRun($pdo, BaselineManagerConversationService::class, $arguments);
    $after = inboxNativeRun($pdo, ManagerConversationService::class, $arguments);
    $expectedRows=$before['rows'];
    $queue=$arguments[1];
    if(in_array($queue,['waiting','attention'],true)){
        // These retained messages have no recording clocks. The independently
        // seeded pending flags therefore rank by the explicit unknown-time ID
        // tie-break, before the unchanged customer/project/ownership/ACL cap.
        $pending=array_keys(array_filter($fixtures,static fn(array $row):bool=>$row['pending']));
        $mid=(int)$arguments[0];$admin=$pdo->query('SELECT role FROM managers WHERE id='.$mid)->fetchColumn()==='admin';
        $sql='SELECT c.id FROM conversations c JOIN customers cu ON cu.id=c.customer_id WHERE c.is_test=0 AND c.id IN ('.implode(',',array_map('intval',$pending)).') AND EXISTS(SELECT 1 FROM manager_projects mp JOIN projects p ON p.id=mp.project_id WHERE mp.manager_id=? AND p.project_key=c.project_key AND p.is_active=1)';$args=[$mid];
        if($queue==='waiting'||!$admin){$sql.=' AND (c.manager_id IS NULL OR c.manager_id=?)';$args[]=$mid;}
        if($arguments[3]!=='*'){$sql.=' AND c.project_key=?';$args[]=$arguments[3];}
        if(array_slice($arguments,4)!==['','',0,[]])throw new RuntimeException('Unreviewed waiting-oracle filters');
        $q=$pdo->prepare($sql.' ORDER BY c.id ASC LIMIT 200');$q->execute($args);$candidateIds=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));
        // Only the old owner supplies post-cap routing visibility and legacy
        // display fields; it cannot supply the new pending population or rank.
        $reference=inboxNativeRun($pdo,BaselineManagerConversationService::class,[$mid,'all',200,$arguments[3],'','',0,['ids'=>$candidateIds]]);
        $byId=array_column($reference['rows'],null,'id');$expectedRows=[];
        foreach($candidateIds as $id)if(isset($byId[$id]))$expectedRows[]=$byId[$id];
        inboxNativeCheck($label.' uses independently seeded current waits and unknown-time rank before the ACL cap',array_column($after['rows'],'id')===array_column($expectedRows,'id')&&$after['metadata']===['candidate_count'=>count($candidateIds),'limit_reached'=>count($candidateIds)===200]);
    }else inboxNativeCheck($label.' preserves the exact legacy candidate metadata',$before['metadata']===$after['metadata']);
    if ($redactedLikeFixtureId !== null) {
        $redactedLikeRows=0;
        foreach ($expectedRows as &$expectedRow) {
            if ((int)$expectedRow['id']!==$redactedLikeFixtureId) continue;
            inboxNativeCheck($label . ' baseline has the exact recorded like fixture before public token redaction',
                $expectedRow['last_direction']==='inbound'&&$expectedRow['last_sender_type']==='customer'
                &&$expectedRow['last_text']==='tour_like_synthetic'&&$expectedRow['last_preview_text']==='Нажата кнопка «Нравится»');
            $expectedRow['last_text']='Нажата кнопка «Нравится»';$redactedLikeRows++;
        } unset($expectedRow);
        inboxNativeCheck($label . ' permits redaction of exactly the designated like fixture', $redactedLikeRows===1);
    }
    $compatible=$after['rows'];$waitFields=['reply_wait_started_unix','reply_wait_started_at','reply_wait_age_seconds','reply_wait_time_known'];$validAdded=true;$validNeeded=true;$validLegacyPrefix=true;$validUnreadPopulation=true;
    $legacyMarker=new ReflectionMethod(BaselineManagerConversationService::class,'formatWaitAge');
    foreach($compatible as $index=>&$row){
        $id=(int)$row['id'];$expected=$expectedRows[$index]??null;
        if(!$expected)throw new RuntimeException('FAIL missing paired legacy row');
        $added=array_diff_key($row,$expected);
        $validAdded=$validAdded&&array_keys($added)===$waitFields&&$added===array_combine($waitFields,[null,null,null,false]);
        // Pending flags are fixture facts, not a duplicate of the production SQL.
        // The isolated preview rows below are all explicitly in AI mode.
        if(!isset($fixtures[$id])&&!in_array($id,range(701,709),true))throw new RuntimeException('Unreviewed current-wait fixture');
        if(isset($fixtures[$id])){
            $validUnreadPopulation=$validUnreadPopulation&&(int)$expected['unread_count']===$fixtures[$id]['rawUnread']&&(int)$row['unread_count']===$fixtures[$id]['humanUnread'];
            $expectedRows[$index]['unread_count']=$fixtures[$id]['humanUnread'];
        }
        if(in_array($id,[702,703],true)){
            inboxNativeCheck($label.' excludes only the designated recorded callback '.$id,(int)$expected['unread_count']===1&&(int)$row['unread_count']===0);
            $expectedRows[$index]['unread_count']=0;
        }
        $needed=(int)($fixtures[$id]['pending']??false);
        $validNeeded=$validNeeded&&(int)$row['awaiting_manager_reply']===$needed;
        foreach(['last_text','last_preview_text'] as $field){
            $body=$expected[$field];
            if(!empty($expected['awaiting_first_reply'])){
                $marker=$legacyMarker->invoke(null,(int)($expected['wait_age_seconds']??0));
                if($body===$marker)$body='';
                elseif(is_string($body)&&str_starts_with($body,$marker.' · '))$body=substr($body,strlen($marker.' · '));
                else $validLegacyPrefix=false;
            }
            // Only a proven legacy first-reply marker is removed. In particular,
            // customer text resembling a timer is never stripped by a regexp.
            $expectedRows[$index][$field]=$needed?'⏱ Ждёт ответа · время неизвестно'.(trim((string)$body)!==''?' · '.trim((string)$body):''):$body;
        }
        foreach($waitFields as $field)unset($row[$field]);
        unset($row['awaiting_manager_reply'],$expectedRows[$index]['awaiting_manager_reply']);
    }unset($row);
    inboxNativeCheck($label.' adds only truthful unknown current-wait fields',$validAdded);
    inboxNativeCheck($label.' has the exact independently seeded reply flags',$validNeeded);
    inboxNativeCheck($label.' changes unread only from the independently seeded raw rows to human rows',$validUnreadPopulation);
    inboxNativeCheck($label.' replaces only the exact proven legacy timer prefix',$validLegacyPrefix);
    inboxNativeCheck($label . ' preserves every legacy non-queue field except independently seeded human unread and like token', $expectedRows === $compatible);
    inboxNativeCheck($label . ' preserves the bounded number of SQL executions', $before['sql_count'] === $after['sql_count']);
    return [$before, $after];
}

/** Isolate the existing four-to-one preview optimization under ONE queue policy. */
function inboxNativeFourPreviewSql(string $sql): string
{
    $current='last_message.text AS last_text,last_message.direction AS last_direction,last_message.sender_type AS last_sender_type,last_message.metadata_json AS last_metadata_json,';
    $old='';foreach(['text'=>'last_text','direction'=>'last_direction','sender_type'=>'last_sender_type','metadata_json'=>'last_metadata_json'] as $field=>$alias)$old.='(SELECT mm.'.$field.' FROM messages mm WHERE mm.conversation_id=c.id ORDER BY mm.id DESC LIMIT 1) AS '.$alias.',';
    $join=' LEFT JOIN messages last_message ON last_message.id=(SELECT mm.id FROM messages mm WHERE mm.conversation_id=c.id ORDER BY mm.id DESC LIMIT 1)';
    if(substr_count($sql,$current)!==1||substr_count($sql,$join)!==1)throw new RuntimeException('Unreviewed native preview SQL shape');
    return str_replace([$current,$join],[$old,''],$sql);
}

function inboxNativeReadState(PDO $pdo): array
{
    return $pdo->query('SELECT manager_id,conversation_id,last_read_message_id FROM manager_conversation_reads ORDER BY manager_id,conversation_id')->fetchAll();
}

/** Ordinary EXPLAIN only; expose counts/estimates, never SQL or plan conditions. */
function inboxNativePlan(PDO $pdo, string $sql, array $args): array
{
    $q = $pdo->prepare('EXPLAIN FORMAT=JSON ' . $sql); $q->execute($args);
    $raw = json_decode((string)$q->fetchColumn(), true, 64, JSON_THROW_ON_ERROR); $q->closeCursor();
    $summary = ['nodes'=>0,'access'=>[],'max_estimated_rows'=>0.0,'latest_message_lookups'=>0,'latest_row_joins'=>0];
    $walk = function (array $node) use (&$walk, &$summary): void {
        if (isset($node['table']) && is_array($node['table'])) {
            ++$summary['nodes'];
            if (($node['table']['table_name'] ?? '') === 'mm') ++$summary['latest_message_lookups'];
            if (($node['table']['table_name'] ?? '') === 'last_message') ++$summary['latest_row_joins'];
            $access = strtolower((string)($node['table']['access_type'] ?? 'other'));
            if (!in_array($access, ['system','const','eq_ref','ref','fulltext','ref_or_null','index_merge','unique_subquery','index_subquery','range','index','all'], true)) $access = 'other';
            $summary['access'][$access] = ($summary['access'][$access] ?? 0) + 1;
            $summary['max_estimated_rows'] = max($summary['max_estimated_rows'], (float)($node['table']['rows_examined_per_scan'] ?? 0));
        }
        foreach ($node as $child) if (is_array($child)) $walk($child);
    };
    $walk($raw); ksort($summary['access']); return $summary;
}

/** Actual logical key reads for only the captured native list statement. */
function inboxNativeKeyReads(PDO $pdo,string $sql,array $args): array
{
    $snapshot=static fn():int=>(int)$pdo->query("SHOW SESSION STATUS LIKE 'Handler_read_key'")->fetch(PDO::FETCH_NUM)[1];
    $before=$snapshot();$q=$pdo->prepare($sql);$q->execute($args);$rows=$q->fetchAll();$q->closeCursor();
    return ['handler_read_key'=>$snapshot()-$before,'rows'=>$rows];
}

function inboxNativeMedian(array $values): float
{
    sort($values, SORT_NUMERIC); $n = count($values);
    return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
}

/** Same metadata/history policy, comparing only request-local queue-context reuse. */
function inboxNativeDetailRun(InboxPageNativePdo $pdo,int $conversationId,int $beforeId,bool $openUnread,bool $reuseQueueContext): array
{
    $pdo->resetEvidence();$pdo->detailProfile=true;$started=hrtime(true);
    try{
        $detail=$reuseQueueContext
            ?ManagerConversationService::detail($conversationId,7,$beforeId,200,false,$openUnread,$beforeId===0)
            :ManagerConversationService::detail($conversationId,7,$beforeId,200,false,$openUnread);
        if($detail===null)throw new RuntimeException('FAIL native detail benchmark visibility');
        $detail['messages']=ManagerMessageMediaService::hydrate($detail['messages']);
        $elapsed=(hrtime(true)-$started)/1e6;
    }finally{$pdo->detailProfile=false;}
    $work=['message_fetch_rows'=>0,'value_bytes'=>0,'metadata_slots'=>0,'metadata_rows'=>0,'metadata_bytes'=>0,'page_queries'=>0,'hydration_queries'=>0];
    foreach($pdo->detailWork as $query){
        $work['message_fetch_rows']+=$query['rows'];$work['value_bytes']+=$query['value_bytes'];
        $work['metadata_slots']+=$query['metadata_slots'];$work['metadata_rows']+=$query['metadata_rows'];$work['metadata_bytes']+=$query['metadata_bytes'];
        if($query['kind']==='metadata')$work['hydration_queries']++;else$work['page_queries']++;
    }
    return ['detail'=>$detail,'visibility_count'=>$pdo->detailVisibilityCount,
        'ms'=>$elapsed,'execute_ms'=>$pdo->detailExecuteMs,'fetch_all_ms'=>$pdo->detailFetchMs,
        'sql_count'=>$pdo->executeCount+$pdo->queryCount,'work'=>$work];
}

/** Full current lists plus the old raw notification population are the reference. */
function inboxNativeReferenceCounts(int $manager,string $project): array
{
    global $fixtures;
    $raw=BaselineManagerConversationService::list($manager,'waiting',200,$project);
    // Keep the exact legacy notification population and full-list SQL cost,
    // but compare its unread field with independently seeded human messages.
    foreach($raw as &$row){
        $id=(int)$row['id'];
        if(isset($fixtures[$id])){
            if((int)$row['unread_count']!==$fixtures[$id]['rawUnread'])throw new RuntimeException('raw_notification_fixture_changed');
            $row['unread_count']=$fixtures[$id]['humanUnread'];
        }elseif(in_array($id,[801,802],true)){
            if((int)$row['unread_count']!==1)throw new RuntimeException('routing_notification_fixture_changed');
        }else throw new RuntimeException('unreviewed_raw_notification_fixture');
    }unset($row);
    $operational=ManagerConversationService::list($manager,'waiting',200,$project);
    $requested=ManagerConversationService::list($manager,'requested',200,$project);
    $mine=ManagerConversationService::list($manager,'mine',200,$project);
    $waiting=ManagerDeliveryStateService::withoutSuspendedRecipients($operational);
    $unread=static fn(array $rows):int=>array_sum(array_map(static fn(array $r):int=>(int)$r['unread_count'],$rows));
    $unique=[];foreach([...$raw,...$mine] as $r)$unique[(int)$r['id']]=max($unique[(int)$r['id']]??0,(int)$r['unread_count']);
    return ['waiting'=>['count'=>count($waiting),'unread'=>$unread(array_filter($waiting,static fn(array $r):bool=>empty($r['manager_id'])))],
        'requested'=>['count'=>count($requested),'unread'=>$unread($requested)],'mine'=>['count'=>count($mine),'unread'=>$unread($mine)],'notification_unread'=>array_sum($unique)];
}

function inboxNativeCountRun(InboxPageNativePdo $pdo,bool $full): array
{
    $pdo->resetEvidence();
    $counts=$full?inboxNativeReferenceCounts(7,'native-inbox'):ManagerQueueProjectionService::counts(7,'native-inbox');
    return ['counts'=>$counts,'sql'=>$pdo->executeCount+$pdo->queryCount,'list'=>$pdo->listWork];
}

try {
    $pdo = new InboxPageNativePdo($dsn, $user, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES=>false]);
    if ($pdo->query('SELECT DATABASE()')->fetchColumn() !== 'manager_inbox_query_page_test'
        || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchColumn() !== 0
        || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema=DATABASE()')->fetchColumn() !== 0
        || (int)$pdo->query('SELECT COUNT(*) FROM information_schema.events WHERE event_schema=DATABASE()')->fetchColumn() !== 0) throw new RuntimeException('nonempty_fixture_refused');
    // This exact-name/empty-schema guard precedes every DDL/data fixture write.
    regionalAccessFixtureSchema($pdo);
    inboxNativeBaseline();
    $pdo->exec("SET time_zone='+00:00'");
    $pdo->exec("SET timestamp=UNIX_TIMESTAMP('2026-10-15 12:00:00')");
    $runner = new MigrationRunner(dirname(__DIR__, 2) . '/migrations', $pdo);
    $splitter = new ReflectionMethod(MigrationRunner::class, 'splitStatements');
    foreach ($splitter->invoke($runner, (string)file_get_contents(dirname(__DIR__, 2) . '/migrations/001_conversation_core.sql')) as $sql) $pdo->exec($sql);
    // Retain the production core tables/indexes above; only later read-model
    // columns and minimal supporting tables are added for actual service.list.
    $pdo->exec("ALTER TABLE managers ADD role VARCHAR(16) NOT NULL DEFAULT 'manager',ADD is_working TINYINT NOT NULL DEFAULT 1");
    $pdo->exec("ALTER TABLE conversations ADD source_id BIGINT UNSIGNED NULL,ADD entry_channel VARCHAR(64) NULL,ADD attribution_region VARCHAR(32) NULL,ADD attribution_campaign VARCHAR(32) NULL,ADD lead_stage_key VARCHAR(32) NOT NULL DEFAULT 'new',ADD is_test TINYINT NOT NULL DEFAULT 0,ADD KEY idx_conversations_lead_stage(lead_stage_key,last_message_at),ADD KEY idx_conversations_is_test(is_test)");
    foreach ([
        'projects(id INT PRIMARY KEY,project_key VARCHAR(64) COLLATE utf8mb4_unicode_ci UNIQUE,display_name VARCHAR(64),is_active TINYINT)',
        'manager_projects(manager_id BIGINT UNSIGNED,project_id INT,PRIMARY KEY(manager_id,project_id))',
        'manager_customer_names(customer_id BIGINT UNSIGNED PRIMARY KEY,working_name VARCHAR(64),version INT)',
        'conversation_sources(id BIGINT UNSIGNED PRIMARY KEY,display_name VARCHAR(64),primary_group_id INT,fallback_mode VARCHAR(16),fallback_group_id INT,fallback_after_minutes INT,is_active TINYINT)',
        'manager_group_members(manager_id BIGINT UNSIGNED,group_id INT,PRIMARY KEY(manager_id,group_id))',
        'manager_conversation_reads(manager_id BIGINT UNSIGNED,conversation_id BIGINT UNSIGNED,last_read_message_id BIGINT UNSIGNED,updated_at DATETIME DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(manager_id,conversation_id),KEY idx_manager_reads_conversation(conversation_id,manager_id))',
        'lead_stages(stage_key VARCHAR(32) PRIMARY KEY,display_name VARCHAR(64),color VARCHAR(16),sort_order INT,is_active TINYINT,is_terminal TINYINT,is_won TINYINT)',
        'lead_tags(id BIGINT UNSIGNED PRIMARY KEY,tag_key VARCHAR(32),display_name VARCHAR(64),color VARCHAR(16),sort_order INT,is_active TINYINT)',
        'conversation_lead_tags(conversation_id BIGINT UNSIGNED,tag_id BIGINT UNSIGNED,PRIMARY KEY(conversation_id,tag_id),KEY idx_conversation_lead_tags_tag(tag_id,conversation_id))',
        'lead_stage_history(id BIGINT UNSIGNED PRIMARY KEY,conversation_id BIGINT UNSIGNED,created_at DATETIME,KEY idx_lead_stage_history_conversation(conversation_id,id))',
    ] as $table) $pdo->exec('CREATE TABLE ' . $table . ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    $pdo->exec("INSERT INTO managers(id,login,display_name,email,is_active,is_working,role) VALUES(7,'native7','Synthetic manager','',1,1,'manager'),(8,'native8','Other synthetic manager','',1,1,'manager'),(90,'native90','Synthetic admin','',1,1,'admin');
        INSERT INTO projects VALUES(1,'native-inbox','Synthetic inbox',1),(2,'denied-project','Denied project',1),(3,'inactive-project','Inactive project',0);
        INSERT INTO manager_projects VALUES(7,1),(7,3),(90,1);
        INSERT INTO customers(id,display_name) VALUES(1,'Synthetic customer');
        INSERT INTO manager_customer_names VALUES(1,'Working synthetic customer',3);
        INSERT INTO conversation_sources VALUES(1,'Unrestricted',0,'none',0,0,1),(2,'Group restricted',101,'none',0,0,1);
        INSERT INTO manager_group_members VALUES(7,101);
        INSERT INTO lead_stages VALUES('new','New','blue',1,1,0,0),('quote','Quote','green',2,1,0,0);
        INSERT INTO lead_tags VALUES(1,'tag1','Synthetic tag','blue',1,1)");
    $conversation = $pdo->prepare('INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,started_at,last_message_at,is_test) VALUES(?,?,?,?,?,?,?,?,?,?,?)');
    $message = $pdo->prepare('INSERT INTO messages(id,conversation_id,direction,sender_type,channel,text,metadata_json,created_at) VALUES(?,?,?,?,?,?,?,?)');
    $event = $pdo->prepare("INSERT INTO conversation_events(conversation_id,event_type,created_at) VALUES(?,'waiting_manager',?)");
    $read = $pdo->prepare('INSERT INTO manager_conversation_reads(manager_id,conversation_id,last_read_message_id) VALUES(7,?,?)');
    $tag = $pdo->prepare('INSERT INTO conversation_lead_tags VALUES(?,1)');
    $fixtures = []; $base = strtotime('2026-10-12 00:00:00 UTC');
    $pdo->beginTransaction();
    for ($id = 1; $id <= 660; ++$id) {
        $at = gmdate('Y-m-d H:i:s', $base + $id * 60);
        $project = $id >= 601 && $id <= 620 ? 'denied-project' : 'native-inbox';
        if ($id === 659) $project = 'inactive-project';
        $owner = $id >= 621 && $id <= 640 ? 8 : 7;
        $status = $id >= 641 && $id <= 650 ? 'closed' : ($id >= 581 && $id <= 600 ? 'ai' : 'manager');
        $isTest = $id === 658 ? 1 : 0;
        $source = $id % 13 === 0 ? 2 : 1;
        $channel = ['max','telegram','website'][$id % 3];
        $stage = $id % 2 ? 'new' : 'quote';
        $last = $id % 17 === 0 ? null : gmdate('Y-m-d H:i:s', $base + $id * 60 + 30);
        $conversation->execute([$id,1,$project,$source,$channel,$status,$stage,$owner,$at,$last,$isTest]);
        $mode = $id <= 360 ? $id % 10 : 2;
        $pending = $status === 'manager' && in_array($mode, [0,1,3,4,5,7], true);
        // Part1 is human; part29 is human only in these explicitly seeded
        // modes. Part30 is a bot start (or an outgoing manager attachment).
        // Every fifth reader's initial cursor already covers through part29.
        $humanUnread=$id%5===0?0:1+(int)in_array($mode,[0,3,4,5,7],true);
        $rawUnread=$id%5===0?(int)($mode!==6):1+(int)($mode!==8)+(int)($mode!==6);
        $fixtures[$id] = compact('id','project','owner','status','isTest','source','channel','stage','at','last','pending','humanUnread','rawUnread');
        for ($part = 1; $part <= 30; ++$part) {
            $direction = 'outbound'; $sender = 'ai'; $meta = '{}'; $created = gmdate('Y-m-d H:i:s', $base + $id * 60 + $part); $text = 'Synthetic message ' . $part;
            if ($part === 1) { $direction = 'inbound'; $sender = 'customer'; $meta = '{"type":"message"}'; }
            if ($part === 28) $sender = 'manager';
            if ($part === 29) {
                $direction = 'inbound'; $sender = 'customer';
                $meta = match ($mode) { 0,7,8=>' {"type":"message"}',3=>null,4=>'malformed historical metadata',5=>'{"type":"message","attachments":[{"type":"photo"}]}',default=>'{"type":"callback"}' };
                if ($mode === 5) $text = '';
                if ($mode === 7) $created = gmdate('Y-m-d H:i:s', $base + $id * 60 - 20);
                if ($mode === 8) { $direction = 'outbound'; $sender = 'manager'; }
            }
            if ($part === 30) {
                if ($mode === 6) { $sender = 'manager'; $meta = '{"attachments":[{"type":"photo"}]}'; $text = ''; }
                else { $direction = 'inbound'; $sender = 'customer'; $meta = '{"type":"bot_started"}'; }
            }
            $message->execute([$id * 100 + $part,$id,$direction,$sender,$channel,$text,$meta,$created]);
        }
        $event->execute([$id,$mode === 1 ? gmdate('Y-m-d H:i:s', $base + $id * 60 + 31) : $at]);
        if ($id % 5 === 0) $read->execute([$id,$id * 100 + 29]);
        if ($id % 4 === 0) $tag->execute([$id]);
    }
    $pdo->commit();
    // A missing customer must be excluded by the original JOIN before the cap.
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    $pdo->exec("INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id,started_at,last_message_at) VALUES(999,99999,'native-inbox',1,'max','manager',7,'2026-10-14 00:00:00','2026-10-14 00:00:01')");
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    (new ReflectionProperty(ConversationDb::class, 'pdo'))->setValue(null, $pdo);
    ProjectConfig::resetForTests(['id'=>'native-inbox','brand'=>['name'=>'Synthetic inbox']]);
    ProjectAccessService::initializeReadOnly();
    foreach ([ManagerAuthService::class, RoutingAccessService::class] as $class) (new ReflectionProperty($class, 'schemaReady'))->setValue(null, true);
    $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [InboxPageNativeStatement::class, [$pdo]]);
    $initialReads = inboxNativeReadState($pdo);
    $businessBefore = $pdo->query('SELECT id,status,manager_id FROM conversations ORDER BY id')->fetchAll();
    $arguments = [7,'mine',200,'*','','',0,[]];
    // Keep one-time schema/read-owner initialization out of paired query counts.
    foreach ([BaselineManagerConversationService::class,ManagerConversationService::class] as $class) inboxNativeRun($pdo,$class,$arguments);
    [$before, $after] = inboxNativePair($pdo, 'ordinary Mine', $arguments);
    $expected = array_values(array_filter($fixtures, static fn(array $f): bool => $f['project'] === 'native-inbox' && $f['owner'] === 7 && $f['status'] === 'manager' && !$f['isTest']));
    usort($expected, static fn(array $a, array $b): int => ($b['pending'] <=> $a['pending']) ?: strcmp($b['last'] ?? $b['at'], $a['last'] ?? $a['at']));
    $expected = array_column(array_slice($expected, 0, 200), 'id');
    inboxNativeCheck('Mine uses the exact reply-ranked customer-backed 200-candidate window', array_map('intval',array_column($after['rows'],'id')) === $expected && $after['metadata'] === ['candidate_count'=>200,'limit_reached'=>true]);
    inboxNativeCheck('more than200 old unanswered candidates outrank more than200 newer answered candidates', count(array_filter($fixtures,static fn(array $f):bool=>$f['id']<=360&&$f['pending']))>200 && count(array_filter($fixtures,static fn(array $f):bool=>$f['id']>360&&$f['id']<=580&&!$f['pending']))>200 && count(array_filter($after['rows'],static fn(array $r):bool=>!empty($r['awaiting_manager_reply'])))===200 && min(array_map('intval',array_column($after['rows'],'id')))<360);
    inboxNativeCheck('native rows retain latest-message metadata and unread projection', count(array_filter($after['rows'], static fn(array $r): bool => (int)$r['unread_count'] > 0 && (int)$r['customer_name_version'] === 3)) > 0);
    foreach ([
        ['limit37',[7,'mine',37,'*','','',0,[]]],
        ['explicit project and ordinary ignored other-manager filter',[7,'mine',200,'native-inbox','8','',0,[]]],
        ['stage and tag',[7,'mine',200,'*','','quote',1,[]]],
        ['saved singleton Mine',[7,'all',200,'*','','',0,['queues'=>['mine']]]],
        ['saved singleton channel/source/reply-needed',[7,'all',200,'*','','',0,['queues'=>['mine'],'channels'=>['max','telegram'],'source_ids'=>[1],'reply_needed'=>true]]],
        ['selected membership IDs before cap',[7,'all',200,'*','','',0,['queues'=>['mine'],'ids'=>[1,2,3,4,5,6,7,8,9,10,100,200,300,400,500,600]]]],
        ['Mine plus Closed newest-first union',[7,'all',200,'*','','',0,['queues'=>['mine','closed']]]],
        ['plural queue/channel/source intersections',[7,'all',200,'*','','',0,['queues'=>['mine','closed'],'channels'=>['max','telegram'],'source_ids'=>[1,2]]]],
        ['empty selected membership',[7,'all',200,'*','','',0,['queues'=>['mine'],'ids'=>[]]]],
    ] as [$label, $case]) inboxNativePair($pdo, $label, $case);
    $pdo->exec('DELETE FROM manager_group_members WHERE manager_id=7');
    [, $restricted] = inboxNativePair($pdo, 'revoked source group after candidate cap', $arguments);
    $visibleExpected = array_values(array_filter($expected, static fn(int $id): bool => $fixtures[$id]['source'] !== 2));
    inboxNativeCheck('source ACL removes forbidden selected rows without backfilling past200', array_map('intval',array_column($restricted['rows'],'id')) === $visibleExpected && count($restricted['rows']) < 200 && $restricted['metadata']['candidate_count'] === 200);
    $pdo->exec('INSERT INTO manager_group_members VALUES(7,101)');
    $pdo->exec("UPDATE managers SET role='admin' WHERE id=7");
    inboxNativePair($pdo, 'admin Mine retains ownership', $arguments);
    inboxNativePair($pdo, 'saved admin Mine intersects external manager', [7,'all',200,'*','8','',0,['queues'=>['mine']]]);
    inboxNativePair($pdo, 'saved admin Mine intersects unassigned', [7,'all',200,'*','unassigned','',0,['queues'=>['mine']]]);
    $pdo->exec("UPDATE managers SET role='manager',is_working=0 WHERE id=7");
    inboxNativePair($pdo, 'off-shift assigned Mine', $arguments);
    $pdo->exec('UPDATE managers SET is_working=1 WHERE id=7');
    inboxNativeCheck('all read-only comparisons preserve read cursors and conversation business state', inboxNativeReadState($pdo) === $initialReads && $pdo->query('SELECT id,status,manager_id FROM conversations ORDER BY id')->fetchAll() === $businessBefore);

    // Both plans run outside all measured list intervals; no EXPLAIN ANALYZE.
    $fourPreviewSql=inboxNativeFourPreviewSql($after['sql']);
    $beforePlan=inboxNativePlan($pdo,$fourPreviewSql,$after['args']);$afterPlan=inboxNativePlan($pdo,$after['sql'],$after['args']);
    echo 'PLAN same_current_policy_four_previews ' . json_encode($beforePlan,JSON_THROW_ON_ERROR) . "\n";
    echo 'PLAN same_current_policy_one_join ' . json_encode($afterPlan,JSON_THROW_ON_ERROR) . "\n";
    inboxNativeCheck('native plan resolves the latest message once and joins one exact row',$beforePlan['latest_message_lookups']===4&&$afterPlan['latest_message_lookups']===1&&$afterPlan['latest_row_joins']===1);
    $beforeReads=inboxNativeKeyReads($pdo,$fourPreviewSql,$after['args']);$afterReads=inboxNativeKeyReads($pdo,$after['sql'],$after['args']);
    inboxNativeCheck('actual preview-only native key reads decrease under identical current queue policy',$beforeReads['rows']===$afterReads['rows']&&$afterReads['handler_read_key']<$beforeReads['handler_read_key']);
    $pinnedReads=inboxNativeKeyReads($pdo,$before['sql'],$before['args']);
    echo 'PREVIEW_READS '.json_encode(['driver'=>'mysql','policy'=>'same_current_queue','candidate_rows'=>count($afterReads['rows']),'four_projections'=>$beforeReads['handler_read_key'],'one_join'=>$afterReads['handler_read_key'],'production_latency'=>null],JSON_THROW_ON_ERROR)."\n";
    echo 'TOTAL_POLICY_READS '.json_encode(['pinned_legacy_policy'=>$pinnedReads['handler_read_key'],'current_policy'=>$afterReads['handler_read_key'],'improvement_claimed'=>false],JSON_THROW_ON_ERROR)."\n";
    // Experiment only: the full Mine query repeats the same legacy request
    // timestamp in its projection, first-reply check (twice) and wait age.
    // Materialize it once AFTER the original reply-ranked 200-candidate cap.
    // Keep an independent reconstruction of the measured SQL and assert that
    // the actual pipeline candidate loader uses precisely that variant.
    $requestExpr="(SELECT MAX(er.created_at) FROM conversation_events er WHERE er.conversation_id=c.id AND er.event_type='waiting_manager')";
    $innerStart='FROM (SELECT c.id,';
    $innerEnd=') inbox_page JOIN conversations c ON c.id=inbox_page.id';
    $fixedNow="CAST('2026-12-08 12:00:00' AS DATETIME)";
    $requestBaseline=str_replace('NOW()',$fixedNow,$after['sql']);
    if(substr_count($requestBaseline,$requestExpr)!==4||substr_count($requestBaseline,$innerStart)!==1||substr_count($requestBaseline,$innerEnd)!==1)
        throw new RuntimeException('unreviewed_mine_request_projection_shape');
    $requestOnce=str_replace($requestExpr,'inbox_page.manager_request_at',$requestBaseline);
    $start=strpos($requestOnce,$innerStart)+strlen('FROM (');
    $end=strpos($requestOnce,$innerEnd,$start);
    $ranked=substr($requestOnce,$start,$end-$start);
    $projected='SELECT ranked.id,ranked.awaiting_manager_reply,'.str_replace('er.conversation_id=c.id','er.conversation_id=ranked.id',$requestExpr)
        .' AS manager_request_at FROM ('.$ranked.') ranked LIMIT 200';
    $requestOnce=substr_replace($requestOnce,$projected,$start,$end-$start);
    $pdo->resetEvidence();
    $pipelineRows=ManagerConversationService::listPipelineCandidates(7,'mine','*');
    $runtimeSql=str_replace('NOW()',$fixedNow,$pdo->listSql??'');
    inboxNativeCheck('pipeline Mine executes the exact measured materialized request SQL',$runtimeSql===$requestOnce&&$pdo->listArgs===$after['args']);
    inboxNativeCheck('pipeline Mine retains exact visible candidate IDs',array_column($pipelineRows,'id')===array_column($after['rows'],'id'));
    $requestSqls=['before'=>$requestBaseline,'once'=>$runtimeSql];
    $requestEvidence=[];$requestExpected=null;
    foreach($requestSqls as $variant=>$sql){
        $reads=inboxNativeKeyReads($pdo,$sql,$after['args']);
        if($requestExpected===null)$requestExpected=$reads['rows'];
        inboxNativeCheck('request timestamp experiment exact raw page '.$variant,$reads['rows']===$requestExpected&&count($reads['rows'])===200);
        $requestEvidence[$variant]=['handler_read_key'=>$reads['handler_read_key'],'plan'=>inboxNativePlan($pdo,$sql,$after['args']),'samples_ms'=>[]];
    }
    // Alternate order. Exclude EXPLAIN and status reads from latency samples.
    for($i=0;$i<7;++$i){
        foreach($i%2===0?['before','once']:['once','before'] as $variant){
            $started=hrtime(true);
            $q=$pdo->prepare($requestSqls[$variant]);$q->execute($after['args']);$rows=$q->fetchAll();$q->closeCursor();
            $requestEvidence[$variant]['samples_ms'][]=(hrtime(true)-$started)/1e6;
            if($rows!==$requestExpected)throw new RuntimeException('request_timestamp_experiment_page_mismatch');
        }
    }
    foreach($requestEvidence as &$entry){
        $entry['median_ms']=round(inboxNativeMedian($entry['samples_ms']),3);
        $entry['max_ms']=round(max($entry['samples_ms']),3);
        $entry['samples']=count($entry['samples_ms']);unset($entry['samples_ms']);
    }unset($entry);
    echo 'MINE_REQUEST_TIMESTAMP_EXPERIMENT '.json_encode(['candidates'=>count($requestExpected),'exact_raw_rows'=>true,'baseline_expressions'=>4,'candidate_expressions'=>1,'variants'=>$requestEvidence,'production_speedup'=>null],JSON_THROW_ON_ERROR)."\n";
    inboxNativeCheck('request timestamp experiment preserves all manager state',inboxNativeReadState($pdo)===$initialReads&&$pdo->query('SELECT id,status,manager_id FROM conversations ORDER BY id')->fetchAll()===$businessBefore);

    // Exercise NULL and multiple request timestamps, including a request after
    // a manager response. Compare the entire raw projection, not only rank.
    $pdo->beginTransaction();
    try {
        $rawIds=array_map('intval',array_column($requestExpected,'id'));
        $pdo->prepare("DELETE FROM conversation_events WHERE conversation_id=? AND event_type='waiting_manager'")->execute([$rawIds[0]]);
        $event->execute([$rawIds[1],'2026-10-13 00:00:00']);
        $event->execute([$rawIds[1],'2026-10-14 00:00:00']);
        foreach([['','',0],['','quote',1]] as [$managerFilter,$stage,$tagId]){
            ManagerConversationService::list(7,'mine',200,'*',$managerFilter,$stage,$tagId);
            $oldSql=str_replace('NOW()',$fixedNow,$pdo->listSql??'');$oldArgs=$pdo->listArgs;
            ManagerConversationService::listPipelineCandidates(7,'mine','*',$managerFilter,$stage,$tagId);
            $newSql=str_replace('NOW()',$fixedNow,$pdo->listSql??'');$newArgs=$pdo->listArgs;
            $old=inboxNativeKeyReads($pdo,$oldSql,$oldArgs)['rows'];
            $new=inboxNativeKeyReads($pdo,$newSql,$newArgs)['rows'];
            inboxNativeCheck('materialized request preserves complete raw page with missing/repeated events and stage/tag scope '.$stage,$old===$new);
        }
    } finally { $pdo->rollBack(); }
    inboxNativeCheck('pipeline request experiment leaves stored ownership and reads unchanged',inboxNativeReadState($pdo)===$initialReads&&$pdo->query('SELECT id,status,manager_id FROM conversations ORDER BY id')->fetchAll()===$businessBefore);

    // Two warmups each, then alternating order against exactly the same rows.
    for ($warm = 0; $warm < 2; ++$warm) foreach ([BaselineManagerConversationService::class,ManagerConversationService::class] as $class) inboxNativeRun($pdo,$class,$arguments);
    $samples = ['before'=>[],'after'=>[]]; $execSamples = $samples; $counts = $samples;
    for ($sample = 0; $sample < 20; ++$sample) {
        foreach ($sample % 2 ? ['after','before'] : ['before','after'] as $variant) {
            $result = inboxNativeRun($pdo,$variant === 'before' ? BaselineManagerConversationService::class : ManagerConversationService::class,$arguments);
            $expectedSample=$variant==='before'?$before:$after;
            if ($result['rows'] !== $expectedSample['rows'] || $result['metadata'] !== $expectedSample['metadata']) throw new RuntimeException('FAIL timed sample preserves its exact immutable policy result');
            $samples[$variant][] = round($result['ms'],3); $execSamples[$variant][] = round($result['list_execute_ms'],3); $counts[$variant][] = $result['sql_count'];
        }
    }
    inboxNativeCheck('all40 timed native samples preserve values, metadata and equal SQL counts', count($samples['before']) === 20 && count($samples['after']) === 20 && array_unique([...$counts['before'],...$counts['after']]) === [$before['sql_count']]);
    inboxNativeCheck('benchmark never advances a read marker or mutates conversation state', inboxNativeReadState($pdo) === $initialReads && $pdo->query('SELECT id,status,manager_id FROM conversations ORDER BY id')->fetchAll() === $businessBefore);
    foreach(['all','closed','waiting','attention','requested'] as $queue)inboxNativePair($pdo,'latest-message projection in '.$queue,[7,$queue,200,'*','','',0,[]]);
    // New isolated preview cases do not enter the previously measured Mine page.
    $previewIds=range(701,709);
    foreach($previewIds as $id)$conversation->execute([$id,1,'native-inbox',1,'max','ai','new',null,'2026-10-15 10:00:00','2026-10-15 10:00:'.str_pad((string)($id-700),2,'0',STR_PAD_LEFT),0]);
    $previewMessages=[
        [702,'inbound','customer','show_tours','{"type":"callback"}'],
        [703,'inbound','customer','tour_like_synthetic','{"type":"callback"}'],
        [704,'outbound','ai','show_tours','{"type":"callback"}'],
        [705,'outbound','manager','Ответ &amp; привет 👋','{}'],
        [706,'inbound','customer','','{"attachments":[{"type":"photo"}]}'],
        [707,'inbound','customer','Malformed metadata','{invalid'],
        [708,'inbound','customer','Higher ID with older time',null],
        [709,'outbound','manager','Identical timestamps','{}'],
    ];
    foreach($previewMessages as [$id,$direction,$sender,$text,$meta]){
        $message->execute([$id*100,$id,'outbound','ai','max','Old unrelated fields','{"type":"callback"}','2026-10-16 10:00:00']);
        $message->execute([$id*100+3,$id,$direction,$sender,'max',$text,$meta,$id===709?'2026-10-16 10:00:00':'2026-10-15 10:00:00']);
    }
    $previewSnapshot=static fn():array=>[inboxNativeReadState($pdo),$pdo->query('SELECT * FROM conversations WHERE id BETWEEN 701 AND 709 ORDER BY id')->fetchAll(),$pdo->query('SELECT * FROM messages WHERE conversation_id BETWEEN 701 AND 709 ORDER BY id')->fetchAll()];
    $previewBusinessBefore=$previewSnapshot();
    [, $preview]=inboxNativePair($pdo,'empty callback attachment Unicode malformed and reversed-time previews',[7,'all',200,'native-inbox','','',0,['ids'=>$previewIds]],703);
    $previewById=array_column($preview['rows'],null,'id');
    inboxNativeCheck('native latest-row join retains empty conversations and nullable fields',count($previewById)===9&&$previewById[701]['last_text']===null&&$previewById[701]['last_direction']===null&&$previewById[701]['last_sender_type']===null&&$previewById[701]['last_preview_text']==='');
    inboxNativeCheck('native callback labels depend on the same row sender direction and metadata',$previewById[702]['last_preview_text']==='Нажата кнопка «Показать туры»'&&$previewById[703]['last_preview_text']==='Нажата кнопка «Нравится»'&&$previewById[704]['last_preview_text']==='show_tours');
    inboxNativeCheck('native higher IDs retain empty Unicode malformed null and equal-time values',$previewById[705]['last_text']==='Ответ &amp; привет 👋'&&$previewById[706]['last_text']===''&&$previewById[707]['last_preview_text']==='Malformed metadata'&&$previewById[708]['last_text']==='Higher ID with older time'&&$previewById[709]['last_text']==='Identical timestamps');
    inboxNativeCheck('native preview comparisons preserve complete fixture business and read state',$previewSnapshot()===$previewBusinessBefore);

    // Compare one actual complete counter update against the same full lists.
    inboxNativeCountRun($pdo,true);inboxNativeCountRun($pdo,false);
    $fullCounts=inboxNativeCountRun($pdo,true);$slimCounts=inboxNativeCountRun($pdo,false);
    inboxNativeCheck('native lightweight counters retain every full-list count and unread total',$slimCounts['counts']===$fullCounts['counts']);
    inboxNativeCheck('native counter update executes fewer SQL statements',$slimCounts['sql']<$fullCounts['sql']);
    $pdo->resetEvidence();
    $tabCounts=ManagerQueueProjectionService::counts(7,'native-inbox',true);
    inboxNativeCheck('native two-tab counters preserve both badges and skip the two unused projections',
        $tabCounts===array_intersect_key($slimCounts['counts'],['waiting'=>true,'mine'=>true])
        &&$pdo->listWork===[$slimCounts['list'][1],$slimCounts['list'][3]]
        &&$pdo->executeCount+$pdo->queryCount<$slimCounts['sql']);
    inboxNativeCheck('native counter update transfers fewer SQL values for the same candidate rows',array_column($slimCounts['list'],'rows')===array_column($fullCounts['list'],'rows')&&array_sum(array_column($slimCounts['list'],'value_bytes'))<array_sum(array_column($fullCounts['list'],'value_bytes')));
    echo 'COUNT_WORK '.json_encode(['driver'=>'mysql','before'=>$fullCounts,'after'=>$slimCounts,'production_latency'=>null],JSON_THROW_ON_ERROR)."\n";
    foreach([['manager',1,'*'],['manager',0,'native-inbox'],['admin',1,'native-inbox'],['manager',1,'denied-project'],['manager',1,'inactive-project']] as [$role,$working,$project]){
        $pdo->prepare('UPDATE managers SET role=?,is_working=? WHERE id=7')->execute([$role,$working]);
        inboxNativeCheck("native counters retain {$role}/{$working}/{$project} visibility",ManagerQueueProjectionService::counts(7,$project)===inboxNativeReferenceCounts(7,$project));
    }
    $pdo->exec('DELETE FROM manager_group_members WHERE manager_id=7');
    inboxNativeCheck('native counters retain revoked-source post-cap visibility',ManagerQueueProjectionService::counts(7,'native-inbox')===inboxNativeReferenceCounts(7,'native-inbox'));
    $pdo->exec('INSERT INTO manager_group_members VALUES(7,101),(7,103)');
    inboxNativeCheck('native benchmark Waiting retains its full 200-row cap outside the routing cohort',count(ManagerConversationService::queueCountRows(7,'waiting','native-inbox'))===200);
    // The benchmark above deliberately fills the current unknown-time page.
    // Give this separate routing/suspension contract its own granted project;
    // IDs 801/802 must not depend on displacing older benchmark candidates.
    $pdo->exec("INSERT INTO projects VALUES(4,'native-routing','Synthetic routing cohort',1);INSERT INTO manager_projects VALUES(7,4)");
    $pdo->exec("INSERT INTO conversation_sources VALUES(3,'Delayed',102,'delayed',103,30,1)");
    foreach([[801,'2000-01-01 00:00:00'],[802,'2099-01-01 00:00:00']] as [$id,$at]){
        $conversation->execute([$id,1,'native-routing',3,'max','waiting_manager','new',null,$at,$at,0]);$event->execute([$id,$at]);
        $message->execute([$id*100,$id,'inbound','customer','max','Delayed routing','{}',$at]);
    }
    $waitingIds=array_map('intval',array_column(ManagerConversationService::queueCountRows(7,'waiting','native-routing'),'id'));
    inboxNativeCheck('native counter routing retains elapsed and future fallback timestamps',$waitingIds===[801]);
    $beforeFailure=ManagerQueueProjectionService::counts(7,'native-routing');
    $pdo->exec("INSERT INTO conversation_events(conversation_id,event_type,created_at,payload_json) VALUES(801,'manager_message_failed','2026-10-17 00:00:00','{\"category\":\"suspended\"}')");
    $suspended=ManagerQueueProjectionService::counts(7,'native-routing');
    inboxNativeCheck('native suspended Waiting changes actionable totals but retains raw notification unread',$suspended===inboxNativeReferenceCounts(7,'native-routing')&&$suspended['waiting']['count']===$beforeFailure['waiting']['count']-1&&$suspended['waiting']['unread']===$beforeFailure['waiting']['unread']-1&&$suspended['notification_unread']===$beforeFailure['notification_unread']);
    $pdo->exec("INSERT INTO conversation_events(conversation_id,event_type,created_at,actor_type) VALUES(801,'bot_started','2026-10-17 00:00:00','system')");
    inboxNativeCheck('native same-second canonical restart restores the counter',ManagerQueueProjectionService::counts(7,'native-routing')===$beforeFailure);
    $pdo->beginTransaction();
    $pdo->exec("UPDATE conversations SET last_message_at='2026-10-15 12:00:00' WHERE status='manager'; UPDATE conversation_events SET created_at='2098-01-01 00:00:00' WHERE event_type='waiting_manager'");
    foreach(['waiting','requested','mine'] as $queue){
        $full=ManagerConversationService::list(7,$queue,200,'native-inbox');$slim=ManagerConversationService::queueCountRows(7,$queue,'native-inbox');
        inboxNativeCheck("native {$queue} tie boundary is identical across narrow and full projections",array_column($full,'id')===array_column($slim,'id')&&array_column($full,'unread_count')===array_column($slim,'unread_count'));
    }
    $pdo->rollBack();
    inboxNativeCheck('native counter reads leave read cursors unchanged',inboxNativeReadState($pdo)===$initialReads);
    // Native MySQL uses the same human-message population in every read path.
    $pdo->exec("INSERT INTO projects VALUES(5,'native-count','Synthetic count cohort',1);INSERT INTO manager_projects VALUES(7,5)");
    $conversation->execute([99001,1,'native-count',1,'max','manager','new',7,'2026-10-17 10:00:00','2026-10-17 10:00:00',0]);
    foreach([1=>'callback',2=>'start',3=>'bot_started',4=>'message',5=>null,6=>'{broken',7=>'attachment'] as $id=>$type){
        $meta=$type===null?null:($type==='{broken'?$type:($type==='attachment'?'{"attachments":[{"type":"photo"}]}':json_encode(['type'=>$type])));
        $message->execute([990010+$id,99001,'inbound','customer','max',$id===4?'show_tours':'Synthetic row',$meta,'2026-10-17 10:00:00']);
    }
    $countRow=ManagerConversationService::list(7,'mine',100,'native-count')[0];
    $read=ManagerReadService::snapshot(7,$countRow);
    inboxNativeCheck('native personal and list counters exclude callbacks and starts but retain text media and malformed metadata',(int)$countRow['unread_count']===4&&$read['unread_count']===4&&$read['first_unread_id']===990014);
    $counts=ManagerQueueProjectionService::counts(7,'native-count');
    inboxNativeCheck('native notification badge and Mine sum the same four human messages',$counts['mine']===['count'=>1,'unread'=>4]&&$counts['notification_unread']===4);
    $ack=ManagerReadService::acknowledge(7,99001,[990015],$read['context']);
    inboxNativeCheck('native read acknowledgement cannot jump an unseen human message',$ack['ok']&&$ack['read_state']['unread_count']===4&&$ack['read_state']['last_read_message_id']===0);
    $ack=ManagerReadService::acknowledge(7,99001,[990014,990015],$read['context']);
    inboxNativeCheck('native human read prefix advances across excluded action rows',$ack['ok']&&$ack['read_state']['last_read_message_id']===990015&&$ack['read_state']['unread_count']===2);
    $ack=ManagerReadService::acknowledge(7,99001,[990016,990017],$read['context']);
    $afterRead=ManagerConversationService::list(7,'mine',100,'native-count')[0];
    inboxNativeCheck('native read clears unread without resolving a pending question',$ack['ok']&&$ack['read_state']['unread_count']===0&&(int)$afterRead['unread_count']===0&&(int)$afterRead['awaiting_manager_reply']===1);
    $searchReadBaseline=inboxNativeReadState($pdo);
    // Full-history search uses the same production core index and real native
    // prepared statements. This isolated conversation is added after the
    // immutable list/queue comparisons, never to their measured population.
    $conversation->execute([9900,1,'native-inbox',1,'max','manager','new',7,'2026-10-15 10:00:00','2026-10-15 10:01:00',0]);
    $pdo->beginTransaction();
    for($n=1;$n<=10051;$n++)$message->execute([900000+$n,9900,$n===7?'outbound':'inbound',$n===7?'manager':'customer','max',$n===7?'Архив &amp; море &#x1F30A; 100%_\\ <img>':'Проверка '.$n,null,'2026-10-15 10:00:00']);
    $pdo->commit();
    $page=ManagerConversationService::searchMessages(9900,90,'& МОРЕ 🌊 100%_\\');
    inboxNativeCheck('native full search bounds each request and retains an empty continuation',$page['matches']===[]&&$page['scanned']===1000&&$page['has_more']&&$page['snapshot_id']===910051);
    $calls=1;$found=[];$bounded=true;
    while($page['has_more']&&$calls<12){$page=ManagerConversationService::searchMessages(9900,90,'& МОРЕ 🌊 100%_\\',$page['before_id'],$page['snapshot_id']);$found=array_merge($found,$page['matches']);$bounded=$bounded&&$page['scanned']<=1000&&count($page['matches'])<=25;$calls++;}
    inboxNativeCheck('native Unicode literal search reaches the original beyond ten thousand rows',$calls===11&&$bounded&&!$page['has_more']&&array_column($found,'message_id')===[900007]&&str_contains($found[0]['snippet'],'& море 🌊 100%_\\ <img>'));
    $page=ManagerConversationService::searchMessages(9900,90,'ПРОВЕРКА');
    $next=ManagerConversationService::searchMessages(9900,90,'ПРОВЕРКА',$page['before_id'],$page['snapshot_id']);
    inboxNativeCheck('native dense search uses keyset pages without duplicates',array_column($page['matches'],'message_id')===range(910051,910027)&&array_column($next['matches'],'message_id')===range(910026,910002));
    $context=ManagerConversationService::messageContext(9900,90,900007);
    inboxNativeCheck('native search target shares the bounded original context',count($context['messages'])===27&&$context['target_message_id']===900007&&$context['messages'][6]['text']==='Архив & море 🌊 100%_\\ <img>');
    inboxNativeCheck('native foreign target remains unavailable',ManagerConversationService::messageContext(9900,90,1)['available']===false);
    inboxNativeCheck('native search and context leave all original read markers unchanged',inboxNativeReadState($pdo)===$searchReadBaseline);
    // Materials use native keyset statements on that same isolated history.
    // Seed only after every accepted search and measured list comparison.
    $materialMeta=json_encode(['tour_selection'=>str_repeat('c',32),'tour_offer_id'=>99,'attachments'=>[['type'=>'file','name'=>'Synthetic contract.pdf','provider'=>'telegram','file_id'=>'private-material-secret','url'=>'https://api.telegram.org/private-material-secret']]],JSON_THROW_ON_ERROR);
    $pdo->prepare("UPDATE messages SET metadata_json=?,direction='outbound',sender_type='manager' WHERE id=909700")->execute([$materialMeta]);
    $pdo->prepare('UPDATE messages SET text=? WHERE id=910051')->execute(['Saved link https://example.org/material']);
    $materials=ManagerConversationService::messageMaterials(9900,90,'files');
    inboxNativeCheck('native materials preserve an empty bounded continuation',$materials['items']===[]&&$materials['scanned']===250&&$materials['has_more']&&$materials['before_id']===909802&&$materials['snapshot_id']===910051);
    $message->execute([950000,9900,'inbound','customer','max','New material after snapshot',$materialMeta,'2026-10-15 10:02:00']);
    $older=ManagerConversationService::messageMaterials(9900,90,'files',$materials['before_id'],$materials['snapshot_id']);
    inboxNativeCheck('native materials reach a saved file outside the latest transcript without later arrivals',array_column($older['items'],'message_id')===[909700]&&$older['snapshot_id']===910051&&$older['has_more']);
    inboxNativeCheck('native material projection never exposes provider identifiers or metadata URLs',$older['items'][0]['files']===[['type'=>'file','name'=>'Synthetic contract.pdf']]&&!str_contains(json_encode($older['items']),'private-material-secret'));
    $offers=ManagerConversationService::messageMaterials(9900,90,'offers',$materials['before_id'],$materials['snapshot_id']);
    inboxNativeCheck('native materials recognize only the recorded manager offer',array_column($offers['items'],'message_id')===[909700]&&$offers['items'][0]['kinds']===['files','offers']);
    inboxNativeCheck('native explicit materials refresh includes the newer saved file',ManagerConversationService::messageMaterials(9900,90,'files')['items'][0]['message_id']===950000);
    inboxNativeCheck('native overview preserves every previously accepted read cursor',inboxNativeReadState($pdo)===$searchReadBaseline);
    // Quotation comparison uses the same isolated native history after every
    // pre-existing population/measurement and materials assertion.
    $pdo->exec("UPDATE messages SET external_message_id='mid.native-quote' WHERE id=900007");
    $quoteText='Архив & море 🌊 100%_\\ <img>';
    $quoteMeta=json_encode(['linked_message'=>['type'=>'reply','mid'=>'mid.native-quote','text'=>$quoteText,'private'=>'private-native-quote']],JSON_THROW_ON_ERROR);
    $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=950000')->execute([$quoteMeta]);
    $quote=ManagerConversationService::linkedMessageTarget(9900,90,950000);
    inboxNativeCheck('native quote compares against the canonical decoded saved original',$quote['available']&&$quote['target_message_id']===900007&&$quote['quote_comparison']['state']==='text_matches'&&count($quote['messages'])===27);
    $pdo->prepare('UPDATE messages SET text=? WHERE id=900007')->execute(['Новые условия']);
    $quote=ManagerConversationService::linkedMessageTarget(9900,90,950000);
    inboxNativeCheck('native changed text retains distinct historical quotation and original',$quote['quote_comparison']['state']==='text_differs'&&$quote['quote_comparison']['snapshot']['text']===$quoteText&&$quote['messages'][6]['text']==='Новые условия');
    inboxNativeCheck('native comparison never exposes provider IDs or arbitrary metadata',!str_contains(json_encode($quote['quote_comparison']),'mid.native-quote')&&!str_contains(json_encode($quote['quote_comparison']),'private-native-quote'));
    $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=950000')->execute([json_encode(['linked_message'=>['type'=>'forward','mid'=>'mid.native-quote','text'=>str_repeat('Я',500)]],JSON_THROW_ON_ERROR)]);
    $pdo->prepare('UPDATE messages SET text=? WHERE id=900007')->execute([str_repeat('Я',501)]);
    $quote=ManagerConversationService::linkedMessageTarget(9900,90,950000);
    inboxNativeCheck('native matching truncated forward never certifies the whole original',$quote['quote_comparison']['state']==='excerpt_matches'&&$quote['quote_comparison']['snapshot']['may_be_truncated']);
    $pdo->exec('UPDATE messages SET external_message_id=NULL WHERE id=900007');
    $quote=ManagerConversationService::linkedMessageTarget(9900,90,950000);
    inboxNativeCheck('native unavailable original retains historical quote without a deletion claim',!$quote['available']&&$quote['quote_comparison']['state']==='unavailable'&&$quote['quote_comparison']['snapshot']['text']===str_repeat('Я',500));
    inboxNativeCheck('native comparison retains every original read cursor and source metadata',inboxNativeReadState($pdo)===$searchReadBaseline&&$pdo->query('SELECT metadata_json FROM messages WHERE id=950000')->fetchColumn()!==null);
    echo 'FULL_HISTORY_SEARCH '.json_encode(['rows'=>10051,'requests_to_old_hit'=>$calls,'max_scanned_per_request'=>1000,'max_hits_per_page'=>25,'read_only'=>true],JSON_THROW_ON_ERROR)."\n";
    // Reuse this guarded ephemeral schema/PDO. No application config or provider calls.
    require_once dirname(__DIR__,2).'/services/ManagerMessageMediaService.php';
    foreach(['HOST','NAME','USER','PASS'] as $detailConfigKey){
        $detailConfigName='CONVERSATION_DB_'.$detailConfigKey;
        if(!defined($detailConfigName))define($detailConfigName,'native-detail-fixture-only');
    }
    inboxNativeCheck('native detail fallback is enabled on the existing fixture connection',ConversationDb::isConfigured()&&ConversationDb::connection()===$pdo);
    $detailConversationId=9901;$detailMessageBase=2000000;
    $conversation->execute([$detailConversationId,1,'native-inbox',1,'max','manager','new',7,'2026-10-15 10:00:00','2026-10-15 10:01:00',0]);
    for($detailNumber=1;$detailNumber<=1001;$detailNumber++){
        $message->execute([$detailMessageBase+$detailNumber,$detailConversationId,$detailNumber===1?'outbound':'inbound',$detailNumber===1?'manager':'customer','max','Synthetic detail '.$detailNumber,null,'2026-10-15 10:00:00']);
    }
    $detailCursor=$pdo->prepare('INSERT INTO manager_conversation_reads(manager_id,conversation_id,last_read_message_id) VALUES(7,?,?) ON DUPLICATE KEY UPDATE last_read_message_id=VALUES(last_read_message_id)');
    $detailMetadataUpdate=$pdo->prepare('UPDATE messages SET metadata_json=? WHERE conversation_id=?');
    $detailSnapshot=static fn():array=>[
        inboxNativeReadState($pdo),
        $pdo->query('SELECT id,status,manager_id FROM conversations WHERE id=9901')->fetchAll(),
        $pdo->query('SELECT id,conversation_id,direction,sender_type,sender_id,channel,text,created_at,SHA2(metadata_json,256) AS metadata_sha256 FROM messages WHERE conversation_id=9901 ORDER BY id')->fetchAll(),
    ];
    foreach(['small'=>0,'large_16kb'=>16384] as $detailMetadataLabel=>$detailMetadataSize){
        $detailMetadata=['type'=>'message','private_detail_benchmark_padding'=>''];
        $detailEmptyBytes=strlen(json_encode($detailMetadata,JSON_THROW_ON_ERROR));
        $detailMetadata['private_detail_benchmark_padding']=str_repeat('x',max(0,$detailMetadataSize-$detailEmptyBytes));
        $detailMetadataJson=json_encode($detailMetadata,JSON_THROW_ON_ERROR);
        $detailMetadataUpdate->execute([$detailMetadataJson,$detailConversationId]);
        if($detailMetadataSize)inboxNativeCheck('native large metadata is exactly16KiB',strlen($detailMetadataJson)===$detailMetadataSize);
        foreach([
            'latest'=>['before'=>0,'open_unread'=>true,'read_through'=>950,'ids'=>range(802,1001),'page_queries'=>1],
            'older'=>['before'=>$detailMessageBase+802,'open_unread'=>false,'read_through'=>950,'ids'=>range(602,801),'page_queries'=>1],
            'split_unread'=>['before'=>0,'open_unread'=>true,'read_through'=>200,'ids'=>array_merge(range(181,300),range(922,1001)),'page_queries'=>3],
        ] as $detailCaseLabel=>$detailCase){
            $detailLabel=$detailMetadataLabel.'/'.$detailCaseLabel;
            $detailUsesReuse=$detailCase['before']===0;
            $detailExpectedIds=array_map(static fn(int $id):int=>$detailMessageBase+$id,$detailCase['ids']);
            $detailCursor->execute([$detailConversationId,$detailMessageBase+$detailCase['read_through']]);
            $detailStateBefore=$detailSnapshot();
            // Two warmups per path; their work and durations are not samples.
            for($detailWarm=0;$detailWarm<2;$detailWarm++)foreach([false,true] as $detailReuse){
                inboxNativeDetailRun($pdo,$detailConversationId,$detailCase['before'],$detailCase['open_unread'],$detailReuse);
            }
            $detailBefore=inboxNativeDetailRun($pdo,$detailConversationId,$detailCase['before'],$detailCase['open_unread'],false);
            $detailAfter=inboxNativeDetailRun($pdo,$detailConversationId,$detailCase['before'],$detailCase['open_unread'],true);
            inboxNativeCheck('native detail complete DTO equality '.$detailLabel,$detailBefore['detail']===$detailAfter['detail']
                &&array_map('intval',array_column($detailAfter['detail']['messages'],'id'))===$detailExpectedIds);
            inboxNativeCheck('native detail reuses one already-validated conversation '.$detailLabel,
                $detailBefore['visibility_count']===($detailUsesReuse?3:1)&&$detailAfter['visibility_count']===($detailUsesReuse?2:1)
                &&($detailUsesReuse?$detailAfter['sql_count']<$detailBefore['sql_count']:$detailAfter['sql_count']===$detailBefore['sql_count']));
            inboxNativeCheck('native detail preserves exact transcript and metadata work '.$detailLabel,
                $detailAfter['work']===$detailBefore['work']&&$detailAfter['work']['metadata_slots']===200
                &&$detailAfter['work']['metadata_rows']===200&&$detailAfter['work']['metadata_bytes']===200*strlen($detailMetadataJson)
                &&$detailAfter['work']['hydration_queries']===1&&$detailAfter['work']['page_queries']===$detailCase['page_queries']);
            inboxNativeCheck('native detail never exposes private metadata '.$detailLabel,!str_contains(json_encode($detailAfter['detail'],JSON_THROW_ON_ERROR),'private_detail_benchmark_padding'));
            $detailSamples=['before'=>[],'after'=>[]];$detailExecuteSamples=$detailSamples;$detailFetchSamples=$detailSamples;$detailPairedDelta=[];
            for($detailSample=0;$detailSample<20;$detailSample++){
                $detailPair=[];
                foreach($detailSample%2?['after','before']:['before','after'] as $detailVariant){
                    $detailResult=inboxNativeDetailRun($pdo,$detailConversationId,$detailCase['before'],$detailCase['open_unread'],$detailVariant==='after');
                    $detailExpectedRun=$detailVariant==='before'?$detailBefore:$detailAfter;
                    if($detailResult['detail']!==$detailBefore['detail']||$detailResult['sql_count']!==$detailExpectedRun['sql_count']
                        ||$detailResult['work']!==$detailExpectedRun['work']||$detailResult['visibility_count']!==$detailExpectedRun['visibility_count']){
                        throw new RuntimeException('FAIL native detail timed sample preserves complete DTO and exact work '.$detailLabel);
                    }
                    $detailSamples[$detailVariant][]=round($detailResult['ms'],3);
                    $detailExecuteSamples[$detailVariant][]=round($detailResult['execute_ms'],3);
                    $detailFetchSamples[$detailVariant][]=round($detailResult['fetch_all_ms'],3);
                    $detailPair[$detailVariant]=$detailResult['ms'];
                }
                $detailPairedDelta[]=round($detailPair['after']-$detailPair['before'],3);
            }
            $detailMedians=array_map('inboxNativeMedian',$detailSamples);
            inboxNativeCheck('native detail all40 samples preserve DTO and fixture state '.$detailLabel,count($detailSamples['before'])===20
                &&count($detailSamples['after'])===20&&$detailSnapshot()===$detailStateBefore);
            echo 'DETAIL_METADATA_BENCHMARK '.json_encode(['scope'=>'synthetic_native_detail_queue_context_reuse','case'=>$detailLabel,
                'messages_available'=>1001,'messages_returned'=>200,'metadata_bytes_each'=>strlen($detailMetadataJson),
                'optimization'=>$detailUsesReuse?'latest_queue_context_reuse':'legacy_older',
                'sample_count_each'=>20,'warmups_each'=>2,'order'=>'alternating','cache_state'=>'uncontrolled_same_server_and_connection',
                'full_detail_ms'=>$detailSamples,'execute_ms'=>$detailExecuteSamples,'fetch_all_ms'=>$detailFetchSamples,
                'median_full_detail_ms'=>$detailMedians,'median_execute_ms'=>array_map('inboxNativeMedian',$detailExecuteSamples),
                'median_fetch_all_ms'=>array_map('inboxNativeMedian',$detailFetchSamples),'paired_after_minus_before_ms'=>$detailPairedDelta,
                'median_paired_after_minus_before_ms'=>inboxNativeMedian($detailPairedDelta),
                'candidate_median_slower'=>$detailMedians['after']>$detailMedians['before'],
                'sql_count'=>['before'=>$detailBefore['sql_count'],'after'=>$detailAfter['sql_count']],
                'visibility_count'=>['before'=>$detailBefore['visibility_count'],'after'=>$detailAfter['visibility_count']],
                'message_fetch_work'=>['before'=>$detailBefore['work'],'after'=>$detailAfter['work']],
                'result_sha256'=>hash('sha256',json_encode($detailAfter['detail'],JSON_THROW_ON_ERROR)),
                'production_latency'=>null,'absolute_latency_gate'=>false,'production_speedup_claimed'=>false],JSON_THROW_ON_ERROR)."\n";
        }
    }

    // Isolate long owned histories from all earlier compatibility fixtures.
    // These are synthetic writes to the guarded empty loopback schema only.
    $longIds=range(10000,10239);
    $pdo->beginTransaction();
    foreach($longIds as $cid){
        $clock=strtotime('2026-10-15 09:00:00 UTC')+($cid-10000);
        $at=gmdate('Y-m-d H:i:s',$clock);
        $conversation->execute([$cid,1,'native-inbox',1,'max','manager','new',7,$at,gmdate('Y-m-d H:i:s',$clock+100),0]);
        $event->execute([$cid,$at]);$requestId=(int)$pdo->lastInsertId();
        $baseId=3000000+($cid-10000)*100;
        for($part=1;$part<=60;$part++){
            $kind=$part%3;$direction=$kind===1?'inbound':'outbound';$sender=$kind===1?'customer':($kind===2?'manager':'ai');
            $meta=$sender==='manager'&&$part%2===0
                ?json_encode([ManagerReplyQueueService::SEND_BOUNDARY=>['version'=>1,'customer_message_id'=>$baseId+$part-1,'request_event_id'=>$requestId]],JSON_THROW_ON_ERROR)
                :($sender==='manager'&&$part%5===0?'invalid historic metadata':'{}');
            $message->execute([$baseId+$part,$cid,$direction,$sender,'max','Synthetic long history '.$part,$meta,gmdate('Y-m-d H:i:s',$clock+$part)]);
            if($part%10===0)$event->execute([$cid,gmdate('Y-m-d H:i:s',$clock+$part)]);
        }
        // Three independent cases: a late genuine inbound, a late request, or
        // a legacy reply which resolves the newest request by timestamp.
        if($cid%3===0)$message->execute([$baseId+61,$cid,'outbound','manager','max','Synthetic final reply','{}',gmdate('Y-m-d H:i:s',$clock+61)]);
        elseif($cid%3===1)$message->execute([$baseId+61,$cid,'inbound','customer','max','Synthetic new question','{}',gmdate('Y-m-d H:i:s',$clock+61)]);
        else $event->execute([$cid,gmdate('Y-m-d H:i:s',$clock+61)]);
        // A later event ID with an older timestamp must not be lost by the aggregate.
        if($cid%7===0)$event->execute([$cid,gmdate('Y-m-d H:i:s',$clock+5)]);
    }
    $pdo->commit();
    $longArgs=[7,'mine',200,'native-inbox','','',0,['ids'=>$longIds]];
    $longReference=inboxNativeRun($pdo,ManagerConversationService::class,$longArgs);
    inboxNativeCheck('long owned cohort retains canonical bounded page',count($longReference['rows'])===200&&$longReference['metadata']===['candidate_count'=>200,'limit_reached'=>true]);
    $longBefore=inboxNativeReadState($pdo);
    $sql=$longReference['sql'];$binds=$longReference['args'];
    // Compare the actual runtime aggregate to an independently reconstructed
    // legacy request frontier. No alternate execution path in production.
    $legacy=(new ReflectionMethod(ManagerReplyQueueService::class,'sentSql'))->invoke(null,'c',true);
    $json=static fn(string $field):string=>"JSON_UNQUOTE(JSON_EXTRACT(CASE WHEN JSON_VALID(ro.metadata_json) THEN ro.metadata_json ELSE '{}' END,'$.".ManagerReplyQueueService::SEND_BOUNDARY.".".$field."'))";
    $present=$json('version');$cutoff=$json('request_event_id');
    $candidate="COALESCE((SELECT GREATEST(COALESCE(sb.explicit_cutoff,0),COALESCE((SELECT MAX(re.id) FROM conversation_events re WHERE re.conversation_id=c.id AND re.event_type='waiting_manager' AND re.created_at<=sb.legacy_created_at),0)) FROM (SELECT MAX(CASE WHEN $present IS NULL THEN ro.created_at END) AS legacy_created_at,MAX(CASE WHEN $present=1 THEN CAST(COALESCE($cutoff,0) AS UNSIGNED) ELSE 0 END) AS explicit_cutoff FROM messages ro WHERE ro.conversation_id=c.id AND ro.direction='outbound' AND ro.sender_type='manager') sb),0)";
    if(ManagerReplyQueueService::supportsCorrelatedBoundary($pdo)){
        $alternative=$sql;
        $sql=str_replace($candidate,$legacy,$alternative,$replaced);
        inboxNativeCheck('runtime Mine uses the independently measured aggregate in rank and wait clock',$replaced===2&&strpos($alternative,$legacy)===false);
    }else{
        $alternative=str_replace($legacy,$candidate,$sql,$replaced);
        inboxNativeCheck('unsupported engine keeps the legacy request frontier',$replaced>0);
    }
    $sql=str_replace('NOW()',$fixedNow,$sql);
    $alternative=str_replace('NOW()',$fixedNow,$alternative);
    $clockExpression='(CASE WHEN inbox_page.awaiting_manager_reply=1 THEN '.ManagerReplyQueueService::pendingWaitStartedSql('c',true,ManagerReplyQueueService::supportsCorrelatedBoundary($pdo)).' ELSE NULL END)';
    $withoutClock=str_replace($clockExpression,'NULL',$sql,$clockReplaced);
    inboxNativeCheck('captured Mine SQL contains exactly one display wait clock',$clockReplaced===1);
    $runRaw=static function(string $statement,array $params)use($pdo):array{
        $started=hrtime(true);$q=$pdo->prepare($statement);$q->execute($params);$rows=$q->fetchAll();$q->closeCursor();
        return ['rows'=>$rows,'ms'=>(hrtime(true)-$started)/1e6];
    };
    $measureLong=static function()use($pdo,$sql,$binds,$alternative,$runRaw,$longReference,$longArgs,$withoutClock):array{
        $oracle=$runRaw($sql,$binds)['rows'];
        // Use the last 100 too: no assumption that the first 100 are the
        // final task-ranked page. Retain the selected candidate's reply flag.
        $page=array_slice($oracle,-100);
        $pendingIds=array_map('intval',array_column(array_values(array_filter($page,static fn($r)=>!empty($r['awaiting_manager_reply']))),'id'));
        $complete=static function()use($pdo,$runRaw,$withoutClock,$binds,$pendingIds):array{
            $started=hrtime(true);$rows=array_slice($runRaw($withoutClock,$binds)['rows'],-100);
            $byId=[];
            if($pendingIds){
                $in=implode(',',array_fill(0,count($pendingIds),'?'));
                $q=$pdo->prepare('SELECT c.id,'.ManagerReplyQueueService::pendingWaitStartedSql('c',true,ManagerReplyQueueService::supportsCorrelatedBoundary($pdo)).' AS reply_wait_started_unix FROM conversations c WHERE c.id IN ('.$in.')');
                $q->execute($pendingIds);$byId=array_column($q->fetchAll(),'reply_wait_started_unix','id');$q->closeCursor();
            }
            foreach($rows as &$row)$row['reply_wait_started_unix']=$byId[(int)$row['id']]??null;unset($row);
            return ['rows'=>$rows,'ms'=>(hrtime(true)-$started)/1e6];
        };
        $variants=['current'=>static fn()=>$runRaw($sql,$binds),'frontier'=>static fn()=>$runRaw($alternative,$binds),'deferred_clock'=>$complete];
        $times=['current'=>[],'frontier'=>[],'deferred_clock'=>[]];
        for($sample=0;$sample<9;$sample++){
            $order=array_keys($variants);if($sample%2)$order=array_reverse($order);
            foreach($order as $key){
                $result=$variants[$key]();
                if($result['rows']!==($key==='deferred_clock'?$page:$oracle))throw new RuntimeException('FAIL long Mine variant changes projected rows '.$key);
                $times[$key][]=$result['ms'];
            }
        }
        $actual=inboxNativeRun($pdo,ManagerConversationService::class,$longArgs);
        if($actual['rows']!==$longReference['rows']||$actual['metadata']!==$longReference['metadata'])throw new RuntimeException('FAIL long Mine index changes authorized service page');
        $stats=[];foreach($times as $key=>$values){sort($values);$stats[$key]=['median_ms'=>round($values[4],3),'max_ms'=>round(max($values),3)];}
        $plans=['current'=>inboxNativePlan($pdo,$sql,$binds),'frontier'=>inboxNativePlan($pdo,$alternative,$binds)];
        return ['samples_per_variant'=>9,'candidate_rows'=>count($oracle),'hydrated_rows'=>count($page),'deferred_pending_clocks'=>count($pendingIds),'timing'=>$stats,'plans'=>$plans];
    };
    if(ManagerReplyQueueService::supportsCorrelatedBoundary($pdo)){
        $longBaseline=$measureLong();
        $pdo->exec('CREATE INDEX fixture_inbox_sender ON messages(conversation_id,sender_type,direction,id)');
        $longSender=$measureLong();
        $pdo->exec('CREATE INDEX fixture_inbox_event ON conversation_events(conversation_id,event_type,created_at,id)');
        $longCombined=$measureLong();
        $pdo->exec('DROP INDEX fixture_inbox_event ON conversation_events');
        $pdo->exec('DROP INDEX fixture_inbox_sender ON messages');
        $longRestored=$measureLong();
        inboxNativeCheck('long-history frontier and deferred wait clock preserve exact native projections with each index variant',inboxNativeReadState($pdo)===$longBefore);
        echo 'LONG_MINE_QUERY_EXPERIMENT '.json_encode(['conversations'=>count($longIds),'messages_per_conversation'=>60,'baseline'=>$longBaseline,'sender_index'=>$longSender,'combined_indexes'=>$longCombined,'restored'=>$longRestored,'production_speedup'=>null],JSON_THROW_ON_ERROR)."\n";

        // Put both clock sources on the first Waiting page. In 10000 the
        // legacy reply at +60 covers the simultaneous request, leaving +61's
        // inbound pending. In 10001 the last request itself is still pending.
        $inboundAt=strtotime('2026-10-15 09:01:01 UTC');
        $requestAt=strtotime('2026-10-15 09:01:02 UTC');
        $pdo->exec("UPDATE messages SET created_at='2026-10-15 09:01:00' WHERE id=3000059");
        $pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=3000061')
            ->execute([json_encode(ConversationRecordClock::stamp([],$inboundAt),JSON_THROW_ON_ERROR)]);
        $pdo->prepare("UPDATE conversation_events SET payload_json=? WHERE conversation_id=10001 AND event_type='waiting_manager' ORDER BY id DESC LIMIT 1")
            ->execute([json_encode(ConversationRecordClock::stamp([],$requestAt),JSON_THROW_ON_ERROR)]);
        foreach(['list','counter'] as $projection){
            $pdo->resetEvidence();
            if($projection==='list')ManagerConversationService::listPipelineCandidates(7,'waiting','native-inbox');
            else ManagerConversationService::queueCountRows(7,'waiting','native-inbox');
            $runtime=str_replace('NOW()',$fixedNow,$pdo->listSql??'');$params=$pdo->listArgs;
            $previous=str_replace($candidate,$legacy,$runtime,$replaced);
            inboxNativeCheck("Waiting $projection uses the aggregate in filter and clock",$replaced===2&&!str_contains($runtime,$legacy));
            $oldReads=inboxNativeKeyReads($pdo,$previous,$params);
            $newReads=inboxNativeKeyReads($pdo,$runtime,$params);
            inboxNativeCheck("Waiting $projection preserves all 200 raw rows and their order",count($oldReads['rows'])===200&&$oldReads['rows']===$newReads['rows']);
            inboxNativeCheck("Waiting $projection orders pending inbound and request by their recorded clocks",
                array_column(array_slice($newReads['rows'],0,2),'reply_wait_started_unix','id')===[10000=>$inboundAt,10001=>$requestAt]);
            echo 'WAITING_QUERY_READS '.json_encode(['projection'=>$projection,'legacy'=>$oldReads['handler_read_key'],
                'aggregate'=>$newReads['handler_read_key'],'production_speedup'=>null],JSON_THROW_ON_ERROR)."\n";
        }
        inboxNativeCheck('Waiting comparisons preserve all read cursors',inboxNativeReadState($pdo)===$longBefore);
    }

    echo 'EVIDENCE ' . json_encode(['scope'=>'synthetic_native_service_list','base_sha'=>'bc9d104b1f9619d5d6cbb0a7ee05dced06376abf',
        'owned_fixture_rows'=>count(array_filter($fixtures,static fn(array $f):bool=>$f['project']==='native-inbox'&&$f['owner']===7&&$f['status']==='manager'&&!$f['isTest'])),
        'sample_count_each'=>20,'order'=>'alternating','cache_state'=>'two_warmups_each_uncontrolled_server_cache','result_sha256'=>hash('sha256',json_encode([$before['rows'],$before['metadata']],JSON_THROW_ON_ERROR)),
        'full_list_ms'=>$samples,'list_execute_ms'=>$execSamples,'sql_counts'=>$counts,
        'median_full_list_ms'=>array_map('inboxNativeMedian',$samples),'median_list_execute_ms'=>array_map('inboxNativeMedian',$execSamples),
        'production_or_browser_speedup_claimed'=>false],JSON_THROW_ON_ERROR) . "\n";
    echo 'Native inbox query page: ' . $passed . " checks passed\n";
} catch (Throwable $error) {
    $reason = $error instanceof RuntimeException && str_starts_with($error->getMessage(),'FAIL ') ? $error->getMessage() : 'fixture_or_native_comparison_failed';
    $sqlstate = $error instanceof PDOException && preg_match('/\A[A-Z0-9]{5}\z/D',(string)$error->getCode()) ? (string)$error->getCode() : 'none';
    fwrite(STDERR,$reason . ' class=' . ($error instanceof PDOException ? 'PDOException' : 'Throwable') . ' sqlstate=' . $sqlstate . "\n"); exit(1);
}
