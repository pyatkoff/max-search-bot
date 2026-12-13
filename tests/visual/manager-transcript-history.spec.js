const {test,expect}=require('@playwright/test');const {execFileSync}=require('node:child_process');const fs=require('node:fs');const path=require('node:path');
const root=path.resolve(__dirname,'../..'),origin='http://127.0.0.1:4173';
const baseline=process.env.M2_HISTORY_BASELINE==='1',assetRoot=baseline?path.resolve(process.env.M2_HISTORY_BASELINE_ROOT||path.join(root,'../history-qa-baseline')):root;
const shell=baseline?fs.readFileSync(path.join(assetRoot,'shell.html'),'utf8'):execFileSync('php',['manager2/index.php'],{cwd:root,encoding:'utf8'});
function wav(){const pcm=Buffer.alloc(8000*2*30),header=Buffer.alloc(44);header.write('RIFF');header.writeUInt32LE(pcm.length+36,4);header.write('WAVEfmt ',8);header.writeUInt32LE(16,16);header.writeUInt16LE(1,20);header.writeUInt16LE(1,22);header.writeUInt32LE(8000,24);header.writeUInt32LE(16000,28);header.writeUInt16LE(2,32);header.writeUInt16LE(16,34);header.write('data',36);header.writeUInt32LE(pcm.length,40);return Buffer.concat([header,pcm])}
const syntheticAudio=wav();
// Generated silent 20s VP8 color fixture (96x64, 5fps); no provider/customer media.
const syntheticVideo=Buffer.from('GkXfo59ChoEBQveBAULygQRC84EIQoKEd2VibUKHgQJChYECGFOAZwEAAAAAAAtfEU2bdLpNu4tTq4QVSalmU6yBoU27i1OrhBZUrmtTrIHYTbuMU6uEElTDZ1OsggEeTbuMU6uEHFO7a1OsggtJ7AEAAAAAAABZAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAVSalmsirXsYMPQkBNgI1MYXZmNjAuMTYuMTAwV0GNTGF2ZjYwLjE2LjEwMESJiEDTiAAAAAAAFlSua8GuAQAAAAAAADjXgQFzxYj70CvVgdTCupyBACK1nIN1bmSIgQCGhVZfVlA4g4EBI+ODhAvrwgDgibCBYLqBQJqBAhJUw2f8c3OgY8CAZ8iaRaOHRU5DT0RFUkSHjUxhdmY2MC4xNi4xMDBzc9ZjwItjxYj70CvVgdTCumfIoUWjh0VOQ09ERVJEh5RMYXZjNjAuMzEuMTAyIGxpYnZweGfIoUWjiERVUkFUSU9ORIeTMDA6MDA6MjAuMDAwMDAwMDAwAB9DtnVClueBAKO5gQAAgFADAJ0BKmAAQAAARwiFhYiFhIgCAgAGTCfOnTp06dOnTp03wP78Xk///qcf/9Tj//qcf1lAo5aBAMgA0QEAARAQABgAGFgv9AAIhSgAo5aBAZAA0QEAARAQABgAGFgv9AAIhSgAo5aBAlgA0QEAARAQABgAGFgv9AAIhSgAo5aBAyAA0QEAARAQABgAGFgv9AAIhSgAo5aBA+gA0QEAARAQABgAGFgv9AAIhSgAo5aBBLAA0QEAARAQABgAGFgv9AAIhSgAo5aBBXgA0QEAARAQFGAAYWC/0AAiFKAAo5aBBkAA0QEAARAQABgAGFgv9AAIhSgAo5aBBwgA0QEAARAQABgAGFgv9AAIhSgAo5aBB9AA0QEAARAQABgAGFgv9AAIhSgAo5aBCJgA0QEAARAQABgAGFgv9AAIhSgAo5aBCWAA0QEAARAQABgAGFgv9AAIhSgAo5aBCigA0QEAARAQABgAGFgv9AAIhSgAo5aBCvAA0QEAARAQABgAGFgv9AAIhSgAo5aBC7gA0QEAARAQABgAGFgv9AAIhSgAo5aBDIAA0QEAARAQABgAGFgv9AAIhSgAo5aBDUgA0QEAARAQABgAGFgv9AAIhSgAo5aBDhAA0QEAARAQFGAAYWC/0AAiFKAAo5aBDtgA0QEAARAQABgAGFgv9AAIhSgAo5aBD6AA0QEAARAQABgAGFgv9AAIhSgAo5aBEGgA0QEAARAQABgAGFgv9AAIhSgAo5aBETAA0QEAARAQABgAGFgv9AAIhSgAo5aBEfgA0QEAARAQABgAGFgv9AAIhSgAo5aBEsAA0QEAARAQABgAGFgv9AAIhSgAo5aBE4gA0QEAARAQABgAGFgv9AAIhSgAH0O2dUJ054IUUKOWgQAAANEBAAEQEAAYABhYL/QACIUoAKOWgQDIANEBAAEQEAAYABhYL/QACIUoAKOWgQGQANEBAAEQEAAYABhYL/QACIUoAKOWgQJYANEBAAEQEBRgAGFgv9AAIhSgAKOWgQMgANEBAAEQEAAYABhYL/QACIUoAKOWgQPoANEBAAEQEAAYABhYL/QACIUoAKOWgQSwANEBAAEQEAAYABhYL/QACIUoAKOWgQV4ANEBAAEQEAAYABhYL/QACIUoAKOWgQZAANEBAAEQEAAYABhYL/QACIUoAKOWgQcIANEBAAEQEAAYABhYL/QACIUoAKOWgQfQANEBAAEQEAAYABhYL/QACIUoAKOWgQiYANEBAAEQEAAYABhYL/QACIUoAKOWgQlgANEBAAEQEAAYABhYL/QACIUoAKOWgQooANEBAAEQEAAYABhYL/QACIUoAKOWgQrwANEBAAEQEBRgAGFgv9AAIhSgAKOWgQu4ANEBAAEQEAAYABhYL/QACIUoAKOWgQyAANEBAAEQEAAYABhYL/QACIUoAKOWgQ1IANEBAAEQEAAYABhYL/QACIUoAKOWgQ4QANEBAAEQEAAYABhYL/QACIUoAKOWgQ7YANEBAAEQEAAYABhYL/QACIUoAKOWgQ+gANEBAAEQEAAYABhYL/QACIUoAKOWgRBoANEBAAEQEAAYABhYL/QACIUoAKOWgREwANEBAAEQEAAYABhYL/QACIUoAKOWgRH4ANEBAAEQEAAYABhYL/QACIUoAKOWgRLAANEBAAEQEAAYABhYL/QACIUoAKOWgROIANEBAAEQEBRgAGFgv9AAIhSgAB9DtnVCdOeCKKCjloEAAADRAQABEBAAGAAYWC/0AAiFKACjloEAyADRAQABEBAAGAAYWC/0AAiFKACjloEBkADRAQABEBAAGAAYWC/0AAiFKACjloECWADRAQABEBAAGAAYWC/0AAiFKACjloEDIADRAQABEBAAGAAYWC/0AAiFKACjloED6ADRAQABEBAAGAAYWC/0AAiFKACjloEEsADRAQABEBAAGAAYWC/0AAiFKACjloEFeADRAQABEBAAGAAYWC/0AAiFKACjloEGQADRAQABEBAAGAAYWC/0AAiFKACjloEHCADRAQABEBAAGAAYWC/0AAiFKACjloEH0ADRAQABEBAUYABhYL/QACIUoACjloEImADRAQABEBAAGAAYWC/0AAiFKACjloEJYADRAQABEBAAGAAYWC/0AAiFKACjloEKKADRAQABEBAAGAAYWC/0AAiFKACjloEK8ADRAQABEBAAGAAYWC/0AAiFKACjloELuADRAQABEBAAGAAYWC/0AAiFKACjloEMgADRAQABEBAAGAAYWC/0AAiFKACjloENSADRAQABEBAAGAAYWC/0AAiFKACjloEOEADRAQABEBAAGAAYWC/0AAiFKACjloEO2ADRAQABEBAAGAAYWC/0AAiFKACjloEPoADRAQABEBAAGAAYWC/0AAiFKACjloEQaADRAQABEBAUYABhYL/QACIUoACjloERMADRAQABEBAAGAAYWC/0AAiFKACjloER+ADRAQABEBAAGAAYWC/0AAiFKACjloESwADRAQABEBAAGAAYWC/0AAiFKACjloETiADRAQABEBAAGAAYWC/0AAiFKAAfQ7Z1QhTngjzwo5aBAAAA0QEAARAQABgAGFgv9AAIhSgAo5aBAMgA0QEAARAQABgAGFgv9AAIhSgAo5aBAZAA0QEAARAQABgAGFgv9AAIhSgAo5aBAlgA0QEAARAQABgAGFgv9AAIhSgAo5aBAyAA0QEAARAQABgAGFgv9AAIhSgAo5aBA+gA0QEAARAQABgAGFgv9AAIhSgAo5aBBLAA0QEAARAQFGAAYWC/0AAiFKAAo5aBBXgA0QEAARAQABgAGFgv9AAIhSgAo5aBBkAA0QEAARAQABgAGFgv9AAIhSgAo5aBBwgA0QEAARAQABgAGFgv9AAIhSgAo5aBB9AA0QEAARAQABgAGFgv9AAIhSgAo5aBCJgA0QEAARAQABgAGFgv9AAIhSgAo5aBCWAA0QEAARAQABgAGFgv9AAIhSgAo5aBCigA0QEAARAQABgAGFgv9AAIhSgAo5aBCvAA0QEAARAQABgAGFgv9AAIhSgAo5aBC7gA0QEAARAQABgAGFgv9AAIhSgAo5aBDIAA0QEAARAQABgAGFgv9AAIhSgAo5aBDUgA0QEAARAQFGAAYWC/0AAiFKAAo5aBDhAA0QEAARAQABgAGFgv9AAIhSgAo5aBDtgA0QEAARAQABgAGFgv9AAIhSgAo5aBD6AA0QEAARAQABgAGFgv9AAIhSgAo5aBEGgA0QEAARAQABgAGFgv9AAIhSgAHFO7a5G7j7OBALeK94EB8YIBn/CBAw==','base64');
const stage={id:1,stage_key:'working',display_name:'В работе',sort_order:1};
const materialRow=(id,changes={})=>({message_id:id,sender_type:'customer',created_at:'2026-11-12T09:00:00Z',snippet:'Сохранённый материал '+id,kinds:['links'],files:[],file_count:0,links:['https://example.org/material/'+id],link_count:1,...changes});
const materialPage=(items,changes={})=>({body:{ok:true,conversation_id:11,kind:'all',snapshot_id:500,before_id:1,scanned:250,has_more:false,items,...changes}});
const messages=(total,media=false)=>Array.from({length:total},(_,i)=>({id:i+1,sender_type:i===0?'manager':'customer',manager_id:i===0?7:null,text:'Синтетическое сообщение '+(i+1)+'. Обсуждаем отели, даты и состав туристов.',created_at:'2026-10-14 08:00:00',...(media&&i===total-2?{attachments:[{type:'audio',name:'Синтетическое аудио',url:origin+'/synthetic-history.wav'}]}:{})}));
function deferred(){let resolve;const promise=new Promise(r=>resolve=r);return{promise,resolve}}
async function setup(page,{total=500,media=false,syntheticSend=false,holdLead=false,pageSize=200,summaryAudio=false,httpMedia=false,waiting=false,notificationState='',initialHash='',initialAnonymous=false,initialListFailures=0,holdInitialList=false,readAcknowledgements=false,initialUnread=false,quoteTargets=false,quoteComparison=false,fullSearch=false,materials=false}={}){
 const state={readMarkers:{},ackGate:null,supervisor:false,ackCalls:[],calls:[],unexpected:[],errors:[],sends:[],payloadBytes:[],older:[],latest:[],leadGate:holdLead?deferred():null,documents:{11:messages(total,media),12:messages(3)},accountId:7,deny:false,unauthorized:false,summary:summaryAudio?{id:0,sender_type:'ai',text:'Синтетическая сводка первого обращения',created_at:'2026-10-14 08:00:00',attachments:[{type:'audio',name:'Синтетическое аудио в сводке',url:origin+'/synthetic-history.wav'}]}:null};if(summaryAudio)state.documents[11].forEach(m=>m.sender_type='customer');
 state.targets=[];state.targetCalls=[];
 state.searches=[];state.searchCalls=[];state.contexts=[];state.contextCalls=[];state.materialPages=[];state.materialCalls=[];
 if(quoteTargets){for(const [source,target] of [[total-1,total-150],[total,50]]){const row=state.documents[11].find(m=>m.id===source);row.linked_message={type:'reply',mid:'synthetic-'+target,text:'Цитата сообщения '+target};}state.documents[11].find(m=>m.id===50).text='Оригинальные условия: Турция, 2 взрослых. <img src=x onerror=alert(1)>'}
 state.mediaRequests=[];state.mediaFailure='';
 state.logins=[];state.counts=[];state.lists=Array.from({length:initialListFailures},()=>({body:{ok:false,error:'unauthorized'},status:401}));
 state.initialList=holdInitialList?deferred():null;state.initialListEntered=holdInitialList?deferred():null;let initialListPending=holdInitialList;
 if(httpMedia)state.documents[11].forEach(m=>{if(m.id===1||m.id%20===0)m.attachments=[{type:'audio',name:'Аудио '+m.id,url:origin+'/synthetic-demand/'+m.id+'.wav'},{type:'video',name:'Видео '+m.id,url:origin+'/synthetic-demand/'+m.id+'.webm'}]});
 const conversation=id=>({id,customer_id:100+id,manager_id:state.accountId,manager_name:'Синтетический менеджер',status:'manager',channel:'max',source_id:1,source_name:'Синтетический проект',display_name:id===11?'Синтетический клиент А':'Синтетический клиент Б',...(waiting?{awaiting_manager_reply:1}:{})});
 const manager=()=>({id:state.accountId,role:'manager',display_name:'Синтетический менеджер '+state.accountId,is_working:true});
 const lead=id=>({ok:true,can_edit_pipeline:true,pipeline:{stage,stage_history:[],tags:[],outcome:{outcome:'open'}},tasks:[],trip:{city:'Москва',country:'Турция'},contact:{phone:''},source:{project_label:'Синтетический проект',channel:'max'},handoff:{technical_status:'manager',manager_name:conversation(id).manager_name}});
 const readState=id=>{const last=state.readMarkers[id]||0,unread=(state.documents[id]||[]).filter(m=>m.sender_type==='customer'&&m.id>last);return{acknowledge:!state.supervisor,context:String(id).padStart(64,'a'),last_read_message_id:last,first_unread_id:unread[0]?.id||0,unread_count:unread.length}};
 const detail=data=>{const all=state.documents[data.conversation_id]||[],older=Number(data.before_id)>0,pool=older?all.filter(m=>m.id<Number(data.before_id)):all;let rows=pool.slice(-pageSize),hasMore=pool.length>rows.length,opening={};if(initialUnread&&data.open_unread===true&&!older&&!state.supervisor){const target=readState(Number(data.conversation_id)).first_unread_id,index=all.findIndex(m=>m.id===target);if(target>0&&index>=0){opening.initial_unread_id=target;if(hasMore&&target<=rows[Math.min(19,rows.length-1)].id){const context=all.slice(Math.max(0,index-20),index+100),tail=all.slice(-80);rows=[...context,...tail];opening.gap_frontier=context.at(-1).id;opening.gap_before_id=tail[0].id;hasMore=true;}}}rows=rows.map(m=>({direction:m.sender_type==='customer'?'inbound':'outbound',...m}));const first=rows[0]?.id||0;if(!older&&state.summary)rows.unshift({...state.summary});return{ok:true,...(readAcknowledgements?{read_state:readState(Number(data.conversation_id)),supervisor_read:state.supervisor}:{}),conversation:conversation(Number(data.conversation_id)),messages:rows,delivery_failure:null,has_manager_reply:all.some(m=>m.sender_type==='manager'),history:{has_more:hasMore,before_id:first,page_size:pageSize,mode:older?'older':'latest',...opening}}};
 state.unauthorized=initialAnonymous;
 await page.addInitScript(mode=>{
  sessionStorage.clear();const reg={scope:location.origin+'/manager/',active:{state:'activated',postMessage(){}},pushManager:{getSubscription:async()=>null},showNotification:async()=>{throw Error('Unexpected native notification');}};
  let container={register:async()=>reg,ready:Promise.resolve(reg),addEventListener(){}};
  if(mode){
   container=new EventTarget();const f=window.notificationFixture={registrations:0,mutations:0};
   const worker=new EventTarget();worker.state='installing';worker.postMessage=()=>{};
   reg.addEventListener=()=>{};reg.removeEventListener=()=>{};
   if(mode==='held-ready'||mode==='rejected-ready'){reg.active=null;reg.installing=worker;}
   container.register=()=>{f.registrations++;if(mode==='held-register')return new Promise(resolve=>{f.release=()=>resolve(reg)});if(mode==='rejected-register')return Promise.reject(Error('Synthetic registration unavailable'));return Promise.resolve(reg);};
   container.ready=Promise.resolve(reg);
   f.releaseReady=()=>{worker.state='activated';reg.active=worker;worker.dispatchEvent(new Event('statechange'));};
   f.rejectReady=()=>{worker.state='redundant';worker.dispatchEvent(new Event('statechange'));};
   f.emit=id=>container.dispatchEvent(new MessageEvent('message',{data:{type:'OPEN_CONVERSATION',conversationId:id}}));
  }
  Object.defineProperty(navigator,'serviceWorker',{configurable:true,value:container});function FakeNotification(){}FakeNotification.permission='denied';Object.defineProperty(window,'Notification',{configurable:true,value:FakeNotification});Object.defineProperty(window,'PushManager',{configurable:true,value:function(){}});
 },notificationState);
 page.on('pageerror',e=>state.errors.push(e.message));
 await page.route('**/*',async route=>{const req=route.request(),url=new URL(req.url()),method=req.method();const block=action=>{state.unexpected.push(method+' '+url.pathname+(action?' '+action:''));return route.abort()};
 // WebKit exposes local media/emoji object-URL reads to routing. Permit only
 // this fixture's same-origin blobs; external requests remain blocked below.
 if(url.protocol==='blob:'&&url.origin===origin)return route.continue();
 if(httpMedia&&url.origin===origin&&method==='GET'&&/^\/synthetic-demand\/\d+\.(wav|webm)$/.test(url.pathname)){
  const bytes=url.pathname.endsWith('.wav')?syntheticAudio:syntheticVideo,range=req.headers()['range'];
  let body=bytes,status=state.mediaFailure===url.pathname?404:200;
  const headers={'Content-Type':url.pathname.endsWith('.wav')?'audio/wav':'video/webm','Accept-Ranges':'bytes'};
  if(status===404)body=Buffer.alloc(0);
  else if(range){const match=/^bytes=(\d+)-(\d*)$/.exec(range);if(!match)return block('invalid-media-range');const first=Number(match[1]),last=Math.min(bytes.length-1,match[2]?Number(match[2]):bytes.length-1);if(first>last||first>=bytes.length){status=416;body=Buffer.alloc(0);headers['Content-Range']='bytes */'+bytes.length}else{status=206;body=bytes.subarray(first,last+1);headers['Content-Range']='bytes '+first+'-'+last+'/'+bytes.length}}
  headers['Content-Length']=String(body.length);state.mediaRequests.push({path:url.pathname,range:range||'',status,offeredBytes:body.length});
  return route.fulfill({status,headers,body});
 }
 if(url.origin!==origin)return block();if(method==='GET'&&['/manager2/','/manager2/index.php'].includes(url.pathname))return route.fulfill({contentType:'text/html',body:shell});if(method==='GET'&&url.pathname==='/favicon.ico')return route.fulfill({status:204,body:''});if(method==='GET'&&url.pathname==='/synthetic-history.wav')return route.fulfill({contentType:'audio/wav',body:syntheticAudio});
 if(method==='GET'&&(url.pathname.startsWith('/manager/assets/')||url.pathname.startsWith('/manager2/assets/'))){const p=path.resolve(assetRoot,'.'+url.pathname);if(!p.startsWith(assetRoot+path.sep)||!fs.existsSync(p))return block('asset');return route.fulfill({contentType:url.pathname.endsWith('.css')?'text/css':'text/javascript',body:fs.readFileSync(p)})}
 // Optional portraits remain absent for these exact synthetic clients.
 if(method==='GET'&&url.pathname==='/manager/customer-avatar.php'){if([...url.searchParams.keys()].join(',')!=='conversation_id,account,channel'||url.searchParams.get('account')!==String(state.accountId)||url.searchParams.get('channel')!==conversation(Number(url.searchParams.get('conversation_id'))).channel||!['11','12'].includes(url.searchParams.get('conversation_id')))return block();return route.fulfill({status:404,body:''})}
 if(!url.pathname.startsWith('/manager/')||!['GET','POST'].includes(method))return block();let data={};if(method==='POST'){try{data=req.postDataJSON()||{}}catch(e){return block('invalid-json')}}state.calls.push({path:url.pathname,...data});
 const reply=(body,status=200)=>{if(url.pathname==='/manager/api.php'&&data.action==='detail')state.payloadBytes.push(Buffer.byteLength(JSON.stringify(body)));return route.fulfill({status,contentType:'application/json',body:JSON.stringify(body)})};
 if(method==='POST'&&url.pathname==='/manager/personal-workspace-api.php'&&data.action==='snapshot'&&data.csrf==='synthetic-history-csrf')return state.unauthorized?reply({ok:false,error:'unauthorized'},401):reply(require('./fixtures/personal-workspace-default').emptyPersonalWorkspaceSnapshot());
 if(method==='POST'&&url.pathname==='/manager/post-context-api.php'&&data.action==='detail'&&data.csrf==='synthetic-history-csrf'&&[11,12].includes(data.conversation_id)){if(state.unauthorized)return reply({ok:false,error:'unauthorized'},401);if(state.deny)return reply({ok:false,error:'forbidden'},403);return reply({ok:true,conversation_id:data.conversation_id,context:{current:null,history:[]}})}
 if(method==='POST'&&url.pathname==='/manager/quick-replies-api.php'&&data.action==='toolbar'&&data.csrf==='synthetic-history-csrf'){if(state.unauthorized)return reply({ok:false,error:'unauthorized'},401);return reply({ok:true,project_key:data.project_key,replies:[],version:'0'.repeat(64),max_replies:100})}
 if(url.pathname==='/manager/api.php'){
  if(data.action==='login'){const pending=state.logins.shift();if(pending?.promise)await pending.promise;state.unauthorized=false;return reply({ok:true,csrf:'synthetic-history-csrf',manager:manager(),projects:[{project_key:'synthetic-main',display_name:'Синтетический проект'}]})}
  if(state.unauthorized)return reply({ok:false,error:'unauthorized'},401);
  if(data.action==='me')return reply({ok:true,csrf:'synthetic-history-csrf',manager:manager(),projects:[{project_key:'synthetic-main',display_name:'Синтетический проект'}]});
  if(data.action==='counts'){const item=state.counts.shift();if(item?.body)return reply(item.body,item.status||200);return reply({ok:true,counts:{waiting:{count:2,unread:0},mine:{count:2}}});}
  if(data.action==='edit_candidates')return reply({ok:true,messages:[],candidates:[]});
  if(data.action==='message_materials'&&materials){
   state.materialCalls.push(data);let item=state.materialPages.shift();if(item?.promise)item=await item.promise;if(item?.body)return reply(item.body,item.status||200);if(state.deny)return reply({ok:false,error:'not_found'},404);
   if(data.csrf!=='synthetic-history-csrf'||Object.keys(data).some(k=>!['action','csrf','conversation_id','kind','before_id','snapshot_id'].includes(k))||![11,12].includes(data.conversation_id))return block('invalid-materials');
   return reply({ok:true,conversation_id:data.conversation_id,kind:data.kind,snapshot_id:(state.documents[data.conversation_id]||[]).at(-1)?.id||0,before_id:0,scanned:0,has_more:false,items:[]});
  }
  if(data.action==='message_search'&&fullSearch){
   state.searchCalls.push(data);let item=state.searches.shift();if(item?.promise)item=await item.promise;if(item?.body)return reply(item.body,item.status||200);if(state.deny)return reply({ok:false,error:'not_found'},404);
   if(data.csrf!=='synthetic-history-csrf'||Object.keys(data).some(k=>!['action','csrf','conversation_id','query','before_id','snapshot_id'].includes(k)))return block('invalid-full-search');
   const all=state.documents[data.conversation_id],snapshot=data.snapshot_id||all.at(-1)?.id||0,pool=all.filter(m=>m.id<=snapshot&&(!data.before_id||m.id<data.before_id)).reverse(),matches=[];let scanned=0,before=0;
   for(const row of pool.slice(0,1000)){scanned++;before=row.id;if(row.text.toLocaleLowerCase().includes(data.query.toLocaleLowerCase()))matches.push({message_id:row.id,sender_type:row.sender_type,created_at:row.created_at,snippet:row.text.slice(0,320)});if(matches.length===25)break;}
   return reply({ok:true,conversation_id:data.conversation_id,query:data.query,snapshot_id:snapshot,matches,scanned,before_id:before,has_more:scanned<pool.length});
  }
  if(data.action==='message_context'&&fullSearch){
   state.contextCalls.push(data);let item=state.contexts.shift();if(item?.promise)item=await item.promise;if(item?.body)return reply(item.body,item.status||200);if(state.deny)return reply({ok:false,error:'not_found'},404);
   const all=state.documents[data.conversation_id],index=all.findIndex(m=>m.id===data.target_message_id);if(index<0)return reply({ok:true,conversation_id:data.conversation_id,available:false});
   return reply({ok:true,conversation_id:data.conversation_id,available:true,target_message_id:data.target_message_id,messages:all.slice(Math.max(0,index-20),index+21).map(m=>({direction:m.sender_type==='customer'?'inbound':'outbound',...m})),context:{has_before:index>20,has_after:index+21<all.length}});
  }
  if(data.action==='message_target'&&quoteTargets){
   state.targetCalls.push(data);let item=state.targets.shift();if(item?.promise)item=await item.promise;if(item?.body)return reply(item.body,item.status||200);if(state.deny)return reply({ok:false,error:'not_found'},404);
   const target=data.source_message_id===total?50:total-150,all=state.documents[11],rows=all.filter(m=>m.id>=target-20&&m.id<=target+20).map(m=>({direction:m.sender_type==='customer'?'inbound':'outbound',...m}));
   const quotedText=state.documents[11].find(m=>m.id===data.source_message_id).linked_message.text;
   const comparison=quoteComparison?{quote_comparison:{state:'text_differs',snapshot:{type:'reply',text:quotedText,sender_name:'Синтетический турист',may_be_truncated:[...quotedText].length>=500}}}:{};
   return reply({ok:true,conversation_id:Number(data.conversation_id),source_message_id:Number(data.source_message_id),available:true,target_message_id:target,messages:rows,context:{has_before:true,has_after:true},...comparison});
  }

  if(data.action==='ack_read'&&readAcknowledgements){if(data.csrf!=='synthetic-history-csrf')return block('invalid-read-csrf');state.ackCalls.push(data);const id=Number(data.conversation_id),seen=new Set(data.message_ids);for(const m of state.documents[id].filter(m=>m.sender_type==='customer'&&m.id>(state.readMarkers[id]||0))){if(!seen.has(m.id))break;state.readMarkers[id]=m.id;}const body={ok:true,read_state:readState(id)};if(state.ackGate){const gate=state.ackGate;state.ackGate=null;const result=await gate.promise;if(result?.body)return reply(result.body,result.status||200);}return reply(body)}
  if(data.action==='detail'){if(state.deny)return reply({ok:false,error:'forbidden'},403);if(![11,12].includes(Number(data.conversation_id)))return block('invalid-conversation');if(Object.keys(data).some(key=>!['action','csrf','conversation_id','before_id','open_unread'].includes(key)))return block('unexpected-detail-field');const queue=Number(data.before_id)>0?state.older:state.latest;let item=queue.shift();if(typeof item==='function')item=await item(data);if(item?.promise)item=await item.promise;if(item?.abort)return route.abort('failed');if(item?.body)return reply(item.body,item.status||200);if(item?.ok===false)return reply(item,item.status||500);return reply(item||detail(data))}
  if(data.action==='send'&&syntheticSend){state.sends.push(data);const all=state.documents[data.conversation_id];all.push({id:Math.max(0,...all.map(m=>m.id))+1,sender_type:'manager',manager_id:state.accountId,text:data.text,created_at:'2026-10-14 08:01:00'});return reply({ok:true})}
 }
 if(url.pathname==='/manager/pipeline-api.php'){
  if(data.csrf!=='synthetic-history-csrf')return block('invalid-csrf');if(data.action==='catalog')return reply({ok:true,stages:[stage],tags:[],outcomes:{open:'В работе'},close_reasons:{}});if(data.action==='filter_options')return reply({ok:true,filters:{sources:[],managers:[manager()]}});if(data.action==='list'){const item=state.lists.shift();if(item?.body)return reply(item.body,item.status||200);const body={ok:true,conversations:[11,12].map(id=>({...conversation(id),can_edit_pipeline:true,lead_stage:stage,last_text:'Синтетическая переписка',last_sender_type:'customer',unread_count:readAcknowledgements?readState(id).unread_count:0,lead_outcome:'open'}))};if(initialListPending){initialListPending=false;state.initialListEntered.resolve();await state.initialList.promise;}return reply(body)}if(data.action==='detail'){const held=state.leadGate?await state.leadGate.promise:null;if(held?.body&&Number(data.conversation_id)===11)return reply(held.body,held.status||200);return reply(lead(data.conversation_id))}
 }
 if(url.pathname==='/manager/push-status.php')return reply({ok:true,push_status:{is_working:true,notification_path_usable:false,healthy_subscription_count:0,notification_path_reason:'no_subscription'}});
 if(url.pathname==='/manager/push.php'&&method==='GET'&&url.searchParams.get('action')==='key')return reply({ok:true,public_key:Buffer.from([4,...Array(64).fill(1)]).toString('base64url')});
 if(url.pathname==='/manager/notification-events.php'&&data.action==='poll')return reply({ok:true,cursor:0,events:[]});
 return block(data.action);
 });await page.goto(origin+'/manager2/index.php?history-qa=1'+initialHash);if(holdInitialList)await state.initialListEntered.promise;else if(initialAnonymous||initialListFailures)await expect(page.locator('#managerAuthRecovery')).toBeVisible();else await expect(page.locator('#inboxList .leadItem')).toHaveCount(2);state.snapshot=detail;return state;
}
function clean(state,{sends=0}={}){expect(state.unexpected).toEqual([]);expect(state.errors).toEqual([]);expect(state.sends).toHaveLength(sends)}
async function open(page,id=11){if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()&&WorkspaceV2Mobile.getScreen()!=='inbox'))await page.locator('#mobileBack').click();await page.locator('#inboxList [data-conversation-id="'+id+'"]').click();await expect(page.locator('#conversationTitle')).toHaveText(id===11?'Синтетический клиент А':'Синтетический клиент Б');await settled(page)}
async function settled(page){await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));if(await page.evaluate(()=>innerWidth<=430&&WorkspaceV2Mobile.isMobile()))await expect.poll(async()=>Math.round((await page.locator('#conversationZone').boundingBox()).x)).toBe(0)}
async function refresh(page){
 // Invoke once; read settlement without transporting a live async value through CDP.
 await page.evaluate(()=>{
  const state={document,settled:false,rejected:false,error:null};
  window.__qaHistoryRefresh=state;
  state.promise=WorkspaceV2Conversation.refreshVisible();
  state.promise.then(()=>{state.settled=true},error=>{state.rejected=true;state.error=error;state.settled=true});
 });
 await expect.poll(()=>page.evaluate(()=>!window.__qaHistoryRefresh||window.__qaHistoryRefresh.settled)).toBe(true);
 const result=await page.evaluate(()=>{
  const state=window.__qaHistoryRefresh;
  delete window.__qaHistoryRefresh;
  if(state?.rejected)throw state.error;
  return {sameDocument:state?.document===document};
 });
 expect(result).toEqual({sameDocument:true});
 await settled(page);
}
async function revealConversationTool(page,id){const button=page.locator('#'+id),menu=button.locator('xpath=ancestor::details[1]');if(await menu.count()&&!await menu.evaluate(el=>el.open))await menu.locator('summary').click();await expect(button).toBeVisible();return button}
async function chooseAnotherInboxClient(page){const current=await page.evaluate(()=>Number(WorkspaceV2.S.current));const target=await page.locator('#inboxList [data-conversation-id]').evaluateAll((nodes,current)=>nodes.map(n=>Number(n.dataset.conversationId)).find(id=>id!==current),current);expect(target).toBeTruthy();if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile()&&WorkspaceV2Mobile.getScreen()!=='inbox'))await page.locator('#mobileBack').click();await page.locator('#inboxList [data-conversation-id="'+target+'"]').click();}
async function useConversationTool(page,id){if(id==='nextWaitingConversation'&&await page.locator('body.manager2').count()){await chooseAnotherInboxClient(page);return;}await (await revealConversationTool(page,id)).click()}
async function anchor(page){return page.locator('#messages').evaluate(box=>{const top=box.getBoundingClientRect().top,row=[...box.querySelectorAll('.msg')].find(n=>n.getBoundingClientRect().bottom>top+1);return{id:row?.dataset.scrollMessageKey,offset:row?.getBoundingClientRect().top-top}})}
async function sameAnchor(page,before){await settled(page);const row=page.locator('#messages [data-scroll-message-key="'+before.id+'"]');await expect(row).toHaveCount(1);const offset=await row.evaluate(el=>el.getBoundingClientRect().top-document.getElementById('messages').getBoundingClientRect().top);expect(Math.abs(offset-before.offset)).toBeLessThanOrEqual(2)}
async function readTop(page){await page.locator('#messages').evaluate(box=>{box.dispatchEvent(new WheelEvent('wheel',{deltaY:-900,bubbles:true}));box.scrollTop=0});await settled(page)}
async function screenshot(page,browser,width,part){const dir=path.join(root,'manager2-artifacts');fs.mkdirSync(dir,{recursive:true});await page.screenshot({path:path.join(dir,`history-${baseline?'before':'after'}-${browser}-${width}-${part}.png`),animations:'disabled'})}

for(const width of[390,430,768,1440])test.describe('Stable transcript '+width,()=>{
 test.use({viewport:{width,height:844}});
 test('appending retains selection and a playing audio node',async({page,browserName})=>{
  const state=await setup(page,{total:35,media:true});await open(page);await expect(page.locator('#messages audio')).toHaveCount(1);await page.locator('#messages audio').evaluate(async a=>{await a.play();await new Promise(r=>a.readyState>=1?r():a.addEventListener('loadedmetadata',r,{once:true}));a.currentTime=5;await new Promise(r=>a.seeking?a.addEventListener('seeked',r,{once:true}):r());window.syntheticPlayingAudio=a;window.syntheticAudioTime=a.currentTime});await page.locator('#messages [data-scroll-message-key="33"] .msgBody').evaluate(el=>{const r=document.createRange();r.selectNodeContents(el);const s=getSelection();s.removeAllRanges();s.addRange(r);window.syntheticSelectedText=s.toString()});await screenshot(page,browserName,width,'unchanged-selection');state.documents[11].push({id:36,sender_type:'customer',text:'Новое синтетическое сообщение после начала аудио',created_at:'2026-10-14 08:01:00'});await refresh(page);await expect(page.locator('#messages')).toContainText('Новое синтетическое сообщение после начала аудио');const retained=await page.evaluate(()=>({selection:getSelection().toString()===window.syntheticSelectedText,audio:document.querySelector('#messages audio')===window.syntheticPlayingAudio,playing:!document.querySelector('#messages audio').paused,time:document.querySelector('#messages audio').currentTime>=window.syntheticAudioTime-.05}));expect(retained).toEqual({selection:true,audio:true,playing:true,time:true});await screenshot(page,browserName,width,'retained-selection');clean(state);
 });
});

for(const width of [390,430,768,1440])test('Manager2 saved authors stay compact across refresh and older history '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{total:11,pageSize:9});
 const author=(id,name)=>({manager_id:id,name}),managerRow=(row,id,name)=>Object.assign(row,{direction:'outbound',sender_type:'manager',author:author(id,name)});
 const rows=state.documents[11];for(const row of rows){row.direction='inbound';row.sender_type='customer';row.text='Сообщение '+row.id;}
 managerRow(rows[1],8,'Елена');rows[1].text='Сохранила подходящие варианты.';
 managerRow(rows[2],8,'Елена');rows[2].text='Рассказываю об условиях тура.';rows[2].attachments=[{type:'audio',url:origin+'/synthetic-history.wav',name:'Условия тура'}];
 managerRow(rows[3],8,'Елена');rows[3].text='Завтрак включён в стоимость.';
 rows[4].text='Спасибо, посмотрю вечером.';managerRow(rows[5],9,'Ольга');rows[5].text='Уточнила наличие мест.';
 Object.assign(rows[6],{direction:'outbound',sender_type:'ai',text:'Подборка готова к просмотру.'});
 managerRow(rows[7],null,null);rows[7].text='Ранее сохранённый ответ.';
 managerRow(rows[8],7,'Имя текущего пользователя');rows[8].text='Проверю удобное время вылета.';
 managerRow(rows[9],7,'Имя текущего пользователя');rows[9].text='Вернусь с ответом завтра.';rows[10].text='Буду ждать, спасибо.';
 await open(page);const row=id=>page.locator('#messages [data-scroll-message-key="'+id+'"]'),caption=id=>row(id).locator('.messageSender');
 await expect(page.locator('#messages .msg')).toHaveCount(9);
 for(const [id,label,visible] of [[3,'Елена',true],[4,'Елена',false],[5,'Турист',false],[6,'Ольга',true],[7,'Бот',true],[8,'Менеджер',true],[9,'Вы',true],[10,'Вы',false],[11,'Турист',false]]){
  await expect(caption(id)).toHaveText(label);if(visible)await expect(caption(id)).toBeVisible();else await expect(caption(id)).toBeHidden();
 }
 const appearance=await page.locator('#messages .messageSender').evaluateAll(nodes=>nodes.filter(node=>!node.hidden).map(node=>({label:node.textContent,transform:getComputedStyle(node).textTransform,weight:Number(getComputedStyle(node).fontWeight),size:parseFloat(getComputedStyle(node).fontSize)})));
 expect(appearance.every(item=>item.transform==='none'&&item.weight<=600&&item.size<=12)).toBe(true);expect(appearance.some(item=>item.label==='Синтетический менеджер')).toBe(false);
 await page.locator('#replyText').fill('Черновик ответа при чтении истории');await page.locator('#replyFile').setInputFiles({name:'author-draft.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic retained file')});
 const audio=row(3).locator('audio');await audio.scrollIntoViewIfNeeded();await audio.evaluate(async node=>{await node.play();await new Promise(resolve=>node.readyState>=1?resolve():node.addEventListener('loadedmetadata',resolve,{once:true}));});
 await page.locator('#replyText').focus();await page.locator('#replyText').evaluate(node=>node.setSelectionRange(2,9));await readTop(page);
 expect(await page.evaluate(()=>{
  const reply=document.getElementById('replyText'),file=WorkspaceV2Media.captureSelection()?.rows[0]?.row.file,audio=document.querySelector('#messages audio');
  window.authorRetention={reply,text:reply.value,start:reply.selectionStart,end:reply.selectionEnd,file,audio,time:audio.currentTime,rows:[...document.querySelectorAll('#messages .msg')].map(node=>({id:node.dataset.scrollMessageKey,node,body:node.querySelector('.msgBody'),caption:node.querySelector('.messageSender')}))};
  return file instanceof File&&document.activeElement===reply&&!audio.paused;
 })).toBe(true);
 await screenshot(page,browserName,width,'saved-authors');const readsBefore=state.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail').length;
 const longName='Елена '+'ОченьДлиннаяФамилия'.repeat(4);for(const message of rows)if(message.author?.manager_id===8)message.author.name=longName;
 await refresh(page);await expect(caption(3)).toHaveText(longName);await expect(caption(4)).toBeHidden();
 expect(await caption(3).evaluate(node=>{const caption=node.getBoundingClientRect(),bubble=node.parentElement.getBoundingClientRect();return node.scrollWidth<=node.clientWidth+1&&caption.left>=bubble.left&&caption.right<=bubble.right})).toBe(true);
 expect(await page.evaluate(()=>{
  const saved=window.authorRetention,reply=document.getElementById('replyText'),file=WorkspaceV2Media.captureSelection()?.rows[0]?.row.file;
  return {nodes:saved.rows.every(item=>{const node=document.querySelector('#messages [data-scroll-message-key="'+item.id+'"]');return node===item.node&&node.querySelector('.msgBody')===item.body&&node.querySelector('.messageSender')===item.caption}),reply:reply===saved.reply&&reply.value===saved.text,caret:reply.selectionStart===saved.start&&reply.selectionEnd===saved.end,focus:document.activeElement===reply,file:file===saved.file,audio:document.querySelector('#messages audio')===saved.audio&&!saved.audio.paused&&saved.audio.currentTime>=saved.time-.05};
 })).toEqual({nodes:true,reply:true,caret:true,focus:true,file:true,audio:true});
 expect(state.calls.filter(call=>call.path==='/manager/api.php'&&call.action==='detail')).toHaveLength(readsBefore+1);
 await readTop(page);const before=await anchor(page);await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(11);await sameAnchor(page,before);
 await expect(caption(2)).toHaveText(longName);await expect(caption(2)).toBeVisible();await expect(caption(3)).toBeHidden();await expect(caption(4)).toBeHidden();
 expect(await page.evaluate(()=>{
  const saved=window.authorRetention,reply=document.getElementById('replyText');
  return saved.rows.every(item=>document.querySelector('#messages [data-scroll-message-key="'+item.id+'"]')===item.node)&&reply.value===saved.text&&reply.selectionStart===saved.start&&reply.selectionEnd===saved.end&&WorkspaceV2Media.captureSelection().rows[0].row.file===saved.file&&document.querySelector('#messages audio')===saved.audio&&!saved.audio.paused;
 })).toBe(true);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);await readTop(page);await screenshot(page,browserName,width,'saved-authors-older');clean(state);
});

// The old automatic read deliberately stays pending across real shell navigation.
const refreshDetails=state=>state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&!c.before_id).length;
// Cold native media requests, not a timing benchmark: all traffic stays in this
// actual-shell fixture, with real WAV/VP8 decoding and byte-range responses.
for(const width of [390,1440])test('history media waits for explicit playback '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:900});const state=await setup(page,{total:205,httpMedia:true});await open(page);
 await expect(page.locator('#messages audio')).toHaveCount(10);await expect(page.locator('#messages video')).toHaveCount(10);
 expect(await page.locator('#messages audio, #messages video').evaluateAll(players=>players.every(player=>player.controls))).toBe(true);
 await expect(page.locator('#replyText')).toBeEnabled();
 // Native resource selection runs asynchronously after DOM insertion. Settle its
 // actual network lifecycle before counting requests; this is not a latency SLA.
 await page.waitForLoadState('networkidle');
 console.log(JSON.stringify({mediaDemand:browserName,width,phase:'cold-open',requests:state.mediaRequests.length,unique:new Set(state.mediaRequests.map(r=>r.path)).size,offeredBytes:state.mediaRequests.reduce((n,r)=>n+r.offeredBytes,0)}));
 expect(state.mediaRequests).toEqual([]);
 await page.locator('#messages [data-scroll-message-key="200"]').scrollIntoViewIfNeeded();await page.waitForLoadState('networkidle');expect(state.mediaRequests).toEqual([]);await screenshot(page,browserName,width,'media-cold');
 await page.locator('#replyText').fill('Черновик во время прослушивания');await page.locator('#replyFile').setInputFiles({name:'retained.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic only')});
 const audio=page.locator('#messages [data-scroll-message-key="200"] audio'),video=page.locator('#messages [data-scroll-message-key="200"] video');
 // A native WebKit video outside the clipped transcript may suspend frame
 // progression while remaining unpaused. Play the chosen visible control;
 // don't confuse that browser optimization with lost playback on refresh.
 await readTop(page);
 for(const [kind,node,suffix] of [['audio',audio,'wav'],['video',video,'webm']]){
  await node.scrollIntoViewIfNeeded();
  await node.evaluate(async el=>{el.muted=true;el.fixtureEvents=[];for(const type of ['play','playing','pause','waiting','stalled','error'])el.addEventListener(type,()=>el.fixtureEvents.push({type,time:el.currentTime,paused:el.paused,ready:el.readyState}));await el.play()});
  await node.scrollIntoViewIfNeeded();await settled(page);
  try{await expect.poll(()=>node.evaluate(el=>el.currentTime)).toBeGreaterThan(.1)}catch(error){console.log(JSON.stringify({mediaNativeFailure:kind,browserName,width,state:await node.evaluate(el=>({time:el.currentTime,paused:el.paused,ready:el.readyState,network:el.networkState,box:el.getBoundingClientRect().toJSON(),viewport:innerHeight,hidden:document.hidden,events:el.fixtureEvents}))}));throw error}
  expect(state.mediaRequests.some(r=>r.path==='/synthetic-demand/200.'+suffix)).toBe(true);
  await node.evaluate((el,kind)=>{window['demandPlaying'+kind]=el;window['demandTime'+kind]=el.currentTime},kind);
 }
 expect(new Set(state.mediaRequests.map(r=>r.path))).toEqual(new Set(['/synthetic-demand/200.wav','/synthetic-demand/200.webm']));
 await page.locator('#messages [data-scroll-message-key="200"]').scrollIntoViewIfNeeded();await screenshot(page,browserName,width,'media-explicit-play');
 state.documents[11].push({id:206,sender_type:'customer',text:'Новое сообщение при воспроизведении'});await refresh(page);
 await expect(page.locator('#messages [data-scroll-message-key="206"]')).toHaveCount(1);
 await readTop(page);expect(await page.locator('#messages').evaluate(el=>el.scrollTop)).toBe(0);
 const before=await anchor(page);await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages [data-scroll-message-key="1"]')).toHaveCount(1);await settled(page);await sameAnchor(page,before);
 await expect(page.locator('#messages audio')).toHaveCount(11);await expect(page.locator('#messages video')).toHaveCount(11);await page.waitForLoadState('networkidle');
 expect(await page.locator('#messages audio, #messages video').evaluateAll(players=>players.every(player=>player.controls))).toBe(true);
 expect(new Set(state.mediaRequests.map(r=>r.path))).toEqual(new Set(['/synthetic-demand/200.wav','/synthetic-demand/200.webm']));
 for(const [kind,node] of [['audio',audio],['video',video]])expect(await node.evaluate((el,kind)=>el===window['demandPlaying'+kind]&&!el.paused&&el.currentTime>=window['demandTime'+kind],kind)).toBe(true);
 await expect(page.locator('#replyText')).toHaveValue('Черновик во время прослушивания');await expect(page.locator('#mediaSelection')).toContainText('retained.txt');
 await page.locator('#messages [data-scroll-message-key="1"]').scrollIntoViewIfNeeded();await screenshot(page,browserName,width,'media-older-retained');
 expect(state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&c.before_id)).toHaveLength(1);clean(state);
});
for(const [width,height] of [[390,900],[430,900],[768,900],[1440,900],[390,420]])for(const kind of ['audio','video'])test('native '+kind+' keyboard reading survives incoming messages '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:205,httpMedia:true});
 for(const message of state.documents[11])if(message.attachments)message.attachments=message.attachments.filter(a=>a.type===kind);
 await open(page);const draft='Черновик при чтении '+kind;await page.locator('#replyText').fill(draft);await page.locator('#replyFile').setInputFiles({name:'native-reading.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic only')});await page.locator('#replyText').click();
 let focused='';for(let step=0;step<40;step++){await page.keyboard.press('Shift+Tab');focused=await page.evaluate(()=>document.activeElement?.tagName?.toLowerCase());if(focused===kind)break}expect(focused).toBe(kind);await settled(page);
 const before=await page.evaluate(()=>{const media=document.activeElement,rect=media.getBoundingClientRect(),box=document.getElementById('messages').getBoundingClientRect();window.nativeReadingMedia=media;return{offset:rect.top-box.top,visible:rect.bottom>box.top&&rect.top<box.bottom,src:media.getAttribute('src')}});expect(before.visible).toBe(true);
 await screenshot(page,browserName,width,'native-'+kind+'-focus-before-'+height);
 state.documents[11].push({id:206,sender_type:'customer',text:'Новое сообщение при чтении с клавиатуры'});await refresh(page);
 const after=await page.evaluate(()=>{const media=window.nativeReadingMedia,rect=media.getBoundingClientRect(),box=document.getElementById('messages').getBoundingClientRect();return{same:document.activeElement===media&&media.isConnected,offset:rect.top-box.top,visible:rect.bottom>box.top&&rect.top<box.bottom,src:media.getAttribute('src')}});
 expect(after.same).toBe(true);expect(after.visible).toBe(true);expect(Math.abs(after.offset-before.offset)).toBeLessThanOrEqual(2);expect(after.src).toBe(before.src);expect(await page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(false);
 await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toContainText('native-reading.txt');await screenshot(page,browserName,width,'native-'+kind+'-focus-retained-'+height);
 await useConversationTool(page,'jumpToLatest');await expect.poll(()=>page.evaluate(()=>WorkspaceV2Jump.distanceFromLatest())).toBeLessThanOrEqual(2);expect(await page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(true);clean(state);
});
for(const [width,height] of [[390,900],[430,900],[768,900],[1440,900],[390,420]])for(const kind of ['file','photo','details'])test('transcript '+kind+' keyboard reading survives incoming messages '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:205});const message=state.documents[11].find(m=>m.id===200);
 if(kind==='file')message.attachments=[{type:'file',name:'Условия200.pdf',url:origin+'/synthetic-demand/200.pdf'}];
 if(kind==='photo')message.attachments=[{type:'image',name:'Фото200.png',url:origin+'/synthetic-reading.png'}];
 if(kind==='details'){message.direction='inbound';message.service_action={type:'callback',label:'Запросил менеджера',raw_payload:'manager_after_tours'};}
 const photoGate=deferred();if(kind==='photo')await page.route(origin+'/synthetic-reading.png',async route=>{await photoGate.promise;await route.fulfill({contentType:'image/png',body:Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aV1sAAAAASUVORK5CYII=','base64')})});
 await open(page);const draft='Черновик при чтении '+kind;await page.locator('#replyText').fill(draft);await page.locator('#replyFile').setInputFiles({name:'transcript-reading.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic only')});await page.evaluate(()=>window.transcriptReadingFile=document.getElementById('replyFile').files[0]);await page.locator('#replyText').click();
 const target=kind==='details'?'summary':'a';let focused=false;for(let step=0;step<40;step++){await page.keyboard.press('Shift+Tab');focused=await page.evaluate(target=>document.activeElement?.matches(target)&&document.activeElement.closest('[data-scroll-message-key="200"]')!==null,target);if(focused)break}expect(focused).toBe(true);await settled(page);
 const before=await page.evaluate(()=>{const node=document.activeElement,rect=node.getBoundingClientRect(),box=document.getElementById('messages').getBoundingClientRect();window.transcriptReadingNode=node;return{offset:rect.top-box.top,visible:rect.bottom>box.top&&rect.top<box.bottom}});expect(before.visible).toBe(true);await screenshot(page,browserName,width,'transcript-'+kind+'-before-'+height);
 if(kind==='photo'){photoGate.resolve();await expect.poll(()=>page.locator('#messages [data-scroll-message-key="200"] img').evaluate(img=>img.complete&&img.naturalWidth>0)).toBe(true);await settled(page);const loaded=await page.evaluate(()=>{const node=window.transcriptReadingNode,rect=node.getBoundingClientRect(),box=document.getElementById('messages').getBoundingClientRect();return{same:node===document.activeElement,offset:rect.top-box.top,visible:rect.bottom>box.top&&rect.top<box.bottom}});expect(loaded.same).toBe(true);expect(loaded.visible).toBe(true);expect(Math.abs(loaded.offset-before.offset)).toBeLessThanOrEqual(2);}
 state.documents[11].push({id:206,sender_type:'customer',text:'Новое сообщение во время чтения вложения'});await refresh(page);await expect(page.locator('#messages [data-scroll-message-key="206"]')).toHaveCount(1);
 const after=await page.evaluate(()=>{const node=window.transcriptReadingNode,rect=node.getBoundingClientRect(),box=document.getElementById('messages').getBoundingClientRect();return{same:node===document.activeElement&&node.isConnected,offset:rect.top-box.top,visible:rect.bottom>box.top&&rect.top<box.bottom,file:document.getElementById('replyFile').files[0]===window.transcriptReadingFile}});
 expect(after.same).toBe(true);expect(after.visible).toBe(true);expect(Math.abs(after.offset-before.offset)).toBeLessThanOrEqual(2);expect(after.file).toBe(true);expect(await page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(false);await expect(page.locator('#replyText')).toHaveValue(draft);await screenshot(page,browserName,width,'transcript-'+kind+'-retained-'+height);
 await useConversationTool(page,'jumpToLatest');await expect.poll(()=>page.evaluate(()=>WorkspaceV2Jump.distanceFromLatest())).toBeLessThanOrEqual(2);expect(await page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(true);clean(state);
});
test('history media keeps explicit native error fallback without loading other files',async({page,browserName})=>{
 await page.setViewportSize({width:390,height:420});const state=await setup(page,{total:205,httpMedia:true});await open(page);await page.waitForLoadState('networkidle');expect(state.mediaRequests).toEqual([]);
 for(const [kind,suffix,label] of [['audio','wav','Аудио 200'],['video','webm','Видео 200']]){
  state.mediaFailure='/synthetic-demand/200.'+suffix;const node=page.locator('#messages [data-scroll-message-key="200"] '+kind);
  await node.evaluate(async el=>{el.muted=true;try{await el.play()}catch(e){if(!['NotSupportedError','AbortError'].includes(e.name))throw e}});
  const link=page.locator('#messages [data-scroll-message-key="200"] a').filter({hasText:'Не удалось загрузить: '+label});
  await expect(link).toHaveAttribute('href',origin+state.mediaFailure);await expect(link).toHaveAttribute('target','_blank');
  expect(state.mediaRequests.filter(r=>r.path===state.mediaFailure).every(r=>r.status===404)).toBe(true);
 }
 expect(new Set(state.mediaRequests.map(r=>r.path))).toEqual(new Set(['/synthetic-demand/200.wav','/synthetic-demand/200.webm']));
 await page.locator('#messages [data-scroll-message-key="200"] a').last().scrollIntoViewIfNeeded();await screenshot(page,browserName,390,'media-explicit-failure');clean(state);
});
const refreshLists=state=>state.calls.filter(c=>c.action==='list').length;
async function focusRefresh(page){await page.evaluate(()=>window.dispatchEvent(new Event('focus')))}
async function holdAutomatic(page,state){
 const hold=deferred(),before=refreshDetails(state);state.latest.push(hold);
 await focusRefresh(page);await expect.poll(()=>refreshDetails(state)).toBe(before+1);return hold;
}
async function proveCurrentFlight(page,state,old,id){
 const current=await holdAutomatic(page,state),details=refreshDetails(state),lists=refreshLists(state);
 const obsoleteResponse=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.status()===401);
 old.resolve({body:{ok:false,error:'unauthorized'},status:401});await (await obsoleteResponse).finished();await settled(page);
 await expect(page.locator('#managerAuthRecovery')).toBeHidden();
 expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);
 await page.evaluate(()=>{for(let i=0;i<5;i++)window.dispatchEvent(new Event('focus'))});await settled(page);
 expect(refreshDetails(state)).toBe(details);expect(refreshLists(state)).toBe(lists);
 expect(await page.evaluate(()=>WorkspaceV2Conversation.refreshVisible())).toBe(false);
 const all=state.documents[id],nextId=all.at(-1).id+1;
 all.push({id:nextId,sender_type:'customer',text:'Новое входящее без ожидания старого запроса',created_at:'2026-10-14 08:02:00'});
 current.resolve(state.snapshot({conversation_id:id}));
 await expect(page.locator('#messages [data-scroll-message-key="'+nextId+'"]')).toHaveCount(1);
 await focusRefresh(page);await expect.poll(()=>refreshDetails(state)).toBe(details+1);
 await expect(page.locator('#composer')).toBeVisible();return nextId;
}
for(const width of [390,430,768,1440])test('obsolete automatic detail releases the new conversation at '+width+'x420',async({page,browserName})=>{
 await page.setViewportSize({width,height:420});const state=await setup(page,{total:35,media:true});state.documents[12]=messages(35,true);await open(page);
 await page.locator('#replyText').fill('Черновик клиента А');await page.locator('#replyFile').setInputFiles({name:'client-a.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic A')});
 const old=await holdAutomatic(page,state);
 await open(page,12);await page.locator('#replyText').fill('Точный черновик клиента Б\nБез отправки');await page.locator('#replyFile').setInputFiles({name:'client-b.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic B')});
 await page.locator('#messages audio').evaluate(async audio=>{await audio.play();window.refreshPlayingAudio=audio});
 await page.locator('#messages').hover();await page.mouse.wheel(0,-20000);
 // WebKit wheel scrolling is asynchronous: capture only after the native scroll
 // and its reading state reach the earlier-history boundary before capturing.
 await expect.poll(()=>page.evaluate(()=>({top:document.getElementById('messages').scrollTop,following:WorkspaceV2Jump.isFollowingLatest()}))).toEqual({top:0,following:false});await settled(page);
 expect(await page.evaluate(()=>WorkspaceV2Jump.isFollowingLatest())).toBe(false);const before=await anchor(page);
 await proveCurrentFlight(page,state,old,12);await sameAnchor(page,before);
 expect(await page.locator('#messages audio').evaluate(audio=>audio===window.refreshPlayingAudio&&!audio.paused)).toBe(true);
 await expect(page.locator('#replyText')).toHaveValue('Точный черновик клиента Б\nБез отправки');await expect(page.locator('#mediaSelection')).toContainText('client-b.txt');
 const send=await page.locator('#sendReply').boundingBox();expect(send.y+send.height).toBeLessThanOrEqual(421);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);
 await screenshot(page,browserName,width,'refresh-context-short');
 await open(page,11);await expect(page.locator('#replyText')).toHaveValue('Черновик клиента А');await expect(page.locator('#mediaSelection')).toContainText('client-a.txt');
 await open(page,12);await expect(page.locator('#replyText')).toHaveValue('Точный черновик клиента Б\nБез отправки');await expect(page.locator('#mediaSelection')).toContainText('client-b.txt');clean(state);
});
for(const width of [390,1440])for(const owner of [7,8])test('obsolete automatic detail releases recovered account '+owner+' at '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:900});const state=await setup(page,{total:3});await open(page);
 await page.locator('#replyText').fill('Приватный черновик прежнего аккаунта');await page.locator('#replyFile').setInputFiles({name:'private.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic private')});
 const old=await holdAutomatic(page,state);state.unauthorized=true;
 await page.evaluate(()=>WorkspaceV2.api('counts').catch(()=>null));await expect(page.locator('#managerAuthRecovery')).toBeVisible();state.accountId=owner;
 await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();
 await expect(page.locator('#managerAuthRecovery')).toBeHidden();if(owner===8)await open(page);else await expect(page.locator('#composer')).toBeVisible();
 await expect(page.locator('#replyText')).toHaveValue(owner===7?'Приватный черновик прежнего аккаунта':'');
 if(owner===7)await expect(page.locator('#mediaSelection')).toContainText('private.txt');else await expect(page.locator('.mediaSelectedItem')).toHaveCount(0);
 await page.locator('#replyText').fill('Текущий подтверждённый аккаунт');await proveCurrentFlight(page,state,old,11);
 expect(await page.evaluate(()=>WorkspaceV2.S.manager.id)).toBe(owner);await expect(page.locator('#replyText')).toHaveValue('Текущий подтверждённый аккаунт');
 await screenshot(page,browserName,width,'refresh-recovery-'+owner);clean(state);
});

// Execute the exact worker with synthetic Clients, then deliver its command via
// the browser's EventTarget to the real receiver/core/Conversation. This does not
// create an OS notification or claim a native notificationclick reproduction.
const notificationWorker=fs.readFileSync(path.join(assetRoot,'manager/sw.js'),'utf8');
async function notificationClick(page,id,definitions=[{path:'/manager/push-enable.php'},{path:'/manager2/admin.php'},{path:'/manager/',focusFails:true},{path:'/manager2/'}]){
 return page.evaluate(async({source,id,definitions})=>{
  const handlers={},calls=[],fallbacks=[];
  const clients=definitions.map(def=>{const client={url:location.origin+def.path,async focus(){calls.push(['focus',def.path]);if(def.focusFails)throw Error('Synthetic unfocusable client');return client;},postMessage(data){calls.push(['post',def.path]);if(/^\/manager2?\/(?:index\.php)?$/.test(def.path))navigator.serviceWorker.dispatchEvent(new MessageEvent('message',{data}));}};return client;});
  const worker={location:{href:location.origin+'/manager/sw.js'},addEventListener(type,fn){handlers[type]=fn;},clients:{matchAll:async()=>clients,openWindow:async url=>{fallbacks.push(url);}}};
  new Function('self','importScripts',source)(worker,()=>{});let wait;
  handlers.notificationclick({notification:{data:{conversationId:id,url:'./'},close(){}},waitUntil(p){wait=p;}});await wait;return{calls,fallbacks};
 },{source:notificationWorker,id,definitions});
}
async function notificationLogin(page){await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect(page.locator('#managerAuthRecovery')).toBeHidden();}

const supersessionDraft='Новый клиент Б после уведомления\n  Точный черновик до повторного входа';
const supersessionFile='notification-supersession-B.txt';
const notificationTargets=state=>state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&!c.before_id).map(c=>Number(c.conversation_id));
async function supersessionStart(page,{width,height=844,withReply=true}={}){
 await page.setViewportSize({width,height});const state=await setup(page,{total:3,notificationState:'held-register',initialHash:'#conversation=11',holdInitialList:true});
 expect(await page.evaluate(()=>WorkspaceV2.S.booting)).toBe(true);expect(notificationTargets(state)).toEqual([]);
 if(withReply){
  const routed=await notificationClick(page,12);expect(routed.calls.filter(c=>c[0]==='post')).toEqual([['post','/manager2/']]);expect(routed.fallbacks).toEqual([]);
  await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();await settled(page);
  await page.locator('#replyText').fill(supersessionDraft);await page.locator('#replyFile').setInputFiles({name:supersessionFile,mimeType:'text/plain',buffer:Buffer.from('Synthetic supersession file B')});
  await page.evaluate(()=>{window.supersessionFile=document.getElementById('replyFile').files[0];window.supersessionInput=document.getElementById('replyText');});
 }
 return state;
}
async function supersessionExpire(page,state,{alreadyExpired=false}={}){
 if(!alreadyExpired){state.counts.push({body:{ok:false,error:'unauthorized'},status:401});await page.evaluate(()=>WorkspaceV2.api('counts').catch(()=>{}));}
 await expect(page.locator('#managerAuthRecovery')).toBeVisible();
 const oldList=page.waitForResponse(r=>r.url().endsWith('/manager/pipeline-api.php')&&r.request().postDataJSON()?.action==='list');state.initialList.resolve();await(await oldList).finished();
 await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.booting)).toBe(false);
}
async function supersessionLogin(page,{targetRead=false}={}){
 const inbox=page.waitForResponse(r=>r.url().endsWith('/manager/pipeline-api.php')&&r.request().postDataJSON()?.action==='list');
 const detail=targetRead?page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='detail'):null;
 await notificationLogin(page);await(await inbox).finished();if(detail)await(await detail).finished();await page.evaluate(()=>new Promise(r=>requestAnimationFrame(()=>requestAnimationFrame(r))));
}
async function supersessionReply(page){
 await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.current)).toBe(12);
 await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue(supersessionDraft);await expect(page.locator('#mediaSelection')).toContainText(supersessionFile);
 expect(await page.evaluate(()=>document.getElementById('replyText')===supersessionInput&&document.getElementById('replyFile').files[0]===supersessionFile)).toBe(true);
}
for(const [width,height] of [[390,844],[430,844],[768,844],[1440,844],[390,420]])test('notification supersession keeps newer reply after startup expiry at '+width+'x'+height,async({page,browserName})=>{
 const state=await supersessionStart(page,{width,height});await supersessionExpire(page,state);await supersessionLogin(page,{targetRead:true});await supersessionReply(page);
 expect(notificationTargets(state)).toEqual([12,12]);expect(await page.evaluate(()=>location.hash)).toBe('');await settled(page);await screenshot(page,browserName,width,'notification-supersession-retained-'+height);
 await notificationClick(page,11);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#mediaSelection')).not.toContainText(supersessionFile);await settled(page);
 if(width<=1100){await page.goBack();await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await settled(page);}else await notificationClick(page,12);
 await supersessionReply(page);await page.locator('#replyText').click();await page.locator('#replyText').press('End');const caret=await page.locator('#replyText').evaluate(el=>({start:el.selectionStart,end:el.selectionEnd}));await page.locator('#replyText').press('!');await expect(page.locator('#replyText')).toHaveValue(supersessionDraft.slice(0,caret.start)+'!'+supersessionDraft.slice(caret.end));
 await screenshot(page,browserName,width,'notification-supersession-return-'+height);clean(state);
});
for(const status of [401,403,404,500])test('notification supersession failed newer detail '+status+' never restores obsolete target',async({page,browserName})=>{
 const width=390,state=await supersessionStart(page,{width,withReply:false});state.latest.push({body:{ok:false,error:'synthetic_newer_target'},status});await notificationClick(page,12);
 await expect.poll(()=>notificationTargets(state).length).toBe(1);if(status!==401)await expect(page.locator('#conversationLoadStatus')).toContainText('Не удалось открыть диалог');
 await supersessionExpire(page,state,{alreadyExpired:status===401});await supersessionLogin(page);
 expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(0);expect(notificationTargets(state)).toEqual([12]);expect(await page.evaluate(()=>location.hash)).toBe('');await expect(page.locator('#composer')).toBeHidden();
 await notificationClick(page,12);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();await page.locator('#replyText').fill('Повторный выбор только по явному действию');await screenshot(page,browserName,width,'notification-supersession-failure-'+status);clean(state);
});
for(const width of [390,1440])test('notification supersession new account discards old reply and File at '+width,async({page,browserName})=>{
 const state=await supersessionStart(page,{width});await supersessionExpire(page,state);state.accountId=8;await supersessionLogin(page);
 expect(await page.evaluate(()=>[WorkspaceV2.S.manager.id,WorkspaceV2.S.current])).toEqual([8,0]);expect(notificationTargets(state)).toEqual([12]);expect(await page.evaluate(()=>location.hash)).toBe('');await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#composer')).toBeHidden();await expect(page.locator('#mediaSelection')).not.toContainText(supersessionFile);expect(await page.locator('#replyFile').evaluate(el=>el.files.length)).toBe(0);
 await notificationClick(page,12);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#mediaSelection')).not.toContainText(supersessionFile);expect(await page.locator('#replyFile').evaluate(el=>el.files.length)).toBe(0);await page.locator('#replyText').fill('Только новый аккаунт');await screenshot(page,browserName,width,'notification-supersession-new-account');clean(state);
});

for(const width of [390,430,768,1440])test('notification reauth cold target survives repeated Inbox401 at '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{total:3,notificationState:'held-register',initialHash:'#conversation=12',initialListFailures:2});
 expect(await page.evaluate(()=>location.hash)).toBe('#conversation=12');expect(refreshDetails(state)).toBe(0);
 await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();
 await expect.poll(()=>refreshLists(state)).toBe(2);await expect(page.locator('#managerAuthSubmit')).toBeEnabled();expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(true);expect(await page.evaluate(()=>location.hash)).toBe('#conversation=12');
 await notificationLogin(page);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();expect(refreshDetails(state)).toBe(1);expect(await page.evaluate(()=>location.hash)).toBe('');
 await page.locator('#replyText').fill('После повторного входа — нужному клиенту');await screenshot(page,browserName,width,'notification-reauth-cold-target');clean(state);
});

for(const width of [390,430,768,1440])test('notification reauth keeps typed login and pending submit at '+width,async({page,browserName})=>{
 const height=width===390?420:844;await page.setViewportSize({width,height});const state=await setup(page,{total:3,notificationState:'rejected-register',initialAnonymous:true}),password=page.locator('#managerAuthPassword');
 await page.locator('#managerAuthLogin').fill('synthetic-owner');await password.fill('typed-synthetic-password');await password.focus();await password.evaluate(el=>el.setSelectionRange(2,7,'backward'));
 const generation=await page.evaluate(()=>WorkspaceV2.S.authGeneration);await notificationClick(page,12);await notificationClick(page,11);
 await expect(page.locator('#managerAuthLogin')).toHaveValue('synthetic-owner');await expect(password).toHaveValue('typed-synthetic-password');await expect(password).toBeFocused();expect(await password.evaluate(el=>[el.selectionStart,el.selectionEnd,el.selectionDirection])).toEqual([2,7,'backward']);expect(await page.evaluate(()=>WorkspaceV2.S.authGeneration)).toBe(generation);expect(refreshDetails(state)).toBe(0);
 const login=deferred();state.logins.push(login);await page.locator('#managerAuthSubmit').click();await expect(page.locator('#managerAuthSubmit')).toBeDisabled();await expect(page.locator('#managerAuthSubmit')).toHaveText('Входим…');
 await notificationClick(page,12);await expect(page.locator('#managerAuthSubmit')).toBeDisabled();await expect(page.locator('#managerAuthSubmit')).toHaveText('Входим…');await expect(password).toHaveValue('typed-synthetic-password');await screenshot(page,browserName,width,'notification-reauth-pending-submit-'+height);
 login.resolve();await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();expect(refreshDetails(state)).toBe(1);expect(state.calls.filter(c=>c.action==='login')).toHaveLength(1);expect(await page.evaluate(()=>location.hash)).toBe('');clean(state);
});

for(const width of [390,1440])test('notification reauth discards old account intent before another Inbox401 at '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{total:3,notificationState:'rejected-register',initialHash:'#conversation=12',initialListFailures:1});state.accountId=8;state.lists.push({body:{ok:false,error:'unauthorized'},status:401});
 await page.locator('#managerAuthLogin').fill('synthetic-account8');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect.poll(()=>refreshLists(state)).toBe(2);await expect(page.locator('#managerAuthSubmit')).toBeEnabled();
 expect(await page.evaluate(()=>WorkspaceV2.S.manager.id)).toBe(8);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(true);expect(await page.evaluate(()=>location.hash)).toBe('');
 await notificationLogin(page);expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(0);expect(refreshDetails(state)).toBe(0);await open(page,11);await page.locator('#replyText').fill('Только новый аккаунт');await screenshot(page,browserName,width,'notification-reauth-new-account');clean(state);
});

for(const width of [390,1440])test('notification reauth retains the previous draft and File through repeated login at '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{total:3,notificationState:'held-register'});await open(page);const draft='Точный черновик до повторного входа\n  Продолжение';await page.locator('#replyText').fill(draft);await page.locator('#replyFile').setInputFiles({name:'notification-reauth-retained.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic reauth retained')});await page.evaluate(()=>window.reauthFile=document.getElementById('replyFile').files[0]);
 state.latest.push({body:{ok:false,error:'unauthorized'},status:401});await refresh(page);await expect(page.locator('#managerAuthRecovery')).toBeVisible();await notificationClick(page,12);state.lists.push({body:{ok:false,error:'unauthorized'},status:401});const lists=refreshLists(state);
 await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect.poll(()=>refreshLists(state)).toBe(lists+1);await expect(page.locator('#managerAuthSubmit')).toBeEnabled();expect(await page.evaluate(()=>location.hash)).toBe('#conversation=12');
 await notificationLogin(page);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');
 if(width<=1100){await page.goBack();await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await settled(page);}else await open(page,11);
 await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toContainText('notification-reauth-retained.txt');expect(await page.evaluate(()=>document.getElementById('replyFile').files[0]===reauthFile)).toBe(true);await screenshot(page,browserName,width,'notification-reauth-retained-reply');clean(state);
});

for(const [width,height,mode] of [[390,844,'held-register'],[430,844,'rejected-register'],[768,844,'held-register'],[1440,844,'rejected-register'],[390,420,'held-register'],[390,844,'held-ready'],[1440,844,'rejected-ready']])test('notification navigation retains the current reply then opens the next client '+width+'x'+height+' '+mode,async({page,browserName})=>{
 const proof=await prepareRetainedHistory(page,{width,height,notificationState:mode}),state=proof.state;
 const reads=refreshDetails(state),length=await page.evaluate(()=>history.length);
 await page.locator('#replyText').evaluate(el=>{window.notificationFile=document.getElementById('replyFile').files[0];window.notificationInput=el;});
 const routed=await notificationClick(page,11);expect(routed.calls.filter(c=>c[0]==='post')).toEqual([['post','/manager2/']]);expect(routed.fallbacks).toEqual([]);
 await expect.poll(()=>refreshDetails(state)).toBe(reads+1);await assertRetainedHistory(page,proof);expect(await page.evaluate(()=>history.length)).toBe(length);
 expect(await page.evaluate(()=>document.getElementById('replyText')===notificationInput&&document.getElementById('replyFile').files[0]===notificationFile)).toBe(true);
 await page.evaluate(async mode=>{if(mode==='held-register')notificationFixture.release();if(mode==='held-ready')notificationFixture.releaseReady();if(mode==='rejected-ready')notificationFixture.rejectReady();await WorkspaceV2Notifications.init();},mode);
 expect(refreshDetails(state)).toBe(reads+1);expect(await page.evaluate(()=>notificationFixture.registrations)).toBe(1);
 await screenshot(page,browserName,width,'notification-retained-'+mode+'-'+height);
 await notificationClick(page,12);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#messages .msg')).toHaveCount(3);await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('#mediaSelection')).not.toContainText('retained-history.txt');
 await page.locator('#replyText').fill('Ответ клиенту Б из уведомления');await page.locator('#replyFile').setInputFiles({name:'notification-B.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic B')});
 await screenshot(page,browserName,width,'notification-target-'+mode+'-'+height);
 if(width<=1100){await page.goBack();await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await settled(page);}else await open(page,11);
 await expect(page.locator('#replyText')).toHaveValue(proof.draft);await expect(page.locator('#mediaSelection')).toContainText('retained-history.txt');await page.locator('#replyText').click();await page.locator('#replyText').press('End');const caret=await page.locator('#replyText').evaluate(el=>({start:el.selectionStart,end:el.selectionEnd}));await page.locator('#replyText').press('!');await expect(page.locator('#replyText')).toHaveValue(proof.draft.slice(0,caret.start)+'!'+proof.draft.slice(caret.end));
 clean(state);
});

for(const status of [401,403,404,500])test('notification navigation current detail '+status+' keeps canonical recovery',async({page,browserName})=>{
 const proof=await prepareRetainedHistory(page,{width:390,notificationState:'ready'}),state=proof.state;state.latest.push({body:{ok:false,error:'synthetic'},status});const reads=refreshDetails(state);
 await notificationClick(page,12,[{path:'/manager2/'}]);await expect.poll(()=>refreshDetails(state)).toBe(reads+1);
 if(status===401){await expect(page.locator('#managerAuthRecovery')).toBeVisible();await expect(page.locator('#composer')).toBeHidden();await notificationLogin(page);await expect(page.locator('#replyText')).toHaveValue(proof.draft);await expect(page.locator('#mediaSelection')).toContainText('retained-history.txt');}else await assertRetainedHistory(page,proof);
 expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);await screenshot(page,browserName,390,'notification-failure-'+status);clean(state);
});

for(const anonymous of [false,true])test('notification navigation new-tab fragment opens once after login anonymous='+anonymous,async({page,browserName})=>{
 const width=anonymous?390:1440;await page.setViewportSize({width,height:844});const state=await setup(page,{total:3,notificationState:'rejected-register',initialHash:'#conversation=12',initialAnonymous:anonymous});
 if(anonymous)await notificationLogin(page);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#replyText')).toBeEnabled();expect(refreshDetails(state)).toBe(1);expect(await page.evaluate(()=>location.hash)).toBe('');
 await page.locator('#replyText').fill('Новая вкладка: ответ правильному клиенту');await screenshot(page,browserName,width,'notification-new-tab-'+anonymous);clean(state);
});

for(const status of [200,401])test('notification navigation late detail cannot restore an old account '+status,async({page})=>{
 await page.setViewportSize({width:1440,height:844});const state=await setup(page,{total:3,notificationState:'held-register'});await open(page);await page.locator('#replyText').fill('Приватный текст аккаунта А');await page.locator('#replyFile').setInputFiles({name:'notification-private-A.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic A')});
 const gate=deferred();state.latest.push(gate);const reads=refreshDetails(state);await notificationClick(page,12,[{path:'/manager2/'}]);await expect.poll(()=>refreshDetails(state)).toBe(reads+1);await page.evaluate(()=>WorkspaceV2.showAuthRecovery());state.accountId=8;await notificationLogin(page);await open(page,11);await page.locator('#replyText').fill('Только аккаунт Б');
 const received=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.status()===status);gate.resolve(status===200?state.snapshot({conversation_id:12}):{body:{ok:false,error:'unauthorized'},status:401});await(await received).finished();await settled(page);
 await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await expect(page.locator('#replyText')).toHaveValue('Только аккаунт Б');await expect(page.locator('#mediaSelection')).not.toContainText('notification-private-A.txt');await expect(page.locator('#managerAuthRecovery')).toBeHidden();expect(await page.evaluate(()=>WorkspaceV2.S.manager.id)).toBe(8);await page.evaluate(()=>notificationFixture.release());clean(state);
});

const olderDetails=state=>state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&Number(c.before_id)>0);
async function prepareRetainedHistory(page,{width=1440,height=844,holdLead=false,stackedHistory=false,notificationState=''}={}){
 await page.setViewportSize({width,height});const state=await setup(page,{total:800,media:true,holdLead,waiting:stackedHistory,notificationState});
 if(stackedHistory){
  await open(page,12);await page.locator('#replyText').fill('Черновик клиента Б перед переходом');
  await page.locator('#replyFile').setInputFiles({name:'original-B.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic B file')});
  // Build the same B -> A conversation stack through its canonical owner.
  // Visiting Inbox here would replace the history entry this Back/Forward test needs.
  await page.evaluate(()=>WorkspaceV2Conversation.open(11));await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await settled(page);
 }else await open(page);
 await page.evaluate(()=>WorkspaceV2Conversation.loadOlder());await expect(page.locator('#messages .msg')).toHaveCount(400);
 await page.locator('#replyText').fill('Точный черновик после неудачного перехода\nПродолжаем отвечать клиенту А');
 await page.locator('#replyFile').setInputFiles({name:'retained-history.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic retained file')});
 await page.locator('#messages audio').evaluate(async audio=>{audio.muted=true;await audio.play();window.retainedPlayingAudio=audio;window.retainedAudioTime=audio.currentTime});
 await readTop(page);await expect.poll(()=>page.locator('#messages').evaluate(box=>box.scrollTop)).toBe(0);
 const before=await anchor(page);
 await page.locator('#messages [data-scroll-message-key="402"] .msgBody').evaluate(el=>{const r=document.createRange();r.selectNodeContents(el);getSelection().removeAllRanges();getSelection().addRange(r);window.retainedSelection=getSelection().toString();window.retainedMessageRow=el.closest('.msg');window.retainedComposer=document.getElementById('composer');window.retainedReply=document.getElementById('replyText')});
 return{state,before,draft:await page.locator('#replyText').inputValue()};
}
async function assertRetainedHistory(page,{before,draft},count=400){
 await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await expect(page.locator('#messages .msg')).toHaveCount(count);
 await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue(draft);
 await expect(page.locator('#mediaSelection')).toContainText('retained-history.txt');
 expect(await page.evaluate(()=>document.getElementById('composer')===window.retainedComposer&&document.getElementById('replyText')===window.retainedReply&&document.querySelector('#messages [data-scroll-message-key="402"]')===window.retainedMessageRow)).toBe(true);
 expect(await page.evaluate(()=>getSelection().toString()===window.retainedSelection)).toBe(true);
 expect(await page.locator('#messages audio').evaluate(audio=>audio===window.retainedPlayingAudio&&!audio.paused&&audio.currentTime>=window.retainedAudioTime-.05)).toBe(true);
 await sameAnchor(page,before);
}
for(const [width,height] of [[390,844],[430,844],[768,844],[1440,844],[390,420]])test('assistant return retains loaded history, audio and reply '+width+'x'+height,async({page,browserName})=>{
 const proof=await prepareRetainedHistory(page,{width,height}),{state}=proof;
 const item={conversation_id:11,display_name:'Синтетический клиент А',channel:'max',last_message_at:'2026-10-14 08:00:00',tasks:[],recommendation:null},assistantReads=[];
 await page.route('**/manager/assistant-api.php',async route=>{
  const data=route.request().postDataJSON();assistantReads.push(data.action);expect(data.csrf).toBe('synthetic-history-csrf');
  expect(['list','detail']).toContain(data.action);
  await route.fulfill({contentType:'application/json',body:JSON.stringify(data.action==='list'?{ok:true,items:[item],has_more:false,next_cursor:null}:{ok:true,item})});
 });
 await page.evaluate(()=>window.assistantRetainedFile=document.getElementById('replyFile').files[0]);
 const details=refreshDetails(state),older=olderDetails(state).length,historyLength=await page.evaluate(()=>history.length);
 await screenshot(page,browserName,width,'assistant-return-before-'+height);
 const globalEntry=false;await page.evaluate(()=>WorkspaceV2Assistant.open(11));
 await expect(page.locator('#assistantDetail')).toContainText('Нет свежего разбора');
 await page.locator('#assistantConversation').click();await expect(page.locator('#assistantDialog')).not.toBeVisible();await settled(page);
 await expect(page.locator('.m2ConversationMenu')).not.toHaveAttribute('open','');
 await expect(page.locator('#messages .msg')).toHaveCount(400);
 await expect(page.locator('#replyText')).toHaveValue(proof.draft);await expect(page.locator('#replyText')).toBeEnabled();
 await expect(page.locator('#mediaSelection')).toContainText('retained-history.txt');
 expect(await page.evaluate(()=>document.getElementById('replyFile').files[0]===window.assistantRetainedFile&&document.querySelector('#messages [data-scroll-message-key="402"]')===window.retainedMessageRow)).toBe(true);
 expect(await page.locator('#messages audio').evaluate(audio=>audio===window.retainedPlayingAudio&&!audio.paused&&audio.currentTime>=window.retainedAudioTime-.05)).toBe(true);
 await sameAnchor(page,proof.before);expect(refreshDetails(state)).toBe(details+1);expect(olderDetails(state)).toHaveLength(older);
 expect(assistantReads).toEqual(globalEntry?['list','detail']:['detail']);await screenshot(page,browserName,width,'assistant-return-after-'+height);
 expect(await page.evaluate(()=>history.length)).toBe(historyLength);
 if(await page.evaluate(()=>WorkspaceV2Mobile.isMobile())){
  await page.locator('#mobileBack').click();await expect.poll(()=>page.evaluate(()=>WorkspaceV2Mobile.getScreen())).toBe('inbox');
  await page.locator('#inboxList [data-conversation-id="12"]').click();
 }else await page.locator('#inboxList [data-conversation-id="12"]').click();
 await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#messages .msg')).toHaveCount(3);await expect(page.locator('#replyText')).toHaveValue('');
 await expect(page.locator('#mediaSelection')).not.toContainText('retained-history.txt');clean(state);
});
for(const [width,height,outcome] of [[390,844,'500'],[430,844,'500'],[768,844,'500'],[1440,844,'500'],[390,420,'500'],...[403,404,'network','application','mismatched'].map(status=>[1440,844,String(status)])]){
 test('retained history survives failed target '+outcome+' at '+width+'x'+height,async({page,browserName})=>{
  const saved=await prepareRetainedHistory(page,{width,height}),{state}=saved,history=await page.evaluate(()=>WorkspaceV2History.getState()),details=refreshDetails(state),older=olderDetails(state).length;
  state.latest.push(outcome==='network'?{abort:true}:outcome==='application'?{body:{ok:false,error:'synthetic_target'},status:200}:outcome==='mismatched'?{body:{...state.snapshot({conversation_id:12}),conversation:{...state.snapshot({conversation_id:12}).conversation,id:999}}}:{body:{ok:false,error:'synthetic_target'},status:Number(outcome)});
  expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(false);await settled(page);
  await expect(page.locator('#conversationLoadStatus')).toContainText('Текущий диалог не изменён');
  expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);expect(refreshDetails(state)).toBe(details+1);expect(olderDetails(state)).toHaveLength(older);
  await assertRetainedHistory(page,saved);await refresh(page);await assertRetainedHistory(page,saved);
  expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);
  await screenshot(page,browserName,width,'failed-target-'+outcome+'-'+height);
  expect(await page.evaluate(()=>WorkspaceV2Conversation.loadOlder())).toBe(true);await assertRetainedHistory(page,saved,600);
  expect(olderDetails(state)).toHaveLength(older+1);expect(olderDetails(state).at(-1).before_id).toBe(401);
  // A real pointer action transfers native selection into the editor. WebKit's
  // programmatic focus alone can leave the earlier message selection owning input.
  await page.locator('#replyText').click();await expect(page.locator('#replyText')).toBeFocused();await page.locator('#replyText').press('ControlOrMeta+End');await page.locator('#replyText').press('!');await expect(page.locator('#replyText')).toHaveValue(saved.draft+'!');
  expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);clean(state);
 });
}
for(const width of [390,1440])test('retained history rejects the old older401 while a resumed page is pending at '+width,async({page,browserName})=>{
 const saved=await prepareRetainedHistory(page,{width}),{state}=saved,old=deferred();state.older.push(old);
 await page.evaluate(()=>{void WorkspaceV2Conversation.loadOlder()});await expect(page.locator('#conversationLoadOlder')).toBeDisabled();
 state.latest.push({body:{ok:false,error:'synthetic_target'},status:500});expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(false);
 const current=deferred();state.older.push(current);await page.evaluate(()=>{void WorkspaceV2Conversation.loadOlder()});await expect(page.locator('#conversationLoadOlder')).toBeDisabled();
 const history=await page.evaluate(()=>WorkspaceV2History.getState()),count=state.calls.length;
 const received=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.status()===401);old.resolve({body:{ok:false,error:'unauthorized'},status:401});await(await received).finished();await settled(page);
 expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);expect(state.calls).toHaveLength(count);await assertRetainedHistory(page,saved);
 current.resolve(state.snapshot({conversation_id:11,before_id:401}));await expect(page.locator('#messages .msg')).toHaveCount(600);await assertRetainedHistory(page,saved,600);
 await screenshot(page,browserName,width,'failed-target-late401');clean(state);
});
for(const width of [390,1440])test('retained history search resumes after a failed target and successful navigation starts fresh at '+width,async({page})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{total:800});await open(page);await page.evaluate(()=>WorkspaceV2Conversation.loadOlder());await expect(page.locator('#messages .msg')).toHaveCount(400);
 await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('сообщение');await expect(page.locator('#conversationSearchCount')).toContainText('400');
 state.latest.push({body:{ok:false,error:'synthetic_target'},status:404});expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(false);
 await expect(page.locator('#conversationSearchInput')).toHaveValue('сообщение');await expect(page.locator('#conversationSearchCount')).toContainText('400');await expect(page.locator('#conversationSearchNext')).toBeEnabled();
 await expect(page.locator('#conversationSearchScope')).toContainText('400 загруженным');await page.locator('#conversationSearchNext').click();
 expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(true);await expect(page.locator('#messages .msg')).toHaveCount(3);
 expect(await page.evaluate(()=>WorkspaceV2History.getState().has_more)).toBe(false);await expect(page.locator('#conversationSearchPanel')).toBeHidden();
 await expect(page.locator('#messages [data-scroll-message-key="402"]')).toHaveCount(0);clean(state);
});
test('failed automatic gap repair retains its cursor across failed navigation until explicit retry',async({page})=>{
 await page.setViewportSize({width:430,height:844});const state=await setup(page,{total:800});await open(page);await page.evaluate(()=>WorkspaceV2Conversation.loadOlder());await expect(page.locator('#messages .msg')).toHaveCount(400);
 state.older.push({body:{ok:false,error:'synthetic_gap_failure'},status:500});state.documents[11].push(...messages(400).map(m=>({...m,id:m.id+800})));await refresh(page);await expect(page.locator('#conversationHistoryStatus')).toContainText('Не удалось');
 const history=await page.evaluate(()=>WorkspaceV2History.getState());expect(history.loaded).toBe(600);expect(history.before_id).toBe(1001);expect(history.has_gap).toBe(true);
 state.latest.push({body:{ok:false,error:'synthetic_target'},status:500});expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(false);expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);
 const calls=olderDetails(state).length;await refresh(page);expect(olderDetails(state)).toHaveLength(calls);await expect(page.locator('#conversationHistoryStatus')).toContainText('Не удалось');
 expect(await page.evaluate(()=>WorkspaceV2Conversation.loadOlder())).toBe(true);expect(await page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);
 const ids=await page.locator('#messages .msg').evaluateAll(rows=>rows.map(row=>Number(row.dataset.scrollMessageKey)));expect(ids).toEqual(Array.from({length:800},(_,i)=>401+i));expect(new Set(ids).size).toBe(800);clean(state);
});
for(const [width,status,oldStatus] of [[390,500,200],[1440,500,200],[1440,403,200],[1440,404,200],[390,500,401],[1440,500,401]])test('retained card ends loading after failed target '+status+' and old card'+oldStatus+' at '+width,async({page,browserName})=>{
 const saved=await prepareRetainedHistory(page,{width,holdLead:true}),{state}=saved;
 await expect(page.locator('#leadCard')).toContainText('Загружаем карточку');
 state.latest.push({body:{ok:false,error:'synthetic_target'},status});expect(await page.evaluate(()=>WorkspaceV2Conversation.open(12))).toBe(false);
 const count=state.calls.length,old=page.waitForResponse(r=>r.url().endsWith('/manager/pipeline-api.php')&&r.request().postDataJSON()?.action==='detail'&&r.request().postDataJSON()?.conversation_id===11);
 state.leadGate.resolve(oldStatus===200?null:{body:{ok:false,error:'unauthorized'},status:401});state.leadGate=null;await(await old).finished();await settled(page);
 await expect(page.locator('#leadCard')).toContainText('Карточка клиента временно недоступна');await expect(page.locator('#leadCard')).not.toContainText('Загружаем карточку');
 expect(state.calls).toHaveLength(count);expect(await page.evaluate(()=>WorkspaceV2.S.detail.lead)).toBeNull();await assertRetainedHistory(page,saved);
 await refresh(page);await expect(page.locator('#leadCard')).toContainText('Карточка клиента временно недоступна');await assertRetainedHistory(page,saved);
 await page.locator('#conversationTitle').click();await expect(page.locator('#retryLeadCard')).toBeVisible();const reads=state.calls.filter(c=>c.path==='/manager/pipeline-api.php'&&c.action==='detail'&&c.conversation_id===11).length;
 await page.locator('#retryLeadCard').click();await expect(page.locator('#retryLeadCard')).toHaveCount(0);
 expect(await page.evaluate(()=>WorkspaceV2.S.detail.lead?.ok)).toBe(true);expect(state.calls.filter(c=>c.path==='/manager/pipeline-api.php'&&c.action==='detail'&&c.conversation_id===11)).toHaveLength(reads+1);
 await screenshot(page,browserName,width,'failed-target-card-'+status+'-old'+oldStatus);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');clean(state);
});

async function backPastPendingClient(page,state){
 const old=deferred(),before=refreshDetails(state),length=await page.evaluate(()=>history.length);state.latest.push(old);
 // Native same-document history, including the actual asynchronous popstate
 // callback. No direct restore() invocation or replacement navigation handler.
 await page.evaluate(()=>history.back());await expect.poll(()=>refreshDetails(state)).toBe(before+1);
 expect(state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&!c.before_id).at(-1).conversation_id).toBe(12);
 await page.evaluate(()=>history.back());await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox');
 expect(await page.evaluate(()=>WorkspaceV2Conversation.getSavedSelection())).toBe(0);
 return {old,before,length};
}
async function settleBackClient(page,state,old,status){
 const received=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().postDataJSON()?.action==='detail'&&r.request().postDataJSON()?.conversation_id===12&&r.status()===status);
 old.resolve({body:status===200?state.snapshot({conversation_id:12}):{ok:false,error:'synthetic_obsolete'},status});
 await(await received).finished();await settled(page);
}
for(const [width,height] of [[390,844],[430,844],[768,844],[390,420]])for(const status of [200,401])test('mobile history superseded Back '+status+' retains the current transcript before and after native Forward at '+width+'x'+height,async({page,browserName})=>{
 const saved=await prepareRetainedHistory(page,{width,height,stackedHistory:true}),{state}=saved;
 const history=await page.evaluate(()=>WorkspaceV2History.getState()),generation=await page.evaluate(()=>WorkspaceV2.S.authGeneration);
 const {old,before,length}=await backPastPendingClient(page,state);
 await expect(page.locator('#managerAuthRecovery')).toBeHidden();expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(11);
 // Select the existing Forward destination, without an extra detail read for
 // the already retained authorized client. The obsolete HTTP read is still held.
 await page.evaluate(()=>history.go(2));await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','conversation');
 await assertRetainedHistory(page,saved);expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);
 expect(refreshDetails(state)).toBe(before+1);expect(await page.evaluate(()=>history.length)).toBe(length);
 expect(await page.evaluate(()=>history.state.conversation_id)).toBe(11);
 await settleBackClient(page,state,old,status);await assertRetainedHistory(page,saved);
 expect(await page.evaluate(()=>WorkspaceV2.S.authGeneration)).toBe(generation);expect(await page.evaluate(()=>WorkspaceV2Conversation.getSavedSelection())).toBe(11);
 expect(await page.evaluate(()=>WorkspaceV2Mobile.getScreen())).toBe('conversation');expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);
 expect(refreshDetails(state)).toBe(before+1);
 expect(await page.evaluate(()=>WorkspaceV2Conversation.loadOlder())).toBe(true);await assertRetainedHistory(page,saved,600);
 await page.locator('#replyText').click();await expect(page.locator('#replyText')).toBeFocused();await page.locator('#replyText').press('ControlOrMeta+End');await page.locator('#replyText').press('!');
 await expect(page.locator('#replyText')).toHaveValue(saved.draft+'!');await expect(page.locator('#mediaSelection')).toContainText('retained-history.txt');
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);
 await screenshot(page,browserName,width,'mobile-back-'+status+'-'+height);clean(state);
});
for(const width of [390,1440])for(const status of [200,401,500])test('mobile history obsolete Back '+status+' cannot hide a newer client at '+width,async({page,browserName})=>{
 const saved=await prepareRetainedHistory(page,{width:390,stackedHistory:true}),{state}=saved;
 const {old}=await backPastPendingClient(page,state);
 if(width===1440)await page.setViewportSize({width,height:844});
 await page.locator('#inboxList [data-conversation-id="12"] .m2RowOpen').click();await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');
 await expect(page.locator('#replyText')).toBeEnabled();await expect(page.locator('#replyText')).toHaveValue('Черновик клиента Б перед переходом');
 await expect(page.locator('#mediaSelection')).toContainText('original-B.txt');
 const draft='Новый ответ клиенту Б после возврата';await page.locator('#replyText').fill(draft);
 const entries=await page.evaluate(()=>({length:history.length,state:history.state})),reads=refreshDetails(state);
 await settleBackClient(page,state,old,status);
 await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#composer')).toBeVisible();await expect(page.locator('#replyText')).toBeEnabled();
 await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#messages .msg')).toHaveCount(3);
 await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toContainText('original-B.txt');
 expect(await page.evaluate(()=>WorkspaceV2.S.current)).toBe(12);expect(await page.evaluate(()=>WorkspaceV2Conversation.getSavedSelection())).toBe(12);
 if(width===390)expect(await page.evaluate(()=>WorkspaceV2Mobile.getScreen())).toBe('conversation');
 expect(await page.evaluate(()=>({length:history.length,state:history.state}))).toEqual(entries);expect(refreshDetails(state)).toBe(reads);
 await screenshot(page,browserName,width,'mobile-back-newer-'+status);
 await useConversationTool(page,'nextWaitingConversation');await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');
 await expect(page.locator('#replyText')).toHaveValue(saved.draft);await expect(page.locator('#mediaSelection')).toContainText('retained-history.txt');
 await expect(page.locator('#messages .msg')).toHaveCount(200);expect(await page.evaluate(()=>WorkspaceV2History.getState().loaded)).toBe(200);clean(state);
});
async function holdOlderWithKeyboard(page,state){
 const hold=deferred(),count=olderDetails(state).length;state.older.push(hold);
 const button=await revealConversationTool(page,'conversationLoadOlder');await button.focus();await button.press('Enter');
 await expect.poll(()=>olderDetails(state).length).toBe(count+1);await expect(button).toBeDisabled();
 await page.evaluate(()=>{void WorkspaceV2Conversation.loadOlder();void WorkspaceV2Conversation.loadOlder()});
 expect(olderDetails(state)).toHaveLength(count+1);return hold;
}
for(const width of [390,430,768,1440])for(const height of [844,420])test('older transport obsolete401 leaves the new client usable at '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{media:true});state.documents[12]=messages(500,true);await open(page);
 await page.locator('#replyText').fill('Черновик клиента А до загрузки истории');await page.locator('#replyFile').setInputFiles({name:'older-client-a.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic A')});
 const old=await holdOlderWithKeyboard(page,state);await open(page,12);
 const draft='Точный черновик клиента Б\nБез отправки';await page.locator('#replyText').fill(draft);await page.locator('#replyFile').setInputFiles({name:'older-client-b.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic B')});
 const current=await holdOlderWithKeyboard(page,state);
 // Establish the same reading anchor across engines without depending on native
 // wheel-delta clamping. The HTTP response still uses core request() auth handling.
 // Native muted playback keeps this check independent of headless audio hardware.
 await page.locator('#messages audio').evaluate(async audio=>{audio.muted=true;await audio.play();window.olderPlayingAudio=audio;window.olderAudioTime=audio.currentTime});
 await readTop(page);await expect.poll(()=>page.locator('#messages').evaluate(box=>box.scrollTop)).toBe(0);
 const before=await anchor(page);await page.locator('#replyText').focus();await page.locator('#replyText').evaluate(el=>el.setSelectionRange(2,9));
 const history=await page.evaluate(()=>WorkspaceV2History.getState()),count=state.calls.length;
 const response=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.status()===401);old.resolve({body:{ok:false,error:'unauthorized'},status:401});await (await response).finished();await settled(page);
 await screenshot(page,browserName,width,'older401-context-'+height);
 await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#composer')).toBeVisible();await expect(page.locator('#replyText')).toBeEnabled();
 expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');
 expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);expect(state.calls).toHaveLength(count);expect(olderDetails(state)).toHaveLength(2);
 await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toContainText('older-client-b.txt');await expect(page.locator('#replyText')).toBeFocused();
 expect(await page.locator('#replyText').evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([2,9]);await sameAnchor(page,before);
 expect(await page.locator('#messages audio').evaluate(audio=>audio===window.olderPlayingAudio&&!audio.paused&&audio.currentTime>=window.olderAudioTime-.05)).toBe(true);
 current.resolve(state.snapshot({conversation_id:12,before_id:301}));await expect(page.locator('#messages .msg')).toHaveCount(400);await sameAnchor(page,before);await expect(page.locator('#replyText')).toBeFocused();
 expect(await page.locator('#messages audio').evaluate(audio=>audio===window.olderPlayingAudio&&!audio.paused)).toBe(true);await expect(page.locator('#conversationHistoryStatus')).toBeEmpty();
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);const send=await page.locator('#sendReply').boundingBox();expect(send.y+send.height).toBeLessThanOrEqual(height+1);
 await open(page,11);await expect(page.locator('#replyText')).toHaveValue('Черновик клиента А до загрузки истории');await expect(page.locator('#mediaSelection')).toContainText('older-client-a.txt');
 await open(page,12);await expect(page.locator('#replyText')).toHaveValue(draft);await expect(page.locator('#mediaSelection')).toContainText('older-client-b.txt');clean(state);
});
for(const width of [390,1440])for(const status of [403,404])test('older transport current'+status+' locks the inaccessible client at '+width+'x420',async({page})=>{
 await page.setViewportSize({width,height:420});const state=await setup(page);await open(page);await page.locator('#replyText').fill('Приватный черновик при смене доступа');await page.locator('#replyFile').setInputFiles({name:'private-access.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic private')});
 state.older.push({body:{ok:false,error:status===403?'forbidden':'not_found'},status});await useConversationTool(page,'conversationLoadOlder');
 await expect(page.locator('#composer')).toBeHidden();await expect(page.locator('#conversationRefreshStatus')).toContainText('Доступ');await expect(page.locator('#managerAuthRecovery')).toBeHidden();
 await expect(page.locator('#replyText')).toHaveValue('');await expect(page.locator('.mediaSelectedItem')).toHaveCount(0);expect(await page.evaluate(()=>WorkspaceV2History.getState().loaded)).toBe(0);
 const count=olderDetails(state).length;expect(await page.evaluate(()=>WorkspaceV2Conversation.loadOlder())).toBe(false);expect(olderDetails(state)).toHaveLength(count);clean(state);
});
for(const width of [390,1440])test('older transport current500 retains the transcript and permits one explicit retry at '+width+'x420',async({page})=>{
 await page.setViewportSize({width,height:420});const state=await setup(page);await open(page);await readTop(page);const before=await anchor(page);
 await page.locator('#replyText').fill('Черновик после ошибки истории');await page.locator('#replyFile').setInputFiles({name:'history-retry.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic retry')});state.older.push({body:{ok:false,error:'synthetic_history_failure'},status:500});await useConversationTool(page,'conversationLoadOlder');
 await expect(page.locator('#conversationHistoryStatus')).toContainText('Не удалось');await expect(page.locator('#conversationHistoryStatus')).toBeVisible();await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#messages .msg')).toHaveCount(200);await sameAnchor(page,before);
 await expect(page.locator('#composer')).toBeVisible();await expect(page.locator('#replyText')).toHaveValue('Черновик после ошибки истории');await expect(page.locator('#mediaSelection')).toContainText('history-retry.txt');
 const retry=await holdOlderWithKeyboard(page,state);expect(olderDetails(state)).toHaveLength(2);retry.resolve(state.snapshot({conversation_id:11,before_id:301}));await expect(page.locator('#messages .msg')).toHaveCount(400);await sameAnchor(page,before);await expect(page.locator('#conversationHistoryStatus')).toBeEmpty();clean(state);
});

for(const width of[390,430,768,1440])test.describe('History pagination '+width,()=>{
 test.use({viewport:{width,height:844}});
 test('explicit older pages preserve reading anchor, incoming messages and drafts without duplicate refresh rows',async({page,browserName})=>{
  const state=await setup(page,{total:501});await open(page);await expect(page.locator('#messages .msg')).toHaveCount(200);expect(await page.evaluate(()=>WorkspaceV2.S.detail.has_manager_reply)).toBe(true);await expect(page.locator('#messages [data-scroll-message-key="302"]')).toHaveCount(1);await expect(page.locator('#conversationLoadOlder')).toBeEnabled();await page.locator('#replyText').fill('Черновик при чтении старой истории');await page.locator('#replyFile').setInputFiles({name:'synthetic-history-note.txt',mimeType:'text/plain',buffer:Buffer.from('Синтетический файл без отправки')});await readTop(page);const before=await anchor(page);await screenshot(page,browserName,width,'latest-200');await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(400);await sameAnchor(page,before);await expect(page.locator('#replyText')).toHaveValue('Черновик при чтении старой истории');await expect(page.locator('#mediaSelection')).toContainText('synthetic-history-note.txt');
  state.documents[11].push({id:502,sender_type:'customer',text:'Входящее при чтении ранних сообщений',created_at:'2026-10-14 08:01:00'});const reading=await anchor(page);await refresh(page);await expect(page.locator('#messages .msg')).toHaveCount(401);await sameAnchor(page,reading);await expect(page.locator('#messages')).toContainText('Входящее при чтении ранних сообщений');await refresh(page);await expect(page.locator('#messages .msg')).toHaveCount(401);await sameAnchor(page,reading);
  await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(502);const ids=await page.locator('#messages .msg').evaluateAll(rows=>rows.map(r=>Number(r.dataset.scrollMessageKey)));expect(ids).toEqual(Array.from({length:502},(_,i)=>i+1));expect(new Set(ids).size).toBe(502);const olderCount=state.calls.filter(c=>c.action==='detail'&&Number(c.before_id)>0).length;await page.evaluate(()=>WorkspaceV2Conversation.loadOlder());expect(state.calls.filter(c=>c.action==='detail'&&Number(c.before_id)>0)).toHaveLength(olderCount);expect(await page.evaluate(()=>WorkspaceV2History.getState().has_more)).toBe(false);await expect(page.locator('#conversationHistoryControls')).toBeHidden();await screenshot(page,browserName,width,'complete-history');await page.locator('#jumpToLatest').click();await expect.poll(()=>page.locator('#messages').evaluate(b=>b.scrollHeight-b.clientHeight-b.scrollTop)).toBeLessThanOrEqual(2);clean(state);
 });
});

test.describe('History state boundaries',()=>{
 test.use({viewport:{width:1440,height:844}});
 for(const total of[500,501,1001])test('all '+total+' messages remain reachable through bounded explicit pages',async({page})=>{
  const state=await setup(page,{total});await open(page);await expect(page.locator('#messages .msg')).toHaveCount(200);expect(state.calls.filter(c=>c.action==='detail'&&c.path==='/manager/api.php')).toHaveLength(1);for(let step=1;step<Math.ceil(total/200);step++){await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(Math.min(total,(step+1)*200))}await expect(page.locator('#messages [data-scroll-message-key="1"]')).toHaveCount(1);await expect(page.locator('#messages [data-scroll-message-key="'+total+'"]')).toHaveCount(1);const pages=state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail');expect(pages).toHaveLength(Math.ceil(total/200));expect(pages.slice(1).every(c=>Number.isSafeInteger(c.before_id)&&c.before_id>0)).toBe(true);expect(await page.evaluate(()=>WorkspaceV2.S.detail.has_manager_reply)).toBe(true);clean(state);
 });
 test('automatic gap repair fills new arrivals without draining untouched older history',async({page})=>{
  const state=await setup(page,{total:1000});await open(page);await expect(page.locator('#messages [data-scroll-message-key="801"]')).toHaveCount(1);state.documents[11].push(...messages(300).map(m=>({...m,id:m.id+1000,sender_type:'customer'})));await refresh(page);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);await expect(page.locator('#messages [data-scroll-message-key="1050"]')).toHaveCount(1);expect(olderDetails(state).map(c=>c.before_id)).toEqual([1101]);await expect(page.locator('#messages [data-scroll-message-key="1"]')).toHaveCount(0);
  for(let i=0;i<8&&await page.evaluate(()=>WorkspaceV2History.getState().has_more);i++){await useConversationTool(page,'conversationLoadOlder');await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().paging)).toBe(false)}const ids=await page.locator('#messages .msg').evaluateAll(rows=>rows.map(r=>Number(r.dataset.scrollMessageKey)));expect(ids).toEqual(Array.from({length:1300},(_,i)=>i+1));expect(new Set(ids).size).toBe(1300);clean(state);
 });
 test('automatic gap repair rejects an older response requested before the new-arrival gap',async({page})=>{
  const state=await setup(page,{total:1000});await open(page);const oldPage=state.snapshot({conversation_id:11,before_id:801}),hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#conversationLoadOlder')).toBeDisabled();state.documents[11].push(...messages(300).map(m=>({...m,id:m.id+1000,sender_type:'customer'})));await refresh(page);hold.resolve(oldPage);
  await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);expect(olderDetails(state).map(c=>c.before_id)).toEqual([801,1101]);expect(await page.evaluate(()=>WorkspaceV2History.getState().before_id)).toBe(901);await expect(page.locator('#messages [data-scroll-message-key="601"]')).toHaveCount(0);
  for(let i=0;i<8&&await page.evaluate(()=>WorkspaceV2History.getState().has_more);i++){await useConversationTool(page,'conversationLoadOlder');await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().paging)).toBe(false)}const ids=await page.locator('#messages .msg').evaluateAll(rows=>rows.map(r=>Number(r.dataset.scrollMessageKey)));expect(ids).toEqual(Array.from({length:1300},(_,i)=>i+1));clean(state);
 });
 test('a synthetic own reply during automatic gap repair preserves its new cursor and rejects the old page',async({page})=>{
  const state=await setup(page,{total:1000,syntheticSend:true});await open(page);const old=deferred(),current=deferred();state.older.push(old,current);state.documents[11].push(...messages(300).map(m=>({...m,id:m.id+1000,sender_type:'customer'})));await refresh(page);await expect.poll(()=>olderDetails(state).length).toBe(1);
  await page.locator('#replyText').fill('Синтетический ответ во время восстановления');await page.locator('#replyText').press('Control+Enter');await expect(page.locator('#replyStatus')).toHaveText('Отправлено');await expect(page.locator('#messages [data-scroll-message-key="1301"]')).toHaveCount(1);await expect.poll(()=>olderDetails(state).length).toBe(2);expect(await page.evaluate(()=>WorkspaceV2History.getState().before_id)).toBe(1101);
  old.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);expect(await page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(true);
  current.resolve(state.snapshot({conversation_id:11,before_id:1101}));await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);await expect(page.locator('#messages [data-scroll-message-key="1050"]')).toHaveCount(1);
  for(let i=0;i<7&&await page.evaluate(()=>WorkspaceV2History.getState().has_more);i++){await useConversationTool(page,'conversationLoadOlder');await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().paging)).toBe(false)}const ids=await page.locator('#messages .msg').evaluateAll(rows=>rows.map(r=>Number(r.dataset.scrollMessageKey)));expect(ids).toEqual(Array.from({length:1301},(_,i)=>i+1));clean(state,{sends:1});
 });
 test('history cursors work with nonconsecutive global message IDs',async({page})=>{
  const state=await setup(page,{total:501});state.documents[11].forEach(m=>m.id*=3);await open(page);for(let i=0;i<3&&await page.evaluate(()=>WorkspaceV2History.getState().has_more);i++){await useConversationTool(page,'conversationLoadOlder');await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().paging)).toBe(false)}const ids=await page.locator('#messages .msg').evaluateAll(rows=>rows.map(r=>Number(r.dataset.scrollMessageKey)));expect(ids).toEqual(Array.from({length:501},(_,i)=>(i+1)*3));clean(state);
 });
 test('unchanged id-zero summary audio stays connected and playing across append and older prepend',async({page})=>{
  const state=await setup(page,{summaryAudio:true});await open(page);await expect(page.locator('#messages audio')).toHaveCount(1);await page.locator('#messages audio').evaluate(async a=>{await a.play();a.currentTime=5;await new Promise(r=>a.seeking?a.addEventListener('seeked',r,{once:true}):r());window.syntheticSummaryAudio=a;window.syntheticSummaryTime=a.currentTime});state.summary.created_at='2026-10-14 08:01:00';state.documents[11].push({id:501,sender_type:'customer',text:'Синтетическое новое входящее'});await refresh(page);await useConversationTool(page,'conversationLoadOlder');await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().paging)).toBe(false);expect(await page.evaluate(()=>({identity:document.querySelector('#messages audio')===window.syntheticSummaryAudio,playing:!document.querySelector('#messages audio').paused,time:document.querySelector('#messages audio').currentTime>=window.syntheticSummaryTime-.05}))).toEqual({identity:true,playing:true,time:true});await expect(page.locator('#messages audio')).toHaveCount(1);clean(state);
 });
 test('older failure keeps current transcript and permits one explicit retry; concurrent clicks coalesce',async({page})=>{
  const state=await setup(page);await open(page);await readTop(page);await page.locator('#replyText').fill('Сохраняемый синтетический черновик');state.older.push({abort:true});const before=await anchor(page);await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#conversationHistoryStatus')).toContainText('Не удалось');await expect(page.locator('#messages .msg')).toHaveCount(200);await sameAnchor(page,before);await expect(page.locator('#replyText')).toHaveValue('Сохраняемый синтетический черновик');await expect(page.locator('#replyText')).toBeEnabled();
  const hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#conversationLoadOlder')).toBeDisabled();await page.evaluate(()=>{void WorkspaceV2Conversation.loadOlder();void WorkspaceV2Conversation.loadOlder()});expect(state.calls.filter(c=>c.action==='detail'&&c.before_id>0)).toHaveLength(2);hold.resolve(state.snapshot({conversation_id:11,before_id:301}));await expect(page.locator('#messages .msg')).toHaveCount(400);await sameAnchor(page,before);clean(state);
 });
 test('incoming latest response and a delayed older page merge without losing either slice',async({page})=>{
  const state=await setup(page);await open(page);await readTop(page);const before=await anchor(page),hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#conversationLoadOlder')).toBeDisabled();state.documents[11].push({id:501,sender_type:'customer',text:'Входящее во время загрузки предыдущей страницы'});await refresh(page);hold.resolve(state.snapshot({conversation_id:11,before_id:301}));await expect(page.locator('#messages .msg')).toHaveCount(401);await sameAnchor(page,before);await expect(page.locator('#messages [data-scroll-message-key="301"]')).toHaveCount(1);await expect(page.locator('#messages [data-scroll-message-key="501"]')).toHaveCount(1);clean(state);
 });
 test('open message search retains selection in an unchanged marked body when a matching message arrives',async({page})=>{
  const state=await setup(page,{total:35});await open(page);await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('Синтетическое');await page.locator('#messages [data-scroll-message-key="34"] .msgBody').evaluate(el=>{const walker=document.createTreeWalker(el,NodeFilter.SHOW_TEXT);let n;while((n=walker.nextNode()))if(n.textContent.length>=6){const r=document.createRange();r.setStart(n,0);r.setEnd(n,6);getSelection().removeAllRanges();getSelection().addRange(r);window.syntheticMarkedSelection=getSelection().toString();break}});state.documents[11].push({id:36,sender_type:'customer',text:'Синтетическое новое совпадающее сообщение'});await refresh(page);expect(await page.evaluate(()=>getSelection().toString())).toBe(await page.evaluate(()=>window.syntheticMarkedSelection));await expect(page.locator('#conversationSearchCount')).toContainText('36');await expect(page.locator('#conversationSearchScope')).toContainText('загруженн');clean(state);
 });
 test('latest-page edits and deletion update only affected rows while unrelated media survives',async({page})=>{
  const state=await setup(page,{total:35,media:true});await open(page);await page.locator('#messages audio').evaluate(a=>window.syntheticUnchangedAudio=a);await page.locator('#messages [data-scroll-message-key="30"]').evaluate(r=>window.syntheticUnchangedRow=r);state.documents[11].find(m=>m.id===33).text='Изменённое синтетическое сообщение';state.documents[11]=state.documents[11].filter(m=>m.id!==32);await refresh(page);await expect(page.locator('#messages [data-scroll-message-key="33"]')).toContainText('Изменённое синтетическое сообщение');await expect(page.locator('#messages [data-scroll-message-key="32"]')).toHaveCount(0);expect(await page.evaluate(()=>document.querySelector('#messages audio')===window.syntheticUnchangedAudio)).toBe(true);expect(await page.evaluate(()=>document.querySelector('#messages [data-scroll-message-key="30"]')===window.syntheticUnchangedRow)).toBe(true);clean(state);
 });
 test('a late older response cannot enter another client transcript and file/text drafts stay separate',async({page})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический черновик клиента А');await page.locator('#replyFile').setInputFiles({name:'client-a.txt',mimeType:'text/plain',buffer:Buffer.from('Синтетический A')});const hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');await open(page,12);await page.locator('#replyText').fill('Синтетический черновик клиента Б');hold.resolve(state.snapshot({conversation_id:11,before_id:301}));await settled(page);await expect(page.locator('#messages .msg')).toHaveCount(3);await expect(page.locator('#replyText')).toHaveValue('Синтетический черновик клиента Б');await expect(page.locator('#mediaSelection')).not.toContainText('client-a.txt');await open(page,11);await expect(page.locator('#replyText')).toHaveValue('Синтетический черновик клиента А');await expect(page.locator('#mediaSelection')).toContainText('client-a.txt');clean(state);
 });
 test('an old account response cannot reintroduce previous history or drafts after account recovery',async({page})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический приватный черновик аккаунта А');const hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');await page.evaluate(()=>WorkspaceV2.showAuthRecovery());state.accountId=8;await page.locator('#managerAuthLogin').fill('synthetic-account-b');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect(page.locator('#managerAuthRecovery')).toBeHidden();await open(page,12);await page.locator('#replyText').fill('Аккаунт Б');hold.resolve(state.snapshot({conversation_id:11,before_id:301}));await settled(page);await expect(page.locator('#messages .msg')).toHaveCount(3);await expect(page.locator('#replyText')).toHaveValue('Аккаунт Б');expect(await page.evaluate(()=>WorkspaceV2.S.manager.id)).toBe(8);clean(state);
 });
 test('older transport current401 keeps same-owner draft and recovers canonical auth',async({page})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический черновик до истечения сессии');await page.locator('#replyFile').setInputFiles({name:'history-auth.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic auth recovery')});state.older.push({body:{ok:false,error:'unauthorized'},status:401});await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#managerAuthRecovery')).toBeVisible();await expect(page.locator('#composer')).toBeHidden();await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect(page.locator('#managerAuthRecovery')).toBeHidden();await expect(page.locator('#replyText')).toHaveValue('Синтетический черновик до истечения сессии');await expect(page.locator('#mediaSelection')).toContainText('history-auth.txt');await expect(page.locator('#messages .msg')).toHaveCount(200);expect(olderDetails(state)).toHaveLength(1);clean(state);
 });
 test('permission loss while older page is pending locks composer and rejects late history',async({page})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический черновик при смене доступа');const hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');state.deny=true;await refresh(page);await expect(page.locator('#composer')).toBeHidden();await expect(page.locator('#conversationRefreshStatus')).toContainText('Доступ');const count=await page.locator('#messages .msg').count();hold.resolve(state.snapshot({conversation_id:11,before_id:301}));await settled(page);await expect(page.locator('#messages .msg')).toHaveCount(count);await expect(page.locator('#replyText')).toHaveValue('');clean(state);
 });
 test('secondary card hydration does not delay bounded transcript and synthetic own reply preserves loaded history',async({page})=>{
  const state=await setup(page,{holdLead:true,syntheticSend:true});await open(page);await expect(page.locator('#messages .msg')).toHaveCount(200);await expect(page.locator('#composer')).toBeVisible();await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(400);state.leadGate.resolve();await page.locator('#replyText').fill('Синтетический ответ только в локальном fixture');await page.locator('#replyText').press('Control+Enter');await expect(page.locator('#replyStatus')).toHaveText('Отправлено');await expect(page.locator('#messages')).toContainText('Синтетический ответ только в локальном fixture');await expect(page.locator('#messages [data-scroll-message-key="101"]')).toHaveCount(1);clean(state,{sends:1});
 });
});

for(const width of[390,430,768,1440])test.describe('Short history viewport '+width,()=>{
 test.use({viewport:{width,height:420}});
 test('history, search and selected file leave the reply composer reachable',async({page,browserName})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический черновик\nВторая строка');await page.locator('#replyFile').setInputFiles({name:'short.txt',mimeType:'text/plain',buffer:Buffer.from('Синтетический файл')});await useConversationTool(page,'conversationSearchOpen');await expect(page.locator('#messages')).toBeVisible();const box=await page.locator('#messages').boundingBox(),send=await page.locator('#sendReply').boundingBox();expect(box.height).toBeGreaterThanOrEqual(40);expect(send.y+send.height).toBeLessThanOrEqual(421);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);await expect(page.locator('.m2ConversationMenu')).not.toHaveAttribute('open','');await expect(page.locator('#conversationLoadOlder')).toBeHidden();await screenshot(page,browserName,width,'short-search-media');await page.locator('#conversationSearchClose').click();await page.locator('#m2ConversationMenuToggle').click();await expect(page.locator('.m2ConversationMenu')).not.toHaveAttribute('open','');await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(400);await expect(page.locator('#replyText')).toHaveValue('Синтетический черновик\nВторая строка');clean(state);
 });
});

for(const width of[390,430])test.describe('Short history menu lifecycle '+width,()=>{
 test.use({viewport:{width,height:420}});
  test('closed menu older action retains drafts, visible loading and retry status after action refresh',async({page,browserName})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический черновик\nВторая строка');await page.locator('#replyFile').setInputFiles({name:'history-menu.txt',mimeType:'text/plain',buffer:Buffer.from('Синтетический файл')});
  const older=page.locator('#conversationLoadOlder');await expect(older).toBeHidden();expect(await older.evaluate(el=>el.closest('.m2ConversationHistoryAction')!==null)).toBe(true);await older.evaluate(el=>window.syntheticOlderButton=el);
  const hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');await expect(older).toBeDisabled();await expect(page.locator('#conversationHistoryStatus')).toBeVisible();await expect(page.locator('#conversationHistoryStatus')).toContainText('остаются доступны');
  await page.locator('#m2ConversationMenuToggle').click();await expect(older).toBeHidden();await expect(page.locator('#conversationHistoryStatus')).toBeVisible();await refresh(page);expect(await older.evaluate(el=>el===window.syntheticOlderButton)).toBe(true);
  hold.resolve({ok:false,error:'synthetic_history_failure',http_status:500});await expect(page.locator('#conversationHistoryStatus')).toContainText('Не удалось');await expect(page.locator('#conversationHistoryStatus')).toBeVisible();await expect(page.locator('#replyText')).toHaveValue('Синтетический черновик\nВторая строка');await expect(page.locator('#mediaSelection')).toContainText('history-menu.txt');
   await useConversationTool(page,'conversationSearchOpen');await composerGeometryReady(page);const box=await page.locator('#messages').boundingBox(),send=await page.locator('#sendReply').boundingBox();expect(box.height).toBeGreaterThanOrEqual(40);expect(send.y+send.height).toBeLessThanOrEqual(421);await screenshot(page,browserName,width,'short-search-media-history-error');await page.locator('#conversationSearchClose').click();await page.locator('#m2ConversationMenuToggle').click();await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(400);await expect(page.locator('#conversationHistoryStatus')).toBeHidden();expect(await older.evaluate(el=>el===window.syntheticOlderButton)).toBe(true);clean(state);
 });
 test('short menu older control and visible gap warning survive a breakpoint with keyboard focus',async({page})=>{
  const state=await setup(page,{total:1000});await open(page);state.older.push({abort:true});state.documents[11].push(...messages(300).map(m=>({...m,id:m.id+1000,sender_type:'customer'})));await refresh(page);await expect(page.locator('#conversationHistoryStatus')).toContainText('Не удалось');await expect(page.locator('#conversationHistoryStatus')).toBeVisible();await expect(page.locator('#conversationLoadOlder')).toBeHidden();
   await page.locator('#replyText').fill('Синтетический черновик\nВторая строка');await page.locator('#replyFile').setInputFiles({name:'gap.txt',mimeType:'text/plain',buffer:Buffer.from('Синтетический файл')});await useConversationTool(page,'conversationSearchOpen');await composerGeometryReady(page);expect((await page.locator('#messages').boundingBox()).height).toBeGreaterThanOrEqual(40);expect((await page.locator('#sendReply').boundingBox()).y+44).toBeLessThanOrEqual(421);await page.locator('#conversationSearchClose').click();
  await (await revealConversationTool(page,'conversationLoadOlder')).focus();await page.setViewportSize({width,height:844});await expect(page.locator('#conversationLoadOlder')).toBeFocused();await expect.poll(()=>page.locator('#conversationLoadOlder').evaluate(el=>el.parentElement.id)).toBe('conversationHistoryControls');await page.setViewportSize({width,height:420});await expect(page.locator('#conversationLoadOlder')).toBeFocused();await expect(page.locator('#conversationLoadOlder')).toBeVisible();await page.locator('#conversationLoadOlder').press('Escape');await expect(page.locator('#m2ConversationMenuToggle')).toBeFocused();await expect(page.locator('#conversationLoadOlder')).toBeHidden();await expect(page.locator('#conversationHistoryStatus')).toBeVisible();
  await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages [data-scroll-message-key="1050"]')).toHaveCount(1);expect(await page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);clean(state);
 });
});

for(const width of[390,430])test.describe('Short history auth boundaries '+width,()=>{
 test.use({viewport:{width,height:420}});
 test('expired auth blocks history, Search and Next before same-owner mobile recovery',async({page})=>{
  const state=await setup(page);await open(page);await page.locator('#replyText').fill('Синтетический приватный черновик');const hold=deferred();state.older.push(hold);await useConversationTool(page,'conversationLoadOlder');const count=state.calls.filter(c=>c.action==='detail'&&c.path==='/manager/api.php').length;await page.evaluate(()=>WorkspaceV2.showAuthRecovery());await expect(page.locator('#managerAuthRecovery')).toBeVisible();await expect(page.locator('.m2ConversationMenu')).toBeHidden();await expect(page.locator('#conversationLoadOlder')).toBeHidden();
  expect(await page.evaluate(async()=>({history:await WorkspaceV2Conversation.loadOlder(),search:WorkspaceV2Conversation.openSearch(),next:await WorkspaceV2Conversation.nextWaiting()}))).toEqual({history:false,search:false,next:false});expect(state.calls.filter(c=>c.action==='detail'&&c.path==='/manager/api.php')).toHaveLength(count);
  await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect(page.locator('#managerAuthRecovery')).toBeHidden();await open(page);hold.resolve(state.snapshot({conversation_id:11,before_id:301}));await settled(page);await expect(page.locator('#messages .msg')).toHaveCount(200);await expect(page.locator('#replyText')).toHaveValue('Синтетический приватный черновик');await useConversationTool(page,'conversationLoadOlder');await expect(page.locator('#messages .msg')).toHaveCount(400);clean(state);
 });
});

async function composerGeometryReady(page){
 await page.locator('#composer').evaluate(async form=>{
  const frames=()=>new Promise(resolve=>requestAnimationFrame(()=>requestAnimationFrame(resolve)));
  const finiteActive=()=>form.getAnimations({subtree:true}).filter(animation=>Number.isFinite(animation.effect?.getTiming().iterations)&&(animation.playState==='running'||animation.pending));
  await frames();
  for(let animations=finiteActive();animations.length;animations=finiteActive()){
   await Promise.all(animations.map(animation=>animation.finished.catch(()=>{})));
   await frames();
  }
 });
}

for(const [width,height] of [[390,844],[430,844],[768,844],[1440,844],[390,420]])test('shown read acknowledgement preserves unread prefix and draft at '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:35,readAcknowledgements:true});await open(page);
 await expect.poll(()=>state.ackCalls.length).toBeGreaterThan(0);expect(state.readMarkers[11]||0).toBe(0);
 await page.locator('#replyText').fill('Черновик без отправки');await page.locator('#replyFile').setInputFiles({name:'unread.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic unread')});
 await composerGeometryReady(page);
 await page.locator('#messages').hover();await page.mouse.wheel(0,-20000);await expect.poll(()=>page.locator('#messages').evaluate(b=>b.scrollTop)).toBe(0);
 if(height===420){await page.mouse.wheel(0,100);await expect.poll(()=>page.locator('#messages').evaluate(b=>b.scrollTop)).toBe(100);}
 // A pre-wheel acknowledgement can already satisfy marker > 1. Settle the
 // final visible prefix on both sides before recording the refresh baseline.
 await settled(page);
 const shown=await page.locator('#messages').evaluate(box=>{const bounds=box.getBoundingClientRect();return [...box.querySelectorAll('.msg.customer')].filter(row=>{const r=row.getBoundingClientRect(),top=Math.max(bounds.top,r.top),bottom=Math.min(bounds.bottom,r.bottom);return bottom>top&&row.contains(document.elementFromPoint((r.left+r.right)/2,(top+bottom)/2))}).map(row=>Number(row.dataset.scrollMessageKey))});
 expect(shown.length).toBeGreaterThan(0);const visibleFrontier=Math.max(...shown);
 await expect.poll(()=>shown.every(id=>state.ackCalls.some(call=>call.conversation_id===11&&call.message_ids.includes(id)))).toBe(true);
 await expect.poll(()=>state.readMarkers[11]||0).toBeGreaterThanOrEqual(visibleFrontier);
 await expect.poll(async()=>{const clientMarker=await page.evaluate(()=>WorkspaceV2.S.detail.read_state.last_read_message_id),serverMarker=state.readMarkers[11]||0;return serverMarker>=visibleFrontier&&clientMarker===serverMarker}).toBe(true);
 await expect.poll(()=>state.readMarkers[11]||0).toBeGreaterThan(1);expect(state.readMarkers[11]).toBeLessThan(35);const marker=state.readMarkers[11],before=await anchor(page);
 state.documents[11].push({id:1001,sender_type:'customer',text:'Новое сообщение вне видимой части'});expect(state.ackCalls.every(call=>!call.message_ids.includes(1001))).toBe(true);await refresh(page);
 await expect(page.locator('#messages [data-scroll-message-key="1001"]')).toHaveCount(1);await sameAnchor(page,before);expect(state.readMarkers[11]).toBe(marker);expect(state.ackCalls.every(call=>!call.message_ids.includes(1001))).toBe(true);
 await expect(page.locator('#replyText')).toHaveValue('Черновик без отправки');await expect(page.locator('#mediaSelection')).toContainText('unread.txt');
 await screenshot(page,browserName,width,'explicit-read-'+height);clean(state);
});
test('mobile read acknowledgement refreshes the Inbox once on return including newer arrivals',async({page})=>{
 await page.setViewportSize({width:390,height:844});
 const state=await setup(page,{total:3,readAcknowledgements:true}),before=refreshLists(state);
 const badge=page.locator('#inboxList [data-conversation-id="11"] .unreadBadge');
 await expect(badge).toHaveText('2');
 await open(page);
 await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.read_state.last_read_message_id)).toBe(3);
 await settled(page);expect(refreshLists(state)).toBe(before);
 state.documents[11].push({id:4,sender_type:'customer',text:'Новое сообщение после прочтения'});
 await page.locator('#mobileBack').click();
 await expect(page.locator('#workspaceRoot')).toHaveAttribute('data-mobile-screen','inbox');
 await expect(badge).toHaveText('1');
 expect(refreshLists(state)).toBe(before+1);expect(state.readMarkers[11]).toBe(3);clean(state);
});
test('hidden and covered transcript never acknowledges display; visible current rows do',async({page})=>{
 await page.setViewportSize({width:1440,height:844});const state=await setup(page,{total:3,readAcknowledgements:true});
 await page.evaluate(()=>{window.readHidden=true;Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>window.readHidden?'hidden':'visible'});});await open(page);
 await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));expect(state.ackCalls).toHaveLength(0);
 await page.evaluate(()=>{const cover=document.createElement('div');cover.id='readCover';Object.assign(cover.style,{position:'fixed',inset:'0',zIndex:999999,background:'#fff'});document.body.appendChild(cover);window.readHidden=false;document.dispatchEvent(new Event('visibilitychange'));});
 await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));expect(state.ackCalls).toHaveLength(0);
 await page.evaluate(()=>{document.getElementById('readCover').remove();window.dispatchEvent(new Event('focus'));});await expect.poll(()=>state.readMarkers[11]||0).toBe(3);clean(state);
});
test('foreign owner viewing and obsolete acknowledgement cannot alter current account UI',async({page})=>{
 await page.setViewportSize({width:1440,height:844});const state=await setup(page,{total:3,readAcknowledgements:true});state.supervisor=true;await open(page);
 await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));expect(state.ackCalls).toHaveLength(0);state.supervisor=false;state.ackGate=deferred();const held=state.ackGate;await refresh(page);
 await expect.poll(()=>state.ackCalls.length).toBe(1);await open(page,12);await page.locator('#replyText').fill('Текущий черновик Б');
 held.resolve({body:{ok:false,error:'unauthorized'},status:401});await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));
 expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#replyText')).toHaveValue('Текущий черновик Б');clean(state);
});

test('failed shown acknowledgement keeps unread and local input without blind replay',async({page})=>{
 await page.setViewportSize({width:1440,height:844});const state=await setup(page,{total:3,readAcknowledgements:true});const hold=deferred();state.ackGate=hold;await open(page);await expect.poll(()=>state.ackCalls.length).toBe(1);
 await page.locator('#replyText').fill('Сохранить после ошибки');await page.locator('#replyFile').setInputFiles({name:'read-error.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic error')});const before=await anchor(page);
 // Simulated server rejected the write; no read cursor was committed.
 state.readMarkers[11]=0;hold.resolve({body:{ok:false,error:'read_ack_failed'},status:500});await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));
 const fresh=deferred();state.latest.push(fresh);await page.evaluate(()=>{window.dispatchEvent(new Event('focus'));window.dispatchEvent(new Event('resize'));});await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));expect(state.ackCalls).toHaveLength(1);expect(state.readMarkers[11]).toBe(0);fresh.resolve(state.snapshot({conversation_id:11}));await expect.poll(()=>state.readMarkers[11]||0).toBe(3);
 await sameAnchor(page,before);await expect(page.locator('#replyText')).toHaveValue('Сохранить после ошибки');await expect(page.locator('#mediaSelection')).toContainText('read-error.txt');clean(state);
});
test('late old-account read acknowledgement cannot expire or repaint the recovered account',async({page})=>{
 await page.setViewportSize({width:1440,height:844});const state=await setup(page,{total:3,readAcknowledgements:true});const hold=deferred();state.ackGate=hold;await open(page);await expect.poll(()=>state.ackCalls.length).toBe(1);
 state.unauthorized=true;await page.evaluate(()=>WorkspaceV2.api('counts').catch(()=>null));await expect(page.locator('#managerAuthRecovery')).toBeVisible();state.accountId=8;
 await page.locator('#managerAuthLogin').fill('synthetic-owner');await page.locator('#managerAuthPassword').fill('synthetic-password');await page.locator('#managerAuthSubmit').click();await expect(page.locator('#managerAuthRecovery')).toBeHidden();
 await open(page,12);await page.locator('#replyText').fill('Черновик нового аккаунта');hold.resolve({body:{ok:false,error:'unauthorized'},status:401});await page.evaluate(()=>new Promise(r=>setTimeout(r,250)));
 expect(await page.evaluate(()=>WorkspaceV2.S.manager.id)).toBe(8);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#replyText')).toHaveValue('Черновик нового аккаунта');clean(state);
});


for(const [width,height] of [[390,844],[430,844],[768,844],[1440,844],[390,420]])test('automatic gap recovery retains reading position, media, draft and File at '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:800,media:true});await open(page);await page.locator('#replyText').fill('Черновик при восстановлении');await page.locator('#replyFile').setInputFiles({name:'gap-retained.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic gap file')});
 await page.locator('#messages audio').evaluate(async a=>{await a.play();a.currentTime=5;await new Promise(r=>a.seeking?a.addEventListener('seeked',r,{once:true}):r());window.gapAudio=a;window.gapTime=a.currentTime;});await readTop(page);const before=await anchor(page);await page.locator('#messages [data-scroll-message-key="601"]').evaluate(n=>window.gapAnchor=n);
 state.documents[11].push(...messages(600).map(m=>({...m,id:m.id+800,sender_type:'customer'})));await refresh(page);await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);
 expect(olderDetails(state).map(c=>c.before_id)).toEqual([1201,1001,801]);expect(await page.evaluate(()=>WorkspaceV2History.getState().has_more)).toBe(true);await expect(page.locator('#messages .msg')).toHaveCount(800);await sameAnchor(page,before);
 expect(await page.evaluate(()=>({row:document.querySelector('#messages [data-scroll-message-key="601"]')===window.gapAnchor,audio:document.querySelector('#messages audio')===window.gapAudio,playing:!window.gapAudio.paused,time:window.gapAudio.currentTime>=window.gapTime-.05}))).toEqual({row:true,audio:true,playing:true,time:true});
 await expect(page.locator('#replyText')).toHaveValue('Черновик при восстановлении');await expect(page.locator('#mediaSelection')).toContainText('gap-retained.txt');await screenshot(page,browserName,width,'automatic-gap-'+height);clean(state);
});

test('automatic gap recovery pauses while hidden and resumes on visibility return without old auth side effects',async({page})=>{
 await page.setViewportSize({width:390,height:844});const state=await setup(page,{total:800});await open(page);await page.locator('#replyText').fill('Черновик после сна');const hold=deferred();state.older.push(hold);state.documents[11].push(...messages(600).map(m=>({...m,id:m.id+800})));await refresh(page);await expect.poll(()=>olderDetails(state).length).toBe(1);
 await page.evaluate(()=>{window.gapHidden=true;Object.defineProperty(document,'visibilityState',{configurable:true,get:()=>window.gapHidden?'hidden':'visible'});document.dispatchEvent(new Event('visibilitychange'));});await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().recovering)).toBe(false);
 expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);expect(olderDetails(state)).toHaveLength(1);expect(await page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(true);
 await page.evaluate(()=>{window.gapHidden=false;document.dispatchEvent(new Event('visibilitychange'));});await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);hold.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#replyText')).toHaveValue('Черновик после сна');await expect(page.locator('#messages .msg')).toHaveCount(800);clean(state);
});

for(const [width,height] of [[390,844],[430,844],[768,844],[1440,844],[390,420]])test('first unread opening retains context, latest tail and reading anchor at '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:1001,readAcknowledgements:true,initialUnread:true});state.readMarkers[11]=200;const hold=deferred();state.older.push(hold);await open(page);await expect.poll(()=>olderDetails(state).length).toBe(1);
 const unread=page.locator('#messages [data-scroll-message-key="201"]');await expect(unread).toBeVisible();await expect(page.locator('#messages [data-scroll-message-key="200"]')).toBeVisible();await expect(page.locator('#messages [data-scroll-message-key="1001"]')).toHaveCount(1);
 await expect.poll(()=>unread.evaluate(n=>n.getBoundingClientRect().top-document.getElementById('messages').getBoundingClientRect().top)).toBeGreaterThanOrEqual(0);await expect.poll(()=>unread.evaluate(n=>n.getBoundingClientRect().top-document.getElementById('messages').getBoundingClientRect().top)).toBeLessThanOrEqual(82);
 const initial=state.calls.find(c=>c.path==='/manager/api.php'&&c.action==='detail'&&!c.before_id);expect(initial.open_unread).toBe(true);expect(await page.locator('#messages .msg').count()).toBe(200);
 await unread.evaluate(n=>window.initialUnreadRow=n);await page.locator('#replyText').fill('Черновик у первого непрочитанного');await page.locator('#replyFile').setInputFiles({name:'initial-unread.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic initial unread')});await settled(page);const before=await anchor(page);
 await refresh(page);await expect.poll(()=>page.evaluate(()=>WorkspaceV2History.getState().has_gap)).toBe(false);hold.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await sameAnchor(page,before);expect(await unread.evaluate(n=>n===window.initialUnreadRow)).toBe(true);expect(olderDetails(state).map(c=>c.before_id)).toEqual([922,802,602,402]);
 state.documents[11].push({id:1002,sender_type:'customer',text:'Новое сообщение после открытия'});await refresh(page);await sameAnchor(page,before);expect(await unread.evaluate(n=>n===window.initialUnreadRow)).toBe(true);expect(state.calls.filter(c=>c.path==='/manager/api.php'&&c.action==='detail'&&!c.before_id).slice(1).every(c=>!c.open_unread)).toBe(true);
 await expect(page.locator('#replyText')).toHaveValue('Черновик у первого непрочитанного');await expect(page.locator('#mediaSelection')).toContainText('initial-unread.txt');await screenshot(page,browserName,width,'first-unread-'+height);
 await expect.poll(()=>page.evaluate(()=>WorkspaceV2.S.detail.read_state.last_read_message_id)).toBeGreaterThan(200);expect(state.readMarkers[11]).toBeLessThan(1002);
 await page.getByRole('button',{name:'Перейти к последним сообщениям',exact:true}).click();await expect.poll(()=>page.locator('#messages').evaluate(b=>b.scrollHeight-b.scrollTop-b.clientHeight)).toBeLessThanOrEqual(2);expect(state.readMarkers[11]).toBeLessThan(1002);await expect(page.locator('#replyText')).toHaveValue('Черновик у первого непрочитанного');await expect(page.locator('#mediaSelection')).toContainText('initial-unread.txt');clean(state);
});

test('explicit latest opening keeps the unseen prefix unread without an initial seek',async({page})=>{
 await page.setViewportSize({width:390,height:844});const state=await setup(page,{total:1001,readAcknowledgements:true,initialUnread:true});await page.evaluate(()=>WorkspaceV2Conversation.open(11,{stickToBottom:true}));await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент А');await expect.poll(()=>state.ackCalls.length).toBeGreaterThan(0);
 await expect.poll(()=>page.locator('#messages').evaluate(b=>b.scrollHeight-b.scrollTop-b.clientHeight)).toBeLessThanOrEqual(2);expect(state.readMarkers[11]||0).toBe(0);expect(olderDetails(state)).toHaveLength(0);expect(state.calls.find(c=>c.action==='detail'&&!c.before_id&&c.path==='/manager/api.php').open_unread).toBeUndefined();clean(state);
});


async function quoteReturnGeometry(page,boundary){
 try{return{boundary,...await page.evaluate(()=>{
  const number=value=>Number.isFinite(value)?Math.round(value*100)/100:null;
  const box=document.getElementById('messages'),source=box?.querySelector('[data-scroll-message-key="499"]'),quote=source?.querySelector('[data-quote-source-id]');
  const rect=node=>{if(!node)return null;const r=node.getBoundingClientRect();return{top:number(r.top),bottom:number(r.bottom),width:number(r.width),height:number(r.height)}};
  const known=new Set(['messages','composer','replyText','messageNavigationBack','messageNavigationBar']);
  const control=node=>!node?'none':known.has(node.id)?node.id:node.matches?.('[data-quote-source-id]')?'quote':node.matches?.('.msg')?'message-row':'other';
  const animations=(document.getElementById('conversationZone')?.getAnimations({subtree:true})||[]).filter(animation=>Number.isFinite(animation.effect?.getTiming().iterations)).slice(0,8).map(animation=>{
   const timing=animation.effect.getTiming();return{target:control(animation.effect.target),state:['idle','running','paused','finished'].includes(animation.playState)?animation.playState:'other',currentTime:number(animation.currentTime),duration:number(timing.duration),delay:number(timing.delay),endDelay:number(timing.endDelay),iterations:number(timing.iterations)};
  });
  return{viewport:{width:number(innerWidth),height:number(innerHeight)},box:box?{...rect(box),scrollTop:number(box.scrollTop),clientHeight:number(box.clientHeight),scrollHeight:number(box.scrollHeight)}:null,source:rect(source),quote:rect(quote),composer:rect(document.getElementById('composer')),navigation:rect(document.getElementById('messageNavigationBar')),navigationHidden:document.getElementById('messageNavigationBar')?.hidden??null,active:control(document.activeElement),animations};
 })}}catch{return{boundary,unavailable:true}}
}

for(const width of [390,1440])test('quote original and exact return preserve history, media, draft and File at '+width,async({page,browserName})=>{
 const quoteDiagnostics=[];
 try{
 await page.setViewportSize({width,height:844});const state=await setup(page,{total:500,media:true,quoteTargets:true});await open(page);
 await page.locator('#replyText').fill('Черновик при чтении цитаты');await page.locator('#replyFile').setInputFiles({name:'quote-retained.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic quote file')});
 await composerGeometryReady(page);
 await page.locator('#messages audio').evaluate(a=>window.quoteAudio=a);const history=await page.evaluate(()=>WorkspaceV2History.getState());
 const source=page.locator('#messages [data-scroll-message-key="499"]'),quote=source.locator('[data-quote-source-id]');await quote.scrollIntoViewIfNeeded();await settled(page);const offset=await source.evaluate(n=>n.getBoundingClientRect().top-document.getElementById('messages').getBoundingClientRect().top);
 quoteDiagnostics.push({baselineOffset:Number.isFinite(offset)?offset:null,...await quoteReturnGeometry(page,'captured')});
 await quote.click();await expect(page.locator('#messages [data-scroll-message-key="350"]')).toHaveClass(/messageNavigationTarget/);await expect(page.locator('#messageNavigationBack')).toBeVisible();quoteDiagnostics.push(await quoteReturnGeometry(page,'target_open'));
 await page.locator('#messageNavigationBack').click();
 quoteDiagnostics.push(await quoteReturnGeometry(page,'back_clicked'));
 await settled(page);
 quoteDiagnostics.push(await quoteReturnGeometry(page,'settled'));
 expect(Math.abs(await source.evaluate(n=>n.getBoundingClientRect().top-document.getElementById('messages').getBoundingClientRect().top)-offset)).toBeLessThanOrEqual(2);await expect(quote).toBeFocused();
 await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('#messageContextDialog')).toBeVisible();await expect(page.locator('#messageContextMessages .msg')).toHaveCount(41);await expect(page.locator('#messageContextMessages [data-scroll-message-key="50"]')).toContainText('Оригинальные условия: Турция, 2 взрослых. <img');expect(await page.locator('#messageContextMessages img').count()).toBe(0);
 await screenshot(page,browserName,width,'quote-original-context');expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);expect(state.targetCalls.map(c=>c.source_message_id)).toEqual([499,500]);expect(olderDetails(state)).toHaveLength(0);await expect(page.locator('#messages .msg')).toHaveCount(200);
 await page.locator('#messageContextBack').click();await expect(page.locator('#messageContextDialog')).not.toBeVisible();await expect(page.locator('#messages [data-quote-source-id="500"]')).toBeFocused();expect(await page.locator('#messages audio').evaluate(a=>a===window.quoteAudio)).toBe(true);
 await expect(page.locator('#replyText')).toHaveValue('Черновик при чтении цитаты');await expect(page.locator('#mediaSelection')).toContainText('quote-retained.txt');clean(state);
 }catch(error){
  try{console.error('QUOTE_RETURN_GEOMETRY '+JSON.stringify(quoteDiagnostics))}catch{}
  throw error;
 }
});

for(const width of [390,430,768,1440])test('saved quotation comparison preserves original draft and exact return '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{quoteTargets:true,quoteComparison:true,media:true});await open(page);
 await page.locator('#replyText').fill('Ответ с сохранённым черновиком');await page.locator('#replyFile').setInputFiles({name:'quote-proof.txt',mimeType:'text/plain',buffer:Buffer.from('Synthetic quote proof')});
 await page.locator('#replyText').evaluate(el=>el.setSelectionRange(5,10));expect(await page.evaluate(()=>{window.quoteProofSelection=WorkspaceV2Media.captureSelection();window.quoteProofFile=window.quoteProofSelection?.rows[0]?.row.file;return window.quoteProofFile instanceof File&&window.quoteProofFile.name==='quote-proof.txt'})).toBe(true);
 const quote=page.locator('#messages [data-quote-source-id="500"]');await quote.scrollIntoViewIfNeeded();await settled(page);const before=await anchor(page);
 await quote.click();await expect(page.locator('#messageContextDialog')).toBeVisible();await expect(page.locator('#messageContextTitle')).toHaveText('Цитата и сохранённый оригинал');
 await expect(page.locator('.quoteComparisonStatus')).toContainText('отличается');await expect(page.locator('.quoteComparisonText')).toHaveText('Цитата сообщения 50');await expect(page.locator('#messageContextMessages [data-scroll-message-key="50"]')).toContainText('Оригинальные условия: Турция, 2 взрослых. <img');
 expect(await page.locator('#messageContextMessages img').count()).toBe(0);expect(await page.locator('#messageContextMessages').evaluate(el=>el.scrollWidth<=el.clientWidth+1)).toBe(true);expect(await page.locator('.quoteComparison').evaluate(el=>Math.abs(el.getBoundingClientRect().top-document.getElementById('messageContextMessages').getBoundingClientRect().top-12))).toBeLessThanOrEqual(2);
 await screenshot(page,browserName,width,'quote-comparison');await page.locator('#messageContextBack').click();await expect(quote).toBeFocused();await sameAnchor(page,before);
 await expect(page.locator('#replyText')).toHaveValue('Ответ с сохранённым черновиком');expect(await page.locator('#replyText').evaluate(el=>[el.selectionStart,el.selectionEnd])).toEqual([5,10]);expect(await page.evaluate(()=>WorkspaceV2Media.matchesSelection(window.quoteProofSelection)&&WorkspaceV2Media.captureSelection().rows[0].row.file===window.quoteProofFile)).toBe(true);
 // A loaded original is read from the server too; don't jump to a stale row.
 await page.locator('#messages [data-quote-source-id="499"]').click();await expect(page.locator('#messageContextDialog')).toBeVisible();await expect(page.locator('#messageContextMessages [data-scroll-message-key="350"]')).toContainText('Синтетическое сообщение 350');await page.locator('#messageContextBack').click();
 expect(olderDetails(state)).toHaveLength(0);await expect(page.locator('#messages .msg')).toHaveCount(200);clean(state);
});
test('saved quotation comparison distinguishes matches excerpts no text and unavailable originals',async({page})=>{
 const state=await setup(page,{quoteTargets:true,quoteComparison:true});await open(page);const snapshot={type:'reply',text:'Сохранённая цитата <img src=x>',sender_name:'<script>Имя</script>',may_be_truncated:false};
 for(const [kind,label,available] of [['text_matches','совпадает',true],['excerpt_matches','Полный текст этим не проверен',true],['not_comparable','нет текста для сравнения',true],['unavailable','не подтверждает его удаление',false]]){
  state.targets.push({body:{ok:true,conversation_id:11,source_message_id:500,available,...(available?{target_message_id:50,messages:[{id:50,direction:'inbound',sender_type:'customer',text:'Сохранённая цитата <img src=x>',created_at:'2026-11-12T09:00:00Z'}],context:{has_before:true,has_after:true}}:{}),quote_comparison:{state:kind,snapshot:{...snapshot,text:kind==='not_comparable'?'':kind==='excerpt_matches'?'Я'.repeat(500):snapshot.text,may_be_truncated:kind==='excerpt_matches'}}}});
  await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('.quoteComparisonStatus')).toContainText(label);expect(await page.locator('.quoteComparison img,.quoteComparison script').count()).toBe(0);await page.locator('#messageContextBack').click();
 }
 clean(state);
});
test('saved quotation comparison scrolls a long snapshot on a short phone',async({page,browserName})=>{
 await page.setViewportSize({width:390,height:420});const state=await setup(page,{quoteTargets:true,quoteComparison:true});state.documents[11].find(m=>m.id===500).linked_message.text='🌊'.repeat(500);await open(page);
 await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('#messageContextDialog')).toBeVisible();await expect(page.locator('#messageContextBack')).toBeInViewport();
 expect(await page.locator('#messageContextDialog').evaluate(el=>Math.abs(el.getBoundingClientRect().width-innerWidth)<=1)).toBe(true);expect(await page.locator('#messageContextMessages').evaluate(el=>el.clientHeight>100&&el.scrollHeight>el.clientHeight&&el.scrollWidth<=el.clientWidth+1)).toBe(true);
 await screenshot(page,browserName,390,'quote-comparison-short-phone');await page.locator('#messageContextBack').click();clean(state);
});
test('saved quotation changed while opening discards the late comparison',async({page})=>{
 const state=await setup(page,{quoteTargets:true,quoteComparison:true});await open(page);const hold=deferred();state.targets.push(hold);await page.locator('#messages [data-quote-source-id="500"]').click();await expect.poll(()=>state.targetCalls.length).toBe(1);
 state.documents[11].find(m=>m.id===500).linked_message.text='Новая сохранённая цитата';await refresh(page);
 hold.resolve({body:{ok:true,conversation_id:11,source_message_id:500,available:false,quote_comparison:{state:'unavailable',snapshot:{type:'reply',text:'Старая цитата',sender_name:'',may_be_truncated:false}}}});await settled(page);await expect(page.locator('#messageContextDialog')).not.toBeVisible();await expect(page.locator('#messages')).toContainText('Новая сохранённая цитата');clean(state);
});
test('saved quotation modal never acknowledges unseen arrivals and clears on access loss',async({page})=>{
 const state=await setup(page,{quoteTargets:true,quoteComparison:true,readAcknowledgements:true}),gate=deferred();state.ackGate=gate;
 await open(page);await expect.poll(()=>state.ackCalls.length).toBeGreaterThan(0);await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('#messageContextDialog')).toBeVisible();
 state.documents[11].push({id:501,sender_type:'customer',text:'Не просмотрено за сравнением',created_at:'2026-11-12T09:00:00Z'});await refresh(page);
 // Finish an actual pre-modal acknowledgement. Previously displayed rows may
 // still be acknowledged; the newly hidden row must never enter any batch.
 const completed=page.waitForResponse(r=>r.url().endsWith('/manager/api.php')&&r.request().method()==='POST'&&r.request().postDataJSON().action==='ack_read');gate.resolve({});await completed;await settled(page);
 expect(state.ackCalls.every(call=>!call.message_ids.includes(501))).toBe(true);expect(state.readMarkers[11]||0).toBeLessThan(501);
 state.deny=true;await refresh(page);await expect(page.locator('#messageContextDialog')).not.toBeVisible();await expect(page.locator('#messageContextMessages')).toBeEmpty();expect(state.ackCalls.every(call=>!call.message_ids.includes(501))).toBe(true);clean(state);
});
test('saved quotation malformed comparison is retryable without replacing the draft',async({page})=>{
 const state=await setup(page,{quoteTargets:true,quoteComparison:true});await open(page);await page.locator('#replyText').fill('Черновик при неверном ответе');
 state.targets.push({body:{ok:true,conversation_id:11,source_message_id:500,available:false,quote_comparison:{state:'text_matches',snapshot:null}}});await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('#messageNavigationRetry')).toBeVisible();await expect(page.locator('#messageContextDialog')).not.toBeVisible();await page.locator('#messageNavigationRetry').click();await expect(page.locator('#messageContextDialog')).toBeVisible();await page.locator('#messageContextBack').click();await expect(page.locator('#replyText')).toHaveValue('Черновик при неверном ответе');clean(state);
});

test('quote failure retries explicitly and late previous-conversation response is discarded',async({page})=>{
 await page.setViewportSize({width:1440,height:844});const state=await setup(page,{quoteTargets:true});await open(page);state.targets.push({body:{ok:false,error:'message_target_failed'},status:500});
 await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('#messageNavigationStatus')).toContainText('Можно повторить');expect(state.targetCalls).toHaveLength(1);await page.locator('#messageNavigationRetry').click();await expect(page.locator('#messageContextDialog')).toBeVisible();await page.locator('#messageContextBack').click();
 const hold=deferred();state.targets.push(hold);await page.locator('#messages [data-quote-source-id="500"]').click();await expect.poll(()=>state.targetCalls.length).toBe(3);await open(page,12);hold.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#messageContextDialog')).not.toBeVisible();await expect(page.locator('#messageNavigationBar')).toBeHidden();clean(state);
});

test('lost access clears the open original context immediately',async({page})=>{
 await page.setViewportSize({width:390,height:844});const state=await setup(page,{quoteTargets:true});await open(page);await page.locator('#messages [data-quote-source-id="500"]').click();await expect(page.locator('#messageContextDialog')).toBeVisible();state.deny=true;await refresh(page);await expect(page.locator('#messageContextDialog')).not.toBeVisible();await expect(page.locator('#messageContextMessages .msg')).toHaveCount(0);await expect(page.locator('#messageNavigationBar')).toBeHidden();clean(state);
});

for(const [width,height] of [[390,844],[430,844],[768,844],[1440,844],[390,420],[1440,420]])test('full-history search opens an old exact context and preserves the reply '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:2051,fullSearch:true});state.documents[11][49].text='Давние условия у моря: 100%_\\ 🌊 <img src=x onerror=alert(1)>';
 await open(page);await page.locator('#replyText').fill('Черновик при поиске по всему диалогу');await page.locator('#replyFile').setInputFiles({name:'full-history.txt',mimeType:'text/plain',buffer:Buffer.from('Синтетическое вложение')});
 await page.evaluate(()=>{window.fullSearchFile=document.getElementById('replyFile').files[0];window.fullSearchRow=document.querySelector('#messages .msg')});
 const history=await page.evaluate(()=>WorkspaceV2History.getState());await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('у моря');await expect(page.locator('#conversationSearchCount')).toHaveText('Совпадений нет');
 await page.locator('#conversationSearchAll').click();await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 1 сообщений');await expect(page.locator('#conversationSearchFullScope')).toContainText('Проверена вся история');await expect(page.locator('#conversationSearchResult')).toContainText('<img');
 expect(state.searchCalls.map(c=>c.before_id)).toEqual([0,1052,52]);expect(olderDetails(state)).toHaveLength(0);await expect(page.locator('#messages .msg')).toHaveCount(200);expect(await page.evaluate(()=>WorkspaceV2History.getState())).toEqual(history);
 expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);expect(await page.locator('#messages').evaluate(b=>b.clientHeight)).toBeGreaterThanOrEqual(40);const send=await page.locator('#sendReply').boundingBox();expect(send.y+send.height).toBeLessThanOrEqual(height+1);
 await screenshot(page,browserName,width,'full-search-'+height);await page.locator('#conversationSearchResult').click();await expect(page.locator('#messageContextDialog')).toBeVisible();await expect(page.locator('#messageContextMessages .msg')).toHaveCount(41);await expect(page.locator('#messageContextMessages [data-scroll-message-key="50"]')).toContainText('Давние условия у моря');await expect(page.locator('#messageContextMessages img')).toHaveCount(0);await expect(page.locator('#messageContextBack')).toHaveText('Вернуться к поиску');
 await screenshot(page,browserName,width,'full-search-context-'+height);await page.locator('#messageContextBack').click();await expect(page.locator('#conversationSearchResult')).toBeFocused();await expect(page.locator('#replyText')).toHaveValue('Черновик при поиске по всему диалогу');await expect(page.locator('#mediaSelection')).toContainText('full-history.txt');
 expect(await page.evaluate(()=>document.getElementById('replyFile').files[0]===window.fullSearchFile&&document.querySelector('#messages .msg')===window.fullSearchRow)).toBe(true);expect(state.contextCalls.map(c=>c.target_message_id)).toEqual([50]);clean(state);
});

test('full-history search paginates matches and retries the same cursor explicitly',async({page})=>{
 const state=await setup(page,{total:61,fullSearch:true});await open(page);await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('сообщение');await page.locator('#conversationSearchAll').click();await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 25+ сообщений');
 await page.locator('#conversationSearchNext').click();await expect(page.locator('#conversationSearchResult')).toContainText('сообщение 60.');await page.locator('#conversationSearchPrevious').click();await expect(page.locator('#conversationSearchResult')).toContainText('сообщение 61.');
 state.searches.push({body:{ok:false,error:'synthetic_search_failure'},status:500});await page.locator('#conversationSearchMore').click();await expect(page.locator('#conversationSearchCount')).toContainText('Можно повторить');await page.locator('#conversationSearchMore').click();await expect(page.locator('#conversationSearchCount')).toHaveText('26 из 50+ сообщений');expect(state.searchCalls.map(c=>c.before_id)).toEqual([0,37,37]);
 await page.locator('#conversationSearchMore').click();await expect(page.locator('#conversationSearchCount')).toHaveText('51 из 61 сообщений');await expect(page.locator('#conversationSearchMore')).toBeHidden();clean(state);
});

for(const [width,height] of [[1440,844],[390,420]])test('full-history search pauses honestly after a bounded empty scan and continues to the oldest hit '+width+'x'+height,async({page,browserName})=>{
 await page.setViewportSize({width,height});const state=await setup(page,{total:10051,fullSearch:true});state.documents[11][6].text='Очень давние условия у моря';await open(page);await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('у моря');await page.locator('#conversationSearchAll').click();await expect(page.locator('#conversationSearchCount')).toHaveText('Совпадений пока нет');await expect(page.locator('#conversationSearchFullScope')).toContainText('10000');expect(state.searchCalls).toHaveLength(10);await expect(page.locator('#conversationSearchMore')).toBeVisible();expect(await page.locator('#messages').evaluate(b=>b.clientHeight)).toBeGreaterThanOrEqual(40);expect(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)).toBe(true);await screenshot(page,browserName,width,'full-search-continuation-'+height);await page.locator('#conversationSearchMore').click();await expect(page.locator('#conversationSearchResult')).toContainText('Очень давние');await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 1 сообщений');expect(state.searchCalls).toHaveLength(11);await expect(page.locator('#messages .msg')).toHaveCount(200);clean(state);
});

test('full-history search rejects late query conversation and closed-panel auth failures',async({page})=>{
 const state=await setup(page,{fullSearch:true});await open(page);await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('старый запрос');const old=deferred();state.searches.push(old);await page.locator('#conversationSearchAll').click();await expect.poll(()=>state.searchCalls.length).toBe(1);
 await page.locator('#conversationSearchInput').fill('сообщение');await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 25+ сообщений');old.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 25+ сообщений');
 const switched=deferred();state.searches.push(switched);await page.locator('#conversationSearchInput').fill('смена диалога');await expect(page.locator('#conversationSearchResult')).toHaveText('');await expect.poll(()=>state.searchCalls.length).toBe(3);await open(page,12);switched.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#conversationSearchPanel')).toBeHidden();await expect(page.locator('#conversationSearchResult')).toHaveText('');
 await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchInput').fill('закрытый поиск');const closed=deferred();state.searches.push(closed);await page.locator('#conversationSearchAll').click();await expect.poll(()=>state.searchCalls.length).toBe(4);await page.locator('#conversationSearchClose').click();closed.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);clean(state);
});

test('full-history search fences IME and late context then clears current denied access',async({page})=>{
 const state=await setup(page,{fullSearch:true});await open(page);await useConversationTool(page,'conversationSearchOpen');await page.locator('#conversationSearchAll').click();await page.locator('#conversationSearchInput').evaluate(input=>{input.dispatchEvent(new CompositionEvent('compositionstart'));input.value='сообщение';input.dispatchEvent(new InputEvent('input',{bubbles:true,isComposing:true}));});await settled(page);expect(state.searchCalls).toHaveLength(0);await page.locator('#conversationSearchInput').evaluate(input=>input.dispatchEvent(new CompositionEvent('compositionend')));await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 25+ сообщений');
 const held=deferred();state.contexts.push(held);await page.locator('#conversationSearchResult').click();await expect.poll(()=>state.contextCalls.length).toBe(1);await page.locator('#conversationSearchInput').fill('новый запрос');held.resolve({body:{ok:false,error:'unauthorized'},status:401});await settled(page);expect(await page.evaluate(()=>WorkspaceV2.S.authExpired)).toBe(false);await expect(page.locator('#messageContextDialog')).toHaveCount(0);
 await page.locator('#conversationSearchInput').fill('сообщение');await expect(page.locator('#conversationSearchCount')).toHaveText('1 из 25+ сообщений');state.deny=true;await page.locator('#conversationSearchResult').click();await expect(page.locator('#conversationSearchPanel')).toBeHidden();await expect(page.locator('#conversationSearchResult')).toHaveText('');await expect(page.locator('#conversationRefreshStatus')).toContainText('Доступ');clean(state);
});

for(const width of [390,430,768,1440])test('conversation materials preserve draft files and source position '+width,async({page,browserName})=>{
 await page.setViewportSize({width,height:844});const state=await setup(page,{materials:true,fullSearch:true});await open(page);await readTop(page);
 state.documents[11].find(m=>m.id===50).text='Исходный договор <img src=x onerror=alert(1)> и сохранённые условия';
 state.materialPages.push(materialPage([materialRow(500),materialRow(480,{sender_type:'manager',kinds:['offers'],files:[],file_count:0,links:[],link_count:0,snippet:'Отправленные варианты поездки'})],{before_id:251,has_more:true}));
 state.materialPages.push(materialPage([materialRow(50,{sender_type:'manager',kinds:['files'],files:[{type:'file',name:'Договор <img src=x>.pdf'}],file_count:1,links:[],link_count:0,snippet:'Сохранённый договор'})]));
 await page.locator('#replyText').fill('Подготовленный ответ, который нельзя потерять');
 await page.locator('#replyFile').setInputFiles({name:'draft.pdf',mimeType:'application/pdf',buffer:Buffer.from('%PDF-1.4\nsynthetic saved draft\n%%EOF')});
 await expect.poll(()=>page.evaluate(()=>WorkspaceV2Media.captureSelection()?.rows.length||0)).toBe(1);
 await page.evaluate(()=>{const reply=document.getElementById('replyText');reply.focus({preventScroll:true});reply.setSelectionRange(5,14);window.__materialDraft={text:reply.value,start:reply.selectionStart,end:reply.selectionEnd,file:WorkspaceV2Media.captureSelection().rows[0].row.file}});
 const position=await anchor(page);await useConversationTool(page,'conversationMaterialsOpen');await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(2);
 await page.locator('#conversationMaterialsMore').click();await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(3);
 expect(state.materialCalls.map(c=>[c.before_id,c.snapshot_id])).toEqual([[0,0],[251,500]]);
 await expect(page.locator('#conversationMaterialsList')).toContainText('Договор <img src=x>.pdf');
 await expect(page.locator('#conversationMaterialsStatus')).toContainText('Сохранённая история просмотрена');
 await expect(page.locator('#conversationMaterialsDialog img,#conversationMaterialsDialog video,#conversationMaterialsDialog audio')).toHaveCount(0);
 await screenshot(page,browserName,width,'materials-overview');
 const source=page.locator('[data-material-message-id="50"] button');await source.evaluate(el=>{window.__materialSource=el});await source.click();
 await expect(page.locator('#messageContextDialog')).toBeVisible();await expect(page.locator('#messageContextMessages')).toContainText('Исходный договор <img src=x onerror=alert(1)>');
 await expect(page.locator('#messageContextBack')).toHaveText('Вернуться к материалам');await page.locator('#messageContextBack').click();
 await expect(page.locator('#conversationMaterialsDialog')).toBeVisible();expect(await page.evaluate(()=>document.activeElement===window.__materialSource)).toBe(true);
 await refresh(page);expect(await page.evaluate(()=>document.querySelector('[data-material-message-id="50"] button')===window.__materialSource)).toBe(true);
 await page.locator('#conversationMaterialsClose').click();await sameAnchor(page,position);
 expect(await page.evaluate(()=>{const r=document.getElementById('replyText'),saved=window.__materialDraft,files=WorkspaceV2Media.captureSelection();return{text:r.value===saved.text,caret:r.selectionStart===saved.start&&r.selectionEnd===saved.end,file:files.rows.length===1&&files.rows[0].row.file===saved.file,focus:document.activeElement?.id==='conversationMaterialsOpen'}})).toEqual({text:true,caret:true,file:true,focus:true});
 await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(0);clean(state);
});

test('conversation materials keep an empty partial page and retry a failed continuation',async({page})=>{
 const state=await setup(page,{materials:true});await open(page);
 state.materialPages.push(materialPage([],{before_id:251,has_more:true}));
 state.materialPages.push({body:{ok:false,error:'synthetic_unavailable'},status:500});
 state.materialPages.push(materialPage([materialRow(50)]));
 await useConversationTool(page,'conversationMaterialsOpen');await expect(page.locator('#conversationMaterialsStatus')).toContainText('В просмотренной части истории');
 await page.locator('#conversationMaterialsMore').click();await expect(page.locator('#conversationMaterialsStatus')).toContainText('Не удалось');await expect(page.locator('#conversationMaterialsMore')).toHaveText('Повторить');
 await page.locator('#conversationMaterialsMore').click();await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(1);
 expect(state.materialCalls.map(c=>[c.before_id,c.snapshot_id])).toEqual([[0,0],[251,500],[251,500]]);clean(state);
});

test('conversation materials discard a late filter response',async({page})=>{
 const state=await setup(page,{materials:true});await open(page);const held=deferred();state.materialPages.push(held);
 await useConversationTool(page,'conversationMaterialsOpen');await expect.poll(()=>state.materialCalls.length).toBe(1);
 state.materialPages.push(materialPage([materialRow(500,{snippet:'Только новая выбранная ссылка'})],{kind:'links'}));await page.locator('#conversationMaterialsKind').selectOption('links');
 await expect(page.locator('#conversationMaterialsList')).toContainText('Только новая выбранная ссылка');held.resolve(materialPage([materialRow(480,{snippet:'Устаревший материал старого фильтра'})]));
 await settled(page);await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(1);await expect(page.locator('#conversationMaterialsList')).not.toContainText('Устаревший');clean(state);
});

test('conversation materials reject malformed rows and allow a truthful retry',async({page})=>{
 const state=await setup(page,{materials:true});await open(page);
 state.materialPages.push(materialPage([null]));state.materialPages.push(materialPage([materialRow(500)]));
 await useConversationTool(page,'conversationMaterialsOpen');await expect(page.locator('#conversationMaterialsStatus')).toContainText('Не удалось');await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(0);
 await page.locator('#conversationMaterialsMore').click();await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(1);expect(state.materialCalls.map(c=>[c.before_id,c.snapshot_id])).toEqual([[0,0],[0,0]]);clean(state);
});

test('conversation materials discard A after B opens and close on revoked access',async({page})=>{
 const state=await setup(page,{materials:true});await open(page);const held=deferred();state.materialPages.push(held);
 await useConversationTool(page,'conversationMaterialsOpen');await expect.poll(()=>state.materialCalls.length).toBe(1);
 await page.evaluate(()=>{void WorkspaceV2Conversation.open(12)});await expect(page.locator('#conversationTitle')).toHaveText('Синтетический клиент Б');await expect(page.locator('#conversationMaterialsDialog')).not.toBeVisible();
 state.materialPages.push(materialPage([materialRow(3,{snippet:'Материал диалога Б'})],{conversation_id:12,snapshot_id:3,scanned:3}));await useConversationTool(page,'conversationMaterialsOpen');await expect(page.locator('#conversationMaterialsList')).toContainText('Материал диалога Б');
 held.resolve(materialPage([materialRow(500,{snippet:'Секрет старого диалога А'})]));await settled(page);await expect(page.locator('#conversationMaterialsList')).not.toContainText('Секрет');
 state.materialPages.push({body:{ok:false,error:'not_found'},status:404});await page.locator('#conversationMaterialsRefresh').click();await expect(page.locator('#conversationMaterialsDialog')).not.toBeVisible();await expect(page.locator('#conversationMaterialsList>li')).toHaveCount(0);await expect(page.locator('#sendReply')).toBeDisabled();clean(state);
});

test('conversation materials cover no unseen messages while modal is open and fit a short phone',async({page,browserName})=>{
 await page.setViewportSize({width:390,height:420});const state=await setup(page,{materials:true,readAcknowledgements:true});await open(page);await useConversationTool(page,'conversationMaterialsOpen');
 await expect(page.locator('#conversationMaterialsStatus')).toContainText('Подходящих материалов');
 state.documents[11].push({id:501,sender_type:'customer',text:'Новое непрочитанное под обзором',created_at:'2026-11-12T09:10:00Z'});await refresh(page);
 // Cross the canonical120ms display-ack timer, after the new row was rendered
 // under the actual native modal. The backdrop must fail its visibility hit test.
 await page.waitForTimeout(250);expect(state.ackCalls.some(c=>c.message_ids.includes(501))).toBe(false);
 const geometry=await page.locator('#conversationMaterialsDialog').evaluate(el=>{const r=el.getBoundingClientRect(),close=document.getElementById('conversationMaterialsClose').getBoundingClientRect();return{fits:r.left>=0&&r.right<=innerWidth+1&&r.top>=0&&r.bottom<=innerHeight+1&&r.width>=innerWidth-1,close:close.top>=0&&close.bottom<=innerHeight,list:document.getElementById('conversationMaterialsList').clientHeight>0}});expect(geometry).toEqual({fits:true,close:true,list:true});
 await screenshot(page,browserName,390,'materials-short-phone');clean(state);
});
