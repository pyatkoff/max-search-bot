(function(){
const W=window.WorkspaceV2,{S,$,api,pipe,statusText}=W;let bound=false,busy=false,openSeq=0,opening=0,refreshEpoch=0,refreshPending=null,accessLost=false;const drafts=new Map();
let lifecycleFlight=null,lifecycleIssue=null,mediaFeedback=null;
let readView=null,readTimer=0;
function acceptReadPage(detail){
  const state=detail?.read_state,key=JSON.stringify(captureReplyContext());
  if(!state?.acknowledge||detail.supervisor_read||detail.owner_read){readView=null;return}
  if(!readView||readView.key!==key||readView.context!==state.context)readView={key,context:state.context,seen:new Set(),last:0,pending:false,attempt:''};
  readView.last=Math.max(readView.last,Number(state.last_read_message_id)||0);readView.attempt='';scheduleRead();
}
function readCurrent(view){return view===readView&&view.key===JSON.stringify(captureReplyContext())&&canRefreshVisible()&&!accessLost&&document.hasFocus?.()!==false&&!S.detail?.supervisor_read&&!S.detail?.owner_read}
function scheduleRead(){if(readTimer)return;readTimer=setTimeout(()=>{readTimer=0;void acknowledgeShown()},120)}
async function acknowledgeShown(){
  const view=readView,box=$('messages');if(!view||!readCurrent(view)||view.pending||!box?.getBoundingClientRect)return;
  const rect=box.getBoundingClientRect();if(rect.height<=0||rect.width<=0)return;
  const customer=new Set((S.detail?.messages||[]).filter(m=>m.direction==='inbound'&&m.sender_type==='customer').map(m=>Number(m.id)));
  let receipt,questionVisible=false;
  try{receipt=window.WorkspaceV2ReplyEditor?.ghostReadReceipt?.()}catch{/* A diagnostic failure cannot block read acknowledgement. */}
  for(const node of box.children){
    const id=Number(node.dataset.scrollMessageKey);if(id<=view.last||!customer.has(id))continue;
    const r=node.getBoundingClientRect(),top=Math.max(rect.top,r.top,0),bottom=Math.min(rect.bottom,r.bottom,window.innerHeight),left=Math.max(rect.left,r.left,0),right=Math.min(rect.right,r.right,window.innerWidth);
    if(bottom<=top||right<=left)continue;
    const hit=document.elementFromPoint?.((left+right)/2,(top+bottom)/2);if(hit&&!node.contains(hit))continue;
    // seen may include earlier frames. A receipt needs a current hit on this row.
    if(hit&&receipt?.message_id===id)questionVisible=true;
    view.seen.add(id);
  }
  const ids=[...view.seen].filter(id=>id>view.last).sort((a,b)=>a-b).slice(0,200),attempt=JSON.stringify(ids);
  if(!ids.length||view.attempt===attempt)return;view.attempt=attempt;view.pending=true;
  try{
    const data={conversation_id:Number(S.current),message_ids:ids,read_context:view.context};
    if(questionVisible&&ids.includes(receipt.message_id))data.ghost_receipt=receipt;
    const result=await api('ack_read',data,{isCurrent:()=>readCurrent(view)});
    if(!readCurrent(view)||result?.ok!==true||result.read_state?.context!==view.context)return;
    const previous=view.last;view.last=Math.max(view.last,Number(result.read_state.last_read_message_id)||0);S.detail.read_state=result.read_state;window.WorkspaceV2History?.render();
    for(const id of view.seen)if(id<=view.last)view.seen.delete(id);
    if(view.last>previous){
      // Inbox rereads authoritative counts, including any newer unseen arrival.
      void Promise.resolve(window.WorkspaceV2Inbox?.load({preserveScroll:true,deferIfCovered:true})).catch(()=>{});
      if(view.seen.size)scheduleRead();
    }
  }catch(e){}finally{view.pending=false}
}
const replySessionKey='workspaceV2.replySession.v1',draftLifetime=24*60*60*1000,maxStoredDrafts=20,maxStoredDraftLength=20000;
let replySessionOwner=0,savedSelection=0,draftSequence=0;
let photoViewer=null;
let handoffView=null;
function validId(value){return Number.isSafeInteger(value)&&value>0}
function validAiDraftId(value){return typeof value==='string'&&/^[a-f0-9]{32}$/.test(value)}
function calculationLink(value){return validAiDraftId(value?.calculationIntentId)&&Number.isInteger(value.calculationPartIndex)&&value.calculationPartIndex>=0&&value.calculationPartIndex<10?{calculation_intent_id:value.calculationIntentId,calculation_part_index:value.calculationPartIndex}:null}
function calculationAttempt(value){return value&&(value.calculationIntentId!==undefined||value.calculationPartIndex!==undefined||value.calculationInvalid===true)}
function restoreCalculation(value){const link=calculationLink(value);return link?{calculationIntentId:link.calculation_intent_id,calculationPartIndex:link.calculation_part_index}:calculationAttempt(value)?{calculationInvalid:true}:{}}
function validAttempt(value){return value&&validAiDraftId(value.id)&&typeof value.text==='string'&&value.text.trim().length>0&&value.text.length<=maxStoredDraftLength&&Number.isSafeInteger(value.version)&&value.version>0}
function pendingAttempt(id=S.current){return drafts.get(Number(id))?.attempt||null}
function newAttemptId(){const bytes=new Uint8Array(16);window.crypto.getRandomValues(bytes);return [...bytes].map(b=>b.toString(16).padStart(2,'0')).join('')}
function showPendingAttempt(state='unknown',{checked=false,error=''}={}){
  const errors={timeout:'Сервер не ответил за 20 секунд.',network:'Нет связи с сервером.',forbidden:'Нет доступа к проверке этой отправки. Обновите переписку.',unavailable:'Сервер временно недоступен.',invalid:'Сервер вернул неполный ответ.'};
  const message=error?'Не удалось проверить отправку. '+(errors[error]||errors.invalid)+' Черновик сохранён; повторная отправка заблокирована.':state==='not_found'?'Подтверждение пока не найдено. Это не означает, что сообщение не доставлено.':checked?(state==='processing'?'Проверили: отправка отмечена как незавершённая. Окончательного результата пока нет.':'Проверили: результат исходной отправки пока неизвестен.')+' Черновик сохранён; повторная отправка заблокирована.':'Отправка не подтверждена. Проверьте результат этой попытки; повторная отправка заблокирована.';
  setReplyStatus(message,'error');
  if(state==='not_found'&&!error){
    const button=document.createElement('button');button.type='button';button.textContent='Отменить непринятую попытку';button.onclick=()=>sendReply('cancel_send_attempt');button.addEventListener('mousedown',e=>{if(e.button===0)e.preventDefault()});$('replyStatus')?.appendChild(button);
  }
}
async function waitForAttemptResponse(start,isCurrent,controller=null){
  let active=true,timer=null;
  try{
    const deadline=new Promise((resolve,reject)=>{timer=setTimeout(()=>{active=false;reject(new Error('attempt_response_timeout'));controller?.abort()},20000)});
    return await Promise.race([start({isCurrent:()=>active&&isCurrent(),signal:controller?.signal}),deadline]);
  }finally{active=false;if(timer!==null)clearTimeout(timer)}
}
function readSendReceipt(data,isCurrent){
  const controller=typeof AbortController==='function'?new AbortController():null;
  return waitForAttemptResponse(options=>api('send_receipt',data,options),isCurrent,controller);
}
function sendReceiptError(result){
  if(result?.http_status===403||['forbidden','send_attempt_mismatch'].includes(result?.error))return 'forbidden';
  if(Number(result?.http_status)>=500||result?.error==='send_attempt_unavailable')return 'unavailable';
  return 'invalid';
}

function removeReplySession(){try{sessionStorage.removeItem(replySessionKey)}catch(e){}}
function persistReplySession(){
  if(!replySessionOwner)return false;
  const now=Date.now(),entries=[...drafts].reverse().filter(([id,d])=>validId(id)&&(validAttempt(d.attempt)||(!d.aiPreview&&d.text.length<=maxStoredDraftLength&&now-d.updatedAt<draftLifetime))).sort((a,b)=>Number(!!b[1].attempt)-Number(!!a[1].attempt)||b[1].updatedAt-a[1].updatedAt).slice(0,maxStoredDrafts).map(([id,d])=>({id,text:d.text.slice(0,maxStoredDraftLength),version:d.version,updatedAt:d.updatedAt,...(validAiDraftId(d.aiDraftId)?{aiDraftId:d.aiDraftId}:{}),...(validAttempt(d.attempt)?{attempt:d.attempt}:{})}));
  // An unresolved fence must survive a quota failure. A stale confirmed fence
  // is safe to reconcile again; silently reviving a sendable draft is not.
  if(!entries.some(d=>d.attempt))removeReplySession();
  if(!savedSelection&&!entries.length)return true;
  try{sessionStorage.setItem(replySessionKey,JSON.stringify({version:1,managerId:replySessionOwner,selected:savedSelection,updatedAt:now,drafts:entries}));return true}catch(e){return false}
}
function activateReplySession(managerId){
  managerId=Number(managerId||0);
  if(managerId!==replySessionOwner)closePhotoViewer(false);
  if(!validId(managerId)){drafts.clear();replySessionOwner=0;savedSelection=0;removeReplySession();return 0}
  if(replySessionOwner===managerId)return savedSelection;
  drafts.clear();replySessionOwner=managerId;savedSelection=0;
  try{
    const raw=sessionStorage.getItem(replySessionKey),now=Date.now();
    const value=raw&&raw.length<=2500000?JSON.parse(raw):null;
    if(value?.version===1&&value.managerId===managerId&&Number.isFinite(value.updatedAt)&&value.updatedAt<=now&&Array.isArray(value.drafts)&&(now-value.updatedAt<draftLifetime||value.drafts.some(d=>validAttempt(d?.attempt)))){
      savedSelection=validId(value.selected)?value.selected:0;
      for(const d of value.drafts.slice(0,maxStoredDrafts))if(validId(d?.id)&&typeof d.text==='string'&&d.text.length<=maxStoredDraftLength&&Number.isFinite(d.updatedAt)&&d.updatedAt<=now&&(validAttempt(d.attempt)||(d.text.length>0&&now-d.updatedAt<draftLifetime))){
        const version=Number.isSafeInteger(d.version)&&d.version>0?d.version:++draftSequence;draftSequence=Math.max(draftSequence,version,validAttempt(d.attempt)?d.attempt.version:0);
        drafts.set(d.id,{text:d.text,updatedAt:d.updatedAt,version,...(validAiDraftId(d.aiDraftId)?{aiDraftId:d.aiDraftId}:{}),...(validAttempt(d.attempt)?{attempt:{id:d.attempt.id,text:d.attempt.text,version:d.attempt.version,...(validAiDraftId(d.attempt.aiDraftId)?{aiDraftId:d.attempt.aiDraftId}:{}),...restoreCalculation(d.attempt)}}:{})});
      }
    }
  }catch(e){}
  persistReplySession();return savedSelection;
}
function rememberSelection(id){savedSelection=validId(Number(id))?Number(id):0;persistReplySession()}
function forgetSavedConversation(id){window.WorkspaceV2Media?.forgetDraft?.(id);drafts.delete(id);if(savedSelection===id)savedSelection=0;persistReplySession()}
function initials(name){const parts=String(name||'Турист').trim().split(/\s+/).filter(Boolean);return parts.slice(0,2).map(x=>x.charAt(0).toUpperCase()).join('')||'Т'}
function messageTime(value){return window.ManagerTime.format(value,{separator:' · '})}
function setReplyStatus(text='',kind=''){mediaFeedback=null;const el=$('replyStatus');if(!el)return;el.textContent=text;el.className='replyStatus'+(kind?' '+kind:'')}
function setMediaReplyStatus(text,kind,operationId){
 setReplyStatus(text,kind);if(typeof operationId==='string'&&/^[a-f0-9]{32}$/.test(operationId))mediaFeedback={...captureReplyContext(),operationId};
}
function settleMediaFeedback(record){
 const f=mediaFeedback,c=captureReplyContext();
 if(!f||accessLost||opening||S.authExpired||record.actor!==f.managerId||record.conversation_id!==f.conversationId||record.operation_id!==f.operationId||Object.keys(c).some(k=>c[k]!==f[k]))return false;
 const messages={confirmed:'Отправка файла подтверждена. Текущий черновик сохранён.',rejected:'Файл не отправлен. Текущий черновик сохранён.',cancelled:'Отправка файла не начиналась. Текущий черновик сохранён.'};
 if(!messages[record.state])return false;setReplyStatus(messages[record.state],record.state==='confirmed'?'success':'');return true;
}
function ensureLoadStatus(){let el=$('conversationLoadStatus');if(el)return el;el=document.createElement('div');el.id='conversationLoadStatus';el.className='conversationLoadStatus hidden';el.setAttribute('aria-live','polite');const zone=$('conversationZone'),head=zone?.querySelector('.conversationHead');if(zone&&head)head.insertAdjacentElement('afterend',el);return el}
function setLoadStatus(text='',kind=''){const el=ensureLoadStatus();if(!el)return;el.textContent=text;el.className='conversationLoadStatus'+(kind?' '+kind:'')+(text?'':' hidden')}
function setRefreshStatus(text=''){let el=$('conversationRefreshStatus');if(!el&&text){el=document.createElement('div');el.id='conversationRefreshStatus';el.setAttribute('aria-live','polite');const head=$('conversationZone')?.querySelector('.conversationHead');head?.insertAdjacentElement('afterend',el)}if(!el)return;el.textContent=text;el.className='conversationLoadStatus error'+(text?'':' hidden')}
function setBusy(value){busy=!!value;if(busy)refreshEpoch++;applyInteractionState();window.WorkspaceV2History?.render();if(!busy)void window.WorkspaceV2History?.recoverGap?.()}
function lifecycleBlocked(){return !!lifecycleIssue&&!S.authExpired&&lifecycleIssue.target===Number(S.current)&&lifecycleIssue.manager===Number(S.manager?.id)&&lifecycleIssue.auth===S.authGeneration}
function deliverySuspended(){return String(S.detail?.delivery_failure?.category||'')==='suspended'}
function applyComposerState(){const suspended=deliverySuspended(),send=$('sendReply'),reply=$('replyText'),file=$('replyFile');if(send){send.disabled=busy||(suspended&&!pendingAttempt())||!!window.WorkspaceV2Media?.isRestoring?.()||!!opening||accessLost||lifecycleBlocked();send.textContent=busy?(lifecycleFlight||pendingAttempt()?'Подождите…':'Отправляем…'):pendingAttempt()?'Проверить отправку':'Отправить';send.dataset.sendPending=pendingAttempt()?'true':'false';send.setAttribute('aria-label',send.textContent);send.title=send.textContent}if(reply){reply.disabled=busy||suspended||!!opening||accessLost;reply.classList.toggle('aiDraftPreview',!!aiDraftPreview())}if(file)file.disabled=busy||suspended||!!opening||accessLost||!!window.WorkspaceV2Media?.isRestoring?.();document.querySelectorAll('.quickReplies [data-reply]').forEach(b=>{b.disabled=busy||suspended||!!opening||accessLost});const emoji=$('emojiToggle');if(emoji)emoji.disabled=!canInsertEmoji();if(!canInsertEmoji())closeEmojiPicker();window.WorkspaceV2ReplyEditor?.sync();window.WorkspaceV2QuickReplies?.syncContext?.();window.WorkspaceV2ConversationMaterials?.syncContext?.();window.WorkspaceV2PromiseCalculation?.syncContext?.()}
function applyActionState(){document.querySelectorAll('[data-conversation-lifecycle]').forEach(b=>{b.disabled=busy||!!opening||accessLost||lifecycleBlocked()})}
function applyInteractionState(){applyComposerState();applyActionState();renderLifecycleIssue()}
// A failed request is not proof that the recipient did not receive the message.
// Keep explicit server reasons, but never turn a transport uncertainty into a retry instruction.
function sendFailureNotice(failure,fallback=''){
  if(failure?.category==='provider_rejected')return 'Мессенджер отклонил сообщение. Оно не отправлено. Черновик сохранён.';
  if(failure?.category==='connection_unavailable')return 'Сообщение не отправлено: подключение бота недоступно. Черновик сохранён.';
  if(failure?.category==='not_dispatched'&&failure.http_code===0&&['file_unavailable','context_changed'].includes(failure.reason))return String(failure.notice||fallback||'Отправка файла не началась. Проверьте диалог перед новой отправкой.');
  if(['suspended','blocked','unavailable','unsupported'].includes(failure?.category)){
    const notice=String(failure.notice||fallback||failure.error_message||'');
    if(notice)return notice;
    // Raw provider messages stay in the diagnostic state, not in the suspension banner.
    if(failure.category==='suspended')return 'Диалог MAX приостановлен. Отправка станет доступна после нового сообщения или запуска бота клиентом.';
    return String(failure.message||'Отправка отклонена.');
  }
  return 'Отправка не подтверждена. Проверьте переписку перед повторной попыткой, чтобы не отправить сообщение дважды.';
}
function renderDeliveryFailure(failure,fallback=''){const el=$('deliveryFailure');if(!el)return;const f=failure||null;if(!f){el.textContent='';el.classList.add('hidden');applyInteractionState();return}const message=sendFailureNotice(f,fallback);el.textContent=message;el.classList.remove('hidden');el.classList.toggle('suspended',String(f.category||'')==='suspended');applyInteractionState()}
function autoGrow(){if(window.WorkspaceV2ReplyEditor?.resize())return;const el=$('replyText');if(!el)return;el.style.height='auto';el.style.height=Math.min(150,Math.max(38,el.scrollHeight))+'px'}
// Advisory only: the version lives with this in-memory draft and is never persisted.
function rememberAcceptedGhost(version){
  const draft=drafts.get(Number(S.current));
  if(draft?.text&&typeof version==='string'&&/^[a-f0-9]{64}$/.test(version))draft.ghostVersion=version;
}
function rememberGhostReplacement(replaced){
  const draft=drafts.get(Number(S.current));
  if(!draft?.ghostVersion)return false;
  // Missing delivery is inconclusive. Only another confirmed version can
  // change this decision for the same accepted draft.
  if(typeof replaced==='boolean')draft.ghostReplaced=replaced;
  return draft.ghostReplaced;
}
function markGhostProfileSaved(){
  const draft=drafts.get(Number(S.current));
  if(draft?.ghostVersion)draft.ghostProfileSaved=true;
}
function saveDraft(id=S.current,aiDraftId=undefined,aiPreview=undefined){
  const reply=$('replyText'),key=Number(id||0);if(!reply||!key)return;
  const text=reply.value,previous=drafts.get(key),candidate=aiDraftId===undefined?previous?.aiDraftId:aiDraftId;
  const trackedId=validAiDraftId(candidate)?candidate:null;
  // Untouched AI text is a local preview, never a persisted human draft.
  const preview=aiPreview===undefined&&previous?.text===text?previous.aiPreview:aiPreview;
  const version=previous&&previous.text===text&&(previous.aiDraftId||null)===trackedId?previous.version:++draftSequence;
  drafts.delete(key);if(text||previous?.attempt)drafts.set(key,{text,updatedAt:Date.now(),version,...(trackedId?{aiDraftId:trackedId}:{}),...(text&&!preview&&previous?.ghostVersion?{ghostVersion:previous.ghostVersion,ghostProfileSaved:previous.ghostProfileSaved,ghostReplaced:previous.ghostReplaced}:{}),...(preview?{aiPreview:preview}:{}),...(previous?.attempt?{attempt:previous.attempt}:{})});persistReplySession();reply.classList.toggle('aiDraftPreview',!!preview);applyComposerState();
}
function restoreDraft(id=S.current){const reply=$('replyText'),key=Number(id||0);if(!reply)return;// Returning to a chat requires a new authorized ready read, not a stored preview.
  if(drafts.get(key)?.aiPreview&&!pendingAttempt(key))drafts.delete(key);
  reply.value=key?(drafts.get(key)?.text||''):'';reply.classList.remove('aiDraftPreview');autoGrow();if(pendingAttempt(key))showPendingAttempt();applyComposerState()}
function captureReplyContext(){return {conversationId:Number(S.current||0),managerId:Number(S.manager?.id||0),authGeneration:S.authGeneration,openGeneration:openSeq}}
function captureQuickReplyReplacement(start,end){
  const reply=$('replyText');
  if(!canInsertEmoji()||!reply||!Number.isSafeInteger(start)||!Number.isSafeInteger(end)||start<0||end<start||end>reply.value.length)return null;
  return Object.freeze({text:reply.value,start,end,caretStart:reply.selectionStart,caretEnd:reply.selectionEnd,direction:reply.selectionDirection,draftVersion:drafts.get(Number(S.current))?.version||0,context:captureReplyContext()});
}
function canReplaceQuickReply(range){
  const reply=$('replyText'),now=captureReplyContext();
  return !!range&&canInsertEmoji()&&!!reply&&Object.keys(now).every(key=>now[key]===range.context?.[key])&&range.text===reply.value&&range.draftVersion===(drafts.get(Number(S.current))?.version||0)&&Number.isSafeInteger(range.start)&&Number.isSafeInteger(range.end)&&range.start>=0&&range.end>=range.start&&range.end<=reply.value.length&&reply.selectionStart===range.caretStart&&reply.selectionEnd===range.caretEnd&&reply.selectionDirection===range.direction;
}
function insertQuickReply(text,context=captureReplyContext(),aiDraftId=undefined,replacement=null){
  const current=captureReplyContext(),addition=String(text||'');
  if(!canInsertEmoji()||!context||Object.keys(current).some(key=>current[key]!==context[key])||!addition||/\{\{?[^{}\r\n]+\}\}?/.test(addition))return false;
  const reply=$('replyText'),draft=reply.value;
  if(replacement){
    if(!canReplaceQuickReply(replacement))return false;
    reply.value=draft.slice(0,replacement.start)+addition+draft.slice(replacement.end);
    const caret=replacement.start+addition.length;reply.setSelectionRange(caret,caret);
  }else reply.value=draft+(draft&&!draft.endsWith('\n')?'\n':'')+addition;
  saveDraft(S.current,aiDraftId);autoGrow();reply.focus();return true;
}
// This records a local source association, not acceptance or delivery. A new
// untracked AI insertion must not inherit the preceding proposal's identity.
function insertAiDraft(text,context,aiDraftId=null){return insertQuickReply(text,context,validAiDraftId(aiDraftId)?aiDraftId:null)}
function aiDraftPreview(){const d=drafts.get(Number(S.current));return d?.aiPreview&&d.text===$('replyText')?.value&&!d.attempt?d.aiPreview:null}
function previewAiDraft(text,context,key,aiDraftId=null){
  const current=captureReplyContext(),reply=$('replyText'),addition=String(text||'');
  if(!canInsertEmoji()||!context||Object.keys(current).some(k=>current[k]!==context[k])||reply.value!==''||pendingAttempt()||!addition||!key||/\{\{?[^{}\r\n]+\}\}?/.test(addition))return false;
  const position={start:reply.selectionStart,end:reply.selectionEnd,direction:reply.selectionDirection,top:reply.scrollTop,left:reply.scrollLeft};
  reply.value=addition;saveDraft(S.current,validAiDraftId(aiDraftId)?aiDraftId:null,{key,text:addition});autoGrow();
  // Passive appearance never focuses the editor or moves an existing selection.
  reply.setSelectionRange(position.start,position.end,position.direction);reply.scrollTop=position.top;reply.scrollLeft=position.left;return true;
}
function discardAiPreview(){
  if(!aiDraftPreview())return false;
  const reply=$('replyText');reply.value='';saveDraft(S.current,null,null);autoGrow();return true;
}
function addQuickReply(text){return insertQuickReply(text)}
const replyEmojis=[
  ['😊','Улыбка'],['🙂','Лёгкая улыбка'],['😀','Радость'],['😄','Смех'],['😂','Смех до слёз'],['😉','Подмигивание'],['😍','Восхищение'],['🥰','Нежность'],
  ['😎','Круто'],['🤔','Раздумье'],['😅','Улыбка с облегчением'],['🙏','Спасибо'],['👍','Палец вверх'],['👎','Палец вниз'],['👏','Аплодисменты'],['👌','Отлично'],
  ['🤝','Рукопожатие'],['❤️','Сердце'],['💙','Синее сердце'],['💚','Зелёное сердце'],['🎉','Праздник'],['✨','Искры'],['✅','Готово'],['🌍','Земля'],
  ['✈️','Самолёт'],['🏖️','Отпуск'],['🏝️','Остров'],['☀️','Солнце'],['🌊','Море'],['🏨','Отель'],['🧳','Чемодан'],['📍','Место'],
  ['📅','Календарь'],['⏰','Время'],['💰','Деньги'],['📞','Телефон'],['💬','Сообщение'],['🔥','Огонь'],['😔','Грусть'],['🤗','Объятия']
];
function canInsertEmoji(){
  const c=S.detail?.conversation,reply=$('replyText'),form=$('composer');
  return !!reply&&!!form&&!reply.disabled&&!form.classList.contains('hidden')&&!busy&&!opening&&!accessLost&&!S.authExpired&&!deliverySuspended()&&!!S.current&&Number(c?.id)===Number(S.current)&&c?.status==='manager'&&Number(c.manager_id)===Number(S.manager?.id);
}
function closeEmojiPicker(restoreFocus=false){
  const picker=$('emojiPicker');if(!picker||picker.classList.contains('hidden'))return;
  picker.classList.add('hidden');$('emojiToggle')?.setAttribute('aria-expanded','false');
  if(restoreFocus&&canInsertEmoji())$('emojiToggle')?.focus({preventScroll:true});
}
function insertEmoji(emoji){
  if(!canInsertEmoji()){closeEmojiPicker();return}
  const reply=$('replyText'),start=reply.selectionStart,end=reply.selectionEnd;
  reply.setRangeText(emoji,start,end,'end');saveDraft();autoGrow();closeEmojiPicker();reply.focus({preventScroll:true});
}
function bindEmojiPicker(){
  const picker=$('emojiPicker'),toggle=$('emojiToggle');if(!picker||!toggle)return;
  for(const [emoji,label] of replyEmojis){
    const button=document.createElement('button');button.type='button';button.dataset.emoji=emoji;button.textContent=emoji;button.title=label;button.setAttribute('aria-label',label);button.onclick=()=>insertEmoji(emoji);picker.appendChild(button);
  }
  toggle.onclick=()=>{
    if(!canInsertEmoji())return;
    if(!picker.classList.contains('hidden')){closeEmojiPicker();return}
    picker.classList.remove('hidden');toggle.setAttribute('aria-expanded','true');picker.querySelector('button')?.focus({preventScroll:true});
  };
  document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!picker.classList.contains('hidden')){e.preventDefault();closeEmojiPicker(true)}});
  // Close after the native click: hiding a focused panel on pointer-down can
  // move the mobile send button before its click is delivered.
  document.addEventListener('click',e=>{if(!picker.contains(e.target)&&!toggle.contains(e.target))closeEmojiPicker()});
  window.addEventListener('popstate',()=>closeEmojiPicker());
  window.addEventListener('pagehide',()=>closeEmojiPicker());
}
function suspendForAuthRecovery(){window.WorkspaceV2RequestProfile?.reset();window.WorkspaceV2PromiseTasks?.reset();readView=null;window.WorkspaceV2ReplyEditor?.close(false);window.WorkspaceV2History?.reset();window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ClientEvents?.enhanceCard(null);window.WorkspaceV2ReplyQueue?.sync(null);clearHandoffContext();W.HandoffCancellation?.render($('handoffCancellation'),null);window.WorkspaceV2QuickReplies?.resetSession();window.WorkspaceV2ConversationSearch?.reset();window.WorkspaceV2ConversationMaterials?.reset();closeEmojiPicker();closePhotoViewer(false);openSeq++;opening=0;refreshEpoch++;if(lifecycleFlight){lifecycleFlight=null;setBusy(false)}clearLifecycleIssue();setRefreshStatus();$('composer')?.classList.add('hidden')}
function resetForIdentityChange(){
  window.WorkspaceV2PromiseTasks?.reset(true);
  suspendForAuthRecovery();accessLost=false;drafts.clear();savedSelection=0;replySessionOwner=0;removeReplySession();S.current=0;S.detail=null;
  const reply=$('replyText');if(reply)reply.value='';autoGrow();setReplyStatus();setLoadStatus();
  window.WorkspaceV2Media?.resetDrafts?.();window.WorkspaceV2Media?.clear();renderMessages([]);
  ['conversationTitle','conversationAvatar','conversationState','conversationMeta','conversationActions','deliveryFailure','composerLocked'].forEach(id=>{$(id)?.replaceChildren()});
  $('deliveryFailure')?.classList.add('hidden');$('composerLocked')?.classList.add('hidden');
}
function closePhotoViewer(restoreFocus=true){
  const view=photoViewer;if(!view)return;photoViewer=null;
  clearTimeout(view.timer);
  if(view.image){view.image.onload=null;view.image.onerror=null;view.image.removeAttribute('src')}
  window.removeEventListener('popstate',view.leave);window.removeEventListener('pagehide',view.leave);
  view.dialog.remove();
  if(restoreFocus&&view.opener?.isConnected&&!S.authExpired&&!accessLost)view.opener.focus({preventScroll:true});
}
function safePhotoUrl(url){
  if(!url||/[\u0000-\u0020\u007f]/.test(url))return false;
  try{const parsed=new URL(url,window.location.href);return !parsed.username&&!parsed.password&&(parsed.protocol==='https:'||(parsed.protocol==='http:'&&parsed.origin===window.location.origin))}catch(e){return false}
}
function openPhotoViewer(url,name,opener){
  if(S.authExpired||accessLost){setLoadStatus('Войдите в кабинет и откройте доступный диалог заново.','error');return true}
  if(!safePhotoUrl(url))return false;
  const dialog=document.createElement('dialog');
  // A real same-tab link remains usable when native dialogs are unavailable.
  if(typeof dialog.showModal!=='function')return false;
  closePhotoViewer(false);
  const view={dialog,opener,url,conversation:S.current,manager:S.manager?.id,auth:S.authGeneration,image:null,timer:0,leave:()=>closePhotoViewer(false)};
  photoViewer=view;dialog.className='photoViewer';dialog.setAttribute('aria-label','Просмотр фото');
  const bar=document.createElement('div');bar.className='photoViewerBar';
  const title=document.createElement('strong');title.textContent='Просмотр фото';bar.appendChild(title);
  const zoom=document.createElement('button');zoom.type='button';zoom.textContent='Увеличить';zoom.disabled=true;zoom.setAttribute('aria-pressed','false');bar.appendChild(zoom);
  const close=document.createElement('button');close.type='button';close.textContent='Закрыть';close.setAttribute('aria-label','Закрыть фото');close.onclick=()=>closePhotoViewer();bar.appendChild(close);
  const status=document.createElement('div');status.className='photoViewerStatus';status.setAttribute('role','status');
  const retry=document.createElement('button');retry.type='button';retry.textContent='Повторить';retry.hidden=true;
  const stage=document.createElement('div');stage.className='photoViewerStage';stage.tabIndex=0;stage.setAttribute('aria-label','Фотография');
  dialog.append(bar,status,retry,stage);document.body.appendChild(dialog);
  const current=()=>photoViewer===view&&!S.authExpired&&!accessLost&&S.current===view.conversation&&S.manager?.id===view.manager&&S.authGeneration===view.auth;
  function load(){
    if(!current()){closePhotoViewer(false);return}
    clearTimeout(view.timer);
    if(view.image){view.image.onload=null;view.image.onerror=null;view.image.removeAttribute('src')}
    const image=document.createElement('img');view.image=image;image.alt=name||'Фото';image.hidden=true;
    stage.replaceChildren(image);stage.classList.remove('zoomed');status.textContent='Загружаем фото…';retry.hidden=true;zoom.disabled=true;zoom.textContent='Увеличить';zoom.setAttribute('aria-pressed','false');
    const active=()=>current()&&view.image===image;
    const failed=()=>{if(!active())return;clearTimeout(view.timer);image.hidden=true;zoom.disabled=true;status.textContent='Не удалось загрузить фото. Проверьте соединение и доступ к диалогу, затем повторите попытку.';retry.hidden=false};
    image.onload=()=>{if(!active())return;clearTimeout(view.timer);image.hidden=false;status.textContent='';retry.hidden=true;zoom.disabled=false};
    image.onerror=failed;view.timer=setTimeout(failed,20000);image.src=url;
  }
  retry.onclick=load;
  zoom.onclick=()=>{if(!current()||!view.image?.naturalWidth)return;const expanded=stage.classList.toggle('zoomed');view.image.style.width=expanded?view.image.naturalWidth+'px':'';zoom.textContent=expanded?'Уместить':'Увеличить';zoom.setAttribute('aria-pressed',String(expanded))};
  dialog.addEventListener('cancel',event=>{event.preventDefault();closePhotoViewer()});
  dialog.addEventListener('close',()=>{if(photoViewer===view)closePhotoViewer()});
  dialog.addEventListener('keydown',event=>event.stopPropagation());
  window.addEventListener('popstate',view.leave);window.addEventListener('pagehide',view.leave);
  try{dialog.showModal();close.focus({preventScroll:true});load();return true}catch(e){closePhotoViewer(false);return false}
}
function photoLink(url,name,label){
  const link=document.createElement('a');link.href=url;link.className='photoOpen';link.setAttribute('aria-label',label);
  link.onclick=event=>{if(event.defaultPrevented||event.button!==0||event.metaKey||event.ctrlKey||event.shiftKey||event.altKey)return;if(openPhotoViewer(url,name,link))event.preventDefault()};
  return link;
}
function looksLikeImage(a,url){const probe=String(a?.name||url||'').split('?')[0].toLowerCase();return a?.type==='image'||/\.(png|jpe?g|gif|webp|bmp|avif)$/.test(probe)}
function mediaFallback(node,a,url,label='Вложение'){node.onerror=()=>{const link=document.createElement('a');link.textContent='Не удалось загрузить: '+(a?.name||label)+'. Открыть файл';if(url){link.href=url;link.target='_blank';link.rel='noopener'}node.replaceWith(link)}}
function renderAttachments(root,items,pendingControls){
  if(!Array.isArray(items)||!items.length)return;
  const wrap=document.createElement('div');wrap.className='attachments';
  items.forEach(a=>{
    if(!a)return;
    const url=String(a.url||'');let n;
    if((a.type==='image'||looksLikeImage(a,url))&&url){
      if(!safePhotoUrl(url)){n=document.createElement('span');n.textContent='Фото недоступно';wrap.appendChild(n);return}
      const preview=photoLink(url,a.name,'Увеличить фото');preview.classList.add('photoPreview');
      n=document.createElement('img');n.loading='lazy';n.alt=a.name||'Изображение';
      n.onerror=()=>{const text=document.createElement('span');text.textContent='Не удалось загрузить: '+(a.name||'Изображение')+'. Открыть файл';preview.setAttribute('aria-label',text.textContent);n.replaceWith(text)};
      n.src=url;preview.appendChild(n);wrap.appendChild(preview);
      const open=photoLink(url,a.name,'Открыть фото');open.textContent='Открыть фото';wrap.appendChild(open);return;
    }
    if(a.type==='video'&&url){n=document.createElement('video');n.preload='none';n.src=url;pendingControls.push(n);mediaFallback(n,a,url,'Видео')}
    else if(a.type==='audio'&&url){n=document.createElement('audio');n.preload='none';n.src=url;pendingControls.push(n);mediaFallback(n,a,url,'Аудио')}
    else{n=document.createElement('a');n.textContent='📎 '+(a.name||'Вложение');if(url){n.href=url;n.target='_blank';n.rel='noopener'}}
    wrap.appendChild(n);
  });root.appendChild(wrap);
}
function clearHandoffContext(){
  const root=$('handoffContext');
  if(photoViewer&&root?.contains(photoViewer.opener))closePhotoViewer(false);
  if(root){retireMessageMedia(root);root.replaceChildren();root.hidden=true}
  handoffView=null;
}
function renderHandoffContext(){
  const root=$('handoffContext'),detail=S.detail,context=detail?.handoff_context;
  if(!root)return;
  if(opening||accessLost||S.authExpired||!S.manager?.id||!S.current||Number(detail?.conversation?.id)!==Number(S.current)||detail.has_manager_reply||!context||typeof context.summary!=='string'||!context.summary.trim()){clearHandoffContext();return}
  const key=JSON.stringify([Number(S.current),Number(S.manager.id),S.authGeneration]);
  if(!handoffView||handoffView.key!==key){
    clearHandoffContext();
    const details=document.createElement('details'),title=document.createElement('summary');
    title.textContent=document.body.classList.contains('manager2')?'При обращении к менеджеру':'Запрос туриста';details.appendChild(title);
    const content=document.createElement('div');content.className='handoffContextContent';
    const summary=document.createElement('div');summary.className='handoffContextSummary';content.appendChild(summary);
    const guidance=document.createElement('div');guidance.className='handoffContextGuidance';content.appendChild(guidance);
    const attachments=document.createElement('div');content.appendChild(attachments);
    details.appendChild(content);root.appendChild(details);
    handoffView={key,summary,guidance,attachments,media:null};
  }
  // Keep the disclosure, focus and unchanged media alive during normal polling.
  const view=handoffView,guidance=typeof context.guidance==='string'?context.guidance:'';
  if(view.summary.textContent!==context.summary)view.summary.textContent=context.summary;
  if(view.guidance.textContent!==guidance)view.guidance.textContent=guidance;
  view.guidance.hidden=!guidance;
  const items=Array.isArray(context.attachments)?context.attachments:[],media=JSON.stringify(items);
  if(view.media!==media){
    if(photoViewer&&view.attachments.contains(photoViewer.opener))closePhotoViewer(false);
    retireMessageMedia(view.attachments);view.attachments.replaceChildren();const pending=[];
    renderAttachments(view.attachments,items,pending);for(const player of pending)player.controls=true;view.media=media;
  }
  root.hidden=false;
}
function renderLinkedMessage(root,m){
  const link=m?.linked_message;if(!link||!['reply','forward'].includes(link.type))return;
  const navigable=Number.isSafeInteger(Number(m.id))&&Number(m.id)>0&&!!link.mid;
  const quote=document.createElement(navigable?'button':'div');quote.className='linkedMessage';quote.dataset.linkType=link.type;
  if(navigable){quote.type='button';quote.dataset.quoteSourceId=String(m.id);quote.setAttribute('aria-label','Открыть исходное сообщение');quote.title='Открыть исходное сообщение';quote.onclick=()=>window.WorkspaceV2MessageNavigation?.openQuote(Number(m.id),quote)}
  const label=document.createElement('div');label.className='linkedMessageLabel';label.textContent=link.type==='reply'?'Ответ на сообщение':'Пересланное сообщение';quote.appendChild(label);
  if(link.sender_name){const sender=document.createElement('div');sender.className='linkedMessageSender';sender.textContent=link.sender_name;quote.appendChild(sender)}
  if(link.text){const text=document.createElement('div');text.className='linkedMessageText';text.textContent=link.text;quote.appendChild(text)}
  if(link.mid){quote.dataset.linkedMid=link.mid}
  root.appendChild(quote);
}
function renderMessageBody(body,m){
  body.textContent=m.text||'';
  if(m.sender_type!=='ai')return;
  // Only exact, attribute-free bot bold spans are presentation markup.
  // All content remains text nodes; never parse stored messages as HTML.
  const text=String(m.text||''),matches=[...text.matchAll(/<b>([^<>]*)<\/b>/g)];
  if(!matches.length)return;
  body.replaceChildren();let offset=0;
  for(const match of matches){
    body.appendChild(document.createTextNode(text.slice(offset,match.index)));
    const strong=document.createElement('strong');strong.textContent=match[1];body.appendChild(strong);
    offset=match.index+match[0].length;
  }
  body.appendChild(document.createTextNode(text.slice(offset)));
}
function serviceAction(m){
  const a=m?.service_action;
  return m?.direction==='inbound'&&m?.sender_type==='customer'&&a?.type==='callback'&&typeof a.label==='string'&&typeof a.raw_payload==='string'?a:null;
}
function renderServiceActionDetails(root,action){
  if(!action.raw_payload.trim())return;
  const details=document.createElement('details');details.className='serviceActionDetails';
  const summary=document.createElement('summary');summary.textContent='Служебные подробности';
  const payload=document.createElement('code');payload.textContent=action.raw_payload;
  details.appendChild(summary);details.appendChild(payload);root.appendChild(details);
}
const messageRows=new WeakMap();
function messageFingerprint(m){return JSON.stringify([m.direction,m.sender_type,m.text,m.created_at,m.attachments||[],m.linked_message||null,m.service_action||null])}
function messageContentFingerprint(m){return JSON.stringify([m.direction,m.sender_type,m.text,m.attachments||[],m.linked_message||null,m.service_action||null])}
function createMessageRow(m,pendingControls){const n=document.createElement('div');const event=serviceAction(m),who=event?'service':m.sender_type==='customer'?'customer':m.sender_type==='manager'?'manager':'ai',whoLabel=event?'Действие клиента':who==='customer'?'Турист':who==='manager'?'Менеджер':'Бот';n.className=event?'msg serviceAction':'msg '+who;n.dataset.sender=who;if(Number.isSafeInteger(Number(m.id))&&Number(m.id)>0)n.dataset.scrollMessageKey=String(m.id);const sender=document.createElement('span');sender.className='messageSender';sender.textContent=whoLabel;n.appendChild(sender);renderLinkedMessage(n,m);const body=document.createElement('div');body.className='msgBody';if(event)body.textContent=event.label;else renderMessageBody(body,m);n.appendChild(body);if(event)renderServiceActionDetails(n,event);renderAttachments(n,m.attachments||[],pendingControls);const meta=document.createElement('div');meta.className='msgMeta';meta.textContent=messageTime(m.created_at||'');meta.title=window.ManagerTime.format(m.created_at,{year:true})+' МСК';n.appendChild(meta);return n}
function manager2MessageAuthor(message){
  if(serviceAction(message))return {key:null,label:'Действие клиента'};
  if(message.sender_type==='customer')return {key:null,label:'Турист',hidden:true};
  if(message.sender_type==='manager'){
    const id=message.author?.manager_id,name=typeof message.author?.name==='string'?message.author.name.trim():'';
    // Only the saved sender identifies an author. The current conversation
    // owner can be a different person, including for older manager messages.
    return {key:validId(id)?'manager:'+id:null,label:validId(id)&&id===Number(S.manager?.id)?'Вы':validId(id)&&name?name:'Менеджер'};
  }
  return message.sender_type==='ai'?{key:'ai',label:'Бот'}:{key:null,label:'Сообщение'};
}
function renderMessageAuthors(container,messages,history=null){
  if(!document.body?.classList.contains('manager2'))return;
  let previous=null,previousId=0;
  const nodes=[...container.children],gapBefore=history?.has_gap?Number(history.before_id):0;
  messages.forEach((message,index)=>{
    const row=nodes[index],sender=row&&[...row.children].find(node=>node.className==='messageSender');
    const author=manager2MessageAuthor(message),id=Number(message.id),acrossGap=gapBefore>0&&previousId<gapBefore&&id>=gapBefore;
    if(sender){
      if(sender.textContent!==author.label)sender.textContent=author.label;
      sender.hidden=!!author.hidden||!!(author.key&&author.key===previous&&!acrossGap);
    }
    previous=author.key;previousId=id;
  });
}
function emptyMessageRow(){const empty=document.createElement('div');empty.className='conversationEmpty';empty.innerHTML='<div class="conversationEmptyIcon">💬</div><strong>Сообщений пока нет</strong><span>История диалога появится здесь.</span>';return empty}
function retireMessageMedia(row){
  for(const media of [...row.querySelectorAll('audio'),...row.querySelectorAll('video')]){
    media.onerror=null;media.pause?.();media.removeAttribute('src');media.load?.();
  }
}
function captureMessageSelection(box){
  const selection=window.getSelection?.();if(!selection||selection.isCollapsed||!selection.anchorNode||!selection.focusNode||typeof document.createRange!=='function')return null;
  function point(node,offset){const element=node.nodeType===1?node:node.parentElement,row=element?.closest?.('.msgBody')||element?.closest?.('.msg');if(!row||!box.contains(row))return null;const range=document.createRange();range.selectNodeContents(row);try{range.setEnd(node,offset);return{row,text:row.textContent,offset:range.toString().length,node,nodeOffset:offset,nodeText:node.textContent,forward:offset===0}}catch(e){return null}}
  const anchor=point(selection.anchorNode,selection.anchorOffset),focus=point(selection.focusNode,selection.focusOffset);return anchor&&focus?{anchor,focus}:null;
}
function restoreMessageSelection(saved){
  if(!saved||typeof document.createTreeWalker!=='function')return;
  function point(value){if(!value.row.isConnected||value.row.textContent!==value.text)return null;if(value.node.isConnected&&value.row.contains(value.node)&&value.node.textContent===value.nodeText)return{node:value.node,offset:value.nodeOffset};const walker=document.createTreeWalker(value.row,4);let node,remaining=value.offset;while((node=walker.nextNode())){if(remaining<node.textContent.length||remaining===node.textContent.length&&!value.forward)return{node,offset:remaining};remaining-=node.textContent.length}return null}
  const anchor=point(saved.anchor),focus=point(saved.focus);if(anchor&&focus)window.getSelection?.()?.setBaseAndExtent(anchor.node,anchor.offset,focus.node,focus.offset);
}
function renderMessages(messages,{stickToBottom=false,preserveScroll=false,prepend=false,resetRows=false,selectionSnapshot=null}={}){
  const pendingControls=[],rows=messages||[];if(photoViewer&&!rows.some(m=>(m.attachments||[]).some(a=>a?.url===photoViewer.url)))closePhotoViewer(false);
  const box=$('messages'),selection=resetRows?null:selectionSnapshot||captureMessageSelection(box),position=window.WorkspaceV2Jump?.capture(),distanceFromBottom=Math.max(0,box.scrollHeight-box.scrollTop-box.clientHeight),previousTop=box.scrollTop,previousHeight=box.scrollHeight;
  if(typeof box.insertBefore==='function'&&typeof box.removeChild==='function'){
    const existing=new Map();if(!resetRows)[...box.children].forEach(node=>{const record=messageRows.get(node);if(record)existing.set(record.key,node)});
    const syntheticCounts=new Map();const desired=rows.map(m=>{const kind=[m.sender_type||'',m.direction||'',m.service_action?.type||''].join(':'),ordinal=syntheticCounts.get(kind)||0;if(!validId(Number(m.id)))syntheticCounts.set(kind,ordinal+1);const key=validId(Number(m.id))?'id:'+Number(m.id):'synthetic:'+kind+':'+ordinal,fingerprint=messageFingerprint(m),contentFingerprint=messageContentFingerprint(m),current=existing.get(key),record=current&&messageRows.get(current);if(current&&record?.contentFingerprint===contentFingerprint){if(record.fingerprint!==fingerprint){const meta=[...current.children].find(node=>node.className==='msgMeta');if(meta){meta.textContent=messageTime(m.created_at||'');meta.title=window.ManagerTime.format(m.created_at,{year:true})+' МСК'}messageRows.set(current,{key,fingerprint,contentFingerprint})}existing.delete(key);return current}const node=createMessageRow(m,pendingControls);messageRows.set(node,{key,fingerprint,contentFingerprint});return node});
    if(!desired.length){const prior=[...box.children].find(node=>node.className==='conversationEmpty');desired.push(prior||emptyMessageRow())}
    const retained=new Set(desired);[...box.children].forEach(node=>{if(!retained.has(node)){retireMessageMedia(node);box.removeChild(node)}});
    let cursor=box.firstChild;for(const node of desired){if(node===cursor)cursor=cursor.nextSibling;else box.insertBefore(node,cursor)}
  }else{
    const frag=document.createDocumentFragment();rows.forEach(m=>frag.appendChild(createMessageRow(m,pendingControls)));if(!frag.childNodes.length)frag.appendChild(emptyMessageRow());[...box.children].forEach(retireMessageMedia);box.replaceChildren(frag);
  }
  // Author presentation is independent of message content: renaming an author
  // or joining a history page must not recreate a retained bubble/player.
  renderMessageAuthors(box,rows,window.WorkspaceV2History?.getState?.());
  // WebKit initializes native control UI on connection. Enable new players only
  // after the complete row batch is connected; retained players stay untouched.
  for(const media of pendingControls)media.controls=true;
  window.WorkspaceV2PromiseTasks?.decorate();
  if(stickToBottom)box.scrollTop=box.scrollHeight;else if(preserveScroll)box.scrollTop=prepend?previousTop+box.scrollHeight-previousHeight:Math.max(0,box.scrollHeight-box.clientHeight-distanceFromBottom);
  window.WorkspaceV2Jump?.restore(position,{stickToBottom,preserveScroll});window.WorkspaceV2ConversationSearch?.rendered();restoreMessageSelection(selection);window.WorkspaceV2History?.render();
}
// A bounded original-message peek shares the safe transcript renderer while
// retaining the canonical history/media DOM and cursor in the main transcript.
function renderMessageContext(container,messages){
  for(const row of [...container.children])retireMessageMedia(row);
  const pending=[];container.replaceChildren();
  for(const message of messages){const row=createMessageRow(message,pending);for(const quote of row.querySelectorAll('[data-quote-source-id]')){quote.disabled=true;quote.removeAttribute('title');quote.removeAttribute('aria-label')}container.appendChild(row)}
  renderMessageAuthors(container,messages);
  for(const media of pending)media.controls=true;
}
function historyContext(){return {...captureReplyContext(),refreshEpoch}}
function isCurrentHistory(context){const current=historyContext();return !busy&&!opening&&!accessLost&&!S.authExpired&&Object.keys(current).every(key=>current[key]===context?.[key])&&Number(S.detail?.conversation?.id)===Number(S.current)}
function loseHistoryAccess(){clearHandoffContext();W.HandoffCancellation?.render($('handoffCancellation'),null);closePhotoViewer(false);accessLost=true;window.WorkspaceV2RequestProfile?.reset();window.WorkspaceV2PromiseTasks?.reset();window.WorkspaceV2History?.reset();window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ClientEvents?.enhanceCard(null);window.WorkspaceV2ReplyQueue?.sync(null);window.WorkspaceV2CustomerAvatar?.invalidateConversation(Number(S.current));forgetSavedConversation(Number(S.current));clearCurrentReply(Number(S.current));window.WorkspaceV2ConversationSearch?.reset();window.WorkspaceV2ConversationMaterials?.reset();window.WorkspaceV2History?.reset();window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ClientEvents?.enhanceCard(null);window.WorkspaceV2ReplyQueue?.sync(null);if(S.detail?.conversation)renderActions(S.detail.conversation);setRefreshStatus('Доступ к диалогу изменился. Выберите доступный диалог в списке.')}
function loadOlder(){return window.WorkspaceV2History?.loadOlder()||Promise.resolve(false)}
function renderHeader(c){renderHandoffContext();const name=c.display_name||'Турист';$('conversationTitle').textContent=name;if(window.WorkspaceV2CustomerAvatar)window.WorkspaceV2CustomerAvatar.setInitials($('conversationAvatar'),initials(name));else $('conversationAvatar').textContent=initials(name);const state=$('conversationState');state.textContent=statusText(c.status);state.className='conversationState '+String(c.status||'');const origin=[c.source_name,(c.channel||'').toUpperCase()].filter(Boolean).join(' · ');$('conversationMeta').textContent=[origin,c.manager_name?`Менеджер: ${c.manager_name}`:''].filter(Boolean).join(' · ');window.WorkspaceV2CustomerName?.enhanceHeader(c);window.WorkspaceV2CustomerAvatar?.enhanceHeader(c);W.HandoffCancellation?.render($('handoffCancellation'),!accessLost&&!S.authExpired&&c.status==='ai'&&Number(c.id)===Number(S.detail?.conversation?.id)?S.detail?.handoff_cancellation:null);window.WorkspaceV2AiDraft?.sync();window.WorkspaceV2Assistant?.sync(c);window.WorkspaceV2TourSelection?.sync(c);window.WorkspaceV2MessageNavigation?.sync(c);window.WorkspaceV2ConversationMaterials?.syncContext();window.WorkspaceV2ClientEvents?.enhanceCard(c);window.WorkspaceV2ReplyQueue?.sync(c)}
function clearCurrentReply(target){drafts.delete(target);persistReplySession();$('replyText').value='';autoGrow();window.WorkspaceV2Media?.clear()}
function canRefreshVisible(){const mobile=window.WorkspaceV2Mobile;return !!S.current&&Number(S.detail?.conversation?.id)===Number(S.current)&&!!S.manager?.id&&!S.authExpired&&!busy&&!opening&&!lifecycleBlocked()&&document.visibilityState!=='hidden'&&(!mobile?.isMobile()||mobile.getScreen?.()==='conversation')}
// Match a push only to a conversation the manager is already viewing.
function capturePushTarget(){
  if(!canRefreshVisible()||accessLost||S.logoutPending)return null;
  const conversation=S.detail.conversation,box=$('messages');
  if(conversation.status!=='manager'||Number(conversation.manager_id)!==Number(S.manager.id)||!box||(box.getClientRects&&!box.getClientRects().length))return null;
  return historyContext();
}
let pushScope=null;
const PUSH_EVENT_LIMIT=128;
function containsMessage(id){return S.detail?.messages?.some(message=>Number(message.id)===id);}
function refreshFromPush(captured,messageId){
  const current=capturePushTarget();
  if(!current||!validId(messageId)||!Object.keys(current).every(key=>current[key]===captured?.[key])||containsMessage(messageId))return false;
  const key=JSON.stringify(current);
  if(pushScope?.key!==key)pushScope={key,seen:new Set()};
  if(pushScope.seen.has(messageId))return false;
  pushScope.seen.add(messageId);
  if(pushScope.seen.size>PUSH_EVENT_LIMIT)pushScope.seen.delete(pushScope.seen.values().next().value);
  if(refreshPending?.key===key){
    // The active read may already have taken its snapshot. Group arrivals
    // behind it and read again only when the returned history missed one.
    const arrivals=refreshPending.arrivals??=new Set();
    if(arrivals.size<PUSH_EVENT_LIMIT)arrivals.add(messageId);else refreshPending.overflow=true;
  }else void refreshVisible();
  return true;
}
function waitForVisibleRefresh(){
  const flight=refreshPending;
  if(!flight||flight.key!==JSON.stringify(historyContext()))return;
  return flight.done??=new Promise(resolve=>{flight.finish=resolve});
}
async function refreshVisible(){
  if(!canRefreshVisible())return false;
  // A different confirmed context may proceed before an obsolete read settles.
  const key=JSON.stringify(historyContext());
  if(refreshPending?.key===key)return false;
  const target=Number(S.current),generation=openSeq,epoch=refreshEpoch,owner=Number(S.manager.id),authGeneration=S.authGeneration;
  const stillCurrent=()=>canRefreshVisible()&&Number(S.current)===target&&openSeq===generation&&refreshEpoch===epoch&&Number(S.manager?.id)===owner&&S.authGeneration===authGeneration;
  const flight={key};refreshPending=flight;
  let accepted=false;
  try{
    const requestedTrip=window.WorkspaceV2ReplyEditor?.tripRevision;
    const requestedAt=Date.now();
    const pendingAtStart=S.detail?.ghost_pending===true&&!S.detail.draft_suggestion;
    const emptyAtStart=S.detail?.ghost_pending===false&&!S.detail.draft_suggestion&&!S.detail.ghost_binding;
    const d=await api('detail',{conversation_id:target},{isCurrent:stillCurrent});
    if(!stillCurrent())return false;
    if(!d?.ok){
      if([403,404].includes(d?.http_status)){clearHandoffContext();W.HandoffCancellation?.render($('handoffCancellation'),null);closePhotoViewer(false);accessLost=true;window.WorkspaceV2RequestProfile?.reset();window.WorkspaceV2PromiseTasks?.reset();window.WorkspaceV2History?.reset();window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ClientEvents?.enhanceCard(null);window.WorkspaceV2ReplyQueue?.sync(null);window.WorkspaceV2CustomerAvatar?.invalidateConversation(target);forgetSavedConversation(target);clearCurrentReply(target);window.WorkspaceV2ConversationSearch?.reset();window.WorkspaceV2ConversationMaterials?.reset();renderActions(S.detail.conversation);setRefreshStatus('Доступ к диалогу изменился. Выберите доступный диалог в списке.')}
      else setRefreshStatus('Не удалось обновить переписку. Показаны последние загруженные сообщения.');
      return false;
    }
    if(Number(d.conversation?.id)!==target){setRefreshStatus('Не удалось обновить переписку. Показаны последние загруженные сообщения.');return false}
    window.WorkspaceV2ReplyEditor?.receiveGhostDetail?.(d,'refresh',requestedTrip,pendingAtStart,requestedAt,emptyAtStart);
    const previous=S.detail,c=d.conversation;d.messages=window.WorkspaceV2History?.applyLatest(d)||d.messages||[];const changed=JSON.stringify(previous.messages||[])!==JSON.stringify(d.messages||[]),failureChanged=JSON.stringify(previous.delivery_failure||null)!==JSON.stringify(d.delivery_failure||null);
    const choicesChanged=JSON.stringify(previous.tour_choices||null)!==JSON.stringify(d.tour_choices||null);
    const actionsChanged=accessLost||failureChanged||previous.supervisor_read!==d.supervisor_read||previous.owner_read!==d.owner_read||JSON.stringify([previous.conversation.manager_id,previous.conversation.status,previous.conversation.manager_name])!==JSON.stringify([c.manager_id,c.status,c.manager_name]);
    const selectedText=captureMessageSelection($('messages'));accessLost=false;S.detail={...d,lead:previous.lead};setRefreshStatus();renderHeader(c);window.WorkspaceV2ConversationSearch?.setState('ready');
    if(changed){const box=$('messages'),top=box.scrollTop,atBottom=window.WorkspaceV2Jump?.isFollowingLatest()??(box.scrollHeight-box.clientHeight-top<=48);renderMessages(d.messages||[],{stickToBottom:atBottom,preserveScroll:!atBottom,selectionSnapshot:selectedText});if(!atBottom&&!window.WorkspaceV2Jump)box.scrollTop=top}
    if(!changed)restoreMessageSelection(selectedText);
    window.WorkspaceV2MessageEdit?.refresh();
    if(failureChanged)renderDeliveryFailure(d.delivery_failure||null);
    if(actionsChanged)renderActions(c);
    if(choicesChanged)window.WorkspaceV2TourChoices?.enhanceCard(c);
    if(Number(c.manager_id)!==Number(S.manager.id)||c.status!=='manager')clearCurrentReply(target);
    window.WorkspaceV2ReplyEditor?.syncGhost?.();
    acceptReadPage(d);window.WorkspaceV2RequestProfile?.refresh();void window.WorkspaceV2History?.recoverGap?.();accepted=true;return true;
  }catch(e){if(stillCurrent())setRefreshStatus('Не удалось обновить переписку. Показаны последние загруженные сообщения.');return false}
  finally{
    flight.finish?.();
    if(refreshPending===flight){
      refreshPending=null;
      if(accepted&&flight.arrivals&&stillCurrent()&&capturePushTarget()&&(flight.overflow||[...flight.arrivals].some(id=>!containsMessage(id))))void refreshVisible();
    }
  }
}
function renderLeadLoading(c){
  const root=$('leadCard');if(!root)return;
  const panel=document.createElement('section');panel.className='leadPanel';panel.setAttribute('role','status');
  const title=document.createElement('strong');title.textContent=c.display_name||'Турист';
  const hint=document.createElement('div');hint.className='leadPanelHint';hint.textContent='Загружаем карточку клиента… Переписка уже доступна.';
  panel.appendChild(title);panel.appendChild(hint);root.replaceChildren(panel);
}
function restoreRetainedOpen(previous){
  const retained=previous&&!accessLost&&Number(S.current)===previous&&Number(S.detail?.conversation?.id)===previous;
  if(retained){renderHandoffContext();window.WorkspaceV2ReplyQueue?.sync(S.detail.conversation)}
  if(retained&&!S.detail.lead)window.WorkspaceV2LeadCard?.renderUnavailable(S.detail.conversation);
  applyInteractionState();window.WorkspaceV2History?.render();window.WorkspaceV2ConversationSearch?.setState(retained?'ready':'error');
}
function cancelPendingOpen(){
  if(!opening)return false;
  // A newer screen intent revokes the read before its shared HTTP/auth callback.
  // Release only opening; an actual send/action/UNKNOWN keeps its own lock.
  openSeq++;opening=0;refreshEpoch++;window.WorkspaceV2History?.invalidateReads();
  setLoadStatus();restoreRetainedOpen(Number(S.current||0));return true;
}
async function open(id,options={}){
  const previous=Number(S.current||0),target=Number(id||0),switching=target!==previous,retainLoaded=options.preserveHistory===true&&target===previous&&!options.restoreSession;
  if(!target||S.authExpired)return false;
  if(switching&&window.WorkspaceV2Tasks?.blockNavigationForDirtyDraft?.())return false;
  window.WorkspaceV2PromiseTasks?.reset();
  // An admitted newer choice supersedes a startup URL even if its detail fails.
  W.discardNotificationIntent?.();
  if(switching){window.WorkspaceV2RequestProfile?.conversationChanging(target);closeEmojiPicker();closePhotoViewer(false);window.WorkspaceV2CustomerAvatar?.conversationChanging(target)}
  const seq=++openSeq,manager=Number(S.manager?.id||0),authGeneration=S.authGeneration;
  const validContext=()=>seq===openSeq&&!S.authExpired&&Number(S.manager?.id||0)===manager&&S.authGeneration===authGeneration;
  const taskDraftBlocks=()=>options.protectTaskDraft===true&&!!window.WorkspaceV2Tasks?.blockNavigationForDirtyDraft?.();
  opening=seq;window.WorkspaceV2ReplyQueue?.sync(null);refreshEpoch++;window.WorkspaceV2History?.invalidateReads();clearHandoffContext();W.HandoffCancellation?.render($('handoffCancellation'),null);setRefreshStatus();applyInteractionState();
  if(switching&&previous)saveDraft(previous);
  setLoadStatus(switching?'Открываем диалог…':'Обновляем диалог…','loading');
  window.WorkspaceV2ConversationSearch?.setState('loading');window.WorkspaceV2ConversationMaterials?.reset();
  // Start both canonical reads once. The secondary card has its own completion and
  // never holds the authorized transcript or composer behind a slow card request.
  // Card editors need catalog options; the transcript and composer do not.
  const leadRequest=Promise.all([Promise.resolve().then(()=>pipe('detail',{conversation_id:target},{isCurrent:validContext})),W.whenCatalogReady?.()]).then(([lead])=>lead).catch(()=>null);
  const requestedTrip=window.WorkspaceV2ReplyEditor?.tripRevision;
  const openUnread=switching&&options.stickToBottom!==true,requestedAt=Date.now();
  let d;try{d=await api('detail',{conversation_id:target,...(openUnread?{open_unread:true}:{})},{signal:options.signal,isCurrent:validContext})}catch(e){d=null}
  if(opening===seq)opening=0;
  if(!validContext()||(options.restoreSession&&savedSelection!==target))return false;
  if(!d?.ok||Number(d.conversation?.id)!==target){
    if(options.restoreSession&&([403,404].includes(d?.http_status)||d?.ok))forgetSavedConversation(target);
    if(!switching&&[403,404].includes(d?.http_status)&&S.detail?.conversation){clearHandoffContext();W.HandoffCancellation?.render($('handoffCancellation'),null);accessLost=true;window.WorkspaceV2RequestProfile?.reset();window.WorkspaceV2PromiseTasks?.reset();window.WorkspaceV2History?.reset();window.WorkspaceV2MessageNavigation?.reset();window.WorkspaceV2ClientEvents?.enhanceCard(null);window.WorkspaceV2ReplyQueue?.sync(null);window.WorkspaceV2CustomerAvatar?.invalidateConversation(target);forgetSavedConversation(target);clearCurrentReply(target);renderActions(S.detail.conversation);window.WorkspaceV2ConversationSearch?.reset()}
    restoreRetainedOpen(previous);
    setLoadStatus(switching?'Не удалось открыть диалог. Текущий диалог не изменён.':'Не удалось обновить диалог. На экране остаются предыдущие данные.','error');return false;
  }
  // Explicit planning must not erase a task edit started while these reads waited.
  if(taskDraftBlocks()){restoreRetainedOpen(previous);setLoadStatus();return false}
  window.WorkspaceV2ReplyEditor?.receiveGhostDetail?.(d,switching?'open':'refresh',requestedTrip,false,requestedAt);
  if(switching){window.WorkspaceV2ConversationSearch?.reset();window.WorkspaceV2ConversationMaterials?.reset();window.WorkspaceV2Media?.preserveDraft?.(previous)}
  clearLifecycleIssue();accessLost=false;S.current=target;S.detail={...d,lead:null};S.detail.messages=window.WorkspaceV2History?.applyLatest(S.detail,{reset:!retainLoaded,retainLoaded})||d.messages||[];rememberSelection(target);setReplyStatus();setLoadStatus();
  window.WorkspaceV2Media?.configure(S.csrf,target);
  if((switching||window.WorkspaceV2Media?.needsRestore?.())&&Number(d.conversation.manager_id)===manager&&d.conversation.status==='manager'){if(window.WorkspaceV2Media?.restoreDraft)window.WorkspaceV2Media.restoreDraft(target);else window.WorkspaceV2Media?.clear()}
  else if(!options.preserveAttachment)window.WorkspaceV2Media?.clear();
  const c=d.conversation;renderHeader(c);renderDeliveryFailure(d.delivery_failure||null);renderActions(c);
  if(Number(c.manager_id)!==manager||c.status!=='manager'){drafts.delete(target);persistReplySession();$('replyText').value='';autoGrow();window.WorkspaceV2Media?.clear()}else{if(switching)restoreDraft(S.current);window.WorkspaceV2Media?.reconcileDraft?.(target)}
  renderMessages(S.detail.messages||[],{stickToBottom:options.stickToBottom===true||switching,preserveScroll:options.preserveMessageScroll===true&&!switching,resetRows:switching});
  window.WorkspaceV2ConversationSearch?.setState('ready');renderLeadLoading(c);
  window.WorkspaceV2Inbox?.markActive(target);
  if(window.WorkspaceV2Mobile?.isMobile())window.WorkspaceV2Mobile.conversationOpened(target,{historyMode:options.mobileHistory||'push'});else $('conversationZone').classList.add('open');
  window.WorkspaceV2ReplyEditor?.syncGhost?.();
  if(openUnread&&Number(d.history?.initial_unread_id)>0)window.WorkspaceV2Jump?.scrollToMessage?.(Number(d.history.initial_unread_id));
  acceptReadPage(d);
  window.WorkspaceV2RequestProfile?.sync();
  void window.WorkspaceV2History?.recoverGap?.();
  void leadRequest.then(p=>{
    if(!validContext()||Number(S.current)!==target||Number(S.detail?.conversation?.id)!==target)return;
    if(taskDraftBlocks())return;
    if(p?.ok){S.detail.lead=p;window.WorkspaceV2LeadCard?.render(p,S.detail.conversation)}else window.WorkspaceV2LeadCard?.renderUnavailable(S.detail.conversation);
  }).catch(()=>{if(validContext()&&Number(S.current)===target&&!taskDraftBlocks())try{window.WorkspaceV2LeadCard?.renderUnavailable(S.detail.conversation)}catch(e){}});
  return true;
}
async function refreshLeadData({refreshInbox=false,conversationId=S.current,protectTaskDraft=false}={}){
  const target=Number(conversationId||0),manager=Number(S.manager?.id||0),authGeneration=S.authGeneration,generation=openSeq;
  if(!target||S.authExpired)return false;
  const sameSession=()=>!S.authExpired&&Number(S.manager?.id||0)===manager&&S.authGeneration===authGeneration;
  const current=()=>!S.authExpired&&Number(S.current)===target&&Number(S.detail?.conversation?.id)===target&&Number(S.manager?.id||0)===manager&&S.authGeneration===authGeneration&&openSeq===generation;
  // A successful source edit still refreshes Inbox after navigation. Obsolete
  // failed reads cannot own authentication or repaint the selected client.
  let p;try{p=await pipe('detail',{conversation_id:target},{isCurrent:response=>current()||(refreshInbox&&sameSession()&&response.ok)})}catch(e){p=null}
  if(!sameSession())return false;
  const stillCurrent=current();
  if(stillCurrent&&protectTaskDraft===true&&window.WorkspaceV2Tasks?.blockNavigationForDirtyDraft?.())return false;
  if(!p?.ok){if(stillCurrent&&!S.detail?.lead)window.WorkspaceV2LeadCard?.renderUnavailable(S.detail.conversation);return false}
  if(stillCurrent){S.detail.lead=p;window.WorkspaceV2LeadCard?.render(p,S.detail.conversation)}
  if(refreshInbox)await window.WorkspaceV2Inbox?.load({preserveScroll:true});return stillCurrent;
}
function openSearch(){if(opening||accessLost)return false;return window.WorkspaceV2ConversationSearch?.open()||false}
async function nextWaiting(){
  if(S.authExpired||opening||busy)return false;
  const selectionState=window.WorkspaceV2Inbox?.getLoadedSelectionStatus?.()||'ready';
  if(selectionState!=='ready'){setLoadStatus(selectionState==='loading'?'Список обновляется. Дождитесь загрузки подборки.':'Не удалось получить текущую подборку. Обновите список диалогов.','error');return false}
  const rows=window.WorkspaceV2Inbox?.getLoadedSelection?.()||[],current=rows.findIndex(c=>Number(c.id)===Number(S.current));
  const ordered=[...rows.slice(current+1),...rows.slice(0,Math.max(0,current))];
  const next=ordered.find(c=>Number(c.id)!==Number(S.current)&&(Object.prototype.hasOwnProperty.call(c,'awaiting_manager_reply')?Number(c.awaiting_manager_reply)===1:(Number(c.awaiting_first_reply)===1||c.status==='waiting_manager')));
  if(!next){setLoadStatus('В загруженной подборке больше нет клиентов, которые ждут ответа.','success');return false}
  return open(Number(next.id));
}
function renderActions(c){const root=$('conversationActions'),locked=$('composerLocked'),composer=$('composer');root.innerHTML='';const own=Number(c.manager_id)===Number(S.manager.id)&&c.status==='manager',canTake=(c.status==='waiting_manager'||c.status==='ai')&&!c.manager_id,suspended=deliverySuspended();if(canTake)action('Взять','primary',()=>change('take'));if(own){action('Передать боту','',()=>change('release'));action('Закрыть обращение','',()=>change('close'))}if(c.status==='closed')action('Переоткрыть','primary',()=>change('reopen'));composer.classList.toggle('hidden',!own||accessLost);locked.classList.toggle('hidden',own&&!suspended&&!accessLost);if(accessLost)locked.textContent='Доступ к диалогу изменился. Выберите доступный диалог в списке.';else if(!own){if(c.status==='closed')locked.innerHTML='<strong>Диалог закрыт.</strong> Переоткройте его, чтобы продолжить общение.';else if(canTake)locked.innerHTML='<strong>Чтобы ответить клиенту, возьмите диалог.</strong> Переписку можно читать без назначения.';else if(c.manager_name)locked.innerHTML=`Диалог сейчас у менеджера <strong>${W.esc(c.manager_name)}</strong>.`;else locked.innerHTML='Ответ сейчас недоступен для этого диалога.'}else if(suspended){locked.innerHTML='<strong>Отправка временно заблокирована.</strong> Клиент недоступен в MAX; дождитесь нового входящего сообщения.'}else locked.textContent='';if((S.detail?.owner_read===true&&S.manager.role==='admin')||(S.detail?.supervisor_read===true&&c.status==='manager'&&!own)){const preview=action('AI','primary',()=>window.WorkspaceV2AiDraft?.openSupervisor());preview.setAttribute('aria-label','AI · Просмотр');preview.title=S.detail?.owner_read?'AI · Режим владельца':'AI · Просмотр руководителя'}window.Manager2Presentation?.enhanceConversationActions(root);window.WorkspaceV2PromiseTasks?.decorate();applyInteractionState();autoGrow()}
function action(text,cl,fn){const b=document.createElement('button');b.className='actionBtn '+cl;b.type='button';b.dataset.conversationLifecycle='1';b.textContent=text;b.disabled=busy||accessLost;b.onclick=fn;$('conversationActions').appendChild(b);return b}
const lifecycleCopy={take:{loading:'Берём диалог…',success:'Диалог назначен вам',error:'Не удалось взять диалог'},release:{loading:'Передаём диалог боту…',success:'Диалог передан боту',error:'Не удалось передать диалог боту'},close:{loading:'Закрываем диалог…',success:'Диалог закрыт',error:'Не удалось закрыть диалог'},reopen:{loading:'Переоткрываем диалог…',success:'Диалог снова в работе',error:'Не удалось переоткрыть диалог'}};
const lifecycleReasons={
  unavailable:'Диалог недоступен или доступ к нему изменился. Проверьте состояние или выберите доступный диалог.',
  closed:'Диалог уже закрыт. Проверьте состояние, затем при необходимости переоткройте его.',
  owned_elsewhere:'Диалог уже назначен другому менеджеру. Проверьте состояние перед следующим действием.',
  not_owned:'Диалог сейчас не назначен вам. Проверьте состояние перед следующим действием.',
  state_changed:'Состояние диалога изменилось. Проверьте его перед следующим действием.',
  not_working:'Вы не на смене. Включите смену в настройках, если готовы принимать диалоги, и проверьте состояние.',
  csrf:'Запрос отклонён проверкой безопасности. Обновите кабинет перед действием; сначала сохраните текст и выбранные файлы.'
};
const lifecycleUnknown='Результат действия не подтверждён. Проверьте текущее состояние перед повтором: действие могло выполниться.';
function clearLifecycleIssue(){lifecycleIssue=null;const box=$('conversationLifecycleStatus');if(box){box.replaceChildren();box.className='conversationLoadStatus lifecycleNotice hidden'}}
function lifecycleNotice(context,message,kind){
  return {target:context.target,manager:context.manager,auth:context.auth,returnFocus:context.returnFocus,message,kind,checking:false,checkError:''};
}
function showLifecycleIssue(context,message,kind='unknown'){
  lifecycleIssue=lifecycleNotice(context,message,kind);refreshEpoch++;setLoadStatus();applyInteractionState();
}
function renderLifecycleIssue(){
  if(!lifecycleBlocked()||(opening&&lifecycleIssue.kind==='confirmed'))return;
  let box=$('conversationLifecycleStatus');
  if(!box){box=document.createElement('div');box.id='conversationLifecycleStatus';box.setAttribute('aria-live','polite');const head=$('conversationZone')?.querySelector('.conversationHead');head?.insertAdjacentElement('afterend',box)}
  box.className='conversationLoadStatus lifecycleNotice '+(lifecycleIssue.kind==='confirmed'?'warning':'error');
  let message=box.querySelector('span');if(!message){message=document.createElement('span');box.appendChild(message)}message.textContent=lifecycleIssue.message+(lifecycleIssue.checkError?' '+lifecycleIssue.checkError:'');
  let check=box.querySelector('button');if(!check){check=document.createElement('button');check.type='button';check.className='actionBtn';check.onclick=checkLifecycleState;box.appendChild(check)}check.textContent=lifecycleIssue.checking?'Проверяем…':'Проверить состояние';check.disabled=lifecycleIssue.checking||!!opening;
}
async function checkLifecycleState(){
  const issue=lifecycleIssue,generation=openSeq,restoreFocus=$('conversationLifecycleStatus')?.contains(document.activeElement);
  if(!lifecycleBlocked()||issue.checking||busy||opening)return;
  const read={},current=()=>lifecycleIssue===issue&&issue.read===read&&lifecycleBlocked()&&openSeq===generation&&!opening;
  const controller=typeof AbortController==='function'?new AbortController():null,timer=controller?setTimeout(()=>controller.abort(),20000):0;
  issue.read=read;issue.checking=true;issue.checkError='';renderLifecycleIssue();
  try{
    // This visibility-only read never marks messages read, sends or replays an action.
    const result=await api('lifecycle_state',{conversation_id:issue.target},{isCurrent:current,signal:controller?.signal});
    if(!current())return;
    if(result?.ok===false&&result.error==='unavailable'&&[200,404].includes(result.http_status||200)){
      clearLifecycleIssue();loseHistoryAccess();return;
    }
    const state=result?.conversation_state;
    if(result?.ok!==true||Number(state?.id)!==issue.target||!['ai','waiting_manager','manager','closed'].includes(state?.status)||!(state.manager_id===null||Number.isSafeInteger(state.manager_id)&&state.manager_id>0))throw new Error('invalid_lifecycle_state');
    const c=S.detail?.conversation;
    if(Number(c?.id)!==issue.target)throw new Error('stale_lifecycle_state');
    if(Number(c.manager_id)!==Number(state.manager_id))c.manager_name=Number(state.manager_id)===Number(S.manager.id)?S.manager.display_name||S.manager.login||'':null;
    c.status=state.status;c.manager_id=state.manager_id;
    // Use the same ownership policy as a fresh authorized transcript read.
    if(c.status!=='manager'||Number(c.manager_id)!==Number(S.manager.id))clearCurrentReply(issue.target);
    renderHeader(c);renderActions(c);clearLifecycleIssue();applyInteractionState();
    setLoadStatus('Текущее состояние проверено: '+statusText(c.status)+'. Это не подтверждение предыдущего действия.','success');
    if(restoreFocus&&(document.activeElement===document.body||!document.activeElement?.isConnected)){const next=$('conversationActions')?.querySelector('button')||(issue.returnFocus?.isConnected?issue.returnFocus:null);next?.focus({preventScroll:true})}
  }catch(e){
    if(current()){issue.checkError='Не удалось проверить состояние. Действие не повторялось.';issue.checking=false;renderLifecycleIssue()}
  }finally{if(timer)clearTimeout(timer);if(lifecycleIssue===issue&&issue.read===read){issue.checking=false;if(lifecycleBlocked())renderLifecycleIssue();if(current()&&restoreFocus&&(document.activeElement===document.body||!document.activeElement?.isConnected))$('conversationLifecycleStatus')?.querySelector('button')?.focus({preventScroll:true})}}
}
async function change(a){
  if(busy)return;
  if(opening)return;
  if(accessLost||S.authExpired||lifecycleBlocked())return;
  const target=Number(S.current||0),generation=openSeq,copy=lifecycleCopy[a];
  if(!copy)return;
  if(!target)return;
  let feedbackGeneration=generation;
  const opener=document.activeElement;
  const flight={target,manager:Number(S.manager?.id),auth:S.authGeneration,opener,returnFocus:opener?.closest?.('details')?.querySelector('summary')||opener,fromActions:opener?.dataset?.conversationLifecycle==='1'},sameSession=()=>!S.authExpired&&S.authGeneration===flight.auth&&Number(S.manager?.id)===flight.manager,current=()=>sameSession()&&openSeq===generation&&Number(S.current)===target,feedbackCurrent=()=>sameSession()&&openSeq===feedbackGeneration&&Number(S.current)===target;
  // An unsuccessful switch revokes the old read, but leaves its Take button
  // attached to the same conversation. Never apply this result to a new one.
  const retainedTake=()=>a==='take'&&sameSession()&&!accessLost&&Number(S.current)===target&&Number(S.detail?.conversation?.id)===target;
  const refreshWarning=copy.success+'. Переписка пока не обновлена. Проверьте состояние перед следующим действием.';
  lifecycleFlight=flight;
  setBusy(true);setLoadStatus(copy.loading,'loading');
  let confirmed=false;const controller=typeof AbortController==='function'?new AbortController():null,timer=controller?setTimeout(()=>controller.abort(),20000):0;
  try{
    const j=await api(a,{conversation_id:target},{signal:controller?.signal});
    if(!sameSession())return;
    if(j?.ok!==true){
      const reason=j?.ok===false&&Number(j.http_status||200)<500&&lifecycleReasons[j.error];
      if(current()||retainedTake())showLifecycleIssue(flight,reason||lifecycleUnknown,reason?'rejected':'unknown');
      return;
    }
    confirmed=true;
    // Optional reads must never retain the write lock or release a newer operation.
    if(lifecycleFlight===flight){lifecycleFlight=null;setBusy(false)}
    if(retainedTake()&&(window.WorkspaceV2Mobile?.deferConversationRefresh?.()||!current())){
      showLifecycleIssue(flight,refreshWarning,'confirmed');
    }else if(current()){
      // A replacement read can fail before this refresh settles. Keep the old
      // Take locked until open() installs an authoritative conversation.
      if(a==='take')lifecycleIssue=lifecycleNotice(flight,refreshWarning,'confirmed');
      const refreshing=open(target,{preserveMessageScroll:true,preserveHistory:true,preserveAttachment:true,mobileHistory:'none',signal:controller?.signal});
      feedbackGeneration=openSeq;
      const refreshed=await refreshing;
      if(feedbackCurrent()){if(refreshed)setLoadStatus(copy.success,'success');else showLifecycleIssue(flight,refreshWarning,'confirmed')}
    }
    if(sameSession())try{void Promise.resolve(window.WorkspaceV2Inbox?.load({preserveScroll:true})).catch(()=>{})}catch(e){}
  }catch(e){if(feedbackCurrent()||(!confirmed&&retainedTake()))showLifecycleIssue(flight,confirmed?refreshWarning:lifecycleUnknown,confirmed?'confirmed':'unknown')}
  finally{if(timer)clearTimeout(timer);if(lifecycleFlight===flight){lifecycleFlight=null;setBusy(false)}if(feedbackCurrent()&&lifecycleBlocked()&&(document.activeElement===flight.opener||document.activeElement===document.body&&flight.fromActions))$('conversationLifecycleStatus')?.querySelector('button')?.focus({preventScroll:true})}
}
function sendBusyControl(){
  let held=false;
  return value=>{
    if(held===value)return;
    held=value;setBusy(held);
  };
}
async function sendReply(reconcileAction='send_receipt'){
  if(busy||(deliverySuspended()&&!pendingAttempt()))return;
  if(window.WorkspaceV2Media?.isRestoring?.())return;
  if(opening)return;
  if(accessLost||S.authExpired||lifecycleBlocked())return;
  // Each delivery releases only its own controls, including its late finally.
  const setBusy=sendBusyControl();
  const owner=replySessionOwner;let draftText=$('replyText').value;
  const target=Number(S.current||0),generation=openSeq,text=$('replyText').value.trim();let attempt=pendingAttempt(target),hasFile=!attempt&&window.WorkspaceV2Media?.hasFile();
  // Explicit send intent owns the text even when transport later refuses it.
  // It is no longer an untouched suggestion that may expire.
  saveDraft(S.current,undefined,null);
  let draftVersion=drafts.get(target)?.version,aiDraftId=drafts.get(target)?.aiDraftId;
  if(attempt){draftText=attempt.text;draftVersion=attempt.version;aiDraftId=attempt.aiDraftId;}
  const matchingDraft=()=>drafts.get(target)?.version===draftVersion&&(drafts.get(target)?.text||'')===draftText;
  const manager=Number(S.manager?.id),authGeneration=S.authGeneration;
  const sameSession=()=>!S.authExpired&&S.authGeneration===authGeneration&&Number(S.manager?.id)===manager;
  const sameTarget=()=>sameSession()&&Number(S.current)===target;
  const currentAttempt=()=>sameTarget()&&openSeq===generation;
  if(!target||(!text&&!hasFile&&!attempt))return;
  const reconcile=!!attempt,receiptRead=reconcile&&reconcileAction!=='cancel_send_attempt';let calculation=null;
  if(!attempt&&window.WorkspaceV2PromiseCalculation){
    calculation=await window.WorkspaceV2PromiseCalculation.beforeSend();
    if(calculation?.allow!==true||!currentAttempt()||$('replyText').value!==draftText||!!window.WorkspaceV2Media?.hasFile()!==!!hasFile||calculation.matches&&calculation.matches()!==true)return;
  }
  if(!attempt){
    const ghostEvents=window.WorkspaceV2ReplyEditor?.settleGhostEvents?.(target);
    if(ghostEvents){
      setBusy(true);
      try{await ghostEvents}finally{setBusy(false)}
      if(!currentAttempt()||$('replyText').value!==draftText||!!window.WorkspaceV2Media?.hasFile()!==!!hasFile
        ||calculation?.matches&&calculation.matches()!==true)return;
    }
  }
  if(!hasFile&&!attempt){
    if(draftText.length>maxStoredDraftLength){setReplyStatus('Сократите сообщение до 20 000 знаков. Текущий текст сохранён.','error');return}
    if([...drafts.values()].filter(d=>d.attempt).length>=maxStoredDrafts){setReplyStatus('Сначала проверьте незавершённые отправки. Текст сохранён.','error');return}
    try{attempt={id:newAttemptId(),text:draftText,version:draftVersion,...(validAiDraftId(aiDraftId)?{aiDraftId}:{}),...(calculation?.link?{calculationIntentId:calculation.link.calculation_intent_id,calculationPartIndex:calculation.link.calculation_part_index}:{})}}catch(e){setReplyStatus('Безопасная отправка недоступна в этом браузере. Текст сохранён.','error');return}
    drafts.get(target).attempt=attempt;
    if(!persistReplySession()){delete drafts.get(target).attempt;setReplyStatus('Не удалось сохранить попытку отправки в этой вкладке. Текст сохранён; отправка не начата.','error');return}
  }
  // The panel describes the latest attempt, not an unresolved older warning.
  // The existing suspended-recipient guard above is unchanged.
  renderDeliveryFailure(null);
  setBusy(true);setReplyStatus(reconcile?'Проверяем результат отправки…':'Отправляем сообщение…');
  try{
    let j;
    try{
      if(hasFile)j=await (calculation?.media?window.WorkspaceV2Media.send(text,calculation.media):window.WorkspaceV2Media.send(text));
      else if(receiptRead)j=await readSendReceipt({conversation_id:target,operation_id:attempt.id,...(calculationAttempt(attempt)?{expected_manager_id:manager}:{})},currentAttempt);
      else if(reconcile)j=await api('cancel_send_attempt',{conversation_id:target,operation_id:attempt.id,...(calculationAttempt(attempt)?{expected_manager_id:manager}:{})},{isCurrent:currentAttempt});
      // Bound the UI wait only. The single original POST keeps its persisted operation ID and is never aborted or replayed.
      else j=await waitForAttemptResponse(options=>api('send',{conversation_id:target,text,operation_id:attempt.id,...(validAiDraftId(aiDraftId)?{ai_draft_id:aiDraftId}:{}),...(calculationLink(attempt)?{...calculationLink(attempt),expected_manager_id:manager}:{})},options),currentAttempt);
    }catch(e){
      if(receiptRead){if(currentAttempt())showPendingAttempt('unknown',{error:e?.message==='attempt_response_timeout'?'timeout':'network'});}
      else if(currentAttempt()){if(attempt)showPendingAttempt();else setReplyStatus(sendFailureNotice(null),'error');}
      return;
    }
    if(receiptRead&&(j?.ok!==true||j?.attempt?.kind==='media'||!['confirmed','rejected','cancelled','processing','unknown','not_found'].includes(j?.attempt?.state))){
      if(currentAttempt())showPendingAttempt('unknown',{error:sendReceiptError(j)});
      return;
    }
    if(attempt){
      // A bound calculation requires the ordinary typed attempt receipt. Generic
      // ok never releases its fence or claims delivery/task completion.
      const state=calculationAttempt(attempt)?(j?.attempt?.kind!=='media'&&['confirmed','rejected','cancelled','processing','unknown','not_found'].includes(j?.attempt?.state)?j.attempt.state:'unknown'):j?.attempt?.state||(j?.ok===true&&!reconcile?'confirmed':'unknown');
      window.WorkspaceV2PromiseCalculation?.nativeResult(calculationLink(attempt),state,manager,target);
      if(state==='rejected'&&j?.failure?.category==='attempt_context_changed'){
        // Zero dispatch is confirmed, but the old UI target is no longer safe.
        // Keep the intent fenced until a fresh authorized detail is shown.
        if(!currentAttempt())return;
        let refreshed=false,refreshGeneration=openSeq;
        try{const refreshing=open(target,{preserveMessageScroll:true,preserveHistory:true,preserveAttachment:true,mobileHistory:'none',...(calculation?.media||calculationAttempt(attempt)?{protectTaskDraft:true}:{})});refreshGeneration=openSeq;refreshed=await refreshing}catch(e){}
        if(sameTarget()&&openSeq===refreshGeneration){
          if(refreshed&&owner===replySessionOwner&&pendingAttempt(target)?.id===attempt.id){const d=drafts.get(target);delete d.attempt;if(!d.text)drafts.delete(target);persistReplySession();}
          setReplyStatus(refreshed?'Отправка не начата: диалог изменился. Проверьте обновлённые данные перед новой отправкой.':'Отправка не начата. Переписку не удалось обновить; повтор заблокирован. Проверьте отправку ещё раз.','error');
        }
        return;
      }
      if(['confirmed','rejected','cancelled'].includes(state)){
        if(sameSession()&&owner===replySessionOwner&&pendingAttempt(target)?.id===attempt.id){const d=drafts.get(target);delete d.attempt;if(!d.text)drafts.delete(target);persistReplySession();}
        if(state==='cancelled'){if(currentAttempt())setReplyStatus('Непринятая попытка отменена. Текст и файлы сохранены; отправьте их явно.');return}
        if(state==='confirmed')j={...j,ok:true};
        else j={...j,ok:false};
      }else{if(currentAttempt()){if(j?.failure&&S.detail?.conversation){S.detail.delivery_failure=j.failure;renderDeliveryFailure(j.failure,j.error_message);renderActions(S.detail.conversation)}showPendingAttempt(state,{checked:receiptRead})}return}
    }
    // A multi-file attempt may have delivered an earlier file before a later
    // rejection/unknown result. Consume only a confirmed caption and refresh
    // history without treating the remaining queue as successfully delivered.
    if(hasFile&&j?.ok!==true&&Number(j?.confirmed_count||j?.sent_count||0)>0){
      const consumeCaption=j.caption_sent&&sameSession()&&owner===replySessionOwner&&matchingDraft();
      if(consumeCaption){drafts.delete(target);persistReplySession()}
      if(currentAttempt()){
        if(j.failure&&S.detail?.conversation){S.detail.delivery_failure=j.failure;renderDeliveryFailure(j.failure,j.error_message);renderActions(S.detail.conversation)}
        if(consumeCaption&&$('replyText').value===draftText){$('replyText').value='';autoGrow()}
        let refreshGeneration=openSeq;
        try{const refreshing=open(target,{stickToBottom:true,mobileHistory:'none',preserveAttachment:true,preserveHistory:true,...(calculation?.media||calculationAttempt(attempt)?{protectTaskDraft:true}:{})});refreshGeneration=openSeq;await refreshing}catch(e){}
        if(sameTarget()&&openSeq===refreshGeneration)setMediaReplyStatus(j.error_message||'Часть файлов отправлена. Проверьте оставшиеся вложения.','error',j.media_operation_id);
      }
      setBusy(false);
      if(sameSession())try{await window.WorkspaceV2Inbox?.load({preserveScroll:true})}catch(e){}
      return;
    }
    if(j?.ok!==true){
      const failure=j?.failure||null;
      if(currentAttempt()&&failure&&S.detail?.conversation){S.detail.delivery_failure=failure;renderDeliveryFailure(failure,j?.error_message);renderActions(S.detail.conversation)}
      if(currentAttempt()){const message=hasFile&&!failure&&j?.error_message?j.error_message:sendFailureNotice(failure,j?.error_message);if(hasFile)setMediaReplyStatus(message,'error',j.media_operation_id);else setReplyStatus(message,'error')}
      return;
    }
    const consumeDraft=sameSession()&&owner===replySessionOwner&&owner===Number(S.manager?.id)&&matchingDraft();
    if(consumeDraft){drafts.delete(target);persistReplySession()}
    const stillCurrent=currentAttempt();
    if(stillCurrent){
      if(consumeDraft&&$('replyText').value===draftText)$('replyText').value='';autoGrow();
      setReplyStatus('Отправлено','success');
      // Sending already succeeded. A later history/render failure cannot reverse that result.
      let refreshed=false,refreshGeneration=openSeq;
      try{
        const refreshing=open(target,{stickToBottom:true,mobileHistory:'none',preserveAttachment:true,preserveHistory:true,...(calculation?.media||calculationAttempt(attempt)?{protectTaskDraft:true}:{})});
        refreshGeneration=openSeq;refreshed=await refreshing;
      }catch(e){}
      if(sameTarget()&&openSeq===refreshGeneration)setReplyStatus(refreshed?'Отправлено':'Отправлено. Переписку пока не удалось обновить.','success');
    }
    setBusy(false);
    // Inbox owns its refresh errors; they are not message-delivery failures.
    if(sameSession())try{await window.WorkspaceV2Inbox?.load({preserveScroll:true})}catch(e){}
  }finally{setBusy(false);window.WorkspaceV2PromiseCalculation?.afterSend(calculationLink(attempt)?.calculation_intent_id||calculation?.media?.intentId,manager,target)}
}
function bind(){
  if(bound)return;bound=true;
  const form=$('composer'),reply=$('replyText');
  $('messages')?.addEventListener('scroll',scheduleRead,{passive:true});
  document.addEventListener('visibilitychange',()=>{scheduleRead();if(document.visibilityState==='hidden')window.WorkspaceV2History?.pauseRecovery?.()});window.addEventListener('online',()=>{void refreshVisible()});window.addEventListener('focus',scheduleRead);window.addEventListener('resize',scheduleRead,{passive:true});
  window.WorkspaceV2History?.bind({capture:historyContext,isCurrent:isCurrentHistory,canRecover:canRefreshVisible,canLoad:()=>!!S.current&&!S.authExpired&&!busy&&!opening&&!accessLost&&Number(S.detail?.conversation?.id)===Number(S.current),render:renderMessages,accessLost:loseHistoryAccess});
  bindEmojiPicker();
  window.WorkspaceV2ConversationSearch?.bind();
  $('conversationSearchOpen')?.setAttribute('aria-keyshortcuts','Control+Alt+F');
  $('conversationSearchOpen')?.setAttribute('aria-expanded','false');
  $('conversationSearchOpen')?.setAttribute('aria-controls','conversationSearchPanel');
  $('nextWaitingConversation')?.setAttribute('aria-keyshortcuts','Control+Alt+J');
  $('conversationSearchOpen')?.addEventListener('click',openSearch);
  $('nextWaitingConversation')?.addEventListener('click',()=>nextWaiting());
  form.onsubmit=async e=>{e.preventDefault();await sendReply()};
  // Focusing the send button can collapse mobile quick replies between down/up,
  // moving the native click target. Keep pointer focus stable; keyboard focus and
  // the native click/submit remain unchanged. Never send from a pointer-down event.
  $('sendReply')?.addEventListener('mousedown',e=>{if(e.button===0)e.preventDefault()});
  // Only detach an accepted version if the same draft actually changed
  // after a full selection. A cancelled paste must leave the warning intact.
  let replacingGhost=null;
  reply.addEventListener('beforeinput',event=>{
    const draft=drafts.get(Number(S.current));
    replacingGhost=event.isTrusted&&draft?.ghostVersion&&event.inputType?.startsWith('insert')
      &&reply.selectionStart===0&&reply.selectionEnd===reply.value.length?draft:null;
  });
  reply.addEventListener('input',event=>{
    if(event.isTrusted&&replacingGhost&&replacingGhost===drafts.get(Number(S.current))&&reply.value!==replacingGhost.text)
      delete replacingGhost.ghostVersion;
    replacingGhost=null;
  });
  reply.addEventListener('input',()=>{saveDraft(S.current,undefined,null);autoGrow()});
  reply.addEventListener('keydown',e=>{if(!e.isComposing&&e.key==='Enter'&&(e.metaKey||e.ctrlKey)){e.preventDefault();form.requestSubmit()}});
  document.querySelectorAll('.quickReplies [data-reply]').forEach(b=>b.onclick=()=>addQuickReply(b.dataset.reply))
}
window.WorkspaceV2Conversation={waitForVisibleRefresh,rememberAcceptedGhost,rememberGhostReplacement,markGhostProfileSaved,ghostProfileSaved:()=>drafts.get(Number(S.current))?.ghostProfileSaved,draftGhostVersion:()=>drafts.get(Number(S.current))?.ghostVersion,syncComposer:applyInteractionState,pendingCalculation:intentId=>{const a=pendingAttempt();return !!calculationAttempt(a)&&(!intentId||a.calculationIntentId===intentId)},hasReadAccess:()=>!accessLost&&!S.authExpired,renderHandoffContext,invalidateMessageAccess:loseHistoryAccess,renderMessageContext,canNavigateMessages:()=>isCurrentHistory(historyContext()),acceptReadPage,bind,open,cancelPendingOpen,refreshVisible,capturePushTarget,refreshFromPush,captureRefreshContext:historyContext,activateReplySession,rememberSelection,getSavedSelection:()=>savedSelection,getOpenGeneration:()=>openSeq,suspendForAuthRecovery,resetForIdentityChange,refreshLeadData,renderMessages,loadOlder,renderHeader,renderDeliveryFailure,messageTime,sendReply,settleMediaFeedback,saveDraft,restoreDraft,setLoadStatus,captureReplyContext,captureQuickReplyReplacement,canReplaceQuickReply,insertQuickReply,insertAiDraft,previewAiDraft,discardAiPreview,aiDraftPreview,openSearch,nextWaiting};
})();
