(function(){
const W=window.WorkspaceV2;if(!W)return;const {S,api}=W;
let timer=0,busy=0,source=null,expires=new Map();
function messageNodes(){return [...document.querySelectorAll('#messages > .msg')]}
function rows(){return Array.isArray(S.detail?.messages)?S.detail.messages:[]}
function nodeMap(){const nodes=messageNodes(),items=rows(),map=new Map();for(let i=0;i<Math.min(nodes.length,items.length);i++){const id=Number(items[i]?.id||0);if(id>0)map.set(id,{node:nodes[i],message:items[i]})}return map}
function clearButtons(){document.querySelectorAll('#messages .messageEditButton').forEach(x=>x.remove())}
function editor(target,message,id){
  if(target.querySelector('.messageInlineEditor'))return;
  const body=target.querySelector('.msgBody');if(!body)return;
  const box=document.createElement('div');box.className='messageInlineEditor';
  const input=document.createElement('textarea');input.rows=3;input.value=String(message.text||'');input.maxLength=4096;input.setAttribute('aria-label','Изменить сообщение');
  const status=document.createElement('div');status.className='messageEditStatus';status.setAttribute('aria-live','polite');
  const actions=document.createElement('div');actions.className='messageEditActions';
  const cancel=document.createElement('button');cancel.type='button';cancel.textContent='Отмена';
  const save=document.createElement('button');save.type='button';save.textContent='Сохранить';save.className='primary';
  actions.append(cancel,save);box.append(input,status,actions);body.insertAdjacentElement('afterend',box);input.focus();input.setSelectionRange(input.value.length,input.value.length);
  cancel.onclick=()=>box.remove();
  save.onclick=async()=>{
    const text=input.value.trim();if(!text){status.textContent='Сообщение не может быть пустым.';return}
    if(busy)return;busy=id;save.disabled=cancel.disabled=true;status.textContent='Сохраняем…';
    try{
      const result=await api('edit_message',{message_id:id,text});
      if(!result?.ok){status.textContent=result?.error==='expired'?'Прошло больше 5 минут — редактирование уже недоступно.':'Не удалось изменить сообщение.';return}
      status.textContent='Изменено';const current=Number(S.current||0);
      if(current)await window.WorkspaceV2Conversation?.open(current,{mobileHistory:'none'});
    }catch(e){status.textContent='Не удалось изменить сообщение.'}
    finally{busy=0;if(box.isConnected){save.disabled=cancel.disabled=false}}
  };
}
function current(){
  const c=S.detail?.conversation;
  return Number(S.manager?.id)>0&&!S.authExpired&&!S.logoutPending
    &&Number(c?.id)===Number(S.current)&&c?.status==='manager'
    &&Number(c.manager_id)===Number(S.manager.id)&&!S.detail?.supervisor_read&&!S.detail?.owner_read
    &&window.WorkspaceV2Conversation?.hasReadAccess?.()!==false;
}
function refresh(){
  clearTimeout(timer);
  const hints=S.detail?.edit_candidates;
  if(!current()||!Array.isArray(hints)){clearButtons();return}
  const now=performance.now();
  if(source!==hints){
    source=hints;expires=new Map();
    for(const hint of hints){
      const id=Number(hint?.message_id),seconds=Number(hint?.remaining_seconds);
      if(Number.isSafeInteger(id)&&id>0&&Number.isFinite(seconds)&&seconds>0&&seconds<=300)expires.set(id,now+seconds*1000);
    }
  }
  const map=nodeMap(),generation=S.authGeneration;
  let nextExpiry=Infinity;
  for(const [id,entry] of map){
    const meta=entry.node.querySelector('.msgMeta');if(!meta)continue;
    let button=meta.querySelector('.messageEditButton');
    const expiresAt=expires.get(id)||0;
    if(expiresAt<=now){button?.remove();continue}
    if(!button){
      button=document.createElement('button');button.type='button';button.className='messageEditButton';button.textContent='Изменить';
      meta.appendChild(button);
    }
    button.title='Можно изменить ещё '+Math.ceil((expiresAt-now)/60000)+' мин.';
    button.onclick=()=>{
      if(current()&&S.authGeneration===generation&&S.detail.edit_candidates===hints&&performance.now()<expiresAt)editor(entry.node,entry.message,id);
      else refresh();
    };
    nextExpiry=Math.min(nextExpiry,expiresAt);
  }
  if(Number.isFinite(nextExpiry))timer=setTimeout(refresh,Math.max(1,Math.ceil(nextExpiry-now)));
}
function bind(){
  const box=document.getElementById('messages');if(!box)return;
  new MutationObserver(refresh).observe(box,{childList:true});
  document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')refresh()});
  window.addEventListener('pageshow',refresh);
  refresh();
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',bind,{once:true});else bind();
window.WorkspaceV2MessageEdit={refresh};
})();
