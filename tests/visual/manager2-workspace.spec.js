const {settledMediaSelectionText}=require('./fixtures/media-selection');
const {withTransitionDiagnostics}=require('./fixtures/transition-diagnostics');
const {test,expect}=require('@playwright/test');
const {execFileSync}=require('node:child_process');
const fs=require('node:fs');
const {lifecycle}=require('../fixtures/manager_push_browser_fixture');
const path=require('node:path');
const root=path.resolve(__dirname,'../..'),origin='http://127.0.0.1:4173';
// Render the actual PHP shell; no copied HTML or production traffic.
const shell=execFileSync('php',['manager2/index.php'],{cwd:root,encoding:'utf8'});
const stages=[['new','Новый лид'],['working','В работе'],['selection','Подбираем'],['proposal','Предложение отправлено'],['sold','Продано']].map(([stage_key,display_name],i)=>({id:i+1,stage_key,display_name,sort_order:i,is_terminal:stage_key==='sold'?1:0,is_won:stage_key==='sold'?1:0}));
async function setup(page,{anonymous=false,otherOwner=false,role='manager',serviceEvents=false,taskResult='success',holdCreate=false,holdMetadata='',waitForInbox=true,savedFilters=null,replyAudio=false,tourChoices=null,selectionEditorEntry=null,selectionAssetPackage=null,leadSource={},initialFixture=null}={}){
  const pushProtocol=lifecycle(7);
  // Model the existing server admission field, retaining the real shell/assets.
  // This fixture does not claim an installed or authenticated production editor.
  let workspaceShell=selectionEditorEntry===null?shell:shell.replace(/(<meta name="selection-editor-entry" content=")[^"]*(")/,(_match,before,after)=>before+selectionEditorEntry.replace(/&/g,'&amp;').replace(/"/g,'&quot;')+after);
  if(selectionAssetPackage){
    expect(selectionAssetPackage).toMatch(/^[a-f0-9]{64}$/);
    for(const [kind,asset] of Object.entries({script:'editor.js',host:'manager2-host.js',style:'editor.css'}))workspaceShell=workspaceShell.replace(new RegExp('(<meta name="m2-selection-'+kind+'" content=")[^"]*(")'),(_match,before,after)=>before+'/manager/tour-selection-editor.php?asset='+asset+'&amp;package='+selectionAssetPackage+after);
  }
  const calls=[],unexpected=[],errors=[],sends=[],pendingCreates=[],pendingMetadata=[];
  let authenticated=!anonymous,subscribed=false,currentTourChoices=tourChoices;
  let lifecycleHandler=null,stateHandler=null,readHandler=null,logoutHandler=null,bookingHandler=null,sendHandler=null;const conversationOverrides=new Map(),inboxOverrides=new Map(),pipelineOverrides=new Map(),leadOverrides=new Map(),messageOverrides=new Map();
  const manager={id:7,role,display_name:'Мария',is_working:true};
  const tasks=[{id:21,title:'Проверить отели у моря в бюджете',status:'open',due_state:'today',due_at_utc:'2026-10-14 07:00:00',is_pinned:true,assigned_manager_name:'Мария'},{id:22,title:'Отправить подборку клиенту',status:'open',due_state:'overdue',due_at_utc:'2026-10-13 09:00:00',assigned_manager_name:'Мария'},{id:23,title:'Уточнить состав туристов',status:'done',due_state:'done',assigned_manager_name:'Мария'}];
  const conversation=id=>({id,request_kind:'travel',manager_id:otherOwner?8:7,manager_name:otherOwner?'Людмила':'Мария',status:'manager',channel:'telegram',source_id:1,source_name:'AnyTour',display_name:id===11?'Анна Морозова':'Алексей Иванов',...conversationOverrides.get(id)});
  const messages=Array.from({length:35},(_,i)=>({id:i+1,sender_type:i%3===0?'manager':'customer',manager_id:i%3===0?7:null,text:i===34?'Посмотрите, пожалуйста, варианты у моря. Бюджет до 250 тысяч за всех.':'Сообщение '+(i+1)+'. Подбираем семейный отдых в Турции, обсуждаем отели и даты.',created_at:'2026-10-13 12:00:00'}));
  if(replyAudio)messages[0].attachments=[{type:'audio',name:'Тестовое аудио',url:replyEditorAudio()}];
  if(serviceEvents)messages.push({id:36,direction:'inbound',sender_type:'customer',text:'manager_after_tours',service_action:{type:'callback',label:'Клиент запросил менеджера после подбора туров',raw_payload:'manager_after_tours'},created_at:'2026-10-13 12:01:00'},{id:37,direction:'inbound',sender_type:'customer',text:'manager_after_tours',created_at:'2026-10-13 12:02:00'});
  const lead=id=>({ok:true,request_kind:'travel',can_edit_pipeline:!otherOwner,pipeline:{stage:stages[1],stage_history:[],tags:[],outcome:{outcome:'open'},...pipelineOverrides.get(id)},tasks:tasks.map(t=>({...t})),trip:{city:'Москва',country:'Турция',date:'24 октября',nights:'7–9',adults:2,children:1,child_ages:'8',meal:'all_inclusive',stars:'4,5',budget:{max:250000,currency:'RUB',basis:'total'}},contact:{phone:'+7 999 123-45-67'},source:{project_label:'AnyTour',origin_label:'TG · реклама',channel:'telegram',...leadSource},handoff:{technical_status:'manager',manager_name:conversation(id).manager_name},...leadOverrides.get(id)});
  const rows=()=>[11,12].map((id,i)=>({...conversation(id),can_edit_pipeline:!otherOwner,project_label:'AnyTour',origin_label:'TG · реклама',trip_summary:'Москва → Турция · 2 взрослых и ребёнок · 7–9 ночей',lead_stage:stages[1],lead_outcome:'open',unread_count:i?0:2,last_text:'Ждём варианты у моря',last_sender_type:'customer',last_message_at:'2026-10-13 12:00:00',next_task_id:21,next_task_title:tasks.find(t=>t.status==='open')?.title||'',next_task_due_state:'today',operational_task_due_state:'overdue',next_task_due_at_utc:'2026-10-14 07:00:00',next_task_pinned:1,contact_phone:'+7 999 123-45-67',...inboxOverrides.get(id)}));
  await page.addInitScript(savedFilters=>{
    if(!sessionStorage.getItem('manager2-fixture-initialized')){sessionStorage.clear();sessionStorage.setItem('manager2-fixture-initialized','1')}
    if(savedFilters)sessionStorage.setItem('anytour.manager.workspace.filters.v1',JSON.stringify(savedFilters));
    window.fixtureWorkers=[];
    let subscription=null;
    const reg={scope:location.origin+'/manager/',active:{state:'activated',postMessage(){}},pushManager:{getSubscription:async()=>subscription,subscribe:async options=>{subscription={options,endpoint:'https://example.invalid/synthetic-push',toJSON:()=>({endpoint:'https://example.invalid/synthetic-push',keys:{p256dh:'synthetic',auth:'synthetic'}})};return subscription}},showNotification:async()=>{}};
    Object.defineProperty(navigator,'serviceWorker',{configurable:true,value:{getRegistration:async url=>{if(new URL(url,document.baseURI).href!==reg.scope)throw new Error('Noncanonical registration read');return reg},register:async(url,options)=>{fixtureWorkers.push({url:new URL(url,document.baseURI).pathname,scope:new URL(options.scope,document.baseURI).pathname});return reg},ready:Promise.resolve(reg),addEventListener(){}}});
    function FakeNotification(){}FakeNotification.permission='default';FakeNotification.requestPermission=async()=>{FakeNotification.permission='granted';return 'granted'};
    Object.defineProperty(window,'Notification',{configurable:true,value:FakeNotification});Object.defineProperty(window,'PushManager',{configurable:true,value:function(){}});
  },savedFilters);
  page.on('pageerror',e=>errors.push(e.message));
  await page.route('**/*',async route=>{
    const req=route.request(),url=new URL(req.url());
    if(url.origin!==origin){unexpected.push(req.url());return route.abort()}
    if(req.method()==='GET'&&['/manager2/','/manager2/index.php'].includes(url.pathname))return route.fulfill({contentType:'text/html',body:workspaceShell});
  // Optional portraits are absent for these synthetic clients; the dedicated avatar suite covers images/ACL.
  if(req.method()==='GET'&&url.pathname==='/manager/customer-avatar.php'){expect([...url.searchParams.keys()]).toEqual(['conversation_id','account','channel']);expect(url.searchParams.get('account')).toBe(String(manager.id));expect(url.searchParams.get('channel')).toBe(conversation(Number(url.searchParams.get('conversation_id'))).channel);expect(['11','12']).toContain(url.searchParams.get('conversation_id'));return route.fulfill({status:404,body:''})}
    if(url.pathname.startsWith('/manager/assets/')||url.pathname.startsWith('/manager2/assets/')){const asset=path.resolve(root,'.'+url.pathname);if(!asset.startsWith(root+path.sep))return route.abort();return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':'text/javascript',body:fs.readFileSync(asset)})}
    if(req.method()==='GET'&&selectionAssetPackage&&url.pathname==='/manager/tour-selection-editor.php'){
      expect([...url.searchParams.keys()].sort()).toEqual(['asset','package']);expect(url.searchParams.get('package')).toBe(selectionAssetPackage);
      const file={'editor.js':'workspace-v2-tour-selection.js','manager2-host.js':'workspace-v2-tour-selection-host.js','editor.css':'workspace-v2-tour-selection.css'}[url.searchParams.get('asset')];
      expect(file).toBeTruthy();return route.fulfill({contentType:file.endsWith('.css')?'text/css':'text/javascript',body:fs.readFileSync(path.join(root,'manager/assets',file))});
    }
    if(!url.pathname.endsWith('.php'))return route.continue();
    if(!url.pathname.startsWith('/manager/')){unexpected.push(req.method()+' '+url.pathname);return route.abort()}
    const data=req.method()==='POST'?req.postDataJSON()||{}:{};
    calls.push({path:url.pathname,...data});
    const reply=(body,status=200)=>route.fulfill({status,contentType:'application/json',body:JSON.stringify(body)});
    if(readHandler&&data.action==='detail'&&['/manager/api.php','/manager/pipeline-api.php'].includes(url.pathname)){
      const result=await readHandler(url.pathname,data);if(result)return reply(result.body,result.status||200);
    }
    if(url.pathname==='/manager/quick-replies-api.php'&&data.action==='toolbar'){
      if(!authenticated)return reply({ok:false,error:'unauthorized'},401);
      return reply({ok:true,project_key:data.project_key,replies:[],version:'0'.repeat(64),max_replies:100});
    }
    if(req.method()==='POST'&&url.pathname==='/manager/promise-calculations-api.php'&&data.action==='catalog'){
      if(!authenticated)return reply({ok:false,error:'unauthorized'},401);
      expect(data.csrf).toBe('synthetic-csrf');expect(data.expected_manager_id).toBe(manager.id);expect([11,12]).toContain(data.conversation_id);
      return reply({ok:true,can_edit:true,entries:[]});
    }
    // These synthetic conversations have no publication entry. Keep the real
    // optional protected read inside the fixture without allowing other actions.
    if(req.method()==='POST'&&url.pathname==='/manager/request-profile-api.php'&&data.action==='get'&&data.csrf==='synthetic-csrf'&&[11,12].includes(data.conversation_id))return reply({ok:true,viewer_id:manager.id,conversation_id:data.conversation_id,profile:{label:'',status:'needs_review',fields:{}}});
    if(req.method()==='POST'&&url.pathname==='/manager/post-context-api.php'&&data.action==='detail'&&data.csrf==='synthetic-csrf'&&[11,12].includes(data.conversation_id)){
      if(!authenticated)return reply({ok:false,error:'unauthorized'},401);
      return reply({ok:true,conversation_id:data.conversation_id,context:{current:null,history:[]}});
    }
    if(url.pathname==='/manager/api.php'){
      if(data.action==='login'){authenticated=true;return reply({ok:true,manager,csrf:'synthetic-csrf',projects:[{project_key:'anytour',display_name:'AnyTour'}]})}
      if(!authenticated)return reply({ok:false,error:'unauthorized'},401);
      if(data.action==='me')return reply({ok:true,manager,csrf:'synthetic-csrf',projects:[{project_key:'anytour',display_name:'AnyTour'}]});
      if(data.action==='logout'){
        expect(data.csrf).toBe('synthetic-csrf');
        const result=logoutHandler?await logoutHandler():null;
        if(result?.endSession||!result)authenticated=false;
        if(result?.abort)return route.abort('failed');
        return reply(result?.body||{ok:true},result?.status||200);
      }
      if(data.action==='edit_candidates')return reply({ok:true,messages:[],candidates:[]});
      if(data.action==='counts')return reply({ok:true,counts:{waiting:{count:2,unread:2},mine:{count:2}}});
      if(data.action==='detail')return reply({ok:true,conversation:conversation(data.conversation_id),messages:(messageOverrides.get(data.conversation_id)||messages).map(m=>({...m})),delivery_failure:null,...(currentTourChoices&&Number(data.conversation_id)===11?{tour_choices:currentTourChoices}:{})});
      if((['take','release','close','reopen'].includes(data.action)&&lifecycleHandler)||(data.action==='lifecycle_state'&&stateHandler)){
        expect(data.csrf).toBe('synthetic-csrf');const result=await (data.action==='lifecycle_state'?stateHandler:lifecycleHandler)(data);
        if(result.abort)return route.abort('failed').catch(()=>{});
        if(result.raw!==undefined)return route.fulfill({status:result.status||200,contentType:'application/json',body:result.raw});
        return reply(result.body,result.status||200);
      }
      if(data.action==='send'){if(sendHandler)await sendHandler(data);sends.push(data);messages.push({id:100+sends.length,sender_type:'manager',manager_id:7,text:data.text,created_at:'2026-10-13 12:01:00'});return reply({ok:true})}
      if(data.action==='set_working'){manager.is_working=data.working;return reply({ok:true,manager})}
    }
  if(url.pathname==='/manager/personal-workspace-api.php'&&data.action==='snapshot')return reply(require('./fixtures/personal-workspace-default').emptyPersonalWorkspaceSnapshot());
    if(url.pathname==='/manager/pipeline-api.php'){
      if(data.csrf!=='synthetic-csrf')throw new Error('Canonical CSRF was not retained');
      if(['catalog','filter_options'].includes(data.action)&&data.action===holdMetadata){
        const status=await new Promise(resolve=>pendingMetadata.push({request:req,release:resolve}));
        if(status!==200){if(status===401)authenticated=false;return reply({ok:false,error:status===401?'unauthorized':'synthetic_metadata_unavailable'},status)}
      }
      if(['booking_read','booking_save'].includes(data.action)&&bookingHandler){
        const result=await bookingHandler(data);if(result.abort)return route.abort('failed');
        return reply(result.body,result.status||200);
      }
      if(data.action==='catalog')return reply({ok:true,stages,tags:[{id:1,display_name:'Семья'}],outcomes:{open:'В работе',won:'Продажа',lost:'Отказ'},close_reasons:{price:'Цена'}});
      if(data.action==='filter_options')return reply({ok:true,filters:{sources:[],managers:[manager]}});
      if(data.action==='list')return reply({ok:true,conversations:rows()});
      if(data.action==='detail')return reply(lead(data.conversation_id));
      if(data.action==='create_task'){if(holdCreate)await new Promise(resolve=>pendingCreates.push(resolve));tasks.push({id:30,title:data.title,due_at_utc:data.due_at,status:'open',due_state:'upcoming',assigned_manager_name:'Мария'});return reply({ok:true})}
      if(data.action==='set_task_completed'){if(taskResult==='unknown')return route.abort('failed');if(taskResult==='rejected')return reply({ok:false,error:'task_not_found'});tasks.find(t=>t.id===data.task_id).status=data.completed?'done':'open';return reply({ok:true})}
      if(data.action==='set_task_pinned'){tasks.find(t=>t.id===data.task_id).is_pinned=data.pinned;return reply({ok:true})}
      if(data.action==='update_task'){Object.assign(tasks.find(t=>t.id===data.task_id),{title:data.title,due_at_utc:data.due_at});return reply({ok:true})}
      if(data.action==='set_outcome'&&data.stage_key){pipelineOverrides.set(data.conversation_id,{stage:stages.find(stage=>stage.stage_key===data.stage_key),outcome:{outcome:data.outcome,sale_amount:data.sale_amount,sale_date:data.sale_date,note:data.note}});return reply({ok:true})}
      if(['set_stage','set_tags','set_outcome'].includes(data.action))return reply({ok:true});
    }
    if(url.pathname==='/manager/push-status.php'){
      const result={ok:true,push_status:{is_working:manager.is_working,notification_path_usable:subscribed,healthy_subscription_count:subscribed?1:0,notification_path_reason:subscribed?'healthy_subscription':'no_subscription'}};
      if(req.method()==='POST'){
        expect(data.csrf).toBe('synthetic-csrf');if(data.endpoint)expect(data.endpoint).toBe('https://example.invalid/synthetic-push');result.current_connection=pushProtocol.current();
        result.current_subscription={notification_path_usable:subscribed,notification_path_reason:subscribed?'healthy_subscription':'no_subscription'};
      }
      return reply(result);
    }
    if(url.pathname==='/manager/push.php'){
      if(data.action==='connections')return reply({ok:true,connections:[],truncated:false});
      if(data.action==='enable_intent')return reply(pushProtocol.reply(data));
      if(url.searchParams.get('action')==='key')return reply({ok:true,public_key:Buffer.from([4,...Array(64).fill(1)]).toString('base64url')});
      if(data.action==='subscribe'){expect(data.csrf).toBe('synthetic-csrf');expect(data.subscription.endpoint).toBe('https://example.invalid/synthetic-push');subscribed=true;return reply({...pushProtocol.reply(data),push_status:{is_working:manager.is_working,notification_path_usable:true,healthy_subscription_count:1,notification_path_reason:'healthy_subscription'},current_subscription:{notification_path_usable:true,notification_path_reason:'healthy_subscription'}})}
    }
    if(url.pathname==='/manager/notification-events.php')return reply({ok:true,cursor:0,events:[]});
    if(url.pathname==='/manager/assistant-api.php'&&data.action==='list'){
      if(!authenticated)return reply({ok:false,error:'unauthorized'},401);
      expect(data.csrf).toBe('synthetic-csrf');return reply({ok:true,items:rows().filter(row=>data.scope==='team'||Number(row.manager_id)===manager.id).map(row=>({conversation_id:row.id,display_name:row.display_name,channel:row.channel,last_message_at:row.last_message_at,manager_name:row.manager_name,project_key:'anytour',project_name:'AnyTour',operational:{awaiting_manager_reply:row.delivery_failure_category!=='suspended'&&!!row.awaiting_manager_reply,due_task:row.operational_task_due_state==='overdue'},delivery_suspended:row.delivery_failure_category==='suspended',recommendation:null,tasks:row.next_task_id?[{id:row.next_task_id,title:row.next_task_title,status:'open',due_state:row.next_task_due_state,due_at_utc:row.next_task_due_at_utc}]:[]})),has_more:false,next_cursor:null});
    }
    unexpected.push(req.method()+' '+url.pathname+' '+data.action);return reply({ok:false,error:'unexpected_fixture_action'},400);
  });
  const state={calls,unexpected,errors,sends,tasks,manager,setLead:(id,patch)=>leadOverrides.set(id,{...leadOverrides.get(id),...patch}),setMessages:(id,value)=>messageOverrides.set(id,value),setBookingHandler:fn=>{bookingHandler=fn},setLogoutHandler:fn=>{logoutHandler=fn},setTourChoices:value=>{currentTourChoices=value},setConversation:(id,patch)=>conversationOverrides.set(id,{...conversationOverrides.get(id),...patch}),setInboxRow:(id,patch)=>inboxOverrides.set(id,{...inboxOverrides.get(id),...patch}),setReadHandler:fn=>{readHandler=fn},setSendHandler:fn=>{sendHandler=fn},setLifecycleHandler:fn=>{lifecycleHandler=fn},setStateHandler:fn=>{stateHandler=fn},releaseCreate:()=>pendingCreates.shift()?.(),metadataPending:()=>pendingMetadata.length,
    async releaseMetadata(status=200){const pending=pendingMetadata.splice(0);pending.forEach(item=>item.release(status));await Promise.all(pending.map(async item=>{const response=await item.request.response();if(response)await response.finished()}))}};
  // Project/channel fixtures must be settled before the first inbox and avatar requests.
  if(initialFixture)await initialFixture(state);
  await page.goto(origin+'/manager2/index.php?qa=1');
  if(!anonymous&&waitForInbox)await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);
  return state;
}
async function openLead(page,id=11){
  if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()&&WorkspaceV2Mobile.getScreen()!=='inbox'))await page.locator('#mobileBack').click();
  await page.locator('#inboxList [data-conversation-id="'+id+'"] .m2RowOpen').click();
  await expect(page.locator('#conversationTitle')).toHaveText(id===11?'Анна Морозова':'Алексей Иванов');
}
async function showCard(page){if(!await page.locator('#leadZone').isVisible()||await page.evaluate(()=>WorkspaceV2Mobile.isMobile()&&WorkspaceV2Mobile.getScreen()!=='lead')){await page.locator('#conversationTitle').click();if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()))await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','lead');else await expect(page.locator('#workspaceRoot')).toHaveClass(/m2ClientCardOpen/)}}
async function showChat(page){if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()&&WorkspaceV2Mobile.getScreen()==='lead')||await page.locator('#workspaceRoot').evaluate(el=>el.classList.contains('m2ClientCardOpen'))){await page.locator('#mobileLeadClose').click();if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()))await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','conversation');else await expect(page.locator('#workspaceRoot')).not.toHaveClass(/m2ClientCardOpen/)}}
async function openAccount(page){
  const account=page.locator('#m2NotificationButton');
  if(!await account.isVisible())await page.getByRole('button',{name:'Ещё',exact:true}).click();
  await account.click();
}
async function accountFocusReturned(page){await expect(page.getByRole('button',{name:'Ещё',exact:true})).toBeFocused()}
async function chooseNavigation(page,target){const entry=page.locator('[data-m2-nav='+target+']');if(!await entry.isVisible())await page.locator('#m2MoreToggle').click();await entry.click()}
async function noOverflow(page){const size=await page.evaluate(()=>({w:document.documentElement.scrollWidth,h:document.documentElement.scrollHeight,vw:innerWidth,vh:innerHeight}));expect(size.w).toBeLessThanOrEqual(size.vw+1);expect(size.h).toBeLessThanOrEqual(size.vh+1)}
async function readable(page,selector){
  const ratio=await page.locator(selector).first().evaluate(el=>{
    const linear=v=>{v/=255;return v<=.04045?v/12.92:((v+.055)/1.055)**2.4};
    const luminance=color=>{const c=color.match(/[\d.]+/g).slice(0,3).map(Number);return c.map(linear).reduce((s,x,i)=>s+x*[.2126,.7152,.0722][i],0)};
    const fg=luminance(getComputedStyle(el).color);let p=el,bg='rgb(255, 255, 255)';
    while(p){const color=getComputedStyle(p).backgroundColor;if(!color.startsWith('rgba')&&color!=='transparent'){bg=color;break}p=p.parentElement}
    const b=luminance(bg);return (Math.max(fg,b)+.05)/(Math.min(fg,b)+.05);
  });expect(ratio,selector+' text contrast').toBeGreaterThanOrEqual(4.5);
  if(/msgMeta|messageSender/.test(selector))expect(await page.locator(selector).first().evaluate(el=>Number(getComputedStyle(el).opacity))).toBe(1);
}
async function capture(page,browser,width,state){fs.mkdirSync('manager2-artifacts',{recursive:true});await page.screenshot({animations:'disabled',path:`manager2-artifacts/${browser}-${width}-${state}.png`})}

function businessCardFixture(s){
  s.setConversation(11,{request_kind:'device_repair',project_key:'appleservice39',channel:'max',source_name:'Apple Service39',repair_context:{model:'iPhone 16',service:'Замена дисплея'}});
  s.setLead(11,{request_kind:'device_repair',trip:{},source:{project_label:'Apple Service39',origin_label:'MAX · ремонт',channel:'max'}});
  s.setConversation(12,{request_kind:'general',project_key:'client_neutral',channel:'max',source_name:'Сервисная компания'});
  s.setLead(12,{request_kind:'general',trip:{},source:{project_label:'Сервисная компания',origin_label:'MAX · обращение',channel:'max'}});
  for(const [i,id] of [11,12].entries()){
    s.setInboxRow(id,{project_label:i?'Сервисная компания':'Apple Service39',origin_label:'MAX',trip_summary:'',last_text:i?'Хочу уточнить условия услуги':'Нужно заменить дисплей iPhone 16'});
    s.setMessages(id,[{id:101+id,direction:'inbound',sender_type:'customer',text:i?'Здравствуйте! Подскажите, какие условия услуги?':'Здравствуйте! Нужно заменить дисплей iPhone 16.',created_at:'2026-11-15 10:00:00'}]);
  }
  s.tasks.forEach((task,i)=>{task.title=['Ответить клиенту','Уточнить условия','Проверить сведения'][i]});
}
async function noTravelRequestFields(page){
  await expect(page.locator('#leadCard .m2TripPanel')).toHaveCount(0);
  await expect(page.locator('#leadCard [data-trip-details]')).toHaveCount(0);
  await expect(page.locator('#leadCard .leadRoute')).toHaveCount(0);
  await expect(page.locator('#leadOutcomeTripWrap')).toHaveCount(0);
  await expect(page.locator('#leadOutcomeTrip')).toHaveCount(0);
  await expect(page.locator('#leadCard')).not.toContainText(/Все параметры поездки|Параметры поездки уточняются|Дата уточняется|Возраст детей|Категория отеля|Туристы|Вылет|Поездка для результата|Привязка поездки сейчас недоступна/);
  await expect(page.locator('#leadTasksSection')).toBeVisible();
  await expect(page.locator('#leadStage')).toBeVisible();
  await expect(page.locator('#leadCard a[href="tel:+79991234567"]')).toBeVisible();
}
async function noTravelTools(page){
  await expect(page.locator('#tourSelectionOpen')).toHaveCount(0);
  await expect(page.locator('#m2SelectionInPanel')).toHaveCount(0);
  await expect(page.locator('#m2PromiseSelectionOpen')).not.toBeVisible();
  await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();
  await expect(page.locator('#m2SelectionLoading')).not.toBeVisible();
  await expect(page.locator('#replyText')).toHaveAttribute('placeholder','Напишите клиенту…');
}
async function businessCardFits(page,width){
  await page.locator('#leadZone').evaluate(el=>{el.scrollTop=0});
  await expect.poll(async()=>{const box=await page.locator('#leadCard').boundingBox();return box?box.x+box.width:Infinity}).toBeLessThanOrEqual(width+1);
  expect(await page.locator('#leadCard').evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
  await noOverflow(page);
}
for(const width of [390,430,768,1440])test('Manager2 business request card keeps repair and neutral replies separate at '+width,async({page,browserName})=>{
  const assets=selectionAssetRequests(page);
  await page.setViewportSize({width,height:900});const s=await setup(page,{initialFixture:businessCardFixture});
  await openLead(page,11);await editorReady(page);await noTravelTools(page);
  await page.locator('#replyText').fill('Ответ по замене дисплея');
  await page.locator('#replyFile').setInputFiles({name:'repair.txt',mimeType:'text/plain',buffer:Buffer.from('Repair file, never uploaded')});
  await expect(page.locator('#mediaSelection')).toContainText('repair.txt');
  await page.evaluate(()=>{window.businessFiles={repair:WorkspaceV2Media.captureSelection().rows[0].row.file}});
  await noOverflow(page);await capture(page,browserName,width,'business-shell-repair');
  await showCard(page);
  const repair=page.locator('#leadCard .leadRequestContext[data-request-kind="device_repair"]');
  await expect(repair.locator('.leadPanelTitle')).toHaveText('Контекст ремонта');
  await expect(repair.locator('.leadDetailRow .label')).toHaveText(['Модель','Услуга']);
  await expect(repair.locator('.leadDetailRow .value')).toHaveText(['iPhone 16','Замена дисплея']);
  const repairPrecedesTasks=await repair.evaluate(block=>Boolean(block.compareDocumentPosition(document.getElementById('leadTasksSection'))&Node.DOCUMENT_POSITION_FOLLOWING));
  expect(repairPrecedesTasks).toBe(true);
  await noTravelRequestFields(page);await businessCardFits(page,width);await capture(page,browserName,width,'business-card-repair');
  await showChat(page);await openLead(page,12);await editorReady(page);await noTravelTools(page);
  await expect(page.locator('#replyText')).toHaveValue('');expect(await page.evaluate(()=>WorkspaceV2Media.hasFile())).toBe(false);
  await page.locator('#replyText').fill('Ответ по условиям услуги');
  await page.locator('#replyFile').setInputFiles({name:'general.txt',mimeType:'text/plain',buffer:Buffer.from('General file, never uploaded')});
  await expect(page.locator('#mediaSelection')).toContainText('general.txt');
  await page.evaluate(()=>{businessFiles.general=WorkspaceV2Media.captureSelection().rows[0].row.file});
  await noOverflow(page);await capture(page,browserName,width,'business-shell-general');
  await showCard(page);await expect(page.locator('#leadCard .leadRequestContext')).toHaveCount(0);
  await expect(page.locator('#leadCard')).not.toContainText('iPhone 16');
  await noTravelRequestFields(page);await businessCardFits(page,width);await capture(page,browserName,width,'business-card-general');
  for(const [id,text,file,key] of [[11,'Ответ по замене дисплея','repair.txt','repair'],[12,'Ответ по условиям услуги','general.txt','general']]){
    await showChat(page);await openLead(page,id);await editorReady(page);await noTravelTools(page);
    await expect(page.locator('#replyText')).toHaveValue(text);await expect(page.locator('#mediaSelection')).toContainText(file);
    expect(await page.evaluate(key=>WorkspaceV2Media.captureSelection().rows[0].row.file===businessFiles[key],key)).toBe(true);
    await showCard(page);await noTravelRequestFields(page);
    if(id===11)await expect(repair).toContainText('iPhone 16');else await expect(page.locator('#leadCard .leadRequestContext')).toHaveCount(0);
  }
  expect(assets).toEqual([]);expect(s.sends).toEqual([]);expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);
  expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
for(const width of [390,1440])test('Manager2 business request card handles unknown context and retains an ordinary task at '+width,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});const s=await setup(page,{initialFixture:s=>{
    businessCardFixture(s);s.setConversation(11,{repair_context:{}});
    for(const id of [11,12])s.setLead(id,{pipeline:{stage:stages[1],stage_history:[],tags:[],outcome:{outcome:'open'},outcome_trip:{available:false,reason:'storage_unavailable',revision:null,binding:null,choices:[],choices_truncated:false}}});
  }});
  await openLead(page,11);await showCard(page);await noTravelRequestFields(page);await expect(page.locator('#leadCard .leadRequestContext')).toHaveCount(0);
  async function renderContext(kind,repair,project='appleservice39'){
    await page.evaluate(({kind,repair,project})=>{const S=WorkspaceV2.S,p={...S.detail.lead,request_kind:kind},c={...S.detail.conversation,project_key:project,repair_context:repair};if(kind==='missing')delete p.request_kind;WorkspaceV2LeadCard.render(p,c)},{kind,repair,project});
  }
  const literal='iPhone <img src=x onerror="window.businessMarkupRan=true">';
  await renderContext('device_repair',{model:literal,service:''});
  const repair=page.locator('#leadCard .leadRequestContext');
  await expect(repair.locator('.leadDetailRow')).toHaveCount(1);await expect(repair.locator('.value')).toHaveText(literal);
  await expect(repair.locator('img,script')).toHaveCount(0);expect(await page.evaluate(()=>window.businessMarkupRan)).toBeUndefined();
  await noTravelRequestFields(page);await businessCardFits(page,width);await capture(page,browserName,width,'business-card-partial');
  await renderContext('device_repair',{model:123,service:['Not a service']});await expect(repair).toHaveCount(0);
  for(const kind of ['general','unexpected_profile','missing']){
    await renderContext(kind,{model:'Do not show this unrelated model',service:'Do not infer repair'});
    await expect(repair).toHaveCount(0);await noTravelRequestFields(page);await expect(page.locator('#leadCard')).not.toContainText('Do not show');
  }
  // The explicit trusted travel projection also supports a configured legacy key
  // other than "anytour". It remains separate from repair metadata.
  await renderContext('travel',{model:'Unrelated repair'},'configured_travel_project');
  await expect(page.locator('#leadCard .m2TripPanel')).toHaveCount(1);await expect(page.locator('#leadCard [data-trip-details]')).toHaveCount(1);await expect(repair).toHaveCount(0);
  await renderContext('device_repair',{model:'iPhone 16',service:'Замена дисплея'});
  await page.locator('.m2TaskCreate>summary').click();await page.locator('#leadTaskTitle').fill('Уточнить стоимость ремонта');await page.locator('#leadTaskDue').fill('2026-11-18T15:30');await page.locator('#leadTaskDue').press('Tab');
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshLeadData({conversationId:11}))).toBe(true);
  await expect(page.locator('#leadTaskTitle')).toHaveValue('Уточнить стоимость ремонта');await expect(page.locator('#leadTaskDue')).toHaveValue('2026-11-18T15:30');
  await showChat(page);if(width<=1100)await page.locator('#mobileBack').click();await page.locator('#inboxList [data-conversation-id="12"] .m2RowOpen').click();
  await expect(page.locator('#conversationTitle')).toHaveText('Анна Морозова');await expect(page.locator('#leadTaskTitle')).toBeVisible();await expect(page.locator('#leadTaskTitle')).toHaveValue('Уточнить стоимость ремонта');
  await page.locator('#leadTaskAdd').click();await expect.poll(()=>s.calls.filter(call=>call.action==='create_task').length).toBe(1);
  expect(s.calls.find(call=>call.action==='create_task')).toMatchObject({conversation_id:11,title:'Уточнить стоимость ремонта',due_at:'2026-11-18T12:30:00.000Z',csrf:'synthetic-csrf'});
  await expect(page.locator('#leadTaskTitle')).toHaveValue('');await noTravelRequestFields(page);
  expect(s.sends).toEqual([]);expect(s.calls.filter(call=>/^set_|^save_|^reassign/.test(call.action||''))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  // An unavailable travel store must not disable the ordinary result of either business.
  const beforeOutcomes=s.calls.length;
  for(const [id,note] of [[11,'Уточнили стоимость ремонта'],[12,'Обсудили условия услуги']]){
    await showChat(page);await openLead(page,id);await showCard(page);await noTravelRequestFields(page);
    const saleDetails=page.locator('#leadCard .m2SaleDetails');
    if(await saleDetails.getAttribute('open')===null)await saleDetails.locator(':scope > summary').click();
    await expect(saleDetails).toHaveAttribute('open','');
    await page.locator('#leadOutcomeNote').fill(note);await expect(page.locator('#saveOutcome')).toBeEnabled();
    await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeSaveStatus')).toContainText('Результат сохранён');
    await expect(saleDetails).toHaveAttribute('open','');await expect(saleDetails.locator('#outcomeSaveStatus')).toBeVisible();
    const writes=s.calls.slice(beforeOutcomes).filter(call=>call.action==='set_outcome'&&call.conversation_id===id);
    expect(writes).toHaveLength(1);expect(writes[0]).toMatchObject({path:'/manager/pipeline-api.php',conversation_id:id,outcome:'open',note,csrf:'synthetic-csrf'});
    expect(writes[0]).not.toHaveProperty('outcome_trip');expect(writes[0]).not.toHaveProperty('operation_id');
    await noTravelRequestFields(page);
  }
  const mutations=s.calls.slice(beforeOutcomes).filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''));
  expect(mutations.map(call=>[call.action,call.conversation_id])).toEqual([['set_outcome',11],['set_outcome',12]]);
  expect(s.calls.slice(beforeOutcomes).filter(call=>call.action==='outcome_operation')).toEqual([]);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const width of [390,430,768,1440])test('Manager2 first advertising region stays readable and separate from departure at '+width,async({page,browserName})=>{
  const receipt=(id,name,label)=>({yandex_region_id:id,name,label,hierarchy:[name,'Россия'],known:true});
  const source={first_entry_region:receipt('62','Красноярск','Красноярск · Красноярский край'),latest_entry_region:receipt('51','Самара','Самара · Самарская область'),attribution_region:'51'};
  await page.setViewportSize({width,height:900});const s=await setup(page,{leadSource:source});await openLead(page);await showCard(page);
  const entry=page.locator('#leadCard .leadEntryRegion'),value=entry.locator('.leadEntryRegionValue');
  const service=page.locator('.leadDetails').filter({has:page.locator('summary',{hasText:'Источник и служебная информация'})});
  const first=page.locator('.leadDetailRow').filter({has:page.locator('.label',{hasText:'Первый рекламный вход'})});
  const latest=page.locator('.leadDetailRow').filter({has:page.locator('.label',{hasText:'Последний рекламный вход'})});
  async function regionFits(){
    await expect(entry).toBeVisible();
    // Mobile visibility changes before the existing drawer transition finishes.
    await expect.poll(async()=>{const box=await entry.boundingBox();return box?box.x+box.width:Infinity}).toBeLessThanOrEqual(width+1);
    const box=await entry.boundingBox();expect(box.x).toBeGreaterThanOrEqual(0);expect(box.x+box.width).toBeLessThanOrEqual(width+1);
    expect(await entry.evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);
    await readable(page,'.leadEntryRegionCaption');await readable(page,'.leadEntryRegionValue');await noOverflow(page);
  }
  async function refreshSource(patch){
    for(const key of Object.keys(source))delete source[key];Object.assign(source,patch);
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshLeadData({conversationId:11}))).toBe(true);
    await page.locator('#leadZone').evaluate(el=>{el.scrollTop=0});
  }
  await expect(entry.locator('.leadEntryRegionCaption')).toHaveText('Первый рекламный вход');await expect(value).toHaveText('Красноярск · Красноярский край');
  await expect(page.locator('.leadRouteMain')).toHaveText('Москва → Турция');await expect(entry).not.toContainText('Самара');
  await regionFits();await capture(page,browserName,width,'first-entry-region');
  await service.locator('summary').click();await expect(first.locator('.value')).toHaveText('Красноярск · Красноярский край');await expect(latest.locator('.value')).toHaveText('Самара · Самарская область');await expect(service).not.toContainText('Регион атрибуции');
  await refreshSource({first_entry_region:null,latest_entry_region:receipt('51','Самара','Самара · Самарская область'),attribution_region:'51'});
  await expect(entry).toHaveCount(0);await expect(page.locator('.leadRouteMain')).toHaveText('Москва → Турция');await expect(first).toHaveCount(0);await noOverflow(page);
  await refreshSource({project_label:'Другой туристический проект',first_entry_region:{yandex_region_id:'99999999999999999999',name:'',label:'Регион не определён',hierarchy:[],known:false}});
  await expect(value).toHaveText('Регион не определён');await expect(entry).not.toContainText('99999999999999999999');await regionFits();await capture(page,browserName,width,'first-entry-region-unknown');
  const longLabel='ОченьДлинноеНазваниеРекламногоРегиона'.repeat(5)+' · Область <img src=x onerror="window.entryRegionExecuted=true">';
  await refreshSource({first_entry_region:{yandex_region_id:'999999',name:longLabel,label:longLabel,hierarchy:[],known:false},latest_entry_region:{label:{unexpected:'Самара'}},attribution_region:'51'});
  await expect(value).toHaveText(longLabel);await expect(entry.locator('img,script,a,button,input')).toHaveCount(0);expect(await page.evaluate(()=>window.entryRegionExecuted)).toBeUndefined();
  await regionFits();await capture(page,browserName,width,'first-entry-region-long');
  await service.locator('summary').click();await expect(service).toContainText('Регион атрибуции');await expect(latest).toHaveCount(0);await noOverflow(page);
  await refreshSource({first_entry_region:{label:[]},latest_entry_region:receipt('51','Самара','Самара · Самарская область')});await expect(entry).toHaveCount(0);
  expect(s.sends).toEqual([]);expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

function selectionAssetRequests(page){
  const requests=[];
  page.on('request',request=>{
    const url=new URL(request.url());
    const name=url.pathname==='/manager/tour-selection-editor.php'?url.searchParams.get('asset'):url.pathname.split('/').pop();
    const kind={'workspace-v2-tour-selection.js':'script','workspace-v2-tour-selection-host.js':'host','workspace-v2-tour-selection.css':'style','editor.js':'script','manager2-host.js':'host','editor.css':'style'}[name];
    if(kind)requests.push(kind);
  });
  return requests;
}
async function selectionReadFixture(page,conversation=11){
  const reads=[];
  await page.route('**/manager/tour-selections-api.php',route=>{
    const d=route.request().postDataJSON();reads.push(d);expect(d.action).toBe('get');expect(d.conversation_id).toBe(conversation);expect(d.csrf).toBe('synthetic-csrf');
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,selection:{conversation_id:conversation,version:0,draft:{title:'Синтетическая подборка',intro:'',offers:[]},can_edit:true,updated_at:null,updated_by_manager_id:null}})});
  });
  return reads;
}
async function observeSelectionHostLoad(page){
  await page.evaluate(()=>{
    window.selectionHostLoaded=false;
    document.addEventListener('load',event=>{
      if(event.target instanceof HTMLScriptElement&&new URL(event.target.src).pathname==='/manager/assets/workspace-v2-tour-selection-host.js')window.selectionHostLoaded=true;
    },true);
  });
}
async function openSelectionInPanel(page){
  const control=page.locator('#m2SelectionInPanel');if(!await control.isVisible())await page.locator('#m2ConversationMenuToggle').click();
  await control.click();
}

async function selectionEntryDraft(page){
  await page.locator('#replyText').fill('Ответ клиенту остаётся в переписке');
  // Observe the actual File handed to the preview; the native picker may clear
  // its input, so an empty FileList alone cannot prove attachment preservation.
  await page.evaluate(()=>{const original=URL.createObjectURL;window.selectionEntryFiles=[];URL.createObjectURL=function(file){const url=original.call(this,file);selectionEntryFiles.push({file,url});return url}});
  await page.locator('#replyFile').setInputFiles({name:'selection-entry.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGOwbvr2HwAFYgKzn+LXXwAAAABJRU5ErkJggg==','base64')});
  expect(await page.evaluate(()=>selectionEntryFiles.length===1&&selectionEntryFiles[0].file instanceof File)).toBe(true);
  await expect.poll(()=>page.locator('#mediaSelection img').evaluate(img=>img.complete&&img.naturalWidth>0)).toBe(true);
  await page.locator('#messages').evaluate(box=>{box.dispatchEvent(new WheelEvent('wheel',{deltaY:-900,bubbles:true}));box.scrollTop=0});
  await expect.poll(()=>page.locator('#messages').evaluate(box=>box.scrollTop)).toBe(0);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(false);
  await page.locator('#replyText').evaluate(reply=>{
    reply.setSelectionRange(3,11,'backward');const box=document.querySelector('#messages'),anchor=[...box.children].find(row=>row.getBoundingClientRect().bottom>box.getBoundingClientRect().top+1);
    window.selectionEntryProof={reply,form:document.querySelector('#composer'),input:document.querySelector('#replyFile'),file:selectionEntryFiles[0].file,url:selectionEntryFiles[0].url,preview:document.querySelector('#mediaSelection .mediaSelectedItem'),anchor,offset:anchor.getBoundingClientRect().top-box.getBoundingClientRect().top,current:WorkspaceV2.S.current,auth:WorkspaceV2.S.authGeneration,open:WorkspaceV2Conversation.getOpenGeneration()};
  });
}
async function retainedSelectionEntryDraft(page){
  await expect(page.locator('#replyText')).toHaveValue('Ответ клиенту остаётся в переписке');await expect(page.locator('#mediaSelection')).toContainText('selection-entry.png');
  const retained=await page.evaluate(()=>{
    const p=selectionEntryProof,reply=document.querySelector('#replyText'),box=document.querySelector('#messages');
    return {reply:reply===p.reply,form:document.querySelector('#composer')===p.form,input:document.querySelector('#replyFile')===p.input,file:selectionEntryFiles.length===1&&selectionEntryFiles[0].file===p.file&&document.querySelector('#mediaSelection img')?.src===p.url,preview:document.querySelector('#mediaSelection .mediaSelectedItem')===p.preview,selection:[reply.selectionStart,reply.selectionEnd,reply.selectionDirection],anchor:p.anchor.isConnected&&Math.abs(p.anchor.getBoundingClientRect().top-box.getBoundingClientRect().top-p.offset)<=2,current:WorkspaceV2.S.current===p.current,auth:WorkspaceV2.S.authGeneration===p.auth,open:WorkspaceV2Conversation.getOpenGeneration()===p.open};
  });
  expect(retained).toEqual({reply:true,form:true,input:true,file:true,preview:true,selection:[3,11,'backward'],anchor:true,current:true,auth:true,open:true});
}
for(const width of [390,1440])test('Manager2 business shell uses only the authorized request kind at '+width,async({page,browserName})=>{
  const assets=selectionAssetRequests(page);
  await page.setViewportSize({width,height:900});const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php',initialFixture:s=>s.setConversation(11,{request_kind:undefined,project_key:'anytour'})});
  await openLead(page);await editorReady(page);await selectionEntryDraft(page);await noTravelTools(page);
  // The positive trip in the secondary card and the familiar project name are
  // deliberately insufficient without the authorized conversation projection.
  await noOverflow(page);await capture(page,browserName,width,'business-shell-unknown');
  for(const kind of [null,'Travel',{kind:'travel'},'unexpected_profile','general','device_repair']){
    s.setConversation(11,{request_kind:kind});
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
    await noTravelTools(page);await retainedSelectionEntryDraft(page);
  }
  s.setConversation(11,{request_kind:'travel',project_key:'configured_travel_project'});
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await expect(page.locator('#tourSelectionOpen')).toHaveCount(1);await expect(page.locator('#m2SelectionInPanel')).toHaveCount(1);
  await retainedSelectionEntryDraft(page);expect(assets).toEqual([]);
  expect(s.sends).toEqual([]);expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);
  expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const width of [390,1440])test('Manager2 standalone selection entry preserves the original conversation at '+width,async({page})=>{
  const assets=selectionAssetRequests(page),admitted='https://tours.anytoour.ru/editor.php',navigations=[],unexpected=[];
  // Intercept the first popup request at context level. Only navigation is under
  // test here; the protected editor has its own existing native fixture suite.
  await page.context().route('https://tours.anytoour.ru/**',route=>{
    const req=route.request(),url=new URL(req.url());
    if(req.method()!=='GET'||url.pathname!=='/editor.php'){unexpected.push(req.method()+' '+url.pathname);return route.abort()}
    navigations.push(url.href);return route.fulfill({contentType:'text/html',body:'<!doctype html><html><head><title>Synthetic selection entry</title><link rel="icon" href="data:,"></head><body><main>Синтетический адрес редактора</main></body></html>'});
  });
  await page.setViewportSize({width,height:900});const s=await setup(page,{selectionEditorEntry:admitted});await openLead(page);await selectionEntryDraft(page);
  expect(assets).toEqual([]);
  const primary=page.locator('#tourSelectionOpen');if(!await primary.isVisible())await page.locator('#m2ConversationMenuToggle').click();
  await expect(primary).toHaveAttribute('aria-label',/отдельной вкладке/);await expect(primary).not.toHaveAttribute('aria-haspopup','dialog');
  const originalUrl=page.url(),initialPages=page.context().pages().length,popupPromise=page.context().waitForEvent('page');
  await primary.click();const popup=await popupPromise;await popup.waitForLoadState('domcontentloaded');
  expect(popup.url()).toBe(admitted+'?conversation_id=11&editor_actor=7');expect(await popup.evaluate(()=>window.opener===null)).toBe(true);expect(page.context().pages()).toHaveLength(initialPages+1);
  expect(navigations).toEqual([admitted+'?conversation_id=11&editor_actor=7']);expect(unexpected).toEqual([]);
  await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();expect(page.url()).toBe(originalUrl);
  if(width===390){await expect(page.locator('.m2ConversationMenu')).not.toHaveAttribute('open','');await expect(page.locator('#m2ConversationMenuToggle')).toBeFocused()}
  await popup.close();await page.bringToFront();await retainedSelectionEntryDraft(page);
  expect(assets).toEqual([]);expect(s.calls.filter(call=>/tour-selection/.test(call.path))).toEqual([]);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
for(const packageId of [null,'a'.repeat(64)])test('Manager2 loads the same-tab editor on demand and reuses its '+(packageId?'sealed':'workspace')+' assets',async({page})=>{
  const assets=selectionAssetRequests(page);
  await page.setViewportSize({width:390,height:900});const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php',selectionAssetPackage:packageId,initialFixture:s=>{s.setConversation(12,{request_kind:'device_repair',project_key:'appleservice39'});s.setLead(12,{request_kind:'device_repair',trip:{}})}});await openLead(page);await selectionEntryDraft(page);
  expect(assets).toEqual([]);const editorReads=await selectionReadFixture(page);
  await page.evaluate(()=>{
    const core=window.WorkspaceV2TourSelection;window.selectionEntryCore=core;window.selectionPanelCalls=[];
    window.WorkspaceV2TourSelection={...core,open(...args){selectionPanelCalls.push(args[0].id);return core.open(...args)}};
  });
  await page.locator('#m2ConversationMenuToggle').click();const secondary=page.getByRole('button',{name:'Открыть подборку в панели',exact:true});
  await expect(secondary).toHaveAttribute('aria-haspopup','dialog');await expect(secondary).toHaveAttribute('aria-controls','tourSelectionDialog');
  const pages=page.context().pages().length;await secondary.click();await expect(page.locator('#tourSelectionDialog')).toBeVisible();await expect(page.locator('#tsStatus')).toContainText('загружен');
  expect(await page.evaluate(()=>selectionPanelCalls)).toEqual([11]);expect(editorReads).toHaveLength(1);expect(page.context().pages()).toHaveLength(pages);
  expect(assets.slice().sort()).toEqual(['host','script','style']);
  // Loading the stylesheet late must keep the original presentation precedence.
  expect(await page.evaluate(()=>{const links=[...document.head.querySelectorAll('link[rel="stylesheet"]')];return links.findIndex(link=>/workspace-v2-tour-selection\.css|asset=editor\.css/.test(link.href))<links.findIndex(link=>link.href.includes('/manager2/assets/manager2.css?'))})).toBe(true);
  await page.locator('#tsClose').click();await retainedSelectionEntryDraft(page);await expect(page.locator('#m2ConversationMenuToggle')).toBeFocused();
  await page.evaluate(()=>{window.WorkspaceV2TourSelection=window.selectionEntryCore;delete window.selectionEntryCore});
  await openSelectionInPanel(page);await expect(page.locator('#tsStatus')).toContainText('загружен');await expect(page.locator('#tourSelectionDialog')).toBeVisible();
  expect(editorReads).toHaveLength(2);expect(assets.slice().sort()).toEqual(['host','script','style']);
  await page.locator('#tsClose').click();await retainedSelectionEntryDraft(page);
  // Exercise the real mounted host after a canonical business switch. Its
  // resize listener must not restore either selection action for this client.
  await openLead(page,12);await editorReady(page);await noTravelTools(page);
  await page.locator('#replyText').fill('Ответ клиенту по ремонту');
  await page.setViewportSize({width:430,height:900});await noTravelTools(page);
  await page.evaluate(()=>WorkspaceV2TourSelection.open(WorkspaceV2.S.detail.conversation));
  await noTravelTools(page);expect(editorReads).toHaveLength(2);expect(assets.slice().sort()).toEqual(['host','script','style']);
  s.setConversation(12,{request_kind:'general',project_key:'client_neutral'});s.setLead(12,{request_kind:'general',trip:{}});
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  await page.setViewportSize({width:768,height:900});await noTravelTools(page);await expect(page.locator('#replyText')).toHaveValue('Ответ клиенту по ремонту');
  await page.evaluate(()=>WorkspaceV2TourSelection.open(WorkspaceV2.S.detail.conversation));
  await noTravelTools(page);expect(editorReads).toHaveLength(2);expect(assets.slice().sort()).toEqual(['host','script','style']);
  await page.setViewportSize({width:390,height:900});await openLead(page,11);await editorReady(page);
  await expect(page.locator('#replyText')).toHaveValue('Ответ клиенту остаётся в переписке');await expect(page.locator('#mediaSelection')).toContainText('selection-entry.png');
  expect(await page.evaluate(()=>WorkspaceV2Media.captureSelection().rows[0].row.file===selectionEntryProof.file)).toBe(true);
  await openSelectionInPanel(page);await expect(page.locator('#tsStatus')).toContainText('загружен');expect(editorReads).toHaveLength(3);
  await page.locator('#tsClose').click();expect(assets.slice().sort()).toEqual(['host','script','style']);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const width of [390,1440])test('Manager2 keeps the travel launcher after an ordinary reply without resize at '+width,async({page,browserName})=>{
  const assets=selectionAssetRequests(page);
  await page.setViewportSize({width,height:900});const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php',selectionAssetPackage:width===1440?'b'.repeat(64):null});
  await openLead(page);await editorReady(page);const reads=await selectionReadFixture(page);
  await openSelectionInPanel(page);await expect(page.locator('#tsStatus')).toContainText('загружен');await page.locator('#tsClose').click();
  await page.evaluate(()=>{window.businessReplyNodes={reply:document.querySelector('#replyText'),form:document.querySelector('#composer'),file:document.querySelector('#replyFile')};window.businessReplyResizes=0;window.addEventListener('resize',()=>businessReplyResizes++)});
  await page.locator('#replyText').fill('Синтетический обычный ответ');await page.locator('#sendReply').click();
  await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#sendReply')).toBeEnabled();
  expect(s.sends).toHaveLength(1);expect(s.sends[0].text).toBe('Синтетический обычный ответ');
  const primary=page.locator('#tourSelectionOpen');await expect(primary).toHaveCount(1);await expect(primary).not.toHaveAttribute('hidden','');
  if(width<=740)await page.locator('#m2ConversationMenuToggle').click();await expect(primary).toBeVisible();
  expect(await page.evaluate(()=>({same:businessReplyNodes.reply===document.querySelector('#replyText')&&businessReplyNodes.form===document.querySelector('#composer')&&businessReplyNodes.file===document.querySelector('#replyFile'),resizes:businessReplyResizes}))).toEqual({same:true,resizes:0});
  await capture(page,browserName,width,'business-shell-travel-after-reply');
  await openSelectionInPanel(page);await expect(page.locator('#tsStatus')).toContainText('загружен');expect(reads).toHaveLength(2);
  await page.locator('#tsClose').click();expect(assets.slice().sort()).toEqual(['host','script','style']);
  expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 cancel during editor loading keeps the native reply and prevents a late open',async({page})=>{
  const assets=selectionAssetRequests(page);await page.setViewportSize({width:390,height:900});
  const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php'});await openLead(page);await selectionEntryDraft(page);const reads=await selectionReadFixture(page);
  let release;const held=new Promise(resolve=>{release=resolve});
  await page.route('**/manager/assets/workspace-v2-tour-selection.js?*',async route=>{await held;return route.fallback()});
  await observeSelectionHostLoad(page);
  await openSelectionInPanel(page);await expect(page.locator('#m2SelectionLoading')).toBeVisible();await expect(page.locator('#m2SelectionCancel')).toBeInViewport();
  await page.locator('#m2SelectionCancel').click();await expect(page.locator('#m2SelectionLoading')).not.toBeVisible();await retainedSelectionEntryDraft(page);await expect(page.locator('#m2ConversationMenuToggle')).toBeFocused();
  release();await page.waitForFunction(()=>window.selectionHostLoaded);
  await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();expect(reads).toEqual([]);
  await openSelectionInPanel(page);await expect(page.locator('#tsStatus')).toContainText('загружен');
  expect(reads).toHaveLength(1);expect(assets.slice().sort()).toEqual(['host','script','style']);
  await page.locator('#tsClose').click();await retainedSelectionEntryDraft(page);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 retries only a failed editor asset after an explicit action',async({page})=>{
  const assets=selectionAssetRequests(page);await page.setViewportSize({width:390,height:900});
  const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php'});await openLead(page);await selectionEntryDraft(page);const reads=await selectionReadFixture(page);
  let attempts=0;
  await page.route('**/manager/assets/workspace-v2-tour-selection-host.js?*',route=>++attempts===1?route.abort('failed'):route.fallback());
  await openSelectionInPanel(page);await expect(page.locator('#m2SelectionLoadingStatus')).toContainText('Не удалось открыть подборку');await expect(page.locator('#m2SelectionRetry')).toBeVisible();
  expect(assets.slice().sort()).toEqual(['host','script','style']);expect(reads).toEqual([]);expect(attempts).toBe(1);
  await page.locator('#m2SelectionRetry').click();await expect(page.locator('#tourSelectionDialog')).toBeVisible();await expect(page.locator('#tsStatus')).toContainText('загружен');
  expect(assets.slice().sort()).toEqual(['host','host','script','style']);expect(reads).toHaveLength(1);
  await page.locator('#tsClose').click();await retainedSelectionEntryDraft(page);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const stale of ['actor','auth','conversation','open'])test('Manager2 ignores an editor load after its '+stale+' context changes',async({page})=>{
  await page.setViewportSize({width:390,height:900});const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php'});await openLead(page);const reads=await selectionReadFixture(page);
  let release;const held=new Promise(resolve=>{release=resolve});
  await page.route('**/manager/assets/workspace-v2-tour-selection.js?*',async route=>{await held;return route.fallback()});
  await observeSelectionHostLoad(page);
  await openSelectionInPanel(page);await expect(page.locator('#m2SelectionLoading')).toBeVisible();
  // Change one identity dimension while the real host is still unavailable.
  // No production request, navigation, authentication or data write is simulated.
  await page.evaluate(stale=>{
    if(stale==='actor')WorkspaceV2.S.manager={...WorkspaceV2.S.manager,id:8};
    if(stale==='auth')WorkspaceV2.S.authGeneration++;
    if(stale==='conversation')WorkspaceV2.S.current=12;
    if(stale==='open'){const owner=WorkspaceV2Conversation,generation=owner.getOpenGeneration();window.WorkspaceV2Conversation={...owner,getOpenGeneration:()=>generation+1}}
  },stale);
  release();await page.waitForFunction(()=>window.selectionHostLoaded);
  await expect(page.locator('#m2SelectionLoading')).not.toBeVisible();await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();
  expect(reads).toEqual([]);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const kind of ['device_repair',undefined])test('Manager2 refuses a late editor load after the authorized kind becomes '+(kind||'missing'),async({page})=>{
  await page.setViewportSize({width:390,height:900});const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php'});
  await openLead(page);await editorReady(page);await selectionEntryDraft(page);const reads=await selectionReadFixture(page);
  let release;const held=new Promise(resolve=>{release=resolve});
  await page.route('**/manager/assets/workspace-v2-tour-selection.js?*',async route=>{await held;return route.fallback()});await observeSelectionHostLoad(page);
  await openSelectionInPanel(page);await expect(page.locator('#m2SelectionLoading')).toBeVisible();
  s.setConversation(11,{request_kind:kind});expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  release();await page.waitForFunction(()=>window.selectionHostLoaded);
  await noTravelTools(page);await retainedSelectionEntryDraft(page);
  expect(reads).toEqual([]);expect(s.sends).toEqual([]);expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);
  expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 postpones a loaded travel editor while an ordinary reply is still sending',async({page})=>{
  const assets=selectionAssetRequests(page);await page.setViewportSize({width:390,height:900});
  const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php'});await openLead(page);await editorReady(page);
  await page.locator('#replyText').fill('Синтетический ответ в процессе');const reads=await selectionReadFixture(page);
  let releaseAsset,releaseSend;const heldAsset=new Promise(resolve=>{releaseAsset=resolve});
  await page.route('**/manager/assets/workspace-v2-tour-selection.js?*',async route=>{await heldAsset;return route.fallback()});await observeSelectionHostLoad(page);
  s.setSendHandler(()=>new Promise(resolve=>{releaseSend=resolve}));
  await openSelectionInPanel(page);await expect(page.locator('#m2SelectionLoading')).toBeVisible();
  // The canonical Conversation owns this real in-flight send. Only its local
  // synthetic HTTP response is held; no capability or busy flag is replaced.
  await page.evaluate(()=>{window.businessPendingSend=WorkspaceV2Conversation.sendReply()});
  await expect.poll(()=>typeof releaseSend).toBe('function');
  expect(await page.evaluate(()=>({kind:WorkspaceV2.S.detail.conversation.request_kind,ready:WorkspaceV2Conversation.canNavigateMessages()}))).toEqual({kind:'travel',ready:false});
  releaseAsset();await page.waitForFunction(()=>window.selectionHostLoaded);
  await expect(page.locator('#m2SelectionLoading')).not.toBeVisible();await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();
  await expect(page.locator('#tourSelectionOpen')).toHaveCount(1);await expect(page.locator('#sendReply')).toBeDisabled();expect(reads).toEqual([]);
  releaseSend();await page.evaluate(()=>window.businessPendingSend);
  await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#sendReply')).toBeEnabled();expect(reads).toEqual([]);expect(s.sends).toHaveLength(1);
  await openSelectionInPanel(page);await expect(page.locator('#tsStatus')).toContainText('загружен');expect(reads).toHaveLength(1);
  await page.locator('#tsClose').click();expect(assets.slice().sort()).toEqual(['host','script','style']);
  expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const actor of [7,8])test('Manager2 consumes a collector return once for actor '+actor,async({page})=>{
  await page.setViewportSize({width:390,height:900});const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php'});
  const assets=selectionAssetRequests(page),reads=await selectionReadFixture(page);
  await page.goto(origin+'/manager2/index.php?selection=11&collector_actor='+actor+'#conversation=11');await expect(page.locator('#conversationTitle')).toHaveText('Анна Морозова');
  await expect.poll(()=>new URL(page.url()).searchParams.has('selection')).toBe(false);expect(new URL(page.url()).searchParams.has('collector_actor')).toBe(false);
  if(actor===7){
    await expect(page.locator('#tourSelectionDialog')).toBeVisible();await expect(page.locator('#tsStatus')).toContainText('загружен');expect(reads).toHaveLength(1);expect(assets.slice().sort()).toEqual(['host','script','style']);
    await page.locator('#tsClose').click();await page.evaluate(()=>WorkspaceV2TourSelection.sync(WorkspaceV2.S.detail.conversation));await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();expect(reads).toHaveLength(1);
  }else{await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();expect(reads).toEqual([]);expect(assets).toEqual([])}
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 consumes non-travel and unknown collector hints without opening an editor',async({page})=>{
  const assets=selectionAssetRequests(page);await page.setViewportSize({width:390,height:900});
  const s=await setup(page,{selectionEditorEntry:'https://tours.anytoour.ru/editor.php',initialFixture:s=>s.setConversation(11,{request_kind:'device_repair'})}),reads=await selectionReadFixture(page);
  for(const kind of ['device_repair','general',undefined,'unexpected_profile']){
    s.setConversation(11,{request_kind:kind});await page.goto(origin+'/manager2/index.php?selection=11&collector_actor=7#conversation=11');
    await expect(page.locator('#conversationTitle')).toHaveText('Анна Морозова');await editorReady(page);
    await expect.poll(()=>new URL(page.url()).searchParams.has('selection')).toBe(false);expect(new URL(page.url()).searchParams.has('collector_actor')).toBe(false);
    await noTravelTools(page);
    s.setConversation(11,{request_kind:'travel'});expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
    await expect(page.locator('#tourSelectionOpen')).toHaveCount(1);await expect(page.locator('#tourSelectionDialog')).not.toBeVisible();
    expect(reads).toEqual([]);expect(assets).toEqual([]);
  }
  expect(s.sends).toEqual([]);expect(s.calls.filter(call=>/^set_|^create_|^save_|^reassign/.test(call.action||''))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});


// Check the first rendered viewport before Playwright can scroll a button into view.
async function exitInitiallyReachable(page){
  const geometry=await page.locator('#m2Logout').evaluate(el=>{
    const r=el.getBoundingClientRect(),dialog=el.closest('dialog');
    return {top:r.top,bottom:r.bottom,viewport:innerHeight,scroll:dialog.scrollTop,hit:document.elementFromPoint(r.left+r.width/2,r.top+r.height/2)===el};
  });
  expect(geometry.top).toBeGreaterThanOrEqual(0);expect(geometry.bottom).toBeLessThanOrEqual(geometry.viewport);
  expect(geometry.scroll).toBe(0);expect(geometry.hit).toBe(true);
}

test('Manager2 broadcasts only empty session invalidations to a sibling tab on logout and login',async({page,context})=>{
  const sibling=await context.newPage(),errors=[];
  sibling.on('pageerror',error=>errors.push(error.message));
  try{
    const url=origin+'/session-observer';
    await sibling.route('**/*',route=>route.request().url()===url
      ?route.fulfill({contentType:'text/html',body:'<!doctype html><title>Observer</title>'})
      :route.abort());
    await sibling.goto(url);
    await sibling.evaluate(()=>{
      const channel=new BroadcastChannel('anytour.manager.session.v1');
      window.signals={count:0,invalid:false};
      channel.onmessage=event=>{
        if(event.data!==null||event.origin!==location.origin)signals.invalid=true;
        signals.count++;
      };
      channel.onmessageerror=()=>{signals.invalid=true};
      addEventListener('pagehide',()=>channel.close(),{once:true});
    });
    const count=()=>sibling.evaluate(()=>window.signals.count);
    const s=await setup(page);
    await openAccount(page);
    expect(await count()).toBe(0);
    await Promise.all([page.waitForEvent('domcontentloaded'),page.locator('#m2Logout').click()]);
    await expect(page.locator('#managerAuthRecovery')).toBeVisible();
    await expect.poll(count,{message:'logout invalidates the sibling session'}).toBeGreaterThan(0);
    await page.locator('#managerAuthLogin').fill('synthetic-login');
    await page.locator('#managerAuthPassword').fill('synthetic-password');
    const beforeLogin=await count();
    await page.locator('#managerAuthSubmit').click();
    await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);
    await expect.poll(count,{message:'login invalidates the sibling session'}).toBeGreaterThan(beforeLogin);
    expect(await sibling.evaluate(()=>window.signals.invalid)).toBe(false);
    expect(s.calls.filter(c=>['logout','login'].includes(c.action)).map(c=>c.action)).toEqual(['logout','login']);
    expect(s.sends).toEqual([]);
    expect(s.unexpected).toEqual([]);
    expect([...errors,...s.errors]).toEqual([]);
  }finally{
    if(!sibling.isClosed())await sibling.close();
  }
});

for(const height of [900,420])for(const width of [390,430,768,1440])test('Manager2 account logout ends the session and clears the previous reply at '+width+(height===420?' short':''),async({page,browserName})=>{
  await page.setViewportSize({width,height});const s=await setup(page);await openLead(page);
  await page.locator('#replyText').fill('Личный неотправленный черновик');
  if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()))await page.locator('#mobileBack').click();
  await openAccount(page);
  await expect(page.getByRole('button',{name:'Выйти',exact:true})).toBeVisible();
  await exitInitiallyReachable(page);
  expect((await page.locator('#m2Logout').boundingBox()).height).toBeGreaterThanOrEqual(44);
  await noOverflow(page);await capture(page,browserName,width,'account-logout'+(height===420?'-short':'' ));
  await page.evaluate(()=>history.replaceState(history.state,'',location.pathname+location.search+'#conversation=11'));
  await Promise.all([page.waitForEvent('domcontentloaded'),page.locator('#m2Logout').click()]);
  await expect(page.locator('#managerAuthRecovery')).toBeVisible();
  expect(new URL(page.url()).hash).toBe('');
  await expect(page.locator('#managerAuthMessage')).not.toContainText('истекла');
  await expect(page.locator('#replyText')).toHaveValue('');
  expect(await page.evaluate(()=>({manager:WorkspaceV2.S.manager,current:WorkspaceV2.S.current}))).toEqual({manager:null,current:0});
  await capture(page,browserName,width,'logged-out'+(height===420?'-short':'' ));
  await page.locator('#managerAuthLogin').fill('synthetic-login');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();
  await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);
  expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(0);await expect(page.locator('#replyText')).toHaveValue('');
  expect(s.calls.filter(c=>c.action==='logout')).toEqual([{path:'/manager/api.php',action:'logout',csrf:'synthetic-csrf'}]);
  expect(s.calls.filter(c=>['send','set_working','take','release','close','reopen'].includes(c.action))).toEqual([]);
  expect(s.manager.is_working).toBe(true);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const height of [900,420])test('Manager2 account logout keeps an unconfirmed result retryable without claiming success'+(height===420?' short':''),async({page})=>{
  await page.setViewportSize({width:390,height});const s=await setup(page);
  let release;const pending=new Promise(resolve=>{release=resolve});s.setLogoutHandler(()=>pending);
  await openAccount(page);await page.locator('#m2Logout').click();
  await expect(page.locator('#m2Logout')).toBeDisabled();await expect(page.locator('#managerAuthSubmit')).toBeDisabled();
  await page.locator('#m2Logout').evaluate(el=>el.click());expect(s.calls.filter(c=>c.action==='logout')).toHaveLength(1);
  release({abort:true,endSession:true});
  await expect(page.locator('#m2LogoutError')).toContainText('Не удалось подтвердить выход');await expect(page.locator('#m2Logout')).toBeEnabled();
  await exitInitiallyReachable(page);
  const error=await page.locator('#m2LogoutError').boundingBox();expect(error.y).toBeGreaterThanOrEqual(0);expect(error.y+error.height).toBeLessThanOrEqual(height);
  await Promise.all([page.waitForEvent('domcontentloaded'),page.locator('#m2Logout').click()]);
  await expect(page.locator('#managerAuthRecovery')).toBeVisible();expect(s.calls.filter(c=>c.action==='logout')).toHaveLength(2);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

async function readyBeforeMetadata(page,state,action){
  await expect.poll(()=>state.metadataPending()).toBe(1);
  expect(state.calls.filter(call=>call.path==='/manager/pipeline-api.php'&&call.action===action)).toHaveLength(1);
  await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);
  await expect(page.locator('#inboxList')).toHaveAttribute('aria-busy','false');
  expect(state.metadataPending()).toBe(1);
  await openLead(page,11);
  await expect(page.locator('#composer')).toBeVisible();await expect(page.locator('#replyText')).toBeEnabled();
  await expect(page.locator('#sendReply')).toBeEnabled();
  expect(state.metadataPending()).toBe(1);
  expect(state.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail')).toHaveLength(1);
}

for(const width of [390,1440])test('Manager2 saved tour choice stays in the client card at '+width,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});
  const tourChoices={offers:[{offer_id:501,delivered_at:'2026-10-21 12:00:00',liked_at:'2026-10-21 12:01:00',snapshot:{
    hotel:'Семейный отель у моря',departure:'Москва',date_from:'2026-11-03',date_to:'2026-11-10',nights:7,adults:2,child_ages:[5,5],
    room:'Семейный номер с видом на море',meal:'Всё включено',flights:['ZF 123 · 10:00','ZF 124 · 12:00'],amount:'185000.50',currency:'RUB',price_basis:'party',is_demo:true,price_verified:false,
    rationale:'Песчаный пляж',compromise:'До моря 400 м'}}],limited:true};
  const s=await setup(page);await openLead(page);await expect(page.locator('#leadCard .leadHero')).toHaveCount(1);
  await expect(page.locator('#leadCard [data-tour-choices]')).toHaveCount(0);
  s.setTourChoices(tourChoices);expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);await showCard(page);
  const choices=page.locator('#leadCard [data-tour-choices]');await expect(choices).toBeVisible();
  await choices.locator('summary').click();
  await expect(choices.locator('summary .leadReadonly')).toHaveText('Демо · ');
  await expect(choices.locator('.leadDetailsBody > .leadReadonly')).toBeVisible();await expect(choices.locator('.leadDetailsBody > .leadReadonly')).toHaveText('Демонстрационный вариант');
  await expect(choices.locator('.leadDetailsBody > .leadPanelHint')).toBeVisible();await expect(choices.locator(':scope > .leadPanelHint')).toBeVisible();
  for(const value of ['185 000,50 ₽ за всех','03.11.2026 — 10.11.2026','Возраст детей: 5, 5','Семейный номер с видом на море','Всё включено','ZF 123 · 10:00','актуальность и наличие нужно проверить'])await expect(choices).toContainText(value);
  await expect(page.locator('#messages [data-tour-choices]')).toHaveCount(0);
  await choices.scrollIntoViewIfNeeded();await capture(page,browserName,width,'tour-choice');
  const size=await choices.evaluate(el=>({client:el.clientWidth,scroll:el.scrollWidth,overflow:[...el.querySelectorAll('*')].filter(child=>child.clientWidth>0&&child.scrollWidth>child.clientWidth+1).map(child=>({tag:child.tagName,class:child.className,client:child.clientWidth,scroll:child.scrollWidth})).slice(0,12)}));
  expect(size.client).toBeGreaterThan(0);expect(size.scroll,JSON.stringify(size)).toBeLessThanOrEqual(size.client+1);await noOverflow(page);
  await showChat(page);expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);await showCard(page);
  await expect(choices.locator('details')).toHaveAttribute('open','');await expect(choices.locator('.leadDetailsBody > .leadReadonly')).toBeVisible();
  await choices.scrollIntoViewIfNeeded();await noOverflow(page);await capture(page,browserName,width,'tour-choice');
  await showChat(page);await openLead(page,12);await showCard(page);await expect(page.locator('#leadCard [data-tour-choices]')).toHaveCount(0);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const viewport of [{width:390,height:900},{width:430,height:900},{width:768,height:900},{width:1440,height:900},{width:390,height:420}]){
  for(const action of ['catalog','filter_options'])test(`Manager2 startup metadata ${action} does not hold reply readiness at ${viewport.width}x${viewport.height}`,async({page,browserName})=>{
    await page.setViewportSize(viewport);
    const s=await setup(page,{holdMetadata:action,waitForInbox:false});await readyBeforeMetadata(page,s,action);
    if(action==='catalog')await expect(page.locator('#leadStage')).toHaveCount(0);
    const note='Ручная заметка до загрузки фильтров';
    if(action==='filter_options'){
      await expect(page.locator('#leadStage option')).toHaveCount(stages.length);
      await expect(page.locator('#leadStage')).toHaveValue('working');
      await showCard(page);
      const saleDetails=page.locator('#leadCard .m2SaleDetails');
      if(await saleDetails.getAttribute('open')===null)await saleDetails.locator(':scope > summary').click();
      await expect(saleDetails).toHaveAttribute('open','');await page.locator('#leadOutcomeNote').fill(note);
      expect(s.metadataPending()).toBe(1);await noOverflow(page);
      await capture(page,browserName,viewport.width,'card-before-filters-'+viewport.height);await showChat(page);
    }
    const draft='Черновик до загрузки справочника';await page.locator('#replyText').fill(draft);
    await page.locator('#replyFile').setInputFiles({name:'held-metadata.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic attachment, never uploaded or sent')});
    await expect(page.locator('#mediaSelection')).toContainText('held-metadata.txt');
    const attachment=await settledMediaSelectionText(page);
    await page.locator('#replyText').focus();await expect(page.locator('#replyText')).toBeFocused();
    const before={lists:s.calls.filter(call=>call.action==='list').length,details:s.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail').length};
    expect(before.lists).toBe(1);expect(s.metadataPending()).toBe(1);
    await s.releaseMetadata();
    await expect.poll(()=>page.evaluate(held=>held==='catalog'?WorkspaceV2.S.pipeline.stages.length>0:WorkspaceV2.S.filterOptionsReady,action)).toBe(true);
    if(action==='catalog'){
      await expect(page.locator('#leadStage option')).toHaveCount(stages.length);await expect(page.locator('#leadStage')).toHaveValue('working');
      await expect(page.locator('#leadTags input[value="1"]')).toHaveCount(1);
      await expect(page.locator('#leadOutcome option')).toHaveCount(3);await expect(page.locator('#leadOutcome')).toHaveValue('open');
    }
    await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toHaveText(attachment);
    if(action==='filter_options')await expect(page.locator('#leadOutcomeNote')).toHaveValue(note);
    await expect(page.locator('#replyText')).toBeFocused();await expect(page.locator('#replyText')).toBeEnabled();
    expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);
    expect(s.calls.filter(call=>call.action==='list')).toHaveLength(before.lists);
    expect(s.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail')).toHaveLength(before.details);
    expect(s.calls.filter(call=>call.path==='/manager/pipeline-api.php'&&call.action===action)).toHaveLength(1);
    expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);await noOverflow(page);
  });
}

for(const action of ['catalog','filter_options'])for(const status of [500,401])test(`Manager2 startup metadata ${action} late ${status} preserves canonical recovery`,async({page})=>{
  await page.setViewportSize({width:390,height:900});
  const s=await setup(page,{holdMetadata:action,waitForInbox:false});await readyBeforeMetadata(page,s,action);
  const draft='Точный черновик при ошибке справочника';await page.locator('#replyText').fill(draft);
  await page.locator('#replyFile').setInputFiles({name:'metadata-failure.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic attachment, never uploaded or sent')});
  await expect(page.locator('#mediaSelection')).toContainText('metadata-failure.txt');
  const attachment=await settledMediaSelectionText(page);await page.locator('#replyText').focus();
  const lists=s.calls.filter(call=>call.action==='list').length;await s.releaseMetadata(status);
  if(status===401){
    await expect(page.locator('#managerAuthRecovery')).toBeVisible();await expect(page.locator('#composer')).not.toBeVisible();
    expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(true);
  }else{
    // Let the received JSON and the next rendered frames settle; no retry or
    // new metadata request is introduced by this failure control.
    await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
    await expect(page.locator('#managerAuthRecovery')).not.toBeVisible();await expect(page.locator('#composer')).toBeVisible();
    await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toBeFocused();
  }
  await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toHaveText(attachment);
  expect(s.calls.filter(call=>call.action==='list')).toHaveLength(lists);
  expect(s.calls.filter(call=>call.path==='/manager/pipeline-api.php'&&call.action===action)).toHaveLength(1);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const stale of [false,true])test(`Manager2 startup metadata reconciles ${stale?'stale':'valid'} saved criteria once without reopening the reply`,async({page})=>{
  await page.setViewportSize({width:390,height:900});
  const savedFilters={project:'*',source:0,manager:'',stage:stale?'removed-stage':'working',tag:stale?999:1,outcome:stale?'obsolete':'open',task:'',search:''};
  const s=await setup(page,{holdMetadata:'catalog',waitForInbox:false,savedFilters});await readyBeforeMetadata(page,s,'catalog');
  const initial=s.calls.find(call=>call.action==='list');
  expect(initial).toMatchObject({lead_stage_key:savedFilters.stage,lead_tag_id:savedFilters.tag,lead_outcome:savedFilters.outcome});
  const draft='Ответ остаётся при сверке сохранённых условий';await page.locator('#replyText').fill(draft);
  await page.locator('#replyFile').setInputFiles({name:'saved-criteria.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic file, never uploaded or sent')});
  await expect(page.locator('#mediaSelection')).toContainText('saved-criteria.txt');
  const attachment=await settledMediaSelectionText(page);await page.locator('#replyText').focus();
  expect(s.calls.filter(call=>call.action==='list')).toHaveLength(1);expect(s.metadataPending()).toBe(1);
  await s.releaseMetadata();
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.pipeline.stages.length)).toBe(stages.length);
  await expect.poll(()=>s.calls.filter(call=>call.action==='list').length).toBe(stale?2:1);
  if(stale){
    expect(s.calls.filter(call=>call.action==='list').at(-1)).toMatchObject({lead_stage_key:'',lead_tag_id:0,lead_outcome:''});
    await expect(page.locator('#inboxList')).toHaveAttribute('aria-busy','false');
  }
  expect(await page.evaluate(()=>({stage:WorkspaceV2.S.leadStageFilter,tag:WorkspaceV2.S.leadTagFilter,outcome:WorkspaceV2.S.leadOutcomeFilter}))).toEqual(stale?{stage:'',tag:0,outcome:''}:{stage:'working',tag:1,outcome:'open'});
  await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toHaveText(attachment);
  await expect(page.locator('#replyText')).toBeFocused();await expect(page.locator('#replyText')).toBeEnabled();
  expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);
  expect(s.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail')).toHaveLength(1);
  expect(s.calls.filter(call=>call.path==='/manager/pipeline-api.php'&&call.action==='catalog')).toHaveLength(1);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 startup metadata preserves a blurred search draft until its debounce commits',async({page})=>{
  await page.setViewportSize({width:1440,height:900});
  await page.clock.install({time:new Date('2026-10-15T23:59:59Z')});
  await page.clock.pauseAt(new Date('2026-10-16T00:00:00Z'));
  const s=await setup(page,{holdMetadata:'catalog',waitForInbox:false});await readyBeforeMetadata(page,s,'catalog');
  const draft='Ответ текущему клиенту остаётся на месте';await page.locator('#replyText').fill(draft);
  await page.getByRole('button',{name:'Поиск диалогов',exact:true}).click();
  const search=page.locator('#leadSearch'),query='Новое условие до окончания загрузки';await search.fill(query);
  await page.locator('#replyText').focus();await expect(search).not.toBeFocused();
  expect(s.calls.filter(call=>call.action==='list')).toHaveLength(1);
  await s.releaseMetadata();await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.pipeline.stages.length)).toBe(stages.length);
  await expect(search).toHaveValue(query);expect(s.calls.filter(call=>call.action==='list')).toHaveLength(1);
  await page.clock.runFor(250);
  await expect.poll(()=>s.calls.filter(call=>call.action==='list').length).toBe(2);
  await expect(page.locator('#inboxList')).toHaveAttribute('aria-busy','false');
  expect(s.calls.filter(call=>call.action==='list').at(-1)).toMatchObject({search:query});
  await expect(search).toHaveValue(query);await expect(page.locator('#replyText')).toHaveValue(draft);
  await expect(page.locator('#replyText')).toBeFocused();expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);
  expect(s.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail')).toHaveLength(1);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const width of [390,430,768,1440])test.describe('Manager2 '+width,()=>{
  test.use({viewport:{width,height:900}});
  test('navigation loads once, keeps drafts and filters coherent, and actions stay readable',async({page,browserName})=>{
    const s=await setup(page);await openLead(page);await page.locator('#replyText').fill('Черновик сохранён при навигации');
    const [chooser]=await Promise.all([page.waitForEvent('filechooser'),page.getByRole('button',{name:'Прикрепить файл',exact:true}).press('Enter')]);
    await chooser.setFiles({name:'synthetic.txt',mimeType:'text/plain',buffer:Buffer.from('Local fixture only')});
    if(width<=1100)await page.locator('#mobileBack').click();
    for(const target of ['sales','archive','sales','tasks','sales','dialogues']){
      const before=s.calls.filter(c=>c.action==='list').length;
      await chooseNavigation(page,target);
      await expect.poll(()=>s.calls.filter(c=>c.action==='list').length).toBe(before+1);
      await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-m2-section',target);
      await expect(page.locator('#inboxList')).toHaveAttribute('aria-busy','false');
      expect(s.calls.filter(c=>c.action==='list').length).toBe(before+1);
      if(target==='archive')expect(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('anytour.manager.workspace.filters.v1')).task)).toBe('');
      await noOverflow(page);
    }
    await chooseNavigation(page,'archive');if(!await page.locator('#filtersPanel').isVisible())await page.locator('#filtersToggle').click();await expect(page.locator('#filtersPanel')).toBeVisible();await page.locator('#leadTaskFilter').selectOption('today');
    await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-m2-section','dialogues');await expect(page.locator('.inboxHead .brand')).toHaveText('Диалоги');
    await page.locator('[data-m2-nav=tasks]').click();await expect(page.locator('#assistantTitle')).toHaveText('Мой план');await expect(page.locator('#assistantList [data-assistant-client]')).toHaveCount(2);
    await page.reload();await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);expect(await page.evaluate(()=>WorkspaceV2.S.leadTaskFilter)).toBe('today');
    await openLead(page);await expect(page.locator('#replyText')).toHaveValue('Черновик сохранён при навигации');
    const quick=page.locator('.quickReplies button').first();await page.locator('#replyText').evaluate(el=>el.blur());await expect(quick).toBeVisible();const box=await quick.boundingBox(),parent=await page.locator('.quickReplies').boundingBox();expect(box.y+box.height).toBeLessThanOrEqual(parent.y+parent.height+1);
    expect(await page.locator('.leadTitle').first().evaluate(el=>parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThanOrEqual(14);
    await capture(page,browserName,width,'readable-navigation');expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  });
  test('compact header keeps native tools, visible return focus and transcript capacity',async({page,browserName})=>{
    const s=await setup(page);await openLead(page);
    const menu=page.locator('.m2ConversationMenu'),search=page.locator('#conversationSearchOpen'),next=page.locator('#nextWaitingConversation');
    await expect(page.locator('#conversationAvatar')).toBeVisible();
    await expect(page.locator('#conversationState')).not.toBeVisible();await expect(page.locator('#conversationMeta')).not.toBeVisible();
    expect((await page.locator('.conversationHead').boundingBox()).height).toBeLessThanOrEqual(63);
    await expect(menu).not.toHaveAttribute('open');await expect(search).not.toBeVisible();await expect(next).not.toBeVisible();
    expect(await page.locator('#messages').evaluate(el=>el.clientHeight)).toBeGreaterThanOrEqual(500);
    await page.evaluate(()=>{window.fixtureNativeConversationTools=['conversationSearchOpen'].map(id=>document.getElementById(id))});
    await page.locator('#replyText').fill('Черновик Анны для проверки компактного кабинета');
    await page.locator('#replyFile').setInputFiles({name:'compact-Anna.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic file, never sent')});
    const file=await settledMediaSelectionText(page);
    await menu.locator('summary').press('Enter');await expect(search).toBeVisible();await expect(next).toHaveCount(0);
    await search.click();await expect(menu).not.toHaveAttribute('open');await expect(page.locator('#conversationSearchInput')).toBeFocused();
    await page.locator('#conversationSearchInput').fill('у моря');await page.locator('#conversationSearchInput').press('Escape');
    await expect(search).toBeFocused();await expect(search).toBeVisible();await expect(menu).toHaveAttribute('open');
    await menu.locator('summary').press('Escape');await expect(menu.locator('summary')).toBeFocused();
    await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible());await openLead(page,12);await openLead(page,11);
    expect(await page.evaluate(()=>fixtureNativeConversationTools.every(el=>document.getElementById(el.id)===el&&el.isConnected))).toBe(true);
    await expect(search).toHaveCount(1);await expect(next).toHaveCount(0);
    await expect(page.locator('#replyText')).toHaveValue('Черновик Анны для проверки компактного кабинета');await expect(page.locator('#mediaSelection')).toHaveText(file);
    await page.evaluate(()=>WorkspaceV2Conversation.renderHeader({...WorkspaceV2.S.detail.conversation,display_name:'Анна · семейный отдых в Турции на октябрь · длинное рабочее имя клиента'}));
    const title=await page.locator('#conversationTitle').boundingBox(),head=await page.locator('.conversationHead').boundingBox(),toggle=await menu.locator('summary').boundingBox();
    expect(title.height).toBeGreaterThanOrEqual(36);expect(title.height).toBeLessThanOrEqual(width<=740?64:40);expect(toggle.x+toggle.width).toBeLessThanOrEqual(head.x+head.width+1);await noOverflow(page);
    await page.setViewportSize({width,height:420});await page.locator('#replyText').fill(Array.from({length:8},(_,i)=>'Строка '+i+' — уточняем отдых').join('\n'));
    await noOverflow(page);expect(await page.locator('#messages').evaluate(el=>el.clientHeight)).toBeGreaterThanOrEqual(40);
    for(const id of ['replyText','sendReply']){const box=await page.locator('#'+id).boundingBox();expect(box.y).toBeGreaterThanOrEqual(0);expect(box.y+box.height).toBeLessThanOrEqual(421)}
    await menu.locator('summary').click();await search.click();await expect(page.locator('#conversationSearchInput')).toBeFocused();
    expect(await page.locator('#messages').evaluate(el=>el.clientHeight)).toBeGreaterThanOrEqual(40);
    await page.locator('#conversationSearchInput').press('Escape');await expect(search).toBeFocused();await expect(search).toBeVisible();
    await menu.locator('summary').press('Escape');await capture(page,browserName,width,'compact-header-short');
    await page.setViewportSize({width,height:900});await showCard(page);
    const service=page.locator('.leadDetails').filter({has:page.locator('summary',{hasText:'Источник и служебная информация'})});await expect(service).not.toHaveAttribute('open');await service.locator('summary').click();await expect(service).toContainText('Мария');await expect(service).toContainText('TG · реклама');
    expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  });
  test('typed service events stay separate from literal customer messages',async({page,browserName})=>{
    const s=await setup(page,{serviceEvents:true});await openLead(page);
    const event=page.locator('[data-scroll-message-key="36"]'),literal=page.locator('[data-scroll-message-key="37"]');
    await expect(event).toHaveClass('msg serviceAction');await expect(event.locator('.msgBody')).toHaveText('Клиент запросил менеджера после подбора туров');await expect(literal).toHaveClass('msg customer');await expect(literal.locator('.msgBody')).toHaveText('manager_after_tours');
    await event.locator('summary').click();await expect(event.locator('code')).toHaveText('manager_after_tours');await readable(page,'.serviceAction .msgBody');await noOverflow(page);await capture(page,browserName,width,'service-events');expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  });
  test('actual shell boots, preserves canonical paths, compact client card and responsive navigation',async({page,browserName})=>{
    const s=await setup(page);await expect(page).toHaveURL(origin+'/manager2/?qa=1');
    await noOverflow(page);await capture(page,browserName,width,'inbox');
    expect(await page.evaluate(()=>fixtureWorkers)).toEqual([{url:'/manager/sw.js',scope:'/manager/'}]);
    await openLead(page);if(width<=1100){const left=width<=740?0:64;await expect.poll(async()=>Math.abs((await page.locator('#conversationZone').boundingBox()).x-left)).toBeLessThanOrEqual(1);const box=await page.locator('#conversationZone').boundingBox();expect(box.x+box.width).toBeLessThanOrEqual(width+1);expect(box.width).toBeGreaterThanOrEqual(width-left-1)}await expect(page.locator('#composer')).toBeVisible();await readable(page,'.msg.manager .msgBody');await readable(page,'.msg.customer .msgBody');await readable(page,'.msg.manager .msgMeta');await readable(page,'.msg.customer .messageSender');expect(await page.locator('.m2NotificationDot').evaluate(el=>parseFloat(getComputedStyle(el).width))).toBeLessThanOrEqual(8);await noOverflow(page);await capture(page,browserName,width,'conversation');
    const gap=await page.locator('#messages').evaluate(el=>el.scrollHeight-el.clientHeight-el.scrollTop);expect(gap).toBeLessThanOrEqual(2);
    await showCard(page);await expect(page.locator('.m2Budget strong')).toHaveText('до 250 000 ₽');await readable(page,'.m2Budget strong');
    if(width<=1100){await expect(page.locator('#m2ClientName')).toHaveText('Анна Морозова');const box=await page.locator('#leadZone').boundingBox();expect(box.y).toBeGreaterThanOrEqual(0);expect(box.y+box.height).toBeLessThanOrEqual(901);}
    await expect(page.locator('.m2ExtraUrgency')).toHaveText('Ещё просроченных задач: 1');
    await expect(page.locator('.m2AllTasks')).not.toHaveAttribute('open');await expect(page.locator('[data-task-toggle="22"]')).not.toBeVisible();
    await page.locator('.m2AllTasks>summary').click();await expect(page.locator('[data-task-toggle="22"]')).toBeVisible();
    await page.locator('.m2AllTasks>summary').click();await capture(page,browserName,width,'client');await noOverflow(page);
    await showChat(page);await page.locator('#replyText').fill('Черновик для Анны');await openLead(page,12);await page.locator('#replyText').fill('Для Алексея');await openLead(page,11);await expect(page.locator('#replyText')).toHaveValue('Черновик для Анны');
    await page.locator('#sendReply').click();await expect(page.locator('#replyStatus')).toHaveText('Отправлено');expect(s.sends).toHaveLength(1);expect(s.sends[0]).toMatchObject({conversation_id:11,text:'Черновик для Анны',csrf:'synthetic-csrf'});
    await page.getByLabel('Действия с диалогом',{exact:true}).press('Enter');await expect(page.getByRole('button',{name:'Закрыть обращение',exact:true})).toBeVisible();await page.getByLabel('Действия с диалогом',{exact:true}).press('Escape');await expect(page.getByRole('button',{name:'Закрыть обращение',exact:true})).not.toBeVisible();
    await noOverflow(page);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  });
  test('task mutations, keyboard-height composer, sales controls and notification dialog remain usable',withTransitionDiagnostics(async({page,browserName})=>{
    const s=await setup(page);await openLead(page);await showCard(page);
    await page.locator('.m2TaskCreate>summary').click();await page.locator('#leadTaskTitle').fill('Черновик задачи');
    await page.locator('.m2TaskCreate>summary').click();await expect(page.locator('.m2TaskCreate')).toHaveAttribute('open');
    await showChat(page);if(width<=1100)await page.locator('#mobileBack').click();await page.locator('#inboxList [data-conversation-id="12"] .m2RowOpen').click();
    await expect(page.locator('#leadTaskTitle')).toBeVisible();await expect(page.locator('#leadTaskTitle')).toHaveValue('Черновик задачи');await expect(page.locator('#conversationTitle')).toHaveText('Анна Морозова');
    await page.locator('.m2TaskCancel').click();await page.locator('.m2TaskCreate>summary').click();await page.locator('#leadTaskTitle').fill('Новая рабочая задача');await page.locator('#leadTaskDue').fill('2026-10-15T10:00');await page.locator('#leadTaskAdd').click();
    await expect.poll(()=>s.calls.filter(c=>c.action==='create_task').length).toBe(1);
    expect(s.calls.find(c=>c.action==='create_task')).toMatchObject({conversation_id:11,title:'Новая рабочая задача',due_at:'2026-10-15T07:00:00.000Z'});
    await expect(page.locator('.m2AllTasks>summary')).toHaveText('Все задачи · 4');
    await page.locator('[data-task-toggle="21"]').check();await expect.poll(()=>s.tasks[0].status).toBe('done');
    await showChat(page);await page.locator('#replyText').fill('Длинный ответ\nВторая строка\nТретья строка');await page.setViewportSize({width,height:420});
    await noOverflow(page);const send=await page.locator('#sendReply').boundingBox();expect(send.y+send.height).toBeLessThanOrEqual(421);await page.setViewportSize({width,height:900});
    if(width<=1100)await page.locator('#mobileBack').click();
    await page.locator('[data-m2-nav=sales]').click();await expect(page.locator('.kanbanCard')).toHaveCount(2);await expect(page.locator('.m2BoardActions')).toHaveCount(2);await noOverflow(page);await capture(page,browserName,width,'sales');
    await page.locator('.m2BoardActions>summary').first().click();await expect(page.locator('.kanbanStageSelect').first()).toBeVisible();
    await page.locator('[data-m2-nav=tasks]').click();await expect(page.locator('#filtersPanel')).not.toBeVisible();await expect(page.locator('#assistantDialog')).toHaveClass(/assistantPlanView/);await expect(page.locator('[data-assistant-filter=actions]')).toBeVisible();
    await openAccount(page);await expect(page.locator('#m2Notifications')).toBeVisible();await expect(page.locator('#notificationStatus')).toBeVisible();await page.locator('[data-enable-push]').click();
    await expect(page.locator('#notificationStatus')).toHaveClass(/\bok\b/);await expect(page.locator('#notificationStatus')).toContainText('Уведомления включены');expect(s.calls.filter(c=>c.action==='subscribe')).toHaveLength(1);await capture(page,browserName,width,'notifications');
    await page.locator('#m2NotificationsClose').click();await accountFocusReturned(page);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  }));
});
for(const width of [390,430])for(const role of ['manager','admin'])test('Manager2 mobile primary navigation and More retain working role controls '+role+' '+width,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});const s=await setup(page,{role});
  const initialPages=page.context().pages().length,popups=[];page.on('popup',popup=>popups.push(popup.url()));
  const more=page.getByRole('button',{name:'Ещё',exact:true});await expect(more).toBeVisible();
  // The shared .error banner style must not turn the status dot into a badge
  // that covers the More glyph. Wait for the fixture's canonical health state.
  await expect(page.locator('#notificationStatus')).toHaveClass(/\bcritical\b/);
  const dot=page.locator('.m2MoreDot');await expect(dot).toHaveClass(/\berror\b/);
  const dotBounds=await dot.boundingBox();expect(dotBounds.width).toBeLessThanOrEqual(8);expect(dotBounds.height).toBeLessThanOrEqual(8);
  const panel=page.locator('#'+await more.getAttribute('aria-controls'));
  const geometry=await page.locator('.m2Rail').evaluate(rail=>{
    const visible=[...rail.querySelectorAll('[data-m2-nav],button[aria-controls]')].filter(el=>el.getClientRects().length),rect=rail.getBoundingClientRect();
    return {height:rect.height,items:visible.map(el=>{const r=el.getBoundingClientRect();return {section:el.dataset.m2Nav||'more',top:r.top,bottom:r.bottom,left:r.left,right:r.right,height:r.height}}),width:innerWidth,heightLimit:innerHeight};
  });
  expect(geometry.items.map(item=>item.section)).toEqual(['dialogues','tasks','sales','more']);
  expect(geometry.height).toBeLessThanOrEqual(64);
  for(const item of geometry.items){expect(item.top).toBeGreaterThanOrEqual(geometry.items[0].top-1);expect(item.bottom).toBeLessThanOrEqual(geometry.heightLimit+1);expect(item.left).toBeGreaterThanOrEqual(-1);expect(item.right).toBeLessThanOrEqual(width+1);expect(item.height).toBeGreaterThanOrEqual(44)}
  expect(Math.max(...geometry.items.map(item=>item.top))-Math.min(...geometry.items.map(item=>item.top))).toBeLessThanOrEqual(1);
  await page.evaluate(()=>{window.mobileCanonicalNav=['m2Analytics','m2NotificationButton'].map(id=>document.getElementById(id))});
  await more.click();await expect(panel).toBeVisible();await expect(more).toHaveAttribute('aria-expanded','true');
  await expect(panel.locator('[data-m2-nav=archive]')).toBeVisible();await expect(page.locator('#assistantOpen')).toHaveCount(0);await expect(panel.locator('#m2NotificationButton')).toBeVisible();
  if(role==='admin')await expect(panel.locator('#m2Analytics')).toBeVisible();else await expect(page.locator('#m2Analytics')).not.toBeVisible();
  await capture(page,browserName,width,'mobile-more-'+role);
  expect(await page.evaluate(()=>mobileCanonicalNav.every(el=>el===document.getElementById(el.id)&&el.isConnected))).toBe(true);
  await page.keyboard.press('Escape');await expect(panel).not.toBeVisible();await expect(more).toBeFocused();await expect.poll(()=>page.evaluate(()=>!!history.state?.workspaceV2Overlay)).toBe(false);
  await more.click();await expect(panel).toBeVisible();await expect.poll(()=>page.evaluate(()=>history.state?.workspaceV2Overlay?.id)).toBe('manager2-more');await page.goBack();await expect(panel).not.toBeVisible();await expect(more).toBeFocused();
  await more.click();await panel.locator('[data-m2-nav=archive]').click();await expect(panel).not.toBeVisible();await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-m2-section','archive');await expect(more).toBeFocused();
  await openAccount(page);await expect(page.locator('#m2Notifications')).toBeVisible();await expect(panel).not.toBeVisible();await page.locator('#m2NotificationsClose').click();await accountFocusReturned(page);
  await page.setViewportSize({width:1440,height:900});
  await expect(more).toBeVisible();await more.click();await expect(panel.locator('#m2NotificationButton')).toBeVisible();
  if(role==='admin')await expect(panel.locator('#m2Analytics')).toBeVisible();
  await page.locator('#m2MoreClose').click();expect(await page.evaluate(()=>mobileCanonicalNav.every(el=>el===document.getElementById(el.id)&&el.isConnected))).toBe(true);
  await page.setViewportSize({width,height:900});await more.click();await expect(panel).toBeVisible();await page.evaluate(()=>WorkspaceV2.showAuthRecovery());await expect(panel).not.toBeVisible();await expect(more).toBeDisabled();
  expect(page.context().pages()).toHaveLength(initialPages);expect(popups).toEqual([]);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
for(const width of [390,430])test('Manager2 My Plan orders actions and deadlines independently of Inbox '+width,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});const s=await setup(page);s.setInboxRow(11,{awaiting_manager_reply:1});s.setInboxRow(12,{next_task_title:'Позвонить по договорённости',next_task_due_state:'overdue',next_task_due_at_utc:'2026-10-13 09:00:00'});
  await openLead(page,11);await editorReady(page);
  const draft='Подготовлен ответ перед переходом в мой план';await page.locator('#replyText').fill(draft);
  await page.locator('#replyFile').setInputFiles({name:'plan-navigation.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic navigation fixture')});
  const media=await settledMediaSelectionText(page);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2Media.captureSelection()?.rows.length||0)).toBe(1);
  // The canonical picker clears its input; retain the actual selected File.
  await page.evaluate(()=>{window.mobilePlanProof={file:WorkspaceV2Media.captureSelection().rows[0].row.file,composer:document.getElementById('composer'),reply:document.getElementById('replyText'),input:document.getElementById('replyFile')};document.getElementById('replyText').blur()});
  expect(await page.evaluate(()=>mobilePlanProof.file instanceof File)).toBe(true);
  const plan=page.locator('.m2Rail > [data-m2-nav=tasks]');
  const checkConversationNavigation=async()=>{
    await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','conversation');await expect(plan).toBeVisible();await expect(plan).toBeEnabled();
    await editorGeometry(page);await expect.poll(()=>page.locator('#conversationZone').evaluate(el=>el.getAnimations().filter(animation=>animation.playState==='running').length)).toBe(0);
    const geometry=await plan.evaluate(el=>{
      const button=el.getBoundingClientRect(),rail=el.closest('.m2Rail').getBoundingClientRect(),composer=document.getElementById('composer').getBoundingClientRect(),messages=document.getElementById('messages').getBoundingClientRect(),hit=document.elementFromPoint(button.left+button.width/2,button.top+button.height/2);
      return {buttonHeight:button.height,buttonLeft:button.left,buttonRight:button.right,buttonTop:button.top,buttonBottom:button.bottom,railTop:rail.top,railBottom:rail.bottom,composerTop:composer.top,composerBottom:composer.bottom,messagesBottom:messages.bottom,width:innerWidth,height:innerHeight,hit:!!hit&&(hit===el||el.contains(hit))};
    });
    expect(geometry.hit,'My Plan is reachable directly from the conversation').toBe(true);expect(geometry.buttonHeight).toBeGreaterThanOrEqual(48);
    expect(geometry.buttonLeft).toBeGreaterThanOrEqual(0);expect(geometry.buttonRight).toBeLessThanOrEqual(geometry.width+1);
    expect(geometry.buttonTop).toBeGreaterThanOrEqual(geometry.railTop-1);expect(geometry.buttonBottom).toBeLessThanOrEqual(geometry.railBottom+1);expect(geometry.railBottom).toBeLessThanOrEqual(geometry.height+1);
    expect(geometry.composerBottom,'navigation leaves room for the composer').toBeLessThanOrEqual(geometry.railTop+1);expect(geometry.messagesBottom).toBeLessThanOrEqual(geometry.composerTop+1);
    await controlsInsideVisualViewport(page,['replyText','m2ReplyExpand','sendReply']);await noOverflow(page);
  };
  await checkConversationNavigation();
  const before=s.calls.filter(call=>call.path==='/manager/pipeline-api.php'&&call.action==='list').length;
  await plan.click();await expect(page.locator('#assistantList [data-assistant-client]')).toHaveCount(2);expect(s.calls.filter(call=>call.path==='/manager/pipeline-api.php'&&call.action==='list')).toHaveLength(before);await expect(page.locator('#filtersPanel')).not.toBeVisible();await expect(page.locator('#assistantTitle')).toHaveText('Мой план');
  const first=page.locator('[data-assistant-client="11"]'),second=page.locator('[data-assistant-client="12"]');await expect(first).toContainText('Разобрать сообщение клиента');await expect(second).toContainText('Позвонить по договорённости');await expect(second).toContainText('12:00');expect(await page.locator('[data-assistant-client]').evaluateAll(items=>items.map(item=>item.dataset.assistantClient))).toEqual(['11','12']);
  await page.locator('[data-assistant-filter=tasks]').click();await expect(first).toBeVisible();await expect(second).toBeVisible();await page.locator('[data-assistant-filter=waiting]').click();await expect(page.locator('[data-assistant-client]')).toHaveCount(0);await page.locator('[data-assistant-filter=actions]').click();await expect(first).toBeVisible();await capture(page,browserName,width,'my-plan-next-actions');await noOverflow(page);
  await page.locator('#assistantClose').click();await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-m2-section','dialogues');await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox');
  await openLead(page,11);await editorReady(page);await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toHaveText(media);
  expect(await page.evaluate(()=>({current:Number(WorkspaceV2.S.current),file:WorkspaceV2Media.captureSelection().rows[0].row.file===mobilePlanProof.file,composer:document.getElementById('composer')===mobilePlanProof.composer,reply:document.getElementById('replyText')===mobilePlanProof.reply,input:document.getElementById('replyFile')===mobilePlanProof.input}))).toEqual({current:11,file:true,composer:true,reply:true,input:true});
  await checkConversationNavigation();await capture(page,browserName,width,'my-plan-direct-return');
  expect(s.calls.filter(call=>['send','create_task','set_stage','set_outcome'].includes(call.action))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 anonymous entry uses the canonical login and does not expose another manager composer',async({page})=>{
  const s=await setup(page,{anonymous:true,otherOwner:true});await expect(page.locator('#managerAuthRecovery')).toBeVisible();
  await expect(page.locator('#managerAuthRecovery h2')).toHaveText('Вход для менеджера');await expect(page.locator('#managerAuthSubmit')).toHaveText('Войти');
  await page.locator('#managerAuthLogin').fill('synthetic-login');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);
  await openLead(page);await expect(page.locator('#composer')).not.toBeVisible();await expect(page.locator('#composerLocked')).toContainText('Людмила');expect(s.calls.find(c=>c.action==='login').path).toBe('/manager/api.php');expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 pending task creation protects the draft and Cancel until settlement',async({page})=>{
  await page.setViewportSize({width:390,height:900});const s=await setup(page,{holdCreate:true});await openLead(page);await showCard(page);await page.locator('.m2TaskCreate>summary').click();await page.locator('#leadTaskTitle').fill('Подтверждаемая задача A');await page.locator('#leadTaskAdd').click();
  await expect.poll(()=>s.calls.filter(c=>c.action==='create_task').length).toBe(1);await expect(page.locator('#leadTaskTitle')).toBeDisabled();await expect(page.locator('#leadTaskDue')).toBeDisabled();await expect(page.locator('.m2TaskCancel')).toBeDisabled();await expect(page.locator('#leadTaskAdd')).toBeDisabled();
  s.releaseCreate();await expect(page.locator('#leadTaskTitle')).toBeEnabled();await expect(page.locator('.m2TaskCancel')).toBeEnabled();await expect(page.locator('#leadTaskTitle')).toHaveValue('');await page.locator('#leadTaskTitle').fill('Новый черновик B');
  expect(await page.evaluate(()=>JSON.parse(sessionStorage.getItem('workspaceV2.taskDraft.7.11')).title)).toBe('Новый черновик B');expect(s.calls.filter(c=>c.action==='create_task')).toHaveLength(1);expect(s.errors).toEqual([]);expect(s.unexpected).toEqual([]);
});

for(const taskResult of ['success','rejected','unknown'])test('Manager2 task feedback remains truthful: '+taskResult,async({page,browserName})=>{
  await page.setViewportSize({width:390,height:900});const s=await setup(page,{taskResult});await openLead(page);await showCard(page);await page.locator('[data-task-toggle="21"]').click();
  const status=page.locator('[data-task-action-status]');await expect(status).toContainText(taskResult==='success'?'выполнена':taskResult==='rejected'?'Не удалось изменить состояние':'Не удалось подтвердить изменение');
  if(taskResult==='rejected')await expect(page.locator('[data-task-toggle="21"]')).not.toBeChecked();
  if(taskResult==='unknown')expect(await page.locator('[data-task-toggle="21"]').evaluate(el=>el.indeterminate)).toBe(true);
  await page.evaluate(()=>WorkspaceV2Tasks.render(document.getElementById('leadTasksBody'),{tasks:WorkspaceV2.S.detail.lead.tasks,canEdit:true,conversationId:WorkspaceV2.S.current}));await expect(status).toContainText(taskResult==='success'?'выполнена':taskResult==='rejected'?'Не удалось изменить состояние':'Не удалось подтвердить изменение');
  expect(s.calls.filter(c=>c.action==='set_task_completed')).toHaveLength(1);await noOverflow(page);await capture(page,browserName,390,'task-'+taskResult);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const width of [390,1440])test('Manager2 admin settings remain accessible at '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const s=await setup(page,{role:'admin'});
  await openAccount(page);
  await expect(page.locator('#adminLink')).toBeVisible();
  expect(await page.locator('#adminLink').evaluate(el=>new URL(el.getAttribute('href'),document.baseURI).pathname)).toBe('/manager2/admin.php');
  expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

const lifecycleMutations=s=>s.calls.filter(c=>c.path==='/manager/api.php'&&['take','release','close','reopen','send'].includes(c.action));
const lifecycleNotice=page=>page.locator('#conversationLifecycleStatus');
async function lifecycleAction(page,name){const button=page.getByRole('button',{name,exact:true});if(!await button.isVisible())await page.locator('#m2ConversationMenuToggle').click();await button.click()}
async function lifecycleDraft(page){
  await page.locator('#replyText').fill('Неотправленный ответ после отказа');
  await page.locator('#replyFile').setInputFiles({name:'lifecycle-draft.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic fixture, never uploaded')});
  await page.evaluate(()=>{window.lifecycleHeldFile=document.getElementById('replyFile').files[0];window.lifecycleHeldMessage=document.querySelector('#messages .msg');const reply=document.getElementById('replyText');reply.setSelectionRange(4,12)});
  await page.evaluate(()=>{window.lifecycleWheelEvidence=[];window.lifecycleWheelObserver=event=>{const box=document.getElementById('messages');window.lifecycleWheelEvidence.push({deltaY:event.deltaY,trusted:event.isTrusted,inMessages:box.contains(event.target),target:event.target.id||event.target.tagName,top:box.scrollTop,height:box.clientHeight,total:box.scrollHeight})};document.addEventListener('wheel',window.lifecycleWheelObserver,{passive:true,capture:true})});
  try{
    await page.locator('#messages').hover();await page.mouse.wheel(0,-1200);await expect.poll(()=>page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(false);
  }catch(error){
    console.log('lifecycleNativeWheel',JSON.stringify(await page.evaluate(()=>{const box=document.getElementById('messages'),rect=box.getBoundingClientRect();return{events:window.lifecycleWheelEvidence,top:box.scrollTop,height:box.clientHeight,total:box.scrollHeight,rect:{x:rect.x,y:rect.y,width:rect.width,height:rect.height},viewport:{width:innerWidth,height:innerHeight},following:WorkspaceV2Jump.isFollowingLatest()}})));
    throw error;
  }finally{await page.evaluate(()=>{document.removeEventListener('wheel',window.lifecycleWheelObserver,true);delete window.lifecycleWheelObserver;delete window.lifecycleWheelEvidence})}

}
async function retainedLifecycleDraft(page){
  await expect(page.locator('#replyText')).toHaveValue('Неотправленный ответ после отказа');await expect(page.locator('#mediaSelection')).toContainText('lifecycle-draft.txt');
  expect(await page.evaluate(()=>({file:document.getElementById('replyFile').files[0]===window.lifecycleHeldFile,message:document.querySelector('#messages .msg')===window.lifecycleHeldMessage,start:document.getElementById('replyText').selectionStart,end:document.getElementById('replyText').selectionEnd}))).toEqual({file:true,message:true,start:4,end:12});
}
for(const width of [390,430,768,1440])test('Manager2 lifecycle refusal and UNKNOWN preserve reply at '+width+'x420',async({page,browserName})=>{
  await page.setViewportSize({width,height:420});const s=await setup(page);await openLead(page);await lifecycleDraft(page);await capture(page,browserName,width,'lifecycle-before-action');
  s.setLifecycleHandler(async()=>({body:{ok:false,error:'not_owned',error_message:'Серверная причина'}}));s.setStateHandler(async()=>({body:{ok:false,error:'synthetic_read_failed'},status:500}));
  const reads=s.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail').length;
  await lifecycleAction(page,'Передать боту');
  await expect(page.locator('#conversationLoadStatus')).not.toContainText('Передаём диалог');await capture(page,browserName,width,'lifecycle-refused');
  await expect(lifecycleNotice(page)).toContainText('не назначен вам');await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#sendReply')).toBeDisabled();await retainedLifecycleDraft(page);
  expect(s.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail')).toHaveLength(reads);expect(s.calls.some(c=>c.action==='lifecycle_state')).toBe(false);
  await page.locator('#replyText').press('Control+Enter');expect(lifecycleMutations(s)).toHaveLength(1);
  await lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true}).click();await expect(lifecycleNotice(page)).toContainText('Не удалось проверить состояние');await expect(lifecycleNotice(page)).toContainText('не назначен вам');await retainedLifecycleDraft(page);
  s.setStateHandler(async()=>({body:{ok:true,conversation_state:{id:11,status:'manager',manager_id:7}}}));await lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true}).click();
  await expect(lifecycleNotice(page)).toBeHidden();await expect(page.locator('#sendReply')).toBeEnabled();await retainedLifecycleDraft(page);expect(s.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail')).toHaveLength(reads);
  s.setLifecycleHandler(async()=>({body:{ok:false,error:'closed'},status:500}));await lifecycleAction(page,'Закрыть обращение');await expect(lifecycleNotice(page)).toContainText('Результат действия не подтверждён');await expect(lifecycleNotice(page)).not.toContainText('уже закрыт');await retainedLifecycleDraft(page);await capture(page,browserName,width,'lifecycle-unknown');await noOverflow(page);
  const messageTop=await page.locator('#messages').evaluate(el=>el.scrollTop);await page.locator('#replyText').focus();
  await lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true}).click();await expect(lifecycleNotice(page)).toBeHidden();await retainedLifecycleDraft(page);expect(await page.locator('#messages').evaluate(el=>el.scrollTop)).toBe(messageTop);
  await expect(page.locator('#conversationLoadStatus')).toContainText('не подтверждение предыдущего действия');await capture(page,browserName,width,'lifecycle-checked');await noOverflow(page);
  expect(lifecycleMutations(s).map(c=>c.action)).toEqual(['release','close']);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
test('Manager2 lifecycle take/reopen use canonical current state without optimistic ownership',async({page,browserName})=>{
  await page.setViewportSize({width:430,height:900});const s=await setup(page);s.setConversation(11,{status:'waiting_manager',manager_id:null,manager_name:null});await openLead(page);
  s.setLifecycleHandler(async()=>({body:{ok:false,error:'closed'}}));s.setStateHandler(async()=>({body:{ok:true,conversation_state:{id:11,status:'closed',manager_id:8}}}));
  await page.getByRole('button',{name:'Взять',exact:true}).click();await expect(lifecycleNotice(page)).toContainText('уже закрыт');await expect(page.locator('#conversationState')).toContainText('Ждёт менеджера');
  await lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true}).click();await expect(page.locator('#conversationState')).toContainText('Диалог закрыт');await expect(page.locator('#composer')).toBeHidden();
  s.setLifecycleHandler(async()=>{s.setConversation(11,{status:'manager',manager_id:7,manager_name:'Мария'});return{body:{ok:true}}});await page.getByRole('button',{name:'Переоткрыть',exact:true}).click();await expect(page.locator('#composer')).toBeVisible();await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#conversationLoadStatus')).toContainText('Диалог снова в работе');
  await capture(page,browserName,430,'lifecycle-reopened');expect(lifecycleMutations(s).map(c=>c.action)).toEqual(['take','reopen']);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
test('Manager2 lifecycle native abort and state-read timeout remain explicit without replay',async({page})=>{
  await page.clock.install();await page.setViewportSize({width:390,height:420});const s=await setup(page);await openLead(page);await lifecycleDraft(page);
  let release;const held=new Promise(resolve=>{release=resolve});s.setLifecycleHandler(()=>held);
  await lifecycleAction(page,'Закрыть обращение');await expect.poll(()=>lifecycleMutations(s).length).toBe(1);await expect(page.locator('#replyText')).toBeDisabled();
  await page.clock.fastForward(20001);await expect(lifecycleNotice(page)).toContainText('Результат действия не подтверждён');await expect(page.locator('#replyText')).toBeEnabled();await retainedLifecycleDraft(page);release({abort:true});
  let releaseRead;const heldRead=new Promise(resolve=>{releaseRead=resolve});s.setStateHandler(()=>heldRead);await lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true}).click();await expect.poll(()=>s.calls.filter(c=>c.action==='lifecycle_state').length).toBe(1);
  await page.clock.fastForward(20001);await expect(lifecycleNotice(page)).toContainText('Не удалось проверить состояние');await expect(lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true})).toBeEnabled();await retainedLifecycleDraft(page);releaseRead({abort:true});
  s.setStateHandler(async()=>({body:{ok:true,conversation_state:{id:11,status:'manager',manager_id:7}}}));await lifecycleNotice(page).getByRole('button',{name:'Проверить состояние',exact:true}).click();await expect(page.locator('#sendReply')).toBeEnabled();expect(lifecycleMutations(s)).toHaveLength(1);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
test('Manager2 lifecycle late completion respects desktop navigation and mobile Back',async({page})=>{
  await page.setViewportSize({width:430,height:900});const s=await setup(page);await openLead(page,12);await page.locator('#replyText').fill('Сохранённый ответ второму клиенту');await page.locator('#replyFile').setInputFiles({name:'B.txt',mimeType:'text/plain',buffer:Buffer.from('B fixture')});await openLead(page,11);
  let release;const held=new Promise(resolve=>{release=resolve});s.setLifecycleHandler(()=>held);await lifecycleAction(page,'Закрыть обращение');await expect.poll(()=>lifecycleMutations(s).length).toBe(1);
  await page.locator('#mobileBack').click();await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox');await openLead(page,12);release({body:{ok:true}});await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue('Сохранённый ответ второму клиенту');await expect(page.locator('#mediaSelection')).toContainText('B.txt');await expect(page.locator('#conversationTitle')).toHaveText('Алексей Иванов');await expect(lifecycleNotice(page)).toHaveCount(0);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

const editorText=Array.from({length:12},(_,i)=>'Абзац '+(i+1)+'. Подобрали отдых у моря, уточните удобное время вылета.').join('\n');
function replyEditorAudio(){
  const size=8000*8,wav=Buffer.alloc(44+size,128);
  wav.write('RIFF');wav.writeUInt32LE(36+size,4);wav.write('WAVEfmt ',8);wav.writeUInt32LE(16,16);
  wav.writeUInt16LE(1,20);wav.writeUInt16LE(1,22);wav.writeUInt32LE(8000,24);wav.writeUInt32LE(8000,28);
  wav.writeUInt16LE(1,32);wav.writeUInt16LE(8,34);wav.write('data',36);wav.writeUInt32LE(size,40);
  return 'data:audio/wav;base64,'+wav.toString('base64');
}
async function editorReady(page){
  await expect(page.locator('#replyText')).toBeEnabled();
  await expect.poll(()=>page.evaluate(()=>!!WorkspaceV2.S.detail?.lead)).toBe(true);
  await expect(page.locator('.qrToolbarEmpty')).toHaveText('Добавьте свои быстрые ответы');
}
function holdConversationRead(state,owner,id){
  let release,entered=false;const pending=new Promise(resolve=>{release=resolve});
  const path=owner==='detail'?'/manager/api.php':'/manager/pipeline-api.php';
  state.setReadHandler((url,data)=>{if(!entered&&url===path&&data.conversation_id===id){entered=true;return pending}return null});
  return {entered:()=>entered,path,release:status=>release({status,body:{ok:false,error:status===401?'unauthorized':'synthetic_read_error'}})};
}
const conversationReads=state=>state.calls.filter(call=>call.action==='detail'&&['/manager/api.php','/manager/pipeline-api.php'].includes(call.path));
for(const viewport of [{width:390,height:900},{width:430,height:900},{width:768,height:900},{width:1440,height:900},{width:390,height:420}])for(const owner of ['detail','card','refresh']){
test(`Manager2 obsolete read owner ${owner} 401 preserves current reply ${viewport.width}x${viewport.height}`,async({page,browserName})=>{
  await page.setViewportSize(viewport);const state=await setup(page,{replyAudio:true});
  if(owner==='refresh')await openLead(page,11);
  const old=holdConversationRead(state,owner,11);
  if(owner==='refresh')await page.evaluate(()=>{void WorkspaceV2Conversation.refreshLeadData()});
  else await page.locator('#inboxList [data-conversation-id="11"] .m2RowOpen').click();
  await expect.poll(old.entered).toBe(true);
  if(owner==='card')await expect(page.locator('#conversationTitle')).toHaveText('Анна Морозова');
  await openLead(page,12);await editorReady(page);
  await page.locator('#replyText').fill('Ответ новому клиенту');
  // Observe the real File handed to the native preview, after the canonical
  // picker has cleared its input. An empty input is not File-identity proof.
  await page.evaluate(()=>{const create=URL.createObjectURL;window.readOwnerFiles=[];URL.createObjectURL=function(file){const url=create.call(this,file);readOwnerFiles.push({file,url});return url}});
  await page.locator('#replyFile').setInputFiles({name:'current-reply.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGOwbvr2HwAFYgKzn+LXXwAAAABJRU5ErkJggg==','base64')});
  expect(await page.evaluate(()=>readOwnerFiles.length===1&&readOwnerFiles[0].file instanceof File)).toBe(true);
  await expect.poll(()=>page.locator('#mediaSelection img').evaluate(img=>img.complete&&img.naturalWidth>0)).toBe(true);
  await editorGeometry(page);
  // Use the maintained history fixture's reading gesture and exact settled
  // position; native wheel momentum is not part of the read-owner contract.
  await page.locator('#messages').evaluate(box=>{box.dispatchEvent(new WheelEvent('wheel',{deltaY:-900,bubbles:true}));box.scrollTop=0});
  await expect.poll(()=>page.locator('#messages').evaluate(el=>el.scrollTop)).toBe(0);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(false);
  await page.locator('#messages audio').evaluate(async audio=>{audio.muted=true;audio.loop=true;await audio.play()});
  await page.locator('#replyText').evaluate(reply=>{
    reply.focus({preventScroll:true});reply.setSelectionRange(4,12,'backward');
    const box=document.querySelector('#messages'),anchor=[...box.children].find(row=>row.getBoundingClientRect().bottom>box.getBoundingClientRect().top+1);
    window.readOwnerProof={reply,form:document.querySelector('#composer'),input:document.querySelector('#replyFile'),file:readOwnerFiles[0].file,url:readOwnerFiles[0].url,preview:document.querySelector('#mediaSelection .mediaSelectedItem'),anchor,offset:anchor.getBoundingClientRect().top-box.getBoundingClientRect().top,audio:box.querySelector('audio'),audioTime:box.querySelector('audio').currentTime,generation:WorkspaceV2.S.authGeneration};
  });
  const reads=conversationReads(state).length;
  const response=page.waitForResponse(r=>new URL(r.url()).pathname===old.path&&r.status()===401);
  old.release(401);await (await response).finished();
  await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  // A direct assertion makes the retained baseline fail on the actual false
  // login; readiness/file/audio assertions below are never bypassed.
  expect(await page.evaluate(()=>({expired:WorkspaceV2.S.authExpired,current:WorkspaceV2.S.current,generation:WorkspaceV2.S.authGeneration===readOwnerProof.generation}))).toEqual({expired:false,current:12,generation:true});
  await expect(page.locator('#managerAuthRecovery')).not.toBeVisible();await expect(page.locator('#composer')).toBeVisible();
  await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#sendReply')).toBeEnabled();
  await expect(page.locator('#replyText')).toHaveValue('Ответ новому клиенту');await expect(page.locator('#mediaSelection')).toContainText('current-reply.png');
  const retained=await page.evaluate(()=>{const p=readOwnerProof,reply=document.querySelector('#replyText'),box=document.querySelector('#messages'),audio=box.querySelector('audio');return {reply:reply===p.reply,form:document.querySelector('#composer')===p.form,input:document.querySelector('#replyFile')===p.input,file:readOwnerFiles.length===1&&readOwnerFiles[0].file===p.file&&document.querySelector('#mediaSelection img')?.src===p.url,preview:document.querySelector('#mediaSelection .mediaSelectedItem')===p.preview,focus:document.activeElement===reply,selection:[reply.selectionStart,reply.selectionEnd,reply.selectionDirection],anchor:p.anchor.isConnected&&Math.abs(p.anchor.getBoundingClientRect().top-box.getBoundingClientRect().top-p.offset)<=2,audio:audio===p.audio,playing:!audio.paused,progress:audio.currentTime>=p.audioTime-.05}});
  expect(retained).toEqual({reply:true,form:true,input:true,file:true,preview:true,focus:true,selection:[4,12,'backward'],anchor:true,audio:true,playing:true,progress:true});
  expect(conversationReads(state)).toHaveLength(reads);
  await capture(page,browserName,viewport.width,`read-owner-${owner}-${viewport.height}`);await noOverflow(page);
  expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshLeadData())).toBe(true);
  expect(conversationReads(state)).toHaveLength(reads+1);
  await openLead(page,11);await openLead(page,12);
  await expect(page.locator('#replyText')).toHaveValue('Ответ новому клиенту');await expect(page.locator('#mediaSelection')).toContainText('current-reply.png');
  expect(state.sends).toEqual([]);expect(lifecycleMutations(state)).toEqual([]);expect(state.unexpected).toEqual([]);expect(state.errors).toEqual([]);
});
}
for(const owner of ['detail','card','refresh'])test(`Manager2 current read owner ${owner} 401 still requires same-account recovery`,async({page})=>{
  await page.setViewportSize({width:390,height:420});const state=await setup(page);await openLead(page,11);await editorReady(page);
  await page.locator('#replyText').fill('Сохранить при повторном входе');
  await page.locator('#replyFile').setInputFiles({name:'recovery.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic recovery file')});
  const current=holdConversationRead(state,owner,11);
  await page.evaluate(owner=>{if(owner==='refresh')void WorkspaceV2Conversation.refreshLeadData();else void WorkspaceV2Conversation.open(11,{preserveAttachment:true})},owner);
  await expect.poll(current.entered).toBe(true);current.release(401);
  await expect(page.locator('#managerAuthRecovery')).toBeVisible();await expect(page.locator('#composer')).not.toBeVisible();
  expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(true);
  state.setReadHandler(null);
  await page.locator('#managerAuthLogin').fill('synthetic');await page.locator('#managerAuthPassword').fill('synthetic-only');await page.locator('#managerAuthSubmit').click();
  await expect(page.locator('#managerAuthRecovery')).not.toBeVisible();await expect(page.locator('#replyText')).toBeEnabled();
  await expect(page.locator('#replyText')).toHaveValue('Сохранить при повторном входе');await expect(page.locator('#mediaSelection')).toContainText('recovery.txt');
  expect(state.sends).toEqual([]);expect(state.unexpected).toEqual([]);expect(state.errors).toEqual([]);
});
async function editorGeometry(page){
  // Read the settled layout, including intentional compact/full-width motion.
  // Two rendering frames flush the canonical input/ResizeObserver scheduling;
  // wait for actual transitions instead of a fixed animation timeout.
  await page.evaluate(()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve))));
  await expect.poll(()=>page.locator('#composer').evaluate(el=>el.getAnimations({subtree:true}).filter(animation=>['height','width','padding-bottom'].includes(animation.transitionProperty)&&animation.playState==='running').length)).toBe(0);
  return page.locator('#replyText').evaluate(el=>{
    const css=getComputedStyle(el),rect=el.getBoundingClientRect();
    // The conversation can still be sliding into view. Measure the field's
    // own alignment inside its surface, independently of that shared transform.
    const surface=el.closest('.composerSurface').getBoundingClientRect();
    return {height:rect.height,width:rect.width,left:rect.left,leftInSurface:rect.left-surface.left,lines:(rect.height-parseFloat(css.paddingTop)-parseFloat(css.paddingBottom)-parseFloat(css.borderTopWidth)-parseFloat(css.borderBottomWidth))/parseFloat(css.lineHeight)};
  });
}
async function controlsInsideVisualViewport(page,ids){
  const geometry=await page.evaluate(ids=>{
    const viewport=window.visualViewport,top=viewport?.offsetTop||0,left=viewport?.offsetLeft||0,bottom=top+(viewport?.height||innerHeight),right=left+(viewport?.width||innerWidth);
    return ids.map(id=>{const el=document.getElementById(id),rect=el.getBoundingClientRect(),hit=document.elementFromPoint(rect.left+rect.width/2,rect.top+rect.height/2);return {id,top:rect.top,bottom:rect.bottom,left:rect.left,right:rect.right,viewportTop:top,viewportBottom:bottom,viewportLeft:left,viewportRight:right,hit:!!hit&&(hit===el||el.contains(hit))}});
  },ids);
  for(const item of geometry){expect(item.top,item.id+' top in visible viewport').toBeGreaterThanOrEqual(item.viewportTop-1);expect(item.bottom,item.id+' bottom in visible viewport').toBeLessThanOrEqual(item.viewportBottom+1);expect(item.left,item.id+' left in visible viewport').toBeGreaterThanOrEqual(item.viewportLeft-1);expect(item.right,item.id+' right in visible viewport').toBeLessThanOrEqual(item.viewportRight+1);expect(item.hit,item.id+' is directly reachable without corrective scrolling').toBe(true)}
}
async function replyCaretInsideVisualViewport(page){
  const caret=await page.locator('#replyText').evaluate(el=>{
    const css=getComputedStyle(el),mirror=document.createElement('div'),marker=document.createElement('span');
    for(const key of ['fontFamily','fontSize','fontWeight','fontStyle','fontVariant','fontFeatureSettings','fontKerning','lineHeight','letterSpacing','wordSpacing','direction','textAlign','textTransform','textIndent','tabSize','paddingTop','paddingRight','paddingBottom','paddingLeft','borderTopWidth','borderRightWidth','borderBottomWidth','borderLeftWidth','borderStyle'])mirror.style[key]=css[key];
    Object.assign(mirror.style,{position:'absolute',left:'-10000px',top:'0',boxSizing:'border-box',width:(el.clientWidth+parseFloat(css.borderLeftWidth)+parseFloat(css.borderRightWidth))+'px',height:'auto',minHeight:'0',maxHeight:'none',whiteSpace:'pre-wrap',overflowWrap:'break-word',visibility:'hidden'});
    mirror.textContent=el.value.slice(0,el.selectionEnd);marker.textContent='\u200b';mirror.appendChild(marker);document.body.appendChild(mirror);
    const field=el.getBoundingClientRect(),base=mirror.getBoundingClientRect(),point=marker.getBoundingClientRect(),line=parseFloat(css.lineHeight),top=field.top+point.top-base.top-el.scrollTop;
    mirror.remove();const viewport=window.visualViewport,visibleTop=viewport?.offsetTop||0,visibleBottom=visibleTop+(viewport?.height||innerHeight);
    return {selection:el.selectionEnd,length:el.value.length,top,bottom:top+(point.height||line),fieldTop:field.top+parseFloat(css.borderTopWidth),fieldBottom:field.bottom-parseFloat(css.borderBottomWidth),visibleTop,visibleBottom};
  });
  expect(caret.selection).toBe(caret.length);expect(caret.top).toBeGreaterThanOrEqual(Math.max(caret.visibleTop,caret.fieldTop)-2);expect(caret.bottom).toBeLessThanOrEqual(Math.min(caret.visibleBottom,caret.fieldBottom)+2);
}
for(const width of [390,430])test('Manager2 six-line native caret survives reduced offset viewport and collapse '+width,async({page,browserName})=>{
  await page.setViewportSize({width,height:900});const s=await setup(page);await openLead(page);await editorReady(page);
  const reply=page.locator('#replyText'),dialog=page.locator('#m2ReplyEditor'),text=Array.from({length:6},(_,i)=>'Строка '+(i+1)+'. Уточняем отдых.').join('\n');
  await reply.fill(text);await editorGeometry(page);await reply.press('Control+End');await editorGeometry(page);
  const initial=await reply.evaluate(el=>{
    window.reducedViewportNativeProof={form:document.getElementById('composer'),reply:el,file:document.getElementById('replyFile'),selection:[el.selectionStart,el.selectionEnd,el.selectionDirection]};
    return {height:el.clientHeight,overflow:el.scrollHeight-el.clientHeight,scrollTop:el.scrollTop,selection:[el.selectionStart,el.selectionEnd],length:el.value.length};
  });
  // Start with the entire short, unwrapped draft visible. A previously scrolled
  // long draft would miss a resize that restores the old zero scroll position.
  expect(initial.overflow).toBeLessThanOrEqual(1);expect(initial.scrollTop).toBeLessThanOrEqual(1);expect(initial.selection).toEqual([initial.length,initial.length]);
  const nativeState=()=>page.evaluate(()=>{
    const proof=reducedViewportNativeProof,reply=document.getElementById('replyText');
    return {same:reply===proof.reply&&document.getElementById('composer')===proof.form&&document.getElementById('replyFile')===proof.file,selection:[reply.selectionStart,reply.selectionEnd,reply.selectionDirection],expected:proof.selection,text:reply.value,tailGap:reply.scrollHeight-reply.scrollTop-reply.clientHeight};
  });
  async function retainedVisibleTail(ids){
    await editorGeometry(page);await expect(reply).toBeFocused();await controlsInsideVisualViewport(page,ids);
    const state=await nativeState();expect(state.same).toBe(true);expect(state.selection).toEqual(state.expected);expect(state.text).toBe(text);
    // With a collapsed selection at value.length, the last native text row must
    // be within the textarea's own scrollport. No mirror or scrolling repairs it.
    expect(state.tailGap,'native end caret remains visible after resizing').toBeLessThanOrEqual(2);
  }
  try{
    // Synthetic visual-viewport geometry only; no physical keyboard claim.
    await page.evaluate(()=>{Object.defineProperty(visualViewport,'height',{configurable:true,value:360});Object.defineProperty(visualViewport,'offsetTop',{configurable:true,value:48});visualViewport.dispatchEvent(new Event('resize'));visualViewport.dispatchEvent(new Event('scroll'))});
    await expect.poll(()=>page.locator('#conversationZone').evaluate(el=>el.getBoundingClientRect().bottom)).toBeLessThanOrEqual(408);
    const reduced=await reply.evaluate(el=>({height:el.clientHeight,overflow:el.scrollHeight-el.clientHeight}));
    expect(reduced.height).toBeLessThan(initial.height);expect(reduced.overflow).toBeGreaterThan(2);
    await retainedVisibleTail(['replyText','m2ReplyExpand','sendReply']);await capture(page,browserName,width,'six-lines-reduced-inline');
    await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();await retainedVisibleTail(['replyText','sendReply','m2ReplyCollapse']);
    // Keep the reduced viewport active during collapse; closing the editor must
    // not restore the former full-height scroll state over the end caret.
    await page.locator('#m2ReplyCollapse').click();await expect(dialog).not.toBeVisible();await expect(reply).toBeFocused();
    await retainedVisibleTail(['replyText','m2ReplyExpand','sendReply']);await capture(page,browserName,width,'six-lines-reduced-collapsed');
  }finally{
    await page.evaluate(()=>{delete visualViewport.height;delete visualViewport.offsetTop;visualViewport.dispatchEvent(new Event('resize'));visualViewport.dispatchEvent(new Event('scroll'))});
  }
  await retainedVisibleTail(['replyText','m2ReplyExpand','sendReply']);
  expect(await reply.evaluate(el=>el.scrollHeight-el.clientHeight)).toBeLessThanOrEqual(1);
  expect(s.sends).toEqual([]);expect(s.calls.filter(call=>['send','send_media','set_working','take','release','close','reopen'].includes(call.action))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
test('Manager2 eight-line native caret stays visible through expanded viewport shrink and collapse 430x450',async({page,browserName})=>{
  await page.setViewportSize({width:430,height:844});const s=await setup(page);await openLead(page);await editorReady(page);
  const reply=page.locator('#replyText'),dialog=page.locator('#m2ReplyEditor'),text=Array.from({length:8},(_,i)=>'Строка '+(i+1)+': уточняем отдых у моря.').join('\n')+'!';
  expect(text.length).toBe(264);await reply.fill(text);await reply.press('Control+End');await editorGeometry(page);
  await reply.evaluate(el=>{window.expandedShrinkNativeProof={form:document.getElementById('composer'),reply:el,file:document.getElementById('replyFile'),selection:[el.selectionStart,el.selectionEnd,el.selectionDirection]}});
  async function retainedEnd(ids){
    await editorGeometry(page);await expect(reply).toBeFocused();await controlsInsideVisualViewport(page,ids);
    const state=await reply.evaluate(el=>{
      const proof=expandedShrinkNativeProof;
      return {same:el===proof.reply&&document.getElementById('composer')===proof.form&&document.getElementById('replyFile')===proof.file,text:el.value,selection:[el.selectionStart,el.selectionEnd,el.selectionDirection],expected:proof.selection,length:el.value.length,tailGap:el.scrollHeight-el.scrollTop-el.clientHeight};
    });
    expect(state.same).toBe(true);expect(state.text).toBe(text);expect(state.selection).toEqual(state.expected);expect(state.selection.slice(0,2)).toEqual([state.length,state.length]);
    expect(state.tailGap,'native end caret stays inside the textarea without correcting scroll').toBeLessThanOrEqual(2);
  }
  await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();await retainedEnd(['replyText','sendReply','m2ReplyCollapse']);
  const before=await reply.evaluate(el=>({height:el.clientHeight,overflow:el.scrollHeight-el.clientHeight,top:el.scrollTop}));
  expect(before.overflow).toBeLessThanOrEqual(1);expect(before.top).toBeLessThanOrEqual(1);
  try{
    // Reproduce the observed layout transition in the synthetic fixture. A
    // resized viewport is not evidence of a physical device keyboard.
    await page.setViewportSize({width:430,height:450});await editorGeometry(page);
    const reducedHeight=await reply.evaluate(el=>el.clientHeight);
    expect(reducedHeight).toBeLessThan(before.height);
    await retainedEnd(['replyText','sendReply','m2ReplyCollapse']);await capture(page,browserName,430,'eight-lines-expanded-450');
    // Keep the short viewport while collapsing; no Arrow keys, scroll writes or
    // scrollIntoView may rescue a hidden native caret after either resize.
    await page.locator('#m2ReplyCollapse').click();await expect(dialog).not.toBeVisible();
    await editorGeometry(page);expect(await reply.evaluate(el=>el.scrollHeight-el.clientHeight)).toBeGreaterThan(2);
    await retainedEnd(['replyText','m2ReplyExpand','sendReply']);await capture(page,browserName,430,'eight-lines-collapsed-450');
  }finally{await page.setViewportSize({width:430,height:844})}
  await retainedEnd(['replyText','m2ReplyExpand','sendReply']);
  expect(s.sends).toEqual([]);expect(s.calls.filter(call=>['send','send_media','set_working','take','release','close','reopen'].includes(call.action))).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
for(const viewport of [{width:390,height:900},{width:430,height:900},{width:768,height:900},{width:1440,height:900},{width:390,height:420}]){
test('Manager2 reply editor grows and preserves its native draft '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
  await page.setViewportSize(viewport);const s=await setup(page,{replyAudio:viewport.width===1440});await openLead(page);await editorReady(page);
  const reply=page.locator('#replyText'),dialog=page.locator('#m2ReplyEditor');
  const empty=await editorGeometry(page);await reply.focus();const focused=await editorGeometry(page);
  const narrow=viewport.width<=740;
  const stablePhoneWidth=geometry=>{expect(Math.abs(geometry.width-empty.width)).toBeLessThanOrEqual(1);expect(Math.abs(geometry.leftInSurface-empty.leftInSurface)).toBeLessThanOrEqual(1)};
  const compact=await page.evaluate(()=>{const text=document.querySelector('#replyText').getBoundingClientRect(),actions=document.querySelector('#composer .composerActions').getBoundingClientRect(),surface=document.querySelector('#composer .composerSurface').getBoundingClientRect();return {textRight:text.right,textBottom:text.bottom,textWidth:text.width,surfaceWidth:surface.width,actionsLeft:actions.left,actionsTop:actions.top,overlapY:text.bottom>actions.top&&text.top<actions.bottom}});
  if(narrow){expect(compact.actionsTop).toBeGreaterThanOrEqual(compact.textBottom-1);expect(compact.textWidth).toBeGreaterThan(compact.surfaceWidth*.9)}
  else{expect(compact.textRight).toBeLessThanOrEqual(compact.actionsLeft+1);expect(compact.overlapY).toBe(true)}
  await reply.fill('Здравствуйте!');const short=await editorGeometry(page);
  console.log(JSON.stringify({replyMinimum:browserName,width:viewport.width,height:viewport.height,empty,focused,short}));
  expect(empty.lines).toBeLessThanOrEqual(1.1);expect(focused.height).toBe(empty.height);expect(short.lines).toBeLessThanOrEqual(1.1);
  if(narrow){
    await reply.press('Enter');await expect(reply).toHaveValue('Здравствуйте!\n');const entered=await editorGeometry(page);
    stablePhoneWidth(entered);expect(entered.height).toBeGreaterThan(short.height+10);await controlsInsideVisualViewport(page,['replyText','m2ReplyExpand','sendReply']);
    await reply.press('Backspace');await expect(reply).toHaveValue('Здравствуйте!');
    let deleted;
    await expect.poll(async()=>{deleted=await editorGeometry(page);return deleted.height}).toBe(short.height);
    stablePhoneWidth(deleted);expect(deleted.height).toBe(short.height);await controlsInsideVisualViewport(page,['replyText','m2ReplyExpand','sendReply']);
  }
  await reply.fill('Первая строка\nВторая строка');const twoLines=await editorGeometry(page);expect(twoLines.height).toBeGreaterThan(short.height+10);
  // The recording showed a horizontal jump at the first Return. Phone width
  // must remain stable across focus, short text, newline and deletion.
  if(narrow)for(const geometry of [focused,short,twoLines])stablePhoneWidth(geometry);
  await reply.fill('');await editorGeometry(page);
  // Cross the native text edge by one glyph, without a newline. This
  // catches inherited grid/width rules that make the live field narrower than
  // its text measure and would hide the newly wrapped line inside one row.
  const wrappingText=await reply.evaluate(el=>{
    const css=getComputedStyle(el),canvas=document.createElement('canvas'),ctx=canvas.getContext('2d');ctx.font=css.font;
    const available=el.clientWidth-parseFloat(css.paddingLeft)-parseFloat(css.paddingRight);
    return 'i'.repeat(Math.ceil(available/ctx.measureText('i').width)+1);
  });
  await reply.fill(wrappingText);
  if(narrow){
    const wrapped=await editorGeometry(page);
    stablePhoneWidth(wrapped);expect(wrapped.height).toBeGreaterThan(short.height+10);await controlsInsideVisualViewport(page,['replyText','m2ReplyExpand','sendReply']);
  }else{
    // WebKit can report no running transition while the last width is still pending.
    await expect.poll(async()=>(await editorGeometry(page)).width,{timeout:1500}).toBeGreaterThan(empty.width+80);
  }
  await reply.fill('');expect((await editorGeometry(page)).lines).toBeLessThanOrEqual(1.1);await capture(page,browserName,viewport.width,'reply-compact-empty-'+viewport.height);
  expect(await reply.evaluate(el=>el.scrollHeight-el.clientHeight)).toBeLessThanOrEqual(1);
  if(narrow)stablePhoneWidth(await editorGeometry(page));
  else await expect(page.locator('#composer')).not.toHaveClass(/m2ReplyMultiline/);
  await reply.fill(editorText);
  await expect.poll(async()=>(await editorGeometry(page)).height).toBeGreaterThan(short.height+40);
  const grown=await editorGeometry(page);
  const multiline=await page.evaluate(()=>{const text=document.querySelector('#replyText').getBoundingClientRect(),actions=document.querySelector('#composer .composerActions').getBoundingClientRect(),surface=document.querySelector('#composer .composerSurface').getBoundingClientRect();return {textBottom:text.bottom,actionsTop:actions.top,textWidth:text.width,surfaceWidth:surface.width}});
  expect(multiline.actionsTop).toBeGreaterThanOrEqual(multiline.textBottom-1);expect(multiline.textWidth).toBeGreaterThan(multiline.surfaceWidth*.9);expect(grown.lines).toBeLessThanOrEqual(12.1);
  const latest=await page.evaluate(()=>{const box=document.querySelector('#messages'),gap=()=>box.scrollHeight-box.clientHeight-box.scrollTop;WorkspaceV2Jump.scrollToLatest();const before=gap();WorkspaceV2ReplyEditor.resize();return {before,after:gap()}});
  expect(latest.before).toBeLessThanOrEqual(2);expect(latest.after).toBeLessThanOrEqual(2);
  expect(grown.lines).toBeGreaterThanOrEqual(viewport.height>540?5.9:2);
  expect(grown.width).toBeGreaterThan(viewport.width<740?viewport.width-50:500);
  await page.locator('#replyFile').setInputFiles({name:'Длинное название выбранного файла для клиента.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic attachment')});
  await page.locator('#mediaSelection .mediaSelectedItem').waitFor();
  if(viewport.width===1440){
    await page.locator('#messages audio').evaluate(async audio=>{audio.muted=true;audio.loop=true;await audio.play()});
    await page.locator('#messages').evaluate(el=>{el.dispatchEvent(new WheelEvent('wheel',{deltaY:-300}));el.scrollTop=100;el.dispatchEvent(new Event('scroll'))});
    await expect(page.locator('#jumpToLatest')).toBeVisible();
  }
  const viewportEmulation=[390,430].includes(viewport.width)&&viewport.height===900;
  await reply.evaluate((el,atEnd)=>{
    el.focus({preventScroll:true});if(atEnd){el.setSelectionRange(el.value.length,el.value.length);el.scrollTop=el.scrollHeight}else el.setSelectionRange(14,58,'backward');
    window.editorNativeProof={form:document.querySelector('#composer'),reply:el,file:document.querySelector('#replyFile'),preview:document.querySelector('#mediaSelection .mediaSelectedItem'),message:document.querySelector('#messages .msg'),start:el.selectionStart,end:el.selectionEnd,direction:el.selectionDirection};
    const proof=window.editorNativeProof,box=document.querySelector('#messages');
    proof.audio=box.querySelector('audio');proof.audioTime=proof.audio?.currentTime;
    proof.anchor=[...box.children].find(row=>row.getBoundingClientRect().bottom>box.getBoundingClientRect().top+1);
    proof.anchorOffset=proof.anchor.getBoundingClientRect().top-box.getBoundingClientRect().top;
  },viewportEmulation);
  await capture(page,browserName,viewport.width,'reply-inline-'+viewport.height);
  const requests=s.calls.length,historySize=await page.evaluate(()=>history.length);
  if(viewportEmulation){
    // Emulate a reduced, offset visual area while the layout viewport stays
    // unchanged. This is geometry evidence, not a real device keyboard check.
    await page.evaluate(()=>{Object.defineProperty(visualViewport,'height',{configurable:true,value:360});Object.defineProperty(visualViewport,'offsetTop',{configurable:true,value:48});visualViewport.dispatchEvent(new Event('resize'));visualViewport.dispatchEvent(new Event('scroll'))});
    await expect.poll(()=>page.locator('#conversationZone').evaluate(el=>el.getBoundingClientRect().bottom)).toBeLessThanOrEqual(408);
    await editorGeometry(page);await controlsInsideVisualViewport(page,['replyText','m2ReplyExpand','sendReply']);await replyCaretInsideVisualViewport(page);
  }
  await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();
  await expect(page.locator('#m2ReplyExpand')).toHaveAttribute('aria-expanded','true');
  if(viewportEmulation){
    await editorGeometry(page);await controlsInsideVisualViewport(page,['replyText','sendReply','m2ReplyCollapse']);await replyCaretInsideVisualViewport(page);
    await page.evaluate(()=>{delete visualViewport.height;delete visualViewport.offsetTop;visualViewport.dispatchEvent(new Event('resize'));visualViewport.dispatchEvent(new Event('scroll'))});
    await expect.poll(()=>dialog.evaluate(el=>el.getBoundingClientRect().height)).toBeGreaterThan(700);
    await reply.focus();
  }
  await expect(page.locator('#m2ReplyEditorRecipient')).toHaveText('Анна Морозова · TELEGRAM');
  await expect(reply).toBeFocused();await expect(reply).toHaveValue(editorText);
  expect(await page.evaluate(()=>history.length)).toBe(historySize+1);
  const expanded=await editorGeometry(page);expect(expanded.height).toBeGreaterThan(grown.height);
  const intact=()=>page.evaluate(()=>{
    const p=window.editorNativeProof,r=document.querySelector('#replyText');
    return {same:r===p.reply&&document.querySelector('#composer')===p.form&&document.querySelector('#replyFile')===p.file&&document.querySelector('#mediaSelection .mediaSelectedItem')===p.preview&&document.querySelector('#messages .msg')===p.message,selection:[r.selectionStart,r.selectionEnd,r.selectionDirection],expected:[p.start,p.end,p.direction]};
  });
  const opened=await intact();expect(opened.same).toBe(true);expect(opened.selection).toEqual(opened.expected);
  const accessible=await page.evaluate(()=>['replyText','sendReply','m2ReplyCollapse','mediaSelection'].every(id=>{
    const r=document.getElementById(id).getBoundingClientRect();return r.left>=-1&&r.right<=innerWidth+1&&r.top>=-1&&r.bottom<=innerHeight+1;
  }));expect(accessible).toBe(true);
  await capture(page,browserName,viewport.width,'reply-expanded-'+viewport.height);
  await page.locator('#m2ReplyCollapse').click();await expect(dialog).not.toBeVisible();await expect(reply).toBeFocused();
  await expect(page.locator('#m2ReplyExpand')).toHaveAttribute('aria-expanded','false');
  let returned=await intact();expect(returned.same).toBe(true);expect(returned.selection).toEqual(returned.expected);
  await expect.poll(()=>page.evaluate(()=>!!history.state?.workspaceV2Overlay)).toBe(false);
  await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();await page.keyboard.press('Escape');await expect(dialog).not.toBeVisible();
  await expect.poll(()=>page.evaluate(()=>!!history.state?.workspaceV2Overlay)).toBe(false);
  await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();await page.goBack();await expect(dialog).not.toBeVisible();
  await expect(reply).toHaveValue(editorText);returned=await intact();expect(returned.same).toBe(true);expect(returned.selection).toEqual(returned.expected);
  if(viewport.width<=1100)await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','conversation');
  expect(await page.evaluate(()=>history.length)).toBe(historySize+1);
  expect(s.calls).toHaveLength(requests);expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
  if(viewport.width===1440){
    await expect.poll(()=>page.evaluate(()=>{const p=editorNativeProof,a=document.querySelector('#messages audio');return a===p.audio&&!a.paused&&a.currentTime>p.audioTime})).toBe(true);
    await expect.poll(()=>page.evaluate(()=>{const p=editorNativeProof,box=document.querySelector('#messages');return Math.abs(p.anchor.getBoundingClientRect().top-box.getBoundingClientRect().top-p.anchorOffset)})).toBeLessThanOrEqual(2);
  }
  await reply.fill('Короткий ответ');await reply.evaluate(el=>el.setSelectionRange(3,7,'backward'));
  await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();await page.locator('#m2ReplyCollapse').click();await expect(dialog).not.toBeVisible();
  await expect(reply).toBeFocused();await expect(reply).toHaveValue('Короткий ответ');expect((await editorGeometry(page)).lines).toBeLessThanOrEqual(1.1);
  expect(await reply.evaluate(el=>[el.selectionStart,el.selectionEnd,el.selectionDirection])).toEqual([3,7,'backward']);
  expect(await page.evaluate(()=>document.querySelector('#mediaSelection .mediaSelectedItem')===editorNativeProof.preview)).toBe(true);
  await reply.fill('');expect((await editorGeometry(page)).lines).toBeLessThanOrEqual(1.1);await capture(page,browserName,viewport.width,'reply-compact-file-'+viewport.height);
  expect(s.calls).toHaveLength(requests);expect(s.sends).toEqual([]);
  await page.emulateMedia({reducedMotion:'reduce'});await reply.fill(editorText);await editorGeometry(page);
  expect(await reply.evaluate(el=>getComputedStyle(el).transitionDuration)).toBe('0s');
  expect(await page.evaluate(()=>document.querySelector('#mediaSelection .mediaSelectedItem')===editorNativeProof.preview)).toBe(true);
  expect(s.calls).toHaveLength(requests);expect(s.sends).toEqual([]);
  await noOverflow(page);
});
}
test('Manager2 reply editor follows canonical client and account recovery boundaries',async({page})=>{
  await page.setViewportSize({width:430,height:900});const s=await setup(page);await openLead(page);await editorReady(page);
  const reply=page.locator('#replyText'),dialog=page.locator('#m2ReplyEditor');
  await reply.fill('Черновик Анны');await page.locator('#replyFile').setInputFiles({name:'Anna.txt',mimeType:'text/plain',buffer:Buffer.from('Anna fixture')});
  await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible();
  await page.evaluate(()=>WorkspaceV2Conversation.open(12));await expect(dialog).not.toBeVisible();await expect(reply).toBeEnabled();
  await reply.fill('Черновик Алексея');await page.locator('#replyFile').setInputFiles({name:'Alex.txt',mimeType:'text/plain',buffer:Buffer.from('Alex fixture')});
  await page.locator('#m2ReplyExpand').click();await expect(page.locator('#m2ReplyEditorRecipient')).toContainText('Алексей Иванов');
  await page.evaluate(()=>WorkspaceV2Conversation.open(11));await expect(dialog).not.toBeVisible();await expect(reply).toHaveValue('Черновик Анны');await expect(page.locator('#mediaSelection')).toContainText('Anna.txt');
  await page.locator('#m2ReplyExpand').click();await page.evaluate(()=>WorkspaceV2.showAuthRecovery());await expect(dialog).not.toBeVisible();
  await expect(page.locator('#m2ReplyEditorRecipient')).toHaveText('');
  await expect(page.locator('#managerAuthRecovery')).toBeVisible();
  await page.locator('#managerAuthLogin').fill('synthetic-login');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();
  await expect(reply).toBeEnabled();await expect(reply).toHaveValue('Черновик Анны');await expect(page.locator('#mediaSelection')).toContainText('Anna.txt');
  expect((await editorGeometry(page)).lines).toBeLessThanOrEqual(1.1);
  await page.locator('#m2ReplyExpand').click();
  s.setConversation(11,{manager_id:8,manager_name:'Другой менеджер'});
  await page.evaluate(()=>WorkspaceV2Conversation.open(11,{preserveAttachment:true}));await expect(dialog).not.toBeVisible();
  await expect(page.locator('#composer')).not.toBeVisible();await expect(reply).toHaveValue('');
  expect(await page.evaluate(()=>WorkspaceV2Media.hasFile())).toBe(false);
  for(const expanded of [false,true]){
    const account=s.manager.id,sentinel='ACCOUNT_'+account+'_PRIVATE_REPLY_SENTINEL';
    s.setConversation(12,{manager_id:account,manager_name:'Текущий менеджер'});
    await page.evaluate(()=>WorkspaceV2Conversation.open(12));await expect(reply).toBeEnabled();
    await reply.fill(sentinel);await editorGeometry(page);
    await page.locator('#replyFile').setInputFiles({name:'account-'+account+'.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic account file')});
    await expect(page.locator('#mediaSelection')).toContainText('account-'+account+'.txt');
    if(expanded){await page.locator('#m2ReplyExpand').click();await expect(dialog).toBeVisible()}
    await page.evaluate(()=>WorkspaceV2.showAuthRecovery());await expect(dialog).not.toBeVisible();
    await expect(reply).toHaveValue(sentinel);
    s.manager.id=account+1;
    await page.locator('#managerAuthLogin').fill('synthetic-next-account');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();
    await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.manager.id)).toBe(account+1);
    await expect(page.locator('#managerAuthRecovery')).not.toBeVisible();await expect(reply).toHaveValue('');
    await expect(page.locator('.m2ReplyMeasure')).toHaveText('');
    const cleared=await page.evaluate(sentinel=>({dom:!document.body.textContent.includes(sentinel),storage:!Object.values(sessionStorage).some(value=>String(value).includes(sentinel))}),sentinel);
    expect(cleared).toEqual({dom:true,storage:true});expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(0);
    expect(await page.evaluate(()=>WorkspaceV2Media.hasFile())).toBe(false);
    console.log(JSON.stringify({replyAccountCleanup:{from:account,to:account+1,expanded,...cleared,mirrorEmpty:true}}));
  }
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
test('Manager2 reply editor keeps canonical IME, unknown and newer-draft send semantics',async({page})=>{
  await page.setViewportSize({width:1440,height:900});const s=await setup(page);s.setConversation(11,{project_key:'anytour'});await openLead(page);await editorReady(page);
  let mode='unknown',release;const sends=[],receipts=[];
  await page.route('**/manager/api.php',async route=>{
    const data=route.request().postDataJSON();if(!['send','send_receipt'].includes(data.action))return route.fallback();
    expect(data.csrf).toBe('synthetic-csrf');expect(data.conversation_id).toBe(11);expect(data.operation_id).toMatch(/^[a-f0-9]{32}$/);(data.action==='send'?sends:receipts).push(data);
    if(mode==='unknown')return route.abort('failed');
    if(mode==='held')await new Promise(resolve=>{release=resolve});
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,attempt:{state:'confirmed'}})});
  });
  const reply=page.locator('#replyText'),dialog=page.locator('#m2ReplyEditor');
  await reply.fill('Редактируемый ответ');await page.locator('#m2ReplyExpand').click();
  await page.locator('#emojiToggle').click();await page.locator('#emojiPicker [data-emoji="😊"]').click();
  const canned={id:4,project_key:'anytour',title:'Дополнение',body:'Дополнение из быстрого ответа',category:'Подбор',scope:'shared',version:1,is_favorite:true,can_edit:false};
  await page.route('**/manager/quick-replies-api.php',route=>{
    const data=route.request().postDataJSON();
    if(!['toolbar','list'].includes(data.action))return route.fallback();
    expect(data.csrf).toBe('synthetic-csrf');
    expect(data.project_key).toBe('anytour');expect(data.expected_manager_id).toBe(7);
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,project_key:'anytour',replies:[canned],categories:['Подбор'],version:'1'.repeat(64),max_replies:100,has_more:false})});
  });
  await page.locator('#quickRepliesOpen').click();await expect(page.locator('#quickRepliesDialog')).toBeVisible();
  await page.locator('#qrList [data-qr-select="4"]').click();await expect(page.locator('#qrPreview')).toHaveValue(canned.body);
  await page.locator('#qrInsert').click();await expect(page.locator('#quickRepliesDialog')).not.toBeVisible();await expect(dialog).toBeVisible();
  const text=await reply.inputValue();expect(text).toContain('😊');expect(text).toContain('Дополнение из быстрого ответа');
  await reply.evaluate(el=>el.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',ctrlKey:true,isComposing:true,bubbles:true})));
  expect(sends).toHaveLength(0);
  await reply.press('Control+Enter');await expect(page.locator('#replyStatus')).toContainText('не подтверждена');await expect(reply).toHaveValue(text);
  expect(sends).toHaveLength(1);await expect(dialog).toBeVisible();
  await page.setViewportSize({width:768,height:420});await page.locator('#m2ReplyCollapse').click();await page.locator('#m2ReplyExpand').click();
  expect(sends).toHaveLength(1);await expect(reply).toHaveValue(text);
  mode='held';await reply.press('Control+Enter');await expect.poll(()=>receipts.length).toBe(1);expect(sends).toHaveLength(1);expect(receipts[0].operation_id).toBe(sends[0].operation_id);await expect(reply).toBeDisabled();
  await reply.evaluate(el=>{el.value='Более новый сохранённый черновик';el.dispatchEvent(new Event('input',{bubbles:true}));el.dispatchEvent(new KeyboardEvent('keydown',{key:'Enter',ctrlKey:true,bubbles:true}))});
  expect(sends).toHaveLength(1);release();await expect(reply).toBeEnabled();await expect(reply).toHaveValue('Более новый сохранённый черновик');
  await expect(dialog).not.toBeVisible();mode='success';await page.locator('#m2ReplyExpand').click();await reply.press('Control+Enter');
  await expect(reply).toHaveValue('');await expect(reply).toBeEnabled();await expect(dialog).not.toBeVisible();
  expect(sends).toHaveLength(2);expect(sends[1].operation_id).not.toBe(sends[0].operation_id);expect((await editorGeometry(page)).lines).toBeLessThanOrEqual(1.1);
  expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
for(const width of [390,430,768,1440])test(`Manager2 reply editor preserves native File identity and partial unknown delivery ${width}x420`,async({page,browserName},testInfo)=>{
  await page.setViewportSize({width,height:420});const s=await setup(page);await openLead(page);await editorReady(page);
  await page.evaluate(()=>{
    window.editorFiles=[];window.editorUploads=[];window.editorUploadProof=[];
    document.querySelector('#replyFile').addEventListener('change',event=>{window.editorFiles=[...event.target.files]},true);
    const append=FormData.prototype.append;FormData.prototype.append=function(name,value,...rest){if(name==='file')window.editorUploads.push(value);return append.call(this,name,value,...rest)};
    // Observe the real FormData without replacing native fetch. Host Chrome
    // can omit binary multipart postData from Playwright interception.
    const fetch=window.fetch;window.fetch=function(url,options){if(String(url).endsWith('media-upload.php')&&options?.body instanceof FormData){const fields={};for(const [name,value] of options.body)fields[name]=value instanceof File?{name:value.name,size:value.size,type:value.type}:value;editorUploadProof.push(fields)}return fetch.apply(this,arguments)};
  });
  let uploads=0;const operations=[];
  await page.route('**/manager/media-upload.php',async route=>{
    const observed=await page.evaluate(index=>editorUploadProof[index],uploads),raw=route.request().postDataBuffer()?.toString();
    const field=name=>raw?raw.match(new RegExp('name="'+name+'"\\r\\n\\r\\n([\\s\\S]*?)\\r\\n--'))?.[1]||'':observed[name]||'';
    for(const name of ['csrf','conversation_id','expected_manager_id','operation_id','caption'])expect(field(name)).toBe(observed[name]);
    expect(field('csrf')).toBe('synthetic-csrf');expect(field('conversation_id')).toBe('11');expect(field('expected_manager_id')).toBe('7');expect(field('operation_id')).toMatch(/^[a-f0-9]{32}$/);
    expect(operations).not.toContain(field('operation_id'));operations.push(field('operation_id'));
    expect(observed.file).toMatchObject({name:uploads===0?'first.txt':'second.txt',type:'text/plain'});expect(observed.file.size).toBeGreaterThan(0);
    expect(field('caption')).toBe(uploads===0?'Подпись к первому файлу':'');
    uploads++;if(uploads===2)return route.abort('failed');
    return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,attempt:{kind:'media',state:'confirmed',media_type:'file',caption_included:true}})});
  });
  const reply=page.locator('#replyText'),dialog=page.locator('#m2ReplyEditor');
  await reply.fill('Подпись к первому файлу');
  await page.locator('#replyFile').setInputFiles([{name:'first.txt',mimeType:'text/plain',buffer:Buffer.from('First synthetic file')},{name:'second.txt',mimeType:'text/plain',buffer:Buffer.from('Second synthetic file')}]);
  await page.locator('#m2ReplyExpand').click();await page.locator('#m2ReplyCollapse').click();expect(uploads).toBe(0);
  await page.locator('#m2ReplyExpand').click();await page.locator('#sendReply').click();
  await expect(page.locator('#mediaSelection')).toContainText('second.txt');await expect(page.locator('#mediaSelection')).not.toContainText('first.txt');
  await expect(page.locator('#mediaSelection')).toContainText('Исход неизвестен');await expect(reply).toHaveValue('');await expect(reply).toBeEnabled();
  expect(await page.evaluate(()=>editorUploads.length===2&&editorUploads.every((file,i)=>file===editorFiles[i]))).toBe(true);
  await expect(dialog).not.toBeVisible();await page.locator('#m2ReplyExpand').click();await settledMediaSelectionText(page);
  const actionLayout=await page.evaluate(()=>{const button=document.getElementById('sendReply'),main=button.closest('.composerSurface').querySelector('.composerMain'),b=button.getBoundingClientRect(),r=main.getBoundingClientRect();return {clear:r.bottom<=b.top+1,hit:document.elementFromPoint(b.x+b.width/2,b.y+b.height/2)?.closest('#sendReply')===button,contentBottom:r.bottom,buttonTop:b.top}});
  expect(actionLayout,'The content scrollport must never cover the native send button').toMatchObject({clear:true,hit:true});
  await page.locator('#sendReply').click();
  await expect(page.locator('#replyStatus')).toContainText('неизвестен');expect(uploads).toBe(2);
  await page.locator('#replyStatus').scrollIntoViewIfNeeded();await expect(page.locator('#replyStatus')).toBeInViewport();
  const noticeLayout=await page.locator('#replyStatus').evaluate(el=>{const r=el.getBoundingClientRect(),p=el.closest('.composerMain').getBoundingClientRect();return {top:r.top,bottom:r.bottom,visibleTop:p.top,visibleBottom:p.bottom}});
  // Match the existing native geometry checks' one-pixel rounding tolerance.
  expect(noticeLayout.top).toBeGreaterThanOrEqual(noticeLayout.visibleTop-1);expect(noticeLayout.bottom).toBeLessThanOrEqual(noticeLayout.visibleBottom+1);
  const directory=path.join(root,'manager2-artifacts');fs.mkdirSync(directory,{recursive:true});const screenshot=await page.screenshot({path:path.join(directory,`reply-unknown-editor-${browserName}-${width}-420.png`)});await testInfo.attach('unknown-editor-native-action',{body:screenshot,contentType:'image/png'});
  await expect(page.locator('#mediaSelection')).toContainText('second.txt');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const viewport of [{width:390,height:420},{width:430,height:844},{width:768,height:900},{width:1440,height:900}])test('Manager2 text receipt preserves newer input and original File '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
 await page.setViewportSize(viewport);const s=await setup(page);await openLead(page);const sends=[],reads=[];let release;
 await page.route('**/manager/api.php',async route=>{
  const d=route.request().postDataJSON();if(!['send','send_receipt'].includes(d.action))return route.fallback();expect(d.csrf).toBe('synthetic-csrf');expect(d.conversation_id).toBe(11);
  if(d.action==='send'){sends.push(d);return route.abort('failed')}
  reads.push(d);await new Promise(resolve=>{release=resolve});return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,attempt:{state:'confirmed'}})});
 });
 await page.locator('#replyText').fill('Исходный ответ до потери подтверждения');await page.locator('#sendReply').click();await expect(page.locator('#sendReply')).toHaveText('Проверить отправку');await expect(page.locator('#sendReply')).toHaveAccessibleName('Проверить отправку');expect(await page.locator('#sendReply').evaluate(el=>parseFloat(getComputedStyle(el).fontSize))).toBeGreaterThan(0);
 await page.evaluate(()=>{const create=URL.createObjectURL.bind(URL);window.sendFileProof={objects:new Map(),original:null};URL.createObjectURL=file=>{const url=create(file);sendFileProof.objects.set(url,file);return url};document.querySelector('#replyFile').addEventListener('change',e=>{sendFileProof.original=e.target.files[0]},true)});
 await page.locator('#replyText').fill('Новый текст, который нельзя стирать');await page.locator('#replyFile').setInputFiles({name:'receipt-proof.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=','base64')});
 await expect(page.locator('.mediaSelectedItem')).toHaveCount(1);const url=await page.locator('.mediaPreview img').getAttribute('src');expect(await page.evaluate(url=>sendFileProof.objects.get(url)===sendFileProof.original,url)).toBe(true);
 await page.locator('#sendReply').click();await expect.poll(()=>reads.length).toBe(1);await expect(page.locator('#replyText')).toBeDisabled();await expect(page.locator('#sendReply')).toHaveText('Подождите…');expect(sends).toHaveLength(1);expect(reads[0].operation_id).toBe(sends[0].operation_id);
 fs.mkdirSync('send-feedback-artifacts',{recursive:true});await page.screenshot({path:`send-feedback-artifacts/${browserName}-${viewport.width}x${viewport.height}-receipt-loading.png`});release();
 await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue('Новый текст, который нельзя стирать');await expect(page.locator('#sendReply')).toHaveText('Отправить');await expect(page.locator('.mediaPreview img')).toHaveAttribute('src',url);expect(await page.evaluate(url=>sendFileProof.objects.get(url)===sendFileProof.original,url)).toBe(true);expect(sends).toHaveLength(1);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
 await page.screenshot({path:`send-feedback-artifacts/${browserName}-${viewport.width}x${viewport.height}-receipt-restored.png`});
});

for(const viewport of [{width:390,height:420},{width:1440,height:900}])test('Manager2 context rejection keeps the send fence until fresh detail '+viewport.width+'x'+viewport.height,async({page,browserName})=>{
 await page.setViewportSize(viewport);const s=await setup(page);await openLead(page);const sends=[],receipts=[];let detailFails=true;
 await page.route('**/manager/api.php',async route=>{
  const d=route.request().postDataJSON();if(!['send','send_receipt','detail'].includes(d.action))return route.fallback();expect(d.csrf).toBe('synthetic-csrf');expect(d.conversation_id).toBe(11);
  if(d.action==='send'){sends.push(d);return route.abort('failed')}
  if(d.action==='detail')return detailFails?route.fulfill({status:503,contentType:'application/json',body:JSON.stringify({ok:false})}):route.fallback();
  receipts.push(d);return route.fulfill({contentType:'application/json',body:JSON.stringify({ok:true,attempt:{state:'rejected'},failure:{category:'attempt_context_changed'}})});
 });
 await page.locator('#replyText').fill('Исходный ответ');await page.locator('#sendReply').click();await expect(page.locator('#sendReply')).toHaveText('Проверить отправку');
 await page.locator('#replyText').fill('Сохранённый новый текст');await page.locator('#replyFile').setInputFiles({name:'retained-context.png',mimeType:'image/png',buffer:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII=','base64')});await expect(page.locator('.mediaSelectedItem')).toHaveCount(1);const url=await page.locator('.mediaPreview img').getAttribute('src');
 await page.locator('#sendReply').click();await expect(page.locator('#replyStatus')).toContainText('повтор заблокирован');await expect(page.locator('#sendReply')).toHaveText('Проверить отправку');await expect(page.locator('#replyText')).toHaveValue('Сохранённый новый текст');await expect(page.locator('.mediaPreview img')).toHaveAttribute('src',url);
 fs.mkdirSync('send-feedback-artifacts',{recursive:true});await page.screenshot({path:`send-feedback-artifacts/${browserName}-${viewport.width}x${viewport.height}-context-refresh-failed.png`});
 detailFails=false;await page.locator('#sendReply').click();await expect(page.locator('#sendReply')).toHaveText('Отправить');await expect(page.locator('#replyStatus')).toContainText('Отправка не начата: диалог изменился');await expect(page.locator('#replyText')).toHaveValue('Сохранённый новый текст');await expect(page.locator('.mediaPreview img')).toHaveAttribute('src',url);expect(sends).toHaveLength(1);expect(receipts).toHaveLength(2);expect(receipts.every(r=>r.operation_id===sends[0].operation_id)).toBe(true);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const width of [390,1440])test('Sales uses explicit scope and saves custom completion in one action '+width,async({page})=>{
  await page.setViewportSize({width,height:900});const s=await setup(page,{role:'admin'});await page.evaluate(()=>{WorkspaceV2.S.queue='closed';WorkspaceV2.S.leadSearch='Старый поиск';WorkspaceV2.S.leadProjectFilter='old-project';WorkspaceV2.S.leadTaskFilter='today'});
  await page.locator('[data-m2-nav=sales]').click();await expect(page.locator('#m2SalesTools')).toBeVisible();await expect(page.locator('#workspaceRoot')).toHaveClass(/m2SalesList/);await expect(page.locator('#m2SalesCoverage')).toContainText('только к показанным');expect(s.calls.filter(c=>c.path==='/manager/pipeline-api.php'&&c.action==='list').at(-1)).toMatchObject({queue:'mine',project_key:'*',manager_filter:'7',lead_outcome:'open',lead_task_filter:'',search:''});
  await page.locator('#m2SalesScope').selectOption('team');await expect.poll(()=>s.calls.filter(c=>c.path==='/manager/pipeline-api.php'&&c.action==='list').at(-1).queue).toBe('all');await page.locator('#m2SalesTask').selectOption('none');await expect.poll(()=>s.calls.filter(c=>c.path==='/manager/pipeline-api.php'&&c.action==='list').at(-1).lead_task_filter).toBe('none');
  await page.locator('.m2BoardActions>summary').first().click();await page.locator('.kanbanStageSelect').first().selectOption('sold');await expect(page.locator('#leadOutcomeStage')).toHaveValue('sold');await expect(page.locator('#leadOutcome')).toHaveValue('won');expect(s.calls.filter(c=>['set_stage','set_outcome'].includes(c.action))).toEqual([]);
  await page.locator('#leadSaleAmount').fill('250000');await page.locator('#leadSaleDate').fill('2026-11-02');await page.locator('#saveOutcome').click();await expect.poll(()=>s.calls.filter(c=>c.action==='set_outcome').length).toBe(1);expect(s.calls.find(c=>c.action==='set_outcome')).toMatchObject({conversation_id:11,stage_key:'sold',expected_stage_key:'working',outcome:'won',sale_amount:'250000',sale_date:'2026-11-02'});expect(s.calls.filter(c=>c.action==='set_stage')).toEqual([]);await expect(page.locator('#outcomeSaveStatus')).toContainText('Результат сохранён');expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});


function bookingChoiceFixture(){
 return {offers:[{offer_id:17,liked_at:'2026-10-23 10:00:00',delivered_at:'2026-10-23 09:59:00',snapshot:{hotel:'Booking synthetic hotel',departure:'Москва',date_from:'2027-06-12',date_to:'2027-06-19',nights:7,adults:2,child_ages:[5,5],room:'Family exact variant',meal:'AI',flights:[],amount:'180000.50',currency:'RUB',price_basis:'party',is_demo:false}}]};
}
for(const width of [390,1440]){
 test('exact selected variant opens booking without send at '+width,async({page})=>{
  await page.setViewportSize({width,height:844});const s=await setup(page,{tourChoices:bookingChoiceFixture()});
  let record=null;
  s.setBookingHandler(async data=>{
   expect(data).toMatchObject({conversation_id:11,source_kind:'native',source_id:17});
   if(data.action==='booking_save'){
    expect(data.fields).toMatchObject({state:'checking',amount:'181500.50',currency:'RUB',available:false,customer_agreed:false});
    record={revision:1,fields:data.fields};return {body:{ok:true,record,saved_revision:1,operation_found:true}};
   }
   return {body:{ok:true,can_edit:true,record,operation_found:false}};
  });
  await openLead(page);await showCard(page);
  await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
  const panel=page.locator('[data-booking-panel]');await expect(panel.locator('form')).toBeVisible();
  await expect(panel.locator('[data-booking-field="amount"]')).toHaveValue('');
  await expect(panel).toContainText('не становится подтверждённой автоматически');
  await panel.locator('[data-booking-field="terms"]').fill('Данные пока проверяются');await panel.locator('[data-booking-field="amount"]').fill('181 500,50');await panel.locator('[data-booking-field="currency"]').fill('rub');
  await panel.getByRole('button',{name:'Сохранить оформление'}).click();
  await expect(panel).toContainText('Оформление сохранено');
  expect(s.calls.filter(c=>c.action==='booking_save')).toHaveLength(1);
  const box=await panel.boundingBox();expect(box.width).toBeGreaterThan(100);expect(box.x+box.width).toBeLessThanOrEqual(width+1);
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
 });
}
test('booking lost response reconciles original operation without another write',async({page})=>{
 const choices=bookingChoiceFixture(),s=await setup(page,{tourChoices:choices});let record=null,op='';
 s.setBookingHandler(async data=>{
  if(data.action==='booking_save'){op=data.operation_id;record={revision:1,fields:data.fields};return {abort:true}}
  return {body:{ok:true,can_edit:true,record,operation_found:!!op&&data.operation_id===op,saved_revision:1}};
 });
 await openLead(page);await showCard(page);await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
 const panel=page.locator('[data-booking-panel]');await expect(panel.locator('form')).toBeVisible();
 await panel.getByRole('button',{name:'Сохранить оформление'}).click();
 await expect(panel).toContainText('Исход сохранения неизвестен');await expect(panel.locator('[data-booking-field="terms"]')).toBeDisabled();
 await panel.getByRole('button',{name:'Проверить сохранение'}).click();
 await expect(panel).toContainText('Сохранение подтверждено');
 expect(s.calls.filter(c=>c.action==='booking_save')).toHaveLength(1);
 expect(s.calls.filter(c=>c.action==='booking_read').at(-1).operation_id).toBe(op);
 expect(await page.evaluate(()=>Object.keys(sessionStorage).filter(k=>k.startsWith('anytour-booking-v1:')))).toEqual([]);
 expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
test('unresolved booking receipt stays fenced across same-account page reload',async({page})=>{
 const s=await setup(page,{tourChoices:bookingChoiceFixture()});let op='';
 s.setBookingHandler(async data=>{
  if(data.action==='booking_save'){op=data.operation_id;return {abort:true}}
  return {body:{ok:true,can_edit:true,record:null,operation_found:false}};
 });
 await openLead(page);await showCard(page);await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
 await page.locator('[data-booking-panel]').getByRole('button',{name:'Сохранить оформление'}).click();await expect(page.locator('[data-booking-panel]')).toContainText('Исход сохранения неизвестен');
 await page.reload();await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);await openLead(page);await showCard(page);await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
 const panel=page.locator('[data-booking-panel]');await expect(panel).toContainText('Исход сохранения пока неизвестен');await expect(panel.locator('[data-booking-field="terms"]')).toBeDisabled();
 expect(s.calls.filter(c=>c.action==='booking_save')).toHaveLength(1);
 expect(s.calls.filter(c=>c.action==='booking_read').at(-1).operation_id).toBe(op);expect(s.sends).toEqual([]);
});
test('booking read for another owner is readonly and does not replace transcript',async({page})=>{
 const s=await setup(page,{tourChoices:bookingChoiceFixture(),otherOwner:true});
 s.setBookingHandler(async data=>({body:{ok:true,can_edit:false,record:null,operation_found:false}}));
 await openLead(page);await showCard(page);await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
 await expect(page.locator('[data-booking-panel] [data-booking-field="terms"]')).toBeDisabled();expect(s.calls.filter(c=>c.action==='booking_save')).toEqual([]);expect(s.sends).toEqual([]);
});

test('unsaved booking conditions survive same-account card rerender without adopting a newer revision',async({page})=>{
 const s=await setup(page,{tourChoices:bookingChoiceFixture()});
 s.setBookingHandler(async data=>({body:{ok:true,can_edit:true,record:null,operation_found:false}}));
 await openLead(page);await showCard(page);await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
 const terms=page.locator('[data-booking-field="terms"]');await terms.fill('Unsaved exact terms for this client');
 await page.evaluate(()=>WorkspaceV2TourChoices.enhanceCard(WorkspaceV2.S.detail.conversation));
 await page.locator('.tourChoice>summary').click();await page.getByRole('button',{name:'Оформление бронирования'}).click();
 await expect(page.locator('[data-booking-field="terms"]')).toHaveValue('Unsaved exact terms for this client');
 expect(s.calls.filter(c=>c.action==='booking_save')).toEqual([]);expect(s.sends).toEqual([]);
});

test('late original booking response cannot clear a newer save fence',async({page})=>{
 const s=await setup(page,{tourChoices:bookingChoiceFixture()});let record=null,firstRelease,secondRelease;const ops=[];
 s.setBookingHandler(async data=>{
  if(data.action==='booking_save'){
   ops.push(data.operation_id);record={revision:ops.length,fields:data.fields};
   const body={ok:true,record,saved_revision:ops.length,operation_found:true};
   return await new Promise(resolve=>{if(ops.length===1)firstRelease=()=>resolve({body});else secondRelease=()=>resolve({abort:true})});
  }
  return {body:{ok:true,can_edit:true,record,operation_found:ops.includes(data.operation_id),saved_revision:1}};
 });
 await openLead(page);await showCard(page);await page.locator('.tourChoice>summary').click();
 const button=page.getByRole('button',{name:'Оформление бронирования'});await button.click();
 await page.locator('[data-booking-panel]').getByRole('button',{name:'Сохранить оформление'}).click();
 await expect.poll(()=>ops.length).toBe(1);
 await button.click();await button.click();await expect(page.locator('[data-booking-panel]')).toContainText('Сохранение подтверждено');
 await page.locator('[data-booking-field="terms"]').fill('A newer unsaved condition');
 await page.locator('[data-booking-panel]').getByRole('button',{name:'Сохранить оформление'}).click();await expect.poll(()=>ops.length).toBe(2);
 firstRelease();await expect.poll(async()=>page.evaluate(()=>Object.entries(sessionStorage).filter(([k])=>k.startsWith('anytour-booking-v1:')).map(([,v])=>v))).toEqual([ops[1]]);
 secondRelease();await expect(page.locator('[data-booking-panel]')).toContainText('Исход сохранения неизвестен');
 expect(s.calls.filter(c=>c.action==='booking_save')).toHaveLength(2);expect(s.sends).toEqual([]);
});

// Native outcome UI: actual shipped owners, bounded synthetic CRM reads only.
// The transport fixture never opens production or sends a customer/provider request.
async function setupOutcomeTripNative(page,{width=430,binding=null,available=true,canEdit=true,absent=false,actor=7,reload=false}={}){
 const errors=[],unexpected=[];
 page.on('pageerror',error=>errors.push(error.message));
 await page.setViewportSize({width,height:900});
 await page.route('**/*',route=>{
  if(route.request().url()==='https://outcome-trip.invalid/')return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><head><meta charset="utf-8"></head><body class="manager2"><main id="leadCard" class="leadCard"></main><textarea id="replyText">Несохранённый ответ туристу</textarea></body>'});
  unexpected.push(route.request().url());return route.abort();
 });
 if(reload)await page.reload();else await page.goto('https://outcome-trip.invalid/');
 await page.evaluate(({binding,available,canEdit,absent,actor})=>{
  const clone=value=>JSON.parse(JSON.stringify(value));
  const stages=[{stage_key:'working',display_name:'В работе',is_terminal:0,is_won:0},{stage_key:'won',display_name:'Продано',is_terminal:1,is_won:1},{stage_key:'lost',display_name:'Отказ',is_terminal:1,is_won:0}];
  const choices=[{trip_id:'a'.repeat(32),version:2,label:'Зимняя поездка',summary:'27 декабря · 2 взрослых'},
   {trip_id:'b'.repeat(32),version:1,label:'Весенняя поездка',summary:'12 марта · 2 взрослых и ребёнок'},
   {trip_id:'a'.repeat(32),version:1,label:'Зимняя поездка',summary:'20 декабря · 2 взрослых'}];
  const pipeline={stage:stages[0],stage_history:[],tags:[],outcome:{outcome:'open',note:''}};
  if(!absent)pipeline.outcome_trip={available,revision:available?'1'.repeat(64):null,binding:binding===null?null:clone(choices[binding]),choices:available?clone(choices):[],choices_truncated:false};
  const p=window.outcomeTripProbe={calls:[],refreshes:0,errors:[],writePlans:[],lookupPlans:[],held:[],operations:{},pipelines:{11:clone(pipeline),12:clone(pipeline)},canEdit,nav:1,revision:1};
  const conversation=id=>({id,project_key:'anytour',manager_id:actor,status:'manager',channel:'max',customer_id:100+id,customer_channel_id:'synthetic-'+id,display_name:'Синтетический клиент '+id});
  const S={current:11,manager:{id:actor,role:'manager'},authGeneration:1,authExpired:false,pipeline:{stages,tags:[],outcomes:{open:'В работе',won:'Продажа',lost:'Отказ'},closeReasons:{price:'Цена'}},detail:{conversation:conversation(11)}};
  const lead=id=>({ok:true,viewer_id:actor,conversation_id:id,can_edit_pipeline:p.canEdit,pipeline:clone(p.pipelines[id]),trip:{},contact:{},source:{},handoff:{},tasks:[]});
  p.render=(id=S.current)=>{S.current=id;S.detail={conversation:conversation(id),lead:lead(id)};window.WorkspaceV2LeadCard.render(S.detail.lead,S.detail.conversation)};
  p.move=id=>{p.nav++;p.render(id)};
  p.release=(extra={})=>p.held.shift()?.(extra);
  p.success=data=>{
   const target=p.pipelines[data.conversation_id];target.outcome={outcome:data.outcome,close_reason:data.close_reason,note:data.note,sale_amount:data.sale_amount,sale_date:data.sale_date};
   if(data.stage_key)target.stage=clone(stages.find(stage=>stage.stage_key===data.stage_key));
   if(data.outcome_trip){const t=data.outcome_trip;target.outcome_trip.binding=t.trip_id===null?null:clone(target.outcome_trip.choices.find(choice=>choice.trip_id===t.trip_id&&choice.version===t.profile_version));target.outcome_trip.revision=String(++p.revision).padStart(64,'0');p.operations[t.operation_id]={operation_id:t.operation_id,trip_id:t.trip_id,profile_version:t.profile_version}}
   return {ok:true,replayed:false,viewer_id:actor,conversation_id:data.conversation_id,pipeline:clone(target)};
  };
  const pipe=async(action,data={},options={})=>{
   p.calls.push({action,...clone(data)});
   if(action==='detail')return lead(Number(data.conversation_id));
   if(action==='outcome_operation'){
    const plan=p.lookupPlans.shift()||{},operation=p.operations[data.operation_id]||null;
    if(plan.kind==='unknown')throw new Error('synthetic lookup transport failure');
    return {ok:true,viewer_id:actor,conversation_id:data.conversation_id,found:plan.found??!!operation,operation:plan.found===false?null:clone(operation),pipeline:clone(p.pipelines[data.conversation_id]),...plan.response};
   }
   if(action!=='set_outcome'){p.errors.push(action);return {ok:false,error:'unexpected_action'}}
   const plan=p.writePlans.shift()||{};
   if(plan.kind==='conflict')return {ok:false,http_status:409,error:plan.error||'context_changed'};
   const response=plan.commit===false?{ok:true,viewer_id:actor,conversation_id:data.conversation_id,pipeline:clone(p.pipelines[data.conversation_id])}:p.success(data);
   if(plan.kind==='unknown')throw new Error('synthetic lost response');
   if(plan.kind==='hold')return await new Promise(resolve=>p.held.push(extra=>resolve(options.isCurrent&&!options.isCurrent()?{ok:false,error:'stale_context'}:{...response,...extra})));
   return {...response,...plan.response};
  };
  window.WorkspaceV2={S,$:id=>document.getElementById(id),pipe,api:async()=>({ok:true}),esc:value=>String(value??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c])),statusText:()=>'',tripField:()=>'',showAuthRecovery:()=>{S.authExpired=true;S.authGeneration++}};
  window.WorkspaceV2Conversation={hasReadAccess:()=>!S.authExpired,getOpenGeneration:()=>p.nav,refreshLeadData:async({conversationId=S.current}={})=>{p.refreshes++;const target=Number(conversationId),actor=S.manager.id,generation=S.authGeneration,nav=p.nav;const result=await pipe('detail',{conversation_id:target});if(S.current!==target||S.manager.id!==actor||S.authGeneration!==generation||p.nav!==nav)return false;S.detail.lead=result;window.WorkspaceV2LeadCard.render(result,S.detail.conversation);return true}};
  window.WorkspaceV2Inbox={load:async()=>true};window.ManagerTime={format:value=>String(value)};
 },{binding,available,canEdit,absent,actor});
 for(const asset of ['workspace-v2-outcome.js','workspace-v2-pipeline.js','workspace-v2-lead-card.js'])await page.addScriptTag({path:path.join(root,'manager/assets',asset)});
 await page.evaluate(()=>outcomeTripProbe.render());
 return {errors,unexpected,calls:()=>page.evaluate(()=>outcomeTripProbe.calls),writes:()=>page.evaluate(()=>outcomeTripProbe.calls.filter(call=>call.action==='set_outcome')),clean:async()=>{expect(errors).toEqual([]);expect(unexpected).toEqual([]);expect(await page.evaluate(()=>outcomeTripProbe.errors)).toEqual([]);await expect(page.locator('#replyText')).toHaveValue('Несохранённый ответ туристу')}};
}
async function chooseOutcomeTrip(page,text){const value=await page.locator('#leadOutcomeTrip option').evaluateAll((options,text)=>options.find(option=>option.textContent.includes(text))?.value,text);expect(value).toBeTruthy();await page.locator('#leadOutcomeTrip').selectOption(value)}
async function outcomeTripReadyForSale(page){await page.locator('#leadOutcome').selectOption('won');await page.locator('#leadSaleAmount').fill('250000');await page.locator('#leadSaleDate').fill('2026-11-07')}

for(const width of [430,1280])test('outcome trip explicit choice keeps completion atomic at '+width,async({page,browserName})=>{
 const s=await setupOutcomeTripNative(page,{width});
 await expect(page.locator('#leadOutcomeTrip option:checked')).toHaveText('Поездка не определена');
 await outcomeTripReadyForSale(page);await chooseOutcomeTrip(page,'12 марта');
 await page.locator('#leadOutcomeNote').fill('Продажа относится к мартовской поездке');
 for(const asset of ['manager/assets/workspace-v2.css','manager/assets/workspace-v2-lead-card.css','manager2/assets/manager2.css'])await page.addStyleTag({path:path.join(root,asset)});
 const form=page.locator('.leadOutcomeCompactForm');await form.scrollIntoViewIfNeeded();
 const geometry=await form.boundingBox();expect(geometry.x).toBeGreaterThanOrEqual(0);expect(geometry.x+geometry.width).toBeLessThanOrEqual(width+1);
 fs.mkdirSync(path.join(root,'manager2-artifacts'),{recursive:true});await form.screenshot({path:path.join(root,'manager2-artifacts',`outcome-trip-${browserName}-${width}.png`),animations:'disabled'});
 await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeSaveStatus')).toContainText('Результат сохранён');
 const writes=await s.writes();expect(writes).toHaveLength(1);expect(writes[0]).toMatchObject({conversation_id:11,outcome:'won',stage_key:'won',expected_stage_key:'working',sale_amount:'250000',sale_date:'2026-11-07',outcome_trip:{expected_revision:'1'.repeat(64),trip_id:'b'.repeat(32),profile_version:1}});expect(writes[0].outcome_trip.operation_id).toMatch(/^[a-f0-9]{32}$/);
 expect((await s.calls()).filter(call=>call.action==='set_stage')).toEqual([]);await s.clean();
});

test('outcome trip explicit unbound is saved instead of automatically choosing the latest trip',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.locator('#leadOutcomeNote').fill('Поездка ещё уточняется');await page.locator('#saveOutcome').click();
 await expect(page.locator('#outcomeSaveStatus')).toContainText('Результат сохранён');expect((await s.writes())[0].outcome_trip).toMatchObject({trip_id:null,profile_version:null,expected_revision:'1'.repeat(64)});await s.clean();
});

test('outcome trip readonly preserves the pinned historical version and unavailable never pretends unbound',async({page})=>{
 const s=await setupOutcomeTripNative(page,{binding:2,canEdit:false});
 await expect(page.locator('#leadOutcomeTrip')).toBeDisabled();await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('20 декабря');await expect(page.locator('#leadOutcomeTripSummary')).toContainText('20 декабря');
 await page.evaluate(()=>{outcomeTripProbe.canEdit=true;outcomeTripProbe.pipelines[11].outcome_trip={available:false,revision:null,binding:null,choices:[],choices_truncated:false};outcomeTripProbe.render()});
 await expect(page.locator('#leadCard')).toContainText('Привязка поездки сейчас недоступна');await page.locator('#leadOutcomeNote').fill('Локальная правка');await expect(page.locator('#saveOutcome')).toBeDisabled();expect(await s.writes()).toEqual([]);
 await page.evaluate(()=>{delete outcomeTripProbe.pipelines[11].outcome_trip;outcomeTripProbe.render()});await expect(page.locator('#leadOutcomeTrip')).toHaveCount(0);await s.clean();
});

test('outcome trip unknown save is reconciled without a second write and preserves later edits',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'unknown'}));
 await chooseOutcomeTrip(page,'20 декабря');await page.locator('#leadOutcomeNote').fill('Первый комментарий');await page.locator('#saveOutcome').click();
 await expect(page.locator('#outcomeTripCheck')).toBeVisible();await expect(page.locator('#saveOutcome')).toBeDisabled();
 await page.locator('#leadOutcomeNote').fill('Поздняя правка ещё не отправлена');await page.locator('#outcomeTripCheck').click();
 await expect(page.locator('#outcomeSaveStatus')).toContainText('подтверждена');await expect(page.locator('#leadOutcomeNote')).toHaveValue('Поздняя правка ещё не отправлена');
 const writes=await s.writes();expect(writes).toHaveLength(1);expect((await s.calls()).find(call=>call.action==='outcome_operation')).toMatchObject({operation_id:writes[0].outcome_trip.operation_id,conversation_id:11});await s.clean();
});

test('outcome trip not found permits only an explicit retry of the frozen command',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'unknown',commit:false}));
 await chooseOutcomeTrip(page,'20 декабря');await page.locator('#leadOutcomeNote').fill('Исходная запись');await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeTripCheck')).toBeVisible();
 await page.locator('#leadOutcomeNote').fill('Новый текст после отправки');await chooseOutcomeTrip(page,'12 марта');
 await expect(page.locator('#saveOutcome')).toBeDisabled();await page.locator('#outcomeTripCheck').click();await expect(page.locator('#outcomeTripRetry')).toBeVisible();expect(await s.writes()).toHaveLength(1);
 await page.locator('#outcomeTripRetry').click();await expect.poll(async()=>(await s.writes()).length).toBe(2);
 const writes=await s.writes();expect(writes[1]).toEqual(writes[0]);await expect(page.locator('#leadOutcomeNote')).toHaveValue('Новый текст после отправки');await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('12 марта');await s.clean();
});

test('outcome trip a late successful save preserves edits typed during the request',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'hold'}));
 await page.locator('#leadOutcomeNote').fill('Отправленный текст');await page.locator('#saveOutcome').click();await expect.poll(()=>page.evaluate(()=>outcomeTripProbe.held.length)).toBe(1);
 await page.locator('#leadOutcomeNote').fill('Текст, набранный позже');await chooseOutcomeTrip(page,'12 марта');await page.evaluate(()=>outcomeTripProbe.release());
 await expect(page.locator('#leadOutcomeNote')).toHaveValue('Текст, набранный позже');await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('12 марта');await expect(page.locator('#saveOutcome')).toBeEnabled();expect(await s.writes()).toHaveLength(1);await s.clean();
});

for(const change of ['navigation','actor','generation'])test('outcome trip late response cannot commit UI after '+change,async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'hold'}));await page.locator('#leadOutcomeNote').fill('Запись первого клиента');await page.locator('#saveOutcome').click();await expect.poll(()=>page.evaluate(()=>outcomeTripProbe.held.length)).toBe(1);
 await page.evaluate(change=>{if(change==='navigation')outcomeTripProbe.move(12);else{if(change==='actor')WorkspaceV2.S.manager.id=8;else WorkspaceV2.S.authGeneration++;outcomeTripProbe.render()}},change);
 const before=await page.locator('#leadCard').innerHTML();await page.evaluate(()=>outcomeTripProbe.release());await page.waitForTimeout(50);expect(await page.locator('#leadCard').innerHTML()).toBe(before);expect(await s.writes()).toHaveLength(1);await s.clean();
});

test('outcome trip a changed profile requires explicit refresh and a new operation without overwriting local edits',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'conflict'}));
 await chooseOutcomeTrip(page,'12 марта');await page.locator('#leadOutcomeNote').fill('Сохранить мой комментарий');await page.locator('#saveOutcome').click();
 await expect(page.locator('#outcomeTripRefresh')).toBeVisible();await expect(page.locator('#saveOutcome')).toBeDisabled();expect(await s.writes()).toHaveLength(1);
 await page.evaluate(()=>{outcomeTripProbe.pipelines[11].outcome_trip.revision='9'.repeat(64);outcomeTripProbe.pipelines[11].outcome.note='Чужая свежая запись'});
 await page.locator('#outcomeTripRefresh').click();await expect(page.locator('#leadOutcomeNote')).toHaveValue('Сохранить мой комментарий');await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('12 марта');await expect(page.locator('#saveOutcome')).toBeEnabled();
 await page.locator('#saveOutcome').click();await expect.poll(async()=>(await s.writes()).length).toBe(2);const writes=await s.writes();expect(writes[1].outcome_trip.expected_revision).toBe('9'.repeat(64));expect(writes[1].outcome_trip.operation_id).not.toBe(writes[0].outcome_trip.operation_id);await s.clean();
});

test('outcome trip labels are inert text and a malformed available contract cannot authorize a save',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>{const t=outcomeTripProbe.pipelines[11].outcome_trip;t.choices[1].label='<img src=x onerror="window.outcomeTripInjected=true">';t.choices[1].summary='<script>window.outcomeTripInjected=true</script>';outcomeTripProbe.render()});
 await expect(page.locator('#leadOutcomeTrip')).toContainText('<img');await page.locator('#leadOutcomeTrip').selectOption(await page.locator('#leadOutcomeTrip option').evaluateAll(options=>options.find(option=>option.textContent.includes('<img')).value));
 expect(await page.evaluate(()=>window.outcomeTripInjected)).toBeUndefined();await expect(page.locator('#leadOutcomeTripSummary img,#leadOutcomeTripSummary script')).toHaveCount(0);
 await page.evaluate(()=>{outcomeTripProbe.pipelines[11].outcome_trip.revision='broken';outcomeTripProbe.render()});await page.locator('#leadOutcomeNote').fill('Не отправлять при некорректной ревизии');await expect(page.locator('#saveOutcome')).toBeDisabled();expect(await s.writes()).toEqual([]);await s.clean();
});

for(const mismatch of ['viewer','conversation'])test('outcome trip rejects a receipt for another '+mismatch,async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(mismatch=>outcomeTripProbe.writePlans.push({response:mismatch==='viewer'?{viewer_id:8}:{conversation_id:12}}),mismatch);
 await page.locator('#leadOutcomeNote').fill('Не заменять чужим подтверждением');await page.locator('#saveOutcome').click();
 if(mismatch==='viewer')await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(true);else await expect(page.locator('#outcomeTripCheck')).toBeVisible();
 await expect(page.locator('#outcomeSaveStatus')).not.toContainText('Результат сохранён');await expect(page.locator('#leadOutcomeNote')).toHaveValue('Не заменять чужим подтверждением');
 expect(await page.evaluate(()=>outcomeTripProbe.refreshes)).toBe(0);expect(await s.writes()).toHaveLength(1);await s.clean();
});

test('outcome trip a refreshed catalog never substitutes its latest version for the chosen saved version',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'conflict'}));
 await chooseOutcomeTrip(page,'12 марта');await page.locator('#leadOutcomeNote').fill('Выбранная поездка должна быть явной');await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeTripRefresh')).toBeVisible();
 await page.evaluate(()=>{const t=outcomeTripProbe.pipelines[11].outcome_trip;t.revision='9'.repeat(64);t.choices=t.choices.map(choice=>choice.trip_id==='b'.repeat(32)?{...choice,version:2,summary:'19 марта · новый состав'}:choice)});
 await page.locator('#outcomeTripRefresh').click();await expect(page.locator('#leadOutcomeTrip option:checked')).not.toContainText('19 марта');await expect(page.locator('#leadOutcomeNote')).toHaveValue('Выбранная поездка должна быть явной');
 await page.locator('#saveOutcome').click();expect(await s.writes()).toHaveLength(1);await expect(page.locator('#outcomeSaveStatus')).toContainText('Выберите актуальную поездку');
 await chooseOutcomeTrip(page,'19 марта');await page.locator('#saveOutcome').click();await expect.poll(async()=>(await s.writes()).length).toBe(2);
 const writes=await s.writes();expect(writes[1].outcome_trip).toMatchObject({expected_revision:'9'.repeat(64),trip_id:'b'.repeat(32),profile_version:2});expect(writes[1].outcome_trip.operation_id).not.toBe(writes[0].outcome_trip.operation_id);await s.clean();
});

const outcomeTripStorageKey='anytour-outcome-trip-v1:7:11';
async function unknownOutcomeTripRecord(page){
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'unknown',commit:false}));
 await chooseOutcomeTrip(page,'20 декабря');await page.locator('#leadOutcomeNote').fill('Точный черновик прежней операции');await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeTripCheck')).toBeVisible();
 return {s,command:(await s.writes())[0],stored:await page.evaluate(key=>sessionStorage.getItem(key),outcomeTripStorageKey)};
}
test('outcome trip same actor reload retains the exact command and requires another explicit receipt check',async({page})=>{
 const first=await unknownOutcomeTripRecord(page);expect(first.stored).toBeTruthy();expect(Buffer.byteLength(first.stored,'utf8')).toBeLessThanOrEqual(8192);expect(first.stored).not.toContain('"csrf"');
 await page.locator('#outcomeTripCheck').click();await expect(page.locator('#outcomeTripRetry')).toBeVisible();
 const reloaded=await setupOutcomeTripNative(page,{reload:true});await expect(page.locator('#outcomeTripCheck')).toBeVisible();await expect(page.locator('#outcomeTripRetry')).toBeHidden();await expect(page.locator('#saveOutcome')).toBeDisabled();
 await expect(page.locator('#leadOutcomeNote')).toHaveValue('Точный черновик прежней операции');await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('20 декабря');expect(await reloaded.writes()).toEqual([]);
 await page.locator('#outcomeTripCheck').click();await expect(page.locator('#outcomeTripRetry')).toBeVisible();expect(await reloaded.writes()).toEqual([]);
 await page.locator('#outcomeTripRetry').click();await expect(page.locator('#outcomeSaveStatus')).toContainText('Результат сохранён');expect(await reloaded.writes()).toEqual([first.command]);
 expect(await page.evaluate(key=>sessionStorage.getItem(key),outcomeTripStorageKey)).toBeNull();await reloaded.clean();
});
for(const corrupt of ['invalid JSON','oversized record','multibyte oversized record','wrong command conversation','invalid operation id'])test('outcome trip fences '+corrupt+' in saved recovery without an automatic write',async({page})=>{
 const first=await unknownOutcomeTripRecord(page);expect(first.stored).toBeTruthy();
 await page.evaluate(({key,corrupt})=>{const source=JSON.parse(sessionStorage.getItem(key));let saved;if(corrupt==='invalid JSON')saved='{broken';else if(corrupt==='oversized record')saved=' '.repeat(8193);else if(corrupt==='multibyte oversized record'){source.padding='я'.repeat(4200);saved=JSON.stringify(source);if(saved.length>=8192||new TextEncoder().encode(saved).byteLength<=8192)throw new Error('Invalid multibyte size fixture')}else{if(corrupt==='wrong command conversation')source.pending.command.conversation_id=12;else source.pending.command.outcome_trip.operation_id='not-an-operation';saved=JSON.stringify(source)}sessionStorage.setItem(key,saved)}, {key:outcomeTripStorageKey,corrupt});
 const reloaded=await setupOutcomeTripNative(page,{reload:true});await expect(page.locator('#outcomeTripCheck')).toBeHidden();await expect(page.locator('#outcomeTripRetry')).toBeHidden();await expect(page.locator('#leadOutcomeNote')).toHaveValue('');await expect(page.locator('#leadOutcomeTrip option:checked')).toHaveText('Поездка не определена');await expect(page.locator('#saveOutcome')).toBeDisabled();await expect(page.locator('#outcomeSaveStatus')).toContainText('Не удалось проверить незавершённую запись');expect(await reloaded.writes()).toEqual([]);await reloaded.clean();
});
test('outcome trip another actor cannot restore the earlier actors saved command or draft',async({page})=>{
 const first=await unknownOutcomeTripRecord(page);expect(first.stored).toBeTruthy();
 const other=await setupOutcomeTripNative(page,{actor:8,reload:true});await expect(page.locator('#outcomeTripCheck')).toBeHidden();await expect(page.locator('#leadOutcomeNote')).toHaveValue('');await expect(page.locator('#leadOutcomeTrip option:checked')).toHaveText('Поездка не определена');expect(await other.writes()).toEqual([]);
 expect(await page.evaluate(key=>sessionStorage.getItem(key),outcomeTripStorageKey)).toBe(first.stored);await page.locator('#leadOutcomeNote').fill('Правка другого сотрудника');await expect(page.locator('#saveOutcome')).toBeEnabled();await other.clean();
});

test('outcome trip storage quota failure blocks the first write before any command reaches the server',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>{const original=Storage.prototype.setItem;Storage.prototype.setItem=function(key,value){if(key.startsWith('anytour-outcome-trip-v1:'))throw new DOMException('Synthetic quota','QuotaExceededError');return original.call(this,key,value)}});
 await page.locator('#leadOutcomeNote').fill('Не отправлять без сохранения незавершённой записи');await page.locator('#saveOutcome').click();await expect(page.locator('#saveOutcome')).toBeDisabled();await expect(page.locator('#outcomeSaveStatus')).toContainText('Не удалось');expect(await s.writes()).toEqual([]);await s.clean();
});
test('outcome trip inaccessible recovery storage blocks writes after a fresh admitted read',async({page})=>{
 const first=await unknownOutcomeTripRecord(page);expect(first.stored).toBeTruthy();
 await page.addInitScript(()=>{const original=Storage.prototype.getItem;Storage.prototype.getItem=function(key){if(key.startsWith('anytour-outcome-trip-v1:'))throw new DOMException('Synthetic unavailable storage','SecurityError');return original.call(this,key)}});
 const reloaded=await setupOutcomeTripNative(page,{reload:true});await expect(page.locator('#saveOutcome')).toBeDisabled();await expect(page.locator('#outcomeSaveStatus')).toContainText('Не удалось проверить незавершённую запись');expect(await reloaded.writes()).toEqual([]);await reloaded.clean();
});

test('outcome trip an explicitly unsupported project retains the legacy outcome save without a fabricated binding',async({page})=>{
 const s=await setupOutcomeTripNative(page,{available:false});await page.evaluate(()=>{const S=WorkspaceV2.S;outcomeTripProbe.pipelines[11].outcome_trip.reason='unsupported_project';S.detail.conversation.project_key='another_project';S.detail.lead.pipeline=outcomeTripProbe.pipelines[11];WorkspaceV2LeadCard.render(S.detail.lead,S.detail.conversation)});
 await expect(page.locator('#leadOutcomeTrip')).toHaveCount(0);await page.locator('#leadOutcomeNote').fill('Существующий результат другого проекта');await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeSaveStatus')).toContainText('Результат сохранён');const writes=await s.writes();expect(writes).toHaveLength(1);expect(writes[0]).not.toHaveProperty('outcome_trip');expect(writes[0]).not.toHaveProperty('operation_id');await s.clean();
});

test('outcome trip recovered storage restores every later draft field while keeping the original sale command frozen',async({page})=>{
 const s=await setupOutcomeTripNative(page);await page.evaluate(()=>outcomeTripProbe.writePlans.push({kind:'unknown',commit:false}));
 await outcomeTripReadyForSale(page);await chooseOutcomeTrip(page,'20 декабря');await page.locator('#leadOutcomeNote').fill('Исходная продажа');await page.locator('#saveOutcome').click();await expect(page.locator('#outcomeTripCheck')).toBeVisible();const original=(await s.writes())[0];
 await page.locator('#leadSaleAmount').fill('275000');await page.locator('#leadSaleDate').fill('2026-11-12');await page.locator('#leadOutcomeNote').fill('Поздний черновик продажи');await chooseOutcomeTrip(page,'12 марта');
 await page.addInitScript(()=>{window.outcomeStorageBlocked=true;const original=Storage.prototype.getItem;Storage.prototype.getItem=function(key){if(window.outcomeStorageBlocked&&key.startsWith('anytour-outcome-trip-v1:'))throw new DOMException('Temporary fixture storage failure','SecurityError');return original.call(this,key)}});
 const restored=await setupOutcomeTripNative(page,{reload:true});await expect(page.locator('#outcomeSaveStatus')).toContainText('Не удалось проверить незавершённую запись');await expect(page.locator('#saveOutcome')).toBeDisabled();await expect(page.locator('#leadOutcome')).toHaveValue('open');await expect(page.locator('#leadSaleAmount')).toHaveValue('');await expect(page.locator('#leadSaleDate')).toHaveValue('');await expect(page.locator('#leadOutcomeNote')).toHaveValue('');
 await page.evaluate(()=>window.outcomeStorageBlocked=false);await page.locator('#outcomeTripRefresh').click();
 await expect(page.locator('#leadOutcome')).toHaveValue('won');await expect(page.locator('#leadSaleAmount')).toBeVisible();await expect(page.locator('#leadSaleAmount')).toHaveValue('275000');await expect(page.locator('#leadSaleDate')).toHaveValue('2026-11-12');await expect(page.locator('#leadOutcomeNote')).toHaveValue('Поздний черновик продажи');await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('12 марта');await expect(page.locator('#leadOutcomeStage')).toHaveValue('won');
 await expect(page.locator('#outcomeTripCheck')).toBeVisible();await expect(page.locator('#outcomeTripRetry')).toBeHidden();await expect(page.locator('#saveOutcome')).toBeDisabled();expect(await restored.writes()).toEqual([]);
 await page.locator('#outcomeTripCheck').click();await expect(page.locator('#outcomeTripRetry')).toBeVisible();await page.locator('#outcomeTripRetry').click();await expect(page.locator('#saveOutcome')).toBeEnabled();expect(await restored.writes()).toEqual([original]);
 await expect(page.locator('#leadSaleAmount')).toHaveValue('275000');await expect(page.locator('#leadSaleDate')).toHaveValue('2026-11-12');await expect(page.locator('#leadOutcomeNote')).toHaveValue('Поздний черновик продажи');await expect(page.locator('#leadOutcomeTrip option:checked')).toContainText('12 марта');await restored.clean();
});

test('outcome trip a late draft cannot overwrite a different stored command even with the same operation id',async({page})=>{
 const first=await unknownOutcomeTripRecord(page);expect(first.stored).toBeTruthy();
 const changed=await page.evaluate(key=>{const saved=JSON.parse(sessionStorage.getItem(key));saved.pending.command.note='Другая сохранённая команда с тем же номером операции';saved.draft.note='Не перезаписывать этот черновик';const raw=JSON.stringify(saved);sessionStorage.setItem(key,raw);return raw},outcomeTripStorageKey);
 await page.locator('#leadOutcomeNote').fill('Поздняя правка исходной формы');await expect(page.locator('#saveOutcome')).toBeDisabled();await expect(page.locator('#outcomeSaveStatus')).toContainText('Не удалось проверить незавершённую запись');
 expect(await page.evaluate(key=>sessionStorage.getItem(key),outcomeTripStorageKey)).toBe(changed);expect(await first.s.writes()).toEqual([first.command]);await expect(page.locator('#leadOutcomeNote')).toHaveValue('Поздняя правка исходной формы');
 await page.evaluate(command=>outcomeTripProbe.success(command),first.command);await page.locator('#outcomeTripCheck').click();
 await expect.poll(async()=>(await first.s.calls()).filter(call=>call.action==='outcome_operation').length).toBe(1);await expect(page.locator('#outcomeSaveStatus')).toContainText('Не удалось проверить незавершённую запись');await expect(page.locator('#saveOutcome')).toBeDisabled();
 expect(await page.evaluate(key=>sessionStorage.getItem(key),outcomeTripStorageKey)).toBe(changed);expect(await first.s.writes()).toEqual([first.command]);await first.s.clean();
});
for(const width of [390,1440])test('Manager2 reply editor confines native undo and redo to the current chat '+width,async({page})=>{
  await page.setViewportSize({width,height:844});
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page,11);await editorReady(page);
  await reply.focus();await page.keyboard.insertText('Текст Анны');
  await reply.press('Control+z');await expect(reply).toHaveValue('');
  await openLead(page,12);await editorReady(page);
  await reply.press('Control+Shift+z');
  expect(await reply.inputValue()).toBe('');
  await page.keyboard.insertText('Текст Алексея');
  await reply.press('Control+z');expect(await reply.inputValue()).toBe('');
  await reply.press('Control+Shift+z');expect(await reply.inputValue()).toBe('Текст Алексея');
  await openLead(page,11);await editorReady(page);
  for(const key of ['Control+z','Control+Shift+z','Control+Shift+z']){
    await reply.press(key);expect(await reply.inputValue()).toBe('');
  }
  await openLead(page,12);await editorReady(page);await expect(reply).toHaveValue('Текст Алексея');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 reply editor drops redo after reassignment even when the draft was empty',async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page);await editorReady(page);
  await reply.focus();await page.keyboard.insertText('До переназначения');
  await reply.press('Control+z');await expect(reply).toHaveValue('');
  for(const manager_id of [8,7]){
    s.setConversation(11,{manager_id});
    expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(true);
  }
  await expect(reply).toBeEnabled();await reply.press('Control+Shift+z');
  expect(await reply.inputValue()).toBe('');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 reply editor rejects unconfirmed history before autosave',async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page);await editorReady(page);
  await reply.focus();await page.keyboard.insertText('Оставить');
  const result=await reply.evaluate(el=>{
    let accepted=0;
    el.addEventListener('input',()=>accepted++);
    el.setSelectionRange(2,5);
    el.dispatchEvent(new InputEvent('beforeinput',{inputType:'historyUndo',bubbles:true}));
    el.value='Посторонний текст';
    el.dispatchEvent(new Event('input',{bubbles:true}));
    return [el.value,el.selectionStart,el.selectionEnd,accepted];
  });
  expect(result).toEqual(['Оставить',2,5,0]);
  await openLead(page,12);await editorReady(page);await openLead(page,11);await editorReady(page);
  await expect(reply).toHaveValue('Оставить');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

for(const ended of [false,true])test('Manager2 reply editor ignores a stale IME update after compositionend '+ended,async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page);await editorReady(page);
  await reply.dispatchEvent('compositionstart');
  await openLead(page,12);await editorReady(page);
  if(ended)await reply.dispatchEvent('compositionend');
  await reply.evaluate(el=>{
    el.value='Поздний ввод';
    el.dispatchEvent(new InputEvent('input',{inputType:'insertCompositionText',isComposing:true,bubbles:true}));
  });
  expect(await reply.inputValue()).toBe('');
  await reply.focus();await page.keyboard.insertText('Новый текст');
  await reply.press('Control+z');expect(await reply.inputValue()).toBe('');
  await reply.press('Control+Shift+z');expect(await reply.inputValue()).toBe('Новый текст');
  if(!ended)await reply.dispatchEvent('compositionend');
  await openLead(page,11);await editorReady(page);
  await openLead(page,12);await editorReady(page);await expect(reply).toHaveValue('Новый текст');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 reply editor keeps the original draft during an interrupted IME switch',async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page);await editorReady(page);
  await reply.fill('Оставить в первом чате');
  await reply.dispatchEvent('compositionstart');
  const pending=holdConversationRead(s,'detail',12);
  await page.evaluate(()=>{window.waitForSwitch=WorkspaceV2Conversation.open(12)});
  await expect.poll(pending.entered).toBe(true);
  await expect(reply).toBeDisabled();
  await reply.evaluate(el=>{
    el.value='Неактуальный ввод';
    el.dispatchEvent(new InputEvent('input',{inputType:'insertCompositionText',isComposing:true,bubbles:true}));
  });
  pending.release(503);
  expect(await page.evaluate(()=>window.waitForSwitch)).toBe(false);
  await expect(reply).toBeEnabled();
  expect(await reply.inputValue()).toBe('Оставить в первом чате');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 reply editor protects the new draft when composition ended before switching chats',async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page);await editorReady(page);
  await reply.dispatchEvent('compositionstart');
  await reply.dispatchEvent('compositionend');
  await openLead(page,12);await editorReady(page);
  await reply.fill('Черновик второго чата');
  const commit=async text=>reply.evaluate((el,value)=>{
    // Chromium normalizes unsupported insertFromComposition to an empty type.
    // Exercise an actual IME type in each engine.
    const final=new InputEvent('input',{inputType:'insertFromComposition',bubbles:true});
    const input=final.inputType?final:new InputEvent('input',{inputType:'insertCompositionText',bubbles:true});
    el.value=value;
    el.dispatchEvent(input);
  },text);
  await commit('Позднее завершение первого ввода');
  expect(await reply.inputValue()).toBe('Черновик второго чата');
  await reply.dispatchEvent('compositionstart');
  await reply.dispatchEvent('compositionend');
  await commit('Новый ввод');
  await openLead(page,11);await editorReady(page);await openLead(page,12);await editorReady(page);
  await expect(reply).toHaveValue('Новый ввод');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 reply editor preserves text after a handoff refusal and an uncancellable undo',async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page);await editorReady(page);
  await reply.fill('Черновик до отказа');
  s.setLifecycleHandler(async()=>({body:{ok:false,error:'not_owned',error_message:'Серверная причина'}}));
  await lifecycleAction(page,'Передать боту');
  await expect(lifecycleNotice(page)).toContainText('не назначен вам');
  await expect(reply).toBeEnabled();
  await expect(page.locator('#sendReply')).toBeDisabled();
  await reply.evaluate(el=>{
    el.dispatchEvent(new InputEvent('beforeinput',{inputType:'historyUndo',bubbles:true}));
    el.value='Неизвестное состояние';
    el.dispatchEvent(new Event('input',{bubbles:true}));
  });
  expect(await reply.inputValue()).toBe('Черновик до отказа');
  await expect(page.locator('#sendReply')).toBeDisabled();
  await openLead(page,12);await editorReady(page);await openLead(page,11);await editorReady(page);
  await expect(reply).toHaveValue('Черновик до отказа');
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});

test('Manager2 reply editor keeps a suspended draft on a late IME commit',async({page})=>{
  const s=await setup(page),reply=page.locator('#replyText');
  await openLead(page,12);await editorReady(page);
  await reply.fill('Текст второго чата');
  await openLead(page,11);await editorReady(page);
  await reply.dispatchEvent('compositionstart');
  await reply.dispatchEvent('compositionend');
  await openLead(page,12);await editorReady(page);
  await page.evaluate(()=>{
    WorkspaceV2.S.detail.delivery_failure={category:'suspended'};
    WorkspaceV2Conversation.syncComposer();
  });
  await expect(reply).toBeDisabled();
  await expect(reply).toHaveValue('Текст второго чата');
  await reply.evaluate(el=>{
    el.value='Ввод первого чата';
    el.dispatchEvent(new InputEvent('input',{inputType:'insertCompositionText',bubbles:true}));
  });
  expect(await reply.inputValue()).toBe('Текст второго чата');
  await expect(page.locator('#sendReply')).toBeDisabled();
  expect(s.sends).toEqual([]);expect(s.unexpected).toEqual([]);expect(s.errors).toEqual([]);
});
