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
  let replyTo=null;
  let expanded=false;
  let compactAnchor=null;
  let pendingSelection=null;
  let enteringSelection=null;

  function rememberSelection(){
    if(editor)pendingSelection??=[editor.selectionStart,editor.selectionEnd,editor.selectionDirection];
  }

  function keepChatVisible(){
    if(body.dataset.mobile==='list'){
      compactChatForEditor=true;
      body.dataset.mobile='chat';
    }
  }

  if(editor){
    editor.value='';
    editor.addEventListener('focus',()=>{
      // Editing the default desktop dialogue should keep it visible in a compact layout.
      keepChatVisible();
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

  // The three slots are stable only in these fixed demo transcripts. A live
  // reply must refer to an authorized message, never its position in a list.
  function setupReplies(){
    const composer=document.querySelector('.m3-demo-editor');
    if(!composer||!editor)return;
    const context=document.createElement('div');
    context.id='m3-reply-context';
    const quote=document.createElement('button');
    quote.id='m3-reply-quote';
    quote.type='button';
    quote.title='Показать исходное сообщение';
    quote.setAttribute('aria-label',quote.title);
    quote.setAttribute('aria-describedby','m3-reply-author m3-reply-excerpt');
    const author=document.createElement('strong');
    author.id='m3-reply-author';
    const excerpt=document.createElement('span');
    excerpt.id='m3-reply-excerpt';
    quote.append(author,excerpt);
    const cancel=document.createElement('button');
    cancel.type='button';
    cancel.id='m3-cancel-reply';
    cancel.setAttribute('aria-label','Убрать цитату');
    cancel.textContent='×';
    context.append(quote,cancel);
    composer.prepend(context);
    const actions=[...scroller.querySelectorAll('.m3-bubble')].map((bubble,index)=>{
      const line=document.createElement('div');
      line.className='m3-message-line';
      if(bubble.classList.contains('m3-out'))line.classList.add('m3-own-line');
      const action=document.createElement('button');
      action.type='button';
      action.dataset.m3Reply=String(index);
      action.setAttribute('aria-label','Ответить на сообщение '+(index+1));
      action.setAttribute('aria-describedby',bubble.id);
      action.title='Ответить';
      action.textContent='↩︎';
      action.addEventListener('focus',keepChatVisible);
      action.addEventListener('click',()=>choose(index));
      bubble.before(line);
      line.append(bubble,action);
      return action;
    });
    function render(){
      const row=examples[activeThread];
      context.hidden=replyTo===null;
      author.textContent=context.hidden?'':replyTo===1?'Вы':row[0];
      excerpt.textContent=context.hidden?'':row[2+replyTo];
      editor.setAttribute('aria-describedby',context.hidden?'m3-demo-draft-note':'m3-reply-author m3-reply-excerpt m3-demo-draft-note');
      actions.forEach((action,index)=>action.setAttribute('aria-pressed',String(index===replyTo)));
    }
    function choose(index){
      const atEnd=scroller.scrollHeight-scroller.scrollTop-scroller.clientHeight<=1;
      rememberSelection();
      replyTo=index;
      render();
      editor.focus({preventScroll:true});
      if(atEnd)scroller.scrollTop=scroller.scrollHeight;
    }
    quote.addEventListener('focus',keepChatVisible);
    quote.addEventListener('click',()=>{
      const action=actions[replyTo];
      if(!action)return;
      rememberSelection();
      action.focus({preventScroll:true});
      action.parentElement.scrollIntoView({block:'nearest'});
    });
    cancel.addEventListener('focus',keepChatVisible);
    cancel.addEventListener('click',()=>choose(null));
    render();
    return render;
  }
  const renderReply=setupReplies();

  function setupEditorSize(){
    const label=document.querySelector('label[for="m3-demo-draft"]');
    if(!editor||!label)return;
    const tools=document.createElement('div');
    tools.className='m3-editor-tools';
    const toggle=document.createElement('button');
    toggle.type='button';
    toggle.id='m3-editor-size';
    toggle.setAttribute('aria-controls',editor.id);
    label.before(tools);
    tools.append(label,toggle);
    function render(){
      toggle.textContent=expanded?'Свернуть':'Развернуть';
      toggle.setAttribute('aria-label',toggle.textContent+' редактор');
      toggle.setAttribute('aria-expanded',String(expanded));
      editor.classList.toggle('m3-expanded',expanded);
    }
    // Only measure a moved caret on collapse, never while typing. Keep the
    // suffix in the same line flow so a word can still wrap at the caret.
    function revealCaret(){
      if(editor.scrollHeight<=editor.clientHeight)return;
      const caret=editor.selectionDirection==='backward'?editor.selectionStart:editor.selectionEnd;
      const measure=document.createElement('div'),marker=document.createElement('span');
      measure.className='m3-caret-measure';
      measure.style.width=editor.clientWidth+'px';
      measure.textContent=editor.value.slice(0,caret);
      marker.textContent=editor.value.slice(caret)||'\u200b';
      measure.appendChild(marker);
      editor.after(measure);
      try{
        const style=getComputedStyle(editor);
        const point=marker.getClientRects()[0]||marker.getBoundingClientRect();
        const top=point.top-measure.getBoundingClientRect().top-parseFloat(style.paddingTop);
        const bottom=top+parseFloat(style.lineHeight)+parseFloat(style.paddingTop)+parseFloat(style.paddingBottom);
        if(top<editor.scrollTop)editor.scrollTop=top;
        else if(bottom>editor.scrollTop+editor.clientHeight)editor.scrollTop=bottom-editor.clientHeight;
      }finally{measure.remove()}
    }
    editor.addEventListener('input',()=>{compactAnchor=null});
    toggle.addEventListener('focus',keepChatVisible);
    toggle.addEventListener('click',()=>{
      rememberSelection();
      // Keep each pane at its last line or at the same reading offset.
      const anchors=[scroller,editor].map(field=>{
        const top=field.scrollTop;
        const end=field.scrollHeight-field.clientHeight-top<=1&&
          (field===scroller||top>0||editor.selectionEnd===editor.value.length);
        return {field,top,end};
      });
      // Expanding can clamp a middle offset to zero when all lines now fit.
      const [start,finish,direction]=pendingSelection;
      // Reversing a range moves the caret without moving either boundary.
      const backward=start!==finish&&direction==='backward';
      const draft=anchors[1];
      const moved=expanded&&(!compactAnchor||compactAnchor.start!==start||compactAnchor.finish!==finish||compactAnchor.backward!==backward);
      if(expanded&&!moved&&compactAnchor.visibleTop===draft.top){
        draft.top=compactAnchor.top;
        draft.end=compactAnchor.end;
      }
      expanded=!expanded;
      render();
      editor.focus({preventScroll:true});
      for(const {field,top,end} of anchors){
        if(field===editor&&moved)continue;
        field.scrollTop=end?field.scrollHeight:top;
      }
      if(moved)revealCaret();
      const visibleTop=editor.scrollTop;
      compactAnchor=expanded?{top:draft.top,end:draft.end,visibleTop,start,finish,backward}:null;
    });
    render();
    return render;
  }
  const renderEditorSize=setupEditorSize();

  function switchDraft(next){
    if(next===activeThread)return;
    if(editor){
      rememberSelection();
      drafts.set(activeThread,{value:editor.value,selection:pendingSelection,replyTo,expanded,compactAnchor});
      const draft=drafts.get(next);
      editor.value=draft?.value??'';
      replyTo=draft?.replyTo??null;
      expanded=draft?.expanded??false;
      compactAnchor=draft?.compactAnchor??null;
      renderEditorSize?.();
      pendingSelection=draft?.selection??null;
      if(pendingSelection)editor.setSelectionRange(...pendingSelection);
    }
    activeThread=next;
    renderReply?.();
  }

  function rememberReadingPosition(){
    // A hidden mobile pane reports zero. Keep its last visible position.
    if(scroller.clientHeight>0)readingPositions.set(activeThread,{
      transcript:scroller.scrollTop,draft:editor?.scrollTop??0
    });
  }

  function restoreReadingPosition(){
    const saved=readingPositions.get(activeThread);
    scroller.scrollTop=saved?.transcript??scroller.scrollHeight;
    if(editor)editor.scrollTop=saved?.draft??0;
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
  let resetThreadList;
  if(search){
    const normalize=text=>text.toLowerCase().replace(/ё/g,'е');
    const status=document.getElementById('m3-search-status');
    const draftIds=new Set();
    const draftFilter=document.createElement('button');
    draftFilter.type='button';
    draftFilter.className='m3-draft-filter';
    draftFilter.textContent='Черновики';
    draftFilter.hidden=true;
    draftFilter.setAttribute('aria-pressed','false');
    threadList.querySelector('h1').after(draftFilter);
    const records=new Map(threads.map(row=>{
      const id=row.dataset.demoThread;
      const caption=row.querySelector('.m3-thread-copy span');
      return [id,{id,row,caption,preview:caption.textContent,text:normalize(examples[id].join(' ')+' '+caption.textContent)}];
    }));
    let terms=[],visible=records.size,draftsOnly=false;
    function updateRow({id,row,caption,preview,text}){
      const hasDraft=draftIds.has(id);
      const draft=id===activeThread?editor.value:(drafts.get(id)?.value??'');
      const missing=terms.filter(term=>!text.includes(term));
      const searchable=missing.length?normalize(draft):'';
      const hidden=(draftsOnly&&!hasDraft)||!missing.every(term=>searchable.includes(term));
      if(row.hidden!==hidden){
        row.hidden=hidden;
        visible+=hidden?-1:1;
      }
      // Only a fixed label may replace the original preview, never the draft text.
      const label=!hidden&&missing.length?'Найдено в черновике':hasDraft?'Черновик':preview;
      if(caption.textContent!==label){
        caption.textContent=label;
        caption.classList.toggle('m3-draft-marker',label!==preview);
      }
    }
    function updateStatus(){
      const message=visible?'':'Диалоги не найдены';
      if(status.textContent!==message)status.textContent=message;
    }
    function filterThreads(){
      records.forEach(updateRow);
      updateStatus();
    }
    function commitSearch(){
      const next=normalize(search.value).match(/\S+/g)??[];
      // Some engines send a final input after compositionend. Filter only once.
      if(next.length===terms.length&&next.every((term,index)=>term===terms[index]))return;
      terms=next;
      filterThreads();
    }
    function showDraftsOnly(value){
      draftsOnly=value;
      draftFilter.setAttribute('aria-pressed',String(value));
      filterThreads();
    }
    function updateDraft(){
      const hasDraft=!!editor.value.trim();
      if(hasDraft!==draftIds.has(activeThread)){
        if(hasDraft)draftIds.add(activeThread);
        else draftIds.delete(activeThread);
        draftFilter.hidden=!draftIds.size;
        // Removing the final draft restores the search results without moving editor focus.
        if(draftsOnly&&!draftIds.size)return showDraftsOnly(false);
      }
      updateRow(records.get(activeThread));
      if(terms.length||draftsOnly)updateStatus();
    }
    search.value='';
    function focusList(){
      rememberReadingPosition();
      body.dataset.mobile='list';
    }
    draftFilter.addEventListener('focus',focusList);
    draftFilter.addEventListener('click',()=>{
      draftFilter.focus();
      showDraftsOnly(!draftsOnly);
    });
    search.addEventListener('focus',focusList);
    search.addEventListener('input',event=>{if(!event.isComposing)commitSearch()});
    search.addEventListener('compositionend',commitSearch);
    editor.addEventListener('input',event=>{if(!event.isComposing)updateDraft()});
    // Some IMEs blur before compositionend. Use the actual field, never late event data.
    editor.addEventListener('compositionend',updateDraft);
    editor.addEventListener('blur',updateDraft);
    resetThreadList=()=>{
      search.value='';
      terms=[];
      draftIds.clear();
      draftFilter.hidden=true;
      showDraftsOnly(false);
    };
    threadList.addEventListener('keydown',event=>{
      if(event.isComposing||event.altKey||event.metaKey||event.ctrlKey||event.shiftKey)return;
      const {key,target}=event;
      if(!['Escape','Enter','ArrowDown','ArrowUp'].includes(key))return;
      const matches=threads.filter(row=>!row.hidden);
      if(key==='Escape'&&(search.value||draftsOnly)){
        event.preventDefault();
        if(search.value){
          search.value='';
          commitSearch();
        }else showDraftsOnly(false);
        search.focus();
      }else if(target===search&&key==='Enter'){
        event.preventDefault();
        if(!matches.length||event.repeat)return;
        matches[0].focus();
        openThread(matches[0]);
      }else if(key==='ArrowDown'||key==='ArrowUp'){
        const order=[search,...matches];
        const index=target===draftFilter?0:order.indexOf(target);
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
    replyTo=null;
    renderReply?.();
    expanded=false;
    compactAnchor=null;
    renderEditorSize?.();
    readingPositions.clear();
    pendingSelection=null;
    enteringSelection=null;
    if(editor)editor.value='';
    resetThreadList?.();
  });
  addEventListener('pageshow',event=>{if(event.persisted)location.replace('/manager/manager3-preview.php')});
})();
