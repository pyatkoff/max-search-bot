'use strict';
// #2110 UI, #2111 loader + APP declarations, synthetic data and session on loopback only.
const {test,expect}=require('@playwright/test');
const {execFileSync}=require('node:child_process');
const crypto=require('node:crypto');
const root=require('node:path').resolve(__dirname,'../..');
const hashes={
  "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
  "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
  "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
  "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
};


function corePage(folder,origin) {
  return JSON.parse(execFileSync('php',['-r',`
    require 'services/Manager3WorkspaceAssets.php';
    require 'manager3/workspace.php';
    $urls=[]; $assets=[];
    foreach(['manager3.css','manager3.js','reader.css','reader.js'] as $name){
      $urls[]=$url=Manager3WorkspaceAssets::href(getcwd(),$name,null);
      parse_str(parse_url($url,PHP_URL_QUERY),$q);
      $assets[$name]=[$url,Manager3WorkspaceAssets::asset(getcwd(),$q['release'],$q['asset'],$q['sha']??'')];
    }
    ob_start();
    manager3Render(...array_map(fn($url)=>$argv[1].$url,$urls));
    echo json_encode(['html'=>ob_get_clean(),'assets'=>$assets],JSON_THROW_ON_ERROR);
  `,origin],{cwd:root+'/'+folder,encoding:'utf8'}));
}

const {cp,mkdtemp,mkdir,copyFile,writeFile,readFile,rm,symlink,chmod,realpath}=require('node:fs/promises');
const {join}=require('node:path');
const {tmpdir}=require('node:os');
const {spawn}=require('node:child_process');
const {once}=require('node:events');
const router=String.raw`<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli-server' || $_SERVER['REMOTE_ADDR']!=='127.0.0.1' ||
    $_SERVER['REQUEST_URI']!=='/manager/manager3-read.php') exit;
$_SERVER['SCRIPT_NAME']=$_SERVER['REQUEST_URI'];
$state=json_decode(file_get_contents(__DIR__.'/state.json'),true,16,JSON_THROW_ON_ERROR);
// The failed read takes the actual #2111 entry point with a blank fixture config.
if ($state['version']==='offline') {
    ob_start(static function(string $body): string {
        file_put_contents(__DIR__.'/denial.json',$body);
        return $body;
    });
    require __DIR__.'/offline/app/manager/manager3-read.php';
    exit;
}
// Use the original APP declarations before selecting the HTTP code.
require_once getenv('CANDIDATE').'/services/Manager3ReadApp.php';
$app=__DIR__.'/'.$state['version'].'/app';
require_once $app.'/services/Manager3ReadServer.php';
$selected=Manager3ReadServer::load();
header('X-Manager3-Server: '.$selected);
$path=$selected==='bundled' ? $app.'/services' :
    dirname($app).'/max-search-bot-private-logs/manager3-server/releases/'.$selected;
foreach (['Manager3ReadHttp','Manager3ReadV1'] as $name) {
    if ((new ReflectionClass($name))->getFileName()!==$path.'/'.$name.'.php') exit;
}
if ((new ReflectionClass('Manager3ReadPortV1'))->getFileName()!==getenv('CANDIDATE').'/services/Manager3ReadPortV1.php') exit;
final class FixtureResponse {
    public static function respond(array $body,int $status=200): never {
        global $state;
        header('X-Fixture-Version: '.$state['version']);
        http_response_code($status);
        $json=json_encode($body, JSON_THROW_ON_ERROR);
        // Chromium can discard a rejected fetch body before the test reads it via CDP.
        if ($status>=400) file_put_contents(__DIR__.'/denial.json',$json);
        echo $json;
        exit;
    }
}
final class FixturePort implements Manager3ReadPortV1 {
    public function __construct(Closure $start,string $cookie) {
        if ($cookie!=='synthetic') throw new Manager3ReadDenied('private',401);
    }
    public function session():array {
        return ['ok'=>true,'actorId'=>2,'csrf'=>str_repeat('a',48),'binding'=>str_repeat('b',64)];
    }
    private function check(string $csrf,string $binding):void {
        if ($csrf!==str_repeat('a',48) || $binding!==str_repeat('b',64) || $GLOBALS['state']['revoke'])
            throw new Manager3ReadDenied('private',403);
    }
    public function inbox(string $csrf,string $binding):array {
        $this->check($csrf,$binding);
        return ['ok'=>true,'viewer_id'=>2,'has_more'=>false,'conversations'=>$GLOBALS['state']['rows']];
    }
    public function conversation(string $csrf,string $binding,int $id):array {
        $this->check($csrf,$binding);
        if ($id!==$GLOBALS['state']['data']['conversation']['id']) throw new LogicException();
        return $GLOBALS['state']['data'];
    }
    public function attachment(string $csrf,string $binding,int $id,int $message,int $index,string $revision):array {
        throw new LogicException();
    }
}
Manager3ReadHttp::serve(new class implements Manager3ReadHostV1 {
    public function connect():Manager3ReadPortV1 {
        return new FixturePort(static fn()=>null,$_COOKIE['anytour_manager_panel']??'');
    }
    public function transcriptProfile():string {return $GLOBALS['state']['profile'];}
    public function respond(array $body,int $status):never {FixtureResponse::respond($body,$status);}
});
`;

async function withServer(fault,run){
  const dir=await realpath(await mkdtemp(join(tmpdir(),'m3-ui-http-')));
  let server,logs='';
  try {
    // Two static snapshots. No real registry, deployment tool or release operation.
    const src=join(root,'candidate');
    const base='823f3eae6e8f6da4bd26ff3015a6d19819d5ce8a';
    const sha=b=>crypto.createHash('sha256').update(b).digest('hex');
    const core={},assets={};
    const names=['manager/manager3-read.php','services/Manager3ReadServer.php',
      'services/Manager3ReadPortV1.php','services/Manager3ReadApp.php',
      'services/Manager3ReadHttp.php','services/Manager3ReadV1.php'];
    for(const name of names)core[name]=sha(await readFile(join(src,name)));
    for(const name of ['Manager3ReadHttp.php','Manager3ReadV1.php'])assets[name]=core['services/'+name];
    const wire=JSON.stringify({schema:'anytour.manager3-server.v1',base,core,assets});
    const version=sha(wire)+'-'+sha(base);
    for(const v of ['bundled','separate']){
      const app=join(dir,v,'app');
      for(const path of ['services','manager'])await mkdir(join(app,path),{recursive:true});
      for(const name of [...names,'services/Manager3WorkspaceAssets.php'])
        await copyFile(join(src,name),join(app,name));
    }
    const logsRoot=join(dir,'separate','max-search-bot-private-logs');
    const ui=join(logsRoot,'manager3-ui-releases'),releases=join(logsRoot,'manager3-server','releases');
    const pack=join(releases,version);
    await mkdir(ui,{recursive:true});
    await writeFile(join(ui,'operation.lock'),'');
    await mkdir(pack,{recursive:true});
    for(const name of Object.keys(assets))await copyFile(join(src,'services',name),join(pack,name));
    await writeFile(join(pack,'manifest.json'),wire);
    for(const name of ['manifest.json',...Object.keys(assets)])await chmod(join(pack,name),0o400);
    await symlink(pack,join(releases,'current'));
    const offline=join(dir,'offline'),app=join(offline,'app');
    await mkdir(join(app,'manager'),{recursive:true});
    await cp(join(src,'manager/lib'),join(app,'manager/lib'),{recursive:true});
    await cp(join(src,'services'),join(app,'services'),{recursive:true});
    await copyFile(join(src,'manager/manager3-read.php'),join(app,'manager/manager3-read.php'));
    await writeFile(join(app,'config.php'),'<?php // Synthetic only. No DB, login, providers.');
    const privateDir=join(offline,'max-search-bot-private-logs');
    const registry=join(privateDir,'manager3-server/releases');
    await mkdir(registry,{recursive:true});
    if(fault==='incomplete'){
      const locks=join(privateDir,'manager3-ui-releases');
      await mkdir(locks);
      await writeFile(join(locks,'operation.lock'),'');
      const incomplete=join(registry,version);
      await mkdir(incomplete);
      await writeFile(join(incomplete,'manifest.json'),wire,{mode:0o400});
      // This separate fixture was never populated with the two required files.
      await symlink(incomplete,join(registry,'current'));
    }
    await writeFile(join(dir,'router.php'),router);
    server=spawn('php',['-d','allow_url_fopen=0','-d','display_errors=0','-S','127.0.0.1:0','router.php'],
      {cwd:dir,env:{PATH:process.env.PATH,CANDIDATE:src}});
    const origin=await new Promise((resolve,reject)=>{
      server.once('error',reject);
      server.once('exit',()=>reject(new Error('loopback stopped')));
      server.stderr.on('data',b=>{
        logs+=b;
        const m=logs.match(/http:\/\/127\.0\.0\.1:\d+/);
        if(m)resolve(m[0]);
      });
    });
    await run(origin,state=>writeFile(join(dir,'state.json'),JSON.stringify(state)),
      async()=>JSON.parse(await readFile(join(dir,'denial.json'),'utf8')),version);
    expect(logs).not.toMatch(/PHP (Fatal|Warning|Parse)/);
  } finally {
    if(server?.pid && server.exitCode===null && !server.signalCode){
      const stopped=once(server,'exit');server.kill();await stopped;
    }
    await rm(dir,{force:true,recursive:true});
  }
}

for (const width of [390,1160]) for(const profile of ['conditional','full']){
  const fault=profile==='conditional'?'missing-lock':'incomplete';
  test('Open editor during #2111 loader rejection '+width+' '+fault,async({page,context})=>{
    test.setTimeout(32000);
    page.setDefaultTimeout(6500);
    await withServer(fault,async(origin,setState,denial,serverVersion)=>{
      const {assets,html}=corePage('active',origin);
      const files=new Map(),errors=[];
      for(const [name,hash] of Object.entries(hashes)){
        const [href,body]=assets[name];
        expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(hash);
        files.set(new URL(href,origin).href,{body,contentType:name.endsWith('.js')?'application/javascript':'text/css'});
      }
      const url=origin+'/manager/manager3-read.php';
      await context.addCookies([{url:origin,name:'anytour_manager_panel',value:'synthetic',httpOnly:true}]);
      const seen=[];
      page.on('pageerror',e=>errors.push(e.message));
      page.on('response',r=>{
        if(r.url()===url)seen.push(r);
      });
      let release;
      const edited=new Promise(resolve=>{release=resolve});
      await page.route('**/*',async route=>{
        const req=route.request();
        if(req.url()===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
        if(files.has(req.url()))return route.fulfill(files.get(req.url()));
        if(req.url()===url && req.method()==='POST' &&
          ['session','inbox','conversation'].includes(req.postDataJSON().action)){
          if(req.headers()['x-manager3-transcript'])await edited;
          return route.continue();
        }
        errors.push(new URL(req.url()).pathname);
        return route.abort();
      });
      const rows=[7,8].map(id=>({id,channel:'telegram',project_key:'anytour',display_name:'Мария',
        last_preview_text:id===7?'Когда вылет?':'Где отель?',priority_reason:'recent',next_action:'review'}));
      const stamp=new Date(Date.now()-5000).toISOString().replace(/\.\d{3}Z$/,'Z');
      const message=(id,text,cid=7)=>({id,conversation_id:cid,sender_type:'customer',created_at:stamp,text});
      const one=message(41,'Когда вылет?'),two=message(42,'Какой багаж?'),other=message(51,'Где отель?',8);
      function state(version,messages,draft=null){
        const {id,conversation_id}=messages.at(-1),row=rows.find(r=>r.id===conversation_id);
        return {version,profile,rows,revoke:false,data:{ok:true,viewer_id:2,conversation:row,
          messages,current_source_id:draft?id:null,history:{mode:'latest',has_more:false},
          ghost_audit:draft?{viewer_id:2,conversation_id,state:'ready',draft,
            last_tourist_message_id:id,latest_message_id:id,
            expires_at:new Date(Date.now()+90000).toISOString().slice(0,19).replace('T',' ')}:null}};
      }
      async function check(n,version,status=200){
        await expect.poll(()=>seen.length).toBeGreaterThan(n);
        const response=seen[n],headers=await response.allHeaders();
        expect(response.status()).toBe(status);
        expect(headers['cache-control']).toBe('no-store');
        expect(headers['set-cookie']).toBeUndefined();
        expect(headers['x-fixture-version']).toBe(version);
        expect(headers['x-manager3-server']).toBe(version==='bundled'?'bundled':serverVersion);
        if(status===200)expect(headers['x-manager3-read']).toBe('1');
        if(response.request().postDataJSON().action==='conversation' && status===200)expect(headers['x-manager3-profile']).toBe(profile);
        return headers['x-manager3-transcript'];
      }
      const field=page.locator('.m3in-compose textarea'),ghost=page.locator('#m3in-ghost-text');
      const open=page.locator('.m3in-write'),refresh=page.locator('.m3in-recheck');
      const search=page.locator('.m3in-search');
      const choose=async()=>{
        await search.fill('Мария');
        await page.locator('.m3in-show-matches').click();
        await page.locator('.m3in-row').filter({hasText:'Telegram · №7'}).click();
      };
      await setState(state('separate',[one]));
      await page.setViewportSize({width,height:800});
      await page.goto(origin+'/manager3/');
      await check(0,'separate');
      await check(1,'separate');
      await choose();
      const digest=await check(2,'separate');
      expect(digest).toMatch(/^[a-f0-9]{64}$/);
      const normal=await seen[2].allHeaders();
      console.log('Normal headers',normal['content-type'],normal['cache-control'],'vary',normal.vary,'nosniff',normal['x-content-type-options']);
      await open.click();
      const trip=page.locator('.m3in-compose').getByLabel('Поездка',{exact:true});
      await trip.selectOption('new');
      await expect(trip).toHaveValue('1');
      await field.fill('Моя личная правка про багаж');
      await field.evaluate(e=>e.setSelectionRange(4,10,'backward'));
      await setState({version:'offline'});
      release();
      await expect.poll(()=>seen.length).toBe(4);
      const response=seen[3],headers=await response.allHeaders();
      console.log('Loader rejection',width,fault,response.status(),headers['content-type'],headers['cache-control'],'vary',headers.vary,'nosniff',headers['x-content-type-options']);
      expect(response.status()).toBe(503);
      expect(response.request().headers()['x-manager3-transcript']).toBe(digest);
      expect(headers['cache-control']).toBe('no-store');
      expect(headers['x-manager3-server']).toBeUndefined();
      expect(headers['set-cookie']).toBeUndefined();
      expect(await denial()).toEqual({ok:false,error:'unavailable'});
      const reopen=page.getByText('Открыть кабинет заново',{exact:true});
      await expect(reopen).toBeVisible();
      await expect(page.locator('dialog,.m3in-row,.m3in-bubble,.m3in-ghost,.m3in-compose')).toHaveCount(0);
      await expect(search).toHaveValue('');
      await expect(page.locator('body')).not.toContainText('Моя личная правка');
      // Opening the workspace again must not restore private state across a lost session.
      await setState(state('bundled',[one,two],'Проверю норму багажа.'));
      await reopen.click();
      await check(4,'bundled');
      await check(5,'bundled');
      await expect(search).toHaveValue('');
      await choose();
      await check(6,'bundled');
      expect(seen[6].request().headers()['x-manager3-transcript']).toBeUndefined();
      await expect(ghost).toHaveText('Проверю норму багажа.');
      await open.click();
      await expect(field).toHaveValue('');
      await expect(trip).toHaveValue('0');
      await expect(trip.locator('option[value="1"]')).toHaveCount(0);
      expect(seen.map(r=>r.request().postDataJSON().conversation_id??0)).toEqual([0,0,7,7,0,0,7]);
      expect(errors).toEqual([]);
    });
  });
}
