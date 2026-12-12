import {test} from 'node:test';
import assert from 'node:assert/strict';
import {spawn} from 'node:child_process';
import {once} from 'node:events';
import {mkdtemp,writeFile,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';
import {createManager3Transport} from '../manager3/manager3-transport.mjs';
import {createManager3Reader} from '../manager3/manager3-reader.mjs';

// Create the router only in a private disposable directory. Never load the app config.
const router = String.raw`<?php
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') exit;
define('MANAGER_PREPARED_FIXTURE_ONLY', true);
require getenv('TEST_ROOT').'/tests/run_manager_prepared_reply_regression.php';
require getenv('TEST_ROOT').'/services/Manager3ReadHttp.php';
$path=parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH);
$_SERVER['SCRIPT_NAME']=$path;
if ($path==='/manager/test-login') {
    ManagerHttp::startJson();
    session_regenerate_id(true);
    $_SESSION['manager_id']=(int)ManagerHttp::body()['id'];
    ManagerHttp::respond(['actorId'=>ManagerHttp::managerId(),'csrf'=>ManagerHttp::csrf(true),
        'binding'=>Manager3ReadHttp::binding()]);
}
$pdo=preparedReplyFixture();
$pdo->mutate("ALTER TABLE conversation_sources ADD COLUMN project_id INTEGER;
    ALTER TABLE conversation_sources ADD COLUMN channel VARCHAR(32);
    INSERT INTO manager_projects VALUES(3,1)");
$job=ManagerAutomaticDraftService::request(101,2);
ManagerAutomaticDraftService::run($job,true,static fn()=>['next_action'=>'clarify','draft'=>'Когда хотите вылететь?']);
$writes=$pdo->cacheWrites;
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
                    'moved'=>"UPDATE conversations SET project_key='other' WHERE id=101",
                    'service_event'=>"INSERT INTO messages VALUES(3,101,'inbound','customer','Клик','2026-10-19 10:02:00','telegram','{\"type\":\"callback\"}','synthetic','event')",
                    'prior_edit'=>"UPDATE messages SET text='Изменено' WHERE id=1",
                    'edit'=>"UPDATE messages SET text='Обновление' WHERE id=2",
                    default=>'DELETE FROM manager_projects WHERE manager_id=2'
                });
            }
            return $raw;
        }
    },true);
}
Manager3ReadHttp::serve(ManagerHttp::startJson(...));
`;

export async function fixture(t) {
  const dir=await mkdtemp(join(tmpdir(),'m3-http-'));
  const path=join(dir,'router.php');
  await writeFile(path,router);
  const php=spawn('php',['-d','session.save_path='+dir,'-d','session.cache_limiter=public',
    '-d','session.use_strict_mode=1','-d','display_errors=0','-S','127.0.0.1:0',path],
    {cwd:dir,env:{...process.env,TEST_ROOT:fileURLToPath(new URL('..',import.meta.url))}});
  let logs='';
  t.after(async()=>{
    if (php.exitCode===null && !php.signalCode) {
      const ended=once(php,'exit');
      php.kill();
      await ended;
    }
    await rm(dir,{recursive:true,force:true});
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
  const options={currentSession:()=>session,fetchImpl:send};
  const transport=createManager3Transport(options);
  let view;
  const reader=createManager3Reader({...options,...transport,present:v=>view=v});
  assert.equal(await reader.list('all'),true);
  assert.equal(view.rows.length,1);
  assert.equal(await reader.open(view.rows[0]),true);
  assert.equal(view.ghost.text,'Когда хотите вылететь?');
  reader.clear();
  await expectDenied(403,{csrf:'wrong'});
  await expectDenied(403,{}, {'Sec-Fetch-Site':'cross-site'});
  await expectDenied(403,{}, {'X-Manager3-Read':'0'});
  await expectDenied(415,{}, {'Content-Type':'text/plain'});
  await expectDenied(405,{}, {}, {method:'GET',body:undefined});
  await expectDenied(404,{}, {}, {},'?id=101');
  await expectDenied(400,{action:'take'});
  await expectDenied(400,{viewer_id:2});
  await expectDenied(400,{action:'conversation',conversation_id:'101'});
  await expectDenied(400,{action:'conversation',conversation_id:101,open_unread:true});
  await expectDenied(400,{csrf:'x'.repeat(2100)});
  const detail={action:'conversation',conversation_id:101};
  const probe={...detail,check_ghost:true};
  for(const value of [false,1,'true',null])await expectDenied(400,{...detail,check_ghost:value});
  await expectDenied(400,{...probe,open_unread:true});
  await expectDenied(400,{action:'inbox',check_ghost:true});
  await expectDenied(403,{...probe,conversation_id:102});
  const check=async race=>{
    const r=await send(path,{method:'POST',headers:{'Content-Type':'application/json',
      'X-Manager3-Read':'1','X-Manager3-Binding':session.binding,...(race?{'X-Test-Race':race}:{})},
      body:JSON.stringify({...probe,csrf:session.csrf})});
    assert.equal(r.status,200);
    return r.json();
  };
  assert.equal((await check()).ghost_audit.draft,'Когда хотите вылететь?');
  assert.deepEqual(await check('edit'),{ok:true,viewer_id:2,conversation_id:101,ghost_audit:null});
  for(const race of ['service_event','prior_edit']){
    assert.deepEqual(await check(race),{ok:true,viewer_id:2,conversation_id:101,ghost_audit:null});
  }
  await expectDenied(403,probe,{'X-Test-Race':'revoke'});
  await expectDenied(403,probe,{'X-Test-Race':'moved','X-Test-During-Session':'1'});
  await expectDenied(401,probe,{'X-Test-Race':'logout'});
  await expectDenied(403,{...detail,conversation_id:102});
  await expectDenied(401,detail,{'X-Test-Race':'logout'});
  await expectDenied(403,detail,{'X-Test-Race':'revoke'});
  await expectDenied(403,detail,{'X-Test-Race':'moved'});
  await expectDenied(403,{}, {'X-Test-Race':'moved'});
  const edited=await send(path,{method:'POST',headers:{'Content-Type':'application/json',
    'X-Manager3-Read':'1','X-Manager3-Binding':session.binding,'X-Test-Race':'edit'},
    body:JSON.stringify({...detail,csrf:session.csrf})});
  assert.equal(edited.status,200);
  assert.equal((await edited.json()).ghost_audit,null);
  for (const id of [2,3]) {
    const newer=await login(id);
    assert.equal(newer.csrf, session.csrf);
    assert.notEqual(newer.binding,session.binding);
    await expectDenied(403);
    await expectDenied(403,detail);
    session=newer;
    assert.equal(await reader.list('all'),true);
  }
  session=await login(1);
  await expectDenied(403);
  await expectDenied(403,detail);
});

test('session admission discloses only the existing credentials to an active same-origin admin', async t=>{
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
    assert.equal(r.headers.get('cache-control'),'no-store');
    assert.equal(r.headers.get('set-cookie'),null);
    assert.equal(r.headers.get('vary'),'Cookie');
    const data=await r.json();
    if(status!==200)assert.deepEqual(Object.keys(data).sort(),['error','ok']);
    return data;
  }
  const session=await login(2);
  assert.deepEqual(await check(200),{ok:true,...session});
  await check(403,{'Sec-Fetch-Site':'same-site'});
  await check(403,{'Sec-Fetch-Site':''});
  await check(403,{'X-Manager3-Read':''});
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
  await login(1);
  await check(403);
});
