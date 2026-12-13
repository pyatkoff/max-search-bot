(function(){
const W=window.WorkspaceV2,{S,$,esc,pipe,api,statusText,outcomeText,formatWait}=W;
let bound=false,loadSeq=0,queueCountSeq=0,refreshTimer=null,refreshScope=null,aiExpiryTimer=null;
const AUTO_REFRESH_MS=15000;
function aiStatusMeta(c){
 const id=Number(c?.id),manager=Number(S.manager?.id||0),state=String(c?.ai_preparation_status||'');
 if(S.authExpired||!Number.isSafeInteger(id)||id<=0||manager<=0||c?.delivery_failure_category==='suspended'||(S.manager?.role!=='admin'&&!(c?.status==='manager'&&Number(c.manager_id)===manager)))return null;
 const labels={ready:['AI подготовлен','Есть сохранённый ответ; актуальность проверим при открытии'],pending:['AI готовится','Подготовка запрошена; актуальность проверим при открытии'],recommendation:['AI: рекомендации','Есть сохранённые рекомендации; актуальность проверим при открытии']};
 if(!Object.hasOwn(labels,state))return null;const copy=labels[state];
 const expires=window.ManagerTime?.parse?.(c.ai_preparation_expires_at)?.getTime?.();
 if(!Number.isFinite(expires)||expires<=Date.now())return null;
 return {id:'leadAiStatus-'+id,state,label:copy[0],title:copy[1],expires};
}
function aiStatusChip(c){const meta=aiStatusMeta(c);return meta?`<span id="${meta.id}" class="leadAiStatus ${meta.state}" data-ai-status="${meta.state}" data-ai-status-expires="${meta.expires}" title="${esc(meta.title)}">${meta.label}</span>`:''}
function aiStatusBadges(){return [...($('inboxList')?.querySelectorAll?.('.leadAiStatus')||[])].filter(node=>String(node.className||'').split(/\s+/).includes('leadAiStatus'))}
function removeAiStatus(badge){
 const row=badge.closest?.('.leadItem'),record=row&&rowViews.get(row);if(record)record.signature=null;
 for(const node of [row,row?.querySelector('.m2RowOpen')]){
  const described=node?.getAttribute?.('aria-describedby');if(!described)continue;
  const remaining=described.split(/\s+/).filter(id=>id!==badge.id).join(' ');if(remaining)node.setAttribute('aria-describedby',remaining);else node.removeAttribute('aria-describedby');
 }
 const meta=badge.parentElement;badge.remove();if(meta?.classList.contains('m2ChatMeta')&&!meta.childNodes.length)meta.remove();
}
function expireAiStatuses(all=false){
 const badges=aiStatusBadges(),expired=badges.filter(node=>all||!Number.isFinite(Number(node.dataset.aiStatusExpires))||Number(node.dataset.aiStatusExpires)<=Date.now());
 if(!expired.length)return;
 const box=$('inboxList'),top=box.scrollTop,rect=box.getBoundingClientRect(),anchor=top>2?[...box.querySelectorAll('.leadItem')].find(node=>node.getBoundingClientRect().bottom>rect.top+1):null,offset=anchor?.getBoundingClientRect().top;
 expired.forEach(removeAiStatus);
 setListScrollTop(box,top);if(anchor?.isConnected)setListScrollTop(box,box.scrollTop+anchor.getBoundingClientRect().top-offset);
}
function clearAiStatuses(){window.clearTimeout?.(aiExpiryTimer);aiExpiryTimer=null;expireAiStatuses(true)}
function syncAiStatusExpiry(){
 window.clearTimeout?.(aiExpiryTimer);aiExpiryTimer=null;
 if(S.authExpired||!S.manager?.id){expireAiStatuses(true);return}
 expireAiStatuses();const badges=aiStatusBadges();if(!badges.length)return;
 const next=Math.min(...badges.map(node=>Number(node.dataset.aiStatusExpires))),account=JSON.stringify([S.manager.id,S.authGeneration]);
 aiExpiryTimer=window.setTimeout?.(()=>{aiExpiryTimer=null;if(account!==JSON.stringify([S.manager?.id,S.authGeneration]))clearAiStatuses();else syncAiStatusExpiry()},Math.min(2147483647,Math.max(1,next-Date.now())));
}
function currentRefreshScope(){
  const generation=S.authGeneration,managerId=Number(S.manager?.id||0);
  if(!refreshScope||refreshScope.generation!==generation||refreshScope.managerId!==managerId)refreshScope={generation,managerId,pendingLoads:0,automatic:null,lastAutoRefreshAt:0};
  return refreshScope;
}
function waitUrgency(waiting,seconds){if(!waiting)return'';seconds=Number(seconds||0);if(seconds>=300)return'urgent';if(seconds>=180)return'warn';return'normal'}
function replyWaitMeta(c){
 const projected=Object.prototype.hasOwnProperty.call(c||{},'reply_wait_age_seconds');
 // The new queue flag covers initial and recurring waits. Raw first-reply
 // metrics remain independent, including after an explicit no-reply decision.
 const waiting=c?.delivery_failure_category!=='suspended'&&(projected?Number(c?.awaiting_manager_reply)===1:Number(c?.awaiting_first_reply)===1);
 if(!waiting)return {waiting:false,known:false,seconds:null,urgency:'',label:'',description:''};
 const raw=projected?c.reply_wait_age_seconds:c.wait_age_seconds;
 const seconds=typeof raw==='number'?raw:!projected&&typeof raw==='string'&&/^\d+$/.test(raw)?Number(raw):null;
 const known=(!projected||c.reply_wait_time_known===true)&&Number.isSafeInteger(seconds)&&seconds>=0;
 const label=known?formatWait(seconds):'Время неизвестно';
 return {waiting:true,known,seconds:known?seconds:null,urgency:known?waitUrgency(true,seconds):'',label,
  description:known?'Ожидание ответа: '+label:'Ожидание ответа: время начала неизвестно'};
}
function formatTaskDue(value){return window.ManagerTime.format(value)}
function formatLastActivity(value){return window.ManagerTime.format(value,{separator:' · '})}
function formatSaleAmount(value){const n=Number(value);if(!Number.isFinite(n)||n<=0)return'';return `${new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(n)} ₽`}
function formatSaleDate(value){const s=String(value||'').trim(),m=s.match(/^(\d{4})-(\d{2})-(\d{2})$/);return m?`${m[3]}.${m[2]}.${m[1]}`:s}
function saleSummary(c){if(String(c?.lead_outcome||'open')!=='won')return'';const amount=formatSaleAmount(c?.lead_sale_amount),date=formatSaleDate(c?.lead_sale_date);return [amount,date].filter(Boolean).join(' · ')}
function hiddenTaskUrgency(c){const operational=String(c?.operational_task_due_state||''),projected=String(c?.next_task_due_state||''),projectedOverdue=Number(c?.next_task_overdue||0)===1||c?.next_task_overdue===true;if(operational==='overdue'&&!projectedOverdue&&projected!=='overdue')return'overdue';if(operational==='today'&&!projectedOverdue&&!['overdue','today'].includes(projected))return'today';return''}
function hiddenTaskUrgencyChip(c){const state=hiddenTaskUrgency(c);if(state==='overdue')return'<span class="leadTaskCompact overdue taskUrgencyAttention" title="У клиента есть другая просроченная открытая задача">⏰ Ещё есть просроченная</span>';if(state==='today')return'<span class="leadTaskCompact today taskUrgencyAttention" title="У клиента есть другая открытая задача на сегодня">● Ещё есть на сегодня</span>';return''}
function taskSectionMeta(c){if(c?.delivery_failure_category!=='suspended'&&Number(c?.awaiting_manager_reply||0)===1)return{key:'reply',label:'Ждут ответа'};const due=String(c?.operational_task_due_state||c?.next_task_due_state||'none');if(due==='closed')return{key:'closed',label:'Закрытые диалоги'};if(due==='overdue')return{key:'overdue',label:'Просрочено'};if(due==='today')return{key:'today',label:'Сегодня'};if(due==='upcoming')return{key:'upcoming',label:'Запланировано'};if(due==='unscheduled')return{key:'unscheduled',label:'Без срока'};return{key:'none',label:'Без задачи'}}
function initials(name){const parts=String(name||'Турист').trim().split(/\s+/).filter(Boolean);return parts.slice(0,2).map(x=>x.charAt(0).toUpperCase()).join('')||'Т'}
function messagePreview(text,senderType,displayText){text=String(displayText||text||'');if(senderType!=='ai')return text;return text.replace(/<b>([^<>]*)<\/b>/g,'$1')}
function originText(c){const origin=String(c?.origin_label||'').trim(),hasSourceId=Object.prototype.hasOwnProperty.call(c||{},'source_id'),unresolved=hasSourceId&&Number(c.source_id||0)<=0;if(unresolved&&!origin.includes('Источник не определён'))return[origin,'⚠ Источник не определён'].filter(Boolean).join(' · ');return origin}
function contactOwnerSignals(c){const phone=String(c?.contact_phone||'').trim(),email=String(c?.contact_email||'').trim(),manager=String(c?.manager_name||'').trim(),parts=[];if(phone)parts.push(`<span class="leadContactSignal" title="Телефон туриста">☎ ${esc(phone)}</span>`);else if(email)parts.push(`<span class="leadContactSignal" title="Email туриста">✉ ${esc(email)}</span>`);parts.push(`<span class="leadManagerSignal${manager?'':' unassigned'}" title="Ответственный менеджер">👤 ${esc(manager||'Не назначен')}</span>`);return`<div class="leadContextRow">${parts.join('')}</div>`}
function renderQueueCount(queue,meta){const button=document.querySelector(`.queueTabs button[data-q="${queue}"]`);if(!button)return;let badge=button.querySelector('.queueCount');if(!badge){badge=document.createElement('span');badge.className='filtersCount queueCount';badge.setAttribute('aria-hidden','true');button.appendChild(badge)}const count=Math.max(0,Number(meta?.count||0));badge.textContent=String(count);badge.classList.remove('hidden');const unread=Math.max(0,Number(meta?.unread||0));const labels={waiting:'Новые',requested:'Запросили менеджера',mine:'Мои'};const label=labels[queue]||queue;button.setAttribute('aria-label',`${label}: ${count}${unread?`, непрочитанных сообщений: ${unread}`:''}`);button.title=unread?`Всего диалогов: ${count} · непрочитанных сообщений: ${unread}`:`Всего диалогов: ${count}`}
async function refreshQueueCounts(known=null){
 const seq=++queueCountSeq,payload={project_key:S.leadProjectFilter||'*'};
 const actor=S.manager?.id,generation=S.authGeneration;
 if(window.Manager2Presentation&&!document.querySelector('.queueTabs button[data-q="requested"]')){
   payload.scope='inbox_tabs';
   if(known&&known.project_key===payload.project_key&&['waiting','mine'].includes(known.queue)
      &&Number.isSafeInteger(known.count)&&known.count>=0&&Number.isSafeInteger(known.unread)&&known.unread>=0){
     renderQueueCount(known.queue,known);
     payload.only_tab=known.queue==='waiting'?'mine':'waiting';
   }
 }
 let j;try{j=await api('counts',payload)}catch(e){return false}
 if(seq!==queueCountSeq||S.authExpired||actor!==S.manager?.id||generation!==S.authGeneration||payload.project_key!==(S.leadProjectFilter||'*')||!j?.ok||!j.counts)return false;
 if(j.counts.waiting)renderQueueCount('waiting',j.counts.waiting);
 if(j.counts.requested)renderQueueCount('requested',j.counts.requested);
 if(j.counts.mine)renderQueueCount('mine',j.counts.mine);
 return true;
}
function ensureLoadStatus(){let el=$('inboxLoadStatus');if(el)return el;const box=$('inboxList');if(!box?.parentNode)return null;el=document.createElement('div');el.id='inboxLoadStatus';el.className='inboxLoadStatus hidden';el.setAttribute('role','status');el.setAttribute('aria-live','polite');box.parentNode.insertBefore(el,box);return el}
function setLoadStatus(text='',kind='',retry=false){const el=ensureLoadStatus();if(!el)return;el.replaceChildren();el.className='inboxLoadStatus'+(kind?' '+kind:'')+(text?'':' hidden');if(!text)return;const copy=document.createElement('span');copy.textContent=text;el.appendChild(copy);if(retry){const b=document.createElement('button');b.type='button';b.textContent='Повторить';b.onclick=()=>load({preserveScroll:true});el.appendChild(b)}}
function setInboxBusy(value){const busy=!!value;[$('inboxList'),$('kanbanBoard')].forEach(el=>{if(el)el.setAttribute('aria-busy',busy?'true':'false')})}
function setDataStale(value){const stale=!!value;[$('inboxList'),$('kanbanBoard')].forEach(el=>{if(!el)return;el.classList.toggle('inboxDataStale',stale);if(stale)el.dataset.stale='true';else delete el.dataset.stale});if(stale)clearAiStatuses()}
function hasRenderedData(){if(S.viewMode==='kanban')return !!document.querySelector('#kanbanBoard .kanbanCard');return !!document.querySelector('#inboxList .leadItem')}
function setQueue(queue,{reload=false,personal=false}={}){queue=String(queue||'waiting');const button=document.querySelector(`.queueTabs button[data-q="${queue}"]`);if(!button)return false;if(!personal)window.WorkspaceV2PersonalWorkspace?.clearSelection();else window.WorkspaceV2Kanban?.setMode('list');document.querySelectorAll('.queueTabs button[data-q]').forEach(x=>x.classList.toggle('active',x===button));S.queue=queue;refreshSelectionScope();window.Manager2Presentation?.syncNavigation();if(reload)return load({preserveScroll:false});return true}
function mobileDetailVisible(){
  const screen=$('workspaceRoot')?.dataset.mobileScreen;
  return !!window.Manager2Presentation&&(screen==='conversation'||screen==='lead');
}
function resumeInbox(){
  const scope=currentRefreshScope();
  // An explicit load (assignment, filters, navigation) already covers the missed poll.
  if(scope.deferredAt!==loadSeq||mobileDetailVisible()||document.visibilityState==='hidden'
    ||S.authExpired||S.logoutPending||$('workspaceRoot')?.dataset.m2Section==='tasks')return;
  scope.lastAutoRefreshAt=Date.now();
  void load({preserveScroll:true});
}
function autoRefresh(force=false){
 syncAiStatusExpiry();
  if(document.visibilityState==='hidden'||S.authExpired)return false;
  const scope=currentRefreshScope(),conversationScope=()=>JSON.stringify(window.WorkspaceV2Conversation?.captureRefreshContext?.()||null);
  // Keep list-load coalescing; detach only the obsolete transcript phase.
  if(scope.automatic?.conversation&&scope.automatic.conversation!==conversationScope())scope.automatic=null;
  const now=Date.now(),due=now-scope.lastAutoRefreshAt>=AUTO_REFRESH_MS-1000;
  if(scope.pendingLoads||scope.automatic){
    // Keep one list request. A visible chat can poll again on its normal
    // cadence even while that same list is still loading.
    if(!scope.pendingLoads||!S.current||!due)return false;
    scope.lastAutoRefreshAt=now;
    if(scope.automatic)scope.automatic.conversation=conversationScope();
    void window.WorkspaceV2Conversation?.refreshVisible().catch(()=>{});
    return true;
  }
  if(!force&&!due)return false;
  const cycle={};scope.lastAutoRefreshAt=now;scope.automatic=cycle;
  const generation=S.authGeneration,managerId=Number(S.manager?.id||0),refreshing=load({preserveScroll:true,deferIfCovered:true}),seq=loadSeq;
  // If a chat is already open, its authorized read can start with the list.
  // A selection made during list loading can still refresh when the list lands.
  const ready=S.current?Promise.resolve(true):refreshing;
  const transcript=ready.then(loaded=>{
    if(!loaded||cycle.conversation||seq!==loadSeq||S.authExpired||generation!==S.authGeneration||Number(S.manager?.id||0)!==managerId||document.visibilityState==='hidden')return;
    cycle.conversation=conversationScope();
    return window.WorkspaceV2Conversation?.refreshVisible();
  });
  Promise.allSettled([refreshing,transcript]).then(()=>{if(scope.automatic===cycle)scope.automatic=null});
  return true;
}
function startAutoRefresh(){
  if(refreshTimer)return;
  const root=$('workspaceRoot');
  if(window.Manager2Presentation&&root&&typeof MutationObserver==='function'){
    new MutationObserver(resumeInbox).observe(root,{attributes:true,attributeFilter:['data-mobile-screen']});
  }
  refreshTimer=setInterval(()=>autoRefresh(false),AUTO_REFRESH_MS);
  document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')autoRefresh(true)});
  window.addEventListener('focus',()=>autoRefresh(true));
}
function bind(){if(bound)return;bound=true;window.addEventListener('pagehide',clearAiStatuses);document.querySelectorAll('.queueTabs button[data-q]').forEach(b=>b.onclick=async()=>{await setQueue(b.dataset.q||'waiting',{reload:true})});startAutoRefresh()}
// The legacy list supports project scope, but cannot honor enriched Inbox filters.
function canUseMineFallback(payload){return payload.queue==='mine'&&!Number(payload.source_id||0)&&!Number(payload.lead_tag_id||0)&&!['lead_stage_key','lead_outcome','lead_task_filter','search'].some(key=>String(payload[key]||'').trim())}
async function fetchRows(onQueueCount){const custom=window.Manager2Presentation?.listFilters?.();const payload=custom||{queue:S.queue,project_key:S.leadProjectFilter||'*',source_id:Number(S.leadSourceFilter||0),manager_filter:S.manager?.role==='admin'?(S.leadManagerFilter||''):'',lead_stage_key:S.leadStageFilter,lead_tag_id:S.leadTagFilter,lead_outcome:S.leadOutcomeFilter,lead_task_filter:S.leadTaskFilter,search:S.leadSearch};if(!custom&&window.WorkspaceV2PersonalWorkspace?.selectionScope())return window.WorkspaceV2PersonalWorkspace.fetchRows(payload);const useQueueCount=typeof onQueueCount==='function'&&!custom&&!!window.Manager2Presentation&&['waiting','mine'].includes(payload.queue);
 const j=await pipe('list',useQueueCount?{...payload,include_queue_count:true}:payload);
 if(j?.ok&&Array.isArray(j.conversations)){
   if(useQueueCount&&j.queue_count?.queue===payload.queue&&j.queue_count.project_key===payload.project_key)onQueueCount(j.queue_count);
   return j.conversations;
 }if(Number(j?.http_status||0)>=500&&canUseMineFallback(payload)){const fallback=await api('list',{queue:'mine',project_key:payload.project_key});if(fallback?.ok&&Array.isArray(fallback.conversations))return fallback.conversations}const error=new Error('inbox_list_failed');error.http_status=Number(j?.http_status||0);throw error}
let loadedSelection=null,selectionStatus='unavailable';
function selectionScope(request=false){const custom=window.Manager2Presentation?.listFilters?.();if(custom)return JSON.stringify([S.authGeneration,Number(S.manager?.id||0),'manager2-sales',custom]);const workspace=window.WorkspaceV2PersonalWorkspace,personal=workspace?.selectionScope()||'',condition=personal?(request?'':workspace.selectionFilterScope?.()||''):S.queue;return JSON.stringify([S.authGeneration,Number(S.manager?.id||0),condition,S.leadProjectFilter,S.leadSourceFilter,S.leadManagerFilter,S.leadStageFilter,S.leadTagFilter,S.leadOutcomeFilter,S.leadTaskFilter,S.leadSearch,personal])}
function getLoadedSelectionStatus(){return S.authExpired?'unavailable':loadedSelection?.scope===selectionScope()?'ready':selectionStatus==='loading'?'loading':'unavailable'}
function getLoadedSelection(){return !S.authExpired&&loadedSelection?.scope===selectionScope()?loadedSelection.rows.map(row=>({...row})):[]}
function markActive(id=S.current){const key=Number(id||0);document.querySelectorAll('#inboxList .leadItem').forEach(el=>{const active=Number(el.dataset.conversationId)===key;el.classList.toggle('active',active);[el,el.querySelector('.m2RowOpen')].filter(Boolean).forEach(node=>{if(active)node.setAttribute('aria-current','true');else node.removeAttribute('aria-current')})});window.WorkspaceV2PersonalWorkspace?.conversationChanged(key)}
function markRead(id=S.current){const key=Number(id||0);if(!key)return;document.querySelectorAll('#inboxList .leadItem').forEach(el=>{if(Number(el.dataset.conversationId)!==key)return;const badge=el.querySelector('.unreadBadge');if(!badge)return;const view=rowViews.get(el);if(view)view.signature=null;badge.remove()})}
function refreshSelectionScope(){
 if(window.Manager2Presentation?.listFilters?.()){const node=$('pwGroupListScope');if(node)node.hidden=true;return;}
 const info=window.WorkspaceV2PersonalWorkspace?.selectionInfo?.(),show=info?.kind==='group'||info?.kind==='unavailable';let node=$('pwGroupListScope');
 if(!show){if(node){node.hidden=true;node.replaceChildren()}return}
 const box=$('inboxList');if(!box?.parentNode)return;
 if(!node){node=document.createElement('div');node.id='pwGroupListScope';node.className='pwGroupListScope';node.setAttribute('role','note');box.parentNode.insertBefore(node,box)}
 node.hidden=false;node.replaceChildren();const text=document.createElement('span'),scope=window.WorkspaceV2Filters?.describeScope?.()||[];
 text.textContent=info.kind==='unavailable'?'Группа больше недоступна. Выберите другую группу или обычную очередь.':scope.length?'Условия группы: '+scope.join(' · '):'Группа «'+info.name+'» · открытые и закрытые доступные диалоги';node.appendChild(text);
 if(info.kind==='group'&&scope.length){const button=document.createElement('button');button.type='button';button.textContent='Сбросить фильтры';button.onclick=()=>window.WorkspaceV2Filters?.clear?.();node.appendChild(button)}
}
function createListRow(c,personalInfo,avatar){const el=document.createElement('div');const suspended=c.delivery_failure_category==='suspended',needsReply=!suspended&&S.queue==='mine'&&Number(c.awaiting_manager_reply||0)===1,wait=replyWaitMeta(c),waiting=wait.waiting,urgency=wait.urgency;el.dataset.conversationId=String(c.id);el.className='leadItem'+(needsReply?' needsReply':'')+(Number(c.id)===S.current?' active':'')+(urgency==='warn'?' waitWarn':urgency==='urgent'?' waitUrgent':'');const name=c.display_name||'Турист',project=String(c.project_label||c.project_name||'').trim(),leadStage=c.lead_stage?.display_name||'',outcome=c.lead_outcome||'open',sale=saleSummary(c),unread=Number(c.unread_count||0),activity=formatLastActivity(c.last_message_at||c.started_at||''),taskTitle=String(c.next_task_title||''),taskDue=formatTaskDue(c.next_task_due_at_utc),taskPinned=Number(c.next_task_pinned||0)===1||c.next_task_pinned===true,taskOverdue=Number(c.next_task_overdue||0)===1||c.next_task_overdue===true,taskDueState=String(c.next_task_due_state||''),taskMissing=!taskTitle&&outcome==='open',taskClass=(taskPinned?' pinned':'')+(taskOverdue?' overdue':taskDueState==='today'?' today':''),taskIcon=taskPinned?'📌':taskOverdue?'⏰':taskDueState==='today'?'●':'✓',taskUrgencyAttention=hiddenTaskUrgencyChip(c),source=originText(c)||statusText(c.status),waitText=wait.label,preview=messagePreview(c.last_text||'Нет последнего сообщения',c.last_sender_type,c.last_preview_text),outcomeChip=outcome==='won'||outcome==='lost'?`<span class="leadOutcomeCompact ${esc(outcome)}"${sale?` title="Продажа: ${esc(sale)}"`:''}>${esc(outcomeText(outcome))}${sale?` · ${esc(sale)}`:''}</span>`:'';el.setAttribute('role','button');el.tabIndex=0;el.setAttribute('aria-label',`Открыть диалог ${name}`);if(Number(c.id)===Number(S.current||0))el.setAttribute('aria-current','true');el.innerHTML=`<div class="leadPrimary"><div class="leadAvatar" aria-hidden="true">${esc(initials(name))}</div><div class="leadIdentity"><div class="leadTitleLine"><span class="leadTitle">${esc(name)}${project?` · ${esc(project)}`:''}</span></div><div class="leadSource">${esc(source||'')}</div></div><div class="leadSignals">${activity?`<span class="leadSource leadActivityTime" title="Последняя активность">${esc(activity)}</span>`:''}${unread?`<span class="unreadBadge">${unread}</span>`:''}</div></div>${needsReply?'<div class="leadReplyStatus">Ждёт ответа</div>':''}${personalInfo?.kind==='group'&&c.status==='closed'?'<div class="pwGroupClosed">Диалог закрыт</div>':''}${contactOwnerSignals(c)}${c.trip_summary?`<div class="leadTrip">${esc(c.trip_summary)}</div>`:''}<div class="leadPreview">${esc(preview)}</div><div class="leadActionRow">${aiStatusChip(c)}${leadStage?`<span class="leadStageCompact">${esc(leadStage)}</span>`:''}${outcomeChip}${taskTitle?`<span class="leadTaskCompact${taskClass}" title="${esc(taskPinned?'В приоритете'+(taskDue?' · '+taskDue:''):taskDue)}">${taskIcon} ${esc(taskTitle)}</span>`:taskMissing?'<span class="leadTaskCompact" title="Следующее действие не назначено">＋ Без задачи</span>':''}${taskUrgencyAttention}${waiting?`<span id="leadReplyWait-${Number(c.id)}" class="leadWaitCompact ${esc(urgency)}" aria-label="${esc(wait.description)}" title="${esc(wait.description)}">${urgency==='urgent'?'Срочно · ':urgency==='warn'?'Скоро · ':''}${esc(waitText)}</span>`:''}</div>`;const descriptions=[el.querySelector('.leadAiStatus')?.id,el.querySelector('.leadWaitCompact')?.id].filter(Boolean);if(descriptions.length)el.setAttribute('aria-describedby',descriptions.join(' '));const openLead=()=>window.WorkspaceV2Conversation?.open(c.id,{preserveAttachment:true});el.onclick=openLead;el.onkeydown=e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();openLead()}};if(avatar){window.WorkspaceV2CustomerAvatar?.setInitials(avatar,initials(name));el.querySelector('.leadAvatar').replaceWith(avatar)}return el;}
// Metadata is owned by live DOM nodes; removed/account-cleared rows are not retained.
const rowViews=new WeakMap();
function rowSignature(c){
 // Only the displayed clock invalidates a row, at minute/urgency precision.
 // Do not let an unrelated raw first-reply age rebuild every recurring wait.
 const wait=replyWaitMeta(c),projected=Object.prototype.hasOwnProperty.call(c||{},'reply_wait_age_seconds');
 const clock=wait.waiting&&wait.known?[Math.floor(wait.seconds/60),wait.urgency]:null;
 return JSON.stringify({...c,wait_age_seconds:projected?null:clock,...(projected?{reply_wait_age_seconds:clock}:{})});
}
function syncRowActive(el,id=S.current){
 const active=Number(el.dataset.conversationId)===Number(id||0);el.classList.toggle('active',active);
 [el,el.querySelector('.m2RowOpen')].filter(Boolean).forEach(node=>{if(active)node.setAttribute('aria-current','true');else node.removeAttribute('aria-current');});
}
function captureListSelection(box){
 const selection=window.getSelection?.();
 if(!selection?.rangeCount||!box.contains(selection.anchorNode)||!box.contains(selection.focusNode))return null;
 return {anchor:selection.anchorNode,anchorOffset:selection.anchorOffset,focus:selection.focusNode,focusOffset:selection.focusOffset,
   anchorText:selection.anchorNode.textContent,focusText:selection.focusNode.textContent};
}
function restoreListSelection(box,saved){
 if(!saved)return;
 const {anchor,anchorOffset,focus,focusOffset}=saved,selection=window.getSelection?.();
 // Never transfer a selection from replaced/edited rows to other content.
 if(!selection||!anchor.isConnected||!focus.isConnected||!box.contains(anchor)||!box.contains(focus)||
   anchor.textContent!==saved.anchorText||focus.textContent!==saved.focusText)return;
 const size=node=>node.nodeType===3?node.nodeValue.length:node.childNodes.length;
 if(anchorOffset>size(anchor)||focusOffset>size(focus))return;
 if(selection.anchorNode!==anchor||selection.anchorOffset!==anchorOffset||selection.focusNode!==focus||selection.focusOffset!==focusOffset)
   selection.setBaseAndExtent(anchor,anchorOffset,focus,focusOffset);
}
function reconcileListNodes(box,nodes){
 let cursor=box.firstChild;
 for(const node of nodes){
   if(node===cursor)cursor=cursor.nextSibling;
   else if(node.parentNode===box&&typeof box.moveBefore==='function')box.moveBefore(node,cursor);
   else box.insertBefore(node,cursor);
 }
 while(cursor){const next=cursor.nextSibling;cursor.remove();cursor=next;}
}
function setListScrollTop(box,top){
 const target=Math.max(0,Math.min(top,box.scrollHeight-box.clientHeight));
 // Equal scroll writes interrupt WebKit wheel momentum even with retained rows.
 // Restore only an actual position change, within the list's current range.
 if(Math.abs(box.scrollTop-target)>.5)box.scrollTop=target;
}
function renderList(rows,{preserveScroll=true}={}){
 rows=window.WorkspaceV2PersonalWorkspace?.enhanceRows(rows)||rows;
 const personalInfo=window.WorkspaceV2PersonalWorkspace?.selectionInfo?.();refreshSelectionScope();
 const box=$('inboxList'),existingRows=[...box.querySelectorAll('.leadItem[data-conversation-id]')],
   existing=new Map(existingRows.map(node=>[node.dataset.conversationId,node])),
   scope=JSON.stringify([selectionScope(),S.manager?.role,!!S.authExpired,personalInfo?.kind||'']),
   account=JSON.stringify([S.authGeneration,Number(S.manager?.id||0)]),
   focused=document.activeElement,focusedRow=focused?.closest('#inboxList .leadItem'),
   focusId=focusedRow?.dataset.conversationId,focusIndex=existingRows.indexOf(focusedRow),
   focusAction=focused===focusedRow?'self':focused?.matches('[data-pw-pin-recovery]')?'[data-pw-pin-recovery]':
     focused?.matches('[data-pw-pin]')?'[data-pw-pin]':focused?.matches('.customerAvatarOpen')?'.customerAvatarOpen':
     focused?.matches('.leadIdentity[role="button"]')?'.leadIdentity[role="button"]':'.m2RowOpen',
   scrollTop=box.scrollTop,selection=captureListSelection(box);
 let anchor=null,anchorTop=0;
 if(preserveScroll&&scrollTop>2){
   const top=box.getBoundingClientRect().top;
   anchor=existingRows.find(node=>node.getBoundingClientRect().bottom>top+1)||null;
   if(anchor)anchorTop=anchor.getBoundingClientRect().top;
 }
 const nodes=[],changedNodes=new Set(),claimed=new Set();
 const showTaskSections=S.queue==='mine'&&!String(S.leadTaskFilter||'').trim()&&window.Manager2Presentation?.showInboxTaskSections?.()!==false;
 const counts={},previousHeadings=new Map(),sections=showTaskSections?rows.map(taskSectionMeta):[];
 for(const {key} of sections)counts[key]=(counts[key]||0)+1;
 if(showTaskSections)for(const heading of box.querySelectorAll('.taskQueueSection[data-task-section]')){
   const key=heading.dataset.taskSection;
   const matches=previousHeadings.get(key)||[];
   matches.push(heading);
   previousHeadings.set(key,matches);
 }
 let lastSection='';
 if(!rows.length){
   const empty=document.createElement('div');empty.className='empty';empty.textContent='Диалогов по выбранным условиям нет';
   if(personalInfo?.kind==='unavailable')empty.textContent='Группа больше недоступна. Диалоги остаются в обычных очередях.';
   else if(personalInfo?.kind==='group')empty.textContent=(window.WorkspaceV2Filters?.describeScope?.()||[]).length?
     'Нет доступных диалогов группы по текущим условиям.':'В группе пока нет доступных диалогов. Откройте диалог и выберите «В группу».';
   const previous=box.querySelector('.empty');nodes.push(previous&&previous.textContent===empty.textContent?previous:empty);
 }
 for(const [index,c] of rows.entries()){
   const section=sections[index];
   if(section&&section.key!==lastSection){
     // Keep the reconciliation cursor on a retained heading before its rows.
     let heading=previousHeadings.get(section.key)?.shift();
     if(!heading){
       heading=document.createElement('div');
       heading.className='taskQueueSection '+section.key;
       heading.dataset.taskSection=section.key;
       heading.setAttribute('role','heading');
       heading.setAttribute('aria-level','3');
     }
     const title=section.label+' · '+counts[section.key];
     if(heading.textContent!==title)heading.textContent=title;
     nodes.push(heading);lastSection=section.key;
   }
   const key=String(c.id),previous=claimed.has(key)?null:existing.get(key),record=previous&&rowViews.get(previous),
     signature=rowSignature(c),avatarKey=JSON.stringify([account,key,c.customer_id,c.channel]);
   let node;
   if(record?.scope===scope&&record.signature===signature)node=previous;
   else{
     const avatar=record?.avatarKey===avatarKey?previous.querySelector('.leadAvatar'):null;
     node=createListRow(c,personalInfo,avatar);rowViews.set(node,{scope,signature,avatarKey});changedNodes.add(node);
   }
   syncRowActive(node);nodes.push(node);claimed.add(key);
 }
 reconcileListNodes(box,nodes);
 window.Manager2Presentation?.enhanceInbox(rows,{changedNodes});
 // Keep avatar cleanup/expiry/access fences and observers on the complete fresh list.
 window.WorkspaceV2CustomerAvatar?.enhanceInbox(rows);
 window.WorkspaceV2PersonalWorkspace?.rendered({changedNodes});
 if(preserveScroll){
   setListScrollTop(box,scrollTop);
   const currentAnchor=anchor?.isConnected?anchor:nodes.find(node=>node.dataset.conversationId===anchor?.dataset.conversationId&&anchor);
   if(currentAnchor?.parentNode===box)setListScrollTop(box,box.scrollTop+currentAnchor.getBoundingClientRect().top-anchorTop);
 }else setListScrollTop(box,0);
 if(focusId&&(!focused.isConnected||document.activeElement===document.body)){
   const remaining=[...box.querySelectorAll('.leadItem')],next=remaining.find(node=>node.dataset.conversationId===focusId)||remaining[Math.min(focusIndex,remaining.length-1)],
     target=(focusAction==='self'?next:next?.querySelector(focusAction))||$('m2PinnedToggle');
   target?.focus({preventScroll:true});
 }
 restoreListSelection(box,selection);
 syncAiStatusExpiry();
}

async function load(options={}){
  if(options.deferIfCovered&&mobileDetailVisible()){
    currentRefreshScope().deferredAt=loadSeq;
    return false;
  }
  if(!window.Manager2Presentation?.listFilters?.())window.WorkspaceV2PersonalWorkspace?.prepareInitialSelection();refreshSelectionScope();const seq=++loadSeq,scope=currentRefreshScope();scope.pendingLoads++;const selectedScope=selectionScope(true);loadedSelection=null;selectionStatus='loading';setInboxBusy(true);try{let knownCount=null;const rows=await fetchRows(count=>{knownCount=count});if(seq!==loadSeq)return false;if(selectedScope!==selectionScope(true)||S.authExpired)return false;loadedSelection={scope:selectionScope(),rows};selectionStatus='ready';setLoadStatus();setDataStale(false);if(S.viewMode==='kanban')window.WorkspaceV2Kanban?.render(rows);else renderList(rows,options);refreshQueueCounts(knownCount);return true}catch(e){if(seq!==loadSeq)return false;selectionStatus='unavailable';const hasData=hasRenderedData();setDataStale(hasData);if(!S.authExpired){setLoadStatus(hasData?'Не удалось обновить список диалогов. Показаны последние загруженные данные.':'Не удалось загрузить список диалогов. Проверьте соединение и попробуйте ещё раз.','error',true);if(!hasData&&S.viewMode!=='kanban'){$('inboxList').innerHTML='<div class="empty"><strong>Список временно недоступен</strong><br>Проверьте соединение и нажмите «Повторить».</div>'}}return false}finally{scope.pendingLoads--;if(seq===loadSeq)setInboxBusy(false)}}
window.WorkspaceV2Inbox={bind,replyWaitMeta,aiStatusMeta,aiStatusChip,clearAiStatuses,syncAiStatusExpiry,refreshSelectionScope,setQueue,load,fetchRows,getLoadedSelection,getLoadedSelectionStatus,renderList,markActive,markRead,autoRefresh,startAutoRefresh,refreshQueueCounts,renderQueueCount,waitUrgency,formatTaskDue,formatLastActivity,formatSaleAmount,formatSaleDate,saleSummary,hiddenTaskUrgency,hiddenTaskUrgencyChip,taskSectionMeta,initials,originText,contactOwnerSignals,messagePreview,setLoadStatus};
})();
