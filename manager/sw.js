importScripts('assets/workspace-v2-sound-ledger.js');

self.addEventListener('install',event=>{self.skipWaiting();});
// Activation must finish without waiting on the subscription lock or push service.
// The authenticated page owns all versioned subscription persistence.
self.addEventListener('activate',event=>{event.waitUntil(self.clients.claim());});

// Old worker messages remain harmless. Only the authenticated page can capture
// a browser installation's current intent; a worker must never revive an endpoint.
function syncPushSubscription(){return Promise.resolve(false);}

function windowClients(){return self.clients.matchAll({type:'window',includeUncontrolled:true});}

async function show(data,getWindows=windowClients){
  const title=data.title||'AnyTour — новое сообщение';
  const options={
    body:data.body||'Клиент написал в диалог',
    tag:data.tag||('anytour-manager-'+Number(data.conversationId||0)),
    renotify:true,
    data:{conversationId:Number(data.conversationId||0),url:data.url||'../manager2/'},
    icon:data.icon||undefined,
    badge:data.badge||undefined
  };
  const arrival={conversation_id:Number(data.conversationId||0),message_id:Number(data.incomingMessageId||0)};
  const managerId=Number(data.notificationManagerId||0);
  if(data.notificationKind==='customer_message'&&Number.isSafeInteger(managerId)&&managerId>0&&WorkspaceSoundLedger.validEvent(arrival)&&WorkspaceSoundLedger.supported()){
    let displayed=false;
    try{
      // A visible, explicitly enabled page may handle audio first. Its own feed
      // rechecks identity/access; the push payload never opens or reads a chat.
      const clients=await getWindows();
      await Promise.all(clients.filter(client=>client.visibilityState==='visible').slice(0,8).map(client=>new Promise(resolve=>{
        const channel=new MessageChannel();
        const timer=setTimeout(()=>{channel.port1.close();resolve();},1000);
        channel.port1.onmessage=()=>{clearTimeout(timer);channel.port1.close();resolve();};
        client.postMessage({type:'CHECK_NOTIFICATION_SOUND',managerId},[channel.port2]);
      })));
      return await WorkspaceSoundLedger.run(managerId,async ledger=>{
        if(WorkspaceSoundLedger.seen(ledger,arrival))options.silent=true;
        const result=await self.registration.showNotification(title,options);displayed=true;
        WorkspaceSoundLedger.mark(ledger,[arrival]);return result;
      });
    }catch(error){if(displayed)return;/* Preserve OS fallback, but never display twice after a ledger write failure. */}
  }
  return self.registration.showNotification(title,options);
}

self.addEventListener('message',event=>{
  const data=event.data||{};
  if(data.type==='SOUND_CAPABILITIES'){event.ports?.[0]?.postMessage({soundLedger:WorkspaceSoundLedger.supported()?1:0});return;}
  if(data.type==='SYNC_PUSH'){
    event.waitUntil(syncPushSubscription().catch(()=>false));
    return;
  }
  if(data.type!=='SHOW_NOTIFICATION')return;
  event.waitUntil(Promise.allSettled([syncPushSubscription(),show(data)]));
});

async function signalVisibleConversation(data,getWindows){
  if(data?.notificationKind!=='customer_message'||
      ![data.conversationId,data.incomingMessageId,data.notificationManagerId].every(id=>Number.isSafeInteger(id)&&id>0))return;
  const panel=new URL('../manager2/',self.location.href);
  const windows=await getWindows();
  const visible=windows.filter(client=>{
    const url=new URL(client.url);
    return client.visibilityState==='visible'&&url.origin===panel.origin&&
      (url.pathname===panel.pathname||url.pathname===panel.pathname+'index.php');
  });
  await Promise.allSettled(visible.map(client=>new Promise(resolve=>{
    const channel=new MessageChannel(),port=channel.port1;
    const finish=()=>{clearTimeout(timer);port.close();resolve();};
    const timer=setTimeout(finish,1000);
    port.onmessage=reply=>{
      try{
        if(reply.data?.actor===data.notificationManagerId&&reply.data?.target===data.conversationId){
          port.postMessage({incomingMessageId:data.incomingMessageId});
        }else if(reply.data?.actor&&reply.data?.target){port.postMessage({});}
      }finally{finish();}
    };
    // Every panel receives the same empty hint. Only the tab already showing
    // the matching conversation can receive its message ID on this private port.
    try{client.postMessage({type:'CHECK_VISIBLE_ARRIVAL'},[channel.port2]);}
    catch(error){finish();}
  })));
}

self.addEventListener('push',event=>{
  let data={};
  try{data=event.data?event.data.json():{};}catch(e){data={body:event.data?event.data.text():'Новое сообщение'};}
  let windows;
  const getWindows=()=>windows||(windows=windowClients());
  event.waitUntil(Promise.all([show(data,getWindows),signalVisibleConversation(data,getWindows).catch(()=>{})]));
});

self.addEventListener('notificationclick',event=>{
  event.notification.close();
  const data=event.notification.data||{};
  const parsedId=Number(data.conversationId||0);
  const conversationId=Number.isSafeInteger(parsedId)&&parsedId>0?parsedId:0;
  const base=new URL('./',self.location.href),panel=new URL('../manager2/',base);
  // A queued notification may still point to the old shell. Never focus it or
  // navigate away from a draft there. Only reuse a Manager2 conversation tab.
  function workspaceUrl(value,allowLegacy=false){
    try{
      const url=new URL(value,base);
      if(url.origin!==base.origin||url.username||url.password)return null;
      if(allowLegacy&&(url.pathname===base.pathname||url.pathname===base.pathname+'index.php'))url.pathname=panel.pathname;
      if(url.pathname!==panel.pathname&&url.pathname!==panel.pathname+'index.php')return null;
      url.hash='';
      return url;
    }catch(error){return null;}
  }
  const targetUrl=workspaceUrl(data.url||'./',true)||panel;
  if(conversationId)targetUrl.hash='conversation='+conversationId;
  const target=targetUrl.href;
  event.waitUntil((async()=>{
    const list=await self.clients.matchAll({type:'window',includeUncontrolled:true}).catch(()=>[]);
    for(const client of list){
      if(!workspaceUrl(client.url)||typeof client.focus!=='function')continue;
      try{
        const focused=await client.focus();
        if(focused&&!workspaceUrl(focused.url))continue;
        if(conversationId)client.postMessage({type:'OPEN_CONVERSATION',conversationId});
        return;
      }catch(error){/* A closed or unfocusable window cannot consume this click. */}
    }
    if(self.clients.openWindow)return self.clients.openWindow(target);
  })());
});
