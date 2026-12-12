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
