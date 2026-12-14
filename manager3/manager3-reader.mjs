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
    if (row.next_action !== undefined) {
      requireValid(['task','reply','assign','review'].includes(row.next_action));
      item.action = row.next_action;
      if (row.latest_message_id !== undefined) {
        requireValid(item.action === 'reply' || item.action === 'task');
        item.latest = positiveId(row.latest_message_id);
      }
      if (row.task_due_at !== undefined) {
        item.due = parseMessageTime(row.task_due_at);
        requireValid(item.action === 'task' && item.due !== null);
      }
      if (row.task_question !== undefined) {
        requireValid(item.due !== undefined && item.latest !== undefined && row.reply_context === undefined);
      }
      if (row.reply_context !== undefined) requireValid(item.action === 'reply');
      const question = item.action === 'task' ? row.task_question : row.reply_context;
      if (question !== undefined) {
        requireValid(typeof question === 'string' && question.trim() && Array.from(question).length <= 240);
        item.question = question;
      }
    }
    // No provider URLs, SVG, remote fallbacks or persistent profile cache.
    if (typeof row.portrait==='string' && row.portrait.length<=32800 &&
        /^data:image\/(?:png|jpeg|webp);base64,[A-Za-z0-9+/]+={0,2}$/.test(row.portrait)) {
      item.portrait=row.portrait;
    }
    // Use the server's display projection, never the raw callback payload.
    return Object.freeze({...item, preview: text(row.last_preview_text)});
  });
}

// A trailing button or system event does not replace the question. Treat
// unmarked customer input, including an attachment without text, as a new turn.
function unansweredQuestions(messages) {
  const indices = [];
  for (let i = messages.length - 1; i >= 0; --i) {
    const m = messages[i];
    if (m.sender_type === 'manager') break;
    if (m.sender_type !== 'customer' || m.service_action) continue;
    if (m.is_bot != null && typeof m.is_bot !== 'boolean') break;
    if (m.is_bot || ['callback','start','bot_started','spam'].includes(m.event_type)) continue;
    indices.push(i);
  }
  return indices.reverse();
}

// The server must authorize the audit and bind the projection to this read.
// A missing or stale suggestion must never prevent reading the conversation.
// The view must discard the text at expiresAt and on any context change.
function verifiedExpiry(result, id, questionId, last) {
  const ghost = result.ghost_audit;
  if (ghost?.state !== 'ready' || !last
      || typeof ghost.draft !== 'string' || !ghost.draft.trim()
      || typeof ghost.expires_at !== 'string'
      || !/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/.test(ghost.expires_at)) return null;
  try {
    // Service events may follow the last eligible customer input. Requiring
    // identical IDs would hide a valid reply after a callback or status update.
    const sourceId = positiveId(result.current_source_id);
    if (questionId !== sourceId
        || positiveId(ghost.viewer_id) !== positiveId(result.viewer_id)
        || positiveId(ghost.conversation_id) !== id
        || positiveId(ghost.latest_message_id) !== positiveId(last.id)
        || positiveId(ghost.last_tourist_message_id) !== sourceId) return null;
    const utc = ghost.expires_at.replace(' ', 'T') + '.000Z';
    const expiresAt = Date.parse(utc);
    if (!Number.isFinite(expiresAt) || new Date(expiresAt).toISOString() !== utc) return null;
    return expiresAt;
  } catch {
    return null;
  }
}

function currentGhost(result, id, questionId) {
  const expiresAt = verifiedExpiry(result, id, questionId, result.messages.at(-1));
  if (expiresAt === null || expiresAt <= Date.now()) return null;
  // Match textarea.value so undoing an edit cannot turn an unchanged
  // multiline Ghost into a manual draft that survives unlinking a trip.
  return {text: result.ghost_audit.draft.replace(/\r\n?/g, '\n'), expiresAt};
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
    let author = ['customer','manager','ai','bot','system'].includes(message.sender_type)
      ? message.sender_type : 'other';
    const action = message.service_action;
    if (action != null) requireValid(action.type === 'callback' && typeof action.label === 'string');
    // A callback may refer to the bot's original message, not the actor who clicked it.
    if (author === 'customer' && action == null && message.is_bot === true) author = 'bot';
    const files = [];
    if (author === 'customer' && action == null && ['max','telegram'].includes(header.channel)
        && Array.isArray(message.attachments) && message.attachments.length <= 21) {
      for (const file of message.attachments) {
        if (!['image','video','audio','file'].includes(file?.type)
            || !Number.isInteger(file.index) || file.index < 0 || file.index > 20
            || typeof file.revision !== 'string' || !/^[a-f0-9]{64}$/.test(file.revision)
            || files.some(value => value.index === file.index)) continue;
        files.push({type:file.type, index:file.index, revision:file.revision});
      }
    }
    return {id, author, callback: action != null, text: text(action ? action.label : message.text),
      ...(files.length ? {files} : {}),
      attachment: Array.isArray(message.attachments) && message.attachments.length > 0,
      createdAt: text(message.created_at)};
  });
  const view = {state: 'conversation', header, messages, hasEarlier: result.history.has_more};
  // Event flags can change which question a reply answers without changing
  // any displayed text. Keep the normalized ID private to the read series.
  const earlier = unansweredQuestions(result.messages);
  const questionIndex = earlier.pop();
  const source = result.messages[questionIndex];
  const questionId = source ? positiveId(source.id) : null;
  const ghost = currentGhost(result, header.id, questionId);
  // Only the verified question may be targeted. Its position is local to this
  // exact transcript, including when a late suggestion reuses the first view.
  if (source) view.questionIndex = questionIndex;
  if (earlier.length) view.earlierQuestions = earlier;
  if (ghost) view.ghost = {...ghost, sourceIndex: view.questionIndex};
  return {view, questionId, questionTime: source?.created_at};
}

// The same label can be typed by a customer or projected from a button click.
// Compare only the projected fields, without serializing either transcript.
function sameTranscript(a, b) {
  if (a.header.name !== b.header.name || a.hasEarlier !== b.hasEarlier
      || a.messages.length !== b.messages.length) return false;
  // An earlier turn can become a service event while the last question
  // and all visible strings remain unchanged.
  if (a.earlierQuestions?.length !== b.earlierQuestions?.length ||
      a.earlierQuestions?.some((index,i) => index !== b.earlierQuestions[i])) return false;
  return a.messages.every((m, i) => {
    const n = b.messages[i];
    return m.id === n.id && m.author === n.author && m.callback === n.callback
      && m.text === n.text && m.attachment === n.attachment && m.createdAt === n.createdAt
      && m.files?.length === n.files?.length
      && (!m.files || m.files.every((file,j) => file.revision === n.files[j].revision
        && file.type === n.files[j].type && file.index === n.files[j].index));
  });
}

// Use the same clock for displayed messages and follow-up scheduling.
// A parser can normalize impossible dates and 24:00 into the next day.
export function parseMessageTime(stamp) {
  if (typeof stamp !== 'string' || !/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/.test(stamp)) return null;
  const time = Date.parse(stamp);
  return Number.isFinite(time) && new Date(time).toISOString() === stamp.slice(0,-1) + '.000Z' ? time : null;
}

// Bound the whole read, including JSON decoding. A cancelled adapter can
// still settle later, or ignore its signal and never settle at all.
export async function boundedManagerRead(controller, start) {
  const {signal} = controller;
  signal.throwIfAborted();
  const limit = 20000;
  const started = performance.now();
  let cancel;
  const timer = setTimeout(() => controller.abort(), limit);
  try {
    const result = await new Promise((resolve, reject) => {
      cancel = () => reject(new Error('manager3_read_unavailable'));
      signal.addEventListener('abort', cancel, {once:true});
      Promise.resolve(start(signal)).then(resolve, reject);
    });
    // Decoding can keep the event loop busy past the deadline. Promise
    // callbacks can then run before the timer, even on a successful read.
    if (performance.now() - started >= limit) controller.abort();
    if (signal.aborted) throw new Error('manager3_read_unavailable');
    return result;
  } finally {
    clearTimeout(timer);
    signal.removeEventListener('abort', cancel);
  }
}

// Keep four sequential reads and the same 15.5 s timer budget. Cover the
// observed readiness window around four to five seconds without a reload.
const followUpDelays = [1500, 2500, 1500, 10000];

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
  function readDetail(row, followUp = false) {
    return boundedManagerRead(controller, signal =>
      readConversation({conversation_id: row.id, before_id: 0, open_unread: false}, signal, followUp));
  }

  function checkMissing(row, ticket, session, initial, result, started, attempt) {
    const sentAt = parseMessageTime(initial.questionTime);
    if (sentAt === null) return;
    if (result.ghost_audit == null) {
      checkLater(row, ticket, session, initial, sentAt, attempt);
      return;
    }
    // A non-empty but expired audit is normally terminal. Only when expiry
    // crossed this read may the server renew it once, within the same budget.
    const expiry = verifiedExpiry(result, row.id, initial.questionId, initial.view.messages.at(-1));
    if (expiry > started && expiry <= Date.now() && sentAt <= expiry) {
      checkLater(row, ticket, session, initial, expiry, attempt, true);
    }
  }

  // One bounded series per selection. No list refresh, overlapping reads or
  // subscription. Switching away invalidates even a response already in flight.
  function checkLater(row, ticket, session, initial, recorded, attempt = 0, afterExpiry = false) {
    const {view} = initial;
    const delay = afterExpiry ? 0 : followUpDelays[attempt];
    if (recorded === null || attempt >= followUpDelays.length || ticket !== intent
        || recorded > Date.now() || Date.now() + delay > recorded + 120000) return;
    followUp = setTimeout(async () => {
      if (ticket !== intent) return;
      followUp = null;
      const started = Date.now();
      try {
        requireValid(opened === row && matches(scope(), session));
        if (Date.now() < recorded || Date.now() > recorded + 120000) return;
        const result = await readDetail(row, true);
        if (ticket !== intent) return;
        requireValid(opened === row && matches(scope(), session) && result?.ok === true
          && positiveId(result.viewer_id) === session.actor);
        // The transport accepts a compact answer only for this selection's
        // authenticated projection. Still verify the Ghost against the visible question.
        const unchanged = result.same_transcript === true;
        let next, questionId;
        if (unchanged) {
          const ghost = currentGhost({...result, messages:view.messages}, row.id, initial.questionId);
          next = ghost ? {...view, ghost:{...ghost, sourceIndex:view.questionIndex}} : view;
        } else {
          ({view:next, questionId} = transcript(result, row));
        }
        if (ticket !== intent) return;
        requireValid(matches(scope(), session));
        // A message may be edited in place. Never attach a different context
        // to the transcript being read, even if the last ID is unchanged.
        if (!unchanged && (questionId !== initial.questionId || !sameTranscript(view, next))) {
          present({...view,changed:true});
          return;
        }
        if (next.ghost) {
          next.messages = view.messages;
          scheduleExpiry(next, ticket, session);
          present(next);
        } else if (!afterExpiry) {
          checkMissing(row, ticket, session, initial, result, started, attempt + 1);
        }
      } catch {
        if (ticket === intent) clear('unavailable');
      }
    }, delay);
    followUp.unref?.();
  }

  async function load(isInbox, input, returningFrom) {
    const ticket = ++intent;
    resetSelection();
    try {
      const session = scope();
      if (isInbox) {
        requireValid(queues.includes(input));
        // Reuse only the visible side panel from this exact admission.
        // Withdraw all row capabilities even on return, before starting I/O.
        if (returningFrom) requireValid(matches(inboxScope, session) && listed.has(returningFrom));
        inboxScope = null;
        listed = new WeakSet();
      } else {
        requireValid(matches(inboxScope, session) && listed.has(input));
      }
      // Revoke the previous transcript before awaiting any I/O, including A → B → A.
      present({state: isInbox ? 'loading-inbox' : 'loading-conversation'}, returningFrom);
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session));
      controller = new AbortController();
      const started = Date.now();
      const result = isInbox
        ? await boundedManagerRead(controller, signal => readInbox({queue: input, project_key: 'anytour'}, signal))
        : await readDetail(input);
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session) && result?.ok === true);
      requireValid(positiveId(result.viewer_id) === session.actor);
      const initial = isInbox ? null : transcript(result, input);
      const view = isInbox ? {state: 'inbox', rows: inbox(result), hasMore: result.has_more === true} : initial.view;
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session));
      if (isInbox) {
        listed = new WeakSet(view.rows);
        inboxScope = session;
      } else {
        opened = input;
        if (view.ghost) scheduleExpiry(view, ticket, session);
        else checkMissing(input, ticket, session, initial, result, started, 0);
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
    list: (queue, returningFrom) => load(true, queue, returningFrom),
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
