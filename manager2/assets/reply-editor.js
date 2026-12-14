(function(){
  if(!document.body.classList.contains('manager2'))return;
  const {S,$,api}=window.WorkspaceV2;
  const form=$('composer'),reply=$('replyText'),zone=$('conversationZone');
  if(!form||!reply||!zone)return;
  let view=null,scheduled=0,sizingContext=null,motionFrame=0,lastReplyHeight=0;
  const surface=form.querySelector('.composerSurface'),main=form.querySelector('.composerMain'),actions=form.querySelector('.composerActions');
  const measure=document.createElement('div');
  measure.className='m2ReplyMeasure';measure.setAttribute('aria-hidden','true');form.appendChild(measure);
  const measureProperties=['fontFamily','fontSize','fontWeight','fontStyle','fontVariant','fontFeatureSettings','fontKerning','lineHeight','letterSpacing','wordSpacing','direction','textAlign','textTransform','textIndent','wordBreak','overflowWrap','tabSize','paddingTop','paddingRight','paddingBottom','paddingLeft'];
  function styleMeasure(style){for(const key of measureProperties)measure.style[key]=style[key]}
  function revealCaret(){
    if(document.activeElement!==reply)return;
    const style=getComputedStyle(reply),line=parseFloat(style.lineHeight)||22;
    const caret=reply.selectionDirection==='backward'?reply.selectionStart:reply.selectionEnd;
    styleMeasure(style);measure.style.width=reply.clientWidth+'px';
    try{
      measure.textContent=reply.value.slice(0,caret);
      // Keep the suffix in the same inline flow: truncating a word at the
      // caret would measure it on a different wrapped line than the textarea.
      const marker=document.createElement('span');marker.textContent=reply.value.slice(caret)||'\u200b';measure.appendChild(marker);
      const origin=measure.getBoundingClientRect(),point=marker.getClientRects()[0]||marker.getBoundingClientRect();
      const top=point.top-origin.top,bottom=top+Math.max(point.height,line),paddingTop=parseFloat(style.paddingTop)||0,paddingBottom=parseFloat(style.paddingBottom)||0;
      if(top<reply.scrollTop+paddingTop)reply.scrollTop=Math.max(0,top-paddingTop);
      else if(bottom>reply.scrollTop+reply.clientHeight-paddingBottom)reply.scrollTop=bottom-reply.clientHeight+paddingBottom;
    }finally{measure.textContent=''}
  }
  function preserveVisibleCaret(){
    const height=reply.clientHeight;
    if(lastReplyHeight&&height<lastReplyHeight-1)revealCaret();
    lastReplyHeight=height;
  }
  const home=document.createComment('Canonical reply form position');
  form.before(home);
  const expand=document.createElement('button');
  expand.id='m2ReplyExpand';expand.type='button';expand.className='m2ReplyExpand';expand.textContent='Развернуть';
  expand.setAttribute('aria-haspopup','dialog');expand.setAttribute('aria-controls','m2ReplyEditor');
  expand.setAttribute('aria-expanded','false');
  form.querySelector('.composerActions').prepend(expand);
  reply.setAttribute('aria-label','Ответ клиенту');
  const dialog=document.createElement('dialog');
  dialog.id='m2ReplyEditor';dialog.className='m2ReplyEditor';
  dialog.setAttribute('aria-labelledby','m2ReplyEditorTitle');dialog.setAttribute('aria-describedby','m2ReplyEditorRecipient');
  dialog.innerHTML='<header class="m2ReplyEditorHead"><div><h2 id="m2ReplyEditorTitle">Ответ клиенту</h2><p id="m2ReplyEditorRecipient"></p></div><button id="m2ReplyCollapse" type="button">Свернуть</button></header><div class="m2ReplyEditorBody"></div>';
  zone.appendChild(dialog);

  function context(){return window.WorkspaceV2Conversation.captureReplyContext()}
  function sameContext(c){const now=context();return Object.keys(now).every(key=>now[key]===c[key])}
  function draftUnavailable(){
    const c=S.detail?.conversation;
    return S.authExpired||!S.current||Number(c?.id)!==Number(S.current)||c.status!=='manager'||Number(c.manager_id)!==Number(S.manager?.id)||form.classList.contains('hidden');
  }
  function lifecycleBlocked(){
    const issue=$('conversationLifecycleStatus');
    return S.detail?.delivery_failure?.category==='suspended'||issue&&!issue.classList.contains('hidden');
  }
  function unavailable(){return draftUnavailable()||lifecycleBlocked()}
  function selection(){return {start:reply.selectionStart,end:reply.selectionEnd,direction:reply.selectionDirection,top:reply.scrollTop,left:reply.scrollLeft}}
  function restoreSelection(saved,focus){
    if(focus&&!reply.disabled)reply.focus({preventScroll:true});
    reply.setSelectionRange(saved.start,saved.end,saved.direction);
    reply.scrollTop=saved.top;reply.scrollLeft=saved.left;
    if(focus)revealCaret();
  }
  // Browsers can replay edits from a previous client even after .value changes.
  // Keep the single composer and its bindings. Only admit history results seen
  // in this opening of this chat, before autosave and Ghost receive the input.
  let edits=null,pendingHistory=null,imeScope=null;
  function resetEdits(){
    pendingHistory=null;
    edits={scope:context(),values:[reply.value],at:0};
  }
  function syncEdits(){
    if(imeScope&&!sameContext(imeScope))composing=false;
    if(draftUnavailable()){
      edits=pendingHistory=null;
      return;
    }
    // A lifecycle warning can block sending while the same draft is still editable.
    if(reply.disabled||lifecycleBlocked()||!edits||!sameContext(edits.scope)||(!composing&&edits.values[edits.at]!==reply.value))resetEdits();
  }
  function rememberEdit(){
    if(!edits||!sameContext(edits.scope)){resetEdits();return}
    const {values,at}=edits;
    if(values[at]===reply.value)return;
    values.length=at+1;
    // Retain the starting value for grouped typing. Limit both count and
    // combined size, including very large pastes in this unbounded textarea.
    if(values.length>=64)values.splice(1,1);
    if(values.reduce((size,v)=>size+v.length,reply.value.length)>65536){resetEdits();return}
    edits.at=values.push(reply.value)-1;
  }
  function direction(event){
    return event.inputType==='historyUndo'?-1:event.inputType==='historyRedo'?1:0;
  }
  form.addEventListener('beforeinput',event=>{
    if(event.target!==reply)return;
    syncEdits();
    pendingHistory=null;
    const step=direction(event);
    if(!step)return;
    const next=edits&&edits.at+step;
    const valid=edits&&!reply.disabled&&!composing&&next>=0&&next<edits.values.length;
    if(!valid&&event.cancelable){event.preventDefault();return}
    pendingHistory={step:valid?step:0,selection:selection()};
  },true);
  form.addEventListener('input',event=>{
    if(event.target!==reply)return;
    const step=direction(event),pending=pendingHistory;
    pendingHistory=null;
    const expiredIme=(event.isComposing||event.inputType==='insertCompositionText'||event.inputType==='insertFromComposition')&&imeScope&&!sameContext(imeScope);
    if(!step&&!pending&&!expiredIme){
      if(event.isComposing&&composing)return;
      if(!event.isTrusted)resetEdits();
      else if(!composing)rememberEdit();
      return;
    }
    if(edits&&sameContext(edits.scope)&&!draftUnavailable()){
      const {values,at}=edits;
      if(!lifecycleBlocked()&&!reply.disabled&&step&&pending?.step===step&&reply.value!==values[at]){
        const index=step<0?values.lastIndexOf(reply.value,at-1):values.indexOf(reply.value,at+1);
        if(index>=0){edits.at=index;return}
      }
      reply.value=values[at];
      if(pending)restoreSelection(pending.selection,false);
    }else reply.value='';
    event.stopImmediatePropagation();
  },true);

  function sizeDialog(){
    const viewport=window.visualViewport,height=viewport?.height||innerHeight,gap=height<=540?8:24;
    dialog.style.setProperty('--m2-editor-height',Math.max(0,height-gap*2)+'px');
    dialog.style.setProperty('--m2-editor-top',((viewport?.offsetTop||0)+gap)+'px');
    dialog.style.setProperty('--m2-editor-media-height',Math.max(40,Math.min(140,height*.18))+'px');
  }
  function fitViewport(){
    const viewport=window.visualViewport;
    const reduced=!!viewport&&window.WorkspaceV2Mobile?.isMobile()&&viewport.scale===1&&viewport.height<innerHeight-60;
    zone.classList.toggle('m2ReplyViewport',!!reduced);
    if(reduced){
      zone.style.setProperty('--m2-reply-visible-height',viewport.height+'px');
      zone.style.setProperty('--m2-reply-visible-top',viewport.offsetTop+'px');
      zone.style.setProperty('--m2-reply-visible-media',Math.min(100,viewport.height*.2)+'px');
    }
  }
  // This presentation owns Manager2 sizing. The original cabinet retains its
  // canonical sizing path; there is no second draft, textarea or submit owner.
  const narrow=window.matchMedia('(max-width:740px)');
  const dismissedSuggestions=new Set();
  const ghost=document.createElement('div');
  ghost.className='m2ReplyGhost';ghost.hidden=true;
  const ghostText=document.createElement('span');
  ghostText.className='m2ReplyGhostText';ghostText.setAttribute('aria-hidden','true');
  const ghostTap=document.createElement('button');
  ghostTap.className='m2ReplyGhostTap';ghostTap.type='button';ghostTap.tabIndex=-1;
  ghostTap.setAttribute('aria-label','Принять тусклый текст');
  const ghostAccept=document.createElement('button');
  ghostAccept.className='m2ReplyGhostAccept';ghostAccept.type='button';ghostAccept.textContent='Принять подсказку';
  ghost.append(ghostText,ghostTap,ghostAccept);main.insertBefore(ghost,reply);

  const review=document.createElement('div');
  review.id='m2GhostReview';review.className='replyStatus error';review.hidden=true;review.style.marginTop='6px';
  review.setAttribute('role','status');review.textContent='Проверьте цену и условия перед отправкой.';
  main.appendChild(review);
  let ghostExpiry=0,ghostTimer=0,composing=false,acceptedGhost=null,ghostProbe=null;
  // Relative waits, excluding request time. Split the long gap around
  // four seconds for pending drafts. Total timer budget stays at 7900 ms.
  const ghostProbeDelays=[500,900,1400,1200,1200,2700];
  const reportedGhostEvents=new Map();
  // Editing an inbound message can replace its prepared answer without
  // changing either the message ID or the text the manager sees.
  function ghostKey(conversationId,draft){
    return JSON.stringify([S.manager?.id,conversationId,draft?.last_tourist_message_id,draft?.ghost_version]);
  }
  // Keep only the current version in memory. An opening means switching to
  // this conversation, including restored sessions, not its first-ever read.
  let delivery=null,tripRevision=0;
  function receiveGhostDetail(detail,via,requestedTrip,pendingAtStart=false,requestedAt,emptyAtStart=false){
    // A detail that began before the profile save can carry an unseen
    // version. Keep its transcript, but never adopt that Ghost or its poll.
    if(requestedTrip!==tripRevision){
      detail.draft_suggestion=null;
      detail.ghost_pending=false;
    }
    // An omitted binding supports older servers. A malformed one must never
    // downgrade a versioned check to an unbound read.
    if(detail.ghost_binding!==undefined&&(typeof detail.ghost_binding!=='string'||!/^[a-f0-9]{64}$/.test(detail.ghost_binding))){
      stopGhostProbe();
      detail.draft_suggestion=null;
      detail.ghost_pending=false;
    }
    // An edited question can start another job for the same last ID.
    // Repeated pending snapshots still share the original bounded checks.
    if(via==='refresh'&&detail.ghost_pending&&!detail.draft_suggestion
        &&(S.detail?.ghost_pending===false||detail.ghost_binding!==S.detail?.ghost_binding))stopGhostProbe();
    // A foreground refresh can outlive the pending hint and race a ready
    // status. Never reuse the old text. Allow one check of the new snapshot.
    if(ghostProbe){
      const latest=Number(detail.messages?.at(-1)?.id);
      const ready=S.detail?.draft_suggestion;
      ghostProbe.crossed=pendingAtStart&&requestedTrip===tripRevision&&!ghostProbe.rechecked
        &&detail.ghost_pending===false&&!detail.draft_suggestion
        &&ghostProbe.key===JSON.stringify([context(),latest]);
      if(ghostProbe.crossed&&ready?.state==='ready'&&ready.latest_message_id===latest){
        ghostProbe.rechecked=ghostProbe.deferred=true;
      }
    }
    // A passive preview may have filled an empty screen while this older
    // transcript was in flight. Recheck that exact version once, never copy it.
    if(emptyAtStart&&requestedTrip===tripRevision&&detail.ghost_pending===false&&!detail.draft_suggestion
        &&!detail.owner_read&&!detail.supervisor_read&&detail.conversation.status==='manager'
        &&Number(detail.conversation.manager_id)===Number(S.manager?.id)){
      const shown=readySuggestion();
      if(shown?.version&&!dismissedSuggestions.has(shown.key)
          &&JSON.stringify(detail.messages)===JSON.stringify(S.detail.messages)){
        startGhostProbe(JSON.stringify([context(),shown.latestMessageId]),shown.key);
      }
    }
    // A detail may cross expiry in transit. Only the server can renew it.
    const draft=detail.draft_suggestion;
    if(requestedAt&&detail.ghost_pending===false&&draft?.state==='ready'
        &&draft.next_action!=='no_contact'&&typeof draft.draft==='string'&&draft.draft.trim()
        &&typeof draft.ghost_version==='string'&&/^[a-f0-9]{64}$/.test(draft.ghost_version)){
      const latest=Number(detail.messages?.at(-1)?.id),expires=window.ManagerTime.parse(draft.expires_at)?.getTime();
      if(requestedAt<expires&&expires<=Date.now()&&draft.latest_message_id===latest){
        // Opening is admitted before S.current moves to the selected chat.
        const target=Number(detail.conversation.id),key=ghostKey(target,draft);
        const matches=via==='open'||via==='status'||(pendingAtStart&&!S.detail?.draft_suggestion)
          ?detail.messages.some(m=>Number(m.id)===draft.last_tourist_message_id&&m.sender_type==='customer'&&(!m.direction||m.direction==='inbound'))
          :S.detail?.draft_suggestion?.latest_message_id===latest&&ghostKey(S.current,S.detail.draft_suggestion)===key;
        const scopeKey=JSON.stringify([{...context(),conversationId:target},latest]);
        if(via==='refresh'&&ghostProbe?.refresh&&ghostProbe.refresh===window.WorkspaceV2Conversation?.waitForVisibleRefresh?.()){
          // This exact read lost the race. Do not spend a third request or
          // discard a newer server lease for an unchanged, still-owned chat.
          detail.draft_suggestion=null;
          if(matches&&ghostProbe.key===scopeKey&&ghostProbe.renewalKey===key
              &&!detail.owner_read&&!detail.supervisor_read&&detail.conversation.status==='manager'
              &&Number(detail.conversation.manager_id)===Number(S.manager?.id)
              &&detail.conversation.channel===S.detail.conversation.channel
              &&detail.conversation.project_key===S.detail.conversation.project_key
              &&detail.delivery_failure?.category!=='suspended'
              &&JSON.stringify(detail.messages)===JSON.stringify(S.detail.messages)){
            ghostProbe.crossed=true;
            if(readySuggestion()?.key===key)detail.draft_suggestion=S.detail.draft_suggestion;
          }
        }else if(matches&&!dismissedSuggestions.has(key)){
          detail.draft_suggestion=null;
          startGhostProbe(scopeKey,key);
        }
      }
    }
    noteGhostDelivery(detail,via);
  }
  function stopGhostProbe(){
    clearTimeout(ghostProbe?.timer);
    ghostProbe?.controller?.abort();
    ghostProbe=null;
  }
  function resetGhostProbe(){
    stopGhostProbe();
    acceptedGhost=delivery=null;
  }
  function noteGhostDelivery(detail,via){
    const c=detail.conversation,draft=detail.draft_suggestion;
    if(detail.owner_read||detail.supervisor_read
        ||c?.status!=='manager'||Number(c.manager_id)!==Number(S.manager?.id)){
      // Reassignment can keep the same open conversation and last message.
      resetGhostProbe();
      return;
    }
    if(!draft?.ghost_version){
      const pending=detail.ghost_pending_read;
      delivery=!draft&&detail.ghost_pending===true&&pending&&(via==='open'||via==='refresh')
        ?{pending,via}:null;
      return;
    }
    const key=ghostKey(Number(c.id),draft);
    if(via==='open'||delivery?.key!==key)delivery={key,via,received:performance.now()};
  }
  function reportGhost(event,suggestion,accepting=false){
    const record=reportedGhostEvents.get(suggestion.key)||{events:new Set(),sent:Promise.resolve()};
    if(record.events.has(event))return;
    let attempts=2;
    if(event==='shown'){
      // Ignore repeated observer callbacks. Explicit acceptance of the visible
      // text can recover one missing receipt before accepted and edited.
      if(record.appearance===ghostAppearance){
        if(!accepting)return;
        attempts=1;
      }
      record.appearance=ghostAppearance;
      if(delivery?.key===suggestion.key){
        // A retry after acceptance must not include the manager's decision time.
        record.delivery??={via:delivery.via,to_visible_ms:Math.round(performance.now()-delivery.received)};
      }
    }else record.events.add(event);
    // Serialize shown → accepted → edited. A successful HTTP response can
    // still mean no event was recorded. Retry once within the original scope.
    record.sent=record.sent.then(async()=>{
      if(event==='shown'&&record.events.has(event))return;
      const {conversationId,messageId,latestMessageId,key,expires,version}=suggestion;
      for(let attempt=0;attempt<attempts;attempt++){
        if(ghostKey(S.current,S.detail?.draft_suggestion)!==key
          ||Number(S.detail?.messages?.at(-1)?.id)!==latestMessageId||Date.now()>=expires)return;
        try{
          const result=await api('ghost_text_event',{event,conversation_id:conversationId,message_id:messageId,
            ghost_version:version,ghost_delivery:event==='shown'?record.delivery:undefined});
          if(result?.recorded===true){record.events.add(event);return}
        }catch{/* Best effort only. Never block the editor. */}
      }
    });
    reportedGhostEvents.set(suggestion.key,record);
    if(reportedGhostEvents.size>100)reportedGhostEvents.delete(reportedGhostEvents.keys().next().value);
  }
  reply.addEventListener('input',event=>{
    if(!event.isTrusted||!acceptedGhost)return;
    const latest=S.detail?.messages?.at(-1);
    if(Number(S.current)!==acceptedGhost.conversationId||Number(latest?.id)!==acceptedGhost.latestMessageId){
      acceptedGhost=null;return;
    }
    if(reply.value!==acceptedGhost.text){
      reportGhost('edited',acceptedGhost);
      acceptedGhost=null;
    }
  });
  function ghostEditorBlocked({receiving=false}={}){
    const mobile=window.WorkspaceV2Mobile;
    // Typing hides the suggestion and prevents new requests. A read already
    // in flight can still populate the same snapshot without touching the draft.
    return unavailable()||reply.disabled||(!receiving&&reply.value!=='')||document.hidden||composing
      ||(mobile?.isMobile()&&mobile.getScreen?.()!=='conversation')
      ||window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()===false
      ||window.WorkspaceV2Media?.hasFile()||window.WorkspaceV2Media?.isRestoring?.()
      ||$('replyFile')?.files?.length;
  }
  function readySuggestion(){
    const detail=S.detail,draft=detail?.draft_suggestion;
    if(draft?.state!=='ready'||draft.next_action==='no_contact'
      ||typeof draft.draft!=='string'||!draft.draft.trim())return null;
    const latest=detail.messages?.at(-1),latestId=Number(latest?.id);
    const id=draft.last_tourist_message_id;
    if(!Number.isSafeInteger(id)||id<1||!Number.isSafeInteger(latestId))return null;
    if(draft.latest_message_id===undefined){
      if(latest.sender_type!=='customer'||id!==latestId)return null;
    }else if(draft.latest_message_id!==latestId||id>latestId)return null;
    const key=ghostKey(S.current,draft);
    const expires=window.ManagerTime.parse(draft.expires_at)?.getTime();
    if(!(expires>Date.now()))return null;
    return {text:draft.draft,key,version:draft.ghost_version,expires,conversationId:Number(S.current),messageId:id,latestMessageId:latestId};
  }
  function currentSuggestion(){
    const suggestion=ghostEditorBlocked()?null:readySuggestion();
    return suggestion&&!dismissedSuggestions.has(suggestion.key)?suggestion:null;
  }
  // Delivery alongside a visible customer question is independent of whether
  // the composer is empty or the suggestion was ever rendered.
  function ghostReadReceipt(){
    if(!delivery||document.hidden||draftUnavailable()||S.detail.owner_read||S.detail.supervisor_read)return;
    // Only the existing visible-question acknowledgement may carry this
    // marker. A ready response or another detail supersedes it immediately.
    if(delivery.pending){
      if(S.detail.ghost_pending!==true||S.detail.draft_suggestion||S.detail.ghost_pending_read!==delivery.pending)return;
      const {message_id,pending_version}=delivery.pending;
      if(!Number.isSafeInteger(message_id)||message_id<1||typeof pending_version!=='string'||!/^[a-f0-9]{64}$/.test(pending_version))return;
      return {message_id,pending_version,via:delivery.via};
    }
    const suggestion=readySuggestion();
    if(suggestion?.key!==delivery.key||typeof suggestion.version!=='string'||!/^[a-f0-9]{64}$/.test(suggestion.version))return;
    return {message_id:suggestion.messageId,version:suggestion.version,via:delivery.via};
  }
  let renderedGhostKey=null,ghostAppearance=0,ghostPress=null;
  // A modal can leave the entire editor in the viewport but inaccessible.
  // Some viewers remove their dialog instead of firing a close event.
  const coverSelector=window.CSS?.supports?.('selector(dialog:modal)')
    ?'dialog:modal:not(#m2ReplyEditor)':'dialog[open]:not(#m2ReplyEditor):not([role="region"])';
  let coverObserver=null;
  function behindDialog(){
    const cover=document.querySelector(coverSelector);
    if(!cover)return false;
    if(!coverObserver&&typeof MutationObserver==='function'){
      coverObserver=new MutationObserver(()=>{
        if(cover.isConnected&&cover.open)return;
        coverObserver.disconnect();coverObserver=null;
        requestAnimationFrame(reportVisibleGhost);
      });
      coverObserver.observe(cover,{attributes:true,attributeFilter:['open']});
      coverObserver.observe(cover.parentNode,{childList:true});
    }
    return true;
  }
  function reportVisibleGhost(source){
    const suggestion=currentSuggestion();
    if(!suggestion||ghost.hidden||renderedGhostKey!==suggestion.key||ghostText.textContent!==suggestion.text)return;
    if(behindDialog())return;
    const bounds=ghost.getBoundingClientRect();
    if(bounds.width>0&&bounds.height>0&&bounds.bottom>0&&bounds.right>0&&bounds.top<innerHeight&&bounds.left<innerWidth)
      reportGhost('shown',suggestion,source==='accept');
  }
  if(typeof IntersectionObserver==='function'){
    new IntersectionObserver(entries=>{
      if(entries.some(entry=>entry.isIntersecting))reportVisibleGhost();
    }).observe(ghost);
  }
  function renderGhost(){
    const version=window.WorkspaceV2Conversation?.draftGhostVersion?.();
    const accepted=version&&reply.value!==''&&!draftUnavailable();
    const active=accepted?readySuggestion():null;
    const replaced=typeof active?.version==='string'&&/^[a-f0-9]{64}$/.test(active.version)?active.version!==version:undefined;
    const changed=accepted&&(window.WorkspaceV2Conversation?.rememberGhostReplacement?.(replaced)??replaced);
    const stale=!!accepted&&!!(changed||window.WorkspaceV2Conversation?.ghostProfileSaved?.());
    const reviewChanged=review.hidden===stale;
    if(reviewChanged)review.hidden=!stale;
    const suggestion=currentSuggestion(),text=suggestion?.text||'';
    const hidden=!suggestion,key=suggestion?.key??null,keyChanged=renderedGhostKey!==key;
    if(suggestion&&keyChanged)++ghostAppearance;
    renderedGhostKey=key;
    const visibilityChanged=ghost.hidden!==hidden, textChanged=ghostText.textContent!==text;
    if(ghostPress&&(textChanged||keyChanged))ghostPress.changed=true;
    if(textChanged)ghostText.textContent=text;
    // The composer observes hidden attributes throughout its subtree.
    if(visibilityChanged)ghost.hidden=hidden;
    if(suggestion&&(visibilityChanged||textChanged||keyChanged))requestAnimationFrame(reportVisibleGhost);
    const expires=suggestion?.expires||0;
    if(expires!==ghostExpiry){
      clearTimeout(ghostTimer);ghostExpiry=expires;
      if(expires)ghostTimer=setTimeout(syncGhost,Math.min(expires-Date.now(),2147483647));
    }
    return visibilityChanged||textChanged||reviewChanged;
  }
  // Keep the initial cadence and cover the rest of the server's 12 s pending
  // window. Skip missed slots instead of replaying them after a slow request.
  const ghostProbeOffsets=[];
  for(const wait of [...ghostProbeDelays,1800,2300])ghostProbeOffsets.push((ghostProbeOffsets.at(-1)||0)+wait);
  let mismatchRefresh;
  function startGhostProbe(key,renewalKey=null){
    const recheck=!!renewalKey;
    stopGhostProbe();
    // Never chain automatic reloads, even if a stale replica alternates
    // bindings. The next ordinary transcript refresh remains available.
    const refreshed=mismatchRefresh&&mismatchRefresh===window.WorkspaceV2Conversation?.waitForVisibleRefresh?.();
    ghostProbe={key,renewalKey,refreshed,next:recheck?ghostProbeOffsets.length:0,timer:0,reading:false,rechecked:recheck,
      started:Date.now(),resume:false,resumed:recheck,epoch:0,crossed:recheck,deferred:recheck};
  }
  function scheduleGhostProbe(){
    const detail=S.detail,latestId=Number(detail?.messages?.at(-1)?.id);
    if(ghostEditorBlocked()||!detail||detail.draft_suggestion||!Number.isSafeInteger(latestId)||latestId<1)return;
    if(!detail.ghost_pending&&!(ghostProbe?.crossed&&ghostProbe.deferred))return;
    const scope=context(),key=JSON.stringify([scope,latestId]);
    if(ghostProbe?.key!==key){
      if(!detail.ghost_pending)return;
      startGhostProbe(key);
    }
    const probe=ghostProbe;
    if(probe.timer||probe.reading)return;
    // A context mismatch invalidates this binding. Defer the single visible
    // reload while typing. An unchanged pending snapshot cannot start a loop.
    if(probe.changed){
      if(!probe.refreshed){
        probe.refreshed=true;
        void window.WorkspaceV2Conversation?.refreshVisible?.();
        mismatchRefresh=window.WorkspaceV2Conversation?.waitForVisibleRefresh?.();
      }
      return;
    }
    const elapsed=Date.now()-probe.started;
    while(probe.next<ghostProbeOffsets.length&&ghostProbeOffsets[probe.next]<=elapsed)++probe.next;
    const resume=probe.resume,epoch=probe.epoch;
    if(!resume&&!probe.deferred&&probe.next>=ghostProbeOffsets.length)return;
    const current=()=>ghostProbe===probe&&probe.epoch===epoch&&sameContext(scope)&&!ghostEditorBlocked({receiving:probe.reading})
      &&(S.detail?.ghost_pending||probe.crossed&&(probe.reading||probe.deferred))
      &&!S.detail.draft_suggestion&&Number(S.detail.messages?.at(-1)?.id)===latestId;
    // Give the normal foreground refresh a short head start: it can supply
    // the suggestion itself and make the lightweight check unnecessary.
    const delay=resume?200:probe.deferred?0:ghostProbeOffsets[probe.next]-elapsed;
    probe.timer=setTimeout(async()=>{
      probe.timer=0;
      if(!current())return;
      let observed=S.detail;
      if(resume){probe.resume=false;probe.resumed=true}
      else if(!probe.deferred)++probe.next;
      probe.deferred=false;
      probe.reading=true;
      probe.controller=typeof AbortController==='function'?new AbortController():null;
      try{
        const read=async()=>{
          const binding=S.detail.ghost_binding;
          const result=await api('ghost_text_status',{conversation_id:scope.conversationId,latest_message_id:latestId,
            ...(binding?{ghost_binding:binding}:{})},{isCurrent:current,signal:probe.controller?.signal});
          if(result?.ghost_context_changed===true){
            if(result.ok&&binding&&current()&&S.detail.ghost_binding===binding)probe.changed=true;
            return;
          }
          return result;
        };
        const requestedAt=Date.now();
        let result=await read();
        if(!current()||!result?.ok)return;
        if(probe.refresh&&probe.crossed)observed=S.detail;
        if(S.detail!==observed){
          // A concurrent detail refresh still says pending. Never transfer text
          // across snapshots; revalidate once, even on the last scheduled poll.
          if(probe.rechecked||result.draft_suggestion?.state!=='ready'||result.draft_suggestion.latest_message_id!==latestId)return;
          probe.rechecked=true;
          if(reply.value!==''){probe.deferred=true;return}
          observed=S.detail;
          result=await read();
          if(!current()||S.detail!==observed||!result?.ok)return;
        }
        if(probe.renewalKey&&ghostKey(scope.conversationId,result.draft_suggestion)!==probe.renewalKey)return;
        observed.ghost_pending=result.ghost_pending===true;
        if(result.draft_suggestion?.latest_message_id===latestId){
          observed.draft_suggestion=result.draft_suggestion;
          const expires=window.ManagerTime.parse(result.draft_suggestion.expires_at)?.getTime();
          if(!probe.rechecked&&requestedAt<expires&&expires<=Date.now()){
            // A resumed tab can receive its first status near the hour mark.
            // Give the transcript a head start without waiting for its network timeout.
            const refresh=window.WorkspaceV2Conversation?.waitForVisibleRefresh?.();
            if(refresh)await Promise.race([refresh,new Promise(resolve=>setTimeout(resolve,450))]);
            if(ghostProbe!==probe||probe.epoch!==epoch||!sameContext(scope)||S.detail!==observed)return;
            receiveGhostDetail(observed,'status',tripRevision,false,requestedAt);
            if(ghostProbe&&ghostProbe!==probe){ghostProbe.refresh=refresh;syncGhost()}
          }else noteGhostDelivery(observed,'status');
        }
      }catch(e){/* Ordinary conversation refresh remains available. */}
      finally{
        probe.reading=false;probe.controller=null;
        if(ghostProbe===probe)syncGhost();
      }
    },delay);
  }
  function isGhostDismissed(draft){
    return typeof draft?.ghost_version==='string'&&/^[a-f0-9]{64}$/.test(draft.ghost_version)&&dismissedSuggestions.has(ghostKey(S.current,draft));
  }
  function dismissGhost(key){
    dismissedSuggestions.add(key);
    if(dismissedSuggestions.size>100)dismissedSuggestions.delete(dismissedSuggestions.values().next().value);
  }
  function invalidateTripGhost({external=false}={}){
    ++tripRevision;
    // A confirmed save can precede the next ready version.
    window.WorkspaceV2Conversation?.markGhostProfileSaved?.();
    // A local save supersedes the old version. For an external save the
    // detail may already carry its successor, so allow a fresh server check.
    const draft=S.detail?.draft_suggestion;
    if(!external&&draft?.ghost_version)dismissGhost(ghostKey(S.current,draft));
    resetGhostProbe();
    if(S.detail){S.detail.draft_suggestion=null;S.detail.ghost_pending=false}
    syncGhost();
  }
  function syncGhost(){if(renderGhost())schedule();scheduleGhostProbe()}
  function acceptGhost({focus=true}={}){
    const suggestion=currentSuggestion();if(!suggestion)return false;
    reportVisibleGhost('accept');
    reply.value=suggestion.text;
    reply.dispatchEvent(new Event('input',{bubbles:true}));
    window.WorkspaceV2Conversation?.rememberAcceptedGhost?.(suggestion.version);
    acceptedGhost=suggestion;
    reportGhost('accepted',suggestion);
    if(focus)reply.focus({preventScroll:true});
    reply.setSelectionRange(reply.value.length,reply.value.length,'none');
    if(focus)revealCaret();
    return true;
  }
  // A refresh can replace the offer under a finger without replacing the button.
  ghost.addEventListener('pointerdown',()=>{ghostPress={changed:false}});
  ghost.addEventListener('pointercancel',()=>{ghostPress=null});
  function clickGhost(event){
    // Touch can retarget a tap that began on the empty textarea.
    const press=ghostPress;ghostPress=null;
    if(event.detail&&(!press||press.changed))return;
    acceptGhost({focus:event.currentTarget===ghostAccept});
  }
  ghostAccept.addEventListener('click',clickGhost);
  ghostTap.addEventListener('mousedown',event=>event.preventDefault());
  ghostTap.addEventListener('click',clickGhost);
  reply.addEventListener('compositionstart',()=>{syncEdits();imeScope=context();composing=true;syncGhost()});
  reply.addEventListener('compositionend',()=>{
    // A final insertCompositionText can arrive after compositionend. Keep
    // its original scope even if the chat switch happens after compositionend.
    if(imeScope&&sameContext(imeScope))rememberEdit();
    composing=false;syncGhost();
  });
  reply.addEventListener('beforeinput',event=>{
    if(narrow.matches&&event.cancelable&&!event.isComposing&&event.inputType==='insertText'&&event.data===' '&&acceptGhost())event.preventDefault();
  });
  reply.addEventListener('keydown',event=>{
    if(event.defaultPrevented||event.isComposing||event.repeat||event.shiftKey||event.altKey||event.ctrlKey||event.metaKey)return;
    const suggestion=currentSuggestion();if(!suggestion)return;
    if(event.key==='Escape'){
      dismissGhost(suggestion.key);
      syncGhost();
    }else if(narrow.matches?event.key===' ':['Tab','ArrowRight'].includes(event.key))acceptGhost();
    else return;
    event.preventDefault();event.stopImmediatePropagation();
  },true);
  document.addEventListener('visibilitychange',()=>{
    if(document.hidden&&ghostProbe){
      clearTimeout(ghostProbe.timer);ghostProbe.timer=0;
      ++ghostProbe.epoch;
      ghostProbe.controller?.abort();
      // One extra check per open conversation/message, even after the last slot.
      ghostProbe.resume=!ghostProbe.resumed;
    }
    syncGhost();
  });
  if(typeof MutationObserver==='function'){
    const observer=new MutationObserver(syncGhost),media=$('mediaSelection'),root=$('workspaceRoot');
    if(media)observer.observe(media,{attributes:true,childList:true});
    // The mobile card covers the composer without moving it out of the viewport.
    // Back can reveal the same detail without a refresh or an intersection change.
    if(root)observer.observe(root,{attributes:true,attributeFilter:['data-mobile-screen']});
  }
  function ghostSuggestion(){return !ghost.hidden?ghost:reply.value===''?main.querySelector('.aiSuggestionGhost:not([hidden])'):null}
  function positionGhost(){
    const overlay=ghostSuggestion();if(!overlay)return;
    overlay.style.height=reply.getBoundingClientRect().height+'px';
    if(overlay===ghost){
      ghost.style.top=reply.offsetTop+'px';ghost.style.left=reply.offsetLeft+'px';ghost.style.width=reply.offsetWidth+'px';
      const style=getComputedStyle(reply);
      for(const key of measureProperties)ghostText.style[key]=style[key];
      ghostText.style.borderWidth=style.borderWidth;
    }
  }
  function resize(){
    syncEdits();
    const transcript=window.WorkspaceV2Jump,position=transcript?.capture();
    fitViewport();renderGhost();
    if(view){sizeDialog();reply.style.height='';positionGhost();preserveVisibleCaret();transcript?.restore(position,{preserveScroll:true});return true}
    if(form.classList.contains('hidden')){form.classList.remove('m2ReplyAnimate');sizingContext=null;return true}
    const current=context(),same=sizingContext&&Object.keys(current).every(key=>current[key]===sizingContext[key]);
    if(!same)form.classList.remove('m2ReplyAnimate');
    sizingContext=current;
    const style=getComputedStyle(reply),line=parseFloat(style.lineHeight)||22;
    const padding=parseFloat(style.paddingTop)+parseFloat(style.paddingBottom),border=parseFloat(style.borderTopWidth)+parseFloat(style.borderBottomWidth);
    const height=Math.min(window.visualViewport?.height||innerHeight,zone.getBoundingClientRect().height||innerHeight);
    const minimum=line+padding+border;
    const saved=selection(),surfaceStyle=getComputedStyle(surface),actionStyle=getComputedStyle(actions);
    const px=value=>parseFloat(value)||0,gap=px(surfaceStyle.columnGap)||5;
    const controls=[...actions.children].filter(el=>el.getBoundingClientRect().width>0);
    // The expand button's auto margin is elastic space, not intrinsic width.
    const actionWidth=controls.reduce((sum,el)=>sum+el.getBoundingClientRect().width,0)+Math.max(0,controls.length-1)*px(actionStyle.columnGap);
    const actionHeight=Math.max(0,...controls.map(el=>el.getBoundingClientRect().height));
    const left=px(surfaceStyle.paddingLeft),right=px(surfaceStyle.paddingRight),top=px(surfaceStyle.paddingTop),bottom=px(surfaceStyle.paddingBottom);
    const surfaceBorder=px(surfaceStyle.borderTopWidth)+px(surfaceStyle.borderBottomWidth),width=surface.clientWidth-left-right;
    form.style.setProperty('--m2-reply-actions-width',Math.ceil(actionWidth)+'px');
    form.style.setProperty('--m2-reply-actions-height',actionHeight+'px');
    form.style.setProperty('--m2-reply-surface-y',(top+bottom+surfaceBorder)+'px');
    form.style.setProperty('--m2-reply-surface-left',left+'px');
    form.style.setProperty('--m2-reply-surface-right',right+'px');
    form.style.setProperty('--m2-reply-surface-bottom',bottom+'px');
    form.style.setProperty('--m2-reply-gap',gap+'px');
    // Measure plain text outside layout, never collapse the live textarea to
    // zero. This preserves native selection and avoids clamping the transcript.
    styleMeasure(style);
    const overlay=ghostSuggestion(),suggested=overlay===ghost?ghostText.textContent:overlay?.querySelector('.aiSuggestionText')?.textContent||'';
    const ghostFooter=suggested?((overlay===ghost?ghostAccept:overlay.querySelector('.aiSuggestionActions'))?.getBoundingClientRect().height||0)+10:0;
    const details=[...main.children].filter(el=>el!==reply&&el!==ghost&&!el.classList.contains('aiSuggestionGhost'));
    let multiline,desired;
    try{
      // Suggested text is presentation only. The native draft remains empty
      // until an explicit Tab/click passes the existing fresh-context checks.
      measure.textContent=(suggested||reply.value)+'\u200b';
      // Keep phone typing full width from the first character. Controls stay
      // below the draft, so wrapping or Return only changes its height.
      const narrow=window.matchMedia('(max-width:740px)').matches;
      measure.style.width=Math.max(40,narrow?width:width-actionWidth-gap)+'px';
      multiline=narrow||!!suggested||measure.scrollHeight+border>minimum+line*.4||reply.value.includes('\n')||details.some(el=>el.getBoundingClientRect().height>0);
      form.classList.toggle('m2ReplyMultiline',multiline);
      measure.style.width=Math.max(40,multiline?width:width-actionWidth-gap)+'px';
      desired=measure.scrollHeight+border+ghostFooter;
    }finally{
      // Keep no reply text in presentation DOM between synchronous measurements,
      // including when account recovery hides the form before its next resize.
      measure.textContent='';
    }
    // Search, history errors and other in-flow panels consume the same viewport
    // as the header. Reserve their actual height before growing the draft.
    const panels=[...zone.children].reduce((sum,el)=>{
      if(el===form||el.id==='messages')return sum;
      const css=getComputedStyle(el);
      if(css.position==='absolute'||css.position==='fixed')return sum;
      const rect=el.getBoundingClientRect();
      return rect.height?sum+rect.height+px(css.marginTop)+px(css.marginBottom):sum;
    },0);
    const extras=details.reduce((sum,el)=>{const rect=el.getBoundingClientRect();if(!rect.height)return sum;const css=getComputedStyle(el);return sum+rect.height+px(css.marginTop)+px(css.marginBottom)},0);
    const chrome=form.getBoundingClientRect().height-surface.getBoundingClientRect().height+top+bottom+surfaceBorder+extras+(multiline?actionHeight+gap:Math.max(0,actionHeight-minimum));
    const reserve=Math.min(160,height*.3),room=height-panels-chrome-reserve;
    const proportion=Math.max(minimum+line*(height<=540?2:4),height*.38-chrome);
    const rows=Math.max(1,Math.min(12,Math.floor((Math.min(room,proportion)-padding-border)/line)));
    const maximum=rows*line+padding+border;
    reply.style.height=Math.ceil(Math.max(minimum,Math.min(desired,maximum)))+'px';
    positionGhost();
    reply.scrollTop=saved.top;reply.scrollLeft=saved.left;
    preserveVisibleCaret();
    transcript?.restore(position,{preserveScroll:true});
    if(!same){
      cancelAnimationFrame(motionFrame);
      motionFrame=requestAnimationFrame(()=>{if(!view&&sameContext(current)&&!form.classList.contains('hidden'))form.classList.add('m2ReplyAnimate')});
    }
    return true;
  }
  function schedule(){if(!scheduled)scheduled=requestAnimationFrame(()=>{scheduled=0;resize()})}
  function close(restoreFocus=true){
    const previous=view;if(!previous)return;
    const saved=selection(),current=sameContext(previous.context)&&!unavailable();
    view=null;form.classList.remove('m2ReplyAnimate');sizingContext=null;home.after(form);dialog.close();expand.setAttribute('aria-expanded','false');$('m2ReplyEditorRecipient').textContent='';
    window.WorkspaceV2Mobile?.closeOverlay('reply-editor');
    // A desktop editor can become mobile while open. Return to its canonical
    // conversation screen rather than leaving the live draft offscreen.
    const mobile=window.WorkspaceV2Mobile;
    if(restoreFocus&&current&&mobile?.isMobile()&&mobile.getScreen()!=='conversation')mobile.conversationOpened(S.current,{historyMode:'replace'});
    resize();restoreSelection(saved,restoreFocus&&current);
  }
  function sync(){
    if(window.WorkspaceV2Conversation?.hasReadAccess?.()===false)resetGhostProbe();
    syncEdits();
    if(view&&(!sameContext(view.context)||unavailable()))close(false);
    expand.disabled=!!reply.disabled||!!unavailable();syncGhost();
    if(view)$('m2ReplyEditorRecipient').textContent=[S.detail.conversation.display_name||'Клиент',String(S.detail.conversation.channel||'').toUpperCase()].filter(Boolean).join(' · ');
    if(!view)schedule();
  }
  function open(){
    if(view||reply.disabled||unavailable())return;
    if(window.WorkspaceV2Mobile?.openOverlay('reply-editor',()=>close())===false)return;
    const saved=selection();view={context:context()};
    form.classList.remove('m2ReplyAnimate');
    dialog.querySelector('.m2ReplyEditorBody').appendChild(form);
    sync();sizeDialog();reply.style.height='';
    dialog.showModal();expand.setAttribute('aria-expanded','true');restoreSelection(saved,true);
    positionGhost();
  }
  expand.addEventListener('click',open);
  $('m2ReplyCollapse').addEventListener('click',()=>close());
  dialog.addEventListener('cancel',event=>{event.preventDefault();close()});
  dialog.addEventListener('close',()=>{if(view&&!dialog.open)close()});
  dialog.addEventListener('keydown',event=>{
    // The canonical emoji handler consumes Escape before the dialog's native
    // cancel action. Textarea Ctrl/Command+Enter still reaches its one submit.
    if(event.key!=='Escape')event.stopPropagation();
  });
  window.addEventListener('resize',schedule);
  window.visualViewport?.addEventListener('resize',schedule);
  window.visualViewport?.addEventListener('scroll',schedule);
  window.addEventListener('pagehide',()=>{close(false);edits=pendingHistory=imeScope=null;composing=false});
  window.addEventListener('pageshow',syncEdits);
  if(typeof ResizeObserver==='function'){
    const observer=new ResizeObserver(schedule);observer.observe(zone);observer.observe(form);
    // Opening a panel can change only the transcript, leaving zone/form sizes
    // unchanged until the draft is resized against the new available space.
    if($('messages'))observer.observe($('messages'));
  }
  function settleGhostEvents(conversationId){
    const key=ghostKey(conversationId,S.detail?.draft_suggestion);
    const pending=reportedGhostEvents.get(key)?.sent;
    if(!pending)return;
    // Audit acknowledgement is best-effort. It cannot strand a human send.
    return new Promise(resolve=>{
      const timer=setTimeout(resolve,350);
      pending.finally(()=>{clearTimeout(timer);resolve()});
    });
  }
  window.WorkspaceV2ReplyEditor={resize,sync,close,syncGhost,settleGhostEvents,receiveGhostDetail,ghostReadReceipt,invalidateTripGhost,isGhostDismissed,get tripRevision(){return tripRevision}};
  sync();
})();
