(function(){
  'use strict';
  let W=null,S=null,$=null;
  let host=null,endpoint='post-context-api.php',active=null,sequence=0,bound=false;
  let trigger=null,overlay=null,content=null,closeButton=null,teaser=null,photoHint=null,sourceLink=null;
  const disclosures=new Map();
  function runtime(){W=window.WorkspaceV2;if(!W)return false;S=W.S;$=W.$;return !!S&&typeof $==='function'}
  function node(tag,className,text){const el=document.createElement(tag);if(className)el.className=className;if(text!==undefined)el.textContent=String(text);return el}
  function safePostUrl(value,platform){
    if(typeof value!=='string'||value.length>2048)return '';
    try{
      const url=new URL(value),hosts=platform==='max'?['max.ru']:platform==='telegram'?['t.me']:[];
      if(url.protocol!=='https:'||!hosts.includes(url.hostname.toLowerCase())||url.username||url.password||url.port||url.search||url.hash)return '';
      const path=url.pathname.replace(/\/$/,'');
      const alias=path.split('/')[1]||'';
      const publicMax=/^\/[A-Za-z0-9_]{1,191}\/[A-Za-z0-9_-]{1,191}$/.test(path)&&!['c','join','u','share','app','bot','web'].includes(alias.toLowerCase())&&!/_bot$/i.test(alias);
      const valid=platform==='max'?/^\/c\/-?[1-9][0-9]{0,19}\/[A-Za-z0-9_-]{1,191}$/.test(path)||publicMax:/^\/(?:c\/[0-9]+|[A-Za-z][A-Za-z0-9_]{3,31})\/[0-9]+\/?$/.test(url.pathname);
      return valid?url.href:'';
    }catch{return ''}
  }
  function safeMediaUrl(value,conversationId,entryId){
    if(!Number.isSafeInteger(conversationId)||conversationId<=0||!Number.isSafeInteger(entryId)||entryId<=0)return '';
    const expected='/manager/post-context-media.php?conversation_id='+conversationId+'&entry_id='+entryId+'&attachment=0';
    return typeof value==='string'&&value===expected?value:'';
  }
  function moscowTime(value){
    const input=String(value||'');
    if(!input)return '';
    if(window.ManagerTime?.parse?.(input))return window.ManagerTime.format(input,{year:true})+' МСК';
    // Registry SQL timestamps are UTC; an explicit zone is preserved.
    if(!/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?(?:Z|[+-]\d{2}:?\d{2})?$/.test(input))return '';
    const normalized=input.replace(' ','T')+(/(?:Z|[+-]\d{2}:?\d{2})$/.test(input)?'':'Z');
    const date=new Date(normalized);if(!Number.isFinite(date.getTime()))return '';
    return new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',year:'numeric',day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'}).format(date)+' МСК';
  }
  function capture(conversation){
    if(!S)return null;
    const id=Number(S.current||0),managerId=Number(S.manager?.id||0);
    if(S.authExpired||!id||!managerId||Number(conversation?.id)!==id||Number(S.detail?.conversation?.id)!==id)return null;
    const authGeneration=S.authGeneration,openGeneration=window.WorkspaceV2Conversation?.getOpenGeneration?.()??0;
    const repair=conversation.repair_context,entryCode=typeof repair?.entry_code==='string'?repair.entry_code:'';
    const lastMessageId=Array.isArray(S.detail?.messages)?S.detail.messages.reduce((last,message)=>Math.max(last,Number(message.id)||0),0):0;
    return {id,managerId,authGeneration,openGeneration,channel:conversation.channel==='telegram'?'telegram':'max',key:[managerId,authGeneration,id,openGeneration,String(conversation.last_message_at||''),entryCode,lastMessageId].join(':')};
  }
  function canonicalReadFailed(){
    return ['conversationLoadStatus','conversationRefreshStatus'].some(id=>{
      const status=$?.(id);return !!status&&status.classList.contains('error')&&!status.classList.contains('hidden')&&!!String(status.textContent||'').trim();
    });
  }
  function current(context){const now=capture(S.detail?.conversation);return !!now&&now.key===context.key&&active?.key===context.key}
  function rememberDisclosures(){
    if(!host||!active)return;
    host.querySelectorAll('details[data-post-disclosure]').forEach(el=>{
      const key=active.managerId+':'+active.id+':'+el.dataset.postDisclosure;
      disclosures.delete(key);disclosures.set(key,{open:el.open,top:el.querySelector('.postContextText')?.scrollTop||0});
    });
    while(disclosures.size>80)disclosures.delete(disclosures.keys().next().value);
  }
  function disclosure(key,label,context){
    const el=node('details','postContextDisclosure');el.dataset.postDisclosure=key;
    el.appendChild(node('summary','',label));
    const saved=disclosures.get(context.managerId+':'+context.id+':'+key);el.open=saved?.open===true;
    return {el,top:saved?.top||0};
  }
  function hydratePhotos(){
    if(!overlay||overlay.hidden)return;
    content.querySelectorAll('img').forEach(el=>{if(el.dataset.postMediaSrc&&!el.src)el.src=el.dataset.postMediaSrc});
  }
  function sizeOverlay(){
    if(!overlay||overlay.hidden||typeof host.getBoundingClientRect!=='function')return;
    // The panel is positioned over the transcript, outside flex layout. Keep
    // its close button and scroll body inside the visible conversation area.
    const strip=host.getBoundingClientRect(),zone=$('conversationZone')?.getBoundingClientRect?.(),viewport=window.visualViewport;
    const viewportBottom=viewport?.height?viewport.offsetTop+viewport.height:Number(window.innerHeight)||Infinity;
    const composer=$('composer')?.getBoundingClientRect?.();
    const replyTop=composer?.height>0?composer.top:Infinity;
    const upper=Math.max(zone?.top||0,viewport?.offsetTop||0)+6;
    const lower=Math.min(viewportBottom,zone?.bottom||Infinity,replyTop)-6;
    // At keyboard height there may be less than a dialog header below the strip.
    // Use the visible conversation above the composer instead of imposing a
    // minimum height that would cover the reply. Keep the close control intact.
    const preferredTop=strip.bottom+4;
    const top=lower-preferredTop>=80?preferredTop:upper;
    const available=Math.max(0,lower-top);
    overlay.style.top=(top-strip.top)+'px';
    overlay.style.maxHeight=Math.min(540,available)+'px';
  }
  function closeOverlay({restoreFocus=true}={}){
    if(!overlay)return;
    const ownedFocus=overlay.contains?.(document.activeElement)===true;
    overlay.hidden=true;trigger?.setAttribute('aria-expanded','false');
    if(active)active.viewOpen=false;
    if(restoreFocus&&ownedFocus&&!host.hidden)trigger?.focus?.({preventScroll:true});
  }
  function openOverlay(){
    if(!active||!current(active)||host.hidden)return;
    active.viewOpen=true;overlay.hidden=false;trigger.setAttribute('aria-expanded','true');
    hydratePhotos();sizeOverlay();closeButton.focus?.({preventScroll:true});
  }
  function ensureFrame(){
    if(trigger&&trigger.parentElement===host)return;
    trigger=node('button','postContextToggle');trigger.type='button';
    trigger.setAttribute('aria-haspopup','dialog');trigger.setAttribute('aria-expanded','false');trigger.setAttribute('aria-controls','conversationPostContextDialog');
    if(!document.body.classList.contains('manager2'))trigger.appendChild(node('span','postContextLabel','Пост клиента'));
    trigger.setAttribute('aria-label','Открыть исходный пост обращения');
    photoHint=node('span','postContextPhotoHint','▧');photoHint.hidden=true;photoHint.setAttribute('aria-hidden','true');trigger.appendChild(photoHint);
    teaser=node('span','postContextTeaser');trigger.appendChild(teaser);
    const arrow=node('span','postContextArrow','›');arrow.setAttribute('aria-hidden','true');trigger.appendChild(arrow);
    overlay=node('section','postContextOverlay');overlay.id='conversationPostContextDialog';overlay.hidden=true;
    overlay.setAttribute('role','dialog');overlay.setAttribute('aria-modal','false');overlay.setAttribute('aria-labelledby','conversationPostContextDialogTitle');
    const head=node('div','postContextOverlayHead'),title=node('strong','postContextOverlayTitle','Исходный пост');title.id='conversationPostContextDialogTitle';head.appendChild(title);
    closeButton=node('button','postContextClose','×');closeButton.type='button';closeButton.setAttribute('aria-label','Закрыть пост клиента');head.appendChild(closeButton);
    content=node('div','postContextOverlayContent');overlay.appendChild(head);overlay.appendChild(content);
    sourceLink=node('a','postContextQuickLink','Открыть пост');sourceLink.hidden=true;sourceLink.target='_blank';sourceLink.rel='noopener noreferrer';
    host.replaceChildren(trigger,sourceLink,overlay);
    trigger.addEventListener('click',()=>{if(overlay.hidden)openOverlay();else closeOverlay()});
    closeButton.addEventListener('click',()=>closeOverlay());
  }
  function replaceContent(...children){
    const ownedFocus=content?.contains?.(document.activeElement)===true;
    content.replaceChildren(...children);
    // Refreshing the post must never move focus out of the answer/search field.
    if(ownedFocus&&!overlay.hidden)closeButton.focus?.({preventScroll:true});
  }
  function labels(repair){
    overlay.querySelector('.postContextOverlayTitle').textContent=repair?'Контекст ремонта':'Исходный пост';
    host.setAttribute('aria-label',repair?'Контекст перехода клиента':'Исходная публикация клиента');
    trigger.setAttribute('aria-label',repair?'Открыть контекст ремонта':'Открыть исходный пост обращения');
    closeButton.setAttribute('aria-label',repair?'Закрыть контекст ремонта':'Закрыть пост клиента');
  }
  function notice(text,kind){
    if(!host)return;
    ensureFrame();labels(false);
    sourceLink.hidden=true;sourceLink.href='';host.dataset.hasQuickLink='false';
    host.hidden=false;host.dataset.state=kind;host.setAttribute('aria-busy',kind==='loading'?'true':'false');
    const status=node('div','postContextNotice'+(kind==='error'?' isError':''),text);status.setAttribute('role','status');
    teaser.textContent=kind==='loading'?'Загрузка…':text;photoHint.hidden=true;
    trigger.title=text;replaceContent(status);
    overlay.hidden=active?.viewOpen!==true;trigger.setAttribute('aria-expanded',overlay.hidden?'false':'true');sizeOverlay();
  }
  function clear({forget=false}={}){
    sequence++;rememberDisclosures();active=null;
    if(forget)disclosures.clear();
    if(host){if(host.children.length)host.replaceChildren();host.hidden=true;host.removeAttribute('aria-busy');host.dataset.state='idle';host.dataset.hasQuickLink='false'}
    trigger=overlay=content=closeButton=teaser=photoHint=sourceLink=null;
  }
  function entryMarkup(entry,context,previous=false){
    const card=node('section',previous?'postContextPrevious':'postContextCard');
    if(entry?.unavailable===true||entry?.available===false){card.appendChild(node('div','postContextNotice','Исходный пост этого обращения недоступен.'));return card}
    const head=node('div','postContextHead'),identity=node('div','postContextIdentity');
    if(previous)identity.appendChild(node('div','postContextEyebrow','Предыдущее обращение по посту'));
    identity.appendChild(node('div','postContextTitle',String(entry.title||'Публикация').slice(0,300)));
    const platform=entry.platform==='max'?'MAX':entry.platform==='telegram'?'Telegram':'';
    const channel=String(entry.channel_name||'').trim();
    const entered=moscowTime(entry.entered_at);
    identity.appendChild(node('div','postContextMeta',[channel,platform,entered?'Вход '+entered:''].filter(Boolean).join(' · ')));
    const source=String(entry.source_name||entry.source_key||'').trim().slice(0,191),publication=Number(entry.publication_id);
    const sourceParts=[source?'Источник: '+source:'',Number.isSafeInteger(publication)&&publication>0?'Публикация №'+publication:''].filter(Boolean);
    if(sourceParts.length)identity.appendChild(node('div','postContextMeta postContextSource',sourceParts.join(' · ')));
    const media=safeMediaUrl(entry.media_url,context.id,Number(entry.entry_id));
    if(media){
      const preview=node('a','postContextThumbLink');preview.href=media;preview.target='_blank';preview.rel='noopener noreferrer';preview.setAttribute('aria-label','Открыть фото из публикации');
      const image=node('img','postContextThumb');image.dataset.postMediaSrc=media;image.alt='Фото из публикации';image.loading='lazy';image.decoding='async';image.referrerPolicy='no-referrer';
      image.addEventListener('error',()=>{if(current(context)&&preview.parentElement===head){preview.replaceChildren(node('span','postContextPhotoFallback','Фото недоступно'));preview.removeAttribute('href')}});
      preview.appendChild(image);head.appendChild(preview);
    }
    head.appendChild(identity);
    const url=safePostUrl(entry.post_url,entry.platform);
    if(url){const link=node('a','postContextOriginal','Открыть пост');link.href=url;link.target='_blank';link.rel='noopener noreferrer';head.appendChild(link)}
    card.appendChild(head);
    const version=Number(entry.version_number||0),label='Условия и цены из публикации'+(version>0?' · версия '+version:'');
    const detail=disclosure('entry-'+String(entry.entry_id),label,context);
    const text=node('div','postContextText',entry.text?String(entry.text):'Текст публикации не сохранён.');
    // Rich post markup is intentionally displayed as literal text. Provider media
    // stays in the original post until an authorized protected viewer is available.
    text.dataset.postScrollTop=String(detail.top);detail.el.appendChild(text);card.appendChild(detail.el);
    if(!media&&Number(entry.media_count||0)>0)card.appendChild(node('div','postContextMediaHint','Фото и вложения — в оригинальном посте'));
    return card;
  }
  function repairContext(value){
    return value&&typeof value==='object'&&!Array.isArray(value)
      &&Number.isSafeInteger(value.event_id)&&value.event_id>0
      &&typeof value.model==='string'&&value.model.length<=160
      &&typeof value.service==='string'&&value.service.length<=240
      &&typeof value.reply?.text==='string'&&value.reply.text.length>0&&value.reply.text.length<=8192
      &&['pending','attempted','delivered','unknown','suppressed','rejected'].includes(value.reply.state)?value:null;
  }
  function repairTitle(entry){return [entry.model,entry.service].filter(Boolean).join(' · ')||'Консультация по ремонту'}
  function repairMarkup(entry,context){
    const card=node('section','postContextCard postContextRepair');
    card.appendChild(node('div','postContextEyebrow','Контекст перехода'));
    const head=node('div','postContextHead'),identity=node('div','postContextIdentity');
    identity.appendChild(node('div','postContextTitle',repairTitle(entry)));
    identity.appendChild(node('div','postContextMeta','Выбрано при переходе. Уточнения клиента — в переписке.'));head.appendChild(identity);
    const url=safePostUrl(entry.post_url,context.channel);
    if(url){const link=node('a','postContextOriginal','Открыть пост');link.href=url;link.target='_blank';link.rel='noopener noreferrer';head.appendChild(link)}
    card.appendChild(head);
    if(!url)card.appendChild(node('div','postContextMeta','Ссылка на публикацию недоступна.'));
    const state=entry.reply.state;
    const telegramStatuses={
      pending:'Бот ещё не отправил ответ',
      attempted:'Нет сохранённого результата попытки отправки',
      rejected:'Telegram отклонил ответ бота',
    };
    const refusal={
      blocked:'Клиент заблокировал бота. Связаться можно по другому каналу.',
      connection_unavailable:'Telegram отклонил подключение бота',
    };
    const reason=state==='rejected'&&(entry.reply.reason==='blocked'||entry.reply.reason==='connection_unavailable')?refusal[entry.reply.reason]:null;
    const status=(context.channel==='telegram'?(reason||telegramStatuses[state]):null)
      ||(state==='delivered'?'Отправка подтверждена':state==='suppressed'?'Ответ не отправлен':'Отправка ответа не подтверждена');
    card.appendChild(node('div','postContextMeta',status));
    const detail=disclosure('repair-event-'+entry.event_id,'Сохранённый первый ответ бота',context);
    const text=node('div','postContextText',entry.reply.text);text.dataset.postScrollTop=String(detail.top);
    detail.el.appendChild(text);card.appendChild(detail.el);return card;
  }
  function render(context,payload){
    if(!host||!current(context))return;
    rememberDisclosures();ensureFrame();host.hidden=false;host.dataset.state='ready';host.setAttribute('aria-busy','false');
    // Only the authorized project detail identifies a repair business. Never infer it from a name or message.
    const apple=!!document.body.classList.contains('manager2')&&S.detail?.conversation?.project_key==='appleservice39';
    const latest=payload?.current,history=Array.isArray(payload.history)?payload.history.slice(0,4):[],repair=repairContext(payload?.repair);
    const funnel=payload?.funnel&&safePostUrl(payload.funnel.post_url,'max')?payload.funnel:null;
    labels(!!repair);
    if(!latest&&!history.length&&!repair&&!funnel){
      if(apple){
        // A missing trusted entry is a real state for a repair manager, not a hidden blank area.
        // It does not imply an organic visit, an advertising click, or a broken provider link.
        host.dataset.state='unknown';sourceLink.hidden=true;sourceLink.href='';host.dataset.hasQuickLink='false';
        teaser.textContent='Источник обращения не определён';trigger.title=teaser.textContent;photoHint.hidden=true;
        replaceContent(node('div','postContextNotice','Исходный пост этого обращения не подтверждён. Рекламный визит не установлен.'));
        overlay.hidden=active.viewOpen!==true;trigger.setAttribute('aria-expanded',overlay.hidden?'false':'true');sizeOverlay();return;
      }
      // Ordinary/legacy dialogues have no publication entry. Keep the optional
      // panel absent without discarding the completed read/deduplication key.
      host.replaceChildren();host.hidden=true;host.dataset.state='empty';trigger=overlay=content=closeButton=teaser=photoHint=sourceLink=null;active.viewOpen=false;return;
    }
    const items=[];
    if(funnel){
      const card=node('section','postContextCard');card.appendChild(node('div','postContextTitle',String(funnel.title||'Публикация клиента')));
      const link=node('a','postContextOriginal postContextLink','Открыть публикацию в MAX');link.href=safePostUrl(funnel.post_url,'max');link.target='_blank';link.rel='noopener noreferrer';card.appendChild(link);
      const states={matched:'Найден связанный рекламный визит',ambiguous:'Найдено несколько визитов: источник конверсии требует уточнения',history_limit:'История визитов требует уточнения',unattributed:'Связанный рекламный визит не найден'};
      card.appendChild(node('p','postContextNotice',states[funnel.attribution_state]||'Рекламный источник не определён'));items.push(card);
    }
    if(repair)items.push(repairMarkup(repair,context));
    if(latest?.unavailable===true||latest?.available===false){const unavailable=node('div','postContextNotice isError','Исходный пост этого обращения недоступен.');unavailable.setAttribute('role','status');items.push(unavailable)}
    else if(latest)items.push(entryMarkup(latest,context));
    if(history.length){
      const older=disclosure('history','Предыдущие обращения · '+history.length,context);older.el.classList.add('postContextHistory');
      const list=node('div','postContextHistoryList');history.forEach(entry=>list.appendChild(entryMarkup(entry,context,true)));
      older.el.appendChild(list);items.push(older.el);
    }
    const available=latest&&latest.unavailable!==true&&latest.available!==false;
    const title=available?String(latest.title||'').trim():'';
    const snippet=available?String(latest.text||'').replace(/\s+/g,' ').trim():'';
    const description=repair?repairTitle(repair):funnel?String(funnel.title||'Публикация клиента'):available?(title&&title!=='Публикация'?title:snippet||'Открыть условия публикации'):'Последний пост недоступен';
    if(apple){
      // A permalink is shown only when the protected endpoint returned a verified publication.
      // Native post context and paid advertising attribution are never treated as synonyms.
      const url=repair?safePostUrl(repair.post_url,context.channel):funnel?safePostUrl(funnel.post_url,'max'):
        available?safePostUrl(latest.post_url,latest.platform):'';
      sourceLink.hidden=!url;sourceLink.href=url||'';host.dataset.hasQuickLink=url?'true':'false';
      teaser.textContent=(repair||funnel||available)?(url?'Источник: ':'Контекст входа: ')+description:'Источник обращения не определён';
    }else{
      sourceLink.hidden=true;sourceLink.href='';host.dataset.hasQuickLink='false';teaser.textContent=description;
    }
    trigger.title=teaser.textContent;photoHint.hidden=!(available&&Number(latest.media_count||0)>0);
    replaceContent(...items);
    overlay.hidden=active.viewOpen!==true;trigger.setAttribute('aria-expanded',overlay.hidden?'false':'true');hydratePhotos();sizeOverlay();
    host.querySelectorAll('.postContextText').forEach(el=>{el.scrollTop=Number(el.dataset.postScrollTop||0)});
  }
  function sync(conversation){
    if(!runtime())return Promise.resolve(false);
    conversation=conversation||S.detail?.conversation;
    // Canonical polling can retain the old detail while revoking its access.
    // Its fresh read error therefore invalidates this optional presentation too.
    if(canonicalReadFailed()){clear();return Promise.resolve(false)}
    const context=capture(conversation);
    if(!context){clear({forget:S.authExpired||!S.manager?.id});return Promise.resolve(false)}
    if(active?.managerId!==undefined&&active.managerId!==context.managerId)clear({forget:true});
    if(active?.key===context.key)return active.pending||Promise.resolve(active.ready===true);
    const sameClient=active?.managerId===context.managerId&&active?.id===context.id&&active?.authGeneration===context.authGeneration;
    const viewOpen=sameClient&&active?.viewOpen===true;
    rememberDisclosures();if(!sameClient)clear();const attempt=++sequence;
    active={...context,ready:false,viewOpen};notice('Загружаем исходный пост…','loading');
    const pending=(async()=>{
      try{
        // Canonical workspace transport owns cookies, CSRF and login recovery.
        if(typeof W.request!=='function'){notice('Не удалось загрузить исходный пост. Обновите диалог, чтобы повторить.','error');return false}
        const json=await W.request(endpoint,'detail',{conversation_id:context.id});
        if(attempt!==sequence||!current(context))return false;
        if(json?.ok!==true||Number(json.conversation_id)!==context.id||!json.context||typeof json.context!=='object'){
          notice([403,404].includes(json?.http_status)?'Пост недоступен для этого диалога.':'Не удалось загрузить исходный пост. Обновите диалог, чтобы повторить.','error');return false;
        }
        active.ready=true;render(context,json.context);return true;
      }catch(error){if(attempt===sequence){if(S.authExpired)clear({forget:true});else if(current(context))notice('Не удалось загрузить исходный пост. Обновите диалог, чтобы повторить.','error')}return false}
      finally{if(attempt===sequence&&active)active.pending=null}
    })();
    active.pending=pending;return pending;
  }
  function init(options={}){
    if(!runtime())return false;
    endpoint=options.endpoint||endpoint;
    if(options.container)host=options.container;
    if(!host){const head=$('conversationZone')?.querySelector('.conversationHead');if(!head)return false;host=node('div','postContext');host.id='conversationPostContext';host.hidden=true;head.insertAdjacentElement('afterend',host)}
    host.classList.add('postContext');host.setAttribute('aria-label','Исходная публикация клиента');
    if(!bound){
      bound=true;
      // Opening a conversation and recovering access still update the original
      // workspace surfaces. A successful background read has its own signal.
      window.addEventListener('manager-conversation-refreshed',()=>{void sync()});
      if(typeof MutationObserver==='function'){
        const observer=new MutationObserver(records=>{
          if(S.authExpired||!S.manager?.id){clear({forget:true});return}
          const identity=capture(S.detail?.conversation);
          if(active&&(!identity||identity.managerId!==active.managerId||identity.authGeneration!==active.authGeneration))clear({forget:!identity||identity?.managerId!==active?.managerId});
          if(canonicalReadFailed()){clear();return}
          const status=$('conversationLoadStatus');
          const loadChanged=records.some(r=>r.target===status||Array.from(r.addedNodes||[]).includes(status));
          if(loadChanged){if(status?.classList.contains('loading')||status?.classList.contains('error'))clear();return}
          if(records.some(r=>r.target===$('conversationTitle')))void sync();
        });
        if($('conversationZone'))observer.observe($('conversationZone'),{attributes:true,attributeFilter:['class'],childList:true,subtree:true});
        observer.observe(document.body,{attributes:true,attributeFilter:['class'],childList:true});
      }
      window.addEventListener('pagehide',()=>clear({forget:true}));
      window.addEventListener('resize',sizeOverlay);
      window.visualViewport?.addEventListener('resize',sizeOverlay);
      window.visualViewport?.addEventListener('scroll',sizeOverlay);
      window.addEventListener('pointerdown',event=>{if(overlay&&!overlay.hidden&&!host.contains?.(event.target))closeOverlay({restoreFocus:false})});
      window.addEventListener('keydown',event=>{if(event.key==='Escape'&&overlay&&!overlay.hidden){const ownedFocus=overlay.contains?.(document.activeElement)===true;closeOverlay();if(ownedFocus)event.preventDefault?.()}});
    }
    void sync();return true;
  }
  window.WorkspaceV2PostContext={init,sync,clear,safePostUrl,safeMediaUrl,moscowTime};
})();
