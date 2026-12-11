(function(){
  'use strict';
  const body=document.body;
  if(!body.classList.contains('manager3'))return;
  const root=document.documentElement;
  const menu=document.querySelector('.m3-menu');
  const themes=['system','light','dark'];
  const key='anytour.manager3.theme.v1';
  const themeInputs=[...document.querySelectorAll('input[name=theme]')];
  let saved='system';
  try{const value=localStorage.getItem(key);if(themes.includes(value))saved=value}catch{}
  function theme(value,remember=false){
    if(!themes.includes(value))return;
    root.dataset.theme=value;
    for(const input of themeInputs)input.checked=input.value===value;
    if(remember)try{localStorage.setItem(key,value)}catch{}
  }
  theme(saved);
  for(const input of themeInputs)input.addEventListener('change',()=>theme(input.value,true));
  const buttons=[...document.querySelectorAll('.m3-nav button')];
  const panels=[...document.querySelectorAll('[data-panel]')];
  function view(value){
    if(!['dialogues','ideas'].includes(value))return;
    body.dataset.view=value;
    for(const button of buttons){if(button.dataset.view===value)button.setAttribute('aria-current','page');else button.removeAttribute('aria-current')}
    for(const panel of panels)panel.hidden=panel.dataset.panel!==value;
    menu.open=false;
  }
  for(const button of buttons)button.addEventListener('click',()=>view(button.dataset.view));
  // Synthetic visual examples only; no customer IDs, model calls, writes or API requests.
  const examples=[
    ['Ирина','MAX','Добрый день! Хотим в Турцию в июне, двое взрослых и ребёнок. Желательно хороший пляж.','Ирина, здравствуйте! Подскажите, из какого города планируете вылет?','Из Москвы, ориентируемся на 200–220 тысяч.'],
    ['Александр','Telegram','Добрый день! Хотим отдохнуть вдвоём в мае.','Александр, добрый день! Давайте посмотрим подходящие направления.','Спасибо, посмотрим варианты.'],
    ['Елена','MAX','Нам понравился первый вариант.','Елена, уточню, что для вас самое важное в отеле.','Можно ближе к морю?']
  ];
  const threads=[...document.querySelectorAll('[data-demo-thread]')];
  const scroller=document.querySelector('.m3-messages');
  // M3.2 synthetic preparation: drafts stay only in this page, isolated by demo thread.
  const editor=document.getElementById('m3-demo-draft');
  const drafts=new Map();
  let activeThread='0';
  if(editor)editor.value='';
  function switchDraft(next){
    if(!editor||next===activeThread)return;
    drafts.set(activeThread,{value:editor.value,start:editor.selectionStart,end:editor.selectionEnd,direction:editor.selectionDirection});
    const draft=drafts.get(next)||{value:'',start:0,end:0,direction:'none'};
    activeThread=next;
    editor.value=draft.value;
    editor.setSelectionRange(draft.start,draft.end,draft.direction);
  }
  function openThread(button){
    const next=button.dataset.demoThread;
    if(!/^[012]$/.test(next))return;
    const row=examples[Number(next)];
    if(!row)return;
    switchDraft(next);
    for(const thread of threads)thread.setAttribute('aria-pressed',String(thread===button));
    for(const [id,value] of [['m3-chat-avatar',row[0][0]],['m3-chat-name',row[0]],['m3-chat-channel',row[1]],['m3-msg-in',row[2]],['m3-msg-out',row[3]],['m3-msg-last',row[4]]])document.getElementById(id).textContent=value;
    body.dataset.mobile='chat';scroller.scrollTop=scroller.scrollHeight;
  }
  for(const button of threads)button.addEventListener('click',()=>openThread(button));
  document.querySelector('.m3-back').addEventListener('click',()=>{body.dataset.mobile='list';threads.find(t=>t.getAttribute('aria-pressed')==='true')?.focus({preventScroll:true})});
  document.addEventListener('click',event=>{if(menu.open&&!menu.contains(event.target))menu.open=false});
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&menu.open){menu.open=false;menu.querySelector('summary').focus()}});
  // Reload/back must re-enter the server admission route, never mint a second cookie.
  if(location.pathname==='/manager/manager3-preview.php')history.replaceState(null,'','/manager3/');
  addEventListener('pagehide',()=>{drafts.clear();if(editor)editor.value=''});
  addEventListener('pageshow',event=>{if(event.persisted)location.replace('/manager/manager3-preview.php')});
})();
