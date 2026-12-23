const {settledMediaSelectionText}=require('./fixtures/media-selection');
const {withTransitionDiagnostics}=require('./fixtures/transition-diagnostics');
const {test,expect}=require('@playwright/test');
const {execFileSync}=require('node:child_process');
const fs=require('node:fs'),path=require('node:path');
const root=path.resolve(__dirname,'../..'),sourceRoot=process.env.M2_QA_SOURCE_ROOT||root,origin='http://127.0.0.1:4173';
const shell=execFileSync('php',['manager2/index.php'],{cwd:sourceRoot,encoding:'utf8'});
const profileShell=execFileSync('php',['manager2/request-profile.php'],{cwd:sourceRoot,encoding:'utf8'});
const {startOAuthFixture}=require('./fixtures/oauth-consent');
const {setupAiUsage}=require('./fixtures/manager-ai-usage');
const proposal=(changes={})=>({ok:true,should_draft:true,draft:'Какие даты поездки вам удобны?',next_action:'clarify',reason:'В запросе не указаны даты вылета.',checks:[],evidence_message_ids:[35],history_incomplete:false,revision:'1'.repeat(64),latest_message_id:35,draft_id:'d'.repeat(32),...changes});
const visualPreparedAt=new Date().toISOString();
const prepared=(changes={})=>proposal({prepared:true,prepared_at:visualPreparedAt,expires_at:new Date(Date.now()+3600000).toISOString(),source:'chatgpt',draft_id:null,...changes});
// Render the actual PHP shell and canonical assets. Every identity, message,
// proposal and HTTP response in this fixture is synthetic and stays in loopback.
async function setup(page,{readiness=false,automatic=false,ensureHandler=null,hideNotice=false,snapshotWait=null,supervisor=false,owner=false,ownerState='manager',previewHandler=null,blocked=false,manualTask=false,profilePanel=false,preparationControls=false,unsupportedProject=false,nativeGhost=false,ghostDiagnostics=false,ghostProbe=null,ghostAudit=null,ghostEvent=null,ghostWatch=null}={}){
  const calls=[],unexpected=[],errors=[],messages=new Map(),suggestions=new Map();
  let preparationHandler=null;const personal=require('./fixtures/personal-workspace-default').emptyPersonalWorkspaceSnapshot();
  let profileHandler=null,profileRevision='1'.repeat(64);const profiles=new Map(),handoffContexts=new Map();
  const profileFor=id=>{if(!profiles.has(id))profiles.set(id,{version:1,status:'fresh',label:id===11?'Семейная поездка в Турцию':'Другая поездка',boundary_message_id:1,fields:{party:{value:{adults:2,children:1,child_ages:[7]},kind:'manager_interpretation',importance:'hard',note:''}}});return profiles.get(id);};
  let deliveryBlocked=blocked;
  let automaticComplete=false;
  let ai=async data=>data.action==='prepared'?{body:prepared()}:data.action==='generate'?{body:proposal()}:{body:{ok:true,revision:'1'.repeat(64),latest_message_id:35,draft_id:data.draft_id||null}};
  let preview=previewHandler|| (async data=>({body:prepared({...(nativeGhost?{preparation_source:'manager2_automatic',latest_message_id:data.latest_message_id}:{}),should_draft:readiness!=='recommendations',draft:readiness==='recommendations'?null:proposal().draft,next_action:readiness==='recommendations'?'no_contact':'clarify',reason:readiness==='recommendations'?'Менеджер уже ответил, нового вопроса нет.':proposal().reason,expires_at:new Date(Date.now()+3600000).toISOString()})}));
  const manager={id:7,role:owner?'admin':'manager',display_name:'Мария',is_working:true,supervision_available:supervisor||owner};
  if(ghostAudit)Object.assign(manager,{login:owner?'another-admin':'Manager',is_active:1,projects:[{project_key:'anytour'}]});
  const conversation=id=>({id,request_kind:unsupportedProject?'device_repair':'travel',...(unsupportedProject?{project_key:'iphone_repair'}:profilePanel?{project_key:'anytour'}:{}),status:owner&&id===11?ownerState:'manager',manager_id:owner&&id===11&&ownerState!=='manager'?null:(supervisor||owner)&&id===11?9:7,manager_name:owner&&id===11&&ownerState!=='manager'?null:(supervisor||owner)&&id===11?'Другой менеджер':'Мария',channel:unsupportedProject||blocked&&id===11?'max':'telegram',display_name:id===11?'Анна Морозова':'Алексей Иванов',...(blocked&&id===11?{delivery_failure_category:deliveryBlocked?'suspended':null}:{})});
  const assistantItem=()=>({conversation_id:11,display_name:'Анна Морозова',channel:'max',project_key:'anytour',project_name:'AnyTour',manager_name:'Другой менеджер',last_message_at:'2026-10-17T12:00:00Z',delivery_suspended:deliveryBlocked,delivery_notice:deliveryBlocked?'Ответ станет доступен после новой активности клиента.':null,operational:{awaiting_manager_reply:true,due_task:manualTask},tasks:manualTask?[{id:901,title:'Проверить вручную сохранённый документ',status:'open',due_state:'overdue',overdue:true,due_at_utc:'2026-10-17 13:00:00',is_pinned:false}]:[],recommendation:deliveryBlocked?{revision:'1'.repeat(64),next_action:'answer_question',reason:'Противоречивая рекомендация из старого снимка',checks:[],prepared_at:prepared().prepared_at,expires_at:new Date(Date.now()+3600000).toISOString(),latest_message_id:35,evidence_message_ids:[35],history_incomplete:false,decision:null}:null});
  for(const id of [11,12])messages.set(id,Array.from({length:35},(_,i)=>({id:i+1,sender_type:i%3?'customer':'manager',manager_id:i%3?null:7,text:'Синтетическое сообщение '+(i+1)+'. Обсуждаем пожелания к поездке.',created_at:'2026-10-17 12:00:00'})));
  page.on('pageerror',error=>errors.push(error.message));
  await page.route('**/*',async route=>{
    const request=route.request(),url=new URL(request.url()),method=request.method();
    const reply=(body,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify(profilePanel&&url.pathname==='/manager/ai-draft.php'&&body.revision?{...body,revision:profileRevision}:body)});
    const block=()=>{unexpected.push(method+' '+url.pathname);return route.abort()};
    if(url.origin!==origin)return block();
    if(method==='GET'&&['/manager2/','/manager2/index.php'].includes(url.pathname))return route.fulfill({contentType:'text/html',body:shell});
    if(profilePanel&&method==='GET'&&url.pathname==='/manager2/request-profile.php')return route.fulfill({contentType:'text/html',body:profileShell});
    if(method==='GET'&&/^\/manager2?\/assets\/[\w.-]+$/.test(url.pathname))return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':'application/javascript',body:fs.readFileSync(path.join(sourceRoot,url.pathname.slice(1)))});
    if(method==='GET'&&url.pathname==='/manager/customer-avatar.php')return route.fulfill({status:404,body:''});
    if(method==='GET'&&url.pathname==='/manager/sw.js')return route.fulfill({contentType:'application/javascript',body:''});
    if(method==='GET'&&url.pathname==='/favicon.ico')return route.fulfill({status:204,body:''});
    if(method==='GET'&&url.pathname==='/manager/push-status.php')return reply({ok:true,push_status:{is_working:true,notification_path_usable:false,healthy_subscription_count:0,notification_path_reason:'no_subscription'}});
    if(method!=='POST'||!url.pathname.startsWith('/manager/'))return block();
    let data;try{data=request.postDataJSON()}catch{return block()}
    calls.push({path:url.pathname,...data});
    if(profilePanel&&url.pathname==='/manager/request-profile-api.php'){
      if(profileHandler){const held=await profileHandler(data);if(held)return reply(held.body,held.status||200);}
      const id=Number(data.conversation_id),profile=profileFor(id);
      if(data.action==='identity')return reply({ok:true,viewer_id:7,csrf:'fixture-csrf'});
      expect(data.csrf).toBe('fixture-csrf');
      if(data.action==='get')return reply({ok:true,viewer_id:7,conversation_id:id,can_edit:true,context_sha256:'a'.repeat(64),profile,sources:[{id:1,sender_type:'customer',text:'Два взрослых и ребёнок7лет, семейный отдых в Турции.'}],history:[],coverage_incomplete:false});
      if(data.action==='save'){profile.label=data.label;profile.fields=data.fields;profile.version++;profileRevision='2'.repeat(64);return reply({ok:true,viewer_id:7,conversation_id:id,saved_version:profile.version});}
      return reply({ok:false,error:'unexpected_profile_action'},400);
    }
    if(url.pathname==='/manager/api.php'){
      if(['me','login'].includes(data.action))return reply({ok:true,manager,csrf:'fixture-csrf',projects:[]});
      if(data.action==='detail')return reply({ok:true,conversation:conversation(data.conversation_id),messages:messages.get(data.conversation_id),...(nativeGhost?{draft_suggestion:suggestions.get(data.conversation_id)||null,ghost_pending:!!ghostProbe&&data.conversation_id===11&&!suggestions.get(data.conversation_id)}:{}),...(ghostDiagnostics?{ghost_diagnostics:true}:{}),...(ghostWatch?{ghost_watch:true}:{}),...(handoffContexts.has(Number(data.conversation_id))?{handoff_context:handoffContexts.get(Number(data.conversation_id))}:{}),delivery_failure:deliveryBlocked&&data.conversation_id===11?{category:'suspended',message:'Клиент недоступен в MAX'}:null,supervisor_read:(supervisor||owner)&&data.conversation_id===11,owner_read:owner&&data.conversation_id===11});
      if(data.action==='ghost_watch'&&ghostWatch)return reply(await ghostWatch(data));
      if(data.action==='ghost_text_status'&&ghostProbe)return reply(await ghostProbe(data));
      if(data.action==='ghost_text_event'&&nativeGhost)return reply(ghostEvent?await ghostEvent(data):{ok:true,recorded:true});
      if(data.action==='counts')return reply({ok:true,counts:{waiting:{count:2,unread:0},mine:{count:2}}});
      if(data.action==='edit_candidates')return reply({ok:true,messages:[],candidates:[]});
    }
    if(url.pathname==='/manager/pipeline-api.php'){
      if(data.action==='catalog')return reply({ok:true,stages:[],tags:[],outcomes:{open:'В работе'},close_reasons:{}});
      if(data.action==='filter_options')return reply({ok:true,filters:{sources:[],managers:[manager]}});
      if(data.action==='list')return reply({ok:true,conversations:[11,12].map(id=>({...conversation(id),last_text:'Пожелания к поездке',last_sender_type:'customer',awaiting_manager_reply:1,lead_outcome:'open',...(blocked&&id===11?{awaiting_first_reply:1,wait_age_seconds:7200,last_preview_text:deliveryBlocked?'Клиент недоступен в MAX':null,...(manualTask?{next_task_title:'Проверить вручную сохранённый документ',next_task_due_state:'overdue',next_task_overdue:1,next_task_due_at_utc:'2026-10-17 13:00:00'}:{})}:{})}))});
      if(data.action==='detail')return reply({ok:true,can_edit_pipeline:true,pipeline:{stage:null,tags:[],stage_history:[],outcome:{outcome:'open'}},tasks:[],trip:{},contact:{},source:{},handoff:{}});
    }
    if(url.pathname==='/manager/quick-replies-api.php'&&data.action==='toolbar')return reply({ok:true,project_key:data.project_key,replies:[],version:'1'.repeat(64),max_replies:100});
    if(url.pathname==='/manager/personal-workspace-api.php'){
      if(data.action==='snapshot'){if(snapshotWait)await snapshotWait;const snapshot=preparationControls?personal:require('./fixtures/personal-workspace-default').emptyPersonalWorkspaceSnapshot();snapshot.state.settings.ai_ready_notice=hideNotice?'hide':'show';return reply(snapshot);}
      if(preparationControls&&preparationHandler){const result=await preparationHandler(data);if(result?.abort)return route.abort('failed');if(result)return reply(result.body,result.status||200);}
    }
    if(url.pathname==='/manager/post-context-api.php'&&data.action==='detail')return reply({ok:true,conversation_id:data.conversation_id,context:{current:null,history:[]}});
    if(url.pathname==='/manager/push-status.php')return reply({ok:true,push_status:{is_working:true,notification_path_usable:false,healthy_subscription_count:0,notification_path_reason:'no_subscription'}});
    if(url.pathname==='/manager/notification-events.php')return reply({ok:true,cursor:0,events:[]});
    if(blocked&&url.pathname==='/manager/assistant-api.php'){
      if(data.action==='list')return reply({ok:true,items:[assistantItem()],has_more:false,next_cursor:null});
      if(data.action==='detail'&&data.conversation_id===11)return reply({ok:true,item:assistantItem()});
    }
    if(url.pathname==='/manager/ai-draft.php'){
      expect(data.csrf).toBe('fixture-csrf');expect([11,12]).toContain(data.conversation_id);
      if(ghostAudit&&data.action==='prepared_status'&&data.ghost_audit===true){
        expect([data.conversation_id,data.latest_message_id]).toEqual([11,35]);
        return reply({ok:true,prepared:false,automatic_preparation:false,ghost_audit:await ghostAudit()});
      }
      expect(['prepared','prepared_preview','generate','validate','prepared_status','ensure_prepared']).toContain(data.action);if(unsupportedProject)return reply({ok:false,error:'project_not_supported'},503);if(data.action==='prepared_preview'){const result=await preview(data);return reply(result.body,result.status||200)}if(data.action==='prepared_status')return reply(readiness||automaticComplete?{ok:true,prepared:true,should_draft:readiness!=='recommendations',revision:'1'.repeat(64),latest_message_id:data.latest_message_id,prepared_at:prepared().prepared_at,expires_at:new Date(Date.now()+3600000).toISOString(),preparation_source:nativeGhost?'manager2_automatic':'chatgpt_assistant',automatic_preparation:automatic}:{ok:true,prepared:false,automatic_preparation:automatic});if(data.action==='ensure_prepared'){const result=ensureHandler?await ensureHandler(data):{body:{ok:true,requested:true,queued:true,preparation_state:'pending'}};return reply(result.body,result.status||200)}const result=await ai(data);return reply(result.body,result.status||200);
    }
    unexpected.push(method+' '+url.pathname+' '+data.action);return reply({ok:false,error:'unexpected_fixture_action'},400);
  });
  await page.goto(origin+'/manager2/index.php?qa=1');await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.workspaceBound&&!WorkspaceV2.S.booting)).toBe(true);
  await page.locator('#inboxList [data-conversation-id="11"]').click();if(supervisor||owner)await expect(page.getByRole('button',{name:'AI · Просмотр',exact:true})).toBeVisible();else{await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#aiDraftOpen')).toBeEnabled()}
  return {calls,unexpected,errors,personal,suggestions,setHandoffContext:(id,value)=>handoffContexts.set(Number(id),value),setPreparationHandler:handler=>{preparationHandler=handler},setProfileHandler:handler=>{profileHandler=handler},setAI:handler=>{ai=handler},setPreview:handler=>{preview=handler},setDeliveryBlocked:value=>{deliveryBlocked=value},completePreparation:()=>{automaticComplete=true},messages,aiCalls:()=>calls.filter(call=>call.path==='/manager/ai-draft.php'&&!['prepared_status','prepared_preview'].includes(call.action)),ensureCalls:()=>calls.filter(call=>call.action==='ensure_prepared'),previewCalls:()=>calls.filter(call=>call.action==='prepared_preview'),statusCalls:()=>calls.filter(call=>call.action==='prepared_status')};
}
function clean(state){expect(state.errors).toEqual([]);expect(state.unexpected).toEqual([]);expect(state.calls.filter(call=>['send','take','release','close','reopen'].includes(call.action))).toEqual([])}
async function openClient(page,id,name){
  if(await page.locator('#mobileBack').isVisible()){await page.locator('#mobileBack').click();await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox')}
  await page.locator(`#inboxList [data-conversation-id="${id}"] .m2RowOpen`).click();await expect(page.locator('#conversationTitle')).toHaveText(name);await expect(page.locator('#replyText')).toBeEnabled();
}
async function bounded(page){
  expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);
  // The hosted panel is longer than its one outer scroller. Bound that painted
  // surface, then prove the header, content and last action are natively reachable.
  const hosted=await page.locator('#m2Assistant > #aiDraftPanel').count();
  const bounds=await page.locator(hosted?'#m2Assistant':'#aiDraftPanel').evaluate(node=>{const rect=node.getBoundingClientRect();return {left:rect.left,right:rect.right,top:rect.top,bottom:rect.bottom,height:rect.height}});
  const viewport=page.viewportSize();expect(bounds.left).toBeGreaterThanOrEqual(-1);expect(bounds.right).toBeLessThanOrEqual(viewport.width+1);expect(bounds.top).toBeGreaterThanOrEqual(-1);expect(bounds.bottom).toBeLessThanOrEqual(viewport.height+1);
  expect(bounds.height).toBeGreaterThan(0);
  if(hosted){
    await readAssistantSection(page,'.aiDraftClose');await expect(page.locator('.aiDraftClose')).toBeInViewport();
    const content=await page.locator('#aiDraftPanel .aiDraftText').count()?'.aiDraftText':'#aiDraftStatus';
    await readAssistantSection(page,content);
    const action='#'+await page.locator('#aiDraftPanel .aiDraftActions button:not([hidden])').last().getAttribute('id');
    await readAssistantSection(page,action);await expect(page.locator(action)).toBeInViewport();
  }
  await page.locator('#sendReply').scrollIntoViewIfNeeded();expect(await page.locator('#sendReply').evaluate(node=>node.getBoundingClientRect().bottom)).toBeLessThanOrEqual(viewport.height+1);
}
async function capture(page,browserName,viewport,kind='preview'){const directory=path.join(root,'manager2-artifacts');fs.mkdirSync(directory,{recursive:true});await page.screenshot({animations:'disabled',path:path.join(directory,`ai-draft-${browserName}-${viewport.width}-${viewport.height}-${kind}.png`)})}
async function replyFitsAssistant(page){
  const reply=page.locator('#replyText');await expect(reply).toBeVisible();await expect(reply).toHaveClass(/aiDraftPreview/);await settled(page);
  await expect(page.locator('#aiDraftSuggestion')).toBeHidden();await expect(page.locator('#aiDraftPanel')).toBeHidden();
  expect(await page.locator('#composer textarea').count()).toBe(1);expect(await page.locator('#composer input[type=file]').count()).toBe(1);
  const paint=await reply.evaluate(node=>{const r=node.getBoundingClientRect(),style=getComputedStyle(node),hit=document.elementFromPoint((r.left+r.right)/2,(r.top+r.bottom)/2);return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,height:r.height,font:parseFloat(style.fontSize),hit:hit===node}}),view=page.viewportSize();
  expect(paint.left).toBeGreaterThanOrEqual(-1);expect(paint.right).toBeLessThanOrEqual(view.width+1);expect(paint.top).toBeGreaterThanOrEqual(-1);expect(paint.bottom).toBeLessThanOrEqual(view.height+1);expect(paint.height).toBeGreaterThanOrEqual(32);expect(paint.font).toBeGreaterThanOrEqual(14);expect(paint.hit).toBe(true);
}
async function assistantPaint(page,selector){return page.locator(selector).evaluate(node=>{const r=node.getBoundingClientRect(),body=node.closest('.aiDraftBody'),scroller=body&&getComputedStyle(body).overflowY!=='visible'?body:node.closest('#aiDraftPanel'),s=scroller.getBoundingClientRect(),top=Math.max(r.top,s.top,0),bottom=Math.min(r.bottom,s.bottom,innerHeight),left=Math.max(r.left,s.left,0),right=Math.min(r.right,s.right,innerWidth),hit=bottom>top&&right>left?document.elementFromPoint((left+right)/2,(top+bottom)/2):null;return {height:Math.max(0,bottom-top),targetHeight:r.height,hostHeight:s.height,hit:!!hit&&(hit===node||node.contains(hit)),fontSize:parseFloat(getComputedStyle(node).fontSize)}})}
async function readAssistantSection(page,selector){await page.locator(selector).scrollIntoViewIfNeeded();await expect.poll(async()=>{const p=await assistantPaint(page,selector);return p.hit&&p.height>=Math.min(p.targetHeight,p.hostHeight-8)-1}).toBe(true)}
async function openPreparationSettings(page){await page.locator('#m2ConversationMenuToggle').click();await page.locator('.m2ConversationMenu #aiPreparationSettings').click();await expect(page.locator('#pwPreparation')).toBeVisible()}
async function openConversationMenu(page){const menu=page.locator('.m2ConversationMenu');if(!await menu.evaluate(el=>el.open))await page.locator('#m2ConversationMenuToggle').click();await expect(menu).toHaveAttribute('open','')}
async function openRequestProfile(page){const button=page.locator('#m2RequestProfileOpen');if(!await button.isVisible())await page.locator('#m2ConversationMenuToggle').click();await button.click()}
async function openAi(page,{owner=false}={}){await (owner?page.getByRole('button',{name:'AI · Просмотр',exact:true}):page.locator('#aiDraftOpen')).click();await expect(page.locator('#aiDraftPanel')).toBeVisible()}
async function settled(page){
  await page.locator('#conversationZone').evaluate(async node=>{
    const frames=()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
    const finiteActive=()=>node.getAnimations({subtree:true}).filter(animation=>Number.isFinite(animation.effect?.getTiming().iterations)&&(animation.playState==='running'||animation.pending));
    await frames();
    for(let animations=finiteActive();animations.length;animations=finiteActive()){
      await Promise.all(animations.map(animation=>animation.finished.catch(()=>{})));
      await frames();
    }
  });
}
const aiViewports=[{width:390,height:420},{width:390,height:900},{width:430,height:900},{width:768,height:900},{width:1440,height:900}];

for(const width of [390,1440])test(`Joined AI recommendation appears without a second click at ${width}px`,async({page})=>{
  await page.setViewportSize({width,height:900});
  const pending={ok:true,prepared:false,preparation_state:'pending',revision:'1'.repeat(64),latest_message_id:35};
  let finished=false;
  const state=await setup(page,{previewHandler:async data=>{
    if(!data.check_preparation)return {body:{ok:true,prepared:false}};
    if(!finished)return {body:pending};
    return {body:prepared({should_draft:false,draft:null,next_action:'no_contact',preparation_source:'manual_api'})};
  }});
  state.setAI(async data=>{expect(data.action).toBe('generate');return {body:pending}});
  const reply=page.locator('#replyText'),status=page.locator('#aiDraftStatus');
  await reply.fill('Ручной текст менеджера');await openAi(page);
  await expect(status).toContainText('Ответ уже в очереди');
  finished=true;
  await expect(status).toContainText('Сейчас отвечать не нужно.');
  await expect(reply).toHaveValue('Ручной текст менеджера');
  expect(state.aiCalls().map(call=>call.action)).toEqual(['generate']);
  expect(state.previewCalls().some(call=>call.check_preparation===true)).toBe(true);
  await bounded(page);clean(state);
});

// Current native UI contract replaces the removed overlay/Insert-first presentation.
// Existing auth, stale, retry, File and manual-send boundaries remain exercised below.
for(const viewport of aiViewports)test('Editable AI preserves reading, native input, File and manager review '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
  await page.setViewportSize(viewport);let release;
  const answer=prepared({draft:'Из какого города вылетаете и какой бюджет рассматриваете?',checks:['Проверить пляж на выбранные даты.'],admission:{schema_version:1,decision:'manager_review',actual_send_allowed:false,criteria:{last_customer_question:{status:'unknown',message:'Проверьте последний вопрос.'},context_currentness:{status:'pass',message:'Техническая привязка проверена.'},answer_completeness:{status:'unknown',message:'Проверьте полноту.'},material_conditions:{status:'unknown',message:'Нужны источники условий.'}}}});
  const state=await setup(page,{readiness:true,profilePanel:true,previewHandler:async()=>{await new Promise(r=>{release=r});return {body:answer}}}),reply=page.locator('#replyText');
  await expect.poll(()=>!!release).toBe(true);await page.locator('#replyFile').setInputFiles({name:'assistant-retained.txt',mimeType:'text/plain',buffer:Buffer.from('synthetic attachment')});await settled(page);
  await page.locator('#messages').hover();await page.mouse.wheel(0,-250);await expect.poll(()=>page.locator('#messages').evaluate(async node=>{const xs=[];for(let i=0;i<4;i++){await new Promise(requestAnimationFrame);xs.push(node.scrollTop)}return Math.max(...xs)-Math.min(...xs)})).toBeLessThanOrEqual(.1);
  const anchor=()=>page.locator('#messages').evaluate(box=>{const top=box.getBoundingClientRect().top,row=[...box.children].find(n=>n.getBoundingClientRect().bottom>top+1);return {key:row?.dataset.scrollMessageKey,offset:row?.getBoundingClientRect().top-top}}),before=await anchor();
  await reply.focus();await reply.evaluate(node=>{window.autoUiProof={reply:node,form:document.querySelector('#composer'),file:document.querySelector('#replyFile'),attachment:document.querySelector('#mediaSelection .mediaSelectedItem')};node.setSelectionRange(0,0)});release();await expect(reply).toHaveValue(answer.draft);await replyFitsAssistant(page);await expect(reply).toBeFocused();
  await expect.poll(async()=>Math.abs((await anchor()).offset-before.offset)).toBeLessThanOrEqual(2);expect((await anchor()).key).toBe(before.key);
  expect(await reply.evaluate(node=>[node.selectionStart,node.selectionEnd])).toEqual([0,0]);expect(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('workspaceV2.replySession.v1')).drafts.some(d=>d.text))).toBe(false);
  await capture(page,browserName,viewport,'automatic-preview');
  await expect(page.locator('#aiDraftOpen')).toHaveText('AI');await openAi(page);await expect(page.locator('#aiDraftPanel .aiDraftText')).toHaveCount(0);await expect(page.locator('.aiDraftAdmission li')).toHaveCount(4);await expect(page.locator('.aiDraftSectionTitle')).toHaveText(['Проверки менеджеру','Допуск к автоответам']);
  await readAssistantSection(page,'.aiDraftChecks li:last-child');await readAssistantSection(page,'.aiDraftAdmission li:last-child');await bounded(page);await capture(page,browserName,viewport,'unified-assistant-open');
  await page.locator('.aiDraftClose').click();await reply.fill('Мой неотправленный ответ');await expect(reply).not.toHaveClass(/aiDraftPreview/);const humanColor=await reply.evaluate(n=>getComputedStyle(n).color);expect(humanColor).not.toBe('rgb(119, 134, 121)');
  await page.locator('#m2ReplyExpand').click();await expect(page.locator('#m2ReplyEditor')).toBeVisible();await page.locator('#m2ReplyCollapse').click();await expect(reply).toHaveValue('Мой неотправленный ответ');
  await expect(page.locator('#mediaSelection')).toContainText('assistant-retained.txt');expect(await page.evaluate(()=>{const p=autoUiProof;return p.reply===document.querySelector('#replyText')&&p.form===document.querySelector('#composer')&&p.file===document.querySelector('#replyFile')&&p.attachment===document.querySelector('#mediaSelection .mediaSelectedItem')&&WorkspaceV2Media.hasFile()})).toBe(true);
  expect(state.aiCalls()).toEqual([]);expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);clean(state);
});
for(const viewport of aiViewports)for(const change of ['new message','same-ID edit','TTL','clear','Escape'])test('Editable AI invalidation '+change+' '+viewport.width+'x'+viewport.height,async({page})=>{
  await page.setViewportSize(viewport);const state=await setup(page,{readiness:true}),reply=page.locator('#replyText');await expect(reply).toHaveValue(proposal().draft);await replyFitsAssistant(page);
  await page.locator('#replyFile').setInputFiles({name:'retained.txt',mimeType:'text/plain',buffer:Buffer.from('synthetic File')});
  if(change==='new message'||change==='same-ID edit'){if(change==='new message')state.messages.get(11).push({id:36,sender_type:'customer',text:'Новое условие',created_at:'2026-10-17 12:01:00'});else state.messages.get(11)[34].text='Изменённое условие';state.setPreview(async()=>({body:{ok:true,prepared:false}}));await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())}
  if(change==='TTL')await page.evaluate(()=>{const now=Date.now()+3600001;Date.now=()=>now;WorkspaceV2AiDraft.sync()});
  if(change==='clear')await reply.fill('');if(change==='Escape'){await reply.focus();await reply.press('Escape');await expect(reply).toBeFocused()}
  await expect(reply).toHaveValue('');await expect(reply).not.toHaveClass(/aiDraftPreview/);await expect(page.locator('#mediaSelection')).toContainText('retained.txt');
  if(change==='clear'||change==='Escape'){await page.evaluate(()=>WorkspaceV2AiDraft.sync());await openAi(page);await page.locator('.aiDraftClose').click();await expect(reply).toHaveValue('')}
  expect(state.aiCalls()).toEqual([]);clean(state);
});

for(const width of [390,1440])for(const change of ['new message','same-ID edit','TTL','role loss','auth generation'])test('Manager text survives ready invalidation '+change+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const state=await setup(page,{readiness:true}),reply=page.locator('#replyText');await expect(reply).toHaveValue(proposal().draft);await reply.fill('Мой ответ');await page.locator('#replyFile').setInputFiles({name:'human.txt',mimeType:'text/plain',buffer:Buffer.from('synthetic File')});
  if(change==='new message'||change==='same-ID edit'){if(change==='new message')state.messages.get(11).push({id:36,sender_type:'customer',text:'Новое',created_at:'2026-10-17 12:01:00'});else state.messages.get(11)[34].text='Правка';await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())}
  if(change==='TTL')await page.evaluate(()=>{const now=Date.now()+3600001;Date.now=()=>now;WorkspaceV2AiDraft.sync()});
  if(change==='role loss')await page.evaluate(()=>{WorkspaceV2.S.detail.conversation.manager_id=99;WorkspaceV2AiDraft.sync()});
  if(change==='auth generation')await page.evaluate(()=>{WorkspaceV2.S.authGeneration++;WorkspaceV2AiDraft.sync()});
  await expect(reply).toHaveValue('Мой ответ');await expect(reply).not.toHaveClass(/aiDraftPreview/);await expect(page.locator('#mediaSelection')).toContainText('human.txt');expect(state.aiCalls()).toEqual([]);clean(state);
});
for(const width of [390,1440])for(const ownerState of ['manager','waiting_manager','ai','closed'])test('Owner reads foreign AI only behind AI '+ownerState+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const state=await setup(page,{readiness:true,owner:true,ownerState});await expect.poll(()=>state.previewCalls().length).toBe(1);await expect(page.locator('#aiDraftSuggestion')).toBeHidden();await expect(page.locator('#aiDraftPanel')).toBeHidden();await expect(page.locator('#composer')).toBeHidden();
  await openAi(page,{owner:true});await expect(page.locator('.aiDraftText')).toHaveText(proposal().draft);await expect(page.locator('#aiDraftInsert')).toBeHidden();await expect(page.locator('#replyText')).toHaveValue('');await readAssistantSection(page,'.aiDraftText');expect(state.aiCalls()).toEqual([]);clean(state);
});
for(const width of [390,1440])for(const owner of [false,true])test('Automatic preparation keeps the native editor without opening AI '+owner+' '+width,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});const state=await setup(page,{automatic:true,owner,hideNotice:width===390}),reply=page.locator('#replyText');await expect.poll(()=>state.ensureCalls().length).toBe(1);await expect(page.locator('#aiDraftPanel')).toBeHidden();await expect(page.locator('#aiPreparationNotice')).toBeHidden();
  if(!owner){await page.locator('#replyFile').setInputFiles({name:'automatic.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic File')});await reply.focus()}
  state.completePreparation();await expect.poll(()=>state.previewCalls().length,{timeout:20000}).toBe(1);
  if(owner){await expect(reply).toHaveValue('');await expect(page.locator('#composer')).toBeHidden()}else{await expect(reply).toHaveValue(proposal().draft);await expect(reply).toBeFocused();await expect(page.locator('#mediaSelection')).toContainText('automatic.txt');await replyFitsAssistant(page)}
  expect(state.aiCalls().map(c=>c.action)).toEqual(['ensure_prepared']);await capture(page,browserName,{width,height:900},'automatic-native-'+owner);clean(state);
});
// Capability refusal is terminal for this saved project, rather than a temporary
// outage. Exercise the shipped shell/editor with native File and a real HTTP503.
for(const width of [390,430,768,1440])test('Unsupported repair AI keeps native reply and ends polling '+width,async({page,browserName},testInfo)=>{
  await page.setViewportSize({width,height:900});await page.clock.install();
  const state=await setup(page,{unsupportedProject:true}),reply=page.locator('#replyText'),text='Свой ответ о ремонте: уточним модель и проблему.',fileBuffer=Buffer.from('Synthetic repair File');
  await expect(page.locator('#aiDraftOpen')).toHaveAttribute('data-ai-state','unavailable');
  expect(await page.evaluate(()=>WorkspaceV2.S.detail.conversation.project_key)).toBe('iphone_repair');
  await reply.fill(text);await page.locator('#replyFile').setInputFiles({name:'repair-preserved.txt',mimeType:'text/plain',buffer:fileBuffer});
  await openAi(page);await expect(page.locator('#aiDraftStatus')).toHaveText('Для этого проекта AI-подсказки пока не подключены. Ваш текст и вложения сохранены.');
  await expect(page.locator('#aiDraftRetry')).toBeHidden();await expect(page.locator('#aiDraftInsert')).toBeHidden();await expect(page.locator('#sendReply')).toBeEnabled();
  expect(state.statusCalls()).toHaveLength(1);expect(state.previewCalls()).toEqual([]);expect(state.aiCalls()).toEqual([]);expect(state.ensureCalls()).toEqual([]);
  const aiCount=state.calls.filter(call=>call.path==='/manager/ai-draft.php').length;
  await page.clock.fastForward(45001);await page.evaluate(()=>{for(let i=0;i<4;i++)WorkspaceV2AiDraft.sync()});
  await expect(page.locator('#aiDraftOpen')).toHaveAttribute('data-ai-state','unavailable');
  expect(state.calls.filter(call=>call.path==='/manager/ai-draft.php')).toHaveLength(aiCount);
  await page.locator('.aiDraftClose').click();await openAi(page);
  await expect(page.locator('#aiDraftRetry')).toBeHidden();expect(state.calls.filter(call=>call.path==='/manager/ai-draft.php')).toHaveLength(aiCount);
  await expect(reply).toHaveValue(text);await expect(page.locator('#mediaSelection')).toContainText('repair-preserved.txt');
  // Canonical media captures the File in its queue and clears the native input.
  expect(await page.evaluate(()=>WorkspaceV2Media.hasFile())).toBe(true);
  const attachment=page.locator('#mediaSelection .mediaSelectedItem');await expect(attachment).toHaveCount(1);await expect(attachment).toBeVisible();
  await expect(attachment.locator('.mediaFileName')).toHaveText('repair-preserved.txt');await expect(attachment.locator('.mediaFileSize')).toHaveText(`${(fileBuffer.length/1024).toFixed(1)} КБ`);
  await expect(page.locator('#sendReply')).toBeEnabled();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);
  await readAssistantSection(page,'#aiDraftStatus');await expect(page.locator('#aiDraftStatus')).toBeInViewport();
  const bounds=await page.locator('#aiDraftStatus').boundingBox();expect(bounds.x).toBeGreaterThanOrEqual(-1);expect(bounds.x+bounds.width).toBeLessThanOrEqual(width+1);
  await capture(page,browserName,{width,height:900},'project-unavailable');const image=path.join(root,'manager2-artifacts',`ai-draft-${browserName}-${width}-900-project-unavailable.png`);await testInfo.attach('ai-project-unavailable-'+width,{body:fs.readFileSync(image),contentType:'image/png'});
  clean(state);
});
test('Automatic outage is compact and does not invoke manual generation without an AI click',async({page})=>{
  const state=await setup(page,{automatic:true,ensureHandler:async()=>({body:{ok:false,error:'preparation_unavailable'},status:503}),previewHandler:async()=>({body:{ok:true,prepared:false}})});
  await expect(page.locator('#aiDraftOpen')).toHaveAttribute('title',/недоступна/);await expect(page.locator('#aiDraftPanel')).toBeHidden();await expect(page.locator('#replyText')).toHaveValue('');expect(state.aiCalls().map(c=>c.action)).toEqual(['ensure_prepared']);clean(state);
});
for(const width of [390,1440])for(const result of ['miss','unavailable','advice'])test('Explicit AI keeps manual fallback when no current saved reply is selected '+result+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const answer=result==='miss'?{ok:true,prepared:false}:result==='unavailable'?{ok:false,error:'prepared_unavailable'}:prepared({should_draft:false,draft:null,next_action:'check_offer'}),state=await setup(page,{previewHandler:async()=>({body:answer,status:result==='unavailable'?503:200})}),reply=page.locator('#replyText');
  state.setAI(async data=>({body:data.action==='generate'?proposal():{ok:true,revision:'1'.repeat(64),latest_message_id:35,draft_id:data.draft_id}}));
  await reply.fill('Сохранить мой текст');await page.locator('#replyFile').setInputFiles({name:'existing.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic File')});expect(state.aiCalls()).toEqual([]);await openAi(page);await expect(reply).toHaveValue('Сохранить мой текст');await expect(page.locator('.aiDraftText')).toHaveText(proposal().draft);expect(state.aiCalls().map(c=>c.action)).toEqual(['generate']);
  await page.locator('#aiDraftInsert').click();await expect(reply).toHaveValue('Сохранить мой текст\n'+proposal().draft);await expect(page.locator('#mediaSelection')).toContainText('existing.txt');expect(state.aiCalls().map(c=>c.action)).toEqual(['generate','validate']);clean(state);
});
for(const width of [390,1440])for(const stage of ['success','temporary','stale'])test('Explicit insertion keeps current manual text, canonical provenance and File '+stage+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const answer=prepared(),state=await setup(page,{previewHandler:async()=>({body:answer})}),reply=page.locator('#replyText');let fail=stage!=='success';
  state.setAI(async data=>data.action==='prepared'?{body:{...answer,draft_id:'a'.repeat(32)}}:fail?{body:{ok:false,error:stage==='stale'?'context_stale':'temporary_unavailable'},status:stage==='stale'?409:503}:{body:{ok:true,revision:'1'.repeat(64),latest_message_id:35,draft_id:data.draft_id}});
  await reply.fill('Первый текст');await page.locator('#replyFile').setInputFiles({name:'insert.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic File')});await reply.evaluate(n=>n.setSelectionRange(1,5,'backward'));await openAi(page);await expect(page.locator('.aiDraftText')).toHaveText(answer.draft);await page.locator('#aiDraftInsert').click();
  if(stage==='success'){await expect(reply).toHaveValue('Первый текст\n'+answer.draft);await expect(page.locator('#aiDraftPanel')).toBeHidden();expect(await reply.evaluate(n=>[n.selectionStart,n.selectionEnd,n.selectionDirection])).toEqual([1,5,'backward'])}
  else{await expect(reply).toHaveValue('Первый текст');await expect(page.locator('#aiDraftStatus')).toContainText(stage==='stale'?'Переписка изменилась':'Не удалось проверить контекст');if(stage==='temporary'){fail=false;await reply.fill('Моя новая правка');await page.locator('#aiDraftInsert').click();await expect(reply).toHaveValue('Моя новая правка\n'+answer.draft)}}
  await expect(page.locator('#mediaSelection')).toContainText('insert.txt');expect(state.aiCalls().some(c=>c.action==='generate')).toBe(false);if(stage==='success')expect(state.aiCalls().map(c=>c.action)).toEqual(['prepared','validate']);clean(state);
});
for(const width of [390,1440])for(const change of ['navigation','new message','same-ID edit','role'])test('Late passive reply cannot fill a different context '+change+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});let release;const state=await setup(page,{readiness:true,previewHandler:async data=>{if(data.conversation_id!==11)return {body:{ok:true,prepared:false}};await new Promise(r=>{release=r});return {body:prepared()}}}),reply=page.locator('#replyText');await expect.poll(()=>!!release).toBe(true);await page.evaluate(()=>{AbortController.prototype.abort=function(){}});
  if(change==='navigation'){await openClient(page,12,'Алексей Иванов');await reply.fill('Другой диалог')}
  if(change==='new message'||change==='same-ID edit'){if(change==='new message')state.messages.get(11).push({id:36,sender_type:'customer',text:'Новое',created_at:'2026-10-17 12:01:00'});else state.messages.get(11)[34].text='Поправка';state.setPreview(async()=>({body:{ok:true,prepared:false}}));await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())}
  if(change==='role')await page.evaluate(()=>{WorkspaceV2.S.detail.conversation.manager_id=99;WorkspaceV2AiDraft.sync()});
  const late=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON()?.action==='prepared_preview'&&r.request().postDataJSON()?.conversation_id===11);release();await (await late).finished();await expect(reply).toHaveValue(change==='navigation'?'Другой диалог':'');expect(state.aiCalls()).toEqual([]);clean(state);
});
function nativeSuggestion(id,changes={}){
  return {state:'ready',ghost_id:id.toString(16).padStart(64,'0'),last_tourist_message_id:id,draft:proposal().draft,next_action:'clarify',
    prepared_at:visualPreparedAt,expires_at:'9999-12-31 23:59:59',...changes};
}
function auditSuggestion(changes={}){
  return nativeSuggestion(35,{ghost_id:undefined,latest_message_id:35,expires_at:new Date(Date.now()+600000).toISOString().slice(0,19).replace('T',' '),...changes});
}
function auditReadOnly(state){
  expect(state.statusCalls().some(call=>call.ghost_audit===true)).toBe(true);
  expect(state.aiCalls()).toEqual([]);
  expect(state.previewCalls()).toEqual([]);
  expect(state.calls.filter(call=>['ghost_text_event','ghost_text_status','ack_read'].includes(call.action))).toEqual([]);
  clean(state);
}
test('Manager2 Ghost audit falls back to slow reads after the initial window',async({page})=>{
  await page.clock.install();
  const state=await setup(page,{owner:true,profilePanel:true,ghostAudit:()=>null});
  await expect.poll(()=>state.statusCalls().length).toBe(1);
  await settled(page);
  await page.clock.fastForward(16000);
  await expect.poll(()=>state.statusCalls().length).toBe(2);
  await settled(page);
  await page.clock.fastForward(3000);
  await settled(page);
  expect(state.statusCalls()).toHaveLength(2);
  await page.clock.fastForward(13000);
  await expect.poll(()=>state.statusCalls().length).toBe(3);
  auditReadOnly(state);
});
test('Manager2 Ghost audit picks up a new result promptly and stops rapid reads once visible',async({page})=>{
  await page.clock.install();
  let reads=0;
  const state=await setup(page,{owner:true,profilePanel:true,ghostAudit:()=>++reads===1?null:auditSuggestion()});
  const audit=page.locator('#m2Assistant .m2GhostAudit');
  await expect(audit).toContainText(proposal().draft,{timeout:2000});
  expect(state.statusCalls()).toHaveLength(2);
  await page.clock.fastForward(3000);
  expect(state.statusCalls()).toHaveLength(2);
  auditReadOnly(state);
});
for(const width of [390,430,768,1440])test('Manager2 Ghost audit shows only the current read-only text '+width,async({page},testInfo)=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{owner:true,profilePanel:true,hideNotice:width===390,ghostAudit:auditSuggestion});
  const audit=page.locator('#m2Assistant .m2GhostAudit');
  await expect(audit).toContainText(proposal().draft);
  await settled(page);
  await expect(audit).toBeInViewport({ratio:0.98});
  await expect(audit.locator('button,input,textarea,a,[contenteditable]')).toHaveCount(0);
  await expect(page.locator('#composer')).toBeHidden();
  await expect(page.locator('#replyText')).toHaveValue('');
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  await expect(page.locator('#aiDraftPanel')).toBeHidden();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);
  const screenshot=testInfo.outputPath('ghost-audit-'+width+'.png');
  await page.screenshot({animations:'disabled',path:screenshot});
  await testInfo.attach('ghost-audit-'+width,{body:fs.readFileSync(screenshot),contentType:'image/png'});
  await openClient(page,12,'Алексей Иванов');
  await expect(audit).toBeHidden();
  await expect(page.locator('#m2Assistant')).not.toContainText(proposal().draft);
  await expect(page.locator('#replyText')).toHaveValue('');
  auditReadOnly(state);
});
test('Manager2 Ghost audit is read-only for another AnyTour admin in the waiting queue',async({page})=>{
  const state=await setup(page,{owner:true,ownerState:'waiting_manager',profilePanel:true,ghostAudit:auditSuggestion});
  await expect(page.locator('#m2Assistant .m2GhostAudit')).toContainText(proposal().draft);
  await expect(page.locator('#composer')).toBeHidden();
  await expect(page.locator('#replyText')).toHaveValue('');
  auditReadOnly(state);
});
for(const mode of ['ordinary supervisor','closed','ai'])test('Manager2 Ghost audit stays hidden for '+mode,async({page})=>{
  const supervisor=mode==='ordinary supervisor';
  const state=await setup(page,{owner:!supervisor,supervisor,ownerState:mode,profilePanel:true,ghostAudit:auditSuggestion});
  await settled(page);
  await expect(page.locator('#m2Assistant .m2GhostAudit')).toHaveCount(0);
  expect(state.statusCalls().some(call=>call.ghost_audit===true)).toBe(false);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});
for(const change of ['expiry','access denial','project revocation','demotion','deactivation'])test('Manager2 Ghost audit clears private text on '+change,async({page})=>{
  await page.clock.install({time:new Date('2026-12-12T12:00:00Z')});
  const draft='Уточните <b>даты поездки</b>.';
  const state=await setup(page,{owner:true,profilePanel:true,ghostAudit:()=>auditSuggestion({draft,expires_at:'2026-12-12 12:00:30'})});
  const audit=page.locator('#m2Assistant .m2GhostAudit');
  await expect(audit).toContainText(draft);
  await expect(audit.locator('b')).toHaveCount(0);
  if(change==='expiry')await page.clock.fastForward(31000);
  else if(change!=='access denial')await page.evaluate(reason=>{
    const account=WorkspaceV2.S.manager;
    if(reason==='project revocation')account.projects=[];
    if(reason==='demotion')account.role='manager';
    if(reason==='deactivation')account.is_active=0;
    WorkspaceV2AiDraft.sync();
  },change);
  else{
    await page.route('**/manager/api.php',route=>route.request().postDataJSON().action==='detail'
      ?route.fulfill({status:403,json:{ok:false,error:'forbidden'}}):route.fallback());
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(false);
  }
  await expect(audit).toBeHidden();
  await expect(page.locator('#m2Assistant')).not.toContainText(draft);
  auditReadOnly(state);
});
test('Manager2 Ghost audit expires with the watch even when the proposal is still fresh',async({page})=>{
  await page.clock.install({time:new Date('2026-12-12T12:00:00Z')});
  const state=await setup(page,{owner:true,profilePanel:true,ghostAudit:()=>auditSuggestion({expires_at:'2026-12-12 13:00:00'})});
  const audit=page.locator('#m2Assistant .m2GhostAudit');
  await expect(audit).toContainText(proposal().draft);
  await page.clock.fastForward(601000);
  await expect(audit).toBeHidden({timeout:2000});
  auditReadOnly(state);
});
test('Manager2 Ghost audit ignores a late response after switching conversations',async({page})=>{
  let release;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{owner:true,profilePanel:true,ghostAudit:()=>held});
  await expect.poll(()=>state.statusCalls().some(call=>call.ghost_audit===true)).toBe(true);
  await page.evaluate(()=>{AbortController.prototype.abort=function(){}});
  await openClient(page,12,'Алексей Иванов');
  await page.locator('#replyText').fill('Пишу свой ответ');
  const late=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON()?.ghost_audit===true);
  release(auditSuggestion());await (await late).finished();
  await settled(page);
  await expect(page.locator('#m2Assistant .m2GhostAudit')).toBeHidden();
  await expect(page.locator('#m2Assistant')).not.toContainText(proposal().draft);
  await expect(page.locator('#replyText')).toHaveValue('Пишу свой ответ');
  auditReadOnly(state);
});
async function refreshGhost(page,state,id,changes={}){
  if(id>Number(state.messages.get(11).at(-1).id))state.messages.get(11).push({id,sender_type:'customer',text:'Новый вопрос туриста'});
  state.suggestions.set(11,nativeSuggestion(id,changes));
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
}
async function advanceGhostWatch(page,ms){
  const watch=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_watch',{timeout:2500});
  await page.clock.fastForward(ms);
  await (await watch).finished();
}
async function liveGhostFixture(page){
  let latest=35;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>data.latest_message_id!==latest?{ok:true,changed:true,ready:false}
      :latest===35?{ok:true,changed:false,ready:false}
      :{ok:true,changed:false,ready:true,ghost_status:{ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(36,{latest_message_id:36})}},
    ghostProbe:()=>({ok:true,ghost_pending:true,draft_suggestion:null})
  });
  async function incoming(){
    const saved=await page.evaluate(()=>Date.now());
    latest=36;state.messages.get(11).push({id:latest,sender_type:'customer',text:'А на неделю?',created_at:new Date(saved).toISOString()});
    await advanceGhostWatch(page,950);
    return saved;
  }
  return {state,incoming};
}
for(const width of [390,430,768,1440]){
  test('Native Ghost Text signals a newly focused chat while preserving manual input '+width,async({page})=>{
    await page.setViewportSize({width,height:900});await page.clock.install();
    let ready=false;
    const state=await setup(page,{nativeGhost:true,ghostWatch:()=>({ok:true,changed:false,ready})});
    await openClient(page,12,'Алексей Иванов');
    await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
    const watches=()=>state.calls.filter(x=>x.action==='ghost_watch'&&x.conversation_id===11);
    const before=watches().length;
    await openClient(page,11,'Анна Морозова');
    const reply=page.locator('#replyText');
    await reply.fill('Пишу свой ответ');await reply.evaluate(n=>n.setSelectionRange(1,5,'backward'));ready=true;
    await advanceGhostWatch(page,180);
    expect(watches().at(-1)).toMatchObject({foreground:true});
    await page.evaluate(()=>{
      Object.defineProperty(document,'hasFocus',{configurable:true,value:()=>false});
      window.dispatchEvent(new Event('blur'));
    });
    await advanceGhostWatch(page,2000);
    expect(watches().at(-1)).not.toHaveProperty('foreground');
    const detail=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='detail');
    await page.evaluate(()=>{delete document.hasFocus;window.dispatchEvent(new Event('focus'))});
    await (await detail).finished();
    await advanceGhostWatch(page,180);
    expect(watches().at(-1)).toMatchObject({foreground:true});
    await page.clock.fastForward(700);
    expect(watches()).toHaveLength(before+3);
    await expect(reply).toHaveValue('Пишу свой ответ');
    expect(await reply.evaluate(n=>[n.selectionStart,n.selectionEnd,n.selectionDirection,document.activeElement===n])).toEqual([1,5,'backward',true]);
    await expect(page.locator('.m2ReplyGhost')).toBeHidden();
    expect(state.calls.filter(x=>['ghost_text_status','ghost_text_event'].includes(x.action))).toEqual([]);
    clean(state);
  });
  test('Native Ghost Text shows a ready reply within five seconds after a delayed live detail '+width,async({page})=>{
    await page.setViewportSize({width,height:900});await page.clock.install();
    const {state,incoming}=await liveGhostFixture(page);
    await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
    await advanceGhostWatch(page,2000);
    // Let the normal watch discover the message. Hold just the transcript
    // response so its pending snapshot reaches the open chat at 4.65 seconds.
    let release,started;
    const held=new Promise(resolve=>{release=resolve}),reading=new Promise(resolve=>{started=resolve});
    await page.route('**/manager/api.php',async route=>{
      if(route.request().postDataJSON().action==='detail'){started();await held}
      await route.fallback();
    });
    const saved=await incoming();await reading;
    await page.clock.fastForward(3700);release();
    await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id)).toBe(36);
    await advanceGhostWatch(page,180);
    const ghost=page.locator('.m2ReplyGhostText');
    await expect(ghost).toHaveText(proposal().draft);await expect(ghost).toBeVisible();
    await page.clock.runFor(100);
    await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id])).toEqual([['shown',36]]);
    expect(await page.evaluate(()=>Date.now())-saved).toBeLessThanOrEqual(5000);
    expect(state.calls.filter(x=>x.action==='ghost_text_status')).toEqual([]);
    await expect(page.locator('#replyText')).toHaveValue('');
    clean(state);
  });
  test('Native Ghost Text shows a live suggestion above an existing reply without accepting it '+width,async({page})=>{
    await page.setViewportSize({width,height:width===390?420:900});await page.clock.install();
    const {state,incoming}=await liveGhostFixture(page);
    const reply=page.locator('#replyText'),preview=page.locator('.m2ReplyGhostPreview .aiSuggestionText');
    const events=()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id]);
    await reply.fill('Пишу свой ответ');await reply.evaluate(n=>n.setSelectionRange(1,5,'backward'));
    await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
    await advanceGhostWatch(page,2000);
    await incoming();
    await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id)).toBe(36);
    await advanceGhostWatch(page,460);
    await page.clock.runFor(100);
    await expect(preview).toHaveText(proposal().draft);await expect(preview).toBeInViewport({ratio:1});
    await expect(page.locator('.m2ReplyGhost')).toBeHidden();
    await expect.poll(events).toEqual([['shown',36]]);
    await expect(reply).toHaveValue('Пишу свой ответ');
    expect(await reply.evaluate(n=>{
      const box=n.getBoundingClientRect();
      return [n.selectionStart,n.selectionEnd,n.selectionDirection,document.activeElement===n,
        document.elementFromPoint(box.left+8,box.top+8)===n,document.querySelector('.m2ReplyGhostPreview').getBoundingClientRect().bottom<=box.top];
    })).toEqual([1,5,'backward',true,true,true]);
    await reply.press('ArrowRight');await reply.press('Tab');
    await expect(reply).toHaveValue('Пишу свой ответ');
    await reply.press('End');await reply.press('Space');
    await expect(reply).toHaveValue('Пишу свой ответ ');
    await expect(preview).toBeHidden();
    await advanceGhostWatch(page,950);
    await expect(preview).toBeHidden();
    expect(events()).toEqual([['shown',36]]);
    clean(state);
  });
}
for(const [width,decision,label] of [
  [390,'check_offer','Сверьте условия предложения перед ответом'],
  [430,'prepare_selection','Подготовьте подборку по условиям клиента'],
  [768,'no_contact','Сейчас писать клиенту не нужно'],
  [1440,'review','Проверьте запрос перед ответом']
])test('Native Ghost Text keeps a verified decision outside the reply '+decision,async({page})=>{
  await page.setViewportSize({width,height:width===390?420:900});await page.clock.install();
  let latest=35;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>data.latest_message_id!==latest?{ok:true,changed:true,ready:false}
      :{ok:true,changed:false,ready:false,...(latest===36&&data.include_decision?{decision,waited:true}:{})},
    ghostProbe:()=>({ok:true,ghost_pending:true,draft_suggestion:null})
  });
  const reply=page.locator('#replyText'),notice=page.locator('.m2ReplyGhostDecision'),text=width===768?'':'Пишу свой ответ';
  await reply.fill(text);await reply.focus();if(text)await reply.evaluate(n=>n.setSelectionRange(1,5,'backward'));
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  const watch=()=>state.calls.filter(x=>x.action==='ghost_watch').at(-1);
  const next=async id=>{
    latest=id;state.messages.get(11).push({id,sender_type:'customer',text:'А на неделю?',created_at:await page.evaluate(()=>new Date().toISOString())});
    await advanceGhostWatch(page,950);
    await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id)).toBe(id);
  };
  await advanceGhostWatch(page,2000);await expect(notice).toBeHidden();
  await next(36);await advanceGhostWatch(page,460);
  const base={path:'/manager/api.php',action:'ghost_watch',csrf:'fixture-csrf',cabinet:'manager2',conversation_id:11,latest_message_id:36,foreground:true};
  expect(watch()).toEqual({...base,include_decision:true,await_ready:true,include_ghost_status:true});
  await expect(notice).toHaveText('Ghost · '+label);await expect(notice).toBeInViewport({ratio:1});
  await expect(reply).toHaveValue(text);await expect(reply).toBeFocused();
  if(text)expect(await reply.evaluate(n=>[n.selectionStart,n.selectionEnd,n.selectionDirection])).toEqual([1,5,'backward']);
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();await expect(page.locator('.m2ReplyGhostPreview')).toBeHidden();
  await reply.press('ArrowRight');await reply.press('Tab');await expect(reply).toHaveValue(text);
  await advanceGhostWatch(page,950);expect(watch()).toEqual(base);
  await expect(notice).toHaveText('Ghost · '+label);
  await next(37);await expect(notice).toHaveText('');await expect(notice).toBeHidden();
  expect(state.calls.filter(x=>['ghost_text_status','ghost_text_event'].includes(x.action))).toEqual([]);
  clean(state);
});
test('Native Ghost Text drops a decision on a same-ID edit and a chat switch',async({page})=>{
  await page.clock.install();
  let decision='check_offer';
  const state=await setup(page,{nativeGhost:true,ghostWatch:data=>({ok:true,changed:false,ready:false,
    ...(data.conversation_id===11&&data.include_decision?{decision}:{})})});
  const notice=page.locator('.m2ReplyGhostDecision');
  await expect(notice).toContainText('Сверьте условия предложения');
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await expect(notice).toContainText('Сверьте условия предложения');
  state.messages.get(11).at(-1).text='Изменённый вопрос';decision='no_contact';
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await expect(notice).toBeHidden();
  await advanceGhostWatch(page,950);
  await expect(notice).toContainText('Сейчас писать клиенту не нужно');
  await openClient(page,12,'Алексей Иванов');
  await expect(notice).toHaveText('');await expect(notice).toBeHidden();
  expect(state.calls.filter(x=>['ghost_text_status','ghost_text_event'].includes(x.action))).toEqual([]);
  clean(state);
});
test('Native Ghost Text ignores unverified, mixed and unfocused decisions',async({page})=>{
  await page.clock.install();
  let extra={};
  const state=await setup(page,{nativeGhost:true,ghostWatch:()=>({ok:true,changed:false,ready:false,...extra})});
  const notice=page.locator('.m2ReplyGhostDecision'),watch=()=>state.calls.filter(x=>x.action==='ghost_watch').at(-1);
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  for(extra of [{},{decision:'unknown'},{decision:'no_contact',ghost_status:null},{decision:'review',ready:true}]){
    await advanceGhostWatch(page,950);
    expect(watch()).toMatchObject({foreground:true,include_decision:true});
    await expect(notice).toBeHidden();
  }
  await page.evaluate(()=>{
    Object.defineProperty(document,'hasFocus',{configurable:true,value:()=>false});
    window.dispatchEvent(new Event('blur'));
  });
  extra={decision:'no_contact'};await advanceGhostWatch(page,950);
  expect(watch()).not.toHaveProperty('include_decision');await expect(notice).toBeHidden();
  expect(state.calls.filter(x=>['ghost_text_status','ghost_text_event'].includes(x.action))).toEqual([]);
  clean(state);
});
for(const greeting of [false,true])for(const mode of ['legacy','held','edited'])
test('Native Ghost Text handles typing during generation '+mode+(greeting?' after a handoff':''),async({page})=>{
  await page.clock.install();
  let latest=35,release,attempts=0;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>data.latest_message_id!==latest?{ok:true,changed:true,ready:false}
      :latest===35?{ok:true,changed:false,ready:false}:++attempts===1?held:{ok:true,changed:false,ready:true},
    ghostProbe:()=>({ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(36,{latest_message_id:latest})})
  });
  const reply=page.locator('#replyText'),preview=page.locator('.m2ReplyGhostPreview .aiSuggestionText');
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  await advanceGhostWatch(page,2000);
  const created_at=await page.evaluate(()=>new Date().toISOString());
  latest=greeting?37:36;state.messages.get(11).push({id:36,sender_type:'customer',text:'А на неделю?',created_at});
  if(greeting)state.messages.get(11).push({id:37,sender_type:'ai',text:'Заявка передана менеджеру.',created_at});
  await advanceGhostWatch(page,950);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id)).toBe(latest);
  await page.clock.fastForward(460);await expect.poll(()=>attempts).toBe(1);
  await reply.fill('Пишу свой ответ');
  if(mode==='edited')await page.evaluate(()=>{WorkspaceV2.S.detail.messages.find(m=>m.id===36).text='А на две недели?'});
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_watch');
  release({ok:true,changed:false,ready:true,...(mode==='legacy'?{}:{waited:true}),ghost_status:{ok:true,ghost_pending:false,
    draft_suggestion:nativeSuggestion(36,{latest_message_id:latest,draft:mode==='held'?proposal().draft:'Предыдущий снимок'})}});
  await (await response).finished();await page.clock.runFor(100);
  if(mode==='held'){
    await expect(preview).toHaveText(proposal().draft,{timeout:1500});
    await expect(page.locator('.m2ReplyGhost')).toBeHidden();
    expect(attempts).toBe(1);
    expect(state.calls.filter(x=>x.action==='ghost_text_status')).toEqual([]);
  }else{
    await expect(preview).toBeHidden();
    await advanceGhostWatch(page,950);await expect(preview).toHaveText(proposal().draft);
  }
  await expect(reply).toHaveValue('Пишу свой ответ');
  await page.clock.runFor(100);
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id])).toEqual([['shown',36]]);
  clean(state);
});
test('Native Ghost Text reports a read-only live preview only after it becomes visible',async({page})=>{
  await page.setViewportSize({width:430,height:900});
  let latest=35;
  const state=await setup(page,{nativeGhost:true,ghostWatch:data=>({ok:true,changed:data.latest_message_id!==latest,ready:false})});
  const reply=page.locator('#replyText'),preview=page.locator('.m2ReplyGhostPreview .aiSuggestionText');
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id]);
  await reply.fill('Пишу свой ответ');
  await page.evaluate(()=>document.body.appendChild(document.createElement('dialog')).showModal());
  latest=36;state.messages.get(11).push({id:latest,sender_type:'customer',text:'А на неделю?'});
  state.suggestions.set(11,nativeSuggestion(36,{latest_message_id:36}));
  await expect(preview).toHaveText(proposal().draft);await settled(page);
  expect(events()).toEqual([]);
  await reply.dispatchEvent('compositionstart');
  await page.locator('dialog:modal').evaluate(node=>node.remove());await settled(page);
  await expect(preview).toBeHidden();expect(events()).toEqual([]);
  await reply.dispatchEvent('compositionend');
  await expect(preview).toBeInViewport();await expect.poll(events).toEqual([['shown',36]]);
  await page.locator('#replyFile').setInputFiles({name:'ticket.txt',mimeType:'text/plain',buffer:Buffer.from('fixture')});
  await expect(preview).toBeHidden();await expect(reply).toHaveValue('Пишу свой ответ');
  await openClient(page,12,'Алексей Иванов');
  await expect(preview).toHaveText('');expect(events()).toEqual([['shown',36]]);
  clean(state);
});
for(const width of [390,1440])test('Native Ghost Text watches a quiet chat and replaces a shown draft without push '+width,async({page})=>{
  await page.setViewportSize({width,height:900});await page.clock.install();
  let latest=35,ready=false;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>({ok:true,changed:data.latest_message_id!==latest,ready}),
    ghostProbe:()=>({ok:true,ghost_pending:!ready,draft_suggestion:ready?nativeSuggestion(latest,{latest_message_id:latest,draft:'Готовый ответ'}):null})
  });
  const calls=action=>state.calls.filter(x=>x.path==='/manager/api.php'&&x.action===action);
  const ghost=page.locator('.m2ReplyGhostText');
  await refreshGhost(page,state,35);
  await expect(ghost).toBeVisible();
  await expect.poll(()=>calls('ghost_text_event').length).toBe(1);
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  const previousDetail=await page.evaluateHandle(()=>WorkspaceV2.S.detail);
  const poll=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='detail');
  await advanceGhostWatch(page,10*60*1000);
  await (await poll).finished();
  // The network can finish before the quiet refresh applies its snapshot
  // and releases the in-flight guard. Start the next watch from an idle chat.
  await expect.poll(()=>previousDetail.evaluate(previous=>WorkspaceV2.S.detail!==previous)).toBe(true);
  await previousDetail.dispose();
  const before=calls('detail').length;
  // Only the simulated server changes. No push, selection or manual refresh.
  latest=36;state.suggestions.delete(11);
  state.messages.get(11).push({id:latest,sender_type:'customer',text:'А на неделю?'});
  await advanceGhostWatch(page,1000);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id),{timeout:2000}).toBe(latest);
  await expect(ghost).toBeHidden();
  expect(calls('ghost_watch').at(-1)).toEqual({path:'/manager/api.php',action:'ghost_watch',csrf:'fixture-csrf',cabinet:'manager2',conversation_id:11,latest_message_id:35,foreground:true});
  for(let i=0;i<6;i++)await advanceGhostWatch(page,500);
  expect(calls('ghost_text_status')).toEqual([]);
  ready=true;
  await advanceGhostWatch(page,550);
  await expect(ghost).toHaveText('Готовый ответ');
  await page.clock.resume();
  await expect.poll(()=>calls('ghost_text_event').map(x=>[x.event,x.message_id])).toEqual([['shown',35],['shown',36]]);
  expect(calls('ghost_text_event')[1].foreground_ms).toBe(60000);
  expect(calls('ghost_text_status')).toHaveLength(1);
  expect(calls('detail')).toHaveLength(before+1);
  await expect(page.locator('#replyText')).toHaveValue('');
  clean(state);
});
for(const width of [390,430,768,1440])test('Native Ghost Text renews a held watch and displays its authorized status without another request '+width,async({page})=>{
  await page.setViewportSize({width,height:900});await page.clock.install();
  let release,attempts=0;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>data.latest_message_id!==36?{ok:true,changed:false,ready:false}
      :++attempts===1?held:{ok:true,changed:false,ready:true,waited:true,
        ghost_status:{ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(36,{latest_message_id:36})}},
    ghostProbe:()=>({ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(36,{latest_message_id:36})})
  });
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  state.messages.get(11).push({id:36,sender_type:'customer',text:'А на неделю?',created_at:await page.evaluate(()=>new Date().toISOString())});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  const calls=action=>state.calls.filter(x=>x.action===action&&x.latest_message_id===36);
  await page.clock.fastForward(460);
  await expect.poll(()=>calls('ghost_watch').length).toBe(1);
  expect(calls('ghost_watch')[0]).toMatchObject({foreground:true,await_ready:true,include_ghost_status:true});
  await page.clock.fastForward(700);
  expect(attempts).toBe(1);
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_watch');
  release({ok:true,changed:false,ready:false,waited:true});await (await response).finished();
  await page.clock.fastForward(20);
  expect(attempts).toBe(1);
  await advanceGhostWatch(page,30);
  expect(calls('ghost_watch')[1]).toMatchObject({foreground:true,await_ready:true,include_ghost_status:true});
  // The clock stays paused. The status was already authorized by the server.
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  expect(calls('ghost_text_status')).toHaveLength(0);
  await advanceGhostWatch(page,950);
  expect(calls('ghost_watch').at(-1)).not.toHaveProperty('await_ready');
  expect(calls('ghost_watch').at(-1)).not.toHaveProperty('include_ghost_status');
  await page.clock.resume();
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id])).toEqual([['shown',36]]);
  clean(state);
});
for(const change of ['refresh','typing','blur','empty','wrong message'])test('Native Ghost Text guards a held inline status on '+change,async({page})=>{
  await page.clock.install();
  let release,attempts=0;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>data.latest_message_id===36&&++attempts===1?held:{ok:true,changed:false,ready:change==='empty'&&attempts>1},
    ghostProbe:()=>({ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(36,{latest_message_id:36,draft:'Проверенный ответ'})})
  });
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  state.messages.get(11).push({id:36,sender_type:'customer',text:'А на неделю?',created_at:await page.evaluate(()=>new Date().toISOString())});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await page.clock.fastForward(460);
  await expect.poll(()=>attempts).toBe(1);
  if(change==='refresh')await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  if(change==='typing')await page.locator('#replyText').fill('Отвечу сам');
  if(change==='blur')await page.evaluate(()=>{
    Object.defineProperty(document,'hasFocus',{configurable:true,value:()=>false});
    window.dispatchEvent(new Event('blur'));
  });
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_watch');
  const draft=change==='empty'?null:nativeSuggestion(36,{latest_message_id:change==='wrong message'?35:36,draft:'Старый снимок'});
  release({ok:true,changed:false,ready:true,ghost_status:{ok:true,ghost_pending:false,draft_suggestion:draft}});
  await (await response).finished();
  if(change==='empty'){
    await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.ghost_pending)).toBe(false);
    await advanceGhostWatch(page,950);
    expect(state.calls.filter(x=>x.action==='ghost_watch').at(-1)).not.toHaveProperty('include_ghost_status');
  }
  await page.clock.resume();
  await settled(page);
  if(change==='refresh')await expect(page.locator('.m2ReplyGhostText')).toHaveText('Проверенный ответ');
  else{
    await expect(page.locator('.m2ReplyGhost')).toBeHidden();
    expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion)).toBeNull();
    expect(state.calls.filter(x=>x.action==='ghost_text_event')).toEqual([]);
  }
  await expect(page.locator('#replyText')).toHaveValue(change==='typing'?'Отвечу сам':'');
  expect(state.calls.filter(x=>x.action==='ghost_text_status')).toHaveLength(change==='refresh'?1:0);
  clean(state);
});
test('Native Ghost Text limits held watches to fresh focused questions and ignores immediate waited replies',async({page})=>{
  await page.clock.install();
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:()=>({ok:true,changed:false,ready:false,waited:true}),
    ghostProbe:()=>({ok:true,ghost_pending:true,draft_suggestion:null})
  });
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  const stamp=await page.evaluate(()=>new Date().toISOString());
  state.messages.get(11).push({id:36,sender_type:'customer',text:'А на неделю?',created_at:stamp});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  const watches=()=>state.calls.filter(x=>x.action==='ghost_watch'&&x.latest_message_id===36);
  await advanceGhostWatch(page,460);
  expect(watches().at(-1)).toMatchObject({foreground:true,await_ready:true});
  await page.clock.fastForward(400);
  expect(watches()).toHaveLength(1);
  // A new input can still get a read-only preview during typing. An
  // immediate waited=true must not accelerate the next watch or modify text.
  const reply=page.locator('#replyText');
  await reply.fill('Отвечу сам');
  await advanceGhostWatch(page,60);
  expect(watches()).toHaveLength(2);
  expect(watches().at(-1)).toMatchObject({foreground:true,await_ready:true,include_ghost_status:true});
  await page.clock.fastForward(350);
  expect(watches()).toHaveLength(2);
  await expect(reply).toHaveValue('Отвечу сам');
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  await page.evaluate(()=>{
    Object.defineProperty(document,'hasFocus',{configurable:true,value:()=>false});
    window.dispatchEvent(new Event('blur'));
  });
  await advanceGhostWatch(page,950);
  expect(watches().at(-1)).not.toHaveProperty('foreground');
  expect(watches().at(-1)).not.toHaveProperty('await_ready');
  expect(watches().at(-1)).not.toHaveProperty('include_ghost_status');
  await expect(reply).toHaveValue('Отвечу сам');
  await reply.fill('');
  await page.evaluate(()=>{delete document.hasFocus;window.dispatchEvent(new Event('focus'))});
  await advanceGhostWatch(page,500);
  expect(watches().at(-1)).toMatchObject({foreground:true,await_ready:true});
  await advanceGhostWatch(page,4000);
  expect(watches().at(-1)).not.toHaveProperty('await_ready');
  // The pending flag can outlast the wait window. Reopening cannot restart it.
  await openClient(page,12,'Алексей Иванов');
  await openClient(page,11,'Анна Морозова');
  const before=watches().length;
  await advanceGhostWatch(page,950);
  expect(watches()).toHaveLength(before+1);
  expect(watches().at(-1)).not.toHaveProperty('await_ready');
  for(const watch of watches())expect(watch.include_ghost_status).toBe(watch.await_ready);
  expect(state.calls.filter(x=>x.action==='ghost_text_status')).toEqual([]);
  await page.clock.resume();
  clean(state);
});
for(const handoff of [false,true])for(const typing of [false,true])
test('Native Ghost Text accelerates a pending question when opening during generation'
    +(handoff?' after the AI handoff greeting':'')+(typing?' with typing':''),async({page})=>{
  await page.clock.install();
  const latest=handoff?36:35;
  let ready=false;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:()=>({ok:true,changed:false,ready}),
    ghostProbe:()=>({ok:true,ghost_pending:!ready,draft_suggestion:ready?nativeSuggestion(35,{latest_message_id:latest}):null})
  });
  await openClient(page,12,'Алексей Иванов');
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  const watchCount=()=>state.calls.filter(x=>x.action==='ghost_watch'&&x.conversation_id===11).length;
  const before=watchCount();
  state.messages.get(11).at(-1).created_at=new Date(await page.evaluate(()=>Date.now()-4000)).toISOString().replace(/\.\d{3}Z$/,'Z');
  if(handoff)state.messages.get(11).push({id:latest,sender_type:'ai',text:'Заявка передана менеджеру.',
    created_at:new Date(await page.evaluate(()=>Date.now())).toISOString().replace(/\.\d{3}Z$/,'Z')});
  await openClient(page,11,'Анна Морозова');
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2Media.isRestoring())).toBe(false);
  await advanceGhostWatch(page,180);
  expect(watchCount()).toBe(before+1);
  expect(state.calls.filter(x=>x.action==='ghost_watch').at(-1)).toMatchObject({latest_message_id:latest,foreground:true,await_ready:true,include_ghost_status:true});
  const reply=page.locator('#replyText');
  if(typing)await reply.fill('Пишу свой ответ');
  ready=true;
  await advanceGhostWatch(page,180);
  await expect(page.locator(typing?'.m2ReplyGhostPreview .aiSuggestionText':'.m2ReplyGhostText')).toHaveText(proposal().draft,{timeout:1500});
  await expect(reply).toHaveValue(typing?'Пишу свой ответ':'');
  if(typing)await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  expect(state.calls.filter(x=>x.action==='ghost_text_status').map(x=>x.latest_message_id)).toEqual([latest]);
  // A server without inline status still gets one ordinary authorized request.
  expect(state.calls.find(x=>x.action==='ghost_text_status')).not.toHaveProperty('include_ghost_status');
  await page.clock.fastForward(250);
  expect(watchCount()).toBe(before+2);
  await page.clock.resume();
  clean(state);
});
test('Native Ghost Text tolerates a slow client clock and stops on an empty status after switching',async({page})=>{
  await page.clock.install();
  let ready=false;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:()=>({ok:true,changed:false,ready}),
    ghostProbe:()=>({ok:true,ghost_pending:false,draft_suggestion:null})
  });
  await openClient(page,12,'Алексей Иванов');
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  state.messages.get(11).at(-1).created_at=new Date(await page.evaluate(()=>Date.now()+1000)).toISOString().replace(/\.\d{3}Z$/,'Z');
  await openClient(page,11,'Анна Морозова');
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2Media.isRestoring())).toBe(false);
  for(let i=0;i<5;i++)await advanceGhostWatch(page,460);
  ready=true;
  await advanceGhostWatch(page,180);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.ghost_pending)).toBe(false);
  const watches=()=>state.calls.filter(x=>x.action==='ghost_watch').length;
  const before=watches();
  await page.clock.fastForward(250);
  expect(watches()).toBe(before);
  await page.locator('#replyText').fill('Отвечу сам');
  await advanceGhostWatch(page,950);
  await expect(page.locator('#replyText')).toHaveValue('Отвечу сам');
  expect(state.calls.filter(x=>x.action==='ghost_text_status')).toHaveLength(1);
  expect(state.calls.filter(x=>x.action==='ghost_text_event')).toEqual([]);
  await page.clock.resume();
  clean(state);
});
test('Native Ghost Text accelerates only the new pending input near the five-second target',async({page})=>{
  await page.clock.install();
  let latest=35;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:data=>({ok:true,changed:data.latest_message_id!==latest,ready:false}),
    ghostProbe:()=>({ok:true,ghost_pending:true,draft_suggestion:null})
  });
  const watches=()=>state.calls.filter(x=>x.action==='ghost_watch'&&x.latest_message_id===36).length;
  await refreshGhost(page,state,35);
  await expect(page.locator('.m2ReplyGhostText')).toBeVisible();
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  // Finish the old question's idle watch before changing the server fixture.
  await advanceGhostWatch(page,950);
  latest=36;state.suggestions.delete(11);
  state.messages.get(11).push({id:latest,sender_type:'customer',text:'А на неделю?'});
  await advanceGhostWatch(page,950);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id)).toBe(36);
  await page.clock.fastForward(180);
  expect(watches()).toBe(0);
  for(let i=0;i<5;i++)await advanceGhostWatch(page,460);
  await advanceGhostWatch(page,180);
  expect(watches()).toBe(6);
  // An unanswered question must not permanently raise the request rate.
  await advanceGhostWatch(page,3000);
  await page.clock.fastForward(200);
  expect(watches()).toBe(7);
  await advanceGhostWatch(page,300);
  expect(watches()).toBe(8);
  expect(state.calls.filter(x=>x.action==='ghost_text_status')).toEqual([]);
  await page.clock.resume();
  clean(state);
});
test('Native Ghost Text watches new messages without touching a manual reply or attachment',async({page})=>{
  await page.setViewportSize({width:430,height:900});
  let latest=35;
  const state=await setup(page,{nativeGhost:true,ghostWatch:data=>({ok:true,changed:data.latest_message_id!==latest,ready:latest>35})});
  const reply=page.locator('#replyText'),file=page.locator('#mediaSelection');
  await reply.fill('Пишу свой ответ');
  await page.locator('#replyFile').setInputFiles({name:'ticket.txt',mimeType:'text/plain',buffer:Buffer.from('fixture')});
  await expect(file).toContainText('ticket.txt');
  latest=36;state.messages.get(11).push({id:latest,sender_type:'customer',text:'А на неделю?'});
  state.suggestions.set(11,nativeSuggestion(latest));
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.messages.at(-1)?.id)).toBe(latest);
  await expect(reply).toHaveValue('Пишу свой ответ');
  await expect(file).toContainText('ticket.txt');
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  expect(state.calls.filter(x=>['ghost_text_status','ghost_text_event'].includes(x.action))).toEqual([]);
  await reply.fill('');await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  await file.locator('.mediaRemove').click();
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id])).toEqual([['shown',36]]);
  clean(state);
});
test('Native Ghost Text watches from zero in an empty conversation',async({page})=>{
  let latest=0;
  const state=await setup(page,{nativeGhost:true,ghostWatch:data=>({ok:true,changed:data.latest_message_id!==latest,ready:false})});
  state.messages.set(11,[]);
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await expect.poll(()=>state.calls.some(x=>x.action==='ghost_watch'&&x.latest_message_id===0)).toBe(true);
  latest=36;state.messages.get(11).push({id:latest,sender_type:'customer',text:'Первый вопрос'});
  state.suggestions.set(11,nativeSuggestion(latest));
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.message_id])).toEqual([['shown',36]]);
  clean(state);
});
test('Native Ghost Text pauses the watch in a hidden tab and in the mobile inbox',async({page})=>{
  await page.setViewportSize({width:768,height:900});await page.clock.install();
  const state=await setup(page,{nativeGhost:true,ghostWatch:()=>({ok:true,changed:false,ready:false})});
  const count=()=>state.calls.filter(x=>x.action==='ghost_watch').length;
  await expect.poll(count).toBeGreaterThan(0);
  await page.evaluate(()=>{
    Object.defineProperty(document,'hidden',{configurable:true,value:true});
    Object.defineProperty(document,'visibilityState',{configurable:true,value:'hidden'});
    document.dispatchEvent(new Event('visibilitychange'));
  });
  const hidden=count();
  await page.clock.fastForward(2*60*1000);expect(count()).toBe(hidden);
  await page.evaluate(()=>{delete document.hidden;delete document.visibilityState;document.dispatchEvent(new Event('visibilitychange'))});
  await expect.poll(count).toBeGreaterThan(hidden);
  await page.locator('#mobileBack').click();
  await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox');
  const inbox=count();
  await page.clock.fastForward(2*60*1000);expect(count()).toBe(inbox);
  clean(state);
});
test('Native Ghost Text never overlaps a slow watch or applies it to another conversation',async({page})=>{
  await page.clock.install();
  let release;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostWatch:data=>data.conversation_id===11?held:{ok:true,changed:false,ready:false}});
  const watches=()=>state.calls.filter(x=>x.action==='ghost_watch'&&x.conversation_id===11).length;
  await expect.poll(watches).toBe(1);
  await page.evaluate(()=>{AbortController.prototype.abort=function(){}});
  await page.clock.fastForward(1300);
  expect(watches()).toBe(1);
  await openClient(page,12,'Алексей Иванов');
  const details=()=>state.calls.filter(x=>x.path==='/manager/api.php'&&x.action==='detail').length;
  const before=details();
  const late=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_watch'&&r.request().postDataJSON().conversation_id===11);
  release({ok:true,changed:true,ready:true});await (await late).finished();
  await settled(page);
  expect(details()).toBe(before);
  expect(watches()).toBe(1);
  expect(state.calls.filter(x=>['ghost_text_status','ghost_text_event'].includes(x.action))).toEqual([]);
  clean(state);
});
test('Native Ghost Text recovers after a failed watch and avoids repeated empty status loads',async({page})=>{
  let attempts=0;
  const state=await setup(page,{nativeGhost:true,
    ghostWatch:()=>++attempts===1?{ok:false,error:'temporary_unavailable'}:{ok:true,changed:false,ready:true},
    ghostProbe:()=>({ok:true,ghost_pending:false,draft_suggestion:null})
  });
  await expect.poll(()=>attempts).toBeGreaterThanOrEqual(3);
  await settled(page);
  expect(state.calls.filter(x=>x.action==='ghost_text_status')).toHaveLength(1);
  expect(state.calls.filter(x=>x.action==='ghost_text_event')).toEqual([]);
  clean(state);
});
for(const width of [390,1440])test('Native Ghost Text checks readiness without reloading the transcript '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async data=>{
    ++probes;
    expect([data.conversation_id,data.latest_message_id]).toEqual([11,35]);
    return probes===1?{ok:true,ghost_pending:true,draft_suggestion:null}
      :{ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{latest_message_id:35})};
  }});
  const ghost=page.locator('.m2ReplyGhost'),reply=page.locator('#replyText');
  const detailCount=()=>state.calls.filter(x=>x.path==='/manager/api.php'&&x.action==='detail').length;
  const before=detailCount();
  await expect(ghost).toBeVisible();
  expect(probes).toBe(2);
  expect(detailCount()).toBe(before);
  await expect(reply).toHaveValue('');
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event')).toEqual([{
    path:'/manager/api.php',action:'ghost_text_event',csrf:'fixture-csrf',event:'shown',
    cabinet:'manager2',conversation_id:11,message_id:35,ghost_id:nativeSuggestion(35).ghost_id,foreground_ms:expect.any(Number)
  }]);
  clean(state);
});
for(const width of [390,430,768,1440])test('Native Ghost Text ignores the old hidden notice in live chats '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const status={ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{latest_message_id:35})};
  const state=await setup(page,{nativeGhost:true,hideNotice:true,ghostProbe:()=>status,
    ghostWatch:()=>({ok:true,changed:false,ready:true,ghost_status:status})});
  const reply=page.locator('#replyText');
  await expect(page.locator('.m2ReplyGhost')).toBeVisible();
  expect(state.calls.some(x=>x.action==='ghost_watch')).toBe(true);
  await expect(reply).toHaveValue('');
  await reply.fill('Пишу свой ответ');
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  await page.evaluate(()=>WorkspaceV2PersonalWorkspace.open());
  await expect(page.locator('#pwSettingsForm')).toBeVisible();
  await expect(page.locator('#aiReadyNotice,#pwHideAiReadyNotice')).toHaveCount(0);
  await expect(page.locator('#pwSettingsForm')).not.toContainText('AI — Ответ готов');
  await expect(reply).toHaveValue('Пишу свой ответ');
  clean(state);
});
test('Native Ghost Text diagnostics observe a focused question once even with notices off and no ready draft',async({page})=>{
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,hideNotice:true,
    ghostEvent:data=>({ok:true,recorded:data.event==='shown'})});
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event');
  const observed={path:'/manager/api.php',action:'ghost_text_event',csrf:'fixture-csrf',event:'observed',
    cabinet:'manager2',conversation_id:11,message_id:35,foreground_ms:expect.any(Number)};
  await expect.poll(events).toEqual([observed]);
  await page.evaluate(()=>{
    Object.defineProperty(document,'hasFocus',{configurable:true,value:()=>false});
    window.dispatchEvent(new Event('blur'));
  });
  state.messages.get(11).push({id:36,sender_type:'customer',text:'А на неделю?'},{id:37,sender_type:'ai',text:'Приветствие'});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await settled(page);expect(events()).toHaveLength(1);
  await page.evaluate(()=>{
    delete document.hasFocus;
    for(let i=0;i<5;i++)WorkspaceV2ReplyEditor.syncGhost();
  });
  await expect.poll(events).toEqual([observed,{...observed,message_id:36}]);
  expect(events().every(x=>Number.isInteger(x.foreground_ms)&&x.foreground_ms>=0&&x.foreground_ms<=60000)).toBe(true);
  state.messages.get(11).push({id:38,sender_type:'customer',text:'А на две?'},{id:39,sender_type:'customer',service_action:{type:'callback'}});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await expect.poll(events).toEqual([observed,{...observed,message_id:36},{...observed,message_id:38}]);
  await refreshGhost(page,state,40);
  await settled(page);
  await expect.poll(()=>events().slice(3).map(x=>x.reason||x.event)).toEqual(['received','shown']);
  expect(state.calls.filter(x=>['ghost_text_status','ghost_watch','ack_read'].includes(x.action))).toEqual([]);
  clean(state);
});
test('Native Ghost Text shows a ready reply even before the old notice preference loads',async({page})=>{
  let release;
  const snapshotWait=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,hideNotice:true,snapshotWait});
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.reason||x.event);
  try{
    await refreshGhost(page,state,35);
    await expect.poll(events).toEqual(['observed','received','shown']);
    await expect(page.locator('.m2ReplyGhost')).toBeVisible();
  }finally{release()}
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2PersonalWorkspace.supportsAiReadiness())).toBe(true);
  await expect(page.locator('.m2ReplyGhost')).toBeVisible();
  expect(events()).toEqual(['observed','received','shown']);
  clean(state);
});
for(const width of [390,1440])test('Native Ghost Text diagnostics ignore the previous chat while opening a ready version '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true});
  await page.locator('#replyText').fill('Из другого диалога');
  state.suggestions.set(12,nativeSuggestion(35));
  await openClient(page,12,'Алексей Иванов');
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event'&&x.conversation_id===12).map(x=>x.reason||x.event);
  await expect.poll(events).toEqual(['received','shown']);
  await expect(page.locator('#replyText')).toHaveValue('');
  clean(state);
});
test('Native Ghost Text diagnostics ignore invalid or unauthorized drafts and record a valid one once',async({page})=>{
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,hideNotice:true});
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event'&&x.event!=='observed');
  for(const changes of [{ghost_id:'invalid'},{ghost_id:undefined},{draft:' '},{next_action:'no_contact'},{latest_message_id:33}]){
    await refreshGhost(page,state,35,changes);
  }
  await page.evaluate(draft=>{
    const d=WorkspaceV2.S.detail;
    d.draft_suggestion=draft;
    for(const key of ['owner_read','supervisor_read']){
      d[key]=true;WorkspaceV2ReplyEditor.syncGhost();d[key]=false;
    }
    const original=WorkspaceV2Conversation.hasReadAccess;
    WorkspaceV2Conversation.hasReadAccess=()=>false;
    WorkspaceV2ReplyEditor.syncGhost();
    WorkspaceV2Conversation.hasReadAccess=original;
    d.draft_suggestion=null;
  },nativeSuggestion(35));
  await settled(page);expect(events()).toEqual([]);
  await refreshGhost(page,state,35);
  await refreshGhost(page,state,35);
  const base={path:'/manager/api.php',action:'ghost_text_event',csrf:'fixture-csrf',
    cabinet:'manager2',conversation_id:11,message_id:35,ghost_id:nativeSuggestion(35).ghost_id};
  await expect.poll(events).toEqual([{...base,event:'received',foreground_ms:expect.any(Number)},
    {...base,event:'shown',foreground_ms:expect.any(Number),render_ms:expect.any(Number)}]);
  await expect(page.locator('.m2ReplyGhost')).toBeVisible();
  expect(state.calls.filter(x=>['ghost_text_status','ghost_watch','ack_read'].includes(x.action))).toEqual([]);
  clean(state);
});
test('Native Ghost Text diagnostics keep first visibility time through lost receipts and report visible only once',async({page})=>{
  let release,attempts=0;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,
    ghostEvent:data=>data.event==='shown'&&++attempts===1?held:{ok:true,recorded:false}});
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event'&&x.event!=='observed'),names=()=>events().map(x=>x.event);
  // Advance only the monotonic timer used for the measurement. Leave browser
  // painting and the modal's focus transitions on their native frame clock.
  await page.evaluate(()=>{
    let now=Math.ceil(performance.now());
    Object.defineProperty(performance,'now',{configurable:true,value:()=>now});
    window.advanceRenderTime=ms=>{now+=ms};
    document.body.appendChild(document.createElement('dialog')).showModal();
  });
  await refreshGhost(page,state,35);
  await expect.poll(names).toEqual(['received','blocked']);
  expect(events()[1].reason).toBe('covered');
  await page.locator('dialog:modal').evaluate(node=>{
    window.advanceRenderTime(1100);
    node.remove();
  });
  try{
    await expect.poll(names).toEqual(['received','blocked','shown']);
    await page.evaluate(()=>window.advanceRenderTime(900));
  }finally{release({ok:true,recorded:false})}
  await expect.poll(names).toEqual(['received','blocked','shown','shown','visible']);
  const [,,first,retry,visible]=events();
  expect(first.render_ms).toBe(1100);
  expect(Number.isInteger(first.render_ms)).toBe(true);
  expect(retry).toEqual(first);
  const {foreground_ms,...rest}=first;
  expect(visible).toEqual({...rest,event:'visible'});
  await page.locator('#replyText').fill('Свой ответ');
  await page.locator('#replyText').fill('');
  await expect.poll(()=>attempts).toBe(4);
  await settled(page);
  expect(names()).toEqual(['received','blocked','shown','shown','visible','shown','shown']);
  clean(state);
});
test('Native Ghost Text diagnostics discard replaced receipts and cap the wait across a hidden tab',async({page})=>{
  await page.clock.install();
  let release;
  const held=new Promise(resolve=>{release=resolve}),first='a'.repeat(64),next='b'.repeat(64);
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,
    ghostEvent:data=>data.event==='shown'&&data.ghost_id===first?held:{ok:true,recorded:true}});
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event'&&x.event!=='observed');
  await refreshGhost(page,state,35,{ghost_id:first});
  await expect.poll(()=>events().length).toBe(2);
  await page.evaluate(()=>Object.defineProperty(document,'hidden',{configurable:true,value:true}));
  await refreshGhost(page,state,35,{ghost_id:next});
  await expect.poll(()=>events().length).toBe(4);
  expect(events()[2]).not.toHaveProperty('foreground_ms');
  const late=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.event==='shown');
  release({ok:true,recorded:false});await (await late).finished();
  await page.clock.fastForward(2*60*60*1000);
  await page.evaluate(()=>{delete document.hidden;document.dispatchEvent(new Event('visibilitychange'))});
  await expect.poll(()=>events().map(x=>[x.reason||x.event,x.ghost_id])).toEqual([
    ['received',first],['shown',first],['received',next],['hidden',next],['shown',next]]);
  expect(events()[4].render_ms).toBe(3600000);
  clean(state);
});
test('Native Ghost Text diagnostics do not hold receipts behind a blocked manual reply or attachment',async({page})=>{
  let release;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,
    ghostEvent:data=>data.event==='received'?held:{ok:true,recorded:true}});
  const reply=page.locator('#replyText'),events=()=>state.calls.filter(x=>x.action==='ghost_text_event'&&x.event!=='observed');
  const stages=()=>events().map(x=>[x.event,x.reason,x.message_id]);
  try{
    await reply.fill('Пишу сам');
    await refreshGhost(page,state,35);
    await expect(reply).toHaveValue('Пишу сам');
    await page.locator('#replyFile').setInputFiles({name:'ghost-test.txt',mimeType:'text/plain',buffer:Buffer.from('fixture')});
    await reply.fill('');
    await refreshGhost(page,state,36);
    await expect.poll(stages).toEqual([['received',undefined,35],['blocked','typing',35],
      ['received',undefined,36],['blocked','media',36]]);
    await page.locator('#mediaSelection .mediaRemove').click();
    await expect(page.locator('.m2ReplyGhost')).toBeVisible();
    await reply.press('Tab');
    await expect(reply).toHaveValue(proposal().draft);
    await reply.press('End');await reply.press('!');
    await expect.poll(()=>events().slice(4).map(x=>x.event)).toEqual(['shown','accepted','edited']);
    expect(events()[4].render_ms).toBeGreaterThanOrEqual(0);
    expect(events().slice(5).every(x=>!('render_ms' in x)&&!('foreground_ms' in x))).toBe(true);
  }finally{release({ok:true,recorded:false})}
  await settled(page);
  expect(events()).toHaveLength(7);
  clean(state);
});
test('Native Ghost Text diagnostics record a ready status blocked in flight without another read',async({page})=>{
  let release;
  const state=await setup(page,{nativeGhost:true,ghostDiagnostics:true,ghostWatch:()=>({ok:true,changed:false,ready:true}),
    ghostProbe:()=>new Promise(resolve=>{release=resolve})});
  await expect.poll(()=>!!release).toBe(true);
  await page.locator('#replyText').fill('Мой ответ');
  release({ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{latest_message_id:35})});
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.reason||x.event)).toEqual(['observed','received','typing']);
  expect(state.calls.filter(x=>x.action==='ghost_text_status')).toHaveLength(1);
  await expect(page.locator('#replyText')).toHaveValue('Мой ответ');
  expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion)).toBeNull();
  clean(state);
});
test('Native Ghost Text measures continuous foreground time at first paint and preserves it on retry',async({page})=>{
  await page.clock.install();
  let release,attempts=0;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostWatch:()=>({ok:true,changed:false,ready:false}),
    ghostEvent:()=>++attempts===1?held:{ok:true,recorded:true}});
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event');
  const watch=()=>state.calls.filter(x=>x.action==='ghost_watch').at(-1);
  await expect(page.locator('#replyText')).toBeVisible();
  await settled(page);
  // Start the interval only after the open chat reports its first focused watch.
  await expect.poll(watch).toMatchObject({conversation_id:11,latest_message_id:35,foreground:true});
  await page.clock.fastForward(8000);
  await refreshGhost(page,state,36);
  try{
    await expect.poll(()=>events().length).toBe(1);
    expect(Number.isInteger(events()[0].foreground_ms)).toBe(true);
    expect(events()[0].foreground_ms).toBeGreaterThanOrEqual(8000);
    await page.clock.fastForward(900);
  }finally{release({ok:true,recorded:false})}
  await expect.poll(()=>events().length).toBe(2);
  expect(events()[1]).toEqual(events()[0]);
  // An unfocused but visible window may report a display without a duration.
  await page.evaluate(()=>{
    Object.defineProperty(document,'hasFocus',{configurable:true,value:()=>false});
    window.dispatchEvent(new Event('blur'));
  });
  await refreshGhost(page,state,37);
  await expect.poll(()=>events().length).toBe(3);
  expect(events()[2]).not.toHaveProperty('foreground_ms');
  await expect.poll(watch).toMatchObject({conversation_id:11,latest_message_id:37});
  expect(watch()).not.toHaveProperty('foreground');
  // Focus also triggers the canonical conversation refresh. Let that read
  // finish before simulating a later incoming question on the same thread.
  const refreshed=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='detail');
  await page.evaluate(()=>{delete document.hasFocus;window.dispatchEvent(new Event('focus'))});
  await (await refreshed).finished();await settled(page);
  await page.clock.fastForward(500);
  await refreshGhost(page,state,38);
  await expect.poll(()=>events().length).toBe(4);
  await expect.poll(watch).toMatchObject({conversation_id:11,latest_message_id:38,foreground:true});
  expect(events()[3].foreground_ms).toBeGreaterThanOrEqual(500);
  expect(events()[3].foreground_ms).toBeLessThan(5000);
  clean(state);
});
test('Native Ghost Text revalidates a late result crossing a pending transcript refresh',async({page})=>{
  await page.clock.install();
  let release,probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    const first=++probes===1;
    if(first)await new Promise(resolve=>{release=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,ghost_id:(first?'a':'b').repeat(64),draft:first?'Старый снимок':proposal().draft
    })};
  }});
  await expect.poll(()=>!!release).toBe(true);
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  release();
  await expect.poll(()=>probes).toBe(2);
  await page.clock.resume();
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.ghost_id])).toEqual([['shown','b'.repeat(64)]]);
  clean(state);
});
for(const width of [430,768])test('Native Ghost Text records each visible version once and retries an unconfirmed receipt '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let attempts=0;
  const state=await setup(page,{nativeGhost:true,ghostEvent:()=>({ok:true,recorded:++attempts>1})});
  const first='a'.repeat(64),second='b'.repeat(64),reply=page.locator('#replyText');
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.ghost_id,x.cabinet]);
  await refreshGhost(page,state,35,{ghost_id:first});
  const initial=[['shown',first,'manager2'],['shown',first,'manager2']];
  await expect.poll(events).toEqual(initial);
  // A regenerated reply may have exactly the same message and text.
  await refreshGhost(page,state,35,{ghost_id:second});
  await expect.poll(events).toEqual([...initial,['shown',second,'manager2']]);
  await refreshGhost(page,state,35,{ghost_id:second});
  await page.locator('.m2ReplyGhostAccept').evaluate(button=>button.click());
  await expect(reply).toHaveValue('');
  await reply.press(width===430?'Space':'Tab');
  await expect(reply).toHaveValue(proposal().draft);
  await expect.poll(events).toEqual([...initial,['shown',second,'manager2'],['accepted',second,'manager2']]);
  clean(state);
});
test('Native Ghost Text waits for a visible tab and uncovered text before reporting',async({page})=>{
  const state=await setup(page,{nativeGhost:true}),events=()=>state.calls.filter(x=>x.action==='ghost_text_event');
  await page.evaluate(()=>{Object.defineProperty(document,'hidden',{configurable:true,value:true})});
  await refreshGhost(page,state,35);
  await settled(page);expect(events()).toEqual([]);
  await page.evaluate(()=>{
    document.body.appendChild(document.createElement('dialog')).showModal();
    delete document.hidden;document.dispatchEvent(new Event('visibilitychange'));
  });
  await settled(page);expect(events()).toEqual([]);
  await page.locator('.m2ReplyGhostText').evaluate(node=>{node.style.visibility='hidden'});
  await page.locator('dialog:modal').evaluate(node=>node.remove());
  await settled(page);expect(events()).toEqual([]);
  await page.locator('.m2ReplyGhostText').evaluate(node=>{node.style.visibility=''});
  await expect.poll(()=>events().map(x=>x.event)).toEqual(['shown']);
  clean(state);
});
test('Native Ghost Text stays visible across hours until a new message changes the context',async({page})=>{
  await page.clock.install();
  const state=await setup(page,{nativeGhost:true}),ghost=page.locator('.m2ReplyGhost');
  const shown=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.event==='shown');
  await refreshGhost(page,state,35);
  await expect(ghost).toBeVisible();
  // Don't fire the receipt's 3-second abort while simulating two hours of idle time.
  await (await shown).finished();
  await page.clock.fastForward(2*60*60*1000);
  await expect(ghost).toBeVisible();
  await page.locator('#replyText').press('Tab');
  await expect(page.locator('#replyText')).toHaveValue(proposal().draft);
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.event)).toEqual(['shown','accepted']);
  await page.locator('#replyText').fill('');
  await expect(ghost).toBeVisible();
  state.messages.get(11).push({id:36,sender_type:'customer',text:'Новый вопрос'});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await expect(ghost).toBeHidden();
  clean(state);
});
test('Native Ghost Text still inserts a legacy suggestion without unattributed telemetry',async({page})=>{
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText');
  await refreshGhost(page,state,35,{ghost_id:undefined});
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  await settled(page);
  await reply.press('Tab');await expect(reply).toHaveValue(proposal().draft);
  await page.keyboard.insertText(' Спасибо!');
  await settled(page);
  expect(state.calls.filter(x=>x.action==='ghost_text_event')).toEqual([]);
  expect(await page.evaluate(()=>!!WorkspaceV2ReplyEditor.settleGhostEvents(11))).toBe(false);
  clean(state);
});
for(const gesture of ['pointer','Space','repeated Space'])test('Native Ghost Text never accepts a replacement between '+gesture+' down and click',async({page})=>{
  const state=await setup(page,{nativeGhost:true}),first='a'.repeat(64),second='b'.repeat(64);
  const events=()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>[x.event,x.ghost_id]);
  await refreshGhost(page,state,35,{ghost_id:first});
  await expect.poll(events).toEqual([['shown',first]]);
  const button=page.locator('.m2ReplyGhostAccept');
  if(gesture==='pointer'){await button.hover();await page.mouse.down()}
  else{await button.focus();await page.keyboard.down('Space')}
  await refreshGhost(page,state,35,{ghost_id:second});
  if(gesture==='pointer')await page.mouse.up();
  else{if(gesture==='repeated Space')await page.keyboard.down('Space');await page.keyboard.up('Space')}
  await expect(page.locator('#replyText')).toHaveValue('');
  await expect.poll(events).toEqual([['shown',first],['shown',second]]);
  if(gesture==='pointer')await button.click();
  else await button.press('Space');
  await expect.poll(events).toEqual([['shown',first],['shown',second],['accepted',second]]);
  clean(state);
});
test('Native Ghost Text bounds send wait and discards stale retries on navigation',async({page})=>{
  let release;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostEvent:()=>held}),events=()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.event);
  const sends=[];
  await page.route(origin+'/manager/api.php',async route=>{
    const data=route.request().postDataJSON();
    if(data.action!=='send')return route.fallback();
    sends.push([data.conversation_id,data.text]);
    return route.fulfill({json:{ok:false,attempt:{state:'rejected'}}});
  });
  await refreshGhost(page,state,35);
  await expect.poll(events).toEqual(['shown']);
  await page.locator('.m2ReplyGhostAccept').click();
  await expect(page.locator('#replyText')).toHaveValue(proposal().draft);
  await page.locator('#sendReply').click();
  await expect.poll(()=>sends,{timeout:1500}).toEqual([[11,proposal().draft]]);
  expect(events()).toEqual(['shown']);
  await openClient(page,12,'Алексей Иванов');
  const late=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_text_event');
  release({ok:true,recorded:false});await (await late).finished();
  await settled(page);expect(events()).toEqual(['shown']);
  clean(state);
});
for(const width of [390,1440])test('Native Ghost Text gates transcript freshness, manual draft and attachments '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true,readiness:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await expect.poll(()=>state.previewCalls().length).toBe(1);
  await expect(ghost).toBeHidden();await expect(reply).toHaveValue('');
  state.messages.get(11).push({id:36,sender_type:'customer',text:'Новый вопрос туриста'});
  await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());await expect(ghost).toBeHidden();
  // The result can arrive on a later refresh with the same transcript.
  await refreshGhost(page,state,36);await expect(ghost).toBeVisible();await expect(ghost.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  await expect(reply).toHaveValue('');
  await reply.fill('Пишу свой ответ');await expect(ghost).toBeHidden();
  await refreshGhost(page,state,36);await expect(reply).toHaveValue('Пишу свой ответ');await expect(ghost).toBeHidden();
  await reply.fill('');await expect(ghost).toBeVisible();
  await page.locator('#replyFile').setInputFiles({name:'ghost-test.txt',mimeType:'text/plain',buffer:Buffer.from('fixture')});
  await expect(page.locator('#mediaSelection')).toContainText('ghost-test.txt');await expect(ghost).toBeHidden();
  await page.locator('#mediaSelection .mediaRemove').click();await expect(ghost).toBeVisible();
  await reply.press('Escape');await expect(ghost).toBeHidden();
  await refreshGhost(page,state,36);await expect(ghost).toBeHidden();
  await refreshGhost(page,state,37);await expect(ghost).toBeVisible();
  for(const [id,sender_type] of [[38,'ai'],[39,'manager']]){
    state.messages.get(11).push({id,sender_type,text:'После реплики туриста'});
    await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
    await expect(ghost).toBeHidden();await expect(reply).toHaveValue('');
  }
  await refreshGhost(page,state,40,{next_action:'no_contact'});await expect(ghost).toBeHidden();
  clean(state);
});
for(const width of [390,430,768,1440])test('Native Ghost Text keeps six lines clear of the accept button '+width,async({page},testInfo)=>{
  await page.setViewportSize({width,height:800});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),text=page.locator('.m2ReplyGhostText');
  const booking='По второму варианту сначала нужно проверить наличие и итоговую стоимость. Условия оплаты зависят от туроператора и даты вылета. До оформления договора ничего переводить не нужно.';
  const six='Второй вариант.\nУточним стоимость.\nПроверим наличие.\nСверим условия оплаты.\nДо оформления договора\nничего переводить не нужно.';
  const visible=()=>text.evaluate(node=>{
    const range=document.createRange();range.selectNodeContents(node);
    const box=node.getBoundingClientRect(),accept=document.querySelector('.m2ReplyGhostAccept').getBoundingClientRect();
    const lines=[...range.getClientRects()].filter(line=>line.width>0);
    return {lines:new Set(lines.map(line=>line.top)).size,clipped:Math.max(0,...lines.map(line=>line.bottom-Math.min(box.bottom,accept.top))),
      overflow:document.documentElement.scrollWidth-innerWidth,history:document.getElementById('messages').clientHeight};
  });
  for(const [id,draft] of [[36,booking],[37,six]]){
    await refreshGhost(page,state,id,{draft});await expect(text).toHaveText(draft);await settled(page);
    const geometry=await visible();
    if(id===36)await page.screenshot({path:testInfo.outputPath('booking-'+width+'.png')});
    if(id===37)expect(geometry.lines).toBe(6);
    expect(geometry.clipped,JSON.stringify(geometry)).toBeLessThanOrEqual(1);
    expect(geometry.overflow).toBeLessThanOrEqual(1);expect(geometry.history).toBeGreaterThanOrEqual(159);
    await expect(page.locator('#messages .msg').last()).toBeInViewport({ratio:0.99});
    await expect(page.locator('.m2ReplyGhostAccept')).toBeInViewport({ratio:0.99});
    await expect(page.locator('#sendReply')).toBeInViewport({ratio:0.99});await expect(reply).toHaveValue('');
  }
  await refreshGhost(page,state,38,{draft:six+'\n'+six});await settled(page);
  expect((await visible()).clipped).toBeGreaterThan(1);
  await page.locator('#m2ReplyExpand').click();await expect(page.locator('#m2ReplyEditor')).toBeVisible();
  await expect.poll(async()=>(await visible()).clipped).toBeLessThanOrEqual(1);
  await page.locator('#m2ReplyCollapse').click();await expect(reply).toHaveValue('');
  if(width<=430){
    // Simulate reduced space above the keyboard while the long suggestion is still present.
    await page.evaluate(()=>{Object.defineProperty(visualViewport,'height',{configurable:true,value:360});visualViewport.dispatchEvent(new Event('resize'))});
    const bottom=()=>page.locator('#sendReply').evaluate(el=>el.getBoundingClientRect().bottom);
    await expect.poll(bottom).toBeLessThanOrEqual(361);
    await expect(page.locator('#messages .msg').last()).toBeInViewport({ratio:0.99});
    await reply.fill('Пишу свой ответ');await expect(text).toBeHidden();await expect(reply).toHaveValue('Пишу свой ответ');
    await expect.poll(bottom).toBeLessThanOrEqual(361);
  }
  clean(state);
});
for(const key of ['Tab','ArrowRight'])test('Native Ghost Text accepts '+key+' at 1440',async({page})=>{
  await page.setViewportSize({width:1440,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await refreshGhost(page,state,36);await expect(ghost).toBeVisible();
  await reply.press(key);await expect(reply).toHaveValue(proposal().draft);await expect(reply).toBeFocused();
  expect(await reply.evaluate(el=>el.selectionEnd)).toBe(proposal().draft.length);
  await expect(ghost).toBeHidden();await refreshGhost(page,state,36);await expect(reply).toHaveValue(proposal().draft);
  await reply.press('End');
  await page.keyboard.insertText(' Спасибо.');
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.event)).toEqual(['shown','accepted','edited']);
  expect(state.calls.filter(x=>x.action==='ghost_text_event').every(x=>x.message_id===36&&x.text===undefined)).toBe(true);
  expect(state.calls.filter(x=>x.action==='ghost_text_event'&&x.event!=='shown').every(x=>!('foreground_ms' in x))).toBe(true);
  clean(state);
});
test.describe('Native Ghost Text at 390 with touch',()=>{
  test.use({hasTouch:true,viewport:{width:390,height:900}});
  for(const gesture of ['Space','soft Space','accept button','overlay tap'])test('accepts '+gesture+' into the empty editor',async({page})=>{
    const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
    await refreshGhost(page,state,36);await expect(ghost).toBeVisible();await expect(reply).toHaveValue('');
    if(gesture==='Space')await reply.press('Space');
    else if(gesture==='soft Space'){await reply.focus();await page.keyboard.insertText(' ');}
    else if(gesture==='accept button')await ghost.getByRole('button',{name:'Принять подсказку',exact:true}).tap();
    else{
      await expect(reply).not.toBeFocused();
      await ghost.locator('.m2ReplyGhostTap').tap();
    }
    await expect(reply).toHaveValue(proposal().draft);await expect(ghost).toBeHidden();
    if(gesture==='overlay tap')await expect(reply).not.toBeFocused();else await expect(reply).toBeFocused();
    expect(await reply.evaluate(el=>el.selectionEnd)).toBe(proposal().draft.length);
    await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.event)).toEqual(['shown','accepted']);
    clean(state);
  });
});
for(const width of [390,430,768,1440])test('Editable AI keeps large fonts, expanded editor and native Tab '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const state=await setup(page,{readiness:true}),reply=page.locator('#replyText');await expect(reply).toHaveValue(proposal().draft);await replyFitsAssistant(page);await reply.focus();await reply.press('Tab');await expect(reply).not.toBeFocused();await expect(reply).toHaveValue(proposal().draft);expect(state.aiCalls()).toEqual([]);
  await page.locator('#m2ReplyExpand').click();await expect(page.locator('#m2ReplyEditor')).toBeVisible();await replyFitsAssistant(page);await page.evaluate(()=>{document.body.classList.add('pwLargeFont');WorkspaceV2AiDraft.sync()});expect(await reply.evaluate(n=>parseFloat(getComputedStyle(n).fontSize))).toBeGreaterThanOrEqual(16);await reply.fill('Моя правка');await page.locator('#m2ReplyCollapse').click();await expect(reply).toHaveValue('Моя правка');await expect(reply).not.toHaveClass(/aiDraftPreview/);clean(state);
});
for(const width of [390,1440])for(const action of ['no_contact','check_offer'])test('Saved manager checks stay behind AI without an outgoing draft '+action+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const reason='Сверить данные. <img src=x onerror=alert(1)>',state=await setup(page,{readiness:'recommendations',previewHandler:async()=>({body:prepared({should_draft:false,draft:null,next_action:action,reason})})}),reply=page.locator('#replyText');await expect.poll(()=>state.previewCalls().length).toBe(1);
  await expect(page.locator('#aiRecommendationNotice')).toBeHidden();await expect(page.locator('#aiDraftPanel')).toBeHidden();await reply.fill('Мой текст');const count=state.previewCalls().length;await openAi(page);await expect(page.locator('.aiDraftReason')).toHaveText(reason);await expect(page.locator('.aiDraftReason img')).toHaveCount(0);await expect(page.locator('#aiDraftInsert')).toBeHidden();expect(state.previewCalls().length).toBe(count);await page.locator('.aiDraftClose').click();await expect(reply).toHaveValue('Мой текст');expect(state.aiCalls()).toEqual([]);clean(state);
});
for(const width of [390,1440])test('Blocked customer has no automatic reply urgency and keeps explicit tasks '+width,async({page},testInfo)=>{
  const manualTask=width===1440;await page.setViewportSize({width,height:900});const state=await setup(page,{owner:true,blocked:true,manualTask}),row=page.locator('#inboxList [data-conversation-id="11"]');
  await expect(row).toContainText('Клиент недоступен в MAX');await expect(row).not.toHaveClass(/waitUrgent|waitWarn|needsReply/);await expect(row.locator('.leadWaitCompact,.leadReplyStatus')).toHaveCount(0);await expect(page.locator('#aiDraftSuggestion')).not.toBeVisible();expect(state.statusCalls()).toEqual([]);
  if(await page.locator('#mobileBack').isVisible())await page.locator('#mobileBack').click();await expect.poll(()=>page.locator('#conversationZone').evaluate(node=>node.getAnimations({subtree:true}).filter(animation=>animation.playState==='running').length)).toBe(0);
  const inbox=testInfo.outputPath('blocked-inbox-'+width+'.png');await page.screenshot({animations:'disabled',path:inbox});await testInfo.attach('blocked-inbox',{body:fs.readFileSync(inbox),contentType:'image/png'});
  await page.locator('[data-m2-nav=tasks]').click();await page.locator('#assistantScope').selectOption('team');await page.locator('[data-assistant-filter=all]').click();await page.locator('#assistantList [data-assistant-client="11"]').click();
  await expect(page.locator('#assistantDetail .assistantUnavailable')).toBeVisible();await expect(page.locator('#assistantDetail .assistantUnavailable')).toContainText('Клиент недоступен в MAX');await expect(page.locator('#assistantDetail .assistantRecommendation')).toHaveCount(0);await expect(page.locator('#assistantDetail')).not.toContainText('Обращение без записанного ответа');await expect(page.locator('#assistantDetail')).not.toContainText('Противоречивая рекомендация из старого снимка');
  if(manualTask){await expect(page.locator('#assistantDetail .assistantTask')).toContainText('Проверить вручную сохранённый документ');await expect(page.locator('#assistantDetail .assistantTask')).toContainText('Просрочено')}else{await expect(page.locator('#assistantDetail')).toContainText('Открытых задач нет');await expect(page.locator('#assistantDetail .assistantOperational')).toHaveCount(0)}
  const assistant=testInfo.outputPath('blocked-assistant-'+width+'.png');await page.screenshot({animations:'disabled',path:assistant});await testInfo.attach('blocked-assistant',{body:fs.readFileSync(assistant),contentType:'image/png'});
  await page.locator('#assistantClose').click();if(await page.locator('#workspaceRoot').getAttribute('data-mobile-screen')==='conversation')await page.locator('#mobileBack').click();state.setDeliveryBlocked(false);await page.evaluate(()=>WorkspaceV2Inbox.load({preserveScroll:true}));await expect(row).toHaveClass(/waitUrgent/);await expect(row.locator('.leadWaitCompact')).toContainText('Срочно');
  expect(state.aiCalls()).toEqual([]);expect(state.calls.filter(call=>['decision','set_task_completed','task_snooze','create_task'].includes(call.action))).toEqual([]);clean(state);
});


for(const width of [390,1440])for(const denial of [403,404])test('Explicit prepared provenance denial retains manual text and File '+denial+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const state=await setup(page,{previewHandler:async()=>({body:prepared()})}),reply=page.locator('#replyText');await reply.fill('Свой текст');await page.locator('#replyFile').setInputFiles({name:'denied.txt',mimeType:'text/plain',buffer:Buffer.from('synthetic File')});state.setAI(async()=>({body:{ok:false,error:'forbidden'},status:denial}));await openAi(page);await page.locator('#aiDraftInsert').click();await expect(page.locator('#aiDraftPanel')).toBeHidden();await expect(reply).toHaveValue('Свой текст');await expect(page.locator('#mediaSelection')).toContainText('denied.txt');expect(state.aiCalls().map(c=>c.action)).toEqual(['prepared']);clean(state);
});
for(const width of [390,1440])test('Prepared registration retry appends newer typing without generating or executing HTML '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const answer=prepared({draft:'<img src=x onerror=alert(1)> Буквальный текст'}),state=await setup(page,{previewHandler:async()=>({body:answer})}),reply=page.locator('#replyText');let release,fail=true;
  state.setAI(async data=>{if(data.action==='prepared'){if(fail)return {body:{ok:false,error:'prepared_unavailable'},status:503};return {body:answer}}await new Promise(r=>{release=r});return {body:{ok:true,revision:'1'.repeat(64),latest_message_id:35}}});await reply.fill('Первый текст');await page.locator('#replyFile').setInputFiles({name:'retry.txt',mimeType:'text/plain',buffer:Buffer.from('synthetic File')});await openAi(page);await expect(page.locator('.aiDraftText')).toHaveText(answer.draft);await expect(page.locator('.aiDraftText img')).toHaveCount(0);await page.locator('#aiDraftInsert').click();await expect(page.locator('#aiDraftStatus')).toContainText('Не удалось проверить сохранённый');fail=false;await page.locator('#aiDraftInsert').click();await expect.poll(()=>!!release).toBe(true);await reply.fill('Новый текст');release();await expect(reply).toHaveValue('Новый текст\n'+answer.draft);await expect(page.locator('#mediaSelection')).toContainText('retry.txt');expect(state.aiCalls().map(c=>c.action)).toEqual(['prepared','prepared','validate']);clean(state);
});
test('Late preview401 cannot expire a new dialogue while current401 retains canonical recovery',async({page})=>{
  let release;const state=await setup(page,{previewHandler:async()=>{await new Promise(r=>{release=r});return {body:{ok:false,error:'unauthorized'},status:401}}});await page.evaluate(()=>{AbortController.prototype.abort=function(){}});await openAi(page);await expect.poll(()=>!!release).toBe(true);await openClient(page,12,'Алексей Иванов');await page.locator('#replyText').fill('Новый диалог');const late=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.status()===401&&r.request().postDataJSON()?.conversation_id===11);release();await (await late).finished();await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#replyText')).toHaveValue('Новый диалог');state.setPreview(async()=>({body:{ok:false,error:'unauthorized'},status:401}));await page.locator('#aiDraftOpen').click();await expect(page.locator('#managerAuthRecovery')).toBeVisible();await expect(page.locator('#replyText')).toHaveValue('Новый диалог');clean(state);
});
for(const width of [390,1440])for(const mode of ['policy off','ordinary supervisor'])test('Automatic editable preview respects '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});let release;const state=await setup(page,{readiness:true,hideNotice:true,supervisor:mode==='ordinary supervisor',previewHandler:async()=>{await new Promise(r=>{release=r});return {body:prepared()}}});
  if(mode==='ordinary supervisor'){expect(state.previewCalls()).toEqual([]);await expect(page.locator('#composer')).toBeHidden()}
  else{await expect.poll(()=>!!release).toBe(true);if(mode==='policy off')await page.evaluate(()=>{WorkspaceV2PersonalWorkspace.preparationPermission=()=>({allowed:false,token:'fixture-off'});WorkspaceV2AiDraft.sync()});release();await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#aiDraftPanel')).toBeHidden()}
  expect(state.aiCalls()).toEqual([]);clean(state);
});

for(const choice of [{decision:'allow',label:'Разрешить',width:1440},{decision:'deny',label:'Отмена',width:390},{decision:'allow',label:'Разрешить',width:430,legacy:true}])test('OAuth native '+(choice.legacy?'legacy policy control':choice.decision)+' posts the actual secure consent form and verifies callback navigation',async({browser,browserName},testInfo)=>{
  const fixture=await startOAuthFixture(sourceRoot,{legacyFormPolicy:!!choice.legacy});
  const context=await browser.newContext({ignoreHTTPSErrors:true,proxy:fixture.proxy,serviceWorkers:'block',viewport:{width:choice.width,height:900}});
  const {callbacks,unexpected}=fixture;
  let failed=false,page,phase='startup',postStatus=null;
  try{
    page=await context.newPage();
    await page.goto(fixture.origin+'/manager/fixture-session.php?actor=1');
    const cookies=await context.cookies(fixture.origin+'/manager/');
    expect(cookies.some(cookie=>cookie.name==='anytour_manager_panel'&&cookie.secure&&cookie.httpOnly&&cookie.path==='/manager/')).toBe(true);
    const authorizationPage=await page.goto(fixture.origin+fixture.authorization_path);
    const policy=(await authorizationPage.allHeaders())['content-security-policy'];
    expect(policy.includes("form-action 'self'"+(choice.legacy?'':(' '+fixture.redirect_uri))+';')).toBe(true);
    await expect(page.getByRole('heading',{name:'Разрешить подготовку ответов в ChatGPT?'})).toBeVisible();
    const form=page.locator('form');await expect(form).toHaveAttribute('method','post');
    await expect(form.locator('input[name="pending_id"]')).toHaveValue(/^[a-f0-9]{48}$/);
    await expect(form.locator('input[name="csrf"]')).not.toHaveValue('');
    await page.evaluate(()=>{window.oauthCspDirectives=[];document.addEventListener('securitypolicyviolation',event=>window.oauthCspDirectives.push(event.effectiveDirective));});
    const image=testInfo.outputPath('oauth-consent-'+choice.width+'-'+browserName+'.png');
    await page.screenshot({path:image,fullPage:true});await testInfo.attach('oauth-consent',{body:fs.readFileSync(image),contentType:'image/png'});
    phase='native_post';
    const isPost=request=>request.method()==='POST'&&new URL(request.url()).origin===fixture.origin&&new URL(request.url()).pathname==='/manager/ai-oauth.php';
    const sent=page.waitForRequest(isPost,{timeout:10000});
    const posted=!choice.legacy&&browserName==='chromium'?page.waitForResponse(response=>isPost(response.request()),{timeout:10000}):null;
    await page.getByRole('button',{name:choice.label,exact:true}).click({noWaitAfter:true});
    const body=new URLSearchParams((await sent).postData());
    expect([...body.keys()]).toEqual(['pending_id','csrf','decision']);expect(body.get('decision')).toBe(choice.decision);
    phase='callback_navigation';
    // WebKit omits this redirected POST response event even after reaching the
    // callback. Require the real PHP 303 at the TLS boundary in every engine;
    // Chromium additionally exposes it on page.response for positive flows.
    await expect.poll(()=>fixture.responses.filter(result=>result.method==='POST'&&result.path==='/manager/ai-oauth.php').length).toBe(1);
    postStatus=fixture.responses.find(result=>result.method==='POST'&&result.path==='/manager/ai-oauth.php').status;
    expect(postStatus).toBe(303);
    if(posted)expect((await posted).status()).toBe(303);
    if(choice.legacy){
      await expect.poll(async()=>callbacks.length>0||(await page.evaluate(()=>window.oauthCspDirectives??[])).includes('form-action')).toBe(true);
      const directives=await page.evaluate(()=>window.oauthCspDirectives??[]);
      // Chromium checks the redirected form destination. Preserve the observed
      // engine difference if WebKit permits the old policy instead.
      if(browserName==='chromium'||directives.includes('form-action')){
        expect(directives).toContain('form-action');expect(callbacks).toHaveLength(0);
        phase='blocked_callback_retry';
        const retried=page.waitForResponse(result=>result.request().method()==='POST'&&new URL(result.url()).origin===fixture.origin,{timeout:10000});
        await page.getByRole('button',{name:choice.label,exact:true}).click({noWaitAfter:true});
        const rejected=await retried;expect(rejected.status()).toBe(400);
        expect(await rejected.json()).toEqual({error:'invalid_request',error_description:'consent_request_missing'});
        expect(callbacks).toHaveLength(0);
      }else{
        expect(callbacks).toHaveLength(1);expect(callbacks[0].searchParams.get('iss')).toBe(fixture.issuer);
      }
      expect(unexpected).toEqual([]);return;
    }
    await expect.poll(()=>callbacks.length).toBe(1);
    expect(callbacks[0].searchParams.get('iss')).toBe(fixture.issuer);
    expect(callbacks[0].searchParams.get('state')).toBe('synthetic-state/a?b&c');
    if(choice.decision==='allow'){
      const code=callbacks[0].searchParams.get('code');expect(code).toMatch(/^[A-Za-z0-9_-]{43}$/);
      const token=await context.request.post(fixture.origin+'/manager/ai-oauth.php?action=token',{maxRedirects:0,form:{grant_type:'authorization_code',
        client_id:fixture.client_id,code,code_verifier:fixture.verifier,resource:fixture.resource,redirect_uri:fixture.redirect_uri}});
      expect(token.status()).toBe(200);const grant=await token.json();expect(grant.token_type).toBe('Bearer');expect(grant.expires_in).toBe(3600);
    }else{
      expect(callbacks[0].searchParams.get('error')).toBe('access_denied');expect(callbacks[0].searchParams.has('code')).toBe(false);
    }
    expect(unexpected).toEqual([]);
  }catch(error){
    failed=true;
    const csp=page?await page.evaluate(()=>window.oauthCspDirectives??[]).catch(()=>['unavailable']):[];
    error.message+=' [OAuth fixture phase='+phase+' post_status='+postStatus+' csp='+csp.join(',')+' callback_count='+callbacks.length+']';
    throw error;
  }finally{
    try{await context.close();}catch(error){if(!failed)throw error;}finally{await fixture.close();}
  }
});


for(const choice of [{decision:'allow',label:'Разрешить',width:1440},{decision:'deny',label:'Отмена',width:390}])test('OAuth native development '+choice.decision+' uses the separate secure consent and callback',async({browser,browserName},testInfo)=>{
  const fixture=await startOAuthFixture(sourceRoot,{profile:'development'});
  let context,page,failed=false,postStatus=null,phase='startup';
  try{
    context=await browser.newContext({ignoreHTTPSErrors:true,proxy:fixture.proxy,serviceWorkers:'block',viewport:{width:choice.width,height:900}});
    page=await context.newPage();
    await page.goto(fixture.origin+'/manager/fixture-session.php?actor=1');
    expect((await context.cookies(fixture.origin+'/manager/')).some(cookie=>cookie.name==='anytour_manager_panel'&&cookie.secure&&cookie.httpOnly&&cookie.path==='/manager/')).toBe(true);
    const response=await page.goto(fixture.origin+fixture.authorization_path);
    expect((await response.allHeaders())['content-security-policy']).toContain("form-action 'self' "+fixture.redirect_uri+';');
    await expect(page.getByRole('heading',{name:'Подключение очереди плана развития AnyTour',exact:true})).toBeVisible();
    await expect(page.getByText('Отдельное подключение: только очередь плана развития AnyTour.',{exact:true})).toBeVisible();
    await expect(page.locator('ul li')).toHaveText([
      'Управление метаданными плана развития: очередь задач, привязка существующего исполнителя, состояние запусков и квитанции независимой приёмки.',
      'Получение событий готовности следующей задачи. Это подключение само не меняет код, не выпускает сайт и не запускает внешние задания.'
    ]);
    const form=page.locator('form');
    await expect(form).toHaveAttribute('method','post');await expect(form).toHaveAttribute('action',fixture.authorization_endpoint);
    await expect(form.locator('[name="pending_id"]')).toHaveValue(/^[a-f0-9]{48}$/);await expect(form.locator('[name="csrf"]')).not.toHaveValue('');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);
    const image=testInfo.outputPath('oauth-development-consent-'+choice.width+'-'+browserName+'.png');
    await page.screenshot({path:image,fullPage:true});await testInfo.attach('oauth-development-consent',{body:fs.readFileSync(image),contentType:'image/png'});
    const endpoint=new URL(fixture.authorization_endpoint,fixture.origin).pathname;
    const isPost=request=>request.method()==='POST'&&new URL(request.url()).origin===fixture.origin&&new URL(request.url()).pathname===endpoint;
    phase='native_post';const sent=page.waitForRequest(isPost,{timeout:10000});
    const posted=browserName==='chromium'?page.waitForResponse(response=>isPost(response.request()),{timeout:10000}):null;
    await page.getByRole('button',{name:choice.label,exact:true}).click({noWaitAfter:true});
    const body=new URLSearchParams((await sent).postData());expect([...body.keys()]).toEqual(['pending_id','csrf','decision']);expect(body.get('decision')).toBe(choice.decision);
    phase='callback_navigation';
    await expect.poll(()=>fixture.responses.filter(r=>r.method==='POST'&&r.path===endpoint).length).toBe(1);
    postStatus=fixture.responses.find(r=>r.method==='POST'&&r.path===endpoint).status;expect(postStatus).toBe(303);
    if(posted)expect((await posted).status()).toBe(303);
    await expect.poll(()=>fixture.callbacks.length).toBe(1);
    const callback=fixture.callbacks[0];expect(callback.searchParams.get('iss')).toBe(fixture.issuer);
    expect(callback.searchParams.get('state')).toBe(new URL(fixture.authorization_path,fixture.origin).searchParams.get('state'));
    if(choice.decision==='allow'){
      const code=callback.searchParams.get('code');expect(code).toMatch(/^[A-Za-z0-9_-]{43}$/);
      const token=await context.request.post(fixture.origin+endpoint+'?action=token',{maxRedirects:0,form:{grant_type:'authorization_code',
        client_id:fixture.client_id,code,code_verifier:fixture.verifier,resource:fixture.resource,redirect_uri:fixture.redirect_uri}});
      expect(token.status()).toBe(200);const grant=await token.json();
      expect(grant.token_type).toBe('Bearer');expect(grant.expires_in).toBe(3600);expect(grant.scope).toBe('development_work:write');
    }else{
      expect(callback.searchParams.get('error')).toBe('access_denied');expect(callback.searchParams.has('code')).toBe(false);
    }
    expect(fixture.unexpected).toEqual([]);
  }catch(error){failed=true;error.message+=' [DEV OAuth phase='+phase+' post_status='+postStatus+' callback_count='+fixture.callbacks.length+']';throw error;}
  finally{try{if(context)await context.close();}catch(error){if(!failed)throw error;}finally{await fixture.close();}}
});

test('OAuth native development keeps pending sessions clients and resources isolated from legacy',async({browser})=>{
  const fixture=await startOAuthFixture(sourceRoot,{profile:'development'});let context,failed=false;
  try{
    context=await browser.newContext({ignoreHTTPSErrors:true,proxy:fixture.proxy,serviceWorkers:'block',viewport:{width:430,height:900}});
    const page=await context.newPage();await page.goto(fixture.origin+'/manager/fixture-session.php?actor=1');
    const metadata=await context.request.get(fixture.origin+fixture.metadata_endpoint,{maxRedirects:0});
    const discovery=await context.request.get(fixture.origin+fixture.discovery_path,{maxRedirects:0});
    expect(metadata.status()).toBe(200);expect(discovery.status()).toBe(200);
    const definition=await metadata.json();expect(await discovery.json()).toEqual(definition);
    expect(definition.issuer).toBe(fixture.issuer);expect(definition.scopes_supported).toEqual(['development_work:write']);
    expect(fixture.peer_client_id).not.toBe(fixture.client_id);expect(fixture.peer_resource).not.toBe(fixture.resource);
    expect(new URL(fixture.peer_authorization_endpoint,fixture.origin).pathname).toBe('/manager/ai-oauth.php');
    await page.goto(fixture.origin+fixture.authorization_path);
    await expect(page.getByRole('heading',{name:'Подключение очереди плана развития AnyTour',exact:true})).toBeVisible();
    const devPending=await page.locator('form [name="pending_id"]').inputValue();const csrf=await page.locator('form [name="csrf"]').inputValue();
    await page.goto(fixture.origin+fixture.peer_authorization_path);
    const peerPending=await page.locator('form [name="pending_id"]').inputValue();
    expect(peerPending).toMatch(/^[a-f0-9]{48}$/);expect(peerPending).not.toBe(devPending);
    for(const attempt of [{endpoint:fixture.peer_authorization_endpoint,pending:devPending},{endpoint:fixture.authorization_endpoint,pending:peerPending}]){
      const rejected=await context.request.post(fixture.origin+attempt.endpoint,{maxRedirects:0,form:{pending_id:attempt.pending,csrf,decision:'allow'}});
      expect(rejected.status()).toBe(400);expect(await rejected.json()).toEqual({error:'invalid_request',error_description:'consent_request_missing'});
    }
    const wrongClient=new URL(fixture.authorization_path,fixture.origin);wrongClient.searchParams.set('client_id',fixture.peer_client_id);
    const badClient=await context.request.get(wrongClient.href,{maxRedirects:0});
    expect(badClient.status()).toBe(400);expect((await badClient.json()).error).toBe('invalid_client');
    const wrongResource=new URL(fixture.authorization_path,fixture.origin);wrongResource.searchParams.set('resource',fixture.peer_resource);
    const badResource=await context.request.get(wrongResource.href,{maxRedirects:0});
    expect(badResource.status()).toBe(400);expect((await badResource.json()).error).toBe('invalid_target');
    // Failed cross-profile attempts must not consume either original pending form.
    const accepted=await context.request.post(fixture.origin+fixture.authorization_endpoint,{maxRedirects:0,form:{pending_id:devPending,csrf,decision:'allow'}});
    expect(accepted.status()).toBe(303);const callback=new URL(accepted.headers()['location']);
    expect(callback.origin+callback.pathname).toBe(fixture.redirect_uri);expect(callback.searchParams.get('iss')).toBe(fixture.issuer);
    const code=callback.searchParams.get('code');expect(code).toMatch(/^[A-Za-z0-9_-]{43}$/);
    const devPath=new URL(fixture.authorization_endpoint,fixture.origin).pathname;
    const token=await context.request.post(fixture.origin+devPath+'?action=token',{maxRedirects:0,form:{grant_type:'authorization_code',client_id:fixture.client_id,
      code,code_verifier:fixture.verifier,resource:fixture.resource,redirect_uri:fixture.redirect_uri}});
    expect(token.status()).toBe(200);expect((await token.json()).scope).toBe('development_work:write');
    const peerDenied=await context.request.post(fixture.origin+fixture.peer_authorization_endpoint,{maxRedirects:0,form:{pending_id:peerPending,csrf,decision:'deny'}});
    expect(peerDenied.status()).toBe(303);const peerCallback=new URL(peerDenied.headers()['location']);
    expect(peerCallback.searchParams.get('iss')).toBe(fixture.peer_issuer);expect(peerCallback.searchParams.get('error')).toBe('access_denied');
    expect(fixture.callbacks).toEqual([]);expect(fixture.unexpected).toEqual([]);
  }catch(error){failed=true;throw error;}
  finally{try{if(context)await context.close();}catch(error){if(!failed)throw error;}finally{await fixture.close();}}
});

for(const viewport of [{width:390,height:844},{width:430,height:844},{width:768,height:844},{width:1440,height:844},{width:390,height:420}])test('Supervisor foreign AI is readonly and preserves own draft/File '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
  await page.setViewportSize(viewport);const state=await setup(page,{supervisor:true});
  await openClient(page,12,'Алексей Иванов');await expect(page.locator('#replyText')).toBeVisible();await page.locator('#replyText').fill('Мой незаконченный ответ');await page.locator('#replyFile').setInputFiles({name:'keep.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic own attachment')});await page.evaluate(()=>window.supervisorOwnFile=document.querySelector('#replyFile').files[0]);
  await openClient(page,11,'Анна Морозова');await page.getByRole('button',{name:'AI · Просмотр',exact:true}).click();await expect(page.locator('#aiDraftPanel')).toBeVisible();await expect(page.locator('#aiDraftStatus')).toContainText('Просмотр руководителя');await expect(page.locator('#aiDraftInsert')).toBeHidden();await expect(page.locator('#composer')).toBeHidden();await expect(page.locator('#conversationTitle')).toBeVisible();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);const b=await page.locator('#aiDraftPanel').boundingBox();expect(b.x).toBeGreaterThanOrEqual(0);expect(b.x+b.width).toBeLessThanOrEqual(viewport.width+1);expect(b.y+b.height).toBeLessThanOrEqual(viewport.height+1);const host=await page.locator('#conversationZone').boundingBox();expect(b.x).toBeGreaterThanOrEqual(host.x);expect(b.x+b.width).toBeLessThanOrEqual(host.x+host.width+1);
  const directory=path.join(root,'manager2-artifacts');fs.mkdirSync(directory,{recursive:true});await page.screenshot({animations:'disabled',path:path.join(directory,'supervisor-ai-'+browserName+'-'+viewport.width+'-'+viewport.height+'.png')});
  await page.locator('#aiDraftRetry').click();await expect.poll(()=>state.aiCalls().filter(c=>c.action==='generate').length).toBe(1);await page.locator('#aiDraftPanel .aiDraftClose').click();await openClient(page,12,'Алексей Иванов');await expect(page.locator('#replyText')).toHaveValue('Мой незаконченный ответ');await expect(page.locator('#mediaSelection')).toContainText('keep.txt');expect(state.aiCalls().filter(c=>c.action==='validate')).toEqual([]);clean(state);
});

for(const viewport of [{width:390,height:844},{width:430,height:844},{width:768,height:844},{width:1440,height:844},{width:390,height:420}])test('Owner AI opens a waiting client before take and preserves draft '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
  // Follow the real Inbox/Back path and await the selected client's visible state.
  const openClient=async(id,name)=>{if(await page.locator('#mobileBack').isVisible()){await page.locator('#mobileBack').click();await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox')}await page.locator(`#inboxList [data-conversation-id="${id}"] .m2RowOpen`).click();await expect(page.locator('#conversationTitle')).toHaveText(name)};
  await page.setViewportSize(viewport);const state=await setup(page,{owner:true,ownerState:'waiting_manager'});await openClient(12,'Алексей Иванов');await expect(page.locator('#replyText')).toBeEnabled();await page.locator('#replyText').fill('Мой ответ другому клиенту');await page.locator('#replyFile').setInputFiles({name:'owner-file.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic owner File')});
  await openClient(11,'Анна Морозова');await page.getByRole('button',{name:'AI · Просмотр',exact:true}).click();await expect(page.locator('#aiDraftPanel')).toBeVisible();await expect(page.locator('#aiDraftStatus')).toContainText('Режим владельца');await expect(page.locator('#aiDraftInsert')).toBeHidden();await expect(page.locator('#composer')).toBeHidden();
  expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);const box=await page.locator('#aiDraftPanel').boundingBox();expect(box.x).toBeGreaterThanOrEqual(0);expect(box.x+box.width).toBeLessThanOrEqual(viewport.width+1);expect(box.y+box.height).toBeLessThanOrEqual(viewport.height+1);const directory=path.join(root,'manager2-artifacts');fs.mkdirSync(directory,{recursive:true});await page.screenshot({animations:'disabled',path:path.join(directory,'owner-ai-'+browserName+'-'+viewport.width+'-'+viewport.height+'.png')});
  await page.locator('#aiDraftRetry').click();await expect.poll(()=>state.aiCalls().filter(c=>c.action==='generate').length).toBe(1);await page.locator('#aiDraftPanel .aiDraftClose').click();await openClient(12,'Алексей Иванов');await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue('Мой ответ другому клиенту');await expect(page.locator('#mediaSelection')).toContainText('owner-file.txt');expect(state.aiCalls().filter(c=>c.action==='validate')).toEqual([]);clean(state);
});
for(const viewport of [{width:390,height:844},{width:1440,height:900}])test('AI usage distinguishes base-rule editions without replay or review '+viewport.width,async({page,browserName})=>{
  await page.setViewportSize(viewport);const state=await setupAiUsage(page);
  try{
    const cases=page.locator('#usageCases .usageCase');await expect(cases).toHaveCount(20);await expect(page.locator('#usageStatus')).toHaveText('Готово.');
    const current=cases.nth(0).locator('.usageProvenance'),previous=cases.nth(1).locator('.usageProvenance'),preparedPreview=cases.nth(2).locator('.usageProvenance');
    await expect(current).toContainText('Общие правила: текущая редакция');await expect(current).toContainText('Черновик сохранён:');
    await expect(previous).toContainText('Общие правила: прежняя редакция');
    await expect(preparedPreview).toContainText('Первый просмотр готового ответа:');await expect(preparedPreview).not.toContainText('Черновик сохранён:');
    await expect(preparedPreview).toHaveAttribute('title',/не время его подготовки/);await expect(current).toHaveAttribute('title',/не подтверждает модель/);
    await expect(cases.nth(0).locator('.usageCaseHeader')).toContainText('Отправлено');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);
    const directory=path.join(root,'manager2-artifacts');fs.mkdirSync(directory,{recursive:true});await page.screenshot({animations:'disabled',path:path.join(directory,'ai-usage-base-rules-'+browserName+'-'+viewport.width+'.png')});
    expect(state.calls.map(c=>c.action)).toEqual(['identity','list']);expect(state.errors).toEqual([]);expect(state.unexpected).toEqual([]);
  }finally{await state.cleanup()}
});
// Keep the report's case locations in the audited, existing spec inventory.
(function supervisorAnalyticsCases(){
  const shell=execFileSync('php',['manager2/analytics.php'],{cwd:sourceRoot,encoding:'utf8'});
  const scope={project_id:1,project_key:'anytour',display_name:'AnyTour',version:1,include_unsourced:false,sources:[{id:11,name:'Основной источник',channel:'telegram'}]};
  const allResult=(offset=0)=>({ok:true,access_revision:'1'.repeat(64),as_of:'2026-10-22T10:00:00Z',mode:'started',metric:'all',totals:{conversations:206,assigned:205,waiting:155,requested:205,replied:103,continued:52,ready_candidates:7,won:1,lost:0,recorded_stage:1},first_reply:{n:103,p50_seconds:60,p95_seconds:120},by_manager:[{manager_id:9,manager_name:'Ответственный менеджер',conversations:206,waiting:155,replied:103,reply_n:103}],period_events:{requests:206,assignments:205,reply_messages:104,reply_conversations:104,delivery_failures:1},rows:Array.from({length:offset?50:50},(_,i)=>({id:1205-offset-i,display_name:'Синтетический клиент '+(offset+i+1),channel:'telegram',manager_id:9,manager_name:'Ответственный менеджер',first_reply_at:i%2?'2026-10-22T10:00:00Z':null,first_reply_seconds:i%2?60:null,first_reply_manager_id:i%2?7:null})),has_more:offset<150,next_cursor:1156-offset});
  const result=(offset=0,manager=0)=>{const r=allResult(offset);if(!manager)return r;return {...r,totals:{conversations:55,assigned:55,waiting:15,requested:55,replied:23,continued:12,ready_candidates:2,won:0,lost:0,recorded_stage:0},first_reply:{n:23,p50_seconds:60,p95_seconds:120},by_manager:[{manager_id:9,manager_name:'Ответственный менеджер',conversations:55,waiting:15,replied:23,reply_n:23}],rows:Array.from({length:offset?5:50},(_,i)=>({...r.rows[i],id:2205-offset-i,display_name:'Клиент команды B '+(offset+i+1)})),has_more:offset===0,next_cursor:offset?null:2156}};
  async function setup(page,{admin=false}={}){
    const calls=[],errors=[],unexpected=[],held=[];let mode='success',grant=null;
    page.on('pageerror',e=>errors.push(e.message));await page.route('**/*',async route=>{
      const req=route.request(),url=new URL(req.url());const json=(body,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify({viewer_id:4,...body})});
      if(url.origin!==origin){unexpected.push(req.url());return route.abort()}
      if(req.method()==='GET'&&url.pathname==='/manager2/analytics.php')return route.fulfill({contentType:'text/html',body:shell});
      if(req.method()==='GET'&&url.pathname.startsWith('/manager/assets/'))return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':'application/javascript',body:fs.readFileSync(path.join(sourceRoot,url.pathname.slice(1)))});
      if(req.method()==='GET'&&url.pathname==='/favicon.ico')return route.fulfill({status:204,body:''});
      if(req.method()!=='POST'){unexpected.push(req.method()+' '+url.pathname);return route.abort()}
      const d=req.postDataJSON();calls.push({path:url.pathname,...d});
      if(url.pathname==='/manager/supervision-api.php'&&d.action==='identity')return json({ok:true,manager:{id:4,role:admin?'admin':'manager',display_name:'Руководитель'},csrf:'synthetic-csrf'});
      if(url.pathname==='/manager/api.php'&&d.action==='me')return json({ok:true,manager:{id:4,role:admin?'admin':'manager',display_name:'Руководитель'},csrf:'synthetic-csrf'});
      if(url.pathname!=='/manager/supervision-api.php'){unexpected.push(url.pathname);return json({ok:false,error:'unexpected'},400)}
      expect(d.csrf).toBe('synthetic-csrf');
      if(d.action==='scope')return json({ok:true,scopes:[scope],managers:[{id:9,name:'Ответственный менеджер'}]});
      if(d.action==='analytics'){
        if(mode==='hold'){mode='success';held.push(()=>json(result(d.cursor?50:0,Number(d.manager_id))));return}
        if(mode==='account')return json({...result(),viewer_id:9});
        if(mode==='scope')return json({...result(d.cursor?50:0,Number(d.manager_id)),access_revision:'2'.repeat(64)});
        if(mode==='denied')return json({ok:false,error:'forbidden'},403);
        if(mode==='error')return json({ok:false,error:'analytics_unavailable'},503);
        if(mode==='empty')return json({...result(),totals:Object.fromEntries(Object.keys(result().totals).map(k=>[k,0])),rows:[],by_manager:[],has_more:false,next_cursor:null});
        return json(result(d.cursor?50:0,Number(d.manager_id)));
      }
      if(d.action==='directory')return json({ok:true,projects:[{id:1,display_name:'AnyTour'}],managers:[{id:4,project_id:1,login:'synthetic-manager',display_name:'Руководитель'}],sources:[{id:11,project_id:1,display_name:'Основной источник'}],grants:grant?[grant]:[]});
      if(d.action==='set'){grant={manager_id:d.manager_id,project_id:d.project_id,enabled:Number(d.enabled),include_unsourced:Number(d.include_unsourced),source_ids:d.source_ids,version:1};return json({ok:true,...grant})}
      unexpected.push(d.action);return json({ok:false,error:'unexpected'},400);
    });
    await page.goto(origin+'/manager2/analytics.php');await expect(page.locator('#analyticsStatus')).toHaveText('Готово.');return {calls,errors,unexpected,setMode:v=>mode=v,releaseHeld:async()=>{for(const send of held.splice(0))await send()}};
  }
  for(const v of [{width:390,height:844},{width:430,height:844},{width:768,height:844},{width:1440,height:844},{width:390,height:420}])test('Supervisor analytics complete totals, readonly pages and responsive states '+v.width+'x'+v.height,async({page,browserName})=>{
    await page.setViewportSize(v);const s=await setup(page);await expect(page.locator('#analyticsTotals')).toContainText('206');await expect(page.locator('#analyticsRows .dialogue')).toHaveCount(50);await expect(page.locator('#analyticsLatency')).toContainText('N = 103');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);const dir=path.join(root,'manager2-artifacts');fs.mkdirSync(dir,{recursive:true});await page.screenshot({animations:'disabled',path:path.join(dir,'supervisor-analytics-'+browserName+'-'+v.width+'-'+v.height+'.png')});
    await page.locator('#analyticsMore').click();await expect(page.locator('#analyticsRows .dialogue')).toHaveCount(100);expect(s.calls.filter(c=>c.action==='analytics').at(-1).cursor).toBe(1156);await expect(page.locator('#analyticsRows a').first()).toHaveAttribute('href','/manager2/#conversation=1205');await expect(page.locator('#analyticsRows a').first()).toHaveAttribute('target','_blank');
    s.setMode('empty');await page.getByRole('button',{name:'Показать',exact:true}).click();await expect(page.locator('#analyticsStatus')).toContainText('данных нет');await expect(page.locator('#analyticsMore')).toBeHidden();
    s.setMode('error');await page.getByRole('button',{name:'Показать',exact:true}).click();await expect(page.locator('#analyticsStatus')).toContainText('Не удалось');await expect(page.locator('#analyticsReport')).toBeHidden();
    s.setMode('denied');await page.getByRole('button',{name:'Показать',exact:true}).click();await expect(page.locator('#analyticsStatus')).toContainText('отозван');await expect(page.locator('#analyticsApp')).toBeHidden();expect(s.calls.some(c=>['send','take','generate','validate','decision','set'].includes(c.action))).toBe(false);expect(s.errors).toEqual([]);expect(s.unexpected).toEqual([]);
  });
  test('Supervisor analytics keeps edited filters and late pages out of the applied cohort',async({page})=>{
    const s=await setup(page);const rows=page.locator('#analyticsRows .dialogue'),more=page.locator('#analyticsMore'),manager=page.locator('[name=manager_id]'),show=page.getByRole('button',{name:'Показать',exact:true});
    s.setMode('scope');await more.click();await expect(page.locator('#analyticsReport')).toBeHidden();await expect(rows).toHaveCount(0);await expect(page.locator('#analyticsStatus')).toContainText('Область доступа изменилась');await show.click();await expect(rows).toHaveCount(50);await more.click();await expect(rows).toHaveCount(100);s.setMode('success');
    await manager.selectOption('9');await expect(page.locator('#analyticsReport')).toBeHidden();await expect(more).toBeHidden();await expect(page.locator('#analyticsStatus')).toContainText('Фильтры изменены');const beforeApply=s.calls.filter(c=>c.action==='analytics').length;expect(s.calls.filter(c=>c.action==='analytics').at(-1).manager_id).toBe(0);
    await show.click();await expect(rows).toHaveCount(50);expect(s.calls.filter(c=>c.action==='analytics').length).toBe(beforeApply+1);await expect(page.locator('#analyticsTotals .metric strong').first()).toHaveText('55');await more.click();await expect(rows).toHaveCount(55);await expect(rows.first()).toContainText('команды B');expect(s.calls.filter(c=>c.action==='analytics').at(-1)).toMatchObject({manager_id:9,cursor:2156});
    await manager.selectOption('0');await show.click();await expect(rows).toHaveCount(50);s.setMode('hold');await more.click();await expect.poll(()=>s.calls.filter(c=>c.action==='analytics').at(-1)?.cursor).toBe(1156);
    await manager.selectOption('9');await show.click();await expect(rows).toHaveCount(50);await more.click();await expect(rows).toHaveCount(55);const late=page.waitForResponse(r=>r.request().method()==='POST'&&r.request().postDataJSON()?.action==='analytics'&&r.request().postDataJSON()?.cursor===1156);await s.releaseHeld();await (await late).finished();await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(resolve)));await expect(rows).toHaveCount(55);await expect(page.locator('#analyticsTotals .metric strong').first()).toHaveText('55');await expect(rows.last()).toContainText('команды B');await expect(more).toBeHidden();expect(s.errors).toEqual([]);expect(s.unexpected).toEqual([]);
  });
  test('Supervisor analytics never renders a different logged-in account response',async({page})=>{
    const s=await setup(page);s.setMode('account');await page.getByRole('button',{name:'Показать',exact:true}).click();await expect(page.locator('#analyticsApp')).toBeHidden();await expect(page.locator('#analyticsRows .dialogue')).toHaveCount(0);await expect(page.locator('#analyticsLogin')).toBeVisible();expect(s.errors).toEqual([]);expect(s.unexpected).toEqual([]);
  });
  test('Supervisor access command is explicit, exact account/source and readback before another write',async({page})=>{
    const s=await setup(page,{admin:true});await page.locator('#supervisorAdmin summary').click();await page.locator('#grantRead').click();await expect(page.locator('#grantIdentity')).toContainText('synthetic-manager · №4');await page.locator('#grantSources input').check();await page.locator('#grantEnabled').check();await page.locator('#grantSave').click();await expect(page.locator('#grantSave')).toBeDisabled();const sent=s.calls.filter(c=>c.action==='set');expect(sent).toHaveLength(1);expect(sent[0]).toMatchObject({manager_id:4,project_id:1,source_ids:[11],enabled:true,expected_version:0});await page.locator('#grantRead').click();await expect(page.locator('#grantIdentity')).toContainText('версия прав 1');await expect(page.locator('#grantSources input')).toBeChecked();await expect(page.locator('#grantEnabled')).toBeChecked();expect(s.errors).toEqual([]);expect(s.unexpected).toEqual([]);
  });
})();

// New current-dialogue surface only; existing profile/AI owners remain canonical.
for(const width of [390,1440])test(`current-trip panel keeps profile and ready reply in one dialogue ${width}`,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{readiness:true,profilePanel:true});
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Семейная поездка в Турцию');
  await expect(page.locator('#replyText')).toHaveValue(prepared().draft);
  await page.locator('#aiDraftOpen').click();await expect(page.locator('#aiDraftPanel')).toBeVisible();
  await page.locator('#replyText').fill('Мой неотправленный ответ');
  const tabs=page.context().pages().length;
  await openRequestProfile(page);
  const embedded=page.frameLocator('#m2RequestProfilePanel iframe');
  await expect(embedded.locator('#profileLabel')).toHaveValue('Семейная поездка в Турцию');
  await embedded.locator('#profileLabel').fill('Декабрь: семья с ребёнком7лет');
  await embedded.locator('#profileSave').click();
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Декабрь: семья с ребёнком7лет');
  await expect(page.locator('.m2RequestProfileState')).toContainText('Профиль сохранён');
  await expect(page.locator('#aiDraftPanel')).not.toBeVisible();
  await expect(page.locator('#m2CurrentTrip small')).toContainText('2 взр. + 1 дет. (7)');
  fs.mkdirSync('manager2-artifacts',{recursive:true});await page.screenshot({path:`manager2-artifacts/${browserName}-${width}-trip-profile.png`,animations:'disabled'});
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  await expect(page.locator('#m2RequestProfilePanel')).not.toBeVisible();
  await expect(page.locator('.m2ConversationMenu #m2RequestProfileOpen')).toBeFocused();
  await expect(page.locator('#replyText')).toHaveValue('Мой неотправленный ответ');
  expect(page.context().pages()).toHaveLength(tabs);
  await page.locator('#replyText').fill('');
  await expect(page.locator('#replyText')).toHaveValue('');
  await page.locator('#aiDraftOpen').click();await page.locator('#aiDraftInsert').click();
  await expect(page.locator('#replyText')).toHaveValue(prepared().draft);
  expect(state.calls.some(c=>c.action==='generate')).toBe(false);
  expect(state.calls.filter(c=>c.action==='save'&&c.path==='/manager/request-profile-api.php')).toHaveLength(1);
  if(width<=740)await openConversationMenu(page);
  await expect(page.locator('#tourSelectionOpen')).toBeVisible();
  expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);
  if(width<=740)await page.locator('#m2ConversationMenuToggle').click();
  const name=page.locator('#conversationTitle');await expect(name).toHaveText('Анна Морозова');
  expect(await name.evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
  const size=await page.evaluate(()=>({doc:document.documentElement.scrollWidth,viewport:innerWidth}));expect(size.doc).toBeLessThanOrEqual(size.viewport+1);
  fs.mkdirSync('manager2-artifacts',{recursive:true});await page.screenshot({path:`manager2-artifacts/${browserName}-${width}-trip-dialogue.png`,animations:'disabled'});
  clean(state);
});

test('current-trip panel closes on conversation and account change, ignores late profile reads',withTransitionDiagnostics(async({page})=>{
  await page.setViewportSize({width:390,height:900});const state=await setup(page,{profilePanel:true});
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Семейная поездка в Турцию');
  await openRequestProfile(page);
  await expect(page.frameLocator('#m2RequestProfilePanel iframe').locator('#profileLabel')).toHaveValue('Семейная поездка в Турцию');
  // Finish the native close's same-document Back before arranging the held read.
  await Promise.all([
    page.waitForEvent('framenavigated',{predicate:frame=>frame===page.mainFrame(),timeout:5000}),
    page.locator('#m2RequestProfilePanel').evaluate(el=>el.close())
  ]);
  await expect(page.locator('#m2RequestProfilePanel')).not.toBeVisible();
  await expect.poll(()=>page.evaluate(()=>({conversation:WorkspaceV2.S.current,screen:WorkspaceV2Mobile.getScreen(),historyConversation:history.state?.conversation_id,overlay:history.state?.workspaceV2Overlay?.id??null}))).toEqual({conversation:11,screen:'conversation',historyConversation:11,overlay:null});
  let release,entered;const waiting=new Promise(resolve=>{entered=resolve});
  state.setProfileHandler(async data=>{if(data.action!=='get'||data.conversation_id!==11)return;entered();await new Promise(resolve=>{release=resolve});return {body:{ok:true,viewer_id:7,conversation_id:11,profile:{label:'OLD PRIVATE TRIP',status:'fresh'}}};});
  await page.evaluate(()=>{WorkspaceV2.S.detail.messages.push({id:999,text:'Уточнение'});WorkspaceV2RequestProfile.sync()});await waiting;
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));release();
  await expect(page.locator('#conversationTitle')).toHaveText('Алексей Иванов');
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Другая поездка');
  await expect(page.locator('#m2RequestProfilePanel iframe')).toHaveCount(0);
  await expect(page.locator('body')).not.toContainText('OLD PRIVATE TRIP');
  await openRequestProfile(page);
  await expect(page.locator('#m2RequestProfilePanel')).toBeVisible();
  await page.evaluate(()=>WorkspaceV2.showAuthRecovery('Сессия изменилась'));
  await expect(page.locator('#m2RequestProfilePanel iframe')).toHaveCount(0);await expect(page.locator('#m2CurrentTrip')).not.toBeVisible();
  clean(state);
}));

test('current-trip panel retains unsaved profile and composer and consumes browser Back once',async({page})=>{
  await page.setViewportSize({width:390,height:900});const state=await setup(page,{profilePanel:true});
  await page.locator('#replyText').fill('Не потерять этот ответ');
  await page.evaluate(()=>{WorkspaceV2.S.detail.conversation.display_name='Александра Константиновна Дмитриевская';WorkspaceV2Conversation.renderHeader(WorkspaceV2.S.detail.conversation)});
  const name=page.locator('#conversationTitle');await expect(name).toContainText('Александра');
  expect(await name.evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
  expect(await name.evaluate(el=>el.scrollHeight<=el.clientHeight+1)).toBe(true);
  fs.mkdirSync('manager2-artifacts',{recursive:true});await page.screenshot({path:'manager2-artifacts/long-client-name-mobile.png',animations:'disabled'});
  const head=await page.locator('.conversationHead').boundingBox();expect(head.height).toBeLessThan(100);
  await openRequestProfile(page);
  const profile=page.frameLocator('#m2RequestProfilePanel iframe');await expect(profile.locator('#profileLabel')).toBeVisible();
  await profile.locator('#profileLabel').fill('Ещё не сохранённая поездка');
  await expect(page.locator('.m2RequestProfileState')).toContainText('Есть изменения');
  await page.goBack();await expect(page.locator('#m2RequestProfilePanel')).not.toBeVisible();
  expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);
  expect(await page.evaluate(()=>WorkspaceV2Mobile.getScreen())).toBe('conversation');
  await expect(page.locator('#replyText')).toHaveValue('Не потерять этот ответ');
  await openRequestProfile(page);
  await expect(profile.locator('#profileLabel')).toHaveValue('Ещё не сохранённая поездка');
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  expect(state.calls.filter(c=>c.action==='save'&&c.path==='/manager/request-profile-api.php')).toHaveLength(0);
  await page.locator('#conversationTitle').click();
  await expect(page.locator('[data-request-profile] a')).toBeVisible();await page.locator('[data-request-profile] a').click();
  await expect(profile.locator('#profileLabel')).toHaveValue('Ещё не сохранённая поездка');expect(page.context().pages()).toHaveLength(1);
  await page.getByRole('button',{name:'Готово',exact:true}).click();await page.locator('#mobileLeadClose').click();
  await expect(page.locator('#replyText')).toHaveValue('Не потерять этот ответ');
  await openConversationMenu(page);await expect(page.locator('.m2ConversationMenu #pwGroupOpen')).toBeVisible();
  await page.locator('#pwGroupOpen').click();await expect(page.locator('#pwDialog')).toBeVisible();
  await page.keyboard.press('Escape');await expect(page.locator('#pwDialog')).not.toBeVisible();
  await expect(page.locator('#pwGroupOpen')).toBeFocused();clean(state);
});

test('current-trip panel rejects forged child notifications and unexpected account identity',async({page})=>{
  const state=await setup(page,{profilePanel:true,readiness:true});
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Семейная поездка в Турцию');
  await openRequestProfile(page);
  await expect(page.frameLocator('#m2RequestProfilePanel iframe').locator('#profileLabel')).toBeVisible();
  await page.evaluate(()=>{const old=WorkspaceV2AiDraft.resetSession;window.profileResetCount=0;WorkspaceV2AiDraft.resetSession=(...args)=>{window.profileResetCount++;return old(...args)};const f=document.querySelector('#m2RequestProfilePanel iframe'),panel=new URL(f.src).searchParams.get('panel');window.postMessage({type:'anytour.request-profile',action:'saved',panel,conversation_id:11,viewer_id:7},location.origin)});
  await page.frameLocator('#m2RequestProfilePanel iframe').locator('body').evaluate(()=>parent.postMessage({type:'anytour.request-profile',action:'saved',panel:'f'.repeat(32),conversation_id:11,viewer_id:7},location.origin));
  await expect.poll(()=>page.evaluate(()=>window.profileResetCount)).toBe(0);
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  state.setProfileHandler(async data=>data.action==='identity'?{body:{ok:true,viewer_id:8,csrf:'other-account'}}:{body:{ok:true,viewer_id:8,conversation_id:11,profile:{label:'PRIVATE OTHER ACCOUNT',status:'fresh'}}});
  await openRequestProfile(page);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(true);
  await expect(page.locator('#m2RequestProfilePanel iframe')).toHaveCount(0);await expect(page.locator('#m2CurrentTrip')).not.toBeVisible();
  await expect(page.locator('body')).not.toContainText('PRIVATE OTHER ACCOUNT');clean(state);
});

test('current-trip panel reconciles one uncertain profile write and invalidates the previous AI preview',async({page})=>{
  const state=await setup(page,{profilePanel:true,readiness:true});
  await expect(page.locator('#replyText')).toHaveValue(prepared().draft);await page.locator('#aiDraftOpen').click();await expect(page.locator('#aiDraftPanel')).toBeVisible();
  let committed=null;
  state.setProfileHandler(async data=>{
    if(data.action==='save'){committed=data;return {body:{ok:false,error:'network_error'}};}
    if(data.action==='operation')return {body:{ok:true,viewer_id:7,found:true,saved_version:2}};
    if(data.action==='get'&&committed)return {body:{ok:true,viewer_id:7,conversation_id:11,can_edit:true,context_sha256:'a'.repeat(64),profile:{version:2,status:'fresh',label:committed.label,boundary_message_id:1,fields:committed.fields},sources:[{id:1,sender_type:'customer',text:'Семейный отдых'}],history:[]}};
  });
  await openRequestProfile(page);const profile=page.frameLocator('#m2RequestProfilePanel iframe');
  await profile.locator('#profileLabel').fill('Подтверждённая запись');await profile.locator('#profileSave').click();
  await expect(profile.locator('#profileStatus')).toContainText('Сохранение не подтверждено');
  await profile.locator('#profileReconcile').click();await expect(profile.locator('#profileStatus')).toContainText('Запись подтверждена');
  await expect(page.locator('#aiDraftPanel')).not.toBeVisible();await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Подтверждённая запись');
  expect(state.calls.filter(c=>c.path==='/manager/request-profile-api.php'&&c.action==='save')).toHaveLength(1);
  expect(state.calls.filter(c=>c.path==='/manager/request-profile-api.php'&&c.action==='operation')).toHaveLength(1);clean(state);
});

test('current-trip panel cannot open after a delayed permission read and mobile Back to inbox',async({page})=>{
  await page.setViewportSize({width:390,height:900});const state=await setup(page,{profilePanel:true});
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Семейная поездка в Турцию');
  let release,entered;const waiting=new Promise(resolve=>{entered=resolve});
  state.setProfileHandler(async data=>{if(data.action!=='get')return;entered();await new Promise(resolve=>{release=resolve});return {body:{ok:true,viewer_id:7,conversation_id:11,profile:{status:'fresh',label:'Поздний разрешённый профиль'}}};});
  await openRequestProfile(page);await waiting;
  await page.goBack();await expect.poll(()=>page.evaluate(()=>WorkspaceV2Mobile.getScreen())).toBe('inbox');release();
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Поздний разрешённый профиль');
  await expect(page.locator('#m2RequestProfilePanel')).not.toBeVisible();expect(await page.evaluate(()=>WorkspaceV2Mobile.getScreen())).toBe('inbox');clean(state);
});

test('current-trip panel clears private form on canonical conversation access denial',async({page})=>{
  const state=await setup(page,{profilePanel:true});await openRequestProfile(page);
  await expect(page.frameLocator('#m2RequestProfilePanel iframe').locator('#profileLabel')).toHaveValue('Семейная поездка в Турцию');
  await page.route('**/manager/api.php',async route=>{const data=route.request().postDataJSON();if(data?.action==='detail'&&data.conversation_id===11)return route.fulfill({status:403,contentType:'application/json',body:JSON.stringify({ok:false,error:'forbidden'})});return route.fallback();});
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(false);
  await expect(page.locator('#m2RequestProfilePanel iframe')).toHaveCount(0);await expect(page.locator('#m2RequestProfilePanel')).not.toBeVisible();await expect(page.locator('#m2CurrentTrip')).not.toBeVisible();
  expect(await page.locator('#m2CurrentTrip').textContent()).not.toContain('Семейная поездка');
  await page.evaluate(()=>WorkspaceV2RequestProfile.sync());await expect(page.locator('#m2CurrentTrip')).not.toBeVisible();clean(state);
});

test('current-trip panel rechecks profile freshness after editing an existing message ID',async({page})=>{
  const state=await setup(page,{profilePanel:true});await expect(page.locator('#m2CurrentTrip .m2RequestStatus')).toHaveText('Запрос сверен с перепиской');
  const before=state.calls.filter(c=>c.path==='/manager/request-profile-api.php'&&c.action==='get').length;
  state.setProfileHandler(async data=>data.action==='get'?{body:{ok:true,viewer_id:7,conversation_id:11,profile:{version:1,label:'Уточнённые основания',status:'source_changed'}}}:undefined);
  state.messages.get(11).at(-1).text='Тот же ID: питание изменилось, отель нужно пересмотреть';
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await openConversationMenu(page);
  await expect(page.locator('#m2RequestStatus')).toHaveText('Исходные данные изменились. Сверьте запрос.');await expect(page.locator('.m2ConversationMenu #m2RequestStatus')).toBeVisible();
  expect(state.calls.filter(c=>c.path==='/manager/request-profile-api.php'&&c.action==='get').length).toBeGreaterThan(before);clean(state);
});


// New preparation controls use the actual personal-workspace/assistant assets.
// Synthetic API state only: no provider, customer send or production session.
for(const width of [390,1440])test('Manager2 preparation controls preserve the native reply and save scope and deadline '+width,async({page})=>{
 await page.setViewportSize({width,height:900});const state=await setup(page,{preparationControls:true});
 let saved;
 state.setPreparationHandler(async data=>{
  if(data.action!=='preparation_policy')return;
  saved=data;const until=data.until_utc||null;
  state.personal.version++;state.personal.state.ai_preparation={next_rule_version:2,all:data.scope==='all'?{enabled:data.enabled,until_utc:until,version:1}:null,conversations:data.scope==='conversation'?{'11':{enabled:data.enabled,until_utc:until,version:1}}:{}};
  return {body:{...state.personal,ok:true}};
 });
 await page.locator('#replyText').fill('Мой точный ответ');await page.locator('#replyFile').setInputFiles({name:'keep.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic File')});
 await page.locator('#replyText').evaluate(node=>{node.setSelectionRange(2,8,'backward');window.preparationNative={reply:node,form:document.getElementById('composer'),input:document.getElementById('replyFile'),file:document.getElementById('replyFile').files[0],selection:[node.selectionStart,node.selectionEnd,node.selectionDirection]}});
 await openPreparationSettings(page);await expect(page.locator('#pwPreparation')).toBeVisible();
 await page.locator('#pwPreparationScope').selectOption('all');await page.locator('#pwPreparationMode').selectOption('enabled');
 await page.locator('#pwPreparationTerm').selectOption('until');const deadline=new Date(Date.now()+3600000+2*3600000).toISOString().slice(0,16);
 await page.locator('#pwPreparationUntil').fill(deadline);await page.locator('#pwPreparationSave').click();
 await expect(page.locator('#pwStatus')).toHaveText('Автоподготовка настроена.');expect(saved).toMatchObject({action:'preparation_policy',scope:'all',enabled:true,expected_version:0});
 expect(saved.until_utc).toBe(new Date(deadline+':00+02:00').toISOString().slice(0,19).replace('T',' '));
 await expect(page.locator('#pwPreparationEffective')).toContainText('Включена до');await expect(page.locator('#pwPreparationEffective')).toContainText('Калининград');
 await page.locator('#pwClose').click();await expect(page.locator('#replyText')).toHaveValue('Мой точный ответ');await expect(page.locator('#mediaSelection')).toContainText('keep.txt');
 expect(await page.evaluate(()=>{const p=preparationNative,r=document.getElementById('replyText');return {same:r===p.reply&&document.getElementById('composer')===p.form&&document.getElementById('replyFile')===p.input&&document.getElementById('replyFile').files[0]===p.file,selection:[r.selectionStart,r.selectionEnd,r.selectionDirection],expected:p.selection}})).toEqual({same:true,selection:[2,8,'backward'],expected:[2,8,'backward']});
 clean(state);
});

test('Manager2 preparation unknown-write recovery and exclusions leave manual AI and files intact',async({page})=>{
 const state=await setup(page,{preparationControls:true});let saved,committed;
 state.setPreparationHandler(async data=>{
  if(data.action==='preparation_policy'){
   saved=data;state.personal.version++;
   state.personal.state.ai_preparation={next_rule_version:2,all:null,conversations:{'11':{enabled:false,until_utc:null,version:1}}};committed={...state.personal,ok:true};return {abort:true};
  }
  if(data.action==='operation')return {body:{...state.personal,found:true,result:committed}};
 });
 await page.locator('#replyText').fill('Свой черновик');await page.locator('#replyFile').setInputFiles({name:'retained.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic file')});
 await openPreparationSettings(page);await page.locator('#pwPreparationMode').selectOption('disabled');await page.locator('#pwPreparationSave').click();
 await expect(page.locator('#pwStatus')).toContainText('Исход сохранения неизвестен');await expect(page.locator('#pwPreparationSave')).toBeDisabled();
 await page.locator('#pwCheckOperation').click();await expect(page.locator('#pwStatus')).toHaveText('Автоподготовка настроена.');await expect(page.locator('#pwPreparationEffective')).toContainText('выключена');
 expect(state.calls.filter(call=>call.action==='preparation_policy')).toHaveLength(1);expect(state.calls.find(call=>call.action==='operation').operation_id).toBe(saved.operation_id);
 await page.locator('#pwClose').click();await page.locator('#aiDraftOpen').click();await expect(page.locator('#aiDraftInsert')).toBeEnabled();
 await expect(page.locator('#replyText')).toHaveValue('Свой черновик');await expect(page.locator('#mediaSelection')).toContainText('retained.txt');clean(state);
});

test('Manager2 preparation queue control uses admin queue CAS and the same operation recovery',async({page})=>{
 const state=await setup(page,{owner:true,ownerState:'waiting_manager',preparationControls:true});let saved;
 const queue={project_key:'anytour',version:0,rule:null};
 state.setPreparationHandler(async data=>{
  if(data.action==='queue_preparation_snapshot')return {body:{ok:true,queue_policy:queue}};
  if(data.action==='queue_preparation_policy'){saved=data;queue.version++;queue.rule={next_rule_version:2,all:{enabled:data.enabled,until_utc:null,version:1},conversations:{}};return {body:{...state.personal,ok:true,queue_policy:queue}};}
 });
 await openPreparationSettings(page);await expect(page.locator('#pwPreparationScope option[value="queue"]')).toHaveCount(1);
 await page.locator('#pwPreparationScope').selectOption('queue');await page.locator('#pwPreparationMode').selectOption('enabled');await page.locator('#pwPreparationSave').click();
 await expect(page.locator('#pwStatus')).toHaveText('Автоподготовка настроена.');expect(saved).toMatchObject({action:'queue_preparation_policy',scope:'all',expected_queue_version:0,enabled:true});
 await expect(page.locator('#pwPreparationEffective')).toContainText('Включена постоянно');clean(state);
});

test('Manager2 preparation expiry is visible and manual AI stays available',async({page})=>{
 const state=await setup(page,{preparationControls:true});
 state.personal.version=1;state.personal.state.ai_preparation={next_rule_version:2,all:{enabled:true,until_utc:new Date(Date.now()-60000).toISOString().slice(0,19).replace('T',' '),version:1},conversations:{}};
 await openPreparationSettings(page);await expect(page.locator('#pwPreparationEffective')).toContainText('Срок истёк');
 await page.locator('#pwClose').click();await page.locator('#aiDraftOpen').click();await expect(page.locator('#aiDraftInsert')).toBeEnabled();
 expect(state.calls.filter(call=>['preparation_policy','queue_preparation_policy'].includes(call.action))).toEqual([]);clean(state);
});

test('Manager2 preparation late save cannot replace a changed account policy',async({page})=>{
 const state=await setup(page,{preparationControls:true});let release,entered=false;
 const oldResult={ok:true,version:1,state:{...state.personal.state,ai_preparation:{next_rule_version:2,all:{enabled:false,until_utc:null,version:1},conversations:{}}}};
 state.setPreparationHandler(async data=>{if(data.action==='preparation_policy'){entered=true;await new Promise(resolve=>{release=resolve});return {body:oldResult}}});
 await openPreparationSettings(page);await page.locator('#pwPreparationScope').selectOption('all');await page.locator('#pwPreparationMode').selectOption('disabled');await page.locator('#pwPreparationSave').click();
 await expect.poll(()=>entered).toBe(true);
 await page.evaluate(async()=>{WorkspaceV2.S.manager={...WorkspaceV2.S.manager,id:8};WorkspaceV2.S.authGeneration++;await WorkspaceV2PersonalWorkspace.activate(8)});
 const completed=page.waitForResponse(response=>response.url().endsWith('/manager/personal-workspace-api.php')&&response.request().postDataJSON()?.action==='preparation_policy');release();await completed;
 expect(await page.evaluate(()=>WorkspaceV2PersonalWorkspace.preparationPermission(12,8).mode)).toBe('legacy');
 await expect(page.locator('#pwDialog')).not.toBeVisible();expect(state.calls.filter(call=>call.action==='preparation_policy')).toHaveLength(1);clean(state);
});

for(const viewport of [{width:390,height:420},{width:430,height:900},{width:1440,height:900}])test('daily manager flow keeps one request and native reply through card and Inbox '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
 await page.setViewportSize(viewport);const state=await setup(page,{profilePanel:true});
 // Let the initial confirmed profile finish before replacing it with this empty-profile fixture.
 await expect(page.locator('#m2CurrentTrip .m2RequestStatus')).toHaveText('Запрос сверен с перепиской');
 state.setProfileHandler(data=>data.action==='get'?{body:{ok:true,viewer_id:7,conversation_id:Number(data.conversation_id),profile:{label:'Текущая поездка',status:'empty',fields:{}}}}:null);
 state.setHandoffContext(11,null);expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
 await page.evaluate(()=>WorkspaceV2RequestProfile.refresh());
 const row=page.locator('#m2CurrentTrip'),profileButton=page.locator('#m2RequestProfileOpen');
 await expect(page.locator('#m2RequestStatus')).toHaveText('Сохранённого запроса пока нет. Уточните его по переписке.');await expect(row).toBeHidden();await expect(profileButton).toHaveCount(1);
 await openRequestProfile(page);await expect(page.locator('#m2RequestProfilePanel')).toBeVisible();
 await page.locator('#m2RequestProfilePanel').getByRole('button',{name:'Готово',exact:true}).click();
 await expect(profileButton).toBeFocused();await expect(profileButton).toBeVisible();await expect(page.locator('.m2ConversationMenu')).toHaveAttribute('open','');
 await page.locator('#m2ConversationMenuToggle').press('Escape');
 state.setHandoffContext(11,{summary:'Вылет 14.11. 7–8 ночей. Пхукет, Карон, Отель Корона4*.'});
 expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
 await page.evaluate(()=>{WorkspaceV2Conversation.renderHandoffContext();WorkspaceV2RequestProfile.refresh();});
 await expect(row).toBeVisible();await expect(row.locator('small')).toContainText('7–8 ночей');await expect(row.locator(':scope > summary')).toContainText('Запрос клиента');await expect(row.locator('.m2RequestStatus')).toHaveText('Сохранённого запроса пока нет. Уточните его по переписке.');await expect(row).not.toHaveAttribute('open','');await expect(row.locator('strong')).toBeHidden();await expect(page.locator('#mobileLeadBtn')).toBeHidden();await expect(page.locator('#assistantClientOpen')).toHaveCount(0);await expect(page.locator('#nextWaitingConversation')).toHaveCount(0);
 await page.locator('#replyText').fill('Начал отвечать клиенту сам');await page.locator('#replyFile').setInputFiles({name:'daily-flow.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic retained file, never sent')});const attachment=await settledMediaSelectionText(page);await page.evaluate(()=>{window.dailyReplyNode=document.getElementById('replyText');window.dailyFileNode=document.getElementById('replyFile');});
 await row.locator(':scope > summary').click();await expect(row.locator('.m2RequestStatus')).toBeVisible();
 for(const selector of ['.m2RequestTitle','small','.m2RequestStatus']){await row.locator(selector).scrollIntoViewIfNeeded();await expect(row.locator(selector)).toBeInViewport()}
 await settled(page);
 const requestLayout=await row.evaluate(el=>{
  const box=node=>{
   const r=node.getBoundingClientRect();let left=Math.max(0,r.left),right=Math.min(innerWidth,r.right),top=Math.max(0,r.top),bottom=Math.min(innerHeight,r.bottom);
   for(let parent=node.parentElement;parent;parent=parent.parentElement){const style=getComputedStyle(parent),p=parent.getBoundingClientRect();if(/auto|scroll|hidden|clip/.test(style.overflowX)){left=Math.max(left,p.left+parent.clientLeft);right=Math.min(right,p.left+parent.clientLeft+parent.clientWidth)}if(/auto|scroll|hidden|clip/.test(style.overflowY)){top=Math.max(top,p.top+parent.clientTop);bottom=Math.min(bottom,p.top+parent.clientTop+parent.clientHeight)}}
   const hit=right>left&&bottom>top?document.elementFromPoint((left+right)/2,(top+bottom)/2):null;
   return {left:r.left,right:r.right,top:r.top,bottom:r.bottom,width:r.width,height:r.height,paintWidth:Math.max(0,right-left),paintHeight:Math.max(0,bottom-top),hit:!!hit&&(hit===node||node.contains(hit))};
  };
  const summary=el.querySelector(':scope > summary'),content=el.querySelector(':scope > .m2RequestContent');
  return {row:box(el),summary:box(summary),title:box(summary.querySelector('.m2RequestTitle')),criteria:box(summary.querySelector('small')),content:box(content),status:box(content.querySelector('.m2RequestStatus'))};
 });
 fs.mkdirSync(path.join(root,'manager2-artifacts'),{recursive:true});await page.screenshot({animations:'disabled',path:path.join(root,'manager2-artifacts','request-summary-'+browserName+'-'+viewport.width+'-'+viewport.height+'.png')});
 console.log('REQUEST_SUMMARY_GEOMETRY '+JSON.stringify({viewport,requestLayout}));
 for(const name of ['title','criteria','status']){const target=requestLayout[name];expect(target.width,name+' width').toBeGreaterThan(0);expect(target.height,name+' height').toBeGreaterThan(0);expect(target.paintWidth,name+' viewport width').toBeGreaterThan(0);expect(target.paintHeight,name+' viewport height').toBeGreaterThan(0);expect(target.hit,name+' native hit').toBe(true)}
 expect(requestLayout.title.bottom).toBeLessThanOrEqual(requestLayout.criteria.top+1);
 expect(requestLayout.content.top).toBeGreaterThanOrEqual(requestLayout.summary.bottom-1);
 expect(requestLayout.status.top).toBeGreaterThanOrEqual(requestLayout.summary.bottom-1);
 expect(requestLayout.summary.left).toBeGreaterThanOrEqual(requestLayout.row.left-1);expect(requestLayout.content.right).toBeLessThanOrEqual(requestLayout.row.right+1);
 await row.locator('#handoffContext summary').click();await expect(row.locator('.handoffContextSummary')).toContainText('7–8 ночей');await expect(row.locator('.handoffContextSummary')).toContainText('Отель Корона4*');await expect(page.locator('#handoffContext')).toHaveCount(1);await row.locator(':scope > summary').click();
 await page.locator('#m2ConversationMenuToggle').click();await expect(page.locator('.m2ConversationMenu #ceOpen')).toHaveCount(0);await expect(page.locator('.m2ConversationMenu #assistantClientOpen')).toHaveCount(0);await expect(page.locator('#conversationSearchOpen')).toBeVisible();await page.locator('#m2ConversationMenuToggle').press('Escape');
 await page.locator('#conversationTitle').click();await expect(page.locator('#leadZone')).toBeVisible();await expect(page.locator('.leadHeaderActions #ceOpen')).toBeVisible();await page.locator('#mobileLeadClose').click();await expect(page.locator('#conversationTitle')).toBeFocused();await expect(page.locator('#replyText')).toHaveValue('Начал отвечать клиенту сам');await expect(page.locator('#mediaSelection')).toHaveText(attachment);
 await page.locator('#replyText').evaluate(el=>el.blur());await page.locator('#aiDraftOpen').click();await expect(page.locator('#aiDraftPanel')).toBeVisible();await readAssistantSection(page,'#aiDraftInsert');await page.locator('#aiDraftInsert').click();await expect(page.locator('#replyText')).toHaveValue('Начал отвечать клиенту сам\n'+proposal().draft);const draft=await page.locator('#replyText').inputValue();await expect(page.locator('#mediaSelection')).toHaveText(attachment);
 for(const id of [12,11]){if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()))await page.locator('#mobileBack').click();await page.locator('#inboxList [data-conversation-id="'+id+'"]').click();await expect(page.locator('#conversationTitle')).toHaveText(id===11?'Анна Морозова':'Алексей Иванов');}
 await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toHaveText(attachment);expect(await page.evaluate(()=>document.getElementById('replyText')===dailyReplyNode&&document.getElementById('replyFile')===dailyFileNode)).toBe(true);expect(await page.evaluate(()=>document.documentElement.scrollWidth-innerWidth)).toBeLessThanOrEqual(1);await expect(page.locator('#sendReply')).toBeInViewport();
 fs.mkdirSync(path.join(root,'manager2-artifacts'),{recursive:true});await page.screenshot({animations:'disabled',path:path.join(root,'manager2-artifacts','daily-flow-'+browserName+'-'+viewport.width+'-'+viewport.height+'.png')});expect(state.calls.some(c=>c.action==='send'||c.action==='generate')).toBe(false);clean(state);
});

for(const choice of [
  {decision:'allow',label:'Разрешить',width:1440},
  {decision:'deny',label:'Отмена',width:390},
])test('Current dialogue review OAuth '+choice.decision+' keeps explicit read-only consent '+choice.width,async({browser,browserName},testInfo)=>{
  const fixture=await startOAuthFixture(sourceRoot);
  const context=await browser.newContext({ignoreHTTPSErrors:true,proxy:fixture.proxy,serviceWorkers:'block',viewport:{width:choice.width,height:900}});
  let failed=false;
  try{
    const page=await context.newPage();
    await page.goto(fixture.origin+'/manager/fixture-session.php?actor=1');
    const url=new URL(fixture.authorization_path,fixture.origin);
    url.searchParams.set('scope','dialogues:read');
    await page.goto(url.href);
    await expect(page.getByRole('heading',{name:'Разрешить разбор текущих диалогов AnyTour в ChatGPT?'})).toBeVisible();
    await expect(page.locator('body')).toContainText('включая сообщения туристов, бота и менеджеров');
    await expect(page.locator('body')).toContainText('не отмечает их прочитанными');
    await expect(page.locator('body')).not.toContainText('Сохранение подготовленных ответов');
    await expect(page.locator('body')).not.toContainText('гостиничных исследований');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
    const image=testInfo.outputPath('dialogue-review-consent-'+choice.width+'-'+browserName+'.png');
    await page.screenshot({path:image,fullPage:true});
    await testInfo.attach('dialogue-review-consent',{body:fs.readFileSync(image),contentType:'image/png'});
    const sent=page.waitForRequest(request=>request.method()==='POST'&&new URL(request.url()).pathname==='/manager/ai-oauth.php');
    await page.getByRole('button',{name:choice.label,exact:true}).click({noWaitAfter:true});
    const body=new URLSearchParams((await sent).postData());
    expect([...body.keys()]).toEqual(['pending_id','csrf','decision']);
    expect(body.get('decision')).toBe(choice.decision);
    await expect.poll(()=>fixture.callbacks.length).toBe(1);
    expect(fixture.responses.find(item=>item.method==='POST'&&item.path==='/manager/ai-oauth.php').status).toBe(303);
    const callback=fixture.callbacks[0];
    expect(callback.searchParams.get('iss')).toBe(fixture.issuer);
    expect(callback.searchParams.get('state')).toBe('synthetic-state/a?b&c');
    if(choice.decision==='allow'){
      const code=callback.searchParams.get('code');
      expect(code).toMatch(/^[A-Za-z0-9_-]{43}$/);
      const response=await context.request.post(fixture.origin+'/manager/ai-oauth.php?action=token',{maxRedirects:0,form:{
        grant_type:'authorization_code',client_id:fixture.client_id,code,code_verifier:fixture.verifier,
        resource:fixture.resource,redirect_uri:fixture.redirect_uri,
      }});
      expect(response.status()).toBe(200);
      expect((await response.json()).scope).toBe('dialogues:read');
    }else{
      expect(callback.searchParams.get('error')).toBe('access_denied');
      expect(callback.searchParams.has('code')).toBe(false);
    }
    expect(fixture.unexpected).toEqual([]);
  }catch(error){failed=true;throw error;}
  finally{
    try{await context.close();}catch(error){if(!failed)throw error;}finally{await fixture.close();}
  }
});

for(const choice of [
  {decision:'allow',label:'Разрешить',width:1440},
  {decision:'deny',label:'Отмена',width:390},
])test('Selection publication OAuth '+choice.decision+' keeps separate selection consent '+choice.width,async({browser,browserName},testInfo)=>{
  const fixture=await startOAuthFixture(sourceRoot);
  const context=await browser.newContext({ignoreHTTPSErrors:true,proxy:fixture.proxy,serviceWorkers:'block',viewport:{width:choice.width,height:900}});
  let failed=false;
  try{
    const page=await context.newPage();
    await page.goto(fixture.origin+'/manager/fixture-session.php?actor=1');
    const url=new URL(fixture.authorization_path,fixture.origin);
    url.searchParams.set('scope','selections:write');
    await page.goto(url.href);
    await expect(page.getByRole('heading',{name:'Разрешить работу с подборками AnyTour в ChatGPT?'})).toBeVisible();
    await expect(page.locator('body')).toContainText('подготовка точной версии и просмотр её настоящих фотографий');
    await expect(page.locator('body')).toContainText('Сообщения клиентам не отправляются');
    await expect(page.locator('body')).not.toContainText('Сохранение подготовленных ответов');
    await expect(page.locator('body')).not.toContainText('гостиничных исследований');
    await expect(page.locator('body')).toContainText('не открывает переписки без отдельного разрешения');
    expect(await page.evaluate(()=>document.documentElement.scrollWidth<=window.innerWidth)).toBe(true);
    const image=testInfo.outputPath('selection-publication-consent-'+choice.width+'-'+browserName+'.png');
    await page.screenshot({path:image,fullPage:true});
    await testInfo.attach('selection-publication-consent',{body:fs.readFileSync(image),contentType:'image/png'});
    const sent=page.waitForRequest(request=>request.method()==='POST'&&new URL(request.url()).pathname==='/manager/ai-oauth.php');
    await page.getByRole('button',{name:choice.label,exact:true}).click({noWaitAfter:true});
    const body=new URLSearchParams((await sent).postData());
    expect([...body.keys()]).toEqual(['pending_id','csrf','decision']);
    expect(body.get('decision')).toBe(choice.decision);
    await expect.poll(()=>fixture.callbacks.length).toBe(1);
    expect(fixture.responses.find(item=>item.method==='POST'&&item.path==='/manager/ai-oauth.php').status).toBe(303);
    const callback=fixture.callbacks[0];
    expect(callback.searchParams.get('iss')).toBe(fixture.issuer);
    expect(callback.searchParams.get('state')).toBe('synthetic-state/a?b&c');
    if(choice.decision==='allow'){
      const code=callback.searchParams.get('code');
      expect(code).toMatch(/^[A-Za-z0-9_-]{43}$/);
      const response=await context.request.post(fixture.origin+'/manager/ai-oauth.php?action=token',{maxRedirects:0,form:{
        grant_type:'authorization_code',client_id:fixture.client_id,code,code_verifier:fixture.verifier,
        resource:fixture.resource,redirect_uri:fixture.redirect_uri,
      }});
      expect(response.status()).toBe(200);
      expect((await response.json()).scope).toBe('selections:write');
    }else{
      expect(callback.searchParams.get('error')).toBe('access_denied');
      expect(callback.searchParams.has('code')).toBe(false);
    }
    expect(fixture.unexpected).toEqual([]);
  }catch(error){failed=true;throw error;}
  finally{
    try{await context.close();}catch(error){if(!failed)throw error;}finally{await fixture.close();}
  }
});
