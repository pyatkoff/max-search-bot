'use strict';
// Only #2087 assets and synthetic transport on #2093. #2096 supplies only the alternative read profile.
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
  `,origin],{cwd:root+'/active',encoding:'utf8'}));
}

// Call the installed PHP port, never the APP bootstrap. No DB, sessions or providers.
function project(full, snapshot, previous='') {
  const php=`
    require 'services/Manager3ReadPortV1.php';
    require 'services/Manager3ReadV1.php';
    $input=json_decode(stream_get_contents(STDIN),true,32,JSON_THROW_ON_ERROR);
    $port=new class($input) implements Manager3ReadPortV1 {
      public function __construct(private array $data) {}
      public function session():array {throw new LogicException();}
      public function inbox(string $csrf,string $binding):array {throw new LogicException();}
      public function attachment(string $csrf,string $binding,int $id,int $message,int $index,string $revision):array {
        throw new LogicException();
      }
      public function conversation(string $csrf,string $binding,int $id):array {
        if($id!==$this->data['conversation']['id'] || $csrf!==str_repeat('a',48) || $binding!==str_repeat('b',64))
          throw new LogicException();
        return $this->data;
      }
    };
    $profile=json_decode(file_get_contents($argv[1].'/manager3/read-profile.json'),true,4,JSON_THROW_ON_ERROR);
    try {
      echo json_encode(Manager3ReadV1::read($port,str_repeat('a',48),str_repeat('b',64),
        $input['conversation']['id'],$profile['transcript'],$argv[2]),JSON_THROW_ON_ERROR);
    } catch (UnexpectedValueException $e) { echo json_encode($e->getMessage()); }
  `;
  return JSON.parse(execFileSync('php',['-r',php,full?'proposed':'active',previous],
    {cwd:root,input:JSON.stringify(snapshot),encoding:'utf8'}));
}

function checkRepresentation(full,body) {
  if(full) {
    expect(body.same_transcript).toBeUndefined();
    expect(body.messages.map(m=>m.id)).toEqual([41,42]);
  } else {
    expect(body.same_transcript).toBe(true);
    expect(body.messages).toBeUndefined();
  }
}

for(const width of [390,1160]) for(const forward of [true,false]) {
  for (const caret of [false,true]) checkReturn(width,forward,caret);
}

function checkReturn(width,forward,caret) {
  const scenario=caret?'caret across read profiles':'callback, namesakes, edit and cleanup';
  test('Manager3 '+scenario+' '+width+' '+(forward?'conditional-full-conditional':'full-conditional-full'),async({page})=>{
    test.setTimeout(35000);
    page.setDefaultTimeout(6000);
    const {html,assets}=corePage();
    const files=new Map();
    for(const [name,hash] of Object.entries(hashes)){
      const [href,body]=assets[name];
      expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(hash);
      files.set(new URL(href,origin).href,{body,contentType:name.endsWith('.js')?'application/javascript':'text/css'});
    }
    const errors=[],calls=[],unexpected=[];
    page.on('pageerror',error=>errors.push(error.message));
    const binding='b'.repeat(64),csrf='a'.repeat(48);
    const rows=[{id:7,channel:'telegram'},{id:8,channel:'max'}].map(row=>({
      ...row,display_name:'Мария',project_key:'anytour',last_preview_text:row.id===7?'Май':'Июнь'
    }));
    const message=(id,conversation_id,text)=>({id,conversation_id,text,sender_type:'customer',
      created_at:new Date(Date.now()-4000).toISOString().replace(/\.\d{3}Z$/,'Z')});
    const question=message(41,7,'Можно в мае?');
    const button={...message(42,7,''),service_action:{type:'callback',label:'Выбрана дата'}};
    const first='Уточните дату в мае.', second='Есть ли багаж?', fresh='Уточню норму багажа.';
    const mine='Проверяю условия поездки.', other='Уточняю даты июня.';
    function detail(index,messages,draft=null,source=null) {
      return {ok:true,viewer_id:2,conversation:rows[index],messages,history:{mode:'latest',has_more:false},
        current_source_id:source,ghost_audit:draft?{state:'ready',draft,viewer_id:2,conversation_id:rows[index].id,
          last_tourist_message_id:source,latest_message_id:messages.at(-1).id,
          expires_at:new Date(Date.now()+90000).toISOString().slice(0,19).replace('T',' ')}:null};
    }
    const initial=detail(0,[question,button]);
    const [body,hash]=project(!forward,initial);
    const [pending,still]=project(forward,initial,hash);
    const [ready,again]=project(!forward,detail(0,[question,button],first,41),hash);
    checkRepresentation(forward,pending);
    checkRepresentation(!forward,ready);
    expect(still).toBe(hash);
    expect(again).toBe(hash);
    const otherChat=detail(1,[message(51,8,'Когда в июне?')],other,51);
    const returned=detail(0,[question,button,message(43,7,second)],fresh,43);
    if (!caret) {
      const mixed=detail(1,otherChat.messages,first,51);
      mixed.ghost_audit.conversation_id=7;
      expect(project(true,mixed)).toBe('inconsistent_manager3_snapshot');
    }
    const replies=[[!forward,body,hash],[forward,pending,hash],[!forward,ready,hash],
      [forward,...project(forward,otherChat)],[!forward,...project(!forward,returned)]];
    let resume;
    const editing=new Promise(resolve=>{resume=resolve});
    await page.route('**/*',async route=>{
      const req=route.request(),url=req.url();
      if(url===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
      if(files.has(url))return route.fulfill(files.get(url));
      const reject=()=>{unexpected.push(new URL(url).pathname);return route.abort()};
      if(url!==origin+'/manager/manager3-read.php'||req.method()!=='POST')return reject();
      const data=req.postDataJSON(),headers={'Cache-Control':'no-store','X-Manager3-Read':'1'};
      if(data.action==='session')return route.fulfill({headers,json:{ok:true,actorId:2,csrf,binding}});
      if(req.headers()['x-manager3-binding']!==binding||data.csrf!==csrf)return reject();
      if(data.action==='inbox')return route.fulfill({headers,json:{ok:true,viewer_id:2,conversations:rows}});
      const n=calls.length;
      if(data.action!=='conversation'||data.conversation_id!==[7,7,7,8,7,8][n])return reject();
      calls.push([data.conversation_id,req.headers()['x-manager3-transcript']]);
      if(n===1)await editing;
      if(n===5)return route.fulfill({status:forward?503:403,headers,json:{ok:false,error:'unavailable'}});
      const [full,json,digest]=replies[n];
      headers['X-Manager3-Profile']=full?'full':'conditional';
      return route.fulfill({headers:{...headers,'X-Manager3-Transcript':digest},json});
    });
    await page.setViewportSize({width,height:800});
    await page.goto(origin+'/manager3/');
    const search=page.locator('.m3in-search'),list=page.locator('.m3in-row');
    const editor=page.locator('.m3in-compose'),field=editor.locator('textarea');
    const trip=editor.getByLabel('Поездка',{exact:true});
    const open=page.locator('.m3in-write');
    const ghost=page.locator('#m3in-ghost-text');
    const checkMine=async()=>{
      await expect(editor.locator('.m3in-identity strong')).toHaveText('Мария · Telegram');
      await expect(trip).toHaveValue('1');
      await expect(field).toBeFocused();
      if (caret) {
        expect(await field.evaluate(e=>[e.value,e.selectionStart,e.selectionEnd])).toEqual([mine,9,9]);
        return;
      }
      expect(await field.evaluate(e=>[e.value,e.selectionStart,e.selectionEnd,e.selectionDirection]))
        .toEqual([mine,4,13,'backward']);
    };
    const switchTo=async channel=>{
      await page.keyboard.press('Escape');
      await expect(editor).toBeHidden();
      if(width<700)await page.locator('.m3in-switch').click();
      await expect(search).toHaveValue('Мария');
      await list.filter({hasText:channel}).click();
    };
    await search.fill('Мария');
    await expect(list).toHaveCount(2);
    await list.filter({hasText:'Telegram'}).click();
    try {
      await open.click();
      await field.fill('Первая поездка.');
      await trip.selectOption('new');
      await field.fill(mine);
      if (caret) await field.evaluate(e=>e.setSelectionRange(9,9));
      else await field.evaluate(e=>e.setSelectionRange(4,13,'backward'));
    } finally { resume(); }
    await expect(ghost).toHaveText(first,{timeout:11000});
    await checkMine();
    await switchTo('MAX');
    await expect(ghost).toHaveText(other);
    await open.click();
    await expect(editor.locator('.m3in-identity strong')).toHaveText('Мария · MAX');
    await expect(field).toHaveValue('');
    await editor.getByText('Вставить Ghost',{exact:true}).click();
    await expect(field).toHaveValue(other);
    await switchTo('Telegram');
    await expect(ghost).toHaveText(fresh);
    await expect(page.locator('.m3in-history')).toContainText(second);
    await open.click();
    await checkMine();
    if (caret) {
      // Verify what the next keystroke actually edits, including after a trip switch.
      await page.keyboard.insertText('ещё ');
      await expect(field).toHaveValue('Проверяю ещё условия поездки.');
    }
    await trip.selectOption('0');
    await expect(field).toHaveValue('Первая поездка.');
    if (caret) {
      await trip.selectOption('1');
      await expect(field).toHaveValue('Проверяю ещё условия поездки.');
      expect(await field.evaluate(e=>[e.selectionStart,e.selectionEnd])).toEqual([13,13]);
    }
    await switchTo('MAX');
    await expect(page.locator('.m3in-notice')).toContainText('Не удалось открыть диалоги.');
    await expect(page.locator('dialog,.m3in-row,.m3in-bubble,.m3in-ghost')).toHaveCount(0);
    await expect(search).toHaveValue('');
    expect(calls).toEqual([[7,undefined],[7,hash],[7,hash],[8,undefined],[7,undefined],[8,undefined]]);
    expect({unexpected,errors}).toEqual({unexpected:[],errors:[]});
  });
}

async function fillTrip(group,hotel,base,bag='included') {
  for (const [name,value] of Object.entries({hotel,base,depart:'2097-05-11',back:'2097-05-18',outbound:'SU 101',inbound:'SU 102'}))
    await group.locator('[data-trip='+name+']').fill(value);
  await group.locator('select').selectOption(bag);
}

// A compatible projection change may omit the transcript. Only an actual change
// to the conversation should revoke the current review in this open editor.
for(const width of [390,1160]) for(const forward of [true,false]) {
  test('Manager3 quote continuity '+width+' '+(forward?'conditional-full-conditional':'full-conditional-full'),async({page})=>{
    test.setTimeout(35000);
    page.setDefaultTimeout(8000);
    const {html,assets}=corePage();
    const files=new Map();
    for(const [name,hash] of Object.entries(hashes)){
      const [href,body]=assets[name];
      expect(crypto.createHash('sha256').update(body).digest('hex')).toBe(hash);
      files.set(new URL(href,origin).href,{body,contentType:name.endsWith('.js')?'application/javascript':'text/css'});
    }
    const errors=[],calls=[],unexpected=[];
    page.on('pageerror',error=>errors.push(error.message));
    const binding='b'.repeat(64),csrf='a'.repeat(48);
    const conversation={id:7,channel:'telegram',project_key:'anytour',display_name:'Мария'};
    const rows=[{...conversation,last_preview_text:'Май'}];
    const message=(id,conversation_id,text)=>({id,conversation_id,text,sender_type:'customer',
      created_at:new Date(Date.now()-4000).toISOString().replace(/\.\d{3}Z$/,'Z')});
    const question=message(41,7,'Можно в мае?');
    const button={...message(42,7,''),service_action:{type:'callback',label:'Выбрана дата'}};
    const next=message(43,7,'А на неделю позже?');
    const initial={ok:true,viewer_id:2,conversation,history:{mode:'latest',has_more:false},
      messages:[question,button],current_source_id:null,ghost_audit:null};
    const changed={...initial,messages:[question,button,next]};
    const [first,digest]=project(!forward,initial);
    const [same,continued]=project(forward,initial,digest);
    checkRepresentation(forward,same);
    expect(continued).toBe(digest);
    const [fresh,updated]=project(!forward,changed,digest);
    expect(updated).not.toBe(digest);
    expect(fresh.messages.at(-1).id).toBe(43);
    const replies=[[first,digest],[same,continued],[fresh,updated],project(!forward,changed)];
    let releaseMatching,releaseChanged;
    const approved=new Promise(resolve=>{releaseMatching=resolve});
    const observed=new Promise(resolve=>{releaseChanged=resolve});
    await page.route('**/*',async route=>{
      const req=route.request(),url=req.url();
      if(url===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
      if(files.has(url))return route.fulfill(files.get(url));
      const reject=()=>{unexpected.push(new URL(url).pathname);return route.abort()};
      if(url!==origin+'/manager/manager3-read.php'||req.method()!=='POST')return reject();
      const data=req.postDataJSON(),headers={'Cache-Control':'no-store','X-Manager3-Read':'1'};
      if(data.action==='session')return route.fulfill({headers,json:{ok:true,actorId:2,csrf,binding}});
      if(req.headers()['x-manager3-binding']!==binding||data.csrf!==csrf)return reject();
      if(data.action==='inbox')return route.fulfill({headers,json:{ok:true,viewer_id:2,conversations:rows}});
      const n=calls.length;
      if(data.action!=='conversation'||data.conversation_id!==7||n>=replies.length)return reject();
      calls.push(req.headers()['x-manager3-transcript']);
      if(n===1)await approved;
      if(n===2)await observed;
      const [json,hash]=replies[n];
      headers['X-Manager3-Profile']=(n===1?forward:!forward)?'full':'conditional';
      return route.fulfill({headers:{...headers,'X-Manager3-Transcript':hash},json});
    });
    await page.setViewportSize({width,height:800});
    await page.goto(origin+'/manager3/');
    const dialog=page.locator('.m3in-compose'),field=dialog.locator('textarea');
    const check=dialog.locator('.m3in-check'),answer=dialog.locator('.m3in-answer');
    const toggle=dialog.locator('.m3in-trip-toggle'),group=dialog.locator('fieldset');
    const mine='У отеля песчаный пляж.';
    const input=key=>dialog.locator('[data-trip='+key+']');
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    try {
      await field.fill(mine);
      await toggle.click();
      await input('people').fill('2');
      await fillTrip(group,'У моря','209000','extra');
      await input('outFee').fill('3000');
      await input('inFee').fill('2000');
      await dialog.locator('.m3in-trip-apply').click();
      await check.click();
      await expect(answer).toContainText('214 000');
      const accepted=await answer.textContent();
      releaseMatching();
      // A third detail request proves the matching response was consumed.
      await expect.poll(()=>calls.length,{timeout:9000}).toBe(3);
      await expect(answer).toBeVisible();
      expect(await answer.textContent()).toBe(accepted);
      await expect(check).toBeEnabled();
    } finally {releaseMatching();releaseChanged();}
    await expect(dialog.locator('.m3in-warning')).toContainText('Диалог изменился');
    await expect(answer).toBeEmpty();
    await expect(dialog.locator('.m3in-trip-receipt')).toBeEmpty();
    await expect(check).toBeDisabled();
    await expect(field).toHaveValue(mine);
    await dialog.getByText('К диалогу',{exact:true}).click();
    await page.locator('.m3in-recheck').click();
    await page.locator('.m3in-write').click();
    await expect(dialog.locator('.m3in-question')).toHaveText(next.text);
    await expect(field).toHaveValue(mine);
    await expect(check).toBeDisabled();
    await expect(toggle).toHaveText('Проверить подборку');
    await toggle.click();
    for(const [key,value] of Object.entries({people:'2',hotel:'У моря',base:'209000',outFee:'3000',inFee:'2000'}))
      await expect(input(key)).toHaveValue(value);
    await expect(dialog.locator('.m3in-trip-result')).toContainText('214 000');
    expect(calls).toEqual([undefined,digest,digest,undefined]);
    expect({unexpected,errors}).toEqual({unexpected:[],errors:[]});
  });
}
