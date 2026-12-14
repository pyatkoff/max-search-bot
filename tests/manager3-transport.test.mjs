import test from 'node:test';
import assert from 'node:assert/strict';
import {createManager3Transport,connectManager3} from '../manager3/manager3-transport.mjs';
import {boundedManagerRead,createManager3Reader,selectedIdeaAnswer} from '../manager3/manager3-reader.mjs';

const inbox = {queue:'all', project_key:'anytour'};
const selection = {conversation_id:101, before_id:0, open_unread:false};
const row = {id:101, project_key:'anytour', channel:'telegram', display_name:'Тест'};
const page = {ok:true, viewer_id:7, conversations:[row], has_more:false};
const detail = {ok:true, viewer_id:7, conversation:row, history:{mode:'latest', has_more:true}, messages:[]};
const headers = {'Cache-Control':'private, No-Store', 'Content-Type':'application/json; charset=utf-8'};
const session = () => ({actorId:7, generation:0, admitted:true, csrf:'b'.repeat(48), binding:'a'.repeat(64)});
const response = (data = page) => new Response(JSON.stringify(data), {headers});
const denied = async promise => assert.rejects(promise, error => {
  assert.equal(error.message, 'manager3_read_unavailable');
  assert.equal(error.cause, undefined);
  assert.deepEqual(Object.keys(error), []);
  return true;
});

test('private attachment bound to the conversation and still-current login after blob decoding',async()=>{
  const input={conversation_id:101,message_id:22,attachment:0,revision:'9'.repeat(64)};
  const signal=new AbortController().signal;
  const bytes=(type='image/png',cache='no-store')=>new Response('raw',{headers:{
    'Content-Type':type,'Cache-Control':cache,'Content-Length':'3','X-Content-Type-Options':'nosniff'}});
  const f=fixture(()=>bytes());
  assert.equal(await (await f.transport.readAttachment(input,signal)).text(),'raw');
  assert.deepEqual(JSON.parse(f.requests[0][1].body),{action:'attachment',...input,csrf:f.current.csrf});
  await denied(f.transport.readAttachment({...input,url:'https://example.test'},signal));
  assert.equal(f.requests.length,1);
  for (const invalid of [bytes('text/html'),bytes('image/svg+xml'),bytes('image/png','public'),response()]) {
    await denied(fixture(()=>invalid).transport.readAttachment(input,signal));
  }
  let deniedCount=0;
  const statusTransport=status=>createManager3Transport({currentSession:session,onDenied:()=>deniedCount++,
    fetchImpl:()=>new Response('',{status})});
  await denied(statusTransport(404).readAttachment(input,signal));
  assert.deepEqual(await statusTransport(413).readAttachment(input,signal),{tooLarge:true});
  assert.equal(deniedCount,0);
  await denied(statusTransport(403).readAttachment(input,signal));
  assert.equal(deniedCount,1);
  const changed=fixture(()=>{
    const r=bytes();
    const read=r.blob.bind(r);
    r.blob=async()=>{const blob=await read();changed.current.generation++;return blob};
    return r;
  });
  await denied(changed.transport.readAttachment(input,signal));
});

function fixture(reply = () => response()) {
  const current = session(), requests = [];
  const currentSession = () => current;
  const transport = createManager3Transport({currentSession, fetchImpl(url, options) {
    requests.push([url, options]);
    return reply(requests.length);
  }});
  return {current, currentSession, requests, transport};
}

test('passive until explicit reader actions, two exact same-origin requests with no viewer or routing input', async () => {
  const f = fixture(n => response(n === 1 ? page : detail));
  let view;
  const reader = createManager3Reader({...f.transport, currentSession:f.currentSession, present:value => view = value});
  assert.deepEqual(Object.keys(f.transport), ['readInbox','readConversation','readAttachment','readIdeaAnswer']);
  assert.deepEqual(f.requests, []);
  assert.equal(await reader.list('all'), true);
  assert.equal(await reader.open(view.rows[0]), true);
  assert.equal(view.state, 'conversation');
  assert.equal(view.hasEarlier, true);
  const {csrf, binding} = f.current;
  const signals=f.requests.map(([,options])=>options.signal);
  assert.ok(signals.every(signal=>signal instanceof AbortSignal));
  assert.equal(signals[0].aborted,true);
  assert.equal(signals[1].aborted,false);
  assert.deepEqual(f.requests, [
    {action:'inbox', csrf}, {action:'conversation', conversation_id:101, csrf}
  ].map((body,i) => ['/manager/manager3-read.php', {
    signal:signals[i],
    method:'POST', mode:'same-origin', credentials:'same-origin', redirect:'error', cache:'no-store',
    headers:{'Content-Type':'application/json', 'X-Manager3-Read':'1', 'X-Manager3-Binding':binding},
    body:JSON.stringify(body)
  }]));
  assert.doesNotMatch(JSON.stringify(view), new RegExp(csrf+'|'+binding));
});

test('reject unsupported reader arguments before I/O, including caller-supplied identity and mutations', async () => {
  const {transport, requests} = fixture();
  for (const input of [undefined, null, {}, Object.create(inbox), {queue:'all'}, {...inbox, queue:'mine'},
    {...inbox, queue:'waiting'}, {...inbox, project_key:'another'}, {...inbox, actorId:1}, {...inbox, binding:'x'},
    {...inbox, action:'send'}, {...inbox, csrf:'x'}, {...inbox, url:'/other'}]) {
    await denied(transport.readInbox(input));
  }
  for (const input of [null, {conversation_id:101}, {...selection, before_id:1}, {...selection, open_unread:true},
    {...selection, acknowledge:true}, {...selection, viewer_id:7}, {...selection, project_key:'anytour'},
    ...[0, -1, 1.5, '101', Number.MAX_SAFE_INTEGER+1, NaN].map(conversation_id => ({...selection, conversation_id}))]) {
    await denied(transport.readConversation(input));
  }
  assert.deepEqual(requests, []);
});

test('missing or invalid local admission never starts a fetch', async () => {
  for (const fields of [{actorId:'7'}, {actorId:0}, {actorId:1.2}, {actorId:2**53}, {generation:-1},
    {generation:null}, {admitted:1}, {csrf:''}, {csrf:' '}, {csrf:null}, {binding:undefined},
    {binding:'A'.repeat(64)}, {binding:'g'.repeat(64)}, {binding:'a'.repeat(63)}, {binding:'a'.repeat(65)}]) {
    const f = fixture();
    Object.assign(f.current, fields);
    await denied(f.transport.readInbox(inbox));
    assert.deepEqual(f.requests, []);
  }
});

test('HTTP denial, redirects, missing no-store or wrong MIME type prevent even JSON decoding', async () => {
  for (const changes of [{ok:false}, {redirected:true}, {headers:new Headers()},
    ...['private', 'x-no-store', 'no-store=1', 'ext="x, no-store, y"'].map(value =>
      ({headers:new Headers({...headers, 'Cache-Control':value})})),
    ...['text/html', 'application/jsonp', 'application/json, text/html'].map(value =>
      ({headers:new Headers({...headers, 'Content-Type':value})}))]) {
    let decoded = false;
    const f = fixture(() => ({ok:true, redirected:false, headers:new Headers(headers),
      json() { decoded = true; return page; }, ...changes}));
    await denied(f.transport.readInbox(inbox));
    assert.equal(decoded, false);
    assert.equal(f.requests.length, 1);
  }
});

test('network, session, decoding and viewer failures expose no cause, response or credentials and never retry', async () => {
  const fail = () => { throw new Error(JSON.stringify(session())); };
  await denied(createManager3Transport({currentSession:fail, fetchImpl:fail}).readInbox(inbox));
  for (const reply of [fail, () => new Response('PRIVATE', {headers}), () => response(null),
    ...[{ok:false, error:'PRIVATE'}, {ok:1}, {viewer_id:undefined}, {viewer_id:'7'}, {viewer_id:8}]
      .map(patch => () => response({...page,...patch}))]) {
    const f = fixture(reply);
    await denied(f.transport.readInbox(inbox));
    assert.equal(f.requests.length, 1);
  }
});

test('a changed session blocks decoding and also invalidates an in-flight body, including same-actor re-login', async () => {
  for (const phase of ['headers','body']) {
    for (const change of [{actorId:8}, {generation:1}, {admitted:false}, {csrf:'c'.repeat(48)}, {binding:'d'.repeat(64)}]) {
      let decoded = false;
      const f = fixture(async () => {
        if (phase === 'headers') Object.assign(f.current, change);
        return {ok:true, redirected:false, headers:new Headers(headers), async json() {
          decoded = true;
          Object.assign(f.current, change);
          return detail;
        }};
      });
      await denied(f.transport.readConversation(selection));
      assert.equal(decoded, phase === 'body');
      assert.equal(f.requests.length, 1);
    }
  }
});

test('a delayed body from a previous login cannot replace or clear the new conversation', async () => {
  let start, finish;
  const started = new Promise(resolve => start = resolve);
  const pending = new Promise(resolve => finish = resolve);
  const f = fixture(n => {
    if (n === 2) return {ok:true, redirected:false, headers:new Headers(headers), json() {
      start();
      return pending;
    }};
    return response(n === 4 ? detail : page);
  });
  const views = [];
  const reader = createManager3Reader({...f.transport, currentSession:f.currentSession, present:value => views.push(value)});
  assert.equal(await reader.list('all'), true);
  const previous = reader.open(views.at(-1).rows[0]);
  await started;
  reader.clear();
  f.current.generation++;
  f.current.binding = 'e'.repeat(64);
  assert.equal(await reader.list('all'), true);
  assert.equal(await reader.open(views.at(-1).rows[0]), true);
  const visible = views.at(-1);
  assert.equal(visible.state, 'conversation');
  finish({...detail, conversation:{...row, display_name:'PRIVATE'}});
  assert.equal(await previous, false);
  assert.equal(views.at(-1), visible);
  assert.doesNotMatch(JSON.stringify(views), /PRIVATE/);
  assert.equal(f.requests.length, 4);
  assert.equal(f.requests[3][1].headers['X-Manager3-Binding'], f.current.binding);
});

test('admission keeps the binding in memory only and never silently renews it',async()=>{
  const {actorId,csrf,binding}=session();
  const controller=new AbortController();
  const calls=[];
  const source=await connectManager3({signal:controller.signal,fetchImpl:async(url,options)=>{
    calls.push([url,options]);
    return response({ok:true,actorId,csrf,binding});
  }});
  const [[url,options]]=calls;
  assert.equal(url,'/manager/manager3-read.php');
  assert.deepEqual(JSON.parse(options.body),{action:'session'});
  assert.deepEqual(options.headers,{'Content-Type':'application/json','X-Manager3-Read':'1'});
  assert.deepEqual([options.method,options.mode,options.credentials,options.redirect,options.cache],
    ['POST','same-origin','same-origin','error','no-store']);
  assert.equal(source.currentSession().actorId,actorId);
  controller.abort();
  assert.equal(source.currentSession(),null);
  await denied(source.readInbox(inbox));
  assert.equal(calls.length,1);
});

test('reject malformed, non-private or superseded admission before using any data',async()=>{
  const {actorId,csrf,binding}=session();
  const data={ok:true,actorId,csrf,binding};
  for(const invalid of [{actorId:0},{csrf:''},{ok:false},{binding:'bad'},{conversations:[]},{generation:0}]) {
    await denied(connectManager3({signal:new AbortController().signal,fetchImpl:()=>response({...data,...invalid})}));
  }
  await denied(connectManager3({signal:new AbortController().signal,fetchImpl:()=>new Response(JSON.stringify(data))}));
  for(const when of ['before','headers','body']){
    const c=new AbortController();
    let sent=false,decoded=false;
    if(when==='before')c.abort();
    await denied(connectManager3({signal:c.signal,fetchImpl:()=>{
      sent=true;
      const r=response(data);
      if(when==='headers')c.abort();
      r.json=async()=>{decoded=true;c.abort();return data};
      return r;
    }}));
    assert.equal(sent,when!=='before');
    assert.equal(decoded,when==='body');
  }
});

test('closing the panel aborts the pending read and ignores a transport that still completes',async()=>{
  let finish,view;
  const f=fixture(n=>n===2 ? new Promise(resolve=>finish=resolve) : response());
  const reader=createManager3Reader({...f.transport,currentSession:f.currentSession,present:value=>view=value});
  await reader.list('all');
  const pending=reader.open(view.rows[0]);
  const signal=f.requests[1][1].signal;
  reader.clear();
  assert.equal(signal.aborted,true);
  await reader.list('all');
  const fresh=view;
  finish(response(detail));
  assert.equal(await pending,false);
  assert.equal(view,fresh);
  assert.equal(f.requests[2][1].signal.aborted,false);
});

for (const action of ['inbox','conversation']) {
  for (const phase of ['headers','body']) {
    test('bounded '+action+' waits for '+phase+' and discards late completion',async t=>{
      t.mock.timers.enable({apis:['setTimeout']});
      let release,view;
      const slow=new Promise(resolve=>release=resolve);
      const target=action==='inbox'?1:2;
      const f=fixture(n=>{
        if (n!==target) return response();
        if (phase==='headers') return slow;
        const r=response();
        r.json=()=>slow;
        return r;
      });
      const reader=createManager3Reader({...f.transport,currentSession:f.currentSession,present:v=>view=v});
      if (action==='conversation') await reader.list('all');
      const pending=action==='inbox'?reader.list('all'):reader.open(view.rows[0]);
      const signal=f.requests.at(-1)[1].signal;
      await new Promise(resolve=>setImmediate(resolve));
      t.mock.timers.tick(19999);
      assert.equal(signal.aborted,false);
      assert.equal(view.state,'loading-'+action);
      t.mock.timers.tick(1);
      await new Promise(resolve=>setImmediate(resolve));
      assert.equal(signal.aborted,true);
      assert.deepEqual(view,{state:'unavailable'});
      assert.equal(await pending,false);
      assert.equal(f.requests.length,target);
      assert.equal(await reader.list('all'),true);
      const fresh=view;
      const data=action==='inbox'?page:detail;
      release(phase==='headers'?response(data):data);
      await new Promise(resolve=>setImmediate(resolve));
      assert.equal(view,fresh);
      assert.equal(f.requests.length,target+1);
    });
  }
}

test('a read completed just before its deadline leaves the selection usable',async t=>{
  t.mock.timers.enable({apis:['setTimeout']});
  let release,view;
  const f=fixture(n=>n===1?response():new Promise(resolve=>release=resolve));
  const reader=createManager3Reader({...f.transport,currentSession:f.currentSession,present:v=>view=v});
  await reader.list('all');
  const selected=view.rows[0],pending=reader.open(selected);
  t.mock.timers.tick(19999);
  release(response(detail));
  assert.equal(await pending,true);
  t.mock.timers.tick(21000);
  assert.equal(f.requests.at(-1)[1].signal.aborted,false);
  assert.equal(view.state,'conversation');
  assert.equal(reader.manager2Intent(selected).conversation_id,101);
});

for (const elapsed of [19999,20000,20001]) {
  test('body decoded before the queued timeout callback at '+elapsed+' ms',async t=>{
    // The clock advances during decoding, without running the timer task.
    t.mock.timers.enable({apis:['setTimeout']});
    let now=100;
    t.mock.method(performance,'now',()=>now);
    const views=[];
    const f=fixture(n=>{
      const res=response();
      if(n===2) res.json=async()=>{now+=elapsed;return detail;};
      return res;
    });
    const reader=createManager3Reader({...f.transport,currentSession:f.currentSession,present:v=>views.push(v)});
    await reader.list('all');
    const admitted=elapsed<20000;
    assert.equal(await reader.open(views.at(-1).rows[0]),admitted);
    t.mock.timers.tick(21000);
    assert.equal(f.requests[1][1].signal.aborted,!admitted);
    assert.equal(views.at(-1).state,admitted?'conversation':'unavailable');
    assert.equal(views.some(v=>v.state==='conversation'),admitted);
    assert.equal(f.requests.length,2);
    assert.equal(await reader.list('all'),true);
    assert.equal(f.requests.length,3);
    reader.clear();
  });
}

test('cancellation wins after resolution but before returning the decoded result',async()=>{
  const controller=new AbortController();
  const pending=boundedManagerRead(controller,()=>{
    queueMicrotask(()=>queueMicrotask(()=>controller.abort()));
    return detail;
  });
  await denied(pending);
});

test('Ideas reads only the chosen answer and rejects stale or unrelated suggestions',async()=>{
  const row={id:101,latest:2,freshQuestion:true,channel:'telegram',preview:'Когда вылет?'};
  const fields={conversation_id:101,message_id:2};
  const ghost={viewer_id:7,conversation_id:101,state:'ready',latest_message_id:2,last_tourist_message_id:2,
    expires_at:new Date(Date.now()+60000).toISOString().slice(0,19).replace('T',' '),draft:'Вам удобно утром?'};
  const payload={ok:true,viewer_id:7,...fields,channel:row.channel,question:row.preview,ghost_audit:ghost};
  const signal=new AbortController().signal;
  const f=fixture(()=>response(payload));
  const result=await f.transport.readIdeaAnswer(fields,signal);
  assert.equal(selectedIdeaAnswer(result,row).text,ghost.draft);
  assert.deepEqual(JSON.parse(f.requests[0][1].body),{action:'idea_answer',...fields,csrf:f.current.csrf});
  for(const delta of [{channel:'max'},{preview:'Уже выбрали'},{id:102},{latest:3},{freshQuestion:false}]){
    assert.equal(selectedIdeaAnswer(result,{...row,...delta}),null);
  }
  for(const delta of [{latest_message_id:5},{last_tourist_message_id:3},{viewer_id:8},{expires_at:'2000-01-01 00:00:00'}]){
    assert.equal(selectedIdeaAnswer({...result,ghost_audit:{...ghost,...delta}},row),null);
  }
  for(const delta of [{messages:[]},{conversation_id:102},{viewer_id:8},{message_id:4}]){
    await denied(fixture(()=>response({...payload,...delta})).transport.readIdeaAnswer(fields,signal));
  }
  await denied(f.transport.readIdeaAnswer({...fields,manager_id:2},signal));
  assert.equal(f.requests.length,1);
});
