// No transport, session credentials or UI. Only explicitly supplied reads.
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
const queueReasons = new Map([
  ['support','Срочная помощь'], ['booking','Бронь или оплата'], ['promise','Срок обещания'],
  ['attachment','Проверить вложение'],
  ['waiting','Ждёт ответа'], ['unassigned','Без менеджера'], ['reply','Нужен ответ'],
  ['task','Срок задачи'], ['courtesy','Короткий ответ'], ['review','Последняя активность']
]);

// Optional personal setting. Neither malformed data nor an old server may
// hide a question. Use the server clock even when the device is misconfigured.
export function parseIdeaDeferral({defer_version:version,defer_until:until,defer_now:now}) {
  if (typeof version!=='string' || !/^[a-f0-9]{64}$/.test(version) ||
      !Number.isSafeInteger(now) || now<1 || now>253402299899 ||
      !Number.isSafeInteger(until) || (until!==0 && (until<=now || until-now>900))) return null;
  return Object.freeze({version,until,now});
}

// 11:00 Moscow is 08:00 UTC. The server alone determines the next opening.
export function validOfferPlan(outcome,until) {
  return ['sent','waiting','booking','irrelevant','revisit'].includes(outcome) &&
    Number.isSafeInteger(until) && until>0 && until<=253402300799 && until%86400===28800;
}

export function parseOfferReview(input) {
  if (!input || typeof input!=='object' || Array.isArray(input)) return null;
  const planned=Object.hasOwn(input,'outcome');
  if (Reflect.ownKeys(input).length!==(planned?5:4) ||
      !['version','until','now','deadline'].every(key=>Object.hasOwn(input,key))) return null;
  const {version,until,now,deadline}=input;
  if (typeof version!=='string' || !/^[a-f0-9]{64}$/.test(version) ||
      !Number.isSafeInteger(now) || now<1 || !Number.isSafeInteger(deadline) || deadline>253402300799 ||
      deadline<=now || deadline-now>86400 || deadline%86400!==28800) return null;
  if (planned) {
    const {outcome}=input;
    if (!validOfferPlan(outcome,until) || until<deadline || until>deadline+6*86400) return null;
    return Object.freeze({version,until,now,deadline,outcome});
  }
  if (until!==0 && until!==deadline) return null;
  return Object.freeze({version,until,now,deadline});
}

// Optional display-only data. An invalid band never suppresses the dialogue.
function parseSalesPlan(raw) {
  if (!raw || typeof raw!=='object' || Array.isArray(raw) || Reflect.ownKeys(raw).length!==5 ||
      !['reason','next_at','fit','commission','chance'].every(key=>Object.hasOwn(raw,key))) return null;
  const {reason,next_at,fit,commission,chance}=raw;
  if (!['first','booking','correct','terms','near','reply','confirm','match','request'].includes(reason) ||
      !Number.isSafeInteger(next_at) || next_at<1 || next_at>253402300799 || next_at%3600!==0 ||
      !['unknown','match','partial','mismatch'].includes(fit)) return null;
  if ((commission!=='unknown' || chance!=='unknown') && (fit!=='match' ||
      !['under500','500-999','1000-2999','3000-4999','5000-9999','10000+'].includes(commission) ||
      !['under5','5-9','10-19','20-39','40+'].includes(chance))) return null;
  return Object.freeze({reason,next_at,fit,commission,chance});
}

const tripReasons = new Map([
  ['reprice',['near_departure','later_departure']],
  ['ask_review',['returned']],
  ['early_booking',['early_interest','past_early']],
  ['new_year',['holiday_interest']]
]);

// Keep the Moscow calendar day unchanged, even on a device in another time zone.
function tripDay(value) {
  requireValid(typeof value === 'string' && /^\d{4}-\d\d-\d\d$/.test(value));
  const [year,month,day] = value.split('-').map(Number);
  const leap = year % 4 === 0 && (year % 100 !== 0 || year % 400 === 0);
  const days = [31,leap ? 29 : 28,31,30,31,30,31,31,30,31,30,31];
  requireValid(year > 0 && day > 0 && day <= days[month-1]);
  return value;
}

// An idea can explain ordering. Only the authenticated transcript supplies Ghost text.
function ideaSummary(raw) {
  const {action,reason,ghost} = raw;
  const idea = {action,reason,ghost};
  if (Object.hasOwn(raw,'date_conflict')) {
    requireValid(raw.date_conflict===true && Object.keys(raw).length===4 &&
      reason==='review' && ghost===false && action==='check_offer');
    return Object.freeze({...idea,salesCheck:'date'});
  }
  if (Object.hasOwn(raw,'sales_check')) {
    const salesCheck=raw.sales_check;
    requireValid(Object.keys(raw).length===4 && reason==='review' && ghost===false &&
      (action==='check_booking' ? ['checkout','decision'].includes(salesCheck) :
        action==='check_offer' && ['origin','party','changes','opportunity','first_check','terms'].includes(salesCheck)));
    return Object.freeze({...idea,salesCheck});
  }
  // Only the fact that the estimate contributed. Keep amounts and inputs private.
  if (raw.profit === true) idea.profit = true;
  else if (raw.baseline === true) idea.baseline = true;
  if (idea.baseline && raw.contextual === true) idea.contextual = true;
  if (raw.long_wait === true) idea.longWait = true;
  // Only an explicit, internally consistent review may leave the active list.
  if (raw.backlog === true) {
    requireValid(action === 'review' && reason === 'review' && ghost === false && !idea.longWait);
    idea.backlog = true;
  }
  if (Object.hasOwn(raw,'unanswered')) {
    requireValid(raw.unanswered===true && idea.backlog && Object.keys(raw).length===5);
    idea.unanswered=true;
  }
  if (Object.hasOwn(raw,'departure_soon')) {
    requireValid(raw.departure_soon===true && reason==='urgent' && ghost===false &&
      ['prepare_selection','assign'].includes(action));
    idea.departureSoon=true;
  }
  const hasDay = Object.hasOwn(raw,'day');
  if (Object.hasOwn(raw,'offer_at')) {
    requireValid(action === 'check_offer' && reason === 'review' && ghost === false && !idea.longWait &&
      !hasDay && !Object.hasOwn(raw,'at') && !Object.hasOwn(raw,'since') && parseMessageTime(raw.offer_at)!==null);
    idea.offerAt=raw.offer_at;
  }
  if (tripReasons.has(action)) {
    requireValid(tripReasons.get(action).includes(reason) && hasDay === ['reprice','ask_review'].includes(action)
      && ghost === false && !Object.hasOwn(raw,'at') && !Object.hasOwn(raw,'since'));
    if (hasDay) idea.day = tripDay(raw.day);
    return Object.freeze(idea);
  }
  requireValid(!hasDay && ['reply','clarify','check_offer','prepare_selection','check_booking','promise',
    'task','assign','review'].includes(action));
  requireValid(['overdue','due','soon','planned','booking','urgent','waiting','incoming',
    'restricted','review','unassigned','new_request'].includes(reason) && typeof ghost === 'boolean');
  for (const key of ['at','since']) {
    if (!Object.hasOwn(raw,key)) continue;
    requireValid(parseMessageTime(raw[key]) !== null);
    idea[key] = raw[key];
  }
  return Object.freeze(idea);
}

const feedKeys = ['all','urgent','sale','watch','review'];
function listInput(queue, ideas, page, feed) {
  requireValid(Number.isSafeInteger(page) && page >= 1 && (ideas || page === 1));
  const input = {queue,project_key:'anytour'};
  if (feed!==undefined) {
    requireValid(ideas && feedKeys.includes(feed));
    input.feed=feed;
  }
  if (page > 1) input.page = page;
  return input;
}

// Two independently ranked slices share the page number. A queue can shrink
// between clicks. Only the server can decide which page is now the last.
function projectPagination(view, result, requested, feed) {
  const keys=['ideas_page','ideas_pages','ideas_total','deferred_total','backlog_total','ideas_revision','ideas_previous_revision'];
  if (!keys.some(key=>Object.hasOwn(result,key))) {
    requireValid(requested === 1 && feed===undefined);
    return;
  }
  const {ideas_page:page,ideas_pages:pages,ideas_total:total,deferred_total:deferred} = result;
  requireValid([page,pages,total,deferred].every(Number.isSafeInteger) && total >= 0 && deferred >= 0 &&
    pages === Math.max(1,Math.ceil(total/100),Math.ceil(deferred/100)) && page === Math.min(requested,pages));
  const size = count => Math.max(0,Math.min(100,count - (page-1)*100));
  const held = view.rows.filter(row=>row.deferral?.until).length;
  requireValid(held === size(deferred) && view.rows.length-held === size(total) &&
    (result.has_more === undefined || result.has_more === (total > page*100)));
  const pagination = {page,pages,total,deferred};
  if (feed!==undefined) {
    const f=result.feeds;
    requireValid(f?.selected===feed && Object.keys(f).length===6 && total===f[feed] &&
      feedKeys.every(key=>Number.isSafeInteger(f[key]) && f[key]>=0) &&
      f.all>=f.watch+Math.max(f.sale,f.urgent) && (result.backlog_total??0)===(feed==='review'?total:0));
    const watches=feed==='watch'?size(total):feed==='all'?size(total)-size(total-f.watch):0;
    requireValid(result.observations.length===watches && view.rows.every(row=>{
      if (row.deferral?.until) return true;
      if (row.idea.backlog) return feed==='review';
      return feed==='all' || (feed==='watch' && row.ideaLane==='watch') ||
        (['urgent','sale'].includes(feed) && (row.ideaLane===feed || row.ideaLane==='both'));
    }));
    pagination.feeds=Object.freeze({...f});
  }
  if (Object.hasOwn(result,'backlog_total')) {
    const backlog = result.backlog_total;
    requireValid(Number.isSafeInteger(backlog) && backlog >= 0 && backlog <= total);
    const first = size(total - backlog);
    requireValid(view.rows.filter(row=>!row.deferral?.until).every((row,i)=>!!row.idea.backlog === (i>=first)));
    pagination.backlog = backlog;
  }
  for (const [field,key] of [['ideas_revision','revision'],['ideas_previous_revision','previousRevision']]) {
    if (!Object.hasOwn(result,field)) continue;
    const revision = result[field];
    requireValid(typeof revision === 'string' && /^[a-f0-9]{64}$/.test(revision));
    pagination[key] = revision;
  }
  requireValid(!pagination.previousRevision || (page > 1 && pagination.revision));
  view.pagination = Object.freeze(pagination);
}

function inbox(result, ideas = false, feed) {
  requireValid(result.has_more === undefined || typeof result.has_more === 'boolean');
  requireValid(Array.isArray(result.conversations) && result.conversations.length <= (ideas ? 200 : 100));
  let active=0, deferred=0;
  const seen = new Set();
  const items=Array.from(result.conversations, row => {
    const item = conversation(row);
    requireValid(!seen.has(item.id));
    seen.add(item.id);
    if (ideas) item.idea = ideaSummary(row.idea);
    if (ideas && Object.hasOwn(row,'idea_lane')) {
      requireValid(!item.idea.backlog && ['sale','urgent','both','service'].includes(row.idea_lane));
      item.ideaLane=row.idea_lane;
    }
    if (item.idea?.backlog || item.idea?.offerAt || item.idea?.salesCheck) requireValid(row.next_action === 'review');
    if (ideas && Object.hasOwn(row,'offer_review_reason')) {
      const reason=row.offer_review_reason, check=item.idea.salesCheck;
      requireValid(['requested','quoted','mismatch','mismatch_soon'].includes(reason) &&
        item.ideaLane===(reason==='mismatch'?'sale':'both') && row.next_action==='review' && row.priority_reason==='recent' &&
        (item.idea.offerAt || ['changes','opportunity'].includes(check) ||
         (reason==='mismatch_soon' && ['date','origin','party'].includes(check))));
      item.offerReviewReason=reason;
    }
    if (ideas && Object.hasOwn(row,'delivery_check')) {
      requireValid(row.delivery_check===true && item.idea.backlog &&
        Object.keys(row.idea).length===(item.idea.unanswered ? 5 : 4));
      item.deliveryCheck=true;
    }
    if (item.idea?.departureSoon) requireValid(row.next_action===(item.idea.action==='assign'?'assign':'reply'));
    if (parseMessageTime(row.recorded_at)!==null) item.recorded=row.recorded_at;
    if (typeof row.message_day==='string' && /^\d{4}-\d\d-\d\d$/.test(row.message_day)
        && parseMessageTime(row.message_day+'T00:00:00Z')!==null) item.day=row.message_day;
    if (row.priority_reason !== undefined) {
      requireValid(reasons.has(row.priority_reason));
      item.priority = row.priority_reason;
      item.reason = reasons.get(item.priority);
    }
    if (row.queue_reason !== undefined) {
      requireValid(queueReasons.has(row.queue_reason));
      item.queueReason=row.queue_reason;
      item.reason=queueReasons.get(item.queueReason);
      if (parseMessageTime(row.waiting_since)!==null) item.waitingSince=row.waiting_since;
    }
    if (row.next_action !== undefined) {
      requireValid(['task','reply','assign','review'].includes(row.next_action));
      item.action = row.next_action;
      // Urgent replies can take precedence without closing the existing task.
      if ((item.action==='task' || item.queueReason) && parseMessageTime(row.task_due_at)!==null) {
        item.due=row.task_due_at;
        if (row.fresh_deadline===true) item.freshDeadline=true;
      }
      if (!item.idea?.departureSoon && row.fresh_question===true && ['task','reply'].includes(item.action)) item.freshQuestion=true;
      if (!item.idea?.departureSoon && row.latest_message_id !== undefined) {
        requireValid(item.action === 'reply' || item.action === 'task');
        item.latest = positiveId(row.latest_message_id);
        if (item.action==='reply' && item.priority==='recent' && (!ideas || (
            ['waiting','incoming','booking','new_request'].includes(item.idea.reason) && !item.idea.at))) {
          const setting=parseIdeaDeferral(row);
          if (setting) item.deferral=setting;
        }
      }
    }
    if (ideas && item.action==='review' && item.priority==='recent' && !item.deliveryCheck && !item.idea.unanswered) {
      const state=parseOfferReview(row.review);
      if (state && (state.until ? item.idea.backlog : item.ideaLane==='sale' && item.idea.action==='check_offer')) {
        item.review=state;
      }
    }
    if (ideas && (item.ideaLane==='sale' || item.ideaLane==='both') && !row.defer_until) {
      const plan=parseSalesPlan(row.sales_plan);
      if (plan) item.salesPlan=plan;
    }
    // The second allowance is exclusively for the deferred section of Ideas.
    requireValid((item.deferral?.until ? ++deferred : ++active) <= 100);
    // No provider URLs, SVG, remote fallbacks or persistent profile cache.
    if (typeof row.portrait==='string' && row.portrait.length<=32800 &&
        /^data:image\/(?:png|jpeg|webp);base64,[A-Za-z0-9+/]+={0,2}$/.test(row.portrait)) {
      item.portrait=row.portrait;
    }
    // Use the server's display projection, never the raw callback payload.
    return Object.freeze({...item, preview: text(row.last_preview_text)});
  });
  if (feed!==undefined) {
    requireValid(Array.isArray(result.observations) && result.observations.length+active<=100);
    // A summary is not a conversation capability. Never copy transcript or customer fields.
    for (const raw of result.observations) {
      const id=positiveId(raw.id);
      requireValid(!seen.has(id) && Object.keys(raw).length===3 && ['telegram','max'].includes(raw.channel)
        && parseMessageTime(raw.at)!==null);
      seen.add(id);
      items.push(Object.freeze({id,channel:raw.channel,name:'Диалог №'+id,recorded:raw.at,action:'review',
        ideaLane:'watch',idea:Object.freeze({action:'review',reason:'review',ghost:false}),
        preview:'Турист отменил ожидание менеджера и продолжил поиск с ботом. Новый ответ пока не требуется.'}));
    }
  }
  return items;
}

// A trailing button or system event does not replace the question. Treat
// unmarked customer input, including an attachment without text, as a new turn.
export function latestQuestion(messages) {
  for (let i = messages.length - 1; i >= 0; --i) {
    const m = messages[i];
    if (m.sender_type === 'manager') break;
    if (m.sender_type !== 'customer' || m.service_action) continue;
    if (m.is_bot != null && typeof m.is_bot !== 'boolean') return null;
    if (m.is_bot || ['callback','start','bot_started','spam'].includes(m.event_type)) continue;
    return m;
  }
  return null;
}

// Only these codes can produce a private manager instruction. No server text
// from a watch can become a suggestion, an editor value or a transcript line.
const managerAdviceLabels = new Map([
  ['check_offer','Ghost · Сверьте условия предложения перед ответом'],
  ['prepare_selection','Ghost · Подготовьте подборку по условиям клиента'],
  ['no_contact','Ghost · Сейчас писать клиенту не нужно'],
  ['review','Ghost · Проверьте запрос перед ответом']
]);
export function manager3DecisionLabel(code) {
  return managerAdviceLabels.get(code);
}

// Explanations stay in the administrator's read-only panel. Never display
// arbitrary server text, a customer message or an internal identifier as a reason.
const managerPerspectiveLabels = new Map([
  ['active','В активной ленте. Проверьте страницу и фильтры.'],
  ['backlog','В разделе «На разбор».'],
  ['deferred','В отложенных у менеджера.'],
  ['restricted','Доставка приостановлена или связь ограничена.'],
  ['settled','Уже зафиксирован результат сделки или оплата.'],
  ['declined','Турист отказался от предложения.'],
  ['waiting_customer','Менеджер ждёт ответа туриста.'],
  ['no_action','Сейчас нет повода для карточки.'],
  ['unassigned','Менеджер не назначен. Нет открытого ожидания ответа.'],
  ['stale_promise','Срок обещания истёк семь дней назад или раньше.'],
  ['manual','Ожидание ответа снято вручную.'],
  ['no_message','Нет сообщения для карточки.'],
  ['no_contact','Сейчас нет основания для контакта.'],
  ['closed_stage','В CRM отмечено бронирование, закрытие или отказ.'],
  ['booking_record','В CRM есть запись о бронировании. Проверьте её статус.'],
  ['no_clock','Не удалось подтвердить время сообщения.'],
  ['no_receipt','Для проверки подборки нет подтверждения отправки.'],
  ['pending_send','Не удалось подтвердить результат отправки.'],
  ['recent_offer','С отправки подборки прошло меньше суток.'],
  ['quiet','Уже неделю или дольше нет нового повода для карточки.'],
  ['unavailable','Диалог недоступен в этом просмотре. Проверьте номер.']
]);
export function manager3PerspectiveLabel(code) {
  requireValid(managerPerspectiveLabels.has(code));
  return managerPerspectiveLabels.get(code);
}

// The server must authorize the audit and bind the projection to this read.
// A missing or stale suggestion must never prevent reading the conversation.
// The view must discard the text at expiresAt and on any context change.
function currentGhost(result, id, questionId) {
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
    if (questionId !== sourceId
        || positiveId(ghost.viewer_id) !== positiveId(result.viewer_id)
        || positiveId(ghost.conversation_id) !== id
        || positiveId(ghost.latest_message_id) !== positiveId(last.id)
        || positiveId(ghost.last_tourist_message_id) !== sourceId) return null;
    const utc = ghost.expires_at.replace(' ', 'T') + '.000Z';
    const expiresAt = Date.parse(utc);
    if (!(expiresAt > Date.now()) || new Date(expiresAt).toISOString() !== utc) return null;
    const suggestion = {text: ghost.draft, expiresAt};
    // Older servers and non-owner audits can display the text but cannot
    // attribute events. Never infer a version from the draft or a job ID.
    if (typeof ghost.ghost_id === 'string' && /^[a-f0-9]{64}$/.test(ghost.ghost_id)) {
      suggestion.ghostId = ghost.ghost_id;
    }
    return suggestion;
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
  if (header.channel === 'max' && Array.isArray(result.catalog_entries) && result.catalog_entries.length <= 20) {
    const entries = result.catalog_entries.filter(row => row?.conversation_id === header.id
      && typeof row.name === 'string' && row.name.trim() && typeof row.tvid === 'string'
      && /^[1-9][0-9]{0,8}$/.test(row.tvid) && parseMessageTime(row.created_at) !== null)
      .map(row => ({name:row.name, tvid:row.tvid, createdAt:row.created_at}));
    if (entries.length) view.catalogEntries = entries;
  }
  // Inspect the transcript only. A prepared answer in this independent
  // conversation read must not start a reply or a Ghost watch for a question.
  if (selected.deliveryCheck) return {view, questionId:null};
  // Event flags can change which question a reply answers without changing
  // any displayed text. Keep the normalized ID private to the read series.
  const source = latestQuestion(result.messages);
  const questionId = source ? positiveId(source.id) : null;
  const ghost = currentGhost(result, header.id, questionId);
  // Only the verified question may be targeted. Its position is local to this
  // exact transcript, including when a late suggestion reuses the first view.
  if (source) view.questionIndex = result.messages.indexOf(source);
  if (ghost) view.ghost = {...ghost, sourceIndex: view.questionIndex};
  return {view, questionId, questionTime: source?.created_at};
}

// The same label can be typed by a customer or projected from a button click.
// Compare only the projected fields, without serializing either transcript.
function sameTranscript(a, b) {
  if (a.header.name !== b.header.name || a.hasEarlier !== b.hasEarlier
      || a.messages.length !== b.messages.length) return false;
  if (a.catalogEntries?.length !== b.catalogEntries?.length || a.catalogEntries?.some((entry,i) => {
    const other = b.catalogEntries[i];
    return entry.name !== other.name || entry.tvid !== other.tvid || entry.createdAt !== other.createdAt;
  })) return false;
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
export async function boundedManagerRead(controller, start, limit = 20000) {
  const {signal} = controller;
  signal.throwIfAborted();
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

const followUpDelays = [1500, 2000, 4000, 8000];

/**
 * currentSession() is a synchronous local observation of the existing admission.
 * A fresh generation is required on every session/access change, even for one actor.
 * The host must also call clear() immediately on logout, revocation or pagehide.
 */
export function createManager3Reader({currentSession, readInbox, readIdeas, feeds=false, readPerspective, readConversation, readGhostWatch, canWatch, present, ghostObservation}) {
  requireValid([currentSession, readInbox, readConversation, present].every(fn => typeof fn === 'function'));
  let intent = 0;
  let opened = null;
  let opening = null;
  let expiry = null;
  let followUp = null;
  let controller = null;
  let background = null;
  // Only fresh full projections can establish a newly observed question.
  // Never reuse this permission for advice, expiry or a superseded view.
  function presentConversation(view, result) {
    if (ghostObservation && !view.ghost && view.questionIndex !== undefined) {
      const observation = ghostObservation(result, view.messages[view.questionIndex].id);
      if (observation) return present({...view, observation});
    }
    present(view);
  }
  function resetSelection() {
    background?.abort();
    background = null;
    opened = null;
    opening = null;
    clearTimeout(followUp);
    followUp = null;
    clearTimeout(expiry);
    expiry = null;
    controller?.abort();
    controller = null;
  }
  function scheduleExpiry(view, ticket, session) {
    const {ghost, ...withoutGhost} = view;
    // The server's maximum UTC DATETIME binds this reply to its input, with no expiry timer.
    if (ghost.expiresAt === Date.UTC(9999,11,31,23,59,59)) return;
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
  let previousPage;
  const supportsIdeas = () => typeof readIdeas === 'function';

  function admitRows(rows,managerId) {
    // A manager projection can retain DOM identity across polls but grants
    // no selection, transcript, Ghost or editor capability to the viewer.
    listed = managerId ? new WeakSet() : new WeakSet(rows.filter(row=>row.ideaLane!=='watch'));
    previousPage = supportsIdeas() && typeof WeakRef === 'function' ? {managerId,rows:new WeakRef(rows)} : null;
  }
  function pageRows(result, ideas, managerId, deferralNow, feed) {
    const rows = inbox(result, ideas, feed);
    const previous = previousPage && previousPage.managerId===managerId && previousPage.rows.deref();
    if (!previous) return rows;
    // Preserve button identity only for an unchanged, fully projected row.
    const prior = new Map(previous.map(row => [row.id,row]));
    return rows.map(row => {
      const old = prior.get(row.id);
      if (!old || (!managerId && old.ideaLane!=='watch' && !listed.has(old)) || Object.keys(old).length !== Object.keys(row).length) return row;
      const unchanged = Object.keys(row).every(key => {
        if (key === 'idea' || key === 'salesPlan') return JSON.stringify(old[key]) === JSON.stringify(row[key]);
        if (key === 'review') return old.review?.version===row.review.version &&
          old.review.until===row.review.until && old.review.deadline===row.review.deadline &&
          old.review.outcome===row.review.outcome;
        if (key === 'deferral') return old.deferral?.version === row.deferral.version &&
          old.deferral.until === row.deferral.until;
        return old[key] === row[key];
      });
      if (unchanged && row.deferral) deferralNow.set(old,row.deferral.now);
      return unchanged ? old : row;
    });
  }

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
    previousPage = null;
    inboxScope = null;
    present({state});
  }
  function readDetail(row, followUp = false) {
    return boundedManagerRead(controller, signal =>
      readConversation({conversation_id: row.id, before_id: 0, open_unread: false}, signal, followUp));
  }

  // The admitted watch may supply a manager-only decision. A suggestion or
  // a changed transcript still requires an authorized conversation read.
  function watchConversation(row, ticket, session, initial) {
    const selection = controller.signal;
    let readSignal = selection;
    let managerAdvice;
    let snapshot = initial, stale = false, failures = 0, recentUntil = 0, detailAfter = 0;
    // If generation started before opening, spend only the remainder of the
    // short window. Allow one second of clock skew in either direction and
    // up to 999 ms truncated from the server's whole-second UTC receipt.
    const recorded = parseMessageTime(initial.questionTime);
    const ageAtOpen = recorded === null ? Infinity : Date.now() - recorded;
    let detectedAt = !initial.view.ghost && ageAtOpen >= -1000 && ageAtOpen < 5000
      ? performance.now() - Math.max(0, ageAtOpen - 1000 - 999) : null;
    if (detectedAt !== null && ageAtOpen < 0) recentUntil = recorded;
    // Let the server wake a foreground read for this question only. Reopening
    // an old conversation or seeing a trailing service event must not renew it.
    function waitDeadline(age) {
      return age >= -1000 && age < 6000 ? performance.now() + 6000 - Math.max(0,age) : 0;
    }
    let waitUntil = waitDeadline(ageAtOpen);
    let shortIntervals = 0;
    // The server knows the actual receipt time. Its earliest hint bounds
    // one watch for this question, independent of the client's wall clock.
    let probeAt = Infinity, probed = false;
    function current() {
      if (ticket !== intent || selection.aborted) return false;
      requireValid(opened === row && matches(scope(), session));
      if (!canWatch || canWatch(row)) return true;
      clear();
      return false;
    }
    function schedule(started, waited = false, probe = false, fresh = false) {
      if (ticket !== intent || selection.aborted) return;
      const {view, questionId, questionTime} = snapshot;
      const now = Date.now(), time = parseMessageTime(questionTime);
      const recent = now < recentUntil || (time !== null && time <= now && now - time < 120000);
      const fast = questionId && recent && !managerAdvice && !(view.ghost?.expiresAt > now);
      let delay = failures ? Math.min(15000, 1800 * 2 ** (failures - 1)) : fast ? 450 : 900;
      // Start on the next turn, after the initial view has been presented.
      // The first foreground signal must not wait for an idle polling interval.
      if (started === undefined) delay = 0;
      else if (fast && !failures && now >= detailAfter) {
        // Measure from probe start, but always leave a quiet gap after I/O.
        const end = performance.now(), elapsed = end - started;
        const age = detectedAt === null ? 0 : end - detectedAt;
        // Re-arm quickly after a held request. Even a spurious immediate
        // receipt cannot raise the existing per-question probe rate.
        const short = Math.max(70, Math.ceil(160 - elapsed));
        if (probe || (waited && elapsed >= 425 && end < waitUntil)) delay = 25;
        // A newly received question may already be near its deadline. Arm
        // the first wait after one quiet gap, without a second timer or read.
        else if (fresh && end < waitUntil) delay = 70;
        else if (age >= 2000 && age + short <= 4800 && shortIntervals < 18) {
          ++shortIntervals;
          delay = short;
        } else delay = Math.max(100, Math.ceil(450 - elapsed));
      }
      // Even if an earlier watch hits its own timeout, backoff must not
      // postpone this one check. The next tick revalidates the selection.
      if (Number.isFinite(probeAt)) delay = Math.min(delay, Math.max(0, Math.ceil(probeAt - performance.now())));
      followUp = setTimeout(tick, delay);
      followUp.unref?.();
    }
    async function tick() {
      followUp = null;
      const started = performance.now();
      // Timing out a probe must not cancel the user's selected conversation.
      // Switching away, however, aborts either stage of this exact read.
      let attempt = new AbortController();
      const cancel = () => attempt.abort();
      selection.addEventListener('abort', cancel, {once:true});
      const failed = Symbol();
      const read = (start, limit) => boundedManagerRead(attempt, start, limit).catch(() => failed);
      let waited = false, probe = false, fresh = false;
      try {
        if (!current()) return;
        const {view, questionId} = snapshot;
        const latest = view.messages.at(-1)?.id ?? 0;
        const undecided = !stale && !!questionId && !view.ghost && !managerAdvice;
        const awaitReady = undecided && started < waitUntil && Date.now() >= detailAfter;
        const remaining = Math.ceil(probeAt - started);
        let changed = false;
        probe = remaining <= 0;
        if (!probe) {
          const input = {conversation_id:row.id, latest_message_id:latest};
          // A compact reply may already be in transit at the server's probe
          // time. Allow one short delivery margin only for this held read.
          const margin = awaitReady && remaining < 3000 && readGhostWatch.canCompact?.(input,readSignal) ? 60 : 0;
          const status = await read(signal => readGhostWatch(input,signal,awaitReady,undecided,readSignal),
            Math.min(3000,remaining + margin));
          if (!current()) return;
          if (status === failed) {
            if (!attempt.signal.aborted || remaining > 3000) { failures++; return; }
            // End the held watch before starting the ordinary authorized
            // read. A late response cannot race it or revoke this selection.
            attempt = new AbortController();
            probe = true;
          } else {
            requireValid(status?.ok === true && typeof status.changed === 'boolean' && typeof status.ready === 'boolean');
            if (Object.hasOwn(status,'ghost_read')) {
              const detail = status.ghost_read?.result;
              requireValid(awaitReady && !status.changed && status.ready && detail?.ok === true &&
                detail.same_transcript === true && positiveId(detail.viewer_id) === session.actor);
              // The transport bound this compact read to the exact visible
              // transcript. Recheck the question and expiry at presentation.
              const ghost = currentGhost({...detail,messages:view.messages},row.id,questionId);
              if (ghost) {
                if (!current()) return;
                const next = {...view,ghost:{...ghost,sourceIndex:view.questionIndex}};
                snapshot = {...snapshot,view:next};
                probeAt = Infinity;
                failures = 0;
                clearTimeout(expiry);
                scheduleExpiry(next,ticket,session);
                present({...next,live:true});
                return;
              }
            }
            if (Object.hasOwn(status,'decision')) {
              const label = manager3DecisionLabel(status.decision);
              requireValid(undecided && label && !status.changed && !status.ready && !Object.hasOwn(status,'probe_in_ms'));
              managerAdvice = label;
              probeAt = Infinity;
              failures = 0;
              present({...view, managerAdvice, live:true});
              return;
            }
            changed = status.changed;
            waited = awaitReady && status.waited === true && !changed && !status.ready;
            if (waited && !probed && Number.isInteger(status.probe_in_ms)
                && status.probe_in_ms >= 0 && status.probe_in_ms <= 4660) {
              probeAt = Math.min(probeAt, performance.now() + status.probe_in_ms);
            }
            probe = !changed && !status.ready && performance.now() >= probeAt;
            if (!probe && !stale && !changed &&
                (!status.ready || view.ghost?.expiresAt > Date.now() || Date.now() < detailAfter)) {
              failures = 0;
              return;
            }
          }
        }
        probeAt = Infinity;
        if (probe) probed = true;
        if (changed && !stale) {
          stale = true;
          managerAdvice = undefined;
          clearTimeout(expiry);
          const {ghost, ...previous} = view;
          present({...previous, changed:true, live:true});
          if (!current()) return;
        }
        // A new transcript always gets a full, authorized projection. Never
        // apply a compact delta against a different version of the messages.
        const result = await read(signal => readConversation({
          conversation_id:row.id, before_id:0, open_unread:false
        }, signal), 10000);
        if (!current()) return;
        if (result === failed) { failures++; return; }
        requireValid(result?.ok === true && positiveId(result.viewer_id) === session.actor);
        const next = transcript(result, row);
        if (!current()) return;
        // A message can be edited in place. Do not ignore a verified change
        // solely because the latest ID is unchanged.
        const same = questionId === next.questionId && sameTranscript(view,next.view);
        if (changed && same) { failures++; return; }
        const replace = stale || !same;
        if (!replace) next.view.messages = view.messages;
        if (next.questionId !== questionId) {
          probed = false;
          detectedAt = next.questionId ? performance.now() : null;
          const recordedAt = parseMessageTime(next.questionTime);
          waitUntil = waitDeadline(recordedAt === null ? 0 : Date.now() - recordedAt);
          fresh = recordedAt !== null;
          shortIntervals = 0;
          recentUntil = next.questionId ? Date.now() + 15000 : 0;
        }
        snapshot = next;
        readSignal = attempt.signal;
        stale = false;
        clearTimeout(expiry);
        if (next.view.ghost) scheduleExpiry(next.view, ticket, session);
        if (replace || next.view.ghost) {
          managerAdvice = undefined;
          presentConversation({...next.view, live:true}, result);
        }
        // A candidate can be ineligible for this viewer. Throttle only the
        // large reread of the same version, never detection of new messages.
        failures = 0;
        detailAfter = !probe && !replace && !next.view.ghost ? Date.now() + 2500 : 0;
      } catch {
        if (ticket === intent) clear('unavailable');
      } finally {
        selection.removeEventListener('abort', cancel);
        schedule(started, waited, probe, fresh);
      }
    }
    schedule();
  }

  // Older admissions use one bounded series per selection. No list refresh, overlapping reads or
  // subscription. Switching away invalidates even a response already in flight.
  function checkLater(row, ticket, session, initial, recorded, attempt = 0) {
    const {view} = initial;
    if (recorded === null || attempt >= followUpDelays.length || ticket !== intent
        || recorded > Date.now() || Date.now() + followUpDelays[attempt] > recorded + 120000) return;
    followUp = setTimeout(async () => {
      if (ticket !== intent) return;
      followUp = null;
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
        } else if (result.ghost_audit == null) {
          checkLater(row, ticket, session, initial, recorded, attempt + 1);
        }
      } catch {
        if (ticket === intent) clear('unavailable');
      }
    }, followUpDelays[attempt]);
    followUp.unref?.();
  }

  // One independently cancellable side-panel read. It must not reset a selected
  // transcript, interrupt Ghost, or allow a late result to replace a newer list.
  async function refresh(ideas, apply, signal, page = 1, managerId, selectedFeed) {
    if (!supportsIdeas() || !inboxScope || signal?.aborted || typeof apply !== 'function') return false;
    background?.abort();
    const request = background = new AbortController();
    const cancel = () => request.abort();
    function current() {
      if (background !== request || signal?.aborted) return false;
      try {
        // A timeout aborts this request, not the admission. Revalidate it
        // even on that path before keeping any previously visible cards.
        if (matches(inboxScope, scope())) return !request.signal.aborted;
      } catch {
        // A missing session is a revocation, never a transient list failure.
      }
      clear('unavailable');
      return false;
    }
    try {
      signal?.addEventListener('abort', cancel, {once:true});
      if (!current()) return false;
      const read = ideas ? readIdeas : readInbox;
      const feed=feeds && ideas ? selectedFeed??'all' : undefined;
      // Refresh the loaded prefix from this admission. Never append a previously
      // authorized row to a new page or combine two different ranked prefixes.
      const deferralNow = new WeakMap(), combined=[], ids=new Set();
      let view;
      for (let part=feed ? 1 : page;part<=page;++part) {
        const input = listInput('all',ideas,part,feed);
        const result = await boundedManagerRead(request, s => managerId ? readPerspective(managerId,input,s) : read(input,s));
        if (!current()) return false;
        if (result?.ok !== true || result.viewer_id !== inboxScope.actor || result.view_manager_id!==managerId) {
          clear('unavailable');
          return false;
        }
        const rows=pageRows(result,ideas,managerId,deferralNow,feed);
        const next={state:ideas ? 'ideas' : 'inbox',rows,hasMore:result.has_more===true,deferralNow};
        if (ideas) projectPagination(next,result,part,feed);
        if (view) {
          const prior=view.pagination, currentPage=next.pagination;
          requireValid(currentPage.page===part && currentPage.previousRevision &&
            currentPage.previousRevision===prior.revision && currentPage.deferred===prior.deferred &&
            feedKeys.every(k=>prior.feeds[k]===currentPage.feeds[k]));
        }
        for (const row of rows) {
          requireValid(!ids.has(row.id));
          ids.add(row.id);
          combined.push(row);
        }
        view=next;
        if (!feed || part===view.pagination.pages) break;
      }
      view.rows=Object.freeze(combined);
      if (!current() || apply(view) === false || !current()) return false;
      admitRows(view.rows,managerId);
      return true;
    } catch {
      // Transport failures and invalid projections cannot replace the last
      // admitted page. HTTP denials revoke via the session owner.
      current();
      return false;
    } finally {
      signal?.removeEventListener('abort', cancel);
      if (background === request) background = null;
    }
  }

  // Only for a previously admitted Ideas list returning from the background.
  // Retry once, before projection, never after a denial or a malformed reply.
  async function resumeList(input,session,ticket,permit) {
    let status;
    try {
      return await boundedManagerRead(controller,signal=>readIdeas(input,signal,value=>{status=value}));
    } catch (error) {
      if (ticket!==intent) throw error;
      const deadline=!status && controller.signal.aborted;
      if ((!deadline && status!=='temporary') || !matches(scope(),session) || !permit(true)) throw error;
    }
    controller=new AbortController();
    const {signal}=controller;
    await new Promise(resolve=>{
      const timer=setTimeout(done,1500);
      function done() {
        clearTimeout(timer);
        signal.removeEventListener('abort',done);
        resolve();
      }
      signal.addEventListener('abort',done,{once:true});
    });
    requireValid(ticket===intent && matches(scope(),session) && permit(false));
    return boundedManagerRead(controller,s=>readIdeas(input,s));
  }

  async function load(isInbox, input, returningFrom, ideas = false, page = 1, resume, selectedFeed) {
    const feed=feeds && ideas ? selectedFeed??'all' : undefined;
    if (feed) page=1;
    const ticket = ++intent;
    // The open chat may have left the top 100. Its exact row can still be
    // rechecked or returned from, never reused to switch back after leaving.
    // The loading panel can also go Back. Its row grants no transcript access.
    const selected = opened ?? (isInbox ? opening : null);
    resetSelection();
    try {
      const session = scope();
      if (isInbox) {
        requireValid(queues.includes(input));
        // Reuse only the visible side panel from this exact admission.
        // Withdraw all row capabilities even on return, before starting I/O.
        if (returningFrom) requireValid(matches(inboxScope, session) &&
          (listed.has(returningFrom) || returningFrom === selected));
        inboxScope = null;
        listed = new WeakSet();
        previousPage = null;
      } else {
        requireValid(matches(inboxScope, session) && (listed.has(input) || (selected && input === selected)));
        opening = input;
      }
      // Revoke the previous transcript before awaiting any I/O, including A → B → A.
      present({state: isInbox ? 'loading-inbox' : 'loading-conversation'}, returningFrom);
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session));
      controller = new AbortController();
      const read = ideas ? readIdeas : readInbox;
      const result = resume ? await resumeList(listInput(input,true,page,feed),session,ticket,resume) : isInbox
        ? await boundedManagerRead(controller, signal => read(listInput(input,ideas,page,feed), signal))
        : await readDetail(input);
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session) && result?.ok === true && (!resume || resume(false)));
      requireValid(positiveId(result.viewer_id) === session.actor && !Object.hasOwn(result,'view_manager_id'));
      const initial = isInbox ? null : transcript(result, input);
      const view = isInbox ? {state: 'inbox', rows: inbox(result, ideas, feed), hasMore: result.has_more === true} : initial.view;
      if (ideas) {
        view.ideas = true;
        projectPagination(view,result,page,feed);
      }
      if (ticket !== intent) return false;
      requireValid(matches(scope(), session));
      if (isInbox) {
        admitRows(view.rows);
        inboxScope = session;
      } else {
        opening = null;
        opened = input;
        if (view.ghost) scheduleExpiry(view, ticket, session);
        if (typeof readGhostWatch === 'function') watchConversation(input, ticket, session, initial);
        else if (!view.ghost && result.ghost_audit == null) {
          // Only schedule against an unambiguous UTC timestamp from the first read.
          checkLater(input, ticket, session, initial, parseMessageTime(initial.questionTime));
        }
      }
      if (isInbox) present(view, returningFrom);
      else presentConversation(view, result);
      return true;
    } catch {
      // Late failures must not revoke the newly opened conversation or account.
      if (ticket === intent) clear('unavailable');
      return false;
    }
  }
  const reader = {
    list: (queue, returningFrom, ideas = false, page = 1, feed) => load(true, queue, returningFrom,
      queue === 'all' && ideas === true && supportsIdeas(), page,undefined,feed),
    open: row => load(false, row),
    // Never hand the id to a second application. Local media belongs to the
    // exact selected row and admission, even across a login by the same actor.
    isCurrent(row) {
      if (!opened || row !== opened) return false;
      try {
        if (matches(inboxScope, scope())) return true;
      } catch {
        // Fail closed if local admission cannot be observed.
      }
      clear('unavailable');
      return false;
    },
    clear: () => clear()
  };
  // Keep the original enumerable reader interface for older hosts.
  return Object.freeze(Object.defineProperties(reader, {
    supportsIdeas:{value:supportsIdeas},
    resumeIdeas:{value:permit=>supportsIdeas() && typeof permit==='function' && permit(false) &&
      load(true,'all',undefined,true,1,permit)},
    // Close only the transcript. The side panel is already admitted and may
    // have changed while the chat was open. Never restore an old list or row.
    leaveChat:{value:row=>{
      if (!supportsIdeas() || !row || row!==(opened ?? opening)) return false;
      try {
        requireValid(matches(inboxScope,scope()));
        ++intent;
        resetSelection();
        return true;
      } catch {
        clear('unavailable');
        return false;
      }
    }},
    refreshIdeas:{value:(apply, signal, page, feed) => refresh(true, apply, signal, page, undefined, feed)},
    refreshPerspective:{value:(id, apply, signal, page, feed) => !opened && !opening &&
      Number.isSafeInteger(id) && id>0 && typeof readPerspective==='function' && refresh(true,apply,signal,page,id,feed)},
    refreshInbox:{value:(apply, signal) => refresh(false, apply, signal)}
  }));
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
