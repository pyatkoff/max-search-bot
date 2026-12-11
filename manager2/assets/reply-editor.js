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
  function unavailable(){
    const c=S.detail?.conversation,issue=$('conversationLifecycleStatus');
    return S.authExpired||!S.current||Number(c?.id)!==Number(S.current)||c.status!=='manager'||Number(c.manager_id)!==Number(S.manager?.id)||form.classList.contains('hidden')||S.detail?.delivery_failure?.category==='suspended'||issue&&!issue.classList.contains('hidden');
  }
  function selection(){return {start:reply.selectionStart,end:reply.selectionEnd,direction:reply.selectionDirection,top:reply.scrollTop,left:reply.scrollLeft}}
  function restoreSelection(saved,focus){
    if(focus&&!reply.disabled)reply.focus({preventScroll:true});
    reply.setSelectionRange(saved.start,saved.end,saved.direction);
    reply.scrollTop=saved.top;reply.scrollLeft=saved.left;
    if(focus)revealCaret();
  }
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

  let ghostExpiry=0,ghostTimer=0,composing=false,acceptedGhost=null,ghostProbe=null;
  const ghostProbeDelays=[500,900,1400,2100,3000];
  let visibilityGeneration=0;
  const detailReads=new WeakMap();
  function captureGhostRead(conversationId){
    // open() has advanced the generation but still points at the previous chat.
    const scope={...context(),conversationId:Number(conversationId)};
    const read={scope,viewerRole:S.manager?.role,visibilityGeneration};
    // Older history pages copy the detail while retaining this conversation object.
    return detail=>{
      detailReads.set(detail.conversation,read);
      // A return to this tab may have coalesced with the older detail read.
      return read.visibilityGeneration!==visibilityGeneration&&!document.hidden
        &&read.viewerRole===S.manager?.role&&sameContext(scope);
    };
  }
  const ghostReadScopes=new WeakMap();
  const reportedGhostEvents=new Map();
  function reportGhost(event,suggestion){
    const previous=reportedGhostEvents.get(suggestion.key);
    if(previous?.events.has(event))return;
    const events=previous?.events||new Set();
    events.add(event);
    const sent=(previous?.sent||Promise.resolve()).then(()=>api('ghost_text_event',{
      event,conversation_id:suggestion.conversationId,message_id:suggestion.messageId
    })).catch(()=>{});
    reportedGhostEvents.set(suggestion.key,{events,sent});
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
  function ghostEditorBlocked(allowManualText=false){
    const read=detailReads.get(S.detail?.conversation);
    return unavailable()||reply.disabled||(!allowManualText&&reply.value!=='')||document.hidden||composing
      ||read?.visibilityGeneration!==visibilityGeneration||read.viewerRole!==S.manager?.role||!sameContext(read.scope)
      ||$('sendReply')?.dataset.sendPending==='true'||!window.WorkspaceV2Conversation.hasReadAccess()
      ||window.WorkspaceV2PersonalWorkspace?.showAiReadyNotice?.()===false
      ||window.WorkspaceV2Media?.hasFile()||window.WorkspaceV2Media?.isRestoring?.()
      ||$('replyFile')?.files?.length;
  }
  function currentSuggestion(){
    const detail=S.detail,draft=detail?.draft_suggestion;
    if(draft?.state!=='ready'||draft.next_action==='no_contact'
      ||typeof draft.draft!=='string'||!draft.draft.trim())return null;
    // Bind both detail and status results even while hidden behind manual text.
    // A confirmed send can clear the field yet leave the old detail on a failed reload.
    const read=ghostReadScopes.get(draft);
    if(!read)ghostReadScopes.set(draft,{scope:context(),viewerRole:S.manager?.role});
    else if(!sameContext(read.scope)||S.manager?.role!==read.viewerRole)return null;
    if(ghostEditorBlocked())return null;
    const latest=detail.messages?.at(-1),latestId=Number(latest?.id);
    const id=draft.last_tourist_message_id;
    if(!Number.isSafeInteger(id)||id<1||!Number.isSafeInteger(latestId))return null;
    if(draft.latest_message_id===undefined){
      if(latest.sender_type!=='customer'||id!==latestId)return null;
    }else if(draft.latest_message_id!==latestId||id>latestId)return null;
    const key=JSON.stringify([S.manager.id,S.current,id]);
    const expires=window.ManagerTime.parse(draft.expires_at)?.getTime();
    if(!(expires>Date.now())||dismissedSuggestions.has(key))return null;
    return {text:draft.draft,key,expires,conversationId:Number(S.current),messageId:id,latestMessageId:latestId};
  }
  function reportVisibleGhost(){
    const suggestion=currentSuggestion();
    if(!suggestion||ghost.hidden||ghostText.textContent!==suggestion.text)return;
    // On a short viewport the footer can occupy the entire editor. Measure
    // actual text inside both clipping boxes only for impressions and actions.
    const box=ghost.getBoundingClientRect(),clip=ghostText.getBoundingClientRect();
    const range=document.createRange();range.selectNodeContents(ghostText);
    const text=range.getBoundingClientRect(),footer=ghostAccept.getBoundingClientRect();
    if(Math.max(0,box.left,clip.left,text.left)>=Math.min(innerWidth,box.right,clip.right,text.right)
      ||Math.max(0,box.top,clip.top,text.top)>=Math.min(innerHeight,box.bottom,clip.bottom,text.bottom,footer.top))return;
    reportGhost('shown',suggestion);
    return suggestion;
  }
  if(typeof IntersectionObserver==='function'){
    new IntersectionObserver(entries=>{
      if(entries.some(entry=>entry.isIntersecting))reportVisibleGhost();
    }).observe(ghost);
  }
  if(typeof ResizeObserver==='function')new ResizeObserver(reportVisibleGhost).observe(ghostText);
  function renderGhost(){
    const suggestion=currentSuggestion(),text=suggestion?.text||'';
    const hidden=!suggestion;
    const visibilityChanged=ghost.hidden!==hidden, textChanged=ghostText.textContent!==text;
    if(textChanged)ghostText.textContent=text;
    // The composer observes hidden attributes throughout its subtree.
    if(visibilityChanged){
      ghost.hidden=hidden;
      // A later compositionend must wait for its own layout, even on a reused overlay.
      if(hidden)ghost.style.width=ghost.style.height='';
    }
    if(suggestion&&(visibilityChanged||textChanged))requestAnimationFrame(reportVisibleGhost);
    const expires=suggestion?.expires||0;
    if(expires!==ghostExpiry){
      clearTimeout(ghostTimer);ghostExpiry=expires;
      if(expires)ghostTimer=setTimeout(syncGhost,Math.min(expires-Date.now(),2147483647));
    }
    return visibilityChanged||textChanged;
  }
  function ghostReadBinding(detail){
    return JSON.stringify([detail.conversation,detail.supervisor_read,detail.owner_read,detail.delivery_failure,
      detail.messages,detail.has_manager_reply,detail.handoff_context,detail.handoff_cancellation,detail.tour_choices]);
  }
  function scheduleGhostProbe(){
    const mobile=window.WorkspaceV2Mobile;
    const isOpen=()=>!mobile?.isMobile()||mobile.getScreen?.()==='conversation';
    const detail=S.detail,latestId=Number(detail?.messages?.at(-1)?.id);
    if(!isOpen()||ghostEditorBlocked()||!detail?.ghost_pending||detail.draft_suggestion||!Number.isSafeInteger(latestId)||latestId<1)return;
    const scope=context(),key=JSON.stringify([scope,latestId]),generation=visibilityGeneration;
    if(ghostProbe?.key!==key){
      clearTimeout(ghostProbe?.timer);
      ghostProbe={key,next:0,timer:0,reading:false};
    }
    const probe=ghostProbe;
    if(probe.timer||probe.reading||probe.next>=ghostProbeDelays.length)return;
    const current=(allowManualText=false)=>generation===visibilityGeneration&&ghostProbe===probe&&sameContext(scope)&&isOpen()&&!ghostEditorBlocked(allowManualText)
      &&S.detail?.ghost_pending&&!S.detail.draft_suggestion&&Number(S.detail.messages?.at(-1)?.id)===latestId;
    probe.timer=setTimeout(async()=>{
      probe.timer=0;
      if(!current())return;
      const observed=S.detail,viewerRole=S.manager?.role;
      ++probe.next;
      probe.reading=true;
      try{
        // A manager may start typing after dispatch. Keep an authorized ready
        // result in this detail, but never start a poll or display it over text.
        const result=await api('ghost_text_status',{conversation_id:scope.conversationId,latest_message_id:latestId},{isCurrent:r=>current(r.ok)});
        const latest=S.detail;
        if(!result?.ok||!current(result.draft_suggestion?.latest_message_id===latestId)||S.manager?.role!==viewerRole)return;
        // A background read can replace an unchanged snapshot while the final probe is in flight.
        if(latest!==observed&&ghostReadBinding(latest)!==ghostReadBinding(observed))return;
        if(result.draft_suggestion?.latest_message_id===latestId)latest.draft_suggestion=result.draft_suggestion;
        latest.ghost_pending=result.ghost_pending===true;
      }catch(e){/* Ordinary conversation refresh remains available. */}
      finally{
        probe.reading=false;
        if(ghostProbe===probe)syncGhost();
      }
    },ghostProbeDelays[probe.next]);
  }
  function syncGhost(){if(renderGhost())schedule();scheduleGhostProbe()}
  function acceptGhost({focus=true}={}){
    const suggestion=reportVisibleGhost();if(!suggestion)return false;
    reply.value=suggestion.text;
    reply.dispatchEvent(new Event('input',{bubbles:true}));
    acceptedGhost=suggestion;
    reportGhost('accepted',suggestion);
    if(focus)reply.focus({preventScroll:true});
    reply.setSelectionRange(reply.value.length,reply.value.length,'none');
    if(focus)revealCaret();
    return true;
  }
  ghostAccept.addEventListener('click',()=>acceptGhost());
  ghostTap.addEventListener('mousedown',event=>event.preventDefault());
  ghostTap.addEventListener('click',()=>acceptGhost({focus:false}));
  reply.addEventListener('compositionstart',()=>{composing=true;syncGhost()});
  reply.addEventListener('compositionend',()=>{composing=false;syncGhost()});
  reply.addEventListener('beforeinput',event=>{
    if(narrow.matches&&event.cancelable&&!event.isComposing&&event.inputType==='insertText'&&event.data===' '&&acceptGhost())event.preventDefault();
  });
  reply.addEventListener('keydown',event=>{
    if(event.defaultPrevented||event.isComposing||event.repeat||event.shiftKey||event.altKey||event.ctrlKey||event.metaKey)return;
    if(event.key==='Escape'){
      const suggestion=reportVisibleGhost();if(!suggestion)return;
      dismissedSuggestions.add(suggestion.key);
      if(dismissedSuggestions.size>100)dismissedSuggestions.delete(dismissedSuggestions.values().next().value);
      syncGhost();
    }else if(narrow.matches?event.key===' ':['Tab','ArrowRight'].includes(event.key)){
      if(!acceptGhost())return;
    }else return;
    event.preventDefault();event.stopImmediatePropagation();
  },true);
  function invalidateGhostReads(){
    ++visibilityGeneration;
    // Keep the five-attempt budget. Only the next ordinary detail can resume it.
    if(ghostProbe?.timer){clearTimeout(ghostProbe.timer);ghostProbe.timer=0}
    syncGhost();
  }
  document.addEventListener('visibilitychange',invalidateGhostReads);
  window.addEventListener('pagehide',invalidateGhostReads);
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
    const controls=[...actions.children].map(el=>el.getBoundingClientRect()).filter(rect=>rect.width>0);
    // The expand button's auto margin is elastic space, not intrinsic width.
    const actionWidth=controls.reduce((sum,rect)=>sum+rect.width,0)+Math.max(0,controls.length-1)*px(actionStyle.columnGap);
    const actionHeight=Math.max(0,...controls.map(rect=>rect.height));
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
      multiline=narrow.matches||!!suggested||reply.value.includes('\n');
      measure.style.width=Math.max(40,multiline?width:width-actionWidth-gap)+'px';
      let textHeight=measure.scrollHeight;
      // Only a switch from compact to full width changes the text measurement.
      if(!multiline&&(textHeight+border>minimum+line*.4||details.some(el=>el.getBoundingClientRect().height>0))){
        multiline=true;
        measure.style.width=Math.max(40,width)+'px';
        textHeight=measure.scrollHeight;
      }
      form.classList.toggle('m2ReplyMultiline',multiline);
      desired=textHeight+border+ghostFooter;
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
  window.addEventListener('pagehide',()=>close(false));
  if(typeof ResizeObserver==='function'){
    const observer=new ResizeObserver(schedule);observer.observe(zone);observer.observe(form);
    // Opening a panel can change only the transcript, leaving zone/form sizes
    // unchanged until the draft is resized against the new available space.
    if($('messages'))observer.observe($('messages'));
  }
  function settleGhostEvents(conversationId){
    const c=S.detail?.draft_suggestion;
    const key=JSON.stringify([S.manager.id,conversationId,c?.last_tourist_message_id]);
    const pending=reportedGhostEvents.get(key)?.sent;
    if(!pending)return;
    // Audit acknowledgement is best-effort. It cannot strand a human send.
    return new Promise(resolve=>{
      const timer=setTimeout(resolve,350);
      pending.finally(()=>{clearTimeout(timer);resolve()});
    });
  }
  window.WorkspaceV2ReplyEditor={resize,sync,close,syncGhost,settleGhostEvents,captureGhostRead};
  sync();
})();
