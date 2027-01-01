import {createManager3Reader,bindManager3Lifetime,parseMessageTime,boundedManagerRead} from './manager3-reader.mjs';
import {watchManagerSession} from './manager3-session.mjs';

const channel = {max:'MAX', website:'Сайт', telegram:'Telegram'};
const sender = {manager:'Менеджер',customer:'Клиент',bot:'Бот',ai:'Ассистент',system:'Событие',other:'Сообщение'};
// A copied price can use narrow or non-breaking spaces. Keep line breaks
// and require a separator so separate numbers cannot turn into one amount.
const horizontalGap = /[ \t\u00a0\u2009\u202f]+/g;
// Treat copied hyphens alike, keeping dashes and the mathematical minus distinct.
const hyphen = /[-\u2010\u2011]/g;
// Compose copied Russian letters before comparing prefixes. Other accents stay literal.
const russianPair = /и\u0306|е\u0308/gi;
const canonical = s => s.replace(horizontalGap,' ').replace(hyphen,'-')
  .replace(russianPair,pair=>pair.normalize('NFC'));
const searchPhrase = s => canonical(s.trim());
// Highlight the complete original letter. Plain и must not match half of й.
function russianLetter(letter) {
  switch (letter.toLowerCase()) {
    case 'и': return 'и(?!\u0306)';
    case 'й': return '(?:й|и\u0306)';
    default: return '(?:ё|е\u0308|е(?!\u0308))';
  }
}
// Lowercasing a Greek prefix can produce final ς before the rest of the word is typed.
const normalize = s => searchPhrase(s).toLocaleLowerCase('ru').replaceAll('ё','е').replaceAll('ς','σ');

// Some keyboards omit isComposing on intermediate input and navigation keys.
// Keep the two searches independent and leave candidate selection to the IME.
function bindSearch(input, commit) {
  let composing=false;
  input.addEventListener('compositionstart',()=>{composing=true;});
  input.addEventListener('keydown',event=>{
    // Keep an unflagged IME cancellation out of the document settings handler.
    // Native candidate selection must still receive Escape.
    if (composing && event.key==='Escape') event.stopPropagation();
  });
  input.addEventListener('input',event=>{
    if (event.isComposing) composing=true;
    if (!composing) commit();
  });
  function finish() {
    composing=false;
    commit();
  }
  input.addEventListener('compositionend',finish);
  // Some keyboards close without sending compositionend. Reconcile the field
  // before focus returns so navigation cannot act on the previous results.
  input.addEventListener('blur',()=>{if (composing) finish();});
  return () => composing;
}

// Subscribe before the first request. Tests and offline demos can provide a synchronous source.
export function mountManager3Inbox(root, {currentSession,readInbox,readIdeas,readConversation,readAttachment,changeDeferral,sessionEvents,connect}) {
  const doc=root.ownerDocument, page=doc.defaultView;
  function el(tag,cls,value) {
    const node=doc.createElement(tag);
    node.className=cls;
    if (value !== undefined) node.textContent=value;
    return node;
  }
  function button(cls,label,run) {
    const node=el('button',cls,label);
    node.type='button';
    node.addEventListener('click',run);
    return node;
  }
  function icon(path) {
    const ns='http://www.w3.org/2000/svg';
    const svg=doc.createElementNS(ns,'svg'), line=doc.createElementNS(ns,'path');
    svg.setAttribute('viewBox','0 0 24 24');
    svg.setAttribute('aria-hidden','true');
    line.setAttribute('d',path);
    svg.append(line);
    return svg;
  }
  const shell=el('section','m3in'), side=el('aside','m3in-side'), chat=el('section','m3in-chat');
  const nav=doc.querySelector('.m3-nav');
  let ideas=doc.body.dataset.view==='ideas';
  let perspective=null, readPerspectives, readPerspectiveReason;
  const bar=el('header','m3in-bar'), title=el('h2','m3in-queue','Диалоги');
  title.hidden=ideas;
  const reload=button('m3in-refresh','Обновить',event=>{
    if (event.detail>1) return;
    if (hasIdeasPage() && !pendingDecision) {
      if (feedRequest || reload.hasAttribute('aria-busy')) return;
      reload.setAttribute('aria-busy','true');
      page.clearTimeout(feedTimer);
      return updateFeed(false);
    }
    loadList();
  });
  const channelFilter=el('select','m3in-channel');
  channelFilter.setAttribute('aria-label','Канал загруженных диалогов');
  channelFilter.hidden=true;
  channelFilter.autocomplete='off';
  let queuedOpen=null;
  let selectedChannel='';
  for (const [value,label] of [['','Все каналы'],...Object.entries(channel)]) {
    const option=el('option','',label);
    option.value=value;
    channelFilter.append(option);
  }
  channelFilter.addEventListener('change',()=>{
    if (closed || search.disabled || channelFilter.hidden || root.hidden || doc.hidden) return;
    cancelOpen();
    selectedChannel=channelFilter.value;
    renderRows();
  });
  reload.prepend(icon('M20 6v5h-5 M20 11a8 8 0 1 0-2 6'));
  bar.append(title,channelFilter,reload);
  const search=el('input','m3in-search');
  search.type='search';
  search.autocomplete='off';
  let pagination;
  const feedsBox=el('div','m3in-feeds'),feedTabs=new Map();
  feedsBox.setAttribute('role','group');
  feedsBox.setAttribute('aria-label','Ленты идей');
  for (const [key,label] of Object.entries({all:'Общая',urgent:'Срочно',sale:'Продажи',watch:'Ищут сами',review:'На разбор'})) {
    const control=button('','',event=>{
      if (event.detail>1 || !pagination?.feeds || key===pagination.feeds.selected || !canChangeFeed()) return;
      stopFeed();
      pages.setAttribute('aria-busy','true');
      feedsBox.setAttribute('aria-busy','true');
      updateFeed(true,1,0,key);
    });
    control.dataset.feed=key;
    control.append(el('span','',label),el('b',''));
    feedTabs.set(key,control);
    feedsBox.append(control);
  }
  function canChangeFeed() {
    return ideas && activeFeed() && canUseList() && !pendingDecision && !sheet && !hold &&
      !composingList() && (!selected || rendered) && !pages.hasAttribute('aria-busy');
  }
  const loadMore=button('m3in-load-more','Показать ещё',()=>goToPage(1));
  function nearEnd(event) {
    const box=event.currentTarget;
    if (!feedRequest && pagination?.feeds && list.contains(loadMore) && box.scrollHeight>box.clientHeight &&
        box.scrollHeight-box.scrollTop-box.clientHeight<180) goToPage(1);
  }
  const pages=el('div','m3in-pages'), pageInfo=el('div','m3in-page-info');
  pages.setAttribute('role','group');
  pages.setAttribute('aria-label','Страницы идей');
  pageInfo.setAttribute('role','status');
  pageInfo.tabIndex=-1;
  const pageNumber=el('strong',''), totals=el('span','');
  const salesTotal=el('span','m3in-sales-total');
  pageInfo.append(pageNumber,salesTotal,totals);
  function goToPage(offset,fromCard=false) {
    if (!pagination || !canChangeFeed()) return;
    const target=offset ? pagination.page+offset : 1;
    if (target<1 || target>pagination.pages || target===pagination.page) return;
    // Supersede a poll, never the active transcript or an unfinished write.
    stopFeed();
    pages.setAttribute('aria-busy','true');
    if (pagination.feeds) loadMore.setAttribute('aria-busy','true');
    updateFeed(true,target,fromCard ? offset : 0,pagination.feeds?.selected,!!pagination.feeds);
  }
  function pageButton(cls,label,path,offset) {
    const control=button(cls,'',event=>{
      if (event.detail<=1) goToPage(offset);
    });
    control.title=label;
    control.setAttribute('aria-label',label);
    control.append(icon(path));
    return control;
  }
  const firstPage=pageButton('m3in-page-first','В начало очереди','M5 5v14 M18 5l-7 7 7 7',0);
  const prevPage=pageButton('m3in-page-prev','Предыдущая страница идей','M15 6l-6 6 6 6',-1);
  const nextPage=pageButton('m3in-page-next','Следующая страница идей','M9 6l6 6-6 6',1);
  const orderNotice=el('p','m3in-order-notice');
  orderNotice.id='m3in-order-changed';
  orderNotice.setAttribute('role','status');
  pages.append(pageInfo,firstPage,prevPage,nextPage);
  function orderChanged(old,next) {
    if (!old?.revision || !next.revision) return false;
    // Compare the same prefix on both reads, never different page lengths.
    // A server without prefix support can supply one queue-wide revision.
    if (!old.previousRevision && !next.previousRevision) return old.revision!==next.revision;
    if (old.page+1===next.page) return next.previousRevision && old.revision!==next.previousRevision;
    if (old.page-1===next.page) return old.previousRevision && old.previousRevision!==next.revision;
    return old.page===next.page && old.previousRevision && next.previousRevision &&
      old.previousRevision!==next.previousRevision;
  }
  function setPagination(next) {
    // A turn may now precede the page being reviewed. Keep the warning
    // through subsequent polls and filters until the manager sees page one.
    if (!next || next.feeds || next.page===1) {
      orderNotice.hidden=true;
      orderNotice.textContent='';
      firstPage.removeAttribute('aria-describedby');
    } else if (orderNotice.hidden && orderChanged(pagination,next)) {
      orderNotice.hidden=false;
      orderNotice.textContent='Порядок изменился. Проверьте начало очереди.';
      firstPage.setAttribute('aria-describedby',orderNotice.id);
    }
    pagination=next;
    feedsBox.hidden=!next?.feeds;
    for (const [key,control] of feedTabs) {
      control.setAttribute('aria-pressed',String(key===next?.feeds?.selected));
      control.lastChild.textContent=next?.feeds ? String(next.feeds[key]) : '';
    }
    const many=next?.pages>1 && !next.feeds;
    pages.hidden=!next;
    search.placeholder=many?'Поиск на этой странице':'Имя или сообщение';
    search.setAttribute('aria-label',many?'Поиск по идеям на этой странице':'Поиск по загруженным диалогам');
    const active=doc.activeElement;
    const number=many?'Стр. '+next.page+' из '+next.pages:'';
    const count=next?.feeds ? (next.page<next.pages?'Показано '+Math.min(next.page*100,next.total)+' из '+next.total+' · ':'')+
      'Отложено '+next.deferred : next?'Идей '+(next.total-(next.backlog??0))+' · Отложено '+next.deferred:'';
    if (pageNumber.textContent!==number) pageNumber.textContent=number;
    if (totals.textContent!==count) totals.textContent=count;
    firstPage.hidden=prevPage.hidden=nextPage.hidden=!many;
    firstPage.disabled=prevPage.disabled=!many || next.page===1;
    nextPage.disabled=!many || next.page===next.pages;
    if (pages.contains(active) && active.disabled) (next?pageInfo:search).focus({preventScroll:true});
  }
  setPagination();
  const notice=el('p','m3in-notice'), list=el('div','m3in-list');
  notice.setAttribute('role','status');
  list.addEventListener('scroll',nearEnd,{passive:true});
  side.addEventListener('scroll',nearEnd,{passive:true});
  // The page and the card pager count each person once. Urgency only adds a
  // shortcut to that admitted row, never another card or a second capability.
  const urgentBox=el('section','m3in-urgent'), urgentButtons=new Map();
  const laneLabels={sale:'Продажи',urgent:'Требуют ответа',service:'Другие задачи',watch:'Ищут сами'};
  let allUrgent=false, unownedOnly=false;
  const needsOwner=row=>row.action==='assign' && ['urgent','both'].includes(row.ideaLane);
  const unowned=button('m3in-unowned','',event=>{
    if (event.detail>1 || unowned.hidden || !canChangeFeed() || pagination?.feeds?.selected!=='urgent') return;
    unownedOnly=!unownedOnly;
    renderRows();
  });
  unowned.hidden=true;
  const waitingLabel=el('span','');
  unowned.append(icon('M3 5h18l-7 8v5l-4 2v-7z'),waitingLabel);
  // Keep the disclosure in the same keyboard sequence as the rows. A search
  // reveals its own matches without changing the manager's unfiltered choice.
  let reviewOpen=false, foldedSearch=false, reviewFilter=null;
  const reviewGroup=el('div','m3in-review'), reviewCount=el('span','');
  const reviewTotal=el('span','m3in-review-total');
  function showReviews(event,filter=null,jump=false) {
    if (event.detail>1 || closed || busy || sheet || !list.contains(reviewGroup) || !canUseList() ||
        root.hidden || doc.hidden || event.currentTarget.hidden || (connect && !doc.hasFocus())) return;
    const expand=!!filter || reviewToggle.getAttribute('aria-expanded')!=='true';
    reviewFilter=jump || filter!==reviewFilter ? filter : null;
    if (lastFilter?.query) foldedSearch=!expand;
    else reviewOpen=expand;
    const current=reviewFilter ? lastFilter.found.find(reviewFilter.matches)
      : Array.from(visible.keys()).find(row=>visible.get(row).classList.contains('m3in-featured'));
    renderRows(undefined,true,current?.id);
    if (jump) (filter.toggle.hidden ? reviewToggle : filter.toggle).focus({preventScroll:true});
    if (expand) reviewGroup.scrollIntoView({block:'start'});
  }
  function reviewCategory(name,key,label,matches) {
    const filter={label,matches};
    filter.toggle=button('m3in-'+name,'',event=>showReviews(event,filter));
    filter.jump=button('m3in-'+key+'-jump','',event=>showReviews(event,filter,true));
    return filter;
  }
  const pendingReviews=reviewCategory('unanswered','review','Без ответа',row=>row.idea?.unanswered);
  const deliveryReviews=reviewCategory('delivery','delivery','Ошибки доставки',row=>row.deliveryCheck);
  const reviewCategories=[pendingReviews,deliveryReviews];
  const reviewToggle=button('m3in-review-toggle','',showReviews);
  reviewToggle.append(reviewCount,icon('M6 9l6 6 6-6'));
  reviewGroup.append(reviewToggle,...reviewCategories.map(filter=>filter.toggle));
  const postponed=el('details','m3in-postponed');
  postponed.hidden=true;
  const searchBox=el('div','m3in-query');
  searchBox.append(icon('M17 10a7 7 0 1 1-14 0 7 7 0 0 1 14 0 M15 15l6 6'),search);
  side.append(bar,feedsBox,searchBox,pages,orderNotice,notice,postponed,unowned,list);
  const perspectiveLabel='Посмотреть глазами менеджера';
  const viewButton=button('m3in-perspective',perspectiveLabel,openPerspective);
  viewButton.setAttribute('aria-label',perspectiveLabel);
  viewButton.prepend(icon('M2 12s4-7 10-7 10 7 10 7-4 7-10 7-10-7-10-7 M15 12a3 3 0 1 1-6 0 3 3 0 1 1 6 0'));
  viewButton.hidden=!ideas;
  // Keep the administrator's personal choices and drafts in their original
  // admission. No local text, filter, button or order survives a scope change.
  function resetPerspectivePage() {
    perspective?.clearReason?.();
    stopFeed();
    cancelHold();
    clearChat();
    clearRows();
    setPagination();
    selected=foreground=anchor=reviewFilter=null;
    reviewOpen=foldedSearch=postponed.open=more=false;
    search.value=selectedChannel=channelFilter.value='';
    notice.textContent='';
    shell.classList.remove('m3in-open');
    side.scrollTop=list.scrollTop=0;
  }
  function closePerspective() {
    if (!perspective) return;
    perspective.controller.abort();
    perspective.panel.remove();
    resetPerspectivePage();
    perspective=null;
    viewButton.hidden=!ideas;
    search.disabled=reload.disabled=false;
  }
  // The number lookup is independent of page search. It must not change
  // list filters, open a chat or keep an answer after the subject changes.
  function addReasonLookup(view) {
    const box=el('details','m3in-reason'), input=el('input','m3in-reason-id');
    input.type='text';
    input.inputMode='numeric';
    input.enterKeyHint='search';
    input.placeholder='Номер диалога';
    input.autocomplete='off';
    input.setAttribute('aria-label',input.placeholder);
    const status=el('p','m3in-reason-result');
    status.setAttribute('role','status');
    const check=button('m3in-reason-check','Проверить',event=>{if (event.detail<=1) lookup()});
    const line=el('div','m3in-reason-line');
    line.append(input,check);
    box.append(el('summary','','Проверить диалог по номеру'),line,status);
    view.panel.append(box);
    let request=null;
    function clear() {
      request?.abort();
      request=null;
      check.disabled=false;
      status.textContent='';
    }
    function reset() {
      clear();
      input.value='';
      box.open=false;
    }
    view.clearReason=reset;
    box.addEventListener('toggle',()=>{if (!box.open) reset()});
    input.addEventListener('input',clear);
    input.addEventListener('keydown',event=>{
      if (event.key==='Enter' && !event.repeat && !event.isComposing && event.keyCode!==229) {
        event.preventDefault();
        lookup();
      }
    });
    async function lookup() {
      if (request || perspective!==view || !view.id || !box.open || !activeFeed() || sheet) return;
      const number=input.value.trim().replace(/^[№#]\s*/,'');
      const id=Number(number);
      if (!/^[1-9]\d*$/.test(number) || !Number.isSafeInteger(id)) {
        status.textContent='Укажите номер диалога цифрами.';
        return;
      }
      const manager=view.id;
      const controller=request=new AbortController();
      check.disabled=true;
      status.textContent='Проверяем диалог…';
      let result;
      try {
        const label=await boundedManagerRead(controller,signal=>readPerspectiveReason(manager,id,signal));
        const stamp=new Date().toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'});
        result='№'+id+' · '+stamp+' МСК · '+label;
      } catch {
        result='Не удалось проверить диалог. Попробуйте ещё раз.';
      }
      if (request!==controller) return;
      clear();
      if (perspective===view && view.id===manager && activeFeed() && box.open) status.textContent=result;
    }
  }
  async function openPerspective(event) {
    if (event.detail>1 || !ideas || perspective || !activeFeed() || !canUseList() ||
        sheet || pendingDecision || !readPerspectives || (selected && !reader.leaveChat(selected))) return;
    resetPerspectivePage();
    const panel=el('div','m3in-view');
    const controller=new AbortController();
    const view=perspective={panel,controller,id:null};
    const choose=el('select','m3in-view-manager');
    choose.setAttribute('aria-label','Менеджер');
    choose.autocomplete='off';
    const placeholder=el('option','','Выберите менеджера');
    placeholder.disabled=true;
    placeholder.value='';
    choose.append(placeholder);
    const exit=button('m3in-view-exit','Выйти из просмотра',()=>{
      if (perspective!==view || !activeFeed()) return;
      closePerspective();
      viewButton.focus({preventScroll:true});
      loadList();
    });
    panel.append(el('strong','','Только просмотр'),exit,choose);
    viewButton.hidden=search.disabled=reload.disabled=choose.disabled=true;
    viewButton.after(panel);
    notice.textContent='Загружаем менеджеров…';
    exit.focus({preventScroll:true});
    try {
      const managers=await boundedManagerRead(controller,readPerspectives);
      if (perspective!==view || !activeFeed()) return;
      const counts=new Map();
      for (const {name} of managers) counts.set(normalize(name),(counts.get(normalize(name))||0)+1);
      for (const {id,name} of managers) {
        const label=counts.get(normalize(name))>1 ? '№'+id+' · '+name : name;
        const option=el('option','',label);
        option.value=String(id);
        choose.append(option);
      }
      // Some browsers preselect the first enabled option as it is appended.
      choose.value='';
      choose.disabled=!managers.length;
      notice.textContent=managers.length?'':'Нет доступных менеджеров.';
      choose.addEventListener('change',()=>{
        if (perspective!==view || !activeFeed() || sheet) return;
        const manager=managers.find(item=>String(item.id)===choose.value);
        if (!manager) return revoke();
        if (manager.id===view.id) return;
        resetPerspectivePage();
        view.id=manager.id;
        if (readPerspectiveReason && !view.clearReason) addReasonLookup(view);
        choose.title=choose.selectedOptions[0].textContent;
        notice.textContent='Загружаем идеи…';
        reload.disabled=search.disabled=false;
        updateFeed(true);
      });
      if (doc.activeElement===exit && managers.length) choose.focus({preventScroll:true});
    } catch {
      if (perspective===view) notice.textContent='Не удалось загрузить менеджеров. Выйдите из просмотра и попробуйте снова.';
    }
  }
  chat.setAttribute('aria-label','Переписка');
  chat.tabIndex=-1;
  shell.append(side,chat);
  root.replaceChildren(shell);
  let rows=[], selected=null, anchor=null, more=false, closed=false, busy=false;
  let rendered=null, ghost=null, jumpState=null, layout=null;
  let recordGhost, ghostDiagnostics, exposure, foreground;
  let messageClock;
  // A registered Range retains its document nodes. Remove it on every context change.
  const highlightName='m3in-current';
  let mark=null, matchView=null;
  function clearMark() {
    if (!mark) return;
    if (mark.nodeType===1) mark.replaceWith(mark.textContent);
    else page.CSS.highlights.delete(highlightName);
    mark=matchView=null;
  }
  function syncMatch(history,center=false) {
    const scroll=history.scrollTop,width=history.clientWidth,height=history.clientHeight;
    // A scroll can precede ResizeObserver after reflow. Only update visibility
    // from cached hit coordinates while the layout is still the same.
    if (!center && matchView && matchView.width===width && matchView.height===height
        && matchView.viewport===page.innerWidth) {
      matchView.visible=matchView.bottom>scroll && matchView.top<scroll+height;
      return;
    }
    const hit=mark.getBoundingClientRect(),box=history.getBoundingClientRect();
    const visible=hit.bottom>box.top && hit.top<box.bottom;
    const top=hit.top-box.top+scroll,bottom=hit.bottom-box.top+scroll;
    // If only the viewport changed height, the old bounds still tell us
    // whether a simultaneous scroll had already moved away from this hit.
    const moved=matchView && (top!==matchView.top || bottom!==matchView.bottom);
    const follow=center || (matchView?.visible &&
      (moved || (bottom>scroll && top<scroll+matchView.height)));
    matchView={width,height,viewport:page.innerWidth,top,bottom,visible:follow || visible};
    // A hit taller than the viewport cannot fit. Avoid flipping between its
    // edges while the on-screen keyboard changes height.
    if (!follow || (!center && visible && hit.height>=box.height)) return;
    if (center) history.scrollTop=scroll+hit.top-box.top+(hit.height-box.height)/2;
    else if (hit.top<box.top) history.scrollTop=scroll+hit.top-box.top;
    else if (hit.bottom>box.bottom) history.scrollTop=scroll+hit.bottom-box.bottom;
  }
  // Manual edits belong only to this admission. Never cache the Ghost, question
  // or history in a draft. Each new read requires a fresh human review, even
  // when message IDs match (edits in place, changed flags or expired offers).
  const journeys=new Map();
  const draftKey=row=>(row.ideaLane==='watch'?'watch/':'')+row.channel+'/'+row.id;
  // The reader keeps the original capability for the open transcript. An
  // updated list may replace or drop its button without replacing that chat.
  const isSelected=row=>!!selected && selected.deliveryCheck===row.deliveryCheck && draftKey(selected)===draftKey(row);
  const listedRow=row=>row && (visible.has(row)?row:rows.find(item=>draftKey(item)===draftKey(row)));
  // A label helps a person choose. It never keys a draft, request or selection.
  const duplicates=new Set();
  function labelKey(row) { return row.channel+'/'+normalize(row.name || 'Без имени') }
  function channelLabel(row) {
    const showNumber=(perspective && readPerspectiveReason) || duplicates.has(row.id);
    return channel[row.channel]+(showNumber?' · №'+row.id:'');
  }
  function previewLabel(row) {
    return 'Быстрый просмотр — '+(row.name||'Без имени')+(duplicates.has(row.id)?' · '+channelLabel(row):'');
  }
  // A newer transcript may introduce a namesake outside the search results.
  // Keep only IDs until the next inbox, without replacing buttons or changing order.
  function distinguishContact(header) {
    if (!selected || header.id!==selected.id || header.name===selected.name) return;
    const key=labelKey(header);
    function number(row) {
      if (duplicates.has(row.id)) return;
      duplicates.add(row.id);
      const item=visible.get(row);
      if (item) {
        item.querySelector('.m3in-person small').textContent=channelLabel(row);
        const quick=urgentButtons.get(row);
        if (quick) quick.querySelector('small').textContent=channelLabel(row);
        item.nextElementSibling.setAttribute('aria-label',previewLabel(row));
        item.parentElement.querySelector('.m3in-reply')?.setAttribute('aria-label',replyLabel(row));
      }
      if (sheet?.row===row) sheet.provider.textContent=channelLabel(row);
    }
    for (const row of rows) {
      if (row.id===header.id || labelKey(row)!==key) continue;
      number(selected);
      number(row);
    }
  }
  function portrait(row) {
    const node=el('span','m3in-portrait');
    node.setAttribute('aria-hidden','true');
    node.dataset.initial=(Array.from((row.name || '').trim())[0] || '•').toLocaleUpperCase('ru');
    node.dataset.tone=String(row.id%4);
    if (row.portrait) {
      const photo=el('img','');
      photo.alt='';
      photo.decoding='async';
      photo.addEventListener('error',()=>photo.remove(),{once:true});
      photo.src=row.portrait;
      node.append(photo);
    }
    return node;
  }
  let composer=null;
  // A working quote is separate from the editable answer. Never use a price
  // parsed from chat, Ghost or the other offer. Fees are the group totals for each leg.
  const hasDraft=row=>journeys.get(draftKey(row))?.items.some(item=>item.draft || item.plan) || false;
  function kopecks(raw) {
    const match=/^([0-9]{1,9}|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3}){1,2})(?:[.,]([0-9]{1,2}))?$/.exec(raw?.trim());
    return match ? Number(match[1].replace(/\s/g,''))*100+Number((match[2]||'').padEnd(2,'0')) : null;
  }
  const rubles=n=>Math.floor(n/100).toLocaleString('ru-RU')+(n%100?','+String(n%100).padStart(2,'0'):'')+' ₽';
  const dateLabel=date=>date.split('-').reverse().join('.');
  function childAges(raw,people) {
    if (raw.length>395) return null;
    if (!raw.trim()) return '';
    const ages=raw.split(',').map(age=>age.trim());
    if (people && ages.length>Number(people)) return null;
    return ages.every(age=>/^(?:[0-9]|1[0-7])$/.test(age)) ? ages.join(', ') : null;
  }
  const withoutBags=plan=>plan.outBags==='0' && plan.inBags==='0';
  const validBags=plan=>[plan.outBags,plan.inBags].every(n=>/^(?:0|[1-9]\d?)$/.test(n));
  function checkedBaggage(plan,offer) {
    const outBags=Number(plan.outBags), inBags=Number(plan.inBags);
    const none=withoutBags(plan), bag=none?'':offer.bag;
    if (!none && !['included','extra'].includes(bag)) return null;
    // The operator quotes the group. Never assume identical per-piece rates,
    // or count an empty direction as an unknown charge.
    const outFee=outBags && bag==='extra'?kopecks(offer.outFee):0;
    const inFee=inBags && bag==='extra'?kopecks(offer.inFee):0;
    if (outFee===null || inFee===null) return null;
    let baggage='Без сдаваемого багажа';
    if (bag) {
      baggage='Сдаваемый багаж (мест) — туда '+outBags+', обратно '+inBags+'. ';
      if (bag==='included') baggage+='Включён в стоимость';
      else {
        const charges=[];
        if (outBags) charges.push('туда '+rubles(outFee));
        if (inBags) charges.push('обратно '+rubles(inFee));
        baggage+='В итог входит доплата за группу '+charges.join(' и ');
      }
    }
    return {baggage,bag,outBags,inBags,outFee,inFee};
  }
  function tripSummary(plan,ages=childAges(plan.ages,plan.people)) {
    if (ages===null || !validBags(plan)) return null;
    if (!/^[1-9]\d?$/.test(plan.people)) return null;
    const lines=[], facts=[];
    for (const offer of plan.offers) {
      const {hotel,depart,back,outbound,inbound}=offer;
      if (!hotel?.trim() || !outbound?.trim() || !inbound?.trim() ||
          !/^\d{4}-\d\d-\d\d$/.test(depart) || !/^\d{4}-\d\d-\d\d$/.test(back) ||
          back<depart || new Date(depart+'T23:59:59').getTime()<=Date.now()) return null;
      const base=kopecks(offer.base), checked=checkedBaggage(plan,offer);
      if (!base || !checked) return null;
      const total=base+checked.outFee+checked.inFee;
      const room=offer.room?.trim() || '';
      facts.push({hotel:hotel.trim(),room,depart,back,outbound:outbound.trim(),inbound:inbound.trim(),
        base,total,people:Number(plan.people),...checked});
      const stay=room?hotel.trim()+', номер «'+room+'»':hotel.trim();
      lines.push(stay+' · '+rubles(total)+' за всех\n'+dateLabel(depart)+' — '+outbound.trim()+
        '\n'+dateLabel(back)+' — '+inbound.trim()+'\n'+checked.baggage+'.');
    }
    const party='Туристов — '+plan.people+'.'+(ages?' Возраст детей — '+ages+'.':'');
    return {text:party+'\n'+lines.join('\n\n'),people:plan.people,ages,outBags:plan.outBags,inBags:plan.inBags,facts};
  }

  // Compare only confirmed values from this trip. Never infer conditions from a message.
  function reviseQuote(item,next) {
    const old=item.confirmed;
    item.confirmed=next;
    if ((!old && !item.revision) || old?.text===next?.text) return;
    const lines=[];
    const offers=next?.facts || [];
    const retired=new Set(item.revision?.retired);
    for (const offer of old?.facts || []) retired.add(offer.total);
    for (const offer of offers) retired.delete(offer.total);
    if (!old) lines.push('Подборка добавлена заново.');
    else if (!next) lines.push('Подборка убрана. Проверьте текст без расчёта.');
    else {
      if (old.people!==next.people) lines.push('Туристов — '+old.people+' → '+next.people);
      if (old.ages!==next.ages) lines.push('Возраст детей — '+(old.ages||'не указан')+' → '+(next.ages||'не указан'));
      const counts=[];
      if (old.outBags!==next.outBags) counts.push('туда '+old.outBags+' → '+next.outBags);
      if (old.inBags!==next.inBags) counts.push('обратно '+old.inBags+' → '+next.inBags);
      if (counts.length) lines.push('Мест багажа — '+counts.join(', '));
      for (let i=0;i<Math.max(old.facts.length,offers.length);i++) {
        const a=old.facts[i], b=offers[i], changes=[];
        if (!a || !b) changes.push(b?'добавлен':'убран');
        else {
          if (a.total!==b.total) changes.push(rubles(a.total)+' → '+rubles(b.total));
          if (a.hotel!==b.hotel) changes.push('отель '+a.hotel+' → '+b.hotel);
          if (a.room!==b.room) changes.push('номер '+(a.room||'не указан')+' → '+(b.room||'не указан'));
          if (a.depart!==b.depart || a.back!==b.back) changes.push('даты');
          if (a.outbound!==b.outbound || a.inbound!==b.inbound) changes.push('рейс или маршрут');
          if (a.bag!==b.bag || a.outFee!==b.outFee || a.inFee!==b.inFee) changes.push('багаж');
        }
        if (changes.length) lines.push('Вариант '+(i+1)+' · '+changes.join(', '));
      }
      if (offers.length===2) lines.push(compareTotals(offers));
    }
    // Remember names, not previous offers. A second change must not make
    // the original category look current again merely because the totals agree.
    const names=item.revision?.names || {hotel:new Set(),room:new Set()};
    for (const offer of old?.facts || []) {
      for (const field of ['hotel','room']) if (offer[field]) names[field].add(stayKey(offer[field]));
    }
    item.revision={message:lines.join('\n'),retired,names};
  }

  // A fee for one leg must never validate the other leg, even if the total is unchanged.
  function baggageFee(part) {
    const direction=/^(туда и обратно|в обе стороны|туда|обратно) | (туда и обратно|в обе стороны|туда|обратно)$/u.exec(part);
    const leg=direction?.[1] || direction?.[2];
    const price=direction ? part.replace(direction[0],'') : part;
    const money=/^([\d ]+(?:[.,]\d{1,2})?) *(?:₽|руб(?:лей|ля|ль)?)$/u.exec(price);
    const amount=money && kopecks(money[1]);
    if (amount===null) return null;
    return {leg,amount};
  }

  function baggageClaim(phrase) {
    const fee=/^доплата за (?:багаж|чемодан) *[:—–-]? *(.+)$/u.exec(phrase);
    if (fee) {
      const single=baggageFee(fee[1]);
      const amounts=single?[single]:fee[1].split(/ и |, /u).map(baggageFee);
      if (!single && (amounts.length!==2 || !amounts.some(a=>a?.leg==='туда') ||
          !amounts.some(a=>a?.leg==='обратно'))) return null;
      return ({outFee,inFee})=>amounts.every(({leg,amount})=>
        amount===(leg==='туда'?outFee:leg==='обратно'?inFee:outFee+inFee));
    }

    // A missing bag also costs zero. Check the allowance before the charge.
    const pair=/^(?:сдаваемый )?багаж(?: \(мест\))? *[:—–-]? *туда (\d{1,2}), обратно (\d{1,2})$/u.exec(phrase);
    if (pair) return o=>o.outBags===Number(pair[1]) && o.inBags===Number(pair[2]);
    const text=phrase.replace(/ ?[:—–-] ?/gu,' ');
    const direction=/(?:^| )(туда и обратно|в обе стороны|туда|обратно)(?= |$)/u.exec(text);
    const leg=direction?.[1];
    const body=direction?text.replace(direction[0],'').trim():text;
    if (/^(?:без (?:сдаваемого )?багажа|(?:сдаваемого )?багажа нет)$/u.test(body))
      return o=>(leg==='обратно' || !o.outBags) && (leg==='туда' || !o.inBags);

    const status=/ ((?:не )?включ[её]н[ыа]?(?: без доплаты| в (?:цену|стоимость|тариф))?|без доплаты|бесплатно|бесплатны[йе]|за доплату|платны[йе]|оплачива(?:ется|ются) отдельно)$/u.exec(body);
    const subject=status?body.slice(0,status.index):body;
    const shared=subject.endsWith(' на двоих');
    const noun=subject.replace(/ на двоих$/u,'');
    const each=noun==='по одному чемодану на каждого';
    const bag=/^(?:сдаваемый )?багаж$/u.test(noun);
    const count=/^(?:(?:сдаваемый )?багаж )?(?:(\d{1,2}|один|одно|два|три|четыре|пять) )?(чемодан(?:а|ов)?|мест[ао]?)(?: багажа)?$/u.exec(noun);
    if (bag ? !status : !count && !each) return null;
    if (count?.[2].startsWith('мест') && !noun.includes('багаж')) return null;
    const words={один:1,одно:1,два:2,три:3,четыре:4,пять:5};
    const number=bag || each?null:words[count[1]] ?? Number(count[1] || 1);
    const paid=status && /^(?:не включ|за доплату|платны|оплачива)/u.test(status[1]);
    function matches(bags,fee,people) {
      const expected=each?people:number;
      return (expected===null?bags>0:bags===expected) && (!status || (bags>0 && (fee>0)===paid));
    }
    return o=>(!shared || o.people>=2) && (leg==='обратно' || matches(o.outBags,o.outFee,o.people)) &&
      (leg==='туда' || matches(o.inBags,o.inFee,o.people));
  }

  // Use the same grammar both to identify a shortened quote and to check
  // its conditions. Free text between a bare name and a fare isn't a quote.
  function offerConditions(phrase,numbered,strict=false) {
    // Keep the two directions of a single allowance together.
    const terms=phrase.replace(/туда и обратно /gu,'в обе стороны ');
    const parts=terms.split(/(?:, | и )(?=(?:(?:туда|обратно)(?: ?[:—–-] ?| ))?(?:багаж|сдаваемый багаж|без (?:сдаваемого )?багажа|(?:(?:\d{1,2}|один|два|три|четыре|пять) )?чемодан|доплата за|рейс|вылет|возвращение|обратный рейс|(?:туда|обратно) (?=рейс |\d{1,2}\.\d)))/u);
    const baggage=parts.map(baggageClaim);
    const rest=parts.filter((_,i)=>!baggage[i]).join(', ');
    const flight=rest && flightClaim(rest,numbered,strict);
    return {flight,baggage,recognized:!!flight || baggage.every(Boolean)};
  }

  // Test date and flight together on a single leg. A different offer or the
  // return leg must not substantiate a stale outbound flight.
  function flightClaim(text,numbered,strict) {
    // Keep the original amount in reviewDraft. A trailing fare must not hide a flight.
    if (!strict) text=text.split(/, (?=(?:цена|стоимость|итого|всего|доплата)(?: |:))/u,1)[0];
    // When the flight comes first, pair it with its own date before
    // splitting the outbound and return legs (in either order).
    if (text.startsWith('рейс ')) {
      text=text.replace(/(рейс [a-zа-яё0-9]{2}[ -]?\d{1,4}[a-zа-яё]?), ((?:вылет(?: туда| обратно)?|возвращение|обратно|туда) \d{1,2}\.\d{1,2}(?:\.\d{4})?)(?=$|, | и )/gu,'$2, $1');
    }
    const legs=text.split(/(?:, | и )(?=(?:обратно|возвращение|обратный рейс|рейс обратно|вылет|туда|рейс туда) )/u);
    if (legs.length===1) return legClaim(text,numbered);
    const claims=legs.map(leg=>legClaim(leg,numbered)).filter(Boolean);
    if (strict && claims.length!==legs.length) return null;
    return claims.length ? offer=>claims.every(matches=>matches(offer)) : null;
  }

  function legClaim(text,numbered) {
    text=text.replace(/^(рейс [a-zа-яё0-9]{2}[ -]?\d{1,4}[a-zа-яё]?), ((?:вылет|возвращение|обратно) .+)$/u,'$2, $1');
    const direction=/^(вылет обратно|вылет туда|вылет|обратный рейс|возвращение|рейс обратно|рейс туда|туда|обратно)(?: ?[:—–-] ?| )/.exec(text);
    if (direction) text=text.slice(direction[0].length);
    let date=/^(\d{1,2})\.(\d{1,2})(?:\.(\d{4}))?(?=$| |,|[—–-])/.exec(text);
    // A time is not a verified date. Still check any flight following it.
    if (date && !date[3] && (!Number(date[1]) || !Number(date[2]) || Number(date[2])>12)) date=null;
    if (date) text=text.slice(date[0].length).trimStart();
    text=text.replace(/^(?:в )?\d{1,2}[:.]\d{2}(?=$| |,|[—–-])/,'').replace(/^ ?[,—–-]? ?/,'');
    // Limit free text to an explicit flight designator. Do not treat
    // "на 14" or "до 20" as an airline followed by a flight number.
    const flight=/^(?:рейс )?([a-z][a-z0-9]|\d[a-z]|[а-яё]{2})[ -]?(\d{1,4}[a-zа-яё]?)(?: [\p{L} -]+ [—–-] [\p{L} -]+)?$/u.exec(text);
    if (text && (!flight || /^(?:до|по|за|из|на|от|со|во|об|ок|не|мы|их|вы)$/u.test(flight[1]))) return null;
    if (!direction && !numbered && !(date && flight) && !text.startsWith('рейс ')) return null;
    if (!flight && !date) return null;
    // The form also accepts a city pair alongside the flight number.
    const code=flight && new RegExp('(?:^|[^a-zа-яё0-9])'+flight[1]+'[ -]?'+flight[2]+'(?![a-zа-яё0-9])','u');
    function matches(day,flight) {
      if (date) {
        const [year,month,dayOfMonth]=day.split('-');
        if (Number(date[1])!==Number(dayOfMonth) || Number(date[2])!==Number(month) ||
            (date[3] && date[3]!==year)) return false;
      }
      return !code || code.test(canonical(flight).toLowerCase());
    }
    const back=direction && /обрат|возвращение/.test(direction[1]);
    return offer=>(!back && matches(offer.depart,offer.outbound)) ||
      ((!direction || back) && matches(offer.back,offer.inbound));
  }

  const horizontalSpace=/[ \t\u00a0\u2009\u202f]/gu;
  function fareParty(text) {
    // A room or a suitcase for two in a neighbouring clause is not a fare for two.
    for (const group of text.matchAll(/ (на|за) +(двоих|троих|четверых|пятерых|[1-9]\d? +(?:человека?|турист(?:а|ов)?))(?= |[,:—–-]|$)/giu)) {
      const before=canonical(text.slice(0,group.index).trimEnd());
      if (/(?:^|, *)(?:тур(?: +стоит)?|(?:полная +)?цена(?: +тура)?|стоимость(?: +тура)?|итого|всего)(?: *(?:[:—–-] *)?\d{1,9}(?: \d{3}){0,2}(?:[.,]\d{1,2})? *(?:тыс(?:яч[аиу]?)? *)?(?:₽|руб(?:лей|ля|ль)?|р)?)?$/iu.test(before)) return group;
    }
    return null;
  }
  const tripFieldLimit=120;
  const stayKey=name=>canonical((name||'').trim()).toLowerCase();
  // Without quotes, only recognize a whole name confirmed on this trip.
  // A bare category also needs an explicit price, never a mention in prose.
  function plainStay(text,offers,revision) {
    // A copied tripSummary line starts with the hotel, without an "Отель"
    // label. Keep the optional room and fare bound to that same offer.
    if (text.includes('·') && / за всех *$/iu.test(text)) {
      const hotel=stayAt(text,0,'hotel',offers,revision);
      if (hotel && /^(?:, *номер +«[^»]+»)? *· *\d/iu.test(text.slice(hotel.end))) return hotel;
    }
    const label=/^(отель|номер|категория номера)(?: *[:—–-] *| +)/iu.exec(text);
    const field=label?.[1].toLowerCase()==='отель'?'hotel':'room';
    const marked=label && stayAt(text,label[0].length,field,offers,revision);
    if (label && !/^(?:отель|номер) +[^ :—–-]/iu.test(text)) return marked;
    // "Номер Люкс" may be the full supplier name or a label plus "Люкс".
    // Quotes or a colon specify the label unambiguously. Otherwise keep both
    // current interpretations until the offer, flight, bags and fare agree.
    const literal=stayAt(text,0,field,offers,revision,!label);
    if (!marked || !literal) return marked || literal;
    if (literal.end!==marked.end) return literal.end>marked.end?literal:marked;
    const current=claim=>offers.some(offer=>stayKey(offer[field])===claim.key);
    if (!current(literal)) return marked;
    if (!current(marked)) return literal;
    return {...literal,alternative:marked.key};
  }

  function stayAt(text,start,field,offers,revision,requireFare=false) {
    const part=text.slice(start);
    // A separator can belong to the name itself ("Стандарт — вид на море").
    // Check the longest complete name first, within the editor's field limit.
    const ends=[];
    for (const match of part.matchAll(/[,·:—–]| - | стоит |$/giu)) {
      const stop=part.slice(0,match.index).trimEnd().length;
      if (stop>tripFieldLimit) break;
      ends.push(stop);
    }
    for (const stop of ends.reverse()) {
      const name=part.slice(0,stop);
      if (!/\p{L}/u.test(name)) continue;
      const key=stayKey(name);
      if (!offers.some(offer=>stayKey(offer[field])===key) && !revision?.names?.[field].has(key)) continue;
      const end=start+name.length;
      if (requireFare) {
        const tail=text.slice(end).trimStart();
        const fare=linkedFare(tail,null,true);
        if (!fare) return null;
        // Only bind a price across a recognized condition, not a side note.
        if (fare.labelIndex) {
          const terms=canonical(tail.slice(0,fare.labelIndex).replace(/^, */u,'')).toLowerCase();
          if (!offerConditions(terms,false,true).recognized) return null;
        }
      }
      return {field,key,start,end};
    }
    return null;
  }

  function namedStay(text,offers,revision) {
    const claims=[];
    let length=0;
    while (claims.length<2) {
      const part=text.slice(length);
      const match=/^(отель|номер|категория номера) *[:—–-]? *[«"“]([^»"”]+)[»"”](?= *[,·:—–-]| +стоит | *$)/iu.exec(part);
      if (match) {
        const field=match[1].toLowerCase()==='отель'?'hotel':'room';
        const name=match[2], end=length+match[0].length-1;
        claims.push({field,key:stayKey(name),start:end-name.length,end});
        length=end+1;
      } else {
        const claim=plainStay(part,offers,revision);
        if (!claim) break;
        claims.push({...claim,start:length+claim.start,end:length+claim.end});
        length+=claim.end;
      }
      length+=/^ *(?:, *)?/u.exec(text.slice(length))[0].length;
    }
    return {claims,length};
  }

  // Extract only an explicit whole-party price. Preserve the original spelling
  // and offsets so editing the amount cannot change the itinerary or the notes.
  function linkedFare(raw,group,named,numbered=false) {
    const spaced=raw.replace(horizontalSpace,' ');
    // Preserve selection offsets when the group is part of the price label.
    const source=group?spaced.slice(0,group.index)+' '.repeat(group[0].length)+
      spaced.slice(group.index+group[0].length):spaced;
    const direct=named && /^(?:стоит +|[·:—–-] *)/iu.exec(source);
    const bare=numbered && /^(?=\d)/u.exec(source);
    const label=direct || /(?:^|, *)(?:(?:полная )?цена(?: тура)?|стоимость(?: тура)?|итого|всего|тур +стоит)(?: за всех)?(?: *[:—–-] *| +)/iu.exec(source) || bare;
    if (!label) return null;
    const start=label.index+label[0].length;
    const price=/^((\d{1,3}(?: \d{3}){1,2}|\d{1,9})([.,]\d{1,2})?(?: *(тыс(?:яч[аиу]?)?))?(?: *(?:₽|руб(?:лей|ля|ль)?|р))?)(?: +за всех)? *(?=$|, *[а-яё])/iu.exec(source.slice(start));
    if (!price) return null;
    const [clause,amount,whole,fraction,thousands]=price;
    const value=kopecks(whole+(fraction||''))*(thousands?1000:1);
    // “Вариант 2 — 214 000 ₽” states a fare without a price label.
    // A number alone here can also be a year or a reference.
    if (!thousands && !/[₽р]/iu.test(amount) &&
        (value<100000 || (label===bare && !/ за всех/iu.test(clause)))) return null;
    const remaining=raw.slice(start+clause.length).replace(/^,\s*/u,'');
    return {value,start,end:start+amount.length,group,labelIndex:label.index,
      terms:[raw.slice(0,label.index),remaining].filter(Boolean).join(', ')};
  }

  function fareConflict(fare,candidates,start) {
    const totals=new Set(candidates.map(offer=>offer.total));
    const conflict=totals.size===1?'Итог по этим условиям — '+rubles(candidates[0].total)+' за всех. Исправьте сумму в тексте.':
      'Сумма не совпадает с условиями. Сверьте вариант и полную цену.';
    return {required:true,conflict,range:[start+fare.start,start+fare.end],action:'Выделить сумму'};
  }

  function compareTotals(offers) {
    const delta=offers[0].total-offers[1].total;
    return delta?'Вариант '+(delta<0?1:2)+' дешевле на '+rubles(Math.abs(delta))+' за всех.':'Итоги за всех равны.';
  }

  // Compare complete group totals only. A question, an individual service
  // or a conditional saving is not a claim about the order of the offers.
  function comparisonConflict(raw,offers,start,revision) {
    const conflict=(end=raw.length)=>{
      const message=offers.length===2 ? compareTotals(offers) : 'В подборке остался один вариант.';
      const shown=revision?.message?.endsWith(message);
      return {required:true,conflict:(shown?'':message+' ')+'Сверьте вывод с итогами. Исправьте фразу или уберите её.',
        range:[start,start+end],action:'Выделить сравнение'};
    };
    const baggageSuffix=/ с +(?:багажом|уч[её]том +багажа)$/iu;
    const source=raw.trimEnd().replace(horizontalSpace,' ').replace(baggageSuffix,'').trimEnd();
    const text=canonical(source).toLowerCase();
    if (/^(?:оба варианта стоят одинаково|итоги(?: за всех)? равны|цены одинаковые)$/u.test(text)) {
      return (offers.length!==2 || offers[0].total!==offers[1].total) && conflict();
    }
    const relative=/^у (первого|второго)(?: варианта)? (?:цена (ниже|выше)|(ниже|выше) цена)$/u.exec(text);
    if (relative) {
      if (offers.length!==2) return conflict();
      const [own,other]=relative[1]==='первого'?offers:[offers[1],offers[0]];
      const wrong=(relative[2]||relative[3])==='ниже'?own.total>=other.total:own.total<=other.total;
      return wrong && conflict();
    }
    const label=/^(?:(первый|второй)(?: вариант)?|вариант №? ?([12])) (дешевле|дороже|выгоднее)(?:(?: (первого|второго)(?: варианта)?)|(?:, чем (первый|второй)(?: вариант)?))?(?: с багажом)?/u.exec(text);
    if (!label) return false;
    const first=label[1]==='первый' || label[2]==='1';
    if (label[4]===(first?'первого':'второго') || label[5]===(first?'первый':'второй')) return false;
    // A difference followed by a full fare refers to the same option.
    // Split at the price label in the source, never at a decimal comma.
    // The fare can name the party before or after the amount. Its offsets
    // here include the option label, unlike the body used by reviewTerms.
    const fare=linkedFare(source,fareParty(source),false);
    const comparison=fare ? canonical(fare.terms.trimEnd()).toLowerCase().replace(baggageSuffix,'') : text;
    const tail=comparison.slice(label[0].length);
    const price=/^( на |, всего )(\d{1,3}(?: \d{3}){1,2}|\d{1,9})([.,]\d{1,2})? *(тыс(?:яч[аиу]?)?)? *(₽|руб(?:лей|ля|ль)?|р)?(?: за всех)?$/u.exec(tail);
    if (tail && tail!==' за всех' && !price) return false;
    // 'Выгоднее' alone may describe the location or another amenity.
    if (label[3]==='выгоднее' && !(price && price[1]===' на ' && (price[4] || price[5]))) return false;
    if (offers.length!==2) return conflict();
    const [own,other]=first?offers:[offers[1],offers[0]];
    const delta=own.total-other.total;
    const wrong=label[3]==='дороже'?delta<=0:delta>=0;
    const value=price && kopecks(price[2]+(price[3]||''))*(price[4]?1000:1);
    if (wrong || (price && value!==(price[1]===' на '?Math.abs(delta):own.total))) {
      return conflict(fare && price ? raw.slice(0,fare.labelIndex).trimEnd().length : raw.length);
    }
    // Keep a simple comparison together. If both amounts are present,
    // allow correcting the full fare without selecting the checked difference.
    if (fare && fare.value!==own.total) return price ? fareConflict(fare,[own],start) : conflict();
    return false;
  }

  // Keep offsets in the original draft. A line break after an option label and
  // abbreviations within an amount are not statement boundaries.
  function statementSource(text) {
    return text.replace(/(?:(?:первый|второй) вариант|вариант №? ?[12]):[ \t]*\n/giu,s=>s.slice(0,-1)+' ')
      .replace(/тыс\.(?=р\.)/giu,s=>s.slice(0,-1)+' ')
      .replace(/(?:тыс|руб|[\d \u00a0\u2009\u202f]р)\.(?=[ \t\u00a0\u2009\u202f]*(?:туда|обратно|и |,|\?|₽|руб|р\.|за |без |на |с |при |по |если ))/giu,
        (s,offset,input)=>/^[ \t\u00a0\u2009\u202f]+[А-ЯЁ](?:[а-яё]|\s)/u.test(input.slice(offset+s.length))?s:s.slice(0,-1)+' ');
  }

  // Check only explicit group statements. A room type, baggage allowance
  // or question does not identify the party that a total was quoted for.
  function partyConflict(raw,quote,group) {
    const text=raw.replace(horizontalSpace,' ').toLowerCase();
    const count=/^туристов *[—:–-]? *(\d{1,2})$/u.exec(text);
    const people=count?.[1] || (group && ({двоих:2,троих:3,четверых:4,пятерых:5}[group[2]] || parseInt(group[2],10)));
    if (people && Number(people)!==Number(quote.people)) {
      const offset=group?group.index+1:0;
      return {offset,end:group?group.index+group[0].length:raw.length,
        conflict:'В подборке туристов — '+quote.people+'. Проверьте, на кого рассчитан тур.'};
    }
    const children=/^возраст детей *[—:–-]? *(\d{1,2}(?: *, *\d{1,2})*)$/u.exec(text);
    const child=/^реб[её]нку +(\d{1,2}) +(?:год|года|лет)$/u.exec(text);
    const ages=quote.ages?quote.ages.split(', '):[];
    if ((children && children[1].split(/ *, */u).sort().join()!==ages.sort().join()) ||
        (child && !ages.includes(child[1]))) {
      return {offset:0,end:raw.length,conflict:'Сверьте возраст детей в тексте и в подборке.'};
    }
    return null;
  }

  function reviewTerms(text,quote,revision) {
    const offers=quote?.facts;
    if (!offers?.length || !text) return null;
    const statements=statementSource(text);
    let required=false;
    for (const match of statements.matchAll(/[^.!?;\n]+(?:\.(?=\d)[^.!?;\n]+)*/gu)) {
      const raw=match[0].trim();
      if (!raw || statements[match.index+match[0].length]==='?') continue;
      const start=match.index+match[0].indexOf(raw);
      const label=/^(во? +(?:первом|втором) +варианте|(?:первый|второй) +вариант|вариант *№? *[12])(?: *[:—–-] *| +)/iu.exec(raw.replace(horizontalSpace,' '));
      const labelLength=label?.[0].length || 0;
      const stay=namedStay(raw.slice(labelLength).replace(horizontalSpace,' '),offers,revision);
      const offset=labelLength+stay.length;
      const body=raw.slice(offset);
      const group=fareParty(body.replace(horizontalSpace,' '));
      const party=partyConflict(body,quote,group);
      if (party) return {required:true,conflict:party.conflict,action:'Выделить состав группы',
        range:[start+offset+party.offset,start+offset+party.end]};
      const comparison=comparisonConflict(raw,offers,start,revision);
      if (comparison) return comparison;
      const fare=linkedFare(body,group,stay.length,!!label);
      let phrase=canonical(fare?fare.terms:body).toLowerCase();
      const inline=/^(?:доплата за )?(?:багаж|чемодан)( во? (?:первом|втором) варианте)/u.exec(phrase);
      if (inline) phrase=phrase.replace(inline[1],'');
      const {flight,baggage}=offerConditions(phrase,!!label);
      if (!stay.length && !flight && !baggage.some(Boolean) && !(fare && (label || fare.group))) continue;
      if (stay.length || baggage.some(Boolean)) required=true;
      if (label && inline) continue;
      const target=label?.[1] || inline?.[1];
      // Intersect the candidates. A fare from a different offer can still be
      // valid in isolation after the selected flight has been repriced.
      const index=target && (/первом|первый|1/iu.test(target)?0:1);
      let candidates=target ? offers.slice(index,index+1) : offers;
      for (const claim of stay.claims) {
        candidates=candidates.filter(offer=>{
          const key=stayKey(offer[claim.field]);
          return key && (key===claim.key || key===claim.alternative);
        });
        if (!candidates.length) {
          const room=claim.field==='room';
          return {required:true,conflict:room?'Проверьте категорию номера. В этом варианте она не подтверждена.':
            'Сверьте название отеля с подборкой.',action:room?'Выделить категорию номера':'Выделить отель',
            range:[start+labelLength+claim.start,start+labelLength+claim.end]};
        }
      }
      for (const matches of [flight,...baggage]) {
        if (!matches) continue;
        candidates=candidates.filter(matches);
        if (candidates.length) continue;
        const conflict=matches!==flight?'Условия багажа в тексте расходятся с подборкой. Исправьте фразу или уберите её.':
          'Проверьте дату, направление и рейс. В подборке нет такого перелёта для этого варианта.';
        return {required:true,conflict,range:[start,start+raw.length],
          action:matches!==flight?'Выделить фразу о багаже':'Выделить фразу о перелёте'};
      }
      if (fare && !candidates.some(offer=>offer.total===fare.value)) {
        return fareConflict(fare,candidates,start+offset);
      }
    }
    return required ? {required:true} : null;
  }

  // Explicit prices in a draft are review cues only. Never build an offer
  // or infer a verified price from a message.
  function reviewDraft(text,revision,quote) {
    const offers=quote?.facts;
    const source=canonical(text);
    const amounts=source.matchAll(/(?:^|[^0-9.,])(\d{1,3}(?: \d{3}){1,3}|\d{1,10})(?:[.,](\d{1,2}))?(?!\d|[.,]\d)(?:\s*(тыс(?:яч[аиу]?)?|т\. *р\.?|₽|руб(?:лей|ля|ль)?|р)(?![а-яё]))?/giu);
    const terms=reviewTerms(text,quote,revision);
    if (terms?.conflict) return terms;
    let required=!!terms?.required || (!!revision && !!text.trim());
    for (const match of amounts) {
      const [,whole,fraction,unit]=match;
      const start=match.index+match[0].search(/\d/);
      const prefix=source.slice(Math.max(0,start-80),start);
      // In S7 123 the carrier digit is not part of a retired fare of 7 123 ₽.
      // A separate price, even on this same line, must still be reviewed.
      if (!unit && !fraction) {
        if (/(?:^|[^\p{L}\d])[a-z]$/iu.test(prefix) && /^\d ?\d{1,4}$/.test(whole)) continue;
        if (/(?:^|[^\p{L}\d])(?:[a-z][a-z0-9]|\d[a-z])[ -]?$/iu.test(prefix) && /^\d{1,4}$/.test(whole)) continue;
      }
      const cents=Number(whole.replaceAll(' ',''))*100+Number((fraction||'').padEnd(2,'0'));
      const value=cents*(/^т/i.test(unit)?1000:1);
      // A question or a per-person amount still needs a manual check, but
      // it is not an assertion about the confirmed total for the group.
      const end=match.index+match[0].length;
      let suffix=source.slice(end,end+64);
      if (/^т/iu.test(unit)) suffix=suffix.replace(/^\.? *(?:₽|руб(?:лей|ля|ль)?|р)(?![а-яё])/iu,'');
      if (/^(?:тыс|руб|р)$/iu.test(unit)) suffix=suffix.replace(/^\./,'');
      if ((unit || value>=1000*100) && /^ *(?:(?:за всех *)?\?|(?:за|на) (?:человека|одного|туриста)(?![а-яё]))/iu.test(suffix)) {
        required=true;
        continue;
      }
      if ((unit || value>=1000*100) && revision?.retired.has(value)) {
        return {required:true,conflict:'В тексте прежняя сумма. Исправьте её или уберите.'};
      }
      if (offers?.some(offer=>offer.total===value)) continue;
      // A deposit or surcharge can differ from the trip total. Only a clear
      // claim about the whole trip conflicts with all confirmed offers.
      const total=(!!unit || value>=1000*100) &&
        /(?:(?:^|[.!?;\n]) *(?:итого(?: за всех)?|за всех)|(?:^|[^\p{L}])(?:полная цена тура|стоимость тура|тур(?: на двоих)? стоит))\s*[:—–-]?\s*$/iu.test(prefix);
      if (total && offers?.length) {
        return {required:true,conflict:'Итог в тексте не совпадает с подборкой. Исправьте сумму или уберите её.'};
      }
      // Ordinary dates and short flight numbers alone do not need a price check.
      if (total || unit || whole.includes(' ') || value>=10000*100 ||
          /(?:^|[^\p{L}])(?:доплата|аванс|цена|стоимость)\s*[:—–-]?\s*$/iu.test(prefix)) required=true;
    }
    return {required};
  }

  // Leave the draft and its selection untouched. Only offer whole sentences,
  // never splice a price out of a claim or promote a partial line to a quote.
  function remainingAnswer(text,revision,quote) {
    // Do not guess where a wrapped amount ends. Keep decimal points, dates
    // and the abbreviation "т. р." inside the same span.
    if (/(?:\d|тыс\.?|т\.)[ \t]*\n[ \t]*(?:\d|₽|руб|р\.|тыс|т\.)/iu.test(text)) return '';
    const source=statementSource(text).replace(/т\.(?= *р(?![а-яё]))/giu,s=>s[0]+' ');
    let start=0, removed=false, gap=false, result='';
    function consider(end) {
      const part=text.slice(start,end);
      start=end;
      if (reviewDraft(part.trim(),revision,quote).conflict) {
        removed=gap=true;
      } else if (!gap) result+=part;
      else if (part.trim()) {
        result=result.trimEnd()+'\n'+part.trimStart();
        gap=false;
      }
    }
    for (const match of source.matchAll(/[.!?]+(?=\s|$)|\n/gu)) consider(match.index+match[0].length);
    consider(text.length);
    result=result.trim();
    return removed && result && !reviewDraft(result,revision,quote).conflict ? result : '';
  }

  function tripEditor(item,active,changed,onChange) {
    const panel=el('section','m3in-trips');
    panel.hidden=true;
    let confirm=null, accepted=null;
    const toggle=button('m3in-trip-toggle','Подборка',()=>{
      if (!active()) return;
      if (panel.hidden) build();
      else close();
      onChange();
      if (!panel.hidden) panel.scrollIntoView({block:'start'});
    });
    function close() {
      accepted=null;
      panel.hidden=true;
      for (const input of panel.querySelectorAll('input,select')) input.value='';
      const result=panel.querySelector('.m3in-trip-result');
      if (result) result.textContent='';
      panel.replaceChildren();
      confirm=null;
    }
    function value() {
      return item.plan ? accepted?.text ?? null : '';
    }
    function build() {
      close();
      panel.hidden=false;
      const plan=item.plan || {people:'',ages:'',outBags:'1',inBags:'1',offers:[{}]};
      const syncOffers=[];
      const notice=el('small','');
      notice.setAttribute('role','status');
      const result=el('p','m3in-trip-result');
      function refresh() {
        const ages=childAges(plan.ages,plan.people);
        const summary=tripSummary(plan,ages);
        if (another) another.hidden=!plan.offers[0].hotel?.trim();
        notice.textContent=ages===null?'Укажите возраст каждого ребёнка от 0 до 17 лет через запятую. Проверьте число туристов.':
          !validBags(plan)?'Укажите от 0 до 99 мест на каждом рейсе.':
          plan.partyChanged?'Состав группы изменился. Сверьте размещение, заново укажите цены и багаж.':
          plan.bagsChanged?'Число мест изменилось. Сверьте стоимость и багаж по каждому варианту.':'';
        notice.hidden=!notice.textContent;
        result.textContent=summary?.text || 'Заполните условия обоих перелётов и все доплаты. Неизвестную сумму оставьте пустой.';
        confirm.disabled=changed() || !summary;
      }
      function input(parent,model,name,label,type='text') {
        const wrap=el('label','',label);
        const control=el(type==='select'?'select':'input','');
        if (type==='select') {
          for (const [v,title] of [['','Уточнить'],['included','Все указанные места включены'],['extra','Доплата по направлениям']]) {
            const option=el('option','',title);
            option.value=v;
            control.append(option);
          }
        } else {
          control.type=type==='money'?'text':type;
          if (name!=='ages') control.maxLength=type==='money'?18:tripFieldLimit;
          if (type==='money') control.inputMode='decimal';
          control.autocomplete='off';
        }
        control.dataset.trip=name;
        control.value=model[name]||'';
        wrap.append(control);
        parent.append(wrap);
        control.addEventListener('input',()=>{
          if (!active() || !panel.contains(control)) return;
          const counts=(name==='outBags' || name==='inBags') && model[name]!==control.value;
          const party=(name==='people' && model.people!==control.value) ||
            (name==='ages' && childAges(model.ages)!==childAges(control.value));
          const stay=(name==='hotel' || name==='room') && stayKey(model[name])!==stayKey(control.value);
          const wasEmpty=withoutBags(plan);
          model[name]=control.value;
          item.plan=plan;
          // Recheck both options for this family. With no checked bags the
          // selector is hidden, so require a fresh base fare on that transition.
          if (party || counts || stay || name==='bag') {
            for (const sync of syncOffers) sync({model,party,counts,stay,resetBase:party || wasEmpty!==withoutBags(plan)});
          }
          refresh();
          onChange();
        });
        return control;
      }
      panel.append(el('small','','Сверьте с оператором цены и сдаваемый багаж за всю группу. Без багажа укажите 0.'));
      const party=el('div','m3in-pair');
      panel.append(party,notice);
      input(party,plan,'people','Всего туристов').inputMode='numeric';
      input(party,plan,'ages','Возраст детей, если едут').placeholder='Например, 5, 9';
      const luggage=el('div','m3in-pair');
      panel.append(luggage);
      input(luggage,plan,'outBags','Мест багажа туда').inputMode='numeric';
      input(luggage,plan,'inBags','Мест багажа обратно').inputMode='numeric';
      plan.offers.forEach((offer,i)=>{
        const group=el('fieldset','');
        group.append(el('legend','','Вариант '+(i+1)));
        input(group,offer,'hotel','Отель');
        input(group,offer,'room','Категория номера, если известна');
        const stayNotice=el('small','');
        stayNotice.setAttribute('role','status');
        group.append(stayNotice);
        const dates=el('div','m3in-pair');
        group.append(dates);
        input(dates,offer,'depart','Туда','date');
        input(dates,offer,'back','Обратно','date');
        input(group,offer,'outbound','Рейс туда и маршрут');
        input(group,offer,'inbound','Обратный рейс и маршрут');
        const base=input(group,offer,'base','Тур со всеми сборами, без доплаты за багаж','money');
        const bag=input(group,offer,'bag','Багаж','select');
        const fees=el('div','m3in-pair m3in-fees');
        const outFee=input(fees,offer,'outFee','Туда за всех, ₽','money');
        const inFee=input(fees,offer,'inFee','Обратно за всех, ₽','money');
        function sync(change) {
          // Each hotel and room has its own package fare and baggage terms.
          const newStay=change?.stay && change.model===offer;
          if (newStay || change?.counts || change?.party) {
            if (offer.base || offer.bag) {
              if (newStay) offer.stayChanged=true;
              else if (change.party) plan.partyChanged=true;
              else plan.bagsChanged=true;
            }
            if (newStay || change.resetBase) offer.base=base.value='';
            offer.bag=bag.value='';
          }
          if (change && (change.counts || change.party || change.model===offer)) {
            offer.outFee=outFee.value='';
            offer.inFee=inFee.value='';
          }
          stayNotice.hidden=!offer.stayChanged;
          stayNotice.textContent=offer.stayChanged?'Размещение изменилось. Сверьте номер, цену и багаж для этого варианта.':'';
          bag.parentElement.hidden=withoutBags(plan);
          fees.hidden=withoutBags(plan) || offer.bag!=='extra';
          outFee.parentElement.hidden=plan.outBags==='0';
          inFee.parentElement.hidden=plan.inBags==='0';
        }
        syncOffers.push(sync);
        sync();
        group.append(fees);
        panel.append(group);
      });
      const second=plan.offers.length===2;
      function resize(event,sameHotel=false) {
        if (!active() || !panel.contains(event.currentTarget) || event.detail>1) return;
        if (second) plan.offers.pop();
        else if (sameHotel) {
          const {hotel,depart,back,outbound,inbound}=plan.offers[0];
          if (!hotel?.trim()) return;
          // A second room shares the itinerary, never its price or allowance.
          plan.offers.push({hotel,depart,back,outbound,inbound});
        } else plan.offers.push({});
        item.plan=plan;
        build();
        onChange();
        const group=panel.querySelector('fieldset:last-of-type');
        group.scrollIntoView({block:'start'});
        if (sameHotel) group.querySelector('[data-trip=room]').focus({preventScroll:true});
      }
      const another=second?null:button('','Другой номер в этом отеле',event=>resize(event,true));
      if (another) panel.append(another);
      panel.append(button('',second?'Убрать второй вариант':'Добавить второй вариант',resize),result);
      confirm=button('m3in-trip-apply','Сверил условия · добавить к ответу',event=>{
        if (!active() || !panel.contains(event.currentTarget) || changed()) return;
        const quote=tripSummary(plan);
        if (!quote) return refresh();
        delete plan.partyChanged;
        delete plan.bagsChanged;
        for (const offer of plan.offers) delete offer.stayChanged;
        reviseQuote(item,quote);
        close();
        accepted=quote;
        onChange();
        toggle.focus();
      });
      const remove=button('','Убрать подборку',event=>{
        if (!active() || !panel.contains(event.currentTarget)) return;
        reviseQuote(item,null);
        delete item.plan;
        close();
        onChange();
        toggle.focus();
      });
      panel.append(confirm,remove);
      refresh();
    }
    return {toggle,panel,value,confirmed:()=>accepted,close,build,invalidate(){accepted=null},update(previewing,quote) {
      toggle.hidden=previewing;
      toggle.setAttribute('aria-expanded',String(!panel.hidden));
      toggle.textContent=!panel.hidden?'Свернуть подборку':!item.plan?'Подборка':
        quote===null?'Проверить подборку':'Изменить подборку';
      if (confirm && (changed() || confirm.disabled)) confirm.disabled=changed() || !item.plan || !tripSummary(item.plan);
    }};
  }
  function addComposer({header,messages,questionIndex,ghost},footer) {
    const row=selected, key=draftKey(header);
    let question=messages[questionIndex];
    const dialog=el('dialog','m3in-compose');
    const name=header.name||'Без имени', destination=channelLabel(header);
    dialog.setAttribute('aria-label','Черновик для '+name+' · '+destination);
    const top=el('div','m3in-person');
    // Keep the channel and the number of a namesake outside the clipped name.
    const identity=el('div','m3in-identity'), recipient=el('strong','');
    const person=el('span','',name), tripName=el('span','m3in-trip-name');
    person.title=name;
    recipient.append(person,el('span','',' · '+destination));
    identity.append(recipient,tripName);
    const origin=el('div','m3in-origin'), excerpt=el('p','m3in-question');
    const content=el('div','m3in-draft-scroll'), actions=el('div','m3in-draft-actions');
    const bar=el('div','m3in-journey'), pick=el('select',''), label=el('input','');
    pick.setAttribute('aria-label','Поездка');
    label.setAttribute('aria-label','Название поездки');
    pick.autocomplete=label.autocomplete='off';
    label.maxLength=36;
    label.placeholder='Например, родители';
    label.hidden=true;
    const body=el('section','');
    let editor=null, changed=false;
    const set=journeys.get(key) || {index:0,items:[{}]};
    const current=()=>set.items[set.index];
    const active=()=>!closed && !root.hidden && !doc.hidden && row===selected &&
      messages===rendered && dialog.open && chat.contains(dialog);
    // Links belong to this admitted transcript, never to its replacement.
    // One question can genuinely cover two trips. Never guess which ones.
    const linked=new Set();
    const bind=button('m3in-bind','',event=>{
      if (!active() || bind.hidden || changed || event.detail>1) return;
      editor.destroy();
      if (linked.has(current())) linked.delete(current());
      else linked.add(current());
      load();
    });
    function scopedGhost() {
      return set.items.length===1 || linked.has(current()) ? ghost : null;
    }
    function showLink() {
      bind.hidden=!question || set.items.length===1;
      bind.disabled=changed;
      const attached=linked.has(current());
      bind.setAttribute('aria-pressed',String(attached));
      bind.textContent=attached?'Вопрос привязан · отвязать':'Привязать вопрос к этой поездке';
    }
    function choices() {
      pick.replaceChildren();
      function add(value,title) {
        const option=el('option','',title);
        option.value=value;
        pick.append(option);
      }
      set.items.forEach((item,index)=>add(index,item.name?(index+1)+' · '+item.name:'Поездка '+(index+1)));
      if (set.items.length<3) add('new','+ Добавить поездку');
      pick.value=String(set.index);
      tripName.hidden=set.items.length===1;
      tripName.textContent=tripName.hidden?'':'Поездка '+(set.index+1)+(current().name?' · '+current().name:'');
    }
    function endRename() {
      label.hidden=true;
      label.value='';
      pick.hidden=false;
      rename.textContent='Назвать';
    }
    const rename=button('','Назвать',event=>{
      if (!active() || event.detail>1) return;
      if (label.hidden) {
        label.hidden=false;
        pick.hidden=true;
        label.value=current().name||'';
        rename.textContent='Готово';
        label.focus();
        label.select();
      } else {
        current().name=label.value.trim();
        endRename();
        choices();
        pick.focus();
      }
    });
    label.addEventListener('keydown',event=>{
      if (event.key==='Enter' && !event.isComposing && !event.repeat) {
        event.preventDefault();
        rename.click();
      }
    });
    function load(reviewPlan=false) {
      const item=current();
      editor=composeJourney(item,row,body,actions,set.items.length>1,finish,()=>active() && item===current());
      showLink();
      editor.sync(scopedGhost(),changed);
      editor.restore(reviewPlan);
    }
    pick.addEventListener('change',()=>{
      if (!active() || pick.hidden) return;
      const adding=pick.value==='new';
      const index=adding?set.items.length:pick.selectedIndex;
      if (index===set.index || index<0 || index>=3) return;
      editor.destroy();
      if (adding) set.items.push({});
      set.index=index;
      choices();
      content.scrollTop=0;
      load();
    });
    function finish() {
      if (!active()) return;
      editor.leave();
      if (!label.hidden) current().name=label.value.trim();
      endRename();
      stopSizing();
      dialog.close();
      dialog.remove();
      layout?.resume();
    }
    top.append(identity,button('','К диалогу',finish));
    bar.append(pick,label,rename);
    // Keep the question and the action outside the scrolling trip controls.
    // The question has its own scrollport for arbitrarily long messages.
    const expand=button('m3in-expand','',()=>{
      if (active()) expandQuestion(expand.getAttribute('aria-expanded')!=='true');
    });
    function expandQuestion(expanded) {
      expand.setAttribute('aria-expanded',String(expanded));
      expand.setAttribute('aria-label',expanded?'Свернуть вопрос':'Развернуть вопрос');
      origin.classList.toggle('m3in-expanded',expanded);
    }
    origin.append(excerpt,expand);
    excerpt.id='m3in-current-question';
    expand.setAttribute('aria-controls',excerpt.id);
    excerpt.setAttribute('role','region');
    excerpt.setAttribute('aria-label','Последняя реплика туриста');
    dialog.append(top,origin,content,actions,el('small','m3in-privacy','Без отправки. При уходе из окна черновики удалятся.'));
    const resize=new page.ResizeObserver(()=>{
      if (!active()) return;
      const clipped=excerpt.scrollHeight>excerpt.clientHeight+1;
      excerpt.tabIndex=clipped?0:-1;
      if (!origin.classList.contains('m3in-expanded')) expand.hidden=!clipped;
      if (content.contains(doc.activeElement)) {
        doc.activeElement.scrollIntoView({block:'nearest'});
        editor?.reveal();
      }
    });
    // Some mobile keyboards shrink only the visual viewport. Keep native
    // zoom and panning intact when the user has magnified the page.
    const viewport=page.visualViewport;
    function fit() {
      const keyboard=viewport?.scale===1 && viewport.height<page.innerHeight-1;
      const height=keyboard?viewport.height:page.innerHeight;
      dialog.style.setProperty('--editor-height',keyboard?height+'px':'');
      dialog.style.top=keyboard?viewport.offsetTop+'px':'';
      dialog.style.bottom=keyboard?Math.max(0,page.innerHeight-viewport.height-viewport.offsetTop)+'px':'';
      dialog.classList.toggle('m3in-compact',height<=520);
      dialog.classList.toggle('m3in-short',height<360);
    }
    function stopSizing() {
      resize.disconnect();
      (viewport||page).removeEventListener('resize',fit);
      viewport?.removeEventListener('scroll',fit);
    }
    function showQuestion() {
      for (const old of content.querySelectorAll(':scope > .m3in-files')) old.remove();
      origin.hidden=!question;
      expandQuestion(false);
      expand.hidden=true;
      excerpt.textContent=question?(question.text || (question.attachment?'Вложение':'Сообщение без текста')):'';
      excerpt.scrollTop=0;
      if (question?.files) {
        const files=doc.createDocumentFragment();
        media.add(files,question,false);
        content.prepend(files);
      }
      if (active()) {
        resize.unobserve(origin);
        resize.observe(origin);
      }
    }
    showQuestion();
    content.append(bar,bind,body);
    // WebKit can stop scrolling as soon as the caret, but not the field,
    // is visible when the dialog itself is the scrollable container.
    dialog.addEventListener('focusin',event=>{
      if (dialog.classList.contains('m3in-short')) event.target.scrollIntoView({block:'nearest'});
    });
    dialog.addEventListener('cancel',event=>{event.preventDefault();finish()});
    function show(index,action) {
      if (closed || root.hidden || doc.hidden || rendered!==messages || row!==selected || dialog.open) return;
      // A shortcut is valid only on the newly admitted conversation. Never
      // substitute the last selected trip for the one the manager requested.
      if (index!==undefined) {
        if (editor || changed || journeys.get(key)!==set || !action || resumeAction(set.items[index])!==action) return;
        set.index=index;
      }
      journeys.set(key,set);
      choices();
      chat.append(dialog);
      fit();
      dialog.showModal();
      (viewport||page).addEventListener('resize',fit);
      viewport?.addEventListener('scroll',fit);
      resize.observe(origin);
      resize.observe(content);
      layout?.pause();
      if (editor) editor.restore();
      else load(action==='plan');
    }
    const open=button('m3in-write','Черновик',()=>show());
    open.setAttribute('aria-haspopup','dialog');
    footer.append(open);
    // Both surfaces describe the same current question. These private notes
    // stay outside the transcript, the editable journey and Ghost telemetry.
    const notice=el('p','m3in-decision');
    notice.setAttribute('role','status');
    const inline=notice.cloneNode();
    function advise(message) {
      if (!message && !inline.parentNode) return;
      const history=chat.querySelector('.m3in-history');
      resizeGhost(history,()=>{
        notice.remove();
        inline.remove();
        notice.textContent=inline.textContent=message || '';
        if (message) {
          history.after(notice);
          body.before(inline);
        }
      });
      if (message && active() && body.contains(doc.activeElement)) {
        doc.activeElement.scrollIntoView({block:'nearest'});
      }
    }
    function openReply() {
      // The inbox excerpt is only an invitation. A newer turn, a reply by a
      // colleague or an edit in place must be read before starting a draft.
      if (changed || !question || question.id!==row.latest || question.text!==row.preview ||
          question!==messages.at(-1)) {
        footer.querySelector('[role=status]').textContent='Диалог изменился';
        return;
      }
      open.focus({preventScroll:true});
      show();
    }
    return {resumeTrip:show,openReply,advise,refresh(view,footer) {
      advise();
      // The recipient is unchanged. Keep the actual controls, selection and
      // unfinished trip inputs, but no link or confirmation from the old turn.
      messages=view.messages;
      question=messages[view.questionIndex];
      person.title=person.textContent=view.header.name||'Без имени';
      dialog.setAttribute('aria-label','Черновик для '+person.textContent+' · '+destination);
      linked.clear();
      if (!changed) editor?.sync(null,true,true);
      changed=false;
      ghost=view.ghost;
      showQuestion();
      showLink();
      editor?.sync(scopedGhost(),false,true);
      footer.append(open);
    },sync(next,stale=false,live=false) {
      ghost=next;
      changed=changed || stale;
      showLink();
      editor?.sync(scopedGhost(),changed,live);
    },destroy() {
      stopSizing();
      editor?.destroy();
      if (dialog.open) dialog.close();
      label.value='';
      pick.replaceChildren();
      tripName.textContent='';
      person.removeAttribute('title');
      recipient.replaceChildren();
      dialog.replaceChildren();
    }};
  }
  // Compare whole words and gaps so a time, flight code or emoji stays
  // intact. Offsets are UTF-16 indices, as in textarea.setSelectionRange.
  function firstDifference(answer,hint) {
    const words=/\s+|\S+/gu;
    const left=answer.matchAll(words), right=hint.matchAll(words);
    let start=0;
    while (true) {
      const current=left.next().value?.[0] || '', proposed=right.next().value?.[0] || '';
      if (!current || current!==proposed) {
        // A phrase on just one side must not select the next shared word.
        // Match the entire remaining text, starting at a token boundary.
        if (current && proposed && answer.length!==hint.length) {
          const added=answer.length>hint.length;
          const longer=added?answer:hint, shorter=added?hint:answer;
          const stop=start+longer.length-shorter.length;
          if (/\s/u.test(longer[stop-1])!==/\s/u.test(longer[stop]) && longer.endsWith(shorter.slice(start))) {
            return added?{start,end:stop,proposed:''}:{start,end:start,proposed:hint.slice(start,stop)};
          }
        }
        return {start,end:start+current.length,proposed};
      }
      start+=current.length;
    }
  }
  // Recreate all editing controls on an explicit trip change. Native undo
  // history, pending events and an untouched Ghost must not cross trips.
  function composeJourney(item,row,body,actions,multiple,finish,isCurrent) {
    let suggestion=null, changed=false, review=!!item.draft, inserted=false;
    let field=el('textarea',''), ghostHistory=false, composing=false, replacedDuringInput=false;
    field.setAttribute('aria-label','Ответ туристу');
    field.placeholder='Напишите ответ…';
    field.autocomplete='off';
    field.spellcheck=false;
    field.rows=5;
    const note=el('p','m3in-warning'), idea=el('p','m3in-idea');
    note.setAttribute('role','status');
    const receipt=el('p','m3in-trip-receipt');
    const confirmText=el('label','m3in-verify-text'), verified=el('input','');
    verified.type='checkbox';
    verified.autocomplete='off';
    const reviewLabel=el('span','');
    confirmText.append(verified,reviewLabel);
    const preview=el('p','m3in-answer');
    preview.tabIndex=-1;
    preview.hidden=true;
    // Freeze the actual button and recipient when preview opens. Never advance
    // silently or retarget a click after a filter change, refresh or session loss.
    let candidate=null;
    const advance=button('m3in-next','',event=>{
      if (!active() || preview.hidden || advance.hidden || changed || event.detail>1 ||
          !candidate || busy || !ideas || (connect && !doc.hasFocus())) return;
      const [person,entry]=candidate;
      if (visible.get(person)!==entry || !list.contains(entry) || hasDraft(person)) return;
      finish();
      openRow(person,entry);
    });
    advance.hidden=true;
    function proposeNext() {
      if (!ideas || !hasDraft(row) || !visible.has(listedRow(row))) return;
      candidate=Array.from(visible).find(([person])=>!isSelected(person) && person.action && actionable(person) && !hasDraft(person));
      if (!candidate) return;
      const [person]=candidate;
      advance.textContent='Дальше · '+(person.name || 'Без имени')+' · '+channelLabel(person)+' — '+ideaFor(person)[0];
      advance.hidden=false;
    }
    const active=()=>isCurrent() && body.contains(field);
    const valid=()=>!changed && suggestion && suggestion.expiresAt>Date.now();
    function remember() {
      const draft=item.draft;
      if (draft && !field.hidden) {
        draft.start=field.selectionStart;
        draft.end=field.selectionEnd;
        draft.direction=field.selectionDirection;
      }
    }
    function selectAnswer(start,end,direction) {
      field.setSelectionRange(start,end,direction);
      if (doc.activeElement===field) field.scrollIntoView({block:'nearest'});
      reveal();
    }
    function reveal() {
      if (doc.activeElement!==field || composing) return;
      if (field.scrollHeight<=field.clientHeight) return;
      // Selection alone does not reveal the active line in a textarea.
      // Measure at the current width so a restored draft can reflow. Never
      // write a partial value to the live field or disturb its undo history.
      const measure=el('textarea','m3in-measure');
      measure.autocomplete='off';
      measure.spellcheck=false;
      measure.value=field.value.slice(0,field.selectionDirection==='backward'?field.selectionStart:field.selectionEnd);
      body.append(measure);
      field.scrollTop=measure.scrollHeight-field.clientHeight/2;
      measure.value='';
      measure.remove();
    }
    function resume(reviewPlan=false) {
      const draft=item.draft;
      if (reviewPlan) trip.toggle.focus({preventScroll:true});
      else field.focus();
      if (draft) selectAnswer(draft.start,draft.end,draft.direction);
    }
    const kept=el('p','m3in-kept');
    kept.tabIndex=-1;
    let partial=null;
    function resetPartial() {
      partial=null;
      kept.hidden=true;
      kept.textContent='';
      backToDraft.hidden=true;
      verified.checked=false;
    }
    function edit() {
      resetPartial();
      candidate=null;
      advance.hidden=true;
      advance.textContent='';
      preview.textContent='';
      preview.hidden=true;
      field.hidden=false;
    }
    const trip=tripEditor(item,active,()=>changed,()=>{
      verified.checked=false;
      edit();
      review=!!field.value;
      update();
    });
    // A live suggestion may appear alongside an active answer. Comparison
    // is read-only and never inserts text or changes the selection.
    let comparing=false;
    // Keep the admitted object for identity checks. Match only the line
    // endings of its text to the textarea's normalized value.
    const ghostText=()=>suggestion?.text.replace(/\r\n?/g,'\n');
    const canCompare=()=>preview.hidden && !partial && trip.panel.hidden && valid() && !!item.draft &&
      !!field.value && (comparing || field.value!==ghostText());
    const compare=button('m3in-compare','Сверить с Ghost',event=>{
      if (!active() || compare.hidden || event.detail>1) return;
      if (canCompare()) comparing=!comparing;
      update();
      if (comparing) idea.querySelector('mark').scrollIntoView({block:'nearest'});
    });
    const difference=button('m3in-difference','К первому отличию',event=>{
      if (!active() || !comparing || difference.hidden || event.detail>1) return;
      if (!canCompare()) return update();
      const {start,end}=firstDifference(field.value,ghostText());
      // The manager may have scrolled the hint independently. Reveal its
      // matching word first, then give the editable selection priority.
      idea.querySelector('mark').scrollIntoView({block:'nearest'});
      field.focus();
      if (!active()) return;
      selectAnswer(start,end);
      remember();
    });
    const draftReview=quote=>reviewDraft(field.value,item.revision,quote?trip.confirmed():null);
    function remainder(quote) {
      if (!quote || !item.draft || item.draft.text!==field.value || (inserted && !valid())) return '';
      return remainingAnswer(field.value,item.revision,trip.confirmed());
    }
    const omit=button('m3in-omit','Сверить без устаревших фраз',event=>{
      if (!active() || omit.hidden || event.detail>1 || !preview.hidden || changed || !trip.panel.hidden) return;
      const quote=trip.value(), text=remainder(quote);
      if (!text || !draftReview(quote).conflict) return update();
      remember();
      partial={draft:item.draft,confirmed:item.confirmed,text};
      verified.checked=false;
      field.hidden=true;
      update();
      kept.focus();
    });
    function returnToDraft() {
      edit();
      // Restore the price summary above the field before revealing the selection.
      update();
      resume();
    }
    const backToDraft=button('m3in-back-draft','Вернуться к черновику',event=>{
      if (!active() || !partial || backToDraft.hidden || event.detail>1) return;
      returnToDraft();
    });
    function currentPartial(quote) {
      return quote && item.draft===partial.draft && item.confirmed===partial.confirmed &&
        field.value===item.draft.text && (!inserted || valid());
    }
    function update() {
      const quote=trip.value();
      if (quote===null && !preview.hidden) edit();
      if (partial && (!currentPartial(quote) || changed || !trip.panel.hidden)) edit();
      trip.update(!preview.hidden,quote);
      receipt.hidden=!quote || !preview.hidden;
      const summary=receipt.hidden?'':quote;
      if (receipt.textContent!==summary) receipt.textContent=summary;
      const available=preview.hidden && valid() && !field.value;
      insert.hidden=!available;
      compare.hidden=!canCompare();
      if (compare.hidden) comparing=false;
      compare.setAttribute('aria-expanded',String(comparing));
      const label=comparing?'Скрыть подсказку':'Сверить с Ghost';
      if (compare.textContent!==label) compare.textContent=label;
      idea.hidden=!available && !comparing;
      const hint=idea.hidden?'':ghostText();
      // An incoming suggestion can already match an independent manual
      // answer. Show the text without inventing a difference or an insertion.
      difference.hidden=!comparing || field.value===hint;
      if (!difference.hidden) {
        const {start,proposed}=firstDifference(field.value,hint);
        const change=el('mark','',proposed);
        if (!proposed.trim()) {
          change.className='m3in-gap';
          change.title=proposed?'Пробел или перенос строки':
            start<hint.length?'В подсказке нет этого фрагмента':'Конец подсказки';
          change.setAttribute('role','img');
          change.setAttribute('aria-label',change.title);
        }
        idea.replaceChildren(hint.slice(0,start),change,hint.slice(start+proposed.length));
      } else if (idea.textContent!==hint || idea.childElementCount) idea.textContent=hint;
      const ready=preview.hidden && !changed && quote!==null && trip.panel.hidden;
      const revised=ready && item.revision;
      const {required,conflict,action}=partial?{required:true}:ready?draftReview(quote):{};
      omit.hidden=!conflict || !remainder(quote);
      kept.hidden=backToDraft.hidden=!partial;
      if (partial && kept.textContent!==partial.text) kept.textContent=partial.text;
      locate.hidden=!action;
      if (action && locate.textContent!==action) locate.textContent=action;
      confirmText.hidden=!required;
      const prompt=partial?'Сверил оставшийся текст с подборкой':
        revised?'Сверил свой текст и вывод с новыми условиями':'Сверил сумму и условия по текущему запросу';
      if (required && reviewLabel.textContent!==prompt) reviewLabel.textContent=prompt;
      verified.disabled=confirmText.hidden || !!conflict;
      only.hidden=!!partial || confirmText.hidden || !quote;
      const warning=!preview.hidden?'':changed?'Диалог изменился. Обновите переписку перед сверкой.':
        quote===null?'Подборка требует сверки. Проверьте цены и условия.':
        partial?'Проверьте оставшийся текст. Полный черновик сохранён.':
        revised?revised.message+(conflict?'\n'+conflict:required?'\nСверьте суммы и выводы в своём тексте.':''):
        conflict || (required?'Сверьте сумму в тексте с актуальной ценой или уберите её.':
        quote && field.value?'Сверьте суммы и выводы в своём тексте с подборкой.':
        review?'Сверьте ответ с последней репликой, условиями и полной ценой.':'');
      if (note.textContent!==warning) note.textContent=warning;
      note.hidden=!warning;
      check.disabled=composing || changed || !trip.panel.hidden || quote===null || (!quote && !field.value.trim()) ||
        !!conflict || (!!required && !verified.checked);
      check.textContent=!preview.hidden?'К правке':required?'Предпросмотр':quote && field.value?'Сверил текст · посмотреть':review?'Сверил · посмотреть':'Предпросмотр';
      const current=listedRow(row);
      visible.get(current)?.classList.toggle('m3in-has-draft',!current.deliveryCheck && hasDraft(row));
    }
    // The control survives an automatic refresh. Never retarget a held
    // pointer or key to a new proposal, even when both texts are identical.
    let version=0, pressed=null;
    const insert=button('m3in-insert','Вставить Ghost',event=>{
      const start=pressed;
      pressed=null;
      // Assistive activation can produce a click without a preceding press.
      if (start===null ? event.detail>0 : start!==version) return;
      if (!active() || insert.hidden || !preview.hidden || field.value) return;
      if (!valid()) return update();
      verified.checked=false;
      field.value=suggestion.text;
      inserted=ghostHistory=true;
      if (event.isTrusted && field.value===ghostText()) exposure?.inserted(suggestion);
      if (multiple) review=true;
      update();
      field.focus();
      selectAnswer(field.value.length,field.value.length);
    });
    insert.addEventListener('pointerdown',()=>{pressed=version});
    insert.addEventListener('pointercancel',()=>{pressed=null});
    insert.addEventListener('keydown',event=>{
      if (event.key!==' ' && event.key!=='Enter') return;
      if (event.repeat) { event.preventDefault(); return; }
      pressed=version;
    });
    verified.addEventListener('change',()=>{if (active()) update()});
    const locate=button('m3in-locate','',()=>{
      if (!active() || locate.hidden || changed || !preview.hidden || !trip.panel.hidden) return;
      const quote=trip.value();
      const range=quote && draftReview(quote).range;
      if (!range) return update();
      field.focus();
      selectAnswer(...range);
      remember();
    });
    const only=button('m3in-only','Посмотреть только подборку',event=>{
      if (!active() || only.hidden || !preview.hidden || changed || !trip.panel.hidden || event.detail>1) return;
      const quote=trip.value();
      if (!quote) return update();
      remember();
      preview.textContent=quote;
      preview.hidden=false;
      field.hidden=true;
      update();
      preview.focus();
    });
    const check=button('m3in-check','Предпросмотр',event=>{
      if (!active() || changed || !trip.panel.hidden || event.detail>1) return;
      const quote=trip.value();
      if (quote===null || (!quote && !field.value.trim())) {edit();update();return}
      if (inserted && !valid()) return sync(null);
      if (preview.hidden) {
        const answer=partial?partial.text:field.value;
        if (partial) {
          if (!verified.checked || !currentPartial(quote) || answer!==remainder(quote)) return update();
          resetPartial();
        } else {
          const {required,conflict}=draftReview(quote);
          if (conflict || (required && !verified.checked)) return update();
          remember();
        }
        preview.textContent=[answer,quote].filter(Boolean).join('\n\n');
        preview.hidden=false;
        field.hidden=true;
        proposeNext();
        update();
        preview.focus({preventScroll:true});
        preview.scrollIntoView({block:'start'});
      } else returnToDraft();
    });
    function leave() {
      comparing=false;
      verified.checked=false;
      remember();
      trip.close();
      edit();
      note.textContent=receipt.textContent=idea.textContent=field.value='';
    }
    const tools=el('div','m3in-draft-tools');
    tools.append(compare,difference,idea,insert,trip.toggle);
    body.append(tools,trip.panel,receipt,note,locate,field,omit,kept,backToDraft,confirmText,only,preview,advance);
    actions.append(check);
    function bindField() {
      field.addEventListener('input',onInput);
      field.addEventListener('compositionend',endComposition);
    }
    // Deleting the text does not remove the proposal from native undo.
    // Only rotate a field that actually received a Ghost. Keep the manager's
    // value, selection and scroll position, never the old edit history.
    function clearGhostHistory() {
      if (!ghostHistory || composing) return;
      ghostHistory=false;
      const old=field, focused=doc.activeElement===old;
      const {selectionStart,selectionEnd,selectionDirection,scrollTop}=old;
      old.removeEventListener('input',onInput);
      old.removeEventListener('compositionend',endComposition);
      field=old.cloneNode(false);
      field.value=old.value;
      old.value='';
      bindField();
      old.replaceWith(field);
      if (focused && active()) field.focus({preventScroll:true});
      field.setSelectionRange(selectionStart,selectionEnd,selectionDirection);
      field.scrollTop=scrollTop;
    }
    function endComposition(event) {
      if (!composing) return;
      composing=false;
      const target=event.currentTarget, replaced=replacedDuringInput;
      replacedDuringInput=false;
      // Cancellation can reveal an old insertion even if the new suggestion
      // has already arrived. Only a personal edit may survive that change.
      if (!event.data && (replaced || !valid())) field.value=item.draft?.text ?? '';
      onInput(event);
      queueMicrotask(()=>{
        if (target===field && (replaced || !valid())) clearGhostHistory();
      });
    }
    function onInput(event) {
      if (!active() || field.hidden) return;
      verified.checked=false;
      // Do not save provisional IME text or disturb the composing control.
      if (ghostHistory && event.isComposing) {
        composing=check.disabled=true;
        return;
      }
      if (ghostHistory && !valid() && (event.inputType==='historyUndo' || event.inputType==='historyRedo')) {
        field.value=item.draft?.text ?? '';
        return sync(null);
      }
      if (comparing && field.value===ghostText()) comparing=false;
      if (ghostHistory && field.value===ghostText()) {
        inserted=true;
        // Undo back to the exact proposal is not a personal edit.
        delete item.draft;
        if (!valid()) return sync(null);
      } else if (field.value) {
        item.draft={text:field.value};
        remember();
      } else {
        delete item.draft;
        inserted=review=false;
      }
      update();
    }
    bindField();
    function restore(reviewPlan=false) {
      field.value=item.draft?.text ?? (inserted && valid()?suggestion.text:'');
      if (reviewPlan) trip.build();
      update();
      resume(reviewPlan);
    }
    function sync(next,stale=false,live=false) {
      if (suggestion!==next || stale) {
        version++;
        comparing=!!(live && next && !stale && active());
      }
      suggestion=next;
      changed=stale;
      if (stale) {
        if (live) trip.invalidate();
        else trip.close();
      }
      if (stale || (ghostHistory && !valid())) {
        if (composing && ghostHistory) replacedDuringInput=true;
        verified.checked=false;
        if (!item.draft && !composing) field.value='';
        inserted=false;
        review=!!item.draft;
        edit();
        clearGhostHistory();
      }
      if (!active()) return;
      update();
      // A long question and hint can push the focused answer out of the
      // editor viewport. Keep the native caret, selection and undo stack.
      if (live && !idea.hidden && doc.activeElement===field) field.scrollIntoView({block:'nearest'});
    }
    return {sync,restore,leave,reveal,destroy() {
      if (active()) leave();
      else trip.close();
      resetPartial();
      suggestion=null;
      note.textContent='';
      field.value=preview.textContent=receipt.textContent=idea.textContent='';
      body.replaceChildren();
      actions.replaceChildren();
    }};
  }
  // Keep the only copy of each loaded file in this transcript. A thumbnail
  // and its viewer share one request. Off-screen photos release their bytes.
  function conversationMedia(view) {
    const labels={image:'Фото',video:'Видео',audio:'Аудио',file:'Документ'};
    const files=new Map(), targets=new Map(), waiting=new Set();
    let stopped=false, opened=null, loading=0, observer;
    const active=()=>!stopped && !closed && !root.hidden && !doc.hidden && rendered===view.messages &&
      selected?.id===view.header.id && (!connect || doc.hasFocus()) && reader.isCurrent(selected);
    function release(file) {
      if (opened?.file===file || file.visible) return;
      waiting.delete(file);
      file.request?.controller.abort();
      file.request=null;
      if (file.url) page.URL.revokeObjectURL(file.url);
      file.url=null;
      if (file.thumb) file.thumb.textContent=file.label;
    }
    function fetchFile(file) {
      if (file.url) return Promise.resolve(file.url);
      if (file.request) return file.request.promise;
      const controller=new AbortController();
      const request={controller};
      file.request=request;
      request.promise=boundedManagerRead(controller,signal=>readAttachment(file.fields,signal)).then(blob=>{
        if (!active() || file.request!==request) throw new Error('unavailable');
        if (blob.tooLarge) throw new Error('media_size_limit');
        file.mime=blob.type;
        file.url=page.URL.createObjectURL(blob);
        return file.url;
      }).finally(()=>{if (file.request===request) file.request=null});
      return request.promise;
    }
    function pump() {
      while (active() && waiting.size && loading<2) {
        const file=waiting.values().next().value;
        waiting.delete(file);
        const thumb=file.thumb;
        const ticket=++file.ticket;
        loading++;
        thumb.textContent='Загружаем фото…';
        const current=()=>active() && file.visible && file.ticket===ticket && thumb.isConnected;
        const failed=()=>{if (current()) thumb.textContent='Фото · открыть'};
        fetchFile(file).then(url=>{
          if (!current()) return;
          if (!file.mime.startsWith('image/')) return failed();
          const img=el('img','');
          img.alt=file.label;
          img.addEventListener('error',failed,{once:true});
          img.src=url;
          thumb.replaceChildren(img);
        }).catch(failed).finally(()=>{loading--;pump()});
      }
    }
    function closeMedia() {
      if (!opened) return;
      const {dialog,file}=opened;
      opened=null;
      const player=dialog.querySelector('audio,video');
      if (player) { player.pause(); player.removeAttribute('src'); player.load() }
      dialog.close();
      dialog.replaceChildren();
      dialog.remove();
      release(file);
    }
    async function show(file,opener) {
      if (!active() || opened || !chat.contains(opener)) return;
      const dialog=el('dialog','m3in-viewer');
      const top=el('header','m3in-person');
      top.append(el('strong','',file.label),button('m3in-close','Закрыть',closeMedia));
      dialog.setAttribute('aria-label',file.label);
      const body=el('div','m3in-content','Загрузка…');
      body.setAttribute('aria-live','polite');
      dialog.append(top,body);
      dialog.addEventListener('cancel',event=>{event.preventDefault();closeMedia()});
      chat.append(dialog);
      opened={dialog,file};
      dialog.showModal();
      try {
        const url=await fetchFile(file);
        if (!active() || opened?.dialog!==dialog) return;
        const kind=file.mime.split('/')[0];
        const ext={'image/jpeg':'jpg','image/png':'png','image/gif':'gif','image/webp':'webp',
          'video/mp4':'mp4','video/webm':'webm','audio/ogg':'ogg','audio/mpeg':'mp3',
          'audio/mp4':'m4a','audio/wav':'wav','audio/webm':'webm','application/pdf':'pdf'}[file.mime] || 'bin';
        body.replaceChildren();
        const download=el('a','m3in-save','Скачать файл'+(ext==='bin'?'':' · '+ext.toUpperCase()));
        download.href=url;
        download.download='attachment-'+file.fields.message_id+'-'+(file.fields.attachment+1)+'.'+ext;
        if (['image','audio','video'].includes(kind)) {
          const node=el(kind==='image'?'img':kind,'');
          if (kind==='image') {
            node.alt=file.label;
            node.addEventListener('click',()=>node.classList.toggle('m3in-zoom'));
          } else {
            node.controls=true;
            node.preload='metadata';
            node.playsInline=true;
          }
          node.addEventListener('error',()=>{
            if (opened?.dialog===dialog && active()) body.textContent='Просмотр недоступен. Можно скачать файл.';
          },{once:true});
          node.src=url;
          body.append(node);
        } else body.textContent='Файл готов к скачиванию';
        dialog.append(download);
      } catch (error) {
        if (active() && opened?.dialog===dialog) body.textContent=error.message==='media_size_limit'
          ? 'Файл превышает лимит загрузки Telegram (20 МБ).'
          : 'Не удалось открыть вложение. Обновите диалог и попробуйте ещё раз.';
      }
    }
    function add(parent,message,preview) {
      if (!message.files?.length || !readAttachment) {
        parent.append(el('small','','Вложение недоступно'));
        return;
      }
      const group=el('div','m3in-files');
      for (const part of message.files) {
        if (!files.has(part)) files.set(part,{ticket:0,label:labels[part.type]+' №'+(part.index+1),
          fields:{conversation_id:view.header.id,message_id:message.id,attachment:part.index,revision:part.revision}});
        const file=files.get(part);
        const control=button('m3in-file',file.label,()=>show(file,control));
        control.setAttribute('aria-label','Открыть · '+file.label);
        control.setAttribute('aria-haspopup','dialog');
        group.append(control);
        if (preview && part.type==='image' && page.IntersectionObserver) {
          control.classList.add('m3in-thumb');
          file.thumb=control;
          targets.set(control,file);
          observer??=new page.IntersectionObserver(entries=>{
            if (!active()) return;
            for (const entry of entries) {
              const target=targets.get(entry.target);
              target.visible=entry.isIntersecting;
              if (target.visible) waiting.add(target);
              else release(target);
            }
            pump();
          });
          observer.observe(control);
        }
      }
      parent.append(group);
    }
    function destroy() {
      if (stopped) return;
      stopped=true;
      observer?.disconnect();
      closeMedia();
      for (const file of files.values()) { file.visible=false; release(file) }
      for (const node of chat.querySelectorAll('.m3in-file')) {
        node.disabled=true;
        node.textContent='Обновите диалог';
      }
      targets.clear();
      files.clear();
    }
    return {add,destroy};
  }
  let media=null;
  function clearChat(live=false) {
    exposure?.stop();
    exposure=null;
    media?.destroy();
    media=null;
    if (!live) closeSwitcher();
    if (layout) page.cancelAnimationFrame(layout.frame);
    layout=null;
    if (!live) {
      composer?.destroy();
      composer=null;
    }
    jumpState?.observer.disconnect();
    jumpState=null;
    clearMark();
    rendered=ghost=null;
    if (!live) chat.replaceChildren();
    else for (const child of [...chat.children]) {
      if (!child.matches('dialog.m3in-compose')) child.remove();
    }
  }
  // All three belong to this admitted snapshot. Never carry a control across a reload.
  const searchText=new Map();
  let visible=new Map(), lastFilter=null, previousFilter=null, missedPosition=null;
  // Only the first explicit search in a newly opened row may continue
  // a message filter. Do not carry names or later edits into the transcript.
  let pendingQuery='';
  // Only the admitted list projection belongs in a preview. Do not select
  // a conversation, fetch history or change the reader's Ghost lifecycle.
  let sheet=null, hold=null;
  function cancelHold() {
    if (hold) page.clearTimeout(hold.timer);
    hold=null;
  }
  function dismissPreview(restore=false) {
    cancelHold();
    if (!sheet) return;
    const {dialog,opener,observer}=sheet;
    observer.disconnect();
    sheet=null;
    dialog.close();
    dialog.replaceChildren();
    dialog.remove();
    if (restore && list.contains(opener)) {
      opener.focus({preventScroll:true});
      opener.scrollIntoView({block:'nearest'});
    }
  }
  // The list compares normalized text. Map just its first hit back to the
  // original message on demand, without building offsets for every row.
  function previewMatch(row,body) {
    const query=lastFilter?.query,fields=searchText.get(row);
    if (!query || !fields || fields.name.includes(query) || composingList()) return;
    const hit=fields.preview.indexOf(query);
    if (hit<0) return;
    const text=row.preview,source=text.trimStart(),lead=text.length-source.length;
    const units=new RegExp(horizontalGap.source+'|'+russianPair.source+'|.','gisu');
    let offset=0,start;
    for (const {0:unit,index} of source.matchAll(units)) {
      // Keep whole letters even when lowercasing expands a character.
      offset+=(unit.length===1 ? unit : canonical(unit)).toLowerCase().length;
      if (offset<=hit) continue;
      start??=lead+index;
      if (offset<hit+query.length) continue;
      const end=lead+index+unit.length;
      const mark=el('mark','',text.slice(start,end));
      body.replaceChildren(text.slice(0,start),mark,text.slice(end));
      return mark;
    }
  }
  // One admitted list. Borrow its actual controls for the modal so that
  // ordering, filtering, previews and row identity stay on the desktop path.
  const mobile=page.matchMedia('(max-width: 700px)');
  let switcher=null;
  function closeSwitcher(restore=false) {
    if (!switcher) return;
    const {dialog,opener,close}=switcher;
    switcher=null;
    dismissPreview();
    close.remove();
    shell.prepend(side);
    dialog.close();
    dialog.remove();
    if (restore && (chat.contains(opener) || nav?.contains(opener))) opener.focus({preventScroll:true});
  }
  function changeChat(event) {
    showSwitcher(event.currentTarget);
  }
  function showSwitcher(opener) {
    if (closed || busy || sheet || switcher || !mobile.matches || (!chat.contains(opener) && !nav?.contains(opener)) ||
        root.hidden || doc.hidden || !root.isConnected || (connect && !doc.hasFocus()) ||
        chat.querySelector('dialog[open],.m3in-find')) return;
    const dialog=el('dialog','m3in-switcher');
    dialog.setAttribute('aria-label','Выбор диалога');
    function cancel(event) {
      event.preventDefault();
      if (switcher?.dialog===dialog) closeSwitcher(true);
    }
    const close=button('m3in-close','Закрыть',cancel);
    dialog.addEventListener('cancel',cancel);
    switcher={dialog,opener,close};
    bar.append(close);
    dialog.append(side);
    shell.append(dialog);
    dialog.showModal();
    const target=visible.get(listedRow(selected)) || close;
    target.focus({preventScroll:true});
    target.scrollIntoView({block:'nearest'});
  }
  function canUseList() {
    return !mobile.matches || !selected || !!switcher;
  }
  function previewRow(row,item,opener) {
    cancelHold();
    if (closed || sheet || !canUseList() || root.hidden || doc.hidden || !root.isConnected ||
        visible.get(row)!==item || !list.contains(item) || (connect && !doc.hasFocus())) return;
    if (busy) {
      queuedOpen={key:draftKey(row),preview:true,more:opener!==item};
      notice.textContent='Обновляем просмотр…';
      return;
    }
    const dialog=el('dialog','m3in-sheet');
    dialog.setAttribute('aria-label','Быстрый просмотр');
    const header=el('header','m3in-person');
    const close=button('m3in-close','Закрыть',()=>dismissPreview(true));
    header.append(el('strong','',row.name||'Без имени'),close);
    const body=el('p','',row.preview||'Нет текста');
    const mark=previewMatch(row,body);
    const provider=el('small','',channelLabel(row));
    dialog.append(header,provider,body);
    const actions=el('footer','m3in-person');
    if (!row.idea && row.queueReason) dialog.append(queueMeta(row));
    else if (ideas && row.action) {
      const [action,why]=ideaFor(row);
      dialog.append(el('small','m3in-why',[action,why].filter(Boolean).join(' · ')));
      explainRank(dialog,row.idea);
      explainPlan(dialog,row);
    }
    if (!row.queueReason && row.reason && row.priority!=='recent') actions.append(el('small','',row.reason));
    if (!perspective && row.ideaLane!=='watch') actions.append(button('m3in-enter',isSelected(row)?'К диалогу':'Открыть диалог',()=>{
      if (sheet?.dialog!==dialog || closed || busy || root.hidden || doc.hidden ||
          visible.get(row)!==item || !list.contains(item) || (connect && !doc.hasFocus())) return;
      dismissPreview();
      // A return to an open chat must not refresh it or reset its reading position.
      if (isSelected(row)) {
        if (switcher) return closeSwitcher(true);
        (chat.querySelector('.m3in-history') || chat).focus({preventScroll:true});
        return;
      }
      openRow(row,item);
      if (selected===row) chat.focus({preventScroll:true});
    }));
    dialog.append(actions);
    if (!perspective && row.ideaLane!=='watch' && ideas && !row.idea?.salesCheck && !row.idea?.backlog && !row.idea?.departureSoon) addTripShortcuts(dialog,row,item);
    ideaActions(dialog,row,item);
    dialog.addEventListener('cancel',event=>{
      event.preventDefault();
      dismissPreview(true);
    });
    // Reflow can turn a short message into a scrollable one. Follow the
    // match on rotation only while the reader has not scrolled away.
    let placed=0,follow=Boolean(mark);
    function layout() {
      if (sheet?.dialog!==dialog) return;
      const limit=body.scrollHeight-body.clientHeight;
      if (limit<=0) {
        body.removeAttribute('tabindex');
        placed=0;
        return;
      }
      body.tabIndex=0;
      if (body.scrollTop!==Math.min(placed,limit)) follow=false;
      if (!follow) return;
      const top=mark.getBoundingClientRect().top-body.getBoundingClientRect().top;
      body.scrollTop+=top-body.clientHeight/3;
      placed=body.scrollTop;
    }
    const observer=new page.ResizeObserver(layout);
    sheet={dialog,opener,observer,row,provider};
    shell.append(dialog);
    dialog.showModal();
    layout();
    observer.observe(body);
  }
  function bindPreview(row,item) {
    const entry=el('div','m3in-entry');
    const more=button('m3in-more','···',()=>previewRow(row,item,more));
    more.setAttribute('aria-label',previewLabel(row));
    more.setAttribute('aria-haspopup','dialog');
    entry.append(item,more);
    // Escape can close the dialog before pointerup. Discard the click from
    // this press only, leaving the keyboard and the next tap independent.
    let consumed=false;
    item.addEventListener('click',event=>{
      if (consumed && event.detail>0) event.stopImmediatePropagation();
    },true);
    item.addEventListener('pointerdown',event=>{
      cancelHold();
      if (!event.isPrimary || event.button!==0 || sheet) return;
      consumed=false;
      const timer=page.setTimeout(()=>{
        consumed=true;
        previewRow(row,item,item);
      },500);
      hold={timer,id:event.pointerId,x:event.clientX,y:event.clientY};
    });
    item.addEventListener('contextmenu',event=>{
      if (hold || sheet) event.preventDefault();
    });
  }
  list.addEventListener('pointermove',event=>{
    if (hold && (event.pointerId!==hold.id ||
        Math.hypot(event.clientX-hold.x,event.clientY-hold.y)>9)) cancelHold();
  });
  list.addEventListener('pointerout',event=>{
    if (hold && !event.target.closest('.m3in-row')?.contains(event.relatedTarget)) cancelHold();
  });
  for (const type of ['pointerup','pointercancel','lostpointercapture']) list.addEventListener(type,cancelHold);
  list.addEventListener('scroll',cancelHold);
  side.addEventListener('scroll',cancelHold);
  function clearRows() {
    resetDecisionsView();
    // CORE gives us at most 240 characters. On a new read an unchanged
    // prefix cannot prove that the rest of a long message is still the same.
    if (!perspective) for (const decision of decisions.values()) {
      if (Array.from(decision.preview).length>=240) decision.recheck=true;
    }
    queuedOpen=null;
    dismissPreview();
    pendingQuery='';
    channelFilter.hidden=true;
    for (const filter of reviewCategories) filter.jump.remove();
    reviewTotal.remove();
    searchText.clear();
    duplicates.clear();
    allUrgent=unownedOnly=false;
    unowned.hidden=true;
    waitingLabel.textContent='';
    urgentButtons.clear();
    urgentBox.replaceChildren();
    visible.clear();
    lastFilter=previousFilter=missedPosition=null;
    rows=[];
    list.replaceChildren();
  }
  function wipe() {
    closePerspective();
    stopFeed();
    setPagination();
    reviewOpen=foldedSearch=false;
    reviewFilter=null;
    foreground=null;
    journeys.clear();
    pendingDecision?.controller.abort();
    pendingDecision=null;
    awaitingReview=null;
    postponed.open=false;
    decisions.clear();
    clearChat();
    clearRows();
    selectedChannel=channelFilter.value='';
    selected=anchor=null;
    more=false;
    search.value='';
    notice.textContent='';
    shell.classList.remove('m3in-open');
  }
  function openRow(row,item) {
    if (row.ideaLane==='watch') return;
    if (perspective || closed || sheet || root.hidden || doc.hidden || visible.get(row)!==item || !list.contains(item)) return;
    // A tap during return is an intent only. Never pass an old row to the reader.
    if (busy) {
      queuedOpen={key:draftKey(row)};
      notice.textContent='Открываем диалог…';
      return;
    }
    visible.get(listedRow(selected))?.setAttribute('aria-pressed','false');
    selected=row;
    const query=search.value.trim();
    pendingQuery=query && !composingList() && normalize(query)===lastFilter.query
      && !searchText.get(row).name.includes(lastFilter.query) ? query : '';
    item.setAttribute('aria-pressed','true');
    return reader.open(row);
  }
  // One action per trip. A quote always needs a new review, even with a
  // manual answer. An untouched Ghost never becomes a resumable draft.
  function resumeAction(trip) {
    return trip?.plan?'plan':trip?.draft?.text.trim()?'answer':null;
  }
  // Keep names, amounts and draft text out of the list projection. A tap
  // rereads even an already open chat before restoring the selected trip.
  function addTripShortcuts(dialog,row,item) {
    const trips=journeys.get(draftKey(row))?.items;
    if (!trips) return;
    const controls=el('div','m3in-decide');
    for (let index=0;index<trips.length;index++) {
      const action=resumeAction(trips[index]);
      if (!action) continue;
      const label=(action==='plan'?'Сверить подборку':'Продолжить ответ')+(trips.length>1?' · поездка '+(index+1):'');
      const review=button('m3in-resume-'+action,label,async event=>{
        if (event.detail>1 || sheet?.dialog!==dialog || !ideas || closed || busy ||
            visible.get(row)!==item || !list.contains(item) || root.hidden || doc.hidden ||
            (connect && !doc.hasFocus())) return;
        dismissPreview();
        if (!await openRow(row,item) || row!==selected || closed || !ideas || !root.isConnected ||
            visible.get(row)!==item || doc.querySelector('dialog[open],.m3-menu[open]') ||
            (connect && !doc.hasFocus())) return;
        composer?.resumeTrip(index,action);
      });
      review.setAttribute('aria-haspopup','dialog');
      controls.append(review);
    }
    if (controls.childElementCount) dialog.append(controls);
  }
  // The admitted inbox supplies order and direction. Never predict a reply
  // from an outgoing message, a task title or a callback label.
  let ideaClock, calendar;
  function calendarDay(day) {
    if (!/^\d{4}-\d\d-\d\d$/.test(day) || parseMessageTime(day+'T00:00:00Z')===null) return '';
    calendar??=new Intl.DateTimeFormat('ru-RU',{year:'numeric',month:'short',day:'numeric',timeZone:'UTC'});
    return calendar.format(Date.parse(day+'T00:00:00Z'));
  }
  function briefTime(stamp) {
    ideaClock??=new Intl.DateTimeFormat('ru-RU',{day:'numeric',month:'short',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'});
    return ideaClock.format(typeof stamp==='number'?stamp*1000:parseMessageTime(stamp));
  }
  const reviewOutcomes={
    revisit:'Вернуться к диалогу',sent:'Подборка отправлена',waiting:'Ждём решения',
    booking:'Оформляем',irrelevant:'Пока неактуально'
  };
  function reviewLabel(row) {
    if (row.review.outcome) return reviewOutcomes[row.review.outcome]+' · '+briefTime(row.review.until)+' МСК';
    return 'Проверено до '+briefTime(row.review.until || row.review.deadline)+'\u00a0МСК';
  }
  // The server ranks the whole queue. Keep the primary reason and any
  // outstanding deadline visible together, even on a narrow phone.
  function queueMeta(row) {
    const meta=el('span','m3in-meta m3in-ranked');
    meta.dataset.reason=row.queueReason;
    meta.append(el('span','m3in-action',row.reason));
    if (row.priority==='unassigned' && row.queueReason!=='unassigned') meta.append(el('span','','Без менеджера'));
    if (editedTurns.has(row)) meta.append(el('span','','Сообщение изменено'));
    function clock(cls,label,stamp) {
      const time=el('time',cls,label+briefTime(stamp)+' МСК');
      time.dateTime=stamp;
      meta.append(time);
    }
    if (row.waitingSince) clock('m3in-wait',row.queueReason==='waiting'?'с ':'Ждёт с ',row.waitingSince);
    if (row.due) clock('m3in-due',['task','promise'].includes(row.queueReason)?'':'Срок · ',row.due);
    if (!row.waitingSince && !row.due) {
      if (row.recorded) clock('m3in-date','',row.recorded);
      else if (row.day) {
        const day=el('time','m3in-date',calendarDay(row.day));
        day.dateTime=row.day;
        meta.append(day);
      }
    }
    return meta;
  }
  // Ideas describes the next action. Only a verified conversation supplies reply text.
  // Never dismiss a turn by its wording or demote an assignment or a deadline.
  function thanksOnly(row) {
    return /^(?:спасибо(?: большое)?|большое спасибо|благодарю|и вам)[!.… ]*$/u.test(normalize(row.preview));
  }
  function courtesy(row) {
    return row.action==='reply' && row.priority==='recent' && thanksOnly(row);
  }
  function ideaRank(row) {
    if (courtesy(row)) return 6;
    if (row.freshQuestion && (row.action!=='task' || !thanksOnly(row))) return 0;
    if (row.freshDeadline) return 1;
    return row.action==='task'?2:row.action==='reply'?3:row.action==='assign'?4:5;
  }
  const editedTurns=new WeakSet();
  const ideaLabels={
    reply:'Ответить туристу',clarify:'Уточнить детали',check_offer:'Проверить предложение',
    prepare_selection:'Подготовить подборку',check_booking:'Проверить условия брони',
    promise:'Проверить обещание',task:'Проверить задачу',assign:'Найти ответственного',review:'Проверить переписку',
    reprice:'Актуализировать цену и уточнить решение',ask_review:'Узнать, как прошла поездка',
    early_booking:'Проверить раннее бронирование',new_year:'Напомнить о турах на Новый год'
  };
  const salesChecks={
    checkout:['Проверить, оформлена ли бронь','Турист спрашивал о покупке'],
    decision:['Проверить дату бронирования','Турист назвал день бронирования'],
    changes:['Сверить новые условия','Подборка может не совпадать с запросом'],
    opportunity:['Проверить интерес к подборке','До вылета три недели или меньше'],
    terms:['Проверить интерес к бронированию','Обсудили оплату или порядок оформления'],
    first_check:['Проверить первый ответ','С момента заявки прошли сутки или больше'],
    origin:['Сверить город вылета','Варианты не подходят по городу вылета'],
    party:['Сверить состав группы','В расчёте меньше взрослых'],
    date:['Сверить дату вылета','В подборке другие даты']
  };
  function smartReason({reason,at,since,day,longWait,offerAt,departureSoon},compact=false) {
    if (offerAt) return 'С '+briefTime(offerAt)+' МСК нет ответа на предложение';
    if (reason==='near_departure' || reason==='later_departure') {
      return 'Вылет '+calendarDay(day)+(reason==='near_departure'?' · осталось до 3 недель':' · ждём решения');
    }
    if (reason==='returned') return 'Возврат по плану '+calendarDay(day)+' · попросить отзыв на картах';
    if (reason==='early_interest' || reason==='past_early') {
      return (reason==='past_early'?'Уже бронировали заранее':'Ранее интересовались')+
        ' · сверить скидку и минимальную предоплату';
    }
    if (reason==='holiday_interest') return 'Спрашивали о праздниках · проверить актуальные варианты';
    const labels={overdue:'Просрочено',due:'Срок наступил',soon:'Скоро срок',planned:'В плане',
      booking:'Готовы бронировать',urgent:departureSoon?'Вылет в ближайшие 3 дня':'Срочный вопрос',
      waiting:'Ждёт ответа',incoming:'Новое сообщение',
      new_request:'Первый ответ',
      restricted:'Не писать',review:'Нужна проверка',unassigned:'Без менеджера'};
    const task=['overdue','due','soon','planned','restricted'].includes(reason);
    // The amber badge already says why this wait matters.
    if (longWait && reason==='waiting' && !compact) {
      return [since && 'С '+briefTime(since)+' МСК',at && 'Срок '+briefTime(at)+' МСК'].filter(Boolean).join(' · ');
    }
    const wait=since && !task?(reason==='waiting'?' с ':compact?' · с ':' · ждёт с ')+briefTime(since)+' МСК':'';
    const deadline=at?(task?' · ':' · срок ')+briefTime(at)+' МСК':'';
    const now=!compact && !task && reason!=='review' && !departureSoon?'Сейчас · ':'';
    return now+labels[reason]+wait+deadline;
  }
  function ideaFor(row) {
    const [action,reason]=ideaAction(row);
    return [action,editedTurns.has(row)?'Сообщение изменено'+(row.idea && reason?' · '+reason:''):reason];
  }
  function explainRank(parent,idea) {
    if (idea?.longWait) parent.append(el('span','m3in-long-wait','Долго ждёт'));
    if (idea?.profit || idea?.baseline)
      parent.append(el('small','m3in-forecast',idea.profit?'С учётом прогноза':
        idea.contextual?'Оценка по переписке':'Базовый прогноз'));
  }
  function explainPlan(parent,row) {
    const plan=row.salesPlan;
    if (!plan) return;
    const steps={
      first:'Заявка без ответа по существу. Проверьте запрос и предложите варианты.',
      booking:'Есть вопрос по оформлению. Проверьте, что ещё нужно для бронирования.',
      correct:'Условия расходятся с запросом. Проверьте, что нужно изменить в подборке.',
      terms:'Остались вопросы по условиям. Сверьте детали с предложением.',
      near:'Возможен близкий вылет. Проверьте наличие мест и цену на нужную дату.',
      reply:'Проверьте последнее обращение и уточните, что нужно туристу сейчас.',
      confirm:'Не все условия подтверждены. Сверьте даты, состав и общий бюджет.',
      match:'Уточните, какой вариант заинтересовал и что мешает бронированию.',
      request:'Есть интерес к туру. Сверьте последние пожелания с доступными вариантами.'
    };
    const fit={match:'Проверенные условия совпадают',partial:'Частичное совпадение',mismatch:'Есть расхождение',unknown:'Мало данных для сравнения'};
    const panel=el('div','m3in-plan');
    panel.append(el('strong','',fit[plan.fit]),el('span','',steps[plan.reason]));
    if (plan.commission!=='unknown') {
      const band=value=>value.replace('under','до ').replace('-','–').replace(/([0-9])([0-9]{3})(?![0-9])/g,'$1 $2');
      panel.append(el('span','m3in-estimate','Шанс покупки ≈ '+band(plan.chance)+' % · Ожидаемая комиссия ≈ '+band(plan.commission)+' ₽'));
    }
    panel.append(el('small','','Пересчёт приоритета · '+briefTime(plan.next_at)+' МСК'));
    parent.append(panel);
  }
  function ideaAction(row) {
    if (row.ideaLane==='watch') return ['Ищет тур самостоятельно',briefTime(row.recorded)+' МСК · Наблюдение'];
    // recorded/day date the last message, never the delivery failure.
    if (row.deliveryCheck) return ['Проверить доставку','После ошибки нет ответа в чате'];
    if (row.review?.until) return [reviewLabel(row),'Личная отметка'];
    if (row.idea?.backlog) {
      const stamp=row.recorded || row.idea.since;
      const date=stamp?briefTime(stamp)+' МСК':calendarDay(row.day);
      return [ideaLabels.review,row.idea.unanswered ? ['Без ответа',date].filter(Boolean).join(' · ') : date || 'На разбор'];
    }
    if (row.offerReviewReason) {
      const kind=row.offerReviewReason;
      const specific=['origin','party','date'].includes(row.idea.salesCheck);
      const conflict=kind==='mismatch' || kind==='mismatch_soon';
      const action=specific ? salesChecks[row.idea.salesCheck][0] :
        conflict?'Сверить подборку с запросом':'Проверить отправленную подборку';
      const why=kind==='quoted'?'В подборке вылет в ближайшие 3 дня':
        kind==='mismatch'?'Условия подборки отличаются от запроса':'По запросу до вылета не больше 3 дней';
      return [action,why];
    }
    if (needsOwner(row) && row.idea.reason!=='unassigned')
      return [ideaLabels.assign,'Без менеджера · '+smartReason(row.idea,true)];
    if (row.idea?.salesCheck) return salesChecks[row.idea.salesCheck];
    if (row.idea?.offerAt) return ['Проверить отправленную подборку',smartReason(row.idea)];
    if (row.idea) return [ideaLabels[row.idea.action],smartReason(row.idea)];
    if (row.queueReason) {
      const actions={support:'Помочь туристу',booking:'Сверить условия бронирования и оплаты',attachment:'Посмотреть переписку',
        promise:'Выполнить обещание',waiting:'Ответить туристу',unassigned:'Найти ответственного',
        reply:'Подготовить ответ',task:'Вернуться к задаче',courtesy:'Посмотреть переписку',review:'Посмотреть переписку'};
      return [actions[row.queueReason],row.reason];
    }
    if (courtesy(row)) return ['Посмотреть переписку','Короткий ответ'];
    if (row.action==='task' && (!row.freshQuestion || thanksOnly(row))) return ['Вернуться к задаче',row.due?'Срок · '+briefTime(row.due)+' МСК':'Наступил срок'];
    if (row.action==='assign') return ['Найти ответственного','Диалог без менеджера'];
    if (row.action!=='reply' && !row.freshQuestion) return ['Посмотреть переписку','Последняя активность'];
    const text=normalize(row.preview);
    if (/(?:перезвоните|позвоните|можно мне перезвонить|давайте созвонимся)/u.test(text)
        && !/(?:^|[^\p{L}])(?:не |без |уже )/u.test(text)) {
      return [/(?:в |после )\d/u.test(text)?'Проверить время звонка':'Договориться о звонке','Просьба о звонке'];
    }
    if (/(?:подберите|помогите подобрать|посоветуйте отель)/u.test(text)) {
      return ['Уточнить пожелания','Запрос на подбор'];
    }
    // These are prompts to check the question, never a booking state or a
    // price. Keep ambiguous and negative intent out of the booking shortcut.
    if (/(?:^|[.!?]\s*)(?:мы )?(?:хочу|хотим|готовы|готова?) забронировать(?:\s|[.!?]|$)/u.test(text)
        && !/(?:^|[^\p{L}])(?:не|передумал[аи]?|отмена|отменить)(?:[^\p{L}]|$)/u.test(text)) {
      return ['Проверить условия брони','Бронирование'];
    }
    if (/(?:багаж|чемодан|ручн(?:ая|ой|ую) клад)/u.test(text)) return ['Уточнить условия провоза багажа','Багаж'];
    if (/(?:стоимост|сколько стоит|какая цена|итоговая цена|проверить цену)/u.test(text)) {
      return ['Проверить полную стоимость','Цена тура'];
    }
    if (/(?:вылет|перелет|прям(?:ой|ого|ые) рейс)/u.test(text)) return ['Уточнить условия перелёта','Перелёт'];
    return ['Подготовить ответ','Написал турист'];
  }
  function canReply(row) {
    // At 240 characters the page may contain only a prefix. Never present
    // that as the complete question for the shortcut.
    return !perspective && row.action==='reply' && row.freshQuestion && row.latest && !thanksOnly(row) &&
      !['restricted','review'].includes(row.idea?.reason) &&
      row.preview.trim() && Array.from(row.preview).length<240;
  }
  function replyLabel(row) {
    return 'Ответить — '+(row.name||'Без имени')+' · '+channelLabel(row);
  }
  function replyButton(row,item,cls,label) {
    const reply=button(cls,label,async event=>{
      if (event.detail>1 || closed || busy || sheet || !ideas || !shell.contains(reply) ||
          visible.get(row)!==item || (connect && !doc.hasFocus())) return;
      if (!await openRow(row,item) || row!==selected || closed || !ideas || !root.isConnected ||
          root.hidden || doc.hidden || visible.get(row)!==item || (connect && !doc.hasFocus()) ||
          doc.querySelector('dialog[open],.m3-menu[open]')) return;
      // Never pull focus back from a search, another row or navigation.
      const focused=doc.activeElement;
      if (focused!==doc.body && focused!==reply && focused!==chat.querySelector('h2')) return;
      composer?.openReply();
    });
    if (cls==='m3in-reply') {
      reply.setAttribute('aria-label',replyLabel(row));
      reply.prepend(icon('M10 5 3 11l7 6 M3 11h10q8 0 8 9'));
    } else reply.append(icon('M4 12h16 M14 6l6 6-6 6'));
    reply.disabled=busy;
    reply.setAttribute('aria-haspopup','dialog');
    return reply;
  }
  // Timed deferrals and checked offers come from the server. Dismissals
  // and drafts remain local to this admission.
  const decisions=new Map();
  const versions=new WeakMap();
  let wake, pendingDecision=null, awaitingReview=null, inboxRequestedAt=0, inboxCheckedAt=0;
  const optional=row=>row.action==='reply' && row.priority==='recent' && !!row.latest && !row.due &&
    (row.idea ? changeDeferral && row.deferral && !row.idea.at &&
      !['urgent','restricted','review'].includes(row.idea.reason) :
      !row.queueReason || ['reply','courtesy'].includes(row.queueReason));
  function applyDeferral(row,state,now=state.now) {
    const key=draftKey(row);
    versions.set(row,state.version);
    if (!state.until) {
      if (decisions.get(key)?.until!==Infinity) decisions.delete(key);
      return;
    }
    // Display Moscow time from the server. Only the timer is device-relative.
    decisions.set(key,{latest:row.latest,preview:row.preview,serverUntil:state.until*1000,
      until:Date.now()+(state.until-now)*1000});
  }
  function syncDeferrals(view) {
    for (const row of rows) {
      const key=draftKey(row), previous=decisions.get(key);
      if (previous?.serverUntil) {
        if (optional(row) && previous.latest===row.latest && previous.preview!==row.preview) editedTurns.add(row);
        decisions.delete(key);
      }
      if (changeDeferral && row.deferral && optional(row)) applyDeferral(row,row.deferral,view.deferralNow?.get(row));
    }
  }
  function lockDecisions(locked) {
    for (const node of shell.querySelectorAll('.m3in-delay,.m3in-dismiss,.m3in-undo')) node.disabled=locked;
    for (const node of shell.querySelectorAll('.m3in-review-action')) node.disabled=locked || !!awaitingReview;
  }
  async function saveDecision(row,action,trigger,plan=null) {
    if (perspective) return false;
    const review=action==='check' || action==='reopen' || action==='plan';
    // A snapshot requested before this write cannot confirm or undo it.
    stopFeed();
    const controller=new AbortController();
    const request={controller};
    pendingDecision=request;
    lockDecisions(true);
    trigger.setAttribute('aria-busy','true');
    const label=trigger.lastChild;
    const original=label.textContent;
    label.textContent='Сохраняем…';
    let result;
    try {
      result=await boundedManagerRead(controller,signal=>changeDeferral({
        action,conversation_id:row.id,version:review?row.review.version:versions.get(row),...plan
      },signal),10000);
    } catch { /* The server may have committed even if the response was lost. */ }
    if (pendingDecision!==request) return;
    pendingDecision=null;
    if (review) awaitingReview=row.id;
    lockDecisions(false);
    label.textContent=original;
    trigger.removeAttribute('aria-busy');
    if (closed || doc.hidden || root.hidden || !root.isConnected || (connect && !doc.hasFocus())) return;
    if (!review && result && rows.includes(row)) {
      applyDeferral(row,result);
      // Move only the confirmed question. A slow or failed poll must not
      // leave the totals contradicting the visible personal deadline.
      if (pagination) {
        const change=result.until?1:-1;
        setPagination({...pagination,total:pagination.total-change,deferred:pagination.deferred+change});
      }
    }
    // Keep an explicit Back and the legacy inbox on their normal path.
    // Refresh during a write on the ranked page needs only the new poll.
    if (request.refresh && selected===request.selected && (request.returningFrom || !hasIdeasPage())) {
      loadList(request.returningFrom);
      return;
    }
    if (!rows.includes(row)) return;
    if (review) {
      // Only a new ranked read can move the offer or admit another check.
      // A newer question may already supersede even an acknowledged write.
      if (sheet?.row===row) dismissPreview(true);
      notice.textContent=result?'Обновляем список…':'Проверяем отметку…';
      scheduleFeed(0);
      return;
    }
    // The change can also move an idea back into the ranked page.
    if (result) {
      scheduleFeed(100);
      return true;
    }
    if (sheet?.row===row) dismissPreview(true);
    const message=result===null?'Отсрочка или вопрос изменились. ':'Не удалось подтвердить изменение отсрочки. ';
    // A conflict or missing acknowledgement is not loss of admission.
    // Reconcile on the same page, even when its rows turn out unchanged.
    if (hasIdeasPage()) {
      feedStale=true;
      notice.textContent=message+'Проверяем список…';
      scheduleFeed(0);
      return;
    }
    // Never close another conversation, an editor or a different preview
    // to reconcile an uncertain write, and never retry the command.
    if (!selected && !sheet && !hold && !composingList() && doc.activeElement!==search &&
        !doc.querySelector('dialog[open],.m3-menu[open]')) {
      if (await loadList() && !closed && !busy && rows.length) notice.prepend(message+'Список обновлён. ');
    } else notice.prepend(message+'Обновите список. ');
  }
  let editingUntil=0;
  function planEditor(row,item) {
    const editor=el('details','m3in-plan-editor');
    editor.append(el('summary','','Результат и дата возврата'));
    const choose=(title,choices)=>{
      const label=el('label','',title);
      const select=el('select','');
      for (const [value,name] of choices) {
        const option=el('option','',name);
        option.value=value;
        select.append(option);
      }
      label.append(select);
      editor.append(label);
      return select;
    };
    const outcome=choose('Результат',Object.entries(reviewOutcomes));
    const date=choose('Перепроверить',Array.from({length:7},(_,i)=>{
      const until=row.review.deadline+i*86400;
      return [String(until),briefTime(until)+' МСК'];
    }));
    const submit=button('m3in-review-action','Запланировать',event=>{
      if (event.detail>1 || !ideas || !activeFeed() || pendingDecision || awaitingReview ||
          !editor.isConnected || visible.get(row)!==item || !list.contains(item)) return;
      saveDecision(row,'plan',event.currentTarget,{outcome:outcome.value,until:Number(date.value)});
    });
    submit.disabled=!!pendingDecision || !!awaitingReview;
    editor.append(el('small','','Личная отметка. При новом обращении пересчитаем приоритет раньше. Статус сделки не изменится.'),submit);
    // Keep an in-progress choice stable during passive desktop refreshes.
    // Switching feeds, saving and returning from the background still reconcile.
    for (const event of ['toggle','focusin','change']) editor.addEventListener(event,()=>{
      if (editor.open) editingUntil=Date.now()+60000;
    });
    return editor;
  }
  function ideaActions(parent,row,item) {
    if (row.ideaLane==='watch') return;
    if (perspective || !ideas) return;
    const controls=el('div','m3in-decide');
    if (row.review && changeDeferral) {
      const restore=!!row.review.until;
      const toggle=button('m3in-review-action',restore?'Вернуть':reviewLabel(row),event=>{
        if (event.detail>1 || !ideas || !activeFeed() || pendingDecision || awaitingReview ||
            !controls.isConnected || visible.get(row)!==item || !list.contains(item)) return;
        saveDecision(row,restore?'reopen':'check',event.currentTarget);
      });
      toggle.prepend(icon(restore?'M4 10l5-5 M4 10l5 5 M4 10h10a6 6 0 0 1 6 6v3':'M4 12l5 5L20 6'));
      toggle.disabled=!!pendingDecision || !!awaitingReview;
      controls.append(toggle,el('small','m3in-limit',restore?'Снять личную отметку и заново проверить приоритет.':
        'Только для вас. Вернуть раньше можно в разделе «На разбор».'));
      if (!restore) controls.append(planEditor(row,item));
      parent.append(controls);
      return;
    }
    if (!optional(row)) return;
    async function decide(event,minutes) {
      if (event.detail>1 || !ideas || closed || busy || pendingDecision || root.hidden || doc.hidden ||
          !controls.isConnected || visible.get(row)!==item || !list.contains(item) ||
          (connect && !doc.hasFocus())) return;
      if (minutes && versions.has(row)) {
        if (!await saveDecision(row,'defer',event.currentTarget) || !ideas || !rows.includes(row)) return;
      } else {
        decisions.set(draftKey(row),{latest:row.latest,preview:row.preview,version:versions.get(row),
          until:minutes ? Date.now()+minutes*60000 : Infinity});
      }
      postponed.open=true;
      const order=Array.from(visible.keys()), index=order.indexOf(row);
      const featured=controls.isConnected ? order[index+1] || order[index-1] :
        order.find(person=>visible.get(person).classList.contains('m3in-featured'));
      renderRows(undefined,true,featured?.id,sheet && sheet.row!==row);
    }
    const delay=button('m3in-delay','Отложить на 15 мин',event=>decide(event,15));
    const dismiss=button('m3in-dismiss','Убрать идею',event=>decide(event,0));
    delay.prepend(icon('M21 12a9 9 0 1 1-18 0 9 9 0 0 1 18 0 M12 7v5l3 2'));
    dismiss.prepend(icon('M6 6l12 12 M18 6 6 18'));
    delay.disabled=dismiss.disabled=!!pendingDecision;
    controls.append(delay,dismiss,el('small','m3in-limit',versions.has(row)
      ? 'Отсрочка сохранится при новом входе. «Убрать» действует до ухода из окна.'
      : 'При уходе из окна отложенные и убранные идеи вернутся.'));
    parent.append(controls);
  }
  function resetDecisionsView() {
    page.clearTimeout(wake);
    postponed.replaceChildren();
    postponed.hidden=true;
  }
  const heldKeys=new WeakMap();
  function renderDecisions() {
    const active=doc.activeElement;
    const focused=heldKeys.get(active), summaryFocus=active===postponed.firstChild;
    const top=postponed.querySelector('.m3in-held')?.scrollTop ?? 0;
    resetDecisionsView();
    if (perspective) {
      // These deadlines belong to the selected manager. Never populate the
      // administrator's decision map, arm a personal timer or offer a restore.
      const held=lastFilter.found.filter(row=>row.deferral?.until).sort((a,b)=>a.deferral.until-b.deferral.until);
      if (!held.length) return;
      const entries=el('div','m3in-held');
      for (const row of held) {
        const entry=el('div','m3in-person');
        const when=new Date(row.deferral.until*1000).toLocaleTimeString('ru-RU',
          {hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'});
        entry.append(el('strong','',row.name||'Без имени'),el('small','','До '+when+' МСК · '+channelLabel(row)));
        entries.append(entry);
      }
      postponed.append(el('summary','','Отложенные ('+held.length+')'),entries);
      postponed.hidden=false;
      entries.scrollTop=top;
      if (summaryFocus) postponed.firstChild.focus({preventScroll:true});
      return;
    }
    if (!ideas && reader?.supportsIdeas?.()) return;
    if (!decisions.size) return;
    const current=new Map(rows.map(row=>[draftKey(row),row]));
    const now=Date.now();
    let first=Infinity, earliest='', hasDismissal=false, restore;
    const filtered=pagination && lastFilter && new Set(lastFilter.found);
    const summary=el('summary','');
    const entries=el('div','m3in-held');
    // On a fresh login the inbox order can differ from the return order.
    // Keep timed questions ahead of local dismissals.
    const ordered=Array.from(decisions).sort(([,a],[,b])=>a.until===b.until?0:a.until-b.until);
    for (const [key,decision] of ordered) {
      const row=current.get(key);
      // Leaving a page does not undo a local dismissal. Recheck the version
      // against a fresh row before ever showing its undo control again.
      if (!row && pagination && decision.until===Infinity && decision.version) continue;
      // Only a changed excerpt of the same turn proves an edit. A new ID,
      // an elapsed delay or a clipped prefix alone must not claim one.
      const sameTurn=row && optional(row) && decision.latest===row.latest;
      const edited=sameTurn && decision.preview!==row.preview;
      if (edited) editedTurns.add(row);
      if (!sameTurn || edited || decision.recheck || decision.until<=inboxCheckedAt ||
          (decision.version && decision.version!==versions.get(row))) {
        decisions.delete(key);
        continue;
      }
      if (!ideas) continue;
      const due=decision.until<=now;
      if (!due || !selected) first=Math.min(first,decision.until);
      if (filtered && !filtered.has(row)) continue;
      if (decision.until===Infinity) hasDismissal=true;
      const entry=el('div','m3in-person');
      const when=due?'Пора вернуться':decision.until===Infinity?'Убрано':'До '+new Date(decision.serverUntil ?? decision.until)
        .toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'})+' МСК';
      if (!earliest && decision.until!==Infinity) earliest=when;
      const person=el('div','');
      person.append(el('strong','',row.name || 'Без имени'),el('small','',when+' · '+channelLabel(row)));
      entry.append(person,
        button('m3in-undo',due?'Обновить список':'Вернуть',async event=>{
          if (!ideas || closed || busy || pendingDecision || root.hidden || doc.hidden || event.detail>1 ||
              !canUseList() || !postponed.contains(entry) || decisions.get(key)!==decision || (connect && !doc.hasFocus())) return;
          if (decision.until<=Date.now()) {
            if (!due && selected) return renderDecisions();
            if (!sheet && !hold && !chat.querySelector('dialog[open]')) {
              if (hasIdeasPage()) scheduleFeed(0);
              else loadList(selected || undefined);
            }
            return;
          }
          if (decision.serverUntil) {
            if (!await saveDecision(row,'restore',event.currentTarget) || !ideas || !rows.includes(row)) return;
          } else decisions.delete(key);
          const restoreFocus=doc.activeElement===doc.body || entry.contains(doc.activeElement);
          renderRows(undefined,true,row.id,!!sheet);
          if (!restoreFocus || sheet || doc.querySelector('dialog[open],.m3-menu[open]')) return;
          const restored=visible.get(row);
          restored?.focus({preventScroll:true});
          restored?.scrollIntoView({block:'nearest'});
        }));
      entry.lastElementChild.disabled=!!pendingDecision;
      heldKeys.set(entry.lastElementChild,key);
      if (focused===key) restore=entry.lastElementChild;
      entries.append(entry);
    }
    if (!ideas || !decisions.size) return;
    if (entries.childElementCount) {
      summary.textContent=(earliest && hasDismissal?'Отложенные и убранные':earliest?'Отложенные':'Убранные')+
        ' ('+entries.childElementCount+')';
      if (earliest) summary.append(el('small','m3in-soon',earliest));
      postponed.append(summary,entries);
      postponed.hidden=false;
      entries.scrollTop=top;
      if (summaryFocus || focused) (restore || summary).focus({preventScroll:true});
    }
    if (Number.isFinite(first)) wake=page.setTimeout(function returnDue(){
      if (closed || !ideas || root.hidden || doc.hidden || !rows.length) return;
      // A timer cannot vouch for the last turn. A colleague may have
      // replied. Never leave another conversation or replace its editor.
      if (busy) return;
      if (selected) return renderDecisions();
      if (pendingDecision || sheet || hold || composingList() || doc.activeElement===search || doc.querySelector('dialog[open],.m3-menu[open]')) {
        wake=page.setTimeout(returnDue,1000);
        return;
      }
      if (hasIdeasPage()) scheduleFeed(0);
      else loadList();
    },Math.max(0,first-Date.now()));
  }
  // Browsing the admitted excerpts must never open, acknowledge or fetch a
  // conversation. Keep the current person in view on explicit returns.
  function showIdea(index,stepBy=0) {
    if (selected || busy) return;
    if (ideas && !rows.length && reader?.supportsIdeas?.()) {
      chat.replaceChildren(el('p','m3in-empty','Пока нет новых идей.'));
      return;
    }
    if (!ideas || !rows[0]?.action) { chat.querySelector('.m3in-first')?.remove(); return }
    chat.replaceChildren();
    const previous=list.querySelector('.m3in-featured');
    previous?.classList.remove('m3in-featured');
    if (perspective) previous?.setAttribute('aria-pressed','false');
    const [row,item]=Array.from(visible)[index] || [];
    if (!row) return;
    item.classList.add('m3in-featured');
    if (perspective && !mobile.matches) item.setAttribute('aria-pressed','true');
    const [action,reason]=ideaFor(row);
    const card=el('section','m3in-first');
    const person=el('div','m3in-contact');
    const when=row.deliveryCheck?'':row.recorded?briefTime(row.recorded)+' МСК':calendarDay(row.day);
    const who=el('div','');
    who.append(el('h3','',row.name || 'Без имени'),el('small','',[channelLabel(row),when].filter(Boolean).join(' · ')));
    person.append(portrait(row),who);
    const heading=el('div','m3in-priority');
    const explanation=!row.idea && row.queueReason ? queueMeta(row) : el('span','',reason);
    explainRank(explanation,row.idea);
    heading.append(explanation);
    // A server position is meaningful only on a complete unfiltered slice.
    // Local dismissals and in-flight deferrals can leave gaps in that order.
    const stacked=pagination?.feeds;
    const offset=pagination && !stacked ? (pagination.page-1)*100 : 0;
    const activeTotal=pagination && pagination.total-(stacked?0:pagination.backlog??0);
    const across=activeTotal>100 && !selectedChannel && !lastFilter?.query &&
      visible.size===Math.min(stacked?pagination.page*100:100,activeTotal-offset) &&
      (perspective || !Array.from(decisions.values()).some(d=>d.until===Infinity));
    const count=across ? activeTotal : visible.size;
    const position=across ? offset+index : index;
    if (count>1) {
      const pager=el('div','m3in-pager');
      function step(delta) {
        const target=index+delta;
        const move=button('','',event=>{
          if (event.detail>1 || closed || !chat.contains(card) || visible.get(row)!==item ||
              root.hidden || doc.hidden || pages.hasAttribute('aria-busy') || (connect && !doc.hasFocus())) return;
          if (across && (target<0 || target>=visible.size)) return goToPage(delta,true);
          showIdea(target,delta);
        });
        move.setAttribute('aria-label',delta>0?'Следующая идея':'Предыдущая идея');
        move.append(icon(delta>0?'M9 6l6 6-6 6':'M15 6l-6 6 6 6'));
        move.disabled=position+delta<0 || position+delta>=count;
        return move;
      }
      pager.append(step(-1),el('small','',(position+1)+' из '+count),step(1));
      heading.append(pager);
    }
    card.append(heading,el('h2','',action),person,el('p','m3in-quote',row.preview || 'Нет текста'));
    explainPlan(card,row);
    if (row.idea?.ghost) who.append(el('span','m3in-ready','Ghost готов'));
    if (!perspective && row.ideaLane!=='watch') addCardActions(card,row,item);
    chat.append(card);
    if (stepBy) {
      item.scrollIntoView({block:'nearest'});
      focusIdea(card,row,stepBy);
    }
  }
  function addCardActions(card,row,item) {
    const direct=canReply(row);
    const open=button(direct?'m3in-history-link':'m3in-primary','Открыть переписку',event=>{
      if (event.detail>1 || !chat.contains(card) || selected || busy || visible.get(row)!==item ||
          (connect && !doc.hasFocus())) return;
      openRow(row,item);
    });
    const actions=el('div','m3in-start');
    if (direct) actions.append(replyButton(row,item,'m3in-primary','Перейти к ответу'));
    actions.append(open);
    card.append(actions);
    ideaActions(card,row,item);
  }
  function focusIdea(card,row,stepBy) {
    const title=card.querySelector('h2');
    title.tabIndex=-1;
    title.id='m3in-current-idea';
    title.setAttribute('aria-label',title.textContent+' — '+(row.name||'Без имени')+' · '+channelLabel(row));
    const arrow=stepBy && card.querySelector(stepBy>0?'.m3in-pager button:last-child':'.m3in-pager button:first-child');
    if (arrow && !arrow.disabled) arrow.setAttribute('aria-describedby',title.id);
    (arrow && !arrow.disabled ? arrow : title).focus({preventScroll:true});
  }
  function createRow(row) {
    const item=button('m3in-row','',event=>{
      if (closed || sheet || !canUseList() || root.hidden || doc.hidden || !list.contains(item) ||
          !rows.includes(row) || (connect && !doc.hasFocus())) return;
      if (perspective || row.ideaLane==='watch') {
        if (mobile.matches || selected) previewRow(row,item,item);
        else showIdea(Array.from(visible.keys()).indexOf(row));
        return;
      }
      // A filter can recreate the button during a read. Track the admitted row,
      // and ignore the second click even if the first response was immediate.
      if (isSelected(row)) {
        if (switcher) return closeSwitcher(true);
        if (rendered!==null && event.detail<=1) refreshSelected(false);
        return;
      }
      openRow(row,item);
    });
    item.setAttribute('aria-pressed',String(isSelected(row)));
    const heading=el('span','m3in-person');
    if (row.action) heading.append(portrait(row));
    heading.append(el('strong','',row.name||'Без имени'),el('small','',channelLabel(row)));
    item.append(heading);
    if (ideas && row.action) item.dataset.action=row.action;
    if (ideas && row.idea) {
      item.dataset.reason=row.idea.reason;
      const [action,why]=ideaFor(row);
      const meta=el('span','m3in-meta');
      if (row.idea.longWait) meta.append(el('span','m3in-long-wait','Долго ждёт'));
      if (why) meta.append(el('span','m3in-date',why));
      if (row.idea.ghost) meta.append(el('span','m3in-ready','Ghost готов'));
      item.append(el('span','m3in-action',action),meta);
    } else if (row.queueReason) item.append(queueMeta(row));
    else if (ideas && row.action) {
      const meta=el('span','m3in-meta');
      const when=row.recorded?briefTime(row.recorded):calendarDay(row.day);
      const stamp=el(when?'time':'span','m3in-date',when||'Дата неизвестна');
      if (when) stamp.dateTime=row.recorded||row.day;
      if (row.recorded) stamp.title='Московское время';
      const reason=row.due?'Срок · '+briefTime(row.due):
        row.action==='assign'?'Без менеджера':row.action==='task'?'Срок наступил':
        row.priority==='unassigned'?'Без менеджера':ideaFor(row)[1];
      meta.append(stamp,el('span','m3in-action',reason));
      item.append(meta);
    }
    item.append(el('span','m3in-preview',row.preview||'Нет текста'));
    item.classList.toggle('m3in-has-draft',!perspective && !row.deliveryCheck && hasDraft(row));
    bindPreview(row,item);
    if (ideas && canReply(row)) item.parentElement.append(replyButton(row,item,'m3in-reply','Ответить'));
    return item;
  }
  // A one-line preview can hide the only reason this row matched. Keep
  // a little context and never begin in the middle of a word or price.
  function previewExcerpt(text,fields,hit) {
    if (fields.hit===hit) return fields.excerpt;
    const prefix=fields.preview.slice(0,hit);
    let cut=0,skip=0,keepContext=false;
    for (const word of prefix.matchAll(/\S+/gu)) {
      const token=word[0],end=word.index+token.length;
      // Keep the word containing the hit and some nearby context. A
      // preceding URL should not push the match off the right edge.
      if (end===hit || (end>hit-8 && hit-word.index<=16)) break;
      skip++;
      // Keep a refusal or payment label through its sentence. A deposit
      // or surcharge must not look like the full price.
      if (/^[«“"(]?(?:не|ни|без|нет|нельзя|доплата|предоплата|аванс|депозит)[,:]?$/u.test(token)) keepContext=true;
      if (token==='полная' && /^\s+стоимость(?:\s|:)/u.test(prefix.slice(end))) keepContext=true;
      // A currency abbreviation between the bounds is not a sentence end.
      if (/^(?:\d+)?руб\.$/u.test(token) && /^\s+(?:до|[-–—])\s/u.test(prefix.slice(end))) continue;
      if (/[.!?;]$/u.test(token)) keepContext=false;
      if (!keepContext && !/^(?:от|до|минус|руб|[-–—−+₽$€]|[^\d/]*\d+(?:[₽$€]|руб)?)$/u.test(token)) cut=skip;
    }
    // Normalisation can shrink or expand letters and spaces. Count words
    // instead of slicing the original at a normalized UTF-16 offset.
    let excerpt=text;
    if (cut) {
      for (const word of text.matchAll(/\S+/gu)) {
        if (!cut) {
          excerpt='… '+text.slice(word.index);
          break;
        }
        cut--;
      }
    }
    fields.hit=hit;
    fields.excerpt=excerpt;
    return excerpt;
  }
  function matchesQuery(row,q,excerpts) {
    // A contact suffix and the start of a message must not form a price.
    let fields=searchText.get(row);
    if (!fields) {
      fields={name:normalize(row.name)};
      searchText.set(row,fields);
    }
    if (fields.name.includes(q)) return true;
    fields.preview??=normalize(row.preview);
    const hit=fields.preview.indexOf(q);
    if (hit<0) return false;
    // Short prefixes already fit most rows. Leave them and name matches intact.
    if (hit>=20 && excerpts) excerpts.set(row,previewExcerpt(row.preview,fields,hit));
    return true;
  }
  function searchRows() {
    pendingQuery='';
    const q=normalize(search.value);
    if (q!==lastFilter?.query) renderRows(q);
  }
  function filterRows(q,restore) {
    // Keep one successful prefix, scoped to the selected channel.
    // Only a longer normalized query may narrow those candidates.
    let source=rows;
    if (restore || lastFilter?.channel!==selectedChannel) {
      previousFilter=null;
    } else if (q===lastFilter.query) {
      return lastFilter;
    } else if (q.startsWith(lastFilter.query)) {
      source=lastFilter.found;
      if (lastFilter.query && source.length) previousFilter=lastFilter;
    } else if (previousFilter && q.startsWith(previousFilter.query)) {
      if (q===previousFilter.query) return previousFilter;
      source=previousFilter.found;
    } else {
      previousFilter=null;
    }
    const excerpts=new Map();
    const found=selectedChannel || q ? source.filter(row=>
      (!selectedChannel || row.channel===selectedChannel) && (!q || matchesQuery(row,q,excerpts))) : rows;
    return {channel:selectedChannel,query:q,found,excerpts};
  }
  function selectView(target) {
    // The independent navigation asset may still be loading.
    doc.body.dataset.view=target.dataset.view;
    for (const button of nav.querySelectorAll('button[data-view]')) {
      if (button===target) button.setAttribute('aria-current','page');
      else button.removeAttribute('aria-current');
    }
    const next=target.dataset.view==='ideas';
    if (next!==ideas) {
      ideas=next;
      closePerspective();
      viewButton.hidden=!ideas;
      reviewOpen=foldedSearch=false;
      reviewFilter=null;
      title.hidden=ideas;
      cancelOpen();
      cancelHold();
      if (reader?.supportsIdeas?.()) {
        stopFeed();
        setPagination();
        clearRows();
        if (!selected) chat.replaceChildren();
        notice.textContent=ideas?'Загружаем идеи…':'Загружаем диалоги…';
        // A list read withdraws the previous admission until it completes.
        // Supersede that read without waiting for the tab we just left.
        // reader.list aborts its predecessor and rejects late completions.
        if (busy) reader.list('all',undefined,ideas);
        else updateFeed(true);
        return;
      }
      visible.clear();
      list.replaceChildren();
      missedPosition=null;
      renderRows();
    }
  }
  function actionable(row) {
    if (perspective) return !row.deferral?.until;
    // An attachment needs a human check even when there is no text to answer.
    return (row.idea || row.action!=='review' || row.queueReason==='attachment') && !decisions.has(draftKey(row));
  }
  const laneOf=row=>row.ideaLane==='both'?(pagination?.feeds?.selected==='urgent'?'urgent':'sale'):row.ideaLane;
  function byLane(source) {
    // A stacked feed can alternate lanes across pages. Regrouping the entire
    // prefix would put newly loaded sales *above* the last visible urgent row.
    if (pagination?.feeds || !source.some(row=>row.ideaLane)) return source;
    // Keep the relative order of every server-ranked subset, including
    // across channel filters, live refreshes and keyboard page transitions.
    return [...Object.keys(laneLabels),undefined].flatMap(lane=>source.filter(row=>laneOf(row)===lane));
  }
  function urgentOrder({idea}) {
    const support=idea.reason==='urgent' && !idea.departureSoon;
    return [support?0:idea.at?1:2,idea.at || idea.since || ''];
  }
  function renderUrgent(matches) {
    const pending=pagination?.feeds && pagination.feeds.selected!=='all'?[]:
      matches.filter(row=>!row.offerReviewReason && (row.ideaLane==='both'||row.ideaLane==='urgent'));
    const active=doc.activeElement;
    const focus=urgentBox.contains(active);
    const key=focus && Array.from(urgentButtons).find(([,control])=>control===active)?.[0];
    urgentButtons.clear();
    urgentBox.replaceChildren();
    if (!pending.length) {
      urgentBox.remove();
      if (focus) search.focus({preventScroll:true});
      return;
    }
    const heading=el('header','');
    heading.append(el('h2','','Срочные ответы · '+pending.length));
    const more=button('m3in-urgent-more',allUrgent?'Свернуть':'Ещё '+(pending.length-2),event=>{
      if (event.detail>1 || !list.contains(more) || !canUseList() || closed || busy || sheet) return;
      allUrgent=!allUrgent;
      renderUrgent(Array.from(visible.keys()));
    });
    more.setAttribute('aria-expanded',String(allUrgent));
    if (pending.length>2) heading.append(more);
    urgentBox.append(heading);
    const withoutOwner=pending.filter(needsOwner).length;
    if (withoutOwner) urgentBox.append(el('p','m3in-waiting-owners','Без менеджера · '+withoutOwner+
      (pagination?.feeds && pagination.total>pagination.page*100?' среди загруженных':'')));
    pending.sort((a,b)=>{
      const [group,left]=urgentOrder(a), [other,right]=urgentOrder(b);
      return group-other || Number(!left)-Number(!right) || left.localeCompare(right);
    });
    let target;
    for (const row of allUrgent?pending:pending.slice(0,2)) {
      const jump=button('m3in-urgent-jump','',event=>{
        const item=visible.get(row);
        if (event.detail>1 || !list.contains(jump) || !item || !canUseList() || closed || busy || sheet) return;
        if (perspective) previewRow(row,item,jump);
        else item.click();
      });
      const reason=needsOwner(row) || row.idea.salesCheck || editedTurns.has(row) ? ideaFor(row)[1] : smartReason(row.idea,true);
      jump.append(el('strong','',row.name || 'Без имени'),el('small','',channelLabel(row)),
        el('span','',reason),icon('M9 6l6 6-6 6'));
      urgentButtons.set(row,jump);
      urgentBox.append(jump);
      if (key && draftKey(row)===draftKey(key)) target=jump;
    }
    if (list.firstChild!==urgentBox) list.prepend(urgentBox);
    if (focus) (target || heading.querySelector('button') || urgentBox.querySelector('button')).focus({preventScroll:true});
  }
  function searchNotice(matches,q,reviewCount,sales) {
    if (!matches.length && reviewCount) {
      notice.textContent=q?'':pagination?.pages>1?'На этой странице только разбор.':
        'Актуальных идей пока нет.'+(sales===0?' Лента обновляется автоматически.':'');
      return;
    }
    if (pagination && !matches.length && !postponed.hidden) {
      postponed.open=true;
      notice.textContent='';
      return;
    }
    // An answered or deferred chat is still searchable in the admitted list.
    const other=!perspective && ideas && q && !matches.length && (lastFilter.found.length || reader?.supportsIdeas?.()) &&
      nav?.querySelector('button[data-view="dialogues"]');
    // Only check other loaded channels after a miss. Keep the current view
    // and filter until the manager explicitly asks to broaden the search.
    const elsewhere=!busy && selectedChannel && q && !lastFilter.found.length &&
      rows.some(row=>row.channel!==selectedChannel && (!ideas || actionable(row)) && matchesQuery(row,q));
    let message=elsewhere?'Ничего не найдено в канале «'+channel[selectedChannel]+'».':'';
    if (sales===0 && matches.length) message='Продаж пока нет. Лента обновляется автоматически.';
    if (!matches.length && !other && !elsewhere) {
      if (selectedChannel || q) message=ideas && more
        ? 'Среди загруженных диалогов совпадений нет.' : 'Ничего не найдено.';
      else message=ideas && reader?.supportsIdeas?.()?'Пока нет новых идей. Лента обновляется автоматически.':
        ideas && rows.length?'В загруженных диалогах пока нет идей.':'Нет открытых диалогов.';
    }
    if (more && !ideas) message=(message+' Загружены первые '+rows.length+' диалогов.').trim();
    const feeds=pagination?.feeds;
    if (feeds && !q && !selectedChannel && !matches.length && !reviewCount && !pagination.total) {
      const next=['urgent','sale','review','watch'].filter(key=>feeds[key]).map(key=>'«'+feedTabs.get(key).firstChild.textContent+'»');
      message=(feeds.selected==='sale'?'Продаж пока нет.':'Здесь пока пусто.')+
        (next.length?' Доступны '+next.join(', ')+'.':' Лента обновляется автоматически.');
    }
    if (!feeds && pagination?.pages>1 && q && !elsewhere)
      message=matches.length?'Поиск на этой странице.':'На этой странице совпадений нет.';
    else if (more && ideas && q && !message) message='Поиск только по загруженным диалогам.';
    notice.textContent=message;
    if (busy || (!other && !elsewhere)) return;
    const label=elsewhere?'Показать во всех каналах':reader?.supportsIdeas?.()?'Искать в «Диалогах»':'Показать совпадения в «Диалогах»';
    const show=button('m3in-show-matches',label,event=>{
      if (event.detail>1 || (other && !ideas) || busy || closed || sheet || !canUseList() || !notice.contains(show) ||
          !root.isConnected || root.hidden || doc.hidden || (connect && !doc.hasFocus()) ||
          composingList() || normalize(search.value)!==q || chat.querySelector('dialog[open]')) return;
      if (elsewhere) {
        selectedChannel=channelFilter.value='';
        renderRows(q);
      } else selectView(other);
      visible.values().next().value?.focus();
    });
    notice.append(show);
  }
  function updateWaitingCount(waiting) {
    // Count only admitted, loaded rows with a server-confirmed start of the wait.
    const cutoff=Date.now()-86400000;
    const aged=waiting.filter(row=>row.idea.since && parseMessageTime(row.idea.since)<=cutoff).length;
    const label='Без менеджера · '+waiting.length+(pagination.total>pagination.page*100?' среди загруженных':'')+
      (aged?' · Сутки и дольше · '+aged:'');
    if (waitingLabel.textContent!==label) waitingLabel.textContent=label;
  }
  // A filter change during composition must use the last committed query.
  function renderRows(q=lastFilter?.query ?? '',restore=false,featuredId=restore?anchor:null,keepSheet=false) {
    if (closed || search.disabled) return;
    pendingQuery='';
    if (!keepSheet) dismissPreview();
    list.querySelector('.m3in-return')?.classList.remove('m3in-return');
    const prior=lastFilter;
    lastFilter=filterRows(q,restore);
    // A reply already sent by a colleague stays searchable in Dialogues.
    // Never re-rank a server-ranked page after filtering or switching tabs.
    // Older servers only ranked Dialogues, so preserve the legacy Ideas order there.
    renderDecisions();
    let matches=ideas ? lastFilter.found.filter(actionable) : lastFilter.found;
    // Both-lane shortcuts are already counted once in the sales rows.
    // Never infer a queue-wide total from a filter, a partial page or a local dismissal.
    let sales;
    if (ideas && !pagination?.feeds && !q && !selectedChannel && pagination?.pages===1) {
      const active=matches.filter(row=>!row.idea?.backlog);
      if (active.length===pagination.total-(pagination.backlog??0) && active.every(row=>row.ideaLane)) {
        sales=active.filter(row=>laneOf(row)==='sale').length;
      }
    }
    const count=sales===undefined?'':'Продаж '+sales+' · ';
    if (salesTotal.textContent!==count) salesTotal.textContent=count;
    if (q!==prior?.query || selectedChannel!==prior?.channel) {
      foldedSearch=false;
      allUrgent=unownedOnly=false;
      if (prior) reviewFilter=null;
    }
    const waiting=ideas && pagination?.feeds?.selected==='urgent' ? matches.filter(needsOwner) : [];
    if (!waiting.length) {
      if (doc.activeElement===unowned) search.focus({preventScroll:true});
      unownedOnly=false;
      unowned.hidden=true;
      waitingLabel.textContent='';
    } else {
      unowned.hidden=false;
      unowned.setAttribute('aria-pressed',String(unownedOnly));
      updateWaitingCount(waiting);
      if (unownedOnly) matches=waiting;
    }
    const review=ideas ? matches.filter(row=>row.idea?.backlog) : [];
    // Both subsets may contain the same review. Never add their counts or
    // infer either marker from a preview on an older server.
    const pending=review.filter(pendingReviews.matches).length;
    const deliveries=review.filter(deliveryReviews.matches).length;
    const both=pending>0 && deliveries>0;
    // Both jumps stay in reach above the scrollable list. Do not repeat a
    // second pair of filters at the top of the same mobile viewport.
    const headerFilters=deliveries>0 && !pages.hidden;
    const local=pagination?.pages>1 && !pagination.feeds ? ' на странице' : '';
    const total='На разбор'+local+' · '+review.length;
    if (both) {
      reviewTotal.textContent=total;
      if (!pageInfo.contains(reviewTotal)) pageInfo.append(reviewTotal);
    } else reviewTotal.remove();
    function showCategory(filter,count) {
      const {toggle,jump,label}=filter;
      if (((!count || headerFilters) && doc.activeElement===toggle) || (!count && doc.activeElement===jump)) {
        (review.length ? reviewToggle : search).focus({preventScroll:true});
      }
      toggle.hidden=!count || headerFilters;
      if (!count) {
        if (reviewFilter===filter) reviewFilter=null;
        jump.remove();
        return;
      }
      toggle.textContent=label+' · '+count;
      toggle.setAttribute('aria-pressed',String(reviewFilter===filter));
      jump.setAttribute('aria-pressed',String(reviewFilter===filter));
      jump.textContent=(both?'':total+'\n')+toggle.textContent;
      jump.setAttribute('aria-label','Показать '+label.toLowerCase()+' · '+count+' из '+review.length+' в разделе «На разбор»'+local);
      if (!pages.contains(jump)) pages.insertBefore(jump,pages.contains(deliveryReviews.jump) ? deliveryReviews.jump : null);
    }
    showCategory(pendingReviews,pending);
    showCategory(deliveryReviews,deliveries);
    if (review.length) {
      const expanded=q ? !foldedSearch : reviewOpen;
      reviewCount.textContent='На разбор · '+review.length+(headerFilters && reviewFilter ? ' · Показать все' : '');
      reviewToggle.setAttribute('aria-expanded',String(expanded && !reviewFilter));
      if (!expanded || reviewFilter) matches=matches.filter(row=>!row.idea?.backlog || (expanded && reviewFilter.matches(row)));
    } else {
      if (doc.activeElement===reviewToggle) search.focus({preventScroll:true});
      reviewGroup.remove();
    }
    if (ideas && !reader?.supportsIdeas?.() && !rows.some(row=>row.queueReason)) {
      matches=matches.map(row=>({row,rank:ideaRank(row)})).sort((a,b)=>a.rank-b.rank).map(item=>item.row);
    }
    matches=byLane(matches);
    // Capture before removing the rows. Only an exact return through empty
    // results can restore the independent list, never the whole search column.
    const editing=!restore && prior?.channel===selectedChannel && q!==prior.query;
    if (!editing || (missedPosition && !q.startsWith(missedPosition.query))) missedPosition=null;
    const returning=missedPosition?.query===q ? missedPosition : null;
    if (matches.length) missedPosition=null;
    else if (editing && visible.size && prior.query && q.startsWith(prior.query)) {
      const top=list.scrollTop;
      if (top>0) missedPosition={query:prior.query,top,width:list.clientWidth};
    }
    // Keep the ranked buttons and only replace a preview when its excerpt changes.
    const next=new Map();
    for (const row of matches) {
      const existing=visible.get(row);
      const item=existing || createRow(row);
      const excerpt=lastFilter.excerpts.get(row);
      if (excerpt!==(existing && prior.excerpts.get(row))) {
        item.lastElementChild.textContent=excerpt ?? row.preview;
      }
      next.set(row,item);
    }
    for (const [row,item] of visible) if (!next.has(row)) item.parentElement.remove();
    renderUrgent(matches);
    for (const heading of list.querySelectorAll('.m3in-lane')) heading.remove();
    let cursor=list.firstChild===urgentBox ? urgentBox.nextSibling : list.firstChild;
    function insert(entry) {
      if (entry===cursor) cursor=cursor.nextSibling;
      else list.insertBefore(entry,cursor);
    }
    const firstReview=matches.find(row=>row.idea?.backlog);
    let lane;
    for (const [row,item] of next) {
      const nextLane=laneOf(row)==='urgent' && row.offerReviewReason?'checks':laneOf(row);
      if (lane!==nextLane) {
        lane=nextLane;
        if (lane) insert(el('h2','m3in-lane',lane==='checks'?'Проверить подборки':laneLabels[lane]));
      }
      if (row===firstReview) insert(reviewGroup);
      insert(item.parentElement);
    }
    if (review.length && !firstReview) insert(reviewGroup);
    if (pagination?.feeds && pagination.page<pagination.pages) insert(loadMore);
    else loadMore.remove();
    visible=next;
    if (!queuedOpen) showIdea(Math.max(0,matches.findIndex(row=>row.id===featuredId)));
    searchNotice(matches,q,review.length,sales);
    if (!chat.firstChild && !selected && review.length && !matches.length) {
      chat.append(el('p','m3in-empty','Откройте «На разбор», чтобы проверить переписку.'));
    }
    if (!restore) {
      side.scrollTop=0;
      list.scrollTop=returning && list.clientWidth===returning.width ? returning.top : 0;
    }
    if (restore && anchor!==null) {
      // A delayed response must not pull focus out of settings or another control.
      const restoreFocus=doc.activeElement===doc.body || doc.activeElement===reload;
      const target=visible.get(matches.find(row=>row.id===anchor));
      if (target) {
        target.classList.add('m3in-return');
        if (restoreFocus) target.focus({preventScroll:true});
        target.scrollIntoView({block:'nearest'});
      } else {
        side.scrollTop=0;
        list.scrollTop=0;
        const filtered=rows.some(row=>row.id===anchor);
        notice.prepend(filtered?'Диалог больше не подходит под фильтр. ':'Диалога больше нет в этом списке. ');
        if (restoreFocus) search.focus({preventScroll:true});
      }
      anchor=null;
    }
  }
  function resizeGhost(history,change) {
    const atEnd=history.scrollHeight-history.clientHeight-history.scrollTop<=2;
    // A manual scroll may not have fired yet. Only follow an already visible hit.
    if (mark) syncMatch(history);
    change();
    if (matchView?.visible) syncMatch(history);
    else if (atEnd) history.scrollTop=history.scrollHeight;
  }
  function rememberFold(history,top) {
    const clamped=history.scrollTop;
    if (clamped<top && history.scrollHeight-history.clientHeight-clamped<=2) {
      jumpState.folded={top,clamped,width:history.clientWidth,height:history.clientHeight};
    }
  }
  function ghostPanel(suggestion,history) {
    const panel=el('aside','m3in-ghost'), label='Ghost · Подсказка';
    panel.tabIndex=0;
    panel.setAttribute('role','region');
    panel.setAttribute('aria-label',label);
    const draft=el('p','',suggestion.text);
    draft.id='m3in-ghost-text';
    function active(event) {
      if (closed || root.hidden || doc.hidden || ghost!==panel || event.detail>1) return false;
      if (Date.now()<suggestion.expiresAt) return true;
      // Both actions must respect expiry even when the timer is delayed.
      updateGhost(null,history);
      return false;
    }
    const toggle=button('m3in-ghost-toggle',label,event=>{
      if (!active(event)) return;
      if (jumpState.folded) jumpState.update(); // A scroll or resize event may still be pending.
      layout?.finish();
      const top=history.scrollTop, restore=jumpState.folded;
      const reading=jumpState.searchOrigin===undefined && history.scrollHeight-history.clientHeight-top>2;
      resizeGhost(history,()=>{
        draft.hidden=!draft.hidden;
        toggle.setAttribute('aria-expanded',String(!draft.hidden));
        panel.tabIndex=draft.hidden?-1:0;
      });
      // Folding can clamp the scroll position to a new maximum. Restore only
      // if the reader has not navigated or reflowed the transcript since.
      jumpState.folded=null;
      if (draft.hidden && reading) {
        rememberFold(history,top);
      } else if (!draft.hidden && restore && top===restore.clamped) {
        history.scrollTop=restore.top;
      }
    });
    toggle.setAttribute('aria-controls',draft.id);
    toggle.setAttribute('aria-expanded','true');
    const controls=el('div','m3in-ghost-controls');
    controls.append(toggle);
    const source=history.getElementsByTagName('article')[suggestion.sourceIndex];
    if (source) {
      const jump=button('m3in-ghost-source','К реплике',event=>{
        if (!active(event) || !history.contains(source)) return;
        layout?.finish();
        jumpState.folded=jumpState.pinnedAt=null;
        source.tabIndex=-1;
        source.focus({preventScroll:true});
        if (ghost!==panel || doc.activeElement!==source) return;
        alignMessage(history,source,0);
        jumpState.update();
      });
      jump.setAttribute('aria-label','К реплике клиента');
      controls.append(jump);
    }
    panel.append(controls,draft);
    return panel;
  }
  // Intersection alone also matches transparent, covered or folded panels.
  // Hit-test a line of the actual proposal, including in the modal editor.
  function visibleGhostText(node,text) {
    if (!node?.isConnected || node.closest('[hidden]') || node.textContent!==text ||
        node.checkVisibility?.({opacityProperty:true,visibilityProperty:true})===false) return false;
    const range=doc.createRange();
    range.selectNodeContents(node);
    const viewport=page.visualViewport;
    const left=viewport?.offsetLeft||0, top=viewport?.offsetTop||0;
    const right=left+(viewport?.width||page.innerWidth), bottom=top+(viewport?.height||page.innerHeight);
    for (const rect of range.getClientRects()) {
      if (!rect.width || !rect.height) continue;
      const x=rect.left+rect.width/2, y=rect.top+rect.height/2;
      if (x>=left && y>=top && x<right && y<bottom &&
          node.contains(doc.elementFromPoint(x,y))) return true;
    }
    return false;
  }
  function foregroundDuration() {
    if (!foreground || foreground.row!==selected || doc.hidden || !doc.hasFocus()) return;
    const elapsed=page.performance?.now?.()-foreground.since;
    if (Number.isFinite(elapsed) && elapsed>=0) return Math.min(60000,Math.floor(elapsed));
  }
  function ghostReceipt(row,messages,suggestion) {
    return {conversationId:row.id,messageId:messages[suggestion.sourceIndex].id,ghostId:suggestion.ghostId};
  }
  function watchGhost(suggestion) {
    if (!recordGhost || !suggestion?.ghostId) return null;
    const row=selected, messages=rendered, panel=ghost, draft=panel.querySelector('p');
    const receipt=ghostReceipt(row,messages,suggestion);
    const active=()=>!closed && panel.isConnected && !root.hidden && !doc.hidden && doc.hasFocus() &&
      panel===ghost && row===selected && messages===rendered && suggestion.expiresAt>Date.now() &&
      reader.isCurrent(row);
    let frame, retry, pending=false, retried=false, stopped=false, clicked=false, confirmed=false;
    let blocked=false;
    function obstacle(reason) {
      if (!ghostDiagnostics || blocked || retried || pending || confirmed || stopped || closed) return;
      blocked=true;
      recordGhost(receipt,'blocked',reason);
    }
    function stop(reason) {
      if (ghostDiagnostics && !stopped && !confirmed) {
        if (reason) obstacle(reason);
        else if (root.hidden || doc.hidden) obstacle('hidden');
        else if (suggestion.expiresAt<=Date.now()) obstacle('stale');
        else if (row!==selected || !doc.hasFocus()) obstacle('inactive');
      }
      stopped=true;
      page.clearTimeout(retry);
      page.cancelAnimationFrame(frame);
      changes.disconnect();
      intersection?.disconnect();
      chat.removeEventListener('scroll',schedule,true);
      page.visualViewport?.removeEventListener('resize',schedule);
    }
    function visible() {
      const idea=chat.querySelector('.m3in-compose[open] .m3in-idea');
      return visibleGhostText(draft,suggestion.text) ||
        visibleGhostText(idea,suggestion.text.replace(/\r\n?/g,'\n'));
    }
    async function check() {
      frame=null;
      if (stopped || pending || retry || !active()) return;
      if (!clicked && !visible()) {
        if (ghostDiagnostics && !blocked && !retried) {
          obstacle(chat.querySelector('.m3in-viewer[open]')?'media':
            chat.querySelector('.m3in-compose[open]')?'editor':draft.hidden?'dismissed':'covered');
        }
        return;
      }
      pending=true;
      const recorded=await recordGhost(receipt,'shown',foregroundDuration());
      pending=false;
      if (stopped) return;
      if (recorded) {
        confirmed=true;
        stop();
        if (clicked && active()) recordGhost(receipt,'accepted');
        return;
      }
      if (retried || !active()) {
        if (ghostDiagnostics && retried && active()) recordGhost(receipt,'visible');
        return stop();
      }
      // The server deduplicates this exact version and cabinet. Recheck
      // visibility on the next attempt, including after a fold or modal.
      retried=true;
      if (clicked) return check();
      retry=page.setTimeout(()=>{retry=null; schedule()},1000);
    }
    function schedule() {
      if (!stopped && !pending && !retry && !frame) frame=page.requestAnimationFrame(check);
    }
    const intersection=page.IntersectionObserver && new page.IntersectionObserver(schedule);
    const changes=new MutationObserver(schedule);
    if (intersection) intersection.observe(draft);
    else schedule();
    // Closing a covering menu need not alter the chat's own geometry.
    changes.observe(doc.body,{subtree:true,childList:true,attributeFilter:['hidden','open','style','class']});
    chat.addEventListener('scroll',schedule,true);
    page.visualViewport?.addEventListener('resize',schedule);
    return {stop,inserted(current) {
      if (current!==suggestion || !active()) return;
      if (confirmed) return void recordGhost(receipt,'accepted');
      // The editor hides the text on insertion. Remember this trusted click
      // only for a version already seen or visible at insertion time.
      if (stopped || (!pending && !retried && !visible())) return;
      clicked=true;
      page.clearTimeout(retry);
      retry=null;
      check();
    }};
  }
  function updateGhost(suggestion,history,live=false) {
    exposure?.stop();
    exposure=null;
    if (!layout?.paused) layout?.finish();
    composer?.sync(suggestion,false,live);
    // Expiry can clamp the viewport twice if the reader already folded
    // the draft. Keep the original offset unless they moved in between.
    let readingTop;
    if (!suggestion && ghost && jumpState.searchOrigin===undefined) {
      if (jumpState.folded) jumpState.update();
      const top=history.scrollTop;
      if (jumpState.folded) readingTop=jumpState.folded.top;
      else if (history.scrollHeight-history.clientHeight-top>2) readingTop=top;
    }
    resizeGhost(history,()=>{
      const returning=ghost?.contains(doc.activeElement);
      ghost?.remove();
      ghost=suggestion?ghostPanel(suggestion,history):null;
      if (ghost) history.after(ghost);
      if (returning) history.focus({preventScroll:true});
    });
    if (readingTop!==undefined) rememberFold(history,readingTop);
    exposure=watchGhost(suggestion);
  }
  // Keep only message IDs and the viewport offset across an explicit reload.
  function readingPosition(history) {
    // Search or refresh can start before ResizeObserver sees a smaller viewport.
    // Folding Ghost can clamp the viewport to the bottom without the reader
    // moving there. Resolve the original top against the still-mounted bubbles.
    if (jumpState.folded) jumpState.update();
    const scroll=history.scrollTop;
    const folded=jumpState.folded;
    if (!folded && (scroll===jumpState.pinnedAt || history.scrollHeight-history.clientHeight-scroll<=2)) return null;
    const top=history.getBoundingClientRect().top+(folded?folded.top-scroll:0);
    const bubbles=history.getElementsByTagName('article');
    // Bubbles are stacked in document order. Find the first one whose
    // bottom is below the top edge without measuring every earlier reply.
    if (!bubbles.length) return null;
    let rect=bubbles[0].getBoundingClientRect();
    let start=0,end=rect.bottom>top?0:bubbles.length;
    while (start<end) {
      const mid=Math.floor((start+end)/2);
      const box=bubbles[mid].getBoundingClientRect();
      if (box.bottom<=top) start=mid+1;
      else {end=mid;rect=box;}
    }
    if (start===bubbles.length) return null;
    // Unseen replies are already part of the current window. Keep its tail
    // separate from the earlier boundary used by the jump button.
    const lastId=rendered.at(-1).id;
    return {id:rendered[start].id,lastId,boundary:jumpState.boundary??lastId,offset:rect.top-top};
  }
  function alignMessage(history,bubble,offset) {
    const box=bubble.getBoundingClientRect();
    // A paragraph can become shorter after a rotation or an edit.
    if (offset<=-box.height) offset=0;
    const top=history.scrollTop+(box.top-history.getBoundingClientRect().top-offset);
    history.scrollTop=top;
    return top;
  }
  function refreshChat(event) {
    if (closed || root.hidden || doc.hidden || event.detail>1 || !selected || !chat.contains(event.currentTarget)
        || (connect && !doc.hasFocus())) return;
    return refreshSelected(true);
  }
  // Both controls refresh the same transcript. Only the footer button is
  // replaced during loading, so a keyboard user can stay on the list row.
  async function refreshSelected(focusHistory) {
    layout?.finish();
    pendingQuery='';
    const row=selected;
    // A null search origin means the reader was at the end. Only undefined
    // means the search is closed and the current position is authoritative.
    const position=jumpState.searchOrigin===undefined
      ?readingPosition(chat.querySelector('.m3in-history')):jumpState.searchOrigin;
    if (!await reader.open(row) || closed || row!==selected || !rendered) return;
    restoreReading(position,focusHistory);
  }
  function restoreReading(position,focusHistory) {
    const history=chat.querySelector('.m3in-history');
    if (position) layout?.finish();
    if (position && rendered[0]?.id>position.lastId) {
      // The whole window has moved. We know which reply is available first,
      // but gaps in IDs do not tell us how many replies fell out of view.
      const info=history.querySelector('.m3in-info')??el('p','m3in-info');
      info.textContent='Прежнее место чтения недоступно. Показаны последние сообщения.';
      if (!info.parentNode) history.prepend(info);
      history.setAttribute('role','region');
      history.setAttribute('aria-label',info.textContent);
      history.scrollTop=0;
      jumpState.update();
    } else if (position) {
      // Continue at the next available reply. If only earlier messages
      // survived, this is the first addition, even after a gap in IDs.
      const index=rendered.findIndex(message=>message.id>=position.id);
      const bubbles=history.querySelectorAll('article');
      const bubble=bubbles[index];
      if (bubble) {
        const offset=rendered[index].id===position.id?position.offset:0;
        const top=alignMessage(history,bubble,offset);
        // A refresh with no new messages can leave the same anchor clamped.
        if (!ghost && rendered[index].id===position.id) rememberFold(history,top);
        jumpState.restore(position.boundary,bubbles);
      }
    }
    // A reader may already be on the replacement back button.
    if (focusHistory && (doc.activeElement===doc.body || doc.activeElement===chat.querySelector('.m3in-head h2'))
        && !doc.querySelector('.m3-menu[open]')) history.focus({preventScroll:true});
  }
  function addHistoryJump(history,footer) {
    let firstAdded=null;
    const state={boundary:null,folded:null,searchOrigin:undefined,pinnedAt:null,update,restore};
    function restore(boundary,bubbles) {
      // IDs strictly increase, but the boundary message may have disappeared.
      const index=rendered.findIndex(message=>message.id>boundary);
      if (index>=0) {
        state.boundary=boundary;
        firstAdded=bubbles[index];
      }
      update();
    }
    const jump=button('m3in-jump','',()=>{
      if (closed || root.hidden || doc.hidden || !chat.contains(history) || jump.hidden) return;
      if (firstAdded) {
        history.scrollTop+=firstAdded.getBoundingClientRect().top-history.getBoundingClientRect().top;
        firstAdded=state.boundary=null;
      } else history.scrollTop=history.scrollHeight;
      update();
      history.focus({preventScroll:true});
    });
    jump.hidden=true;
    footer.append(jump);
    function update() {
      if (!chat.contains(history)) return;
      const folded=state.folded;
      if (folded && (history.scrollTop!==folded.clamped || history.clientWidth!==folded.width
          || history.clientHeight!==folded.height || state.searchOrigin!==undefined)) state.folded=null;
      // Search scrolls temporarily and restores the reading position on close.
      if (state.searchOrigin!==undefined) {
        state.pinnedAt=null;
        if (mark) syncMatch(history);
        if (!jump.hidden) jump.hidden=true;
        return;
      }
      // A smaller viewport can hide the latest reply without a scroll event.
      // Follow only from the previous bottom. A manual scroll may already
      // have moved the reader even if its event has not been delivered yet.
      const end=history.scrollHeight-history.clientHeight;
      let top=history.scrollTop;
      if (top===state.pinnedAt && end-top>2) {
        history.scrollTop=end;
        top=history.scrollTop;
      }
      const atEnd=end-top<=2;
      state.pinnedAt=atEnd?top:null;
      if (firstAdded) {
        const rect=firstAdded.getBoundingClientRect();
        const visible=history.getBoundingClientRect().bottom-rect.top;
        if (atEnd || visible>=Math.min(64,rect.height)) firstAdded=state.boundary=null;
      }
      if (atEnd && doc.activeElement===jump) history.focus({preventScroll:true});
      jump.hidden=atEnd;
      const label=firstAdded?'Новые сообщения, к первому добавленному':'Вниз, к последнему сообщению';
      if (jump.getAttribute('aria-label')!==label) {
        jump.setAttribute('aria-label',label);
        jump.textContent=firstAdded?'Новые ↓':'Вниз ↓';
      }
    }
    history.addEventListener('scroll',update);
    state.observer=new page.ResizeObserver(update);
    state.observer.observe(history);
    return state;
  }
  function addMessageSearch(head,history,hasEarlier) {
    // Message elements stay fixed until this transcript is replaced. Reuse
    // only the nodes, never the query, matches or offsets from a prior search.
    let texts;
    const open=button('m3in-find-open','Поиск',startSearch);
    open.setAttribute('aria-label','Поиск в диалоге');
    head.append(open);
    function startSearch() {
      if (!chat.contains(head) || head.classList.contains('m3in-searching')) return;
      layout?.finish();
      jumpState.searchOrigin=readingPosition(history);
      const fromEnd=jumpState.searchOrigin===null;
      const origin=history.scrollTop;
      const panel=el('div','m3in-find');
      const input=el('input','');
      input.type='search';
      input.autocomplete='off';
      input.spellcheck=false;
      input.maxLength=200;
      input.placeholder='Поиск в диалоге';
      input.setAttribute('aria-label',input.placeholder);
      input.setAttribute('aria-describedby',head.id);
      const count=el('span','m3in-count');
      count.setAttribute('aria-live','polite');
      // A scroll or a visit to the Ghost source can leave the hit off screen.
      // Reuse the exact range without advancing or reopening the keyboard.
      const locate=button('m3in-locate','',()=>{
        if (closed || root.hidden || doc.hidden || !chat.contains(panel) || !mark
            || !history.contains(mark.startContainer ?? mark)) return;
        syncMatch(history,true);
      });
      locate.title='Вернуться к текущему совпадению';
      const older=button('','↑',()=>move(1));
      const newer=button('','↓',()=>move(-1));
      const close=button('','×',finish);
      older.setAttribute('aria-label','К совпадению выше');
      newer.setAttribute('aria-label','К совпадению ниже');
      close.setAttribute('aria-label','Закрыть поиск');
      older.disabled=newer.disabled=true;
      panel.append(input,count,older,newer,close);
      if (hasEarlier) panel.append(el('small','','Поиск по загруженным сообщениям'));
      const stride=64;
      let matches=[],total=0,index=0,lastQuery='',pattern,previous;
      function move(step) {
        if (!total || !chat.contains(panel)) return;
        clearMark();
        index=(index+step+total)%total;
        locate.textContent=(index+1)+' из '+total;
        locate.setAttribute('aria-label',locate.textContent+'. '+locate.title);
        if (!locate.parentNode) count.replaceChildren(locate);
        // Walk upwards from the latest hit, counting non-overlapping matches
        // from the start of each message. Replay at most one block per move.
        const {node,through,offsets}=matches.find(item=>item.through>index);
        const text=node.textContent,ordinal=through-index-1;
        pattern.lastIndex=offsets[Math.floor(ordinal/stride)];
        for (let skip=ordinal%stride;skip>0;skip--) {
          if (!pattern.test(text)) return;
        }
        const match=pattern.exec(text);
        if (!match) return;
        const start=match.index,end=pattern.lastIndex;
        if (page.CSS?.highlights && page.Highlight && node.childNodes.length===1 && node.firstChild.nodeType===3) {
          mark=doc.createRange();
          mark.setStart(node.firstChild,start);
          mark.setEnd(node.firstChild,end);
          page.CSS.highlights.set(highlightName,new page.Highlight(mark));
        } else {
          mark=el('mark','',text.slice(start,end));
          node.replaceChildren(text.slice(0,start),mark,text.slice(end));
        }
        syncMatch(history,true);
      }
      function find() {
        // Removing a focused input can synchronously commit an unfinished IME
        // on blur while the panel is still attached. Never restore a closed hit.
        if (jumpState?.searchOrigin===undefined || !chat.contains(panel)) return;
        // Preserve the active hit when only spelling changes. Fold only
        // Russian and ASCII capitals here. Lowercasing arbitrary Unicode
        // could expand a literal (İ) or change a prefix (Greek sigma).
        const query=searchPhrase(input.value).replace(/[A-ZА-ЯЁ]+/g,run=>run.toLowerCase()).replaceAll('ё','е');
        if (query===lastQuery) return;
        // A longer literal can only match a previous hit's message. Recheck
        // that whole message because overlapping starts may become relevant.
        // Completing a surrogate pair changes the last code point under /u.
        const extendsPrefix=prefix=>prefix && query.startsWith(prefix) && !/[\uD800-\uDBFF]$/.test(prefix);
        // This panel belongs to a fixed transcript. Keep one successful
        // prefix and its sparse offsets. Only an exact return can reuse
        // offsets, since a different suffix can shift overlapping matches.
        let candidates;
        if (extendsPrefix(lastQuery)) {
          candidates=matches.length<texts.length ? matches.map(hit=>hit.node) : texts;
          if (total) previous={prefix:lastQuery,nodes:candidates,matches,total,pattern,index};
        } else if (previous && extendsPrefix(previous.prefix)) {
          candidates=previous.nodes;
        } else previous=null;
        lastQuery=query;
        clearMark();
        matches=[];
        total=index=0;
        if (query===previous?.prefix) {
          ({matches,total,pattern,index}=previous);
        } else if (query) {
          // Store a running count per matching message, never a DOM node per hit.
          // Match against the original text to keep UTF-16 offsets for Range and mark.
          const literal=query.replace(/[.*+?^${}()|[\]\\]/g,'\\$&').replace(/[еёий]/gi,russianLetter);
          // A pasted fragment can also start inside a decomposed letter.
          const boundary=query[0]==='\u0306'?'(?<!и)':query[0]==='\u0308'?'(?<!е)':'';
          pattern=new RegExp(boundary+literal.replaceAll('-',hyphen.source).replaceAll(' ',horizontalGap.source),'giu');
          texts??=Array.from(history.querySelectorAll('article p')).reverse();
          for (const node of candidates ?? texts) {
            const text=node.textContent,previous=total,offsets=[0];
            pattern.lastIndex=0;
            while (pattern.test(text)) {
              total++;
              if ((total-previous)%stride===0) offsets.push(pattern.lastIndex);
            }
            if (total>previous) matches.push({node,through:total,offsets});
          }
        }
        older.disabled=newer.disabled=total<2;
        if (total) {
          // Only keep the old position through an uninterrupted run of misses.
          if (previous) previous.index=0;
          move(0);
        } else count.textContent=query?'Не найдено':'';
      }
      function finish() {
        if (!chat.contains(panel)) return;
        const position=jumpState.searchOrigin;
        jumpState.searchOrigin=undefined;
        clearMark();
        panel.remove();
        head.classList.remove('m3in-searching');
        if (position) {
          const index=rendered.findIndex(message=>message.id===position.id);
          const top=alignMessage(history,history.getElementsByTagName('article')[index],position.offset);
          // Ghost may have folded or expired before or during this search.
          if (!ghost || ghost.querySelector('p').hidden) rememberFold(history,top);
        } else history.scrollTop=history.scrollHeight;
        jumpState.update();
        open.focus({preventScroll:true});
      }
      const composing=bindSearch(input,find);
      panel.addEventListener('keydown',event=>{
        if (closed || root.hidden || doc.hidden || event.defaultPrevented || event.target!==doc.activeElement
            || composing() || event.isComposing || event.keyCode===229 || event.ctrlKey || event.metaKey || event.altKey) return;
        if (event.key==='Escape') {
          if (event.shiftKey || doc.querySelector('.m3-menu[open]')) return;
          event.preventDefault();
          finish();
        } else if (event.target===input && event.key==='Enter') {
          event.preventDefault();
          move(event.shiftKey?-1:1);
        }
      });
      // List filters can hide this row while the transcript stays open.
      // Keep the admitted contact and channel visible throughout the search.
      head.classList.add('m3in-searching');
      head.after(panel);
      jumpState.update();
      history.scrollTop=fromEnd?history.scrollHeight:origin;
      // Moving focus can commit a list IME edit and invalidate the query.
      input.focus({preventScroll:true});
      if (!chat.contains(panel)) return;
      const query=pendingQuery;
      pendingQuery='';
      // Use the same match, highlight and navigation path as typed input.
      if (query && query.length<=input.maxLength && !composingList()) {
        input.value=query;
        input.select();
        find();
      }
    }
  }
  function backToList(event) {
    // A queued activation from a replaced loading panel or chat is stale.
    if (chat.contains(event.currentTarget)) loadList(selected);
  }
  // Paint the latest messages first, then resolve earlier heights in small
  // groups. Keep the same DOM for selection, search and assistive technology.
  function layOutEarlier(history,earlier) {
    const work={
      frame:0,paused:false,
      finish:()=>expand(true),
      pause() {
        work.paused=true;
        page.cancelAnimationFrame(work.frame);
      },
      resume() {
        work.paused=false;
        work.frame=page.requestAnimationFrame(()=>expand());
      }
    };
    layout=work;
    function expand(all=false) {
      if (layout!==work) return;
      page.cancelAnimationFrame(work.frame);
      const position=readingPosition(history);
      // A manual scroll or explicit navigation needs final geometry now.
      const count=all || position ? earlier.length : 16;
      for (const bubble of earlier.splice(-count)) bubble.classList.remove('m3in-later');
      if (earlier.length) work.resume();
      else layout=null;
      if (position) {
        const index=rendered.findIndex(message=>message.id===position.id);
        alignMessage(history,history.getElementsByTagName('article')[index],position.offset);
      } else history.scrollTop=history.scrollHeight;
      jumpState.update();
    }
    work.frame=page.requestAnimationFrame(()=>{
      if (layout===work) work.resume();
    });
  }
  function showChat(view) {
    // Keep the transcript, selection and keyboard focus on arrival and expiry.
    if (rendered===view.messages) {
      composer?.advise(view.managerAdvice);
      if (view.managerAdvice) return;
      if (view.changed) {
        exposure?.stop('stale');
        exposure=null;
        media?.destroy();
        if (ghost) updateGhost(null,chat.querySelector('.m3in-history'));
        composer?.sync(null,true,view.live);
        chat.querySelector('.m3in-footer [role="status"]').textContent='Диалог изменился';
        return;
      }
      updateGhost(view.ghost,chat.querySelector('.m3in-history'),view.live);
      return;
    }
    // Replacing the loading panel removes its focused back button.
    const backFocused=doc.activeElement===chat.querySelector('.m3in-back');
    const chatFocused=doc.activeElement===chat;
    const live=view.live && (!!composer || (selected.deliveryCheck && rendered!==null));
    const previous=live && chat.querySelector('.m3in-history');
    const find=live && chat.querySelector('.m3in-find input');
    const query=find && doc.activeElement===find ? [find.value,find.selectionStart,find.selectionEnd] : null;
    const historyFocused=live && doc.activeElement===previous;
    if (live) layout?.finish();
    const position=live && (jumpState.searchOrigin===undefined ? readingPosition(previous) : jumpState.searchOrigin);
    clearChat(live);
    rendered=view.messages;
    media=conversationMedia(view);
    // The current contact name can be newer than the list projection.
    distinguishContact(view.header);
    if (pendingQuery && normalize(view.header.name).includes(normalize(pendingQuery))) pendingQuery='';
    const head=el('header','m3in-head');
    head.id='m3in-contact';
    const back=button('m3in-back','‹ К списку',backToList);
    const name=el('h2','',view.header.name||'Без имени');
    name.tabIndex=-1;
    if (rows.length>1) {
      const change=button('m3in-switch','',changeChat);
      change.setAttribute('aria-label','Сменить диалог');
      change.setAttribute('aria-haspopup','dialog');
      name.append(change);
    }
    head.append(back,name,el('small','',channelLabel(view.header)));
    const history=el('div','m3in-history');
    history.tabIndex=0;
    if (view.hasEarlier) history.append(el('p','m3in-info','Показаны последние сообщения'));
    if (!view.messages.length && !view.catalogEntries?.length) history.append(el('p','m3in-info','Пока нет сообщений'));
    const earlier=[];
    const defer=view.messages.length>64 && page.CSS?.supports('content-visibility','auto');
    let lastMinute, clockText;
    function timeLabel(time,createdAt) {
      // Only reuse the displayed minute within this transcript. The instant
      // and the clock used for Ghost checks retain their full precision.
      const minute=Math.floor(time/60000);
      // Early historical Moscow offsets can include seconds.
      if (minute!==lastMinute || time<0) {
        messageClock??=new Intl.DateTimeFormat('ru-RU',
          {day:'numeric',month:'short',year:'numeric',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'});
        clockText=messageClock.format(time)+'\u00a0МСК';
        lastMinute=minute;
      }
      const stamp=el('time','',clockText);
      stamp.dateTime=createdAt;
      return stamp;
    }
    // A card opening is a dated system event. Keep article positions reserved for real messages.
    const entries=view.catalogEntries || [];
    const cutoff=view.hasEarlier?parseMessageTime(view.messages[0]?.createdAt):null;
    let entryIndex=0;
    function showEntries(until) {
      while (entryIndex<entries.length) {
        const {name,tvid,createdAt}=entries[entryIndex];
        const time=parseMessageTime(createdAt);
        if (time>until) break;
        entryIndex++;
        if (cutoff!==null && time<cutoff) continue;
        const event=el('div','m3in-catalog-entry');
        const label=el('small','','Переход из карточки отеля · ');
        label.append(timeLabel(time,createdAt));
        event.append(label,el('strong','',name),el('small','','TVID '+tvid));
        history.append(event);
      }
    }
    for (const message of view.messages) {
      const bubble=el('article','m3in-bubble '+(message.author==='manager'?'m3in-out':''));
      const label=el('small','',sender[message.author]);
      if (message.callback) label.textContent+=' · Кнопка';
      const time=parseMessageTime(message.createdAt);
      if (time!==null) {
        showEntries(time);
        label.append(' · ',timeLabel(time,message.createdAt));
      } else if (/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test(message.createdAt)) {
        const day=message.createdAt.slice(0,10), date=calendarDay(day);
        if (date) {
          const stamp=el('time','',date);
          stamp.dateTime=day;
          label.append(' · ',stamp);
        }
      }
      bubble.append(label);
      if (message.text) bubble.append(el('p','',message.text));
      if (message.attachment) media.add(bubble,message,true);
      if (defer && earlier.length<view.messages.length-20) {
        bubble.classList.add('m3in-later');
        earlier.push(bubble);
      }
      history.append(bubble);
    }
    showEntries(Infinity);
    if (view.messages.length) addMessageSearch(head,history,view.hasEarlier);
    chat.append(head,history);
    if (!live && view.ghost) updateGhost(view.ghost,history);
    const footer=el('footer','m3in-info m3in-footer');
    const status=el('span','','Только просмотр');
    status.setAttribute('role','status');
    const refresh=button('m3in-recheck','Обновить',refreshChat);
    refresh.setAttribute('aria-label','Обновить диалог');
    footer.append(status);
    jumpState=addHistoryJump(history,footer);
    footer.append(refresh);
    chat.append(footer);
    if (selected.deliveryCheck) {
      status.textContent='Проверка доставки · Только просмотр';
    } else if (live) {
      composer.refresh(view,footer);
      if (view.ghost) updateGhost(view.ghost,history);
    } else composer=addComposer(view,footer);
    if (earlier.length) layOutEarlier(history,earlier);
    history.scrollTop=history.scrollHeight;
    jumpState.update();
    if (live) {
      restoreReading(position,historyFocused);
      if (query && view.messages.length) {
        pendingQuery=query[0];
        head.querySelector('.m3in-find-open').click();
        chat.querySelector('.m3in-find input')?.setSelectionRange(query[1],query[2]);
      }
      return;
    }
    // A cached MediaQueryList can still report the old viewport in WebKit
    // when the read finishes just after a rotation. Follow actual layout.
    if ((chatFocused || (side.getClientRects().length===0
        && (doc.activeElement===doc.body || doc.activeElement===visible.get(listedRow(selected)))))
        && !doc.querySelector('.m3-menu[open]')) {
      (backFocused?back:name).focus({preventScroll:true});
    }
  }
  // An admitted list is independent of the selected transcript. Only a
  // foreground Ideas tab polls, never two reads at once or a hidden session.
  let feedTimer, feedRequest, feedStale=false, feedPending=false;
  function stopFeed() {
    page.clearTimeout(feedTimer);
    feedTimer=null;
    feedRequest?.abort();
    feedRequest=null;
    feedStale=false;
    feedPending=false;
    pages.removeAttribute('aria-busy');
    feedsBox.removeAttribute('aria-busy');
    loadMore.removeAttribute('aria-busy');
    reload.removeAttribute('aria-busy');
  }
  function activeFeed() {
    return !closed && !busy && !recovery && !root.hidden && !doc.hidden && root.isConnected &&
      (!connect || doc.hasFocus()) && reader?.supportsIdeas?.();
  }
  function hasIdeasPage() {
    return ideas && (pagination || rows.length || perspective?.id) && activeFeed();
  }
  function scheduleFeed(delay=5000) {
    if (!ideas || !activeFeed()) return;
    if (feedRequest) { feedPending=true; return }
    page.clearTimeout(feedTimer);
    feedTimer=page.setTimeout(()=>updateFeed(false),delay);
  }
  function takePage(view) {
    awaitingReview=null;
    if (view.pagination?.feeds && view.pagination.feeds.selected!==pagination?.feeds?.selected) {
      unownedOnly=false;
      reviewOpen=view.pagination.feeds.selected==='review';
      foldedSearch=false;
      reviewFilter=null;
    }
    setPagination(view.pagination);
    rows=view.rows;
    if (!perspective && (ideas || !reader.supportsIdeas?.())) syncDeferrals(view);
    more=view.hasMore;
    duplicates.clear();
    const seen=new Map();
    for (const row of rows) {
      const key=labelKey(row);
      if (seen.has(key)) {
        duplicates.add(seen.get(key));
        duplicates.add(row.id);
      } else seen.set(key,row.id);
    }
    channelFilter.value=selectedChannel;
    channelFilter.hidden=!selectedChannel && !rows.some(row=>row.channel!==rows[0].channel);
  }
  async function updateFeed(switching,target=pagination?.page ?? 1,cardStep=0,feed=pagination?.feeds?.selected,grow=false) {
    feedTimer=null;
    if (!activeFeed() || feedRequest || (!switching && !ideas) || (perspective && !perspective.id)) return;
    const blocked=()=>pendingDecision || sheet || hold || composingList() || (selected && !rendered) ||
      (!switching && !feedStale && !awaitingReview && target===pagination?.page && Date.now()<editingUntil &&
        chat.querySelector('.m3in-plan-editor[open]'));
    if (blocked()) {
      feedTimer=page.setTimeout(()=>updateFeed(switching,target,cardStep,feed,grow),500);
      return;
    }
    const request=feedRequest=new AbortController();
    const started=Date.now();
    const read=perspective ? reader.refreshPerspective.bind(null,perspective.id) : ideas ? reader.refreshIdeas : reader.refreshInbox;
    const ok=await read(view=>{
      if (!activeFeed() || blocked() || feedRequest!==request || (view.state==='ideas')!==ideas) return false;
      inboxCheckedAt=started;
      const moved=(switching && !cardStep && !grow) || (!view.pagination?.feeds && pagination?.page!==view.pagination?.page);
      if (!moved && !switching && !feedStale && !awaitingReview && more===view.hasMore && rows.length===view.rows.length &&
          pagination?.total===view.pagination?.total && pagination?.deferred===view.pagination?.deferred &&
          pagination?.backlog===view.pagination?.backlog &&
          JSON.stringify(pagination?.feeds)===JSON.stringify(view.pagination?.feeds) &&
          rows.every((row,i)=>row===view.rows[i]) && (perspective || !Array.from(decisions.values()).some(d=>d.until<=started))) {
        rows=view.rows;
        if (!unowned.hidden) updateWaitingCount(lastFilter.found.filter(row=>needsOwner(row) && actionable(row)));
        if (pagination?.revision!==view.pagination?.revision ||
            pagination?.previousRevision!==view.pagination?.previousRevision) setPagination(view.pagination);
        return true;
      }
      feedStale=false;
      const top=list.scrollTop, active=doc.activeElement;
      const entries=Array.from(visible);
      const focused=entries.find(([,item])=>item.parentElement.contains(active));
      // Follow the highest priority while idle. Once the manager pages through
      // ideas, keep the same contact and keyboard position across a reorder.
      const cardFocus=active.closest('.m3in-first');
      const browsing=entries.find(([,item],i)=>(i>0 || cardFocus || pagination?.page>1) && item.classList.contains('m3in-featured'));
      const step=active.closest('.m3in-pager')?(active.matches(':last-child')?1:-1):0;
      const numbered=new Set(duplicates);
      if (moved) {
        reviewOpen=foldedSearch=false;
        allUrgent=false;
        reviewFilter=null;
      }
      if (pagination?.feeds && feed!==pagination.feeds.selected) {
        search.value=selectedChannel='';
        missedPosition=null;
      }
      const reviewed=awaitingReview;
      takePage(view);
      searchText.clear();
      // When a namesake joins or leaves, refresh the accessible button labels too.
      for (const [row,item] of visible) {
        if (numbered.has(row.id)===duplicates.has(row.id)) continue;
        item.querySelector('.m3in-person small').textContent=channelLabel(row);
        item.nextElementSibling.setAttribute('aria-label',previewLabel(row));
        item.parentElement.querySelector('.m3in-reply')?.setAttribute('aria-label',replyLabel(row));
      }
      const query=normalize(search.value);
      const across=cardStep && (moved || grow) && pagination?.page===target && !selected && !selectedChannel && !query;
      const currentIdea=row=>!row.idea?.backlog && actionable(row);
      const extended=grow && across ? byLane(rows).filter(actionable) : [];
      const after=entries.length ? extended.findIndex(row=>draftKey(row)===draftKey(entries.at(-1)[0]))+1 : 0;
      const current=extended.length ? extended[Math.min(after || entries.length,extended.length-1)] :
        across ? (cardStep<0 ? byLane(rows).findLast(currentIdea) : byLane(rows).find(currentIdea)) :
        !moved && browsing && rows.find(row=>draftKey(row)===draftKey(browsing[0]) &&
          !(row.id===reviewed && row.review?.until));
      renderRows(query,true,current?.id ?? null);
      if (moved) {
        side.scrollTop=0;
        const held=postponed.querySelector('.m3in-held');
        if (held) held.scrollTop=0;
      }
      list.scrollTop=moved?0:top;
      if (across) visible.get(current)?.scrollIntoView({block:'nearest'});
      if (cardFocus && doc.activeElement===doc.body && visible.get(current)?.classList.contains('m3in-featured')) {
        focusIdea(chat.querySelector('.m3in-first'),current,step);
      }
      if (focused && doc.activeElement===doc.body) {
        const item=visible.get(listedRow(focused[0]));
        const target=active===focused[1]?item:active.matches('.m3in-reply')
          ?item?.parentElement.querySelector('.m3in-reply'):item?.nextElementSibling;
        (target || item)?.focus({preventScroll:true});
      }
      if (!chat.firstChild && !selected) chat.append(el('p','m3in-empty',ideas?'Выберите идею':'Выберите диалог для просмотра'));
    },request.signal,target,feed);
    if (feedRequest!==request) return;
    feedRequest=null;
    const pending=feedPending;
    feedPending=false;
    const manual=pages.hasAttribute('aria-busy');
    pages.removeAttribute('aria-busy');
    feedsBox.removeAttribute('aria-busy');
    loadMore.removeAttribute('aria-busy');
    reload.removeAttribute('aria-busy');
    if (!activeFeed()) return;
    if (!ok && !blocked()) {
      feedStale=true;
      notice.textContent=manual?'Не удалось открыть страницу. Попробуйте ещё раз.':
        ideas?'Не удалось обновить идеи. Повторяем…':'Не удалось обновить диалоги.';
    }
    if (!ok && switching && blocked() && !manual) feedTimer=page.setTimeout(()=>updateFeed(true),500);
    else scheduleFeed(pending?100:5000);
  }
  // Only remember whether an idle Ideas list may be read again. A pause
  // still discards every row, search, decision, draft and transcript.
  let recovery=null, resumeListOnly=false, onlineAgain=false;
  let sameAdmission=()=>false;
  function listOnly() {
    return ideas && !perspective && !selected && !queuedOpen && !sheet && !switcher && !hold && !pendingDecision &&
      !Array.from(journeys.values()).some(set=>set.items.some(item=>item.draft || item.plan)) &&
      !doc.querySelector('dialog[open],.m3-menu[open]');
  }
  function permitResume(retrying) {
    if (closed || root.hidden || !root.isConnected || doc.hidden || !doc.hasFocus() ||
        page.navigator.onLine===false || !listOnly() || !sameAdmission()) return false;
    if (retrying) notice.textContent='Не удалось загрузить идеи. Повторяем…';
    return true;
  }
  function present(view,returningFrom) {
    if (closed) return;
    if (view.state==='cleared' && (pagination || rows.length)) {
      resumeListOnly=!!connect && !busy && reader?.supportsIdeas?.() && listOnly() && sameAdmission();
    } else if (view.state==='loading-inbox' || view.state==='unavailable') {
      resumeListOnly=onlineAgain=false;
    }
    busy=view.state==='loading-inbox';
    viewButton.disabled=busy || view.state==='unavailable' || view.state==='cleared';
    // Only a successful inbox read started at or after expiry releases
    // a deferred turn. A local filter or an older in-flight read cannot.
    if (busy) inboxRequestedAt=Date.now();
    if (view.state==='inbox') inboxCheckedAt=inboxRequestedAt;
    // Native disabled drops keyboard focus on the next frame. loadList
    // already refuses every activation while busy, including synthetic clicks.
    if (busy && doc.activeElement===reload) {
      reload.setAttribute('aria-disabled','true');
    } else {
      reload.removeAttribute('aria-disabled');
      reload.disabled=busy;
    }
    search.disabled=busy && !returningFrom;
    // Keep the foreground interval across both live and manual reads of
    // this same admitted row. Blur and hidden documents clear the reader.
    if (view.state==='conversation') {
      if (root.hidden || doc.hidden || !doc.hasFocus()) foreground=null;
      else if (foreground?.row!==selected) foreground={row:selected,since:page.performance?.now?.()};
      // Capture a verified owner version before laying out the conversation
      // or the editor. Without a draft, require a focused owner receipt.
      if (ghostDiagnostics && view.ghost?.ghostId) {
        recordGhost(ghostReceipt(view.header,view.messages,view.ghost),'received',foregroundDuration());
      } else if (ghostDiagnostics && view.observation && foreground?.row===selected && root.isConnected) {
        const elapsed=foregroundDuration();
        if (elapsed!==undefined) recordGhost(view.observation,'observed',elapsed);
      }
      if (rendered && (view.messages!==rendered || !!ghost!==!!view.ghost || view.changed)) scheduleFeed(100);
      return showChat(view);
    }
    if (view.state!=='loading-conversation' || foreground?.row!==selected) foreground=null;
    clearChat();
    if (view.state==='loading-conversation') {
      shell.classList.add('m3in-open');
      chat.append(button('m3in-back','‹ К списку',backToList),el('p','m3in-empty','Загружаем переписку…'));
      return;
    }
    shell.classList.remove('m3in-open');
    if (view.state==='loading-inbox') {
      recovery=null;
      if (returningFrom) {
        dismissPreview();
        for (const reply of list.querySelectorAll('.m3in-reply')) reply.disabled=true;
        visible.get(listedRow(returningFrom))?.setAttribute('aria-pressed','false');
        notice.textContent='Обновляем диалоги…';
        return;
      }
      clearRows();
      notice.textContent=ideas && reader.supportsIdeas?.()?'Загружаем идеи…':'Загружаем диалоги…';
    } else if (view.state==='inbox') {
      const requested=queuedOpen;
      const query=composingList() ? lastFilter?.query ?? '' : normalize(search.value);
      if (rows.length) clearRows();
      if (reader.supportsIdeas?.() && (!!view.ideas!==ideas || (!pagination && view.pagination?.page>1))) {
        anchor=null;
        updateFeed(true);
        return;
      }
      takePage(view);
      scheduleFeed();
      // An answered or displaced idea can leave the page while its private,
      // unsent edits still belong to this session. Opening it rechecks access.
      if (!reader.supportsIdeas?.()) {
        const admitted=new Set(rows.map(draftKey));
        for (const key of journeys.keys()) if (!admitted.has(key)) journeys.delete(key);
      }
      if (requested) anchor=null;
      renderRows(query,true);
      if (requested) {
        const row=rows.find(candidate=>draftKey(candidate)===requested.key);
        const item=visible.get(row);
        if (item && !requested.preview) return openRow(row,item);
        if (item) previewRow(row,item,requested.more?item.nextElementSibling:item);
        else notice.prepend('Диалога больше нет в этом списке. ');
      }
      if (!chat.firstChild) chat.append(el('p','m3in-empty',rows[0]?.action?'Выберите идею':'Выберите диалог для просмотра'));
    } else {
      wipe();
      search.disabled=true;
      if (view.state==='unavailable') recovery='unavailable';
      else if (connect && view.state==='cleared' && !recovery) recovery='paused';
      if (recovery==='unavailable') {
        notice.textContent='Не удалось открыть диалоги.';
        if (connect) notice.append(' ',reopen());
      } else {
        notice.textContent=recovery==='offline'?'Проверьте соединение и нажмите «Обновить».':'Просмотр приостановлен.';
      }
    }
  }
  function reopen() {
    const link=el('a','','Открыть кабинет заново');
    link.href='/manager3/';
    return link;
  }
  let reader, connecting=false;
  const lifetime=new AbortController();
  function start(source) {
    if (closed) return;
    if (shell.parentNode!==root || (connect && (doc.hidden || !doc.hasFocus()))) return revoke();
    readAttachment=source.readAttachment;
    changeDeferral=source.changeDeferral;
    recordGhost=source.recordGhost;
    ghostDiagnostics=typeof source.ghostObservation==='function';
    if (connect && source.readIdeas) {
      // The session owner freezes one object per login. Retain neither
      // credentials nor an old admission after it has been invalidated.
      const admission=new WeakSet();
      const session=source.currentSession();
      if (session?.admitted===true && Object.isFrozen(session)) admission.add(session);
      sameAdmission=()=>{
        try { return admission.has(source.currentSession()) } catch { return false }
      };
    }
    reader=createManager3Reader({...source,present,canWatch:row=>!closed && root.isConnected &&
      !root.hidden && !doc.hidden && doc.hasFocus() && selected===row});
    if (reader.supportsIdeas() && typeof source.readPerspectives==='function' && typeof source.readPerspective==='function') {
      readPerspectives=source.readPerspectives;
      if (typeof source.readPerspectiveReason==='function') readPerspectiveReason=source.readPerspectiveReason;
      side.insertBefore(viewButton,searchBox);
    }
    unbind=bindManager3Lifetime(reader,sessionEvents,page);
    loadList();
  }
  function admitWhenActive(event) {
    if (closed || root.hidden || doc.hidden || !doc.hasFocus() || (reader && event?.target===reload)) return;
    // Never use a network event to authorize a read. Only an already
    // admitted list can recover online, with its original session binding.
    if (reader) {
      if (recovery && ideas && reader.supportsIdeas?.() && !sameAdmission()) return revoke();
      if (resumeListOnly && (recovery==='paused' || (recovery==='offline' && onlineAgain))) {
        reader.resumeIdeas(permitResume);
      } else if (recovery==='paused') loadList();
      // Some mobile browsers lose focus during a poll without a blur
      // event. Restart the timer only if no read or timer is still active.
      else if (!feedTimer && !feedRequest && !pendingDecision && hasIdeasPage()) scheduleFeed(0);
      return;
    }
    if (connecting) return;
    connecting=true;
    notice.textContent='Проверяем доступ…';
    boundedManagerRead(lifetime,signal=>connect({signal,onDenied:revoke})).then(start).catch(revoke);
  }
  function pause() {
    if (!reader) {
      if (connecting) revoke();
      return;
    }
    reader.clear();
  }
  function onDisconnect() {
    // Cancel the pending admission or private snapshot. Network hints do not
    // authorize a retry or prevent an explicit refresh on the same session.
    if (!reader) return pause();
    if (recovery==='unavailable') return;
    onlineAgain=false;
    recovery='offline';
    reader.clear();
  }
  function onReconnect() {
    if (recovery!=='offline' || !resumeListOnly) return;
    onlineAgain=true;
    admitWhenActive();
  }
  function onVisibility() {
    if (!reader && doc.hidden) pause();
    else if (!doc.hidden) admitWhenActive();
  }
  function loadList(returningFrom) {
    if (perspective || closed || busy || !reader || root.hidden || doc.hidden || (connect && !doc.hasFocus())) return;
    if (pendingDecision) {
      Object.assign(pendingDecision,{refresh:true,returningFrom,selected});
      notice.textContent='Сохраняем изменение…';
      return;
    }
    stopFeed();
    // The Ideas side panel stays admitted during the conversation. Back
    // closes its transcript immediately, then refreshes that same page like
    // a poll. A slow read never has to replace the entire list with a loader.
    if (returningFrom && hasIdeasPage() && reader.leaveChat?.(returningFrom)) {
      anchor=returningFrom.id;
      visible.get(listedRow(selected))?.setAttribute('aria-pressed','false');
      selected=foreground=null;
      clearChat();
      shell.classList.remove('m3in-open');
      renderRows(undefined,true);
      return updateFeed(false);
    }
    if (closed || (recovery && returningFrom)) return;
    anchor=selected?.id??null;
    selected=null;
    return reader.list('all',returningFrom,ideas,pagination?.page ?? 1,pagination?.feeds?.selected);
  }
  // Navigate the filtered DOM in server order. Only native button activation opens a chat.
  function cancelOpen() {
    if (!busy || search.disabled) return;
    queuedOpen=null;
    anchor=null;
    notice.textContent='Обновляем диалоги…';
  }
  search.addEventListener('compositionstart',cancelOpen);
  search.addEventListener('input',cancelOpen);
  const composingList=bindSearch(search,searchRows);
  search.setAttribute('aria-keyshortcuts','ArrowDown');
  let replyEnter=false;
  shell.addEventListener('keydown',event=>{
    if (closed || root.hidden || doc.hidden || event.defaultPrevented
        || event.isComposing || event.keyCode===229 || event.altKey || event.ctrlKey
        || event.metaKey || event.shiftKey || event.target!==doc.activeElement) return;
    const current=event.target;
    if (event.key==='Enter') {
      if (!event.repeat) replyEnter=current.matches('.m3in-reply,.m3in-primary[aria-haspopup]');
      else if (replyEnter && current.matches('textarea,.m3in-reply,.m3in-primary')) {
        event.preventDefault();
        return;
      }
    }
    // A held Enter can outlive a fast read or follow focus back to the search opener.
    // Keep native repeat for moving between matches in the search field.
    if (event.key==='Enter' && event.repeat &&
        (sheet || switcher || current===reload || list.contains(current) || current.classList.contains('m3in-switch')
        || pages.contains(current) || current.classList.contains('m3in-find-open')
          || current.classList.contains('m3in-ghost-toggle'))) {
      event.preventDefault();
      return;
    }
    // Reload remains available after a failed list read, even when search is disabled.
    if (search.disabled) return;
    let target;
    if (current===search) {
      if (composingList()) return;
      if (event.key==='ArrowDown') target=list.querySelector('button');
    } else if (list.contains(current)) {
      if (!['ArrowDown','ArrowUp','Home','End','Escape'].includes(event.key)) return;
      const entries=Array.from(list.querySelectorAll('.m3in-urgent button,.m3in-entry,.m3in-review'));
      const index=entries.indexOf(urgentBox.contains(current)?current:current.parentElement);
      const control=entry=>entry?.matches('button')?entry:entry?.querySelector(current.classList.contains('m3in-more')?'.m3in-more':
        current.classList.contains('m3in-reply')?'.m3in-reply':'.m3in-row') || entry?.firstElementChild;
      switch (event.key) {
        case 'ArrowDown': target=control(entries[index+1]); break;
        case 'ArrowUp': target=control(entries[index-1]) || search; break;
        case 'Home': target=control(entries[0]); break;
        case 'End': target=control(entries.at(-1)); break;
        case 'Escape':
          if (switcher || doc.querySelector('.m3-menu[open]')) return;
          target=search;
          break;
      }
    }
    if (!target || target===current) return;
    target.focus({preventScroll:true});
    if (doc.activeElement!==target) return;
    event.preventDefault();
    target.scrollIntoView({block:'nearest'});
  });
  // The host may hide the panel without changing document.visibilityState.
  // Invalidate the selection even for hide + show within a single event loop turn.
  const panels=new MutationObserver(records=>{
    if (closed) return;
    if (root.hidden || records.some(change=>change.oldValue===null)) reader?.clear();
    if (root.hidden) return;
    if (connect) admitWhenActive();
    else if (reader) loadList();
  });
  let stopWatch, unbind;
  function revoke() {
    if (closed) return;
    closed=true;
    recovery=null;
    wipe();
    panels.disconnect();
    lifetime.abort();
    reader?.clear();
    unbind?.();
    page.removeEventListener('blur',pause);
    page.removeEventListener('offline',onDisconnect);
    page.removeEventListener('online',onReconnect);
    page.removeEventListener('focus',admitWhenActive);
    page.removeEventListener('pageshow',admitWhenActive);
    doc.removeEventListener('pointerup',admitWhenActive);
    doc.removeEventListener('visibilitychange',onVisibility);
    stopWatch?.();
    sessionEvents.removeEventListener('change',revoke);
    page.removeEventListener('pagehide',revoke);
    if (shell.parentNode===root) {
      const message=el('p','m3in-empty','Просмотр закрыт. Откройте кабинет заново.');
      if (connect) {
        message.textContent='Просмотр закрыт. ';
        message.append(reopen());
      }
      root.replaceChildren(message);
    }
  }
  try {
    // Both views share one reader and one session. Never hide the admitted root
    // or briefly clear its drafts while changing the local list projection.
    nav?.addEventListener('click',event=>{
      const target=event.target.closest('button[data-view]');
      if (!target || closed || root.hidden || doc.hidden || sheet || switcher ||
          (connect && !doc.hasFocus()) || chat.querySelector('dialog[open]')) return;
      selectView(target);
      const opener=chat.querySelector('.m3in-switch');
      if (selected) showSwitcher(opener || target);
    },{signal:lifetime.signal});
    panels.observe(root,{attributeFilter:['hidden'],attributeOldValue:true});
    // Changing scroll containers can strand keyboard focus outside the viewport.
    page.matchMedia('(max-height:420px)').addEventListener('change',()=>{
      if (closed || root.hidden || doc.hidden) return;
      const active=doc.activeElement;
      if (list.contains(active)) active.scrollIntoView({block:'nearest'});
    },{signal:lifetime.signal});
    mobile.addEventListener('change',()=>{
      if (!switcher || mobile.matches) return;
      const active=doc.activeElement;
      closeSwitcher();
      const target=side.contains(active)?active:visible.get(listedRow(selected)) || search;
      target.focus({preventScroll:true});
      target.scrollIntoView({block:'nearest'});
    },{signal:lifetime.signal});
    stopWatch=watchManagerSession(page,revoke);
    sessionEvents.addEventListener('change',revoke);
    page.addEventListener('pagehide',revoke);
    if (connect) {
      page.addEventListener('focus',admitWhenActive);
      page.addEventListener('pageshow',admitWhenActive);
      doc.addEventListener('pointerup',admitWhenActive);
      page.addEventListener('blur',pause);
      page.addEventListener('offline',onDisconnect);
      page.addEventListener('online',onReconnect);
      doc.addEventListener('visibilitychange',onVisibility);
      reload.disabled=search.disabled=true;
      notice.textContent='Просмотр приостановлен.';
      admitWhenActive();
    } else {
      start({currentSession,readInbox,readIdeas,readConversation,readAttachment,changeDeferral});
    }
  } catch {
    revoke();
  }
  return revoke;
}
