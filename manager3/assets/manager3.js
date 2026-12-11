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
  // Synthetic visual examples only; no customer IDs, model calls, writes or API requests.
  const examples=[
    ['Ирина','MAX','Добрый день! Хотим в Турцию в июне, двое взрослых и ребёнок. Желательно хороший пляж.','Ирина, здравствуйте! Подскажите, из какого города планируете вылет?','Из Москвы, ориентируемся на 200–220 тысяч.'],
    ['Александр','Telegram','Добрый день! Хотим отдохнуть вдвоём в мае.','Александр, добрый день! Давайте посмотрим подходящие направления.','Спасибо, посмотрим варианты.'],
    ['Елена','MAX','Нам понравился первый вариант.','Елена, уточню, что для вас самое важное в отеле.','Можно ближе к морю?']
  ];
  const threads=[...document.querySelectorAll('[data-demo-thread]')];
  const threadList=document.querySelector('.m3-list');
  const chat=document.querySelector('.m3-chat');
  const scroller=document.querySelector('.m3-messages');
  const chatName=document.getElementById('m3-chat-name');
  // M3.2 synthetic preparation: drafts stay only in this page, isolated by demo thread.
  const editor=document.getElementById('m3-demo-draft');
  const search=document.getElementById('m3-search');
  const drafts=new Map();
  const readingPositions=new Map();
  let activeThread='0';
  let compactChatForEditor=false;
  let pendingSelection=null;
  let enteringSelection=null;

  function rememberSelection(){
    if(editor)pendingSelection??=[editor.selectionStart,editor.selectionEnd,editor.selectionDirection];
  }

  if(editor){
    editor.value='';
    editor.addEventListener('focus',()=>{
      // Editing the default desktop dialogue should keep it visible in a compact layout.
      if(body.dataset.mobile==='list'){
        compactChatForEditor=true;
        body.dataset.mobile='chat';
      }
      // Chromium can collapse a range after the thread click, before the editor receives focus.
      enteringSelection=pendingSelection;
      pendingSelection=null;
      if(enteringSelection)editor.setSelectionRange(...enteringSelection);
    });
    editor.addEventListener('keyup',event=>{
      // WebKit can reset the range after the focus handler during native Tab navigation.
      if(event.key==='Tab'&&enteringSelection)editor.setSelectionRange(...enteringSelection);
      enteringSelection=null;
    });
    editor.addEventListener('pointerdown',()=>{
      // The pointer chooses a new caret position, including while Tab is still held.
      pendingSelection=null;
      enteringSelection=null;
    });
    editor.addEventListener('keydown',()=>{enteringSelection=null});
    editor.addEventListener('blur',()=>{enteringSelection=null});
    document.addEventListener('focusin',event=>{
      // When both panes are visible, let focus leaving the chat restore the list for a narrow screen.
      if(compactChatForEditor&&!chat.contains(event.target)&&threadList.getClientRects().length){
        compactChatForEditor=false;
        body.dataset.mobile='list';
      }
    });
  }

  function switchDraft(next){
    if(next===activeThread)return;
    if(editor){
      rememberSelection();
      drafts.set(activeThread,{value:editor.value,selection:pendingSelection});
      const draft=drafts.get(next);
      editor.value=draft?.value??'';
      pendingSelection=draft?.selection??null;
      if(pendingSelection)editor.setSelectionRange(...pendingSelection);
    }
    activeThread=next;
  }

  function rememberReadingPosition(){
    if(scroller.clientHeight>0)readingPositions.set(activeThread,scroller.scrollTop);
  }

  function restoreReadingPosition(){
    scroller.scrollTop=readingPositions.get(activeThread)??scroller.scrollHeight;
  }

  function view(value){
    if(!['dialogues','ideas'].includes(value))return;
    const previous=body.dataset.view;
    if(previous==='dialogues'&&value==='ideas'){
      rememberSelection();
      rememberReadingPosition();
    }
    body.dataset.view=value;
    for(const button of buttons){if(button.dataset.view===value)button.setAttribute('aria-current','page');else button.removeAttribute('aria-current')}
    for(const panel of panels)panel.hidden=panel.dataset.panel!==value;
    if(previous==='ideas'&&value==='dialogues'&&scroller.clientHeight>0)restoreReadingPosition();
    menu.open=false;
  }
  for(const button of buttons)button.addEventListener('click',()=>view(button.dataset.view));

  function openThread(button){
    const next=button.dataset.demoThread;
    if(!/^[012]$/.test(next))return;
    const row=examples[Number(next)];
    if(!row)return;
    rememberReadingPosition();
    switchDraft(next);
    for(const thread of threads)thread.setAttribute('aria-pressed',String(thread===button));
    chatName.textContent=row[0];
    for(const [id,value] of [['m3-chat-avatar',row[0][0]],['m3-chat-channel',row[1]],['m3-msg-in',row[2]],['m3-msg-out',row[3]],['m3-msg-last',row[4]]])document.getElementById(id).textContent=value;
    compactChatForEditor=false;
    body.dataset.mobile='chat';
    restoreReadingPosition();
    // On a single-pane layout the newly hidden row cannot hold focus.
    if(button.getClientRects().length===0)chatName.focus({preventScroll:true});
  }
  for(const button of threads)button.addEventListener('click',()=>openThread(button));
  if(search){
    const normalize=text=>text.toLowerCase().replace(/ё/g,'е');
    const status=document.getElementById('m3-search-status');
    const records=threads.map(row=>{
      const id=row.dataset.demoThread;
      const caption=row.querySelector('.m3-thread-copy span');
      return {id,row,caption,preview:caption.textContent,text:normalize(examples[id].join(' ')+' '+caption.textContent)};
    });
    function filterThreads(){
      const terms=normalize(search.value).match(/\S+/g)??[];
      for(const {id,row,caption,preview,text} of records){
        const missing=terms.filter(term=>!text.includes(term));
        const draft=missing.length?normalize((id===activeThread?editor.value:drafts.get(id)?.value)??''):'';
        row.hidden=!missing.every(term=>draft.includes(term));
        // A match in a draft must never reveal the unfinished text in a list preview.
        const label=!row.hidden&&missing.length?'Найдено в черновике':preview;
        if(caption.textContent!==label)caption.textContent=label;
      }
      status.textContent=threads.some(row=>!row.hidden)?'':'Диалоги не найдены';
    }
    search.value='';
    search.addEventListener('focus',()=>{
      rememberReadingPosition();
      body.dataset.mobile='list';
    });
    search.addEventListener('input',filterThreads);
    editor.addEventListener('input',()=>{if(search.value)filterThreads()});
    addEventListener('pagehide',()=>{
      search.value='';
      filterThreads();
    });
    threadList.addEventListener('keydown',event=>{
      if(event.isComposing||event.altKey||event.metaKey||event.ctrlKey||event.shiftKey)return;
      const {key,target}=event;
      const matches=threads.filter(row=>!row.hidden);
      if(key==='Escape'&&search.value){
        event.preventDefault();
        search.value='';
        filterThreads();
        search.focus();
      }else if(target===search&&key==='Enter'){
        event.preventDefault();
        if(!matches.length||event.repeat)return;
        matches[0].focus();
        openThread(matches[0]);
      }else if(key==='ArrowDown'||key==='ArrowUp'){
        const order=[search,...matches];
        const index=order.indexOf(target);
        if(index<0)return;
        event.preventDefault();
        order[index+(key==='ArrowDown'?1:-1)]?.focus();
      }
    });
    document.querySelector('.m3-search').hidden=false;
  }
  document.querySelector('.m3-back').addEventListener('click',()=>{
    rememberSelection();
    rememberReadingPosition();
    compactChatForEditor=false;
    body.dataset.mobile='list';
    const active=threads.find(t=>t.getAttribute('aria-pressed')==='true');
    if(active?.hidden)search?.focus();
    else active?.focus({preventScroll:true});
  });
  document.addEventListener('click',event=>{if(menu.open&&!menu.contains(event.target))menu.open=false});
  document.addEventListener('keydown',event=>{if(event.key==='Escape'&&menu.open){menu.open=false;menu.querySelector('summary').focus()}});
  // Reload/back must re-enter the server admission route, never mint a second cookie.
  if(location.pathname==='/manager/manager3-preview.php')history.replaceState(null,'','/manager3/');
  addEventListener('pagehide',()=>{
    drafts.clear();
    readingPositions.clear();
    pendingSelection=null;
    enteringSelection=null;
    if(editor)editor.value='';
  });
  addEventListener('pageshow',event=>{if(event.persisted)location.replace('/manager/manager3-preview.php')});
})();
