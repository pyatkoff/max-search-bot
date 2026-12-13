const assert=require('node:assert/strict');
const {createHarness,response,deferred}=require('./run_manager_reauth_composer_behavior_regression');

// Run the canonical Inbox/core against deferred synthetic HTTP responses. Native
// timer/focus/visibility hooks come from Inbox.bind; no production traffic.
const cases=[],test=(name,run)=>cases.push({name,run});
const flush=async()=>{for(let i=0;i<50;i++)await Promise.resolve();};
const lists=h=>h.calls.filter(r=>r.action==='list');
const rows=id=>[{id,status:'manager',manager_id:7,display_name:'Synthetic lead '+id,last_text:'Synthetic message'}];
const renderedIds=h=>h.ids.get('inboxList').querySelectorAll('.leadItem').map(n=>Number(n.dataset.conversationId));
async function setup(){const h=createHarness({inbox:true});await h.start({open:false});return h;}

test('unchanged My Inbox keeps task headings and all 100 rows in place',async()=>{
  const h=await setup(),inbox=h.window.WorkspaceV2Inbox,box=h.ids.get('inboxList');
  const leads=Array.from({length:100},(_,index)=>({
    ...rows(index+1)[0],next_task_due_state:index<50?'today':'upcoming',
  }));
  h.W.S.queue='mine';
  h.setHook((url,request)=>request.action==='list'?response({ok:true,conversations:leads}):null);
  assert.equal(await inbox.load(),true);
  const [today,upcoming]=box.querySelectorAll('.taskQueueSection');
  assert.equal(today.textContent,'Сегодня · 50');
  assert.equal(upcoming.textContent,'Запланировано · 50');
  for(const heading of [today,upcoming]){
    assert.equal(heading.role,'heading');
    assert.equal(heading['aria-level'],'3');
  }
  const before=box.children.slice(),insertBefore=box.insertBefore.bind(box);
  let moved=0,inserted=0;
  box.insertBefore=(node,reference)=>{
    if(node.parentNode===box)moved++;else inserted++;
    return insertBefore(node,reference);
  };
  assert.equal(await inbox.load(),true);
  assert.deepEqual({moved,inserted},{moved:0,inserted:0});
  assert.equal(box.children.length,before.length);
  assert.ok(box.children.every((node,index)=>node===before[index]));

  leads[49].next_task_due_state='upcoming';
  assert.equal(await inbox.load(),true);
  assert.equal(box.querySelectorAll('.taskQueueSection')[0],today);
  assert.equal(box.querySelectorAll('.taskQueueSection')[1],upcoming);
  assert.equal(today.textContent,'Сегодня · 49');
  assert.equal(upcoming.textContent,'Запланировано · 51');
  assert.equal(upcoming.nextSibling.dataset.conversationId,'50');
  assert.deepEqual(renderedIds(h),leads.map(lead=>lead.id));

  h.W.S.leadTaskFilter='today';
  assert.equal(await inbox.load(),true);
  assert.equal(box.querySelectorAll('.taskQueueSection').length,0);
  h.W.S.leadTaskFilter='';
  h.W.S.queue='waiting';
  assert.equal(await inbox.load(),true);
  assert.equal(box.querySelectorAll('.taskQueueSection').length,0);
});

test('ordinary Inbox click, Enter and Space preserve attachment on conversation re-entry',async()=>{
  const h=await setup(),opened=[];
  h.C.open=(id,options)=>opened.push({id,options});
  h.setHook((url,r)=>r.action==='list'?response({ok:true,conversations:rows(11)}):null);
  await h.window.WorkspaceV2Inbox.load();
  const row=h.ids.get('inboxList').querySelectorAll('.leadItem').find(n=>n.dataset.conversationId==='11');
  assert.ok(row);row.onclick();
  for(const key of ['Enter',' ']){let prevented=false;row.onkeydown({key,preventDefault(){prevented=true;}});assert.equal(prevented,true);}
  row.onkeydown({key:'ArrowDown',preventDefault(){throw new Error('Unexpected key handling');}});
  assert.equal(opened.length,3);for(const call of opened){assert.equal(call.id,11);assert.deepEqual(Object.keys(call.options),['preserveAttachment']);assert.equal(call.options.preserveAttachment,true);}
});

test('five interval/focus/visible events start one list while live data is still loading',async()=>{
  const h=await setup(),pending=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;return true;};
  h.setHook((url,r)=>r.action==='list'?pending.promise:null);
  const before=lists(h).length;
  h.timers[0].fn();h.events.get('focus')();h.documentEvents.get('visibilitychange')();h.events.get('focus')();h.timers[0].fn();
  assert.equal(lists(h).length,before+1);
  assert.equal(transcriptRefreshes,0);
  pending.resolve(response({ok:true,conversations:rows(11)}));await flush();
  assert.deepEqual(renderedIds(h),[11]);assert.equal(transcriptRefreshes,1);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(lists(h).length,before+2);
});

test('automatic refresh waits for any manual Inbox request without blocking it',async()=>{
  const h=await setup(),pending=deferred();h.setHook((url,r)=>r.action==='list'?pending.promise:null);
  const before=lists(h).length,manual=h.window.WorkspaceV2Inbox.load({preserveScroll:false});
  for(let i=0;i<5;i++)assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  assert.equal(lists(h).length,before+1);
  pending.resolve(response({ok:true,conversations:rows(12)}));assert.equal(await manual,true);await flush();
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(lists(h).length,before+2);
});

test('automatic cycle remains coalesced until visible-conversation refresh completes',async()=>{
  const h=await setup(),transcript=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;await transcript.promise;return true;};
  const before=lists(h).length;assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(transcriptRefreshes,1);
  for(let i=0;i<5;i++)assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  assert.equal(lists(h).length,before+1);
  transcript.resolve();await flush();
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(lists(h).length,before+2);
});

for(const [endpoint,action] of [
  ['pipeline-api.php','list'],['api.php','detail'],['api.php','list'],['personal-workspace-api.php','list']
])test('stalled '+endpoint+' '+action+' releases automatic refresh and ignores late authentication errors',async()=>{
  const deadlines=new Set(),pending=deferred();
  const h=createHarness({inbox:true,clock:{
    setTimeout(fn,ms){if(ms===20000)deadlines.add(fn);return fn;},
    clearTimeout(fn){deadlines.delete(fn);}
  }});
  await h.start();await h.draft('Keep the mobile draft');
  const inbox=h.window.WorkspaceV2Inbox,generation=h.W.S.authGeneration;
  const fallback=endpoint==='api.php'&&action==='list';
  if(fallback)h.W.S.queue='mine';
  if(endpoint==='personal-workspace-api.php'){
    h.loadAsset('workspace-v2-personal-workspace.js');
    const state={tabs:[{id:7,kind:'group',group_label_id:9,name:'Group',queue:'mine'}],
      labels:[{id:9,name:'Group'}],members:{9:[101]},pins:[],settings:{start_tab:'tab:7'}};
    h.setHook((url,r)=>r.action==='snapshot'?response({ok:true,version:1,state}):null);
    assert.equal(await h.window.WorkspaceV2PersonalWorkspace.activate(h.W.S.manager.id),true);
  }
  let signal,stalled=true;
  h.setHook((url,request,options)=>{
    if(fallback&&url==='pipeline-api.php'&&request.action==='list')return response({ok:false},503);
    if(!stalled)return request.action==='list'?response({ok:true,conversations:rows(101)}):null;
    if(request.action!==action||url!==endpoint)return null;
    signal=options.signal;
    // Drop the connection before headers or while reading the JSON body.
    return action==='list'?pending.promise:{ok:false,status:403,json:()=>pending.promise};
  });
  assert.equal(inbox.autoRefresh(true),true);await flush();
  assert.equal(inbox.autoRefresh(true),false);
  for(const fire of [...deadlines])fire();
  await flush();
  stalled=false;
  const before=h.calls.length;
  assert.equal(inbox.autoRefresh(true),true,'a fresh cycle can start after 20 seconds');await flush();
  assert.equal(signal.aborted,true);
  assert.ok(h.calls.slice(before).some(r=>r.url===endpoint&&r.action===action));
  assert.equal(deadlines.size,0);
  pending.resolve(action==='list'?response({},401):{ok:false,error:'csrf'});await flush();
  assert.equal(h.W.S.authGeneration,generation);assert.equal(h.W.S.authExpired,false);
  assert.deepEqual(renderedIds(h),[101]);assert.equal(h.ids.get('replyText').value,'Keep the mobile draft');
});

for(const failure of ['http','network','conversation'])test('automatic guard clears after '+failure+' failure',async()=>{
  const h=await setup();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;if(failure==='conversation')throw new Error('Synthetic transcript outage');return true;};
  h.setHook((url,r)=>{
    if(r.action!=='list')return null;
    if(failure==='http')return response({ok:false},500);
    if(failure==='network')throw new Error('Synthetic connection outage');
    return response({ok:true,conversations:rows(13)});
  });
  const before=lists(h).length;assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(transcriptRefreshes,failure==='conversation'?1:0);
  h.setHook((url,r)=>r.action==='list'?response({ok:true,conversations:rows(14)}):null);
  h.C.refreshVisible=async()=>true;
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(lists(h).length,before+2);assert.deepEqual(renderedIds(h),[14]);
});

test('manual newer filter/queue request wins and superseded automatic load never refreshes transcript',async()=>{
  const h=await setup(),old=deferred(),manual=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;return true;};
  h.setHook((url,r)=>r.action==='list'?(r.search==='new filter'?manual.promise:old.promise):null);
  const before=lists(h).length;
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);
  h.W.S.leadSearch='new filter';h.W.S.queue='mine';
  const newer=h.window.WorkspaceV2Inbox.load({preserveScroll:false});
  assert.equal(lists(h).length,before+2);assert.equal(lists(h).at(-1).search,'new filter');assert.equal(lists(h).at(-1).queue,'mine');
  manual.resolve(response({ok:true,conversations:rows(15)}));assert.equal(await newer,true);
  assert.deepEqual(renderedIds(h),[15]);assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  old.resolve(response({ok:true,conversations:rows(999)}));await flush();
  assert.deepEqual(renderedIds(h),[15]);assert.equal(transcriptRefreshes,0);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);
  await flush();assert.equal(transcriptRefreshes,1);
});

test('expired automatic list cannot refresh the new account after manual login recovery',async()=>{
  const h=await setup(),old=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;return true;};
  h.setHook((url,r)=>r.action==='list'?old.promise:null);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);h.W.showAuthRecovery();
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  h.setIdentity({...h.identity,manager:{...h.identity.manager,id:8},csrf:'synthetic-new-account'});
  h.setHook((url,r)=>r.action==='list'?response({ok:true,conversations:rows(16)}):null);
  await h.login();assert.deepEqual(renderedIds(h),[16]);
  old.resolve(response({ok:true,conversations:rows(999)}));await flush();
  assert.deepEqual(renderedIds(h),[16]);assert.equal(transcriptRefreshes,0);assert.equal(h.W.S.manager.id,8);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();assert.equal(transcriptRefreshes,1);
});

test('hidden page starts no automatic load and pending visible list does not mark transcript read after hide',async()=>{
  const h=await setup(),pending=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;return true;};
  h.setHook((url,r)=>r.action==='list'?pending.promise:null);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);h.document.visibilityState='hidden';
  const before=lists(h).length;h.events.get('focus')();h.documentEvents.get('visibilitychange')();h.timers[0].fn();
  assert.equal(lists(h).length,before);
  pending.resolve(response({ok:true,conversations:rows(17)}));await flush();assert.equal(transcriptRefreshes,0);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  h.document.visibilityState='visible';h.documentEvents.get('visibilitychange')();await flush();
  assert.equal(lists(h).length,before+1);assert.equal(transcriptRefreshes,1);
});

for(const owner of [7,8])test('never-settling previous-session list does not block recovered manager '+owner+' automatic refresh',async()=>{
  const h=await setup(),old=deferred(),current=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{transcriptRefreshes++;return true;};
  h.setHook((url,r)=>r.action==='list'?old.promise:null);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);
  h.W.showAuthRecovery();h.setIdentity({...h.identity,manager:{...h.identity.manager,id:owner},csrf:'synthetic-recovered-session'});
  h.setHook((url,r)=>r.action==='list'?response({ok:true,conversations:rows(18)}):null);
  await h.login();assert.deepEqual(renderedIds(h),[18]);
  h.setHook((url,r)=>r.action==='list'?current.promise:null);
  const before=lists(h).length;assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);
  for(let i=0;i<5;i++)assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  assert.equal(lists(h).length,before+1);
  current.resolve(response({ok:true,conversations:rows(19)}));await flush();
  assert.deepEqual(renderedIds(h),[19]);assert.equal(transcriptRefreshes,1);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(transcriptRefreshes,2);
  // old is intentionally never resolved: recovery cannot rely on its finally.
});

for(const owner of [7,8])test('never-settling previous-session transcript does not block recovered manager '+owner+' cycle',async()=>{
  const h=await setup(),old=deferred(),current=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{const number=++transcriptRefreshes;if(number===1)await old.promise;else if(number===2)await current.promise;return true;};
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();assert.equal(transcriptRefreshes,1);
  h.W.showAuthRecovery();h.setIdentity({...h.identity,manager:{...h.identity.manager,id:owner},csrf:'synthetic-recovered-session'});
  await h.login();
  const before=lists(h).length;assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(transcriptRefreshes,2);assert.equal(lists(h).length,before+1);
  for(let i=0;i<5;i++)assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);
  assert.equal(lists(h).length,before+1);
  current.resolve();await flush();
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();assert.equal(transcriptRefreshes,3);
  // old remains pending while the recovered session continues normally.
});

test('late previous-session finally cannot release a current transcript cycle',async()=>{
  const h=await setup(),old=deferred(),current=deferred();let transcriptRefreshes=0;
  h.C.refreshVisible=async()=>{if(++transcriptRefreshes===1)await old.promise;else await current.promise;return true;};
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  h.W.showAuthRecovery();h.setIdentity({...h.identity,manager:{...h.identity.manager,id:8},csrf:'synthetic-new-account'});
  await h.login();assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
  assert.equal(transcriptRefreshes,2);const before=lists(h).length;
  old.resolve();await flush();
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),false);assert.equal(lists(h).length,before);
  current.resolve();await flush();
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();
});

async function mobileInbox(){
  const h=createHarness({mobile:true}),root=h.ids.get('workspaceRoot');
  let notify;
  h.window.Manager2Presentation={enhanceInbox(){},enhanceConversationActions(){},syncNavigation(){}};
  h.loadAsset('workspace-v2-inbox.js',{MutationObserver:class{
    constructor(callback){this.callback=callback}
    observe(target,options){if(target===root&&options.attributeFilter.includes('data-mobile-screen'))notify=this.callback}
  }});
  await h.start();await flush();h.calls.length=0;
  return {...h,root,screenChanged:async()=>{notify();await flush()}};
}

for(const destination of ['back','desktop'])test('Manager2 polls the visible chat and reloads one deferred list on '+destination,async()=>{
  const h=await mobileInbox(),inbox=h.window.WorkspaceV2Inbox;
  const details=()=>h.calls.filter(c=>c.action==='detail'&&c.url==='api.php').length;
  const counts=()=>h.calls.filter(c=>c.action==='counts').length;
  await h.draft('Сохранить текст');
  for(let i=0;i<4;i++){inbox.autoRefresh(true);await flush()}
  assert.deepEqual([lists(h).length,counts(),details()],[0,0,4]);
  h.window.WorkspaceV2Mobile.showLead();await h.screenChanged();inbox.autoRefresh(true);await flush();
  assert.deepEqual([lists(h).length,counts(),details()],[0,0,4]);
  await h.history.back();await h.screenChanged();assert.equal(lists(h).length,0);
  if(destination==='back')await h.history.back();
  else{h.window.matchMedia=()=>({matches:false});delete h.root.dataset.mobileScreen}
  await h.screenChanged();await h.screenChanged();
  assert.deepEqual([lists(h).length,counts(),details()],[1,1,4]);
  assert.equal(h.ids.get('replyText').value,'Сохранить текст');
  inbox.autoRefresh(true);await flush();
  assert.deepEqual([lists(h).length,counts(),details()],[2,2,destination==='desktop'?5:4]);
});

test('a later explicit load or a new identity supersedes a deferred mobile list',async()=>{
  for(const change of ['manual','identity']){
    const h=await mobileInbox(),inbox=h.window.WorkspaceV2Inbox;
    inbox.autoRefresh(true);await flush();
    assert.equal(lists(h).length,0);
    await h.history.back();
    if(change==='manual')await inbox.load({preserveScroll:false});else h.W.S.authGeneration++;
    await h.screenChanged();
    assert.equal(lists(h).length,change==='manual'?1:0);
  }
});

test('next selection is scoped to loaded filters, current account and auth generation',async()=>{
  const h=await setup(),inbox=h.window.WorkspaceV2Inbox;
  h.setHook((url,r)=>r.action==='list'?response({ok:true,conversations:rows(80)}):null);await inbox.load();
  assert.ok(inbox.getLoadedSelection().length>0);
  h.W.S.leadSearch='different filter';assert.equal(inbox.getLoadedSelection().length,0);
  h.setHook((url,r)=>r.action==='list'?response({ok:true,conversations:rows(81)}):null);
  await inbox.load();assert.equal(inbox.getLoadedSelection()[0].id,81);
  const detached=inbox.getLoadedSelection();detached[0].id=999;assert.equal(inbox.getLoadedSelection()[0].id,81);
  h.W.S.authGeneration++;assert.equal(inbox.getLoadedSelection().length,0);
});

(async()=>{let failed=0;for(const {name,run} of cases){try{await run();console.log('PASS '+name);}catch(error){failed++;console.error('FAIL '+name+'\n'+error.stack);}}console.log(`TOTAL ${cases.length} | FAIL ${failed}`);process.exitCode=failed?1:0;})();
