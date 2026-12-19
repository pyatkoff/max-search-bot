const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

// DOM behavior only: no layout, production session, transport, or credentials.
// App logic comes directly from the canonical production asset files.
function createHarness({storage, managerId=7, mobile=false, sessionHistory, inbox=false,replyQueue=false,tasks=false,clock,earlyIdentity} = {}) {
if(!storage){const values=new Map();storage={getItem:k=>values.get(k)||null,setItem:(k,v)=>values.set(k,String(v)),removeItem:k=>values.delete(k)}}
const ids = new Map();
class Element {
  constructor(tag = 'div') {
    this.tagName = tag.toUpperCase(); this.children = []; this.handlers = {};
    this.dataset = {}; this.style = {}; this.value = ''; this.disabled = false;
    this._className = ''; this._text = ''; this.scrollHeight = 100;
    this.scrollTop = 0; this.clientHeight = 100;
    this.classList = {
      contains: name => this._className.split(/\s+/).includes(name),
      add: (...names) => { this._className = [...new Set([...this._className.split(/\s+/).filter(Boolean), ...names])].join(' '); },
      remove: (...names) => { this._className = this._className.split(/\s+/).filter(n => !names.includes(n)).join(' '); },
      toggle: (name, force) => {
        const enabled = force === undefined ? !this.classList.contains(name) : !!force;
        if (enabled) this.classList.add(name); else this.classList.remove(name);
        return enabled;
      }
    };
  }
  set id(value) { this._id = value; ids.set(value, this); }
  get id() { return this._id || ''; }
  set className(value) { this._className = value; }
  get className() { return this._className; }
  set textContent(value) { this.replaceChildren(); this._text = String(value); }
  get textContent() { return this._text; }
  set innerHTML(value) {
    this._html = String(value); this.replaceChildren();
    // Expose dynamically inserted controls by their real id, and preserve classes.
    // HTML semantics and any app state are not implemented by this harness.
    for (const match of this._html.matchAll(/<([a-z][a-z0-9]*)\b([^>]*\bid="([^"]+)"[^>]*)>/g)) {
      const child = new Element(match[1]); child.id = match[3];
      child.className = match[2].match(/\bclass="([^"]*)"/)?.[1] || '';
      this.appendChild(child);
    }
  }
  get innerHTML() { return this._html || this._text; }
  get childNodes() { return this.children; }
  get parentNode() { return this.parentElement || null; }
  get firstChild() { return this.children[0] || null; }
  get nextSibling() { return this.parentNode?.children[this.parentNode.children.indexOf(this)+1] || null; }
  get isConnected() { return this===body || !!this._harnessRoot || !!this.parentNode?.isConnected; }
  appendChild(child) { return this.insertBefore(child,null); }
  insertAdjacentElement(position,child) { if(position==='afterend'&&this.parentNode)return this.parentNode.insertBefore(child,this.nextSibling);throw new Error('Unsupported synthetic DOM position'); }
  insertBefore(child,before) {
    if(child===before)return child;
    if(child.tagName==='FRAGMENT'){for(const node of [...child.children])this.insertBefore(node,before);return child;}
    if(before && before.parentNode!==this)throw new Error('Reference node is not a child');
    child.remove();const index=before?this.children.indexOf(before):this.children.length;
    this.children.splice(index,0,child);child.parentElement=this;return child;
  }
  remove() { this._harnessRoot=false;if(this.parentNode){const siblings=this.parentNode.children;siblings.splice(siblings.indexOf(this),1);this.parentElement=null;} }
  replaceChildren(...children) { for(const node of [...this.children])node.remove();this._text='';for(const node of children)this.appendChild(node); }
  matches(selector) {
    const excluded=[...selector.matchAll(/:not\(([^)]+)\)/g)];if(excluded.some(([,part])=>this.matches(part)))return false;selector=selector.replace(/:not\([^)]+\)/g,'');
    const tag=selector.match(/^[a-z]+/i)?.[0],id=selector.match(/#([\w-]+)/)?.[1];
    if(tag && this.tagName!==tag.toUpperCase() || id && this.id!==id)return false;
    if([...selector.matchAll(/\.([\w-]+)/g)].some(m=>!this.classList.contains(m[1])))return false;
    return [...selector.matchAll(/\[([\w-]+)(?:="([^"]*)")?\]/g)].every(([,name,value])=>{
      const actual=name.startsWith('data-')?this.dataset[name.slice(5).replace(/-([a-z])/g,(_,c)=>c.toUpperCase())]:this[name];
      return actual!==undefined&&(value===undefined||String(actual)===value);
    });
  }
  querySelectorAll(selector) {
    const [first,...rest]=selector.trim().split(/\s+/),found=[];
    for(const child of this.children){if(child.matches(first))found.push(...(rest.length?child.querySelectorAll(rest.join(' ')):[child]));found.push(...child.querySelectorAll(selector));}
    return [...new Set(found)];
  }
  querySelector(selector) { return this.querySelectorAll(selector)[0] || null; }
  contains(node) { return node===this||this.children.some(child=>child.contains(node)); }
  setAttribute(name, value) { this[name] = value; }
  removeAttribute(name) { delete this[name]; }
  addEventListener(name, handler) { (this.handlers[name] ||= []).push(handler); }
  async dispatch(name) { for (const fn of this.handlers[name] || []) await fn({preventDefault(){}}); }
  focus() {}
}
function add(id, tag = 'div', className = '') { const el = new Element(tag); el.id = id; el.className = className; el._harnessRoot=true;return el; }
const body = new Element('body'),documentEvents=new Map(),timers=[];
const document = {
  body,visibilityState:'visible',addEventListener:(name,fn)=>documentEvents.set(name,fn),querySelector:()=>null,
  getElementById: id => ids.get(id) || null,
  createElement: tag => new Element(tag),
  createDocumentFragment: () => new Element('fragment'),
  createTextNode: text => { const el = new Element('text'); el.textContent = text; return el; },
  querySelectorAll: selector => {
    if(selector==='#conversationActions button')return ids.get('conversationActions').children;
    const match=selector.match(/^#([\w-]+) (.+)$/);if(match)return ids.get(match[1])?.querySelectorAll(match[2])||[];
    return [...new Set([...ids.values(),body].filter(node=>node.isConnected).flatMap(node=>[...(node.matches(selector)?[node]:[]),...node.querySelectorAll(selector)]))];
  },
};
['inboxList','adminLink','managerName','conversationLoadStatus','conversationRefreshStatus','conversationActions',
 'conversationTitle','conversationAvatar','conversationState','conversationMeta',
 'deliveryFailure','composerLocked','replyStatus','conversationZone','messages','workspaceRoot','leadZone','mobileBack','mobileLeadBtn','mobileLeadClose'].forEach(id => add(id));
add('composer', 'form', 'composer hidden'); add('replyText', 'textarea'); add('replyFile', 'input'); add('sendReply', 'button');
if(replyQueue){const head=new Element('div');head.className='conversationHead';const actions=new Element('div');actions.className='actions';head.appendChild(actions);ids.get('conversationZone').appendChild(head);document.querySelector=selector=>ids.get('conversationZone').querySelector(selector);}

const calls = [];
let hook = earlyIdentity ? (url,request)=>request.action==='me'?earlyIdentity():null : null;
let nextIdentity = null;
const manager = {id:managerId, role:'manager', login:'synthetic', display_name:'Synthetic manager', is_working:true};
const identity = {ok:true, csrf:'synthetic-csrf', manager, projects:[]};
const conversation = {id:101, manager_id:7, status:'manager', channel:'max', display_name:'Synthetic conversation'};
async function fetch(url, options) {
  const request = JSON.parse(options.body); calls.push({url,...request});
  if(hook){const result=await hook(url,request,options);if(result)return result;}
  let value;
  if (request.action === 'me' || request.action === 'login') value = nextIdentity || identity;
  else if (url === 'api.php' && request.action === 'detail') value = {ok:true, conversation:{...conversation,id:request.conversation_id}, messages:[]};
  else if (url === 'pipeline-api.php' && request.action === 'detail') value = {ok:true};
  else if (request.action === 'catalog') value = {ok:true};
  else if (request.action === 'filter_options') value = {ok:true, filters:{projects:[],sources:[],managers:[]}};
  else if (request.action === 'list') value = {ok:true,conversations:[]};
  else if (request.action === 'counts') value = {ok:true,counts:{}};
  else if (request.action === 'logout') value = {ok:true};
  else throw new Error('Unexpected synthetic request: '+url+' '+request.action);
  return {ok:true,status:200,json:async()=>value};
}
let selectedFile = null;
const events=new Map();
const window = {
  crypto:require('node:crypto').webcrypto,
  matchMedia:()=>({matches:mobile}),addEventListener:(name,fn)=>{events.set(name,fn)},
  WorkspaceV2Inbox: {bind(){},load:async()=>true,markRead(){},markActive(){}},
  WorkspaceV2LeadCard: {render(){},renderUnavailable(){}},
  WorkspaceV2Media: {init(){},configure(){},clear(){selectedFile=null;},hasFile:()=>!!selectedFile},
  WorkspaceV2Mobile: {bind(){},isMobile:()=>false,showInbox(){}},
};
const history=sessionHistory||{entries:[null],index:0,get state(){return this.entries[this.index]},replaceState(state){this.entries[this.index]=state},pushState(state){this.entries.splice(++this.index);this.entries.push(state)},async back(){if(this.index>0){this.index--;await this.listener(this.state)}},async forward(){if(this.index<this.entries.length-1){this.index++;await this.listener(this.state)}}};
history.listener=async state=>{const handler=events.get('popstate');if(handler)await handler({state})};
const reloads=[];
const context = vm.createContext({window,document,fetch,location:{pathname:'/manager/',search:'',hash:'',href:'https://example.invalid/manager/',reload:()=>reloads.push(history.state)},history,AbortController,setTimeout:clock?.setTimeout||(()=>0),clearTimeout:clock?.clearTimeout||(()=>{}),setInterval:(fn,ms)=>{timers.push({fn,ms});return timers.length},console,sessionStorage:storage,localStorage:storage});
function loadAsset(file,globals={}){Object.assign(context,globals);vm.runInContext(fs.readFileSync(path.join(__dirname,'../manager/assets',file),'utf8'),context,{filename:file});}
if(earlyIdentity)document.currentScript={hasAttribute:name=>name==='data-early-identity'};
for (const file of ['manager-time.js','workspace-v2.js','workspace-v2-conversation.js',...(inbox?['workspace-v2-inbox.js']:[]),...(mobile?['workspace-v2-mobile.js']:[]),...(replyQueue?['workspace-v2-reply-queue.js']:[]),...(tasks?['workspace-v2-tasks.js']:[])]) loadAsset(file);

const W=window.WorkspaceV2,C=window.WorkspaceV2Conversation;
async function start({open=true}={}){await W.boot();if(open)await C.open(101);}
async function expire(){hook=(url,r)=>url==='api.php'&&r.action==='detail'?response({ok:false,error:'unauthorized'},401):null;await C.open(101);hook=null;assert.equal(W.S.authExpired,true);}
async function login(){ids.get('managerAuthLogin').value='synthetic';ids.get('managerAuthPassword').value='synthetic-only';await ids.get('managerAuthForm').dispatch('submit');}
async function draft(text='Unsent synthetic draft'){ids.get('replyText').value=text;await ids.get('replyText').dispatch('input');}
return {W,C,ids,calls,start,expire,login,draft,window,history,location:context.location,reloads,document,documentEvents,events,timers,storage,loadAsset,setHook(fn){hook=fn},setIdentity(value){nextIdentity=value},identity,conversation,
  setFile(file){selectedFile=file},getFile(){return selectedFile}};
}
function response(value,status=200){return{ok:status>=200&&status<300,status,json:async()=>value};}
function deferred(){let resolve;const promise=new Promise(r=>resolve=r);return{promise,resolve};}
const cases=[];
function test(name,run){cases.push({name,run});}
function hidden(h){return h.ids.get('composer').classList.contains('hidden');}
function assertNoMutations(h){assert.equal(h.calls.some(r=>['send','take','release','close','reopen'].includes(r.action)),false);}

// Use the real Conversation and Tasks owners. The card renderer deliberately
// replaces its children, so a post-render check cannot pass as draft protection.
function mountTaskDraft(h,kind){
  let root=h.ids.get('leadCard');if(!root){root=h.document.createElement('section');root.id='leadCard';h.document.body.appendChild(root)}
  const form=h.document.createElement('div'),title=h.document.createElement('input'),due=h.document.createElement('input');form.className=kind==='edit'?'taskEditForm':'taskCreate';
  if(kind==='edit'){title.dataset.taskEditTitle='';due.dataset.taskEditDue='';title.value='Исходная задача';due.value='2026-12-01T10:00';form._taskEditIsDirty=()=>title.value!=='Исходная задача'||due.value!=='2026-12-01T10:00';form._taskEditWarn=()=>{};}
  else{title.id='leadTaskTitle';due.id='leadTaskDue';}
  form.appendChild(title);form.appendChild(due);root.replaceChildren(form);
  return{root,form,title,due,dirty(){title.value='Ручная правка во время чтения';due.value='2026-12-02T11:45'}};
}
async function taskDraftHarness(kind){
  const h=createHarness({tasks:true});await h.start();await new Promise(setImmediate);
  h.document.querySelector=selector=>h.document.querySelectorAll(selector)[0]||null;
  const draft=mountTaskDraft(h,kind),effects={checks:0,renders:0,unavailable:0};
  const canonicalGuard=h.window.WorkspaceV2Tasks.blockNavigationForDirtyDraft;h.window.WorkspaceV2Tasks.blockNavigationForDirtyDraft=()=>{effects.checks++;return canonicalGuard()};
  h.window.WorkspaceV2LeadCard={render(){effects.renders++;draft.root.innerHTML='<p id="appliedTaskRead">Обновлённая карточка</p>'},renderUnavailable(){effects.unavailable++;draft.root.innerHTML='<p id="unavailableTaskRead">Карточка недоступна</p>'}};
  const file={name:'keep-task-edit.txt'};h.setFile(file);await h.draft('Незаконченный ответ туристу');
  return{...h,taskDraft:draft,effects,file};
}
function taskReadsOnly(h,offset){assert.ok(h.calls.slice(offset).every(call=>call.action==='detail'&&['api.php','pipeline-api.php'].includes(call.url)),'Only existing canonical reads; no task or message write');}
function assertTaskDraftRetained(h,draft,detail,lead){
  assert.equal(draft.form.isConnected,true);assert.equal(draft.root.firstChild,draft.form);assert.equal(draft.title.value,'Ручная правка во время чтения');assert.equal(draft.due.value,'2026-12-02T11:45');
  assert.equal(h.W.S.detail,detail);assert.equal(h.W.S.detail.lead,lead);assert.equal(h.ids.get('replyText').value,'Незаконченный ответ туристу');assert.equal(h.getFile(),h.file);
}
for(const kind of ['edit','create'])for(const target of [101,102])test('task draft protected open retains '+kind+' form while opening '+(target===101?'the same':'another')+' conversation',async()=>{
  const h=await taskDraftHarness(kind),primary=deferred(),secondary=deferred(),entered=deferred(),offset=h.calls.length,detail=h.W.S.detail,lead=detail.lead;
  h.setHook((url,r)=>{if(r.action!=='detail')return null;if(url==='api.php'){entered.resolve();return primary.promise}if(url==='pipeline-api.php')return secondary.promise;});
  const opening=h.C.open(target,{protectTaskDraft:true,preserveAttachment:true});await entered.promise;h.taskDraft.dirty();const checks=h.effects.checks;
  primary.resolve(response({ok:true,conversation:{...h.conversation,id:target},messages:[]}));const result=await opening;
  secondary.resolve(response({ok:true,tasks:[]}));await new Promise(setImmediate);
  assert.equal(result,false);assert.equal(h.W.S.current,101);assert.ok(h.effects.checks>checks,'The canonical guard runs after the primary read');assert.equal(h.effects.renders,0);assert.equal(h.effects.unavailable,0);assertTaskDraftRetained(h,h.taskDraft,detail,lead);assert.equal(h.ids.get('conversationLoadStatus').textContent,'');taskReadsOnly(h,offset);
});
for(const kind of ['edit','create'])test('task draft protected refresh retains '+kind+' form before changing snapshot or DOM',async()=>{
  const h=await taskDraftHarness(kind),gate=deferred(),entered=deferred(),offset=h.calls.length,detail=h.W.S.detail,lead=detail.lead;
  h.setHook((url,r)=>{if(url==='pipeline-api.php'&&r.action==='detail'){entered.resolve();return gate.promise}return null});
  const refreshing=h.C.refreshLeadData({conversationId:101,protectTaskDraft:true});await entered.promise;h.taskDraft.dirty();const checks=h.effects.checks;gate.resolve(response({ok:true,tasks:[{id:42,status:'open',title:'Новая серверная задача'}]}));
  assert.equal(await refreshing,false);assert.ok(h.effects.checks>checks,'The canonical guard runs after the task read');assert.equal(h.effects.renders,0);assert.equal(h.effects.unavailable,0);assertTaskDraftRetained(h,h.taskDraft,detail,lead);taskReadsOnly(h,offset);
});
for(const ok of [true,false])test('task draft protected late initial lead '+(ok?'success':'failure')+' cannot erase a new edit after another refresh',async()=>{
  const h=await taskDraftHarness('edit'),late=deferred(),entered=deferred(),offset=h.calls.length;let leadReads=0;
  h.setHook((url,r)=>{if(url==='pipeline-api.php'&&r.action==='detail'&&++leadReads===1){entered.resolve();return late.promise}return null});
  assert.equal(await h.C.open(101,{protectTaskDraft:true,preserveAttachment:true}),true);await entered.promise;
  assert.equal(await h.C.refreshLeadData({conversationId:101,protectTaskDraft:true}),true);
  const draft=mountTaskDraft(h,'edit');draft.dirty();const detail=h.W.S.detail,lead=detail.lead,renders=h.effects.renders,checks=h.effects.checks;
  late.resolve(response(ok?{ok:true,tasks:[{id:7,status:'open'}]}:{ok:false,error:'unavailable'}));await new Promise(setImmediate);
  assert.ok(h.effects.checks>checks);assert.equal(h.effects.renders,renders);assert.equal(h.effects.unavailable,0);assertTaskDraftRetained(h,draft,detail,lead);taskReadsOnly(h,offset);
});
for(const operation of ['open','refresh'])for(const protectedRead of [true,false])test('task draft '+operation+' preserves '+(protectedRead?'the clean opt-in flow':'the default mutation-refresh behavior'),async()=>{
  const h=await taskDraftHarness('edit'),offset=h.calls.length;if(!protectedRead)h.taskDraft.dirty();
  const result=operation==='open'?await h.C.open(101,{preserveAttachment:true,...(protectedRead?{protectTaskDraft:true}:{})}):await h.C.refreshLeadData(protectedRead?{protectTaskDraft:true}:{});await new Promise(setImmediate);
  assert.equal(result,true);assert.equal(h.effects.renders,1);assert.equal(h.effects.unavailable,0);assert.equal(h.W.S.current,101);assert.equal(h.ids.get('replyText').value,'Незаконченный ответ туристу');assert.equal(h.getFile(),h.file);
  if(protectedRead)assert.ok(h.effects.checks>0);else assert.equal(h.effects.checks,0,'The new barrier is opt-in');taskReadsOnly(h,offset);
});

test('explicit logout sends canonical CSRF once, revokes pending work and clears reply continuity before navigation',async()=>{
  const h=createHarness();await h.start();await h.draft('Private unsent reply');h.setFile({name:'private.pdf'});
  const late=deferred(),entered=deferred(),exit=deferred();
  h.setHook((url,r)=>r.action==='detail'?(entered.resolve(),late.promise):r.action==='logout'?exit.promise:null);
  const reading=h.C.open(102);await entered.promise;
  const generation=h.W.S.authGeneration;
  h.location.pathname='/manager2/';h.location.search='?qa=1';h.location.hash='#conversation=101';
  const first=h.W.logout(),second=h.W.logout();
  assert.equal(first,second);assert.equal(h.W.S.authExpired,true);assert.equal(h.W.S.logoutPending,true);
  assert.ok(h.W.S.authGeneration>generation);assert.equal(hidden(h),true);
  await h.login();assert.equal(h.calls.some(r=>r.action==='login'),false);
  await assert.rejects(h.W.api('send',{conversation_id:101,text:'must not send'}),/logout_pending/);
  assert.equal(h.calls.filter(r=>r.action==='logout').length,1);assert.equal(h.calls.find(r=>r.action==='logout').csrf,'synthetic-csrf');
  exit.resolve(response({ok:true}));assert.equal((await first).ok,true);
  assert.deepEqual(h.reloads,[null]);assert.equal(h.W.S.manager,null);assert.equal(h.W.S.csrf,'');
  assert.equal(h.W.S.current,0);assert.equal(h.W.S.detail,null);assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null);
  late.resolve(response({ok:true,conversation:{...h.conversation,id:102},messages:[]}));await reading;
  assert.equal(h.W.S.current,0);assert.equal(h.ids.get('replyText').value,'');assert.equal(hidden(h),true);
  const next=createHarness({storage:h.storage});await next.start({open:false});assert.equal(next.W.S.current,0);assert.equal(next.ids.get('replyText').value,'');
  assertNoMutations(h);
});
for(const mode of ['network','server','invalid'])test('unconfirmed logout stays locked and an explicit retry accepts an already-ended session: '+mode,async()=>{
  const h=createHarness();await h.start();await h.draft('Keep until logout is confirmed');
  h.setHook((url,r)=>{if(r.action!=='logout')return null;if(mode==='network')throw new Error('offline');return mode==='server'?response({ok:true},500):response({ok:false,error:'invalid_response'});});
  assert.equal((await h.W.logout()).ok,false);assert.deepEqual(h.reloads,[]);
  assert.equal(h.W.S.authExpired,true);assert.equal(h.W.S.logoutPending,false);assert.equal(hidden(h),true);
  assert.match(h.ids.get('managerAuthMessage').textContent,/Не удалось подтвердить выход/);
  h.setHook((url,r)=>r.action==='logout'?response({ok:false,error:'unauthorized'},401):null);
  assert.equal((await h.W.logout()).ok,true);assert.equal(h.calls.filter(r=>r.action==='logout').length,2);
  assert.deepEqual(h.reloads,[null]);assert.equal(h.ids.get('replyText').value,'');assertNoMutations(h);
});

test('first anonymous entry offers login without claiming an expired session',async()=>{
  const h=createHarness();
  h.setHook((url,r)=>r.action==='me'?response({ok:false,error:'unauthorized'},401):null);
  await h.W.boot();
  assert.equal(h.W.S.authExpired,true);assert.equal(h.W.S.manager,null);
  assert.equal(h.ids.get('managerAuthMessage').textContent,'Войдите в кабинет, чтобы открыть диалоги и задачи.');
  assert.equal(h.ids.get('managerAuthSubmit').textContent,'Войти');
  h.setHook((url,r)=>r.action==='login'?response({ok:false,error:'unauthorized'},401):null);
  await h.login();
  assert.equal(h.ids.get('managerAuthError').textContent,'Неверный логин или пароль.');
  assert.equal(h.ids.get('managerAuthSubmit').textContent,'Войти');
  h.setHook(null);await h.login();
  assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.manager.id,7);assertNoMutations(h);
});
test('authenticated session expiry asks to sign in again and keeps the recovery label after failure',async()=>{
  const h=createHarness();await h.start();await h.draft('Unsent synthetic draft');
  await h.expire();
  assert.equal(h.ids.get('managerAuthMessage').textContent,'Сессия менеджера истекла. Войдите снова, чтобы продолжить.');
  assert.equal(h.ids.get('managerAuthSubmit').textContent,'Войти и продолжить');
  h.setHook((url,r)=>r.action==='login'?response({ok:false,error:'unauthorized'},401):null);
  await h.login();
  assert.equal(h.ids.get('managerAuthSubmit').textContent,'Войти и продолжить');
  assert.equal(h.ids.get('replyText').value,'Unsent synthetic draft');
  assert.equal(hidden(h),true);assertNoMutations(h);
});

for(const scenario of ['stay','back','back during refresh','back with unknown result'])test('mobile take with delayed response: '+scenario,async()=>{
  const h=createHarness({mobile:true,inbox:true}),take=deferred();
  h.document.body.classList.add('manager2');
  Object.assign(h.conversation,{status:'waiting_manager',manager_id:null});
  await h.start();
  const mobile=h.window.WorkspaceV2Mobile,offset=h.calls.length;
  const reads=()=>h.calls.slice(offset).filter(r=>r.url==='api.php'&&r.action==='detail');
  const refreshing=scenario==='back during refresh',refresh=deferred();
  h.setHook((url,r)=>r.action==='take'?take.promise:refreshing&&url==='api.php'&&r.action==='detail'&&reads().length===1?refresh.promise:null);
  const pending=h.ids.get('conversationActions').children.find(b=>b.textContent==='Взять').onclick();
  if(scenario!=='stay'&&!refreshing)await h.history.back();
  const unknown=scenario==='back with unknown result';
  if(!unknown)Object.assign(h.conversation,{status:'manager',manager_id:7});
  take.resolve(unknown?response({ok:false},503):response({ok:true}));
  if(refreshing){
    await new Promise(setImmediate);assert.equal(reads().length,1);
    await h.history.back();
    refresh.resolve(response({ok:true,conversation:{...h.conversation},messages:[]}));
  }
  await pending;
  if(scenario!=='stay'){
    assert.equal(mobile.getScreen(),'inbox');assert.equal(h.history.state.screen,'inbox');
    assert.equal(h.C.getSavedSelection(),0);assert.equal(reads().length,refreshing?1:0);
    if(!unknown)assert.ok(h.calls.slice(offset).some(r=>r.action==='list'));
    await h.history.forward();await new Promise(setImmediate);
  }
  assert.equal(mobile.getScreen(),'conversation');assert.equal(h.history.state.screen,'conversation');
  assert.equal(h.history.entries.length,2);assert.equal(h.C.getSavedSelection(),101);
  if(unknown){
    assert.match(h.ids.get('conversationLifecycleStatus').children[0].textContent,/Результат действия не подтверждён/);
    assert.equal(h.ids.get('sendReply').disabled,true);
  }else{
    assert.equal(reads().length,refreshing?2:1);assert.equal(h.W.S.detail.conversation.manager_id,7);
    assert.equal(hidden(h),false);assert.equal(h.ids.get('replyText').disabled,false);
  }
  assert.equal(h.calls.filter(r=>r.action==='take').length,1);
  assert.equal(h.W.S.authExpired,false);
});

for(const status of [200,503])for(const switched of [false,true])test('mobile take '+status+' after '+(switched?'successful':'failed')+' switch',async()=>{
  const h=createHarness({mobile:true,inbox:true}),take=deferred();
  h.document.body.classList.add('manager2');
  Object.assign(h.conversation,{status:'waiting_manager',manager_id:null});
  await h.start();
  h.setHook((url,r)=>r.action==='take'?take.promise:
    !switched&&url==='api.php'&&r.action==='detail'&&r.conversation_id===102?response({ok:false},503):null);
  const buttons=()=>h.ids.get('conversationActions').children;
  const pending=buttons().find(b=>b.textContent==='Взять').onclick();
  await h.history.back();
  assert.equal(await h.C.open(102,{preserveAttachment:true}),switched);
  if(status===200)Object.assign(h.conversation,{status:'manager',manager_id:7});
  take.resolve(response({ok:status===200},status));
  await pending;
  if(!switched){
    assert.equal(h.window.WorkspaceV2Mobile.getScreen(),'inbox');
    await h.history.forward();await new Promise(setImmediate);
  }
  assert.equal(h.calls.filter(r=>r.action==='take').length,1);
  assert.equal(h.W.S.current,switched?102:101);
  assert.equal(h.window.WorkspaceV2Mobile.getScreen(),'conversation');
  assert.equal(buttons().some(b=>b.textContent==='Взять'&&!b.disabled),switched);
  if(switched)assert.equal(h.ids.get('conversationLifecycleStatus')?.children[0]?.textContent||'','');
  else if(status===200){assert.equal(h.W.S.detail.conversation.manager_id,7);assert.equal(hidden(h),false)}
  else assert.match(h.ids.get('conversationLifecycleStatus')?.children[0]?.textContent||'',/не подтверждён/);
});

test('a failed switch while verifying Take leaves the retained dialogue locked until a fresh read',async()=>{
  const h=createHarness(),refresh=deferred(),entered=deferred();
  Object.assign(h.conversation,{status:'waiting_manager',manager_id:null});
  await h.start();
  h.setHook((url,r)=>{
    if(r.action==='take')return response({ok:true});
    if(url!=='api.php'||r.action!=='detail')return null;
    if(r.conversation_id===102)return response({ok:false},503);
    entered.resolve();return refresh.promise;
  });
  const take=h.ids.get('conversationActions').children.find(b=>b.textContent==='Взять');
  const pending=take.onclick();
  await entered.promise;
  assert.equal(await h.C.open(102),false);
  assert.equal(take.disabled,true);
  await take.onclick();
  assert.equal(h.calls.filter(r=>r.action==='take').length,1);
  assert.equal(h.ids.get('conversationLifecycleStatus').querySelector('button').textContent,'Проверить состояние');
  h.setHook(null);Object.assign(h.conversation,{status:'manager',manager_id:7});
  assert.equal(await h.C.open(101),true);
  refresh.resolve(response({ok:false},503));await pending;
  assert.equal(h.ids.get('sendReply').disabled,false);
  assert.equal(h.ids.get('conversationLifecycleStatus').children.length,0);
});

for(const mode of ['aborted 401','late csrf','current 401','take 401 aborted','check 401 aborted'])test('mobile take refresh body: '+mode,async()=>{
  const clock=receiptClock(),h=createHarness({mobile:true,inbox:true,clock}),entered=deferred();
  h.document.body.classList.add('manager2');
  Object.assign(h.conversation,{status:'waiting_manager',manager_id:null});
  await h.start();
  const generation=h.W.S.authGeneration;
  h.setHook((url,r,o)=>{
    if(r.action==='take'&&mode!=='take 401 aborted')return mode==='check 401 aborted'?response({ok:false},503):response({ok:true});
    if(url!=='api.php'||!['detail','take','lifecycle_state'].includes(r.action))return null;
    if(mode==='current 401')return response({ok:false,error:'unauthorized'},401);
    return {ok:false,status:mode==='late csrf'?403:401,json(){
      entered.resolve();
      return new Promise((resolve,reject)=>o.signal.addEventListener('abort',()=>mode==='late csrf'?resolve({ok:false,error:'csrf'}):reject(o.signal.reason)));
    }};
  });
  let pending=h.ids.get('conversationActions').children.find(b=>b.textContent==='Взять').onclick();
  if(mode==='check 401 aborted'){
    await pending;pending=h.ids.get('conversationLifecycleStatus').querySelector('button').onclick();
  }
  if(mode!=='current 401'){await entered.promise;clock.fire(20000)}
  await pending;
  assert.equal(h.calls.filter(r=>r.action==='take').length,1);
  assert.equal(h.W.S.authExpired,mode==='current 401');
  assert.equal(h.W.S.authGeneration,generation+(mode==='current 401'?1:0));
  assert.equal(hidden(h),true);
  if(mode!=='current 401'){
    assert.equal(h.ids.get('sendReply').disabled,true);
    assert.equal(h.ids.get('conversationLifecycleStatus').querySelector('button').textContent,'Проверить состояние');
  }
});

test('same manager recovery refreshes ownership and restores draft/file without mobile history or scroll loss',async()=>{
  const h=createHarness();await h.start();assert.equal(hidden(h),false);await h.draft();const file={name:'synthetic.png'};h.setFile(file);
  h.ids.get('messages').scrollTop=25;h.ids.get('messages').scrollHeight=400;h.ids.get('messages').clientHeight=100;
  await h.expire();assert.equal(hidden(h),true);
  h.setIdentity({...h.identity,csrf:'renewed-csrf'});
  const originalOpen=h.C.open;let options;
  h.C.open=async(id,value)=>{options=value;return originalOpen(id,value)};
  await h.login();
  assert.equal(h.W.S.authExpired,false);assert.equal(hidden(h),false);assert.equal(h.W.S.current,101);
  assert.equal(h.ids.get('replyText').value,'Unsent synthetic draft');assert.equal(h.getFile(),file);
  assert.equal(h.ids.get('messages').scrollTop,25);assert.equal(options.mobileHistory,'none');
  assert.equal(h.calls.filter(r=>r.action==='detail').at(-1).csrf,'renewed-csrf');
  assertNoMutations(h);
});
for(const [name,conversation,failure,disabled] of [
  ['reassigned',{manager_id:8,status:'manager'},null,false],
  ['closed',{manager_id:7,status:'closed'},null,false],
  ['suspended',{manager_id:7,status:'manager'},{category:'suspended',message:'Synthetic suspended'},true],
])test(name+' conversation does not regain usable reply controls',async()=>{
  const h=createHarness();await h.start();await h.expire();
  h.setHook((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:true,conversation:{...h.conversation,...conversation},messages:[],delivery_failure:failure}):null);
  await h.login();assert.equal(disabled?h.ids.get('sendReply').disabled:hidden(h),true);assertNoMutations(h);
});
for(const [name,status] of [['detail forbidden',403],['second unauthorized',401],['detail server error',500]])test(name+' stays closed',async()=>{
  const h=createHarness();await h.start();await h.expire();h.setHook((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:false},status):null);
  await h.login();assert.equal(hidden(h),true);if(status===401)assert.equal(h.W.S.authExpired,true);assertNoMutations(h);
});
test('paired pipeline 401 prevents successful API detail from reopening composer',async()=>{
  const h=createHarness();await h.start();await h.expire();
  h.setHook((url,r)=>url==='pipeline-api.php'&&r.action==='detail'?response({ok:false},401):null);
  await h.login();assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);
});
test('account switch clears previous transcript, draft, attachment and selection without reopening it',async()=>{
  const h=createHarness();await h.start();await h.draft('Previous account private draft');h.setFile({name:'private.png'});
  h.ids.get('conversationTitle').textContent='Previous private title';await h.expire();
  h.setIdentity({...h.identity,manager:{...h.identity.manager,id:8},csrf:'other-account-csrf'});
  const count=h.calls.filter(r=>r.action==='detail').length;await h.login();
  assert.equal(h.calls.filter(r=>r.action==='detail').length,count);assert.equal(h.W.S.current,0);assert.equal(h.W.S.detail,null);
  assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null);assert.equal(h.ids.get('conversationTitle').textContent,'');assert.equal(hidden(h),true);
  h.C.restoreDraft(101);assert.equal(h.ids.get('replyText').value,'');assertNoMutations(h);
});
test('login with no selected conversation does not fetch a detail',async()=>{
  const h=createHarness();await h.start({open:false});h.W.showAuthRecovery();await h.login();
  assert.equal(h.calls.some(r=>r.action==='detail'),false);assert.equal(h.W.S.current,0);assert.equal(hidden(h),true);
});
test('pending old-session detail cannot replace selected conversation after recovery',async()=>{
  const h=createHarness();await h.start();const old=deferred();
  h.setHook((url,r)=>url==='api.php'&&r.action==='detail'&&r.conversation_id===102?old.promise:null);
  const pending=h.C.open(102);await Promise.resolve();h.W.showAuthRecovery();h.setHook(null);await h.login();
  old.resolve(response({ok:true,conversation:{...h.conversation,id:102,display_name:'Old session private history'},messages:[]}));
  assert.equal(await pending,false);assert.equal(h.W.S.current,101);assert.equal(h.ids.get('conversationTitle').textContent,'Synthetic conversation');assert.equal(hidden(h),false);
});
test('new navigation started during login initialization wins over recovery refresh',async()=>{
  const h=createHarness();await h.start();await h.expire();const catalog=deferred(),catalogRequested=deferred(),next=deferred(),nextRequested=deferred();
  h.setHook((url,r)=>{
    if(r.action==='catalog'){catalogRequested.resolve();return catalog.promise;}
    if(url==='api.php'&&r.action==='detail'&&r.conversation_id===102){nextRequested.resolve();return next.promise;}
    return null;
  });
  const recovering=h.login();await catalogRequested.promise;const navigation=h.C.open(102);await nextRequested.promise;
  const priorDetails=h.calls.filter(r=>r.action==='detail'&&r.conversation_id===101).length;
  catalog.resolve(response({ok:true}));await recovering;
  assert.equal(h.calls.filter(r=>r.action==='detail'&&r.conversation_id===101).length,priorDetails);
  next.resolve(response({ok:true,conversation:{...h.conversation,id:102,display_name:'New selected conversation'},messages:[]}));
  assert.equal(await navigation,true);assert.equal(h.W.S.current,102);assert.equal(hidden(h),false);
});
test('pending protected request is discarded across account switch',async()=>{
  const h=createHarness();await h.start();const old=deferred();
  h.setHook((url,r)=>r.action==='counts'?old.promise:null);const pending=h.W.api('counts');await Promise.resolve();
  h.W.showAuthRecovery();h.setHook(null);h.setIdentity({...h.identity,manager:{...h.identity.manager,id:8}});await h.login();
  old.resolve(response({ok:true,counts:{mine:{count:99}}}));const result=await pending;
  assert.equal(result.ok,false);assert.equal(result.error,'stale_session');
});

// A read response belongs to its navigation, including secondary card reads.
// Exercise the real request/Conversation modules, not a copy of their guards.
for(const owner of ['detail','card','refresh'])for(const status of [200,401,403,404,500])for(const signal of owner==='refresh'?[false]:[false,true])test('obsolete '+owner+' '+status+' with signal='+signal+' cannot expire the current reply',async()=>{
  const h=createHarness();await h.start();
  if(owner==='refresh')await h.C.open(102);
  const old=deferred(),entered=deferred();
  h.setHook((url,r)=>r.action==='detail'&&r.conversation_id===102&&url===(owner==='detail'?'api.php':'pipeline-api.php')?(entered.resolve(),old.promise):null);
  const pending=owner==='refresh'?h.C.refreshLeadData():h.C.open(102,signal?{signal:new AbortController().signal}:{});
  await entered.promise;if(owner==='card')assert.equal(await pending,true);
  assert.equal(await h.C.open(103),true);await h.draft('Current reply stays editable');
  const file={name:'current-only.txt'};h.setFile(file);const detail=h.W.S.detail,reads=h.calls.length;
  old.resolve(response({ok:status===200,conversation:{...h.conversation,id:102},messages:[]},status));
  if(owner!=='card')assert.equal(await pending,false);
  await new Promise(setImmediate);
  assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.current,103);assert.equal(h.W.S.detail,detail);
  assert.equal(hidden(h),false);assert.equal(h.ids.get('replyText').disabled,false);
  assert.equal(h.ids.get('replyText').value,'Current reply stays editable');assert.equal(h.getFile(),file);
  assert.equal(h.calls.length,reads);assertNoMutations(h);
});
for(const owner of ['detail','card','refresh'])test('obsolete '+owner+' 401 stays obsolete after A to B to A',async()=>{
  const h=createHarness();await h.start();if(owner==='refresh')await h.C.open(102);
  const old=deferred(),entered=deferred();let held=false;
  h.setHook((url,r)=>{if(!held&&r.action==='detail'&&r.conversation_id===102&&url===(owner==='detail'?'api.php':'pipeline-api.php')){held=true;entered.resolve();return old.promise;}return null;});
  const pending=owner==='refresh'?h.C.refreshLeadData():h.C.open(102);
  await entered.promise;if(owner==='card')await pending;
  await h.C.open(103);await h.C.open(102);await h.draft('New visit to the same client');
  old.resolve(response({ok:false},401));if(owner!=='card')await pending;await new Promise(setImmediate);
  assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.current,102);assert.equal(hidden(h),false);
  assert.equal(h.ids.get('replyText').value,'New visit to the same client');assertNoMutations(h);
});
test('obsolete initial detail settlement cannot unlock a newer pending navigation',async()=>{
  const h=createHarness();await h.start();const old=deferred(),next=deferred(),oldEntered=deferred(),nextEntered=deferred();
  h.setHook((url,r)=>{if(url!=='api.php'||r.action!=='detail')return null;if(r.conversation_id===102){oldEntered.resolve();return old.promise;}if(r.conversation_id===103){nextEntered.resolve();return next.promise;}return null;});
  const first=h.C.open(102);await oldEntered.promise;const second=h.C.open(103);await nextEntered.promise;
  old.resolve(response({ok:false},401));assert.equal(await first,false);
  assert.equal(h.W.S.authExpired,false);assert.equal(h.ids.get('replyText').disabled,true);
  next.resolve(response({ok:true,conversation:{...h.conversation,id:103},messages:[]}));
  assert.equal(await second,true);assert.equal(hidden(h),false);assert.equal(h.ids.get('replyText').disabled,false);assertNoMutations(h);
});
test('current secondary refresh 401 still requires canonical authentication',async()=>{
  const h=createHarness();await h.start();await h.draft('Keep same-account recovery draft');
  h.setHook((url,r)=>url==='pipeline-api.php'&&r.action==='detail'?response({ok:false},401):null);
  assert.equal(await h.C.refreshLeadData(),false);assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);
  assert.equal(h.ids.get('managerAuthRecovery').classList.contains('hidden'),false);assertNoMutations(h);
});
for(const status of [200,401,403,404,500])test('source-pinned Inbox refresh '+status+' retains successful completion without obsolete auth ownership',async()=>{
  const h=createHarness();await h.start();const old=deferred(),entered=deferred();let inbox=0;
  h.window.WorkspaceV2Inbox.load=async()=>{inbox++;return true};
  h.setHook((url,r)=>url==='pipeline-api.php'&&r.action==='detail'&&r.conversation_id===101?(entered.resolve(),old.promise):null);
  const pending=h.C.refreshLeadData({refreshInbox:true});await entered.promise;await h.C.open(102);await h.draft('Selected client reply');
  old.resolve(response({ok:status===200,trip:{country:'Old source client'}},status));assert.equal(await pending,false);
  assert.equal(inbox,status===200?1:0);assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.current,102);
  assert.equal(hidden(h),false);assert.equal(h.ids.get('replyText').value,'Selected client reply');assertNoMutations(h);
});
for(const [method,action] of [['api','send'],['pipe','set_stage']])test('unowned '+action+' response retains global 401 handling after navigation',async()=>{
  const h=createHarness();await h.start();const old=deferred(),entered=deferred();
  h.setHook((url,r)=>r.action===action?(entered.resolve(),old.promise):null);
  // Synthetic transport only: this tests the unchanged default request policy.
  const pending=h.W[method](action,{conversation_id:101});const rejected=assert.rejects(pending,/unauthorized/);
  await entered.promise;await h.C.open(102);old.resolve(response({ok:false},401));await rejected;
  assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);
});

// Send requests below are handled by the in-memory fetch above; no network I/O.
for(const result of ['network','invalid','unknown','temporary'])test('unconfirmed '+result+' preserves draft/file and does not resend',async()=>{
  const h=createHarness();await h.start();await h.draft('Synthetic reply');const file={name:'fixture.png'};h.setFile(file);
  h.window.WorkspaceV2Media.send=async()=>{if(result==='network')throw new Error('Synthetic connection loss');return result==='invalid'?{ok:false,error:'invalid_response'}:{ok:false,failure:{category:result,message:'Сообщение не доставлено'}};};
  let sends=0;const send=h.window.WorkspaceV2Media.send;h.window.WorkspaceV2Media.send=async()=>{sends++;return send();};
  await h.C.sendReply();
  assert.match(h.ids.get('replyStatus').textContent,/Отправка не подтверждена/);
  if(['unknown','temporary'].includes(result))assert.match(h.ids.get('deliveryFailure').textContent,/Отправка не подтверждена/);
  assert.equal(h.ids.get('replyText').value,'Synthetic reply');assert.equal(h.getFile(),file);assert.equal(sends,1);assert.equal(h.ids.get('sendReply').disabled,false);
});
for(const category of ['suspended','blocked','unavailable','unsupported'])test('known '+category+' reason remains visible without retries',async()=>{
  const h=createHarness();await h.start();await h.draft();
  h.setHook((url,r)=>r.action==='send'?response({ok:false,attempt:{state:'rejected'},error_message:'Synthetic known reason',failure:{category,message:'Synthetic raw provider reason'}},409):null);
  await h.C.sendReply();assert.equal(h.ids.get('replyStatus').textContent,'Synthetic known reason');assert.equal(h.ids.get('deliveryFailure').textContent,'Synthetic known reason');
  assert.equal(h.calls.filter(r=>r.action==='send').length,1);assert.equal(h.ids.get('replyText').value,'Unsent synthetic draft');assert.equal(h.ids.get('sendReply').disabled,category==='suspended');
});
test('persisted suspension uses the server notice after detail load and reload',async()=>{
  const raw='Key: error.dialog.suspended, args: [990000001,].';
  const notice='Пользователь остановил или заблокировал бота MAX. Отправка станет доступна после новой активности клиента — когда он снова запустит или разблокирует бота.';
  for(let reload=0;reload<2;reload++){
    const h=createHarness();await h.start();await h.draft();const file={name:'synthetic.png'};h.setFile(file);
    h.setHook((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:true,conversation:h.conversation,messages:[],delivery_failure:{category:'suspended',message:raw,notice,retry_allowed:false}}):null);
    await h.C.open(101,{preserveAttachment:true});
    assert.equal(h.ids.get('deliveryFailure').textContent,notice);
    assert.equal(h.W.S.detail.delivery_failure.message,raw);
    assert.equal(h.ids.get('sendReply').disabled,true);assert.equal(h.ids.get('replyFile').disabled,true);
    assert.equal(h.ids.get('replyText').value,'Unsent synthetic draft');assert.equal(h.getFile(),file);
    await h.C.sendReply();assertNoMutations(h);
  }
});
test('raw-only suspended media failure uses neutral copy without a retry or lost draft',async()=>{
  const h=createHarness();await h.start();await h.draft();const file={name:'synthetic.png'};h.setFile(file);
  const raw='Key: error.dialog.suspended, args: [990000001,].';let sends=0;
  h.window.WorkspaceV2Media.send=async()=>{sends++;return{ok:false,failure:{category:'suspended',message:raw}};};
  await h.C.sendReply();
  for(const id of ['deliveryFailure','replyStatus']){
    const copy=h.ids.get(id).textContent;
    assert.match(copy,/Диалог MAX приостановлен/);assert.match(copy,/нового сообщения или запуска бота/);
    assert.doesNotMatch(copy,/error\.dialog|990000001|остановил|заблокировал/);
  }
  assert.equal(h.W.S.detail.delivery_failure.message,raw);
  assert.equal(h.ids.get('sendReply').disabled,true);assert.equal(h.ids.get('replyFile').disabled,true);
  assert.equal(h.ids.get('replyText').value,'Unsent synthetic draft');assert.equal(h.getFile(),file);
  await h.C.sendReply();assert.equal(sends,1);assertNoMutations(h);
});
for(const mode of ['detail-error','detail-throw','inbox-throw','render-throw'])test('accepted send remains confirmed after '+mode,async()=>{
  const h=createHarness();await h.start();await h.draft('Confirmed synthetic reply');
  h.setHook((url,r)=>{
    if(r.action==='send')return response({ok:true});
    if(url==='api.php'&&r.action==='detail'){
      if(mode==='detail-error')return response({ok:false},500);
      if(mode==='detail-throw')throw new Error('Synthetic history outage');
    }
    return null;
  });
  if(mode==='inbox-throw')h.window.WorkspaceV2Inbox.load=async()=>{throw new Error('Synthetic Inbox outage');};
  if(mode==='render-throw')h.window.WorkspaceV2LeadCard.render=()=>{throw new Error('Synthetic render failure');};
  await h.C.sendReply();
  assert.match(h.ids.get('replyStatus').textContent,/^Отправлено/);
  assert.doesNotMatch(h.ids.get('replyStatus').textContent,/не подтверждена|Не удалось отправить/);
  assert.equal(h.ids.get('replyText').value,'');assert.equal(h.calls.filter(r=>r.action==='send').length,1);
});
for(const stage of ['send','detail','send_receipt','cancel_send_attempt','file','take'])test('a slow '+stage+' blocks only the original dialogue',async()=>{
  const h=createHarness({mobile:true,inbox:true}),entered=deferred(),held=deferred(),second=deferred();
  h.document.body.classList.add('manager2');
  if(stage==='take')Object.assign(h.conversation,{status:'waiting_manager',manager_id:null});
  await h.start();
  const take=()=>h.ids.get('conversationActions').children.find(b=>b.textContent==='Взять');
  const hold=()=>{entered.resolve();return held.promise};
  if(stage==='file'){h.setFile({name:'fixture.png'});h.window.WorkspaceV2Media.send=hold}
  h.setHook((url,r)=>{
    if(url!=='api.php')return null;
    if(r.conversation_id===101){
      if(r.action===stage)return hold();
      if(r.action==='send')return response({ok:true,attempt:{state:stage==='detail'?'confirmed':'unknown'}});
    }
    if(r.action==='detail'&&r.conversation_id===102)return response({ok:true,conversation:{...h.conversation,id:102,status:'waiting_manager',manager_id:null},messages:[]});
    if(r.action==='take'&&r.conversation_id===102)return second.promise;
  });
  if(stage!=='take')await h.draft('First');
  if(stage==='send_receipt'||stage==='cancel_send_attempt')await h.C.sendReply();
  const first=stage==='take'?take().onclick():h.C.sendReply(stage==='cancel_send_attempt'?stage:undefined);
  await entered.promise;
  assert.equal(h.ids.get('sendReply').disabled,true);
  await h.history.back();
  assert.equal(await h.C.open(102),true);
  assert.equal(take().disabled,false);
  const taking=take().onclick();
  assert.equal(take().disabled,true);
  held.resolve(response({ok:true,conversation:{...h.conversation},messages:[]}));
  await first;
  assert.equal(take().disabled,true,'a late completion cannot release the next Take');
  await take().onclick();
  assert.equal(h.calls.filter(r=>r.action==='take'&&r.conversation_id===102).length,1);
  second.resolve(response({ok:false,error:'owned_elsewhere'},409));await taking;
  assert.equal(h.W.S.current,102);
  assert.match(h.ids.get('conversationLifecycleStatus').children[0].textContent,/другому менеджеру/);
});

for(const outcome of ['confirmed','partial','unconfirmed','edited','other chat'])test('late media caption after navigation: '+outcome,async()=>{
  const h=createHarness(),held=deferred(),entered=deferred();
  await h.start();await h.draft('Caption');h.setFile({name:'fixture.png'});
  h.window.WorkspaceV2Media.send=()=>{entered.resolve();return held.promise};
  const sending=h.C.sendReply();await entered.promise;
  await h.C.open(102);
  if(outcome==='other chat')await h.draft('Caption');
  else await h.C.open(101);
  if(outcome==='edited'){await h.draft('Changed');await h.draft('Caption')}
  h.ids.get('replyStatus').textContent='New feedback';
  held.resolve({ok:!['partial','unconfirmed'].includes(outcome),confirmed_count:1,caption_sent:outcome!=='unconfirmed'});
  await sending;
  const consumed=['confirmed','partial'].includes(outcome);
  assert.equal(h.ids.get('replyText').value,consumed?'':'Caption');
  assert.equal(h.ids.get('replyStatus').textContent,'New feedback');
  if(consumed){await h.C.sendReply();assert.equal(h.calls.some(r=>r.action==='send'),false)}
});

for(const mobile of [false,true])test('pending replies keep independent ownership on return, mobile='+mobile,async()=>{
  const h=createHarness({mobile}),first=deferred(),second=deferred();
  await h.start();await h.draft('First');
  h.setHook((url,r)=>r.action==='send'?(r.conversation_id===101?first:second).promise:null);
  const old=h.C.sendReply();
  await h.C.open(102);
  assert.equal(h.ids.get('replyText').disabled,false);
  assert.equal(h.ids.get('sendReply').disabled,false);
  await h.draft('Second');const next=h.C.sendReply();
  await h.C.open(101);
  assert.equal(h.ids.get('replyText').disabled,true);
  await h.C.sendReply();
  await h.C.open(102);
  first.resolve(response({ok:true}));await old;
  assert.equal(h.ids.get('sendReply').disabled,true);
  assert.equal(h.ids.get('replyText').value,'Second');
  second.resolve(response({ok:true}));await next;
  assert.equal(h.ids.get('sendReply').disabled,false);
  assert.deepEqual(h.calls.filter(r=>r.action==='send').map(r=>[r.conversation_id,r.text]),[[101,'First'],[102,'Second']]);
  assert.equal(h.calls.some(r=>r.action==='send_receipt'),false);
});

test('mobile Back during send leaves the inbox open and Forward reads the confirmed chat once',async()=>{
  const h=createHarness({mobile:true,inbox:true}),held=deferred();
  h.document.body.classList.add('manager2');
  await h.start();await h.draft('First');
  const offset=h.calls.length,reads=()=>h.calls.slice(offset).filter(r=>r.url==='api.php'&&r.action==='detail').length;
  h.setHook((url,r)=>r.action==='send'?held.promise:null);
  const pending=h.C.sendReply();await h.history.back();
  held.resolve(response({ok:true}));await pending;
  assert.equal(h.window.WorkspaceV2Mobile.getScreen(),'inbox');
  assert.equal(h.history.state.screen,'inbox');assert.equal(h.C.getSavedSelection(),0);assert.equal(reads(),0);
  await h.history.forward();await new Promise(setImmediate);
  assert.equal(h.window.WorkspaceV2Mobile.getScreen(),'conversation');
  assert.equal(reads(),1);assert.equal(h.ids.get('replyText').value,'');
  assert.equal(h.calls.filter(r=>r.action==='send').length,1);
});

for(const status of [200,503])test('an earlier transcript cannot undo a Take settled during return '+status,async()=>{
  const h=createHarness({mobile:true,inbox:true}),take=deferred(),read=deferred();
  Object.assign(h.conversation,{status:'waiting_manager',manager_id:null});
  await h.start();
  h.setHook((url,r)=>{
    if(r.action==='take')return take.promise;
    if(url==='api.php'&&r.action==='detail'&&r.conversation_id===101)return read.promise;
    if(r.action==='lifecycle_state')return response({ok:true,conversation_state:{id:101,status:'manager',manager_id:7}});
  });
  const button=()=>h.ids.get('conversationActions').children.find(b=>b.textContent==='Взять');
  const pending=button().onclick();
  await h.history.back();await h.C.open(102);await h.history.back();
  const returning=h.C.open(101);
  take.resolve(response({ok:status===200},status));await pending;
  read.resolve(response({ok:true,conversation:{...h.conversation},messages:[]}));await returning;
  assert.equal(button().disabled,true);
  await button().onclick();
  await h.ids.get('conversationLifecycleStatus').querySelector('button').onclick();
  assert.equal(h.calls.filter(r=>r.action==='take').length,1);
  assert.equal(h.W.S.detail.conversation.manager_id,7);
  assert.equal(h.ids.get('sendReply').disabled,false);
});

test('a late send preflight cannot bypass a newer unconfirmed action',async()=>{
  const h=createHarness(),allow=deferred();
  await h.start();await h.draft('Retain');
  h.window.WorkspaceV2PromiseCalculation={beforeSend:()=>allow.promise,syncContext(){},afterSend(){},nativeResult(){}};
  h.setHook((url,r)=>r.action==='close'?response({ok:false},503):r.action==='send'?response({ok:true}):null);
  const sending=h.C.sendReply();
  await h.ids.get('conversationActions').children.find(b=>b.textContent==='Закрыть обращение').onclick();
  allow.resolve({allow:true});await sending;
  assert.equal(h.calls.filter(r=>r.action==='send').length,0);
  assert.equal(h.ids.get('replyText').value,'Retain');
});

test('a delayed Inbox does not block the next reply or release a newer send',async()=>{
  const h=createHarness();await h.start();await h.draft('First reply');
  const started=deferred(),list=deferred(),sendingAgain=deferred(),secondResult=deferred();
  let listReads=0;
  h.window.WorkspaceV2Inbox.load=async()=>{
    if(++listReads===1){started.resolve();await list.promise;}
  };
  h.setHook((url,r)=>{
    if(r.action!=='send')return null;
    if(r.text==='Second reply'){sendingAgain.resolve();return secondResult.promise;}
    return response({ok:true});
  });
  const first=h.C.sendReply();await started.promise;await new Promise(setImmediate);
  assert.equal(h.ids.get('replyStatus').textContent,'Отправлено');
  assert.equal(h.ids.get('replyText').disabled,false,'the acknowledged send releases the editor before the list');
  assert.equal(h.ids.get('sendReply').disabled,false);
  await h.draft('Second reply');const second=h.C.sendReply();await sendingAgain.promise;
  list.resolve();await first;
  assert.equal(h.ids.get('replyText').disabled,true,'the older list cannot unlock the newer send');
  assert.equal(h.ids.get('replyText').value,'Second reply');
  await h.C.sendReply();assert.equal(h.calls.filter(r=>r.action==='send').length,2);
  secondResult.resolve(response({ok:true}));await second;
  assert.equal(h.ids.get('replyText').disabled,false);assert.equal(listReads,2);
});
test('confirmed readback clears an older uncertain warning without another send',async()=>{
  const h=createHarness();await h.start();await h.draft('Synthetic reply');
  h.setHook((url,r)=>r.action==='send'?response({ok:false,failure:{category:'unknown',message:'Old uncertainty'}},409):null);
  await h.C.sendReply();assert.match(h.ids.get('replyStatus').textContent,/Отправка не подтверждена/);
  h.setHook((url,r)=>r.action==='send_receipt'?response({ok:true,attempt:{state:'confirmed'}}):url==='api.php'&&r.action==='detail'?response({ok:false},500):null);
  await h.C.sendReply();assert.match(h.ids.get('replyStatus').textContent,/^Отправлено/);
  assert.equal(h.ids.get('deliveryFailure').classList.contains('hidden'),true);
  assert.equal(h.calls.filter(r=>r.action==='send').length,1);assert.equal(h.calls.filter(r=>r.action==='send_receipt').length,1);
});
function receiptClock(){
  let id=0;const pending=new Map();
  return{setTimeout(fn,ms){pending.set(++id,{fn,ms});return id},clearTimeout(key){pending.delete(key)},count(ms){return [...pending.values()].filter(x=>x.ms===ms).length},fire(ms){for(const [key,value]of [...pending])if(value.ms===ms){pending.delete(key);value.fn()}}};
}
for(const state of ['unknown','processing'])test('send receipt '+state+' shows completed check and preserves newer text/file without replay',async()=>{
  const clock=receiptClock(),h=createHarness({clock});await h.start();await h.draft('Original uncertain reply');
  h.setHook((url,r)=>r.action==='send'?response({ok:false,attempt:{state:'unknown'}},409):r.action==='send_receipt'?response({ok:true,attempt:{state}}):null);
  await h.C.sendReply();const before=h.ids.get('replyStatus').textContent;
  await h.draft('Newer unsent reply');const file={name:'retained.png'};h.setFile(file);await h.C.sendReply();
  assert.notEqual(h.ids.get('replyStatus').textContent,before);assert.match(h.ids.get('replyStatus').textContent,state==='processing'?/Проверили: отправка отмечена как незавершённая\. Окончательного результата пока нет\./:/Проверили: результат исходной отправки пока неизвестен/);
  assert.equal(h.ids.get('replyText').value,'Newer unsent reply');assert.equal(h.getFile(),file);assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');assert.equal(h.ids.get('sendReply').disabled,false);assert.equal(clock.count(20000),0);
  const send=h.calls.filter(r=>r.action==='send'),read=h.calls.filter(r=>r.action==='send_receipt');assert.equal(send.length,1);assert.equal(read.length,1);assert.equal(read[0].operation_id,send[0].operation_id);assert.equal(h.calls.some(r=>r.action==='cancel_send_attempt'),false);
});
for(const mode of ['forbidden','unavailable','invalid_json','network','missing_receipt','unknown_state','failed_typed_receipt'])test('send receipt '+mode+' shows failed check and retains original operation',async()=>{
  const clock=receiptClock(),h=createHarness({clock});await h.start();await h.draft('Uncertain reply');
  h.setHook((url,r)=>{
    if(r.action==='send')return response({ok:false,attempt:{state:'unknown'}},409);
    if(r.action!=='send_receipt')return null;
    if(mode==='network')throw new Error('Synthetic network outage');
    if(mode==='invalid_json')return{ok:true,status:200,json:async()=>{throw new Error('Synthetic malformed JSON')}};
    if(mode==='forbidden')return response({ok:false,error:'forbidden'},403);
    if(mode==='unavailable')return response({ok:false,error:'send_attempt_unavailable'},503);
    if(mode==='failed_typed_receipt')return response({ok:true,attempt:{state:'confirmed'}},500);
    return response(mode==='unknown_state'?{ok:true,attempt:{state:'unexpected'}}:{ok:true});
  });
  await h.C.sendReply();const before=h.ids.get('replyStatus').textContent;await h.C.sendReply();
  const text=h.ids.get('replyStatus').textContent;assert.notEqual(text,before);assert.match(text,/^Не удалось проверить отправку/);assert.doesNotMatch(text,/^Отправлено|^Проверили:/);
  assert.match(text,mode==='forbidden'?/Нет доступа/:['unavailable','failed_typed_receipt'].includes(mode)?/Сервер временно недоступен/:mode==='network'?/Нет связи с сервером/:/Сервер вернул неполный ответ/);
  assert.equal(h.ids.get('replyText').value,'Uncertain reply');assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');assert.equal(h.ids.get('sendReply').disabled,false);assert.equal(clock.count(20000),0);
  const send=h.calls.filter(r=>r.action==='send'),read=h.calls.filter(r=>r.action==='send_receipt');assert.equal(send.length,1);assert.equal(read.length,1);assert.equal(read[0].operation_id,send[0].operation_id);assert.equal(h.calls.some(r=>r.action==='cancel_send_attempt'),false);
});
for(const lateStatus of [200,401])test('a silent original text send releases only the UI and reconciles the same operation after reload: '+lateStatus,async()=>{
  const clock=receiptClock(),storageValues=new Map(),storage={getItem:k=>storageValues.get(k)||null,setItem:(k,v)=>storageValues.set(k,String(v)),removeItem:k=>storageValues.delete(k)};
  const h=createHarness({clock,storage});await h.start();await h.draft('Still my draft');
  const entered=deferred(),held=deferred();let writeSignal;
  h.setHook((url,r,options)=>{if(r.action==='send'){writeSignal=options.signal;entered.resolve();return held.promise}return null;});
  const first=h.C.sendReply();await entered.promise;
  assert.equal(writeSignal,undefined,'the client cannot cancel a dispatched message');
  assert.equal(clock.count(20000),1,'a stalled original send must expose the existing receipt check');
  clock.fire(20000);await first;
  assert.match(h.ids.get('replyStatus').textContent,/Отправка не подтверждена/);
  assert.equal(h.ids.get('sendReply').disabled,false);assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');
  await h.draft('New draft after timeout');
  const id=h.calls.find(r=>r.action==='send').operation_id;
  held.resolve(response({ok:lateStatus===200,attempt:{state:'confirmed'}},lateStatus));await new Promise(setImmediate);
  assert.equal(h.W.S.authExpired,false);assert.equal(h.ids.get('replyText').value,'New draft after timeout');
  const reload=createHarness({clock,storage});await reload.start();
  reload.setHook((url,r)=>r.action==='send_receipt'?response({ok:true,attempt:{state:'confirmed'}}):null);
  assert.equal(reload.ids.get('sendReply').textContent,'Проверить отправку');await reload.C.sendReply();
  assert.equal(reload.calls.filter(r=>r.action==='send_receipt').length,1);assert.equal(reload.calls.find(r=>r.action==='send_receipt').operation_id,id);
  assert.equal(reload.calls.filter(r=>r.action==='send').length,0);assert.equal(h.calls.filter(r=>r.action==='send').length,1);
  assert.equal(reload.ids.get('replyText').value,'New draft after timeout');assert.equal(clock.count(20000),0);
});
for(const lateStatus of [200,401])test('send receipt timeout ignores late '+lateStatus+' without changing a newer check or draft',async()=>{
  const clock=receiptClock(),h=createHarness({clock});await h.start();await h.draft('Uncertain reply');
  const old=deferred(),next=deferred(),entered=deferred(),nextEntered=deferred();let reads=0,signal;
  h.setHook((url,r,options)=>{
    if(r.action==='send')return response({ok:false,attempt:{state:'unknown'}},409);
    if(r.action==='send_receipt'){if(++reads===1){signal=options.signal;entered.resolve();return old.promise}nextEntered.resolve();return next.promise}
    return null;
  });
  await h.C.sendReply();assert.equal(clock.count(20000),0,'Original send has no new read deadline');
  const first=h.C.sendReply();await entered.promise;assert.ok(signal instanceof AbortSignal);assert.equal(signal.aborted,false);assert.equal(clock.count(20000),1);
  await h.C.sendReply();assert.equal(reads,1,'Pending native read suppresses a duplicate click');
  clock.fire(20000);await first;assert.equal(signal.aborted,true);assert.match(h.ids.get('replyStatus').textContent,/Сервер не ответил за 20 секунд/);assert.equal(h.ids.get('sendReply').disabled,false);assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');
  await h.draft('Newer reply after timeout');const second=h.C.sendReply();await nextEntered.promise;const currentFeedback=h.ids.get('replyStatus').textContent;
  old.resolve(response(lateStatus===200?{ok:true,attempt:{state:'confirmed'}}:{ok:false,error:'unauthorized'},lateStatus));await new Promise(setImmediate);
  assert.equal(h.W.S.authExpired,false);assert.equal(h.ids.get('replyText').value,'Newer reply after timeout');assert.equal(h.ids.get('replyStatus').textContent,currentFeedback);assert.equal(h.ids.get('sendReply').disabled,true);assert.equal(clock.count(20000),1);
  next.resolve(response({ok:true,attempt:{state:'unknown'}}));await second;assert.match(h.ids.get('replyStatus').textContent,/^Проверили:/);assert.equal(h.ids.get('sendReply').disabled,false);assert.equal(clock.count(20000),0);
  const send=h.calls.filter(r=>r.action==='send'),receipts=h.calls.filter(r=>r.action==='send_receipt');assert.equal(send.length,1);assert.equal(receipts.length,2);assert.ok(receipts.every(r=>r.operation_id===send[0].operation_id));assert.equal(h.calls.some(r=>r.action==='cancel_send_attempt'),false);
});
test('send receipt failure survives same-account reload without creating another send',async()=>{
  const h=createHarness();await h.start();await h.draft('Pending after reload');h.setHook((url,r)=>r.action==='send'?response({ok:false,attempt:{state:'unknown'}},409):r.action==='send_receipt'?response({ok:false,error:'send_attempt_unavailable'},503):null);
  await h.C.sendReply();await h.C.sendReply();const operation=h.calls.find(r=>r.action==='send').operation_id;
  const next=createHarness({storage:h.storage});await next.start();next.setHook((url,r)=>r.action==='send_receipt'?response({ok:true,attempt:{state:'unknown'}}):null);await next.C.sendReply();
  assert.equal(next.calls.some(r=>r.action==='send'||r.action==='cancel_send_attempt'),false);assert.equal(next.calls.find(r=>r.action==='send_receipt').operation_id,operation);assert.equal(next.ids.get('replyText').value,'Pending after reload');assert.match(next.ids.get('replyStatus').textContent,/^Проверили:/);
});
test('send receipt deadline never applies to explicit cancellation or repeats it',async()=>{
  const clock=receiptClock(),h=createHarness({clock});await h.start();await h.draft('Uncertain reply');const cancellation=deferred(),entered=deferred();let signal;
  h.setHook((url,r,options)=>r.action==='send'?response({ok:false,attempt:{state:'unknown'}},409):r.action==='send_receipt'?response({ok:true,attempt:{state:'not_found'}}):r.action==='cancel_send_attempt'?(signal=options.signal,entered.resolve(),cancellation.promise):null);
  await h.C.sendReply();await h.C.sendReply();const pending=h.C.sendReply('cancel_send_attempt');await entered.promise;assert.equal(clock.count(20000),0);assert.equal(signal,undefined);clock.fire(20000);await h.C.sendReply('cancel_send_attempt');
  assert.equal(h.calls.filter(r=>r.action==='cancel_send_attempt').length,1);cancellation.resolve(response({ok:true,attempt:{state:'cancelled'}}));await pending;assert.equal(h.ids.get('sendReply').textContent,'Отправить');assert.equal(h.ids.get('replyText').value,'Uncertain reply');assert.equal(h.calls.filter(r=>r.action==='send').length,1);
});
for(const category of ['provider_rejected','connection_unavailable'])for(const fromReceipt of [false,true])test(category+' from '+(fromReceipt?'receipt':'send')+' states non-delivery without raw provider text or replay',async()=>{
  const h=createHarness();await h.start();await h.draft('Rejected reply');const failure={category,message:'Synthetic raw private provider text'};
  h.setHook((url,r)=>r.action==='send'?response(fromReceipt?{ok:false,attempt:{state:'unknown'}}:{ok:false,attempt:{state:'rejected'},failure},409):r.action==='send_receipt'?response({ok:true,attempt:{state:'rejected'},failure}):null);
  await h.C.sendReply();if(fromReceipt)await h.C.sendReply();
  assert.equal(h.ids.get('replyText').value,'Rejected reply');assert.equal(h.ids.get('sendReply').textContent,'Отправить');assert.equal(h.ids.get('sendReply').disabled,false);
  for(const id of ['replyStatus','deliveryFailure']){assert.match(h.ids.get(id).textContent,category==='provider_rejected'?/Мессенджер отклонил сообщение\. Оно не отправлено/:/Сообщение не отправлено: подключение бота недоступно\. Черновик сохранён\./);assert.doesNotMatch(h.ids.get(id).textContent,/Synthetic raw|не подтверждена/)}
  assert.equal(h.calls.filter(r=>r.action==='send').length,1);assert.equal(h.calls.filter(r=>r.action==='send_receipt').length,fromReceipt?1:0);
});
test('successful send and refresh reports sent without inferring client reading',async()=>{
  const h=createHarness();await h.start();await h.draft('Synthetic text');h.setHook((url,r)=>r.action==='send'?response({ok:true}):null);
  await h.C.sendReply();assert.equal(h.ids.get('replyStatus').textContent,'Отправлено');
  const sends=h.calls.filter(r=>r.action==='send');assert.equal(sends.length,1);assert.equal(sends[0].conversation_id,101);assert.equal(sends[0].text,'Synthetic text');
  assert.equal(h.W.S.detail.messages.length,0); // no invented message/receipt in history
});
test('late confirmed send after navigation cannot clear another draft or set its status',async()=>{
  const h=createHarness();await h.start();await h.draft('Old draft');const pending=deferred(),entered=deferred();
  h.setHook((url,r)=>r.action==='send'?(entered.resolve(),pending.promise):null);
  const sending=h.C.sendReply();await entered.promise;await h.C.open(102);await h.draft('New conversation draft');
  h.ids.get('replyStatus').textContent='New conversation feedback';pending.resolve(response({ok:true}));await sending;
  assert.equal(h.W.S.current,102);assert.equal(h.ids.get('replyText').value,'New conversation draft');assert.equal(h.ids.get('replyStatus').textContent,'New conversation feedback');
});
test('late send after reauthentication cannot display old-account feedback',async()=>{
  const h=createHarness();await h.start();await h.draft('Old draft');const pending=deferred(),entered=deferred();
  h.setHook((url,r)=>r.action==='send'?(entered.resolve(),pending.promise):null);
  const sending=h.C.sendReply();await entered.promise;h.W.showAuthRecovery();h.setHook(null);await h.login();await h.draft('Recovered draft');
  h.ids.get('replyStatus').textContent='Recovered feedback';pending.resolve(response({ok:true}));await sending;
  assert.equal(h.ids.get('replyText').value,'Recovered draft');assert.equal(h.ids.get('replyStatus').textContent,'Recovered feedback');
});
test('newer navigation during post-send refresh owns the new screen and draft',async()=>{
  const h=createHarness();await h.start();await h.draft('Old draft');const pending=deferred(),entered=deferred();
  h.setHook((url,r)=>r.action==='send'?response({ok:true}):url==='api.php'&&r.action==='detail'&&r.conversation_id===101?(entered.resolve(),pending.promise):null);
  const sending=h.C.sendReply();await entered.promise;await h.C.open(102);await h.draft('New draft');h.ids.get('replyStatus').textContent='New feedback';
  pending.resolve(response({ok:false},500));await sending;
  assert.equal(h.W.S.current,102);assert.equal(h.ids.get('replyText').value,'New draft');assert.equal(h.ids.get('replyStatus').textContent,'New feedback');
});

for(const mode of ['navigation','new-session'])test('late rejected send cannot paint '+mode+' feedback',async()=>{
  const h=createHarness();await h.start();await h.draft('Old draft');const pending=deferred(),entered=deferred();
  h.setHook((url,r)=>r.action==='send'?(entered.resolve(),pending.promise):null);
  const sending=h.C.sendReply();await entered.promise;
  if(mode==='navigation')await h.C.open(102);
  else{h.W.showAuthRecovery();h.setHook(null);await h.login();}
  await h.draft('Current draft');h.ids.get('replyStatus').textContent='Current feedback';
  pending.resolve(response({ok:false,error_message:'Stale refusal',failure:{category:'blocked',message:'Stale refusal'}},409));await sending;
  assert.equal(h.ids.get('replyText').value,'Current draft');assert.equal(h.ids.get('replyStatus').textContent,'Current feedback');
  assert.notEqual(h.W.S.detail.delivery_failure?.message,'Stale refusal');
});

async function run({taskDraftOnly=false}={}){const selected=taskDraftOnly?cases.filter(item=>item.name.startsWith('task draft ')):cases;let failed=0;for(const item of selected){try{await item.run();console.log('PASS '+item.name)}catch(e){failed++;console.error('FAIL '+item.name+'\n'+e.stack)}}console.log(`TOTAL ${selected.length} | FAIL ${failed}`);return failed}
module.exports={createHarness,response,deferred,hidden,assertNoMutations,run};
if(require.main===module)run({taskDraftOnly:process.argv.includes('--task-draft-only')}).then(failed=>{process.exitCode=failed?1:0}).catch(error=>{console.error(error.stack);process.exitCode=1});
