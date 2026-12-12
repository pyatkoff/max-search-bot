import test from 'node:test';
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
      {id:44,author:'customer',text:'<b>Тест 11</b>',attachment:false,createdAt:'2026-12-12 12:00:00'},
      {id:45,author:'manager',text:'',attachment:true,createdAt:'2026-12-12T10:00:00Z'},
      {id:46,author:'customer',text:'Выбрана дата',attachment:false,createdAt:''}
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
      text:'Проверить даты?', expiresAt:Date.UTC(2099,11,12,12,30)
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
  assert.deepEqual(f.calls[2],f.calls[1]);
  await advance(t,28500);
  assert.equal(f.views.at(-1).ghost,undefined);
  assert.equal(f.calls.length,3);
});

test('already ready Ghost needs no follow-up',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const f=fixture({conversation:()=>recent(11,true)});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,1500);
  assert.equal(f.views.at(-1).ghost.text,'Даты?');
  assert.equal(f.calls.length,2);
});

const miss = {ok:true,viewer_id:7,conversation_id:11,ghost_audit:null};

test('slow transcript reads spread probes without shortening the last chance for Ghost',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const starts=[];
  const f=fixture({conversation:input=>{
    const at=Date.now()-startTime;
    starts.push([at,!!input.check_ghost]);
    const data=input.check_ghost ? miss : recent(11,at>=16000);
    return new Promise(resolve=>setTimeout(()=>resolve(data),400));
  }});
  await f.reader.list('all');
  const open=f.reader.open(f.rows[0]);
  await advance(t,400);
  await open;
  const expected=[[0,false],[1900,false],[4300,false],[6500,true],[8700,false],
    [10800,true],[12900,true],[15000,true],[17100,false]];
  for(const [at] of expected.slice(1)){
    await advance(t,at-(Date.now()-startTime)-1);
    assert.ok(starts.at(-1)[0]<at);
    await advance(t,1);
    assert.equal(starts.at(-1)[0],at);
    await advance(t,400);
  }
  assert.equal(f.views.at(-1).ghost?.text,'Даты?');
  await advance(t,60000);
  assert.deepEqual(starts,expected);
});

test('a stalled transcript does not cause immediate probes or postpone the next full check',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const slow=delayed(), starts=[];
  const f=fixture({conversation:input=>{
    starts.push(Date.now()-startTime);
    return starts.length===3 ? slow.promise : input.check_ghost ? miss : recent();
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  for(const ms of [1500,2000,9000])await advance(t,ms);
  slow.resolve(recent());
  await advance(t,0);
  await advance(t,1499);
  assert.deepEqual(starts,[0,1500,3500]);
  await advance(t,1);
  await advance(t,2500);
  assert.deepEqual(starts,[0,1500,3500,14000,16500]);
});

test('a backward clock adjustment cannot repeat a compact check',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const pending=delayed(), reads=[];
  const f=fixture({conversation:input=>{
    reads.push(!!input.check_ghost);
    return reads.length===4 ? pending.promise : input.check_ghost ? miss : recent();
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  for(const ms of [1500,2000,2000])await advance(t,ms);
  t.mock.timers.setTime(startTime+5000);
  pending.resolve(miss);
  await advance(t,0);
  await advance(t,500);
  assert.deepEqual(reads,[false,false,false,true]);
  await advance(t,2000);
  assert.deepEqual(reads,[false,false,false,true,false]);
});

test('bounded passive reads interleave four small probes without overlapping or adding history reads',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const slow=delayed(), reads=[];
  const f=fixture({conversation:input=>{
    reads.push(input.check_ghost===true?'probe':'full');
    return reads.length===2 ? slow.promise : input.check_ghost ? miss : recent();
  }});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  await advance(t,1500);
  await advance(t,9000);
  assert.equal(reads.length,2);
  slow.resolve(recent());
  await advance(t,0);
  for(let n=0;n<7;n++)await advance(t,2000);
  await advance(t,60000);
  assert.deepEqual(reads,['full','full','full','probe','full','probe','probe','probe','full']);
  assert.equal(f.views.length,4);
});

test('a slow compact check does not push the regular check beyond the question lifetime',async t=>{
  t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
  const slow=delayed(), data=recent();
  data.messages[0].created_at='2026-12-12T11:58:08Z';
  const f=fixture({conversation:input=>input.check_ghost ? slow.promise : data});
  await f.reader.list('all');
  await f.reader.open(f.rows[0]);
  for(const ms of [1500,2000,2000,1000])await advance(t,ms);
  slow.resolve(miss);
  await advance(t,0);
  assert.equal(f.calls.length,5);
  await advance(t,1000);
  assert.equal(f.calls.length,6);
  assert.equal(f.calls.at(-1)[1].check_ghost,undefined);
});

for(const variant of ['ready','edit','wrong chat','wrong viewer','extra field','revoked']){
  test('compact Ghost check: '+variant,async t=>{
    t.mock.timers.enable({apis:['Date','setTimeout'],now:startTime});
    const wait=delayed();
    const f=fixture({conversation:input=>input.check_ghost ? wait.promise : recent()});
    await f.reader.list('all');
    await f.reader.open(f.rows[0]);
    const messages=f.messages;
    for(const ms of [1500,2000,2000])await advance(t,ms);
    const changed=recent(11,true);
    changed.messages[0].text='Изменённый вопрос';
    if(variant==='revoked')f.session.binding='new';
    wait.resolve({'ready':recent(11,true),'edit':changed,'wrong chat':{...miss,conversation_id:12},
      'wrong viewer':{...miss,viewer_id:9},'extra field':{...miss,draft:'private'},'revoked':miss}[variant]);
    await advance(t,0);
    const view=f.views.at(-1);
    if(variant==='ready'){
      assert.equal(view.ghost?.text,'Даты?');
      assert.equal(view.messages,messages);
    }else if(variant==='edit'){
      assert.equal(view.changed,true);
      assert.equal(view.ghost,undefined);
    }else assert.deepEqual(view,{state:'unavailable'});
    await advance(t,10000);
    assert.equal(f.calls.length,5);
  });
}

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

for(const outcome of ['newer','edit','logout','denied','wrong viewer','A-B-A','cleared','late failure']){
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
    else if(outcome==='newer'||outcome==='edit') {
      assert.deepEqual(f.views.at(-1),{...active,changed:true});
      assert.equal(f.messages,active.messages);
    } else assert.equal(f.views.at(-1),active);
    assert.equal(f.views.at(-1).ghost,undefined);
    f.reader.clear();
    await advance(t,10000);
    assert.equal(count,['A-B-A','late failure'].includes(outcome)?4:2);
  });
}
