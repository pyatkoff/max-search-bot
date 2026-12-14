'use strict';
const {test:base,expect}=require('@playwright/test');
const http=require('node:http');
const {execFileSync}=require('node:child_process');
const fs=require('node:fs');
const path=require('node:path');
const crypto=require('node:crypto');
const root=path.resolve(__dirname,'../..');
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

for (const width of [390,1440]) {
  base('Manager3 accepts current Ghost from an empty draft without replacing typing '+width,async({page})=>{
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.getByRole('button',{name:'Черновик',exact:true}).click();
    const modal=page.getByRole('dialog'), field=modal.getByRole('textbox');
    await expect(modal.getByText('Вставить Ghost')).toBeVisible();
    const key=options=>field.evaluate((el,opts)=>el.dispatchEvent(new KeyboardEvent('keydown',
      {bubbles:true,cancelable:true,...opts})),options);
    expect(await key({key:'ArrowRight',keyCode:229})).toBe(true);
    await field.dispatchEvent('compositionstart');
    expect(await key({key:'Tab'})).toBe(true);
    await expect(field).toHaveValue('');
    await field.dispatchEvent('compositionend');
    await field.press('ArrowRight');
    await expect(field).toHaveValue('Подсказка для 1');
    await field.fill('Мой ответ');
    await field.press('ArrowRight');
    await expect(field).toHaveValue('Мой ответ');
    await field.fill('');
    await field.press('Tab');
    await expect(field).toHaveValue('Подсказка для 1');
    await expect(field).toBeFocused();
    await expect(modal.getByText('Вставить Ghost')).toBeHidden();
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
    const until=dialog.locator('[data-trip=until]'), preview=dialog.locator('.m3in-answer');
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
    await dialog.getByText('Вставить Ghost').click();
    await field.fill('Подбираю номер с детской кроваткой.');
    await field.evaluate(e=>e.setSelectionRange(2,6));
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('3');
    await fillTrip(group,'Семейный','210000');
    await until.fill('2097-04-30T10:00');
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
    await field.fill('Уточню трансфер.');
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(group,'Тихий','143000');
    await pick.selectOption('0');
    await expect(field).toHaveValue('Подбираю номер с детской кроваткой.');
    expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([2,6]);
    await expect(check).toBeDisabled();
    await toggle.click();
    await expect(until).toHaveValue('');
    await expect(group.locator('[data-trip=hotel]')).toHaveValue('Семейный');
    await group.locator('[data-trip=depart]').fill('2097-05-18');
    await group.locator('[data-trip=back]').fill('2097-05-25');
    await pick.selectOption('1');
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
    await expect(pick.locator('option')).toHaveCount(2);
    await expect(dialog).not.toContainText('Родители');
    await close();
    await open(0);
    await expect(pick).toHaveValue('2');
    await pick.selectOption('0');
    await toggle.click();
    await expect(group.locator('[data-trip=back]')).toHaveValue('2097-05-25');
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1,2,1],0,0]);
    await page.evaluate(()=>{
      window.tripSelect=document.querySelector('.m3in-journey select');
      sessionEvents.dispatchEvent(new Event('change'));
    });
    expect(await page.evaluate(()=>[departed.value,tripSelect.textContent])).toEqual(['','']);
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
    await dialog.locator('[data-trip=until]').fill('2097-04-30T10:00');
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
    await expect(apply).toBeDisabled();
    await dialog.locator('[data-trip=until]').fill('2097-04-30T10:00');
    await expect(apply).toBeEnabled();
    await apply.click();
    await expect(dialog.locator('.m3in-trip-receipt')).toContainText('216 000,50');
    await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
    await expect(field).toHaveValue('У второго ниже цена. Про пляж уточню.');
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
    await expect(dialog.locator('[data-trip=until]')).toHaveValue('');
    await expect(apply).toBeDisabled();
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1,2,1],0,0]);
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
    const until=dialog.locator('[data-trip=until]'), review=dialog.getByRole('checkbox');
    const only=dialog.getByRole('button',{name:'Посмотреть только подборку'});
    await toggle.click();
    await dialog.locator('[data-trip=people]').fill('2');
    await fillTrip(group,'Первый','214000');
    await dialog.getByText('Добавить второй вариант').click();
    await fillTrip(group.last(),'Второй','209000','extra');
    await group.last().locator('[data-trip=outFee]').fill('1000');
    await group.last().locator('[data-trip=inFee]').fill('1000');
    await until.fill('2097-04-01T10:00');
    await apply.click();
    const manual='Второй дешевле, всего 211 000 ₽. У него песчаный пляж.';
    await field.fill(manual);
    await check.click();
    await expect(preview).toContainText('дешевле');
    await check.click();
    await toggle.click();
    await group.last().locator('[data-trip=outFee]').fill('3000');
    await group.last().locator('[data-trip=inFee]').fill('3000');
    await until.fill('2097-04-01T10:00');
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
    const stale='Второй дешевле. У него песчаный пляж.';
    await field.fill(stale);
    await expect(review).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('Исправьте вывод');
    await expect(check).toBeDisabled();
    await only.click();
    await expect(preview).not.toContainText('дешевле');
    await check.click();
    await expect(field).toHaveValue(stale);
    for(const text of ['Вариант №2 дешевле.','Первый дороже!','Первый дешевле на 3 тыс.']){
      await field.fill(text);
      await expect(review).toBeDisabled();
    }
    for(const text of ['Второй дешевле?', 'Второй дешевле на 3 тыс. без багажа.', 'Первый дешевле на 1 000 ₽.']){
      await field.fill(text);
      await expect(review).toBeEnabled();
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
    await until.fill('2097-04-01T10:00');
    await apply.click();
    await expect(review).not.toBeChecked();
    await expect(check).toBeDisabled();
    await expect(dialog.locator('.m3in-warning')).toContainText('рейс');
    expect(calls.every(([action])=>['session','inbox','conversation'].includes(action))).toBe(true);
    expect(errors).toEqual([]);
  });
}

base('Manager3 keeps the price with its own offer when another total takes its place',async({page})=>{
  await openInbox(page,390);
  await page.locator('.m3in-row').first().click();
  await page.locator('.m3in-write').click();
  const editor=page.locator('.m3in-compose'), field=editor.locator('textarea');
  const toggle=editor.locator('.m3in-trip-toggle'), offers=editor.locator('fieldset');
  const review=editor.getByRole('checkbox'), check=editor.locator('.m3in-check');
  const locate=editor.getByRole('button',{name:'Выделить сумму'});
  const preview=editor.locator('.m3in-answer');
  async function confirm(fee) {
    for(const key of ['outFee','inFee']) await offers.last().locator('[data-trip='+key+']').fill(fee);
    await editor.locator('[data-trip=until]').fill('2097-04-01T10:00');
    await editor.locator('.m3in-trip-apply').click();
  }
  await toggle.click();
  await editor.locator('[data-trip=people]').fill('2');
  await fillTrip(offers,'Первый','214000');
  await editor.getByText('Добавить второй вариант').click();
  await fillTrip(offers.last(),'Второй','209000','extra');
  await confirm('1000');
  const reply='Пляж песчаный.\nВариант №2 — 211 000 ₽ за всех.';
  await field.fill(reply);
  await check.click();
  await expect(preview).toContainText('Пляж песчаный.');
  await check.click();
  await toggle.click();
  await offers.first().locator('[data-trip=base]').fill('211000');
  await confirm('3000');
  await expect(field).toHaveValue(reply);
  await expect(review).toBeDisabled();
  await expect(check).toBeDisabled();
  await expect(editor.locator('.m3in-warning')).toContainText('Вариант 2 стоит 215 000 ₽');
  await editor.locator('.m3in-only').click();
  await expect(locate).toBeHidden();
  await expect(preview).not.toContainText('Пляж');
  await check.click();
  await locate.click();
  await expect(field).toBeFocused();
  expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe('211 000 ₽');
  await page.keyboard.insertText('215 000 ₽');
  await expect(field).toHaveValue(reply.replace('211 000','215 000'));
  await expect(locate).toBeHidden();
  await expect(check).toBeDisabled();
  await review.check();
  await check.click();
  await expect(preview).toContainText('Вариант №2 — 215 000 ₽ за всех.');
  await expect(preview).toContainText('Пляж песчаный.');
  await check.click();
  for(const text of ['Вариант 2 — 211 тыс. без багажа.', 'Вариант 2 — 211 000 ₽ за одного', 'Вариант 2 — 211 000 ₽?']){
    await field.fill(text);
    await expect(review).toBeEnabled();
    await expect(locate).toBeHidden();
  }
});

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
    await dialog.locator('[data-trip=until]').fill('2097-04-01T10:00');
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
  await dialog.locator('[data-trip=until]').fill('2097-04-01T10:00');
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
  await dialog.locator('[data-trip=until]').fill('2097-04-30T10:00');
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

for (const width of [390,430]) {
  base('Manager3 late Ghost keeps the focused answer visible on a short screen '+width,async({page})=>{
    await page.clock.install();
    await openInbox(page,width);
    await page.setViewportSize({width,height:360});
    await page.evaluate(()=>{
      window.snapshot={messages:[{id:5,conversation_id:1,sender_type:'customer',
        text:'Вопрос '.repeat(60),created_at:new Date().toISOString().slice(0,19)+'Z'}]};
    });
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'), field=dialog.locator('textarea');
    await expect(field).toBeFocused();
    await expect(field).toBeInViewport();
    await page.evaluate(()=>{
      snapshot.current_source_id=5;
      snapshot.ghost_audit={state:'ready',draft:'Подсказка '.repeat(90),viewer_id:2,conversation_id:1,
        latest_message_id:5,last_tourist_message_id:5,
        expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')};
    });
    await page.clock.runFor(1600);
    await expect(dialog.getByText('Вставить Ghost')).toBeInViewport();
    await expect(field).toBeInViewport({ratio:0.98,timeout:1200});
    await expect(field).toBeFocused();
    await expect(field).toHaveValue('');
  });
}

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

base('Manager3 undo to an unchanged multiline late Ghost does not make it a saved trip draft',async({page})=>{
  const {calls,errors}=await openCoreChat(page,null,{size:3,draft:'Даты?\r\nСколько туристов?'});
  await page.locator('.m3in-write').click();
  const dialog=page.getByRole('dialog'), field=dialog.locator('textarea'), pick=dialog.getByLabel('Поездка',{exact:true});
  await pick.selectOption('new');
  await dialog.locator('.m3in-bind').click();
  await dialog.getByText('Вставить Ghost').click();
  await field.press('x');
  await field.press('Backspace');
  await expect(field).toHaveValue('Даты?\nСколько туристов?');
  await pick.selectOption('0');
  await expect(field).toHaveValue('');
  await field.fill('Свой ответ');
  await pick.selectOption('1');
  await dialog.locator('.m3in-bind').click();
  await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
  await expect(field).toHaveValue('',{timeout:800});
  await pick.selectOption('0');
  await expect(field).toHaveValue('Свой ответ');
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','conversation','conversation']);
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
    await dialog.locator('[data-trip=until]').fill('2097-04-30T10:00');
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

base('Manager3 trip quote expires independently of Ghost and is wiped on session change',async({page})=>{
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
  const until=dialog.locator('[data-trip=until]'), result=dialog.locator('.m3in-trip-result');
  await fillTrip(group,'У моря','от 209000','extra');
  await group.locator('[data-trip=outFee]').fill('0');
  await group.locator('[data-trip=inFee]').fill('100,05');
  await until.fill('2097-04-30T10:00');
  await expect(apply).toBeDisabled();
  await expect(result).not.toContainText('₽');
  await group.locator('[data-trip=base]').fill('209000,95');
  await group.locator('[data-trip=back]').fill('2097-05-10');
  await expect(result).not.toContainText('₽');
  await group.locator('[data-trip=back]').fill('2097-05-18');
  await expect(result).toContainText('209 101 ₽');
  await until.fill('2097-05-12T10:00');
  await expect(apply).toBeDisabled();
  await until.fill(await page.evaluate(()=>new Date(Date.now()+120000-new Date().getTimezoneOffset()*60000).toISOString().slice(0,16)));
  await expect(apply).toBeEnabled();
  await apply.click();
  await check.click();
  await expect(preview).toContainText('209 101 ₽');
  await page.clock.fastForward(125000);
  await expect(preview).toBeEmpty();
  await expect(field).toHaveValue('Проверил перелёты.');
  await expect(check).toBeDisabled();
  await toggle.click();
  await expect(until).toHaveValue('');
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
  await modal.getByText('Предпросмотр').click();
  await page.clock.fastForward(65000);
  await expect(field).toHaveValue('Подсказка для 1 215000');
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
    /29.*фев.*23:59/,/1.*мар.*00:00/,'Клиент','Клиент','Клиент','Клиент',/1.*янв.*00:10/,'Клиент'
  ],{timeout:1000});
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

async function openCoreInbox(page,waitForGhost,{size=50,draft='Какие даты?',messageAge=5000,denyFollowUp=false,question,nextQuestion,afterQuestion,inbox,styles,shellWait,attachments}={}) {
  const origin='https://manager.invalid';
  const {html,assets}=JSON.parse(execFileSync('php',['-r',`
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
  `,styles?.app??'',origin],{cwd:root,encoding:'utf8'}));
  const files=new Map();
  for(const file of ['manager3.css','manager3.js','reader.css','reader.js']){
    const [href,body]=assets[file];
    const url=new URL(href,origin);
    const versioned=styles&&file.endsWith('.css');
    expect(url.searchParams.get('release')).toBe(versioned?styles.version:'bundled');
    expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(
      versioned?styles.hashes[file]:url.searchParams.get('sha'));
    files.set(file,{url:url.href,body,contentType:file.endsWith('.js')?'application/javascript':'text/css'});
  }
  const calls=[],conversation={id:7,channel:'telegram',project_key:'anytour',display_name:'Гость'};
  const messages=Array.from({length:size},(_,i)=>({id:i+1,conversation_id:7,sender_type:'customer',
    text:'Сообщение '+i,created_at:new Date(Date.now()-messageAge).toISOString().replace(/\.\d{3}Z$/,'Z')}));
  if (question) messages.at(-1).text=question;
  if (attachments) messages.at(-1).attachments=attachments;
  if (afterQuestion) messages.push({...messages.at(-1),id:size+1,text:'',
    service_action:{type:'callback',label:afterQuestion}});
  const errors=[];
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',async route=>{
    const req=route.request();
    if(req.url()===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
    for(const [name,{url,body,contentType}] of files)if(req.url()===url){
      if(shellWait && name==='manager3.js') await shellWait;
      return route.fulfill({body,contentType});
    }
    if(req.url()!==origin+'/manager/manager3-read.php')return route.abort();
    const {action,conversation_id}=req.postDataJSON();
    calls.push([action,conversation_id]);
    if (action==='attachment' && attachments) {
      const {message_id,attachment,revision}=req.postDataJSON();
      expect([conversation_id,message_id,revision]).toEqual([7,size,attachments[attachment].revision]);
      const payload=attachment===0?Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAAGUlEQVR4AQEOAPH/AAx4SBKqmwAOfFAojIIa+gQ00971XwAAAABJRU5ErkJggg==','base64'):Buffer.from('fixture');
      return route.fulfill({body:payload,contentType:['image/png','audio/ogg','video/mp4','application/pdf'][attachment],
        headers:{'Cache-Control':'no-store','Content-Length':String(payload.length),'X-Content-Type-Options':'nosniff'}});
    }
    const ready=action==='conversation' && calls.length===4;
    if(ready && denyFollowUp) return route.fulfill({status:403,headers:{'Cache-Control':'no-store'},json:{ok:false}});
    if(ready && waitForGhost)await waitForGhost;
    if(ready && nextQuestion) messages.at(-1).text=nextQuestion;
    const json=action==='session'?{ok:true,actorId:2,csrf:'a'.repeat(48),binding:'b'.repeat(64)}
      :action==='inbox'?{ok:true,viewer_id:2,...(inbox??{conversations:[conversation]})}
      :{ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},messages,
        current_source_id:ready?size:null,ghost_audit:ready?{state:'ready',draft,viewer_id:2,
          conversation_id:7,latest_message_id:messages.at(-1).id,last_tourist_message_id:size,
          expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}:null};
    await route.fulfill({headers:{'Cache-Control':'no-store'},json});
  });
  await page.setViewportSize({width:1080,height:680});
  await page.goto(origin+'/manager3/');
  await expect(page.locator('.m3in-row')).toHaveCount(inbox?.conversations.filter(row=>row.next_action!=='review').length??1);
  return {calls,errors,size};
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

base('Manager3 reads both styles from one version while CORE opens the conversation',async({page},testInfo)=>{
  const home=testInfo.outputPath('style-fixture');
  const app=path.join(home,'app');
  fs.mkdirSync(app,{recursive:true});
  const hash=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
  const core={};
  for(const file of ['manager3/workspace.php','manager3/assets/manager3.js',
    ...['reader','session','transport','inbox','start'].map(name=>'manager3/manager3-'+name+'.mjs')]){
    const bytes=fs.readFileSync(path.join(root,file));
    core[file]=hash(bytes);
    fs.mkdirSync(path.dirname(path.join(app,file)),{recursive:true});
    fs.writeFileSync(path.join(app,file),bytes);
  }
  const css={
    'manager3.css':fs.readFileSync(path.join(root,'manager3/assets/manager3.css'),'utf8')+'\nbody{--shell-proof:ready}',
    'reader.css':fs.readFileSync(path.join(root,'manager3/manager3-inbox.css'),'utf8')+'\n.m3in-row{--inbox-proof:ready}'
  };
  const hashes=Object.fromEntries(Object.entries(css).map(([name,body])=>[name,hash(body)]));
  const revision='b'.repeat(40);
  const wire=JSON.stringify({schema:'anytour.manager3-ui.v2',base:revision,core,assets:hashes});
  const version=hash(wire)+'-'+hash(revision);
  const registry=path.join(home,'max-search-bot-private-logs','manager3-ui-releases');
  const dir=path.join(registry,version);
  fs.mkdirSync(dir,{recursive:true});
  fs.writeFileSync(path.join(dir,'manifest.json'),wire);
  for(const [name,bytes] of Object.entries(css))fs.writeFileSync(path.join(dir,name),bytes);
  fs.writeFileSync(path.join(registry,'operation.lock'),'');
  fs.symlinkSync(dir,path.join(registry,'current'));
  const {calls,errors}=await openCoreInbox(page,null,{styles:{app,version,hashes},messageAge:180000});
  const row=page.locator('.m3in-row');
  await expect(page.locator('body')).toHaveCSS('--shell-proof','ready');
  await expect(row).toHaveCSS('--inbox-proof','ready');
  await row.click();
  await expect(page.locator('.m3in-head h2')).toHaveText('Гость');
  expect(calls.map(([action])=>action)).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);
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
  const times=['2025-12-31T21:00:00Z','2026-12-31T20:59:59Z','2026-12-31T21:00:00Z','2027-02-29T21:00:00Z'];
  await page.evaluate(stamps=>{
    window.snapshot={messages:stamps.map((created_at,i)=>({id:i+1,conversation_id:1,
      sender_type:'customer',text:'125 000 ₽',created_at}))};
  },times);
  await page.locator('.m3in-row').first().click();
  const labels=page.locator('.m3in-bubble small');
  await expect(labels).toHaveText([/янв.*2026.*00:00\s+МСК/,/дек.*2026.*23:59\s+МСК/,
    /янв.*2027.*00:00\s+МСК/,'Клиент'],{timeout:1200});
  expect(await labels.locator('time').evaluateAll(nodes=>nodes.map(node=>node.dateTime))).toEqual(times.slice(0,3));
  await page.locator('.m3in-find-open').click();
  const input=page.locator('.m3in-find input');
  await input.fill('2027');
  await expect(page.locator('.m3in-count')).toHaveText('Не найдено');
  await input.fill('125 000');
  await expect(page.locator('.m3in-count')).toHaveText('1 из 4');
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
async function switchInbox(page,width,ideas=false,twins=false,followUp=[]) {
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
    const messages=[{id:++revision,conversation_id:id,sender_type:conversation.next_action==='review'?'manager':'customer',text:'Версия '+revision,created_at:'2025-01-01T10:00:00Z'}];
    if(conversation.next_action==='review') {
      for(const [sender_type,text] of followUp) messages.push({...messages[0],id:++revision,sender_type,text});
    }
    return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,conversation,
      history:{mode:'latest',has_more:false},messages}});
  });
  const rows=page.locator('.m3in-row'), change=page.getByRole('button',{name:'Сменить диалог'});
  const bubble=page.locator('.m3in-bubble p'), heading=page.locator('.m3in-head h2');
  await rows.first().click();
  await expect(bubble).toHaveText('Версия 1');
  return {calls,errors,rows,change,bubble,heading,conversations};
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

for (const width of [390,1160]) {
  base('Manager3 opens the visible photo once and loads other files only on demand at '+width,async({page})=>{
    const attachments=['image','audio','video','file'].map((type,index)=>({type,index,revision:String(index).repeat(64)}));
    const {calls,errors}=await openCoreInbox(page,null,{attachments,size:2,messageAge:180000});
    await page.setViewportSize({width,height:800});
    await page.locator('.m3in-row').click();
    const bubble=page.locator('.m3in-bubble').last(),dialog=page.locator('.m3in-viewer');
    await expect(bubble.locator('.m3in-thumb img')).toBeVisible();
    await bubble.locator('.m3in-thumb').click();
    await expect(dialog.locator('img')).toBeVisible();
    await dialog.locator('img').click();
    await expect(dialog.locator('img')).toHaveClass(/m3in-zoom/);
    await dialog.locator('button').click();
    const reads=()=>calls.filter(([action])=>action==='attachment').length;
    expect(reads()).toBe(1);
    for(const [index,ext] of [[1,'ogg'],[2,'mp4'],[3,'pdf']]) {
      await bubble.locator('.m3in-file').nth(index).click();
      await expect(dialog.locator('a')).toHaveAttribute('download','attachment-2-'+(index+1)+'.'+ext);
      await dialog.locator('button').click();
      expect(reads()).toBe(index+1);
    }
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(page.locator('.m3in-files,.m3in-viewer')).toHaveCount(0);
    expect(errors).toEqual([]);
  });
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
    await expect(page.locator('.m3in-postponed')).toBeHidden();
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
    await expect(rows.locator('.m3in-action')).toHaveText(['Проверить задачу','Договориться о звонке','Найти ответственного']);
    await expect(rows.nth(1)).toContainText('Когда вам удобно поговорить?');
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

base('Manager3 Ideas can use the proposed phrase only after a fresh matching read',async({page})=>{
  const question='Можно мне перезвонить?';
  const conversation={id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',next_action:'reply',
    last_preview_text:question};
  const inbox={conversations:[conversation]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question,messageAge:180000});
  await page.locator('.m3in-row').click();
  await page.locator('.m3in-write').click();
  const field=page.locator('.m3in-compose textarea');
  await expect(field).toHaveValue('');
  await page.getByRole('button',{name:'Вставить фразу'}).click({timeout:1800});
  await expect(field).toHaveValue('Когда вам удобно поговорить?');
  await field.fill('Добрый день! Когда вам удобно поговорить?');
  await page.locator('.m3in-check').click();
  await expect(page.locator('.m3in-answer')).toHaveText('Добрый день! Когда вам удобно поговорить?');
  expect(calls.map(x=>x[0])).toEqual(['session','inbox','conversation']);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas keeps the question beside a later button and waits for a verified Ghost',async({page})=>{
  const question='Можно мне перезвонить?', event='Понравился отель';
  const inbox={conversations:[{id:7,display_name:'Гость',channel:'telegram',project_key:'anytour',
    next_action:'reply',last_preview_text:event,reply_context:question}]};
  const {calls,errors}=await openCoreInbox(page,null,{inbox,question,afterQuestion:event,draft:'Когда вам удобно?'});
  const row=page.locator('.m3in-row');
  await expect(row).toContainText(question);
  await expect(row).toContainText(event);
  await expect(page.locator('.m3in-first .m3in-quote')).toHaveText(question);
  const search=page.locator('.m3in-search');
  await search.fill('перезвонить');
  await expect(row).toHaveCount(1);
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(row).toHaveCount(0);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await expect(row).toContainText(question);
  await search.fill('');
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await expect(row).toContainText(event);
  await expect(row).not.toContainText(question);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  expect(calls.map(x=>x[0])).toEqual(['session','inbox']);
  await row.click();
  await page.locator('.m3in-write').click();
  await expect(page.locator('.m3in-question')).toHaveText(question);
  await expect(page.getByRole('button',{name:'Вставить фразу'})).toHaveCount(0);
  const field=page.locator('.m3in-compose textarea');
  await expect(page.locator('.m3in-idea')).toHaveText('Когда вам удобно?');
  await expect(field).toHaveValue('');
  await page.getByRole('button',{name:'Вставить Ghost'}).click();
  await expect(field).toHaveValue('Когда вам удобно?');
  expect(calls.map(x=>x[0])).toEqual(['session','inbox','conversation','conversation']);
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

for(const width of [390,1440])base.describe('Manager3 touch during a Ghost update at '+width,()=>{
  base.use({hasTouch:true});
  base('stops a held insertion across two linked trips',async({page})=>{
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'),pick=dialog.getByLabel('Поездка',{exact:true});
    const bind=dialog.locator('.m3in-bind'),insert=dialog.getByText('Вставить Ghost'),field=dialog.locator('textarea');
    await pick.selectOption('new');
    await bind.click();
    await pick.selectOption('0');
    await bind.click();
    await expect(insert).toBeVisible();
    await pick.evaluate(node=>document.addEventListener('pointerup',()=>{
      node.value='1';
      node.dispatchEvent(new Event('change',{bubbles:true}));
    },{once:true,capture:true}));
    await insert.tap();
    await expect(pick).toHaveValue('1');
    expect(await field.inputValue()).toBe('');
    await insert.tap();
    await expect(field).toHaveValue('Подсказка для 1');
    expect(await page.evaluate(()=>[reads,localStorage.length,sessionStorage.length])).toEqual([[1],0,0]);
  });
  base('stops unintended insertion on a late answer',async({page})=>{
    await openInbox(page,width);
    await page.locator('.m3in-row').first().click();
    await page.locator('.m3in-write').click();
    const dialog=page.getByRole('dialog'),insert=dialog.getByText('Вставить Ghost'),field=dialog.locator('textarea');
    // Locate where the button will appear, then start a new read without it.
    const box=await insert.boundingBox(),x=box.x+box.width/2,y=box.y+box.height/2;
    await dialog.getByText('К диалогу',{exact:true}).click();
    await page.evaluate(()=>{
      window.snapshot={current_source_id:5,messages:[{id:5,conversation_id:1,sender_type:'customer',text:'<img src=x> Вопрос 1',created_at:new Date().toISOString().replace(/\.\d{3}Z$/,'Z')}]};
    });
    await page.locator('.m3in-recheck').click();
    await page.locator('.m3in-write').click();
    await expect(insert).toBeHidden();
    await page.evaluate(()=>{
      window.waitForRead=true;
      snapshot.ghost_audit={state:'ready',draft:'Подсказка для 1',viewer_id:2,conversation_id:1,latest_message_id:5,
        last_tourist_message_id:5,expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')};
    });
    await page.waitForFunction(()=>!!window.releaseRead);
    // The answer arrives while the manager taps the control underneath.
    await page.evaluate(()=>document.addEventListener('pointerup',()=>window.releaseRead(),{once:true,capture:true}));
    await page.touchscreen.tap(x,y);
    await expect(page.locator('.m3in-ghost')).toContainText('Подсказка для 1');
    expect(await field.inputValue()).toBe('');
    await insert.tap();
    await expect(field).toHaveValue('Подсказка для 1');
    expect(await page.evaluate(()=>reads)).toEqual([1,1,1]);
  });
});

async function suspendCore(page,hidden=true){
  await page.evaluate(hidden=>{
    document.hasFocus=()=>false;
    window.dispatchEvent(new Event('blur'));
    if(hidden){
      Object.defineProperty(document,'hidden',{value:true,configurable:true});
      document.dispatchEvent(new Event('visibilitychange'));
    }
  },hidden);
  await expect(page.locator('.m3in-notice')).toContainText('Просмотр приостановлен');
  await expect(page.locator('.m3in-row,.m3in-bubble,.m3in-compose,.m3in-ghost')).toHaveCount(0);
}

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

base('Manager3 foreground resumes the same edited reply and range after a new message, never an old preview',async({page})=>{
  const {calls,errors,bubble}=await switchInbox(page,390,true,true);
  const field=page.locator('.m3in-compose textarea');
  await page.locator('.m3in-write').click();
  await field.fill('Мои правки');
  await field.evaluate(el=>el.setSelectionRange(2,6));
  await page.locator('.m3in-check').click();
  await expect(page.locator('.m3in-answer')).toHaveText('Мои правки');
  await suspendCore(page);
  await expect(page.locator('body')).not.toContainText('Мои правки');
  await page.evaluate(()=>{
    delete document.hidden;
    document.hasFocus=()=>true;
    window.dispatchEvent(new Event('focus'));
    document.dispatchEvent(new Event('visibilitychange'));
    window.dispatchEvent(new Event('pageshow'));
  });
  await expect(field).toHaveValue('Мои правки',{timeout:2500});
  await expect(bubble).toHaveText('Версия 2');
  await expect(page.locator('.m3in-question')).toHaveText('Версия 2');
  await expect(page.locator('.m3in-answer')).toBeHidden();
  await expect(page.locator('.m3in-warning')).toContainText('Сверьте');
  expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([2,6]);
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,'inbox',7]);
  expect(errors).toEqual([]);
});

base('Manager3 foreground keeps a denied return cleared even on a later tap and explicit refresh',async({page})=>{
  const {calls,errors,rows}=await switchInbox(page,390,true);
  await page.locator('.m3in-write').click();
  await page.locator('.m3in-compose textarea').fill('Не возвращать');
  await suspendCore(page,false);
  const denied=[];
  await page.route('**/manager/manager3-read.php',route=>{
    denied.push(route.request().postDataJSON().action);
    return route.fulfill({status:403,headers:{'Cache-Control':'no-store'},json:{ok:false}});
  },{times:1});
  await page.evaluate(()=>{document.hasFocus=()=>true;window.dispatchEvent(new Event('focus'))});
  await expect(page.locator('.m3in-notice')).toContainText('Не удалось',{timeout:2000});
  await page.locator('.m3in-queue').click();
  await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await expect(rows).toHaveCount(0);
  await page.locator('.m3in-refresh').click();
  await rows.first().click();
  await page.locator('.m3in-write').click();
  await expect(page.locator('.m3in-compose textarea')).toHaveValue('');
  expect(denied).toEqual(['inbox']);
  expect(calls.map(([action,id])=>id??action)).toEqual(['session','inbox',7,'inbox',7]);
  expect(errors).toEqual([]);
});

base('Manager3 foreground handles a missed focus on a tap, never races explicit refresh or offline',async({page})=>{
  const {calls,errors}=await openCoreInbox(page);
  const rows=page.locator('.m3in-row');
  await suspendCore(page,false);
  await page.evaluate(()=>document.hasFocus=()=>true);
  await page.locator('.m3in-queue').click();
  await expect(rows).toHaveCount(1,{timeout:1800});
  await suspendCore(page,false);
  await page.evaluate(()=>{
    document.hasFocus=()=>true;
    document.querySelector('.m3in-refresh').dispatchEvent(new Event('pointerup',{bubbles:true}));
  });
  await expect(rows).toHaveCount(0);
  await page.locator('.m3in-refresh').click();
  await expect(rows).toHaveCount(1);
  await suspendCore(page,false);
  await page.evaluate(()=>{
    window.dispatchEvent(new Event('offline'));
    document.hasFocus=()=>true;
    window.dispatchEvent(new Event('focus'));
    window.dispatchEvent(new Event('online'));
  });
  await expect(page.locator('.m3in-notice')).toContainText('Проверьте соединение');
  expect(calls.map(c=>c[0])).toEqual(['session','inbox','inbox','inbox']);
  expect(errors).toEqual([]);
});

base('Manager3 foreground drops a late read if the session ends during return',async({page})=>{
  const {calls,errors}=await switchInbox(page,390,true);
  await page.locator('.m3in-write').click();
  await page.locator('.m3in-compose textarea').fill('Не возвращать');
  await suspendCore(page);
  let release;
  const gate=new Promise(done=>release=done);
  const seen=[];
  await page.route('**/manager/manager3-read.php',async route=>{
    const {action,conversation_id}=route.request().postDataJSON();
    if(action!=='conversation')return route.fallback();
    seen.push(conversation_id);
    await gate;
    await route.fallback();
  });
  await page.evaluate(()=>{
    delete document.hidden;
    document.hasFocus=()=>true;
    window.dispatchEvent(new Event('focus'));
  });
  try {
    await expect.poll(()=>seen,{timeout:2000}).toEqual([7]);
    await expect(page.locator('.m3in-compose,.m3in-bubble')).toHaveCount(0);
    await page.evaluate(()=>{
      const channel=new BroadcastChannel('anytour.manager.session.v1');
      channel.postMessage(null);
      channel.close();
    });
    await expect(page.locator('#m3-inbox')).toContainText('Просмотр закрыт');
  } finally {release()}
  await page.evaluate(()=>window.dispatchEvent(new Event('focus')));
  await expect(page.locator('.m3in-row,.m3in-compose,.m3in-bubble')).toHaveCount(0);
  expect(calls.filter(c=>c[0]==='session')).toHaveLength(1);
  expect(errors).toEqual([]);
});

base('Manager3 foreground survives a second interruption while reopening the editor',async({page})=>{
  const {errors}=await switchInbox(page,390,true);
  const field=page.locator('.m3in-compose textarea');
  await page.locator('.m3in-write').click();
  await field.fill('Мои правки');
  await field.evaluate(el=>el.setSelectionRange(1,4));
  let release;
  const gate=new Promise(done=>release=done);
  const seen=[];
  await page.route('**/manager/manager3-read.php',async route=>{
    const {action,conversation_id}=route.request().postDataJSON();
    if(action==='conversation'){
      seen.push(conversation_id);
      if(seen.length===1)await gate;
    }
    return route.fallback();
  });
  try {
    for(let i=1;i<=2;i++){
      await suspendCore(page,false);
      await page.evaluate(()=>{document.hasFocus=()=>true;window.dispatchEvent(new Event('focus'))});
      await expect.poll(()=>seen.length,{timeout:2000}).toBe(i);
    }
    await expect(field).toHaveValue('Мои правки');
  } finally { release() }
  expect(seen).toEqual([7,7]);
  expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([1,4]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas resumes a selection without typed text and requires a fresh quote before preview',async({page})=>{
  const {calls,errors,change,rows}=await switchInbox(page,390,true,true);
  const dialog=page.locator('.m3in-compose'), check=dialog.locator('.m3in-check');
  const toggle=dialog.locator('.m3in-trip-toggle'), until=dialog.locator('[data-trip=until]');
  const apply=dialog.locator('.m3in-trip-apply'), next=dialog.locator('.m3in-next');
  await page.locator('.m3in-write').click();
  await toggle.click();
  await dialog.locator('[data-trip=people]').fill('2');
  await fillTrip(dialog.locator('fieldset'),'Первый','214000');
  await until.fill('2097-04-01T10:00');
  await apply.click();
  await expect(check).toBeEnabled();
  await dialog.getByText('К диалогу',{exact:true}).click();
  await change.click();
  await rows.filter({hasText:'№8'}).click();
  for(const id of [8,9]){
    await page.locator('.m3in-write').click();
    await expect(toggle).toHaveText('Подборка');
    await dialog.locator('textarea').fill('Ответ '+id);
    await check.click();
    await expect(next).toContainText(id===8?'№9':'№7 — Продолжить подборку');
    await next.click();
  }
  await expect(dialog.locator('.m3in-question')).toHaveText('Версия 4');
  await expect(dialog.locator('textarea')).toHaveValue('');
  await expect(check).toBeDisabled();
  await expect(dialog.locator('.m3in-trip-receipt')).toBeEmpty();
  await toggle.click();
  await expect(dialog.locator('[data-trip=hotel]')).toHaveValue('Первый');
  await expect(until).toHaveValue('');
  await expect(apply).toBeDisabled();
  await until.fill('2097-04-01T10:00');
  await apply.click();
  await check.click();
  await expect(dialog.locator('.m3in-answer')).toContainText('214 000 ₽');
  await expect(next).toBeHidden();
  await dialog.getByRole('button',{name:'Проверить новые сообщения'}).click();
  await expect(dialog.locator('.m3in-question')).toHaveText('Версия 5');
  await expect(check).toBeDisabled();
  await expect(dialog.locator('.m3in-answer')).toBeHidden();
  expect(calls.map(([a,id])=>id??a)).toEqual(['session','inbox',7,8,9,7,7]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas returns to the interrupted twin after urgent work, without cycling through previewed drafts',async({page})=>{
  const {calls,errors,rows,change}=await switchInbox(page,390,true,true);
  const field=page.locator('.m3in-compose textarea'), next=page.locator('.m3in-next');
  await page.locator('.m3in-write').click();
  await field.fill('Запрошу время вылета');
  await field.evaluate(el=>el.setSelectionRange(2,7));
  await page.getByText('К диалогу',{exact:true}).click();
  await change.click();
  await rows.filter({hasText:'№8'}).click();
  await page.locator('.m3in-write').click();
  await field.fill('Проверю даты');
  await page.locator('.m3in-check').click();
  await expect(next).toContainText('№9');
  await next.click();
  await page.locator('.m3in-write').click();
  await field.fill('Уточняю');
  await page.locator('.m3in-check').click();
  await expect(next).toContainText('Вернуться · Мария · Telegram · №7',{timeout:1300});
  await next.click();
  await expect(field).toHaveValue('Запрошу время вылета');
  await expect(page.locator('.m3in-question')).toHaveText('Версия 4');
  await expect(page.locator('.m3in-warning')).toContainText('Сверьте');
  expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([2,7]);
  await page.locator('.m3in-check').click();
  await expect(next).toBeHidden();
  expect(calls.map(([a,id])=>id??a)).toEqual(['session','inbox',7,8,9,7]);
  expect(errors).toEqual([]);
});

for(const [width,followUp] of [
  [390,[]],
  [1160,[['system','Служебное событие']]],
  [390,[['system','Служебное событие'],['customer','А когда вылет?']]]
]) {
  base('Manager3 Ideas keeps only the admitted draft for review after an outgoing message at '+width+' with '+followUp.length+' later turns',async({page})=>{
    const {calls,errors,rows,conversations}=await switchInbox(page,width,true,true,followUp);
    const field=page.locator('.m3in-compose textarea');
    await page.locator('.m3in-write').click();
    await field.fill('Проверю ответ');
    await field.evaluate(el=>el.setSelectionRange(1,4));
    await page.getByText('К диалогу',{exact:true}).click();
    for(const row of conversations) Object.assign(row,{next_action:'review',last_preview_text:'Уже ответили'});
    conversations[1].next_action='task';
    await page.locator(width===390?'.m3in-back':'.m3in-refresh').click();
    await expect(rows.locator('.m3in-action')).toHaveText(['Проверить задачу','Сверить черновик'],{timeout:1700});
    await expect(rows.last()).toContainText('№7');
    await expect(rows.last()).not.toContainText('Проверю ответ');
    await expect(rows.last().locator('.m3in-sample')).toHaveCount(0);
    await rows.last().click();
    await expect(field).toHaveValue('Проверю ответ');
    const context=page.locator('.m3in-compose .m3in-question');
    if(followUp.at(-1)?.[0]==='customer') {
      await expect(context).toHaveText('А когда вылет?');
      await expect(page.locator('.m3in-compose .m3in-quote')).toHaveCount(0);
    } else {
      await expect(context).toContainText('Менеджер уже ответил',{timeout:1200});
      await expect(page.locator('.m3in-compose .m3in-quote')).toHaveText('Версия 2');
    }
    expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([1,4]);
    await expect(page.locator('.m3in-answer')).toBeHidden();
    await field.fill('');
    await page.getByText('К диалогу',{exact:true}).click();
    if(width===390) await page.locator('.m3in-switch').click();
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText('№8');
    expect(calls.map(([a,id])=>id??a)).toEqual(['session','inbox',7,'inbox',7]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas keeps an interrupted due task first and cannot restore it when access is lost',async({page})=>{
  const {rows,conversations,errors}=await switchInbox(page,390,true,true);
  const field=page.locator('.m3in-compose textarea');
  await page.locator('.m3in-write').click();
  await field.fill('Личный черновик');
  await page.getByText('К диалогу',{exact:true}).click();
  conversations[0].next_action='task';
  await page.locator('.m3in-back').click();
  await expect(rows.first()).toContainText('Проверить задачу');
  await rows.nth(1).click();
  await page.locator('.m3in-write').click();
  await field.fill('Другой ответ');
  await page.locator('.m3in-check').click();
  const next=page.locator('.m3in-next');
  await expect(next).toContainText('Вернуться · Мария · Telegram · №7');
  let requested;
  await page.route('**/manager/manager3-read.php',route=>{
    requested=route.request().postDataJSON().conversation_id;
    return route.fulfill({status:403,headers:{'Cache-Control':'no-store'},json:{ok:false}});
  });
  await next.click();
  await expect(rows).toHaveCount(0);
  expect(requested).toBe(7);
  await expect(field).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText('Личный черновик');
  expect(errors).toEqual([]);
});

for(const outcome of ['updated','denied','list']){
  base('Manager3 Ideas rechecks the conversation from the editor '+outcome,async({page})=>{
    const inbox={conversations:[{id:7,channel:'telegram',display_name:'Гость',project_key:'anytour',
      next_action:'reply',last_preview_text:'Когда вылет?'}]};
    let release;
    const gate=new Promise(done=>release=done);
    const {calls,errors}=await openCoreChat(page,gate,{inbox,size:3,question:'Когда вылет?',nextQuestion:'А если позже?'});
    await page.setViewportSize({width:outcome==='list'?1160:390,height:740});
    const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea');
    const manual='Проверю время и напишу.';
    try{
      await page.locator('.m3in-write').click();
      await field.fill(manual);
      await field.evaluate(el=>el.setSelectionRange(2,8,'backward'));
      await dialog.locator('.m3in-check').click();
      await expect(dialog.locator('.m3in-answer')).toHaveText(manual);
    }finally{release()}
    await expect(dialog.locator('.m3in-warning')).toContainText('Диалог изменился');
    await expect(dialog.locator('.m3in-check')).toBeDisabled();
    const recheck=dialog.getByRole('button',{name:'Обновить переписку',exact:true});
    await expect(recheck).toBeVisible({timeout:1200});
    const requests=[];
    let complete;
    const pending=new Promise(done=>complete=done);
    await page.route('**/manager/manager3-read.php',async route=>{
      const req=route.request().postDataJSON();
      if(req.action==='inbox')return route.fallback();
      requests.push([req.action,req.conversation_id]);
      if(outcome==='list')await pending;
      const headers={'Cache-Control':'no-store'};
      if(outcome==='denied') return route.fulfill({status:403,headers,json:{ok:false}});
      return route.fulfill({headers,json:{ok:true,viewer_id:2,conversation:inbox.conversations[0],
        current_source_id:4,ghost_audit:{state:'ready',viewer_id:2,conversation_id:7,latest_message_id:4,last_tourist_message_id:4,
          draft:'Уточню время прилёта.',expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')},
        history:{mode:'latest',has_more:false},messages:[{id:4,conversation_id:7,sender_type:'customer',
          text:'Уже определились. А во сколько прилёт?',created_at:'2025-01-01T10:00:00Z'}]}});
    });
    await recheck.evaluate(button=>{button.click();button.click()});
    if(outcome==='list'){
      try{
        await expect.poll(()=>requests.length).toBe(1);
        await page.locator('.m3in-refresh').click();
        await expect.poll(()=>calls.length).toBe(5);
        await expect(page.locator('.m3in-refresh')).toBeEnabled();
        await expect(page.locator('.m3in-row')).toHaveClass(/m3in-has-draft/);
        await expect(dialog).toHaveCount(0);
        await expect(page.locator('.m3in-bubble')).toHaveCount(0);
      }finally{complete()}
    }else if(outcome==='denied'){
      await expect(page.locator('.m3in-row')).toHaveCount(0);
      await expect(dialog).toHaveCount(0);
      await expect(page.locator('body')).not.toContainText(manual);
    }else{
      await expect(dialog.locator('.m3in-question')).toHaveText('Уже определились. А во сколько прилёт?');
      await expect(field).toHaveValue(manual);
      expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd,el.selectionDirection])).toEqual([2,8,'backward']);
      await expect(dialog.locator('.m3in-answer')).toBeHidden();
      await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
      await expect(recheck).toBeHidden();
      await expect(dialog.locator('.m3in-idea')).toContainText('Уточню время прилёта.');
      await expect(dialog.getByText('Вставить Ghost')).toBeHidden();
      await dialog.locator('.m3in-check').click();
      await expect(dialog.locator('.m3in-answer')).toHaveText(manual);
    }
    const expected=['session','inbox','conversation','conversation'];
    if(outcome==='list')expected.push('inbox');
    expect(calls.map(c=>c[0])).toEqual(expected);
    expect(requests).toEqual([['conversation',7]]);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas checks all unanswered turns directly from a draft after Ghost is ready',async({page})=>{
  const {calls,errors}=await openCoreChat(page,null,{size:1,question:'Когда вылет?',draft:'Уточню вылет.'});
  await page.setViewportSize({width:390,height:740});
  await expect(page.locator('.m3in-ghost')).toContainText('Уточню вылет.');
  await page.locator('.m3in-write').click();
  const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea');
  await field.fill('Я уточню время.');
  await field.evaluate(node=>node.setSelectionRange(2,8,'backward'));
  await dialog.locator('.m3in-check').click();
  const requests=[];
  await page.route('**/manager/manager3-read.php',async route=>{
    const req=route.request().postDataJSON();
    requests.push([req.action,req.conversation_id]);
    const messages=[
      {text:'Уже обсуждали'}, {sender_type:'manager',text:'Уточняю'},
      {text:'На пятницу'}, {service_action:{type:'callback',label:'Кнопка'}},
      {text:'Из Казани'}, {text:'А во сколько прилёт?'}
    ].map((m,i)=>({id:i+1,conversation_id:7,sender_type:'customer',created_at:'2025-01-01T10:00:00Z',...m}));
    await route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,
      conversation:{id:7,channel:'telegram',project_key:'anytour',display_name:'Гость'},
      history:{mode:'latest',has_more:false},messages}});
  });
  await dialog.getByRole('button',{name:'Проверить новые сообщения'}).evaluate(node=>{node.click();node.click()});
  await expect(dialog.locator('.m3in-context')).toHaveText('На пятницу\nИз Казани');
  await expect(dialog.locator('.m3in-question')).toHaveText('А во сколько прилёт?');
  await expect(dialog.locator('.m3in-idea')).toBeHidden();
  await expect(dialog.locator('.m3in-answer')).toBeHidden();
  await expect(field).toHaveValue('Я уточню время.');
  expect(await field.evaluate(node=>[node.selectionStart,node.selectionEnd,node.selectionDirection])).toEqual([2,8,'backward']);
  expect(calls.map(([a,id])=>id??a)).toEqual(['session','inbox',7,7]);
  expect(requests).toEqual([['conversation',7]]);
  expect(errors).toEqual([]);
});

base('Manager3 Ideas resumes a previously previewed reply when a new question arrived',async({page})=>{
  const {calls,errors,change,rows}=await switchInbox(page,390,true,true);
  const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea'),next=dialog.locator('.m3in-next');
  await page.locator('.m3in-write').click();
  await field.fill('Уточню вылет');
  await dialog.locator('.m3in-check').click();
  await dialog.getByRole('button',{name:'Проверить новые сообщения'}).click();
  await expect(dialog.locator('.m3in-question')).toHaveText('Версия 2');
  await dialog.getByText('К диалогу',{exact:true}).click();
  await change.click();
  await rows.filter({hasText:'№8'}).click();
  for(const id of [8,9]){
    await page.locator('.m3in-write').click();
    await field.fill('Ответ '+id);
    await dialog.locator('.m3in-check').click();
    await expect(next).toContainText(id===8?'№9':'Вернуться · Мария · Telegram · №7');
    await next.click();
  }
  await expect(field).toHaveValue('Уточню вылет');
  await expect(dialog.locator('.m3in-question')).toHaveText('Версия 5');
  await dialog.locator('.m3in-check').click();
  await expect(next).toBeHidden();
  expect(calls.map(([a,id])=>id??a)).toEqual(['session','inbox',7,7,8,9,7]);
  expect(errors).toEqual([]);
});

for(const width of [320,1160]){
  base('Manager3 Ideas goes straight from the queue to two separate answers at '+width,async({page})=>{
    const conversations=[7,8].map(id=>({id,channel:'telegram',project_key:'anytour',display_name:'Гость',
      last_preview_text:'Вопрос '+id,next_action:'reply'}));
    const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations}});
    await page.setViewportSize({width,height:740});
    const requests=[];
    await page.route('**/manager/manager3-read.php',route=>{
      const {action,conversation_id:id}=route.request().postDataJSON();
      requests.push([action,id]);
      const conversation=conversations.find(person=>person.id===id);
      return route.fulfill({headers:{'Cache-Control':'no-store'},json:{
        ok:true,viewer_id:2,conversation,current_source_id:1,history:{mode:'latest',has_more:false},
        messages:[{id:1,conversation_id:id,sender_type:'customer',text:'Вопрос '+id,created_at:'2025-01-01T10:00:00Z'}],
        ghost_audit:{state:'ready',draft:'Подсказка '+id,viewer_id:2,conversation_id:id,latest_message_id:1,
          last_tourist_message_id:1,expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}
      }});
    });
    const entries=page.locator('.m3in-entry .m3in-reply');
    await expect(entries).toHaveCount(2);
    await expect(entries.first()).toBeInViewport();
    await expect(entries.first()).toHaveAccessibleName(/№7/);
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth)).toBe(true);
    if(width===320)await entries.first().click();
    else await page.locator('.m3in-first .m3in-reply').press('Enter');
    const editor=page.locator('.m3in-compose'),field=editor.locator('textarea');
    await expect(editor.locator('.m3in-question')).toHaveText('Вопрос 7');
    await expect(field).toHaveValue('');
    await editor.getByRole('button',{name:'Вставить Ghost'}).click();
    await expect(field).toHaveValue('Подсказка 7');
    await field.fill('Мой ответ первому');
    await field.evaluate(el=>el.setSelectionRange(2,8,'backward'));
    await editor.locator('.m3in-check').click();
    await expect(editor.locator('.m3in-next')).toContainText('№8');
    await editor.locator('.m3in-next').click();
    await expect(editor.locator('.m3in-question')).toHaveText('Вопрос 8');
    await expect(editor.locator('.m3in-idea')).toHaveText('Подсказка 8');
    await expect(field).toHaveValue('');
    await editor.getByText('К диалогу',{exact:true}).click();
    if(width===320)await page.getByRole('button',{name:'Сменить диалог'}).click();
    await entries.first().click();
    await expect(field).toHaveValue('Мой ответ первому');
    expect(await field.evaluate(el=>[el.selectionStart,el.selectionEnd,el.selectionDirection])).toEqual([2,8,'backward']);
    expect(requests).toEqual([['conversation',7],['conversation',8],['conversation',7]]);
    expect(calls.map(c=>c[0])).toEqual(['session','inbox']);
    expect(errors).toEqual([]);
  });
}

base('Manager3 Ideas stops the direct reply sequence when a colleague answered',async({page})=>{
  const {calls,errors,rows,conversations}=await switchInbox(page,1160,true,true);
  const action=page.locator('.m3in-entry .m3in-reply').nth(1);
  conversations[1].next_action='review';
  await action.evaluate(button=>{button.click();button.click()});
  await expect(page.locator('.m3in-bubble p')).toHaveText('Версия 2');
  await expect(page.locator('.m3in-compose')).toHaveCount(0);
  await rows.last().click();
  await expect(page.locator('.m3in-bubble p')).toHaveText('Версия 3');
  await expect(page.locator('.m3in-compose')).toHaveCount(0);
  expect(calls.map(([a,id])=>id??a)).toEqual(['session','inbox',7,8,9]);
  expect(errors).toEqual([]);
});

for(const outcome of ['accepted','answered','expired']){
  base('Manager3 Ideas continues after unedited Ghost · '+outcome,async({page})=>{
    const conversations=[7,8,9].map(id=>({id,channel:'telegram',project_key:'anytour',
      display_name:'Гость',next_action:'reply',last_preview_text:'Вопрос '+id}));
    const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations}});
    await page.setViewportSize({width:390,height:740});
    const reads=[];
    await page.route('**/manager/manager3-read.php',route=>{
      const {action,conversation_id:id}=route.request().postDataJSON();
      reads.push([action,id]);
      const conversation=conversations.find(row=>row.id===id);
      const answered=outcome==='answered' && id===8;
      return route.fulfill({headers:{'Cache-Control':'no-store'},json:{
        ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},
        messages:[{id:1,conversation_id:id,sender_type:answered?'manager':'customer',
          text:answered?'Ответ коллеги':'Вопрос '+id,created_at:'2025-01-01T10:00:00Z'}],
        ...(!answered && {current_source_id:1,ghost_audit:{state:'ready',viewer_id:2,conversation_id:id,
          latest_message_id:1,last_tourist_message_id:1,draft:'Идея '+id+' v'+reads.length,
          expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' ')}})
      }});
    });
    const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea');
    const next=dialog.locator('.m3in-next'),start=page.locator('.m3in-entry .m3in-reply').first();
    await start.click();
    for(const id of [7,8,9]){
      if(id===8 && outcome==='answered'){
        await expect(page.locator('.m3in-bubble p')).toHaveText('Ответ коллеги');
        await expect(dialog).toHaveCount(0);
        await expect(page.locator('.m3in-continue')).toContainText('№9');
        expect(reads).toHaveLength(2);
        await page.locator('.m3in-continue').click();
        continue;
      }
      await expect(dialog.locator('.m3in-question')).toHaveText('Вопрос '+id);
      await expect(field).toHaveValue('');
      await dialog.getByText('Вставить Ghost',{exact:true}).click();
      await dialog.locator('.m3in-check').click();
      await expect(dialog.locator('.m3in-answer')).toHaveText('Идея '+id+' v'+(id-6));
      if(id===9)break;
      await expect(next).toContainText('№'+(id+1));
      if(outcome==='expired'){
        await next.evaluate(button=>{
          const now=Date.now;
          Date.now=()=>now()+70000;
          try{button.click()}finally{Date.now=now}
        });
        await expect(field).toHaveValue('');
        await expect(next).toBeHidden();
        expect(reads).toEqual([['conversation',7]]);
        expect(errors).toEqual([]);
        return;
      }
      await next.evaluate(button=>{button.click();button.click()});
    }
    await expect(next).toBeHidden();
    await expect(page.locator('.m3in-has-draft')).toHaveCount(0);
    await dialog.getByText('К диалогу',{exact:true}).click();
    await page.getByRole('button',{name:'Сменить диалог'}).click();
    await start.click();
    await expect(dialog.locator('.m3in-idea')).toHaveText('Идея 7 v4');
    await expect(field).toHaveValue('');
    expect(reads).toEqual([7,8,9,7].map(id=>['conversation',id]));
    expect(calls.map(c=>c[0])).toEqual(['session','inbox']);
    expect(errors).toEqual([]);
  });
}

for(const change of ['same','repeat','reaction','task']){
  base('Manager3 Ideas revisits a prepared reply on a fresh inbox · '+change,async({page})=>{
    const conversations=[9,8,7].map(id=>({id,channel:'telegram',project_key:'anytour',
      display_name:'Гость',next_action:'reply',last_preview_text:'Когда вылет?',latest_message_id:20}));
    const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations}});
    await page.setViewportSize({width:390,height:740});
    const reads=[];
    await page.route('**/manager/manager3-read.php',route=>{
      const {action,conversation_id:id}=route.request().postDataJSON();
      if(action==='inbox')return route.fallback();
      reads.push([action,id]);
      const conversation=conversations.find(row=>row.id===id);
      const first={id:20,conversation_id:id,sender_type:'customer',text:'Когда вылет?',created_at:'2025-01-01T10:00:00Z'};
      const added=change==='reaction'?{service_action:{type:'callback',label:'Нравится'}}:{};
      const messages=conversation.latest_message_id===20?[first]:[first,{...first,id:21,...added}];
      return route.fulfill({headers:{'Cache-Control':'no-store'},json:{ok:true,viewer_id:2,conversation,
        history:{mode:'latest',has_more:false},messages}});
    });
    const entry=id=>page.locator('.m3in-entry').filter({hasText:'№'+id});
    const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea');
    await entry(7).locator('.m3in-reply').click();
    await field.fill('Сверю расписание.');
    await field.evaluate(t=>t.setSelectionRange(2,7,'backward'));
    await dialog.locator('.m3in-check').click();
    await dialog.getByText('К диалогу',{exact:true}).click();
    if(change!=='same')conversations[2].latest_message_id=21;
    if(change==='reaction')Object.assign(conversations[2],{last_preview_text:'Нравится',reply_context:'Когда вылет?'});
    if(change==='task')conversations[0].next_action='task';
    await page.locator('.m3in-back').click();
    await expect(page.locator('.m3in-refresh')).toBeEnabled();
    const revisit=change==='repeat'||change==='reaction';
    await expect(page.locator('.m3in-row').first()).toContainText(revisit?'№7':'№9');
    await expect(page.locator('.m3in-list')).not.toContainText('Сверю расписание.');
    await entry(8).locator('.m3in-reply').click();
    await field.fill('Второй ответ');
    await dialog.locator('.m3in-check').click();
    const next=dialog.locator('.m3in-next');
    await expect(next).toContainText(revisit?'№7':'№9');
    expect(reads).toEqual([['conversation',7],['conversation',8]]);
    if(revisit){
      await expect(next).toContainText(change==='reaction'?'Новая реакция':'Новая реплика');
      await next.click();
      await expect(field).toHaveValue('Сверю расписание.');
      expect(await field.evaluate(t=>[t.selectionStart,t.selectionEnd,t.selectionDirection])).toEqual([2,7,'backward']);
      await expect(dialog.locator('.m3in-answer')).toBeHidden();
      await expect(dialog.locator('.m3in-warning')).toContainText('Сверьте');
      await dialog.locator('.m3in-check').click();
      await expect(next).toContainText('№9');
      expect(reads[2]).toEqual(['conversation',7]);
    }
    expect(calls.map(([action])=>action)).toEqual(['session','inbox','inbox']);
    expect(errors).toEqual([]);
  });
}

for(const outcome of ['next','denied']){
  base('Manager3 Ideas follows due tasks into the next answer · '+outcome,async({page})=>{
    const conversations=[7,8,9].map(id=>({id,channel:'telegram',project_key:'anytour',display_name:'Гость',
      next_action:id===9?'reply':'task',last_preview_text:id===7?'Нравится':id===8?'Уже ответил':'Когда вылет?',
      ...(id!==9 && {task_due_at:id===7?'2026-10-19T07:10:00Z':'2026-10-19T08:20:00Z'}),
      ...(id===7 && {latest_message_id:21,task_question:'Когда вылет?'})}));
    const {calls,errors}=await openCoreInbox(page,null,{inbox:{conversations}});
    await page.setViewportSize({width:390,height:740});
    const reads=[];
    await page.route('**/manager/manager3-read.php',route=>{
      const {action,conversation_id:id}=route.request().postDataJSON();
      if(action==='inbox')return route.fallback();
      reads.push([action,id]);
      const headers={'Cache-Control':'no-store'};
      if(id===9 && outcome==='denied')return route.fulfill({status:403,headers,json:{ok:false}});
      const conversation=conversations.find(row=>row.id===id);
      const first={id:20,conversation_id:id,created_at:'2026-10-19T07:00:00Z',sender_type:id===8?'manager':'customer',
        text:id===8?'Уже ответил':'Когда вылет?'};
      const messages=id===7?[first,{...first,id:21,text:'',service_action:{type:'callback',label:'Нравится'}}]:[first];
      return route.fulfill({headers,json:{ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},messages}});
    });
    const entry=id=>page.locator('.m3in-entry').filter({hasText:'№'+id});
    await expect(entry(7)).toContainText('10:10');
    await expect(entry(7)).toContainText('Когда вылет?');
    await expect(entry(8).locator('.m3in-reply')).toHaveCount(0);
    await entry(7).locator('.m3in-reply').click();
    const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea'),next=dialog.locator('.m3in-next');
    await expect(dialog).toContainText('Когда вылет?');
    await field.fill('Проверю вылет');
    await field.evaluate(t=>t.setSelectionRange(1,5,'backward'));
    await dialog.locator('.m3in-check').click();
    await expect(next).toContainText('№8');
    await next.click();
    await expect(dialog).toHaveCount(0);
    const onward=page.locator('.m3in-continue');
    await expect(onward).toContainText('№9');
    await onward.evaluate(t=>{t.click();t.click()});
    if(outcome==='denied'){
      await expect(page.locator('.m3in-row')).toHaveCount(0);
      await expect(field).toHaveCount(0);
    } else {
      await expect(field).toHaveValue('');
      await field.fill('Сверю даты');
      await dialog.locator('.m3in-check').click();
      await expect(next).toBeHidden();
      await dialog.getByText('К диалогу',{exact:true}).click();
      await page.locator('.m3in-back').click();
      await expect(page.locator('.m3in-refresh')).toBeEnabled();
      await expect(entry(8)).toContainText('11:20');
      await entry(7).locator('.m3in-reply').click();
      await expect(field).toHaveValue('Проверю вылет');
      expect(await field.evaluate(t=>[t.selectionStart,t.selectionEnd,t.selectionDirection])).toEqual([1,5,'backward']);
      await dialog.locator('.m3in-check').click();
      await expect(next).toContainText('№8');
    }
    expect(reads).toEqual((outcome==='denied'?[7,8,9]:[7,8,9,7]).map(id=>['conversation',id]));
    expect(calls.map(([action])=>action)).toEqual(outcome==='denied'?['session','inbox']:['session','inbox','inbox']);
    expect(errors).toEqual([]);
  });
}
