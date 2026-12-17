'use strict';
// Synthetic fare regression. Intercept all requests and load the actual PHP bundles.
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

async function fillTrip(group,hotel,base,bag='included') {
  for (const [name,value] of Object.entries({hotel,base,depart:'2097-05-11',back:'2097-05-18',outbound:'SU 101',inbound:'SU 102'}))
    await group.locator('[data-trip='+name+']').fill(value);
  await group.locator('select').selectOption(bag);
}

for(const width of [390,1160]) for(const full of [false,true]) for(const fixed of [false,true]){
  test('Manager3 copied group fares '+width+' '+(full?'full':'conditional')+' '+(fixed?'candidate':'baseline'),async({page})=>{
    const original=corePage('active');
    const {html,assets}=fixed?corePage('candidate'):original;
    const files=new Map();
    for(const [name,hash] of Object.entries(hashes)){
      const expected=original.assets[name][1];
      expect(crypto.createHash('sha256').update(expected).digest('hex')).toBe(hash);
      const [href,body]=assets[name];
      if(fixed && name==='reader.js'){
        const before='[ \\u00a0\\u202f]';
        const after='[ \\u00a0\\u2009\\u202f]';
        expect(body!==expected).toBe(true);
        expect(body===expected.replace(before,after)).toBe(true);
        console.log('candidate reader.js '+crypto.createHash('sha256').update(body).digest('hex'));
      }else expect(body===expected).toBe(true);
      files.set(new URL(href,origin).href,{body,contentType:name.endsWith('.js')?'application/javascript':'text/css'});
    }
    const errors=[],calls=[],unexpected=[];
    page.on('pageerror',e=>errors.push(e.message));
    const binding='b'.repeat(64),csrf='a'.repeat(48);
    const conversation={id:7,channel:'telegram',display_name:'Мария',project_key:'anytour'};
    const messages=[{id:41,conversation_id:7,sender_type:'customer',text:'Сколько за всех с багажом?',
      created_at:new Date(Date.now()-2000).toISOString().replace(/\.\d{3}Z$/,'Z')}];
    const snapshot={ok:true,viewer_id:2,conversation,messages,history:{mode:'latest',has_more:false},
      current_source_id:null,ghost_audit:null};
    // In the absence of a suggestion its source must be null as well.
    expect(project(full,{...snapshot,current_source_id:41})).toBe('inconsistent_manager3_snapshot');
    const response=project(full,snapshot);
    expect(Array.isArray(response)).toBe(true);
    const [json,digest]=response;
    expect(json.ok).toBe(true);
    expect(json.conversation.id).toBe(7);
    expect(json.messages[0].id).toBe(41);
    page.setDefaultTimeout(5000);
    await page.route('**/*',async route=>{
      const req=route.request(),url=req.url();
      if(url===origin+'/manager3/')return route.fulfill({contentType:'text/html',body:html});
      if(files.has(url))return route.fulfill(files.get(url));
      const reject=()=>{unexpected.push(new URL(url).pathname);return route.abort()};
      if(url!==origin+'/manager/manager3-read.php'||req.method()!=='POST')return reject();
      const data=req.postDataJSON(),headers={'Cache-Control':'no-store','X-Manager3-Read':'1'};
      calls.push(data.action);
      if(data.action==='session')return route.fulfill({headers,json:{ok:true,actorId:2,csrf,binding}});
      if(req.headers()['x-manager3-binding']!==binding||data.csrf!==csrf)return reject();
      if(data.action==='inbox')return route.fulfill({headers,json:{ok:true,viewer_id:2,conversations:[conversation]}});
      if(data.action!=='conversation'||data.conversation_id!==7)return reject();
      return route.fulfill({headers:{...headers,'X-Manager3-Profile':full?'full':'conditional','X-Manager3-Transcript':digest},json});
    });
    await page.setViewportSize({width,height:800});
    await page.goto(origin+'/manager3/');
    await page.locator('.m3in-row').click();
    await page.locator('.m3in-write').click();
    const dialog=page.locator('.m3in-compose'),group=dialog.locator('fieldset');
    const input=name=>dialog.locator('[data-trip='+name+']');
    const apply=dialog.locator('.m3in-trip-apply'),result=dialog.locator('.m3in-trip-result');
    await dialog.locator('.m3in-trip-toggle').click();
    await input('people').fill('3');
    await input('ages').fill('7');
    await input('outBags').fill('2');
    await fillTrip(group,'Сад','125 000,50','extra');
    await input('inFee').fill('2 030.40');
    await input('outFee').fill('1 020,10');
    await expect(result).toContainText('128 051 ₽ за всех');
    const amounts={base:'125\u2009000,50',outFee:'1\u2009020,10',inFee:'2\u2009030.40'};
    for(const [name,amount] of Object.entries(amounts)){
      await input(name).fill(amount);
      await expect(input(name)).toHaveValue(amount);
      if(fixed){
        await expect(result).toContainText('128 051 ₽ за всех');
        await expect(apply).toBeEnabled();
      }else{
        await expect(apply).toBeDisabled();
        await expect(result).not.toContainText('₽');
        await input(name).fill(amount.replace('\u2009',' '));
        await expect(apply).toBeEnabled();
      }
    }
    if(fixed){
      for(const fee of ['1\u200902','1\u2009\u2009020','','1\u2009020,101','12\u200930']){
        await input('outFee').fill(fee);
        await expect(apply).toBeDisabled();
        await expect(result).not.toContainText('₽');
      }
      await input('outFee').fill(amounts.outFee);
      await apply.click();
      await expect(dialog.locator('.m3in-trip-receipt')).toContainText('128 051 ₽ за всех');
      const field=dialog.locator('textarea'),check=dialog.locator('.m3in-check'),review=dialog.getByRole('checkbox');
      const locate=dialog.getByRole('button',{name:'Выделить сумму'});
      const stale='128\u2009050,99 ₽',current='128\u2009051 ₽';
      await field.fill('Вариант 1 — '+stale+' за всех.');
      await expect(review).toBeDisabled();
      await expect(check).toBeDisabled();
      await locate.click();
      expect(await field.evaluate(e=>e.value.slice(e.selectionStart,e.selectionEnd))).toBe(stale);
      await page.keyboard.insertText(current);
      await expect(locate).toBeHidden();
      await expect(check).toBeDisabled();
      await review.check();
      await check.click();
      await expect(dialog.locator('.m3in-answer')).toContainText('Вариант 1 — '+current+' за всех.');
      await expect(dialog.locator('[data-trip=until],input[type=datetime-local],.m3in-price-time')).toHaveCount(0);
    }
    expect(calls.slice(0,3)).toEqual(['session','inbox','conversation']);
    expect({unexpected,errors}).toEqual({unexpected:[],errors:[]});
  });
}
