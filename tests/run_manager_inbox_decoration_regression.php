<?php
declare(strict_types=1);

// Isolated actual PDO fixtures only; no application configuration or sends.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/services/ManagerLeadInboxService.php';

final class InboxDecorationStatement extends PDOStatement
{
    public static array $rows=[];
    public static int $taskQueries=0;
    public static array $captured=[];
    public function execute(?array $params=null): bool
    {
        if(str_starts_with($this->queryString,'SELECT')&&str_contains($this->queryString,'lead_tasks'))++self::$taskQueries;
        if(str_starts_with($this->queryString,'SELECT')){
            $kind=str_contains($this->queryString,'FROM messages m')&&str_contains($this->queryString,'MAX(id)')?'latest_summary':
                (str_contains($this->queryString,'lead_tasks')?'tasks':null);
            if($kind!==null&&!isset(self::$captured[$kind]))self::$captured[$kind]=[$this->queryString,$params??[]];
        }
        return parent::execute($params);
    }
    public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array
    {
        $rows=parent::fetchAll($mode,...$args);
        $kind=str_contains($this->queryString,'FROM messages')?'summaries':(str_contains($this->queryString,'lead_tasks')?'tasks':'other');
        self::$rows[$kind]=(self::$rows[$kind]??0)+count($rows);
        return$rows;
    }
}

$passed=0;
function decorationCheck(string $name,bool $ok): void
{
    global $passed;
    if(!$ok)throw new RuntimeException('FAIL '.$name);
    ++$passed;echo 'PASS '.$name."\n";
}

$dsn=getenv('MANAGER_INBOX_DECORATION_MYSQL_DSN');$native=is_string($dsn)&&$dsn!=='';
if($native&&!preg_match('/\Amysql:host=(127\.0\.0\.1|localhost|mysql);(?:port=[0-9]{1,5};)?dbname=manager_inbox_decoration_test;charset=utf8mb4\z/D',$dsn))throw new RuntimeException('isolated_native_fixture_required');
$pdo=new PDO($native?$dsn:'sqlite::memory:',$native?getenv('MANAGER_INBOX_DECORATION_MYSQL_USER'):null,$native?getenv('MANAGER_INBOX_DECORATION_MYSQL_PASSWORD'):null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
if($native){
    if($pdo->query('SHOW TABLES')->fetchAll())throw new RuntimeException('empty_native_fixture_required');
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES,false);
    $pdo->exec("SET time_zone='+00:00'");
}else$pdo->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS,[InboxDecorationStatement::class]);
(new ReflectionProperty(ConversationDb::class,'pdo'))->setValue(null,$pdo);
$pdo->exec("CREATE TABLE customers(id INTEGER PRIMARY KEY,phone VARCHAR(100),email VARCHAR(100));
 CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,lead_outcome VARCHAR(20),lead_close_reason VARCHAR(50),lead_outcome_note TEXT,lead_sale_amount VARCHAR(30),lead_sale_date VARCHAR(20));
 CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,sender_type VARCHAR(20),direction VARCHAR(20),text TEXT,metadata_json TEXT);
 CREATE INDEX decoration_messages ON messages(conversation_id,id);
 CREATE TABLE lead_tasks(id INTEGER PRIMARY KEY,conversation_id INTEGER,title VARCHAR(255),due_at_utc DATETIME NULL,is_pinned INTEGER,status VARCHAR(20));
 CREATE INDEX decoration_tasks ON lead_tasks(conversation_id,status,is_pinned,due_at_utc,id);
 CREATE TABLE lead_close_reasons(reason_key VARCHAR(50),display_name VARCHAR(100),is_active INTEGER,sort_order INTEGER)");
$pdo->exec("INSERT INTO lead_close_reasons VALUES('other','Other',1,0)");
$customer=$pdo->prepare('INSERT INTO customers VALUES(?,?,?)');
$conversation=$pdo->prepare('INSERT INTO conversations VALUES(?,?,?,?,?,?,?)');
for($id=1;$id<=202;++$id){$customer->execute([$id,'phone-'.$id,'email-'.$id]);$conversation->execute([$id,$id,$id===3?'won':'open',null,null,null,null]);}
$insertMessage=$pdo->prepare('INSERT INTO messages VALUES(?,?,?,?,?,?)');$mid=0;
$summary=static fn(string $text)=>json_encode(['trip_summary'=>['version'=>1,'text'=>$text]],JSON_UNESCAPED_UNICODE);
// Long, interleaved histories have one current recognized snapshot per lead.
for($revision=0;$revision<40;++$revision)for($id=1;$id<=200;++$id)$insertMessage->execute([++$mid,$id,'ai','outbound','Snapshot',$summary('trip-'.$id.'-'.$revision)]);
$insertMessage->execute([++$mid,1,'ai','outbound','Empty is current',$summary('')]);
$insertMessage->execute([++$mid,2,'ai','outbound','✅ Готово! Проверьте параметры New legacy Что удобнее дальше?',null]);
for($i=0;$i<600;++$i)$insertMessage->execute([++$mid,2,'ai','outbound','Unsupported',json_encode(['trip_summary'=>['version'=>2,'text'=>'future']])]);
$insertMessage->execute([++$mid,2,'ai','outbound','Malformed','{"trip_summary":']);
$insertMessage->execute([++$mid,1,'customer','inbound','Готово! Проверьте параметры',$summary('customer-spoof')]);
$insertMessage->execute([++$mid,1,'manager','outbound','Готово! Проверьте параметры',$summary('manager-spoof')]);
$insertMessage->execute([++$mid,201,'ai','outbound','Foreign',$summary('foreign')]);
$insertMessage->execute([++$mid,202,'ai','outbound','Unsupported',json_encode(['trip_summary'=>['version'=>2,'text'=>'future']])]);
$insertTask=$pdo->prepare('INSERT INTO lead_tasks VALUES(?,?,?,?,?,?)');$tid=0;
for($id=1;$id<=200;++$id){
    for($i=0;$i<120;++$i)$insertTask->execute([++$tid,$id,'task-'.$id.'-'.$i,'2099-01-01 12:00:00',0,'open']);
    $insertTask->execute([++$tid,$id,'pinned-'.$id,'2099-02-01 12:00:00',1,'open']);
    $insertTask->execute([++$tid,$id,'urgent-'.$id,'2000-01-01 12:00:00',0,'open']);
    $insertTask->execute([++$tid,$id,'done-'.$id,'1990-01-01 12:00:00',1,'done']);
}
// Pinned unscheduled task remains the visible row; other deadlines stay urgent.
$insertTask->execute([++$tid,4,'pinned-without-date',null,1,'open']);
// Equal pinned deadlines choose the larger ID, including wholly unscheduled leads.
$insertTask->execute([++$tid,202,'no-date-older',null,1,'open']);
$lastTask=++$tid;$insertTask->execute([$lastTask,202,'no-date-newer',null,1,'open']);
$input=array_map(static fn(int $id)=>['id'=>$id,'display_name'=>'lead-'.$id,'project_key'=>'test','channel'=>'max','source_id'=>1],array_merge(range(1,200),[202]));
$beforeMessages=$pdo->query('SELECT * FROM messages ORDER BY id')->fetchAll();
$beforeTasks=$pdo->query('SELECT * FROM lead_tasks ORDER BY id')->fetchAll();
InboxDecorationStatement::$rows=[];InboxDecorationStatement::$taskQueries=0;$started=hrtime(true);$actual=ManagerLeadInboxService::decorate($input);$milliseconds=(hrtime(true)-$started)/1e6;$work=InboxDecorationStatement::$rows;
$byId=array_column($actual,null,'id');
decorationCheck('input order and cardinality are unchanged',array_column($actual,'id')===array_column($input,'id'));
decorationCheck('valid empty snapshot masks all older and spoofed messages',$byId[1]['trip_summary']==='');
decorationCheck('malformed and600unsupported candidates fall back across multiple pages',$byId[2]['trip_summary']==='New legacy');
decorationCheck('all other current summaries stay exact',$byId[200]['trip_summary']==='trip-200-39'&&$byId[3]['trip_summary']==='trip-3-39');
decorationCheck('unsupported-only history returns an empty summary',$byId[202]['trip_summary']==='');
decorationCheck('foreign summary never appears in authorized input',!isset($byId[201])&&!str_contains(json_encode($actual),'foreign'));
decorationCheck('open count includes all tasks and excludes completed ones',$byId[1]['open_task_count']===122&&$byId[4]['open_task_count']===123);
decorationCheck('pinned future task is visible while unpinned overdue task controls urgency',$byId[1]['next_task_title']==='pinned-1'&&$byId[1]['next_task_due_state']==='upcoming'&&$byId[1]['operational_task_due_state']==='overdue'&&$byId[1]['operational_task_due_at_utc']==='2000-01-01 12:00:00');
decorationCheck('scheduled pinned task precedes a newer unscheduled pinned task',$byId[4]['next_task_title']==='pinned-4');
decorationCheck('unscheduled pinned ties retain the newest ID and unscheduled urgency',$byId[202]['next_task_id']==$lastTask&&$byId[202]['next_task_title']==='no-date-newer'&&$byId[202]['operational_task_due_state']==='unscheduled');
decorationCheck('closed outcome demotes urgency but preserves task facts',$byId[3]['operational_task_due_state']==='closed'&&$byId[3]['operational_task_rank']===4&&$byId[3]['open_task_count']===122);
decorationCheck('existing contact and origin fields remain available',$byId[1]['contact_phone']==='phone-1'&&$byId[1]['contact_email']==='email-1'&&$byId[1]['origin_label']==='MAX · test');
decorationCheck('filters retain hidden overdue work and closed cleanup semantics',count(ManagerLeadInboxService::filter($actual,'','','overdue'))===199&&count(ManagerLeadInboxService::filter($actual,'','','pinned'))===201&&ManagerLeadInboxService::filter($actual,'','','none')===[]);
decorationCheck('decoration does not change messages or tasks',$beforeMessages===$pdo->query('SELECT * FROM messages ORDER BY id')->fetchAll()&&$beforeTasks===$pdo->query('SELECT * FROM lead_tasks ORDER BY id')->fetchAll());
decorationCheck('only one task row per lead crosses PDO',($work['tasks']??PHP_INT_MAX)===201);
decorationCheck('display count and urgency share one batch task query',InboxDecorationStatement::$taskQueries===1);
decorationCheck('historical summary transfer is bounded to current candidates and unresolved fallback',($work['summaries']??PHP_INT_MAX)<1200);

$candidates=array_slice($input,0,200);
InboxDecorationStatement::$rows=[];
$unlimited=ManagerLeadInboxService::decorate($candidates,7);
$fullWork=InboxDecorationStatement::$rows;
InboxDecorationStatement::$rows=[];
$page=ManagerLeadInboxService::decoratePageCandidates($candidates,7,'waiting','','','',100);
$pageWork=InboxDecorationStatement::$rows;
decorationCheck('ordinary queue returns the same complete 100 authorized rows',$page===array_slice($unlimited,0,100));
decorationCheck('off-page task and summary data stay in storage',$pageWork['tasks']===100 && $fullWork['tasks']===200 && $pageWork['summaries']<$fullWork['summaries']);
// The last candidate needs an answer; other rows still compete by urgency.
$candidates[199]['awaiting_manager_reply']=1;
$candidates[198]['awaiting_manager_reply']=1;
$unlimited=ManagerLeadInboxService::decorate($candidates,7);
$expectedPage=static function(array $full,string $queue,string $outcome,string $search,string $taskFilter):array{
    $full=ManagerLeadInboxService::filter($full,$outcome,$search,$taskFilter);
    if($queue==='mine')$full=ManagerLeadInboxService::sortMine($full);
    return array_slice($full,0,100);
};
foreach ([['mine','','',''],['waiting','','trip-200',''],['waiting','won','',''],['waiting','','','overdue'],
          ['mine','','','overdue'],['mine','won','','pinned'],['mine','','trip-200','overdue'],
          ['mine','','','pinned'],['mine','','','none'],['mine','','  ',''],['waiting','invalid','','invalid'],
          ['waiting','','phone-200',''],['mine','','pinned-200',''],['mine','','New legacy','']] as [$queue,$outcome,$search,$taskFilter]) {
    InboxDecorationStatement::$rows=[];
    $eligible=ManagerLeadInboxService::decoratePageCandidates($candidates,7,$queue,$outcome,$search,$taskFilter,100);
    decorationCheck('full page equivalence for '.implode('/',[$queue,$outcome,$search,$taskFilter]),$eligible===$expectedPage($unlimited,$queue,$outcome,$search,$taskFilter));
}
InboxDecorationStatement::$rows=[];InboxDecorationStatement::$taskQueries=0;
$mine=ManagerLeadInboxService::decoratePageCandidates($candidates,7,'mine','','','',100);
$mineWork=InboxDecorationStatement::$rows;
decorationCheck('unanswered candidates after position100 retain priority',array_slice(array_column($mine,'id'),0,2)===[199,200]);
decorationCheck('Mine keeps one ranking query and avoids off-page summary transfer',InboxDecorationStatement::$taskQueries===1&&$mineWork['tasks']===200&&$mineWork['summaries']<$fullWork['summaries']);
InboxDecorationStatement::$rows=[];
$won=ManagerLeadInboxService::decoratePageCandidates($candidates,7,'waiting','won','','',100);
decorationCheck('outcome filtering avoids all unrelated summary reads',array_column($won,'id')===[3]&&InboxDecorationStatement::$rows['summaries']===1);
decorationCheck('empty input and zero limit read no summaries',ManagerLeadInboxService::decoratePageCandidates([],7,'mine','','','',100)===[]&&ManagerLeadInboxService::decoratePageCandidates($candidates,7,'mine','','','',0)===[]);
echo 'MINE_PAGE_FIXTURE '.json_encode(['candidates'=>count($candidates),'page'=>count($mine),'before'=>$fullWork,'after'=>$mineWork])."\n";
echo 'QUEUE_PAGE_FIXTURE '.json_encode(['candidates'=>count($candidates),'page'=>count($page),'before'=>$fullWork,'after'=>$pageWork])."\n";

// Compare the previous Mine path against the new page selection, alternating
// order to limit warm-cache bias. Timing is evidence, not a flaky CI gate.
$beforeMs=[];$afterMs=[];
$oldMine=static fn()=>array_slice(ManagerLeadInboxService::sortMine(
    ManagerLeadInboxService::filter(ManagerLeadInboxService::decorate($candidates,7))),0,100);
$newMine=static fn()=>ManagerLeadInboxService::decoratePageCandidates($candidates,7,'mine','','','',100);
for($i=0;$i<9;++$i){
    foreach($i%2===0?['before','after']:['after','before'] as $variant){
        $started=hrtime(true);
        $result=$variant==='before'?$oldMine():$newMine();
        $elapsed=(hrtime(true)-$started)/1e6;
        if($result!==$mine)throw new RuntimeException('paired_mine_page_mismatch');
        if($variant==='before')$beforeMs[]=$elapsed;else$afterMs[]=$elapsed;
    }
}
sort($beforeMs);sort($afterMs);
echo 'MINE_PAIRED_FIXTURE '.json_encode(['driver'=>$pdo->getAttribute(PDO::ATTR_DRIVER_NAME),
    'samples'=>count($beforeMs),'before_median_ms'=>round($beforeMs[4],3),'after_median_ms'=>round($afterMs[4],3),
    'before_max_ms'=>round(max($beforeMs),3),'after_max_ms'=>round(max($afterMs),3),'production_speedup'=>null])."\n";
decorationCheck('nine paired Mine runs preserve the exact page',count($beforeMs)===9&&count($afterMs)===9);


// Native CI and local paired runs load the exact pinned pre-change source.
$baselinePath=getenv('MANAGER_INBOX_DECORATION_BASELINE_FILE');
if(is_string($baselinePath)&&$baselinePath!==''){
    $source=(string)file_get_contents($baselinePath);
    if(hash('sha256',$source)!=='e1889687ac49eb3de917fd7b57eabd2184ad58761c6808491fcc8611ccc4451e')throw new RuntimeException('baseline_identity_mismatch');
    $source=preg_replace('/^require_once .*;\s*$/m','',$source);
    $source=str_replace('class ManagerLeadInboxService','class ManagerLeadInboxBeforeReadReduction',$source,$replacements);
    if($replacements!==1)throw new RuntimeException('baseline_class_mismatch');
    eval(substr($source,5));
    InboxDecorationStatement::$rows=[];$started=hrtime(true);$expected=ManagerLeadInboxBeforeReadReduction::decorate($input);$baselineMs=(hrtime(true)-$started)/1e6;$baselineWork=InboxDecorationStatement::$rows;
    decorationCheck('all decorated fields equal the exact installed baseline',$actual===$expected);
    decorationCheck('summary transfer falls by at least80percent on this exact fixture',$work['summaries']<$baselineWork['summaries']/5);
    decorationCheck('task transfer falls by at least99percent on this exact fixture',$work['tasks']<$baselineWork['tasks']/100);
    echo 'PAIRED_FIXTURE '.json_encode(['driver'=>$pdo->getAttribute(PDO::ATTR_DRIVER_NAME),'leads'=>count($input),'baseline_rows'=>$baselineWork,'candidate_rows'=>$work,'baseline_ms'=>round($baselineMs,3),'candidate_ms'=>round($milliseconds,3),'sample_count'=>1,'production_speedup'=>null])."\n";
}elseif($native)throw new RuntimeException('native_paired_baseline_required');

// Isolated index experiment: realistic mixed histories, no runtime DDL.
// Capture the actual service's SQL and binds without logging conversation data.
if($native){
    $pdo->beginTransaction();
    for($revision=0;$revision<120;++$revision)for($id=1;$id<=200;++$id){
        $sender=$revision%2===0?'customer':'manager';
        $insertMessage->execute([++$mid,$id,$sender,$sender==='customer'?'inbound':'outbound',str_repeat('synthetic ordinary message ',10),null]);
    }
    $pdo->commit();
    $measure=static function()use($pdo,$newMine,$mine):array{
        InboxDecorationStatement::$captured=[];
        $times=[];
        for($i=0;$i<9;++$i){
            $started=hrtime(true);
            $result=$newMine();
            $times[]=(hrtime(true)-$started)/1e6;
            if($result!==$mine)throw new RuntimeException('index_experiment_page_mismatch');
        }
        sort($times);
        $queries=InboxDecorationStatement::$captured;
        $plans=[];
        foreach($queries as $kind=>[$sql,$params]){
            $q=$pdo->prepare('EXPLAIN FORMAT=JSON '.$sql);
            $q->execute($params);
            $plan=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
            $q->closeCursor();
            $nodes=[];
            $walk=static function(array $node)use(&$walk,&$nodes):void{
                if(isset($node['table_name']))$nodes[]=array_intersect_key($node,array_flip(['table_name','access_type','key','used_key_parts','rows_examined_per_scan','rows_produced_per_join','filtered']));
                foreach($node as $value)if(is_array($value))$walk($value);
            };
            $walk($plan);
            $plans[$kind]=$nodes;
        }
        return ['median_ms'=>round($times[4],3),'max_ms'=>round(max($times),3),'plans'=>$plans];
    };
    $beforeIndex=$measure();
    $pdo->exec('CREATE INDEX decoration_messages_sender ON messages(conversation_id,sender_type,direction,id)');
    $withIndex=$measure();
    $pdo->exec('DROP INDEX decoration_messages_sender ON messages');
    $restored=$measure();

    // Compare the actual GROUP BY query to one reverse seek per lead.
    // The seek is deliberately experimental: no live service or migration
    // changes until the native paired evidence supports it.
    [$groupSql,$groupIds]=InboxDecorationStatement::$captured['latest_summary'];
    $customer->execute([203,'phone-203','email-203']);
    $conversation->execute([203,203,'open',null,null,null,null]);
    $candidate="sender_type='ai' AND direction='outbound' AND (text LIKE '%Готово! Проверьте параметры%' OR metadata_json LIKE '%\"trip_summary\"%')";
    $compareSummary=static function(array $ids)use($pdo,$groupSql,$groupIds,$candidate):array{
        $in=implode(',',array_fill(0,count($ids),'?'));
        $groupIn=implode(',',array_fill(0,count($groupIds),'?'));
        $group=str_replace('conversation_id IN ('.$groupIn.')','conversation_id IN ('.$in.')',$groupSql,$replacements);
        if($replacements!==1)throw new RuntimeException('summary_query_shape_changed');
        $seek="SELECT m.id,m.conversation_id,m.text,m.metadata_json FROM conversations c
            JOIN messages m ON m.id=(SELECT id FROM messages WHERE conversation_id=c.id AND ".$candidate." ORDER BY id DESC LIMIT 1)
            AND m.conversation_id=c.id WHERE c.id IN (".$in.")";
        $queries=['group'=>$group,'seek'=>$seek];$times=['group'=>[],'seek'=>[]];$expected=null;
        foreach(range(0,8) as $i){
            foreach($i%2===0?['group','seek']:['seek','group'] as $variant){
                $started=hrtime(true);
                $q=$pdo->prepare($queries[$variant]);$q->execute($ids);$result=$q->fetchAll();$q->closeCursor();
                $times[$variant][]=(hrtime(true)-$started)/1e6;
                usort($result,static fn($a,$b)=>(int)$a['conversation_id']<=>(int)$b['conversation_id']);
                if($expected===null)$expected=$result;
                if($result!==$expected)throw new RuntimeException('summary_seek_candidate_mismatch');
            }
        }
        $out=['leads'=>count($ids),'matched'=>count($expected??[]),'samples_per_variant'=>9];
        foreach($times as $key=>$values){sort($values);$out[$key]=['median_ms'=>round($values[4],3),'max_ms'=>round(max($values),3)];}
        $plans=[];
        foreach($queries as $variant=>$sql){
            $q=$pdo->prepare('EXPLAIN FORMAT=JSON '.$sql);$q->execute($ids);
            $plan=json_decode((string)$q->fetchColumn(),true,512,JSON_THROW_ON_ERROR);$q->closeCursor();
            $nodes=[];$walk=static function(array $node)use(&$walk,&$nodes):void{
                if(isset($node['table_name']))$nodes[]=array_intersect_key($node,array_flip(['table_name','access_type','key','used_key_parts','rows_examined_per_scan','rows_produced_per_join','filtered']));
                foreach($node as $value)if(is_array($value))$walk($value);
            };$walk($plan);$plans[$variant]=$nodes;
        }
        return $out+['plans'=>$plans];
    };
    $edgeIds=array_values(array_unique(array_merge($groupIds,[1,2,202,203])));
    $seekWithout=$compareSummary($edgeIds);
    $pdo->exec('CREATE INDEX decoration_messages_sender ON messages(conversation_id,sender_type,direction,id)');
    $seekWith=$compareSummary($edgeIds);
    $pdo->exec('DROP INDEX decoration_messages_sender ON messages');
    decorationCheck('reverse seek selects exactly the same raw summary candidates including empty, malformed and absent history',$seekWithout['matched']===count($edgeIds)-1&&$seekWith['matched']===$seekWithout['matched']);
    echo 'MINE_SUMMARY_SEEK_EXPERIMENT '.json_encode(['mixed_history'=>$seekWithout,'sender_index'=>$seekWith,'production_speedup'=>null],JSON_THROW_ON_ERROR)."\n";

    // The existing pinned index does not order deadline directly after status.
    // Measure a separate covering candidate for MIN(due_at_utc)/COUNT(*).
    $pdo->exec('CREATE INDEX decoration_tasks_deadline ON lead_tasks(conversation_id,status,due_at_utc)');
    $deadlineIndex=$measure();
    $pdo->exec('DROP INDEX decoration_tasks_deadline ON lead_tasks');
    decorationCheck('deadline index experiment preserves Mine result and captures task plan',isset($deadlineIndex['plans']['tasks']));
    echo 'MINE_TASK_DEADLINE_INDEX_EXPERIMENT '.json_encode(['baseline'=>$restored,'candidate'=>$deadlineIndex,'production_speedup'=>null],JSON_THROW_ON_ERROR)."\n";
    decorationCheck('native index experiment preserves Mine result and covers summary/task plans',isset($beforeIndex['plans']['latest_summary'],$beforeIndex['plans']['tasks'],$withIndex['plans']['latest_summary'],$withIndex['plans']['tasks']));
    echo 'MINE_INDEX_EXPERIMENT '.json_encode(['mixed_messages_added'=>24000,'samples_per_variant'=>9,'baseline'=>$beforeIndex,'candidate'=>$withIndex,'restored'=>$restored,'production_speedup'=>null],JSON_THROW_ON_ERROR)."\n";
}

echo 'TOTAL '.$passed.' | PASS '.$passed.' | FAIL 0'."\n";
