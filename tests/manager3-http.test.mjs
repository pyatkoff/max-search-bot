import {test} from 'node:test';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {mkdtemp,writeFile,rm,mkdir,copyFile,readFile,symlink,unlink} from 'node:fs/promises';
import {createHash} from 'node:crypto';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {connectManager3,createManager3Transport} from '../manager3/manager3-transport.mjs';
import {createManager3Reader} from '../manager3/manager3-reader.mjs';

// Create the router only in a private disposable directory. Never load the app config.
const router = String.raw`<?php
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') exit;
define('MANAGER_PREPARED_FIXTURE_ONLY', true);
require getenv('TEST_ROOT').'/tests/run_manager_prepared_reply_regression.php';
require getenv('TEST_ROOT').'/services/Manager3ReadApp.php';
require getenv('TEST_ROOT').'/services/Manager3ReadHttp.php';
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$_SERVER['SCRIPT_NAME']=$path;
$pdo=preparedReplyFixture();
DiagnosticLogger::setFile(__DIR__.'/structured.log');
preparedReplyPortraitSchema($pdo);
$pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
    ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
    INSERT INTO manager_projects VALUES(3,1)");
if ($path==='/manager/test-login') {
    ManagerHttp::startJson();
    session_regenerate_id(true);
    $_SESSION['manager_id']=(int)ManagerHttp::body()['id'];
    ManagerHttp::respond(['actorId'=>ManagerHttp::managerId(),'csrf'=>ManagerHttp::csrf(true),
        'binding'=>Manager3ReadApp::binding()]);
}
$ideasSchema=static function()use($pdo){
    $pdo->mutate("ALTER TABLE conversations ADD COLUMN lead_outcome TEXT;
        ALTER TABLE conversation_events ADD COLUMN actor_id TEXT");
};
if (isset($_SERVER['HTTP_X_TEST_IDEA'])) {
    // The source is fresh for each request. Only the private table survives a
    // new PHP request or a different login, in this test's own directory.
    $case=$_SERVER['HTTP_X_TEST_IDEA'];
    $pdo->guard=false;
    if ($case!=='legacy') {
        $result=str_starts_with($case,'review-plan') ? ',review_outcome TEXT' : '';
        if ($result) $case='review'.substr($case,strlen('review-plan'));
        $pdo->exec("ATTACH DATABASE 'ideas.sqlite' AS personal;
            CREATE TABLE IF NOT EXISTS personal.manager3_idea_deferrals(
                manager_id INTEGER NOT NULL, conversation_id INTEGER NOT NULL,
                question_hash TEXT NOT NULL CHECK(length(question_hash)=64 AND question_hash NOT GLOB '*[^0-9a-f]*'),
                revision INTEGER NOT NULL, until_utc INTEGER NOT NULL$result, PRIMARY KEY(manager_id,conversation_id))");
    }
    $stamp=$pdo->quote(getenv('TEST_TRANSCRIPT_TIME'));
    // Keep id, timestamp and all 240 displayed characters identical on edit.
    $changed=in_array($case,['edit','smart-edit'],true);
    $question=$pdo->quote(str_repeat('Детали поездки. ',20).($changed?'Вылет изменился':'Вылет в июне'));
    $pdo->exec("UPDATE messages SET created_at=$stamp,text=$question WHERE id=2");
    if (str_starts_with($case,'review')) {
        require_once getenv('TEST_ROOT').'/services/ManagerReplyQueueService.php';
        $ideasSchema();
        $now=strtotime(getenv('TEST_TRANSCRIPT_TIME').' UTC');
        $sent=$now-86400;
        $clock=static fn(int $at,array $meta=[])=>$pdo->quote(json_encode(ConversationRecordClock::stamp($meta,$at)));
        $receipt=$clock($sent,[ManagerReplyQueueService::SEND_BOUNDARY=>
            ['version'=>1,'customer_message_id'=>2,'request_event_id'=>0]]);
        $pdo->exec("ALTER TABLE customer_channels ADD COLUMN external_chat_id TEXT;
            CREATE TABLE manager_send_attempts(conversation_id INTEGER,state TEXT,result_json TEXT,updated_at TEXT);
            INSERT INTO customer_channels VALUES(17,10,'anytour','telegram','guest','room');
            UPDATE conversations SET customer_channel_id=17,external_chat_id='room',lead_stage_key='offer_sent',
                last_message_at=datetime($stamp,'-1 day') WHERE id=101;
            DELETE FROM messages;
            INSERT INTO messages VALUES
                (2,101,'inbound','customer','Подберите тур на двоих',datetime($stamp,'-1 day','-2 minutes'),
                    'telegram',".$clock($sent-120).",'guest','in'),
                (3,101,'outbound','manager','Ссылка на подборку отелей https://example.invalid/selection',
                    datetime($stamp,'-1 day'),'telegram',$receipt,'1','out')");
        if (str_starts_with($case,'review-observe')) {
            require_once getenv('TEST_ROOT').'/services/ManagerRequestService.php';
            $request=$clock($now-3,['source'=>'manager_dispatch','trip_after_message_id'=>800]);
            $resumed=$clock($now-1,['reason'=>'handoff_cancelled']);
            $confirmation=$pdo->quote(ManagerRequestService::onlineMessageText());
            $pdo->exec("INSERT INTO customer_channels VALUES(800,10,'anytour','max','guest800','chat800');
                INSERT INTO conversations(id,customer_id,customer_channel_id,project_key,source_id,channel,status,lead_stage_key,
                    started_at,last_message_at,external_chat_id) VALUES(800,10,800,'anytour',0,'max','ai','new',$stamp,$stamp,'chat800');
                INSERT INTO conversation_events(id,conversation_id,event_type,actor_type,payload_json,created_at) VALUES
                    (800,800,'waiting_manager','customer',$request,datetime($stamp,'-3 seconds')),
                    (802,800,'ai_resumed','customer',$resumed,datetime($stamp,'-1 second'));
                INSERT INTO messages(id,conversation_id,direction,sender_type,sender_id,external_message_id,channel,text,metadata_json) VALUES
                    (800,800,'inbound','customer','guest800','x','max','Подключите менеджера',".$clock($now-3,['type'=>'message'])."),
                    (801,800,'outbound','ai',NULL,NULL,'max',$confirmation,".$clock($now-2,['has_buttons'=>true])."),
                    (802,800,'inbound','customer','guest800','y','max','back_check',".$clock($now-1,['type'=>'callback'])."),
                    (803,800,'inbound','customer','guest800','z','max','g1_0123abcd_show_tours',".$clock($now,['type'=>'callback']).")");
            if ($case==='review-observe-empty') $pdo->exec("UPDATE conversations SET closed_at=$stamp");
            if ($case==='review-observe-only') $pdo->exec("UPDATE conversations SET closed_at=$stamp WHERE id=101");
            if ($case==='review-observe-hidden') $pdo->exec("INSERT INTO conversation_sources(id,is_active,primary_group_id,fallback_mode)
                VALUES(8,1,80,'none');UPDATE conversations SET source_id=8 WHERE id=800");
        }
        if ($case==='review-incoming') $pdo->exec("UPDATE conversations SET last_message_at=$stamp;
            INSERT INTO messages VALUES(4,101,'inbound','customer','Готовы бронировать',
                $stamp,'telegram',".$clock($now).",'guest','new')");
        if ($case==='review-owner') $pdo->exec("UPDATE conversations SET manager_id=2 WHERE id=101");
        if ($case==='review-stage') $pdo->exec("UPDATE conversations SET lead_stage_key='working' WHERE id=101");
        if ($case==='review-task') $pdo->exec("INSERT INTO lead_tasks VALUES(1,101,1,'open',$stamp)");
        if ($case==='review-event') $pdo->exec("INSERT INTO conversation_events
            (id,conversation_id,event_type,actor_type,payload_json,created_at)
            VALUES(99,101,'stage_changed','manager','{}',$stamp)");
        if ($case==='review-edit') $pdo->exec("UPDATE messages SET text=text||' 2' WHERE id=3");
        if ($case==='review-near') {
            $date=gmdate('d.m',$now+2*86400+3*3600);
            $pdo->exec("UPDATE messages SET text='Подберите тур в Египет с $date на 7 ночей' WHERE id=2;
                UPDATE messages SET text='✈️ Москва → Египет\n📅 $date на 🌙 7 ночей\n🌴 Test Bay 4*\n🛌 standard, 2 взрослых\n🍽 AI\n🔥 230 000 RUB' WHERE id=3");
        }
    }
    if (str_starts_with($case,'smart')) {
        $ideasSchema();
        $when=strtotime(getenv('TEST_TRANSCRIPT_TIME').' UTC');
        $meta=$pdo->quote(json_encode(ConversationRecordClock::stamp([],$when)));
        $reason=$case==='smart-support'?'support':'booking';
        $pdo->exec("UPDATE conversations SET last_message_at=datetime($stamp,'-1 hour') WHERE id=101;
            UPDATE messages SET metadata_json=$meta WHERE id=2;
            INSERT INTO sol_dialogue_assessments VALUES(2,101,$when,1,80,'high','$reason')");
        if ($case==='smart') {
            // Earlier direct payment requests put this live booking outside page one of Dialogues.
            $earlier=$pdo->quote(json_encode(ConversationRecordClock::stamp([],$when-25)));
            $pdo->exec("WITH RECURSIVE n(id) AS (SELECT 201 UNION ALL SELECT id+1 FROM n WHERE id<301)
                INSERT INTO conversations(id,customer_id,project_key,source_id,channel,status,manager_id,started_at,last_message_at)
                SELECT id,10,'anytour',0,'telegram','manager',1,$stamp,$stamp FROM n;
                INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,created_at,metadata_json)
                SELECT id,id,'inbound','customer','Пришлите ссылку на оплату','telegram',$stamp,$earlier FROM conversations WHERE id>200");
        }
        if ($case==='smart-promise' || $case==='smart-undated') {
            $due=$case==='smart-undated'?'NULL':"datetime($stamp,'+1 hour')";
            $pdo->exec("INSERT INTO lead_tasks VALUES(1,101,1,'open',$due);
                INSERT INTO manager_task_promises VALUES(1,101,'send_selection')");
        }
    }
    $pdo->exec(match($case) {
        'repeat'=>"UPDATE messages SET id=3 WHERE id=2",
        'metadata'=>"UPDATE messages SET metadata_json='{\"type\":\"message\"}' WHERE id=2",
        'owner','smart-owner'=>"UPDATE conversations SET manager_id=2",
        'channel'=>"UPDATE conversations SET channel='max'; UPDATE messages SET channel='max'",
        'unassigned'=>"UPDATE conversations SET status='waiting_manager',manager_id=NULL",
        'due'=>"INSERT INTO lead_tasks VALUES(1,101,1,'open',$stamp)",
        'future'=>"INSERT INTO lead_tasks VALUES(1,101,1,'open',datetime($stamp,'+1 day'))",
        'command'=>"UPDATE messages SET text='/start' WHERE id=2",
        'smart-sos'=>"UPDATE messages SET text='Срочно, вылет через час, что делать?' WHERE id=2",
        'smart-transfer'=>"UPDATE messages SET text='Трансфер не приехал' WHERE id=2",
        'smart-thanks'=>"INSERT INTO messages(id,conversation_id,direction,sender_type,text,channel,created_at,metadata_json)
            VALUES(3,101,'inbound','customer','Спасибо!','telegram',$stamp,$meta)",
        'smart-urgent-booking'=>"UPDATE messages SET text='Готовы бронировать' WHERE id=2;
            UPDATE sol_dialogue_assessments SET reason_code='specific' WHERE input_message_id=2",
        'revoke'=>"DELETE FROM manager_projects WHERE manager_id=1",
        'role'=>"UPDATE managers SET role='admin' WHERE id=1",
        'age'=>"UPDATE manager3_idea_deferrals SET until_utc=until_utc-137 WHERE manager_id=1",
        'expire','review-expire'=>"UPDATE manager3_idea_deferrals SET until_utc=strftime('%s','now')-1 WHERE manager_id=1",
        'failure'=>"CREATE TEMP TRIGGER refuse BEFORE INSERT ON personal.manager3_idea_deferrals
            BEGIN SELECT RAISE(ABORT,'PRIVATE fixture failure'); END",
        default=>'SELECT 1',
    });
    if ($path==='/manager/manager3-read.php') {
        $pdo->exec('PRAGMA query_only=ON');
        require __DIR__.'/manager/manager3-read.php';
        exit;
    }
    // Include all CRM, read receipts, draft, audit and event tables in the check.
    $source=static function()use($pdo){
        $rows=[];
        foreach ($pdo->query("SELECT name FROM main.sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN) as $name) {
            $rows[$name]=$pdo->query("SELECT * FROM main.$name")->fetchAll();
        }
        return $rows;
    };
    $before=$source();
    register_shutdown_function(static function()use($pdo,$before,$source){
        if ($pdo->inTransaction() || $before!==$source()) error_log('UNEXPECTED_WRITE');
    });
    if ($case==='logout') {
        // Lose the session after the inbox checks, just before the write lock.
        session_set_save_handler(new class extends SessionHandler {
            private int $reads=0;
            public function read(string $id): string|false {
                $raw=parent::read($id);
                return ++$this->reads===4 ? '' : $raw;
            }
        },true);
    }
    require __DIR__.'/manager/manager3-deferral.php';
    exit;
}
if (isset($_SERVER['HTTP_X_TEST_BOT'])) {
    $stamp=$pdo->quote(gmdate('Y-m-d H:i:s',time()-30));
    $pdo->mutate("INSERT INTO messages VALUES(3,101,'inbound','customer','Бот',$stamp,'telegram',
        '{\"is_bot\":true,\"type\":\"message\"}',NULL,NULL)");
}
if (isset($_SERVER['HTTP_X_TEST_TRANSCRIPT'])) {
    // Keep the same projected timestamps across requests, even across a second boundary.
    $stamp=$pdo->quote(getenv('TEST_TRANSCRIPT_TIME'));
    $text=$pdo->quote(str_repeat('Подробности перелёта и проживания. ',50));
    $pdo->mutate("UPDATE messages SET created_at=$stamp WHERE id=2;
        UPDATE messages SET text=$text WHERE id=1");
    if (isset($_SERVER['HTTP_X_TEST_EDIT'])) $pdo->mutate("UPDATE messages SET text='Исправлено' WHERE id=1");
}
$job=ManagerAutomaticDraftService::request(101,2);
if (!isset($_SERVER['HTTP_X_TEST_PENDING'])) {
    ManagerAutomaticDraftService::run($job,true,static fn()=>isset($_SERVER['HTTP_X_TEST_NO_CONTACT'])
        ?['next_action'=>'no_contact','draft'=>null]:['next_action'=>'clarify','draft'=>'Когда хотите вылететь?']);
}
$writes=$pdo->cacheWrites;
if ($path==='/manager/api.php') {
    $action=json_decode(file_get_contents('php://input'),true)['action']??null;
    if (!in_array($action,['ghost_text_event','ghost_watch','ghost_text_status'],true)) exit;
    $pdo->mutate("ALTER TABLE conversation_events ADD COLUMN actor_id VARCHAR(40) DEFAULT NULL");
    if ($action!=='ghost_text_event') {
        if (isset($_SERVER['HTTP_X_TEST_OTHER_OWNER'])) $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=101");
        if (isset($_SERVER['HTTP_X_TEST_LEGACY'])) $pdo->mutate('UPDATE manager_prepared_replies SET ghost_id=NULL');
        $pdo->mutate('PRAGMA query_only=ON');
        if (isset($_SERVER['HTTP_X_TEST_REVALIDATE'])) {
            session_set_save_handler(new class extends SessionHandler {
                private int $reads=0;
                public function read(string $id): string|false {
                    $raw=parent::read($id);
                    if (++$this->reads!==2) return $raw;
                    if ($_SERVER['HTTP_X_TEST_REVALIDATE']==='logout') return '';
                    global $pdo;
                    $mutation=$_SERVER['HTTP_X_TEST_REVALIDATE']==='owner'
                        ? "UPDATE conversations SET manager_id=2 WHERE id=101"
                        : "INSERT INTO messages SELECT 3,101,'inbound','customer','Новый вопрос',created_at,channel,metadata_json,NULL,NULL FROM messages WHERE id=2";
                    $pdo->mutate("PRAGMA query_only=OFF; $mutation; PRAGMA query_only=ON");
                    return $raw;
                }
            },true);
        }
    } else $pdo->guard=false;
    require __DIR__.'/manager/api.php';
    exit;
}
if (isset($_SERVER['HTTP_X_TEST_MEDIA'])) {
    putenv('MAX_SEARCH_INCOMING_MEDIA_DIR='.__DIR__);
    $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAGUlEQVR4AQEOAPH/AAx4SBKqmwAOfFAojIIa+gQ00971XwAAAABJRU5ErkJggg==',true);
    $key=substr(hash('sha256','max-inbound-image:2:1'),0,32);
    file_put_contents(__DIR__.'/'.$key.'.bin',$png);
    $meta=$pdo->quote(json_encode(['attachments'=>[
        ['type'=>'contact'],['type'=>'audio'],
        ['type'=>'image','token'=>'PRIVATE_TOKEN','name'=>'PRIVATE_NAME','local_media'=>[
            'version'=>1,'id'=>$key,'size'=>strlen($png),'mime'=>'image/png','type'=>'image','name'=>'image.png']],
    ]],JSON_THROW_ON_ERROR));
    $pdo->mutate("UPDATE conversations SET channel='max' WHERE id=101;
        UPDATE messages SET channel='max',metadata_json=$meta WHERE id=2");
}
if (isset($_SERVER['HTTP_X_TEST_OTHER_OWNER'])) $pdo->mutate("UPDATE conversations SET manager_id=2 WHERE id=101");
if (isset($_SERVER['HTTP_X_TEST_DEMOTED'])) $pdo->mutate("UPDATE managers SET role='manager' WHERE id IN (2,3)");
if (in_array(json_decode(file_get_contents('php://input'),true)['action']??null,['ideas','perspective_reason'],true)) {
    $ideasSchema();
    if (!isset($_SERVER['HTTP_X_TEST_RACE'])) $pdo->mutate('PRAGMA query_only=ON');
}
register_shutdown_function(static function()use($pdo,$writes){
    if ($pdo->sourceWriteAttempts || $pdo->cacheWrites!==$writes) error_log('UNEXPECTED_WRITE');
});
if (isset($_SERVER['HTTP_X_TEST_RACE'])) {
    session_set_save_handler(new class extends SessionHandler {
        private int $reads=0;
        public function read(string $id): string|false {
            global $pdo;
            $raw=parent::read($id);
            if (++$this->reads===($_SERVER['HTTP_X_TEST_DURING_SESSION']??'' ? 2 : 3)) {
                if ($_SERVER['HTTP_X_TEST_RACE']==='logout') return '';
                $pdo->mutate(match ($_SERVER['HTTP_X_TEST_RACE']) {
                    'demote'=>"UPDATE managers SET role='manager' WHERE id=2",
                    'viewer-promoted'=>"UPDATE managers SET role='admin' WHERE id=1",
                    'viewer-removed'=>"DELETE FROM manager_projects WHERE manager_id=1",
                    'viewer-disabled'=>"UPDATE managers SET is_active=0 WHERE id=1",
                    'reassigned'=>"UPDATE conversations SET manager_id=2 WHERE id=101",
                    'moved'=>"UPDATE conversations SET project_key='other' WHERE id=101",
                    'replaced'=>"UPDATE messages SET metadata_json='{}' WHERE id=2",
                    'removed'=>"DELETE FROM messages WHERE id=2",
                    'earlier'=>"UPDATE messages SET text='Другая программа тура' WHERE id=1",
                    'button'=>"INSERT INTO messages VALUES(3,101,'inbound','customer','meal_7',
                        '2026-10-19 10:02:00','telegram','{\"type\":\"callback\"}',NULL,NULL)",
                    'edit'=>"UPDATE messages SET text='Обновление' WHERE id=2",
                    default=>'DELETE FROM manager_projects WHERE manager_id=2'
                });
            }
            return $raw;
        }
    },true);
}
Manager3ReadHttp::serve(new Manager3ReadHost(ManagerHttp::startJson(...)));
`;

export async function fixture(t,{dir:existing,script=router}={}) {
  const dir=existing ?? await mkdtemp(join(tmpdir(),'m3-http-'));
  const path=join(dir,'router.php');
  await writeFile(path,script);
  const php=spawn('php',[...(existing?['-d','allow_url_fopen=0','-d','disable_functions=curl_init,curl_exec,curl_setopt_array,curl_setopt,curl_getinfo,curl_errno,curl_close']:[]),
    '-d','session.save_path='+dir,'-d','session.cache_limiter=public',
    '-d','session.use_strict_mode=1','-d','display_errors=0','-S','127.0.0.1:0',path],
    {cwd:dir,env:{...process.env,TEST_ROOT:fileURLToPath(new URL('..',import.meta.url)),
      TEST_TRANSCRIPT_TIME:new Date(Date.now()-60000).toISOString().slice(0,19).replace('T',' ')}});
  let logs='';
  t.after(async()=>{
    if (php.exitCode===null && !php.signalCode) {
      const ended=once(php,'exit');
      php.kill();
      await ended;
    }
    if (!existing) await rm(dir,{recursive:true,force:true});
    assert.doesNotMatch(logs,/UNEXPECTED_WRITE|PHP (Warning|Fatal error)/);
  });
  return await new Promise((resolve,reject)=>{
    php.on('error', reject);
    php.on('exit',()=>reject(new Error('fixture stopped')));
    php.stderr.on('data',chunk=>{
      logs+=chunk;
      const address=logs.match(/http:\/\/127\.0\.0\.1:\d+/);
      if (address) resolve(address[0]);
    });
  });
}

async function ideaApi(t) {
  const dir=await mkdtemp(join(tmpdir(),'m3-ideas-'));
  t.after(()=>rm(dir,{recursive:true,force:true}));
  const root=fileURLToPath(new URL('..',import.meta.url));
  await mkdir(join(dir,'manager'));
  for (const file of ['manager/manager3-read.php','manager/manager3-deferral.php']) {
    await copyFile(join(root,file),join(dir,file));
  }
  for (const path of ['services','manager/lib']) await symlink(join(root,path),join(dir,path));
  await writeFile(join(dir,'config.php'),'<?php');
  const base=await fixture(t,{dir});
  const login=async id=>{
    const r=await fetch(base+'/manager/test-login',{method:'POST',body:JSON.stringify({id})});
    assert.equal(r.status,200);
    return {...await r.json(),cookie:r.headers.get('set-cookie').split(';')[0]};
  };
  const request=async(session,fields,{scenario='normal',status=200,headers={},method='POST',suffix='',read=false}={})=>{
    const path=read?'/manager/manager3-read.php':'/manager/manager3-deferral.php';
    const requestHeaders={Cookie:session.cookie,Origin:base,
      'Content-Type':'application/json','Sec-Fetch-Site':'same-origin','X-Test-Idea':scenario,
      'X-Manager3-Binding':session.binding,[read?'X-Manager3-Read':'X-Manager3-Deferral']:'1',...headers};
    for (const [key,value] of Object.entries(headers)) if (value===undefined) delete requestHeaders[key];
    const r=await fetch(base+path+suffix,{method,headers:requestHeaders,
      body:method==='POST'?JSON.stringify({csrf:session.csrf,...fields}):undefined});
    assert.equal(r.status,status,method+' '+path+suffix+' '+fields.action+' '+scenario);
    assert.equal(r.headers.get('cache-control'),'no-store');
    assert.equal(r.headers.get('set-cookie'),null);
    assert.equal(r.headers.get('vary'),'Cookie');
    assert.equal(r.headers.get('x-content-type-options'),'nosniff');
    assert.match(r.headers.get('content-type'),/^application\/json/);
    const data=await r.json();
    if (!r.ok) assert.deepEqual(data,{ok:false,error:'unavailable'});
    else {
      assert.equal(data.viewer_id,session.actorId);
      assert.equal(data.ok,true);
    }
    return data;
  };
  const inbox=async(session,scenario)=>{
    const {conversations}=await request(session,{action:'inbox'},{read:true,scenario});
    assert.deepEqual(conversations.map(row=>row.id),[101]);
    return conversations[0];
  };
  const post=async(session,version,{action='defer',fields={},...options}={})=>{
    const result=await request(session,{action,conversation_id:101,version,...fields},options);
    if (result.ok) {
      assert.deepEqual(Object.keys(result).sort(),['defer_now','defer_until','defer_version','ok','viewer_id']);
      assert.match(result.defer_version,/^[a-f0-9]{64}$/);
      assert.notEqual(result.defer_version,version);
      assert.ok(Number.isSafeInteger(result.defer_now) && Math.abs(result.defer_now-Date.now()/1000)<10);
      assert.equal(result.defer_until,action==='defer'?result.defer_now+900:0);
    }
    return result;
  };
  return {base,login,inbox,post,request};
}

test('Manager3 Ideas fills every working slot, preserves undo and never hides support or commitments',async t=>{
  const {login,request,post}=await ideaApi(t);
  const session=await login(1);
  const page=(owner,scenario='smart',action='ideas')=>request(owner,{action},{read:true,scenario});
  const list=await page(session,'smart','inbox');
  assert.equal(list.conversations.length,100);
  assert.ok(list.conversations.every(row=>!Object.hasOwn(row,'idea_lane')));
  assert.ok(!list.conversations.some(row=>row.id===101));
  const totals=data=>[data.ideas_page,data.ideas_pages,data.ideas_total,data.deferred_total];
  assert.deepEqual(totals(list),Array(4).fill(undefined));
  const ideas=await page(session);
  assert.deepEqual(totals(ideas),[1,2,102,0]);
  const numbered=(owner,page)=>request(owner,{action:'ideas',page},{read:true,scenario:'smart'});
  const tail=await numbered(session,2);
  assert.deepEqual(totals(tail),[2,2,102,0]);
  assert.match(ideas.ideas_revision,/^[0-9a-f]{64}$/);
  assert.equal(ideas.ideas_previous_revision,undefined);
  assert.equal(ideas.ideas_revision,tail.ideas_previous_revision);
  assert.notEqual(tail.ideas_revision,ideas.ideas_revision);
  assert.equal(tail.has_more,false);
  assert.equal(tail.conversations.length,2);
  assert.equal(new Set([...ideas.conversations,...tail.conversations].map(row=>row.id)).size,102);
  assert.deepEqual(totals(await numbered(session,Number.MAX_SAFE_INTEGER)),[2,2,102,0]);
  assert.equal(ideas.has_more,true);
  assert.equal(ideas.conversations.length,100);
  const booking=ideas.conversations[0];
  assert.equal(booking.id,101);
  assert.equal(booking.idea.reason,'booking');
  assert.ok(['sale','both'].includes(booking.idea_lane));
  assert.doesNotMatch(JSON.stringify(tail),/lane_offsets|value_rub|priority_score/);
  assert.equal(booking.fresh_question,true);
  assert.equal(booking.latest_message_id,2);
  assert.equal(booking.defer_until,0);
  const saved=await post(session,booking.defer_version,{scenario:'smart'});
  const next=await login(1);
  const updated=await page(next);
  assert.deepEqual(totals(updated),[1,2,101,1]);
  const remainder=await numbered(next,2);
  assert.deepEqual(totals(remainder),[2,2,101,1]);
  assert.equal(remainder.conversations.length,1);
  assert.equal(remainder.has_more,false);
  assert.equal(new Set([...updated.conversations,...remainder.conversations].map(row=>row.id)).size,102);
  assert.equal(updated.has_more,true);
  assert.equal(updated.conversations.length,101);
  assert.equal(new Set(updated.conversations.map(row=>row.id)).size,101);
  assert.equal(updated.conversations.filter(row=>!row.defer_until).length,100);
  const held=updated.conversations.at(-1);
  assert.equal(held.id,101);
  assert.equal(held.defer_until,saved.defer_until);
  const allHeld=await page(next,'smart-single');
  assert.deepEqual(totals(allHeld),[1,1,0,1]);
  assert.equal(allHeld.has_more,false);
  assert.equal(allHeld.conversations[0].defer_until,saved.defer_until);
  const [changed]=(await page(next,'smart-edit')).conversations;
  assert.equal(changed.last_preview_text,held.last_preview_text);
  assert.equal(changed.defer_until,0);
  assert.notEqual(changed.defer_version,held.defer_version);
  await post(next,held.defer_version,{scenario:'smart-edit',action:'restore',status:409});
  const [prior]=(await page(next,'smart-thanks')).conversations;
  assert.equal(prior.last_preview_text,held.last_preview_text);
  for (const field of ['fresh_question','latest_message_id','defer_version','defer_until']) assert.equal(prior[field],undefined);
  await post(next,held.defer_version,{scenario:'smart-thanks',action:'restore',status:409});
  for (const scenario of ['smart-support','smart-sos','smart-transfer','smart-promise','smart-undated','smart-urgent-booking']) {
    const [row]=(await page(next,scenario)).conversations;
    assert.equal(row.id,101);
    if (['smart-support','smart-sos','smart-transfer'].includes(scenario)) {
      assert.equal(row.idea.reason,'urgent');
      assert.equal(row.idea_lane,'urgent');
    }
    assert.equal(row.defer_version,undefined,scenario);
    assert.equal(row.defer_until,undefined,scenario);
    await post(next,held.defer_version,{scenario,action:'restore',status:409});
    const ordinary=(await page(next,scenario,'inbox')).conversations[0];
    if (ordinary.defer_version) await post(next,ordinary.defer_version,{scenario,status:409});
  }
  await post(next,held.defer_version,{scenario:'smart',action:'restore'});
  assert.equal((await page(next)).conversations[0].defer_until,0);
});

test('Manager3 feed negotiation reaches the reader and recovers from an empty queue without a new login',async t=>{
  const {base,login}=await ideaApi(t);
  const owner=await login(1),{signal}=new AbortController(),calls=[];
  let scenario='review-observe-empty',view;
  const source=await connectManager3({signal,fetchImpl:(path,options)=>{
    calls.push(JSON.parse(options.body));
    return fetch(base+path,{...options,headers:{...options.headers,Cookie:owner.cookie,Origin:base,
      'Sec-Fetch-Site':'same-origin','X-Test-Idea':scenario}});
  }});
  assert.equal(source.feeds,true);
  const present=v=>{view=v};
  const reader=createManager3Reader({...source,present});
  assert.equal(await reader.list('all',undefined,true),true);
  assert.deepEqual(view.pagination.feeds,{selected:'all',all:0,sale:0,urgent:0,watch:0,review:0});
  assert.deepEqual(view.rows,[]);
  scenario='smart';
  assert.equal(await reader.refreshIdeas(present,signal,2,'all'),true);
  assert.equal(new Set(view.rows.map(row=>row.id)).size,102);
  assert.equal(view.rows.length,102);
  assert.equal(view.pagination.page,2);
  assert.deepEqual(calls.slice(-2).map(request=>request.page??1),[1,2]);
  scenario='review-observe-only';
  assert.equal(await reader.refreshIdeas(present,signal,2,'all'),true);
  assert.equal(view.pagination.page,1);
  assert.deepEqual(view.rows.map(row=>[row.id,row.ideaLane]),[[800,'watch']]);
  scenario='review-observe';
  assert.equal(await reader.refreshIdeas(present,signal,1,'all'),true);
  assert.deepEqual(view.rows.map(row=>[row.id,row.ideaLane]),[[101,'sale'],[800,'watch']]);
  assert.equal(view.pagination.total,2);
  for (const [feed,ids] of [['sale',[101]],['urgent',[]],['review',[]],['watch',[800]]]) {
    assert.equal(await reader.refreshIdeas(present,signal,1,feed),true);
    assert.deepEqual(view.pagination.feeds,{selected:feed,all:2,sale:1,urgent:0,watch:1,review:0});
    assert.deepEqual(view.rows.map(row=>row.id),ids);
  }
  assert.equal(await reader.open(view.rows[0]),false);
  assert.deepEqual(calls.map(request=>request.feed??request.action),
    ['session','all','all','all','all','all','sale','urgent','review','watch']);
});

test('Manager3 feed summaries honor both identities, exclude private fields and cannot open a bot chat',async t=>{
  const {login,request}=await ideaApi(t);
  const manager=await login(1),admin=await login(2);
  const get=(user,fields,status=200,scenario='review-observe')=>request(user,fields,{read:true,scenario,status});
  const watch={action:'ideas',feed:'watch'},view={...watch,view_manager_id:1};
  const legacy=await get(manager,{action:'ideas'});
  assert.equal(legacy.ideas_total,1);
  assert.equal(Object.hasOwn(legacy,'feeds')||Object.hasOwn(legacy,'observations'),false);
  const mine=await get(manager,{...watch,page:9});
  assert.equal(mine.ideas_total,1);
  assert.equal(mine.ideas_page,1);
  assert.deepEqual(mine.conversations,[]);
  assert.equal(mine.observations.length,1);
  const [signal]=mine.observations;
  assert.match(signal.at,/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/);
  assert.deepEqual(signal,{id:800,channel:'max',at:signal.at});
  assert.deepEqual((await get(admin,view)).observations,[signal]);
  assert.equal((await get(admin,watch,200,'review-observe-hidden')).feeds.watch,1);
  for (const [user,fields] of [[manager,watch],[admin,view]]) {
    const hidden=await get(user,fields,200,'review-observe-hidden');
    assert.equal(hidden.feeds.watch,0);
    assert.deepEqual(hidden.observations,[]);
    await get(user,{action:'conversation',conversation_id:800},403);
  }
  await get(manager,view,403);
  for (const feed of ['audit',null,'','ALL','both','watch ',1,true,[],{}]) await get(manager,{...watch,feed},400);
  for (const action of ['inbox','perspectives']) await get(admin,{action,feed:'all'},400);
  await get(admin,{action:'perspective_reason',view_manager_id:1,conversation_id:800,feed:'all'},400);
});

test('Manager3 Ideas accepts only a positive safe page and only for the ideas action',async t=>{
  const {login,request}=await ideaApi(t);
  const session=await login(1);
  const invalid=fields=>request(session,fields,{read:true,status:400});
  for (const page of [null,false,true,'1',1.5,0,-1,Number.MAX_SAFE_INTEGER+1,[],{}]) {
    await invalid({action:'ideas',page});
  }
  await invalid({action:'ideas',page:1,viewer_id:1});
  await invalid({action:'inbox',page:1});
  await invalid({action:'conversation',conversation_id:101,page:1});
});

test('Manager3 checked offer survives login until the next Moscow review and yields to a new request',async t=>{
  const {login,request}=await ideaApi(t);
  const manager=await login(1), supervisor=await login(2);
  const read=async(session,scenario='review')=>{
    const page=await request(session,{action:'ideas'},{read:true,scenario});
    assert.deepEqual(page.conversations.map(row=>row.id),[101]);
    assert.equal(page.deferred_total,0);
    assert.equal(page.backlog_total??0,Number(!!page.conversations[0].idea.backlog));
    return page.conversations[0];
  };
  const change=(session,action,version,status=200,scenario='review')=>
    request(session,{action,conversation_id:101,version},{scenario,status});
  for (const scenario of ['review-task','review-near','review-incoming']) {
    const active=await read(manager,scenario);
    assert.equal(active.review,undefined,scenario);
    assert.equal(active.idea.backlog,undefined,scenario);
    if (scenario==='review-near') assert.ok(active.idea.offer_at);
  }
  const offer=await read(manager);
  assert.equal(offer.idea_lane,'sale');
  assert.equal(offer.next_action,'review');
  assert.equal(offer.idea.action,'check_offer');
  assert.ok(offer.idea.offer_at);
  assert.ok(offer.review,'a delivered selection permits a personal check');
  assert.match(offer.review.version,/^[0-9a-f]{64}$/);
  assert.equal(offer.review.until,0);
  const checked=await change(manager,'check',offer.review.version);
  assert.deepEqual(Object.keys(checked).sort(),['ok','review','viewer_id']);
  assert.deepEqual(Object.keys(checked.review).sort(),['deadline','now','until','version']);
  const {version,now,until,deadline}=checked.review;
  assert.match(version,/^[0-9a-f]{64}$/);
  assert.notEqual(version,offer.review.version);
  assert.ok(Number.isSafeInteger(now) && Math.abs(now-Date.now()/1000)<10);
  assert.equal(until,deadline);
  assert.equal(until,Math.floor((now-8*3600)/86400+1)*86400+8*3600); // 11:00 MSK
  await change(manager,'check',offer.review.version,409);
  const next=await login(1);
  const held=await read(next);
  assert.equal(held.idea.backlog,true);
  assert.equal(held.idea_lane,undefined);
  assert.equal(held.review.until,until);
  assert.notEqual(held.review.version,version);
  await change(next,'reopen',version,409);
  const team=await read(supervisor);
  assert.equal(team.idea_lane,'sale');
  assert.equal(team.review,undefined);
  const view=await request(supervisor,{action:'ideas',view_manager_id:1},{scenario:'review',read:true});
  const projected=view.conversations[0];
  assert.equal(projected.idea.backlog,true);
  assert.equal(projected.review.until,until);
  assert.equal(projected.review.version,'0'.repeat(64));
  await change(supervisor,'reopen',projected.review.version,409);
  await change(supervisor,'reopen',held.review.version,409);
  const incoming=await read(next,'review-incoming');
  assert.equal(incoming.next_action,'reply');
  assert.equal(incoming.review,undefined);
  await change(next,'reopen',held.review.version,409,'review-incoming');
  for (const scenario of ['review-event','review-edit']) {
    const updated=await read(next,scenario);
    assert.equal(updated.idea_lane,'sale');
    assert.equal(updated.review.until,0);
    await change(next,'reopen',held.review.version,409,scenario);
  }
  const reopened=await change(next,'reopen',held.review.version);
  assert.equal(reopened.review.until,0);
  assert.equal((await read(manager)).idea_lane,'sale');
  await change(next,'reopen',held.review.version,409);
  for (const scenario of ['review-task','review-near','review-incoming']) {
    await change(next,'check',reopened.review.version,409,scenario);
  }
  const saved=await change(next,'check',reopened.review.version);
  const expired=await read(next,'review-expire');
  assert.equal(expired.idea_lane,'sale');
  assert.equal(expired.review.until,0);
  await change(next,'reopen',saved.review.version,409);
});

test('Manager3 personal result is scoped to one current offer and a bounded Moscow opening',async t=>{
  const {login,request}=await ideaApi(t);
  const owner=await login(1), supervisor=await login(2);
  const read=async(session,extra='',fields={})=>(await request(session,{action:'ideas',...fields},
    {read:true,scenario:'review-plan'+extra,headers:{'X-Manager3-Sales-Checks':'1'}})).conversations[0];
  const change=(session,version,fields,status=200,extra='')=>request(session,
    {action:'plan',conversation_id:101,version,...fields},{status,scenario:'review-plan'+extra});
  const first=(await read(owner)).review, day=86400;
  const plan={outcome:'waiting',until:first.deadline+6*day};
  for(const invalid of [{outcome:null},{outcome:'sold'},{outcome:['waiting']},{until:String(first.deadline)},
    {until:first.deadline-day},{until:plan.until+day},{until:first.deadline+1},{until:null},{note:'private'},
    {action:'check'},{action:'reopen'}]) await change(owner,first.version,{...plan,...invalid},400);
  await change(supervisor,first.version,plan,409);
  for (const extra of ['-owner','-incoming','-event','-stage','-edit','-task','-near'])
    await change(owner,first.version,plan,409,extra);
  const saved=(await change(owner,first.version,plan)).review;
  assert.deepEqual(Object.keys(saved).sort(),['deadline','now','outcome','until','version']);
  assert.equal(saved.deadline,first.deadline);
  assert.equal(saved.until,plan.until);
  assert.equal(saved.outcome,plan.outcome);
  assert.notEqual(saved.version,first.version);
  await change(owner,first.version,plan,409);
  await change(owner,saved.version,plan,409);
  await change(owner,saved.version,{action:'check'},409);
  const next=await login(1), held=await read(next);
  assert.equal(held.idea.backlog,true);
  assert.equal(held.review.until,plan.until);
  assert.equal(held.review.outcome,plan.outcome);
  assert.notEqual(held.review.version,saved.version);
  const old=await request(next,{action:'ideas'},{read:true,scenario:'review-plan'});
  assert.equal(old.conversations[0].review,undefined);
  assert.equal(old.conversations[0].idea.backlog,true);
  assert.equal((await read(supervisor)).review,undefined);
  const projected=await read(supervisor,'',{view_manager_id:1});
  assert.equal(projected.review.version,'0'.repeat(64));
  await change(supervisor,projected.review.version,plan,409);
  await change(next,saved.version,{action:'reopen'},409);
  for (const extra of ['-incoming','-event','-stage','-edit','-task','-near']) {
    const current=await read(next,extra);
    assert.ok(!current.review?.until && !current.review?.outcome && !current.idea.backlog,extra);
    await change(next,held.review.version,{action:'reopen'},409,extra);
  }
  let open=(await change(next,held.review.version,{action:'reopen'})).review;
  for (const [i,outcome] of ['sent','waiting','booking','irrelevant','revisit','sent'].entries()) {
    assert.equal(open.until,0);
    assert.equal(open.outcome,undefined);
    const scheduled=(await change(next,open.version,{outcome,until:open.deadline+i*day})).review;
    assert.equal((await read(next)).review.outcome,outcome);
    open=(await change(next,scheduled.version,{action:'reopen'})).review;
  }
  const ordinary=(await change(next,open.version,{action:'check'})).review;
  assert.equal(ordinary.until,ordinary.deadline);
  assert.equal((await read(next)).review.outcome,undefined);
  open=(await change(next,ordinary.version,{action:'reopen'})).review;
  const planned=(await change(next,open.version,plan)).review;
  const expired=await read(next,'-expire');
  assert.equal(expired.review.until,0);
  assert.equal(expired.review.outcome,undefined);
  assert.equal(expired.idea_lane,'sale');
  await change(next,planned.version,{action:'reopen'},409);
});

test('Manager3 plan fails without altering the existing check when the optional column is missing',async t=>{
  const {login,request}=await ideaApi(t), manager=await login(1);
  const read=async()=>(await request(manager,{action:'ideas'},{read:true,scenario:'review'})).conversations[0].review;
  const {version,deadline}=await read();
  await request(manager,{action:'plan',conversation_id:101,version,outcome:'revisit',until:deadline},
    {status:503,scenario:'review'});
  assert.equal((await read()).version,version);
  const saved=(await request(manager,{action:'check',conversation_id:101,version},{scenario:'review'})).review;
  assert.equal(saved.until,deadline);
  assert.equal(saved.outcome,undefined);
});

test('Manager3 deferrals persist across logins, stay personal and reject stale decisions',async t=>{
  const {base,login,inbox,post}=await ideaApi(t);
  const owner=await login(1), other=await login(2);
  const first=await inbox(owner);
  assert.equal(first.defer_until,0);
  assert.match(first.defer_version,/^[a-f0-9]{64}$/);
  const saved=await post(owner,first.defer_version);
  // Neither replaying the old request nor reading a fresh version can extend a live deferral.
  await post(owner,first.defer_version,{status:409});
  await post(owner,saved.defer_version,{status:409});
  const live=await inbox(owner);
  assert.equal(live.defer_version,saved.defer_version);
  assert.equal(live.defer_until,saved.defer_until);
  const otherRow=await inbox(other);
  assert.equal(otherRow.defer_until,0);
  await post(other,saved.defer_version,{action:'restore',status:409});
  const otherSaved=await post(other,otherRow.defer_version);
  // Avoid sleeps and make a reset to a full 15 minutes on login observable.
  const aged=await inbox(owner,'age');
  assert.equal(aged.defer_until,saved.defer_until-137);
  const next=await login(1), reopened=await inbox(next);
  assert.notEqual(next.cookie,owner.cookie);
  assert.notEqual(reopened.defer_version,aged.defer_version);
  assert.equal(reopened.defer_until,aged.defer_until);
  assert.ok(Number.isSafeInteger(reopened.defer_now) && reopened.defer_now>=saved.defer_now);
  await post(next,aged.defer_version,{action:'restore',status:409});
  const restored=await post(next,reopened.defer_version,{action:'restore'});
  assert.equal((await inbox(owner)).defer_until,0);
  assert.equal((await inbox(other)).defer_version,otherSaved.defer_version);
  await post(owner,first.defer_version,{status:409});
  const second=await post(next,restored.defer_version);
  await post(next,reopened.defer_version,{action:'restore',status:409});
  assert.equal((await inbox(next)).defer_version,second.defer_version);
  const expired=await inbox(next,'expire');
  assert.equal(expired.defer_until,0);
  await post(next,second.defer_version,{action:'restore',status:409});
  await post(next,expired.defer_version,{action:'restore',status:409});
  // Exercise the real transport after expiry, including its admission request.
  const {signal}=new AbortController();
  const source=await connectManager3({signal,fetchImpl:(path,options)=>fetch(base+path,{...options,
    headers:{...options.headers,Cookie:next.cookie,Origin:base,'Sec-Fetch-Site':'same-origin','X-Test-Idea':'normal'}})});
  const input={action:'defer',conversation_id:101,version:expired.defer_version};
  const again=await source.changeDeferral(input,signal);
  assert.equal(again.until-again.now,900);
  assert.equal(await source.changeDeferral(input,signal),null);
  const page=await source.readInbox({queue:'all',project_key:'anytour'},signal);
  assert.equal(page.conversations[0].defer_until,again.until);
});

test('Manager3 deferrals follow the actual question and only eligible inbox rows',async t=>{
  const {login,inbox,post}=await ideaApi(t);
  const session=await login(2), row=await inbox(session);
  await post(session,row.defer_version,{scenario:'edit',status:409});
  const saved=await post(session,row.defer_version);
  for (const scenario of ['edit','repeat','metadata','channel','owner','future']) {
    const changed=await inbox(session,scenario);
    assert.equal(changed.last_preview_text,row.last_preview_text,scenario);
    assert.equal(changed.defer_until,0,scenario);
    assert.notEqual(changed.defer_version,saved.defer_version,scenario);
    await post(session,saved.defer_version,{action:'restore',scenario,status:409});
  }
  for (const scenario of ['unassigned','due','command','legacy']) {
    const fresh=await inbox(session,scenario);
    assert.deepEqual(Object.keys(fresh).filter(key=>key.startsWith('defer_')),[],scenario);
    await post(session,saved.defer_version,{action:'restore',scenario,status:scenario==='legacy'?503:409});
  }
  assert.equal((await inbox(session)).defer_version,saved.defer_version);
  const changed=await inbox(session,'edit');
  const changedSaved=await post(session,changed.defer_version,{scenario:'edit'});
  assert.equal((await inbox(session,'edit')).defer_version,changedSaved.defer_version);
  assert.equal((await inbox(session)).defer_until,0);
});

test('Manager3 deferrals enforce route, same-origin session, ACL and strict commands',async t=>{
  const {login,inbox,post}=await ideaApi(t);
  const session=await login(1), {defer_version:version}=await inbox(session);
  await post(session,version,{method:'GET',status:405});
  await post(session,version,{suffix:'?extra=1',status:404});
  await post(session,version,{headers:{'Content-Type':'text/plain'},status:415});
  await post(session,version,{headers:{Cookie:''},status:401});
  for (const headers of [{Origin:'https://other.invalid'},{Origin:'null'},{'Sec-Fetch-Site':'cross-site'},{'Sec-Fetch-Site':undefined},
    {'X-Manager3-Deferral':'0'},{'X-Manager3-Binding':'0'.repeat(64)}]) {
    await post(session,version,{headers,status:403});
  }
  await post(session,version,{fields:{csrf:'invalid'},status:403});
  await post(session,version,{scenario:'revoke',status:403});
  await post(session,version,{scenario:'role',status:403});
  await post(session,version,{scenario:'owner',status:409});
  await post(session,version,{fields:{conversation_id:102},status:409});
  for (const fields of [{action:'send'},{manager_id:2},{defer_until:123},{text:'PRIVATE'},
    {conversation_id:'101'},{conversation_id:0},{version:'A'.repeat(64)},{version:undefined}]) {
    await post(session,version,{fields,status:400});
  }
  const row=await inbox(session);
  assert.equal(row.defer_version,version);
  assert.equal(row.defer_until,0);
  await post(session,version,{scenario:'failure',status:503});
  await post(session,version,{scenario:'logout',status:401});
  assert.equal((await inbox(await login(1))).defer_until,0);
});

test('Ghost impressions through the actual API require the session, CSRF, version and cabinet',async t=>{
  const dir=await mkdtemp(join(tmpdir(),'ghost-api-'));
  t.after(()=>rm(dir,{recursive:true,force:true}));
  const root=fileURLToPath(new URL('..',import.meta.url));
  await mkdir(join(dir,'manager'));
  await copyFile(join(root,'manager/api.php'),join(dir,'manager/api.php'));
  for (const path of ['services','manager/lib']) await symlink(join(root,path),join(dir,path));
  for (const path of ['config.php','maxsearchclass.php']) await writeFile(join(dir,path),'<?php');
  const base=await fixture(t,{dir});
  const login=await fetch(base+'/manager/test-login',{method:'POST',body:JSON.stringify({id:1})});
  const cookie=login.headers.get('set-cookie').split(';')[0];
  const {binding,csrf}=await login.json();
  const headers={Cookie:cookie,'Content-Type':'application/json','X-Test-Transcript':'1'};
  const read=await fetch(base+'/manager/manager3-read.php',{method:'POST',headers:{...headers,
    'X-Manager3-Read':'1','X-Manager3-Binding':binding,'Sec-Fetch-Site':'same-origin'},
    body:JSON.stringify({action:'conversation',conversation_id:101,csrf})});
  assert.equal(read.headers.get('X-Manager3-Ghost-Owner'),'1');
  const {ghost_id}= (await read.json()).ghost_audit;
  const input={action:'ghost_text_event',conversation_id:101,message_id:2,event:'shown',cabinet:'manager3',ghost_id,csrf};
  const anonymous=await fetch(base+'/manager/api.php',{method:'POST',headers:{'Content-Type':'application/json'},
    body:JSON.stringify({...input,event:'observed',ghost_id:undefined,foreground_ms:0})});
  assert.equal(anonymous.status,401);
  assert.equal(anonymous.headers.has('set-cookie'),false);
  const post=async(fields={},proof=binding)=>{
    const r=await fetch(base+'/manager/api.php',{method:'POST',headers:{...headers,...(proof?{'X-Manager3-Binding':proof}:{})},
      body:JSON.stringify({...input,...fields})});
    assert.equal(r.headers.get('cache-control'),'no-store');
    return [r.status,(await r.json()).recorded];
  };
  const observation={event:'observed',ghost_id:undefined,foreground_ms:5};
  assert.deepEqual(await post(observation),[200,true]);
  assert.equal((await post({...observation,reason:'disabled'}))[0],422);
  assert.equal((await post({...observation,reason:'disabled',cabinet:'manager2'},null))[0],422);
  assert.deepEqual(await post({...observation,cabinet:'manager2'},null),[200,true]);
  assert.equal((await post(observation,null))[0],403);
  assert.deepEqual(await post({...observation,message_id:1}),[200,false]);
  assert.deepEqual(await post({event:'received',foreground_ms:200}),[200,true]);
  assert.deepEqual(await post({event:'blocked',reason:'covered'}),[200,true]);
  assert.deepEqual(await post({event:'visible',render_ms:120}),[200,true]);
  for(const fields of [{event:'observed',foreground_ms:1},{event:'received',ghost_id:undefined},
    {event:'blocked',reason:'PRIVATE'},{event:'blocked',reason:null},{event:'shown',render_ms:-1},
    {event:'visible',render_ms:'300'},{event:'visible',render_ms:3600001},{event:'accepted',render_ms:20}]){
    assert.equal((await post(fields))[0],422);
  }
  assert.deepEqual(await post({foreground_ms:60000,render_ms:120}),[200,true]);
  assert.deepEqual(await post(),[200,true]);
  for (const foreground_ms of [null,1.5,-1,60001,'3000',true]) {
    assert.equal((await post({foreground_ms}))[0],422);
  }
  assert.equal((await post({foreground_ms:1000,event:'accepted'}))[0],422);
  assert.deepEqual(await post({cabinet:'manager2'},null),[200,true]);
  assert.deepEqual(await post({ghost_id:'0'.repeat(64)}),[200,false]);
  assert.equal((await post({ghost_id:null}))[0],422);
  assert.equal((await post({cabinet:'manager2'}))[0],403);
  assert.equal((await post({},null))[0],403);
  assert.equal((await post({},'old'))[0],403);
  assert.equal((await post({csrf:'old'}))[0],403);
  const watch=async(fields={},proof=binding,extra={})=>{
    const r=await fetch(base+'/manager/api.php',{method:'POST',
      headers:{...headers,...(proof?{'X-Manager3-Binding':proof}:{}),...extra},
      body:JSON.stringify({action:'ghost_watch',conversation_id:101,latest_message_id:2,cabinet:'manager3',csrf,...fields})});
    assert.equal(r.headers.get('set-cookie'),null);
    assert.equal(r.headers.get('cache-control'),'no-store');
    return [r.status,await r.json()];
  };
  const ready={ok:true,changed:false,ready:true};
  assert.deepEqual(await watch(),[200,ready]);
  assert.deepEqual(await watch({cabinet:'manager2'},null),[200,ready]);
  const marker=join(dir,'manager_ghost_focus_1.json');
  for(const foreground of ['true',1,false,null])assert.equal((await watch({foreground}))[0],422);
  assert.equal((await watch({foreground:true},'stale'))[0],403);
  assert.equal((await watch({foreground:true,csrf:'invalid'}))[0],403);
  assert.equal((await watch({foreground:true},binding,{'X-Test-Other-Owner':'1'}))[0],404);
  const inline={cabinet:'manager2',foreground:true,await_ready:true,include_ghost_status:true};
  const deadline={cabinet:'manager3',foreground:true,await_ready:true,deadline_hint:true};
  for(const [options,key,proof] of [[inline,'include_ghost_status',null],[deadline,'deadline_hint',binding]]){
    for(const bad of ['true',1,false,null])assert.equal((await watch({...options,[key]:bad},proof))[0],422);
    for(const bad of [{foreground:undefined},{await_ready:undefined},{latest_message_id:0}]){
      assert.equal((await watch({...options,...bad},proof))[0],422);
    }
    assert.equal((await watch({...options,csrf:'invalid'},proof))[0],403);
    assert.equal((await watch(options,proof,{'X-Test-Other-Owner':'1'}))[0],404);
  }
  assert.equal((await watch({...deadline,include_ghost_status:true}))[0],422);
  assert.equal((await watch({...inline,deadline_hint:true},null))[0],422);
  assert.equal((await watch(inline))[0],403);
  assert.equal((await watch(deadline,null))[0],403);
  await assert.rejects(readFile(marker),{code:'ENOENT'});
  for (const race of ['logout','owner']){
    assert.deepEqual(await watch(inline,null,{'X-Test-Revalidate':race}),[404,{ok:false,error:'not_found'}]);
  }
  assert.deepEqual(await watch(inline,null,{'X-Test-Revalidate':'new'}),[200,{ok:true,changed:true,ready:false}]);
  const legacy={action:'ghost_text_status',cabinet:'manager2'};
  assert.deepEqual(await watch(legacy,null,{'X-Test-Revalidate':'owner'}),[404,{ok:false,error:'not_found'}]);
  assert.deepEqual(await watch(legacy,null,{'X-Test-Revalidate':'new'}),
    [200,{ok:true,draft_suggestion:null,ghost_pending:false}]);
  for(const cabinet of ['manager2','manager3']){
    assert.deepEqual(await watch({cabinet,foreground:true},cabinet==='manager3'?binding:null),[200,ready]);
    const focus=JSON.parse(await readFile(marker,'utf8'));
    assert.equal(focus.cid,101);
    assert.equal(focus.cabinet,cabinet);
    assert.ok(Number.isSafeInteger(focus.at_ms)&&focus.at_ms>0);
  }
  assert.deepEqual(await watch(deadline),[200,ready]);
  assert.deepEqual(await watch({...inline,include_ghost_status:undefined},null),[200,ready]);
  assert.deepEqual(await watch({...inline,latest_message_id:1},null),[200,{ok:true,changed:true,ready:false}]);
  assert.deepEqual(await watch(inline,null,{'X-Test-Pending':'1'}),[200,{...ready,ready:false}]);
  const digest=read.headers.get('X-Manager3-Transcript');
  const current={...deadline,include_decision:true,transcript_digest:digest};
  const [code,held]=await watch(current);
  assert.equal(code,200);
  assert.equal(held.ghost_read?.digest,digest);
  const projection=held.ghost_read.result;
  assert.equal(projection.ghost_audit.ghost_id,ghost_id);
  assert.deepEqual(Object.keys(projection).sort(),['current_source_id','ghost_audit','ok','same_transcript','viewer_id']);
  assert.equal(projection.same_transcript,true);
  for (const bad of [false,null,1,'',digest+'0'])assert.equal((await watch({...current,transcript_digest:bad}))[0],422);
  assert.equal((await watch({...inline,transcript_digest:digest},null))[0],422);
  assert.equal((await watch({include_decision:true}))[0],422);
  assert.deepEqual(await watch(current,binding,{'X-Test-Edit':'1'}),[200,{ok:true,changed:true,ready:false}]);
  assert.deepEqual(await watch(current,binding,{'X-Test-No-Contact':'1','X-Test-Edit':'1'}),[200,{ok:true,changed:true,ready:false}]);
  for(const [request,proof] of [[current,binding],[{...inline,include_decision:true},null]]){
    assert.deepEqual(await watch(request,proof,{'X-Test-No-Contact':'1'}),
      [200,{ok:true,changed:false,ready:false,decision:'no_contact'}]);
  }
  const [http,combined]=await watch(inline,null);
  assert.equal(http,200);
  const [statusHttp,status]=await watch(legacy,null);
  assert.equal(statusHttp,200);
  assert.equal(status.draft_suggestion.ghost_id,ghost_id);
  const [legacyHttp,oldJob]=await watch(legacy,null,{'X-Test-Legacy':'1'});
  assert.equal(legacyHttp,200);
  assert.equal(oldJob.draft_suggestion.ghost_id,ghost_id);
  // Two independent fixtures can prepare the same proposal in different seconds.
  assert.deepEqual(combined,{...ready,ghost_status:{...status,draft_suggestion:{
    ...status.draft_suggestion,prepared_at:combined.ghost_status.draft_suggestion.prepared_at}}});
  assert.deepEqual(await watch({},binding,{'X-Test-Pending':'1'}),[200,{...ready,ready:false}]);
  assert.deepEqual(await watch({latest_message_id:1}),[200,{ok:true,changed:true,ready:false}]);
  assert.deepEqual(await watch({latest_message_id:0,cabinet:'manager2'},null),[200,{ok:true,changed:true,ready:false}]);
  assert.equal((await watch({latest_message_id:-1}))[0],422);
  assert.equal((await watch({cabinet:'manager2'}))[0],403);
  assert.equal((await watch({},'stale'))[0],403);
  assert.equal((await watch({csrf:'invalid'}))[0],403);
  assert.equal((await watch({conversation_id:909}))[0],404);
  assert.equal((await watch({},binding,{'X-Test-Other-Owner':'1'}))[0],404);
  assert.equal((await watch({cabinet:'manager2'},null,{'X-Test-Other-Owner':'1'}))[0],404);
});

test('Manager3 HTTP reads enforce admission across changes of login and session locks', {timeout:20000}, async t=>{
  const base=await fixture(t);
  const path='/manager/manager3-read.php';
  let cookie='', session;
  const login=async id=>{
    const r=await fetch(base+'/manager/test-login',{method:'POST',headers:{Cookie:cookie},body:JSON.stringify({id})});
    cookie=r.headers.get('set-cookie').split(';')[0];
    return {...await r.json(),generation:1,admitted:true};
  };
  const send=async (url,options)=>{
    const r=await fetch(base+url,{...options,headers:{Cookie:cookie,...options.headers}});
    if (!r.ok || JSON.parse(options.body).action!=='conversation') assert.equal(r.headers.get('X-Manager3-Transcript'),null);
    assert.equal(r.headers.get('X-Manager3-Read'),r.ok?'1':null);
    assert.equal(r.headers.get('cache-control'),'no-store');
    assert.equal(r.headers.get('set-cookie'),null);
    assert.equal(r.headers.get('vary'),'Cookie');
    assert.equal(r.headers.get('x-content-type-options'),'nosniff');
    assert.match(r.headers.get('content-type'),/^application\/json/);
    return r;
  };
  const expectDenied=async(status,fields={},headers={},options={},suffix='')=>{
    const r=await send(path+suffix,{method:'POST',headers:{'Content-Type':'application/json',
      'X-Manager3-Read':'1','X-Manager3-Binding':session?.binding??'0'.repeat(64),...headers},
      body:JSON.stringify({action:'inbox',csrf:session?.csrf??'invalid',...fields}),...options});
    assert.equal(r.status,status);
    const data=await r.json();
    assert.deepEqual(Object.keys(data).sort(),['error','ok']);
    assert.equal(data.ok,false);
  };
  await expectDenied(401);
  session=await login(2);
  const mediaHeaders={'Content-Type':'application/json','X-Manager3-Read':'1','X-Test-Media':'1',
    'X-Manager3-Binding':session.binding,'X-Test-During-Session':'1'};
  const detailWithFiles=await send(path,{method:'POST',headers:mediaHeaders,
    body:JSON.stringify({action:'conversation',conversation_id:101,csrf:session.csrf})});
  const files=(await detailWithFiles.json()).messages.at(-1).attachments;
  assert.equal(files.length,1);
  assert.deepEqual(files[0],{type:'image',index:1,revision:files[0].revision});
  assert.match(files[0].revision,/^[a-f0-9]{64}$/);
  const media={action:'attachment',conversation_id:101,message_id:2,attachment:1,revision:files[0].revision};
  const requestMedia=(fields={},headers={})=>fetch(base+path,{method:'POST',
    headers:{Cookie:cookie,...mediaHeaders,...headers},body:JSON.stringify({...media,csrf:session.csrf,...fields})});
  const png=await requestMedia();
  assert.equal(png.headers.get('X-Manager3-Read'),'1');
  assert.equal(png.status,200);
  assert.equal(png.headers.get('content-type'),'image/png');
  assert.equal(png.headers.get('cache-control'),'no-store');
  assert.equal(png.headers.get('set-cookie'),null);
  assert.equal(png.headers.get('x-content-type-options'),'nosniff');
  assert.equal(Buffer.from(await png.arrayBuffer()).toString('base64'),'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAGUlEQVR4AQEOAPH/AAx4SBKqmwAOfFAojIIa+gQ00971XwAAAABJRU5ErkJggg==');
  for(const fields of [{conversation_id:102},{message_id:1},{attachment:-1},{attachment:21},{attachment:0},
    {attachment:'1'},{revision:'f'.repeat(64)},{url:'https://example.test/'}]) {
    const denied=await requestMedia(fields);
    assert.ok(denied.status>=400 && denied.status<500);
    assert.equal((await denied.json()).ok,false);
  }
  for(const race of ['replaced','removed']) {
    const stale=await requestMedia({},{'X-Test-Race':race});
    assert.equal(stale.status,404,race);
    assert.equal((await stale.json()).ok,false);
    const fresh=await requestMedia();
    assert.equal(fresh.status,200,race);
    await fresh.arrayBuffer();
  }
  for(const race of ['revoke','moved','logout']) {
    const denied=await requestMedia({},{'X-Test-Race':race});
    assert.equal(denied.status,race==='logout'?401:403,race);
    assert.equal((await denied.json()).ok,false);
  }
  session=await login(2);
  assert.equal((await requestMedia()).status,403);
  const options={currentSession:()=>session,fetchImpl:send};
  const transport=createManager3Transport(options);
  let view;
  const reader=createManager3Reader({...options,...transport,present:v=>view=v});
  assert.equal(await reader.list('all'),true);
  assert.equal(view.rows.length,1);
  assert.equal(view.rows[0].queueReason,'reply');
  assert.equal(await reader.open(view.rows[0]),true);
  assert.equal(view.ghost.text,'Когда хотите вылететь?');
  reader.clear();
  const withBot=createManager3Transport({...options,fetchImpl:(url,init)=>
    send(url,{...init,headers:{...init.headers,'X-Test-Bot':'1'}})});
  const afterBot=createManager3Reader({...options,...withBot,present:v=>view=v});
  for (let attempt=0;attempt<2;attempt++) {
    assert.equal(await afterBot.list('all'),true);
    assert.equal(view.rows[0].latest,2);
    assert.equal(await afterBot.open(view.rows[0]),true);
    assert.equal(view.messages.at(-1).text,'Бот');
    assert.equal(view.messages.at(-1).author,'bot');
    assert.equal(view.ghost?.text,'Когда хотите вылететь?');
  }
  afterBot.clear();
  await expectDenied(403,{csrf:'wrong'});
  await expectDenied(403,{}, {'Sec-Fetch-Site':'cross-site'});
  for (const version of ['0','2','01','1, 2']) await expectDenied(403,{}, {'X-Manager3-Read':version});
  await expectDenied(415,{}, {'Content-Type':'text/plain'});
  await expectDenied(405,{}, {}, {method:'GET',body:undefined});
  await expectDenied(404,{}, {}, {},'?id=101');
  await expectDenied(400,{action:'take'});
  await expectDenied(400,{viewer_id:2});
  await expectDenied(400,{action:'conversation',conversation_id:'101'});
  await expectDenied(400,{action:'conversation',conversation_id:101,open_unread:true});
  await expectDenied(400,{csrf:'x'.repeat(2100)});
  const detail={action:'conversation',conversation_id:101};
  const header='X-Manager3-Transcript';
  const read=async headers=>{
    const r=await send(path,{method:'POST',headers:{'Content-Type':'application/json',
      'X-Manager3-Read':'1','X-Manager3-Binding':session.binding,'X-Test-Transcript':'1',...headers},
      body:JSON.stringify({...detail,csrf:session.csrf})});
    assert.equal(r.status,200);
    const raw=await r.text();
    return {digest:r.headers.get(header),owner:r.headers.get('X-Manager3-Ghost-Owner'),data:JSON.parse(raw),bytes:Buffer.byteLength(raw)};
  };
  const initial=await read({'X-Test-Pending':'1'});
  assert.match(initial.digest,/^[0-9a-f]{64}$/);
  assert.equal(initial.data.messages.length,2);
  const repeat={[header]:initial.digest};
  const pending=await read({...repeat,'X-Test-Pending':'1'});
  assert.equal(pending.owner,null);
  assert.equal(pending.digest,initial.digest);
  assert.deepEqual(pending.data,{ok:true,viewer_id:2,same_transcript:true,current_source_id:null,ghost_audit:null});
  const ready=await read(repeat);
  assert.equal(ready.digest,initial.digest);
  const invalid=await read({[header]:initial.digest+'0'});
  assert.equal(invalid.digest,initial.digest);
  assert.deepEqual(invalid.data.messages,initial.data.messages);
  assert.equal(invalid.data.ghost_audit.draft,'Когда хотите вылететь?');
  // The admin sees the audit without an owner receipt, on either wire form.
  assert.equal(Object.hasOwn(invalid.data.ghost_audit,'ghost_id'),false);
  assert.equal(Object.hasOwn(ready.data.ghost_audit,'ghost_id'),false);
  // Each HTTP request prepares a new synthetic draft with its own expiry.
  assert.match(ready.data.ghost_audit.expires_at,/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/);
  assert.deepEqual(ready.data,{ok:true,viewer_id:2,same_transcript:true,current_source_id:2,
    ghost_audit:{...invalid.data.ghost_audit,expires_at:ready.data.ghost_audit.expires_at}});
  assert.ok(ready.bytes<initial.bytes && pending.bytes<initial.bytes);
  t.diagnostic(`Transcript response bytes: full ${initial.bytes}, pending ${pending.bytes}, ready ${ready.bytes}`);
  const edit=await read({...repeat,'X-Test-Edit':'1'});
  assert.notEqual(edit.digest,initial.digest);
  assert.equal(edit.data.messages[0].id,initial.data.messages[0].id);
  assert.equal(edit.data.messages[0].text,'Исправлено');
  await expectDenied(403,detail,{...repeat,'X-Test-Transcript':'1','X-Test-Race':'revoke'});
  await expectDenied(403,{...detail,conversation_id:102});
  await expectDenied(401,detail,{'X-Test-Race':'logout'});
  await expectDenied(403,detail,{'X-Test-Race':'revoke'});
  await expectDenied(403,detail,{'X-Test-Race':'moved'});
  await expectDenied(403,{}, {'X-Test-Race':'moved'});
  await expectDenied(403,{}, {'X-Test-Race':'demote'});
  await expectDenied(403,detail,{'X-Test-Race':'demote'});
  for (const race of ['edit','button','earlier']) {
    const edited=await send(path,{method:'POST',headers:{'Content-Type':'application/json',
      'X-Manager3-Read':'1','X-Manager3-Binding':session.binding,'X-Test-Race':race},
      body:JSON.stringify({...detail,csrf:session.csrf})});
    assert.equal(edited.status,200,race);
    const result=await edited.json();
    assert.equal(result.messages.length,2,race);
    assert.equal(result.ghost_audit,null,race);
    assert.equal(result.current_source_id,null,race);
  }
  for (const id of [2,3]) {
    const newer=await login(id);
    assert.equal(newer.csrf, session.csrf);
    assert.notEqual(newer.binding,session.binding);
    await expectDenied(403);
    await expectDenied(403,detail);
    session=newer;
    const rebound=await read(repeat);
    assert.notEqual(rebound.digest,initial.digest);
    assert.deepEqual(rebound.data.messages,initial.data.messages);
    assert.equal(await reader.list('all'),true);
  }
  await expectDenied(403,{}, {'X-Test-Demoted':'1'});
  session=await login(1);
  reader.clear();
  assert.equal(await reader.list('all'),true);
  assert.deepEqual(view.rows.map(row=>row.id),[101]);
  assert.equal((await read({})).data.viewer_id,1);
  const owner=await read({});
  assert.match(owner.data.ghost_audit.ghost_id,/^[a-f0-9]{64}$/);
  const next=await read({[header]:owner.digest});
  assert.equal(owner.owner,'1');
  assert.equal(next.owner,'1');
  assert.equal(next.data.same_transcript,true);
  assert.equal(next.data.ghost_audit.ghost_id,owner.data.ghost_audit.ghost_id);
  const other={'X-Test-Other-Owner':'1'};
  await expectDenied(403,detail,other);
  const mediaForOwner={...mediaHeaders,'X-Manager3-Binding':session.binding};
  const owned=await send(path,{method:'POST',headers:mediaForOwner,
    body:JSON.stringify({...detail,csrf:session.csrf})});
  const image=(await owned.json()).messages.at(-1).attachments[0];
  const body={revision:image.revision};
  const download=await requestMedia(body,mediaForOwner);
  assert.equal(download.status,200);
  assert.equal(download.headers.get('cache-control'),'no-store');
  assert.equal((await requestMedia(body,{...mediaForOwner,...other})).status,403);
  session=await login(99);
  await expectDenied(403);
  await expectDenied(403,detail);
});

test('session admission discloses only the existing credentials to an active same-origin AnyTour account', async t=>{
  const base=await fixture(t);
  let cookie='';
  const login=async id=>{
    const r=await fetch(base+'/manager/test-login',{method:'POST',headers:{Cookie:cookie},body:JSON.stringify({id})});
    cookie=r.headers.get('set-cookie').split(';')[0];
    return r.json();
  };
  async function check(status,headers={},body={action:'session'},suffix='') {
    const r=await fetch(base+'/manager/manager3-read.php'+suffix,{method:'POST',headers:{Cookie:cookie,
      'Content-Type':'application/json','X-Manager3-Read':'1','Sec-Fetch-Site':'same-origin','X-Test-During-Session':'1',...headers},
      body:JSON.stringify(body)});
    assert.equal(r.status,status);
    assert.equal(r.headers.get('X-Manager3-Read'),r.ok?'1':null);
    assert.equal(r.headers.get('X-Manager3-Ghost-Watch'),r.ok?'1':null);
    assert.equal(r.headers.get('X-Manager3-Ideas'),r.ok?'1':null);
    assert.equal(r.headers.get('X-Manager3-Ghost-Diagnostics'),r.ok?'1':null);
    assert.equal(r.headers.get('X-Manager3-Ghost-Owner'),null);
    assert.equal(r.headers.get('cache-control'),'no-store');
    assert.equal(r.headers.get('X-Manager3-Transcript'),null);
    assert.equal(r.headers.get('set-cookie'),null);
    assert.equal(r.headers.get('vary'),'Cookie');
    const data=await r.json();
    assert.equal(r.headers.get('X-Manager3-Perspective'),r.ok&&data.actorId===2?'1':null);
    assert.equal(r.headers.get('X-Manager3-Perspective-Reason'),r.ok&&data.actorId===2?'1':null);
    if(status!==200)assert.deepEqual(Object.keys(data).sort(),['error','ok']);
    return data;
  }
  const session=await login(2);
  assert.deepEqual(await check(200),{ok:true,...session});
  await check(403,{'Sec-Fetch-Site':'same-site'});
  await check(403,{'Sec-Fetch-Site':''});
  await check(403,{'X-Manager3-Read':''});
  await check(403,{'X-Manager3-Read':'2'});
  await check(404,{},undefined,'?x=1');
  await check(400,{},{action:'session',viewer_id:2});
  await check(400,{},{action:'session',conversation_id:101});
  await check(403,{'X-Test-Race':'revoke'});
  await check(401,{'X-Test-Race':'logout'});
  await check(401,{Cookie:''});
  await check(401,{Cookie:'anytour_manager_panel=unknownsession'});
  const again=await login(2);
  assert.notEqual(again.binding,session.binding);
  await check(403,{'X-Manager3-Binding':session.binding});
  assert.deepEqual(await check(200),{ok:true,...again});
  const owner=await login(1);
  assert.deepEqual(await check(200),{ok:true,...owner});
  await login(99);
  await check(403);
});

test('Manager3 perspective keeps admin identity, manager order and holds without a usable write version', async t=>{
  const {login,request,post}=await ideaApi(t);
  const admin=await login(2), manager=await login(1);
  const read=(user,fields,status=200,scenario='smart')=>request(user,fields,{scenario,read:true,status});
  const directory={action:'perspectives'}, own={action:'ideas'}, view={...own,view_manager_id:1};
  assert.deepEqual(await read(admin,directory),{ok:true,viewer_id:2,managers:[{id:1,name:'PRIVATE manager'}]});
  for (const fields of [directory,view]) {
    await read(manager,fields,403);
    await read(admin,{...fields,csrf:'invalid'},403);
    await read(admin,{...fields,actor:1},400);
  }
  for (const view_manager_id of [0,-1,null,1.1,'1',true,{},Number.MAX_SAFE_INTEGER+1])
    await read(admin,{...own,view_manager_id},400);
  for (const view_manager_id of [2,3,99]) await read(admin,{...own,view_manager_id},403);
  for (const action of ['inbox','perspectives','conversation'])
    await read(admin,{action,view_manager_id:1,...(action==='conversation'?{conversation_id:101}:{})},400);
  await read(admin,{...view,page:0},400);
  const ownerPage=await read(manager,own);
  const before=await read(admin,view);
  assert.equal(before.viewer_id,2);
  assert.equal(before.view_manager_id,1);
  assert.notEqual(before.ideas_revision,ownerPage.ideas_revision);
  const projection=x=>[x.id,x.idea,x.idea_lane];
  assert.deepEqual(before.conversations.map(projection),ownerPage.conversations.map(projection));
  assert.doesNotMatch(JSON.stringify(before),/fresh_question|defer_version|latest_message_id|ghost_id|draft/);
  const next=await read(admin,{...view,page:2});
  assert.equal(next.ideas_previous_revision,before.ideas_revision);
  assert.equal(next.view_manager_id,1);
  assert.equal(next.conversations.length,2);
  const reason={action:'perspective_reason',view_manager_id:1,conversation_id:101};
  const expected={ok:true,viewer_id:2,view_manager_id:1,conversation_id:101,reason:'active'};
  assert.deepEqual(await read(admin,reason),expected);
  assert.deepEqual(await read(admin,reason,200,'smart-owner'),{...expected,reason:'unavailable'});
  assert.deepEqual(await read(admin,{...reason,conversation_id:999}),{...expected,conversation_id:999,reason:'unavailable'});
  await read(manager,reason,403);
  await read(admin,{...reason,view_manager_id:2},403);
  await read(admin,{...reason,csrf:'invalid'},403);
  await read(admin,{...reason,page:1},400);
  for (const field of ['conversation_id','view_manager_id']) {
    for (const invalid of [undefined,null,0,-1,'1',Number.MAX_SAFE_INTEGER+1])
      await read(admin,{...reason,[field]:invalid},400);
  }
  const saved=await post(manager,ownerPage.conversations[0].defer_version,{scenario:'smart'});
  assert.deepEqual(await read(admin,reason),{...expected,reason:'deferred'});
  const deferred=await read(admin,view);
  assert.equal(deferred.deferred_total,1);
  const last=deferred.conversations.at(-1);
  assert.equal(last.id,101);
  assert.equal(last.defer_until,saved.defer_until);
  assert.equal(last.defer_version,'0'.repeat(64));
  assert.equal((await read(admin,own)).deferred_total,0);
  await post(admin,last.defer_version,{scenario:'smart',status:409,action:'restore'});
  await post(admin,saved.defer_version,{scenario:'smart',status:400,action:'restore',fields:{view_manager_id:1}});
  assert.equal((await read(manager,own)).deferred_total,1);
  assert.deepEqual((await read(admin,view,200,'smart-owner')).conversations,[]);
});

test('Manager3 perspective rejects changed session, membership, target or assignment before release',async t=>{
  const base=await fixture(t);
  const login=await fetch(base+'/manager/test-login',{method:'POST',body:JSON.stringify({id:2})});
  const cookie=login.headers.get('set-cookie').split(';')[0];
  const {csrf,binding}=await login.json();
  for (const action of ['ideas','perspectives','perspective_reason']) {
    const body=JSON.stringify({action,csrf,...(action!=='perspectives'?{view_manager_id:1}:{}),
      ...(action==='perspective_reason'?{conversation_id:101}:{})});
    for (const race of ['logout','demote','revoke','viewer-promoted','viewer-removed','viewer-disabled',
        ...(action!=='perspectives'?['reassigned']:[])]) {
      const r=await fetch(base+'/manager/manager3-read.php',{method:'POST',body,headers:{
        Cookie:cookie,'Content-Type':'application/json','X-Manager3-Read':'1','Sec-Fetch-Site':'same-origin',
        'X-Manager3-Binding':binding,'X-Test-Race':race}});
      assert.equal(r.status,race==='logout'?401:403,action+' '+race);
      assert.equal(r.headers.get('set-cookie'),null);
      assert.equal(r.headers.get('cache-control'),'no-store');
      assert.deepEqual(await r.json(),{ok:false,error:race==='logout'?'unauthorized':'unavailable'});
    }
  }
});

test('Manager3 Ideas uses the admitted owner, never returns draft text, and rechecks access', async t=>{
  const base=await fixture(t);
  const login=await fetch(base+'/manager/test-login',{method:'POST',body:JSON.stringify({id:1})});
  const cookie=login.headers.get('set-cookie').split(';')[0];
  const headers={Cookie:cookie,'Content-Type':'application/json','X-Manager3-Read':'1','Sec-Fetch-Site':'same-origin'};
  const read=async (body,status=200,extra={})=>{
    const r=await fetch(base+'/manager/manager3-read.php',{method:'POST',headers:{...headers,...extra},
      body:JSON.stringify(body)});
    assert.equal(r.status,status);
    assert.equal(r.headers.get('X-Manager3-Ideas'),r.ok&&body.action==='session'?'1':null);
    assert.equal(r.headers.get('cache-control'),'no-store');
    assert.equal(r.headers.get('set-cookie'),null);
    assert.equal(r.headers.get('X-Manager3-Transcript'),null);
    const data=await r.json();
    if(!r.ok) assert.deepEqual(data,{ok:false,error:'unavailable'});
    return data;
  };
  const {csrf,binding}=await read({action:'session'});
  const ideas={action:'ideas',csrf};
  await read(ideas,403);
  headers['X-Manager3-Binding']=binding;
  await read({...ideas,viewer_id:2},400);
  await read({...ideas,csrf:'invalid'},403);
  await read(ideas,403,{'X-Manager3-Binding':'0'.repeat(64)});
  const pending=await read(ideas,200,{'X-Test-Pending':'1'});
  assert.deepEqual(pending.conversations.map(row=>[row.id,row.idea]),[
    [101,{action:'reply',reason:'incoming',ghost:false,baseline:true}]
  ]);
  const ready=await read(ideas);
  assert.deepEqual(ready.conversations.map(row=>[row.id,row.idea]),[
    [101,{action:'clarify',reason:'incoming',ghost:true,baseline:true}]
  ]);
  assert.doesNotMatch(JSON.stringify(ready),/Когда хотите вылететь|ghost_id|draft|purchase_30d_pct/);
  assert.equal((await read({action:'inbox',csrf})).conversations[0].idea,undefined);
  const empty=await read({...ideas,page:2},200,{'X-Test-Other-Owner':'1'});
  assert.deepEqual(empty.conversations,[]);
  assert.deepEqual([empty.ideas_page,empty.ideas_pages,empty.ideas_total,empty.deferred_total],[1,1,0,0]);
  await read(ideas,403,{'X-Test-Race':'moved'});
  for (const race of ['button','edit']) await read(ideas,503,{'X-Test-Race':race});
});

// Only the small shared read layer is present. Add each projection to the
// fixture *after* verifying the preceding route works without its files.
const isolated = String.raw`<?php
// The isolated PHP process has no network transport. Only the two synthetic
// Telegram responses below are available, through the real stream callbacks.
foreach (['CURLOPT_CONNECTTIMEOUT','CURLOPT_TIMEOUT','CURLOPT_FOLLOWLOCATION','CURLOPT_PROTOCOLS',
    'CURLPROTO_HTTPS','CURLOPT_SSL_VERIFYPEER','CURLOPT_SSL_VERIFYHOST','CURLOPT_WRITEFUNCTION',
    'CURLOPT_POST','CURLOPT_POSTFIELDS','CURLINFO_HTTP_CODE'] as $i=>$name) {
    if (!defined($name)) define($name, 100000+$i);
}
function curl_init($url) { return (object)['url'=>$url,'options'=>[]]; }
function curl_setopt_array($ch,$options) { $ch->options=$options; return true; }
function curl_setopt($ch,$key,$value) { $ch->options[$key]=$value; return true; }
function curl_getinfo($ch,$key) { return $key===CURLINFO_HTTP_CODE ? 200 : null; }
function curl_errno($ch) { return 0; }
function curl_close($ch) {}
function curl_exec($ch) {
    if (($_SERVER['HTTP_X_TEST_MEDIA']??'')!=='telegram') throw new RuntimeException('unexpected media fetch');
    $data=match ($ch->url) {
        'https://api.telegram.org/botsynthetic/getFile'=>
            ($ch->options[CURLOPT_POSTFIELDS]??null)==='file_id=synthetic'
                ? '{"ok":true,"result":{"file_path":"documents/trip.pdf"}}'
                : throw new RuntimeException('unexpected file'),
        'https://api.telegram.org/file/botsynthetic/documents/trip.pdf'=>file_get_contents(__DIR__.'/archive/trip.pdf'),
        default=>throw new RuntimeException('unexpected URL'),
    };
    return $ch->options[CURLOPT_WRITEFUNCTION]($ch,$data)===strlen($data);
}
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') exit;
require __DIR__.'/services/Manager3ReadApp.php';
require __DIR__.'/services/Manager3ReadHttp.php';
$_SERVER['SCRIPT_NAME'] = $_SERVER['REQUEST_URI'];
if ($_SERVER['SCRIPT_NAME'] === '/manager/test-login') {
    ManagerHttp::startJson();
    $_SESSION['manager_id'] = 7;
    ManagerHttp::csrf(true);
    ManagerHttp::respond(['ok'=>true]);
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
(new ReflectionProperty(ConversationDb::class, 'pdo'))->setValue(null, $pdo);
$pdo->exec("CREATE TABLE projects(id INTEGER PRIMARY KEY,project_key TEXT,display_name TEXT,is_active INTEGER);
    INSERT INTO projects VALUES(1,'anytour','anytour',1);
    CREATE TABLE manager_projects(manager_id INTEGER,project_id INTEGER);
    INSERT INTO manager_projects VALUES(7,1);
    CREATE TABLE manager_regional_access(manager_id INTEGER,project_id INTEGER,regional_scope_required INTEGER);
    CREATE TABLE managers(id INTEGER PRIMARY KEY,login TEXT,display_name TEXT,role TEXT,email TEXT,is_active INTEGER,is_working INTEGER);
    INSERT INTO managers VALUES(7,'test','Test','admin',NULL,1,1);
    CREATE TABLE customers(id INTEGER PRIMARY KEY,display_name TEXT);
    INSERT INTO customers VALUES(8,'Example');
    CREATE TABLE manager_customer_names(customer_id INTEGER PRIMARY KEY,working_name TEXT);
    CREATE TABLE customer_channels(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,channel TEXT,external_user_id TEXT);
    CREATE TABLE conversations(id INTEGER PRIMARY KEY,customer_id INTEGER,project_key TEXT,source_id INTEGER,channel TEXT,
        status TEXT,manager_id INTEGER,started_at TEXT,last_message_at TEXT,closed_at TEXT,is_test INTEGER,customer_channel_id INTEGER);
    INSERT INTO conversations VALUES(9,8,'anytour',NULL,'telegram','manager',7,datetime('now'),datetime('now'),NULL,0,NULL);
    CREATE TABLE lead_tasks(conversation_id INTEGER,status TEXT,due_at_utc TEXT);
    CREATE TABLE messages(id INTEGER PRIMARY KEY,conversation_id INTEGER,direction TEXT,sender_type TEXT,text TEXT,
        created_at TEXT,channel TEXT,metadata_json TEXT);
    INSERT INTO messages VALUES(10,9,'inbound','customer','Есть багаж?','2026-01-01 12:00:00','telegram','{}');");
if (isset($_SERVER['HTTP_X_TEST_CATALOG'])) {
    $case=$_SERVER['HTTP_X_TEST_CATALOG'];
    $pdo->exec("ALTER TABLE conversations ADD COLUMN external_chat_id TEXT;
        ALTER TABLE customer_channels ADD COLUMN external_chat_id TEXT;
        UPDATE conversations SET customer_channel_id=13,channel='max',external_chat_id='-600';
        UPDATE messages SET channel='max';
        INSERT INTO customer_channels VALUES(13,8,'anytour','max','600','-600');
        CREATE TABLE max2_catalog_entries(id INTEGER PRIMARY KEY,conversation_id INTEGER,customer_channel_id INTEGER,
            external_user_id TEXT,offer_id TEXT,created_at TEXT);
        INSERT INTO max2_catalog_entries VALUES(20,9,13,'600','max_228','2026-12-20 04:20:00'),
            (21,9,13,'600','max_516','2026-12-20 04:22:00');
        CREATE TABLE conversation_events(id INTEGER PRIMARY KEY,conversation_id INTEGER,event_type TEXT,actor_type TEXT,payload_json TEXT);
        INSERT INTO conversation_events VALUES(32,9,'post_entry','system','{\"post_url\":\"PRIVATE\"}');");
    $receipt=$pdo->prepare("INSERT INTO conversation_events VALUES(?,9,'max2_catalog_entry','system',?)");
    foreach ([[31,'max_228','20'],[33,'max_516','21']] as [$event,$offer,$entry]) {
        $receipt->execute([$event,json_encode(ConversationRecordClock::stamp(['offer_id'=>$offer,'catalog_entry_id'=>$entry]))]);
    }
    $change=[
        'other_channel'=>"UPDATE max2_catalog_entries SET customer_channel_id=99",
        'other_actor'=>"UPDATE max2_catalog_entries SET external_user_id='601'",
        'other_customer'=>"UPDATE customer_channels SET customer_id=7",
        'other_project'=>"UPDATE customer_channels SET project_key='other'",
        'other_chat'=>"UPDATE conversations SET external_chat_id='-601'",
        'channel_chat'=>"UPDATE customer_channels SET external_chat_id='-601'",
        'other_event'=>"UPDATE conversation_events SET conversation_id=8",
        'other_conversation'=>"UPDATE max2_catalog_entries SET conversation_id=8",
        'customer'=>"UPDATE conversation_events SET actor_type='customer'",
        'wrong_pair'=>"UPDATE max2_catalog_entries SET offer_id=CASE WHEN id=20 THEN 'max_516' ELSE 'max_228' END",
        'duplicate'=>"INSERT INTO conversation_events SELECT id+10,conversation_id,event_type,actor_type,payload_json FROM conversation_events",
        'corrupt'=>"UPDATE conversation_events SET payload_json='{'",
        'old'=>"DROP TABLE max2_catalog_entries",
    ];
    if (isset($change[$case])) $pdo->exec($change[$case]);
}
if (isset($_SERVER['HTTP_X_TEST_MEDIA'])) {
    putenv('MAX_SEARCH_INCOMING_MEDIA_DIR='.__DIR__.'/archive');
    $channel=$_SERVER['HTTP_X_TEST_MEDIA']==='max'?'max':'telegram';
    $item=$channel==='max'
        ? ['type'=>'image','provider'=>'max','local_media'=>['id'=>str_repeat('a',32),'type'=>'image']]
        : ['type'=>'file','provider'=>'telegram','telegram_file_id'=>'synthetic','size'=>$_SERVER['HTTP_X_TEST_MEDIA']==='oversize'?25000000:128];
    if ($channel==='telegram') define('TELEGRAM_BOT_TOKEN','synthetic');
    $pdo->exec('ALTER TABLE conversations ADD COLUMN external_chat_id TEXT');
    $pdo->prepare('UPDATE conversations SET channel=? WHERE id=9')->execute([$channel]);
    $pdo->prepare('UPDATE messages SET channel=?,metadata_json=? WHERE id=10')
        ->execute([$channel,json_encode(['attachments'=>[$item]],JSON_THROW_ON_ERROR)]);
}
if (isset($_SERVER['HTTP_X_TEST_REVOKED'])) $pdo->exec('DELETE FROM manager_projects');
$pdo->exec('PRAGMA query_only=ON');
require __DIR__.'/manager/manager3-read.php';
`;

test('Manager3 admits, lists and reads with no second workspace, delivery queue or draft provider installed', async t=>{
  const top=await mkdtemp(join(tmpdir(),'m3-only-')), dir=join(top,'app');
  t.after(()=>rm(top,{recursive:true,force:true}));
  const copy=path=>copyFile(new URL('../'+path,import.meta.url),join(dir,path));
  for (const folder of ['services','integrations','manager/lib']) await mkdir(join(dir,folder),{recursive:true});
  await writeFile(join(dir,'project.php'),"<?php return ['id'=>'anytour'];");
  await copy('manager/lib/ManagerHttp.php');
  await copy('manager/manager3-read.php');
  await writeFile(join(dir,'config.php'),'<?php');
  await copy('integrations/MaxCustomerAvatarAdapter.php');
  const services=`
    AuditLogService CallbackGeneration ChildAgeValueContract ConversationDb
    ConversationEntryRegionService ConversationRecordClock CountryValueContract
    DateValueContract DepartureCityValueContract Manager3PreviewAccess Manager3ReadAccess
    Manager3ReadPortV1 Manager3ReadApp Manager3ReadServer Manager3ReadHttp Manager3ReadV1 Manager3WorkspaceAssets ManagerAuthService ManagerAvailabilityService
    ManagerCallbackPresentationService ManagerConversationAccessPolicy
    ManagerCustomerAvatarService ManagerRequestContext ManagerSupervisorAccessService
    MaxTlsConfig ProjectAccessService ProjectConfig ProjectConfiguration
    RegionalRoutingScopeService RegionalTerritoryCatalog RoutingAccessService
    SourceHotelIntentService TourSearchHandoffService TrafficAttributionService
    YandexRegionCatalog
  `.trim().split(/\s+/);
  for (const name of services) await copy('services/'+name+'.php');
  const base=await fixture(t,{dir,script:isolated});
  const checkBundled=response=>{
    assert.equal(response.headers.get('x-manager3-server'),'bundled');
    assert.equal(response.headers.get('x-manager3-contract'),'1');
    assert.equal(response.headers.get('cache-control'),'no-store');
    assert.equal(response.headers.get('set-cookie'),null);
  };
  for (const [method,status] of [['GET',405],['POST',403]]) {
    const denied=await fetch(base+'/manager/manager3-read.php',{method});
    assert.equal(denied.status,status);
    checkBundled(denied);
    assert.deepEqual(await denied.json(),{ok:false,error:'unavailable'});
  }
  const login=await fetch(base+'/manager/test-login',{method:'POST'});
  assert.equal(login.status,200);
  const cookie=login.headers.get('set-cookie').split(';')[0];
  const headers={Cookie:cookie,'Content-Type':'application/json','X-Manager3-Read':'1','Sec-Fetch-Site':'same-origin'};
  let reply;
  const read=async (fields,status=200,extra={})=>{
    const response=await fetch(base+'/manager/manager3-read.php',{method:'POST',
      headers:{...headers,...extra},body:JSON.stringify(fields)});
    assert.equal(response.status,status);
    checkBundled(response);
    reply=response.headers;
    return response.json();
  };
  const {actorId,csrf,binding}=await read({action:'session'});
  assert.equal(actorId,7);
  headers['X-Manager3-Binding']=binding;
  for (const name of ['Manager3InboxSnapshot','Manager3InboxPriority','Manager3SolSeries','Manager3TurnSignals','SolAssessment']) {
    await copy('services/'+name+'.php');
  }
  const list=await read({action:'inbox',csrf});
  assert.deepEqual(list.conversations.map(row=>[row.id,row.last_preview_text]),[[9,'Есть багаж?']]);
  await copy('services/Manager3ConversationSnapshot.php');
  const request={action:'conversation',conversation_id:9,csrf};
  const detail=await read(request);
  assert.equal(detail.messages[0].text,'Есть багаж?');
  assert.equal(detail.ghost_audit,null);
  const digest=reply.get('x-manager3-transcript'), prior={'X-Manager3-Transcript':digest};
  assert.match(digest,/^[0-9a-f]{64}$/);
  assert.equal((await read(request,200,prior)).same_transcript,true);
  assert.equal(reply.get('x-manager3-profile'),'conditional');

  // The actual read port and ACL run against a read-only synthetic MAX conversation.
  await copy('services/Max2HotelCatalog.php');
  const catalog={'X-Test-Catalog':'valid'};
  const max=await read(request,200,catalog);
  assert.deepEqual(max.catalog_entries,[
    {conversation_id:9,tvid:'228',name:'Carina Beach Resort',created_at:'2026-12-20T04:20:00Z'},
    {conversation_id:9,tvid:'516',name:'Uni Sharm Aqua Park',created_at:'2026-12-20T04:22:00Z'}
  ]);
  assert.deepEqual(max.messages,detail.messages);
  assert.doesNotMatch(JSON.stringify(max),/PRIVATE|_recorded_clock|catalog_entry_id|external_user_id|post_url|anytour_id|country|click_digest|entry_key/);
  const known={'X-Manager3-Transcript':reply.get('x-manager3-transcript')};
  assert.equal((await read(request,200,{...catalog,...known})).same_transcript,true);
  for (const kind of ['other_channel','other_actor','other_customer','other_project','other_chat','channel_chat',
      'other_event','other_conversation','customer','wrong_pair','duplicate','corrupt','old']) {
    const safe=await read(request,200,{...known,'X-Test-Catalog':kind});
    assert.equal(safe.catalog_entries,undefined,kind);
    assert.deepEqual(safe.messages,detail.messages,kind);
  }
  await read(request,403,{...catalog,'X-Test-Revoked':'1'});

  // One admitted session survives an independent response change and return.
  const registry=join(top,'max-search-bot-private-logs','manager3-ui-releases');
  await mkdir(registry,{recursive:true});
  await writeFile(join(registry,'operation.lock'),'');
  await mkdir(join(dir,'manager3/assets'),{recursive:true});
  const hash=data=>createHash('sha256').update(data).digest('hex');
  const core={}, assets={};
  for(const path of ['manager3/workspace.php','manager3/assets/manager3.js',
    ...['reader','session','transport','inbox','start'].map(k=>'manager3/manager3-'+k+'.mjs'),
    'services/Manager3WorkspaceAssets.php','services/Manager3PreviewAccess.php',
    'manager3/assets/release.php','manager3/assets/manager3.css','manager3/manager3-inbox.css']){
    if(path.startsWith('manager3/')) await copy(path);
    core[path]=hash(await readFile(join(dir,path)));
  }
  for(const file of ['manager3.css','reader.css','manager3.js','reader.js']) assets[file]=hash(file);
  const pointer=join(registry,'current');
  for(const transcript of ['full','unknown']){
    const wire=JSON.stringify({schema:'anytour.manager3-ui.v4',base:'a'.repeat(40),core,assets,
      read:{schema:'anytour.manager3-read.v1',transcript}});
    const pack=join(registry,hash(wire)+'-'+hash('a'.repeat(40)));
    await mkdir(pack);
    await writeFile(join(pack,'manifest.json'),wire);
    for(const file of Object.keys(assets)) await writeFile(join(pack,file),file);
    await symlink(pack,pointer);
    if(transcript==='full'){
      assert.deepEqual(await read(request,200,prior),detail);
      assert.equal(reply.get('x-manager3-profile'),'full');
      assert.equal(reply.get('x-manager3-transcript'),digest);
      await read(request,403,{...prior,'X-Test-Revoked':'1'});
    }else{
      assert.deepEqual(await read(request,503,prior),{ok:false,error:'unavailable'});
    }
    await unlink(pointer);
    assert.equal((await read(request,200,prior)).same_transcript,true);
    assert.equal(reply.get('x-manager3-profile'),'conditional');
  }
  for (const path of [
    'integrations/MaxCredentialProvider.php',
    'integrations/MaxInboundMediaDownloadAdapter.php',
    'services/DiagnosticLogger.php',
    'services/ManagerMaxMediaService.php',
    'services/ManagerMediaConversation.php',
    'services/ManagerTelegramMediaService.php',
    'services/MaxInboundMediaArchiveService.php',
    'services/ProjectClientCredentialStore.php',
    'services/ProjectClientRegistry.php',
    'services/ProjectMaxConnection.php',
  ]) await copy(path);
  const png=Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a/2kAAAAASUVORK5CYII=','base64');
  await mkdir(join(dir,'archive'));
  await writeFile(join(dir,'archive','a'.repeat(32)+'.bin'),png);
  const pdf=Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n');
  await writeFile(join(dir,'archive','trip.pdf'),pdf);
  for (const channel of ['max','telegram','oversize']) {
    const source={'X-Test-Media':channel};
    const message=(await read(request,200,source)).messages[0];
    const {index,revision}=message.attachments[0];
    const fields={...request,action:'attachment',message_id:message.id,attachment:index,revision};
    const stale=(revision[0]==='0'?'1':'0')+revision.slice(1);
    await read({...fields,revision:stale},404,source);
    await read(fields,403,{...source,'X-Test-Revoked':'1'});
    if (channel==='oversize') {
      await read(fields,413,source);
      continue;
    }
    const download=await fetch(base+'/manager/manager3-read.php',{method:'POST',
      headers:{...headers,...source},body:JSON.stringify(fields)});
    assert.equal(download.status,200);
    checkBundled(download);
    assert.equal(download.headers.get('content-disposition'),'attachment');
    assert.equal(download.headers.get('content-type'),channel==='max'?'image/png':'application/pdf');
    assert.deepEqual(Buffer.from(await download.arrayBuffer()),channel==='max'?png:pdf);
  }
  for (const fields of [request,{action:'inbox',csrf}]) {
    assert.deepEqual(await read(fields,403,{'X-Test-Revoked':'1'}),{ok:false,error:'unavailable'});
  }
});

test('Manager3 HTTP v1 runs with only the versioned port, projection and HTTP files', async t=>{
  const dir=await mkdtemp(join(tmpdir(),'m3-port-'));
  t.after(()=>rm(dir,{recursive:true,force:true}));
  for (const name of ['Manager3ReadHttp','Manager3ReadPortV1','Manager3ReadV1']) {
    await copyFile(fileURLToPath(new URL('../services/'+name+'.php',import.meta.url)),join(dir,name+'.php'));
  }
  const base=await fixture(t,{dir,script:String.raw`<?php
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') exit;
require __DIR__.'/Manager3ReadHttp.php';
$_SERVER['SCRIPT_NAME']=$_SERVER['REQUEST_URI'];
class TestHost implements Manager3ReadHostV1, Manager3ReadPortV1 {
    private string $stage='new';
    public function connect(): Manager3ReadPortV1 {
        if ($this->stage!=='new') throw new LogicException();
        $this->stage='connected';
        return $this;
    }
    public function transcriptProfile(): string {
        if ($this->stage!=='connected') throw new LogicException();
        $this->stage='profile';
        return $_SERVER['HTTP_X_TEST_PROFILE'] ?? 'conditional';
    }
    public function respond(array $body, int $status): never {
        header('X-Test-Stage: '.$this->stage);
        http_response_code($status);
        echo json_encode($body);
        exit;
    }
    public function session(): array {
        return ['ok'=>true,'actorId'=>7,'csrf'=>'synthetic','binding'=>str_repeat('a',64)];
    }
    private function admit(string $csrf,string $binding,string $expected): void {
        if ($this->stage!==$expected) throw new LogicException();
        $this->stage='read';
        if ($csrf!=='synthetic' || $binding!==str_repeat('a',64) || isset($_SERVER['HTTP_X_TEST_REVOKED']))
            throw new Manager3ReadDenied('private',403);
    }
    public function inbox(string $csrf,string $binding): array {
        $this->admit($csrf,$binding,'connected');
        return ['ok'=>true,'viewer_id'=>7,'has_more'=>false,'conversations'=>[],'private'=>1];
    }
    public function conversation(string $csrf,string $binding,int $id): array {
        $this->admit($csrf,$binding,'profile');
        return ['ok'=>true,'viewer_id'=>7,'conversation'=>['id'=>$id,'project_key'=>'anytour',
          'channel'=>'max','display_name'=>'Synthetic'],'current_source_id'=>null,'ghost_audit'=>null,
          'history'=>['mode'=>'tail','has_more'=>false],'messages'=>[]];
    }
    public function attachment(string $csrf,string $binding,int $id,int $message,int $index,string $revision): array {
        $this->admit($csrf,$binding,'connected');
        if ([$id,$message,$index,$revision]!==[9,17,0,str_repeat('b',64)]) throw new LogicException();
        $stream=fopen('php://memory','w+');
        fwrite($stream,'test');
        rewind($stream);
        return ['mime'=>'application/octet-stream','stream'=>$stream,'size'=>4];
    }
}
final class TestSalesHost extends TestHost {
    public function ideas(string $csrf,string $binding,int $page=1): array {
        $base=$this->inbox($csrf,$binding);
        $base['conversations'][]=['id'=>9,'project_key'=>'anytour','channel'=>'max','display_name'=>'Synthetic',
            'last_preview_text'=>'','priority_reason'=>'recent','next_action'=>'review','fresh_question'=>true,
            'latest_message_id'=>17,'idea'=>['action'=>'check_booking','reason'=>'review','ghost'=>false,'sales_check'=>'decision']];
        return $base;
    }
}
Manager3ReadHttp::serve(isset($_SERVER['HTTP_X_TEST_SALES']) ? new TestSalesHost() : new TestHost());
`});
  const request=async (body,status,stage,extra={})=>{
    const response=await fetch(base+'/manager/manager3-read.php',{method:'POST',
      headers:{'Content-Type':'application/json','X-Manager3-Read':'1','Sec-Fetch-Site':'same-origin',
        ...(body.action==='session'?{}:{'X-Manager3-Binding':'a'.repeat(64)}),...extra},body:JSON.stringify(body)});
    assert.equal(response.status,status);
    assert.equal(response.headers.get('x-test-stage'),stage);
    assert.equal(response.headers.get('cache-control'),'no-store');
    assert.equal(response.headers.get('set-cookie'),null);
    if(status!==200) assert.deepEqual(await response.json(),{ok:false,error:'unavailable'});
    return response;
  };
  await request({action:'session',actor:7},400,'new');
  const response=await request({action:'session'},200,'connected');
  assert.equal(response.headers.get('X-Manager3-Ideas'),null);
  assert.equal(response.headers.get('X-Manager3-Perspective'),null);
  assert.equal(response.headers.get('X-Manager3-Perspective-Reason'),null);
  const session=await response.json();
  assert.equal(session.actorId,7);
  await request({action:'ideas',csrf:session.csrf},400,'connected');
  await request({action:'ideas',csrf:session.csrf,view_manager_id:1},400,'connected');
  await request({action:'perspectives',csrf:session.csrf},400,'connected');
  await request({action:'perspective_reason',view_manager_id:1,conversation_id:101,csrf:session.csrf},400,'connected');
  for (const optIn of [null,'0','1']) {
    const headers={'X-Test-Sales':'1',...(optIn?{'X-Manager3-Sales-Checks':optIn}:{})};
    const result=await request({action:'ideas',csrf:session.csrf},200,'read',headers);
    const [item]=(await result.json()).conversations;
    assert.deepEqual(item.idea,{action:'check_booking',reason:'review',ghost:false,...(optIn==='1'?{sales_check:'decision'}:{})});
    assert.equal(item.fresh_question,undefined);
    assert.equal(item.latest_message_id,undefined);
  }
  const inbox={action:'inbox',csrf:session.csrf};
  assert.deepEqual(await (await request(inbox,200,'read')).json(),{ok:true,viewer_id:7,has_more:false,conversations:[]});
  const conversation={...inbox,action:'conversation',conversation_id:9};
  const first=await request(conversation,200,'read');
  const prior={'X-Manager3-Transcript':first.headers.get('x-manager3-transcript')};
  assert.equal((await (await request(conversation,200,'read',prior)).json()).same_transcript,true);
  const full=await request(conversation,200,'read',{...prior,'X-Test-Profile':'full'});
  assert.deepEqual(await full.json(),await first.json());
  await request(conversation,503,'profile',{'X-Test-Profile':'unknown'});
  const file={...conversation,action:'attachment',message_id:17,attachment:0,revision:'b'.repeat(64)};
  const stream=await request(file,200,null);
  assert.equal(stream.headers.get('content-disposition'),'attachment');
  assert.equal(await stream.text(),'test');
  for(const body of [inbox,conversation,file]) await request(body,403,'read',{'X-Test-Revoked':'1'});
});
