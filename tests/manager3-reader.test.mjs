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
    readInbox(input) {
      calls.push(['list', input]);
      return options.inbox ? options.inbox(input) : list(11, 12);
    },
    readConversation(input) {
      calls.push(['detail', input]);
      return options.conversation ? options.conversation(input) : freeze(detail(input.conversation_id));
    },
    present(view) {
      views.push(view);
      if (!['loading-conversation','conversation'].includes(view.state)) rows = view.rows || [];
      messages = view.messages || [];
    }
  });
  return {reader, session, calls, views, get rows(){return rows;}, get messages(){return messages;}};
}

test('inert until requested, fixed AnyTour reads only, no acknowledgement, joins or credentials', async () => {
  const f = fixture();
  assert.deepEqual(f.calls, []);
  assert.deepEqual(f.views, []);
  assert.deepEqual(Object.keys(f.reader), ['list','open','manager2Intent','clear']);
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

test('handoff is limited to the exact row on screen and carries only the conversation id', async () => {
  const next = delayed();
  const f = fixture({conversation:({conversation_id:id}) => id === 11 ? detail(id) : next.promise});
  await f.reader.list('all');
  const [a,b] = f.rows;
  const intent = f.reader.manager2Intent;
  assert.equal(intent(a), null);
  await f.reader.open(a);
  assert.deepEqual(intent(a), {conversation_id:11});
  assert.equal(intent({...a}), null);
  assert.equal(intent(b), null);
  const opening = f.reader.open(b);
  assert.equal(intent(a), null);
  assert.equal(intent(b), null);
  next.resolve(detail(12));
  await opening;
  assert.deepEqual(intent(b), {conversation_id:12});
  assert.equal(f.calls.length, 3);
  f.session.generation++;
  assert.equal(intent(b), null);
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
      assert.equal(f.reader.manager2Intent(previous), null);
      assert.deepEqual(f.reader.manager2Intent(selected), {conversation_id:11});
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

test('untrusted priority text or malformed overflow cannot become a recommendation', async () => {
  for (const bad of [{has_more:'false'}, {conversations:[{...row(7), priority_reason:'PRIVATE'}]}]) {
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

test('a Ghost ready at four seconds appears on the original selection by four seconds',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const f=fixture({conversation:()=>recent(11,Date.now()>=startTime+4000)});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  const messages=f.messages;
  for(const ms of [1500,2499]) await advance(t,ms);
  assert.equal(f.views.at(-1).ghost,undefined);
  await advance(t,1);
  assert.equal(f.views.at(-1).ghost?.text,'Даты?');
  assert.equal(f.messages,messages);
  await advance(t,12000);
  assert.equal(f.calls.length,4);
});

for (const phase of ['open','refresh','late']) {
  test('an audit expiring during '+phase+' gets one current read without exposing stale text',async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    const slow=delayed();
    let reads=0;
    const data=ready=>{
      const result=recent(11,ready);
      if(phase!=='late')result.messages[0].created_at='2026-12-12T10:59:59Z';
      return result;
    };
    const f=fixture({conversation:()=>{
      ++reads;
      if(reads===1 && phase!=='open')return data(false);
      if(reads===(phase==='open'?1:2))return slow.promise;
      return data(true);
    }});
    await f.reader.list('all');
    let loading=f.reader.open(f.rows[0]);
    if(phase!=='open'){
      await loading;
      if(phase==='refresh')loading=f.reader.open(f.rows[0]);
      else await advance(t,1500);
    }
    const stale=data(true);
    stale.ghost_audit.expires_at='2026-12-12 12:00:02';
    stale.ghost_audit.draft='Устарело';
    await advance(t,2000);
    slow.resolve(stale);
    await loading;
    await new Promise(resolve=>setImmediate(resolve));
    const messages=f.messages;
    await advance(t,0);
    assert.equal(f.views.at(-1).ghost?.text,'Даты?');
    assert.ok(f.views.every(view=>view.ghost?.text!=='Устарело'));
    assert.equal(f.messages,messages);
    await advance(t,60000);
    assert.equal(reads,phase==='open'?2:3);
    assert.equal(f.views.at(-1).ghost,undefined);
    f.reader.clear();
  });
}

for(const outcome of ['missing','stale','foreign','invalid time','empty recheck','changed','logout']){
  test('expiry check stops on '+outcome,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    const slow=delayed();
    let reads=0;
    const data=recent(11,outcome!=='missing');
    data.messages[0].created_at=outcome==='invalid time' ? null : '2026-12-12T10:59:59Z';
    if(data.ghost_audit){
      data.ghost_audit.expires_at=outcome==='stale'?'2026-12-12 11:59:59':'2026-12-12 12:00:01';
      if(outcome==='foreign')data.ghost_audit.viewer_id=12;
    }
    const f=fixture({conversation:()=>{
      if(++reads===1)return slow.promise;
      const next=recent(11,outcome!=='empty recheck');
      next.messages[0].created_at=data.messages[0].created_at;
      if(outcome==='changed')next.messages[0].text='Изменилось';
      return next;
    }});
    await f.reader.list('all');
    const loading=f.reader.open(f.rows[0]);
    await advance(t,1500);
    slow.resolve(data);
    await loading;
    if(outcome==='logout')f.session.admitted=false;
    for(const delay of [0,1500,2500,1500,10000])await advance(t,delay);
    assert.equal(reads,['empty recheck','changed'].includes(outcome)?2:1);
    assert.ok(f.views.every(view=>!view.ghost));
    if(outcome==='changed')assert.equal(f.views.at(-1).changed,true);
    if(outcome==='logout')assert.equal(f.views.at(-1).state,'unavailable');
    f.reader.clear();
  });
}

for (const lastRead of [2,5]) {
  test('expiry cannot loop or exceed four follow-ups, read '+lastRead,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    let reads=0;
    const f=fixture({conversation:()=>{
      ++reads;
      if(lastRead===5 && reads<5)return recent();
      const data=recent(11,true);
      const nextSecond=Math.floor(Date.now()/1000)*1000+1000;
      data.ghost_audit.expires_at=new Date(nextSecond).toISOString().slice(0,19).replace('T',' ');
      return new Promise(resolve=>setTimeout(()=>resolve(data),1000));
    }});
    await f.reader.list('all');
    const pending=f.reader.open(f.rows[0]);
    if(lastRead===2)await advance(t,1000);
    await pending;
    for(const ms of lastRead===2?[0]:[1500,2500,1500,10000])await advance(t,ms);
    await advance(t,1000);
    await advance(t,10000);
    assert.equal(reads,lastRead);
    assert.ok(f.views.every(view=>!view.ghost));
    f.reader.clear();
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
  for(const delay of [1500,2500,1500,10000]) await advance(t,delay);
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
  for(const ms of [2500,1500,10000,60000]) await advance(t,ms);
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

test('editor groups unanswered customer turns without retargeting Ghost or reviving previous topics',async()=>{
  const data=detail(11);
  data.messages.push(...[
    {text:'Перенесём на пятницу'}, {event_type:'start'}, {event_type:'spam'},
    {is_bot:true}, {sender_type:'system'}, {attachments:[{}]}, {text:'Когда прилёт?'},
    {service_action:{type:'callback',label:'Кнопка'}}
  ].map((turn,i)=>({id:47+i,conversation_id:11,sender_type:'customer',...turn})));
  data.current_source_id=53;
  data.ghost_audit={viewer_id:7,conversation_id:11,latest_message_id:54,last_tourist_message_id:53,
    state:'ready',draft:'Уточню прилёт',expires_at:'2099-12-12 12:30:00'};
  const f=fixture({conversation:()=>freeze(data)});
  await f.reader.list('all');
  assert.equal(await f.reader.open(f.rows[0]),true);
  const view=f.views.at(-1);
  assert.equal(view.messages[view.ghost.sourceIndex].id,53);
  assert.deepEqual(view.earlierQuestions.map(index=>view.messages[index].id),[47,52]);
});

test('late Ghost cannot cross a reclassified earlier turn with identical text',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  let reads=0;
  const f=fixture({conversation:()=>{
    const later=++reads>1;
    const data=recent(11,later);
    data.messages.unshift({...data.messages[0],id:43,event_type:later?'start':'message'});
    return data;
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  assert.deepEqual(f.views.at(-1).earlierQuestions,[0]);
  await advance(t,1500);
  assert.equal(f.views.at(-1).changed,true);
  assert.equal(f.views.at(-1).ghost,undefined);
  f.reader.clear();
});

test('inbox accepts an internal message ID for replies and due tasks, without exposing provider identifiers',async()=>{
  for(const [action,id,accepted] of [['reply','52',true],['task',7,true],['reply',undefined,true],
    ['assign',52,false],['review',52,false],['reply',-1,false],['reply','7x',false],['reply',Number.MAX_SAFE_INTEGER+1,false]]){
    const f=fixture({inbox:()=>freeze({...list(),conversations:[{...row(11),next_action:action,
      latest_message_id:id,external_message_id:'PRIVATE'}]})});
    assert.equal(await f.reader.list('all'),accepted);
    if(accepted)assert.equal(f.rows[0].latest,id===undefined?undefined:Number(id));
    else assert.deepEqual(f.rows,[]);
    assert.doesNotMatch(JSON.stringify(f.views),/PRIVATE/);
  }
});

test('a due task can carry a pending customer question but not an unbound button label',async()=>{
  const task={next_action:'task',task_due_at:'2026-10-19T07:10:00Z',latest_message_id:5,task_question:'Когда вылет?'};
  for(const [patch,ok] of [[{},true],[{task_question:undefined,latest_message_id:undefined},true],
    [{task_due_at:'2026-10-32T07:10:00Z'},false],[{task_due_at:undefined},false],
    [{next_action:'reply'},false],[{latest_message_id:undefined},false],[{task_question:' '},false],
    [{task_question:'я'.repeat(241)},false],[{reply_context:'Другой вопрос'},false]]){
    const f=fixture({inbox:()=>freeze({...list(),conversations:[{...row(11),...task,...patch}]})});
    assert.equal(await f.reader.list('all'),ok);
    if(ok){
      assert.equal(f.rows[0].due,Date.parse(task.task_due_at));
      assert.equal(f.rows[0].question,({...task,...patch}).task_question);
    } else assert.deepEqual(f.rows,[]);
  }
});
