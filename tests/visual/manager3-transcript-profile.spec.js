'use strict';
// Standalone synthetic check on the #2075 rebuild of #2067. No service calls.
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
const origin='https://manager.invalid';

function corePage() {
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
  `,origin],{cwd:root,encoding:'utf8'}));
}

for(const width of [390,1160]) for(const profiles of [
  ['conditional','full','conditional'],['full','conditional','full']
]) {
  test('Manager3 keeps the selected trip and edit through '+profiles.join('/')+' at '+width,async({page})=>{
    const {html,assets}=corePage();
    const files=new Map();
    for(const [name,hash] of Object.entries(hashes)){
      const [href,body]=assets[name];
      expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(hash);
      files.set(new URL(href,origin).href,{body,contentType:name.endsWith('.js')?'application/javascript':'text/css'});
    }
    const errors=[],requests=[],receipts=[];
    page.on('pageerror',error=>errors.push(error.message));
    const conversation={id:7,channel:'telegram',project_key:'anytour',display_name:'Гость'};
    const message={id:31,conversation_id:7,sender_type:'customer',text:'Есть поездки в мае?',
      created_at:new Date(Date.now()-5000).toISOString().replace(/\.\d{3}Z$/,'Z')};
    const digest='e'.repeat(64),draft='На какие даты смотрим?';
    let resume;
    const editing=new Promise(resolve=>{resume=resolve});
    await page.route('**/*',async route=>{
      const req=route.request(),url=req.url();
      if(url===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
      if(files.has(url))return route.fulfill(files.get(url));
      if(url!==origin+'/manager/manager3-read.php'||req.method()!=='POST')return route.abort();
      const {action,conversation_id}=req.postDataJSON();
      requests.push([action,conversation_id]);
      const headers={'Cache-Control':'no-store'};
      if(action==='session')return route.fulfill({headers,json:{ok:true,actorId:2,csrf:'a'.repeat(48),binding:'b'.repeat(64)}});
      if(action==='inbox')return route.fulfill({headers,json:{ok:true,viewer_id:2,conversations:[conversation]}});
      if(action!=='conversation'||conversation_id!==7||receipts.length>=3)return route.abort();
      const index=receipts.length;
      const prior=req.headers()['x-manager3-transcript'];
      receipts.push(prior);
      if(index===1)await editing;
      const ready=index===2;
      const json={ok:true,viewer_id:2,current_source_id:ready?31:null,
        ghost_audit:ready?{state:'ready',draft,viewer_id:2,conversation_id:7,latest_message_id:31,
          last_tourist_message_id:31,expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}:null};
      if(profiles[index]==='conditional'&&prior===digest)json.same_transcript=true;
      else Object.assign(json,{conversation,messages:[message],history:{mode:'latest',has_more:false}});
      headers['X-Manager3-Transcript']=digest;
      return route.fulfill({headers,json});
    });
    await page.setViewportSize({width,height:800});
    await page.goto(origin+'/manager3/');
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const editor=page.getByRole('dialog'),field=editor.locator('textarea');
    const trip=editor.getByLabel('Поездка',{exact:true});
    const mine='Уточняю перелёт на май.';
    try {
      await field.fill('Правка первой поездки.');
      await trip.selectOption('new');
      await field.fill(mine);
      await field.evaluate(e=>e.setSelectionRange(8,15,'backward'));
    } finally {resume();}
    await expect(page.locator('#m3in-ghost-text')).toHaveText(draft,{timeout:9000});
    await expect(editor.locator('.m3in-identity strong')).toHaveText('Гость · Telegram');
    await expect(trip).toHaveValue('1');
    await expect(field).toBeFocused();
    expect(await field.evaluate(e=>[e.value,e.selectionStart,e.selectionEnd,e.selectionDirection]))
      .toEqual([mine,8,15,'backward']);
    await trip.selectOption('0');
    await expect(field).toHaveValue('Правка первой поездки.');
    await trip.selectOption('1');
    await expect(field).toHaveValue(mine);
    expect(receipts).toEqual([undefined,digest,digest]);
    expect(requests).toEqual([['session',undefined],['inbox',undefined],...Array(3).fill(['conversation',7])]);
    expect(errors).toEqual([]);
  });
}
