(function(){
  const W=window.WorkspaceV2;
  if(!W)return;
  const {S,$}=W;
  let bound=false,view=null,flight=null,sequence=0;
  let button,panel,status,body,insert,retry,preparationSettings;
  let ready=null,watch=null,statusFlight=null,watchTimer=null,expiryTimer=null,notice,noticeLabel;
  let suggestion,suggestionText,suggestionLabel,suggestionAccept;
  let preparationNotice,preparationLabel,preparationRetry;
  let recommendationNotice,recommendationTitle,recommendationReason;
  let ghostAudit,ghostAuditExpiry;
  function assistantHost(){
    if(!manager2())return null;
    const head=document.querySelector('#conversationZone .conversationHead');
    if(!head)return null;
    let host=$('m2Assistant');
    if(!host){
      host=document.createElement('section');host.id='m2Assistant';host.className='m2Assistant';
      host.setAttribute('aria-label','Помощник менеджера');head.after(host);
    }
    const editor=$('m2ReplyEditor'),expanded=editor?.open?editor.querySelector('.m2ReplyEditorBody'):null;
    if(expanded&&host.parentElement!==expanded)expanded.insertBefore(host,expanded.firstChild);
    else if(!expanded&&host.parentElement!==head.parentElement)head.after(host);
    return host;
  }
  // The current Manager2 shell uses its one native composer; older shells keep the overlay.
  const editablePreview=()=>manager2()&&!!assistantHost();
  const automaticAttempts=new Map();
  let automaticIdentity='',unsupportedProjectKey='';
  const unsupportedProjectText='Для этого проекта AI-подсказки пока не подключены. Ваш текст и вложения сохранены.';
  let placeholder='',suggestionLargeFont=null,composing=false;
  const dismissedNotices=new Set(),manager2=()=>document.body.classList.contains('manager2');
  const visible=()=>document.visibilityState!=='hidden';
  const conversation=()=>window.WorkspaceV2Conversation;
  const context=()=>conversation()?.captureReplyContext();
  const latestMessageId=()=>Array.isArray(S.detail?.messages)?S.detail.messages.reduce((latest,message)=>{const id=Number(message.id);return Number.isSafeInteger(id)&&id>latest?id:latest},0):0;
  const messageState=ids=>JSON.stringify((S.detail?.messages||[]).filter(message=>!ids||ids.has(String(message.id))));
  const validDraftId=value=>typeof value==='string'&&/^[a-f0-9]{32}$/.test(value);
  function canCompose(){
    const form=$('composer'),reply=$('replyText'),c=S.detail?.conversation,issue=$('conversationLifecycleStatus');
    return !!form&&!!reply&&!form.hidden&&!form.classList.contains('hidden')&&!reply.disabled&&!S.authExpired&&!!S.manager?.id&&!!S.current&&Number(c?.id)===Number(S.current)&&c.status==='manager'&&Number(c.manager_id)===Number(S.manager.id)&&S.detail?.delivery_failure?.category!=='suspended'&&!(issue&&!issue.classList.contains('hidden'));
  }
  function supervisorRead(){const c=S.detail?.conversation;return !S.authExpired&&!!S.manager?.id&&Number(c?.id)===Number(S.current)&&S.detail?.delivery_failure?.category!=='suspended'&&((S.detail?.owner_read===true&&S.manager.role==='admin')||(S.detail?.supervisor_read===true&&c?.status==='manager'&&Number(c.manager_id)>0&&Number(c.manager_id)!==Number(S.manager.id)))}
  const canAnalyze=()=>canCompose()||supervisorRead();
  const ownerRead=()=>supervisorRead()&&S.detail?.owner_read===true&&S.manager?.role==='admin';
  const auditMode=()=>ownerRead()&&S.detail.conversation.project_key==='anytour';
  function canReadAudit(){
    const c=S.detail?.conversation,mobile=window.WorkspaceV2Mobile;
    return auditMode()&&Number(S.manager.is_active)===1&&S.detail.supervisor_read===true&&!S.logoutPending
      &&Array.isArray(S.manager.projects)&&S.manager.projects.some(project=>project?.project_key==='anytour')
      &&(c.status==='manager'&&Number(c.manager_id)>0&&Number(c.manager_id)!==Number(S.manager.id)
        ||c.status==='waiting_manager'&&c.manager_id===null)
      &&conversation()?.hasReadAccess()&&conversation().canNavigateMessages()&&visible()
      &&(!mobile?.isMobile()||mobile.getScreen()==='conversation')
      &&window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()!==false;
  }
  function clearGhostAudit(){
    window.clearTimeout?.(ghostAuditExpiry);ghostAuditExpiry=null;
    if(ghostAudit){ghostAudit.remove();ghostAudit=null}
  }
  function showGhostAudit(item,saved){
    const expires=Math.min(timeValue(item?.expires_at),watch?.until||0);
    if(!canReadAudit()||item?.state!=='ready'||item.latest_message_id!==saved.latest
      ||typeof item.draft!=='string'||!item.draft.trim()||expires<=Date.now()){clearGhostAudit();return}
    const host=assistantHost();
    if(!host){clearGhostAudit();return}
    if(!ghostAudit){
      ghostAudit=document.createElement('section');ghostAudit.className='m2GhostAudit aiDraftSuggestion';
      const label=document.createElement('strong');label.className='aiSuggestionHead';label.textContent='Подсказка менеджеру · Только просмотр';
      const text=document.createElement('div');text.className='aiSuggestionText';
      ghostAudit.appendChild(label);ghostAudit.appendChild(text);host.appendChild(ghostAudit);
    }
    const text=ghostAudit.lastElementChild;
    if(text.textContent!==item.draft)text.textContent=item.draft;
    window.clearTimeout?.(ghostAuditExpiry);
    ghostAuditExpiry=window.setTimeout(clearGhostAudit,Math.min(expires-Date.now(),2147483647));
  }
  function sameContext(saved){
    const current=context();
    return !!saved&&!!current&&Object.keys(current).every(key=>current[key]===saved[key]);
  }
  const ownerBinding=()=>JSON.stringify([S.detail?.conversation?.manager_id,S.detail?.conversation?.status,S.detail?.conversation?.project_key,S.detail?.conversation?.source_id,S.detail?.supervisor_read,S.detail?.owner_read,S.manager?.role]);
  const capabilityKey=()=>JSON.stringify([S.manager?.id,S.authGeneration,!!S.authExpired,S.current,ownerBinding()]);
  const projectUnsupported=()=>unsupportedProjectKey!==''&&unsupportedProjectKey===capabilityKey();
  const unsupportedResult=result=>result?.error==='project_not_supported';
  function markProjectUnsupported(saved){
    if(!currentSnapshot(saved))return;
    unsupportedProjectKey=capabilityKey();
    if(watch){watch.blocked=true;watch.refreshStatus=false;window.clearTimeout?.(watch.deadlineTimer);watch.deadlineTimer=null}
    abortStatusRead();clearReady();
    if(view){view.result=null;delete view.waitingUntil;delete view.retryAction;clearBody();status.textContent=unsupportedProjectText}
    if(retry)retry.hidden=true;
    renderButton();
  }
  function snapshot(){const ids=new Set((S.detail?.messages||[]).map(message=>String(message.id)));return {context:context(),latest:latestMessageId(),messageIds:ids,messages:messageState(ids),owner:ownerBinding()}}
  function currentSnapshot(saved){return canAnalyze()&&sameContext(saved?.context)&&saved.latest===latestMessageId()&&saved.messages===messageState(saved.messageIds)&&saved.owner===ownerBinding()}
  function timeValue(value){const parsed=window.ManagerTime?.parse?.(value)||new Date(String(value||'').replace(' ','T')+(/(?:Z|[+-]\d{2}:?\d{2})$/.test(String(value||''))?'':'Z'));return Number.isNaN(parsed.getTime())?0:parsed.getTime()}
  function timeLabel(value){return window.ManagerTime?.format?window.ManagerTime.format(value)+' '+window.ManagerTime.label:''}
  function hideNotice(hidden){if(notice&&notice.hidden!==hidden)notice.hidden=hidden}
  function clearReady(){conversation()?.discardAiPreview?.();ready=null;window.clearTimeout?.(expiryTimer);expiryTimer=null;hideNotice(true);syncSuggestion();syncRecommendation()}
  function noticeKey(){return ready?JSON.stringify([S.manager?.id,S.current,ownerBinding(),ready.latest_message_id,ready.revision,ready.prepared_at]):''}
  function syncAutomaticDraft(){
    if(!editablePreview())return;
    const key=noticeKey(),preview=conversation()?.aiDraftPreview?.();
    const eligible=visible()&&canCompose()&&preparationPermission().allowed&&!!ready&&ready.preparation_source!=='manager2_automatic'&&(ready.kind==='prepared'||ready.kind==='generated')&&ready.expires>Date.now()&&currentSnapshot(ready.snapshot)&&hasReadyProposal(ready,ready.snapshot)&&ready.should_draft&&!dismissedNotices.has(key)&&window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()!==false;
    if(preview&&(!eligible||preview.key!==key)){const reading=readerPosition();conversation().discardAiPreview();restoreReader(reading)}
    if(eligible&&!flight&&!composing&&$('replyText').value===''){const reading=readerPosition();conversation().previewAiDraft?.(ready.draft,ready.snapshot.context,key,ready.draft_id);restoreReader(reading)}
    if(view?.result){
      const inComposer=!!conversation()?.aiDraftPreview?.();
      if(view.previewInComposer!==inComposer)renderResult(view.result);
      if(view.result.should_draft&&canCompose()&&insert.hidden!==inComposer)insert.hidden=inComposer;
    }
  }
  function dismissNotice(){dismissedNotices.add(noticeKey());if(dismissedNotices.size>100)dismissedNotices.delete(dismissedNotices.values().next().value);hideNotice(true);syncSuggestion()}
  function suggestionAvailable(){
    return !!suggestion&&manager2()&&visible()&&!!ready&&ready.expires>Date.now()&&currentSnapshot(ready.snapshot)&&validResult(ready,ready.snapshot)&&ready.should_draft&&panel.hidden&&!flight&&!dismissedNotices.has(noticeKey())&&window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()!==false&&(ownerRead()||canCompose()&&$('replyText').value==='');
  }
  function syncSuggestion(){
    syncAutomaticDraft();
    if(!suggestion)return;
    const shown=!editablePreview()&&suggestionAvailable(),readonly=ownerRead(),reply=$('replyText'),form=$('composer'),hosted=assistantHost(),ghost=shown&&!readonly&&!hosted;
    let layoutChanged=suggestion.hidden===shown;
    const largeFont=document.body.classList.contains('pwLargeFont');
    if(suggestionLargeFont!==largeFont){suggestionLargeFont=largeFont;if(ghost)layoutChanged=true}
    if(layoutChanged)suggestion.hidden=!shown;
    if(form.classList.contains('aiGhostVisible')!==ghost){form.classList.toggle('aiGhostVisible',ghost);layoutChanged=true}
    const hint=ghost?'':placeholder;
    if(reply.getAttribute('placeholder')!==hint)reply.setAttribute('placeholder',hint);
    if(!shown){
      if(suggestionText.textContent){suggestionText.textContent='';layoutChanged=true}
      if(layoutChanged)window.WorkspaceV2ReplyEditor?.resize?.();
      return;
    }
    const host=hosted||(readonly?$('conversationZone'):reply.parentElement),before=hosted?panel:(readonly?$('composerLocked'):reply);
    if(host&&suggestion.parentElement!==host){host.insertBefore(suggestion,before);layoutChanged=true}
    suggestion.classList.toggle('aiSuggestionReadonly',readonly);
    suggestion.classList.toggle('aiSuggestionGhost',ghost);
    if(suggestionText.textContent!==ready.draft){suggestionText.textContent=ready.draft;layoutChanged=true}
    const label=readonly?'Готовый ответ туристу · Только просмотр · '+(S.detail?.conversation?.manager_name||'Без назначения'):'Готовый ответ туристу';
    if(suggestionLabel.textContent!==label)suggestionLabel.textContent=label;
    suggestionAccept.hidden=readonly;suggestionAccept.disabled=readonly;
    if(layoutChanged)window.WorkspaceV2ReplyEditor?.resize?.();
  }
  function syncPreferences(){
    window.WorkspaceV2ReplyEditor?.syncGhost?.();
    syncSuggestion();
    syncPreparation();
    syncRecommendation();
    if(!notice)return;
    hideNotice(editablePreview()||!canCompose()||!manager2()||!visible()||!ready||ready.kind!=='prepared'||ready.expires<=Date.now()||!ready.should_draft||!currentSnapshot(ready.snapshot)||!panel.hidden||suggestion&&!suggestion.hidden||dismissedNotices.has(noticeKey())||window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()===false);
  }
  function hasReadyProposal(result,saved){
    return validResult(result,saved)&&typeof result.next_action==='string'&&typeof result.reason==='string'&&Array.isArray(result.checks);
  }
  function syncRecommendation(){
    if(!recommendationNotice)return;
    const shown=!editablePreview()&&manager2()&&visible()&&!!ready&&ready.expires>Date.now()&&currentSnapshot(ready.snapshot)&&hasReadyProposal(ready,ready.snapshot)&&ready.should_draft===false&&panel.hidden&&!flight&&window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()!==false&&(ownerRead()||canCompose());
    let changed=recommendationNotice.hidden===shown;
    if(changed)recommendationNotice.hidden=!shown;
    if(!shown){
      if(recommendationTitle.textContent||recommendationReason.textContent){recommendationTitle.textContent='';recommendationReason.textContent='';changed=true}
      if(changed)window.WorkspaceV2ReplyEditor?.resize?.();
      return;
    }
    const readonly=ownerRead(),hosted=assistantHost(),host=hosted||(readonly?$('conversationZone'):$('composer'));
    const before=hosted?panel:readonly?$('composerLocked'):[...host.children].find(node=>node.classList.contains('composerSurface')||node.classList.contains('composerMain'))||host.firstChild;
    if(recommendationNotice.parentElement!==host){host.insertBefore(recommendationNotice,before);changed=true}
    recommendationNotice.classList.toggle('aiRecommendationReadonly',readonly);
    const title=ready.next_action==='no_contact'?'Сейчас отвечать не нужно':'Готового ответа пока нет · Проверки менеджеру';
    if(recommendationTitle.textContent!==title){recommendationTitle.textContent=title;changed=true}
    if(recommendationReason.textContent!==ready.reason){recommendationReason.textContent=ready.reason;changed=true}
    if(changed)window.WorkspaceV2ReplyEditor?.resize?.();
  }
  function preparationPermission(){return window.WorkspaceV2PersonalWorkspace?.preparationPermission?.()||{allowed:true,token:'legacy',until:null}}
  function automaticEligible(saved){
    return !!saved&&!projectUnsupported()&&watch===saved&&preparationPermission().allowed&&saved.policyToken===preparationPermission().token&&currentSnapshot(saved.snapshot)&&visible()&&window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()!==false&&(ownerRead()||canCompose()&&$('replyText').value==='');
  }
  function syncAutomaticIdentity(){
    const identity=JSON.stringify([S.manager?.id,S.authGeneration,!!S.authExpired]);
    if(identity!==automaticIdentity){automaticAttempts.clear();automaticIdentity=identity}
  }
  function automaticKey(saved){
    const {conversationId,managerId,authGeneration}=saved.snapshot.context;
    return JSON.stringify([conversationId,managerId,authGeneration,saved.snapshot.latest,saved.snapshot.owner,saved.snapshot.messages,saved.policyToken]);
  }
  function syncPreparation(){
    if(!preparationNotice)return;
    const saved=watch,attempt=saved?.automatic,late=!!saved&&Date.now()>=saved.until;
    const shown=!!attempt&&attempt.phase!=='complete'&&attempt.phase!=='unavailable'&&automaticEligible(saved)&&(editablePreview()?!panel.hidden:panel.hidden)&&!flight&&!(ready&&currentSnapshot(ready.snapshot));
    let changed=preparationNotice.hidden===shown;
    if(changed)preparationNotice.hidden=!shown;
    if(!shown){if(changed)window.WorkspaceV2ReplyEditor?.resize?.();return}
    const readonly=ownerRead(),hosted=assistantHost(),host=hosted||(readonly?$('conversationZone'):$('composer'));
    const before=editablePreview()?body:hosted?panel:readonly?$('composerLocked'):[...host.children].find(node=>node.classList.contains('composerSurface')||node.classList.contains('composerMain'))||host.firstChild;
    const target=editablePreview()?panel:host;
    if(preparationNotice.parentElement!==target){target.insertBefore(preparationNotice,before);changed=true}
    preparationNotice.classList.toggle('aiPreparationReadonly',readonly);
    const failed=attempt.phase==='failed',text=failed?(attempt.error==='preparation_queue_full'?'Очередь AI-подсказок занята. Попробуйте подготовить позже.':'Автоматическая подготовка AI-подсказки временно недоступна.'):late?'Подготовка AI-подсказки задерживается.':'AI готовит подсказку автоматически…';
    if(preparationLabel.textContent!==text){preparationLabel.textContent=text;changed=true}
    const retry=failed||late;
    if(preparationRetry.hidden===retry){preparationRetry.hidden=!retry;changed=true}
    if(preparationRetry.disabled!==!!statusFlight)preparationRetry.disabled=!!statusFlight;
    if(changed)window.WorkspaceV2ReplyEditor?.resize?.();
  }
  function retryAutomatic(){
    const saved=watch;
    if(!automaticEligible(saved)||flight||statusFlight)return;
    const permission=preparationPermission();
    automaticAttempts.delete(automaticKey(saved));saved.automatic=null;saved.until=Math.min(Date.now()+600000,permission.until||Infinity);
    window.clearTimeout?.(saved.deadlineTimer);saved.deadlineTimer=null;
    void readStatus(saved);
  }
  async function ensureAutomatic(saved,current,isCurrent){
    if(!automaticEligible(saved))return;
    const key=automaticKey(saved),previous=automaticAttempts.get(key);
    if(previous&&Date.now()<previous.until){
      saved.automatic=previous;saved.until=Math.min(saved.until,previous.until);
      if(!saved.deadlineTimer)saved.deadlineTimer=window.setTimeout?.(()=>{if(watch===saved)syncPreparation()},Math.max(1,saved.until-Date.now()));
      syncPreparation();return;
    }
    const attempt={phase:'ensuring',until:Date.now()+600000,quickUntil:Date.now()+15000};
    automaticAttempts.set(key,attempt);saved.automatic=attempt;
    while(automaticAttempts.size>32)automaticAttempts.delete(automaticAttempts.keys().next().value);
    if(!saved.deadlineTimer)saved.deadlineTimer=window.setTimeout?.(()=>{if(watch===saved)syncPreparation()},Math.max(1,saved.until-Date.now()));
    syncPreparation();
    try{
      const result=await W.request('ai-draft.php','ensure_prepared',{conversation_id:saved.snapshot.context.conversationId,latest_message_id:saved.snapshot.latest},{signal:current.controller?.signal,isCurrent});
      if(!isCurrent())return;
      if(unsupportedResult(result)){markProjectUnsupported(saved.snapshot);return}
      if(result?.preparation_policy?.allowed===false){saved.blocked=true;if(ready?.kind!=='generated')clearReady();return}
      if(denyPreparedAccess(result,saved))return;
      // The server acknowledges the request even when there is no eligible job.
      if(result?.ok===true&&result.preparation_state==='unavailable'){
        attempt.phase='unavailable';
      }else if(result?.ok===true&&(result.requested===true||result.queued===true)){
        attempt.phase='pending';saved.refreshStatus=result.preparation_state==='ready';
      }else{attempt.phase='failed';attempt.error=result?.error||'preparation_unavailable'}
    }catch(error){if(isCurrent()){attempt.phase='failed';attempt.error='preparation_unavailable'}}
    finally{
      // An aborted observer may have missed the enqueue receipt. A later visible
      // read can repeat the idempotent ensure; it never invokes a model here.
      if(attempt.phase==='ensuring'&&automaticAttempts.get(key)===attempt)automaticAttempts.delete(key);
      if(isCurrent())syncPreparation();
    }
  }
  function renderButton(){
    if(!bound||!manager2())return;
    let state='idle',label='Помощник',hint='Запрос туриста, текст ответа и проверки менеджеру.';
    if(projectUnsupported()){state='unavailable';hint=unsupportedProjectText}
    else if(ready&&currentSnapshot(ready.snapshot)&&ready.expires>Date.now()){
      state=ready.kind;label=ready.should_draft?'Помощник — Ответ готов':'Помощник — Нужна проверка';
      hint=(state==='prepared'?'Подготовлен автоматически':'Сформирован по нажатию')+(timeLabel(ready.prepared_at)?': '+timeLabel(ready.prepared_at):'')+'. Нажмите, чтобы проверить '+(ready.should_draft?'черновик.':'рекомендации.');
    }else if(view?.stale){state='stale';label='Помощник — Обновить';hint='Переписка изменилась. Прежний черновик нужно обновить.'}
    if(flight){state='loading';label=flight.action==='generate'?'Помощник — Готовим ответ':'Помощник — Проверяем';hint=flight.action==='generate'?'Готовим новый вариант по вашему нажатию.':'Проверяем готовый ответ и актуальность переписки.'}
    if(editablePreview()){
      label='AI';
      if(!projectUnsupported()&&!ready&&!flight&&watch?.automatic&&watch.automatic.phase!=='unavailable'){
        const attempt=watch.automatic;state=attempt.phase==='failed'?'error':'loading';
        hint=attempt.phase==='failed'?'Автоподготовка недоступна. Ответ можно подготовить вручную кнопкой AI.':Date.now()>=watch.until?'Подготовка ответа задерживается.':'Ответ готовится автоматически.';
      }
    }
    if(button.textContent!==label)button.textContent=label;
    button.dataset.aiState=state;button.title=hint;button.setAttribute('aria-label',label+'. '+hint);syncPreferences();
  }
  // Two attempts can finish within the same SQL second on one revision.
  // Legacy sources may omit both the attempt and the default source name.
  const passiveAttempts=new WeakMap();
  function validAttempt(item){
    return item.prepared_version===undefined||typeof item.prepared_version==='string'&&/^[a-f0-9]{64}$/.test(item.prepared_version);
  }
  function samePrepared(a,b){
    return a.revision===b.revision&&a.prepared_at===b.prepared_at&&a.should_draft===b.should_draft
      &&(a.preparation_source??'chatgpt_assistant')===(b.preparation_source??'chatgpt_assistant')
      &&a.prepared_version===b.prepared_version&&validAttempt(a);
  }
  // A failed read cannot revoke an unexpired passive preview.
  function preparedRejected(result){
    return result?.ok===true&&result.prepared===false||result?.http_status===409&&result.error==='context_stale';
  }
  function passiveAttempt(){
    return passiveAttempts.get(S.detail?.draft_suggestion)||passiveAttempts.get(ready?.draft_suggestion)||passiveAttempts.get(view?.result?.draft_suggestion);
  }
  function denyPreparedAccess(result,saved){
    if(![403,404].includes(result?.http_status))return false;
    const revoked=result.http_status===403&&['forbidden','reply_not_allowed'].includes(result.error)
      ||result.http_status===404&&result.error==='not_found';
    // A missing route is not a decision about the conversation. The shared
    // request handler owns CSRF recovery and invalidates the old snapshot.
    if(passiveAttempt()){
      if(!revoked)return false;
      withdrawPassiveAttempt();
      saved??=watch;
    }
    if(saved){saved.blocked=true;clearReady()}
    resetSession({keepReady:!!saved});return true;
  }
  function withdrawPassiveAttempt(result){
    // Never withdraw a newer detail or a bound status. Those own different
    // objects, even when the question and displayed wording have not changed.
    const prior=passiveAttempts.get(S.detail?.draft_suggestion),rejected=!result||preparedRejected(result);
    if(prior&&(rejected||!samePrepared(prior,result)))S.detail.draft_suggestion=null;
    if(view?.result?.prepared===true&&(rejected?passiveAttempts.has(view.result.draft_suggestion):!samePrepared(view.result,result))){
      view.result=null;view.waitingPreparation=true;clearBody();
      status.textContent=rejected?'Готовый ответ больше недоступен.':'Готовый ответ изменился. Проверьте новый вариант.';
    }
  }
  function rememberReady(result,saved,kind){
    if(!manager2()||!currentSnapshot(saved))return;
    const expires=kind==='prepared'?timeValue(result.expires_at):Date.now()+600000;
    if(!expires||expires<=Date.now())return;
    // A metadata poll must not erase the already read private text for this exact proposal.
    const previous=ready?.kind===kind&&samePrepared(ready,result)?ready:null;
    if(kind==='prepared'&&!previous)withdrawPassiveAttempt(result);
    window.clearTimeout?.(expiryTimer);expiryTimer=null;
    ready={...previous,...result,snapshot:saved,kind,expires,prepared_at:result.prepared_at||new Date().toISOString()};
    if(kind==='prepared'&&view&&!view.stale&&hasReadyProposal(ready,saved)&&currentSnapshot(view.snapshot)
      &&(view.waitingPreparation||editablePreview()&&view.result?.prepared===true)){
      const joined=view.waitingPreparation===true;
      view.snapshot=saved;view.result=ready;
      if(joined){delete view.waitingUntil;delete view.waitingPreparation;delete view.retryAction}
      renderResult(ready);
      if(joined)setBusy(!!flight);
    }
    const captured=ready;
    expiryTimer=window.setTimeout?.(()=>{if(ready!==captured)return;clearReady();if(view?.result?.prepared===true){view.result=null;clearBody();status.textContent='Срок хранения готового ответа истёк. Проверьте наличие нового ответа.'}renderButton()},Math.min(expires-Date.now(),2147483647));
    renderButton();
  }
  function abortStatusRead(){const previous=statusFlight;statusFlight=null;previous?.controller?.abort();window.clearTimeout?.(watchTimer);watchTimer=null}
  function stopWatching({keepManual=false}={}){syncAutomaticIdentity();abortStatusRead();clearGhostAudit();window.clearTimeout?.(watch?.deadlineTimer);watch=null;if(!keepManual||ready?.kind!=='generated')clearReady();syncPreparation()}
  function needsQuickStatus(saved){
    // The reply editor already checks a fresh Ghost with bounded lightweight reads.
    // Keep the normal readiness cycle for recommendations and later changes.
    return !S.detail?.ghost_pending&&!S.detail?.draft_suggestion&&automaticEligible(saved);
  }
  function scheduleStatus(saved=watch){
    const waiting=view;
    if(waiting?.waitingUntil>Date.now()&&visible()&&!panel.hidden&&!flight&&currentSnapshot(waiting.snapshot)){
      // Check the existing job promptly while the manager is looking at it.
      // Use the same read-only request as the panel's manual readiness check.
      window.clearTimeout?.(watchTimer);
      watchTimer=window.setTimeout?.(()=>{watchTimer=null;void loadProposal('prepared',false,waiting)},1500);
      return;
    }
    if(!saved)return;
    if(watch!==saved||saved.blocked||!preparationPermission().allowed||saved.policyToken!==preparationPermission().token||!visible()||!currentSnapshot(saved.snapshot)||Date.now()>=saved.until)return;
    const recentRequest=saved.automatic?.phase==='pending'&&Date.now()<saved.automatic.quickUntil&&needsQuickStatus(saved);
    // Audit gets no pending flag. Recheck only an explicit empty response for
    // this visible snapshot, without starting or extending a generation job.
    const quickAudit=saved.audit&&Date.now()<saved.auditQuickUntil;
    window.clearTimeout?.(watchTimer);watchTimer=window.setTimeout?.(()=>{
      watchTimer=null;
      if(recentRequest&&Date.now()<saved.until&&!needsQuickStatus(saved)){scheduleStatus(saved);return}
      void readStatus(saved);
    },Math.max(1,Math.min((recentRequest||quickAudit)?1000:15000,saved.until-Date.now())));
  }
  async function readStatus(saved,rechecking=false){
    if(saved.audit&&!canReadAudit()){if(watch===saved)stopWatching();return}
    if(!preparationPermission().allowed||saved.policyToken!==preparationPermission().token){if(watch===saved)sync();return}
    if(watch===saved&&Date.now()>=saved.until){syncPreparation();return}
    if(watch!==saved||saved.blocked||!visible()||!currentSnapshot(saved.snapshot)||Date.now()>=saved.until||statusFlight)return;
    if(flight){scheduleStatus(saved);return}
    const current={controller:typeof AbortController==='function'?new AbortController():null};statusFlight=current;
    const isCurrent=()=>watch===saved&&statusFlight===current&&preparationPermission().allowed&&saved.policyToken===preparationPermission().token&&visible()&&currentSnapshot(saved.snapshot)&&(!saved.audit||(Date.now()<saved.until&&canReadAudit()));
    const quickUntil=saved.auditQuickUntil;
    // The passive preview has no question binding. It may fill an empty
    // screen, but must never race a bound probe or replace a newer detail.
    let detail=S.detail;
    const trip=window.WorkspaceV2ReplyEditor?.tripRevision;
    const acceptsPassiveGhost=()=>S.detail===detail&&trip===window.WorkspaceV2ReplyEditor?.tripRevision
      &&detail.ghost_binding===undefined&&!detail.draft_suggestion?.ghost_version;
    // Both polls run every 15 seconds. If an empty transcript wins the
    // race, verify the attempt once on that screen. Never carry text over.
    const empty=d=>d.ghost_pending===false&&d.ghost_binding===undefined&&!d.draft_suggestion;
    const crossedEmpty=()=>!rechecking&&detail!==S.detail&&empty(detail)&&empty(S.detail)
      &&trip===window.WorkspaceV2ReplyEditor?.tripRevision&&canCompose()
      &&detail.conversation.channel===S.detail.conversation.channel;
    saved.auditQuickUntil=0;
    try{
      const result=await W.request('ai-draft.php','prepared_status',{conversation_id:saved.snapshot.context.conversationId,latest_message_id:saved.snapshot.latest,...(saved.audit?{ghost_audit:true}:{})},{signal:current.controller?.signal,isCurrent});
      if(!isCurrent())return;
      // Never bind a foreign Ghost to the composer's ready/feedback state,
      // even if an older server ignores the opt-in and returns ordinary status.
      if(saved.audit){
        if([403,404].includes(result?.http_status))saved.blocked=true;
        if(result?.ok===true&&result.ghost_audit===null&&!saved.blocked)saved.auditQuickUntil=quickUntil;
        showGhostAudit(result?.ok===true?result.ghost_audit:null,saved.snapshot);return;
      }
      if(unsupportedResult(result)){markProjectUnsupported(saved.snapshot);return}
      if(denyPreparedAccess(result,saved))return;
      if(result?.ok===true&&result.prepared===true&&typeof result.should_draft==='boolean'&&typeof result.revision==='string'&&result.revision&&result.latest_message_id===saved.snapshot.latest){
        if(saved.automatic)saved.automatic.phase='complete';
        if(ready?.kind!=='generated'){
          if(!validAttempt(result)||!(timeValue(result.expires_at)>Date.now())){
            withdrawPassiveAttempt(result);clearReady();renderButton();return;
          }
          const nativeGhost=result.preparation_source==='manager2_automatic'&&result.should_draft;
          // The panel can still hold this attempt after an empty transcript
          // removed it from the editor. Verify on that screen with a fresh
          // preview. Never restore cached text or repeat the metadata read.
          const prior=nativeGhost&&passiveAttempts.get(ready?.draft_suggestion);
          // A replacement can arrive while the transcript drops the old
          // attempt. Fetch its own preview on the new screen in this poll.
          const refresh=prior?.prepared_version&&result.prepared_version
            &&prior.trip===trip&&trip===window.WorkspaceV2ReplyEditor?.tripRevision
            &&prior.channel===S.detail.conversation.channel&&canCompose()&&empty(S.detail)
            &&(empty(detail)||detail.draft_suggestion===ready.draft_suggestion);
          const verify=refresh&&samePrepared(prior,result);
          if(refresh)detail=S.detail;
          else if(nativeGhost&&crossedEmpty()){current.crossed=true;return}
          rememberReady(result,saved.snapshot,'prepared');
          // Escape dismisses only this exact version. An open panel still
          // needs its full check, even if the editor won't display it.
          const dismissed=verify&&panel.hidden&&window.WorkspaceV2ReplyEditor?.isGhostDismissed?.(ready?.draft_suggestion);
          if(((verify&&!dismissed)||!hasReadyProposal(ready,saved.snapshot))&&(!nativeGhost||acceptsPassiveGhost())){
            // Passive full-text reads never generate, register use or move focus.
            const proposal=await W.request('ai-draft.php','prepared_preview',{conversation_id:saved.snapshot.context.conversationId,latest_message_id:saved.snapshot.latest},{signal:current.controller?.signal,isCurrent});
            if(!isCurrent())return;
            if(unsupportedResult(proposal)){markProjectUnsupported(saved.snapshot);return}
            if(denyPreparedAccess(proposal,saved))return;
            if((!result.preparation_policy||proposal.preparation_policy?.allowed===true&&proposal.preparation_policy.binding===result.preparation_policy.binding)&&hasReadyProposal(proposal,saved.snapshot)&&proposal.prepared===true&&samePrepared(proposal,result)
                &&timeValue(proposal.expires_at)>Date.now()&&timeValue(result.expires_at)>Date.now()){
              if(nativeGhost&&proposal.draft_suggestion?.latest_message_id===saved.snapshot.latest&&crossedEmpty()){current.crossed=true;return}
              if(!(nativeGhost||proposal.draft_suggestion)||acceptsPassiveGhost()){
                if(proposal.draft_suggestion?.latest_message_id===saved.snapshot.latest
                    &&canCompose()&&!detail.owner_read&&!detail.supervisor_read){
                  detail.draft_suggestion=proposal.draft_suggestion;
                  passiveAttempts.set(detail.draft_suggestion,{...result,policyToken:saved.policyToken,trip,channel:detail.conversation.channel});
                  // Arrival is independent of typing. Only the editor can
                  // report an impression, or attach a receipt to a real read.
                  window.WorkspaceV2ReplyEditor?.receiveGhostDetail?.(detail,'preview',trip);
                }
                rememberReady(proposal,saved.snapshot,'prepared');
              }
            }else if(!verify||proposal?.ok===true||preparedRejected(proposal)){
              const replaced=proposal?.prepared===true&&proposal.prepared_version&&validAttempt(proposal)
                &&proposal.prepared_version!==result.prepared_version;
              if(verify&&(preparedRejected(proposal)||replaced))withdrawPassiveAttempt(proposal);
              clearReady();
            }
          }
        }
      }else if(preparedRejected(result)){
        withdrawPassiveAttempt(result);
        if(ready?.kind!=='generated'){
          clearReady();
          if(!rechecking&&result.ok===true&&result.prepared===false&&result.automatic_preparation===true)await ensureAutomatic(saved,current,isCurrent);
        }
      }else if(ready?.kind!=='generated'&&!passiveAttempts.has(ready?.draft_suggestion))clearReady();
      renderButton();
    }catch(error){
      if(isCurrent()&&saved.audit)clearGhostAudit();
      else if(isCurrent()&&ready?.kind!=='generated'&&!passiveAttempts.has(ready?.draft_suggestion)){clearReady();renderButton()}
    }finally{
      if(statusFlight===current){
        statusFlight=null;syncPreparation();
        if(current.crossed)void readStatus(saved,true);
        else if(saved.refreshStatus){saved.refreshStatus=false;void readStatus(saved)}
        else scheduleStatus(saved);
      }
    }
  }
  function syncWatch(recheckPrepared){
    syncAutomaticIdentity();
    // A server predating the new preference does not advertise readiness support.
    if(!manager2()||!(canCompose()||ownerRead())||!visible()||window.WorkspaceV2PersonalWorkspace?.supportsAiReadiness?.()===false){stopWatching();return}
    if(window.WorkspaceV2Mobile?.isMobile()&&window.WorkspaceV2Mobile.getScreen()!=='conversation'){stopWatching({keepManual:true});return}
    const permission=preparationPermission(),audit=auditMode();
    if(audit&&!canReadAudit()){stopWatching();return}
    if(projectUnsupported())return;
    // A later enabled rule can follow a pause while the tab was hidden.
    // Never carry a passive answer across that change, even on a failed poll.
    const prior=passiveAttempt();
    if(prior&&(!permission.allowed||prior.policyToken!==permission.token))withdrawPassiveAttempt();
    if(!permission.allowed){stopWatching({keepManual:true});return}
    if(watch&&watch.audit===audit&&watch.policyToken===permission.token&&currentSnapshot(watch.snapshot))return;
    stopWatching({keepManual:true});watch={snapshot:snapshot(),audit,auditQuickUntil:audit?Date.now()+15000:0,policyToken:permission.token,until:Math.min(Date.now()+600000,permission.until||Infinity)};void readStatus(watch,recheckPrepared);
  }
  function selection(){const reply=$('replyText');return {start:reply.selectionStart,end:reply.selectionEnd,direction:reply.selectionDirection,top:reply.scrollTop,left:reply.scrollLeft}}
  function restoreSelection(saved){
    const reply=$('replyText');if(!saved||!canCompose())return;
    reply.focus({preventScroll:true});reply.setSelectionRange(saved.start,saved.end,saved.direction);reply.scrollTop=saved.top;reply.scrollLeft=saved.left;
  }
  function rememberSelection(){if(view)view.selection=selection()}
  const readerPosition=()=>manager2()?window.WorkspaceV2Jump?.capture?.():null;
  function restoreReader(position){if(position)window.WorkspaceV2Jump?.restore?.(position,{preserveScroll:true})}
  function positionPanel(reveal=false){
    if(!view||panel.hidden)return;
    if(supervisorRead())return;
    const rect=$('composer').getBoundingClientRect?.();if(!rect)return;
    const top=window.visualViewport?.offsetTop||0;
    panel.style.setProperty('--ai-draft-room',Math.max(0,rect.top-top-8)+'px');
  }
  function setBusy(value){
    panel.setAttribute('aria-busy',String(value));
    insert.disabled=value||!view?.result?.should_draft||!canCompose();retry.disabled=value;
    retry.hidden=view?.retryAction==='validate'||projectUnsupported();
    insert.textContent=view?.retryAction==='validate'?'Повторить вставку':'Добавить в ответ';
    const disabled=!canAnalyze()||value;if(button.disabled!==disabled)button.disabled=disabled;
    renderButton();
  }
  function clearBody(){body.replaceChildren();insert.hidden=true;insert.disabled=true}
  function abortFlight(){sequence++;const previous=flight;flight=null;previous?.controller?.abort()}
  function resetSession({keepReady=false}={}){
    const reading=bound&&!panel.hidden?readerPosition():null;
    abortFlight();view=null;
    if(!keepReady)stopWatching();
    if(!bound)return;
    panel.hidden=true;status.textContent='';clearBody();button.setAttribute('aria-expanded','false');setBusy(false);positionPanel();restoreReader(reading);
  }
  function close(restoreFocus=true){
    const previous=view,mayFocus=previous&&sameContext(previous.snapshot.context)&&canCompose();
    resetSession({keepReady:true});if(restoreFocus&&mayFocus)restoreSelection(previous.selection);
  }
  function stale(){
    if(!view||view.stale)return;
    abortFlight();view.stale=true;view.result=null;delete view.retryAction;delete view.waitingUntil;delete view.waitingPreparation;clearBody();
    clearReady();
    retry.textContent='Подготовить новый ответ';
    status.textContent='Переписка изменилась. Сформируйте ответ заново.';setBusy(false);
  }
  function sync({recheckPrepared=false}={}){
    if(!bound)return;
    const supervised=supervisorRead(),host=editablePreview()?(supervised?$('conversationZone'):$('composer')):assistantHost()||(supervised?$('conversationZone'):$('composer'));
    if(host&&panel.parentElement!==host)host.appendChild(panel);
    if(host?.id==='m2Assistant')for(const item of [notice,preparationNotice]){
      if(item&&item.parentElement!==host)host.insertBefore(item,panel);
    }
    panel.classList.toggle('aiDraftSupervisor',supervised);
    $('conversationZone')?.classList.toggle('aiDraftSupervisorHost',supervised);
    if(view&&(!canAnalyze()||!sameContext(view.snapshot.context))){resetSession();return}
    if(view&&!currentSnapshot(view.snapshot))stale();
    const disabled=!canAnalyze()||!!flight;if(button.disabled!==disabled)button.disabled=disabled;
    if(preparationSettings){if(editablePreview())window.Manager2Presentation?.registerConversationTool?.(preparationSettings);const c=S.detail?.conversation;const hidden=!!$('m2ReplyEditor')?.open||!(Number(c?.id)===Number(S.current)&&(Number(c.manager_id)===Number(S.manager?.id)&&c.status==='manager'||ownerRead()&&Number(c.manager_id||0)===0));if(preparationSettings.hidden!==hidden)preparationSettings.hidden=hidden;}
    syncWatch(recheckPrepared);renderButton();
    positionPanel();
  }
  function addText(tag,className,text){
    const node=document.createElement(tag);node.className=className;node.textContent=text;body.appendChild(node);return node;
  }
  function readable(value){
    if(typeof value==='string')return value;
    if(value&&typeof value==='object')return String(value.text||value.message||value.label||'');
    return '';
  }
  function renderResult(result){
    if(view){
      view.previewInComposer=!!conversation()?.aiDraftPreview?.();
      // Composer-driven rerenders must keep the generated result's original TTL.
      if(result.prepared!==true&&!Object.hasOwn(view,'promiseExpires'))view.promiseExpires=Object.hasOwn(result,'expires')?result.expires:Date.now()+600000;
    }
    clearBody();
    const actions={clarify:'Уточнить запрос',answer_question:'Ответить на вопрос',check_offer:'Проверить данные',prepare_selection:'Подготовить подборку',no_contact:'Сейчас не писать'};
    const rawAction=readable(result.next_action),action=actions[rawAction]||rawAction,reason=readable(result.reason);
    if(!editablePreview()||!canCompose()||!conversation()?.aiDraftPreview?.()){
      addText('h3','aiDraftSectionTitle','Готовый ответ туристу');
      if(result.should_draft)addText('p','aiDraftText',result.draft);
      else addText('p','aiDraftEmpty','Готового ответа пока нет. Сначала выполните следующий шаг.');
    }
    insert.hidden=!result.should_draft||!canCompose()||!!conversation()?.aiDraftPreview?.();
    addText('h3','aiDraftSectionTitle','Проверки менеджеру');
    if(action)addText('p','aiDraftAction',action);
    if(reason)addText('p','aiDraftReason',reason);
    if(result.history_incomplete)addText('p','aiDraftWarning','В доступной истории есть пропуски. Проверьте контекст перед ответом.');
    if(Array.isArray(result.checks)&&result.checks.length){
      const list=addText('ul','aiDraftChecks','');
      for(const check of result.checks){const text=readable(check);if(!text)continue;const item=document.createElement('li');item.textContent=text;list.appendChild(item)}
    }
    renderPromises(result);
    renderAdmission(result.admission);
    const prepared=result.prepared===true&&result.should_draft?'Ответ подготовлен заранее. ':'';
    status.textContent=prepared+(result.should_draft?(editablePreview()&&conversation()?.aiDraftPreview?.()?'Черновик находится в поле ответа. Проверьте и отредактируйте его.':'Проверьте текст. Добавим в конец ответа.'):rawAction==='no_contact'?'Сейчас отвечать не нужно.':'Перед ответом нужно проверить данные. Причина и следующий шаг — ниже.');
    if(supervisorRead())status.textContent=(S.detail?.owner_read?'Режим владельца':'Просмотр руководителя')+' · Ответственный: '+(S.detail?.conversation?.manager_name||'Без назначения')+'. Просмотр не считается использованием или отправкой ответа.';
    retry.textContent=result.should_draft?'Другой вариант':'Повторить подготовку';
  }
  function renderPromises(result){
    const owner=view,promises=result.promise_candidates,P=window.WorkspaceV2PromiseTasks;
    if(!manager2()||S.detail?.conversation?.project_key!=='anytour'||!owner||!Array.isArray(promises)||!promises.length||promises.length>3||typeof P?.validCandidate!=='function')return;
    const saved=owner.snapshot,seen=new Set();
    if(!promises.every(value=>{
      const key=value?.kind+':'+value?.source_message_id;
      if(!P.validCandidate(value)||value.conversation_id!==saved.context.conversationId||value.as_of_message_id!==saved.latest||seen.has(key))return false;
      seen.add(key);return true;
    }))return;
    const expiry=(value,fallback)=>value?.prepared===true?window.ManagerTime?.parse?.(value.expires_at)?.getTime():value&&Object.hasOwn(value,'expires')?value.expires:fallback;
    const expires=expiry(result,owner.promiseExpires),revision=result.revision,preparedAt=result.prepared_at,prepared=result.prepared,candidates=JSON.stringify(promises);
    if(!Number.isFinite(expires)||expires<=Date.now())return;
    const isCurrent=()=>{
      const latest=owner.result,until=expiry(latest,expires);
      return view===owner&&!owner.stale&&currentSnapshot(saved)&&latest?.revision===revision&&latest?.prepared_at===preparedAt&&latest?.prepared===prepared
        &&JSON.stringify(latest?.promise_candidates)===candidates&&expires>Date.now()&&Number.isFinite(until)&&until>Date.now();
    };
    if(!isCurrent())return;
    const append=(root,tag,className,text)=>{const item=document.createElement(tag);item.className=className;item.textContent=text;root.appendChild(item);return item};
    addText('h3','aiDraftSectionTitle',promises.length===1?'Предложение по обещанию менеджера':'Предложения по обещаниям менеджера');
    for(const value of promises){
      const item=addText('section','aiPromiseCandidate','');
      append(item,'strong','aiPromiseKind',value.kind==='send_calculation'?'Отправить расчёт':'Отправить подборку');
      append(item,'blockquote','aiPromiseQuote',value.quote);
      if(value.deadline_text)append(item,'p','aiPromiseDeadline','Срок из реплики: «'+value.deadline_text+'».');
      if(value.deadline!==null){
        const seconds=value.deadline.kind==='instant'?window.ManagerTime.wallDate(value.deadline.value)?.getUTCSeconds():0;
        const date=value.deadline.kind==='date'?value.deadline.value.split('-').reverse().join('.')+' · календарный день, Москва':window.ManagerTime.format(value.deadline.value,{year:true})+(seconds?':'+String(seconds).padStart(2,'0'):'')+' МСК';
        append(item,'p','aiPromiseDeadline','Предлагаемый срок: '+date+'.');
      }else append(item,'p','aiPromiseHint','Срок нужно выбрать явно при проверке связи.');
      append(item,'p','aiPromiseHint',value.profile_status==='needs_review'?'Условия поездки требуют проверки. Сверьте их с обещанием перед подтверждением.':'Проверьте смысл обещания и выберите существующую задачу.');
      const action=append(item,'button','aiPromiseOpen','Связать с задачей');action.type='button';
      action.addEventListener('click',async()=>{
        if(!isCurrent())return;
        action.disabled=true;
        try{await P.openCandidate(value,action,isCurrent);}
        finally{if(isCurrent()&&action.isConnected)action.disabled=false;}
      });
    }
  }
  function renderAdmission(admission){
    if(admission?.schema_version!==1||admission.decision!=='manager_review'||admission.actual_send_allowed!==false)return;
    addText('h3','aiDraftSectionTitle','Допуск к автоответам');
    addText('p','aiDraftWarning','Нужна проверка менеджера. Автоотправка выключена.');
    const labels={last_customer_question:'Последний ввод клиента',context_currentness:'Актуальность контекста',answer_completeness:'Полнота ответа',material_conditions:'Подтверждение условий'};
    const list=addText('ul','aiDraftAdmission','');
    for(const [key,label] of Object.entries(labels)){
      const criterion=admission.criteria?.[key],item=document.createElement('li');
      const state=key==='context_currentness'&&criterion?.status==='pass'?'Техническая привязка проверена':criterion?.status==='fail'?'Нужна актуализация':'Не подтверждено';
      item.textContent=label+': '+state+'. '+(typeof criterion?.message==='string'?criterion.message.slice(0,1200):'Нужна проверка менеджера.');list.appendChild(item);
    }
    if(typeof admission.send_pause?.message==='string')addText('p','aiDraftWarning',admission.send_pause.message.slice(0,1200));
  }
  function failure(result,action){
    clearBody();view.result=null;
    if(unsupportedResult(result)){markProjectUnsupported(view.snapshot);return}
    if(['context_changed','context_stale','stale_context','stale_revision','revision_changed'].includes(result?.error)){stale();return}
    if(action==='prepared'){
      if(denyPreparedAccess(result))return;
      if(view.retryAction==='prepared'){status.textContent='Не удалось проверить AI-подсказку. Текст и файлы сохранены. Повторите проверку.';return}
      status.textContent='Не удалось проверить готовый ответ. Ваш текст и вложения сохранены. Можно сформировать ответ заново.';return;
    }
    if(result?.error==='provider_not_configured'){status.textContent='AI сейчас недоступен. Ваш текст и вложения сохранены.';return}
    if(result?.error==='provider_timeout'){status.textContent='Подготовка ответа заняла слишком много времени. Нажмите «Повторить подготовку».';return}
    status.textContent='Не удалось подготовить ответ. Ваш текст и вложения сохранены. Можно повторить по кнопке.';
  }
  function validResult(result,saved){
    return result?.ok===true&&typeof result.revision==='string'&&!!result.revision&&Number.isSafeInteger(result.latest_message_id)&&result.latest_message_id===saved.latest&&typeof result.should_draft==='boolean'&&(!result.should_draft||typeof result.draft==='string'&&!!result.draft.trim());
  }
  function openReady(){
    if((editablePreview()||ready?.kind==='generated'||ready?.should_draft===false)&&ready&&ready.expires>Date.now()&&currentSnapshot(ready.snapshot)&&hasReadyProposal(ready,ready.snapshot)){
      const reading=readerPosition(),result=ready;abortStatusRead();abortFlight();view={snapshot:result.snapshot,selection:selection(),result,stale:false};panel.hidden=false;button.setAttribute('aria-expanded','true');renderResult(result);setBusy(false);positionPanel(true);panel.focus({preventScroll:true});restoreReader(reading);if(watch)scheduleStatus(watch);return;
    }
    void loadProposal('prepared',true);
  }
  async function loadProposal(action,generateIfNeeded=false,waiting=null){
    if(!canAnalyze()||flight)return false;
    if(waiting&&(view!==waiting||panel.hidden||!visible()||!waiting.waitingPreparation||!(waiting.waitingUntil>Date.now())||!currentSnapshot(waiting.snapshot))){
      if(watch)scheduleStatus(watch);
      return false;
    }
    const recovery=action==='prepared'&&view?.retryAction==='prepared';
    const checkingPreparation=recovery&&view.waitingPreparation===true;
    abortStatusRead();abortFlight();
    const saved=waiting?waiting.snapshot:snapshot();
    if(!waiting){
      if(!editablePreview())dismissNotice();
      const reading=readerPosition();
      view={snapshot:saved,selection:selection(),result:null,stale:false,...(recovery?{retryAction:'prepared'}:{}),...(checkingPreparation?{waitingPreparation:true}:{})};
      panel.hidden=false;button.setAttribute('aria-expanded','true');clearBody();retry.textContent=recovery?'Повторить проверку':'Повторить подготовку';status.textContent=recovery?'Проверяем AI-подсказку…':'Читаем переписку и фото, готовим ответ…';
      positionPanel(true);panel.focus({preventScroll:true});restoreReader(reading);
    }
    if(projectUnsupported()){status.textContent=unsupportedProjectText;setBusy(false);return false}
    const current={ticket:sequence,action,controller:typeof AbortController==='function'?new AbortController():null};flight=current;
    if(!waiting)setBusy(true);
    const isCurrent=()=>flight===current&&current.ticket===sequence&&!!view&&(!waiting||visible())&&currentSnapshot(saved);
    try{
      const request=(kind,options={})=>W.request('ai-draft.php',editablePreview()&&kind==='prepared'?'prepared_preview':kind,{conversation_id:saved.context.conversationId,latest_message_id:saved.latest,...options},{signal:current.controller?.signal,isCurrent});
      const preparationState=(result,state)=>result?.ok===true&&result.preparation_state===state
        &&typeof result.revision==='string'&&!!result.revision&&result.latest_message_id===saved.latest;
      let result=await request(action,checkingPreparation?{check_preparation:true}:{});
      if(!isCurrent()){sync();return false}
      if(unsupportedResult(result)){markProjectUnsupported(saved);return false}
      const staleError=['context_changed','context_stale','stale_context','stale_revision','revision_changed'].includes(result?.error);
      const cacheMiss=result?.ok===true&&result.prepared===false;
      const needsReply=validResult(result,saved)&&result.prepared===true&&!result.should_draft&&result.next_action!=='no_contact';
      const cacheUnavailable=Number(result?.http_status)>=500||result?.error==='prepared_unavailable';
      if(generateIfNeeded&&action==='prepared'&&!staleError&&(cacheMiss||needsReply||cacheUnavailable)){
        clearReady();action='generate';current.action=action;setBusy(true);
        result=await request(action,{prefer_prepared:editablePreview()?'preview':'explicit'});
        if(!isCurrent()){sync();return false}
        if(preparationState(result,'ready')){
          action='prepared';current.action=action;setBusy(true);
          result=await request(action);
          if(!isCurrent()){sync();return false}
        }
      }
      if(preparationState(result,'pending')){
        view.waitingPreparation=true;view.retryAction='prepared';
        if(!waiting&&editablePreview())view.waitingUntil=Date.now()+20000;
        retry.textContent='Проверить готовность';
        if(!waiting)status.textContent='Ответ уже в очереди. Здесь появится готовый черновик.';
        return false;
      }
      delete view.waitingUntil;
      if(action==='prepared'&&result?.ok===true&&result.prepared===false){
        delete view.waitingPreparation;
        clearReady();status.textContent=recovery?'Готовая подсказка больше недоступна. Можно подготовить новый ответ.':'Готового ответа пока нет. Можно сформировать ответ заново.';
        if(recovery){view.retryAction='generate';retry.textContent='Подготовить новый ответ'}return false;
      }
      if(!validResult(result,saved)||action==='prepared'&&result.prepared!==true){if(result?.ok&&result.latest_message_id!==saved.latest)stale();else failure(result,action);return false}
      // Both sources carry server-owned provenance through fresh validation.
      delete view.retryAction;delete view.waitingPreparation;view.result=result;renderResult(view.result);rememberReady(view.result,saved,action==='prepared'?'prepared':'generated');return true;
    }catch(error){if(isCurrent()){delete view.waitingUntil;failure(null,action)}else sync();return false}
    finally{if(flight===current){flight=null;setBusy(false);positionPanel(true);scheduleStatus()}}
  }
  function showInsertionIssue(saved,message,result=null,changed=false){
    if(!visible()||!canCompose()||!sameContext(saved.context)||result&&!currentSnapshot(saved))return false;
    view={snapshot:saved,selection:selection(),result,stale:changed,retryAction:result?'validate':'prepared'};
    if(result)renderResult(result);else clearBody();
    status.textContent=message;retry.textContent='Повторить проверку';panel.hidden=false;button.setAttribute('aria-expanded','true');
    // Explicit insertion errors must be visible; keep the editor's focus and
    // selection intact, including the on-screen keyboard and any attached File.
    setBusy(!!flight);positionPanel();return true;
  }
  async function insertDraft({emptyOnly=false}={}){
    sync();if(!canCompose()||!view?.result?.should_draft||flight||view.stale||!currentSnapshot(view.snapshot))return false;
    if(emptyOnly&&$('replyText').value!=='')return false;
    if(view.result.prepared===true&&view.result.expires_at&&timeValue(view.result.expires_at)<=Date.now()){stale();return false}
    const saved=view.snapshot,result=view.result;let draftId=validDraftId(result.draft_id)?result.draft_id:null;
    const current={ticket:sequence,controller:typeof AbortController==='function'?new AbortController():null};flight=current;setBusy(true);status.textContent='Проверяем, что контекст не изменился…';
    const isCurrent=()=>flight===current&&current.ticket===sequence&&view?.result===result&&currentSnapshot(saved);
    try{
      if(editablePreview()&&result.prepared===true&&!draftId){
        // Only this explicit insertion registers provenance; passive appearance does not.
        const registered=await W.request('ai-draft.php','prepared',{conversation_id:saved.context.conversationId,latest_message_id:saved.latest},{signal:current.controller?.signal,isCurrent});
        if(!isCurrent()){sync();return false}
        if(unsupportedResult(registered)){markProjectUnsupported(saved);return false}
        if(denyPreparedAccess(registered))return false;
        if(!validResult(registered,saved)||registered.prepared!==true||!samePrepared(registered,result)||registered.draft!==result.draft){
          if(preparedRejected(registered)||validResult(registered,saved)&&registered.prepared===true){
            withdrawPassiveAttempt(registered);clearReady();
            showInsertionIssue(saved,'AI-подсказка изменилась. Проверьте актуальный вариант.');return false;
          }
          view.insertionIssue=true;status.textContent='Не удалось проверить сохранённый AI-ответ. Текст и файлы сохранены. Повторите вставку.';return false;
        }
        draftId=validDraftId(registered.draft_id)?registered.draft_id:null;
      }
      const checked=await W.request('ai-draft.php','validate',{conversation_id:saved.context.conversationId,latest_message_id:saved.latest,revision:result.revision,...(draftId?{draft_id:draftId}:{})},{signal:current.controller?.signal,isCurrent});
      if(!isCurrent()){sync();return false}
      if(unsupportedResult(checked)){markProjectUnsupported(saved);return false}
      if(checked?.ok!==true||checked.revision!==result.revision||checked.latest_message_id!==saved.latest){
        if(denyPreparedAccess(checked))return false;
        view.insertionIssue=true;
        if(result.prepared===true&&preparedRejected(checked))withdrawPassiveAttempt(checked);
        if(checked?.ok===true||['context_changed','context_stale','stale_context','stale_revision','revision_changed'].includes(checked?.error))stale();
        else status.textContent='Не удалось проверить контекст. Текст и файлы сохранены. Повторите вставку.';
        return false;
      }
      if(result.prepared===true&&result.expires_at&&timeValue(result.expires_at)<=Date.now()){stale();return false}
      if(emptyOnly&&($('replyText').value!==''||!visible()||result.expires&&result.expires<=Date.now()))return false;
      // Conversation remains the only draft/submit owner. Append to its current
      // text, including edits made while validation was pending; never touch File.
      const savedSelection=selection();
      const validatedId=draftId&&checked.draft_id===draftId?draftId:null;
      if(!conversation().insertAiDraft(result.draft,saved.context,validatedId)){
        view.insertionIssue=true;
        status.textContent='Не удалось добавить черновик. Проверьте текст и доступность ответа.';return false;
      }
      close(false);restoreSelection(emptyOnly?{...savedSelection,start:result.draft.length,end:result.draft.length,direction:'none'}:savedSelection);return true;
    }catch(error){if(isCurrent()){view.insertionIssue=true;status.textContent='Не удалось проверить контекст. Черновик не добавлен. Повторите вставку.'}else sync();return false}
    finally{if(flight===current){flight=null;setBusy(false)}}
  }
  async function insertSuggestion(){
    const sourceView=view;
    const added=await insertDraft({emptyOnly:true});
    if(added&&sameContext(sourceView?.snapshot.context))dismissNotice();
    else if(panel.hidden&&view===sourceView){
      if(!sourceView.insertionIssue||!showInsertionIssue(sourceView.snapshot,status.textContent,sourceView.result,sourceView.stale))resetSession({keepReady:true});
    }
    return added;
  }
  async function acceptSuggestion(){
    syncPreferences();if(!suggestionAvailable()||!canCompose())return false;
    if(ready.kind==='generated'){
      view={snapshot:ready.snapshot,selection:selection(),result:ready,stale:false};
      return insertSuggestion();
    }
    const candidate=ready,saved=candidate.snapshot;
    abortStatusRead();abortFlight();
    const current={ticket:sequence,action:'prepared',controller:typeof AbortController==='function'?new AbortController():null};flight=current;setBusy(true);
    const isCurrent=()=>flight===current&&current.ticket===sequence&&visible()&&currentSnapshot(saved);
    try{
      // Register provenance only after the explicit Tab/click, then use the same
      // fresh validation and composer insertion path as the full preview.
      const result=await W.request('ai-draft.php','prepared',{conversation_id:saved.context.conversationId,latest_message_id:saved.latest},{signal:current.controller?.signal,isCurrent});
      if(!isCurrent())return false;
      if(unsupportedResult(result)){markProjectUnsupported(saved);showInsertionIssue(saved,unsupportedProjectText);return false}
      if(denyPreparedAccess(result))return false;
      if(!validResult(result,saved)||result.prepared!==true||!samePrepared(result,candidate)||result.draft!==candidate.draft){
        if(preparedRejected(result)||validResult(result,saved)&&result.prepared===true)withdrawPassiveAttempt(result);
        clearReady();showInsertionIssue(saved,result?.ok===true?'AI-подсказка изменилась. Проверьте актуальный вариант.':'Не удалось проверить AI-подсказку. Текст и файлы сохранены. Повторите проверку.');return false;
      }
      if($('replyText').value!=='')return false;
      view={snapshot:saved,selection:selection(),result,stale:false};
    }catch(error){if(isCurrent()){clearReady();showInsertionIssue(saved,'Не удалось проверить AI-подсказку. Текст и файлы сохранены. Повторите проверку.')}return false}
    finally{if(flight===current){flight=null;setBusy(false);if(watch)scheduleStatus(watch)}}
    return insertSuggestion();
  }
  function bind(){
    if(bound)return;
    const form=$('composer'),reply=$('replyText'),quick=$('quickRepliesOpen'),row=quick?.parentElement;
    if(!form||!reply||!row||!conversation())return;
    placeholder=reply.getAttribute('placeholder')||'';
    button=document.createElement('button');button.id='aiDraftOpen';button.type='button';button.className='aiDraftOpen';button.textContent='AI';
    button.setAttribute('aria-label','AI · Проверки менеджеру');button.setAttribute('aria-controls','aiDraftPanel');button.setAttribute('aria-expanded','false');
    row.insertBefore(button,row.firstChild);
    panel=document.createElement('section');panel.id='aiDraftPanel';panel.className='aiDraftPanel';panel.hidden=true;panel.tabIndex=-1;
    panel.setAttribute('role','region');panel.setAttribute('aria-labelledby','aiDraftTitle');
    const head=document.createElement('div');head.className='aiDraftHead';
    const title=document.createElement('strong');title.id='aiDraftTitle';title.textContent='AI · Проверки менеджеру';head.appendChild(title);
    const dismiss=document.createElement('button');dismiss.type='button';dismiss.className='aiDraftClose';dismiss.textContent='Закрыть';head.appendChild(dismiss);panel.appendChild(head);
    status=document.createElement('p');status.id='aiDraftStatus';status.className='aiDraftStatus';status.setAttribute('role','status');status.setAttribute('aria-live','polite');panel.appendChild(status);
    body=document.createElement('div');body.className='aiDraftBody';panel.appendChild(body);
    const actions=document.createElement('div');actions.className='aiDraftActions';
    insert=document.createElement('button');insert.id='aiDraftInsert';insert.type='button';insert.textContent='Добавить в ответ';insert.hidden=true;actions.appendChild(insert);
    retry=document.createElement('button');retry.id='aiDraftRetry';retry.type='button';retry.textContent='Повторить подготовку';actions.appendChild(retry);panel.appendChild(actions);form.appendChild(panel);
    if(manager2()){
      preparationNotice=document.createElement('div');preparationNotice.id='aiPreparationNotice';preparationNotice.className='aiPreparationNotice';preparationNotice.hidden=true;preparationNotice.setAttribute('role','status');preparationNotice.setAttribute('aria-live','polite');
      preparationLabel=document.createElement('span');preparationNotice.appendChild(preparationLabel);
      preparationRetry=document.createElement('button');preparationRetry.id='aiPreparationRetry';preparationRetry.type='button';preparationRetry.textContent='Повторить подготовку';preparationRetry.hidden=true;preparationRetry.addEventListener('click',retryAutomatic);preparationNotice.appendChild(preparationRetry);form.appendChild(preparationNotice);
      recommendationNotice=document.createElement('section');recommendationNotice.id='aiRecommendationNotice';recommendationNotice.className='aiRecommendationNotice';recommendationNotice.hidden=true;recommendationNotice.setAttribute('role','status');recommendationNotice.setAttribute('aria-live','polite');recommendationNotice.setAttribute('aria-label','Почему нет AI-черновика');
      const recommendationCopy=document.createElement('div');recommendationCopy.className='aiRecommendationCopy';recommendationTitle=document.createElement('strong');recommendationTitle.className='aiRecommendationTitle';recommendationCopy.appendChild(recommendationTitle);recommendationReason=document.createElement('p');recommendationReason.className='aiRecommendationReason';recommendationCopy.appendChild(recommendationReason);recommendationNotice.appendChild(recommendationCopy);
      const recommendationDetails=document.createElement('button');recommendationDetails.id='aiRecommendationDetails';recommendationDetails.type='button';recommendationDetails.textContent='Подробнее';recommendationDetails.addEventListener('click',openReady);recommendationNotice.appendChild(recommendationDetails);form.appendChild(recommendationNotice);
      suggestion=document.createElement('section');suggestion.id='aiDraftSuggestion';suggestion.className='aiDraftSuggestion';suggestion.hidden=true;suggestion.setAttribute('aria-label','AI-подсказка');
      const suggestionHead=document.createElement('div');suggestionHead.className='aiSuggestionHead';suggestionLabel=document.createElement('strong');suggestionHead.appendChild(suggestionLabel);
      const hideSuggestion=document.createElement('button');hideSuggestion.type='button';hideSuggestion.className='aiSuggestionDismiss';hideSuggestion.textContent='×';hideSuggestion.setAttribute('aria-label','Скрыть AI-подсказку');hideSuggestion.addEventListener('click',dismissNotice);suggestionHead.appendChild(hideSuggestion);suggestion.appendChild(suggestionHead);
      suggestionText=document.createElement('p');suggestionText.className='aiSuggestionText';suggestion.appendChild(suggestionText);
      const suggestionActions=document.createElement('div');suggestionActions.className='aiSuggestionActions';suggestionAccept=document.createElement('button');suggestionAccept.id='aiSuggestionAccept';suggestionAccept.type='button';suggestionAccept.textContent='Вставить в ответ';suggestionAccept.addEventListener('click',()=>void acceptSuggestion());suggestionActions.appendChild(suggestionAccept);
      const details=document.createElement('button');details.id='aiSuggestionDetails';details.type='button';details.textContent='Подробнее';details.addEventListener('click',openReady);suggestionActions.appendChild(details);suggestion.appendChild(suggestionActions);form.insertBefore(suggestion,form.querySelector('.composerSurface')||form.firstChild);
      reply.addEventListener('compositionstart',()=>{composing=true});
      reply.addEventListener('compositionend',()=>{composing=false;syncPreferences()});
      reply.addEventListener('input',()=>{if(editablePreview()&&ready)dismissNotice();else syncPreferences()});
      reply.addEventListener('keydown',event=>{
        if(event.defaultPrevented||event.isComposing||event.repeat||event.shiftKey||event.altKey||event.ctrlKey||event.metaKey||document.activeElement!==reply)return;
        if(event.key==='Escape'&&editablePreview()&&conversation()?.aiDraftPreview?.()){event.preventDefault();event.stopPropagation();conversation().discardAiPreview();dismissNotice();return}
        if(event.key==='Escape'&&suggestionAvailable()){event.preventDefault();event.stopPropagation();dismissNotice()}
        if(event.key==='Tab'&&!editablePreview()&&suggestionAvailable()&&canCompose()){event.preventDefault();event.stopPropagation();void acceptSuggestion()}
      });
      notice=document.createElement('div');notice.id='aiReadyNotice';notice.className='aiReadyNotice';notice.hidden=true;notice.setAttribute('role','status');notice.setAttribute('aria-live','polite');
      noticeLabel=document.createElement('span');noticeLabel.textContent='AI — Ответ готов';notice.appendChild(noticeLabel);
      const show=document.createElement('button');show.type='button';show.textContent='Посмотреть';show.addEventListener('click',()=>void loadProposal('prepared',true));notice.appendChild(show);
      const hide=document.createElement('button');hide.type='button';hide.textContent='×';hide.setAttribute('aria-label','Скрыть уведомление AI');hide.addEventListener('click',dismissNotice);notice.appendChild(hide);form.appendChild(notice);
      document.addEventListener('visibilitychange',()=>{if(!visible())stopWatching();else{sync();if(view?.waitingUntil)scheduleStatus()}});
    }
    const settingsHost=assistantHost();if(settingsHost){preparationSettings=document.createElement('button');preparationSettings.id='aiPreparationSettings';preparationSettings.type='button';preparationSettings.className='actionBtn aiPreparationSettings';preparationSettings.textContent='Автоподготовка';preparationSettings.addEventListener('click',()=>void window.WorkspaceV2PersonalWorkspace?.openPreparation?.(preparationSettings));settingsHost.prepend(preparationSettings);}
    bound=true;button.addEventListener('click',()=>{if(view&&!view.stale)close();else openReady()});dismiss.addEventListener('click',()=>close());
    retry.addEventListener('click',()=>void loadProposal(view?.retryAction==='prepared'?'prepared':'generate'));insert.addEventListener('click',()=>void insertDraft());
    panel.addEventListener('keydown',event=>{if(event.key==='Escape'){event.preventDefault();event.stopPropagation();close()}});
    for(const event of ['input','select','keyup','pointerup'])reply.addEventListener(event,rememberSelection);
    window.addEventListener('pagehide',()=>{automaticAttempts.clear();resetSession()});
    window.addEventListener('resize',positionPanel);window.visualViewport?.addEventListener('resize',positionPanel);
    if(typeof ResizeObserver==='function'){const sizeObserver=new ResizeObserver(positionPanel);sizeObserver.observe(form)}
    if(typeof MutationObserver==='function'){
      const observer=new MutationObserver(sync);
      observer.observe(form,{attributes:true,attributeFilter:['class','disabled','hidden'],subtree:true});
      const messages=$('messages');if(messages)observer.observe(messages,{childList:true,characterData:true,subtree:true});
      observer.observe(document.body,{attributes:true,attributeFilter:['class']});
      const workspace=$('workspaceRoot');if(workspace)observer.observe(workspace,{attributes:true,attributeFilter:['data-mobile-screen']});
      const manager=$('managerName');if(manager)observer.observe(manager,{childList:true,characterData:true,subtree:true});
    }
    sync();
  }
  window.WorkspaceV2AiDraft={bind,sync,resetSession,syncPreferences,host:assistantHost,open:()=>{sync();if(canAnalyze())openReady()},openPrepared:()=>{sync();return canAnalyze()?loadProposal('prepared',false):false},openSupervisor:()=>{sync();if(supervisorRead())openReady()}};
  if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',bind,{once:true});else bind();
})();
