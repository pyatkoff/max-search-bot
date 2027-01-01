import test from 'node:test';
import {createManager3Transport} from '../manager3/manager3-transport.mjs';
import assert from 'node:assert/strict';
import {createManager3Reader, bindManager3Lifetime} from '../manager3/manager3-reader.mjs';

function freeze(value) {
  if (value && typeof value === 'object') {
    Object.values(value).forEach(freeze);
    Object.freeze(value);
  }
  return value;
}
const row = id => ({
  id: String(id), project_key: 'anytour', channel: 'telegram', display_name: 'Демо '+id,
  last_preview_text: 'Текст '+id, last_text: 'RAW', contact_phone: 'PRIVATE', manager_id: 9
});
const list = (...ids) => freeze({ok: true, viewer_id:7, conversations: ids.map(row), csrf: 'PRIVATE'});
const detail = id => ({
  ok: true, viewer_id:7, conversation: row(id), history: {mode:'latest', has_more:true},
  messages: [
    {id:'44', conversation_id:id, sender_type:'customer', text:'<b>Тест '+id+'</b>', created_at:'2026-12-12 12:00:00'},
    {id:45, conversation_id:id, sender_type:'manager', text:null, attachments:[{url:'PRIVATE'}], created_at:'2026-12-12T10:00:00Z'},
    {id:46, conversation_id:id, sender_type:'customer', text:'RAW', service_action:{type:'callback', label:'Выбрана дата', raw_payload:'PRIVATE'}}
  ],
  draft_suggestion:{draft:'PRIVATE'}, read_state:{acknowledge:true, context:'PRIVATE'}, reply_queue:{context:'PRIVATE'}
});
function delayed() {
  let resolve, reject;
  const promise = new Promise((yes, no) => {resolve = yes; reject = no;});
  return {promise, resolve, reject};
}
function fixture(options = {}) {
  const session = {actorId:7, generation:1, admitted:true};
  const calls = [], views = [];
  let rows = [], messages = [];
  const reader = createManager3Reader({
    currentSession: () => ({...session}),
    readIdeas: options.ideas,
    feeds: options.feeds,
    readPerspective: options.perspective,
    readGhostWatch: options.watch,
    canWatch: options.canWatch,
    readInbox(input) {
      calls.push(['list', input]);
      return options.inbox ? options.inbox(input) : list(11, 12);
    },
    readConversation(input, signal) {
      calls.push(['detail', input]);
      return options.conversation ? options.conversation(input, signal) : freeze(detail(input.conversation_id));
    },
    present(view) {
      views.push(view);
      if (!['loading-conversation','conversation'].includes(view.state)) rows = view.rows || [];
      messages = view.messages || [];
    }
  });
  return {reader, session, calls, views, get rows(){return rows;}, get messages(){return messages;}};
}

test('only a current, bounded personal deferral on an eligible turn can hide an idea',async()=>{
  const valid={next_action:'reply',priority_reason:'recent',latest_message_id:21,
    defer_version:'a'.repeat(64),defer_now:1000,defer_until:1900};
  const variants=[{}, {defer_until:0},{defer_until:1901},{defer_until:1000},{defer_until:-1},
    {defer_now:'1000'},{defer_until:1000.5},{defer_version:'no'},{defer_version:undefined},
    {priority_reason:'unassigned'},{next_action:'task'},{latest_message_id:undefined}];
  const data={ok:true,viewer_id:7,conversations:variants.map((item,i)=>({...row(i+1),...valid,...item}))};
  const f=fixture({inbox:()=>data});
  assert.equal(await f.reader.list('all'),true);
  assert.equal(f.rows.length,variants.length);
  assert.deepEqual(f.rows[0].deferral,{version:valid.defer_version,now:1000,until:1900});
  assert.ok(Object.isFrozen(f.rows[0].deferral));
  assert.equal(f.rows[1].deferral.until,0);
  assert.ok(f.rows.slice(2).every(r=>!r.deferral));
});

test('inert until requested, fixed AnyTour reads only, no acknowledgement, joins or credentials', async () => {
  const f = fixture();
  assert.deepEqual(f.calls, []);
  assert.deepEqual(f.views, []);
  assert.deepEqual(Object.keys(f.reader), ['list','open','isCurrent','clear']);
  assert.equal(await f.reader.list('all'), true);
  assert.deepEqual(f.rows[0], {id:11, name:'Демо 11', channel:'telegram', preview:'Текст 11'});
  assert.equal(await f.reader.open(f.rows[0]), true);
  assert.deepEqual(f.calls, [
    ['list', {queue:'all',project_key:'anytour'}],
    ['detail', {conversation_id:11,before_id:0,open_unread:false}]
  ]);
  assert.deepEqual(f.views.at(-1), {
    state:'conversation',header:{id:11, channel:'telegram', name:'Демо 11'},hasEarlier:true,
    messages:[
      {id:44,author:'customer',callback:false,text:'<b>Тест 11</b>',attachment:false,createdAt:'2026-12-12 12:00:00'},
      {id:45,author:'manager',callback:false,text:'',attachment:true,createdAt:'2026-12-12T10:00:00Z'},
      {id:46,author:'customer',callback:true,text:'Выбрана дата',attachment:false,createdAt:''}
    ]
  });
  assert.doesNotMatch(JSON.stringify(f.views), /RAW|PRIVATE/);
});

test('only rows from the latest inbox are accepted, even when an ID repeats', async () => {
  for (const kind of ['id','copy','old','other actor','new generation']) {
    const f = fixture();
    await f.reader.list('mine');
    const selected = f.rows[0];
    if (kind === 'old') await f.reader.list('waiting');
    if (kind === 'other actor') f.session.actorId++;
    if (kind === 'new generation') f.session.generation++;
    const input = kind === 'copy' ? {...selected} : kind === 'id' ? 11 : selected;
    assert.equal(await f.reader.open(input), false, kind);
    assert.equal(f.calls.some(([action]) => action === 'detail'), false);
    assert.deepEqual([f.rows,f.messages],[[],[]]);
  }
});

test('A → B → A clears synchronously and ignores both a late failure and a late success', async () => {
  const first = delayed(), second = delayed();
  const pending = [first.promise, second.promise, detail(11)];
  const f = fixture({conversation:() => pending.shift()});
  await f.reader.list('mine');
  const [a,b] = f.rows;
  const one = f.reader.open(a);
  const two = f.reader.open(b);
  await f.reader.open(a);
  const latest = f.views.at(-1);
  assert.equal(latest.header.id, 11);
  first.resolve({...detail(11), messages:[]});
  second.reject(new Error('PRIVATE'));
  assert.deepEqual(await Promise.all([one,two]), [false,false]);
  assert.equal(f.views.at(-1), latest);
  assert.equal(f.messages.length, 3);
});

test('discard the existing text immediately on switching conversations or losing access', async () => {
  const next = delayed();
  const f = fixture({conversation:({conversation_id:id}) => id === 11 ? detail(11) : next.promise});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  assert.equal(f.messages.length, 3);
  const opening = f.reader.open(f.rows[1]);
  assert.deepEqual(f.messages, []);
  next.resolve({ok:false,error:'not_found',messages:detail(12).messages});
  assert.equal(await opening, false);
  assert.deepEqual([f.rows,f.messages],[[],[]]);
  assert.deepEqual(f.views.at(-1), {state:'unavailable'});
});

test('late old queue must not replace the newer list or an open dialogue', async () => {
  const old = delayed();
  const f = fixture({inbox:({queue}) => queue === 'waiting' ? old.promise : list(12)});
  const waiting = f.reader.list('waiting');
  await f.reader.list('mine');
  await f.reader.open(f.rows[0]);
  old.resolve(list(11));
  assert.equal(await waiting, false);
  assert.equal(f.views.at(-1).header.id, 12);
});

for (const type of ['inbox','conversation']) {
  test('invalidate pending '+type+' on logout, revocation, actor switch and same-account login', async () => {
    for (const change of ['logout','revocation','actor','generation']) {
      const deferred = delayed();
      const f = fixture({[type]:() => deferred.promise});
      if (type === 'conversation') await f.reader.list('all');
      const reading = type === 'inbox' ? f.reader.list('mine') : f.reader.open(f.rows[0]);
      if (change === 'logout') f.reader.clear();
      if (change === 'revocation') f.session.admitted = false;
      if (change === 'actor') f.session.actorId++;
      if (change === 'generation') f.session.generation++;
      deferred.resolve(type === 'inbox' ? list(11) : detail(11));
      assert.equal(await reading, false);
      assert.deepEqual([f.rows,f.messages],[[],[]]);
      assert.equal(f.views.some(v => v.state === type), false);
    }
  });
}

test('no implicit retries or fallbacks on unsupported queues or absent admission', async () => {
  const f = fixture();
  for (const input of [undefined, '*', 'ack_read', {queue:'mine',project_key:'other'}]) {
    assert.equal(await f.reader.list(input), false);
  }
  f.session.admitted = false;
  assert.equal(await f.reader.list('all'), false);
  assert.deepEqual(f.calls, []);
});

test('reject foreign, duplicate, oversized and malformed rows without publishing partial data', async () => {
  for (const data of [
    list(11,11), list(...Array.from({length:101},(_,n) => n+1)),
    {ok:true,viewer_id:7,conversations:[row(11),{...row(12),project_key:'other'}]},
    {...list(11),viewer_id:8},list('01'),list('9007199254740993'),list('1e2'),list(-1)
  ]) {
    const f = fixture({inbox:() => data});
    assert.equal(await f.reader.list('mine'), false);
    assert.deepEqual(f.rows, []);
  }
});

test('reject other chats, malformed history, stale access and mismatched messages', async () => {
  for (const changes of [
    {conversation:row(12)}, {conversation:{...row(11),project_key:'other'}},
    {conversation:{...row(11),channel:'max'}}, {viewer_id:8},
    {messages:[{id:1,conversation_id:12}]}, {messages:[{id:1,conversation_id:11},{id:1,conversation_id:11}]},
    {messages:[{id:2,conversation_id:11},{id:1,conversation_id:11}]}, {messages:[{id:1,conversation_id:11,service_action:{raw_payload:'PRIVATE'}}]},
    {messages:Array.from({length:201},(_,n) => ({id:n+1,conversation_id:11}))}, {history:{mode:'older',has_more:true}},
    {ok:false,error:'forbidden'}, {ok:false,error:'context_stale'}
  ]) {
    const f = fixture({conversation:() => ({...detail(11), ...changes})});
    await f.reader.list('all');
    assert.equal(await f.reader.open(f.rows[0]), false);
    assert.deepEqual([f.rows,f.messages],[[],[]]);
    assert.deepEqual(f.views.at(-1), {state:'unavailable'});
  }
});

test('clear is immediate even with no outstanding reads, and requires a new inbox', async () => {
  const f = fixture();
  await f.reader.list('mine');
  const selected = f.rows[0];
  await f.reader.open(selected);
  f.reader.clear();
  assert.deepEqual([f.rows,f.messages],[[],[]]);
  assert.equal(await f.reader.open(selected), false);
  assert.equal(f.calls.length, 2);
});

test('reject missing viewer and conversation bindings, even for otherwise valid results', async () => {
  for (const field of ['inbox', 'conversation', 'message']) {
    const data = field === 'inbox' ? {...list(11)} : detail(11);
    if (field === 'message') delete data.messages[1].conversation_id;
    else delete data.viewer_id;
    const f = fixture({[field === 'inbox' ? 'inbox' : 'conversation']:() => data});
    if (await f.reader.list('mine')) await f.reader.open(f.rows[0]);
    assert.deepEqual(f.views.at(-1), {state:'unavailable'});
  }
});

test('local selection matches only the exact visible row and exposes no id', async () => {
  const next = delayed();
  const f = fixture({conversation:({conversation_id:id}) => id === 11 ? detail(id) : next.promise});
  await f.reader.list('all');
  const [a,b] = f.rows;
  const isCurrent = f.reader.isCurrent;
  assert.equal(isCurrent(a), false);
  await f.reader.open(a);
  assert.equal(isCurrent(a), true);
  assert.equal(isCurrent({...a}), false);
  assert.equal(isCurrent(b), false);
  const opening = f.reader.open(b);
  assert.equal(isCurrent(a), false);
  assert.equal(isCurrent(b), false);
  next.resolve(detail(12));
  await opening;
  assert.equal(isCurrent(b), true);
  assert.equal(f.calls.length, 3);
  f.session.generation++;
  assert.equal(isCurrent(b), false);
  assert.deepEqual([f.rows,f.messages], [[],[]]);
});

for (const type of ['inbox','conversation']) {
  test('late '+type+' from a previous viewer cannot replace or revoke the new viewer of the same chat', async () => {
    for (const failure of [true,false]) {
      const late = delayed();
      const f = fixture({
        inbox:() => f.session.actorId === 7 && type === 'inbox' ? late.promise : {...list(11),viewer_id:f.session.actorId},
        conversation:() => f.session.actorId === 7 ? late.promise : {...detail(11),viewer_id:8}
      });
      if (type === 'conversation') await f.reader.list('mine');
      const previous = f.rows[0];
      const reading = type === 'inbox' ? f.reader.list('mine') : f.reader.open(previous);
      f.reader.clear();
      f.session.actorId++;
      f.session.generation++;
      await f.reader.list('all');
      const selected = f.rows[0];
      assert.equal(await f.reader.open(selected), true);
      const current = f.views.at(-1);
      if (failure) late.reject(new Error('PRIVATE'));
      else late.resolve(type === 'inbox' ? list(11) : detail(11));
      assert.equal(await reading, false);
      assert.equal(f.views.at(-1), current);
      assert.equal(f.reader.isCurrent(previous), false);
      assert.equal(f.reader.isCurrent(selected), true);
    }
  });
}

test('show only an already prepared reply for this viewer, chat and latest incoming message', async () => {
  const response = () => {
    const data = detail(11);
    data.messages.pop();
    data.messages.pop();
    data.current_source_id = 44;
    data.ghost_audit = {
      viewer_id:7, conversation_id:11, latest_message_id:44, last_tourist_message_id:44,
      state:'ready', draft:'Проверить даты?', expires_at:'2099-12-12 12:30:00', job_id:'PRIVATE'
    };
    return data;
  };
  for (const [patch, valid] of [
    [{},true],[{state:'pending'}],[{conversation_id:12}],[{viewer_id:8}],
    [{latest_message_id:45}],[{last_tourist_message_id:43}],[{draft:'   '}],
    [{expires_at:'2020-12-12 12:30:00'}],[{expires_at:'2099-02-31 12:30:00'}],
    [{expires_at:'2099-12-12T12:30:00+03:00'}],[{expires_at:null}]
  ]) {
    const data = response();
    Object.assign(data.ghost_audit,patch);
    const f = fixture({conversation:() => freeze(data)});
    await f.reader.list('all');
    assert.equal(await f.reader.open(f.rows[0]), true);
    assert.deepEqual(f.views.at(-1).ghost, valid ? {
      text:'Проверить даты?', expiresAt:Date.UTC(2099,11,12,12,30), sourceIndex:0
    } : undefined);
    assert.doesNotMatch(JSON.stringify(f.views), /PRIVATE/);
    assert.equal(f.calls.length, 2);
  }
  for (const message of [
    {sender_type:'manager'}, {sender_type:'customer',service_action:{type:'callback',label:'Даты'}},
    {sender_type:'customer',event_type:'start'}
  ]) {
    const data = response();
    Object.assign(data.messages[0],message);
    const f = fixture({conversation:() => freeze(data)});
    await f.reader.list('all');
    assert.equal(await f.reader.open(f.rows[0]), true);
    assert.equal(f.views.at(-1).ghost, undefined);
  }
});

test('only a canonical owner Ghost ID survives full and conditional projections, with the same question',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const valid='9a'.repeat(32);
  for(const ghost_id of [valid,null,'',123,[valid],valid+'0',valid.slice(1),valid.toUpperCase(),valid+'\n']) {
    for(const conditional of [false,true]) {
      const data=recent(11,true);
      data.ghost_audit.ghost_id=ghost_id;
      let reads=0;
      const f=fixture({conversation:()=>{
        if(!conditional)return data;
        if(!reads++)return recent();
        return {ok:true,viewer_id:7,same_transcript:true,current_source_id:44,ghost_audit:data.ghost_audit};
      }});
      await f.reader.list('all');
      await f.reader.open(f.rows[0]);
      if(conditional)await advance(t,1500);
      const view=f.views.at(-1);
      assert.equal(view.ghost.text,'Даты?');
      assert.equal(view.messages[view.ghost.sourceIndex].id,44);
      assert.equal(view.ghost.ghostId,ghost_id===valid?valid:undefined);
      f.reader.clear();
    }
  }
});

test('audit distinguishes the triggering customer input from the latest transcript event', async () => {
  for (const [tail, source, valid] of [
    [{sender_type:'system'},44,true],
    [{sender_type:'customer',service_action:{type:'callback',label:'Даты'}},44,true],
    [{sender_type:'customer'},45,false],
    [{sender_type:'manager'},44,false],
    [{sender_type:'system'},undefined,false]
  ]) {
    const data = detail(11);
    data.current_source_id = source;
    data.messages.splice(1,2,{id:45, conversation_id:11, ...tail});
    data.ghost_audit = {viewer_id:7,conversation_id:11,latest_message_id:45,
      state:'ready',draft:'Даты?',last_tourist_message_id:44,expires_at:'2099-12-12 12:30:00'};
    const f = fixture({conversation:() => freeze(data)});
    await f.reader.list('all');
    assert.equal(await f.reader.open(f.rows[0]), true);
    assert.equal(f.views.at(-1).ghost?.text, valid ? 'Даты?' : undefined);
    assert.equal(f.views.at(-1).ghost?.sourceIndex, valid ? 0 : undefined);
  }
});

test('a Ghost bound to the current input survives the browser timer ceiling', async t => {
  t.mock.timers.enable({apis:['Date','setTimeout'], now:Date.UTC(2026,11,12,12)});
  const data = detail(11);
  data.messages.length = 1;
  data.current_source_id = 44;
  data.ghost_audit = {viewer_id:7,conversation_id:11,latest_message_id:44,
    state:'ready',draft:'Даты?',last_tourist_message_id:44,expires_at:'9999-12-31 23:59:59'};
  const f = fixture({conversation:() => data});
  await f.reader.list('all');
  assert.equal(await f.reader.open(f.rows[0]), true);
  assert.equal(f.views.at(-1).ghost?.text, 'Даты?');
  t.mock.timers.tick(2147483647);
  assert.equal(f.views.at(-1).ghost?.text, 'Даты?');
  assert.equal(f.calls.length, 2);
  data.messages.push({id:45,conversation_id:11,sender_type:'customer',text:'15 января'});
  data.current_source_id = 45;
  assert.equal(await f.reader.open(f.rows[0]), true);
  assert.equal(f.views.at(-1).ghost, undefined);
});

test('an already visible suggestion expires without hiding history or replacing a newer screen', async t => {
  t.mock.timers.enable({apis:['Date','setTimeout'], now: Date.UTC(2026,11,12,12,0,0)});
  const data = detail(11);
  data.messages.length = 1;
  data.current_source_id = 44;
  data.ghost_audit = {viewer_id:7,conversation_id:11,latest_message_id:44,
    state:'ready',draft:'Даты?',last_tourist_message_id:44,expires_at:'2026-12-12 12:00:01'};
  const f = fixture({conversation:({conversation_id:id}) => id === 11 ? data : detail(id)});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  assert.equal(f.views.at(-1).ghost.text, 'Даты?');
  t.mock.timers.tick(1000);
  assert.equal(f.views.at(-1).ghost, undefined);
  assert.equal(f.messages.length, 1);
  data.ghost_audit.expires_at = '2026-12-12 12:00:02';
  await f.reader.open(f.rows[0]);
  await f.reader.open(f.rows[1]);
  const active = f.views.at(-1);
  t.mock.timers.tick(1000);
  assert.equal(f.views.at(-1), active);
  assert.equal(active.header.id, 12);
});

test('session change, hiding and page exit revoke the visible transcript without a click', async () => {
  const f = fixture();
  const page = Object.assign(new EventTarget(), {document:new EventTarget()});
  const sessionEvents = new EventTarget();
  const unbind = bindManager3Lifetime(f.reader, sessionEvents, page);
  for (const [source, name] of [[sessionEvents,'change'],[page.document,'visibilitychange'],[page,'pagehide']]) {
    page.document.hidden = false;
    await f.reader.list('mine');
    await f.reader.open(f.rows[0]);
    assert.equal(f.messages.length, 3);
    page.document.hidden = true;
    source.dispatchEvent(new Event(name));
    assert.deepEqual([f.messages, f.rows], [[],[]]);
  }
  unbind();
  const count = f.views.length;
  sessionEvents.dispatchEvent(new Event('change'));
  assert.equal(f.views.length, count);
});

test('unified list preserves server rank, explains priority and signals truncation', async () => {
  const reasons = ['task_due','unassigned','recent'];
  const f = fixture({inbox: () => freeze({...list(), has_more:true, conversations:
    reasons.map((reason,i) => ({...row(30-i), priority_reason:reason, task_title:'PRIVATE'}))})});
  assert.equal(await f.reader.list('all'), true);
  assert.deepEqual(f.calls, [['list',{queue:'all',project_key:'anytour'}]]);
  assert.equal(f.views.at(-1).hasMore,true);
  assert.deepEqual(f.rows.map(r=>[r.id,r.reason]), [
    [30,'Наступил срок задачи'], [29,'Нет ответственного'], [28,'Последняя активность']
  ]);
  assert.doesNotMatch(JSON.stringify(f.views), /PRIVATE/);
});

test('ranked inbox keeps confirmed wait and deadline together, never guesses an offset',async()=>{
  const waiting_since='2026-12-24T21:15:00Z',task_due_at='2026-12-24T22:10:00Z';
  const conversations=[
    {...row(9),next_action:'reply',queue_reason:'booking',priority_reason:'task_due',
      task_due_at,waiting_since,latest_message_id:15,task_title:'PRIVATE'},
    {...row(7),next_action:'task',queue_reason:'promise',task_due_at,waiting_since:'2026-02-29T11:00:00Z'},
    {...row(8),next_action:'reply',queue_reason:'waiting',waiting_since:'2026-12-24 21:15:00',task_due_at:'PRIVATE'},
    {...row(6),next_action:'reply',waiting_since,task_due_at}
  ];
  const f=fixture({inbox:()=>freeze({...list(),conversations})});
  assert.equal(await f.reader.list('all'),true);
  assert.deepEqual(f.rows.map(r=>[r.id,r.queueReason,r.waitingSince,r.due]),[
    [9,'booking',waiting_since,task_due_at],[7,'promise',undefined,task_due_at],
    [8,'waiting',undefined,undefined],[6,undefined,undefined,undefined]
  ]);
  assert.equal(f.rows[0].latest,15);
  assert.doesNotMatch(JSON.stringify(f.views),/PRIVATE/);
});

test('untrusted priority text or malformed overflow cannot become a recommendation', async () => {
  for (const bad of [{has_more:'false'}, {conversations:[{...row(7), priority_reason:'PRIVATE'}]},
    {conversations:[{...row(7),next_action:'reply',queue_reason:'PRIVATE'}]}]) {
    const f=fixture({inbox:()=>({...list(7),...bad})});
    assert.equal(await f.reader.list('all'), false);
    assert.deepEqual(f.views.at(-1), {state:'unavailable'});
  }
});

test('same actor and generation cannot reuse a row after the login binding changes', async () => {
  const f = fixture();
  f.session.binding = 'a'.repeat(64);
  await f.reader.list('all');
  f.session.binding = 'b'.repeat(64);
  assert.equal(await f.reader.open(f.rows[0]), false);
  assert.deepEqual(f.views.at(-1), {state:'unavailable'});
  assert.equal(f.calls.length, 1);
});

const idea = {action:'promise',reason:'soon',ghost:true,at:'2026-12-21T17:30:00Z',since:'2026-12-21T16:25:00Z'};
function ideasPage(...ids) {
  return freeze({...list(),has_more:true,conversations:ids.map(id=>({...row(id),next_action:'reply',
    priority_reason:'recent',idea:{...idea,raw_score:99,draft:'PRIVATE'}}))});
}

test('Ideas lanes keep one row per dialogue, no score and no inherited urgency on refresh',async()=>{
  const lanes=['sale','both','service','urgent'];
  const data=ideasPage(11,12,13,14);
  const page={...data,conversations:data.conversations.map((row,i)=>({...row,idea_lane:lanes[i],value_rub:1234}))};
  const f=fixture({ideas:()=>page});
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.deepEqual(f.rows.map(row=>row.ideaLane),lanes);
  assert.ok(f.rows.every(row=>!Object.hasOwn(row,'value_rub')));
  const old=f.rows;
  page.conversations[1].idea_lane='sale';
  delete page.conversations[3].idea_lane;
  assert.equal(await f.reader.refreshIdeas(view=>{
    assert.equal(view.rows[0],old[0]);
    assert.notEqual(view.rows[1],old[1]);
    assert.equal(view.rows[1].ideaLane,'sale');
    assert.equal(view.rows[3].ideaLane,undefined);
  }),true);
  for (const patch of [{idea_lane:'other'},{idea_lane:['both']},{idea_lane:null},
    {next_action:'review',idea:{action:'review',reason:'review',ghost:false,backlog:true}}]) {
    page.conversations=[{...data.conversations[0],idea_lane:'sale',...patch}];
    assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  }
});

test('private offer review reasons stay bound to the check and its lanes',async()=>{
  const idea={action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-25T10:00:00Z'};
  const offer={...row(5),priority_reason:'recent',next_action:'review',idea_lane:'both',idea,offer_review_reason:'quoted'};
  const page={...list(),conversations:[offer]};
  const f=fixture({ideas:()=>page});
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.equal(f.rows[0].offerReviewReason,'quoted');
  const date={action:'check_offer',reason:'review',ghost:false,date_conflict:true};
  for (const patch of [{offer_review_reason:'mismatch',idea_lane:'sale'},{offer_review_reason:'requested'},
    {offer_review_reason:'mismatch_soon',idea:date}]) {
    page.conversations=[{...offer,...patch}];
    assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].offerReviewReason,patch.offer_review_reason)),true);
  }
  for (const patch of [{idea_lane:'sale'},{offer_review_reason:'mismatch'},{offer_review_reason:['quoted']},
    {offer_review_reason:null},{offer_review_reason:'deadline'},{next_action:'assign'},{priority_reason:'unassigned'},{idea:date},
    {idea:{action:'check_offer',reason:'review',ghost:false,sales_check:'first_check'}}]) {
    page.conversations=[{...offer,...patch}];
    assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  }
});

test('personal offer checks survive a poll, then yield to the next version and to urgent work',async()=>{
  const review={version:'a'.repeat(64),now:1000,deadline:28800,until:0};
  const offer={...row(3),priority_reason:'recent',next_action:'review',idea_lane:'sale',
    idea:{action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-25T10:00:00Z'},review};
  const page={...list(),conversations:[offer]};
  const f=fixture({ideas:()=>page});
  assert.equal(await f.reader.list('all',undefined,true),true);
  const saved=f.rows[0];
  assert.deepEqual(saved.review,review);
  assert.ok(Object.isFrozen(saved.review));
  page.conversations[0]={...offer,review:{...review,now:1007}};
  assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0],saved)),true);
  const checked={...offer,review:{...review,until:28800,version:'b'.repeat(64)},
    idea:{action:'review',reason:'review',ghost:false,backlog:true}};
  delete checked.idea_lane;
  page.conversations[0]=checked;
  assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].review.until,28800)),true);
  for (const invalid of [{...offer,idea_lane:'both'},{...offer,review:{...review,until:28800}},
    {...offer,review:{...review,deadline:999999}}, {...checked,review}]) {
    page.conversations[0]=invalid;
    assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].review,undefined)),true);
  }
});

test('only held reviews can carry a private result for one of seven Moscow openings',async()=>{
  const review={version:'b'.repeat(64),now:1000,deadline:28800,until:28800+6*86400,outcome:'revisit'};
  const held={...row(3),priority_reason:'recent',next_action:'review',review,
    idea:{action:'review',reason:'review',ghost:false,backlog:true}};
  const page={...list(),conversations:[held]}, f=fixture({ideas:()=>page});
  assert.equal(await f.reader.list('all',undefined,true),true);
  const saved=f.rows[0];
  assert.deepEqual(saved.review,review);
  assert.ok(Object.isFrozen(saved.review));
  page.conversations=[{...held,review:{...review,now:2000}}];
  assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0],saved)),true);
  for (const outcome of ['sent','waiting','booking','irrelevant','revisit']) {
    page.conversations=[{...held,review:{...review,outcome,until:28800}}];
    assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].review.outcome,outcome)),true);
  }
  for (const patch of [{outcome:'closed'},{outcome:['sent']},{outcome:null},{until:0},{until:'28800'},{until:28801},
    {until:28800+7*86400},{deadline:28801,until:28801},{deadline:28800+86400},{now:28800},{private:true}]) {
    page.conversations=[{...held,review:{...review,...patch}}];
    assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].review,undefined)),true);
  }
  page.conversations=[{...held,idea_lane:'sale',
    idea:{action:'check_offer',reason:'review',ghost:false,offer_at:'2026-12-25T10:00:00Z'}}];
  assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].review,undefined)),true);
});

test('only active sales expose complete display bands and stable, bounded follow-up plans',async()=>{
  const plan={reason:'near',next_at:28800,fit:'match',commission:'3000-4999',chance:'10-19'};
  const active={...row(1),next_action:'reply',priority_reason:'recent',idea_lane:'both',latest_message_id:1,
    idea:{action:'reply',reason:'waiting',ghost:false},sales_plan:plan,
    defer_version:'b'.repeat(64),defer_now:1000,defer_until:0};
  const page={...list(),conversations:[active,{...active,id:2,idea_lane:'sale'},{...active,id:3,idea_lane:'urgent'},
    {...active,id:4,idea_lane:'service'},{...active,id:5,defer_until:1900}]};
  const f=fixture({ideas:()=>page});
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.deepEqual(f.rows.map(r=>r.salesPlan),[plan,plan,undefined,undefined,undefined]);
  const saved=f.rows[0];
  assert.ok(Object.isFrozen(saved.salesPlan));
  page.conversations=[{...active,sales_plan:{chance:plan.chance,...plan},defer_now:1010}];
  assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0],saved)),true);
  const unknown={commission:'unknown',chance:'unknown'};
  for (const patch of [{next_at:32400},{commission:'under500'},{commission:'10000+'},{chance:'40+'},
    unknown,{...unknown,fit:'partial',reason:'confirm'},{...unknown,fit:'mismatch',reason:'correct'},
    {...unknown,fit:'unknown',reason:'first'}]) {
    page.conversations=[{...active,sales_plan:{...plan,...patch}}];
    assert.equal(await f.reader.refreshIdeas(v=>assert.deepEqual(v.rows[0].salesPlan,{...plan,...patch})),true);
  }
  for (const patch of [{next_at:0},{next_at:28801},{next_at:'28800'},{next_at:253402300800},{fit:'partial'},
    {fit:'unknown'},{fit:'mismatch'},{chance:'unknown'},{commission:'unknown'},{chance:10},{commission:'3000'},
    {reason:'raw'},{reason:['booking']},{fit:'other',...unknown},{private:'PRIVATE'}]) {
    page.conversations=[{...active,sales_plan:{...plan,...patch}}];
    assert.equal(await f.reader.refreshIdeas(v=>assert.equal(v.rows[0].salesPlan,undefined)),true);
  }
});

test('active and deferred ideas have independent caps and a refresh keeps the absolute deadline',async()=>{
  const entry=(id,held)=>({...row(id),priority_reason:'recent',next_action:'reply',latest_message_id:id,
    defer_version:'a'.repeat(64),defer_now:1000,defer_until:held?1900:0,
    idea:{action:'reply',reason:'waiting',ghost:false,profit:true,value_rub:12345}});
  const page={...list(),conversations:Array.from({length:200},(_,i)=>entry(i+1,i>=100))};
  const f=fixture({ideas:()=>page});
  assert.equal(await f.reader.list('all',undefined,true),true);
  const held=f.rows[100];
  assert.equal(f.rows.length,200);
  assert.equal(held.idea.profit,true);
  assert.ok(!Object.hasOwn(held.idea,'value_rub'));
  page.conversations[100].defer_now=1500;
  assert.equal(await f.reader.refreshIdeas(v=>{
    assert.equal(v.rows[100],held);
    assert.equal(v.deferralNow.get(held),1500);
  }),true);
  page.conversations[100].defer_until=0;
  assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  page.conversations[100]=entry(101,true);
  page.conversations[0]=entry(1,true);
  assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  const emergency=entry(1,true);
  emergency.idea.reason='urgent';
  page.conversations=[emergency];
  assert.equal(await f.reader.refreshIdeas(v=>{assert.equal(v.rows[0].deferral,undefined)}),true);
});

test('Ideas paging validates both slices, follows a shrinking queue and projects only public flags',async()=>{
  const calls=[];
  const final={...row(101),next_action:'reply',priority_reason:'recent',latest_message_id:101,
    idea:{action:'reply',reason:'waiting',ghost:false,baseline:true,long_wait:true,forecast:123456}};
  const held={...final,id:102,defer_version:'f'.repeat(64),defer_now:1000,defer_until:1900,
    idea:{...final.idea,baseline:1,long_wait:'yes'}};
  const response={...list(),ideas_page:2,ideas_pages:2,ideas_total:101,deferred_total:101,
    conversations:[final,held]};
  let result=response;
  const f=fixture({ideas:input=>{calls.push(input);return result}});
  assert.equal(await f.reader.list('all',undefined,true,2),true);
  assert.deepEqual(calls,[{queue:'all',project_key:'anytour',page:2}]);
  assert.deepEqual(f.views.at(-1).pagination,{page:2,pages:2,total:101,deferred:101});
  assert.deepEqual(f.rows[0].idea,{action:'reply',reason:'waiting',ghost:false,baseline:true,longWait:true});
  assert.deepEqual(f.rows[1].idea,{action:'reply',reason:'waiting',ghost:false});
  for(const page of [0,null,'2',-1,2.1,Number.MAX_SAFE_INTEGER+1])
    assert.equal(await f.reader.refreshIdeas(assert.fail,undefined,page),false);
  assert.equal(calls.length,1);
  for(const bad of [{ideas_page:1},{ideas_pages:3},{ideas_total:102},{deferred_total:100},
    {ideas_page:'2'},{ideas_pages:undefined},{deferred_total:-1},{ideas_total:101.1},{has_more:true},
    {ideas_revision:'a'.repeat(63)},{ideas_revision:'NOT A REVISION'},{ideas_revision:12},
    {ideas_previous_revision:'a'.repeat(64)},{ideas_revision:'e'.repeat(64),ideas_previous_revision:0}]){
    result={...response,...bad};
    assert.equal(await f.reader.refreshIdeas(assert.fail,undefined,2),false);
  }
  result=ideasPage(11);
  assert.equal(await f.reader.refreshIdeas(assert.fail,undefined,2),false);
  result={...response,ideas_revision:'e'.repeat(64),ideas_previous_revision:'d'.repeat(64)};
  assert.equal(await f.reader.refreshIdeas(v=>{
    assert.equal(v.pagination.revision,'e'.repeat(64));
    assert.equal(v.pagination.previousRevision,'d'.repeat(64));
  },undefined,2),true);
  result={...response,ideas_page:1,ideas_pages:1,ideas_total:0,deferred_total:1,conversations:[held]};
  let view;
  assert.equal(await f.reader.refreshIdeas(v=>{view=v},undefined,2),true);
  assert.equal(calls.at(-1).page,2);
  assert.deepEqual(view.pagination,{page:1,pages:1,total:0,deferred:1});
  assert.equal(view.rows[0].id,102);
});

test('only explicit review rows can enter the Ideas backlog, including a partial last page',async()=>{
  const live={...row(101),next_action:'reply',idea:{action:'reply',reason:'incoming',ghost:false,
    contextual:true,baseline:true,probability:0.1}};
  const review={...row(102),next_action:'review',idea:{action:'review',reason:'review',ghost:false,backlog:true}};
  const response={...list(),ideas_page:2,ideas_pages:2,ideas_total:102,backlog_total:1,deferred_total:0,
    conversations:[live,review]};
  let result=response;
  const f=fixture({ideas:()=>result});
  assert.equal(await f.reader.list('all',undefined,true,2),true);
  assert.deepEqual(f.views.at(-1).pagination,{page:2,pages:2,total:102,backlog:1,deferred:0});
  assert.deepEqual(f.rows[1].idea,review.idea);
  assert.equal(f.rows[0].idea.contextual,true);
  assert.ok(!Object.hasOwn(f.rows[0].idea,'probability'));
  for (const bad of [{backlog_total:-1},{backlog_total:'1'},{backlog_total:0},{backlog_total:2},
    {backlog_total:103},{conversations:[review,live]},
    {conversations:[live,{...review,next_action:'reply'}]},
    ...[{action:'task'},{reason:'urgent'},{ghost:true},{long_wait:true}].map(patch=>
      ({conversations:[live,{...review,idea:{...review.idea,...patch}}]}))]){
    result={...response,...bad};
    assert.equal(await f.reader.refreshIdeas(assert.fail,undefined,2),false);
  }
  result={...response,backlog_total:102,conversations:[{...review,id:103},review]};
  assert.equal(await f.reader.refreshIdeas(v=>{assert.equal(v.pagination.backlog,102)},undefined,2),true);
});

test('unanswered reviews and imminent departures never grant reply or deferral shortcuts',async()=>{
  const review={action:'review',reason:'review',ghost:false,backlog:true,unanswered:true};
  const departure={action:'prepare_selection',reason:'urgent',ghost:false,departure_soon:true};
  const entries=[{...row(1),next_action:'reply',idea:departure,latest_message_id:20,fresh_question:true,
    priority_reason:'recent',defer_version:'a'.repeat(64),defer_now:1000,defer_until:1900},
    {...row(2),next_action:'assign',idea:{...departure,action:'assign'}},
    {...row(3),next_action:'review',idea:review}];
  let page=entries;
  const f=fixture({ideas:()=>({...list(),conversations:page})});
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.deepEqual(f.rows[2].idea,review);
  assert.ok(f.rows.slice(0,2).every(r=>r.idea.departureSoon && !r.latest && !r.freshQuestion && !r.deferral));
  for (const [i,patch] of [[0,{action:'assign'}],[1,{action:'prepare_selection'}],[0,{ghost:true}],
    [0,{reason:'waiting'}],[0,{departure_soon:1}],[0,{unanswered:true}],[2,{unanswered:false}],
    [2,{unanswered:'true'}],[2,{backlog:false}],[2,{since:idea.since}],[2,{departure_soon:true}]]) {
    page=[{...entries[i],idea:{...entries[i].idea,...patch}}];
    assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  }
  page=[{...entries[0],idea:{action:'prepare_selection',reason:'urgent',ghost:true}}];
  assert.equal(await f.reader.refreshIdeas(v=>assert.ok(!v.rows[0].idea.departureSoon)),true);
});

test('delivery checks stay outside the legacy idea shape and open a transcript without drafts',async()=>{
  const review={action:'review',reason:'review',ghost:false,backlog:true};
  const check={...row(11),next_action:'review',idea:review,delivery_check:true,failure_detail:'PRIVATE'};
  const data=detail(11);
  data.messages.length=1;
  data.current_source_id=44;
  data.ghost_audit={viewer_id:7,conversation_id:11,latest_message_id:44,last_tourist_message_id:44,
    state:'ready',draft:'PRIVATE',expires_at:'2099-12-12 12:30:00'};
  let entry=check;
  const f=fixture({ideas:()=>({...list(),conversations:[entry]}),conversation:()=>data});
  assert.equal(await f.reader.list('all',undefined,true),true);
  const plain=f.rows[0];
  assert.equal(plain.deliveryCheck,true);
  assert.deepEqual(plain.idea,review);
  assert.ok(!plain.deferral && !plain.latest && !plain.freshQuestion && !JSON.stringify(plain).includes('PRIVATE'));
  entry={...check,idea:{...review,unanswered:true}};
  let both;
  assert.equal(await f.reader.refreshIdeas(v=>{both=v.rows[0]}),true);
  assert.ok(both.deliveryCheck && both.idea.unanswered);
  assert.equal(await f.reader.open(both),true);
  assert.equal(f.messages.length,1);
  assert.ok(!f.views.at(-1).ghost && f.views.at(-1).questionIndex===undefined);
  for (const patch of [{delivery_check:false},{delivery_check:1},{delivery_check:null},{delivery_check:'PRIVATE'},
    {next_action:'reply'},{idea:{...review,backlog:false}},{idea:{...review,ghost:true}},
    {idea:{...review,profit:true}},{idea:{...review,since:idea.since}}]) {
    entry={...check,...patch};
    assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  }
  entry={...check};
  delete entry.delivery_check;
  assert.equal(await f.reader.refreshIdeas(v=>assert.ok(!v.rows[0].deliveryCheck)),true);
});

test('sales checks are closed review summaries without reply, Ghost or deferral',async()=>{
  const checks=[['checkout','check_booking'],['origin','check_offer'],['party','check_offer'],['date','check_offer'],
    ['decision','check_booking'],['changes','check_offer'],['opportunity','check_offer'],['first_check','check_offer'],['terms','check_offer']];
  const reviews=checks.map(([sales_check,action],i)=>({...row(i+1),next_action:'review',
    priority_reason:'recent',idea:{action,reason:'review',ghost:false,...(sales_check==='date'?{date_conflict:true}:{sales_check})}}));
  let page=reviews;
  const f=fixture({ideas:()=>({...list(),conversations:page})});
  assert.equal(await f.reader.list('all',undefined,true),true);
  for (const [i,[salesCheck,action]] of checks.entries()) {
    const item=f.rows[i];
    assert.deepEqual(item.idea,{action,reason:'review',ghost:false,salesCheck});
    assert.ok(Object.isFrozen(item.idea));
    assert.equal(item.action,'review');
    assert.ok(!item.latest && !item.freshQuestion && !item.deferral);
    const valid=reviews[i];
    for (const patch of [{action:action==='check_offer'?'check_booking':'check_offer'},{action:'reply'},{reason:'waiting'},
      {ghost:true},{ghost:0},{sales_check:null},{sales_check:['origin']},{sales_check:'unknown'},{date_conflict:false},{date_conflict:1},
      {offer_at:'2026-12-20T08:03:00Z'},{backlog:true},{long_wait:true},{profit:true},{draft:'PRIVATE'}]) {
      page=[{...valid,idea:{...valid.idea,...patch}}];
      assert.equal(await f.reader.refreshIdeas(assert.fail),false);
    }
    for (const patch of [{next_action:'reply'},{next_action:'task'},{next_action:undefined},{latest_message_id:20}]) {
      page=[{...valid,...patch}];
      assert.equal(await f.reader.refreshIdeas(assert.fail),false);
    }
  }
  page=reviews;
  assert.equal(await f.reader.refreshIdeas(v=>assert.deepEqual(v.rows,f.rows)),true);
});

test('sent offers accept a single UTC timestamp only for private review',async()=>{
  const at='2026-12-20T08:03:00Z';
  const sent={action:'check_offer',reason:'review',ghost:false,offer_at:at};
  let summary=sent, next='review';
  const f=fixture({ideas:()=>({...list(),conversations:[{...row(13),next_action:next,idea:summary}]})});
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.deepEqual(f.rows[0].idea,{action:'check_offer',reason:'review',ghost:false,offerAt:at});
  for (const patch of [{at},{since:at},{day:'2026-12-20'},{reason:'urgent'},{action:'reply'},
    {ghost:true},{long_wait:true},{backlog:true},{offer_at:'2026-12-35T08:03:00Z'}]) {
    summary={...sent,...patch};
    assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  }
  next='reply';
  summary=sent;
  assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  summary={action:'check_offer',reason:'waiting',ghost:false};
  assert.equal(await f.reader.refreshIdeas(v=>{assert.equal(v.rows[0].action,'reply')}),true);
});

test('Ideas admission is opt-in. The first read asks only for the selected server page', async () => {
  const legacy=fixture();
  assert.equal(legacy.reader.supportsIdeas(),false);
  assert.equal(await legacy.reader.list('all',undefined,true),true);
  assert.equal(await legacy.reader.refreshIdeas(assert.fail),false);
  assert.deepEqual(legacy.calls,[['list',{queue:'all',project_key:'anytour'}]]);
  const calls=[];
  const f=fixture({ideas:(input,signal)=>{
    calls.push(input);
    assert.ok(signal instanceof AbortSignal);
    return ideasPage(12,11);
  }});
  assert.equal(f.reader.supportsIdeas(),true);
  assert.equal(await f.reader.refreshIdeas(assert.fail),false);
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.deepEqual(calls,[{queue:'all',project_key:'anytour'}]);
  assert.deepEqual(f.calls,[]);
  assert.deepEqual(f.views.map(v=>v.state),['loading-inbox','inbox']);
  assert.equal(f.views.at(-1).ideas,true);
  assert.deepEqual(f.rows.map(r=>r.id),[12,11]);
  assert.deepEqual(f.rows[0].idea,idea);
  assert.ok(Object.isFrozen(f.rows[0].idea));
  assert.doesNotMatch(JSON.stringify(f.views),/PRIVATE|raw_score/);
  assert.equal(await f.reader.list('all'),true);
  assert.equal(calls.length,1);
  assert.deepEqual(f.rows.map(r=>r.id),[11,12]);
  assert.equal(Object.hasOwn(f.rows[0],'idea'),false);
});

test('invalid actions, reasons, Ghost flags and noncanonical deadlines cannot replace any of the page', async () => {
  let value;
  const f=fixture({ideas:()=>({...list(),conversations:[...ideasPage(11).conversations,{...row(13),idea:value}]})});
  await f.reader.list('all');
  const original=f.rows[0];
  let applied=0;
  for (value of [undefined,null,{}, {...idea,action:'send'}, {...idea,reason:'PRIVATE'}, {...idea,ghost:1},
    {...idea,ghost:'true'}, {...idea,at:'2026-02-31T00:00:00Z'}, {...idea,since:'2026-12-21T10:00:00+03:00'}]) {
    assert.equal(await f.reader.refreshIdeas(()=>applied++),false);
  }
  assert.equal(applied,0);
  assert.equal(await f.reader.open(original),true);
  assert.equal(await f.reader.list('all',original,true),false);
  assert.deepEqual(f.views.at(-1),{state:'unavailable'});
});

test('trip Ideas preserve a Moscow calendar day and reject mismatched actions, clocks and Ghost flags', async () => {
  const day='2028-02-29', valid=[], invalid=[];
  for (const action of ['reply','clarify','check_offer','prepare_selection','check_booking','promise','task','assign','review']) {
    const current={...idea,action,reason:'new_request'};
    valid.push(current);
    invalid.push({...current,day});
  }
  const pairs={reprice:['near_departure','later_departure'],ask_review:['returned'],
    early_booking:['early_interest','past_early'],new_year:['holiday_interest']};
  for (const [action,allowed] of Object.entries(pairs)) {
    const dated=['reprice','ask_review'].includes(action);
    for (const reason of ['waiting','new_request',...Object.values(pairs).flat()]) {
      const summary={action,reason,ghost:false};
      const current=dated?{...summary,day}:summary;
      if (!allowed.includes(reason)) {
        invalid.push(current);
        continue;
      }
      valid.push(current);
      invalid.push({...summary,action:'reply'},dated?summary:{...summary,day},
        {...current,ghost:true},{...current,ghost:0},{...current,at:idea.at},{...current,since:idea.since},
        {...current,at:null},{...current,since:null});
      if (dated) for (const badDay of [null,20280229,'0000-01-01','2100-02-29','2028-04-31','2028-2-29',
        '2028-13-01',day+'T00:00:00Z',day+'\n']) invalid.push({...summary,day:badDay});
    }
  }
  let page=valid;
  const f=fixture({ideas:()=>({...list(),conversations:page.map((summary,i)=>({...row(i+1),
    message_day:'2027-12-30',idea:{...summary,draft:'PRIVATE',score:100}}))})});
  assert.equal(await f.reader.list('all',undefined,true),true);
  assert.deepEqual(f.rows.map(r=>r.idea),valid);
  assert.ok(f.rows.every(r=>r.day==='2027-12-30' && Object.isFrozen(r.idea)));
  let applied=0;
  for (const bad of invalid) {
    page=[valid[0],bad];
    assert.equal(await f.reader.refreshIdeas(()=>applied++),false,JSON.stringify(bad));
  }
  assert.equal(applied,0);
});

test('a perspective can never be opened as an admin transcript, including an otherwise identical row',async()=>{
  const page=ideasPage(11);
  const f=fixture({ideas:()=>page,perspective:id=>({...page,view_manager_id:id})});
  await f.reader.list('all',undefined,true);
  let preview,other;
  const read=id=>f.reader.refreshPerspective(id,v=>{preview=v.rows[0]});
  assert.equal(await read(12),true);
  assert.notEqual(f.rows[0],preview);
  assert.equal(await f.reader.refreshPerspective(12,v=>{other=v.rows[0]}),true);
  assert.equal(preview,other);
  assert.equal(await read(13),true);
  assert.notEqual(preview,other);
  assert.equal(await f.reader.open(preview),false);
  assert.deepEqual(f.calls,[]);
  await f.reader.list('all',undefined,true);
  assert.equal(await f.reader.open(f.rows[0]),true);
  assert.equal(await read(12),false);
});

test('a late manager page cannot replace another perspective or the ordinary queue',async()=>{
  const page=ideasPage(11),a=delayed();
  const f=fixture({ideas:()=>page,perspective:id=>id===12?a.promise:{...page,view_manager_id:id}});
  await f.reader.list('all');
  const late=f.reader.refreshPerspective(12,assert.fail);
  assert.equal(await f.reader.refreshPerspective(13,()=>{}),true);
  a.resolve({...page,view_manager_id:12});
  assert.equal(await late,false);
  let restored;
  assert.equal(await f.reader.refreshIdeas(v=>{restored=v.rows[0]}),true);
  assert.equal(await f.reader.open(restored),true);
});

test('a ranked refresh preserves the active transcript and accepts only current list rows', async () => {
  let page=ideasPage(12,11);
  const signals=[];
  const f=fixture({ideas:()=>page,conversation:({conversation_id:id},signal)=>{
    signals.push(signal);
    return detail(id);
  }});
  await f.reader.list('all',undefined,true);
  const [a,b]=f.rows;
  await f.reader.open(a);
  const transcript=f.views.at(-1);
  let side;
  page=ideasPage(11,14);
  assert.equal(await f.reader.refreshIdeas(v=>{side=v}),true);
  assert.equal(side.state,'ideas');
  assert.equal(side.hasMore,true);
  assert.deepEqual(side.rows.map(r=>r.id),[11,14]);
  assert.equal(side.rows[0],b);
  assert.equal(f.views.at(-1),transcript);
  assert.deepEqual(signals.map(signal=>signal.aborted),[false]);
  assert.equal(f.reader.isCurrent(a),true);
  assert.equal(await f.reader.open(a),true);
  assert.equal(await f.reader.open(side.rows[1]),true);
  assert.equal(await f.reader.open(a),false);
  assert.equal(signals.length,3);
});

test('changes to Ghost or the deadline replace old rows. Returning to Dialogues keeps the open selection', async () => {
  let page=ideasPage(21);
  const f=fixture({ideas:()=>page});
  await f.reader.list('all',undefined,true);
  const [selected]=f.rows;
  await f.reader.open(selected);
  let previous=selected;
  for (const summary of [{...idea,ghost:false},{...idea,ghost:false,at:'2026-12-21T18:35:00Z'}]) {
    page={...page,conversations:[{...page.conversations[0],idea:summary}]};
    let updated;
    assert.equal(await f.reader.refreshIdeas(v=>{updated=v.rows[0]}),true);
    assert.notEqual(updated,previous);
    assert.deepEqual(updated.idea,summary);
    previous=updated;
  }
  let ordinary;
  assert.equal(await f.reader.refreshInbox(v=>{ordinary=v}),true);
  assert.equal(ordinary.state,'inbox');
  assert.deepEqual(ordinary.rows.map(r=>r.id),[11,12]);
  assert.equal(f.reader.isCurrent(selected),true);
  assert.equal(await f.reader.list('all',selected,true),true);
  assert.equal(f.reader.isCurrent(selected),false);
  assert.equal(f.rows[0].id,21);
});

test('leaving a chat keeps only the last admitted Ideas rows and rejects expired access',async()=>{
  const late=delayed();
  let page=ideasPage(11,12),attempt=0;
  const f=fixture({ideas:()=>page,conversation:({conversation_id:id})=>++attempt===1?late.promise:detail(id)});
  await f.reader.list('all',undefined,true);
  const [a,b]=f.rows;
  const pending=f.reader.open(a);
  assert.equal(f.reader.leaveChat({...a}),false);
  assert.equal(f.reader.leaveChat(a),true);
  late.resolve(detail(11));
  assert.equal(await pending,false);
  assert.equal(f.reader.isCurrent(a),false);
  assert.equal(await f.reader.open(b),true);
  page=ideasPage(13);
  let newer;
  assert.equal(await f.reader.refreshIdeas(v=>{newer=v.rows[0]}),true);
  assert.equal(f.reader.leaveChat(b),true);
  assert.equal(f.reader.isCurrent(b),false);
  assert.equal(await f.reader.open(newer),true);
  f.session.binding='x'.repeat(64);
  assert.equal(f.reader.leaveChat(newer),false);
  assert.deepEqual(f.views.at(-1),{state:'unavailable'});
  assert.equal(await f.reader.open(newer),false);
});

test('Back during a transcript reload still accepts its exact row after the list replaced it', async () => {
  const pending=delayed(), details=[detail(11),pending.promise];
  const f=fixture({ideas:()=>ideasPage(11),conversation:()=>details.shift()});
  await f.reader.list('all');
  const [selected]=f.rows;
  await f.reader.open(selected);
  let replacement;
  assert.equal(await f.reader.refreshIdeas(v=>{replacement=v.rows[0]}),true);
  assert.equal(replacement.id,selected.id);
  assert.notEqual(replacement,selected);
  const reload=f.reader.open(selected);
  assert.equal(f.views.at(-1).state,'loading-conversation');
  assert.equal(f.reader.isCurrent(selected),false);
  assert.equal(await f.reader.list('all',selected,true),true);
  assert.equal(await reload,false);
  pending.resolve(detail(11));
  await new Promise(resolve=>setImmediate(resolve));
  assert.equal(f.views.at(-1).state,'inbox');
  assert.equal(f.views.at(-1).ideas,true);
  assert.equal(f.views.some(v=>v.state==='unavailable'),false);
  assert.equal(await f.reader.open(selected),false);
});

test('a rejected or failed refresh grants no new row capability and preserves active content', async () => {
  for (const failure of [true,false]) {
    const f=fixture({ideas:()=> {
      if (failure) throw new Error('PRIVATE');
      return ideasPage(13);
    }});
    await f.reader.list('all');
    const [a,b]=f.rows;
    await f.reader.open(a);
    let proposed;
    assert.equal(await f.reader.refreshIdeas(v=>{proposed=v.rows[0];return false}),false);
    assert.ok(f.reader.isCurrent(a));
    assert.equal(await f.reader.open(b),true);
    if (!failure) assert.equal(await f.reader.open(proposed),false);
    assert.deepEqual(f.calls.map(([kind])=>kind),['list','detail','detail']);
  }
});

test('manual navigation, newer refreshes, caller cancellation and revocation suppress even a late refusal', async () => {
  for (const operation of ['open','list','clear','refresh','abort']) {
    const pending=delayed(), caller=new AbortController();
    let signal, applied=0;
    const f=fixture({ideas:(input,s)=>{signal=s;return pending.promise}});
    await f.reader.list('all');
    const task=f.reader.refreshIdeas(()=>applied++,caller.signal);
    if (operation==='open') await f.reader.open(f.rows[0]);
    if (operation==='list') await f.reader.list('all');
    if (operation==='clear') f.reader.clear();
    if (operation==='refresh') assert.equal(await f.reader.refreshInbox(()=>true),true);
    if (operation==='abort') caller.abort();
    assert.ok(signal.aborted,operation);
    assert.equal(await task,false);
    const view=f.views.at(-1);
    pending.resolve({...ideasPage(11),viewer_id:8});
    await new Promise(resolve=>setImmediate(resolve));
    assert.equal(applied,0);
    assert.equal(f.views.at(-1),view);
  }
});

test('Ideas refresh deadlines keep only the current admission and ignore a late response',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  for (const changed of [false,true]) {
    const late=delayed();
    let response=ideasPage(11);
    const f=fixture({ideas:()=>response});
    await f.reader.list('all',undefined,true);
    const admitted=f.views.at(-1);
    response=late.promise;
    const pending=f.reader.refreshIdeas(assert.fail);
    if (changed) f.session.generation++;
    await advance(t,20000);
    assert.equal(await pending,false);
    late.resolve(ideasPage(12));
    await advance(t,0);
    if (changed) assert.deepEqual(f.views.at(-1),{state:'unavailable'});
    else {
      assert.equal(f.views.at(-1),admitted);
      assert.equal(await f.reader.open(admitted.rows[0]),true);
    }
  }
});

test('background reads revoke access on a different viewer or login even after a network error', async () => {
  for (const phase of ['viewer','binding','failure']) {
    const pending=delayed();
    const f=fixture({ideas:()=>pending.promise});
    await f.reader.list('all');
    const [selected]=f.rows;
    await f.reader.open(selected);
    const task=f.reader.refreshIdeas(assert.fail);
    if (phase!=='viewer') f.session.binding='c'.repeat(64);
    if (phase==='failure') pending.reject(new Error('PRIVATE'));
    else pending.resolve({...ideasPage(11),viewer_id:phase==='viewer'?8:7});
    assert.equal(await task,false);
    assert.deepEqual(f.views.at(-1),{state:'unavailable'});
    assert.equal(f.reader.isCurrent(selected),false);
  }
});

const startTime = Date.UTC(2026,11,12,12,0,0);
function recent(id=11, ready=false) {
  const data=detail(id);
  data.messages.splice(1,1);
  data.messages[0].created_at='2026-12-12T11:59:55Z';
  if (ready) {
    data.current_source_id=44;
    data.ghost_audit={viewer_id:7,conversation_id:id,latest_message_id:46,state:'ready',
      draft:'Даты?',last_tourist_message_id:44,expires_at:'2026-12-12 12:00:30'};
  }
  return data;
}
async function advance(t,ms) {
  t.mock.timers.tick(ms);
  await new Promise(resolve=>setImmediate(resolve));
}

test('the selected Ghost watch can finish during a pending Ideas read and outlive a reorder',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const pending=delayed(), probes=[], reads=[recent(),recent(11,true)];
  const f=fixture({ideas:()=>pending.promise,conversation:()=>reads.shift(),watch:input=>{
    probes.push(input.conversation_id);
    return {ok:true,changed:false,ready:true};
  }});
  await f.reader.list('all');
  const [selected]=f.rows;
  await f.reader.open(selected);
  const reading=f.reader.refreshIdeas(()=>true);
  await advance(t,500);
  const latest=f.views.at(-1);
  assert.equal(latest.ghost.text,'Даты?');
  pending.resolve(ideasPage(12));
  assert.equal(await reading,true);
  assert.equal(f.reader.isCurrent(selected),true);
  await advance(t,900);
  assert.deepEqual(probes,[11,11]);
  assert.equal(f.views.at(-1),latest);
  assert.deepEqual(f.calls.map(([kind])=>kind),['list','detail','detail']);
  f.reader.clear();
});

test('live watch sees a new message beyond two minutes and follows its late Ghost without another open',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const first=recent(11,true), next=recent(), loading=delayed(), probes=[];
  first.messages[0].created_at='2026-12-12T11:50:00Z';
  first.ghost_audit.expires_at='9999-12-31 23:59:59';
  next.messages.push({id:47,conversation_id:11,sender_type:'customer',text:'Завтра',created_at:'2026-12-12T12:00:00Z'});
  const ready={...next,current_source_id:47,ghost_audit:{...first.ghost_audit,
    last_tourist_message_id:47,latest_message_id:47,draft:'Проверю вылет',ghost_id:'c'.repeat(64)}};
  const reads=[first,loading.promise,ready];
  const f=fixture({conversation:()=>reads.shift(),watch:input=>{
    probes.push(input);
    return {ok:true,changed:probes.length===2,ready:probes.length>=4};
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,900);
  assert.equal(f.views.at(-1).ghost.text,'Даты?');
  assert.equal(f.calls.length,2);
  await advance(t,900);
  assert.equal(f.views.at(-1).ghost,undefined);
  assert.equal(f.views.at(-1).changed,true);
  assert.equal(f.calls.length,3);
  await advance(t,1000);
  assert.equal(probes.length,2);
  loading.resolve(next);
  await advance(t,0);
  assert.equal(f.messages.at(-1).text,'Завтра');
  const messages=f.messages;
  await advance(t,500);
  assert.equal(f.calls.length,3);
  await advance(t,500);
  assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
  assert.equal(f.views.at(-1).ghost.sourceIndex,2);
  assert.equal(f.messages,messages);
  await advance(t,900);
  assert.equal(f.calls.length,4);
  assert.equal(f.views.filter(v=>v.state==='loading-conversation').length,1);
  assert.deepEqual(probes,[46,46,47,47,47].map(latest_message_id=>({conversation_id:11,latest_message_id})));
  f.reader.clear();
  await advance(t,10000);
  assert.equal(probes.length,5);
});

test('live watch signals focus on the first turn after presentation and only for the current chat',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const checks=[];
  let active=true;
  const f=fixture({canWatch:()=>active,conversation:({conversation_id:id})=>recent(id,true),
    watch:({conversation_id:id})=>{
      checks.push([id,f.views.at(-1).header.id]);
      return {ok:true,changed:false,ready:true};
    }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await f.reader.open(f.rows[1]);
  await advance(t,0);
  assert.deepEqual(checks,[[12,12]]);
  await advance(t,899);
  assert.equal(checks.length,1);
  await advance(t,1);
  assert.equal(checks.length,2);
  await f.reader.open(f.rows[0]);
  active=false;
  await advance(t,0);
  assert.equal(checks.length,2);
  assert.equal(f.views.at(-1).state,'cleared');
});

async function timedWatch(t, openingStamp, canWatch) {
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  t.mock.method(performance,'now',()=>Date.now()-startTime);
  const next=recent();
  next.messages.push({id:47,conversation_id:11,sender_type:'customer',text:'Завтра'});
  if(openingStamp)next.messages.at(-1).created_at=openingStamp;
  const ready={...next,current_source_id:47,ghost_audit:{...recent(11,true).ghost_audit,
    last_tourist_message_id:47,latest_message_id:47,draft:'Проверю вылет'}};
  const probes=[];
  let transcript=openingStamp?next:recent(), readyAt=Infinity;
  const f=fixture({conversation:()=>transcript,canWatch,watch:(_input,signal,awaitReady,includeDecision)=>{
    const request=delayed();
    request.signal=signal;
    request.awaitReady=awaitReady===true;
    request.includeDecision=includeDecision;
    probes.push(request);
    return request.promise;
  }});
  async function probe(gap,latency,status={}) {
    const count=probes.length;
    await advance(t,gap-1);
    assert.equal(probes.length,count);
    await advance(t,1);
    assert.equal(probes.length,count+1);
    const available=Date.now()>=readyAt;
    if(available)transcript=ready;
    await advance(t,latency);
    if(status==='offline')probes.at(-1).reject(new Error('offline'));
    else probes.at(-1).resolve({ok:true,changed:false,ready:available,...status});
    await advance(t,0);
  }
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  // Complete the initial focus signal at t=0. Measure subsequent intervals
  // independently of this one immediate, unchanged response.
  await advance(t,0);
  assert.equal(probes.length,1);
  probes.pop().resolve({ok:true,changed:false,ready:false});
  await advance(t,0);
  return {f,probe,probes,next,ready,setTranscript(value) { transcript=value; },readyAfter(ms) { readyAt=Date.now()+ms; }};
}

test('a manager decision ends only this wait and disappears before a changed transcript arrives',async t=>{
  const {f,probe,probes,next,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true,probe_in_ms:200});
  assert.equal(probes.at(-1).includeDecision,true);
  assert.equal(f.views.at(-1).managerAdvice,undefined);
  await probe(25,0,{waited:true,decision:'no_contact'});
  assert.equal(f.views.at(-1).managerAdvice,'Ghost · Сейчас писать клиенту не нужно');
  assert.equal(f.views.at(-1).ghost,undefined);
  await probe(900,0);
  assert.equal(probes.at(-1).includeDecision,false);
  assert.equal(probes.at(-1).awaitReady,false);
  assert.equal(f.calls.length,2);
  const pending=delayed();
  setTranscript(pending.promise);
  await probe(900,0,{changed:true});
  assert.equal(f.views.at(-1).changed,true);
  assert.equal(f.views.at(-1).managerAdvice,undefined);
  pending.resolve({...next,messages:[...next.messages,
    {id:48,conversation_id:11,sender_type:'customer',text:'А завтра?',created_at:'2026-12-12T12:00:02Z'}]});
  await advance(t,0);
  await probe(70,0,{decision:'review'});
  assert.equal(probes.at(-1).includeDecision,true);
  assert.equal(f.views.at(-1).managerAdvice,'Ghost · Проверьте запрос перед ответом');
  f.reader.clear();
});

test('a late manager decision cannot follow a switch or attach to a chat already answered',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const pending=delayed(), requests=[];
  const f=fixture({conversation:({conversation_id:id})=>id===11?recent(id):detail(id),
    watch:({conversation_id:id},signal,wait,includeDecision)=>{
      requests.push([id,includeDecision]);
      return id===11?pending.promise:{ok:true,changed:false,ready:false};
    }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,0);
  await f.reader.open(f.rows[1]);
  pending.resolve({ok:true,changed:false,ready:false,decision:'no_contact'});
  await advance(t,0);
  assert.deepEqual(requests,[[11,true],[12,false]]);
  assert.equal(f.views.at(-1).header.id,12);
  assert.equal(f.views.some(view=>view.managerAdvice),false);
  f.reader.clear();
});

test('a fresh question discovered at 4.65 s starts its wait before the five second deadline',async t=>{
  const {f,probe,probes,next,setTranscript,readyAfter}=await timedWatch(t);
  for(let i=0;i<9;i++)await probe(450,0);
  next.messages.at(-1).created_at='2026-12-12T12:00:00Z';
  setTranscript(next);
  await probe(450,150,{changed:true});
  assert.equal(Date.now()-startTime,4650);
  readyAfter(70);
  await probe(70,80);
  assert.equal(probes.at(-1).awaitReady,true);
  assert.equal(Date.now()-startTime,4800);
  assert.equal(f.views.at(-1).ghost?.text,'Проверю вылет');
  await probe(900,0);
  assert.equal(f.calls.length,4);
  f.reader.clear();
});

test('a late watch is cancelled at the earliest deadline before a single authorized conversation read',async t=>{
  const {f,probe,probes,ready,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true,probe_in_ms:3510});
  await probe(25,700,{waited:true,probe_in_ms:3000}); // A later estimate cannot postpone the first.
  await probe(25,700,{waited:true});
  await probe(25,700,{waited:true,probe_in_ms:1335});
  await probe(25,700,{waited:true});
  await advance(t,25);
  const slow=probes.at(-1);
  assert.equal(slow.awaitReady,true);
  await advance(t,584);
  assert.equal(Date.now()-startTime,4659);
  assert.equal(slow.signal.aborted,false);
  assert.equal(f.calls.length,2);
  const pending=delayed();
  setTranscript(pending.promise);
  await advance(t,1);
  assert.equal(slow.signal.aborted,true);
  assert.deepEqual(f.calls[2],['detail',{conversation_id:11,before_id:0,open_unread:false}]);
  slow.resolve({ok:true,ready:true,changed:true});
  await advance(t,0);
  assert.equal(f.calls.length,3);
  assert.equal(f.views.at(-1).changed,undefined);
  pending.resolve(ready);
  await advance(t,80);
  assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
  assert.equal(f.views.filter(v=>v.state==='loading-conversation').length,1);
  assert.equal(probes.length,6);
  f.reader.clear();
});

test('a deadline in the gap checks only once and a miss never throttles a real wake',async t=>{
  const {f,probe,probes,ready,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true,probe_in_ms:10});
  await advance(t,10);
  assert.equal(probes.length,1);
  assert.equal(f.calls.length,3);
  assert.equal(f.views.at(-1).ghost,undefined);
  await advance(t,25);
  assert.equal(probes.length,2);
  probes.at(-1).resolve({ok:true,ready:false,changed:false,waited:true,probe_in_ms:0});
  await advance(t,0);
  assert.equal(f.calls.length,3);
  setTranscript(ready);
  await advance(t,450);
  probes.at(-1).resolve({ok:true,ready:true,changed:false});
  await advance(t,0);
  assert.equal(f.calls.length,4);
  assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
  f.reader.clear();
});

test('a normal watch timeout before the deadline cannot defer the authorized check past it',async t=>{
  const {f,probe,probes,ready,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true,probe_in_ms:3510});
  await advance(t,25);
  await advance(t,3000);
  assert.equal(probes.at(-1).signal.aborted,true);
  await advance(t,484);
  assert.equal(f.calls.length,2);
  setTranscript(ready);
  await advance(t,1);
  assert.equal(Date.now()-startTime,4660);
  assert.equal(f.views.at(-1).ghost?.text,'Проверю вылет');
  assert.equal(probes.length,2);
  f.reader.clear();
});

for (const outcome of ['ready','expired','other source']) {
  test('a compact wake checks the current input and expiry before retiring the deadline: '+outcome,async t=>{
    const {f,probe,ready}=await timedWatch(t,'2026-12-12T12:00:00Z');
    await probe(450,700,{waited:true,probe_in_ms:1100});
    const messages=f.messages;
    const audit={...ready.ghost_audit,expires_at:'2026-12-12 12:00:03'};
    if(outcome==='expired')audit.expires_at='2026-12-12 12:00:01';
    if(outcome==='other source')audit.last_tourist_message_id=44;
    const result={ok:true,viewer_id:7,same_transcript:true,
      current_source_id:audit.last_tourist_message_id,ghost_audit:audit};
    await probe(25,60,{ready:true,waited:true,ghost_read:{digest:'a'.repeat(64),result}});
    assert.equal(f.messages,messages);
    assert.equal(f.views.at(-1).ghost?.text,outcome==='ready'?'Проверю вылет':undefined);
    // Missing or stale text uses the ordinary authorized read. A valid
    // response needs no follow-up, including at the former deadline.
    const expected=outcome==='ready'?2:3;
    assert.equal(f.calls.length,expected);
    await advance(t,1765);
    assert.equal(f.calls.length,expected);
    assert.equal(f.views.at(-1).ghost,undefined);
    f.reader.clear();
  });
}

test('a real wake supersedes the pending deadline without a second read',async t=>{
  const {f,probe,probes,ready,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true,probe_in_ms:1100});
  setTranscript(ready);
  await probe(25,60,{waited:true,ready:true});
  assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
  await advance(t,900);
  await advance(t,115);
  assert.equal(probes.at(-1).signal.aborted,false);
  assert.equal(f.calls.length,3);
  f.reader.clear();
});

test('a new question drops the old deadline and can use a zero delay of its own',async t=>{
  const {f,probe,probes,next,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true,probe_in_ms:100});
  setTranscript({...next,messages:[...next.messages,
    {id:48,conversation_id:11,sender_type:'customer',text:'Сегодня',created_at:'2026-12-12T12:00:01Z'}]});
  await probe(25,0,{changed:true});
  await probe(70,0);
  await advance(t,5);
  assert.equal(f.calls.length,3);
  assert.equal(probes.length,3);
  await probe(445,0,{waited:true,probe_in_ms:0});
  assert.equal(f.calls.length,4);
  await probe(25,0,{waited:true,probe_in_ms:0});
  assert.equal(f.calls.length,4);
  f.reader.clear();
});

for(const change of ['blur','session','close']){
  test('a stalled watch cannot request detail on a deadline after '+change,async t=>{
    let active=true;
    const {f,probe,probes}=await timedWatch(t,'2026-12-12T12:00:00Z',()=>active);
    await probe(450,700,{waited:true,probe_in_ms:100});
    await advance(t,25);
    const slow=probes.at(-1);
    if(change==='close')f.reader.clear();
    if(change==='blur')active=false;
    if(change==='session')f.session.generation++;
    await advance(t,75);
    assert.equal(slow.signal.aborted,true);
    assert.equal(f.calls.length,2);
    assert.equal(f.views.at(-1).state,change==='session'?'unavailable':'cleared');
    await advance(t,5000);
    assert.equal(probes.length,2);
  });
}

test('live watch immediately reads the authorized detail on wake and re-arms only after an actual wait',async t=>{
  const {f,probe,probes,next,setTranscript}=await timedWatch(t,'2026-12-12T12:00:00Z');
  await probe(450,700,{waited:true});
  assert.equal(probes.at(-1).awaitReady,true);
  assert.equal(probes.length,1);
  assert.equal(f.calls.length,2);
  // An immediate response cannot turn the bounded wait into a tight poll.
  await probe(25,0,{waited:true});
  await probe(450,0);
  assert.equal(f.calls.length,2);
  setTranscript({...next,current_source_id:47,ghost_audit:{...recent(11,true).ghost_audit,
    last_tourist_message_id:47,latest_message_id:47,draft:'Готово'}});
  await probe(450,340,{waited:true,ready:true});
  assert.equal(probes.at(-1).awaitReady,true);
  assert.equal(f.calls.length,3);
  assert.equal(f.views.at(-1).ghost.text,'Готово');
  await probe(900,0);
  assert.equal(probes.at(-1).awaitReady,false);
  f.reader.clear();
});

test('ending the six-second wait window still allows a late Ghost on the same input',async t=>{
  const {f,probe,probes,readyAfter}=await timedWatch(t,'2026-12-12T12:00:00Z');
  for(let i=0;i<8;i++){
    await probe(i===0?450:25,700,{waited:true});
    assert.equal(probes.at(-1).awaitReady,true);
  }
  assert.equal(Date.now()-startTime,6225);
  readyAfter(0);
  await probe(100,0);
  assert.equal(probes.at(-1).awaitReady,false);
  assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
  f.reader.clear();
});

test('only a fresh unanswered input can arm a bounded wait, including a new arrival in an old chat',async t=>{
  const {f,probe,probes,next,setTranscript}=await timedWatch(t,'2026-12-12T11:59:53Z');
  const ask=async(gap,expected,status)=>{
    await probe(gap,0,status);
    assert.equal(probes.at(-1).awaitReady,expected);
  };
  await ask(450,false);
  const fresh={...next,messages:[...next.messages,
    {id:48,conversation_id:11,sender_type:'customer',text:'Завтра',created_at:'2026-12-12T11:59:55Z'}]};
  setTranscript(fresh);
  await ask(450,false,{changed:true});
  await ask(70,true);
  setTranscript({...fresh,messages:[...fresh.messages,
    {id:49,conversation_id:11,sender_type:'customer',text:'Или позже',created_at:'2026-12-12T12:00:01Z'}]});
  await ask(450,false,{changed:true});
  await ask(70,true,{ready:true});
  // A withheld read has its own cooldown even if a candidate is still pending.
  await ask(450,false);
  f.reader.clear();
});

for (const stamp of ['12:00:00','12:00:01','11:59:58']) {
  test('live watch sees a 4.64 s draft before 5 s on opening, receipt '+stamp,async t=>{
    // The client may lag by one second or lead by one plus receipt truncation.
    const {f,probe,readyAfter}=await timedWatch(t,'2026-12-12T'+stamp+'Z');
    readyAfter(4640);
    await probe(450,80);
    for(let i=0;i<4;i++)await probe(370,80);
    for(let i=0;i<14;i++)await probe(80,80);
    assert.equal(f.calls.length,2);
    await probe(80,80);
    assert.equal(Date.now()-startTime,4730);
    assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
    await probe(900,80);
    assert.equal(f.calls.length,3);
    f.reader.clear();
  });
}

test('live watch uses the remaining short window when opening near the deadline',async t=>{
  const {f,probe}=await timedWatch(t,'2026-12-12T11:59:56Z');
  for(let i=0;i<17;i++)await probe(160,0);
  await probe(450,0);
  assert.equal(f.calls.length,2);
  f.reader.clear();
});

for (const stamp of ['2026-12-12T12:00:02Z','2026-12-12 12:00:00']) {
  test('live watch keeps the idle cadence on opening outside clock tolerance '+stamp,async t=>{
    const {f,probe}=await timedWatch(t,stamp);
    await probe(900,0);
    await probe(900,0);
    assert.equal(f.calls.length,2);
    f.reader.clear();
  });
}

test('live watch shortens probes for a newly detected question and sees a 4.64 s draft before 5 s',async t=>{
  const {f,probe,next,setTranscript,readyAfter}=await timedWatch(t);
  // The initial question is already five seconds old.
  for(let i=0;i<5;i++)await probe(450,0);
  setTranscript(next);
  await probe(450,0,{changed:true});
  const detected=Date.now();
  readyAfter(4640);
  await probe(450,80);
  for(let i=0;i<4;i++)await probe(370,80);
  for(let i=0;i<14;i++)await probe(80,80);
  assert.equal(f.calls.length,3);
  assert.equal(Date.now()-detected,4570);
  await probe(80,80);
  assert.equal(Date.now()-detected,4730);
  assert.equal(f.views.at(-1).ghost.text,'Проверю вылет');
  await probe(900,80);
  assert.equal(f.calls.length,4);
  f.reader.clear();
});

test('live watch leaves quiet gaps for slow replies and stops the shorter intervals by 4.8 s',async t=>{
  const {f,probe,next,setTranscript}=await timedWatch(t);
  setTranscript(next);
  await probe(450,400,{changed:true});
  const detected=Date.now();
  await probe(100,0);
  for(let i=0;i<4;i++)await probe(450,0);
  await probe(450,130);
  await probe(70,0);
  for(let i=0;i<14;i++)await probe(160,0);
  assert.equal(Date.now()-detected,4790);
  await probe(450,0);
  assert.equal(f.calls.length,3);
  f.reader.clear();
});

for(const state of ['withheld','offline','answered']) {
  test('live watch skips accelerated probes while '+state,async t=>{
    const {f,probe,next,setTranscript}=await timedWatch(t);
    setTranscript(next);
    await probe(450,0,{changed:true});
    for(let i=0;i<5;i++)await probe(450,0);
    if(state==='answered')setTranscript({...next,messages:[...next.messages,
      {id:48,conversation_id:11,sender_type:'manager',text:'Отправил'}]});
    await probe(160,80,state==='offline'?'offline':{changed:state==='answered',ready:state==='withheld'});
    await probe({offline:1800,answered:900,withheld:450}[state],0,{ready:state==='withheld'});
    assert.equal(f.calls.length,state==='offline'?3:4);
    f.reader.clear();
  });
}

test('live watch serializes reads, backs off after a network error and keeps watching an old question',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const deferred=delayed(), data=recent(), result=recent(11,true);
  data.messages[0].created_at=result.messages[0].created_at='2026-12-12T11:50:00Z';
  let probes=0, reads=0;
  const f=fixture({conversation:()=>++reads===1?data:result,watch:()=>{
    if(++probes===1)return deferred.promise;
    return {ok:true,changed:false,ready:true};
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,900);
  await advance(t,900);
  assert.equal(probes,1);
  deferred.reject(new Error('offline'));
  await advance(t,0);
  await advance(t,950);
  assert.equal(probes,1);
  await advance(t,1100);
  assert.equal(probes,2);
  assert.equal(f.views.at(-1).ghost.text,'Даты?');
  f.reader.clear();
});

test('a candidate withheld by the canonical read does not slow down detection of a newer message',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const first=recent(), newQuestion=recent();
  newQuestion.messages.push({id:47,conversation_id:11,sender_type:'customer',text:'Сегодня'});
  const reads=[first,first,newQuestion];
  let probes=0;
  const f=fixture({conversation:()=>reads.shift(),watch:()=>({ok:true,changed:++probes===3,ready:true})});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,500);
  assert.equal(f.calls.length,3);
  await advance(t,900);
  assert.equal(f.calls.length,3);
  assert.equal(probes,2);
  await advance(t,900);
  assert.equal(probes,3);
  assert.equal(f.messages.at(-1).id,47);
  assert.equal(f.calls.length,4);
  f.reader.clear();
});

test('live watch polls an empty conversation from zero, recovers from timeout and aborts a pending detail on close',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const stuck=delayed(), loading=delayed(), probes=[];
  let probeSignal, detailSignal;
  const reader=createManager3Reader({
    currentSession:()=>({actorId:7,generation:1,admitted:true}),
    readInbox:()=>list(11),readConversation:(_,signal)=>{
      if(!probes.length)return {...detail(11),messages:[]};
      detailSignal=signal;
      return loading.promise;
    },
    readGhostWatch:(input,signal)=>{
      probes.push(input);
      if(probes.length===1){probeSignal=signal;return stuck.promise;}
      return {ok:true,changed:true,ready:false};
    },present:view=>views.push(view)
  });
  const views=[];
  await reader.list('all');
  await reader.open(views.at(-1).rows[0]);
  await advance(t,900);
  await advance(t,3000);
  assert.equal(probeSignal.aborted,true);
  await advance(t,1800);
  assert.deepEqual(probes,[0,0].map(latest_message_id=>({conversation_id:11,latest_message_id})));
  assert.equal(detailSignal.aborted,false);
  reader.clear();
  assert.equal(detailSignal.aborted,true);
  loading.resolve(recent(11,true));
  stuck.resolve({ok:true,changed:true,ready:true});
  await advance(t,15000);
  assert.equal(views.at(-1).state,'cleared');
  assert.equal(probes.length,2);
});

for(const change of ['switch','session','background']) {
  test('live watch never applies a stale result after '+change,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    const deferred=delayed();
    let active=true,signal;
    const f=fixture({conversation:({conversation_id})=>recent(conversation_id),canWatch:()=>active,
      watch:({conversation_id},requestSignal)=>{
        // The second chat has its own immediate check, independent of the late first one.
        if(conversation_id===12)return {ok:true,changed:false,ready:false};
        signal=requestSignal;
        return deferred.promise;
      }});
    await f.reader.list('all');
    await f.reader.open(f.rows[0]);
    await advance(t,500);
    assert.ok(signal);
    if(change==='switch') {
      await f.reader.open(f.rows[1]);
      assert.equal(signal.aborted,true);
    }
    if(change==='session')f.session.generation++;
    if(change==='background')active=false;
    deferred.resolve({ok:true,changed:true,ready:true});
    await advance(t,0);
    assert.equal(f.calls.length,change==='switch'?3:2);
    assert.equal(f.views.at(-1).header?.id,change==='switch'?12:undefined);
    f.reader.clear();
  });
}

for (const late of [false,true]) {
  for (const [kind, tail, valid] of [
    ['typed text',{text:'Выбрана дата'},false],
    ['attachment',{text:'',attachments:[true]},false],
    ['button',{service_action:{type:'callback',label:'Выбрана дата'}},true],
    ['bot',{is_bot:true},true],
    ['button on bot message',{is_bot:true,service_action:{type:'callback',label:'Даты'}},true],
    ['ambiguous bot marker',{is_bot:'false'},false],
    ['bot started',{event_type:'bot_started'},true],
    ['callback marker',{event_type:'callback'},true],
    ['start',{event_type:'start'},true],
    ['spam',{event_type:'spam'},true]
  ]) {
    test('Ghost after a second customer event: '+kind+(late?' late':' on open'),async t=>{
      t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
      let reads=0;
      const f=fixture({conversation:()=>{
        const data=recent(11,++reads===1+Number(late));
        data.messages.splice(1,0,{id:45,conversation_id:11,sender_type:'customer',
          created_at:'2026-12-12T11:59:59Z',...tail});
        // Make the malformed flag arrive with the draft so a follow-up
        // actually starts on an initially unambiguous transcript.
        if (late && reads===1 && typeof tail.is_bot==='string') delete data.messages[1].is_bot;
        return freeze(data);
      }});
      await f.reader.list('all');
      assert.equal(await f.reader.open(f.rows[0]),true);
      if (late) await advance(t,1500);
      assert.equal(f.views.at(-1).state,'conversation');
      assert.equal(f.messages.length,3);
      assert.equal(f.messages[1].author,kind==='bot'?'bot':'customer');
      assert.equal(f.views.at(-1).ghost?.text,valid?'Даты?':undefined);
      await advance(t,16000);
      assert.equal(reads,late?2:1);
    });
  }
}

for (const [name,before,after,changed] of [
  ['customer becomes bot',{}, {is_bot:true},true],
  ['callback becomes customer',{event_type:'callback'}, {},true],
  ['same source but new author',{event_type:'callback'}, {is_bot:true},true],
  ['same source despite new marker',{event_type:'callback'}, {event_type:'start'},false],
  ['same customer',{}, {is_bot:false},false]
]) {
  test('late Ghost source: '+name,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    let reads=0;
    const f=fixture({conversation:()=>{
      const ready=++reads===2;
      const data=recent(11,ready);
      const flags=ready?after:before;
      data.messages.splice(1,0,{id:45,conversation_id:11,sender_type:'customer',
        text:'Июль',created_at:'2026-12-12T11:59:56Z',...flags});
      if (ready && !flags.is_bot && !flags.event_type) data.current_source_id=data.ghost_audit.last_tourist_message_id=45;
      return freeze(data);
    }});
    await f.reader.list('all');
    await f.reader.open(f.rows[0]);
    const original=f.views.at(-1);
    await advance(t,1500);
    const next=f.views.at(-1);
    assert.equal(next.messages,original.messages);
    assert.equal(next.ghost?.text,changed?undefined:'Даты?');
    assert.equal(next.ghost?.sourceIndex,changed?undefined:(after.event_type?0:1));
    assert.equal(next.changed,changed?true:undefined);
    await advance(t,9000);
    assert.equal(reads,2);
    f.reader.clear();
  });
}

test('a changed question stops pending checks even before Ghost is ready',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  let reads=0;
  const f=fixture({conversation:()=>{
    const data=recent();
    if (++reads>1) data.messages[0].is_bot=true;
    return freeze(data);
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  const original=f.views.at(-1);
  await advance(t,1500);
  await advance(t,16000);
  assert.equal(reads,2);
  assert.equal(f.views.at(-1).changed,true);
  assert.equal(f.views.at(-1).messages,original.messages);
  assert.ok(f.views.every(view=>!view.ghost));
  f.reader.clear();
});

test('late Ghost arrives on the open transcript, keeps its identity and expires',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  let ready=false;
  const f=fixture({conversation:()=>recent(11,ready)});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  const messages=f.messages;
  ready=true;
  await advance(t,1499);
  assert.equal(f.calls.length,2);
  await advance(t,1);
  assert.equal(f.views.at(-1).ghost?.text,'Даты?');
  assert.equal(f.messages,messages);
  assert.equal(messages[f.views.at(-1).ghost.sourceIndex].id,44);
  assert.deepEqual(f.calls[2],f.calls[1]);
  await advance(t,28500);
  assert.equal(f.views.at(-1).ghost,undefined);
  assert.equal(f.calls.length,3);
});

for (const [before, after] of [[false,true],[true,false],[true,true],[false,false]]) {
  test('late Ghost distinguishes a button from matching customer text: '+before+' to '+after,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    let ready=false;
    const f=fixture({conversation:()=>{
      const data=recent(11,ready);
      const callback=ready?after:before;
      const last=data.messages.at(-1);
      last.created_at='2026-12-12T11:59:59Z';
      last.service_action.label='Нажата кнопка «Нравится»';
      last.text=callback?'':last.service_action.label;
      if (!callback) delete last.service_action;
      if (ready && !callback) data.current_source_id=data.ghost_audit.last_tourist_message_id=last.id;
      return freeze(data);
    }});
    await f.reader.list('all');
    await f.reader.open(f.rows[0]);
    const messages=f.messages;
    ready=true;
    await advance(t,1500);
    const view=f.views.at(-1);
    assert.equal(view.messages,messages);
    assert.equal(view.ghost?.text,before===after?'Даты?':undefined);
    assert.equal(view.changed,before===after?undefined:true);
    assert.doesNotMatch(JSON.stringify(view),/RAW|PRIVATE/);
    await advance(t,10000);
    assert.equal(f.calls.length,3);
  });
}

test('already ready Ghost needs no follow-up',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const f=fixture({conversation:()=>recent(11,true)});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,1500);
  assert.equal(f.views.at(-1).ghost.text,'Даты?');
  assert.equal(f.calls.length,2);
});

test('list filtering and delayed Ghost use only the released conversation request',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const session={admitted:true,actorId:7,generation:1,binding:'b'.repeat(64),csrf:'demo'};
  const currentSession=()=>session;
  const calls=[],views=[];
  const transport=createManager3Transport({currentSession,async fetchImpl(url,init){
    const body=JSON.parse(init.body);
    calls.push([url,init.method,init.cache,body]);
    const data=body.action==='inbox'
      ? {...list(),conversations:[{...row(11),priority_reason:'task_due'}]}
      : recent(11,calls.length===6);
    return Response.json(data,{headers:{'Cache-Control':'no-store'}});
  }});
  const reader=createManager3Reader({...transport,currentSession,present:view=>views.push(view)});
  assert.equal(await reader.list('all'),true);
  const [selected]=views.at(-1).rows;
  assert.equal(selected.priority,'task_due');
  assert.equal(await reader.open(selected),true);
  for(const delay of [1500,2000,4000,8000]) await advance(t,delay);
  const request=body=>['/manager/manager3-read.php','POST','no-store',{...body,csrf:'demo'}];
  assert.deepEqual(calls,[request({action:'inbox'}),
    ...Array.from({length:5},()=>request({action:'conversation',conversation_id:11}))]);
  assert.equal(views.at(-1).ghost?.text,'Даты?');
  reader.clear();
});

test('bounded passive reads stop after four checks and never overlap',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const slow=delayed();
  let count=0;
  const f=fixture({conversation:()=>++count===2 ? slow.promise : recent()});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,1500);
  await advance(t,9000);
  assert.equal(count,2);
  slow.resolve(recent());
  await advance(t,0);
  for(const ms of [2000,4000,8000,60000]) await advance(t,ms);
  assert.equal(count,5);
  assert.equal(f.views.length,4);
});

test('an impossible UTC date cannot trigger a Ghost check on the next day',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:Date.UTC(2026,2,1,0,0,5)});
  const data=recent();
  const f=fixture({conversation:()=>data});
  await f.reader.list('all');
  for (const stamp of ['2026-02-29T00:00:00Z','2026-02-28T24:00:00Z','2026-03-01T00:00:00Z']) {
    data.messages[0].created_at=stamp;
    const before=f.calls.length;
    await f.reader.open(f.rows[0]);
    await advance(t,1500);
    assert.equal(f.calls.length-before,stamp==='2026-03-01T00:00:00Z'?2:1);
  }
  f.reader.clear();
});

test('no follow-up after an answer, stale or ambiguous clocks or a suspended timer',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const data=recent();
  const f=fixture({conversation:()=>data});
  await f.reader.list('all');
  for(const stamp of ['2026-12-12 12:00:00','2026-12-12T11:57:00Z','2026-12-12T12:01:00Z',null]){
    data.messages[0].created_at=stamp;
    await f.reader.open(f.rows[0]);
    await advance(t,2000);
  }
  data.messages[0].created_at='2026-12-12T12:00:00Z';
  data.messages.push({id:47,conversation_id:11,sender_type:'manager'});
  await f.reader.open(f.rows[0]);
  await advance(t,2000);
  data.messages.pop();
  await f.reader.open(f.rows[0]);
  await advance(t,130000);
  assert.equal(f.calls.length,7);
});

for(const outcome of ['newer','edit','author','time','attachment','name','earlier','logout','denied','wrong viewer','A-B-A','cleared','late failure']){
  test('late Ghost cannot cross context: '+outcome,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    const wait=delayed();
    let count=0;
    const f=fixture({conversation:({conversation_id:id})=>++count===2 ? wait.promise : recent(id)});
    await f.reader.list('all');
    await f.reader.open(f.rows[0]);
    await advance(t,1500);
    const data=recent(11,true);
    if(outcome==='newer') data.messages.push({id:47,conversation_id:11,sender_type:'customer',text:'Другая дата'});
    if(outcome==='edit') data.messages[0].text='Другая дата';
    if(outcome==='author') data.messages.at(-1).sender_type='system';
    if(outcome==='time') data.messages[0].created_at='2026-12-12T11:59:56Z';
    if(outcome==='attachment') data.messages[0].attachments=[true];
    if(outcome==='name') data.conversation.display_name='Другое имя';
    if(outcome==='earlier') data.history.has_more=false;
    if(outcome==='logout') f.session.binding='replaced';
    if(outcome==='wrong viewer') data.viewer_id=2;
    if(outcome==='cleared') f.reader.clear();
    if(outcome==='A-B-A'||outcome==='late failure'){
      await f.reader.open(f.rows[1]);
      await f.reader.open(f.rows[0]);
    }
    const active=f.views.at(-1);
    if(outcome==='denied'||outcome==='late failure') wait.reject(Error('private'));
    else wait.resolve(data);
    await advance(t,0);
    if(['denied','wrong viewer','logout'].includes(outcome)) assert.deepEqual(f.views.at(-1),{state:'unavailable'});
    else if(['newer','edit','author','time','attachment','name','earlier'].includes(outcome)) {
      assert.deepEqual(f.views.at(-1),{...active,changed:true});
      assert.equal(f.messages,active.messages);
    } else assert.equal(f.views.at(-1),active);
    assert.equal(f.views.at(-1).ghost,undefined);
    f.reader.clear();
    await advance(t,10000);
    assert.equal(count,['A-B-A','late failure'].includes(outcome)?4:2);
  });
}

test('a stalled Ghost check clears the private view and cannot resume after a manual retry',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const slow=delayed();
  let count=0;
  const f=fixture({conversation:()=>++count===2 ? slow.promise : recent()});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,1500);
  await advance(t,19999);
  assert.equal(f.views.at(-1).state,'conversation');
  await advance(t,1);
  assert.deepEqual(f.views.at(-1),{state:'unavailable'});
  assert.equal(count,2);
  assert.equal(await f.reader.list('all'),true);
  const fresh=f.views.at(-1);
  slow.resolve(recent(11,true));
  await advance(t,0);
  await advance(t,60000);
  assert.equal(f.views.at(-1),fresh);
  assert.equal(count,2);
});

test('a superseded read cannot time out its successor or expose a late failure',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const a=delayed(),b=delayed();
  const f=fixture({conversation:({conversation_id:id})=>id===11?a.promise:b.promise});
  await f.reader.list('all');
  const previous=f.reader.open(f.rows[0]);
  await advance(t,15000);
  const selected=f.reader.open(f.rows[1]);
  await advance(t,5000);
  assert.equal(f.views.at(-1).state,'loading-conversation');
  b.resolve(detail(12));
  assert.equal(await selected,true);
  const visible=f.views.at(-1);
  a.reject(new Error('late'));
  assert.equal(await previous,false);
  await advance(t,20000);
  assert.equal(f.views.at(-1),visible);
  assert.equal(visible.header.id,12);
  assert.equal(f.calls.length,3);
});

for (const state of ['ready','edited','wrong digest','no digest','wrong source','missing audit','extra fields']) {
  test('conditional Ghost follow-up, '+state,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    const currentSession=()=>({admitted:true,actorId:7,generation:1,binding:'b'.repeat(64),csrf:'demo'});
    const calls=[],views=[],header='X-Manager3-Transcript',digest='a'.repeat(64);
    const transport=createManager3Transport({currentSession,async fetchImpl(url,init){
      const headers={'Cache-Control':'no-store'};
      if(JSON.parse(init.body).action==='inbox') return Response.json(list(11),{headers});
      calls.push(init.headers[header]);
      headers[header]=digest;
      const data=recent(11,true);
      if(!init.headers[header]) return Response.json(recent(),{headers});
      if(state==='edited') {
        headers[header]='d'.repeat(64);
        data.messages[0].text='Другие даты';
        return Response.json(data,{headers});
      }
      if(state==='wrong digest') headers[header]='d'.repeat(64);
      if(state==='no digest') delete headers[header];
      const body={ok:true,viewer_id:7,same_transcript:true,current_source_id:44,ghost_audit:data.ghost_audit};
      if(state==='wrong source') body.current_source_id=42;
      if(state==='missing audit') delete body.ghost_audit;
      if(state==='extra fields') body.messages=[];
      return Response.json(body,{headers});
    }});
    const reader=createManager3Reader({...transport,currentSession,present:v=>views.push(v)});
    await reader.list('all');
    const [selected]=views.at(-1).rows;
    await reader.open(selected);
    const messages=views.at(-1).messages;
    await advance(t,1500);
    assert.deepEqual(calls,[undefined,digest]);
    const last=views.at(-1);
    assert.equal(last.ghost?.text,state==='ready'?'Даты?':undefined);
    if(['ready','edited','wrong source'].includes(state)){
      assert.equal(last.messages,messages);
      assert.equal(!!last.changed,state==='edited');
      await reader.open(selected);
      assert.equal(calls[2],undefined);
    } else assert.equal(last.state,'unavailable');
    assert.equal(JSON.stringify(views).includes(digest),false);
    reader.clear();
  });
}

test('catalog entries belong to this MAX transcript, never to the question or another contact', async () => {
  const hotel={conversation_id:11,tvid:'228',name:'Hotel <b>One</b>',created_at:'2026-12-20T04:20:00Z',token:'PRIVATE'};
  const max={...row(11),channel:'max'};
  const f=fixture({
    inbox:()=>({...list(),conversations:[max,row(12)]}),
    conversation:({conversation_id:id})=>({...detail(id),conversation:id===11?max:row(id),
      catalog_entries:[hotel,{...hotel,conversation_id:12},{...hotel,tvid:'max_228'},{...hotel,created_at:'bad'}]})
  });
  await f.reader.list('mine');
  await f.reader.open(f.rows[0]);
  assert.deepEqual(f.views.at(-1).catalogEntries,[{name:hotel.name,tvid:'228',createdAt:hotel.created_at}]);
  assert.equal(f.messages.length,3);
  assert.equal(f.views.at(-1).questionIndex,undefined);
  await f.reader.open(f.rows[1]);
  assert.equal(f.views.at(-1).catalogEntries,undefined);
  assert.doesNotMatch(JSON.stringify(f.views),/PRIVATE/);
});

test('five feeds join only a fresh contiguous prefix and never admit a self-search transcript',async()=>{
  let stale=false;
  const pages=[];
  const data=({feed,page=1})=>{
    pages.push([feed,page]);
    const watch=feed==='watch',start=page===1;
    const ids=watch?[]:start?Array.from({length:100},(_,i)=>i+1):[101];
    return {ok:true,viewer_id:7,ideas_page:page,ideas_pages:watch?1:2,ideas_total:watch?1:102,
      deferred_total:0,has_more:!watch&&start,ideas_revision:(start?'a':'b').repeat(64),
      ...(!start?{ideas_previous_revision:(stale?'d':'a').repeat(64)}:{}),
      feeds:{selected:feed,all:102,sale:101,urgent:1,review:4,watch:1},
      observations:watch||!start?[{id:102,channel:'telegram',at:'2027-01-01T10:00:00Z'}]:[],
      conversations:ids.map(i=>({...row(i),priority_reason:'recent',next_action:'reply',
        idea:{action:'reply',reason:'waiting',ghost:false},idea_lane:i===1?'both':'sale'}))};
  };
  const x=fixture({feeds:true,ideas:data});
  assert.equal(await x.reader.list('all',undefined,true),true);
  assert.equal(x.rows.length,100);
  let view;
  const refresh=(feed,page)=>x.reader.refreshIdeas(v=>{view=v},undefined,page,feed);
  assert.equal(await refresh('all',2),true);
  assert.equal(view.rows.length,102);
  assert.equal(view.rows[0],x.rows[0]);
  assert.equal(view.rows[101].ideaLane,'watch');
  assert.equal(view.pagination.feeds.all,102);
  stale=true;
  const accepted=view;
  assert.equal(await refresh('all',2),false);
  assert.equal(view,accepted);
  assert.equal(await refresh('watch',1),true);
  assert.deepEqual(pages,[['all',1],['all',1],['all',2],['all',1],['all',2],['watch',1]]);
  assert.equal(await x.reader.open(view.rows[0]),false);
  assert.equal(x.calls.length,0);
});
test('five feeds reject mismatched counts, hidden activity fields, duplicate or wrong-lane observations',async()=>{
  const base={ok:true,viewer_id:7,ideas_page:1,ideas_pages:1,ideas_total:1,deferred_total:0,has_more:false,
    conversations:[],feeds:{selected:'all',all:1,sale:0,urgent:0,review:0,watch:1},
    observations:[{id:99,channel:'max',at:'2027-01-01T12:00:00Z'}]};
  for(const diff of [{feeds:{...base.feeds,all:0}},{feeds:{...base.feeds,selected:'watch'}},
    {observations:[{...base.observations[0],preview:'PRIVATE'}]},
    {observations:[...base.observations,...base.observations],ideas_total:2,feeds:{...base.feeds,watch:2,all:2}},
    {observations:[{...base.observations[0],channel:'website'}]}]){
    const x=fixture({feeds:true,ideas:()=>({...base,...diff})});
    assert.equal(await x.reader.list('all',undefined,true),false);
    assert.deepEqual(x.rows,[]);
  }
});
