// No transport, session credentials or UI. Only the two explicitly supplied reads.
// The host must replace the view synchronously and use textContent for all strings.
const queues = ['mine', 'waiting', 'all'];
const channels = ['max', 'telegram', 'website'];

function requireValid(condition) {
  if (!condition) throw new Error('invalid_projection');
}

function positiveId(value) {
  const id = typeof value === 'string' && /^[1-9][0-9]*$/.test(value) ? Number(value) : value;
  requireValid(Number.isSafeInteger(id) && id > 0);
  return id;
}

function text(value) {
  if (value == null) return '';
  requireValid(typeof value === 'string');
  return value;
}

function conversation(row) {
  requireValid(row?.project_key === 'anytour' && channels.includes(row.channel));
  return {id: positiveId(row.id), channel: row.channel, name: text(row.display_name)};
}

const reasons = new Map([
  ['task_due', 'Наступил срок задачи'],
  ['unassigned', 'Нет ответственного'],
  ['recent', 'Последняя активность']
]);

function inbox(result) {
  requireValid(result.has_more === undefined || typeof result.has_more === 'boolean');
  requireValid(Array.isArray(result.conversations) && result.conversations.length <= 100);
  const seen = new Set();
  return Array.from(result.conversations, row => {
    const item = conversation(row);
    requireValid(!seen.has(item.id));
    seen.add(item.id);
    if (row.priority_reason !== undefined) {
      requireValid(reasons.has(row.priority_reason));
      item.priority = row.priority_reason;
      item.reason = reasons.get(item.priority);
    }
    // Use the server's display projection, never the raw callback payload.
    return Object.freeze({...item, preview: text(row.last_preview_text)});
  });
}

// The server must authorize the audit and bind the projection to this read.
// A missing or stale suggestion must never prevent reading the conversation.
// The view must discard the text at expiresAt and on any context change.
function currentGhost(result, id) {
  const ghost = result.ghost_audit;
  const last = result.messages.at(-1);
  if (ghost?.state !== 'ready' || !last
      || typeof ghost.draft !== 'string' || !ghost.draft.trim()
      || typeof ghost.expires_at !== 'string'
      || !/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(ghost.expires_at)) return null;
  try {
    // Service events may follow the last eligible customer input. Requiring
    // identical IDs would hide a valid reply after a callback or status update.
    const sourceId = positiveId(result.current_source_id);
    const source = result.messages.find(message => positiveId(message.id) === sourceId);
    if (source?.sender_type !== 'customer' || source.service_action || source.is_bot
        || ['callback','start','bot_started','spam'].includes(source.event_type)
        || result.messages.some(message => message.sender_type === 'manager' && positiveId(message.id) > sourceId)
        || positiveId(ghost.viewer_id) !== positiveId(result.viewer_id)
        || positiveId(ghost.conversation_id) !== id
        || positiveId(ghost.latest_message_id) !== positiveId(last.id)
        || positiveId(ghost.last_tourist_message_id) !== sourceId) return null;
    const utc = ghost.expires_at.replace(' ', 'T') + '.000Z';
    const expiresAt = Date.parse(utc);
    if (!(expiresAt > Date.now()) || new Date(expiresAt).toISOString() !== utc) return null;
    return {text: ghost.draft, expiresAt};
  } catch {
    return null;
  }
}

function transcript(result, selected) {
  const header = conversation(result.conversation);
  requireValid(header.id === selected.id && header.channel === selected.channel);
  requireValid(result.history?.mode === 'latest' && typeof result.history.has_more === 'boolean');
  requireValid(Array.isArray(result.messages) && result.messages.length <= 200);
  let previous = 0;
  const messages = Array.from(result.messages, message => {
    const id = positiveId(message.id);
    requireValid(id > previous);
    previous = id;
    requireValid(positiveId(message.conversation_id) === header.id);
    const author = ['customer','manager','ai','bot','system'].includes(message.sender_type)
      ? message.sender_type : 'other';
    const action = message.service_action;
    if (action != null) requireValid(action.type === 'callback' && typeof action.label === 'string');
    return {id, author, text: text(action ? action.label : message.text),
      attachment: Array.isArray(message.attachments) && message.attachments.length > 0,
      createdAt: text(message.created_at)};
  });
  const view = {state: 'conversation', header, messages, hasEarlier: result.history.has_more};
  const ghost = currentGhost(result, header.id);
  if (ghost) view.ghost = ghost;
  return view;
}

// This limits extra reads only. The server remains the sole source of eligibility
// and authorization. Never infer a timezone for historical SQL timestamps.
function questionTime(messages) {
  for (let i = messages.length - 1; i >= 0; --i) {
    const m = messages[i];
    if (m.sender_type === 'manager') return null;
    if (m.sender_type !== 'customer' || m.service_action || m.is_bot
        || ['callback','start','bot_started','spam'].includes(m.event_type)) continue;
    const stamp = m.created_at;
    if (typeof stamp !== 'string' || !/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(stamp)) return null;
    const time = Date.parse(stamp);
    return Number.isFinite(time) && new Date(time).toISOString() === stamp.slice(0,-1) + '.000Z' ? time : null;
  }
  return null;
}

// Preserve each full comparison's delay from the previous response. Space
// the smaller probes between the two request starts, without an extra read.
const followUps = [
  {delay:1500, probes:0}, {delay:2000, probes:0},
  {delay:4000, probes:1}, {delay:8000, probes:3}
];

function comparisonWindow(index, started) {
  const step = followUps[index];
  if (!step) return [];
  const now = Date.now();
  // A stall must not bring probes right up against the preceding response.
  const latency = Math.min(1000, Math.max(0, now - started));
  const spacing = (step.delay + latency) / (step.probes + 1);
  const end = now + step.delay;
  const checks = [];
  for (let left = step.probes; left > 0; --left) {
    checks.push({probe:true, due:end - Math.floor(left * spacing)});
  }
  checks.push({probe:false, due:end});
  return checks;
}

/**
 * currentSession() is a synchronous local observation of the existing admission.
 * A fresh generation is required on every session/access change, even for one actor.
 * The host must also call clear() immediately on logout, revocation or pagehide.
 */
export function createManager3Reader({currentSession, readInbox, readConversation, present}) {
  requireValid([currentSession, readInbox, readConversation, present].every(fn => typeof fn === 'function'));
  let intent = 0;
  let opened = null;
  let expiry = null;
  let followUp = null;
  let controller = null;
  function resetSelection() {
    opened = null;
    clearTimeout(followUp);
    followUp = null;
    clearTimeout(expiry);
    expiry = null;
    controller?.abort();
    controller = null;
  }
  function scheduleExpiry(view, ticket, session) {
    const {ghost, ...withoutGhost} = view;
    const wait = ghost.expiresAt - Date.now();
    expiry = setTimeout(() => {
      if (ticket !== intent) return;
      expiry = null;
      try {
        requireValid(matches(scope(), session));
      } catch {
        clear('unavailable');
        return;
      }
      present(withoutGhost);
    }, Math.max(0, Math.min(wait, 2147483647)));
    expiry.unref?.();
  }
  let inboxScope = null;
  // Only the actual rows of the latest accepted list may initiate a read.
  // Weak membership keeps neither conversation contents nor previous lists alive.
  let listed = new WeakSet();

  function scope() {
    const session = currentSession();
    requireValid(session?.admitted === true && Number.isSafeInteger(session.generation) && session.generation >= 0);
    // A repeated login can keep the same actor, generation and CSRF token.
    return {actor: positiveId(session.actorId), generation: session.generation, binding:session.binding};
  }
  function matches(left, right) {
    return left?.actor === right.actor && left?.generation === right.generation && left?.binding === right.binding;
  }
  function clear(state = 'cleared') {
    ++intent;
    resetSelection();
    listed = new WeakSet();
    inboxScope = null;
    present({state});
  }
  function readDetail(row, probe = false) {
    const input = {conversation_id: row.id, before_id: 0, open_unread: false};
    if (probe) input.check_ghost = true;
    return readConversation(input, controller.signal);
  }

  // One bounded series per selection. No list refresh, overlapping reads or
  // subscription. Switching away invalidates even a response already in flight.
  function checkLater(row, ticket, session, view, recorded, index = 0, checks = comparisonWindow(0, Date.now())) {
    if (recorded === null || ticket !== intent || recorded > Date.now()) return;
    // Skip missed probes, never the final comparison of a window.
    let step = checks.shift();
    while (step?.probe && step.due <= Date.now()) step = checks.shift();
    if (!step) return;
    const {due} = step;
    if (due > recorded + 120000) return;
    followUp = setTimeout(async () => {
      if (ticket !== intent) return;
      followUp = null;
      try {
        requireValid(opened === row && matches(scope(), session));
        if (Date.now() < recorded || Date.now() > recorded + 120000) return;
        const started = Date.now();
        const result = await readDetail(row, step.probe);
        if (ticket !== intent) return;
        requireValid(opened === row && matches(scope(), session) && result?.ok === true
          && positiveId(result.viewer_id) === session.actor);
        if (step.probe && Object.hasOwn(result, 'conversation_id')) {
          requireValid(Reflect.ownKeys(result).length === 4 && result.ghost_audit === null
            && result.conversation_id === row.id && matches(scope(), session));
          checkLater(row, ticket, session, view, recorded, index, checks);
          return;
        }
        const next = transcript(result, row);
        if (ticket !== intent) return;
        requireValid(matches(scope(), session));
        // A message may be edited in place. Never attach a different context
        // to the transcript being read, even if the last ID is unchanged.
        if (JSON.stringify(view.messages) !== JSON.stringify(next.messages)
            || view.header.name !== next.header.name || view.hasEarlier !== next.hasEarlier) {
          present({...view,changed:true});
          return;
        }
        if (next.ghost) {
          next.messages = view.messages;
          scheduleExpiry(next, ticket, session);
          present(next);
        } else if (result.ghost_audit == null) {
          if (step.probe) checkLater(row, ticket, session, view, recorded, index, checks);
          else checkLater(row, ticket, session, view, recorded, index + 1, comparisonWindow(index + 1, started));
        }
      } catch {
        if (ticket === intent) clear('unavailable');
      }
    }, Math.max(0, due - Date.now()));
    followUp.unref?.();
  }

  async function load(isInbox, input) {
    const ticket = ++intent;
    resetSelection();
    try {
      const session = scope();
      if (isInbox) {
        requireValid(queues.includes(input));
        inboxScope = null;
        listed = new WeakSet();
      } else {
        requireValid(matches(inboxScope, session) && listed.has(input));
      }
      // Revoke the previous transcript before awaiting any I/O, including A → B → A.
      present({state: isInbox ? 'loading-inbox' : 'loading-conversation'});
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session));
      controller = new AbortController();
      const result = isInbox
        ? await readInbox({queue: input, project_key: 'anytour'}, controller.signal)
        : await readDetail(input);
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session) && result?.ok === true);
      requireValid(positiveId(result.viewer_id) === session.actor);
      const view = isInbox ? {state: 'inbox', rows: inbox(result), hasMore: result.has_more === true} : transcript(result, input);
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session));
      if (isInbox) {
        listed = new WeakSet(view.rows);
        inboxScope = session;
      } else {
        opened = input;
        if (view.ghost) scheduleExpiry(view, ticket, session);
        else if (result.ghost_audit == null) {
          checkLater(input, ticket, session, view, questionTime(result.messages));
        }
      }
      present(view);
      return true;
    } catch {
      // Late failures must not revoke the newly opened conversation or account.
      if (ticket === intent) clear('unavailable');
      return false;
    }
  }
  return Object.freeze({
    list: queue => load(true, queue),
    open: row => load(false, row),
    // In-process selection only. Do not encode as a URL, persist or auto-open.
    // A future destination must verify the originating session and ACL itself.
    manager2Intent(row) {
      if (!opened || row !== opened) return null;
      try {
        if (matches(inboxScope, scope())) return Object.freeze({conversation_id: row.id});
      } catch {
        // Fail closed if local admission cannot be observed.
      }
      clear('unavailable');
      return null;
    },
    clear: () => clear()
  });
}

// The session owner dispatches 'change' synchronously on logout, identity or ACL
// changes. A restored page must pass admission again before the next list read.
export function bindManager3Lifetime(reader, sessionEvents, page) {
  const clear = reader.clear;
  const onVisibility = () => { if (page.document.hidden) clear(); };
  sessionEvents.addEventListener('change', clear);
  page.addEventListener('pagehide', clear);
  page.document.addEventListener('visibilitychange', onVisibility);
  return () => {
    sessionEvents.removeEventListener('change', clear);
    page.removeEventListener('pagehide', clear);
    page.document.removeEventListener('visibilitychange', onVisibility);
    clear();
  };
}
