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
  function showPanel(value){
    body.dataset.view=value;
    for(const button of buttons){if(button.dataset.view===value)button.setAttribute('aria-current','page');else button.removeAttribute('aria-current')}
    for(const panel of panels)panel.hidden=panel.dataset.panel!==value;
    menu.open=false;
  }
  document.addEventListener('click',event=>{if(menu.open&&!menu.contains(event.target))menu.open=false});
  // Reload/back must re-enter the server admission route, never mint a second cookie.
  if(location.pathname==='/manager/manager3-preview.php')history.replaceState(null,'','/manager3/');
  addEventListener('pageshow',event=>{if(event.persisted)location.replace('/manager/manager3-preview.php')});

  // The read-only inbox owns its own conversations and mobile navigation.
  // Its template has no demo threads, transcript or editor.
  if(document.getElementById('m3-inbox')){
    for(const button of buttons)button.addEventListener('click',()=>{
      if(['dialogues','ideas'].includes(button.dataset.view))showPanel(button.dataset.view);
    });
    document.addEventListener('keydown',event=>{
      if(event.key!=='Escape'||!menu.open||event.defaultPrevented||event.isComposing||event.keyCode===229
        ||event.altKey||event.ctrlKey||event.metaKey||event.shiftKey)return;
      event.preventDefault();
      menu.open=false;
      menu.querySelector('summary').focus();
    });
    return;
  }

  // Synthetic visual examples only; no customer IDs, model calls, writes or API requests.
  const examples=[
    ['Ирина','MAX','Добрый день! Хотим в Турцию в июне, двое взрослых и ребёнок. Желательно хороший пляж.','Ирина, здравствуйте! Подскажите, из какого города планируете вылет?','Из Москвы, ориентируемся на 200–220 тысяч.'],
    ['Александр','Telegram','Добрый день! Хотим отдохнуть вдвоём в мае.','Александр, добрый день! Давайте посмотрим подходящие направления.','Спасибо, посмотрим варианты.'],
    ['Елена','MAX','Нам понравился первый вариант.','Елена, уточню, что для вас самое важное в отеле.','Можно ближе к морю? А багаж входит?']
  ];
  const threads=[...document.querySelectorAll('[data-demo-thread]')];
  const threadList=document.querySelector('.m3-list');
  const chat=document.querySelector('.m3-chat');
  const scroller=document.querySelector('.m3-messages');
  const chatName=document.getElementById('m3-chat-name');
  // M3.2 synthetic preparation: drafts stay only in this page, isolated by demo thread.
  const composer=document.querySelector('.m3-demo-editor');
  let editor=document.getElementById('m3-demo-draft');
  let composing=false;
  // Replacing a selection with an IME can temporarily remove just the selected range.
  // Blur may precede the commit, so keep the original until a definite edit.
  let replacement=null,pendingReplacement=null;
  let draftRevision=0;
  const search=document.getElementById('m3-search');
  const drafts=new Map();
  const readingPositions=new Map();
  let activeThread='0';
  let compactChatForEditor=false;
  let ideasOrigin=null;
  let replyTo=null;
  let expanded=false;
  let compactAnchor=null;
  let pendingSelection=null;
  let enteringSelection=null;

  // A reused textarea can replay the previous chat's native undo stack even
  // after assigning .value. Keep handlers on its stable parent, including focus and blur.
  function onEditor(type,listener){
    if(!composer)return editor.addEventListener(type,listener);
    composer.addEventListener(type,event=>{
      if(event.target===editor)listener(event);
    },true);
  }
  function resetEditor(value){
    draftRevision++;
    if(composer){
      const fresh=editor.cloneNode(false);
      editor.replaceWith(fresh);
      editor=fresh;
    }
    composing=false;
    replacement=pendingReplacement=null;
    editor.value=value;
  }

  function currentSelection(){
    return [editor.selectionStart,editor.selectionEnd,editor.selectionDirection];
  }

  function interruptedReplacement(){
    if(!replacement)return null;
    const {value,selection:[start,end]}=replacement;
    return editor.value===value.slice(0,start)+value.slice(end)?replacement:null;
  }

  function rememberSelection(){
    if(editor)pendingSelection??=currentSelection();
  }

  function keepChatVisible(){
    if(body.dataset.mobile==='list'){
      compactChatForEditor=true;
      body.dataset.mobile='chat';
    }
  }

  if(editor){
    editor.value='';
    function selectedDraft(){
      return editor.selectionStart<editor.selectionEnd
        ?{value:editor.value,selection:currentSelection()}:null;
    }
    onEditor('compositionstart',()=>{
      pendingReplacement=null;
      if(!composing)replacement=selectedDraft();
      composing=true;
    });
    // Without compositionstart, beforeinput is the last chance to see the
    // selected text. A cancelled edit must not start an IME session.
    onEditor('beforeinput',event=>{
      pendingReplacement=!composing&&event.isComposing
        ?{event,snapshot:selectedDraft()}:null;
    });
    onEditor('compositionend',()=>{
      composing=false;
      replacement=pendingReplacement=null;
    });
    onEditor('input',event=>{
      const pending=pendingReplacement;
      pendingReplacement=null;
      const paired=pending&&!pending.event.defaultPrevented&&
        (event.isComposing||event.inputType==='insertCompositionText');
      // Late IME events after blur must not restart composition or discard the snapshot.
      if(!composing){
        if(!event.isComposing&&!paired)replacement=null;
        else if(document.activeElement===editor){
          composing=true;
          if(paired)replacement=pending.snapshot;
        }
      }
      draftRevision++;
      // A late edit can land while the chat is hidden or before Tab is released.
      if(pendingSelection)pendingSelection=currentSelection();
      enteringSelection=null;
    });
    onEditor('focus',()=>{
      // Editing the default desktop dialogue should keep it visible in a compact layout.
      keepChatVisible();
      // Chromium can collapse a range after the thread click, before the editor receives focus.
      enteringSelection=pendingSelection;
      pendingSelection=null;
      if(enteringSelection)editor.setSelectionRange(...enteringSelection);
    });
    onEditor('keyup',event=>{
      // WebKit can reset the range after the focus handler during native Tab navigation.
      if(event.key==='Tab'&&enteringSelection)editor.setSelectionRange(...enteringSelection);
      enteringSelection=null;
    });
    onEditor('pointerdown',()=>{
      // The pointer chooses a new caret position, including while Tab is still held.
      pendingSelection=null;
      enteringSelection=null;
    });
    onEditor('keydown',()=>{enteringSelection=null});
    onEditor('blur',()=>{
      composing=false;
      pendingReplacement=null;
      enteringSelection=null;
    });
    document.addEventListener('focusin',event=>{
      // When both panes are visible, let focus leaving the chat restore the list for a narrow screen.
      if(compactChatForEditor&&!chat.contains(event.target)&&threadList.getClientRects().length){
        compactChatForEditor=false;
        body.dataset.mobile='list';
      }
    });
  }

  function appendPrompt(text){
    editor.focus({preventScroll:true});
    if(document.activeElement!==editor||!text||editor.value.length+text.length>editor.maxLength)return;
    // A saved selection belongs to the original draft. Never replace it.
    enteringSelection=null;
    const end=editor.value.length;
    editor.setSelectionRange(end,end);
    // Native insertText participates in undo and dispatches its own input.
    if(!document.execCommand?.('insertText',false,text)&&editor.value.length===end){
      editor.setRangeText(text,end,end,'end');
      editor.dispatchEvent(new Event('input',{bubbles:true}));
    }
    // Finish the insertion before the next keystroke starts another edit.
    editor.setSelectionRange(end,end);
    editor.setSelectionRange(editor.value.length,editor.value.length);
    editor.scrollTop=editor.scrollHeight;
  }

  const normalize=text=>text.toLowerCase().replace(/ё/g,'е');

  // Fold horizontal spacing only for comparison. Never join separate replies.
  const questionKey=text=>normalize(text.replace(/[^\S\r\n\u2028\u2029]+/gu,' '));
  function hasQuestion(hint,draft,id){
    const text=questionKey(draft);
    const words=normalize(hint.slice(0,-1)); // Fixed demo questions all end in '?'.
    // A pasted question may end with a period or just a line break.
    // Keep qualifiers ("из Москвы") and longer words distinct.
    for(let at=text.indexOf(words);at!==-1;at=text.indexOf(words,at+1)){
      if(at&&/[\p{L}\p{N}_]/u.test(text[at-1]))continue;
      const end=at+words.length;
      const next=text[end]===' '?text[end+1]:text[end];
      if(next==='?')return true;
      if(next&&!/[!.…\r\n\u2028\u2029]/u.test(next))continue;
      // Without an explicit '?' only accept a direct question, not reported speech.
      const start=text.lastIndexOf('\n',at)+1;
      if(questionLine(text.slice(start,end),id)===words)return true;
    }
    return false;
  }

  // Match only a direct question, optionally after a greeting or the
  // current recipient's name. Leave the manager's original wording untouched.
  const requestIntro=/^(?:подскажите|скажите|уточните)(?:,? пожалуйста)?, /u;
  const greeting=/^(?:(\p{L}+), )?(?:здравствуйте|доброе утро|добрый день|добрый вечер)(?:, (\p{L}+))?[!.] /u;
  function questionLine(text,id){
    let line=text.replace(/^ /,'');
    if(line.includes(', ')||line.includes('! ')||line.includes('. ')){
      const name=normalize(examples[id][0]);
      const match=greeting.exec(line);
      if(match){
        const [,before,after]=match;
        const addressed=before||after;
        if((before&&after)||(addressed&&addressed!==name))return '';
        line=line.slice(match[0].length);
      }else if(line.startsWith(name+', '))line=line.slice(name.length+2);
      return line.replace(requestIntro,'');
    }
    return line;
  }
  function questionTail(hint,draft=editor.value,id=activeThread){
    if(!hint)return '';
    const start=draft.lastIndexOf('\n')+1;
    const line=questionLine(questionKey(draft.slice(start)),id);
    const question=normalize(hint);
    if(line.length<3||line.length>=hint.length||!question.startsWith(line))return '';
    // The matching line is incomplete. Only earlier lines can contain the full question.
    if(start>0&&hasQuestion(hint,draft.slice(0,start),id))return '';
    return hint.slice(line.length);
  }

  // Preview the saved recipient without replacing the live editor and its undo stack.
  function ideaContext(){
    const id=ideasOrigin?.id??activeThread;
    if(id===activeThread)return {id,draft:editor.value,quote:replyTo};
    const saved=drafts.get(id);
    return {id,draft:saved?.value??'',quote:saved?.replyTo??null};
  }

  // A tap can outlive the suggested text or the conversation behind a reply.
  // Bind the press to what the manager saw, then revalidate again on activation.
  function onDraftAction(button,target,activate){
    let press=null;
    function remember(){
      press={id:ideasOrigin?.id??activeThread,revision:draftRevision,target:target()};
    }
    button.addEventListener('pointerdown',remember);
    button.addEventListener('pointercancel',()=>{press=null});
    button.addEventListener('keydown',event=>{
      if(!event.repeat&&(event.key==='Enter'||event.key===' '))remember();
    });
    button.addEventListener('click',()=>{
      const expected=press;
      press=null;
      if(expected&&(expected.id!==(ideasOrigin?.id??activeThread)||
        expected.revision!==draftRevision||expected.target!==target()))return;
      activate();
    });
  }

  let optionPreview=null;
  let closeAnswerPreview,clearFares;
  let recheck;
  function hideRecheck(){if(recheck)recheck.hidden=true}
  // One fictional pair of departures for Elena. No price text goes into her draft.
  function setupFares(options){
    const fares=document.getElementById('m3-fares');
    if(!fares)return;
    const mode=document.getElementById('m3-bags');
    const review=document.getElementById('m3-fare-review');
    const first=document.getElementById('m3-fare-first');
    const second=document.getElementById('m3-fare-second');
    const result=fares.querySelector('output');
    options.before(fares,review);
    const amount=value=>value.toLocaleString('ru-RU').replace(/\s/g,' ');
    const included=214000,base=209000,perFlight=3000;
    function calculate(){
      const fee=mode.value==='shared'?perFlight:mode.value==='cabin'?0:null;
      const total=fee===null?null:base+fee*2;
      first.textContent='12 июня · '+amount(included)+' ₽ с чемоданом';
      second.textContent='14 июня · '+amount(base)+(fee===null?' ₽ + доплата':
        fee?' + '+amount(fee)+' × 2 = '+amount(total)+' ₽':' ₽ без чемодана');
      result.textContent=total===null?'Уточнить доплату за чемодан':
        (included<total?'12':'14')+' июня дешевле на '+amount(Math.abs(included-total))+' ₽';
    }
    mode.addEventListener('change',()=>{
      closeAnswerPreview();
      calculate();
    });
    clearFares=()=>{
      mode.value='unknown';
      fares.open=false;
      fares.hidden=review.hidden=true;
      first.textContent=second.textContent=result.textContent='';
    };
    // Match the whole amount so a late cue never starts at the last digit group.
    const amountCue=/(?:^|\D)(?:\d{1,3}(?:[. \u00a0\u202f]\d{3}){1,2}|\d{1,9})(?:[.,]\d{1,2})?[ \u00a0\u202f]*(?:руб|тыс|₽)/i;
    const price=/деш[её]в|выгод|дороже|сэконом|(?:^|[^а-я])цен[ауые](?![а-я])|стоимост|₽|(?:^|\D)(?:209|214|215)[. \u00a0\u202f]?000(?!\d)/i;
    function priceOffset(text){
      const word=text.search(price);
      const money=text.search(amountCue);
      return word<0?money:money<0?word:Math.min(word,money);
    }
    return {
      render(context,visible){
        fares.hidden=!visible||context.id!=='2';
        if(fares.hidden)fares.open=false;
        else calculate();
        review.hidden=fares.hidden||priceOffset(context.draft)<0;
      },
      note(){
        if(review.hidden)return '';
        const bag=mode.value==='cabin'?'Только ручная кладь':'Один чемодан на двоих';
        return bag+' · '+result.textContent;
      },
      // Only mark the author's words, never a proposed question or option.
      highlight(reply,draft){
        let offset=0;
        // Keep decimal commas and internal dots, split adjacent currency clauses.
        const boundaries=draft.replace(/\d\.(?=\d)|тыс\.(?=[^\S\n]*(?:₽|руб))/gi,
          token=>token.slice(0,-1)+'_').replace(/(₽|руб|тыс),/gi,'$1;');
        for(const match of boundaries.matchAll(/[^\s.!?;][^.!?;\n]*[.!?;]*/g)){
          const phrase=draft.slice(match.index,match.index+match[0].length);
          const cue=priceOffset(phrase);
          if(cue<0)continue;
          // A long lead-in must not scroll the actual comparison out of sight.
          const before=phrase.slice(0,cue).trimEnd();
          const start=cue>40?before.lastIndexOf(' ')+1:0;
          const mark=document.createElement('mark');
          mark.dataset.start=String(match.index+start);
          mark.textContent=phrase.slice(start);
          reply.append(draft.slice(offset,match.index+start),mark);
          offset=match.index+match[0].length;
        }
        reply.append(draft.slice(offset));
      }
    };
  }

  function setupIdea(){
    const empty=document.querySelector('.m3-ideas .m3-empty');
    if(!empty||!editor)return;
    recheck=document.createElement('button');
    recheck.type='button';
    recheck.id='m3-recheck';
    recheck.hidden=true;
    recheck.textContent='Сверить';
    recheck.setAttribute('aria-label','Сверить расчёт');
    recheck.setAttribute('aria-controls','m3-fares');
    const card=document.createElement('article');
    card.className='m3-idea';
    const title=document.createElement('h2');
    title.id='m3-idea-recipient';
    const question=document.createElement('p');
    question.id='m3-idea-question';
    const note=document.createElement('p');
    note.id='m3-idea-note';
    const action=document.createElement('button');
    action.type='button';
    action.setAttribute('aria-describedby',question.id+' '+note.id);
    action.setAttribute('aria-controls',editor.id);
    // Each synthetic chat keeps its own checkboxes until the page is left.
    const choicesByThread=[];
    const groups=[
      ['Пляж с пологим входом в море','Семейный отель с детским клубом','Апартаменты с кухней у пляжа'],
      ['Спокойный отдых вдвоём у моря','Прогулки по городу и экскурсии','Поездка на природу вдвоём'],
      ['Отель на первой линии','Апартаменты рядом с пляжем','Отель у набережной для прогулок']
    ].map((lines,id)=>{
      const group=document.createElement('div');
      const choices=new Map();
      choicesByThread.push(choices);
      for(const [index,text] of lines.entries()){
        const label=document.createElement('label');
        const input=document.createElement('input');
        input.type='checkbox';
        input.autocomplete='off';
        input.value=text;
        const caption=document.createElement('span');
        const marker=document.createElement('small');
        marker.id='m3-in-draft-'+id+'-'+index;
        input.setAttribute('aria-label',text);
        choices.set(optionKey(text),{input,marker,text});
        caption.append(text,marker);
        label.append(input,caption);
        group.append(label);
      }
      return group;
    });
    // The fixed Russian labels can only shrink when list formatting is removed.
    // Skip short notes before normalising each line on every editor input.
    const minOptionLength=Math.min(...choicesByThread.flatMap(choices=>[...choices.keys()].map(key=>key.length)));
    const options=document.createElement('fieldset');
    options.className='m3-options';
    const legend=document.createElement('legend');
    legend.textContent='Варианты отдыха · демо';
    const status=document.createElement('p');
    status.id='m3-options-status';
    status.setAttribute('aria-live','polite');
    // Keep typed text out of Ideas until the manager asks to see this exact reply.
    const answer=document.createElement('details');
    answer.className='m3-answer-preview';
    const caption=document.createElement('summary');
    const reply=document.createElement('p');
    reply.tabIndex=0;
    reply.setAttribute('aria-labelledby',title.id);
    const check=document.createElement('aside');
    check.id='m3-preview-check';
    check.hidden=true;
    const steps=document.createElement('div');
    steps.className='m3-fare-steps';
    steps.hidden=true;
    const position=document.createElement('span');
    position.setAttribute('role','status');
    let marks=[],index=0;
    function stepButton(label,icon,delta){
      const button=document.createElement('button');
      button.type='button';
      button.textContent=icon;
      button.setAttribute('aria-label',label);
      button.addEventListener('click',()=>{
        if(!answer.open||steps.hidden||body.dataset.view!=='ideas')return;
        focusPhrase(index+delta);
      });
      return button;
    }
    const prev=stepButton('Предыдущая фраза','↑',-1);
    const next=stepButton('Следующая фраза','↓',1);
    const jump=document.createElement('button');
    jump.type='button';
    jump.className='m3-fare-jump';
    jump.setAttribute('aria-controls',editor.id);
    jump.setAttribute('aria-label','К фразе в черновике');
    position.id='m3-fare-position';
    jump.setAttribute('aria-describedby',title.id+' '+position.id);
    jump.textContent='К фразе';
    const destination=document.createElement('div');
    destination.append(jump,position);
    steps.append(prev,destination,next);
    // Native Enter activates the button on keydown. Its repeats now target the editor.
    let justJumped=false;
    onEditor('keydown',event=>{
      if(justJumped&&event.repeat&&event.key==='Enter'&&!event.isComposing&&event.keyCode!==229)event.preventDefault();
      else justJumped=false;
    });
    for(const type of ['keyup','blur'])onEditor(type,()=>{justJumped=false});
    onDraftAction(jump,()=>marks[index],()=>{
      const mark=marks[index];
      if(!mark||composing||!answer.open||steps.hidden||card.hidden||body.dataset.view!=='ideas')return;
      const {id,draft}=ideaContext();
      const start=Number(mark.dataset.start);
      // The same sentence can appear twice. Use the offset in the exact reviewed draft.
      if(optionPreview?.id!==id||optionPreview.draft!==draft||!draft.startsWith(mark.textContent,start)){
        closeAnswerPreview();
        return;
      }
      openDraft('');
      if(activeThread!==id||editor.value!==draft||document.activeElement!==editor)return;
      enteringSelection=null;
      recheck.hidden=false;
      justJumped=true;
      editor.setSelectionRange(start,start);
      revealCaret();
    });
    answer.append(caption,check,steps,reply);
    const pane=empty.closest('.m3-ideas');
    let paneTop=0,replyTop=0;
    function revealPhrase(){
      const current=marks[index];
      reply.scrollTop+=current.getBoundingClientRect().top-reply.getBoundingClientRect().top-12;
      answer.scrollIntoView({block:answer.offsetHeight>pane.clientHeight?'end':'nearest'});
      paneTop=pane.scrollTop;
      replyTop=reply.scrollTop;
    }
    function movedSinceStep(node,top){
      // Growing the viewport clamps scrollTop even without user input.
      const limit=node.scrollHeight-node.clientHeight;
      return Math.abs(node.scrollTop-Math.min(top,limit))>1;
    }
    function resizePreview(){
      if(!answer.open||!marks.length||body.dataset.view!=='ideas')return;
      // Respect manual scrolling inside the draft or back to the hotel options.
      if(movedSinceStep(pane,paneTop)||movedSinceStep(reply,replyTop))return;
      revealPhrase();
    }
    function clearSteps(){
      removeEventListener('resize',resizePreview);
      marks=[];
      index=0;
      steps.hidden=true;
      position.textContent='';
    }
    function focusPhrase(target){
      if(!marks.length)return;
      marks[index]?.removeAttribute('aria-current');
      index=(target+marks.length)%marks.length;
      const current=marks[index];
      current.setAttribute('aria-current','true');
      position.textContent=position.hidden?'':(index+1)+' из '+marks.length;
      revealPhrase();
      addEventListener('resize',resizePreview);
    }
    closeAnswerPreview=()=>{
      answer.open=false;
      clearSteps();
      check.hidden=true;
      check.textContent=reply.textContent='';
      reply.removeAttribute('aria-describedby');
    };
    function showAnswer(caret=null){
      if(!answer.open||answer.hidden||body.dataset.view!=='ideas'||card.hidden)return closeAnswerPreview();
      const {id,draft}=ideaContext();
      if(optionPreview?.id!==id||optionPreview.draft!==draft)return closeAnswerPreview();
      const text=draft+(combined||selected);
      const note=fares?.note()||'';
      if(reply.textContent===text&&check.textContent===note)return;
      check.hidden=!note;
      check.textContent=note;
      if(!note){
        clearSteps();
        reply.removeAttribute('aria-describedby');
        reply.textContent=text;
        reply.scrollTop=reply.scrollHeight;
        return;
      }
      reply.setAttribute('aria-describedby',check.id);
      reply.replaceChildren();
      fares.highlight(reply,draft);
      reply.append(combined||selected);
      marks=[...reply.querySelectorAll('mark')];
      steps.hidden=!marks.length;
      prev.hidden=next.hidden=position.hidden=marks.length<2;
      // Match the caret against the new text, never a saved index or amount.
      if(caret!==null){
        // A boundary belongs to the following phrase. Ignore trailing line breaks.
        const point=draft.slice(0,caret).trimEnd().length;
        const at=marks.findLastIndex(mark=>{
          const start=Number(mark.dataset.start);
          return start===caret||(start<=point&&point<=start+mark.textContent.length);
        });
        if(at>=0)index=at;
      }
      focusPhrase(index);
    }
    answer.addEventListener('toggle',()=>showAnswer());
    onEditor('input',event=>{
      // Replacing a final price can leave the last line clipped on small screens.
      if(recheck.hidden||composing||event.isComposing||document.activeElement!==editor||
        !(event.data?.length>1)||!event.inputType?.startsWith('insert')||editor.selectionStart!==editor.value.length)return;
      editor.scrollTop=editor.scrollHeight;
    });
    onDraftAction(recheck,()=>editor.value,()=>{
      if(recheck.hidden||!recheck.getClientRects().length||activeThread!=='2'||body.dataset.view!=='dialogues'||
        composing||interruptedReplacement()||ideasOrigin)return;
      const caret=editor.selectionDirection==='backward'?editor.selectionStart:editor.selectionEnd;
      view('ideas');
      if(!fares?.note()){
        // The edit may have removed the last claim. Show the comparison alone.
        const details=document.getElementById('m3-fares');
        details.open=true;
        details.tabIndex=-1;
        details.focus({preventScroll:true});
        details.scrollIntoView({block:'nearest'});
        return;
      }
      answer.open=true;
      showAnswer(caret);
      reply.focus({preventScroll:true});
    });
    const add=document.createElement('button');
    add.type='button';
    add.textContent='Добавить выбранное';
    add.setAttribute('aria-controls',editor.id);
    add.setAttribute('aria-describedby',status.id);
    const both=document.createElement('button');
    both.type='button';
    both.className='m3-add-both';
    both.textContent='Добавить вопрос и варианты';
    both.setAttribute('aria-controls',editor.id);
    both.setAttribute('aria-describedby',status.id+' '+question.id);
    const questionPreview=document.createElement('small');
    questionPreview.setAttribute('aria-hidden','true');
    both.append(questionPreview);
    const edit=document.createElement('button');
    edit.type='button';
    edit.textContent='Редактировать черновик';
    edit.setAttribute('aria-controls',editor.id);
    edit.setAttribute('aria-describedby',title.id+' '+status.id);
    card.append(title,question,note,action,options);
    const fares=setupFares(options);
    empty.before(card);
    let addition='',selected='',combined='';
    function suffix(text,draft){
      return (draft&&!draft.endsWith('\n')?'\n':'')+text;
    }
    // Compare whole lines, ignoring list formatting but preserving qualifiers.
    function optionKey(line){
      return normalize(line.trim().replace(/^(?:[•◦▪*–—-]|\d{1,3}[.)])\s+/u,'')
        .replace(/[.;]$/,'').trimEnd().replace(/\s+/g,' '));
    }
    // Keep unfinished selections discoverable without copying their text into
    // the list or making them searchable as part of a conversation.
    options.id='m3-options';
    options.tabIndex=-1;
    options.setAttribute('aria-describedby',title.id);
    const selections=new Map(threads.map(row=>{
      const id=row.dataset.demoThread;
      const slot=document.createElement('div');
      slot.className='m3-thread-slot';
      const badge=document.createElement('button');
      badge.type='button';
      badge.className='m3-pending';
      badge.id='m3-pending-'+id;
      badge.hidden=true;
      badge.setAttribute('aria-controls',options.id);
      row.before(slot);
      slot.append(row,badge);
      badge.addEventListener('click',()=>{
        if(body.dataset.view!=='dialogues'||row.hidden||badge.hidden||composing||!badge.getClientRects().length)return;
        ideasOrigin={id,row,badge,top:threadList.scrollTop};
        view('ideas');
        options.focus({preventScroll:true});
        options.scrollIntoView({block:'nearest'});
      });
      return [id,{badge,row,choices:new Map(),count:0}];
    }));
    function setCount(state,count){
      if(state.count===count)return;
      state.count=count;
      state.badge.hidden=!count;
      const {badge,row}=state;
      badge.textContent=count?'Идеи · '+count:'';
      if(count){
        const [name,channel]=examples[row.dataset.demoThread];
        badge.setAttribute('aria-label',badge.textContent+' — '+name+' · '+channel);
        row.setAttribute('aria-describedby',badge.id);
      }else{
        badge.removeAttribute('aria-label');
        row.removeAttribute('aria-describedby');
      }
    }
    function missingOptions(choices,draft){
      // A mention in a question is not a previously inserted list item.
      const pending=new Map(choices);
      if(pending.size&&draft.length>=minOptionLength){
        for(const line of draft.split('\n')){
          if(line.length<minOptionLength)continue;
          pending.delete(optionKey(line));
          if(!pending.size)break;
        }
      }
      return pending;
    }
    function refreshCount(event){
      const state=selections.get(activeThread);
      if(!state.choices.size||(body.dataset.view==='ideas'&&(!ideasOrigin||ideasOrigin.id===activeThread)))return;
      if(event.type==='input'&&(composing||event.isComposing))return;
      setCount(state,missingOptions(state.choices,editor.value).size);
    }
    for(const type of ['input','compositionend','blur'])onEditor(type,refreshCount);
    function updateOptions({id,draft}=ideaContext()){
      const state=selections.get(id);
      // The checkboxes change more often than the draft. Compare all options once
      // per snapshot, but read the live selection again before every insertion.
      const choices=choicesByThread[id];
      if(optionPreview?.draft!==draft||optionPreview.id!==id){
        clearSteps();
        const missing=missingOptions(choices,draft);
        optionPreview={id,draft,missing};
        for(const [key,{input,marker}] of choices){
          const present=!missing.has(key);
          marker.textContent=present?'В черновике':'';
          if(present)input.setAttribute('aria-describedby',marker.id);
          else input.removeAttribute('aria-describedby');
        }
      }
      // Map keeps the manager's selection order across renders. Rechecking
      // an option moves it to the end without reordering the checkboxes.
      for(const [key,choice] of choices){
        if(choice.input.checked)state.choices.set(key,choice);
        else state.choices.delete(key);
      }
      const checked=state.choices.size;
      const fresh=[];
      for(const [key,choice] of state.choices){
        if(optionPreview.missing.has(key))fresh.push(choice);
      }
      setCount(state,fresh.length);
      const list=fresh.map(choice=>'• '+choice.text).join('\n');
      const text=suffix(list,draft);
      const fits=draft.length+text.length<=editor.maxLength;
      add.disabled=!fresh.length||!fits;
      selected=add.disabled?'':text;
      // The question already includes its leading separator or completes a prefix.
      const together=addition+'\n'+list;
      combined=addition&&fresh.length&&draft.length+together.length<=editor.maxLength?together:'';
      both.hidden=!combined;
      answer.hidden=!selected&&!fares?.note();
      caption.textContent=!selected?'Сверить черновик':combined?'Посмотреть ответ с вопросом и вариантами':'Посмотреть ответ с вариантами';
      if(answer.open)showAnswer();
      const preview=combined?question.textContent:'';
      if(questionPreview.textContent!==preview)questionPreview.textContent=preview;
      // The question may already offer a return without inserting any text.
      const canOpen=!action.hidden&&!addition;
      edit.hidden=canOpen||!checked||!add.disabled||!draft;
      // The recipient and question can scroll out of view on a short screen.
      const partial=fresh.length<checked;
      const count=partial?'Добавим '+fresh.length+' из '+checked:'Выбрано '+checked;
      const summary=!checked?'Выберите один или несколько вариантов.':
        !fresh.length?'Выбранное уже в черновике.':
        !fits?'Не хватает места в черновике.':title.textContent+' · '+count+'\n'+list;
      if(status.textContent!==summary)status.textContent=summary;
    }
    function render(context,hint,blocked){
      const {id,draft}=context;
      // A quote limits the question, not a list already started for this chat.
      // Keep the last unchecked option in place while the manager edits the list.
      const group=groups[id];
      const choosing=group.contains(document.activeElement)||group.querySelector('input:checked');
      card.hidden=blocked||(!hint&&!choosing);
      empty.hidden=!card.hidden;
      fares?.render(context,!card.hidden&&!!hint);
      if(card.hidden)return closeAnswerPreview();
      const [name,channel]=examples[id];
      title.textContent=name+' · '+channel;
      const hideQuestion=!hint;
      const changed=group.parentNode!==options||question.hidden!==hideQuestion;
      question.hidden=note.hidden=action.hidden=hideQuestion;
      question.textContent=hint;
      if(group.parentNode!==options)options.replaceChildren(legend,group,status,answer,add,' ',both,' ',edit);
      if(changed)card.closest('.m3-ideas').scrollTop=0;
      if(hideQuestion){addition='';updateOptions(context);return}
      const tail=questionTail(hint,draft,id);
      const used=!tail&&hasQuestion(hint,draft,id);
      const text=tail||suffix(hint,draft);
      const fits=draft.length+text.length<=editor.maxLength;
      addition=!used&&fits?text:'';
      note.textContent=used?'Вопрос уже в черновике.':!fits?'Не хватает места в черновике.':'Демопример · не отправляется';
      action.textContent=!addition?'Открыть черновик':tail?'Дополнить вопрос':draft?'Добавить в конец черновика':'В черновик';
      updateOptions(context);
    }
    function openDraft(text){
      if(body.dataset.view!=='ideas'||card.hidden||composing)return;
      const recipient=ideasOrigin?.row;
      if(recipient&&recipient.dataset.demoThread!==ideasOrigin.id)return;
      if(!recipient)keepChatVisible();
      view('dialogues');
      if(recipient)openThread(recipient);
      appendPrompt(text);
    }
    onDraftAction(action,()=>addition,()=>{
      if(body.dataset.view!=='ideas'||card.hidden||action.hidden||composing)return;
      const offered=addition;
      renderPrompts();
      if(!action.hidden&&offered===addition)openDraft(offered);
    });
    edit.addEventListener('click',()=>{if(!edit.hidden)openDraft('')});
    options.addEventListener('change',()=>updateOptions());
    function insertOptions(withQuestion){
      if(body.dataset.view!=='ideas'||card.hidden||composing||groups[ideaContext().id].parentNode!==options)return;
      if(withQuestion?both.hidden:add.disabled)return;
      // Recheck the actual text and choices, even when the count did not change.
      const offered=withQuestion?combined:selected;
      if(withQuestion)renderPrompts();
      else updateOptions();
      if(offered&&offered===(withQuestion?combined:selected))openDraft(offered);
    }
    onDraftAction(add,()=>selected,()=>insertOptions(false));
    onDraftAction(both,()=>combined,()=>insertOptions(true));
    addEventListener('pagehide',()=>{
      closeAnswerPreview();
      optionPreview=null;
      for(const choices of choicesByThread)for(const {input,marker} of choices.values()){
        input.checked=false;
        input.removeAttribute('aria-describedby');
        marker.textContent='';
      }
      for(const state of selections.values()){
        state.choices.clear();
        setCount(state,0);
      }
    });
    return render;
  }
  const renderIdea=setupIdea();

  // This deliberately handles one two-part demo message, never the live inbox.
  const reminder=document.getElementById('m3-question-reminder');
  function baggageAnswered(draft){
    // Only accept direct answers. A question or a transfer allowance is inconclusive.
    return draft.split(/[.!;\n]+/).some(sentence=>{
      if(sentence.includes('?'))return false;
      return sentence.split(',').some(part=>{
        if(/трансфер|автобус|машин|ручной\s+багаж|багаж\s+ручной/.test(part))return false;
        return /(?:^|[^а-я])багаж(?:\s+\d{1,2}\s*кг)?\s+(?:не\s+)?(?:включен[аоы]?|входит|оплачивается)(?![а-я]|\s+ли(?![а-я]))/.test(part)||
          /(?:^|[^а-я])(?:включен[аоы]?|входит)\s+багаж(?![а-я])/.test(part)||
          /(?:^|[^а-я])за багаж (?:нужно )?доплатить(?![а-я])/.test(part);
      });
    });
  }
  function renderReminder(blocked){
    if(!reminder)return;
    const question='А багаж входит?';
    let quote='';
    if(!blocked&&(replyTo===null||replyTo===2)&&examples[activeThread][4].endsWith(question)){
      const draft=editor.value.toLowerCase().replace(/ё/g,'е');
      if(/(?:^|[^а-я])(?:пляж|мор[еюя](?![а-я])|первой линии)/.test(draft)&&!baggageAnswered(draft)){
        quote='«'+question+'»';
      }
    }
    if(reminder.textContent!==quote)reminder.textContent=quote;
    if(reminder.hidden===!!quote)reminder.hidden=!quote;
  }

  // Keep these examples out of the searchable transcript until explicitly inserted.
  function setupPrompts(){
    if(!editor||!composer)return;
    const suggestions=[
      'Сколько лет будет ребёнку на дату вылета?',
      'Из какого города планируете вылет?',
      'Сколько минут готовы идти до пляжа?'
    ];
    const fallback=editor.placeholder;
    const row=document.createElement('div');
    row.className='m3-draft-row';
    const insert=document.createElement('button');
    insert.type='button';
    let offered='',offeredDraft='';
    let caretAtEnd=false;
    const atEnd=()=>editor.selectionStart===editor.value.length&&editor.selectionEnd===editor.value.length;
    insert.setAttribute('aria-controls',editor.id);
    editor.before(row);
    row.append(editor,insert);
    function render(){
      const blocked=composing||!!interruptedReplacement();
      renderReminder(blocked);
      const prompt=!blocked&&(replyTo===null||replyTo===2)?suggestions[activeThread]:'';
      if(body.dataset.view==='ideas'){
        const context=ideaContext();
        const paused=blocked&&context.id===activeThread;
        const hint=!paused&&(context.quote===null||context.quote===2)?suggestions[context.id]:'';
        renderIdea?.(context,hint,paused);
      }
      caretAtEnd=atEnd();
      const tail=caretAtEnd?questionTail(prompt):'';
      const hint=editor.value?'':prompt;
      offered=editor.value.length+tail.length<=editor.maxLength?tail:'';
      offeredDraft=offered?editor.value:'';
      if(!hint&&!offered&&insert.hidden)return;
      const placeholder=hint||fallback;
      if(editor.placeholder!==placeholder)editor.placeholder=placeholder;
      insert.hidden=!hint&&!offered;
      // WebKit can drop a tap if blur replaces the button's text node.
      const label=offered?'…'+offered:'Вставить';
      if(insert.textContent!==label)insert.textContent=label;
      insert.classList.toggle('m3-complete',!!offered);
      if(offered&&!insert.hasAttribute('aria-label')){
        insert.setAttribute('aria-label','Дополнить вопрос');
        insert.setAttribute('aria-keyshortcuts','ArrowRight');
        insert.title='Дополнить вопрос стрелкой → в конце черновика';
      }else if(!offered){
        insert.removeAttribute('aria-label');
        insert.removeAttribute('aria-keyshortcuts');
        insert.removeAttribute('title');
      }
      const description=offered?prompt:hint;
      if(insert.getAttribute('aria-description')!==description)insert.setAttribute('aria-description',description);
    }
    for(const type of ['compositionstart','compositionend','input','blur'])onEditor(type,render);
    document.addEventListener('selectionchange',()=>{
      if(document.activeElement===editor&&caretAtEnd!==atEnd())render();
    });
    insert.addEventListener('focus',keepChatVisible);
    function currentPrompt(){
      if(body.dataset.view!=='dialogues'||insert.hidden||composing||interruptedReplacement()||(replyTo!==null&&replyTo!==2))return '';
      const hint=suggestions[activeThread];
      if(!offered)return editor.value?'':hint;
      return atEnd()&&editor.value===offeredDraft&&offered===questionTail(hint)
        &&editor.value.length+offered.length<=editor.maxLength?offered:'';
    }
    onDraftAction(insert,()=>offered,()=>{
      const text=currentPrompt();
      if(text)appendPrompt(text);
    });
    onEditor('keydown',event=>{
      if(event.key!=='ArrowRight'||event.defaultPrevented||event.repeat||event.isComposing||event.keyCode===229
        ||event.shiftKey||event.ctrlKey||event.altKey||event.metaKey||document.activeElement!==editor
        ||!offered||!currentPrompt()||!insert.getClientRects().length
        ||insert.checkVisibility?.({visibilityProperty:true,opacityProperty:true})===false)return;
      event.preventDefault();
      // End the previous typing transaction before appendPrompt restores the caret.
      editor.setSelectionRange(0,0);
      appendPrompt(offered);
    });
    return render;
  }
  const renderPrompts=setupPrompts();

  // The three slots are stable only in these fixed demo transcripts. A live
  // reply must refer to an authorized message, never its position in a list.
  function setupReplies(){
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
    function onReply(button,activate){
      button.addEventListener('focus',keepChatVisible);
      onDraftAction(button,()=>replyTo,()=>{
        // Opening the compact list hides the chat without changing its draft.
        if(button.getClientRects().length)activate();
      });
    }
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
      const arrow=document.createElementNS('http://www.w3.org/2000/svg','svg');
      arrow.setAttribute('viewBox','0 0 24 24');
      arrow.setAttribute('aria-hidden','true');
      const path=document.createElementNS(arrow.namespaceURI,'path');
      path.setAttribute('d','M9 5 3 11l6 6M3 11h10c5 0 8 3 8 8');
      arrow.append(path);
      action.append(arrow);
      onReply(action,()=>choose(index));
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
      renderPrompts();
    }
    function choose(index){
      const atEnd=scroller.scrollHeight-scroller.scrollTop-scroller.clientHeight<=1;
      rememberSelection();
      if(replyTo!==index){draftRevision++;hideRecheck()}
      replyTo=index;
      render();
      editor.focus({preventScroll:true});
      if(atEnd)scroller.scrollTop=scroller.scrollHeight;
    }
    onReply(quote,()=>{
      const action=actions[replyTo];
      if(!action)return;
      rememberSelection();
      action.focus({preventScroll:true});
      action.parentElement.scrollIntoView({block:'nearest'});
    });
    onReply(cancel,()=>choose(null));
    render();
    return render;
  }
  const renderReply=setupReplies();

  // Measure only on explicit navigation or collapse, never while typing.
  // Keep the suffix in the line flow so a word can still wrap at the caret.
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
    if(recheck)toggle.before(recheck);
    function render(){
      toggle.textContent=expanded?'Свернуть':'Развернуть';
      toggle.setAttribute('aria-label',toggle.textContent+' редактор');
      toggle.setAttribute('aria-expanded',String(expanded));
      editor.classList.toggle('m3-expanded',expanded);
    }
    onEditor('input',()=>{compactAnchor=null});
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

  let indexDraft;
  function switchDraft(next){
    const interrupted=interruptedReplacement();
    // Returning from the mobile list may reopen the same chat after blur.
    // Replace the old control too, so a delayed IME commit cannot reach it.
    if(next===activeThread && (!interrupted || composing))return;
    if(editor){
      rememberSelection();
      // Index the exact snapshot we save, including late edits after blur.
      const saved=interrupted || {value:editor.value,selection:pendingSelection};
      indexDraft?.(saved.value);
      drafts.set(activeThread,{...saved,replyTo,expanded,compactAnchor});
      const draft=drafts.get(next);
      resetEditor(draft?.value??'');
      replyTo=draft?.replyTo??null;
      expanded=draft?.expanded??false;
      compactAnchor=draft?.compactAnchor??null;
      renderEditorSize?.();
      pendingSelection=draft?.selection??null;
      if(pendingSelection)editor.setSelectionRange(...pendingSelection);
    }
    hideRecheck();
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

  function view(value,origin=null){
    if(!['dialogues','ideas'].includes(value))return;
    const previous=body.dataset.view;
    if(previous!==value){draftRevision++;hideRecheck()}
    if(previous==='dialogues'&&value==='ideas'){
      rememberReadingPosition();
      // Navigation can precede blur. Let the IME commit before Ideas reads the draft.
      if(composing && interruptedReplacement())editor.blur();
      switchDraft(activeThread);
      rememberSelection();
    }
    if(value==='dialogues'){closeAnswerPreview?.();ideasOrigin=null;optionPreview=null}
    showPanel(value);
    // Show the new recipient at the top once the Ideas pane can scroll.
    if(value==='ideas')renderPrompts?.();
    if(previous==='ideas'&&value==='dialogues'){
      // Only navigation back from the list shortcut restores the source.
      // Explicit draft actions keep the selected recipient.
      if(origin){
        const {row,badge,top}=origin;
        compactChatForEditor=false;
        body.dataset.mobile='list';
        restoreReadingPosition();
        threadList.scrollTop=top;
        const target=row.hidden?search:badge.hidden?row:badge;
        target.focus({preventScroll:true});
      }else if(scroller.clientHeight>0)restoreReadingPosition();
    }
  }
  for(const button of buttons)button.addEventListener('click',()=>view(button.dataset.view,ideasOrigin));

  let highlightMessages,revealHit;
  function openThread(button,reveal=false){
    const next=button.dataset.demoThread;
    if(!/^[012]$/.test(next))return;
    const row=examples[Number(next)];
    if(!row)return;
    rememberReadingPosition();
    const changed=next!==activeThread;
    switchDraft(next);
    for(const thread of threads)thread.setAttribute('aria-pressed',String(thread===button));
    chatName.textContent=row[0];
    if(changed)for(const [id,value] of [['m3-chat-avatar',row[0][0]],['m3-chat-channel',row[1]],['m3-msg-in',row[2]],['m3-msg-out',row[3]],['m3-msg-last',row[4]]])document.getElementById(id).textContent=value;
    compactChatForEditor=false;
    body.dataset.mobile='chat';
    restoreReadingPosition();
    if(changed)highlightMessages?.();
    if(reveal)revealHit?.();
    // On a single-pane layout the newly hidden row cannot hold focus.
    if(button.getClientRects().length===0)chatName.focus({preventScroll:true});
  }
  // The compact chat also hides the list without changing the active tab.
  const listVisible=()=>body.dataset.view==='dialogues'&&threadList.checkVisibility?.()!==false;
  for(const button of threads)button.addEventListener('click',()=>{
    if(!button.hidden&&listVisible())openThread(button,true);
  });
  let resetThreadList;
  if(search){
    const status=document.getElementById('m3-search-status');
    // Never expose intermediate IME text to the list, even when the query changes.
    const confirmedDrafts=new Map();
    const draftFilter=document.createElement('button');
    draftFilter.type='button';
    draftFilter.className='m3-draft-filter';
    draftFilter.textContent='Черновики';
    draftFilter.hidden=true;
    draftFilter.setAttribute('aria-pressed','false');
    threadList.querySelector('h1').after(draftFilter);
    const records=new Map(threads.map(row=>{
      const id=row.dataset.demoThread;
      if(editor){
        row.setAttribute('aria-keyshortcuts','ArrowRight');
        row.title='Enter — открыть диалог, → — перейти к черновику';
      }
      const caption=row.querySelector('.m3-thread-copy span');
      return [id,{id,row,caption,missing:[],preview:caption.textContent,text:normalize(examples[id].join(' ')+' '+caption.textContent)}];
    }));
    let terms=[],visible=records.size,draftsOnly=false;
    const messages=['m3-msg-in','m3-msg-out','m3-msg-last'].map(id=>document.getElementById(id));
    const navigation=document.createElement('div');
    navigation.className='m3-matches';
    navigation.setAttribute('role','group');
    navigation.setAttribute('aria-label','Совпадения в переписке');
    navigation.hidden=true;
    const position=document.createElement('span');
    position.setAttribute('role','status');
    let hits=[],current=-1,preferred=0;
    function selectHit(index,reveal){
      if(!hits.length)return;
      if(index!==current){
        hits[current]?.removeAttribute('aria-current');
        current=index;
        hits[current].setAttribute('aria-current','true');
        if(!navigation.hidden)position.textContent=(index+1)+' из '+hits.length;
      }
      if(reveal)hits[index].scrollIntoView({block:'nearest',inline:'nearest'});
    }
    function stepButton(step,label){
      const button=document.createElement('button');
      button.type='button';
      button.textContent=step<0?'↑':'↓';
      button.setAttribute('aria-label',label);
      button.title=label;
      button.addEventListener('focus',keepChatVisible);
      button.addEventListener('click',()=>{
        if(!navigation.hidden&&navigation.getClientRects().length){
          selectHit((current+step+hits.length)%hits.length,true);
        }
      });
      return button;
    }
    navigation.append(position,stepButton(-1,'Предыдущее совпадение'),stepButton(1,'Следующее совпадение'));
    chatName.closest('.m3-chat-head').append(navigation);
    highlightMessages=()=>{
      // Only the fixed transcript is rendered. Treat search terms as literal text.
      const record=records.get(activeThread);
      hits=[];
      preferred=0;
      current=-1;
      for(const [messageIndex,bubble] of messages.entries()){
        const text=bubble.textContent;
        const ranges=[];
        if(!record.row.hidden&&terms.length){
          const folded=normalize(text);
          for(const term of terms){
            for(let i=folded.indexOf(term);i>=0;i=folded.indexOf(term,i+1)){
              ranges.push([i,i+term.length]);
            }
          }
        }
        if(!ranges.length){
          if(bubble.childElementCount)bubble.textContent=text;
          continue;
        }
        ranges.sort((a,b)=>a[0]-b[0]);
        const parts=[];
        let cursor=0;
        for(let i=0;i<ranges.length;i++){
          let [start,end]=ranges[i];
          while(i+1<ranges.length&&ranges[i+1][0]<end)end=Math.max(end,ranges[++i][1]);
          const mark=document.createElement('mark');
          mark.textContent=text.slice(start,end);
          // A name in an earlier reply can precede the actual snippet in the list.
          if(record.hit?.messageIndex===messageIndex&&start<=record.hit.start&&record.hit.start<end){
            preferred=hits.length;
          }
          hits.push(mark);
          parts.push(text.slice(cursor,start),mark);
          cursor=end;
        }
        bubble.replaceChildren(...parts,text.slice(cursor));
      }
      navigation.hidden=hits.length<2;
      if(navigation.hidden)position.textContent='';
      selectHit(preferred,false);
    };
    // Keep the reading position for draft matches and returns from Ideas.
    revealHit=()=>{
      if(terms.length&&!records.get(activeThread).missing.length){
        selectHit(preferred,true);
      }
    };
    // Use only the fixed messages for snippets. A draft keeps its private label.
    function previewHit(id){
      const [name,channel,...messages]=examples[id];
      const identity=normalize(name+' '+channel);
      const words=terms.filter(term=>!identity.includes(term));
      if(!words.length)return;
      for(const [messageIndex,text] of messages.entries()){
        const folded=normalize(text);
        let start=text.length,length=0;
        for(const term of words){
          const index=folded.indexOf(term);
          if(index>=0&&(index<start||(index===start&&term.length>length))){
            start=index;
            length=term.length;
          }
        }
        if(length)return {text,start,length,messageIndex};
      }
    }
    function updateRow({id,row,caption,preview,missing,hit}){
      const hasDraft=confirmedDrafts.has(id);
      const searchable=missing.length?normalize(confirmedDrafts.get(id)??''):'';
      const hidden=(draftsOnly&&!hasDraft)||!missing.every(term=>searchable.includes(term));
      if(row.hidden!==hidden){
        row.hidden=hidden;
        visible+=hidden?-1:1;
      }
      caption.classList.toggle('m3-draft-marker',hasDraft);
      if(!hidden&&!hasDraft&&hit){
        const {text,start,length}=hit;
        const mark=document.createElement('mark');
        mark.textContent=text.slice(start,start+length);
        // Keep late hits visible even when the row truncates the message.
        caption.replaceChildren(start>8?'…':text.slice(0,start),mark,text.slice(start+length));
      }else{
        const label=!hidden&&missing.length?'Найдено в черновике':hasDraft?'Черновик':preview;
        if(caption.childElementCount||caption.textContent!==label)caption.textContent=label;
      }
    }
    function updateStatus(){
      const message=visible?'':'Диалоги не найдены';
      if(status.textContent!==message)status.textContent=message;
    }
    function filterThreads(queryChanged=true){
      const row=records.get(activeThread).row;
      const hidden=row.hidden;
      records.forEach(updateRow);
      if(queryChanged||hidden!==row.hidden)highlightMessages();
      updateStatus();
    }
    let searchComposing=false,appliedSearch='';
    function commitSearch(){
      // Final input can repeat compositionend. Skip parsing unchanged queries.
      const value=search.value;
      if(value===appliedSearch)return;
      appliedSearch=value;
      // Result ordering and snippet priority depend on the transcript, not word order.
      const next=new Set(normalize(value).match(/\S+/g));
      if(next.size===terms.length&&terms.every(term=>next.has(term)))return;
      terms=[...next];
      // Only terms absent from the fixed transcript depend on subsequent edits.
      for(const record of records.values()){
        record.missing=terms.filter(term=>!record.text.includes(term));
        record.hit=terms.length?previewHit(record.id):null;
      }
      filterThreads();
    }
    function showDraftsOnly(value,queryChanged=false){
      draftsOnly=value;
      draftFilter.setAttribute('aria-pressed',String(value));
      filterThreads(queryChanged);
    }
    indexDraft=value=>{
      const previous=confirmedDrafts.get(activeThread);
      if(previous===value)return;
      const hasDraft=!!value.trim();
      const record=records.get(activeThread);
      if(hasDraft)confirmedDrafts.set(activeThread,value);
      else if(!confirmedDrafts.delete(activeThread))return;
      if(hasDraft&&previous!==undefined){
        if(!record.missing.length)return;
      }else{
        draftFilter.hidden=!confirmedDrafts.size;
        // Removing the final draft restores the search results without moving editor focus.
        if(draftsOnly&&!confirmedDrafts.size)return showDraftsOnly(false);
      }
      const hidden=record.row.hidden;
      updateRow(record);
      if(hidden!==record.row.hidden)highlightMessages();
      if(terms.length||draftsOnly)updateStatus();
    };
    const updateDraft=()=>indexDraft(editor.value);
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
    function finishSearch(){
      searchComposing=false;
      commitSearch();
    }
    search.addEventListener('compositionstart',()=>{searchComposing=true});
    search.addEventListener('input',event=>{
      // Some keyboards only signal composition on input, before an unflagged Enter.
      if(event.isComposing)searchComposing=true;
      if(!searchComposing)commitSearch();
    });
    search.addEventListener('compositionend',finishSearch);
    // A keyboard may close without sending compositionend.
    search.addEventListener('blur',finishSearch);
    onEditor('input',event=>{if(!composing&&!event.isComposing&&!interruptedReplacement())updateDraft()});
    // Some IMEs blur before compositionend. Use the actual field, never late event data.
    onEditor('compositionend',updateDraft);
    onEditor('blur',()=>{
      if(!interruptedReplacement())updateDraft();
    });
    resetThreadList=()=>{
      searchComposing=false;
      appliedSearch=search.value='';
      terms=[];
      for(const record of records.values()){record.missing=[];record.hit=null}
      confirmedDrafts.clear();
      draftFilter.hidden=true;
      showDraftsOnly(false,true);
    };
    threadList.addEventListener('keydown',event=>{
      if(event.isComposing||event.altKey||event.metaKey||event.ctrlKey||event.shiftKey)return;
      const {key,target}=event;
      if(key==='ArrowRight'){
        // Leave caret navigation in search and the separate Ideas button alone.
        if(!editor||event.repeat||event.keyCode===229||target!==document.activeElement||
          !threads.includes(target)||target.hidden||!listVisible())return;
        event.preventDefault();
        openThread(target,true);
        editor.focus();
        return;
      }
      if(!['Escape','Enter','ArrowDown','ArrowUp'].includes(key)||!listVisible())return;
      // The IME can deliver a confirming key without the composing flag.
      if(target===search){
        if(searchComposing||event.keyCode===229)return;
        if(key!=='Escape')commitSearch();
      }
      if(key==='Escape'&&event.repeat){event.preventDefault();return}
      const matches=threads.filter(row=>!row.hidden);
      if(key==='Escape'&&(search.value||appliedSearch||draftsOnly)){
        event.preventDefault();
        if(search.value||appliedSearch){
          search.value='';
          commitSearch();
        }else showDraftsOnly(false);
        search.focus();
      }else if(target===search&&key==='Enter'){
        event.preventDefault();
        if(!matches.length||event.repeat)return;
        matches[0].focus();
        openThread(matches[0],true);
      }else if(key==='ArrowDown'||key==='ArrowUp'){
        const order=[search,...matches];
        const current=target.classList.contains('m3-pending')?target.previousElementSibling:target;
        const index=target===draftFilter?0:order.indexOf(current);
        if(index<0)return;
        event.preventDefault();
        order[index+(key==='ArrowDown'?1:-1)]?.focus();
      }
    });
    document.querySelector('.m3-search').hidden=false;
  }
  document.querySelector('.m3-back').addEventListener('click',()=>{
    hideRecheck();
    rememberSelection();
    rememberReadingPosition();
    compactChatForEditor=false;
    body.dataset.mobile='list';
    const active=threads.find(t=>t.getAttribute('aria-pressed')==='true');
    if(active?.hidden)search?.focus();
    else active?.focus({preventScroll:true});
  });
  document.addEventListener('keydown',event=>{
    if(event.key!=='Escape'||event.isComposing||event.repeat)return;
    if(menu.open){menu.open=false;menu.querySelector('summary').focus()}
    else if(ideasOrigin&&!composing){
      event.preventDefault();
      view('dialogues',ideasOrigin);
    }
  });
  addEventListener('pagehide',()=>{
    ideasOrigin=null;
    drafts.clear();
    if(editor)resetEditor('');
    replyTo=null;
    renderReply?.();
    expanded=false;
    compactAnchor=null;
    renderEditorSize?.();
    readingPositions.clear();
    pendingSelection=null;
    enteringSelection=null;
    resetThreadList?.();
    hideRecheck();
    clearFares?.();
  });
})();
