// Passive adapter for createManager3Reader. Row selection, projection, and the
// lifetime of the visible view belong to the reader. Admission stays server-side.
function unavailable() {
  throw new Error('manager3_read_unavailable');
}

function requireFields(input, keys) {
  if (Reflect.ownKeys(input).length !== keys.length || !keys.every(key => Object.hasOwn(input, key))) unavailable();
}

function request(action, input) {
  if (action === 'inbox') {
    requireFields(input, ['queue','project_key']);
    if (input.queue !== 'all' || input.project_key !== 'anytour') unavailable();
    return {action};
  }
  if (action === 'idea_answer') {
    requireFields(input, ['conversation_id','message_id']);
    const {conversation_id,message_id}=input;
    if (![conversation_id,message_id].every(id=>Number.isSafeInteger(id) && id>0)) unavailable();
    return {action,conversation_id,message_id};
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
  if (response.ok !== true || response.redirected !== false) unavailable();
  const type = response.headers.get('Content-Type') || '';
  const cache = response.headers.get('Cache-Control') || '';
  // Accept only simple cache directives. A quoted extension can contain commas.
  if (!/^application\/json(?:\s*;\s*charset\s*=\s*(?:utf-8|"utf-8"))?$/i.test(type)
      || cache.includes('"') || !cache.split(',').some(part => part.trim().toLowerCase() === 'no-store')) unavailable();
}

export function createManager3Transport({currentSession, fetchImpl = globalThis.fetch, onDenied}) {
  if (typeof currentSession !== 'function' || typeof fetchImpl !== 'function') unavailable();

  // One AbortSignal per open conversation, shared only by its bounded follow-ups.
  // Keep a receipt, never a second copy of the conversation.
  const receipts = new WeakMap();
  const header = 'X-Manager3-Transcript';
  async function read(action, input, signal, followUp) {
    try {
      const fields = request(action, input);
      const {actorId, generation, csrf, binding} = admission(currentSession());
      function revalidate() {
        const now = admission(currentSession());
        if (now.actorId !== actorId || now.generation !== generation
            || now.csrf !== csrf || now.binding !== binding) unavailable();
      }
      const detail = action === 'conversation' && signal && !signal.aborted;
      const previous = detail && followUp && receipts.get(signal);
      const headers = {'Content-Type':'application/json', 'X-Manager3-Read':'1', 'X-Manager3-Binding':binding};
      if (previous && previous.id === fields.conversation_id && previous.binding === binding
          && previous.actorId === actorId && previous.generation === generation) headers[header] = previous.digest;
      const response = await fetchImpl('/manager/manager3-read.php', {
        method:'POST', mode:'same-origin', credentials:'same-origin', redirect:'error', cache:'no-store',
        headers,
        body:JSON.stringify({...fields, csrf}), signal
      });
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
      if (action==='idea_answer') {
        revalidate();
        signal.throwIfAborted();
        if (response.status===401 || response.status===403) {
          onDenied?.();
          unavailable();
        }
      }
      requirePrivateJson(response);
      revalidate();
      const result = await response.json();
      revalidate();
      if (result?.ok !== true || result.viewer_id !== actorId) unavailable();
      if (action==='idea_answer') {
        signal.throwIfAborted();
        requireFields(result,['ok','viewer_id','conversation_id','message_id','channel','question','ghost_audit']);
        if (result.conversation_id!==fields.conversation_id || result.message_id!==fields.message_id) unavailable();
        return result;
      }
      const digest = detail && response.headers.get(header);
      if (Object.hasOwn(result, 'same_transcript')) {
        requireFields(result, ['ok','viewer_id','same_transcript','current_source_id','ghost_audit']);
        if (result.same_transcript !== true || !headers[header] || headers[header] !== digest) unavailable();
      } else if (detail && !followUp) {
        receipts.delete(signal);
        if (/^[a-f0-9]{64}$/.test(digest)) {
          receipts.set(signal, {digest, id:fields.conversation_id, actorId, generation, binding});
        }
      }
      return result;
    } catch {
      // Neither fetch errors nor JSON parse errors are safe to expose.
      unavailable();
    }
  }

  return Object.freeze({
    readInbox: (input, signal) => read('inbox', input, signal),
    readConversation: (input, signal, followUp = false) => read('conversation', input, signal, followUp),
    readAttachment: (input, signal) => read('attachment', input, signal),
    readIdeaAnswer: (input, signal) => read('idea_answer', input, signal)
  });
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
    return {currentSession,...createManager3Transport({currentSession,fetchImpl,onDenied})};
  } catch {
    unavailable();
  }
}
