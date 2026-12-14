(()=>{
const state={csrf:'',conversationId:0,uploadKey:null,restored:null,notice:'',sendingRow:null,progress:''};
const attachmentDrafts=new Map(),captionSent=new Map(),uncertainFiles=new Set();
let bound=false,restoreSequence=0,persistenceSequence=0,persistenceNotice='',restoring=false;
const MAX_FILES=10; // A bounded selection, sent as individual canonical messages, never an album.
const account=()=>Number(window.WorkspaceV2?.S?.manager?.id||0);
const draftKey=id=>account()+':'+Number(id||0);
const uploadingHere=()=>state.uploadKey===draftKey(state.conversationId);
const $=id=>document.getElementById(id);
const input=()=>$('replyFile'),selection=()=>$('mediaSelection');
const fileKey=(file,key=draftKey(state.conversationId))=>key+':'+file.name+':'+file.size+':'+(file.lastModified||0);
function files(){return state.restored||Array.from(input()?.files||[]).map(file=>({file,status:uncertainFiles.has(fileKey(file))?'unknown':'ready',url:''}))}
function revoke(rows){rows.forEach(row=>{if(row.url)URL.revokeObjectURL(row.url)})}
function persist(rows,id=state.conversationId,actor=account()){
 const store=window.WorkspaceV2MediaDrafts;if(!store||!actor||!Number(id))return null;
 const key=actor+':'+Number(id),sequence=++persistenceSequence;
 if(actor===account()&&Number(id)===state.conversationId)persistenceNotice=rows.length?'Сохраняем вложения в этой вкладке…':'';
 const result=store.save(actor,Number(id),rows,captionSent.get(key)||null);
 Promise.resolve(result).then(ok=>{if(sequence!==persistenceSequence||actor!==account()||Number(id)!==state.conversationId)return;persistenceNotice=ok?(rows.length?'Черновик с вложениями сохранён в этой вкладке на срок до 24 часов.':''):'Вложения не сохранены после перезагрузки. Оставьте вкладку открытой и проверьте свободное место в браузере.';renderPersistenceStatus()});return result;
}
function save(rows,id=state.conversationId){const wasRestoring=restoring;restoreSequence++;restoring=false;state.restored=rows;if(Number(id)>0){if(rows.length)attachmentDrafts.set(draftKey(id),rows);else{attachmentDrafts.delete(draftKey(id));captionSent.delete(draftKey(id))}persist(rows,id)}if(wasRestoring)window.WorkspaceV2Conversation?.syncComposer?.()}
function preserveDraft(id=state.conversationId){
 // A loading placeholder is not an empty user selection. Leaving the chat
 // revokes hydration without deleting the saved source draft.
 if(restoring&&Number(id)===state.conversationId){restoreSequence++;restoring=false;return}
 save(files(),id);
}
function overlayRecovery(rows,key){
 const all=window.WorkspaceV2MediaRecovery?.entries?.();
 for(const row of rows.slice()){
  if(!row.recoveryId)continue;
  const receipt=all?.find(r=>r.actor===account()&&r.conversation_id===state.conversationId&&r.operation_id===row.recoveryId&&r.batch_id===row.batchId);
  if(receipt?.state==='confirmed'){if(receipt.caption_included)captionSent.set(key,{batch:receipt.batch_id,caption:receipt.caption});rows.splice(rows.indexOf(row),1);revoke([row])}
  else if(['rejected','cancelled'].includes(receipt?.state)){row.status='ready';delete row.recoveryId}
  else row.status='unknown';
 }
 return rows;
}
function reconcileDraft(id=state.conversationId){
 const S=window.WorkspaceV2?.S,c=S?.detail?.conversation,actor=account(),key=draftKey(id),rows=attachmentDrafts.get(key);
 if(!rows||S?.authExpired||Number(c?.id)!==Number(id)||Number(c?.manager_id)!==actor||c.status!=='manager')return false;
 const signature=()=>JSON.stringify([rows.map(r=>[r.blobId,r.recoveryId,r.status]),captionSent.get(key)]),before=signature();
 overlayRecovery(rows,key);
 if(signature()!==before){persist(rows,id,actor);if(Number(id)===state.conversationId&&state.restored===rows)render()}
 return true;
}
function restoreDraft(id=state.conversationId){
 const actor=account(),key=draftKey(id),ticket=++restoreSequence,generation=window.WorkspaceV2?.S?.authGeneration;
 if(input())input().value='';state.restored=attachmentDrafts.get(key)||[];state.notice='';persistenceNotice='';restoring=false;
 const store=window.WorkspaceV2MediaDrafts;
 if(attachmentDrafts.has(key)||!store){reconcileDraft(id);render();return}
 const placeholder=state.restored;restoring=true;persistenceNotice='Восстанавливаем вложения…';render();
 return store.load(actor,Number(id)).then(saved=>{
  if(ticket!==restoreSequence||actor!==account()||generation!==window.WorkspaceV2?.S?.authGeneration||window.WorkspaceV2?.S?.authExpired||Number(id)!==state.conversationId||state.restored!==placeholder)return;
  const c=window.WorkspaceV2?.S?.detail?.conversation;
  if(Number(c?.id)!==Number(id)||Number(c?.manager_id)!==actor||c.status!=='manager')return;
  if(saved===null){persistenceNotice='Не удалось восстановить вложения. Оставьте вкладку открытой и проверьте хранилище браузера.';return}
  if(saved?.captionSent)captionSent.set(key,saved.captionSent);
  const rows=overlayRecovery(saved?.rows||[],key);state.restored=rows;if(rows.length)attachmentDrafts.set(key,rows);
  if(saved.missing)state.notice='Не все вложения восстановлены. Выберите отсутствующие файлы заново.';
  persistenceNotice=rows.length?'Черновик с вложениями восстановлен. Отправьте его явно.':'';
  // Persist the reconciled manifest; a confirmed operation never revives as ready.
  if(saved)persist(rows,id,actor);
 }).catch(()=>{if(ticket===restoreSequence)persistenceNotice='Не удалось восстановить вложения. Выберите файлы заново.'}).finally(()=>{if(ticket===restoreSequence){restoring=false;render();window.WorkspaceV2Conversation?.syncComposer?.()}});
}
function resetDrafts(){restoreSequence++;restoring=false;const store=window.WorkspaceV2MediaDrafts;store?.resetActor(account());for(const key of attachmentDrafts.keys()){const actor=Number(key.split(':')[0]);if(actor!==account())store?.resetActor(actor)}attachmentDrafts.forEach(revoke);attachmentDrafts.clear();captionSent.clear();state.restored=[];if(input())input().value='';state.notice='';persistenceNotice='';render()}
function clear(){revoke(files());save([]);if(input())input().value='';state.notice='';render()}
function renderPersistenceStatus(box=selection()){
 if(!document.createElement||!box?.parentNode)return;
 let status=$('mediaDraftStatus');if(!status){status=document.createElement('div');status.id='mediaDraftStatus';status.className='mediaDraftStatus';status.setAttribute('role','status');box.insertAdjacentElement('afterend',status)}status.textContent=persistenceNotice;status.hidden=!persistenceNotice;
}
function render(noticeFirst=false){
 const rows=files(),box=selection();if(!box)return;box.setAttribute?.('data-sending',String(uploadingHere()));
 window.WorkspaceV2MediaPreflight?.render([],box);
 // Storage progress is independent from the selected File list. Keep it outside
 // that list so saving cannot change the list's content or scroll position.
 renderPersistenceStatus(box);
 if(!rows.length&&!state.notice){box.textContent='';box.classList.add('hidden');window.WorkspaceV2PromiseCalculation?.syncContext?.();return}
 const hint='<div class="mediaSelectionHint" role="status"></div>';
 box.innerHTML=(noticeFirst?hint:'')+rows.map((row,index)=>`<div class="mediaSelectedItem"><span class="mediaPreview"></span><span class="mediaFileInfo"><span class="mediaFileName"></span><span class="mediaFileSize"></span></span><button class="mediaRemove" type="button" data-index="${index}" aria-label="Убрать вложение ${index+1}">×</button></div>`).join('')+(noticeFirst?'':hint);
 // querySelector fallback keeps the small non-browser context harness supported.
 const items=box.querySelectorAll?Array.from(box.querySelectorAll('.mediaSelectedItem')):rows.map(()=>box);
 items.forEach((item,index)=>{const row=rows[index],f=row.file;item.querySelector('.mediaFileName').textContent=f.name||'Скриншот';item.querySelector('.mediaFileSize').textContent=row.status==='unknown'?'Исход неизвестен — повтор заблокирован':uploadingHere()&&state.sendingRow===row?'Отправляем '+state.progress:Number(f.size||0)<1024*1024?`${(Number(f.size||0)/1024).toFixed(1)} КБ`:`${(Number(f.size||0)/1024/1024).toFixed(2)} МБ`;
 const remove=item.querySelector('.mediaRemove');remove.disabled=uploadingHere();remove.title=row.status==='unknown'?'Убрать только из черновика. Файл и подпись могли отправиться.':'';remove.onclick=()=>{
  if(uploadingHere())return;
  const focused=document.activeElement===remove,current=files(),uncertain=current[index]?.status==='unknown';revoke([current[index]]);current.splice(index,1);save(current);
  // Removing a local row neither resolves delivery nor clears uncertainFiles.
  state.notice=uncertain?'Файл убран только из черновика. Файл и подпись могли отправиться; повтор файла заблокирован.':'';render(uncertain);
  if(focused){
   const buttons=Array.from(selection()?.querySelectorAll?.('.mediaRemove')||[]);
   const next=buttons.slice(index).find(button=>!button.disabled)||buttons.slice(0,index).reverse().find(button=>!button.disabled)||$('replyText');
   if(!next?.disabled)next?.focus?.({preventScroll:true});
  }
 };
 if(item!==box){const preview=item.querySelector('.mediaPreview');preview.textContent=`${index+1}/${rows.length}`;preview.setAttribute('data-position',`${index+1}/${rows.length}`)}
 if(f.type?.startsWith('image/')&&typeof URL?.createObjectURL==='function'&&item!==box){if(!row.url)row.url=URL.createObjectURL(f);item.querySelector('.mediaPreview').textContent='';const img=document.createElement('img');img.src=row.url;img.alt='';item.querySelector('.mediaPreview').appendChild(img)}
 });
 box.setAttribute?.('aria-label',`Выбрано файлов: ${rows.length} из ${MAX_FILES}. Список можно прокручивать.`);
 box.querySelector('.mediaSelectionHint').textContent=state.notice||`Файлов: ${rows.length} из ${MAX_FILES}. Отправятся отдельно; подпись — к первому.`;box.classList.remove('hidden');if(noticeFirst)box.scrollTop=0;
 window.WorkspaceV2MediaPreflight?.render(rows,box);window.WorkspaceV2PromiseCalculation?.syncContext?.();
}
function addFiles(incoming){
 const rows=files(),added=Array.from(incoming||[]);let rejected=0;
 for(const file of added){if(!file||Number(file.size||0)===0){rejected++;continue}if(rows.length>=MAX_FILES){rejected++;continue}rows.push({file,status:uncertainFiles.has(fileKey(file))?'unknown':'ready',url:''})}
 save(rows);if(input())input().value='';state.notice=rejected?'Часть файлов не добавлена: пустой файл или больше 10 вложений. Проверьте список.':'';render();return added.length>rejected;
}
function init(){
 if(bound)return;bound=true;
 input()?.addEventListener('change',()=>{const incoming=Array.from(input().files||[]);if(input())input().value='';addFiles(incoming)});
 $('replyText')?.addEventListener('paste',event=>{
   if($('replyText')?.disabled||$('composer')?.classList.contains('hidden'))return;
   const pasted=Array.from(event.clipboardData?.items||[]).filter(item=>item.kind==='file').map(item=>item.getAsFile()).filter(Boolean);
   if(!pasted.length)return;event.preventDefault();addFiles(pasted);
 });
}
function configure(csrf,conversationId){const same=state.conversationId===Number(conversationId||0);if(!same){restoreSequence++;restoring=false}state.csrf=csrf||'';state.conversationId=Number(conversationId||0);window.WorkspaceV2MediaRecovery?.configure(state.conversationId);
 // An accepted same-dialogue read grants a new open generation. Rebind only
 // this actor's exact retained rows; stale promises cannot authorize this.
 const rows=attachmentDrafts.get(draftKey(state.conversationId));if(same&&rows===state.restored)window.WorkspaceV2MediaPreflight?.render(rows,selection(),true);
}
function hasFile(){return files().length>0}
function notDispatched(response,j){return response.status===409&&j.error==='delivery_failed'&&j.failure?.category==='not_dispatched'&&j.failure?.http_code===0&&['file_unavailable','context_changed'].includes(j.failure?.reason)}
function settleRecovery(record){
 window.WorkspaceV2Conversation?.settleMediaFeedback?.(record);
 window.WorkspaceV2PromiseCalculation?.nativeResult(record,record.state,record.actor,record.conversation_id);
 const sourceKey=record.actor+':'+record.conversation_id,rows=attachmentDrafts.get(sourceKey);
 if(!rows||record.actor!==account())return;
 const row=rows.find(r=>r.recoveryId===record.operation_id&&r.batchId===record.batch_id);if(!row)return;
 if(record.state==='confirmed'){
  uncertainFiles.delete(fileKey(row.file,sourceKey));
  if(record.caption_included)captionSent.set(sourceKey,{batch:record.batch_id,caption:record.caption});
  rows.splice(rows.indexOf(row),1);revoke([row]);
 }else if(['rejected','cancelled'].includes(record.state)){
  row.status='ready';delete row.recoveryId;uncertainFiles.delete(fileKey(row.file,sourceKey));
 }
 persist(rows,record.conversation_id,record.actor);
 if(state.conversationId===record.conversation_id&&state.restored===rows)render();
}
async function send(caption='',calculation=null){
 // Keep uploads serialized, but let another chat remove its own file and send text.
 if(state.uploadKey&&!uploadingHere())return{ok:false,error:'media_not_ready',error_message:'В другом диалоге ещё загружается файл. Дождитесь окончания загрузки или уберите вложение и отправьте текст.'};
 if(state.uploadKey||restoring||!hasFile()||!state.conversationId)return{ok:false,error:'media_not_ready'};
 const selected=files(),linked=selected.some(row=>row.calculationIntentId!==undefined||row.calculationPartIndex!==undefined);
 if(linked||calculation){
  if(!calculation||!matchesSelection(calculation.snapshot)||!/^[a-f0-9]{32}$/.test(calculation.intentId||'')||selected.some(row=>row.calculationIntentId!==calculation.intentId||!Number.isInteger(row.calculationPartIndex)||row.calculationPartIndex<0||row.calculationPartIndex>9)||selected[0].calculationPartIndex>0&&caption.trim()!=='')return{ok:false,error:'calculation_changed',error_message:'Связанный состав изменился. Проверьте расчёт; отправка не начата.'};
 }
 const recovery=window.WorkspaceV2MediaRecovery;
 if(!recovery)return{ok:false,error:'media_recovery_unavailable',error_message:'Не удалось подготовить безопасную отправку файлов. Текст и файлы сохранены.'};
 const generation=window.WorkspaceV2?.S?.authGeneration,manager=account(),target=state.conversationId,sourceKey=draftKey(target),rows=files(),csrf=state.csrf;
 const channel=window.WorkspaceV2?.S?.detail?.conversation?.channel;
 if(channel&&!['max','telegram'].includes(String(channel).toLowerCase()))return{ok:false,error:'unsupported',conversation_id:target,error_message:'Вложения для этого канала пока не поддерживаются. Файлы и текст сохранены.'};
 const blockedRow=rows.find(row=>row.status==='unknown'||recovery.blocked(row.file,target));
 if(blockedRow){const prior=recovery.blocking(blockedRow.file,target);return{ok:false,error:'media_unknown',conversation_id:target,media_operation_id:prior?.operation_id,error_message:'Исход отправки файла пока неизвестен. Проверьте сохранённый результат; повтор заблокирован.'};}
 const snapshot=rows.slice();let batch;
 try{batch=recovery.newBatch();for(const row of snapshot)if(!row.batchId)row.batchId=batch}catch(e){return{ok:false,error:'media_recovery_unavailable',error_message:'Безопасная отправка файлов недоступна. Текст и файлы сохранены.'}}
 save(rows);state.uploadKey=sourceKey;render();let lastOperationId='',sent=0,captionConfirmed=captionSent.get(sourceKey)?.batch===snapshot[0]?.batchId&&captionSent.get(sourceKey)?.caption===(caption||'');
 const result=j=>({...j,conversation_id:target,sent_count:sent,confirmed_count:sent,media_operation_id:lastOperationId,caption_sent:captionConfirmed,unknown:rows.some(row=>row.status==='unknown'),remaining_count:rows.length});
 const sameSession=()=>generation===window.WorkspaceV2?.S?.authGeneration&&manager===account()&&!window.WorkspaceV2?.S?.authExpired;
 try{
  const store=window.WorkspaceV2MediaDrafts;
  if(store&&!(await persist(rows,target,manager)))return result({ok:false,error:'media_draft_not_saved',error_message:'Отправка не начата: не удалось сохранить вложения. Файлы остаются в открытой вкладке; проверьте свободное место в браузере.'});
  for(const row of snapshot){
   if(!sameSession())return result({ok:false,error:'stale_session'});
   if(state.conversationId!==target||attachmentDrafts.get(sourceKey)!==rows)return result({ok:false,error:'context_changed',error_message:`Отправлено файлов: ${sent}. Остальные сохранены в исходном диалоге.`});
   const actualCaption=linked?(row.calculationPartIndex===0?caption||'':''):(captionConfirmed?'':caption||'');
   const link=linked?{calculation_intent_id:row.calculationIntentId,calculation_part_index:row.calculationPartIndex}:null;
   const record=link?recovery.begin(row.file,actualCaption,row.batchId,link):recovery.begin(row.file,actualCaption,row.batchId);
   if(!record)return result({ok:false,error:'media_recovery_unavailable',error_message:'Отправка файла не начата. Проверьте сохранённые результаты и свободное место в браузере. Текст и файлы сохранены.'});
   row.recoveryId=record.operation_id;lastOperationId=record.operation_id;
   // The reloadable row must name its exact attempt before any bytes leave.
   // A crash after provider acceptance cannot turn an old blob into a new send.
   if(store&&!store.checkpoint(manager,target,rows,captionSent.get(sourceKey)||null))return result({ok:false,error:'media_draft_not_saved',error_message:'Отправка файла не начата. Не удалось сохранить связь с попыткой; проверьте сохранённый результат.'});
   state.progress=`${sent+1}/${rows.length+sent}`;state.sendingRow=row;state.notice=`Отправляем файл ${sent+1} из ${rows.length+sent}…`;render();
   const data=new FormData();data.append('csrf',csrf);data.append('conversation_id',String(target));data.append('operation_id',record.operation_id);data.append('expected_manager_id',String(manager));data.append('file',row.file);data.append('caption',actualCaption);
   if(link){data.append('calculation_intent_id',link.calculation_intent_id);data.append('calculation_part_index',String(link.calculation_part_index))}
   let response,j;
   try{response=await fetch('media-upload.php',{method:'POST',body:data,credentials:'same-origin'});j=await response.json();if(!j||typeof j!=='object'||Array.isArray(j))throw new Error('invalid_media_response')}
   catch(e){recovery.result(record,null);window.WorkspaceV2PromiseCalculation?.nativeResult(link,'unknown',manager,target);row.status='unknown';uncertainFiles.add(fileKey(row.file,sourceKey));return result({ok:false,error:'media_unknown',error_message:`Отправлено файлов: ${sent}. Результат следующего файла неизвестен. Проверьте отправку; повтор заблокирован.`})}
   const saved=recovery.result(record,response.status===200?j:null),status=saved?.state||'unknown';
   window.WorkspaceV2PromiseCalculation?.nativeResult(link,status,manager,target);
   if(!sameSession()){
    if(status==='confirmed'&&attachmentDrafts.get(sourceKey)===rows){sent++;if(saved.caption_included){captionConfirmed=true;captionSent.set(sourceKey,{batch:row.batchId,caption:actualCaption})}const index=rows.indexOf(row);if(index>=0)rows.splice(index,1);revoke([row])}
    return result({ok:false,error:'stale_session'});
   }
   if(response.status===401){window.WorkspaceV2?.showAuthRecovery?.();return result({...j,ok:false,error:'unauthorized',http_status:401})}
   if(status==='confirmed'){
    sent++;captionConfirmed=captionConfirmed||saved.caption_included||!caption;
    if(attachmentDrafts.get(sourceKey)===rows){if(saved.caption_included)captionSent.set(sourceKey,{batch:row.batchId,caption:actualCaption});const index=rows.indexOf(row);if(index>=0)rows.splice(index,1);revoke([row]);if(!rows.length){attachmentDrafts.delete(sourceKey);captionSent.delete(sourceKey)}}
    if(state.conversationId===target&&state.restored===rows){if(input())input().value='';render()}continue;
   }
   const known=['rejected','cancelled'].includes(status);
   if(known){row.status='ready';delete row.recoveryId}else{row.status='unknown';uncertainFiles.add(fileKey(row.file,sourceKey))}
   return result({...j,ok:false,error:known?(j.error||'delivery_failed'):'media_unknown',error_message:(sent?`Отправлено файлов: ${sent}. `:'')+(known?(j.error_message||'Файл не отправлен. Исправьте причину и повторите явно.'):'Результат следующего файла неизвестен. Проверьте отправку; повтор заблокирован.')});
  }
  if(rows.length)return result({ok:false,error:'additional_files_pending',error_message:`Отправлено файлов: ${sent}. Добавленные во время отправки вложения сохранены; отправьте их отдельно.`});
  return result({ok:true});
 }finally{if(sameSession()&&attachmentDrafts.get(sourceKey)===rows)persist(rows,target,manager);else if(sameSession()&&!rows.length&&!attachmentDrafts.has(sourceKey))persist([],target,manager);state.uploadKey=null;state.sendingRow=null;state.progress='';if(sameSession()&&state.conversationId===target){state.notice='';render()}}
}

function forgetDraft(id){const key=draftKey(id),rows=attachmentDrafts.get(key);if(rows)revoke(rows);attachmentDrafts.delete(key);captionSent.delete(key);window.WorkspaceV2MediaDrafts?.forget(account(),Number(id));if(Number(id)===state.conversationId){restoreSequence++;restoring=false;state.restored=[];persistenceNotice='';state.notice='';if(input())input().value='';render()}}
function captureSelection(){
 if(state.uploadKey||restoring||account()<=0||state.conversationId<=0)return null;
 return {actor:account(),conversationId:state.conversationId,rows:(attachmentDrafts.get(draftKey(state.conversationId))||[]).map(row=>({row,fields:Object.entries(row)}))};
}
function matchesSelection(snapshot){
 const rows=attachmentDrafts.get(draftKey(state.conversationId))||[];
 return !!snapshot&&snapshot.actor===account()&&snapshot.conversationId===state.conversationId&&!state.uploadKey&&!restoring&&rows.length===snapshot.rows.length&&!rows.some((row,i)=>row!==snapshot.rows[i].row||Object.entries(row).length!==snapshot.rows[i].fields.length||snapshot.rows[i].fields.some(([key,value])=>row[key]!==value));
}
function hasPendingCalculation(intentId){const all=window.WorkspaceV2MediaRecovery?.entries?.();return all===null||(all||[]).some(r=>r.actor===account()&&r.conversation_id===state.conversationId&&r.calculation_intent_id&&(!intentId||r.calculation_intent_id===intentId)&&['processing','unknown','not_found'].includes(r.state))}
async function bindCalculation(snapshot,intentId){
 if(!matchesSelection(snapshot)||!/^[a-f0-9]{32}$/.test(intentId)||!snapshot.rows.length||snapshot.rows.some(({row})=>row.status==='unknown'||row.recoveryId)||hasPendingCalculation())return false;
 const rows=snapshot.rows.map(({row})=>row),batch=window.WorkspaceV2MediaRecovery.newBatch(),target=state.conversationId,actor=account();
 rows.forEach((row,index)=>{row.calculationIntentId=intentId;row.calculationPartIndex=index;row.batchId=batch});captionSent.delete(draftKey(target));
 if(window.WorkspaceV2MediaDrafts&&!(await persist(rows,target,actor)))return false;
 return actor===account()&&target===state.conversationId&&rows.every((row,index)=>attachmentDrafts.get(draftKey(target))?.[index]===row);
}
async function unbindCalculation(intentId){
 if(state.uploadKey||restoring||hasPendingCalculation(intentId))return false;
 const target=state.conversationId,actor=account(),rows=attachmentDrafts.get(draftKey(target))||[];
 if(rows.some(row=>row.calculationIntentId===intentId&&row.status==='unknown'))return false;
 for(const row of rows)if(row.calculationIntentId===intentId){delete row.calculationIntentId;delete row.calculationPartIndex}
 return !window.WorkspaceV2MediaDrafts||!!(await persist(rows,target,actor));
}
function appendPrepared(files,snapshot,commitText){
 const rows=attachmentDrafts.get(draftKey(state.conversationId))||[];
 if(!matchesSelection(snapshot)||typeof commitText!=='function'||!Array.isArray(files)||!files.length||rows.length+files.length>MAX_FILES)return false;
 if(files.some(file=>!file||typeof file.name!=='string'||!Number.isSafeInteger(file.size)||file.size<=0))return false;
 // Both canonical owners commit synchronously, after all asynchronous reads.
 // The callback changes text only through Conversation.insertQuickReply.
 if(commitText()!==true)return false;
 save([...rows,...files.map(file=>({file,status:'ready',url:''}))]);state.notice='';render();return true;
}
window.WorkspaceV2Media={init,configure,hasFile,send,clear,preserveDraft,restoreDraft,resetDrafts,addFiles,settleRecovery,reconcileDraft,forgetDraft,captureSelection,matchesSelection,bindCalculation,unbindCalculation,hasPendingCalculation,appendPrepared,needsRestore:()=>!!window.WorkspaceV2MediaDrafts?.has?.(account(),state.conversationId)&&!attachmentDrafts.has(draftKey(state.conversationId)),isRestoring:()=>restoring};
})();
