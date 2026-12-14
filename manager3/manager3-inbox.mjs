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
export function mountManager3Inbox(root, {currentSession,readInbox,readConversation,sessionEvents,connect}) {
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
  const bar=el('header','m3in-bar'), title=el('h1','','Диалоги');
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
  side.append(bar,search,notice,list);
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
  let composer=null;
  // A working quote is separate from the editable answer. Never use a price
  // parsed from chat, Ghost or the other offer. Each fee covers the whole party for one leg.
  const unfinished=item=>item.draft || item.plan || item.previous;
  const hasDraft=row=>journeys.get(draftKey(row))?.items.some(unfinished) || false;
  function kopecks(raw) {
    const match=/^([0-9]{1,9}|[0-9]{1,3}(?:[ \u00a0\u202f][0-9]{3}){1,2})(?:[.,]([0-9]{1,2}))?$/.exec(raw?.trim());
    return match ? Number(match[1].replace(/\s/g,''))*100+Number((match[2]||'').padEnd(2,'0')) : null;
  }
  const rubles=n=>Math.floor(n/100).toLocaleString('ru-RU')+(n%100?','+String(n%100).padStart(2,'0'):'')+' ₽';
  const dateLabel=date=>date.split('-').reverse().join('.');
  function comparison(facts) {
    const [a,b]=facts, delta=a.total-b.total;
    const dates=a.depart!==b.depart || a.back!==b.back?'Даты различаются. ':'';
    return dates+(delta?'Вариант '+(delta<0?1:2)+' дешевле на '+rubles(Math.abs(delta))+' за всех.':'Итоги за всех равны.');
  }
  // A manager-only view of the two verified offers. Never reconstruct an
  // excluded offer from the form or append this comparison to the answer.
  function showDifferences(table,facts) {
    const [a,b]=facts;
    table.append(el('caption','',comparison(facts)));
    const columns=el('tr','');
    for (const fact of facts) {
      const title=el('th','','Вариант '+fact.number);
      title.scope='col';
      columns.append(title);
    }
    table.append(columns);
    function row(label,read,always=false) {
      const left=read(a), right=read(b);
      if (!always && left===right) return;
      const heading=el('tr',''), name=el('th','',label), values=el('tr','');
      name.colSpan=2;
      heading.append(name);
      values.append(el('td','',left),el('td','',right));
      table.append(heading,values);
    }
    row('Отель и номер',f=>f.hotel);
    row('Туда',f=>dateLabel(f.depart)+'\n'+f.outbound);
    row('Обратно',f=>dateLabel(f.back)+'\n'+f.inbound);
    // The number of bags is shared by the party for both options.
    const legs=[a.outBags && 'туда',a.inBags && 'обратно'].filter(Boolean);
    row('Багаж',f=>f.fees.length?f.fees.map(([leg,amount])=>leg+' +'+rubles(amount)).join('\n'):
      'Включён '+legs.join(' и '));
    row('Итого за всех',f=>rubles(f.total),true);
  }
  const withoutBags=plan=>plan.outBags==='0' && plan.inBags==='0';
  function bagFees(plan,offer) {
    if (withoutBags(plan) || offer.bag==='included') return [];
    if (offer.bag!=='extra') return null;
    const fees=[];
    if (plan.outBags!=='0') fees.push(['туда',kopecks(offer.outFee)]);
    if (plan.inBags!=='0') fees.push(['обратно',kopecks(offer.inFee)]);
    return fees;
  }
  function describeBags(plan,fees) {
    if (withoutBags(plan)) return 'Перелёт без сдаваемого багажа';
    const count='Сдаваемый багаж (мест) — туда '+plan.outBags+', обратно '+plan.inBags;
    if (!fees.length) return count+'. Багаж включён в стоимость';
    return count+'. В цену входит доплата за группу '+fees.map(([leg,amount])=>leg+' '+rubles(amount)).join(' и ');
  }
  function childAges(raw,people) {
    if (raw.length>395) return null;
    if (!raw.trim()) return '';
    const ages=raw.split(',').map(age=>age.trim());
    if (people && ages.length>Number(people)) return null;
    return ages.every(age=>/^(?:[0-9]|1[0-7])$/.test(age)) ? ages.join(', ') : null;
  }
  const routeFields=['hotel','depart','back','outbound','inbound'];
  function fareKey(offer) {
    return JSON.stringify([...routeFields.map(name=>offer[name]?.trim()),offer.base,offer.bag,offer.outFee,offer.inFee]);
  }
  function offerTerms(plan,offer) {
    const {hotel,depart,back,outbound,inbound}=offer;
    if (!hotel?.trim() || !outbound?.trim() || !inbound?.trim() ||
        !/^\d{4}-\d\d-\d\d$/.test(depart) || !/^\d{4}-\d\d-\d\d$/.test(back) ||
        back<depart || new Date(depart+'T23:59:59').getTime()<=Date.now()) return null;
    const base=kopecks(offer.base), fees=bagFees(plan,offer);
    if (!base || !fees || fees.some(([,amount])=>amount===null)) return null;
    return {base,fees};
  }
  function tripSummary(plan,ages=childAges(plan.ages,plan.people)) {
    if (!/^[1-9]\d?$/.test(plan.people)) return null;
    if (ages===null) return null;
    if (![plan.outBags,plan.inBags].every(value=>/^(0|[1-9]\d?)$/.test(value))) return null;
    const lines=[], facts=[];
    for (const [index,offer] of plan.offers.entries()) {
      if (plan.reply && plan.reply!==index+1) continue;
      if (offer.reviewRoute) return null;
      const terms=offerTerms(plan,offer);
      if (!terms) return null;
      const {base,fees}=terms;
      const {hotel,depart,back,outbound,inbound}=offer;
      const charges=fees.map(([,amount])=>amount);
      const total=charges.reduce((sum,amount)=>sum+amount,base), baggage=describeBags(plan,fees);
      facts.push({number:index+1,hotel:hotel.trim(),depart,back,outbound:outbound.trim(),inbound:inbound.trim(),base,baggage,total,charges,fees,
        people:Number(plan.people),bag:offer.bag,outBags:Number(plan.outBags),inBags:Number(plan.inBags)});
      lines.push(hotel.trim()+' · '+rubles(total)+' за всех\n'+dateLabel(depart)+' — '+outbound.trim()+
        '\n'+dateLabel(back)+' — '+inbound.trim()+'\n'+baggage+'.');
    }
    if (!facts.length) return null;
    const party='Туристов — '+plan.people+'.'+(ages?' Возраст детей — '+ages+'.':'');
    return {text:party+'\n'+lines.join('\n\n'),people:plan.people,ages,facts};
  }

  // An incomplete itinerary must never supply a quote, but its previous
  // amounts still matter when checking the manager's own words.
  function prices(previous) {
    return {totals:new Set(previous?.totals),fees:new Set(previous?.fees),hotels:new Set(previous?.hotels)};
  }
  function supplements(charges) {
    if (charges.length!==2 || charges.includes(null)) return charges.filter(n=>n!==null);
    return [...charges,charges[0]+charges[1]];
  }
  function retirePrices(plan,offer,retired,confirmedBase=null) {
    if (offer.hotel?.trim()) retired.hotels.add(hotelKey(offer.hotel));
    const base=kopecks(offer.base), fees=bagFees(plan,offer);
    // reviseQuote compares a previously confirmed base with the new base
    // for the same offer. Always retire the full price independently.
    if (base && base!==confirmedBase) retired.totals.add(base);
    if (!fees) return;
    const charges=fees.map(([,amount])=>amount);
    for (const amount of supplements(charges)) retired.fees.add(amount);
    if (base && !charges.includes(null)) retired.totals.add(charges.reduce((sum,n)=>sum+n,base));
  }

  // Compare only confirmed values from this trip. Never infer conditions from a message.
  function reviseQuote(item,next,excluded) {
    const old=item.confirmed;
    item.confirmed=next;
    const removed=item.plan?.removed;
    if (!excluded && !removed && ((!old && !item.revision) || old?.text===next?.text)) return;
    const lines=[];
    const offers=next?.facts || [];
    const retired=prices(item.revision?.retired);
    if (removed) {
      for (const price of removed.totals) retired.totals.add(price);
      for (const fee of removed.fees) retired.fees.add(fee);
      for (const hotel of removed.hotels) retired.hotels.add(hotel);
      delete item.plan.removed;
      if (next) lines.push('Условия подборки изменились. Проверьте свой текст.');
    }
    if (excluded) {
      // An omitted option must not leak back into the answer via a manual note.
      lines.push('В ответе только вариант '+offers[0].number+'. Другой сохранён в подборке.');
      retirePrices(item.plan,excluded,retired);
    }
    for (const offer of old?.facts || []) {
      retired.hotels.add(hotelKey(offer.hotel));
      retired.totals.add(offer.total);
      for (const amount of supplements(offer.charges)) retired.fees.add(amount);
      if (!offers.some(now=>now.number===offer.number && now.base===offer.base)) retired.totals.add(offer.base);
    }
    for (const offer of offers) {
      retired.totals.delete(offer.total);
      for (const amount of supplements(offer.charges)) retired.fees.delete(amount);
    }
    if (!next) lines.push('Подборка убрана. Проверьте текст без расчёта.');
    else if (!old) {
      if (!excluded && !removed) lines.push('Подборка добавлена заново.');
    }
    else {
      if (old.people!==next.people) lines.push('Туристов — '+old.people+' → '+next.people);
      if (old.ages!==next.ages) lines.push('Возраст детей — '+(old.ages||'не указан')+' → '+(next.ages||'не указан'));
      for (const number of [1,2]) {
        const a=old.facts.find(o=>o.number===number), b=offers.find(o=>o.number===number), changes=[];
        if (!a && !b) continue;
        if (!a || !b) changes.push(b?'добавлен':'убран');
        else {
          if (a.total!==b.total) changes.push(rubles(a.total)+' → '+rubles(b.total));
          if (a.hotel!==b.hotel) changes.push('отель или номер');
          if (a.depart!==b.depart || a.back!==b.back) changes.push('даты');
          if (a.outbound!==b.outbound || a.inbound!==b.inbound) changes.push('рейс или маршрут');
          if (a.baggage!==b.baggage) changes.push('багаж');
        }
        if (changes.length) lines.push('Вариант '+number+' · '+changes.join(', '));
      }
      if (offers.length===2) lines.push(comparison(offers));
    }
    item.revision={message:lines.join('\n'),retired};
  }

  // An unqualified baggage promise must hold for every option in the answer.
  // Counts refer to the whole party, never to cabin baggage or weight.
  function baggageMismatch(text,offers) {
    text=text.replace(/ё/g,'е').replace(/[.!]+$/u,'');
    const suitcase=/^(один чемодан(?: на двоих)?|по одному чемодану на каждого)( включен)?$/u.exec(text);
    if (suitcase) {
      return !offers?.length || offers.some(offer=>{
        const places=suitcase[1].startsWith('по ')?offer.people:1;
        return (suitcase[1].endsWith('на двоих') && offer.people!==2) ||
          (suitcase[2] && offer.bag!=='included') || offer.outBags!==places || offer.inBags!==places;
      });
    }
    const noBags=/^(?:(?:перелет )?без (?:сдаваемого )?багажа|(?:сдаваемый )?багаж не нужен)$/u.test(text);
    if (noBags) return !offers?.length || offers.some(o=>o.outBags || o.inBags);
    const claim=/^(?:(туда|обратно) )?(?:сдаваемый )?багаж(?: (туда и обратно|туда|обратно))?(?: ?[:—–-] ?| )(.+)$/u.exec(text);
    if (!claim) return false;
    const leg=claim[1] || claim[2], value=claim[3];
    const count=/^(\d{1,2}) мест(?:о|а)?$/u.exec(value);
    const inclusion=/^(не )?включен(?: в (?:цену|стоимость|тариф))?$/u.exec(value);
    const extra=value==='за доплату' || value==='платный' || value==='с доплатой';
    const free=value==='без доплаты' || value==='бесплатный';
    if (!count && !inclusion && !extra && !free) return false;
    if (!offers?.length || (claim[1] && claim[2] && claim[1]!==claim[2])) return true;
    return offers.some(offer=>{
      const legs=[['туда',offer.outBags],['обратно',offer.inBags]];
      return legs.some(([name,places])=>{
        if (leg && leg!=='туда и обратно' && name!==leg) return false;
        if (count) return places!==Number(count[1]);
        if (!places) return true;
        if (inclusion) return offer.bag!==(inclusion[1]?'extra':'included');
        const paid=offer.fees.some(([dir,fee])=>dir===name && fee>0);
        return extra?!paid:paid;
      });
    });
  }

  // Prefer the complete name, even for “Первый Берег” or “Риф-2”.
  function hotelPrefix(text,offers,retired) {
    if (!offers.length && !retired?.hotels.size) return null;
    const breaks=Array.from(text.slice(0,144).matchAll(/ ?[:·—–-] ?| /gu));
    for (const sep of breaks.reverse()) {
      const number=hotelReference(text.slice(0,sep.index),offers,retired);
      if (number) return {number,end:sep.index,start:sep.index+sep[0].length};
    }
    return null;
  }

  // Resolve against the original pair before filtering to the chosen offers.
  // A matching flight or fee on the other itinerary cannot confirm this one.
  function offerContext(text,facts,offers,retired) {
    const label=/^(?:вариант ([12])|(первый|второй)(?: вариант)?|у (первого|второго)(?: варианта)?)(?: ?[:·—–-] ?| )/.exec(text);
    function scoped(number,rest) {
      return {text:rest,number,offers:facts?.filter(offer=>offer.number===number)};
    }
    const hotel=hotelPrefix(text,offers,retired);
    if (hotel && (!label || hotel.end>=label[0].trimEnd().length)) return scoped(hotel.number,text.slice(hotel.start));
    if (label) {
      const number=label[1]?Number(label[1]):(label[2]||label[3]).startsWith('перв')?1:2;
      return scoped(number,text.slice(label[0].length));
    }
    return {text,offers:facts};
  }

  // The trip is the only source of confirmed amounts. A date or a flight
  // number on its own is not a price. Work in kopecks throughout.
  function amountIssue(text,retired,facts) {
    if (!/\d/.test(text)) return null;
    // No exchange rate is part of the verified ruble quote.
    if (/(?:[$€£¥] *\d|\d\s*(?:[$€£¥]|usd|eur|доллар[а-я]*|евро))/iu.test(text)) return 'unconfirmed';
    const amounts=canonical(text).matchAll(/(?<!\d|\d[.,])(\d{1,3}(?:[ .,]\d{3}){1,3}|\d{1,10})(?:[.,](\d{1,2}))?(?!\d|[.,]\d)(?:\s*(тыс(?:яч[аиу]?)?|т\.? ?р\.?|₽|руб(?:лей|ля|ль)?|р|rub)(?![а-яёa-z]))?/giu);
    let unsupported=false;
    for (const match of amounts) {
      const [,whole,fraction,unit]=match;
      const prefix=match.input.slice(Math.max(0,match.index-48),match.index);
      // In S7 101 the first digit belongs to the carrier, not a 7 101 fare.
      if (!unit && /(?:^|[^a-zа-яё0-9])[a-z]$/iu.test(prefix) && /^\d ?\d{1,4}$/.test(whole)) continue;
      const suffix=match.input.slice(match.index+match[0].length,match.index+match[0].length+24);
      if (!unit && /^ *(?:кг|км|м|метр[а-я]*|ноч[а-я]*|взросл[а-я]*|детей|лет|дн[а-я]*|час[а-я]*|минут[а-я]*|мест[а-я]*)(?![а-яё])/iu.test(suffix)) continue;
      const cents=Number(whole.replace(/[ .,]/g,''))*100+Number((fraction||'').padEnd(2,'0'));
      const amount=cents*(/^т/i.test(unit)?1000:1);
      const grouped=/[ .,]/.test(whole);
      const money=unit || grouped || /^\d{5,9}$/.test(whole);
      const cue=prefix.replace(/ *[—–:=\-]? *$/u,'').toLowerCase();
      const fee=/(?:^|[^а-яё])(?:доплат[аыуе]|доплатить|за багаж|стоимость багажа)(?: (?:туда и обратно|туда|обратно))?$/u.test(cue) ||
        (money && /(?:^|[^а-яё])(?:багаж|багаж за оба перелёта|туда|обратно)$/u.test(cue));
      const price=/(?:^|[^а-яё])(?:цена|стоимость|стоит|итого)$/u.test(cue) ||
        (cents>=100000 && /(?:^|[^а-яё])(?:за всех|всего|за двоих|для двоих)$/u.test(cue));
      if ((unit || cents>=100000) && retired?.totals.has(amount)) return 'obsolete';
      if ((unit || grouped || fee) && retired?.fees.has(amount)) return 'obsolete';
      if (!money && !price && !fee) continue;
      // A base fare without the supplements cannot stand for a full total.
      // Explicit base and difference statements are handled by checkClaim.
      if (!facts?.some(offer=>{
        if (!fee) return offer.total===amount;
        const after=/^ *(туда и обратно|за оба перелёта|туда|обратно)(?![а-яё])/iu.exec(suffix)?.[1].toLowerCase();
        const before=/(туда и обратно|за оба перелёта|туда|обратно)(?: (?:доплата |доплата за |за )?багаж| доплата)?$/u.exec(cue)?.[1];
        if (before && after && before!==after) return false;
        const leg=before || after;
        if (leg==='за оба перелёта' || leg==='туда и обратно') return offer.charges.length>0 && amount===offer.total-offer.base;
        if (leg) return offer.fees.some(([direction,value])=>direction===leg && value===amount);
        return supplements(offer.charges).includes(amount);
      })) unsupported=true;
    }
    return unsupported?'unconfirmed':null;
  }

  function statedAmount(text) {
    const money=/^([\d ,.]{1,15}?) ?(тыс\.?)? ?(₽|р\.?|руб\.?|рублей)?(?: за всех)?$/u.exec(text);
    if (!money) return null;
    const value=kopecks(money[1]);
    if (value===null || (!money[2] && !money[3] && value<100000)) return null;
    return value*(money[2]?1000:1);
  }

  // Only exact labels from this trip. A previous label can invalidate a
  // claim, but can never provide a price or identify a different itinerary.
  function hotelKey(value) {
    return canonical(value.trim()).toLowerCase().replace(/^отель /u,'')
      .replace(/^(?:«(.+)»|"(.+)"|“(.+)”|„(.+)“)$/u,'$1$2$3$4');
  }
  function hotelReference(label,offers,retired) {
    const key=hotelKey(label);
    if (!key) return null;
    const matches=offers.filter(o=>o.hotel && hotelKey(o.hotel)===key);
    if (matches.length>1) return 'ambiguous';
    if (matches.length) return offers.indexOf(matches[0])+1;
    return retired?.hotels.has(key)?'retired':null;
  }
  const priceClaim=/^(?:стоит |[:·—–-] ?)(.+)$/u;
  function namedClaim(order,offers,retired) {
    if (order.endsWith('?')) return null;
    const reverse=/^(выгоднее|дешевле|дороже) (.+)$/u.exec(order);
    // Prefer the whole label in “Риф-2 · 214 000 ₽”. A hyphen
    // inside a hotel name is not a separator for a second offer.
    const direct=/^(.{1,140})( (?:обойд[её]тся )?(?:выгоднее|дешевле|дороже)(?: .+|, всего .+)?| стоит .+|[:·—–-] ?\d.+)$/u.exec(order);
    if (!reverse && !direct) return null;
    let claim=reverse?reverse[1]:direct[2].trimStart();
    const price=priceClaim.exec(claim);
    if (price && statedAmount(price[1])===null) return null;
    const number=hotelReference(reverse?reverse[2]:direct[1],offers,retired);
    if (!number) return null;
    const pair=/^(выгоднее|дешевле|дороже) (.+)$/u.exec(claim);
    if (pair && !pair[2].startsWith('на ')) {
      const other=hotelReference(pair[2],offers,retired);
      if (!other) return null;
      if (other==='ambiguous') return {number:other};
      if (other==='retired' || other===number) return {number:'retired'};
      claim=pair[1];
    }
    return {number,claim};
  }

  // Only explicit totals and comparisons. Unrecognised wording still
  // needs the manager's review. Text never supplies a price to the plan.
  function checkClaim(part,facts,offers,retired) {
    if (!facts) return null;
    const text=canonical(part.trim()).replace(/[.!]+$/u,'').toLowerCase();
    const pair=facts.length===2;
    if (text==='итоги равны' || text==='итоги за всех равны') return pair && facts[0].total===facts[1].total;
    if (text==='даты различаются') return pair && (facts[0].depart!==facts[1].depart || facts[0].back!==facts[1].back);
    const total=/^(итого|всего|цена|полная цена|за всех|без багажа|без доплаты за багаж)(?: за всех)?(?: ?[:—–-] ?| )(.+)$/.exec(text);
    if (total) {
      const amount=statedAmount(total[2]);
      if (amount===null) return null;
      if (total[1].startsWith('без ')) {
        // A separately stated base can coincide with a retired price.
        // Only a known surcharge supports that distinction.
        return facts.some(offer=>offer.base===amount && offer.total>offer.base) ? true : null;
      }
      return facts.some(offer=>offer.total===amount);
    }

    // Qualifiers refer to the full party total. Match only a direct
    // assertion, never a question or a comparison excluding baggage.
    const qualifier=/(?:^| )(по цене|с багажом|с уч[её]том багажа)(?= |$)/u.exec(text);
    const order=(qualifier ? text.replace(qualifier[0],'').trimStart() : text)
      .replace(/^(выгоднее|дешевле|дороже) ((?:первый|второй)(?: вариант)?|вариант [12])$/u,'$2 $1');
    const label=/^(первый|второй)(?: вариант)?(?= |:)|^вариант ([12])(?= |:)|^у (первого|второго) /.exec(order);
    const named=namedClaim(order,offers,retired);
    if (!label && !named) return null;
    if (named?.number==='ambiguous') return 'ambiguous';
    if (named?.number==='retired') return false;
    const first=named ? named.number===1 :
      label[2] ? label[2]==='1' : (label[1]||label[3]).startsWith('перв');
    // A reply with just #2 still has offer number 2. An equal total
    // does not qualify the omitted offer.
    const own=facts.find(offer=>offer.number===(first?1:2));
    const claim=named?named.claim:order.slice(label[0].length).trimStart();
    const withBags=qualifier && qualifier[1]!=='по цене';
    const supported=own && (!withBags || own.outBags>0 || own.inBags>0);
    if (!label?.[3]) {
      const price=priceClaim.exec(claim);
      if (price) {
        const amount=statedAmount(price[1]);
        return amount===null ? null : !!supported && amount===own.total;
      }
    }
    // A direct comparison requires both offers in the reply.
    const comparable=pair && supported;
    const cheaper=comparable && own.total<facts[first?1:0].total;
    const dearer=comparable && own.total>facts[first?1:0].total;
    if (label?.[3]) {
      if (claim==='ниже цена' || claim==='цена ниже') return cheaper;
      if (claim==='выше цена' || claim==='цена выше') return dearer;
      return null;
    }
    const comparison=/^(?:обойд[её]тся )?(дешевле|дороже|выгоднее)(?: (первого|второго)(?: варианта)?)?(?:( на |, всего )(.+))?$/.exec(claim);
    if (!comparison || claim.endsWith('?')) return null;
    const [,direction,other,kind,value]=comparison;
    if (other && (other==='первого')===first) return false;
    const correctOrder=direction==='дороже' ? dearer : cheaper;
    if (!kind || !correctOrder) return correctOrder;
    const amount=statedAmount(value);
    if (amount===null) return null;
    return amount===(kind===' на ' ? Math.abs(facts[0].total-facts[1].total) : own.total);
  }

  // Check a direct itinerary statement against a single leg of a single
  // included offer. Never assemble a match from different trips or options.
  function routeMismatch({text,offers,number}) {
    text=text.replace(/[.!]+$/u,'');
    const direction=/^(вылет обратно|вылет туда|вылет|обратный рейс|возвращение|рейс обратно|рейс туда|туда|обратно)(?: ?[:—–-] ?| )/.exec(text);
    if (direction) text=text.slice(direction[0].length);
    let date=/^(\d{1,2})\.(\d{1,2})(?:\.(\d{4}))?(?=$| |,|[—–-])/.exec(text);
    // A time is not a verified date. Still check any flight following it.
    if (date && !date[3] && (!Number(date[1]) || !Number(date[2]) || Number(date[2])>12)) date=null;
    if (date) text=text.slice(date[0].length).trimStart();
    text=text.replace(/^(?:в )?\d{1,2}[:.]\d{2}(?=$| |,|[—–-])/,'').replace(/^ ?[,—–-]? ?/,'');
    // Limit free text to an explicit flight designator. Do not treat
    // "на 14" or "до 20" as an airline followed by a flight number.
    const flight=/^(?:рейс )?([a-z][a-z0-9]|\d[a-z]|[а-яё]{2})[ -]?(\d{1,4}[a-zа-яё]?)$/u.exec(text);
    if (text && (!flight || /^(?:до|по|за|из|на|от|со|во|об|ок|не|мы|их|вы)$/u.test(flight[1]))) return false;
    if (!direction && !number && !(date && flight) && !text.startsWith('рейс ')) return false;
    if (!flight && !date) return false;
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
    return !offers?.some(offer=>{
      if (!back && matches(offer.depart,offer.outbound)) return true;
      return (!direction || back) && matches(offer.back,offer.inbound);
    });
  }

  // Keep the original words. Never replace a number in a sentence that
  // might still recommend the wrong option.
  // A lowercase continuation can follow a complete comparison. Avoid
  // splitting currency abbreviations such as “тыс. рублей”.
  const sentenceBreak=/(?<=[.!?…])(?=[ \t\u00a0\u2009\u202f]+[\p{Lu}\p{Extended_Pictographic}0-9«])|(?<=(?:выгоднее|дороже|дешевле|первого|второго|багажом|багажа|₽)[.!])(?=\s+\p{Ll})/u;
  const clauseSeparator=/(?:,(?!\d)|;) ?(?:(?:а|и|но) )?| и /gu;
  // A stop inside “St. Regis” is not a sentence boundary. Keep original
  // whitespace so that deferring a claim preserves the selection offsets.
  function* replyParts(line,offers,retired) {
    const parts=line.split(sentenceBreak);
    const punctuated=name=>/[.!?…] /u.test(name);
    if (parts.length===1 || (!offers.some(o=>punctuated(canonical(o.hotel || ''))) &&
        !Array.from(retired?.hotels || []).some(punctuated))) {
      yield* parts;
      return;
    }
    let part='';
    for (let i=0;i<parts.length;i++) {
      part+=parts[i];
      if (i+1<parts.length) {
        // A hotel may start after a personal note or a different option.
        const left=canonical(part.trimStart()).toLowerCase();
        const starts=left.length<144?[0]:[];
        for (const sep of left.matchAll(clauseSeparator)) {
          const start=sep.index+sep[0].length;
          if (left.length-start<144) starts.push(start);
        }
        let right='';
        for (let j=i+1;j<parts.length && right.length<144;j++)
          right+=canonical(parts[j].slice(0,144)).toLowerCase();
        if (starts.some(start=>hotelPrefix(left.slice(start)+right,offers,retired)?.end>left.length-start)) continue;
      }
      yield part;
      part='';
    }
  }
  // Keep a question, “туда и обратно”, a comparison and its total,
  // and a date and its flight together. A decimal comma is not a break.
  function clauseBreak(text) {
    if (text.endsWith('?')) return null;
    for (const match of text.matchAll(clauseSeparator)) {
      const left=text.slice(0,match.index), right=text.slice(match.index+match[0].length);
      if (left.endsWith('туда') && right.startsWith('обратно')) continue;
      if (/(?:дешевле|выгоднее|дороже)(?: (?:первого|второго)(?: варианта)?)?$/u.test(left) &&
          right.startsWith('всего ')) continue;
      if (/(?:\d[:.]\d{2}|\.\d{4})$/.test(left) &&
          /^(?:рейс )?(?:[a-z][a-z0-9]|\d[a-z]|[а-яё]{2})[ -]?\d{1,4}/u.test(right)) continue;
      return match;
    }
    return null;
  }

  // Both search and draft correction need UTF-16 positions in the original
  // text, not offsets in the normalized string or the first matching copy.
  function sourceRange(text,hit,length) {
    const source=text.trimStart(),lead=text.length-source.length;
    const units=new RegExp(horizontalGap.source+'|'+russianPair.source+'|.','gisu');
    let offset=0,start;
    for (const {0:unit,index} of source.matchAll(units)) {
      // Keep whole letters even when lowercasing expands a character.
      offset+=(unit.length===1 ? unit : canonical(unit)).toLowerCase().length;
      if (offset<=hit) continue;
      start??=lead+index;
      if (offset<hit+length) continue;
      const end=lead+index+unit.length;
      return {start,end};
    }
  }

  // Keep the sentence intact for review and undo. Within it, a hotel or
  // option applies to the following clauses until another one is named.
  function* replyClauses(part,facts,offers,retired) {
    let rest=canonical(part.trim()).toLowerCase();
    const length=rest.length;
    let scope;
    do {
      const context=offerContext(rest,facts,offers,retired);
      const inherited=!context.number && !!scope;
      if (context.number) scope=context;
      const {text}=context;
      const separator=clauseBreak(text);
      const end=separator?separator.index:text.length;
      const clause=text.slice(0,end);
      yield {raw:rest.slice(0,rest.length-text.length+end),inherited,offset:length-text.length,
        context:{...(scope || context),text:clause}};
      if (!separator) break;
      rest=text.slice(end+separator[0].length);
    } while (rest);
  }

  function inspectReply(text,retired,facts,offers=[]) {
    if (!text) return null;
    const removed=[], kept=[], spans=[];
    let input=0, output=0, correction;
    let ambiguous=false, obsolete=false, conflict=false, unconfirmed=false, route=false, bags=false;
    for (const line of text.split('\n')) {
      const lineStart=input, spanStart=spans.length;
      let rest='', affected=false;
      for (const part of replyParts(line,offers,retired)) {
        let flagged=false;
        for (const {raw,context,inherited,offset} of replyClauses(part,facts,offers,retired)) {
          // A difference may equal a retired fee. Only a fully matched
          // claim can establish what the amount refers to.
          const prices=inherited?context.offers:facts;
          const claim=checkClaim(raw,prices || (retired ? [] : null),offers,retired);
          const issue=claim===true?null:amountIssue(raw,retired,context.offers);
          const bagMismatch=!!(facts || retired) && baggageMismatch(context.text,context.offers);
          const mismatch=!!(facts || retired) && routeMismatch(context);
          if (!issue && claim!==false && claim!=='ambiguous' && !mismatch && !bagMismatch) continue;
          if (!flagged && !removed.length) {
            // Keep the itinerary label unless it is ambiguous, retired or omitted.
            const label=raw.length-context.text.length;
            const includeLabel=claim==='ambiguous' || typeof context.number==='string' || !context.offers?.length;
            const target=(includeLabel?raw:context.text).replace(/[.!]+$/u,'').trimEnd();
            const range=target && sourceRange(part,includeLabel?offset-label:offset,target.length);
            if (range) correction={start:input+range.start,end:input+range.end,
              highlight:range.start-(part.length-part.trimStart().length)};
          }
          flagged=true;
          ambiguous ||= claim==='ambiguous' || context.number==='ambiguous';
          bags ||= bagMismatch;
          route ||= mismatch;
          obsolete ||= issue==='obsolete';
          conflict ||= claim===false;
          unconfirmed ||= issue==='unconfirmed' && claim!==false;
        }
        if (flagged) {
          affected=true;
          removed.push(part.trim());
        } else {
          const piece=rest?part:part.trimStart();
          spans.push([input+part.length-piece.length,output+rest.length,piece.length]);
          rest+=piece;
        }
        input+=part.length;
      }
      if (!affected) {
        spans.length=spanStart;
        spans.push([lineStart,output,line.length]);
      }
      input++; // newline
      if (!affected || rest) {
        const lineText=affected?rest:line;
        kept.push(lineText);
        output+=lineText.length+1;
      }
    }
    if (!removed.length) return null;
    // Offsets are UTF-16 selection positions. Repeated phrases can have
    // identical text, so map the retained spans, not a substring search.
    function position(offset) {
      let last=0;
      for (const [start,target,length] of spans) {
        if (offset<start) break;
        last=target+Math.min(length,offset-start);
      }
      return last;
    }
    return {before:text,correction,position,ambiguous,after:kept.join('\n'),phrases:removed.join('\n'),obsolete,conflict,unconfirmed,route,bags};
  }

  function tripEditor(item,active,changed,onChange) {
    const panel=el('section','m3in-trips');
    panel.hidden=true;
    let until=null, confirm=null, timer=null, accepted=null;
    const toggle=button('m3in-trip-toggle','Подборка',()=>{
      if (!active()) return;
      if (panel.hidden) build();
      else close();
      onChange();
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
      const plan=item.plan || {people:'',ages:'',outBags:'1',inBags:'1',offers:[{}]};
      const syncOffers=[],routeChecks=[];
      const partyNotice=el('small','');
      partyNotice.setAttribute('role','status');
      const result=el('p','m3in-trip-result');
      function deadline(summary) {
        const time=new Date(until.value).getTime();
        return time>Date.now() && summary.facts.every(o=>time<=new Date(o.depart+'T23:59:59').getTime()) ? time : null;
      }
      function refresh() {
        const ages=childAges(plan.ages,plan.people);
        const invalid=ages===null;
        partyNotice.hidden=!invalid && !plan.partyChanged;
        partyNotice.textContent=invalid?'Укажите возраст каждого ребёнка от 0 до 17 лет через запятую. Проверьте число туристов.':
          plan.partyChanged?'Состав группы изменился. Сверьте размещение и заново укажите цены и багаж.':'';
        for (const check of routeChecks) check();
        const summary=tripSummary(plan,ages);
        const pending=plan.offers.findIndex((offer,i)=>(!plan.reply || plan.reply===i+1) && offer.reviewRoute);
        result.textContent=summary?.text || 'Заполните условия обоих перелётов и все доплаты. Неизвестную сумму оставьте пустой.';
        if (pending>=0) result.textContent='Вариант '+(pending+1)+' изменился. Сверьте условия в его карточке.';
        if (summary?.facts.length===2) result.textContent+='\n\n'+comparison(summary.facts);
        if (sameHotel) sameHotel.hidden=!plan.offers[0].hotel?.trim();
        confirm.disabled=changed() || !summary || !deadline(summary);
      }
      function input(parent,model,name,label,type='text') {
        const wrap=el('label','',label);
        const control=el(type==='select'?'select':'input','');
        if (type==='select') {
          for (const [v,title] of [['','Уточнить'],['included','Включён в цену'],['extra','С доплатой']]) {
            const option=el('option','',title);
            option.value=v;
            control.append(option);
          }
        } else {
          control.type=type==='money'?'text':type;
          if (name!=='ages') control.maxLength=type==='money'?18:120;
          if (type==='money') control.inputMode='decimal';
          control.autocomplete='off';
        }
        control.dataset.trip=name;
        control.value=model[name]||'';
        wrap.append(control);
        parent.append(wrap);
        // Treat a typing session as one edit. A select-all replacement can
        // start another edit without a blur or a change of focus.
        let replacing=false;
        if (routeFields.includes(name) || type==='money') {
          const capture=()=>{replacing=type==='money'?kopecks(model[name])!==null:!!model[name]?.trim()};
          control.addEventListener('focus',capture);
          control.addEventListener('change',capture);
          if (type==='money') control.addEventListener('beforeinput',()=>{
            if (control.selectionStart===0 && control.selectionEnd===control.value.length) capture();
          });
        }
        control.addEventListener('input',()=>{
          if (!active() || !panel.contains(control)) return;
          // The first entry of a date or flight can follow the base price.
          // Replacing an existing value also matters with incomplete charges.
          if (routeFields.includes(name) && replacing && (model.base || model.bag)) {
            model.reviewRoute??=fareKey(model);
          }
          const counts=name==='outBags' || name==='inBags';
          const party=name==='people' || (name==='ages' && childAges(model.ages)!==childAges(control.value));
          if ((counts || party) && model[name]!==control.value) {
            // The party applies to both offers, even when only one is in the reply.
            for (const [index,offer] of plan.offers.entries()) {
              if (party && (offer.base || offer.bag)) {
                const previous=item.confirmed?.facts.find(fact=>fact.number===index+1);
                retirePrices(plan,offer,plan.removed??=prices(),previous?.base);
                offer.base='';
                delete offer.reviewRoute;
                plan.partyChanged=true;
              } else if (counts && (offer.bag || withoutBags(plan))) {
                retirePrices(plan,offer,plan.removed??=prices());
              }
              offer.bag=offer.outFee=offer.inFee='';
            }
          } else if (model[name] && model[name]!==control.value &&
              (name==='bag' || (type==='money' && (!control.value || replacing)))) {
            const keepBase=type==='money' && name!=='base' && control.value;
            retirePrices(plan,model,plan.removed??=prices(),keepBase?kopecks(model.base):null);
          }
          if (type==='money') replacing=false;
          model[name]=control.value;
          item.plan=plan;
          if (name!=='until') until.value='';
          if (name==='bag') model.outFee=model.inFee='';
          // Undoing a typo is safe only with the original fare and fees.
          if (model.reviewRoute && model.reviewRoute===fareKey(model)) delete model.reviewRoute;
          if (party || counts || name==='bag') for (const sync of syncOffers) sync();
          refresh();
          onChange();
        });
        return control;
      }
      panel.append(el('small','','Сверьте с оператором суммы и число мест сдаваемого багажа за всю группу. Без багажа укажите 0.'));
      const party=el('div','m3in-pair');
      panel.append(party,partyNotice);
      input(party,plan,'people','Всего туристов').inputMode='numeric';
      input(party,plan,'ages','Возраст детей, если едут').placeholder='Например, 5, 9';
      const counts=el('div','m3in-pair');
      panel.append(counts);
      input(counts,plan,'outBags','Мест багажа туда').inputMode='numeric';
      input(counts,plan,'inBags','Мест багажа обратно').inputMode='numeric';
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
        const base=input(group,offer,'base','Тур со всеми сборами, без доплаты за багаж','money');
        const bag=input(group,offer,'bag','Багаж','select');
        const fees=el('div','m3in-pair m3in-fees');
        const out=input(fees,offer,'outFee','Туда за всех, ₽','money');
        const back=input(fees,offer,'inFee','Обратно за всех, ₽','money');
        function sync() {
          base.value=offer.base||'';
          bag.parentElement.hidden=withoutBags(plan);
          bag.value=offer.bag||'';
          fees.hidden=offer.bag!=='extra' || withoutBags(plan);
          out.parentElement.hidden=plan.outBags==='0';
          back.parentElement.hidden=plan.inBags==='0';
          out.value=offer.outFee||'';
          back.value=offer.inFee||'';
        }
        syncOffers.push(sync);
        sync();
        const warning=el('small','','Изменились даты, рейс или размещение. Проверьте оба перелёта, багаж и цену у оператора.');
        const verify=button('','Сверил рейсы, багаж и цену',event=>{
          if (!active() || changed() || !panel.contains(event.currentTarget) || event.detail>1 ||
              !offer.reviewRoute || !offerTerms(plan,offer)) return;
          delete offer.reviewRoute;
          // Even the same total can be attached to the old hotel in a note.
          plan.removed??=prices();
          until.value='';
          refresh();
          onChange();
        });
        routeChecks.push(()=>{
          warning.hidden=verify.hidden=!offer.reviewRoute;
          verify.disabled=verify.hidden || changed() || !offerTerms(plan,offer);
        });
        group.append(fees,warning,verify);
        panel.append(group);
      });
      const second=plan.offers.length===2;
      function resize(event,copyHotel=false) {
        if (!active() || !panel.contains(event.currentTarget) || event.detail>1) return;
        if (second) {
          plan.removed??=prices();
          retirePrices(plan,plan.offers.pop(),plan.removed);
        } else plan.offers.push(copyHotel?{hotel:plan.offers[0].hotel}:{});
        plan.reply=0;
        item.plan=plan;
        build();
        onChange();
        const group=panel.querySelector('fieldset:last-of-type');
        group.scrollIntoView({block:'start'});
        if (copyHotel) group.querySelector('[data-trip=depart]').focus({preventScroll:true});
      }
      const sameHotel=second?null:button('','Этот отель на другие даты',event=>resize(event,true));
      if (sameHotel) panel.append(sameHotel);
      panel.append(button('',second?'Убрать второй вариант':'Добавить второй вариант',resize));
      if (second) {
        const wrap=el('label','','В ответ туристу');
        const reply=el('select','');
        reply.autocomplete='off';
        for (const [i,title] of ['Оба варианта','Только вариант 1','Только вариант 2'].entries()) {
          const option=el('option','',title);
          option.value=String(i);
          reply.append(option);
        }
        reply.value=String(plan.reply||0);
        reply.addEventListener('change',()=>{
          if (!active() || !panel.contains(reply)) return;
          plan.reply=Number(reply.value);
          until.value='';
          refresh();
          onChange();
        });
        wrap.append(reply);
        panel.append(wrap);
      }
      panel.append(result);
      until=input(panel,{},'until','Цены действуют до (местное время)','datetime-local');
      confirm=button('m3in-trip-apply','Сверил условия · добавить к ответу',event=>{
        if (!active() || !panel.contains(event.currentTarget) || changed()) return;
        const quote=tripSummary(plan), limit=quote && deadline(quote);
        if (!quote || !limit) return refresh();
        delete plan.partyChanged;
        reviseQuote(item,quote,plan.reply?plan.offers[2-plan.reply]:null);
        close();
        accepted={text:quote.text,deadline:limit};
        expire();
        onChange();
        toggle.focus();
      });
      const remove=button('','Убрать подборку',event=>{
        if (!active() || !panel.contains(event.currentTarget)) return;
        if (item.plan) {
          for (const offer of plan.offers) retirePrices(plan,offer,plan.removed??=prices());
        }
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
  // Advisory only. Work on the current transcript, never store quoted text
  // with the draft. The calculation covers checked places and fees, not kg.
  function baggageReminder(question) {
    const cabin=/(?:^|[^а-яё])ручн[а-яё]*\s+клад[а-яё]*(?![а-яё])/iu;
    const checked=/(?:^|[^а-яё])(?:багаж(?:а|у|ом|е)?|чемодан(?:а|у|ом|е|ы|ов)?)(?![а-яё])/iu;
    const weight=/(?:кг|килограмм[а-яё]*|(?:^|[^а-яё])вес(?:а|ом|ит)?)(?![а-яё])/iu;
    // Keep units with their clause. A cabin limit cannot explain the
    // checked allowance in "багаж включён и ручная кладь до 5 кг".
    const clauses=line=>line.split(/,|\s+(?:и|а|но)\s+/iu);
    const dimensions=/(?:габарит|размер|сантиметр|(?:^|[^а-яё])см(?![а-яё]))/iu;
    const fare=/(?:включ[её]н|входит|входят|доплат|сто(?:ит|имость)|цен[ауые]|мест(?:[ао]|(?![а-яё]))|сколько чемоданов)/iu;
    const asks=[];
    for (const part of (question||'').match(/[^.!?;\n]+[?]/gu)||[]) {
      const parts=clauses(part);
      for (const topic of [checked,cabin]) {
        const match=topic.exec(part);
        if (!match) continue;
        const start=Math.max(0,match.index-36), end=start+86;
        const excerpt=(start?'…':'')+part.slice(start,end).trim()+(end<part.length?'…':'');
        const related=parts.filter(line=>topic.test(line));
        const details=[weight,dimensions].filter(detail=>related.some(line=>detail.test(line)));
        const covered=topic===checked && !details.length && related.some(line=>fare.test(line));
        asks.push({topic,excerpt,details,covered});
      }
    }
    return (text,hasQuote)=>{
      if (!asks.length || (!hasQuote && !text.trim())) return '';
      const replies=(text.match(/[^.!?;\n]+[.!?;\n]?/gu)||[])
        .filter(line=>!line.endsWith('?')).flatMap(clauses);
      for (const {topic,excerpt,details,covered} of asks) {
        if (hasQuote && covered) continue;
        if (replies.some(line=>topic.test(line) && details.every(detail=>detail.test(line)))) continue;
        return 'Проверьте, ответили ли вы на вопрос «'+excerpt+'»';
      }
      return '';
    };
  }
  function addComposer({header,messages,questionIndex,ghost},footer) {
    const row=selected, key=draftKey(header);
    const question=messages[questionIndex];
    const dialog=el('dialog','m3in-compose');
    const recipient=(header.name||'Без имени')+' · '+channel[header.channel];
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
      const inScope=set.items.length===1 || linked.has(item);
      editor=composeJourney(item,row,body,set.items.length>1,()=>active() && item===current(),
        inScope?question?.text:null);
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
      layout?.resume();
    }
    top.append(el('strong','',recipient),button('','К диалогу',finish));
    bar.append(pick,label,rename);
    dialog.append(top);
    if (question) dialog.append(el('p','m3in-question',question.text || (question.attachment?'Вложение':'Сообщение без текста')));
    dialog.append(bar,bind,body,el('small','','Без отправки. При уходе из окна черновики удалятся.'));
    dialog.addEventListener('cancel',event=>{event.preventDefault();finish()});
    function openEditor() {
      if (closed || root.hidden || doc.hidden || rendered!==messages || row!==selected || dialog.open) return;
      // Map order tracks explicit editor visits, never incoming messages.
      journeys.delete(key);
      set.contact=header.name;
      journeys.set(key,set);
      choices();
      chat.append(dialog);
      dialog.showModal();
      layout?.pause();
      if (editor) editor.restore();
      else load();
    }
    const open=button('m3in-write','Черновик',openEditor);
    open.setAttribute('aria-haspopup','dialog');
    footer.append(open);
    return {resume() {
      // A changed name requires inspecting the new conversation first.
      if (header.name===row.name && !changed) openEditor();
    },sync(next,stale=false) {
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
  function composeJourney(item,row,body,multiple,isCurrent,question) {
    const reminder=baggageReminder(question);
    // A short day opens an additional choice only. Never infer the leg,
    // month, offer or booking intent, or copy customer text into the reply.
    const shortDate=/^(?:а\s+)?(?:если\s+)?(?:на\s+)?(?:0?[1-9]|[12]\d|3[01])\s*-?\s*(?:го|е)\s*\?+$/iu.test(canonical(question?.trim()||''));
    const acceptance=/^бер[её]м[.!]*$/iu.test(canonical(question?.trim()||''));
    let suggestion=null, changed=false, review=!!item.draft, inserted=false;
    const field=el('textarea','');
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
    confirmText.append(verified,'Сверил свой текст и вывод с новыми условиями');
    const missed=el('p','m3in-missed');
    const preview=el('p','m3in-answer');
    preview.tabIndex=-1;
    preview.hidden=true;
    const regular=el('div','');
    const active=()=>isCurrent() && !regular.hidden && body.contains(field);
    const valid=()=>!changed && suggestion && suggestion.expiresAt>Date.now();
    function remember() {
      const draft=item.draft;
      if (draft) {
        draft.start=field.selectionStart;
        draft.end=field.selectionEnd;
        draft.direction=field.selectionDirection;
      }
    }
    function resume(draft=item.draft) {
      field.focus();
      if (draft) field.setSelectionRange(draft.start,draft.end,draft.direction);
    }
    function edit() {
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
    const needsReview=()=>!!item.revision && !!field.value.trim();
    const inspect=()=>inspectReply(field.value,item.revision?.retired,item.confirmed?.facts,item.plan?.offers);
    const outdated=el('p','m3in-outdated');
    const lead=doc.createTextNode(''), focusTerm=el('strong',''), tail=doc.createTextNode('');
    outdated.append(lead,focusTerm,tail);
    let correct=null;
    function selectTerm(event) {
      if (!active() || event.currentTarget!==correct || event.detail>1 || changed || !preview.hidden ||
          !trip.panel.hidden || trip.value()===null || proposal?.before!==field.value ||
          item.draft?.text!==field.value || !proposal.correction) return;
      const {start,end}=proposal.correction;
      field.focus();
      field.setSelectionRange(start,end);
      remember();
    }
    const correctionBox=el('div','m3in-correction');
    correctionBox.append(outdated);
    const overwrite=el('small','','Сохранится только последняя версия текста.');
    const history=el('details',''), prior=el('p','m3in-prior');
    let proposal=null;
    // Keep only offsets into actual edits. An unchanged Ghost must still
    // expire even if separating the old price undoes the only manual edit.
    function original(draft) {
      return draft?.source ? draft.text.slice(...draft.source) : null;
    }
    function manual(text,source) {
      const start=source ? text.indexOf(source) : -1;
      return {text,source:start<0?null:[start,start+source.length]};
    }
    function replaceDraft(draft,ghostOnly=false) {
      inserted=ghostOnly;
      verified.checked=false;
      history.open=false;
      field.value=draft.text;
      if (draft.text && !inserted) item.draft=draft;
      else delete item.draft;
      review=!!draft.text;
      update();
      resume(draft);
    }
    const park=button('m3in-only','Отложить фразы с прежней ценой',event=>{
      if (!active() || park.hidden || event.detail>1 || changed || !preview.hidden ||
          !trip.panel.hidden || trip.value()===null || proposal?.before!==field.value ||
          item.draft?.text!==field.value) return;
      if (proposal.ghostOnly && (!valid() || suggestion.text!==proposal.after)) return update();
      remember();
      item.previous={draft:item.draft,after:proposal.ghostOnly?null:proposal.after};
      const next=manual(proposal.after,original(item.draft));
      next.start=proposal.position(item.draft.start);
      next.end=proposal.position(item.draft.end);
      next.direction=item.draft.direction;
      replaceDraft(next,proposal.ghostOnly);
    });
    function canRestore() {
      if (!item.previous) return false;
      return item.previous.after===null ? inserted && !item.draft && valid() && field.value===suggestion.text :
        item.previous.after===field.value;
    }
    const undo=button('m3in-only','Вернуть прежний текст',event=>{
      if (!active() || history.hidden || !history.open || undo.hidden || event.detail>1 ||
          changed || !preview.hidden || !trip.panel.hidden || trip.value()===null ||
          !canRestore()) return;
      const draft=item.previous.draft;
      delete item.previous;
      replaceDraft(draft);
    });
    history.append(el('summary','','Предыдущий текст'),prior,undo);
    function showPrices(ready,issue) {
      const previous=proposal;
      proposal=issue && item.draft?.text===field.value ? issue : null;
      const mixed=issue && (issue.obsolete || issue.unconfirmed || issue.conflict);
      const label=issue?.ambiguous?'Отложить неподтверждённые фразы':issue?.bags?
        (issue.route || mixed?'Отложить неподтверждённые фразы':'Отложить фразы о багаже'):
        issue?.route?
        (mixed?'Отложить неподтверждённые фразы':'Отложить фразы о перелёте'):
        issue?.unconfirmed && !issue.obsolete?'Отложить неподтверждённые фразы':
        issue?.conflict && !issue.obsolete
        ? (item.confirmed?.facts.length===2?'Отложить неверное сравнение':'Отложить неподтверждённые фразы')
        : 'Отложить фразы с прежней ценой';
      if (park.textContent!==label) park.textContent=label;
      if (proposal && proposal.after===original(item.draft)) {
        if (inserted && valid() && suggestion.text===proposal.after) proposal.ghostOnly=true;
        else proposal=null;
      }
      park.hidden=correctionBox.hidden=!proposal;
      overwrite.hidden=!proposal || !item.previous;
      const phrases=proposal?.phrases||'';
      const range=proposal?.correction;
      // A delayed tap must never select the next issue after a correction.
      if (correct && (!range || previous.before!==proposal.before ||
          previous.correction.start!==range.start || previous.correction.end!==range.end)) {
        correct.remove();
        correct=null;
      }
      if (range && !correct) {
        correct=button('m3in-correct','Выделить в черновике',selectTerm);
        correctionBox.append(correct);
      }
      const start=range?.highlight ?? 0, end=start+(range?range.end-range.start:0);
      lead.data=phrases.slice(0,start);
      focusTerm.textContent=phrases.slice(start,end);
      tail.data=phrases.slice(end);
      history.hidden=!ready || !item.previous;
      if (history.hidden) history.open=false;
      const text=history.hidden?'':item.previous.draft.text;
      if (prior.textContent!==text) prior.textContent=text;
      undo.hidden=history.hidden || !canRestore();
    }
    const diff=el('table','m3in-diff');
    diff.hidden=true;
    const compare=button('m3in-only m3in-compare','Сравнить варианты',event=>{
      if (!active() || compare.hidden || event.detail>1) return;
      const facts=pair(trip.value());
      if (!facts || !diff.hidden) closeComparison();
      else {
        showDifferences(diff,facts);
        diff.hidden=false;
        compare.setAttribute('aria-expanded','true');
        compare.textContent='Показать полностью';
      }
      update();
    });
    function pair(quote) {
      const facts=item.confirmed?.facts;
      return quote && !changed && preview.hidden && trip.panel.hidden && facts?.length===2 ? facts : null;
    }
    function closeComparison() {
      diff.hidden=true;
      diff.replaceChildren();
      compare.setAttribute('aria-expanded','false');
      compare.textContent='Сравнить варианты';
    }
    compare.setAttribute('aria-expanded','false');
    function update() {
      const quote=trip.value();
      trip.update(!preview.hidden);
      compare.hidden=!pair(quote);
      if (compare.hidden && !diff.hidden) closeComparison();
      receipt.hidden=!quote || !preview.hidden || !diff.hidden;
      const summary=receipt.hidden?'':quote;
      if (receipt.textContent!==summary) receipt.textContent=summary;
      const quoteOnly=!preview.hidden && preview.textContent===quote;
      const hint=changed || !trip.panel.hidden?'':reminder(quoteOnly?'':field.value,!!quote);
      if (missed.textContent!==hint) missed.textContent=hint;
      missed.hidden=!hint;
      const available=preview.hidden && valid() && !field.value;
      idea.hidden=insert.hidden=!available;
      idea.textContent=available?suggestion.text:'';
      const ready=preview.hidden && !changed && quote!==null && trip.panel.hidden;
      clarify.hidden=!canClarify(quote);
      const revised=ready && item.revision;
      const issue=ready && inspect();
      confirmText.hidden=!ready || !needsReview();
      showPrices(ready,issue);
      verified.disabled=confirmText.hidden || !!issue;
      only.hidden=!ready || !quote || (!issue && !needsReview());
      const warning=!preview.hidden?'':changed?'Диалог изменился. Обновите переписку перед сверкой.':
        quote===null?'Подборка требует сверки. Подтвердите условия и срок действия цен.':
        issue?.ambiguous?'У вариантов одинаковое название. Укажите номер варианта или отложите фразу.':
        issue?.bags && (issue.route || issue.obsolete || issue.unconfirmed || issue.conflict)?
          'Сверьте багаж и другие условия в отмеченных фразах.':
        issue?.bags?
          (quote?'Сверьте багаж в отмеченных фразах. Проверьте вариант, направление, число мест и доплату.':
            'Подборка убрана. Сверьте условия багажа в тексте.'):
        issue?.route && (issue.obsolete || issue.unconfirmed || issue.conflict)?
          'Сверьте перелёт и суммы в отмеченных фразах.':
        issue?.route?
          (quote?'Дата или рейс в тексте не совпадают с подборкой. Проверьте вариант и направление.':
            'Подборка убрана. Сверьте даты и рейсы в тексте.'):
        issue?.unconfirmed && !issue.obsolete?
          (quote?'В тексте есть сумма, которой нет в расчёте.':'В тексте есть цена без подтверждённой подборки.')+
          (proposal?' Сверьте цену или отложите фразу.':' Сверьте цену.'):
        issue?.conflict && !issue.obsolete && !item.confirmed?
          'Подборка убрана. Сверьте сравнение в тексте.':
        issue?.conflict && !issue.obsolete && item.confirmed.facts.length===1?
          'В ответе только вариант '+item.confirmed.facts[0].number+' · '+rubles(item.confirmed.facts[0].total)+' за всех. '+
          (proposal?'Исправьте текст или отложите неподтверждённые фразы.':'Сверьте текст с выбранным вариантом.'):
        issue?.conflict && !issue.obsolete?'Сверьте текст. '+comparison(item.confirmed.facts)+(proposal?' Исправьте сравнение или отложите фразу.':' Исправьте сравнение.'):
        revised?revised.message+(issue?.obsolete?'\nВ тексте прежняя сумма. Исправьте её или уберите.':
          needsReview()?'\nСверьте суммы и выводы в своём тексте.':''):
        quote && field.value?'Сверьте суммы и выводы в своём тексте с подборкой.':
        review?'Сверьте ответ с последней репликой, условиями и полной ценой.':'';
      if (note.textContent!==warning) note.textContent=warning;
      note.hidden=!warning;
      check.disabled=changed || !trip.panel.hidden || quote===null || (!quote && !field.value.trim()) ||
        !!issue || (preview.hidden && needsReview() && !verified.checked);
      check.textContent=!preview.hidden?'К правке':quote && field.value?'Сверил текст · посмотреть':review?'Сверил · посмотреть':'Предпросмотр';
      visible.get(row)?.classList.toggle('m3in-has-draft',hasDraft(row));
    }
    const insert=button('','Вставить Ghost',()=>{
      if (!active() || !preview.hidden || field.value) return;
      if (!valid()) return update();
      verified.checked=false;
      field.value=suggestion.text;
      inserted=true;
      if (multiple) review=true;
      update();
      field.focus();
      field.setSelectionRange(field.value.length,field.value.length);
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
        if (inspect() || (needsReview() && !verified.checked)) return update();
        remember();
        preview.textContent=[field.value,quote].filter(Boolean).join('\n\n');
        preview.hidden=false;
        field.hidden=true;
      } else {
        edit();
        resume();
      }
      update();
    });
    // Only these questions may enter the alternate preview. Keep the draft
    // and calculation intact, including any unverified manual edits.
    function canClarify(quote) {
      return !changed && preview.hidden && trip.panel.hidden && (shortDate || acceptance || quote===null);
    }
    let dismissQuestions=null;
    const clarify=button('m3in-only','Уточнить без цены',event=>{
      if (!active() || clarify.hidden || event.detail>1 || !canClarify(trip.value())) return;
      remember();
      closeComparison();
      regular.hidden=true;
      const panel=el('section','m3in-clarify'), choices=el('div','');
      const answer=el('p','');
      answer.setAttribute('role','status');
      const here=()=>isCurrent() && !changed && body.contains(panel);
      const questions=[
        ['Даты','Какие даты вылета и возвращения вам подойдут?'],
        ['Туристы','Сколько человек поедет и сколько лет будет детям на момент поездки?'],
        ['Перелёт','Откуда удобнее вылетать и есть ли пожелания по рейсу?'],
        ['Багаж','Сколько мест багажа нужно на всех туда и обратно?']
      ];
      if (acceptance) questions.unshift(
        ['Отель или весь тур','Вы выбрали только отель или весь тур вместе с перелётом?'],
        ['Какой вариант','Какой вариант вам подходит?']
      );
      if (shortDate) questions.unshift(
        ['Вылет или возврат','Вы имеете в виду дату вылета или возвращения?'],
        ['Сравнить даты','Сравнить новые даты с прежними или заменить прежние?']
      );
      const selected=new Set();
      for (const [label,text] of questions) {
        const option=button('',label,event=>{
          if (!here() || event.detail>1) return;
          if (!selected.delete(text)) selected.add(text);
          option.setAttribute('aria-pressed',String(selected.has(text)));
          answer.textContent=[...selected].join('\n');
        });
        option.setAttribute('aria-pressed','false');
        choices.append(option);
      }
      dismissQuestions=()=>{
        panel.remove();
        selected.clear();
        answer.textContent='';
        panel.replaceChildren();
        regular.hidden=false;
        dismissQuestions=null;
      };
      const back=button('m3in-only','К черновику',event=>{
        if (!here() || event.detail>1) return;
        dismissQuestions();
        if (inserted && !valid()) sync(null);
        else update();
        resume();
      });
      panel.append(el('strong','','Что уточнить у туриста?'),choices,answer,back);
      body.append(panel);
      choices.firstChild.focus();
    });
    function leave() {
      dismissQuestions?.();
      closeComparison();
      verified.checked=false;
      remember();
      trip.close();
      edit();
      showPrices(false,false);
      missed.textContent=note.textContent=receipt.textContent=idea.textContent=field.value='';
    }
    regular.append(idea,insert,trip.toggle,trip.panel,compare,diff,receipt,note,clarify,correctionBox,overwrite,park,field,history,confirmText,only,preview,missed,check);
    body.append(regular);
    field.addEventListener('input',()=>{
      if (!active() || field.hidden) return;
      verified.checked=false;
      if (inserted && field.value===suggestion?.text) {
        // Undo back to the exact proposal is not a personal edit.
        delete item.draft;
        if (!valid()) return sync(null);
      } else if (field.value) {
        item.draft=manual(field.value,inserted?suggestion?.text:original(item.draft));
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
      suggestion=next;
      changed=stale;
      if (stale) {dismissQuestions?.();verified.checked=false;trip.close()}
      if (stale || (inserted && !valid())) {
        if (!item.draft) field.value='';
        inserted=false;
        review=!!item.draft;
        edit();
      }
      if (active()) update();
    }
    return {sync,restore,leave,destroy() {
      dismissQuestions?.();
      if (active()) leave();
      else trip.close();
      suggestion=null;
      closeComparison();
      showPrices(false,false);
      missed.textContent=note.textContent='';
      field.value=preview.textContent=receipt.textContent=idea.textContent='';
      body.replaceChildren();
    }};
  }
  function clearChat() {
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
    const text=row.preview,range=sourceRange(text,hit,query.length);
    if (!range) return;
    const {start,end}=range;
    const mark=el('mark','',text.slice(start,end));
    body.replaceChildren(text.slice(0,start),mark,text.slice(end));
    return mark;
  }
  function previewRow(row,item,opener) {
    cancelHold();
    if (closed || sheet || root.hidden || doc.hidden || !root.isConnected ||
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
    dialog.append(header,el('small','',channel[row.channel]),body);
    const actions=el('footer','m3in-person');
    if (row.reason && row.priority!=='recent') actions.append(el('small','',row.reason));
    actions.append(button('m3in-enter',selected===row?'К диалогу':'Открыть диалог',()=>{
      if (sheet?.dialog!==dialog || closed || busy || root.hidden || doc.hidden ||
          visible.get(row)!==item || !list.contains(item) || (connect && !doc.hasFocus())) return;
      dismissPreview();
      // A return to an open chat must not refresh it or reset its reading position.
      if (selected===row) {
        (chat.querySelector('.m3in-history') || chat).focus({preventScroll:true});
        return;
      }
      openRow(row,item);
      if (selected===row) chat.focus({preventScroll:true});
    }));
    dialog.append(actions);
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
    queuedOpen=null;
    dismissPreview();
    pendingQuery='';
    channelFilter.hidden=true;
    searchText.clear();
    visible.clear();
    lastFilter=previousFilter=missedPosition=null;
    rows=[];
    list.replaceChildren();
  }
  function wipe() {
    journeys.clear();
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
    if (closed || sheet || root.hidden || doc.hidden || visible.get(row)!==item || !list.contains(item)) return;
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
    reader.open(row);
  }
  // One way back to an interrupted answer. Use only the most recent
  // unfinished trip in the current admission. Never project draft text.
  function addReturnToDraft(header) {
    const from=selected;
    let key,number;
    for (const [id,set] of journeys) {
      if (id!==draftKey(from) && unfinished(set.items[set.index])) {
        key=id;
        number=set.index+1;
      }
    }
    if (!key) return;
    const target=rows.find(row=>draftKey(row)===key);
    if (!target?.name.trim() || target.name!==journeys.get(key).contact) return;
    const name=normalize(target.name);
    const namesake=row=>row.channel===target.channel && normalize(row.name)===name;
    if (namesake(header) || rows.some(row=>row!==target && namesake(row))) return;
    const resume=button('m3in-resume','',async event=>{
      if (closed || busy || sheet || event.detail>1 || root.hidden || doc.hidden ||
          selected!==from || !chat.contains(resume) || chat.querySelector('dialog[open]') ||
          (connect && !doc.hasFocus()) || !rows.includes(target) || !hasDraft(target)) return;
      // The chat must be read again through the existing session and ACL
      // checks. A later interaction cancels the request to focus its editor.
      const intent=new AbortController();
      try {
        for (const name of ['pointerdown','keydown','input']) {
          doc.addEventListener(name,()=>intent.abort(),{capture:true,signal:intent.signal});
        }
        visible.get(selected)?.setAttribute('aria-pressed','false');
        selected=target;
        visible.get(target)?.setAttribute('aria-pressed','true');
        pendingQuery='';
        if (!await reader.open(target) || intent.signal.aborted || closed || selected!==target ||
            sheet || root.hidden || doc.hidden || (connect && !doc.hasFocus()) ||
            doc.querySelector('.m3-menu[open]')) return;
        const focused=doc.activeElement;
        if (focused!==doc.body && focused!==chat && focused!==chat.querySelector('h2')) return;
        composer?.resume();
      } finally {intent.abort()}
    });
    resume.setAttribute('aria-haspopup','dialog');
    resume.append(el('span','','К черновику · '+target.name),el('small','',channel[target.channel]+' · Поездка '+number));
    chat.append(resume);
  }
  function createRow(row) {
    const item=button('m3in-row','',event=>{
      if (closed || sheet || root.hidden || doc.hidden || !list.contains(item) || !rows.includes(row)) return;
      // A filter can recreate the button during a read. Track the admitted row,
      // and ignore the second click even if the first response was immediate.
      if (selected===row) {
        if (rendered!==null && event.detail<=1 && (!connect || doc.hasFocus())) refreshSelected(false);
        return;
      }
      openRow(row,item);
    });
    item.setAttribute('aria-pressed',String(row===selected));
    const heading=el('span','m3in-person');
    heading.append(el('strong','',row.name||'Без имени'),el('small','',channel[row.channel]));
    item.append(heading,el('span','m3in-preview',row.preview||'Нет текста'));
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
    pendingQuery='';
    dismissPreview();
    list.querySelector('.m3in-return')?.classList.remove('m3in-return');
    const prior=lastFilter;
    lastFilter=filterRows(q,restore);
    const matches=lastFilter.found;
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
    notice.textContent=(!matches.length ? (selectedChannel || q?'Ничего не найдено. ':'Нет открытых диалогов. ') : '')+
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
    // Ghost follows the transcript, not a particular verified trip. Filter
    // before either the conversation or its composer sees the suggestion.
    if (view.ghost && amountIssue(view.ghost.text)) view={...view,ghost:null};
    // Keep the transcript, selection and keyboard focus on arrival and expiry.
    if (rendered===view.messages) {
      if (view.changed) {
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
    // The current contact name can be newer than the list projection.
    if (pendingQuery && normalize(view.header.name).includes(normalize(pendingQuery))) pendingQuery='';
    const head=el('header','m3in-head');
    head.id='m3in-contact';
    const back=button('m3in-back','‹ К списку',backToList);
    const name=el('h2','',view.header.name||'Без имени');
    name.tabIndex=-1;
    head.append(back,name,el('small','',channel[view.header.channel]));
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
      if (message.attachment) bubble.append(el('small','','Вложение'));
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
    addReturnToDraft(view.header);
    chat.append(footer);
    composer=addComposer(view,footer);
    if (earlier.length) layOutEarlier(history,earlier);
    history.scrollTop=history.scrollHeight;
    jumpState.update();
    if ((chatFocused || (page.matchMedia('(max-width: 700px)').matches
        && (doc.activeElement===doc.body || doc.activeElement===visible.get(selected))))
        && !doc.querySelector('.m3-menu[open]')) {
      (backFocused?back:name).focus({preventScroll:true});
    }
  }
  // Keep only the recovery reason across repeated blur/visibility clears.
  // Every clear still discards the conversation, list and search.
  let recovery=null;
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
      const query=composingList() ? lastFilter?.query ?? '' : normalize(search.value);
      if (rows.length) clearRows();
      rows=view.rows;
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
        if (item && !requested.preview) return openRow(row,item);
        if (item) previewRow(row,item,requested.more?item.nextElementSibling:item);
        else notice.textContent='Диалога больше нет в этом списке. '+notice.textContent;
      }
      chat.append(el('p','m3in-empty','Выберите диалог для просмотра'));
    } else {
      wipe();
      search.disabled=true;
      if (view.state==='unavailable') recovery='unavailable';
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
    reader=createManager3Reader({...source,present});
    unbind=bindManager3Lifetime(reader,sessionEvents,page);
    loadList();
  }
  function admitWhenActive() {
    if (closed || connecting || reader || root.hidden || doc.hidden || !doc.hasFocus()) return;
    connecting=true;
    page.removeEventListener('focus',admitWhenActive);
    notice.textContent='Проверяем доступ…';
    boundedManagerRead(lifetime,signal=>connect({signal})).then(start).catch(revoke);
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
    if (!busy && search.disabled) return; // Keep the existing pause or denial.
    recovery='offline';
    reader.clear();
  }
  function onVisibility() {
    if (!reader && doc.hidden) pause();
    else if (!doc.hidden) admitWhenActive();
  }
  function loadList(returningFrom) {
    if (closed || busy || !reader || root.hidden || doc.hidden || (connect && !doc.hasFocus())) return;
    anchor=selected?.id??null;
    selected=null;
    return reader.list('all',returningFrom);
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
  shell.addEventListener('keydown',event=>{
    if (closed || root.hidden || doc.hidden || event.defaultPrevented
        || event.isComposing || event.keyCode===229 || event.altKey || event.ctrlKey
        || event.metaKey || event.shiftKey || event.target!==doc.activeElement) return;
    const current=event.target;
    // A held Enter can outlive a fast read or follow focus back to the search opener.
    // Keep native repeat for moving between matches in the search field.
    if (event.key==='Enter' && event.repeat &&
        (sheet || current===reload || list.contains(current) || current.classList.contains('m3in-find-open')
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
      const control=entry=>current.classList.contains('m3in-more') ? entry?.lastElementChild : entry?.firstElementChild;
      switch (event.key) {
        case 'ArrowDown': target=control(current.parentElement.nextElementSibling); break;
        case 'ArrowUp': target=control(current.parentElement.previousElementSibling) || search; break;
        case 'Home': target=control(list.firstElementChild); break;
        case 'End': target=control(list.lastElementChild); break;
        case 'Escape':
          if (doc.querySelector('.m3-menu[open]')) return;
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
  // Switching to Ideas hides the panel without changing document.visibilityState.
  // Invalidate the selection even for hide + show within a single event loop turn.
  const panels=new MutationObserver(records=>{
    if (closed) return;
    if (root.hidden || records.some(change=>change.oldValue===null)) reader?.clear();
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
    panels.observe(root,{attributeFilter:['hidden'],attributeOldValue:true});
    // Changing scroll containers can strand keyboard focus outside the viewport.
    page.matchMedia('(max-height:420px)').addEventListener('change',()=>{
      if (closed || root.hidden || doc.hidden) return;
      const active=doc.activeElement;
      if (list.contains(active)) active.scrollIntoView({block:'nearest'});
    },{signal:lifetime.signal});
    stopWatch=watchManagerSession(page,revoke);
    sessionEvents.addEventListener('change',revoke);
    page.addEventListener('pagehide',revoke);
    if (connect) {
      page.addEventListener('focus',admitWhenActive);
      page.addEventListener('blur',pause);
      page.addEventListener('offline',onDisconnect);
      doc.addEventListener('visibilitychange',onVisibility);
      reload.disabled=search.disabled=true;
      notice.textContent='Просмотр приостановлен.';
      admitWhenActive();
    } else {
      start({currentSession,readInbox,readConversation});
    }
  } catch {
    revoke();
  }
  return revoke;
}
