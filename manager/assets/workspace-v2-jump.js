(function(){
const W=window.WorkspaceV2;if(!W)return;const {$,S}=W;
let bound=false,observer=null,resizeObserver=null,frame=0,followingLatest=true,readingAnchor=null,smoothJump=false;
let lastGeometry=null,lastRows=[];const observedRows=new Set();
function distanceFromLatest(){const box=$('messages');if(!box)return 0;return Math.max(0,box.scrollHeight-box.scrollTop-box.clientHeight)}
function geometry(box){return {top:box.scrollTop,height:box.clientHeight,total:box.scrollHeight,width:box.clientWidth}}
function sameSize(a,b){return !!a&&a.height===b.height&&a.total===b.total&&a.width===b.width}
function setScrollTop(box,top){
  const target=Math.max(0,Math.min(top,box.scrollHeight-box.clientHeight));
  // Even an unchanged scrollTop assignment cancels WebKit's native wheel
  // animation. Resize/anchor maintenance must write only a real correction.
  if(Math.abs(box.scrollTop-target)>.5)box.scrollTop=target;
}
function findAnchor(box){
  const edge=box.getBoundingClientRect().top;
  const row=[...box.children].find(el=>el.getBoundingClientRect().bottom>edge+1);
  if(!row)return null;
  const anchor={row,key:row.dataset.scrollMessageKey||'',offset:row.getBoundingClientRect().top-edge};
  // A lazy image can move a focused link within an otherwise stable row.
  const focused=document.activeElement;
  if(focused?.closest?.('.msg')?.parentElement===box){
    const rect=focused.getBoundingClientRect();
    if(rect.bottom>edge&&rect.top<box.getBoundingClientRect().bottom)anchor.focus={node:focused,offset:rect.top-edge};
  }
  return anchor;
}
function anchorRow(anchor,box){return anchor?.row.parentElement===box?anchor.row:anchor?.key?[...box.children].find(el=>el.dataset.scrollMessageKey===anchor.key):null}
function rememberGeometry(box){
  lastGeometry=geometry(box);const edge=box.getBoundingClientRect().top;
  lastRows=[...box.children].map(row=>{const rect=row.getBoundingClientRect();return {row,key:row.dataset.scrollMessageKey||'',top:rect.top-edge+lastGeometry.top,bottom:rect.bottom-edge+lastGeometry.top};});
}
function previousAnchor(top){
  const row=lastRows.find(row=>row.bottom>top+1);
  return row?{row:row.row,key:row.key,offset:row.top-top}:null;
}
function readingIntent(){
  const box=$('messages');if(!box)return;
  followingLatest=false;smoothJump=false;rememberGeometry(box);readingAnchor=findAnchor(box);
}
function ensureButton(){let button=$('jumpToLatest');if(button)return button;const actions=document.querySelector('#conversationZone .conversationHead .actions');if(!actions)return null;button=document.createElement('button');button.id='jumpToLatest';button.className='jumpToLatest actionBtn hidden';button.type='button';button.setAttribute('aria-label','Перейти к последним сообщениям');button.title='К последним сообщениям';button.innerHTML='<span aria-hidden="true">↓</span><span class="jumpToLatestLabel">К последним</span>';button.onclick=()=>scrollToLatest({smooth:true});const anchor=$('mobileLeadBtn');if(anchor)actions.insertBefore(button,anchor);else actions.prepend(button);return button}
function update(){const button=ensureButton(),box=$('messages');if(!button||!box)return;const hasConversation=Number(S.current||0)>0,farFromLatest=distanceFromLatest()>48;button.classList.toggle('hidden',!(hasConversation&&farFromLatest));button.setAttribute('aria-hidden',hasConversation&&farFromLatest?'false':'true')}
function align({syncIntent=true}={}){
  const box=$('messages');if(!box||!Number(S.current||0)||S.authExpired)return;
  if(syncIntent)syncScrollIntent();
  if(followingLatest){smoothJump=false;setScrollTop(box,box.scrollHeight);readingAnchor=null;}
  else if(readingAnchor){
    const row=anchorRow(readingAnchor,box);
    const focus=readingAnchor.focus,node=focus?.node===document.activeElement&&box.contains(focus.node)?focus.node:row;
    if(node)setScrollTop(box,box.scrollTop+node.getBoundingClientRect().top-box.getBoundingClientRect().top-(node===focus?.node?focus.offset:readingAnchor.offset));
  }
  if(!followingLatest)readingAnchor=findAnchor(box);
  rememberGeometry(box);update();
}
function schedule(){if(frame)return;frame=window.requestAnimationFrame(()=>{frame=0;align()})}
function syncScrollIntent(){
  const box=$('messages');if(!box)return false;
  const next=geometry(box),sizeChanged=!sameSize(lastGeometry,next);
  if(lastGeometry&&next.top!==lastGeometry.top){
    if(sizeChanged){
      // Anchoring is owned here, so a real scroll received after media reflow can
      // still be resolved against the rows as they were before that reflow.
      const clamped=Math.max(0,Math.min(lastGeometry.top,next.total-next.height));
      // Reaching the top is an explicit reading boundary even if the composer
      // is still resizing. An older row offset must not push it down again.
      if(!followingLatest&&next.top===0)readingAnchor=findAnchor(box);
      else if(!followingLatest&&Math.abs(next.top-clamped)>1)readingAnchor=previousAnchor(next.top)||readingAnchor;
    }else{
      if(smoothJump&&next.top>=lastGeometry.top){followingLatest=true;if(distanceFromLatest()<=2)smoothJump=false;}
      // Only a history gesture leaves following mode. Safari can emit scroll
      // events before/after its viewport resize even without user scrolling.
      // An upward wheel can start with a sub-pixel/native animation step still
      // inside the bottom tolerance. Only a downward return resumes following.
      else if(!followingLatest){smoothJump=false;followingLatest=next.top>lastGeometry.top&&distanceFromLatest()<=2;}
      readingAnchor=followingLatest?null:findAnchor(box);
    }
  }
  if(!sizeChanged)rememberGeometry(box);
  return sizeChanged;
}
function onScroll(){if(syncScrollIntent())schedule();update()}
function capture(){
  onScroll();const box=$('messages');
  return box?{followingLatest,anchor:followingLatest?null:readingAnchor||findAnchor(box),top:box.scrollTop}:null;
}
function restore(position,{stickToBottom=false,preserveScroll=false}={}){
  const box=$('messages');if(!box)return;
  smoothJump=false;followingLatest=stickToBottom||(preserveScroll&&position?.followingLatest===true);
  readingAnchor=followingLatest?null:preserveScroll?position?.anchor||null:null;
  if(!followingLatest&&preserveScroll&&position)setScrollTop(box,position.top);
  if(!followingLatest&&!readingAnchor)readingAnchor=findAnchor(box);
  align({syncIntent:false});observeRows();schedule();
}
function isFollowingLatest(){onScroll();return followingLatest}
function scrollToMessage(id){
  const box=$('messages'),row=box&&[...box.children].find(node=>Number(node.dataset.scrollMessageKey)===Number(id));
  if(!row)return false;
  followingLatest=false;smoothJump=false;
  readingAnchor={row,key:row.dataset.scrollMessageKey||'',offset:Math.min(80,box.clientHeight/4)};
  align({syncIntent:false});schedule();return true;
}
function scrollToLatest({smooth=false}={}){
  const box=$('messages');if(!box)return;followingLatest=true;readingAnchor=null;smoothJump=smooth;
  rememberGeometry(box);box.scrollTo({top:box.scrollHeight,behavior:smooth?'smooth':'auto'});
  if(!smooth)align({syncIntent:false});window.setTimeout(update,smooth?220:0);
}
function observeRows(){
  const box=$('messages');if(!box||!resizeObserver)return;
  for(const row of observedRows)if(row.parentElement!==box){resizeObserver.unobserve(row);observedRows.delete(row);}
  for(const row of box.children)if(!observedRows.has(row)){observedRows.add(row);resizeObserver.observe(row);}
}
function bind(){
  if(bound)return;bound=true;const box=$('messages');if(!box)return;
  box.style.overflowAnchor='none';rememberGeometry(box);followingLatest=distanceFromLatest()<=2;ensureButton();
  box.addEventListener('scroll',onScroll,{passive:true});
  const wheelIntent=event=>{if(event.deltaY<0&&box.contains(event.target))readingIntent();};
  // Keep the native host listener and also capture descendant wheel intent before
  // a nested message control can stop bubbling.
  document.addEventListener('wheel',wheelIntent,{passive:true,capture:true});
  box.addEventListener('wheel',wheelIntent,{passive:true});
  let touchY=null;
  box.addEventListener('touchstart',event=>{touchY=event.touches[0]?.clientY??null;},{passive:true});
  box.addEventListener('touchmove',event=>{const y=event.touches[0]?.clientY;if(touchY!==null&&y>touchY)readingIntent();touchY=y??null;},{passive:true});
  box.addEventListener('keydown',event=>{if(['ArrowUp','PageUp','Home'].includes(event.key)||(event.key===' '&&event.shiftKey))readingIntent();});
  box.addEventListener('focusin',event=>{if(event.target?.closest?.('.msg'))readingIntent();});
  box.addEventListener('pointerdown',event=>{if(event.target===box&&event.clientX>=box.getBoundingClientRect().right-16)readingIntent();},{passive:true});
  box.addEventListener('pointerup',()=>{if(distanceFromLatest()<=2){followingLatest=true;readingAnchor=null;}},{passive:true});
  observer=new MutationObserver(()=>{observeRows();schedule()});observer.observe(box,{childList:true,subtree:true});
  if('ResizeObserver'in window){resizeObserver=new ResizeObserver(schedule);resizeObserver.observe(box);observeRows();}
  box.addEventListener('load',schedule,true);box.addEventListener('loadedmetadata',schedule,true);
  window.addEventListener('resize',schedule,{passive:true});update();
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',bind,{once:true});else bind();
window.WorkspaceV2Jump={bind,update,scrollToLatest,scrollToMessage,distanceFromLatest,capture,restore,isFollowingLatest};
})();
