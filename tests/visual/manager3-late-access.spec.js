'use strict';
// #2115 restored the bundled UI. Verify both that UI and a retained tab on loopback only.
const {test,expect}=require('@playwright/test');
const {execFileSync}=require('node:child_process');
const crypto=require('node:crypto');
const root=require('node:path').resolve(__dirname,'../..');
const packages={
  "active": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  }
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

const {mkdtemp,mkdir,copyFile,writeFile,readFile,rm,symlink,chmod,realpath}=require('node:fs/promises');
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
// #2108 requires the adapter before HTTP and does not send the server header.
if ($state['version']==='installed') {
    $path=getenv('INSTALLED').'/services';
    require_once $path.'/Manager3ReadApp.php';
    require_once $path.'/Manager3ReadHttp.php';
    $port=$path;
} else {
    $port=getenv('CANDIDATE').'/services';
    require_once getenv('CANDIDATE').'/services/Manager3ReadApp.php';
    $app=__DIR__.'/'.$state['version'].'/app';
    require_once $app.'/services/Manager3ReadServer.php';
    $selected=Manager3ReadServer::load();
    header('X-Manager3-Server: '.$selected);
    $path=$selected==='bundled' ? $app.'/services' :
        dirname($app).'/max-search-bot-private-logs/manager3-server/releases/'.$selected;
}
foreach (['Manager3ReadHttp','Manager3ReadV1'] as $name) {
    if ((new ReflectionClass($name))->getFileName()!==$path.'/'.$name.'.php') exit;
}
if ((new ReflectionClass('Manager3ReadPortV1'))->getFileName()!==$port.'/Manager3ReadPortV1.php') exit;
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

async function withServer(run){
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
    await writeFile(join(dir,'router.php'),router);
    server=spawn('php',['-d','allow_url_fopen=0','-d','display_errors=0','-S','127.0.0.1:0','router.php'],
      {cwd:dir,env:{PATH:process.env.PATH,CANDIDATE:src,INSTALLED:root}});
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

for (const width of [390,1160]) for(const profile of ['conditional','full'])
for(const [ui,hashes] of Object.entries(packages)){
  test('Late success after access loss across PHP change '+ui+' '+width+' '+profile,async({page,context})=>{
    test.setTimeout(32000);
    page.setDefaultTimeout(6500);
    await withServer(async(origin,setState,denial,serverVersion)=>{
      const {assets,html}=corePage(ui==='active'?'active':'.',origin);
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
        expect(headers['x-manager3-server']).toBe(version==='installed'?undefined:
          version==='bundled'?'bundled':serverVersion);
        expect(headers['content-type']).toMatch(/^application\/json/i);
        expect(headers['x-content-type-options']).toBe('nosniff');
        expect(headers.vary).toMatch(/\bCookie\b/i);
        if(status===200)expect(headers['x-manager3-read']).toBe('1');
        if(response.request().postDataJSON().action==='conversation' && status===200)expect(headers['x-manager3-profile']).toBe(profile);
        return headers['x-manager3-transcript'];
      }
      const field=page.locator('.m3in-compose textarea'),ghost=page.locator('#m3in-ghost-text');
      const open=page.locator('.m3in-write'),refresh=page.locator('.m3in-recheck');
      const start=profile==='conditional'?'installed':'separate';
      const next=start==='installed'?'separate':'installed';
      const search=page.locator('.m3in-search'), row=id=>page.locator('.m3in-row').filter({hasText:'Telegram · №'+id});
      const identity=page.locator('.m3in-compose .m3in-identity strong');
      async function back(){
        await page.keyboard.press('Escape');
        await expect(field).toBeHidden();
        if(width<700)await page.locator('.m3in-switch').click();
        await expect(search).toHaveValue('Мария');
      }
      await setState(state(start,[one]));
      await page.setViewportSize({width,height:800});
      const late='Уточню время вылета.';
      // Delay delivery to the real transport only after the browser parsed a valid PHP response.
      await page.addInitScript(hint=>{
        const json=Response.prototype.json;
        window.delayed={held:false,delivered:false};
        Response.prototype.json=async function(...args){
          const body=await json.apply(this,args);
          if(this.status===200 && body?.ghost_audit?.draft===hint){
            await new Promise(resolve=>{
              window.delayed.held=true;
              window.delayed.resume=resolve;
            });
            window.delayed.delivered=true;
          }
          return body;
        };
      },late);
      await page.goto(origin+'/manager3/');
      await check(0,start);
      await check(1,start);
      await search.fill('Мария');
      if(ui==='active')await page.locator('.m3in-show-matches').click();
      else await page.locator('button[data-view="dialogues"]').click();
      await expect(search).toHaveValue('Мария');
      await row(7).click();
      const digest=await check(2,start);
      expect(digest).toMatch(/^[a-f0-9]{64}$/);
      const trip=page.locator('.m3in-compose').getByLabel('Поездка',{exact:true});
      const selection=()=>field.evaluate(e=>[e.value,e.selectionStart,e.selectionEnd,e.selectionDirection]);
      await open.click();
      await expect(identity).toHaveText('Мария · Telegram · №7');
      await field.fill('Первая поездка в мае.');
      await trip.selectOption('new');
      await expect(trip).toHaveValue('1');
      const mine='🌴 Июнь\nПроверю вылет для семьи.';
      const pos=mine.indexOf('вылет');
      await field.fill(mine);
      await field.evaluate((e,i)=>e.setSelectionRange(i,i+5,'backward'),pos);
      await setState(state(start,[one],late));
      release();
      expect(await check(3,start)).toBe(digest);
      expect(seen[3].request().headers()['x-manager3-transcript']).toBe(digest);
      await page.waitForFunction(()=>window.delayed.held,null,{timeout:8500});
      expect((await seen[3].json()).same_transcript===true).toBe(profile==='conditional');
      expect(await selection()).toEqual([mine,pos,pos+5,'backward']);
      await back();
      await setState({...state(next,[other]),revoke:true});
      await row(8).click();
      await check(4,next,403);
      expect(seen[4].request().headers()['x-manager3-transcript']).toBeUndefined();
      expect(await denial()).toEqual({ok:false,error:'unavailable'});
      const reopen=page.getByText('Открыть кабинет заново',{exact:true});
      async function cleared(){
        await expect(reopen).toBeVisible();
        await expect(search).toHaveValue('');
        await expect(search).toBeDisabled();
        await expect(page.locator('dialog,.m3in-row,.m3in-bubble,.m3in-ghost,.m3in-compose')).toHaveCount(0);
        for(const privateText of [late,one.text,mine,'Мария'])await expect(page.locator('body')).not.toContainText(privateText);
      }
      await cleared();
      expect(await page.evaluate(async()=>{
        if(window.delayed.delivered)throw new Error('not delayed');
        window.delayed.resume();
        await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve())));
        return window.delayed.delivered;
      })).toBe(true);
      await cleared();
      expect(seen).toHaveLength(5);
      const fresh='Уточню вес багажа.';
      await setState(state(next,[one,two],fresh));
      await reopen.click();
      await check(5,next);
      await check(6,next);
      await expect(search).toHaveValue('');
      await search.fill('Мария');
      if(ui==='active')await page.locator('.m3in-show-matches').click();
      else await page.locator('button[data-view="dialogues"]').click();
      await row(7).click();
      expect(await check(7,next)).not.toBe(digest);
      expect(seen[7].request().headers()['x-manager3-transcript']).toBeUndefined();
      await expect(ghost).toHaveText(fresh);
      await expect(page.locator('.m3in-history')).toContainText(two.text);
      await open.click();
      await expect(identity).toHaveText('Мария · Telegram · №7');
      await expect(field).toHaveValue('');
      await expect(trip).toHaveValue('0');
      await page.locator('.m3in-compose').getByText('Вставить Ghost',{exact:true}).click();
      await expect(field).toHaveValue(fresh);
      expect(seen.map(r=>r.request().postDataJSON().conversation_id??0)).toEqual([0,0,7,7,8,0,0,7]);
      expect(errors).toEqual([]);
    });
  });
}
