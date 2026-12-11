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

const thread = (page, id) => page.locator(`[data-demo-thread="${id}"]`);
const back = (page) => page.getByRole('button', {name:'Вернуться к диалогам'});
const selection = (editor) => editor.evaluate(({selectionStart, selectionEnd, selectionDirection}) =>
  ({selectionStart, selectionEnd, selectionDirection}));
const replyButtons = page => page.locator('.m3-messages [data-m3-reply]');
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
    await expect(thread(page,2)).toContainText('Можно ближе к морю?');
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
