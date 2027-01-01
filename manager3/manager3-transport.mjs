import {manager3DecisionLabel, manager3PerspectiveLabel, latestQuestion, parseIdeaDeferral, parseOfferReview, validOfferPlan} from './manager3-reader.mjs';

// The watch and ordinary read adapter share receipts only inside one admitted
// connection. Never look up a transcript by conversation ID alone.
const manager3LiveReceipts = new WeakMap();
const compactReadKeys = ['ok','viewer_id','same_transcript','current_source_id','ghost_audit'];

// Passive adapter for createManager3Reader. Row selection, projection, and the
// lifetime of the visible view belong to the reader. Admission stays server-side.
function unavailable() {
  throw new Error('manager3_read_unavailable');
}

function requireFields(input, keys) {
  if (Reflect.ownKeys(input).length !== keys.length || !keys.every(key => Object.hasOwn(input, key))) unavailable();
}

function request(action, input, feeds) {
  if (action === 'perspectives') return {action};
  if (action === 'perspective_reason') {
    const {view_manager_id,conversation_id}=input;
    if (![view_manager_id,conversation_id].every(id=>Number.isSafeInteger(id) && id>0)) unavailable();
    return {action,view_manager_id,conversation_id};
  }
  if (action === 'perspective') {
    if (!Number.isSafeInteger(input.id) || input.id<1) unavailable();
    return {...request('ideas',input.page,feeds),view_manager_id:input.id};
  }
  if (action === 'inbox' || action === 'ideas') {
    const paged = action === 'ideas' && Object.hasOwn(input,'page');
    const selectable = action === 'ideas' && feeds;
    const selected = selectable && Object.hasOwn(input,'feed');
    const keys = ['queue','project_key'];
    if (paged) keys.push('page');
    if (selected) keys.push('feed');
    requireFields(input, keys);
    if (input.queue !== 'all' || input.project_key !== 'anytour') unavailable();
    const page = paged ? input.page : 1;
    if (!Number.isSafeInteger(page) || page < 1) unavailable();
    const fields = page > 1 ? {action,page} : {action};
    if (selectable) {
      const feed = selected ? input.feed : 'all';
      if (!['all','urgent','sale','watch','review'].includes(feed)) unavailable();
      fields.feed = feed;
    }
    return fields;
  }
  if (action === 'attachment') {
    requireFields(input, ['conversation_id','message_id','attachment','revision']);
    const {conversation_id,message_id,attachment,revision} = input;
    if (![conversation_id,message_id].every(id => Number.isSafeInteger(id) && id > 0)
        || !Number.isInteger(attachment) || attachment < 0 || attachment > 20
        || typeof revision !== 'string' || !/^[a-f0-9]{64}$/.test(revision)) unavailable();
    return {action,conversation_id,message_id,attachment,revision};
  }
  requireFields(input, ['conversation_id','before_id','open_unread']);
  const {conversation_id, before_id, open_unread} = input;
  if (!Number.isSafeInteger(conversation_id) || conversation_id < 1 || before_id !== 0 || open_unread !== false) unavailable();
  return {action, conversation_id};
}

function admission({actorId, generation, admitted, csrf, binding}) {
  if (admitted !== true || !Number.isSafeInteger(actorId) || actorId < 1
      || !Number.isSafeInteger(generation) || generation < 0
      || typeof csrf !== 'string' || !csrf || /[\s\x00-\x1f\x7f]/.test(csrf)
      || typeof binding !== 'string' || !/^[a-f0-9]{64}$/.test(binding)) unavailable();
  // Copy primitive values, even when the session owner mutates one object in place.
  return {actorId, generation, csrf, binding};
}

function requirePrivateJson(response) {
  if (response.ok !== true) unavailable();
  requirePrivateHeaders(response);
}

function requirePrivateHeaders(response) {
  if (response.redirected !== false) unavailable();
  const type = response.headers.get('Content-Type') || '';
  const cache = response.headers.get('Cache-Control') || '';
  // Accept only simple cache directives. A quoted extension can contain commas.
  if (!/^application\/json(?:\s*;\s*charset\s*=\s*(?:utf-8|"utf-8"))?$/i.test(type)
      || cache.includes('"') || !cache.split(',').some(part => part.trim().toLowerCase() === 'no-store')) unavailable();
}

export function createManager3Transport(options) {
  return manager3ReadAdapter(options, false);
}

function manager3ReadAdapter({currentSession, fetchImpl = globalThis.fetch, onDenied, ownerReads}, live, ideas = false, perspective = false, reason = false, feeds = false) {
  if (typeof currentSession !== 'function' || typeof fetchImpl !== 'function') unavailable();

  // One AbortSignal per open conversation, shared only by its bounded follow-ups.
  // Keep a receipt, never a second copy of the conversation.
  const receipts = new WeakMap();
  // A live watch uses the signal of the exact full read accepted on screen.
  if (live) manager3LiveReceipts.set(currentSession,receipts);
  const header = 'X-Manager3-Transcript';
  async function read(action, input, signal, followUp, resumeStatus) {
    try {
      const fields = request(action, input, feeds);
      const {actorId, generation, csrf, binding} = admission(currentSession());
      // A late refusal from a cancelled background list must not close a newer view.
      const liveRead = (live && action === 'conversation') || (ideas && (action === 'inbox' || action === 'ideas'
        || action === 'perspectives' || action === 'perspective' || action === 'perspective_reason'));
      if (liveRead) signal.throwIfAborted();
      function revalidate() {
        if (liveRead) signal.throwIfAborted();
        const now = admission(currentSession());
        if (now.actorId !== actorId || now.generation !== generation
            || now.csrf !== csrf || now.binding !== binding) unavailable();
      }
      const detail = action === 'conversation' && signal && !signal.aborted;
      const previous = detail && followUp && receipts.get(signal);
      const headers = {'Content-Type':'application/json', 'X-Manager3-Read':'1', 'X-Manager3-Binding':binding};
      if (fields.action==='ideas') headers['X-Manager3-Sales-Checks']='1';
      if (previous && previous.id === fields.conversation_id && previous.binding === binding
          && previous.actorId === actorId && previous.generation === generation) headers[header] = previous.digest;
      const response = await fetchImpl('/manager/manager3-read.php', {
        method:'POST', mode:'same-origin', credentials:'same-origin', redirect:'error', cache:'no-store',
        headers,
        body:JSON.stringify({...fields, csrf}), signal
      });
      if (liveRead && [401,403,404].includes(response.status)) {
        revalidate();
        onDenied?.();
        unavailable();
      }
      if (action==='ideas' && resumeStatus) {
        // A timeout after headers could hide an invalid body. Only an exact
        // private busy response from this binding permits a second read.
        resumeStatus('received');
        if (response.status===503) {
          requirePrivateHeaders(response);
          const data=await response.json();
          revalidate();
          requireFields(data,['ok','error']);
          if (data.ok===false && data.error==='unavailable') resumeStatus('temporary');
          unavailable();
        }
      }
      if (action === 'attachment') {
        revalidate();
        signal.throwIfAborted();
        if (response.status === 413 && response.redirected === false) return {tooLarge:true};
        if (response.status === 401 || response.status === 403) {
          onDenied?.();
          unavailable();
        }
        const type = response.headers.get('Content-Type');
        const size = Number(response.headers.get('Content-Length'));
        if (response.status !== 200 || response.redirected !== false
            || response.headers.get('Cache-Control') !== 'no-store'
            || response.headers.get('X-Content-Type-Options') !== 'nosniff'
            || !Number.isSafeInteger(size) || size <= 0 || size > 50*1024*1024
            || !/^(?:image\/(?:jpeg|png|gif|webp)|audio\/(?:mpeg|mp4|ogg|wav|webm)|video\/(?:mp4|webm)|application\/(?:pdf|octet-stream))$/.test(type)) unavailable();
        const blob = await response.blob();
        revalidate();
        signal.throwIfAborted();
        if (blob.type !== type || blob.size !== size) unavailable();
        return blob;
      }
      requirePrivateJson(response);
      revalidate();
      const result = await response.json();
      revalidate();
      if (result?.ok !== true || result.viewer_id !== actorId ||
          (Object.hasOwn(fields,'view_manager_id') ? result.view_manager_id!==fields.view_manager_id :
            Object.hasOwn(result,'view_manager_id')) ||
          (action==='perspective_reason' && result.conversation_id!==fields.conversation_id)) {
        if (liveRead && result?.ok === true) onDenied?.();
        unavailable();
      }
      if (fields.action==='ideas' && (fields.feed
          ? result.feeds?.selected!==fields.feed || !Array.isArray(result.observations)
          : Object.hasOwn(result,'feeds') || Object.hasOwn(result,'observations'))) unavailable();
      if (action==='perspective_reason') {
        requireFields(result,['ok','viewer_id','view_manager_id','conversation_id','reason']);
        return manager3PerspectiveLabel(result.reason);
      }
      if (action==='perspectives') {
        requireFields(result,['ok','viewer_id','managers']);
        if (!Array.isArray(result.managers)) unavailable();
        const seen=new Set();
        return result.managers.map(manager=>{
          requireFields(manager,['id','name']);
          const {id,name}=manager;
          if (!Number.isSafeInteger(id) || id<1 || seen.has(id) ||
              typeof name!=='string' || !name.trim() || Array.from(name).length>120) unavailable();
          seen.add(id);
          return {id,name};
        });
      }
      const digest = detail && response.headers.get(header);
      if (Object.hasOwn(result, 'same_transcript')) {
        requireFields(result,compactReadKeys);
        if (result.same_transcript !== true || !headers[header] || headers[header] !== digest) unavailable();
      } else if (detail && !followUp) {
        receipts.delete(signal);
        if (/^[a-f0-9]{64}$/.test(digest)) {
          const tail=live && Array.isArray(result.messages) ? Number(result.messages.at(-1)?.id) : null;
          receipts.set(signal, {digest, id:fields.conversation_id, actorId, generation, binding, tail});
        }
      }
      // Bind ownership to this exact private response, never to the inbox
      // or to an earlier read of the same conversation.
      if (ownerReads && detail && result.ghost_audit===null && Array.isArray(result.messages) && result.conversation?.id===fields.conversation_id &&
          ['telegram','max'].includes(result.conversation.channel) && response.headers.get('X-Manager3-Ghost-Owner')==='1') {
        const question=latestQuestion(result.messages);
        if (question?.conversation_id===fields.conversation_id)
          ownerReads.set(result,{conversationId:fields.conversation_id,messageId:question.id,signal});
      }
      return result;
    } catch {
      // Neither fetch errors nor JSON parse errors are safe to expose.
      unavailable();
    }
  }

  return Object.freeze({
    readInbox: (input, signal) => read('inbox', input, signal),
    ...(feeds ? {feeds:true} : {}),
    ...(ideas && perspective ? {
      ...(reason ? {readPerspectiveReason: (id,cid,signal) =>
        read('perspective_reason',{view_manager_id:id,conversation_id:cid},signal)} : {}),
      readPerspectives: signal => read('perspectives',null,signal),
      readPerspective: (id,page,signal) => read('perspective',{id,page},signal)
    } : {}),
    ...(ideas ? {readIdeas: (input, signal, resumeStatus) => read('ideas', input, signal, false, resumeStatus)} : {}),
    readConversation: (input, signal, followUp = false) => read('conversation', input, signal, followUp),
    readAttachment: (input, signal) => read('attachment', input, signal)
  });
}

// Only an admitted server advertising this version can enable the lightweight
// probe. All text, including a ready suggestion, still requires a transcript read.
function manager3GhostWatch({currentSession,fetchImpl,onDenied,signal:lifetime}) {
  const receipts=manager3LiveReceipts.get(currentSession);
  const focused=doc=>doc?.visibilityState==='visible' && !doc.hidden && doc.hasFocus?.()===true;
  function digestFor(input,readSignal) {
    const receipt=receipts.get(readSignal), session=currentSession();
    return session && receipt && !readSignal.aborted && receipt.id===input.conversation_id &&
      receipt.tail===input.latest_message_id && receipt.actorId===session.actorId &&
      receipt.generation===session.generation && receipt.binding===session.binding && receipt.digest;
  }
  async function watch(input,signal,awaitReady=false,includeDecision=false,readSignal) {
    try {
      requireFields(input,['conversation_id','latest_message_id']);
      const {conversation_id,latest_message_id}=input;
      if (!Number.isSafeInteger(conversation_id) || conversation_id<1 ||
          !Number.isSafeInteger(latest_message_id) || latest_message_id<0 ||
          typeof awaitReady!=='boolean' || typeof includeDecision!=='boolean' ||
          ((awaitReady || includeDecision) && !latest_message_id)) unavailable();
      // connectManager3 freezes the admission and only ever revokes it.
      const session=currentSession();
      const {actorId,binding,csrf}=admission(session);
      const receipt=receipts.get(readSignal);
      function revalidate() {
        signal.throwIfAborted();
        lifetime.throwIfAborted();
        readSignal?.throwIfAborted();
        if (currentSession()!==session || receipts.get(readSignal)!==receipt) unavailable();
      }
      revalidate();
      // The reader has checked its selected row. Sample focus again for this request.
      const doc=globalThis.document;
      const foreground=focused(doc);
      const wait=foreground && awaitReady;
      const requestDecision=foreground && includeDecision;
      const digest=wait && digestFor(input,readSignal);
      const response=await fetchImpl('/manager/api.php',{
        method:'POST',mode:'same-origin',credentials:'same-origin',redirect:'error',cache:'no-store',
        headers:{'Content-Type':'application/json','X-Manager3-Binding':binding},
        body:JSON.stringify({action:'ghost_watch',csrf,cabinet:'manager3',conversation_id,latest_message_id,
          ...(foreground?{foreground:true}:{}),...(wait?{await_ready:true,deadline_hint:true}:{}),
          ...(requestDecision?{include_decision:true}:{}),...(digest?{transcript_digest:digest}:{})}),
        signal:AbortSignal.any ? AbortSignal.any([lifetime,signal]) : signal
      });
      revalidate();
      if ([401,403,404].includes(response.status)) {
        onDenied?.();
        unavailable();
      }
      requirePrivateJson(response);
      const result=await response.json();
      revalidate();
      if (Object.hasOwn(result,'ghost_read')) {
        const waited=Object.hasOwn(result,'waited');
        requireFields(result,['ok','changed','ready','ghost_read',...(waited?['waited']:[])]);
        if (!digest || result.ok!==true || result.changed!==false || result.ready!==true ||
            (waited && result.waited!==true) || !focused(doc)) unavailable();
        const read=result.ghost_read;
        requireFields(read,['digest','result']);
        if (read.digest!==digest) unavailable();
        const detail=read.result;
        requireFields(detail,compactReadKeys);
        if (detail.ok!==true || detail.same_transcript!==true) unavailable();
        if (detail.viewer_id!==actorId) {
          onDenied?.();
          unavailable();
        }
        const audit=detail.ghost_audit;
        const versioned=Object.hasOwn(audit,'ghost_id');
        requireFields(audit,['state','draft','viewer_id','conversation_id','latest_message_id',
          'last_tourist_message_id','expires_at',...(versioned?['ghost_id']:[])]);
        if (audit.state!=='ready' || typeof audit.draft!=='string' || !audit.draft.trim() ||
            audit.viewer_id!==actorId || audit.conversation_id!==conversation_id ||
            audit.latest_message_id!==latest_message_id || !Number.isSafeInteger(detail.current_source_id) ||
            detail.current_source_id<1 || audit.last_tourist_message_id!==detail.current_source_id ||
            (versioned && (typeof audit.ghost_id!=='string' || !/^[a-f0-9]{64}$/.test(audit.ghost_id)))) unavailable();
      } else if (Object.hasOwn(result,'decision')) {
        const waited=Object.hasOwn(result,'waited');
        requireFields(result,['ok','changed','ready','decision',...(waited?['waited']:[])]);
        if (!requestDecision || result.changed!==false || result.ready!==false ||
            (waited && (!wait || result.waited!==true)) || !manager3DecisionLabel(result.decision)) unavailable();
      } else if (Object.hasOwn(result,'waited')) {
        if (!wait || result.waited!==true) unavailable();
        if (Object.hasOwn(result,'probe_in_ms')) {
          requireFields(result,['ok','changed','ready','waited','probe_in_ms']);
          if (result.changed!==false || result.ready!==false || !Number.isInteger(result.probe_in_ms)
              || result.probe_in_ms<0 || result.probe_in_ms>4660) unavailable();
        } else requireFields(result,['ok','changed','ready','waited']);
      } else requireFields(result,['ok','changed','ready']);
      if (result.ok!==true || typeof result.changed!=='boolean' || typeof result.ready!=='boolean') unavailable();
      return result;
    } catch {
      throw new Error('manager3_watch_unavailable');
    }
  }
  watch.canCompact=(input,readSignal)=>focused(globalThis.document) && !!digestFor(input,readSignal);
  return watch;
}

// Admission-only telemetry, separate from the passive read adapter. No
// message text, arbitrary action, routing or identity comes from the caller.
function manager3GhostEvents({signal,fetchImpl,onDenied,currentSession,observations}) {
  const receipts=new Map(), questions=new Set();
  const reasons=['typing','media','hidden','covered','stale','dismissed','editor','inactive'];
  const validDuration=value=>Number.isInteger(value) && value>=0 && value<=60000;
  signal.addEventListener('abort',()=>{receipts.clear();questions.clear()},{once:true});
  function rememberQuestion({conversationId,messageId}) {
    const key=conversationId+':'+messageId;
    if (questions.has(key)) return false;
    if (questions.size>=256) questions.delete(questions.values().next().value);
    questions.add(key);
    return true;
  }
  async function post({conversationId,messageId,ghostId},event,fields) {
    try {
      signal.throwIfAborted();
      const {binding,csrf}=admission(currentSession());
      const requestSignal=AbortSignal.any ? AbortSignal.any([signal,AbortSignal.timeout(10000)]) : signal;
      const response=await fetchImpl('/manager/api.php',{
        method:'POST',mode:'same-origin',credentials:'same-origin',redirect:'error',cache:'no-store',
        headers:{'Content-Type':'application/json','X-Manager3-Binding':binding},
        body:JSON.stringify({action:'ghost_text_event',csrf,cabinet:'manager3',
          conversation_id:conversationId,message_id:messageId,ghost_id:ghostId,event,...fields}),
        signal:requestSignal
      });
      requestSignal.throwIfAborted();
      if (response.status===401 || response.status===403) onDenied?.();
      requirePrivateJson(response);
      const result=await response.json();
      return !requestSignal.aborted && result?.ok===true && result.recorded===true;
    } catch {
      // Telemetry failures must never erase the local draft or trigger a read.
      return false;
    }
  }
  return async (input,event,value)=>{
    if (signal.aborted) return false;
    if (event==='observed') {
      // Only a frozen receipt for this admission and this read is eligible.
      // A question without a version must not evict a pending impression.
      if (!validDuration(value) || observations?.get(input)?.aborted!==false || !rememberQuestion(input)) return false;
      return post(input,event,{foreground_ms:value});
    }
    const diagnostic=observations && ['received','blocked','visible'].includes(event);
    if (!diagnostic && event!=='shown' && event!=='accepted') return false;
    if (event==='blocked') {
      if (!reasons.includes(value)) return false;
    } else if (value!==undefined && (!['shown','received'].includes(event) || !validDuration(value))) return false;
    try { requireFields(input,['conversationId','messageId','ghostId']); } catch { return false; }
    const {conversationId,messageId,ghostId}=input;
    if (![conversationId,messageId].every(id=>Number.isSafeInteger(id) && id>0)
        || typeof ghostId!=='string' || !/^[a-f0-9]{64}$/.test(ghostId)) return false;
    const key=conversationId+':'+messageId+':'+ghostId;
    if (event==='accepted' && !receipts.get(key)?.shown) return false;
    let version=receipts.get(key);
    if (!version) {
      if (event!=='shown' && event!=='received') return false;
      if (receipts.size>=256) receipts.delete(receipts.keys().next().value);
      version={attempts:0};
      receipts.set(key,version);
    }
    if (version[event]) return version[event];
    let fields;
    if (event==='received') {
      if (version.attempts) return false;
      version.receivedAt=globalThis.performance?.now?.();
      if (value!==undefined) rememberQuestion(input);
      fields={foreground_ms:value};
    } else if (event==='blocked') {
      if (!version.received || version.attempts) return false;
      fields={reason:value};
    } else if (event==='shown') {
      // Capture even an unknown interval once. A retry or re-render cannot
      // add time to the first actual appearance of this same version.
      if (version.attempts===0) {
        version.timing={foreground_ms:value};
        if (version.received) {
          const elapsed=globalThis.performance?.now?.()-version.receivedAt;
          if (Number.isFinite(elapsed) && elapsed>=0) version.timing.render_ms=Math.min(3600000,Math.floor(elapsed));
        }
      }
      version.attempts++;
      fields=version.timing;
    } else if (event==='visible') {
      if (version.shown || version.attempts<2) return false;
      fields={render_ms:version.timing.render_ms};
    }
    // A real click can occur before the impression response arrives. Preserve
    // its order without inventing an impression for an off-screen proposal.
    const send=()=>post({conversationId,messageId,ghostId},event,fields);
    version[event]=event==='accepted' ? version.shown.then(ok=>ok && send()) : send();
    const recorded=await version[event];
    if (!recorded && !diagnostic) delete version[event];
    return recorded;
  };
}

// Explicit personal preference only. The passive transport has no write method.
// An ambiguous outcome must be reconciled by reading the inbox, never by replay.
function manager3Deferrals({currentSession,fetchImpl,onDenied,signal:lifetime}) {
  return async (input,signal)=>{
    try {
      const {action,conversation_id,version}=input;
      const planned=action==='plan';
      requireFields(input,planned ? ['action','conversation_id','version','outcome','until'] : ['action','conversation_id','version']);
      const plan=planned ? {outcome:input.outcome,until:input.until} : null;
      if ((planned ? !validOfferPlan(plan.outcome,plan.until) : !['defer','restore','check','reopen'].includes(action)) ||
          !Number.isSafeInteger(conversation_id) || conversation_id<1 ||
          typeof version!=='string' || !/^[a-f0-9]{64}$/.test(version)) unavailable();
      const session=currentSession();
      const {actorId,csrf,binding}=admission(session);
      function check() {
        lifetime.throwIfAborted();
        signal.throwIfAborted();
        if (currentSession()!==session) unavailable();
      }
      check();
      const response=await fetchImpl('/manager/manager3-deferral.php',{
        method:'POST',mode:'same-origin',credentials:'same-origin',redirect:'error',cache:'no-store',
        // WebKit can otherwise send Origin: null under the shell's no-referrer
        // policy. This same-origin request never discloses a path or query.
        referrerPolicy:'origin',
        headers:{'Content-Type':'application/json','X-Manager3-Deferral':'1','X-Manager3-Binding':binding},
        body:JSON.stringify({action,conversation_id,version,...plan,csrf}),signal
      });
      check();
      if (response.status===401 || response.status===403) {
        onDenied?.();
        unavailable();
      }
      if (response.status===409) return null;
      requirePrivateJson(response);
      const result=await response.json();
      check();
      if (result?.ok===true && result.viewer_id!==actorId) {
        onDenied?.();
        unavailable();
      }
      if (planned || action==='check' || action==='reopen') {
        requireFields(result,['ok','viewer_id','review']);
        const state=parseOfferReview(result.review);
        if (result.ok!==true || !state || state.version===version ||
            (planned ? state.outcome!==plan.outcome || state.until!==plan.until :
              state.outcome!==undefined || (action==='check')!==!!state.until)) unavailable();
        return state;
      }
      requireFields(result,['ok','viewer_id','defer_version','defer_until','defer_now']);
      const state=parseIdeaDeferral(result);
      if (result.ok!==true || !state || state.version===version || (action==='defer')!==!!state.until) unavailable();
      return state;
    } catch {
      throw new Error('manager3_deferral_unconfirmed');
    }
  };
}

// Called once for an admitted page, after installing the revocation listener.
// No session ID, cookie access, URL parameters or cached credentials.
export async function connectManager3({signal,fetchImpl=globalThis.fetch,onDenied}) {
  try {
    signal.throwIfAborted();
    const response=await fetchImpl('/manager/manager3-read.php',{
      method:'POST', mode:'same-origin', credentials:'same-origin', redirect:'error', cache:'no-store',
      headers:{'Content-Type':'application/json','X-Manager3-Read':'1'},
      body:JSON.stringify({action:'session'}), signal
    });
    signal.throwIfAborted();
    requirePrivateJson(response);
    const data=await response.json();
    signal.throwIfAborted();
    requireFields(data,['ok','actorId','csrf','binding']);
    if (data.ok!==true) unavailable();
    const {actorId,csrf,binding}=data;
    let session=Object.freeze({admitted:true,...admission({actorId,csrf,binding,admitted:true,generation:1})});
    signal.addEventListener('abort',()=>{session=null},{once:true});
    const currentSession=()=>session;
    const options={signal,currentSession,fetchImpl,onDenied};
    const live=response.headers.get('X-Manager3-Ghost-Watch')==='1';
    const ideas=response.headers.get('X-Manager3-Ideas')==='1';
    const feeds=ideas && response.headers.get('X-Manager3-Feeds')==='1';
    const perspective=response.headers.get('X-Manager3-Perspective')==='1';
    const reason=response.headers.get('X-Manager3-Perspective-Reason')==='1';
    const diagnostics=response.headers.get('X-Manager3-Ghost-Diagnostics')==='1';
    if (diagnostics) {
      options.ownerReads=new WeakMap();
      options.observations=new WeakMap();
    }
    const recordGhost=manager3GhostEvents(options);
    const source={currentSession,recordGhost,changeDeferral:manager3Deferrals(options),...manager3ReadAdapter(options,live,ideas,perspective,reason,feeds)};
    if (diagnostics) source.ghostObservation=(result,messageId)=>{
      const read=options.ownerReads.get(result);
      if (!read || read.messageId!==messageId || read.signal.aborted || signal.aborted || !Number.isSafeInteger(messageId) || messageId<1) return;
      const receipt=Object.freeze({conversationId:read.conversationId,messageId});
      options.observations.set(receipt,read.signal);
      return receipt;
    };
    if (live) source.readGhostWatch=manager3GhostWatch(options);
    return source;
  } catch {
    unavailable();
  }
}
