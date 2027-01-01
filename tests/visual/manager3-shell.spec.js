'use strict';
const {test:base,expect}=require('@playwright/test');
const http=require('node:http');
const {execFileSync}=require('node:child_process');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const root=path.resolve(__dirname,'../..');
// The UI-only PR cannot change this suite. Keep the original expectations
// for the exact reader shipped with #2047, including after a rollback.
// Any changed reader must enforce the stricter review before preview.
const originalReader=crypto.createHash('sha256')
  .update(fs.readFileSync(path.join(root,'manager3/manager3-inbox.mjs'))).digest('hex')===
  '76189f29361f12a3aad4b8342e51edc4e0dca42dfc89c0e49405599b1128e485';
// A2 has manual Ghost comparison. B2 also locates differences.
// Both must validate copied hotel names and numbered totals on return.
// Keep all existing APP and v3 rollback checks on both interfaces.
const inboxDigest=ext=>crypto.createHash('sha256')
  .update(fs.readFileSync(path.join(root,'manager3/manager3-inbox.'+ext))).digest('hex');
const manualComparison=inboxDigest('mjs')==='11698e2e8c7730bf75e16ae8a8ae71972e49d0a290c284eb914d5e4d34b5ea2c'
  && inboxDigest('css')==='9ee0b73052f7cbf0e58dcb819c990b3650ddbb2e0d7d25beea6d2abad5a1d39e';
const entry='/manager3/';
const protectedPath='/manager/manager3-preview.php';
// The actual M3.1 template and pinned bundled assets, synthetic preview only.
// Separate loopback PHP regression proves admission and cookie scope.
const shell=execFileSync('php',['-r',"require 'services/Manager3WorkspaceAssets.php'; require 'manager3/workspace.php'; manager3Render(Manager3WorkspaceAssets::href(getcwd(),'manager3.css',null),Manager3WorkspaceAssets::href(getcwd(),'manager3.js',null));"],{cwd:root,encoding:'utf8'});
const assets=new Map(['manager3.css','manager3.js'].map(file=>{
  const body=fs.readFileSync(path.join(root,'manager3/assets',file));
  return [file,{body,sha:crypto.createHash('sha256').update(body).digest('hex')}];
}));
// Serve the synthetic template over real loopback HTTP. Playwright cannot
// fulfill an intercepted request with a redirect in every engine. The PHP
// regression independently proves the actual server admission and cookie scope.
function assetFor(url){
  if(url.pathname!=='/manager3/assets/release.php'||[...url.searchParams.keys()].length!==3)return null;
  const file=url.searchParams.get('asset'),asset=assets.get(file);
  return asset&&url.searchParams.get('release')==='bundled'&&url.searchParams.get('sha')===asset.sha?{file,asset}:null;
}
function allowedPath(url){
  return (!url.search&&[entry,protectedPath,'/favicon.ico'].includes(url.pathname))||!!assetFor(url);
}
const test=base.extend({
  m3Server:async({},use)=>{
    const unexpected=[],navigations=[];
    const server=http.createServer((req,res)=>{
      const url=new URL(req.url,'http://127.0.0.1');
      if(req.method==='GET'&&allowedPath(url)){
        if(url.pathname===entry){
          navigations.push(entry);
          res.writeHead(302,{Location:protectedPath,'Cache-Control':'no-store'});return res.end();
        }
        if(url.pathname===protectedPath){
          navigations.push(protectedPath);
          res.writeHead(200,{'Content-Type':'text/html; charset=utf-8','Cache-Control':'no-store'});return res.end(shell);
        }
        if(url.pathname==='/favicon.ico'){res.writeHead(204);return res.end();}
        const {file,asset}=assetFor(url);
        res.writeHead(200,{'Content-Type':file.endsWith('.css')?'text/css; charset=utf-8':'application/javascript; charset=utf-8','Cache-Control':'no-store'});
        return res.end(asset.body);
      }
      unexpected.push(req.method+' '+url.pathname+url.search);
      res.writeHead(404,{'Cache-Control':'no-store'});res.end();
    });
    await new Promise((resolve,reject)=>{server.once('error',reject);server.listen(0,'127.0.0.1',resolve);});
    const origin='http://127.0.0.1:'+server.address().port;
    try{await use({origin,unexpected,navigations});}
    finally{await new Promise(resolve=>{server.close(resolve);server.closeAllConnections();});}
  }
});
async function canonicalNavigation(page,response,origin){
  expect(response).not.toBeNull();
  expect(response.status()).toBe(200);
  expect(response.url()).toBe(origin+protectedPath);
  const from=response.request().redirectedFrom();
  expect(from).not.toBeNull();
  expect(from.url()).toBe(origin+entry);
  const redirect=await from.response();
  expect(redirect).not.toBeNull();
  expect(redirect.status()).toBe(302);
  expect(redirect.headers().location).toBe(protectedPath);
  // Shipped JS replaces only the address-bar URL after protected admission.
  await expect(page).toHaveURL(origin+entry);
  await expect(page.locator('body')).toHaveClass('manager3');
}
async function setup(page,server){
  const unexpected=[],errors=[];
  const allowed=request=>{
    const url=new URL(request.url());
    return request.method()==='GET'&&url.origin===server.origin&&allowedPath(url);
  };
  page.on('pageerror',error=>errors.push(String(error)));
  page.on('request',request=>{if(!allowed(request))unexpected.push(request.method()+' '+request.url());});
  await page.route('**/*',route=>allowed(route.request())?route.continue():route.abort());
  await canonicalNavigation(page,await page.goto(server.origin+entry),server.origin);
  return {unexpected,errors};
}
async function bounded(page){
  const bounds=await page.evaluate(()=>{
    const header=document.querySelector('.m3-header').getBoundingClientRect();
    const nav=document.querySelector('.m3-nav').getBoundingClientRect();
    const app=document.querySelector('.m3-app').getBoundingClientRect();
    return {width:innerWidth,height:innerHeight,scrollWidth:document.documentElement.scrollWidth,
      navLeft:nav.left,navRight:nav.right,headerBottom:header.bottom,appBottom:app.bottom};
  });
  expect(bounds.scrollWidth).toBeLessThanOrEqual(bounds.width+1);
  expect(bounds.navLeft).toBeGreaterThanOrEqual(0);
  expect(bounds.navRight).toBeLessThanOrEqual(bounds.width+1);
  expect(bounds.headerBottom).toBeLessThan(bounds.height);
  expect(bounds.appBottom).toBeLessThanOrEqual(bounds.height+1);
}
for(const [width,height] of [[390,844],[390,420],[390,520],[430,932],[768,900],[1440,900]]){
  for(const colorScheme of ['light','dark']){
    test('Manager3 closed visual foundation '+width+'x'+height+' '+colorScheme,async({page,m3Server},testInfo)=>{
      await page.setViewportSize({width,height});await page.emulateMedia({colorScheme});
      const {unexpected,errors}=await setup(page,m3Server);
      await expect(page.locator('html')).toHaveAttribute('data-theme','system');
      await expect(page.locator('body')).toHaveCSS('background-color',colorScheme==='dark'?'rgb(33, 33, 33)':'rgb(255, 255, 255)');
      await expect(page.getByRole('heading',{name:'Диалоги',exact:true})).toBeVisible();
      await bounded(page);
      await testInfo.attach('manager3-list-'+width+'x'+height+'-'+colorScheme,{body:await page.screenshot(),contentType:'image/png'});
      const thread=page.locator('[data-demo-thread="1"]');
      const chatName=page.locator('#m3-chat-name');
      await thread.focus();
      await page.keyboard.press('Enter');
      await expect(chatName).toHaveText('Александр');
      await expect(page.locator('.m3-chat')).toBeVisible();
      if(width<=740){
        await expect(page.locator('.m3-list')).toBeHidden();
        await expect(chatName).toBeFocused();
      }else await expect(thread).toBeFocused();
      await expect(page.getByRole('button',{name:'Отправить'})).toHaveCount(0);
      await bounded(page);
      await testInfo.attach('manager3-dialogue-'+width+'x'+height+'-'+colorScheme,{body:await page.screenshot(),contentType:'image/png'});
      await page.getByRole('button',{name:'Идеи',exact:true}).click();
      await expect(page.getByRole('heading',{name:'Пока нет идей'})).toBeVisible();
      await expect(page.locator('.m3-dialogues')).toBeHidden();
      await bounded(page);
      await testInfo.attach('manager3-ideas-'+width+'x'+height+'-'+colorScheme,{body:await page.screenshot(),contentType:'image/png'});
      await page.getByRole('button',{name:'Диалоги',exact:true}).click();
      await expect(page.locator('#m3-chat-name')).toHaveText('Александр');
      if(width<=740){
        await page.getByRole('button',{name:'Вернуться к диалогам'}).click();
        await expect(page.locator('.m3-list')).toBeVisible();
        await expect(thread).toBeFocused();
      }
      await page.locator('.m3-menu summary').click();
      const other=colorScheme==='dark'?'Светлая':'Тёмная';
      await page.getByRole('radio',{name:other,exact:true}).check();
      await expect(page.locator('body')).toHaveCSS('background-color',colorScheme==='dark'?'rgb(255, 255, 255)':'rgb(33, 33, 33)');
      await page.keyboard.press('Escape');
      await expect(page.locator('.m3-menu')).not.toHaveAttribute('open','');
      await canonicalNavigation(page,await page.reload(),m3Server.origin);
      expect(m3Server.navigations).toEqual([entry,protectedPath,entry,protectedPath]);
      await expect(page.locator('body')).toHaveCSS('background-color',colorScheme==='dark'?'rgb(255, 255, 255)':'rgb(33, 33, 33)');
      expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
    });
  }
}

// Synthetic read-only workspace. No public route, API, session data or remote assets.
async function openInbox(page,width) {
  await page.setViewportSize({width,height:700});
  const origin='http://127.0.0.1:4173';
  const doc=`<!doctype html><meta charset="utf-8">
    <link rel="stylesheet" href="/manager3/manager3-inbox.css">
    <style>body{margin:0}main{height:100dvh}</style><main></main>
    <script type="module">
    import {mountManager3Inbox} from '/manager3/manager3-inbox.mjs';
    const entries=Array.from({length:26},(_,i)=>({id:i+1,project_key:'anytour',channel:'max',
      display_name:'Гость '+(i+1),last_preview_text:'Тур '+(i+1),priority_reason:i?'recent':'task_due'}));
    window.rows=entries;window.inboxReads=0;
    window.sessionEvents=new EventTarget();
    window.reads=[];
    mountManager3Inbox(document.querySelector('main'),{
      currentSession:()=>({actorId:2,generation:1,admitted:true}),sessionEvents,
      readInbox:()=>{
        window.inboxReads++;
        const result={ok:true,viewer_id:2,conversations:rows,has_more:true};
        if(window.waitForList)return new Promise(done=>window.finishList=()=>done(result));
        return result;
      },
      async readConversation({conversation_id:id}) {
        reads.push(id);
        if(window.waitForRead)await new Promise(done=>window.releaseRead=done);
        const conversation=entries.find(r=>r.id===id);
        if(window.snapshot)return {ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},...window.snapshot};
        return {ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},current_source_id:5,
          messages:[{id:5,conversation_id:id,sender_type:'customer',text:'<img src=x> Вопрос '+id,created_at:'2026-01-01T23:32:00Z'}],
          ghost_audit:{state:'ready',draft:'Подсказка для '+id,viewer_id:2,conversation_id:id,latest_message_id:5,
            last_tourist_message_id:5,expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
      }
    });
    </script>`;
  await page.route('**/*',route=>{
    const url=route.request().url();
    if(url===origin+'/manager3/') return route.fulfill({contentType:'text/html',body:doc});
    const file=url.slice(origin.length);
    if(url.startsWith(origin+'/manager3/') && /^\/manager3\/manager3-(inbox|reader|session)\.(mjs|css)$/.test(file))
      return route.fulfill({path:root+file,contentType:file.endsWith('.css')?'text/css':'text/javascript'});
    return route.abort();
  });
  await page.goto(origin+'/manager3/');
  await expect(page.locator('.m3in-row')).toHaveCount(26);
}

for (const width of [390,1160]) {
  base('Manager3 smart feed keeps server order without per-row status labels at '+width,async({page})=>{
    await openInbox(page,width);
    await page.evaluate(()=>{
      window.rows=[rows[2],rows[0],rows[1]].map((row,i)=>({
        ...row,priority_reason:['task_due','unassigned','recent'][i]
      }));
    });
    await page.locator('.m3in-refresh').click();
    const list=page.locator('.m3in-row');
    await expect(page.locator('.m3in-filters,[title*="срок задачи"]')).toHaveCount(0,{timeout:700});
    await expect(page.getByText(/Требуют внимания|Наступил срок задачи|Нет ответственного/)).toHaveCount(0);
    await expect(list).toHaveCount(3);
    expect(await list.evaluateAll(items=>items.map(item=>Array.from(item.children,n=>n.textContent))))
      .toEqual([3,1,2].map(id=>['Гость '+id+'MAX','Тур '+id]));
    const search=page.locator('.m3in-search');
    await search.fill('Тур 1');
    await expect(list).toHaveCount(1);
    await search.fill('');
    await expect(list.locator('strong')).toHaveText(['Гость 3','Гость 1','Гость 2']);
    await expect(page.locator('.m3in-reason,.m3in-row[data-due]')).toHaveCount(0);
    expect(await page.evaluate(()=>reads)).toEqual([]);
    await list.first().click();
    await expect(page.locator('.m3in-chat h2')).toHaveText('Гость 3');
    expect(await page.evaluate(()=>reads)).toEqual([3]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 answer draft follows the recipient and keeps manual selection at '+width,async({page})=>{
    await openInbox(page,width);
    const rows=page.locator('.m3in-row'), editor=page.getByRole('dialog'), field=editor.getByRole('textbox');
    async function open(index) {
      await rows.nth(index).click();
      await page.getByRole('button',{name:'Черновик',exact:true}).click({timeout:2200});
      await expect(editor).toContainText('Гость '+(index+1));
      await expect(editor).toContainText('<img src=x> Вопрос '+(index+1));
    }
    async function close() {
      await editor.getByText('К диалогу',{exact:true}).click();
      if(width<700) await page.locator('.m3in-back').click();
    }
    await open(0);
    await expect(field).toHaveValue('');
    const insert=editor.getByText('Вставить Ghost');
    await insert.evaluate(b=>{b.click(); b.click()});
    await expect(field).toHaveValue('Подсказка для 1');
    await field.press('End');
    await field.press('Enter');
    await field.pressSequentially('Beach');
    const reply='Подсказка для 1\nBeach';
    await expect(field).toHaveValue(reply);
    await expect(insert).toBeHidden();
    await editor.getByText('Предпросмотр').click();
    await expect(editor.locator('.m3in-answer')).toHaveText(reply);
    await editor.getByText('К правке').click();
    await field.evaluate(t=>{window.old=t;t.setSelectionRange(2,6)});
    expect(await editor.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    await close();
    await open(1);
    await expect(field).toHaveValue('');
    await field.fill('Другой ответ');
    await page.evaluate(()=>{old.value='Старый ввод'; old.dispatchEvent(new Event('input'))});
    await close();
    await open(0);
    await expect(field).toHaveValue(reply);
    expect(await field.evaluate(t=>[t.selectionStart,t.selectionEnd])).toEqual([2,6]);
    await expect(editor).toContainText('Сверьте');
    await expect(page.locator('img,form')).toHaveCount(0);
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1,2,1],0,0]);
    await page.evaluate(()=>{window.last=document.querySelector('textarea');sessionEvents.dispatchEvent(new Event('change'))});
    await expect(editor).toHaveCount(0);
    expect(await page.evaluate(()=>last.value)).toBe('');
  });
}

async function fillTrip(group,hotel,base,bag='included') {
  for (const [name,value] of Object.entries({hotel,base,depart:'2097-05-11',back:'2097-05-18',outbound:'SU 101',inbound:'SU 102'}))
    await group.locator('[data-trip='+name+']').fill(value);
  await group.locator('select').selectOption(bag);
}

for (const width of [320,1160]) {
  base('Manager3 separate trips keep the same chat, private notes, edits and quotes at '+width,async({page})=>{
    await openInbox(page,width);
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), pick=dialog.getByLabel('Поездка',{exact:true});
    const toggle=dialog.locator('.m3in-trip-toggle'), group=dialog.locator('fieldset'), check=dialog.locator('.m3in-check');
    const preview=dialog.locator('.m3in-answer');
    const open=async index=>{
      await page.locator('.m3in-row').nth(index).click();
      await page.locator('.m3in-write').click();
    };
    const close=async()=>{
      await dialog.getByText('К диалогу',{exact:true}).click();
      if (width<700) await page.locator('.m3in-back').click();
    };
    const rename=async name=>{
      await dialog.getByText('Назвать',{exact:true}).click();
      await dialog.getByLabel('Название поездки').fill(name);
      await dialog.getByText('Готово',{exact:true}).click();
    };
    await open(0);
    await expect(pick).toBeVisible({timeout:1300});
    await rename('Семья');
    const title=dialog.locator('.m3in-trip-name');
    await expect(title).toBeHidden();
    await dialog.getByText('Вставить Ghost').click();
    await field.fill('Подбираю номер с детской кроваткой.');
    await field.evaluate(e=>e.setSelectionRange(2,6));
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('3');
    await fillTrip(group,'Семейный','210000');
    await dialog.locator('.m3in-trip-apply').click();
    await check.click();
    await expect(preview).toContainText('210 000');
    await page.evaluate(()=>window.departed=document.querySelector('textarea'));
    await pick.selectOption('new');
    await expect(preview).toBeEmpty();
    await expect(field).toHaveValue('');
    await expect(dialog).not.toContainText('210');
    await expect(dialog.locator('.m3in-question')).toContainText('Вопрос 1');
    await rename('Родители');
    await expect(title).toHaveText('Поездка 2 · Родители');
    await field.fill('Уточню трансфер.');
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(group,'Тихий','143000');
    await pick.selectOption('0');
    await expect(field).toHaveValue('Подбираю номер с детской кроваткой.');
    await expect(title).toHaveText('Поездка 1 · Семья');
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([2,6]);
    await expect(check).toBeDisabled();
    await toggle.click();
    await expect(group.locator('[data-trip=hotel]')).toHaveValue('Семейный');
    await group.locator('[data-trip=depart]').fill('2097-05-18');
    await group.locator('[data-trip=back]').fill('2097-05-25');
    await pick.selectOption('1');
    await expect(title).toHaveText('Поездка 2 · Родители');
    await expect(field).toHaveValue('Уточню трансфер.');
    await toggle.click();
    await expect(group.locator('[data-trip=depart]')).toHaveValue('2097-05-11');
    await expect(group.locator('[data-trip=base]')).toHaveValue('143000');
    await pick.selectOption('new');
    await expect(pick.locator('option')).toHaveCount(3);
    await expect(field).toHaveValue('');
    expect(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    await close();
    await expect(page.locator('.m3in-row').first()).toHaveClass(/m3in-has-draft/);
    await open(1);
    await expect(title).toBeHidden();
    await expect(pick.locator('option')).toHaveCount(2);
    await expect(dialog).not.toContainText('Родители');
    await close();
    await open(0);
    await expect(pick).toHaveValue('2');
    await expect(title).toHaveText('Поездка 3');
    await pick.selectOption('0');
    await toggle.click();
    await expect(group.locator('[data-trip=back]')).toHaveValue('2097-05-25');
    await expect(title).toBeVisible();
    await title.evaluate(el=>window.tripHeading=el);
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1,2,1],0,0]);
    await page.evaluate(()=>{
      window.tripSelect=document.querySelector('.m3in-journey select');
      sessionEvents.dispatchEvent(new Event('change'));
    });
    expect(await page.evaluate(()=>[departed.value,tripSelect.textContent])).toEqual(['','']);
    expect(await page.evaluate(()=>tripHeading.textContent)).toBe('');
    await expect(page.locator('dialog')).toHaveCount(0);
  });
}

for (const width of [320,1160]) {
  base('Manager3 trip comparison keeps one bag per party, manual edits and separate recipients at '+width,async({page})=>{
    await openInbox(page,width);
    const rows=page.locator('.m3in-row'), dialog=page.getByRole('dialog'), field=dialog.locator('textarea');
    const open=async index=>{
      await rows.nth(index).click();
      await page.locator('.m3in-write').click();
    };
    const close=async()=>{
      await dialog.getByText('К диалогу',{exact:true}).click();
      if (width<700) await page.locator('.m3in-back').click();
    };
    await open(0);
    await field.fill('У первого отеля песчаный пляж.');
    const toggle=dialog.locator('.m3in-trip-toggle'), groups=dialog.locator('fieldset');
    await toggle.click({timeout:1800});
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(groups.first(),'Первый <img>','214 000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(groups.last(),'Второй','209000','extra');
    const apply=dialog.locator('.m3in-trip-apply'), result=dialog.locator('.m3in-trip-result');
    await groups.last().locator('[data-trip=outFee]').fill('3000');
    await expect(apply).toBeDisabled();
    await expect(result).not.toContainText('209');
    await groups.last().locator('[data-trip=inFee]').fill('3 000');
    await expect(result).toContainText('215 000');
    await apply.click();
    const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    await expect(field).toHaveValue('У первого отеля песчаный пляж.');
    await check.click();
    await expect(preview).toContainText('Первый <img>');
    await expect(preview).toContainText('214 000');
    await expect(preview).toContainText('215 000');
    await expect(preview).toContainText('SU 102');
    await expect(preview).toContainText('песчаный пляж');
    await expect(dialog.locator('img')).toHaveCount(0);
    expect(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    await check.click();
    await field.fill('У второго ниже цена. Про пляж уточню.');
    await toggle.click();
    await groups.last().locator('[data-trip=inFee]').fill('4000,50');
    await expect(preview).toBeEmpty();
    await expect(result).toContainText('216 000,50');
    await expect(apply).toBeEnabled();
    await apply.click();
    await expect(dialog.locator('.m3in-trip-receipt')).toContainText('216 000,50');
    await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
    await expect(field).toHaveValue('У второго ниже цена. Про пляж уточню.');
    const kept=dialog.locator('.m3in-kept');
    await dialog.locator('.m3in-omit').click();
    await expect(kept).toHaveText('Про пляж уточню.');
    await dialog.getByRole('checkbox').check();
    await page.evaluate(()=>{window.oldPart=document.querySelector('.m3in-kept')});
    await close();
    await open(1);
    await expect(field).toHaveValue('');
    await expect(kept).toBeEmpty();
    expect(await page.evaluate(()=>oldPart.textContent)).toBe('');
    await close();
    await open(0);
    await expect(field).toHaveValue('У второго ниже цена. Про пляж уточню.');
    await expect(kept).toBeEmpty();
    await expect(check).toBeDisabled();
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1,2,1],0,0]);
    await toggle.click();
    await apply.click();
    await field.fill('Про пляж уточню.');
    await expect(check).toBeDisabled();
    await dialog.getByRole('checkbox').check();
    await check.click();
    await expect(preview).toContainText('216 000,50');
    await expect(preview).not.toContainText('215 000');
    await expect(preview).not.toContainText('ниже цена');
    await close();
    await open(1);
    await expect(field).toHaveValue('');
    await toggle.click();
    await expect(groups).toHaveCount(1);
    await expect(groups.first().locator('[data-trip=hotel]')).toHaveValue('');
    await close();
    await open(0);
    await expect(field).toHaveValue('Про пляж уточню.');
    await expect(preview).toBeEmpty();
    await expect(check).toBeDisabled();
    await toggle.click();
    await expect(groups).toHaveCount(2);
    await expect(groups.last().locator('[data-trip=inFee]')).toHaveValue('4000,50');
    await expect(apply).toBeEnabled();
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1,2,1,2,1],0,0]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 CORE resets only the changed hotel fare and keeps both itineraries at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), groups=dialog.locator('fieldset'), field=dialog.locator('textarea');
    const first=groups.first(), second=groups.last(), input=(name,parent=dialog)=>parent.locator('[data-trip='+name+']');
    const toggle=dialog.locator('.m3in-trip-toggle'), apply=dialog.locator('.m3in-trip-apply');
    await toggle.click();
    await input('people').fill('3');
    await input('ages').fill('7');
    await fillTrip(first,'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Море','209000','extra');
    await input('outFee',second).fill('3000');
    await input('inFee',second).fill('3000');
    await apply.click();
    const old='Вариант 2: отель «Море», цена 215 000 ₽.';
    await field.fill(old);
    await toggle.click();
    await input('hotel',second).fill('Сад');
    await expect(apply).toBeDisabled({timeout:900});
    await expect(dialog.locator('.m3in-trip-result')).not.toContainText('₽');
    for (const key of ['base','bag','outFee','inFee']) await expect(input(key,second)).toHaveValue('');
    await expect(input('outbound',second)).toHaveValue('SU 101');
    await expect(input('back',second)).toHaveValue('2097-05-18');
    await expect(input('base',first)).toHaveValue('214000');
    await expect(input('bag',first)).toHaveValue('included');
    await input('base',second).fill('215000');
    await input('bag',second).selectOption('included');
    await apply.click();
    await expect(field).toHaveValue(old);
    await expect(dialog.getByRole('checkbox')).toBeDisabled();
    await expect(dialog.locator('.m3in-check')).toBeDisabled();
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });

  base('Manager3 CORE catches a manual room without quotes after successive changes at the same price at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), group=dialog.locator('fieldset'), field=dialog.locator('textarea');
    const review=dialog.getByRole('checkbox'), check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const setRoom=async name=>{
      await dialog.locator('.m3in-trip-toggle').click();
      await dialog.locator('[data-trip=people]').fill('2');
      await group.locator('[data-trip=room]').fill(name);
      await fillTrip(group,'Сад','214000');
      await dialog.locator('.m3in-trip-apply').click();
    };
    const note='🏖 Пляж рядом. ', name='Стандарт\u202fплюс', text=note+'Вариант 1:\nномер '+name+', цена 214 000 ₽.';
    await setRoom('Стандарт плюс');
    await field.fill(text);
    const longName='Я'.repeat(120);
    await setRoom(longName);
    await setRoom('Люкс');
    await setRoom('Стандарт плюс — вид на море');
    await expect(field).toHaveValue(text);
    await expect(review).toBeDisabled({timeout:1200});
    await dialog.locator('.m3in-locate').click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(name);
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(note.trim());
    await dialog.locator('.m3in-back-draft').click();
    await expect(field).toHaveValue(text);
    for (const stale of [longName+' — 214 000 ₽.', 'Стандарт плюс — 214 000 ₽.', 'Люкс стоит 214 тыс. ₽.', 'Номер Стандарт плюс.',
      'Стандарт плюс — вид на море — 215 000 ₽.', 'Отель Сад, номер Люкс, цена 214 000 ₽.']) {
      await field.fill(stale);
      await expect(review,stale).toBeDisabled();
    }
    for (const other of ['Номер Стандарт плюс?', 'Люкс — 214 000 ₽?', 'Номер рейса SU 101.',
      'Номер на двоих.', 'Люкс рядом с пляжем.', 'Люкс — 2 комнаты.', 'Люкс, если доступен, цена 214 000 ₽.', 'Стандарт плюс — вид на море — 214 000 ₽.']) {
      await field.fill(other);
      await expect(review,other).toBeEnabled();
    }
    await field.fill(text);
    await dialog.locator('.m3in-locate').click();
    await page.keyboard.insertText('Стандарт плюс — вид на море');
    await review.check();
    await check.click();
    await expect(preview).toContainText(note+'Вариант 1: номер Стандарт плюс — вид на море, цена 214 000 ₽.');
    await expect(preview).not.toContainText('номер Стандарт плюс, цена');
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });

  base('Manager3 CORE checks the fare and flight alongside meeting times at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), groups=dialog.locator('fieldset'), field=dialog.locator('textarea');
    const first=groups.first(), input=(name,parent=dialog)=>parent.locator('[data-trip='+name+']');
    const toggle=dialog.locator('.m3in-trip-toggle'), check=dialog.locator('.m3in-check');
    const review=dialog.getByRole('checkbox'), preview=dialog.locator('.m3in-answer');
    const locate=dialog.locator('.m3in-locate');
    await toggle.click();
    await input('people').fill('2');
    await fillTrip(first,'Сад','214000');
    await expect(dialog.locator('[data-trip=until],input[type=datetime-local],.m3in-price-time')).toHaveCount(0);
    await dialog.locator('.m3in-trip-apply').click();
    const note='Встречу уточню до 19:00.', lead='Вариант 1: рейс SU 101, багаж без доплаты, цена ';
    const draft=note+' '+lead+'214 000 ₽ за всех.';
    await field.fill(draft);
    await review.check();
    await check.click();
    await expect(preview).toContainText(draft);
    await check.click();
    const wrong=draft.replace('214','215');
    await field.fill(wrong);
    await expect(review).not.toBeChecked();
    await expect(review).toBeDisabled();
    await expect(check).toBeDisabled();
    await expect(locate).toHaveText('Выделить сумму');
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(note);
    await dialog.locator('.m3in-back-draft').click();
    await expect(field).toHaveValue(wrong);
    await field.fill('Вариант 1: рейс SU 202, цена 214 000 ₽. '+note);
    await expect(locate).toHaveText('Выделить фразу о перелёте');
    await field.fill('Вариант 1: 11.05, рейс SU 101, цена 215 000 ₽. '+note);
    await expect(locate).toHaveText('Выделить сумму');
    await field.fill('Вариант 1: 2 чемодана, цена 214 000 ₽. '+note);
    await expect(locate).toHaveText('Выделить фразу о багаже');
    for (const ok of ['Предоплата 40 000 ₽ до 18:00.', 'Доплата за багаж 4 000 ₽ до 18:00.',
      'Вылет в 18:00. Багаж сдайте до 17:00.', 'Цена 214 000 ₽, отвечу до 18:00.']) {
      await field.fill(ok);
      await expect(locate,ok).toBeHidden();
    }
    await field.fill(draft);
    await review.check();
    await field.fill(draft.replace('19:00','18:00'));
    await expect(review).not.toBeChecked();
    await expect(check).toBeDisabled();
    await review.check();
    await check.click();
    await expect(preview).toContainText(draft.replace('19:00','18:00'));
    await expect(preview).not.toContainText('215 000');
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });

  base('Manager3 CORE verifies room, flights, baggage and total on one offer before preview at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), groups=dialog.locator('fieldset'), field=dialog.locator('textarea');
    const first=groups.first(), second=groups.last(), input=(name,parent=dialog)=>parent.locator('[data-trip='+name+']');
    const toggle=dialog.locator('.m3in-trip-toggle'), check=dialog.locator('.m3in-check');
    const review=dialog.getByRole('checkbox'), preview=dialog.locator('.m3in-answer');
    const apply=()=>dialog.locator('.m3in-trip-apply').click();
    await toggle.click();
    await input('people').fill('2');
    await input('room',first).fill('Стандарт');
    await fillTrip(first,'Сад','214000');
    await dialog.getByText('Другой номер в этом отеле').click();
    await input('room',second).fill('Люкс');
    await input('outbound',second).fill('SU 201');
    await input('inbound',second).fill('SU 202');
    await input('base',second).fill('208000');
    await input('bag',second).selectOption('extra');
    await input('outFee',second).fill('3000');
    await input('inFee',second).fill('3000');
    await apply();
    const note='До пляжа пять минут.', fare='цена 214 000 ₽.';
    const mixed='Люкс, рейс SU 101, багаж без доплаты, '+fare;
    const good='Люкс, рейс SU 201, багаж за доплату, '+fare;
    await field.fill(good);
    await expect(review).toBeEnabled();
    await field.fill(note+' '+mixed);
    await expect(review).toBeDisabled({timeout:1200});
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-locate')).toHaveText('Выделить фразу о перелёте');
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(note);
    await dialog.locator('.m3in-back-draft').click();
    await expect(field).toHaveValue(note+' '+mixed);
    for (const wrong of ['Люкс, багаж без доплаты, рейс SU 201, '+fare,
      'Люкс, рейс SU 201 и багаж без доплаты, '+fare,
      'Люкс, багаж за доплату, вылет 11.05.2097, рейс SU 101, '+fare,
      'Люкс, рейс SU 201, вылет 11.05, рейс SU 201, обратно 18.05, багаж за доплату, '+fare,
      'Люкс, вылет 12.05, рейс SU 201, багаж за доплату, обратно 18.05, рейс SU 202, '+fare,
      'Люкс, багаж за доплату, обратно 19.05, рейс SU 202, вылет 11.05, рейс SU 201, '+fare,
      'Люкс, рейс SU 101, багаж за доплату, цена 214 000 ₽. Встреча в 18:00.',
      'Стандарт, рейс SU 201, багаж за доплату, '+fare]) {
      await field.fill(wrong);
      await expect(review,wrong).toBeDisabled();
    }
    for (const valid of [mixed.slice(0,-1)+'?', 'Люкс, рейс SU 201, багаж за доплату, цена 214 000 ₽. Встреча в 10:00.',
      'Люкс, рейс SU 201, вылет 11.05, рейс SU 202, обратно 18.05, багаж за доплату, '+fare,
      'Люкс, багаж за доплату, обратно 18.05, рейс SU 202, вылет 11.05, рейс SU 201, '+fare,
      'Люкс, багаж за доплату, рейс SU 201, '+fare,
      'Люкс, вылет 11.05.2097, рейс SU 201, обратно 18.05.2097, рейс SU 202, багаж за доплату, '+fare]) {
      await field.fill(valid);
      await expect(review,valid).toBeEnabled();
    }
    await field.fill(note+' '+good);
    await toggle.click();
    await input('base',second).fill('209000');
    await apply();
    await expect(field).toHaveValue(note+' '+good);
    await expect(review).toBeDisabled();
    await dialog.locator('.m3in-locate').click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('214 000 ₽');
    await page.keyboard.insertText('215 000 ₽');
    await review.check();
    await check.click();
    await expect(preview).toContainText(note+' '+good.replace('214','215'));
    await check.click();
    await toggle.click();
    await input('room',second).fill('Номер Люкс');
    await input('base',second).fill('209000');
    await input('bag',second).selectOption('extra');
    await input('outFee',second).fill('3000');
    await input('inFee',second).fill('3000');
    await apply();
    await field.fill('Номер Люкс, рейс SU 201, багаж за доплату, цена 215 000 ₽.');
    await expect(review).toBeEnabled();
    await field.fill('Номер «Люкс», рейс SU 201, багаж за доплату, цена 215 000 ₽.');
    await expect(review).toBeDisabled();
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });

  base('Manager3 CORE checks room terms and prices across two offers in the same hotel at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), groups=dialog.locator('fieldset'), field=dialog.locator('textarea');
    const first=groups.first(), second=groups.last(), input=(name,parent=dialog)=>parent.locator('[data-trip='+name+']');
    const toggle=dialog.locator('.m3in-trip-toggle'), apply=dialog.locator('.m3in-trip-apply');
    const review=dialog.getByRole('checkbox'), check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    await toggle.click();
    await input('people').fill('3');
    await input('ages').fill('7');
    await expect(input('room',first)).toBeVisible({timeout:900});
    const another=dialog.getByRole('button',{name:'Другой номер в этом отеле'});
    await expect(another).toBeHidden();
    await input('room',first).fill('Стандарт');
    await fillTrip(first,'Сад','214000');
    await expect(another).toBeVisible({timeout:900});
    await another.evaluate(button=>{button.click();button.click()});
    await expect(groups).toHaveCount(2);
    await expect(input('room',second)).toBeFocused();
    for (const key of ['hotel','depart','back','outbound','inbound'])
      await expect(input(key,second)).toHaveValue(await input(key,first).inputValue());
    for (const key of ['room','base','bag','outFee','inFee']) await expect(input(key,second)).toHaveValue('');
    await expect(apply).toBeDisabled();
    await input('room',second).fill('Люкс');
    await input('base',second).fill('209000');
    await input('bag',second).selectOption('extra');
    await input('outFee',second).fill('3000');
    await input('inFee',second).fill('3000');
    await apply.click();
    const note='🌊 До пляжа пять минут. ', claim='Вариант 1: номер «Стандарт», цена 214 000 ₽.';
    await field.fill(note+claim);
    await review.check();
    await check.click();
    await expect(preview).toContainText('Стандарт');
    await expect(preview).toContainText('Люкс');
    await check.click();
    await toggle.click();
    await input('room',first).fill('Семейный');
    await expect(input('base',first)).toHaveValue('');
    await expect(input('bag',first)).toHaveValue('');
    await expect(input('room',second)).toHaveValue('Люкс');
    await expect(input('base',second)).toHaveValue('209000');
    await expect(input('inFee',second)).toHaveValue('3000');
    await expect(input('ages')).toHaveValue('7');
    await expect(input('hotel',first)).toHaveValue('Сад');
    await expect(input('depart',first)).toHaveValue('2097-05-11');
    await expect(field).toHaveValue(note+claim);
    await input('base',first).fill('214000');
    await input('bag',first).selectOption('included');
    await apply.click();
    await expect(dialog.locator('.m3in-warning')).toContainText('Стандарт → Семейный');
    await expect(review).toBeDisabled();
    await expect(check).toBeDisabled();
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(note.trim());
    await dialog.locator('.m3in-back-draft').click();
    await dialog.locator('.m3in-locate').click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('Стандарт');
    await page.keyboard.insertText('Семейный');
    await review.check();
    await check.click();
    await expect(preview).toContainText(note+'Вариант 1: номер «Семейный», цена 214 000 ₽.');
    await expect(preview).not.toContainText('Стандарт');
    await check.click();
    for (const text of ['Номер «Семейный» — 215 000 ₽.', 'Вариант 1: номер «Люкс».',
      'Номер Люкс, багаж без доплаты.', 'Вариант 1: Люкс — 215 000 ₽.', 'Люкс — 214 000 ₽.',
      'Люкс, багаж без доплаты, цена 215 000 ₽.', 'Люкс, багаж за доплату, цена 214 000 ₽.',
      'Номер «Люкс», багаж без доплаты.', 'Вариант 2: номер «Люкс», цена 214 000 ₽.',
      'Отель «Сад», номер «Стандарт», цена 214 000 ₽.']) {
      await field.fill(text);
      await expect(review,text).toBeDisabled();
    }
    for (const text of ['Номер «Семейный» — 214 000 ₽.', 'Вариант 2: номер «Люкс».',
      'Номер «Стандарт»?', 'Номер на двоих.', 'Уточню номер рейса.', 'Номер «Люкс», багаж за доплату.',
      'Люкс, багаж за доплату, цена 215 000 ₽.']) {
      await field.fill(text);
      await expect(review,text).toBeEnabled();
    }
    await toggle.click();
    await input('room',first).fill('  Семейный  ');
    await expect(input('base',first)).toHaveValue('214000');
    await input('room',first).fill('');
    await expect(input('base',first)).toHaveValue('');
    await page.evaluate(()=>{
      window.oldRoom=document.querySelectorAll('[data-trip=room]')[1];
      window.dispatchEvent(new Event('pagehide'));
    });
    expect(await page.evaluate(()=>[oldRoom.value,localStorage.length,sessionStorage.length])).toEqual(['',0,0]);
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 CORE checks group baggage counts on each flight before comparing offers at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), groups=dialog.locator('fieldset'), field=dialog.locator('textarea');
    const input=(name,parent=dialog)=>parent.locator('[data-trip='+name+']');
    const toggle=dialog.locator('.m3in-trip-toggle'), apply=dialog.locator('.m3in-trip-apply');
    const result=dialog.locator('.m3in-trip-result'), first=groups.first(), second=groups.last();
    const review=dialog.getByRole('checkbox'), preview=dialog.locator('.m3in-answer'), check=dialog.locator('.m3in-check');
    await toggle.click();
    await input('people').fill('3');
    await input('ages').fill('7');
    await fillTrip(first,'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Море','209000','extra');
    await input('outFee',second).fill('3000');
    await input('inFee',second).fill('3000');
    await apply.click();
    const beach='Пляж песчаный. ', old='Обратно один чемодан.';
    await field.fill(beach+old);
    await toggle.click();
    await expect(input('inBags')).toHaveValue('1',{timeout:900});
    await input('inBags').fill('2');
    await expect(input('outBags')).toHaveValue('1');
    await expect(input('ages')).toHaveValue('7');
    await expect(input('base',second)).toHaveValue('209000');
    for (const group of [first,second]) {
      for (const key of ['bag','outFee','inFee']) await expect(input(key,group)).toHaveValue('');
    }
    await input('bag',first).selectOption('included');
    await input('bag',second).selectOption('extra');
    await input('outFee',second).fill('3000');
    await expect(apply).toBeDisabled();
    await expect(result).not.toContainText('₽');
    await input('inFee',second).fill('3000');
    await expect(result).toContainText('215 000');
    await expect(result).not.toContainText('218 000');
    await apply.click();
    await expect(field).toHaveValue(beach+old);
    await expect(review).toBeDisabled();
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('обратно 1 → 2');
    await dialog.locator('.m3in-locate').click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('Обратно один чемодан');
    await page.keyboard.insertText('Обратно два чемодана');
    await review.check();
    await check.click();
    await expect(preview).toContainText(beach+'Обратно два чемодана.');
    await expect(preview).toContainText('туда 1, обратно 2');
    await expect(preview).toContainText('215 000');
    await check.click();
    await toggle.click();
    await input('outBags').fill('0');
    await input('bag',first).selectOption('included');
    await input('bag',second).selectOption('extra');
    await expect(input('outFee',second)).toBeHidden();
    await expect(input('inFee',second)).toHaveValue('');
    await input('inFee',second).fill('3000');
    await expect(result).toContainText('212 000');
    await apply.click();
    for (const text of ['Туда один чемодан.', 'Багаж обратно — 1 место.', 'Без сдаваемого багажа.',
      'Сдаваемый багаж (мест) — туда 1, обратно 2.', 'По одному чемодану на каждого.',
      'Вариант 2: багаж обратно включён в стоимость.',
      'Вариант 2: багаж обратно включён.', 'Вариант 1: багаж туда включён.', 'Первый дешевле.']) {
      await field.fill(text);
      await expect(review,text).toBeDisabled();
    }
    for (const text of ['Обратно два чемодана.', 'Багаж обратно — 2 места.', 'Ручная кладь включена.',
      'Туда один чемодан?', 'Вариант 2: багаж обратно за доплату.', 'Второй дешевле.']) {
      await field.fill(text);
      await expect(review,text).toBeEnabled();
    }
    await toggle.click();
    for (const value of ['','-1','1.5','01','100']) {
      await input('inBags').fill(value);
      await expect(apply).toBeDisabled();
      await expect(result).not.toContainText('₽');
    }
    await input('inBags').fill('0');
    await expect(input('bag',first)).toBeHidden();
    await expect(input('base',first)).toHaveValue('');
    await input('base',first).fill('214000');
    await input('base',second).fill('209000');
    await expect(result).toContainText('Без сдаваемого багажа');
    await expect(result).not.toContainText('доплата');
    await apply.click();
    await field.fill('Багаж включён.');
    await expect(review).toBeDisabled();
    await field.fill('Без сдаваемого багажа.');
    await review.check();
    await check.click();
    await expect(preview).toContainText('209 000');
    await expect(preview).not.toContainText('215 000');
    await check.click();
    await toggle.click();
    await input('outBags').fill('1');
    await expect(input('base',second)).toHaveValue('');
    await expect(input('bag',second)).toHaveValue('');
    await expect(input('inFee',second)).toHaveValue('');
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 CORE rechecks both group fares and a manual party claim even at the same total at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:760});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), groups=dialog.locator('fieldset');
    const input=(name,parent=dialog)=>parent.locator('[data-trip='+name+']');
    const toggle=dialog.locator('.m3in-trip-toggle'), apply=dialog.locator('.m3in-trip-apply');
    const result=dialog.locator('.m3in-trip-result'), review=dialog.getByRole('checkbox'), check=dialog.locator('.m3in-check');
    const preview=dialog.locator('.m3in-answer'), locate=dialog.getByRole('button',{name:'Выделить состав группы'});
    const first=groups.first(), second=groups.last();
    const priceBoth=async()=>{
      await input('base',first).fill('214000');
      await input('bag',first).selectOption('included');
      await input('base',second).fill('209000');
      await input('bag',second).selectOption('extra');
      await input('outFee',second).fill('3000');
      await input('inFee',second).fill('3000');
      await apply.click();
    };
    await toggle.click();
    await input('people').fill('2');
    await fillTrip(first,'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Море','209000','extra');
    await priceBoth();
    const beach='🌊 Пляж песчаный. ', claim='Тур на двоих стоит 214 000 ₽';
    await field.fill(beach+claim+'.');
    await expect(locate).toBeHidden();
    await toggle.click();
    await input('people').fill('3');
    await expect(apply).toBeDisabled({timeout:900});
    await expect(result).not.toContainText('₽');
    await expect(dialog).toContainText('Состав группы изменился');
    for (const group of [first,second]) {
      for (const name of ['base','bag','outFee','inFee']) await expect(input(name,group)).toHaveValue('');
      await expect(input('outbound',group)).toHaveValue('SU 101');
      await expect(input('back',group)).toHaveValue('2097-05-18');
    }
    await expect(input('hotel',second)).toHaveValue('Море');
    await input('ages').fill('7');
    await priceBoth();
    await expect(review).toBeDisabled();
    await expect(check).toBeDisabled();
    await expect(field).toHaveValue(beach+claim+'.');
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(beach.trim());
    await review.check();
    await check.click();
    await expect(preview).not.toContainText('двоих');
    await expect(preview).toContainText('Возраст детей — 7');
    await expect(preview).toContainText('215 000');
    await check.click();
    await locate.click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('на двоих');
    await page.keyboard.insertText('на троих');
    await expect(field).toHaveValue(beach+'Тур на троих стоит 214 000 ₽.');
    await review.check();
    await check.click();
    await expect(preview).toContainText('Тур на троих стоит 214 000 ₽.');
    await check.click();
    await field.fill('Ребёнку 7 лет. '+beach);
    await toggle.click();
    await input('ages').fill('8');
    await expect(input('base',first)).toHaveValue('');
    await expect(input('bag',second)).toHaveValue('');
    await priceBoth();
    await expect(review).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('7 → 8');
    for (const text of ['Туристов — 2.', 'Цена за двоих — 214 000 ₽.', 'Итого 214 000 ₽ за 2 человек.',
      'Итого: 214 000 ₽ за двоих.', 'Вариант 1: багаж включён, цена за двоих — 214 000 ₽.',
      'Вариант 1: номер на двоих, цена за двоих — 214 000 ₽.',
      'Возраст детей — 7.', 'Тур на троих стоит 209 000 ₽.', 'Цена за троих — 209 000 ₽.',
      'Вариант 2: цена за троих — 214 000 ₽.', 'Вариант 2: цена за 2 человека — 215 000 ₽.']) {
      await field.fill(text);
      await expect(review,text).toBeDisabled();
    }
    for (const text of ['А на двоих?', 'Номер на двоих.', 'Тур за двоих стоит 214 000 ₽?',
      'Тур стоит 214 000 ₽, номер на двоих.', 'Тур стоит 214 000 ₽, один чемодан на двоих.',
      'Тур на троих стоит 209 000 ₽ с багажом?', 'Вариант 2: цена за троих — 215 000 ₽.', 'Двое взрослых и ребёнок.', 'Ребёнку 8 лет.', 'Цена за троих — 214 000 ₽.']) {
      await field.fill(text);
      await expect(review,text).toBeEnabled();
    }
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 CORE keeps age corrections private and rejects a partial family quote',async({page})=>{
  await openCoreInbox(page,null,{size:3,messageAge:86400000});
  await page.setViewportSize({width:390,height:844});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), toggle=dialog.locator('.m3in-trip-toggle');
  const input=name=>dialog.locator('[data-trip='+name+']');
  const group=dialog.locator('fieldset'), result=dialog.locator('.m3in-trip-result');
  const apply=dialog.locator('.m3in-trip-apply'), select=dialog.getByLabel('Поездка',{exact:true});
  await toggle.click();
  await input('people').fill('3');
  const longList='10, '.repeat(29)+'7, 17';
  await input('ages').fill(longList);
  await expect(input('ages')).toHaveValue(longList,{timeout:950});
  for (const ages of ['7,','7, 18','0, 2, 4, 5','-1','7 лет']) {
    await input('ages').fill(ages);
    await fillTrip(group,'Семейный','221000');
    await expect(result).not.toContainText('₽');
    await expect(apply).toBeDisabled();
    await expect(dialog).toContainText('от 0 до 17');
  }
  await input('ages').fill('0,7');
  await expect(input('base')).toHaveValue('');
  await fillTrip(group,'Семейный','231000');
  await input('ages').fill('0, 7');
  await expect(result).toContainText('Возраст детей — 0, 7');
  await apply.click();
  await select.selectOption('new');
  await toggle.click();
  await expect(input('ages')).toHaveValue('');
  await expect(input('people')).toHaveValue('');
  await select.selectOption('0');
  await toggle.click();
  await expect(input('ages')).toHaveValue('0, 7');
  await expect(input('base')).toHaveValue('231000');
  await page.evaluate(()=>{
    window.departedAge=document.querySelector('[data-trip=ages]');
    window.dispatchEvent(new Event('pagehide'));
  });
  await expect(page.locator('dialog')).toHaveCount(0);
  expect(await page.evaluate(()=>departedAge.value)).toBe('');
});

for (const [width,sameHotel] of [[390,false],[430,true],[768,false],[1440,true]]) {
  base('Manager3 CORE checks a copied hotel summary when another offer keeps the old total at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), toggle=dialog.locator('.m3in-trip-toggle');
    const check=dialog.locator('.m3in-check'), review=dialog.getByRole('checkbox'), groups=dialog.locator('fieldset');
    const second=groups.last(), locate=dialog.locator('.m3in-locate');
    const apply=()=>dialog.locator('.m3in-trip-apply').click();
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    if(sameHotel) await groups.first().locator('[data-trip=room]').fill('Стандарт');
    await fillTrip(groups.first(),sameHotel?'Море':'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    if(sameHotel) await second.locator('[data-trip=room]').fill('Семейный');
    await fillTrip(second,'Море','209000','extra');
    await second.locator('[data-trip=outFee]').fill('3000');
    await second.locator('[data-trip=inFee]').fill('2000');
    await apply();
    const summary=await dialog.locator('.m3in-trip-receipt').textContent();
    const [unchanged,copied]=summary.split('\n').filter(line=>line.includes('·'));
    expect(copied).toContain(sameHotel?'Море, номер «Семейный»':'Море ·');
    const intro='🌴 До пляжа пять минут.\n', tail='\nУточню трансфер.';
    const draft=intro+copied+tail;
    await field.fill(draft);
    await expect(locate).toBeHidden();
    await toggle.click();
    await second.locator('[data-trip=inFee]').fill('3000');
    await apply();
    await expect(field).toHaveValue(draft);
    await expect(review).not.toBeChecked();
    await expect(review).toBeDisabled({timeout:1200});
    await expect(check).toBeDisabled();
    await expect(locate).toHaveText('Выделить сумму');
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(intro.trim()+' '+tail.trim());
    await dialog.locator('.m3in-back-draft').click();
    await expect(field).toHaveValue(draft);
    await locate.click();
    const amount=await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd));
    expect(amount).toMatch(/^214\s000 ₽$/);
    await page.keyboard.insertText('215 000 ₽');
    await review.check();
    await check.click();
    expect(await dialog.locator('.m3in-answer').textContent()).toContain(draft.replace(amount,'215 000 ₽'));
    await check.click();
    for (const other of [copied+'?', unchanged+'.', 'Море · 107 500 ₽ за человека.', 'Аванс · 15 000 ₽ за всех.']) {
      await field.fill(other);
      await expect(review,other).toBeEnabled();
      await expect(locate,other).toBeHidden();
    }
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 CORE keeps a manual total with the same flight and bag after repricing at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:760});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea');
    const toggle=dialog.locator('.m3in-trip-toggle');
    const apply=dialog.locator('.m3in-trip-apply'), groups=dialog.locator('fieldset'), second=groups.last();
    const review=dialog.getByRole('checkbox'), check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const locate=dialog.getByRole('button',{name:'Выделить сумму'});
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(groups,'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Море','209000','extra');
    await second.locator('[data-trip=depart]').fill('2097-05-14');
    await second.locator('[data-trip=outbound]').fill('SU 333 Москва — Анталья');
    await second.locator('[data-trip=outFee]').fill('3000');
    await second.locator('[data-trip=inFee]').fill('2000');
    await apply.click();
    const lead='🌊 Пляж песчаный.  Вылет 14.05.2097, рейс SU‑333, полная цена ';
    const amount='214 000 ₽', tail=' за всех. Обратно 18.05 — SU 102.';
    const old=lead+amount+tail;
    await field.fill(old);
    await check.click();
    await expect(preview).toContainText('Пляж песчаный.');
    await check.click();
    await toggle.click();
    await second.locator('[data-trip=inFee]').fill('3000');
    await apply.click();
    await expect(review).toBeDisabled({timeout:1200});
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('215 000 ₽');
    await dialog.locator('.m3in-only').click();
    await expect(preview).not.toContainText('полная цена');
    await expect(preview).toContainText('Сад · 214 000 ₽');
    await expect(preview).toContainText('Море · 215 000 ₽');
    await check.click();
    await locate.click();
    await expect(field).toHaveValue(old);
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(amount);
    await page.keyboard.insertText('215 000 ₽');
    await expect(field).toHaveValue(lead+'215 000 ₽'+tail);
    await expect(review).not.toBeChecked();
    await review.check();
    await check.click();
    expect(await preview.textContent()).toContain(lead+'215 000 ₽'+tail);
    await check.click();
    for (const wrong of ['Рейс SU 333, цена 214 000 ₽.', 'Вариант 2: обратно SU 102, итого 214 тыс. ₽.',
        'Цена 215 000 ₽, вылет 11.05 — SU 101.', 'Багаж без доплаты, всего 215 000 ₽.',
        'Вариант 2: рейс SU 333, багаж за доплату, цена 214 000 ₽.',
        'Рейс SU 333, итого 215 000,50 ₽.', 'Вылет 14.05, цена 209 000 ₽.',
        'Вариант 2: цена 214 000 ₽, обратно SU 102.', 'Вариант 2: итого за всех 214 000 ₽.',
        'Рейс SU 333, стоимость тура 209 тыс. ₽ за всех.']) {
      await field.fill(wrong);
      await expect(locate,wrong).toBeVisible({timeout:1300});
      await expect(review).toBeDisabled();
    }
    for (const ok of ['Рейс SU 333, цена 215 000 ₽.', 'Рейс SU 333, цена 214 тыс. ₽?',
        'Вариант 2: рейс SU 333, цена 107 500 ₽ за человека.', 'Рейс SU 333, аванс 30 000 ₽.',
        'Рейс SU 333, цена 107 500 р. за человека.', 'Рейс SU 333, цена 107 500 р.?',
        'Рейс SU 333, стоимость тура 209 тыс. ₽?', 'Рейс SU 333, стоимость тура 209 000 ₽ за всех?',
        'Рейс SU 333, стоимость тура 107,5 тыс. ₽ за человека.', 'Рейс SU 333, стоимость тура 107 500 ₽?', 'Рейс SU 333, стоимость тура 107 500 ₽ за человека.',
        'Рейс SU 333, цена 209 000 ₽ без багажа.', 'Обратно SU 102, итого 214 тыс. ₽.',
        'Рейс SU 333, итого 215 тыс. рублей.', 'Вариант 1: багаж без доплаты, цена 214 000 ₽.']) {
      await field.fill(ok);
      await expect(review,ok).toBeEnabled();
      await expect(locate).toBeHidden();
    }
    await field.fill('Багаж без доплаты, рейс SU 333, цена 215 000 ₽.');
    await expect(dialog.getByRole('button',{name:'Выделить фразу о багаже'})).toBeVisible();
    await expect(review).toBeDisabled();
    await field.fill('Вариант 1: рейс SU 333, цена 214 000 ₽.');
    await expect(dialog.getByRole('button',{name:'Выделить фразу о перелёте'})).toBeVisible();
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 CORE corrects a manual flight on the right leg and option after an equal-price change at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:760});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea');
    const toggle=dialog.locator('.m3in-trip-toggle');
    const apply=dialog.locator('.m3in-trip-apply'), groups=dialog.locator('fieldset'), second=groups.last();
    const review=dialog.getByRole('checkbox'), check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const locate=dialog.getByRole('button',{name:'Выделить фразу о перелёте'});
    const old='Вариант 2: вылет 11.05.2097, рейс SU 101';
    const right='Вариант 2: вылет 14.05.2097, рейс SU 333';
    const intro='🌊 Пляж песчаный.  ', back='. Обратно 18.05.2097 — SU 102.';
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(groups,'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Море','214000');
    await apply.click();
    await field.fill(intro+old+back);
    await check.click();
    await expect(preview).toContainText(old);
    await check.click();
    await toggle.click();
    await second.locator('[data-trip=depart]').fill('2097-05-14');
    await second.locator('[data-trip=outbound]').fill('SU 333 Москва — Анталья');
    await apply.click();
    await expect(review).toBeDisabled({timeout:1200});
    await expect(check).toBeDisabled();
    await dialog.locator('.m3in-only').click();
    await expect(preview).not.toContainText(old);
    await expect(preview).toContainText('14.05.2097 — SU 333');
    await check.click();
    await locate.click();
    await expect(field).toHaveValue(intro+old+back);
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(old);
    await page.keyboard.insertText(right);
    await expect(field).toHaveValue(intro+right+back);
    await expect(locate).toBeHidden();
    await review.check();
    await check.click();
    expect(await preview.textContent()).toContain(intro+right+back);
    await check.click();
    for (const wrong of ['Вылет 14.05.2097, рейс SU 101.', 'Обратно 14.05.2097 — SU 333.',
        'Первый вариант: рейс туда SU 333.', 'Обратный рейс SU 101.', 'Рейс SU 33.', 'Вылет 14.05.2098.',
        'Вариант 2: вылет 14.05, рейс SU 102.', 'Вариант 2: вылет 11.05.2097, рейс SU 333.',
        'Второй вариант:\nВылет 11.05.2097 — SU 101.', 'Вариант 2:вылет 11.05.2097 — SU 101.',
        'Вариант 2: вылет 11.05.2097, рейс SU 101 Москва — Анталья.',
        'Вариант 2: вылет 14.05, рейс SU 333, обратно 18.05 — SU 101.',
        'Вариант 2: вылет 11.05.2097, рейс SU 101, цена 214 000 ₽.',
        'Рейс SU 101, вылет 14.05.2097.']) {
      await field.fill(wrong);
      await expect(locate,wrong).toBeVisible();
      await expect(review).toBeDisabled();
    }
    for (const ok of ['А если 14-го?', 'Вылет 11.05.2097?', 'Обратно до 20.', 'Вылет в 14:30.',
        'Вариант 2: вылет 14.05, рейс SU‑333.', 'Второй вариант — обратно 18.05.2097, рейс SU 102.',
        'Вариант 1: туда 11.05 — su101.', 'Вариант 2: вылет 14.05, рейс SU 333, обратно 18.05 — SU 102.',
        'Первый вариант:\nВылет 11.05.2097 — SU 101.', 'Вариант 2: вылет 14.05, рейс SU 333 Москва — Анталья.',
        'Рейс SU 333, вылет 14.05.2097.', 'Вариант 2: вылет 14.05, рейс SU 333, цена 214 000 ₽.', 'Возвращение 18.05.2097.', 'Рейс SU 333.']) {
      await field.fill(ok);
      await expect(locate,ok).toBeHidden();
      await expect(review).toBeEnabled();
    }
    await field.fill(old+'. Во втором варианте багаж за доплату.');
    await locate.click();
    await page.keyboard.insertText(right);
    await dialog.getByRole('button',{name:'Выделить фразу о багаже'}).click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('Во втором варианте багаж за доплату');
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 CORE keeps a flight number distinct from the same retired fare',async({page})=>{
  await openCoreInbox(page,null,{size:3,messageAge:86400000});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), review=dialog.getByRole('checkbox');
  const group=dialog.locator('fieldset');
  for (const price of ['7123','1234','215000']) {
    await dialog.locator('.m3in-trip-toggle').click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(group,'Море',price);
    await group.locator('[data-trip=outbound]').fill('S7 123');
    await dialog.locator('.m3in-trip-apply').click();
  }
  for (const text of ['Рейс S7 123?', 'Рейс S7 1234?', 'Рейс S7-1234?', 'Рейс SU 1234?', 'Рейс S7123.', 'Туда 11.05 — S7 123.']) {
    await field.fill(text);
    await expect(review,text).toBeEnabled({timeout:1200});
  }
  await field.fill('Рейс S7 123. Доплата 7 123 ₽.');
  await expect(review).toBeDisabled();
  await expect(dialog.locator('.m3in-warning')).toContainText('прежняя сумма');
});

for (const width of [320,1160]) {
  base('Manager3 CORE reviews manual baggage claims even when repricing keeps the same total at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:720});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), toggle=dialog.locator('.m3in-trip-toggle');
    const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const groups=dialog.locator('fieldset'), second=groups.last(), review=dialog.getByRole('checkbox');
    const locate=dialog.getByRole('button',{name:'Выделить фразу о багаже'});
    const confirm=()=>dialog.locator('.m3in-trip-apply').click();
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(groups,'Север','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Юг','215000');
    await confirm();
    const beach='На юге песчаный пляж. ', claim='Во втором варианте чемодан без доплаты';
    await field.fill(beach+claim+'.');
    await review.check();
    await check.click();
    await expect(preview).toContainText(claim);
    await check.click();
    await toggle.click();
    await fillTrip(second,'Юг','209000','extra');
    await second.locator('[data-trip=outFee]').fill('3000');
    await second.locator('[data-trip=inFee]').fill('3000');
    await confirm();
    await expect(review).toBeDisabled({timeout:1200});
    await expect(dialog.locator('.m3in-warning')).toContainText('багаж');
    await expect(check).toBeDisabled();
    await dialog.locator('.m3in-only').click();
    await expect(preview).not.toContainText(claim);
    await expect(preview).toContainText('215 000');
    await expect(locate).toBeHidden();
    await check.click();
    await locate.click();
    await expect(field).toHaveValue(beach+claim+'.');
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(claim);
    await page.keyboard.insertText('Во втором варианте багаж за доплату');
    await expect(field).toHaveValue(beach+'Во втором варианте багаж за доплату.');
    await expect(locate).toBeHidden();
    await review.check();
    await check.click();
    await expect(preview).toContainText(beach.trim());
    await expect(preview).toContainText('Во втором варианте багаж за доплату.');
    await expect(preview).not.toContainText('без доплаты');
    await check.click();
    for(const phrase of ['Вариант 1 — багаж за доплату.', 'Доплата за багаж во втором варианте — 5 000 ₽.',
        'Во втором варианте доплата за багаж туда 6 000 ₽.', 'Во втором варианте багаж бесплатно.']) {
      await field.fill(phrase);
      await expect(review).toBeDisabled();
      await expect(locate).toBeVisible();
    }
    for(const phrase of ['Вариант 1 — багаж без доплаты.', 'Во втором варианте ручная кладь бесплатная.',
        'Во втором варианте багаж бесплатно?', 'Во втором варианте доплата за багаж туда 3 000 ₽.',
        'Доплата за багаж во втором варианте — 6 000 ₽.', 'Багаж без доплаты.']) {
      await field.fill(phrase);
      await expect(review).toBeEnabled();
      await expect(locate).toBeHidden();
    }
    await toggle.click();
    await second.locator('[data-trip=outFee]').fill('4000');
    await second.locator('[data-trip=inFee]').fill('2000');
    await confirm();
    const fees='Во втором варианте доплата за багаж ';
    await field.fill(fees+'туда 2 000 ₽ и обратно 4 000 ₽.');
    await expect(locate).toBeVisible({timeout:1200});
    await field.fill(fees+'4 000 руб. туда и 2 000 руб. обратно.');
    await expect(review).toBeEnabled();
    await field.fill(fees+'4 000 руб.?');
    await expect(review).toBeEnabled();
    await toggle.click();
    await dialog.getByText('Убрать второй вариант').click();
    await confirm();
    for (const phrase of ['Багаж во втором варианте без доплаты.', 'Вариант 2:\nБагаж без доплаты.']) {
      await field.fill(phrase);
      await expect(locate).toBeVisible();
      await expect(review).toBeDisabled();
    }
    expect(calls.every(([action])=>['session','inbox','conversation'].includes(action))).toBe(true);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,430,768,1440]) {
  base('Manager3 CORE binds a saving and a total to the same offer when bag fees swap the winner at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:780});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), toggle=dialog.locator('.m3in-trip-toggle');
    const check=dialog.locator('.m3in-check'), review=dialog.getByRole('checkbox'), preview=dialog.locator('.m3in-answer');
    const groups=dialog.locator('fieldset'), apply=dialog.locator('.m3in-trip-apply');
    const fees=async(group,out,back)=>{
      await group.locator('[data-trip=outFee]').fill(out);
      await group.locator('[data-trip=inFee]').fill(back);
    };
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(groups.first(),'Сад','209000','extra');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(groups.last(),'Море','209000','extra');
    await fees(groups.first(),'2000','3000');
    await fees(groups.last(),'1000','1000');
    await apply.click();
    const intro='🌊 Пляж песчаный. ', old='Второй выгоднее на 3 000 ₽', tail=', итого 211 000 ₽ за всех.';
    await field.fill(intro+old+tail);
    await review.check();
    await check.click();
    await expect(preview).toContainText(old+tail);
    await check.click();
    await toggle.click();
    await fees(groups.first(),'1000','1000');
    await fees(groups.last(),'3000','3000');
    await expect(apply).toBeEnabled();
    await apply.click();
    await expect(field).toHaveValue(intro+old+tail);
    await expect(review).toBeDisabled({timeout:1000});
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('Вариант 1 дешевле на 4 000 ₽');
    await field.evaluate(e=>e.setSelectionRange(3,7,'backward'));
    await dialog.locator('.m3in-omit').click();
    await expect(dialog.locator('.m3in-kept')).toHaveText(intro.trim());
    await dialog.locator('.m3in-back-draft').click();
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd,e.selectionDirection])).toEqual([3,7,'backward']);
    const selected=()=>field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd));
    await dialog.getByRole('button',{name:'Выделить сравнение'}).click();
    expect(await selected()).toBe(old);
    const corrected='Второй дороже на 4 000 ₽';
    await page.keyboard.insertText(corrected);
    await expect(review).toBeDisabled();
    await dialog.getByRole('button',{name:'Выделить сумму'}).click();
    expect(await selected()).toBe('211 000 ₽');
    await page.keyboard.insertText('215 000 ₽');
    await review.check();
    await check.click();
    await expect(preview).toContainText(intro+corrected+', итого 215 000 ₽ за всех.');
    await check.click();
    await field.fill(intro+old+', итого 211 000 ₽ за двоих.');
    await expect(review).toBeDisabled({timeout:1000});
    await dialog.getByRole('button',{name:'Выделить сравнение'}).click();
    expect(await selected()).toBe(old);
    await page.keyboard.insertText(corrected);
    await expect(review).toBeDisabled();
    await dialog.getByRole('button',{name:'Выделить сумму'}).click();
    expect(await selected()).toBe('211 000 ₽');
    await page.keyboard.insertText('215 000 ₽');
    await expect(field).toHaveValue(intro+corrected+', итого 215 000 ₽ за двоих.');
    await expect(review).toBeEnabled();
    await field.fill(intro+old+', итого на троих 211 000 ₽.');
    await dialog.getByRole('button',{name:'Выделить состав группы'}).click();
    expect(await selected()).toBe('на троих');
    await page.keyboard.insertText('на двоих');
    await expect(review).toBeDisabled();
    await dialog.getByRole('button',{name:'Выделить сравнение'}).click();
    expect(await selected()).toBe(old);
    await field.fill(intro+corrected+', итого на двоих 211 000 ₽.');
    await dialog.getByRole('button',{name:'Выделить сумму'}).click();
    expect(await selected()).toBe('211 000 ₽');
    await page.keyboard.insertText('215 000 ₽');
    await expect(review).toBeEnabled();
    for (const claim of ['Второй дешевле на 4 тыс. ₽, всего 215 000 ₽.', 'Первый выгоднее на 4 000,01 ₽, цена 211 000 ₽.',
      'Второй выгоднее на 3 000 ₽, цена за 2 туристов 215 000 ₽.',
      'Первый дешевле на 4 000 ₽, итого 215 000 ₽.', 'Второй выгоднее на 4 000 ₽.',
      'Второй дороже, итого 211 000 ₽ за всех.', 'Второй дешевле, цена 215 000 ₽.',
      'Вариант 2 дешевле на 4 тыс. ₽, итого 215 000 ₽ с багажом.',
      'Второй дороже на 4 000 ₽ с учётом багажа, всего 211 000 ₽ за всех.']) {
      await field.fill(claim);
      await expect(review,claim).toBeDisabled();
    }
    for (const claim of ['Первый выгоднее на 4 тыс. ₽, всего 211 000 ₽.', 'Второй выгоднее по расположению.',
      'Второй выгоднее на 4 000 ₽ за человека.', 'Второй дешевле на 4 000 ₽, итого 215 000 ₽?',
      'Если второй дешевле на 4 000 ₽, итого 211 000 ₽.', 'Второй выгоднее на 4 000 ₽ без багажа.']) {
      await field.fill(claim);
      await expect(review,claim).toBeEnabled();
    }
    expect(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    expect(calls.filter(([action])=>action==='conversation')).toEqual([['conversation',7]]);
    expect(calls.every(([action])=>['session','inbox','conversation'].includes(action))).toBe(true);
    expect(errors).toEqual([]);
  });
}

for (const width of [320,1160]) {
  base('Manager3 CORE reprices the shared bag and separates an old answer at '+width,async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{size:3,messageAge:86400000});
    await page.setViewportSize({width,height:720});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), toggle=dialog.locator('.m3in-trip-toggle');
    const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const group=dialog.locator('fieldset'), apply=dialog.locator('.m3in-trip-apply');
    const review=dialog.getByRole('checkbox');
    const only=dialog.getByRole('button',{name:'Посмотреть только подборку'});
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(group,'Первый','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(group.last(),'Второй','209000','extra');
    await group.last().locator('[data-trip=outFee]').fill('1000');
    await group.last().locator('[data-trip=inFee]').fill('1000');
    await apply.click();
    const manual='Второй дешевле, всего 211 000 ₽. У него песчаный пляж.';
    await field.fill(manual);
    await check.click();
    await expect(preview).toContainText('дешевле');
    await check.click();
    await toggle.click();
    await group.last().locator('[data-trip=outFee]').fill('3000');
    await group.last().locator('[data-trip=inFee]').fill('3000');
    await apply.click();
    await expect(check).toBeDisabled({timeout:1300});
    await expect(dialog.locator('.m3in-warning')).toContainText('211 000 ₽ → 215 000 ₽');
    await expect(dialog.locator('.m3in-warning')).toContainText('Вариант 1 дешевле на 1 000 ₽');
    await expect(field).toHaveValue(manual);
    await expect(review).toBeDisabled();
    await only.click();
    await expect(preview).toBeFocused();
    await expect(preview).not.toContainText('дешевле');
    await expect(preview).not.toContainText('211');
    await expect(preview).toContainText('215 000');
    await expect(only).toBeHidden();
    await check.click();
    await expect(field).toHaveValue(manual);
    const omit=dialog.getByRole('button',{name:'Сверить без устаревших фраз'});
    const kept=dialog.locator('.m3in-kept');
    const personal='🌊 У отеля песчаный пляж.';
    const full='Второй дешевле, всего 211 000 ₽. '+personal+'\nВылет 11.05 — SU 101.\nУ второго ниже цена.';
    await field.fill(full);
    await field.evaluate(e=>e.setSelectionRange(4,11,'backward'));
    await expect(omit).toBeVisible({timeout:1200});
    await omit.click();
    await expect(field).toHaveValue(full);
    await expect(field).toBeHidden();
    expect(await kept.textContent()).toBe(personal+'\nВылет 11.05 — SU 101.');
    await expect(review).not.toBeChecked();
    await expect(check).toBeDisabled();
    await review.check();
    await check.click();
    await expect(preview).toContainText(personal);
    await expect(preview).toContainText('Вылет 11.05 — SU 101.');
    await expect(preview).toContainText('215 000');
    await expect(preview).not.toContainText(/дешевле|ниже цена|211/);
    await check.click();
    await expect(field).toHaveValue(full);
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd,e.selectionDirection])).toEqual([4,11,'backward']);
    await expect(review).toBeDisabled();
    await field.fill('Второй дешевле.');
    await expect(omit).toBeHidden();
    await field.fill('Второй дешевле на 3 тыс. без багажа. '+personal);
    await expect(omit).toBeHidden();
    await field.fill('Итого 211 000,50 ₽. '+personal);
    await omit.click();
    await expect(kept).toHaveText(personal);
    await dialog.getByRole('button',{name:'Вернуться к черновику'}).click();
    await expect(field).toHaveValue('Итого 211 000,50 ₽. '+personal);
    await field.fill('Второй дешевле. Итого 211 т. р. На пляже есть зонты.  ' + personal);
    await omit.click();
    expect(await kept.textContent()).toBe('На пляже есть зонты.  '+personal);
    await dialog.locator('.m3in-back-draft').click();
    await field.fill('Второй дешевле, всего 211\n000 ₽. '+personal);
    await expect(omit).toBeHidden();
    await field.fill('Второй дешевле. За 211 тыс.\nруб. '+personal);
    await expect(omit).toBeHidden();
    await field.fill('Итого 211 000 руб. С детьми удобно. На пляже есть зонты.');
    await omit.click();
    await expect(kept).toHaveText('С детьми удобно. На пляже есть зонты.');
    await dialog.locator('.m3in-back-draft').click();
    const lead='🌊 Пляж песчаный.  ', stale='Второй дешевле', tail='. Рейс уточню.';
    const locate=dialog.getByRole('button',{name:'Выделить сравнение'});
    await field.fill(lead+stale+tail);
    await expect(check).toBeDisabled();
    await expect(review).toBeDisabled({timeout:1200});
    await only.click();
    await expect(preview).not.toContainText(stale);
    await check.click();
    await locate.click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(stale);
    await page.keyboard.insertText('Второй дороже на 1 000 ₽');
    await expect(field).toHaveValue(lead+'Второй дороже на 1 000 ₽'+tail);
    await review.check();
    await check.click();
    await expect(preview).toContainText('Второй дороже на 1 000 ₽');
    await check.click();
    for (const wrong of ['Первый дороже!', 'Вариант №2 дешевле с багажом.', 'Первый дешевле на 3 тыс. ₽.',
        'Оба варианта стоят одинаково.', 'Второй дешевле, всего 215 000 ₽.', 'Вариант 2 дороже на 1 000,01 ₽.',
        'Второй вариант дешевле первого.', 'Второй дешевле, чем первый.', 'Первый дешевле, всего 215 000 ₽.',
        'Второй дешевле на 3 000 ₽ с учётом багажа.', 'Второй дешевле на 1 тыс. за всех.']) {
      await field.fill(wrong);
      await expect(locate,wrong).toBeVisible({timeout:1200});
      await expect(review).toBeDisabled();
    }
    for (const ok of ['Второй дешевле?', 'Второй дешевле на 3 тыс. без багажа.', 'Первый дешевле на 1 000 ₽.',
        'Если второй дешевле, берём его.', 'Багаж во втором варианте дешевле.', 'Второй дешевле на 3 тыс. ₽?',
        'Второй дешевле на 3 тыс. р.?', 'Второй дешевле на 3 тыс. при оплате сегодня.',
        'Второй дешевле на человека.', 'Второй выгоднее по расположению.', 'Второй дороже на 1 тыс. ₽ за всех.']) {
      await field.fill(ok);
      await expect(review,ok).toBeEnabled();
      await expect(locate).toBeHidden();
    }
    const outdated='Второй дешевле. У него песчаный пляж.';
    await field.fill(outdated);
    await expect(check).toBeDisabled();
    if (!originalReader) {
      await expect(review).toBeDisabled();
      await dialog.getByRole('button',{name:'Выделить сравнение'}).click();
      await expect(field).toHaveValue(outdated);
      expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('Второй дешевле');
      await field.pressSequentially('Первый дешевле');
      await expect(field).toHaveValue('Первый дешевле. У него песчаный пляж.');
      await expect(check).toBeDisabled();
    }
    await review.check();
    await field.fill('У второго песчаный пляж.');
    await expect(review).not.toBeChecked();
    await expect(check).toBeDisabled();
    await review.check();
    await check.click();
    await expect(preview).toContainText('песчаный пляж');
    await expect(preview).not.toContainText('дешевле');
    await expect(preview).toContainText('215 000');
    expect(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    await check.click();
    await toggle.click();
    await group.last().locator('[data-trip=inbound]').fill('SU 222');
    await apply.click();
    await expect(review).not.toBeChecked();
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('рейс');
    await toggle.click();
    await group.last().locator('[data-trip=inFee]').fill('2000');
    await apply.click();
    await field.fill('Вариант 2 дешевле.');
    await expect(review).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('Итоги за всех равны.');
    await field.fill('Оба варианта стоят одинаково.');
    await expect(review).toBeEnabled();
    await toggle.click();
    await dialog.getByText('Убрать второй вариант').click();
    await apply.click();
    await expect(review).toBeDisabled();
    await expect(locate).toBeVisible();
    await field.fill('Второй дешевле?');
    await expect(review).toBeEnabled();
    expect(calls.every(([action])=>['session','inbox','conversation'].includes(action))).toBe(true);
    expect(errors).toEqual([]);
  });
}

base('Manager3 checks a restored offer against the current trip after removal',async({page})=>{
  await openInbox(page,390);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), toggle=dialog.locator('.m3in-trip-toggle');
  const check=dialog.locator('.m3in-check'), review=dialog.getByRole('checkbox');
  const first='Один чемодан включён. Всего 211 000 р';
  async function quote(total) {
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'У моря',total);
    await dialog.locator('.m3in-trip-apply').click();
  }
  await quote('211000');
  await field.fill(first);
  await toggle.click();
  await dialog.getByText('Убрать подборку').click();
  await expect(review).toBeDisabled({timeout:1200});
  await quote('211000');
  await expect(dialog.locator('.m3in-warning')).not.toContainText('убрана');
  await expect(review).toBeEnabled();
  await review.check();
  await check.click();
  await expect(dialog.locator('.m3in-answer')).toContainText(first);
  await check.click();
  await quote('215000');
  for (const price of ['211000р','211 тыс.','211 000\nрублей','211 000,00 ₽','211000']) {
    await field.fill(price);
    await expect(review).toBeDisabled();
  }
  await field.fill('211 000,50 ₽');
  await expect(review).toBeEnabled();
  await field.fill('215000 ₽');
  await review.check();
  const trip=dialog.getByLabel('Поездка',{exact:true});
  await trip.selectOption('new');
  await expect(review).toHaveCount(0);
  await expect(dialog).not.toContainText('211');
  await trip.selectOption('0');
  await expect(field).toHaveValue('215000 ₽');
  await expect(check).toBeDisabled();
  await toggle.click();
  await dialog.locator('.m3in-trip-apply').click();
  await expect(review).not.toBeChecked();
  await expect(check).toBeDisabled();
  await page.evaluate(()=>{
    window.prior=document.querySelector('.m3in-warning');
    sessionEvents.dispatchEvent(new Event('change'));
  });
  expect(await page.evaluate(()=>prior.textContent)).toBe('');
});

base('Manager3 quote-only preview refuses a deferred Ghost click and saves the active name',async({page})=>{
  await openInbox(page,390);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), check=dialog.locator('.m3in-check');
  const insert=dialog.getByText('Вставить Ghost');
  await expect(insert).toBeVisible();
  await dialog.locator('.m3in-trip-toggle').click();
  await dialog.locator('[data-trip=people]').fill('2');
  await fillTrip(dialog.locator('fieldset'),'У моря','214000');
  await dialog.locator('.m3in-trip-apply').click();
  await check.click();
  await expect(insert).toBeHidden();
  await insert.evaluate(el=>el.click());
  await check.click();
  await expect(dialog.locator('textarea')).toHaveValue('');
  await dialog.getByText('Назвать',{exact:true}).click();
  await dialog.getByLabel('Название поездки').fill('Май');
  await dialog.getByText('К диалогу').click();
  await page.locator('.m3in-write').click();
  await expect(dialog.locator('.m3in-journey option:checked')).toHaveText('1 · Май');
});

base('Manager3 shared question needs explicit trip selection for late Ghost and forgets it on reread',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {calls,errors}=await openCoreChat(page,gate,{size:3,draft:'Вам подойдёт семейный номер на троих?'});
  const dialog=page.getByRole('dialog'), pick=dialog.getByLabel('Поездка',{exact:true});
  const bind=dialog.locator('.m3in-bind'), insert=dialog.getByText('Вставить Ghost'), field=dialog.locator('textarea');
  try {
    await page.locator('.m3in-write').click();
    await pick.selectOption('new');
  } finally {release()}
  await expect(page.locator('.m3in-ghost')).toContainText('на троих');
  await expect(insert).toBeHidden({timeout:1200});
  await expect(dialog).not.toContainText('на троих');
  await expect(bind).toHaveAttribute('aria-pressed','false');
  await bind.click();
  await insert.click();
  await expect(field).toHaveValue('Вам подойдёт семейный номер на троих?');
  await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
  await bind.click();
  await expect(field).toHaveValue('');
  await bind.click();
  await insert.click();
  await field.fill('Для родителей уточню номер.');
  await bind.click();
  await expect(field).toHaveValue('Для родителей уточню номер.');
  await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
  await bind.click();
  await pick.selectOption('0');
  await expect(insert).toBeHidden();
  await bind.click();
  await expect(insert).toBeVisible();
  await pick.selectOption('1');
  await expect(bind).toHaveAttribute('aria-pressed','true');
  await expect(field).toHaveValue('Для родителей уточню номер.');
  await dialog.getByText('К диалогу').click();
  await page.locator('.m3in-recheck').click();
  await page.locator('.m3in-write').click();
  await expect(bind).toHaveAttribute('aria-pressed','false');
  await expect(field).toHaveValue('Для родителей уточню номер.');
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation','conversation','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 trip quote closes on an updated question from CORE without replacing the manual answer',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {calls,errors}=await openCoreChat(page,gate,{size:3,nextQuestion:'А на неделю позже?'});
  const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), check=dialog.locator('.m3in-check');
  try {
    await page.locator('.m3in-write').click();
    await field.fill('У отеля песчаный пляж.');
    await dialog.locator('.m3in-trip-toggle').click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'У моря','214000');
    await dialog.locator('.m3in-trip-apply').click();
    await check.click();
    await expect(dialog.locator('.m3in-answer')).toContainText('214 000');
  } finally {release();}
  await expect(dialog.locator('.m3in-warning')).toContainText('Диалог изменился');
  await expect(dialog.locator('.m3in-answer')).toBeEmpty();
  await expect(dialog.locator('.m3in-trip-receipt')).toBeEmpty();
  await expect(check).toBeDisabled();
  await expect(field).toHaveValue('У отеля песчаный пляж.');
  await dialog.getByText('К диалогу').click();
  await page.locator('.m3in-recheck').click();
  await page.locator('.m3in-write').click();
  await expect(dialog.locator('.m3in-question')).toHaveText('А на неделю позже?');
  await expect(check).toBeDisabled();
  await expect(field).toHaveValue('У отеля песчаный пляж.');
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation','conversation','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 keeps reviewed prices over time and wipes them on session change',async({page})=>{
  await page.clock.install();
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={messages:[{id:5,conversation_id:1,sender_type:'customer',text:'Что с багажом?'}]};
  });
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), toggle=dialog.locator('.m3in-trip-toggle');
  const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
  await field.fill('Проверил перелёты.');
  await toggle.click();
  await dialog.locator('[data-trip=people]').fill('2');
  const group=dialog.locator('fieldset'), apply=dialog.locator('.m3in-trip-apply');
  const result=dialog.locator('.m3in-trip-result');
  await fillTrip(group,'У моря','от 209000','extra');
  await group.locator('[data-trip=outFee]').fill('0');
  await group.locator('[data-trip=inFee]').fill('100,05');
  await expect(apply).toBeDisabled();
  await expect(result).not.toContainText('₽');
  await group.locator('[data-trip=base]').fill('209000,95');
  await group.locator('[data-trip=back]').fill('2097-05-10');
  await expect(apply).toBeDisabled();
  await expect(result).not.toContainText('₽');
  await group.locator('[data-trip=back]').fill('2097-05-18');
  await expect(result).toContainText('209 101 ₽');
  await expect(apply).toBeEnabled();
  await apply.click();
  await check.click();
  await expect(preview).toContainText('209 101 ₽');
  await page.clock.fastForward(125000);
  await expect(preview).toContainText('209 101 ₽');
  await expect(preview).toContainText('Проверил перелёты.');
  await check.click();
  await expect(field).toHaveValue('Проверил перелёты.');
  await field.fill('Итого 210 000 ₽. Проверил перелёты.');
  await expect(check).toBeDisabled();
  await dialog.locator('.m3in-omit').click();
  await dialog.getByRole('checkbox').check();
  await page.clock.fastForward(125000);
  await expect(dialog.locator('.m3in-kept')).toHaveText('Проверил перелёты.');
  await expect(check).toBeEnabled();
  await dialog.locator('.m3in-back-draft').click();
  await expect(check).toBeDisabled();
  await expect(field).toHaveValue('Итого 210 000 ₽. Проверил перелёты.');
  await field.fill('Проверил перелёты.');
  await toggle.click();
  await dialog.getByText('Убрать подборку').click();
  await expect(check).toBeDisabled();
  await dialog.getByRole('checkbox').check();
  await check.click();
  await expect(preview).toHaveText('Проверил перелёты.');
  await check.click();
  await toggle.click();
  await expect(group.locator('[data-trip=hotel]')).toHaveValue('');
  await group.locator('[data-trip=hotel]').fill('Отель');
  await page.evaluate(()=>{
    window.saved=document.querySelector('[data-trip=hotel]');
    sessionEvents.dispatchEvent(new Event('change'));
  });
  await expect(page.locator('dialog,textarea')).toHaveCount(0);
  expect(await page.evaluate(()=>saved.value)).toBe('');
});

base('Manager3 answer draft rejects expired insertion and preserves edited text for review',async({page})=>{
  await page.clock.install();
  await openInbox(page,390);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const modal=page.getByRole('dialog'), field=modal.getByRole('textbox');
  await modal.getByText('Вставить Ghost').click();
  await field.press('End');
  await field.pressSequentially(' 215000');
  if (!originalReader) {
    await expect(modal.locator('.m3in-check')).toBeDisabled();
    await modal.getByRole('checkbox').check();
  }
  await modal.getByText('Предпросмотр').click();
  await expect(modal.locator('.m3in-answer')).toContainText('215000');
  await page.clock.fastForward(65000);
  await expect(field).toHaveValue('Подсказка для 1 215000');
  if (!originalReader) {
    await expect(modal.getByRole('checkbox')).not.toBeChecked();
    await expect(modal.locator('.m3in-check')).toBeDisabled();
  }
  await expect(modal.locator('.m3in-answer')).toBeEmpty();
  await expect(modal).toContainText('Сверьте');
  await expect(modal.getByText('Вставить Ghost')).toBeHidden();
  await page.keyboard.press('Escape');
  await page.evaluate(()=>{
    window.snapshot={messages:[{id:5,conversation_id:1,sender_type:'customer',text:'А с багажом?'},
      {id:6,conversation_id:1,sender_type:'customer',event_type:'callback',text:'Начать'}]};
  });
  await page.locator('.m3in-recheck').click();
  await page.locator('.m3in-write').click();
  await expect(modal.locator('.m3in-question')).toHaveText('А с багажом?');
  await expect(modal).toContainText('Сверьте');
  await expect(field).toHaveValue('Подсказка для 1 215000');
  await page.evaluate(()=>{document.querySelector('main').hidden=true});
  await expect(page.locator('dialog,textarea')).toHaveCount(0);
  await page.evaluate(()=>{document.querySelector('main').hidden=false});
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  await expect(field).toHaveValue('');
});

base('Manager3 answer draft discards untouched Ghost at expiry even before its timer runs',async({page})=>{
  await openInbox(page,390);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  await page.getByText('Вставить Ghost').click();
  const field=page.locator('textarea');
  await field.fill('Свой вариант');
  await field.fill('Подсказка для 1');
  await page.evaluate(()=>{
    const now=Date.now();
    Date.now=()=>now+70000;
    document.querySelector('.m3in-check').click();
  });
  await expect(page.locator('textarea')).toHaveValue('');
  await expect(page.locator('.m3in-answer')).toBeEmpty();
  await expect(page.getByText('Вставить Ghost')).toBeHidden();
});

base('Manager3 answer draft disappears on disconnect before an explicit CORE reload',async({page})=>{
  const {calls,errors}=await openCoreChat(page,null,{size:3,messageAge:200000});
  await page.locator('.m3in-write').click();
  await page.locator('textarea').fill('Личный черновик');
  await page.evaluate(()=>window.dispatchEvent(new Event('offline')));
  await expect(page.locator('dialog,textarea')).toHaveCount(0);
  await page.locator('.m3in-refresh').click();
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  await expect(page.locator('textarea')).toHaveValue('');
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation','inbox','conversation']);
  expect(errors).toEqual([]);
});

for(const width of [390,430,768,1440]) {
  base('Manager3 locates a change in a fresh Ghost after switching clients and trips at '+width,async({page})=>{
    await page.clock.install();
    await openInbox(page,width);
    const dialog=page.locator('.m3in-compose'), pick=dialog.getByLabel('Поездка',{exact:true});
    const field=dialog.locator('textarea'), idea=dialog.locator('.m3in-idea'), compare=dialog.locator('.m3in-compare');
    const jump=dialog.getByRole('button',{name:'К первому отличию'});
    const prefix='🌴 Подтвердим отель после согласования.\n'.repeat(16)+'Трансфер в ';
    const tail=' от главного входа.\n'+'🚐 Время местное.\n'.repeat(12);
    const answer=prefix+'14:00'+tail, current=prefix+'16:00'+tail;
    const open=async index=>{
      await page.locator('.m3in-row').nth(index).click();
      await page.locator('.m3in-write').click();
    };
    const close=async()=>{
      await dialog.getByText('К диалогу',{exact:true}).click();
      if(width<701) await page.locator('.m3in-back').click();
    };
    await open(0);
    await dialog.getByText('Вставить Ghost').click();
    await field.fill(answer);
    await field.evaluate(e=>e.setSelectionRange(3,13));
    await pick.selectOption('new');
    await field.fill('Для родителей трансфер отдельно.');
    await close();
    await open(1);
    await field.fill('Ответ другому клиенту.');
    await close();
    await page.evaluate(draft=>{
      window.snapshot={current_source_id:6,messages:[{id:6,conversation_id:1,sender_type:'customer',text:'А во сколько трансфер?'}],
        ghost_audit:{state:'ready',draft,viewer_id:2,conversation_id:1,latest_message_id:6,last_tourist_message_id:6,
          expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
    },current.replaceAll('\n','\r\n'));
    await open(0);
    await expect(field).toHaveValue('Для родителей трансфер отдельно.');
    await pick.selectOption('0');
    await expect(compare).toBeHidden();
    await dialog.locator('.m3in-bind').click();
    await expect(idea).toBeEmpty();
    await compare.click();
    await expect(idea).toHaveText(current);
    if (manualComparison) {
      await expect(jump).toHaveCount(0);
      await expect(field).toHaveValue(answer);
      expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([3,13]);
      await page.clock.fastForward(65000);
      await expect(idea).toBeEmpty();
      await expect(field).toHaveValue(answer);
      expect(await page.evaluate(()=>reads)).toEqual([1,2,1]);
      return;
    }
    await expect(idea.locator('mark')).toHaveText('16:00',{timeout:1200});
    await expect(idea.locator('mark')).toBeInViewport();
    await expect(field).toHaveValue(answer);
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([3,13]);
    const stale=await jump.elementHandle();
    await field.evaluate(e=>{e.scrollTop=0});
    await jump.click();
    await expect(field).toBeFocused();
    await expect(field).toBeInViewport();
    expect(await field.evaluate(e=>e.scrollTop)).toBeGreaterThan(0);
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('14:00');
    await expect(field).toHaveValue(answer);
    await page.keyboard.insertText('15:00');
    const edited=prefix+'15:00'+tail;
    await expect(field).toHaveValue(edited);
    await pick.selectOption('1');
    await stale.evaluate(e=>e.click());
    await expect(field).toHaveValue('Для родителей трансфер отдельно.');
    await expect(jump).toBeHidden();
    await pick.selectOption('0');
    await compare.click();
    await page.clock.fastForward(65000);
    await expect(idea).toBeEmpty();
    await expect(jump).toBeHidden();
    await expect(field).toHaveValue(edited);
    expect(await page.evaluate(()=>reads)).toEqual([1,2,1]);
  });
}

base('Manager3 marks a shorter Ghost and a changed space without adding text',async({page})=>{
  await openInbox(page,390);
  const hint='Уточняю время.';
  await page.evaluate(draft=>{
    window.snapshot={current_source_id:6,messages:[{id:6,conversation_id:1,sender_type:'customer',text:'Когда выезд?'}],
      ghost_audit:{state:'ready',draft,viewer_id:2,conversation_id:1,latest_message_id:6,last_tourist_message_id:6,
        expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
  },hint);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea'), idea=dialog.locator('.m3in-idea');
  const mark=idea.locator('mark'), answer=hint+' Напишу после обеда.';
  await field.fill(answer);
  await dialog.locator('.m3in-compare').click();
  expect(await idea.textContent()).toBe(hint);
  if (manualComparison) {
    await expect(field).toHaveValue(answer);
    await field.fill('Уточняю  время.');
    expect(await idea.textContent()).toBe(hint);
    await expect(field).toHaveValue('Уточняю  время.');
    expect(await page.evaluate(()=>reads)).toEqual([1]);
    return;
  }
  await expect(mark).toBeVisible({timeout:1100});
  await expect(mark).toHaveAccessibleName('Конец подсказки');
  await expect(field).toHaveValue(answer);
  await field.fill('Уточняю  время.');
  expect(await idea.textContent()).toBe(hint);
  await expect(mark).toBeVisible();
  await expect(mark).toHaveAccessibleName('Пробел или перенос строки');
  await dialog.locator('.m3in-difference').click();
  expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('  ');
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 comparison survives a repeated presentation of the same CRLF Ghost',async({page})=>{
  await openInbox(page,390);
  // Replay one admitted snapshot at the presentation boundary. The original
  // reader still verifies the synthetic transcript and controls expiration.
  await page.route('**/manager3/reader-core.mjs',route=>route.fulfill({
    path:root+'/manager3/manager3-reader.mjs',contentType:'text/javascript'}));
  await page.route('**/manager3/manager3-reader.mjs',route=>route.fulfill({contentType:'text/javascript',body:`
    export * from './reader-core.mjs';
    import {createManager3Reader as create} from './reader-core.mjs';
    export function createManager3Reader(options) {
      return create({...options,present(view,from) {
        if (view.ghost) window.represent=()=>options.present(view,from);
        options.present(view,from);
      }});
    }`}));
  await page.reload();
  await page.evaluate(()=>{
    window.snapshot={current_source_id:6,messages:[{id:6,conversation_id:1,sender_type:'customer',text:'Когда выезд?'}],
      ghost_audit:{state:'ready',draft:'Добрый день!\r\nВ 16:00',viewer_id:2,conversation_id:1,latest_message_id:6,last_tourist_message_id:6,
        expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
  });
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea'), idea=dialog.locator('.m3in-idea');
  const answer='Добрый день!\nВ 14:00';
  await field.fill(answer);
  await dialog.locator('.m3in-compare').click();
  await expect(idea).toHaveText('Добрый день! В 16:00');
  if (!manualComparison) await expect(idea.locator('mark')).toHaveText('16:00');
  await page.evaluate(()=>represent());
  await expect(idea).toHaveText('Добрый день! В 16:00');
  if (!manualComparison) await expect(idea.locator('mark')).toHaveText('16:00',{timeout:1100});
  await expect(field).toHaveValue(answer);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 answer draft in CORE keeps manual input when Ghost arrives without writing',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {calls,errors}=await openCoreChat(page,gate,{size:3});
  await page.locator('.m3in-write').click();
  const modal=page.getByRole('dialog'), field=modal.getByRole('textbox');
  await field.fill('Проверю условия перелёта');
  release();
  await expect(page.locator('.m3in-ghost')).toContainText('Какие даты?');
  await expect(field).toHaveValue('Проверю условия перелёта');
  await expect(modal.getByText('Вставить Ghost')).toBeHidden();
  const toggle=modal.getByRole('button',{name:'Сверить с Ghost'});
  await toggle.click();
  await expect(modal.locator('.m3in-idea')).toHaveText('Какие даты?');
  await expect(field).toHaveValue('Проверю условия перелёта');
  await modal.locator('.m3in-check').click();
  await expect(modal.locator('.m3in-answer')).toHaveText('Проверю условия перелёта');
  await expect(modal.locator('.m3in-idea')).toBeEmpty();
  await modal.locator('.m3in-check').click();
  await expect(toggle).toHaveAttribute('aria-expanded','false');
  await toggle.click();
  await modal.getByRole('button',{name:'К диалогу',exact:true}).click();
  await page.locator('.m3in-write').click();
  await expect(toggle).toHaveAttribute('aria-expanded','false');
  await expect(field).toHaveValue('Проверю условия перелёта');
  await field.fill('');
  await modal.getByText('Вставить Ghost').click();
  await expect(field).toHaveValue('Какие даты?');
  await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
  await expect(page.locator('dialog,.m3in-ghost,textarea')).toHaveCount(0);
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 inbox renders plain text, Moscow time and only the selected Ghost', async({page})=>{
  await openInbox(page,1160);
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  expect(await page.evaluate(()=>reads)).toEqual([]);
  await page.locator('.m3in-row').first().click();
  await expect(page.locator('.m3in-bubble')).toContainText('02:32');
  await expect(page.locator('.m3in-bubble')).toContainText('<img src=x>');
  await expect(page.locator('img')).toHaveCount(0);
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 1');
  await page.locator('.m3in-row').nth(1).click();
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 2');
  await expect(page.locator('.m3in-chat')).not.toContainText('Подсказка для 1');
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('main')).toHaveText('Просмотр закрыт. Откройте кабинет заново.');
});

base('Manager3 inbox shows only valid UTC instants in Moscow time across month boundaries',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    const times=['2024-02-29T20:59:00Z','2024-02-29T21:00:00Z','2026-02-29T08:30:00Z',
      '2026-04-31T09:30:00Z','2026-12-31T24:00:00Z','2026-12-31 22:10:00',
      '2026-12-31T21:10:00Z','2026-12-31T23:10:00+02:00'];
    window.snapshot={messages:times.map((created_at,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Текст '+i,created_at}))};
  });
  await page.locator('.m3in-row').first().click();
  const stamps=page.locator('.m3in-bubble small');
  await expect(stamps).toHaveCount(8);
  await expect(stamps).toHaveText([
    /29.*фев.*23:59/,/1.*мар.*00:00/,'Клиент','Клиент','Клиент',/Клиент · 31 дек.*2026/,/1.*янв.*00:10/,'Клиент'
  ],{timeout:1000});
  // A legacy DATETIME establishes the stored calendar day only.
  const legacy=stamps.nth(5).locator('time');
  await expect(legacy).toHaveAttribute('datetime','2026-12-31');
  await expect(legacy).not.toContainText(/МСК|\d{1,2}:\d{2}/);
  await expect(page.locator('.m3in-bubble p')).toHaveCount(8);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 inbox avoids duplicate reads on double click and held Enter but allows a new activation',async({page})=>{
  await openInbox(page,1160);
  const item=page.locator('.m3in-row').first();
  const history=page.locator('.m3in-history');
  await item.dblclick();
  await expect(history).toContainText('Вопрос 1');
  expect(await page.evaluate(()=>reads)).toEqual([1]);
  await item.focus();
  await page.keyboard.down('Enter');
  await expect(history).toContainText('Вопрос 1');
  await page.keyboard.down('Enter');
  await page.keyboard.down('Enter');
  await page.keyboard.up('Enter');
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
  await page.keyboard.press('Enter');
  await expect(history).toContainText('Вопрос 1');
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(history).toContainText('Вопрос 1');
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1,1]);
});

base('Manager3 inbox still switches during slow reads and ignores a repeat on the same pending row',async({page})=>{
  await openInbox(page,960);
  const items=page.locator('.m3in-row'),first=items.first();
  await page.evaluate(()=>window.waitForRead=true);
  await first.click();
  await expect(page.locator('.m3in-chat')).toContainText('Загружаем');
  await page.evaluate(()=>window.finishFirst=window.releaseRead);
  await first.press('Enter');
  const search=page.locator('.m3in-search');
  await search.fill('Тур 2');
  await search.fill('');
  await first.click();
  expect(await page.evaluate(()=>reads)).toEqual([1]);
  await items.nth(1).click();
  await page.evaluate(()=>{window.finishSecond=window.releaseRead;window.waitForRead=false;});
  await first.click();
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 1');
  await page.evaluate(()=>{window.snapshot={messages:[]};finishSecond();finishFirst();});
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 1');
  await expect(first).toHaveAttribute('aria-pressed','true');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1,2,1]]);
});

base('Manager3 inbox changes only affected pressed states on selection and refresh',async({page})=>{
  await openInbox(page,960);
  const rows=page.locator('.m3in-row'), selected=page.locator('.m3in-row[aria-pressed=true]');
  await page.locator('.m3in-list').evaluate(list=>{
    window.pressWrites=0;
    new MutationObserver(records=>{window.pressWrites+=records.length;})
      .observe(list,{subtree:true,attributeFilter:['aria-pressed']});
  });
  await rows.first().click();
  await rows.nth(1).click();
  await rows.nth(1).press('Space');
  await expect(selected).toHaveCount(1);
  await expect(selected).toContainText('Гость 2');
  expect(await page.evaluate(()=>pressWrites)).toBe(3);
  await page.evaluate(()=>window.waitForRead=true);
  await page.locator('.m3in-recheck').click();
  await expect(page.locator('.m3in-chat')).toContainText('Загружаем');
  await selected.click();
  await page.evaluate(()=>releaseRead());
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 2');
  expect(await page.evaluate(()=>[pressWrites,reads])).toEqual([3,[1,2,2,2]]);
});

base('Manager3 inbox refreshes just the selected mobile chat and discards stale controls',async({page})=>{
  await openInbox(page,320);
  await page.getByRole('searchbox').fill('Тур 19');
  await page.locator('.m3in-row').click();
  const refresh=page.getByRole('button',{name:'Обновить диалог'});
  await expect(refresh).toBeInViewport({timeout:2000});
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 19');
  await page.evaluate(()=>{window.waitForRead=true;window.rows=[]});
  await refresh.evaluate(node=>{node.click();node.click()});
  await expect(page.locator('.m3in-ghost,.m3in-bubble')).toHaveCount(0);
  await page.evaluate(()=>releaseRead());
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость 19');
  await expect(page.locator('.m3in-search')).toHaveValue('Тур 19');
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  expect(await page.evaluate(()=>reads)).toEqual([19,19]);
  await refresh.click();
  await page.evaluate(()=>{sessionEvents.dispatchEvent(new Event('change'));releaseRead()});
  await expect(page.locator('main')).toHaveText('Просмотр закрыт. Откройте кабинет заново.');
  expect(await page.evaluate(()=>reads)).toEqual([19,19,19]);
});

base('Manager3 inbox slow refresh leaves an active search focused',async({page})=>{
  await openInbox(page,1160);
  await page.locator('.m3in-row').first().click();
  await page.evaluate(()=>window.waitForRead=true);
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  const search=page.getByRole('searchbox');
  await search.fill('Гость 2');
  await page.evaluate(()=>releaseRead());
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость 1');
  await expect(search).toBeFocused({timeout:1000});
  await expect(search).toHaveValue('Гость 2');
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 labels an incoming bot separately from a customer and a button on a bot message',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={
      messages:[
        {id:1,conversation_id:1,sender_type:'customer',text:'Июль'},
        {id:2,conversation_id:1,sender_type:'customer',is_bot:true,text:'Доступны даты'},
        {id:3,conversation_id:1,sender_type:'customer',is_bot:true,service_action:{type:'callback',label:'Даты'}}
      ],
      current_source_id:1,
      ghost_audit:{state:'ready',viewer_id:2,conversation_id:1,latest_message_id:3,
        last_tourist_message_id:1,draft:'Когда в июле?',
        expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}
    };
  });
  await page.locator('.m3in-row').first().click();
  await expect(page.locator('.m3in-bubble small')).toHaveText(['Клиент','Бот','Клиент · Кнопка'],{timeout:1500});
  await expect(page.locator('.m3in-ghost')).toContainText('Когда в июле?');
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 list search ignores unflagged IME input and navigation until commit',async({page})=>{
  await openInbox(page,960);
  const search=page.locator('.m3in-search'),rows=page.locator('.m3in-row');
  await search.fill('Тур 1');
  await search.dispatchEvent('compositionstart');
  await search.evaluate(el=>{el.value='Тур 19';el.dispatchEvent(new InputEvent('input',{bubbles:true}));});
  expect(await rows.count()).toBe(11);
  await search.dispatchEvent('keydown',{key:'ArrowDown'});
  await expect(search).toBeFocused();
  await search.dispatchEvent('compositionend');
  await expect(rows).toHaveText([/Гость 19/]);
  await search.press('ArrowDown');
  await expect(rows.first()).toBeFocused();
  await search.focus();
  await search.evaluate(el=>{el.value='Тур 26';el.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true}));});
  await search.blur();
  await search.press('ArrowDown');
  expect(await rows.allTextContents()).toHaveLength(1);
  await expect(rows.first()).toHaveText(/Гость 26/,{timeout:1000});
  await expect(rows.first()).toBeFocused();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[]]);
});

base('Manager3 dialogue search ignores unflagged IME shortcuts and recovers after blur',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={messages:[{id:1,conversation_id:1,sender_type:'customer',text:'Тур Тур'}]};
  });
  await page.locator('.m3in-row').first().click();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'}),count=page.locator('.m3in-count');
  await input.fill('Тур');
  await input.dispatchEvent('compositionstart');
  await input.dispatchEvent('keydown',{key:'Enter'});
  expect(await count.textContent()).toBe('1 из 2');
  await input.dispatchEvent('keydown',{key:'Escape'});
  await expect(input).toBeFocused();
  await input.evaluate(el=>{el.value='Даты';el.dispatchEvent(new InputEvent('input',{bubbles:true}));});
  expect(await count.textContent()).toBe('1 из 2');
  await input.blur();
  await input.press('Enter');
  expect(await count.textContent()).toBe('Не найдено');
  await input.fill('Тур');
  await expect(count).toHaveText('1 из 2');
  await input.fill('Цена');
  await expect(count).toHaveText('Не найдено');
  await input.press('Escape');
  await expect(input).toHaveCount(0);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 checks the latest customer input before a trailing button when showing Ghost',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={
      messages:[
        {id:1,conversation_id:1,sender_type:'customer',text:'В июне'},
        {id:2,conversation_id:1,sender_type:'customer',text:'Лучше в июле'},
        {id:3,conversation_id:1,sender_type:'customer',service_action:{type:'callback',label:'Даты'}}
      ],
      current_source_id:1,
      ghost_audit:{state:'ready',viewer_id:2,conversation_id:1,latest_message_id:3,
        last_tourist_message_id:1,draft:'В начале июня?',
        expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}
    };
  });
  await page.locator('.m3in-row').first().click();
  const ghost=page.locator('.m3in-ghost');
  await expect(page.locator('.m3in-bubble p')).toHaveText(['В июне','Лучше в июле','Даты']);
  await expect(ghost).toHaveCount(0,{timeout:500});
  await page.evaluate(()=>{
    snapshot.current_source_id=snapshot.ghost_audit.last_tourist_message_id=2;
    snapshot.ghost_audit.draft='В начале июля?';
  });
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(ghost).toContainText('В начале июля?');
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 holds a late Ghost when the question changes behind identical text',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    const created_at=new Date(Date.now()-5000).toISOString().slice(0,19)+'Z';
    const messages=['В июне','В июле'].map((text,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text,created_at}));
    const later={messages:[messages[0],{...messages[1],event_type:'callback'}],current_source_id:1,
      ghost_audit:{state:'ready',viewer_id:2,conversation_id:1,latest_message_id:2,
        last_tourist_message_id:1,draft:'В начале июня?',
        expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
    Object.defineProperty(window,'snapshot',{get:()=>reads.length===1?{messages}:later});
  });
  await page.locator('.m3in-row').first().click();
  const bubbles=page.locator('.m3in-bubble p');
  await expect(bubbles).toHaveText(['В июне','В июле']);
  await expect(page.locator('footer [role=status]')).toHaveText('Диалог изменился');
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  await expect(bubbles).toHaveText(['В июне','В июле']);
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 distinguishes typed text from a matching button label on late Ghost arrival',async({page})=>{
  await openInbox(page,320);
  const label='Нажата кнопка «Нравится»';
  await page.evaluate(label=>{
    const created_at=new Date(Date.now()-5000).toISOString().slice(0,19)+'Z';
    window.snapshot={messages:['Какие даты?',label].map((text,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text,created_at}))};
  },label);
  await page.locator('.m3in-row').first().click();
  const last=page.locator('.m3in-bubble').last(),ghost=page.locator('.m3in-ghost');
  await expect(last.locator('p')).toHaveText(label);
  await expect(last.locator('small')).not.toContainText('Кнопка');
  await page.evaluate(label=>{
    Object.assign(snapshot.messages[1],{text:'',service_action:{type:'callback',label}});
    snapshot.current_source_id=1;
    snapshot.ghost_audit={state:'ready',viewer_id:2,conversation_id:1,latest_message_id:2,
      last_tourist_message_id:1,draft:'Назовите месяц',
      expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')};
  },label);
  await expect(page.locator('footer [role=status]')).toHaveText('Диалог изменился');
  await expect(ghost).toHaveCount(0);
  await expect(last.locator('small')).not.toContainText('Кнопка');
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(last.locator('small')).toContainText('Клиент · Кнопка');
  await expect(last.locator('p')).toHaveText(label);
  await expect(ghost).toContainText('Назовите месяц');
  expect(await last.evaluate(node=>node.scrollWidth<=node.clientWidth)).toBe(true);
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 inbox flags changed history and restores the visible message on explicit refresh',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    const created_at=new Date(Date.now()-5000).toISOString().slice(0,19)+'Z';
    window.snapshot={messages:Array.from({length:50},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Вопрос '+(i+1),created_at}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  const anchor=history.getByText('Вопрос 20',{exact:true});
  await expect(anchor).toHaveCount(1);
  const offset=await anchor.evaluate(node=>{
    node.scrollIntoView({block:'center'});
    node.closest('.m3in-history').focus({preventScroll:true});
    snapshot.messages.shift();
    snapshot.messages.at(-1).text='Новая дата';
    snapshot.current_source_id=50;
    snapshot.ghost_audit={state:'ready',viewer_id:2,conversation_id:1,latest_message_id:50,
      last_tourist_message_id:50,draft:'Ответ на новую дату',
      expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')};
    return node.getBoundingClientRect().top;
  });
  await expect(page.locator('footer [role=status]')).toHaveText('Диалог изменился');
  await expect(history).toBeFocused();
  await expect(history).not.toContainText('Новая дата');
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(history).toContainText('Новая дата');
  await expect(page.locator('.m3in-ghost')).toContainText('Ответ на новую дату');
  await expect(history).toBeFocused();
  expect(Math.abs(await anchor.evaluate(node=>node.getBoundingClientRect().top)-offset)).toBeLessThanOrEqual(1);
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

async function openSlidingTranscript(page,width) {
  await openInbox(page,width);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:40},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Реплика '+(i+1),created_at:'2026-01-01T23:32:00Z'}))};
  });
  const row=page.locator('.m3in-row').first(),history=page.locator('.m3in-history');
  await row.click();
  const old=history.getByText('Реплика 15',{exact:true});
  const before=await old.evaluate(node=>{
    node.scrollIntoView({block:'center'});
    snapshot.messages.splice(0,5);
    for(let id=41;id<=60;id++) snapshot.messages.push({...snapshot.messages[0],id,text:'Реплика '+id});
    return node.getBoundingClientRect().top;
  });
  return {row,history,old,before};
}

base('Manager3 reselecting the current row keeps the reading position and first unread jump',async({page})=>{
  const {row,history,old,before}=await openSlidingTranscript(page,1160);
  await row.press('Enter');
  await expect(history.getByText('Реплика 60',{exact:true})).toHaveCount(1);
  await expect(row).toBeFocused();
  expect(Math.abs(await old.evaluate(node=>node.getBoundingClientRect().top)-before)).toBeLessThanOrEqual(1);
  const jump=page.getByRole('button',{name:'Новые сообщения, к первому добавленному'});
  await expect(jump).toBeInViewport({timeout:1500});
  await page.evaluate(()=>window.waitForRead=true);
  await row.click();
  await expect(history).toHaveCount(0);
  const search=page.locator('.m3in-search');
  await search.fill('Тур 2');
  await page.evaluate(()=>releaseRead());
  await expect(jump).toBeInViewport({timeout:1500});
  await expect(search).toBeFocused();
  await jump.click({timeout:1500});
  await expect(history.getByText('Реплика 41',{exact:true})).toBeInViewport();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1,1,1]]);
});

base('Manager3 refresh keeps the reading position and jumps to the first added reply without extra reads',async({page})=>{
  const {history,old,before}=await openSlidingTranscript(page,320);
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  const first=history.getByText('Реплика 41',{exact:true});
  const last=history.getByText('Реплика 60',{exact:true});
  await expect(last).toHaveCount(1);
  await expect(first).not.toBeInViewport();
  expect(Math.abs(await old.evaluate(node=>node.getBoundingClientRect().top)-before)).toBeLessThanOrEqual(1);
  const jump=page.getByRole('button',{name:'Новые сообщения, к первому добавленному'});
  await expect(jump).toBeInViewport({timeout:1500});
  expect(await page.locator('footer').evaluate(node=>node.scrollWidth<=node.clientWidth)).toBe(true);
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Реплика 60');
  await expect(last).toBeInViewport();
  await page.getByRole('button',{name:'Закрыть поиск'}).click();
  await expect(jump).toBeInViewport({timeout:1500});
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(jump).toBeInViewport({timeout:1500});
  await jump.click();
  await expect(first).toBeInViewport();
  await expect(last).not.toBeInViewport();
  await expect(history).toBeFocused();
  await page.getByRole('button',{name:'Вниз, к последнему сообщению'}).click();
  await expect(last).toBeInViewport();
  await expect(page.locator('.m3in-jump')).toBeHidden();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 refresh keeps the next surviving reply when the loaded window drops the anchor',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={history:{mode:'latest',has_more:true},messages:Array.from({length:200},(_,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text:'Ответ '+(i+1),created_at:'2026-01-01T23:32:00Z'}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  await history.evaluate(node=>{
    node.scrollTop=0;
    snapshot.messages.splice(0,20);
    for(let id=201;id<=220;id++) snapshot.messages.push({...snapshot.messages[0],id,text:'Ответ '+id});
  });
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(history.getByText('Ответ 220')).toHaveCount(1);
  await expect(history.getByText('Ответ 21',{exact:true})).toBeInViewport({timeout:1500});
  await page.getByRole('button',{name:'Новые сообщения, к первому добавленному'}).click({timeout:1500});
  await expect(history.getByText('Ответ 201')).toBeInViewport();
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 refresh finds the first added reply even if the previous last message disappears',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:40},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Реплика '+(i+1),created_at:'2026-01-01T23:32:00Z'}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  const refresh=page.getByRole('button',{name:'Обновить диалог'});
  const jump=page.getByRole('button',{name:'Новые сообщения, к первому добавленному'});
  const reply=id=>history.getByText('Реплика '+id,{exact:true});
  await history.evaluate(node=>{
    node.scrollTop=0;
    snapshot.messages.pop();
    for(let id=43;id<=64;id++) snapshot.messages.push({...snapshot.messages[0],id,text:'Реплика '+id});
  });
  await refresh.click();
  await expect(reply(1)).toBeInViewport();
  await expect(jump).toBeInViewport({timeout:1500});
  await page.evaluate(()=>{snapshot.messages=snapshot.messages.filter(m=>m.id!==43)});
  await refresh.click();
  await expect(reply(43)).toHaveCount(0);
  await expect(jump).toBeInViewport({timeout:1500});
  await jump.click();
  await expect(reply(44)).toBeInViewport();
  await expect(reply(64)).not.toBeInViewport();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 refresh retains overlap beyond an unseen new message boundary',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:40},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Реплика '+(i+1),created_at:'2026-01-01T23:32:00Z'}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  const refresh=page.getByRole('button',{name:'Обновить диалог'});
  await history.evaluate(node=>{
    node.scrollTop=0;
    for(let id=41;id<=80;id++) snapshot.messages.push({...snapshot.messages[0],id,text:'Реплика '+id});
  });
  await refresh.click();
  await expect(page.getByRole('button',{name:'Новые сообщения, к первому добавленному'})).toBeVisible();
  await page.evaluate(()=>{
    snapshot.history={mode:'latest',has_more:true};
    snapshot.messages.splice(0,45);
    for(let id=81;id<=245;id++) snapshot.messages.push({...snapshot.messages[0],id,text:'Реплика '+id});
  });
  await refresh.click();
  await expect(history.getByText('Реплика 46',{exact:true})).toBeInViewport({timeout:1500});
  await expect(page.getByRole('button',{name:'Вниз, к последнему сообщению'})).toBeVisible();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

async function slidePastWholeChat(page) {
  await openInbox(page,320);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:40},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Реплика '+(i+1),created_at:'2026-01-01T23:32:00Z'}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  await expect(history.locator('article')).toHaveCount(40);
  await page.evaluate(()=>{
    snapshot.history={mode:'latest',has_more:true};
    snapshot.messages=Array.from({length:200},(_,i)=>({...snapshot.messages[0],id:i+81,text:'Реплика '+(i+81)}));
  });
  return {history,refresh:page.getByRole('button',{name:'Обновить диалог'}),
    reply:id=>history.getByText('Реплика '+id,{exact:true})};
}

for (const control of ['search','refresh']) {
  base('Manager3 chat resize immediately before '+control+' remembers the bottom',async({page})=>{
    const {history,reply}=await slidePastWholeChat(page);
    await expect(reply(40)).toBeInViewport();
    await page.evaluate(control=>{
      document.querySelector('main').style.height='380px';
      document.querySelector(control==='search'?'.m3in-find-open':'.m3in-recheck').click();
    },control);
    if (control==='search') {
      const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
      await input.fill('Реплика 10');
      await expect(reply(10)).toBeInViewport();
      await input.press('Escape');
    }
    await expect(reply(control==='search'?40:280)).toBeInViewport({timeout:1500});
    await expect.poll(()=>history.evaluate(node=>node.scrollHeight-node.scrollTop-node.clientHeight),
      {timeout:1500}).toBeLessThanOrEqual(2);
    await expect(page.locator('.m3in-jump')).toBeHidden();
    expect(await page.evaluate(()=>reads)).toEqual(control==='search'?[1]:[1,1]);
  });
}

base('Manager3 chat resize follows the last line when earlier messages wrap',async({page})=>{
  await openInbox(page,640);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:20},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Какие варианты на конец июля есть с вылетом из Москвы? '+(i+1)}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  await expect(history.locator('article')).toHaveCount(20);
  const before=await history.evaluate(node=>node.scrollHeight);
  await page.setViewportSize({width:320,height:700});
  await expect.poll(()=>history.evaluate(node=>node.scrollHeight)).toBeGreaterThan(before);
  await expect.poll(()=>history.evaluate(node=>node.scrollHeight-node.scrollTop-node.clientHeight),
    {timeout:1500}).toBeLessThanOrEqual(2);
  await expect(page.locator('.m3in-jump')).toBeHidden();
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 chat resize keeps the latest reply visible until the reader scrolls away',async({page})=>{
  const {history,reply}=await slidePastWholeChat(page);
  const jump=page.locator('.m3in-jump');
  await expect(reply(40)).toBeInViewport();
  await page.setViewportSize({width:320,height:380});
  await expect(reply(40)).toBeInViewport({timeout:1500});
  await expect(jump).toBeHidden();
  await page.setViewportSize({width:640,height:320});
  await expect.poll(()=>history.evaluate(node=>node.scrollHeight-node.scrollTop-node.clientHeight),
    {timeout:1500}).toBeLessThanOrEqual(2);
  await page.setViewportSize({width:320,height:700});
  await expect(jump).toBeHidden();
  await reply(15).evaluate(node=>node.scrollIntoView({block:'center'}));
  await expect(jump).toBeVisible();
  await page.setViewportSize({width:320,height:500});
  await expect(reply(15)).toBeInViewport();
  await expect(jump).toBeVisible();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 chat resize respects a scroll before its event and follows a new jump to the end',async({page})=>{
  const {history,reply}=await slidePastWholeChat(page);
  const jump=page.locator('.m3in-jump');
  await expect(reply(40)).toBeInViewport();
  await history.evaluate(node=>{
    node.scrollTop=0;
    document.querySelector('main').style.height='400px';
  });
  await expect(jump).toBeVisible({timeout:1500});
  await expect(reply(1)).toBeInViewport();
  await jump.click();
  await expect(reply(40)).toBeInViewport();
  await page.locator('main').evaluate(node=>node.style.height='300px');
  await expect(jump).toBeHidden();
  await expect.poll(()=>history.evaluate(node=>node.scrollHeight-node.scrollTop-node.clientHeight),
    {timeout:1500}).toBeLessThanOrEqual(2);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

for(const searching of [false,true]) {
  base('Manager3 refresh resumes at the first addition when only earlier replies survive'+(searching?' during search':''),async({page})=>{
    const {history,refresh,reply}=await slidePastWholeChat(page);
    await reply(25).evaluate(node=>{
      node.closest('article').scrollIntoView({block:'start'});
      node.closest('.m3in-history').scrollTop+=12;
      const earlier=Array.from({length:10},(_,i)=>({...snapshot.messages[0],id:i+1,text:'Реплика '+(i+1)}));
      snapshot.messages=[...earlier,...snapshot.messages.slice(0,190)];
    });
    if(searching) {
      await page.getByRole('button',{name:'Поиск в диалоге'}).click();
      await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Реплика 5');
      await expect(reply(5)).toBeInViewport();
    }
    await refresh.click();
    await expect(reply(81)).toBeInViewport({timeout:1500});
    const offset=await reply(81).evaluate(node=>node.closest('article').getBoundingClientRect().top-
      node.closest('.m3in-history').getBoundingClientRect().top);
    expect(Math.abs(offset)).toBeLessThanOrEqual(1);
    await expect(reply(270)).not.toBeInViewport();
    await expect(history).toBeFocused();
    expect(await searchHit(page)).toBeNull();
    await expect(history).not.toContainText('Прежнее место');
    await page.getByRole('button',{name:'Вниз, к последнему сообщению'}).click({timeout:1500});
    await expect(reply(270)).toBeInViewport();
    expect(await page.evaluate(()=>reads)).toEqual([1,1]);
  });
}

base('Manager3 refresh opens the earliest available reply when the entire reading window has moved',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  await reply(15).evaluate(node=>node.scrollIntoView({block:'center'}));
  await refresh.click();
  await expect(reply(81)).toBeInViewport({timeout:1500});
  await expect(reply(280)).not.toBeInViewport();
  await expect(history).toBeFocused();
  await expect(history.locator('.m3in-info')).toHaveText('Прежнее место чтения недоступно. Показаны последние сообщения.');
  await expect(history.locator('.m3in-info')).toBeInViewport();
  await expect(page.getByRole('region',{name:/Прежнее место чтения/})).toBeFocused();
  await expect(page.getByRole('button',{name:'Вниз, к последнему сообщению'})).toBeVisible();
  const y=await reply(120).evaluate(node=>{
    node.scrollIntoView({block:'center'});
    return node.getBoundingClientRect().top;
  });
  await refresh.click();
  expect(Math.abs(await reply(120).evaluate(node=>node.getBoundingClientRect().top)-y)).toBeLessThanOrEqual(1);
  await expect(history).not.toContainText('Прежнее место');
  await expect(page.locator('footer [role=status]')).toHaveText('Только просмотр');
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 refresh clears the reading notice when the new snapshot is older or empty',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  await history.evaluate(node=>{
    node.scrollTop=0;
    snapshot.history.has_more=false;
  });
  await refresh.click();
  await expect(reply(81)).toBeInViewport();
  await expect(history.locator('.m3in-info')).toHaveCount(1);
  await page.evaluate(()=>{snapshot.messages=snapshot.messages.slice(0,40).map((m,i)=>({...m,id:i+1,text:'Раньше '+i}))});
  await refresh.click();
  await expect(history.getByText('Раньше 39')).toBeInViewport();
  await expect(history).not.toContainText('Прежнее место');
  await expect(page.locator('.m3in-jump')).toBeHidden();
  await history.evaluate(node=>{node.scrollTop=0;snapshot.messages=[]});
  await refresh.click();
  await expect(history).toHaveText('Пока нет сообщений');
  await expect(page.locator('.m3in-jump')).toBeHidden();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1,1]);
});

base('Manager3 refresh keeps the bottom when the entire window changes for a reader at the end',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  await expect(reply(40)).toBeInViewport();
  await refresh.click();
  await expect(reply(280)).toBeInViewport();
  await expect(history).not.toContainText('Прежнее место');
  await expect(page.locator('.m3in-jump')).toBeHidden();
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 refresh during search restores the prior reading position and first unseen reply',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  const top=await reply(15).evaluate(node=>{
    node.scrollIntoView({block:'center'});
    snapshot.messages=snapshot.messages.slice(0,60).map((m,i)=>({...m,id:i+1,text:'Реплика '+(i+1)}));
    return node.getBoundingClientRect().top;
  });
  await refresh.click();
  const jump=page.getByRole('button',{name:'Новые сообщения, к первому добавленному'});
  await expect(jump).toBeVisible();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Реплика 60');
  await expect(reply(60)).toBeInViewport();
  await page.evaluate(()=>{
    snapshot.messages.splice(0,4);
    snapshot.messages.at(-1).text='Уточнение';
  });
  await refresh.click();
  await expect(history).toContainText('Уточнение');
  await expect(history).toBeFocused();
  await expect(page.locator('.m3in-find')).toHaveCount(0);
  expect(await searchHit(page)).toBeNull();
  expect(Math.abs(await reply(15).evaluate(node=>node.getBoundingClientRect().top)-top)).toBeLessThanOrEqual(1);
  await jump.click({timeout:1500});
  await expect(reply(41)).toBeInViewport();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 refresh during search follows the latest reply if search began at the end',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  await expect(reply(40)).toBeInViewport();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Реплика 10');
  await expect(reply(10)).toBeInViewport();
  await refresh.click();
  await expect(reply(280)).toBeInViewport({timeout:1500});
  await expect(history).not.toContainText('Прежнее место');
  await expect(page.locator('.m3in-jump')).toBeHidden();
  expect(await searchHit(page)).toBeNull();
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 refresh after closing search uses the new reading position and new transcript',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  const open=page.getByRole('button',{name:'Поиск в диалоге'});
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await open.click();
  await input.fill('Реплика 10');
  await expect(reply(10)).toBeInViewport();
  await input.press('Escape');
  await reply(15).evaluate(node=>{
    node.scrollIntoView({block:'center'});
    snapshot.messages=snapshot.messages.slice(0,40).map((m,i)=>({...m,id:i+1,text:'Реплика '+(i+1)}));
    snapshot.messages[9].text='Другой текст';
  });
  await refresh.click();
  await expect(reply(15)).toBeInViewport();
  await open.click();
  await expect(input).toHaveValue('');
  await input.fill('Реплика 10');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await input.fill('Другой текст');
  await expect(history.getByText('Другой текст')).toBeInViewport();
  await input.press('Escape');
  await expect(reply(15)).toBeInViewport();
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 refresh during search distinguishes a zero offset and discards a revoked read',async({page})=>{
  const {history,refresh,reply}=await slidePastWholeChat(page);
  const open=page.getByRole('button',{name:'Поиск в диалоге'});
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await history.evaluate(node=>{node.scrollTop=0});
  await open.click();
  await input.fill('Реплика 40');
  await expect(reply(40)).toBeInViewport();
  await refresh.click();
  await expect(reply(81)).toBeInViewport();
  await expect(history).toContainText('Прежнее место чтения недоступно');
  await open.click();
  await expect(input).toHaveValue('');
  await input.fill('Реплика 280');
  await page.evaluate(()=>{window.waitForRead=true});
  await refresh.click();
  await expect(history).toHaveCount(0);
  expect(await searchHit(page)).toBeNull();
  await page.evaluate(()=>{
    sessionEvents.dispatchEvent(new Event('change'));
    releaseRead();
  });
  await expect(page.locator('main')).toHaveText('Просмотр закрыт. Откройте кабинет заново.');
  await expect(page.locator('.m3in-find,.m3in-history,.m3in-jump')).toHaveCount(0);
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 refresh during search keeps the same message after a phone rotates',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:60},(_,i)=>({id:i+1,conversation_id:1,sender_type:'customer',
      text:'Запись '+(i+1)+' '+('Подробности поездки '.repeat(12)),created_at:'2026-01-01T23:32:00Z'}))};
  });
  await page.locator('.m3in-row').first().click();
  const anchor=page.locator('.m3in-history article').nth(35);
  await anchor.evaluate(node=>node.scrollIntoView({block:'start'}));
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Запись 55');
  await page.setViewportSize({width:412,height:712});
  await expect.poll(async()=> (await searchHit(page)).visible,{timeout:1500}).toBe(true);
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(anchor).toBeInViewport({timeout:1500});
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await input.fill('Запись 55');
  await page.setViewportSize({width:712,height:412});
  await expect.poll(async()=> (await searchHit(page)).visible,{timeout:1500}).toBe(true);
  await expect(input).toBeFocused();
  await input.press('Escape');
  await expect(anchor).toBeInViewport({timeout:1500});
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
});

base('Manager3 dialogue search holds the active hit on resize but respects scrolling away',async({page})=>{
  const {history}=await slidePastWholeChat(page);
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await input.fill('Реплика 25');
  expect((await searchHit(page)).visible).toBe(true);
  await history.evaluate(node=>{node.scrollTop=0});
  const settle=()=>page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve()))));
  await settle();
  await page.setViewportSize({width:680,height:360});
  await settle();
  expect((await searchHit(page)).visible).toBe(false);
  expect(await history.evaluate(node=>node.scrollTop)).toBe(0);
  await input.press('Enter');
  expect((await searchHit(page)).visible).toBe(true);
  await page.setViewportSize({width:680,height:210});
  await settle();
  expect((await searchHit(page)).visible).toBe(true);
  await expect(input).toBeFocused();
  await input.fill('Без совпадений');
  await page.setViewportSize({width:320,height:700});
  await settle();
  expect(await searchHit(page)).toBeNull();
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 dialogue search holds a visible multiline hit through keyboard height changes',async({page})=>{
  await openInbox(page,320);
  await page.setViewportSize({width:320,height:300});
  const query='Ш'.repeat(200);
  await page.evaluate(query=>{
    window.snapshot={messages:Array.from({length:25},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:i===12?query:'Вопрос '+i,created_at:'2026-01-01T23:32:00Z'}))};
  },query);
  await page.locator('.m3in-row').first().click();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await input.fill(query);
  const history=page.locator('.m3in-history');
  const top=await history.evaluate(node=>node.scrollTop);
  for (const height of [280,260,290]) {
    await page.setViewportSize({width:320,height});
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve()))));
    expect((await searchHit(page)).visible).toBe(true);
    expect(Math.abs(await history.evaluate(node=>node.scrollTop)-top)).toBeLessThanOrEqual(1);
  }
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 dialogue search respects scrolling away in the same frame as a height change',async({page})=>{
  const {history}=await slidePastWholeChat(page);
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await input.fill('Реплика 25');
  expect((await searchHit(page)).visible).toBe(true);
  await history.evaluate(node=>{
    node.scrollTop=0;
    node.closest('main').style.height='360px';
    return new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(()=>resolve())));
  });
  expect(await history.evaluate(node=>node.scrollTop)).toBe(0);
  expect((await searchHit(page)).visible).toBe(false);
  await input.press('Enter');
  expect((await searchHit(page)).visible).toBe(true);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 refresh never labels edits as new and ignores old jump buttons after a switch',async({page})=>{
  await openInbox(page,960);
  await page.evaluate(()=>{
    window.snapshot={messages:Array.from({length:30},(_,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'Текст '+(i+1),created_at:'2026-01-01T23:32:00Z'}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  await history.evaluate(node=>{node.scrollTop=0;snapshot.messages.at(-1).text='Правка';});
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(history).toContainText('Правка');
  const jump=page.getByRole('button',{name:'Вниз, к последнему сообщению'});
  await expect(jump).toBeInViewport({timeout:1500});
  await expect(page.getByRole('button',{name:'Новые сообщения, к первому добавленному'})).toHaveCount(0);
  await jump.focus();
  await history.evaluate(node=>{node.scrollTop=node.scrollHeight;});
  await expect(jump).toBeHidden();
  await expect(history).toBeFocused();
  await history.evaluate(node=>{node.scrollTop=0;});
  await expect(jump).toBeVisible();
  const stale=await jump.elementHandle();
  await page.evaluate(()=>{window.snapshot=null;});
  await page.locator('.m3in-row').nth(1).click();
  await expect(history).toContainText('Вопрос 2');
  await stale.evaluate(node=>node.click());
  await expect(page.locator('.m3in-jump')).toBeHidden();
  await expect(history).not.toBeFocused();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,2]);
});

base('Manager3 inbox search starts at the first result and keeps unchanged rows during IME input',async({page})=>{
  await openInbox(page,320);
  const list=page.locator('.m3in-list'), search=page.locator('.m3in-search');
  const rows=list.locator('.m3in-row'), previews=list.locator('.m3in-more');
  const first=await rows.first().elementHandle();
  const oldPreview=await previews.first().elementHandle();
  await list.evaluate(el=>el.scrollTop=el.scrollHeight);
  await expect(rows.first()).not.toBeInViewport();
  await search.evaluate(el=>{
    el.value='Тур 1';
    el.dispatchEvent(new InputEvent('input',{isComposing:true}));
  });
  await expect(rows).toHaveCount(26);
  await expect(previews).toHaveCount(26);
  await expect(rows.first()).not.toBeInViewport();
  await search.dispatchEvent('compositionend');
  await expect(rows).toHaveCount(11);
  await expect(previews).toHaveCount(11);
  await expect(rows.first()).toBeInViewport({timeout:1500});
  expect(await first.evaluate(node=>node===document.querySelector('.m3in-row'))).toBe(true);
  await list.evaluate(el=>el.scrollTop=el.scrollHeight);
  await search.dispatchEvent('input');
  await expect(rows.last()).toBeInViewport();
  await search.fill('Тур 19');
  await first.evaluate(node=>node.click());
  await oldPreview.evaluate(node=>node.click());
  await expect(page.locator('dialog')).toHaveCount(0);
  await expect(previews).toHaveCount(1);
  await expect(rows).toHaveText([/Гость 19/]);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[]]);
});

base('Manager3 inbox keyboard moves through visible results without reading chats until Enter',async({page})=>{
  await openInbox(page,1160);
  const search=page.locator('.m3in-search'), items=page.locator('.m3in-row');
  await search.fill('Тур 1');
  await expect(items).toHaveCount(11);
  await search.press('ArrowDown');
  await expect(items.first()).toBeFocused({timeout:800});
  await page.keyboard.press('End');
  await expect(items.last()).toBeFocused();
  await expect(items.last()).toBeInViewport();
  await page.keyboard.press('ArrowDown');
  await expect(items.last()).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(items.nth(9)).toBeFocused();
  await page.keyboard.press('Home');
  await expect(items.first()).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(search).toBeFocused();
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('ArrowDown');
  await expect(items.nth(1)).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(search).toBeFocused();
  await expect(search).toHaveValue('Тур 1');
  await page.keyboard.press('ArrowDown');
  await page.keyboard.press('End');
  await expect(page.locator('.m3in-row[aria-pressed=true]')).toHaveCount(0);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[]]);
  await page.keyboard.press('Enter');
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 19');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[19]]);
});

base('Manager3 inbox keyboard respects composition, modifiers and empty search results',async({page})=>{
  await openInbox(page,320);
  const search=page.locator('.m3in-search');
  await search.fill('Тур 1');
  const down=overrides=>search.evaluate((el,opts)=>el.dispatchEvent(new KeyboardEvent('keydown',
    {key:'ArrowDown',bubbles:true,cancelable:true,...opts})),overrides);
  for(const opts of [{isComposing:true},{keyCode:229},{shiftKey:true},{altKey:true},{ctrlKey:true},{metaKey:true}]) {
    expect(await down(opts)).toBe(true);
    await expect(search).toBeFocused();
  }
  await search.fill('Тур 190');
  expect(await down({})).toBe(true);
  await expect(search).toBeFocused();
  await search.fill('Тур 1');
  await search.press('ArrowDown');
  await expect(page.locator('.m3in-row').first()).toBeFocused({timeout:800});
  await page.keyboard.press('Space');
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 1');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 inbox search applies only committed IME text when changing channels',async({page})=>{
  const channel=await openChannelList(page,960);
  const search=page.locator('.m3in-search');
  await search.fill('Тур 1');
  await search.evaluate(el=>{
    el.value='Тур 19';
    el.dispatchEvent(new InputEvent('input',{isComposing:true}));
  });
  await channel.selectOption('website');
  await expect(page.locator('.m3in-row')).toHaveText(/Гость 13/);
  await expect(search).toHaveValue('Тур 19');
  await search.dispatchEvent('compositionend');
  await expect(page.locator('.m3in-row')).toHaveCount(0);
  await channel.selectOption('telegram');
  await expect(page.locator('.m3in-row')).toHaveText(/Гость 19/);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 inbox search never reuses a row across snapshots or restores a filtered stale control',async({page})=>{
  await openInbox(page,1100);
  const search=page.locator('.m3in-search'),items=page.locator('.m3in-row');
  const old=await items.first().elementHandle();
  await search.fill('Тур 19');
  await items.first().click();
  await search.fill('');
  await old.evaluate(node=>node.click());
  await expect(items.nth(18)).toHaveAttribute('aria-pressed','true');
  await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 19');
  const previous=await items.nth(18).elementHandle();
  await page.evaluate(()=>{rows[18].display_name='Ёлка';rows[18].last_preview_text='Отель';});
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-return')).toContainText('Ёлка');
  await previous.evaluate(node=>node.click());
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  await search.fill('елка');
  await expect(items).toHaveText([/Ёлка/]);
  await expect(page.locator('.m3in-return')).toHaveCount(0);
  await search.fill('Тур 19');
  await expect(items).toHaveCount(0);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[19]]);
});

base('Manager3 smart feed preserves mixed priorities with search and restores a changed mobile list',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    for (const i of [0,2,18]) rows[i].channel='telegram';
    rows[18].priority_reason='unassigned';
    rows[2].priority_reason='unassigned';
    delete rows[9].priority_reason;
  });
  await page.locator('.m3in-refresh').click();
  const channel=page.locator('.m3in-channel');
  await expect(page.locator('.m3in-row')).toHaveCount(26);
  await expect(page.locator('.m3in-filters')).toHaveCount(0);
  await expect(page.locator('.m3in-notice')).toContainText('первые 26');
  const stale=await page.locator('.m3in-row').nth(1).elementHandle();
  await channel.selectOption('telegram');
  await stale.evaluate(node=>node.click());
  const names=page.locator('.m3in-person strong');
  await expect(names).toHaveText(['Гость 1','Гость 3','Гость 19']);
  const search=page.locator('.m3in-search');
  await search.fill('ТУР 1');
  await expect(names).toHaveText(['Гость 1','Гость 19']);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
  await page.locator('.m3in-row').last().click();
  await page.evaluate(()=>rows.reverse());
  await page.locator('.m3in-back').click();
  await expect(page.locator('.m3in-return')).toContainText('Гость 19');
  await page.locator('.m3in-return').click();
  await page.evaluate(()=>Object.assign(rows.find(r=>r.id===19),{priority_reason:'recent',channel:'max'}));
  await page.locator('.m3in-back').click();
  await expect(search).toHaveValue('ТУР 1');
  await expect(channel).toHaveValue('telegram');
  await expect(names).toHaveText(['Гость 1']);
  await expect(page.locator('.m3in-notice')).toContainText('не подходит под фильтр');
  await expect(page.locator('.m3in-ghost,.m3in-return')).toHaveCount(0);
  await search.fill('Тур 19');
  await expect(names).toHaveCount(0);
  await expect(page.locator('.m3in-notice')).toContainText('Ничего не найдено');
  await channel.selectOption('');
  await expect(names).toHaveText(['Гость 19']);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([4,[19,19]]);
});

base('Manager3 smart feed fits one hundred due rows and clears on panel hide',async({page})=>{
  await openInbox(page,710);
  await page.evaluate(()=>{
    window.rows=Array.from({length:100},(_,i)=>({...rows[0],id:i+1}));
  });
  await page.locator('.m3in-refresh').click();
  const items=page.locator('.m3in-row');
  await expect(items).toHaveCount(100,{timeout:1500});
  for (const width of [710,320]) {
    await page.setViewportSize({width,height:568});
    await expect(page.locator('.m3in-filters,.m3in-reason')).toHaveCount(0);
    expect(await items.first().evaluate(b=>b.scrollWidth<=b.clientWidth && b.clientHeight>=44)).toBe(true);
  }
  await page.setViewportSize({width:320,height:320});
  const list=page.locator('.m3in-list');
  expect(await list.evaluate(node=>node.clientHeight)).toBeGreaterThanOrEqual(72);
  await page.evaluate(()=>document.querySelector('main').hidden=true);
  await expect(page.locator('.m3in-row')).toHaveCount(0);
  await expect(page.locator('.m3in-filters')).toHaveCount(0);
  await page.evaluate(()=>document.querySelector('main').hidden=false);
  await expect(items).toHaveCount(100);
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('.m3in-filters')).toHaveCount(0);
});

base('Manager3 ranked inbox ignores a detached click after an invalid snapshot',async({page})=>{
  await openInbox(page,960);
  const old=await page.locator('.m3in-row').first().elementHandle();
  await page.evaluate(()=>rows[1].priority_reason='invalid');
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-search')).toBeDisabled();
  await expect(page.locator('.m3in-filters')).toHaveCount(0);
  await old.evaluate(node=>node.click());
  await page.evaluate(()=>rows[1].priority_reason='recent');
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-row')).toHaveCount(26,{timeout:1500});
  expect(await page.evaluate(()=>reads)).toEqual([]);
});

for (const loading of [true,false]) {
  base('Manager3 ignores a detached back button from a '+(loading?'loading':'ready')+' chat',async({page})=>{
    await openInbox(page,1080);
    const rows=page.locator('.m3in-row'), back=page.locator('.m3in-back');
    await page.evaluate(wait=>window.waitForRead=wait,loading);
    await rows.first().click();
    if (loading) await page.waitForFunction(()=>typeof window.releaseRead==='function');
    else await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 1');
    const old=await back.elementHandle();
    if (loading) await page.evaluate(()=>{
      window.finishFirst=window.releaseRead;
      window.releaseRead=undefined;
    });
    await rows.nth(1).click();
    if (loading) await page.waitForFunction(()=>typeof window.releaseRead==='function');
    else await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 2');
    await old.evaluate(button=>button.click());
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1,2]]);
    if (loading) await page.evaluate(()=>{
      window.finishFirst();
      window.releaseRead();
    });
    await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 2');
    await expect(rows.nth(1)).toHaveAttribute('aria-pressed','true');
    // The current back control is available on mobile.
    await page.setViewportSize({width:390,height:700});
    await expect(back).toBeVisible();
    await back.focus();
    await expect(back).toBeFocused();
    await page.keyboard.press(loading?'Enter':'Space');
    await expect(rows.nth(1)).toBeFocused();
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[1,2]]);
  });
}

base('Manager3 inbox mobile back follows the same row after reorder and explains removal',async({page})=>{
  await openInbox(page,390);
  const search=page.getByRole('searchbox');
  await search.fill('ТУР 1');
  await expect(page.locator('.m3in-row')).toHaveCount(11);
  await page.locator('.m3in-row').last().click();
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость 19');
  await page.evaluate(()=>window.rows=[...rows].reverse());
  await page.locator('.m3in-back').click();
  await expect(search).toHaveValue('ТУР 1');
  await expect(page.locator('.m3in-return')).toContainText('Гость 19');
  await expect(page.locator('.m3in-return')).toBeInViewport();
  await page.locator('.m3in-return').click();
  await page.evaluate(()=>window.rows=rows.filter(row=>row.id!==19));
  await page.locator('.m3in-back').click();
  await expect(page.locator('.m3in-notice')).toContainText('Диалога больше нет');
  await expect(page.locator('main')).not.toContainText('Гость 19');
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  expect(await page.evaluate(()=>reads)).toEqual([19,19]);
});

base('Manager3 inbox ignores late detail after sibling invalidation and clears search', async({page,context})=>{
  await openInbox(page,960);
  const peer=await context.newPage();
  await peer.route('**/*',r=>r.fulfill({contentType:'text/html',body:'<!doctype html><title>peer</title>'}));
  await peer.goto('http://127.0.0.1:4173/peer');
  await page.bringToFront();
  await page.getByRole('searchbox').fill('Гость 24');
  await page.evaluate(()=>window.waitForRead=true);
  await page.locator('.m3in-row').click();
  await page.waitForFunction(()=>typeof window.releaseRead==='function');
  await peer.evaluate(()=>{const c=new BroadcastChannel('anytour.manager.session.v1');c.postMessage(null);c.close()});
  await expect(page.locator('main')).toContainText('Просмотр закрыт');
  await page.evaluate(()=>releaseRead());
  await expect(page.locator('main')).toHaveText('Просмотр закрыт. Откройте кабинет заново.');
  expect(await page.evaluate(()=>reads)).toEqual([24]);
});

base('Manager3 inbox mobile back works before a slow conversation arrives',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>window.waitForRead=true);
  await page.locator('.m3in-row').first().click();
  await page.waitForFunction(()=>typeof window.releaseRead==='function');
  await page.locator('.m3in-back').click({timeout:1800});
  await page.evaluate(()=>window.waitForRead=false);
  await page.locator('.m3in-row').nth(1).click();
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость 2');
  await page.evaluate(()=>releaseRead());
  await expect(page.locator('.m3in-ghost')).toHaveText('Ghost · ПодсказкаК репликеПодсказка для 2');
  expect(await page.evaluate(()=>reads)).toEqual([1,2]);
});

for (const scenario of ['resume','logout','unavailable','timeout','delayed timer','disconnect']) {
  base('Manager3 protected startup waits for focus and handles '+scenario,async({page})=>{
    const calls=[];
    const origin='https://manager.invalid';
    let finish;
    const gate=new Promise(resolve=>{finish=resolve});
    await page.route('**/*',async route=>{
      const url=new URL(route.request().url());
      if(url.origin!==origin)return route.abort();
      if(url.pathname==='/manager3/')return route.fulfill({contentType:'text/html',body:`<!doctype html>
        <meta charset="utf-8"><main></main><script type="module">
          import {startManager3} from '/manager3/manager3-start.mjs';
          document.hasFocus=()=>false;
          window.activate=()=>{document.hasFocus=()=>true;window.dispatchEvent(new Event('focus'))};
          window.events=new EventTarget();
          startManager3(document.querySelector('main'),events);
        </script>`});
      if(/^\/manager3\/manager3-(start|inbox|reader|session|transport)\.mjs$/.test(url.pathname))
        return route.fulfill({path:root+url.pathname,contentType:'text/javascript'});
      if(url.pathname!=='/manager/manager3-read.php')return route.abort();
      const {action}=route.request().postDataJSON();
      calls.push(action);
      if(action==='session' && ['logout','timeout','delayed timer','disconnect'].includes(scenario))await gate;
      const data=action==='session'
        ? {ok:true,actorId:2,csrf:'a'.repeat(48),binding:'b'.repeat(64)}
        : {ok:true,viewer_id:2,has_more:false,conversations:[{id:7,channel:'telegram',
            project_key:'anytour',display_name:'Гость',last_preview_text:'Тур',priority_reason:'recent'}]};
      await route.fulfill({status:scenario==='unavailable'?403:200,headers:{'Cache-Control':'no-store'},
        json:scenario==='unavailable'?{ok:false}:data});
    });
    await page.goto(origin+'/manager3/');
    await expect(page.locator('main')).toContainText('Просмотр приостановлен');
    expect(calls).toEqual([]);
    if (scenario==='delayed timer') {
      await page.evaluate(()=>{
        window.elapsed=0;
        Object.defineProperty(performance,'now',{value:()=>window.elapsed,configurable:true});
      });
    }
    if (scenario==='timeout') await page.clock.install();
    await page.evaluate(()=>{activate();activate()});
    await expect.poll(()=>calls.length).toBeGreaterThan(0);
    if(scenario==='logout') {
      await page.evaluate(()=>events.dispatchEvent(new Event('change')));
      finish();
    }
    if (scenario==='disconnect') {
      await page.evaluate(()=>window.dispatchEvent(new Event('offline')));
      try {
        await expect(page.locator('main')).toContainText('Просмотр закрыт',{timeout:1000});
      } finally { finish(); }
      await page.evaluate(()=>{window.dispatchEvent(new Event('online'));activate()});
    }
    if (scenario==='timeout') {
      await page.clock.fastForward(20000);
      try {
        await expect(page.locator('main')).toContainText('Просмотр закрыт',{timeout:1500});
      } finally { finish(); }
    }
    if (scenario==='delayed timer') {
      await page.evaluate(()=>window.elapsed=20000);
      finish();
    }
    if(scenario!=='resume') {
      await expect(page.locator('main')).toContainText('Просмотр закрыт');
      await expect(page.locator('main a')).toHaveAttribute('href','/manager3/');
      expect(calls).toEqual(['session']);
      return;
    }
    await expect(page.locator('.m3in-row')).toHaveCount(1);
    await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
    await expect(page.locator('main')).not.toContainText('Гость');
    await page.locator('.m3in-refresh').click();
    await expect(page.locator('.m3in-row')).toHaveCount(1);
    expect(calls).toEqual(['session','inbox','inbox']);
  });
}

function corePage(app,origin) {
  return JSON.parse(execFileSync('php',['-r',`
    require 'services/Manager3WorkspaceAssets.php';
    $app=$argv[1];
    $files=['manager3.css','manager3.js','reader.css','reader.js'];
    if($app===''){
      $app=getcwd();
      require 'manager3/workspace.php';
      foreach($files as $name)$urls[$name]=Manager3WorkspaceAssets::href($app,$name,null);
    }else{
      $urls=Manager3WorkspaceAssets::previewUrls($app);
    }
    foreach($files as $name){
      $url=$urls[$name];
      parse_str(parse_url($url,PHP_URL_QUERY),$q);
      $assets[$name]=[$url,Manager3WorkspaceAssets::asset($app,$q['release'],$q['asset'],$q['sha']??'')];
    }
    ob_start();
    manager3Render(...array_map(fn($name)=>$argv[2].$urls[$name],$files));
    echo json_encode(['html'=>ob_get_clean(),'assets'=>$assets],JSON_THROW_ON_ERROR);
  `,app,origin],{cwd:root,encoding:'utf8'}));
}

async function openCoreInbox(page,waitForGhost,{size=50,draft='Какие даты?',messageAge=5000,denyFollowUp=false,question,nextQuestion,inbox,release,shellWait,attachments,prepared=false,ghostId,watch=false,diagnostics=false,smartIdeas,onIdeas,perspective=false,viewReason=false}={}) {
  const origin='https://manager.invalid';
  const {html,assets}=corePage(release?.app??'',origin);
  const files=new Map();
  for(const file of ['manager3.css','manager3.js','reader.css','reader.js']){
    const [href,body]=assets[file];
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
    if(req.url()===origin+'/manager3/')return route.fulfill({
      contentType:'text/html',headers:{'Referrer-Policy':'no-referrer'},body:html});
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
    if (action==='ideas' && onIdeas) await onIdeas(req.postDataJSON());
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
    const json=action==='session'?{ok:true,actorId:2,csrf:'a'.repeat(48),binding:'b'.repeat(64)}
      :action==='ideas' && smartIdeas?{ok:true,viewer_id:2,...smartIdeas}
      :action==='inbox'?{ok:true,viewer_id:2,...(inbox??{conversations:[conversation]})}
      :{ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},messages,
        current_source_id:ready?size:null,ghost_audit:ready?{state:'ready',draft,viewer_id:2,ghost_id:ghostId,
          conversation_id:7,latest_message_id:size,last_tourist_message_id:size,
          expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}:null};
    const headers={'Cache-Control':'no-store'};
    if(watch && action==='session')headers['X-Manager3-Ghost-Watch']='1';
    if(diagnostics && action==='session')headers['X-Manager3-Ghost-Diagnostics']='1';
    if(smartIdeas && action==='session')headers['X-Manager3-Ideas']='1';
    if(smartIdeas?.feeds && action==='session')headers['X-Manager3-Feeds']='1';
    if(perspective && action==='session')headers['X-Manager3-Perspective']='1';
    if(viewReason && action==='session')headers['X-Manager3-Perspective-Reason']='1';
    await route.fulfill({headers,json});
  });
  await page.setViewportSize({width:1080,height:680});
  await page.goto(origin+'/manager3/');
  const count=smartIdeas?.conversations.filter(row=>!row.defer_until && !row.idea?.backlog).length??
    inbox?.conversations.filter(row=>row.next_action!=='review' || row.queue_reason==='attachment').length??1;
  await expect(page.locator('.m3in-row')).toHaveCount(count);
  return {calls,errors,size};
}

// Unlike the original shared page, the ranked feed can include conversations
// outside the ordinary inbox. Updates originate only from this synthetic API.
async function openSmartIdeas(page,width) {
  await page.clock.install();
  const row=(id,display_name,last_preview_text)=>({id,display_name,last_preview_text,
    channel:'telegram',project_key:'anytour',priority_reason:'recent',next_action:'reply',latest_message_id:id});
  const question=row(7,'Гость','Хочу забронировать. Вылет из Казани?');
  const booking={...question,fresh_question:true,idea:{action:'check_booking',reason:'booking',ghost:true,profit:true}};
  const due='2026-12-15T09:30:00Z';
  const task={project_key:'anytour',channel:'max',next_action:'task'};
  const promise={...task,id:8,display_name:'Анна',last_preview_text:'Спасибо',priority_reason:'task_due',
    task_due_at:due,idea:{action:'promise',reason:'overdue',at:due,ghost:false}};
  const restricted={...task,id:9,display_name:'Денис',last_preview_text:'Больше не пишите',
    priority_reason:'recent',idea:{action:'task',reason:'restricted',ghost:false}};
  const smartIdeas={conversations:[booking,promise,restricted]};
  const inbox={conversations:[question,row(10,'Лена','Вылет в выходные?')]};
  const state=await openCoreInbox(page,null,{smartIdeas,inbox,question:question.last_preview_text,
    size:7,messageAge:180000,prepared:true,draft:'Пример личной подсказки'});
  await page.setViewportSize({width,height:800});
  return {...state,rows:page.locator('.m3in-row'),advance:async({sameTurn=false}={})=>{
    const updated=sameTurn?{...booking,idea:{...booking.idea,since:'2026-12-15T10:00:00Z'}}
      :{...booking,latest_message_id:12,last_preview_text:'Вылет только утром',
        idea:{action:'reply',reason:'incoming',ghost:false}};
    const earlier={...row(11,'Катя',sameTurn?'Готова бронировать, вылет из Москвы':'Вылет сегодня, нужна помощь'),
      idea:{action:sameTurn?'check_booking':'reply',reason:sameTurn?'booking':'urgent',ghost:false,since:'2026-12-15T09:55:00Z'}};
    smartIdeas.conversations=sameTurn?[earlier,updated,promise,restricted]:[promise,earlier,updated,restricted];
    await page.clock.fastForward(5100);
  }};
}

for (const width of [320,390,430,768,1440]) {
  base('Manager3 Ideas separates the review backlog and reopens fresh demand at '+width,async({page},testInfo)=>{
    await page.clock.install();
    const row=(id,display_name,last_preview_text)=>({id,display_name,last_preview_text,
      channel:id%2?'telegram':'max',project_key:'anytour',priority_reason:'recent'});
    const review=(id,name,text)=>({...row(id,name,text),next_action:'review',recorded_at:'2026-11-02T08:43:00Z',
      idea:{action:'review',reason:'review',ghost:false,backlog:true}});
    const pending=[review(7,'Гость','Пока думаем.'),review(8,'Марк','24–25 декабря'),
      review(9,'Алиса','?'),review(10,'Лев','Слишком дорого')];
    const booking={...row(13,'Елена','Готовы бронировать. Как оплатить?'),next_action:'reply',
      fresh_question:true,latest_message_id:13,
      idea:{action:'check_booking',reason:'booking',ghost:false,baseline:true,contextual:true}};
    const request={...row(12,'Павел','На двоих из Казани, с 5 по 12 марта. Какие варианты есть?'),
      next_action:'reply',fresh_question:true,latest_message_id:12,
      idea:{action:'prepare_selection',reason:'new_request',ghost:true,profit:true}};
    const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:6,deferred_total:0,backlog_total:4,
      conversations:[booking,request,...pending]};
    const {calls,errors}=await openCoreInbox(page,null,{smartIdeas,question:pending[0].last_preview_text,messageAge:180000});
    await page.setViewportSize({width,height:width>=768?900:844});
    const rows=page.locator('.m3in-row'),search=page.locator('.m3in-search');
    const reviewButton=page.getByRole('button',{name:'На разбор · 4'});
    await expect(rows.locator('strong')).toHaveText(['Елена','Павел']);
    await expect(page.locator('.m3in-page-info')).toContainText('Идей 2');
    await expect(page.locator('.m3in-first')).toContainText('Оценка по переписке');
    await expect(reviewButton).toHaveAttribute('aria-expanded','false');
    await expect(reviewButton).toBeInViewport();
    expect(await reviewButton.evaluate(b=>b.clientHeight>=44 && b.scrollWidth<=b.clientWidth+1)).toBe(true);
    await bounded(page);
    await testInfo.attach('ideas-focus-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await rows.last().press('ArrowDown');
    await expect(reviewButton).toBeFocused();
    await reviewButton.press('Enter');
    await expect(reviewButton).toHaveAttribute('aria-expanded','true');
    await expect(rows).toHaveCount(6);
    await expect(page.locator('.m3in-reply')).toHaveCount(2);
    await expect(rows.nth(2)).not.toContainText(/Долго ждёт|Ответить туристу|ждёт с/);
    await reviewButton.press('ArrowDown');
    await expect(rows.nth(2)).toBeFocused();
    await rows.nth(2).press('ArrowUp');
    await reviewButton.press('Space');
    await expect(rows).toHaveCount(2);
    await search.fill('думаем');
    await expect(rows.locator('strong')).toHaveText(['Гость']);
    await expect(page.locator('.m3in-reply')).toHaveCount(0);
    await search.fill('');
    await expect(rows).toHaveCount(2);
    expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
    smartIdeas.conversations=pending;
    smartIdeas.ideas_total=4;
    await page.clock.fastForward(5100);
    await expect(rows).toHaveCount(0);
    await expect(page.locator('.m3in-first')).toHaveCount(0);
    await expect(page.locator('.m3in-notice')).toContainText('Актуальных идей пока нет');
    await expect(reviewButton).toBeVisible();
    await testInfo.attach('ideas-quiet-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await reviewButton.click();
    await expect(rows).toHaveCount(4);
    await bounded(page);
    await testInfo.attach('ideas-review-'+width,{body:await page.screenshot(),contentType:'image/png'});
    if (width===390) {
      await rows.first().click();
      await expect(page.locator('.m3in-history')).toContainText('Пока думаем.');
      await page.locator('.m3in-back').click();
      await expect(page.locator('.m3in-return')).toContainText('Гость');
      await expect(reviewButton).toHaveAttribute('aria-expanded','true');
      await expect.poll(()=>calls.filter(([action])=>action==='ideas').length).toBe(3);
    }
    await reviewButton.click();
    await expect(rows).toHaveCount(0);
    if (width===768) {
      await expect(page.locator('.m3in-chat')).toContainText('Откройте «На разбор»');
      Object.assign(smartIdeas,{conversations:[],ideas_total:0,backlog_total:0});
      await page.clock.fastForward(5100);
      await expect(reviewButton).toHaveCount(0);
      await expect(page.locator('.m3in-chat')).not.toContainText('На разбор');
      await expect(page.locator('.m3in-notice')).toContainText('Пока нет новых идей');
    }
    smartIdeas.conversations=[{...booking,id:7,display_name:'Гость'},...pending.slice(1)];
    smartIdeas.ideas_total=4;
    smartIdeas.backlog_total=3;
    await page.clock.fastForward(5100);
    await expect(rows.locator('strong')).toHaveText(['Гость']);
    await expect(rows).toContainText('Готовы бронировать');
    await expect(page.locator('.m3in-page-info')).toContainText('Идей 1');
    await expect(page.getByRole('button',{name:'На разбор · 3'})).toHaveAttribute('aria-expanded','false');
    if (width===320) {
      await page.emulateMedia({colorScheme:'dark',reducedMotion:'reduce'});
      await page.setViewportSize({width,height:360});
      await search.fill('дорого');
      const found=page.getByRole('button',{name:'На разбор · 1'});
      await expect(found).toHaveAttribute('aria-expanded','true');
      await expect(rows.locator('strong')).toHaveText(['Лев']);
      await expect(rows).toBeInViewport();
      await expect(page.locator('body')).toHaveCSS('background-color','rgb(33, 33, 33)');
      await bounded(page);
      await testInfo.attach('ideas-search-dark-320',{body:await page.screenshot(),contentType:'image/png'});
      await found.click();
      await expect(rows).toHaveCount(0);
      await search.fill('декабря');
      await expect(rows.locator('strong')).toHaveText(['Марк']);
      await page.setViewportSize({width:844,height:390});
      await expect(rows).toBeInViewport();
      await bounded(page);
    }
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas unanswered reviews stay visible by count and never offer contact',async({page},testInfo)=>{
  // Rendering five viewport sizes can exceed a real polling interval on CI.
  const now=Date.now();
  await page.clock.install({time:now-60000});
  await page.clock.pauseAt(now);
  const departure={id:1,display_name:'Олег',channel:'telegram',project_key:'anytour',priority_reason:'recent',
    next_action:'reply',last_preview_text:'Есть вылет завтра?',fresh_question:true,latest_message_id:20,
    idea:{action:'prepare_selection',reason:'urgent',ghost:false,departure_soon:true}};
  const review=(id,name,text,unanswered)=>({...departure,id,display_name:name,last_preview_text:text,
    channel:id%2?'max':'telegram',next_action:'review',fresh_question:undefined,latest_message_id:undefined,
    idea:{action:'review',reason:'review',ghost:false,backlog:true,...(unanswered?{unanswered:true}:{})}});
  const check=review(2,'Анна','Уже купили, спасибо');
  const pending=[review(3,'Павел','Пока думаем',true),review(4,'Гость','24 декабря',true)];
  const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:4,deferred_total:0,backlog_total:3,
    conversations:[departure,check,...pending]};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas});
  const rows=page.locator('.m3in-row'),jump=page.locator('.m3in-review-jump');
  const all=page.locator('.m3in-review-toggle'),pendingOnly=page.locator('.m3in-unanswered');
  await expect(rows).toContainText('Вылет в ближайшие 3 дня');
  await expect(page.locator('.m3in-first .m3in-start button')).toHaveText(['Открыть переписку']);
  await expect(jump).toHaveText('На разбор · 3 Без ответа · 2');
  await expect(all).toHaveText('На разбор · 3');
  await expect(pendingOnly).toHaveText('Без ответа · 2');
  await jump.click();
  await expect(pendingOnly).toBeFocused();
  await expect(pendingOnly).toHaveAttribute('aria-pressed','true');
  await expect(page.locator('.m3in-first')).toContainText('Павел');
  await expect(rows.locator('strong')).toHaveText(['Олег','Павел','Гость']);
  await expect(rows.nth(1)).toContainText('Без ответа');
  await expect(page.locator('.m3in-reply,.m3in-ready,.m3in-decide')).toHaveCount(0);
  for (const width of [1440,768,430,390,320]) {
    await page.setViewportSize({width,height:780});
    await bounded(page);
    for (const button of [all,jump,pendingOnly]) {
      expect(await button.evaluate(b=>b.offsetHeight>=44 && b.scrollWidth<=b.clientWidth+1)).toBe(true);
    }
    if (width===390) await testInfo.attach('unanswered-390',{body:await page.screenshot(),contentType:'image/png'});
  }
  await pendingOnly.press('ArrowDown');
  await expect(rows.nth(1)).toBeFocused();
  await all.click();
  await expect(rows.locator('strong')).toHaveText(['Олег','Анна','Павел','Гость']);
  await all.click();
  await expect(rows).toHaveCount(1);
  await pendingOnly.click();
  await expect(rows).toHaveCount(3);
  const search=page.locator('.m3in-search');
  await search.fill('Анна');
  await expect(rows.locator('strong')).toHaveText(['Анна']);
  await expect(jump).toHaveCount(0);
  await search.fill('');
  await page.locator('.m3in-channel').selectOption('max');
  await expect(jump).toHaveText('На разбор · 1 Без ответа · 1');
  await expect(rows.locator('strong')).toHaveText(['Павел']);
  await page.locator('.m3in-channel').selectOption('');
  await jump.click();
  smartIdeas.conversations=[departure,check];
  smartIdeas.ideas_total=2;
  smartIdeas.backlog_total=1;
  await page.clock.fastForward(5100);
  await expect(jump).toHaveCount(0);
  await expect(rows.locator('strong')).toHaveText(['Олег','Анна']);
  await expect(all).toBeFocused();
  expect(calls.map(x=>x[0])).toEqual(['session','ideas','ideas']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas counts unanswered reviews only on the current page and jumps past active rows',async({page})=>{
  await page.clock.install();
  const conversations=Array.from({length:100},(_,i)=>({id:i+1,display_name:'Гость '+(i+1),
    channel:'max',project_key:'anytour',priority_reason:'recent',next_action:i<80?'reply':'review',
    idea:i<80 ? {action:'reply',reason:'incoming',ghost:false}
      : {action:'review',reason:'review',ghost:false,backlog:true,...(i>=88?{unanswered:true}:{})}}));
  const smartIdeas={ideas_page:1,ideas_pages:2,ideas_total:120,deferred_total:0,backlog_total:40,
    has_more:true,conversations};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas});
  await page.setViewportSize({width:320,height:640});
  const jump=page.locator('.m3in-review-jump');
  await expect(jump).toHaveText('На разбор на странице · 20 Без ответа · 12');
  await expect(page.locator('.m3in-review-toggle')).not.toBeInViewport();
  await jump.click();
  await expect(page.locator('.m3in-row')).toHaveCount(92);
  const first=page.locator('.m3in-row').nth(80);
  await expect(first).toContainText('Гость 89');
  await expect(first).toBeInViewport();
  await bounded(page);
  expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas delivery checks overlap unanswered work without drafts or contact actions',async({page},testInfo)=>{
  await page.clock.install();
  const review=(id,name,flags={})=>({id,display_name:name,channel:id===9?'max':'telegram',project_key:'anytour',
    priority_reason:'recent',next_action:'review',last_preview_text:'Проверка переписки',
    idea:{action:'review',reason:'review',ghost:false,backlog:true,...(flags.pending?{unanswered:true}:{})},
    ...(flags.delivery?{delivery_check:true}:{})});
  const one=review(7,'Гость',{delivery:true}),both=review(8,'Анна',{pending:true,delivery:true});
  const pending=review(9,'Елена',{pending:true}),other=review(10,'Олег');
  const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:4,deferred_total:0,backlog_total:4,
    conversations:[one,both,pending,other]};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas,prepared:true,draft:'Черновик для проверки'});
  const rows=page.locator('.m3in-row'),all=page.locator('.m3in-review-toggle');
  const jump=page.locator('.m3in-delivery-jump'),wait=page.locator('.m3in-review-jump');
  await expect(page.locator('.m3in-review-total')).toHaveText('На разбор · 4');
  await expect(jump).toHaveText('Ошибки доставки · 2');
  await expect(wait).toHaveText('Без ответа · 2');
  await jump.click();
  await expect(all).toBeFocused();
  await expect(jump).toHaveAttribute('aria-pressed','true');
  await expect(page.locator('.m3in-review button:visible')).toHaveCount(1);
  await expect(rows.locator('strong')).toHaveText(['Гость','Анна']);
  await expect(rows.first()).toContainText('Проверить доставку');
  await expect(rows.first()).toContainText('После ошибки нет ответа в чате');
  await expect(page.locator('.m3in-first .m3in-start button')).toHaveText(['Открыть переписку']);
  const shortcuts=page.locator('.m3in-ghost,.m3in-reply,.m3in-ready,.m3in-decide,.m3in-compose,.m3in-has-draft');
  await expect(shortcuts).toHaveCount(0);
  for (const width of [1440,768,430,390,320]) {
    await page.setViewportSize({width,height:780});
    await page.emulateMedia({colorScheme:width===430?'dark':'light',reducedMotion:'reduce'});
    await bounded(page);
    for (const button of [all,jump,wait]) {
      expect(await button.evaluate(b=>b.offsetHeight>=44 && b.scrollWidth<=b.clientWidth+1)).toBe(true);
    }
    if ([1440,390,320,430].includes(width)) await testInfo.attach('delivery-'+width,
      {body:await page.screenshot(),contentType:'image/png'});
  }
  await wait.click();
  await expect(rows.locator('strong')).toHaveText(['Анна','Елена']);
  await jump.click();
  await expect(rows.locator('strong')).toHaveText(['Гость','Анна']);
  await all.click();
  await expect(rows).toHaveCount(4);
  await page.locator('.m3in-search').fill('Гость');
  await expect(wait).toHaveCount(0);
  await expect(jump).toHaveText('На разбор · 1 Ошибки доставки · 1');
  await page.locator('.m3in-search').fill('');
  await jump.click();
  await all.press('ArrowDown');
  await expect(rows.first()).toBeFocused();
  await rows.first().press('Enter');
  await expect(page.locator('.m3in-footer')).toContainText('Только просмотр');
  await expect(page.locator('.m3in-history')).toContainText('Сообщение 49');
  await expect(shortcuts).toHaveCount(0);
  await page.getByRole('button',{name:'Обновить диалог'}).click();
  await expect(page.locator('.m3in-footer')).toContainText('Только просмотр');
  await expect(shortcuts).toHaveCount(0);
  await page.locator('.m3in-back').click();
  await expect(rows.locator('strong')).toHaveText(['Гость','Анна']);
  await expect(jump).toHaveAttribute('aria-pressed','true');
  await expect.poll(()=>calls.filter(([action])=>action==='ideas').length).toBeGreaterThan(1);
  await jump.click();
  smartIdeas.conversations=[review(7,'Гость'),review(8,'Анна',{pending:true}),pending,other];
  await page.clock.fastForward(5100);
  await expect(jump).toHaveCount(0);
  await expect(all).toBeFocused();
  await expect(wait).toHaveText('На разбор · 4 Без ответа · 2');
  await expect(rows).toHaveCount(4);
  expect(calls.filter(([action])=>!['session','ideas','conversation'].includes(action))).toEqual([]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas delivery checks stay read-only from quick view, card and across a tab switch',async({page})=>{
  await page.clock.install();
  const entry={id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',priority_reason:'recent',
    next_action:'review',last_preview_text:'Проверка',recorded_at:'2026-12-29T05:30:00Z',delivery_check:true,
    idea:{action:'review',reason:'review',ghost:false,backlog:true}};
  const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:1,deferred_total:0,backlog_total:1,conversations:[entry]};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas,prepared:true,draft:'Черновик для проверки'});
  const jump=page.locator('.m3in-delivery-jump'),row=page.locator('.m3in-row');
  await expect(jump).toHaveText('На разбор · 1 Ошибки доставки · 1');
  await jump.click();
  const forbidden=page.locator('.m3in-ghost,.m3in-reply,.m3in-ready,.m3in-decide,.m3in-compose,textarea,.m3in-resume');
  await expect(row).not.toContainText('МСК');
  await expect(page.locator('.m3in-first')).not.toContainText('МСК');
  await page.locator('.m3in-first .m3in-primary').click();
  await expect(page.locator('.m3in-footer')).toContainText('Только просмотр');
  await expect(forbidden).toHaveCount(0);
  await page.locator('.m3in-back').click();
  await page.setViewportSize({width:390,height:720});
  await expect(row).toBeInViewport();
  const touch={pointerType:'touch',pointerId:42,isPrimary:true,button:0,clientX:80,clientY:120};
  await row.dispatchEvent('pointerdown',touch);
  await page.clock.fastForward(600);
  await row.dispatchEvent('pointerup',touch);
  const sheet=page.locator('.m3in-sheet');
  await expect(sheet.locator('button')).toHaveText(['Закрыть','Открыть диалог']);
  await expect(sheet).not.toContainText('МСК');
  await sheet.locator('.m3in-enter').click();
  await expect(page.locator('.m3in-footer')).toContainText('Только просмотр');
  await page.locator('.m3in-history').press('Space');
  await page.keyboard.press('Enter');
  await expect(forbidden).toHaveCount(0);
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(jump).toHaveCount(0);
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  await expect(page.locator('.m3in-footer')).toContainText('Только просмотр');
  await expect(forbidden).toHaveCount(0);
  expect(calls.filter(([action])=>!['session','ideas','inbox','conversation'].includes(action))).toEqual([]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas delivery checks jump to the loaded subset across a long page',async({page},testInfo)=>{
  const now=Date.now();
  await page.clock.install({time:now-60000});
  await page.clock.pauseAt(now);
  const conversations=Array.from({length:100},(_,i)=>({id:i+1,display_name:'Гость '+(i+1),
    channel:'max',project_key:'anytour',priority_reason:'recent',next_action:i<80?'reply':'review',
    ...(i>=98?{delivery_check:true}:{}),
    idea:i<80 ? {action:'reply',reason:'incoming',ghost:false}
      : {action:'review',reason:'review',ghost:false,backlog:true,...(i>=88?{unanswered:true}:{})}}));
  const smartIdeas={ideas_page:1,ideas_pages:2,ideas_total:120,deferred_total:0,backlog_total:40,
    has_more:true,conversations};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas});
  await page.setViewportSize({width:320,height:640});
  const jump=page.locator('.m3in-delivery-jump'),rows=page.locator('.m3in-row');
  await expect(page.locator('.m3in-review-total')).toHaveText('На разбор на странице · 20');
  await expect(jump).toHaveText('Ошибки доставки · 2');
  await expect(page.locator('.m3in-review-toggle')).not.toBeInViewport();
  await jump.click();
  await expect(rows).toHaveCount(82);
  await expect(rows.nth(80)).toContainText('Гость 99');
  await expect(rows.nth(80)).toBeInViewport();
  await testInfo.attach('delivery-page-320',{body:await page.screenshot(),contentType:'image/png'});
  await bounded(page);
  await page.locator('.m3in-review-jump').click();
  await expect(rows).toHaveCount(92);
  await expect(rows.nth(80)).toContainText('Гость 89');
  await expect(rows.nth(80)).toBeInViewport();
  expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
  expect(errors).toEqual([]);
});

const perspectiveName='Посмотреть глазами менеджера';
function perspectiveRow(id,display_name) {
  return {id,display_name,project_key:'anytour',channel:id%2?'telegram':'max',
    priority_reason:'recent',next_action:'reply',latest_message_id:id,
    fresh_question:true,last_preview_text:'Как забронировать тур на двоих?',
    idea:{action:'check_booking',reason:'booking',ghost:true,profit:true}};
}

base('Manager3 five feeds separate offer checks and filter unassigned replies across refresh',async({page})=>{
  const assigned={...perspectiveRow(1,'Ирина'),idea_lane:'both'};
  const waiting={id:2,display_name:'Ольга',project_key:'anytour',channel:'max',priority_reason:'unassigned',
    idea_lane:'urgent',next_action:'assign',last_preview_text:'Есть варианты в апреле?',
    idea:{action:'assign',reason:'new_request',ghost:false,since:new Date(Date.now()-90000000).toISOString().slice(0,19)+'Z'}};
  const quote={id:3,display_name:'Вера',channel:'telegram',project_key:'anytour',priority_reason:'recent',
    next_action:'review',idea_lane:'both',offer_review_reason:'quoted',last_preview_text:'Два варианта',
    idea:{action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-22T13:00:00Z'}};
  const conflict={...quote,id:4,display_name:'Лидия',offer_review_reason:'mismatch_soon',
    idea:{action:'check_offer',reason:'review',ghost:false,date_conflict:true}};
  const smartIdeas={feeds:{},conversations:[assigned,waiting,quote,conflict]};
  const onIdeas=({feed})=>{
    const sale=[quote,assigned,conflict], urgent=[assigned,waiting,conflict,quote];
    const group={all:[...sale,waiting],urgent,sale}[feed];
    Object.assign(smartIdeas,{feeds:{selected:feed,all:4,sale:3,urgent:4,review:0,watch:0},
      ideas_page:1,ideas_pages:1,ideas_total:group.length,deferred_total:0,backlog_total:0,
      conversations:group,observations:[],has_more:false});
  };
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas,onIdeas});
  const names=page.locator('.m3in-entry .m3in-person strong'), filter=page.locator('.m3in-unowned');
  const select=key=>page.locator('.m3in-feeds button[data-feed='+key+']').click();
  await expect(names).toHaveText(['Вера','Ирина','Лидия','Ольга']);
  await expect(page.locator('.m3in-urgent-jump')).toHaveCount(2);
  await expect(page.locator('.m3in-urgent')).toContainText('Без менеджера · 1');
  await select('urgent');
  await expect(page.locator('.m3in-lane')).toHaveText(['Требуют ответа','Проверить подборки']);
  await expect(filter).toContainText('Без менеджера · 1');
  await expect(filter).toContainText('Сутки и дольше · 1');
  await expect(page.locator('.m3in-entry').nth(2)).toContainText('Сверить дату вылета');
  await expect(page.locator('.m3in-entry').nth(2)).toContainText('По запросу до вылета не больше 3 дней');
  await expect(page.locator('.m3in-entry').nth(3)).toContainText('В подборке вылет в ближайшие 3 дня');
  for (const width of [320,390,430,768,1440]) {
    await page.setViewportSize({width,height:width===320?568:844});
    const box=await filter.boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(44);
    expect(await filter.evaluate(b=>b.scrollWidth<=b.clientWidth && b.getBoundingClientRect().right<=innerWidth)).toBe(true);
  }
  await filter.press('Enter');
  await expect(filter).toHaveAttribute('aria-pressed','true');
  await expect(names).toHaveText(['Ольга']);
  await page.locator('.m3in-refresh').click();
  await expect(names).toHaveText(['Ольга']);
  Object.assign(waiting,{...perspectiveRow(2,'Ольга'),idea_lane:'urgent'});
  await page.locator('.m3in-refresh').click();
  await expect(filter).toBeHidden();
  await expect(names).toHaveText(['Ирина','Ольга','Лидия','Вера']);
  await select('sale');
  await expect(names).toHaveText(['Вера','Ирина','Лидия']);
  expect(calls.every(([name])=>['session','ideas'].includes(name))).toBe(true);
  expect(errors).toEqual([]);
});

base('Manager3 five feeds keep both server streams in place across a page boundary',async({page})=>{
  const batch=(start,n,idea_lane)=>Array.from({length:n},(_,i)=>({
    ...perspectiveRow(start+i,'Карточка '+(start+i)),idea_lane
  }));
  const twoPages=[...batch(100,50,'sale'),...batch(200,50,'urgent'),...batch(150,20,'sale')];
  const smartIdeas={feeds:{selected:'all',all:120,urgent:50,sale:70,watch:0,review:0},
    observations:[],ideas_pages:2,ideas_total:120,deferred_total:0,conversations:twoPages.slice(0,100)};
  const onIdeas=({page=1})=>Object.assign(smartIdeas,{ideas_page:page,has_more:page===1,
    ideas_revision:(page===1?'a':'b').repeat(64),ideas_previous_revision:page>1?'a'.repeat(64):undefined,
    conversations:twoPages.slice((page-1)*100,page*100)});
  const {errors}=await openCoreInbox(page,null,{smartIdeas,onIdeas});
  const names=page.locator('.m3in-entry .m3in-person strong');
  await expect(names).toHaveCount(100);
  await page.locator('.m3in-load-more').scrollIntoViewIfNeeded();
  await expect(names).toHaveCount(120);
  expect(await names.allTextContents()).toEqual(twoPages.map(row=>row.display_name));
  await expect(page.locator('.m3in-lane')).toHaveText(['Продажи','Требуют ответа','Продажи']);
  expect(errors).toEqual([]);
});

base('Manager3 five feeds preserve a loaded prefix and remaining work after 43 sales',async({page},testInfo)=>{
  const sales=Array.from({length:43},(_,i)=>({...perspectiveRow(10+i,i?'Турист '+i:'Вера'),idea_lane:i?'sale':'both'}));
  const urgent=Array.from({length:57},(_,i)=>({...perspectiveRow(100+i,'Запрос '+(i+1)),idea_lane:'urgent',
    idea:{action:'reply',reason:'waiting',ghost:false}}));
  const review={id:300,display_name:'Анна',channel:'max',project_key:'anytour',priority_reason:'recent',
    next_action:'review',last_preview_text:'Пока думаем.',idea:{action:'review',reason:'review',ghost:false,backlog:true}};
  const observation={id:400,channel:'max',at:new Date(Date.now()-60000).toISOString().replace(/\.\d{3}Z$/,'Z')};
  const smartIdeas={feeds:{},conversations:[...sales,...urgent]},requests=[];
  const onIdeas=({feed,page=1})=>{
    requests.push([feed,page]);
    const groups={all:[...sales,...urgent,observation],urgent:[...sales.slice(0,1),...urgent],
      sale:sales,watch:[observation],review:[review]};
    const feeds={selected:feed,...Object.fromEntries(Object.entries(groups).map(([key,rows])=>[key,rows.length]))};
    const total=feeds[feed],rows=groups[feed].slice((page-1)*100,page*100);
    Object.assign(smartIdeas,{feeds,ideas_page:page,ideas_pages:Math.max(1,Math.ceil(total/100)),
      ideas_total:total,backlog_total:feed==='review'?total:0,deferred_total:0,has_more:total>page*100,
      ideas_revision:(page===1?'a':'b').repeat(64),ideas_previous_revision:page>1?'a'.repeat(64):undefined,
      conversations:rows.filter(row=>row!==observation),observations:rows.filter(row=>row===observation)});
  };
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas,onIdeas});
  await page.setViewportSize({width:390,height:844});
  await page.emulateMedia({colorScheme:'light',reducedMotion:'reduce'});
  const button=key=>page.locator('.m3in-feeds button[data-feed='+key+']');
  const select=async key=>{
    await button(key).click();
    await expect(button(key)).toHaveAttribute('aria-pressed','true');
  };
  const entries=page.locator('.m3in-entry'),dual=entries.filter({hasText:'Вера'});
  const observed=entries.filter({hasText:'Диалог №400'}),reload=page.locator('.m3in-refresh');
  const checkCounts=async counts=>{
    for (const [key,label] of Object.entries({all:'Общая',urgent:'Срочно',sale:'Продажи',watch:'Ищут сами',review:'На разбор'})) {
      await expect(button(key)).toContainText(label);
      await expect(button(key).locator('b')).toHaveText(String(counts[key]));
    }
  };
  await checkCounts({all:101,urgent:58,sale:43,watch:1,review:1});
  await expect(button('all')).toHaveAttribute('aria-pressed','true');
  await expect(entries).toHaveCount(100);
  await expect(dual).toHaveCount(1);
  await bounded(page);
  await page.screenshot({path:testInfo.outputPath('feeds-390.png')});
  await page.locator('.m3in-load-more').scrollIntoViewIfNeeded();
  await expect(entries).toHaveCount(101);
  await expect(observed).toHaveCount(1);
  await expect(dual).toHaveCount(1);
  expect(requests.slice(-2)).toEqual([['all',1],['all',2]]);
  const length=requests.length;
  await reload.click();
  await expect.poll(()=>requests.slice(length,length+2)).toEqual([['all',1],['all',2]]);
  await expect(reload).not.toHaveAttribute('aria-busy','true');
  await expect(entries).toHaveCount(101);
  await expect(observed).toHaveCount(1);
  await select('urgent');
  await expect(entries).toHaveCount(58);
  await expect(dual).toHaveCount(1);
  await select('sale');
  await expect(entries).toHaveCount(43);
  await expect(dual).toHaveCount(1);
  sales.length=0;
  await reload.click();
  await checkCounts({all:58,urgent:57,sale:0,watch:1,review:1});
  await expect(entries).toHaveCount(0);
  await expect(page.locator('.m3in-notice')).toContainText('Продаж пока нет');
  await select('watch');
  await expect(observed).toHaveCount(1);
  await expect(observed.locator('.m3in-reply,.m3in-review-action,a')).toHaveCount(0);
  await observed.locator('.m3in-row').click();
  const preview=page.locator('.m3in-sheet');
  await expect(preview).toContainText('продолжил поиск с ботом');
  await expect(preview.locator('button:not(.m3in-close),a')).toHaveCount(0);
  await preview.locator('.m3in-close').click();
  await select('review');
  await expect(entries).toHaveCount(1);
  await expect(entries).toContainText('Анна');
  await select('all');
  await expect(entries).toHaveCount(58);
  await expect(dual).toHaveCount(0);
  await expect(observed).toHaveCount(1);
  await expect(page.locator('.m3in-load-more')).toBeHidden();
  await bounded(page);
  expect(calls.every(([action])=>['session','ideas'].includes(action))).toBe(true);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas counts sales once and repopulates after the last sale',async({page})=>{
  await page.clock.install();
  const sales=Array.from({length:42},(_,i)=>({...perspectiveRow(10+i,'Турист '+i),idea_lane:i?'sale':'both'}));
  const urgent=[1,2,3].map(id=>({...perspectiveRow(id,'Запрос '+id),idea_lane:'urgent',
    idea:{action:'reply',reason:'waiting',ghost:false}}));
  const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:45,deferred_total:0,backlog_total:0,
    conversations:[...sales,...urgent]};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas});
  const info=page.locator('.m3in-page-info'),notice=page.locator('.m3in-notice');
  await expect(info).toContainText('Продаж 42');
  await expect(page.locator('.m3in-urgent')).toContainText('Срочные ответы · 4');
  await page.locator('.m3in-search').fill('Запрос');
  await expect(info).not.toContainText('Продаж');
  await expect(notice).not.toContainText('Продаж пока нет');
  await page.locator('.m3in-search').fill('');
  Object.assign(smartIdeas,{ideas_total:3,conversations:urgent});
  await page.clock.fastForward(5100);
  await expect(info).toContainText('Продаж 0');
  await expect(notice).toContainText('Продаж пока нет');
  await expect(page.locator('.m3in-urgent')).toContainText('Срочные ответы · 3');
  Object.assign(smartIdeas,{ideas_total:0,conversations:[]});
  await page.clock.fastForward(5100);
  await expect(notice).toContainText('автоматически');
  await expect(page.locator('.m3in-row')).toHaveCount(0);
  Object.assign(smartIdeas,{ideas_total:1,conversations:[sales[0]]});
  await page.clock.fastForward(5100);
  await expect(info).toContainText('Продаж 1');
  await expect(notice).toBeEmpty();
  expect(calls.every(([action])=>['session','ideas'].includes(action))).toBe(true);
  expect(errors).toEqual([]);
});

base('Manager3 sales guidance and a dated private review survive a refresh',async({page},testInfo)=>{
  const now=Date.parse('2026-12-24T11:00:00Z')/1000,deadline=Date.parse('2026-12-25T08:00:00Z')/1000;
  await page.clock.install({time:new Date(now*1000)});
  const check={id:7,display_name:'Инна',project_key:'anytour',channel:'telegram',next_action:'review',
    priority_reason:'recent',last_preview_text:'Отправила два варианта на февраль'};
  const active={...check,idea_lane:'sale',idea:{action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-23T09:00:00Z'},
    sales_plan:{reason:'match',fit:'match',next_at:now+3600,commission:'1000-2999',chance:'10-19'},
    review:{version:'1'.repeat(64),now,deadline,until:0}};
  const done={...check,idea:{action:'review',reason:'review',ghost:false,backlog:true},
    review:{version:'2'.repeat(64),now,deadline,until:deadline+172800,outcome:'waiting'}};
  const next={...perspectiveRow(8,'Зоя'),idea_lane:'both',
    sales_plan:{reason:'first',fit:'unknown',next_at:now+3600,commission:'unknown',chance:'unknown'}};
  const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:2,deferred_total:0,backlog_total:0,conversations:[active,next]};
  const {errors}=await openCoreInbox(page,null,{smartIdeas});
  const writes=[];
  await page.route('**/manager/manager3-deferral.php',async route=>{
    const input=route.request().postDataJSON();
    writes.push(input);
    Object.assign(smartIdeas,{backlog_total:1,conversations:[next,done]});
    await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,review:done.review}});
  });
  const card=page.locator('.m3in-first');
  await expect(card).toContainText('Ожидаемая комиссия');
  await expect(card).toContainText(/1\s000–2\s999 ₽/);
  await expect(card).toContainText(/Пересчёт приоритета .*15:00 МСК/);
  for (const width of [1440,768,430,390,320]) {
    await page.setViewportSize({width,height:width===320?480:844});
    await page.emulateMedia({colorScheme:width===430||width===768?'dark':'light',reducedMotion:'reduce'});
    if (width===430) await page.locator('.m3in-more').first().click();
    const host=width<701?page.locator('.m3in-sheet'):card;
    await expect(host.locator('.m3in-plan')).toContainText('Проверенные условия совпадают');
    await testInfo.attach('guidance-'+width,{body:await page.screenshot(),contentType:'image/png'});
    const editor=host.locator('.m3in-plan-editor');
    await editor.locator('summary').click();
    await editor.getByLabel('Результат').selectOption('waiting');
    await editor.getByLabel('Перепроверить').selectOption(String(done.review.until));
    await page.clock.fastForward(5100);
    await expect(editor.getByLabel('Результат')).toHaveValue('waiting');
    const submit=editor.getByRole('button',{name:'Запланировать'});
    await submit.scrollIntoViewIfNeeded();
    await bounded(page);
    expect(await editor.evaluate(node=>[node,...node.querySelectorAll('select,button')].every(e=>
      e.scrollWidth<=e.clientWidth+1&&e.clientHeight>=42))).toBe(true);
    await testInfo.attach('personal-review-'+width,{body:await page.screenshot(),contentType:'image/png'});
    if (width===320) await submit.click();
    else {
      await editor.locator('summary').click();
      await host.evaluate(node=>node.scrollTop=0);
    }
  }
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  expect(writes).toEqual([{action:'plan',conversation_id:7,version:active.review.version,csrf:'a'.repeat(48),
    outcome:'waiting',until:done.review.until}]);
  await page.locator('.m3in-more').first().click();
  await expect(page.locator('.m3in-sheet')).toContainText('Заявка без ответа');
  await expect(page.locator('.m3in-sheet .m3in-estimate')).toHaveCount(0);
  await page.locator('.m3in-sheet .m3in-close').click();
  await page.locator('.m3in-review-toggle').click();
  await expect(page.locator('.m3in-row').last()).toContainText(/Ждём решения · 27 .*11:00 МСК/);
  expect(errors).toEqual([]);
});

for (const lost of [false,true]) {
  base('Manager3 Ideas reconciles a personal offer check and undo '+(lost?'after a lost response':'on success'),async({page},testInfo)=>{
    const now=Date.parse('2026-12-24T11:00:00Z')/1000,deadline=Date.parse('2026-12-25T08:00:00Z')/1000;
    await page.clock.install({time:new Date((now+7200)*1000)});
    const check={id:7,display_name:'Инна',project_key:'anytour',channel:'telegram',next_action:'review',
      priority_reason:'recent',last_preview_text:'Подборка отправлена'};
    const active={...check,idea_lane:'sale',idea:{action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-23T09:00:00Z'},
      review:{version:'1'.repeat(64),now,deadline,until:0}};
    const done={...check,idea:{action:'review',reason:'review',ghost:false,backlog:true},
      review:{version:'2'.repeat(64),now,deadline,until:deadline}};
    const next={...perspectiveRow(8,'Зоя'),idea_lane:'both'};
    const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:2,deferred_total:0,backlog_total:0,conversations:[active,next]};
    const {calls,errors}=await openCoreInbox(page,null,{smartIdeas});
    const writes=[],headers={'Cache-Control':'no-store'};
    await page.route('**/manager/manager3-deferral.php',async route=>{
      const input=route.request().postDataJSON(),restore=writes.length>0;
      writes.push(input.action);
      expect(input).toEqual({action:restore?'reopen':'check',conversation_id:7,csrf:'a'.repeat(48),
        version:(restore?done:active).review.version});
      if (restore) active.review.version='3'.repeat(64);
      smartIdeas.backlog_total=restore?0:1;
      smartIdeas.conversations=restore?[active,next]:[next,done];
      if (lost && !restore) return route.fulfill({headers,status:503,json:{ok:false}});
      await route.fulfill({headers,json:{ok:true,viewer_id:2,review:(restore?active:done).review}});
    });
    const card=page.locator('.m3in-first'),rows=page.locator('.m3in-row'),notice=page.locator('.m3in-notice');
    const label=/Проверено до 25 .*11:00\sМСК/;
    await expect(card.getByRole('button',{name:label})).toBeVisible();
    await expect(card).toContainText('На разбор');
    if (lost) {
      await page.locator('.m3in-more').first().click();
      await page.route('**/manager/manager3-read.php',route=>route.fulfill({headers,status:503,json:{ok:false}}),{times:1});
    }
    const button=page.getByRole('button',{name:label});
    for (const width of lost?[320,430,390]:[768,1440]) {
      await page.setViewportSize({width,height:width===320?480:840});
      await page.emulateMedia({colorScheme:width===430?'dark':'light',reducedMotion:'reduce'});
      await bounded(page);
      await expect(button).toBeVisible();
      expect(await button.evaluate(b=>b.offsetHeight>=44 && b.scrollWidth<=b.clientWidth+1)).toBe(true);
      await testInfo.attach('offer-check-'+width,{body:await page.screenshot(),contentType:'image/png'});
    }
    await button.click();
    if (lost) {
      await expect(notice).toContainText('Повторяем');
      await expect(rows).toHaveCount(2);
      await page.locator('.m3in-more').first().click();
      await expect(page.getByRole('button',{name:label})).toBeDisabled();
      await page.locator('.m3in-sheet .m3in-close').click();
      await page.clock.fastForward(5100);
    }
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('Зоя');
    await expect(card).toContainText('Зоя');
    await expect(page.locator('.m3in-urgent')).toContainText('Срочные ответы · 1');
    await page.locator('.m3in-review-toggle').click();
    await expect(rows.last()).toContainText(label);
    await page.locator('.m3in-more').last().click();
    await testInfo.attach('offer-undo',{body:await page.screenshot(),contentType:'image/png'});
    await page.locator('.m3in-sheet').getByRole('button',{name:'Вернуть',exact:true}).click();
    await expect(rows.first()).toContainText('Инна');
    await expect(page.locator('.m3in-review-toggle')).toHaveCount(0);
    expect(writes).toEqual(['check','reopen']);
    if (!lost) {
      // The next work period supplies a fresh version. A question arriving
      // during that check takes priority over the out-of-date button.
      active.review={version:'4'.repeat(64),now:deadline,deadline:deadline+86400,until:0};
      await page.clock.fastForward(5100);
      await page.locator('.m3in-more').first().click();
      await page.route('**/manager/manager3-deferral.php',route=>{
        const input=route.request().postDataJSON();
        expect(input.version).toBe(active.review.version);
        writes.push(input.action);
        smartIdeas.conversations=[{...perspectiveRow(7,'Инна'),idea_lane:'both'},next];
        return route.fulfill({headers,status:409,json:{ok:false}});
      },{times:1});
      await page.locator('.m3in-sheet').getByRole('button',{name:/Проверено до 26 .*11:00\sМСК/}).click();
      await expect(page.locator('.m3in-urgent')).toContainText('Срочные ответы · 2');
      await expect(page.locator('.m3in-review-action')).toHaveCount(0);
      expect(writes).toEqual(['check','reopen','check']);
    }
    expect(calls.every(([action])=>['session','ideas'].includes(action))).toBe(true);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas separates urgent shortcuts from the sales order through search and refresh',async({page},testInfo)=>{
  // Keep the five viewport checks independent of the five-second feed timer.
  const now=Date.now();
  await page.clock.install({time:now-60000});
  await page.clock.pauseAt(now);
  const first={...perspectiveRow(7,'Гость'),idea_lane:'both'};
  const second={...perspectiveRow(9,'Александра'),idea_lane:'sale',last_preview_text:'Можно на день позже?'};
  const urgent={...perspectiveRow(11,'Гость'),idea_lane:'urgent',last_preview_text:'Трансфер не приехал',
    idea:{action:'reply',reason:'urgent',ghost:false,since:'2026-12-25T10:00:00Z'}};
  const task={...perspectiveRow(10,'Мария'),idea_lane:'service',next_action:'task',
    idea:{action:'promise',reason:'soon',ghost:false,at:'2026-12-25T10:15:00Z'}};
  const pending={...urgent,id:12,channel:'max',display_name:'Путешественник с очень длинным именем',
    idea:{action:'reply',reason:'waiting',ghost:false,since:'2026-12-25T12:05:00Z',long_wait:true}};
  const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:5,deferred_total:0,
    conversations:[urgent,first,task,pending,second]};
  let gate;
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas,size:7,messageAge:180000,
    question:first.last_preview_text,onIdeas:()=>gate});
  const rows=page.locator('.m3in-row'), jumps=page.locator('.m3in-urgent-jump');
  await expect(page.getByRole('heading',{name:'Продажи',exact:true})).toBeVisible();
  await expect(page.getByRole('heading',{name:/Срочные ответы/})).toBeVisible();
  await expect(page.locator('.m3in-page-info')).toContainText('Идей 5');
  await expect(rows.nth(0)).toContainText('Telegram · №7');
  await expect(rows.nth(1)).toContainText('Александра');
  await expect(rows.nth(2)).toContainText('Трансфер');
  await expect(rows.nth(4)).toContainText('Мария');
  await expect(page.locator('.m3in-first')).toContainText('Telegram · №7');
  await expect(jumps.first()).toContainText('Telegram · №11');
  await expect(jumps.nth(1)).toContainText('Ждёт ответа с');
  for (const width of [320,390,430,768,1440]) {
    await page.setViewportSize({width,height:width===320?480:830});
    await page.emulateMedia({colorScheme:width===430?'dark':'light',reducedMotion:'reduce'});
    await expect(jumps.first()).toBeVisible();
    await bounded(page);
    expect(await page.locator('.m3in-list').evaluate(list=>list.scrollWidth<=list.clientWidth)).toBe(true);
    await testInfo.attach('ideas-lanes-'+width,{body:await page.screenshot(),contentType:'image/png'});
  }
  await page.locator('.m3in-urgent-more').click();
  await expect(jumps).toHaveCount(3);
  await jumps.last().press('ArrowDown');
  await expect(rows.first()).toBeFocused();
  await rows.first().press('ArrowUp');
  await expect(jumps.last()).toBeFocused();
  const query=page.locator('.m3in-search');
  await query.fill('Александра');
  await expect(rows).toHaveCount(1);
  await expect(jumps).toHaveCount(0);
  await query.fill('');
  await expect(rows).toHaveCount(5);
  let release;
  gate=new Promise(done=>{release=done});
  try {
    await page.locator('.m3in-refresh').click();
    await expect(page.locator('.m3in-refresh')).toHaveAttribute('aria-busy','true');
    await expect(rows).toHaveCount(5);
    await expect(jumps).toHaveCount(2);
    await expect(page.locator('.m3in-notice')).toBeEmpty();
    smartIdeas.conversations=[{...first,idea_lane:'sale'},urgent,{...second,idea_lane:'both'},task];
    smartIdeas.ideas_total=4;
  } finally {release()}
  await expect(rows).toHaveCount(4);
  await expect(jumps).toHaveCount(2);
  await expect(jumps.filter({hasText:'Telegram · №7'})).toHaveCount(0);
  await expect(jumps.filter({hasText:'Александра'})).toHaveCount(1);
  await expect(rows.nth(0)).toContainText('Telegram · №7');
  await expect(rows.nth(1)).toContainText('Александра');
  await expect(page.locator('.m3in-notice')).toBeEmpty();
  expect(calls.some(([action])=>action==='conversation')).toBe(false);
  smartIdeas.conversations=[first,{...urgent,idea_lane:'service'},task,second];
  await page.clock.fastForward(5100);
  await expect(jumps).toHaveCount(1);
  await jumps.first().click();
  await expect(page.locator('.m3in-history')).toBeVisible();
  expect(calls.filter(([action])=>action==='conversation').map(([,id])=>id)).toEqual([7]);
  expect(errors).toEqual([]);
});

async function openPerspective(page,serve,viewReason,feeds=false) {
  await page.clock.install();
  const entry=perspectiveRow(7,'Общая очередь');
  const smartIdeas=feeds?{feeds:{all:1,sale:1,urgent:0,watch:0,review:0,selected:'all'},
    observations:[],ideas_page:1,ideas_pages:1,ideas_total:1,deferred_total:0,conversations:[{...entry,idea_lane:'sale'}]}:{conversations:[entry]};
  const state=await openCoreInbox(page,null,{smartIdeas,perspective:true,viewReason,
    inbox:{conversations:[{...entry,display_name:'Обычный диалог'}]},prepared:true,watch:true});
  const requests=[];
  page.on('request',request=>{
    if (request.method()==='POST') requests.push(new URL(request.url()).pathname);
  });
  const reads=[];
  await page.route('**/manager/manager3-read.php',async route=>{
    const req=route.request(),body=req.postDataJSON();
    if (body.action!=='perspectives' && !Object.hasOwn(body,'view_manager_id')) return route.fallback();
    const headers={'Cache-Control':'no-store'};
    expect(req.headers()['x-manager3-binding']).toBe('b'.repeat(64));
    expect(body.csrf).toBe('a'.repeat(48));
    if (body.action==='perspectives') {
      expect(Object.keys(body).sort()).toEqual(['action','csrf']);
      return route.fulfill({headers,json:{ok:true,viewer_id:2,managers:[
        {id:8,name:'Светлана'}, {id:9,name:'Александра Фёдоровна Новгородцева'}]}});
    }
    if (body.action==='perspective_reason') {
      expect(Object.keys(body).sort()).toEqual(['action','conversation_id','csrf','view_manager_id']);
      const reason=await viewReason(body);
      if (!reason) return route.fulfill({status:403,headers,json:{ok:false}});
      return route.fulfill({headers,json:{ok:true,viewer_id:2,view_manager_id:body.view_manager_id,
        conversation_id:body.conversation_id,reason}});
    }
    expect(body.action).toBe('ideas');
    expect(req.headers()['x-manager3-sales-checks']).toBe('1');
    expect([8,9]).toContain(body.view_manager_id);
    reads.push([body.view_manager_id,body.page??1]);
    const data=await serve(body);
    if (!data) return route.fulfill({status:403,headers,json:{ok:false}});
    return route.fulfill({headers,json:{ok:true,viewer_id:2,view_manager_id:body.view_manager_id,...data}});
  });
  await page.getByRole('button',{name:perspectiveName,exact:true}).click();
  const select=page.getByRole('combobox',{name:'Менеджер',exact:true});
  await expect(select.locator('option[value="8"]')).toHaveText('Светлана');
  await expect(select).toHaveValue('');
  await select.selectOption('8');
  return {...state,select,reads,requests};
}

base('Manager3 five feeds repopulate on a fresh handoff without crossing manager scopes',async({page},testInfo)=>{
  const signal={id:53,channel:'telegram',at:'2027-01-01T10:00:00Z'};
  const request={...perspectiveRow(53,'Новая заявка'),idea_lane:'both'};
  let incoming=false,broken=false;
  const {select,calls,errors}=await openPerspective(page,({view_manager_id:id,feed})=>{
    const sale=Number(id===8 && incoming),watch=Number(id===8 && !incoming);
    const feeds={all:sale+watch,sale,urgent:sale,watch,review:0,selected:feed};
    return {feeds,ideas_page:1,ideas_pages:1,ideas_total:broken?2:feeds[feed],deferred_total:0,
      observations:watch && feeds[feed]?[signal]:[],conversations:sale && feeds[feed]?[request]:[]};
  },undefined,true);
  const tab=key=>page.locator('.m3in-feeds [data-feed='+key+']');
  const rows=page.locator('.m3in-row');
  await page.setViewportSize({width:390,height:844});
  await expect(rows).toContainText('Диалог №53');
  await tab('sale').click();
  await expect(tab('sale')).toHaveAttribute('aria-pressed','true');
  await expect(rows).toHaveCount(0);
  await expect(tab('watch')).toHaveText('Ищут сами1');
  incoming=true;
  await page.clock.fastForward(5100);
  await expect(rows).toContainText('Новая заявка');
  await expect(tab('urgent')).toHaveText('Срочно1');
  await expect(tab('watch')).toHaveText('Ищут сами0');
  await expect(tab('all')).toHaveText('Общая1');
  await page.screenshot({path:testInfo.outputPath('feeds-view-390.png')});
  broken=true;
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-notice')).toContainText('Не удалось обновить');
  await expect(rows).toContainText('Новая заявка');
  broken=false;
  await page.clock.fastForward(5100);
  await expect(page.locator('.m3in-notice')).toBeEmpty();
  await expect(rows).toHaveCount(1);
  await expect(page.locator('.m3in-reply,.m3in-enter,.m3in-ghost,.m3in-decide,textarea')).toHaveCount(0);
  await select.selectOption('9');
  await expect(tab('all')).toHaveText('Общая0');
  await expect(tab('all')).toHaveAttribute('aria-pressed','true');
  await expect(rows).toHaveCount(0);
  await expect(page.locator('.m3in')).not.toContainText('Новая заявка');
  expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
  expect(errors).toEqual([]);
});

base('Manager3 perspective requires explicit capability even with Ideas enabled',async({page})=>{
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas:{conversations:[perspectiveRow(7,'Турист')]}});
  await expect(page.locator('.m3in-perspective,.m3in-view')).toHaveCount(0);
  await expect(page.locator('.m3in-reply')).toHaveCount(1);
  expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
  expect(errors).toEqual([]);
});

base('Manager3 perspective keeps manager order, backlog and deferrals read-only',async({page},testInfo)=>{
  const deal={...perspectiveRow(7,'Ирина'),idea_lane:'sale'};
  const question={...perspectiveRow(10,'Ирина'),last_preview_text:'Вылет из Казани на следующей неделе',
    idea_lane:'both',
    idea:{action:'prepare_selection',reason:'new_request',ghost:false,profit:true}};
  const review={id:11,display_name:'Дмитрий',project_key:'anytour',channel:'max',priority_reason:'recent',
    next_action:'review',last_preview_text:'Подумаем',idea:{action:'review',reason:'review',ghost:false,backlog:true}};
  const held={...perspectiveRow(12,'Анна'),defer_version:'d'.repeat(64),defer_now:1000,defer_until:1900};
  const {select,calls,reads,requests,errors}=await openPerspective(page,({view_manager_id})=>view_manager_id===8
    ? {ideas_page:1,ideas_pages:1,ideas_total:3,deferred_total:1,backlog_total:1,
      conversations:[deal,question,review,held]} : {conversations:[perspectiveRow(7,'Другая очередь')]});
  const rows=page.locator('.m3in-row'),exit=page.getByRole('button',{name:'Выйти из просмотра'});
  const forbidden=page.locator('.m3in-reply,.m3in-ghost,.m3in-decide,.m3in-compose,.m3in-undo,.m3in-enter,textarea');
  await expect(rows.locator('.m3in-preview')).toHaveText([deal.last_preview_text,question.last_preview_text]);
  await expect(page.locator('.m3in-page-info')).toContainText('Идей 2 · Отложено 1');
  await expect(page.locator('.m3in-view')).toContainText('Только просмотр');
  await expect(page.locator('.m3in-reason')).toHaveCount(0);
  for(const width of [1440,768,430,390]) {
    await page.setViewportSize({width,height:width>=768?900:844});
    await expect(select).toHaveValue('8');
    await expect(exit).toBeInViewport();
    await expect(rows.first()).toBeInViewport();
    await expect(forbidden).toHaveCount(0);
    await bounded(page);
    await testInfo.attach('ideas-perspective-'+width,{body:await page.screenshot(),contentType:'image/png'});
  }
  const sheet=page.locator('.m3in-sheet');
  await page.locator('.m3in-urgent-jump').click();
  await expect(sheet).toContainText(question.last_preview_text);
  await expect(sheet.locator('button')).toHaveText(['Закрыть']);
  await expect(forbidden).toHaveCount(0);
  await sheet.locator('.m3in-close').click();
  await rows.first().click();
  await expect(sheet.locator('button')).toHaveText(['Закрыть']);
  await expect(forbidden).toHaveCount(0);
  await sheet.locator('.m3in-close').click();
  await page.locator('.m3in-review-toggle').click();
  await expect(rows.last()).toContainText('Дмитрий');
  await page.locator('.m3in-postponed summary').click();
  await expect(page.locator('.m3in-held')).toContainText('Анна');
  await expect(forbidden).toHaveCount(0);
  await select.selectOption('9');
  await expect(rows).toHaveText([/Другая очередь/]);
  await expect(page.locator('main')).not.toContainText(/Ирина|Дмитрий|Анна/);
  await bounded(page);
  await exit.click();
  await expect(rows).toHaveText([/Общая очередь/]);
  await expect(page.locator('main')).not.toContainText(/Светлана|Другая очередь/);
  await expect(page.locator('.m3in-reply')).toHaveCount(1);
  expect(reads.map(([id])=>id)).toContain(9);
  expect(calls.every(([action])=>['session','ideas'].includes(action))).toBe(true);
  expect(requests.every(path=>path==='/manager/manager3-read.php')).toBe(true);
  expect(errors).toEqual([]);
});

base('Manager3 perspective explains a missing ID without clearing or opening cards',async({page},testInfo)=>{
  const checked=[];
  const {select,errors}=await openPerspective(page,()=>({conversations:[perspectiveRow(7,'Открытая заявка')]}),
    ({view_manager_id,conversation_id})=>{
      checked.push([view_manager_id,conversation_id]);
      return conversation_id===52?'unavailable':'manual';
    });
  await expect(page.locator('.m3in-row')).toContainText('Открытая заявка');
  const box=page.locator('.m3in-reason'),field=box.getByRole('textbox',{name:'Номер диалога'});
  const check=box.getByRole('button',{name:'Проверить',exact:true});
  await box.locator('summary').click();
  await field.fill('12.3');
  await field.press('Enter');
  await expect(box.getByRole('status')).toContainText('Укажите');
  expect(checked).toEqual([]);
  await field.fill('№ 42');
  await field.press('Enter');
  await expect(box.getByRole('status')).toContainText('вручную');
  for(const width of [1440,768,430,390,320]) {
    await page.setViewportSize({width,height:width===320?480:844});
    await expect(select).toHaveValue('8');
    await expect(check).toBeInViewport();
    await expect(field).toBeInViewport();
    await bounded(page);
    await testInfo.attach('ideas-reason-'+width,{body:await page.screenshot(),contentType:'image/png'});
  }
  await field.fill('52');
  await expect(box.getByRole('status')).toBeEmpty();
  await check.click();
  await expect(box.getByRole('status')).toContainText('недоступен');
  expect(checked).toEqual([[8,42],[8,52]]);
  await expect(page.locator('.m3in-row')).toContainText('Открытая заявка');
  await expect(page.locator('.m3in-reply,.m3in-ghost,.m3in-decide,.m3in-compose,.m3in-undo,.m3in-enter,textarea')).toHaveCount(0);
  await box.locator('summary').click();
  await box.locator('summary').click();
  await expect(field).toHaveValue('');
  await expect(box.getByRole('status')).toBeEmpty();
  expect(errors).toEqual([]);
});

base('Manager3 perspective drops an obsolete reason and clears all data on current refusal',async({page})=>{
  let start,release;
  const waiting=new Promise(resolve=>{start=resolve});
  const response=new Promise(resolve=>{release=resolve});
  const {select,errors}=await openPerspective(page,({view_manager_id:id})=>({conversations:[perspectiveRow(7,id===8?'Первая':'Вторая')]}),
    async({view_manager_id:id,conversation_id:cid})=>{
      if(id===8) {start();return response}
      return cid===42?'active':null;
    });
  const box=page.locator('.m3in-reason'),field=box.locator('input');
  await box.locator('summary').click();
  await field.fill('41');
  await field.press('Enter');
  await waiting;
  try {
    await select.selectOption('9');
    await expect(page.locator('.m3in-row')).toContainText('Вторая');
    await box.locator('summary').click();
    await expect(field).toHaveValue('');
    await field.fill('42');
    await field.press('Enter');
    await expect(box.getByRole('status')).toContainText('активной');
  } finally {release('manual')}
  await page.clock.fastForward(5100);
  await expect(box.getByRole('status')).not.toContainText('вручную');
  await field.fill('43');
  await field.press('Enter');
  await expect(page.locator('.m3in-view,.m3in-row,.m3in-reason')).toHaveCount(0);
  await expect(page.locator('main')).not.toContainText(/Первая|Вторая|вручную|активной/);
  expect(errors).toEqual([]);
});

base('Manager3 perspective retains the target on paging and clears a refused refresh',async({page})=>{
  let denied=false;
  const {reads,errors}=await openPerspective(page,({page=1})=>denied?null:{
    ideas_page:page,ideas_pages:2,ideas_total:101,deferred_total:0,backlog_total:0,
    conversations:page===1?Array.from({length:100},(_,i)=>perspectiveRow(i+1,'Гость '+(i+1))):[perspectiveRow(101,'Последний')]});
  const rows=page.locator('.m3in-row');
  await expect(rows).toHaveCount(100);
  await page.locator('.m3in-page-next').click();
  await expect(rows).toHaveText([/Последний/]);
  denied=true;
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('main')).toContainText('Просмотр закрыт');
  await expect(page.locator('main')).not.toContainText(/Светлана|Последний/);
  // An automatic refresh can also run while WebKit lays out the long page.
  expect(reads[0]).toEqual([8,1]);
  expect(reads.every(([id])=>id===8)).toBe(true);
  expect(reads.slice(-2)).toEqual([[8,2],[8,2]]);
  expect(errors).toEqual([]);
});

base('Manager3 perspective ignores a late response after leaving for Dialogues',async({page})=>{
  let release,started;
  const waiting=new Promise(resolve=>{release=resolve});
  const fetching=new Promise(resolve=>{started=resolve});
  const {errors}=await openPerspective(page,async()=>{
    started();
    await waiting;
    return {conversations:[perspectiveRow(7,'Запоздалый результат')]};
  });
  await fetching;
  try {
    await page.locator('.m3-nav [data-view="dialogues"]').click();
    await expect(page.locator('.m3in-row')).toContainText('Обычный диалог');
  } finally {release()}
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await expect(page.locator('.m3in-row')).toContainText('Общая очередь');
  await expect(page.locator('main')).not.toContainText(/Светлана|Запоздалый результат/);
  expect(errors).toEqual([]);
});

base('Manager3 switches away from a delayed initial Ideas read before it completes',async({page})=>{
  let release,started;
  const waiting=new Promise(resolve=>{release=resolve});
  const fetching=new Promise(resolve=>{started=resolve});
  const row={id:7,display_name:'Открытые диалоги',channel:'telegram',project_key:'anytour',
    priority_reason:'recent',next_action:'reply'};
  const ready=openCoreInbox(page,null,{smartIdeas:{conversations:[{...row,display_name:'Устаревшая идея',
    idea:{action:'reply',reason:'waiting',ghost:false}}]},inbox:{conversations:[row]},
    onIdeas:()=>{started();return waiting}});
  await fetching;
  try {
    await page.locator('.m3-nav [data-view="dialogues"]').click();
    await expect(page.locator('.m3in-row')).toContainText('Открытые диалоги',{timeout:2500});
  } finally {release()}
  const {calls,errors}=await ready;
  await expect(page.locator('.m3in-row')).toContainText('Открытые диалоги');
  expect(calls.map(x=>x[0])).toEqual(['session','ideas','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas sales checks explain what to verify without offering a reply',async({page})=>{
  await page.clock.install();
  const conversations=[
    ['checkout','check_booking','Порядок оформления отправила.'],
    ['origin','check_offer','Отправила варианты вылета.'],
    ['party','check_offer','Пересчитала стоимость тура.'],
    ['decision','check_booking','В среду планируем забронировать.'],
    ['changes','check_offer','Теперь хотим вылететь позже.'],
    ['opportunity','check_offer','Отправила расчёт.'],
    ['first_check','check_offer','Заявка передана менеджеру.'],
    ['terms','check_offer','Обсудили предоплату.'],
    ['date','check_offer','Подборка на другую дату.']
  ].map(([sales_check,action,last_preview_text],i)=>({id:7+i,display_name:'Гость '+i,channel:'telegram',
    project_key:'anytour',priority_reason:'recent',next_action:'review',last_preview_text,
    idea:{action,reason:'review',ghost:false,...(sales_check==='date'?{date_conflict:true}:{sales_check})}}));
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas:{conversations}});
  const card=page.locator('.m3in-first');
  await expect(card).toContainText('Проверить, оформлена ли бронь');
  await expect(card.locator('.m3in-start button')).toHaveText(['Открыть переписку']);
  await expect(card.locator('.m3in-ready,.m3in-decide')).toHaveCount(0);
  const entries=page.locator('.m3in-entry');
  for (const width of [1440,768,430,390]) {
    await page.setViewportSize({width,height:680});
    await expect(entries.locator('.m3in-action')).toHaveText([
      'Проверить, оформлена ли бронь','Сверить город вылета','Сверить состав группы',
      'Проверить дату бронирования','Сверить новые условия','Проверить интерес к подборке',
      'Проверить первый ответ','Проверить интерес к бронированию','Сверить дату вылета']);
    await expect(entries.locator('.m3in-date')).toHaveText([
      'Турист спрашивал о покупке','Варианты не подходят по городу вылета','В расчёте меньше взрослых',
      'Турист назвал день бронирования','Подборка может не совпадать с запросом','До вылета три недели или меньше',
      'С момента заявки прошли сутки или больше','Обсудили оплату или порядок оформления','В подборке другие даты']);
    await expect(entries.locator('.m3in-reply,.m3in-ready,.m3in-decide')).toHaveCount(0);
    await bounded(page);
  }
  await entries.last().locator('.m3in-more').click();
  await expect(page.locator('.m3in-sheet')).toContainText('Сверить дату вылета · В подборке другие даты');
  await expect(page.locator('.m3in-sheet .m3in-decide')).toHaveCount(0);
  expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas sent offers remain private reviews even next to a fresh price objection',async({page},testInfo)=>{
  await page.clock.install();
  const sent={id:7,display_name:'Оксана',channel:'telegram',project_key:'anytour',priority_reason:'recent',
    next_action:'review',last_preview_text:'Отправила два варианта с вылетом в пятницу.',
    idea:{action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-25T13:15:00Z'}};
  const incoming={...sent,id:8,display_name:'Никита',channel:'max',latest_message_id:8,
    fresh_question:true,next_action:'reply',last_preview_text:'Дорого. Можно дешевле на те же даты?',
    idea:{action:'check_offer',reason:'incoming',ghost:false}};
  const {calls,errors}=await openCoreInbox(page,null,{smartIdeas:{conversations:[incoming,sent]}});
  await page.setViewportSize({width:390,height:640});
  const entries=page.locator('.m3in-entry');
  await expect(entries.first()).toContainText('Проверить предложение');
  await expect(entries.first().locator('.m3in-reply')).toBeVisible();
  await expect(entries.last()).toContainText('Проверить отправленную подборку');
  await expect(entries.last()).toContainText(/25\s+дек.*16:15 МСК нет ответа на предложение/);
  await expect(entries.last().locator('.m3in-reply,.m3in-long-wait,.m3in-ready')).toHaveCount(0);
  await bounded(page);
  await testInfo.attach('ideas-offer-390',{body:await page.screenshot(),contentType:'image/png'});
  await entries.last().locator('.m3in-more').click();
  await expect(page.locator('.m3in-sheet')).toContainText('Проверить отправленную подборку');
  await expect(page.locator('.m3in-sheet .m3in-decide')).toHaveCount(0);
  expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
  expect(errors).toEqual([]);
});

for (const mode of ['Back','Refresh']) {
  base('Manager3 Ideas keeps the admitted list on a slow '+mode+' and revokes it on denial',async({page})=>{
    const {rows,errors,calls}=await openSmartIdeas(page,390);
    let release,started;
    const slow=new Promise(done=>{release=done});
    const pending=new Promise(done=>{started=done});
    if (mode==='Back') {
      await rows.first().click();
      await expect(page.locator('.m3in-history')).toBeVisible();
    }
    const original=await rows.first().elementHandle();
    await page.route('**/manager/manager3-read.php',async route=>{
      if (route.request().postDataJSON().action!=='ideas') return route.fallback();
      started();
      await slow;
      await route.fulfill({status:503,headers:{'Cache-Control':'no-store'},json:{ok:false}});
    },{times:1});
    try {
      await page.locator(mode==='Back'?'.m3in-back':'.m3in-refresh').click();
      await pending;
      await expect(rows).toHaveCount(3);
      await expect(rows.first()).toBeVisible();
      await expect(page.locator('.m3in-history')).toHaveCount(0);
      await expect(page.locator('.m3in-notice')).not.toContainText('Обновляем диалоги');
    } finally {release()}
    await expect(page.locator('.m3in-notice')).toContainText('Повторяем');
    await expect(rows.first()).toBeVisible();
    await page.clock.fastForward(5100);
    await expect(page.locator('.m3in-notice')).toBeEmpty();
    expect(await original.evaluate(node=>node.isConnected)).toBe(true);
    expect(calls.filter(([action])=>action==='ideas')).toHaveLength(2);
    await page.route('**/manager/manager3-read.php',route=>route.fulfill({status:403,json:{ok:false}}),{times:1});
    await page.locator('.m3in-refresh').click();
    await expect(rows).toHaveCount(0);
    await expect(page.locator('.m3in-empty')).toContainText('Просмотр закрыт');
    expect(errors).toEqual([]);
  });
}

async function openPagedIdeas(page,width) {
  await page.clock.install();
  const queue={active:102,held:202,requests:[],revision:'a'.repeat(64)};
  const question='Вылет из Казани?';
  function slice(requested) {
    const pages=Math.max(1,Math.ceil(queue.active/100),Math.ceil(queue.held/100));
    const index=Math.min(requested,pages), start=(index-1)*100;
    const rows=(total,held)=>Array.from({length:Math.min(100,total-start)},(_,i)=>{
      const position=start+i+1, direct=!held && position===101;
      const id=direct?7:(held?2000:1000)+position;
      return {id,display_name:direct?'Гость':(held?'Отложен ':'Турист ')+position,
        project_key:'anytour',channel:'telegram',priority_reason:'recent',next_action:'reply',
        latest_message_id:id,last_preview_text:direct?question:'Проверить цену',fresh_question:direct,
        defer_version:'d'.repeat(64),defer_now:1000,defer_until:held?1900:0,
        idea:{action:'reply',reason:'waiting',ghost:false,
          ...(direct?{long_wait:true,baseline:true,since:'2026-12-25T09:30:00Z'}:{})}};
    });
    const prefix=n=>queue.revision.slice(0,63)+n;
    return {ideas_total:queue.active,deferred_total:queue.held,ideas_pages:pages,ideas_page:index,has_more:queue.active>start+100,
      ideas_revision:queue.tail??prefix(index),...(index>1?{ideas_previous_revision:prefix(index-1)}:{}),
      conversations:[...rows(queue.active,false),...rows(queue.held,true)]};
  }
  const state=await openCoreInbox(page,null,{smartIdeas:slice(1),question,size:7,messageAge:180000});
  await page.route('**/manager/manager3-read.php',async route=>{
    const body=route.request().postDataJSON();
    if(body.action!=='ideas') return route.fallback();
    const number=body.page??1;
    queue.requests.push(number);
    const snapshot=slice(number);
    if (queue.delay) await queue.delay;
    await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,...snapshot}});
  });
  await page.setViewportSize({width,height:730});
  return {...state,queue};
}

for(const width of [320,390,768,1440]) {
  base('Manager3 Ideas paging includes deferred-only pages and keeps the selected page at '+width,async({page})=>{
    const {queue,errors}=await openPagedIdeas(page,width);
    const controls=page.locator('.m3in-pages'),next=controls.locator('.m3in-page-next');
    const rows=page.locator('.m3in-row'),search=page.locator('.m3in-search');
    await expect(controls).toContainText('Идей 102 · Отложено 202');
    await expect(controls.locator('.m3in-page-prev')).toBeDisabled();
    await expect(search).toHaveAttribute('placeholder','Поиск на этой странице');
    queue.revision='b'.repeat(64);
    await next.click();
    const change=page.locator('.m3in-order-notice');
    await expect(change).toBeVisible();
    await expect(change).toHaveText('Порядок изменился. Проверьте начало очереди.');
    await expect(controls.locator('.m3in-page-first')).toHaveAccessibleDescription(/Порядок изменился/);
    await expect(controls).toContainText('Стр. 2 из 3');
    await expect(rows.locator('strong')).toHaveText(['Гость','Турист 102']);
    await expect(rows.first()).toContainText('Долго ждёт');
    await expect(page.locator('.m3in-first')).toContainText('Базовый прогноз');
    await page.locator('.m3in-more').first().click();
    await expect(page.locator('.m3in-sheet')).toContainText('Долго ждёт');
    await expect(page.locator('.m3in-sheet')).toContainText('Базовый прогноз');
    await page.locator('.m3in-sheet .m3in-close').click();
    await bounded(page);
    expect(await controls.evaluate(n=>n.scrollWidth<=n.clientWidth+1 &&
      [...n.querySelectorAll('button')].every(b=>b.offsetHeight>=44 && b.offsetWidth>=44))).toBe(true);
    await search.fill('Отложен 201');
    await expect(page.locator('.m3in-notice')).toContainText('На этой странице совпадений нет');
    await next.click();
    await expect(controls).toContainText('Стр. 3 из 3');
    await expect(next).toBeDisabled();
    const held=page.locator('.m3in-held strong');
    await expect(held).toHaveText(['Отложен 201']);
    await expect(held).toBeVisible();
    await search.fill('');
    await expect(held).toHaveText(['Отложен 201','Отложен 202']);
    await controls.locator('.m3in-page-prev').click();
    await expect(controls).toContainText('Стр. 2 из 3');
    queue.held=200;
    await page.clock.fastForward(5100);
    await expect(controls).toContainText('Стр. 2 из 2');
    await expect(controls).toContainText('Отложено 200');
    await expect(change).toBeVisible();
    await controls.locator('.m3in-page-first').click();
    await expect(change).toBeHidden();
    await expect(controls).toContainText('Стр. 1 из 2');
    await expect(rows.first()).toContainText('Турист 1');
    expect(queue.requests).toEqual([2,3,2,2,1]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas paging moves the card across 100 and 101, but scopes search and dismissals to the page',async({page})=>{
  const {queue,errors}=await openPagedIdeas(page,1440);
  const card=page.locator('.m3in-first'),position=card.locator('.m3in-pager small');
  const next=card.getByRole('button',{name:'Следующая идея'}),prev=card.getByRole('button',{name:'Предыдущая идея'});
  await expect(position).toHaveText('1 из 102');
  await page.locator('.m3in-page-next').click();
  await expect(position).toHaveText('101 из 102');
  await prev.press('Enter');
  await expect(position).toHaveText('100 из 102');
  await expect(card).toContainText('Турист 100');
  await expect(page.locator('.m3in-featured')).toBeInViewport();
  await expect(prev).toBeFocused();
  await next.press('Enter');
  await expect(card).toContainText('Гость');
  await expect(position).toHaveText('101 из 102');
  await expect(next).toBeFocused();
  await expect(page.locator('.m3in-order-notice')).toBeHidden();
  queue.tail='d'.repeat(64);
  queue.held=201;
  await page.clock.fastForward(5100);
  await expect(page.locator('.m3in-pages')).toContainText('Отложено 201');
  await expect(page.locator('.m3in-order-notice')).toBeHidden();
  queue.revision='c'.repeat(64);
  await page.clock.fastForward(5100);
  await expect(page.locator('.m3in-order-notice')).toBeVisible();
  await expect(next).toBeFocused();
  await next.press('Enter');
  await expect(position).toHaveText('102 из 102');
  await expect(next).toBeDisabled();
  const search=page.locator('.m3in-search');
  await search.fill('Турист');
  await expect(card).toContainText('Турист 102');
  await expect(position).toHaveCount(0);
  await search.fill('');
  await page.locator('.m3in-page-first').click();
  await expect(position).toHaveText('1 из 102');
  await card.locator('.m3in-dismiss').click();
  await expect(position).toHaveText('1 из 99');
  await expect(card).toContainText('Турист 2');
  expect(queue.requests).toEqual([2,1,2,2,2,1]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas paging rejects a stale read on tab change and protects a draft when the last page disappears',async({page})=>{
  const {queue,calls,errors}=await openPagedIdeas(page,390);
  const next=page.locator('.m3in-page-next');
  let release;
  queue.delay=new Promise(resolve=>{release=resolve});
  await next.click();
  await expect.poll(()=>queue.requests).toEqual([2]);
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(page.locator('.m3in-pages')).toBeHidden();
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  release();
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await expect(page.locator('.m3in-pages')).toContainText('Стр. 1 из 3');
  await next.click();
  await page.locator('.m3in-reply').click();
  const field=page.locator('.m3in-compose textarea');
  await field.fill('Проверю вылет');
  queue.revision='e'.repeat(64);
  await page.clock.fastForward(5100);
  await expect(page.locator('.m3in-order-notice')).toContainText('Порядок изменился');
  await expect(field).toBeFocused();
  queue.held=0;
  queue.active=1;
  await page.clock.fastForward(5100);
  await expect(page.locator('.m3in-pages')).toHaveText('Идей 1 · Отложено 0');
  await expect(field).toBeFocused();
  await expect(field).toHaveValue('Проверю вылет');
  expect(calls.filter(([action])=>action==='conversation')).toEqual([['conversation',7]]);
  expect(queue.requests).toEqual([2,1,2,2,2]);
  expect(errors).toEqual([]);
});

for(const width of [320,390,430,768,1440]) {
  base('Manager3 smart Ideas preserves server rank and search, and stops polling in Dialogues at '+width,async({page})=>{
    const {rows,calls,errors,advance}=await openSmartIdeas(page,width);
    expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
    await expect(rows.locator('strong')).toHaveText(['Гость','Анна','Денис']);
    await expect(rows.first()).toHaveAttribute('data-reason','booking');
    for (const text of ['Проверить условия брони','Готовы бронировать','Сейчас','Ghost готов']) await expect(rows.first()).toContainText(text);
    await expect(rows.nth(1)).toHaveAttribute('data-reason','overdue');
    for (const text of ['Проверить обещание','Просрочено','12:30']) await expect(rows.nth(1)).toContainText(text);
    await expect(rows.last()).toContainText('Не писать');
    await expect(page.locator('body')).not.toContainText('Пример личной подсказки');
    await expect(page.locator('.m3in-reply')).toHaveCount(1);
    await expect(page.locator('.m3in-first .m3in-forecast')).toHaveText('С учётом прогноза');
    await page.locator('.m3in-more').first().click();
    await expect(page.locator('.m3in-sheet .m3in-forecast')).toBeVisible();
    await expect(page.locator('.m3in-sheet .m3in-decide')).toHaveCount(0);
    await page.locator('.m3in-sheet .m3in-close').click();
    await bounded(page);
    expect(await page.locator('.m3in-entry,.m3in-row').evaluateAll(nodes=>
      nodes.every(node=>node.scrollWidth<=node.clientWidth+1))).toBe(true);

    const search=page.locator('.m3in-search');
    await search.fill('вылет');
    await expect(rows.locator('strong')).toHaveText(['Гость']);
    await advance();
    await expect(rows.locator('strong')).toHaveText(['Катя','Гость']);
    await expect(rows.last()).toContainText('Вылет только утром');
    await expect(rows.last()).not.toContainText('Ghost готов');
    await expect(search).toHaveValue('вылет');
    await expect(search).toBeFocused();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await expect(rows.locator('strong')).toHaveText(['Гость','Лена']);
    await expect(page.locator('.m3in-row[data-reason]')).toHaveCount(0);
    const count=calls.length;
    await page.clock.fastForward(16000);
    expect(calls).toHaveLength(count);
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await expect(rows.locator('strong')).toHaveText(['Катя','Гость']);
    expect(calls.slice(-2).map(x=>x[0])).toEqual(['inbox','ideas']);
    expect(errors).toEqual([]);
  });

  base('Manager3 smart Ideas keeps the active conversation and draft through a reorder at '+width,async({page})=>{
    const {rows,calls,errors,advance}=await openSmartIdeas(page,width);
    await rows.first().click();
    await expect(page.locator('#m3in-ghost-text')).toHaveText('Пример личной подсказки');
    await page.locator('.m3in-write').click();
    const field=page.locator('.m3in-compose textarea');
    await field.fill('Проверю утренние рейсы');
    await field.evaluate(node=>node.setSelectionRange(8,16));
    await advance({sameTurn:true});
    await expect(rows.first()).toContainText('Катя');
    await expect(rows.first()).not.toContainText('Ghost готов');
    await expect(rows.nth(1)).toHaveAttribute('aria-pressed','true');
    await expect(rows.nth(1)).toContainText('13:00');
    await expect(field).toBeFocused();
    await expect(field).toHaveValue('Проверю утренние рейсы');
    expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([8,16]);
    await page.locator('.m3in-check').click();
    await expect(page.locator('.m3in-next')).toContainText('Дальше · Катя');
    await page.locator('.m3in-compose').getByText('К диалогу',{exact:true}).click();
    await expect(page.locator('.m3in-chat')).toContainText('Вылет из Казани?');
    expect(calls.filter(([action])=>action==='conversation')).toEqual([['conversation',7]]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 smart Ideas keeps the browsed card through a reorder without fetching a chat',async({page})=>{
  const {calls,advance,errors}=await openSmartIdeas(page,1160);
  const card=page.locator('.m3in-first'),next=card.getByRole('button',{name:'Следующая идея'});
  await next.press('Enter');
  await expect(card).toContainText('Анна');
  await advance({sameTurn:true});
  await expect(card).toContainText('3 из 4');
  await expect(card).toContainText('Анна');
  await expect(next).toBeFocused();
  await next.press('Enter');
  await expect(card).toContainText('Денис');
  expect(calls.map(x=>x[0])).toEqual(['session','ideas','ideas']);
  expect(errors).toEqual([]);
});

for (const changed of [false,true]) {
  base('Manager3 smart Ideas rechecks a direct reply on '+(changed?'edited':'current')+' text',async({page})=>{
    const text='Готова забронировать. Как оплатить?';
    const row=replyIdea(text,{idea:{action:'check_booking',reason:'booking',ghost:true}});
    const {calls,errors}=await openCoreInbox(page,null,{smartIdeas:{conversations:[row]},
      size:7,question:text,nextQuestion:changed?'Нужно подумать.':null,prepared:true});
    await page.setViewportSize({width:390,height:720});
    await page.locator('.m3in-reply').click();
    const field=page.locator('.m3in-compose textarea');
    if (changed) {
      await expect(page.locator('.m3in-footer')).toContainText('Диалог изменился');
      await expect(field).toHaveCount(0);
    } else {
      await expect(field).toHaveValue('');
      await expect(page.locator('.m3in-question')).toHaveText(text);
    }
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','ideas',7]);
    expect(errors).toEqual([]);
  });
}

base.describe('Manager3 smart Ideas travel follow-ups',()=>{
  // A Moscow calendar day must not slide backwards on a manager's device.
  base.use({timezoneId:'America/Los_Angeles'});
  for (const width of [390,1440]) {
    base('shows first replies, travel dates and seasonal reasons without sending at '+width,async({page})=>{
      await page.clock.install();
      const row=(id,display_name,action,reason,day)=>({id,display_name,channel:'telegram',project_key:'anytour',
        last_preview_text:'Обсуждали поездку',message_day:'2026-10-19',priority_reason:'recent',
        next_action:action==='reply'?'reply':'review',idea:{action,reason,ghost:false,...(day?{day}:{})}});
      const conversations=[
        row(1,'Иван','reply','new_request'),
        row(2,'Анна','reprice','near_departure','2026-12-31'),
        row(3,'Борис','reprice','later_departure','2027-03-01'),
        row(4,'Вера','ask_review','returned','2026-12-20'),
        row(5,'Глеб','early_booking','early_interest'),
        row(6,'Дина','early_booking','past_early'),
        row(7,'Егор','new_year','holiday_interest')
      ];
      const {calls,errors}=await openCoreInbox(page,null,{smartIdeas:{conversations}});
      await page.setViewportSize({width,height:800});
      const rows=page.locator('.m3in-row');
      await expect(rows.locator('strong')).toHaveText(conversations.map(row=>row.display_name));
      for (const [i,row] of conversations.entries()) await expect(rows.nth(i)).toHaveAttribute('data-reason',row.idea.reason);
      await expect(rows.first()).toContainText('Первый ответ');
      for (const i of [1,2]) {
        await expect(rows.nth(i)).toContainText('Актуализировать цену');
        await expect(rows.nth(i)).toContainText('Вылет');
      }
      await expect(rows.nth(1)).toContainText(/31\s+дек.*до 3 недель/iu);
      await expect(rows.nth(2)).toContainText(/1\s+мар.*ждём решения/iu);
      await expect(rows.nth(3)).toContainText('Узнать, как прошла поездка');
      await expect(rows.nth(3)).toContainText(/отзыв на картах/iu);
      await expect(rows.nth(3)).toContainText(/20\s+дек/iu);
      for (const i of [4,5]) {
        await expect(rows.nth(i)).toContainText(/раннее бронирование/iu);
        await expect(rows.nth(i)).toContainText(/предоплату/iu);
      }
      await expect(rows.nth(4)).toContainText('Ранее интересовались');
      await expect(rows.nth(5)).toContainText('Уже бронировали заранее');
      await expect(rows.last()).toContainText(/на Новый год/iu);
      await expect(page.locator('.m3in-ready,.m3in-ghost')).toHaveCount(0);
      await expect(page.getByRole('button',{name:/^(?:отправить|автоотправка)/iu})).toHaveCount(0);
      await bounded(page);
      const labels=page.locator('.m3in-row .m3in-action,.m3in-row .m3in-date');
      await expect(labels).toHaveCount(conversations.length*2);
      expect(await labels.evaluateAll(nodes=>nodes.every(node=>node.clientHeight>0 &&
        node.scrollWidth<=node.clientWidth+1 && node.scrollHeight<=node.clientHeight+1))).toBe(true);

      // Changing only the approved travel day must invalidate the previous row.
      conversations[1].idea.day='2027-01-01';
      await page.clock.fastForward(5100);
      await expect(rows.nth(1)).toContainText(/1\s+янв/iu);
      await expect(rows.nth(1)).not.toContainText(/31\s+дек/iu);
      expect(calls[0][0]).toBe('session');
      expect(calls.slice(1).every(([action])=>action==='ideas')).toBe(true);
      expect(errors).toEqual([]);
    });
  }
});

// Only the synthetic, admitted page is eligible for monitoring. Neither API
// receives a real message, credentials, or data from another conversation.
async function openLiveGhost(page,width,hold,opening) {
  const conversations=[7,8].map(id=>({id,channel:'telegram',project_key:'anytour',display_name:'Гость '+id}));
  const {errors}=await openCoreInbox(page,null,{watch:true,inbox:{conversations},diagnostics:opening?.diagnostics});
  const stamp=age=>new Date(Date.now()-age).toISOString().replace(/\.\d{3}Z$/,'Z');
  const messages=Array.from({length:32},(_,i)=>({id:i+1,conversation_id:7,sender_type:'customer',
    text:'Реплика '+(i+1),created_at:stamp(180000)}));
  const second=[{id:65,conversation_id:8,sender_type:'customer',text:'Другой клиент',created_at:stamp(180000)}];
  const digest=last=>String(last).padStart(64,'c');
  const projection=(id,last,draft)=>({ok:true,viewer_id:2,current_source_id:draft?last:null,
    ghost_audit:draft?{state:'ready',draft,viewer_id:2,conversation_id:id,latest_message_id:last,
      last_tourist_message_id:last,expires_at:'9999-12-31 23:59:59',ghost_id:last.toString(16).padStart(64,'0')}:null});
  let pending=0,undecided=0;
  const state={errors,reads:[],checks:[],events:[],draft:'Ранний вариант',add(text) {
    messages.push({id:messages.length+1,conversation_id:7,sender_type:'customer',text,created_at:stamp(0)});
    state.draft=null;
    state.decision=null;
  }};
  const headers={'Cache-Control':'no-store'};
  await page.route('https://manager.invalid/manager/manager3-read.php',route=>{
    const {action,conversation_id:id}=route.request().postDataJSON();
    if(action!=='conversation')return route.fallback();
    state.reads.push(id);
    const conversation=conversations.find(row=>row.id===id);
    const active=id===7?messages:second;
    const last=active.at(-1).id,draft=id===7 ? state.draft : state.other;
    pending=id===7&&!draft ? last : 0;
    undecided=draft?0:last;
    return route.fulfill({headers:{...headers,...(state.compact?{'X-Manager3-Transcript':digest(last)}:{}),
        ...(opening?.owner && id===7?{'X-Manager3-Ghost-Owner':'1'}:{})},
      json:{...projection(id,last,draft),conversation,history:{mode:'latest',has_more:false},messages:active}});
  });
  await page.route('https://manager.invalid/manager/api.php',async route=>{
    const request=route.request(),body=request.postDataJSON();
    expect(request.method()).toBe('POST');
    expect(request.headers()['x-manager3-binding']).toBe('b'.repeat(64));
    if(body.action==='ghost_text_event'){
      state.events.push(body);
      return route.fulfill({headers,json:{ok:true,recorded:true}});
    }
    const {conversation_id:id,latest_message_id:last}=body;
    const waiting=id===7&&last===pending;
    expect(body).toEqual({action:'ghost_watch',cabinet:'manager3',csrf:'a'.repeat(48),foreground:true,
      ...(last===undecided?{include_decision:true}:{}),
      ...(waiting&&state.compact?{transcript_digest:digest(last)}:{}),
      conversation_id:id,latest_message_id:last,...(waiting?{await_ready:true,deadline_hint:true}:{})});
    expect([7,8]).toContain(id);
    state.checks.push([id,last]);
    if(id===7 && hold)await hold;
    const waited=waiting && !!state.onWait;
    if(waited)await state.onWait();
    const changed=last!==(id===7?messages.at(-1).id:65);
    const decision=!changed && id===7 && body.include_decision && state.decision;
    const compact=waiting && state.compact && !changed && !!state.draft;
    if(decision || compact)pending=undecided=0;
    return route.fulfill({headers,json:{ok:true,changed,ready:!changed && !!(id===7?state.draft:state.other),
      ...(compact?{ghost_read:{digest:digest(last),result:{...projection(id,last,state.draft),same_transcript:true}}}:{}),
      ...(waited?{waited:true}:{}),...(decision?{decision}:{})}});
  });
  await page.setViewportSize({width,height:800});
  if(opening){
    // The customer's question predates the first open. There is no old Ghost.
    messages.at(-1).created_at=stamp(250);
    state.compact=opening.compact;
    state.draft=null;
    state.onWait=async()=>{state.draft=opening.answer};
  }
  await page.locator('.m3in-row').first().click();
  if(opening)await expect.poll(()=>state.checks.length).toBeGreaterThan(0);
  else await expect(page.locator('#m3in-ghost-text')).toHaveText(state.draft);
  return state;
}

base('Manager3 Ghost diagnostics observe the owned question before a compact reply, never the next unowned chat',async({page})=>{
  let release;
  const hold=new Promise(resolve=>release=resolve);
  const answer='Проверю вылет',draft='Уточняю даты';
  const state=await openLiveGhost(page,430,hold,{compact:true,owner:true,diagnostics:true,answer});
  const observed={action:'ghost_text_event',event:'observed',conversation_id:7,message_id:32,
    cabinet:'manager3',foreground_ms:expect.any(Number),csrf:'a'.repeat(48)};
  const version={...observed,ghost_id:'20'.padStart(64,'0')};
  const field=page.getByRole('textbox',{name:'Ответ туристу'});
  try {
    await expect.poll(()=>state.events).toEqual([observed]);
    await page.locator('.m3in-write').click();
    await field.fill(draft);
  } finally { release(); }
  await expect.poll(()=>state.events).toEqual([observed,{...version,event:'received'},
    {...version,event:'shown',render_ms:expect.any(Number)}]);
  await expect(field).toHaveValue(draft);
  await expect(page.locator('.m3in-idea')).toHaveText(answer);
  await page.keyboard.press('Escape');
  await page.setViewportSize({width:1440,height:800});
  await page.locator('.m3in-row').last().click();
  await expect.poll(()=>state.checks).toContainEqual([8,65]);
  expect(state.events).toHaveLength(3);
  expect(state.reads).toEqual([7,8]);
  expect(state.errors).toEqual([]);
});

for(const [width,compact] of [[390,true],[1440,false]]){
  base('Manager3 live Ghost arrives during typing on first open via '+(compact?'compact read':'fallback'),async({page})=>{
    let release;
    const hold=new Promise(resolve=>release=resolve);
    const answer='Проверю ближайший вылет.',manual='Сверяю даты поездки.';
    const dialog=page.locator('.m3in-compose'),field=dialog.getByRole('textbox',{name:'Ответ туристу'});
    const idea=dialog.locator('.m3in-idea');
    let state;
    try {
      state=await openLiveGhost(page,width,hold,{compact,answer});
      await page.locator('.m3in-write').click();
      await field.fill(manual);
      await field.evaluate(node=>node.setSelectionRange(2,7));
      await expect(idea).toBeHidden();
      expect(state.events).toEqual([]);
    } finally { release(); }
    await expect.poll(()=>state.events.map(e=>[e.message_id,e.event]),{timeout:5000}).toEqual([[32,'shown']]);
    await expect(idea).toHaveText(answer);
    await expect(idea).toBeInViewport();
    await expect(field).toBeFocused();
    await expect(field).toHaveValue(manual);
    expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([2,7]);
    await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
    expect(state.reads).toEqual(compact?[7]:[7,7]);
    expect(state.errors).toEqual([]);
  });
}

for(const width of [390,430,768,1440]) {
  base('Manager3 live Ghost wakes for a fresh reply without reopening the chat at '+width,async({page})=>{
    const state=await openLiveGhost(page,width);
    let waits=0;
    state.onWait=async()=>{
      ++waits;
      await new Promise(resolve=>setTimeout(resolve,200));
      state.draft='Новый ответ по датам.';
    };
    state.add('Есть вылет завтра?');
    await expect(page.locator('#m3in-ghost-text')).toHaveText('Новый ответ по датам.',{timeout:5000});
    await expect.poll(()=>state.events.filter(event=>event.message_id===33).map(event=>event.event)).toEqual(['shown']);
    expect(waits).toBe(1);
    expect(state.reads).toEqual([7,7,7]);
    expect(state.errors).toEqual([]);
  });

  base('Manager3 live Ghost shows the new text alongside a focused manual answer at '+width,async({page})=>{
    const state=await openLiveGhost(page,width);
    state.compact=width===390 || width===1440;
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'),field=dialog.getByRole('textbox',{name:'Ответ туристу'});
    const idea=dialog.locator('.m3in-idea'),toggle=dialog.locator('.m3in-compare');
    const manual='Проверю цены завтра';
    await field.fill(manual);
    await field.evaluate(node=>node.setSelectionRange(3,8,'backward'));
    await expect(idea).toBeHidden();
    const receipts=()=>state.events.filter(event=>event.message_id>32).map(event=>[event.message_id,event.event]);
    // Cover a suggestion arriving after its question and one already in the fresh transcript.
    for (const id of [33,34]) {
      const answer=id===33?'Проверю рейс на завтра. '.repeat(24).trim():manual;
      state.add(id===33?'Можно завтра? '.repeat(24):'А в выходные?');
      if(id===33)state.onWait=async()=>{state.draft=answer};
      else state.draft=answer;
      await expect.poll(receipts,{timeout:5000}).toEqual(id===33?[[33,'shown']]:[[33,'shown'],[34,'shown']]);
      await expect(idea).toHaveText(answer);
      await expect(idea).toBeInViewport();
      await expect(field).toBeFocused();
      await expect(field).toBeInViewport({ratio:0.98});
      await expect(field).toHaveValue(manual);
      expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd,node.selectionDirection])).toEqual([3,8,'backward']);
      await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
      if(answer===manual)await expect(dialog.locator('.m3in-difference')).toBeHidden();
    }
    await toggle.click();
    await expect(idea).toBeHidden();
    await expect(field).toHaveValue(manual);
    expect(state.reads).toEqual(state.compact?[7,7,7]:[7,7,7,7]);
    expect(state.errors).toEqual([]);
  });
}

for(const [width,decision,text] of [
  [390,'check_offer','Сверьте условия предложения перед ответом'],
  [430,'prepare_selection','Подготовьте подборку по условиям клиента'],
  [768,'no_contact','Сейчас писать клиенту не нужно'],
  [1440,'review','Проверьте запрос перед ответом']
]) {
  base('Manager3 live Ghost keeps a manager decision separate from replies at '+width,async({page})=>{
    const state=await openLiveGhost(page,width);
    const dialog=page.locator('.m3in-compose'),field=dialog.getByRole('textbox',{name:'Ответ туристу'});
    const advice=page.locator('.m3in-chat > .m3in-decision'),inline=dialog.locator('.m3in-decision');
    const manual=width<700?'Собственный текст':'';
    if(manual){
      await page.locator('.m3in-write').click();
      await field.fill(manual);
      await field.evaluate(node=>node.setSelectionRange(3,8));
    }
    state.add('Есть подтверждение?');
    state.decision=decision;
    if(manual)state.onWait=async()=>{};
    await expect(manual?inline:advice).toHaveText('Ghost · '+text,{timeout:5000});
    await expect(manual?inline:advice).toBeInViewport();
    if(!manual)await page.locator('.m3in-write').click();
    await expect(inline).toHaveText('Ghost · '+text);
    // WebKit exposes only the prefixed computed property in some builds.
    await expect.poll(()=>inline.evaluate(node=>{
      const style=getComputedStyle(node);
      return style.getPropertyValue('user-select')||style.getPropertyValue('-webkit-user-select');
    })).toBe('none');
    await expect(field).toBeFocused();
    await expect(field).toHaveValue(manual);
    if(manual)expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([3,8]);
    await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
    await expect(dialog.locator('.m3in-idea')).toBeEmpty();
    await expect(page.locator('.m3in-ghost')).toHaveCount(0);
    await expect.poll(()=>state.checks.filter(([,id])=>id===33).length).toBeGreaterThan(1);
    expect(state.events.filter(event=>event.message_id===33)).toEqual([]);
    expect(state.reads).toEqual([7,7]);
    if(width===1440){
      await dialog.getByText('К диалогу',{exact:true}).click();
      await page.locator('.m3in-row').last().click();
      await expect(page.locator('.m3in-history')).toContainText('Другой клиент');
      await expect(page.locator('.m3in-decision')).toHaveCount(0);
      expect(state.errors).toEqual([]);
      return;
    }
    state.add('И ещё один вопрос');
    await expect(dialog.locator('.m3in-question')).toHaveText('И ещё один вопрос');
    await expect(inline).toHaveCount(0);
    await expect(advice).toHaveCount(0);
    await expect(field).toHaveValue(manual);
    await expect(field).toBeFocused();
    expect(state.errors).toEqual([]);
  });
}

for(const width of [390,1160]) {
  base('Manager3 live Ghost replaces an old proposal in place and preserves manual trips at '+width,async({page})=>{
    const state=await openLiveGhost(page,width);
    const history=page.locator('.m3in-history'),hint=page.locator('#m3in-ghost-text');
    const top=await history.evaluate(node=>{node.scrollTop=180;return node.scrollTop});
    expect(top).toBeGreaterThan(0);
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'),pick=dialog.getByLabel('Поездка',{exact:true});
    const field=dialog.getByRole('textbox',{name:'Ответ туристу'});
    await field.fill('Ответ по первой поездке');
    await pick.selectOption('new');
    await dialog.locator('.m3in-bind').click();
    await field.fill('Ответ по второй поездке');
    await field.evaluate(node=>node.setSelectionRange(2,7));
    state.add('Можно на неделю позже?');
    await expect(history.locator('article').last()).toContainText('Можно на неделю позже?');
    await expect(hint).toHaveCount(0);
    await expect(dialog.locator('.m3in-question')).toHaveText('Можно на неделю позже?');
    await expect(dialog.locator('.m3in-bind')).toHaveAttribute('aria-pressed','false');
    state.draft='Проверяю вылет на неделю позже.';
    await expect(hint).toHaveText(state.draft);
    await expect(field).toBeFocused();
    await expect(field).toHaveValue('Ответ по второй поездке');
    expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([2,7]);
    await expect(pick).toHaveValue('1');
    await pick.selectOption('0');
    await expect(field).toHaveValue('Ответ по первой поездке');
    await dialog.getByText('К диалогу',{exact:true}).click();
    await expect(hint).toBeInViewport();
    await expect.poll(()=>state.events.filter(event=>event.message_id===33).map(event=>event.event)).toEqual(['shown']);
    expect(await history.evaluate(node=>node.scrollTop)).toBe(top);
    expect(state.checks).toContainEqual([7,32]);
    expect(state.checks).toContainEqual([7,33]);
    expect(state.reads).toEqual([7,7,7]);
    expect(state.errors).toEqual([]);
  });
}

base('Manager3 live Ghost retires an unedited insertion when the next answer is already ready',async({page})=>{
  const state=await openLiveGhost(page,390);
  await page.locator('.m3in-write').click();
  const dialog=page.locator('.m3in-compose'),field=dialog.getByRole('textbox',{name:'Ответ туристу'});
  await dialog.getByText('Вставить Ghost').click();
  await expect(field).toHaveValue(state.draft);
  state.add('Есть более поздний рейс?');
  state.draft='Проверяю вечерний рейс.';
  await expect(dialog.locator('.m3in-idea')).toHaveText(state.draft,{timeout:5000});
  await expect(field).toHaveValue('');
  await expect(dialog.locator('.m3in-question')).toHaveText('Есть более поздний рейс?');
  await dialog.getByText('Вставить Ghost').click();
  await expect(field).toHaveValue(state.draft);
  await expect.poll(()=>state.events.filter(event=>event.message_id===33).map(event=>event.event))
    .toEqual(['shown','accepted']);
  expect(state.reads).toEqual([7,7]);
  expect(state.errors).toEqual([]);
});

base('Manager3 live Ghost ignores the previous chat, picks up late replies and pauses on blur',async({page})=>{
  await page.clock.install();
  let release;
  const hold=new Promise(resolve=>release=resolve);
  const state=await openLiveGhost(page,1160,hold);
  try {
    await expect.poll(()=>state.checks).toEqual([[7,32]]);
    await page.clock.fastForward(1100);
    expect(state.checks).toEqual([[7,32]]);
    state.add('Вопрос из предыдущего диалога');
    await page.locator('.m3in-row').last().click();
    await expect(page.locator('.m3in-history')).toContainText('Другой клиент');
  } finally { release(); }
  await expect.poll(()=>state.checks).toContainEqual([8,65]);
  // The unanswered message in the newly selected chat is already three minutes old.
  state.other='Отдельная подсказка для второго клиента.';
  await expect(page.locator('#m3in-ghost-text')).toHaveText(state.other);
  expect(state.reads).toEqual([7,8,8]);
  expect(state.checks.filter(([id])=>id===7)).toHaveLength(1);
  await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
  const before=state.checks.length;
  await page.clock.fastForward(15000);
  await expect(page.locator('.m3in-ghost,.m3in-bubble,.m3in-row')).toHaveCount(0);
  expect(state.checks).toHaveLength(before);
  expect(state.errors).toEqual([]);
});

base('Manager3 live Ghost clocks only the current uninterrupted foreground conversation',async({page})=>{
  await page.clock.install();
  const state=await openLiveGhost(page,1160);
  const elapsed=id=>state.events.find(body=>body.message_id===id && body.event==='shown')?.foreground_ms;
  await expect.poll(()=>elapsed(32)).toBeLessThan(60000);
  await page.clock.fastForward(65000);
  await page.locator('.m3in-recheck').click();
  await expect(page.locator('#m3in-ghost-text')).toHaveText(state.draft);
  state.add('Можно на неделю позже?');
  state.draft='Проверю другие даты.';
  await expect.poll(()=>elapsed(33)).toBe(60000);
  await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
  await expect(page.locator('.m3in-row')).toHaveCount(0);
  state.add('А если на две недели?');
  state.draft='Проверю сразу оба варианта.';
  await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await page.locator('.m3in-row').first().click();
  await expect.poll(()=>elapsed(34)).toBeLessThan(60000);
  await page.clock.fastForward(65000);
  state.other='Отдельная подсказка для второго клиента.';
  await page.locator('.m3in-row').last().click();
  await expect.poll(()=>elapsed(65)).toBeLessThan(60000);
  expect(state.errors).toEqual([]);
});

for(const width of [390,1160]) {
  base('Manager3 records visible Ghost text and real insertion once at '+width,async({page})=>{
    const ghostId='c'.repeat(64),draft='Проверю цены.\r\nСкоро напишу.',events=[];
    const {errors}=await openCoreInbox(page,null,{prepared:width===1160,ghostId,draft,size:2});
    await page.route('https://manager.invalid/manager/api.php',async route=>{
      const request=route.request();
      expect(request.method()).toBe('POST');
      expect(request.headers()['x-manager3-binding']).toBe('b'.repeat(64));
      events.push(request.postDataJSON());
      await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,recorded:true}});
    });
    await page.setViewportSize({width,height:800});
    const hidden=await page.addStyleTag({content:'#m3in-ghost-text{display:none!important}'});
    await page.locator('.m3in-row').click();
    const hint=page.locator('#m3in-ghost-text');
    await expect(hint).toHaveText(draft,{timeout:10000});
    const painted=()=>page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));
    await painted();
    expect(events).toEqual([]);
    if(width===390) {
      // The panel remains hidden. Only the text inside the open editor is visible.
      await page.locator('.m3in-write').click();
      await expect(page.locator('.m3in-idea')).toBeVisible();
    } else {
      await page.evaluate(()=>{
        const cover=document.createElement('div');
        cover.id='cover';
        cover.style.cssText='position:fixed;inset:0;z-index:9999;background:white';
        document.body.append(cover);
      });
      await hidden.evaluate(node=>node.remove());
      await expect(hint).toBeVisible();
      await painted();
      expect(events).toEqual([]);
      await page.locator('#cover').evaluate(node=>node.remove());
    }
    const expected=event=>({action:'ghost_text_event',event,ghost_id:ghostId,cabinet:'manager3',
      ...(event==='shown'?{foreground_ms:expect.any(Number)}:{}),
      csrf:'a'.repeat(48),conversation_id:7,message_id:2});
    await expect.poll(()=>events).toEqual([expected('shown')]);
    if(width===1160) {
      await page.locator('.m3in-ghost-toggle').click();
      await page.locator('.m3in-ghost-toggle').click();
      await page.locator('.m3in-write').click();
    }
    const insert=page.getByRole('button',{name:'Вставить Ghost'});
    const field=page.getByRole('textbox',{name:'Ответ туристу'});
    await insert.click();
    await expect(field).toHaveValue(draft.replace('\r',''));
    await expect.poll(()=>events).toEqual([expected('shown'),expected('accepted')]);
    await field.fill('');
    await insert.click();
    await painted();
    expect(events).toHaveLength(2);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ghost diagnostics identify a media dialog covering a late draft until it closes',async({page})=>{
  await page.clock.install();
  let release;
  const pending=new Promise(resolve=>release=resolve);
  const events=[],attachments=[{type:'file',index:0,revision:'2'.repeat(64)}];
  const {calls,errors}=await openCoreInbox(page,pending,{diagnostics:true,ghostId:'c'.repeat(64),attachments,size:2});
  await page.setViewportSize({width:768,height:800});
  await page.route('https://manager.invalid/manager/api.php',route=>{
    const body=route.request().postDataJSON();
    events.push([body.event,body.reason]);
    return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,recorded:true}});
  });
  const viewer=page.locator('.m3in-viewer');
  try {
    await page.locator('.m3in-row').click();
    await expect(page.locator('.m3in-file')).toBeVisible();
    await page.clock.fastForward(2000);
    await expect.poll(()=>calls.length).toBe(4);
    await page.locator('.m3in-file').click();
    await expect(viewer).toBeVisible();
  } finally { release(); }
  await expect.poll(()=>events).toEqual([['received',undefined],['blocked','media']]);
  await viewer.locator('button').click();
  await expect.poll(()=>events).toEqual([['received',undefined],['blocked','media'],['shown',undefined]]);
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','conversation','attachment']);
  expect(errors).toEqual([]);
});

for(const confirmed of [true,false]) {
  base('Manager3 Ghost diagnostics keep first visibility across a covered rerender and '+(confirmed?'confirmation':'lost receipts'),async({page})=>{
    await page.clock.install();
    const ghostId='e'.repeat(64),events=[];
    const {calls,errors}=await openCoreInbox(page,null,{prepared:true,diagnostics:true,ghostId,size:2});
    await page.setViewportSize({width:confirmed?390:1440,height:800});
    let release;
    const pending=new Promise(resolve=>release=resolve);
    await page.route('https://manager.invalid/manager/api.php',async route=>{
      const request=route.request(),body=request.postDataJSON();
      expect(request.headers()['x-manager3-binding']).toBe('b'.repeat(64));
      events.push(body);
      if(body.event==='received')await pending;
      return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,recorded:confirmed}});
    });
    const stages=()=>events.map(body=>body.event);
    await page.addStyleTag({content:'body.covered .m3in-ghost:after{content:"";position:absolute;inset:0;background:white;z-index:9999}body.covered .m3in-ghost{position:relative}'});
    await page.evaluate(()=>document.body.classList.add('covered'));
    try {
      await page.locator('.m3in-row').click();
      await expect.poll(stages).toEqual(['received','blocked']);
      await page.clock.fastForward(2500);
      await page.locator('.m3in-recheck').click();
      await expect(page.locator('#m3in-ghost-text')).toHaveText('Какие даты?');
      await page.evaluate(()=>document.body.classList.remove('covered'));
      await expect.poll(stages).toContain('shown');
    } finally { release(); }
    await page.locator('.m3in-write').click();
    await page.getByRole('button',{name:'Вставить Ghost'}).click();
    await expect(page.getByRole('textbox',{name:'Ответ туристу'})).toHaveValue('Какие даты?');
    const final=confirmed?['received','blocked','shown','accepted']:['received','blocked','shown','shown','visible'];
    await expect.poll(stages).toEqual(final);
    await page.clock.fastForward(5000);
    const {render_ms,foreground_ms}=events[2];
    expect(Number.isInteger(render_ms)).toBe(true);
    expect(render_ms).toBeGreaterThanOrEqual(2500);
    expect(render_ms).toBeLessThanOrEqual(foreground_ms);
    expect(events).toEqual(final.map(event=>({action:'ghost_text_event',event,ghost_id:ghostId,cabinet:'manager3',
      csrf:'a'.repeat(48),conversation_id:7,message_id:2,
      ...(event==='received'?{foreground_ms:expect.any(Number)}:{}),
      ...(event==='blocked'?{reason:'covered'}:{}),
      ...(event==='shown'?{foreground_ms,render_ms}:{}),
      ...(event==='visible'?{render_ms}:{})
    })));
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','conversation']);
    expect(errors).toEqual([]);
  });
}

for(const failure of ['network','unconfirmed','folded','exit','denied']) {
  base('Manager3 retries only a current visible Ghost impression once after '+failure,async({page})=>{
    await page.clock.install();
    const ghostId='b'.repeat(64),events=[];
    const {errors}=await openCoreInbox(page,null,{prepared:true,ghostId,size:2});
    let release;
    const pending=new Promise(resolve=>release=resolve);
    await page.route('https://manager.invalid/manager/api.php',async route=>{
      events.push(route.request().postDataJSON());
      if(events.length===1)await pending;
      if(failure==='network' && events.length===1)return route.abort();
      return route.fulfill({status:failure==='denied'?403:200,headers:{'Cache-Control':'no-store'},
        json:{ok:true,recorded:events.length>1 && failure!=='unconfirmed'}});
    });
    const toggle=page.locator('.m3in-ghost-toggle');
    try {
      await page.locator('.m3in-row').click();
      await expect.poll(()=>events.length).toBe(1);
      if(failure==='folded')await toggle.click();
      if(failure==='exit')await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
      await page.clock.fastForward(2500);
      expect(events).toHaveLength(1);
    } finally { release(); }
    if(failure==='denied')await expect(page.locator('#m3in-ghost-text')).toHaveCount(0);
    if(failure==='folded') {
      await page.clock.fastForward(5000);
      expect(events).toHaveLength(1);
      await toggle.click();
    }
    const expected=['exit','denied'].includes(failure)?1:2;
    await expect.poll(()=>events.length).toBe(expected);
    await page.clock.fastForward(10000);
    expect(Number.isInteger(events[0].foreground_ms)).toBe(true);
    expect(events).toEqual(Array.from({length:expected},()=>({action:'ghost_text_event',event:'shown',
      foreground_ms:events[0].foreground_ms,
      csrf:'a'.repeat(48),cabinet:'manager3',conversation_id:7,message_id:2,ghost_id:ghostId})));
    expect(errors).toEqual([]);
  });
}

base('Manager3 never retries an impression superseded by the next customer input',async({page})=>{
  await page.clock.install();
  const state=await openLiveGhost(page,1160),attempts=[];
  let release;
  const pending=new Promise(resolve=>release=resolve);
  await page.route('https://manager.invalid/manager/api.php',async route=>{
    const body=route.request().postDataJSON();
    if(body.action!=='ghost_text_event' || body.message_id<33)return route.fallback();
    attempts.push(body.message_id);
    if(body.message_id===33)await pending;
    return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,recorded:body.message_id===34}});
  });
  try {
    state.add('Есть ночной рейс?');
    state.draft='Проверю ночной рейс.';
    await expect.poll(()=>attempts).toEqual([33]);
    state.add('А утром?');
    state.draft='Проверю утренние рейсы.';
    await expect.poll(()=>attempts).toEqual([33,34]);
  } finally { release(); }
  await page.clock.fastForward(5000);
  expect(attempts).toEqual([33,34]);
  expect(state.errors).toEqual([]);
});

for(const outcome of ['unconfirmed','offline','replaced','denied','exit']) {
  base('Manager3 insertion during a pending Ghost impression with outcome '+outcome,async({page})=>{
    await page.clock.install();
    const state=await openLiveGhost(page,1160),events=[];
    let release;
    const pending=new Promise(resolve=>release=resolve);
    await page.route('https://manager.invalid/manager/api.php',async route=>{
      const {action,event,message_id:id}=route.request().postDataJSON();
      if(action!=='ghost_text_event' || id<33)return route.fallback();
      events.push([id,event]);
      const first=events.length===1;
      if(first)await pending;
      if(first && outcome==='offline')return route.abort();
      return route.fulfill({status:first && outcome==='denied'?403:200,
        headers:{'Cache-Control':'no-store'},json:{ok:true,recorded:!first}});
    });
    const dialog=page.locator('.m3in-compose');
    try {
      state.add('Можно на неделю позже?');
      state.draft='Проверяю другие даты.';
      await expect.poll(()=>events).toEqual([[33,'shown']]);
      await page.locator('.m3in-write').click();
      await dialog.getByText('Вставить Ghost').click();
      await expect(dialog.locator('textarea')).toHaveValue(state.draft);
      await expect(dialog.locator('.m3in-idea')).toBeHidden();
      expect(events).toEqual([[33,'shown']]);
      if(outcome==='exit')await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
      if(outcome==='replaced') {
        state.add('Есть ночной рейс?');
        state.draft='Проверяю рейсы.';
        await expect.poll(()=>events).toEqual([[33,'shown'],[34,'shown']]);
      }
    } finally { release(); }
    if(outcome==='denied')await expect(dialog).toHaveCount(0);
    const expected=[[33,'shown']];
    if(outcome==='replaced')expected.push([34,'shown']);
    if(outcome==='offline' || outcome==='unconfirmed')expected.push([33,'shown'],[33,'accepted']);
    await expect.poll(()=>events).toEqual(expected);
    await page.clock.fastForward(5000);
    expect(events).toEqual(expected);
    expect(state.errors).toEqual([]);
  });
}

base('Manager3 can confirm a failed impression on actual insertion without losing the draft',async({page})=>{
  const {errors}=await openCoreInbox(page,null,{prepared:true,ghostId:'e'.repeat(64),size:2});
  const events=[];
  await page.route('https://manager.invalid/manager/api.php',route=>{
    events.push(route.request().postDataJSON().event);
    return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,recorded:events.length!==1}});
  });
  await page.locator('.m3in-row').click();
  await expect.poll(()=>events).toEqual(['shown']);
  await page.locator('.m3in-write').click();
  await page.getByRole('button',{name:'Вставить Ghost'}).click();
  await expect(page.getByRole('textbox',{name:'Ответ туристу'})).toHaveValue('Какие даты?');
  await expect.poll(()=>events).toEqual(['shown','shown','accepted']);
  expect(errors).toEqual([]);
});

base('Manager3 discards hidden Ghost observation on exit and ignores audits without an owner receipt',async({page})=>{
  for(const ghostId of ['d'.repeat(64),undefined]) {
    const events=[];
    const {errors}=await openCoreInbox(page,null,{prepared:true,ghostId,size:2});
    await page.route('https://manager.invalid/manager/api.php',route=>{
      events.push(route.request().postDataJSON());
      return route.abort();
    });
    if(ghostId)await page.addStyleTag({content:'#m3in-ghost-text{display:none!important}'});
    await page.locator('.m3in-row').click();
    await expect(page.locator('#m3in-ghost-text')).toHaveCount(1);
    if(!ghostId) {
      await page.locator('.m3in-write').click();
      await page.getByRole('button',{name:'Вставить Ghost'}).click();
    }
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(page.locator('#m3in-ghost-text')).toHaveCount(0);
    expect(events).toEqual([]);
    expect(errors).toEqual([]);
  }
});

for (const width of [390,1160]) {
  base('Manager3 opens the visible photo once and loads other files only on demand at '+width,async({page})=>{
    const attachments=['image','audio','video','file'].map((type,index)=>({type,index,revision:String(index).repeat(64)}));
    const {calls,errors}=await openCoreInbox(page,null,{attachments,size:2,messageAge:180000});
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
      // The deliberately invalid MP4 replaces the player asynchronously.
      // Check its fallback before clicking the re-centred dialog's close button.
      if(index===2) await expect(dialog.locator('.m3in-content')).toContainText('Просмотр недоступен. Можно скачать файл.');
      await dialog.locator('button').click();
      await expect(dialog).toHaveCount(0);
      expect(reads()).toBe(index+1);
    }
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(page.locator('.m3in-files,.m3in-viewer')).toHaveCount(0);
    expect(errors).toEqual([]);
  });
}

base('Manager3 opens the admitted inbox without waiting for the navigation script',async({page})=>{
  let finish;
  const shellWait=new Promise(done=>finish=done);
  const started=page.waitForRequest(req=>req.url().includes('asset=manager3.js'));
  const ready=openCoreInbox(page,null,{shellWait,messageAge:180000});
  await started;
  try {
    await expect(page.locator('.m3in-row')).toBeVisible({timeout:3000});
    await page.locator('.m3in-row').click();
    await expect(page.locator('.m3in-history')).toContainText('Сообщение 49');
  } finally {
    finish();
    await ready;
  }
  const {calls,errors}=await ready;
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);
});

function releaseFixture(testInfo,version3=false) {
  const home=testInfo.outputPath('style-fixture');
  const app=path.join(home,'app');
  fs.mkdirSync(app,{recursive:true});
  const hash=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
  const core={};
  const inputs=['manager3/workspace.php','manager3/assets/manager3.js',
    ...['reader','session','transport','inbox','start'].map(name=>'manager3/manager3-'+name+'.mjs')];
  if(version3) inputs.push('services/Manager3WorkspaceAssets.php','services/Manager3PreviewAccess.php',
    'manager3/assets/release.php','manager3/assets/manager3.css','manager3/manager3-inbox.css');
  for(const file of inputs){
    const bytes=fs.readFileSync(path.join(root,file));
    core[file]=hash(bytes);
    fs.mkdirSync(path.dirname(path.join(app,file)),{recursive:true});
    fs.writeFileSync(path.join(app,file),bytes);
  }
  const files={
    'manager3.css':fs.readFileSync(path.join(root,'manager3/assets/manager3.css'),'utf8')+'\nbody{--shell-proof:ready}',
    'reader.css':fs.readFileSync(path.join(root,'manager3/manager3-inbox.css'),'utf8')+'\n.m3in-row{--inbox-proof:ready}'
  };
  if(version3) {
    // Use the canonical PHP bundle. Mark both scripts so a bundled fallback
    // or a mixed page cannot satisfy the browser checks.
    const {assets}=corePage(app,'https://manager.invalid');
    files['manager3.js']=assets['manager3.js'][1]+'\ndocument.body.dataset.shellProof="v3";';
    files['reader.js']=assets['reader.js'][1]+'\ndocument.body.dataset.readerProof="v3";';
  }
  const hashes=Object.fromEntries(Object.entries(files).map(([name,body])=>[name,hash(body)]));
  const revision='b'.repeat(40);
  const wire=JSON.stringify({schema:version3?'anytour.manager3-ui.v3':'anytour.manager3-ui.v2',base:revision,core,assets:hashes});
  const version=hash(wire)+'-'+hash(revision);
  const registry=path.join(home,'max-search-bot-private-logs','manager3-ui-releases');
  const dir=path.join(registry,version);
  fs.mkdirSync(dir,{recursive:true});
  fs.writeFileSync(path.join(dir,'manifest.json'),wire);
  for(const [name,bytes] of Object.entries(files))fs.writeFileSync(path.join(dir,name),bytes);
  fs.writeFileSync(path.join(registry,'operation.lock'),'');
  fs.symlinkSync(dir,path.join(registry,'current'));
  return {app,version,hashes,pointer:path.join(registry,'current')};
}

base('Manager3 reads both styles from one version while CORE opens the conversation',async({page},testInfo)=>{
  const {calls,errors}=await openCoreInbox(page,null,{release:releaseFixture(testInfo),messageAge:180000});
  const row=page.locator('.m3in-row');
  await expect(page.locator('body')).toHaveCSS('--shell-proof','ready');
  await expect(row).toHaveCSS('--inbox-proof','ready');
  await row.click();
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 runs all four v3 assets and returns to bundled without replacing an open answer',async({page},testInfo)=>{
  const release=releaseFixture(testInfo,true);
  const {calls,errors}=await openCoreInbox(page,null,{release,prepared:true,size:2});
  const body=page.locator('body'), row=page.locator('.m3in-row');
  await expect(body).toHaveCSS('--shell-proof','ready');
  await expect(row).toHaveCSS('--inbox-proof','ready');
  await expect(body).toHaveAttribute('data-shell-proof','v3');
  await expect(body).toHaveAttribute('data-reader-proof','v3');
  await row.click();
  await page.locator('.m3in-write').click();
  const field=page.getByLabel('Ответ туристу');
  await page.getByText('Вставить Ghost',{exact:true}).click();
  await expect(field).toHaveValue('Какие даты?');
  await field.fill('Уточните даты и город вылета.');

  // Simulate the publisher returning the isolated registry to bundled.
  // Keep the original document alive, then read a new page from the same APP.
  fs.unlinkSync(release.pointer);
  await expect(field).toHaveValue('Уточните даты и город вылета.');
  await page.locator('.m3in-check').click();
  await expect(page.locator('.m3in-answer')).toHaveText('Уточните даты и город вылета.');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);

  await page.unrouteAll({behavior:'wait'});
  const restored=await openCoreInbox(page,null,{release:{app:release.app,hashes:{}},messageAge:180000});
  await expect(body).not.toHaveAttribute('data-shell-proof');
  await expect(body).not.toHaveAttribute('data-reader-proof');
  await expect(body).not.toHaveCSS('--shell-proof','ready');
  await expect(row).not.toHaveCSS('--inbox-proof','ready');
  await row.click();
  await page.locator('.m3in-write').click();
  await expect(field).toHaveValue('');
  expect(restored.calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  expect(restored.errors).toEqual([]);
});

for(const target of ['heading','settings','dismissed settings','back','back on refresh','row']) {
  base('Manager3 retains focus after a delayed chat read: '+target,async({page})=>{
    // Keep automatic Ghost follow-ups out of the delayed read.
    const {calls,errors}=await openCoreInbox(page,null,{messageAge:180000});
    const width=target==='row'?701:target==='heading'?700:390;
    await page.setViewportSize({width,height:700});
    const refresh=target==='back on refresh';
    const row=page.locator('.m3in-row');
    if(refresh) {
      await row.press('Enter');
      await expect(page.locator('.m3in-head h2')).toBeFocused();
    }
    let release;
    const pending=new Promise(resolve=>{release=resolve});
    await page.route('**/manager/manager3-read.php',async route=>{
      await pending;
      await route.fallback();
    },{times:1});
    const back=page.locator('.m3in-back'), menu=page.locator('.m3-menu');
    const summary=menu.locator('summary'), theme=menu.getByRole('radio').first();
    try {
      await (refresh?page.locator('.m3in-recheck'):row).press('Enter');
      await expect(page.locator('.m3in-chat')).toContainText('Загружаем переписку');
      if(target.includes('settings')) {
        await summary.press('Enter');
        await theme.focus();
        if(target==='dismissed settings')await page.keyboard.press('Escape');
      } else if(target.startsWith('back')) await back.focus();
    } finally {release();}
    await expect(page.locator('.m3in-history article')).toHaveCount(50);
    const expected={settings:theme,'dismissed settings':summary,heading:page.locator('.m3in-head h2'),
      row,back,'back on refresh':back};
    await expect(expected[target]).toBeFocused({timeout:1000});
    expect(await menu.evaluate(node=>node.open)).toBe(target==='settings');
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation',...(refresh?['conversation']:[])]);
    if(target.startsWith('back')) {
      await page.keyboard.press('Enter');
      await expect(row).toBeFocused();
      expect(calls.map(([action])=>action).at(-1)).toBe('inbox');
    }
    expect(errors).toEqual([]);
  });
}

base('Manager3 inbox keyboard hands Escape to open settings without focusing search',async({page})=>{
  const {calls,errors}=await openCoreInbox(page);
  const menu=page.locator('.m3-menu'), summary=menu.locator('summary');
  await summary.click();
  await expect(menu).toHaveAttribute('open','');
  await page.locator('.m3in-row').focus();
  await page.locator('.m3in-search').evaluate(el=>el.addEventListener('focus',()=>el.dataset.visited='yes'));
  await page.keyboard.press('Escape');
  await expect(summary).toBeFocused();
  await expect(menu).not.toHaveAttribute('open','');
  expect(await page.locator('.m3in-search').getAttribute('data-visited')).toBeNull();
  expect(calls.map(([action])=>action)).toEqual(['session','inbox']);
  expect(errors).toEqual([]);
});

for (const width of [320,390]) {
  base('Manager3 keeps question, caret and preview visible when the editor shrinks at '+width,async({page})=>{
    const question='Вылет из Казани. '.repeat(24)+'Багаж входит в цену на троих?';
    const draft='Проверю багаж.\n'.repeat(12)+'Напишу итог.';
    const inbox={conversations:[replyIdea(question,{latest_message_id:1}),replyIdea('Какие даты?',{id:8,display_name:'Иван'})]};
    const {calls,errors}=await openCoreInbox(page,null,{size:1,question,draft,prepared:true,inbox});
    await page.setViewportSize({width,height:844});
    await page.locator('.m3in-row').filter({hasText:'Гость'}).click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const origin=dialog.locator('.m3in-question'), check=dialog.locator('.m3in-check');
    await dialog.getByText('Вставить Ghost').click();
    await page.keyboard.insertText(' Спасибо!');
    await page.setViewportSize({width,height:420});
    await expect(field).toBeFocused();
    await expect(field).toHaveValue(draft+' Спасибо!');
    for (const control of [origin,field,check,dialog.getByText(/черновики удалятся/i)]) {
      await expect(control).toBeInViewport({ratio:0.99});
    }
    await expect.poll(()=>field.evaluate(el=>el.selectionEnd===el.value.length &&
      el.scrollHeight-el.scrollTop<=el.clientHeight+1)).toBe(true);
    await expect(origin).toHaveText(question);
    const height=await origin.evaluate(el=>el.clientHeight);
    await dialog.getByRole('button',{name:'Развернуть вопрос'}).click();
    expect(await origin.evaluate(el=>el.clientHeight)).toBeGreaterThan(height);
    await origin.focus();
    await page.keyboard.press('End');
    await expect.poll(()=>origin.evaluate(el=>el.scrollHeight>el.clientHeight &&
      el.scrollHeight-el.scrollTop<=el.clientHeight+1)).toBe(true);
    await dialog.getByRole('button',{name:'Свернуть вопрос'}).click();
    await check.click();
    await expect(dialog.locator('.m3in-answer')).toHaveText(draft+' Спасибо!');
    await expect(dialog.locator('.m3in-answer')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(dialog.locator('.m3in-next')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(check).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(field).toBeFocused();
    await expect(field).toBeInViewport({ratio:0.99});
    await dialog.getByRole('button',{name:'Развернуть вопрос'}).click();
    await page.setViewportSize({width,height:240});
    await field.focus();
    await expect(field).toBeInViewport({ratio:0.99});
    await page.keyboard.press('Tab');
    await expect(check).toBeFocused();
    await expect(check).toBeInViewport({ratio:0.99});
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

async function openCoreChat(page,waitForGhost,options) {
  const {calls,errors,size}=await openCoreInbox(page,waitForGhost,options);
  await page.locator('.m3in-row').click();
  const history=page.locator('.m3in-history');
  await expect(history.locator('article')).toHaveCount(size);
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  return {calls,errors,history};
}

async function searchHit(page) {
  return page.evaluate(()=>{
    const highlight=CSS.highlights.get('m3in-current');
    if (!highlight) return null;
    const [range]=highlight;
    const box=document.querySelector('.m3in-history').getBoundingClientRect();
    const hit=range.getBoundingClientRect();
    return {text:range.toString(),before:range.startContainer.data.slice(0,range.startOffset),
      after:range.endContainer.data.slice(range.endOffset),count:highlight.size,
      visible:hit.bottom>box.top && hit.top<box.bottom};
  });
}

base('Manager3 dialogue search navigates loaded messages locally with literal IME input at 320px',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    // Older engines use one plain-text mark in place of the CSS Highlight API.
    Object.defineProperty(window,'Highlight',{value:undefined});
    window.snapshot={history:{mode:'latest',has_more:true},messages:Array.from({length:40},(_,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',created_at:'2026-01-01T23:32:00Z',
      text:i===2?'текст '.repeat(300)+'<b> Перелёт [1]':i===26?'Перелет [1] обратно':'Вопрос '+i}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history'),hit=history.locator('mark');
  const top=await history.evaluate(node=>node.scrollTop);
  const open=page.getByRole('button',{name:'Поиск в диалоге'});
  await open.click({timeout:2000});
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await expect(find).toBeFocused();
  await expect(page.locator('.m3in-find')).toContainText('Поиск по загруженным сообщениям');
  await find.fill('Клиент');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await find.evaluate(node=>{
    node.value='ПЕРЕЛЕТ [1]';
    node.dispatchEvent(new InputEvent('input',{isComposing:true}));
  });
  await expect(hit).toHaveCount(0);
  await find.dispatchEvent('compositionend');
  await expect(hit).toHaveText('Перелет [1]');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 2');
  await find.dispatchEvent('keydown',{key:'Enter',isComposing:true});
  await expect(page.locator('.m3in-count')).toHaveText('1 из 2');
  await find.press('Enter');
  await expect(hit).toHaveText('Перелёт [1]');
  await expect(hit).toBeInViewport();
  await page.setViewportSize({width:670,height:360});
  await expect(hit).toBeInViewport({timeout:1500});
  await page.setViewportSize({width:320,height:700});
  await expect(hit).toBeInViewport({timeout:1500});
  await expect(history.locator('b')).toHaveCount(0);
  await find.press('Enter');
  await expect(hit).toHaveText('Перелет [1]');
  await find.press('Shift+Enter');
  await expect(hit).toHaveText('Перелёт [1]');
  await page.getByRole('button',{name:'К совпадению ниже'}).click();
  await expect(hit).toHaveText('Перелет [1]');
  await page.getByRole('button',{name:'К совпадению выше'}).click();
  await expect(hit).toHaveText('Перелёт [1]');
  expect(await page.locator('.m3in-find').evaluate(node=>node.scrollWidth<=node.clientWidth)).toBe(true);
  const locate=page.getByRole('button',{name:'2 из 2. Вернуться к текущему совпадению'});
  const original=await hit.elementHandle();
  await history.evaluate(node=>node.scrollTop=node.scrollHeight);
  await expect(hit).not.toBeInViewport();
  await locate.press('Space');
  await expect(locate).toBeFocused();
  await expect(hit).toBeInViewport();
  expect(await original.evaluate(node=>node.isConnected)).toBe(true);
  await find.press('Escape');
  await expect(open).toBeFocused();
  await expect(hit).toHaveCount(0);
  expect(await history.evaluate(node=>node.scrollTop)).toBe(top);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 dialogue search still revokes the chat if a fallback mark was externally removed',async({page})=>{
  await openInbox(page,960);
  await page.evaluate(()=>{Object.defineProperty(window,'Highlight',{value:undefined});});
  await page.locator('.m3in-row').first().click();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Вопрос');
  await page.locator('mark').evaluate(node=>{
    node.replaceWith(node.textContent);
    sessionEvents.dispatchEvent(new Event('change'));
  });
  await expect(page.locator('main')).toHaveText('Просмотр закрыт. Откройте кабинет заново.',{timeout:1000});
});

base('Manager3 inbox search never joins a contact to an unrelated price or destination',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.rows=[
      {...rows[0],display_name:'Заявка 125',last_preview_text:'000 ₽ остаток'},
      {...rows[1],display_name:'Анна',last_preview_text:'125\u202f000 ₽ за двоих'},
      {...rows[2],display_name:'Иван Шарм',last_preview_text:'эль-Шейх'},
      {...rows[3],display_name:'Шарм эль-Шейх',last_preview_text:'Вопрос'}
    ];
  });
  await page.locator('.m3in-refresh').click();
  const results=page.locator('.m3in-row strong'), search=page.locator('.m3in-search');
  await expect(results).toHaveCount(4);
  await search.fill('000 ₽');
  await expect(results).toHaveText(['Заявка 125','Анна']);
  await search.fill('125 000 ₽');
  await expect(results).toHaveText(['Анна'],{timeout:1000});
  await expect(page.locator('.m3in-filters')).toHaveCount(0);
  await search.fill('шарм эль-шейх');
  await expect(results).toHaveText(['Шарм эль-Шейх']);
  await search.fill('ЗАЯВКА 125');
  await expect(results).toHaveText(['Заявка 125']);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 keeps Greek destination prefixes through a word-final sigma',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.rows=['ΚΟΣΤΑ','Κως','ΚΟΣ','ΚΟΤΑ'].map((display_name,i)=>({...rows[i],display_name}));
  });
  await page.locator('.m3in-refresh').click();
  const results=page.locator('.m3in-row strong'), search=page.locator('.m3in-search');
  await expect(results).toHaveCount(4);
  for (const query of ['ΚΟΣ','κοσ','κος']) {
    await search.fill(query);
    await expect(results).toHaveText(['ΚΟΣΤΑ','ΚΟΣ'],{timeout:1000});
  }
  await search.fill('ΚΟΣΤ');
  await expect(results).toHaveText(['ΚΟΣΤΑ']);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 inbox matches decomposed Russian letters in names, previews and queries',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.rows=rows.slice(0,3);
    rows[0].display_name='Андреи\u0306';
    rows[1].last_preview_text='Вылет в Дубай';
    rows[2].display_name='Семе\u0308н';
  });
  await page.locator('.m3in-refresh').click();
  const results=page.locator('.m3in-row strong'), search=page.locator('.m3in-search');
  await expect(results).toHaveCount(3);
  for (const [query,names] of [
    ['Дубай',['Гость 2']],['ДУБАИ\u0306',['Гость 2']],['Дубаи',[]],
    ['Андрей',['Андреи\u0306']],['Андреи',[]],['Семен',['Семе\u0308н']],['СЕМЕ\u0308Н',['Семе\u0308н']]
  ]) {
    await search.fill(query);
    await expect(results).toHaveText(names,{timeout:1000});
  }
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

for (const fallback of [false,true]) {
  base('Manager3 dialogue highlights whole decomposed Russian letters in '+(fallback?'mark':'highlight'),async({page})=>{
    await openInbox(page,390);
    await page.evaluate(fallback=>{
      if (fallback) Object.defineProperty(window,'Highlight',{value:undefined});
      const texts=['Дубай','Дубаи','🌊 ДУБАИ\u0306, Дубаи\u0306','ВСЕ\u0308'];
      window.snapshot={messages:texts.map((text,i)=>({id:i+1,conversation_id:1,sender_type:'customer',text}))};
    },fallback);
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const input=page.locator('.m3in-find input'), count=page.locator('.m3in-count');
    const hit=async()=>fallback?page.locator('.m3in-history mark').textContent():(await searchHit(page)).text;
    await input.fill('Дубаи');
    await expect(count).toHaveText('1 из 1',{timeout:1000});
    expect(await hit()).toBe('Дубаи');
    await input.fill('Дубаи\u0306');
    await expect(count).toHaveText('1 из 3',{timeout:1000});
    expect(await hit()).toBe('Дубаи\u0306');
    await input.press('Enter');
    expect(await hit()).toBe('ДУБАИ\u0306');
    await input.press('Enter');
    expect(await hit()).toBe('Дубай');
    await input.fill('все');
    expect(await hit()).toBe('ВСЕ\u0308');
    await input.fill('всё');
    expect(await hit()).toBe('ВСЕ\u0308');
    // Starting a pasted selection inside a letter must not count half a hit.
    for (const accent of ['\u0306','\u0308']) {
      await input.fill(accent);
      await expect(count).toHaveText('Не найдено',{timeout:1000});
    }
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

base('Manager3 inbox matches typographic hyphens in names and previews without merging words',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.rows=['Вылет','Санкт‐Петербург','Санкт-Петербург','Санкт Петербург','СанктПетербург','Санкт–Петербург']
      .map((last_preview_text,i)=>({...rows[i],last_preview_text}));
    rows[0].display_name='Санкт‑Петербург';
  });
  await page.locator('.m3in-refresh').click();
  const results=page.locator('.m3in-row strong'), search=page.locator('.m3in-search');
  await expect(results).toHaveCount(6);
  for (const query of ['санкт-петербург','Санкт‑Петербург','Санкт‐Петербург']) {
    await search.fill(query);
    await expect(results).toHaveText(['Санкт‑Петербург','Гость 2','Гость 3'],{timeout:1000});
  }
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

for (const fallback of [false,true]) {
  base('Manager3 dialogue matches typographic hyphens and retains the original '+(fallback?'mark':'highlight'),async({page})=>{
    await openInbox(page,390);
    await page.evaluate(fallback=>{
      if (fallback) Object.defineProperty(window,'Highlight',{value:undefined});
      const texts=['[Wi-Fi]+','[Wi–Fi]+','[Wi−Fi]+','[Wi Fi]+','[Wi‐Fi]+','🌊 [Wi‑Fi]+'];
      window.snapshot={messages:texts.map((text,i)=>({id:i+1,conversation_id:1,sender_type:'customer',text}))};
    },fallback);
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const find=page.getByRole('searchbox',{name:'Поиск в диалоге'}), count=page.locator('.m3in-count');
    const hit=async()=>fallback ? page.locator('.m3in-history mark').textContent() : (await searchHit(page))?.text;
    await find.fill('[wi-');
    await find.fill('[wi‑f');
    await find.fill('[wi-fi]+');
    await expect(count).toHaveText('1 из 3',{timeout:1000});
    expect(await hit()).toBe('[Wi‑Fi]+');
    await find.press('Enter');
    await find.fill('[wi‐fi]+');
    await expect(count).toHaveText('2 из 3');
    expect(await hit()).toBe('[Wi‐Fi]+');
    await find.press('Enter');
    expect(await hit()).toBe('[Wi-Fi]+');
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

base('Manager3 inbox price search handles copied spaces without merging digits or lines',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.rows=['125\u202f000\u00a0₽','125 000 ₽','125\n000 ₽','125000 ₽','125\u2009 000\t₽','125 001 ₽']
      .map((last_preview_text,i)=>({...rows[i],last_preview_text}));
  });
  await page.locator('.m3in-refresh').click();
  const results=page.locator('.m3in-row strong'), search=page.locator('.m3in-search');
  await expect(results).toHaveCount(6);
  await search.fill('125000 ₽');
  await expect(results).toHaveText(['Гость 4']);
  for (const query of ['125 000 ₽','125\u00a0\u202f000   ₽']) {
    await search.fill(query);
    await expect(results).toHaveText(['Гость 1','Гость 2','Гость 5'],{timeout:1000});
  }
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

for (const fallback of [false,true]) {
  base('Manager3 dialogue price search preserves original spacing in '+(fallback?'mark':'highlight'),async({page})=>{
    await openInbox(page,390);
    const old='[125\u202f000\u00a0₽]+',latest='[125\u2009 000\t₽]+';
    await page.evaluate(({old,latest,fallback})=>{
      if (fallback) Object.defineProperty(window,'Highlight',{value:undefined});
      const texts=['🌅 '+old,'[125000 ₽]+','[125\n000 ₽]+','[125 000 ₽]','🌊 '+latest];
      window.snapshot={messages:texts.map((text,i)=>({id:i+1,conversation_id:1,sender_type:'customer',text}))};
    },{old,latest,fallback});
    await page.locator('.m3in-row').first().click();
    const history=page.locator('.m3in-history');
    const original=await history.textContent();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
    await find.fill('[125000 ₽]+');
    await expect(page.locator('.m3in-count')).toHaveText('1 из 1');
    await find.fill('[125 000 ₽]+');
    await expect(page.locator('.m3in-count')).toHaveText('1 из 2',{timeout:1000});
    const hitText=async()=>fallback ? history.locator('mark').textContent() : (await searchHit(page))?.text;
    expect(await hitText()).toBe(latest);
    await find.press('Enter');
    expect(await hitText()).toBe(old);
    await find.fill('[125\u00a0 000\u202f₽]+');
    await expect(page.locator('.m3in-count')).toHaveText('2 из 2');
    expect(await history.textContent()).toEqual(original);
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

base('Manager3 dialogue search walks repeated literal hits inside long replies and across messages',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    const texts=['Вчера · Рейс [2] · абаба','Сначала · рейс [2] '+'🌊 поездка '.repeat(150)+' Потом · РЕЙС [2]'];
    window.snapshot={messages:texts.map((text,i)=>({id:i+1,conversation_id:1,
      sender_type:i?'manager':'customer',created_at:'2026-01-01T23:32:00Z',text}))};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history');
  const original=await history.allTextContents();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  async function check(n,text) {
    await expect(page.locator('.m3in-count')).toHaveText(n+' из 3',{timeout:1500});
    expect(await searchHit(page)).toMatchObject({count:1,text,visible:true});
    expect(await history.allTextContents()).toEqual(original);
  }
  await find.fill('рейс [2]');
  await check(1,'РЕЙС [2]');
  await find.press('Enter');
  await check(2,'рейс [2]');
  await find.dispatchEvent('input');
  await check(2,'рейс [2]');
  await find.press('Enter');
  await check(3,'Рейс [2]');
  await find.press('Enter');
  await check(1,'РЕЙС [2]');
  await find.press('Shift+Enter');
  await check(3,'Рейс [2]');
  await find.fill('🌊');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 150');
  expect(await searchHit(page)).toMatchObject({text:'🌊',visible:true,after:' поездка  Потом · РЕЙС [2]'});
  await find.press('Shift+Enter');
  await expect(page.locator('.m3in-count')).toHaveText('150 из 150');
  expect(await searchHit(page)).toMatchObject({text:'🌊',visible:true,before:'Сначала · рейс [2] '});
  // Undo a typo across several offset blocks, then wrap in both directions.
  await find.fill('🌊!');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await find.fill('🌊');
  await expect(page.locator('.m3in-count')).toHaveText('150 из 150');
  expect(await searchHit(page)).toMatchObject({text:'🌊',visible:true,before:'Сначала · рейс [2] '});
  await find.press('Enter');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 150');
  expect(await searchHit(page)).toMatchObject({text:'🌊',visible:true,after:' поездка  Потом · РЕЙС [2]'});
  await find.press('Shift+Enter');
  expect(await searchHit(page)).toMatchObject({text:'🌊',visible:true,before:'Сначала · рейс [2] '});
  await find.fill('аба');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 1');
  expect(await searchHit(page)).toMatchObject({text:'аба',after:'ба'});
  await find.fill('');
  expect(await searchHit(page)).toBeNull();
  expect(await history.allTextContents()).toEqual(original);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

for (const fallback of [false,true]) {
  base('Manager3 restores the selected hit after an unmatched suffix, fallback '+fallback,async({page})=>{
    await openInbox(page,390);
    await page.evaluate(fallback=>{
      if (fallback) Object.defineProperty(window,'Highlight',{value:undefined});
      window.snapshot={messages:['Рейс утром','РЕЙС '.repeat(65)+'рейс вечером'].map((text,i)=>({
        id:i+1,conversation_id:1,sender_type:'customer',text
      }))};
    },fallback);
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
    const count=page.locator('.m3in-count');
    const hit=async()=>fallback?page.locator('.m3in-history mark').textContent():(await searchHit(page)).text;
    await input.fill('рейс');
    await input.press('Shift+Enter');
    expect(await count.textContent()).toBe('67 из 67');
    expect(await hit()).toBe('Рейс');
    await input.pressSequentially('аа');
    expect(await count.textContent()).toBe('Не найдено');
    await input.press('Backspace');
    await input.press('Backspace');
    expect(await count.textContent()).toBe('67 из 67');
    expect(await hit()).toBe('Рейс');
    await input.press('Enter');
    expect(await count.textContent()).toBe('1 из 67');
    expect(await hit()).toBe('рейс');
    await input.press('Shift+Enter');
    await input.fill('рейс!');
    await input.fill('реи\u0306с');
    expect(await count.textContent()).toBe('67 из 67');
    expect(await hit()).toBe('Рейс');
    await input.fill('рейс утром');
    expect(await count.textContent()).toBe('1 из 1');
    await input.fill('рейс');
    expect(await count.textContent()).toBe('1 из 67');
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });

  base('Manager3 keeps the selected message across equivalent spelling edits, fallback '+fallback,async({page})=>{
    await openInbox(page,390);
    await page.evaluate(fallback=>{
      if (fallback) Object.defineProperty(window,'Highlight',{value:undefined});
      window.snapshot={messages:['🌊 Еще\u0308 ТУР A-1','ЕЩЕ тур a‑1 вечером','İstanbul'].map((text,i)=>({
        id:i+1,conversation_id:1,sender_type:'customer',text
      }))};
    },fallback);
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
    const count=page.locator('.m3in-count');
    const hit=async()=>fallback?page.locator('.m3in-history mark').textContent():(await searchHit(page)).text;
    await input.fill('еще тур a-1');
    await input.press('Enter');
    expect(await count.textContent()).toBe('2 из 2');
    for (const query of ['ЕЩЁ тур A-1','Еще\u0308\u00a0ТУР a‑1']){
      await input.fill(query);
      await expect(input).toHaveValue(query);
      expect(await count.textContent()).toBe('2 из 2');
      expect(await hit()).toBe('Еще\u0308 ТУР A-1');
    }
    await input.fill('ЕЩЕ ТУР A-1!');
    expect(await count.textContent()).toBe('Не найдено');
    await input.fill('ещё тур a-1');
    expect(await count.textContent()).toBe('2 из 2');
    await input.press('Enter');
    expect(await hit()).toBe('ЕЩЕ тур a‑1');
    // Lowercasing the entire query would expand İ and change the literal.
    await input.fill('İSTANBUL');
    expect(await hit()).toBe('İstanbul');
    await input.fill('i\u0307stanbul');
    expect(await count.textContent()).toBe('Не найдено');
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });

  base('Manager3 narrows dialogue search without rescanning excluded messages, fallback '+fallback,async({page})=>{
    await openInbox(page,960);
    await page.evaluate(fallback=>{
      if (fallback) Object.defineProperty(window,'Highlight',{value:undefined});
      const messages=Array.from({length:200},(_,i)=>({
        id:i+1,conversation_id:1,sender_type:'customer',text:'Рейс '+i
      }));
      messages[0].text='Чайка';
      messages[97].text='Чартер';
      messages[199].text='ЧАЙКА';
      window.snapshot={messages};
    },fallback);
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
    // Query, displayed result and number of distinct message bodies read.
    const cases=[
      ['ч','1 из 3',200],['ча','1 из 3',3],['чай','1 из 2',3],
      // A sibling prefix must find Чартер even though чай excluded it.
      ['чар','1 из 1',3],['чай','1 из 2',3],['чайк','1 из 2',2],['чайка','1 из 2',2],
      ['ЧАЙКА','1 из 2',0],['чАйКа','1 из 2',0],
      ['чайка!','Не найдено',2],['чайка!!','Не найдено',0],
      ['чайка!','Не найдено',2],['чайка','1 из 2',1],
      ['чайках','Не найдено',2],['чайками','Не найдено',2],
      ['рейс','1 из 197',200],['рейс!','Не найдено',197],['рейс!!','Не найдено',0],
      ['рейс','1 из 197',1],['рейс 1','1 из 110',197],['рейс','1 из 197',1],
      ['рей','1 из 197',200],['','',0],['чайка','1 из 2',200]
    ];
    const counts=await input.evaluate((el,queries)=>{
      const nodes=Array.from(document.querySelectorAll('.m3in-history article p'));
      const get=Object.getOwnPropertyDescriptor(Node.prototype,'textContent').get;
      const seen=new Set();
      try {
        nodes.forEach((node,i)=>Object.defineProperty(node,'textContent',{
          configurable:true,get(){seen.add(i);return get.call(this);}
        }));
        return queries.map(query=>{
          seen.clear();
          el.value=query;
          el.dispatchEvent(new InputEvent('input',{bubbles:true}));
          return [document.querySelector('.m3in-count').textContent,seen.size];
        });
      } finally {
        for (const node of nodes) delete node.textContent;
      }
    },cases.map(([query])=>query));
    expect(counts).toEqual(cases.map(([,label,seen])=>[label,seen]));
    const hit=async()=>fallback?page.locator('.m3in-history mark').textContent():(await searchHit(page)).text;
    expect(await hit()).toBe('ЧАЙКА');
    await input.press('Enter');
    expect(await hit()).toBe('Чайка');
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

base('Manager3 narrows dialogue search by whole message across overlaps and split emoji',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    window.snapshot={messages:['аааБ','🌊 рейс','Ещё\u00a0рейс'].map((text,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text
    }))};
  });
  await page.locator('.m3in-row').first().click();
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const input=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await input.fill('аа');
  await input.fill('ааб');
  expect((await searchHit(page)).text).toBe('ааБ');
  await input.evaluate(el=>{
    el.value=String.fromCharCode(0xd83c);
    el.dispatchEvent(new InputEvent('input',{bubbles:true}));
  });
  await input.fill('🌊');
  expect((await searchHit(page)).text).toBe('🌊');
  await input.fill('еще');
  await input.fill('еще рейс');
  expect((await searchHit(page)).text).toBe('Ещё\u00a0рейс');
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

for (const fallback of [false,true]) for (const end of ['close','session']) {
  base('Manager3 ends pending IME search on '+end+', fallback '+fallback,async({page})=>{
    await openInbox(page,960);
    if (fallback) await page.evaluate(()=>Object.defineProperty(window,'Highlight',{value:undefined}));
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Поиск в диалоге'}).click();
    const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
    await find.focus();
    await find.dispatchEvent('compositionstart');
    await find.evaluate((input,end)=>{
      input.value='Вопрос';
      input.dispatchEvent(new InputEvent('input',{isComposing:true,bubbles:true}));
      if (end==='close') document.querySelector('[aria-label="Закрыть поиск"]').click();
      else sessionEvents.dispatchEvent(new Event('change'));
    },end);
    expect(await page.locator('.m3in-find,mark').count()).toBe(0);
    expect(await page.evaluate(()=>CSS.highlights.has('m3in-current'))).toBe(false);
  });
}

base('Manager3 dialogue search clears on selection and session change without searching Ghost',async({page})=>{
  await openInbox(page,960);
  const open=page.getByRole('button',{name:'Поиск в диалоге'});
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await page.locator('.m3in-row').first().click();
  await open.click({timeout:2000});
  await find.fill('Подсказка');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await find.fill('<img');
  expect((await searchHit(page)).text).toBe('<img');
  const stale=await find.elementHandle();
  await expect(page.locator('img')).toHaveCount(0);
  await page.locator('.m3in-row').nth(1).click();
  await expect(find).toHaveCount(0);
  expect(await searchHit(page)).toBeNull();
  await open.click();
  await expect(find).toHaveValue('');
  await find.fill('Вопрос 2');
  await stale.evaluate(node=>{
    node.value='Вопрос 1';
    node.dispatchEvent(new Event('input'));
    node.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true}));
  });
  expect((await searchHit(page)).text).toBe('Вопрос 2');
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('.m3in-find,mark')).toHaveCount(0);
  expect(await searchHit(page)).toBeNull();
  expect(await page.evaluate(()=>reads)).toEqual([1,2]);
});

base('Manager3 dialogue search keeps focus and the result through a late Ghost in CORE',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {calls,errors,history}=await openCoreChat(page,gate);
  await page.getByRole('button',{name:'Поиск в диалоге'}).click({timeout:2000});
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await find.fill('Сообщение 17');
  expect((await searchHit(page)).visible).toBe(true);
  release();
  await expect(page.locator('.m3in-ghost')).toContainText('Какие даты?');
  await expect(find).toBeFocused();
  expect((await searchHit(page)).visible).toBe(true);
  await expect(history.locator('article')).toHaveCount(50);
  expect(calls).toEqual([['session',undefined],['inbox',undefined],['conversation',7],['conversation',7]]);
  expect(errors).toEqual([]);
});

base('Manager3 dialogue search retains the first result when a tall Ghost makes the chat scrollable',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {history,errors}=await openCoreChat(page,gate,{size:5,draft:'Какие даты? '.repeat(50)});
  await page.setViewportSize({width:320,height:635});
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await find.fill('Сообщение 0');
  expect((await searchHit(page)).visible).toBe(true);
  expect(await history.evaluate(node=>node.scrollHeight===node.clientHeight)).toBe(true);
  release();
  await expect(page.locator('.m3in-ghost')).toBeVisible();
  expect(await history.evaluate(node=>node.scrollHeight>node.clientHeight)).toBe(true);
  expect((await searchHit(page)).visible).toBe(true);
  await expect(find).toBeFocused();
  expect(errors).toEqual([]);
});

base('Manager3 dialogue search respects manual scrolling away from a result in the loaded 200 messages',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {history,calls,errors}=await openCoreChat(page,gate,{size:200});
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await find.fill('Сообщение 199');
  expect((await searchHit(page)).visible).toBe(true);
  const top=await history.evaluate(node=>{node.scrollTop=240;return node.scrollTop});
  expect((await searchHit(page)).visible).toBe(false);
  release();
  await expect(page.locator('.m3in-ghost')).toBeVisible();
  expect(await history.evaluate(node=>node.scrollTop)).toBe(top);
  await find.press('Enter');
  expect((await searchHit(page)).visible).toBe(true);
  expect(calls).toHaveLength(4);
  expect(errors).toEqual([]);
});

base('Manager3 inbox receives late Ghost in the digest-verified CORE bundle without moving history',async({page})=>{
  const {calls,errors,history}=await openCoreChat(page);
  const top=await history.evaluate(node=>{node.focus();node.scrollTop=120;return node.scrollTop});
  expect(top).toBeGreaterThan(0);
  await expect(page.locator('.m3in-ghost')).toContainText('Какие даты?');
  await expect(history).toBeFocused();
  expect(await history.evaluate(node=>node.scrollTop)).toBe(top);
  expect(calls).toEqual([['session',undefined],['inbox',undefined],['conversation',7],['conversation',7]]);
  expect(errors).toEqual([]);
});

for (const stalled of ['inbox','conversation','ghost']) {
  base('Manager3 disconnect during '+stalled+' releases the UI and waits for manual refresh',async({page})=>{
    // Simulate a stalled response body which can resolve even after cancellation.
    await page.addInitScript(stalled=>{
      let lists=0,details=0;
      const send=window.fetch;
      window.fetch=async(...args)=>{
        const action=JSON.parse(args[1].body).action;
        const hold=stalled==='inbox' ? action==='inbox' && ++lists===2
          : action==='conversation' && ++details===(stalled==='ghost'?2:1);
        const response=await send(...args);
        if (hold) {
          const read=response.json.bind(response);
          response.json=async()=>{
            const data=await read();
            window.readSignal=args[1].signal;
            await new Promise(resolve=>window.releaseBody=resolve);
            return data;
          };
        }
        return response;
      };
    },stalled);
    const {calls,errors}=await openCoreInbox(page);
    if (stalled==='ghost') {
      await page.locator('.m3in-row').click();
      await expect(page.locator('.m3in-bubble')).toHaveCount(50);
    }
    if (stalled==='inbox') await page.locator('.m3in-refresh').press('Enter');
    if (stalled==='conversation') await page.locator('.m3in-row').click();
    await page.waitForFunction(()=>!!window.releaseBody);
    const before=calls.length;
    const state=await page.evaluate(()=>{
      Object.defineProperty(navigator,'onLine',{value:false,configurable:true});
      window.dispatchEvent(new Event('offline'));
      return [readSignal.aborted,document.querySelectorAll('.m3in-row,.m3in-bubble,.m3in-ghost').length];
    });
    expect(state).toEqual([true,0]);
    await expect(page.locator('.m3in-notice')).toContainText('Проверьте соединение');
    const refresh=page.locator('.m3in-refresh');
    await expect(refresh).toBeEnabled();
    await expect(refresh).not.toHaveAttribute('aria-disabled','true');
    // A network hint can be wrong. Do not lock out a deliberate retry.
    await refresh.click();
    await expect(page.locator('.m3in-row')).toHaveCount(1);
    await page.evaluate(async()=>{
      releaseBody();
      window.dispatchEvent(new Event('online'));
      await new Promise(requestAnimationFrame);
    });
    await expect(page.locator('.m3in-row')).toHaveCount(1);
    await expect(page.locator('.m3in-bubble,.m3in-ghost')).toHaveCount(0);
    expect(calls.slice(before)).toEqual([['inbox',undefined]]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 keeps recovery instructions after a denied Ghost check and tab switch',async({page})=>{
  await page.clock.install();
  const {calls,errors}=await openCoreChat(page,null,{denyFollowUp:true});
  await page.clock.fastForward(2000);
  const link=page.getByRole('link',{name:'Открыть кабинет заново'});
  await expect(link).toHaveAttribute('href','/manager3/');
  await page.evaluate(()=>{
    window.dispatchEvent(new Event('blur'));
    Object.defineProperty(document,'hidden',{value:true,configurable:true});
    document.dispatchEvent(new Event('visibilitychange'));
    delete document.hidden;
    document.dispatchEvent(new Event('visibilitychange'));
    window.dispatchEvent(new Event('focus'));
    window.dispatchEvent(new Event('offline'));
  });
  await page.clock.fastForward(25000);
  await expect(page.locator('.m3in-row,.m3in-bubble,.m3in-ghost')).toHaveCount(0);
  await expect(link).toBeVisible({timeout:1000});
  await expect(page.locator('.m3in-notice')).toContainText('Не удалось открыть диалоги');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','conversation']);
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  await expect(link).toHaveCount(0);
  await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
  await expect(page.locator('.m3in-notice')).toContainText('Просмотр приостановлен');
  await expect(link).toHaveCount(0);
  expect(errors).toEqual([]);
});

base('Manager3 disconnect cancels scheduled Ghost checks and online never reopens the inbox',async({page})=>{
  await page.clock.install();
  const {calls,errors}=await openCoreChat(page);
  await page.evaluate(()=>{
    for (const type of ['offline','offline','blur','focus','online']) window.dispatchEvent(new Event(type));
  });
  await page.clock.fastForward(25000);
  await expect(page.locator('.m3in-row,.m3in-bubble,.m3in-ghost')).toHaveCount(0);
  await expect(page.locator('.m3in-notice')).toContainText('Проверьте соединение',{timeout:1000});
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  await expect(page.locator('.m3in-notice')).not.toContainText('Проверьте соединение');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas suspends pending Ghost checks until a new selection',async({page})=>{
  await page.clock.install();
  const {calls,errors}=await openCoreChat(page);
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=true);
  await page.clock.fastForward(20000);
  await expect(page.locator('#m3-inbox')).toBeHidden();
  await expect(page.locator('.m3in-bubble,.m3in-row,.m3in-ghost')).toHaveCount(0,{timeout:1000});
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=false);
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=false);
  await expect(page.locator('.m3in-bubble,.m3in-ghost')).toHaveCount(0);
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas discards an in-flight Ghost after returning to the inbox',async({page})=>{
  let finish;
  const gate=new Promise(resolve=>finish=resolve);
  await page.addInitScript(()=>{
    const send=window.fetch;
    window.fetch=async(...args)=>{
      try{return await send(...args)}
      catch(error){if(error.name==='AbortError')window.aborted=true;throw error}
    };
  });
  const {calls,errors}=await openCoreChat(page,gate);
  await page.getByRole('button',{name:'Поиск в диалоге'}).click();
  await page.getByRole('searchbox',{name:'Поиск в диалоге'}).fill('Сообщение 17');
  expect((await searchHit(page)).visible).toBe(true);
  await expect.poll(()=>calls.length).toBe(4);
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=true);
  expect(await searchHit(page)).toBeNull();
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=false);
  await expect.poll(()=>calls.length).toBe(5);
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  await expect.poll(()=>page.evaluate(()=>window.aborted)).toBe(true);
  finish();
  await expect(page.locator('.m3in-bubble,.m3in-ghost,.m3in-find')).toHaveCount(0);
  expect(await searchHit(page)).toBeNull();
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','conversation','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas never resumes a revoked session',async({page})=>{
  const {calls,errors}=await openCoreChat(page);
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=true);
  await page.evaluate(()=>{
    const channel=new BroadcastChannel('anytour.manager.session.v1');
    channel.postMessage(null);
    channel.close();
  });
  await expect(page.locator('#m3-inbox')).toContainText('Просмотр закрыт');
  await page.locator('#m3-inbox').evaluate(panel=>panel.hidden=false);
  await expect(page.getByRole('link',{name:'Открыть кабинет заново'})).toBeVisible();
  await expect(page.locator('.m3in-row,.m3in-bubble,.m3in-ghost')).toHaveCount(0);
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 dialogue search leaves system and consumed keys alone and keeps both directions',async({page})=>{
  await openInbox(page,1080);
  await page.evaluate(()=>{window.snapshot={messages:[1,2].map(id=>({id,conversation_id:1,
    sender_type:'customer',text:'Вопрос '+id,created_at:'2026-01-01T23:32:00Z'}))};});
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-find-open').click({timeout:2000});
  const find=page.locator('.m3in-find input');
  await find.fill('Вопрос');
  const count=page.locator('.m3in-count');
  const first=await count.innerText();
  expect(first).toMatch(/^1 из [2-9]/);
  const consumed=await find.evaluate(input=>{
    const results=[];
    for (const key of ['Enter','Escape']) {
      for (const options of [{ctrlKey:true},{altKey:true},{metaKey:true},{isComposing:true},{keyCode:229}]) {
        results.push(input.dispatchEvent(new KeyboardEvent('keydown',{key,bubbles:true,cancelable:true,...options})));
      }
      const event=new KeyboardEvent('keydown',{key,bubbles:true,cancelable:true});
      event.preventDefault();
      input.dispatchEvent(event);
    }
    return results;
  });
  expect(consumed).toEqual(Array(10).fill(true));
  await find.dispatchEvent('keydown',{key:'Escape',shiftKey:true});
  await expect(find).toBeFocused();
  await expect(count).toHaveText(first);
  await find.press('Enter');
  await expect(count).toHaveText(first.replace(/^1/,'2'));
  await find.press('Shift+Enter');
  await expect(count).toHaveText(first);
  await find.press('Escape');
  await expect(page.locator('.m3in-find-open')).toBeFocused();
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 dialogue search preserves a query when Escape dismisses settings first',async({page})=>{
  const {errors}=await openCoreChat(page);
  await page.locator('.m3in-find-open').click({timeout:2000});
  const find=page.locator('.m3in-find input');
  await find.fill('Сообщение 17');
  const summary=page.locator('.m3-menu summary');
  await summary.click();
  await find.focus();
  await find.evaluate(input=>{
    for (const options of [{ctrlKey:true},{altKey:true},{metaKey:true},{isComposing:true},{keyCode:229},{shiftKey:true},{}]) {
      const event=new KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true,...options});
      if (!Object.keys(options).length) event.preventDefault();
      input.dispatchEvent(event);
    }
  });
  expect(await page.locator('.m3-menu').evaluate(menu=>menu.open)).toBe(true);
  await expect(find).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(summary).toBeFocused();
  await expect(page.locator('.m3-menu')).not.toHaveAttribute('open','');
  await expect(find).toHaveValue('Сообщение 17',{timeout:900});
  expect((await searchHit(page)).text).toBe('Сообщение 17');
  await find.press('Escape');
  await expect(page.locator('.m3in-find-open')).toBeFocused();
  expect(errors).toEqual([]);
});

base('Manager3 held Enter closes dialogue search once and allows the next deliberate activation',async({page})=>{
  await openInbox(page,1080);
  await page.locator('.m3in-row').first().click();
  const open=page.locator('.m3in-find-open');
  const input=page.locator('.m3in-find input');
  await open.focus();
  await page.keyboard.press('Enter');
  await input.fill('Вопрос');
  await page.getByRole('button',{name:'Закрыть поиск'}).focus();
  await page.keyboard.down('Enter');
  await expect(open).toBeFocused();
  await page.keyboard.down('Enter');
  await page.keyboard.down('Enter');
  await page.keyboard.up('Enter');
  expect(await input.count()).toBe(0);
  await expect(open).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(input).toBeFocused();
  await expect(input).toHaveValue('');
  await page.keyboard.press('Escape');
  await page.keyboard.press('Space');
  await expect(input).toBeFocused();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 repeated Enter avoids extra list refresh reads while a fresh press reloads',async({page})=>{
  await openInbox(page,1080);
  const refresh=page.locator('.m3in-refresh');
  await refresh.focus();
  await page.keyboard.down('Enter');
  await expect(refresh).toBeEnabled();
  await expect(refresh).toBeFocused({timeout:800});
  await page.keyboard.down('Enter');
  await page.keyboard.down('Enter');
  await page.keyboard.up('Enter');
  expect(await page.evaluate(()=>inboxReads)).toBe(2);
  await expect(refresh).toBeFocused({timeout:800});
  await page.keyboard.press('Enter');
  expect(await page.evaluate(()=>inboxReads)).toBe(3);
});

base('Manager3 double click on list refresh admits one read and still accepts a new click',async({page})=>{
  await openInbox(page,1080);
  const refresh=page.locator('.m3in-refresh');
  await refresh.dblclick();
  await expect(page.locator('.m3in-row')).toHaveCount(26);
  expect(await page.evaluate(()=>inboxReads)).toBe(2);
  await refresh.click();
  expect(await page.evaluate(()=>inboxReads)).toBe(3);
});

base('Manager3 held Enter does not loop on a rejected list snapshot and a fresh press recovers',async({page})=>{
  await openInbox(page,1080);
  await page.evaluate(()=>rows[1].priority_reason='invalid');
  const refresh=page.locator('.m3in-refresh');
  await refresh.focus();
  await page.keyboard.down('Enter');
  await expect(page.locator('.m3in-search')).toBeDisabled();
  await expect(refresh).toBeFocused();
  await page.keyboard.down('Enter');
  await page.keyboard.up('Enter');
  expect(await page.evaluate(()=>inboxReads)).toBe(2);
  await page.evaluate(()=>rows[1].priority_reason='recent');
  await page.keyboard.press('Enter');
  await expect(page.locator('.m3in-row')).toHaveCount(26);
  expect(await page.evaluate(()=>inboxReads)).toBe(3);
});

base('Manager3 double click on dialogue refresh admits one read across replaced controls',async({page})=>{
  await openInbox(page,1080);
  await page.locator('.m3in-row').first().click();
  const refresh=page.locator('.m3in-recheck');
  await refresh.dblclick();
  await expect(page.locator('.m3in-history')).toContainText('Вопрос 1');
  expect(await page.evaluate(()=>reads)).toEqual([1,1]);
  await refresh.click();
  expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
});

base('Manager3 slow list reload keeps keyboard focus without admitting repeats or stealing it back',async({page})=>{
  await openInbox(page,1080);
  const refresh=page.locator('.m3in-refresh');
  await page.evaluate(()=>window.waitForList=true);
  await refresh.focus();
  await page.keyboard.down('Enter');
  await expect(refresh).toBeDisabled();
  await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));
  await expect(refresh).toBeFocused({timeout:800});
  await refresh.evaluate(button=>button.click());
  await page.keyboard.down('Enter');
  expect(await page.evaluate(()=>inboxReads)).toBe(2);
  await page.evaluate(()=>finishList());
  await expect(refresh).toBeEnabled();
  await page.keyboard.down('Enter');
  await page.keyboard.up('Enter');
  expect(await page.evaluate(()=>inboxReads)).toBe(2);
  await page.keyboard.press('Enter');
  await expect(refresh).toBeDisabled();
  expect(await page.evaluate(()=>inboxReads)).toBe(3);
  await page.evaluate(()=>{
    const other=document.createElement('button');
    other.id='outside';
    document.body.append(other);
    other.focus();
    finishList();
  });
  await expect(page.locator('.m3in-row')).toHaveCount(26);
  await expect(page.locator('#outside')).toBeFocused();
});

for(const removed of [false,true]){
  base('Manager3 reload respects focus moved outside while the selected row '+(removed?'disappears':'returns'),async({page})=>{
    await openInbox(page,1080);
    await page.locator('.m3in-row').first().click();
    await expect(page.locator('.m3in-history')).toContainText('Вопрос 1');
    await page.evaluate(removed=>{
      if(removed) rows.shift();
      window.waitForList=true;
    },removed);
    const refresh=page.locator('.m3in-refresh');
    await refresh.press('Enter');
    await expect(refresh).toBeDisabled();
    await page.evaluate(()=>{
      const other=document.createElement('button');
      other.id='outside';
      document.body.append(other);
      other.focus();
      finishList();
    });
    if(removed) await expect(page.locator('.m3in-notice')).toContainText('Диалога больше нет');
    else await expect(page.locator('.m3in-return')).toContainText('Гость 1');
    expect(await page.evaluate(()=>document.activeElement.id)).toBe('outside');
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[1]]);
  });
}

for (const scope of ['inbox','dialogue']) {
  base('Manager3 protects IME when Escape reaches open settings in '+scope+' search',async({page})=>{
    const {calls,errors}=await openCoreInbox(page,null,{messageAge:180000});
    const dialogue=scope==='dialogue';
    if (dialogue) {
      await page.locator('.m3in-row').click();
      await page.locator('.m3in-find-open').click();
    }
    const input=page.locator(dialogue?'.m3in-find input':'.m3in-search');
    const query=dialogue?'Сообщение 17':'Гость';
    await input.fill(query);
    const summary=page.locator('.m3-menu summary');
    await summary.click();
    await input.focus();
    const available=await input.evaluate(field=>{
      field.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
      field.value='intermediate';
      field.dispatchEvent(new InputEvent('input',{bubbles:true}));
      return field.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true}));
    });
    expect(available).toBe(true);
    await expect(input).toBeFocused();
    await expect(page.locator('.m3-menu')).toHaveAttribute('open','');
    if (dialogue) expect((await searchHit(page)).text).toBe(query);
    else await expect(page.locator('.m3in-row')).toHaveCount(1);
    await input.evaluate((field,value)=>{
      field.value=value;
      field.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true}));
    },query);
    await input.press('Escape');
    await expect(summary).toBeFocused();
    await expect(input).toHaveValue(query);
    expect(calls).toHaveLength(dialogue?3:2);
    expect(errors).toEqual([]);
  });
}

base('Manager3 allows keyboard access to a long Ghost without losing the reading position',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  await page.clock.install();
  const {history,calls,errors}=await openCoreChat(page,gate,{draft:'Какие даты? '.repeat(75)});
  const top=await history.evaluate(node=>{node.focus();node.scrollTop=100;return node.scrollTop;});
  release();
  const ghost=page.locator('.m3in-ghost');
  await expect(ghost).toBeVisible();
  expect(await ghost.evaluate(node=>node.scrollHeight>node.clientHeight)).toBe(true);
  await expect(history).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(ghost).toBeFocused({timeout:1000});
  await expect(ghost).toHaveAccessibleName('Ghost · Подсказка',{timeout:1000});
  await page.keyboard.press('PageDown');
  await expect.poll(()=>ghost.evaluate(node=>node.scrollTop),{timeout:1500}).toBeGreaterThan(0);
  await page.keyboard.press('Shift+Tab');
  await expect(history).toBeFocused();
  expect(await history.evaluate(node=>node.scrollTop)).toBe(top);
  await page.keyboard.press('Tab');
  await expect(ghost).toBeFocused();
  await page.clock.fastForward(65000);
  await expect(ghost).toHaveCount(0);
  await expect(history).toBeFocused();
  expect(await history.evaluate(node=>node.scrollTop)).toBe(top);
  expect(calls).toHaveLength(4);
  expect(errors).toEqual([]);
});

async function openChannelList(page,width) {
  await openInbox(page,width);
  await page.evaluate(()=>{
    rows[2].channel='telegram';
    rows[2].priority_reason='unassigned';
    rows[12].channel='website';
    rows[18].channel='telegram';
  });
  await page.locator('.m3in-refresh').click();
  const filter=page.getByRole('combobox',{name:'Канал загруженных диалогов'});
  await expect(filter).toBeVisible({timeout:1300});
  return filter;
}

for (const width of [390,1080]) {
  base('Manager3 returns to the same inbox rows after correcting a typo at '+width,async({page})=>{
    const channel=await openChannelList(page,width);
    const input=page.locator('.m3in-search'),list=page.locator('.m3in-list');
    const top=()=>list.evaluate(node=>node.scrollTop);
    await input.fill('тур');
    const position=await list.evaluate(node=>{
      node.scrollTop=Math.floor((node.scrollHeight-node.clientHeight)/2);
      return node.scrollTop;
    });
    expect(position).toBeGreaterThan(100);
    const old=await list.locator('.m3in-row').nth(12).elementHandle();
    await input.pressSequentially('хх');
    await expect(list.locator('button')).toHaveCount(0);
    await input.press('Backspace');
    await input.fill('ТУР ');
    expect(await top()).toBe(position);
    await expect(input).toBeFocused();
    await expect(input).toBeInViewport();
    await old.evaluate(node=>node.click());
    for (const change of ['channel','match','clear','reload','resize']) {
      await list.evaluate(node=>node.scrollTop=node.scrollHeight);
      expect(await top()).toBeGreaterThan(100);
      await input.fill('тур!');
      if (change==='channel') {
        await channel.selectOption('telegram');
        await channel.selectOption('');
      } else if (change==='match') {
        await input.fill('тур 19');
      } else if (change==='clear') {
        await input.fill('');
      } else if (change==='resize') {
        await page.setViewportSize({width:width===390?1080:390,height:700});
      } else {
        await page.locator('.m3in-refresh').click();
        await expect(input).toBeEnabled();
      }
      await input.fill('тур');
      expect(await top(),change).toBe(0);
    }
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([3,[]]);
  });
}

base('Manager3 returns to the same inbox rows through matches hidden by channel',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    for (const row of rows) if (row.last_preview_text.startsWith('Тур 2')) row.channel='telegram';
  });
  await page.locator('.m3in-refresh').click();
  const input=page.locator('.m3in-search'),list=page.locator('.m3in-list');
  await page.locator('.m3in-channel').selectOption('max');
  await input.fill('тур');
  const position=await list.evaluate(node=>{node.scrollTop=400;return node.scrollTop;});
  expect(position).toBe(400);
  await input.fill('тур 2');
  await expect(list.locator('button')).toHaveCount(0);
  await input.fill('тур 2х');
  await input.fill('тур');
  expect(await list.evaluate(node=>node.scrollTop)).toBe(position);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 restores inbox results after a typo only within the same channel and snapshot',async({page})=>{
  const filter=await openChannelList(page,1080);
  const search=page.locator('.m3in-search'),names=page.locator('.m3in-person strong');
  await search.fill('тур 1');
  await search.fill('тур 19');
  await search.fill('тур 190');
  await search.fill('тур 1900');
  await expect(names).toHaveCount(0);
  await search.fill('ТУР  19');
  await expect(names).toHaveText(['Гость 19']);
  await search.fill('тур 190');
  await filter.selectOption('website');
  await search.fill('тур 19');
  await expect(names).toHaveCount(0);
  await search.fill('тур 13');
  await expect(names).toHaveText(['Гость 13']);
  await search.fill('тур 130');
  await page.evaluate(()=>{rows[12].last_preview_text='Тур 90';});
  await page.locator('.m3in-refresh').click();
  await expect(search).toBeEnabled();
  await search.fill('тур 13');
  await expect(names).toHaveCount(0);
  await search.fill('тур 90');
  await expect(names).toHaveText(['Гость 13']);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([3,[]]);
});

base('Manager3 narrows ranked inbox results and resets them on channel changes and reload',async({page})=>{
  const filter=await openChannelList(page,1080);
  const names=page.locator('.m3in-person strong'),search=page.locator('.m3in-search');
  await search.fill('тур 1');
  await expect(names).toHaveCount(11);
  await search.fill('ТУР 19');
  await expect(names).toHaveText(['Гость 19']);
  await filter.selectOption('website');
  await expect(names).toHaveCount(0);
  await search.fill('тур 1');
  await expect(names).toHaveText(['Гость 13']);
  await filter.selectOption('');
  await expect(names).toHaveCount(11);
  await search.fill('тур 190');
  await expect(names).toHaveCount(0);
  await page.evaluate(()=>{rows[2].last_preview_text='Тур 1900';});
  await page.locator('.m3in-refresh').click();
  await expect(names).toHaveText(['Гость 3']);
  await search.fill('тур 1900');
  await expect(names).toHaveText(['Гость 3']);
  await search.fill('тур 19');
  await expect(names).toHaveText(['Гость 3','Гость 19']);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([3,[]]);
});

base('Manager3 channel filter combines local search and ranking without extra reads',async({page})=>{
  const filter=await openChannelList(page,1080);
  const names=page.locator('.m3in-person strong');
  await filter.selectOption('telegram');
  await expect(names).toHaveText(['Гость 3','Гость 19']);
  await expect(page.locator('.m3in-filters')).toHaveCount(0);
  const search=page.locator('.m3in-search');
  await search.fill('Тур 1');
  await expect(page.locator('.m3in-notice')).toContainText('первые 26');
  await expect(names).toHaveText(['Гость 19']);
  await filter.selectOption('website');
  await expect(names).toHaveText(['Гость 13']);
  await filter.selectOption('max');
  await expect(names).toHaveCount(9);
  await filter.selectOption('');
  await expect(names).toHaveCount(11);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 channel filter survives back but never substitutes another channel on reload',async({page})=>{
  const filter=await openChannelList(page,320);
  await filter.selectOption('website');
  const row=page.locator('.m3in-row');
  await row.click();
  await page.locator('.m3in-back').click();
  await expect(filter).toHaveValue('website');
  await expect(row).toBeFocused();
  await expect(row).toContainText('Гость 13');
  await row.click();
  await page.evaluate(()=>rows.forEach(r=>r.channel='max'));
  await page.locator('.m3in-back').click();
  await expect(filter).toHaveValue('website');
  await expect(row).toHaveCount(0);
  await expect(page.locator('.m3in-notice')).toContainText('не подходит под фильтр');
  await filter.selectOption('');
  await expect(row).toHaveCount(26);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([4,[13,13]]);
});

base('Manager3 channel filter fits narrow lists and resets on panel hide',async({page})=>{
  const filter=await openChannelList(page,710);
  await filter.selectOption('telegram');
  for (const width of [710,320]) {
    await page.setViewportSize({width,height:320});
    expect(await filter.evaluate(control=>{
      const bar=control.parentElement;
      return bar.scrollWidth<=bar.clientWidth && bar.clientHeight===44 && control.offsetHeight>=44 &&
        [...bar.children].every(item=>item.scrollWidth<=item.clientWidth);
    })).toBe(true);
    expect(await page.locator('.m3in-list').evaluate(node=>node.clientHeight)).toBeGreaterThanOrEqual(72);
  }
  await page.evaluate(()=>document.querySelector('main').hidden=true);
  await expect(page.locator('.m3in-row')).toHaveCount(0);
  await page.locator('.m3in-channel').evaluate(control=>{
    control.value='website';
    control.dispatchEvent(new Event('change'));
  });
  await page.evaluate(()=>document.querySelector('main').hidden=false);
  await expect(filter).toHaveValue('');
  await expect(page.locator('.m3in-row')).toHaveCount(26);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([3,[]]);
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('.m3in-channel')).toHaveCount(0);
});

for (const width of [320,710]) {
  base('Manager3 short inbox keeps the focused contact readable after a filtered return at '+width,async({page})=>{
    const conversations=Array.from({length:100},(_,index)=>({
      id:index+1,project_key:'anytour',channel:index%2?'max':'telegram',
      display_name:'Гость '+(index+1),priority_reason:'task_due',last_preview_text:'Уточните даты'
    }));
    const {calls,errors}=await openCoreInbox(page,null,{
      messageAge:180000,inbox:{conversations,has_more:true}
    });
    await page.setViewportSize({width,height:320});
    const search=page.locator('.m3in-search');
    await page.locator('.m3in-channel').selectOption('telegram');
    await expect(page.locator('.m3in-filters')).toHaveCount(0);
    await search.fill('Гость');
    const rows=page.locator('.m3in-row');
    await expect(rows).toHaveCount(50);
    await rows.nth(3).click();
    await expect(page.locator('.m3in-bubble')).toHaveCount(50);
    conversations[6]={...conversations[6],id:101,display_name:'Гость 101'};
    await page.locator(width===320?'.m3in-back':'.m3in-refresh').click();
    await expect(page.locator('.m3in-notice')).toContainText('Диалога больше нет');
    await expect(search).toBeFocused();
    await expect(search).toHaveValue('Гость');
    await expect(rows).toHaveCount(50);
    await search.press('ArrowDown');
    await page.keyboard.press('End');
    await page.keyboard.press('ArrowUp');
    const focused=page.locator('.m3in-row:focus');
    await expect(focused).toContainText('Гость 97');
    await expect(focused.locator('.m3in-person')).toBeInViewport({ratio:0.98,timeout:1000});
    await expect(focused).toBeInViewport({ratio:0.98,timeout:1000});
    for (const height of [421,420]) {
      await page.setViewportSize({width,height});
      await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done))));
      await expect(focused.locator('.m3in-person')).toBeInViewport({ratio:0.98,timeout:1000});
    }
    await page.keyboard.press('Escape');
    await expect(search).toBeFocused();
    await expect(search).toBeInViewport({ratio:0.98,timeout:1000});
    await search.fill('Гость 97');
    await expect(rows).toHaveCount(1);
    await expect(page.locator('.m3in-channel')).toBeInViewport({ratio:0.98});
    await rows.first().scrollIntoViewIfNeeded();
    await expect(rows.first()).toBeInViewport({ratio:0.98});
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','inbox']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 dialogue search identifies the open contact after filtering the list to another channel',async({page})=>{
  const channel=await openChannelList(page,1080);
  await page.locator('.m3in-row').nth(2).click();
  const open=page.getByRole('button',{name:'Поиск в диалоге'});
  await open.click();
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await find.fill('Вопрос 3');
  await channel.selectOption('website');
  await expect(page.locator('.m3in-row')).toHaveCount(1);
  await expect(page.locator('.m3in-row')).toContainText('Гость 13');
  await expect(page.locator('.m3in-head h2')).toBeVisible({timeout:1000});
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость 3');
  await expect(page.locator('.m3in-head small')).toHaveText('Telegram');
  await expect(find).toHaveAccessibleDescription('Гость 3 Telegram');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 1');
  await find.fill('Гость 3');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await page.locator('.m3in-row').click();
  await expect(find).toHaveCount(0);
  await open.click();
  await expect(find).toHaveAccessibleDescription('Гость 13 Сайт');
  await expect(find).toHaveValue('');
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('.m3in-head,.m3in-find')).toHaveCount(0);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[3,13]]);
});

base('Manager3 dialogue search keeps the contact and channel visible beside a tall Ghost on a short phone',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    rows[0].display_name='Александра '.repeat(12);
    rows[0].channel='telegram';
    window.snapshot={
      messages:[{id:1,conversation_id:1,sender_type:'customer',text:'Вопрос о поездке'}],
      current_source_id:1,
      ghost_audit:{state:'ready',viewer_id:2,conversation_id:1,latest_message_id:1,last_tourist_message_id:1,
        draft:'Подсказка '.repeat(100),expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}
    };
  });
  await page.locator('.m3in-refresh').click();
  await page.locator('.m3in-row').first().click();
  const open=page.getByRole('button',{name:'Поиск в диалоге'});
  await open.click();
  const find=page.getByRole('searchbox',{name:'Поиск в диалоге'});
  await find.fill('Вопрос');
  await expect(page.locator('.m3in-ghost')).toBeVisible();
  for (const width of [320,710]) {
    await page.setViewportSize({width,height:320});
    const head=page.locator('.m3in-head');
    await expect(head.locator('h2')).toBeInViewport({ratio:0.99,timeout:1000});
    await expect(head.locator('small')).toBeInViewport({ratio:0.99});
    await expect(head.locator('small')).toHaveText('Telegram');
    await expect(head.locator('button:visible')).toHaveCount(0);
    await expect(find).toBeFocused();
    await expect(find).toBeInViewport({ratio:0.99});
    await expect(page.locator('.m3in-count')).toHaveText('1 из 1');
    expect(await head.evaluate(node=>node.scrollWidth<=node.clientWidth)).toBe(true);
    await expect.poll(async()=> (await searchHit(page))?.visible).toBe(true);
  }
  await find.press('Escape');
  await expect(open).toBeFocused();
  await expect(page.locator('.m3in-head h2')).toHaveCount(1);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[1]]);
});

base('Manager3 folds a late Ghost in short CORE search and removes the focused control at expiry',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  await page.clock.install();
  const {history,calls,errors}=await openCoreChat(page,gate,{draft:'Какие даты? '.repeat(75)});
  await page.setViewportSize({width:320,height:320});
  await page.locator('.m3in-find-open').click();
  const input=page.locator('.m3in-find input');
  await input.fill('Сообщение 17');
  release();
  const toggle=page.getByRole('button',{name:'Ghost · Подсказка'});
  const text=page.locator('.m3in-ghost p');
  await expect(text).toBeVisible();
  await expect(toggle).toHaveAttribute('aria-expanded','true',{timeout:1000});
  const height=()=>history.evaluate(node=>node.clientHeight);
  const small=await height();
  await toggle.press('Enter');
  await expect(text).toBeHidden();
  await expect(toggle).toHaveAttribute('aria-expanded','false');
  expect(await height()).toBeGreaterThanOrEqual(small+32);
  expect(await searchHit(page)).toMatchObject({text:'Сообщение 17',visible:true});
  await toggle.press('Space');
  await expect(text).toBeVisible();
  await expect(toggle).toBeFocused();
  await expect.poll(async()=> (await searchHit(page))?.visible).toBe(true);
  await toggle.press('Enter');
  const jump=page.getByRole('button',{name:'К реплике клиента'});
  await expect(jump).toBeInViewport({ratio:0.98});
  await jump.press('Enter');
  const last=history.locator('article').last();
  await expect(last).toBeFocused();
  await expect(last).toBeInViewport();
  await toggle.focus();
  await page.clock.fastForward(65000);
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  await expect(history).toBeFocused();
  await expect(input).toHaveValue('Сообщение 17');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 folding Ghost keeps the reading anchor and never follows a different selection',async({page})=>{
  await openInbox(page,1080);
  await page.evaluate(()=>{
    const messages=Array.from({length:40},(_,i)=>({id:i+1,conversation_id:1,sender_type:'customer',text:'Текст '+i}));
    window.snapshot={messages,current_source_id:40,ghost_audit:{state:'ready',draft:'Даты поездки '.repeat(100),
      viewer_id:2,conversation_id:1,latest_message_id:40,last_tourist_message_id:40,
      expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
  });
  const rows=page.locator('.m3in-row'), history=page.locator('.m3in-history');
  await rows.first().click();
  const toggle=page.getByRole('button',{name:'Ghost · Подсказка'});
  await expect(toggle).toBeVisible({timeout:1000});
  const atEnd=()=>history.evaluate(n=>n.scrollHeight-n.clientHeight-n.scrollTop<=2);
  await toggle.click();
  expect(await atEnd()).toBe(true);
  await toggle.click();
  expect(await atEnd()).toBe(true);
  const near=await history.evaluate(n=>{n.scrollTop=n.scrollHeight-n.clientHeight-10;return n.scrollTop;});
  await toggle.click();
  expect(await history.evaluate(n=>n.scrollTop)).toBeLessThan(near);
  await toggle.click();
  expect(await history.evaluate(n=>n.scrollTop)).toBe(near);
  // A deliberate scroll in the larger history must supersede the clamped position.
  await toggle.click();
  await history.evaluate(n=>n.scrollTop=200);
  await toggle.click();
  expect(await history.evaluate(n=>n.scrollTop)).toBe(200);
  const top=await history.evaluate(n=>{n.scrollTop=300;return n.scrollTop;});
  await toggle.click();
  await toggle.click();
  expect(await history.evaluate(n=>n.scrollTop)).toBe(top);
  const stale=await toggle.elementHandle();
  await toggle.click();
  await page.evaluate(()=>delete window.snapshot);
  await rows.nth(1).click();
  await expect(page.locator('.m3in-ghost p')).toHaveText('Подсказка для 2');
  await stale.evaluate(node=>node.click());
  await expect(toggle).toHaveAttribute('aria-expanded','true');
  await expect(page.locator('.m3in-ghost p')).toBeVisible();
  await toggle.click();
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1,2]]);
});

async function openNearEndWithGhost(page){
  await openInbox(page,390);
  await page.evaluate(()=>{
    const messages=Array.from({length:40},(_,i)=>({id:i+1,conversation_id:1,sender_type:'customer',text:'Рейс '+i}));
    window.snapshot={messages,current_source_id:40,ghost_audit:{state:'ready',draft:'Даты поездки '.repeat(100),
      viewer_id:2,conversation_id:1,latest_message_id:40,last_tourist_message_id:40,
      expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
  });
  await page.locator('.m3in-row').first().click();
  const history=page.locator('.m3in-history'),toggle=page.locator('.m3in-ghost-toggle');
  const near=await history.evaluate(n=>{n.scrollTop=n.scrollHeight-n.clientHeight-60;return n.scrollTop;});
  async function findEarlier(){
    await page.locator('.m3in-find-open').click();
    await page.locator('.m3in-find input').fill('Рейс 10');
    await expect(page.locator('.m3in-count')).toHaveText('1 из 1');
  }
  return {history,toggle,near,findEarlier};
}

for (const scenario of ['reading','folded','searching','at end','manual scroll','refreshing twice']) {
  base('Manager3 refresh after Ghost expiry while '+scenario,async({page})=>{
    await page.clock.install();
    const {history,toggle,near,findEarlier}=await openNearEndWithGhost(page);
    if(scenario==='folded')await toggle.click();
    if(scenario==='searching')await findEarlier();
    if(scenario==='at end')await history.evaluate(n=>{n.scrollTop=n.scrollHeight;});
    await page.clock.fastForward(65000);
    await expect(toggle).toHaveCount(0);
    if(scenario==='searching')await page.getByRole('button',{name:'Закрыть поиск'}).click();
    expect(await history.evaluate(n=>n.scrollTop)).toBeLessThan(near);
    const twice=scenario==='refreshing twice';
    if(twice){
      await page.locator('.m3in-recheck').click();
      await expect(history.locator('article')).toHaveCount(40);
    }
    await history.evaluate((n,manual)=>{
      if(manual)n.scrollTop=200;
      for(let id=41;id<=55;id++)snapshot.messages.push({id,conversation_id:1,sender_type:'customer',text:'Отель '+id});
      snapshot.current_source_id=55;
      snapshot.ghost_audit=null;
      document.querySelector('.m3in-recheck').click();
    },scenario==='manual scroll');
    await expect(history.locator('article')).toHaveCount(55);
    if(scenario==='at end'){
      await expect(page.locator('.m3in-jump')).toBeHidden();
      expect(await history.evaluate(n=>n.scrollHeight-n.scrollTop-n.clientHeight)).toBeLessThanOrEqual(2);
    }else{
      expect(await history.evaluate(n=>n.scrollTop)).toBe(scenario==='manual scroll'?200:near);
    }
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,twice?[1,1,1]:[1,1]]);
  });
}

for (const action of ['refresh','search then refresh','manual scroll then refresh']) {
  base('Manager3 keeps the folded reading position through '+action,async({page})=>{
    const {history,toggle,near,findEarlier}=await openNearEndWithGhost(page);
    await toggle.click();
    expect(await history.evaluate(n=>n.scrollTop)).toBeLessThan(near);
    if(action==='search then refresh')await findEarlier();
    await page.evaluate(()=>{
      for(let id=41;id<=55;id++)snapshot.messages.push({id,conversation_id:1,sender_type:'customer',text:'Отель '+id});
      snapshot.current_source_id=snapshot.ghost_audit.latest_message_id=snapshot.ghost_audit.last_tourist_message_id=55;
    });
    const manual=action==='manual scroll then refresh';
    if(manual){
      // A refresh can arrive before the pending scroll event.
      await history.evaluate(n=>{n.scrollTop=200;document.querySelector('.m3in-recheck').click();});
    }else await page.locator('.m3in-recheck').click();
    await expect(history.locator('article')).toHaveCount(55);
    await expect(page.locator('.m3in-jump')).toHaveText('Новые ↓');
    expect(await history.evaluate(n=>n.scrollTop)).toBe(manual?200:near);
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1,1]]);
  });
}

for (const when of ['before','during']) {
  base('Manager3 restores the reading position after folding Ghost '+when+' search',async({page})=>{
    const {history,toggle,near,findEarlier}=await openNearEndWithGhost(page);
    if(when==='before')await toggle.click();
    await findEarlier();
    if(when==='during')await toggle.click();
    await page.getByRole('button',{name:'Закрыть поиск'}).click();
    await expect(toggle).toHaveAttribute('aria-expanded','false');
    expect(await history.evaluate(n=>n.scrollTop)).toBeLessThan(near);
    await toggle.click();
    expect(await history.evaluate(n=>n.scrollTop)).toBe(near);
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
  });
}

base('Manager3 refuses to reopen an expired Ghost before a delayed timer runs',async({page})=>{
  await openInbox(page,390);
  await page.locator('.m3in-row').first().click();
  const toggle=page.getByRole('button',{name:'Ghost · Подсказка'});
  await toggle.press('Enter');
  await expect(toggle).toHaveAttribute('aria-expanded','false');
  expect(await toggle.evaluate(node=>{
    const held=new KeyboardEvent('keydown',{key:'Enter',repeat:true,bubbles:true,cancelable:true});
    return node.dispatchEvent(held);
  })).toBe(false);
  const expired=await toggle.evaluate(node=>{
    const now=Date.now;
    const text=document.getElementById(node.getAttribute('aria-controls'));
    try {
      Date.now=()=>now()+65000;
      node.click();
      return {hidden:text.hidden,removed:!node.isConnected};
    } finally {Date.now=now;}
  });
  expect(expired).toEqual({hidden:true,removed:true});
  await expect(page.locator('.m3in-history')).toBeFocused();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 Ghost goes directly to the actual question past repeated text, buttons and service events',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    const messages=Array.from({length:50},(_,i)=>({id:100+i*3,conversation_id:1,sender_type:'system',text:'Событие '+i}));
    for(const i of [1,7]) Object.assign(messages[i],{sender_type:'customer',text:'Перенести на июль?'});
    Object.assign(messages[8],{sender_type:'customer',service_action:{type:'callback',label:'Перенести на июль?'}});
    Object.assign(messages[9],{sender_type:'customer',is_bot:true,text:'Перенести на июль?'});
    window.snapshot={messages,current_source_id:121,history:{mode:'latest',has_more:true},
      ghost_audit:{state:'ready',draft:'Какие даты? '.repeat(60),viewer_id:2,conversation_id:1,latest_message_id:247,
        last_tourist_message_id:121,expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}};
  });
  await page.locator('.m3in-row').first().click();
  const source=page.locator('.m3in-bubble').nth(7);
  await expect(source).not.toBeInViewport();
  const jump=page.getByRole('button',{name:'К реплике клиента'});
  await expect(jump).toBeInViewport({ratio:0.98,timeout:1000});
  await jump.press('Enter');
  await expect(source).toBeFocused();
  await expect(source).toBeInViewport({ratio:0.98});
  await page.locator('.m3in-find-open').click();
  const find=page.locator('.m3in-find input');
  await find.fill('Событие 47');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 1');
  await page.locator('.m3in-ghost-toggle').click();
  await jump.click();
  await expect(source).toBeFocused();
  await expect(source).toBeInViewport({ratio:0.98});
  await expect(find).toHaveValue('Событие 47');
  await expect(page.locator('.m3in-ghost p')).toBeHidden();
  expect(await page.locator('.m3in-ghost').evaluate(node=>node.scrollWidth<=node.clientWidth)).toBe(true);
  expect((await searchHit(page)).visible).toBe(false);
  const locate=page.getByRole('button',{name:'1 из 1. Вернуться к текущему совпадению'});
  const bounds=await locate.boundingBox();
  expect(Math.min(bounds.width,bounds.height)).toBeGreaterThanOrEqual(44);
  await locate.click();
  expect(await searchHit(page)).toMatchObject({text:'Событие 47',visible:true});
  await expect(find).not.toBeFocused();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 Ghost source navigation ignores stale controls after a switch and delayed expiry',async({page})=>{
  await openInbox(page,1080);
  const rows=page.locator('.m3in-row');
  await rows.first().click();
  const jump=page.getByRole('button',{name:'К реплике клиента'});
  await expect(jump).toBeVisible({timeout:1000});
  const stale=await jump.elementHandle();
  await rows.nth(1).click();
  await expect(page.locator('.m3in-ghost p')).toHaveText('Подсказка для 2');
  const search=page.locator('.m3in-search');
  await search.focus();
  await stale.evaluate(node=>node.click());
  await expect(search).toBeFocused();
  await jump.evaluate(node=>{
    node.focus();
    const now=Date.now;
    try {
      Date.now=()=>now()+65000;
      node.click();
    } finally {Date.now=now;}
  });
  await expect(page.locator('.m3in-ghost')).toHaveCount(0);
  await expect(page.locator('.m3in-history')).toBeFocused();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1,2]]);
});

base('Manager3 late Ghost source uses the admitted CORE transcript and respects revocation during focus',async({page})=>{
  let release;
  const gate=new Promise(done=>release=done);
  const {calls,errors,history}=await openCoreChat(page,gate);
  const jump=page.getByRole('button',{name:'К реплике клиента'});
  await expect(jump).toHaveCount(0);
  const source=history.locator('article').last();
  await history.evaluate(node=>node.scrollTop=0);
  release();
  await expect(jump).toBeVisible();
  await expect(source).not.toBeInViewport();
  await jump.click();
  await expect(source).toBeFocused();
  await expect(source).toBeInViewport({ratio:0.98});
  await jump.focus();
  await source.evaluate(node=>node.addEventListener('focus',()=>window.dispatchEvent(new Event('pagehide')),{once:true}));
  await jump.press('Enter');
  await expect(page.locator('.m3in-ghost,.m3in-history')).toHaveCount(0);
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 return to current hit keeps the chosen result after leaving it on a phone',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    window.snapshot={history:{mode:'latest',has_more:false},messages:Array.from({length:80},(_,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text:[1,25,74].includes(i)?'Тур '+i:'Даты '+i}))};
  });
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-find-open').click();
  const input=page.locator('.m3in-find input'),count=page.locator('.m3in-count');
  await input.fill('Тур');
  await page.getByRole('button',{name:'К совпадению выше'}).click();
  await expect(count).toHaveText('2 из 3');
  expect(await searchHit(page)).toMatchObject({after:' 25',visible:true});
  await page.locator('.m3in-history').evaluate(node=>node.scrollTop=0);
  expect((await searchHit(page)).visible).toBe(false);
  const range=await page.evaluateHandle(()=>[...CSS.highlights.get('m3in-current')][0]);
  await count.click();
  expect(await range.evaluate(r=>CSS.highlights.get('m3in-current').has(r))).toBe(true);
  expect(await searchHit(page)).toMatchObject({after:' 25',visible:true});
  await expect(count).toHaveText('2 из 3');
  await expect(input).not.toBeFocused();
  await page.getByRole('button',{name:'К совпадению ниже'}).click();
  expect(await searchHit(page)).toMatchObject({after:' 74',visible:true});
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 return to current hit ignores a closed search and offers no action without results',async({page})=>{
  await openInbox(page,960);
  await page.evaluate(()=>{
    window.snapshot={history:{mode:'latest',has_more:false},messages:Array.from({length:80},(_,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text:'Даты '+i}))};
  });
  await page.locator('.m3in-row').first().click();
  const open=page.locator('.m3in-find-open'),input=page.locator('.m3in-find input');
  const locate=page.getByRole('button',{name:/Вернуться к текущему совпадению/});
  await open.click();
  await input.fill('Даты 1');
  const stale=await locate.elementHandle();
  await input.press('Escape');
  await open.click();
  await expect(locate).toHaveCount(0);
  await input.fill('Даты 79');
  const history=page.locator('.m3in-history');
  await history.evaluate(node=>node.scrollTop=0);
  await stale.evaluate(node=>node.click());
  await expect(input).toBeFocused();
  expect(await history.evaluate(node=>node.scrollTop)).toBe(0);
  await input.press('Tab');
  await expect(locate).toBeFocused();
  await page.keyboard.press('Enter');
  expect(await searchHit(page)).toMatchObject({text:'Даты 79',visible:true});
  await input.fill('нет такого');
  await expect(locate).toHaveCount(0);
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  expect(await searchHit(page)).toBeNull();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 distinguishes identical prices by Moscow year across midnight on a short phone',async({page})=>{
  await openInbox(page,320);
  const times=['2025-12-31T21:00:00Z','2026-12-31T20:59:59Z','2026-12-31T21:00:00Z','2027-02-29T21:00:00Z','2026-11-02 23:40:00'];
  await page.evaluate(stamps=>{
    window.snapshot={messages:stamps.map((created_at,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'125 000 ₽',created_at}))};
  },times);
  await page.locator('.m3in-row').first().click();
  const labels=page.locator('.m3in-bubble small');
  await expect(labels).toHaveText([/янв.*2026.*00:00\s+МСК/,/дек.*2026.*23:59\s+МСК/,
    /янв.*2027.*00:00\s+МСК/,'Клиент',/2 нояб.*2026/],{timeout:1200});
  expect(await labels.locator('time').evaluateAll(nodes=>nodes.map(node=>node.dateTime))).toEqual([...times.slice(0,3),'2026-11-02']);
  await page.locator('.m3in-find-open').click();
  const input=page.locator('.m3in-find input');
  await input.fill('2027');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await input.fill('125 000');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 5');
  expect(await page.locator('.m3in-history').evaluate(h=>h.scrollWidth<=h.clientWidth)).toBe(true);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 formats one Moscow minute once while retaining each exact instant',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    const get=Object.getOwnPropertyDescriptor(Intl.DateTimeFormat.prototype,'format').get;
    window.clockCalls=0;
    Object.defineProperty(Intl.DateTimeFormat.prototype,'format',{configurable:true,get(){
      const format=get.call(this);
      return value=>{window.clockCalls++;return format(value);};
    }});
    window.snapshot={messages:Array.from({length:200},(_,i)=>({
      id:i+1,conversation_id:1,sender_type:'customer',text:'Цена '+i,
      created_at:new Date(Date.UTC(2026,11,31,20,59,i)).toISOString().replace('.000Z','Z')}))};
  });
  await page.locator('.m3in-row').first().click();
  await expect(page.locator('.m3in-bubble')).toHaveCount(200);
  expect(await page.evaluate(()=>clockCalls)).toBe(4);
  const stamps=page.locator('.m3in-bubble time');
  await expect(stamps.nth(59)).toHaveText(/2026.*23:59/);
  await expect(stamps.nth(60)).toHaveText(/2027.*00:00/);
  await expect(stamps.last()).toHaveText(/2027.*00:02/);
  expect(await stamps.evaluateAll(nodes=>new Set(nodes.map(node=>node.dateTime)).size)).toBe(200);
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

for(const width of [320,1080]){
  base('Manager3 shows the matching price inside long inbox previews at '+width,async({page})=>{
    await openInbox(page,width);
    const intro='İзмир   '+('Дубаи\u0306  🌴 Варианты вылета на двоих. '.repeat(5));
    const original=intro+'Цена не 125\u202f000 ₽, а 130 000 ₽';
    await page.evaluate(({intro,original})=>{
      window.rows=[
        {...rows[0],last_preview_text:original},
        {...rows[1],channel:'telegram',last_preview_text:intro+'https://example.org/очень-длинная-ссылка-на-подборку/123456 Итого 125 000 ₽ за тур'},
        {...rows[2],display_name:'Заявка 125 000 ₽',last_preview_text:intro+'Есть вопрос'}
      ];
    },{intro,original});
    await page.locator('.m3in-refresh').click();
    const list=page.locator('.m3in-row'), previews=list.locator('.m3in-preview');
    const search=page.locator('.m3in-search');
    await expect(list).toHaveCount(3);
    const height=await list.first().evaluate(el=>el.offsetHeight);
    const priceVisible=()=>previews.first().evaluate(node=>{
      const text=node.firstChild, i=text.data.indexOf('125');
      if(i<0)return false;
      const range=document.createRange();
      range.setStart(text,i);
      range.setEnd(text,text.data.indexOf('₽',i)+1);
      const hit=range.getBoundingClientRect(), box=node.getBoundingClientRect();
      return hit.width>0 && hit.left>=box.left-1 && hit.right<=box.right+1;
    });
    expect(await priceVisible()).toBe(false);
    await search.fill('125 000 ₽');
    await expect(list.locator('strong')).toHaveText(['Гость 1','Гость 2','Заявка 125 000 ₽']);
    expect(await priceVisible()).toBe(true);
    expect(await previews.first().textContent()).toContain('не 125\u202f000 ₽, а 130 000 ₽');
    expect(await previews.nth(2).textContent()).toBe(intro+'Есть вопрос');
    expect(await list.first().evaluate(el=>el.offsetHeight)).toBe(height);
    await search.fill('000 ₽');
    expect(await previews.first().textContent()).toContain('не 125\u202f000 ₽');
    await search.fill('000 ₽x');
    await expect(list).toHaveCount(0);
    await search.fill('000 ₽');
    expect(await priceVisible()).toBe(true);
    await page.locator('.m3in-channel').selectOption('telegram');
    await expect(previews).toHaveCount(1);
    expect(await previews.first().textContent()).toContain('Итого 125 000 ₽');
    await search.fill('125 000 ₽');
    expect(await priceVisible()).toBe(true);
    await search.fill('');
    await page.locator('.m3in-channel').selectOption('');
    expect(await previews.first().textContent()).toBe(original);
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
  });
}

base('Manager3 tracks a matching destination inside the same row across edits and reload',async({page})=>{
  await openInbox(page,390);
  const intro='Дубровник. '+('Е\u0308лка   İ 🌊 '.repeat(10));
  const original=intro+'Едем в Дубаи\u0306‑Марину <b>в мае</b>';
  await page.evaluate(original=>{window.rows=[{...rows[0],last_preview_text:original}];},original);
  await page.locator('.m3in-refresh').click();
  const search=page.locator('.m3in-search'),preview=page.locator('.m3in-preview');
  await expect(preview).toHaveCount(1);
  await search.fill('дуб');
  expect(await preview.textContent()).toBe(original);
  await search.fill('дубай-м');
  expect(await preview.textContent()).toMatch(/^… .*Едем в Дубаи\u0306‑Марину <b>в мае<\/b>$/);
  await expect(preview.locator('b')).toHaveCount(0);
  await search.fill('дуб');
  expect(await preview.textContent()).toBe(original);
  await search.fill('дубай-м');
  await page.evaluate(()=>{rows[0].last_preview_text='Дубай-Марина с завтраком';});
  await page.locator('.m3in-refresh').click();
  await expect(preview).toHaveText('Дубай-Марина с завтраком');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([3,[]]);
});

base('Manager3 keeps a refusal near the matching price inside a cropped preview',async({page})=>{
  await openInbox(page,320);
  await page.evaluate(()=>{
    const intro='Добрый день. Высылаю ещё несколько вариантов на двоих. ';
    window.rows=['Мы с мужем не готовы платить 125 000 ₽',
      'с 01.01.2027 до 12.01.2027 125 000 ₽ за тур',
      'Не подходит. Ищем тур до 1 125 000 ₽ на всех',
      'Мой ответ «Не готовы платить 125 000 ₽ за ночь»']
      .map((text,i)=>({...rows[i],last_preview_text:intro+text}));
  });
  await page.locator('.m3in-refresh').click();
  const results=page.locator('.m3in-preview');
  await expect(results).toHaveCount(4);
  for(const q of ['125','000 ₽']){
    await page.locator('.m3in-search').fill(q);
    await expect(results.first()).toContainText('не готовы платить 125 000 ₽',{timeout:1000});
    await expect(results.nth(1)).toHaveText('… до 12.01.2027 125 000 ₽ за тур');
    await expect(results.nth(2)).toContainText('до 1 125 000 ₽ на всех');
    await expect(results.last()).toContainText('«Не готовы платить 125 000 ₽ за ночь»');
  }
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

for(const width of [390,1080]){
  base('Manager3 continues an inbox price search once on explicit dialogue search at '+width,async({page})=>{
    await openInbox(page,width);
    await page.evaluate(()=>{
      const text='Подскажите, остался ли тот вариант на эти даты? Бюджет до 125\u202f000 ₽';
      rows[0].last_preview_text=text;
      window.snapshot={messages:['Было 125 000 ₽ в апреле','Уточняю',text].map((text,i)=>({
        id:i+1,conversation_id:1,sender_type:i===1?'manager':'customer',text
      }))};
    });
    await page.locator('.m3in-refresh').click();
    const search=page.locator('.m3in-search'),open=page.locator('.m3in-find-open');
    const input=page.locator('.m3in-find input'),count=page.locator('.m3in-count');
    const query='125 000 ₽';
    await search.fill(query);
    await page.locator('.m3in-row').click();
    await expect(open).toBeVisible();
    await expect(input).toHaveCount(0);
    await open.click();
    await expect(input).toHaveValue(query,{timeout:1000});
    await expect(input).toBeFocused();
    expect(await input.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([0,query.length]);
    await expect(count).toHaveText('1 из 2');
    await input.press('Enter');
    await expect(count).toHaveText('2 из 2');
    await input.press('Escape');
    await open.click();
    await expect(input).toHaveValue('');
    await input.fill('уточняю');
    await expect(count).toHaveText('1 из 1');
    await input.press('Escape');
    if(width===390)await page.locator('.m3in-back').click();
    await expect(search).toHaveValue(query);
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([width===390?3:2,[1]]);
  });
}

base('Manager3 does not carry a contact name or another row filter into the dialogue',async({page})=>{
  await openInbox(page,1080);
  await page.evaluate(()=>{
    rows[0].last_preview_text='Привет';
    rows[1].display_name='Привет';
    rows[1].last_preview_text='Привет всем';
  });
  await page.locator('.m3in-refresh').click();
  const rows=page.locator('.m3in-row'),search=page.locator('.m3in-search');
  await search.fill('Привет');
  await rows.first().click();
  await expect(page.locator('.m3in-find-open')).toBeVisible();
  await rows.nth(1).click();
  await expect(page.locator('.m3in-head h2')).toHaveText('Привет');
  await page.locator('.m3in-find-open').click();
  await expect(page.locator('.m3in-find input')).toHaveValue('');
  expect(await page.evaluate(()=>reads)).toEqual([1,2]);
});

base('Manager3 discards an inbox search changed during a delayed conversation read',async({page})=>{
  await openInbox(page,1080);
  await page.evaluate(()=>{window.waitForRead=true;});
  const search=page.locator('.m3in-search');
  await search.fill('Тур 1');
  await page.locator('.m3in-row').first().click();
  await page.waitForFunction(()=>window.releaseRead!==undefined);
  await search.fill('Тур 2');
  await search.fill('Тур 1');
  await page.evaluate(()=>releaseRead());
  await page.locator('.m3in-find-open').click();
  await expect(page.locator('.m3in-find input')).toHaveValue('');
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 discards an inbox search when the loaded contact now matches',async({page})=>{
  await openInbox(page,1080);
  await page.evaluate(()=>{rows[0].display_name='Тур 1';});
  await page.locator('.m3in-search').fill('Тур 1');
  await page.locator('.m3in-row').first().click();
  await expect(page.locator('.m3in-head h2')).toHaveText('Тур 1');
  await page.locator('.m3in-find-open').click();
  await expect(page.locator('.m3in-find input')).toHaveValue('',{timeout:1000});
});

base('Manager3 discards an inbox search during unfinished list composition',async({page})=>{
  await openInbox(page,1080);
  const search=page.locator('.m3in-search');
  await search.fill('Тур 1');
  await page.locator('.m3in-row').first().click();
  await expect(page.locator('.m3in-find-open')).toBeVisible();
  await search.focus();
  await search.evaluate(input=>{
    input.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
    input.value='Тур 2';
    input.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true}));
    document.querySelector('.m3in-find-open').click();
  });
  await expect(page.locator('.m3in-find input')).toHaveValue('',{timeout:1000});
  await expect(page.locator('.m3in-row').first()).toContainText('Тур 2');
});

base('Manager3 discards an inbox search longer than the dialogue limit without truncation',async({page})=>{
  await openInbox(page,1080);
  const query='я'.repeat(201);
  await page.evaluate(q=>{rows[0].last_preview_text=q;},query);
  await page.locator('.m3in-refresh').click();
  await page.locator('.m3in-search').fill(query);
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-find-open').click();
  await expect(page.locator('.m3in-find input')).toHaveValue('');
});

for(const width of [390,1080]){
  base('Manager3 keeps the price range and surcharge in a matching excerpt at '+width,async({page})=>{
    await openInbox(page,width);
    const labels=['от 99 000 ₽ до 125 000 ₽ за тур','98 000 руб. — 125 000 руб. за тур',
      'Доплата составит 125 000 ₽ за двоих','Предоплата за бронь составит 125 000 ₽ до пятницы',
      'Без доплаты не получится. Итого 125 000 ₽'];
    await page.evaluate(labels=>{
      const intro='Отправляю ещё несколько вариантов на ваши даты. ';
      window.rows=labels.map((text,i)=>({...rows[i],last_preview_text:intro+text}));
    },labels);
    await page.locator('.m3in-refresh').click();
    const previews=page.locator('.m3in-preview'), search=page.locator('.m3in-search');
    for(const query of ['125','000 ₽ за','000 руб. за','125 000']){
      await search.fill(query);
      const indices=query==='000 ₽ за'?[0,2]:query==='000 руб. за'?[1]:[0,1,2,3,4];
      await expect(previews).toHaveCount(indices.length);
      expect(await previews.allTextContents()).toEqual(indices.map(i=>'… '+(i===4?'Итого 125 000 ₽':labels[i])));
    }
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
  });
}

base('Manager3 distinguishes an attached currency range from an earlier payment sentence',async({page})=>{
  await openInbox(page,390);
  await page.evaluate(()=>{
    const intro='Ответ по условиям брони на ваши даты. ';
    window.rows=['от 99 000₽ до 125 000₽ за тур','Доплата 5 000 руб. Полная стоимость тура 125 000₽ за тур',
      'Аванс от 10 000 руб. до 125 000₽ за тур'].map((text,i)=>({...rows[i],last_preview_text:intro+text}));
  });
  await page.locator('.m3in-refresh').click();
  await page.locator('.m3in-search').fill('000₽ за');
  expect(await page.locator('.m3in-preview').allTextContents()).toEqual([
    '… от 99 000₽ до 125 000₽ за тур','… Полная стоимость тура 125 000₽ за тур','… Аванс от 10 000 руб. до 125 000₽ за тур'
  ]);
});
base('Manager3 quick view keeps the active conversation and uses only the list snapshot',async({page})=>{
  await openInbox(page,960);
  const items=page.locator('.m3in-row');
  await items.nth(1).click();
  const ghost=page.locator('.m3in-ghost');
  await expect(ghost).toContainText('Подсказка для 2');
  const more=page.getByRole('button',{name:'Быстрый просмотр — Гость 1',exact:true});
  await expect(more).toHaveCount(1,{timeout:800});
  await more.press('Enter');
  const sheet=page.getByRole('dialog');
  await expect(sheet).toContainText('Тур 1');
  await expect(sheet).toContainText('Наступил срок задачи');
  await page.keyboard.press('Escape');
  await expect(sheet).toHaveCount(0);
  await expect(more).toBeFocused();
  await expect(items.nth(1)).toHaveAttribute('aria-pressed','true');
  await expect(ghost).toContainText('Подсказка для 2');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[2]]);
});

base('Manager3 quick view releases a held row without reading it and clears on session change',async({page})=>{
  await openInbox(page,360);
  const item=page.locator('.m3in-row').nth(18);
  await item.scrollIntoViewIfNeeded();
  const list=page.locator('.m3in-list');
  const top=await list.evaluate(node=>node.scrollTop);
  await item.click({delay:620});
  const sheet=page.getByRole('dialog');
  await expect(sheet).toContainText('Тур 19',{timeout:1200});
  await expect(sheet).not.toContainText('Последняя активность');
  await sheet.getByRole('button',{name:'Закрыть'}).click();
  await expect(item).toBeFocused();
  expect(await list.evaluate(node=>node.scrollTop)).toBe(top);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[]]);
  await item.click();
  await expect(page.locator('.m3in-chat h2')).toHaveText('Гость 19');
  await page.locator('.m3in-back').click();
  await page.locator('.m3in-more').nth(18).click();
  await expect(sheet).toContainText('Гость 19');
  await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
  await expect(page.locator('dialog,.m3in-row')).toHaveCount(0);
  await expect(page.locator('main')).not.toContainText('Гость 19');
  expect(await page.evaluate(()=>reads)).toEqual([19]);
});

base('Manager3 quick view cancels on movement, scrolling, filtering and interrupted touch',async({page})=>{
  await openInbox(page,390);
  await page.clock.install();
  const first=page.locator('.m3in-row').first();
  const touch={pointerType:'touch',pointerId:42,isPrimary:true,button:0,clientX:80,clientY:120};
  const sheet=page.locator('dialog');
  for(const action of ['move','scroll','cancel','filter']){
    await first.dispatchEvent('pointerdown',touch);
    if(action==='move')await first.dispatchEvent('pointermove',{...touch,clientX:112});
    if(action==='scroll')await page.locator('.m3in-list').dispatchEvent('scroll');
    if(action==='cancel')await first.dispatchEvent('pointercancel',touch);
    if(action==='filter')await page.locator('.m3in-search').fill('Гость 23');
    await page.clock.fastForward(600);
    await expect(sheet).toHaveCount(0);
  }
  await first.dispatchEvent('pointerdown',touch);
  await page.clock.fastForward(600);
  await expect(sheet).toContainText('Тур 23');
  await first.dispatchEvent('pointerup',touch);
  await first.dispatchEvent('click');
  await expect(sheet).toContainText('Тур 23');
  await page.evaluate(()=>{
    Object.defineProperty(document,'hidden',{value:true,configurable:true});
    document.dispatchEvent(new Event('visibilitychange'));
  });
  await expect(page.locator('dialog,.m3in-row')).toHaveCount(0);
  expect(await page.evaluate(()=>reads)).toEqual([]);
});

base('Manager3 quick view clears on blur in the bundled workspace without an API read',async({page})=>{
  const {calls,errors}=await openCoreInbox(page);
  await page.locator('.m3in-more').click();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
  await expect(page.locator('dialog,.m3in-row')).toHaveCount(0);
  expect(calls.map(([action])=>action)).toEqual(['session','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 quick view keyboard stays in preview controls across rotation',async({page})=>{
  await openInbox(page,360);
  const buttons=page.locator('.m3in-more');
  await buttons.first().press('ArrowDown');
  await expect(buttons.nth(1)).toBeFocused({timeout:800});
  await page.keyboard.press('End');
  await expect(buttons.last()).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('dialog')).toContainText('Тур 26');
  await page.setViewportSize({width:680,height:330});
  await page.keyboard.press('Escape');
  await expect(buttons.last()).toBeFocused();
  await expect(buttons.last()).toBeInViewport({ratio:0.98});
  await page.keyboard.press('Home');
  await expect(buttons.first()).toBeFocused();
  expect(await page.evaluate(()=>reads)).toEqual([]);
});

base('Manager3 quick view consumes the held click even if Escape precedes release',async({page})=>{
  await openInbox(page,980);
  const row=page.locator('.m3in-row').first();
  await row.hover();
  await page.mouse.down();
  await expect(page.getByRole('dialog')).toBeVisible();
  await page.keyboard.press('Escape');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await page.mouse.up();
  expect(await page.evaluate(()=>reads)).toEqual([]);
  await row.press('Enter');
  await expect(page.locator('.m3in-chat h2')).toHaveText('Гость 1');
  expect(await page.evaluate(()=>reads)).toEqual([1]);
});

base('Manager3 quick view expands the original price message without losing the filtered excerpt',async({page})=>{
  await openInbox(page,320);
  const original='Варианты на двоих. '.repeat(9)+'Доплата 125 000 ₽ за номер, а не цена тура.';
  await page.evaluate(value=>rows[0].last_preview_text=value,original);
  await page.locator('.m3in-refresh').click();
  const search=page.locator('.m3in-search'), row=page.locator('.m3in-row');
  await search.fill('125 000');
  await expect(row).toHaveCount(1);
  const excerpt=await row.locator('.m3in-preview').textContent();
  expect(excerpt).toContain('Доплата 125 000 ₽');
  expect(excerpt).not.toContain('Варианты');
  await page.locator('.m3in-more').click();
  await expect(page.getByRole('dialog').locator('p')).toHaveText(original);
  await page.keyboard.press('Escape');
  await expect(row.locator('.m3in-preview')).toHaveText(excerpt);
  await expect(search).toHaveValue('125 000');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 quick view locates the filtered price without scrolling the inbox on a short phone',async({page})=>{
  await openInbox(page,320);
  await page.setViewportSize({width:320,height:390});
  const price='125\u202f \u00a0000';
  const original='Начало. '.repeat(60)+'Доплата '+price+' ₽ за двоих. '+'Детали. '.repeat(65);
  await page.evaluate(value=>{for(const row of rows)row.last_preview_text=value;},original);
  await page.locator('.m3in-refresh').click();
  await page.locator('.m3in-search').fill('125 000');
  const more=page.locator('.m3in-more').nth(14), list=page.locator('.m3in-side');
  await more.scrollIntoViewIfNeeded();
  const top=await list.evaluate(node=>node.scrollTop);
  expect(top).toBeGreaterThan(0);
  await more.click();
  expect(await list.evaluate(node=>node.scrollTop)).toBe(top);
  const sheet=page.getByRole('dialog'), mark=sheet.locator('mark');
  await expect(mark).toHaveCount(1,{timeout:1000});
  expect(await mark.textContent()).toBe(price);
  expect(await sheet.locator('p').textContent()).toBe(original);
  await expect(mark).toBeInViewport({ratio:0.98});
  await expect(sheet.getByRole('button',{name:'Закрыть'})).toBeInViewport({ratio:0.98});
  await page.keyboard.press('Escape');
  await expect(more).toBeFocused();
  expect(await list.evaluate(node=>node.scrollTop)).toBe(top);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 quick view keeps original letters and punctuation around a literal search hit',async({page})=>{
  await openInbox(page,960);
  const original='  🏝️ İstanbul  Е\u0308лка‑маи\u0306 [2+1] <b>текст</b>';
  await page.evaluate(value=>rows[0].last_preview_text=value,original);
  await page.locator('.m3in-refresh').click();
  const sheet=page.getByRole('dialog');
  for(const [query,exact] of [['елка-май','Е\u0308лка‑маи\u0306'],['[2+1]','[2+1]'],['Гость 1',''],['','']]){
    await page.locator('.m3in-search').fill(query);
    await page.locator('.m3in-more').first().click();
    expect(await sheet.locator('p').textContent()).toBe(original);
    expect(await sheet.locator('mark').allTextContents()).toEqual(exact?[exact]:[]);
    await expect(sheet.locator('b')).toHaveCount(0);
    await page.keyboard.press('Escape');
  }
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 quick view keeps a hit on rotation and respects manual reading',async({page})=>{
  await openInbox(page,390);
  await page.setViewportSize({width:390,height:844});
  await page.evaluate(()=>rows[0].last_preview_text='Варианты в мае.\n'.repeat(16)+'Доплата 2500 ₽');
  await page.locator('.m3in-refresh').click();
  await page.locator('.m3in-search').fill('2500');
  await page.locator('.m3in-more').click();
  const sheet=page.getByRole('dialog'), body=sheet.locator('p'), mark=sheet.locator('mark');
  await expect(mark).toBeInViewport();
  await expect(body).not.toHaveAttribute('tabindex','0');
  await page.setViewportSize({width:680,height:320});
  await expect(mark).toBeInViewport({ratio:0.98,timeout:1200});
  await page.keyboard.press('Tab');
  await expect(body).toBeFocused();
  await body.evaluate(node=>node.scrollTop=0);
  await expect(mark).not.toBeInViewport();
  await page.setViewportSize({width:650,height:340});
  await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
  expect(await body.evaluate(node=>node.scrollTop)).toBe(0);
  await page.keyboard.press('Escape');
  await expect(sheet).toHaveCount(0);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[]]);
});

base('Manager3 quick view opens the filtered chat only on a separate tap',async({page})=>{
  await openInbox(page,320);
  await page.locator('.m3in-search').fill('Тур 19');
  const row=page.locator('.m3in-row');
  await row.click({delay:620});
  const dialog=page.getByRole('dialog');
  await expect(dialog).toContainText('Гость 19');
  expect(await page.evaluate(()=>reads)).toEqual([]);
  const open=dialog.getByRole('button',{name:'Открыть диалог'});
  await expect(open).toBeInViewport({ratio:0.98,timeout:1000});
  await open.evaluate(node=>window.previousOpen=node);
  await open.click();
  await expect(dialog).toHaveCount(0);
  await expect(page.locator('.m3in-chat h2')).toHaveText('Гость 19');
  await expect(page.locator('.m3in-chat h2')).toBeFocused();
  await page.evaluate(()=>previousOpen.click());
  await page.locator('.m3in-find-open').click();
  await expect(page.locator('.m3in-find input')).toHaveValue('Тур 19');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[19]]);
});

base('Manager3 quick view returns to the selected chat without replacing its search',async({page})=>{
  await openInbox(page,960);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-find-open').click();
  const input=page.locator('.m3in-find input');
  await input.fill('багаж');
  await page.locator('.m3in-more').first().press('Enter');
  const back=page.getByRole('dialog').getByRole('button',{name:'К диалогу'});
  await expect(back).toBeVisible({timeout:1000});
  await back.press('Enter');
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect(input).toHaveValue('багаж');
  await expect(page.locator('.m3in-history')).toBeFocused();
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[1]]);
});

base('Manager3 quick view ignores a previous dialog action after switching guest or session',async({page})=>{
  await openInbox(page,960);
  const more=page.locator('.m3in-more'), dialog=page.getByRole('dialog');
  await more.first().click();
  const open=dialog.getByRole('button',{name:'Открыть диалог'});
  await expect(open).toBeVisible({timeout:1000});
  await open.evaluate(node=>window.previousOpen=node);
  await page.keyboard.press('Escape');
  await more.nth(1).click();
  await page.evaluate(()=>previousOpen.click());
  await expect(dialog).toContainText('Гость 2');
  await open.evaluate(node=>{
    sessionEvents.dispatchEvent(new Event('change'));
    node.click();
  });
  await expect(dialog).toHaveCount(0);
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[]]);
});

base('Manager3 quick view keeps the action beside the task on a narrow phone',async({page})=>{
  await openInbox(page,320);
  await page.setViewportSize({width:320,height:360});
  await page.locator('.m3in-more').first().click();
  const footer=page.getByRole('dialog').locator('footer');
  await expect(footer).toContainText('Наступил срок задачи');
  expect(await footer.evaluate(node=>node.scrollWidth<=node.clientWidth)).toBe(true);
  await expect(footer.getByRole('button')).toBeInViewport({ratio:0.98});
});

base('Manager3 quick view returns to a pending chat without triggering a second read',async({page})=>{
  await openInbox(page,960);
  await page.evaluate(()=>window.waitForRead=true);
  await page.locator('.m3in-row').nth(1).click();
  await page.waitForFunction(()=>window.releaseRead!==undefined);
  await page.locator('.m3in-more').nth(1).press('Enter');
  await page.getByRole('dialog').getByRole('button',{name:'К диалогу'}).press('Enter');
  await expect(page.locator('.m3in-chat')).toBeFocused({timeout:800});
  await page.setViewportSize({width:390,height:700});
  await page.keyboard.press('Enter');
  await page.evaluate(()=>releaseRead());
  await expect(page.locator('.m3in-chat h2')).toHaveText('Гость 2');
  expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([1,[2]]);
});

for (const outcome of ['reordered','gone','revoked','denied','edited','preview','channel']) {
  base('Manager3 immediate return lets search run before readmission, '+outcome,async({page})=>{
    await openInbox(page,390);
    const rows=page.locator('.m3in-row'), search=page.locator('.m3in-search');
    await rows.first().click();
    await expect(page.locator('.m3in-history')).toContainText('Вопрос 1');
    await page.evaluate(outcome=>{
      window.waitForList=true;
      if(outcome==='gone') rows.splice(1,1);
      if(outcome==='channel') rows[1].channel='telegram';
      if(outcome==='denied') rows.push(rows[0]);
      rows.reverse();
    },outcome);
    await page.locator('.m3in-back').click();
    await expect(page.locator('.m3in-history')).toHaveCount(0);
    await expect(search).toBeEnabled({timeout:600});
    await search.fill('Гость 2');
    await expect(rows).toHaveCount(8);
    await rows.first().click();
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,[1]]);
    if(outcome==='edited') await search.fill('Гость 26');
    if(outcome==='preview') await page.locator('.m3in-more').nth(1).click();
    await page.evaluate(outcome=>{
      if(outcome==='revoked') sessionEvents.dispatchEvent(new Event('change'));
      finishList();
    },outcome);
    if(outcome==='denied'||outcome==='revoked') {
      await expect(rows).toHaveCount(0);
      if(outcome==='revoked') await expect(search).toHaveCount(0);
      else await expect(search).toHaveValue('');
    } else if(outcome==='reordered') {
      await expect(page.locator('.m3in-history')).toContainText('Вопрос 2');
    } else if(outcome==='preview') {
      await expect(page.locator('.m3in-sheet')).toContainText('Гость 20');
    } else {
      await expect(page.locator('.m3in-refresh')).toBeEnabled();
      await expect(rows).toHaveCount(outcome==='gone'?7:outcome==='channel'?8:1);
      await expect(rows.first()).toContainText('Гость 26');
    }
    expect(await page.evaluate(()=>[inboxReads,reads])).toEqual([2,outcome==='reordered'?[1,2]:[1]]);
  });
}

for(const action of ['read','search','write','leave']){
  base('Manager3 long history keeps the latest screen interactive during first layout: '+action,async({page})=>{
    await openInbox(page,390);
    const observed=await page.evaluate(async action=>{
      window.snapshot={history:{mode:'latest',has_more:true},messages:Array.from({length:200},(_,i)=>({
        id:i+1,conversation_id:1,sender_type:'customer',created_at:'2026-01-01T23:32:00Z',
        text:'Реплика №'+(i+1)+' · '+'Сверьте перелёт и багаж на весь маршрут. '.repeat(1+i%8)
      }))};
      const one=s=>document.querySelector(s), frame=()=>new Promise(done=>requestAnimationFrame(done));
      one('.m3in-row').click();
      await frame();
      const history=one('.m3in-history'), end=()=>history.scrollHeight-history.scrollTop-history.clientHeight;
      const first=end();
      const count=history.querySelectorAll('article').length;
      const waiting=history.querySelectorAll('.m3in-later').length;
      if(action==='search'){
        one('.m3in-find-open').click();
        const field=one('.m3in-find input');
        field.value='№4 ·';
        field.dispatchEvent(new Event('input'));
      }else if(action==='write'){
        one('.m3in-write').click();
        const field=one('.m3in-compose textarea');
        field.value='Уточняю даты';
        field.dispatchEvent(new Event('input'));
      }else if(action==='leave') sessionEvents.dispatchEvent(new Event('change'));
      await frame(); await frame(); await frame();
      const remaining=history.querySelectorAll('.m3in-later').length;
      return {first,count,waiting,remaining,canDefer:CSS.supports('content-visibility','auto')};
    },action);
    expect(observed.count).toBe(200);
    expect(Math.abs(observed.first)).toBeLessThanOrEqual(2);
    if(observed.canDefer) expect(observed.waiting).toBeGreaterThan(0);
    if(action==='leave'){
      await expect(page.locator('.m3in-history')).toHaveCount(0);
      await expect(page.locator('main')).not.toContainText('Реплика');
    }else if(action==='search'){
      await expect(page.locator('article').nth(3)).toBeInViewport();
      await page.locator('.m3in-find input').press('Escape');
    }else if(action==='write'){
      expect(observed.remaining).toBe(observed.waiting);
      await expect(page.locator('.m3in-compose textarea')).toHaveValue('Уточняю даты');
      await page.locator('.m3in-compose').getByRole('button',{name:'К диалогу',exact:true}).click();
    }
    await expect(page.locator('.m3in-later')).toHaveCount(0);
    if(action!=='leave') await expect(page.locator('article').last()).toBeInViewport();
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

// Real shell, reader and transport. Give each selection its own transcript
// revision, so A → B → A cannot pass with the original screen for A.
async function switchInbox(page,width,ideas=false,twins=false) {
  const conversations=[
    {id:7,channel:'telegram',project_key:'anytour',display_name:'Я',last_preview_text:'Май'},
    {id:8,channel:'max',project_key:'anytour',display_name:'Мария',last_preview_text:'Июнь'},
    {id:9,channel:'telegram',project_key:'anytour',display_name:'Мария',last_preview_text:'Июль'}
  ];
  if(ideas) for(const row of conversations) row.next_action='reply';
  if(twins) {
    for(const row of conversations) Object.assign(row,{display_name:'Мария',channel:'telegram'});
    conversations[0].portrait='data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=';
    conversations[1].portrait='https://invalid.example/photo';
  }
  const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations}});
  await page.setViewportSize({width,height:700});
  let revision=0;
  await page.route('**/manager/manager3-read.php',route=>{
    const {action,conversation_id:id}=route.request().postDataJSON();
    if(action!=='conversation') return route.fallback();
    calls.push([action,id]);
    const conversation=conversations.find(row=>row.id===id);
    const messages=[{id:++revision,conversation_id:id,sender_type:'customer',text:'Версия '+revision,created_at:'2025-01-01T10:00:00Z'}];
    return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,conversation,
      history:{mode:'latest',has_more:false},messages}});
  });
  const rows=page.locator('.m3in-row'), change=page.getByRole('button',{name:'Сменить диалог'});
  const bubble=page.locator('.m3in-bubble p'), heading=page.locator('.m3in-head h2');
  await rows.first().click();
  await expect(bubble).toHaveText('Версия 1');
  return {calls,errors,rows,change,bubble,heading};
}

for (const width of [320,390,430,700]) {
  base('Manager3 CORE mobile switch reads each chosen chat without an inbox round trip at '+width,async({page})=>{
    const {calls,errors,rows,change,bubble,heading}=await switchInbox(page,width);
    await expect(change).toBeVisible({timeout:1000});
    await change.click();
    await expect(rows.first()).toHaveAttribute('aria-pressed','true');
    await page.locator('.m3in-search').fill('Мария');
    await expect(rows).toHaveCount(2);
    await rows.filter({hasText:'MAX'}).click();
    await expect(bubble).toHaveText('Версия 2');
    await expect(heading).toBeFocused();
    await expect(page.locator('.m3in-head small')).toHaveText('MAX');
    await change.click();
    await page.locator('.m3in-search').fill('');
    await rows.first().click();
    await expect(bubble).toHaveText('Версия 3');
    await expect(heading).toBeFocused();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
    await page.locator('.m3in-back').click();
    await expect(rows.first()).toBeFocused();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7,'inbox']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas offers to resume only an edited Ghost answer',async({page})=>{
  const inbox={conversations:[{id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',
    next_action:'reply',last_preview_text:'Май'}]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,size:2,prepared:true,draft:'Уточните даты.'});
  const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea'), sheet=page.locator('.m3in-sheet');
  const resume=sheet.getByRole('button',{name:'Продолжить ответ',exact:true});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  await dialog.getByText('Вставить Ghost').click();
  await expect(field).toHaveValue('Уточните даты.');
  await dialog.getByText('К диалогу').click();
  await page.locator('.m3in-more').click();
  await expect(resume).toHaveCount(0);
  await sheet.locator('.m3in-close').click();
  await page.locator('.m3in-write').click();
  await field.fill('Уточните даты и город вылета.');
  await dialog.getByText('К диалогу').click();
  await page.locator('.m3in-more').click();
  await expect(sheet).not.toContainText('Уточните');
  await resume.click();
  await expect(field).toHaveValue('Уточните даты и город вылета.');
  await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
  await dialog.getByText('Сверить с Ghost').click();
  await expect(dialog.locator('.m3in-idea')).toHaveText('Уточните даты.');
  await expect(field).toHaveValue('Уточните даты и город вылета.');
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,7]);
  expect(errors).toEqual([]);
});

for(const width of [390,430,768,1440]) {
  base('Manager3 Ideas resumes the requested manual answer after switching clients at '+width,async({page})=>{
    const {calls,errors,rows,change,bubble}=await switchInbox(page,width,true,true);
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const pick=dialog.getByLabel('Поездка',{exact:true}), sheet=page.locator('.m3in-sheet');
    const note='Уточняю трансфер для родителей.';
    await page.locator('.m3in-write').click();
    await field.fill(note);
    await field.evaluate(e=>e.setSelectionRange(8,16));
    await pick.selectOption('new');
    await field.fill('Для семьи');
    await dialog.locator('.m3in-trip-toggle').click();
    await dialog.locator('[data-trip=hotel]').fill('Частный отель');
    await pick.selectOption('new');
    await dialog.getByText('К диалогу',{exact:true}).click();
    if(width<701) await change.click();
    await rows.nth(1).click();
    await expect(bubble).toHaveText('Версия 2');
    if(width<701) await change.click();
    await page.locator('.m3in-more').first().click();
    const resume=sheet.getByRole('button',{name:'Продолжить ответ · поездка 1',exact:true});
    await expect(resume).toBeVisible({timeout:1500});
    await expect(sheet.getByText(/Продолжить ответ/)).toHaveCount(1);
    await expect(sheet.getByText('Сверить подборку · поездка 2')).toBeVisible();
    await expect(sheet).not.toContainText(/родителей|семьи|Частный отель/);
    expect(await sheet.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8]);
    const stale=await resume.elementHandle();
    await resume.click();
    await stale.evaluate(e=>e.click());
    await expect(dialog).toContainText('№7');
    await expect(dialog.locator('.m3in-question')).toHaveText('Версия 3');
    await expect(pick).toHaveValue('0');
    await expect(field).toBeFocused();
    await expect(field).toHaveValue(note);
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([8,16]);
    await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
    await expect(dialog.locator('.m3in-bind')).toHaveAttribute('aria-pressed','false');
    await expect(dialog.locator('.m3in-trips')).toBeHidden();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
    expect(errors).toEqual([]);
  });
}

for(const width of [320,1080]) {
  base('Manager3 Ideas reopens the chosen trip for review with the current question at '+width,async({page})=>{
    const {calls,errors,rows,change}=await switchInbox(page,width,true,true);
    const write=page.locator('.m3in-write'), dialog=page.locator('.m3in-compose');
    const field=dialog.locator('textarea'),pick=dialog.getByLabel('Поездка',{exact:true});
    const finish=dialog.getByText('К диалогу',{exact:true});
    const toggle=dialog.locator('.m3in-trip-toggle'), check=dialog.locator('.m3in-check');
    const apply=dialog.locator('.m3in-trip-apply');
    const more=page.locator('.m3in-more'),sheet=page.locator('.m3in-sheet');
    const choose=async()=>{if(width<701) await change.click()};
    await write.click();
    await field.fill('Поездка родителей');
    await pick.selectOption('new');
    await field.fill('Пляж песчаный.');
    await field.evaluate(e=>e.setSelectionRange(5,13));
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'Север','214000');
    await dialog.getByText('Добавить второй вариант').click();
    const second=dialog.locator('fieldset').last();
    await fillTrip(second,'Юг','209000','extra');
    await second.locator('[data-trip=outFee]').fill('3000');
    await second.locator('[data-trip=inFee]').fill('3000');
    await apply.click();
    await pick.selectOption('0');
    await finish.click();
    await choose();
    await rows.nth(1).click();
    await write.click();
    await field.fill('Ответ другому человеку');
    await finish.click();
    await choose();
    await more.nth(1).click();
    await expect(sheet.getByText(/Сверить подборку/)).toHaveCount(0);
    await sheet.locator('.m3in-close').click();
    await more.first().click();
    const resume=sheet.getByRole('button',{name:'Сверить подборку · поездка 2'});
    await expect(resume).toBeVisible({timeout:1300});
    await expect(sheet).not.toContainText(/Север|Юг|песчаный|214|215/);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8]);
    const stale=await resume.elementHandle();
    await resume.click();
    await stale.evaluate(e=>e.click());
    await expect(dialog).toBeVisible();
    await expect(dialog).toContainText('№7');
    await expect(dialog.locator('.m3in-question')).toHaveText('Версия 3');
    await expect(pick).toHaveValue('1');
    await expect(dialog.locator('.m3in-trips')).toBeVisible();
    await expect(dialog.locator('[data-trip=hotel]').first()).toHaveValue('Север');
    await expect(second.locator('[data-trip=hotel]')).toHaveValue('Юг');
    await expect(dialog.locator('.m3in-trip-result')).toContainText('215 000');
    await expect(apply).toBeEnabled();
    await expect(check).toBeDisabled();
    await expect(field).toHaveValue('Пляж песчаный.');
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([5,13]);
    await apply.click();
    await check.click();
    await expect(dialog.locator('.m3in-answer')).toContainText('Пляж песчаный.');
    await expect(dialog.locator('.m3in-answer')).toContainText('215 000');
    await expect(dialog.locator('.m3in-answer')).not.toContainText(/родителей|другому/);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,430,768,1440]) {
  base('Manager3 checks a numbered offer total on return after editing baggage at '+width,async({page})=>{
    const {calls,errors,rows,change}=await switchInbox(page,width,true,true);
    const write=page.locator('.m3in-write'), dialog=page.locator('.m3in-compose');
    const field=dialog.locator('textarea'), groups=dialog.locator('fieldset'), second=groups.last();
    const check=dialog.locator('.m3in-check'), review=dialog.getByRole('checkbox');
    const finish=dialog.getByText('К диалогу',{exact:true});
    const apply=()=>dialog.locator('.m3in-trip-apply').click();
    const intro='🌴 Пляж рядом. ', amount='214 000 ₽', text=intro+'Вариант 2 — '+amount+' за всех.';
    await write.click();
    await dialog.locator('.m3in-trip-toggle').click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(groups.first(),'Сад','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(second,'Море','209000','extra');
    await second.locator('[data-trip=outFee]').fill('3000');
    await second.locator('[data-trip=inFee]').fill('2000');
    await apply();
    await field.fill(text);
    await field.evaluate(e=>e.setSelectionRange(3,7));
    await finish.click();
    if(width<701) await change.click();
    await rows.nth(1).click();
    await write.click();
    await expect(field).toHaveValue('');
    await field.fill('Для другого клиента.');
    await finish.click();
    if(width<701) await change.click();
    await page.locator('.m3in-more').first().click();
    await page.getByRole('button',{name:'Сверить подборку',exact:true}).click();
    await expect(dialog.locator('.m3in-question')).toHaveText('Версия 3');
    await expect(field).toHaveValue(text);
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([3,7]);
    await second.locator('[data-trip=inFee]').fill('3000');
    await apply();
    await expect(review).toBeDisabled({timeout:1200});
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('215 000 ₽');
    const locate=dialog.getByRole('button',{name:'Выделить сумму'});
    await locate.click();
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(amount);
    await page.keyboard.insertText('215 000 ₽');
    await review.check();
    await check.click();
    await expect(dialog.locator('.m3in-answer')).toContainText(text.replace(amount,'215 000 ₽'));
    await check.click();
    for (const stale of ['Второй вариант: 214 тыс. ₽.', 'Вариант №1 — 215 000 рублей.',
      'Вариант 2:\n214 000 ₽ за всех.', 'Вариант 2 — 214 000 ₽, багаж за доплату.']) {
      await field.fill(stale);
      await expect(locate,stale).toBeVisible();
      await expect(review).toBeDisabled();
    }
    for (const other of ['Вариант 1 — 214 000 ₽ за всех.', 'Вариант 2 — 214 000 ₽ за всех?',
      'Вариант 2 — 107 500 ₽ за человека.', 'Вариант 2 — 209 000 ₽ без багажа.',
      'Вариант 2 — аванс 15 000 ₽.', 'Вариант 2 — 2027.']) {
      await field.fill(other);
      await expect(review,other).toBeEnabled();
      await expect(locate,other).toBeHidden();
    }
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
    expect(errors).toEqual([]);
  });
}

for(const outcome of ['denied','blur','another guest']) {
  base('Manager3 Ideas cancels delayed trip review on '+outcome,async({page})=>{
    const {calls,errors,rows,bubble}=await switchInbox(page,1080,true,true);
    const editor=page.locator('.m3in-compose');
    await page.locator('.m3in-write').click();
    await editor.locator('.m3in-trip-toggle').click();
    await editor.locator('[data-trip=hotel]').fill('Сохранённый отель');
    await editor.getByText('К диалогу').click();
    await page.locator('.m3in-more').first().click();
    const resume=page.getByRole('button',{name:'Сверить подборку',exact:true});
    const stale=await resume.elementHandle();
    let release,started,finished;
    const gate=new Promise(done=>release=done);
    const requested=new Promise(done=>started=done);
    const replied=new Promise(done=>finished=done);
    await page.route('**/manager/manager3-read.php',async route=>{
      const {action,conversation_id:id}=route.request().postDataJSON();
      calls.push([action,id]);
      started();
      await gate;
      try {
        await route.fulfill({status:outcome==='denied'?403:200,headers:{'Cache-Control':'no-store'},
          json:{ok:true,viewer_id:2,conversation:{id,channel:'telegram',project_key:'anytour',display_name:'Мария'},
            history:{mode:'latest',has_more:false},messages:[{id:10,conversation_id:id,sender_type:'customer',
              text:'Поздний ответ',created_at:'2025-01-01T10:00:00Z'}]}});
      } finally {finished()}
    },{times:1});
    try {
      await resume.click();
      await requested;
      await expect(editor).toHaveCount(0);
      if(outcome==='another guest') {
        await rows.nth(1).click();
        await expect(bubble).toHaveText('Версия 2');
      } else if(outcome==='blur') await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
    } finally {release()}
    await replied;
    await stale.evaluate(e=>e.click());
    if(outcome==='denied') await expect(page.locator('.m3in-notice')).toContainText('Не удалось открыть диалоги');
    if(outcome==='another guest') await expect(bubble).toHaveText('Версия 2');
    else await expect(rows).toHaveCount(0);
    await expect(page.locator('dialog,[data-trip]')).toHaveCount(0);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,7,...(outcome==='another guest'?[8]:[])]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 CORE mobile switch preserves manual edits and rejects inactive controls',async({page})=>{
  const {calls,errors,rows,change,bubble}=await switchInbox(page,390);
  const write=page.locator('.m3in-write'), field=page.locator('.m3in-compose textarea');
  const finish=page.getByText('К диалогу',{exact:true});
  await write.click();
  const note='Мой 🌴 черновик';
  await field.fill(note);
  await field.evaluate(e=>e.setSelectionRange(4,6));
  await finish.click();
  const old=await change.elementHandle();
  await change.press('Enter');
  await expect(rows.first()).toBeFocused();
  await expect(rows.first()).toHaveClass(/m3in-has-draft/);
  const stale=await rows.last().elementHandle();
  await rows.first().press('ArrowDown');
  await rows.nth(1).press('Enter');
  await expect(bubble).toHaveText('Версия 2');
  await old.evaluate(e=>e.click());
  await stale.evaluate(e=>e.click());
  await expect(page.locator('.m3in-switcher')).toHaveCount(0);
  await write.click();
  await expect(field).toHaveValue('');
  await field.fill('Другой ответ');
  await finish.click();
  await change.click();
  await page.locator('.m3in-more').first().click();
  await page.locator('.m3in-enter').click();
  await expect(bubble).toHaveText('Версия 3');
  await write.click();
  await expect(field).toHaveValue(note);
  expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([4,6]);
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
  expect(errors).toEqual([]);
});

base('Manager3 CORE mobile switch cancels in place and yields the same list on rotation',async({page})=>{
  const {calls,errors,rows,change,bubble}=await switchInbox(page,390);
  const original=await bubble.elementHandle();
  await change.click();
  await page.keyboard.press('Escape');
  await expect(change).toBeFocused();
  await change.click();
  await rows.first().click();
  await expect(change).toBeFocused();
  expect(await original.evaluate(e=>e.isConnected)).toBe(true);
  await change.click();
  await page.locator('.m3in-channel').selectOption('telegram');
  await expect(rows).toHaveCount(2);
  const last=await rows.last().elementHandle();
  await last.focus();
  await page.setViewportSize({width:768,height:600});
  await expect(page.locator('.m3in-switcher')).toHaveCount(0);
  await expect(change).toBeHidden();
  expect(await last.evaluate(e=>e===document.activeElement)).toBe(true);
  await rows.last().click();
  await expect(bubble).toHaveText('Версия 2');
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,9]);
  expect(errors).toEqual([]);
});

for (const reason of ['blur','pagehide','denied']) {
  base('Manager3 CORE mobile switch clears the admitted list on '+reason,async({page})=>{
    const {calls,errors,rows,change}=await switchInbox(page,390);
    const old=await change.elementHandle();
    await change.click();
    await page.locator('.m3in-search').fill('Мария');
    const stale=await rows.first().elementHandle();
    if(reason==='denied') {
      await page.route('**/manager/manager3-read.php',route=>{
        const {action,conversation_id}=route.request().postDataJSON();
        calls.push([action,conversation_id]);
        return route.fulfill({status:403,headers:{'Cache-Control':'no-store'},json:{ok:false}});
      },{times:1});
      await rows.first().click();
      await expect(page.locator('.m3in-notice')).toContainText('Не удалось открыть диалоги');
    } else {
      await page.locator('.m3in-more').first().click();
      await page.evaluate(type=>window.dispatchEvent(new Event(type)),reason);
    }
    await stale.evaluate(e=>e.click());
    await old.evaluate(e=>e.click());
    await expect(page.locator('dialog,.m3in-row,.m3in-bubble,.m3in-ghost')).toHaveCount(0);
    if(reason!=='pagehide') await expect(page.locator('.m3in-search')).toHaveValue('');
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,...(reason==='denied'?[8]:[])]);
    expect(errors).toEqual([]);
  });
}

for (const [action,width] of [['dismiss',390],['delay',1160]]) {
  base('Manager3 restores an edited question with the same message ID after '+action,async({page})=>{
    const question='Спасибо! Чемодан на двоих входит в стоимость?';
    const draft='Проверю условия багажа на обоих рейсах.';
    const lead={id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',
      next_action:'reply',latest_message_id:7,priority_reason:'recent',fresh_question:true,last_preview_text:'Спасибо!'};
    const inbox={conversations:[{...lead,id:8,display_name:'Второй турист',latest_message_id:8,
      next_action:'task',priority_reason:'task_due',fresh_question:false,fresh_deadline:true,
      task_due_at:'2026-12-15T08:00:00Z',last_preview_text:'Перезвоните'},lead]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox,question,draft,size:7,prepared:true});
    await page.setViewportSize({width,height:740});
    const guest=page.locator('.m3in-entry').filter({hasText:'Гость'});
    await guest.locator('.m3in-more').click();
    await page.locator('.m3in-sheet .m3in-'+action).click();
    const reload=page.locator('.m3in-refresh');
    await reload.click();
    await expect(page.locator('.m3in-undo')).toBeVisible();
    await expect(guest).toHaveCount(0);
    const stale=await page.locator('.m3in-undo').elementHandle();
    lead.last_preview_text=question;
    await reload.click();
    await expect(page.locator('.m3in-row').first()).toContainText(question);
    await expect(guest.locator('.m3in-action')).toHaveText('Сообщение изменено');
    await guest.locator('.m3in-more').click();
    await expect(page.locator('.m3in-why')).toContainText('Сообщение изменено');
    await page.locator('.m3in-sheet .m3in-close').click();
    await expect(page.locator('.m3in-postponed')).toBeHidden();
    await stale.evaluate(node=>node.click());
    await guest.locator('.m3in-row').click();
    await expect(page.locator('.m3in-bubble').last()).toContainText(question);
    await expect(page.locator('.m3in-ghost p')).toHaveText(draft);
    await page.locator('.m3in-write').click();
    const editor=page.locator('.m3in-compose');
    await expect(editor.locator('textarea')).toHaveValue('');
    await editor.getByText('Вставить Ghost').click();
    await expect(editor.locator('textarea')).toHaveValue(draft);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox','inbox','inbox',7]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 keeps a conflicting manual tour total out of a confirmed offer but allows a checked deposit',async({page})=>{
  const {errors}=await openCoreInbox(page,null,{size:3,messageAge:180000});
  await page.setViewportSize({width:320,height:760});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), field=dialog.locator('textarea');
  const check=dialog.locator('.m3in-check'), review=dialog.getByRole('checkbox');
  await field.fill('Тур на двоих стоит 209 000 ₽. Пляж песчаный.');
  await dialog.locator('.m3in-trip-toggle').click();
  await dialog.locator('[data-trip=people]').fill('2');
  await fillTrip(dialog.locator('fieldset'),'У моря','215000');
  await dialog.locator('.m3in-trip-apply').click();
  await expect(review).toBeDisabled({timeout:1200});
  await expect(check).toBeDisabled();
  await dialog.locator('.m3in-only').click();
  const preview=dialog.locator('.m3in-answer');
  await expect(preview).toContainText('215 000');
  await expect(preview).not.toContainText('209 000');
  await check.click();
  await expect(field).toHaveValue('Тур на двоих стоит 209 000 ₽. Пляж песчаный.');
  for(const value of ['Итого — 209 тыс.','Полная цена тура: 209000 рублей','За всех 209 000 ₽']){
    await field.fill(value);
    await expect(review).toBeDisabled();
    await expect(check).toBeDisabled();
  }
  await field.fill('Доплата за всех 15 000 ₽.');
  await expect(review).toBeEnabled({timeout:1200});
  await expect(check).toBeDisabled();
  await field.fill('Итого 215 000 ₽. Аванс 15 000 ₽.');
  await expect(review).toBeEnabled();
  await expect(check).toBeDisabled();
  await review.check();
  await check.click();
  await expect(preview).toContainText('Аванс 15 000 ₽');
  await check.click();
  await field.fill('Итого 2 взрослых. Тур стоит 215 тыс. Пляж песчаный.');
  await expect(review).toHaveCount(0);
  await expect(check).toBeEnabled();
  expect(await dialog.evaluate(e=>e.scrollWidth<=e.clientWidth)).toBe(true);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas requires a fresh manual price review after an edited question',async({page})=>{
  const lead={id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',
    next_action:'reply',latest_message_id:3,priority_reason:'recent',fresh_question:true,last_preview_text:'Сколько стоит тур?'};
  const inbox={conversations:[lead]};
  const question='А если с чемоданом на двоих?';
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question,size:3,prepared:true,draft:'Уточню условия багажа.'});
  await page.setViewportSize({width:390,height:780});
  await page.route('**/manager/manager3-read.php',async route=>{
    await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,
      conversation:{id:7,display_name:'Гость',channel:'telegram',project_key:'anytour'},
      history:{mode:'latest',has_more:false},messages:[{id:3,conversation_id:7,sender_type:'customer',
        text:lead.last_preview_text,created_at:'2026-12-15T07:00:00Z'}]}});
  },{times:1});
  const row=page.locator('.m3in-row'),write=page.locator('.m3in-write');
  const editor=page.getByRole('dialog'),field=editor.locator('textarea'),preview=editor.locator('.m3in-answer');
  const check=editor.locator('.m3in-check'),review=editor.getByRole('checkbox');
  await row.click();
  await write.click();
  await field.fill('Рейс SU 1234, вылет 14.01.2027. Двое взрослых.');
  await expect(check).toBeEnabled();
  await expect(review).toHaveCount(0);
  const manual='Тур на двоих стоит 209 000 ₽. Пляж песчаный.';
  await field.fill(manual);
  await expect(check).toBeDisabled({timeout:1200});
  await review.check();
  await check.click();
  await expect(preview).toHaveText(manual);
  await check.click();
  await field.evaluate(el=>el.setSelectionRange(20,27));
  await editor.getByText('К диалогу').click();
  await page.getByRole('button',{name:/К списку/}).click();
  await page.locator('.m3in-more').click();
  await page.locator('.m3in-sheet .m3in-delay').click();
  lead.last_preview_text=question;
  await page.locator('.m3in-refresh').click();
  await expect(row).toContainText('Сообщение изменено');
  await row.click();
  await write.click();
  await expect(editor.locator('.m3in-question')).toHaveText(question);
  await expect(field).toHaveValue(manual);
  expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([20,27]);
  await expect(review).not.toBeChecked();
  await expect(check).toBeDisabled();
  await editor.locator('.m3in-compare').click();
  await expect(check).toBeDisabled();
  await expect(preview).toBeEmpty();
  for (const value of ['215 тыс.','215 т.р.','Доплата 9900','215000','215 000 рублей','215000,50 ₽','3 000 руб. за багаж']) {
    await field.fill(value);
    await expect(review).not.toBeChecked();
    await expect(check).toBeDisabled();
    await review.check();
  }
  await field.fill('С чемоданом тур стоит 215 000 ₽. Пляж песчаный.');
  await expect(check).toBeDisabled();
  await review.check();
  await check.click();
  await expect(preview).toContainText('215 000 ₽');
  await expect(preview).not.toContainText('209');
  await expect(preview).not.toContainText('Уточню');
  expect(calls.every(([name])=>['session','inbox','conversation'].includes(name))).toBe(true);
  expect(errors).toEqual([]);
});

base('Manager3 rechecks a possibly truncated idea and preserves the draft on an edited question',async({page})=>{
  await page.clock.install();
  const prefix='🏖'+'а'.repeat(239);
  const question=prefix+' А чемодан на двоих?';
  const lead={id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',
    next_action:'reply',latest_message_id:7,priority_reason:'recent',fresh_question:true,last_preview_text:prefix};
  const inbox={conversations:[lead,{...lead,id:8,display_name:'Другой',latest_message_id:8,
    last_preview_text:'🏖'+'а'.repeat(238)}]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question,size:7,prepared:true,draft:'Уточню норму багажа.'});
  const rows=page.locator('.m3in-row'),field=page.locator('.m3in-compose textarea');
  // Same source ID, old ending. The next read will supply the edited full text.
  await page.route('**/manager/manager3-read.php',async route=>{
    const {action,conversation_id}=route.request().postDataJSON();
    calls.push([action,conversation_id]);
    await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,
      conversation:{id:7,display_name:'Гость',channel:'telegram',project_key:'anytour'},
      history:{mode:'latest',has_more:false},messages:[{id:7,conversation_id:7,sender_type:'customer',
        text:prefix+' Какой пляж?',created_at:'2026-12-15T07:00:00Z'}]}});
  },{times:1});
  await rows.first().click();
  await page.locator('.m3in-write').click();
  await field.fill('Проверю для вас пляж.');
  await field.evaluate(node=>node.setSelectionRange(16,20));
  await page.locator('.m3in-compose').getByRole('button',{name:'К диалогу',exact:true}).click();
  for (const name of ['Другой','Гость']) {
    await page.locator('.m3in-entry').filter({hasText:name}).locator('.m3in-more').click();
    await page.locator('.m3in-sheet .m3in-delay').click();
  }
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(rows).toHaveCount(2);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await expect(rows).toHaveCount(0);
  await page.locator('.m3in-refresh').click();
  await expect(rows).toHaveCount(1);
  await expect(rows).toContainText('Гость');
  await expect(rows).not.toContainText('Сообщение изменено');
  await expect(page.locator('.m3in-held')).toContainText('Другой');
  await rows.click();
  await expect(page.locator('.m3in-ghost p')).toHaveText('Уточню норму багажа.');
  await page.locator('.m3in-write').click();
  await expect(page.locator('.m3in-question')).toContainText('А чемодан на двоих?');
  await expect(field).toHaveValue('Проверю для вас пляж.');
  expect(await field.evaluate(node=>node.value.slice(node.selectionStart,node.selectionEnd))).toBe('пляж');
  const editor=page.locator('.m3in-compose');
  const compare=editor.getByRole('button',{name:'Сверить с Ghost',exact:true});
  await expect(compare).toBeVisible();
  await expect(editor.locator('.m3in-idea')).toBeEmpty();
  await compare.click();
  await expect(editor.locator('.m3in-idea')).toHaveText('Уточню норму багажа.');
  await expect(editor.getByText('Вставить Ghost')).toBeHidden();
  expect(await field.evaluate(node=>node.value.slice(node.selectionStart,node.selectionEnd))).toBe('пляж');
  await page.clock.fastForward(65000);
  await expect(editor.locator('.m3in-idea')).toBeEmpty();
  await expect(editor.locator('.m3in-compare')).toBeHidden();
  await expect(field).toHaveValue('Проверю для вас пляж.');
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,'inbox',7]);
  expect(errors).toEqual([]);
});

for (const width of [320,390]) {
  base('Manager3 refreshes a due idea inside the phone switcher and keeps the open draft at '+width,async({page})=>{
    await page.clock.install();
    const lead=(id,display_name)=>({id,display_name,channel:'telegram',project_key:'anytour',
      next_action:'reply',latest_message_id:id,priority_reason:'recent',last_preview_text:'Нужен отель'});
    const inbox={conversations:[lead(7,'Гость'),lead(8,'Второй турист')]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox,size:7,messageAge:180000});
    await page.setViewportSize({width,height:720});
    const rows=page.locator('.m3in-row');
    await page.locator('.m3in-more').last().click();
    await page.locator('.m3in-sheet .m3in-delay').click();
    await rows.click();
    await page.locator('.m3in-write').click();
    const field=page.locator('.m3in-compose textarea');
    await field.fill('Уточню время вылета');
    await field.evaluate(node=>node.setSelectionRange(7,12));
    await page.locator('.m3in-compose').getByRole('button',{name:'К диалогу',exact:true}).click();
    await page.getByRole('button',{name:'Сменить диалог'}).click();
    const picker=page.locator('.m3in-switcher');
    Object.assign(inbox.conversations[1],{latest_message_id:19,last_preview_text:'Какой багаж включён?',fresh_question:true});
    await page.clock.fastForward(901000);
    const refresh=picker.getByRole('button',{name:'Обновить список',exact:true});
    await expect(refresh).toBeVisible();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7]);
    const stale=await refresh.elementHandle();
    await picker.getByRole('button',{name:'Закрыть',exact:true}).click();
    await stale.evaluate(node=>node.click());
    await page.getByRole('button',{name:'Сменить диалог'}).click();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7]);
    await refresh.click();
    await expect(picker).toHaveCount(0);
    await expect(rows.first()).toContainText('Какой багаж включён?');
    await stale.evaluate(node=>node.click());
    await rows.filter({hasText:'Гость'}).click();
    await page.locator('.m3in-write').click();
    await expect(field).toHaveValue('Уточню время вылета');
    expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([7,12]);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,'inbox',7]);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,1160]) {
  base('Manager3 postpones one question, restores it, and never hides the next turn or due task at '+width,async({page})=>{
    const row=(id,next_action)=>({id,next_action,display_name:'Диалог '+id,channel:'telegram',project_key:'anytour',
      latest_message_id:id,priority_reason:next_action==='task'?'task_due':'recent',last_preview_text:'Какая дата?'});
    const inbox={conversations:[row(7,'reply'),row(8,'task')]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox});
    await page.setViewportSize({width,height:800});
    const more=id=>page.locator('.m3in-entry').filter({hasText:'Диалог '+id}).locator('.m3in-more');
    const sheet=page.locator('.m3in-sheet');
    await more(8).click();
    await expect(sheet.locator('.m3in-decide')).toHaveCount(0);
    await sheet.locator('.m3in-close').click();
    await more(7).click();
    await sheet.locator('.m3in-delay').click();
    await expect(more(7)).toHaveCount(0);
    await expect(more(8)).toBeVisible();
    await page.locator('.m3in-undo').click();
    await more(7).click();
    await sheet.locator('.m3in-dismiss').click();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await expect(more(7)).toBeVisible();
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await expect(more(7)).toHaveCount(0);
    expect(calls.map(x=>x[0])).toEqual(['session','inbox']);
    inbox.conversations[0].latest_message_id++;
    await page.locator('.m3in-refresh').click();
    await expect(more(7)).toBeVisible();
    await expect(page.locator('.m3in-row')).not.toContainText(['Сообщение изменено']);
    await expect(page.locator('.m3in-postponed')).toBeHidden();
    expect(errors).toEqual([]);
  });
  base('Manager3 rechecks expired ideas once and keeps a colleague reply out of Ideas at '+width,async({page})=>{
    await page.clock.install();
    const row=id=>({id,display_name:'Диалог '+id,channel:'telegram',project_key:'anytour',
      next_action:'reply',latest_message_id:id,priority_reason:'recent',last_preview_text:'Старый вопрос '+id});
    const inbox={conversations:[row(7),row(8)]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox});
    await page.setViewportSize({width,height:800});
    for(const id of [7,8]){
      await page.locator('.m3in-entry').filter({hasText:'Диалог '+id}).locator('.m3in-more').click();
      await page.locator('.m3in-sheet .m3in-delay').click();
    }
    await expect(page.locator('.m3in-row')).toHaveCount(0);
    inbox.conversations=[{...row(7),latest_message_id:12,last_preview_text:'А багаж включён?'},
      {...row(8),latest_message_id:undefined,next_action:'review',last_preview_text:'Ответ коллеги'}];
    await page.clock.fastForward(901000);
    const rows=page.locator('.m3in-row');
    await expect(rows).toHaveCount(1);
    await expect(rows).toContainText('А багаж включён?');
    await expect(page.locator('.m3in-postponed')).toBeHidden();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await expect(rows.last()).toContainText('Ответ коллеги');
    await page.clock.fastForward(901000);
    expect(calls.map(x=>x[0])).toEqual(['session','inbox','inbox']);
    expect(errors).toEqual([]);
  });

  base('Manager3 never switches away from a draft to wake an idea at '+width,async({page})=>{
    await page.clock.install();
    const row=id=>({id,display_name:id===7?'Гость':'Другой диалог',channel:'telegram',project_key:'anytour',
      next_action:'reply',latest_message_id:id,priority_reason:'recent',last_preview_text:'Нужен отель'});
    const inbox={conversations:[row(7),row(8)]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox,size:7,messageAge:180000});
    await page.setViewportSize({width,height:800});
    await page.locator('.m3in-entry').filter({hasText:'Другой диалог'}).locator('.m3in-more').click();
    await page.locator('.m3in-sheet .m3in-delay').click();
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const field=page.locator('.m3in-compose textarea');
    await field.fill('Уточню даты');
    await field.evaluate(node=>node.setSelectionRange(3,3));
    Object.assign(inbox.conversations[1],{next_action:'task',priority_reason:'task_due',fresh_deadline:true,
      task_due_at:'2026-12-15T06:00:00Z'});
    await page.clock.fastForward(901000);
    await expect(field).toHaveValue('Уточню даты');
    expect(await field.evaluate(node=>node.selectionStart)).toBe(3);
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7]);
    await page.locator('.m3in-compose').getByRole('button',{name:'К диалогу',exact:true}).click();
    if (width===390) await page.locator('.m3in-back').click();
    else await page.locator('.m3in-postponed').getByRole('button',{name:'Обновить список'}).click();
    // The installed CORE supplies a due time without a task title.
    const first=page.locator('.m3in-row').first();
    await expect(first).toContainText('Другой диалог');
    await expect(first.locator('.m3in-action')).toHaveText(/^Срок · 15 дек.*09:00$/);
    await expect(first.locator('.m3in-preview')).toHaveText('Нужен отель');
    await expect(page.locator('.m3in-postponed')).toBeHidden();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,'inbox']);
    expect(errors).toEqual([]);
  });

  base('Manager3 Ideas shares one admitted list with Dialogues and loads only the chosen reply at '+width,async({page})=>{
    const lead=(id,name,next_action,last_preview_text)=>({id,display_name:name,next_action,last_preview_text,
      project_key:'anytour',channel:'telegram',priority_reason:next_action==='task'?'task_due':'recent'});
    const question='Можно мне перезвонить?';
    const inbox={conversations:[lead(9,'Лена','task','Уточнить время'),lead(10,'Аня','assign','Новый запрос'),
      lead(7,'Гость','reply',question),lead(11,'Даша','review',question)]};
    const draft='Конечно! Когда вам будет удобно поговорить?';
    const {calls,errors}=await openCoreInbox(page,null,{inbox,question,draft});
    await page.setViewportSize({width,height:800});
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
    await expect(ideas).toHaveAttribute('aria-current','page',{timeout:1400});
    const rows=page.locator('.m3in-row');
    await expect(rows.locator('.m3in-action')).toHaveText(['Срок наступил','Просьба о звонке','Без менеджера']);
    await expect(rows.nth(1)).toContainText(question);
    await expect(rows.locator('.m3in-sample')).toHaveCount(0);
    await dialogues.click();
    await expect(rows.locator('strong')).toHaveText(['Лена','Аня','Гость','Даша']);
    await expect(rows.locator('.m3in-action,.m3in-sample')).toHaveCount(0);
    await expect(page.locator('.m3in-first')).toHaveCount(0);
    await ideas.click();
    await expect(rows.locator('strong')).toHaveText(['Лена','Гость','Аня']);
    expect(calls.map(x=>x[0])).toEqual(['session','inbox']);
    await page.locator('.m3in-search').fill('Гость');
    await expect(rows).toHaveCount(1);
    if(width>700) await page.locator('.m3in-primary').click();
    else await rows.click();
    await expect(page.locator('.m3in-ghost')).toContainText(draft);
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea');
    await expect(field).toHaveValue('');
    await dialog.getByText('Вставить Ghost').click();
    await expect(field).toHaveValue(draft);
    expect(calls.filter(x=>x[0]==='conversation').map(x=>x[1])).toEqual([7,7]);
    expect(errors).toEqual([]);
  });
}

for(const allChannels of [true,false]) {
  const action=allChannels?'Показать во всех каналах':'Показать совпадения в «Диалогах»';
  base('Manager3 broadens Ideas search only on request — '+action,async({page})=>{
    const row=(id,channel,display_name,next_action,last_preview_text)=>
      ({id,channel,display_name,next_action,last_preview_text,project_key:'anytour'});
    const inbox={has_more:true,conversations:[
      row(7,'telegram','Ирина','reply','Какой нужен паспорт?'),
      row(8,'max','Мария','reply','Подскажите, есть ли туры на Мальдивы?'),
      row(9,'telegram','Лена','review','Вылетаем в Казань утром.')
    ]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox});
    await page.setViewportSize({width:allChannels?390:1080,height:740});
    const channel=page.locator('.m3in-channel'),search=page.locator('.m3in-search');
    const rows=page.locator('.m3in-row'),query=allChannels?'Мальдивы':'Казань';
    await channel.selectOption('telegram');
    await search.fill(query);
    await expect(rows).toHaveCount(0);
    await expect(channel).toHaveValue('telegram');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    await expect(ideas).toHaveAttribute('aria-current','page');
    const show=page.getByRole('button',{name:action,exact:true});
    await expect(show).toBeVisible();
    await show.click();
    await expect(search).toHaveValue(query);
    await expect(channel).toHaveValue(allChannels?'':'telegram');
    await expect(allChannels?ideas:page.getByRole('button',{name:'Диалоги',exact:true})).toHaveAttribute('aria-current','page');
    await expect(rows.locator('strong')).toHaveText([allChannels?'Мария':'Лена']);
    await expect(rows).toBeFocused();
    expect(calls.map(([action])=>action)).toEqual(['session','inbox']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 distinguishes new namesakes outside the active search in quick view',async({page})=>{
  const conversations=['telegram','telegram','max'].map((channel,i)=>({
    id:7+i,channel,project_key:'anytour',display_name:i?'Гость':'Ирина',last_preview_text:['Май','Июнь','Июль'][i]
  }));
  const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations},messageAge:180000});
  const search=page.locator('.m3in-search'),rows=page.locator('.m3in-row');
  await search.fill('Ирина');
  await rows.click();
  // The newer conversation header now says «Гость», matching a hidden Telegram contact.
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость');
  await expect(page.locator('.m3in-head small')).toHaveText('Telegram · №7');
  await search.fill('');
  await expect(rows.locator('.m3in-person small')).toHaveText(['Telegram · №7','Telegram · №8','MAX']);
  await page.getByRole('button',{name:'Быстрый просмотр — Гость · Telegram · №8',exact:true}).click();
  const preview=page.getByRole('dialog');
  await expect(preview).toContainText('Telegram · №8');
  await expect(preview).toContainText('Июнь');
  await page.keyboard.press('Escape');
  await expect(rows.first()).toHaveAttribute('aria-pressed','true');
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas suggests a call but never supplies a reply when Ghost is absent',async({page})=>{
  const question='Можно мне перезвонить?';
  const conversation={id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',next_action:'reply',
    last_preview_text:question};
  const inbox={conversations:[conversation]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question,messageAge:180000});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  const field=page.locator('.m3in-compose textarea');
  await expect(field).toHaveValue('');
  await expect(page.getByRole('button',{name:'Вставить фразу'})).toHaveCount(0);
  await expect(page.locator('.m3in-compose')).not.toContainText('Когда вам удобно поговорить?');
  await expect(page.getByRole('button',{name:'Вставить Ghost'})).toHaveCount(0);
  await field.fill('Добрый день! Когда вам удобно поговорить?');
  await page.locator('.m3in-check').click();
  await expect(page.locator('.m3in-answer')).toHaveText('Добрый день! Когда вам удобно поговорить?');
  expect(calls.map(x=>x[0])).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);
});

for(const width of [320,390,430,768,1440]){
  base('Manager3 ranked queue preserves server order and both clocks across tabs at '+width,async({page})=>{
    const row=(id,queue_reason,next_action='reply',priority_reason='recent')=>({
      id,display_name:'Диалог '+id,channel:'telegram',project_key:'anytour',queue_reason,next_action,priority_reason,
      latest_message_id:next_action==='reply'?id:undefined,last_preview_text:'Спасибо!'
    });
    const task_due_at='2026-12-24T22:10:00Z',waiting_since='2026-12-24T21:15:00Z';
    const inbox={conversations:[
      {...row(7,'support','reply','task_due'),task_due_at,waiting_since},
      row(8,'booking'),{...row(9,'promise','task','task_due'),task_due_at},
      {...row(10,'waiting'),waiting_since},row(11,'unassigned','assign','unassigned'),
      {...row(12,'reply'),fresh_question:true},{...row(13,'task','task','task_due'),task_due_at},
      {...row(14,'courtesy'),last_preview_text:'Всего доброго'},
      {...row(15,'attachment','review'),last_preview_text:'Голосовое сообщение'},row(16,'review','review')
    ]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox});
    await page.setViewportSize({width,height:740});
    const rows=page.locator('.m3in-row');
    const check=async count=>{
      await expect(rows.locator('strong')).toHaveText(inbox.conversations.slice(0,count).map(r=>r.display_name));
      await expect(rows.locator('.m3in-action')).toHaveText(['Срочная помощь','Бронь или оплата',
        'Срок обещания','Ждёт ответа','Без менеджера','Нужен ответ','Срок задачи','Короткий ответ',
        'Проверить вложение','Последняя активность'].slice(0,count));
      await expect(rows.first().locator('.m3in-wait')).toHaveText(/Ждёт с 25 дек.*00:15 МСК/);
      await expect(rows.first().locator('.m3in-due')).toHaveText(/Срок.*25 дек.*01:10 МСК/);
      await expect(rows.nth(1).locator('.m3in-wait,.m3in-due')).toHaveCount(0);
      expect(await rows.evaluateAll(items=>items.every(item=>item.scrollWidth<=item.clientWidth+1))).toBe(true);
    };
    await check(9);
    await expect(page.locator('.m3in-first')).toContainText('Срочная помощь');
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await check(10);
    await page.locator('.m3in-more').first().click();
    await expect(page.locator('.m3in-sheet')).toContainText('01:10 МСК');
    await page.locator('.m3in-sheet .m3in-close').click();
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await page.locator('.m3in-search').fill('Голосовое');
    await expect(rows).toHaveCount(1);
    await expect(page.locator('.m3in-first')).toContainText('Проверить вложение');
    await expect(page.locator('.m3in-first .m3in-decide')).toHaveCount(0);
    await page.locator('.m3in-search').fill('Спасибо');
    await expect(rows.locator('strong')).toHaveText(inbox.conversations.slice(0,7).map(r=>r.display_name));
    expect(calls.map(x=>x[0])).toEqual(['session','inbox']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 ranked queue restores the same deferred turn when its priority changes',async({page})=>{
  const row=(id,queue_reason)=>({id,display_name:'Диалог '+id,channel:'telegram',project_key:'anytour',queue_reason,
    next_action:'reply',priority_reason:'recent',latest_message_id:id,last_preview_text:'Хочу узнать цену'});
  const inbox={conversations:[row(7,'reply'),row(8,'courtesy')]};
  const {errors}=await openCoreInbox(page,null,{inbox});
  await page.locator('.m3in-first .m3in-delay').click();
  await page.locator('.m3in-first .m3in-dismiss').click();
  await expect(page.locator('.m3in-row')).toHaveCount(0);
  inbox.conversations=[row(7,'waiting'),row(8,'support'),row(9,'booking'),row(10,'promise'),
    {...row(11,'reply'),priority_reason:'unassigned'},{...row(12,'reply'),task_due_at:'2026-12-24T22:10:00Z'}];
  await page.locator('.m3in-refresh').click();
  await expect(page.locator('.m3in-row')).toHaveCount(6);
  await expect(page.locator('.m3in-postponed')).toBeHidden();
  await expect(page.locator('.m3in-first .m3in-decide')).toHaveCount(0);
  for(const item of await page.locator('.m3in-more').all()){
    await item.click();
    await expect(page.locator('.m3in-sheet .m3in-decide')).toHaveCount(0);
    await page.locator('.m3in-sheet .m3in-close').click();
  }
  expect(errors).toEqual([]);
});

base('Manager3 Ideas keeps commitments and distinguishes a courtesy from a follow-up question',async({page})=>{
  const lead=(id,display_name,last_preview_text)=>({id,display_name,last_preview_text,project_key:'anytour',
    channel:'max',next_action:'reply',priority_reason:'recent',fresh_question:true,latest_message_id:id});
  const inbox={conversations:[
    lead(7,'Завершение','И вам!'),
    {...lead(8,'Срок','Спасибо!'),next_action:'task',priority_reason:'task_due',
      task_due_at:'2026-12-14T06:00:00Z',fresh_deadline:true},
    lead(9,'Вопрос','Спасибо! А багаж включён?'),
    {...lead(10,'Без менеджера','Спасибо!'),priority_reason:'unassigned'}
  ]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox});
  await page.setViewportSize({width:390,height:740});
  const rows=page.locator('.m3in-row');
  await expect(rows.locator('strong')).toHaveText(['Вопрос','Без менеджера','Срок','Завершение']);
  await expect(rows.last().locator('.m3in-action')).toHaveText('Короткий ответ');
  await page.locator('.m3in-more').nth(2).click();
  await expect(page.locator('.m3in-sheet .m3in-why')).toContainText('Вернуться к задаче');
  await expect(page.locator('.m3in-sheet .m3in-decide')).toHaveCount(0);
  await page.locator('.m3in-sheet .m3in-close').click();
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(rows.locator('strong')).toHaveText(['Завершение','Срок','Вопрос','Без менеджера']);
  expect(calls.map(x=>x[0])).toEqual(['session','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas drops the sample on changed question and never predicts from an outgoing turn',async({page})=>{
  const question='Не перезвоните, пожалуйста, напишите.';
  const inbox={conversations:[{id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',
    next_action:'reply',last_preview_text:'Можно мне перезвонить?'}]};
  await openCoreInbox(page,null,{inbox,question,messageAge:180000});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  await expect(page.locator('.m3in-compose textarea')).toHaveValue('');
  await expect(page.getByRole('button',{name:'Вставить фразу'})).toHaveCount(0);
  await expect(page.locator('.m3in-compose')).not.toContainText('Когда вам удобно поговорить?');
});

function replyIdea(text,overrides={}) {
  return {id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',priority_reason:'recent',
    next_action:'reply',fresh_question:true,latest_message_id:7,last_preview_text:text,...overrides};
}

for (const width of [320,390,430,768,1440]) {
  base('Manager3 direct reply opens the right question before explicit Ghost insertion at '+width,async({page})=>{
    const question='Хотим забронировать второй вариант. Багаж включён в цену?',draft='Проверю условия.';
    const inbox={conversations:[replyIdea(question,{recorded_at:'2026-12-24T11:24:00Z'})]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox,question,draft,size:7,prepared:true});
    await page.setViewportSize({width,height:740});
    await expect(page.locator('.m3in-action')).toHaveText('Бронирование');
    const shortcut=page.locator('.m3in-reply');
    await expect(shortcut).toHaveAccessibleName('Ответить — Гость · Telegram');
    const box=await shortcut.boundingBox(),more=await page.locator('.m3in-more').boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(44);
    expect(box.y).toBeGreaterThanOrEqual(more.y+more.height-1);
    expect(box.x+box.width).toBeLessThanOrEqual(width);
    const button=width>700?page.locator('.m3in-primary'):shortcut;
    await button.focus();
    await page.keyboard.down('Enter');
    const editor=page.locator('.m3in-compose');
    await expect(editor.locator('.m3in-question')).toHaveText(question);
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await expect(editor.locator('textarea')).toHaveValue('');
    await editor.getByText('Вставить Ghost',{exact:true}).click();
    await expect(editor.locator('textarea')).toHaveValue(draft);
    await page.keyboard.insertText(' Сейчас.');
    await page.keyboard.press('Tab');
    const check=editor.locator('.m3in-check');
    await expect(check).toBeFocused();
    expect(await check.evaluate(e=>getComputedStyle(e).outlineColor!==getComputedStyle(e).backgroundColor)).toBe(true);
    await page.keyboard.press('Escape');
    await expect(page.locator('.m3in-write')).toBeFocused();
    if(width<=700) await page.locator('.m3in-back').click();
    await shortcut.click();
    await expect(editor.locator('textarea')).toHaveValue(draft+' Сейчас.');
    expect(calls.filter(([action])=>action==='conversation')).toEqual([['conversation',7],['conversation',7]]);
    expect(errors).toEqual([]);
  });
}

for(const change of ['new message','edit in place','filter']) {
  base('Manager3 direct reply cancels on '+change,async({page})=>{
    const text='Сколько багажа можно взять?',row=replyIdea(text);
    const inbox={conversations:[row]};
    const {errors}=await openCoreInbox(page,null,{inbox,size:change==='new message'?8:7,
      question:change==='edit in place'?'Только ручная кладь?':text,messageAge:180000});
    const first=page.locator('.m3in-primary');
    await expect(first).toHaveText('Перейти к ответу');
    let resume;
    if(change==='filter') {
      const wait=new Promise(resolve=>{resume=resolve});
      await page.route('**/manager/manager3-read.php',async route=>{await wait;await route.fallback()});
    }
    await first.click();
    if(resume) {
      await page.locator('.m3in-search').fill('другой');
      resume();
    }
    await expect(page.locator('.m3in-history')).toBeVisible();
    await expect(page.locator('.m3in-compose')).toHaveCount(0);
    if(resume) await expect(page.locator('.m3in-search')).toBeFocused();
    else await expect(page.locator('.m3in-footer [role=status]')).toHaveText('Диалог изменился');
    expect(errors).toEqual([]);
  });
}

base('Manager3 direct reply stops after a colleague answers',async({page})=>{
  const row=replyIdea('Какой рейс?');
  const {errors}=await openCoreInbox(page,null,{inbox:{conversations:[row]}});
  await page.route('**/manager/manager3-read.php',route=>route.fulfill({
    headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,conversation:row,
      history:{mode:'latest',has_more:false},messages:[
        {id:7,conversation_id:7,sender_type:'customer',text:row.last_preview_text},
        {id:8,conversation_id:7,sender_type:'manager',text:'Отправил расписание.'}
      ]}
  }));
  await page.locator('.m3in-primary').click();
  await expect(page.locator('.m3in-history')).toContainText('Отправил расписание.');
  await expect(page.locator('.m3in-footer [role=status]')).toHaveText('Диалог изменился');
  await expect(page.locator('.m3in-compose')).toHaveCount(0);
  expect(errors).toEqual([]);
});

base('Manager3 direct reply keeps the second trip and selection separate for namesakes across channels',async({page})=>{
  const max=replyIdea('Рейс в Турцию?',{id:8,channel:'max',latest_message_id:8});
  const telegram=replyIdea('Тур 19 ещё доступен?');
  const inbox={conversations:[max,telegram]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question:telegram.last_preview_text,size:7,messageAge:180000});
  await page.setViewportSize({width:390,height:740});
  let maxReads=0;
  await page.route('**/manager/manager3-read.php',route=>{
    if(route.request().postDataJSON().conversation_id!==8) return route.fallback();
    maxReads++;
    return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,conversation:max,
      history:{mode:'latest',has_more:false},messages:[
        {id:8,conversation_id:8,sender_type:'customer',text:max.last_preview_text}
      ],current_source_id:8,ghost_audit:{state:'ready',viewer_id:2,conversation_id:8,latest_message_id:8,
        last_tourist_message_id:8,draft:'Рейс из Казани',expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}}});
  });
  const maxReply=page.getByRole('button',{name:'Ответить — Гость · MAX'});
  const field=page.locator('.m3in-compose textarea'),pick=page.locator('.m3in-journey select');
  await maxReply.click();
  await expect(page.locator('.m3in-compose .m3in-idea')).toHaveText('Рейс из Казани');
  await pick.selectOption('new');
  await field.fill('Проверю билет');
  await field.evaluate(node=>node.setSelectionRange(2,5));
  await page.keyboard.press('Escape');
  await page.locator('.m3in-back').click();
  const search=page.locator('.m3in-search');
  await page.locator('.m3in-channel').selectOption('max');
  await search.fill('Тур 19');
  await page.getByRole('button',{name:'Показать во всех каналах'}).click();
  await expect(search).toHaveValue('Тур 19');
  await expect(page.locator('.m3in-row')).toBeFocused();
  expect(calls.filter(([action])=>action==='conversation')).toEqual([]);
  await page.getByRole('button',{name:'Ответить — Гость · Telegram'}).click();
  await expect(field).toHaveValue('');
  await expect(pick).toHaveValue('0');
  await expect(page.locator('.m3in-compose')).not.toContainText('Рейс из Казани');
  await page.keyboard.press('Escape');
  await page.locator('.m3in-back').click();
  await search.fill('');
  await maxReply.click();
  await expect(pick).toHaveValue('1');
  await expect(field).toHaveValue('Проверю билет');
  expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([2,5]);
  expect(maxReads).toBe(2);
  expect(calls.filter(([action])=>action==='conversation')).toEqual([['conversation',7]]);
  expect(errors).toEqual([]);
});

base('Manager3 direct reply keeps history, tasks, refusals and clipped turns distinct',async({page})=>{
  const inbox={conversations:[replyIdea('Хочу забронировать. Нет, передумала, спасибо.'),
    replyIdea('Спасибо!',{id:8}),replyIdea('Хочу забронировать',{id:9,next_action:'task',latest_message_id:undefined,priority_reason:'task_due'}),
    replyIdea('Вылет '.repeat(40),{id:10}),replyIdea('Багаж входит в цену?',{id:11})]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,messageAge:180000});
  const entries=page.locator('.m3in-entry');
  await expect(entries).toHaveCount(5);
  await expect(entries.filter({hasText:'передумала'}).locator('.m3in-action')).not.toHaveText('Бронирование');
  await expect(entries.filter({hasText:'Багаж'}).locator('.m3in-action')).toHaveText('Багаж');
  await expect(entries.locator('.m3in-reply')).toHaveCount(2);
  await entries.first().locator('.m3in-row').click();
  await expect(page.locator('.m3in-history')).toBeVisible();
  await expect(page.locator('.m3in-compose')).toHaveCount(0);
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7]);
  expect(errors).toEqual([]);
});

base('Manager3 direct reply browses only visible ideas and returns to the same contact',async({page})=>{
  const question='Какая цена на троих?';
  const inbox={conversations:[replyIdea('Подберите отель',{id:8,display_name:'Ольга'}),
    replyIdea(question),replyIdea('Проверьте багаж',{id:9,display_name:'Иван'})]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question,size:7,prepared:true});
  const prev=page.getByRole('button',{name:'Предыдущая идея'});
  const next=page.getByRole('button',{name:'Следующая идея'});
  const card=page.locator('.m3in-first');
  await expect(prev).toBeDisabled();
  await next.click();
  await expect(next).toBeFocused();
  await expect(card).toContainText('2 из 3');
  await next.press('Enter');
  await expect(next).toBeDisabled();
  await expect(card).toContainText('Иван');
  await prev.click();
  await expect(card).toContainText(question);
  await expect(page.locator('.m3in-featured')).toContainText(question);
  expect(calls.map(([action])=>action)).toEqual(['session','inbox']);
  await card.locator('.m3in-history-link').click();
  await expect(page.locator('.m3in-history')).toBeVisible();
  let release;
  const gate=new Promise(resolve=>{release=resolve});
  await page.route('**/manager/manager3-read.php',async route=>{await gate;await route.fallback()});
  await page.locator('.m3in-back').click();
  await expect(page.locator('.m3in-reply').first()).toBeDisabled();
  release();
  await expect(card).toContainText(question);
  await expect(page.locator('.m3in-featured')).toBeFocused();
  await card.locator('.m3in-delay').click();
  await expect(card).toContainText('Иван');
  await page.locator('.m3in-undo').click();
  await expect(card).toContainText(question);
  await page.locator('.m3in-search').fill('багаж');
  await expect(card).toContainText('Иван');
  await expect(next).toHaveCount(0);
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,'inbox']);
  expect(errors).toEqual([]);
});

base.describe('Manager3 account deferral',()=>{
  base.use({timezoneId:'America/Los_Angeles'});
  const now=Date.parse('2026-12-24T10:00:00Z')/1000;
  const headers={'Cache-Control':'no-store'};
  const snapshot=(revision,until=0,at=now)=>({defer_version:revision.repeat(64),defer_until:until,defer_now:at});
  async function setup(page,reply,smart=false) {
    // The device is two hours fast. A returned deadline is server time.
    await page.clock.install({time:new Date((now+7200)*1000)});
    const row=replyIdea('Сколько стоит багаж на троих?',snapshot('1'));
    const inbox={conversations:[row]};
    if (smart) row.idea={action:'check_booking',reason:'booking',ghost:false};
    const {calls,errors}=await openCoreInbox(page,null,smart?{smartIdeas:inbox}:{inbox});
    const writes=[],held=page.locator('.m3in-postponed'),idea=page.locator('.m3in-row');
    let csrf='a'.repeat(48),binding='b'.repeat(64),generation=0;
    await page.route('**/manager/manager3-deferral.php',async route=>{
      const request=route.request(),input=request.postDataJSON();
      const h=await request.allHeaders();
      expect(request.url()).toBe('https://manager.invalid/manager/manager3-deferral.php');
      expect(request.method()).toBe('POST');
      expect(h.origin).toBe('https://manager.invalid');
      expect(h['content-type']).toBe('application/json');
      expect(h['x-manager3-deferral']).toBe('1');
      expect(h['x-manager3-binding']).toBe(binding);
      expect(input).toEqual({action:row.defer_until?'restore':'defer',csrf,conversation_id:7,version:row.defer_version});
      writes.push(input.action);
      const {status=200,json}=await reply(row,input.action);
      await route.fulfill({status,headers,json:json??{ok:false}});
    });
    async function login(actorId=2) {
      csrf=String(++generation).repeat(48);
      binding=String(generation).repeat(64);
      inbox.viewer_id=actorId;
      inbox.conversations=actorId===2?[row]:[{...row,...snapshot('9')}];
      await page.route('**/manager/manager3-read.php',async route=>{
        expect(route.request().postDataJSON()).toEqual({action:'session'});
        await route.fulfill({headers,json:{ok:true,actorId,csrf,binding}});
      },{times:1});
      await page.reload();
    }
    async function restore() {
      await expect(held).toBeVisible();
      if (!await held.evaluate(el=>el.open)) await held.locator('summary').click();
      await held.locator('.m3in-undo').click();
    }
    return {row,idea,writes,calls,errors,held,login,restore,delay:page.locator('.m3in-first .m3in-delay')};
  }
  function saved(row,state) {
    Object.assign(row,state);
    return {json:{ok:true,viewer_id:2,...state}};
  }
  for (const [width,mode] of [[390,'conflict'],[430,'lost acknowledgement'],[768,'denied read'],[1440,'queued refresh']]) {
    base('keeps other ranked Ideas while reconciling '+mode+' at '+width,async({page})=>{
      await page.clock.install({time:new Date(now*1000)});
      const first=replyIdea('Можно забронировать?',{...snapshot('1'),idea:{action:'check_booking',reason:'booking',ghost:false}});
      const other={...first,id:8,latest_message_id:8,display_name:'Светлана',...snapshot('2')};
      const smartIdeas={ideas_page:1,ideas_pages:1,ideas_total:2,deferred_total:0,backlog_total:0,conversations:[first,other]};
      const {errors}=await openCoreInbox(page,null,{smartIdeas});
      await page.setViewportSize({width,height:844});
      const rows=page.locator('.m3in-row'),notice=page.locator('.m3in-notice'),counts=page.locator('.m3in-page-info');
      const confirmed=mode==='queued refresh', denied=mode==='denied read';
      let save,respond,writes=0,reads=0;
      const writing=new Promise(done=>{save=done}),polling=new Promise(done=>{respond=done});
      await page.route('**/manager/manager3-deferral.php',async route=>{
        writes++;
        await writing;
        const held=snapshot('3',now+900);
        if (confirmed || mode==='lost acknowledgement') {
          Object.assign(first,held);
          Object.assign(smartIdeas,{ideas_total:1,deferred_total:1,conversations:[other,first]});
        }
        await route.fulfill({headers,status:confirmed?200:mode==='lost acknowledgement'?503:409,
          json:confirmed?{ok:true,viewer_id:2,...held}:{ok:false}});
      });
      if (!confirmed) await page.locator('.m3in-more').first().click();
      try {
        await page.locator((confirmed?'.m3in-first':'.m3in-sheet')+' .m3in-delay').click();
        await expect.poll(()=>writes).toBe(1);
        await page.route('**/manager/manager3-read.php',async route=>{
          expect(route.request().postDataJSON().action).toBe('ideas');
          reads++;
          await polling;
          await route.fulfill({headers,status:denied?403:503,json:{ok:false,error:'unavailable'}});
        },{times:1});
        if (confirmed) await page.locator('.m3in-refresh').click();
        save();
        await expect.poll(()=>reads).toBe(1);
        await expect(rows.last()).toContainText('Светлана');
        await expect(counts).toContainText(confirmed?'Идей 1 · Отложено 1':'Идей 2 · Отложено 0');
        await bounded(page);
      } finally {save();respond()}
      if (denied) {
        await expect(page.locator('#m3-inbox')).toContainText('Просмотр закрыт');
        await expect(rows).toHaveCount(0);
      } else {
        await expect(notice).toContainText('Повторяем');
        await expect(rows.last()).toContainText('Светлана');
        await page.clock.fastForward(5100);
        await expect(notice).toBeEmpty();
        await expect(rows).toHaveCount(smartIdeas.ideas_total);
        await expect(counts).toContainText('Отложено '+smartIdeas.deferred_total);
        if (smartIdeas.deferred_total) await expect(page.locator('.m3in-postponed')).toContainText('До 13:15 МСК');
      }
      expect(writes).toBe(1);
      expect(errors).toEqual([]);
    });
  }
  base('keeps older Ideas polls from replacing a newly saved decision',async({page})=>{
    let started,finishPoll,finishWrite;
    const polling=new Promise(resolve=>{started=resolve});
    const oldPage=new Promise(resolve=>{finishPoll=resolve});
    const saving=new Promise(resolve=>{finishWrite=resolve});
    const {row,delay,held,idea,restore,writes,calls,errors}=await setup(page,async(row,action)=>{
      await saving;
      return saved(row,action==='defer'?snapshot('2',now+900):snapshot('3'));
    },true);
    await page.route('**/manager/manager3-read.php',async route=>{
      expect(route.request().postDataJSON().action).toBe('ideas');
      const stale={...row};
      started();
      await oldPage;
      await route.fulfill({headers,json:{ok:true,viewer_id:2,conversations:[stale]}});
    },{times:1});
    try {
      await page.clock.fastForward(5100);
      await polling;
      await delay.click();
      await expect.poll(()=>writes).toEqual(['defer']);
      await page.clock.fastForward(5100);
      await expect(idea).toBeVisible();
      expect(calls.map(x=>x[0])).toEqual(['session','ideas']);
      finishWrite();
      await expect(held).toContainText('До 13:15 МСК');
    } finally {finishPoll();finishWrite()}
    row.defer_now=now+5;
    await page.clock.fastForward(5100);
    await expect.poll(()=>calls.filter(x=>x[0]==='ideas').length).toBeGreaterThan(1);
    await expect(idea).toHaveCount(0);
    await restore();
    await expect(idea).toBeVisible();
    await expect(held).toBeHidden();
    expect(writes).toEqual(['defer','restore']);
    expect(errors).toEqual([]);
  });
  base('shows the next return in a collapsed mobile list and orders saved ideas by deadline',async({page})=>{
    const a=replyIdea('Первый вопрос',{display_name:'Ольга',...snapshot('1')});
    const b=replyIdea('Второй вопрос',{display_name:'Иван',id:8,latest_message_id:8,...snapshot('2')});
    const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations:[a,b]}});
    Object.assign(a,snapshot('3',now+900));
    Object.assign(b,snapshot('4',now+240));
    await page.setViewportSize({width:320,height:568});
    await page.reload();
    const held=page.locator('.m3in-postponed');
    await expect(held.locator('.m3in-soon')).toBeVisible();
    await expect(held.locator('summary')).toContainText('До 13:04 МСК');
    await expect(page.locator('.m3in-row')).toHaveCount(0);
    await held.locator('summary').click();
    await expect(held.locator('.m3in-soon')).toBeHidden();
    await expect(held.locator('.m3in-person strong')).toHaveText(['Иван','Ольга']);
    await expect(held.locator('.m3in-person small')).toHaveText(['До 13:04 МСК · Telegram','До 13:15 МСК · Telegram']);
    expect(await held.evaluate(element=>element.scrollWidth<=element.clientWidth)).toBe(true);
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','session','inbox']);
    expect(errors).toEqual([]);
  });
  base('waits for confirmation and serializes a requested refresh behind the single write',async({page})=>{
    let release;
    const gate=new Promise(resolve=>{release=resolve});
    const {writes,calls,held,idea,errors,delay}=await setup(page,async row=>{
      await gate;
      return saved(row,snapshot('2',now+900));
    });
    try {
      await delay.click();
      await expect.poll(()=>writes).toEqual(['defer']);
      await expect(delay).toBeDisabled();
      await expect(delay).toHaveText('Сохраняем…');
      await expect(idea).toBeVisible();
      await expect(held).toBeHidden();
      await page.locator('.m3in-refresh').click();
      expect(calls.map(([action])=>action)).toEqual(['session','inbox']);
    } finally {release()}
    await expect(held).toContainText('До 13:15 МСК');
    await expect(idea).toHaveCount(0);
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','inbox']);
    expect(writes).toEqual(['defer']);
    expect(errors).toEqual([]);
  });
  base('survives blur and a new binding only for its owner until explicitly restored',async({page})=>{
    const {row,idea,writes,calls,errors,held,login,restore,delay}=await setup(page,(row,action)=>
      saved(row,action==='defer'?snapshot('2',now+900):snapshot('3',0,now+600)));
    await delay.click();
    await expect.poll(()=>writes).toEqual(['defer']);
    await expect(held).toContainText('До 13:15 МСК');
    await expect(idea).toHaveCount(0);
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    await suspendCore(page,false);
    await expect(held).toBeEmpty();
    row.defer_now=now+300;
    await page.evaluate(()=>{document.hasFocus=()=>true;window.dispatchEvent(new Event('focus'))});
    await expect(held).toContainText('До 13:15 МСК');
    await login(3);
    await expect(idea).toBeVisible();
    await expect(held).toBeHidden();
    await page.locator('.m3in-first .m3in-dismiss').click();
    await expect(held).toContainText('Убрано');
    row.defer_now=now+600;
    await login();
    await expect(held).toContainText('До 13:15 МСК');
    await restore();
    await expect(idea).toBeVisible();
    await login();
    await expect(idea).toBeVisible();
    await expect(held).toBeHidden();
    expect(writes).toEqual(['defer','restore']);
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(calls.every(([name])=>['session','inbox'].includes(name))).toBe(true);
    expect(errors).toEqual([]);
  });
  base('rechecks at the original deadline and excludes a colleague reply',async({page})=>{
    const {row,idea,writes,calls,errors,held,login,delay}=await setup(page,row=>saved(row,snapshot('2',now+900)));
    await delay.click();
    await expect(held).toBeVisible();
    row.defer_now=now+600;
    await login();
    await expect(held).toContainText('До 13:15 МСК');
    const before=calls.length;
    await page.clock.fastForward(270000);
    expect(calls).toHaveLength(before);
    await expect(idea).toHaveCount(0);
    for (const key of ['defer_version','defer_until','defer_now','latest_message_id']) delete row[key];
    Object.assign(row,{next_action:'review',fresh_question:false,last_preview_text:'Ответ коллеги'});
    await page.clock.fastForward(31000);
    await expect.poll(()=>calls.slice(before)).toEqual([['inbox',undefined]]);
    await expect(held).toBeHidden();
    await expect(idea).toHaveCount(0);
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await expect(idea).toContainText('Ответ коллеги');
    expect(writes).toEqual(['defer']);
    expect(errors).toEqual([]);
  });
  base('does not undo a newer decision in another tab after a restore conflict',async({page})=>{
    const {writes,held,idea,errors,delay,restore}=await setup(page,(row,action)=>{
      if (action==='defer') return saved(row,snapshot('2',now+900));
      Object.assign(row,snapshot('3',now+1020,now+120));
      return {status:409};
    });
    await delay.click();
    await expect(held).toContainText('До 13:15 МСК');
    await restore();
    await expect(held).toContainText('До 13:17 МСК');
    await expect(idea).toHaveCount(0);
    expect(writes).toEqual(['defer','restore']);
    expect(errors).toEqual([]);
  });
  base('recovers a committed change from the inbox after a lost acknowledgement',async({page})=>{
    const {writes,calls,held,idea,errors,delay}=await setup(page,row=>{
      Object.assign(row,snapshot('2',now+900,now+120));
      return {status:503};
    });
    await delay.click();
    await expect(held).toContainText('До 13:15 МСК');
    await expect(idea).toHaveCount(0);
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','inbox']);
    expect(writes).toEqual(['defer']);
    expect(errors).toEqual([]);
  });
  for (const [reason,result] of [
    ['unavailable server',{status:503}],
    ['unchanged decision version',{json:{ok:true,viewer_id:2,...snapshot('1',now+900)}}],
    ['excessive deadline',{json:{ok:true,viewer_id:2,...snapshot('2',now+901)}}]
  ]) {
    base('rechecks once without hiding or retrying after '+reason,async({page})=>{
      const {writes,calls,held,idea,errors,delay}=await setup(page,()=>result);
      await delay.click();
      await expect.poll(()=>calls.map(([action])=>action)).toEqual(['session','inbox','inbox']);
      await expect(idea).toBeVisible();
      await expect(held).toBeHidden();
      expect(writes).toEqual(['defer']);
      expect(errors).toEqual([]);
    });
  }
  for (const [reason,result] of [
    ['revoked access',{status:403}],
    ['a different viewer',{json:{ok:true,viewer_id:3,...snapshot('2',now+900)}}]
  ]) {
    base('closes the private view on '+reason,async({page})=>{
      const {writes,calls,errors,delay}=await setup(page,()=>result);
      await delay.click();
      await expect(page.locator('#m3-inbox')).toContainText('Просмотр закрыт');
      await expect(page.locator('.m3in-row,.m3in-held,.m3in-first')).toHaveCount(0);
      expect(calls.map(([action])=>action)).toEqual(['session','inbox']);
      expect(writes).toEqual(['defer']);
      expect(errors).toEqual([]);
    });
  }
});

base.describe('Manager3 session deferral',()=>{
  base.use({timezoneId:'America/Los_Angeles'});
  base('explains the focus limit and shows the return time in Moscow',async({page})=>{
    await page.clock.install({time:new Date('2026-12-24T10:00:00Z')});
    const inbox={conversations:[replyIdea('Проверите стоимость?')]};
    await openCoreInbox(page,null,{inbox});
    await expect(page.locator('.m3in-first .m3in-limit')).toContainText('окна');
    await page.locator('.m3in-first .m3in-delay').click();
    await expect(page.locator('.m3in-held')).toContainText('До 13:15 МСК');
    await suspendCore(page,false);
    await page.evaluate(()=>{document.hasFocus=()=>true;window.dispatchEvent(new Event('focus'))});
    await expect(page.locator('.m3in-row')).toBeVisible();
    await expect(page.locator('.m3in-postponed')).toBeHidden();
  });
});

base('Manager3 Ideas advances by explicit name after preview and keeps the first draft',async({page})=>{
  const {calls,errors,rows,bubble}=await switchInbox(page,390,true);
  const write=page.locator('.m3in-write'), field=page.locator('.m3in-compose textarea');
  await write.click();
  await field.fill('Уточню время.');
  await field.evaluate(el=>el.setSelectionRange(3,5));
  const next=page.locator('.m3in-next');
  await expect(next).not.toBeVisible();
  await page.locator('.m3in-check').click();
  await expect(next).toContainText('Мария · MAX',{timeout:1800});
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
  await next.click();
  await expect(bubble).toHaveText('Версия 2');
  await write.click();
  await field.fill('Проверю даты.');
  await page.locator('.m3in-check').click();
  await expect(next).toContainText('Мария · Telegram');
  await page.getByRole('button',{name:'К диалогу',exact:true}).click();
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(rows.first()).toHaveClass(/m3in-has-draft/);
  await rows.first().click();
  await expect(bubble).toHaveText('Версия 3');
  await write.click();
  await expect(field).toHaveValue('Уточню время.');
  expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([3,5]);
  expect(calls.filter(c=>c[0]==='conversation').map(c=>c[1])).toEqual([7,8,7]);
  expect(calls.filter(c=>c[0]==='inbox')).toHaveLength(1);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas keeps identical names on one channel separate by conversation ID',async({page})=>{
  const {calls,errors,rows,change,bubble}=await switchInbox(page,390,true,true);
  const write=page.locator('.m3in-write'), field=page.locator('.m3in-compose textarea');
  await expect(page.locator('.m3in-head')).toContainText('Telegram · №7');
  await write.click();
  await field.fill('Первый ответ');
  await page.locator('.m3in-check').click();
  const next=page.locator('.m3in-next');
  await expect(next).toContainText('Мария · Telegram · №8');
  await next.click();
  await expect(bubble).toHaveText('Версия 2');
  await write.click();
  await expect(field).toHaveValue('');
  await field.fill('Отдельный ответ');
  await page.getByText('К диалогу',{exact:true}).click();
  await change.click();
  const image=rows.first().locator('.m3in-portrait img');
  await expect(image).toHaveCount(1);
  expect(await image.evaluate(async el=>{await el.decode();return el.naturalWidth})).toBe(1);
  await expect(rows.nth(1).locator('img')).toHaveCount(0);
  await rows.filter({hasText:'№7'}).click();
  await expect(bubble).toHaveText('Версия 3');
  await write.click();
  await expect(field).toHaveValue('Первый ответ');
  expect(calls.filter(c=>c[0]==='conversation').map(c=>c[1])).toEqual([7,8,7]);
  expect(calls.filter(c=>c[0]==='inbox')).toHaveLength(1);
  await page.evaluate(()=>window.dispatchEvent(new Event('blur')));
  await expect(page.locator('#m3-inbox img,.m3in-compose')).toHaveCount(0);
  expect(errors).toEqual([]);
});

async function suspendCore(page,hidden=true,expected='Просмотр приостановлен'){
  await page.evaluate(hidden=>{
    document.hasFocus=()=>false;
    window.dispatchEvent(new Event('blur'));
    if(hidden){
      Object.defineProperty(document,'hidden',{value:true,configurable:true});
      document.dispatchEvent(new Event('visibilitychange'));
    }
  },hidden);
  await expect(page.locator('.m3in-notice')).toContainText(expected);
  await expect(page.locator('.m3in-row,.m3in-bubble,.m3in-compose,.m3in-ghost')).toHaveCount(0);
}

for(const mode of ['online','503','timeout','bad reply','invalid 503','denied','hidden','revoked','repeat 503']) {
  base('Manager3 resumes only an admitted Ideas list · '+mode,async({page})=>{
    const {calls,errors,rows}=await openSmartIdeas(page,390);
    const reads=[],notice=page.locator('.m3in-notice');
    let release;
    const delayed=new Promise(done=>{release=done});
    await page.route('**/manager/manager3-read.php',async route=>{
      const request=route.request(),input=request.postDataJSON();
      reads.push([input.action,request.headers()['x-manager3-binding']==='b'.repeat(64),input.csrf==='a'.repeat(48)]);
      const headers={'Cache-Control':'no-store'};
      if (mode==='timeout' && reads.length===1) await delayed;
      if (mode==='repeat 503' || (mode!=='online' && reads.length===1)) {
        return route.fulfill({headers,status:mode==='denied'?403:mode==='bad reply'?200:503,
          json:mode==='invalid 503'?{ok:false}:{ok:false,error:'unavailable'}});
      }
      return route.fulfill({headers,json:{ok:true,viewer_id:2,conversations:[
        {id:11,channel:'telegram',project_key:'anytour',display_name:'Новая очередь',last_preview_text:'Новый вопрос',
          next_action:'reply',idea:{action:'reply',reason:'incoming',ghost:false}}]}});
    });
    const offline=mode==='online';
    if (offline) {
      await page.context().setOffline(true);
      await expect(notice).toContainText('Проверьте соединение');
    }
    await suspendCore(page,true,offline?'Проверьте соединение':undefined);
    if (offline) await page.context().setOffline(false);
    await page.clock.fastForward(15100);
    expect(reads).toEqual([]);
    await page.evaluate(()=>{
      delete document.hidden;
      document.dispatchEvent(new Event('visibilitychange'));
      document.hasFocus=()=>true;
      for (const type of ['focus','focus','online']) window.dispatchEvent(new Event(type));
    });
    await expect.poll(()=>reads.length).toBe(1);
    if (mode==='timeout') await page.clock.fastForward(20000);
    if (['denied','bad reply','invalid 503'].includes(mode)) {
      await expect(page.getByRole('link',{name:'Открыть кабинет заново'})).toBeVisible();
    } else if (!offline) {
      await expect(notice).toContainText('Повторяем');
      await expect(rows).toHaveCount(0);
      if (mode==='hidden') await suspendCore(page);
      if (mode==='revoked') {
        await page.evaluate(()=>{
          const logout=new BroadcastChannel('anytour.manager.session.v1');
          logout.postMessage(null);
          logout.close();
        });
        await expect(page.locator('.m3in-empty')).toContainText('Просмотр закрыт');
      }
      await page.clock.fastForward(2500);
    }
    release();
    if (['503','timeout','online'].includes(mode)) {
      await expect(rows).toHaveCount(1);
      await expect(rows).toContainText('Новая очередь');
    } else {
      if (mode==='repeat 503') await expect(notice).toContainText('Не удалось открыть диалоги');
      await page.clock.fastForward(25100);
      await expect(rows).toHaveCount(0);
    }
    const attempts=['503','timeout','repeat 503'].includes(mode)?2:1;
    expect(reads).toEqual(Array(attempts).fill(['ideas',true,true]));
    expect(calls.map(c=>c[0])).toEqual(['session','ideas']);
    expect(errors).toEqual([]);
  });
}

for (const mode of ['chat','draft','preview','write']) {
  base('Manager3 Ideas keeps reconnect manual during private work · '+mode,async({page})=>{
    await page.clock.install();
    const row={id:7,display_name:'Гость',last_preview_text:'Какие варианты?',project_key:'anytour',
      channel:'telegram',priority_reason:'recent',next_action:'reply',fresh_question:true,latest_message_id:7,
      defer_version:'d'.repeat(64),defer_now:1000,defer_until:0,idea:{action:'reply',reason:'incoming',ghost:false}};
    const {calls,errors}=await openCoreInbox(page,null,{smartIdeas:{conversations:[row]},
      size:7,question:row.last_preview_text,messageAge:180000});
    const writes=[];
    let release;
    const save=new Promise(done=>{release=done});
    await page.route('**/manager/manager3-deferral.php',async route=>{
      writes.push(route.request().postDataJSON().action);
      await save;
      await route.abort();
    });
    if (mode==='write') {
      await page.locator('.m3in-first .m3in-delay').click();
      await expect.poll(()=>writes.length).toBe(1);
    } else if (mode==='preview') {
      await page.locator('.m3in-more').click();
      await expect(page.locator('.m3in-sheet')).toBeVisible();
    } else {
      await page.setViewportSize({width:390,height:844});
      await page.locator('.m3in-row').click();
      await expect(page.locator('.m3in-history')).toBeVisible();
      if (mode==='draft') {
        await page.locator('.m3in-write').click();
        await page.locator('.m3in-compose textarea').fill('Личный черновик');
        await page.getByText('К диалогу',{exact:true}).click();
        await page.locator('.m3in-back').click();
        await expect(page.locator('.m3in-has-draft')).toBeVisible();
        await expect.poll(()=>calls.filter(([action])=>action==='ideas').length).toBe(2);
      }
    }
    const before=calls.length;
    await page.evaluate(()=>{
      for (const type of ['offline','blur','focus','online']) window.dispatchEvent(new Event(type));
    });
    release();
    await page.clock.fastForward(25000);
    await expect(page.locator('.m3in-row,.m3in-history,.m3in-compose,.m3in-sheet')).toHaveCount(0);
    await expect(page.locator('.m3in-notice')).toContainText('Проверьте соединение');
    expect(calls).toHaveLength(before);
    expect(writes).toEqual(mode==='write'?['defer']:[]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas resumes polling after a missed focus event without duplicating requests',async({page})=>{
  const {calls,errors,rows}=await openSmartIdeas(page,390);
  await page.evaluate(()=>document.hasFocus=()=>false);
  await page.clock.fastForward(5100);
  expect(calls).toHaveLength(2);
  await page.evaluate(()=>{
    document.hasFocus=()=>true;
    for (const type of ['focus','focus','pageshow']) window.dispatchEvent(new Event(type));
  });
  await page.clock.fastForward(100);
  await expect.poll(()=>calls.length).toBe(3);
  await expect(rows).toHaveCount(3);
  expect(errors).toEqual([]);
});

for(const order of ['focus first','visible first','focus alone']) {
  base('Manager3 foreground restores only the fresh Ideas queue once · '+order,async({page})=>{
    const {calls,errors,rows}=await switchInbox(page,390,true);
    await page.locator('.m3in-write').click();
    await page.locator('.m3in-compose textarea').fill('Личный черновик');
    await suspendCore(page,order!=='focus alone');
    const reads=[];
    await page.route('**/manager/manager3-read.php',async route=>{
      const req=route.request(),input=req.postDataJSON();
      reads.push([input.action,req.headers()['x-manager3-binding']==='b'.repeat(64),input.csrf==='a'.repeat(48)]);
      await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,conversations:[
        {id:8,channel:'max',project_key:'anytour',display_name:'Новая очередь',last_preview_text:'Новый вопрос',next_action:'reply'}]}});
    });
    await page.evaluate(order=>{
      if(order==='visible first'){
        delete document.hidden;
        document.dispatchEvent(new Event('visibilitychange'));
      }else if(order==='focus first'){
        document.hasFocus=()=>true;
        window.dispatchEvent(new Event('focus'));
      }
    },order);
    expect(reads).toHaveLength(0);
    await page.evaluate(order=>{
      document.hasFocus=()=>true;
      delete document.hidden;
      if(order==='focus first')document.dispatchEvent(new Event('visibilitychange'));
      else window.dispatchEvent(new Event('focus'));
      window.dispatchEvent(new Event('focus'));
      document.dispatchEvent(new Event('visibilitychange'));
    },order);
    await expect(rows).toHaveCount(1,{timeout:1800});
    await expect(rows).toContainText('Новая очередь');
    await expect(page.locator('.m3in-bubble,.m3in-compose,.m3in-ghost,.m3in-has-draft')).toHaveCount(0);
    await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
    expect(reads).toEqual([['inbox',true,true]]);
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for(const width of [320,390,1160]){
  base('Manager3 Ideas puts recent questions above historic tasks with dates and a verified Ghost at '+width,async({page})=>{
    const question='На какие даты есть прямые рейсы и входит ли один чемодан на двоих?';
    const draft='Уточните, пожалуйста, город вылета.';
    const row=(id,channel,name)=>({id,channel,display_name:name,project_key:'anytour'});
    const inbox={has_more:true,conversations:[
      {...row(9,'max','Гость из ноября'),next_action:'task',priority_reason:'task_due',
        last_preview_text:'Спасибо',message_day:'2026-11-02',task_due_at:'2026-11-02T06:00:00Z'},
      {...row(8,'max','Срок сегодня'),next_action:'task',priority_reason:'task_due',fresh_deadline:true,
        last_preview_text:'Перезвоните',task_due_at:'2026-12-14T06:00:00Z'},
      {...row(7,'telegram','Гость'),next_action:'reply',priority_reason:'recent',fresh_question:true,
        last_preview_text:question,recorded_at:'2026-12-14T08:30:00Z',latest_message_id:3}
    ]};
    const {calls,errors}=await openCoreInbox(page,null,{inbox,size:3,question,draft,prepared:true});
    await page.setViewportSize({width,height:740});
    const rows=page.locator('.m3in-row');
    await expect(rows.locator('strong')).toHaveText(['Гость','Срок сегодня','Гость из ноября']);
    await expect(page.locator('.m3in-queue')).toBeHidden();
    await expect(page.locator('.m3in-notice')).toBeEmpty();
    await expect(rows.locator('.m3in-date')).toHaveText([/14 дек.*11:30/,'Дата неизвестна',/2 нояб.*2026/]);
    await expect(rows.nth(1).locator('.m3in-action')).toContainText('09:00');
    await expect(rows.first().locator('.m3in-preview')).toHaveText(question);
    const alignment=await page.locator('.m3in-entry').evaluateAll(entries=>entries.map(entry=>{
      const rect=sel=>entry.querySelector(sel).getBoundingClientRect();
      const menu=rect('.m3in-more'),channel=rect('.m3in-person small');
      return [Math.abs(channel.y+channel.height/2-menu.y-menu.height/2),menu.x-channel.right,entry.scrollWidth-entry.clientWidth];
    }));
    for(const [dy,gap,overflow] of alignment){
      expect(dy).toBeLessThan(2); expect(gap).toBeGreaterThanOrEqual(0); expect(overflow).toBeLessThanOrEqual(1);
    }
    await expect(page.locator('body')).not.toContainText(draft);
    await rows.first().click();
    await expect(page.locator('.m3in-ghost p')).toHaveText(draft);
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,430,768,1440]) {
  base('Manager3 shows the selected line and a stale price in a long reply after switching clients at '+width,async({page})=>{
    const {calls,errors,rows,change}=await switchInbox(page,width,true,true);
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const write=page.locator('.m3in-write'), finish=dialog.getByText('К диалогу',{exact:true});
    const pick=dialog.getByLabel('Поездка',{exact:true});
    const time='14:00', price='214 000 ₽';
    const note='🌴 Отель у моря.\n'+'Завтрак включён.\n'.repeat(12)+'Трансфер в '+time+'.\n'+
      'Пляж рядом.\n'.repeat(13)+'Вариант 1 — '+price+'.\n'+'Есть бассейн.\n'.repeat(10);
    // These short lines do not wrap even on the phone. Check the actual
    // selected line against the inner scrollport, separately from focus.
    const visibleLine=async(text,label)=>{
      await expect(field).toBeFocused();
      await expect(field).toHaveValue(note);
      const selection=await field.evaluate(async e=>{
        await new Promise(resolve=>requestAnimationFrame(resolve));
        const style=getComputedStyle(e), line=parseFloat(style.lineHeight);
        const row=e.value.slice(0,e.selectionStart).split('\n').length-1;
        const y=parseFloat(style.paddingTop)+line*row-e.scrollTop;
        const box=e.getBoundingClientRect(), panel=e.closest('dialog').getBoundingClientRect();
        const top=box.top+e.clientTop+y;
        return {text:e.value.slice(e.selectionStart,e.selectionEnd),visible:y>=-1 && y+line<=e.clientHeight+1 &&
          top>=panel.top && top+line<=panel.bottom};
      });
      expect(selection.text).toBe(text);
      expect.soft(selection.visible,label).toBe(true);
    };
    await write.click();
    await field.fill(note);
    await field.evaluate((e,text)=>{
      const start=e.value.indexOf(text);
      e.setSelectionRange(start,start+text.length,'backward');
    },time);
    await finish.click();
    if (width<701) await change.click();
    await rows.nth(1).click();
    await write.click();
    await expect(field).toHaveValue('');
    await field.fill('Другой ответ.');
    await finish.click();
    if (width<701) await change.click();
    await page.locator('.m3in-more').first().click();
    await page.getByRole('button',{name:'Продолжить ответ',exact:true}).click();
    await visibleLine(time,'resume answer');
    expect(await field.evaluate(e=>e.selectionDirection)).toBe('backward');
    await pick.selectOption('new');
    await expect(field).toHaveValue('');
    await field.fill('Отдельная поездка.');
    await pick.selectOption('0');
    await visibleLine(time,'return to trip');
    await dialog.locator('.m3in-trip-toggle').click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'Море','215000');
    await dialog.locator('.m3in-trip-apply').click();
    await expect(dialog.locator('.m3in-check')).toBeDisabled();
    await field.evaluate(e=>{e.scrollTop=0});
    await dialog.getByRole('button',{name:'Выделить сумму'}).click();
    await visibleLine(price,'locate amount');
    await page.keyboard.insertText('215 000 ₽');
    await expect(field).toHaveValue(note.replace(price,'215 000 ₽'));
    await expect(dialog.locator('.m3in-locate')).toBeHidden();
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
    expect(errors).toEqual([]);
  });
}

for (const [width,height] of [[390,844],[1440,900]]) {
  base('Manager3 shows both sides of a long Ghost comparison on an explicit jump at '+width,async({page})=>{
    const draft=['Добрый день!','', 'Отель подтвердил номер.', 'Завтрак входит в стоимость.',
      'До пляжа пять минут пешком.', '', 'В день выезда', 'оставьте ключ на стойке.',
      'Багаж можно оставить в отеле.', '', 'Встречаемся у главного входа.',
      'Трансфер в 16:00 по местному времени.', 'Водитель будет с табличкой.',
      'Дорога займёт около часа.', '', 'Проверьте документы перед выездом.',
      'Паспорта возьмите с собой.', '', 'Если изменится время вылета,', 'сразу сообщу вам.'].join('\n');
    const answer=draft.replace('16:00','14:00');
    const {calls,errors}=await openCoreInbox(page,null,{size:1,prepared:true,draft,
      question:'Напомните, во сколько заберут из отеля?'});
    await page.setViewportSize({width,height});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const idea=dialog.locator('.m3in-idea'), mark=idea.locator('mark');
    await field.fill(answer);
    await dialog.locator('.m3in-compare').click();
    await expect(mark).toHaveText('16:00');
    await expect(mark).toBeInViewport();
    // Read the beginning of the suggestion, then ask for the difference again.
    await idea.evaluate(e=>{e.scrollTop=0});
    await expect(mark).not.toBeInViewport();
    await dialog.getByRole('button',{name:'К первому отличию'}).click();
    await expect(field).toBeFocused();
    await expect(field).toBeInViewport({ratio:0.99});
    await expect(field).toHaveValue(answer);
    expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('14:00');
    expect(await idea.textContent()).toBe(draft);
    await expect(mark).toBeInViewport({ratio:0.99,timeout:1200});
    await page.keyboard.insertText('15:00');
    await expect(field).toHaveValue(answer.replace('14:00','15:00'));
    expect(await idea.textContent()).toBe(draft);
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,430,768,1440]) for (const length of ['short','long']) {
  base('Manager3 keeps the active line in view in a '+length+' reply after a two-offer preview at '+width,async({page})=>{
    const {calls,errors,rows,change}=await switchInbox(page,width,true,true);
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const write=page.locator('.m3in-write'), finish=dialog.getByText('К диалогу',{exact:true});
    const pick=dialog.getByLabel('Поездка',{exact:true}), check=dialog.locator('.m3in-check');
    const toggle=dialog.locator('.m3in-trip-toggle');
    const note=length==='short'?'Трансфер в 14:00.\nВариант 1 — 215 000 ₽.':'🌴 Отель у моря.\n'+'Завтрак включён.\n'.repeat(12)+'Трансфер в 14:00.\n'+
      'Пляж рядом.\n'.repeat(13)+'Вариант 1 — 215 000 ₽.\n'+'Есть бассейн.\n'.repeat(10);
    const selected=async()=>{
      await expect(field).toHaveValue(note);
      expect(await field.evaluate(e=>[e.value.slice(e.selectionStart,e.selectionEnd),e.selectionDirection]))
        .toEqual(['14:00','backward']);
    };
    // All three people share their name and channel. Inspect the header
    // before any click can automatically scroll a missing recipient into view.
    const recipient=dialog.getByText('Мария · Telegram · №7',{exact:true});
    const visibleRecipient=async phase=>{
      await expect(recipient).toBeVisible();
      await expect(finish).toBeEnabled();
      for(const [label,control] of [['recipient',recipient],['return',finish]]) {
        const visible=await control.evaluate(e=>{
          const box=e.getBoundingClientRect(), panel=e.closest('dialog').getBoundingClientRect();
          return box.top>=panel.top && box.bottom<=panel.bottom && box.left>=panel.left && box.right<=panel.right &&
            e.scrollWidth<=e.clientWidth && e.scrollHeight<=e.clientHeight &&
            e.contains(document.elementFromPoint(box.left+box.width/2,box.top+box.height/2));
        });
        expect.soft(visible,phase+' '+label).toBe(true);
      }
    };
    await write.click();
    await field.fill(note);
    await field.evaluate(e=>{
      const start=e.value.indexOf('14:00');
      e.setSelectionRange(start,start+5,'backward');
    });
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'Море','215000');
    await dialog.getByText('Добавить второй вариант').click();
    const second=dialog.locator('fieldset').last();
    await fillTrip(second,'Река','219000');
    for(const group of [dialog.locator('fieldset').first(),second]) {
      await group.locator('[data-trip=outbound]').fill('SU 101 Москва Шереметьево — Анталья, прямой рейс в 12:00');
      await group.locator('[data-trip=inbound]').fill('SU 102 Анталья — Москва Шереметьево, прямой рейс в 17:00');
    }
    await toggle.click();
    await expect(field).not.toBeFocused();
    await pick.selectOption('new');
    await field.fill('Другая поездка');
    await pick.selectOption('0');
    await selected();
    await finish.click();
    if(width<701) await change.click();
    await rows.nth(1).click();
    await write.click();
    await expect(field).toHaveValue('');
    await field.fill('Для другого клиента.');
    await finish.click();
    if(width<701) await change.click();
    await page.locator('.m3in-more').first().click();
    await page.getByRole('button',{name:'Сверить подборку · поездка 1',exact:true}).click();
    await toggle.click();
    await expect(field).not.toBeFocused();
    await selected();
    await toggle.click();
    await dialog.locator('.m3in-trip-apply').click();
    await check.click();
    await expect(dialog.locator('.m3in-answer')).toContainText('219 000');
    await check.evaluate(e=>e.scrollIntoView({block:'end'}));
    await expect(check).toBeInViewport({ratio:0.98});
    await visibleRecipient('preview end');
    await check.click();
    await expect(field).toBeFocused();
    await selected();
    // The full price summary reappears above the field. Check the actual
    // selected line against both scrollports before any further interaction.
    const visible=await field.evaluate(async e=>{
      await new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
      const style=getComputedStyle(e), line=parseFloat(style.lineHeight);
      const row=e.value.slice(0,e.selectionStart).split('\n').length-1;
      const y=parseFloat(style.paddingTop)+line*row-e.scrollTop;
      const box=e.getBoundingClientRect(), top=box.top+e.clientTop+y;
      const panel=e.closest('dialog').getBoundingClientRect();
      return {withinField:y>=-1 && y+line<=e.clientHeight+1,withinDialog:top>=panel.top && top+line<=panel.bottom,
        uncovered:document.elementFromPoint(box.left+box.width/2,top+line/2)===e};
    });
    expect.soft(visible).toEqual({withinField:true,withinDialog:true,uncovered:true});
    await visibleRecipient('back to edit');
    await page.keyboard.insertText('18:15');
    await expect(field).toHaveValue(note.replace('14:00','18:15'));
    await finish.click();
    await expect(dialog).toHaveCount(0);
    await expect(page.locator('.m3in-head small')).toHaveText('Telegram · №7');
    await expect(page.locator('.m3in-bubble p')).toHaveText('Версия 3');
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,8,7]);
    expect(errors).toEqual([]);
  });
}

for(const width of [390,320]) for(const height of [420,700]) {
  base('Manager3 keeps a long recipient and the focused line visible across channels at '+width+'x'+height,async({page})=>{
    const display_name='Александра '+'Константиновна Дубровская-Волкова '.repeat(6)+'Северная'.repeat(10);
    const conversations=['telegram','telegram','max','max'].map((channel,i)=>({
      id:70123456+i,channel,display_name,project_key:'anytour',last_preview_text:'Во сколько трансфер?'
    }));
    const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations}});
    await page.setViewportSize({width,height});
    await page.route('**/manager/manager3-read.php',route=>{
      const {action,conversation_id:id}=route.request().postDataJSON();
      if(action!=='conversation') return route.fallback();
      calls.push([action,id]);
      return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,
        conversation:conversations.find(c=>c.id===id),history:{mode:'latest',has_more:false},
        messages:[{id:17,conversation_id:id,sender_type:'customer',text:'Во сколько трансфер?',created_at:'2025-01-01T10:00:00Z'}]}});
    });
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const back=dialog.getByRole('button',{name:'К диалогу',exact:true});
    const check=dialog.locator('.m3in-check'), toggle=dialog.locator('.m3in-trip-toggle');
    const note='Отель у моря.\n'.repeat(12)+'Трансфер в 14:00.\n'+'Время местное.\n'.repeat(10);
    const read=async(i,stage)=>{
      const label=i===0?'Telegram':'MAX', number='№'+conversations[i].id;
      await expect(dialog).toHaveAccessibleName('Черновик для '+display_name+' · '+label+' · '+number);
      const state=await back.evaluate(async(button,{label,number})=>{
        await new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(done)));
        const panel=button.closest('dialog'), top=button.parentElement, focus=document.activeElement;
        const scroller=panel.querySelector('.m3in-draft-scroll')||panel;
        const bounds=panel.getBoundingClientRect(), header=top.getBoundingClientRect(), clip=scroller.getBoundingClientRect();
        const inside=(rect,el)=>rect.width>0 && rect.height>0 && rect.top>=bounds.top-1 && rect.bottom<=bounds.bottom+1 &&
          rect.left>=0 && rect.right<=innerWidth+1 && el.contains(document.elementFromPoint(rect.x+rect.width/2,rect.y+rect.height/2));
        // Check actual text ink positions, not only the accessible dialog name.
        const shown=text=>{
          const tree=document.createTreeWalker(top,NodeFilter.SHOW_TEXT);
          while(tree.nextNode()){
            const node=tree.currentNode, at=node.data.indexOf(text);
            if(at===-1) continue;
            const range=document.createRange();
            range.setStart(node,at);range.setEnd(node,at+text.length);
            const rects=Array.from(range.getClientRects());
            // A whole word can have a DOM range behind an ellipsis. Reserve space for the mark too.
            const span=node.parentElement, end=span.getBoundingClientRect().right;
            const reserve=span.scrollWidth>span.clientWidth?parseFloat(getComputedStyle(span).fontSize):0;
            if(rects.length && rects.every(r=>inside(r,span) && r.right+reserve<=end+1))return true;
          }
          return false;
        };
        const box=focus.getBoundingClientRect();
        let y=box.top+box.height/2, half=box.height/2;
        if(focus.tagName==='TEXTAREA'){
          const css=getComputedStyle(focus), line=parseFloat(css.lineHeight);
          const row=focus.value.slice(0,focus.selectionStart).split('\n').length-1;
          half=line/2;
          y=box.top+focus.clientTop+parseFloat(css.paddingTop)+(row+0.5)*line-focus.scrollTop;
        }
        return {name:shown(innerWidth<360?'Александра':'Але'),channel:shown(label),number:shown(number),back:inside(button.getBoundingClientRect(),button),
          focus:y-half>=Math.max(header.bottom,box.top,clip.top)-1 && y+half<=Math.min(clip.bottom,box.bottom)+1 &&
            focus.contains(document.elementFromPoint(box.x+box.width/2,y)),
          overflow:Math.max(scroller.scrollWidth-scroller.clientWidth,panel.scrollWidth-panel.clientWidth,document.documentElement.scrollWidth-innerWidth),
          header:[Math.round(header.top),Math.round(header.bottom)],focused:[Math.round(y-half),Math.round(y+half)],scroll:scroller.scrollTop};
      },{label,number});
      expect.soft(state,stage+' '+label).toMatchObject({name:true,channel:true,number:true,back:true,focus:true,overflow:0});
    };
    for(const [step,i] of [0,2,0].entries()) {
      if(step)await page.getByRole('button',{name:'Сменить диалог'}).click();
      await page.locator('.m3in-row').nth(i).click();
      await page.locator('.m3in-write').click();
      await expect(field).toBeFocused();
      await expect(field).toHaveValue(step===2?note:'');
      await read(i,step===2?'resume':'open');
      if(step===0){
        await field.fill(note);
        await field.evaluate(e=>{const at=e.value.indexOf('14:00');e.setSelectionRange(at,at+5,'backward')});
        await check.click();
        await expect(dialog.locator('.m3in-answer')).toContainText('14:00');
        await check.click();
        await expect(field).toBeFocused();
        await read(i,'from preview');
      }else if(step===1){
        await field.fill('Для другого клиента.');
        await read(i,'typing');
        await page.keyboard.press('Shift+Tab');
        await expect(toggle).toBeFocused();
        await read(i,'keyboard');
        await page.keyboard.press('Enter');
        await expect(dialog.locator('.m3in-trips')).toBeVisible();
        await toggle.click();
      }else{
        expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('14:00');
        await page.keyboard.insertText('15:30');
        await expect(field).toHaveValue(note.replace('14:00','15:30'));
        await read(i,'edited');
      }
      await back.click();
      await expect(dialog).toHaveCount(0);
    }
    expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',70123456,70123458,70123456]);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,1440]) for (const missing of [true,false]) {
  base('Manager3 preserves the shared ending when a phrase is missing from the '+(missing?'reply':'Ghost')+' at '+width,async({page})=>{
    const prefix='✈️ Вылет ', phrase='уже завтра ', ending='в 14:00.';
    const draft=prefix+(missing?phrase:'')+ending, answer=prefix+(missing?'':phrase)+ending;
    const {calls,errors}=await openCoreInbox(page,null,{size:1,prepared:true,draft,question:'Когда вылет?'});
    await page.setViewportSize({width,height:800});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const idea=dialog.locator('.m3in-idea'), mark=idea.locator('mark');
    await field.fill(answer);
    await dialog.locator('.m3in-compare').click();
    await dialog.getByRole('button',{name:'К первому отличию'}).click();
    await expect(field).toBeFocused();
    await expect(field).toHaveValue(answer);
    expect(await idea.textContent()).toBe(draft);
    await expect(mark).toBeVisible();
    expect.soft(await mark.evaluate(m=>[m.previousSibling.textContent,m.textContent,m.nextSibling.textContent]))
      .toEqual([prefix,missing?phrase:'',ending]);
    if(!missing) await expect.soft(mark).toHaveAccessibleName('В подсказке нет этого фрагмента',{timeout:500});
    expect.soft(await field.evaluate(e=>[e.selectionStart,e.selectionEnd]))
      .toEqual([prefix.length,prefix.length+(missing?0:phrase.length)]);
    if(missing) await page.keyboard.insertText(phrase);
    else await page.keyboard.press('Backspace');
    expect.soft(await field.inputValue()).toBe(draft);
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [430,768]) {
  base('Manager3 distinguishes a missing line from a partial flight number at '+width,async({page})=>{
    const prefix='🌴 План поездки\n', flight='SU123', tail=' в 14:00.';
    const draft=prefix+flight+tail;
    const {calls,errors}=await openCoreInbox(page,null,{size:1,prepared:true,draft:draft.replace('\n','\r\n'),
      question:'Напомните номер рейса.'});
    await page.setViewportSize({width,height:720});
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const idea=dialog.locator('.m3in-idea'), jump=dialog.locator('.m3in-difference');
    const selection=()=>field.evaluate(e=>[e.selectionStart,e.selectionEnd,e.value.slice(e.selectionStart,e.selectionEnd)]);
    await field.fill(prefix+'123'+tail);
    await dialog.locator('.m3in-compare').click();
    await jump.click();
    expect(await selection()).toEqual([prefix.length,prefix.length+3,'123']);
    expect(await idea.locator('mark').textContent()).toBe(flight);
    const extra='Вылет завтра.\n', answer=prefix+extra+flight+tail;
    await field.fill(answer);
    await jump.click();
    expect(await selection()).toEqual([prefix.length,prefix.length+extra.length,extra]);
    expect(await idea.textContent()).toBe(draft);
    await page.keyboard.press('Backspace');
    await expect(field).toHaveValue(draft);
    await expect(idea).toBeEmpty();
    expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation']);
    expect(errors).toEqual([]);
  });
}

for (const width of [390,1440]) for (const clear of [false,true]) {
  base('Manager3 undo cannot revive an expired Ghost after '+(clear?'clearing':'rewriting')+' at '+width,async({page})=>{
    await page.clock.install();
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const draft=clear?'':'Проверю багаж.';
    await dialog.getByText('Вставить Ghost').click();
    await expect(field).toHaveValue('Подсказка для 1');
    await page.keyboard.press('Control+a');
    if(clear) await page.keyboard.press('Backspace');
    else await page.keyboard.insertText(draft);
    await expect(field).toHaveValue(draft);
    const selection=()=>field.evaluate(e=>[e.selectionStart,e.selectionEnd,e.selectionDirection]);
    if(!clear) await field.evaluate(e=>e.setSelectionRange(8,13,'backward'));
    const before=await selection();
    await page.clock.fastForward(65000);
    await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
    await expect(field).toBeFocused();
    await expect(field).toHaveValue(draft);
    expect(await selection()).toEqual(before);
    await page.keyboard.press('Control+z');
    expect.soft(await field.inputValue()).toBe(draft);
    expect.soft(await check.isEnabled()).toBe(!clear);
    if(await check.isEnabled()) {
      await check.click();
      expect.soft(await preview.textContent()).toBe(draft);
      await check.click();
    }
    await field.press('Control+a');
    await page.keyboard.insertText('Новая правка.');
    await expect(field).toHaveValue('Новая правка.');
    await page.keyboard.press('Control+z');
    expect(await field.inputValue()).toBe(draft);
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

for(const width of [390,1440]) {
  base('Manager3 never treats a deleted and undone Ghost as a saved answer at '+width,async({page})=>{
    await page.clock.install();
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const box=page.locator('.m3in-compose'), field=box.locator('textarea');
    await box.getByText('Вставить Ghost').click();
    await expect(field).toHaveValue('Подсказка для 1');
    await page.keyboard.press('Control+a');
    await page.keyboard.press('Backspace');
    await expect(field).toHaveValue('');
    await page.keyboard.press('Control+z');
    await expect(field).toHaveValue('Подсказка для 1');
    await page.clock.fastForward(65000);
    expect.soft(await field.inputValue()).toBe('');
    expect.soft(await box.locator('.m3in-check').isDisabled()).toBe(true);
    await box.getByText('К диалогу').click();
    await page.locator('.m3in-write').click();
    expect(await field.inputValue()).toBe('');
  });
}

for (const width of [430,768]) for (const delayed of [false,true]) {
  base('Manager3 keeps personal undo and refuses late Ghost undo '+(delayed?'before timer':'without insertion')+' at '+width,async({page})=>{
    await page.clock.install();
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const draft='🌴 Вылет завтра в 15:00.';
    if(delayed) {
      await dialog.getByText('Вставить Ghost').click();
      await field.press('Control+a');
      await page.keyboard.insertText(draft);
      await page.evaluate(()=>{
        const now=Date.now();
        Date.now=()=>now+70000;
      });
    } else {
      await field.fill(draft);
      await field.press('End');
      await page.keyboard.insertText(' Проверено.');
      await page.clock.fastForward(65000);
      await expect(field).toHaveValue(draft+' Проверено.');
    }
    await page.keyboard.press('Control+z');
    expect(await field.inputValue()).toBe(draft);
    await expect(dialog.locator('.m3in-idea')).toBeEmpty();
    await expect(dialog.locator('.m3in-answer')).toBeEmpty();
    await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

for (const width of [390,430,768,1440]) {
  base('Manager3 reviews two offers without a price deadline and clears confirmation on exit at '+width,async({page})=>{
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    const write=page.locator('.m3in-write'), dialog=page.locator('.m3in-compose');
    const toggle=dialog.locator('.m3in-trip-toggle');
    const pick=dialog.getByLabel('Поездка',{exact:true}), field=dialog.locator('textarea');
    const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    const receipt=dialog.locator('.m3in-trip-receipt');
    const noDeadline=async()=>{
      await expect(dialog.locator('[data-trip=until],input[type=datetime-local],.m3in-price-time')).toHaveCount(0);
      await expect(dialog).not.toContainText(/Цены (?:действуют )?до|срок (?:действия )?цен/iu);
    };
    const accept=async()=>{
      await noDeadline();
      await expect(check).toBeDisabled();
      const apply=dialog.locator('.m3in-trip-apply');
      await expect(apply).toBeEnabled();
      await apply.click();
      await noDeadline();
      await expect(receipt).toContainText('215 000');
      await expect(receipt).toContainText('219 000');
      await receipt.evaluate(e=>window.oldReceipt=e);
    };
    const cleared=async()=>{
      expect(await page.evaluate(()=>oldReceipt.textContent)).toBe('');
    };
    await write.click();
    const answer='Подобрала два варианта.\n'+'Рядом с пляжем.\n'.repeat(26);
    await field.fill(answer);
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'Море','215000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(dialog.locator('fieldset').last(),'Река','219000');
    await accept();
    await check.click();
    await expect(preview).toContainText('215 000');
    await expect(preview).toContainText('219 000');
    await noDeadline();
    await check.evaluate(e=>e.scrollIntoView({block:'end'}));
    await expect(check).toBeInViewport({ratio:0.98});
    await check.click();
    await expect(field).toHaveValue(answer);
    await expect(receipt).toContainText('219 000');
    await pick.selectOption('new');
    await cleared();
    await expect(dialog).not.toContainText(/215 000|219 000/);
    await pick.selectOption('0');
    await expect(check).toBeDisabled();
    await expect(receipt).toBeEmpty();
    await toggle.click();
    await accept();
    await dialog.getByText('К диалогу',{exact:true}).click();
    await cleared();
    await write.click();
    await expect(check).toBeDisabled();
    await expect(receipt).toBeEmpty();
    await toggle.click();
    await accept();
    await page.evaluate(()=>sessionEvents.dispatchEvent(new Event('change')));
    await expect(dialog).toHaveCount(0);
    await cleared();
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1],0,0]);
  });
}

for(const width of [390,1440]) {
  base('Manager3 keeps a manually reviewed offer when the Ghost suggestion expires at '+width,async({page})=>{
    await page.clock.install();
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'), field=dialog.locator('textarea');
    const check=dialog.locator('.m3in-check'), preview=dialog.locator('.m3in-answer');
    await field.fill('Уточню трансфер.');
    await dialog.locator('.m3in-trip-toggle').click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(dialog.locator('fieldset'),'У моря','211500');
    await expect(dialog.locator('.m3in-trip-apply')).toBeEnabled();
    await dialog.locator('.m3in-trip-apply').click();
    await check.click();
    await expect(preview).toContainText('211 500');
    await expect(page.locator('.m3in-ghost')).toHaveCount(1);
    await page.clock.fastForward(720000);
    await expect(page.locator('.m3in-ghost')).toHaveCount(0);
    await expect(preview).toContainText('211 500');
    await expect(preview).toContainText('Уточню трансфер.');
    await check.click();
    await expect(field).toHaveValue('Уточню трансфер.');
    await expect(field).toBeVisible();
    await expect(dialog.locator('.m3in-trip-receipt')).toContainText('211 500');
    await expect(dialog.locator('.m3in-warning')).not.toContainText(/срок (?:действия )?цен/iu);
    expect(await page.evaluate(()=>reads)).toEqual([1]);
  });
}

base('Manager3 live Ghost keeps the unfinished quote open and the active hotel input selected',async({page})=>{
  const state=await openLiveGhost(page,390);
  await page.locator('.m3in-write').click();
  const dialog=page.locator('.m3in-compose'),toggle=dialog.locator('.m3in-trip-toggle');
  const people=dialog.locator('[data-trip=people]'),hotel=dialog.locator('[data-trip=hotel]');
  await toggle.click();
  await people.fill('3');
  await hotel.fill('Отель у моря');
  await hotel.evaluate(node=>node.setSelectionRange(6,12));
  state.add('Есть номер с балконом?');
  await expect(dialog.locator('.m3in-question')).toHaveText('Есть номер с балконом?');
  state.draft='Проверяю наличие номера с балконом.';
  await expect(page.locator('#m3in-ghost-text')).toHaveText(state.draft);
  await expect(toggle).toHaveAttribute('aria-expanded','true');
  await expect(people).toHaveValue('3');
  await expect(hotel).toHaveValue('Отель у моря');
  await expect(hotel).toBeFocused();
  expect(await hotel.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([6,12]);
  expect(state.errors).toEqual([]);
});

base('Manager3 live Ghost never restores an old insertion when an input composition is cancelled',async({page})=>{
  const state=await openLiveGhost(page,390);
  await page.locator('.m3in-write').click();
  const dialog=page.locator('.m3in-compose'),field=dialog.getByRole('textbox',{name:'Ответ туристу'});
  await dialog.getByText('Вставить Ghost').click();
  await field.evaluate(node=>node.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true})));
  state.add('Есть ночной рейс?');
  state.draft='Проверяю расписание.';
  await expect(dialog.locator('.m3in-question')).toHaveText('Есть ночной рейс?');
  await field.evaluate(node=>node.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true,data:''})));
  await expect(field).toHaveValue('');
  await expect(dialog.locator('.m3in-idea')).toHaveText(state.draft);
  expect(state.errors).toEqual([]);
});

for(const gesture of ['pointer','Space','Enter']) {
  base('Manager3 live Ghost never inserts a replacement under a held '+gesture,async({page})=>{
    const state=await openLiveGhost(page,1160);
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'),insert=dialog.getByText('Вставить Ghost');
    const field=dialog.getByRole('textbox',{name:'Ответ туристу'});
    if(gesture==='pointer') {
      await insert.hover();
      await page.mouse.down();
    } else {
      await insert.focus();
      await page.keyboard.down(gesture);
      // Enter normally activates on keydown. Its repeats still belong to A.
      if(gesture==='Enter')await expect(field).toHaveValue(state.draft);
    }
    state.add('На три дня позже?');
    state.draft='Проверю вылет позже.';
    await expect(dialog.locator('.m3in-idea')).toHaveText(state.draft);
    if(gesture==='pointer') {
      await insert.hover();
      await page.mouse.up();
    } else {
      await insert.focus();
      await page.keyboard.down(gesture);
      await page.keyboard.up(gesture);
    }
    await expect(field).toHaveValue('');
    const receipts=()=>state.events.filter(event=>event.message_id===33).map(event=>event.event);
    await expect.poll(receipts).toEqual(['shown']);
    if(gesture==='pointer')await insert.click();
    else await insert.press(gesture);
    await expect(field).toHaveValue(state.draft);
    await expect.poll(receipts).toEqual(['shown','accepted']);
    expect(state.errors).toEqual([]);
  });
}
