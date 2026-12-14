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
export function mountManager3Inbox(root, {currentSession,readInbox,readConversation,readAttachment,sessionEvents,connect}) {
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
  const shell=el('section','m3in'), side=el('aside','m3in-side'), chat=el('section','m3in-chat');
  const nav=doc.querySelector('.m3-nav');
  let ideas=doc.body.dataset.view==='ideas';
  const bar=el('header','m3in-bar'), title=el('h2','m3in-queue',ideas?'Очередь':'Диалоги');
  const reload=button('m3in-refresh','Обновить',event=>{
    if (event.detail>1) return;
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
  bar.append(title,channelFilter,reload);
  const search=el('input','m3in-search');
  search.type='search';
  search.autocomplete='off';
  search.placeholder='Поиск по имени и сообщению';
  search.setAttribute('aria-label','Поиск по загруженным диалогам');
  const notice=el('p','m3in-notice'), list=el('div','m3in-list');
  notice.setAttribute('role','status');
  const postponed=el('details','m3in-postponed');
  postponed.hidden=true;
  side.append(bar,search,notice,postponed,list);
  chat.setAttribute('aria-label','Переписка');
  chat.tabIndex=-1;
  shell.append(side,chat);
  root.replaceChildren(shell);
  let rows=[], selected=null, anchor=null, more=false, closed=false, busy=false;
  let rendered=null, ghost=null, jumpState=null, layout=null;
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
  const draftKey=row=>row.channel+'/'+row.id;
  // A label helps a person choose. It never keys a draft, request or selection.
  const duplicates=new Set();
  function labelKey(row) { return row.channel+'/'+normalize(row.name || 'Без имени') }
  function channelLabel(row) {
    return channel[row.channel]+(duplicates.has(row.id)?' · №'+row.id:'');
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
  // parsed from chat, Ghost or the other offer. Both fees cover ONE shared bag.
  const hasDraft=row=>journeys.get(draftKey(row))?.items.some(item=>item.draft || item.plan) || false;
  // Follow only the trip the manager left active. A full preview stops
  // suggesting this draft until an edit or a newly read turn. Nothing is sent.
  function activeDraft(row) {
    const set=journeys.get(draftKey(row));
    const item=set?.items[set.index];
    return item?.draft || item?.plan ? item : null;
  }
  function selectionOnly(row) {
    const item=activeDraft(row);
    return !!item?.plan && !item.draft;
  }
  function newerReply(row) {
    if (!row.latest) return false;
    const draft=activeDraft(row);
    return !!draft && row.latest>draft.basedOn;
  }
  function interrupted(row) {
    const draft=activeDraft(row);
    return !!draft && (!draft.previewedTurn || newerReply(row));
  }
  // Only the current inbox row can carry a completed step. A fresh list
  // has new row objects. Never copy a suggestion into a draft to track it.
  const reviewedTurns=new WeakMap();
  // A deadline alone never means the customer is waiting for a reply.
  const canReply=row=>row.action==='reply' || (row.action==='task' && !!row.latest);
  function nextIdea(row,direct) {
    if (!ideas || !visible.has(row)) return null;
    const others=Array.from(visible.keys()).filter(person=>person!==row && person.action);
    const person=others.find(p=>p.action==='task' && !reviewedTurns.has(p) && (!hasDraft(p) || interrupted(p))) ||
      others.find(newerReply) ||
      others.find(p=>p.action!=='review' && !hasDraft(p) && !reviewedTurns.has(p)) ||
      others.find(interrupted);
    if (!person) return null;
    const resume=interrupted(person);
    const reply=direct && canReply(person);
    const action=person.action==='task' || newerReply(person)?ideaFor(person)[0]:
      resume?(selectionOnly(person)?'Продолжить подборку':'Сверить черновик'):
      reply?'К ответу':ideaFor(person)[0];
    const label=(resume?'Вернуться':'Дальше')+' · '+(person.name || 'Без имени')+' · '+channelLabel(person)+' — '+action;
    return {person,entry:visible.get(person),resume,reply,label};
  }
  function canAdvance(row,candidate) {
    if (!candidate || closed || busy || !ideas || selected!==row || root.hidden || doc.hidden ||
        sheet || switcher || (connect && !doc.hasFocus())) return false;
    const {person,entry,resume}=candidate;
    return visible.get(person)===entry && list.contains(entry) &&
      (resume ? interrupted(person) : !hasDraft(person));
  }
  function kopecks(raw) {
    const match=/^([0-9]{1,9}|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3}){1,2})(?:[.,]([0-9]{1,2}))?$/.exec(raw?.trim());
    return match ? Number(match[1].replace(/\s/g,''))*100+Number((match[2]||'').padEnd(2,'0')) : null;
  }
  const rubles=n=>Math.floor(n/100).toLocaleString('ru-RU')+(n%100?','+String(n%100).padStart(2,'0'):'')+' ₽';
  const dateLabel=date=>date.split('-').reverse().join('.');
  function tripSummary(plan) {
    if (!/^[1-9]\d?$/.test(plan.people)) return null;
    const lines=[], facts=[];
    for (const offer of plan.offers) {
      const {hotel,depart,back,outbound,inbound,bag}=offer;
      if (!hotel?.trim() || !outbound?.trim() || !inbound?.trim() ||
          !/^\d{4}-\d\d-\d\d$/.test(depart) || !/^\d{4}-\d\d-\d\d$/.test(back) ||
          back<depart || new Date(depart+'T23:59:59').getTime()<=Date.now()) return null;
      const base=kopecks(offer.base);
      if (!base || !['included','extra'].includes(bag)) return null;
      let total=base, baggage='один чемодан включён в обе стороны';
      if (bag==='extra') {
        const outward=kopecks(offer.outFee), home=kopecks(offer.inFee);
        if (outward===null || home===null) return null;
        total+=outward+home;
        baggage='один чемодан, в итог входит доплата туда '+rubles(outward)+' и обратно '+rubles(home);
      }
      facts.push({hotel:hotel.trim(),depart,back,outbound:outbound.trim(),inbound:inbound.trim(),base,baggage,total});
      lines.push(hotel.trim()+' · '+rubles(total)+' за всех\n'+dateLabel(depart)+' — '+outbound.trim()+
        '\n'+dateLabel(back)+' — '+inbound.trim()+'\nБагаж — '+baggage+'.');
    }
    return {text:'Туристов — '+plan.people+'.\n'+lines.join('\n\n'),people:plan.people,facts};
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
      for (let i=0;i<Math.max(old.facts.length,offers.length);i++) {
        const a=old.facts[i], b=offers[i], changes=[];
        if (!a || !b) changes.push(b?'добавлен':'убран');
        else {
          if (a.total!==b.total) changes.push(rubles(a.total)+' → '+rubles(b.total));
          if (a.hotel!==b.hotel) changes.push('отель или номер');
          if (a.depart!==b.depart || a.back!==b.back) changes.push('даты');
          if (a.outbound!==b.outbound || a.inbound!==b.inbound) changes.push('рейс или маршрут');
          if (a.baggage!==b.baggage) changes.push('багаж');
        }
        if (changes.length) lines.push('Вариант '+(i+1)+' · '+changes.join(', '));
      }
      if (offers.length===2) {
        const delta=offers[0].total-offers[1].total;
        lines.push(delta?'Вариант '+(delta<0?1:2)+' дешевле на '+rubles(Math.abs(delta))+' за всех.':'Итоги за всех равны.');
      }
    }
    item.revision={message:lines.join('\n'),retired};
  }

  // This catches explicit previous totals, not all ways of quoting a price.
  // A separate review covers conclusions without numbers and other wording.
  function oldTotal(text,retired) {
    if (!retired?.size) return false;
    const amounts=canonical(text).matchAll(/(?:^|[^0-9.,])(\d{1,3}(?: \d{3}){1,3}|\d{1,10})(?:[.,](\d{1,2}))?(?!\d|[.,]\d)(?:\s*(тыс(?:яч[аиу]?)?|₽|руб(?:лей|ля|ль)?|р)(?![а-яё]))?/giu);
    for (const [,whole,fraction,unit] of amounts) {
      const cents=Number(whole.replaceAll(' ',''))*100+Number((fraction||'').padEnd(2,'0'));
      // A small bare number can be a room, date or flight number.
      if (!unit && cents<100000) continue;
      if (retired.has(cents*(/^т/i.test(unit)?1000:1))) return true;
    }
    return false;
  }

  // A former total may still be valid for a different offer. Match only
  // explicit option totals, keeping offsets in the original textarea.
  function mismatchedOffer(text,offers) {
    if (!offers?.length) return null;
    const labels=/(?:^|[.!;\n])[\t\p{Zs}]*((?:первый|второй) +вариант|вариант *№? *[12])(?: *[—–:-] *| +стоит +)/giu;
    const price=/^((\d{1,3}(?:[ \u00a0\u2009\u202f]\d{3}){1,2}|\d{1,9})([.,]\d{1,2})? *(тыс(?:яч[аиу]?)?\.?)? *(?:₽|руб(?:лей|ля|ль)?|р)?)(?: +за всех)? *(?=$|[!;\n]|\.(?![.\d]))/iu;
    for (const label of text.matchAll(labels)) {
      const start=label.index+label[0].length;
      const match=price.exec(text.slice(start));
      if (!match) continue;
      const [,raw,whole,fraction,thousands]=match;
      if (!thousands && !/[₽р]/iu.test(raw)) continue;
      // "тыс. без багажа" and "руб. за одного" qualify a different price.
      if (/^\. *(?:[а-яё]|₽)/u.test(text.slice(start+raw.length))) continue;
      const index=/^(?:первый|вариант *№? *1)/iu.test(label[1])?0:1;
      const amount=kopecks(canonical(whole)+(fraction||''))*(thousands?1000:1);
      const offer=offers[index];
      if (amount===offer?.total) continue;
      const end=start+raw.trimEnd().length;
      return {start,end,message:offer
        ? 'Вариант '+(index+1)+' стоит '+rubles(offer.total)+' за всех. Сверьте сумму в тексте.'
        : 'Варианта '+(index+1)+' нет в подборке. Сверьте текст.'};
    }
    return null;
  }

  // Match direct statements about the two totals. Questions, conditions
  // and comparisons of individual services still need human review.
  function conflictsWithTotals(text,offers) {
    if (offers?.length!==2) return false;
    const delta=offers[0].total-offers[1].total;
    const value=canonical(text);
    const claims=value.matchAll(/(?:^|[.!;\n]) *((?:первый|второй)(?: вариант)?|вариант №? ?[12]) (дешевле|дороже)(?: на (\d{1,3}(?: \d{3}){1,2}|\d{1,9})([.,]\d{1,2})? *(тыс(?:яч[аиу]?)?)? *(?:₽|руб(?:лей|ля|ль)?|р)?)?(?: за всех)? *(?=$|[!;\n]|\.(?![.\d])|, всего )/giu);
    for (const match of claims) {
      const [,which,claim,whole,fraction,thousands]=match;
      // A dot after an abbreviation need not end the sentence.
      if (whole && /^\. *[а-яё]/u.test(value.slice(match.index+match[0].length))) continue;
      const first=/^(?:первый(?: вариант)?|вариант №? ?1)$/iu.test(which);
      const difference=first?delta:-delta;
      if (/^дешевле$/iu.test(claim)?difference>=0:difference<=0) return true;
      if (whole && kopecks(whole+(fraction||''))*(thousands?1000:1)!==Math.abs(delta)) return true;
    }
    return false;
  }

  function tripEditor(item,active,changed,onChange) {
    const panel=el('section','m3in-trips');
    panel.hidden=true;
    let until=null, confirm=null, timer=null, accepted=null;
    const toggle=button('m3in-trip-toggle','Подборка',()=>{
      if (!active()) return;
      if (panel.hidden) build();
      else close();
      onChange(!!item.plan);
      if (!panel.hidden) panel.scrollIntoView({block:'start'});
    });
    function invalidate() {
      page.clearTimeout(timer);
      timer=accepted=null;
    }
    function close() {
      invalidate();
      panel.hidden=true;
      for (const input of panel.querySelectorAll('input,select')) input.value='';
      const result=panel.querySelector('.m3in-trip-result');
      if (result) result.textContent='';
      panel.replaceChildren();
      until=confirm=null;
    }
    function expire() {
      if (!accepted) return;
      const remaining=accepted.deadline-Date.now();
      if (remaining>0) {
        timer=page.setTimeout(expire,Math.min(remaining,2147483647));
        return;
      }
      invalidate();
      if (active()) onChange();
    }
    function value() {
      if (!item.plan) return '';
      return accepted && accepted.deadline>Date.now() ? accepted.text : null;
    }
    function build() {
      close();
      panel.hidden=false;
      const plan=item.plan || {people:'',offers:[{}]};
      const result=el('p','m3in-trip-result');
      function deadline() {
        const time=new Date(until.value).getTime();
        return time>Date.now() && plan.offers.every(o=>time<=new Date(o.depart+'T23:59:59').getTime()) ? time : null;
      }
      function refresh() {
        const summary=tripSummary(plan);
        result.textContent=summary?.text || 'Заполните условия обоих перелётов и все доплаты. Неизвестную сумму оставьте пустой.';
        confirm.disabled=changed() || !summary || !deadline();
      }
      function input(parent,model,name,label,type='text') {
        const wrap=el('label','',label);
        const control=el(type==='select'?'select':'input','');
        if (type==='select') {
          for (const [v,title] of [['','Уточнить'],['included','Включён туда и обратно'],['extra','Доплата по направлениям']]) {
            const option=el('option','',title);
            option.value=v;
            control.append(option);
          }
        } else {
          control.type=type==='money'?'text':type;
          control.maxLength=type==='money'?18:120;
          if (type==='money') control.inputMode='decimal';
          control.autocomplete='off';
        }
        control.dataset.trip=name;
        control.value=model[name]||'';
        wrap.append(control);
        parent.append(wrap);
        control.addEventListener('input',()=>{
          if (!active() || !panel.contains(control)) return;
          model[name]=control.value;
          item.plan=plan;
          if (name!=='until') until.value='';
          if (name==='bag') {
            model.outFee=model.inFee='';
            const fees=parent.querySelector('.m3in-fees');
            fees.hidden=control.value!=='extra';
            for (const fee of fees.querySelectorAll('input')) fee.value='';
          }
          refresh();
          onChange();
        });
        return control;
      }
      panel.append(el('small','','Суммы в рублях за всю группу. Один общий чемодан на оба перелёта. Сверьте данные с оператором.'));
      input(panel,plan,'people','Туристов').inputMode='numeric';
      plan.offers.forEach((offer,i)=>{
        const group=el('fieldset','');
        group.append(el('legend','','Вариант '+(i+1)));
        input(group,offer,'hotel','Отель и размещение');
        const dates=el('div','m3in-pair');
        group.append(dates);
        input(dates,offer,'depart','Туда','date');
        input(dates,offer,'back','Обратно','date');
        input(group,offer,'outbound','Рейс туда и маршрут');
        input(group,offer,'inbound','Обратный рейс и маршрут');
        input(group,offer,'base','Тур со всеми сборами, без доплаты за багаж','money');
        input(group,offer,'bag','Багаж','select');
        const fees=el('div','m3in-pair m3in-fees');
        fees.hidden=offer.bag!=='extra';
        input(fees,offer,'outFee','Туда, ₽','money');
        input(fees,offer,'inFee','Обратно, ₽','money');
        group.append(fees);
        panel.append(group);
      });
      const second=plan.offers.length===2;
      const resize=button('',second?'Убрать второй вариант':'Добавить второй вариант',event=>{
        if (!active() || !panel.contains(event.currentTarget) || event.detail>1) return;
        if (second) plan.offers.pop();
        else plan.offers.push({});
        item.plan=plan;
        build();
        onChange();
        panel.querySelector('fieldset:last-of-type').scrollIntoView({block:'start'});
      });
      panel.append(resize,result);
      until=input(panel,{},'until','Цены действуют до (местное время)','datetime-local');
      confirm=button('m3in-trip-apply','Сверил условия · добавить к ответу',event=>{
        if (!active() || !panel.contains(event.currentTarget) || changed()) return;
        const quote=tripSummary(plan), limit=deadline();
        if (!quote || !limit) return refresh();
        reviseQuote(item,quote);
        close();
        accepted={text:quote.text,deadline:limit};
        expire();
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
    return {toggle,panel,value,close,update(previewing) {
      toggle.hidden=previewing;
      toggle.setAttribute('aria-expanded',String(!panel.hidden));
      toggle.textContent=!panel.hidden?'Свернуть подборку':!item.plan?'Подборка':
        value()===null?'Проверить подборку':'Изменить подборку';
      if (changed() && confirm) confirm.disabled=true;
    }};
  }
  function addComposer({header,messages,questionIndex,earlierQuestions,ghost},footer) {
    const row=selected, key=draftKey(header);
    const question=messages[questionIndex];
    // A feed example is not an authenticated Ghost. Offer it only after
    // opening the same contact and reading that exact last incoming turn.
    const phrase=row.action==='reply' && question && question===messages.at(-1)
      && row.name===header.name && row.preview===question.text ? ideaFor(row)[2] : null;
    const dialog=el('dialog','m3in-compose');
    const recipient=(header.name||'Без имени')+' · '+channelLabel(header);
    dialog.setAttribute('aria-label','Черновик для '+recipient);
    const top=el('div','m3in-person');
    const bar=el('div','m3in-journey'), pick=el('select',''), label=el('input','');
    pick.setAttribute('aria-label','Поездка');
    label.setAttribute('aria-label','Название поездки');
    pick.autocomplete=label.autocomplete='off';
    label.maxLength=36;
    label.placeholder='Например, родители';
    label.hidden=true;
    const body=el('section','');
    let editor=null, changed=false, direct=false;
    const set=journeys.get(key) || {index:0,items:[{}]};
    // A completed preview belongs to the turn it answered. Keep no history
    // or Ghost in a draft. A matching ID never waives review on reopen.
    const lastReply=!question && messages.findLast(m=>m.author==='manager');
    const lastTurn=question?.id ?? lastReply?.id ?? -1;
    if (reviewedTurns.get(row)!==lastTurn) reviewedTurns.delete(row);
    for (const item of set.items) {
      if (item.previewedTurn!==lastTurn) delete item.previewedTurn;
    }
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
    function load() {
      const item=current();
      editor=composeJourney(item,row,body,set.items.length>1,phrase,lastTurn,finish,()=>direct,()=>active() && item===current());
      showLink();
      editor.sync(scopedGhost(),changed);
      editor.restore();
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
      load();
      dialog.scrollTop=0;
    });
    function finish() {
      if (!active()) return;
      editor.leave();
      if (!label.hidden) current().name=label.value.trim();
      endRename();
      dialog.close();
      dialog.remove();
      if (ideas && row.action==='review' && !hasDraft(row)) renderRows(undefined,true);
      else if (ideas && row.action==='reply' && row.latest) {
        const label=visible.get(row)?.querySelector('.m3in-action');
        if (label) {
          const [action,reason]=ideaFor(row);
          label.textContent=action;
          label.title=reason;
        }
      }
      layout?.resume();
    }
    top.append(el('strong','',recipient),button('','К диалогу',finish));
    bar.append(pick,label,rename);
    dialog.append(top);
    // The reader has already resolved the open question. A trailing service
    // event must not hide a manager reply or displace a newer customer turn.
    const latest=hasDraft(row) && lastReply;
    if (latest) {
      dialog.append(el('p','m3in-question','Менеджер уже ответил. Сверьте черновик с сообщением ниже.'),
        el('p','m3in-quote',latest.text || 'Сообщение без текста'));
    } else if (question) {
      const describe=m=>m.text || (m.attachment?'Вложение':'Сообщение без текста');
      if (earlierQuestions) {
        // Reuse only this read's sanitized turns. Keep the Ghost and trip
        // controls anchored to the last question, even with a trailing callback.
        const context=el('p','m3in-context',earlierQuestions.map(i=>describe(messages[i])).join('\n'));
        if (earlierQuestions.length>3) {
          const group=el('details','');
          group.append(el('summary','','Ещё сообщения туриста · '+earlierQuestions.length),context);
          dialog.append(group);
        } else dialog.append(context);
      }
      dialog.append(el('p','m3in-question',describe(question)));
      if (question.files) media.add(dialog,question,false);
    }
    dialog.append(bar,bind,body,el('small','','Без отправки. Черновик хранится только в этой вкладке, пока есть доступ.'));
    dialog.addEventListener('cancel',event=>{event.preventDefault();finish()});
    function offerContinuation() {
      const next=nextIdea(row,true);
      if (!next || changed || chat.querySelector('.m3in-continue')) return;
      const proceed=button('m3in-continue',next.label,event=>{
        if (event.detail>1 || dialog.open || changed || !chat.contains(proceed) ||
            !canAdvance(row,next)) return;
        // Only the explicit transition advances this pass. No task mutation.
        reviewedTurns.set(row,lastTurn);
        openRow(next.person,next.entry,next.resume,next.reply);
      });
      chat.append(proceed);
    }
    function openEditor(fromQueue=false) {
      if (closed || root.hidden || doc.hidden || rendered!==messages || row!==selected || dialog.open) return;
      // A colleague may have answered since the list was rendered. Leave
      // the fresh conversation open instead of proposing another reply.
      if (fromQueue && !question && !hasDraft(row)) {
        if (lastReply) {
          footer.querySelector('[role="status"]').textContent='Менеджер уже ответил';
          offerContinuation();
        }
        return;
      }
      chat.querySelector('.m3in-continue')?.remove();
      direct=fromQueue;
      journeys.set(key,set);
      choices();
      chat.append(dialog);
      dialog.showModal();
      layout?.pause();
      if (editor) editor.restore();
      else load();
    }
    const open=button('m3in-write','Черновик',()=>openEditor());
    open.setAttribute('aria-haspopup','dialog');
    footer.append(open);
    if (ideas && row.action==='task' && !question && !hasDraft(row)) offerContinuation();
    return {openEditor,sync(next,stale=false) {
      ghost=next;
      changed=changed || stale;
      showLink();
      editor?.sync(scopedGhost(),changed);
    },destroy() {
      editor?.destroy();
      if (dialog.open) dialog.close();
      label.value='';
      pick.replaceChildren();
      dialog.replaceChildren();
    }};
  }
  // Recreate all editing controls on an explicit trip change. Native undo
  // history, pending events and an untouched Ghost must not cross trips.
  function composeJourney(item,row,body,multiple,phrase,lastTurn,finish,fromQueue,isCurrent) {
    let suggestion=null, changed=false, review=!!item.draft, inserted=false;
    const field=el('textarea','');
    field.setAttribute('aria-label','Ответ туристу');
    field.placeholder='Напишите ответ…';
    field.autocomplete='off';
    field.spellcheck=false;
    field.rows=5;
    const note=el('p','m3in-warning'), idea=el('p','m3in-idea');
    const recheck=button('m3in-update','Обновить переписку',async event=>{
      if (!active() || recheck.hidden || event.detail>1 || busy || (connect && !doc.hasFocus())) return;
      // Ghost follow-ups are bounded and stop once a suggestion is ready.
      // A manager can also request a fresh read directly from a manual draft.
      finish();
      resumeDraft=hasDraft(row) ? draftKey(row) : null;
      if (await refreshSelected(false)) resumeEditorFor(row);
    });
    recheck.hidden=true;
    note.setAttribute('role','status');
    const receipt=el('p','m3in-trip-receipt');
    const confirmText=el('label','m3in-verify-text'), verified=el('input','');
    verified.type='checkbox';
    verified.autocomplete='off';
    confirmText.append(verified,'Сверил свой текст и вывод с новыми условиями');
    const preview=el('p','m3in-answer');
    preview.tabIndex=-1;
    preview.hidden=true;
    // Freeze the actual button and recipient when preview opens. Never advance
    // silently or retarget a click after a filter change, refresh or session loss.
    let candidate=null;
    const advance=button('m3in-next','',event=>{
      if (!active() || preview.hidden || advance.hidden || changed || event.detail>1 ||
          !canAdvance(row,candidate)) return;
      // Timers may be late after a background pause.
      if (inserted && !valid()) return sync(null);
      if (trip.value()===null) {
        delete item.previewedTurn;
        edit();
        update();
        return;
      }
      const {person,entry,resume,reply}=candidate;
      finish();
      openRow(person,entry,resume,reply);
    });
    advance.hidden=true;
    function proposeNext() {
      if (!hasDraft(row) && !(inserted && valid())) return;
      candidate=nextIdea(row,fromQueue());
      if (!candidate) return;
      advance.textContent=candidate.label;
      advance.hidden=false;
    }
    const active=()=>isCurrent() && body.contains(field);
    const valid=()=>!changed && suggestion && suggestion.expiresAt>Date.now();
    function remember() {
      const draft=item.draft;
      if (draft) {
        draft.start=field.selectionStart;
        draft.end=field.selectionEnd;
        draft.direction=field.selectionDirection;
      }
    }
    function resume() {
      const draft=item.draft;
      field.focus();
      if (draft) field.setSelectionRange(draft.start,draft.end,draft.direction);
    }
    function edit() {
      candidate=null;
      advance.hidden=true;
      advance.textContent='';
      preview.textContent='';
      preview.hidden=true;
      field.hidden=false;
    }
    // Progress belongs to the trip, even before the first typed word.
    // Never persist the accepted quote or Ghost as proof of a preview.
    function edited() {
      reviewedTurns.delete(row);
      delete item.previewedTurn;
      item.basedOn=rendered.at(-1)?.id ?? 0;
    }
    const trip=tripEditor(item,active,()=>changed,(changedPlan=true)=>{
      if (changedPlan) edited();
      verified.checked=false;
      edit();
      review=!!field.value;
      update();
    });
    const needsReview=()=>!!item.revision && !!field.value.trim();
    const offerMismatch=()=>mismatchedOffer(field.value,item.confirmed?.facts);
    const locate=button('m3in-locate-price','Выделить сумму',event=>{
      if (!active() || locate.hidden || !preview.hidden || changed || !trip.panel.hidden || event.detail>1) return;
      if (!trip.value() || (inserted && !valid())) return update();
      const mismatch=offerMismatch();
      if (!mismatch) return update();
      field.focus();
      field.setSelectionRange(mismatch.start,mismatch.end);
      remember();
    });
    function conflict(mismatch) {
      if (mismatch) return mismatch.message;
      if (oldTotal(field.value,item.revision?.retired)) return 'В тексте прежняя сумма. Исправьте её или уберите.';
      if (conflictsWithTotals(field.value,item.confirmed?.facts)) return 'В тексте другое сравнение цен. Исправьте вывод или уберите его.';
      return '';
    }
    function update() {
      const quote=trip.value();
      trip.update(!preview.hidden);
      receipt.hidden=!quote || !preview.hidden;
      const summary=receipt.hidden?'':quote;
      if (receipt.textContent!==summary) receipt.textContent=summary;
      const available=preview.hidden && valid() && !field.value;
      const showExample=example && !changed && !suggestion && preview.hidden && !field.value;
      insert.hidden=!available;
      if (example) example.hidden=!showExample;
      // A restored manual reply may need a new answer. Show the verified
      // suggestion for comparison, never make the existing text replaceable.
      const compare=review && preview.hidden && valid() && field.value && !inserted &&
        !item.plan && !item.revision && suggestion.text!==field.value;
      idea.hidden=!available && !showExample && !compare;
      idea.textContent=compare?'Ghost · '+suggestion.text:available?suggestion.text:showExample?phrase:'';
      if (available) field.setAttribute('aria-keyshortcuts','Tab ArrowRight');
      else field.removeAttribute('aria-keyshortcuts');
      const ready=preview.hidden && !changed && quote!==null && trip.panel.hidden;
      const revised=ready && item.revision;
      const mismatch=ready && quote && offerMismatch();
      locate.hidden=!mismatch;
      const warningText=ready && conflict(mismatch);
      confirmText.hidden=!ready || !(needsReview() || warningText);
      verified.disabled=confirmText.hidden || !!warningText;
      only.hidden=confirmText.hidden || !quote;
      const warning=!preview.hidden?'':changed?'Диалог изменился. Обновите переписку перед сверкой.':
        quote===null?'Подборка требует сверки. Подтвердите условия и срок действия цен.':
        warningText?[revised?.message,warningText].filter(Boolean).join('\n'):
        revised?revised.message+(needsReview()?'\nСверьте суммы и выводы в своём тексте.':''):
        quote && field.value?'Сверьте суммы и выводы в своём тексте с подборкой.':
        review?'Сверьте ответ с последней репликой, условиями и полной ценой.':'';
      if (note.textContent!==warning) note.textContent=warning;
      note.hidden=!warning;
      recheck.hidden=!changed && (!(item.draft || item.plan) || !trip.panel.hidden);
      const action=changed?'Обновить переписку':'Проверить новые сообщения';
      if (recheck.textContent!==action) recheck.textContent=action;
      check.disabled=changed || !trip.panel.hidden || quote===null || (!quote && !field.value.trim()) ||
        !!warningText || (preview.hidden && needsReview() && !verified.checked);
      check.textContent=!preview.hidden?'К правке':quote && field.value?'Сверил текст · посмотреть':review?'Сверил · посмотреть':'Предпросмотр';
      visible.get(row)?.classList.toggle('m3in-has-draft',hasDraft(row));
    }
    const example=phrase && !multiple ? button('','Вставить фразу',event=>{
      if (!active() || example.hidden || changed || suggestion || !preview.hidden || field.value || event.detail>1) return;
      field.value=phrase;
      field.setSelectionRange(phrase.length,phrase.length);
      field.dispatchEvent(new Event('input'));
      field.focus();
    }) : null;
    // Touch can dispatch click to a replacement button after a trip switch.
    // Keyboard and assistive activation do not need a pointer gesture.
    let pressed=false;
    const insert=button('','Вставить Ghost',event=>{
      const retargeted=event.detail>0 && !pressed;
      pressed=false;
      if (retargeted || !active() || !preview.hidden || field.value) return;
      if (!valid()) return update();
      verified.checked=false;
      field.value=suggestion.text;
      inserted=true;
      if (multiple) review=true;
      update();
      field.focus();
      field.setSelectionRange(field.value.length,field.value.length);
    });
    insert.addEventListener('pointerdown',()=>{pressed=true});
    insert.addEventListener('pointercancel',()=>{pressed=false});
    // Candidate navigation belongs to the IME even on unflagged keydowns.
    let composing=false;
    field.addEventListener('compositionstart',()=>{composing=true;});
    field.addEventListener('compositionend',()=>{composing=false;});
    field.addEventListener('blur',()=>{composing=false;});
    // Keyboard and touch use the same current-trip and expiry checks.
    field.addEventListener('keydown',event=>{
      if (event.defaultPrevented || composing || event.isComposing || event.keyCode===229 ||
          event.repeat || event.shiftKey ||
          event.ctrlKey || event.altKey || event.metaKey ||
          (event.key!=='Tab' && event.key!=='ArrowRight')) return;
      if (!active() || field.hidden || field.value || insert.hidden || !valid()) return;
      event.preventDefault();
      insert.click();
    });
    verified.addEventListener('change',()=>{if (active()) update()});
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
        if (conflict(quote && offerMismatch()) || (needsReview() && !verified.checked)) return update();
        remember();
        preview.textContent=[field.value,quote].filter(Boolean).join('\n\n');
        preview.hidden=false;
        field.hidden=true;
        if (item.draft || item.plan) {
          item.previewedTurn=lastTurn;
          item.basedOn=rendered.at(-1)?.id ?? 0;
        } else if (inserted && ideas && canReply(row)) reviewedTurns.set(row,lastTurn);
        proposeNext();
      } else {
        edit();
        resume();
      }
      update();
    });
    function leave() {
      verified.checked=false;
      remember();
      trip.close();
      edit();
      note.textContent=receipt.textContent=idea.textContent=field.value='';
    }
    body.append(idea,insert,...(example?[example]:[]),trip.toggle,trip.panel,receipt,note,field,locate,confirmText,only,preview,check,recheck,advance);
    field.addEventListener('input',()=>{
      if (!active() || field.hidden) return;
      verified.checked=false;
      edited();
      if (inserted && field.value===suggestion?.text) {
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
    });
    function restore() {
      field.value=item.draft?.text ?? (inserted && valid()?suggestion.text:'');
      update();
      resume();
    }
    function sync(next,stale=false) {
      if (next!==suggestion) pressed=false;
      suggestion=next;
      changed=stale;
      if (stale) {
        verified.checked=false;
        delete item.previewedTurn;
        trip.close();
      }
      if (stale || (inserted && !valid())) {
        reviewedTurns.delete(row);
        if (!item.draft) field.value='';
        inserted=false;
        review=!!item.draft;
        edit();
      }
      if (active()) {
        update();
        // A late suggestion adds height above the caret on short screens.
        if (next && !idea.hidden && doc.activeElement===field) field.scrollIntoView({block:'nearest'});
      }
    }
    return {sync,restore,leave,destroy() {
      if (active()) leave();
      else { if (field.value) remember(); trip.close() }
      suggestion=null;
      note.textContent='';
      field.value=preview.textContent=receipt.textContent=idea.textContent='';
      body.replaceChildren();
    }};
  }
  // Keep the only copy of each loaded file in this transcript. A thumbnail
  // and its viewer share one request. Off-screen photos release their bytes.
  function conversationMedia(view) {
    const labels={image:'Фото',video:'Видео',audio:'Аудио',file:'Документ'};
    const files=new Map(), targets=new Map(), waiting=new Set();
    let stopped=false, opened=null, loading=0, observer;
    const active=()=>!stopped && !closed && !root.hidden && !doc.hidden && rendered===view.messages &&
      selected?.id===view.header.id && (!connect || doc.hasFocus());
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
      } catch {
        if (active() && opened?.dialog===dialog) body.textContent='Не удалось открыть вложение. Обновите диалог и попробуйте ещё раз.';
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
  function clearChat() {
    media?.destroy();
    media=null;
    closeSwitcher();
    if (layout) page.cancelAnimationFrame(layout.frame);
    layout=null;
    composer?.destroy();
    composer=null;
    jumpState?.observer.disconnect();
    jumpState=null;
    clearMark();
    rendered=ghost=null;
    chat.replaceChildren();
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
    const target=visible.get(selected) || close;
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
    dialog.append(header,el('small','',channelLabel(row)),body);
    const actions=el('footer','m3in-person');
    if (row.reason && row.priority!=='recent') actions.append(el('small','',row.reason));
    actions.append(button('m3in-enter',selected===row?'К диалогу':'Открыть диалог',()=>{
      if (sheet?.dialog!==dialog || closed || busy || root.hidden || doc.hidden ||
          visible.get(row)!==item || !list.contains(item) || (connect && !doc.hasFocus())) return;
      dismissPreview();
      // A return to an open chat must not refresh it or reset its reading position.
      if (selected===row) {
        if (switcher) return closeSwitcher(true);
        (chat.querySelector('.m3in-history') || chat).focus({preventScroll:true});
        return;
      }
      openRow(row,item);
      if (selected===row) chat.focus({preventScroll:true});
    }));
    dialog.append(actions);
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
    sheet={dialog,opener,observer};
    shell.append(dialog);
    dialog.showModal();
    layout();
    observer.observe(body);
  }
  function bindPreview(row,item) {
    const entry=el('div','m3in-entry');
    const more=button('m3in-more','···',()=>previewRow(row,item,more));
    more.setAttribute('aria-label','Быстрый просмотр — '+(row.name||'Без имени'));
    more.setAttribute('aria-haspopup','dialog');
    entry.append(item,more);
    if (ideas && canReply(row)) {
      entry.classList.add('m3in-can-reply');
      entry.append(replyButton(row,item));
    }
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
    queuedOpen=null;
    dismissPreview();
    pendingQuery='';
    channelFilter.hidden=true;
    searchText.clear();
    duplicates.clear();
    visible.clear();
    lastFilter=previousFilter=missedPosition=null;
    rows=[];
    list.replaceChildren();
  }
  function wipe(paused=false) {
    if (!paused) {
      journeys.clear();
      decisions.clear();
      resumeDraft=null;
    }
    clearChat();
    clearRows();
    selectedChannel=channelFilter.value='';
    selected=anchor=null;
    more=false;
    search.value='';
    notice.textContent='';
    shell.classList.remove('m3in-open');
  }
  function openRow(row,item,resumeEditor=false,direct=false) {
    if (closed || sheet || root.hidden || doc.hidden || visible.get(row)!==item || !list.contains(item)) return;
    if (direct && (busy || !ideas || !canReply(row) ||
        (selected===row && !rendered))) return;
    // A tap during return is an intent only. Never pass an old row to the reader.
    if (busy) {
      queuedOpen={key:draftKey(row)};
      notice.textContent='Открываем диалог…';
      return;
    }
    visible.get(selected)?.setAttribute('aria-pressed','false');
    selected=row;
    const query=search.value.trim();
    pendingQuery=query && !composingList() && normalize(query)===lastFilter.query
      && !searchText.get(row).name.includes(lastFilter.query) ? query : '';
    item.setAttribute('aria-pressed','true');
    resumeDraft=resumeEditor || direct ? draftKey(row) : null;
    const read=reader.open(row);
    if (resumeEditor || direct) read.then(ok=>{
      if (!ok || (direct && (resumeDraft!==draftKey(row) || !ideas || visible.get(row)!==item))) return;
      resumeEditorFor(row,direct);
    });
  }
  function resumeEditorFor(row,direct=false) {
    if (selected!==row) return;
    resumeDraft=null;
    if (!closed && !root.hidden && !doc.hidden && doc.hasFocus() &&
        !switcher && !sheet && !doc.querySelector('.m3-menu[open]')) composer?.openEditor(direct);
  }
  // The admitted inbox supplies order and direction. Never predict a reply
  // from an outgoing message, a task title or a callback label.
  const dueClock=new Intl.DateTimeFormat('ru-RU',{
    day:'numeric',month:'short',hour:'2-digit',minute:'2-digit',timeZone:'Europe/Moscow'});
  function ideaFor(row) {
    if (row.action==='review' && hasDraft(row)) return ['Сверить черновик','Проверьте последнюю реплику'];
    if (row.action==='task') {
      if (row.due===undefined) return ['Проверить задачу','Наступил срок'];
      const time=dueClock.format(row.due)+' мск';
      return [(canReply(row)?'Задача и ответ':'Задача')+' · '+time,'Наступил срок задачи'];
    }
    if (row.action==='assign') return ['Найти ответственного','Диалог без менеджера'];
    if (row.action!=='reply') return ['Посмотреть переписку','Последняя активность'];
    if (selectionOnly(row)) {
      if (newerReply(row)) return [row.question?'Новая реакция · сверить подборку':'Новая реплика · сверить подборку','Проверьте условия по последнему сообщению'];
      if (interrupted(row)) return ['Продолжить подборку','Сверьте условия и срок действия цен'];
    }
    if (newerReply(row)) return row.question
      ? ['Новая реакция · сверить ответ','После вашей правки турист нажал кнопку']
      : ['Новая реплика · сверить ответ','Турист написал после вашей правки'];
    // A later reaction may change the intent. Keep both turns visible and
    // wait for the fresh conversation before offering a reply.
    if (row.question) return ['Подготовить ответ','После вопроса турист нажал кнопку'];
    const text=normalize(row.preview);
    if (/(?:перезвоните|позвоните|можно мне перезвонить|давайте созвонимся)/u.test(text)
        && !/(?:^|[^\p{L}])(?:не |без |уже |в \d|после \d)/u.test(text)) {
      return ['Договориться о звонке','Входящее сообщение','Когда вам удобно поговорить?'];
    }
    if (/(?:подберите|помогите подобрать|посоветуйте отель)/u.test(text)) {
      return ['Уточнить пожелания','Запрос на подбор','Что для вас важнее всего при выборе отеля?'];
    }
    return ['Подготовить ответ','Написал турист'];
  }
  function replyButton(row,item) {
    const reply=button('m3in-reply','К ответу',event=>{
      if (event.detail>1 || !ideas || busy || sheet || !canUseList() || !shell.contains(reply)
          || (connect && !doc.hasFocus()) || chat.querySelector('.m3in-compose[open]')) return;
      openRow(row,item,false,true);
    });
    reply.setAttribute('aria-label','К ответу · '+(row.name || 'Без имени')+' · '+channelLabel(row));
    reply.setAttribute('aria-haspopup','dialog');
    return reply;
  }
  // Private to this admitted tab and this question. Never snooze a task,
  // an unassigned contact, or a later question from the same person.
  const decisions=new Map();
  let wake;
  const optional=row=>row.action==='reply' && !row.due && !['task_due','unassigned'].includes(row.priority);
  function ideaActions(parent,row,item) {
    if (!ideas || !optional(row)) return;
    const controls=el('div','m3in-decide');
    function decide(event,minutes) {
      if (event.detail>1 || !ideas || closed || busy || root.hidden || doc.hidden ||
          !controls.isConnected || visible.get(row)!==item || !list.contains(item) ||
          (connect && !doc.hasFocus())) return;
      decisions.set(draftKey(row),{latest:row.latest,until:minutes ? Date.now()+minutes*60000 : Infinity});
      postponed.open=true;
      renderRows(undefined,true);
    }
    controls.append(button('m3in-delay','Отложить на 15 мин',event=>decide(event,15)),
      button('m3in-dismiss','Убрать идею',event=>decide(event,0)));
    parent.append(controls);
  }
  function resetDecisionsView() {
    page.clearTimeout(wake);
    postponed.replaceChildren();
    postponed.hidden=true;
  }
  function renderDecisions() {
    resetDecisionsView();
    if (!decisions.size) return;
    const current=new Map(rows.map(row=>[draftKey(row),row]));
    const now=Date.now();
    let first=Infinity;
    const summary=el('summary','');
    const entries=el('div','m3in-held');
    for (const [key,decision] of decisions) {
      const row=current.get(key);
      if (!row || !optional(row) || decision.latest!==row.latest || decision.until<=now) {
        decisions.delete(key);
        continue;
      }
      if (!ideas) continue;
      first=Math.min(first,decision.until);
      const entry=el('div','m3in-person');
      const when=decision.until===Infinity?'Убрано':'До '+new Date(decision.until)
        .toLocaleTimeString('ru-RU',{hour:'2-digit',minute:'2-digit'});
      entry.append(el('span','',when+' · '+(row.name || 'Без имени')+' · '+channelLabel(row)),
        button('m3in-undo','Вернуть',event=>{
          if (!ideas || closed || busy || root.hidden || doc.hidden || event.detail>1 ||
              !postponed.contains(entry) || decisions.get(key)!==decision || (connect && !doc.hasFocus())) return;
          decisions.delete(key);
          renderRows(undefined,true);
          visible.get(row)?.focus({preventScroll:true});
        }));
      entries.append(entry);
    }
    if (!ideas || !decisions.size) return;
    summary.textContent='Отложенные и убранные ('+decisions.size+')';
    postponed.append(summary,entries);
    postponed.hidden=false;
    if (Number.isFinite(first)) wake=page.setTimeout(function returnDue(){
      if (closed || !ideas || root.hidden || doc.hidden || !rows.length) return;
      if (sheet || hold || busy || chat.querySelector('dialog[open]')) {
        wake=page.setTimeout(returnDue,1000);
        return;
      }
      renderRows(undefined,true);
    },Math.max(0,first-Date.now()));
  }
  function showFirstIdea() {
    if (selected || busy) return;
    if (!ideas || !rows[0]?.action) { chat.querySelector('.m3in-first')?.remove(); return }
    chat.replaceChildren();
    const [row,item]=visible.entries().next().value || [];
    if (!row) return;
    const [action,reason,phrase]=ideaFor(row);
    const card=el('section','m3in-first');
    card.append(portrait(row),el('small','',reason+' · '+channelLabel(row)),el('h2','',row.name || 'Без имени'),
      el('p','m3in-quote',row.question || row.preview || 'Нет текста'),el('h3','',action));
    if (row.question) card.append(el('p','m3in-preview',row.preview));
    if (phrase) card.append(el('p','m3in-sample',phrase));
    const open=button('m3in-primary',row.action==='review'?action:'Открыть переписку',event=>{
      if (event.detail>1 || !chat.contains(card) || selected || busy || visible.get(row)!==item ||
          (connect && !doc.hasFocus())) return;
      openRow(row,item,row.action==='review');
    });
    if (canReply(row)) card.append(replyButton(row,item));
    card.append(open);
    ideaActions(card,row,item);
    chat.append(card);
  }
  function createRow(row) {
    const item=button('m3in-row','',event=>{
      if (closed || sheet || !canUseList() || root.hidden || doc.hidden || !list.contains(item) ||
          !rows.includes(row) || (connect && !doc.hasFocus())) return;
      // A filter can recreate the button during a read. Track the admitted row,
      // and ignore the second click even if the first response was immediate.
      if (selected===row) {
        if (switcher) return closeSwitcher(true);
        if (rendered!==null && event.detail<=1) refreshSelected(false);
        return;
      }
      openRow(row,item,ideas && row.action==='review' && hasDraft(row));
    });
    item.setAttribute('aria-pressed',String(row===selected));
    const heading=el('span','m3in-person');
    if (row.action) heading.append(portrait(row));
    heading.append(el('strong','',row.name||'Без имени'),el('small','',channelLabel(row)));
    item.append(heading);
    if (ideas && row.action) {
      const [action,reason,phrase]=ideaFor(row);
      item.dataset.action=row.action;
      const label=el('span','m3in-action',action);
      label.title=reason;
      item.append(label);
      if (row.question) item.append(el('span','m3in-sample',row.question));
      if (phrase) item.append(el('span','m3in-sample',phrase));
    }
    item.append(el('span','m3in-preview',row.preview||'Нет текста'));
    item.classList.toggle('m3in-has-draft',hasDraft(row));
    bindPreview(row,item);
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
    if (ideas && row.question) {
      fields.question??=normalize(row.question);
      if (fields.question.includes(q)) return true;
    }
    fields.preview??=normalize(row.preview);
    const hit=fields.preview.indexOf(q);
    if (hit<0) return false;
    // Short prefixes already fit most rows. Leave them and name matches intact.
    if (hit>=20) excerpts.set(row,previewExcerpt(row.preview,fields,hit));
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
  // A filter change during composition must use the last committed query.
  function renderRows(q=lastFilter?.query ?? '',restore=false) {
    if (closed || search.disabled) return;
    chat.querySelector('.m3in-continue')?.remove();
    pendingQuery='';
    dismissPreview();
    list.querySelector('.m3in-return')?.classList.remove('m3in-return');
    const prior=lastFilter;
    lastFilter=filterRows(q,restore);
    // An outgoing turn needs no reply. Keep a local draft for review only.
    // Stable sort preserves server order within each kind of action.
    // Reconsider changed drafts before untouched requests, without
    // displacing due tasks or fetching any extra conversations.
    const rank={task:0,reply:2,assign:3};
    const priority=row=>row.action==='reply' && newerReply(row) ? 1 : rank[row.action]??4;
    renderDecisions();
    const matches=ideas ? lastFilter.found.filter(row=>!decisions.has(draftKey(row)) && (row.action!=='review' || hasDraft(row)))
      .sort((a,b)=>priority(a)-priority(b)) : lastFilter.found;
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
    let cursor=list.firstChild;
    for (const item of next.values()) {
      const entry=item.parentElement;
      if (entry===cursor) cursor=cursor.nextSibling;
      else list.insertBefore(entry,cursor);
    }
    visible=next;
    if (!queuedOpen) showFirstIdea();
    notice.textContent=(!matches.length ? (selectedChannel || q?'Ничего не найдено. ':ideas && rows.length?'В загруженных диалогах пока нет идей. ':'Нет открытых диалогов. ') : '')+
      (more?'Загружены первые '+rows.length+' диалогов.':'');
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
        notice.textContent=(filtered?'Диалог больше не подходит под фильтр. ':'Диалога больше нет в этом списке. ')+notice.textContent;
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
  function updateGhost(suggestion,history) {
    if (!layout?.paused) layout?.finish();
    composer?.sync(suggestion);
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
  // All refresh controls preserve the current reading position.
  async function refreshSelected(focusHistory) {
    layout?.finish();
    pendingQuery='';
    const row=selected;
    // A null search origin means the reader was at the end. Only undefined
    // means the search is closed and the current position is authoritative.
    const position=jumpState.searchOrigin===undefined
      ?readingPosition(chat.querySelector('.m3in-history')):jumpState.searchOrigin;
    if (!await reader.open(row) || closed || row!==selected || !rendered) return;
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
    return true;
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
      if (view.changed) {
        media?.destroy();
        chat.querySelector('.m3in-continue')?.remove();
        composer?.sync(null,true);
        chat.querySelector('[role="status"]').textContent='Диалог изменился';
        return;
      }
      updateGhost(view.ghost,chat.querySelector('.m3in-history'));
      return;
    }
    // Replacing the loading panel removes its focused back button.
    const backFocused=doc.activeElement===chat.querySelector('.m3in-back');
    const chatFocused=doc.activeElement===chat;
    clearChat();
    rendered=view.messages;
    media=conversationMedia(view);
    // The current contact name can be newer than the list projection.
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
    if (!view.messages.length) history.append(el('p','m3in-info','Пока нет сообщений'));
    const earlier=[];
    const defer=view.messages.length>64 && page.CSS?.supports('content-visibility','auto');
    let lastMinute, clockText;
    for (const message of view.messages) {
      const bubble=el('article','m3in-bubble '+(message.author==='manager'?'m3in-out':''));
      const label=el('small','',sender[message.author]);
      if (message.callback) label.textContent+=' · Кнопка';
      const time=parseMessageTime(message.createdAt);
      if (time!==null) {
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
        stamp.dateTime=message.createdAt;
        label.append(' · ',stamp);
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
    if (view.messages.length) addMessageSearch(head,history,view.hasEarlier);
    chat.append(head,history);
    if (view.ghost) updateGhost(view.ghost,history);
    const footer=el('footer','m3in-info m3in-footer');
    const status=el('span','','Только просмотр');
    status.setAttribute('role','status');
    const refresh=button('m3in-recheck','Обновить',refreshChat);
    refresh.setAttribute('aria-label','Обновить диалог');
    footer.append(status);
    jumpState=addHistoryJump(history,footer);
    footer.append(refresh);
    chat.append(footer);
    composer=addComposer(view,footer);
    if (earlier.length) layOutEarlier(history,earlier);
    history.scrollTop=history.scrollHeight;
    jumpState.update();
    // A cached MediaQueryList can still report the old viewport in WebKit
    // when the read finishes just after a rotation. Follow actual layout.
    if ((chatFocused || (side.getClientRects().length===0
        && (doc.activeElement===doc.body || doc.activeElement===visible.get(selected))))
        && !doc.querySelector('.m3-menu[open]')) {
      (backFocused?back:name).focus({preventScroll:true});
    }
  }
  // A pause destroys the DOM, row capabilities, Ghost and confirmed offers.
  // Keep only manager work in this tab, never a transcript or reusable grant.
  let recovery=null, resumeDraft=null;
  function present(view,returningFrom) {
    if (closed) return;
    busy=view.state==='loading-inbox';
    // Native disabled drops keyboard focus on the next frame. loadList
    // already refuses every activation while busy, including synthetic clicks.
    if (busy && doc.activeElement===reload) {
      reload.setAttribute('aria-disabled','true');
    } else {
      reload.removeAttribute('aria-disabled');
      reload.disabled=busy;
    }
    search.disabled=busy && !returningFrom;
    if (view.state==='conversation') return showChat(view);
    const paused=connect && view.state==='cleared' && !root.hidden &&
      (!recovery || recovery==='paused');
    if (paused && selected && rendered) {
      resumeDraft=hasDraft(selected) && chat.querySelector('.m3in-compose[open]') ? draftKey(selected) : null;
    }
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
        visible.get(returningFrom)?.setAttribute('aria-pressed','false');
        notice.textContent='Обновляем диалоги…';
        return;
      }
      clearRows();
      notice.textContent='Загружаем диалоги…';
    } else if (view.state==='inbox') {
      const requested=queuedOpen;
      const resumeKey=resumeDraft;
      resumeDraft=null;
      const query=composingList() ? lastFilter?.query ?? '' : normalize(search.value);
      if (rows.length) clearRows();
      rows=view.rows;
      for (const [key,decision] of decisions) if (!decision.latest) decisions.delete(key);
      const seen=new Map();
      for (const row of rows) {
        const key=labelKey(row);
        if (seen.has(key)) {
          duplicates.add(seen.get(key));
          duplicates.add(row.id);
        } else seen.set(key,row.id);
      }
      const admitted=new Set(rows.map(draftKey));
      for (const key of journeys.keys()) if (!admitted.has(key)) journeys.delete(key);
      // Keep a missing channel selected until the user explicitly clears it.
      channelFilter.value=selectedChannel;
      channelFilter.hidden=!selectedChannel && !rows.some(row=>row.channel!==rows[0].channel);
      more=view.hasMore;
      if (requested) anchor=null;
      renderRows(query,true);
      if (requested) {
        const row=rows.find(candidate=>draftKey(candidate)===requested.key);
        const item=visible.get(row);
        if (item && !requested.preview) return openRow(row,item,ideas && row.action==='review' && hasDraft(row));
        if (item) previewRow(row,item,requested.more?item.nextElementSibling:item);
        else notice.textContent='Диалога больше нет в этом списке. '+notice.textContent;
      }
      if (resumeKey && !requested) {
        // A new list and a new detail must both admit this exact recipient.
        // Do not open a neighbour if the row left the queue while away.
        const row=rows.find(candidate=>draftKey(candidate)===resumeKey);
        const item=visible.get(row);
        if (item && hasDraft(row) && doc.hasFocus() && !doc.hidden) {
          openRow(row,item,true);
          return;
        }
      }
      if (!chat.firstChild) chat.append(el('p','m3in-empty',rows[0]?.action?'Выберите идею':'Выберите диалог для просмотра'));
    } else {
      wipe(paused);
      search.disabled=true;
      if (view.state==='unavailable') recovery='unavailable';
      else if (paused) recovery='paused';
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
    reader=createManager3Reader({...source,present});
    unbind=bindManager3Lifetime(reader,sessionEvents,page);
    loadList();
  }
  function admitWhenActive(event) {
    if (event?.type==='pointerup' && reader && reload.contains(event.target)) return;
    if (closed || root.hidden || doc.hidden || !doc.hasFocus()) return;
    if (reader) {
      // The first foreground event consumes the pause synchronously in
      // loading-inbox. Reuse the original binding, never the previous rows.
      if (recovery==='paused') loadList();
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
    if (recovery==='unavailable' || recovery==='offline') return;
    recovery='offline';
    reader.clear();
  }
  function onVisibility() {
    if (!reader && doc.hidden) pause();
    else if (!doc.hidden) admitWhenActive();
  }
  function loadList(returningFrom) {
    if (closed || busy || !reader || root.hidden || doc.hidden || (connect && !doc.hasFocus())) return;
    // An explicit list refresh supersedes a pending editor recheck. On a
    // foreground return the paused selection has already been cleared.
    if (selected || returningFrom) resumeDraft=null;
    anchor=selected?.id??null;
    selected=null;
    return reader.list('all',returningFrom);
  }
  // Navigate the filtered DOM in server order. Only native button activation opens a chat.
  function cancelOpen() {
    resumeDraft=null;
    if (!busy || search.disabled) return;
    queuedOpen=null;
    anchor=null;
    notice.textContent='Обновляем диалоги…';
  }
  search.addEventListener('compositionstart',cancelOpen);
  search.addEventListener('input',cancelOpen);
  const composingList=bindSearch(search,searchRows);
  search.setAttribute('aria-keyshortcuts','ArrowDown');
  shell.addEventListener('keydown',event=>{
    if (closed || root.hidden || doc.hidden || event.defaultPrevented
        || event.isComposing || event.keyCode===229 || event.altKey || event.ctrlKey
        || event.metaKey || event.shiftKey || event.target!==doc.activeElement) return;
    const current=event.target;
    // A held Enter can outlive a fast read or follow focus back to the search opener.
    // Keep native repeat for moving between matches in the search field.
    if (event.key==='Enter' && event.repeat &&
        (sheet || switcher || current===reload || list.contains(current) || current.classList.contains('m3in-switch')
          || current.classList.contains('m3in-find-open')
          || current.classList.contains('m3in-ghost-toggle'))) {
      event.preventDefault();
      return;
    }
    // Reload remains available after a failed list read, even when search is disabled.
    if (search.disabled) return;
    let target;
    if (current===search) {
      if (composingList()) return;
      if (event.key==='ArrowDown') target=list.firstElementChild?.firstElementChild;
    } else if (list.contains(current)) {
      const control=entry=>current.classList.contains('m3in-more') ? entry?.querySelector('.m3in-more')
        :current.classList.contains('m3in-reply') && entry?.querySelector('.m3in-reply') || entry?.firstElementChild;
      switch (event.key) {
        case 'ArrowDown': target=control(current.parentElement.nextElementSibling); break;
        case 'ArrowUp': target=control(current.parentElement.previousElementSibling) || search; break;
        case 'Home': target=control(list.firstElementChild); break;
        case 'End': target=control(list.lastElementChild); break;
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
    if (root.hidden || records.some(change=>change.oldValue===null)) {
      journeys.clear();
      decisions.clear();
      resumeDraft=null;
      reader?.clear();
    }
    if (root.hidden) return;
    if (reader) loadList();
    else if (connect) admitWhenActive();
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
      // The independent navigation asset may still be loading.
      doc.body.dataset.view=target.dataset.view;
      for (const button of nav.querySelectorAll('button[data-view]')) {
        if (button===target) button.setAttribute('aria-current','page');
        else button.removeAttribute('aria-current');
      }
      const next=target.dataset.view==='ideas';
      if (next!==ideas) {
        ideas=next;
        title.textContent=ideas?'Очередь':'Диалоги';
        cancelOpen();
        cancelHold();
        visible.clear();
        list.replaceChildren();
        missedPosition=null;
        // The extra question is searchable only where it is visible.
        renderRows(lastFilter?.query ?? '',true);
      }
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
      const target=side.contains(active)?active:visible.get(selected) || search;
      target.focus({preventScroll:true});
      target.scrollIntoView({block:'nearest'});
    },{signal:lifetime.signal});
    stopWatch=watchManagerSession(page,revoke);
    sessionEvents.addEventListener('change',revoke);
    page.addEventListener('pagehide',revoke);
    if (connect) {
      page.addEventListener('focus',admitWhenActive);
      page.addEventListener('pageshow',admitWhenActive);
      // A mobile browser may deliver its last visibility event before it
      // reports document focus. A tap still requires a visible, focused tab.
      doc.addEventListener('pointerup',admitWhenActive);
      page.addEventListener('blur',pause);
      page.addEventListener('offline',onDisconnect);
      doc.addEventListener('visibilitychange',onVisibility);
      reload.disabled=search.disabled=true;
      notice.textContent='Просмотр приостановлен.';
      admitWhenActive();
    } else {
      start({currentSession,readInbox,readConversation,readAttachment});
    }
  } catch {
    revoke();
  }
  return revoke;
}
