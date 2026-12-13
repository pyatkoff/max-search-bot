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
      await expect(page.getByRole('heading',{name:'Александр · Telegram'})).toBeVisible();
      await expect(page.getByRole('button',{name:'В черновик'})).toBeInViewport({ratio:1});
      await expect(page.getByRole('heading',{name:'Пока нет идей'})).toBeHidden();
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

const thread = (page, id) => page.locator(`[data-demo-thread="${id}"]`);
const back = (page) => page.getByRole('button', {name:'Вернуться к диалогам'});
const selection = (editor) => editor.evaluate(({selectionStart, selectionEnd, selectionDirection}) =>
  ({selectionStart, selectionEnd, selectionDirection}));
const replyButtons = page => page.locator('.m3-messages [data-m3-reply]');
const questionOptions=page=>page.getByRole('button',{name:'Добавить вопрос и варианты',exact:true});
for(const source of ['Ideas','ghost text']){
  test('Manager3 native undo and redo isolate '+source+' in the current draft',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const other='Другой черновик';
    const draft=source==='Ideas'?'Добрый день!':'';
    const hint='Из какого города планируете вылет?';
    const full=draft?draft+'\n'+hint:hint;
    await editor.focus();
    await page.keyboard.insertText(other);
    await thread(page,1).click();
    await replyButtons(page).last().click();
    const insert=page.getByRole('button',{name:'Вставить',exact:true});
    if(draft){
      await page.keyboard.insertText(draft);
      await editor.evaluate(e=>e.select());
      await page.getByRole('button',{name:'Идеи',exact:true}).click();
      await page.getByRole('button',{name:'Добавить в конец черновика'}).click();
    }else await insert.click();
    await expect(editor).toHaveValue(full);
    await page.keyboard.insertText(' Спасибо!');
    await page.keyboard.press('Control+z');
    expect(await editor.inputValue()).toBe(full);
    await page.keyboard.press('Control+z');
    expect(await editor.inputValue()).toBe(draft);
    if(!draft){
      await expect(insert).toBeVisible();
      await expect(thread(page,1)).not.toContainText('Черновик');
    }
    await page.keyboard.press('Control+Shift+z');
    expect(await editor.inputValue()).toBe(full);
    await expect(thread(page,1)).toContainText('Черновик');
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Спасибо, посмотрим варианты.');
    await thread(page,0).click();
    await expect(editor).toHaveValue(other);
    await editor.press('Control+z');
    expect(await editor.inputValue()).toBe(other);
    await editor.press('Control+Shift+z');
    expect(await editor.inputValue()).toBe(other);
    await thread(page,1).click();
    await expect(editor).toHaveValue(full);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 pagehide clears native draft history before BFCache readmission',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  await page.getByRole('button',{name:'Вставить',exact:true}).click();
  await editor.press('Control+z');
  expect(await editor.inputValue()).toBe('');
  await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));
  await editor.press('Control+Shift+z');
  expect(await editor.inputValue()).toBe('');
  const load=page.waitForEvent('load');
  await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})));
  await load;
  await expect(page).toHaveURL(m3Server.origin+entry);
  expect(m3Server.navigations).toEqual([entry,protectedPath,protectedPath]);
  await expect(editor).toHaveValue('');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 Ideas appends once to the matching draft without replacing a selection',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const hint='Из какого города планируете вылет?';
  const draft='Добрый день!\nУточню детали.';
  const full=draft+'\n'+hint;
  await editor.fill('Другой черновик');
  await thread(page,1).click();
  await replyButtons(page).last().click();
  await page.locator('#m3-editor-size').click();
  await editor.fill(draft);
  await editor.evaluate(e=>e.setSelectionRange(0,10,'backward'));
  await ideas.click();
  await expect(page.getByText(hint,{exact:true})).toBeVisible();
  await expect(page.locator('.m3-ideas')).not.toContainText('Уточню детали.');
  await page.getByRole('button',{name:'Добавить в конец черновика'}).press('Enter');
  await expect(editor).toBeFocused();
  await expect(editor).toHaveValue(full);
  expect(await selection(editor)).toMatchObject({selectionStart:full.length,selectionEnd:full.length});
  await expect(page.locator('#m3-editor-size')).toHaveAttribute('aria-expanded','true');
  await expect(page.locator('#m3-reply-excerpt')).toHaveText('Спасибо, посмотрим варианты.');
  await page.keyboard.insertText(' Спасибо!');
  await ideas.click();
  await page.getByRole('button',{name:'Открыть черновик'}).click();
  await expect(editor).toHaveValue(full+' Спасибо!');
  await thread(page,0).click();
  await expect(editor).toHaveValue('Другой черновик');
  const limit=await editor.evaluate(e=>e.maxLength);
  // Restore the saved caret before asking the browser to select and replace all text.
  await editor.focus();
  await editor.fill('я'.repeat(limit));
  await ideas.click();
  await expect(page.locator('.m3-ideas')).toContainText('Не хватает места');
  await page.getByRole('button',{name:'Открыть черновик'}).click();
  await expect(editor).toHaveValue('я'.repeat(limit));
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 demo options append only new choices to the quoted draft',async({page,m3Server},testInfo)=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const choices=page.getByRole('group',{name:'Варианты отдыха · демо'});
  const add=choices.getByRole('button',{name:'Добавить выбранное'});
  const beach=choices.getByRole('checkbox',{name:'Пляж с пологим входом в море'});
  const club=choices.getByRole('checkbox',{name:'Семейный отель с детским клубом'});
  const flat=choices.getByRole('checkbox',{name:'Апартаменты с кухней у пляжа'});
  const draft='Ирина, вы упоминали «Пляж с пологим входом в море». Что ещё важно?';
  const full=draft+'\n• Пляж с пологим входом в море\n• Апартаменты с кухней у пляжа';
  await replyButtons(page).last().click();
  const quote=await page.locator('#m3-reply-excerpt').innerText();
  await editor.fill(draft);
  await editor.evaluate(e=>e.setSelectionRange(0,5,'backward'));
  await ideas.click();
  await expect(add).toBeDisabled();
  await expect(questionOptions(page)).toBeHidden();
  await beach.press('Space');
  await club.check();
  await flat.check();
  await club.uncheck();
  await expect(questionOptions(page)).toBeVisible();
  // A delayed click must not insert a different selection from the one offered.
  await flat.evaluate(input=>{input.checked=false});
  await questionOptions(page).press('Enter');
  await expect(choices).toBeVisible();
  await flat.check();
  await expect(editor).toHaveValue(draft);
  await testInfo.attach('demo-options',{body:await page.screenshot(),contentType:'image/png'});
  await add.press('Enter');
  await expect(editor).toBeFocused();
  await expect(editor).toHaveValue(full);
  await expect(page.locator('#m3-reply-excerpt')).toHaveText(quote);
  await editor.press('Control+z');
  await expect(editor).toHaveValue(draft);
  await editor.press('Control+Shift+z');
  await expect(editor).toHaveValue(full);
  await ideas.click();
  await expect(add).toBeDisabled();
  await expect(choices).toContainText('Выбранное уже в черновике.');
  await expect(questionOptions(page)).toBeHidden();
  await club.check();
  await add.click();
  await expect(editor).toHaveValue(full+'\n• Семейный отель с детским клубом');
  await editor.press('Control+z');
  await ideas.click();
  await questionOptions(page).press('Enter');
  await expect(editor).toHaveValue(full+'\nСколько лет будет ребёнку на дату вылета?\n• Семейный отель с детским клубом');
  // Formatting an existing list is not a request to add the same items again.
  const edited='1) пляж с  пологим входом в море\n— АПАРТАМЕНТЫ\u00a0с кухней у пляжа.\n• Семейный отель с детским клубом на лето';
  await editor.fill(edited);
  await ideas.click();
  await expect(add).toHaveAccessibleDescription('Ирина · MAX · Добавим 1 из 3 • Семейный отель с детским клубом',{timeout:1000});
  await add.click();
  await expect(editor).toHaveValue(edited+'\n• Семейный отель с детским клубом',{timeout:1000});
  await ideas.click();
  await expect(add).toBeDisabled();
  await expect(questionOptions(page)).toBeHidden();
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await editor.press('Control+z');
  await expect(editor).toHaveValue(edited);
  await expect(page.locator('.m3-bubble')).toHaveCount(3);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 refreshes a stale options preview before adding the changed selection',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const add=page.getByRole('button',{name:'Добавить выбранное',exact:true});
  const beach=page.getByRole('checkbox',{name:'Пляж с пологим входом в море'});
  const club=page.getByRole('checkbox',{name:'Семейный отель с детским клубом'});
  await editor.fill('Личная заметка');
  await ideas.click();
  await beach.check();
  // A delayed change can replace the selection without changing the count.
  await beach.evaluate(e=>{e.checked=false});
  await club.evaluate(e=>{e.checked=true});
  await add.press('Enter');
  await expect(editor).toHaveValue('Личная заметка',{timeout:1000});
  await expect(add).toBeFocused();
  await expect(add).toHaveAccessibleDescription('Ирина · MAX · Выбрано 1 • Семейный отель с детским клубом');
  await add.press('Enter');
  await expect(editor).toHaveValue('Личная заметка\n• Семейный отель с детским клубом');
  await editor.press('Control+z');
  await expect(editor).toHaveValue('Личная заметка');
  await ideas.click();
  await beach.check();
  const flat=page.getByRole('checkbox',{name:'Апартаменты с кухней у пляжа'});
  await beach.evaluate(e=>{e.checked=false});
  await flat.evaluate(e=>{e.checked=true});
  await questionOptions(page).press('Enter');
  await expect(editor).toHaveValue('Личная заметка');
  await expect(add).toHaveAccessibleDescription('Ирина · MAX · Выбрано 2 • Семейный отель с детским клубом • Апартаменты с кухней у пляжа',{timeout:1000});
  await add.press('Enter');
  await expect(editor).toHaveValue('Личная заметка\n• Семейный отель с детским клубом\n• Апартаменты с кухней у пляжа');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [320,1024]){
  test('Manager3 lists only the number of uninserted ideas per chat at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:width===320?568:760});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
    const leave=async()=>{if(width===320)await back(page).click()};
    const row=thread(page,0);
    const next=thread(page,1);
    const beach='Пляж с пологим входом в море';
    const club='Семейный отель с детским клубом';
    const pending=page.locator('#m3-pending-0');
    await row.click();
    await ideas.click();
    await page.getByRole('checkbox',{name:beach}).check();
    await page.getByRole('checkbox',{name:club}).check();
    await dialogues.click();
    await leave();
    await expect(pending).toHaveText('Идеи · 2',{timeout:1000});
    await expect(pending).toBeInViewport({ratio:1});
    await expect(row).toHaveAccessibleDescription(/Идеи · 2/);
    await expect(row).not.toContainText(beach);
    await expect(next).not.toContainText('Идеи');
    await expect(page.getByRole('button',{name:'Черновики',exact:true})).toBeHidden();
    await next.click();
    await editor.fill('Отдельный текст');
    await leave();
    await page.locator('#m3-search').fill('пологим');
    await expect(row).toBeHidden();
    await page.locator('#m3-search').fill('');
    await row.click();
    const draft='1) пляж с  пологим входом в море.';
    await editor.fill(draft);
    await leave();
    await expect(pending).toHaveText('Идеи · 1');
    await expect(row).toContainText('Черновик');
    await expect(row).not.toContainText(club);
    await bounded(page);
    await testInfo.attach('pending-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await row.click();
    await ideas.click();
    await page.getByRole('button',{name:'Добавить выбранное'}).click();
    await expect(editor).toHaveValue(draft+'\n• '+club);
    await expect(pending).toBeHidden();
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    await leave();
    await expect(pending).toBeVisible();
    await expect(pending).toHaveText('Идеи · 1');
    await row.click();
    await ideas.click();
    await page.getByRole('checkbox',{name:club}).uncheck();
    await dialogues.click();
    await leave();
    await expect(pending).toHaveText('');
    await row.click();
    await editor.focus();
    await editor.press('Control+a');
    await editor.press('Backspace');
    await expect(editor).toHaveValue('');
    await leave();
    await expect(pending).toBeVisible();
    await row.click();
    await editor.evaluate((e,text)=>{
      e.dispatchEvent(new CompositionEvent('compositionstart'));
      e.value=text;
      e.dispatchEvent(new InputEvent('input',{isComposing:true,bubbles:true}));
    },beach);
    await expect(pending).toHaveText('Идеи · 1');
    await editor.dispatchEvent('compositionend');
    await expect(pending).toHaveText('');
    await editor.fill('Другой вариант');
    await expect(pending).toHaveText('Идеи · 1');
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(pending).toHaveText('');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

for(const width of [320,1024]){
  test.describe('Manager3 resume selection '+width,()=>{
    test.use({viewport:{width,height:width===320?568:760},hasTouch:width===320});
    test('keeps native undo through a preview and applies the recipient’s own question prefix',async({page,m3Server})=>{
      const {unexpected,errors}=await setup(page,m3Server);
      const editor=page.locator('#m3-demo-draft');
      const leave=async()=>{if(width===320)await back(page).click()};
      const badge=page.locator('#m3-pending-2');
      const target='Сколько минут';
      const original='Контекст Александра';
      await thread(page,2).click();
      await editor.fill(target);
      await page.getByRole('button',{name:'Идеи',exact:true}).click();
      await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
      await page.getByRole('button',{name:'Диалоги',exact:true}).click();
      await leave();
      await thread(page,1).click();
      await replyButtons(page).first().click();
      await page.keyboard.insertText(original);
      await expect(editor).toHaveValue(original);
      if(width===320){
        await thread(page,0).dispatchEvent('click');
        expect(await editor.inputValue()).toBe(original);
        await page.locator('#m3-search').dispatchEvent('keydown',{key:'Enter'});
        expect(await editor.inputValue()).toBe(original);
      }
      await leave();
      await badge.click();
      await expect(page.getByRole('heading',{name:'Елена · MAX'})).toBeVisible();
      await expect(page.getByRole('button',{name:'Дополнить вопрос',exact:true})).toBeVisible();
      // A delayed activation of a now-hidden row must not switch the source editor.
      await thread(page,0).dispatchEvent('click');
      expect(await editor.inputValue()).toBe(original);
      await editor.dispatchEvent('compositionstart');
      await expect(questionOptions(page)).toBeVisible();
      await questionOptions(page).dispatchEvent('click');
      await expect(page.getByRole('heading',{name:'Елена · MAX'})).toBeVisible();
      await editor.dispatchEvent('compositionend');
      await page.keyboard.press('Escape');
      await expect(badge).toBeFocused();
      if(width===320)await thread(page,1).click();
      await editor.press('Control+z');
      expect(await editor.inputValue()).toBe('');
      await editor.press('Control+Shift+z');
      expect(await editor.inputValue()).toBe(original);
      await leave();
      await badge.click();
      await questionOptions(page).click();
      await expect(editor).toHaveValue('Сколько минут готовы идти до пляжа?\n• Отель на первой линии');
      await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
      await editor.press('Control+z');
      expect(await editor.inputValue()).toBe(target);
      await editor.press('Control+z');
      expect(await editor.inputValue()).toBe(target);
      await leave();
      await thread(page,1).click();
      await expect(editor).toHaveValue(original);
      await expect(page.locator('#m3-reply-excerpt')).toHaveText('Добрый день! Хотим отдохнуть вдвоём в мае.');
      expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
    });
    test('returns from the ideas shortcut to the same results without changing recipients',async({page,m3Server},testInfo)=>{
      const {unexpected,errors}=await setup(page,m3Server);
      const editor=page.locator('#m3-demo-draft');
      const search=page.locator('#m3-search');
      const ideas=page.getByRole('button',{name:'Идеи',exact:true});
      const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
      const leave=async()=>{if(width===320)await back(page).click()};
      const original=thread(page,1);
      const other=thread(page,2);
      const badge=page.locator('#m3-pending-2');
      const option=page.getByRole('checkbox',{name:'Отель на первой линии'});
      await other.click();
      await editor.fill('Заметка Елены');
      await ideas.click();
      await option.check();
      await dialogues.click();
      await leave();
      await original.click();
      await replyButtons(page).first().click();
      await editor.fill('Текст Александра');
      await editor.evaluate(e=>e.setSelectionRange(1,5,'backward'));
      await leave();
      await page.getByRole('button',{name:'Черновики',exact:true}).click();
      await search.fill('Елена');
      await badge.click();
      await expect(option).toBeChecked();
      if(width===320)await dialogues.tap();
      else{
        await page.locator('.m3-menu summary').click();
        await page.keyboard.press('Escape');
        await expect(option).toBeVisible();
        await page.keyboard.press('Escape');
      }
      await expect(badge).toBeFocused({timeout:1000});
      await expect(badge).toBeInViewport({ratio:1});
      // The same held Escape now repeats over the newly focused list.
      await badge.dispatchEvent('keydown',{key:'Escape',repeat:true});
      await page.evaluate(()=>document.activeElement.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',repeat:true,bubbles:true})));
      await expect(search).toHaveValue('Елена',{timeout:1000});
      await expect(original).toBeHidden();
      await expect(original).toHaveAttribute('aria-pressed','true');
      await expect(editor).toHaveValue('Текст Александра');
      await expect(page.locator('#m3-reply-excerpt')).toHaveText('Добрый день! Хотим отдохнуть вдвоём в мае.');
      await expect(page.locator('.m3-draft-filter')).toHaveAttribute('aria-pressed','true');
      await bounded(page);
      await testInfo.attach('return-'+width,{body:await page.screenshot(),contentType:'image/png'});
      await badge.press('Enter');
      await option.uncheck();
      await dialogues.click();
      await expect(other).toBeFocused();
      await expect(badge).toBeHidden();
      await search.fill('Александр');
      await search.press('Enter');
      await editor.focus();
      expect(await selection(editor)).toEqual({selectionStart:1,selectionEnd:5,selectionDirection:'backward'});
      await leave();
      await search.fill('Елена');
      await search.press('Enter');
      await expect(editor).toHaveValue('Заметка Елены');
      expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
    });
    test('reopens the filtered recipient’s ideas without inserting or losing the other draft',async({page,m3Server},testInfo)=>{
      const {unexpected,errors}=await setup(page,m3Server);
      const editor=page.locator('#m3-demo-draft');
      const search=page.locator('#m3-search');
      const ideas=page.getByRole('button',{name:'Идеи',exact:true});
      const leave=async()=>{if(width===320)await back(page).click()};
      const resume=page.getByRole('button',{name:'Идеи · 1 — Елена · MAX',exact:true});
      await thread(page,2).click();
      await editor.fill('Для Елены');
      await ideas.click();
      await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
      await page.getByRole('button',{name:'Диалоги',exact:true}).click();
      await replyButtons(page).first().click();
      await leave();
      await expect(resume).toBeVisible({timeout:1000});
      await thread(page,1).click();
      await editor.fill('Для Александра');
      if(width===320){
        await expect(resume).toBeHidden();
        await page.locator('#m3-pending-2').dispatchEvent('click');
        await expect(editor).toHaveValue('Для Александра',{timeout:1000});
        await expect(editor).toBeVisible();
      }
      await leave();
      await search.fill('Александр');
      await expect(resume).toBeHidden();
      await page.locator('#m3-pending-2').dispatchEvent('click');
      await expect(search).toBeVisible();
      await expect(editor).toHaveValue('Для Александра');
      await search.fill('Елена');
      await expect(resume).toBeInViewport({ratio:1});
      expect((await resume.boundingBox()).height).toBeGreaterThanOrEqual(44);
      await bounded(page);
      await testInfo.attach('resume-'+width,{body:await page.screenshot(),contentType:'image/png'});
      if(width===320)await resume.tap();
      else{
        await thread(page,2).focus();
        await page.keyboard.press('Tab');
        await expect(resume).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(search).toBeFocused();
        await page.keyboard.press('ArrowDown');
        await page.keyboard.press('Tab');
        await expect(resume).toBeFocused();
        await page.keyboard.press('Enter');
      }
      await expect(page.getByRole('group',{name:'Варианты отдыха · демо'})).toBeFocused();
      await expect(page.getByRole('heading',{name:'Елена · MAX'})).toBeVisible();
      await expect(page.locator('#m3-idea-question')).toBeHidden();
      // Preview leaves the source editor untouched until the explicit insertion.
      await expect(editor).toHaveValue('Для Александра');
      await page.getByRole('button',{name:'Добавить выбранное'}).click();
      await expect(editor).toHaveValue('Для Елены\n• Отель на первой линии');
      await expect(page.locator('#m3-reply-excerpt')).toHaveText('Нам понравился первый вариант.');
      await leave();
      await expect(search).toHaveValue('Елена');
      await expect(resume).toBeHidden();
      await search.fill('Александр');
      await search.press('Enter');
      await expect(editor).toHaveValue('Для Александра');
      expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
    });
  });
}

test('Manager3 early quote keeps the started options editable without the latest question',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
  const editor=page.locator('#m3-demo-draft');
  const option=page.getByRole('checkbox',{name:'Пляж с пологим входом в море'});
  const add=page.getByRole('button',{name:'Добавить выбранное'});
  await ideas.click();
  await option.check();
  await dialogues.click();
  await replyButtons(page).nth(1).click();
  await ideas.click();
  await expect(option).toBeChecked();
  await expect(page.locator('#m3-idea-question')).toBeHidden();
  await expect(page.locator('.m3-idea > button')).toBeHidden();
  await expect(questionOptions(page)).toBeHidden();
  await page.locator('.m3-add-both').dispatchEvent('click');
  await page.locator('.m3-idea > button').dispatchEvent('click');
  await expect(option).toBeVisible();
  await expect(editor).toHaveValue('');
  await option.press('Space');
  await expect(option).toBeFocused();
  await expect(add).toBeDisabled();
  await editor.dispatchEvent('input');
  await expect(option).toBeFocused();
  await option.press('Space');
  await expect(add).toBeEnabled();
  await editor.dispatchEvent('compositionstart');
  await expect(add).toBeHidden();
  await editor.dispatchEvent('compositionend');
  await expect(option).toBeChecked();
  await dialogues.click();
  await expect(editor).toHaveValue('');
  await replyButtons(page).last().click();
  await ideas.click();
  await expect(page.locator('#m3-idea-question')).toBeVisible();
  await expect(page.getByRole('button',{name:'В черновик',exact:true})).toBeVisible();
  await expect(option).toBeChecked();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 options return to the draft when only the question would fit',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const edit=page.getByRole('button',{name:'Редактировать черновик'});
  const add=page.getByRole('button',{name:'Добавить выбранное'});
  const open=page.getByRole('button',{name:'Открыть черновик'});
  const [limit,hint]=await editor.evaluate(e=>[e.maxLength,e.placeholder]);
  const text='я'.repeat(limit-hint.length-1);
  await editor.fill(text);
  await ideas.click();
  await expect(edit).toBeHidden();
  await page.getByRole('checkbox',{name:'Пляж с пологим входом в море'}).check();
  await expect(add).toBeEnabled();
  await expect(questionOptions(page)).toBeHidden();
  await expect(edit).toBeHidden();
  await page.getByRole('checkbox',{name:'Семейный отель с детским клубом'}).check();
  await expect(add).toBeDisabled();
  await expect(page.getByRole('button',{name:'Добавить в конец черновика'})).toBeVisible();
  await expect(edit).toHaveAccessibleDescription(/Ирина · MAX.*Не хватает места в черновике/);
  await editor.dispatchEvent('compositionstart');
  await editor.dispatchEvent('input',{isComposing:false});
  await expect(edit).toBeHidden();
  await editor.dispatchEvent('compositionend');
  await edit.press('Enter');
  await expect(editor).toBeFocused();
  await expect(editor).toHaveValue(text);
  await editor.fill('я'.repeat(limit));
  await ideas.click();
  await expect(open).toBeVisible();
  await expect(add).toBeDisabled();
  await expect(edit).toBeHidden();
  await open.click();
  await expect(editor).toHaveValue('я'.repeat(limit));
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test.describe('Manager3 Ideas on touch screens',()=>{
  test.use({viewport:{width:390,height:420},hasTouch:true,colorScheme:'dark'});
  test('fare recheck returns to the edited amount and preserves the undo history',async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width:320,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const check=page.getByRole('button',{name:'Сверить расчёт',exact:true});
    const jump=preview.getByRole('button',{name:'К фразе в черновике'});
    const first='Цена с багажом — 214 000 ₽.\n';
    const before=first+'До моря 300 метров.\n'.repeat(12);
    const last='14 июня дешевле на 5 000 ₽.';
    const fixed='12 июня дешевле на 1 000 ₽.';
    await thread(page,2).tap();
    await editor.fill(before+last);
    await expect(check).toBeHidden();
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await page.locator('#m3-fares summary').tap();
    await page.locator('#m3-bags').selectOption('shared');
    await preview.locator('summary').tap();
    await preview.getByRole('button',{name:'Следующая фраза'}).tap();
    await jump.tap();
    await expect(check).toBeVisible({timeout:1200});
    await editor.evaluate(el=>el.setSelectionRange(el.selectionStart,el.value.length));
    await page.keyboard.insertText(fixed);
    await expect(editor).toHaveValue(before+fixed);
    await expect.poll(()=>editor.evaluate(el=>el.scrollHeight-el.clientHeight-el.scrollTop),{timeout:1000}).toBeLessThanOrEqual(1);
    await expect(check).toBeInViewport({ratio:1});
    await expect(editor).toBeInViewport({ratio:1});
    await bounded(page);
    await testInfo.attach('return-fare',{body:await page.screenshot(),contentType:'image/png'});
    await check.tap();
    await expect(preview.locator('aside')).toContainText('12 июня дешевле на 1 000 ₽');
    await expect(preview.locator('mark[aria-current="true"]')).toHaveText(fixed);
    await expect(preview.locator('mark[aria-current="true"]')).toBeInViewport({ratio:1});
    await expect(preview.getByRole('status')).toHaveText('2 из 2');
    expect(await preview.locator('p').textContent()).toBe(before+fixed);
    await jump.tap();
    await editor.press('Control+z');
    await expect(editor).toHaveValue(before+last);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('fare recheck respects adjacent amounts, Enter repeats and a removed price',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const recheck=page.getByRole('button',{name:'Сверить расчёт',exact:true});
    const jump=preview.getByRole('button',{name:'К фразе в черновике'});
    const current=preview.locator('mark[aria-current="true"]');
    const repeat=async()=>{
      await recheck.focus();
      await page.keyboard.down('Enter');
      await page.keyboard.down('Enter');
      await page.keyboard.up('Enter');
    };
    await thread(page,2).tap();
    await editor.fill('214 000 ₽;209 000 ₽.');
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await preview.locator('summary').tap();
    await preview.getByRole('button',{name:'Следующая фраза'}).tap();
    await jump.tap();
    await recheck.tap();
    await expect(current).toHaveText('209 000 ₽.',{timeout:1200});
    await jump.tap();
    await editor.fill('214 000 ₽;215 000 ₽.\n');
    await repeat();
    await expect(current).toHaveText('215 000 ₽.',{timeout:1200});
    await jump.tap();
    await editor.fill('Есть песчаный пляж.');
    await repeat();
    await expect(preview).toBeHidden();
    await expect(preview.locator('p')).toBeEmpty();
    await expect(page.locator('#m3-fares output')).toBeVisible();
    await page.getByRole('button',{name:'Диалоги',exact:true}).tap();
    await expect(recheck).toBeHidden();
    await expect(editor).toHaveValue('Есть песчаный пляж.');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('fare recheck expires on late input, changed reply and thread switch',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const recheck=page.locator('#m3-recheck');
    const preview=page.locator('.m3-answer-preview');
    const visit=async()=>{
      await page.getByRole('button',{name:'Идеи',exact:true}).tap();
      await preview.locator('summary').tap();
      await preview.getByRole('button',{name:'К фразе в черновике'}).tap();
    };
    await thread(page,2).tap();
    await editor.fill('214 000 ₽.');
    await visit();
    await recheck.dispatchEvent('pointerdown');
    await editor.fill('Теперь 215 000 ₽.');
    await recheck.dispatchEvent('click');
    await expect(editor).toBeVisible();
    await expect(editor).toHaveValue('Теперь 215 000 ₽.');
    await replyButtons(page).first().tap();
    await expect(recheck).toBeHidden();
    await replyButtons(page).last().tap();
    await visit();
    await back(page).tap();
    await thread(page,0).tap();
    await expect(recheck).toBeHidden();
    await recheck.dispatchEvent('click');
    await expect(editor).toHaveValue('');
    await expect(editor).toBeVisible();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('jumps to the exact repeated price in the draft without inserting options or replacing text',async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width:320,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const jump=preview.getByRole('button',{name:'К фразе в черновике'});
    const price='14 июня — 209 000 ₽.';
    const start='✈️ Вылет утром. '+price+'\n'+'До моря пять минут.\n'.repeat(15);
    const text=start+price+'\n'+'Есть детский бассейн.\n'.repeat(15);
    await thread(page,2).tap();
    await editor.fill(text);
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
    await preview.locator('summary').tap();
    await preview.getByRole('button',{name:'Следующая фраза'}).tap();
    await expect(jump).toBeVisible({timeout:1200});
    await expect(jump).toBeInViewport({ratio:1});
    await expect(preview.getByRole('status')).toHaveText('2 из 2');
    await testInfo.attach('price-jump',{body:await page.screenshot(),contentType:'image/png'});
    await jump.tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(text);
    expect(await selection(editor)).toMatchObject({selectionStart:start.length,selectionEnd:start.length});
    expect(await editor.evaluate(el=>el.scrollTop>0&&el.scrollTop+el.clientHeight<el.scrollHeight)).toBe(true);
    await page.keyboard.type('X');
    await expect(editor).toHaveValue(start+'X'+text.slice(start.length));
    await editor.press('Control+z');
    await expect(editor).toHaveValue(text);
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await expect(page.getByRole('checkbox',{name:'Отель на первой линии'})).toBeChecked();
    await bounded(page);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('price jump from the list uses the saved recipient even with Enter held',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const target='У моря. 214 000 ₽.';
    const original='Мой другой черновик';
    await thread(page,2).tap();
    await editor.fill(target);
    await ideas.tap();
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
    await page.getByRole('button',{name:'Диалоги',exact:true}).tap();
    await back(page).tap();
    await thread(page,1).tap();
    await editor.fill(original);
    await editor.evaluate(el=>el.setSelectionRange(1,5,'backward'));
    await back(page).tap();
    await page.locator('#m3-pending-2').tap();
    await preview.locator('summary').tap();
    const jump=preview.getByRole('button',{name:'К фразе в черновике'});
    await jump.focus();
    await page.keyboard.down('Enter');
    await page.keyboard.down('Enter');
    await page.keyboard.up('Enter');
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(target,{timeout:1000});
    const at=target.indexOf('214');
    expect(await selection(editor)).toMatchObject({selectionStart:at,selectionEnd:at});
    await editor.press('Enter');
    await expect(editor).toHaveValue(target.slice(0,at)+'\n'+target.slice(at));
    await back(page).tap();
    await thread(page,1).tap();
    await expect(editor).toHaveValue(original);
    expect(await selection(editor)).toEqual({selectionStart:1,selectionEnd:5,selectionDirection:'backward'});
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('price jump ignores a press that outlives its draft or active phrase',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const jump=preview.getByRole('button',{name:'К фразе в черновике'});
    await thread(page,2).tap();
    await editor.fill('214 000 ₽. 209 000 ₽.');
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await preview.locator('summary').tap();
    await jump.dispatchEvent('pointerdown');
    await preview.getByRole('button',{name:'Следующая фраза'}).tap();
    await jump.dispatchEvent('click');
    await expect(preview.getByRole('status')).toHaveText('2 из 2');
    await jump.dispatchEvent('pointerdown');
    await editor.evaluate(el=>{
      el.value='Без доплаты. 215 000 ₽.';
      el.dispatchEvent(new InputEvent('input',{bubbles:true}));
    });
    await jump.dispatchEvent('click');
    await expect(preview.locator('mark')).toHaveText('215 000 ₽.');
    await expect(editor).toBeHidden();
    await jump.tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue('Без доплаты. 215 000 ₽.');
    expect(await selection(editor)).toMatchObject({selectionStart:13,selectionEnd:13});
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('keeps the selected price and navigation together when the available screen shrinks',async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width:390,height:670});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const current=preview.locator('mark[aria-current="true"]');
    const next=preview.getByRole('button',{name:'Следующая фраза'});
    const last='14 июня — 209 000 ₽.';
    const draft='12 июня — 214 000 ₽.\n'+'Пешком до пляжа 5 минут.\n'.repeat(15)+last;
    await thread(page,2).tap();
    await editor.fill(draft);
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await preview.locator('summary').tap();
    await next.tap();
    await expect(current).toHaveText(last);
    await expect(current).toBeInViewport({ratio:1});
    await page.setViewportSize({width:320,height:330});
    await expect(current).toBeInViewport({ratio:1,timeout:1500});
    await expect(next).toBeInViewport({ratio:1});
    await expect(preview.locator('aside')).toBeInViewport({ratio:1});
    await expect(preview.getByRole('status')).toHaveText('2 из 2');
    await bounded(page);
    // Expanding the viewport can clamp both scroll positions at the bottom.
    await page.setViewportSize({width:320,height:670});
    await expect(current).toBeInViewport({ratio:1});
    await page.setViewportSize({width:320,height:330});
    await expect(current).toBeInViewport({ratio:1,timeout:1200});
    await expect(next).toBeInViewport({ratio:1});
    await testInfo.attach('compact-price',{body:await page.screenshot(),contentType:'image/png'});
    await next.tap();
    await expect(current).toHaveText('12 июня — 214 000 ₽.');
    await expect(current).toBeInViewport({ratio:1});
    await page.setViewportSize({width:390,height:670});
    await expect(current).toBeInViewport({ratio:1});
    await page.getByRole('button',{name:'Диалоги',exact:true}).tap();
    await expect(editor).toHaveValue(draft);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('resizing respects a manager reading elsewhere in the draft or Ideas',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const preview=page.locator('.m3-answer-preview');
    const text=preview.locator('p');
    const pane=page.locator('.m3-ideas');
    const next=preview.getByRole('button',{name:'Следующая фраза'});
    const current=text.locator('mark[aria-current="true"]');
    const resize=async height=>{
      await page.setViewportSize({width:390,height});
      await page.evaluate(()=>new Promise(done=>requestAnimationFrame(()=>requestAnimationFrame(()=>done()))));
    };
    await thread(page,2).tap();
    await page.locator('#m3-demo-draft').fill('214 000 ₽.\n'+'У отеля есть пляж.\n'.repeat(20)+'209 000 ₽.');
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await preview.locator('summary').tap();
    await next.tap();
    await expect(current).toHaveText('209 000 ₽.');
    await text.evaluate(node=>node.scrollTop=0);
    await resize(350);
    await expect(current).not.toBeInViewport();
    expect(await text.evaluate(node=>node.scrollTop)).toBe(0);
    await next.tap();
    await expect(current).toHaveText('214 000 ₽.');
    await expect(current).toBeInViewport({ratio:1});
    await pane.evaluate(node=>node.scrollTop=0);
    await resize(320);
    expect(await pane.evaluate(node=>node.scrollTop)).toBe(0);
    await expect(current).not.toBeInViewport();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('steps through manual price comparisons across a long preview without retyping',async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width:320,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const chats=page.getByRole('button',{name:'Диалоги',exact:true});
    const preview=page.locator('.m3-answer-preview');
    const summary=preview.locator('summary');
    const text=preview.locator('p');
    const current=text.locator('mark[aria-current="true"]');
    const next=preview.getByRole('button',{name:'Следующая фраза'});
    const prev=preview.getByRole('button',{name:'Предыдущая фраза'});
    const count=preview.getByRole('status');
    const options=page.getByRole('checkbox',{name:'Отель на первой линии'});
    const fares=page.locator('#m3-fares');
    const first='12 июня — 214 тыс. ₽;';
    const second='14 июня — 209 000,50 руб.';
    const last='14-го дешевле на 5 000 ₽.';
    const draft=first+' '+second+'\n'+'До моря 300 метров.\n'.repeat(15)+last;
    await thread(page,2).tap();
    await editor.fill(draft);
    await ideas.tap();
    await fares.locator('summary').tap();
    await fares.locator('select').selectOption('shared');
    await summary.tap();
    await expect(text.locator('mark')).toHaveText([first,second,last],{timeout:1200});
    await expect(count).toHaveText('1 из 3');
    await expect(current).toHaveText(first);
    await next.tap();
    await expect(current).toHaveText(second);
    await next.tap();
    await expect(count).toHaveText('3 из 3');
    await expect(current).toHaveText(last);
    await expect(current).toBeInViewport({ratio:1});
    await expect(preview.locator('aside')).toBeInViewport({ratio:1});
    await expect(prev).toBeInViewport({ratio:1});
    await bounded(page);
    await testInfo.attach('price-passages',{body:await page.screenshot(),contentType:'image/png'});
    await options.check();
    await expect(current).toHaveText(last);
    await expect(count).toHaveText('3 из 3');
    await expect(text).toContainText('• Отель на первой линии');
    await next.tap();
    await expect(current).toHaveText(first);
    await prev.press('Enter');
    await expect(current).toHaveText(last);
    await expect(prev).toBeFocused();
    await options.uncheck();
    expect(await text.textContent()).toBe(draft);
    await fares.locator('select').selectOption('cabin');
    await expect(text).toBeEmpty();
    await expect(count).toBeHidden();
    await summary.tap();
    await expect(current).toHaveText(first);
    await expect(preview.locator('aside')).toContainText('14 июня дешевле');
    await chats.tap();
    await expect(editor).toHaveValue(draft);
    await editor.tap();
    await editor.fill(last);
    await ideas.tap();
    await summary.tap();
    await expect(text.locator('mark')).toHaveText(last);
    await expect(next).toBeHidden();
    await expect(prev).toBeHidden();
    await expect(count).toBeHidden();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('keeps currency and decimal separators together and resets when a late edit changes the claim',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const preview=page.locator('.m3-answer-preview');
    const text=preview.locator('p');
    const count=preview.getByRole('status');
    const first='12-го — 214.000 ₽,';
    const second='14-го — 209,5 тыс. руб.';
    const third='С чемоданом дороже.';
    const draft=first+' '+second+'\n'+third;
    await thread(page,2).tap();
    await editor.fill(draft);
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await preview.locator('summary').tap();
    await expect(text.locator('mark')).toHaveText([first,second,third],{timeout:1200});
    await preview.getByRole('button',{name:'Следующая фраза'}).tap();
    await expect(count).toHaveText('2 из 3');
    const amount='219\u202f000,50 руб.';
    const changed='Новая цена — 210 000 ₽. '+draft+'\n'+'Перелёт и питание, '.repeat(6)+'всего '+amount;
    await editor.evaluate((el,value)=>{
      el.value=value;
      el.dispatchEvent(new InputEvent('input',{bubbles:true}));
    },changed);
    await expect(count).toHaveText('1 из 5',{timeout:1200});
    await expect(text.locator('mark').last()).toContainText(amount);
    await expect(text.locator('mark[aria-current="true"]')).toHaveText('Новая цена — 210 000 ₽.');
    expect(await text.textContent()).toBe(changed);
    await editor.evaluate(el=>{
      el.value='До моря 300 метров.';
      el.dispatchEvent(new InputEvent('input',{bubbles:true}));
    });
    await expect(preview).toBeHidden();
    await expect(text).toBeEmpty();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('finds a late fare claim without flagging a stage or a booking number',async({page,m3Server})=>{
    await page.setViewportSize({width:320,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const chats=page.getByRole('button',{name:'Диалоги',exact:true});
    const preview=page.locator('.m3-answer-preview');
    const summary=preview.locator('summary');
    const text=preview.locator('p');
    const plain='В отеле есть сцена. Номер брони 123456.';
    const long=plain+' '+('Отель у моря, '.repeat(25))+'а 14-го выгоднее.';
    await thread(page,2).tap();
    await editor.fill(plain);
    await ideas.tap();
    await expect(page.locator('#m3-fare-review')).toBeHidden({timeout:1000});
    await expect(preview).toBeHidden();
    await chats.tap();
    await editor.tap();
    await editor.fill(long);
    await ideas.tap();
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
    await summary.tap();
    await expect(text.locator('mark')).toHaveText('14-го выгоднее.');
    await expect(text.locator('mark')).toBeInViewport({ratio:1});
    await expect(preview.locator('aside')).toBeInViewport({ratio:1});
    expect((await text.textContent()).startsWith(long)).toBe(true);
    await chats.tap();
    await replyButtons(page).first().tap();
    await ideas.tap();
    await summary.tap();
    await expect(text).toContainText(long);
    await expect(text.locator('mark')).toHaveCount(0);
    await expect(preview.locator('aside')).toBeHidden();
    await bounded(page);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('shows a manual price claim beside the current comparison even without selected options',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const chats=page.getByRole('button',{name:'Диалоги',exact:true});
    const fares=page.locator('#m3-fares');
    const mode=fares.locator('select');
    const preview=page.locator('.m3-answer-preview');
    const summary=preview.locator('summary');
    const comparison=preview.locator('aside');
    const text=preview.locator('p');
    const claim='14-го выгоднее на 5 000 ₽.';
    const draft='До пляжа 300 метров. '+claim+'\n'+('Завтрак на террасе.\n').repeat(12)+'<b>Море</b>';
    await thread(page,2).tap();
    await editor.fill(draft);
    await ideas.tap();
    await expect(summary).toHaveText('Сверить черновик',{timeout:1200});
    await expect(text).toBeEmpty();
    await expect(page.locator('.m3-ideas')).not.toContainText(claim);
    await fares.locator('summary').tap();
    await mode.selectOption('shared');
    await fares.locator('summary').tap();
    await summary.tap();
    await expect.poll(()=>text.textContent()).toBe(draft);
    await expect(text.locator('b')).toHaveCount(0);
    await expect(text.locator('mark')).toHaveText(claim);
    await expect(comparison).toContainText('12 июня дешевле на 1 000 ₽');
    await expect(comparison).toContainText('чемодан');
    await expect(comparison).toBeInViewport({ratio:1});
    await expect(text.locator('mark')).toBeInViewport({ratio:1});
    await testInfo.attach('manual-review',{body:await page.screenshot(),contentType:'image/png'});
    await fares.locator('summary').tap();
    await mode.selectOption('cabin');
    await expect(comparison).toBeEmpty();
    await expect(text).toBeEmpty();
    await summary.tap();
    await expect(comparison).toContainText('14 июня дешевле на 5 000 ₽');
    await expect(comparison).not.toContainText('12 июня дешевле');
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
    await expect(text).toContainText('• Отель на первой линии');
    await expect(text.locator('mark')).toHaveText(claim);
    await mode.selectOption('unknown');
    await summary.tap();
    await expect(comparison).toContainText('Уточнить доплату');
    await expect(comparison).not.toContainText('дешевле');
    await chats.tap();
    await expect(editor).toHaveValue(draft);
    await expect(text).toBeEmpty();
    await expect(comparison).toBeEmpty();
    await back(page).tap();
    await thread(page,1).tap();
    await editor.fill(claim);
    await ideas.tap();
    await expect(preview).toBeHidden();
    await expect(comparison).toBeEmpty();
    await bounded(page);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('compares one shared bag both ways without changing the draft or carrying the estimate into a reply',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const chats=page.getByRole('button',{name:'Диалоги',exact:true});
    const comparison=page.locator('#m3-fares');
    const mode=comparison.getByLabel('Багаж на двоих');
    const result=comparison.locator('output');
    const caution=page.locator('#m3-fare-review');
    const original='До пляжа пять минут. 14-го выгоднее.';
    await thread(page,2).tap();
    await editor.fill(original);
    await ideas.tap();
    await expect(comparison).toBeVisible({timeout:1200});
    await comparison.locator('summary').tap();
    await expect(result).toHaveText('Уточнить доплату за чемодан');
    await expect(caution).toBeVisible();
    await mode.selectOption('shared');
    await expect(comparison).toContainText('209 000 + 3 000 × 2 = 215 000 ₽');
    await expect(result).toHaveText('12 июня дешевле на 1 000 ₽');
    await expect(caution).toBeVisible();
    await result.scrollIntoViewIfNeeded();
    await bounded(page);
    await testInfo.attach('shared-bag',{body:await page.screenshot(),contentType:'image/png'});
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
    const preview=page.locator('.m3-answer-preview');
    await preview.locator('summary').tap();
    await expect(preview.locator('p')).toContainText(original);
    await expect(preview.locator('p')).not.toContainText('215 000');
    await mode.selectOption('cabin');
    await expect(preview.locator('p')).toBeEmpty();
    await expect(result).toHaveText('14 июня дешевле на 5 000 ₽');
    await expect(comparison).not.toContainText('215 000');
    await page.setViewportSize({width:320,height:540});
    await mode.selectOption('unknown');
    await bounded(page);
    expect(await comparison.evaluate(e=>e.scrollWidth<=e.clientWidth+1)).toBe(true);
    await expect(result).toHaveText('Уточнить доплату за чемодан');
    await expect(comparison).not.toContainText('дешевле');
    await chats.tap();
    await expect(editor).toHaveValue(original);
    await editor.tap();
    await editor.fill('До пляжа 300 метров.');
    await expect(editor).toHaveValue('До пляжа 300 метров.');
    await ideas.tap();
    await expect(caution).toBeHidden();
    await mode.selectOption('shared');
    await chats.tap();
    await back(page).tap();
    await thread(page,1).tap();
    await ideas.tap();
    await expect(comparison).toBeHidden();
    await expect(caution).toBeHidden();
    await chats.tap();
    await back(page).tap();
    await thread(page,2).tap();
    await replyButtons(page).first().tap();
    await ideas.tap();
    await expect(comparison).toBeHidden();
    await chats.tap();
    await replyButtons(page).last().tap();
    await ideas.tap();
    await expect(mode).toHaveValue('shared');
    await chats.tap();
    await editor.tap();
    await editor.fill('14-го самый дешёвый вылет.');
    await ideas.tap();
    await expect(caution).toBeVisible();
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(mode).toHaveValue('unknown');
    await expect(comparison).toBeHidden();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('keeps the second question near a partial answer only in its own draft',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const reminder=page.locator('#m3-question-reminder');
    const beach='До пляжа пять минут пешком.';
    await thread(page,2).tap();
    await expect(reminder).toBeHidden();
    await editor.fill('До метро пять минут пешком.');
    await expect(reminder).toBeHidden();
    await editor.fill(beach);
    await expect(reminder).toHaveText('«А багаж входит?»',{timeout:1500});
    await expect(reminder).toBeInViewport({ratio:1});
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(beach);
    await testInfo.attach('second-question',{body:await page.screenshot(),contentType:'image/png'});
    for(const extra of ['Ручная кладь включена.', 'Ручной багаж включён.', 'Багаж входит в трансфер.', 'А багаж входит?', 'Багаж в автобусе бесплатно.', 'Уточню, входит ли багаж.', 'Завтрак включён, багаж уточню.']){
      await editor.fill(beach+' '+extra);
      await expect(reminder).toBeVisible();
    }
    for(const answer of ['В стоимость включён багаж.', 'Багаж не входит.', 'БАГАЖ 20 кг включен.', 'За багаж нужно доплатить.', 'Багаж включён, трансфер отдельно.', 'Ручная кладь и багаж включены.']){
      await editor.fill(beach+' '+answer);
      await expect(reminder).toBeHidden();
    }
    await editor.fill(beach);
    await editor.dispatchEvent('compositionstart');
    await expect(reminder).toBeHidden();
    await editor.dispatchEvent('compositionend');
    await expect(reminder).toBeVisible();
    await replyButtons(page).first().tap();
    await expect(reminder).toBeHidden();
    await replyButtons(page).last().tap();
    await expect(reminder).toBeVisible();
    await back(page).tap();
    await thread(page,0).tap();
    await editor.fill(beach);
    await expect(reminder).toBeEmpty();
    await back(page).tap();
    await thread(page,2).tap();
    await expect(editor).toHaveValue(beach);
    await expect(reminder).toBeVisible();
    await editor.tap();
    await editor.press('Control+a');
    await editor.press('Backspace');
    await expect(editor).toHaveValue('');
    await expect(reminder).toBeEmpty();
    await bounded(page);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('question and options complete one quoted draft in a single undo step',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const both=questionOptions(page);
    const prefix='– отель на первой линии\nсколько минут';
    const full=prefix+' готовы идти до пляжа?\n• Апартаменты рядом с пляжем';
    await thread(page,2).tap();
    await replyButtons(page).last().tap();
    await editor.fill(prefix);
    await ideas.tap();
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).tap();
    await expect(both).toBeHidden();
    await page.getByRole('checkbox',{name:'Апартаменты рядом с пляжем'}).tap();
    await expect(both).toBeVisible();
    await editor.dispatchEvent('compositionstart');
    await editor.dispatchEvent('input',{isComposing:false});
    await expect(both).toBeHidden();
    await editor.dispatchEvent('compositionend');
    await expect(page.getByRole('button',{name:'Дополнить вопрос'})).toBeVisible();
    await expect(page.getByRole('button',{name:'Добавить выбранное'})).toBeEnabled();
    await both.scrollIntoViewIfNeeded();
    await expect(both).toBeInViewport({ratio:1});
    await bounded(page);
    const status=page.locator('#m3-options-status');
    await expect(status).toHaveText('Елена · MAX · Добавим 1 из 2 • Апартаменты рядом с пляжем',{timeout:1000});
    await expect(status).toBeInViewport({ratio:1});
    await expect(both.locator('small')).toHaveText('Сколько минут готовы идти до пляжа?');
    await expect(both.locator('small')).toBeInViewport({ratio:1});
    await expect(both).toHaveAccessibleDescription(/Елена · MAX.*Апартаменты рядом с пляжем.*Сколько минут готовы идти до пляжа/);
    await testInfo.attach('question-options',{body:await page.screenshot(),contentType:'image/png'});
    await both.tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(full);
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Можно ближе к морю? А багаж входит?');
    await editor.press('Control+z');
    await expect(editor).toHaveValue(prefix);
    await editor.press('Control+Shift+z');
    await expect(editor).toHaveValue(full);
    await ideas.tap();
    await page.getByRole('checkbox',{name:'Отель у набережной для прогулок'}).tap();
    await expect(both).toBeHidden();
    await expect(page.getByRole('button',{name:'Добавить выбранное'})).toBeEnabled();
    await page.getByRole('button',{name:'Открыть черновик'}).tap();
    await expect(editor).toHaveValue(full);
    await back(page).tap();
    await thread(page,0).tap();
    await expect(editor).toHaveValue('');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('options return to the quoted draft hidden by the mobile filter',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const search=page.locator('#m3-search');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const add=page.getByRole('button',{name:'Добавить выбранное'});
    const edit=page.getByRole('button',{name:'Редактировать черновик'});
    await thread(page,1).tap();
    await editor.fill('Другой текст');
    await back(page).tap();
    await thread(page,2).tap();
    await ideas.tap();
    await page.getByRole('checkbox',{name:'Отель на первой линии'}).tap();
    await page.getByRole('button',{name:'Диалоги',exact:true}).tap();
    await replyButtons(page).first().tap();
    await editor.fill('Елена, как вам такой вариант?');
    await ideas.tap();
    await add.tap();
    const text='Елена, как вам такой вариант?\n• Отель на первой линии';
    await expect(editor).toHaveValue(text);
    await editor.evaluate(e=>e.setSelectionRange(1,7,'backward'));
    await back(page).tap();
    await search.fill('Александр');
    await expect(thread(page,2)).toBeHidden();
    await ideas.tap();
    await expect(add).toBeDisabled();
    await expect(edit).toHaveAccessibleDescription(/Елена · MAX.*Выбранное уже в черновике/);
    await edit.scrollIntoViewIfNeeded();
    await expect(edit).toBeInViewport({ratio:1});
    await testInfo.attach('options-return',{body:await page.screenshot(),contentType:'image/png'});
    await edit.tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(text);
    expect(await selection(editor)).toEqual({selectionStart:1,selectionEnd:7,selectionDirection:'backward'});
    await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Нам понравился первый вариант.');
    await back(page).tap();
    await expect(search).toBeFocused();
    await expect(search).toHaveValue('Александр');
    await expect(thread(page,2)).toBeHidden();
    await search.press('Enter');
    await expect(editor).toHaveValue('Другой текст');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('early quote restores only the selected chat’s options after filtering',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const search=page.locator('#m3-search');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
    const option=page.getByRole('checkbox',{name:'Отель на первой линии'});
    await thread(page,2).tap();
    await ideas.tap();
    await option.tap();
    await dialogues.tap();
    await replyButtons(page).first().tap();
    await editor.fill('Елена, как вам такой вариант?');
    await back(page).tap();
    await search.fill('Александр');
    await search.press('Enter');
    await editor.fill('Другой текст');
    await ideas.tap();
    await expect(page.getByRole('heading',{name:'Александр · Telegram'})).toBeVisible();
    await expect(page.getByRole('checkbox',{checked:true})).toHaveCount(0);
    await dialogues.tap();
    await back(page).tap();
    await search.fill('Елена');
    await search.press('Enter');
    await ideas.tap();
    await expect(option).toBeChecked();
    await expect(page.getByRole('heading',{name:'Елена · MAX'})).toBeInViewport({ratio:1});
    await expect(page.locator('#m3-idea-question')).toBeHidden();
    await expect(page.locator('.m3-ideas button:visible')).toHaveCount(1);
    await testInfo.attach('early-quote-options',{body:await page.screenshot(),contentType:'image/png'});
    await page.getByRole('button',{name:'Добавить выбранное'}).tap();
    await expect(editor).toHaveValue('Елена, как вам такой вариант?\n• Отель на первой линии');
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Нам понравился первый вариант.');
    await back(page).tap();
    await expect(search).toHaveValue('Елена');
    await search.fill('Александр');
    await search.press('Enter');
    await expect(editor).toHaveValue('Другой текст');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('demo options stay in their own chat and respect the draft limit',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
    const add=page.getByRole('button',{name:'Добавить выбранное'});
    const first=page.getByRole('checkbox',{name:'Отель на первой линии'});
    await thread(page,2).tap();
    await ideas.tap();
    await first.tap();
    await expect(first).toBeChecked();
    await dialogues.tap();
    await expect(editor).toHaveValue('');
    await back(page).tap();
    await thread(page,1).tap();
    const limit=await editor.evaluate(e=>e.maxLength);
    await editor.fill('я'.repeat(limit));
    await ideas.tap();
    await expect(page.getByRole('heading',{name:'Александр · Telegram'})).toBeInViewport({ratio:1});
    await expect(first).toHaveCount(0);
    await expect(page.getByRole('checkbox',{checked:true})).toHaveCount(0);
    await page.getByRole('checkbox',{name:'Поездка на природу вдвоём'}).tap();
    await expect(add).toBeDisabled();
    await expect(page.locator('#m3-options-status')).toHaveText('Не хватает места в черновике.');
    await dialogues.tap();
    await expect(editor).toHaveValue('я'.repeat(limit));
    await back(page).tap();
    await thread(page,2).tap();
    await ideas.tap();
    await expect(page.getByRole('heading',{name:'Елена · MAX'})).toBeInViewport({ratio:1});
    await expect(first).toBeChecked();
    await add.scrollIntoViewIfNeeded();
    await expect(add).toBeInViewport({ratio:1});
    await bounded(page);
    await testInfo.attach('demo-options-compact',{body:await page.screenshot(),contentType:'image/png'});
    await add.tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue('• Отель на первой линии');
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await ideas.tap();
    await expect(page.getByRole('checkbox',{checked:true})).toHaveCount(0);
    await expect(add).toBeDisabled();
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('opens the correct chat from the list and respects the reply context',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const hint='Сколько минут готовы идти до пляжа?';
    await thread(page,2).tap();
    await replyButtons(page).first().tap();
    await ideas.tap();
    await expect(page.getByRole('heading',{name:'Пока нет идей'})).toBeVisible();
    await expect(page.locator('.m3-ideas button:visible')).toHaveCount(0);
    await page.getByRole('button',{name:'Диалоги',exact:true}).tap();
    await replyButtons(page).last().tap();
    await back(page).tap();
    // An unfinished input can still be reported when the editor is off screen.
    await editor.dispatchEvent('compositionstart');
    await ideas.tap();
    await editor.dispatchEvent('input',{isComposing:false});
    await expect(page.locator('.m3-ideas button:visible')).toHaveCount(0);
    await editor.dispatchEvent('compositionend');
    await expect(page.getByRole('heading',{name:'Елена · MAX'})).toBeVisible();
    await page.getByRole('button',{name:'В черновик'}).tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(hint);
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Можно ближе к морю? А багаж входит?');
    await expect(page.locator('.m3-bubble')).toHaveCount(3);
    await bounded(page);
    await back(page).tap();
    await expect(thread(page,2)).toContainText('Черновик');
    await expect(thread(page,0)).not.toContainText('Черновик');
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
});

test('Manager3 completes after a greeting only for the addressed recipient',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  const question='Сколько лет будет ребёнку на дату вылета?';
  const tail=' будет ребёнку на дату вылета?';
  for(const text of ['Елена, сколько лет','Добрый день, Елена! Сколько лет','Ирина, здравствуйте, Елена! Сколько лет',
    'Не знаю, сколько лет','Ирина, ск','Ирина, сколько\nлет','Ирина, несколько лет',question+'\nИрина, сколько лет']){
    await editor.fill(text);
    expect(await complete.isVisible(),text).toBe(false);
  }
  for(const prefix of ['Ирина, сколько лет','Добрый день! Сколько лет','Здравствуйте, Ирина! Сколько лет',
    'Ирина, доброе утро! Сколько лет','Спасибо!\n  ИРИНА,\u00a0 сколько\tлет']){
    await editor.fill(prefix);
    await expect(complete).toHaveText('…'+tail,{timeout:1000});
    await complete.click();
    expect(await editor.inputValue()).toBe(prefix+tail);
    await editor.press('Control+z');
    expect(await editor.inputValue()).toBe(prefix);
  }
  await editor.evaluate(e=>e.setSelectionRange(0,3));
  await expect(complete).toBeHidden();
  await editor.press('Control+End');
  await expect(complete).toBeVisible();
  await replyButtons(page).first().click();
  await expect(complete).toBeHidden();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 ignores delayed ghost activation behind an ideas preview',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  await thread(page,2).click();
  await editor.fill('Елена, сколько минут');
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await page.getByRole('checkbox',{name:'Отель на первой линии'}).check();
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await thread(page,1).click();
  await editor.fill('Из какого');
  const ghost=page.locator('.m3-draft-row button');
  await expect(ghost).toBeVisible();
  await page.locator('#m3-pending-2').click();
  await ghost.dispatchEvent('click');
  expect(await editor.inputValue()).toBe('Из какого');
  await expect(page.getByRole('button',{name:'Дополнить вопрос',exact:true})).toBeVisible({timeout:1000});
  await questionOptions(page).click();
  expect(await editor.inputValue()).toBe('Елена, сколько минут готовы идти до пляжа?\n• Отель на первой линии');
  await thread(page,1).click();
  expect(await editor.inputValue()).toBe('Из какого');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 finishes only the matching question suffix in the draft and Ideas',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  const prefix='Добрый день!\nсколько лет будет ребенку';
  const suffix=' на дату вылета?';
  const full=prefix+suffix;
  await editor.focus();
  await page.keyboard.insertText(prefix);
  await expect(complete).toBeVisible();
  await expect(complete).toContainText(suffix.trim());
  await editor.evaluate(e=>e.setSelectionRange(0,3,'backward'));
  await expect(complete).toBeHidden();
  await editor.press('ArrowRight');
  await expect(complete).toBeHidden();
  await editor.press('Control+End');
  await expect(complete).toBeVisible();
  await expect(editor).toHaveValue(prefix);
  await page.locator('#m3-search').fill('дату вылета');
  await expect(page.getByRole('status')).toHaveText('Диалоги не найдены');
  await editor.press('Tab');
  await expect(complete).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(editor).toHaveValue(full);
  await expect(editor).toBeFocused();
  await expect(complete).toBeHidden();
  await expect(thread(page,0)).toBeVisible();
  await ideas.click();
  await page.getByRole('button',{name:'Открыть черновик'}).click();
  await expect(editor).toHaveValue(full);
  await editor.press('Control+z');
  await expect(editor).toHaveValue(prefix);
  await ideas.click();
  await complete.click();
  await expect(editor).toHaveValue(full);
  await expect(editor).toBeFocused();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 preserves pasted spacing and never repeats the same question in Ideas',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  const prefix='Здравствуйте!\n  сколько\u00a0 лет\tбудет ребенку  ';
  const full=prefix+'на дату вылета?';
  for(const text of ['  ск','сколько\nлет будет','сколько лет сейчас','сколько лет будет ребенку на дату вылета?']){
    await editor.fill(text);
    await expect(complete).toBeHidden();
  }
  await editor.fill(prefix);
  await expect(complete).toHaveText('…на дату вылета?');
  await complete.click();
  await expect(editor).toHaveValue(full);
  await editor.press('Control+z');
  await expect(editor).toHaveValue(prefix);
  await ideas.click();
  await complete.click();
  await expect(editor).toHaveValue(full);
  await editor.fill(full+'\nСколько лет');
  await expect(complete).toBeHidden();
  await ideas.click();
  await page.getByRole('button',{name:'Открыть черновик'}).click();
  await expect(editor).toHaveValue(full+'\nСколько лет');
  const spaced=full.replace('?','\u202f?');
  await editor.fill(spaced);
  await ideas.click();
  await expect(page.locator('.m3-idea')).toContainText('Вопрос уже в черновике.',{timeout:1000});
  await page.getByRole('button',{name:'Открыть черновик'}).click();
  await expect(editor).toHaveValue(spaced);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 refuses a changed action between press and release in Ideas',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  await thread(page,1).click();
  await editor.fill('Александр, из какого');
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await complete.evaluate(button=>{
    button.addEventListener('pointerdown',()=>{
      const field=document.getElementById('m3-demo-draft');
      field.value='Ирина, из какого';
      field.dispatchEvent(new Event('input',{bubbles:true}));
    },{once:true});
  });
  await complete.click();
  expect(await editor.inputValue()).toBe('Ирина, из какого');
  const changed=page.getByRole('button',{name:'Добавить в конец черновика',exact:true});
  await expect(changed).toBeVisible();
  await editor.evaluate(e=>{
    e.value='Александр, из какого города';
    e.dispatchEvent(new Event('input',{bubbles:true}));
  });
  await complete.click();
  expect(await editor.inputValue()).toBe('Александр, из какого города планируете вылет?');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 rechecks the question after a late draft edit in Ideas',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  await editor.fill('Сколько лет');
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await expect(complete).toBeVisible();
  // The browser has restored the new text before delivering its input event.
  await editor.evaluate(e=>{e.value='Сколько лет будет'});
  await complete.click();
  await expect(editor).toHaveValue('Сколько лет будет');
  await expect(complete).toBeVisible();
  await complete.click();
  await expect(editor).toHaveValue('Сколько лет будет ребёнку на дату вылета?');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test.describe('Manager3 question suffix with a touch keyboard',()=>{
  test.use({viewport:{width:390,height:420},hasTouch:true,colorScheme:'dark'});
  test('continues a greeting on touch without replacing input or a late edit',async({page,m3Server})=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
    const prefix='Добрый вечер, Александр! Из какого';
    await thread(page,1).tap();
    await editor.fill(prefix);
    await expect(complete).toBeVisible({timeout:1000});
    await editor.dispatchEvent('compositionstart');
    await expect(complete).toBeHidden();
    await editor.dispatchEvent('compositionend');
    await expect(complete).toBeInViewport({ratio:1});
    await bounded(page);
    await complete.tap();
    expect(await editor.inputValue()).toBe(prefix+' города планируете вылет?');
    await editor.press('Control+z');
    expect(await editor.inputValue()).toBe(prefix);
    await page.getByRole('button',{name:'Идеи',exact:true}).tap();
    await expect(complete).toBeVisible();
    await editor.evaluate(e=>{e.value='Ирина, из какого'});
    await complete.tap();
    expect(await editor.inputValue()).toBe('Ирина, из какого');
    await expect(complete).toBeHidden();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
  test('keeps completion bound to the current chat, quote and available space',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const prefix='Из какого';
    const suffix=' города планируете вылет?';
    await thread(page,0).tap();
    await editor.fill(prefix);
    await expect(complete).toBeHidden();
    await back(page).tap();
    await thread(page,1).tap();
    await editor.fill(prefix);
    await expect(complete).toBeInViewport({ratio:1});
    const width=(await editor.boundingBox()).width;
    await editor.fill(prefix+' города планируете');
    await expect(complete).toContainText('вылет?');
    expect((await editor.boundingBox()).width).toBe(width);
    await editor.fill(prefix);
    await editor.dispatchEvent('compositionstart');
    await expect(complete).toBeHidden();
    await editor.dispatchEvent('compositionend');
    await expect(complete).toBeVisible();
    await replyButtons(page).first().tap();
    await expect(complete).toBeHidden();
    await replyButtons(page).last().tap();
    await expect(complete).toBeVisible();
    await bounded(page);
    await testInfo.attach('question-suffix',{body:await page.screenshot(),contentType:'image/png'});
    await complete.tap();
    await expect(editor).toHaveValue(prefix+suffix);
    const limit=await editor.evaluate(e=>e.maxLength);
    const fits='я'.repeat(limit-prefix.length-suffix.length-1)+'\n'+prefix;
    await editor.fill('я'+fits);
    await expect(complete).toBeHidden();
    await editor.fill(fits);
    await ideas.tap();
    await complete.tap();
    await expect(editor).toHaveValue(fits+suffix);
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Спасибо, посмотрим варианты.');
    await back(page).tap();
    await thread(page,0).tap();
    await expect(editor).toHaveValue(prefix);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
});

test('Manager3 ghost text stays outside search and drafts until explicit insertion',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const search=page.locator('#m3-search');
  const insert=page.getByRole('button',{name:'Вставить',exact:true});
  const hint='Сколько лет будет ребёнку на дату вылета?';
  await expect(editor).toHaveAttribute('placeholder',hint);
  await expect(insert).toHaveAccessibleDescription(hint);
  await search.fill('дату вылета');
  await expect(page.getByRole('status')).toHaveText('Диалоги не найдены');
  await editor.press('Tab');
  await expect(insert).toBeFocused();
  await expect(editor).toHaveValue('');
  await expect(page.locator('.m3-draft-filter')).toBeHidden();
  await page.keyboard.press('Enter');
  await expect(editor).toBeFocused();
  await expect(editor).toHaveValue(hint);
  expect(await selection(editor)).toMatchObject({selectionStart:hint.length,selectionEnd:hint.length});
  await expect(insert).toBeHidden();
  await expect(thread(page,0)).toContainText('Найдено в черновике');
  await page.keyboard.insertText(' Спасибо!');
  await search.fill('');
  await thread(page,1).click();
  await expect(editor).toHaveValue('');
  await expect(editor).toHaveAttribute('placeholder','Из какого города планируете вылет?');
  await insert.click();
  await expect(editor).toHaveValue('Из какого города планируете вылет?');
  await thread(page,0).click();
  await expect(editor).toHaveValue(hint+' Спасибо!');
  await expect(insert).toBeHidden();
  await editor.fill(' ');
  await expect(insert).toBeHidden();
  await editor.fill('');
  await expect(insert).toBeVisible();
  await editor.dispatchEvent('compositionstart');
  await expect(insert).toBeHidden();
  // Some keyboards emit an intermediate empty input without isComposing.
  await editor.dispatchEvent('input', {isComposing:false});
  expect(await insert.isVisible()).toBe(false);
  await editor.dispatchEvent('compositionend');
  await expect(insert).toBeVisible();
  expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
  await canonicalNavigation(page,await page.reload(),m3Server.origin);
  await thread(page,1).click();
  await expect(editor).toHaveValue('');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test.describe('Manager3 ghost text on touch screens',()=>{
  test.use({viewport:{width:390,height:420},hasTouch:true,colorScheme:'dark'});
  test('offers the last reply only in the matching context',async({page,m3Server},testInfo)=>{
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const insert=page.getByRole('button',{name:'Вставить',exact:true});
    const hint='Сколько минут готовы идти до пляжа?';
    await thread(page,2).tap();
    await replyButtons(page).first().tap();
    await expect(insert).toBeHidden();
    await expect(editor).not.toHaveAttribute('placeholder',hint);
    await replyButtons(page).last().tap();
    await expect(editor).toHaveAttribute('placeholder',hint);
    await expect(insert).toBeInViewport({ratio:1});
    await bounded(page);
    await testInfo.attach('ghost-text-compact',{body:await page.screenshot(),contentType:'image/png'});
    await insert.tap();
    await expect(editor).toBeFocused();
    await expect(editor).toHaveValue(hint);
    await expect(page.locator('#m3-reply-excerpt')).toHaveText('Можно ближе к морю? А багаж входит?');
    await expect(insert).toBeHidden();
    await expect(page.locator('.m3-bubble')).toHaveCount(3);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
});

async function tabThroughMessages(page) {
  const replies=replyButtons(page);
  await page.locator('.m3-messages').focus();
  for(let i=0;i<3;i++){
    await page.keyboard.press('Tab');
    await expect(replies.nth(i)).toBeFocused();
  }
}
async function tabToEditorSize(page) {
  await tabThroughMessages(page);
  await page.keyboard.press('Tab');
  await expect(page.locator('#m3-editor-size')).toBeFocused();
}

for (const [width,height] of [[390,420],[1440,900]]) {
  const mobile = width === 390;
  test(`Manager3 restores isolated drafts at ${width}x${height}`, async ({page,m3Server}, testInfo) => {
    const measured = {};
    await page.setViewportSize({width,height});
    const {unexpected,errors} = await setup(page,m3Server);
    const editor = page.locator('#m3-demo-draft');
    const workspaceLink = page.locator('.m3-demo-editor-note a');
    const open = async (id) => {
      await thread(page,id).click();
      await expect(editor).toBeVisible();
      await expect(editor).not.toBeFocused();
    };
    const leave = async () => {if (mobile) await back(page).click();};
    const focusEditor = async (backward = false) => {
      if(backward)await workspaceLink.focus();
      else await tabToEditorSize(page);
      await page.keyboard.press(backward ? 'Shift+Tab' : 'Tab');
      await expect(editor).toBeFocused();
    };

    await open(0);
    await expect(editor).toHaveAccessibleName('Демо-черновик · не отправляется');
    await expect(editor).toHaveValue('');
    await editor.fill('Первая строка\nЧерновик первого диалога');
    await editor.press('Control+Home');
    for (let n=0;n<7;n++) await editor.press('ArrowRight');
    for (let n=0;n<5;n++) await editor.press('Shift+ArrowLeft');
    measured.beforeLeaving = await selection(editor);
    expect(measured.beforeLeaving).toEqual({selectionStart:2,selectionEnd:7,selectionDirection:'backward'});
    await leave();
    measured.beforeSwitch = await selection(editor);
    await open(1);
    await expect(editor).toHaveValue('');
    await editor.fill('Второй синтетический черновик');
    await editor.press('Home');
    for (let n=0;n<4;n++) await editor.press('ArrowRight');
    await leave();
    await open(0);
    await expect(editor).toHaveValue('Первая строка\nЧерновик первого диалога');
    await leave();
    await open(2);
    await leave();
    await open(0);
    measured.restored = await selection(editor);
    await focusEditor();
    measured.restoredOnFocus = await selection(editor);
    expect.soft(measured.restoredOnFocus).toEqual({selectionStart:2,selectionEnd:7,selectionDirection:'backward'});
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await expect(editor).toBeHidden();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await expect(editor).toHaveValue('Первая строка\nЧерновик первого диалога');
    await expect(editor).not.toBeFocused();
    await leave();
    await open(1);
    await expect(editor).toHaveValue('Второй синтетический черновик');
    measured.otherRestored = await selection(editor);
    await focusEditor(true);
    measured.otherRestoredOnFocus = await selection(editor);
    expect.soft(measured.otherRestoredOnFocus).toMatchObject({selectionStart:4,selectionEnd:4});
    await testInfo.attach('draft-selection-measurement',{body:JSON.stringify(measured),contentType:'application/json'});
    await editor.fill('');
    await leave();
    await open(2);
    await expect(editor).toHaveValue('');
    await leave();
    await open(1);
    await expect(editor).toHaveValue('');
    expect(await page.evaluate(() => [localStorage.length,sessionStorage.length])).toEqual([0,0]);
    await expect(page.getByRole('button',{name:'Отправить'})).toHaveCount(0);
    await editor.fill('Удалить при перезагрузке');
    await canonicalNavigation(page,await page.reload(),m3Server.origin);
    await open(0);
    await expect(editor).toHaveValue('');
    await leave();
    await open(1);
    await expect(editor).toHaveValue('');
    expect(unexpected).toEqual([]);
    expect(m3Server.unexpected).toEqual([]);
    expect(errors).toEqual([]);
  });
}

test('Manager3 late input in Ideas replaces a saved range before changing chats',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  await thread(page,1).click();
  await replyButtons(page).nth(1).click();
  await page.keyboard.type('abc');
  await page.locator('#m3-cancel-reply').click();
  await editor.evaluate(e=>{
    e.setSelectionRange(0,3,'backward');
    e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
  });
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await editor.evaluate(e=>{
    e.setRangeText('да!',e.selectionStart,e.selectionEnd,'end');
    e.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertCompositionText',isComposing:true,data:e.value}));
    e.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true,data:e.value}));
  });
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await thread(page,2).click();
  await thread(page,1).click();
  await page.locator('#m3-editor-size').press('Tab');
  await expect(editor).toBeFocused();
  await page.keyboard.type('?');
  expect(await editor.inputValue()).toBe('да!?');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 input while Tab is held supersedes the original backward selection',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  await editor.fill('012345');
  await editor.evaluate(e=>e.setSelectionRange(0,3,'backward'));
  await thread(page,1).click();
  await thread(page,0).click();
  await page.locator('#m3-editor-size').focus();
  await page.keyboard.down('Tab');
  await expect(editor).toBeFocused();
  await editor.evaluate(e=>{
    e.setRangeText('abc',0,3,'end');
    e.setSelectionRange(4,6,'backward');
    e.dispatchEvent(new InputEvent('input',{bubbles:true,inputType:'insertReplacementText',data:'abc'}));
  });
  await page.keyboard.up('Tab');
  expect(await selection(editor)).toEqual({selectionStart:4,selectionEnd:6,selectionDirection:'backward'});
  await page.keyboard.type('!');
  expect(await editor.inputValue()).toBe('abc3!');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for (const tabHeld of [false,true]) {
  const entryMethod = tabHeld ? 'while Tab is held' : 'from the thread list';
  test(`Manager3 respects pointer placement ${entryMethod}`,async ({page,m3Server}) => {
    await page.setViewportSize({width:1440,height:900});
    await setup(page,m3Server);
    const editor = page.locator('#m3-demo-draft');
    await thread(page,0).click();
    await editor.fill('0123456789');
    await editor.press('Control+Home');
    for(let n=0;n<5;n++)await editor.press('ArrowRight');
    await editor.press('Shift+ArrowLeft');
    expect(await selection(editor)).toEqual({selectionStart:4,selectionEnd:5,selectionDirection:'backward'});
    await thread(page,1).click();
    await thread(page,0).click();
    await expect(editor).not.toBeFocused();
    if(tabHeld){
      await tabToEditorSize(page);
      await page.keyboard.down('Tab');
      await expect(editor).toBeFocused();
    }
    await editor.click({position:{x:150,y:14}});
    if(tabHeld)await page.keyboard.up('Tab');
    await page.keyboard.type('X');
    await expect(editor).toHaveValue('0123456789X');
  });
}

test('Manager3 keeps the active draft focused when the viewport becomes compact',async ({page,m3Server},testInfo) => {
  await page.setViewportSize({width:768,height:620});
  await setup(page,m3Server);
  const editor = page.locator('#m3-demo-draft');
  const list = page.locator('.m3-list');
  await expect(page.locator('#m3-chat-name')).toHaveText('Ирина');
  await expect(list).toBeVisible();
  await editor.fill('0123456789');
  await editor.press('Control+Home');
  for(let n=0;n<5;n++)await editor.press('ArrowRight');
  await editor.press('Shift+ArrowLeft');
  const selected = {selectionStart:4,selectionEnd:5,selectionDirection:'backward'};
  expect(await selection(editor)).toEqual(selected);

  await page.setViewportSize({width:740,height:420});
  await page.setViewportSize({width:390,height:420});
  const focused = await editor.evaluate(field=>field===document.activeElement);
  const range = await selection(editor);
  await page.keyboard.type('X');
  const value = await editor.inputValue();
  await testInfo.attach('resize-draft-measurement',{
    body:JSON.stringify({focused,range,value}),contentType:'application/json',
  });
  expect(focused).toBe(true);
  expect(range).toEqual(selected);
  expect(value).toBe('0123X56789');
  await expect(list).toBeHidden();

  await back(page).click();
  await page.setViewportSize({width:768,height:620});
  await expect(editor).toBeVisible();
  await expect(editor).not.toBeFocused();
  await page.setViewportSize({width:390,height:420});
  await expect(list).toBeVisible();
  await expect(editor).toBeHidden();
});

for(const [name,target] of [['next list row','[data-demo-thread="1"]'],['Ideas navigation','.m3-nav [data-view="ideas"]']]){
  test(`Manager3 keeps the focused ${name} visible after leaving the default draft and resizing`,async ({page,m3Server},testInfo) => {
    await page.setViewportSize({width:768,height:620});
    await setup(page,m3Server);
    const list=page.locator('.m3-list');
    const editor=page.locator('#m3-demo-draft');
    const nextFocus=page.locator(target);
    await editor.fill('Незавершённый черновик');
    await nextFocus.focus();
    await expect(nextFocus).toBeFocused();
    await page.setViewportSize({width:390,height:420});
    const observation={
      listVisible:await list.isVisible(),
      editorVisible:await editor.isVisible(),
      focused:await nextFocus.evaluate(field=>field===document.activeElement),
    };
    await testInfo.attach('resize-after-editor-blur',{
      body:JSON.stringify(observation),contentType:'application/json',
    });
    expect(observation).toEqual({listVisible:true,editorVisible:false,focused:true});
    await thread(page,0).click();
    await expect(editor).toHaveValue('Незавершённый черновик');
    await expect(editor).not.toBeFocused();
  });
}

test('Manager3 keeps an explicitly selected thread open when the viewport becomes compact',async ({page,m3Server}) => {
  await page.setViewportSize({width:768,height:620});
  await setup(page,m3Server);
  await thread(page,1).click();
  const editor=page.locator('#m3-demo-draft');
  await editor.fill('Черновик выбранного диалога');
  const navigation=page.getByRole('button',{name:'Идеи',exact:true});
  await navigation.focus();
  await page.setViewportSize({width:390,height:420});
  await expect(navigation).toBeFocused();
  await expect(page.locator('#m3-chat-name')).toHaveText('Александр');
  await expect(editor).toBeVisible();
  await expect(editor).toHaveValue('Черновик выбранного диалога');
  await back(page).click();
  await expect(thread(page,1)).toBeFocused();
  await expect(editor).toBeHidden();
});

test('Manager3 restores transcript reading position after the mobile list', async ({page,m3Server}, testInfo) => {
  await page.setViewportSize({width:390,height:420});
  await setup(page,m3Server);
  await thread(page,0).click();
  const history = page.locator('.m3-messages');
  const measure = () => history.evaluate(element => ({top:element.scrollTop,max:element.scrollHeight-element.clientHeight}));
  const opened = await measure();
  expect(opened.max).toBeGreaterThan(45);
  expect(opened.top).toBe(opened.max);
  const reading = await history.evaluate(element => {element.scrollTop=23;return element.scrollTop;});
  expect(reading).toBe(23);
  await back(page).click();
  await thread(page,0).click();
  const reopened = await measure();
  expect.soft(reopened.top).toBe(reading);
  await back(page).click();
  await thread(page,1).click();
  const otherOpened = await measure();
  expect(otherOpened.top).toBe(otherOpened.max);
  await back(page).click();
  await thread(page,0).click();
  const afterOtherThread = await measure();
  expect.soft(afterOtherThread.top).toBe(reading);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  const afterIdeas = await measure();
  expect.soft(afterIdeas.top).toBe(reading);
  const measured = {opened,reading,reopened,otherOpened,afterOtherThread,afterIdeas};
  await testInfo.attach('transcript-scroll-measurement',{body:JSON.stringify(measured),contentType:'application/json'});
});

for(const width of [390,1440]){
  test('Manager3 restores each long draft scroll position without focusing the editor at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:width===390?420:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const open=async id=>{
      if(width===390&&await back(page).isVisible())await back(page).click();
      await thread(page,id).click();
    };
    const read=()=>editor.evaluate(async el=>{
      await new Promise(requestAnimationFrame);
      return [el.scrollTop,el.selectionStart,el.selectionEnd];
    });
    const prepare=async(id,top)=>{
      await open(id);
      await editor.fill(Array.from({length:48},(_,i)=>'Беседа '+id+', строка '+i).join('\n'));
      await editor.evaluate((el,y)=>{el.setSelectionRange(2,8,'backward');el.scrollTop=y},top);
      const position=await read();
      expect(position[0]).toBeGreaterThan(0);
      return position;
    };
    const first=await prepare(0,118);
    const second=await prepare(1,270);
    expect(first[0]).not.toBe(second[0]);
    for(const [id,expected] of [[0,first],[1,second]]){
      await open(id);
      await expect(editor).not.toBeFocused();
      expect((await read())[0]).toEqual(expected[0]);
      // Chromium may collapse an unfocused range. Keyboard focus must restore it.
      await editor.focus();
      expect((await read()).slice(1)).toEqual(expected.slice(1));
    }
    await open(2);
    await expect(editor).toHaveValue('');
    expect((await read())[0]).toBe(0);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

for(const width of [390,1440]){
  test('Manager3 Right Arrow resumes the focused search result draft at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:520});
    const {unexpected,errors}=await setup(page,m3Server);
    const search=page.locator('#m3-search'),editor=page.locator('#m3-demo-draft');
    await thread(page,2).click();
    await editor.fill('Уточнить вылет');
    await editor.evaluate(e=>e.setSelectionRange(2,7,'backward'));
    if(width===390)await back(page).click();
    await thread(page,0).click();
    await editor.fill('Сверить даты');
    if(width===390)await back(page).click();
    await search.fill('MAX');
    await search.press('Home');
    await page.keyboard.press('ArrowRight');
    await expect(search).toBeFocused();
    await expect(search).toHaveJSProperty('selectionStart',1);
    await page.keyboard.press('ArrowDown');
    await page.keyboard.press('ArrowDown');
    await expect(thread(page,2)).toBeFocused();
    await page.keyboard.press('Shift+ArrowRight');
    await expect(thread(page,2)).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(editor).toBeFocused({timeout:1000});
    await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
    await expect(editor).toHaveValue('Уточнить вылет');
    expect(await selection(editor)).toEqual({selectionStart:2,selectionEnd:7,selectionDirection:'backward'});
    if(width===390)await back(page).click();
    await expect(search).toHaveValue('MAX');
    await thread(page,0).click();
    await expect(editor).toHaveValue('Сверить даты');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });

  test('Manager3 local search opens a saved draft and keeps the reading position at '+width,async ({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const search=page.getByRole('searchbox',{name:'Поиск по диалогам'});
    const editor=page.locator('#m3-demo-draft');
    const history=page.locator('.m3-messages');
    const leave=async()=>{if(width===390)await back(page).click()};
    await expect(search).toHaveCount(1,{timeout:1000});
    await thread(page,0).click();
    await editor.fill('Проверить\nпоздний выезд');
    await editor.evaluate(e=>e.setSelectionRange(2,7,'backward'));
    const top=await history.evaluate(e=>{e.scrollTop=17;return e.scrollTop});
    await leave();
    await thread(page,1).click();
    await leave();
    await search.fill('  иРиНа   РЕБЕНОК   пОзДнИй  ');
    await expect(thread(page,0)).toContainText('Найдено в черновике');
    await expect(thread(page,0)).not.toContainText('Проверить');
    await expect(thread(page,0)).toBeVisible();
    await expect(thread(page,1)).toBeHidden();
    await expect(thread(page,2)).toBeHidden();
    await search.fill('Поздний выезд');
    await expect(page.locator('#m3-chat-name')).toHaveText('Александр');
    await expect(editor).toHaveValue('');
    await bounded(page);
    await testInfo.attach('local-search-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await search.press('Enter');
    await expect(page.locator('#m3-chat-name')).toHaveText('Ирина');
    await expect(width===390?page.locator('#m3-chat-name'):thread(page,0)).toBeFocused();
    expect(await history.evaluate(e=>e.scrollTop)).toBe(top);
    await expect(editor).toHaveValue('Проверить\nпоздний выезд');
    await tabToEditorSize(page);
    await page.keyboard.press('Tab');
    await expect(editor).toBeFocused();
    expect(await selection(editor)).toEqual({selectionStart:2,selectionEnd:7,selectionDirection:'backward'});
    await editor.fill('');
    await leave();
    if(width===390)await expect(search).toBeFocused();
    await expect(page.getByRole('status')).toHaveText('Диалоги не найдены');
    await search.press('Enter');
    await expect(search).toBeFocused();
    await search.press('Escape');
    await expect(search).toHaveValue('');
    await expect(thread(page,0)).toContainText('Хотим в Турцию');
    await expect(page.locator('[data-demo-thread]:visible')).toHaveCount(3);
    await search.fill('MAX');
    await search.press('ArrowDown');
    await expect(thread(page,0)).toBeFocused();
    await page.keyboard.press('ArrowDown');
    await expect(thread(page,2)).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
    await expect(editor).toHaveValue('');
    await leave();
    await expect(search).toHaveValue('MAX');
    await search.fill('Секретный запрос');
    await canonicalNavigation(page,await page.reload(),m3Server.origin);
    await expect(search).toHaveValue('');
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 local search keeps the active query when the list narrows',async({page,m3Server})=>{
  await page.setViewportSize({width:768,height:420});
  const {unexpected,errors}=await setup(page,m3Server);
  const search=page.getByRole('searchbox',{name:'Поиск по диалогам'});
  await thread(page,1).click();
  await search.fill('к морю');
  await page.setViewportSize({width:390,height:420});
  await expect(search).toBeFocused({timeout:1500});
  await expect(thread(page,2)).toBeVisible();
  await search.dispatchEvent('keydown',{key:'Enter',isComposing:true,bubbles:true});
  await expect(search).toBeFocused();
  await search.press('Enter');
  await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
  await back(page).click();
  await expect(thread(page,2)).toBeFocused();
  await page.keyboard.press('ArrowUp');
  await expect(search).toBeFocused();
  await search.press('Escape');
  await expect(page.locator('[data-demo-thread]:visible')).toHaveCount(3);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const [width,height] of [[390,844],[1440,900]]){
  test('Manager3 contextual reply keeps the draft with its original message at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height});
    const {unexpected,errors}=await setup(page,m3Server);
    const replies=replyButtons(page);
    const quote=page.locator('#m3-reply-context');
    const cancel=page.locator('#m3-cancel-reply');
    const editor=page.locator('#m3-demo-draft');
    const first='Уточню варианты вылета.',second='Подберу даты в мае.';
    const range={selectionStart:2,selectionEnd:6,selectionDirection:'backward'};
    const checkRange=async()=>{
      await expect(editor).toBeFocused();
      expect(await selection(editor)).toEqual(range);
    };
    const open=async id=>{
      if(width===390)await back(page).click();
      await thread(page,id).click();
    };
    const check=async (text,author='',message='')=>{
      await expect(editor).toHaveValue(text);
      await expect(quote).toBeVisible({visible:!!message});
      await expect(cancel).toBeVisible({visible:!!message});
      await expect(quote.locator('#m3-reply-author, #m3-reply-excerpt')).toHaveText([author,message]);
    };
    await thread(page,0).click();
    await expect(replies).toHaveCount(3,{timeout:1000});
    await expect(page.locator('.m3-messages').getByRole('button',{name:/^Ответить\s/})).toHaveCount(3);
    // The reply arrow must render without a system font or emoji fallback.
    const icons=replies.locator('svg[aria-hidden="true"] path');
    await expect(icons).toHaveCount(3,{timeout:1000});
    await expect(icons.first()).toBeVisible();
    await expect(replies.first()).toHaveCSS('width','44px');
    await expect(replies.first()).toHaveCSS('height','44px');
    await check('');
    const original=await page.locator('.m3-bubble').allTextContents();
    await editor.fill(first);
    await editor.evaluate(e=>e.setSelectionRange(2,6,'backward'));
    await replies.first().click();
    await checkRange();
    await check(first,'Ирина',original[0]);
    await tabThroughMessages(page);
    await page.keyboard.press('Enter');
    await checkRange();
    await check(first,'Ирина',original[2]);
    expect(await quote.locator('#m3-reply-excerpt').evaluate(e=>e.scrollWidth<=e.clientWidth+1&&e.scrollHeight<=e.clientHeight+1)).toBe(true);
    await expect(page.locator('.m3-bubble')).toHaveText(original);
    await bounded(page);
    await testInfo.attach('contextual-reply-'+width,{body:await page.screenshot(),contentType:'image/png'});

    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await expect(quote).toBeHidden();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await check(first,'Ирина',original[2]);
    await open(1);
    await check('');
    await replies.first().click();
    await editor.fill(second);
    const other=await page.locator('#m3-msg-in').innerText();
    await check(second,'Александр',other);
    await open(0);
    await check(first,'Ирина',original[2]);
    await tabThroughMessages(page);
    await page.keyboard.press('Tab');
    await expect(page.locator('#m3-reply-quote')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(cancel).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.locator('#m3-editor-size')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(editor).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(page.locator('#m3-editor-size')).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(cancel).toBeFocused();
    await page.keyboard.press('Enter');
    await checkRange();
    await check(first);
    await open(1);
    await check(second,'Александр',other);
    await open(0);
    await check(first);
    await replies.last().click();
    await check(first,'Ирина',original[2]);
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await check('');
    for(const id of [1,0]){
      await open(id);
      await check('');
    }
    await expect(page.getByRole('button',{name:'Отправить'})).toHaveCount(0);
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 contextual reply without typed text survives compact layout and the list',async({page,m3Server},testInfo)=>{
  await page.setViewportSize({width:768,height:620});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const quote=page.locator('#m3-reply-context');
  const cancel=page.locator('#m3-cancel-reply');
  const message=await page.locator('#m3-msg-out').innerText();
  await replyButtons(page).nth(1).click();
  await page.setViewportSize({width:390,height:420});
  await expect(editor).toBeFocused();
  await expect(editor).toHaveValue('');
  await expect(quote.locator('#m3-reply-author, #m3-reply-excerpt')).toHaveText(['Вы',message]);
  for(const control of [quote,cancel,editor])await expect(control).toBeInViewport({ratio:0.98});
  await bounded(page);
  await testInfo.attach('contextual-reply-compact',{body:await page.screenshot(),contentType:'image/png'});
  await back(page).click();
  await expect(quote).toBeHidden();
  await thread(page,2).click();
  await expect(quote).toBeHidden();
  await back(page).click();
  await thread(page,0).click();
  await expect(quote).toBeVisible();
  await expect(quote).toContainText(message);
  await expect(editor).toHaveValue('');
  const history=page.locator('.m3-messages');
  const gap=()=>history.evaluate(e=>e.scrollHeight-e.clientHeight-e.scrollTop);
  const toBottom=()=>history.evaluate(e=>{e.scrollTop=e.scrollHeight});
  const jump=page.locator('#m3-reply-quote');
  await expect(jump).toHaveAccessibleName('Показать исходное сообщение');
  await editor.fill('Проверю варианты.');
  await toBottom();
  await expect(replyButtons(page).nth(1)).not.toBeInViewport({ratio:0.98});
  await jump.click();
  await expect(replyButtons(page).nth(1)).toBeFocused();
  await expect(replyButtons(page).nth(1)).toBeInViewport({ratio:0.98});
  await expect(page.locator('#m3-msg-out')).toBeInViewport();
  await expect(editor).toHaveValue('Проверю варианты.');
  await cancel.click();
  await expect(quote).toBeHidden();
  await expect(editor).toBeFocused();
  await expect(editor).toHaveValue('Проверю варианты.');
  await toBottom();
  await replyButtons(page).last().click();
  await expect(quote).toBeVisible();
  expect(Math.abs(await gap())).toBeLessThanOrEqual(1);
  await cancel.click();
  expect(Math.abs(await gap())).toBeLessThanOrEqual(1);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});
for(const width of [390,1440]){
  test('Manager3 draft markers stay private and isolated at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:width===390?844:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const list=page.locator('.m3-list');
    const search=page.locator('#m3-search');
    const captions=list.locator('.m3-thread-copy span');
    const original=await captions.allTextContents();
    const leave=async()=>{if(width===390)await back(page).click()};
    const compose=text=>editor.evaluate((e,value)=>{
      e.dispatchEvent(new CompositionEvent('compositionstart'));
      e.value=value;
      e.dispatchEvent(new InputEvent('input',{isComposing:true,bubbles:true}));
    },text);
    await thread(page,0).click();
    await editor.fill('   \n\t');
    await expect(captions).toHaveText(original);
    await compose('Промежуточный текст');
    await expect(captions).toHaveText(original);
    await editor.evaluate(e=>{
      e.value='Скрытый набросок';
      e.dispatchEvent(new CompositionEvent('compositionend'));
    });
    await leave();
    await expect(captions.first()).toHaveText('Черновик',{timeout:1000});
    await expect(thread(page,0)).toHaveAccessibleName(/Черновик/);
    await bounded(page);
    await testInfo.attach('draft-marker-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await thread(page,1).click();
    await expect(editor).toHaveValue('');
    await expect(captions).toHaveText(['Черновик',original[1],original[2]]);
    await editor.fill('Другой набросок');
    await leave();
    await expect(captions).toHaveText(['Черновик','Черновик',original[2]]);
    await expect(list).not.toContainText('набросок');
    await search.fill('скрытый');
    await expect(captions.first()).toHaveText('Найдено в черновике');
    await expect(thread(page,1)).toBeHidden();
    await search.press('Escape');
    await expect(captions.first()).toHaveText('Черновик');
    await thread(page,0).click();
    await expect(editor).toHaveValue('Скрытый набросок');
    await editor.press('Control+a');
    await editor.press('Backspace');
    await expect(editor).toHaveValue('');
    await leave();
    await expect(captions).toHaveText([original[0],'Черновик',original[2]]);
    await thread(page,2).click();
    await editor.focus();
    await compose('Ещё один набросок');
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await leave();
    await expect(captions.last()).toHaveText('Черновик');
    await thread(page,0).click();
    await editor.dispatchEvent('compositionend',{data:'Запоздалый ввод'});
    await expect(captions.first()).toHaveText(original[0]);
    await editor.fill('Последний ответ');
    await leave();
    await search.fill('последний');
    await expect(captions.first()).toHaveText('Найдено в черновике');
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(editor).toHaveValue('');
    await expect(search).toHaveValue('');
    await expect(list.locator('[data-demo-thread]:visible')).toHaveCount(3);
    await expect(captions).toHaveText(original);
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}
for(const width of [390,1440]){
  test('Manager3 draft filter intersects search and exits on the last deletion at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:width===390?420:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const search=page.locator('#m3-search');
    const filter=page.getByRole('button',{name:'Черновики',exact:true});
    const rows=page.locator('[data-demo-thread]:visible');
    const leave=async()=>{if(width===390)await back(page).click()};
    const clear=async()=>{
      await editor.press('Control+a');
      await editor.press('Backspace');
      await expect(editor).toHaveValue('');
      await expect(editor).toBeFocused();
      await leave();
    };
    await expect(filter).toHaveCount(0);
    await thread(page,0).click();
    await editor.fill('   \n');
    await expect(page.locator('.m3-draft-filter')).toHaveJSProperty('hidden',true);
    await editor.fill('Уточнить условия визы');
    await leave();
    await expect(filter).toBeVisible();
    await thread(page,2).click();
    await editor.fill('Проверить даты вылета');
    await leave();
    await expect(filter).toHaveText('Черновики');
    await expect(filter).toHaveAttribute('aria-pressed','false');
    await filter.press('Enter');
    await expect(filter).toHaveAttribute('aria-pressed','true');
    await expect(rows).toHaveCount(2);
    await expect(thread(page,1)).toBeHidden();
    await bounded(page);
    await testInfo.attach('draft-filter-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await page.keyboard.press('Tab');
    await expect(search).toBeFocused();
    await filter.press('ArrowDown');
    await expect(thread(page,0)).toBeFocused();
    await page.keyboard.press('ArrowUp');
    await expect(search).toBeFocused();
    await search.fill('Telegram');
    await expect(rows).toHaveCount(0);
    await expect(page.getByRole('status')).toHaveText('Диалоги не найдены');
    await search.press('Escape');
    await expect(rows).toHaveCount(2);
    await search.evaluate(e=>{
      e.dispatchEvent(new CompositionEvent('compositionstart'));
      e.value='Промежуточный текст';
      e.dispatchEvent(new InputEvent('input',{isComposing:true,bubbles:true}));
    });
    await search.dispatchEvent('keydown',{key:'Enter',isComposing:true,bubbles:true});
    await expect(search).toBeFocused();
    await expect(rows).toHaveCount(2,{timeout:1000});
    await expect(page.getByRole('status')).toBeEmpty();
    await search.evaluate(e=>{
      e.value='визы';
      e.dispatchEvent(new CompositionEvent('compositionend',{data:e.value}));
    });
    await expect(rows).toHaveCount(1);
    await expect(thread(page,0)).toContainText('Найдено в черновике');
    await search.press('Enter');
    await expect(editor).toHaveValue('Уточнить условия визы');
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await leave();
    await expect(search).toHaveValue('визы');
    await expect(filter).toHaveAttribute('aria-pressed','true');
    await expect(rows).toHaveCount(1);
    await thread(page,0).click();
    await clear();
    await expect(filter).toHaveAttribute('aria-pressed','true');
    await expect(rows).toHaveCount(0);
    if(width===390)await expect(search).toBeFocused();
    await search.press('Escape');
    await expect(rows).toHaveCount(1);
    await search.press('Escape');
    await expect(filter).toHaveAttribute('aria-pressed','false');
    await expect(rows).toHaveCount(3);
    await filter.click();
    await search.press('Enter');
    await expect(editor).toHaveValue('Проверить даты вылета');
    await clear();
    await expect(filter).toHaveCount(0);
    await expect(rows).toHaveCount(3);
    await expect(thread(page,2)).toContainText('Можно ближе к морю? А багаж входит?');
    await thread(page,1).click();
    await editor.fill('Локальный тест');
    await leave();
    await filter.click();
    await expect(rows).toHaveCount(1);
    await expect(thread(page,1)).toBeVisible();
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(filter).toHaveCount(0);
    await expect(rows).toHaveCount(3);
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}
for(const [width,height] of [[390,420],[1440,900]]){
  test('Manager3 expanded editor preserves a quoted draft and reading anchors at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const toggle=page.locator('#m3-editor-size');
    const history=page.locator('.m3-messages');
    const quote=page.locator('#m3-reply-context');
    const reply=[
      'Ирина, спасибо за уточнение!', '',
      'Подскажите, пожалуйста, какие даты вам удобны?',
      'На сколько ночей планируете поездку?', '',
      'Для подбора отеля мне ещё пригодятся',
      '• возраст ребёнка на дату обратного вылета,',
      '• предпочтения по питанию,',
      '• пожелания к пляжу и заходу в воду.', '',
      'Правильно понимаю, что в бюджет нужно включить',
      'перелёт из Москвы и трансфер до отеля?', '',
      'Если удобно, напишите, где вы уже отдыхали.',
      'Что больше всего понравилось ребёнку?', '',
      'Это поможет учесть ваши пожелания к отелю.',
      'Сравню подходящие варианты по расположению,',
      'времени в пути и условиям для семей с детьми.', '',
      'Как вам удобнее получить подборку?'
    ].join('\n');
    const start=reply.indexOf('какие');
    const open=async id=>{
      if(width===390)await back(page).click();
      await thread(page,id).click();
      await expect(editor).not.toBeFocused();
    };
    const position=field=>field.evaluate(e=>e.scrollTop);
    const gap=field=>field.evaluate(e=>e.scrollHeight-e.clientHeight-e.scrollTop);
    const checkRange=async()=>{
      await expect(editor).toBeFocused();
      await expect(editor).toHaveValue(reply);
      expect(await selection(editor)).toEqual({selectionStart:start,selectionEnd:start+5,selectionDirection:'backward'});
      await expect(quote).toContainText('Из Москвы');
    };
    await thread(page,0).click();
    await expect(toggle).toHaveAccessibleName('Развернуть редактор',{timeout:1000});
    await expect(toggle).toHaveAttribute('aria-controls','m3-demo-draft');
    await replyButtons(page).last().click();
    await editor.fill(reply);
    const small=await editor.evaluate(e=>e.clientHeight);
    await editor.evaluate((e,start)=>{e.setSelectionRange(start,start+5,'backward');e.scrollTop=43},start);
    const textTop=await position(editor);
    const readTop=await history.evaluate(e=>{e.scrollTop=23;return e.scrollTop});
    await toggle.click();
    await expect(toggle).toHaveAccessibleName('Свернуть редактор');
    await expect(toggle).toHaveAttribute('aria-expanded','true');
    await checkRange();
    expect(await position(editor)).toBe(textTop);
    expect(await position(history)).toBe(readTop);
    expect(await editor.evaluate(e=>e.clientHeight)).toBeGreaterThan(small+30);
    expect(await history.evaluate(e=>e.clientHeight)).toBeGreaterThanOrEqual(44);
    let bottom=0;
    for(const control of [history,quote,toggle,editor,page.locator('.m3-demo-editor-note')]){
      await expect(control).toBeInViewport({ratio:0.98});
      const box=await control.boundingBox();
      expect(box.y).toBeGreaterThanOrEqual(bottom-1);
      bottom=box.y+box.height;
    }
    await bounded(page);
    await page.keyboard.press('Shift+Tab');
    await expect(toggle).toBeFocused();
    await page.keyboard.press('Space');
    await expect(toggle).toHaveAttribute('aria-expanded','false');
    await checkRange();
    expect(await position(editor)).toBe(textTop);
    expect(await position(history)).toBe(readTop);
    expect(await editor.evaluate(e=>e.clientHeight)).toBe(small);
    for(const field of [history,editor])await field.evaluate(e=>{e.scrollTop=e.scrollHeight});
    await toggle.click();
    for(const field of [history,editor])expect(Math.abs(await gap(field))).toBeLessThanOrEqual(1);
    await editor.evaluate((e,top)=>{e.scrollTop=top},textTop);
    await testInfo.attach('expanded-editor-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await open(1);
    await expect(toggle).toHaveAttribute('aria-expanded','false');
    await expect(editor).toHaveValue('');
    await expect(quote).toBeHidden();
    await open(0);
    await expect(toggle).toHaveAttribute('aria-expanded','true');
    await expect(editor).toHaveValue(reply);
    await expect(quote).toContainText('Из Москвы');
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(toggle).toHaveAttribute('aria-expanded','false');
    await expect(editor).toHaveValue('');
    expect(await page.evaluate(()=>[localStorage.length,sessionStorage.length])).toEqual([0,0]);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 compact draft restores its middle only while the expanded text stays unchanged',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const toggle=page.locator('#m3-editor-size');
  const reply=Array.from({length:8},(_,i)=>'Строка '+(i+1)).join('\n');
  const caret=reply.indexOf('5');
  await thread(page,0).click();
  await editor.fill(reply);
  const top=await editor.evaluate((e,caret)=>{
    e.setSelectionRange(caret,caret);
    e.scrollTop=(e.scrollHeight-e.clientHeight)/2;
    return e.scrollTop;
  },caret);
  expect(top).toBeGreaterThan(0);
  await toggle.click();
  expect(await editor.evaluate(e=>e.scrollHeight-e.clientHeight)).toBe(0);
  await toggle.click();
  expect(await editor.evaluate(e=>[e.scrollTop,e.selectionStart,e.selectionEnd])).toEqual([top,caret,caret]);
  await toggle.click();
  await editor.press('Control+Home');
  await toggle.click();
  expect(await editor.evaluate(e=>[e.scrollTop,e.selectionStart])).toEqual([0,0]);
  await toggle.click();
  const nextCaret=reply.indexOf('7');
  await editor.evaluate((e,at)=>e.setSelectionRange(at,at),nextCaret);
  await toggle.click();
  const moved=await editor.evaluate(e=>({index:e.selectionStart,gap:e.scrollHeight-e.scrollTop-e.clientHeight,line:parseFloat(getComputedStyle(e).lineHeight)}));
  expect(moved.index).toBe(nextCaret);
  expect(moved.gap).toBeLessThanOrEqual(moved.line+10);
  await editor.press('Control+Home');
  await editor.evaluate((e,top)=>{e.scrollTop=top},top);
  await toggle.click();
  await editor.fill(reply.replace('8','9'));
  await editor.press('Control+Home');
  await toggle.click();
  expect(await editor.evaluate(e=>[e.scrollTop,e.selectionStart])).toEqual([0,0]);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 compact draft follows the active end of a reversed selection',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft'),toggle=page.locator('#m3-editor-size');
  const reply=Array.from({length:8},(_,i)=>'Строка '+(i+1)).join('\n');
  const start=reply.indexOf('1'),end=reply.indexOf('7');
  await thread(page,0).click();
  await editor.fill(reply);
  await editor.evaluate((e,[a,b])=>{e.setSelectionRange(a,b,'backward');e.scrollTop=0},[start,end]);
  for(const direction of ['forward','backward']){
    await toggle.click();
    await editor.evaluate((e,dir)=>e.setSelectionRange(e.selectionStart,e.selectionEnd,dir),direction);
    await toggle.click();
    await expect(editor).toBeFocused();
    expect(await selection(editor)).toEqual({selectionStart:start,selectionEnd:end,selectionDirection:direction});
    const edge=await editor.evaluate(e=>({
      top:e.scrollTop,padding:parseFloat(getComputedStyle(e).paddingTop),bottom:e.scrollHeight-e.scrollTop-e.clientHeight,line:parseFloat(getComputedStyle(e).lineHeight)
    }));
    if(direction==='backward')expect(edge.top).toBeLessThanOrEqual(edge.padding+1);
    else expect(edge.bottom).toBeLessThanOrEqual(edge.line+10);
  }
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1024]){
  test.describe('Manager3 search composition at '+width,()=>{
    test.use({viewport:{width,height:520}});
    const change=(search,value)=>search.evaluate((e,text)=>{
      e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
      e.value=text;
      e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true}));
    },value);

    test('ignores confirmation keys until the new query is committed',async({page,m3Server})=>{
      const {unexpected,errors}=await setup(page,m3Server);
      const search=page.getByRole('searchbox',{name:'Поиск по диалогам'});
      await search.fill('Александр');
      await change(search,'Елена');
      // Some keyboard events during IME selection do not carry isComposing.
      await search.dispatchEvent('keydown',{key:'Enter',bubbles:true,isComposing:false});
      expect(await page.evaluate(()=>document.activeElement.id)).toBe('m3-search');
      await expect(thread(page,1)).toBeVisible();
      for(const key of ['ArrowDown','Escape']){
        await search.dispatchEvent('keydown',{key,bubbles:true,isComposing:false});
        await expect(search).toBeFocused();
        await expect(search).toHaveValue('Елена');
      }
      await search.dispatchEvent('compositionend');
      await expect(thread(page,2)).toBeVisible();
      await search.evaluate(e=>e.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',keyCode:229,bubbles:true})));
      await expect(search).toBeFocused();
      await search.press('Enter');
      await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
      expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
    });

    for(const finish of ['compositionend','blur']){
      test('waits for '+finish+' when only the first input signals composition',async({page,m3Server})=>{
        const {unexpected,errors}=await setup(page,m3Server);
        const search=page.locator('#m3-search'),editor=page.locator('#m3-demo-draft');
        const draft='Уточню даты поездки';
        await thread(page,0).click();
        await editor.fill(draft);
        if(width===390)await back(page).click();
        await search.fill('Александр');
        await search.evaluate(e=>{
          e.value='Елена';
          e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true,inputType:'insertCompositionText'}));
        });
        await search.dispatchEvent('keydown',{key:'Enter',bubbles:true,isComposing:false});
        expect(await page.evaluate(()=>document.activeElement.id)).toBe('m3-search');
        await expect(thread(page,1)).toBeVisible();
        for(const key of ['ArrowDown','Escape']){
          await search.dispatchEvent('keydown',{key,bubbles:true,isComposing:false});
          await expect(search).toBeFocused();
          await expect(search).toHaveValue('Елена');
        }
        if(finish==='blur')await search.blur();
        else await search.dispatchEvent('compositionend');
        await expect(thread(page,2)).toBeVisible();
        await search.press('Enter');
        await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
        await expect(editor).toHaveValue('');
        if(width===390)await back(page).click();
        await search.fill('');
        await thread(page,0).click();
        await expect(editor).toHaveValue(draft);
        expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
      });
    }

    test('applies a composition on blur and accepts the next ordinary search',async({page,m3Server})=>{
      const {unexpected,errors}=await setup(page,m3Server);
      const search=page.getByRole('searchbox',{name:'Поиск по диалогам'});
      await search.fill('Александр');
      await change(search,'Елена');
      await search.blur();
      expect(await thread(page,2).isVisible()).toBe(true);
      await expect(thread(page,1)).toBeHidden();
      await search.fill('Ирина');
      await search.dispatchEvent('compositionend',{data:'Елена'});
      await expect(thread(page,0)).toBeVisible();
      await expect(thread(page,2)).toBeHidden();
      await search.press('ArrowDown');
      await expect(thread(page,0)).toBeFocused();
      expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
    });
  });
}

test('Manager3 search uses the live field for Enter and clears a delayed edit in one pass',async({page,m3Server})=>{
  await page.setViewportSize({width:1024,height:520});
  const {unexpected,errors}=await setup(page,m3Server);
  const search=page.getByRole('searchbox',{name:'Поиск по диалогам'});
  await search.fill('Александр');
  const changed=await search.evaluate(e=>{
    const list=e.closest('.m3-list');
    const observer=new MutationObserver(()=>{});
    observer.observe(list,{attributes:true,subtree:true,attributeFilter:['hidden']});
    // A final input notification can arrive after the next key.
    e.value='Елена';
    e.dispatchEvent(new KeyboardEvent('keydown',{key:'Escape',bubbles:true,cancelable:true}));
    const rows=observer.takeRecords().filter(r=>r.target.matches('[data-demo-thread]'));
    observer.disconnect();
    return rows.map(r=>r.target.dataset.demoThread).sort();
  });
  expect(changed).toEqual(['0','2']);
  await expect(search).toHaveValue('');
  await search.fill('Александр');
  await search.evaluate(e=>{e.value='Елена'});
  await search.press('Enter');
  await expect(page.locator('#m3-chat-name')).toHaveText('Елена');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const operation of ['select','cancel','reveal']){
  test('Manager3 ignores a pending reply action after opening a search result: '+operation,async({page,m3Server})=>{
    await page.setViewportSize({width:1440,height:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const replies=replyButtons(page);
    const search=page.locator('#m3-search');
    const editor=page.locator('#m3-demo-draft');
    const excerpt=page.locator('#m3-reply-excerpt');
    const action=operation==='select'?replies.first():page.locator(operation==='cancel'?'#m3-cancel-reply':'#m3-reply-quote');
    await thread(page,1).click();
    await replies.last().click();
    await editor.fill('Уточню даты.');
    const saved=await excerpt.textContent();
    await thread(page,0).click();
    await replies.nth(1).click();
    await action.dispatchEvent('pointerdown');
    await search.fill('Александр');
    await search.press('Enter');
    await expect(thread(page,1)).toBeFocused();
    // The same controls now point at another recipient's messages.
    await action.dispatchEvent('click');
    expect(await excerpt.textContent()).toBe(saved);
    expect(await thread(page,1).evaluate(row=>row===document.activeElement)).toBe(true);
    await expect(editor).toHaveValue('Уточню даты.');
    await action.click();
    if(operation==='select')await expect(excerpt).toHaveText(await page.locator('#m3-msg-in').innerText());
    if(operation==='cancel')await expect(page.locator('#m3-reply-context')).toBeHidden();
    if(operation==='reveal')await expect(replies.last()).toBeFocused();
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 ignores a pending reply action behind the mobile list',async({page,m3Server})=>{
  await page.setViewportSize({width:390,height:844});
  const {unexpected,errors}=await setup(page,m3Server);
  const cancel=page.locator('#m3-cancel-reply');
  await thread(page,0).click();
  await replyButtons(page).last().click();
  const excerpt=page.locator('#m3-reply-excerpt');
  const saved=await excerpt.textContent();
  await cancel.dispatchEvent('pointerdown');
  await back(page).click();
  await cancel.dispatchEvent('click');
  await thread(page,0).click();
  expect(await excerpt.textContent()).toBe(saved);
  await cancel.click();
  await expect(page.locator('#m3-reply-context')).toBeHidden();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const change of ['quote','chat round trip']){
  test('Manager3 ignores a pending completion after a '+change,async({page,m3Server})=>{
    await page.setViewportSize({width:1440,height:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
    const prefix='Из какого';
    await thread(page,1).click();
    await editor.fill(prefix);
    await complete.dispatchEvent('pointerdown');
    if(change==='quote'){
      await replyButtons(page).nth(2).click();
      await expect(page.locator('#m3-reply-context')).toBeVisible();
    }else{
      await thread(page,0).click();
      await thread(page,1).click();
    }
    await complete.dispatchEvent('click');
    expect(await editor.inputValue()).toBe(prefix);
    await complete.click();
    expect(await editor.inputValue()).toBe(prefix+' города планируете вылет?');
    await editor.press('Control+z');
    await expect(editor).toHaveValue(prefix);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 keeps the last draft filter during unflagged intermediate input',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const filter=page.locator('.m3-draft-filter');
  await editor.fill('Проверить визу');
  await filter.click();
  await page.locator('#m3-search').fill('визу');
  await editor.focus();
  await editor.evaluate(e=>{
    e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
    e.value='';
    e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:false}));
  });
  expect(await filter.getAttribute('aria-pressed')).toBe('true');
  await expect(thread(page,0)).toBeVisible();
  // Cancel the temporary deletion, then deliberately commit an empty field.
  await editor.evaluate(e=>{
    e.value='Проверить визу';
    e.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true,data:''}));
  });
  await expect(filter).toHaveAttribute('aria-pressed','true');
  await expect(thread(page,0)).toBeVisible();
  await editor.dispatchEvent('compositionstart');
  await editor.evaluate(e=>{e.value=''});
  await editor.dispatchEvent('compositionend');
  await expect(filter).toBeHidden();
  await expect(thread(page,0)).toBeHidden();
  await expect(editor).toBeFocused();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 reopens Ideas without accepting an earlier key press',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const ideas=page.getByRole('button',{name:'Идеи',exact:true});
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  await thread(page,1).click();
  await editor.fill('Из какого');
  await ideas.click();
  await complete.dispatchEvent('keydown',{key:' '});
  await page.getByRole('button',{name:'Диалоги',exact:true}).click();
  await editor.evaluate(e=>e.setSelectionRange(2,4));
  await ideas.click();
  await complete.dispatchEvent('click');
  expect(await editor.inputValue()).toBe('Из какого');
  expect(await editor.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([2,4]);
  await complete.press('Space');
  await expect(editor).toHaveValue('Из какого города планируете вылет?');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 searches only confirmed draft text until the editor blurs',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const search=page.locator('#m3-search');
  await editor.fill('Уточнить трансфер');
  await editor.evaluate(e=>{
    e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
    e.value='Уточнить страховку';
    e.dispatchEvent(new InputEvent('input',{isComposing:true,bubbles:true}));
  });
  const query=value=>search.evaluate((e,value)=>{
    e.value=value;
    e.dispatchEvent(new Event('input',{bubbles:true}));
  },value);
  await query('страховку');
  expect(await thread(page,0).isVisible()).toBe(false);
  await query('трансфер');
  await expect(thread(page,0)).toContainText('Найдено в черновике');
  await search.focus();
  await expect(thread(page,0)).toBeHidden();
  await query('страховку');
  await expect(thread(page,0)).toBeVisible();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const finish of ['switch','switch unflagged','confirm deletion','ordinary deletion','confirm replacement']){
  test('Manager3 preserves draft ownership during an empty IME replacement: '+finish,async({page,m3Server})=>{
    await page.setViewportSize({width:1440,height:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft'), original='Проверить визу';
    await editor.fill(original);
    const previous=await editor.elementHandle();
    await editor.evaluate((e,flagged)=>{
      e.setSelectionRange(0,e.value.length,'backward');
      e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
      e.value='';
      e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:flagged,inputType:'insertCompositionText'}));
    },finish!=='switch unflagged');
    if(finish==='confirm replacement'){
      await editor.evaluate(e=>{
        e.value='Новый текст';
        e.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true,data:e.value}));
      });
    }
    if(finish==='switch'||finish==='confirm deletion'){
      await page.locator('#m3-search').focus();
      const prompt=page.locator('.m3-draft-row button');
      expect(await prompt.isVisible()).toBe(false);
      if(finish==='confirm deletion'){
        await editor.dispatchEvent('compositionend',{data:''});
        await expect(prompt).toBeVisible();
      }
    }
    if(finish==='ordinary deletion'){
      await page.locator('#m3-search').focus();
      await editor.fill('Другой текст');
      await editor.fill('');
    }
    await thread(page,1).click();
    await expect(editor).toHaveValue('');
    if(finish==='switch'){
      await thread(page,2).click();
      await thread(page,1).click();
      await expect(editor).toHaveValue('');
    }
    await editor.fill('Второй ответ');
    await previous.evaluate(e=>{
      e.value='Запоздалый ввод';
      e.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true,data:e.value}));
      e.dispatchEvent(new InputEvent('input',{bubbles:true}));
    });
    await expect(editor).toHaveValue('Второй ответ');
    await thread(page,0).click();
    const interrupted=finish.startsWith('switch');
    expect(await editor.inputValue()).toBe(interrupted?original:finish==='confirm replacement'?'Новый текст':'');
    if(interrupted){
      expect(await editor.evaluate(e=>[e.selectionStart,e.selectionEnd,e.selectionDirection])).toEqual([0,original.length,'backward']);
      await page.locator('#m3-search').fill('визу');
      await expect(thread(page,0)).toContainText('Найдено в черновике');
    }
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 ignores an unflagged arrow during IME without compositionstart',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft'),button=page.locator('.m3-draft-row button');
  await editor.focus();
  const ignored=await editor.evaluate(e=>{
    e.value='Сколько ле';
    e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true,inputType:'insertCompositionText'}));
    e.value='Сколько лет';
    e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:false,inputType:'insertCompositionText'}));
    return e.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true,cancelable:true}));
  });
  expect(ignored).toBe(true);
  await expect(editor).toHaveValue('Сколько лет');
  await expect(button).toBeHidden();
  await editor.dispatchEvent('compositionend');
  await expect(button).toBeVisible();
  await editor.press('ArrowRight');
  await expect(editor).toHaveValue('Сколько лет будет ребёнку на дату вылета?');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 keeps an ordinary deletion after a cancelled IME beforeinput',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  await editor.fill('Сколько лет ребёнку');
  const cancelled=await editor.evaluate(e=>{
    e.setSelectionRange('Сколько лет'.length,e.value.length);
    e.addEventListener('beforeinput',event=>event.preventDefault(),{once:true});
    return !e.dispatchEvent(new InputEvent('beforeinput',{
      bubbles:true,cancelable:true,isComposing:true,inputType:'insertCompositionText'
    }));
  });
  expect(cancelled).toBe(true);
  await editor.press('Backspace');
  await expect(editor).toHaveValue('Сколько лет');
  await expect(page.locator('.m3-draft-row button')).toBeVisible();
  await thread(page,1).click();
  await thread(page,0).click();
  await expect(editor).toHaveValue('Сколько лет');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const finish of [
  'switch','mobile return','confirmed deletion','different edit','append idea',
  'beforeinput switch','beforeinput mobile return','beforeinput late mobile return',
  'beforeinput late unflagged mobile return','beforeinput only','beforeinput deletion','beforeinput no type'
]){
  test('Manager3 preserves the correct text during a partial IME replacement: '+finish,async({page,m3Server})=>{
    const mobile=finish.endsWith('mobile return');
    await page.setViewportSize(mobile?{width:390,height:760}:{width:1440,height:900});
    const {unexpected,errors}=await setup(page,m3Server);
    if(mobile)await thread(page,0).click();
    const editor=page.locator('#m3-demo-draft'),search=page.locator('#m3-search');
    const prefix='🌴 Тур\nТур ',word='страховка',suffix=' завтра';
    const original=prefix+word+suffix,rest=prefix+suffix;
    const changed=rest.slice(0,-1)+'!';
    await editor.fill(original);
    const old=await editor.elementHandle();
    await old.evaluate((e,[start,end,value,mode])=>{
      e.setSelectionRange(start,end,'backward');
      if(mode.startsWith('beforeinput'))e.dispatchEvent(new InputEvent('beforeinput',{bubbles:true,isComposing:true,inputType:'insertCompositionText'}));
      else e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
      e.value=value;
      e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:mode!=='beforeinput only',
        inputType:mode==='beforeinput no type'?'':'insertCompositionText'}));
    },[prefix.length,prefix.length+word.length,finish==='different edit'?changed:rest,finish]);
    if(finish.endsWith('deletion'))await editor.dispatchEvent('compositionend',{data:''});
    if(finish==='append idea'){
      await page.getByRole('button',{name:'Идеи',exact:true}).click();
      await page.getByRole('button',{name:'Добавить в конец черновика',exact:true}).click({timeout:2000});
      const result=await editor.inputValue();
      expect(result.startsWith(original)).toBe(true);
      expect(result.length).toBeGreaterThan(original.length);
      await editor.press('Control+z');
      await expect(editor).toHaveValue(original);
    }else if(mobile){
      await page.locator('.m3-back').click();
      if(finish.startsWith('beforeinput late')){
        await old.evaluate((e,flagged)=>{
          for(const type of ['beforeinput','input']){
            e.dispatchEvent(new InputEvent(type,{
              bubbles:true,isComposing:type==='beforeinput'||flagged,inputType:'insertCompositionText'
            }));
          }
        },!finish.includes('unflagged'));
      }
      await search.fill(word);
      await expect(thread(page,0)).toContainText('Найдено в черновике',{timeout:2000});
      await thread(page,0).click();
    }else{
      await thread(page,1).click();
      await expect(editor).toHaveValue('');
    }
    await old.evaluate(e=>{
      e.value='Поздний ввод';
      e.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true,data:e.value}));
    });
    if(!mobile&&finish!=='append idea'){
      await expect(editor).toHaveValue('');
      await thread(page,0).click();
    }
    const expected=finish.endsWith('deletion')?rest:finish==='different edit'?changed:original;
    expect(await editor.inputValue()).toBe(expected);
    if(expected===original&&finish!=='append idea'){
      expect(await editor.evaluate(e=>[e.selectionStart,e.selectionEnd,e.selectionDirection]))
        .toEqual([prefix.length,prefix.length+word.length,'backward']);
    }
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

for(const early of [false,true]){
  test('Manager3 preserves a scrolled draft across interrupted IME in Ideas, early navigation '+early,async({page,m3Server})=>{
    await page.setViewportSize({width:1440,height:900});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const original='Вылет из Москвы\n'.repeat(25);
    await editor.fill(original);
    const top=await editor.evaluate(e=>{
      e.setSelectionRange(0,5,'backward');
      e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
      e.value=e.value.slice(5);
      e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true,inputType:'insertCompositionText'}));
      e.scrollTop=43;
      return e.scrollTop;
    });
    expect(top).toBeGreaterThan(0);
    if(early)await ideas.evaluate(b=>b.click());
    else await ideas.click();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    expect(await editor.inputValue()).toBe(original);
    expect(await editor.evaluate(e=>e.scrollTop)).toBe(top);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 reopens the same draft from the mobile list during an empty IME replacement',async({page,m3Server})=>{
  await page.setViewportSize({width:390,height:760});
  const {unexpected,errors}=await setup(page,m3Server);
  await thread(page,0).click();
  const editor=page.locator('#m3-demo-draft');
  await editor.fill('Проверить даты');
  const old=await editor.elementHandle();
  await old.evaluate(e=>{
    e.select();
    e.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
    e.value='';
    e.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true}));
  });
  await page.locator('.m3-back').click();
  await page.locator('.m3-draft-filter').click({timeout:2000});
  await thread(page,0).click();
  expect(await editor.inputValue()).toBe('Проверить даты');
  await old.evaluate(e=>{
    e.value='Позднее событие';
    e.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true}));
  });
  expect(await editor.inputValue()).toBe('Проверить даты');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 indexes the actual draft saved when leaving a chat after blur',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const search=page.locator('#m3-search');
  await editor.fill('Проверить страховку');
  await search.focus();
  await editor.evaluate(e=>{e.value='Проверить визу'});
  await thread(page,1).click();
  await search.fill('страховку');
  expect(await thread(page,0).isVisible()).toBe(false);
  await search.fill('визу');
  await thread(page,0).click();
  await expect(editor).toHaveValue('Проверить визу');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [320,1200]){
  test('Manager3 marks existing ideas before selection and keeps undo accurate at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:width===320?568:800});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const dialogues=page.getByRole('button',{name:'Диалоги',exact:true});
    const beach='Пляж с пологим входом в море';
    const club='Семейный отель с детским клубом';
    const first=page.getByRole('checkbox',{name:beach,exact:true});
    const second=page.getByRole('checkbox',{name:club,exact:true});
    const marker=page.locator('.m3-options').getByText('В черновике',{exact:true});
    const draft='1) ПЛЯЖ с  пологим входом в море.\n'+club+' на лето';
    await thread(page,0).click();
    await editor.fill(draft);
    await ideas.click();
    expect(await marker.count()).toBe(1);
    await expect(marker).toBeVisible();
    await expect(first).toHaveAccessibleDescription('В черновике');
    await expect(first).not.toBeChecked();
    await expect(second).toHaveAccessibleDescription('');
    await first.check();
    await second.check();
    const add=page.getByRole('button',{name:'Добавить выбранное',exact:true});
    await expect(add).toHaveAccessibleDescription('Ирина · MAX · Добавим 1 из 2 • '+club);
    await bounded(page);
    await testInfo.attach('draft-option-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await add.click();
    await expect(editor).toHaveValue(draft+'\n• '+club);
    await ideas.click();
    await expect(marker).toHaveCount(2);
    await expect(add).toBeDisabled();
    await dialogues.click();
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    await ideas.click();
    await expect(marker).toHaveCount(1);
    await expect(second).toHaveAccessibleDescription('');
    await expect(add).toBeEnabled();
    await dialogues.click();
    if(width===320)await back(page).click();
    await thread(page,1).click();
    await ideas.click();
    await expect(marker).toHaveCount(0);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 rechecks the marked options against a late edit before insertion',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const first='Пляж с пологим входом в море';
  const second='Семейный отель с детским клубом';
  await editor.fill(first);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  const beach=page.getByRole('checkbox',{name:first,exact:true});
  const club=page.getByRole('checkbox',{name:second,exact:true});
  await beach.check();
  await club.check();
  await editor.evaluate((field,text)=>{field.value=text},second);
  const add=page.getByRole('button',{name:'Добавить выбранное',exact:true});
  await add.press('Enter');
  expect(await editor.inputValue()).toBe(second);
  await expect(club).toHaveAccessibleDescription('В черновике');
  await expect(beach).toHaveAccessibleDescription('');
  await expect(add).toHaveAccessibleDescription('Ирина · MAX · Добавим 1 из 2 • '+first);
  await add.press('Enter');
  expect(await editor.inputValue()).toBe(second+'\n• '+first);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
  await expect(page.locator('.m3-options small:not(:empty)')).toHaveCount(0);
  await expect(page.locator('.m3-options input[aria-describedby]')).toHaveCount(0);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1200]){
  test('Manager3 reveals matching messages without copying draft text at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const search=page.locator('#m3-search');
    const history=page.locator('.m3-messages');
    const leave=async()=>{if(width===390)await back(page).click()};
    const marks=history.locator('mark');
    await thread(page,0).click();
    const original=await history.locator('.m3-bubble').allTextContents();
    await editor.fill('Проверить визу');
    await history.evaluate(e=>{e.scrollTop=e.scrollHeight});
    await leave();
    await thread(page,1).click();
    await leave();
    await search.fill('ТУРЦИЮ ребЕнок ребенок');
    await search.press('Enter');
    expect(await marks.allTextContents()).toEqual(['Турцию','ребёнок']);
    await expect(marks.first()).toBeInViewport({ratio:0.95});
    await expect(history.locator('.m3-bubble')).toHaveText(original);
    await expect(editor).toHaveValue('Проверить визу');
    await expect(width===390?page.locator('#m3-chat-name'):thread(page,0)).toBeFocused();
    await bounded(page);
    await testInfo.attach('message-match-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await replyButtons(page).first().click();
    await expect(page.locator('#m3-reply-excerpt')).toHaveText(original[0]);
    await expect(page.locator('#m3-reply-excerpt mark')).toHaveCount(0);
    const saved=await history.evaluate(e=>{e.scrollTop=e.scrollHeight;return e.scrollTop});
    await leave();
    await search.fill('Турцию визу');
    await thread(page,0).click();
    await expect(marks).toHaveText(['Турцию']);
    expect(await history.evaluate(e=>e.scrollTop)).toBe(saved);
    await leave();
    await search.fill('визу');
    await thread(page,0).click();
    await expect(marks).toHaveCount(0);
    await expect(history).not.toContainText('визу');
    expect(await history.evaluate(e=>e.scrollTop)).toBe(saved);
    await leave();
    await search.fill('мОрЮ?');
    await thread(page,2).click();
    await expect(marks).toHaveText(['морю?']);
    await expect(marks).toBeInViewport({ratio:0.95});
    await leave();
    await search.press('Escape');
    await expect(marks).toHaveCount(0);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 merges overlapping hits and clears highlights for a hidden result',async({page,m3Server})=>{
  await page.setViewportSize({width:1200,height:800});
  const {unexpected,errors}=await setup(page,m3Server);
  const search=page.locator('#m3-search');
  const editor=page.locator('#m3-demo-draft');
  const marks=page.locator('.m3-bubble mark');
  const original=await page.locator('.m3-bubble').allTextContents();
  await editor.fill('Виза');
  await search.fill('реб бено нок виза');
  await expect(marks).toHaveText(['ребёнок']);
  await marks.evaluate(node=>{node.dataset.same='yes'});
  await search.press('Enter');
  expect(await marks.getAttribute('data-same')).toBe('yes');
  await editor.fill('Уточню');
  await expect(thread(page,0)).toBeHidden();
  await expect(marks).toHaveCount(0);
  await editor.fill('Виза');
  await expect(marks).toHaveText(['ребёнок']);
  await search.fill('ребёнок .*');
  await expect(marks).toHaveCount(0);
  await search.fill('ребёнок');
  await expect(marks).toHaveText(['ребёнок']);
  await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
  await expect(marks).toHaveCount(0);
  await expect(page.locator('.m3-bubble')).toHaveText(original);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1200]){
  test('Manager3 previews a matching message in the list without revealing drafts at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:640});
    const {unexpected,errors}=await setup(page,m3Server);
    const search=page.locator('#m3-search');
    const list=page.locator('.m3-list');
    const caption=id=>thread(page,id).locator('.m3-thread-copy span');
    const original=await caption(0).textContent();
    await search.fill('MAX');
    await expect(caption(0)).toHaveText(original);
    await search.fill('хотим');
    expect(await list.locator('.m3-thread-copy mark').allTextContents()).toEqual(['Хотим','Хотим']);
    await expect(caption(0)).toContainText('в Турцию');
    await expect(caption(1)).toContainText('отдохнуть');
    await expect(thread(page,2)).toBeHidden();
    await bounded(page);
    await testInfo.attach('search-preview-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await search.fill('Ирина РЕБЕНОК');
    await expect(caption(0).locator('mark')).toHaveText('ребёнок');
    expect(await caption(0).evaluate(e=>{
      const hit=e.querySelector('mark').getBoundingClientRect();
      const row=e.getBoundingClientRect();
      return hit.left>=row.left&&hit.right<=row.right;
    })).toBe(true);
    await search.fill('турцию ИРИНА');
    await search.press('Enter');
    await page.locator('#m3-demo-draft').fill('Приватный комментарий');
    if(width===390)await back(page).click();
    await expect(caption(0)).toHaveText('Черновик');
    const firstHit=await page.locator('.m3-messages mark').first().elementHandle();
    await list.locator('.m3-draft-filter').click();
    expect(await firstHit.evaluate(e=>e.isConnected)).toBe(true);
    await list.locator('.m3-draft-filter').click();
    await search.fill('турцию приватный');
    await expect(caption(0)).toHaveText('Найдено в черновике');
    await expect(list).not.toContainText('Приватный');
    await search.press('Escape');
    await expect(caption(0)).toHaveText('Черновик');
    await expect(list.locator('mark')).toHaveCount(0);
    await page.evaluate(()=>window.dispatchEvent(new Event('pagehide')));
    await expect(caption(0)).toHaveText(original);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

for(const width of [320,1200]){
  test('Manager3 opens the previewed hit and cycles through message matches at '+width,async({page,m3Server},testInfo)=>{
    await page.setViewportSize({width,height:420});
    const {unexpected,errors}=await setup(page,m3Server);
    const search=page.locator('#m3-search');
    const history=page.locator('.m3-messages');
    const current=history.locator('mark[aria-current=true]');
    const nav=page.getByRole('group',{name:'Совпадения в переписке'});
    const next=nav.getByRole('button',{name:'Следующее совпадение'});
    const previous=nav.getByRole('button',{name:'Предыдущее совпадение'});
    const leave=async()=>{if(width===320)await back(page).click()};
    await thread(page,0).click();
    await history.evaluate(e=>{e.scrollTop=0});
    await leave();
    await search.fill('Ирина 200');
    await expect(thread(page,0).locator('mark')).toHaveText('200');
    await search.press('Enter');
    expect(await current.allTextContents()).toEqual(['200']);
    await expect(current).toBeInViewport({ratio:0.95});
    await expect(nav).toContainText('2 из 2');
    await next.click();
    await expect(current).toHaveText('Ирина');
    await expect(nav).toContainText('1 из 2');
    await previous.press('Enter');
    await expect(current).toHaveText('200');
    await expect(current).toBeInViewport({ratio:0.95});
    await expect(previous).toBeFocused();
    // Neither the keyboard focus ring nor the active hit should be clipped.
    expect(await previous.evaluate(button=>{
      const style=getComputedStyle(button);
      const ring=parseFloat(style.outlineWidth)+parseFloat(style.outlineOffset);
      return button.getBoundingClientRect().left-ring>=button.previousElementSibling.getBoundingClientRect().right;
    })).toBe(true);
    expect(await current.evaluate(mark=>{
      const box=mark.getBoundingClientRect();
      const viewport=mark.closest('.m3-messages').getBoundingClientRect();
      return box.top-3>=viewport.top&&box.bottom+3<=viewport.bottom;
    })).toBe(true);
    await bounded(page);
    await testInfo.attach('match-navigation-'+width,{body:await page.screenshot(),contentType:'image/png'});
    await leave();
    const saved=await current.elementHandle();
    await search.fill('200 ИРИНА');
    expect(await saved.evaluate(e=>e.isConnected)).toBe(true);
    await thread(page,0).click();
    await expect(current).toHaveText('200');
    await leave();
    await search.fill('посмотрим');
    await thread(page,1).click();
    await expect(nav).toContainText('1 из 2');
    await next.click();
    await expect(page.locator('#m3-msg-last mark[aria-current=true]')).toHaveText('посмотрим');
    await expect(page.locator('#m3-demo-draft')).toHaveValue('');
    await leave();
    await search.fill('вдвоем');
    await search.press('Enter');
    await expect(nav).toBeHidden();
    await expect(history.locator('mark')).toHaveText('вдвоём');
    await leave();
    await search.press('Escape');
    await expect(history.locator('mark')).toHaveCount(0);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 keeps focus on the match controls when the chat narrows',async({page,m3Server})=>{
  await page.setViewportSize({width:1200,height:640});
  const {unexpected,errors}=await setup(page,m3Server);
  const search=page.locator('#m3-search');
  const previous=page.getByRole('button',{name:'Предыдущее совпадение'});
  await search.fill('Ирина 200');
  await previous.focus();
  await expect(previous).toBeFocused();
  await page.setViewportSize({width:390,height:640});
  expect(await previous.isVisible()).toBe(true);
  await expect(previous).toBeFocused();
  await previous.press('Enter');
  await expect(page.locator('.m3-messages mark[aria-current=true]')).toHaveText('Ирина');
  await back(page).click();
  await expect(search).toHaveValue('Ирина 200');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1200]){
  test('Manager3 avoids repeating a finished question in suggestions and option lists at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:760});
    const {unexpected,errors}=await setup(page,m3Server);
    const editor=page.locator('#m3-demo-draft');
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
    const question='Сколько лет будет ребёнку на дату вылета';
    if(width===390)await thread(page,0).click();
    for(const last of ['.','!','', '…']){
      const draft='Ирина, '+question.replace('ё','е').replace(' лет','\u00a0 лет')+last+'\nСколько лет';
      await editor.fill(draft);
      expect(await complete.isVisible(),last).toBe(false);
      await ideas.click();
      await expect(page.locator('.m3-idea')).toContainText('Вопрос уже в черновике.');
      const choice=page.locator('.m3-options input:visible').first();
      await choice.check();
      await expect(page.locator('.m3-add-both')).toBeHidden();
      await choice.uncheck();
      await page.getByRole('button',{name:'Открыть черновик',exact:true}).click();
      await expect(editor).toHaveValue(draft);
    }
    // A missing question mark can still be inserted on its own, in either view.
    const addressed='Ирина, '+question;
    await editor.fill(addressed);
    await expect(complete).toHaveText('…?',{timeout:1000});
    await complete.click();
    await expect(editor).toHaveValue(addressed+'?');
    await editor.press('Control+z');
    await expect(editor).toHaveValue(addressed);
    await ideas.click();
    await complete.click();
    await expect(editor).toHaveValue(addressed+'?');
    await editor.press('Control+z');
    await expect(editor).toHaveValue(addressed);
    await ideas.click();
    const option=page.locator('.m3-options input:visible').first();
    await option.check();
    await page.locator('.m3-add-both').click();
    expect((await editor.inputValue()).startsWith(addressed+'?\n')).toBe(true);
    await editor.press('Control+z');
    await expect(editor).toHaveValue(addressed);
    // Preserve suggestions after reported speech, word fragments and longer questions.
    for(const other of ['Не знаю, сколько лет будет ребёнку на дату вылета.', 'Не'+question.toLowerCase()+'?']){
      await editor.fill(other+'\nСколько лет');
      expect(await complete.isVisible(),other).toBe(true);
    }
    await editor.fill(question+' из Москвы\nСколько лет');
    await expect(complete).toBeVisible();
    await complete.click();
    await expect(editor).toHaveValue(question+' из Москвы\n'+question+'?');
    await editor.press('Control+z');
    await expect(editor).toHaveValue(question+' из Москвы\nСколько лет');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 keeps a visible completion stable across blur and repeated selection events',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  await editor.fill('Сколько лет');
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  await expect(complete).toBeVisible();
  const mutations=await complete.evaluate(button=>{
    const observer=new MutationObserver(()=>{});
    observer.observe(button.parentNode,{attributes:true,childList:true,subtree:true});
    const field=document.getElementById('m3-demo-draft');
    for(let n=0;n<6;n++){
      field.blur();
      field.focus();
      document.dispatchEvent(new Event('selectionchange'));
    }
    const changes=observer.takeRecords().map(record=>record.attributeName);
    observer.disconnect();
    return changes;
  });
  expect(mutations).toEqual([]);
  await complete.click();
  await expect(editor).toHaveValue('Сколько лет будет ребёнку на дату вылета?');
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1440]){
  test('Manager3 previews the exact reply on demand and clears it on return at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:width===390?520:900});
    const {unexpected,errors}=await setup(page,m3Server);
    if(width===390)await thread(page,0).click();
    const editor=page.locator('#m3-demo-draft');
    const draft='Ирина, <b>здравствуйте</b>!\nСколько лет';
    const question=' будет ребёнку на дату вылета?';
    const beach='Пляж с пологим входом в море',club='Семейный отель с детским клубом';
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const preview=page.locator('.m3-answer-preview');
    const summary=preview.locator('summary'),text=preview.locator('p');
    await editor.fill(draft);
    await ideas.click();
    await expect(preview).toBeHidden();
    await page.getByRole('checkbox',{name:beach}).check();
    await expect(summary).toBeVisible({timeout:1200});
    await expect(preview).not.toContainText('здравствуйте');
    await summary.click();
    await expect(text).toHaveText(draft+question+'\n• '+beach);
    await expect(text.locator('b')).toHaveCount(0);
    await page.getByRole('checkbox',{name:club}).check();
    const final=draft+question+'\n• '+beach+'\n• '+club;
    expect(await text.textContent()).toBe(final);
    await expect(editor).toHaveValue(draft);
    await bounded(page);
    await summary.click();
    await expect(text).toBeEmpty();
    await summary.click();
    await questionOptions(page).click();
    await expect(editor).toHaveValue(final);
    await expect(text).toBeEmpty();
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    await ideas.click();
    await expect(text).toBeHidden();
    await summary.click();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    await expect(text).toBeEmpty();
    if(width===390)await page.locator('.m3-back').click();
    await thread(page,1).click();
    await ideas.click();
    await page.getByRole('checkbox').first().check();
    await expect(text).toBeEmpty();
    await summary.click();
    await expect(text).toContainText('Из какого города');
    await expect(text).not.toContainText('Ирина');
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 accepts only the visible question suffix with a plain right arrow at the end',async({page,m3Server})=>{
  await page.setViewportSize({width:1440,height:900});
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const button=page.locator('.m3-draft-row button');
  const prefix='Сколько лет',suffix=' будет ребёнку на дату вылета?';
  await editor.focus();
  await page.keyboard.press('ArrowRight');
  await expect(editor).toHaveValue('');
  await expect(button).not.toHaveAttribute('aria-keyshortcuts','ArrowRight');
  await page.keyboard.insertText(prefix);
  await expect(button).toBeVisible();
  await expect(button).toHaveText('…'+suffix);
  await expect(button).toHaveAttribute('title',/→/);
  await expect(button).toHaveAttribute('aria-keyshortcuts','ArrowRight');
  await page.keyboard.press('ArrowRight');
  await expect(editor).toHaveValue(prefix+suffix);
  await expect(editor).toBeFocused();
  await page.keyboard.press('Control+z');
  await expect(editor).toHaveValue(prefix);
  await editor.press('Control+End');
  await expect(button).toBeVisible();
  const untouched=await editor.evaluate(field=>{
    const arrow=options=>field.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true,cancelable:true,...options}));
    const original=field.value;
    for(const flag of ['repeat','isComposing','shiftKey','altKey','metaKey','ctrlKey']){
      if(!arrow({[flag]:true})||field.value!==original)return flag;
    }
    field.setSelectionRange(0,original.length);
    if(!arrow()||field.value!==original)return 'selection';
    field.setSelectionRange(1,1);
    if(!arrow()||field.value!==original)return 'middle';
    // A silent change can still match the same suffix.
    field.value='Ирина, '+original;
    if(!arrow()||field.value!=='Ирина, '+original)return 'changed draft';
    field.value=original;
    field.dispatchEvent(new CompositionEvent('compositionstart',{bubbles:true}));
    if(!arrow()||field.value!==original)return 'composition';
    field.dispatchEvent(new CompositionEvent('compositionend',{bubbles:true}));
    return 'ok';
  });
  expect(untouched).toBe('ok');
  await editor.press('Tab');
  await expect(button).toBeFocused();
  await expect(editor).toHaveValue(prefix);
  const previous=await editor.elementHandle();
  await thread(page,1).click();
  await editor.fill('Из какого');
  await previous.evaluate(field=>field.dispatchEvent(new KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true,cancelable:true})));
  await previous.dispose();
  await expect(editor).toHaveValue('Из какого');
  await thread(page,0).click();
  await expect(editor).toHaveValue(prefix);
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

test('Manager3 previews only new options for a long draft and forgets the text on pagehide',async({page,m3Server})=>{
  await page.setViewportSize({width:390,height:420});
  const {unexpected,errors}=await setup(page,m3Server);
  await thread(page,0).click();
  const editor=page.locator('#m3-demo-draft');
  const draft='я'.repeat(3920)+'\n1) Пляж с пологим входом в море';
  await editor.fill(draft);
  await page.getByRole('button',{name:'Идеи',exact:true}).click();
  await page.getByRole('checkbox',{name:'Пляж с пологим входом в море'}).check();
  const preview=page.locator('.m3-answer-preview');
  await expect(preview).toBeHidden();
  const club=page.getByRole('checkbox',{name:'Семейный отель с детским клубом'});
  await club.check();
  await expect(questionOptions(page)).toBeHidden();
  await preview.locator('summary').click();
  const result=preview.locator('p');
  await expect(result).toHaveText(draft+'\n• Семейный отель с детским клубом');
  expect(await result.evaluate(e=>e.scrollWidth<=e.clientWidth+1&&e.scrollTop>0)).toBe(true);
  await bounded(page);
  await club.uncheck();
  await expect(result).toBeEmpty();
  await club.check();
  await preview.locator('summary').click();
  await expect(result).not.toBeEmpty();
  await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));
  await expect(result).toBeEmpty();
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1440]){
  test('Manager3 completes a polite request in place and preserves it in Ideas at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:760});
    const {unexpected,errors}=await setup(page,m3Server);
    if(width===390)await thread(page,0).click();
    const editor=page.locator('#m3-demo-draft');
    const draft='Ирина, добрый день! Подскажите, пожалуйста, сколько лет';
    const tail=' будет ребёнку на дату вылета?';
    const beach='Пляж с пологим входом в море';
    await editor.fill(draft);
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    await page.getByRole('checkbox',{name:beach}).check();
    const preview=page.locator('.m3-answer-preview');
    await preview.locator('summary').click();
    const final=draft+tail+'\n• '+beach;
    await expect(preview.locator('p')).toHaveText(final,{timeout:1000});
    await expect(editor).toHaveValue(draft);
    await questionOptions(page).click();
    expect(await editor.inputValue()).toBe(final);
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
    await expect(complete).toHaveText('…'+tail);
    await editor.press('ArrowRight');
    await expect(editor).toHaveValue(draft+tail);
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    await bounded(page);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 keeps polite completions tied to the active recipient and question',async({page,m3Server})=>{
  const {unexpected,errors}=await setup(page,m3Server);
  const editor=page.locator('#m3-demo-draft');
  const complete=page.getByRole('button',{name:'Дополнить вопрос',exact:true});
  for(const line of ['Елена, подскажите, сколько лет','Ирина сказала, подскажите, сколько лет',
    'Не подскажите, сколько лет','Подскажите, пожалуйста, ск','Подскажите, сколько\nлет',
    'Ирина, подскажите, сколько лет будет ребёнку на дату вылета.\nСколько лет']){
    await editor.fill(line);
    expect(await complete.isVisible(),line).toBe(false);
  }
  for(const [id,start,end] of [
    [0,'Скажите, сколько лет',' будет ребёнку на дату вылета?'],
    [0,'Ирина, подскажите, сколько лет',' будет ребёнку на дату вылета?'],
    [1,'Подскажите пожалуйста,\u00a0 из какого',' города планируете вылет?'],
    [2,'Уточните, пожалуйста, СКОЛЬКО минут',' готовы идти до пляжа?']
  ]){
    await thread(page,id).click();
    await editor.fill(start);
    await expect(complete).toHaveText('…'+end,{timeout:1000});
    await complete.click();
    await expect(editor).toHaveValue(start+end);
    await editor.press('Control+z');
    await expect(editor).toHaveValue(start);
  }
  expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
});

for(const width of [390,1440]){
  test('Manager3 keeps pasted list items once and respects qualifiers at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:760});
    const {unexpected,errors}=await setup(page,m3Server);
    if(width===390)await thread(page,0).click();
    const editor=page.locator('#m3-demo-draft');
    const beach='Пляж с пологим входом в море',club='Семейный отель с детским клубом',flat='Апартаменты с кухней у пляжа';
    const draft='Сколько лет будет ребёнку на дату вылета?\n* '+beach+';\n▪\u00a0'+club+' .\n◦ '+flat+' на июнь;\n'+flat+'?';
    await editor.fill(draft);
    await page.getByRole('button',{name:'Идеи',exact:true}).click();
    const choice=name=>page.getByRole('checkbox',{name,exact:true});
    for(const text of [beach,club,flat])await choice(text).check();
    const add=page.getByRole('button',{name:'Добавить выбранное',exact:true});
    await expect(add).toHaveAccessibleDescription('Ирина · MAX · Добавим 1 из 3 • '+flat,{timeout:1000});
    await expect(choice(beach)).toHaveAccessibleDescription('В черновике');
    await expect(choice(club)).toHaveAccessibleDescription('В черновике');
    const result=draft+'\n• '+flat;
    const preview=page.locator('.m3-answer-preview');
    await preview.locator('summary').click();
    // The details toggle updates the text asynchronously. Compare exact whitespace.
    await expect.poll(()=>preview.locator('p').textContent()).toBe(result);
    await add.click();
    await expect(editor).toHaveValue(result);
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

for(const width of [390,1440]){
  test('Manager3 keeps the chosen option order across chats and undo at '+width,async({page,m3Server})=>{
    await page.setViewportSize({width,height:760});
    const {unexpected,errors}=await setup(page,m3Server);
    if(width===390)await thread(page,0).click();
    const editor=page.locator('#m3-demo-draft');
    const beach='Пляж с пологим входом в море',club='Семейный отель с детским клубом',flat='Апартаменты с кухней у пляжа';
    const draft='Ирина, предлагаю:\n• '+club;
    const ideas=page.getByRole('button',{name:'Идеи',exact:true});
    const choice=name=>page.getByRole('checkbox',{name,exact:true});
    const add=page.getByRole('button',{name:'Добавить выбранное',exact:true});
    const preview=page.locator('.m3-answer-preview');
    await editor.fill(draft);
    await ideas.click();
    await choice(flat).check();
    await choice(club).check();
    await choice(beach).press('Space');
    await expect(add).toHaveAccessibleDescription('Ирина · MAX · Добавим 2 из 3 • '+flat+' • '+beach,{timeout:1500});
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    if(width===390)await page.locator('.m3-back').click();
    await thread(page,1).click();
    await ideas.click();
    await expect(page.getByRole('checkbox').first()).not.toBeChecked();
    await page.getByRole('button',{name:'Диалоги',exact:true}).click();
    if(width===390)await page.locator('.m3-back').click();
    await thread(page,0).click();
    await ideas.click();
    const question=await page.locator('#m3-idea-question').textContent();
    const ordered='\n• '+flat+'\n• '+beach;
    await preview.locator('summary').click();
    await expect.poll(()=>preview.locator('p').textContent()).toBe(draft+'\n'+question+ordered);
    await questionOptions(page).click();
    await expect(editor).toHaveValue(draft+'\n'+question+ordered);
    await editor.press('Control+z');
    await expect(editor).toHaveValue(draft);
    await ideas.click();
    await add.dispatchEvent('pointerdown');
    await choice(flat).uncheck();
    await choice(flat).check();
    await add.dispatchEvent('click');
    await expect(editor).toHaveValue(draft);
    await add.click();
    await expect(editor).toHaveValue(draft+'\n• '+beach+'\n• '+flat);
    expect(m3Server.unexpected).toEqual([]);expect(unexpected).toEqual([]);expect(errors).toEqual([]);
  });
}

test('Manager3 shell skips the demo editor and keeps the search text when Escape closes settings',async({page})=>{
  const errors=[],requests=[];
  page.on('pageerror',error=>errors.push(error.message));
  page.on('request',req=>requests.push(req.url()));
  await page.setContent('<body class="manager3" data-view="dialogues">'+
    '<nav class="m3-nav"><button data-view="dialogues">Диалоги</button><button data-view="ideas">Идеи</button></nav>'+
    '<details class="m3-menu"><summary>Настройки</summary></details>'+
    '<section data-panel="dialogues" id="m3-inbox"><input type="search" value="май"></section>'+
    '<section data-panel="ideas" hidden><div class="m3-empty">Пока нет идей</div></section></body>');
  await page.addScriptTag({content:assets.get('manager3.js').body.toString()});
  await page.getByRole('button',{name:'Идеи'}).click();
  await expect(page.locator('.m3-empty')).toBeVisible();
  await page.getByRole('button',{name:'Диалоги'}).click();
  await page.locator('summary').click();
  const search=page.getByRole('searchbox');
  await search.focus();
  await search.press('Shift+Escape');
  await expect(page.locator('details')).toHaveAttribute('open','');
  await search.fill('май');
  await search.press('Escape');
  await expect(page.locator('summary')).toBeFocused({timeout:1200});
  await expect(search).toHaveValue('май');
  await expect(page.locator('.m3-idea,#m3-demo-draft')).toHaveCount(0);
  expect(errors).toEqual([]);
  expect(requests).toEqual([]);
});
