'use strict';
// Isolated #2087 and #2100 browser fixture. All requests are intercepted.
const {test:base,expect}=require('@playwright/test');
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

function corePage(folder) {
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

async function openCoreInbox(page,folder,waitForGhost,{size=50,draft='Какие даты?',messageAge=5000,denyFollowUp=false,question,nextQuestion,inbox,release,shellWait,attachments,prepared=false}={}) {
  const origin='https://manager.invalid';
  const {html,assets}=corePage(folder);
  const files=new Map();
  for(const file of ['manager3.css','manager3.js','reader.css','reader.js']){
    const [href,body]=assets[file];
    expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(hashes[file]);
    const url=new URL(href,origin);
    const versioned=release && Object.hasOwn(release.hashes,file);
    expect(url.searchParams.get('release')).toBe(versioned?release.version:'bundled');
    expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(
      versioned?release.hashes[file]:url.searchParams.get('sha'));
    files.set(file,{url:url.href,body,contentType:file.endsWith('.js')?'application/javascript':'text/css'});
  }
  const calls=[],conversation={id:7,channel:'telegram',project_key:'anytour',display_name:'Гость'};
  const messages=Array.from({length:size},(_,i)=>({id:i+1,conversation_id:7,sender_type:'customer',
    text:'Сообщение '+i,created_at:new Date(Date.now()-messageAge).toISOString().replace(/\.\d{3}Z$/,'Z')}));
  if (question) messages.at(-1).text=question;
  if (attachments) messages.at(-1).attachments=attachments;
  const errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',async route=>{
    const req=route.request();
    if(req.url()===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
    for(const [name,{url,body,contentType}] of files)if(req.url()===url){
      if(shellWait && name==='manager3.js') await shellWait;
      return route.fulfill({body,contentType});
    }
    // WebKit routes object URLs through interception too. Keep the network
    // allowlist closed while letting the browser decode its own local files.
    if(attachments && req.url().startsWith('blob:'+origin+'/'))return route.continue();
    if(req.url()!==origin+'/manager/manager3-read.php')return route.abort();
    const {action,conversation_id}=req.postDataJSON();
    calls.push([action,conversation_id]);
    if (action==='attachment' && attachments) {
      const {message_id,attachment,revision}=req.postDataJSON();
      expect([conversation_id,message_id,revision]).toEqual([7,size,attachments[attachment].revision]);
      // 100 ms of playable PCM, without a provider, microphone or codec service.
      const wav=Buffer.alloc(844,128);
      wav.write('RIFF');wav.writeUInt32LE(836,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);
      wav.writeUInt16LE(1,20);wav.writeUInt16LE(1,22);wav.writeUInt32LE(8000,24);wav.writeUInt32LE(8000,28);
      wav.writeUInt16LE(1,32);wav.writeUInt16LE(8,34);wav.write('data',36);wav.writeUInt32LE(800,40);
      const payload=attachment===0?Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAGUlEQVR4AQEOAPH/AAx4SBKqmwAOfFAojIIa+gQ00971XwAAAABJRU5ErkJggg==','base64'):attachment===1?wav:Buffer.from('fixture');
      return route.fulfill({body:payload,contentType:['image/png','audio/wav','video/mp4','application/pdf'][attachment],
        headers:{'Cache-Control':'no-store','Content-Length':String(payload.length),'X-Content-Type-Options':'nosniff'}});
    }
    const ready=action==='conversation' && (prepared || calls.length===4);
    if(ready && denyFollowUp) return route.fulfill({status:403,headers:{'Cache-Control':'no-store'},json:{ok:false}});
    if(ready && waitForGhost)await waitForGhost;
    if(ready && nextQuestion) messages.at(-1).text=nextQuestion;
    expect(['session','inbox','conversation']).toContain(action);
    const json=action==='session'?{ok:true,actorId:2,csrf:'a'.repeat(48),binding:'b'.repeat(64)}
      :action==='inbox'?{ok:true,viewer_id:2,...(inbox??{conversations:[conversation]})}
      :{ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},messages,
        current_source_id:ready?size:null,ghost_audit:ready?{state:'ready',draft,viewer_id:2,
          conversation_id:7,latest_message_id:size,last_tourist_message_id:size,
          expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}:null};
    await route.fulfill({headers:{'Cache-Control':'no-store'},json});
  });
  await page.setViewportSize({width:1080,height:680});
  await page.goto(origin+'/manager3/');
  await expect(page.locator('.m3in-row')).toHaveCount(inbox?.conversations.filter(row=>row.next_action!=='review').length??1);
  return {calls,errors,size};
}

for (const folder of ['active','proposed']) for (const width of [390,1160]) {
  base(folder+' Manager3 opens the visible photo once and loads other files only on demand at '+width,async({page})=>{
    const attachments=['image','audio','video','file'].map((type,index)=>({type,index,revision:String(index).repeat(64)}));
    const {calls,errors}=await openCoreInbox(page,folder,null,{attachments,size:2,messageAge:180000});
    await page.setViewportSize({width,height:800});
    await page.locator('.m3in-row').click();
    const bubble=page.locator('.m3in-bubble').last(),dialog=page.locator('.m3in-viewer');
    const preview=bubble.locator('.m3in-thumb img');
    const decoded=image=>image.complete && image.naturalWidth===2 && image.naturalHeight===2;
    await expect.poll(()=>calls.filter(([action])=>action==='attachment').length).toBe(1);
    await expect(preview).toBeVisible();
    await expect.poll(()=>preview.evaluate(decoded)).toBe(true);
    const source=await preview.getAttribute('src');
    expect(source).toMatch(/^blob:https:\/\/manager\.invalid\//);
    await bubble.locator('.m3in-thumb').click();
    await expect(dialog.locator('img')).toBeVisible();
    await expect(dialog.locator('img')).toHaveAttribute('src',source);
    await expect.poll(()=>dialog.locator('img').evaluate(decoded)).toBe(true);
    await dialog.locator('img').click();
    await expect(dialog.locator('img')).toHaveClass(/m3in-zoom/);
    await dialog.locator('button').click();
    await expect(dialog).toHaveCount(0);
    const reads=()=>calls.filter(([action])=>action==='attachment').length;
    expect(reads()).toBe(1);
    for(const [index,ext] of [[1,'wav'],[2,'mp4'],[3,'pdf']]) {
      await bubble.locator('.m3in-file').nth(index).click();
      await expect(dialog.locator('a')).toHaveAttribute('download','attachment-2-'+(index+1)+'.'+ext);
      if(index===1){
        const audio=dialog.locator('audio[controls]');
        await expect(audio).toBeVisible();
        await expect.poll(()=>audio.evaluate(node=>Number.isFinite(node.duration) && node.duration>0)).toBe(true);
      }
      // The intentionally invalid mp4 produces a later layout change.
      if(index===2){
        await expect(dialog.locator('.m3in-content')).toHaveText('Просмотр недоступен. Можно скачать файл.');
        await expect(dialog.locator('video')).toHaveCount(0);
        await expect(dialog.locator('a')).toBeVisible();
      }
      await dialog.locator('button').click();
      await expect(dialog).toHaveCount(0);
      expect(reads()).toBe(index+1);
    }
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(page.locator('.m3in-files,.m3in-viewer')).toHaveCount(0);
    expect(errors).toEqual([]);
  });
}
