(function(){
'use strict';
const W=window.WorkspaceV2,{S,$,esc}=W,endpoint='personal-workspace-api.php';
const queues={waiting:'Новые',mine:'Мои',all:'Все',closed:'Закрытые'};
const empty=()=>({tabs:[],labels:[],members:{},pins:[],settings:{start_tab:'waiting',density:'comfortable',font:'normal',ai_ready_notice:'show'}});
const attr=v=>esc(String(v??'')).replace(/"/g,'&quot;');
let owner=0,generation=0,epoch=0,state=empty(),version=0,ready=false,readinessSupported=false,loading=null,readTicket=0;
let selection='',initialChosen=false,lateStart='',dialog=null,lane=null,bound=false,focusBack=null;
let tabDraft=null,labelDraft=null,groupDraft=null,settingsDraft=null,draftRevision=0,pending=null,busy=false,conflict=false,lastError='',statusError=false,current=0;
let preparationDraft=null,queuePolicy=null,queueLoading=false,queueChecked=false;
let dialogMode='settings',groupReturnMode='settings',groupTarget=0,unavailableGroup=null;
let listMeta=null,listTicket=0,pinIndex=new Set(),labelIndex=new Map(),pinFeedback=null;
function focusTarget(node=document.activeElement){if(!node)return null;if(node.id)return {id:node.id};for(const name of ['pwPin','pwPinRecovery','pwSelection','pwMembership','pwEditTab','pwEditLabel','pwDeleteTab','pwDeleteLabel','pwMoveTab','pwGroupMembership','pwEditGroup','pwDeleteGroup','pwRemoveGroup']){const value=node.dataset?.[name];if(value!==undefined){const attribute=name.replace(/[A-Z]/g,c=>'-'+c.toLowerCase());return {selector:`[data-${attribute}="${String(value).replace(/[^A-Za-z0-9:_-]/g,'')}"]${name==='pwMoveTab'?`[data-pw-direction="${Number(node.dataset.pwDirection)}"]`:''}`}}}return null}
function restoreFocus(target,fallback=null){const node=(target?.id?$(target.id):target?.selector?document.querySelector(target.selector):null)||fallback;if(node?.isConnected&&!node.disabled){if(node.id&&node.closest('.m2ConversationMenu')&&window.Manager2Presentation?.focusConversationTool?.(node.id))return node;node.focus({preventScroll:true});return node}return null}
function usefulFocus(){const node=document.activeElement;return !!node&&node!==document.body&&node.isConnected&&!node.disabled&&!node.hidden}
function authenticated(){return owner>0&&!S.authExpired&&Number(S.manager?.id||0)===owner&&Number(S.authGeneration||0)===generation}
function key(){return 'workspaceV2.personalWorkspaceDraft.'+owner}
function persist(){if(!owner||Number(S.manager?.id||0)!==owner)return;try{if(tabDraft||labelDraft||groupDraft||settingsDraft||(preparationDraft&&preparationDraft.mode!=='unchanged')||pending)sessionStorage.setItem(key(),JSON.stringify({tabDraft,labelDraft,groupDraft,settingsDraft,preparationDraft,pending,conflict,draftRevision}));else sessionStorage.removeItem(key())}catch(e){}}
function restore(){try{const saved=JSON.parse(sessionStorage.getItem(key())||'null');if(!saved)return;draftRevision=Number(saved.draftRevision)||0;tabDraft=saved.tabDraft&&typeof saved.tabDraft.name==='string'?saved.tabDraft:null;labelDraft=saved.labelDraft&&typeof saved.labelDraft.name==='string'?saved.labelDraft:null;groupDraft=saved.groupDraft&&typeof saved.groupDraft.name==='string'?saved.groupDraft:null;settingsDraft=saved.settingsDraft||null;preparationDraft=saved.preparationDraft||null;pending=saved.pending&&typeof saved.pending.operation_id==='string'?saved.pending:null;conflict=!!saved.conflict}catch(e){}}
function operationId(){const bytes=new Uint8Array(16);window.crypto.getRandomValues(bytes);return Array.from(bytes,b=>b.toString(16).padStart(2,'0')).join('')}
async function request(action,data={}){const ticket=epoch;if(!authenticated())return {ok:false,error:'stale_session'};let result;try{result=await W.request(endpoint,action,data)}catch(e){result={ok:false,error:S.authExpired?'stale_session':'network_error'}}return ticket===epoch&&authenticated()?result:{ok:false,error:'stale_session'}}
function validState(result){return !!result?.state&&Array.isArray(result.state.tabs)&&Array.isArray(result.state.labels)&&Array.isArray(result.state.pins)&&result.state.members&&result.state.settings&&Number.isInteger(Number(result.version))}
function isGroup(tab){return tab?.kind==='group'&&Number(tab.group_label_id)>0}
function groups(){return state.tabs.filter(isGroup)}
function groupLabelIds(){return new Set(groups().map(tab=>Number(tab.group_label_id)))}
function ordinaryLabels(){const hidden=groupLabelIds();return state.labels.filter(label=>!hidden.has(Number(label.id)))}
function membership(tab,conversationId=current){return (state.members[String(tab.group_label_id)]||[]).some(id=>Number(id)===Number(conversationId))}
function selectionInfo(){const tab=selectedTab();return selection==='pinned'?{kind:'pinned',name:'Закреплённые'}:tab?{kind:isGroup(tab)?'group':'filter',id:Number(tab.id),name:String(tab.name),available:true}:selection?{kind:'unavailable',available:false,name:unavailableGroup?.selection===selection?unavailableGroup.name:'Группа недоступна'}:null}
function indexMarkers(){pinIndex=new Set(state.pins.map(Number));labelIndex=new Map();for(const label of state.labels){const marker={id:Number(label.id),name:String(label.name)};for(const conversationId of new Set((state.members[String(label.id)]||[]).map(Number))){if(!labelIndex.has(conversationId))labelIndex.set(conversationId,[]);labelIndex.get(conversationId).push(marker)}}}
function adopt(result){if(!validState(result)||(ready&&Number(result.version)<version))return false;if(!ready)readinessSupported=Object.hasOwn(result.state.settings,'ai_ready_notice');const previousFilter=selectionFilterScope(),previousGroup=selectedTab();if(isGroup(previousGroup))unavailableGroup={selection,name:String(previousGroup.name)};state=JSON.parse(JSON.stringify(result.state));if(result.queue_policy&&Number(result.queue_policy.version)>=Number(queuePolicy?.version||0))queuePolicy=result.queue_policy;version=Number(result.version);ready=true;lastError='';indexMarkers();applyAppearance();if(selection&&previousFilter!==selectionFilterScope())listMeta=null;const activeTab=selectedTab();if(activeTab&&S.queue!==tabQueue(activeTab))window.WorkspaceV2Inbox?.setQueue(tabQueue(activeTab),{personal:true});renderLane();renderGroupTools();enhanceRenderedList();return true}
function applyAppearance(){document.body.classList.toggle('pwCompact',ready&&state.settings.density==='compact');document.body.classList.toggle('pwLargeFont',ready&&state.settings.font==='large');window.WorkspaceV2AiDraft?.sync?.()}
function errorText(r){return {invalid_preparation_policy:'Укажите корректный будущий срок или выберите «Постоянно».',preparation_rule_limit:'Достигнут лимит индивидуальных правил автоподготовки.',conflict:'Настройки изменены в другом окне. Ваш черновик сохранён. Сверьте актуальные настройки перед повторным сохранением.',forbidden:'Недостаточно доступа к выбранному диалогу или источнику. Права не изменены.',duplicate_name:'Такое название уже есть у вас. Выберите другое.',tab_limit_exceeded:'Достигнут лимит личных вкладок и групп. Удалите ненужную.',label_limit_exceeded:'Достигнут лимит личных групп и меток. Удалите ненужную.',pin_limit_exceeded:'Достигнут лимит закреплений. Открепите ненужный диалог.',membership_limit_exceeded:'Достигнут лимит личных отметок.',state_limit_exceeded:'Настройки занимают слишком много места. Сократите названия или подборки.',not_found:'Группа, вкладка, метка или диалог больше недоступны. Обновите настройки.',invalid_group:'Группа больше недоступна. Обновите настройки.',group_bound:'Эта метка принадлежит группе. Измените саму группу.',group_action_required:'Эта метка принадлежит группе. Измените саму группу.',invalid_name:'Введите название: не больше 64 символов.',invalid_tab:'Проверьте условия вкладки.',invalid_settings:'Проверьте настройки рабочего места.',network_error:'Нет связи с сервером. Черновик сохранён.',storage_unavailable:'Настройки временно недоступны. Черновик сохранён.'}[r?.error]||'Не удалось сохранить изменение. Черновик сохранён.'}
function unknown(r){return !r||['network_error','invalid_response','operation_pending','operation_mismatch'].includes(r.error)||Number(r.http_status||0)>=500}
function setStatus(message='',error=false){lastError=message;statusError=error;const node=$('pwStatus');if(node){node.textContent=message;node.classList.toggle('error',error)}renderDirectPins()}
function startName(value){if(value==='pinned')return 'Закреплённые';if(String(value).startsWith('tab:'))return state.tabs.find(t=>'tab:'+t.id===value)?.name||'Недоступная вкладка';return queues[value]||'Новые'}
function startValid(value){return Object.hasOwn(queues,value)||value==='pinned'||state.tabs.some(t=>'tab:'+t.id===value)}
function selectedTab(){return state.tabs.find(t=>'tab:'+t.id===selection)}
function createLane(){if(lane)return;const anchor=document.querySelector('.queueTabs');if(!anchor?.parentNode)return;lane=document.createElement('div');lane.id='pwLane';lane.className='pwLane';lane.setAttribute('aria-label','Мои подборки диалогов');anchor.parentNode.insertBefore(lane,anchor.nextSibling);lane.addEventListener('click',e=>{const b=e.target.closest?.('[data-pw-selection]');if(b){void selectSelection(b.dataset.pwSelection);return}if(e.target.closest?.('#pwNewGroup'))void beginGroup();if(e.target.closest?.('#pwOpen'))void open();if(e.target.closest?.('#pwApplyStart'))void applyStart()})}
function renderLane(){createLane();if(!lane)return;const focus=focusTarget();const disabled=!authenticated()||!ready,writeDisabled=disabled||busy||!!pending||conflict;const scope=unavailableGroup?.selection===selection&&!selectedTab()?'Группа удалена или больше недоступна. Выберите другую группу или обычную очередь.':isGroup(selectedTab())?'Личная группа · диалоги остаются после ответа и прочтения. Проект, источник, менеджер и поиск также действуют.':'Личная подборка · проект, источник, менеджер и поиск также действуют';lane.innerHTML=`<div class="pwControlRow"><div class="pwSelections">${ready?`<button type="button" data-pw-selection="pinned" aria-pressed="${selection==='pinned'}">Закреплённые</button>${state.tabs.map(t=>`<button type="button" data-pw-selection="tab:${Number(t.id)}" class="${isGroup(t)?'pwGroupTab':'pwFilterTab'}" aria-pressed="${selection==='tab:'+t.id}" title="${attr(t.name)}">${esc(t.name)}</button>`).join('')}`:''}</div><button id="pwNewGroup" type="button" class="pwCreateGroupTab" aria-haspopup="dialog" aria-controls="pwDialog" ${writeDisabled?'disabled':''}>+ Группа</button><button id="pwOpen" type="button" ${!authenticated()?'disabled':''}>Мои вкладки</button></div>${lateStart&&ready?`<button id="pwApplyStart" type="button">Открыть «${esc(startName(lateStart))}»</button>`:''}${selection?`<span ${listMeta?'id="pwListScope"':'id="pwSelectionScope"'} class="pwScopeHint" title="${attr(scope)}">${listMeta?`Загружено ${listMeta.loaded} диалогов · до ${listMeta.limit} за загрузку${listMeta.limited?' · Показана ограниченная часть подборки; это не общее количество.':''}`:scope}</span>`:''}`;lane.setAttribute('aria-busy',disabled?'true':'false');const restored=restoreFocus(focus),bar=lane.querySelector('.pwSelections'),target=restored?.matches?.('[data-pw-selection]')?restored:bar?.querySelector('[aria-pressed="true"]');if(target?.getBoundingClientRect&&bar?.getBoundingClientRect){const t=target.getBoundingClientRect(),b=bar.getBoundingClientRect();if(t.left<b.left)bar.scrollLeft-=b.left-t.left;else if(t.right>b.right)bar.scrollLeft+=t.right-b.right}window.WorkspaceV2Inbox?.refreshSelectionScope?.();window.Manager2Presentation?.syncPersonalChrome?.(lane,{rendered:true});renderDirectPins()}
// A failed preference read after reauthentication must not restore the old
// account snapshot. Retry once on reconnect or foreground, in this epoch only.
let retrySnapshotEpoch=null;
async function resumeSnapshot(){
 const scope=epoch;
 const current=()=>retrySnapshotEpoch===scope&&scope===epoch&&!ready&&!loading&&authenticated()&&!document.hidden&&!S.logoutPending;
 if(!current())return;
 // Inbox starts its foreground refresh in a microtask. Let its detail settle
 // before a restored preference can request a preview for that conversation.
 await Promise.resolve();
 await window.WorkspaceV2Conversation?.waitForVisibleRefresh?.();
 if(current())void snapshot();
}
function snapshot(){return readSnapshot(false)}
async function readSnapshot(recoveringOwner){
 if(!authenticated())return false;
 if(loading)return loading.promise;
 retrySnapshotEpoch=null;
 const ticket=++readTicket,scope=epoch,flight={};loading=flight;
 flight.promise=(async()=>{
  const result=await request('snapshot');
  if(scope!==epoch||ticket!==readTicket||!authenticated())return false;
  if(result.ok&&adopt(result)){
   if(initialChosen&&state.settings.start_tab!=='waiting'&&selection!==state.settings.start_tab&&S.queue!==state.settings.start_tab)lateStart=state.settings.start_tab;
   renderLane();renderDialog();return true;
  }
  const temporary=result.http_status==null ? result.error==='network_error' : result.http_status>=500&&result.http_status<600;
  if(recoveringOwner&&!ready&&temporary)retrySnapshotEpoch=scope;
  setStatus(errorText(result),true);renderDialog();return false;
 })().finally(()=>{if(loading===flight)loading=null});
 return flight.promise;
}
function activate(managerId,{recovering=false,sameIdentity=false}={}){const next=Number(managerId||0),same=next===owner&&sameIdentity;
 const recoveringOwner=next>0&&next===owner&&generation!==Number(S.authGeneration||0);
 if(next===owner&&generation===Number(S.authGeneration||0)&&authenticated())return loading?.promise||Promise.resolve(ready);persist();epoch++;readTicket++;loading=null;queuePolicy=null;queueChecked=false;queueLoading=false;busy=false;pinFeedback=null;state=empty();listMeta=null;listTicket++;pinIndex=new Set();labelIndex=new Map();version=0;ready=false;selection='';unavailableGroup=null;initialChosen=false;lateStart='';lastError='';statusError=false;if(!same){tabDraft=null;labelDraft=null;groupDraft=null;settingsDraft=null;preparationDraft=null;pending=null;conflict=false;draftRevision=0}owner=next;generation=Number(S.authGeneration||0);if(!same)restore();current=Number(S.current||0);groupTarget=0;dialogMode='settings';groupReturnMode='settings';if(dialog?.open)close();applyAppearance();renderLane();renderDialog();if(!owner)return Promise.resolve(false);return readSnapshot(recoveringOwner)}
function suspend(){persist();queuePolicy=null;queueChecked=false;queueLoading=false;epoch++;readTicket++;loading=null;ready=false;busy=false;pinFeedback=null;selection='';state=empty();listMeta=null;listTicket++;pinIndex=new Set();labelIndex=new Map();lateStart='';applyAppearance();renderLane();renderGroupTools();groupTarget=0;if(dialog?.open)close()}
function reset(){suspend();owner=0;preparationDraft=null;tabDraft=null;labelDraft=null;groupDraft=null;settingsDraft=null;pending=null;conflict=false;renderLane();renderDialog()}
function clearUnsupportedFilters(){for(const [field,id,value] of [['leadStageFilter','leadStageFilter',''],['leadTagFilter','leadTagFilter',0],['leadOutcomeFilter','leadOutcomeFilter',''],['leadTaskFilter','leadTaskFilter','']]){S[field]=value;const node=$(id);if(node)node.value=String(value)}window.WorkspaceV2Filters?.syncFilterUi();window.WorkspaceV2Filters?.saveFilterState()}
function prepareInitialSelection(){if(initialChosen)return selection;initialChosen=true;if(!ready||!authenticated())return '';const saved=state.settings.start_tab;if(!startValid(saved))return '';lateStart='';if(saved==='pinned'||saved.startsWith('tab:')){selection=saved;clearUnsupportedFilters();window.WorkspaceV2Inbox?.setQueue(tabQueue(selectedTab()),{personal:true});renderLane();return saved}window.WorkspaceV2Inbox?.setQueue(saved,{personal:true});return saved}
function clearSelection(){selection='';unavailableGroup=null;lateStart='';initialChosen=true;listMeta=null;listTicket++;renderLane()}
function selectionScope(){return selection}
function selectionFilterScope(){
 if(!selection)return '';
 if(selection==='pinned')return JSON.stringify([selection,[...state.pins].sort((a,b)=>a-b)]);
 const tab=selectedTab();if(!tab)return JSON.stringify([selection,'unavailable']);
 const values=tabEditorValues(tab),labels=[...values.label_ids].sort((a,b)=>a-b).map(id=>[id,[...(state.members[String(id)]||[])].sort((a,b)=>a-b)]);
 return JSON.stringify([selection,[...values.queues].sort(),[...values.channels].sort(),[...values.source_ids].sort((a,b)=>a-b),labels,!!values.reply_needed,!!values.pinned_only,values.pinned_only?[...state.pins].sort((a,b)=>a-b):[]]);
}
async function selectSelection(value){if(!authenticated()||!ready||!['pinned',...state.tabs.map(t=>'tab:'+t.id)].includes(value))return false;selection=value;unavailableGroup=null;lateStart='';listTicket++;listMeta=null;clearUnsupportedFilters();window.WorkspaceV2Inbox?.setQueue(tabQueue(selectedTab()),{personal:true});renderLane();return window.WorkspaceV2Inbox?.load({preserveScroll:false})}
async function applyStart(){const value=lateStart;if(!value||!startValid(value))return false;lateStart='';if(value==='pinned'||value.startsWith('tab:'))return selectSelection(value);clearSelection();window.WorkspaceV2Inbox?.setQueue(value,{personal:true});return window.WorkspaceV2Inbox?.load({preserveScroll:false})}
async function fetchRows(payload){if(!selection)return null;if(!authenticated()||!ready)throw new Error('personal_selection_unavailable');if(unavailableGroup?.selection===selection&&!selectedTab()){listMeta=null;renderLane();return []}const selected=selection,wasGroup=isGroup(selectedTab()),scope=epoch,ticket=++listTicket,filterScope=JSON.stringify([S.leadProjectFilter,S.leadSourceFilter,S.leadManagerFilter,S.leadSearch]),result=await request('list',{...payload,selection:selected});if(scope!==epoch||selected!==selection||ticket!==listTicket||filterScope!==JSON.stringify([S.leadProjectFilter,S.leadSourceFilter,S.leadManagerFilter,S.leadSearch])||!authenticated())throw new Error('stale_personal_selection');if(result.ok&&Array.isArray(result.conversations)){if(validState(result)&&Number(result.version)<version)throw new Error('stale_personal_selection');if(validState(result))adopt(result);listMeta={loaded:result.conversations.length,limit:Math.min(200,Math.max(1,Number(result.limit)||200)),limited:result.limited===true,countScope:String(result.count_scope||'loaded_visible')};renderLane();renderDialog();return enhanceRows(result.conversations)}if(result.error==='not_found'&&wasGroup&&validState(result)&&Number(result.version)>=version&&adopt(result)&&!selectedTab()){listMeta=null;renderLane();renderDialog();return []}listMeta=null;renderLane();const error=new Error('personal_list_failed');error.http_status=Number(result.http_status||0);throw error}
function enhanceRows(rows){return rows.map(row=>({...row,personal_pinned:ready&&pinIndex.has(Number(row.id)),personal_labels:ready?(labelIndex.get(Number(row.id))||[]).map(label=>({...label})):[]}))}
const markerViews=new WeakMap();
function enhanceRenderedList({changedNodes}={}){renderDirectPins();if(!authenticated())return;document.querySelectorAll('#inboxList .leadItem').forEach(node=>{if(changedNodes&&!changedNodes.has(node))return;const id=Number(node.dataset.conversationId),markers=enhanceRows([{id}])[0],signature=JSON.stringify([S.authGeneration,S.manager?.id,ready,markers.personal_pinned,markers.personal_labels]);if(markerViews.get(node)===signature)return;markerViews.set(node,signature);node.querySelector('.pwRowMarkers')?.remove();if(!markers.personal_pinned&&!markers.personal_labels.length)return;const chips=document.createElement('div');chips.className='pwRowMarkers';chips.setAttribute('aria-label','Личные отметки');const labels=markers.personal_labels,extra=labels.length-2;chips.innerHTML=(markers.personal_pinned?'<span class="pwMarkerPin" title="Закреплено только у вас">Закреплён</span>':'')+labels.slice(0,2).map(l=>`<span class="pwMarkerLabel" title="${attr(l.name)}">${esc(l.name)}</span>`).join('')+(extra>0?`<span class="pwMarkerExtra" title="Все метки доступны в «Мои отметки»" aria-label="Ещё личных меток: ${extra}">Ещё ${extra}</span>`:'');node.appendChild(chips);window.Manager2Presentation?.enhanceInboxMarkers?.(node)})}
// Manual groups reuse the personal-workspace state, transport and operation receipts.
// Their backing labels are not exposed as independently editable tags.
function validGroupTarget(id=groupTarget){return authenticated()&&Number(id)>0&&Number(S.current)===Number(id)&&Number(S.detail?.conversation?.id)===Number(id)}
function renderGroupTools(){
 const actions=document.querySelector('.conversationHead .actions'),identity=document.querySelector('.conversationIdentityText');
 let button=$('pwGroupOpen');
 if(actions&&!button){button=document.createElement('button');button.id='pwGroupOpen';button.type='button';button.className='actionBtn pwGroupOpen';button.textContent='В группу';button.setAttribute('aria-haspopup','dialog');button.setAttribute('aria-controls','pwDialog');button.onclick=()=>openGroups();const canonical=$('conversationActions');if(canonical?.parentNode===actions)actions.insertBefore(button,canonical);else actions.appendChild(button)}
 const valid=validGroupTarget(Number(S.current||0));
 if(button){button.hidden=!valid;button.disabled=!authenticated()||!ready;button.setAttribute('aria-label','Добавить диалог в личную группу')}
 let chips=$('pwConversationGroups');
 if(identity&&!chips){chips=document.createElement('div');chips.id='pwConversationGroups';chips.className='pwConversationGroups';chips.setAttribute('aria-label','Диалог в личных группах');identity.appendChild(chips)}
 if(!chips)return;
 const captured=Number(S.current||0),confirmed=valid&&ready?groups().filter(group=>membership(group,captured)):[];
 const restoreChipFocus=chips.contains(document.activeElement)?focusTarget():null;
 chips.hidden=!confirmed.length;
 chips.innerHTML=confirmed.map(group=>`<button type="button" data-pw-remove-group="${Number(group.id)}" title="${attr(group.name)} · убрать из группы" aria-label="Убрать из группы ${attr(group.name)}" ${disabled()?'disabled':''}><span>${esc(group.name)}</span><span aria-hidden="true">×</span></button>`).join('');
 chips.querySelectorAll('[data-pw-remove-group]').forEach(node=>node.onclick=async()=>{if(!validGroupTarget(captured))return;const id=Number(node.dataset.pwRemoveGroup);await openGroups();if(validGroupTarget(captured))void mutate('group_membership',{id,conversation_id:captured,enabled:false})});
 if(restoreChipFocus)restoreFocus(restoreChipFocus,$('pwGroupOpen'));
}
async function openGroups(){if(!validGroupTarget(Number(S.current||0)))return false;return open({mode:'group-picker',focusSource:$('pwGroupOpen')})}
async function beginGroup(id=0){
 if(disabled())return false;
 const group=id?groups().find(tab=>Number(tab.id)===Number(id)):null;if(id&&!group)return false;
 if(groupDraft&&Number(groupDraft.id||0)!==Number(id||0)&&!window.confirm('Заменить несохранённый черновик группы?'))return false;
 groupReturnMode=dialog?.open?(dialogMode==='group-picker'?'group-picker':dialogMode==='group-editor'?groupReturnMode:'settings'):'lane';
 if(!groupDraft||Number(groupDraft.id||0)!==Number(id||0))groupDraft={id:Number(group?.id||0),name:String(group?.name||'')};
 draftRevision++;persist();await open({mode:'group-editor'});$('pwGroupName')?.focus();return true;
}
function bindGroupManagement(box){
 box.querySelectorAll('[data-pw-edit-group]').forEach(node=>node.onclick=()=>beginGroup(Number(node.dataset.pwEditGroup)));
 box.querySelectorAll('[data-pw-delete-group]').forEach(node=>node.onclick=()=>{if(window.confirm('Удалить только вашу группу и её состав? Диалоги и клиенты останутся.'))void mutate('group_delete',{id:Number(node.dataset.pwDeleteGroup)})});
}
function renderGroups(){
 const box=$('pwGroups');if(!box)return;
 if(dialogMode==='group-editor'){
  const draft=groupDraft||{id:0,name:''},exists=!draft.id||groups().some(group=>Number(group.id)===Number(draft.id));
  box.innerHTML=`<button id="pwGroupBack" type="button" class="pwGroupBack">← Назад</button><form id="pwGroupEditor" class="pwEditor"><label for="pwGroupName">Название группы<input id="pwGroupName" maxlength="64" required autocomplete="off" value="${attr(draft.name)}"></label><p>Например, «Семьи» или «Постоянные клиенты». Диалоги добавляются вручную и остаются в группе после ответа и прочтения.</p>${!exists?'<p class="pwEmpty">Эта группа удалена в другом окне. Черновик названия сохранён.</p>':''}<div class="pwEditorActions"><button id="pwGroupSave" data-pw-write type="submit" ${!exists?'data-pw-unavailable="true"':''}>${draft.id?'Сохранить название':'Создать группу'}</button><button id="pwGroupCancel" type="button">Отмена</button></div></form>`;
  $('pwGroupName').addEventListener('input',()=>{groupDraft={...draft,...groupDraft,name:$('pwGroupName').value};draftRevision++;persist()});
  $('pwGroupEditor').onsubmit=event=>{event.preventDefault();if(!exists||!groupDraft)return;const name=groupDraft.name.trim();if(!name){setStatus('Введите название группы.',true);$('pwGroupName')?.focus();return}void mutate(groupDraft.id?'group_rename':'group_create',{...(groupDraft.id?{id:Number(groupDraft.id)}:{}),name},'group')};
  $('pwGroupBack').onclick=back;
  $('pwGroupCancel').disabled=busy||!!pending;$('pwGroupCancel').onclick=()=>{if(busy||pending)return;groupDraft=null;persist();if(groupReturnMode==='lane'){close();return}dialogMode=groupReturnMode;renderDialog();($('pwGroupPickerCreate')||$('pwCreateGroup'))?.focus()};
  return;
 }
 if(dialogMode==='group-picker'){
  const valid=validGroupTarget(),captured=groupTarget;
  box.innerHTML=`<p class="pwGroupHint">${valid?'Выберите группу. Диалог можно добавить в несколько групп; состав меняется только вручную.':'Выбранный диалог больше недоступен. Закройте окно и откройте нужную переписку.'}</p><div id="pwGroupPicker" class="pwGroupChoices">${groups().map(group=>{const selected=membership(group,captured);return `<div class="pwGroupChoice ${selected?'isMember':''}"><span><strong>${esc(group.name)}</strong><small>${selected?'Уже в группе':'Ещё не в группе'}</small></span>${actionButton(selected?'Убрать':'Добавить',`data-pw-group-membership="${Number(group.id)}" aria-pressed="${selected}" aria-label="${selected?'Убрать из группы':'Добавить в группу'} ${attr(group.name)}" ${!valid?'data-pw-unavailable="true"':''}`)}</div>`}).join('')||(ready?'<p class="pwEmpty">Групп пока нет. Создайте, например, «Семьи» или «Постоянные клиенты».</p>':'<p class="pwEmpty">Загружаем ваши группы…</p>')}</div>${actionButton('+ Создать группу','id="pwGroupPickerCreate"')}`;
  box.querySelectorAll('[data-pw-group-membership]').forEach(node=>node.onclick=()=>{const group=groups().find(tab=>Number(tab.id)===Number(node.dataset.pwGroupMembership));if(group&&validGroupTarget(captured))void mutate('group_membership',{id:Number(group.id),conversation_id:captured,enabled:!membership(group,captured)})});
  $('pwGroupPickerCreate').onclick=()=>beginGroup();return;
 }
 box.innerHTML=`<div class="pwSectionHead"><h3>Личные группы</h3>${actionButton('+ Группа','id="pwCreateGroup"')}</div><p>Личные группы объединяют выбранные диалоги, например «Семьи» или «Постоянные клиенты». Добавьте диалог кнопкой «В группу» в переписке. Ответ и прочтение не убирают его из группы.</p>`;
 $('pwCreateGroup').onclick=()=>beginGroup();
}
function syncDialogMode(){
 if(!dialog)return;dialog.setAttribute('data-pw-mode',dialogMode);$('pwClose')?.setAttribute('aria-label',dialogMode==='settings'?'Закрыть настройки':'Закрыть группы');
 const groupMode=dialogMode!=='settings';for(const id of ['pwClient','pwTabs','pwLabels','pwSettings']){const node=$(id);if(node)node.hidden=groupMode||(id==='pwClient'&&!validGroupTarget(current))}
 const title=$('pwTitle');if(title)title.textContent=dialogMode==='group-editor'?(groupDraft?.id?'Название группы':'Новая группа'):dialogMode==='group-picker'?'В группу':'Моё рабочее место';
 const description=dialog.querySelector('.pwHeader p');if(description)description.textContent=groupMode?'Личные группы видны только вам на всех устройствах.':'Настройки рабочего места и автоподготовки черновиков.';
}
function bind(){if(bound)return;bound=true;
 document.addEventListener?.('visibilitychange',resumeSnapshot);
 window.addEventListener?.('online',resumeSnapshot);
 createLane();renderLane();const anchor=document.querySelector('.leadHeaderActions')||document.querySelector('.conversationHead .actions');if(anchor&&!$('pwClientOpen')){const button=document.createElement('button');button.id='pwClientOpen';button.className='actionBtn';button.type='button';button.textContent='Мои отметки';button.hidden=!Number(S.current);button.onclick=()=>open({client:true});anchor.appendChild(button)}renderGroupTools()}
function conversationChanged(id){current=Number(id||0);const b=$('pwClientOpen');if(b)b.hidden=!current;if(dialog?.open&&dialogMode==='group-picker'&&groupTarget!==current)close();renderGroupTools();renderClient();renderDirectPins()}
function ensureDialog(){if(dialog)return;dialog=document.createElement('dialog');dialog.id='pwDialog';dialog.className='pwDialog';dialog.setAttribute('aria-labelledby','pwTitle');dialog.innerHTML=`<div class="pwHeader"><div><h2 id="pwTitle">Моё рабочее место</h2><p>Настройки рабочего места и автоподготовки черновиков.</p></div><button id="pwClose" type="button" aria-label="Закрыть настройки">Закрыть</button></div><div id="pwStatus" class="pwStatus" role="status" aria-live="polite"></div><div class="pwRecovery"><button id="pwRetrySnapshot" type="button">Обновить настройки</button><button id="pwCheckOperation" type="button" hidden>Проверить сохранение</button><button id="pwRebaseConflict" type="button" hidden>Сверить и продолжить с актуальной версией</button></div><div class="pwScroll"><section id="pwGroups" aria-label="Личные группы"></section><section id="pwClient" aria-label="Личные отметки клиента"></section><section id="pwTabs" aria-label="Личные вкладки"></section><section id="pwLabels" aria-label="Личные метки"></section><section id="pwSettings" aria-label="Вид рабочего места"></section><section id="pwPreparation" aria-label="Автоподготовка черновиков"></section></div><div class="pwFooter">Изменения здесь не отправляют сообщения и не меняют состав очереди, ответственного или смену.</div>`;document.body.appendChild(dialog);$('pwClose').onclick=close;dialog.addEventListener('cancel',e=>{e.preventDefault();close()});dialog.addEventListener('keydown',e=>e.stopPropagation());dialog.addEventListener('close',event=>{
 // Native modal close may already have returned focus before this queued event.
 // Preserve a later user focus choice; restore only when focus still needs a home.
 const active=document.activeElement,closedDialog=event.currentTarget;
 if(closedDialog.open)return;
 const returnedToMenu=focusBack?.id==='pwGroupOpen'&&active?.id==='m2ConversationMenuToggle';
 if(returnedToMenu||!usefulFocus()||closedDialog.contains(active)||!active.getClientRects().length)restoreFocus(focusBack,$('pwGroupOpen')||$('pwOpen'));
});$('pwRetrySnapshot').onclick=()=>snapshot();$('pwCheckOperation').onclick=()=>reconcile();$('pwRebaseConflict').onclick=async()=>{if(pending||busy)return;const ok=await snapshot();if(ok){conflict=false;persist();setStatus('Актуальные настройки загружены. Ваш черновик сохранён; проверьте его и сохраните явно.');renderDialog()}}}
async function open({client=false,mode='settings',focusSource=null}={}){if(!authenticated())return false;ensureDialog();current=Number(S.current||0);dialogMode=mode;if(mode==='group-picker')groupTarget=current;if(!dialog.open){focusBack=focusTarget(focusSource||document.activeElement);dialog.showModal();window.WorkspaceV2Mobile?.openOverlay?.('personal-workspace',()=>close({fromHistory:true}))}renderDialog();if(!ready)await snapshot();if(client)$('pwClient')?.querySelector('button')?.focus();if(mode==='group-picker')$('pwGroups')?.querySelector('[data-pw-group-membership],#pwGroupPickerCreate')?.focus();return true}
function close({fromHistory=false}={}){persist();dialog?.close();if(!fromHistory)window.WorkspaceV2Mobile?.closeOverlay?.('personal-workspace')}
function hasOpenDialog(){return !!dialog?.open}
function back(){if(!dialog?.open)return false;if(dialogMode==='group-editor'){if(groupReturnMode==='lane')close();else{dialogMode=groupReturnMode;renderDialog();($('pwGroupPickerCreate')||$('pwCreateGroup'))?.focus()}}else close();return true}
function disabled(){return !authenticated()||!ready||busy||!!pending||conflict}
function updateBusy(){renderDirectPins();renderGroupTools();const newGroup=$('pwNewGroup');if(newGroup)newGroup.disabled=disabled();if(!dialog)return;const cancelGroup=$('pwGroupCancel');if(cancelGroup)cancelGroup.disabled=busy||!!pending;dialog.querySelectorAll('[data-pw-write]').forEach(node=>node.disabled=disabled()||node.dataset.pwUnavailable==='true');$('pwCheckOperation').hidden=!pending;$('pwCheckOperation').disabled=busy||!authenticated();$('pwRebaseConflict').hidden=!conflict;$('pwRetrySnapshot').disabled=busy||!authenticated();dialog.setAttribute('aria-busy',busy?'true':'false');dialog.setAttribute('data-pw-recovery',pending||conflict||statusError?'true':'false')}
// Direct favorites share confirmed pins and the existing one-flight/receipt path.
// The scope is captured by each control, so an old DOM handler cannot act after
// an account change or reauthentication, even while a new snapshot is loading.
function validPinScope(scope){return !!scope&&scope.epoch===epoch&&scope.owner===owner&&scope.generation===generation&&authenticated()&&(!scope.currentOnly||(Number(S.current)===scope.target&&Number(S.detail?.conversation?.id)===scope.target))}
function pinResult(op,kind,message=''){if(op?.action!=='pin')return;pinFeedback={conversationId:Number(op.data.conversation_id),enabled:op.data.enabled===true,kind,message};renderDirectPins()}
function pinControlState(id){
 const operation=pending?.action==='pin'&&Number(pending.data.conversation_id)===id?pending:null;
 if(operation){const checking=busy&&pinFeedback?.kind==='unknown';return {kind:busy?(checking?'checking':'saving'):'unknown',enabled:operation.data.enabled===true,message:busy?(checking?'Проверяем сохранение…':'Сохраняем избранное…'):'Неизвестно, сохранилось ли изменение. Проверьте сохранение.'}}
 return pinFeedback?.conversationId===id?pinFeedback:null;
}
async function changeDirectPin(id,enabled,scope){
 if(!validPinScope(scope)||disabled()||!Number.isInteger(id)||id<=0)return false;
 if(pinIndex.has(id)===enabled){pinFeedback=null;renderDirectPins();return true}
 return mutate('pin',{conversation_id:id,enabled});
}
async function recoverDirectPin(id,scope){
 if(!validPinScope(scope)||busy)return false;
 const feedback=pinControlState(id);
 if(pending){if(pending.action==='pin'&&Number(pending.data.conversation_id)===id)return reconcile();return false}
 if(conflict){
  const ticket=epoch,ok=await snapshot();if(ticket!==epoch||!validPinScope(scope)||!ok)return false;
  conflict=false;pinFeedback=null;persist();setStatus('Актуальное избранное загружено. Проверьте его перед изменением.');renderDialog();renderDirectPins();return true;
 }
 if(!ready)return snapshot();
 if(feedback?.kind==='error')return changeDirectPin(id,feedback.enabled,scope);
 return false;
}
function renderPinControl(control){
 const button=control.querySelector('[data-pw-pin]'),status=control.querySelector('.pwDirectPinStatus'),recovery=control.querySelector('[data-pw-pin-recovery]');if(!button||!status||!recovery)return;
 const id=Number(button.dataset.pwPin),scope=control.pwPinScope,valid=Number.isInteger(id)&&id>0&&validPinScope(scope),known=valid&&ready,pinned=known&&pinIndex.has(id),feedback=valid?pinControlState(id):null;
 const unavailable=!known,blocked=unavailable||disabled(),saving=!!feedback&&['saving','checking'].includes(feedback.kind);
 const recoveryKind=['unknown','checking'].includes(feedback?.kind)?'unknown':conflict&&feedback?.kind==='error'?'conflict':feedback?.kind==='error'?'retry':!ready&&statusError&&valid?'snapshot':'';
 button.disabled=!valid||!ready;button.setAttribute('aria-disabled',blocked?'true':'false');button.setAttribute('aria-pressed',known?String(pinned):'mixed');button.setAttribute('aria-busy',saving?'true':'false');
 const label=known?(pinned?'Убрать из избранного':'В избранное'):'Избранное пока недоступно';
 button.setAttribute('aria-label',label+' · только для вас');button.title=label+' · только для вас';button.textContent=pinned?'★':'☆';
 control.dataset.pwPinState=!valid?'unavailable':feedback?.kind||(!ready?'loading':pinned?'pinned':'available');
 const message=feedback?.message||(!ready&&statusError&&valid?'Не удалось загрузить избранное.':'');
 status.textContent=message;status.hidden=!message;status.classList.toggle('error',!!recoveryKind);
 recovery.hidden=!recoveryKind;recovery.textContent={unknown:'Проверить сохранение',conflict:'Обновить избранное',retry:'Повторить',snapshot:'Повторить загрузку'}[recoveryKind]||'';
 const feedbackBox=control.querySelector('.pwPinFeedback');if(feedbackBox){feedbackBox.hidden=!message&&!recoveryKind;if(!feedbackBox.hidden&&control.isConnected){const bounds=control.closest('#inboxList')?.getBoundingClientRect(),buttonBox=button.getBoundingClientRect(),feedbackHeight=feedbackBox.getBoundingClientRect().height,bottom=bounds?.bottom??document.documentElement.clientHeight,top=bounds?.top??0;control.dataset.pwPinPlacement=bottom-buttonBox.bottom<feedbackHeight+4&&buttonBox.top-top>=feedbackHeight+4?'above':'below'}}recovery.disabled=!valid;recovery.setAttribute('aria-disabled',busy?'true':'false');recovery.setAttribute('aria-busy',busy?'true':'false');
}
function renderDirectPins(){document.querySelectorAll('.pwDirectPinControl').forEach(renderPinControl)}
function createPinControl(conversationId,{id='',className='',currentOnly=false}={}){
 const target=Number(conversationId),control=document.createElement('span'),button=document.createElement('button'),status=document.createElement('span'),recovery=document.createElement('button'),feedbackBox=document.createElement('span');
 control.className='pwDirectPinControl'+(className?' '+className:'');control.pwPinScope={owner,generation,epoch,currentOnly:currentOnly===true,target};
 button.type='button';button.className='pwDirectPin';if(id)button.id=id;button.dataset.pwPin=String(target);
 status.className='pwDirectPinStatus';status.setAttribute('role','status');status.setAttribute('aria-live','polite');
 feedbackBox.className='pwPinFeedback';recovery.type='button';recovery.className='pwPinRecovery';recovery.dataset.pwPinRecovery=String(target);
 const stopKey=e=>{if(e.key==='Enter'||e.key===' ')e.stopPropagation()};button.onkeydown=stopKey;recovery.onkeydown=stopKey;
 button.onclick=e=>{e.stopPropagation();if(!control.isConnected||!validPinScope(control.pwPinScope)||disabled())return;button.focus({preventScroll:true});void changeDirectPin(target,!pinIndex.has(target),control.pwPinScope)};
 recovery.onclick=e=>{e.stopPropagation();if(!control.isConnected)return;void recoverDirectPin(target,control.pwPinScope)};
 control.appendChild(button);feedbackBox.appendChild(status);feedbackBox.appendChild(recovery);control.appendChild(feedbackBox);renderPinControl(control);return control;
}
function actionButton(text,attributes){return `<button type="button" data-pw-write ${attributes}>${text}</button>`}
function options(map,selected){return Object.entries(map).map(([value,label])=>`<option value="${attr(value)}"${String(selected)===value?' selected':''}>${esc(label)}</option>`).join('')}
function selectMarkup(id,label,map,value){return `<label for="${id}">${label}<select id="${id}">${options(map,value)}</select></label>`}
const tabQueues={waiting:'Новые',mine:'Мои',all:'Все открытые',closed:'Закрытые'};
const tabChannels={max:'MAX',telegram:'Telegram',website:'Сайт'};
function tabValues(tab,key,legacy){if(Array.isArray(tab?.[key]))return [...tab[key]];const value=tab?.[legacy];return value?[value]:[]}
function tabEditorValues(tab){return {...tab,queues:Array.isArray(tab.queues)?[...tab.queues]:[tab.queue||'all'],channels:tabValues(tab,'channels','channel'),source_ids:tabValues(tab,'source_ids','source_id'),label_ids:tabValues(tab,'label_ids','label_id')}}
function tabQueue(tab){const values=Array.isArray(tab?.queues)?tab.queues:[tab?.queue||'all'];return values.length===1?values[0]:'all'}
function choiceText(map,values,empty){return values.length?values.map(value=>map[value]||String(value)).join(', '):empty}
function multiMarkup(id,label,key,map,values,empty,open=false){return `<fieldset id="${id}" class="pwMulti"><legend>${label}</legend><details${open?' open':''}><summary><span id="${id}Summary">${esc(choiceText(map,values,empty))}</span></summary><div class="pwChoices">${Object.entries(map).map(([value,name])=>`<label class="pwCheck"><input id="${id}Choice${attr(value)}" type="checkbox" data-pw-choice="${key}" value="${attr(value)}"${values.map(String).includes(value)?' checked':''}>${esc(name)}</label>`).join('')||'<p class="pwEmpty">Пока нет доступных значений</p>'}</div></details><small>${key==='queues'?'Выберите одну или несколько очередей':'Ничего не выбрано — без ограничения'}</small></fieldset>`}
function beginTab(id=0){if(busy||pending)return false;if(tabDraft&&!window.confirm('Заменить несохранённый черновик вкладки?'))return false;tabDraft=tabEditorValues(id?state.tabs.find(t=>Number(t.id)===Number(id)):{id:0,name:'',queue:'mine',channel:'',source_id:0,label_id:0,reply_needed:false,pinned_only:false});draftRevision++;persist();renderTabs();$('pwTabName')?.focus();return true}
function beginLabel(id=0){if(busy||pending)return false;if(labelDraft&&!window.confirm('Заменить несохранённый черновик метки?'))return false;labelDraft=id?{...state.labels.find(l=>Number(l.id)===Number(id))}:{id:0,name:''};draftRevision++;persist();renderLabels();$('pwLabelName')?.focus();return true}
function renderTabs(){
 const box=$('pwTabs');if(!box)return;
 const expanded=new Set([...box.querySelectorAll('.pwMulti details[open]')].map(node=>node.parentElement.id));
 if(tabDraft)tabDraft=tabEditorValues(tabDraft);
 const sources={};(S.filterSources||[]).forEach(source=>{if(Number(source.id)>0)sources[source.id]=source.name||source.display_name||source.label||String(source.id)});
 for(const id of tabDraft?.source_ids||[])if(!sources[id])sources[id]='Источник #'+id+' — проверьте доступ';
 const labels={};ordinaryLabels().forEach(label=>labels[label.id]=label.name);
 for(const id of tabDraft?.label_ids||[])if(!labels[id])labels[id]='Удалённая метка #'+id;
 const summary=tab=>{if(isGroup(tab))return 'Личная группа · состав меняется только вручную';
  const values=tabEditorValues(tab),parts=[choiceText(tabQueues,values.queues,'Все открытые')];
  if(values.channels.length)parts.push(choiceText(tabChannels,values.channels,''));
  if(values.source_ids.length)parts.push('источников: '+values.source_ids.length);
  if(values.label_ids.length)parts.push('меток: '+values.label_ids.length);
  if(values.reply_needed)parts.push('ждут ответа');if(values.pinned_only)parts.push('закреплённые');
  if(values.label_ids.some(id=>!state.labels.some(label=>Number(label.id)===Number(id))))parts.push('Метка удалена — измените условия');
  return parts.join(' · ');
 };
 box.innerHTML=`<div class="pwSectionHead"><h3>Мои вкладки</h3>${actionButton('+ Вкладка','id="pwNewTab"')}</div><p>Личные подборки доступных диалогов. Проект, источник, менеджер и поиск списка действуют дополнительно.</p><div class="pwRows">${state.tabs.map((tab,i)=>`<div class="pwRow"><span><strong>${esc(tab.name)}</strong><small>${esc(summary(tab))}</small></span><div class="pwRowActions">${actionButton(isGroup(tab)?'Переименовать':'Изменить',isGroup(tab)?`data-pw-edit-group="${tab.id}"`:`data-pw-edit-tab="${tab.id}"`)}${i?actionButton('↑',`data-pw-move-tab="${tab.id}" data-pw-direction="-1" aria-label="Поднять вкладку ${attr(tab.name)}"`):''}${i<state.tabs.length-1?actionButton('↓',`data-pw-move-tab="${tab.id}" data-pw-direction="1" aria-label="Опустить вкладку ${attr(tab.name)}"`):''}${actionButton('Удалить',isGroup(tab)?`data-pw-delete-group="${tab.id}"`:`data-pw-delete-tab="${tab.id}"`)}</div></div>`).join('')||(ready?'<p class="pwEmpty">Создайте подборку, например «Telegram — ждут ответа».</p>':'<p class="pwEmpty">Настройки ещё не загружены.</p>')}</div>${tabDraft?`<form id="pwTabEditor" class="pwEditor"><label for="pwTabName">Название<input id="pwTabName" maxlength="64" required value="${attr(tabDraft.name)}"></label><p class="pwConditionHint">Можно выбрать несколько значений. В одном условии подходит любое выбранное значение; разные условия должны выполняться вместе.</p><div class="pwGrid">${multiMarkup('pwTabQueue','Очереди','queues',tabQueues,tabDraft.queues,'Выберите очередь',expanded.has('pwTabQueue'))}${multiMarkup('pwTabChannel','Каналы','channels',tabChannels,tabDraft.channels,'Любой канал',expanded.has('pwTabChannel'))}${multiMarkup('pwTabSource','Источники','source_ids',sources,tabDraft.source_ids,'Любой источник',expanded.has('pwTabSource'))}${multiMarkup('pwTabLabel','Личные метки','label_ids',labels,tabDraft.label_ids,'Любая метка',expanded.has('pwTabLabel'))}</div><label class="pwCheck"><input id="pwTabReply" type="checkbox" ${tabDraft.reply_needed?'checked':''}>Только ожидающие ответа</label><label class="pwCheck"><input id="pwTabPinned" type="checkbox" ${tabDraft.pinned_only?'checked':''}>Только мои закреплённые</label><div class="pwEditorActions"><button id="pwTabSave" data-pw-write type="submit">Сохранить вкладку</button><button id="pwTabCancel" type="button">Отмена</button></div></form>`:''}`;
 $('pwNewTab').onclick=()=>beginTab();bindGroupManagement(box);
 box.querySelectorAll('[data-pw-edit-tab]').forEach(button=>button.onclick=()=>beginTab(button.dataset.pwEditTab));
 box.querySelectorAll('[data-pw-delete-tab]').forEach(button=>button.onclick=()=>{if(window.confirm('Удалить личную вкладку? Диалоги и клиенты останутся.'))void mutate('tab_delete',{id:Number(button.dataset.pwDeleteTab)})});
 box.querySelectorAll('[data-pw-move-tab]').forEach(button=>button.onclick=()=>{const ids=state.tabs.map(tab=>Number(tab.id)),i=ids.indexOf(Number(button.dataset.pwMoveTab)),j=i+Number(button.dataset.pwDirection);if(i>=0&&j>=0&&j<ids.length){[ids[i],ids[j]]=[ids[j],ids[i]];void mutate('tab_reorder',{ids})}});
 if(tabDraft){
  const groups={queues:['pwTabQueue',tabQueues,'Выберите очередь'],channels:['pwTabChannel',tabChannels,'Любой канал'],source_ids:['pwTabSource',sources,'Любой источник'],label_ids:['pwTabLabel',labels,'Любая метка']};
  const capture=()=>{tabDraft={...tabDraft,name:$('pwTabName').value,reply_needed:$('pwTabReply').checked,pinned_only:$('pwTabPinned').checked};draftRevision++;persist()};
  box.querySelectorAll('[data-pw-choice]').forEach(input=>input.addEventListener('change',()=>{
   const field=input.dataset.pwChoice,value=field==='source_ids'||field==='label_ids'?Number(input.value):input.value,selected=new Set(tabDraft[field]);
   if(input.checked)selected.add(value);else selected.delete(value);tabDraft[field]=[...selected];
   const [id,map,empty]=groups[field];$(id+'Summary').textContent=choiceText(map,tabDraft[field],empty);capture();
  }));
  ['pwTabName','pwTabReply','pwTabPinned'].forEach(id=>$(id).addEventListener(id==='pwTabName'?'input':'change',capture));
  $('pwTabEditor').onsubmit=event=>{event.preventDefault();capture();if(!tabDraft.queues.length){setStatus('Выберите хотя бы одну очередь.',true);$('pwTabQueue').querySelector('details').open=true;$('pwTabQueueChoicewaiting')?.focus();return}const {id,queue,channel,source_id,label_id,...tab}=tabDraft;void mutate('tab_save',{id:Number(id||0),tab},'tab')};
  $('pwTabCancel').onclick=()=>{if(busy||pending)return;tabDraft=null;persist();renderTabs();$('pwNewTab')?.focus()};
 }
 updateBusy();
}
function renderLabels(){const box=$('pwLabels');if(!box)return;box.innerHTML=`<div class="pwSectionHead"><h3>Мои метки</h3>${actionButton('+ Метка','id="pwNewLabel"')}</div><p>Один клиент может входить в несколько ваших подборок.</p><div class="pwRows">${ordinaryLabels().map(l=>`<div class="pwRow"><strong>${esc(l.name)}</strong><div class="pwRowActions">${actionButton('Изменить',`data-pw-edit-label="${l.id}"`)}${actionButton('Удалить',`data-pw-delete-label="${l.id}"`)}</div></div>`).join('')||(ready?'<p class="pwEmpty">Метки пока не созданы.</p>':'<p class="pwEmpty">Настройки ещё не загружены.</p>')}</div>${labelDraft?`<form id="pwLabelEditor" class="pwEditor"><label for="pwLabelName">Название метки<input id="pwLabelName" maxlength="64" required value="${attr(labelDraft.name)}"></label><div class="pwEditorActions"><button id="pwLabelSave" data-pw-write type="submit">Сохранить метку</button><button id="pwLabelCancel" type="button">Отмена</button></div></form>`:''}`;$('pwNewLabel').onclick=()=>beginLabel();box.querySelectorAll('[data-pw-edit-label]').forEach(b=>b.onclick=()=>beginLabel(b.dataset.pwEditLabel));box.querySelectorAll('[data-pw-delete-label]').forEach(b=>b.onclick=()=>{if(window.confirm('Удалить только вашу метку и её отметки? Клиенты и диалоги останутся.'))void mutate('label_delete',{id:Number(b.dataset.pwDeleteLabel)})});if(labelDraft){$('pwLabelName').addEventListener('input',()=>{labelDraft={...labelDraft,name:$('pwLabelName').value};draftRevision++;persist()});$('pwLabelEditor').onsubmit=e=>{e.preventDefault();void mutate('label_save',{id:Number(labelDraft.id||0),name:labelDraft.name},'label')};$('pwLabelCancel').onclick=()=>{if(busy||pending)return;labelDraft=null;persist();renderLabels();$('pwNewLabel')?.focus()}}updateBusy()}
function renderClient(){const box=$('pwClient');if(!box)return;const focus=focusTarget();const c=S.detail?.conversation,valid=current>0&&Number(S.current)===current&&Number(c?.id)===current;box.hidden=!valid;if(!valid){box.innerHTML='';return}const pinned=state.pins.some(id=>Number(id)===current);box.innerHTML=`<h3>Мои отметки: ${esc(c.display_name||'Клиент')}</h3><p>Личные отметки не меняют ответственного менеджера.</p>${actionButton(pinned?'Открепить':'Закрепить у меня',`id="pwPin" aria-pressed="${pinned}"`)}<div class="pwClientLabels">${ordinaryLabels().map(l=>`<label class="pwCheck"><input data-pw-write data-pw-membership="${l.id}" type="checkbox" ${(state.members[String(l.id)]||[]).some(id=>Number(id)===current)?'checked':''}>${esc(l.name)}</label>`).join('')||'<p class="pwEmpty">Создайте метку ниже, чтобы отметить этого клиента.</p>'}</div>`;const captured=current;$('pwPin').onclick=()=>mutate('pin',{conversation_id:captured,enabled:!pinned});box.querySelectorAll('[data-pw-membership]').forEach(b=>b.onchange=()=>{const enabled=b.checked;renderClient();void mutate('label_membership',{conversation_id:captured,label_id:Number(b.dataset.pwMembership),enabled})});updateBusy();restoreFocus(focus)}
function renderSettings(){const box=$('pwSettings');if(!box)return;const draft=settingsDraft||state.settings,starts={...queues,pinned:'Закреплённые'};state.tabs.forEach(t=>starts['tab:'+t.id]=t.name);box.innerHTML=`<h3>Вид и начало работы</h3><form id="pwSettingsForm" class="pwEditor"><div class="pwGrid">${selectMarkup('pwStartTab','Стартовая вкладка',starts,draft.start_tab)}${selectMarkup('pwDensity','Плотность списка',{comfortable:'Обычная',compact:'Компактная'},draft.density)}${selectMarkup('pwFont','Текст',{normal:'Обычный',large:'Крупный'},draft.font)}</div>${document.body.classList.contains('manager2')?`<label class="pwCheck"><input id="pwHideAiReadyNotice" type="checkbox" ${draft.ai_ready_notice==='hide'?'checked':''}>Не показывать «AI — Ответ готов» в переписке</label><p>Кнопка AI в форме сообщения остаётся видимой.</p>`:''}<p>Сохранённый вид применяется на других устройствах. Стартовая вкладка открывается при следующем входе; текущая переписка не переключится.</p><button id="pwSettingsSave" data-pw-write type="submit">Сохранить настройки</button></form>`;['pwStartTab','pwDensity','pwFont',...($('pwHideAiReadyNotice')?['pwHideAiReadyNotice']:[])].forEach(id=>$(id).addEventListener('change',()=>{settingsDraft={...state.settings,...settingsDraft,start_tab:$('pwStartTab').value,density:$('pwDensity').value,font:$('pwFont').value,ai_ready_notice:$('pwHideAiReadyNotice')?($('pwHideAiReadyNotice').checked?'hide':'show'):(settingsDraft||state.settings).ai_ready_notice||'show'};draftRevision++;persist()}));$('pwSettingsForm').onsubmit=e=>{e.preventDefault();void mutate('settings',{settings:{...(settingsDraft||state.settings)}},'settings')};updateBusy()}
function renderDialog(){if(!dialog||!dialog.open)return;const focus=document.activeElement,target=focusTarget(focus),caret=typeof focus?.selectionStart==='number'?[focus.selectionStart,focus.selectionEnd]:null;renderGroups();renderTabs();renderLabels();renderClient();renderSettings();renderPreparation();syncDialogMode();setStatus(lastError,statusError);updateBusy();const restored=restoreFocus(target);if(restored&&caret)restored.setSelectionRange?.(...caret)}
function finishMutation(result,op){busy=false;if(result?.queue_policy&&Number(result.queue_policy.version)>=Number(queuePolicy?.version||0))queuePolicy=result.queue_policy;if(op.action==='queue_preparation_policy'&&result?.error==='forbidden')queuePolicy=null;if(unknown(result)){pinResult(op,'unknown','Неизвестно, сохранилось ли изменение. Проверьте сохранение.');setStatus('Исход сохранения неизвестен. Не повторяйте изменение: нажмите «Проверить сохранение». Ваш черновик сохранён.',true);persist();updateBusy();return false}pending=null;if(!result.ok){conflict=result.error==='conflict';pinResult(op,'error',conflict?'Избранное изменено в другом окне. Загрузите актуальное состояние.':'Не удалось изменить избранное.');setStatus(errorText(result),true);persist();renderDialog();if(!usefulFocus())restoreFocus(op.focus);return false}if(!adopt(result)){pending=op;pinResult(op,'unknown','Изменение подтверждено, но актуальное избранное ещё недоступно.');setStatus('Сервер подтвердил изменение, но актуальные настройки недоступны. Проверьте сохранение.',true);persist();updateBusy();return false}pinResult(op,'success');const unchanged=draftRevision===op.revision,selectCreated=op.action==='group_create'&&op.returnMode==='lane'&&dialog?.open&&dialogMode==='group-editor'&&unchanged;if(op.editor==='tab'){if(unchanged)tabDraft=null;else if(tabDraft&&!Number(tabDraft.id)){const saved=state.tabs.find(t=>t.name===op.data.tab.name);if(Number(result.id)>0)tabDraft.id=Number(result.id);else if(saved)tabDraft.id=Number(saved.id);else conflict=true}}if(op.editor==='label'){if(unchanged)labelDraft=null;else if(labelDraft&&!Number(labelDraft.id)){const saved=state.labels.find(l=>l.name===op.data.name);if(Number(result.id)>0)labelDraft.id=Number(result.id);else if(saved)labelDraft.id=Number(saved.id);else conflict=true}}if(op.editor==='group'){if(unchanged){groupDraft=null;dialogMode=op.returnMode==='group-picker'?'group-picker':'settings'}else if(groupDraft&&!Number(groupDraft.id)){const saved=groups().find(t=>t.name===op.data.name);if(Number(result.id)>0)groupDraft.id=Number(result.id);else if(saved)groupDraft.id=Number(saved.id);else conflict=true}}if(op.editor==='settings'&&unchanged)settingsDraft=null;if(op.editor==='preparation'&&unchanged&&preparationDraft)preparationDraft={...preparationDraft,mode:'unchanged'};if(selection&&!startValid(selection)&&!(unavailableGroup?.selection===selection)){clearSelection();window.WorkspaceV2Inbox?.setQueue('waiting',{personal:true});void window.WorkspaceV2Inbox?.load({preserveScroll:false})}else if(selection&&!selectCreated&&(['tab_save','tab_delete','label_delete','label_membership','pin'].includes(op.action)||(['group_delete','group_membership'].includes(op.action)&&selection==='tab:'+Number(op.data.id))))void window.WorkspaceV2Inbox?.load({preserveScroll:true});setStatus(op.action==='group_membership'?(op.data.enabled?'Добавлен в группу. Видно только вам.':'Убран из группы. Диалог остаётся доступен.'):(['preparation_policy','queue_preparation_policy'].includes(op.action)?'Автоподготовка настроена.':'Сохранено. Изменения видны только вам.'));persist();renderDialog();if(selectCreated){const created=groups().find(tab=>Number(tab.id)===Number(result.id))||groups().find(tab=>tab.name===op.data.name);close();if(created){void selectSelection('tab:'+created.id);document.querySelector(`[data-pw-selection="tab:${Number(created.id)}"]`)?.focus({preventScroll:true})}}if(!usefulFocus()){if(unchanged&&op.editor){const target=op.editor==='tab'?$('pwNewTab'):op.editor==='label'?$('pwNewLabel'):op.editor==='group'?($('pwGroupPickerCreate')||$('pwCreateGroup')):$('pwSettingsSave');target?.focus({preventScroll:true})}else restoreFocus(op.focus,$('pwGroupOpen'))}return true}
async function mutate(action,data={},editor=''){if(disabled())return false;const op={action,data:JSON.parse(JSON.stringify(data)),operation_id:operationId(),expected_version:version,revision:draftRevision,editor,returnMode:editor==='group'?groupReturnMode:'',focus:focusTarget()},scope=epoch;readTicket++;loading=null;pending=op;busy=true;pinResult(op,'saving','Сохраняем избранное…');persist();setStatus('Сохраняем…');updateBusy();const result=await request(action,{...op.data,expected_version:op.expected_version,operation_id:op.operation_id});if(scope!==epoch||!authenticated()||pending!==op)return false;return finishMutation(result,op)}
async function reconcile(){if(!pending||busy||!authenticated())return false;const op=pending,scope=epoch;pinResult(op,'unknown','Проверяем сохранение…');busy=true;updateBusy();const receipt=await request('operation',{operation_id:op.operation_id});if(scope!==epoch||!authenticated()||pending!==op)return false;busy=false;if(receipt.ok&&receipt.found&&receipt.result){let result=receipt.result;if(result.ok&&!validState(result)){const snapshotResult=await request('snapshot');if(scope!==epoch||!authenticated()||pending!==op)return false;if(snapshotResult.ok&&validState(snapshotResult))result={...snapshotResult,ok:true};else{setStatus('Изменение подтверждено, но настройки ещё не загрузились. Проверьте снова.',true);updateBusy();return false}}return finishMutation(result,op)}if(receipt.ok&&receipt.found===false){setStatus('Сервер пока не подтвердил исход операции. Черновик сохранён; повторное изменение заблокировано. Проверьте сохранение позже.',true);persist();updateBusy();return false}setStatus('Исход пока неизвестен. Повторное изменение заблокировано; проверьте сохранение позже.',true);updateBusy();return false}

function preparationPermission(cid=Number(S.current||0),assigned=Number(S.detail?.conversation?.manager_id||0)){
 const own=assigned===owner,policy=assigned===0?queuePolicy?.rule:own?state.ai_preparation:null;
 const entry=policy?.conversations?.[String(cid)]||null,individual=!!entry&&!entry.inherit,rule=individual?entry:policy?.all||null;
 const until=rule?.until_utc?Date.parse(rule.until_utc.replace(' ','T')+'Z'):null,expired=until!==null&&until<=Date.now();
 return {allowed:authenticated()&&ready&&(!rule||rule.enabled&&!expired),mode:rule?(expired?'expired':rule.enabled?'enabled':'disabled'):'legacy',
  token:JSON.stringify([owner,generation,cid,assigned,rule,entry?.version||null]),until,individual};
}
async function loadQueuePreparation(){
 if(queueLoading||!authenticated()||S.manager?.role!=='admin')return;
 const captured=epoch;queueLoading=true;
 const result=await request('queue_preparation_snapshot');
 if(captured!==epoch||!authenticated())return;
 queueLoading=false;queueChecked=true;
 queuePolicy=result.ok&&result.queue_policy?result.queue_policy:null;
 renderPreparation();window.WorkspaceV2AiDraft?.sync?.();
}
function preparationSummary(permission){
 if(permission.mode==='legacy')return 'Действует текущий режим подготовки';
 if(permission.mode==='expired')return 'Срок истёк · автоподготовка остановлена';
 if(!permission.allowed)return 'Автоподготовка выключена';
 return permission.until?'Включена до '+new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Kaliningrad',dateStyle:'short',timeStyle:'short'}).format(permission.until)+' · Калининград':'Включена постоянно';
}
async function openPreparation(focusSource=null){
 if(!authenticated()||$('m2ReplyEditor')?.open)return false;
 const opened=await open({focusSource});if(!opened)return false;
 await snapshot();if(!authenticated()||!dialog?.open)return false;
 renderPreparation();$('pwPreparation')?.scrollIntoView({block:'start'});$('pwPreparationScope')?.focus({preventScroll:true});
 if(S.manager?.role==='admin')void loadQueuePreparation();return true;
}
function renderPreparation(){
 const box=$('pwPreparation');if(!box)return;
 box.hidden=dialogMode!=='settings';if(box.hidden)return;
 if(S.manager?.role!=='admin')queuePolicy=null;
 const c=S.detail?.conversation,cid=Number(S.current||0),own=cid>0&&Number(c?.id)===cid&&Number(c.manager_id)===owner&&c.status==='manager';
 const scopes={...(own?{conversation:'Этот диалог'}:{}),all:'Все мои текущие и новые диалоги',...(queuePolicy?{queue:'Первичная очередь'}:{})};
 if(!preparationDraft)preparationDraft={scope:own?'conversation':'all',conversation_id:cid,mode:'unchanged',term:'permanent',until:''};
 const draft=preparationDraft,selected=scopes[draft.scope]?draft.scope:(draft.scope==='queue'?'queue':draft.scope),targetValid=draft.scope!=='conversation'||own&&draft.conversation_id===cid;
 const source=draft.scope==='queue'?queuePolicy?.rule:state.ai_preparation;
 const permission=preparationPermission(draft.conversation_id,draft.scope==='queue'?0:owner);
 const selectedRule=draft.scope==='conversation'?source?.conversations?.[String(draft.conversation_id)]:source?.all;
 const summary=draft.scope==='all'?preparationSummary({...preparationPermission(0,owner),individual:false}):preparationSummary(permission);
 const blocked=!targetValid||draft.mode==='unchanged'||draft.scope==='queue'&&!queuePolicy;
 box.innerHTML=`<h3>Автоподготовка черновиков</h3><p>Помощник готовит ответ или проверки после новых сообщений туриста. Отправляете вы.</p><p id="pwPreparationEffective" role="status">${esc(summary)}${selectedRule?.inherit?' · По общему правилу':''}</p><form id="pwPreparationForm" class="pwEditor"><div class="pwGrid">${selectMarkup('pwPreparationScope','Где действует',scopes,selected)}${selectMarkup('pwPreparationMode','Действие',{unchanged:'Выберите действие',enabled:'Подготавливать черновики',disabled:'Не подготавливать',...(draft.scope==='conversation'?{inherit:'По общему правилу'}:{})},draft.mode)}${selectMarkup('pwPreparationTerm','Срок',{permanent:'Постоянно',until:'До указанного времени'},draft.term)}<label for="pwPreparationUntil" ${draft.term==='until'&&draft.mode==='enabled'?'':'hidden'}>До · время Калининграда<input id="pwPreparationUntil" type="datetime-local" value="${attr(draft.until)}"></label></div><button id="pwPreparationSave" type="submit" data-pw-write data-pw-unavailable="${blocked}">Сохранить автоподготовку</button><button id="pwPreparationStop" type="button" data-pw-write data-pw-unavailable="${!targetValid||draft.scope==='queue'&&!queuePolicy}">${draft.scope==='queue'?'Выключить для первичной очереди':'Выключить во всех моих диалогах'}</button></form>${S.manager?.role==='admin'&&!queuePolicy?`<p>${queueLoading?'Загружаем настройки первичной очереди…':queueChecked?'Настройки первичной очереди недоступны.':'Настройку первичной очереди может менять только администратор.'}</p>`:''}`;
 const termLabel=$('pwPreparationTerm').parentElement;if(termLabel)termLabel.hidden=draft.mode!=='enabled';
 for(const id of ['pwPreparationScope','pwPreparationMode','pwPreparationTerm','pwPreparationUntil']){
  $(id).setAttribute('data-pw-write','');
  $(id).addEventListener('change',()=>{
   preparationDraft={...draft,scope:$('pwPreparationScope').value,mode:$('pwPreparationMode').value,term:$('pwPreparationTerm').value,until:$('pwPreparationUntil').value};
   if(id==='pwPreparationScope'){preparationDraft.mode='unchanged';preparationDraft.conversation_id=cid;}
   draftRevision++;persist();renderPreparation();updateBusy();restoreFocus({id});
  });
 }
 const save=async stop=>{
  if(disabled()||!targetValid)return;
  const queued=draft.scope==='queue';if(queued&&!queuePolicy)return;
  let command={scope:stop?'stop_all':draft.scope==='conversation'?(draft.mode==='inherit'?'clear':'conversation'):'all'};
  if(command.scope==='conversation'||command.scope==='clear')command.conversation_id=draft.conversation_id;
  if(command.scope!=='clear'){
   command.enabled=!stop&&draft.mode==='enabled';command.until_utc=null;
   if(command.enabled&&draft.term==='until'){
    const date=new Date(draft.until+':00+02:00');
    if(!draft.until||Number.isNaN(date.getTime())||date.getTime()<=Date.now()){setStatus('Укажите будущие дату и время.',true);return;}
    command.until_utc=date.toISOString().slice(0,19).replace('T',' ');
   }
  }
  if(queued)command.expected_queue_version=Number(queuePolicy.version);
  await mutate(queued?'queue_preparation_policy':'preparation_policy',command,'preparation');
 };
 $('pwPreparationForm').onsubmit=event=>{event.preventDefault();if(!blocked)void save(false)};
 $('pwPreparationStop').onclick=()=>void save(true);updateBusy();
}

window.WorkspaceV2PersonalWorkspace={preparationPermission,openPreparation,bind,activate,suspend,reset,prepareInitialSelection,selectionScope,selectionFilterScope,clearSelection,selectSelection,fetchRows,enhanceRows,enhanceRenderedList,rendered:enhanceRenderedList,conversationChanged,selectionInfo,open,openGroups,beginGroup,back,hasOpenDialog,snapshot,mutate,reconcile,createPinControl,renderDirectPins,showAiReadyNotice:()=>authenticated()&&ready&&state.settings.ai_ready_notice!=='hide',supportsAiReadiness:()=>authenticated()&&ready&&readinessSupported};
})();
