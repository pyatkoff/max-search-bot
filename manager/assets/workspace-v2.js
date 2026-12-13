(function(){
function canonicalizeManagerUrl(){
  const path=String(location.pathname||'');
  if(!/\/index\.php$/.test(path))return;
  const canonical=path.replace(/index\.php$/,'')+location.search+location.hash;
  if(history?.replaceState)history.replaceState(history.state,'',canonical);
}
canonicalizeManagerUrl();
const S={csrf:'',manager:null,projects:[],filterSources:[],filterManagers:[],filterOptionsReady:false,current:0,queue:'waiting',viewMode:'list',leadProjectFilter:'*',leadSourceFilter:0,leadManagerFilter:'',leadStageFilter:'',leadTagFilter:0,leadOutcomeFilter:'',leadTaskFilter:'',leadSearch:'',pipeline:{stages:[],tags:[],outcomes:{},closeReasons:{}},detail:null,searchTimer:null,authExpired:false,authGeneration:0,workspaceBound:false,booting:false};
let catalogReady=Promise.resolve();
let logoutFlight=null;
let tokenCheck=null;
let initialIdentity=null;
const $=id=>document.getElementById(id);
function esc(v){const d=document.createElement('div');d.textContent=v??'';return d.innerHTML}
function showFatal(message){const box=$('inboxList');if(box){box.innerHTML=`<div class="empty"><strong>${esc(message)}</strong></div>`}const composer=$('composer');if(composer)composer.classList.add('hidden')}
function showStartupFailure(message='Не удалось загрузить рабочее место. Проверьте соединение и попробуйте ещё раз.'){
  const box=$('inboxList');
  if(box){box.innerHTML=`<div class="startupFailure" role="alert"><div class="startupFailureIcon" aria-hidden="true">↻</div><strong>Не удалось загрузить диалоги</strong><span>${esc(message)}</span><button id="managerStartupRetry" class="actionBtn primary" type="button">Попробовать снова</button></div>`;const retry=$('managerStartupRetry');if(retry)retry.onclick=async()=>{retry.disabled=true;retry.textContent='Пробуем…';await boot()}}
  const health=$('notificationStatus');if(health){health.className='notificationHealth warn';const text=health.querySelector('.notificationText');if(text)text.innerHTML='<strong>Нет связи с сервером</strong><span>Рабочее место не загружено</span>'}
  const composer=$('composer');if(composer)composer.classList.add('hidden');
}
function ensureAuthRecovery(){
  let overlay=$('managerAuthRecovery');
  if(overlay)return overlay;
  overlay=document.createElement('div');
  overlay.id='managerAuthRecovery';
  overlay.className='managerAuthRecovery hidden';
  overlay.innerHTML=`<div class="managerAuthCard" role="dialog" aria-modal="true" aria-labelledby="managerAuthTitle"><div class="managerAuthBrand">AnyTour</div><h2 id="managerAuthTitle">Вход для менеджера</h2><p id="managerAuthMessage" class="managerAuthMessage">Войдите в кабинет, чтобы открыть диалоги и задачи.</p><form id="managerAuthForm"><label for="managerAuthLogin">Логин</label><input id="managerAuthLogin" name="login" type="text" autocomplete="username" autocapitalize="none" spellcheck="false" required><label for="managerAuthPassword">Пароль</label><input id="managerAuthPassword" name="password" type="password" autocomplete="current-password" required><div id="managerAuthError" class="managerAuthError hidden" role="alert"></div><button id="managerAuthSubmit" type="submit">Войти</button></form><button id="managerAuthRetry" type="button" class="hidden">Проверить снова</button><button id="managerAuthChooseLogin" type="button" class="hidden">Войти с паролем</button></div>`;
  document.body.appendChild(overlay);
  $('managerAuthForm').addEventListener('submit',async e=>{e.preventDefault();await loginFromRecovery()});
  $('managerAuthRetry').onclick=()=>{if(tokenCheck)void verifyChangedToken(tokenCheck)};
  $('managerAuthChooseLogin').onclick=()=>{
    if(!tokenCheck||tokenCheck.pending)return;
    tokenCheck=null;showAuthRecovery('Введите логин и пароль.');$('managerAuthLogin').focus();
  };
  return overlay;
}
function showAuthRecovery(message=''){
  if(!S.authExpired){S.authGeneration++;window.WorkspaceV2Sound?.suspend();window.WorkspaceV2Conversation?.suspendForAuthRecovery()}
  window.WorkspaceV2QuickReplies?.resetSession();window.WorkspaceV2CustomerName?.resetSession();window.WorkspaceV2CustomerAvatar?.resetSession();
  window.WorkspaceV2PersonalWorkspace?.suspend();
window.WorkspaceV2InternalNotes?.suspend();
  window.WorkspaceV2ClientEvents?.suspend();
  window.WorkspaceV2ReplyQueue?.suspend();
  window.WorkspaceV2MediaRecovery?.suspend();
  window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ConversationMaterials?.reset();
  window.WorkspaceV2Assistant?.suspend();
  window.WorkspaceV2TourSelection?.suspend();
  S.authExpired=true;
  window.WorkspaceV2Inbox?.clearAiStatuses?.();
  const overlay=ensureAuthRecovery();
  const recovering=!!S.manager?.id;
  const checking=tokenCheck?.generation===S.authGeneration&&!S.logoutPending?tokenCheck:null;
  if(!checking)tokenCheck=null;
  $('managerAuthTitle').textContent=checking?'Проверка сеанса':'Вход для менеджера';
  $('managerAuthForm').classList.toggle('hidden',!!checking);
  $('managerAuthRetry').classList.toggle('hidden',!checking||checking.pending);
  $('managerAuthChooseLogin').classList.toggle('hidden',!checking||checking.pending);
  $('managerAuthMessage').textContent=message||(checking?(checking.pending?'Проверяем сеанс…':'Не удалось проверить сеанс.'):recovering?'Сессия менеджера истекла. Войдите снова, чтобы продолжить.':'Войдите в кабинет, чтобы открыть диалоги и задачи.');
  $('managerAuthSubmit').textContent=recovering?'Войти и продолжить':'Войти';
  $('managerAuthError').classList.add('hidden');
  $('managerAuthError').textContent='';
  $('managerAuthPassword').value='';
  overlay.classList.remove('hidden');
  document.body.classList.add('managerAuthOpen');
  const composer=$('composer');if(composer)composer.classList.add('hidden');
}
function hideAuthRecovery(){
  const overlay=$('managerAuthRecovery');if(overlay)overlay.classList.add('hidden');
  document.body.classList.remove('managerAuthOpen');
}
async function request(url,action,data={},options={}){
  if(S.logoutPending)throw new Error('logout_pending');
  if(S.authExpired){showAuthRecovery();throw new Error('unauthorized')}
  const generation=S.authGeneration;
  // Lifecycle actions pass their own signal covering both the write and refresh.
  const inboxList=action==='list'&&['pipeline-api.php','api.php','personal-workspace-api.php'].includes(url);
  if(!options.signal&&(inboxList||(url==='api.php'&&(action==='detail'||action==='me')))){
    const controller=typeof AbortController==='function'?new AbortController():null;
    return boundedRead(post(url,action,data,{signal:controller?.signal}),generation,controller,options);
  }
  return readResponse(post(url,action,data,options),generation,options);
}
async function boundedRead(response,generation,controller,options={}){
  let timer,expired=false;
  const bounded={...options,isCurrent:r=>!expired&&(!options.isCurrent||options.isCurrent(r))};
  try{
    // Include body parsing and revoke late responses before auth handling.
    const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{expired=true;reject(new Error('workspace_read_timeout'));controller?.abort()},20000)});
    return await Promise.race([readResponse(response,generation,bounded),deadline]);
  }finally{clearTimeout(timer)}
}
function post(url,action,data,options){
  return fetch(url,{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({action,csrf:S.csrf,...data}),...(options.signal?{signal:options.signal}:{})});
}
async function readResponse(response,generation,options={}){
  const r=await response;
  const j=await r.json().catch(()=>({ok:false,error:'invalid_response'}));
  if(generation!==S.authGeneration)return{ok:false,error:'stale_session'};
  // An abort during body parsing must have the same effect as an aborted fetch.
  if(options.signal?.aborted)throw options.signal.reason||new Error('request_aborted');
  // A read owner can revoke an obsolete response before global auth handling.
  if(options.isCurrent&&!options.isCurrent(r))return{ok:false,error:'stale_context'};
  if(r.status===401){showAuthRecovery();throw new Error('unauthorized')}
  if(r.status===403&&j?.error==='csrf'){
    void recoverChangedToken();
    return{...j,ok:false,http_status:r.status};
  }
  if(!r.ok)return{...j,ok:false,http_status:r.status};
  return j;
}
function recoverChangedToken(){
  if(S.authExpired||S.logoutPending)return;
  const check={managerId:Number(S.manager?.id||0),token:S.csrf,generation:S.authGeneration+1,pending:false};
  tokenCheck=check;
  void verifyChangedToken(check);
}
async function readSessionIdentity(){
  const controller=typeof AbortController==='function'?new AbortController():null;
  let timer;
  try{
    const read=post('api.php','me',{},{signal:controller?.signal}).then(async response=>({status:response.status,me:response.ok?await response.json():null}));
    const timeout=new Promise((_,reject)=>{timer=setTimeout(()=>{controller?.abort();reject(new Error('identity_timeout'))},12000)});
    return await Promise.race([read,timeout]);
  }finally{clearTimeout(timer)}
}
async function verifyChangedToken(check){
  if(tokenCheck!==check||check.pending)return;
  check.pending=true;showAuthRecovery();
  const current=()=>tokenCheck===check&&S.authExpired&&S.authGeneration===check.generation&&!S.logoutPending;
  try{
    // Verify identity; never replay the rejected command. The selected chat
    // still passes its ordinary authorization read before composing resumes.
    const {status,me}=await readSessionIdentity();
    if(!current())return;
    if(status===401){tokenCheck=null;showAuthRecovery();return}
    if(me?.ok&&Number(me.manager?.id)>0&&typeof me.csrf==='string'&&me.csrf){
      if(Number(me.manager.id)!==check.managerId){tokenCheck=null;showAuthRecovery('Аккаунт этой вкладки изменился. Войдите снова.');return}
      if(me.csrf!==check.token){tokenCheck=null;await resumeAuthenticated(me);return}
    }
  }catch(error){}
  if(current()){check.pending=false;showAuthRecovery('Не удалось подтвердить сеанс. Проверьте соединение и повторите.')}
}
const api=(action,data={},options)=>request('api.php',action,data,options);
const pipe=(action,data={},options)=>request('pipeline-api.php',action,data,options);
const notificationEvents=cursor=>request('notification-events.php','poll',{cursor});
// Other tabs may still display a previous login. A signal only closes those views.
// Login and logout must continue even if this browser cannot notify peers.
function invalidateManagerViews(){
  let channel;
  try{
    channel=new BroadcastChannel('anytour.manager.session.v1');
    channel.postMessage(null);
  }catch{}finally{try{channel?.close()}catch{}}
}
function logout(){
  if(logoutFlight)return logoutFlight;
  const csrf=S.csrf;
  if(S.authExpired)S.authGeneration++;
  invalidateManagerViews();
  showAuthRecovery('Завершаем сеанс…');
  S.logoutPending=true;$('managerAuthSubmit').disabled=true;
  logoutFlight=(async()=>{
    try{
      // Auth recovery locks protected work immediately; only this captured
      // CSRF request may finish the existing session. Never replay an action.
      const r=await fetch('api.php',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({action:'logout',csrf})});
      const j=await r.json().catch(()=>null);
      if(r.status!==401&&(!r.ok||j?.ok!==true))throw new Error('logout_unconfirmed');
      window.WorkspaceV2Conversation?.resetForIdentityChange();
      window.WorkspaceV2Media?.resetDrafts?.();
      S.manager=null;S.csrf='';S.projects=[];S.current=0;S.detail=null;
      ['inboxList','kanbanBoard','leadCard'].forEach(id=>$(id)?.replaceChildren());
      $('managerName').textContent='Кабинет менеджера';
      $('managerAuthLogin').value='';
      showAuthRecovery('Вы вышли из аккаунта.');
      // A fresh shell drops every in-memory module and any conversation URL.
      history.replaceState(null,'',location.pathname+location.search);
      location.reload();
      return{ok:true};
    }catch(e){
      showAuthRecovery('Не удалось подтвердить выход. Проверьте соединение и повторите попытку.');
      return{ok:false,error:'logout_unconfirmed'};
    }finally{invalidateManagerViews();S.logoutPending=false;logoutFlight=null;$('managerAuthSubmit').disabled=false}
  })();
  return logoutFlight;
}
function statusText(s){return{ai:'С ботом',waiting_manager:'Ждёт менеджера',manager:'У менеджера',closed:'Диалог закрыт'}[s]||s||''}
function outcomeText(s){return S.pipeline.outcomes[s]||{open:'В работе',won:'Продажа',lost:'Отказ'}[s]||'В работе'}
function formatWait(seconds){const s=Math.max(0,Number(seconds||0));if(s<60)return'<1 мин';const m=Math.floor(s/60);if(m<60)return`${m} мин`;const h=Math.floor(m/60),r=m%60;return`${h} ч${r?` ${r} мин`:''}`}
function val(v){return(v===null||v===undefined||v==='')?'—':String(v)}
function tripField(label,value){return`<div class="field"><span class="label">${esc(label)}</span><span class="value">${esc(val(value))}</span></div>`}
function applyIdentity(me){
  S.csrf=me.csrf||'';S.manager=me.manager||null;S.projects=Array.isArray(me.projects)?me.projects:[];
  window.WorkspaceV2Sound?.activate(S.manager?.id);
  window.WorkspaceV2PersonalWorkspace?.activate(S.manager?.id);
window.WorkspaceV2InternalNotes?.activate(S.manager?.id);
  window.WorkspaceV2ClientEvents?.activate(S.manager?.id);
  window.WorkspaceV2ReplyQueue?.activate(S.manager?.id);
  window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ConversationMaterials?.reset();
  window.WorkspaceV2Assistant?.activate(S.manager?.id);
  window.WorkspaceV2TourSelection?.activate(S.manager?.id);
  window.WorkspaceV2MediaRecovery?.activate(S.manager?.id);
  window.WorkspaceV2Media?.init();window.WorkspaceV2Media?.configure(S.csrf,S.current||0);
  if(S.manager){$('managerName').textContent=(S.manager.display_name||S.manager.login);const adminLink=$('adminLink');if(adminLink)adminLink.classList.toggle('hidden',S.manager.role!=='admin')}
}
function filterScope(){return JSON.stringify([S.queue,S.leadProjectFilter,S.leadSourceFilter,S.leadManagerFilter,S.leadStageFilter,S.leadTagFilter,S.leadOutcomeFilter,S.leadTaskFilter,S.leadSearch])}
async function loadCatalog(){
  const generation=S.authGeneration;
  // Card editors need the catalog, independently of the Inbox directories.
  const ready=pipe('catalog').catch(()=>null).then(cat=>{
    if(generation!==S.authGeneration||S.authExpired)return;
    if(cat?.ok)S.pipeline={stages:cat.stages||[],tags:cat.tags||[],outcomes:cat.outcomes||{},closeReasons:cat.close_reasons||{}};
  });
  const filters=pipe('filter_options').catch(()=>null);
  // Reconcile saved list criteria once both metadata reads have settled.
  void Promise.all([ready,filters]).then(([,filterOptions])=>{
    if(generation!==S.authGeneration||S.authExpired)return;
    if(filterOptions?.ok&&filterOptions.filters){const f=filterOptions.filters;S.projects=Array.isArray(f.projects)?f.projects:S.projects;S.filterSources=Array.isArray(f.sources)?f.sources:[];S.filterManagers=Array.isArray(f.managers)?f.managers:[];S.filterOptionsReady=true}else{S.filterSources=[];S.filterManagers=[];S.filterOptionsReady=false}
    const previousScope=filterScope();
    window.WorkspaceV2Filters?.render();
    // Only a removed/invalid saved criterion needs a new list. Metadata arriving
    // late must not reopen the conversation or replace the reply editor.
    if(previousScope!==filterScope())void window.WorkspaceV2Inbox?.load({preserveScroll:true}).catch(()=>{});
  }).catch(()=>{});
  return ready;
}
async function applyCustomerName(name,context){
  const current=window.WorkspaceV2Conversation?.captureReplyContext?.();
  if(S.authExpired||!name||!context||!current||['conversationId','managerId','authGeneration','openGeneration'].some(key=>Number(context[key])!==Number(current[key]))||Number(context.customerId)!==Number(S.detail?.conversation?.customer_id)||Number(name.customer_id)!==Number(context.customerId))return false;
  const c=S.detail.conversation;
  if(Number(name.version)<Number(c.customer_name_version||0))return false;
  Object.assign(c,{display_name:name.display_name,original_display_name:name.original_display_name,working_name:name.working_name,customer_name_version:Number(name.version||0)});
  window.WorkspaceV2Conversation?.renderHeader(c);
  const hero=$('leadCard')?.querySelector('.leadHeroName');if(hero)hero.textContent=c.display_name||'Турист';
  window.WorkspaceV2CustomerName?.enhanceCard(c);window.WorkspaceV2CustomerAvatar?.enhanceCard(c);
  // Refresh only the selected list/board. Reopening the transcript/card would
  // overwrite unfinished task/outcome editors and disturb the reply viewport.
  await window.WorkspaceV2Inbox?.load({preserveScroll:true});return true;
}
function bindWorkspaceOnce(){
  if(S.workspaceBound)return;
  window.WorkspaceV2Filters?.bind();window.WorkspaceV2Conversation?.bind();window.WorkspaceV2Inbox?.bind();window.WorkspaceV2Kanban?.bind();window.WorkspaceV2Mobile?.bind();window.WorkspaceV2Shortcuts?.bind();window.WorkspaceV2QuickReplies?.bind();window.WorkspaceV2PersonalWorkspace?.bind();
window.WorkspaceV2InternalNotes?.bind();
  window.WorkspaceV2ClientEvents?.bind();
  window.WorkspaceV2ReplyQueue?.bind();
  window.WorkspaceV2MessageNavigation?.bind();
  window.WorkspaceV2ConversationMaterials?.bind();
  window.WorkspaceV2Assistant?.bind();
  S.workspaceBound=true;window.WorkspaceV2CustomerName?.configure({onUpdated:applyCustomerName});
}
async function refreshNotificationHealth(generation,managerId){
  const stillAuthenticated=()=>!S.authExpired&&S.authGeneration===generation&&Number(S.manager?.id||0)===managerId;
  try{
    await window.WorkspaceV2Notifications?.init();
    if(stillAuthenticated())await window.WorkspaceV2Notifications?.refresh();
  }catch(e){}
}
function notificationConversationId(){
  const id=Number(/^#conversation=([1-9]\d*)$/.exec(String(location.hash||''))?.[1]||0);
  return Number.isSafeInteger(id)?id:0;
}
function notificationUrl(id=0){history.replaceState(history.state,'',location.pathname+location.search+(id?'#conversation='+id:''))}
function discardNotificationIntent(){if(notificationConversationId())notificationUrl()}
function openNotificationConversation(id){
  if(!Number.isSafeInteger(id)||id<=0)return false;
  if(!S.manager?.id||!S.csrf||S.authExpired){
    // Keep only the explicit URL intent until canonical authentication settles.
    notificationUrl(id);return false;
  }
  const alreadyVisible=Number(S.current)===id&&window.WorkspaceV2Mobile?.getScreen?.()==='conversation';
  return window.WorkspaceV2Conversation?.open(id,{preserveHistory:true,preserveMessageScroll:true,preserveAttachment:true,mobileHistory:alreadyVisible?'none':'push'});
}
async function resumeAuthenticated(me){
  const previousId=Number(S.manager?.id||0),sameIdentity=previousId>0&&previousId===Number(me.manager?.id||0),recovering=S.authExpired;
  const conversationId=recovering&&sameIdentity?Number(S.current||0):0,conversationGeneration=window.WorkspaceV2Conversation?.getOpenGeneration();
  const notificationId=notificationConversationId();
  // A known account change discards the old intent before any new-account read.
  if(notificationId&&previousId&&!sameIdentity)notificationUrl();
  S.authGeneration++;
  if(previousId&&!sameIdentity){
    window.WorkspaceV2Conversation?.resetForIdentityChange();
    window.WorkspaceV2Media?.resetDrafts?.();
    window.WorkspaceV2QuickReplies?.resetSession();window.WorkspaceV2CustomerName?.resetSession();window.WorkspaceV2CustomerAvatar?.resetSession();
    $('inboxList')?.replaceChildren();$('kanbanBoard')?.replaceChildren();$('leadCard')?.replaceChildren();
    window.WorkspaceV2Mobile?.showInbox({historyMode:'replace'});
  }
  S.authExpired=false;hideAuthRecovery();applyIdentity(me);
  const generation=S.authGeneration,managerId=Number(S.manager?.id||0);
  const stillAuthenticated=()=>!S.authExpired&&S.authGeneration===generation&&Number(S.manager?.id||0)===managerId;
  const savedConversationId=window.WorkspaceV2Conversation?.activateReplySession(S.manager?.id);
  S.filterSources=[];S.filterManagers=[];S.filterOptionsReady=false;
  window.WorkspaceV2Filters?.render({pending:true});bindWorkspaceOnce();
  // Read-only directories are optional startup work. Saved criteria already
  // apply to the first list; reconcile them when the directories arrive.
  catalogReady=loadCatalog().catch(()=>{});
  // Personal reply shortcuts load independently; they must not delay the Inbox.
  void window.WorkspaceV2QuickReplies?.configure?.();
  // Native push registration and its health request must not hold the Inbox or
  // a recovered conversation behind a slow/unavailable notification provider.
  void refreshNotificationHealth(generation,managerId);
  const inbox=window.WorkspaceV2Inbox?.load({preserveScroll:true}).catch(()=>{});
  // A restored or recovered chat is authorized by its own detail request.
  // An explicit notification keeps its existing startup order.
  const restoringChat=!notificationId&&(conversationId||(savedConversationId&&!S.current));
  await (restoringChat?undefined:inbox);
  if(!stillAuthenticated())return;
  // Keep the explicit target through expiry before startup becomes usable.
  if(notificationId&&notificationConversationId()===notificationId)notificationUrl();
  if(notificationId&&(!previousId||sameIdentity)&&window.WorkspaceV2Conversation?.getOpenGeneration()===conversationGeneration)await openNotificationConversation(notificationId);
  else if(conversationId&&!S.authExpired&&Number(S.current)===conversationId&&window.WorkspaceV2Conversation?.getOpenGeneration()===conversationGeneration)await window.WorkspaceV2Conversation?.open(conversationId,{preserveMessageScroll:true,mobileHistory:'none',preserveAttachment:true});
  else if(savedConversationId===window.WorkspaceV2Conversation?.getSavedSelection()&&savedConversationId&&!S.authExpired&&!S.current&&window.WorkspaceV2Conversation?.getOpenGeneration()===conversationGeneration)await window.WorkspaceV2Conversation?.open(savedConversationId,{restoreSession:true,mobileHistory:window.WorkspaceV2Mobile?.reloadHistoryMode?.()||'none'});
}
async function loginFromRecovery(){
  if(S.logoutPending)return;
  const login=$('managerAuthLogin').value.trim(),password=$('managerAuthPassword').value;
  const submit=$('managerAuthSubmit'),error=$('managerAuthError');
  if(!login||!password)return;
  invalidateManagerViews();
  tokenCheck=null;
  const submitLabel=submit.textContent;
  const generation=S.authGeneration;
  submit.disabled=true;submit.textContent='Входим…';error.classList.add('hidden');
  try{
    const r=await fetch('api.php',{method:'POST',headers:{'Content-Type':'application/json'},credentials:'same-origin',body:JSON.stringify({action:'login',login,password})}).finally(invalidateManagerViews);
    const j=await r.json().catch(()=>({ok:false,error:'invalid_response'}));
    if(generation!==S.authGeneration||S.logoutPending)return;
    if(!r.ok||!j?.ok){error.textContent=r.status===401?'Неверный логин или пароль.':'Не удалось войти. Проверьте соединение и попробуйте ещё раз.';error.classList.remove('hidden');return}
    await resumeAuthenticated(j);
  }catch(e){error.textContent='Нет связи с сервером. Попробуйте ещё раз.';error.classList.remove('hidden')}
  finally{submit.disabled=!!S.logoutPending;submit.textContent=submitLabel}
}
async function boot(){
  if(S.booting)return;
  S.booting=true;
  try{
    const firstRead=initialIdentity;
    initialIdentity=null;
    const generation=firstRead?.generation??S.authGeneration;
    const me=await (firstRead?boundedRead(firstRead.response,generation,firstRead.controller):api('me')).catch(()=>null);
    if(generation!==S.authGeneration)return;
    if(!me?.ok){if(!S.authExpired)showStartupFailure();return}
    await resumeAuthenticated(me);
  }catch(e){if(!S.authExpired)showStartupFailure()}
  finally{S.booting=false}
}
// Start only the first identity read while the Manager2 feature scripts load.
if(document.currentScript?.hasAttribute('data-early-identity')){
  const controller=typeof AbortController==='function'?new AbortController():null;
  const response=post('api.php','me',{},{signal:controller?.signal});
  // A fast rejection is consumed by boot's normal retry UI once modules are ready.
  response.catch(()=>{});
  initialIdentity={response,controller,generation:S.authGeneration};
}
window.WorkspaceV2={S,$,esc,api,pipe,request,notificationEvents,statusText,outcomeText,formatWait,val,tripField,boot,logout,showFatal,showAuthRecovery,showStartupFailure,openNotificationConversation,discardNotificationIntent,whenCatalogReady:()=>catalogReady};
})();
