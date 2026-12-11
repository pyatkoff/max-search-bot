const assert=require('node:assert/strict');
const {createHarness,response,deferred,hidden,assertNoMutations}=require('./run_manager_reauth_composer_behavior_regression.js');
const cases=[];
const test=(name,run)=>cases.push({name,run});
const first={id:1,sender_type:'customer',text:'Synthetic first message',created_at:'2026-09-06 21:00:00'};
const next={id:2,sender_type:'customer',text:'Synthetic arriving message',created_at:'2026-09-06 21:01:00'};
const flush=async()=>{for(let i=0;i<40;i++)await Promise.resolve()};
function storage(){const values=new Map();return{getItem:key=>values.get(key)||null,setItem:(key,value)=>values.set(key,value),removeItem:key=>values.delete(key)}}
async function setup(options={}){
 const h=createHarness({inbox:true,storage:storage(),...options});let messages=[first],conversation=h.conversation,failure=null,hook=null,handoff=null;
 const contextRoot=h.document.createElement('div');contextRoot.id='handoffContext';contextRoot.hidden=true;h.ids.get('conversationZone').appendChild(contextRoot);
 if(options.reconcileMessages){const box=h.ids.get('messages');box.removeChild=node=>{assert.equal(node.parentNode,box);node.remove();return node};}
 h.setHook((url,r)=>{
   const intercepted=hook?.(url,r);if(intercepted)return intercepted;
   if(url==='api.php'&&r.action==='detail')return response({ok:true,conversation:{...conversation,id:r.conversation_id},messages,delivery_failure:failure,handoff_context:handoff});
   if(url==='pipeline-api.php'&&r.action==='list')return response({ok:true,conversations:[{...conversation,last_text:messages.at(-1)?.text}]});
 });
 await h.start();
 return Object.assign(h,{arrive(value=[first,next]){messages=value},handoff(value){handoff=value},ownership(value){conversation={...conversation,...value}},failure(value){failure=value},intercept(value){hook=value}});
}
const detailCount=h=>h.calls.filter(r=>r.url==='api.php'&&r.action==='detail').length;
const countRequests=h=>h.calls.filter(r=>r.action==='counts').length;

test('opening a long owned chat positions the latest message after the composer becomes visible',async()=>{
 const h=createHarness(),box=h.ids.get('messages');let top=0;
 Object.defineProperties(box,{
   scrollHeight:{get:()=>2000},clientHeight:{get:()=>hidden(h)?700:550},
   scrollTop:{get:()=>top,set:value=>{top=Math.max(0,Math.min(value,2000-box.clientHeight))}}
 });
 await h.start();assert.equal(hidden(h),false);
 assert.equal(box.scrollHeight-box.clientHeight-box.scrollTop,0);
 assertNoMutations(h);
});

test('canonical 15-second Inbox timer displays an arriving message without reopening or touching edits',async()=>{
 const h=await setup();await h.draft('Synthetic unsent reply');const file={name:'synthetic.png'};h.setFile(file);
 const lead=h.W.S.detail.lead;let leadRenders=0;h.window.WorkspaceV2LeadCard.render=()=>leadRenders++;
 h.ids.get('replyText').selectionStart=3;h.ids.get('replyText').selectionEnd=8;
 h.ids.get('replyStatus').textContent='Existing send feedback';h.ids.get('conversationLoadStatus').textContent='Existing action feedback';
 const generation=h.C.getOpenGeneration(),count=detailCount(h),pipelineCount=h.calls.filter(r=>r.url==='pipeline-api.php'&&r.action==='detail').length;
 assert.equal(h.timers.length,1);assert.equal(h.timers[0].ms,15000);h.arrive();h.timers[0].fn();await flush();
 assert.equal(detailCount(h),count+1);assert.equal(h.W.S.detail.messages.at(-1).id,2);assert.equal(h.W.S.current,101);assert.equal(h.C.getOpenGeneration(),generation);
 assert.equal(h.ids.get('replyText').value,'Synthetic unsent reply');assert.equal(h.ids.get('replyText').selectionStart,3);assert.equal(h.ids.get('replyText').selectionEnd,8);assert.equal(h.getFile(),file);
 assert.equal(h.W.S.detail.lead,lead);assert.equal(leadRenders,0);assert.equal(h.calls.filter(r=>r.url==='pipeline-api.php'&&r.action==='detail').length,pipelineCount);
 assert.equal(h.ids.get('replyStatus').textContent,'Existing send feedback');assert.equal(h.ids.get('conversationLoadStatus').textContent,'Existing action feedback');assertNoMutations(h);
});

test('focus and visible-tab events use the existing refresh path; hidden tabs make no requests',async()=>{
 const h=await setup();h.arrive();h.events.get('focus')();await flush();assert.equal(h.W.S.detail.messages.length,2);
 h.document.visibilityState='hidden';const count=h.calls.length;h.events.get('focus')();h.documentEvents.get('visibilitychange')();assert.equal(await h.C.refreshVisible(),false);await flush();assert.equal(h.calls.length,count);
 h.arrive([first,next,{...next,id:3}]);h.document.visibilityState='visible';h.documentEvents.get('visibilitychange')();await flush();assert.equal(h.W.S.detail.messages.length,3);
});

for(const mobile of [false,true])test('open chat updates on consecutive ticks while one Inbox is still pending, mobile='+mobile,async()=>{
 const h=await setup({mobile}),pending=deferred();
 let now=Date.now();h.loadAsset('manager-time.js',{Date:class extends Date{static now(){return now}}});
 h.intercept((url,r)=>r.action==='list'?pending.promise:null);
 await h.draft('Keep editing');const file={name:'keep.txt'};h.setFile(file);
 const lists=listCount(h),details=detailCount(h),counts=countRequests(h);
 try{
  h.arrive();h.timers[0].fn();await flush();
  assert.equal(h.W.S.detail.messages.at(-1).id,2,'the first update waits for the Inbox');
  h.events.get('focus')();h.documentEvents.get('visibilitychange')();await flush();
  assert.equal(detailCount(h),details+1);
  now+=15000;h.arrive([first,next,{...next,id:3}]);h.timers[0].fn();await flush();
  assert.equal(h.W.S.detail.messages.at(-1).id,3,'the next tick waits for the same Inbox');
  assert.equal(detailCount(h),details+2);assert.equal(listCount(h),lists+1);assert.equal(countRequests(h),counts);
  assert.equal(h.ids.get('replyText').value,'Keep editing');assert.equal(h.getFile(),file);assertNoMutations(h);
 }finally{pending.resolve(response({ok:true,conversations:[h.conversation]}));await flush()}
 assert.equal(detailCount(h),details+2,'a late list must not trigger another chat read');
 assert.equal(countRequests(h),counts+1);
});

test('Inbox failure leaves the authorized active chat usable and counts untouched',async()=>{
 const h=await setup(),counts=countRequests(h);
 h.intercept((url,r)=>r.action==='list'?response({ok:false},500):null);
 h.arrive();h.timers[0].fn();await flush();
 assert.equal(h.W.S.detail.messages.at(-1).id,2);assert.equal(countRequests(h),counts);
 assert.equal(h.window.WorkspaceV2Inbox.getLoadedSelectionStatus(),'unavailable');
 assert.equal(hidden(h),false);assertNoMutations(h);
});

test('access loss in chat locks the composer before the held list completes',async()=>{
 const h=await setup(),pending=deferred();
 await h.draft('Private draft');h.setFile({name:'own.txt'});
 h.intercept((url,r)=>r.action==='list'?pending.promise:url==='api.php'&&r.action==='detail'?response({ok:false},403):null);
 try{
  h.timers[0].fn();await flush();
  assert.equal(h.ids.get('sendReply').disabled,true);assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null);
 }finally{pending.resolve(response({ok:true,conversations:[]}));await flush()}
 assert.equal(h.ids.get('sendReply').disabled,true);assertNoMutations(h);
});

test('Inbox session expiry fences a concurrent chat response and does not refresh counts',async()=>{
 const h=await setup(),list=deferred(),chat=deferred(),counts=countRequests(h),details=detailCount(h);
 h.intercept((url,r)=>r.action==='list'?list.promise:url==='api.php'&&r.action==='detail'?chat.promise:null);
 try{
  h.timers[0].fn();await flush();assert.equal(detailCount(h),details+1);
  list.resolve(response({ok:false},401));await flush();assert.equal(h.W.S.authExpired,true);
 }finally{list.resolve(response({ok:false},401));chat.resolve(response({ok:true,conversation:h.conversation,messages:[first,next]}));await flush()}
 assert.ok((h.W.S.detail?.messages||[]).every(m=>m.id!==2));assert.equal(countRequests(h),counts);assertNoMutations(h);
});

test('mobile inbox and lead overlay never fetch read-marking detail; transcript does',async()=>{
 const h=await setup({mobile:true});h.arrive();h.window.WorkspaceV2Mobile.showInbox({historyMode:'none'});let count=detailCount(h);
 assert.equal(await h.C.refreshVisible(),false);assert.equal(detailCount(h),count);
 h.window.WorkspaceV2Mobile.showLead({historyMode:'none'});assert.equal(await h.C.refreshVisible(),false);assert.equal(detailCount(h),count);
 h.window.WorkspaceV2Mobile.conversationOpened(101,{historyMode:'none'});assert.equal(await h.C.refreshVisible(),true);assert.equal(h.W.S.detail.messages.length,2);
});

test('unchanged history retains its DOM and media nodes; same-id synthetic summary text can refresh',async()=>{
 const h=await setup();const box=h.ids.get('messages'),fragment=box.children[0];assert.equal(await h.C.refreshVisible(),true);assert.equal(box.children[0],fragment);
 h.arrive([{id:0,sender_type:'ai',text:'Synthetic summary A'}]);await h.C.refreshVisible();const summary=box.children[0];h.arrive([{id:0,sender_type:'ai',text:'Synthetic summary B'}]);await h.C.refreshVisible();assert.notEqual(box.children[0],summary);assert.equal(h.W.S.detail.messages[0].text,'Synthetic summary B');
});

test('Manager2 author-only refresh preserves the retained transcript, draft file caret and focus',async()=>{
 const h=await setup({reconcileMessages:true}),box=h.ids.get('messages');h.document.body.classList.add('manager2');
 const one={...first,direction:'outbound',sender_type:'manager',author:{manager_id:8,name:'Елена'}},two={...next,direction:'outbound',sender_type:'manager',author:{manager_id:8,name:'Елена'}};
 h.ownership({manager_name:'Текущий ответственный'});h.arrive([one,two]);await h.C.refreshVisible();
 const [row,following]=box.children,body=row.querySelector('.msgBody'),caption=row.querySelector('.messageSender'),audio=trackedMedia(h,row,'audio');
 assert.equal(caption.textContent,'Елена');assert.equal(following.querySelector('.messageSender').hidden,true);
 await h.draft('Сохранённый ответ');const file={name:'synthetic-author.txt'};h.setFile(file);const reply=h.ids.get('replyText');reply.selectionStart=2;reply.selectionEnd=7;h.document.activeElement=reply;
 const count=detailCount(h),lead=h.W.S.detail.lead,generation=h.C.getOpenGeneration();
 h.arrive([{...one,author:{manager_id:8,name:'Елена Смирнова'}},{...two,author:{manager_id:9,name:'Елена Смирнова'}}]);assert.equal(await h.C.refreshVisible(),true);
 assert.equal(detailCount(h),count+1);assert.equal(box.children[0],row);assert.equal(box.children[1],following);assert.equal(row.querySelector('.msgBody'),body);assert.equal(row.querySelector('.messageSender'),caption);
 assert.equal(caption.textContent,'Елена Смирнова');assert.equal(caption.hidden,false);assert.equal(following.querySelector('.messageSender').hidden,false,'An author change starts a new group');
 assert.equal(audio.isConnected,true);assert.equal(audio.currentTime,42);assert.equal(audio.playing,true);assert.equal(audio.pauses,0);assert.equal(audio.loads,0);
 assert.equal(reply.value,'Сохранённый ответ');assert.equal(h.getFile(),file);assert.equal(reply.selectionStart,2);assert.equal(reply.selectionEnd,7);assert.equal(h.document.activeElement,reply);assert.equal(h.W.S.detail.lead,lead);assert.equal(h.C.getOpenGeneration(),generation);assertNoMutations(h);
});

test('handoff changes without message changes preserve transcript, draft, disclosure and focusable DOM',async()=>{
 const h=await setup(),root=h.ids.get('handoffContext'),row=h.ids.get('messages').firstChild;
 await h.draft('Unsent reply');h.handoff({summary:'Customer request A',guidance:'Internal guidance',attachments:[]});
 assert.equal(await h.C.refreshVisible(),true);assert.equal(root.hidden,false);assert.equal(h.ids.get('messages').firstChild,row);
 const details=root.firstChild,title=details.firstChild;details.open=true;
 h.handoff({summary:'Customer request B <script>literal</script>',guidance:'Updated guidance',attachments:[]});
 await h.C.refreshVisible();assert.equal(root.firstChild,details);assert.equal(details.firstChild,title);assert.equal(details.open,true);
 assert.equal(root.querySelector('.handoffContextSummary').textContent,'Customer request B <script>literal</script>');
 assert.equal(root.querySelector('.handoffContextGuidance').textContent,'Updated guidance');assert.equal(root.querySelector('script'),null);
 assert.equal(h.ids.get('messages').firstChild,row);assert.equal(h.W.S.detail.messages.length,1);assert.equal(h.ids.get('replyText').value,'Unsent reply');
 h.C.renderMessages(h.W.S.detail.messages,{preserveScroll:true,prepend:true});assert.equal(root.firstChild,details,'Rendering older history must not replace the latest context');
 h.handoff(null);await h.C.refreshVisible();assert.equal(root.hidden,true);assert.equal(root.children.length,0);assertNoMutations(h);
});

test('pending navigation hides old handoff and late refresh cannot restore it in a new conversation',async()=>{
 const h=await setup(),root=h.ids.get('handoffContext');h.handoff({summary:'Old private request',attachments:[]});await h.C.refreshVisible();
 const old=deferred(),navigation=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?(r.conversation_id===101?old.promise:navigation.promise):null);
 const refreshing=h.C.refreshVisible();await flush();const opening=h.C.open(102);assert.equal(root.hidden,true);assert.equal(root.children.length,0);
 navigation.resolve(response({ok:true,conversation:{...h.conversation,id:102},messages:[next],handoff_context:{summary:'New request',attachments:[]}}));await opening;
 const details=root.firstChild;old.resolve(response({ok:true,conversation:h.conversation,messages:[first],handoff_context:{summary:'Stale private request',attachments:[]}}));await refreshing;
 assert.equal(root.firstChild,details);assert.equal(root.querySelector('.handoffContextSummary').textContent,'New request');assertNoMutations(h);
});

for(const boundary of ['auth','identity','access','denied-refresh'])test('handoff is removed at '+boundary+' boundary',async()=>{
 const h=await setup(),root=h.ids.get('handoffContext');h.handoff({summary:'Private request',attachments:[]});await h.C.refreshVisible();assert.equal(root.hidden,false);
 if(boundary==='auth')h.W.showAuthRecovery();
 else if(boundary==='identity')h.C.resetForIdentityChange();
 else if(boundary==='access')h.C.invalidateMessageAccess();
 else{h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:false},403):null);await h.C.refreshVisible();}
 assert.equal(root.hidden,true);assert.equal(root.children.length,0);assertNoMutations(h);
});

test('new media controls initialize against the complete reconciled transcript',async()=>{
 const h=await setup({reconcileMessages:true}),box=h.ids.get('messages'),create=h.document.createElement.bind(h.document),activated=[];
 h.document.createElement=tag=>{
  const node=create(tag);if(['audio','video'].includes(tag)){let controls=false;Object.defineProperty(node,'controls',{get:()=>controls,set:value=>{controls=value;if(value)activated.push({node,connected:node.isConnected,rows:box.children.length})}})}return node;
 };
 h.arrive([{...first,attachments:[{type:'audio',url:'synthetic-audio'}]},{...next,attachments:[{type:'video',url:'synthetic-video'}]}]);await h.C.refreshVisible();
 assert.equal(activated.length,2);for(const item of activated){assert.equal(item.connected,true,'Native controls need the connected final transcript');assert.equal(item.rows,2);assert.equal(item.node.controls,true)}
 const players=activated.map(item=>item.node);await h.C.refreshVisible();assert.equal(activated.length,2,'Unchanged players must not reinitialize');assert.ok(players.every(node=>node.isConnected));assertNoMutations(h);
});

function trackedMedia(h,row,tag){
 const media=h.document.createElement(tag);media.setAttribute('src','synthetic-'+tag);media.currentTime=42;media.playing=true;media.onerror=()=>{};
 media.pauses=0;media.loads=0;media.pause=()=>{assert.equal(media.isConnected,true);media.pauses++;media.playing=false};media.load=()=>{assert.equal(media.src,undefined);media.loads++};row.appendChild(media);return media;
}
function assertRetired(media){assert.equal(media.pauses,1);assert.equal(media.loads,1);assert.equal(media.playing,false);assert.equal(media.src,undefined);assert.equal(media.onerror,null);assert.equal(media.isConnected,false)}
test('unchanged handoff media survives summary refresh and is retired when context disappears',async()=>{
 const h=await setup(),root=h.ids.get('handoffContext');h.handoff({summary:'First request',attachments:[]});await h.C.refreshVisible();
 const mediaRoot=root.querySelector('.handoffContextContent').children[2],audio=trackedMedia(h,mediaRoot,'audio');
 h.handoff({summary:'Updated request',attachments:[]});await h.C.refreshVisible();
 assert.equal(audio.isConnected,true);assert.equal(audio.playing,true);assert.equal(audio.pauses,0);
 h.handoff(null);await h.C.refreshVisible();assertRetired(audio);assertNoMutations(h);
});
test('switching conversations retires detached audio and video without touching retained players',async()=>{
 const h=await setup({reconcileMessages:true}),row=h.ids.get('messages').firstChild,audio=trackedMedia(h,row,'audio'),video=trackedMedia(h,row,'video');
 await h.C.open(102);assertRetired(audio);assertRetired(video);assert.equal(h.W.S.current,102);assertNoMutations(h);
});
test('refresh and failed navigation preserve the same loaded native media',async()=>{
 const h=await setup({reconcileMessages:true}),row=h.ids.get('messages').firstChild,audio=trackedMedia(h,row,'audio');h.arrive();await h.C.refreshVisible();
 h.intercept((url,r)=>url==='api.php'&&r.action==='detail'&&r.conversation_id===102?response({ok:false},500):null);assert.equal(await h.C.open(102),false);
 assert.equal(h.ids.get('messages').firstChild,row);assert.equal(audio.isConnected,true);assert.equal(audio.playing,true);assert.equal(audio.currentTime,42);assert.equal(audio.src,'synthetic-audio');assert.equal(audio.pauses,0);assert.equal(audio.loads,0);assertNoMutations(h);
});
test('replaced message media is retired while its unchanged neighbour keeps playing',async()=>{
 const h=await setup({reconcileMessages:true});h.arrive();await h.C.refreshVisible();const box=h.ids.get('messages'),old=trackedMedia(h,box.children[0],'audio'),retained=trackedMedia(h,box.children[1],'video');
 h.arrive([{...first,text:'Corrected synthetic first message'},next]);await h.C.refreshVisible();assertRetired(old);assert.equal(retained.isConnected,true);assert.equal(retained.playing,true);assert.equal(retained.pauses,0);assert.equal(retained.loads,0);assertNoMutations(h);
});
test('identity reset releases old transcript media',async()=>{
 const h=await setup(),audio=trackedMedia(h,h.ids.get('messages').firstChild,'audio');h.C.resetForIdentityChange();assertRetired(audio);assertNoMutations(h);
});
for(const atBottom of [false,true])test(atBottom?'new messages follow an already-bottom transcript':'new messages preserve earlier-history reading position',async()=>{
 const h=await setup(),box=h.ids.get('messages');box.scrollHeight=1000;box.clientHeight=100;box.scrollTop=atBottom?900:150;
 const replace=box.replaceChildren.bind(box);box.replaceChildren=(...nodes)=>{replace(...nodes);box.scrollHeight=1200};h.arrive();await h.C.refreshVisible();assert.equal(box.scrollTop,atBottom?1200:150);
});

test('only one visible refresh runs while its protected detail is pending',async()=>{
 const h=await setup(),pending=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?pending.promise:null);const count=detailCount(h),firstRefresh=h.C.refreshVisible();await flush();assert.equal(await h.C.refreshVisible(),false);assert.equal(detailCount(h),count+1);
 pending.resolve(response({ok:true,conversation:h.conversation,messages:[first,next]}));assert.equal(await firstRefresh,true);
});

for(const mode of ['resume','push','hidden','logout','session','forbidden','failure','unassigned','legacy'])test('a stale tab read follows up only in its visible owned chat: '+mode,async()=>{
 const h=await setup(),pending=deferred(),before=detailCount(h),lists=listCount(h);
 let reads=0;
 h.window.WorkspaceV2ReplyEditor={captureGhostRead:()=>{const stale=++reads===1;return ()=>mode==='legacy'?new WeakMap():stale}};
 h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?pending.promise:null);
 const poll=h.C.refreshVisible();await flush();
 if(mode==='push')assert.equal(h.C.refreshFromPush(h.C.capturePushTarget(),2),true);
 assert.equal(await h.C.refreshVisible(),false);
 assert.equal(detailCount(h),before+1);
 if(mode==='hidden')h.document.visibilityState='hidden';
 if(mode==='logout')h.W.S.logoutPending=true;
 if(mode==='session')h.W.S.authGeneration++;
 const conversation=mode==='unassigned'?{...h.conversation,manager_id:999}:h.conversation;
 h.intercept(null);h.arrive();
 pending.resolve(mode==='failure'||mode==='forbidden'?response({ok:false},mode==='failure'?500:403):response({ok:true,conversation,messages:[first]}));
 await poll;await flush();
 const resume=mode==='resume'||mode==='push';
 assert.equal(detailCount(h),before+(resume?2:1));assert.equal(listCount(h),lists);
 if(resume)assert.equal(h.W.S.detail.messages.at(-1).id,2);
 assertNoMutations(h);
});

test('a matched push reads only the already visible conversation once and preserves its draft',async()=>{
 const h=await setup(),ctx=h.C.capturePushTarget(),before=detailCount(h),lists=listCount(h),counts=countRequests(h);
 await h.draft('Still editing');const file={name:'keep.png'};h.setFile(file);h.arrive();
 assert.equal(ctx.conversationId,101);assert.equal(h.C.refreshFromPush(ctx,1),false);
 assert.equal(h.C.refreshFromPush(ctx,2),true);assert.equal(h.C.refreshFromPush(ctx,2),false);await flush();
 assert.equal(h.W.S.detail.messages.at(-1).id,2);assert.equal(h.C.refreshFromPush(ctx,2),false);
 assert.equal(detailCount(h),before+1);assert.equal(listCount(h),lists);assert.equal(countRequests(h),counts);
 assert.equal(h.ids.get('replyText').value,'Still editing');assert.equal(h.getFile(),file);assertNoMutations(h);
});

for(const snapshotIncludesArrival of [true,false])test('coalesce a burst behind an earlier snapshot, includes arrival='+snapshotIncludesArrival,async()=>{
 const h=await setup(),ctx=h.C.capturePushTarget(),held=deferred(),before=detailCount(h),third={...next,id:3};
 h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?held.promise:null);
 const poll=h.C.refreshVisible();await flush();
 for(let i=0;i<40;i++){
   assert.equal(h.C.refreshFromPush(ctx,2),i===0);
   assert.equal(h.C.refreshFromPush(ctx,3),i===0);
 }
 assert.equal(detailCount(h),before+1);
 h.intercept(null);h.arrive([first,next,third]);held.resolve(response({ok:true,conversation:h.conversation,messages:snapshotIncludesArrival?[first,next,third]:[first,next]}));
 assert.equal(await poll,true);await flush();
 assert.equal(detailCount(h),before+(snapshotIncludesArrival?1:2));assert.equal(h.W.S.detail.messages.at(-1).id,3);assertNoMutations(h);
});

test('new events received during a push read share one follow-up even beyond the bounded deduplication window',async()=>{
 const h=await setup(),ctx=h.C.capturePushTarget(),held=deferred(),before=detailCount(h);
 h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?held.promise:null);
 h.C.refreshFromPush(ctx,2);await flush();
 for(let id=3;id<203;id++)h.C.refreshFromPush(ctx,id);
 assert.equal(detailCount(h),before+1);
 h.intercept(null);h.arrive([first,next,{...next,id:202}]);held.resolve(response({ok:true,conversation:h.conversation,messages:[first,next]}));
 await flush();assert.equal(detailCount(h),before+2);assert.equal(h.W.S.detail.messages.at(-1).id,202);assertNoMutations(h);
});

test('an expired, changed, hidden, unowned or no longer selected chat cannot consume an arrival',async()=>{
 const h=await setup({mobile:true}),ctx=h.C.capturePushTarget(),before=detailCount(h),S=h.W.S;
 assert.equal(h.C.refreshFromPush({...ctx,managerId:99},2),false);
 assert.equal(h.C.refreshFromPush({...ctx,conversationId:99},2),false);
 assert.equal(h.C.refreshFromPush({...ctx,openGeneration:ctx.openGeneration+1},2),false);
 S.logoutPending=true;assert.equal(h.C.refreshFromPush(ctx,2),false);S.logoutPending=false;
 S.authExpired=true;assert.equal(h.C.refreshFromPush(ctx,2),false);S.authExpired=false;
 S.authGeneration++;assert.equal(h.C.refreshFromPush(ctx,2),false);S.authGeneration--;
 h.document.visibilityState='hidden';assert.equal(h.C.capturePushTarget(),null);h.document.visibilityState='visible';
 const owner=S.detail.conversation.manager_id;S.detail.conversation.manager_id=99;assert.equal(h.C.capturePushTarget(),null);S.detail.conversation.manager_id=owner;
 h.window.WorkspaceV2Mobile.showInbox({historyMode:'none'});assert.equal(h.C.refreshFromPush(ctx,2),false);
 assert.equal(detailCount(h),before);assertNoMutations(h);
});

test('an arrival pending behind lost access cannot retry, repaint or navigate',async()=>{
 const h=await setup(),ctx=h.C.capturePushTarget(),held=deferred(),before=detailCount(h);
 h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?held.promise:null);
 const poll=h.C.refreshVisible();await flush();assert.equal(h.C.refreshFromPush(ctx,2),true);
 held.resolve(response({ok:false},403));assert.equal(await poll,false);await flush();
 assert.equal(detailCount(h),before+1);assert.equal(h.C.capturePushTarget(),null);assert.equal(h.W.S.current,101);assertNoMutations(h);
});

test('navigation in progress blocks polling and late old refresh cannot overwrite the new conversation',async()=>{
 const h=await setup(),old=deferred(),navigation=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?(r.conversation_id===101?old.promise:navigation.promise):null);
 const refresh=h.C.refreshVisible();await flush();const opening=h.C.open(102);await flush();assert.equal(await h.C.refreshVisible(),false);
 navigation.resolve(response({ok:true,conversation:{...h.conversation,id:102},messages:[next]}));assert.equal(await opening,true);await h.draft('New conversation draft');old.resolve(response({ok:false},404));assert.equal(await refresh,false);assert.equal(h.W.S.current,102);assert.equal(h.ids.get('replyText').value,'New conversation draft');assert.equal(hidden(h),false);
});

test('response arriving after mobile Back is discarded without changing screen or messages',async()=>{
 const h=await setup({mobile:true}),pending=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?pending.promise:null);const refresh=h.C.refreshVisible();await flush();h.window.WorkspaceV2Mobile.showInbox({historyMode:'none'});
 pending.resolve(response({ok:true,conversation:h.conversation,messages:[first,next]}));assert.equal(await refresh,false);assert.equal(h.W.S.detail.messages.length,1);assert.equal(h.window.WorkspaceV2Mobile.getScreen(),'inbox');
});
test('a rotated session token verifies the same manager before restoring an owned draft',async()=>{
 const h=await setup(),check=deferred();await h.draft('Unsent text');const file={name:'draft.png'};h.setFile(file);
 let failDetail=true;
 h.intercept((url,r)=>{
  if(url==='api.php'&&r.action==='me')return check.promise;
  if(url==='api.php'&&r.action==='detail'&&failDetail){failDetail=false;return response({ok:false,error:'csrf'},403)}
 });
 assert.equal(await h.C.refreshVisible(),false);assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);
 assert.equal(h.C.getSavedSelection(),101);assert.equal(h.ids.get('replyText').value,'Unsent text');
 assert.equal(h.ids.get('managerAuthForm').classList.contains('hidden'),true);
 check.resolve(response({...h.identity,csrf:'fresh-token'}));await flush();await flush();await flush();
 assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.csrf,'fresh-token');assert.equal(h.W.S.current,101);assert.equal(hidden(h),false);
 assert.equal(h.ids.get('replyText').value,'Unsent text');assert.equal(h.getFile(),file);assertNoMutations(h);
});

for(const checkResult of ['expired','other account','unchanged token'])test('a rejected '+checkResult+' identity check keeps the workspace locked',async()=>{
 const h=await setup();await h.draft('Private reply');
 h.intercept((url,r)=>{
  if(url==='api.php'&&r.action==='detail')return response({ok:false,error:'csrf'},403);
  if(url==='api.php'&&r.action==='me'){
   if(checkResult==='expired')return response({ok:false,error:'unauthorized'},401);
   if(checkResult==='other account')return response({...h.identity,manager:{...h.identity.manager,id:8},csrf:'other-token'});
   return response(h.identity);
  }
 });
 await h.C.refreshVisible();await flush();assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);assert.equal(h.W.S.manager.id,h.identity.manager.id);assertNoMutations(h);
 assert.equal(h.ids.get('managerAuthForm').classList.contains('hidden'),checkResult==='unchanged token');
});

test('signing in as a different manager discards the previous attempt and selection',async()=>{
 const h=await setup();await h.draft('Previous manager private reply');const other={...h.identity,manager:{...h.identity.manager,id:8},csrf:'second-account-token'};
 h.intercept((url,r)=>{
  if(url!=='api.php')return;
  if(r.action==='send')return response({ok:false},502);
  if(r.action==='detail')return response({ok:false,error:'csrf'},403);
  if(r.action==='me'||r.action==='login')return response(other);
 });
 await h.C.sendReply();await h.C.refreshVisible();await flush();
 assert.equal(h.W.S.authExpired,true);assert.equal(h.ids.get('managerAuthForm').classList.contains('hidden'),false);
 const details=detailCount(h);await h.login();assert.equal(h.W.S.manager.id,8);assert.equal(h.W.S.current,0);assert.equal(h.C.getSavedSelection(),0);
 assert.equal(h.ids.get('replyText').value,'');assert.equal(detailCount(h),details);assert.equal(h.calls.filter(r=>r.action==='send').length,1);assert.equal(h.calls.filter(r=>r.action==='send_receipt').length,0);
});

test('an unavailable identity check keeps the login form hidden and preserves a fenced send across retry',async()=>{
 const h=await setup();await h.draft('Unconfirmed synthetic reply');const check=deferred();let identityReads=0;
 h.intercept((url,r)=>{
  if(url!=='api.php')return;
  if(r.action==='send')return response({ok:false},502);
  if(r.action==='detail'&&r.csrf!=='fresh-token')return response({ok:false,error:'csrf'},403);
  if(r.action==='me')return ++identityReads===1?response({ok:false,error:'session_unavailable'},503):check.promise;
 });
 await h.C.sendReply();assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');
 await h.C.refreshVisible();await flush();
 const form=h.ids.get('managerAuthForm'),retry=h.ids.get('managerAuthRetry');
 assert.equal(h.W.S.authExpired,true);assert.equal(form.classList.contains('hidden'),true);assert.equal(retry.classList.contains('hidden'),false);
 retry.onclick();await flush();assert.equal(form.classList.contains('hidden'),true);
 check.resolve(response({...h.identity,csrf:'fresh-token'}));await flush();await flush();await flush();
 assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.current,101);assert.equal(h.ids.get('replyText').value,'Unconfirmed synthetic reply');
 assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');assert.equal(h.calls.filter(r=>r.action==='send').length,1);
});

for(const checkResult of ['unavailable','unchanged token'])test('a manager can explicitly sign in after '+checkResult+' without losing an uncertain send',async()=>{
 const h=await setup();await h.draft('Keep the original pending attempt');let failedLogin=true,failedDetail=true;
 h.intercept((url,r)=>{
  if(url!=='api.php')return;
  if(r.action==='send')return response({ok:false},502);
  if(r.action==='detail'&&failedDetail){failedDetail=false;return response({ok:false,error:'csrf'},403)}
  if(r.action==='me')return checkResult==='unavailable'?response({ok:false,error:'session_unavailable'},503):response(h.identity);
  if(r.action==='login')return failedLogin?response({ok:false,error:'invalid_credentials'},401):response({...h.identity,csrf:'new-token'});
 });
 await h.C.sendReply();const original=h.calls.find(r=>r.action==='send').operation_id;
 await h.C.refreshVisible();await flush();
 const choose=h.ids.get('managerAuthChooseLogin'),form=h.ids.get('managerAuthForm');
 assert.equal(form.classList.contains('hidden'),true);assert.equal(choose.classList.contains('hidden'),false);
 assert.equal(h.calls.some(r=>r.action==='login'),false);
 choose.onclick();assert.equal(form.classList.contains('hidden'),false);assert.equal(choose.classList.contains('hidden'),true);
 await h.login();assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);assert.equal(h.ids.get('managerAuthError').textContent,'Неверный логин или пароль.');
 assert.equal(h.ids.get('replyText').value,'Keep the original pending attempt');
 failedLogin=false;await h.login();assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.current,101);
 assert.equal(h.ids.get('sendReply').textContent,'Проверить отправку');assert.equal(h.calls.filter(r=>r.action==='send').length,1);
 await h.C.sendReply();
 assert.equal(h.calls.filter(r=>r.action==='send').length,1);assert.equal(h.calls.find(r=>r.action==='send_receipt').operation_id,original);
});

test('a refreshed token reauthorizes the active transcript while its Inbox is pending',async()=>{
 const h=await setup(),list=deferred();let rejected=false,reauthorized=false;
 h.intercept((url,r)=>{
  if(r.action==='list')return list.promise;
  if(url!=='api.php')return;
  if(r.action==='me')return response({...h.identity,csrf:'fresh-token'});
  if(r.action==='detail'&&!rejected){rejected=true;return response({ok:false,error:'csrf'},403)}
  if(r.action==='detail'&&r.csrf==='fresh-token')reauthorized=true;
 });
 try{
  await h.C.refreshVisible();await flush();await flush();await flush();assert.equal(reauthorized,true);
  assert.equal(h.W.S.authExpired,false);assert.equal(h.C.hasReadAccess(),true);assert.equal(hidden(h),false);assertNoMutations(h);
 }finally{list.resolve(response({ok:true,conversations:[]}));await flush()}
});

test('a stalled identity check offers a retry; its late response cannot change the recovered session',async()=>{
 const h=await setup(),late=deferred();let checks=0,deadline=null;
 h.loadAsset('manager-time.js',{setTimeout(fn,ms){if(ms===12000)deadline=fn;return 1},clearTimeout(){}});
 h.intercept((url,r)=>{
  if(url!=='api.php')return;
  if(r.action==='detail'&&r.csrf!=='fresh-token')return response({ok:false,error:'csrf'},403);
  if(r.action==='me')return ++checks===1?late.promise:response({...h.identity,csrf:'fresh-token'});
 });
 await h.C.refreshVisible();await flush();assert.equal(typeof deadline,'function');deadline();await flush();
 const retry=h.ids.get('managerAuthRetry');assert.equal(retry.classList.contains('hidden'),false);assert.equal(h.ids.get('managerAuthForm').classList.contains('hidden'),true);
 retry.onclick();await flush();await flush();await flush();assert.equal(h.W.S.authExpired,false);
 late.resolve(response({ok:false,error:'unauthorized'},401));await flush();assert.equal(h.W.S.authExpired,false);assert.equal(h.C.getSavedSelection(),101);assertNoMutations(h);
});

test('a refreshed token cannot reopen a chat whose access has been revoked',async()=>{
 const h=await setup();await h.draft('Private reply');h.setFile({name:'private.png'});
 h.intercept((url,r)=>{
  if(url==='api.php'&&r.action==='me')return response({...h.identity,csrf:'fresh-token'});
  if(url==='api.php'&&r.action==='detail')return r.csrf==='fresh-token'?response({ok:false,error:'not_found'},404):response({ok:false,error:'csrf'},403);
 });
 await h.C.refreshVisible();await flush();await flush();await flush();
 assert.equal(h.W.S.authExpired,false);assert.equal(h.C.hasReadAccess(),false);assert.equal(hidden(h),true);
 assert.equal(h.C.getSavedSelection(),0);assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null);assertNoMutations(h);
});

test('a token rejection on send keeps the original attempt fenced after identity recovery',async()=>{
 const h=await setup();const check=deferred();await h.draft('Unsent reply after token rotation');
 h.intercept((url,r)=>url==='api.php'&&r.action==='send'?response({ok:false,error:'csrf'},403):url==='api.php'&&r.action==='me'?check.promise:null);
 await h.C.sendReply();assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);check.resolve(response({...h.identity,csrf:'fresh-token'}));await flush();await flush();await flush();
 assert.equal(h.W.S.authExpired,false);assert.equal(h.W.S.current,101);assert.equal(h.ids.get('replyText').value,'Unsent reply after token rotation');
 assert.equal(h.calls.filter(r=>r.action==='send').length,1);assert.equal(h.calls.filter(r=>r.action==='send_receipt').length,0);
});

for(const status of [403,404])test('fresh '+status+' access loss locks replies and removes cached text without sending',async()=>{
 const h=await setup();await h.draft('Private unsent reply');h.setFile({name:'private.png'});h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:false},status):null);
 assert.equal(await h.C.refreshVisible(),false);assert.equal(hidden(h),true);assert.equal(h.ids.get('sendReply').disabled,true);assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null);assert.equal(h.C.getSavedSelection(),0);assert.equal(h.W.S.detail.messages.length,1);
 h.C.restoreDraft(101);assert.equal(h.ids.get('replyText').value,'');await h.C.sendReply();assertNoMutations(h);
 h.intercept(null);await h.C.refreshVisible();assert.equal(hidden(h),false);assert.equal(h.ids.get('sendReply').disabled,false);
});

test('transient refresh failure preserves history, draft, attachment and unrelated feedback',async()=>{
 const h=await setup();await h.draft('Unsent');const file={name:'synthetic.png'};h.setFile(file);const messages=h.W.S.detail.messages;
 h.ids.get('replyStatus').textContent='Send feedback';h.ids.get('conversationLoadStatus').textContent='Lifecycle feedback';h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:false},500):null);
 assert.equal(await h.C.refreshVisible(),false);assert.equal(h.W.S.detail.messages,messages);assert.equal(h.ids.get('replyText').value,'Unsent');assert.equal(h.getFile(),file);assert.match(h.ids.get('conversationRefreshStatus').textContent,/Не удалось обновить/);
 h.intercept(null);await h.C.refreshVisible();assert.equal(h.ids.get('conversationRefreshStatus').textContent,'');assert.equal(h.ids.get('replyStatus').textContent,'Send feedback');assert.equal(h.ids.get('conversationLoadStatus').textContent,'Lifecycle feedback');
});
for(const ownership of [{manager_id:8},{status:'closed'}])test('fresh ownership/status change removes unusable reply controls and draft: '+JSON.stringify(ownership),async()=>{
 const h=await setup();await h.draft('Private unsent');h.setFile({name:'synthetic.png'});h.ownership(ownership);await h.C.refreshVisible();assert.equal(hidden(h),true);assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null);h.C.restoreDraft(101);assert.equal(h.ids.get('replyText').value,'');assertNoMutations(h);
});

test('fresh delivery suspension disables the composer while preserving the unsent reply',async()=>{
 const h=await setup();await h.draft('Unsent');h.failure({category:'suspended',message:'Synthetic delivery suspension'});await h.C.refreshVisible();assert.equal(h.ids.get('sendReply').disabled,true);assert.equal(h.ids.get('replyText').value,'Unsent');await h.C.sendReply();assertNoMutations(h);
});

test('a pre-send refresh cannot erase the newer failed-send delivery state after busy clears',async()=>{
 const h=await setup(),pending=deferred();await h.draft('Unsent');h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?pending.promise:r.action==='send'?response({ok:false,attempt:{state:'rejected'},failure:{category:'suspended',message:'New failed-send state'}}):null);
 const refresh=h.C.refreshVisible();await flush();await h.C.sendReply();assert.equal(h.W.S.detail.delivery_failure.category,'suspended');pending.resolve(response({ok:true,conversation:h.conversation,messages:[first],delivery_failure:null}));assert.equal(await refresh,false);assert.equal(h.W.S.detail.delivery_failure.category,'suspended');assert.equal(h.ids.get('sendReply').disabled,true);
});

test('a pre-lifecycle refresh is invalidated even when the lifecycle action fails',async()=>{
 const h=await setup(),pending=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?pending.promise:r.action==='close'?response({ok:false}):null);
 const refresh=h.C.refreshVisible();await flush();await h.ids.get('conversationActions').children.find(b=>b.textContent==='Закрыть обращение').onclick();pending.resolve(response({ok:true,conversation:{...h.conversation,status:'closed'},messages:[first]}));assert.equal(await refresh,false);assert.equal(h.W.S.detail.conversation.status,'manager');assert.equal(hidden(h),false);assert.match(h.ids.get('conversationLifecycleStatus').children[0].textContent,/Результат действия не подтверждён/);assert.equal(h.ids.get('sendReply').disabled,true);
});

test('sending pauses new refresh requests without replaying the message',async()=>{
 const h=await setup(),pending=deferred();await h.draft('Unsent');h.intercept((url,r)=>r.action==='send'?pending.promise:null);const sending=h.C.sendReply();await flush();const count=detailCount(h);assert.equal(await h.C.refreshVisible(),false);assert.equal(detailCount(h),count);pending.resolve(response({ok:false}));await sending;assert.equal(h.calls.filter(r=>r.action==='send').length,1);
});

test('old account refresh is discarded across authenticated account recovery',async()=>{
 const h=await setup(),pending=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?pending.promise:null);const refresh=h.C.refreshVisible();await flush();h.W.showAuthRecovery();h.intercept(null);h.setIdentity({...h.identity,manager:{...h.identity.manager,id:8}});await h.login();pending.resolve(response({ok:true,conversation:h.conversation,messages:[next]}));assert.equal(await refresh,false);assert.equal(h.W.S.current,0);assert.equal(h.W.S.detail,null);assert.equal(hidden(h),true);
});

test('401 uses existing recovery and malformed matching data never replaces history',async()=>{
 const h=await setup();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:true,conversation:{...h.conversation,id:999},messages:[next]}):null);assert.equal(await h.C.refreshVisible(),false);assert.equal(h.W.S.current,101);assert.equal(h.W.S.detail.messages.length,1);
 h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?response({ok:false},401):null);assert.equal(await h.C.refreshVisible(),false);assert.equal(h.W.S.authExpired,true);assert.equal(hidden(h),true);assertNoMutations(h);
});

// Keep the obsolete read pending until the replacement context has progressed.
// These execute the canonical Inbox/core/Conversation together, not a refresh stub.
async function replaceRefreshContext(h,mode){
 if(mode==='navigation')await h.C.open(202,{preserveAttachment:true});
 else{
  const owner=mode==='different-account'?8:7;
  h.W.showAuthRecovery();h.setIdentity({...h.identity,manager:{...h.identity.manager,id:owner},csrf:'synthetic-recovered'});h.ownership({manager_id:owner});
  await h.login();if(owner===8)await h.C.open(101,{preserveAttachment:true});
 }
 assert.equal(h.W.S.authExpired,false);assert.equal(hidden(h),false);
}
const listCount=h=>h.calls.filter(r=>r.action==='list').length;
function rejectableRead(){let resolve,reject;const promise=new Promise((yes,no)=>{resolve=yes;reject=no});return{promise,resolve,reject}}
for(const mobile of [false,true])for(const mode of ['navigation','same-account','different-account']){
 const label=`${mobile?'mobile branch':'desktop'} ${mode}`;
 test('pending obsolete detail does not block direct refresh in '+label,async()=>{
  const h=await setup({mobile}),old=deferred();await h.draft('Private previous reply');const file={name:'previous.txt'};h.setFile(file);
  h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?old.promise:null);const obsolete=h.C.refreshVisible();await flush();h.intercept(null);
  try{
   await replaceRefreshContext(h,mode);
   if(mode==='same-account'){assert.equal(h.ids.get('replyText').value,'Private previous reply');assert.equal(h.getFile(),file)}
   if(mode==='different-account'){assert.equal(h.ids.get('replyText').value,'');assert.equal(h.getFile(),null)}
   await h.draft('Current exact reply');const currentFile={name:'current.txt'};h.setFile(currentFile);h.arrive();const before=detailCount(h);
   assert.equal(await h.C.refreshVisible(),true);assert.equal(detailCount(h),before+1);assert.deepEqual(Array.from(h.W.S.detail.messages,m=>m.id),[1,2]);assert.equal(h.ids.get('replyText').value,'Current exact reply');assert.equal(h.getFile(),currentFile);assertNoMutations(h);
  }finally{old.resolve(response({ok:true,conversation:h.conversation,messages:[first]}));await obsolete}
 });
 test('pending obsolete automatic cycle does not block focus events in '+label,async()=>{
  const h=await setup({mobile}),old=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?old.promise:null);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();h.intercept(null);
  try{
   await replaceRefreshContext(h,mode);await h.draft('Focus reply');const file={name:'focus.txt'};h.setFile(file);h.arrive();const details=detailCount(h),lists=listCount(h);
   h.events.get('focus')();await flush();assert.equal(detailCount(h),details+1);assert.equal(listCount(h),lists+1);assert.deepEqual(Array.from(h.W.S.detail.messages,m=>m.id),[1,2]);assert.equal(h.ids.get('replyText').value,'Focus reply');assert.equal(h.getFile(),file);assertNoMutations(h);
  }finally{old.resolve(response({ok:true,conversation:h.conversation,messages:[first]}));await flush()}
 });
 for(const outcome of ['success','forbidden','unauthorized','network'])test('old '+outcome+' cannot render, recover auth or release a held current cycle in '+label,async()=>{
  const h=await setup({mobile}),old=rejectableRead(),current=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?old.promise:null);
  assert.equal(h.window.WorkspaceV2Inbox.autoRefresh(true),true);await flush();h.intercept(null);
  try{
   await replaceRefreshContext(h,mode);await h.draft('Current private reply');const file={name:'current.txt'};h.setFile(file);h.arrive();
   h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?current.promise:null);
   const before=detailCount(h);h.events.get('focus')();await flush();assert.equal(detailCount(h),before+1);
   const details=detailCount(h),lists=listCount(h),context=h.C.captureReplyContext();
   if(outcome==='network')old.reject(new Error('Synthetic obsolete connection failure'));
   else old.resolve(response(outcome==='success'?{ok:true,conversation:h.conversation,messages:[{...first,id:999}]}:{ok:false},outcome==='unauthorized'?401:outcome==='forbidden'?403:200));
   await flush();assert.equal(h.W.S.authExpired,false);assert.deepEqual(h.C.captureReplyContext(),context);assert.equal(hidden(h),false);assert.equal(h.ids.get('replyText').value,'Current private reply');assert.equal(h.getFile(),file);assert.deepEqual(Array.from(h.W.S.detail.messages,m=>m.id),[1]);
   for(let i=0;i<5;i++){h.events.get('focus')();h.timers[0].fn();}await flush();assert.equal(listCount(h),lists);assert.equal(detailCount(h),details);assert.equal(await h.C.refreshVisible(),false);
   current.resolve(response({ok:true,conversation:{...h.W.S.detail.conversation},messages:[first,next]}));await flush();assert.deepEqual(Array.from(h.W.S.detail.messages,m=>m.id),[1,2]);
   h.intercept(null);h.events.get('focus')();await flush();assert.equal(detailCount(h),details+1);assertNoMutations(h);
  }finally{old.resolve(response({ok:false},500));current.resolve(response({ok:false},500));await flush()}
 });
}
for(const mobile of [false,true])test('A to B to A admits fresh automatic detail before obsolete A settles: '+mobile,async()=>{
 const h=await setup({mobile}),old=deferred();h.intercept((url,r)=>url==='api.php'&&r.action==='detail'?old.promise:null);h.window.WorkspaceV2Inbox.autoRefresh(true);await flush();h.intercept(null);
 try{await h.C.open(202,{preserveAttachment:true});await h.C.open(101,{preserveAttachment:true});h.arrive();const before=detailCount(h);h.events.get('focus')();await flush();assert.equal(detailCount(h),before+1);assert.deepEqual(Array.from(h.W.S.detail.messages,m=>m.id),[1,2]);assertNoMutations(h)}finally{old.resolve(response({ok:true,conversation:h.conversation,messages:[first]}));await flush()}
});
(async()=>{let failed=0;for(const item of cases){try{await item.run();console.log('PASS '+item.name)}catch(e){failed++;console.error('FAIL '+item.name+'\n'+e.stack)}}console.log(`TOTAL ${cases.length} | FAIL ${failed}`);process.exitCode=failed?1:0})();
