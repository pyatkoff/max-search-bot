import test from 'node:test';
import assert from 'node:assert/strict';
import {createManager3Transport,connectManager3} from '../manager3/manager3-transport.mjs';
import {boundedManagerRead,createManager3Reader} from '../manager3/manager3-reader.mjs';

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
  assert.deepEqual(Object.keys(f.transport), ['readInbox','readConversation','readAttachment']);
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

test('only an explicit and current deferral can be written, even if cancellation arrives while decoding',async()=>{
  const {actorId,csrf,binding}=session();
  const lifetime=new AbortController(), userAction=new AbortController();
  const input={action:'defer',conversation_id:101,version:'1'.repeat(64)};
  const counts={writes:0,denials:0};
  const api=await connectManager3({signal:lifetime.signal,onDenied:()=>counts.denials++,fetchImpl:(path,options)=>{
    if(path==='/manager/manager3-read.php')return response({ok:true,actorId,csrf,binding});
    counts.writes++;
    assert.equal(path,'/manager/manager3-deferral.php');
    assert.deepEqual(JSON.parse(options.body),{...input,csrf});
    assert.deepEqual([options.mode,options.redirect,options.referrerPolicy],['same-origin','error','origin']);
    const r=response({ok:true,viewer_id:actorId,defer_version:'2'.repeat(64),defer_now:1000,defer_until:1900});
    const json=r.json.bind(r);
    r.json=async()=>{const result=await json();userAction.abort();return result};
    return r;
  }});
  const unconfirmed=/^Error: manager3_deferral_unconfirmed$/;
  for(const extra of [{action:'dismiss'},{conversation_id:0},{version:'old'},{text:'PRIVATE'},{until:0}]){
    await assert.rejects(api.changeDeferral({...input,...extra},userAction.signal),unconfirmed);
  }
  assert.equal(counts.writes,0);
  await assert.rejects(api.changeDeferral(input,userAction.signal),unconfirmed);
  assert.equal(userAction.signal.aborted,true);
  await assert.rejects(api.changeDeferral(input,userAction.signal),unconfirmed);
  lifetime.abort();
  await assert.rejects(api.changeDeferral(input,new AbortController().signal),unconfirmed);
  assert.deepEqual(counts,{writes:1,denials:0});
  assert.equal(createManager3Transport({currentSession:session}).changeDeferral,undefined);
});

test('checking an offer reconciles a receipt for that action only and never retries',async()=>{
  const {actorId,csrf,binding}=session(), signal=new AbortController().signal;
  const input={action:'check',conversation_id:101,version:'1'.repeat(64)};
  const review={version:'2'.repeat(64),now:1000,deadline:28800,until:28800};
  let receipt=review, writes=0;
  const api=await connectManager3({signal,fetchImpl:(path,options)=>{
    if (path==='/manager/manager3-read.php') return response({ok:true,actorId,csrf,binding});
    assert.equal(path,'/manager/manager3-deferral.php');
    writes++;
    assert.deepEqual(JSON.parse(options.body),{...input,csrf});
    return response({ok:true,viewer_id:actorId,review:receipt});
  }});
  assert.deepEqual(await api.changeDeferral(input,signal),review);
  for (const changed of [{until:0},{until:1900},{deadline:999999},{version:input.version},{private:true},{outcome:'sent'}]) {
    receipt={...review,...changed};
    await assert.rejects(api.changeDeferral(input,signal),/unconfirmed/);
  }
  input.action='reopen';
  input.version=review.version;
  receipt={...review,version:'3'.repeat(64),until:0};
  assert.deepEqual(await api.changeDeferral(input,signal),receipt);
  assert.equal(writes,8);
});

test('a plan requires a matching outcome, opening and fresh receipt, never retrying an ambiguous write',async()=>{
  const {actorId,csrf,binding}=session(), signal=new AbortController().signal;
  const input={action:'plan',conversation_id:101,version:'1'.repeat(64),outcome:'waiting',until:28800+6*86400};
  const review={version:'2'.repeat(64),now:1000,deadline:28800,until:input.until,outcome:input.outcome};
  let receipt=review, conflict=false;
  const writes=[];
  const api=await connectManager3({signal,fetchImpl:(path,options)=>{
    if (path==='/manager/manager3-read.php') return response({ok:true,actorId,csrf,binding});
    assert.equal(path,'/manager/manager3-deferral.php');
    assert.equal(options.headers['X-Manager3-Binding'],binding);
    writes.push(JSON.parse(options.body));
    return conflict ? new Response(null,{status:409}) : response({ok:true,viewer_id:actorId,review:receipt});
  }});
  for (const patch of [{outcome:'closed'},{outcome:['waiting']},{until:0},{until:28801},{until:'28800'},
    {until:253402300800},{action:'check'},{action:'defer'},{action:'reopen'},{extra:'private'}]) {
    await assert.rejects(api.changeDeferral({...input,...patch},signal),/unconfirmed/);
  }
  assert.equal(writes.length,0);
  assert.deepEqual(await api.changeDeferral(input,signal),review);
  assert.deepEqual(writes,[{...input,csrf}]);
  for (const patch of [{outcome:'booking'},{outcome:undefined},{until:28800},{now:28800},{deadline:28801},
    {until:28800+7*86400},{version:input.version},{private:'PRIVATE'}]) {
    receipt={...review,...patch};
    await assert.rejects(api.changeDeferral(input,signal),/unconfirmed/);
  }
  conflict=true;
  assert.equal(await api.changeDeferral(input,signal),null);
  assert.equal(writes.length,10);
});

async function watchSession(reply,version='1',diagnostics=null,ideasVersion=null,perspective=null,reasonVersion=null,feeds=null) {
  const {actorId,csrf,binding}=session(), lifetime=new AbortController(), calls=[];
  let denials=0;
  const source=await connectManager3({signal:lifetime.signal,onDenied:()=>denials++,fetchImpl:(url,options)=>{
    if(JSON.parse(options.body).action==='session') {
      const admission=response({ok:true,actorId,csrf,binding});
      if(version!==null)admission.headers.set('X-Manager3-Ghost-Watch',version);
      if(diagnostics!==null)admission.headers.set('X-Manager3-Ghost-Diagnostics',diagnostics);
      if(ideasVersion!==null)admission.headers.set('X-Manager3-Ideas',ideasVersion);
      if(perspective!==null)admission.headers.set('X-Manager3-Perspective',perspective);
      if(reasonVersion!==null)admission.headers.set('X-Manager3-Perspective-Reason',reasonVersion);
      if(feeds!==null)admission.headers.set('X-Manager3-Feeds',feeds);
      return admission;
    }
    calls.push([url,options]);
    return reply(options);
  }});
  return {source,lifetime,calls,denials:()=>denials};
}

test('only an admitted perspective reads a manager list and binds every page to the same admin and target',async()=>{
  for (const [ideas,view] of [[null,'1'],['1',null],['1','01'],['1','1, 1']]) {
    const {source}=await watchSession(assert.fail,null,null,ideas,view);
    assert.equal(source.readPerspectives,undefined);
    assert.equal(source.readPerspective,undefined);
  }
  const managers=[{id:12,name:'Менеджер'},{id:13,name:'Менеджер'}];
  const roster={ok:true,viewer_id:7,managers};
  let result=roster;
  const {source,calls,denials}=await watchSession(()=>response(result),null,null,'1','1');
  const signal=new AbortController().signal;
  assert.deepEqual(await source.readPerspectives(signal),managers);
  for (const id of [undefined,null,0,'12',2.4,-5,2**53])
    await denied(source.readPerspective(id,inbox,signal));
  await denied(source.readIdeas({...inbox,view_manager_id:12},signal));
  await denied(source.readPerspective(12,{...inbox,viewer_id:12},signal));
  result={...page,view_manager_id:12};
  assert.deepEqual(await source.readPerspective(12,{...inbox,page:3},signal),result);
  const {csrf,binding}=session();
  assert.deepEqual(calls.map(([,r])=>JSON.parse(r.body)),[
    {action:'perspectives',csrf},{action:'ideas',view_manager_id:12,page:3,csrf}
  ]);
  assert.ok(calls.every(([url,r])=>url==='/manager/manager3-read.php' && r.headers['X-Manager3-Binding']===binding));
  assert.equal(calls[0][1].headers['X-Manager3-Sales-Checks'],undefined);
  assert.equal(calls[1][1].headers['X-Manager3-Sales-Checks'],'1');
  await denied(source.readIdeas(inbox,signal));
  await denied(source.readPerspective(13,inbox,signal));
  result=page;
  await denied(source.readPerspective(12,inbox,signal));
  result={...page,viewer_id:12,view_manager_id:12};
  await denied(source.readPerspective(12,inbox,signal));
  assert.equal(denials(),4);
  for (const bad of [null,{},[{id:1,name:''}],[{id:'12',name:'A'}],[{id:12,name:'A',secret:'B'}],
    [managers[0],managers[0]],[{id:1,name:'А'.repeat(121)}]]) {
    result={...roster,managers:bad};
    await denied(source.readPerspectives(signal));
  }
});

test('perspective reason is explicitly admitted and bound to the manager, dialogue and session',async()=>{
  for (const flags of [['1','1',null],['1','1','01'],['1',null,'1'],[null,'1','1']]) {
    const {source}=await watchSession(assert.fail,null,null,...flags);
    assert.equal(source.readPerspectiveReason,undefined);
  }
  const ok={ok:true,viewer_id:7,view_manager_id:12,conversation_id:41,reason:'manual'};
  let result=ok;
  const {source,calls,denials,lifetime}=await watchSession(()=>response(result),null,null,'1','1','1');
  const signal=new AbortController().signal;
  for (const id of [null,0,-1,'41',1.25,2**53]) {
    await denied(source.readPerspectiveReason(12,id,signal));
    await denied(source.readPerspectiveReason(id,41,signal));
  }
  assert.equal(calls.length,0);
  const read=()=>source.readPerspectiveReason(12,41,signal);
  assert.match(await read(),/вручную/);
  const {csrf,binding}=session();
  assert.equal(calls[0][0],'/manager/manager3-read.php');
  assert.equal(calls[0][1].headers['X-Manager3-Binding'],binding);
  assert.deepEqual(JSON.parse(calls[0][1].body),{action:'perspective_reason',view_manager_id:12,conversation_id:41,csrf});
  for (const reason of ['active','backlog','deferred','restricted','settled','declined','waiting_customer',
    'no_action','unassigned','stale_promise','manual','no_message','no_contact','closed_stage','recent_offer',
    'quiet','unavailable','booking_record','no_clock','no_receipt','pending_send']) {
    result={...ok,reason};
    assert.match(await read(),/^[А-ЯЁ]/u);
  }
  for (const patch of [{extra:'PRIVATE'},{reason:'PRIVATE'},{reason:['manual']},{reason:'constructor'}]) {
    result={...ok,...patch};
    await denied(read());
  }
  assert.equal(denials(),0);
  for (const patch of [{viewer_id:8},{view_manager_id:13},{conversation_id:42}]) {
    result={...ok,...patch};
    await denied(read());
  }
  assert.equal(denials(),3);
  lifetime.abort();
  await denied(read());
});

test('Ideas requires its own admission version and sends only the bound read, never a rank or viewer',async()=>{
  for (const version of [null,'0','2','01','1, 1']) {
    const {source,calls}=await watchSession(()=>response(),'1',null,version);
    assert.equal(Object.hasOwn(source,'readIdeas'),false);
    assert.deepEqual(calls,[]);
  }
  const {source,calls}=await watchSession(()=>response(),null,null,'1');
  assert.equal(Object.hasOwn(source,'readGhostWatch'),false);
  const signal=new AbortController().signal;
  const {csrf,binding}=session();
  for (const input of [null,{},Object.create(inbox),{...inbox,queue:'mine'},{...inbox,project_key:'other'},
    {...inbox,viewer_id:7},{...inbox,score:100},{...inbox,csrf},{...inbox,action:'send'}]) {
    await denied(source.readIdeas(input,signal));
  }
  assert.deepEqual(calls,[]);
  assert.deepEqual(await source.readIdeas(inbox,signal),page);
  assert.deepEqual(calls,[['/manager/manager3-read.php',{
    method:'POST',mode:'same-origin',credentials:'same-origin',redirect:'error',cache:'no-store',
    headers:{'Content-Type':'application/json','X-Manager3-Read':'1','X-Manager3-Binding':binding,'X-Manager3-Sales-Checks':'1'},
    body:JSON.stringify({action:'ideas',csrf}),signal
  }]]);
});

test('Ideas feed selection is negotiated, scoped to Ideas and bound to the returned lane',async()=>{
  const signal=new AbortController().signal;
  for (const [ideas,feeds] of [[null,'1'],['1',null],['1','01'],['1','1, 1']]) {
    const {source,calls}=await watchSession(()=>response(),null,null,ideas,'1',null,feeds);
    assert.equal(source.feeds,undefined);
    if (ideas) {
      await denied(source.readIdeas({...inbox,feed:'sale'},signal));
      await denied(source.readPerspective(12,{...inbox,feed:'all'},signal));
      assert.equal(calls.length,0);
      await source.readIdeas(inbox,signal);
      assert.deepEqual(JSON.parse(calls[0][1].body),{action:'ideas',csrf:session().csrf});
    }
  }
  let selected='all';
  const {source,calls}=await watchSession(({body})=>{
    const {view_manager_id}=JSON.parse(body);
    return response({...page,view_manager_id,feeds:{selected},observations:[]});
  },null,null,'1','1',null,'1');
  assert.equal(source.feeds,true);
  for (const feed of [null,undefined,'','all ','ALL','both','service',true,['watch'],{}]) {
    await denied(source.readIdeas({...inbox,feed},signal));
    await denied(source.readPerspective(12,{...inbox,feed},signal));
  }
  await denied(source.readInbox({...inbox,feed:'all'},signal));
  await denied(source.readIdeas({...inbox,feed:'all',view_manager_id:12},signal));
  assert.equal(calls.length,0);
  await source.readIdeas(inbox,signal);
  const {csrf}=session();
  assert.deepEqual(JSON.parse(calls[0][1].body),{action:'ideas',feed:'all',csrf});
  for (selected of ['all','urgent','sale','watch','review']) {
    const input={...inbox,feed:selected,page:2};
    await source.readIdeas(input,signal);
    await source.readPerspective(12,input,signal);
    const expected={action:'ideas',page:2,feed:selected,csrf};
    assert.deepEqual(JSON.parse(calls.at(-2)[1].body),expected);
    assert.deepEqual(JSON.parse(calls.at(-1)[1].body),{...expected,view_manager_id:12});
  }
  selected='sale';
  await denied(source.readIdeas({...inbox,feed:'urgent'},signal));
  await denied(source.readPerspective(12,{...inbox,feed:'all'},signal));
  const old=await watchSession(()=>response(),null,null,'1',null,null,'1');
  await denied(old.source.readIdeas(inbox,signal));
});

test('Ideas paging sends only a positive integer on the dedicated read',async()=>{
  const {source,calls}=await watchSession(()=>response(),null,null,'1');
  const signal=new AbortController().signal;
  for (const page of [null,undefined,'1',2.1,0,-1,Number.MAX_SAFE_INTEGER+1])
    await denied(source.readIdeas({...inbox,page},signal));
  await denied(source.readInbox({...inbox,page:2},signal));
  await denied(source.readIdeas({...inbox,page:2,limit:10},signal));
  assert.deepEqual(calls,[]);
  await source.readIdeas({...inbox,page:2},signal);
  assert.deepEqual(JSON.parse(calls[0][1].body),{action:'ideas',page:2,csrf:session().csrf});
});

test('live list denials revoke the page, while a transient error or an aborted response cannot',async()=>{
  for (const method of ['readIdeas','readInbox']) {
    for (const status of [401,403,404,503,200]) {
      const {source,denials}=await watchSession(()=>status===200
        ? response({...page,viewer_id:9}) : new Response('',{status}),null,null,'1');
      await denied(source[method](inbox,new AbortController().signal));
      assert.equal(denials(),status===503?0:1);
    }
    for (const stage of ['before','headers','body']) {
      const caller=new AbortController();
      const {source,calls,denials}=await watchSession(()=>{
        if (stage==='headers') {
          caller.abort();
          return new Response('',{status:403});
        }
        return {ok:true,redirected:false,headers:new Headers(headers),async json(){
          caller.abort();
          return {...page,viewer_id:8};
        }};
      },null,null,'1');
      if (stage==='before') caller.abort();
      await denied(source[method](inbox,caller.signal));
      assert.equal(denials(),0);
      assert.equal(calls.length,stage==='before'?0:1);
    }
  }
});

test('Ghost watch is opt-in at admission and sends only the selected chat and its displayed tail',async()=>{
  const state={ok:true,changed:true,ready:false};
  for(const version of [null,'0','2','01','1, 1']) {
    const {source,calls}=await watchSession(()=>response(state),version);
    assert.equal(Object.hasOwn(source,'readGhostWatch'),false);
    assert.deepEqual(calls,[]);
  }
  const {source,calls}=await watchSession(()=>response(state));
  assert.equal(typeof source.readGhostWatch,'function');
  assert.deepEqual(calls,[]);
  const {csrf,binding}=session(), signal=new AbortController().signal;
  const input={conversation_id:101,latest_message_id:0};
  for(const invalid of [null,{},Object.create(input),{...input,csrf},{...input,actorId:7},{...input,action:'send'},
    {...input,conversation_id:0},{...input,conversation_id:'101'},{...input,open_unread:true},{...input,foreground:true},
    ...[-1,'9',null,2.5,2**53].map(latest_message_id=>({...input,latest_message_id}))]) {
    await assert.rejects(source.readGhostWatch(invalid,signal),{message:'manager3_watch_unavailable'});
  }
  assert.deepEqual(calls,[]);
  for(const latest_message_id of [0,45]) {
    assert.deepEqual(await source.readGhostWatch({...input,latest_message_id},signal),state);
    const [url,options]=calls.at(-1);
    assert.equal(url,'/manager/api.php');
    assert.deepEqual(JSON.parse(options.body),{action:'ghost_watch',csrf,cabinet:'manager3',conversation_id:101,latest_message_id});
    assert.deepEqual(options.headers,{'Content-Type':'application/json','X-Manager3-Binding':binding});
    assert.deepEqual([options.method,options.mode,options.credentials,options.redirect,options.cache],
      ['POST','same-origin','same-origin','error','no-store']);
  }
  assert.equal(calls.length,2);
});

test('Ghost watch samples foreground at request time, never from a caller or a prior poll',async t=>{
  const {source,calls}=await watchSession(()=>response({ok:true,changed:false,ready:false}));
  const signal=new AbortController().signal;
  const original=Object.getOwnPropertyDescriptor(globalThis,'document');
  t.after(()=>{
    if(original)Object.defineProperty(globalThis,'document',original);
    else delete globalThis.document;
  });
  for(const [hidden,focused] of [[false,true],[false,false],[true,true],[false,true]]){
    const doc={hidden,visibilityState:hidden?'hidden':'visible',hasFocus:()=>focused};
    Object.defineProperty(globalThis,'document',{configurable:true,value:doc});
    await source.readGhostWatch({conversation_id:101,latest_message_id:45},signal);
    const body=JSON.parse(calls.at(-1)[1].body);
    if(focused&&!hidden)assert.equal(body.foreground,true);
    else assert.equal(Object.hasOwn(body,'foreground'),false);
  }
});

test('Ghost wait requires focus and a displayed tail, and accepts only a solicited true wait receipt',async t=>{
  const signal=new AbortController().signal, input={conversation_id:101,latest_message_id:45};
  const original=Object.getOwnPropertyDescriptor(globalThis,'document');
  t.after(()=>{
    if(original)Object.defineProperty(globalThis,'document',original);
    else delete globalThis.document;
  });
  let focused=true;
  Object.defineProperty(globalThis,'document',{configurable:true,value:{
    hidden:false,visibilityState:'visible',hasFocus:()=>focused
  }});
  const status={ok:true,changed:false,ready:false};
  let reply=status;
  const {source,calls}=await watchSession(()=>response(reply));
  const read=(wait=true,data=input)=>source.readGhostWatch(data,signal,wait);
  const error={message:'manager3_watch_unavailable'};
  await assert.rejects(read('true'),error);
  await assert.rejects(read(true,{...input,latest_message_id:0}),error);
  await assert.rejects(read(true,{...input,await_ready:true}),error);
  await assert.rejects(read(true,{...input,deadline_hint:true}),error);
  assert.equal(calls.length,0);
  assert.deepEqual(await read(),status);
  assert.deepEqual(JSON.parse(calls.at(-1)[1].body),{action:'ghost_watch',csrf:session().csrf,
    cabinet:'manager3',...input,foreground:true,await_ready:true,deadline_hint:true});
  reply={...status,waited:true};
  assert.deepEqual(await read(),reply);
  for(const probe_in_ms of [0,1,4660]){
    reply={...status,waited:true,probe_in_ms};
    assert.deepEqual(await read(),reply);
  }
  await assert.rejects(read(false),error);
  focused=false;
  await assert.rejects(read(),error);
  assert.deepEqual(JSON.parse(calls.at(-1)[1].body),{action:'ghost_watch',csrf:session().csrf,cabinet:'manager3',...input});
  focused=true;
  for(const extra of [{waited:1},{waited:false},{waited:null},{waited:true,draft:'PRIVATE'}]){
    reply={...status,...extra};
    await assert.rejects(read(),error);
  }
  for(const invalid of [{waited:undefined},{waited:false},{changed:true},{ready:true},{draft:'PRIVATE'},
    ...[-1,4661,1.5,null,false,'1'].map(probe_in_ms=>({probe_in_ms}))]){
    reply={...status,waited:true,probe_in_ms:100,...invalid};
    await assert.rejects(read(),error);
  }
});

test('manager guidance is opt-in for a focused watch and accepts only a closed decision without text',async t=>{
  const original=Object.getOwnPropertyDescriptor(globalThis,'document');
  t.after(()=>{
    if(original)Object.defineProperty(globalThis,'document',original);
    else delete globalThis.document;
  });
  let focused=true;
  Object.defineProperty(globalThis,'document',{configurable:true,value:{
    hidden:false,visibilityState:'visible',hasFocus:()=>focused
  }});
  const signal=new AbortController().signal, input={conversation_id:101,latest_message_id:45};
  const status={ok:true,changed:false,ready:false};
  let reply=status;
  const {source,calls}=await watchSession(()=>response(reply));
  const read=(wait=false,include=true,data=input)=>source.readGhostWatch(data,signal,wait,include);
  const error={message:'manager3_watch_unavailable'};
  await assert.rejects(read(false,'true'),error);
  await assert.rejects(read(false,true,{...input,latest_message_id:0}),error);
  await assert.rejects(read(false,true,{...input,include_decision:true}),error);
  assert.equal(calls.length,0);
  const base={action:'ghost_watch',csrf:session().csrf,cabinet:'manager3',...input};
  assert.deepEqual(await read(),status);
  assert.deepEqual(JSON.parse(calls.at(-1)[1].body),{...base,foreground:true,include_decision:true});
  for(const decision of ['check_offer','prepare_selection','no_contact','review']){
    reply={...status,decision};
    assert.deepEqual(await read(),reply);
    reply={...reply,waited:true};
    assert.deepEqual(await read(true),reply);
    assert.deepEqual(JSON.parse(calls.at(-1)[1].body),{...base,foreground:true,include_decision:true,
      await_ready:true,deadline_hint:true});
    await assert.rejects(read(false),error);
  }
  for(const extra of [{changed:true},{ready:true},{waited:true,probe_in_ms:100},{waited:false},
    {draft:'PRIVATE'},{decision:'PRIVATE'},{decision:'__proto__'},{decision:null},{decision:['review']}]){
    reply={...status,decision:'review',...extra};
    await assert.rejects(read(true),error);
  }
  reply={...status,decision:'review'};
  await assert.rejects(read(false,false),error);
  focused=false;
  await assert.rejects(read(),error);
  assert.deepEqual(JSON.parse(calls.at(-1)[1].body),base);
});

function activeDocument(t) {
  const original=Object.getOwnPropertyDescriptor(globalThis,'document');
  t.after(()=>{
    if(original)Object.defineProperty(globalThis,'document',original);
    else delete globalThis.document;
  });
  const doc={hidden:false,visibilityState:'visible',hasFocus:()=>true};
  Object.defineProperty(globalThis,'document',{configurable:true,value:doc});
  return doc;
}

const watchDigest='e'.repeat(64),watchInput={conversation_id:101,latest_message_id:45};
const visibleDetail={...detail,messages:[{id:45,conversation_id:101,sender_type:'customer',
  text:'Есть вылет?',created_at:'2026-12-12T12:00:00Z'}]};
const compactGhost={ok:true,viewer_id:7,same_transcript:true,current_source_id:45,
  ghost_audit:{state:'ready',viewer_id:7,conversation_id:101,latest_message_id:45,last_tourist_message_id:45,
    draft:'Проверю вылет',expires_at:'9999-12-31 23:59:59',ghost_id:'8'.repeat(64)}};
const wake={ok:true,changed:false,ready:true};
const held={...wake,ghost_read:{digest:watchDigest,result:compactGhost}};

test('only a focused wait can use the receipt from its own full conversation read',async t=>{
  const doc=activeDocument(t),selectionRead=new AbortController();
  const {source,calls,denials}=await watchSession(options=>{
    if(JSON.parse(options.body).action==='conversation'){
      const r=response(visibleDetail);
      r.headers.set('X-Manager3-Transcript',watchDigest);
      return r;
    }
    return response(reply);
  });
  let reply=held;
  await source.readConversation(selection,selectionRead.signal);
  const read=(wait=true,origin=selectionRead.signal,input=watchInput)=>
    source.readGhostWatch(input,new AbortController().signal,wait,true,origin);
  const error={message:'manager3_watch_unavailable'};
  const sent=()=>JSON.parse(calls.at(-1)[1].body);
  assert.deepEqual(await read(),held);
  assert.deepEqual(sent(),{...watchInput,action:'ghost_watch',csrf:session().csrf,cabinet:'manager3',
    foreground:true,await_ready:true,deadline_hint:true,include_decision:true,transcript_digest:watchDigest});
  reply={...held,waited:true};
  assert.deepEqual(await read(),reply);
  for(const [wait,origin,input] of [[false],[true,new AbortController().signal],
    [true,undefined,{...watchInput,latest_message_id:44}],[true,undefined,{...watchInput,conversation_id:102}]]){
    await assert.rejects(read(wait,origin,input),error);
    assert.equal(Object.hasOwn(sent(),'transcript_digest'),false);
  }
  doc.hidden=true;
  await assert.rejects(read(),error);
  assert.equal(Object.hasOwn(sent(),'transcript_digest'),false);
  doc.hidden=false;
  const pending=read();
  doc.hasFocus=()=>false;
  await assert.rejects(pending,error);
  doc.hasFocus=()=>true;
  const wrap=result=>({...held,ghost_read:{digest:watchDigest,result}});
  for(const invalid of [{...held,changed:true},{...held,ready:false},{...held,waited:false},
    {...held,decision:'review'},{...held,probe_in_ms:1},{...held,ghost_read:null},
    {...held,ghost_read:{...held.ghost_read,digest:'d'.repeat(64)}},
    {...held,ghost_read:{...held.ghost_read,extra:true}},wrap({...compactGhost,same_transcript:false}),
    wrap({...compactGhost,messages:[]}),wrap({...compactGhost,ghost_audit:null}),
    ...[{draft:' '},{state:'pending'},{conversation_id:102},{latest_message_id:48},{hidden:'PRIVATE'},
      {ghost_id:'INVALID'}].map(patch=>wrap({...compactGhost,ghost_audit:{...compactGhost.ghost_audit,...patch}}))]){
    reply=invalid;
    await assert.rejects(read(),error);
  }
  assert.equal(denials(),0);
  reply=wrap({...compactGhost,viewer_id:8});
  await assert.rejects(read(),error);
  assert.equal(denials(),1);
  selectionRead.abort();
  const count=calls.length;
  await assert.rejects(read(),error);
  assert.equal(calls.length,count);
});

for(const decision of [true,false]){
test('a same-ID edit rotates the watch receipt before accepting a '+(decision?'decision':'compact reply'),async t=>{
  activeDocument(t);
  t.mock.timers.enable({apis:['Date','setTimeout'],now:Date.UTC(2026,11,12,12,0,0)});
  const views=[],changed='c'.repeat(64),bodies=[];
  let reads=0,probes=0;
  const {source}=await watchSession(options=>{
    const body=JSON.parse(options.body);
    bodies.push(body);
    if(body.action==='inbox')return response(page);
    if(body.action==='conversation'){
      const updated=++reads>1;
      const r=response(updated?{...visibleDetail,messages:[{...visibleDetail.messages[0],text:'Другая дата?'}]}:visibleDetail);
      r.headers.set('X-Manager3-Transcript',updated?changed:watchDigest);
      return r;
    }
    if(++probes===1)return response({ok:true,changed:true,ready:false});
    if(decision)return response({ok:true,changed:false,ready:false,decision:'review'});
    return response({...held,waited:true,ghost_read:{digest:changed,result:compactGhost}});
  });
  const reader=createManager3Reader({...source,present:view=>views.push(view)});
  const tick=async ms=>{t.mock.timers.tick(ms);await new Promise(resolve=>setImmediate(resolve))};
  await reader.list('all');
  await reader.open(views.at(-1).rows[0]);
  await tick(0);
  assert.equal(views.at(-1).messages[0].text,'Другая дата?');
  const messages=views.at(-1).messages;
  await tick(450);
  assert.equal(views.at(-1).messages,messages);
  assert.equal(views.at(-1).ghost?.text,decision?undefined:'Проверю вылет');
  assert.equal(views.at(-1).managerAdvice,decision?'Ghost · Проверьте запрос перед ответом':undefined);
  assert.deepEqual(bodies.map(body=>body.action),['inbox','conversation','ghost_watch','conversation','ghost_watch']);
  assert.deepEqual(bodies.filter(body=>body.action==='ghost_watch').map(body=>body.transcript_digest),[watchDigest,changed]);
  assert.equal(JSON.stringify(views).includes(changed),false);
  reader.clear();
});
}

for(const outcome of ['arrival','timeout','no receipt','gap']){
  test('the deadline allows 60 ms only for an active compact wait: '+outcome,async t=>{
    activeDocument(t);
    const now=Date.UTC(2026,11,12,12,0,0);
    t.mock.timers.enable({apis:['Date','setTimeout'],now});
    t.mock.method(performance,'now',()=>Date.now()-now);
    const views=[],pending=[];
    let reads=0;
    const {source}=await watchSession(options=>{
      const body=JSON.parse(options.body);
      if(body.action==='inbox')return response(page);
      if(body.action==='conversation'){
        ++reads;
        const r=response(visibleDetail);
        if(outcome!=='no receipt')r.headers.set('X-Manager3-Transcript',watchDigest);
        return r;
      }
      return new Promise(resolve=>pending.push({resolve,signal:options.signal,body}));
    });
    const reader=createManager3Reader({...source,present:view=>views.push(view)});
    const tick=async ms=>{t.mock.timers.tick(ms);await new Promise(resolve=>setImmediate(resolve))};
    await reader.list('all');
    await reader.open(views.at(-1).rows[0]);
    await tick(0);
    for(let i=0;i<6;i++){
      await tick(700);
      const {body,resolve}=pending.shift();
      assert.equal(body.transcript_digest,outcome==='no receipt'?undefined:watchDigest);
      resolve(response({ok:true,changed:false,ready:false,waited:true,
        ...(!i?{probe_in_ms:outcome==='gap'?10:4006}:{})}));
      await tick(0);
      if(outcome==='gap'){
        await tick(10);
        assert.equal(reads,2);
        assert.equal(pending.length,0);
        reader.clear();
        return;
      }
      await tick(25);
    }
    const last=pending.shift();
    await tick(356);
    assert.equal(Date.now()-now,4706);
    if(outcome==='no receipt'){
      assert.equal(last.signal.aborted,true);
      assert.equal(reads,2);
    }else if(outcome==='arrival'){
      assert.equal(last.signal.aborted,false);
      await tick(18);
      last.resolve(response({...held,waited:true}));
      await tick(0);
      assert.equal(Date.now()-now,4724);
      assert.equal(views.at(-1).ghost?.text,'Проверю вылет');
      assert.equal(reads,1);
    }else{
      await tick(59);
      assert.equal(last.signal.aborted,false);
      assert.equal(reads,1);
      await tick(1);
      assert.equal(last.signal.aborted,true);
      assert.equal(reads,2);
      last.resolve(response(held));
      await tick(0);
      assert.equal(views.at(-1).ghost,undefined);
    }
    reader.clear();
  });
}

test('a delayed compact answer or refusal cannot follow the previous selection into a reopened chat',async t=>{
  activeDocument(t);
  for(const stale of [response(held),new Response('',{status:403})]){
    let release;
    const {source,calls,denials}=await watchSession(options=>{
      if(JSON.parse(options.body).action==='conversation'){
        const r=response(visibleDetail);
        r.headers.set('X-Manager3-Transcript',watchDigest);
        return r;
      }
      return new Promise(resolve=>release=resolve);
    });
    const first=new AbortController(),second=new AbortController();
    await source.readConversation(selection,first.signal);
    const request=source.readGhostWatch(watchInput,new AbortController().signal,true,true,first.signal);
    first.abort();
    await source.readConversation(selection,second.signal);
    release(stale);
    await assert.rejects(request,{message:'manager3_watch_unavailable'});
    assert.equal(denials(),0);
    assert.equal(calls.length,3);
  }
});

test('a live conversation returned for another viewer revokes local admission',async()=>{
  const {source,denials}=await watchSession(()=>response({...detail,viewer_id:8}));
  await denied(source.readConversation(selection,new AbortController().signal));
  assert.equal(denials(),1);
});

test('Ghost watch accepts only a private status response, without draft content, and never retries on its own',async()=>{
  const state={ok:true,changed:false,ready:true}, signal=new AbortController().signal;
  for(const reply of [()=>{throw new Error('PRIVATE')},()=>new Response('PRIVATE',{headers}),
    ()=>new Response(JSON.stringify(state)),()=>new Response('',{status:503}),
    ...[null,{ok:true},{...state,ready:1},{...state,changed:null},{...state,ok:false},{...state,draft:'PRIVATE'}]
      .map(value=>()=>response(value))]) {
    const {source,calls,denials}=await watchSession(reply);
    await assert.rejects(source.readGhostWatch({conversation_id:101,latest_message_id:8},signal),error=>{
      assert.equal(error.message,'manager3_watch_unavailable');
      assert.equal(error.cause,undefined);
      return true;
    });
    assert.equal(calls.length,1);
    assert.equal(denials(),0);
  }
});

for(const watching of [true,false]) {
  const operation=watching?'Ghost watch':'live conversation';
  const invoke=(source,signal)=>watching?
    source.readGhostWatch({conversation_id:101,latest_message_id:8},signal):source.readConversation(selection,signal);
  const error={message:watching?'manager3_watch_unavailable':'manager3_read_unavailable'};
  test(operation+' closes the current admission on access loss, never on a late response or server error',async()=>{
    for(const status of [401,403,404,503]) {
      for(const cancel of ['none','chat','session']) {
        const chat=new AbortController();
        let release;
        const {source,lifetime,denials}=await watchSession(()=>new Promise(resolve=>release=resolve));
        const pending=invoke(source,chat.signal);
        if(cancel==='chat')chat.abort();
        if(cancel==='session')lifetime.abort();
        release(new Response('',{status}));
        await assert.rejects(pending,error);
        assert.equal(denials(),cancel==='none'&&status!==503?1:0);
      }
    }
  });
  test(operation+' ignores a cancelled selection before I/O and after delayed decoding',async()=>{
    for(const cancel of ['before','chat','session']) {
      const chat=new AbortController();
      const {source,lifetime,calls}=await watchSession(()=>{
        const reply=response(watching?{ok:true,changed:true,ready:true}:detail);
        const decode=reply.json.bind(reply);
        reply.json=async()=>{
          const value=await decode();
          (cancel==='session'?lifetime:chat).abort();
          return value;
        };
        return reply;
      });
      if(cancel==='before')chat.abort();
      await assert.rejects(invoke(source,chat.signal),error);
      assert.equal(calls.length,cancel==='before'?0:1);
    }
  });
}

test('only admitted Ghost impressions and insertions use the separate event endpoint, in order',async()=>{
  const {actorId,csrf,binding}=session(), calls=[];
  const controller=new AbortController();
  let release;
  const source=await connectManager3({signal:controller.signal,fetchImpl:async(url,options)=>{
    if(url==='/manager/manager3-read.php')return response({ok:true,actorId,csrf,binding});
    calls.push([url,options]);
    if(calls.length===1)await new Promise(resolve=>release=resolve);
    return response({ok:true,recorded:true});
  }});
  const receipt={conversationId:101,messageId:8,ghostId:'1'.repeat(64)};
  for(const forged of [null,{...receipt,actorId:7},{...receipt,text:'private'},{...receipt,conversationId:0},
    {...receipt,messageId:'8'},{...receipt,ghostId:'a'.repeat(63)},{...receipt,ghostId:['b'.repeat(64)]}]) {
    assert.equal(await source.recordGhost(forged,'shown'),false);
  }
  for(const event of ['send','sent_diff','generated','toString'])assert.equal(await source.recordGhost(receipt,event),false);
  assert.deepEqual(calls,[]);
  const first=source.recordGhost(receipt,'shown');
  const second=source.recordGhost({...receipt},'accepted');
  const duplicate=source.recordGhost(receipt,'shown');
  await Promise.resolve();
  assert.equal(calls.length,1);
  release();
  assert.deepEqual(await Promise.all([first,second,duplicate]),[true,true,true]);
  assert.equal(await source.recordGhost(receipt,'accepted'),true);
  assert.equal(calls.length,2);
  for(const [i,[url,options]] of calls.entries()) {
    assert.equal(url,'/manager/api.php');
    assert.deepEqual(JSON.parse(options.body),{action:'ghost_text_event',csrf,cabinet:'manager3',
      conversation_id:101,message_id:8,ghost_id:receipt.ghostId,event:['shown','accepted'][i]});
    assert.deepEqual(options.headers,{'Content-Type':'application/json','X-Manager3-Binding':binding});
    assert.deepEqual([options.method,options.mode,options.credentials,options.redirect,options.cache],
      ['POST','same-origin','same-origin','error','no-store']);
  }
  assert.equal(await source.recordGhost({...receipt,ghostId:'2'.repeat(64)},'shown'),true);
  assert.equal(calls.length,3);
  controller.abort();
  assert.equal(await source.recordGhost(receipt,'accepted'),false);
  assert.equal(calls.length,3);
});

test('Ghost diagnostics require the exact admission header and a validated receipt for each stage',async()=>{
  const receipt={conversationId:101,messageId:8,ghostId:'1'.repeat(64)};
  const ok=()=>response({ok:true,recorded:true});
  for(const header of [null,'0','2','01','1, 1']) {
    const {source,calls}=await watchSession(ok,'1',header);
    for(const [event,value] of [['received',1],['blocked','covered'],['visible']]) {
      assert.equal(await source.recordGhost(receipt,event,value),false);
    }
    assert.deepEqual(calls,[]);
    await source.recordGhost(receipt,'shown',4);
    assert.equal(Object.hasOwn(JSON.parse(calls[0][1].body),'render_ms'),false);
  }
  const {source,calls,lifetime}=await watchSession(ok,null,'1');
  const record=source.recordGhost;
  for(const ms of [null,1.5,-1,60001,'3000',true,NaN])assert.equal(await record(receipt,'received',ms),false);
  assert.equal(await record({...receipt,text:'private'},'received'),false);
  assert.equal(await record(receipt,'blocked','covered'),false);
  assert.deepEqual(calls,[]);
  assert.equal(await record(receipt,'received',0),true);
  for(const reason of [null,undefined,'private','Covered',1,{},['editor']]) {
    assert.equal(await record(receipt,'blocked',reason),false);
  }
  assert.equal(await record(receipt,'visible'),false);
  assert.equal(await record(receipt,'blocked','editor'),true);
  assert.equal(await record(receipt,'shown',60000),true);
  assert.equal(await record(receipt,'visible'),false);
  const next={...receipt,ghostId:'2'.repeat(64)};
  await record(next,'received');
  await record(next,'shown',1);
  await record(next,'blocked','covered');
  lifetime.abort();
  await record({...receipt,messageId:9},'received');
  const bodies=calls.map(([,options])=>JSON.parse(options.body));
  assert.deepEqual(bodies.map(b=>[b.event,b.foreground_ms,b.reason]),[
    ['received',0,undefined],['blocked',undefined,'editor'],['shown',60000,undefined],
    ['received',undefined,undefined],['shown',1,undefined]
  ]);
  assert.ok(bodies.every(b=>b.event==='shown'?Number.isInteger(b.render_ms):!Object.hasOwn(b,'render_ms')));
});

test('only an owner response for the current question permits a focused observation, with no draft or tail ID',async()=>{
  const messages=[
    {id:8,conversation_id:101,sender_type:'customer',text:'Question'},
    {id:9,conversation_id:101,sender_type:'customer',text:'Callback',event_type:'callback'},
    {id:10,conversation_id:101,sender_type:'system',text:'Service'}
  ];
  for(const [enabled,owner,eligible] of [['1','1',true],['1','01',false],['1',null,false],[null,'1',false]]){
    const views=[];
    const {source,calls,lifetime}=await watchSession(options=>{
      const {action}=JSON.parse(options.body);
      if(action==='inbox')return response(page);
      if(action==='ghost_text_event')return response({ok:true,recorded:false});
      const read=response({...detail,messages,ghost_audit:null,current_source_id:null});
      if(owner!==null)read.headers.set('X-Manager3-Ghost-Owner',owner);
      return read;
    },null,enabled);
    const reader=createManager3Reader({...source,present:view=>views.push(view)});
    await reader.list('all');
    const selected=views.at(-1).rows[0];
    const record=source.recordGhost;
    assert.equal(await record({conversationId:101,messageId:8},'observed',1),false);
    if(eligible){
      const request=new AbortController();
      const snapshot=await source.readConversation(selection,request.signal);
      snapshot.messages.push({...messages[0],id:42});
      for(const id of [9,10,42,99])assert.equal(source.ghostObservation(snapshot,id),undefined);
      const proof=source.ghostObservation(snapshot,8);
      assert.equal(proof.messageId,8);
      request.abort();
      assert.equal(await record(proof,'observed',3),false);
    }
    for(let i=0;i<2;i++) {
      await reader.open(selected);
      const receipt=views.at(-1).observation;
      assert.equal(!!receipt,eligible);
      if(eligible) {
        assert.deepEqual(receipt,{conversationId:101,messageId:8});
        assert.equal(await record({...receipt},'observed',1),false);
        for(const ms of [undefined,null,1.5,-1,60001,'3000',true,NaN]) {
          assert.equal(await record(receipt,'observed',ms),false);
        }
        await record(receipt,'observed',60000);
      }
    }
    const events=calls.map(([,options])=>JSON.parse(options.body)).filter(body=>body.action==='ghost_text_event');
    assert.deepEqual(events,eligible?[{action:'ghost_text_event',event:'observed',conversation_id:101,message_id:8,
      cabinet:'manager3',csrf:session().csrf,foreground_ms:60000}]:[]);
    reader.clear();
    lifetime.abort();
  }
});

test('diagnostic failures are final for this version and cannot authorize acceptance',async t=>{
  let now=42;
  t.mock.method(performance,'now',()=>now);
  const {source,calls}=await watchSession(()=>response({ok:true,recorded:false}),null,'1');
  const receipt={conversationId:101,messageId:8,ghostId:'1'.repeat(64)};
  for(const [event,value] of [['received',2],['blocked','covered'],['shown',5],['visible'],['accepted']]){
    for(let i=0;i<2;i++){
      assert.equal(await source.recordGhost(receipt,event,value),false);
      now+=2.125;
    }
  }
  const next={...receipt,ghostId:'2'.repeat(64)};
  await source.recordGhost(next,'received');
  now+=3600001;
  await source.recordGhost(next,'shown');
  assert.deepEqual(calls.map(([,options])=>JSON.parse(options.body)).map(b=>[b.event,b.render_ms]),[
    ['received',undefined],['blocked',undefined],['shown',8],['shown',8],['visible',8],
    ['received',undefined],['shown',3600000]
  ]);
});

test('without diagnostics only shown can report elapsed foreground time, fixed at first visibility even across retries',async()=>{
  const {actorId,csrf,binding}=session(), calls=[];
  const source=await connectManager3({signal:new AbortController().signal,fetchImpl:async(url,options)=>{
    if(url==='/manager/manager3-read.php')return response({ok:true,actorId,csrf,binding});
    calls.push(JSON.parse(options.body));
    return response({ok:true,recorded:calls.length!==1 && calls.length!==4});
  }});
  const receipt={conversationId:101,messageId:8,ghostId:'1'.repeat(64)};
  for(const ms of [null,1.5,-1,60001,'3000',true,NaN]) {
    assert.equal(await source.recordGhost(receipt,'shown',ms),false);
  }
  assert.deepEqual(calls,[]);
  assert.equal(await source.recordGhost(receipt,'shown',0),false);
  assert.equal(await source.recordGhost(receipt,'shown',5000),true);
  assert.equal(await source.recordGhost(receipt,'accepted',100),false);
  assert.equal(await source.recordGhost(receipt,'accepted'),true);
  const other={...receipt,messageId:9};
  assert.equal(await source.recordGhost(other,'shown'),false);
  assert.equal(await source.recordGhost(other,'shown',1200),true);
  assert.equal(await source.recordGhost({...receipt,messageId:10},'shown',60000),true);
  assert.deepEqual(calls.map(body=>[body.event,body.foreground_ms]),[
    ['shown',0],['shown',0],['accepted',undefined],['shown',undefined],['shown',undefined],['shown',60000]
  ]);
});

test('a failed or unconfirmed impression never authorizes acceptance, a later rendering can record it',async()=>{
  const {actorId,csrf,binding}=session(), calls=[];
  const source=await connectManager3({signal:new AbortController().signal,fetchImpl:async(url,options)=>{
    if(url==='/manager/manager3-read.php')return response({ok:true,actorId,csrf,binding});
    calls.push(JSON.parse(options.body).event);
    if(calls.length===1)throw new Error('offline');
    if(calls.length===2)return response({ok:true,recorded:false});
    if(calls.length===3)return new Response('{"ok":true,"recorded":true}');
    return response({ok:true,recorded:true});
  }});
  const receipt={conversationId:101,messageId:8,ghostId:'1'.repeat(64)};
  assert.equal(await source.recordGhost(receipt,'accepted'),false);
  for(let i=0;i<3;i++) {
    const shown=source.recordGhost(receipt,'shown');
    const accepted=source.recordGhost(receipt,'accepted');
    assert.deepEqual(await Promise.all([shown,accepted]),[false,false]);
  }
  assert.equal(await source.recordGhost(receipt,'shown'),true);
  assert.equal(await source.recordGhost(receipt,'accepted'),true);
  assert.deepEqual(calls,['shown','shown','shown','shown','accepted']);
});

test('a session change or admission refusal cancels queued Ghost events without adopting another login',async()=>{
  const {actorId,csrf,binding}=session();
  for(const scenario of ['abort','denied']) {
    const controller=new AbortController();
    let calls=0,release,deniedCount=0;
    const source=await connectManager3({signal:controller.signal,onDenied:()=>{deniedCount++;controller.abort()},
      fetchImpl:async url=>{
        if(url==='/manager/manager3-read.php')return response({ok:true,actorId,csrf,binding});
        calls++;
        await new Promise(resolve=>release=resolve);
        return scenario==='denied'?new Response('',{status:403}):response({ok:true,recorded:true});
      }});
    const receipt={conversationId:101,messageId:8,ghostId:'1'.repeat(64)};
    const shown=source.recordGhost(receipt,'shown');
    const accepted=source.recordGhost(receipt,'accepted');
    await Promise.resolve();
    if(scenario==='abort')controller.abort();
    release();
    assert.deepEqual(await Promise.all([shown,accepted]),[false,false]);
    assert.equal(deniedCount,scenario==='denied'?1:0);
    assert.equal(calls,1);
    assert.equal(source.currentSession(),null);
  }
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
  assert.equal(reader.isCurrent(selected),true);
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
