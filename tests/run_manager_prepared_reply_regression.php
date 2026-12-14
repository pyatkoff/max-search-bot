<?php

declare(strict_types=1);
require_once __DIR__.'/fixtures/regional_access_schema.php';


require_once dirname(__DIR__).'/services/ManagerAutomaticDraftService.php';
require_once dirname(__DIR__).'/services/ManagerDraftPilotCollector.php';

/** Exercise the real authorization/snapshot services; only the cache may write. */
final class PreparedReplyStatement extends PDOStatement
{
    protected function __construct(private WeakReference $owner) {}
    public function execute(?array $params = null): bool
    {
        $pdo = $this->owner->get();
        if (!$pdo instanceof PreparedReplyPdo) throw new RuntimeException('fixture_connection_closed');
        $pdo->observe($this->queryString);
        if($pdo->failTakeMetric && ($params[1]??null)==='manager_waiting_ghost_at_take'){
            $pdo->failTakeMetric=false;
            throw new RuntimeException('fixture_take_metric_failed');
        }
        return parent::execute($params);
    }

    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT,
        int $cursorOffset = 0): mixed
    {
        $row = parent::fetch($mode,$cursorOrientation,$cursorOffset);
        $pdo = $this->owner->get();
        if ($row !== false && $pdo instanceof PreparedReplyPdo && $pdo->shownRowsRead !== null
            && str_contains($this->queryString,"event_type='manager_ghost_shown'")) {
            ++$pdo->shownRowsRead;
        }
        return $row;
    }
}

final class PreparedReplyPdo extends PDO
{
    public const TABLES = ['manager_ghost_trigger_latency','manager_ghost_sol_metrics','manager_ghost_audit_pairs','manager_preparation_queue_policies','manager_personal_workspace_operations','manager_personal_workspace_states','manager_prepared_reply_input_links','manager_prepared_reply_inputs','manager_tour_selection_publications','manager_supervision_sources','manager_supervision','admin_audit_log','manager_assignments','lead_stage_history','manager_preparation_cursors','lead_tasks','manager_ai_drafts','manager_prepared_replies','manager_conversation_reads','messages','conversation_events','manager_group_members','conversation_sources','conversations','manager_customer_names','customers','manager_projects','managers','projects'];
    public static bool $mysqlFixture = false;
    public bool $guard = false;
    public bool $supervisorWrites = false;
    public bool $preferenceWrites = false;
    public ?Closure $beforeSupervisorAudit = null;
    public int $sourceWriteAttempts = 0;
    public int $cacheWrites = 0;
    public ?int $shownRowsRead = null;
    public array $executed = [];
    public ?Closure $beforeCursorUpdate = null;
    public ?Closure $beforeRetire = null;
    public ?Closure $beforeReceiptLink = null;
    public ?Closure $beforeLegacyBindingRead = null;
    public ?Closure $beforeInputAnnotation = null;
    public bool $failTakeMetric = false;
    public bool $failDraftProbeOnce = false;
    public bool $failSnapshotOnce = false;
    public ?Closure $beforeOpenBindingRead = null;
    public ?Closure $beforeAiInboxConfirmation = null;
    public ?Closure $beforeQuietGate = null;
    public ?Closure $beforeJobPolicy = null;
    public ?Closure $beforeWorkerRead = null;
    public ?Closure $beforePreviewArchive = null;
    public ?Closure $beforePreviewSource = null;

    public function __construct()
    {
        $options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES=>false];
        if (self::$mysqlFixture) {
            // Explicit opt-in to a disposable test database. Never drop a table
            // until both the requested and selected database satisfy this fence.
            $dsn = getenv('PREPARED_REPLY_MYSQL_DSN');
            if (!is_string($dsn) || !str_starts_with($dsn, 'mysql:')
                || preg_match('/(?:\Amysql:|;)dbname=(maxbot_prepared_test(?:_[a-zA-Z0-9_]+)?)(?:;|\z)/D', $dsn, $match) !== 1) {
                throw new RuntimeException('unsafe_mysql_fixture_database');
            }
            $options[PDO::ATTR_EMULATE_PREPARES] = false;
            parent::__construct($dsn, getenv('PREPARED_REPLY_MYSQL_USER') ?: null, getenv('PREPARED_REPLY_MYSQL_PASS') ?: null, $options);
            if (parent::query('SELECT DATABASE()')->fetchColumn() !== $match[1]) throw new RuntimeException('unsafe_mysql_fixture_database');
            parent::exec('SET NAMES utf8mb4');
            $this->resetMysqlTables();
        } else {
            parent::__construct('sqlite::memory:', null, null, $options);
        }
        // A strong reference in the statement attributes keeps this fixture
        // connection alive after the next disposable fixture takes its place.
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PreparedReplyStatement::class, [WeakReference::create($this)]]);
    }

    public function resetMysqlTables(): void
    {
        if ($this->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql') return;
        $database = parent::query('SELECT DATABASE()')->fetchColumn();
        if (!is_string($database) || preg_match('/\Amaxbot_prepared_test(?:_[a-zA-Z0-9_]+)?\z/D', $database) !== 1) throw new RuntimeException('unsafe_mysql_fixture_database');
        foreach (['customer_channels','manager_group_territory_regions','manager_group_territories','manager_regional_access',...self::TABLES] as $table) parent::exec('DROP TABLE IF EXISTS '.$table);
    }

    public function observe(string $sql): void
    {
        if (!$this->guard) return;
        if ($this->failDraftProbeOnce && str_contains($sql, 'FROM manager_prepared_replies') && str_contains($sql, 'JSON_VALID')) {
            $this->failDraftProbeOnce = false;
            throw new PDOException('synthetic_draft_probe_failure');
        }
        if ($this->beforeCursorUpdate !== null && str_starts_with($sql, 'UPDATE manager_preparation_cursors SET')) {
            $callback=$this->beforeCursorUpdate; $this->beforeCursorUpdate=null; $callback($this);
        }
        if ($this->failSnapshotOnce && preg_match('/\bFROM messages\b/i',$sql)){$this->failSnapshotOnce=false;throw new RuntimeException('synthetic_snapshot_failure');}
        if ($this->beforeRetire !== null && str_contains($sql,"WHERE job_id=? AND status='pending' AND context_revision=")){$callback=$this->beforeRetire;$this->beforeRetire=null;$callback($this);}
        if ($this->beforeLegacyBindingRead !== null && str_starts_with($sql,'SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND manager_id=? AND project_key=? AND context_revision=?')){$callback=$this->beforeLegacyBindingRead;$this->beforeLegacyBindingRead=null;$callback($this);}
        if ($this->beforeInputAnnotation !== null && str_starts_with($sql,'UPDATE manager_prepared_replies SET customer_input_revision=')){$callback=$this->beforeInputAnnotation;$this->beforeInputAnnotation=null;$callback($this);}
        if ($this->beforeOpenBindingRead !== null && str_starts_with($sql,"SELECT * FROM manager_prepared_replies WHERE conversation_id=? AND requested_by_manager_id=? AND purpose='open_chat' AND project_key=? AND manager_id=?")){$callback=$this->beforeOpenBindingRead;$this->beforeOpenBindingRead=null;$callback($this);}
        if ($this->beforeAiInboxConfirmation !== null && str_starts_with($sql,'SELECT c.id,c.project_key,c.source_id,c.channel,c.status,c.manager_id,v.role,')){$callback=$this->beforeAiInboxConfirmation;$this->beforeAiInboxConfirmation=null;$callback($this);}
        if ($this->beforeQuietGate!==null&&str_starts_with($sql,'SELECT m.id,m.metadata_json,c.status FROM conversations'))($this->beforeQuietGate)($this);
        if ($this->beforeJobPolicy!==null&&str_starts_with($sql,'SELECT manager_id,status,project_key FROM conversations WHERE id=?')){
            $callback=$this->beforeJobPolicy;$this->beforeJobPolicy=null;$callback($this);
        }
        if ($this->beforeWorkerRead!==null&&str_starts_with($sql,'SELECT j.*,pc.manager_id AS policy_current_owner')){
            ($this->beforeWorkerRead)($this);
        }
        if($this->beforeReceiptLink!==null&&str_starts_with($sql,'INSERT INTO manager_prepared_reply_input_links')){$cb=$this->beforeReceiptLink;$this->beforeReceiptLink=null;$cb();}
        if($this->beforePreviewSource!==null&&str_starts_with($sql,'SELECT mi.id,mi.text,mi.created_at,mi.channel,mi.metadata_json FROM messages mi')){
            ($this->beforePreviewSource)($this);
        }
        if($this->beforePreviewArchive!==null&&str_starts_with($sql,'SELECT receipt_id FROM manager_prepared_reply_input_links')){
            $callback=$this->beforePreviewArchive;$this->beforePreviewArchive=null;$callback($this);
        }
        $this->executed[] = $sql;
        if (preg_match('/\A\s*SELECT\b/i', $sql)) return;
        if($this->preferenceWrites&&preg_match('/\A\s*(?:INSERT(?:\s+(?:OR\s+)?IGNORE)?\s+INTO|UPDATE|DELETE\s+FROM)\s+(?:manager_personal_workspace_states|manager_personal_workspace_operations|manager_preparation_queue_policies)\b/i',$sql))return;
        if ($this->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            && in_array($sql, ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ','SET TRANSACTION READ ONLY'], true)) return;
        if (preg_match('/\A\s*(?:INSERT(?:\s+(?:OR\s+)?IGNORE)?\s+INTO|UPDATE|DELETE\s+FROM)\s+(?:manager_prepared_replies|manager_preparation_cursors|manager_prepared_reply_inputs|manager_prepared_reply_input_links|manager_ghost_sol_metrics|manager_ghost_trigger_latency)\b/i', $sql)) {
            ++$this->cacheWrites;
            return;
        }
        if($this->supervisorWrites && preg_match('/\A\s*(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+(?:manager_supervision(?:_sources)?|admin_audit_log)\b/i',$sql)){
            if($this->beforeSupervisorAudit!==null && str_starts_with($sql,'INSERT INTO admin_audit_log')){$callback=$this->beforeSupervisorAudit;$this->beforeSupervisorAudit=null;$callback();}
            return;
        }
        ++$this->sourceWriteAttempts;
        throw new RuntimeException('fixture_rejected_source_write');
    }

    public function exec(string $statement): int|false
    {
        $this->observe($statement);
        return parent::exec($statement);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->observe($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    /** Synthetic source changes belong to the test, never to the service. */
    public function mutate(string $sql): void
    {
        $before = $this->guard;
        $this->guard = false;
        try { parent::exec($sql); } finally { $this->guard = $before; }
    }
}

$preparedReplyPassed = 0;
function preparedReplyCheck(string $name, bool $ok): void
{
    global $preparedReplyPassed;
    if (!$ok) throw new RuntimeException('FAIL '.$name);
    ++$preparedReplyPassed;
    echo 'PASS '.$name."\n";
}

/** Catch both the canonical UI page and the narrower draft evidence query. */
function preparedReplyHistoryRead(string $sql): bool
{
    return str_starts_with($sql,'SELECT id,direction,sender_type,text,created_at,')
        || str_starts_with($sql,'SELECT id,metadata_json FROM messages');
}

function preparedReplyFixture(string $channel = 'telegram'): PreparedReplyPdo
{
    $pdo = new PreparedReplyPdo();regionalAccessFixtureSchema($pdo);
    (new ReflectionProperty(ConversationDb::class, 'pdo'))->setValue(null, $pdo);
    foreach ([ProjectAccessService::class, ManagerAuthService::class, RoutingAccessService::class] as $class) {
        (new ReflectionProperty($class, 'schemaReady'))->setValue(null, false);
    }
    ProjectConfig::resetForTests(['id'=>'anytour', 'brand'=>['name'=>'Synthetic project']]);
    $schema = "CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
CREATE TABLE managers(id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
CREATE TABLE customers(id INTEGER PRIMARY KEY,display_name TEXT,phone TEXT,email TEXT);
CREATE TABLE manager_customer_names(customer_id INTEGER PRIMARY KEY,working_name TEXT,version INTEGER);
CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,source_id INTEGER,channel TEXT,entry_channel TEXT,attribution_region TEXT,attribution_campaign TEXT,status TEXT,lead_stage_key TEXT,manager_id INTEGER,started_at TEXT,last_message_at TEXT,closed_at TEXT,external_chat_id TEXT,is_test INTEGER NOT NULL DEFAULT 0);
CREATE TABLE conversation_sources(id INTEGER PRIMARY KEY,display_name TEXT,is_active INTEGER,primary_group_id INTEGER,fallback_mode TEXT,fallback_group_id INTEGER,fallback_after_minutes INTEGER);
CREATE TABLE manager_group_members(manager_id INTEGER,group_id INTEGER);
CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_type TEXT,payload_json TEXT,created_at TEXT);
CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,text TEXT,created_at TEXT,channel TEXT,metadata_json TEXT,sender_id TEXT,external_message_id TEXT);
CREATE INDEX idx_messages_conversation ON messages(conversation_id,id);
CREATE TABLE manager_conversation_reads(manager_id INTEGER,conversation_id INTEGER,last_read_message_id INTEGER,updated_at TEXT,PRIMARY KEY(manager_id,conversation_id));
CREATE TABLE lead_tasks(id INTEGER PRIMARY KEY,conversation_id INTEGER,assigned_manager_id INTEGER,status TEXT,due_at_utc TEXT);
CREATE TABLE manager_preparation_cursors(project_key VARCHAR(64),lane VARCHAR(10),after_id INTEGER NOT NULL,version INTEGER NOT NULL,PRIMARY KEY(project_key,lane));
CREATE TABLE manager_ai_drafts(draft_id CHAR(32) PRIMARY KEY,conversation_id INTEGER,manager_id INTEGER,project_key VARCHAR(64),context_revision CHAR(64),instruction_revision CHAR(64),latest_message_id INTEGER,proposal_json BLOB,created_at VARCHAR(19),preparation_job_id CHAR(64));
CREATE TABLE manager_prepared_replies(job_id CHAR(64) PRIMARY KEY,conversation_id INTEGER NOT NULL,manager_id INTEGER NOT NULL,project_key TEXT NOT NULL,context_revision CHAR(64) NOT NULL,instruction_revision CHAR(64) NOT NULL,latest_message_id INTEGER NOT NULL,status TEXT NOT NULL,proposal_json TEXT,proposal_sha256 CHAR(64),created_at TEXT NOT NULL,prepared_at TEXT,expires_at TEXT,customer_input_revision CHAR(64),purpose TEXT NOT NULL DEFAULT 'background',requested_by_manager_id INTEGER,viewer_access_revision CHAR(64),worker_started_at TEXT);
INSERT INTO projects VALUES(1,'anytour','Synthetic project',1),(2,'other','Other project',1);
INSERT INTO managers VALUES(1,'owner','PRIVATE manager','manager','PRIVATE@example.test',1,1),(2,'admin','PRIVATE admin','admin','',1,1),(3,'outside','Outside project','admin','',1,1);
INSERT INTO manager_projects VALUES(1,1),(2,1),(3,2);
INSERT INTO customers VALUES(10,'PRIVATE customer','79995554433','PRIVATE@example.test');
INSERT INTO manager_customer_names VALUES(10,'PRIVATE working label',1);
INSERT INTO conversations VALUES(101,10,'anytour',0,'telegram','','','','manager','new',1,'2026-10-19 10:00:00','2026-10-19 10:01:00',NULL,'PRIVATE external chat',0);
INSERT INTO manager_conversation_reads VALUES(1,101,1,'2026-10-19 10:00:00');
INSERT INTO messages VALUES(1,101,'outbound','manager','Здравствуйте!','2026-10-19 10:00:00','telegram',NULL,'PRIVATE','PRIVATE');
INSERT INTO messages VALUES(2,101,'inbound','customer','Подберите тур в Турцию на двоих, бюджет 200000 рублей.','2026-10-19 10:01:00','telegram',NULL,'PRIVATE','PRIVATE');
";
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        // The production cache migration has a BIGINT UNSIGNED conversation FK
        // and binary bounded proposal storage; exercise those actual constraints.
        $schema = str_replace('CREATE TABLE conversations(id INTEGER PRIMARY KEY', 'CREATE TABLE conversations(id BIGINT UNSIGNED PRIMARY KEY', $schema);
        $schema = str_replace('CREATE TABLE messages(id INTEGER PRIMARY KEY', 'CREATE TABLE messages(id BIGINT UNSIGNED PRIMARY KEY', $schema);
        $schema = preg_replace('/CREATE TABLE manager_preparation_cursors\([^;]+;/s', '', $schema);
        $schema = preg_replace('/CREATE TABLE manager_prepared_replies\([^;]+;/s', '', $schema);
        $schema = preg_replace('/(CREATE TABLE [^;]+\));/s', '$1 ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;', $schema);
        if (!is_string($schema)) throw new RuntimeException('invalid_mysql_fixture_schema');
        $migration = file_get_contents(dirname(__DIR__).'/migrations/044_manager_prepared_replies.sql');
        if (!is_string($migration)) throw new RuntimeException('missing_mysql_fixture_migration');
        $pdo->exec($schema);
        $pdo->exec($migration);
        $pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/050_manager_preparation_cursors.sql'));
        $pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/062_prepared_reply_customer_input.sql'));
        $pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/069_prepared_reply_open_requests.sql'));
        $pdo->exec(file_get_contents(dirname(__DIR__).'/migrations/114_manager_prepared_reply_worker_start.sql'));
    } else {
        $pdo->exec($schema);
    }
    require_once __DIR__.'/support/prepared-input-fixture.php';
    preparedInputFixtureSchema($pdo);
    // Automatic eligibility uses real source time; keep the generic input fresh.
    $pdo->prepare('UPDATE messages SET created_at=? WHERE id=2')->execute([gmdate('Y-m-d H:i:s',time()-60)]);
    if ($channel !== 'telegram') {
        $pdo->prepare('UPDATE conversations SET channel=?')->execute([$channel]);
        $pdo->prepare('UPDATE messages SET channel=?')->execute([$channel]);
    }
    $pdo->guard = true;
    return $pdo;
}

function preparedReplySourceState(PreparedReplyPdo $pdo): array
{
    $state = [];
    foreach (['lead_tasks','projects','manager_projects','managers','customers','manager_customer_names','conversations','conversation_sources','manager_group_members','conversation_events','messages','manager_conversation_reads'] as $table) {
        $state[$table] = $pdo->query('SELECT * FROM '.$table)->fetchAll();
    }
    return $state;
}

function preparedReplySnapshot(int $actor = 1): array
{
    return ManagerAiDraftContextService::snapshot(101, $actor);
}

function preparedReplyRow(array $snapshot, array $changes = []): array
{
    return array_replace(['conversation_id'=>101,'manager_id'=>1,'project_key'=>'anytour',
        'context_revision'=>$snapshot['revision'],'latest_message_id'=>$snapshot['latest_message_id']], $changes);
}

function preparedReplyProposal(array $changes = []): array
{
    return array_replace(['ok'=>true,'should_draft'=>true,'draft'=>'Подскажите, пожалуйста, из какого города планируете вылет и на какие даты?',
        'next_action'=>'clarify','reason'=>'Для подбора не указаны город вылета и даты поездки.',
        'checks'=>[],'evidence_message_ids'=>[2],'history_incomplete'=>false], $changes);
}

/** Return the server-generated opaque identity, never manufacture a job ID. */
function preparedReplyQueue(array $snapshot): string
{
    $queued = ManagerPreparedReplyService::enqueue([preparedReplyRow($snapshot)]);
    if (($queued['ok'] ?? false) !== true || count($queued['job_ids'] ?? []) !== 1) throw new RuntimeException('FAIL enqueue fixture');
    return $queued['job_ids'][0];
}

/** Same native fixtures execute this on SQLite and CI MySQL. */
function preparedReplyCoverage(): void
{
    $pdo=preparedReplyFixture();
    $pdo->mutate('DELETE FROM messages; DELETE FROM conversations');
    $seed=static function(int $id,bool $answered,bool $old=false)use(&$pdo):void{
        $pdo->prepare("INSERT INTO conversations VALUES(?,10,'anytour',0,'telegram','','','','manager','new',1,'2020-01-01 10:00:00','2020-01-01 10:01:00',NULL,'synthetic',0)")->execute([$id]);
        $pdo->prepare("INSERT INTO messages VALUES(?,?,'inbound','customer','Нужен тур',?,'telegram',NULL,'synthetic','synthetic')")->execute([$id*10,$id,$old?'2020-01-01 10:00:00':gmdate('Y-m-d H:i:s',time()-60)]);
        if($answered)$pdo->prepare("INSERT INTO messages VALUES(?,?,'outbound','manager','Уточняю условия',?,'telegram',NULL,'synthetic','synthetic')")->execute([$id*10+1,$id,gmdate('Y-m-d H:i:s')]);
    };
    $pdo->guard=false;
    foreach(range(1001,1045) as $id)$seed($id,false);
    foreach(range(2001,2009) as $id){$seed($id,true);$pdo->prepare("INSERT INTO lead_tasks VALUES(?,?,1,'open','2020-01-02 10:00:00')")->execute([$id,$id]);}
    foreach(range(3001,3014) as $id)$seed($id,true);
    foreach(range(4001,4025) as $id)$seed($id,false,true);
    $pdo->guard=true;$before=preparedReplySourceState($pdo);
    $first=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('automatic preparation has a20-candidate bound on actual fresh input',($first['ok']??false)&&$first['candidate_count']===20&&$first['queue']['inserted']===20);
    for($pass=0;$pass<7;$pass++){
        $batch=ManagerPreparedReplyService::collectAndEnqueue([1]);
        preparedReplyCheck('fresh rotation retains bounded progress',($batch['ok']??false)&&$batch['candidate_count']<=20&&$batch['exported_count']<=20);
    }
    $ids=array_map('intval',$pdo->query('SELECT conversation_id FROM manager_prepared_replies ORDER BY conversation_id')->fetchAll(PDO::FETCH_COLUMN));
    preparedReplyCheck('only45fresh unanswered clients enter queue not answered due active or archive', $ids===range(1001,1045));
    preparedReplyCheck('automatic scan reuses only waiting and verify cursors', (int)$pdo->query('SELECT COUNT(*) FROM manager_preparation_cursors')->fetchColumn()===2);
    $unchanged=$pdo->query('SELECT * FROM manager_prepared_replies ORDER BY job_id')->fetchAll();
    foreach([1,2,3,7,19,20] as $limit){
        $pdo->executed=[];$pending=ManagerPreparedReplyService::pending($limit);
        preparedReplyCheck('worker inventory '.$limit.' uses one bounded metadata query',($pending['ok']??false)&&count($pending['jobs'])===$limit&&count($pdo->executed)===1);
    }
    preparedReplyCheck('worker selection does not consume jobs or change business state',$unchanged===$pdo->query('SELECT * FROM manager_prepared_replies ORDER BY job_id')->fetchAll()&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
    $processed=[];
    for($pass=0;$pass<4;$pass++){
        $jobs=ManagerPreparedReplyService::pending(20)['jobs'];
        foreach($jobs as $job){
            $snap=ManagerAiDraftContextService::snapshot($job['conversation_id'],1);
            $proposal=preparedReplyProposal(['evidence_message_ids'=>[$job['conversation_id']*10]]);
            if(!(ManagerPreparedReplyService::complete($job['job_id'],$snap['revision'],$proposal)['ok']??false))throw new RuntimeException('FAIL fresh queue completion');
            $processed[]=$job['conversation_id'];
        }
    }
    sort($processed);
    preparedReplyCheck('fresh pages drain all45clients without duplicate work',$processed===range(1001,1045));
    $pdo->executed=[];$again=ManagerPreparedReplyService::collectAndEnqueue([1]);
    $fullReads=array_filter($pdo->executed,'preparedReplyHistoryRead');
    preparedReplyCheck('handled customer input is skipped before full context capture',$again['exported_count']===0&&$again['queue']['inserted']===0&&$fullReads===[]);

    $pdo=preparedReplyFixture();$snap=preparedReplySnapshot();$job=preparedReplyQueue($snap);
    preparedReplyCheck('completed reply validates',ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok']);
    $pdo->mutate("UPDATE manager_prepared_replies SET created_at='2020-01-01 00:00:00',prepared_at='2020-01-01 00:00:01',expires_at='2020-01-01 01:00:01'");
    $old=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    $kept=ManagerPreparedReplyService::enqueue([preparedReplyRow($snap)],true);
    preparedReplyCheck('completed unchanged input never renews merely because itsTTL expired',($kept['inserted']??-1)===0&&$kept['job_ids']===[$job]&&$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()===$old);
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Клик','2026-10-19 10:02:00','telegram','{\"type\":\"callback\"}','synthetic','synthetic')");
    $changed=preparedReplySnapshot();$kept=ManagerPreparedReplyService::enqueue([preparedReplyRow($changed)],true);
    preparedReplyCheck('later callback and full context revision do not reopen handled input',($kept['inserted']??-1)===0&&$kept['job_ids']===[$job]);
    $pdo->mutate("UPDATE messages SET text='Новые даты поездки' WHERE id=2");
    $changed=preparedReplySnapshot();$fresh=ManagerPreparedReplyService::enqueue([preparedReplyRow($changed)],true);
    preparedReplyCheck('edited real customer input creates new work',($fresh['inserted']??0)===1&&$fresh['job_ids'][0]!==$job);
    $new=$fresh['job_ids'][0];$pdo->mutate("UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00' WHERE status='pending'");
    $renewed=ManagerPreparedReplyService::enqueue([preparedReplyRow($changed)],true);
    preparedReplyCheck('unfinished expired work remains recoverable without renewing completed decisions',($renewed['inserted']??0)===1&&$renewed['job_ids'][0]!==$new);
    preparedReplyCheck('automatic changes preserve source and read-only manual scope',$pdo->sourceWriteAttempts===0&&!$pdo->inTransaction());
}

function preparedReplyReferenceRecovery(): void
{
    $catalog=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $catalog->sqliteCreateFunction('UNIX_TIMESTAMP',static fn(string $value):int=>(int)strtotime($value.' UTC'),1);
    $catalog->exec("CREATE TABLE catalog_departures(id INTEGER PRIMARY KEY,name TEXT,name_genitive TEXT,is_active INTEGER); CREATE TABLE catalog_countries(id INTEGER PRIMARY KEY,name TEXT,is_active INTEGER); INSERT INTO catalog_departures VALUES(1,'Москва','Москвы',1); INSERT INTO catalog_countries VALUES(4,'Турция',1)");
    foreach(['catalog_departure_countries','catalog_departure_countries_direct','catalog_departure_countries_charter','catalog_departure_countries_direct_charter'] as $table){
        $catalog->exec("CREATE TABLE {$table}(departure_id INTEGER,country_id INTEGER,is_active INTEGER,synced_at TEXT)");
        $catalog->prepare("INSERT INTO {$table} VALUES(1,4,1,?)")->execute([gmdate('Y-m-d H:i:s',time()-120)]);
    }
    (new ReflectionProperty(HotelDatabase::class,'pdo'))->setValue(null,$catalog);
    try{
        $pdo=preparedReplyFixture();$snapshot=preparedReplySnapshot();$old=preparedReplyQueue($snapshot);
        $before=preparedReplySourceState($pdo);
        foreach(['catalog_departure_countries','catalog_departure_countries_direct','catalog_departure_countries_charter','catalog_departure_countries_direct_charter'] as $table)$catalog->exec("UPDATE {$table} SET synced_at='".gmdate('Y-m-d H:i:s',time()-60)."'");
        $current=preparedReplySnapshot();
        preparedReplyCheck('catalog sync changes full revision without changing latest message', $current['latest_message_id']===$snapshot['latest_message_id']&&$current['revision']!==$snapshot['revision']);
        preparedReplyCheck('old nonexpired reference job context and save remain rejected', (ManagerPreparedReplyService::context($old)['error']??'')==='stale_context'&&(ManagerPreparedReplyService::complete($old,$snapshot['revision'],preparedReplyProposal())['error']??'')==='stale_context');
        // Ordinary collector starts AFTER the affected client; new enquiries must
        // not be required to revisit it before pending capacity is reconciled.
        $pdo->mutate("INSERT INTO manager_preparation_cursors VALUES('anytour','waiting',101,1),('anytour','due',101,1),('anytour','active',101,1)");
        $pdo->guard=false;
        foreach(range(201,225) as $id){
            $pdo->prepare("INSERT INTO conversations SELECT ?,customer_id,project_key,source_id,channel,entry_channel,attribution_region,attribution_campaign,status,lead_stage_key,manager_id,started_at,last_message_at,closed_at,external_chat_id,is_test FROM conversations WHERE id=101")->execute([$id]);
            $pdo->prepare("INSERT INTO messages SELECT ?,?,direction,sender_type,text,created_at,channel,metadata_json,sender_id,external_message_id FROM messages WHERE id=2")->execute([$id*10,$id]);
        }
        $pdo->guard=true;$before=preparedReplySourceState($pdo);
        $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
        $ids=array_column(ManagerPreparedReplyService::pending(20)['jobs']??[],'job_id');
        preparedReplyCheck('scheduled full revision reconciliation releases old inventory beforeTTL', ($pass['ok']??false)&&!in_array($old,$ids,true));
        $q=$pdo->query("SELECT job_id FROM manager_prepared_replies WHERE conversation_id=101 AND status='pending' AND expires_at>='".gmdate('Y-m-d H:i:s',time()+1)."'");$fresh=$q->fetchColumn();
        preparedReplyCheck('same client receives a different readable canonical job before its collector turn', is_string($fresh)&&$fresh!==$old&&(ManagerPreparedReplyService::context($fresh)['ok']??false));
        preparedReplyCheck('reconciliation is bounded and does not mutate business source', ($pass['reconciliation']['checked']??0)===1&&($pass['reconciliation']['retired']??0)===1&&($pass['reconciliation']['renewed']??0)===1&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
    }finally{HotelDatabase::resetForTests();}
}

function preparedReplyReconciliationBoundaries(): void
{
    $pdo=preparedReplyFixture();preparedReplyQueue(preparedReplySnapshot());$pdo->guard=false;$old='';
    foreach(range(201,221) as $id){
        $pdo->prepare("INSERT INTO conversations SELECT ?,customer_id,project_key,source_id,channel,entry_channel,attribution_region,attribution_campaign,status,lead_stage_key,manager_id,started_at,last_message_at,closed_at,external_chat_id,is_test FROM conversations WHERE id=101")->execute([$id]);
        $pdo->prepare("INSERT INTO messages SELECT ?,?,direction,sender_type,text,created_at,channel,metadata_json,sender_id,external_message_id FROM messages WHERE id=2")->execute([$id*10,$id]);
        $snap=ManagerAiDraftContextService::snapshot($id,1);$queued=ManagerPreparedReplyService::enqueue([preparedReplyRow($snap,['conversation_id'=>$id])]);
        if($id===221)$old=$queued['job_ids'][0];
    }
    $pdo->guard=true;$pdo->mutate("UPDATE messages SET text='Новые существенные условия' WHERE conversation_id=221");$before=preparedReplySourceState($pdo);
    $first=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('valid prefix consumes only20 full validations in one scheduled pass',($first['reconciliation']['checked']??0)===20&&($first['reconciliation']['retired']??-1)===0);
    preparedReplyCheck('first bounded validation does not claim whole pending coverage', (ManagerPreparedReplyService::context($old)['error']??'')==='stale_context');
    $second=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('verification cursor reaches stale work behind20 current jobs beforeTTL', ($second['reconciliation']['checked']??0)===2&&($second['reconciliation']['retired']??0)===1&&($second['reconciliation']['renewed']??0)===1);
    $q=$pdo->prepare("SELECT job_id FROM manager_prepared_replies WHERE conversation_id=221 AND expires_at>? AND status='pending'");$q->execute([gmdate('Y-m-d H:i:s')]);$new=$q->fetchColumn();
    preparedReplyCheck('new full revision stays single readable work and old completion refused',is_string($new)&&$new!==$old&&(ManagerPreparedReplyService::context($new)['ok']??false)&&!(ManagerPreparedReplyService::context($old)['ok']??false));
    $third=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('verification wraps through valid clients without renewing them',($third['reconciliation']['checked']??0)===20&&($third['reconciliation']['retired']??-1)===0&&($third['reconciliation']['renewed']??-1)===0);
    preparedReplyCheck('rotating verification leaves every business table and readmarker unchanged', preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);

    $pdo=preparedReplyFixture();$job=preparedReplyQueue(preparedReplySnapshot());$pdo->mutate('DELETE FROM manager_projects WHERE manager_id=1');$before=preparedReplySourceState($pdo);
    $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
    $q=$pdo->prepare('SELECT expires_at FROM manager_prepared_replies WHERE job_id=?');$q->execute([$job]);
    preparedReplyCheck('revoked work releases capacity without enqueuing under another owner',strtotime($q->fetchColumn().' UTC')<=time()&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn()===1&&preparedReplySourceState($pdo)===$before);

    $pdo=preparedReplyFixture();$job=preparedReplyQueue(preparedReplySnapshot());$cache=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();$pdo->failSnapshotOnce=true;
    $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('snapshot uncertainty defers rather than expiring a current job',($pass['ok']??false)&&($pass['reconciliation']['deferred']??0)===1&&($pass['reconciliation']['retired']??-1)===0&&$cache===$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll());

    $pdo=preparedReplyFixture();$job=preparedReplyQueue(preparedReplySnapshot());$pdo->mutate("UPDATE messages SET text='Изменённые условия' WHERE id=2");
    $before=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();$pdo->beforeRetire=static function(PreparedReplyPdo $pdo):void{$pdo->mutate("UPDATE manager_prepared_replies SET status='ready',proposal_json='synthetic immutable completion'");};
    $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);$q=$pdo->prepare('SELECT * FROM manager_prepared_replies WHERE job_id=?');$q->execute([$job]);$saved=$q->fetch();
    preparedReplyCheck('concurrent ready completion is never retired or overwritten',($pass['reconciliation']['retired']??-1)===0&&$saved['status']==='ready'&&$saved['expires_at']===$before['expires_at']&&$saved['proposal_json']==='synthetic immutable completion');

    $pdo=preparedReplyFixture();$snap=preparedReplySnapshot();$job=preparedReplyQueue($snap);$hold=preparedReplyProposal(['should_draft'=>false,'draft'=>null,'next_action'=>'no_contact','reason'=>'Ответ не требуется.']);
    preparedReplyCheck('boundary no_contact completion is valid',ManagerPreparedReplyService::complete($job,$snap['revision'],$hold)['ok']);
    $cache=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();$pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('ready no_contact rows remain immutable and are not regenerated',($pass['reconciliation']['checked']??-1)===0&&$cache===$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll());
}

/** Current native snapshots may learn a NULL lookup hint, never rewrite a result. */
function preparedReplyLegacyInputCoverage(): void
{
    $fullReads=static fn(PreparedReplyPdo $pdo):array=>array_values(array_filter($pdo->executed,'preparedReplyHistoryRead'));
    $legacy=static function(array $changes=[]):array{
        $pdo=preparedReplyFixture();$snapshot=preparedReplySnapshot();$job=preparedReplyQueue($snapshot);
        if(!(ManagerPreparedReplyService::complete($job,$snapshot['revision'],preparedReplyProposal($changes))['ok']??false))throw new RuntimeException('FAIL legacy fixture completion');
        $pdo->mutate('UPDATE manager_prepared_replies SET customer_input_revision=NULL');
        return [$pdo,$snapshot,$job];
    };
    foreach([
        'draft'=>[],
        'no_contact'=>['should_draft'=>false,'draft'=>null,'next_action'=>'no_contact','reason'=>'Нового ответа не требуется.'],
        'human_check'=>['should_draft'=>false,'draft'=>null,'next_action'=>'check_offer','reason'=>'Менеджеру нужно проверить предложение.'],
    ] as $case=>$changes){
        [$pdo,$snapshot,$job]=$legacy($changes);$source=preparedReplySourceState($pdo);
        $before=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();$pdo->executed=[];
        $first=ManagerPreparedReplyService::collectAndEnqueue([1]);$reads=$fullReads($pdo);
        $after=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();
        $expected=$before;$expected['customer_input_revision']=ManagerPreparationEligibility::input($pdo,101);
        preparedReplyCheck('legacy '.$case.' learns only the exact auxiliary input hint after canonical validation',($first['ok']??false)&&$first['queue']['inserted']===0&&$first['queue']['existing']===1&&count($reads)>0&&$after===$expected);
        for($pass=0;$pass<2;$pass++){
            $pdo->executed=[];$again=ManagerPreparedReplyService::collectAndEnqueue([1]);$reads=$fullReads($pdo);
            preparedReplyCheck('legacy '.$case.' subsequent pass '.$pass.' performs no full hydration or replacement',($again['ok']??false)&&$again['exported_count']===0&&$again['queue']['inserted']===0&&$reads===[]&&$pdo->query('SELECT * FROM manager_prepared_replies')->fetch()===$after);
        }
        preparedReplyCheck('legacy '.$case.' leaves every business row and read marker untouched',preparedReplySourceState($pdo)===$source&&$pdo->sourceWriteAttempts===0&&!$pdo->inTransaction());
    }
    [$pdo,$snapshot,$job]=$legacy();
    $pdo->mutate("UPDATE manager_prepared_replies SET created_at='2020-01-01 00:00:00',prepared_at='2020-01-01 00:00:01',expires_at='2020-01-01 01:00:01'");
    $before=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();ManagerPreparedReplyService::collectAndEnqueue([1]);
    $after=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();$expected=$before;$expected['customer_input_revision']=ManagerPreparationEligibility::input($pdo,101);
    preparedReplyCheck('expired legacy completion may learn input without extending preview or changing original provenance',$after===$expected&&!(ManagerPreparedReplyService::prepared(101,1,$snapshot)['prepared']??false));
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Клик','2026-10-19 10:02:00','telegram','{\"type\":\"callback\"}','synthetic','synthetic')");
    $pdo->executed=[];$again=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('later callback cannot rehydrate or reopen an annotated legacy completion',$again['exported_count']===0&&$again['queue']['inserted']===0&&$fullReads($pdo)===[]);
    foreach([
        'text_edit'=>"UPDATE messages SET text='Другие даты и бюджет.' WHERE id=2",
        'media_edit'=>"UPDATE messages SET text='',metadata_json='{\"type\":\"message\",\"attachments\":[{\"type\":\"image\",\"id\":\"changed-fixture\"}]}' WHERE id=2",
        'new_input'=>"INSERT INTO messages VALUES(3,101,'inbound','customer','Новый запрос',".$pdo->quote(gmdate('Y-m-d H:i:s')).",'telegram',NULL,'synthetic','synthetic')",
    ] as $case=>$sql){
        [$pdo,$snapshot,$job]=$legacy();ManagerPreparedReplyService::collectAndEnqueue([1]);$pdo->mutate($sql);
        $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);$jobs=ManagerPreparedReplyService::pending(20)['jobs']??[];
        preparedReplyCheck($case.' is not suppressed by the learned legacy hint',($pass['ok']??false)&&$pass['queue']['inserted']===1&&count($jobs)===1&&$jobs[0]['job_id']!==$job);
    }
    foreach([
        'checksum_corruption'=>"UPDATE manager_prepared_replies SET proposal_sha256='".str_repeat('a',64)."'",
        'valid_hash_invalid_schema'=>"UPDATE manager_prepared_replies SET proposal_json='{}',proposal_sha256='".hash('sha256','{}')."'",
        'different_context'=>"UPDATE manager_prepared_replies SET context_revision='".str_repeat('a',64)."'",
        'different_instruction'=>"UPDATE manager_prepared_replies SET instruction_revision='".str_repeat('b',64)."'",
        'different_latest'=>"UPDATE manager_prepared_replies SET latest_message_id=1",
        'missing_completion_time'=>"UPDATE manager_prepared_replies SET prepared_at=NULL",
        'completion_before_creation'=>"UPDATE manager_prepared_replies SET prepared_at='2000-01-01 00:00:00'",
        'inconsistent_preview_expiry'=>"UPDATE manager_prepared_replies SET expires_at='2020-01-01 00:00:00'",
    ] as $case=>$sql){
        [$pdo,$snapshot,$job]=$legacy();$pdo->mutate($sql);ManagerPreparedReplyService::collectAndEnqueue([1]);
        $q=$pdo->prepare('SELECT customer_input_revision FROM manager_prepared_replies WHERE job_id=?');$q->execute([$job]);
        preparedReplyCheck($case.' cannot manufacture a legacy handled-input hint',$q->fetchColumn()===null);
    }
    foreach([
        'source_edit'=>"UPDATE messages SET text='Поменялись условия во время проверки.' WHERE id=2",
        'owner_change'=>'UPDATE conversations SET manager_id=2',
        'project_change'=>"UPDATE conversations SET project_key='other'",
    ] as $case=>$sql){
        [$pdo,$snapshot,$job]=$legacy();
        $pdo->beforeLegacyBindingRead=static function(PreparedReplyPdo $pdo)use($sql):void{$pdo->mutate($sql);};
        ManagerPreparedReplyService::collectAndEnqueue([1]);
        $q=$pdo->prepare('SELECT customer_input_revision FROM manager_prepared_replies WHERE job_id=?');$q->execute([$job]);
        preparedReplyCheck($case.' before legacy learning leaves the old hint unknown',$q->fetchColumn()===null&&$pdo->beforeLegacyBindingRead===null);
    }
    foreach([
        'concurrent_proposal'=>"UPDATE manager_prepared_replies SET proposal_json='{}',proposal_sha256='".hash('sha256','{}')."'",
        'concurrent_expiry'=>"UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00'",
        'concurrent_hint'=>"UPDATE manager_prepared_replies SET customer_input_revision='".str_repeat('c',64)."'",
        'concurrent_created_at'=>"UPDATE manager_prepared_replies SET created_at='2000-01-01 00:00:00'",
        'concurrent_prepared_at'=>"UPDATE manager_prepared_replies SET prepared_at='2000-01-01 00:00:00'",
        'concurrent_row_owner'=>'UPDATE manager_prepared_replies SET manager_id=2',
    ] as $case=>$sql){
        [$pdo,$snapshot,$job]=$legacy();$expected=null;
        $pdo->beforeInputAnnotation=static function(PreparedReplyPdo $pdo)use($sql,&$expected):void{$pdo->mutate($sql);$expected=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();};
        ManagerPreparedReplyService::collectAndEnqueue([1]);
        preparedReplyCheck($case.' rejects a stale auxiliary compare-and-set',$expected!==null&&$pdo->beforeInputAnnotation===null&&$pdo->query('SELECT * FROM manager_prepared_replies')->fetch()===$expected);
    }
    [$pdo,$snapshot,$job]=$legacy();
    $pdo->beforeInputAnnotation=static function(PreparedReplyPdo $pdo):void{$pdo->mutate("UPDATE messages SET text='Изменение после последней проверки.' WHERE id=2");};
    ManagerPreparedReplyService::collectAndEnqueue([1]);$pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
    preparedReplyCheck('late source edit never matches an obsolete annotation and still opens fresh work',($pass['ok']??false)&&$pass['queue']['inserted']===1&&count(ManagerPreparedReplyService::pending(20)['jobs']??[])===1);
}

/** Opened contexts keep their separate authorization/renewal and no model path. */
function preparedReplyOpenRequests(): void
{
    $check=static fn(string $name,bool $ok)=>preparedReplyCheck('opened chat '.$name,$ok);
    $latest=static function(PreparedReplyPdo $pdo,int $viewer=1):array {
        $q=$pdo->prepare("SELECT * FROM manager_prepared_replies WHERE purpose='open_chat' AND requested_by_manager_id=? ORDER BY created_at DESC,job_id DESC LIMIT 1");$q->execute([$viewer]);$row=$q->fetch();if(!$row)throw new RuntimeException('FAIL opened chat missing queued job');return $row;
    };
    $pdo=preparedReplyFixture();$before=preparedReplySourceState($pdo);$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);
    $requested=ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$row=$latest($pdo);$job=$row['job_id'];
    $check('ordinary reply owner queues one private request without source writes',!empty($requested['ok'])&&$requested['preparation_state']==='pending'&&$row['purpose']==='open_chat'&&(int)$row['requested_by_manager_id']===1&&$row['viewer_access_revision']===null&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
    $writes=$pdo->cacheWrites;
    $check('manual AI recognizes current private work without writing or exposing it to a different viewer',
        ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap)
        &&!ManagerPreparedReplyService::hasPendingForViewer(101,2,$snap)
        &&!ManagerPreparedReplyService::hasPendingForViewer(101,1,array_replace($snap,['revision'=>str_repeat('f',64)]))
        &&$pdo->cacheWrites===$writes);
    $again=ManagerPreparedReplyService::requestOnOpen(101,1,$snap);
    $check('reopening an unchanged pending context does not duplicate or rewrite work',$again['preparation_state']==='pending'&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn()===1&&$pdo->cacheWrites===$writes);
    $pdo->executed=[];$pending=ManagerPreparedReplyService::pending(20);
    $history=array_filter($pdo->executed,'preparedReplyHistoryRead');
    $check('pending request inventory is bounded metadata with canonical source visibility',count($pending['jobs'])===1&&$pending['jobs'][0]['job_id']===$job&&$history===[]&&!str_contains(json_encode($pending,JSON_THROW_ON_ERROR),'PRIVATE'));
    $context=ManagerPreparedReplyService::context($job);
    $check('waiting job can be taken by an explicit click',
        !ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap,true)&&ManagerPreparedReplyService::tryGeneration(101));
    try {
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'){
            $check('the worker cannot receive context during foreground generation',
                (ManagerPreparedReplyService::claimWorkerContext($context)['error']??null)==='job_unavailable'
                &&!ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap,true));
        }else{
            $other=new PDO(getenv('PREPARED_REPLY_MYSQL_DSN'),getenv('PREPARED_REPLY_MYSQL_USER')?:null,getenv('PREPARED_REPLY_MYSQL_PASS')?:null,
                [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $connection=new ReflectionProperty(ConversationDb::class,'pdo');
            $connection->setValue(null,$other);
            try{
                $check('a second MySQL connection cannot issue work for the held dialogue',
                    (ManagerPreparedReplyService::claimWorkerContext($context)['error']??null)==='job_unavailable');
            }finally{$connection->setValue(null,$pdo);}
        }
    } finally {ManagerPreparedReplyService::releaseGeneration(101);}
    $check('released context prevents an overlapping manual provider call',
        !empty(ManagerPreparedReplyService::claimWorkerContext($context)['ok'])
        &&ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap,true));
    $check('worker receives opened-chat scope and canonical instructions',!empty($context['ok'])&&$context['preparation_scope']==='opened_chat'&&$context['instructions']===ManagerAiDraftService::instructions($context['context'])&&$context['revision']===$snap['revision']);
    $check('worker completion validates the exact source revision',!empty(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok']));
    $check('completed open work no longer reports pending',!ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap));
    $prepared=ManagerPreparedReplyService::prepared(101,1,$snap);$writes=$pdo->cacheWrites;
    $check('fresh completed request is displayed and never automatically regenerated',!empty($prepared['prepared'])&&$prepared['job_id']===$job&&$prepared['proposal']===preparedReplyProposal()&&ManagerPreparedReplyService::requestOnOpen(101,1,$snap)['preparation_state']==='ready'&&$pdo->cacheWrites===$writes&&preparedReplySourceState($pdo)===$before);
    // A malformed newer candidate may not conceal an older exact, useful result.
    $columns='conversation_id,manager_id,project_key,context_revision,instruction_revision,latest_message_id,status,created_at,prepared_at,expires_at,customer_input_revision,purpose,requested_by_manager_id,viewer_access_revision';
    $bad=str_repeat('f',64);$invalid='invalid JSON';$hash=hash('sha256',$invalid);
    $pdo->mutate("INSERT INTO manager_prepared_replies (job_id,proposal_json,proposal_sha256,$columns) SELECT '$bad','$invalid','$hash',$columns FROM manager_prepared_replies WHERE job_id='$job'");
    $check('malformed newer private cache cannot mask a valid current result',ManagerPreparedReplyService::prepared(101,1,$snap)['job_id']===$job);
    $pdo->mutate("DELETE FROM manager_prepared_replies WHERE job_id='$bad'; UPDATE manager_prepared_replies SET created_at='2020-01-01 00:00:00',prepared_at='2020-01-01 00:00:01',expires_at='2020-01-01 01:00:01'");
    $old=$pdo->query('SELECT * FROM manager_prepared_replies')->fetch();$renew=ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$new=$latest($pdo);
    $oldRead=$pdo->prepare('SELECT * FROM manager_prepared_replies WHERE job_id=?');$oldRead->execute([$job]);
    $check('opening after expiry creates a new immutable request not an archive rewrite',$renew['preparation_state']==='pending'&&$new['job_id']!==$job&&$oldRead->fetch()===$old);

    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);$background=preparedReplyQueue($snap);
    $result=ManagerPreparedReplyService::requestOnOpen(101,1,$snap);
    $check('current automatic pending work is reused instead of duplicate analysis',$result['preparation_state']==='pending'&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn()===1&&$pdo->query('SELECT purpose FROM manager_prepared_replies')->fetchColumn()==='background');
    $writes=$pdo->cacheWrites;
    $check('manual AI recognizes exact pending background work without changing the queue',
        ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap)&&$pdo->cacheWrites===$writes);
    $pdo->mutate("UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00' WHERE job_id='$background'");
    $check('expired background work cannot hold a manual request',!ManagerPreparedReplyService::hasPendingForViewer(101,1,$snap));
    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$row=$latest($pdo);$job=$row['job_id'];
    $pdo->beforeOpenBindingRead=static function()use($job,$snap):void {if(empty(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok']))throw new RuntimeException('FAIL concurrent opened completion');};
    $result=ManagerPreparedReplyService::requestOnOpen(101,1,$snap);
    $check('worker completion during an opening reuses the result without renewal',$result['preparation_state']==='ready'&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn()===1);
    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$job=$latest($pdo)['job_id'];
    $hold=preparedReplyProposal(['should_draft'=>false,'draft'=>null,'next_action'=>'no_contact','reason'=>'Ответ не требуется.']);ManagerPreparedReplyService::complete($job,$snap['revision'],$hold);$writes=$pdo->cacheWrites;
    $check('a no-contact decision stays terminal for the current open context',ManagerPreparedReplyService::requestOnOpen(101,1,$snap)['preparation_state']==='ready'&&ManagerPreparedReplyService::prepared(101,1,$snap)['proposal']['should_draft']===false&&$pdo->cacheWrites===$writes);

    // An old opener observes a newer request after its first source capture.
    // It must fail fresh validation before cancelling that newer immutable ID.
    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);$newJob=null;
    $pdo->beforeOpenBindingRead=static function(PreparedReplyPdo $pdo)use(&$newJob,$latest):void {
        $pdo->mutate("UPDATE messages SET text='Теперь рассматриваем Египет' WHERE id=2");
        $fresh=ManagerAiDraftContextService::viewerSnapshot(101,1);$result=ManagerPreparedReplyService::requestOnOpen(101,1,$fresh);
        if(empty($result['ok']))throw new RuntimeException('FAIL newer opened request');$newJob=$latest($pdo)['job_id'];
    };
    $oldRequest=ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$current=ManagerPreparedReplyService::pending(20);
    $check('slow old opener cannot cancel a newly observed current request',($oldRequest['error']??null)==='context_stale'&&$newJob!==null&&array_column($current['jobs'],'job_id')===[$newJob]&&!empty(ManagerPreparedReplyService::context($newJob)['ok']));

    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$open=$latest($pdo);$source=preparedReplySourceState($pdo);
    $batch=ManagerPreparedReplyService::collectAndEnqueue([1]);$read=$pdo->prepare('SELECT * FROM manager_prepared_replies WHERE job_id=?');$read->execute([$open['job_id']]);
    $check('background collection neither handles nor cancels private opening work',$batch['queue']['inserted']===1&&$read->fetch()===$open&&preparedReplySourceState($pdo)===$source);
    $pdo->mutate("UPDATE messages SET text='Изменён тот же исходный вопрос' WHERE id=2");$before=preparedReplySourceState($pdo);
    $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);$read->execute([$open['job_id']]);$expired=$read->fetch();
    $check('bounded verification retires a same-ID edited opening without renewing it',($pass['reconciliation']['retired']??0)>=1&&$expired['status']==='pending'&&$expired['expires_at']<=gmdate('Y-m-d H:i:s')&&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies WHERE purpose='open_chat'")->fetchColumn()===1&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);

    // More than one worker page may become obsolete after an owner-access
    // revision. A fresh later opening must not wait behind those rejected rows.
    $pdo=managerSupervisorFixture();$pdo->guard=false;
    for($i=0;$i<21;$i++){
        $cid=1001+$i;$mid=10000+$i;
        $pdo->prepare("INSERT INTO conversations (id,customer_id,project_key,source_id,channel,status,lead_stage_key,manager_id,started_at,is_test) VALUES (?,10,'anytour',11,'telegram','manager','new',1,'2020-01-01 00:00:00',0)")->execute([$cid]);
        $pdo->prepare("INSERT INTO messages (id,conversation_id,direction,sender_type,text,created_at,channel) VALUES (?,?,'inbound','customer','Синтетический открытый вопрос',?,'telegram')")->execute([$mid,$cid,gmdate('Y-m-d H:i:s',time()-60)]);
    }
    $pdo->guard=true;
    for($i=0;$i<20;$i++){ $cid=1001+$i;$snap=ManagerAiDraftContextService::viewerSnapshot($cid,2);if(empty(ManagerPreparedReplyService::requestOnOpen($cid,2,$snap)['ok']))throw new RuntimeException('FAIL opened stale metadata seed'); }
    $older=gmdate('Y-m-d H:i:s',time()-10);$olderExpiry=gmdate('Y-m-d H:i:s',time()-10+ManagerPreparedReplyService::TTL_SECONDS);
    $pdo->mutate("UPDATE manager_prepared_replies SET created_at='$older',expires_at='$olderExpiry'");
    $pdo->mutate("INSERT INTO conversation_sources VALUES(31,'New owner-visible source',1,99,'none',NULL,0,1,'telegram')");
    $fresh=ManagerAiDraftContextService::viewerSnapshot(1021,2);$result=ManagerPreparedReplyService::requestOnOpen(1021,2,$fresh);$pdo->executed=[];$inventory=ManagerPreparedReplyService::pending(20);
    $histories=array_filter($pdo->executed,'preparedReplyHistoryRead');
    $check('stale access rows beyond one page cannot hide a fresh opening',!empty($result['ok'])&&array_column($inventory['jobs'],'conversation_id')===[1021]&&$histories===[]);

    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$job=$latest($pdo)['job_id'];$pdo->failSnapshotOnce=true;
    $uncertain=ManagerPreparedReplyService::collectAndEnqueue([1]);$read=$pdo->prepare('SELECT expires_at FROM manager_prepared_replies WHERE job_id=?');$read->execute([$job]);
    $check('uncertain verification defers an opening rather than cancelling it',($uncertain['reconciliation']['deferred']??0)>=1&&$read->fetchColumn()>gmdate('Y-m-d H:i:s'));

    foreach(['telegram'=>1,'max'=>2] as $channel=>$cid){
        $pdo=preparedReplyFixture($channel);$pdo->mutate("UPDATE conversations SET id=$cid WHERE id=101; UPDATE messages SET conversation_id=$cid WHERE conversation_id=101; UPDATE manager_conversation_reads SET conversation_id=$cid WHERE conversation_id=101; UPDATE messages SET created_at='2020-01-01 00:00:00'");
        $before=preparedReplySourceState($pdo);$snap=ManagerAiDraftContextService::viewerSnapshot($cid,1);$result=ManagerPreparedReplyService::requestOnOpen($cid,1,$snap);$job=$latest($pdo)['job_id'];
        $check($channel.' internal and old chat is eligible only after an authorized opening',!empty($result['ok'])&&ManagerPreparedReplyService::collectAndEnqueue([1])['queue']['inserted']===0&&count(ManagerPreparedReplyService::pending(20)['jobs'])===1&&!empty(ManagerPreparedReplyService::context($job)['ok'])&&!empty(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok'])&&!empty(ManagerPreparedReplyService::prepared($cid,1,$snap)['prepared'])&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
    }

    foreach(['active','closed','inactive_owner','unassigned'] as $case){
        $pdo=managerSupervisorFixture();
        if($case==='closed')$pdo->mutate("UPDATE conversations SET status='closed'");
        if($case==='inactive_owner')$pdo->mutate('UPDATE managers SET is_active=0 WHERE id=1');
        if($case==='unassigned')$pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL");
        $before=preparedReplySourceState($pdo);$snap=ManagerAiDraftContextService::viewerSnapshot(101,2);$result=ManagerPreparedReplyService::requestOnOpen(101,2,$snap);$row=$latest($pdo,2);$job=$row['job_id'];
        $check('workspace owner requests '.$case.' foreign chat with current read scope',!empty($snap['owner_read'])&&!empty($result['ok'])&&(int)$row['requested_by_manager_id']===2&&$row['viewer_access_revision']===$snap['viewer_access_revision']&&count(ManagerPreparedReplyService::pending(20)['jobs'])===1&&!empty(ManagerPreparedReplyService::context($job)['ok']));
        $check('workspace owner reads '.$case.' foreign proposal without assignment or source writes',!empty(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok'])&&!empty(ManagerPreparedReplyService::prepared(101,$snap['owner_id'],$snap)['prepared'])&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
        $pdo->mutate('DELETE FROM manager_projects WHERE manager_id=2');
        $check('workspace owner project revocation hides '.$case.' private cache',empty(ManagerPreparedReplyService::prepared(101,$snap['owner_id'],$snap)['prepared'])&&!ManagerPreparedReplyService::requestOnOpen(101,2,$snap)['ok']);
    }

    $pdo=managerSupervisorFixture();ManagerSupervisorAccessService::set(2,4,1,[11],false,true,0);
    $viewer=ManagerAiDraftContextService::viewerSnapshot(101,4);$check('employee supervisor cannot start foreign automatic work',!empty($viewer['supervisor_read'])&&empty(ManagerPreparedReplyService::requestOnOpen(101,4,$viewer)['ok'])&&(int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn()===0);
    $pdo=managerSupervisorFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$job=$latest($pdo)['job_id'];$pdo->mutate('DELETE FROM manager_group_members WHERE manager_id=1');
    $check('source routing permission loss removes pending metadata and rejects completion',ManagerPreparedReplyService::pending(20)['jobs']===[]&&empty(ManagerPreparedReplyService::context($job)['ok'])&&empty(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok']));
    $pdo=preparedReplyFixture();$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);ManagerPreparedReplyService::requestOnOpen(101,1,$snap);$job=$latest($pdo)['job_id'];$pdo->mutate('UPDATE conversations SET manager_id=2');
    $check('reassignment invalidates pending context and result',ManagerPreparedReplyService::pending(20)['jobs']===[]&&empty(ManagerPreparedReplyService::context($job)['ok'])&&empty(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok']));
    $pdo=preparedReplyFixture();$pdo->mutate('DELETE FROM messages');$snap=ManagerAiDraftContextService::viewerSnapshot(101,1);$writes=$pdo->cacheWrites;
    $check('an empty transcript cannot create an unusable latest-zero job',empty(ManagerPreparedReplyService::requestOnOpen(101,1,$snap)['ok'])&&$pdo->cacheWrites===$writes);
}

function preparedReplyRun(): void
{
    global $preparedReplyPassed;
    $startedWith = $preparedReplyPassed;
    require_once __DIR__.'/support/preparation-controls-cases.php';
    preparationControlsCases();
    preparedReplyDisabledCollector();
    if(getenv('PREPARATION_CONTROLS_ONLY')==='1'){echo 'PREPARATION CONTROLS PASS '.($preparedReplyPassed-$startedWith)."\n";return;}
    preparedReplyAutomaticFreshness();
    preparedReplyManager3Read();
    preparedReplyManager3Inbox();
    preparedReplySolAutomatic();
    preparedReplyLateClarifications();
    preparedReplyWaitingRefresh();
    preparedReplyTransferRetries();
    preparedReplyContinuation();
    preparedReplyLatePending();
    preparedReplyScreenBinding();
    preparedReplyPreviewBinding();
    preparedReplyOwnerPoll();
    preparedReplyPollPolicy();
    preparedReplyPendingRead();
    preparedReplyOfferClaims();
    preparedReplyGhostAudit();
    require_once __DIR__.'/support/manager-supervision-regression.php';
    managerSupervisorRegression();
    preparedReplyOpenRequests();
    require_once __DIR__.'/support/manager-ai-inbox-status-regression.php';
    managerAiInboxStatusRegression();
    preparedReplyReferenceRecovery();
    preparedReplyReconciliationBoundaries();
    preparedReplyLegacyInputCoverage();

    foreach (['telegram'=>1,'max'=>2] as $channel=>$internalId) {
        foreach (['pending','ready'] as $state) {
            $pdo=preparedReplyFixture($channel);$snapshot=preparedReplySnapshot();$job=preparedReplyQueue($snapshot);
            $proposal=preparedReplyProposal();
            if ($state==='ready') ManagerPreparedReplyService::complete($job,$snapshot['revision'],$proposal);
            // A previously issued row remains present, but its now-internal
            // identity is rechecked independently of the frozen revision.
            $pdo->mutate("UPDATE conversations SET id=$internalId WHERE id=101; UPDATE messages SET conversation_id=$internalId WHERE conversation_id=101; UPDATE manager_conversation_reads SET conversation_id=$internalId WHERE conversation_id=101; UPDATE manager_prepared_replies SET conversation_id=$internalId WHERE job_id='$job'");
            $ownerSnapshot=ManagerAiDraftContextService::snapshot($internalId,1);
            $ownerRevision=$ownerSnapshot['revision'];
            $pdo->mutate("UPDATE manager_prepared_replies SET context_revision='$ownerRevision' WHERE job_id='$job'");
            $before=preparedReplySourceState($pdo);$writes=$pdo->cacheWrites;
            $queued=ManagerPreparedReplyService::enqueue([array_replace(preparedReplyRow($ownerSnapshot),['conversation_id'=>$internalId])]);
            preparedReplyCheck($channel.' internal owner '.$state.' cache is excluded without disabling manual context or hiding the dialogue',
                ($ownerSnapshot['ok']??false) && $queued['skipped']===1 && $queued['job_ids']===[]
                && ManagerPreparedReplyService::pending(20)['jobs']===[]
                && !ManagerPreparedReplyService::context($job)['ok']
                && !ManagerPreparedReplyService::complete($job,$ownerRevision,$proposal)['ok']
                && !ManagerPreparedReplyService::prepared($internalId,1,$ownerSnapshot)['prepared']
                && $pdo->cacheWrites===$writes && $pdo->sourceWriteAttempts===0 && preparedReplySourceState($pdo)===$before);
        }
    }

    foreach (['website','telegram','max'] as $channel) {
        $pdo=preparedReplyFixture($channel);$sourceBefore=preparedReplySourceState($pdo);
        $snapshot=preparedReplySnapshot();$job=preparedReplyQueue($snapshot);
        $context=ManagerPreparedReplyService::context($job);
        preparedReplyCheck($channel.' text-only worker context survives the photo capability',
            ($context['ok']??false)&&($context['image_inputs']??null)===[]&&$context['context']['messages']===ManagerAiDraftService::prepareInput($snapshot['context'],$snapshot['company_knowledge'],null,$snapshot['reference_context'])['context']['messages']
            &&$pdo->sourceWriteAttempts===0&&preparedReplySourceState($pdo)===$sourceBefore);
        $calls=0;
        $reply=ManagerAiDraftService::generate($snapshot['context'],static function($instructions,$payload,$images)use(&$calls):array {
            ++$calls;if($images!==[])throw new RuntimeException('unexpected image');return preparedReplyProposal();
        },$snapshot['company_knowledge'],null,$snapshot['reference_context'],
            static fn(array $normalized):?array=>$snapshot['photo_context']->read($normalized));
        preparedReplyCheck($channel.' text-only manual generation still invokes its provider once',
            ($reply['ok']??false)&&$calls===1&&$pdo->sourceWriteAttempts===0&&preparedReplySourceState($pdo)===$sourceBefore);
    }
    $pdo = preparedReplyFixture();
    $sourceBefore = preparedReplySourceState($pdo);
    $snapshot = preparedReplySnapshot();
    preparedReplyCheck('canonical fixture is an active assigned reply snapshot', ($snapshot['ok'] ?? false) === true && $snapshot['latest_message_id'] === 2);
    $job = preparedReplyQueue($snapshot);
    preparedReplyCheck('queue returns a bounded opaque identity', preg_match('/\A[a-f0-9]{64}\z/D', $job) === 1);
    $duplicate = ManagerPreparedReplyService::enqueue([preparedReplyRow($snapshot)]);
    preparedReplyCheck('unchanged context is deterministically deduplicated', ($duplicate['ok'] ?? false) === true && ($duplicate['inserted'] ?? -1) === 0 && ($duplicate['existing'] ?? 0) === 1 && ($duplicate['job_ids'] ?? []) === [$job] && (int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn() === 1);
    $pending = ManagerPreparedReplyService::pending(20);
    preparedReplyCheck('pending exposes only job metadata', ($pending['ok'] ?? false) === true && count($pending['jobs'] ?? []) === 1 && $pending['jobs'][0]['job_id'] === $job && !str_contains(json_encode($pending, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'Подберите') && !str_contains(json_encode($pending, JSON_THROW_ON_ERROR), 'PRIVATE') && !array_key_exists('context', $pending['jobs'][0]) && !array_key_exists('proposal', $pending['jobs'][0]));
    $context = ManagerPreparedReplyService::context($job);
    $expectedContext = ManagerAiDraftService::prepareInput($snapshot['context'], $snapshot['company_knowledge'], null, $snapshot['reference_context'])['context'];
    preparedReplyCheck('job context comes from current canonical input, source references and approved knowledge', ($context['ok'] ?? false) === true && $context['context'] === $expectedContext && $context['revision'] === $snapshot['revision'] && $context['instructions'] === ManagerAiDraftService::instructions() && $context['company_knowledge']['facts'] === $snapshot['company_knowledge']->facts() && $context['company_knowledge']['revision'] === $snapshot['company_knowledge']->revision() && preg_match('/\A[a-f0-9]{64}\z/D', $context['instruction_revision']) === 1);
    preparedReplyCheck('external identifiers and selection capabilities are excluded from job context', !str_contains(json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 'PRIVATE') && !isset($context['selection_sources']));
    $beforeInvalid = $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    foreach ([['evidence_message_ids'=>[999]],['unexpected'=>'value'],['draft'=>''],['history_incomplete'=>true]] as $changes) {
        $invalid = ManagerPreparedReplyService::complete($job, $snapshot['revision'], preparedReplyProposal($changes));
        preparedReplyCheck('ungrounded or malformed completion cannot be stored', ($invalid['ok'] ?? false) === false && $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $beforeInvalid);
    }
    preparedReplyCheck('wrong expected revision cannot complete a job', (ManagerPreparedReplyService::complete($job, str_repeat('0', 64), preparedReplyProposal())['ok'] ?? false) === false && $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $beforeInvalid);
    $proposal = preparedReplyProposal();
    $completed = ManagerPreparedReplyService::complete($job, $snapshot['revision'], $proposal);
    preparedReplyCheck('valid local completion becomes ready with a one-hour lifetime', ($completed['ok'] ?? false) === true && ($completed['idempotent'] ?? true) === false && strtotime($completed['expires_at']) - strtotime($completed['prepared_at']) === 3600);
    $readyRows = $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    preparedReplyCheck('stored result contains only validated proposal and provenance', $readyRows[0]['status'] === 'ready' && json_decode($readyRows[0]['proposal_json'], true, 16, JSON_THROW_ON_ERROR) === $proposal && hash('sha256', $readyRows[0]['proposal_json']) === $readyRows[0]['proposal_sha256'] && !str_contains($readyRows[0]['proposal_json'], 'PRIVATE') && !str_contains($readyRows[0]['proposal_json'], 'Подберите тур'));
    $again = ManagerPreparedReplyService::complete($job, $snapshot['revision'], $proposal);
    preparedReplyCheck('identical retry is idempotent and does not extend freshness', ($again['ok'] ?? false) === true && ($again['idempotent'] ?? false) === true && $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $readyRows);
    $conflict = ManagerPreparedReplyService::complete($job, $snapshot['revision'], preparedReplyProposal(['draft'=>'Другой текст ответа.']));
    preparedReplyCheck('conflicting retry does not replace a ready reply', ($conflict['ok'] ?? false) === false && $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $readyRows);
    $writes = $pdo->cacheWrites;
    $ready = ManagerPreparedReplyService::prepared(101, 1, $snapshot);
    preparedReplyCheck('fresh owner can retrieve exact prepared reply and cutoff', ($ready['ok'] ?? false) === true && ($ready['prepared'] ?? false) === true && $ready['proposal'] === $proposal && $ready['revision'] === $snapshot['revision'] && $ready['latest_message_id'] === 2 && $ready['job_id'] === $job && $ready['preparation_source'] === 'chatgpt_assistant');
    preparedReplyCheck('read retrieval changes no cache or conversation state', $pdo->cacheWrites === $writes && preparedReplySourceState($pdo) === $sourceBefore && $pdo->sourceWriteAttempts === 0 && !$pdo->inTransaction());
    preparedReplyCheck('admin visibility cannot read another manager prepared reply', (ManagerPreparedReplyService::prepared(101, 2, $snapshot)['prepared'] ?? false) === false && (ManagerPreparedReplyService::prepared(101, 3, $snapshot)['prepared'] ?? false) === false);
    preparedReplyCheck('completed jobs are absent from pending work', (ManagerPreparedReplyService::pending(20)['jobs'] ?? null) === []);

    foreach (['edit','metadata_edit','new_customer','manager_reply','reassignment','source_revoke','project_revoke','project_inactive','inactive_manager','status_closed','max_suspended','test_conversation'] as $change) {
      foreach (['pending','ready'] as $stage) {
        $pdo = preparedReplyFixture($change === 'max_suspended' ? 'max' : 'telegram');
        if ($change === 'source_revoke') $pdo->mutate("INSERT INTO conversation_sources VALUES(10,'Restricted',1,20,'none',0,0); UPDATE conversations SET source_id=10; INSERT INTO manager_group_members VALUES(1,20)");
        $original = preparedReplySnapshot();
        $job = preparedReplyQueue($original);
        $proposal = preparedReplyProposal();
        if ($stage === 'ready') preparedReplyCheck($change.' fixture accepts original completion', (ManagerPreparedReplyService::complete($job, $original['revision'], $proposal)['ok'] ?? false) === true);
        else preparedReplyCheck($change.' pending fixture exposes current context', (ManagerPreparedReplyService::context($job)['ok'] ?? false) === true);
        $sql = match ($change) {
            'edit'=>"UPDATE messages SET text='Исправленный запрос: нужен только отель.' WHERE id=2",
            'metadata_edit'=>"UPDATE messages SET metadata_json='{\"edited_at\":\"2026-10-19 10:02:00\"}' WHERE id=2",
            'new_customer'=>"INSERT INTO messages VALUES(3,101,'inbound','customer','Теперь бюджет 150000.','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')",
            'manager_reply'=>"INSERT INTO messages VALUES(3,101,'outbound','manager','Уточните даты.','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')",
            'reassignment'=>'UPDATE conversations SET manager_id=2',
            'source_revoke'=>'DELETE FROM manager_group_members',
            'project_revoke'=>'DELETE FROM manager_projects WHERE manager_id=1',
            'project_inactive'=>'UPDATE projects SET is_active=0 WHERE id=1',
            'inactive_manager'=>'UPDATE managers SET is_active=0 WHERE id=1',
            'status_closed'=>"UPDATE conversations SET status='closed'",
            'max_suspended'=>"INSERT INTO conversation_events VALUES(1,101,'manager_message_failed','manager','{\"category\":\"suspended\"}','".gmdate('Y-m-d H:i:s')."')",
            'test_conversation'=>'UPDATE conversations SET is_test=1',
        };
        $pdo->mutate($sql);
        $sourceAfter = preparedReplySourceState($pdo);
        $cacheBefore = $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
        $writes = $pdo->cacheWrites;
        preparedReplyCheck($change.' invalidates '.$stage.' context and completion even without client refresh', (ManagerPreparedReplyService::context($job)['ok'] ?? false) === false && (ManagerPreparedReplyService::complete($job, $original['revision'], $proposal)['ok'] ?? false) === false);
        $stale = ManagerPreparedReplyService::prepared(101, 1, $original);
        $current = preparedReplySnapshot();
        $fresh = ManagerPreparedReplyService::prepared(101, 1, $current);
        preparedReplyCheck($change.' prevents '.$stage.' stale cache retrieval with old or current snapshot', ($stale['prepared'] ?? false) === false && ($fresh['prepared'] ?? false) === false);
        preparedReplyCheck($change.' '.$stage.' refusal does not mutate source or cache', $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $cacheBefore && preparedReplySourceState($pdo) === $sourceAfter && $pdo->sourceWriteAttempts === 0 && $pdo->cacheWrites === $writes && !$pdo->inTransaction());
      }
    }

    $pdo = preparedReplyFixture();
    $original = preparedReplySnapshot();
    $oldJob = preparedReplyQueue($original);
    $pdo->mutate("UPDATE messages SET text='Подберите тур в Египет на двоих, бюджет 180000 рублей.' WHERE id=2");
    $updated = preparedReplySnapshot();
    $sourceAfter = preparedReplySourceState($pdo);
    $newJob = preparedReplyQueue($updated);
    $oldRow = $pdo->prepare('SELECT expires_at FROM manager_prepared_replies WHERE job_id=?');
    $oldRow->execute([$oldJob]);
    preparedReplyCheck('a new canonical revision retires superseded pending work', $oldJob !== $newJob && strtotime($oldRow->fetchColumn()) <= time() && array_column(ManagerPreparedReplyService::pending(20)['jobs'] ?? [], 'job_id') === [$newJob]);
        preparedReplyCheck('retired work cannot be read or completed while the new revision is available', (ManagerPreparedReplyService::context($oldJob)['ok'] ?? false) === false && (ManagerPreparedReplyService::complete($oldJob, $original['revision'], preparedReplyProposal())['ok'] ?? false) === false && (ManagerPreparedReplyService::context($newJob)['context'] ?? null) === ManagerAiDraftService::prepareInput($updated['context'], $updated['company_knowledge'], null, $updated['reference_context'])['context'] && preparedReplySourceState($pdo) === $sourceAfter && $pdo->sourceWriteAttempts === 0);

    $pdo = preparedReplyFixture();
    $snapshot = preparedReplySnapshot();
    $job = preparedReplyQueue($snapshot);
    $pdo->mutate("UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00'");
    $writes = $pdo->cacheWrites;
    preparedReplyCheck('expired pending jobs cannot be analyzed or completed', (ManagerPreparedReplyService::pending(20)['jobs'] ?? null) === [] && (ManagerPreparedReplyService::context($job)['ok'] ?? false) === false && (ManagerPreparedReplyService::complete($job, $snapshot['revision'], preparedReplyProposal())['ok'] ?? false) === false && $pdo->cacheWrites === $writes);
    $pdo = preparedReplyFixture();
    $snapshot = preparedReplySnapshot();
    $job = preparedReplyQueue($snapshot);
    ManagerPreparedReplyService::complete($job, $snapshot['revision'], preparedReplyProposal());
    $pdo->mutate("UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00'");
    $writes = $pdo->cacheWrites;
    preparedReplyCheck('expired ready reply is unavailable and reads do not refresh its TTL', (ManagerPreparedReplyService::prepared(101, 1, $snapshot)['prepared'] ?? false) === false && $pdo->cacheWrites === $writes);
    $requeued = ManagerPreparedReplyService::enqueue([preparedReplyRow($snapshot)]);
    preparedReplyCheck('unchanged expired context does not silently schedule regeneration', ($requeued['ok'] ?? false) === true && ($requeued['inserted'] ?? -1) === 0 && (ManagerPreparedReplyService::pending(20)['jobs'] ?? null) === []);

    // A structurally valid summary from the previous instruction contract must
    // disappear without rewriting the stored proposal, TTL, source or job.
    $pdo=preparedReplyFixture();$snapshot=preparedReplySnapshot();$job=preparedReplyQueue($snapshot);
    $oldSummary=preparedReplyProposal(['draft'=>'Нужно пересчитать старую стоимость на новый срок.','next_action'=>'check_offer']);
    ManagerPreparedReplyService::complete($job,$snapshot['revision'],$oldSummary);
    $pdo->mutate("UPDATE manager_prepared_replies SET instruction_revision='dc204b4e9220171e873f702ac28541e10d18dc02c089ea17898ec386bc27a56d'");
    $stored=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();$writes=$pdo->cacheWrites;
    preparedReplyCheck('previous-contract summary is not ready under the new instructions',
        empty(ManagerPreparedReplyService::prepared(101,1,$snapshot)['prepared'])
        &&$stored===$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()&&$writes===$pdo->cacheWrites);

    foreach (['hash_mismatch','broken_json','ungrounded_evidence','instruction_changed','future_prepared','invalid_ttl'] as $corruption) {
        $pdo = preparedReplyFixture();
        $snapshot = preparedReplySnapshot();
        $job = preparedReplyQueue($snapshot);
        ManagerPreparedReplyService::complete($job, $snapshot['revision'], preparedReplyProposal());
        $pdo->guard = false;
        if (in_array($corruption, ['hash_mismatch','broken_json','ungrounded_evidence'], true)) {
            $json = match ($corruption) {
                'hash_mismatch'=>json_encode(preparedReplyProposal(['draft'=>'Изменённый сохранённый текст.']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'broken_json'=>'{broken',
                'ungrounded_evidence'=>json_encode(preparedReplyProposal(['evidence_message_ids'=>[999]]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            };
            $q = $pdo->prepare('UPDATE manager_prepared_replies SET proposal_json=?,proposal_sha256=?');
            $q->execute([$json, $corruption === 'hash_mismatch' ? str_repeat('0',64) : hash('sha256', $json)]);
        } elseif ($corruption === 'instruction_changed') {
            $pdo->exec("UPDATE manager_prepared_replies SET instruction_revision='".str_repeat('0',64)."'");
        } elseif ($corruption === 'future_prepared') {
            $q = $pdo->prepare('UPDATE manager_prepared_replies SET prepared_at=?,expires_at=?');
            $q->execute([gmdate('Y-m-d H:i:s', time()+300),gmdate('Y-m-d H:i:s', time()+3900)]);
        } else {
            $pdo->prepare('UPDATE manager_prepared_replies SET expires_at=?')->execute([gmdate('Y-m-d H:i:s', time()+7200)]);
        }
        $pdo->guard = true;
        $writes = $pdo->cacheWrites;
        preparedReplyCheck($corruption.' is not exposed or repaired by cache retrieval', (ManagerPreparedReplyService::prepared(101, 1, $snapshot)['prepared'] ?? false) === false && $pdo->cacheWrites === $writes && $pdo->sourceWriteAttempts === 0);
    }

    $pdo = preparedReplyFixture();
    $snapshot = preparedReplySnapshot();
    foreach ([['manager_id'=>2],['project_key'=>'other'],['context_revision'=>str_repeat('f',64)],['latest_message_id'=>999],['conversation_id'=>0],['manager_id'=>0],['context_revision'=>'bad']] as $changes) {
        $result = ManagerPreparedReplyService::enqueue([preparedReplyRow($snapshot, $changes)]);
        preparedReplyCheck('untrusted queue metadata cannot create unauthorized work', ($result['ok'] ?? false) === false || ($result['inserted'] ?? 0) === 0);
    }
    preparedReplyCheck('invalid queue rows leave storage and read markers untouched', (int)$pdo->query('SELECT COUNT(*) FROM manager_prepared_replies')->fetchColumn() === 0 && (int)$pdo->query('SELECT last_read_message_id FROM manager_conversation_reads')->fetchColumn() === 1 && $pdo->sourceWriteAttempts === 0);
    $writes = $pdo->cacheWrites;
    preparedReplyCheck('oversized or associative batches and invalid pending limits are refused', (ManagerPreparedReplyService::enqueue(array_fill(0,21,preparedReplyRow($snapshot)))['ok'] ?? false) === false && (ManagerPreparedReplyService::enqueue(['unexpected'=>preparedReplyRow($snapshot)])['ok'] ?? false) === false && (ManagerPreparedReplyService::pending(0)['ok'] ?? false) === false && (ManagerPreparedReplyService::pending(21)['ok'] ?? false) === false && $pdo->cacheWrites === $writes);
    foreach (['', 'not-a-job', str_repeat('0',64)] as $invalidJob) {
        preparedReplyCheck('unknown or malformed job cannot expose context or accept completion', (ManagerPreparedReplyService::context($invalidJob)['ok'] ?? false) === false && (ManagerPreparedReplyService::complete($invalidJob, $snapshot['revision'], preparedReplyProposal())['ok'] ?? false) === false);
    }
    $job = preparedReplyQueue($snapshot);
    $hold = preparedReplyProposal(['should_draft'=>false,'draft'=>null,'next_action'=>'check_offer','reason'=>'До ответа нужно проверить условия предложения.','checks'=>['Проверить актуальные условия предложения.']]);
    preparedReplyCheck('a human-check decision is retained without inventing customer text', (ManagerPreparedReplyService::complete($job, $snapshot['revision'], $hold)['ok'] ?? false) === true && (ManagerPreparedReplyService::prepared(101, 1, $snapshot)['proposal'] ?? null) === $hold);
    ProjectConfig::resetForTests(['id'=>'other', 'brand'=>['name'=>'Other project']]);
    $writes = $pdo->cacheWrites;
    preparedReplyCheck('a different runtime project cannot enumerate or complete another project work', (ManagerPreparedReplyService::pending(20)['jobs'] ?? null) === [] && (ManagerPreparedReplyService::context($job)['ok'] ?? false) === false && (ManagerPreparedReplyService::complete($job, $snapshot['revision'], $hold)['ok'] ?? false) === false && (ManagerPreparedReplyService::prepared(101, 1, $snapshot)['prepared'] ?? false) === false && $pdo->cacheWrites === $writes);
    preparedReplyCheck('all cache operations finish without source writes or transaction leakage', $pdo->sourceWriteAttempts === 0 && !$pdo->inTransaction());
    preparedReplyHotelRun();
    preparedReplySelectionRun();
    preparedReplyWaitingRun();
    preparedReplyCoverage();
    require_once __DIR__.'/support/prepared-input-cases.php';preparedInputCases();preparedInputMcpCases();preparedInputNativeRace();
    echo 'Manager prepared replies'.(PreparedReplyPdo::$mysqlFixture ? ' (MySQL)' : '').': '.($preparedReplyPassed - $startedWith)." checks passed\n";
}

/** Exercise the real recording clock when a local DATETIME is ahead of UTC. */
function preparedReplyShiftInboundClock(PreparedReplyPdo $pdo,int $ageSeconds=5): void
{
    $recorded=time()-$ageSeconds;
    $metadata=json_encode(ConversationRecordClock::stamp(['type'=>'message'],$recorded),JSON_THROW_ON_ERROR);
    $pdo->guard=false;
    try {
        $pdo->prepare('UPDATE messages SET created_at=?,metadata_json=? WHERE id=2')
            ->execute([gmdate('Y-m-d H:i:s',$recorded+3*3600),$metadata]);
    } finally {
        $pdo->guard=true;
    }
}

function preparedReplyPortraitSchema(PreparedReplyPdo $pdo): void
{
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN customer_channel_id INTEGER;
        CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT)");
}

function preparedReplyManager3Inbox(): void
{
    require_once dirname(__DIR__).'/services/Manager3InboxSnapshot.php';
    $pdo=preparedReplyFixture();
    preparedReplyPortraitSchema($pdo);
    $viewer=static fn():int=>2;
    $read=static fn()=>Manager3InboxSnapshot::read($viewer);
    $start=count($pdo->executed);
    $single=$read();
    $cost=count($pdo->executed)-$start;
    preparedReplyCheck('M3 list uses working name and current message only',
        ($single['conversations'][0]??null)===['id'=>101,'project_key'=>'anytour','channel'=>'telegram',
            'display_name'=>'PRIVATE working label','last_preview_text'=>'Подберите тур в Турцию на двоих, бюджет 200000 рублей.',
            'priority_reason'=>'recent','next_action'=>'reply'] && !$single['has_more'] && $single['viewer_id']===2);
    $dir=sys_get_temp_dir().'/m3-portrait-'.bin2hex(random_bytes(6));
    mkdir($dir,0700);
    $fetches=0;
    $photos=new ManagerCustomerAvatarService($dir,static function()use(&$fetches){++$fetches;return null;});
    $key=hash('sha256',json_encode(['anytour','telegram','PRIVATE_PROVIDER_ID']));
    $path=$dir.'/'.(hexdec(substr($key,0,4))%ManagerCustomerAvatarService::CACHE_SLOTS).'.json';
    $png='iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';
    try {
        $pdo->mutate("INSERT INTO customer_channels VALUES(17,10,'anytour','telegram','PRIVATE_PROVIDER_ID');
            UPDATE conversations SET customer_channel_id=17 WHERE id=101");
        $record=['key'=>$key,'bytes'=>$png,'expires'=>time()+120];
        foreach (['hit'=>[], 'expired'=>['expires'=>time()-1], 'collision'=>['key'=>'different'],
            'bad'=>['bytes'=>base64_encode('<svg/>')], 'oversized'=>['bytes'=>str_repeat('A',34000)]] as $case=>$delta) {
            file_put_contents($path,json_encode($delta+$record));
            $start=count($pdo->executed);
            $result=Manager3InboxSnapshot::read($viewer,$photos);
            preparedReplyCheck('M3 no-network portrait '.$case,$result!==null && count($pdo->executed)-$start<=$cost
                && ($result['conversations'][0]['portrait']??null)===($case==='hit'?'data:image/png;base64,'.$png:null)
                && !str_contains(json_encode($result),'PRIVATE_PROVIDER_ID') && !$fetches);
        }
        file_put_contents($path,json_encode($record));
        $checks=0;
        $changed=Manager3InboxSnapshot::read(static function()use(&$checks,$pdo):int{
            if (++$checks===3) $pdo->mutate("UPDATE customer_channels SET external_user_id='other' WHERE id=17");
            return 2;
        },$photos);
        preparedReplyCheck('M3 withholds the page on portrait identity change',$changed===null && !$fetches);
        $pdo->mutate("UPDATE conversations SET customer_channel_id=NULL WHERE id=101");
    } finally { if (is_file($path)) unlink($path); rmdir($dir); }
    foreach ([0,1,3] as $actor) {
        preparedReplyCheck("M3 list refuses actor $actor",Manager3InboxSnapshot::read(static fn():int=>$actor)===null);
    }
    $pdo->mutate("INSERT INTO conversations(id,customer_id,project_key,channel,status,manager_id,started_at) VALUES
        (102,10,'anytour','max','waiting_manager',NULL,'2026-01-02 00:00:00'),
        (103,10,'anytour','website','manager',1,'2025-01-01 00:00:00'),
        (104,10,'anytour','max','waiting_manager',NULL,'2026-01-01 00:00:00'),
        (105,10,'AnyTour','max','manager',1,'2026-01-01 00:00:00'),
        (106,10,'anytour','MAX','manager',1,'2026-01-01 00:00:00'),
        (107,10,'anytour','max','waiting_manager',1,'2026-01-01 00:00:00'),
        (109,10,'anytour','max','MANAGER',1,'2026-01-01 00:00:00'),
        (9007199254740992,10,'anytour','max','manager',1,'2026-01-01 00:00:00'),
        (108,10,'anytour','max','manager',NULL,'2026-01-01 00:00:00');
        INSERT INTO lead_tasks VALUES(1,103,1,'open','2021-01-01 00:00:00'),(2,103,1,'open','2020-01-01 00:00:00'),
        (3,101,1,'done','2019-01-01 00:00:00'),(4,101,1,'open','2099-01-01 00:00:00');
        INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json) VALUES
        (3,102,'inbound','customer','tour_like_SECRET','{\"type\":\"callback\"}'),
        (4,103,'outbound','manager','A &amp; B',NULL),
        (5,104,'inbound','customer','SECRET','{broken')");
    $page=$read();
    $rows=$page['conversations']??[];
    preparedReplyCheck('M3 one row per open dialogue with a verifiable reason',
        array_column($rows,'id')===[103,104,102,101] &&
        array_column($rows,'priority_reason')===['task_due','unassigned','unassigned','recent'] &&
        array_column($rows,'next_action')===['task','assign','assign','reply']);
    preparedReplyCheck('M3 safely projects buttons, broken metadata and HTML entities',
        array_column($rows,'last_preview_text')===['A & B','','Нажата кнопка «Нравится»',$single['conversations'][0]['last_preview_text']]);
    $pdo->mutate("UPDATE messages SET metadata_json='{\"type\":\"callback\",\"extra\":\"".str_repeat('x',4100)."\"}' WHERE id=5");
    preparedReplyCheck('M3 never renders a payload when callback metadata exceeds the preview bound',
        ($read()['conversations'][1]['last_preview_text']??null)==='');
    $pdo->mutate("UPDATE messages SET metadata_json='{\"attachments\":[{\"type\":\"file\",\"name\":\"PRIVATE_FILE.pdf\"}]}' WHERE id=4;
        UPDATE messages SET metadata_json='{\"type\":\"callback\",\"attachments\":[{\"type\":\"image\"}]}' WHERE id=3;
        UPDATE messages SET text='',metadata_json='{\"attachments\":[{\"type\":\"audio\",\"telegram_file_id\":\"PRIVATE_AUDIO\"}]}' WHERE id=2;
        UPDATE messages SET text='  ',metadata_json='{\"attachments\":[{\"type\":\"image\",\"token\":\"PRIVATE_IMAGE\"}]}' WHERE id=5");
    $media=$read();
    preparedReplyCheck('M3 labels captionless media without disclosing metadata or replacing captions and buttons',
        array_column($media['conversations'],'last_preview_text')===['A & B','Вложение','Нажата кнопка «Нравится»','Вложение']
        && array_column($media['conversations'],'next_action')===['task','assign','assign','review']
        && !str_contains(json_encode($media,JSON_THROW_ON_ERROR),'PRIVATE_'));
    $pdo->mutate("UPDATE messages SET metadata_json='{\"attachments\":[{\"type\":\"video\"}]}' WHERE id=2;
        UPDATE messages SET text='',metadata_json='{\"attachments\":[{\"type\":\"file\"}]}' WHERE id=4;
        UPDATE messages SET text='📎 Фото' WHERE id=5");
    preparedReplyCheck('M3 keeps existing media descriptions and handles video and file attachments',
        array_column($read()['conversations'],'last_preview_text')===['Вложение','📎 Фото','Нажата кнопка «Нравится»','Вложение']);
    $mediaJson='{"attachments":[{"type":"image"}],"pad":""}';
    $atLimit=substr_replace($mediaJson,str_repeat('x',4096-strlen($mediaJson)),-2,0);
    $pdo->mutate('UPDATE messages SET metadata_json='.$pdo->quote($atLimit).' WHERE id=2');
    preparedReplyCheck('M3 recognizes media at the exact preview byte limit',
        ($read()['conversations'][3]['last_preview_text']??null)==='Вложение');
    foreach (['empty'=>'{"attachments":[]}','unknown'=>'{"attachments":[true,{},{"type":"unknown"}]}',
        'scalar'=>'{"attachments":"PRIVATE"}','quoted'=>'{"linked_message":{"attachments":[{"type":"image"}]}}',
        'broken'=>'{"attachments":[{"type":"image"}]','oversize'=>$atLimit.' '] as $case=>$raw) {
        $pdo->mutate('UPDATE messages SET metadata_json='.$pdo->quote($raw).' WHERE id=2');
        preparedReplyCheck("M3 skips $case attachment metadata",
            ($read()['conversations'][3]['last_preview_text']??null)==='');
    }
    foreach ([
        ['inbound','customer','  ','{}'],
        ['inbound','customer','…','{}'],
        ['inbound','customer','/start trip','{}'],
        ['inbound','customer','Начать','{"type":"bot_started"}'],
        ['inbound','customer','Подбор','{"type":"spam"}'],
        ['inbound','customer','Цена','{"type":"message","is_bot":true}'],
        ['inbound','customer','tour_like_PRIVATE','{"type":"callback"}'],
        ['outbound','customer','Цена','{}'],
        ['inbound','manager','Цена','{}'],
        ['outbound','manager','Цена','{}'],
    ] as $index=>[$direction,$sender,$text,$raw]) {
        $pdo->mutate("UPDATE messages SET direction='$direction',sender_type='$sender',text=".$pdo->quote($text).
            ',metadata_json='.$pdo->quote($raw).' WHERE id=2');
        $last=$read()['conversations'][3]??[];
        preparedReplyCheck("M3 review excludes non-question $index",($last['id']??0)===101
            && $last['next_action']==='review' && !str_contains($last['last_preview_text'],'PRIVATE'));
    }
    $pdo->mutate("UPDATE messages SET text='Цена на эти даты?' WHERE id=5");
    preparedReplyCheck('M3 a real caption from an unassigned customer takes precedence over assignment',
        array_column($read()['conversations'],'next_action','id')===[103=>'task',104=>'reply',102=>'assign',101=>'review']);
    $pdo->mutate("UPDATE messages SET text='📎 Фото' WHERE id=5");
    $checks=0;
    $changed=Manager3InboxSnapshot::read(static function()use(&$checks,$pdo):int{
        if(++$checks===2)$pdo->mutate("UPDATE conversations SET project_key='other' WHERE id=101;
            UPDATE conversations SET is_test=1 WHERE id=102;
            UPDATE conversations SET closed_at='2026-01-01 00:01:00' WHERE id=103");
        return 2;
    });
    preparedReplyCheck('M3 discards rows removed during session revalidation',
        array_column($changed['conversations']??[],'id')===[104]);
    $pdo->mutate("INSERT INTO conversations(id,customer_id,project_key,channel,status,manager_id,started_at)
        VALUES ".implode(',',array_map(static fn($i)=>"($i,10,'anytour','max','manager',1,'2026-01-01 00:00:00')",range(201,301))).";
        INSERT INTO lead_tasks VALUES(5,201,1,'open','2020-01-01 00:00:00');
        INSERT INTO customers(id,display_name) VALUES(11,'Fallback name');
        UPDATE conversations SET customer_id=11 WHERE id=301;
        INSERT INTO conversations(id,customer_id,project_key,channel,status,started_at)
            VALUES(302,99,'anytour','max','waiting_manager','2019-01-01 00:00:00')");
    $nameReads=0;
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {
        // Count actual label projections without timing the query or depending on its SQL text.
        $pdo->sqliteCreateFunction('count_label',static function($value)use(&$nameReads){
            ++$nameReads;
            return $value;
        },1);
        $pdo->mutate('CREATE TEMP VIEW manager_customer_names AS SELECT customer_id,
            count_label(working_name) AS working_name,version FROM main.manager_customer_names');
    }
    $before=preparedReplySourceState($pdo);
    $start=count($pdo->executed);
    $full=$read();
    $queries=array_slice($pdo->executed,$start);
    preparedReplyCheck('M3 ranks before truncation and reports the overflow',
        ($full['has_more']??false) && array_column($full['conversations'],'id')===[201,104,...range(301,204)]);
    preparedReplyCheck('M3 skips missing customers before limiting and preserves fallback names',
        array_slice(array_column($full['conversations'],'display_name'),1,2)===['PRIVATE working label','Fallback name']);
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') {
        $pdo->mutate('DROP VIEW temp.manager_customer_names');
        preparedReplyCheck('M3 projects working names for at most one ranked page',$nameReads>0 && $nameReads<=101);
    }
    preparedReplyCheck('M3 uses constant SQL round trips and never reads or generates suggestions in the list',
        count($queries)<=$cost && !str_contains(implode(' ',$queries),'manager_prepared_replies')
        && $pdo->cacheWrites===0 && $pdo->sourceWriteAttempts===0 && preparedReplySourceState($pdo)===$before);
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text) VALUES
        (6,201,'inbound','customer','Задача'),(7,203,'inbound','customer','За пределом страницы'),
        (8,204,'inbound','customer','Июнь'),(9,205,'inbound','customer','2027')");
    $ordered=$read();
    preparedReplyCheck('M3 classifies only the visible 100 without reordering dialogues',
        $ordered['has_more'] && array_column($ordered['conversations'],'id')===[201,104,...range(301,204)]
        && array_count_values(array_column($ordered['conversations'],'next_action'))===['task'=>1,'assign'=>1,'review'=>96,'reply'=>2]);
    $checks=0;
    $updated=Manager3InboxSnapshot::read(static function()use(&$checks,$pdo):int{
        if(++$checks===2)$pdo->mutate("UPDATE lead_tasks SET status='done' WHERE conversation_id=201;
            UPDATE conversations SET is_test=1 WHERE id=104");
        return 2;
    });
    preparedReplyCheck('M3 recomputes rank and overflow when a task ends and a row disappears',
        ($updated['has_more']??false) && array_column($updated['conversations'],'id')===range(301,202)
        && array_unique(array_column($updated['conversations'],'priority_reason'))===['recent']);
    foreach (['switch','reassign','demote','revoke'] as $case) {
        $checks=0;
        $denied=Manager3InboxSnapshot::read(static function()use(&$checks,$pdo,$case):int{
            if(++$checks===3){
                if($case==='switch')return 1;
                if($case==='reassign'){
                    $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=301");
                    return 2;
                }
                $pdo->mutate($case==='demote'?"UPDATE managers SET role='manager' WHERE id=2":"DELETE FROM manager_projects WHERE manager_id=2");
            }
            return 2;
        });
        preparedReplyCheck("M3 list denies late $case",$checks===3 && $denied===null);
        $pdo->mutate("UPDATE managers SET role='admin' WHERE id=2");
    }
}

function preparedReplyManager3Read(): void
{
    require_once dirname(__DIR__).'/services/Manager3ConversationSnapshot.php';
    $fixture=static function(): PreparedReplyPdo {
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
        return $pdo;
    };
    $builtContext=static fn(PreparedReplyPdo $pdo,int $start):bool=>(bool)array_filter(array_slice($pdo->executed,$start),'preparedReplyHistoryRead');
    $viewer=static fn():int=>2;
    $read=static fn()=>Manager3ConversationSnapshot::read(101,$viewer);
    // Match the reader's last-question test without forwarding arbitrary metadata.
    foreach ([
        [['type'=>'message','is_bot'=>true],['is_bot'=>true]],
        [['type'=>'start'],['event_type'=>'start']],
        [['type'=>'bot_started'],['event_type'=>'bot_started']],
        [['type'=>'spam'],['event_type'=>'spam']],
        [['type'=>'message','is_bot'=>false],[]],
        [['type'=>'PRIVATE','is_bot'=>'true'],[]],
    ] as [$meta,$flags]) {
        $pdo=$fixture();
        $json=json_encode($meta+['raw_payload'=>'PRIVATE'],JSON_THROW_ON_ERROR);
        $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Вопрос','2026-10-19 10:02:00','telegram',"
            .$pdo->quote($json).",NULL,NULL)");
        $message=$read()['messages'][2]??[];
        preparedReplyCheck('M3 exposes only recognized customer event flags '.json_encode($meta,JSON_THROW_ON_ERROR),
            ($message['id']??0)===3 && array_intersect_key($message,['event_type'=>1,'is_bot'=>1])===$flags
            && !str_contains(json_encode($message,JSON_THROW_ON_ERROR),'PRIVATE'));
    }
    $pdo=$fixture();
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','tour_like_PRIVATE','2026-10-19 10:02:00','telegram','{\"type\":\"callback\"}',NULL,NULL)");
    $job=ManagerAutomaticDraftService::request(101,2);
    $start=count($pdo->executed);
    $pending=$read();
    preparedReplyCheck('M3 pending lookup skips expensive AI context snapshots',
        !$builtContext($pdo,$start));
    preparedReplyCheck('M3 reads a pending conversation without disclosing the pending job',
        !empty($pending['ok'])&&$pending['ghost_audit']===null&&count($pending['messages'])===3);
    $draft=static fn():array=>['next_action'=>'clarify','draft'=>'Когда хотите вылететь?'];
    preparedReplyCheck('M3 fixture prepares one reply after a service event',
        is_string($job)&&ManagerAutomaticDraftService::run($job,true,$draft)['state']==='ready');
    $before=preparedReplySourceState($pdo);
    $writes=$pdo->cacheWrites;
    $result=$read();
    $ghost=$result['ghost_audit']??null;
    preparedReplyCheck('M3 binds visible Ghost to viewer, chat, distinct source and latest event',
        ($result['viewer_id']??0)===2&&$result['current_source_id']===2
        &&$ghost['viewer_id']===2&&$ghost['conversation_id']===101&&$ghost['latest_message_id']===3
        &&$ghost['last_tourist_message_id']===2&&$ghost['draft']==='Когда хотите вылететь?'
        &&array_column($result['messages'],'conversation_id')===[101,101,101]);
    $payload=json_encode($result,JSON_THROW_ON_ERROR);
    preparedReplyCheck('M3 strips callback payload, contacts, delivery state, credentials and job metadata',
        $result['messages'][2]['service_action']['type']==='callback'&&$result['messages'][2]['text']===''
        &&!preg_match('/tour_like_|raw_payload|external|email|phone|sender_id|job_id|metadata_json|csrf|reply_queue|proposal/',$payload));
    preparedReplyCheck('M3 rejects non-admin, outside project and expired session',
        Manager3ConversationSnapshot::read(101,static fn():int=>1)===null
        &&Manager3ConversationSnapshot::read(101,static fn():int=>3)===null
        &&Manager3ConversationSnapshot::read(101,static fn():int=>0)===null);
    $checks=0;
    preparedReplyCheck('M3 discards the whole view if the authenticated session changes on return',
        Manager3ConversationSnapshot::read(101,static function()use(&$checks):int{return ++$checks===1?2:0;})===null&&$checks===2);
    preparedReplyCheck('M3 audit has zero business or cache writes',
        $writes===$pdo->cacheWrites&&$pdo->sourceWriteAttempts===0&&$before===preparedReplySourceState($pdo));
    // Both private payloads have the same visible button label and message ID.
    $checks=0;
    $changed=Manager3ConversationSnapshot::read(101,static function()use(&$checks,$pdo):int{
        if(++$checks===3)$pdo->mutate("UPDATE messages SET text='tour_like_OTHER_PRIVATE' WHERE id=3");
        return 2;
    });
    preparedReplyCheck('M3 discards Ghost on a redacted button edit during final session revalidation',
        $checks===3 && ($changed['messages']??null)===$result['messages']
        && $changed['ghost_audit']===null && $changed['current_source_id']===null
        && $writes===$pdo->cacheWrites && $pdo->sourceWriteAttempts===0);
    $pdo->mutate("UPDATE messages SET text='tour_like_PRIVATE' WHERE id=3");
    $pdo->mutate("UPDATE messages SET text='Уточнение даты' WHERE id=2");
    $result=$read();
    preparedReplyCheck('M3 keeps history but drops Ghost after an in-place edit',
        ($result['messages'][1]['text']??'')==='Уточнение даты'&&$result['ghost_audit']===null);
    $pdo->mutate("INSERT INTO messages(id,conversation_id,direction,sender_type,text,metadata_json) VALUES
        (4,101,'inbound','customer','hotel_intent_PRIVATE','{broken'),
        (5,101,'inbound','customer','Без метаданных',NULL),
        (6,101,'inbound','customer','Пустая строка',''),
        (7,101,'inbound','customer','Пустой объект','{}'),
        (8,101,'inbound','customer','Пустой список','[]')");
    $result=$read();
    $history=array_column($result['messages']??[],null,'id');
    preparedReplyCheck('M3 history withholds a broken callback payload and keeps the adjacent button label',
        ($history[4]['text']??null)===''&&!str_contains(json_encode($result,JSON_THROW_ON_ERROR),'hotel_intent_PRIVATE')
        &&($history[3]['service_action']['label']??null)==='Нажата кнопка «Нравится»');
    preparedReplyCheck('M3 history retains ordinary text with absent and empty metadata',
        array_slice(array_column($history,'text'),-4)===['Без метаданных','Пустая строка','Пустой объект','Пустой список']);
    $pdo=$fixture();
    $pdo->mutate('UPDATE conversations SET manager_id=2');
    $job=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('M3 previews an assigned administrator reply passively',
        is_string($job)&&ManagerAutomaticDraftService::run($job,true,$draft)['state']==='ready'
        &&($read()['ghost_audit']['draft']??null)==='Когда хотите вылететь?');
    $pdo=$fixture();
    $pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager'");
    $job=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('M3 waiting fixture gets an automatic reply',
        is_string($job)&&ManagerAutomaticDraftService::run($job,true,$draft)['state']==='ready');
    $before=preparedReplySourceState($pdo);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('M3 does not take an unassigned conversation to view its reply',
        ($read()['ghost_audit']['draft']??null)==='Когда хотите вылететь?'
        &&$before===preparedReplySourceState($pdo)&&$writes===$pdo->cacheWrites);
    $checks=0;
    $revoked=Manager3ConversationSnapshot::read(101,static function()use(&$checks,$pdo):int{
        if(++$checks===2)$pdo->mutate('DELETE FROM manager_projects WHERE manager_id=2');
        return 2;
    });
    preparedReplyCheck('M3 rechecks project access after a session lock wait',$revoked===null&&$checks===2);
    foreach (['no_contact','check_offer'] as $action) {
        $pdo=$fixture();
        $prior=$read();
        $job=ManagerAutomaticDraftService::request(101,2);
        $complete=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>$action,'draft'=>null]);
        preparedReplyCheck("M3 $action fixture has a completed decision",$complete['state']==='ready');
        $writes=$pdo->cacheWrites;
        $start=count($pdo->executed);
        $view=$read();
        preparedReplyCheck("M3 $action keeps the same private history without building draft context",
            !empty($view['ok']) && $view===$prior && $pdo->cacheWrites===$writes && !$pdo->sourceWriteAttempts
            && !$builtContext($pdo,$start));
    }
    $pdo=$fixture();
    $job=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('M3 fallback fixture prepares a genuine suggestion',
        ManagerAutomaticDraftService::run($job,true,$draft)['state']==='ready');
    $normal=$read();
    $pdo->failDraftProbeOnce=true;
    $fallback=$read();
    preparedReplyCheck('M3 optional filter failure preserves the verified suggestion',
        !$pdo->failDraftProbeOnce && !empty($normal['ghost_audit']) && $fallback===$normal);
    foreach (['{"should_draft":"false"}','{"should_draft":0}','{"should_draft":null}',
        '{"nested":{"should_draft":false}}','{"should_draft":false,'] as $json) {
        $pdo->mutate('UPDATE manager_prepared_replies SET proposal_json='.$pdo->quote($json));
        $start=count($pdo->executed);
        $view=$read();
        preparedReplyCheck("M3 leaves an ambiguous decision to the canonical reader: $json",
            !empty($view['ok']) && $view['ghost_audit']===null
            && $builtContext($pdo,$start));
    }
    $pdo=$fixture();
    preparedReplyShiftInboundClock($pdo);
    $recorded=ConversationRecordClock::read($pdo->query('SELECT metadata_json FROM messages WHERE id=2')->fetchColumn());
    $result=$read();
    preparedReplyCheck('M3 prefers a valid recording receipt to a local wall clock',
        $result['messages'][1]['created_at']===gmdate('Y-m-d\TH:i:s\Z',$recorded));
    if(!PreparedReplyPdo::$mysqlFixture){
        $pdo->mutate('DROP TABLE manager_prepared_replies');
        $result=$read();
        preparedReplyCheck('M3 history survives an unavailable suggestion store',
            count($result['messages']??[])===2&&$result['ghost_audit']===null);
    }
    foreach(['test'=>'UPDATE conversations SET is_test=1','closed'=>"UPDATE conversations SET status='closed'",
        'project revoked'=>'DELETE FROM manager_projects WHERE manager_id=2',
        'inactive'=>'UPDATE managers SET is_active=0 WHERE id=2'] as $case=>$sql){
        $pdo=$fixture();
        $pdo->mutate($sql);
        preparedReplyCheck('M3 refuses '.$case,$read()===null);
    }
}

function preparedReplyOfferClaims(): void
{
    require_once dirname(__DIR__).'/services/Manager3ConversationSnapshot.php';
    foreach([
        'assumed current quote'=>['Цена 85 000 ₽ на сегодня подходит?',false],
        'copied price'=>['Тур стоит 85 000 ₽ на двоих.',false],
        'budget as actual price'=>['Стоимость тура — 200 000 рублей.',false],
        'unsupported seats'=>['Здравствуйте! На рейсе есть места.',false],
        'unsupported inclusions'=>['Перелёт и трансфер включены в стоимость.',false],
        'confirmed price'=>['Цена подтверждена, можно бронировать.',false],
        'booking price'=>['Сегодня можно забронировать за 90 000 ₽.',false],
        'short price'=>['Цена от 115 тыс. ₽ за двоих.',false],
        'transfer claim'=>['В стоимость входит трансфер.',false],
        'confirmation'=>['Подтверждаю стоимость тура.',false],
        'fallback availability'=>['Свободные номера есть.',false],
        'budget'=>['Вижу ваш бюджет 200 000 ₽. Проверю стоимость и наличие мест.',true],
        'question'=>['Уточню, есть ли места и включён ли трансфер. Какие даты подойдут?',true],
        'uncertain'=>['Цена не подтверждена. Уточню условия.',true],
        'duration'=>['Уточню стоимость 7 ночей в этом отеле.',true],
        'hotel class'=>['Проверю стоимость 5* с завтраком.',true],
        'non-inventory'=>['На месте есть места для отдыха.',true],
        'historical inclusion'=>['По прошлому предложению перелёт включён. Сейчас уточню.',true],
        'date'=>['Какова цена 12 июня?',true],
    ] as $case=>[$text,$allowed]){
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE messages SET text='В прошлом сезоне тур стоил 85 000 ₽.' WHERE id=1");
        $job=ManagerAutomaticDraftService::request(101,2);
        $answer=['next_action'=>'answer_question','draft'=>$text];
        $fallback=$case==='fallback availability';
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>$fallback?null:$answer,
            static fn()=>$answer+['rationale'=>'synthetic']);
        $json=$pdo->query('SELECT proposal_json FROM manager_prepared_replies')->fetchColumn();
        $saved=json_decode($json,true,16,JSON_THROW_ON_ERROR);
        $expected=$allowed?$text:null;
        preparedReplyCheck("$case keeps a complete usable text or only a review decision",
            $run['state']==='ready' && $run['calls']===($fallback?2:1) && $saved['draft']===$expected
            && $saved['should_draft']===$allowed && ($allowed || ($saved['next_action']==='check_offer'
                && !str_contains($json,$text) && !str_contains($json,'synthetic'))));
        $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>2);
        preparedReplyCheck("$case agrees in the editor and passive audit without retry",
            !empty($m3['ok']) && ($m3['ghost_audit']['draft']??null)===$expected && ($m2['draft']??null)===$expected
            && (ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['queue']['inserted']??-1)===0
            && ManagerAutomaticDraftService::run($job,true,static fn()=>$answer)['calls']===0);
        if($case==='assumed current quote'){
            $then=time()-3700;
            $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',$then-1)
                ."',prepared_at='".gmdate('Y-m-d H:i:s',$then)."',expires_at='".gmdate('Y-m-d H:i:s',$then+3600)."'");
            preparedReplyCheck('a withheld offer does not trigger hourly inference',
                (ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['queue']['inserted']??-1)===0
                && ManagerPreparedReplyService::automaticJobId(101,2)===$job);
        }
        if($case==='budget'){
            $saved['draft']='Стоимость тура 85 000 ₽.';
            $old=ManagerAiDraftProposal::json($saved);
            $pdo->mutate("UPDATE manager_prepared_replies SET proposal_json=".$pdo->quote($old)
                .",proposal_sha256='".hash('sha256',$old)."'");
            $writes=$pdo->cacheWrites;
            $audit=Manager3ConversationSnapshot::read(101,static fn():int=>2);
            preparedReplyCheck('a previously stored unverified price is hidden without rewriting the receipt',
                ManagerAutomaticDraftService::suggestion(101,1,2)===null && !empty($audit['ok'])
                && !isset($audit['ghost_audit']) && $pdo->cacheWrites===$writes);
        }
    }
}

function preparedReplyPendingRead(): void
{
    require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
    require_once dirname(__DIR__).'/services/ManagerReadService.php';
    foreach(['pending','ready','edited'] as $phase){
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
        if(PreparedReplyPdo::$mysqlFixture)$pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
        preparedReplyShiftInboundClock($pdo);
        $detail=static fn(int $owner=1)=>ManagerAutomaticDraftService::suggestionStatus(101,$owner,2,true,true);
        $hint=['draft_suggestion'=>null,'ghost_pending'=>true];
        preparedReplyCheck("$phase unqueued input has no receipt",$detail()===$hint);
        $job=ManagerAutomaticDraftService::request(101,2);
        $start=count($pdo->executed);
        $pending=$detail();
        $reads=count($pdo->executed)-$start;
        $mark=$pending['ghost_pending_read']??null;
        preparedReplyCheck("$phase detail binds only the current pending version without a new query",
            $reads===3 && $mark!==null && $pending===$hint+['ghost_pending_read'=>$mark]
            && array_keys($mark)===['message_id','pending_version'] && $mark['message_id']===2
            && preg_match('/^[a-f0-9]{64}$/D',$mark['pending_version'])
            && !in_array($mark['pending_version'],[$job,ManagerAutomaticDraftService::ghostVersion($job)],true)
            && !isset($detail(2)['ghost_pending_read']) && ManagerAutomaticDraftService::suggestionStatus(101,1,2)===$hint);
        if($phase==='ready'){
            ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?']);
            $ready=$detail();
            preparedReplyCheck('ready response replaces the pending marker',
                !empty($ready['draft_suggestion'])&&!isset($ready['ghost_pending_read']));
        }
        if($phase==='edited'){
            $pdo->mutate("UPDATE messages SET text='Другой город' WHERE id=2");
            $next=ManagerAutomaticDraftService::request(101,2);
            preparedReplyCheck('the same ID can receive a different pending marker',
                $job!==$next&&isset($detail()['ghost_pending_read'])&&$detail()['ghost_pending_read']!==$mark);
        }
        $receipt=$mark+['via'=>'open','ignored'=>'discard'];
        $events=static fn()=>$pdo->query("SELECT event_type,actor_type,actor_id,payload_json FROM conversation_events
            WHERE event_type IN ('manager_ghost_pending_read','manager_ghost_received','manager_ghost_shown')")->fetchAll(PDO::FETCH_ASSOC);
        $pdo->guard=false;
        try{
            ManagerGhostTextTelemetry::receivedOnRead(101,2,2,$receipt);
            ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['via'=>'status']+$receipt);
            ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['via'=>'preview']+$receipt);
            ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['version'=>ManagerAutomaticDraftService::ghostVersion($job)]+$receipt);
            ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['version'=>$mark['pending_version'],'via'=>'open','message_id'=>2]);
            preparedReplyCheck("$phase wrong viewer, mixed markers and wrong route cannot report a read",$events()===[]);
            if(PreparedReplyPdo::$mysqlFixture){
                $read=ManagerReadService::snapshot(1,ManagerConversationService::visibleConversation(101,1));
                $ack=ManagerReadService::acknowledge(1,101,[2],$read['context'],$receipt);
                ManagerReadService::acknowledge(1,101,[2],$read['context'],$receipt);
                preparedReplyCheck("$phase diagnostics cannot block a real read",($ack['read_state']['last_read_message_id']??0)===2);
            }else ManagerGhostTextTelemetry::receivedOnRead(101,1,2,$receipt);
            $records=$events();
            if($phase==='edited'){
                preparedReplyCheck('late pending receipt cannot be attributed to a successor',$records===[]);
                continue;
            }
            $row=$records[0]??[];
            $data=json_decode($row['payload_json']??'{}',true);
            preparedReplyCheck("$phase first read records pending only, with no manager or arbitrary payload",
                count($records)===1&&$row['event_type']==='manager_ghost_pending_read'
                &&$row['actor_type']==='system'&&$row['actor_id']===null&&is_int($data['read_ack_ms']??null)
                &&array_diff_key($data,['_recorded_clock'=>true,'read_ack_ms'=>true])===['job_id'=>$job,'delivery_via'=>'open']);
        }finally{$pdo->guard=true;}
    }
}

/** Model the status/preview endpoint: select under one server rule, verify again before disclosure. */
function preparedReplyPollPolicy(): void
{
    foreach(['automatic','background','open_chat'] as $kind){
        $pdo=preparedReplyFixture();
        preparedReplyShiftInboundClock($pdo);
        $before=ManagerAiDraftContextService::viewerSnapshot(101,1);
        $put=static function(array $policy)use($pdo):void{
            $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
            $pdo->mutate("REPLACE INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
        };
        $select=static fn()=>ManagerPreparationPolicy::effective($pdo,1,101,'anytour');
        $earlier=$select();
        $rule=$kind==='background'?null:ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>true]);
        if($rule!==null)$put($rule);
        $read=static fn(array $policy)=>ManagerPreparedReplyService::prepared(101,1,$before,true,
            reportUnavailable:true,pollPolicy:$policy);
        $probe=static function(?string $expected)use($pdo,$select,$read,$kind):void{
            $start=count($pdo->executed);$writes=$pdo->cacheWrites;
            $result=$read($select());
            $reads=array_filter(array_slice($pdo->executed,$start),static fn($sql)=>str_starts_with($sql,'SELECT state_json FROM manager_personal_workspace_states'));
            preparedReplyCheck("$kind poll shares one selection rule and rechecks each hit",
                count($reads)===($expected===null?1:2) && ($result['ok']??false)
                && $result['prepared']===($expected!==null) && ($result['job_id']??null)===$expected
                && $writes===$pdo->cacheWrites && !$pdo->sourceWriteAttempts);
        };
        $probe(null);
        if($kind==='automatic'){
            $job=ManagerAutomaticDraftService::request(101,2);
            $probe(null);
            ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?'],static fn()=>null);
        }else{
            if($kind==='open_chat'){
                ManagerPreparedReplyService::requestOnOpen(101,1,$before);
                $job=$pdo->query("SELECT job_id FROM manager_prepared_replies WHERE purpose='open_chat'")->fetchColumn();
            }else $job=preparedReplyQueue($before);
            ManagerPreparedReplyService::complete($job,$before['revision'],preparedReplyProposal());
        }
        if($rule!==null)preparedReplyCheck("$kind cannot pair old status metadata with a new rule's ready text",
            $read($earlier)===['ok'=>true,'prepared'=>false]);
        $probe($job);
        $original=$select();
        $off=ManagerPreparationPolicy::apply($rule,['scope'=>'conversation','conversation_id'=>101,'enabled'=>false]);
        $resume=ManagerPreparationPolicy::apply($off,['scope'=>'clear','conversation_id'=>101]);
        $pdo->beforeJobPolicy=static function()use($put,$resume):void{$put($resume);};
        $writes=$pdo->cacheWrites;
        $changed=$read($original);
        $current=$select();
        preparedReplyCheck("$kind cannot use an old selection after pause and resume during validation",
            $pdo->beforeJobPolicy===null && $current['allowed'] && $current['binding']!==$original['binding']
            && $changed===['ok'=>true,'prepared'=>false] && $pdo->cacheWrites===$writes);
        $put($off);
        $probe(null);
    }
}

function preparedReplyOwnerPoll(): void
{
    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $before=ManagerAiDraftContextService::viewerSnapshot(101,1);
    $read=static fn()=>ManagerPreparedReplyService::prepared(101,1,$before,true);
    $poll=static function(string $state,?string $expected)use($pdo,$read):void{
        $start=count($pdo->executed);
        $writes=$pdo->cacheWrites;
        $result=$read();
        $queries=array_slice($pdo->executed,$start);
        preparedReplyCheck("owner poll reads only the history needed to validate $state",
            ($result['ok']??false) && $result['prepared']===($expected!==null)
            && ($result['job_id']??null)===$expected && count(array_filter($queries,'preparedReplyHistoryRead'))===($expected===null?0:1)
            && $writes===$pdo->cacheWrites && !$pdo->inTransaction());
    };
    $poll('an empty queue',null);
    $job=ManagerAutomaticDraftService::request(101,2);
    $poll('pending work',null);
    ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?'],static fn()=>null);
    $poll('the exact ready attempt',$job);
    $strict=static fn()=>ManagerPreparedReplyService::prepared(101,1,$before,true,null,true);
    $unavailable=['ok'=>false,'error'=>'prepared_unavailable'];
    $pdo->failSnapshotOnce=true;
    preparedReplyCheck('a failed lookup is not a confirmed absence',$strict()===$unavailable&&!$pdo->failSnapshotOnce);
    $pdo->beforeJobPolicy=static function(PreparedReplyPdo $pdo):void{
        $pdo->failSnapshotOnce=true;
    };
    preparedReplyCheck('a failed validation never substitutes the caller snapshot',
        $strict()===$unavailable && !$pdo->failSnapshotOnce && $pdo->beforeJobPolicy===null);
    $poll('the same attempt after recovery',$job);
    $pdo->beforeJobPolicy=static function(PreparedReplyPdo $pdo):void{
        $pdo->mutate("UPDATE messages SET text='Изменились даты поездки.' WHERE id=2");
    };
    preparedReplyCheck('an edit after selection cancels the passive result even with the same ID',
        $strict()===['ok'=>true,'prepared'=>false] && $pdo->beforeJobPolicy===null);

    $pdo=preparedReplyFixture();
    $before=ManagerAiDraftContextService::viewerSnapshot(101,1);
    $legacy=preparedReplyQueue($before);
    ManagerPreparedReplyService::complete($legacy,$before['revision'],preparedReplyProposal());
    $readLegacy=static fn()=>ManagerPreparedReplyService::prepared(101,1,$before,true);
    preparedReplyCheck('assigned passive reader still checks a non-automatic proposal',($readLegacy()['job_id']??null)===$legacy);
    $pdo->mutate("UPDATE messages SET text='Поменялось число туристов.' WHERE id=2");
    preparedReplyCheck('a legacy proposal cannot rely on an older viewer snapshot',empty($readLegacy()['prepared']));
}

function preparedReplyPreviewBinding(): void
{
    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $pdo->mutate("UPDATE messages SET sender_type='customer',direction='inbound',text='Первая поездка' WHERE id=1");
    // Pick a base ID that sorts ahead of its successors even if the model
    // contract changes. SQL timestamps alone cannot distinguish these jobs.
    for($latest=2;$latest<100;++$latest){
        $base=ManagerPreparedReplyService::automaticBaseId(101,$latest);
        $prefix=ManagerPreparedReplyService::AUTOMATIC_JOB_PREFIX.substr(hash('sha256','ghost-revision-v1:'.$base),0,44);
        if(strcmp($base,$prefix.'ffffffff')>0)break;
    }
    $pdo->mutate("UPDATE messages SET id=$latest WHERE id=2");
    $finish=static fn(string $id)=>ManagerAutomaticDraftService::run($id,true,
        static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?'],static fn()=>null);
    $job=ManagerAutomaticDraftService::request(101,$latest);
    $finish($job);
    $read=static fn()=>ManagerPreparedReplyService::prepared(101,1,preparedReplySnapshot(),true);
    $first=$read();
    $access=ManagerAiDraftContextService::viewerSnapshot(101,1);
    $preview=static fn(array $ready,int $actor=1,?array $viewer=null)=>ManagerAutomaticDraftService::preview(101,$actor,$ready,$ready['proposal'],$viewer??$access);
    $stale=['ok'=>false,'error'=>'context_stale'];
    $expected=ManagerAutomaticDraftService::suggestion(101,1,$latest);
    $expectedAdmission=ManagerPreparedReplyService::admission(101,1,$access,$first,$first['proposal'])['admission'];
    $start=count($pdo->executed);
    $writes=$pdo->cacheWrites;
    $result=$preview($first);
    $queries=array_slice($pdo->executed,$start);
    $history=array_filter($queries,'preparedReplyHistoryRead');
    $links=array_filter($queries,static fn($sql)=>str_starts_with($sql,'SELECT receipt_id FROM manager_prepared_reply_input_links'));
    preparedReplyCheck('automatic preview and review metadata share one fresh owner capture after the archive',
        $expected!==null && $result===['ok'=>true,'draft_suggestion'=>$expected,'admission'=>$expectedAdmission]
        && $expectedAdmission['actual_send_allowed']===false && $expectedAdmission['input_provenance']==='server_issued_context'
        && count($history)===1 && count($links)===1 && key($history)>key($links) && $pdo->cacheWrites===$writes);
    $sources=array_keys(array_filter($queries,static fn($sql)=>str_starts_with($sql,'SELECT mi.id,mi.text,mi.created_at,mi.channel,mi.metadata_json FROM messages mi')));
    $heads=array_keys(array_filter($queries,static fn($sql)=>str_starts_with($sql,'SELECT j.*,pc.manager_id AS policy_current_owner')));
    $idReads=array_filter($queries,static fn($sql)=>str_starts_with($sql,'SELECT job_id FROM manager_prepared_replies WHERE job_id BETWEEN'));
    preparedReplyCheck('preview reads the source and complete current job once on each side of owner capture',
        count($sources)===2 && count($heads)===2 && !$idReads
        && key($links)<$sources[0] && $sources[0]<$heads[0] && $heads[0]<key($history)
        && key($history)<$sources[1] && $sources[1]<$heads[1]);
    $input=ManagerPreparationEligibility::input($pdo,101);
    $pdo->mutate("UPDATE manager_prepared_replies SET customer_input_revision='".str_repeat('a',64)."'");
    $wrongSource=$preview($first);
    $pdo->mutate("UPDATE manager_prepared_replies SET customer_input_revision=".$pdo->quote($input));
    preparedReplyCheck('a mismatched input revision refuses the preview even with the same job and context',
        $input!==null && $wrongSource===$stale);
    foreach([
        'same-ID edit'=>["UPDATE messages SET text='Другая поездка' WHERE id=1","UPDATE messages SET text='Первая поездка' WHERE id=1",'context_stale'],
        'access loss'=>["UPDATE managers SET is_active=0 WHERE id=1","UPDATE managers SET is_active=1 WHERE id=1",'unauthorized'],
        'transfer'=>["UPDATE conversations SET manager_id=2 WHERE id=101","UPDATE conversations SET manager_id=1 WHERE id=101",'context_stale'],
    ] as $case=>[$change,$restore,$error]){
        $pdo->beforePreviewArchive=static function(PreparedReplyPdo $db)use($change):void{$db->mutate($change);};
        $rejected=$preview($first);
        if($case==='transfer'){
            $lost=ManagerAiDraftContextService::viewerSnapshot(101,1);
            $error=$lost['error']??'context_stale';
        }
        $pdo->mutate($restore);
        preparedReplyCheck($case.' during archive cannot return either text',
            $pdo->beforePreviewArchive===null && $rejected===['ok'=>false,'error'=>$error]);
    }
    $pdo->beforePreviewArchive=static function():void{throw new RuntimeException('fixture_archive_unavailable');};
    $unknown=$preview($first);
    preparedReplyCheck('unavailable evidence leaves the verified preview for manual review only',
        $pdo->beforePreviewArchive===null && ($unknown['draft_suggestion']??null)===$expected
        && $unknown['admission']['input_provenance']==='unavailable' && $unknown['admission']['actual_send_allowed']===false);
    $start=count($pdo->executed);
    $pdo->beforePreviewSource=static function(PreparedReplyPdo $db)use($start):void{
        if(!array_filter(array_slice($db->executed,$start),'preparedReplyHistoryRead'))return;
        $db->beforePreviewSource=null;
        $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
        $state=$db->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
        $db->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
    };
    preparedReplyCheck('a pause after the owner capture invalidates the entire preview',
        $preview($first)===$stale && $pdo->beforePreviewSource===null);
    $pdo->mutate('DELETE FROM manager_personal_workspace_states WHERE manager_id=1');
    $altered=$first;
    $altered['proposal']['draft']='Подменённый ответ';
    preparedReplyCheck('a different reader or changed proposal cannot produce a passive suggestion',
        $preview($first,2)===$stale && $preview($altered)===$stale);
    $pdo->mutate("UPDATE messages SET text='Вторая поездка' WHERE id=1");
    preparedReplyCheck('an earlier edit invalidates the preview even before the next job', $preview($first)===$stale);
    foreach(['Вторая поездка','Первая поездка'] as $text){
        $pdo->mutate('UPDATE messages SET text='.$pdo->quote($text).' WHERE id=1');
        ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        $next=ManagerPreparedReplyService::automaticJobId(101,$latest);
        preparedReplyCheck('a pending replacement suppresses the entire earlier preview', $next!==$job && $preview($first)===$stale);
        $finish($next);
        $pdo->mutate("UPDATE manager_prepared_replies SET created_at='{$first['prepared_at']}',prepared_at='{$first['prepared_at']}',expires_at='{$first['expires_at']}' WHERE conversation_id=101");
        $current=$read();
        preparedReplyCheck('restored context in one second selects the exact ready successor on both reads',
            ($current['job_id']??null)===$next && (ManagerPreparedReplyService::prepared(101,1,preparedReplySnapshot())['job_id']??null)===$next);
        preparedReplyCheck('late preview never adopts a successor even with identical draft text',
            $preview($first)===$stale && $current['proposal']['draft']===$first['proposal']['draft']
            && $preview($current,1,ManagerAiDraftContextService::viewerSnapshot(101,1))['draft_suggestion']['ghost_version']===ManagerAutomaticDraftService::ghostVersion($next));
    }
    preparedReplyCheck('returning to the original context still requires the exact attempt',
        $current['revision']===$first['revision'] && strcmp($job,$current['job_id'])>0 && $preview($first)===$stale
        && empty(ManagerPreparedReplyService::prepared(101,1,preparedReplySnapshot(),true,$job)['prepared']));
    $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
    $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
    $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
    preparedReplyCheck('a pause during preview suppresses both draft fields', $preview($current)===$stale);
    $pdo->mutate('DELETE FROM manager_personal_workspace_states WHERE manager_id=1');
    $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=101");
    $lost=ManagerAiDraftContextService::viewerSnapshot(101,1);
    preparedReplyCheck('a later transfer blocks an otherwise identical preview',
        $preview($current)===['ok'=>false,'error'=>$lost['error']??'context_stale']);
    $pdo=preparedReplyFixture();
    $job=ManagerAutomaticDraftService::request(101,2);
    ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'no_contact','draft'=>null],static fn()=>null);
    $noContact=$read();
    $result=ManagerAutomaticDraftService::preview(101,1,$noContact,$noContact['proposal'],ManagerAiDraftContextService::viewerSnapshot(101,1));
    preparedReplyCheck('a current recommendation remains available without any inline text',
        !empty($result['ok']) && array_key_exists('draft_suggestion',$result) && $result['draft_suggestion']===null
        && $result['admission']['actual_send_allowed']===false);
}

function preparedReplyScreenBinding(): void
{
    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $original=$pdo->query('SELECT id,text FROM messages WHERE id=2')->fetchAll(PDO::FETCH_ASSOC);
    $detail=static fn(array $screen)=>ManagerAutomaticDraftService::suggestionStatus(101,1,2,displayedMessages:$screen);
    $probe=static fn(string $key,int $viewer=1)=>ManagerAutomaticDraftService::suggestionStatus(101,$viewer,2,expectedBinding:$key);
    $early=$detail($original)['ghost_binding']??'';
    $job=ManagerAutomaticDraftService::request(101,2);
    $start=count($pdo->executed);
    $key=$detail($original)['ghost_binding']??'';
    preparedReplyCheck('pending detail binds the exact screen without extra queries or a receipt',
        count($pdo->executed)-$start===3 && preg_match('/^[a-f0-9]{64}$/D',$key)
        && preg_match('/^[a-f0-9]{64}$/D',$early) && !in_array($key,[$job,$early,
            ManagerAutomaticDraftService::ghostVersion($job),ManagerAutomaticDraftService::pendingReadVersion($job)],true));
    $empty=['draft_suggestion'=>null,'ghost_pending'=>false];
    $changed=$empty+['ghost_context_changed'=>true];
    preparedReplyCheck('pre-enqueue hint follows the first job only for this question',
        $probe($early)['ghost_pending'] && $probe($key)['ghost_pending'] && $probe($key,3)===$empty);
    $finish=static fn($id)=>ManagerAutomaticDraftService::run($id,true,
        static fn()=>['next_action'=>'clarify','draft'=>'Откуда вылет?'],static fn()=>null);
    $finish($job);
    preparedReplyCheck('unchanged question may arrive late without reopening',
        $probe($early)['draft_suggestion']!==null && $probe($key)===$detail($original) && !isset($detail($original)['ghost_binding']));
    $pdo->mutate("UPDATE messages SET text='Другой город' WHERE id=2");
    $next=ManagerAutomaticDraftService::request(101,2);
    $updated=[['id'=>2,'text'=>'Другой город']];
    $newKey=$detail($updated)['ghost_binding']??'';
    preparedReplyCheck('edit during detail cannot bind the old transcript to a new attempt', $detail($original)===$empty);
    preparedReplyCheck('same-ID edit rejects the previous pending screen',
        $newKey!=='' && $key!==$newKey && $probe($key)===$changed && $probe($early)===$changed);
    $finish($next);
    $start=count($pdo->executed);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('old screen never loads replacement text, even when already ready',
        $probe($key)===$changed && $probe($early)===$changed && $pdo->cacheWrites===$writes
        && !array_filter(array_slice($pdo->executed,$start),'preparedReplyHistoryRead'));
    preparedReplyCheck('edit during detail also withholds an already-ready replacement', $detail($original)===$empty);
    preparedReplyCheck('fresh screen can receive the replacement', $probe($newKey)['draft_suggestion']!==null);
}

function preparedReplyLatePending(): void
{
    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo,3700);
    $status=static fn(int $owner=1,int $latest=2)=>ManagerAutomaticDraftService::suggestionStatus(101,$owner,$latest);
    $empty=['draft_suggestion'=>null,'ghost_pending'=>false];
    $pending=['draft_suggestion'=>null,'ghost_pending'=>true];
    preparedReplyCheck('old inbound alone cannot start polling',$status()===$empty);
    $job=ManagerAutomaticDraftService::request(101,2);
    $writes=$pdo->cacheWrites;
    $start=count($pdo->executed);
    preparedReplyCheck('a new job for an older question can reach its already open editor',$status()===$pending);
    $reads=array_slice($pdo->executed,$start);
    $jobReads=array_filter($reads,static fn(string $sql):bool=>str_contains($sql,'FROM manager_prepared_replies'));
    preparedReplyCheck('a pending probe reads version and state together without history or proposal',
        count($jobReads)===1 && !array_filter($reads,'preparedReplyHistoryRead')
        && !str_contains(implode(' ',$jobReads),'proposal_json') && !str_contains(implode(' ',$jobReads),'SELECT *'));
    preparedReplyCheck('assigned pending probe verifies the latest message, owner and policy in one query',
        count(array_filter($reads,static fn($sql)=>str_contains($sql,'FROM conversations')
            ||str_contains($sql,'JOIN conversations')||str_contains($sql,'manager_personal_workspace_states')))===1);
    $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
    $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
    $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
    preparedReplyCheck('a pause takes effect on the next assigned probe',$status()===$empty);
    $enabled=ManagerPreparationPolicy::apply($policy,['scope'=>'all','enabled'=>true]);
    $state=$pdo->quote(json_encode(['ai_preparation'=>$enabled],JSON_THROW_ON_ERROR));
    $pdo->mutate("UPDATE manager_personal_workspace_states SET state_json=$state WHERE manager_id=1");
    preparedReplyCheck('resuming under a new policy cannot revive an old assigned hint',$status()===$empty);
    $pdo->mutate('DELETE FROM manager_personal_workspace_states WHERE manager_id=1');
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Клик','2026-10-19 10:02:00','max','{\"type\":\"callback\"}','synthetic','synthetic')");
    preparedReplyCheck('an old screen cannot poll through a new service message',$status()===$empty);
    $pdo->mutate('DELETE FROM messages WHERE id=3');
    $pdo->mutate('UPDATE conversations SET manager_id=3 WHERE id=101');
    preparedReplyCheck('an old assigned probe cannot follow reassignment',$status()===$empty);
    $pdo->mutate('UPDATE conversations SET manager_id=1 WHERE id=101');
    preparedReplyCheck('the same pending job is still visible to the authorized owner',$status()===$pending);
    preparedReplyCheck('old input polling is owner and screen specific and has no writes',
        $status(2)===$empty && $status(1,1)===$empty && $pdo->cacheWrites===$writes);
    $at=time()-90;
    $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',$at)
        ."',expires_at='".gmdate('Y-m-d H:i:s',$at+3600)."'");
    preparedReplyCheck('queued work alone does not keep a poll open indefinitely',$status()===$empty);
    $answer=static function()use($status,$pending):array{
        preparedReplyCheck('a fresh claim reopens the bounded poll for an old queue entry',$status()===$pending);
        return ['next_action'=>'clarify','draft'=>'Какой курорт рассматриваете?'];
    };
    $run=ManagerAutomaticDraftService::run($job,true,$answer,static fn()=>null);
    $ready=$status();
    preparedReplyCheck('late worker completion reaches the same screen without another job',
        $run['calls']===1 && $ready['ghost_pending']===false
        && ($ready['draft_suggestion']['draft']??null)==='Какой курорт рассматриваете?');
    $pdo->mutate("UPDATE messages SET text='Другая поездка' WHERE id=2");
    preparedReplyCheck('old server clocks cannot start a probe for an unrelated edit',$status()===$empty);
    $next=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('a new same-ID job for an old question gets its own poll',$next!==$job&&$status()===$pending);
    $pdo->mutate("UPDATE messages SET text='Третья поездка' WHERE id=2");
    preparedReplyCheck('pending clock does not cross an in-place edit',$status()===$empty);
    $pdo->mutate("UPDATE messages SET text='Другая поездка' WHERE id=2");
    ManagerPreparedReplyService::retireAutomatic($next);
    preparedReplyCheck('retiring the exact fresh job stops polling immediately',$status()===$empty);
    preparedReplyShiftInboundClock($pdo);
    preparedReplyCheck('fresh edit can await a successor before enqueue for the owner only',
        $status()===$pending && $status(2)===$empty);
    $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
    $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
    $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
    preparedReplyCheck('disabled preparation suppresses the pre-enqueue hint',$status()===$empty);
}

function preparedReplyContinuation(): void
{
    foreach(['edit'=>2,'unchanged'=>2,'opening'=>0,'mismatched'=>1] as $phase=>$message){
        $pdo=preparedReplyFixture('max');
        $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
        $sent=[];
        $send=static function(...$args)use(&$sent){$sent[]=$args;};
        $fail=static fn()=>null;
        $job=ManagerAutomaticDraftService::request(101,2);
        ManagerAutomaticDraftService::run($job,true,$fail,$fail,['event',ManagerGhostTriggerLatency::now()],$send);
        $retry=ManagerAutomaticDraftService::request(101,2);
        preparedReplyCheck("$phase starts with one exact waiting retry",$sent===[[101,2]]&&$retry!==$job);
        $sent=[];
        $respond=static function()use($pdo,$phase){
            if($phase==='unchanged')return null;
            $pdo->mutate("UPDATE messages SET text='Вылет из Казани' WHERE id=2");
            return ['next_action'=>'clarify','draft'=>'Откуда вылет?'];
        };
        $result=ManagerAutomaticDraftService::run($retry,true,$respond,$fail,null,$send,$message);
        $head=ManagerPreparedReplyService::automaticJobId(101,2);
        if($phase!=='edit'){
            preparedReplyCheck("$phase cannot spend an additional attempt",
                $sent===[]&&$head===$retry&&$result['state']===($phase==='unchanged'?'failed':'stale'));
            continue;
        }
        preparedReplyCheck('an edited question replaces the untraced retry before cron',
            $result['state']==='stale'&&$head!==$retry&&$sent===[[101,2]]
            &&ManagerPreparedReplyService::automaticCurrent($head));
        $fresh=ManagerAutomaticDraftService::run($head,true,static fn()=>['next_action'=>'clarify','draft'=>'Сколько ночей?'],$fail,null,$send,2);
        $pass=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        preparedReplyCheck('the replacement completes once without another dispatch',
            $fresh['state']==='ready'&&$fresh['calls']===1&&$sent===[[101,2]]&&($pass['queue']['inserted']??null)===0);
    }

    // Exercise both workers, not just the subsequent handoff. A second
    // webhook can already have queued its job while the first holds the lock.
    $pdo=preparedReplyFixture('telegram');
    $first=ManagerAutomaticDraftService::request(101,2);
    $second=$blocked=null;
    $sent=[];
    $send=static function(...$args)use(&$sent){$sent[]=$args;};
    $unexpected=static fn()=>throw new LogicException('unexpected inference');
    $event=static fn()=>['event',ManagerGhostTriggerLatency::now()];
    $older=ManagerAutomaticDraftService::run($first,true,
        static function()use($pdo,&$second,&$blocked,$event,$send,$unexpected){
            $at=gmdate('Y-m-d H:i:s',time()-5);
            $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Теперь на троих','$at','telegram',NULL,'synthetic','synthetic')");
            $second=ManagerAutomaticDraftService::request(101,3);
            $blocked=ManagerAutomaticDraftService::run($second,true,$unexpected,$unexpected,$event(),$send);
            return ['next_action'=>'clarify','draft'=>'На какие даты ищем тур для двоих?'];
        },$unexpected,$event(),$send);
    preparedReplyCheck('a busy assigned Telegram event defers to exactly one current continuation',
        $older['state']==='stale'&&$older['calls']===1&&$blocked['state']==='skipped'&&$blocked['calls']===0
        &&$sent===[[101,3]]&&ManagerPreparedReplyService::automaticJobId(101,3)===$second
        &&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    $latest=ManagerAutomaticDraftService::run($second,true,
        static fn()=>['next_action'=>'clarify','draft'=>'На какие даты ищем тур на троих?'],$unexpected,null,$send,3);
    $again=ManagerAutomaticDraftService::run($second,true,$unexpected,$unexpected,null,$send,3);
    preparedReplyCheck('the latest Telegram answer survives duplicate delivery without a second inference',
        $latest['state']==='ready'&&$latest['calls']===1&&$again['calls']===0&&$sent===[[101,3]]
        &&(ManagerAutomaticDraftService::suggestion(101,1,3)['draft']??null)==='На какие даты ищем тур на троих?');

    // A second question arrived during generation. The original worker
    // hands off its exact ID after the competing webhook missed the lock.
    $pdo=preparedReplyFixture('max');
    $job=ManagerAutomaticDraftService::request(101,2);
    $sent=[];
    $send=static function(...$args)use(&$sent){$sent[]=$args;};
    $fail=static fn()=>null;
    $handoff=ManagerAutomaticDraftService::run($job,true,static function()use($pdo){
        $at=gmdate('Y-m-d H:i:s',time()-5);
        $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Вылет из Казани','$at','max',NULL,'synthetic','synthetic')");
        return ['next_action'=>'clarify','draft'=>'Откуда вылет?'];
    },$fail,['event',ManagerGhostTriggerLatency::now()],$send);
    preparedReplyCheck('a newer question receives one exact continuation',
        $handoff['state']==='stale'&&$sent===[[101,3]]);
    $next=ManagerAutomaticDraftService::request(101,3);
    $answer=static fn()=>['next_action'=>'clarify','draft'=>'Сколько ночей?'];
    $one=ManagerPreparedReplyService::tryAutomaticSlot();
    $two=ManagerPreparedReplyService::tryAutomaticSlot();
    try{
        $reads=0;
        $pdo->beforeQuietGate=static function()use(&$reads,$two):void{
            if(++$reads===2)ManagerPreparedReplyService::releaseAutomaticSlot($two);
        };
        foreach([0,2] as $other){
            $reads=0;
            $blocked=ManagerAutomaticDraftService::run($next,true,$answer,$fail,null,$send,$other);
            preparedReplyCheck("opening or mismatched ID $other cannot wait for a slot",
                $blocked['state']==='skipped'&&$reads===1&&$blocked['calls']===0);
        }
        $reads=0;
        $result=ManagerAutomaticDraftService::run($next,true,$answer,$fail,null,$send,3);
        preparedReplyCheck('the exact continuation retries a busy slot before claiming once',
            $result['state']==='ready'&&$result['calls']===1&&$reads===2&&$sent===[[101,3]]
            &&(ManagerAutomaticDraftService::suggestion(101,1,3)['draft']??null)==='Сколько ночей?');
    }finally{
        $pdo->beforeQuietGate=null;
        ManagerPreparedReplyService::releaseAutomaticSlot($one);
        if($reads<2)ManagerPreparedReplyService::releaseAutomaticSlot($two);
    }
}

function preparedReplyDisabledCollector(): void
{
    foreach(['all','conversation','queue'] as $scope){
        $pdo=preparedReplyFixture('max');
        $pdo->preferenceWrites=true;
        $queue=$scope==='queue';
        if($queue)$pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager' WHERE id=101");
        $set=static function(bool $enabled)use($scope,$queue):void{
            $actor=$queue?2:1;
            $input=['scope'=>$queue?'all':$scope,'enabled'=>$enabled,
                'expected_version'=>ManagerPersonalWorkspaceService::snapshot($actor)['version'],
                'operation_id'=>'disabled-collector-'.$scope.'-'.(int)$enabled];
            if($scope==='conversation')$input['conversation_id']=101;
            if($queue)$input['expected_queue_version']=ManagerPersonalWorkspaceService::queuePolicy($actor)['queue_policy']['version'];
            $result=ManagerPersonalWorkspaceService::mutate($actor,$queue?'queue_preparation_policy':'preparation_policy',$input);
            if(empty($result['ok']))throw new RuntimeException('FAIL setting collector policy');
        };
        $page=ManagerDraftPilotCollector::collect($pdo,[1],includeUnassigned:true,selection:['lane'=>'fresh','automatic'=>true,'after_id'=>0]);
        $set(false);
        $late=ManagerPreparedReplyService::enqueue($page['conversations'],true,true);
        preparedReplyCheck("$scope revocation after capture blocks a late enqueue",
            $page['exported_count']===1&&$late['inserted']===0&&$late['skipped']===1);
        $pdo->executed=[];
        $off=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        preparedReplyCheck("$scope disabled automatic preparation skips history and export",
            ($off['candidate_count']??null)===1&&$off['exported_count']===0&&$off['queue']['inserted']===0
            &&!array_filter($pdo->executed,'preparedReplyHistoryRead'));
        $set(true);
        $on=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        preparedReplyCheck("$scope re-enabled preparation uses the new authorization",
            ($on['queue']['inserted']??null)===1&&!$pdo->sourceWriteAttempts);
    }
}

function preparedReplyWaitingRefresh(): void
{
    require_once dirname(__DIR__).'/services/Manager3ConversationSnapshot.php';
    $quote=static fn()=>['next_action'=>'clarify','draft'=>'Вчера цена была 85 000 ₽. Проверю стоимость на сегодня.'];
    $collect=static fn()=>ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    foreach(['same','earlier edit','new attachment','retake','failed replacement'] as $case){
        $pdo=preparedReplyFixture('max');
        $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL;
            ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101;
            UPDATE messages SET text='Вылет из Москвы',sender_type='customer',direction='inbound' WHERE id=1;
            UPDATE messages SET text='Вчера видел тур за 85 000 ₽. Сколько он стоит сегодня?' WHERE id=2");
        if(PreparedReplyPdo::$mysqlFixture)$pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
        preparedReplyShiftInboundClock($pdo,7500);
        $age=static function(string $job,int $seconds)use($pdo):void{
            $t=time()-$seconds;
            $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',$t-2)
                ."',worker_started_at='".gmdate('Y-m-d H:i:s',$t-1)."',prepared_at='".gmdate('Y-m-d H:i:s',$t)
                ."',expires_at='".gmdate('Y-m-d H:i:s',$t+ManagerPreparedReplyService::TTL_SECONDS)."' WHERE job_id='$job'");
        };
        $waiting=ManagerAutomaticDraftService::request(101,2);
        $before=ManagerAutomaticDraftService::run($waiting,true,$quote,static fn()=>null);
        $age($waiting,7400);
        $pdo->guard=false;
        try{
            $pdo->beginTransaction();
            $pdo->exec("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
            ConversationControlService::event(101,'manager_taken','manager',1);
            ManagerPreparedReplyService::recordWaitingTake($pdo,101,1);
            $pdo->commit();
        }finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->guard=true;}
        if($case==='earlier edit')$pdo->mutate("UPDATE messages SET text='Вылет из Казани' WHERE id=1");
        $pass=$collect();
        $owned=ManagerPreparedReplyService::automaticJobId(101,2);
        preparedReplyCheck("$case gives the new owner one automatic replacement before any editor opens",
            $before['state']==='ready' && $before['calls']===1 && $owned!==$waiting && $pass['queue']['inserted']===1);
        if($case==='failed replacement'){
            $fail=static fn()=>null;
            $failure=ManagerAutomaticDraftService::run($owned,true,$fail,$fail);
            preparedReplyCheck('a waiting success does not consume the retry of two failed providers',
                $failure['calls']===2 && $collect()['queue']['inserted']===1);
            continue;
        }
        $result=ManagerAutomaticDraftService::run($owned,true,$quote,static fn()=>null);
        preparedReplyCheck("$case only the fresh replacement is available on first open",
            $result['calls']===1 && (ManagerAutomaticDraftService::suggestion(101,1,2)['ghost_version']??null)
                ===ManagerAutomaticDraftService::ghostVersion($owned));
        $age($owned,3700);
        if($case==='new attachment')$pdo->mutate("UPDATE messages SET metadata_json='{\"attachments\":[{\"type\":\"photo\"}]}' WHERE id=1");
        if($case==='retake'){
            $pdo->guard=false;
            try{ConversationControlService::event(101,'manager_taken','manager',1);}finally{$pdo->guard=true;}
        }
        $writes=$pdo->cacheWrites;
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>2);
        preparedReplyCheck("$case both screens withhold the old price without creating work",
            ManagerAutomaticDraftService::requestFromOpen(101,1,preparedReplySnapshot())['preparation_state']==='unavailable'
            && ManagerAutomaticDraftService::suggestion(101,1,2)===null && !empty($m3['ok'])
            && !isset($m3['ghost_audit']['draft']) && $pdo->cacheWrites===$writes);
        $expected=(int)($case!=='same');
        $again=$collect();
        preparedReplyCheck("$case the collector counts a waiting refresh only for the unchanged take",
            $again['exported_count']===$expected && $again['queue']['inserted']===$expected);
        if(!$expected){
            $direct=ManagerPreparedReplyService::enqueue([preparedReplyRow(preparedReplySnapshot())],true,true);
            preparedReplyCheck('direct enqueue independently preserves the expired replacement and its budget',
                $direct['inserted']===0 && $direct['job_ids']===[$owned] && $collect()['exported_count']===0
                && ManagerPreparedReplyService::automaticJobId(101,2)===$owned && !$pdo->sourceWriteAttempts);
        }
    }
}

function preparedReplyTransferRetries(): void
{
    $pdo=preparedReplyFixture('max');
    $pdo->mutate("UPDATE managers SET role='manager' WHERE id=2");
    $fail=static fn()=>null;
    // Interleave the two owners before either has used both attempts.
    foreach([1,2,1,2,1,2] as $step=>$owner){
        $pdo->mutate("UPDATE conversations SET manager_id=$owner WHERE id=101");
        $start=count($pdo->executed);
        $pass=ManagerPreparedReplyService::collectAndEnqueue([1,2],automatic:true);
        $jobs=ManagerPreparedReplyService::pending(automatic:true)['jobs'];
        $expected=$step<4?1:0;
        if(!$expected){
            $captures=array_filter(array_slice($pdo->executed,$start),static fn(string $sql):bool=>
                str_contains($sql,'SELECT id,direction,sender_type,text,created_at,metadata_json FROM messages'));
            preparedReplyCheck("exhausted owner $owner needs one capture and no export after rotation",
                ($pass['exported_count']??null)===0&&count($captures)===1);
        }
        preparedReplyCheck("owner rotation respects the retry budget per unchanged revision $step",
            ($pass['queue']['inserted']??null)===$expected && count($jobs)===$expected);
        foreach($jobs as $row){
            preparedReplyCheck("both providers fail on an allowed attempt $step",
                ManagerAutomaticDraftService::run($row['job_id'],true,$fail,$fail)['calls']===2);
        }
    }
    $pdo->mutate("UPDATE messages SET text='Другая поездка' WHERE id=1");
    $pass=ManagerPreparedReplyService::collectAndEnqueue([1,2],automatic:true);
    preparedReplyCheck('earlier edit after transfers has a fresh budget for the new revision',
        ($pass['queue']['inserted']??null)===1 && !$pdo->sourceWriteAttempts);
}

function preparedReplyLateClarifications(): void
{
    require_once dirname(__DIR__).'/services/Manager3ConversationSnapshot.php';
    $cases=[
        'greeting'=>['Здравствуйте! Какие даты вылета вам подходят?',true],
        'infinitive'=>['Когда хотите вылететь?',true],
        'trip availability question'=>['В какие даты вы готовы отправиться в поездку?',true],
        'trip planning question'=>['На какие даты планируете отдых?',true],
        'dated commitment'=>['В какие даты вы готовы отправиться в поездку? Завтра забронирую.',false],
        'departure availability'=>['В какие даты вы готовы вылететь? Есть места?',false],
        'dated price'=>['На какие даты планируете поездку? Цена осталась прежней?',false],
        'meal preference'=>['Подскажите, пожалуйста, какой тип питания вы предпочитаете?',true],
        'hotel preference'=>['Есть ли у вас пожелания по отелю?',true],
        'destination and dates'=>["Здравствуйте! Какое направление рассматриваете?\nКакие даты вам удобны?",true],
        'room request'=>['Какие пожелания по размещению?',true],
        'group and ages'=>['Подскажите, пожалуйста, сколько взрослых и детей поедет? Если с детьми, сколько им будет лет на момент поездки?',true],
        'family trip'=>["Здравствуйте! Из какого города вам удобно вылетать?\nБудут ли с вами дети? Если да, сколько им лет?",true],
        'three preferences'=>['Откуда вылет? На сколько ночей планируете отдых? Есть ли у вас пожелания по отелю и питанию?',true],
        'party and departure'=>['Уточните, пожалуйста, из какого города планируете вылет и на сколько ночей? Сколько человек поедет?',true],
        'three short questions'=>['Откуда вылет? Сколько взрослых? Сколько лет детям?',true],
        'selection preference'=>['Какой тип питания вы предпочитаете?',true,'prepare_selection'],
        'offer departure'=>['Из какого города вам удобно вылетать?',true,'check_offer'],
        'answer resort'=>['Какой курорт вы рассматриваете?',true,'answer_question'],
        'selection loose words'=>['Есть вылет?',false,'prepare_selection'],
        'offer mixed loose'=>['Какие пожелания по отелю? Есть вылет?',false,'check_offer'],
        'offer old price'=>['Откуда вылет? Подходит цена сто тысяч?',false,'check_offer'],
        'answer relative date'=>['Какой курорт вы рассматриваете? Завтра вылет?',false,'answer_question'],
        'selection availability'=>['Откуда вылет? Остались места?',false,'prepare_selection'],
        'late price'=>['Откуда вылет? Сколько взрослых? Цена сто тысяч подходит?',false],
        'late relative date'=>['Откуда вылет? Сколько взрослых? Завтра вылет?',false],
        'late absolute date'=>['Откуда вылет? Сколько взрослых? Вылет 12 июля?',false],
        'late commitment'=>['Откуда вылет? Сколько взрослых? Забронирую номер.',false],
        'late conditions'=>['Откуда вылет? Сколько взрослых? Трансфер уже включён?',false],
        'late availability'=>['Откуда вылет? Сколько взрослых? Есть вылет?',false],
        'early assertion'=>['Места остались. Будут ли с вами дети? Если да, сколько им лет?',false],
        'mixed unsafe clause'=>['Есть вылет? Сколько человек поедет?',false],
        'mixed loose third'=>['Вылет есть? Сколько взрослых? Сколько лет детям?',false],
        'tail after triple'=>['Откуда вылет? Сколько взрослых? Сколько лет детям? Уточню.',false],
        'meal inclusion'=>['Какой тип питания включён в стоимость?',false],
        'unverified rooms'=>['Какие пожелания по отелю? Есть свободные номера?',false],
        'invented term'=>['Какой тип питания вы предпочитаете? Трансфер включён?',false],
        'hotel with price'=>['Какие пожелания по отелю? Подходит цена сто тысяч?',false],
        'two questions'=>["Из какого города планируете вылет?\nСколько лет детям на момент поездки?",true],
        'relative date'=>['Здравствуйте! Какие даты вам подходят? Завтра вылет?',false],
        'availability'=>['Откуда вылет? Остались места?',false],
        'amount'=>['Какие даты вам подходят? Бюджет 120 000 ₽?',false],
        'promise'=>['Здравствуйте! Проверю наличие. Какие даты вам подходят?',false],
    ];
    foreach(['prepare_selection','check_offer','answer_question'] as $action){
        foreach([
            'dates'=>'Какие даты вам подходят?',
            'trip dates'=>'Подскажите, в какие даты готовы вылететь?',
            'departure and dates'=>'Откуда вылет? Какие даты вам подходят?',
            'city and dates'=>'Подскажите, пожалуйста, из какого города планируете вылет и на какие даты?',
            'ages at travel'=>'Сколько лет детям на момент поездки?',
        ] as $case=>$text)$cases["$action $case"]=[$text,true,$action];
        $cases["$action dates with availability"]=['Какие даты вам подходят? Есть вылет?',false,$action];
        $cases["$action dated departure"]=['Из какого города планируете вылет и на какие даты? Вылет завтра?',false,$action];
    }
    foreach($cases as $case=>$example){
        [$text,$reusable]=$example;
        $action=$example[2]??'clarify';
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32)");
        preparedReplyShiftInboundClock($pdo,3720);
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>$action,'draft'=>$text]);
        $saved=$pdo->query("SELECT proposal_json FROM manager_prepared_replies WHERE job_id='$job'")->fetchColumn();
        preparedReplyCheck("$case fixture has a complete ready reply before any editor read",
            $run['state']==='ready' && json_decode($saved,true,16,JSON_THROW_ON_ERROR)['draft']===$text);
        $then=time()-3700;
        $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',$then-1)
            ."',prepared_at='".gmdate('Y-m-d H:i:s',$then)."',expires_at='".gmdate('Y-m-d H:i:s',$then+ManagerPreparedReplyService::TTL_SECONDS)."' WHERE job_id='$job'");
        $writes=$pdo->cacheWrites;
        $m2=ManagerAutomaticDraftService::suggestion(101,1,2);
        $m3=Manager3ConversationSnapshot::read(101,static fn():int=>2);
        $expected=$reusable?$text:null;
        preparedReplyCheck("$case after an hour respects freshness on both surfaces without writes",
            ($m2['draft']??null)===$expected && !empty($m3['ok']) && ($m3['ghost_audit']['draft']??null)===$expected
            && $writes===$pdo->cacheWrites && !$pdo->sourceWriteAttempts);
        if(!$reusable)continue;
        $batch=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        preparedReplyCheck("$case stays on the original job without an hourly replacement",
            $m2['next_action']===$action && ($batch['queue']['inserted']??null)===0
            && ManagerPreparedReplyService::automaticJobId(101,2)===$job
            && ManagerAutomaticDraftService::requestFromOpen(101,1,preparedReplySnapshot())['preparation_state']==='ready');
        $pdo->mutate("UPDATE messages SET text='Новые условия.' WHERE id=2");
        preparedReplyCheck("$case expires on a same-ID edit",
            ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    }
}

function preparedReplySolAutomatic(): void
{
    $auditFixture=static function(string $channel='telegram'): PreparedReplyPdo {
        $pdo=preparedReplyFixture($channel);
        $pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
            ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
            UPDATE managers SET login='Manager' WHERE id=2");
        return $pdo;
    };
    $pdo=$auditFixture();
    preparedReplyShiftInboundClock($pdo);
    $before=preparedReplySourceState($pdo);
    $job=ManagerAutomaticDraftService::request(101,2);
    $queries=count($pdo->executed);
    $repeated=ManagerAutomaticDraftService::request(101,2);
    $reads=array_slice($pdo->executed,$queries);
    preparedReplyCheck('a repeated automatic request reuses the canonical job before reading transcript history',
        is_string($job)&&$repeated===$job&&!array_filter($reads,'preparedReplyHistoryRead'));
    preparedReplyCheck('a duplicate inbound resolves the current revision and reads its job in one statement',
        count(array_filter($reads,static fn(string $sql):bool=>str_contains($sql,'FROM manager_prepared_replies')))===1);
    $cron=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    preparedReplyCheck('Telegram recording clock admits inbound and cron with one private job',
        is_string($job)&&$job===ManagerAutomaticDraftService::request(101,2)
        && ($cron['candidate_count']??0)===1&&($cron['queue']['inserted']??null)===0
        && ManagerPreparedReplyService::pending()['jobs']===[]
        && ManagerPreparedReplyService::pending(automatic:true)['jobs'][0]['job_id']===$job);

    $auditor=ManagerAiDraftContextService::viewerSnapshot(101,2);
    preparedReplyCheck('audit ignores pending jobs',ManagerAutomaticDraftService::auditSuggestion(101,$auditor)===null);
    $calls=0;
    $fastInstructions='';
    $workerStart=count($pdo->executed);$workerReads=[];
    $sol=static function(string $instructions,array $context,array $images,bool $fast) use (&$calls,&$fastInstructions,$pdo,$workerStart,&$workerReads):array {
        ++$calls;
        $workerReads=array_slice($pdo->executed,$workerStart);
        $wire=ManagerDraftClient::automaticBody($instructions,$context,$images,$fast);
        $fastInstructions=$wire['input'][0]['content'][0]['text'].$wire['input'][1]['content'][0]['text'];
        preparedReplyCheck('fast rules follow the shared and contextual instructions exactly once',
            $wire['input'][1]['role']==='developer'
            &&!str_contains($instructions,ManagerDraftClient::AUTOMATIC_FAST_SUFFIX)
            &&$fastInstructions===$instructions.ManagerDraftClient::AUTOMATIC_FAST_SUFFIX);
        preparedReplyCheck('fast Sol has stable prompt prefix, low reasoning and no rationale schema',
            $fast&&$wire['model']==='gpt-6.2-sol'&&$wire['reasoning']['effort']==='low'
            &&$wire['max_output_tokens']===240
            &&str_starts_with($wire['input'][0]['content'][0]['text'],ManagerAiDraftService::instructions())
            &&array_keys($wire['text']['format']['schema']['properties'])===['draft','next_action']);
        return ['next_action'=>'clarify','draft'=>'Подскажите, из какого города планируете вылет?'];
    };
    $run=ManagerAutomaticDraftService::run($job,true,$sol);
    $afterSol=array_slice($pdo->executed,$workerStart+count($workerReads));
    preparedReplyCheck('automatic completion captures full history once after Sol for the final revision check',
        $run['state']==='ready'&&count(array_filter($afterSol,'preparedReplyHistoryRead'))===1);
    preparedReplyCheck('worker rechecks ownership and policy with both job reads before Sol',
        count(array_filter($workerReads,static fn(string $sql):bool=>str_contains($sql,'AS policy_current_owner')))===2
        &&!array_filter($workerReads,static fn(string $sql):bool=>str_starts_with($sql,'SELECT state_json FROM manager_personal_workspace_states')));
    $duplicate=ManagerAutomaticDraftService::run($job,true,$sol);
    $readsBefore=count($pdo->executed);
    $ready=ManagerAutomaticDraftService::suggestion(101,1,2);
    $reads=array_slice($pdo->executed,$readsBefore);
    $historyReads=count(array_filter($reads,'preparedReplyHistoryRead'));
    preparedReplyCheck('owned ready suggestion captures history once before and once after the cache read', $historyReads===2);
    preparedReplyCheck('owned ready suggestion loads project memberships only inside the two authorized snapshots',
        count(array_filter($reads,static fn(string $sql):bool=>str_contains($sql,'LEFT JOIN manager_regional_access ra')
            && str_contains($sql,'FROM projects p JOIN manager_projects mp')))===2);
    $policyReads=count(array_filter($reads,static fn(string $sql):bool=>str_starts_with($sql,'SELECT state_json FROM manager_personal_workspace_states')));
    preparedReplyCheck('owned suggestion checks personal policy once on each side of the cache read',$policyReads===2);
    preparedReplyCheck('only one call and authorized opening gets the current draft',
        $run['state']==='ready'&&$duplicate['calls']===0&&$calls===1
        &&$ready['state']==='ready'&&$ready['last_tourist_message_id']===2
        &&ManagerAutomaticDraftService::suggestion(101,3,2)===null
        &&preparedReplySourceState($pdo)===$before);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('passive observer gets exactly the assigned current Ghost without recording use',
        ManagerAutomaticDraftService::auditSuggestion(101,$auditor)===$ready
        &&ManagerAutomaticDraftService::auditSuggestion(101,ManagerAiDraftContextService::viewerSnapshot(101,3))===null
        &&ManagerAutomaticDraftService::suggestion(101,2,2)===null
        &&$writes===$pdo->cacheWrites&&preparedReplySourceState($pdo)===$before);

    require_once dirname(__DIR__).'/services/ManagerQwenShadowBaselineReader.php';
    $pdo->mutate('CREATE TEMPORARY TABLE manager_ai_draft_inputs(draft_id CHAR(32) PRIMARY KEY,input_json TEXT,input_sha256 CHAR(64))');
    $baseline=(new ManagerQwenShadowBaselineReader($pdo,'all'))->next(static fn(array $candidate):bool=>false,time());
    preparedReplyCheck('scheduled Qwen skips native Sol while the private input receipt remains linked',
        $baseline===null&&ManagerPreparedInputService::linked($pdo,$job)!==null);
    $query=$pdo->prepare('SELECT job_id AS preparation_job_id,project_key,conversation_id,latest_message_id,instruction_revision,proposal_json FROM manager_prepared_replies WHERE job_id=?');
    $query->execute([$job]);
    $receipt=ManagerPreparedInputService::read($pdo,$query->fetch(PDO::FETCH_ASSOC));
    preparedReplyCheck('historical Ghost input retains the exact developer instructions used for this answer',
        ($receipt['prepared_packet']['instructions']??null)===$fastInstructions);
    $originalText=$pdo->query('SELECT text FROM messages WHERE id=2')->fetchColumn();
    $pdo->mutate("UPDATE messages SET text='Другая дата.' WHERE id=2");
    preparedReplyCheck('audit ignores a stale proposal after an edit with the same message id',
        ManagerAutomaticDraftService::auditSuggestion(101,$auditor)===null);

    $changed=ManagerAutomaticDraftService::request(101,2);
    $beforeReplay=count($pdo->executed);
    $replayed=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('a duplicate edit selects its immutable successor without a second job lookup',
        $replayed===$changed&&count(array_filter(array_slice($pdo->executed,$beforeReplay),
            static fn(string $sql):bool=>str_contains($sql,'FROM manager_prepared_replies')))===1);
    preparedReplyCheck('same-ID edit gets one fresh task without overwriting the former receipt',
        is_string($changed)&&$changed!==$job
        &&ManagerAutomaticDraftService::run($job,true,$sol)['calls']===0
        &&ManagerPreparedInputService::linked($pdo,$job)!==null);
    $answer=static fn():array=>['next_action'=>'clarify','draft'=>'Откуда вылет?'];
    preparedReplyCheck('only the current revision can be displayed after an in-place edit',
        ManagerAutomaticDraftService::run($changed,true,$answer)['state']==='ready'
        &&(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Откуда вылет?'
        &&ManagerAutomaticDraftService::request(101,2)===$changed);
    require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
    $current=ManagerAutomaticDraftService::suggestionStatus(101,1,2)['draft_suggestion'];
    $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
        $pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
    $pdo->guard=false;
    try {
        $receipt=['message_id'=>2,'via'=>'open','version'=>$current['ghost_version'],'ignored'=>'discard'];
        $received=static fn()=> $pdo->query("SELECT actor_id,payload_json FROM conversation_events
            WHERE event_type='manager_ghost_received'")->fetchAll(PDO::FETCH_ASSOC);
        ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['version'=>$ready['ghost_version']]+$receipt);
        ManagerGhostTextTelemetry::receivedOnRead(101,2,2,$receipt);
        ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['via'=>'other']+$receipt);
        preparedReplyCheck('a stale version, foreign reader or unsupported route cannot claim receipt',$received()===[]);
        if(PreparedReplyPdo::$mysqlFixture){
            $conversation=ManagerConversationService::visibleConversation(101,1);
            $read=ManagerReadService::snapshot(1,$conversation);
            $ack=ManagerReadService::acknowledge(1,101,[2],$read['context'],$receipt);
            ManagerReadService::acknowledge(1,101,[2],$read['context'],$receipt);
            preparedReplyCheck('native acknowledgement advances exactly once with optional Ghost metadata',
                ($ack['read_state']['last_read_message_id']??0)===2);
        }else ManagerGhostTextTelemetry::receivedOnRead(101,1,2,$receipt);
        $receivedRows=$received();
        $payload=json_decode($receivedRows[0]['payload_json']??'{}',true);
        preparedReplyCheck('one source read records only the job, receipt path and server clocks',
            count($receivedRows)===1&&$receivedRows[0]['actor_id']===null
            &&is_int($payload['read_ack_ms']??null)
            &&array_diff_key($payload,['_recorded_clock'=>true,'read_ack_ms'=>true])===['job_id'=>$changed,'delivery_via'=>'open']
            &&ConversationRecordClock::read($receivedRows[0]['payload_json'])!==null);
        preparedReplyCheck('a late display from the previous revision cannot count for its successor',
            !ManagerGhostTextTelemetry::record(101,1,2,'shown',$ready['ghost_version'])
            &&!ManagerGhostTextTelemetry::record(101,1,2,'shown')
            &&!ManagerGhostTextTelemetry::record(101,1,2,'accepted',$current['ghost_version']));
        $delivery=['via'=>'status','to_visible_ms'=>23,'unexpected'=>'discard'];
        preparedReplyCheck('an opaque version binds display, acceptance and edits to only the current job',
            $current['ghost_version']!==$ready['ghost_version'] && $current['ghost_version']!==$changed
            &&ManagerGhostTextTelemetry::record(101,1,2,'shown',$current['ghost_version'],$delivery)
            &&ManagerGhostTextTelemetry::record(101,1,2,'shown',$current['ghost_version'],['via'=>'open','to_visible_ms'=>42])
            &&!ManagerGhostTextTelemetry::record(101,1,2,'accepted',$ready['ghost_version'])
            &&ManagerGhostTextTelemetry::record(101,1,2,'accepted',$current['ghost_version'],$delivery)
            &&!ManagerGhostTextTelemetry::record(101,1,2,'edited',$ready['ghost_version'])
            &&ManagerGhostTextTelemetry::record(101,1,2,'edited',$current['ghost_version']));
        $receipts=$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=101
            AND event_type IN ('manager_ghost_shown','manager_ghost_accepted','manager_ghost_edited')")->fetchAll(PDO::FETCH_COLUMN);
        preparedReplyCheck('no receipt is copied to or from another job',
            array_map(static fn($json)=>json_decode($json,true)['job_id'],$receipts)===[$changed,$changed,$changed]);
        $events=array_map(static fn($json)=>json_decode($json,true),$receipts);
        preparedReplyCheck('only the first display retains bounded browser timing and an allowlisted delivery path',
            array_column($events,'delivery_via')===['status']&&array_column($events,'received_to_visible_ms')===[23]
            &&array_column($events,'unexpected')===[]&&count(array_column($events,'shown_ms'))===1);
        $pdo->exec("DELETE FROM conversation_events WHERE event_type IN ('manager_ghost_shown','manager_ghost_received')");
        ManagerGhostTextTelemetry::receivedOnRead(101,1,2,['via'=>'preview','message_id'=>2,'version'=>$current['ghost_version']]);
        $previewRead=$received();
        $shown=ManagerGhostTextTelemetry::record(101,1,2,'shown',$current['ghost_version'],['via'=>'preview','to_visible_ms'=>17]);
        $previewShown=json_decode($pdo->query("SELECT payload_json FROM conversation_events WHERE event_type='manager_ghost_shown'")->fetchColumn(),true);
        preparedReplyCheck('a verified preview can independently report receipt and visibility',
            count($previewRead)===1 && json_decode($previewRead[0]['payload_json'],true)['delivery_via']==='preview'
            && $shown && $previewShown['delivery_via']==='preview' && $previewShown['received_to_visible_ms']===17);
        foreach([['via'=>'unknown','to_visible_ms'=>2],['via'=>'open','to_visible_ms'=>-1],
            ['via'=>'refresh','to_visible_ms'=>86400001],['via'=>'status','to_visible_ms'=>'1']] as $invalid){
            $pdo->exec("DELETE FROM conversation_events WHERE conversation_id=101 AND event_type='manager_ghost_shown'");
            $recorded=ManagerGhostTextTelemetry::record(101,1,2,'shown',$current['ghost_version'],$invalid);
            $receipt=json_decode($pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=101
                AND event_type='manager_ghost_shown'")->fetchColumn(),true);
            preparedReplyCheck('invalid diagnostic metadata cannot pollute or suppress a genuine display',
                $recorded&&$receipt['job_id']===$changed&&is_int($receipt['shown_ms'])
                &&!array_key_exists('delivery_via',$receipt)&&!array_key_exists('received_to_visible_ms',$receipt));
        }
    } finally { $pdo->guard=true; }
    $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',time()-3700)."', prepared_at='".gmdate('Y-m-d H:i:s',time()-3680)."',expires_at='".gmdate('Y-m-d H:i:s',time()-80)."' WHERE job_id='$changed'");
    preparedReplyCheck('legacy neutral question survives the hour only while the same input is still current',
        (ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Откуда вылет?'
        &&ManagerAutomaticDraftService::requestFromOpen(101,1,ManagerAiDraftContextService::snapshot(101,1))['preparation_state']==='ready');
    $pdo->mutate("UPDATE messages SET text='Летим из Санкт-Петербурга.' WHERE id=2");
    preparedReplyCheck('even a reusable clarification is dropped immediately when the customer edits',
        ManagerAutomaticDraftService::suggestion(101,1,2)===null);

    $pdo->mutate('UPDATE messages SET text='.$pdo->quote($originalText).' WHERE id=2');
    $restored=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    preparedReplyCheck('returning to the original text still supersedes the most recent edited reply',
        ($restored['queue']['inserted']??0)===1
        &&!in_array(ManagerPreparedReplyService::automaticJobId(101,2),[$job,$changed],true));

    $pdo=$auditFixture();
    preparedReplyShiftInboundClock($pdo);
    $pdo->mutate("UPDATE messages SET text='Вчера видел тур за 85 000 ₽. Сколько он стоит сегодня?' WHERE id=2");
    $job=ManagerAutomaticDraftService::request(101,2);
    $dated=static fn():array=>['next_action'=>'clarify','draft'=>'Вчера цена была 85 000 ₽. Проверю стоимость на сегодня.'];
    ManagerAutomaticDraftService::run($job,true,$dated);
    preparedReplyCheck('the explicitly historical quote is available before expiry',
        (ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)===$dated()['draft']);
    $ageQuote=static function(string $id)use($pdo):void{
        $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',time()-3700)."', prepared_at='".gmdate('Y-m-d H:i:s',time()-3680)."',expires_at='".gmdate('Y-m-d H:i:s',time()-80)."' WHERE job_id='$id'");
    };
    $ageQuote($job);
    $snapshot=ManagerAiDraftContextService::snapshot(101,1);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('opening an expired quote leaves the first refresh to the background worker',
        ManagerAutomaticDraftService::requestFromOpen(101,1,$snapshot)['preparation_state']==='unavailable'
        &&$pdo->cacheWrites===$writes&&ManagerPreparedReplyService::automaticJobId(101,2)===$job);
    $batch=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    $refresh=ManagerPreparedReplyService::automaticJobId(101,2);
    preparedReplyCheck('background worker replaces a dated quote before any editor read without reusing its price',
        $refresh!==$job&&($batch['queue']['inserted']??0)===1
        &&ManagerAutomaticDraftService::suggestion(101,1,2)===null
        &&ManagerAutomaticDraftService::run($refresh,true,$dated)['state']==='ready');
    $ageQuote($refresh);
    preparedReplyCheck('the same price cannot cause hourly regeneration',
        (ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['queue']['inserted']??-1)===0
        &&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('opening the aged replacement cannot bypass the retry limit',
        ManagerAutomaticDraftService::requestFromOpen(101,1,$snapshot)['preparation_state']==='unavailable'
        &&$pdo->cacheWrites===$writes&&ManagerPreparedReplyService::automaticJobId(101,2)===$refresh);
    $pdo->mutate("UPDATE messages SET text='Вылет из Москвы.' WHERE id=1");
    $replacement=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    $newContext=ManagerPreparedReplyService::automaticJobId(101,2);
    preparedReplyCheck('the background collector repairs an earlier edit even after the old price reached its retry limit',
        ($replacement['queue']['inserted']??0)===1&&$newContext!==$refresh&&ManagerPreparedReplyService::automaticCurrent($newContext));

    foreach([1,0] as $owner){
        foreach(['text','attachment'] as $edit){
            $pdo=$auditFixture('max');
            if(!$owner)$pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
            $pdo->mutate("UPDATE messages SET text='Вылет из Москвы',sender_type='customer',direction='inbound' WHERE id=1");
            $pdo->mutate("UPDATE messages SET text='Вчера видел тур за 85 000 ₽. Сколько он стоит сегодня?' WHERE id=2");
            $first=ManagerAutomaticDraftService::request(101,2);
            $initial=ManagerAutomaticDraftService::run($first,true,$dated);
            $input=ManagerPreparationEligibility::input($pdo,101);
            if($edit==='text')$pdo->mutate("UPDATE messages SET text='Вылет из Казани' WHERE id=1");
            else $pdo->mutate("UPDATE messages SET metadata_json='{\"attachments\":[{\"type\":\"photo\"}]}' WHERE id=1");
            $label="owner $owner earlier $edit";
            preparedReplyCheck("$label cannot expose the old price with the same final input",
                $initial['state']==='ready'&&$input===ManagerPreparationEligibility::input($pdo,101)
                &&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
            if($owner){
                $writes=$pdo->cacheWrites;
                preparedReplyCheck("$label opening cannot create a replacement or dispatch a worker",
                    ManagerAutomaticDraftService::request(101,reconcile:true)===$first&&$writes===$pdo->cacheWrites);
            }
            $pass=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            $next=ManagerPreparedReplyService::automaticJobId(101,2);
            preparedReplyCheck("$label is recovered by one background pass",
                ($pass['queue']['inserted']??0)===1&&$next!==$first
                &&ManagerAutomaticDraftService::run($next,true,$answer,static fn()=>null)['calls']===1);
            $again=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            $current=ManagerAiDraftContextService::preparationSnapshot(101,$owner);
            preparedReplyCheck("$label stays bound to the fresh context without another export",
                ($again['exported_count']??-1)===0&&ManagerPreparedReplyService::automaticJobId(101,2)===$next
                &&$pdo->query("SELECT context_revision FROM manager_prepared_replies WHERE job_id='$next' AND status='ready'")->fetchColumn()===$current['revision']
                &&(!$owner||(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Откуда вылет?'));
        }
    }

    $pdo=$auditFixture();
    preparedReplyShiftInboundClock($pdo);
    $job=ManagerAutomaticDraftService::request(101,2);
    ManagerAutomaticDraftService::run($job,true,$answer);
    $pdo->mutate("INSERT INTO messages (id,conversation_id,direction,sender_type,text,created_at,channel)
        VALUES (3,101,'outbound','ai','Менеджер подключится.','".gmdate('Y-m-d H:i:s')."','telegram')");
    preparedReplyCheck('a service message alone cannot start lightweight polling',
        ManagerAutomaticDraftService::suggestionStatus(101,1,3)===['draft_suggestion'=>null,'ghost_pending'=>false]);
    $batch=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    $updated=ManagerPreparedReplyService::automaticJobId(101,2);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('only the current screen polls the fresh job covering a later service message',
        ManagerAutomaticDraftService::suggestionStatus(101,1,3)===['draft_suggestion'=>null,'ghost_pending'=>true]
        &&ManagerAutomaticDraftService::suggestionStatus(101,1,2)===['draft_suggestion'=>null,'ghost_pending'=>false]
        &&ManagerAutomaticDraftService::suggestionStatus(101,3,3)===['draft_suggestion'=>null,'ghost_pending'=>false]
        &&$pdo->cacheWrites===$writes);
    preparedReplyCheck('later service message cannot strand the answer until a manager opens the chat',
        ($batch['queue']['inserted']??0)===1&&$updated!==$job
        &&ManagerAutomaticDraftService::run($updated,true,$answer)['state']==='ready'
        &&(ManagerAutomaticDraftService::suggestion(101,1,3)['draft']??null)==='Откуда вылет?');

    foreach(['policy','owner','text'] as $change){
        $pdo=$auditFixture();
        $job=ManagerAutomaticDraftService::request(101,2);
        $readCount=0;
        $pdo->beforeWorkerRead=static function(PreparedReplyPdo $pdo)use(&$readCount,$change):void{
            if(++$readCount!==2)return;
            $pdo->beforeWorkerRead=null;
            if($change==='policy'){
                $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
                $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
                $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
            }else $pdo->mutate($change==='owner'?"UPDATE conversations SET manager_id=2 WHERE id=101"
                :"UPDATE messages SET text='Вылет из Москвы.' WHERE id=2");
        };
        $aborted=ManagerAutomaticDraftService::run($job,true,$answer,static fn()=>null);
        preparedReplyCheck("a late $change change blocks the first model call",
            $readCount===2&&$aborted['state']==='stale'&&$aborted['calls']===0);
    }

    $disabled=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
    $disabledState=json_encode(['ai_preparation'=>$disabled],JSON_THROW_ON_ERROR);
    foreach([
        'earlier edit'=>"UPDATE messages SET text='Из Москвы' WHERE id=1",
        'same ID'=>"UPDATE messages SET text='Из Казани' WHERE id=2",
        'earlier attachment'=>"UPDATE messages SET metadata_json='{\"attachments\":[{\"type\":\"photo\"}]}' WHERE id=1",
        'handoff'=>"UPDATE conversations SET manager_id=2 WHERE id=101",
        'policy'=>"INSERT INTO manager_personal_workspace_states VALUES(1,1,'$disabledState','".gmdate('Y-m-d H:i:s')."')",
    ] as $change=>$sql){
        $pdo=$auditFixture();
        $job=ManagerAutomaticDraftService::request(101,2);
        $changed=ManagerAutomaticDraftService::run($job,true,static function()use($pdo,$sql):array{
            $pdo->mutate($sql);
            return ['next_action'=>'clarify','draft'=>'Откуда вылет?'];
        },static fn()=>null,dispatch:static fn()=>null);
        preparedReplyCheck("worker validation cannot authorize a stale completion after $change",
            $changed['state']==='stale'&&$changed['calls']===1
            &&!(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies WHERE status='ready' OR proposal_json IS NOT NULL")->fetchColumn());
    }

    $pdo=$auditFixture();
    $job=ManagerAutomaticDraftService::request(101,2);
    $newJob=null;
    $run=ManagerAutomaticDraftService::run($job,true,static function()use($pdo,&$newJob):array {
        $at=gmdate('Y-m-d H:i:s',time()-1);
        $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Вылет из Москвы.','$at','telegram',NULL,'synthetic','synthetic')");
        $newJob=ManagerAutomaticDraftService::request(101,3);
        return ['next_action'=>'clarify','draft'=>'Откуда вылет?'];
    });
    preparedReplyCheck('second tourist message drops the late response and has its own job',
        $run['state']==='stale'&&is_string($newJob)&&$newJob!==$job
        &&ManagerAutomaticDraftService::suggestion(101,1,2)===null
        &&ManagerPreparedReplyService::pending(automatic:true)['jobs'][0]['job_id']===$newJob);
    $run=ManagerAutomaticDraftService::run($newJob,true,
        static fn():array=>['next_action'=>'no_contact','draft'=>null]);
    preparedReplyCheck('no_contact never appears as a suggestion',
        $run['state']==='ready'&&ManagerAutomaticDraftService::suggestion(101,1,3)===null
        &&ManagerAutomaticDraftService::auditSuggestion(101,ManagerAiDraftContextService::viewerSnapshot(101,2))===null);

    $pdo=$auditFixture('max');
    $pdo->mutate('CREATE TABLE manager_ghost_sol_metrics (
        job_id CHAR(64) PRIMARY KEY,request_started_ms BIGINT,recorded_ms BIGINT,webhook_ms BIGINT,
        ready_observed_ms BIGINT,ttfb_ms INTEGER,total_ms INTEGER,input_tokens INTEGER,cached_tokens INTEGER,
        fallback_attempted INTEGER NOT NULL
    )');
    preparedReplyShiftInboundClock($pdo);
    $job=ManagerAutomaticDraftService::request(101,2);
    $cron=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    preparedReplyCheck('MAX recording clock admits inbound and cron with one private job',
        $job===ManagerPreparedReplyService::automaticJobId(101,2)
        &&($cron['candidate_count']??0)===1&&($cron['queue']['inserted']??null)===0
        &&array_column(ManagerPreparedReplyService::pending(automatic:true)['jobs'],'job_id')===[$job]);
    $run=ManagerAutomaticDraftService::run($job,false,
        static function(string $instructions,array $context,array $images,bool $fast):array {
            $wire=ManagerDraftClient::automaticBody($instructions,$context,$images,$fast);
            preparedReplyCheck('background Sol returns full diagnostic contract',
                !$fast&&isset($wire['text']['format']['schema']['properties']['reason']));
            return ['_error'=>'provider_timeout'];
        },
        static fn():array=>['next_action'=>'clarify','draft'=>'Какие даты вам подходят?','rationale'=>'Нужно уточнить даты.']);
    preparedReplyCheck('Sol timeout uses Qwen once without feeding its own fallback into training comparison',
        $run===['state'=>'ready','calls'=>2,'fallback'=>1]
        &&(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Какие даты вам подходят?'
        &&ManagerPreparedInputService::linked($pdo,$job)===null);
    $metrics=$pdo->query('SELECT * FROM manager_ghost_sol_metrics')->fetch();
    preparedReplyCheck('usable fallback has its own marker and ready observation',
        ($metrics['job_id']??null)===$job&&(int)$metrics['fallback_attempted']===1
        &&$metrics['ready_observed_ms']!==null&&(int)$metrics['ready_observed_ms']>=(int)$metrics['request_started_ms']);


    require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
    $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
    if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql')
        $pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
    $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
    $post=static function(int $id,int $recordedMs) use($pdo): void {
        $pdo->guard=false;
        try {
            $q=$pdo->prepare("INSERT INTO messages (id,conversation_id,direction,sender_type,text,created_at,channel,metadata_json,sender_id,external_message_id)
                VALUES (?,101,'inbound','customer','Нужен тур на двоих.',?,'max',?,'synthetic','synthetic')");
            $clock=ManagerAutomaticDraftDispatch::stampWebhookMessage(
                ['type'=>'message','_ghost_quiet_ms'=>300],$recordedMs,$recordedMs-10);
            $q->execute([$id,gmdate('Y-m-d H:i:s',intdiv($recordedMs,1000)),json_encode($clock,JSON_THROW_ON_ERROR)]);
        } finally {$pdo->guard=true;}
    };
    $take=static function(int $actor=1)use($pdo):void{
        $pdo->guard=false;
        try{
            $pdo->beginTransaction();
            $pdo->prepare("UPDATE conversations SET status='manager',manager_id=? WHERE id=101")->execute([$actor]);
            ConversationControlService::event(101,'manager_taken','manager',$actor);
            try {
                ManagerPreparedReplyService::recordWaitingTake($pdo,101,$actor);
            } catch (RuntimeException $error) {
                // takeResult keeps the assignment even when optional telemetry fails.
                if($error->getMessage()!=='fixture_take_metric_failed')throw $error;
            }
            $pdo->commit();
        }finally{if($pdo->inTransaction())$pdo->rollBack();$pdo->guard=true;}
    };
    $nowMs=(int)(microtime(true)*1000);
    $post(3,$nowMs-100);
    $post(4,$nowMs);
    preparedReplyCheck('waiting inputs 100 ms apart share the latest input and its 300 ms deadline',
        ManagerAutomaticDraftService::request(101,3)===null
        &&is_string($waiting=ManagerAutomaticDraftService::request(101,4))
        &&(ManagerPreparedReplyService::automaticQuietRemaining($waiting)['series_end_ms']??null)===$nowMs+300);
    $post(5,$nowMs-5000);
    $waiting=ManagerAutomaticDraftService::request(101,5);
    $draft=static fn(): array=>['next_action'=>'clarify','draft'=>'Откуда вылет?'];
    preparedReplyCheck('unassigned text can create and finish the same deterministic job',
        $waiting===ManagerPreparedReplyService::automaticJobId(101,5)
        &&ManagerAutomaticDraftService::run($waiting,true,$draft)['state']==='ready'
        &&ManagerAutomaticDraftService::suggestion(101,1,5)===null);
    $auditor=ManagerAiDraftContextService::viewerSnapshot(101,2);
    $before=preparedReplySourceState($pdo);$writes=$pdo->cacheWrites;
    preparedReplyCheck('waiting Ghost audit never takes the conversation, regenerates or acknowledges it',
        ($auditor['owner_id']??-1)===0&&(ManagerAutomaticDraftService::auditSuggestion(101,$auditor)['draft']??null)==='Откуда вылет?'
        &&$before===preparedReplySourceState($pdo)&&$writes===$pdo->cacheWrites);
    $take();
    $readsBefore=count($pdo->executed);
    $firstTaken=ManagerAutomaticDraftService::suggestion(101,1,5);
    $reads=array_slice($pdo->executed,$readsBefore);
    $takeReads=count(array_filter($reads,static fn(string $sql):bool=>str_contains($sql,"event_type IN ('manager_waiting_ghost_bound'")));
    preparedReplyCheck('the waiting take is verified once on each side of the final snapshot',
        $takeReads===2&&($firstTaken['draft']??null)==='Откуда вылет?');
    preparedReplyCheck('a take invalidates the old auditor snapshot while keeping the current real owner draft',
        ManagerAutomaticDraftService::auditSuggestion(101,$auditor)===null
        &&ManagerAutomaticDraftService::auditSuggestion(101,ManagerAiDraftContextService::viewerSnapshot(101,2))===$firstTaken);
    preparedReplyCheck('lawful take makes the waiting draft available to its new owner without generation',
        (ManagerAutomaticDraftService::suggestion(101,1,5)['draft']??null)==='Откуда вылет?'
        &&ManagerAutomaticDraftService::suggestion(101,2,5)===null
        &&ManagerAutomaticDraftService::request(101,5)===$waiting
        &&ManagerAutomaticDraftService::run($waiting,true,$draft)['calls']===0);

    $pdo->guard=false;
    try{
        preparedReplyCheck('ghost telemetry records owner-only display, acceptance and edit idempotently',
            !ManagerGhostTextTelemetry::record(101,2,5,'shown')
            &&ManagerGhostTextTelemetry::record(101,1,5,'shown')
            &&ManagerGhostTextTelemetry::record(101,1,5,'accepted')
            &&ManagerGhostTextTelemetry::record(101,1,5,'accepted')
            &&ManagerGhostTextTelemetry::record(101,1,5,'edited'));
        $other=ManagerPreparedReplyService::automaticJobId(101,4);
        ConversationControlService::event(101,'manager_ghost_accepted','manager',1,['job_id'=>$other]);
        ConversationControlService::event(101,'manager_ghost_shown','manager',2,['job_id'=>$other]);
    }finally{$pdo->guard=true;}
    $stats=ManagerGhostTextTelemetry::stats($pdo,time()-60,time()+1);
    preparedReplyCheck('read-only waiting coverage and UI counts do not count repeated reports',
        $stats['eligible_waiting_dialogues']===1&&$stats['usable_ready_at_first_take']===1
        &&$stats['distinct_jobs_by_ui_event']===['shown'=>2,'accepted'=>2,'edited'=>1]);
    preparedReplyCheck('acceptance and editing denominators use the same job and manager shown in the window',
        $stats['shown_cohort']===['shown'=>2,'accepted'=>1,'edited'=>1,'no_acceptance_observed_by_end'=>1,
            'accepted_ratio'=>0.5,'edited_among_accepted_ratio'=>1]);

    $pdo->beforeJobPolicy=static function(PreparedReplyPdo $pdo)use($take):void{
        $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
        $take(2);
    };
    preparedReplyCheck('a new valid take during the read cannot authorize the previous owner',
        ManagerAutomaticDraftService::suggestion(101,1,5)===null&&$pdo->beforeJobPolicy===null
        &&(ManagerAutomaticDraftService::suggestion(101,2,5)['draft']??null)==='Откуда вылет?');

    $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
    $post(6,(int)(microtime(true)*1000)-5000);
    $pdo->mutate("INSERT INTO messages (id,conversation_id,direction,sender_type,text,created_at,channel)
        VALUES (7,101,'outbound','ai','Менеджер подключится.','2026-10-19 10:02:00','max')");
    $inFlight=ManagerAutomaticDraftService::request(101,6);
    $result=ManagerAutomaticDraftService::run($inFlight,true,static function()use($take,$draft):array{
        $take();
        return $draft();
    });
    preparedReplyCheck('taking the chat during generation keeps the same result and new input invalidates it',
        $result['state']==='ready'&&ManagerAutomaticDraftService::suggestion(101,1,5)===null
        &&(ManagerAutomaticDraftService::suggestion(101,1,7)['draft']??null)==='Откуда вылет?'
        &&(ManagerAutomaticDraftService::suggestion(101,1,7)['last_tourist_message_id']??null)===6);

    $pdo->mutate("DELETE FROM conversation_events WHERE event_type='manager_waiting_ghost_bound'");
    preparedReplyCheck('legacy waiting take retains the original owner binding',
        (ManagerAutomaticDraftService::suggestion(101,1,7)['draft']??null)==='Откуда вылет?');
    $pdo->mutate("DELETE FROM conversation_events WHERE event_type='manager_waiting_ghost_at_take'");
    preparedReplyCheck('a bare manager_taken cannot authorize a waiting result',
        ManagerAutomaticDraftService::suggestion(101,1,7)===null);

    foreach([8=>'empty text',9=>'failed take metric'] as $message=>$scenario){
        $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
        $post($message,(int)(microtime(true)*1000)-5000);
        if($message===8)$pdo->mutate("UPDATE messages SET text='' WHERE id=8");
        $job=ManagerAutomaticDraftService::request(101,$message);
        preparedReplyCheck("waiting result ready before take: $scenario",
            ManagerAutomaticDraftService::run($job,true,$draft)['state']==='ready');
        $pdo->failTakeMetric=$message===9;
        $take();
        preparedReplyCheck("only exact owner receives draft without text telemetry: $scenario",
            !$pdo->failTakeMetric&&(ManagerAutomaticDraftService::suggestion(101,1,$message)['draft']??null)==='Откуда вылет?'
            &&ManagerAutomaticDraftService::suggestion(101,2,$message)===null
            &&(int)$pdo->query("SELECT COUNT(*) FROM conversation_events WHERE event_type='manager_waiting_ghost_at_take'")->fetchColumn()===0);
        $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=101");
        preparedReplyCheck("ownership change blocks waiting result: $scenario",
            ManagerAutomaticDraftService::suggestion(101,1,$message)===null
            &&ManagerAutomaticDraftService::suggestion(101,2,$message)===null);
    }

    $pdo->mutate("UPDATE conversations SET manager_id=1 WHERE id=101");
    $pdo->guard=false;
    try{
        ConversationControlService::event(101,'manager_taken','manager',1);
    }finally{$pdo->guard=true;}
    preparedReplyCheck('a later take by the same manager cannot reuse a former binding',
        ManagerAutomaticDraftService::suggestion(101,1,9)===null);

    $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
    $post(10,(time()-4500)*1000);
    $lateJob=ManagerAutomaticDraftService::request(101,10);
    $lateStatus=static fn(int $viewer)=>ManagerAutomaticDraftService::suggestionStatus(101,$viewer,10);
    preparedReplyCheck('a new waiting job does not authorize a probe before the take',
        !$lateStatus(1)['ghost_pending']&&!$lateStatus(2)['ghost_pending']);
    $take();
    preparedReplyCheck('a late pending waiting job is polled only by its actual taker',
        $lateStatus(1)['ghost_pending']&&!$lateStatus(2)['ghost_pending']);
    preparedReplyCheck('after a late take a single completion is available without reopening',
        ManagerAutomaticDraftService::run($lateJob,true,$draft)['calls']===1
        && ($lateStatus(1)['draft_suggestion']['draft']??null)==='Откуда вылет?');

    foreach([11=>'neutral',12=>'preference',13=>'old price',14=>'invalid shape',15=>'family',16=>'disabled'] as $message=>$case){
        $allowed=in_array($case,['neutral','preference','family'],true);
        $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
        $at=time()-(in_array($case,['old price','invalid shape'],true)?60:4500);
        $post($message,$at*1000);
        $job=ManagerAutomaticDraftService::request(101,$message);
        $question=match($case){
            'neutral'=>'Откуда вылет?',
            'family'=>'Из какого города вам удобно вылетать? Будут ли с вами дети? Если да, сколько им лет?',
            default=>'Есть ли у вас пожелания по отелю?',
        };
        $result=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>$question]);
        preparedReplyCheck("neutral waiting answer prepared once before take $message",
            $result['state']==='ready'&&$result['calls']===1);
        $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',$at+1)."',worker_started_at='".gmdate('Y-m-d H:i:s',$at+1)."',
            prepared_at='".gmdate('Y-m-d H:i:s',$at+4)."',expires_at='".gmdate('Y-m-d H:i:s',$at+3604)."' WHERE job_id='$job'");
        if($case==='old price'||$case==='invalid shape'){
            $stored=json_decode($pdo->query("SELECT proposal_json FROM manager_prepared_replies WHERE job_id='$job'")->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
            if($case==='old price')$stored['draft']='Стоимость тура 85 000 ₽.';
            else $stored['ok']=false;
            $json=ManagerAiDraftProposal::json($stored);
            $pdo->mutate("UPDATE manager_prepared_replies SET proposal_json=".$pdo->quote($json)
                .",proposal_sha256='".hash('sha256',$json)."' WHERE job_id='$job'");
        }
        if($case==='disabled'){
            $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
            $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
            $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
        }
        $take();
        $metric=json_decode($pdo->query("SELECT payload_json FROM conversation_events
            WHERE event_type='manager_waiting_ghost_at_take' ORDER BY id DESC LIMIT 1")->fetchColumn(),true,16,JSON_THROW_ON_ERROR);
        $first=ManagerAutomaticDraftService::suggestionStatus(101,1,$message)['draft_suggestion'];
        preparedReplyCheck("waiting readiness at take agrees with the first read for $case",
            $metric['job_id']===$job&&$metric['ready']===$allowed
            &&($allowed?($first['draft']??null)===$question:$first===null));
        if($allowed){
            preparedReplyCheck("first read after a late take reuses the original version $message",
                ManagerAutomaticDraftService::request(101,$message)===$job
                &&ManagerAutomaticDraftService::run($job,true,$draft)['calls']===0);
        }
    }

    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('only the exact recent input can poll, without enqueuing a draft',
        ManagerAutomaticDraftService::suggestionStatus(101,1,2)===['draft_suggestion'=>null,'ghost_pending'=>true]
        &&ManagerAutomaticDraftService::suggestionStatus(101,1,1)===['draft_suggestion'=>null,'ghost_pending'=>false]
        &&$pdo->cacheWrites===$writes);

    $job=ManagerAutomaticDraftService::request(101,2);
    $held=ManagerPreparedReplyService::tryGeneration(101);
    $gateReads=0;
    $pdo->beforeQuietGate=static function(PreparedReplyPdo $pdo)use(&$gateReads): void {
        if(++$gateReads!==2)return;
        $pdo->beforeQuietGate=null;
        ManagerPreparedReplyService::releaseGeneration(101);
    };
    try {
        preparedReplyCheck('event retries the original input after the conversation lock clears, with one Sol call',
            $held&&ManagerAutomaticDraftService::run($job,true,
                static fn():array=>['next_action'=>'clarify','draft'=>'Откуда вылет?'],
                trigger:['event',ManagerGhostTriggerLatency::now()])===['state'=>'ready','calls'=>1,'fallback'=>0]
            &&$gateReads===2);
    } finally { ManagerPreparedReplyService::releaseGeneration(101); }

    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $job=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('live pending job still permits a targeted poll',
        ManagerAutomaticDraftService::suggestionStatus(101,1,2)===['draft_suggestion'=>null,'ghost_pending'=>true]);
    $failed=ManagerAutomaticDraftService::run($job,true,static fn()=>['_error'=>'provider_timeout'],static fn()=>null);
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('retired job stops the editor poll even while the incoming message is still fresh',
        $failed===['state'=>'failed','calls'=>2,'fallback'=>1]
        &&ManagerAutomaticDraftService::suggestionStatus(101,1,2)===['draft_suggestion'=>null,'ghost_pending'=>false]
        &&$pdo->cacheWrites===$writes);
    preparedReplyCheck('opening a failed attempt does not consume the background retry',
        ManagerAutomaticDraftService::requestFromOpen(101,1,preparedReplySnapshot())['preparation_state']==='unavailable'
        &&$pdo->cacheWrites===$writes&&ManagerPreparedReplyService::automaticJobId(101,2)===$job);
    $retry=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    $second=ManagerAutomaticDraftService::request(101,2);
    preparedReplyCheck('minute worker repairs failed generation once without an opening',
        ($retry['queue']['inserted']??0)===1&&is_string($second)&&$second!==$job
        &&ManagerAutomaticDraftService::request(101,2)===$second
        &&ManagerAutomaticDraftService::run($second,true,static fn()=>null,static fn()=>null)['state']==='failed'
        &&(ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['queue']['inserted']??-1)===0
        &&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies")->fetchColumn()===2);

    preparedReplyCheck('an unchanged exhausted revision is not exported again',
        (ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['exported_count']??-1)===0);
    $pdo->mutate("UPDATE messages SET text='Вылет теперь из Казани' WHERE id=1");
    $writes=$pdo->cacheWrites;
    preparedReplyCheck('opening after an earlier edit cannot spend a new attempt on a retired job',
        ManagerAutomaticDraftService::request(101,reconcile:true)===$second&&$writes===$pdo->cacheWrites);
    $afterEdit=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    $fresh=ManagerPreparedReplyService::automaticJobId(101,2);
    preparedReplyCheck('a changed context after two failed jobs gets one fresh background answer',
        ($afterEdit['queue']['inserted']??0)===1&&$fresh!==$second
        &&ManagerAutomaticDraftService::run($fresh,true,static fn()=>['next_action'=>'clarify','draft'=>'Когда вылет?'])['calls']===1
        &&(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Когда вылет?'
        &&(ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['exported_count']??-1)===0);
    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $job=ManagerAutomaticDraftService::request(101,2);
    $dispatched=[];
    $failure=ManagerAutomaticDraftService::run($job,true,static fn()=>null,static fn()=>null,
        trigger:['event',ManagerGhostTriggerLatency::now()],
        dispatch:static function(int $cid,int $mid)use(&$dispatched):void{$dispatched[]=[$cid,$mid];});
    $next=ManagerPreparedReplyService::automaticJobId(101,2);
    preparedReplyCheck('event failure queues recovery before first editor read and does not duplicate work',
        $failure['state']==='failed'&&$dispatched===[[101,2]]&&$next!==$job
        &&ManagerAutomaticDraftService::request(101,2)===$next
        &&ManagerAutomaticDraftService::run($next,true,$answer)['state']==='ready'
        &&(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Откуда вылет?');

    $pdo=preparedReplyFixture('max');
    preparedReplyShiftInboundClock($pdo);
    $job=ManagerAutomaticDraftService::request(101,2);
    $pdo->mutate("UPDATE manager_prepared_replies SET created_at='".gmdate('Y-m-d H:i:s',time()-100)."',worker_started_at='".gmdate('Y-m-d H:i:s',time()-90)."',expires_at='".gmdate('Y-m-d H:i:s',time()+3500)."' WHERE job_id='$job'");
    $held=ManagerPreparedReplyService::tryGeneration(101);
    try{
        preparedReplyCheck('a slow worker still holding its lock is never replaced',
            $held&&(ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true)['reconciliation']['retired']??-1)===0);
    }finally{ManagerPreparedReplyService::releaseGeneration(101);}
    $rescue=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
    preparedReplyCheck('a dead worker releases its lock and the next tick rescues the input',
        ($rescue['reconciliation']['retired']??0)===1&&($rescue['queue']['inserted']??0)===1
        &&ManagerPreparedReplyService::automaticJobId(101,2)!==$job);

    foreach(['ready','inflight','disabled','take_profile','take_edit','take_unchanged'] as $phase){
        $pdo=preparedReplyFixture();
        $waiting=str_starts_with($phase,'take_');
        if($waiting){
            $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
            if(PreparedReplyPdo::$mysqlFixture)$pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
            $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101;
                UPDATE messages SET text='Когда вылет?',sender_type='customer',direction='inbound' WHERE id=1");
        }
        $pdo->mutate("CREATE TEMPORARY TABLE manager_request_profiles(conversation_id INTEGER,version INTEGER,trip_id TEXT,boundary_message_id INTEGER,manager_id INTEGER,operation_id VARCHAR(32),request_sha256 TEXT,context_sha256 TEXT,profile_json TEXT,profile_sha256 TEXT,changed_fields_json TEXT,created_at TEXT,PRIMARY KEY(conversation_id,version),UNIQUE(manager_id,operation_id))");
        $save=static function(string $label)use($pdo,$waiting){
            $actor=$waiting?2:1;
            $view=ManagerRequestProfileService::read($actor,101);
            if(empty($view['ok']))throw new RuntimeException("read ".($view['error']??'unknown'));
            $cmd=['version'=>$view['profile']['version'],'context_sha256'=>$view['context_sha256'],'operation_id'=>bin2hex(random_bytes(16)),'boundary_message_id'=>2,'new_trip'=>$view['profile']['version']>0,'label'=>$label,'fields'=>[]];
            $pdo->guard=false;
            try{$result=ManagerRequestProfileService::save($actor,101,$cmd);}finally{$pdo->guard=true;}
            if(empty($result['ok']))throw new RuntimeException("save ".($result['error']??'unknown'));
            return $result;
        };
        if(!$waiting||$phase==='take_profile')$save('Первая поездка');
        $job=ManagerAutomaticDraftService::request(101,2);
        $seen=[];
        $answer=static function($instructions,$context)use(&$seen,$phase,$save){
            $seen[]=$context['request_profile']['version']??-1;
            if(count($seen)===1&&$phase==='inflight')$save('Вторая поездка');
            return ['next_action'=>'clarify','draft'=>count($seen)===1?'Вы указали бюджет 200 000 ₽. Перепроверю цену на сегодня.':'Когда вылет?'];
        };
        $sent=[];
        $run=ManagerAutomaticDraftService::run($job,true,$answer,static fn()=>null,['event',ManagerGhostTriggerLatency::now()],static function(...$args)use(&$sent){$sent[]=$args;});
        if($waiting){
            if($phase==='take_edit')$pdo->mutate("UPDATE messages SET text='Вылет из Москвы.' WHERE id=1");
            $pdo->guard=false;
            $pdo->beginTransaction();
            $pdo->exec("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
            ConversationControlService::event(101,'manager_taken','manager',1);
            ManagerPreparedReplyService::recordWaitingTake($pdo,101,1);
            $pdo->commit();
            $pdo->guard=true;
            $changed=$phase!=='take_unchanged';
            preparedReplyCheck("$phase keeps only a current waiting answer on take",
                $run['state']==='ready'&&(ManagerAutomaticDraftService::suggestion(101,1,2)===null)===$changed);
            preparedReplyCheck("$phase an early editor reconciliation cannot start a new job",
                ManagerAutomaticDraftService::request(101,reconcile:true)===$job);
            $pass=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            $head=ManagerPreparedReplyService::automaticJobId(101,2);
            preparedReplyCheck("$phase schedules only a changed context after assignment",
                ($pass['queue']['inserted']??-1)===(int)$changed&&($head!==$job)===$changed);
            if($changed)ManagerAutomaticDraftService::run($head,true,$answer,static fn()=>null);
            $again=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            preparedReplyCheck("$phase restores one answer without another generation or opening",
                ($again['queue']['inserted']??-1)===0&&count($seen)===1+(int)$changed
                &&(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)===
                    ($changed?'Когда вылет?':'Вы указали бюджет 200 000 ₽. Перепроверю цену на сегодня.'));
            continue;
        }
        if($phase!=='inflight')$save('Вторая поездка');
        if($phase==='disabled'){
            $policy=ManagerPreparationPolicy::apply(null,['scope'=>'all','enabled'=>false]);
            $state=$pdo->quote(json_encode(['ai_preparation'=>$policy],JSON_THROW_ON_ERROR));
            $pdo->mutate("INSERT INTO manager_personal_workspace_states VALUES(1,1,$state,'".gmdate('Y-m-d H:i:s')."')");
            $stopped=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
            preparedReplyCheck('a profile change cannot reactivate disabled automatic preparation',
                ($stopped['queue']['inserted']??null)===0&&$seen===[1]
                &&ManagerAutomaticDraftService::suggestion(101,1,2)===null
                &&ManagerPreparedReplyService::automaticJobId(101,2)===$job);
            continue;
        }
        preparedReplyCheck("profile edit $phase does not add a job on save or reuse the old quote",
            $run['state']===($phase==='ready'?'ready':'stale')&&$seen===[1]
            &&(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies")->fetchColumn()===($phase==='ready'?1:2));
        $first=ManagerAutomaticDraftService::suggestion(101,1,2);
        if($phase==='ready'){
            $writes=$pdo->cacheWrites;
            preparedReplyCheck('opening before the collector cannot regenerate a changed trip',
                ManagerAutomaticDraftService::requestFromOpen(101,1,preparedReplySnapshot())['preparation_state']==='unavailable'
                &&$pdo->cacheWrites===$writes);
        }
        $cron=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        $next=ManagerPreparedReplyService::automaticJobId(101,2);
        $second=ManagerAutomaticDraftService::run($next,true,$answer,static fn()=>null);
        preparedReplyCheck("new trip $phase gets exactly one worker for the new version without reopening",
            $first===null&&$job!==$next&&$seen===[1,2]&&$second['state']==='ready'
            &&($cron['queue']['inserted']??null)===($phase==='ready'?1:0)
            &&count($sent)===($phase==='ready'?0:1));
        $extra=ManagerPreparedReplyService::collectAndEnqueue([1],automatic:true);
        $jobs=static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM manager_prepared_replies")->fetchColumn();
        $count=$jobs();
        $open=ManagerAutomaticDraftService::requestFromOpen(101,1,preparedReplySnapshot());

        preparedReplyCheck("unchanged profile $phase keeps the cheap skip and a ready first open",
            ($extra['exported_count']??null)===0&&$count===2&&$open['preparation_state']==='ready'
            &&$jobs()===2&&(ManagerAutomaticDraftService::suggestion(101,1,2)['draft']??null)==='Когда вылет?');
    }
}

function preparedReplyGhostAudit(): void
{
    require_once dirname(__DIR__).'/services/ManagerGhostAuditService.php';
    require_once dirname(__DIR__).'/services/ManagerGhostTextTelemetry.php';
    $draft='Откуда планируете вылет?';
    foreach([
        'accepted_exact'=>[true,$draft],
        'accepted_edited'=>[true,'Подскажите город вылета. Контакт: agent@example.test.'],
        'rejected_rewritten'=>[false,'На какие даты ориентируетесь?'],
    ] as $status=>[$accept,$reply]){
        $pdo=preparedReplyFixture();
        $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
        if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
            $pdo->mutate('ALTER TABLE conversation_events MODIFY id INTEGER NOT NULL AUTO_INCREMENT');
            $pdo->mutate(file_get_contents(dirname(__DIR__).'/migrations/115_manager_ghost_audit_pairs.sql'));
        }else{
            $pdo->mutate('CREATE TABLE manager_ghost_audit_pairs(message_id INTEGER PRIMARY KEY,job_id TEXT UNIQUE,
                disposition TEXT,context_json TEXT,sol_draft TEXT,manager_reply TEXT,saved_at TEXT)');
        }
        $pdo->mutate("UPDATE messages SET text='Нужен тур. Мой email tourist@example.test.' WHERE id=2");
        $trace=$status==='accepted_exact';
        $now=ManagerGhostTriggerLatency::now();
        if($trace){
            if($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'){
                $pdo->mutate(file_get_contents(dirname(__DIR__).'/migrations/116_manager_ghost_trigger_latency.sql'));
            }else{
                $pdo->mutate('CREATE TABLE manager_ghost_sol_metrics (
                    job_id CHAR(64) PRIMARY KEY,request_started_ms BIGINT,recorded_ms BIGINT,webhook_ms BIGINT,
                    ready_observed_ms BIGINT,ttfb_ms INTEGER,total_ms INTEGER,input_tokens INTEGER,cached_tokens INTEGER,
                    fallback_attempted INTEGER NOT NULL
                )');
                $pdo->mutate('CREATE TABLE manager_ghost_trigger_latency(
                    incoming_message_id INTEGER,trigger_source TEXT,trigger_attempt_ms INTEGER,worker_enter_ms INTEGER,
                    saved_ms INTEGER,series_end_ms INTEGER,queue_lane TEXT,job_lookup_started_ms INTEGER,
                    job_lookup_finished_ms INTEGER,stop_stage TEXT,claimed_ms INTEGER,sol_request_ms INTEGER,
                    ready_ms INTEGER,has_draft INTEGER,job_id TEXT UNIQUE,
                    PRIMARY KEY(incoming_message_id,trigger_source,trigger_attempt_ms))');
            }
            $clock=ManagerAutomaticDraftDispatch::stampWebhookMessage(['type'=>'message','_ghost_quiet_ms'=>2500],$now-3005,$now-3014);
            $pdo->mutate("UPDATE messages SET metadata_json=".$pdo->quote(json_encode($clock,JSON_THROW_ON_ERROR))." WHERE id=2");
            $pdo->mutate("UPDATE conversations SET status='waiting_manager',manager_id=NULL WHERE id=101");
            $waitingGate=ManagerPreparedReplyService::inboundQuietGate(101,2);
            ManagerGhostTriggerLatency::attempt(2,'event',$now-3000,saved:$now-3002,lane:'waiting');
            // The dialogue is taken before the second worker enters and its parent writes.
            $pdo->mutate("UPDATE conversations SET status='manager',manager_id=1 WHERE id=101");
            $assignedGate=ManagerPreparedReplyService::inboundQuietGate(101,2);
            ManagerGhostTriggerLatency::attempt(2,'event',$now-2800,$now-2750);
            ManagerGhostTriggerLatency::input($assignedGate,'event',$now-2800);
            ManagerGhostTriggerLatency::attempt(2,'event',$now-2800,saved:$now-3002,lane:'waiting');
            preparedReplyCheck('taking the dialogue changes the observed status without changing the quiet window',
                $waitingGate['queue_lane']==='waiting'&&$assignedGate['queue_lane']==='mine'
                &&$waitingGate['series_end_ms']===$now-505&&$assignedGate['series_end_ms']===$waitingGate['series_end_ms']);
        }
        $job=ManagerAutomaticDraftService::request(101,2);
        if($trace){
            preparedReplyCheck('contention fixture acquires the original conversation lock',
                ManagerPreparedReplyService::tryGeneration(101));
            try {
                preparedReplyCheck('a busy event cannot claim or invoke Sol',
                    ManagerAutomaticDraftService::run($job,true,
                        static fn()=>throw new LogicException('unexpected_sol'),trigger:['event',$now-2800])['calls']===0);
            } finally {ManagerPreparedReplyService::releaseGeneration(101);}
            ManagerGhostTriggerLatency::decision(2,'event',$now-2800,null,$now-1800,$now-1750);
        }
        if($trace)ManagerGhostTriggerLatency::deferWrites();
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>$draft],
            trigger:$trace?['cron',$now]:null);
        preparedReplyCheck($status.' uses one Sol proposal',$run['state']==='ready'&&$run['calls']===1);
        $pdo->guard=false;
        try{
            $beforeShown=ManagerGhostAuditService::fence($pdo,101,1);
            preparedReplyCheck($status.' acceptance cannot precede a visible impression',
                !ManagerGhostTextTelemetry::record(101,1,2,'accepted')&&ManagerGhostTextTelemetry::record(101,1,2,'shown'));
            if($trace){
                preparedReplyCheck('draft processing and browser receipt complete before cron telemetry writes',
                    (int)$pdo->query("SELECT COUNT(*) FROM manager_ghost_trigger_latency WHERE trigger_source='cron'")->fetchColumn()===0);
                ManagerGhostTriggerLatency::flushWrites();
                $shown=$pdo->query("SELECT payload_json FROM conversation_events WHERE conversation_id=101
                    AND actor_type='manager' AND event_type='manager_ghost_shown'")->fetchColumn();
                $shown=json_decode((string)$shown,true,16,JSON_THROW_ON_ERROR);
                $stats=ManagerGhostTriggerLatency::stats($pdo,intdiv($now-4000,1000),intdiv($now,1000)+5);
                $channel=array_values($stats['groups'])[0];
                $events=$channel['waiting']['event'];
                $cron=$channel['mine']['cron'];
                preparedReplyCheck('event attempt without entry stays visible; child entry survives a late parent write',
                    $events['attempts']===2&&$events['counts']['worker_enter_ms']===1
                    &&$events['intervals_ms']['trigger_to_worker']===['n'=>1,'p50'=>50,'p90'=>50,'p95'=>50]
                    &&$events['counts']['claimed_ms']===0
                    &&($events['stopped']['generation_lock_busy']??0)===1
                    &&$events['intervals_ms']['job_lookup']['p50']===50);
                $storedClaim=$pdo->query("SELECT incoming_message_id,job_id,claimed_ms,ready_ms
                    FROM manager_ghost_trigger_latency WHERE trigger_source='cron'")->fetch();
                preparedReplyCheck('cron trace binds the exact inbound and prepared job',
                    (int)$storedClaim['incoming_message_id']===2&&$storedClaim['job_id']===$job
                    &&(int)$storedClaim['claimed_ms']>=$now&&(int)$storedClaim['ready_ms']>=(int)$storedClaim['claimed_ms']);
                preparedReplyCheck('durable browser receipt carries the same job and an integer timestamp at or after claim',
                    ($shown['job_id']??null)===$job&&is_int($shown['shown_ms']??null)
                    &&$shown['shown_ms']>=(int)$storedClaim['claimed_ms']);
                preparedReplyCheck('cron aggregation reports one attempt, claim, and usable draft',
                    $cron['attempts']===1&&$cron['counts']['claimed_ms']===1&&$cron['counts']['draft_ready_ms']===1);
                preparedReplyCheck('cron aggregation joins its validated shown receipt',
                    $cron['counts']['shown_ms']===1&&$cron['intervals_ms']['webhook_to_shown']['n']===1
                    &&$cron['intervals_ms']['webhook_to_shown']['p50']===$shown['shown_ms']-($now-3014));
                preparedReplyCheck('a shown draft need not have a source read and unclaimed attempts are excluded',
                    ($cron['draft_receipts']??null)===['read_ack_only'=>0,'shown_only'=>1,'both'=>0,'neither_observed'=>0]
                    &&array_sum($events['draft_receipts'])===0);
                $from=intdiv($now-4000,1000);
                $until=intdiv($now,1000)+5;
                $pdo->beginTransaction();
                try {
                    preparedReplyCheck('missing Sol usage remains unknown',
                        $cron['sol_input_tokens']['cached_sum']===null&&$cron['sol_input_tokens']['uncached_sum']===null);
                    $pdo->prepare('UPDATE manager_ghost_sol_metrics SET input_tokens=1200,cached_tokens=1024 WHERE job_id=?')->execute([$job]);
                    $usage=ManagerGhostTriggerLatency::stats($pdo,$from,$until);
                    preparedReplyCheck('Sol usage sums separate cached and uncached input tokens',
                        array_values($usage['groups'])[0]['mine']['cron']['sol_input_tokens']===
                            ['input_observed'=>1,'input_sum'=>1200,'cache_known_input_sum'=>1200,'cached_sum'=>1024,'uncached_sum'=>176]);
                    $pdo->exec("DELETE FROM conversation_events WHERE conversation_id=101 AND event_type='manager_ghost_shown'");
                    ConversationControlService::event(102,'manager_ghost_shown','manager',1,$shown);
                    ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                        ['job_id'=>$job,'shown_ms'=>(string)$shown['shown_ms']]);
                    ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                        ['job_id'=>$job,'shown_ms'=>(int)$storedClaim['claimed_ms']-1]);
                    $invalidStamp=$pdo->prepare("INSERT INTO conversation_events(conversation_id,event_type,actor_type,actor_id,payload_json,created_at)
                        VALUES (101,'manager_ghost_shown','manager','1',?,CURRENT_TIMESTAMP)");
                    $invalidStamp->execute(['{"job_id":'.json_encode($job,JSON_THROW_ON_ERROR).',"shown_ms":9223372036854775808}']);
                    $withoutShown=ManagerGhostTriggerLatency::stats($pdo,$from,$until);
                    $withoutShown=array_values($withoutShown['groups'])[0]['mine']['cron'];
                    preparedReplyCheck('other conversations, invalid timestamps and pre-claim events cannot supply shown',
                        $withoutShown['counts']['shown_ms']===0&&$withoutShown['intervals_ms']['webhook_to_shown']['n']===0);

                    $claim=(int)$storedClaim['claimed_ms'];
                    $late=max($claim+1,$until*1000+1);
                    $ack=['job_id'=>$job,'read_ack_ms'=>$late,'delivery_via'=>'open'];
                    foreach([[102,'system',null,$ack],[101,'manager',1,$ack],
                        [101,'system',null,['job_id'=>substr($job,0,-8).'00000001']+$ack],
                        [101,'system',null,['read_ack_ms'=>$claim-1]+$ack],
                        [101,'system',null,['read_ack_ms'=>(string)$late]+$ack]] as [$cid,$actor,$id,$payload]){
                        ConversationControlService::event($cid,'manager_ghost_received',$actor,$id,$payload);
                    }
                    $cohort=static fn()=>array_values(ManagerGhostTriggerLatency::stats($pdo,$from,$until)['groups'])[0]['mine']['cron'];
                    $none=$cohort();
                    preparedReplyCheck('receipts from another version, dialogue, actor or invalid clock provide no evidence',
                        $none['draft_receipts']['neither_observed']===1&&$none['counts']['read_ack_ms']===0);
                    $emptyRoute=['shown'=>0,'no_shown_observed'=>0];
                    $emptyPending=['open'=>$emptyRoute,'refresh'=>$emptyRoute];
                    $pending='manager_ghost_pending_read';
                    foreach([[102,'system',null,$ack],[101,'manager',1,$ack],[101,'system',1,$ack],
                        [101,'system',null,['job_id'=>substr($job,0,-8).'00000001']+$ack],
                        [101,'system',null,['read_ack_ms'=>0]+$ack],
                        [101,'system',null,['read_ack_ms'=>(string)$late]+$ack],
                        [101,'system',null,['delivery_via'=>'status']+$ack],
                        [101,'system',null,['delivery_via'=>'OPEN']+$ack]] as [$cid,$actor,$id,$payload]){
                        ConversationControlService::event($cid,$pending,$actor,$id,$payload);
                    }
                    preparedReplyCheck('pending reads require this version, dialogue, system actor, route and server clock',
                        ($cohort()['draft_pending_reads']??null)===$emptyPending);
                    ConversationControlService::event(101,$pending,'system',null,['delivery_via'=>'refresh']+$ack);
                    $refresh=$cohort();
                    preparedReplyCheck('a pending acknowledgement can arrive after ready without implying receipt or display',
                        $refresh['draft_pending_reads']===['open'=>$emptyRoute,'refresh'=>['shown'=>0,'no_shown_observed'=>1]]
                        &&$refresh['draft_receipts']===$none['draft_receipts']&&$refresh['counts']['read_ack_ms']===0
                        &&$refresh['intervals_ms']['ready_to_read_ack']['n']===0);
                    ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                        ['job_id'=>$job,'shown_ms'=>$late-1]);
                    $outOfOrder=$cohort();
                    preparedReplyCheck('a show recorded before a delayed pending ack still belongs to this version',
                        $outOfOrder['draft_pending_reads']===['open'=>$emptyRoute,'refresh'=>['shown'=>1,'no_shown_observed'=>0]]
                        &&$outOfOrder['draft_receipts']['shown_only']===1);
                    $pdo->exec("DELETE FROM conversation_events WHERE conversation_id=101 AND event_type='manager_ghost_shown'");
                    // A waiting task can be acknowledged before the worker claims it.
                    $beforeClaim=['read_ack_ms'=>$claim-1]+$ack;
                    ConversationControlService::event(101,$pending,'system',null,$beforeClaim);
                    ConversationControlService::event(101,$pending,'system',null,['delivery_via'=>'refresh']+$beforeClaim);
                    $pdo->guard=true;
                    try {
                        $reads=count($pdo->executed);
                        $pendingOnly=$cohort();
                    } finally { $pdo->guard=false; }
                    preparedReplyCheck('one first pending read per version shares the existing two aggregate queries',
                        $pendingOnly['draft_pending_reads']===['open'=>['shown'=>0,'no_shown_observed'=>1],'refresh'=>$emptyRoute]
                        &&count($pdo->executed)===$reads+2&&!str_contains(json_encode($pendingOnly,JSON_THROW_ON_ERROR),$job));
                    $pdo->exec("UPDATE manager_ghost_trigger_latency SET has_draft=0 WHERE trigger_source='cron'");
                    preparedReplyCheck('pending evidence alone cannot enter the usable draft cohort',
                        $cohort()['draft_pending_reads']===$emptyPending);
                    $pdo->exec("UPDATE manager_ghost_trigger_latency SET has_draft=1 WHERE trigger_source='cron'");
                    ConversationControlService::event(101,'manager_ghost_received','system',null,
                        ['read_ack_ms'=>$late+30,'delivery_via'=>'refresh']+$ack);
                    ConversationControlService::event(101,'manager_ghost_received','system',null,$ack);
                    $readOnly=$cohort();
                    preparedReplyCheck('the earliest source read after the window counts once without asserting visibility',
                        $readOnly['draft_receipts']===['read_ack_only'=>1,'shown_only'=>0,'both'=>0,'neither_observed'=>0]
                        &&$readOnly['counts']['shown_ms']===0&&$readOnly['counts']['read_ack_ms']===1
                        &&$readOnly['intervals_ms']['ready_to_read_ack']['p50']===$late-(int)$storedClaim['ready_ms']);
                    preparedReplyCheck('an open receipt is independent of a render and the later refresh',
                        ($readOnly['draft_receipt_via']['read_ack']??null)===['open'=>1,'refresh'=>0,'status'=>0,'preview'=>0,'unknown'=>0]
                        &&array_sum($readOnly['draft_receipt_via']['shown'])===0
                        &&$readOnly['intervals_ms']['received_to_visible']['n']===0);
                    $history=$pdo->prepare('INSERT INTO conversation_events(conversation_id,event_type,actor_type,actor_id,payload_json,created_at)
                        VALUES '.implode(',',array_fill(0,250,"(101,'manager_ghost_shown','manager','1',?,CURRENT_TIMESTAMP)")));
                    foreach ([['job_id'=>str_repeat('f',64),'shown_ms'=>$late],
                        ['job_id'=>$job,'shown_ms'=>$claim-1], ['job_id'=>$job,'shown_ms'=>$late+1],
                        ['job_id'=>strtoupper($job),'shown_ms'=>$claim]] as $payload) {
                        $values=array_fill(0,250,json_encode($payload,JSON_THROW_ON_ERROR));
                        for ($batch=0;$batch<20;++$batch) $history->execute($values);
                    }
                    ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                        ['job_id'=>$job,'shown_ms'=>$late,'delivery_via'=>'status','received_to_visible_ms'=>17]);
                    ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                        ['job_id'=>$job,'shown_ms'=>$late,'delivery_via'=>'open','received_to_visible_ms'=>2]);
                    $pdo->shownRowsRead=0;
                    $lateShown=ManagerGhostTriggerLatency::stats($pdo,$from,$until);
                    preparedReplyCheck('both receipts for the same ready version survive a long history',
                        array_values($lateShown['groups'])[0]['mine']['cron']['draft_receipts']['both']===1);
                    $first=array_values($lateShown['groups'])[0]['mine']['cron'];
                    preparedReplyCheck('the same version can have a pending read, a ready receipt and an observed impression',
                        $first['draft_pending_reads']===['open'=>['shown'=>1,'no_shown_observed'=>0],'refresh'=>$emptyRoute]
                        &&$first['counts']['read_ack_ms']===1&&$first['counts']['shown_ms']===1);
                    preparedReplyCheck('the first shown event supplies both its route and elapsed time even in a tie',
                        $first['draft_receipt_via']['shown']===['open'=>0,'refresh'=>0,'status'=>1,'preview'=>0,'unknown'=>0]
                        &&$first['draft_receipt_via']['read_ack']['open']===1
                        &&$first['intervals_ms']['received_to_visible']===['n'=>1,'p50'=>17,'p90'=>17,'p95'=>17]);
                    $lateShown=array_values($lateShown['groups'])[0]['mine']['cron']['intervals_ms']['webhook_to_shown'];
                    preparedReplyCheck('long impression history returns one row and preserves the earliest post-window show',
                        $pdo->shownRowsRead===1&&$lateShown['n']===1&&$lateShown['p50']===$late-($now-3014));
                    ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                        ['job_id'=>$job,'shown_ms'=>$claim]);
                    $pdo->shownRowsRead=0;
                    $firstShown=ManagerGhostTriggerLatency::stats($pdo,$from,$until);
                    $first=array_values($firstShown['groups'])[0]['mine']['cron'];
                    preparedReplyCheck('legacy first impressions never inherit newer browser diagnostics',
                        $first['draft_receipt_via']['shown']['unknown']===1
                        &&$first['intervals_ms']['received_to_visible']['n']===0);
                    $firstShown=array_values($firstShown['groups'])[0]['mine']['cron']['intervals_ms']['webhook_to_shown'];
                    preparedReplyCheck('the earliest exact-job show includes the claim boundary',
                        $pdo->shownRowsRead===1&&$firstShown['n']===1&&$firstShown['p50']===$claim-($now-3014));
                    foreach([['other',10],['open',-1],['refresh','12'],['status',86400001],['refresh',0],['preview',0]] as [$via,$duration]){
                        $pdo->exec("DELETE FROM conversation_events WHERE event_type='manager_ghost_shown'");
                        ConversationControlService::event(101,'manager_ghost_shown','manager',1,
                            ['job_id'=>$job,'shown_ms'=>$late,'delivery_via'=>$via,'received_to_visible_ms'=>$duration]);
                        $sample=$cohort();
                        preparedReplyCheck("only bounded integer durations from known routes are counted ($via $duration)",
                            $sample['draft_receipt_via']['shown'][$via==='other'?'unknown':$via]===1
                            &&$sample['intervals_ms']['received_to_visible']['n']===(int)($duration===0));
                    }
                } finally {
                    $pdo->shownRowsRead=null;
                    $pdo->rollBack();
                }
                preparedReplyCheck('cron aggregation uses the exact durable webhook save timestamp',
                    $cron['intervals_ms']['webhook_to_saved']['p50']===12);
                preparedReplyCheck('cron aggregation preserves missing cache and observed fallback counters',
                    $cron['counts']['cache_observed']===0&&$cron['counts']['fallback_observed']===1);
            }
            if($accept)ManagerGhostTextTelemetry::record(101,1,2,'accepted');
            $fence=ManagerGhostAuditService::fence($pdo,101,1);
            $q=$pdo->prepare("INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,channel,text)
                VALUES(3,101,'outbound','manager','1','telegram',?)");
            $q->execute([$reply]);unset($q);
            preparedReplyCheck($status.' requires the same sender',
                !ManagerGhostAuditService::record($pdo,3,101,2,2,$fence,$reply));
            preparedReplyCheck($status.' requires an impression before the send fence',
                !ManagerGhostAuditService::record($pdo,3,101,1,2,$beforeShown,$reply));
            preparedReplyCheck($status.' saves the auditable pair once',
                ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,$reply)
                &&!ManagerGhostAuditService::record($pdo,3,101,1,2,$fence,$reply));
            $summary=ManagerGhostAuditService::summary($pdo,10);
            preparedReplyCheck($status.' aggregate excludes bodies and counts just the saved pair',
                $summary['sample_count']===1&&$summary['counts'][$status]===1&&array_sum($summary['counts'])===1
                &&array_keys($summary)===['scope','limit','sample_count','counts']);
            $pairs=ManagerGhostAuditService::sample($pdo,10);
            $json=json_encode($pairs,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            preparedReplyCheck($status.' judge input keeps the classification and strips emails and joins',
                count($pairs)===1&&$pairs[0]['disposition']===$status&&$pairs[0]['sol_draft']===$draft
                &&!str_contains($json,'example.test')&&!str_contains($json,$job)&&!str_contains($json,'message_id'));
        }finally{$pdo->guard=true;}
        unset($pdo);
    }

    foreach(['Пожалуйста, не звоните мне больше.', 'Спасибо, больше не пишите.', 'Не пишите мне, пожалуйста!',
        'Спасибо! Прошу больше мне не писать.', 'Мы уже купили тур.'] as $stop){
        $pdo=preparedReplyFixture();
        $pdo->mutate("UPDATE messages SET text=".$pdo->quote($stop)." WHERE id=2");
        $job=ManagerAutomaticDraftService::request(101,2);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>throw new RuntimeException('unexpected inference'),
            static fn()=>throw new RuntimeException('unexpected fallback'));
        preparedReplyCheck('an explicit no-contact message generates no model call and no suggestion',
            $run['state']==='ready'&&$run['calls']===0&&$run['fallback']===0&&ManagerAutomaticDraftService::suggestion(101,1,2)===null);
    }

    // A bare thank-you or a request for a different contact channel needs
    // context. Only an unambiguous opt-out may short-circuit the provider.
    foreach(['Спасибо!', 'Спасибо, не звоните, пожалуйста, ответьте в чате. Сколько стоит?',
        'Спасибо, не звоните.', 'Прошу не звонить.'] as $mixed){
        $pdo=preparedReplyFixture();
        $pdo->mutate("UPDATE messages SET text='Сколько стоит? Ответьте здесь.' WHERE id=2");
        $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer',".$pdo->quote($mixed).",".
            $pdo->quote(gmdate('Y-m-d H:i:s',time()-1)).",'telegram',NULL,'synthetic','mixed')");
        $before=preparedReplySourceState($pdo);
        $job=ManagerAutomaticDraftService::request(101,3);
        $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'check_offer','draft'=>null]);
        preparedReplyCheck('contextual decision remains available after thanks or a new explicit question',
            $run['state']==='ready'&&$run['calls']===1&&$run['fallback']===0
            &&preparedReplySourceState($pdo)===$before);
    }

    $pdo=preparedReplyFixture();
    $pdo->mutate("UPDATE messages SET text='Больше не пишите' WHERE id=2");
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Можно снова спросить?',".
        $pdo->quote(gmdate('Y-m-d H:i:s',time()-1)).",'telegram','{\"type\":\"other\"}',NULL,'other-input')");
    $job=ManagerAutomaticDraftService::request(101,3);
    $run=ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'check_offer','draft'=>null]);
    preparedReplyCheck('an unknown newer input cannot inherit the prior deterministic stop',
        $run['state']==='ready'&&$run['calls']===1&&$run['fallback']===0);

    // Neither a greeting nor an unread reply target determines whether
    // someone answered the tourist's question. Use only their own words.
    foreach(['telegram','max'] as $channel){
        foreach([
            ['Добрый день! Я ваш менеджер.', 'Прошу не звонить.', false, 'check_offer'],
            ['Добрый день! Я ваш менеджер.', 'Больше не пишите.', true, 'no_contact'],
            ['Да, это цена за номер на двоих.', 'Спасибо!', false, 'no_contact'],
            ['Да, это цена за номер на двоих.', 'Спасибо, а есть номер дешевле?', false, 'check_offer'],
        ] as [$reply,$last,$quoted,$action]){
            $pdo=preparedReplyFixture($channel);
            $pdo->mutate("UPDATE messages SET text='Это цена за номер на двоих? Ответьте здесь.' WHERE id=2");
            $meta=$quoted ? $pdo->quote('{"type":"message","linked_message":{"type":"reply"}}') : 'NULL';
            $pdo->mutate("INSERT INTO messages VALUES(3,101,'outbound','manager',".$pdo->quote($reply).",".
                $pdo->quote(gmdate('Y-m-d H:i:s',time()-2)).",'$channel',NULL,'1','manager-reply'),".
                "(4,101,'inbound','customer',".$pdo->quote($last).",".
                $pdo->quote(gmdate('Y-m-d H:i:s',time()-1)).",'$channel',$meta,'synthetic','follow-up')");
            $before=preparedReplySourceState($pdo);
            $job=ManagerAutomaticDraftService::request(101,4);
            $seen=[];
            $stub=static function(string $instructions,array $context)use(&$seen,$action,$quoted):array{
                $seen=array_column($context['messages'],'text','id');
                return $action==='no_contact'&&!$quoted ? ['next_action'=>'no_contact','draft'=>null]
                    : ['next_action'=>'check_offer','draft'=>'Для ответа нужна цена за номер на двоих.'];
            };
            $run=ManagerAutomaticDraftService::run($job,true,$stub);
            $shown=ManagerAutomaticDraftService::suggestion(101,1,4);
            preparedReplyCheck($channel.' preserves contact scope and context after manager message: '.$last,
                $run['state']==='ready'&&$run['calls']===($quoted?0:1)&&$run['fallback']===0
                &&($quoted ? !$seen : (isset($seen[2])&&$seen[3]===$reply&&$seen[4]===$last))
                &&($action==='no_contact' ? $shown===null : ($shown['next_action']??null)===$action)
                &&preparedReplySourceState($pdo)===$before);
        }
    }

    // The stub verifies the evidence boundary, including the second turn.
    foreach(['telegram','max'] as $channel){
        $pdo=preparedReplyFixture($channel);
        $original='Из Уфы, только прямой рейс, двое взрослых и ребёнок 8 лет, 8 дней и 7 ночей, вернуться до 20 июня. Сколько стоит?';
        $correction='Спасибо! Меняем только вылет на Казань.';
        $pdo->mutate('UPDATE messages SET text='.$pdo->quote($original).' WHERE id=2');
        $first=ManagerAutomaticDraftService::request(101,2);
        $inputs=[];
        $capture=static function(string $instructions,array $context,array $images,bool $fast) use (&$inputs):array {
            $body=ManagerDraftClient::automaticBody($instructions,$context,$images,$fast);
            $wire=json_decode($body['input'][2]['content'][0]['text'],true,512,JSON_THROW_ON_ERROR);
            $inputs[] = array_column($wire['messages'],'text','id');
            return ['next_action'=>'check_offer','draft'=>null];
        };
        $one=ManagerAutomaticDraftService::run($first,true,$capture);
        $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer',".$pdo->quote($correction).",".
            $pdo->quote(gmdate('Y-m-d H:i:s',time()-1)).",'$channel',NULL,'synthetic','change-city')");
        $second=ManagerAutomaticDraftService::request(101,3);
        $two=ManagerAutomaticDraftService::run($second,true,$capture);
        preparedReplyCheck($channel.' fast Ghost isolates each version and retains the original constraints alongside a correction',
            $first!==$second && $one['state']==='ready' && $two['state']==='ready'
            && count($inputs)===2 && !isset($inputs[0][3])
            && ($inputs[0][2]??null)===$original && ($inputs[1][2]??null)===$original
            && ($inputs[1][3]??null)===$correction
            && ManagerAutomaticDraftService::suggestion(101,1,3)===null);
    }

    $pdo=preparedReplyFixture();
    $now=(int)(microtime(true)*1000);
    $clocked=static function(int $quiet)use($pdo,$now):void {
        $pdo->guard=false;
        try{
            $q=$pdo->prepare('UPDATE messages SET metadata_json=? WHERE id=2');
            $q->execute([json_encode(ManagerAutomaticDraftDispatch::stampWebhookMessage(
                ['type'=>'message','_ghost_quiet_ms'=>$quiet],$now,$now-20),JSON_THROW_ON_ERROR)]);
        }finally{$pdo->guard=true;}
    };
    $clocked(1000);
    $mine=ManagerPreparedReplyService::inboundQuietGate(101,2);
    $clocked(2500); // Assigned now, but this message was received while waiting.
    $waiting=ManagerPreparedReplyService::inboundQuietGate(101,2);
    preparedReplyCheck('the inbound clock keeps the original lane window even after an assignment',
        ($mine['remaining_ms']??0)>500&&$mine['remaining_ms']<=1000
        &&($waiting['remaining_ms']??0)>2000&&$waiting['remaining_ms']<=2500
        &&($waiting['clock']['received_ms']??null)===$now-20);
    $clocked(300);
    $fast=ManagerPreparedReplyService::inboundQuietGate(101,2);
    preparedReplyCheck('new inputs keep the 300 ms window at the worker gate',
        ($fast['series_end_ms']??null)===$now+300&&($fast['remaining_ms']??301)<=300);
}

function preparedReplyAutomaticFreshness(): void
{
    foreach (['archive','answered','callback','start','bot_started'] as $case) {
        $pdo=preparedReplyFixture();
        if ($case==='archive') $pdo->mutate("UPDATE messages SET created_at='2020-01-01 00:00:00'");
        elseif ($case==='answered') $pdo->mutate("INSERT INTO messages VALUES(3,101,'outbound','manager','Ответ уже дан','2026-10-19 10:02:00','telegram',NULL,'synthetic','synthetic')");
        else $pdo->mutate("UPDATE messages SET metadata_json='{\"type\":\"$case\"}' WHERE id=2");
        $before=preparedReplySourceState($pdo);
        $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
        preparedReplyCheck($case.' is not automatic preparation merely because it is still active',
            ($pass['ok']??false)&&($pass['candidate_count']??-1)===0&&($pass['queue']['inserted']??-1)===0
            &&ManagerPreparedReplyService::pending(20)['jobs']===[]&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
        preparedReplyCheck($case.' remains available to explicit manual AI', (preparedReplySnapshot()['ok']??false));
    }
    $pdo=preparedReplyFixture();$snap=preparedReplySnapshot();$job=preparedReplyQueue($snap);
    $pdo->mutate("UPDATE messages SET created_at='2020-01-01 00:00:00' WHERE id=2");
    $before=preparedReplySourceState($pdo);$cache=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    preparedReplyCheck('today-created legacy job cannot expose archived source context or save a reply',
        ManagerPreparedReplyService::pending(20)['jobs']===[]&&!(ManagerPreparedReplyService::context($job)['ok']??false)
        &&!(ManagerPreparedReplyService::complete($job,$snap['revision'],preparedReplyProposal())['ok']??false)
        &&$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()===$cache&&preparedReplySourceState($pdo)===$before);
    foreach(['audio','photo','file'] as $type){
        $pdo=preparedReplyFixture();$pdo->guard=false;
        $pdo->prepare("UPDATE messages SET text='',metadata_json=? WHERE id=2")->execute([json_encode(['attachments'=>[['type'=>$type]]],JSON_THROW_ON_ERROR)]);
        $pdo->guard=true;$before=preparedReplySourceState($pdo);
        $pass=ManagerPreparedReplyService::collectAndEnqueue([1]);
        preparedReplyCheck($type.' customer attachment is not discarded because text is empty',($pass['ok']??false)&&$pass['queue']['inserted']===1&&preparedReplySourceState($pdo)===$before&&$pdo->sourceWriteAttempts===0);
    }
}

function preparedReplySelectionFixture(): array
{
    $pdo = preparedReplyFixture();
    $pdo->mutate("UPDATE messages SET text='Варианты https://qui-quo.ru/AAAA-0001' WHERE id=1; UPDATE messages SET text='Какой вариант лучше для двоих на 7 ночей в пределах 200000 рублей?' WHERE id=2");
    $snapshot = preparedReplySnapshot();
    return [$pdo, $snapshot, preparedReplyQueue($snapshot)];
}

function preparedReplyWaitingFixture(): array
{
    $pdo = preparedReplyFixture();
    $pdo->mutate("UPDATE conversations SET manager_id=NULL,status='waiting_manager'");
    $snapshot = ManagerAiDraftContextService::preparationSnapshot(101,0);
    $queued = ManagerPreparedReplyService::enqueue([preparedReplyRow($snapshot,['manager_id'=>0])]);
    if (empty($snapshot['ok']) || empty($queued['job_ids'][0])) throw new RuntimeException('FAIL waiting fixture captures and queues real unassigned enquiry');
    return [$pdo,$snapshot,$queued['job_ids'][0]];
}

function preparedReplyWaitingRun(): void
{
    $capturedAtUtc = gmdate('Y-m-d H:i:s');
    [$pdo,$waiting,$job] = preparedReplyWaitingFixture();
    $sourceBefore = preparedReplySourceState($pdo);
    preparedReplyCheck('unassigned preparation does not grant manual reply rights to manager or admin', empty(ManagerAiDraftContextService::snapshot(101,1)['ok']) && empty(ManagerAiDraftContextService::snapshot(101,2)['ok']));
    $pending = ManagerPreparedReplyService::pending(20);
    $context = ManagerPreparedReplyService::context($job);
    preparedReplyCheck('worker can read current waiting enquiry without assigning an administrator', ($pending['jobs'][0]['manager_id'] ?? -1) === 0 && ($context['ok'] ?? false) && $context['preparation_scope'] === 'unassigned_waiting' && $context['revision'] === $waiting['revision'] && preparedReplySourceState($pdo) === $sourceBefore);
    $ordinary = ManagerDraftPilotCollector::collect($pdo,[1,2],20,null,null,$capturedAtUtc);
    $both = ManagerDraftPilotCollector::collect($pdo,[1,2],20,null,null,$capturedAtUtc,true);
    preparedReplyCheck('cron opt-in includes waiting inbound enquiries while old pilot scope is unchanged', ($ordinary['exported_count'] ?? -1) === 0 && ($both['exported_count'] ?? 0) === 1 && $both['conversations'][0]['assigned_manager_id'] === 0 && $both['conversations'][0]['revision'] === $waiting['revision'] && preparedReplySourceState($pdo) === $sourceBefore && $pdo->sourceWriteAttempts === 0);
    $proposal = preparedReplyProposal();
    preparedReplyCheck('unassigned private proposal saves without customer or ownership writes', (ManagerPreparedReplyService::complete($job,$waiting['revision'],$proposal)['ok'] ?? false) && preparedReplySourceState($pdo) === $sourceBefore && $pdo->sourceWriteAttempts === 0);
    preparedReplyCheck('waiting proposal does not bypass composer ownership', !(ManagerPreparedReplyService::prepared(101,1,$waiting)['prepared'] ?? false) && !(ManagerPreparedReplyService::prepared(101,2,$waiting)['prepared'] ?? false));
    $pdo->mutate("UPDATE conversations SET manager_id=1,status='manager'");
    $taken = preparedReplySnapshot();
    $ready = ManagerPreparedReplyService::prepared(101,1,$taken);
    preparedReplyCheck('real take retains identical evidence but creates an owner-specific insertion revision', $taken['preparation_revision'] === $waiting['revision'] && $taken['revision'] !== $waiting['revision'] && ($ready['proposal'] ?? null) === $proposal && $ready['revision'] === $taken['revision'] && $ready['latest_message_id'] === 2);
    preparedReplyCheck('take invalidates old worker completion and old client revision', !(ManagerPreparedReplyService::context($job)['ok'] ?? false) && !(ManagerPreparedReplyService::complete($job,$waiting['revision'],$proposal)['ok'] ?? false) && !(ManagerPreparedReplyService::prepared(101,1,$waiting)['prepared'] ?? false));
    preparedReplyCheck('another visible administrator cannot consume the new owner draft', !(ManagerPreparedReplyService::prepared(101,2,$taken)['prepared'] ?? false) && !(ManagerPreparedReplyService::prepared(101,3,$taken)['prepared'] ?? false));

    [$pdo,$waiting,$job] = preparedReplyWaitingFixture();
    $pdo->mutate("INSERT INTO conversations SELECT 2,customer_id,project_key,source_id,channel,entry_channel,attribution_region,attribution_campaign,'manager',lead_stage_key,1,started_at,last_message_at,closed_at,'OTHER PRIVATE',is_test FROM conversations WHERE id=101; INSERT INTO messages VALUES(3,2,'inbound','customer','Нужен тур на двоих','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE'); UPDATE managers SET is_working=0 WHERE id=1");
    $pdo->guard=false;$pdo->prepare('UPDATE messages SET created_at=? WHERE id=3')->execute([$capturedAtUtc]);$pdo->guard=true;
    $mixed = ManagerDraftPilotCollector::collect($pdo,[1,2],20,null,null,$capturedAtUtc,true);
    $owners = array_column($mixed['conversations'] ?? [],'assigned_manager_id'); sort($owners);
    preparedReplyCheck('one bounded cron batch includes waiting and assigned off-shift enquiries', ($mixed['candidate_count'] ?? 0) === 2 && ($mixed['exported_count'] ?? 0) === 2 && $owners === [0,1] && $pdo->sourceWriteAttempts === 0);
    foreach ([
        'callback'=>"UPDATE messages SET metadata_json='{\"type\":\"callback\"}' WHERE id=2",
        'bot_started'=>"UPDATE messages SET metadata_json='{\"type\":\"bot_started\"}' WHERE id=2",
        'no_customer_text'=>"DELETE FROM messages WHERE sender_type='customer'",
        'already_answered'=>"INSERT INTO messages VALUES(3,101,'outbound','manager','Уже ответили','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')",
    ] as $case=>$sql) {
        [$pdo,$waiting,$job] = preparedReplyWaitingFixture(); $pdo->mutate($sql);
        $batch = ManagerDraftPilotCollector::collect($pdo,[1,2],20,null,null,$capturedAtUtc,true);
        preparedReplyCheck($case.' does not manufacture unassigned reply work', ($batch['candidate_count'] ?? -1) === 0 && ($batch['exported_count'] ?? -1) === 0 && $pdo->sourceWriteAttempts === 0);
    }

    foreach ([
        'source_text'=>"UPDATE messages SET text='Теперь нужен только отель' WHERE id=2",
        'source_metadata'=>"UPDATE messages SET metadata_json='{\"edited_at\":\"changed\"}' WHERE id=2",
        'new_customer'=>"INSERT INTO messages VALUES(3,101,'inbound','customer','Бюджет изменился','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')",
        'manager_reply'=>"INSERT INTO messages VALUES(3,101,'outbound','manager','Отправленные варианты','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')",
        'different_source'=>"UPDATE conversations SET source_id=999",
        'expired_cache'=>"UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00'",
        'revoked_owner'=>'DELETE FROM manager_projects WHERE manager_id=1',
    ] as $case=>$sql) {
        [$pdo,$waiting,$job] = preparedReplyWaitingFixture();
        ManagerPreparedReplyService::complete($job,$waiting['revision'],$proposal);
        $pdo->mutate("UPDATE conversations SET manager_id=1,status='manager'");
        $pdo->mutate($sql);
        $current = preparedReplySnapshot();
        preparedReplyCheck($case.' prevents stale waiting-draft carryover after take', !(ManagerPreparedReplyService::prepared(101,1,$current)['prepared'] ?? false) && $pdo->sourceWriteAttempts === 0 && !$pdo->inTransaction());
    }
    foreach ([
        'admin_revoked'=>'DELETE FROM manager_projects WHERE manager_id=2',
        'admin_inactive'=>'UPDATE managers SET is_active=0 WHERE id=2',
        'admin_demoted'=>"UPDATE managers SET role='manager' WHERE id=2",
        'project_inactive'=>'UPDATE projects SET is_active=0 WHERE id=1',
        'test_conversation'=>'UPDATE conversations SET is_test=1',
        'closed'=>"UPDATE conversations SET status='closed'",
        'self_service'=>"UPDATE conversations SET status='ai'",
    ] as $case=>$sql) {
        [$pdo,$waiting,$job] = preparedReplyWaitingFixture();
        $pdo->mutate($sql);
        $cacheBefore = $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
        preparedReplyCheck($case.' blocks waiting context and saving without repair', !(ManagerPreparedReplyService::context($job)['ok'] ?? false) && !(ManagerPreparedReplyService::complete($job,$waiting['revision'],$proposal)['ok'] ?? false) && $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $cacheBefore && $pdo->sourceWriteAttempts === 0);
    }
}

/** Synthetic native inquiry using the canonical import/publication boundaries. */
function preparedReplyHotelFixture(bool $waiting = false): array
{
    require_once dirname(__DIR__).'/services/ManagerTourSelectionPublicationDraft.php';
    require_once dirname(__DIR__).'/services/ManagerTourSelectionImportDraft.php';
    $pdo=preparedReplyFixture();
    $observation=[
        'adapter'=>'tourvisor-snapshot-v1',
        'url'=>'https://pro.tourvisor.ru/search?ts_dosearch=1&s_form_mode=0&s_nights_from=11&s_nights_to=11&s_directflight=0&s_regular=1&x_hotel_codes=9374&s_j_date_from=29.10.2026&s_j_date_to=29.10.2026&s_adults=2&s_meal=7&s_flyfrom=1&s_country=1',
        'observed_at'=>'2026-10-18T11:00:00Z','quote_id'=>'tv-snapshot-1234567890',
        'keys'=>['hotel'=>'9374','meal'=>'7','departure'=>'1','country'=>'1','operator'=>'13'],
        'offer'=>['hotel'=>'SUNRISE ARABIAN BEACH RESORT','destination'=>'Египет, Шарм-эль-Шейх','departure'=>'Москва',
            'date_from'=>'2026-10-29','nights'=>11,'adults'=>2,'child_ages'=>[],'room'=>'Family Suite',
            'meal'=>'AI - Все Включено','amount'=>'160000','currency'=>'RUB','stars'=>5],
        'raw'=>['hotel'=>'SUNRISE ARABIAN BEACH RESORT 5*','destination'=>'Египет, Шарм-эль-Шейх','date'=>'29 октября',
            'nights'=>'11 ночей','room'=>'Family Suite','meal'=>'AI - Все Включено','party'=>'2 взрослых',
            'price'=>'160 000 РУБ','price_basis'=>'за номер','base_price'=>'144 000 РУБ','fuel_price'=>'16 000 РУБ',
            'tariff'=>'Synthetic tariff','flight_alternatives'=>'Synthetic unselected flights','party_price_confirmation'=>'one_room_two_adults'],
        'photos'=>array_map(static fn(int $i): string=>'https://static.tourvisor.ru/hotel_pics/verybig/1/9374-'.$i.'.jpg',[1,2,3]),
    ];
    $normalized=ManagerTourSelectionImportDraft::normalize($observation);
    if ($normalized===null) throw new RuntimeException('FAIL prepared hotel source fixture');
    $offer=$normalized['offer'];$offer['import_source']=ManagerTourSelectionImportDraft::source($normalized);
    $publication=ManagerTourSelectionPublicationDraft::build(['title'=>'Synthetic hotel publication','intro'=>'','offers'=>[$offer]]);
    if (empty($publication['ok'])) throw new RuntimeException('FAIL prepared hotel publication fixture');
    unset($publication['ok']);
    $s=$publication['offers'][0]['snapshot'];$d=$s['quoted_details'];
    $public=['index'=>0,'hotel'=>$s['hotel'],'departure'=>$s['departure'],'date_from'=>$s['date_from'],
        'nights'=>$s['nights'],'adults'=>$s['adults'],'children'=>count($s['child_ages']),'room'=>$s['room'],'meal'=>$s['meal'],
        'amount'=>$s['amount'],'currency'=>$s['currency'],'rationale'=>$s['rationale'],'compromise'=>$s['compromise'],
        'destination'=>$d['destination'],'flights'=>$d['flights'],'inclusions'=>$d['inclusions'],'constraints'=>$d['constraints'],
        'observed_at'=>$d['observed_at'],'price_verified'=>false];
    $publicationId=str_repeat('d',32);
    $pdo->guard=false;
    try {
        // This optional table exists only in these fixtures; old captures must
        // continue to treat absent source schema as unknown without repairing it.
        $pdo->exec('CREATE TABLE manager_tour_selection_publications(publication_id CHAR(32) PRIMARY KEY,conversation_id INTEGER,draft_version INTEGER,draft_hash CHAR(64),created_by_manager_id INTEGER,binding_json TEXT,selection_json TEXT,created_at TEXT)');
        $pdo->exec("INSERT INTO conversations SELECT 102,customer_id,project_key,source_id,channel,entry_channel,attribution_region,attribution_campaign,status,lead_stage_key,manager_id,started_at,last_message_at,closed_at,'PRIVATE donor chat',is_test FROM conversations WHERE id=101");
        $pdo->prepare('INSERT INTO manager_tour_selection_publications VALUES(?,?,?,?,?,?,?,?)')->execute([
            $publicationId,102,1,str_repeat('e',64),1,
            json_encode(['project_key'=>'anytour','channel'=>'telegram','external_chat_id'=>'PRIVATE donor chat','external_user_id'=>'PRIVATE donor user'],JSON_THROW_ON_ERROR),
            json_encode($publication,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),'2026-10-19 09:59:00',
        ]);
        $payload=['schema'=>1,'entry_key'=>str_repeat('f',64),'publication_id'=>$publicationId,'link_version'=>1,'variant'=>1,'public_offer'=>$public];
        $pdo->prepare('INSERT INTO conversation_events VALUES(?,?,?,?,?,?)')->execute([
            999,101,'tour_web_inquiry','customer',json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'2026-10-19 10:01:00',
        ]);
        $pdo->prepare('UPDATE messages SET text=?,metadata_json=? WHERE id=2')->execute([
            'Обращение из веб-подборки · вариант 1: '.$public['hotel'],
            json_encode(['type'=>'tour_web_inquiry','native_event_type'=>'bot_started','publication_id'=>$publicationId,'variant'=>1,'link_version'=>1],JSON_THROW_ON_ERROR),
        ]);
        if ($waiting) $pdo->exec("UPDATE conversations SET manager_id=NULL,status='waiting_manager' WHERE id=101");
    } finally { $pdo->guard=true; }
    $snapshot=$waiting?ManagerAiDraftContextService::preparationSnapshot(101,0):preparedReplySnapshot();
    $queued=ManagerPreparedReplyService::enqueue([preparedReplyRow($snapshot,['manager_id'=>$waiting?0:1])]);
    if (empty($snapshot['ok'])||empty($queued['job_ids'][0])) throw new RuntimeException('FAIL prepared hotel capture and queue');
    return [$pdo,$snapshot,$queued['job_ids'][0],$publication];
}

function preparedReplyHotelRun(): void
{
    [$pdo,$snapshot,$job]=preparedReplyHotelFixture();
    $sourceBefore=preparedReplySourceState($pdo);
    $publicationBefore=$pdo->query('SELECT * FROM manager_tour_selection_publications')->fetchAll();
    $cacheBefore=$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    $worker=ManagerPreparedReplyService::context($job);$hotel=$worker['context']['hotel_reference']??[];
    $manual=$snapshot['reference_context']->forContext($snapshot['context'])['hotel_reference']??[];
    preparedReplyCheck('prepared worker receives the same exact hotel facts sources and revision as manual capture',
        ($worker['ok']??false)&&$worker['revision']===$snapshot['revision']&&$hotel===$manual
        &&($hotel['hotel_ref']??null)===['catalog'=>'anytour','id'=>1554]
        &&count($hotel['facts']??[])===6&&count($hotel['sources']??[])===3);
    preparedReplyCheck('hotel worker input is private-minimized and reading does not persist evidence or mutate the source',
        !str_contains(json_encode($worker,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),'PRIVATE')
        &&preparedReplySourceState($pdo)===$sourceBefore
        &&$pdo->query('SELECT * FROM manager_tour_selection_publications')->fetchAll()===$publicationBefore
        &&$pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()===$cacheBefore
        &&$pdo->sourceWriteAttempts===0&&!$pdo->inTransaction());
    // A supplied proposal proves the cache/read boundary, not model semantics.
    $proposal=preparedReplyProposal(['draft'=>'По опубликованной планировке в Family Suite две спальни с соединяющей дверью. Допустимый состав и условия на ваши даты нужно проверить.',
        'next_action'=>'check_offer','reason'=>'Сохранены область категории и неизвестная применимость.','checks'=>['Уточнить допуск состава по выбранному тарифу.']]);
    $saved=ManagerPreparedReplyService::complete($job,$snapshot['revision'],$proposal);
    $ready=ManagerPreparedReplyService::prepared(101,1,$snapshot);
    preparedReplyCheck('hotel-informed controlled proposal saves and reads through the ordinary eight-field cache',
        ($saved['ok']??false)&&($ready['proposal']??null)===$proposal
        &&preparedReplySourceState($pdo)===$sourceBefore&&$pdo->sourceWriteAttempts===0);
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Теперь другой отель','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')");
    preparedReplyCheck('a new customer intent rejects the old ready hotel proposal at fresh insertion lookup',
        !(ManagerPreparedReplyService::prepared(101,1,$snapshot)['prepared']??false)&&$pdo->sourceWriteAttempts===0);

    foreach (['new_customer_intent','same_message_metadata','frozen_publication_version'] as $case) {
        [$pdo,$snapshot,$job,$publication]=preparedReplyHotelFixture();
        if ($case==='new_customer_intent') $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Рассмотрим другой отель','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')");
        elseif ($case==='same_message_metadata') $pdo->mutate("UPDATE messages SET metadata_json='{\"type\":\"tour_web_inquiry\",\"native_event_type\":\"bot_started\",\"publication_id\":\"".str_repeat('d',32)."\",\"variant\":2,\"link_version\":1}' WHERE id=2");
        else {
            $publication['title']='Changed immutable publication version';
            $pdo->guard=false;
            try {$pdo->prepare('UPDATE manager_tour_selection_publications SET selection_json=?')->execute([json_encode($publication,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)]);}
            finally {$pdo->guard=true;}
        }
        $current=preparedReplySnapshot();
        preparedReplyCheck($case.' changes hotel evidence revision even when the visible message ID is unchanged',
            ($current['ok']??false)&&$current['revision']!==$snapshot['revision']
            &&$current['preparation_revision']!==$snapshot['preparation_revision']
            &&($case==='new_customer_intent'||$current['latest_message_id']===$snapshot['latest_message_id']));
        preparedReplyCheck($case.' refuses old worker context and completion without source repair',
            (ManagerPreparedReplyService::context($job)['error']??'')==='stale_context'
            &&(ManagerPreparedReplyService::complete($job,$snapshot['revision'],$proposal)['error']??'')==='stale_context'
            &&$pdo->sourceWriteAttempts===0&&!$pdo->inTransaction());
    }

    [$pdo,$waiting,$job]=preparedReplyHotelFixture(true);
    $worker=ManagerPreparedReplyService::context($job);
    preparedReplyCheck('unassigned waiting worker can read its own accepted hotel inquiry without assigning anyone',
        ($worker['ok']??false)&&($worker['context']['hotel_reference']['status']??'')==='available'
        &&(int)$pdo->query('SELECT COUNT(*) FROM conversations WHERE id=101 AND manager_id IS NOT NULL')->fetchColumn()===0);
    preparedReplyCheck('waiting hotel proposal completes through the existing owner-free preparation boundary',
        (ManagerPreparedReplyService::complete($job,$waiting['revision'],$proposal)['ok']??false));
    $pdo->mutate("UPDATE conversations SET manager_id=1,status='manager' WHERE id=101");
    $taken=preparedReplySnapshot();$ready=ManagerPreparedReplyService::prepared(101,1,$taken);
    preparedReplyCheck('lawful take preserves hotel preparation evidence while creating a fresh owner insertion revision',
        $taken['preparation_revision']===$waiting['revision']&&$taken['revision']!==$waiting['revision']
        &&($ready['proposal']??null)===$proposal&&$ready['revision']===$taken['revision']
        &&$pdo->sourceWriteAttempts===0);
    preparedReplyCheck('hotel continuity never permits the old waiting worker or old owner-free client revision',
        !(ManagerPreparedReplyService::context($job)['ok']??false)
        &&!(ManagerPreparedReplyService::complete($job,$waiting['revision'],$proposal)['ok']??false)
        &&!(ManagerPreparedReplyService::prepared(101,1,$waiting)['prepared']??false));
}

function preparedReplySelectionRun(): void
{
    $html = '<div class="tour"><b class="name">Synthetic Hotel</b><div class="details"><span class="room">2 взрослых, стандарт</span><span class="nights">7 ночей</span><span class="price">190000 RUB</span></div><div class="details"><span class="room">2 взрослых, улучшенный</span><span class="price">210000 RUB</span></div></div>';
    [$pdo, $snapshot, $job] = preparedReplySelectionFixture();
    $sourceBefore = preparedReplySourceState($pdo);
    $cacheBefore = $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll();
    $reads = 0;
    $transport = static function(array $urls) use (&$reads, $pdo, $html): array {
        ++$reads;
        preparedReplyCheck('selection network read holds no database transaction', !$pdo->inTransaction());
        preparedReplyCheck('only canonical retained selection URL reaches transport', $urls === ['https://qui-quo.ru/AAAA-0001']);
        return [$urls[0]=>['status'=>200,'type'=>'text/html','html'=>$html]];
    };
    $context = ManagerPreparedReplyService::context($job, $transport);
    $input = $context['context'] ?? [];
    $page = $input['selection_snapshots'][0] ?? [];
    preparedReplyCheck('worker receives distinct observed card variants bound to source message', ($context['ok'] ?? false) && $reads === 1 && count($page['offers'] ?? []) === 2 && $page['source_messages'] === [['message_id'=>1,'sender_type'=>'manager','sent_at'=>'2026-10-19 10:00:00']] && $page['offers'][0]['hotel'] === 'Synthetic Hotel' && $page['offers'][0]['price_amount'] === '190000' && $page['offers'][1]['price_amount'] === '210000');
    preparedReplyCheck('worker card fields retain unknown price basis and current availability', $page['historical_send_snapshot'] === false && $page['current_price_verified'] === false && $page['offers'][0]['price_basis'] === null && !$input['selections_link_unread'] && !$input['messages'][0]['selections_link_unread']);
    $serialized = json_encode($context, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    preparedReplyCheck('worker sees no raw URL HTML or contact data', !str_contains($serialized, 'qui-quo.ru') && !str_contains($serialized, 'AAAA-0001') && !str_contains($serialized, '<div') && !str_contains($serialized, 'PRIVATE') && !isset($input['selection_sources']));
    preparedReplyCheck('page observation leaves canonical revision and source/cache data unchanged', $context['revision'] === $snapshot['revision'] && preparedReplySourceState($pdo) === $sourceBefore && $pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll() === $cacheBefore && $pdo->sourceWriteAttempts === 0);
    ManagerPreparedReplyService::context($job, $transport);
    preparedReplyCheck('explicit worker reread makes a new observation rather than reusing a page cache', $reads === 2);
    $proposal = preparedReplyProposal(['should_draft'=>false,'draft'=>null,'next_action'=>'check_offer','reason'=>'Сопоставить два номера и подтвердить цену.','checks'=>['Проверить единицу цены и наличие.'],'evidence_message_ids'=>[1,2]]);
    $saved = ManagerPreparedReplyService::complete($job, $snapshot['revision'], $proposal);
    $ready = ManagerPreparedReplyService::prepared(101, 1, $snapshot);
    preparedReplyCheck('card-informed eight-field proposal saves without persisting page contents', ($saved['ok'] ?? false) && ($ready['proposal'] ?? null) === $proposal && !str_contains(json_encode($pdo->query('SELECT * FROM manager_prepared_replies')->fetchAll()), 'Synthetic Hotel') && $pdo->sourceWriteAttempts === 0);

    foreach (['failure','exception','unavailable','office','unsupported'] as $case) {
        [$pdo, $snapshot, $job] = preparedReplySelectionFixture();
        if ($case === 'office' || $case === 'unsupported') {
            $pdo->mutate($case === 'office' ? "UPDATE messages SET text='Где у вас офис?' WHERE id=2" : "UPDATE messages SET text='Варианты https://qui-quo.ru/AAAA-0001?private=1' WHERE id=1");
            $snapshot = preparedReplySnapshot(); $job = preparedReplyQueue($snapshot);
        }
        $reads = 0;
        $out = ManagerPreparedReplyService::context($job, static function(array $urls) use (&$reads, $case): array {
            ++$reads;
            if ($case === 'exception') throw new RuntimeException('PRIVATE_NETWORK_DETAIL');
            return $case === 'unavailable' ? [$urls[0]=>['status'=>404]] : [];
        });
        preparedReplyCheck($case.' preserves usable context and honest unread evidence', ($out['ok'] ?? false) && $out['context']['selections_link_unread'] && !str_contains(json_encode($out), 'PRIVATE_NETWORK_DETAIL') && $pdo->sourceWriteAttempts === 0);
        if ($case === 'office' || $case === 'unsupported') preparedReplyCheck($case.' never calls selection transport', $reads === 0);
    }

    foreach ([
        'message_edit'=>"UPDATE messages SET text='Варианты https://qui-quo.ru/BBBB-0002' WHERE id=1",
        'new_inbound'=>"INSERT INTO messages VALUES(3,101,'inbound','customer','Другие даты.','2026-10-19 10:02:00','telegram',NULL,'PRIVATE','PRIVATE')",
        'manager_reassigned'=>'UPDATE conversations SET manager_id=2',
        'manager_revoked'=>'DELETE FROM manager_projects WHERE manager_id=1',
        'closed'=>"UPDATE conversations SET status='closed'",
        'test_conversation'=>'UPDATE conversations SET is_test=1',
        'expired'=>"UPDATE manager_prepared_replies SET expires_at='2000-01-01 00:00:00'",
        'completed'=>"UPDATE manager_prepared_replies SET status='ready'",
    ] as $case=>$sql) {
        [$pdo, $snapshot, $job] = preparedReplySelectionFixture();
        $out = ManagerPreparedReplyService::context($job, static function(array $urls) use ($pdo, $sql, $html): array {
            $pdo->mutate($sql);
            return [$urls[0]=>['status'=>200,'type'=>'text/html','html'=>$html]];
        });
        preparedReplyCheck($case.' during page read cannot expose stale card/transcript context', ($out['ok'] ?? true) === false && !isset($out['context']) && !str_contains(json_encode($out), 'Synthetic Hotel') && $pdo->sourceWriteAttempts === 0 && !$pdo->inTransaction());
    }
}

if(defined('MANAGER_PREPARED_FIXTURE_ONLY'))return;

try {
    preparedReplyRun();
    // The same behavior suite runs against MySQL only when explicitly enabled.
    // CI should provision a fresh maxbot_prepared_test[_suffix] database first.
    if (getenv('PREPARED_REPLY_MYSQL_DSN') !== false && getenv('PREPARED_REPLY_MYSQL_DSN') !== '') {
        PreparedReplyPdo::$mysqlFixture = true;
        preparedReplyRun();
    }
    // A cross-window receipt uses its own SQLite fixture, once per suite.
    (static function (): void {
        require __DIR__.'/ghost_followup.php';
    })();
} catch (Throwable $error) {
    fwrite(STDERR, ($error instanceof RuntimeException && str_starts_with($error->getMessage(),'FAIL ') ? $error->getMessage() : 'FAIL synthetic prepared-reply fixture')."\n");
    // Diagnostics stay inside this synthetic fixture; never include trace arguments or raw inputs.
    $diagnosticMessage = substr($error->getMessage(), 0, 2048);
    if (!($error instanceof PDOException || $error instanceof Error
        || in_array($diagnosticMessage, ['unsafe_mysql_fixture_database','invalid_mysql_fixture_schema','missing_mysql_fixture_migration','fixture_rejected_source_write','synthetic_snapshot_failure'], true))) {
        $diagnosticMessage = '[unrecognized message redacted]';
    }
    $diagnosticMessage = preg_replace(
        ['~\b(?:mysql|pgsql|sqlite):[^\r\n]*~i','~https?://\S+~i','~\b(?:password|passwd|pwd|token|secret|authorization|dsn)\b(?:\s*[:=]\s*|\s+)\S+~i',"~'[^']*(?:'|$)|\"[^\"]*(?:\"|$)~s",'~[\x00-\x1f\x7f]~'],
        ['[dsn]','[url]','[credential]','[quoted]',' '], $diagnosticMessage
    ) ?? '[message redacted]';
    $diagnosticFrames = [];
    foreach (array_slice($error->getTrace(), 0, 4) as $diagnosticFrame) {
        $diagnosticFrames[] = ['class'=>substr((string)($diagnosticFrame['class'] ?? ''),0,96),'function'=>substr((string)($diagnosticFrame['function'] ?? ''),0,96),
            'file'=>substr(basename(str_replace('\\','/',(string)($diagnosticFrame['file'] ?? ''))),0,80),'line'=>(int)($diagnosticFrame['line'] ?? 0)];
    }
    $diagnosticPdo = $error instanceof PDOException ? $error->errorInfo : null;
    fwrite(STDERR, 'PREPARED_REPLY_FIXTURE_EXCEPTION '.json_encode([
        'fixture_driver'=>PreparedReplyPdo::$mysqlFixture ? 'mysql' : 'sqlite','class'=>substr($error::class,0,128),
        'code'=>substr((string)$error->getCode(),0,32),'message'=>substr($diagnosticMessage,0,400),
        'file'=>substr(basename(str_replace('\\','/',$error->getFile())),0,80),'line'=>$error->getLine(),
        'sqlstate'=>isset($diagnosticPdo[0]) && preg_match('/\A[A-Z0-9]{5}\z/D',(string)$diagnosticPdo[0]) === 1 ? $diagnosticPdo[0] : null,
        'driver_code'=>isset($diagnosticPdo[1]) && is_numeric($diagnosticPdo[1]) ? (int)$diagnosticPdo[1] : null,'frames'=>$diagnosticFrames,
    ], JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE)."\n");
    exit(1);
} finally {
    if (PreparedReplyPdo::$mysqlFixture) {
        try {
            $connection = (new ReflectionProperty(ConversationDb::class, 'pdo'))->getValue();
            if ($connection instanceof PreparedReplyPdo) {
                if ($connection->inTransaction()) $connection->rollBack();
                $connection->resetMysqlTables();
            }
        } catch (Throwable $ignored) { fwrite(STDERR, "FAIL MySQL fixture cleanup\n"); exit(1); }
    }
}


