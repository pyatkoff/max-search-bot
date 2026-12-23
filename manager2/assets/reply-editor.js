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
    dismissReplyPreview();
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
    dismissReplyPreview();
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
  const preview=document.createElement('section'),previewLabel=document.createElement('strong'),previewText=document.createElement('div');
  preview.className='m2ReplyGhostPreview aiDraftSuggestion';preview.hidden=true;preview.setAttribute('role','status');
  previewLabel.className='aiSuggestionHead';previewLabel.textContent='Подсказка к новому сообщению';
  previewText.className='aiSuggestionText';previewText.style.color='inherit';
  const decisionNotice=document.createElement('div');
  decisionNotice.className='m2ReplyGhostDecision aiDraftSuggestion';decisionNotice.hidden=true;decisionNotice.setAttribute('role','status');
  const decisions=new Map([
    ['check_offer','Сверьте условия предложения перед ответом'],
    ['prepare_selection','Подготовьте подборку по условиям клиента'],
    ['no_contact','Сейчас писать клиенту не нужно'],
    ['review','Проверьте запрос перед ответом']
  ]);
  preview.append(previewLabel,previewText);surface.before(preview,decisionNotice);

  let ghostExpiry=0,ghostTimer=0,composing=false,acceptedGhost=null,ghostProbe=null;
  // Servers without the lightweight watch keep the bounded legacy status reads.
  const legacyGhostDelays=[500,900,1400,2100,3000];
  const reportedGhostEvents=new Map();
  let renderedGhostKey=null,ghostAppearance=0,ghostPress=null;
  // The viewing interval belongs to the chat, not a particular question or
  // detail request. Typing and refreshing the same chat keep it running.
  let foreground=null;
  function foregroundKey(){
    if(!activeChat()||!document.hasFocus?.()||!window.WorkspaceV2Conversation?.hasReadAccess?.()
      ||ghostProbe?.blocked&&sameContext(ghostProbe.scope))return null;
    return JSON.stringify([S.manager.id,S.authGeneration,Number(S.current)]);
  }
  function syncForeground(){
    const key=foregroundKey();
    if(!key)foreground=null;
    else if(foreground?.key!==key)foreground={key,since:performance.now()};
  }
  function foregroundDuration(){
    if(!foreground||foreground.key!==foregroundKey())return;
    const elapsed=performance.now()-foreground.since;
    if(Number.isFinite(elapsed)&&elapsed>=0)return Math.min(60000,Math.floor(elapsed));
  }
  function ghostKey(conversationId,draft){
    return JSON.stringify([S.manager?.id,S.authGeneration,Number(conversationId),draft?.last_tourist_message_id,draft?.ghost_id]);
  }
  function sameGhost(suggestion){
    return sameContext(suggestion.scope)&&!unavailable()&&!S.detail?.owner_read&&!S.detail?.supervisor_read
      &&ghostKey(S.current,S.detail?.draft_suggestion)===suggestion.key
      &&Number(S.detail?.messages?.at(-1)?.id)===suggestion.latestMessageId&&Date.now()<suggestion.expires;
  }
  function ghostRecord(key){
    let record=reportedGhostEvents.get(key);
    if(!record){
      record={confirmed:new Set()};
      reportedGhostEvents.set(key,record);
      if(reportedGhostEvents.size>100)reportedGhostEvents.delete(reportedGhostEvents.keys().next().value);
    }
    return record;
  }
  async function sendGhostEvent(event,suggestion,current,fields){
    const controller=typeof AbortController==='function'?new AbortController():null;
    const timer=controller&&setTimeout(()=>controller.abort(),3000);
    try{
      const result=await api('ghost_text_event',{
        event,cabinet:'manager2',conversation_id:suggestion.conversationId,
        message_id:suggestion.messageId,ghost_id:suggestion.ghostId,...fields
      },{isCurrent:current,signal:controller?.signal});
      return result?.ok&&result.recorded===true;
    }catch{return false}
    finally{clearTimeout(timer)}
  }
  function ghostDiagnostics(){
    return S.detail?.ghost_diagnostics===true&&!draftUnavailable()&&!S.logoutPending
      &&!S.detail.owner_read&&!S.detail.supervisor_read&&window.WorkspaceV2Conversation?.hasReadAccess?.()
      &&!(ghostProbe?.blocked&&sameContext(ghostProbe.scope));
  }
  const observedQuestions=new Set();
  function rememberQuestion(messageId){
    const key=JSON.stringify([foreground.key,messageId]);
    if(observedQuestions.has(key))return false;
    observedQuestions.add(key);
    if(observedQuestions.size>100)observedQuestions.delete(observedQuestions.values().next().value);
    return true;
  }
  function unansweredQuestionId(){
    // A service click or handoff greeting can follow the incoming message.
    // Only the server can verify its underlying metadata.
    const messages=S.detail.messages||[];
    for(let i=messages.length-1;i>=0;i--){
      const message=messages[i];
      if(message.sender_type==='manager')return;
      if(message.sender_type==='customer'&&message.direction!=='outbound'&&!message.service_action)return Number(message.id);
    }
  }
  function observeQuestion(){
    if(!foreground||!ghostDiagnostics())return;
    const messageId=unansweredQuestionId();
    if(!Number.isSafeInteger(messageId)||messageId<1)return;
    const foreground_ms=foregroundDuration();
    if(foreground_ms===undefined||!rememberQuestion(messageId))return;
    const scope=context();
    const current=()=>ghostDiagnostics()&&sameContext(scope)&&unansweredQuestionId()===messageId;
    void sendGhostEvent('observed',{conversationId:scope.conversationId,messageId},current,{foreground_ms});
  }
  // Single attempts outside the receipt chain. A diagnostic must never hold
  // up a display receipt, acceptance, edit or human send.
  function observeGhost(suggestion,reason){
    if(!suggestion?.ghostId||!ghostDiagnostics())return;
    const record=ghostRecord(suggestion.key);
    if(record.appearance!==undefined||record.blocked)return;
    // Opening a conversation synchronously replaces the transcript, composer,
    // saved reply and mobile screen. Keep the receipt instant, but never
    // attribute the previous chat's editor state to the newly opened one.
    record.receivedAt??=performance.now();
    record.reason=reason;
    if(record.measuring||record.received&&!reason)return;
    record.measuring=true;
    queueMicrotask(()=>{
      record.measuring=false;
      const current=()=>ghostDiagnostics()&&sameContext(suggestion.scope)
        &&Number(S.detail.messages?.at(-1)?.id)===suggestion.latestMessageId
        &&(!S.detail.draft_suggestion||ghostKey(S.current,S.detail.draft_suggestion)===suggestion.key);
      if(!current())return;
      if(!record.received){
        record.received=true;
        const foreground_ms=foregroundDuration();
        if(foreground_ms!==undefined)rememberQuestion(suggestion.messageId);
        void sendGhostEvent('received',suggestion,current,{foreground_ms});
      }
      if(!record.reason||record.appearance!==undefined)return;
      // A pending media read does not prove that the manager attached a file.
      if(record.reason==='media'&&window.WorkspaceV2Media?.isRestoring?.())return;
      record.blocked=true;
      void sendGhostEvent('blocked',suggestion,current,{reason:record.reason});
    });
  }
  function reportGhost(event,suggestion,accepting=false){
    // Older detail responses can still be displayed, but cannot identify a version.
    if(!suggestion.ghostId)return;
    const record=ghostRecord(suggestion.key);
    if(record.confirmed.has(event))return;
    if(event==='shown'){
      if(record.appearance===ghostAppearance&&!accepting)return;
      // Capture even an unknown duration once. A network retry must never
      // count time spent waiting for a receipt as time before first display.
      if(record.appearance===undefined){
        record.foregroundMs=foregroundDuration();
        if(ghostDiagnostics()&&record.receivedAt!==undefined){
          const elapsed=performance.now()-record.receivedAt;
          if(Number.isFinite(elapsed)&&elapsed>=0)record.renderMs=Math.min(3600000,Math.floor(elapsed));
        }
      }
      record.appearance=ghostAppearance;
    }
    // Serialize the receipts. A successful response may still mean that the
    // event was not recorded. Retry once, only for the same manager and draft.
    const current=()=>sameGhost(suggestion);
    const sent=Promise.resolve(record.pending).then(async()=>{
      if(record.confirmed.has(event))return;
      if(event==='accepted'&&!record.confirmed.has('shown'))return;
      if(event==='edited'&&!record.confirmed.has('accepted'))return;
      for(let attempt=0;attempt<2&&current();attempt++){
        const fields=event==='shown'?{foreground_ms:record.foregroundMs,render_ms:ghostDiagnostics()?record.renderMs:undefined}:{};
        if(await sendGhostEvent(event,suggestion,current,fields)){record.confirmed.add(event);return}
      }
      if(event==='shown'&&!record.visible&&current()&&ghostDiagnostics()){
        record.visible=true;
        void sendGhostEvent('visible',suggestion,()=>current()&&ghostDiagnostics(),{render_ms:record.renderMs});
      }
    }).finally(()=>{if(record.pending===sent)record.pending=null});
    record.pending=sent;
  }
  reply.addEventListener('input',event=>{
    if(!event.isTrusted||!acceptedGhost)return;
    if(!sameGhost(acceptedGhost)){acceptedGhost=null;return}
    if(reply.value!==acceptedGhost.text){
      reportGhost('edited',acceptedGhost);
      acceptedGhost=null;
    }
  });
  function activeChat(){
    const mobile=window.WorkspaceV2Mobile;
    return !unavailable()&&!S.logoutPending&&!S.detail?.owner_read&&!S.detail?.supervisor_read&&!document.hidden
      &&(!mobile?.isMobile()||mobile.getScreen?.()==='conversation');
  }
  function ghostChatBlock(){
    if(!activeChat())return document.hidden?'hidden':'inactive';
    if(reply.disabled)return 'editor';
  }
  function ghostChatActive(){return !ghostChatBlock()}
  function dismissReplyPreview(){
    if(ghostProbe?.previewState==='shown')ghostProbe.previewState=null;
  }
  function ghostInputBlocked(){
    const reason=ghostChatBlock();
    if(reason)return reason;
    if(composing)return 'typing';
    if(window.WorkspaceV2Media?.hasFile()||window.WorkspaceV2Media?.isRestoring?.()||$('replyFile')?.files?.length)return 'media';
  }
  function ghostEditorBlocked(){
    const reason=ghostInputBlocked();
    if(reason)return reason;
    if(reply.value!==''&&(!ghostProbe?.previewState||!sameContext(ghostProbe.scope)
      ||Number(S.detail.messages?.at(-1)?.id)!==ghostProbe.latestId||window.WorkspaceV2Conversation.aiDraftPreview?.()))return 'typing';
  }
  function readySuggestion(draft){
    if(draft?.state!=='ready'||draft.next_action==='no_contact'
      ||typeof draft.draft!=='string'||!draft.draft.trim())return null;
    const latest=S.detail.messages?.at(-1),latestId=Number(latest?.id);
    const id=draft.last_tourist_message_id;
    if(!Number.isSafeInteger(id)||id<1||!Number.isSafeInteger(latestId))return null;
    if(draft.latest_message_id===undefined){
      if(latest.sender_type!=='customer'||id!==latestId)return null;
    }else if(draft.latest_message_id!==latestId||id>latestId)return null;
    const ghostId=draft.ghost_id;
    if(ghostId!=null&&(typeof ghostId!=='string'||!/^[a-f0-9]{64}$/.test(ghostId)))return null;
    const key=ghostKey(S.current,draft);
    // The automatic reply stays current until the next inbound message.
    const expires=draft.expires_at==='9999-12-31 23:59:59'?Infinity:window.ManagerTime.parse(draft.expires_at)?.getTime();
    if(!(expires>Date.now()))return null;
    return {text:draft.draft,key,ghostId,expires,scope:context(),conversationId:Number(S.current),messageId:id,latestMessageId:latestId};
  }
  function currentSuggestion(allowPreview=false){
    // Keyboard and acceptance paths only ever see an empty native composer.
    if(!allowPreview&&reply.value!=='')return null;
    const suggestion=readySuggestion(S.detail?.draft_suggestion);
    if(!suggestion)return null;
    observeGhost(suggestion);
    const reason=ghostEditorBlocked()
      ||(ghostProbe?.staleId===suggestion.latestMessageId&&sameContext(ghostProbe.scope)&&'stale')
      ||(reply.value!==''&&(!suggestion.ghostId||suggestion.messageId!==ghostProbe?.questionId)&&'typing')
      ||(dismissedSuggestions.has(suggestion.key)&&'dismissed');
    if(!reason)return suggestion;
    observeGhost(suggestion,reason);
    return null;
  }
  let visibilityFrame=0;
  function checkGhostAfterLayout(){
    if(visibilityFrame||ghost.hidden&&preview.hidden)return;
    visibilityFrame=requestAnimationFrame(()=>{
      const appearance=ghostAppearance;
      visibilityFrame=requestAnimationFrame(()=>{
        visibilityFrame=0;
        if(appearance===ghostAppearance)reportVisibleGhost();
        else checkGhostAfterLayout();
      });
    });
  }
  // Closing a modal or changing a parent's visibility need not change the
  // intersection. Watch only the covering element and its ancestors.
  const coverObserver=typeof MutationObserver==='function'?new MutationObserver(checkGhostAfterLayout):null;
  function watchCover(node){
    for(;node&&coverObserver;node=node.parentElement){
      coverObserver.observe(node,{childList:true,attributes:true,attributeFilter:['class','style','hidden','open','data-mobile-screen']});
    }
  }
  function ghostTextVisible(text){
    if(text.checkVisibility?.({checkOpacity:true,checkVisibilityCSS:true})===false
      ||getComputedStyle(text).visibility!=='visible')return false;
    // The buttons can remain visible when the suggestion text is clipped.
    // Test a painted line against the viewport and overlays covering the editor.
    const box=text.getBoundingClientRect(),viewport=window.visualViewport;
    const x=viewport?.offsetLeft||0,y=viewport?.offsetTop||0;
    const range=document.createRange();range.selectNodeContents(text);
    for(const line of range.getClientRects()){
      const left=Math.max(line.left,box.left,x),right=Math.min(line.right,box.right,x+(viewport?.width||innerWidth));
      const top=Math.max(line.top,box.top,y),bottom=Math.min(line.bottom,box.bottom,y+(viewport?.height||innerHeight));
      if(right<=left||bottom<=top)continue;
      const hit=document.elementFromPoint((left+right)/2,(top+bottom)/2);
      if(text===previewText?hit===text:hit===reply||ghost.contains(hit))return true;
      watchCover(hit);
    }
    return false;
  }
  function reportVisibleGhost(accepting=false){
    coverObserver?.disconnect();
    const suggestion=currentSuggestion(!accepting),text=reply.value===''?ghostText:previewText;
    if(!suggestion||text.parentElement.hidden||renderedGhostKey!==suggestion.key||text.textContent!==suggestion.text)return;
    if(!ghostTextVisible(text)){watchCover(text);observeGhost(suggestion,'covered');return}
    coverObserver?.disconnect();
    if(text===previewText)ghostProbe.previewState='shown';
    reportGhost('shown',suggestion,accepting);
    return suggestion;
  }
  if(typeof IntersectionObserver==='function'){
    const observer=new IntersectionObserver(entries=>{
      if(entries.some(entry=>entry.isIntersecting))checkGhostAfterLayout();
    });
    observer.observe(ghostText);observer.observe(previewText);
  }
  function setGhostText(container,node,text){
    // The composer observes hidden attributes throughout its subtree.
    const hidden=!text;
    if(node.textContent===text&&container.hidden===hidden)return false;
    node.textContent=text;node.scrollTop=0;
    if(container.hidden!==hidden)container.hidden=hidden;
    return true;
  }
  function renderGhost(){
    const suggestion=currentSuggestion(true),text=suggestion?.text||'',readOnly=reply.value!=='';
    if(suggestion&&!readOnly&&ghostProbe)ghostProbe.previewState=null;
    const key=suggestion?.key??null,keyChanged=renderedGhostKey!==key;
    const inlineChanged=setGhostText(ghost,ghostText,readOnly?'':text);
    const previewChanged=setGhostText(preview,previewText,readOnly?text:'');
    const advice=ghostProbe?.decision&&!ghostInputBlocked()&&!S.detail.draft_suggestion&&sameContext(ghostProbe.scope)
      &&Number(S.detail.messages?.at(-1)?.id)===ghostProbe.latestId?ghostProbe.decision.label:'';
    const decisionChanged=setGhostText(decisionNotice,decisionNotice,advice?'Ghost · '+advice:'');
    const changed=inlineChanged||previewChanged;
    if(ghostPress&&(changed||keyChanged))ghostPress.changed=true;
    if(!suggestion)coverObserver?.disconnect();
    if(suggestion&&keyChanged)++ghostAppearance;
    renderedGhostKey=key;
    if(suggestion&&(keyChanged||changed))checkGhostAfterLayout();
    const expires=suggestion?.expires||0;
    if(expires!==ghostExpiry){
      clearTimeout(ghostTimer);ghostExpiry=expires;
      if(expires&&Number.isFinite(expires))ghostTimer=setTimeout(syncGhost,Math.min(expires-Date.now(),2147483647));
    }
    return changed||decisionChanged;
  }
  function stopGhostProbe(){
    const probe=ghostProbe;ghostProbe=null;
    clearTimeout(probe?.timer);probe?.controller?.abort();
  }
  function ghostQuestion(detail){
    // A handoff greeting can follow the customer. Reads stay pinned to
    // the latest ID and only a server-confirmed reply to this question fits.
    const last=detail.messages?.at(-1);
    return last?.sender_type==='ai'?detail.messages.at(-2):last;
  }
  function pendingQuestionTiming(detail,newQuestion,question){
    const now=performance.now(),timing={observedAt:newQuestion?now:null,waitUntil:0};
    if(detail.ghost_watch!==true||detail.ghost_pending!==true||detail.draft_suggestion)return timing;
    if(question?.sender_type!=='customer')return timing;
    // The pending flag is already bounded by the server. Never infer a timezone
    // from a bare DB date. Allow one second of clock skew in either direction
    // and up to 999 ms truncated from the server's whole-second UTC receipt.
    const stamp=question.created_at;
    if(typeof stamp!=='string'||!stamp.endsWith('Z')){
      timing.observedAt=now;
      if(newQuestion)timing.waitUntil=now+6000;
      return timing;
    }
    const age=Date.now()-window.ManagerTime.parse(stamp)?.getTime();
    // A delayed live detail can arrive near the deadline. Count its known
    // age too, so it does not restart the quick window from zero.
    if(age>=-1000&&(newQuestion||age<5000))timing.observedAt=now-Math.max(0,age-1000-999);
    // Reopening a chat must not buy another six seconds of server waits.
    if(age>=-1000&&age<6000)timing.waitUntil=now+6000-Math.max(0,age);
    return timing;
  }
  function scheduleGhostProbe(){
    const detail=S.detail,live=detail?.ghost_watch===true,latestId=Number(detail?.messages?.at(-1)?.id??0);
    if(!ghostChatActive()||!Number.isSafeInteger(latestId)||latestId<0)return stopGhostProbe();
    const scope=context(),key=JSON.stringify([scope,latestId,live]),question=ghostQuestion(detail);
    if(ghostProbe?.key!==key){
      const questionId=question?.sender_type==='customer'?Number(question.id):0;
      const newQuestion=live&&ghostProbe?.live&&questionId>ghostProbe.latestId&&sameContext(ghostProbe.scope);
      // A reply started before the first display can get a read-only preview.
      // After an inline display or the first preview edit typing still wins.
      const previewState=newQuestion&&!ghostInputBlocked()&&!window.WorkspaceV2Conversation.aiDraftPreview?.()
        ?(reply.value?'typing':'empty'):null;
      const timing=pendingQuestionTiming(detail,newQuestion,question);
      stopGhostProbe();
      ghostProbe={key,scope,live,latestId,questionId,previewState,next:0,timer:0,reading:false,rechecked:false,failures:0,
        ...timing,openingPending:!newQuestion&&timing.waitUntil>0,shortChecks:0};
    }
    const probe=ghostProbe;
    // A background job may already be running when the manager opens the
    // chat. Arm a preview once for an initially empty, freshly restored editor.
    if(probe.openingPending&&!window.WorkspaceV2Media?.isRestoring?.()){
      probe.openingPending=false;
      if(performance.now()<probe.waitUntil&&detail.ghost_pending&&!detail.draft_suggestion&&!reply.value
        &&!ghostInputBlocked()&&!window.WorkspaceV2Conversation.aiDraftPreview?.())probe.previewState='empty';
    }
    if(detail.draft_suggestion||probe.decision&&(probe.decision.id!==question?.id||probe.decision.input!==question?.text))probe.decision=null;
    if(probe.blocked||probe.reading)return;
    const pending=()=>latestId>0&&!probe.decision&&S.detail?.ghost_pending&&!S.detail.draft_suggestion&&!ghostEditorBlocked();
    const canWait=()=>live&&performance.now()<probe.waitUntil&&probe.emptySnapshot!==S.detail&&pending();
    const firstFocused=live&&!probe.failures&&foreground&&!foreground.watched;
    let remaining=Infinity;
    if(probe.timer){
      // Bring the existing watch forward once on focus, or when the initial
      // attachment restore finishes empty. Repeated syncs keep the same timer.
      if(!(firstFocused&&probe.scheduledView!==foreground)&&!(probe.restoring&&pending()))return;
      remaining=Math.max(0,probe.due-performance.now());
      clearTimeout(probe.timer);
    }
    probe.scheduledView=foreground;
    probe.restoring=live&&probe.startedAt===undefined&&probe.observedAt!==null&&window.WorkspaceV2Media?.isRestoring?.();
    if(!live&&(!pending()||probe.next>=legacyGhostDelays.length))return;
    const current=()=>ghostProbe===probe&&sameContext(scope)&&ghostChatActive()
      &&Number(S.detail.messages?.at(-1)?.id??0)===latestId&&(live?S.detail.ghost_watch===true:pending());
    // A held status belongs to one focused interval, even across blur/refocus
    // on the same conversation. Capture the snapshot at dispatch, not at scheduling.
    let included=null,decisionRequest=null;
    const canApply=()=>!ghostEditorBlocked()&&(!included
      ||included.view===foreground&&included.view.key===foregroundKey()&&included.typing===!!reply.value);
    // A held status can arrive after typing or a file selection. Measure only
    // a verified version from the same snapshot, without applying it.
    const blockedStatus=(snapshot,status)=>{
      if(!ghostDiagnostics()||snapshot!==S.detail||snapshot.draft_suggestion||status?.ok!==true
        ||status.ghost_pending!==false||status.draft_suggestion?.latest_message_id!==latestId)return;
      const reason=ghostEditorBlocked()||(included?.typing!==!!reply.value?'typing':'inactive');
      observeGhost(readySuggestion(status.draft_suggestion),reason);
    };
    const read=async action=>{
      const controller=probe.controller=typeof AbortController==='function'?new AbortController():null;
      const timer=controller&&setTimeout(()=>controller.abort(),3000);
      try{
        // A visible window can keep polling after blur. Check focus at dispatch.
        const watching=action==='ghost_watch';
        const focused=watching&&foreground&&foreground.key===foregroundKey();
        if(focused)foreground.watched=true;
        const askDecision=focused&&latestId>0&&!S.detail.draft_suggestion&&!probe.decision;
        if(askDecision)decisionRequest={detail:S.detail,view:foreground};
        const wait=focused&&canWait();
        if(wait)included={detail:S.detail,view:foreground,typing:!!reply.value,input:ghostQuestion(S.detail)?.text};
        const result=await api(action,{conversation_id:scope.conversationId,latest_message_id:latestId,
          ...(watching?{cabinet:'manager2'}:{}),...(focused?{foreground:true}:{}),
          ...(askDecision?{include_decision:true}:{}),
          ...(wait?{await_ready:true,include_ghost_status:true}:{})},
          {isCurrent:current,signal:controller?.signal});
        probe.waited=wait&&result?.ok===true&&result.waited===true&&result.changed===false&&result.ready===false;
        return result;
      }finally{clearTimeout(timer);probe.controller=null}
    };
    // Only the visible conversation polls. Always wait for the prior request,
    // including any authorized detail/status read, before scheduling the next.
    const now=performance.now(),elapsed=probe.startedAt===undefined?0:now-probe.startedAt;
    // The same pending question keeps its original window across detail refreshes.
    const age=probe.observedAt===null?0:now-probe.observedAt;
    // Only shorten the gap after a real hold. Immediate or older responses
    // keep the existing polling budget even if they echo the waited flag.
    const renew=probe.waited&&canWait()&&document.hasFocus();
    const shortDelay=Math.max(renew?25:70,Math.ceil(160-elapsed));
    const quick=!probe.failures&&age>=2000&&age+shortDelay<=4800&&probe.shortChecks<18
      &&pending()&&document.hasFocus()&&probe.emptySnapshot!==detail;
    if(quick)++probe.shortChecks;
    const delay=probe.failures?Math.min(8000,900*2**Math.min(4,probe.failures-1))
      :Math.min(remaining,firstFocused||quick?shortDelay:Math.max(renew?25:100,(pending()?450:900)-elapsed));
    probe.due=now+delay;
    probe.timer=setTimeout(async()=>{
      probe.timer=0;
      if(!current())return;
      if(!live)++probe.next;
      probe.startedAt=performance.now();
      probe.reading=true;
      try{
        let observed,result;
        if(live){
          const watch=await read('ghost_watch');
          if(!current())return;
          const denied=watch?.http_status===403||watch?.http_status===404;
          if(denied||watch?.ok===true&&watch.changed===true){
            // Revoke the old overlay immediately, including while a previous
            // detail read is settling. Only Conversation may update the chat.
            probe.staleId=latestId;probe.blocked=denied;probe.decision=null;
            S.detail.draft_suggestion=null;S.detail.ghost_pending=false;
            if(renderGhost())schedule();
            if(!await window.WorkspaceV2Conversation.refreshVisible())++probe.failures;
            return;
          }
          if(watch?.ok!==true||watch.changed!==false||typeof watch.ready!=='boolean'){
            ++probe.failures;return;
          }
          probe.staleId=null;
          if(watch.ready)probe.decision=null;
          // A readiness miss alone never implies a decision. A verified
          // non-text answer is separate from the suggestion and its receipts.
          if(Object.hasOwn(watch,'decision')){
            if(decisionRequest&&decisionRequest.view===foreground&&foreground.key===foregroundKey()
              &&decisionRequest.detail===S.detail&&!S.detail.draft_suggestion&&!watch.ready&&decisions.has(watch.decision)
              &&Object.keys(watch).every(key=>['ok','changed','ready','decision'].includes(key)||key==='waited'&&watch.waited===true)){
              const input=ghostQuestion(S.detail);
              probe.decision={label:decisions.get(watch.decision),id:input?.id,input:input?.text};
            }
            probe.failures=0;return;
          }
          if(!watch.ready)probe.emptySnapshot=null;
          // The server reauthorizes a held response after waking up. Typing can
          // change its destination to a read-only preview in this same view.
          // An old hint, an edited input or a different snapshot must recheck.
          if(included&&!included.typing&&reply.value&&probe.previewState==='empty'&&watch.waited===true
            &&watch.ready&&included.detail===S.detail&&included.input===ghostQuestion(S.detail)?.text){
            const draft=watch.ghost_status?.draft_suggestion;
            if(draft?.latest_message_id===latestId&&draft.last_tourist_message_id===probe.questionId
              &&typeof draft.ghost_id==='string'&&/^[a-f0-9]{64}$/.test(draft.ghost_id))included.typing=true;
          }
          if(!watch.ready||!latestId||S.detail.draft_suggestion||probe.emptySnapshot===S.detail||!canApply()){
            if(watch.ready&&included&&probe.emptySnapshot!==S.detail)blockedStatus(included.detail,watch.ghost_status);
            probe.failures=0;return;
          }
          if(included&&Object.hasOwn(watch,'ghost_status')){
            observed=included.detail;
            result=watch.ghost_status;
            const draft=result?.draft_suggestion;
            if(result?.ok!==true||typeof result.ghost_pending!=='boolean'
              ||draft!==null&&(result.ghost_pending||draft?.state!=='ready'||draft.latest_message_id!==latestId)){
              ++probe.failures;return;
            }
          }
        }
        if(!result){
          // Older servers and ordinary watches supply only a readiness hint.
          observed=S.detail;
          result=await read('ghost_text_status');
        }
        if(!current())return;
        if(!canApply()){blockedStatus(observed,result);return}
        if(!result?.ok){++probe.failures;return}
        probe.failures=0;
        if(S.detail!==observed){
          // A concurrent refresh still says pending. Recheck once instead of
          // copying a ready result from the previous snapshot into the editor.
          if(probe.rechecked||S.detail.draft_suggestion||result.draft_suggestion?.state!=='ready'||result.draft_suggestion.latest_message_id!==latestId)return;
          probe.rechecked=true;
          observed=S.detail;
          result=await read('ghost_text_status');
          if(!current())return;
          if(!canApply()){blockedStatus(observed,result);return}
          if(S.detail!==observed||!result?.ok)return;
        }
        if(observed.draft_suggestion)return;
        if(result.draft_suggestion?.latest_message_id===latestId)observed.draft_suggestion=result.draft_suggestion;
        observed.ghost_pending=result.ghost_pending===true;
        // A ready job can contain no presentable text. Don't keep loading
        // its full context until a new snapshot or candidate appears.
        if(!observed.ghost_pending&&!observed.draft_suggestion)probe.emptySnapshot=observed;
      }catch(e){++probe.failures}
      finally{
        probe.reading=false;
        if(ghostProbe===probe)syncGhost();
      }
    },live?delay:legacyGhostDelays[probe.next]);
  }
  function syncGhost(){
    syncForeground();scheduleGhostProbe();if(renderGhost())schedule();
    // A focused receipt already proves the manager was viewing this question.
    if(S.detail?.ghost_diagnostics===true)queueMicrotask(observeQuestion);
  }
  function acceptGhost({focus=true}={}){
    const suggestion=reportVisibleGhost(true);if(!suggestion)return false;
    reply.value=suggestion.text;
    reply.dispatchEvent(new Event('input',{bubbles:true}));
    acceptedGhost=suggestion;
    reportGhost('accepted',suggestion);
    if(focus)reply.focus({preventScroll:true});
    reply.setSelectionRange(reply.value.length,reply.value.length,'none');
    if(focus)revealCaret();
    return true;
  }
  // The button survives refreshes while a pointer or Space is held. Keyboard
  // clicks have detail=0, as do direct assistive-technology activations.
  function beginGhostPress(event){
    if(!event.isTrusted)return;
    if(event.type==='keydown'){
      if(event.key!==' '&&event.key!=='Enter')return;
      if(event.repeat){event.preventDefault();return}
    }
    ghostPress={button:event.target,changed:false};
  }
  ghost.addEventListener('pointerdown',beginGhostPress);
  ghost.addEventListener('keydown',beginGhostPress);
  ghost.addEventListener('pointercancel',()=>{ghostPress=null});
  function clickGhost(event){
    if(!event.isTrusted)return;
    const press=ghostPress;ghostPress=null;
    if(press?(press.changed||press.button!==event.currentTarget):event.detail)return;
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
    if(event.isTrusted&&narrow.matches&&event.cancelable&&!event.isComposing&&event.inputType==='insertText'&&event.data===' '&&acceptGhost())event.preventDefault();
  });
  reply.addEventListener('keydown',event=>{
    if(!event.isTrusted||event.defaultPrevented||event.isComposing||event.repeat||event.shiftKey||event.altKey||event.ctrlKey||event.metaKey)return;
    const suggestion=currentSuggestion();if(!suggestion)return;
    if(event.key==='Escape'){
      dismissedSuggestions.add(suggestion.key);
      if(dismissedSuggestions.size>100)dismissedSuggestions.delete(dismissedSuggestions.values().next().value);
      syncGhost();
    }else if(narrow.matches?event.key===' ':['Tab','ArrowRight'].includes(event.key)){
      if(!acceptGhost())return;
    }else return;
    event.preventDefault();event.stopImmediatePropagation();
  },true);
  document.addEventListener('visibilitychange',syncGhost);
  window.addEventListener('blur',()=>{foreground=null});
  window.addEventListener('focus',syncGhost);
  const workspace=$('workspaceRoot');
  if(workspace&&typeof MutationObserver==='function')new MutationObserver(syncGhost).observe(workspace,{attributes:true,attributeFilter:['data-mobile-screen']});
  const media=$('mediaSelection');
  if(media&&typeof MutationObserver==='function')new MutationObserver(syncGhost).observe(media,{attributes:true,childList:true});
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
    // The inline Ghost accept button takes space inside the overlay. Leave up to
    // six text lines above it when the transcript and visible viewport allow.
    const preferredRows=height<=540?3:overlay===ghost?6+Math.ceil(ghostFooter/line):5;
    const proportion=Math.max(minimum+line*(preferredRows-1),height*.38-chrome);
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
  window.addEventListener('pagehide',()=>{close(false);stopGhostProbe();foreground=null;edits=pendingHistory=imeScope=null;composing=false});
  window.addEventListener('pageshow',()=>{syncEdits();syncGhost()});
  if(typeof ResizeObserver==='function'){
    const observer=new ResizeObserver(schedule);observer.observe(zone);observer.observe(form);
    // Opening a panel can change only the transcript, leaving zone/form sizes
    // unchanged until the draft is resized against the new available space.
    if($('messages'))observer.observe($('messages'));
  }
  function settleGhostEvents(conversationId){
    const key=ghostKey(conversationId,S.detail?.draft_suggestion);
    const pending=reportedGhostEvents.get(key)?.pending;
    if(!pending)return;
    // Audit acknowledgement is best-effort. It cannot strand a human send.
    return new Promise(resolve=>{
      const timer=setTimeout(resolve,350);
      pending.finally(()=>{clearTimeout(timer);resolve()});
    });
  }
  window.WorkspaceV2ReplyEditor={resize,sync,close,syncGhost,settleGhostEvents};
  sync();
})();
