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
async function setup(page,{readiness=false,automatic=false,ensureHandler=null,preparedStatus=null,hideNotice=false,supervisor=false,owner=false,ownerState='manager',previewHandler=null,blocked=false,manualTask=false,profilePanel=false,preparationControls=false,unsupportedProject=false,nativeGhost=false,ghostProbe=null,ghostBinding=null,ghostEvent=null,ghostAudit=null}={}){
  const calls=[],unexpected=[],errors=[],messages=new Map(),suggestions=new Map(),readStates=new Map();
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
      if(data.action==='ack_read'&&readStates.has(data.conversation_id))return reply({ok:true,read_state:{
        ...readStates.get(data.conversation_id),last_read_message_id:Math.max(...data.message_ids)
      }});
      if(data.action==='detail')return reply({ok:true,read_state:readStates.get(data.conversation_id),conversation:conversation(data.conversation_id),messages:messages.get(data.conversation_id),...(nativeGhost?{draft_suggestion:suggestions.get(data.conversation_id)||null,ghost_pending:!!ghostProbe&&data.conversation_id===11,ghost_binding:data.conversation_id===11?ghostBinding?.():undefined}:{}),...(handoffContexts.has(Number(data.conversation_id))?{handoff_context:handoffContexts.get(Number(data.conversation_id))}:{}),delivery_failure:deliveryBlocked&&data.conversation_id===11?{category:'suspended',message:'Клиент недоступен в MAX'}:null,supervisor_read:(supervisor||owner)&&data.conversation_id===11,owner_read:owner&&data.conversation_id===11});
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
      if(data.action==='snapshot'){const snapshot=preparationControls?personal:require('./fixtures/personal-workspace-default').emptyPersonalWorkspaceSnapshot();snapshot.state.settings.ai_ready_notice=hideNotice?'hide':'show';return reply(snapshot);}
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
      if(preparedStatus&&data.action==='prepared_status')return reply(await preparedStatus(data));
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
  return {calls,unexpected,errors,personal,suggestions,readStates,setHandoffContext:(id,value)=>handoffContexts.set(Number(id),value),setPreparationHandler:handler=>{preparationHandler=handler},setProfileHandler:handler=>{profileHandler=handler},setAI:handler=>{ai=handler},setPreview:handler=>{preview=handler},setDeliveryBlocked:value=>{deliveryBlocked=value},completePreparation:()=>{automaticComplete=true},messages,aiCalls:()=>calls.filter(call=>call.path==='/manager/ai-draft.php'&&!['prepared_status','prepared_preview'].includes(call.action)),ensureCalls:()=>calls.filter(call=>call.action==='ensure_prepared'),previewCalls:()=>calls.filter(call=>call.action==='prepared_preview'),statusCalls:()=>calls.filter(call=>call.action==='prepared_status')};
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
  await page.setViewportSize({width,height:900});const state=await setup(page,{automatic:true,owner}),reply=page.locator('#replyText');await expect.poll(()=>state.ensureCalls().length).toBe(1);await expect(page.locator('#aiDraftPanel')).toBeHidden();await expect(page.locator('#aiPreparationNotice')).toBeHidden();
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
  return {state:'ready',last_tourist_message_id:id,draft:proposal().draft,next_action:'clarify',
    prepared_at:visualPreparedAt,expires_at:new Date(Date.now()+3600000).toISOString(),...changes};
}
function auditSuggestion(changes={}){
  return nativeSuggestion(35,{latest_message_id:35,expires_at:new Date(Date.now()+600000).toISOString().slice(0,19).replace('T',' '),...changes});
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
  let release;
  const state=await setup(page,{owner:true,profilePanel:true,
    ghostAudit:()=>release?auditSuggestion():new Promise(resolve=>{release=resolve})});
  // Start the audit polling clock at the empty response, independent of
  // navigation and fixture latency. The first quick read is due at 1 s.
  await expect.poll(()=>!!release).toBe(true);
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+500)));
  const first=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON()?.ghost_audit===true);
  release(null);
  await (await first).finished();
  await page.clock.runFor(1200);
  const audit=page.locator('#m2Assistant .m2GhostAudit');
  await expect(audit).toContainText(proposal().draft);
  expect(state.statusCalls()).toHaveLength(2);
  await page.clock.fastForward(3000);
  expect(state.statusCalls()).toHaveLength(2);
  auditReadOnly(state);
});
for(const width of [390,430,768,1440])test('Manager2 Ghost audit shows only the current read-only text '+width,async({page},testInfo)=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{owner:true,profilePanel:true,ghostAudit:auditSuggestion});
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
for(const width of [390,1440])test('Native Ghost Text checks readiness without reloading the transcript '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async data=>{
    ++probes;
    expect([data.conversation_id,data.latest_message_id]).toEqual([11,35]);
    return probes===1?{ok:true,ghost_pending:true,draft_suggestion:null}
      :{ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'3'.repeat(64)})};
  }});
  const ghost=page.locator('.m2ReplyGhost'),reply=page.locator('#replyText');
  const detailCount=()=>state.calls.filter(x=>x.path==='/manager/api.php'&&x.action==='detail').length;
  const before=detailCount();
  await expect(ghost).toBeVisible();
  expect(probes).toBe(2);
  expect(detailCount()).toBe(before);
  await expect(reply).toHaveValue('');
  await expect.poll(()=>state.calls.filter(x=>x.action==='ghost_text_event').map(x=>x.event)).toEqual(['shown']);
  const {ghost_delivery}=state.calls.find(x=>x.action==='ghost_text_event');
  expect(ghost_delivery).toEqual({via:'status',to_visible_ms:expect.any(Number)});
  expect(ghost_delivery.to_visible_ms).toBeGreaterThanOrEqual(0);
  clean(state);
});
for(const width of [390,1440])test('Native Ghost Text rechecks a ready result crossing a pending transcript refresh '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  let release,probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async data=>{
    const attempt=++probes;
    expect([data.conversation_id,data.latest_message_id]).toEqual([11,35]);
    if(attempt===1)await new Promise(resolve=>{release=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:attempt===1?'Старый снимок':proposal().draft
    })};
  }});
  await expect.poll(()=>!!release).toBe(true);
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+1000)));
  // A refresh can return pending while an earlier status call is still in flight.
  // Keep the clock stopped: no regular timer may be needed to revalidate.
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  const details=()=>state.calls.filter(call=>call.action==='detail'&&call.path==='/manager/api.php').length;
  const before=details();
  release();
  await expect.poll(()=>probes).toBe(2);
  await page.clock.resume();
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  await expect(page.locator('#replyText')).toHaveValue('');
  await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  expect(details()).toBe(before);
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
for(const width of [390,1440])for(const mode of ['hidden preference','policy off','ordinary supervisor'])test('Automatic editable preview respects '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});let release;const state=await setup(page,{readiness:true,hideNotice:mode==='hidden preference',supervisor:mode==='ordinary supervisor',previewHandler:async()=>{await new Promise(r=>{release=r});return {body:prepared()}}});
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

for(const width of [390,1440])test('Native Ghost Text tracks identical drafts and retries an unrecorded event once '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let attempts=0;
  const state=await setup(page,{nativeGhost:true,ghostEvent:async data=>({
    ok:true,recorded:data.message_id===36&&++attempts===2
  })});
  const shown=()=>state.calls.filter(c=>c.action==='ghost_text_event'&&c.event==='shown').map(c=>c.message_id);
  await refreshGhost(page,state,36);
  await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  await expect.poll(shown).toEqual([36,36]);
  await refreshGhost(page,state,37);
  await expect.poll(shown).toEqual([36,36,37,37]);
  await refreshGhost(page,state,37);
  await expect(page.locator('.m2ReplyGhost')).toBeVisible();
  expect(shown()).toEqual([36,36,37,37]);
});

async function ghostTabHidden(page,hidden){
  await page.evaluate(value=>{
    Object.defineProperty(document,'hidden',{configurable:true,value});
    Object.defineProperty(document,'visibilityState',{configurable:true,value:value?'hidden':'visible'});
    document.dispatchEvent(new Event('visibilitychange'));
  },hidden);
}
test('Native Ghost Text extends pending checks through twelve seconds and resumes only once',async({page})=>{
  const times=[];
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    times.push(Date.now());
    return {ok:true,ghost_pending:true,draft_suggestion:null};
  }});
  await expect.poll(()=>times.filter(t=>t-times[0]>8300).length,{timeout:14000}).toBe(2);
  const count=times.length;
  expect(count).toBeLessThanOrEqual(8); // The early cadence may include the four-second check.
  await ghostTabHidden(page,true);
  await ghostTabHidden(page,false);
  await expect.poll(()=>times.length,{timeout:1500}).toBe(count+1);
  await ghostTabHidden(page,true);
  await ghostTabHidden(page,false);
  await settled(page);
  expect(times).toHaveLength(count+1);
  clean(state);
});
test('Native Ghost Text rejects a status read across a hidden tab and shows a fresh result',async({page})=>{
  let release,reads=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    const first=++reads===1;
    if(first)await new Promise(resolve=>{release=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:first?'Устаревший текст':proposal().draft
    })};
  }});
  await expect.poll(()=>!!release).toBe(true);
  await ghostTabHidden(page,true);
  await ghostTabHidden(page,false);
  try{
    // Do not wait for the obsolete request, even if its response never arrives.
    await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  }finally{release()}
  await settled(page);
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(proposal().draft);
  // One extra revalidation is allowed if the foreground transcript overtook status.
  expect([2,3]).toContain(reads);
  clean(state);
});
test('Native Ghost Text retries failed shown only on a new visible impression',async({page})=>{
  let attempts=0;
  const state=await setup(page,{nativeGhost:true,ghostEvent:async()=>({ok:true,recorded:++attempts===3})});
  await refreshGhost(page,state,36);
  await expect.poll(()=>attempts).toBe(2);
  await refreshGhost(page,state,36);
  await settled(page);
  expect(attempts).toBe(2);
  for(let i=0;i<2;i++){
    await ghostTabHidden(page,true);
    await expect(page.locator('.m2ReplyGhost')).toBeHidden();
    await ghostTabHidden(page,false);
    await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
    await expect.poll(()=>attempts).toBe(3);
  }
  await settled(page);
  expect(attempts).toBe(3);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text scopes dismissal and events to the prepared version '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const first='1'.repeat(64),second='2'.repeat(64),third='3'.repeat(64);
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.ghost_version]);
  await refreshGhost(page,state,36,{ghost_version:first});
  await expect(ghost).toBeInViewport();
  await expect.poll(()=>events().length).toBe(1);
  await reply.press('Escape');
  await refreshGhost(page,state,36,{ghost_version:first});
  await expect(ghost).toBeHidden();
  // Edits can preserve both message ID and suggested text.
  state.messages.get(11).at(-1).text='Вопрос с правкой';
  await refreshGhost(page,state,36,{ghost_version:second});
  await expect(ghost).toBeInViewport();
  await expect.poll(()=>events().length).toBe(2);
  state.messages.get(11).at(-1).text='Ещё одна правка';
  await refreshGhost(page,state,36,{ghost_version:third});
  await expect.poll(()=>events().length).toBe(3);
  await expect(reply).toHaveValue('');
  await ghost.locator('.m2ReplyGhostAccept').click();
  await expect(reply).toHaveValue(proposal().draft);
  await page.keyboard.insertText(' Спасибо.');
  await expect.poll(events).toEqual([['shown',first],['shown',second],['shown',third],['accepted',third],['edited',third]]);
  expect(state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_delivery?.via))
    .toEqual(['refresh','refresh','refresh',undefined,undefined]);
  clean(state);
});

test('Native Ghost Text never retries a shown receipt against a successor version',async({page})=>{
  const first='1'.repeat(64),second='2'.repeat(64);
  let release;
  const held=new Promise(resolve=>{release=resolve});
  const state=await setup(page,{nativeGhost:true,ghostEvent:async data=>{
    if(data.ghost_version===first)await held;
    return {ok:true,recorded:data.ghost_version===second};
  }});
  const versions=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_version);
  try{
    await refreshGhost(page,state,36,{ghost_version:first});
    await expect.poll(versions).toEqual([first]);
    await refreshGhost(page,state,36,{ghost_version:second});
    await expect.poll(versions).toEqual([first,second]);
  }finally{release()}
  await settled(page);
  expect(versions()).toEqual([first,second]);
  clean(state);
});

for(const width of [390,768])test('Native Ghost Text waits for the conversation when Back restores the client card '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),root=page.locator('#workspaceRoot');
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.conversation_id]);
  await page.locator('#conversationTitle').click();
  await expect(root).toHaveAttribute('data-mobile-screen','lead');
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  await expect(root).toHaveAttribute('data-mobile-screen','conversation');
  state.suggestions.set(11,nativeSuggestion(35,{latest_message_id:35,ghost_version:'1'.repeat(64)}));
  await page.goBack();
  await expect(root).toHaveAttribute('data-mobile-screen','lead');
  await settled(page);
  await expect(page.locator('#leadZone')).toBeInViewport();
  // The sliding card can intersect the viewport before it covers the editor.
  await expect.poll(()=>page.locator('#replyText').evaluate(reply=>{
    const box=reply.getBoundingClientRect();
    return !!document.elementFromPoint(box.x+box.width/2,box.y+box.height/2)?.closest('#leadZone');
  })).toBe(true);
  expect(events()).toEqual([]);
  await ghostTabHidden(page,true);
  await ghostTabHidden(page,false);
  await settled(page);
  expect(events()).toEqual([]);
  await page.locator('#mobileLeadClose').click();
  await expect(root).toHaveAttribute('data-mobile-screen','conversation');
  await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  await expect.poll(events).toEqual([['shown',11]]);
  expect(state.calls.find(c=>c.action==='ghost_text_event').ghost_delivery.via).toBe('open');
  expect(state.calls.filter(c=>c.action==='ghost_text_status')).toEqual([]);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text recovers a missing impression on explicit acceptance before an edit '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const recorded=[],version='4'.repeat(64);
  let impressions=0;
  const state=await setup(page,{nativeGhost:true,ghostEvent:async({event,ghost_version})=>{
    // The first impression and retry fail. The server requires shown before
    // accepted and accepted before edited, even after connectivity recovers.
    const allowed=event==='shown'?++impressions>2:recorded.includes(event==='accepted'?'shown':'accepted');
    if(allowed&&ghost_version===version)recorded.push(event);
    return {ok:true,recorded:allowed&&ghost_version===version};
  }});
  state.suggestions.set(12,nativeSuggestion(35,{latest_message_id:35,ghost_version:version}));
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  const ghost=page.locator('.m2ReplyGhost'),reply=page.locator('#replyText');
  await expect(ghost).toBeInViewport();
  await expect.poll(()=>impressions).toBe(2);
  await page.evaluate(()=>WorkspaceV2ReplyEditor.settleGhostEvents(12));
  await ghost.locator('.m2ReplyGhostAccept').click();
  await expect(reply).toHaveValue(proposal().draft);
  await page.keyboard.insertText(' Спасибо.');
  await expect(reply).toHaveValue(proposal().draft+' Спасибо.');
  await page.evaluate(()=>WorkspaceV2ReplyEditor.settleGhostEvents(12));
  await expect.poll(()=>recorded).toEqual(['shown','accepted','edited']);
  const receipts=state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_delivery);
  expect(receipts[0]).toEqual({via:'open',to_visible_ms:expect.any(Number)});
  expect(receipts).toEqual([receipts[0],receipts[0],receipts[0],undefined,undefined]);
  expect(impressions).toBe(3);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text retains an in-flight result while the manager types '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let release,probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    if(++probes===1)await new Promise(resolve=>{release=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,ghost_version:'6'.repeat(64)
    })};
  }});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.conversation_id]);
  await expect.poll(()=>!!release).toBe(true);
  await reply.fill('Свой ответ');
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_text_status');
  release();
  await (await response).finished();
  await settled(page);
  await expect(reply).toHaveValue('Свой ответ');
  await expect(ghost).toBeHidden();
  expect(events()).toEqual([]);
  await reply.fill('');
  await expect(ghost).toBeInViewport();
  await expect.poll(events).toEqual([['shown',11]]);
  expect(probes).toBe(1);
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  await expect(ghost).toBeHidden();
  await expect(reply).toHaveValue('');
  clean(state);
});

test('Native Ghost Text never keeps a draft across a saved trip change',async({page})=>{
  const state=await setup(page,{nativeGhost:true,profilePanel:true});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await reply.fill('Не потерять');
  await refreshGhost(page,state,36,{latest_message_id:36,draft:'Старые условия',ghost_version:'1'.repeat(64)});
  await openRequestProfile(page);
  const profile=page.frameLocator('#m2RequestProfilePanel iframe');
  await profile.locator('#profileLabel').fill('Новая поездка');
  await profile.locator('#profileSave').click();
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Новая поездка');
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  await expect(reply).toHaveValue('Не потерять');
  await expect(page.locator('#m2GhostReview')).toBeHidden();
  await reply.fill('');
  await settled(page);
  await expect(ghost).toBeHidden();
  expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
  await refreshGhost(page,state,36,{latest_message_id:36,draft:'Новые условия',ghost_version:'2'.repeat(64)});
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Новые условия');
  clean(state);
});

test('Native Ghost Text defers a same-ID recheck until typing stops after the last slot',async({page})=>{
  await page.clock.install();
  let release,probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    if(++probes===1)await new Promise(resolve=>{release=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:probes===1?'Старый снимок':proposal().draft
    })};
  }});
  await expect.poll(()=>!!release).toBe(true);
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await reply.fill('Пишу');
  state.messages.get(11).at(-1).text='Изменённый вопрос';
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await page.clock.fastForward(12100);
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_text_status');
  release();
  await (await response).finished();
  await settled(page);
  expect(probes).toBe(1);
  await expect(ghost).toBeHidden();
  await reply.fill('');
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText(proposal().draft,{timeout:1500});
  expect(probes).toBe(2);
  clean(state);
});

test('Native Ghost Text rejects an unseen detail version arriving after a trip save',async({page})=>{
  const state=await setup(page,{nativeGhost:true,profilePanel:true});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await reply.fill('Мой ответ');
  await openRequestProfile(page);
  const profile=page.frameLocator('#m2RequestProfilePanel iframe');
  await profile.locator('#profileLabel').fill('Другая поездка');
  let release,held=false;
  await page.route('**/manager/api.php',async route=>{
    if(!held&&route.request().postDataJSON()?.action==='detail'){
      held=true;
      await new Promise(resolve=>{release=resolve});
    }
    await route.fallback();
  });
  state.suggestions.set(11,nativeSuggestion(35,{latest_message_id:35,ghost_version:'a'.repeat(64),draft:'Предыдущая поездка'}));
  const refresh=page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  try{
    await expect.poll(()=>!!release).toBe(true);
    await profile.locator('#profileSave').click();
    await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Другая поездка');
  }finally{release?.()}
  expect(await refresh).toBe(true);
  // Only this held response predates the save. Closing the panel can also
  // request a fresh, authorized transcript before the new answer is ready.
  state.suggestions.delete(11);
  expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion)).toBeNull();
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  await expect(reply).toHaveValue('Мой ответ');
  await reply.fill('');
  await settled(page);
  await expect(ghost).toBeHidden({timeout:800});
  expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
  await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:'b'.repeat(64),draft:'Актуальная поездка'});
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Актуальная поездка');
  clean(state);
});

function enableGhostRead(state,id=11){
  state.messages.get(id).at(-1).direction='inbound';
  state.readStates.set(id,{context:'fixture-read',acknowledge:true,last_read_message_id:34});
}
for(const width of [390,1440])test('Native Ghost Text adds a delivery receipt to an existing visible read while typing '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),version='a'.repeat(64),reply=page.locator('#replyText');
  const reads=()=>state.calls.filter(c=>c.action==='ack_read');
  await reply.fill('Пишу самостоятельно');
  enableGhostRead(state);
  await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:version});
  await expect.poll(()=>reads().length).toBe(1);
  expect(reads()[0].message_ids).toEqual([35]);
  expect(reads()[0].ghost_receipt).toEqual({message_id:35,version,via:'refresh'});
  await expect(reply).toHaveValue('Пишу самостоятельно');
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  expect(state.calls.filter(c=>c.action==='ghost_text_event'||c.action==='ghost_text_status')).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['open','refresh','wrong question','missing','invalid','auditor'])test('Native Ghost Text reports the pending version on read '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true});
  const id=mode==='open'||mode==='auditor'?12:11;
  const pending={message_id:mode==='wrong question'?33:35,pending_version:mode==='invalid'?'bad':'7'.repeat(64),ignored:'omit'};
  const reply=page.locator('#replyText');
  if(id===11)await reply.fill('Свой текст');
  enableGhostRead(state,id);
  await page.route('**/manager/api.php',async route=>{
    const data=route.request().postDataJSON();
    if(data.action==='ghost_text_status')return route.fulfill({json:{ok:true,ghost_pending:true,draft_suggestion:null}});
    if(data.action!=='detail'||data.conversation_id!==id)return route.fallback();
    return route.fulfill({json:{ok:true,read_state:state.readStates.get(id),supervisor_read:mode==='auditor',
      conversation:{id,manager_id:mode==='auditor'?9:7,status:'manager',channel:'telegram'},
      messages:state.messages.get(id),ghost_pending:true,draft_suggestion:null,
      ghost_pending_read:mode==='missing'?undefined:pending}});
  });
  if(id===12)await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  else await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  const reads=()=>state.calls.filter(c=>c.action==='ack_read');
  if(mode==='auditor'){
    await page.waitForTimeout(250);
    expect(reads()).toEqual([]);
  }else{
    await expect.poll(()=>reads().length).toBe(1);
    if(mode==='open'||mode==='refresh'){
      expect(reads()[0].ghost_receipt).toEqual({message_id:35,pending_version:'7'.repeat(64),via:mode});
    }else expect(reads()[0]).not.toHaveProperty('ghost_receipt');
  }
  if(id===11)await expect(reply).toHaveValue('Свой текст');
  expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  clean(state);
});

test('Native Ghost Text adds a first-open receipt only for the selected chat',async({page})=>{
  const state=await setup(page,{nativeGhost:true}),version='b'.repeat(64);
  enableGhostRead(state,12);
  state.suggestions.set(12,nativeSuggestion(35,{latest_message_id:35,ghost_version:version}));
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  const reads=()=>state.calls.filter(c=>c.action==='ack_read');
  await expect.poll(()=>reads().length).toBe(1);
  expect(reads()[0].ghost_receipt).toEqual({message_id:35,version,via:'open'});
  enableGhostRead(state);
  await page.evaluate(()=>WorkspaceV2Conversation.open(11));
  await expect.poll(()=>reads().length).toBe(2);
  expect(reads()[1]).not.toHaveProperty('ghost_receipt');
  clean(state);
});

for(const mode of ['unversioned','stale','expired','another question'])test('Native Ghost Text omits the receipt when '+mode,async({page})=>{
  const state=await setup(page,{nativeGhost:true});
  enableGhostRead(state);
  await refreshGhost(page,state,35,{
    latest_message_id:mode==='stale'?34:35,
    ghost_version:mode==='unversioned'?undefined:'c'.repeat(64),
    last_tourist_message_id:mode==='another question'?33:35,
    expires_at:new Date(Date.now()+(mode==='expired'?-60000:60000)).toISOString()
  });
  const reads=()=>state.calls.filter(c=>c.action==='ack_read');
  await expect.poll(()=>reads().length).toBe(1);
  expect(reads()[0].message_ids).toEqual([35]);
  expect(reads()[0]).not.toHaveProperty('ghost_receipt');
  clean(state);
});

test('Native Ghost Text never initiates an auditor read for a receipt',async({page})=>{
  await page.clock.install();
  const state=await setup(page,{nativeGhost:true,supervisor:true});
  enableGhostRead(state);
  await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:'d'.repeat(64)});
  await page.clock.fastForward(300);
  await settled(page);
  expect(state.calls.filter(c=>['ack_read','ghost_text_event'].includes(c.action))).toEqual([]);
  clean(state);
});

test('Native Ghost Text preserves status delivery in a later visible read',async({page})=>{
  const version='e'.repeat(64),draft=nativeSuggestion(35,{latest_message_id:35,ghost_version:version});
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>({ok:true,ghost_pending:false,draft_suggestion:draft})});
  await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  const reads=()=>state.calls.filter(c=>c.action==='ack_read');
  expect(reads()).toEqual([]);
  enableGhostRead(state);
  await refreshGhost(page,state,35,draft);
  await expect.poll(()=>reads().length).toBe(1);
  expect(reads()[0].ghost_receipt).toEqual({message_id:35,version,via:'status'});
  clean(state);
});

for(const width of [390,430])test('Native Ghost Text does not report a display under the full-screen trip editor '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true,profilePanel:true});
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.event);
  await openRequestProfile(page);
  await expect(page.frameLocator('#m2RequestProfilePanel iframe').locator('#profileLabel')).toBeVisible();
  enableGhostRead(state);
  await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:'2'.repeat(64)});
  await settled(page);
  const covered=await page.locator('#replyText').evaluate(el=>{
    const box=el.getBoundingClientRect(),panel=document.querySelector('#m2RequestProfilePanel iframe'),r=panel.getBoundingClientRect();
    return r.top<=box.top&&r.bottom>=box.bottom&&r.left<=box.left&&r.right>=box.right
      &&document.elementFromPoint(box.x+box.width/2,box.y+box.height/2)===panel;
  });
  expect(covered).toBe(true);
  expect(state.calls.filter(c=>c.action==='ack_read')).toEqual([]);
  expect(events()).toEqual([]);
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  await expect.poll(events).toEqual(['shown']);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text warns on an accepted price after an earlier message changes '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const warning=page.locator('#m2GhostReview');
  await refreshGhost(page,state,35,{latest_message_id:35,draft:'Цена 80 000 ₽.',ghost_version:'1'.repeat(64)});
  await ghost.locator('.m2ReplyGhostAccept').click();
  await expect(reply).toHaveValue('Цена 80 000 ₽.');
  if(width===390)await page.keyboard.insertText(' За двоих.');
  const text=await reply.inputValue();
  const stored=await page.evaluate(()=>JSON.parse(sessionStorage.getItem('workspaceV2.replySession.v1')).drafts.find(d=>d.id===11));
  expect(stored.text).toBe(text);
  expect(stored).not.toHaveProperty('ghostVersion');
  await expect(warning).toBeHidden();
  state.messages.get(11).at(-3).text='Едем втроём';
  state.suggestions.delete(11);
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await expect(warning).toBeHidden();
  await expect(reply).toHaveValue(text);
  state.suggestions.set(11,nativeSuggestion(35,{latest_message_id:35,draft:'Цена 95 000 ₽.',ghost_version:'2'.repeat(64)}));
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await expect(reply).toHaveValue(text);
  await expect(ghost).toBeHidden();
  await expect(warning).toBeInViewport({timeout:1500});
  await expect(warning).toContainText('Проверьте цену и условия');
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  await expect(warning).toBeHidden();
  await reply.fill('Ответ другому клиенту');
  await page.evaluate(()=>WorkspaceV2Conversation.open(11));
  await expect(reply).toHaveValue(text);
  await expect(warning).toBeInViewport();
  await reply.fill('');
  await expect(warning).toBeHidden();
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Цена 95 000 ₽.');
  await reply.fill('Новый ответ после очистки');
  await expect(warning).toBeHidden();
  await reply.fill('');
  await ghost.locator('.m2ReplyGhostAccept').click();
  await reply.press('Control+a');
  await page.keyboard.insertText('Заменил всё вручную');
  await refreshGhost(page,state,35,{latest_message_id:35,draft:'Новое подтверждение',ghost_version:'3'.repeat(64)});
  await expect(reply).toHaveValue('Заменил всё вручную');
  await expect(warning).toBeHidden();
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text warns about an accepted reply after saving a new trip '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true,profilePanel:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const warning=page.locator('#m2GhostReview'),price='За двоих 80 000 ₽.';
  await refreshGhost(page,state,35,{latest_message_id:35,draft:price,ghost_version:'1'.repeat(64)});
  await ghost.locator('.m2ReplyGhostAccept').click();
  await expect(reply).toHaveValue(price);
  let saved;
  state.setProfileHandler(async data=>{
    if(data.action==='save'){saved=data;return {body:{ok:true,viewer_id:7,conversation_id:11,saved_version:2}};}
    if(data.action==='get')return {body:{ok:true,viewer_id:7,conversation_id:11,can_edit:true,context_sha256:'a'.repeat(64),
      profile:{version:saved?2:1,status:'fresh',trip_id:(saved?'b':'a').repeat(32),label:saved?.label||'Прежняя поездка',boundary_message_id:saved?.boundary_message_id||1,fields:saved?.fields||{}},
      sources:[{id:1,sender_type:'customer',text:'Прежний запрос'},{id:35,sender_type:'customer',text:'Хочу новую поездку.'}],history:[],coverage_incomplete:false}};
  });
  await openRequestProfile(page);
  const profile=page.frameLocator('#m2RequestProfilePanel iframe');
  await profile.locator('#profileNewTrip').check();
  await profile.locator('#profileLabel').fill('Новая поездка');
  await profile.locator('#profileBoundary').selectOption('35');
  state.suggestions.delete(11);
  await profile.locator('#profileSave').click();
  await expect(page.locator('#m2CurrentTrip strong')).toHaveText('Новая поездка');
  expect(saved.new_trip).toBe(true);expect(saved.boundary_message_id).toBe(35);
  await expect(page.locator('.m2RequestProfileState')).toContainText('Профиль сохранён');
  await page.getByRole('button',{name:'Готово',exact:true}).click();
  await settled(page);
  await expect(reply).toHaveValue(price);await expect(ghost).toBeHidden();
  await expect(warning).toBeInViewport({timeout:1500});
  await expect(warning).toHaveText('Проверьте цену и условия перед отправкой.');
  expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion)).toBeNull();
  await expect(page.locator('.m2RequestProfileState')).toBeHidden();
  await reply.press('End');
  await page.keyboard.insertText(' Детали уточню.');
  await expect(warning).toBeVisible();
  const text=await reply.inputValue();
  const stored=await page.evaluate(()=>JSON.parse(sessionStorage.getItem('workspaceV2.replySession.v1')).drafts.find(d=>d.id===11));
  expect(stored.text).toBe(text);
  expect(stored).not.toHaveProperty('ghostVersion');
  expect(stored).not.toHaveProperty('ghostProfileSaved');
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  await expect(warning).toBeHidden();
  await page.evaluate(()=>WorkspaceV2Conversation.open(11));
  await expect(reply).toHaveValue(text);
  await expect(warning).toBeInViewport();
  if(width===390)await reply.fill('');
  else await reply.press('Control+a');
  await page.keyboard.insertText('Отвечу позже');
  await expect(warning).toBeHidden();
  await expect(reply).toHaveValue('Отвечу позже');
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text uses neutral wording for an identical successor '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const warning=page.locator('#m2GhostReview'),price='За двоих 80 000 ₽.';
  const update=version=>refreshGhost(page,state,35,{latest_message_id:35,draft:price,ghost_version:version.repeat(64)});
  await update('1');await ghost.locator('.m2ReplyGhostAccept').click();
  await expect(reply).toHaveValue(price);
  await update('1');await settled(page);
  await expect(warning).toBeHidden();
  await update('2');await settled(page);
  await expect(reply).toHaveValue(price);
  expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion.draft===document.getElementById('replyText').value)).toBe(true);
  await expect(warning).toBeInViewport();
  await expect(warning).toHaveText('Проверьте цену и условия перед отправкой.',{timeout:1500});
  expect(state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.event)).toEqual(['shown','accepted']);
  clean(state);
});
for(const denied of [false,true])for(const width of [390,1440])test('Native Ghost Text restarts pending status after reassignment to the same manager '+(denied?'403 ':'supervisor ')+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let release,probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    const attempt=++probes;
    if(attempt===1)await new Promise(resolve=>{release=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:attempt===1?'Старый снимок':'Текущий снимок',ghost_version:String(attempt).repeat(64)
    })};
  }});
  await expect.poll(()=>!!release).toBe(true);
  let transferred=true;
  await page.route('**/manager/api.php',route=>{
    if(!transferred||route.request().postDataJSON().action!=='detail')return route.fallback();
    if(denied)return route.fulfill({status:403,json:{ok:false}});
    return route.fulfill({json:{ok:true,conversation:{id:11,status:'manager',manager_id:9,channel:'telegram'},
      messages:state.messages.get(11),supervisor_read:true,ghost_pending:false}});
  });
  try{
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(!denied);
    await expect(page.locator('.m2ReplyGhost')).toBeHidden();
    transferred=false;
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
    await expect.poll(()=>probes,{timeout:2300}).toBe(2);
    await expect(page.locator('.m2ReplyGhostText')).toHaveText('Текущий снимок');
  }finally{release()}
  await settled(page);
  await page.locator('.m2ReplyGhostAccept').click({timeout:2500});
  await expect(page.locator('#replyText')).toHaveValue('Текущий снимок');
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.ghost_version]))
    .toEqual([['shown','2'.repeat(64)],['accepted','2'.repeat(64)]]);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text reopens checks for a successor to a ready status with the same message ID '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  let probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    const attempt=++probes;
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:attempt===1?'Первый ответ':'Новый ответ',ghost_version:String(attempt).repeat(64)
    })};
  }});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Первый ответ');
  await reply.fill('Свой ответ');
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+500)));
  await page.clock.setSystemTime(new Date(await page.evaluate(()=>Date.now()+12100)));
  state.messages.get(11)[32].text='Исправленный вопрос';
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await page.clock.runFor(700);
  await expect(reply).toHaveValue('Свой ответ');
  await expect(ghost).toBeHidden();
  expect(probes).toBe(1);
  await reply.fill('');
  await page.clock.runFor(600);
  await expect.poll(()=>probes,{timeout:1200}).toBe(2);
  await page.clock.resume();
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Новый ответ');
  expect(probes).toBe(2);
  clean(state);
});

test('Native Ghost Text keeps the polling limit across repeated pending details',async({page})=>{
  await page.clock.install();
  let probes=0;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    ++probes;return {ok:true,ghost_pending:true,draft_suggestion:null};
  }});
  await expect.poll(()=>probes).toBeGreaterThan(0);
  await page.clock.pauseAt(new Date(await page.evaluate(()=>Date.now()+500)));
  await page.clock.fastForward(12100);
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  const count=probes;
  await page.clock.runFor(800);
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  expect(probes).toBe(count);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text requires a fresh press if the price changes before release '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText');
  const target=page.locator(width===390?'.m2ReplyGhostTap':'.m2ReplyGhostAccept');
  const price='Цена 95 000 ₽.';
  const accepted=()=>state.calls.filter(c=>c.action==='ghost_text_event'&&c.event==='accepted').map(c=>c.ghost_version);
  const press=async()=>{
    await settled(page);
    const box=await target.boundingBox();
    await page.mouse.move(box.x+box.width/2,box.y+box.height/2);
    await page.mouse.down();
  };
  await refreshGhost(page,state,35,{latest_message_id:35,draft:'Цена 80 000 ₽.',ghost_version:'1'.repeat(64)});
  await press();
  state.messages.get(11).at(-1).text='А если едем втроём?';
  await refreshGhost(page,state,35,{latest_message_id:35,draft:price,ghost_version:'2'.repeat(64)});
  await expect(page.locator('.m2ReplyGhostText')).toHaveText(price);
  await page.mouse.up();
  expect(await reply.inputValue()).toBe('');
  expect(accepted()).toEqual([]);
  await expect(page.locator('#m2GhostReview')).toBeHidden();
  // A normal refresh of the same offer during a second press must not block it.
  await press();
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await page.mouse.up();
  await expect(reply).toHaveValue(price);
  await expect.poll(accepted).toEqual(['2'.repeat(64)]);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text retains a confirmed price warning until the accepted version returns '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),warning=page.locator('#m2GhostReview');
  const update=n=>refreshGhost(page,state,35,{latest_message_id:35,draft:n===1?'Цена 80 000 ₽.':'Цена 95 000 ₽.',ghost_version:String(n).repeat(64)});
  const missing=async()=>{
    state.suggestions.delete(11);
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  };
  await update(1);
  await page.locator('.m2ReplyGhostAccept').click();
  await missing();
  await expect(warning).toBeHidden();
  state.messages.get(11).at(-1).text='А за троих?';
  await update(2);
  await expect(warning).toBeInViewport();
  await missing();
  await expect(reply).toHaveValue('Цена 80 000 ₽.');
  expect(await warning.isVisible()).toBe(true);
  await reply.press('End');
  await page.keyboard.insertText(' Уточню.');
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  await expect(warning).toBeHidden();
  await page.evaluate(()=>WorkspaceV2Conversation.open(11));
  await expect(reply).toHaveValue('Цена 80 000 ₽. Уточню.');
  await expect(warning).toBeInViewport();
  expect(await page.evaluate(()=>sessionStorage.getItem('workspaceV2.replySession.v1'))).not.toContain('ghostReplaced');
  await update(1);
  await expect(warning).toBeHidden();
  await missing();
  await expect(warning).toBeHidden();
  await update(2);
  await missing();
  await expect(warning).toBeVisible();
  await reply.press('Control+a');
  await page.keyboard.insertText('Напишу сам');
  await expect(reply).toHaveValue('Напишу сам');
  await expect(warning).toBeHidden();
  clean(state);
});

for(const width of [390,1440])test.describe('Native Ghost Text late tap '+width,()=>{
  test.use({hasTouch:true,viewport:{width,height:900}});
  test('does not accept a suggestion that appeared under a finger',async({page})=>{
    const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText');
    const target=page.locator('.m2ReplyGhostAccept');
    await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:'1'.repeat(64)});
    await settled(page);
    const box=await target.boundingBox();
    state.suggestions.delete(11);
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
    await settled(page);
    await expect(target).toBeHidden();
    await page.evaluate(next=>document.addEventListener('pointerup',()=>{
      WorkspaceV2.S.detail.draft_suggestion=next;
      WorkspaceV2ReplyEditor.syncGhost();
      WorkspaceV2ReplyEditor.resize();
    },{once:true,capture:true}),nativeSuggestion(35,{latest_message_id:35,ghost_version:'2'.repeat(64)}));
    const area=await reply.boundingBox();
    await page.touchscreen.tap(box.x+box.width/2,area.y+area.height-15);
    expect(await reply.inputValue()).toBe('');
    expect(state.calls.filter(c=>c.action==='ghost_text_event'&&c.event==='accepted')).toEqual([]);
    await target.tap();
    await expect(reply).toHaveValue(proposal().draft);
    clean(state);
  });
});

for(const width of [390,1440])for(const first of ['detail','status','unavailable'])test('Native Ghost Text validates late readiness across a foreground refresh without a pending hint '+first+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let foreground=false,probes=0,releaseDetail,releaseStatus;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    if(!foreground)return {ok:true,ghost_pending:true,draft_suggestion:null};
    const attempt=++probes;
    if(attempt===1)await new Promise(resolve=>{releaseStatus=resolve});
    if(first==='unavailable')return {ok:true,ghost_pending:false,draft_suggestion:null};
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:attempt===1?'До обновления':'Проверенный ответ',ghost_version:String(attempt).repeat(64)
    })};
  }});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await ghostTabHidden(page,true);
  // Advance the polling deadline without running the 15-second inbox refresh.
  await page.evaluate(()=>{const now=Date.now;Date.now=()=>now()+12100});
  await page.route('**/manager/api.php',async route=>{
    if(route.request().postDataJSON().action!=='detail')return route.fallback();
    await new Promise(resolve=>{releaseDetail=resolve});
    return route.fulfill({json:{ok:true,conversation:{id:11,status:'manager',manager_id:7,display_name:'После возврата',channel:'telegram'},
      messages:state.messages.get(11),ghost_pending:false,draft_suggestion:null}});
  });
  foreground=true;
  await ghostTabHidden(page,false);
  await expect.poll(()=>!!releaseDetail&&!!releaseStatus).toBe(true);
  await reply.fill('Пишу сам');
  const detail=async()=>{
    releaseDetail();
    await expect(page.locator('#conversationTitle')).toHaveText('После возврата');
  };
  const status=async()=>{
    const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='ghost_text_status');
    releaseStatus();
    await (await response).finished();
    await settled(page);
  };
  if(first!=='status'){await detail();await status()}else{await status();await detail()}
  await expect(reply).toHaveValue('Пишу сам');
  await expect(ghost).toBeHidden();
  expect(probes).toBe(1);
  await reply.fill('');
  if(first==='unavailable'){
    await settled(page);
    await expect(ghost).toBeHidden();
    expect(probes).toBe(1);
    clean(state);return;
  }
  await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Проверенный ответ',{timeout:1300});
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.ghost_version]))
    .toEqual([['shown','2'.repeat(64)]]);
  expect(probes).toBe(2);
  clean(state);
});

for(const width of [390,1440])for(const outcome of ['renewed','denied','dismissed'])test('Native Ghost Text checks a renewal after returning to a refresh that crossed expiry '+outcome+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const t=Date.now(),version='1'.repeat(64);
  const draft=until=>nativeSuggestion(35,{latest_message_id:35,ghost_version:version,prepared_at:new Date(t-3590000).toISOString(),expires_at:new Date(until).toISOString()});
  const old=draft(t+10000),fresh=draft(t+311000);
  if(outcome!=='dismissed')await reply.fill('Свой вариант');
  await refreshGhost(page,state,35,old);
  if(outcome==='dismissed'){await reply.press('Escape');await reply.fill('Свой вариант')}
  let release,checks=0;
  await page.route('**/manager/api.php',async route=>{
    const data=route.request().postDataJSON();
    if(data.action==='ghost_text_status'){
      ++checks;
      return route.fulfill({json:{ok:true,ghost_pending:false,draft_suggestion:outcome==='denied'?null:fresh}});
    }
    if(data.action!=='detail'||release)return route.fallback();
    await new Promise(done=>{release=done});
    return route.fulfill({json:{ok:true,conversation:{id:11,manager_id:7,status:'manager',channel:'telegram'},
      messages:state.messages.get(11),draft_suggestion:old,ghost_pending:false}});
  });
  await page.evaluate(()=>{window.heldRefresh=WorkspaceV2Conversation.refreshVisible()});
  await expect.poll(()=>!!release).toBe(true);
  await ghostTabHidden(page,true);
  await page.evaluate(()=>{const now=Date.now;Date.now=()=>now()+11000});
  state.suggestions.set(11,fresh);
  await ghostTabHidden(page,false);
  await settled(page);
  release();
  expect(await page.evaluate(()=>window.heldRefresh)).toBe(true);
  await expect(reply).toHaveValue('Свой вариант');
  await expect(ghost).toBeHidden();
  expect(checks).toBe(0);
  await reply.fill('');
  if(outcome!=='renewed'){
    if(outcome==='denied')await expect.poll(()=>checks).toBe(1);
    await settled(page);
    await expect(ghost).toBeHidden();
    expect(checks).toBe(outcome==='denied'?1:0);
    clean(state);return;
  }
  await expect(ghost).toBeInViewport({timeout:1400});
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.event)).toEqual(['shown']);
  expect(checks).toBe(1);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['ready','manual','expired','supervisor','stale','source','trip','changed','switch'])test('Native Ghost Text checks only a first open that crosses expiry '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  if(mode==='manual')await page.addInitScript(()=>{
    const updatedAt=Date.now();
    sessionStorage.setItem('workspaceV2.replySession.v1',JSON.stringify({version:1,managerId:7,selected:0,updatedAt,
      drafts:[{id:12,text:'Свой ответ',updatedAt,version:1}]}));
  });
  const state=await setup(page,{nativeGhost:true}),reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const t=Date.now(),version='1'.repeat(64),checks=[];
  const old=nativeSuggestion(35,{last_tourist_message_id:mode==='source'?34:35,latest_message_id:mode==='stale'?34:35,ghost_version:version,
    prepared_at:new Date(t-3590000).toISOString(),expires_at:new Date(t+(mode==='expired'?-1000:10000)).toISOString()});
  let release;
  await page.route('**/manager/api.php',async route=>{
    const data=route.request().postDataJSON();
    if(data.action==='ghost_text_status'){
      checks.push([data.conversation_id,data.latest_message_id]);
      if(mode==='switch')await new Promise(resolve=>{release=resolve});
      return route.fulfill({json:{ok:true,ghost_pending:false,draft_suggestion:{...old,
        ghost_version:mode==='changed'?'2'.repeat(64):version,expires_at:new Date(t+311000).toISOString()}}});
    }
    if(data.action!=='detail'||data.conversation_id!==12)return route.fallback();
    if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
    await page.evaluate(()=>{const now=Date.now;Date.now=()=>now()+11000});
    return route.fulfill({json:{ok:true,conversation:{id:12,status:'manager',manager_id:mode==='supervisor'?9:7,channel:'telegram'},
      supervisor_read:mode==='supervisor',messages:state.messages.get(12),ghost_pending:false,draft_suggestion:old}});
  });
  expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(true);
  if(mode==='manual'){
    await settled(page);
    expect(checks).toEqual([]);
    await expect(reply).toHaveValue('Свой ответ');
    await reply.fill('');
  }
  if(mode==='switch'){
    await expect.poll(()=>!!release,{timeout:1500}).toBe(true);
    await page.evaluate(()=>WorkspaceV2Conversation.open(11));
    release();
  }
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.conversation_id,c.ghost_version]);
  if(mode==='ready'||mode==='manual'){
    await expect(ghost).toBeInViewport({timeout:1500});
    await expect.poll(events).toEqual([['shown',12,version]]);
  }else{
    await settled(page);
    await expect(ghost).toBeHidden();
    expect(events()).toEqual([]);
  }
  expect(checks).toEqual(['expired','supervisor','stale','source','trip'].includes(mode)?[]:[[12,35]]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['ready','manual','expired','changed','chat','trip','denied','fresh detail','expired detail'])test('Native Ghost Text renews a status crossing expiry on return '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const version='1'.repeat(64);
  let returning=false,release,releaseDetail,probes=0,old;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    if(!returning)return {ok:true,ghost_pending:true,draft_suggestion:null};
    if(++probes===1){
      await new Promise(resolve=>{release=resolve});
      return {ok:true,ghost_pending:false,draft_suggestion:old};
    }
    return {ok:true,ghost_pending:false,draft_suggestion:mode==='denied'?null:{...old,
      ghost_version:mode==='changed'?'2'.repeat(64):version,expires_at:new Date(Date.now()+3911000).toISOString()}};
  }});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  if(mode.endsWith('detail'))await settled(page);
  await ghostTabHidden(page,true);
  // The question was pending at hide. The worker finished while the tab was away.
  const prepared=Date.now();
  old=nativeSuggestion(35,{latest_message_id:35,ghost_version:version,prepared_at:new Date(prepared).toISOString(),
    expires_at:new Date(prepared+3600000).toISOString()});
  await page.route('**/manager/api.php',async route=>{
    const data=route.request().postDataJSON();
    if(data.action!=='detail'||data.conversation_id!==11)return route.fallback();
    if(!mode.endsWith('detail'))return route.fulfill({status:503,json:{ok:false}});
    await new Promise(resolve=>{releaseDetail=resolve});
    return route.fulfill({json:{ok:true,conversation:{id:11,status:'manager',manager_id:7,channel:'telegram'},
      messages:state.messages.get(11),ghost_pending:false,draft_suggestion:mode==='expired detail'?old:
        {...old,expires_at:new Date(prepared+3911000).toISOString()}}});
  });
  await page.evaluate(ms=>{const now=Date.now;Date.now=()=>now()+ms},mode==='expired'?3601000:3590000);
  returning=true;
  await ghostTabHidden(page,false);
  await expect.poll(()=>!!release&&(!mode.endsWith('detail')||!!releaseDetail)).toBe(true);
  if(mode==='manual')await reply.fill('Свой ответ');
  if(mode==='chat')await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
  await page.evaluate(()=>{const now=Date.now;Date.now=()=>now()+11000});
  release();
  if(mode.endsWith('detail')){
    // The renewal gives the transcript 450 ms. Waiting for all UI animations
    // here can turn this into the slow-refresh case covered separately below.
    await page.waitForFunction(expires=>WorkspaceV2.S.detail.draft_suggestion?.expires_at===expires,old.expires_at,{polling:10,timeout:2000});
    expect(probes).toBe(1);
    releaseDetail();
  }else await settled(page);
  if(mode==='manual'){
    await expect(reply).toHaveValue('Свой ответ');
    expect(probes).toBe(1);
    await reply.fill('');
  }
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>[c.event,c.ghost_version]);
  if(mode==='ready'||mode==='manual'||mode.endsWith('detail')){
    await expect(ghost).toBeInViewport({timeout:1300});
    await expect.poll(events).toEqual([['shown',version]]);
  }else{
    await expect(ghost).toBeHidden();
    expect(events()).toEqual([]);
  }
  expect(probes).toBe(['expired','trip','chat','fresh detail'].includes(mode)?1:2);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['early','failure','old','reading','manual','edited','revoked','trip','version','question'])test('Native Ghost Text bounds a slow refresh during renewal '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const version='1'.repeat(64);
  let returning=false,release,finishDetail,finishRenewal,probes=0,old;
  const state=await setup(page,{nativeGhost:true,ghostProbe:async()=>{
    if(!returning)return {ok:true,ghost_pending:true,draft_suggestion:null};
    if(++probes===1){
      await new Promise(resolve=>{release=resolve});
      return {ok:true,ghost_pending:false,draft_suggestion:old};
    }
    if(mode==='reading')await new Promise(resolve=>{finishRenewal=resolve});
    return {ok:true,ghost_pending:false,draft_suggestion:{...old,expires_at:new Date(Date.now()+3911000).toISOString()}};
  }});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  await ghostTabHidden(page,true);
  const prepared=Date.now();
  old=nativeSuggestion(35,{latest_message_id:35,ghost_version:version,prepared_at:new Date(prepared).toISOString(),
    expires_at:new Date(prepared+3600000).toISOString()});
  await page.route('**/manager/api.php',async route=>{
    if(route.request().postDataJSON().action!=='detail')return route.fallback();
    await new Promise(resolve=>{finishDetail=resolve});
    if(mode==='revoked'||mode==='early'||mode==='failure')return route.fulfill({status:mode==='failure'?503:403,json:{ok:false}});
    if(mode==='question')state.messages.get(11).push({id:36,sender_type:'customer',text:'Новый вопрос'});
    if(mode==='version')old={...old,ghost_version:'2'.repeat(64)};
    if(mode==='edited')state.messages.get(11).at(-1).text='Уже другая поездка';
    return route.fulfill({json:{ok:true,conversation:{id:11,status:'manager',manager_id:7,channel:'telegram'},
      messages:state.messages.get(11),ghost_pending:false,draft_suggestion:old}});
  });
  await page.evaluate(()=>{const now=Date.now;Date.now=()=>now()+3590000});
  returning=true;
  await ghostTabHidden(page,false);
  await expect.poll(()=>!!release&&!!finishDetail).toBe(true);
  if(mode==='manual')await reply.fill('Свой ответ');
  await page.evaluate(()=>{const now=Date.now;Date.now=()=>now()+11000});
  release();
  if(mode==='early'){
    finishDetail();
    await expect(reply).toBeHidden();
    await expect(ghost).toBeHidden();
    expect(probes).toBe(1);
    clean(state);return;
  }
  try{
    if(mode==='manual'){
      await page.waitForTimeout(650);
      await expect(reply).toHaveValue('Свой ответ');
      expect(probes).toBe(1);
      await reply.fill('');
    }
    if(mode==='reading')await expect.poll(()=>!!finishRenewal,{timeout:1500}).toBe(true);
    else await expect(ghost).toBeInViewport({timeout:1400});
    if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
  }finally{finishDetail()}
  await settled(page);
  finishRenewal?.();
  if(['edited','revoked','trip','version','question'].includes(mode))await expect(ghost).toBeHidden();
  else await expect(ghost).toBeInViewport({timeout:1300});
  await settled(page);
  expect(probes).toBe(2);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['changed','manual','same','cycle','invalid','trip','chat','replace','clear','second'])
test('Native Ghost Text binds lightweight checks to pending detail '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const first='a'.repeat(64),next='b'.repeat(64),sent=[];
  let binding=mode==='invalid'?'invalid':first,release;
  const state=await setup(page,{nativeGhost:true,ghostBinding:()=>binding,ghostProbe:async data=>{
    const attempt=sent.push(data.ghost_binding);
    if(attempt===1)await new Promise(resolve=>{release=resolve});
    if(mode==='cycle'||(mode==='second'?attempt===2:attempt===1&&!['replace','clear'].includes(mode))){
      if(mode!=='same')binding=binding===first?next:first;
      return {ok:true,ghost_context_changed:true,ghost_pending:false,draft_suggestion:null};
    }
    return {ok:true,ghost_pending:false,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft:attempt===1?'Недействительный ответ':'Проверенный ответ',ghost_version:'c'.repeat(64)
    })};
  }});
  const ghost=page.locator('.m2ReplyGhost'),reply=page.locator('#replyText');
  const details=()=>state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&c.conversation_id===11).length;
  const before=details();
  if(mode==='invalid'){
    expect(await page.evaluate(()=>WorkspaceV2.S.detail.ghost_pending)).toBe(false);
    release?.();
    expect(sent).toEqual([]);
    await expect(ghost).toBeHidden();
    clean(state);return;
  }
  await expect.poll(()=>!!release).toBe(true);
  try{
    if(mode==='manual')await reply.fill('Ручной ответ');
    if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
    if(mode==='chat')await page.evaluate(()=>WorkspaceV2Conversation.open(12));
    if(['replace','clear','second'].includes(mode)){
      if(mode!=='second')binding=mode==='clear'?undefined:next;
      await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
      // A different attempt starts independently, even while the old request hangs.
      if(mode!=='second')await expect.poll(()=>sent.length,{timeout:1700}).toBe(2);
    }
  }finally{release()}
  if(mode==='manual'){
    await settled(page);
    await expect(reply).toHaveValue('Ручной ответ');
    await expect(ghost).toBeHidden();
    expect(details()).toBe(before);
    await reply.fill('');
  }
  if(['same','trip','chat','cycle'].includes(mode)){
    await page.waitForTimeout(1100);
    await expect(ghost).toBeHidden();
    expect(sent).toEqual(mode==='cycle'?[first,next]:[first]);
    expect(details()).toBe(before+Number(['same','cycle'].includes(mode)));
    expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
  }else{
    await expect(ghost.locator('.m2ReplyGhostText')).toHaveText('Проверенный ответ',{timeout:2700});
    expect(sent).toEqual(mode==='second'?[first,first,next]:[first,mode==='clear'?undefined:next]);
    expect(details()).toBe(before+(mode==='second'?2:1));
    await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.event)).toEqual(['shown']);
  }
  clean(state);
});

for(const width of [390,1440])for(const changed of [false,true])
test('Native Ghost Text waits for bound status instead of passive preview '+changed+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const first='a'.repeat(64),next='b'.repeat(64),sent=[];
  const draft=nativeSuggestion(35,{latest_message_id:35,ghost_version:'c'.repeat(64)});
  let binding=first,release;
  const state=await setup(page,{nativeGhost:true,readiness:true,automatic:true,ghostBinding:()=>binding,
    previewHandler:async()=>({body:prepared({preparation_source:'manager2_automatic',draft_suggestion:draft})}),
    ghostProbe:async data=>{
      if(sent.push(data.ghost_binding)===1){
        await new Promise(resolve=>{release=resolve});
        if(changed){
          binding=next;
          return {ok:true,ghost_context_changed:true,ghost_pending:false,draft_suggestion:null};
        }
      }
      return {ok:true,ghost_pending:false,draft_suggestion:draft};
    }});
  const ghost=page.locator('.m2ReplyGhost');
  try{
    await expect.poll(()=>state.statusCalls().length).toBeGreaterThan(0);
    await expect.poll(()=>!!release||state.previewCalls().length>0).toBe(true);
    expect(state.previewCalls()).toEqual([]);
    await expect(ghost).toBeHidden();
    expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
  }finally{release?.()}
  await expect(ghost).toBeVisible();
  expect(sent).toEqual(changed?[first,next]:[first]);
  expect(state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail')).toHaveLength(changed?2:1);
  expect(state.previewCalls()).toEqual([]);
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_delivery?.via)).toEqual(['status']);
  await expect(page.locator('#replyText')).toHaveValue('');
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text does not roll a refreshed version back to a late passive preview '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let release;
  const old=nativeSuggestion(35,{latest_message_id:35,ghost_version:'b'.repeat(64)});
  const state=await setup(page,{nativeGhost:true,automatic:true,previewHandler:async()=>{
    await new Promise(resolve=>{release=resolve});
    return {body:prepared({preparation_source:'manager2_automatic',draft_suggestion:old})};
  }});
  await expect.poll(()=>state.ensureCalls().length).toBe(1);
  state.completePreparation();
  await expect.poll(()=>!!release).toBe(true);
  const version='c'.repeat(64),text=page.locator('.m2ReplyGhostText');
  await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:version,draft:'Обновлённые условия'});
  await expect(text).toHaveText('Обновлённые условия');
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON().action==='prepared_preview');
  release();
  await (await response).finished();
  await settled(page);
  await expect(text).toHaveText('Обновлённые условия',{timeout:800});
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_version)).toEqual([version]);
  await expect(page.locator('#replyText')).toHaveValue('');
  clean(state);
});

for(const width of [390,1440])for(const changed of [false,true])
test('Native Ghost Text verifies a passive result crossed by an older empty refresh '+changed+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const version='c'.repeat(64),draft=nativeSuggestion(35,{latest_message_id:35,ghost_version:version});
  let release,releaseEnsure,probes=0;
  const state=await setup(page,{nativeGhost:true,automatic:true,
    ensureHandler:async()=>{
      await new Promise(resolve=>{releaseEnsure=resolve});
      return {body:{ok:true,requested:true,queued:true,preparation_state:'pending'}};
    },
    previewHandler:async()=>({body:prepared({preparation_source:'manager2_automatic',draft_suggestion:draft})})
  });
  await expect.poll(()=>!!releaseEnsure).toBe(true);
  await page.route('**/manager/api.php',async route=>{
    const action=route.request().postDataJSON().action;
    if(action==='ghost_text_status'){
      ++probes;
      return route.fulfill({json:{ok:true,ghost_pending:false,draft_suggestion:changed?{...draft,ghost_version:'d'.repeat(64)}:draft}});
    }
    if(action==='detail'&&!release)await new Promise(resolve=>{release=resolve});
    return route.fallback();
  });
  const refreshing=page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  await expect.poll(()=>!!release).toBe(true);
  state.completePreparation();
  releaseEnsure();
  const ghost=page.locator('.m2ReplyGhost');
  await expect(ghost).toBeVisible();
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').length).toBe(1);
  release();await refreshing;
  await expect.poll(()=>probes,{timeout:1500}).toBe(1);
  await settled(page);
  await expect(ghost).toBeVisible({visible:!changed});
  await expect(page.locator('#replyText')).toHaveValue('');
  expect(state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_version)).toEqual([version]);
  expect(state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail')).toHaveLength(2);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['visible','typing','hidden','trip','chat','empty'])
test('Native Ghost Text attributes passive delivery only to the current preview '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const version='e'.repeat(64),draft=nativeSuggestion(35,{latest_message_id:35,ghost_version:version});
  let release;
  const state=await setup(page,{nativeGhost:true,readiness:true,previewHandler:async data=>{
    if(data.conversation_id!==11)return {body:{ok:true,prepared:false}};
    await new Promise(resolve=>{release=resolve});
    return {body:prepared({preparation_source:'manager2_automatic',draft_suggestion:mode==='empty'?null:draft})};
  }});
  await expect.poll(()=>!!release).toBe(true);
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhost');
  const events=()=>state.calls.filter(c=>c.action==='ghost_text_event'),reads=()=>state.calls.filter(c=>c.action==='ack_read');
  const details=()=>state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&c.conversation_id===11);
  const before=details().length;
  if(mode==='typing')await reply.fill('Пишу сам');
  if(mode==='hidden')await ghostTabHidden(page,true);
  if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
  if(mode==='chat')await page.evaluate(()=>WorkspaceV2Conversation.open(12));
  const response=['hidden','chat'].includes(mode)?null:page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON().action==='prepared_preview');
  release();
  if(response)await (await response).finished();
  await settled(page);
  expect(reads()).toEqual([]);
  expect(details()).toHaveLength(before);
  expect(state.calls.filter(c=>c.action==='ghost_text_status')).toEqual([]);
  if(mode!=='visible'){
    await expect(ghost).toBeHidden();
    expect(events()).toEqual([]);
    if(mode!=='typing'){
      expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion)).toBeNull();
      clean(state);return;
    }
    await expect(reply).toHaveValue('Пишу сам');
    // The same version is delivered again on a normal unread transcript.
    // Keep the first arrival and let only the real visible read carry it.
    enableGhostRead(state);
    await refreshGhost(page,state,35,draft);
    await expect.poll(()=>reads().length).toBe(1);
    expect(reads()[0].ghost_receipt).toEqual({message_id:35,version,via:'preview'});
    expect(events()).toEqual([]);
    await reply.fill('');
  }
  await expect(ghost).toBeInViewport();
  await expect.poll(()=>events().length).toBe(1);
  expect(events()[0]).toMatchObject({event:'shown',ghost_version:version,ghost_delivery:{via:'preview',to_visible_ms:expect.any(Number)}});
  expect(events()[0].ghost_delivery.to_visible_ms).toBeGreaterThanOrEqual(0);
  expect(state.previewCalls()).toHaveLength(1);
  await expect(reply).toHaveValue('');
  clean(state);
});

for(const width of [390,1440])for(const mode of ['replacement','typing','source','same','legacy','newer'])
test('Native Ghost Text separates prepared attempts in one second '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  const replacement=!['same','legacy'].includes(mode),manual=['typing','source'].includes(mode);
  let next=false,releasePreview,releaseStatus;
  const metadata=()=>({ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,
    preparation_source:mode==='source'&&next?'chatgpt_assistant':'manager2_automatic',
    prepared_version:['legacy','source'].includes(mode)?undefined:(next?'2':'1').repeat(64)});
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>{
    if(next&&mode==='newer')await new Promise(resolve=>{releaseStatus=resolve});
    return metadata();
  },previewHandler:async()=>{
    if(next)await new Promise(resolve=>{releasePreview=resolve});
    const draft=next?'Новые условия':'Прежние условия';
    return {body:prepared({...metadata(),draft,draft_suggestion:next&&mode==='source'?null:
      nativeSuggestion(35,{latest_message_id:35,draft,ghost_version:(next?'b':'a').repeat(64)})})};
  }});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  await expect(ghost).toHaveText('Прежние условия');
  if(manual)await reply.fill('Мой ответ');
  await openAi(page);
  await expect(page.locator('.aiDraftText')).toHaveText('Прежние условия');
  // The periodic detail read can still be in flight when status arrives.
  // refreshVisible coalesces that read, so let either path serve the new detail.
  let allowDetail;
  const detailReady=new Promise(resolve=>{allowDetail=resolve});
  await page.route('**/manager/api.php',async route=>{
    if(route.request().postDataJSON().action!=='detail')return route.fallback();
    if(mode!=='newer')return route.fulfill({status:503,json:{ok:false}});
    await detailReady;
    return route.fallback();
  });
  next=replacement;
  await page.clock.fastForward(16000);
  await expect.poll(()=>state.statusCalls().length).toBe(2);
  if(mode==='newer'){
    await expect.poll(()=>!!releaseStatus).toBe(true);
    state.suggestions.set(11,nativeSuggestion(35,{latest_message_id:35,ghost_version:'c'.repeat(64),draft:'Новый снимок'}));
    allowDetail();
    await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
    await expect(ghost).toHaveText('Новый снимок');
    const status=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON().action==='prepared_status');
    releaseStatus();
    await (await status).finished();
    await settled(page);
    await expect(ghost).toHaveText('Новый снимок');
    expect(state.previewCalls()).toHaveLength(1);
  }else if(replacement){
    try{
      await expect.poll(()=>!!releasePreview,{timeout:1800}).toBe(true);
      await expect(ghost).toHaveText('');
      await expect(page.locator('.aiDraftBody')).not.toContainText('Прежние условия');
      await expect(reply).toHaveValue(manual?'Мой ответ':'');
    }finally{releasePreview?.()}
    await expect(page.locator('.aiDraftText')).toHaveText('Новые условия');
    if(manual)await expect(reply).toHaveValue('Мой ответ');
    if(mode==='typing')await reply.fill('');
    await expect(ghost).toHaveText(mode==='source'?'':'Новые условия');
    expect(state.previewCalls()).toHaveLength(2);
  }else{
    await settled(page);
    await expect(ghost).toHaveText('Прежние условия');
    expect(state.previewCalls()).toHaveLength(1);
  }
  expect(state.calls.filter(c=>c.action==='ghost_text_status')).toEqual([]);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['other','missing','invalid','expired','expired preview'])
test('Native Ghost Text refuses an inconsistent prepared preview '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const expired=new Date(Date.now()-10000).toISOString();
  const metadata={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:mode==='expired'?expired:prepared().expires_at,
    preparation_source:'manager2_automatic',prepared_version:mode==='invalid'?'bad':'1'.repeat(64)};
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>metadata,previewHandler:async()=>({
    body:prepared({...metadata,prepared_version:mode==='other'?'2'.repeat(64):mode==='missing'?undefined:metadata.prepared_version,
      expires_at:mode==='expired preview'?expired:metadata.expires_at,
      draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'b'.repeat(64)})})
  })});
  await expect.poll(()=>state.statusCalls().length).toBe(1);
  await settled(page);
  expect(state.previewCalls()).toHaveLength(['expired','invalid'].includes(mode)?0:1);
  await expect(page.locator('.m2ReplyGhost')).toBeHidden();
  await expect(page.locator('#replyText')).toHaveValue('');
  expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const changed of [true,false])
test('Native Ghost Text checks the prepared attempt at explicit insertion '+changed+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const original=prepared({preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)});
  const state=await setup(page,{nativeGhost:true,previewHandler:async()=>({body:original})});
  state.setAI(async data=>({body:data.action==='prepared'
    ?{...original,prepared_version:(changed?'2':'1').repeat(64),draft_id:'a'.repeat(32)}
    :{ok:true,revision:original.revision,latest_message_id:35,draft_id:data.draft_id}}));
  const reply=page.locator('#replyText');
  await reply.fill('Мой ответ');
  await openAi(page);
  await expect(page.locator('.aiDraftText')).toHaveText(original.draft);
  await page.locator('#aiDraftInsert').click();
  await expect.poll(()=>state.aiCalls().length).toBeGreaterThan(0);
  await settled(page);
  await expect(reply).toHaveValue(changed?'Мой ответ':'Мой ответ\n'+original.draft,{timeout:1000});
  expect(state.aiCalls().map(c=>c.action)).toEqual(changed?['prepared']:['prepared','validate']);
  clean(state);
});

for(const width of [390,1440])test('Native Ghost Text withdraws the superseded passive attempt after explicit rejection '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const meta={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)};
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>meta,previewHandler:async()=>({body:prepared({...meta,
    draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'a'.repeat(64)})})})});
  const ghost=page.locator('.m2ReplyGhost'),reply=page.locator('#replyText');
  await expect(ghost).toBeVisible();
  await reply.fill('Мой ответ');
  state.setAI(async()=>({body:prepared({...meta,prepared_version:'2'.repeat(64),draft_id:'a'.repeat(32),draft:'Новый ответ'})}));
  await openAi(page);
  await page.locator('#aiDraftInsert').click();
  await expect.poll(()=>state.aiCalls().length).toBe(1);
  await settled(page);
  await expect(reply).toHaveValue('Мой ответ');
  await page.locator('.aiDraftClose').click();
  await reply.fill('');
  await settled(page);
  await expect(ghost).toBeHidden({timeout:800});
  expect(state.aiCalls().map(c=>c.action)).toEqual(['prepared']);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['expired','invalid','offline'])
test('Native Ghost Text distinguishes a rejected successor from an outage '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  const meta={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)};
  let next=false;
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>!next?meta:mode==='offline'?{ok:false,error:'unavailable'}:
    {...meta,prepared_version:mode==='invalid'?'bad':'2'.repeat(64),expires_at:mode==='expired'?new Date(Date.now()-10000).toISOString():meta.expires_at},
    previewHandler:async()=>({body:prepared({...meta,draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'a'.repeat(64)})})})});
  const ghost=page.locator('.m2ReplyGhost');
  await expect(ghost).toBeVisible();
  await page.route('**/manager/api.php',route=>route.request().postDataJSON().action==='detail'
    ?route.fulfill({status:503,json:{ok:false}}):route.fallback());
  next=true;
  await page.clock.fastForward(16000);
  await expect.poll(()=>state.statusCalls().length).toBe(2);
  await settled(page);
  await expect(ghost).toBeVisible({visible:mode==='offline',timeout:800});
  expect(state.previewCalls()).toHaveLength(1);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['status miss','status stale','status outage','status offline','insert miss','insert stale','insert outage','validate stale','new detail'])
test('Native Ghost Text retires only a confirmed missing passive answer '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  const meta={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)};
  const original=prepared({...meta,draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'a'.repeat(64)})});
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>meta,previewHandler:async()=>({body:original})});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  const polling=mode.startsWith('status'),offline=mode==='status offline',outage=offline||mode.endsWith('outage'),newer=mode==='new detail';
  const rejection=outage?{status:503,body:{ok:false,error:'prepared_unavailable'}}:
    mode.endsWith('stale')?{status:409,body:{ok:false,error:'context_stale'}}:{status:200,body:{ok:true,prepared:false}};
  await expect(ghost).toHaveText(original.draft);
  const typing=mode!=='status miss';
  if(typing)await reply.fill('Мой ответ');
  await openAi(page);
  await expect(page.locator('.aiDraftText')).toHaveText(original.draft);
  if(polling){
    // Keep the current detail while readiness is checked independently.
    await page.route('**/manager/api.php',route=>route.request().postDataJSON().action==='detail'
      ?route.fulfill({status:503,json:{ok:false}}):route.fallback());
    const statusRequest=request=>request.url().endsWith('/manager/ai-draft.php')&&request.postDataJSON().action==='prepared_status';
    await page.route('**/manager/ai-draft.php',route=>{
      if(!statusRequest(route.request()))return route.fallback();
      return offline?route.abort('internetdisconnected'):route.fulfill({status:rejection.status,json:rejection.body});
    });
    const done=page.waitForEvent(offline?'requestfailed':'requestfinished',statusRequest);
    await page.clock.fastForward(16000);
    await done;
  }else{
    let release;
    state.setAI(async data=>{
      if(newer)await new Promise(resolve=>{release=resolve});
      return mode==='validate stale'&&data.action==='prepared'?{body:{...original,draft_id:'a'.repeat(32)}}:rejection;
    });
    await page.locator('#aiDraftInsert').click();
    if(newer){
      await expect.poll(()=>!!release).toBe(true);
      await refreshGhost(page,state,35,{latest_message_id:35,draft:'Другой ответ',ghost_version:'b'.repeat(64)});
      release();
    }
    await expect(page.locator('#aiDraftPanel')).toHaveAttribute('aria-busy','false');
  }
  await settled(page);
  await expect(reply).toHaveValue(typing?'Мой ответ':'');
  expect(state.aiCalls().map(c=>c.action)).toEqual(polling?[]:mode==='validate stale'?['prepared','validate']:['prepared']);
  if(!typing)await expect(ghost).toHaveText('');
  if(outage)await expect(page.locator('#aiDraftOpen')).toHaveAttribute('data-ai-state','prepared');
  await expect(page.locator('.aiDraftText')).toHaveCount(outage?1:0);
  await page.locator('.aiDraftClose').click();
  if(typing)await reply.fill('');
  await settled(page);
  await expect(ghost).toHaveText(outage?original.draft:newer?'Другой ответ':'',{timeout:600});
  expect(state.previewCalls()).toHaveLength(1);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['status 403','status 404','status gateway','prepared 403','validate 404','disabled','expired','reactivated','no_contact','transfer'])
test('Native Ghost Text limits a passive answer to the permitted conversation '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  const meta={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),prepared_at:visualPreparedAt,
    expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)};
  const original=prepared({...meta,draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'a'.repeat(64)})});
  const state=await setup(page,{nativeGhost:true,preparationControls:true,preparedStatus:async()=>meta,previewHandler:async()=>({body:original})});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  const gateway=mode==='status gateway';
  const status=mode.endsWith('403')?403:404;
  const inserting=mode.startsWith('prepared')||mode.startsWith('validate');
  const denial={status,body:{ok:false,error:status===403?(inserting?'reply_not_allowed':'forbidden'):'not_found'}};
  await expect(ghost).toHaveText(original.draft);
  if(inserting)await reply.fill('Мой ответ');
  await openAi(page);
  await expect(page.locator('.aiDraftText')).toHaveText(original.draft);
  if(inserting){
    state.setAI(async data=>mode.startsWith('validate')&&data.action==='prepared'
      ?{body:{...original,draft_id:'a'.repeat(32)}}:denial);
    await page.locator('#aiDraftInsert').click();
    await expect(page.locator('#aiDraftPanel')).toBeHidden();
    await expect(reply).toHaveValue('Мой ответ');
    await reply.fill('');
  }else if(['disabled','expired','reactivated'].includes(mode)){
    if(mode==='reactivated')await page.route('**/manager/ai-draft.php',route=>route.request().postDataJSON().action==='prepared_status'
      ?route.fulfill({status:503,json:{ok:false}}):route.fallback());
    state.personal.version++;
    const until_utc=mode==='expired'?new Date(Date.now()-60000).toISOString().slice(0,19).replace('T',' '):null;
    state.personal.state.ai_preparation={next_rule_version:2,all:{enabled:mode!=='disabled',until_utc,version:1},conversations:{}};
    await page.evaluate(()=>WorkspaceV2PersonalWorkspace.snapshot());
    expect(await page.evaluate(()=>WorkspaceV2PersonalWorkspace.preparationPermission().mode)).toBe(mode==='reactivated'?'enabled':mode);
  }else if(mode==='transfer'){
    await page.route('**/manager/api.php',route=>route.request().postDataJSON().action==='detail'
      ?route.fulfill({json:{ok:true,conversation:{id:11,status:'manager',manager_id:9,channel:'telegram'},
        messages:state.messages.get(11),supervisor_read:true,ghost_pending:false}}):route.fallback());
    await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  }else{
    await page.route('**/manager/api.php',route=>route.request().postDataJSON().action==='detail'
      ?route.fulfill({status:503,json:{ok:false}}):route.fallback());
    const next={...meta,prepared_version:'2'.repeat(64),should_draft:false};
    state.setPreview(async()=>({body:prepared({...next,draft:null,next_action:'no_contact'})}));
    const response=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON().action==='prepared_status');
    await page.route('**/manager/ai-draft.php',route=>route.request().postDataJSON().action==='prepared_status'
      ?route.fulfill(mode==='no_contact'?{json:next}:gateway?{status,body:'Missing route'}:{status,json:denial.body}):route.fallback());
    await page.clock.fastForward(16000);
    await (await response).finished();
    if(gateway)await expect(page.locator('#aiDraftPanel')).toBeVisible();
    else if(mode==='no_contact')await expect(page.locator('#aiDraftStatus')).toContainText('Сейчас отвечать не нужно');
    else await expect(page.locator('#aiDraftPanel')).toBeHidden();
  }
  await settled(page);
  await expect(ghost).toHaveText(gateway?original.draft:'');
  await expect(page.locator('.aiDraftText')).toHaveCount(gateway?1:0);
  expect(state.aiCalls().map(call=>call.action)).toEqual(!inserting?[]:mode.startsWith('validate')?['prepared','validate']:['prepared']);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['inspect','csrf','switch'])
test('Native Ghost Text keeps passive access checks scoped to their request '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  const state=await setup(page,{nativeGhost:true,readiness:true,previewHandler:async data=>{
    const draft=data.conversation_id===11?'Первый ответ':'Другой диалог';
    return {body:prepared({preparation_source:'manager2_automatic',draft,draft_suggestion:nativeSuggestion(35,{
      draft,latest_message_id:35,ghost_version:(data.conversation_id===11?'a':'b').repeat(64)})})};
  }});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  await expect(ghost).toHaveText('Первый ответ');
  await openAi(page);
  if(mode==='inspect'){
    await page.locator('.aiDraftClose').click();
    await expect(ghost).toHaveText('Первый ответ');
    await expect(reply).toHaveValue('');
  }else{
    await reply.fill('Личный текст');
    let release;
    state.setAI(async()=>{
      if(mode==='switch')await new Promise(resolve=>{release=resolve});
      return {status:403,body:{ok:false,error:mode==='switch'?'forbidden':'csrf'}};
    });
    if(mode==='switch')await page.evaluate(()=>{AbortController.prototype.abort=function(){}});
    await page.locator('#aiDraftInsert').click();
    if(mode==='switch'){
      await expect.poll(()=>!!release).toBe(true);
      await page.evaluate(()=>WorkspaceV2Conversation.open(12));
      await expect(ghost).toHaveText('Другой диалог');
      const late=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.status()===403);
      release();await (await late).finished();await settled(page);
      await expect(ghost).toHaveText('Другой диалог');
      await expect(reply).toHaveValue('');
    }else{
      await expect(page.locator('#managerAuthRecovery')).toBeVisible();
      await expect(reply).toHaveValue('Личный текст');
    }
  }
  expect(state.aiCalls().map(c=>c.action)).toEqual(mode==='inspect'?[]:['prepared']);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['return','online','disabled','forbidden','manual','still unavailable','manual denial','other account'])
test('Native Ghost Text waits for fresh preferences after session recovery '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let reads=0;
  const state=await setup(page,{nativeGhost:true,preparationControls:true,readiness:true,previewHandler:async()=>{
    const draft=reads?'Свежий ответ':'До проверки сеанса';
    return {body:prepared({preparation_source:'manager2_automatic',draft,draft_suggestion:nativeSuggestion(35,{
      draft,latest_message_id:35,ghost_version:(reads?'b':'a').repeat(64)})})};
  }});
  const reply=page.locator('#replyText'),ghost=page.locator('.m2ReplyGhostText');
  await expect(ghost).toHaveText('До проверки сеанса');
  if(mode==='manual')await reply.fill('Своя формулировка');
  await page.route('**/manager/personal-workspace-api.php',async route=>{
    if(route.request().postDataJSON().action!=='snapshot')return route.fallback();
    if(++reads===1||mode==='still unavailable')return mode==='forbidden'?route.fulfill({status:403,json:{ok:false,error:'forbidden'}}):
      mode==='online'?route.abort('internetdisconnected'):route.fulfill({status:503,json:{ok:false,error:'storage_unavailable'}});
    if(mode==='disabled'||mode==='manual denial')state.personal.state.ai_preparation={next_rule_version:2,all:{enabled:false,until_utc:null,version:1},conversations:{}};
    return route.fallback();
  });
  if(mode==='other account')await page.route('**/manager/api.php',route=>route.request().postDataJSON().action==='login'
    ?route.fulfill({json:{ok:true,manager:{id:8,role:'manager',is_working:true},csrf:'fixture-csrf',projects:[]}}):route.fallback());
  await page.evaluate(()=>WorkspaceV2.showAuthRecovery());
  await page.locator('#managerAuthLogin').fill('synthetic-account');
  await page.locator('#managerAuthPassword').fill('synthetic-password');
  await page.locator('#managerAuthSubmit').click();
  await expect(page.locator('#managerAuthRecovery')).toBeHidden();
  if(mode!=='other account')await expect(reply).toBeEnabled();
  await expect.poll(()=>reads).toBe(1);
  await settled(page);
  expect(await page.evaluate(()=>WorkspaceV2PersonalWorkspace.supportsAiReadiness())).toBe(false);
  await expect(ghost).toHaveText('');
  expect(state.statusCalls()).toHaveLength(1);
  expect(state.previewCalls()).toHaveLength(1);
  if(mode==='online'){
    await page.evaluate(()=>window.dispatchEvent(new Event('online')));
  }else{
    await ghostTabHidden(page,true);
    await page.evaluate(()=>window.dispatchEvent(new Event('online')));
    await settled(page);
    expect(reads).toBe(1);
    if(mode==='still unavailable'||mode==='manual denial'){
      // Both events wait for the same transcript. A deliberate reload of
      // preferences can consume the retry first, including a new prohibition.
      let release;
      const holdDetail=async route=>{
        if(route.request().postDataJSON().action==='detail')await new Promise(resolve=>{release=resolve});
        return route.fallback();
      };
      await page.route('**/manager/api.php',holdDetail);
      await ghostTabHidden(page,false);
      await expect.poll(()=>!!release).toBe(true);
      try{
        await page.evaluate(()=>window.dispatchEvent(new Event('online')));
        await settled(page);
        expect(reads).toBe(1);
        if(mode==='manual denial')expect(await page.evaluate(()=>WorkspaceV2PersonalWorkspace.snapshot())).toBe(true);
      }finally{release()}
      await page.evaluate(()=>WorkspaceV2Conversation.waitForVisibleRefresh());
      await page.unroute('**/manager/api.php',holdDetail);
    }else await ghostTabHidden(page,false);
  }
  await settled(page);
  if(mode==='forbidden'||mode==='other account'){
    expect(reads).toBe(1);
  }else{
    await expect.poll(()=>reads,{timeout:1000}).toBe(2);
    if(mode==='still unavailable'){
      await page.evaluate(()=>window.dispatchEvent(new Event('online')));
      await settled(page);
      expect(reads).toBe(2);
    }else await expect.poll(()=>page.evaluate(()=>WorkspaceV2PersonalWorkspace.supportsAiReadiness())).toBe(true);
  }
  if(mode==='manual'){await expect(reply).toHaveValue('Своя формулировка');await reply.fill('')}
  if(mode==='manual denial')expect(await page.evaluate(()=>WorkspaceV2PersonalWorkspace.preparationPermission().allowed)).toBe(false);
  const allowed=['manual','online','return'].includes(mode);
  await expect(ghost).toHaveText(allowed?'Свежий ответ':'',{timeout:1800});
  expect(state.statusCalls()).toHaveLength(allowed?2:1);
  expect(state.previewCalls()).toHaveLength(allowed?2:1);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['status','preview','typing','miss','twice','trip','bound'])
test('Native Ghost Text rechecks a late passive read after an empty detail '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  let reads=0,releaseDetail,releaseRead,releaseSecond;
  const meta=n=>({ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:String(n).repeat(64)});
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>{
    const n=++reads;
    if(n===1)return {ok:true,prepared:false,automatic_preparation:false};
    if(n===2&&mode==='status')await new Promise(resolve=>{releaseRead=resolve});
    if(n===3&&mode==='miss')return {ok:true,prepared:false,automatic_preparation:true};
    return meta(n);
  },previewHandler:async()=>{
    const n=reads,draft=n===2?'Первый вариант':'Проверенный вариант';
    if(n===2&&mode!=='status')await new Promise(resolve=>{releaseRead=resolve});
    if(n===3&&mode==='twice')await new Promise(resolve=>{releaseSecond=resolve});
    return {body:prepared({...meta(n),draft,draft_suggestion:nativeSuggestion(35,{latest_message_id:35,draft,ghost_version:String(n).repeat(64)})})};
  }});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  await expect.poll(()=>reads).toBe(1);
  await settled(page);
  const holdDetail=async route=>{
    if(route.request().postDataJSON().action==='detail'&&!releaseDetail){
      await new Promise(resolve=>{releaseDetail=resolve});
      if(mode==='bound')return route.fulfill({json:{ok:true,conversation:{id:11,status:'manager',manager_id:7,channel:'telegram'},
        messages:state.messages.get(11),supervisor_read:false,owner_read:false,ghost_pending:true,ghost_binding:'b'.repeat(64),draft_suggestion:null}});
    }
    return route.fallback();
  };
  await page.route('**/manager/api.php',holdDetail);
  // Returning to the tab starts both the transcript and readiness reads.
  await ghostTabHidden(page,true);
  await ghostTabHidden(page,false);
  await expect.poll(()=>!!releaseDetail&&!!releaseRead).toBe(true);
  const typing=mode==='typing'||mode==='bound';
  if(typing)await reply.fill('Мой черновик');
  if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
  releaseDetail();
  await page.evaluate(()=>WorkspaceV2Conversation.waitForVisibleRefresh());
  await page.unroute('**/manager/api.php',holdDetail);
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php'));
  releaseRead();await (await response).finished();
  const recheck=!['trip','bound'].includes(mode);
  if(recheck)await expect.poll(()=>reads,{timeout:1400}).toBe(3);
  if(mode==='twice'){
    await expect.poll(()=>!!releaseSecond).toBe(true);
    await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
    releaseSecond();
  }
  await settled(page);
  if(typing){
    await expect(reply).toHaveValue('Мой черновик');
    expect(state.calls.filter(c=>c.action==='ghost_text_event')).toEqual([]);
    if(mode==='typing')await reply.fill('');
  }
  const shown=['status','preview','typing'].includes(mode);
  await expect(ghost).toHaveText(shown?'Проверенный вариант':'');
  if(shown)await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  expect(reads).toBe(recheck?3:2);
  expect(state.previewCalls()).toHaveLength((mode==='status'?0:1)+(recheck&&mode!=='miss'?1:0));
  await expect.poll(()=>state.calls.filter(c=>c.action==='ghost_text_event').map(c=>c.ghost_version)).toEqual(shown?['3'.repeat(64)]:[]);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['late','empty','typing','trip','newer','miss','offline','replacement','once'])
test('Native Ghost Text verifies a cached attempt on a fresh empty detail '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  // Keep the browser's real paint callbacks for the impression check.
  if(mode!=='once')await page.clock.install();
  let reads=0,previews=0,releaseInitial,releaseStatus,releasePreview;
  const meta={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)};
  const answer=prepared({...meta,draft_suggestion:nativeSuggestion(35,{latest_message_id:35,ghost_version:'a'.repeat(64)})});
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>{
    if(++reads===2)await new Promise(resolve=>{releaseStatus=resolve});
    return meta;
  },previewHandler:async()=>{
    if(++previews===1)await new Promise(resolve=>{releaseInitial=resolve});
    else if(previews===2){
      await new Promise(resolve=>{releasePreview=resolve});
      if(mode==='replacement')return {body:{...answer,prepared_version:'2'.repeat(64),
        draft_suggestion:{...answer.draft_suggestion,ghost_version:'b'.repeat(64)}}};
      if(mode==='miss')return {body:{ok:true,prepared:false}};
      if(mode==='offline')return {status:503,body:{ok:false,error:'prepared_unavailable'}};
    }
    return {body:answer};
  }});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  await expect.poll(()=>!!releaseInitial).toBe(true);
  await settled(page);
  releaseInitial();
  await expect(ghost).toHaveText(answer.draft);
  await expect(page.locator('.m2ReplyGhost')).toBeInViewport();
  const impressions=()=>state.calls.filter(c=>c.action==='ghost_text_event'&&c.event==='shown').map(c=>c.ghost_version);
  if(mode==='once')await expect.poll(impressions).toEqual(['a'.repeat(64)]);
  if(mode==='replacement'){await openAi(page);await expect(page.locator('.aiDraftText')).toHaveText(answer.draft)}
  await settled(page);
  if(mode==='empty')await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
  if(mode!=='once')await page.clock.fastForward(16000);
  await expect.poll(()=>!!releaseStatus,{timeout:mode==='once'?20000:3000}).toBe(true);
  await expect(ghost).toHaveText('');
  await page.evaluate(()=>WorkspaceV2Conversation.waitForVisibleRefresh());
  releaseStatus();
  await expect.poll(()=>!!releasePreview,{timeout:1600}).toBe(true);
  await expect(ghost).toHaveText('');
  if(mode==='typing')await reply.fill('Свой ответ');
  if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
  if(mode==='newer')await refreshGhost(page,state,35,{latest_message_id:35,ghost_version:'b'.repeat(64),draft:'Новый ответ'});
  const response=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php'));
  releasePreview();await (await response).finished();await settled(page);
  await expect(reply).toHaveValue(mode==='typing'?'Свой ответ':'');
  if(mode==='typing'){await expect(ghost).toHaveText('');await reply.fill('')}
  await expect(ghost).toHaveText(mode==='newer'?'Новый ответ':['trip','miss','offline','replacement'].includes(mode)?'':answer.draft);
  if(mode==='replacement'){
    await expect(page.locator('.aiDraftText')).toHaveCount(0);
    await expect(page.locator('#aiDraftStatus')).toContainText('Готовый ответ изменился');
    await expect(page.locator('#aiDraftInsert')).toBeHidden();
  }
  if(mode==='once')expect(impressions()).toEqual(['a'.repeat(64)]);
  expect(reads).toBe(2);
  expect(previews).toBe(2);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['unchanged','replaced','typing','trip','panel'])
test('Native Ghost Text limits Escape to the dismissed passive version '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  let reads=0,previews=0,releaseInitial,releaseDetail,releaseStatus;
  // Same question, wording, revision and SQL second. Only the attempt changes.
  const first={ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at,preparation_source:'manager2_automatic',prepared_version:'1'.repeat(64)};
  const next={...first,prepared_version:'2'.repeat(64)};
  const replaced=()=>mode!=='panel'&&reads>=(mode==='unchanged'?3:2);
  const state=await setup(page,{nativeGhost:true,preparedStatus:async()=>{
    if(++reads===2)await new Promise(resolve=>{releaseStatus=resolve});
    return replaced()?next:first;
  },previewHandler:async()=>{
    if(++previews===1)await new Promise(resolve=>{releaseInitial=resolve});
    else if(mode==='panel')return {body:{ok:true,prepared:false}};
    const current=replaced()?next:first;
    return {body:prepared({...current,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,ghost_version:(current===next?'b':'a').repeat(64)})})};
  }});
  const ghost=page.locator('.m2ReplyGhostText'),reply=page.locator('#replyText');
  await expect.poll(()=>!!releaseInitial).toBe(true);
  await settled(page);
  releaseInitial();
  await expect(ghost).toHaveText(proposal().draft);
  await reply.focus();await reply.press('Escape');await expect(ghost).toHaveText('');
  if(mode==='panel'){await openAi(page);await expect(page.locator('.aiDraftText')).toHaveText(proposal().draft)}
  // Start status on A, then let the empty transcript arrive before status.
  await page.route('**/manager/api.php',async route=>{
    if(route.request().postDataJSON().action==='detail'){
      if(releaseDetail)return route.fulfill({status:503,json:{ok:false}});
      await new Promise(resolve=>{releaseDetail=resolve});
    }
    return route.fallback();
  });
  await page.clock.fastForward(16000);
  await expect.poll(()=>!!releaseStatus&&!!releaseDetail).toBe(true);
  if(mode==='typing')await reply.fill('Своя правка');
  if(mode==='trip')await page.evaluate(()=>WorkspaceV2ReplyEditor.invalidateTripGhost());
  releaseDetail();
  await page.evaluate(()=>WorkspaceV2Conversation.waitForVisibleRefresh());
  const status=page.waitForResponse(r=>r.url().endsWith('/manager/ai-draft.php')&&r.request().postDataJSON().action==='prepared_status');
  releaseStatus();await (await status).finished();await settled(page);
  expect(reads).toBe(2);
  if(mode==='unchanged'){
    expect(previews).toBe(1);
    await expect(ghost).toHaveText('');
    await page.clock.fastForward(16000);
  }
  if(mode==='panel'){
    await expect(page.locator('#aiDraftStatus')).toContainText('Готовый ответ больше недоступен');
    await expect(page.locator('.aiDraftText')).toHaveCount(0);
  }
  if(mode==='typing'){
    await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion?.ghost_version)).toBe('b'.repeat(64));
    await expect(ghost).toHaveText('');
    await expect(reply).toHaveValue('Своя правка');
    await reply.fill('');
  }
  const show=!['trip','panel'].includes(mode);
  await expect(ghost).toHaveText(show?proposal().draft:'');
  if(show)expect(await page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion.ghost_version)).toBe('b'.repeat(64));
  await expect(reply).toHaveValue('');
  expect(reads).toBe(mode==='unchanged'?3:2);
  expect(previews).toBe(mode==='trip'?1:2);
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1024])for(const mode of ['photo','replacement','editor'])
test('Native Ghost Text records only a version visible after a modal '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:800});
  const state=await setup(page,{nativeGhost:true});
  const impressions=()=>state.calls.filter(c=>c.action==='ghost_text_event'&&c.event==='shown').map(c=>c.ghost_version);
  const ghost=page.locator('.m2ReplyGhostText');
  if(mode==='editor'){
    await page.locator('#m2ReplyExpand').click();
    await expect(page.locator('#m2ReplyEditor')).toBeVisible();
  }else{
    await page.route('**/fixture.svg',route=>route.fulfill({contentType:'image/svg+xml',
      body:'<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48"><rect width="48" height="48" fill="blue"/></svg>'}));
    state.messages.get(11).at(-1).attachments=[{type:'image',name:'fixture.svg',url:'/fixture.svg'}];
    await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());
    await page.locator('#messages .photoPreview').click();
    await expect(page.locator('.photoViewerStage img')).toBeVisible();
  }
  const show=version=>refreshGhost(page,state,35,{latest_message_id:35,ghost_version:version.repeat(64)});
  await show('a');await expect(ghost).toHaveText(proposal().draft);await settled(page);
  if(mode!=='editor'){
    expect(await ghost.evaluate(el=>{
      const r=el.getBoundingClientRect(),panel=document.querySelector('.photoViewer'),b=panel.getBoundingClientRect();
      return b.left<=r.left&&b.right>=r.right&&b.top<=r.top&&b.bottom>=r.bottom&&panel.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));
    })).toBe(true);
    expect(impressions()).toEqual([]);
    if(mode==='replacement'){await show('b');await settled(page);expect(impressions()).toEqual([])}
    await page.getByRole('button',{name:'Закрыть фото'}).click();
  }
  await expect.poll(impressions).toEqual([(mode==='replacement'?'b':'a').repeat(64)]);
  await expect(page.locator('#replyText')).toHaveValue('');
  expect(state.aiCalls()).toEqual([]);
  clean(state);
});

for(const width of [390,1440])for(const mode of ['new','same','missing','typing'])
test('Native Ghost Text checks an external trip change during passive preview '+mode+' '+width,async({page})=>{
  await page.setViewportSize({width,height:900});
  await page.clock.install();
  const changed=mode!=='same';
  let reads=0,previews=0,next=false,releaseStatus,releaseProfile,releaseOld,releaseNew;
  const meta=b=>({ok:true,prepared:true,latest_message_id:35,should_draft:true,revision:'1'.repeat(64),
    preparation_source:'manager2_automatic',prepared_version:(b?'2':'1').repeat(64),
    prepared_at:visualPreparedAt,expires_at:prepared().expires_at});
  const text=b=>b?'Ответ для новой поездки':'Ответ для прежней поездки';
  const state=await setup(page,{profilePanel:true,nativeGhost:true,preparedStatus:async()=>{
    const b=next;
    if(++reads===2)await new Promise(resolve=>{releaseStatus=resolve});
    if(b&&mode==='missing')return {ok:true,prepared:false,automatic_preparation:true};
    return meta(b);
  },previewHandler:async()=>{
    const b=next,draft=text(b);
    if(++previews===2)await new Promise(resolve=>{releaseOld=resolve});
    if(b)await new Promise(resolve=>{releaseNew=resolve});
    return {body:prepared({...meta(b),draft,draft_suggestion:nativeSuggestion(35,{
      latest_message_id:35,draft,ghost_version:(b?'b':'a').repeat(64)})})};
  }});
  const title=page.locator('#m2CurrentTrip strong'),ghost=page.locator('.m2ReplyGhostText');
  const panel=page.locator('#aiDraftPanel'),reply=page.locator('#replyText');
  await expect(ghost).toHaveText(text(false));
  await expect(title).toHaveText('Семейная поездка в Турцию');
  // Prime a real trip identifier. No local save or iframe message follows.
  let primed=false;
  state.setProfileHandler(async data=>{
    if(data.action!=='get')return;
    if(primed&&!releaseProfile)await new Promise(resolve=>{releaseProfile=resolve});
    return {body:{ok:true,viewer_id:7,conversation_id:11,can_edit:true,context_sha256:'a'.repeat(64),
      profile:{version:next?2:1,trip_id:(next?'b':'a').repeat(32),status:'fresh',
        label:next?'Новая поездка':'Прежняя поездка',boundary_message_id:1,fields:{dates:{value:'Апрель'}}}}};
  });
  await page.evaluate(()=>WorkspaceV2RequestProfile.refresh());
  await expect(title).toHaveText('Прежняя поездка');
  primed=true;
  await openAi(page);
  await expect(panel.locator('.aiDraftText')).toHaveText(text(false));
  await settled(page);
  await page.clock.fastForward(16000);
  await expect.poll(()=>!!releaseStatus&&!!releaseProfile).toBe(true);
  await expect(ghost).toHaveText('');
  const oldRequest=page.waitForRequest(r=>r.url().endsWith('/manager/ai-draft.php')&&r.postDataJSON().action==='prepared_preview');
  releaseStatus();
  const old=await oldRequest;
  await expect.poll(()=>!!releaseOld).toBe(true);
  let done=false;
  const finish=r=>{if(r===old)done=true};
  page.on('requestfinished',finish);page.on('requestfailed',finish);
  if(mode==='typing')await reply.fill('Сохранить правку');
  next=changed;
  releaseProfile();
  await expect(title).toHaveText(changed?'Новая поездка':'Прежняя поездка');
  releaseOld();
  await expect.poll(()=>done).toBe(true);
  await settled(page);
  if(changed){
    await expect(panel).not.toContainText(text(false));
    await expect(ghost).toHaveText('');
    if(mode==='missing'){
      await expect.poll(()=>reads).toBe(3);
      await settled(page);
      expect(previews).toBe(2);
      expect(state.aiCalls()).toEqual([]);
      clean(state);return;
    }
    await expect.poll(()=>!!releaseNew).toBe(true);
    releaseNew();
    if(mode==='typing'){
      await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.draft_suggestion?.ghost_version)).toBe('b'.repeat(64));
      await expect(ghost).toHaveText('');
      await expect(reply).toHaveValue('Сохранить правку');
      await reply.fill('');
    }
    await expect(ghost).toHaveText(text(true));
    if(!await panel.isVisible())await openAi(page);
  }
  await expect(panel.locator('.aiDraftText')).toHaveText(text(changed));
  await expect(ghost).toHaveText(text(changed));
  await expect(reply).toHaveValue('');
  expect(reads).toBe(changed?3:2);
  expect(previews).toBe(changed?3:2);
  expect(state.aiCalls()).toEqual([]);
  expect(state.calls.filter(c=>c.action==='save')).toEqual([]);
  clean(state);
});
