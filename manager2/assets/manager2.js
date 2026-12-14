(function(){
  'use strict';
  const W=window.WorkspaceV2;
  if(!W||!document.body.classList.contains('manager2'))return;
  const {$,S,esc}=W;
  const disclosures=new Map();
  let section='dialogues',navigationGeneration=0,notificationOpener=null,clientCardOpener=null,clientCardConversation=0;
  let conversationMenu=null,conversationMenuActions=null,conversationMenuHistory=null;
  const conversationToolButtons=[];
  let initialInboxSearchSynced=false;
  let moreNavigationReady=false;
  const moreHomes=new Map();
  let lastTabSelection='',headerPinContext='';
  let navigationIdentity='',salesScope='mine',salesStage='',salesTask='',salesOutcome='open',salesProject='*',salesLayout='list',salesCatalog='';
  function disclosure(key,label,conversationId=Number(S.current||0)){
    const el=document.createElement('details');
    el.dataset.m2Disclosure=key;el.dataset.conversationId=String(conversationId);
    const summary=document.createElement('summary');summary.textContent=label;el.appendChild(summary);
    el.open=disclosures.get(conversationId+':'+key)===true;
    return el;
  }
  document.addEventListener('toggle',e=>{
    const el=e.target;
    if(!(el instanceof HTMLDetailsElement)||!el.dataset.m2Disclosure)return;
    const key=el.dataset.conversationId+':'+el.dataset.m2Disclosure;
    disclosures.delete(key);disclosures.set(key,el.open);
    while(disclosures.size>100)disclosures.delete(disclosures.keys().next().value);
  },true);
  function selectionEditorEntry(){
    const entry=document.querySelector('meta[name="selection-editor-entry"]')?.content;
    return entry==='https://tours.anytoour.ru/editor.php'?entry:'';
  }
  function selectionAvailable(c=S.detail?.conversation){
    const conversation=S.detail?.conversation,id=Number(S.current),manager=Number(S.manager?.id||0);
    return !S.authExpired&&Number.isSafeInteger(manager)&&manager>0&&Number.isSafeInteger(id)&&id>0&&Number(c?.id)===id&&Number(conversation?.id)===id&&conversation.request_kind==='travel'&&window.WorkspaceV2Conversation?.hasReadAccess?.()===true;
  }
  function selectionNavigationContext(){
    const owner=window.WorkspaceV2Conversation;
    if(!selectionAvailable()||owner?.canNavigateMessages?.()!==true)return null;
    const target=owner.captureReplyContext?.(),conversation=S.detail?.conversation;
    if(!target||!Number.isSafeInteger(target.managerId)||target.managerId<=0||!Number.isSafeInteger(target.conversationId)||target.conversationId<=0)return null;
    if(target.managerId!==Number(S.manager?.id)||target.conversationId!==Number(S.current)||target.conversationId!==Number(conversation?.id)||target.authGeneration!==S.authGeneration||target.openGeneration!==owner.getOpenGeneration?.())return null;
    return target;
  }
  function installSelectionLoader(){
    // The workspace owns only a lightweight launcher. Data, recovery and writes
    // remain in the sealed editor and its canonical host adapter.
    if(window.WorkspaceV2TourSelection)return;
    const names=['script','host','style'];
    const refs=names.map(name=>document.querySelector('meta[name="m2-selection-'+name+'"]')?.content||'');
    if(!refs.some(Boolean))return; // Older cached shells retain their own host.
    let editor=null,loading=null,generation=0,prompt=null,returnFocus=null,promptTarget=null;
    const assets=new Map();
    let intent=(()=>{const u=new URL(location.href),value=u.searchParams.get('selection'),owner=u.searchParams.get('collector_actor');if(u.searchParams.getAll('selection').length!==1||u.searchParams.getAll('collector_actor').length!==1||!/^\d+$/.test(value||'')||!/^\d+$/.test(owner||''))return null;const conversation=Number(value),manager=Number(owner);return Number.isSafeInteger(conversation)&&conversation>0&&String(conversation)===value&&Number.isSafeInteger(manager)&&manager>0&&String(manager)===owner&&u.hash==='#conversation='+value?{conversation,manager}:null})();
    const actor=()=>S.authExpired?0:Number(S.manager?.id||0);
    const capture=(c=S.detail?.conversation)=>({actor:actor(),conversation:Number(c?.id||0),auth:Number(S.authGeneration||0),open:Number(window.WorkspaceV2Conversation?.getOpenGeneration?.()||0)});
    const current=target=>{const now=capture();return selectionAvailable()&&!!target&&target.actor>0&&target.conversation>0&&target.actor===now.actor&&target.conversation===now.conversation&&target.conversation===Number(S.current)&&target.auth===now.auth&&target.open===now.open};
    const canOpen=selectionAvailable,canStart=c=>canOpen(c)&&window.WorkspaceV2Conversation?.canNavigateMessages?.()===true;
    const launcher=()=>document.querySelector(window.matchMedia('(max-width:740px)').matches?'.m2ConversationMenu>div':'.conversationTitleRow');
    function clearIntent(){intent=null;const u=new URL(location.href);u.searchParams.delete('selection');u.searchParams.delete('collector_actor');history.replaceState(history.state,'',u.pathname+u.search+u.hash)}
    function assetUrls(){
      const files=['workspace-v2-tour-selection.js','workspace-v2-tour-selection-host.js','workspace-v2-tour-selection.css'],packed=['editor.js','manager2-host.js','editor.css'];
      let bundle=null;
      return refs.map((value,index)=>{
        if(!value)throw new Error('selection_assets_unavailable');
        const url=new URL(value,document.baseURI);
        if(url.origin!==location.origin||url.username||url.password||url.hash)throw new Error('selection_asset_origin');
        const keys=[...url.searchParams.keys()];
        if(url.pathname==='/manager/assets/'+files[index]&&keys.length===1&&keys[0]==='v'&&/^\d+$/.test(url.searchParams.get('v')||'')){
          if(bundle!==null&&bundle!=='workspace')throw new Error('selection_asset_bundle');
          bundle='workspace';return url.href;
        }
        if(url.pathname!=='/manager/tour-selection-editor.php'||keys.length!==2||new Set(keys).size!==2||!keys.includes('asset')||!keys.includes('package')||url.searchParams.get('asset')!==packed[index]||!/^[a-f0-9]{64}$/.test(url.searchParams.get('package')||''))throw new Error('selection_asset_path');
        const packageId=url.searchParams.get('package');
        if(bundle!==null&&bundle!==packageId)throw new Error('selection_asset_bundle');
        bundle=packageId;return url.href;
      });
    }
    function asset(kind,url){
      if(assets.has(url))return assets.get(url);
      const promise=new Promise((resolve,reject)=>{
        const node=document.createElement(kind==='style'?'link':'script');
        if(kind==='style'){node.rel='stylesheet';node.href=url}else{node.src=url;node.async=false}
        node.onload=()=>resolve();
        node.onerror=()=>{assets.delete(url);node.remove();reject(new Error('selection_asset_network'))};
        // Keep the original stylesheet precedence when the editor arrives later.
        const presentation=kind==='style'?document.querySelector('link[data-manager2-style],link[href^="/manager2/assets/manager2.css?"]'):null;
        if(presentation?.parentNode===document.head)document.head.insertBefore(node,presentation);else document.head.appendChild(node);
      });
      assets.set(url,promise);return promise;
    }
    function ensureEditor(){
      if(editor)return Promise.resolve(editor);
      if(loading)return loading;
      loading=(async()=>{
        const urls=assetUrls();
        await Promise.all([asset('style',urls[2]),asset('script',urls[0])]);
        const previous=window.WorkspaceV2TourSelection;
        await asset('script',urls[1]);
        const value=window.WorkspaceV2TourSelection;
        if(value===previous||!value||!['sync','activate','suspend','open','close'].every(name=>typeof value[name]==='function'))throw new Error('selection_host_unavailable');
        editor=value;window.WorkspaceV2TourSelection=api;window.removeEventListener('resize',onResize);return value;
      })().catch(error=>{if(error.message==='selection_asset_network')loading=null;throw error});
      return loading;
    }
    function closePrompt(){if(prompt?.open)prompt.close()}
    function cancel(){generation++;closePrompt()}
    function showPrompt(c,target){
      if(!prompt){
        prompt=document.createElement('dialog');prompt.id='m2SelectionLoading';prompt.className='m2Dialog';prompt.setAttribute('aria-labelledby','m2SelectionLoadingTitle');
        prompt.innerHTML='<div class="m2DialogHead"><h2 id="m2SelectionLoadingTitle">Подборка туров</h2></div><p id="m2SelectionLoadingStatus" role="status" aria-live="polite"></p><div class="m2SelectionLoadActions"><button id="m2SelectionRetry" class="actionBtn" type="button" hidden>Повторить</button><button id="m2SelectionCancel" class="actionBtn" type="button">Отмена</button></div>';
        document.body.appendChild(prompt);
        $('m2SelectionCancel').onclick=cancel;
        prompt.addEventListener('cancel',event=>{event.preventDefault();cancel()});
        prompt.addEventListener('close',()=>{if(!prompt.open&&current(promptTarget)&&!document.querySelector('#tourSelectionDialog[open]')&&returnFocus?.isConnected)returnFocus.focus({preventScroll:true})});
      }
      promptTarget=target;returnFocus=$('tourSelectionOpen')?.closest('details')?.querySelector('summary')||$('tourSelectionOpen');
      $('m2SelectionLoadingStatus').textContent='Открываем редактор…';$('m2SelectionRetry').hidden=true;
      $('m2SelectionRetry').onclick=()=>{if(current(target))void open(c)};
      if(!prompt.open)prompt.showModal();
    }
    async function open(c){
      const target=capture(c);if(!canStart(c)||!current(target))return;
      const token=++generation;
      if(editor){closePrompt();return editor.open(S.detail.conversation)}
      showPrompt(c,target);
      let timeout;
      try{
        // Timeout never retries or removes an uncertain script. A later user
        // action awaits the same in-flight load; known network failures retry
        // only the missing asset after that explicit action.
        const value=await Promise.race([ensureEditor(),new Promise((_,reject)=>{timeout=setTimeout(()=>reject(new Error('selection_load_timeout')),15000)})]);
        if(token!==generation||!current(target))return;
        if(!canStart(c)){closePrompt();return}
        closePrompt();value.sync(S.detail.conversation);return value.open(S.detail.conversation);
      }catch(error){
        if(token!==generation||!current(target))return;
        if(!canStart(c)){closePrompt();return}
        $('m2SelectionLoadingStatus').textContent='Не удалось открыть подборку. Можно закрыть это окно и продолжить переписку.';
        $('m2SelectionRetry').hidden=!['selection_asset_network','selection_load_timeout'].includes(error.message);
      }finally{clearTimeout(timeout);if(token===generation&&!current(target))closePrompt()}
    }
    function sync(c){
      if(prompt?.open&&!current(promptTarget))cancel();
      // Consume an unsupported return only after its canonical detail arrives.
      if(intent&&Number(S.current)>0&&Number(c?.id)===Number(S.current)&&Number(S.detail?.conversation?.id)===Number(S.current)&&S.detail.conversation.request_kind!=='travel')clearIntent();
      if(editor){editor.sync(c);syncSelectionLauncher();return}
      const root=launcher();if(!root)return;
      let button=$('tourSelectionOpen');
      if(!canOpen(c)){button?.remove();syncSelectionLauncher();return}
      const target=capture(c);
      if(intent){const previous=intent;clearIntent();if(previous.manager===target.actor&&previous.conversation===target.conversation)queueMicrotask(()=>{if(current(target))void open(c)})}
      if(!button){button=document.createElement('button');button.id='tourSelectionOpen';button.type='button';button.className='tsOpen';button.textContent='Подборка';button.setAttribute('aria-haspopup','dialog');button.setAttribute('aria-controls','tourSelectionDialog');root.appendChild(button)}
      if(button.parentElement!==root)root.appendChild(button);
      button.onclick=()=>{const menu=button.closest('details');if(menu)menu.open=false;void open(c)};
      syncSelectionLauncher();
    }
    function activate(){if(intent&&actor()&&intent.manager!==actor())clearIntent();if(prompt?.open&&!current(promptTarget))cancel();editor?.activate()}
    function suspend(){generation++;closePrompt();if(editor)editor.suspend();else $('tourSelectionOpen')?.remove();syncSelectionLauncher()}
    function close(){cancel();editor?.close()}
    function onResize(){if(S.detail?.conversation)sync(S.detail.conversation)}
    const api=Object.freeze({sync,activate,suspend,open,close});
    window.WorkspaceV2TourSelection=api;
    window.addEventListener('resize',onResize);
  }
  function syncSelectionLauncher(){
    const entry=selectionEditorEntry(),button=$('tourSelectionOpen');
    if(!selectionAvailable()){button?.remove();$('m2SelectionInPanel')?.remove();syncPromiseSelectionLauncher();return}
    if(button){
      if(entry){
        button.removeAttribute('aria-haspopup');button.removeAttribute('aria-controls');
        button.setAttribute('aria-label','Открыть подборку в отдельной вкладке');button.title='Открыть подборку в отдельной вкладке';
      }else{
        button.setAttribute('aria-haspopup','dialog');button.setAttribute('aria-controls','tourSelectionDialog');
        button.removeAttribute('aria-label');button.removeAttribute('title');
      }
    }
    let local=$('m2SelectionInPanel');
    if(entry&&button&&!local&&conversationMenuActions){
      // Existing unsaved or uncertain editor work belongs to this tab. Keep an
      // explicit route to its canonical recovery without reading/copying it.
      local=document.createElement('button');local.id='m2SelectionInPanel';local.type='button';local.className='actionBtn';
      local.textContent='Открыть подборку в панели';local.setAttribute('aria-haspopup','dialog');local.setAttribute('aria-controls','tourSelectionDialog');
      conversationMenuActions.before(local);
    }
    if(local)local.hidden=!entry||!button;
    syncPromiseSelectionLauncher();
  }
  const promiseSelectionAssets=new Map();
  let promiseSelectionLaunch=0;
  const promiseSelectionAssetVersion=(()=>{try{const value=new URL(document.currentScript.src,document.baseURI).searchParams.get('v');return /^\d+$/.test(value||'')?value:'1'}catch(e){return '1'}})();
  function loadPromiseSelectionAsset(kind){
    if(promiseSelectionAssets.has(kind))return promiseSelectionAssets.get(kind);
    const promise=new Promise((resolve,reject)=>{
      const element=document.createElement(kind==='css'?'link':'script'),url='/manager/assets/workspace-v2-promise-selection.'+kind+'?v='+promiseSelectionAssetVersion;
      if(kind==='css'){element.rel='stylesheet';element.href=url}else{element.src=url;element.async=false}
      element.onload=()=>resolve();element.onerror=()=>{promiseSelectionAssets.delete(kind);element.remove();reject(new Error('promise_selection_asset_unavailable'))};
      document.head.appendChild(element);
    });
    promiseSelectionAssets.set(kind,promise);return promise;
  }
  async function openPromiseSelection(opener){
    const target=selectionNavigationContext(),current=()=>{const now=selectionNavigationContext();return target&&now&&['conversationId','managerId','authGeneration','openGeneration'].every(key=>now[key]===target[key])&&S.detail?.conversation?.project_key==='anytour'&&(!window.WorkspaceV2Mobile?.isMobile?.()||window.WorkspaceV2Mobile?.getScreen?.()!=='inbox')};
    if(!current()||opener.disabled)return;
    const run=++promiseSelectionLaunch;let timeout;opener.disabled=true;opener.textContent='Открываем связь…';delete opener.dataset.loadError;opener.removeAttribute('title');opener.removeAttribute('aria-label');
    try{
      await Promise.race([Promise.all([loadPromiseSelectionAsset('css'),loadPromiseSelectionAsset('js')]),new Promise((_,reject)=>{timeout=setTimeout(()=>reject(new Error('promise_selection_load_timeout')),15000)})]);
      if(run!==promiseSelectionLaunch||!current())return;
      if(typeof window.WorkspaceV2PromiseSelection?.open!=='function')throw new Error('promise_selection_owner_unavailable');
      await window.WorkspaceV2PromiseSelection.open(opener);
    }catch(e){
      if(run!==promiseSelectionLaunch||!current())return;
      if(conversationMenu)conversationMenu.open=true;
      opener.dataset.loadError='true';opener.title='Не удалось открыть связь. Нажмите, чтобы повторить открытие.';opener.setAttribute('aria-label',opener.title);
    }finally{clearTimeout(timeout);if(opener.isConnected){opener.disabled=false;opener.textContent=opener.dataset.loadError?'Повторить открытие связи':'Связать подборку с обещанием'}}
  }
  async function openPromiseSelectionForTask(target,opener,options={}){
    const actor=Number(S.manager?.id),auth=S.authGeneration;let timeout;
    const allowed=()=>{try{return actor>0&&!S.authExpired&&!S.logoutPending&&Number(S.manager?.id)===actor&&S.authGeneration===auth&&options.isCurrent?.()===true}catch(e){return false}};
    if(!allowed())return false;const run=++promiseSelectionLaunch,current=()=>run===promiseSelectionLaunch&&allowed();
    try{
      await Promise.race([Promise.all([loadPromiseSelectionAsset('css'),loadPromiseSelectionAsset('js')]),new Promise((_,reject)=>{timeout=setTimeout(()=>reject(new Error('promise_selection_load_timeout')),15000)})]);
      if(!current()||typeof window.WorkspaceV2PromiseSelection?.openForTask!=='function')return false;
      return await window.WorkspaceV2PromiseSelection.openForTask(target,opener,{...options,isCurrent:current});
    }catch(e){return false}finally{clearTimeout(timeout)}
  }
  function syncPromiseSelectionLauncher(){
    window.WorkspaceV2PromiseSelection?.sync?.();
    if(!conversationMenuActions)return;
    let button=$('m2PromiseSelectionOpen');
    if(!button){button=document.createElement('button');button.id='m2PromiseSelectionOpen';button.type='button';button.className='actionBtn';button.textContent='Связать подборку с обещанием';button.setAttribute('aria-haspopup','dialog');button.setAttribute('aria-controls','promiseSelectionDialog');button.onclick=()=>openPromiseSelection(button);registerConversationTool(button)}
    button.hidden=!selectionAvailable()||S.detail?.conversation?.project_key!=='anytour';
  }
  document.addEventListener('click',event=>{
    const button=event.target?.closest?.('#tourSelectionOpen, #m2SelectionInPanel');
    if(!button||button!==$(button.id))return;
    const entry=selectionEditorEntry();if(!entry)return;
    // The primary control is owned and moved by the editor. Intercept only its
    // admitted Manager2 navigation; the original modal remains the fallback.
    event.preventDefault();event.stopImmediatePropagation();
    if(!button.isConnected||button.disabled||button.hidden)return;
    const target=selectionNavigationContext();if(!target)return;
    const menu=button.closest('details');if(menu){menu.open=false;menu.querySelector('summary')?.focus({preventScroll:true})}
    const current=selectionNavigationContext();
    if(!current||['conversationId','managerId','authGeneration','openGeneration'].some(key=>current[key]!==target[key]))return;
    if(button.id==='m2SelectionInPanel'){void window.WorkspaceV2TourSelection?.open(S.detail.conversation);return}
    // Keep the user gesture synchronous. noopener may return null even after a
    // successful open, so never start a second modal from that return value.
    window.open(entry+'?conversation_id='+target.conversationId+'&editor_actor='+target.managerId,'_blank','noopener');
  },true);
  function budgetFact(trip){
    const b=trip?.budget,amount=Number(b?.max);
    if(!b||!Number.isFinite(amount)||amount<=0)return {label:'Бюджет',value:'Пока не указан'};
    const currency={RUB:'₽',EUR:'€',USD:'$'}[String(b.currency||'RUB').toUpperCase()]||String(b.currency||'');
    return {label:b.basis==='per_person'?'Бюджет на человека':b.basis==='total'?'Бюджет за всех':'Бюджет',value:'до '+new Intl.NumberFormat('ru-RU',{maximumFractionDigits:2}).format(amount)+' '+currency};
  }
  function enhanceLeadCard(p,c){
    const root=$('leadCard'),hero=root?.querySelector('.leadHero'),sales=root?.querySelector('.leadSalesGrid')?.closest('.leadPanel'),tasks=$('leadTasksSection');
    if(!root||!hero||!sales||!tasks)return;
    const contact=hero.querySelector('.leadContactActions');
    if(contact)hero.appendChild(contact);
    const phone=String(p.contact?.phone||'').trim();
    if(phone&&contact){
      const copy=document.createElement('button');copy.type='button';copy.className='m2CopyPhone';copy.textContent='Скопировать';copy.setAttribute('aria-label','Скопировать телефон клиента');
      copy.onclick=async()=>{try{await navigator.clipboard.writeText(phone);copy.textContent='Скопировано';copy.setAttribute('aria-label','Телефон скопирован')}catch{copy.textContent='Номер выделен';const range=document.createRange();range.selectNodeContents(contact.querySelector('.leadContactLink')||contact);const selection=window.getSelection();selection.removeAllRanges();selection.addRange(range)}};
      contact.appendChild(copy);
    }
    // Move existing, bound controls. All mutations still belong to canonical modules.
    const grid=sales.querySelector('.leadSalesGrid'),tags=$('leadTags')?.parentElement,outcome=sales.querySelector('.leadOutcomeCompactForm'),owner=hero.querySelector('.leadOwnerEditor'),handoff=hero.querySelector('.leadHandoffStrip');
    const extra=disclosure('sale','Теги и результат · '+W.outcomeText(p.pipeline?.outcome?.outcome));extra.className='m2SaleDetails';
    if(tags)extra.appendChild(tags);if(outcome)extra.appendChild(outcome);
    sales.classList.add('m2SalesStage');
    const service=root.querySelector('.leadDetails:last-child .leadDetailsBody');
    if(handoff&&!handoff.classList.contains('isError')&&service)service.appendChild(handoff);
    if(owner){const d=disclosure('owner','Передать другому менеджеру');d.className='m2OwnerDetails';d.appendChild(owner);(service||grid).appendChild(d)}
    const route=hero.querySelector('.leadRoute');
    const tripDetails=root.querySelector('[data-trip-details]'),requestContext=root.querySelector('.leadRequestContext');
    const readonly=sales.querySelector('.leadReadonly');if(readonly)extra.appendChild(readonly);
    // Keep the current owner visible without moving or replacing the bound reassignment editor.
    const assignedName=String(c?.manager_name||p.handoff?.manager_name||'').trim();
    if(assignedName){const ownerSummary=document.createElement('div');ownerSummary.className='leadOwnerSummary';ownerSummary.textContent='Ответственный: '+assignedName;hero.appendChild(ownerSummary)}
    root.insertBefore(tasks,hero.nextSibling);root.insertBefore(sales,tasks.nextSibling);
    // The saved repair request is the reason for the contact: show it before tasks.
    if(requestContext&&window.WorkspaceV2LeadCard?.requestKind(p,c)==='device_repair')root.insertBefore(requestContext,tasks);
    if(window.WorkspaceV2LeadCard?.requestKind(p,c)==='travel'){
      const tripPanel=document.createElement('section');tripPanel.className='leadPanel m2TripPanel';
      const trip=p.trip||{},budget=budgetFact(trip),adults=String(trip.adults??'').trim(),children=String(trip.children??'').trim();
      const pax=[adults?adults+' взр.':'',children&&children!=='0'?children+' дет.':''].filter(Boolean).join(' · ')||'Уточняются';
      const routeMain=route?.querySelector('.leadRouteMain');if(routeMain)tripPanel.appendChild(routeMain);
      const facts=document.createElement('div');facts.className='m2TripFacts';
      facts.innerHTML=`<div class="m2TripFact"><span>Вылет</span><strong>${esc(trip.date||'Дата уточняется')}</strong></div><div class="m2TripFact"><span>Туристы</span><strong>${esc(pax)}</strong></div><div class="m2TripFact m2Budget"><span>${esc(budget.label)}</span><strong>${esc(budget.value)}</strong></div>`;
      tripPanel.appendChild(facts);root.insertBefore(tripPanel,sales.nextSibling);
    }
    route?.remove();
    if(tripDetails)root.insertBefore(extra,tripDetails.nextSibling);
    else if(requestContext)root.insertBefore(extra,requestContext.nextSibling);
    else root.insertBefore(extra,sales.nextSibling);
  }
  function enhanceTasks(root,{tasks=[],conversationId=0}){
    const list=root.querySelector('.taskList'),rows=list?[...list.querySelectorAll(':scope > .taskRow')]:[],done=list?.querySelector('.doneTasks');
    if(!list)return;
    if(rows.length>1||done){
      const all=disclosure('tasks','Все задачи · '+tasks.length,conversationId);all.className='m2AllTasks';
      rows.slice(1).forEach(row=>all.appendChild(row));if(done)all.appendChild(done);
      list.appendChild(all);
      const remaining=tasks.filter(t=>t.status==='open').slice(1),overdue=remaining.filter(t=>t.due_state==='overdue').length,today=remaining.filter(t=>t.due_state==='today').length;
      if(overdue||today){const notice=document.createElement('span');notice.className='m2ExtraUrgency';notice.textContent=overdue?'Ещё просроченных задач: '+overdue:'Ещё задач на сегодня: '+today;all.before(notice)}
    }
    root.querySelectorAll('.taskQuickActions').forEach(actions=>{
      const menu=document.createElement('details');menu.className='m2TaskSnooze';const summary=document.createElement('summary');summary.textContent='Перенести';menu.appendChild(summary);actions.before(menu);menu.appendChild(actions);
      actions.querySelector('[data-task-snooze=quarter]')?.replaceChildren(document.createTextNode('+15 мин'));
      const hour=actions.querySelector('[data-task-snooze=hour]'),due=window.WorkspaceV2TaskPresets?.dateForPreset?.('hour',new Date());
      if(hour&&due)hour.textContent='К '+new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(due);
    });
    const create=root.querySelector('.taskCreate');
    if(create){
      const details=disclosure('create',tasks.length?'＋ Добавить задачу':'Запланировать',conversationId);details.className='m2TaskCreate';create.before(details);details.appendChild(create);
      const title=create.querySelector('#leadTaskTitle'),due=create.querySelector('#leadTaskDue');
      title?.setAttribute('aria-label','Название новой задачи');due?.setAttribute('aria-label','Срок новой задачи, МСК');
      const cancel=document.createElement('button');cancel.type='button';cancel.className='m2TaskCancel';cancel.textContent='Отмена';
      cancel.onclick=()=>{title.value='';due.value='';title.dispatchEvent(new Event('input',{bubbles:true}));due.dispatchEvent(new Event('change',{bubbles:true}));details.open=false};create.appendChild(cancel);
      details.addEventListener('toggle',()=>{if(!details.open&&(String(title?.value||'').trim()||due?.value)){details.open=true;const status=create.querySelector('#leadTaskCreateStatus');if(status){status.textContent='Добавьте задачу или нажмите «Отмена»';status.className='taskCreateStatus dirty'}}});
      // Canonical TaskDraft restores values immediately after Tasks.render returns.
      queueMicrotask(()=>{if(create.isConnected&&(String(title?.value||'').trim()||due?.value))details.open=true});
    }
  }
  function ownershipSignal(c){
    const assigned=Number(c?.manager_id||0),own=assigned>0&&assigned===Number(S.manager?.id||0);
    if(!assigned)return {kind:'free',label:'Свободный диалог'};
    if(own)return {kind:'own',label:'Мой диалог'};
    return {kind:'assigned',label:'Диалог назначен другому менеджеру'};
  }
  function formatInboxActivity(value,now=new Date()){
    const time=window.ManagerTime,date=time?.parse(value),wall=date&&time.wallDate(date),today=time?.wallDate(now);
    if(!wall||!today)return null;
    const pad=n=>String(n).padStart(2,'0'),day=Date.UTC(wall.getUTCFullYear(),wall.getUTCMonth(),wall.getUTCDate()),currentDay=Date.UTC(today.getUTCFullYear(),today.getUTCMonth(),today.getUTCDate());
    const sameYear=wall.getUTCFullYear()===today.getUTCFullYear();
    const text=day===currentDay?pad(wall.getUTCHours())+':'+pad(wall.getUTCMinutes()):currentDay-day===86400000?'Вчера':pad(wall.getUTCDate())+'.'+pad(wall.getUTCMonth()+1)+(sameYear?'':'.'+String(wall.getUTCFullYear()).slice(-2));
    return {text,exact:time.format(date,{year:true})+':'+pad(wall.getUTCSeconds())+' '+time.label};
  }
  function enhanceInboxMarkers(node){
    const markers=node?.querySelector('.pwRowMarkers'),identity=node?.querySelector('.leadIdentity');
    if(markers&&identity)identity.appendChild(markers);
  }
  let inboxActivityDay='';
  function refreshInboxActivity(el,c,now){
    const line=el.querySelector('.leadTitleLine');
    const activity=el.querySelector('.leadActivityTime'),formatted=formatInboxActivity(c.last_message_at||c.started_at||'',now);
    if(activity){if(formatted){activity.textContent=formatted.text;activity.title='Последняя активность: '+formatted.exact;activity.setAttribute('aria-label',activity.title);if(activity.parentElement!==line)line?.appendChild(activity)}else activity.remove()}
  }
  let pendingInboxOpen=null,rowStatus=null;
  function clearRowStatus(){rowStatus?.remove();rowStatus=null}
  function showRowStatus(attempt,failed=false){
    const mobile=window.WorkspaceV2Mobile;
    if(!mobile?.isMobile()||mobile.getScreen()!=='inbox'||S.authExpired||attempt.auth!==S.authGeneration
      ||attempt.generation!==window.WorkspaceV2Conversation.getOpenGeneration())return;
    const button=$('inboxList').querySelector(`[data-conversation-id="${attempt.id}"] .m2RowOpen`);
    if(!button)return;
    const status=document.createElement('span');
    status.className=failed?'inboxLoadStatus error':'inboxLoadStatus';
    status.setAttribute('role','status');
    status.textContent=failed?'Не удалось открыть. Нажмите ещё раз.':'Открываем диалог…';
    button.appendChild(status);rowStatus=status;
    if(failed)setTimeout(()=>{if(rowStatus===status)clearRowStatus()},8000);
  }
  function openInboxRow(id,openLead){
    const conversation=window.WorkspaceV2Conversation,generation=conversation.getOpenGeneration(),auth=S.authGeneration;
    if(pendingInboxOpen?.id===id&&pendingInboxOpen.generation===generation&&pendingInboxOpen.auth===auth)return pendingInboxOpen.promise;
    const promise=openLead(),next=conversation.getOpenGeneration();
    // A refused navigation (for example an unsaved task) never supersedes the current read.
    if(next===generation)return promise;
    clearRowStatus();clearTimeout(pendingInboxOpen?.timer);
    const attempt={id,generation:next,auth,promise};pendingInboxOpen=attempt;
    // On phones the transcript's loading/error message is off screen until the chat opens.
    if(window.WorkspaceV2Mobile?.isMobile())attempt.timer=setTimeout(()=>showRowStatus(attempt),600);
    const settle=opened=>{
      if(pendingInboxOpen!==attempt)return;
      pendingInboxOpen=null;clearTimeout(attempt.timer);clearRowStatus();
      if(!opened)showRowStatus(attempt,true);
    };
    Promise.resolve(promise).then(settle,()=>settle(false));
    return promise;
  }
  function enhanceInbox(rows,{changedNodes}={}){
    const searchToggle=$('m2InboxSearchToggle'),search=$('leadSearch'),searchRow=document.querySelector('.inboxSearchRow');
    if(searchToggle&&search&&searchRow){
      if(!initialInboxSearchSynced){initialInboxSearchSynced=true;searchRow.hidden=!String(search.value||'').trim();searchToggle.setAttribute('aria-expanded',searchRow.hidden?'false':'true')}
      searchToggle.classList.toggle('isActive',!!String(search.value||'').trim());
    }
    const byId=new Map(rows.map(row=>[Number(row.id),row])),now=new Date(),day=window.ManagerTime?.wallDate(now)?.toISOString().slice(0,10)||'',activityChanged=day!==inboxActivityDay;inboxActivityDay=day;
    // Render from the authorized canonical list; this hook only compacts its nodes.
    document.querySelectorAll('#inboxList .leadItem').forEach(el=>{
      const c=byId.get(Number(el.dataset.conversationId));if(!c)return;
      const plan=el.querySelector('.m2PlanAction');if(plan)plan.hidden=section!=='tasks';
      if(changedNodes&&!changedNodes.has(el)){if(activityChanged)refreshInboxActivity(el,c,now);return;}
      if(el.querySelector('.m2RowOpen'))return;
      const signal=ownershipSignal(c),line=el.querySelector('.leadTitleLine'),identity=el.querySelector('.leadIdentity'),primary=el.querySelector('.leadPrimary');
      const name=el.querySelector('.leadTitle');if(name){name.textContent=c.display_name||'Турист';name.id='m2LeadTitle-'+Number(c.id)}
      const channelKey=String(c.channel||''),channel={max:'MAX',telegram:'TG',website:'Сайт'}[channelKey]||'Другой';
      const badge=document.createElement('span');badge.className='m2ChannelBadge '+(Object.hasOwn({max:1,telegram:1,website:1},channelKey)?channelKey:'other');badge.textContent=channel;badge.title='Канал клиента: '+(channelKey==='telegram'?'Telegram':channel);line?.prepend(badge);
      const mark=document.createElement('span');mark.className='m2OwnershipMark '+signal.kind;mark.title=signal.label;mark.setAttribute('role','img');mark.setAttribute('aria-label',signal.label);line?.appendChild(mark);
      refreshInboxActivity(el,c,now);
      const preview=el.querySelector('.leadPreview');if(preview&&identity)identity.appendChild(preview);
      const secondary=document.createElement('div');secondary.className='m2ChatMeta';
      if(S.manager?.role==='admin'&&String(c.manager_name||'').trim()){
        const manager=document.createElement('span');manager.className='m2ChatManager';manager.textContent=c.manager_name;manager.title='Ответственный менеджер';secondary.appendChild(manager);
      }
      const aiStatus=el.querySelector('.leadAiStatus');if(aiStatus)secondary.appendChild(aiStatus);
      const wait=el.querySelector('.leadWaitCompact');let reply=el.querySelector('.leadReplyStatus');
      if(!reply&&c.delivery_failure_category!=='suspended'&&Number(c.awaiting_manager_reply||0)===1){reply=document.createElement('span');reply.className='leadReplyStatus';reply.textContent='Ждёт ответа'}
      if(reply)secondary.appendChild(reply);if(wait)secondary.appendChild(wait);
      const unread=el.querySelector('.unreadBadge');if(unread){unread.setAttribute('aria-label','Непрочитанных сообщений: '+Math.max(0,Number(c.unread_count)||0));primary?.appendChild(unread)}
      if(secondary.childNodes.length)identity?.appendChild(secondary);
      // Retain canonical task projections; the plan reveals their existing title,
      // urgency and deadline without ranking clients or changing task ownership.
      const taskNodes=[...el.querySelectorAll('.leadTaskCompact')];
      if(taskNodes.length&&identity){
        const action=document.createElement('div');action.className='m2PlanAction';action.hidden=section!=='tasks';
        taskNodes.forEach(node=>action.appendChild(node));
        const due=window.WorkspaceV2Inbox?.formatTaskDue?.(c.next_task_due_at_utc);
        if(c.next_task_title&&due){const deadline=document.createElement('span');deadline.className='m2TaskDeadline';deadline.textContent='Срок: '+due;action.appendChild(deadline)}
        identity.appendChild(action);
      }
      if(!el.querySelector('.leadSignals')?.childNodes.length)el.querySelector('.leadSignals')?.remove();
      el.querySelectorAll('.leadSource:not(.leadActivityTime),.leadTrip,.leadContextRow,.leadActionRow').forEach(node=>node.remove());
      // A native open button keeps avatar viewing separate from opening/read policy.
      const openLead=el.onclick,avatar=el.querySelector('.leadAvatar'),open=document.createElement('button');open.type='button';open.className='m2RowOpen';
      avatar?.remove();
      open.setAttribute('aria-label','Открыть диалог '+(c.display_name||'Турист')+' · '+signal.label);
      const descriptions=[aiStatus?.id,wait?.id].filter(Boolean);if(descriptions.length)open.setAttribute('aria-describedby',descriptions.join(' '));
      if(Number(c.id)===Number(S.current))open.setAttribute('aria-current','true');
      while(el.firstChild)open.appendChild(el.firstChild);
      el.onclick=null;el.onkeydown=null;el.removeAttribute('aria-label');el.removeAttribute('aria-describedby');el.setAttribute('role','listitem');el.removeAttribute('tabindex');
      open.onclick=()=>openInboxRow(Number(c.id),openLead);if(avatar)el.appendChild(avatar);el.appendChild(open);
    });
    syncPersonalChrome($('pwLane'));
  }
  function syncHeaderPin(){
    const id=Number(S.current||0),context=[S.manager?.id,S.authGeneration,id,!S.authExpired].join(':'),host=document.querySelector('.conversationTitleRow');
    if(!host)return;
    const title=$('conversationTitle');
    if(title&&!title.querySelector('.m2ConversationName')){const name=title.textContent,node=document.createElement('span');node.className='m2ConversationName';node.textContent=name;title.replaceChildren(node);title.title=name;}
    if(context!==headerPinContext){$('m2ConversationPin')?.closest('.pwDirectPinControl')?.remove();headerPinContext=context}
    if(id&&S.manager&&!S.authExpired&&!$('m2ConversationPin')){const pin=window.WorkspaceV2PersonalWorkspace?.createPinControl?.(id,{id:'m2ConversationPin',className:'m2HeaderPin',currentOnly:true});if(pin){pin.querySelector('[data-pw-pin]')?.setAttribute('aria-describedby','m2ClientName');$('conversationTitle').after(pin)}}
  }
  function revealTab(button){
    const bar=$('m2TabRow');if(!bar||!button?.getBoundingClientRect)return;
    const b=bar.getBoundingClientRect(),t=button.getBoundingClientRect();
    if(t.left<b.left)bar.scrollLeft-=b.left-t.left;else if(t.right>b.right)bar.scrollLeft+=t.right-b.right;
  }
  function syncPersonalChrome(lane=$('pwLane'),{rendered=false}={}){
    const head=document.querySelector('.inboxHead'),queues=document.querySelector('.queueTabs');if(!head||!queues)return;
    let navigator=$('m2TabNavigator');
    if(!navigator){navigator=document.createElement('div');navigator.id='m2TabNavigator';navigator.className='m2TabNavigator';const bar=document.createElement('div');bar.id='m2TabRow';bar.className='m2TabRow';bar.setAttribute('role','group');bar.setAttribute('aria-label','Очереди и личные вкладки');bar.addEventListener('focusin',e=>revealTab(e.target));navigator.appendChild(bar);queues.before(navigator);const scope=document.createElement('div');scope.id='m2SelectionScope';scope.className='m2SelectionScope';navigator.after(scope)}
    const bar=$('m2TabRow'),scope=$('m2SelectionScope');if(queues.parentElement!==bar)bar.appendChild(queues);if(lane&&lane.parentElement!==bar)bar.appendChild(lane);
    const hints=lane?[...lane.querySelectorAll('.pwScopeHint')]:[];if(rendered||hints.length)scope.replaceChildren(...hints);
    const personal=window.WorkspaceV2PersonalWorkspace?.selectionScope?.()||'';
    queues.querySelectorAll('button[data-q]').forEach(button=>button.classList.toggle('active',!personal&&button.dataset.q===S.queue));
    const selected=personal||'queue:'+S.queue;if(lastTabSelection!==selected){lastTabSelection=selected;revealTab(bar.querySelector(personal?`[data-pw-selection="${personal}"]`:`[data-q="${S.queue}"]`))}
    syncHeaderPin();
  }
  function clientCardIsOpen(){return window.WorkspaceV2Mobile?.isMobile()?window.WorkspaceV2Mobile.getScreen()==='lead':$('workspaceRoot')?.classList.contains('m2ClientCardOpen')}
  function syncCompactHeader(){
    const group=$('pwGroupOpen'),home=document.querySelector('.conversationHead>.actions');
    if(!group||!home||!conversationMenuActions)return;
    if(matchMedia('(max-width:740px)').matches){
      // Move/register the canonical bound control. Its owner returns focus
      // through the same menu API used by the other native tools.
      registerConversationTool(group);
      if(group.parentElement!==conversationMenuActions.parentElement)conversationMenuActions.before(group);
    }else if(group.parentElement!==home)home.insertBefore(group,$('conversationActions'));
  }
  function syncClientCard(){
    window.WorkspaceV2RequestProfile?.sync();syncCompactHeader();
    syncSelectionLauncher();
    syncHeaderPin();
    const valid=!!S.manager&&!S.authExpired&&Number(S.current)>0;
    if((!valid||clientCardConversation&&clientCardConversation!==Number(S.current))&&$('workspaceRoot')?.classList.contains('m2ClientCardOpen'))$('workspaceRoot').classList.remove('m2ClientCardOpen');
    const expanded=valid&&!!clientCardIsOpen();
    ['conversationTitle','mobileLeadBtn'].forEach(id=>{const b=$(id);if(!b)return;b.disabled=!valid;b.setAttribute('aria-expanded',expanded?'true':'false');b.setAttribute('aria-controls','leadZone')});
    if(!valid)clientCardConversation=0;
  }
  function openClientCard(opener=document.activeElement,{focus=true}={}){
    if(!S.manager||S.authExpired||!S.current)return false;
    clientCardOpener=opener;clientCardConversation=Number(S.current);
    const mobile=window.WorkspaceV2Mobile;
    if(mobile?.isMobile())mobile.showLead();else $('workspaceRoot').classList.add('m2ClientCardOpen');
    syncClientCard();
    if(focus)setTimeout(()=>{if(clientCardIsOpen())$('mobileLeadClose')?.focus({preventScroll:true})},0);
    return true;
  }
  function closeClientCard(){
    if(window.WorkspaceV2Mobile?.isMobile())return; // Mobile owns its existing Back/history operation.
    $('workspaceRoot')?.classList.remove('m2ClientCardOpen');syncClientCard();
    const target=clientCardOpener?.isConnected&&clientCardOpener.id!=='mobileLeadBtn'?clientCardOpener:$('conversationTitle');target?.focus({preventScroll:true});
  }
  function revealInboxSearch({focus=true}={}){
    if(!S.manager||S.authExpired)return false;
    const input=$('leadSearch'),row=document.querySelector('.inboxSearchRow'),toggle=$('m2InboxSearchToggle');
    if(!input||!row||!toggle)return false;
    const mobile=window.WorkspaceV2Mobile;if(mobile?.isMobile()&&mobile.getScreen()!=='inbox')mobile.showInbox();
    row.hidden=false;toggle.setAttribute('aria-expanded','true');if(focus)input.focus();return true;
  }
  function initInboxTools(){
    const heading=document.querySelector('.inboxHead .brandRow'),search=$('leadSearch'),searchRow=document.querySelector('.inboxSearchRow'),filters=$('filtersToggle');
    const tools=document.createElement('div');tools.id='m2InboxTools';tools.className='m2InboxTools';heading.appendChild(tools);
    function tool(id,label,glyph){const b=document.createElement('button');b.id=id;b.type='button';b.className='m2InboxTool';b.title=label;b.setAttribute('aria-label',label);b.textContent=glyph;tools.appendChild(b);return b}
    const toggle=tool('m2InboxSearchToggle','Поиск диалогов','⌕');toggle.setAttribute('aria-controls','leadSearch');toggle.setAttribute('aria-expanded','false');
    function showSearch(show){searchRow.hidden=!show;toggle.setAttribute('aria-expanded',show?'true':'false');if(show)search.focus();else toggle.focus({preventScroll:true})}
    searchRow.hidden=!String(search.value||S.leadSearch||'').trim();toggle.setAttribute('aria-expanded',searchRow.hidden?'false':'true');
    toggle.onclick=()=>showSearch(searchRow.hidden);
    search.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();e.stopPropagation();showSearch(false)}});
    // A nonempty hidden search keeps an explicit indicator; collapsing never clears a filter.
    const searchIndicator=()=>toggle.classList.toggle('isActive',!!String(search.value||'').trim());search.addEventListener('input',searchIndicator);searchIndicator();
    if(filters){filters.title='Фильтры диалогов';filters.setAttribute('aria-label','Фильтры диалогов');tools.appendChild(filters)}
    const pinned=tool('m2PinnedToggle','Избранное: мои диалоги','☆');pinned.setAttribute('aria-pressed','false');pinned.onclick=()=>{if(pinned.getAttribute('aria-pressed')==='true')void window.WorkspaceV2Inbox?.setQueue('all',{reload:true});else void window.WorkspaceV2PersonalWorkspace?.selectSelection('pinned')};
    const settings=tool('m2WorkspaceSettings','Мои вкладки: условия и настройки','⚙');settings.setAttribute('aria-haspopup','dialog');settings.setAttribute('aria-controls','pwDialog');settings.onclick=()=>void window.WorkspaceV2PersonalWorkspace?.open();
    const sync=()=>{
      const canonical=$('pwOpen'),selection=document.querySelector('#pwLane [data-pw-selection="pinned"]');
      const settingsDisabled=!canonical||canonical.disabled,pinnedDisabled=!selection||$('pwLane')?.getAttribute('aria-busy')==='true';
      if(settings.disabled!==settingsDisabled)settings.disabled=settingsDisabled;if(pinned.disabled!==pinnedDisabled)pinned.disabled=pinnedDisabled;
      const active=selection?.getAttribute('aria-pressed')==='true',pressed=active?'true':'false',glyph=active?'★':'☆';
      if(pinned.getAttribute('aria-pressed')!==pressed)pinned.setAttribute('aria-pressed',pressed);if(pinned.textContent!==glyph)pinned.textContent=glyph;
    };
    new MutationObserver(sync).observe(document.querySelector('.inboxHead'),{childList:true,subtree:true,attributes:true,attributeFilter:['disabled','aria-busy','aria-pressed']});sync();
  }
  function revealTaskDraft(form){
    for(let el=form.parentElement;el;el=el.parentElement)if(el instanceof HTMLDetailsElement)el.open=true;
    const mobile=window.WorkspaceV2Mobile;
    if(mobile?.isMobile()&&mobile.getScreen()==='inbox')mobile.conversationOpened(S.current);
    openClientCard($('conversationTitle'),{focus:false});
  }
  function revealTaskPlanner(root,{create=true,focus=true,onlyIfOpen=false}={}){
    const form=root?.querySelector('.taskCreate');
    if(!root||onlyIfOpen&&!clientCardIsOpen())return false;
    for(const details of root.querySelectorAll('.m2AllTasks'))details.open=true;
    if(!clientCardIsOpen())openClientCard($('conversationTitle'),{focus:false});
    if(form&&create)for(let el=form.parentElement;el;el=el.parentElement)if(el instanceof HTMLDetailsElement)el.open=true;
    const target=form&&create?form.querySelector('#leadTaskTitle'):root.querySelector('[data-task-action-status]');
    if(target&&focus){if(!form||!create)target.setAttribute('tabindex','-1');target.focus({preventScroll:true});target.scrollIntoView?.({block:'nearest'});}
    return true;
  }
  function syncConversationMenu(){
    if(!conversationMenu)return;
    conversationMenu.hidden=!S.manager||S.authExpired||!S.current;
    if(conversationMenu.hidden){conversationMenu.open=false;conversationMenuActions?.replaceChildren()}
  }
  function focusConversationTool(id){
    if(id==='ceOpen'){const events=$('ceOpen');if(!events||events.hidden||events.disabled)return false;if(!clientCardIsOpen())openClientCard($('conversationTitle'),{focus:false});events.focus({preventScroll:true});return true;}
    const button=conversationToolButtons.find(el=>el.id===id&&el.isConnected)||(id==='conversationLoadOlder'&&conversationMenuHistory?.contains($(id))?$(id):null);
    if(!button||!conversationMenu||conversationMenu.hidden)return false;
    // Canonical feature owners return to their original bound button. Reveal
    // that button before focusing it instead of leaving focus inside hidden UI.
    conversationMenu.open=true;button.focus({preventScroll:true});return true;
  }
  function registerConversationTool(button){
    if(!button||conversationToolButtons.includes(button))return false;
    if(button.id==='ceOpen'){const host=document.querySelector('.leadHeaderActions');if(!host)return false;if(button.parentElement!==host)host.appendChild(button);button.textContent='История клиента';return true;}
    if(!conversationMenu)initConversationMenu();
    if(!conversationMenuActions)return false;
    conversationToolButtons.push(button);
    conversationMenuActions.before(button);
    button.addEventListener('click',()=>conversationMenu.open=false);
    return true;
  }
  function initConversationMenu(){
    const root=$('conversationActions');if(!root)return;
    conversationMenu=document.createElement('details');conversationMenu.className='m2ConversationMenu';conversationMenu.hidden=true;
    const summary=document.createElement('summary');summary.id='m2ConversationMenuToggle';summary.textContent='⋯';summary.setAttribute('aria-label','Действия с диалогом');conversationMenu.appendChild(summary);
    const items=document.createElement('div');
    ['conversationSearchOpen'].forEach(id=>{
      const button=$(id);if(!button)return;
      conversationToolButtons.push(button);items.appendChild(button);
      button.addEventListener('click',()=>conversationMenu.open=false);
    });
    conversationMenuHistory=document.createElement('div');conversationMenuHistory.className='m2ConversationHistoryAction';items.appendChild(conversationMenuHistory);
    conversationMenuActions=document.createElement('div');conversationMenuActions.className='m2ConversationMenuActions';items.appendChild(conversationMenuActions);conversationMenu.appendChild(items);
    // renderActions clears only the canonical root. This stable sibling retains
    // the real Search/Next nodes and their once-bound listeners across redraws.
    root.after(conversationMenu);
    const planner=document.createElement('button');planner.id='m2PlanTask';planner.type='button';planner.className='actionBtn';planner.textContent='Запланировать';
    planner.onclick=()=>void window.WorkspaceV2Tasks?.openPlanner();registerConversationTool(planner);
    conversationMenu.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();conversationMenu.open=false;summary.focus()}});
    new MutationObserver(syncConversationMenu).observe(document.body,{attributes:true,attributeFilter:['class']});
    syncConversationMenu();
  }
  function conversationHistoryTarget(){if(!conversationMenu)initConversationMenu();return conversationMenuHistory}
  function enhanceConversationActions(root){
    void window.WorkspaceV2PostContext?.sync(S.detail?.conversation);
    const secondary=[...root.children].filter(el=>el.tagName==='BUTTON'&&!el.classList.contains('primary'));
    if(!conversationMenu)initConversationMenu();
    conversationMenuActions?.replaceChildren(...secondary);
    secondary.forEach(el=>el.addEventListener('click',()=>conversationMenu.open=false));
    syncConversationMenu();
    syncSelectionLauncher();
  }
  function compactBoard(){
    $('kanbanBoard')?.querySelectorAll('.kanbanCard').forEach(card=>{
      if(card.querySelector('.m2BoardActions'))return;
      const controls=[...card.children].filter(n=>n.matches('.kanbanTaskComplete,.kanbanQuickTask,.kanbanStageBlock'));
      if(!controls.length)return;
      const d=document.createElement('details');d.className='m2BoardActions';d.innerHTML='<summary>Действия с клиентом</summary>';controls.forEach(n=>d.appendChild(n));card.appendChild(d);
    });
  }
  function narrowNavigation(){return !!window.matchMedia?.('(max-width:740px)').matches}
  function closeMore({focus=true}={}){
    const dialog=$('m2MoreMenu');if(!dialog?.open)return;
    dialog.close();$('m2MoreToggle').setAttribute('aria-expanded','false');
    window.WorkspaceV2Mobile?.closeOverlay?.('manager2-more');
    if(focus&&S.manager&&!S.authExpired)$('m2MoreToggle').focus({preventScroll:true});
  }
  function syncMoreNavigation(){
    if(!moreNavigationReady)return;
    const narrow=narrowNavigation(),valid=!!S.manager&&!S.authExpired,dialog=$('m2MoreMenu'),items=dialog.querySelector('.m2MoreItems'),toggle=$('m2MoreToggle');
    toggle.disabled=!valid;
    if(!valid)closeMore({focus:false});
    ['m2Analytics','m2NotificationButton'].forEach(id=>{
      const node=$(id);if(!node)return;
      if(!moreHomes.has(node)){const anchor=document.createComment(id+' original navigation position');node.before(anchor);moreHomes.set(node,anchor)}
      if(node.parentElement!==items)items.appendChild(node);
    });
    const dot=document.querySelector('.m2NotificationDot'),copy=document.querySelector('.m2MoreDot');
    if(copy&&dot){const kind=['healthy','warn','error'].find(name=>dot.classList.contains(name));copy.className='m2MoreDot'+(kind?' '+kind:'')}
  }
  function initMoreNavigation(){
    const dialog=$('m2MoreMenu'),toggle=$('m2MoreToggle');moreNavigationReady=true;
    toggle.onclick=()=>{
      if(!S.manager||S.authExpired)return;
      if(narrowNavigation()&&window.WorkspaceV2Mobile?.openOverlay?.('manager2-more',()=>closeMore())===false)return;
      dialog.showModal();toggle.setAttribute('aria-expanded','true');
      [...dialog.querySelectorAll('button,a')].find(node=>node.id!=='m2MoreClose'&&!node.hidden&&!node.disabled)?.focus({preventScroll:true});
    };
    $('m2MoreClose').onclick=()=>closeMore();
    dialog.addEventListener('cancel',event=>{event.preventDefault();closeMore()});
    dialog.addEventListener('click',event=>{
      if(event.target!==dialog)return;const rect=dialog.getBoundingClientRect();
      if(event.clientX<rect.left||event.clientX>rect.right||event.clientY<rect.top||event.clientY>rect.bottom)closeMore();
    });
    dialog.querySelector('.m2MoreItems').addEventListener('click',event=>{
      if(!event.target.closest('button,a'))return;
      // Close before the existing bound handler runs. Its return-focus target
      // is the visible More button, rather than a control in a closed dialog.
      closeMore();
    },true);
    new MutationObserver(syncMoreNavigation).observe(document.querySelector('.m2Rail'),{childList:true,subtree:true});
    new MutationObserver(syncMoreNavigation).observe(document.body,{attributes:true,attributeFilter:['class']});
    window.addEventListener('resize',syncMoreNavigation);syncMoreNavigation();
  }
  function listFilters(){
    if(section!=='sales'||!S.manager||S.authExpired)return null;
    return {queue:salesScope==='team'&&S.manager.role==='admin'?'all':'mine',project_key:salesProject,source_id:0,
      manager_filter:salesScope==='team'?'':String(S.manager.id),lead_stage_key:salesStage,lead_tag_id:0,
      lead_outcome:salesOutcome,lead_task_filter:salesTask,search:''};
  }
  function salesCoverage(rows){
    const node=$('m2SalesCoverage');if(node)node.textContent=(salesScope==='team'&&S.manager?.role==='admin'?'Команда. ':'Мои обращения. ')+'Показано клиентов: '+rows.length+'. Суммы относятся только к показанным клиентам.';
  }
  function syncSalesTools(){
    const head=document.querySelector('.inboxHead');if(!head)return;
    let tools=$('m2SalesTools');
    if(!tools){
      tools=document.createElement('section');tools.id='m2SalesTools';tools.className='m2SalesTools';tools.setAttribute('aria-label','Область продаж');
      tools.innerHTML='<div class="m2SalesFilters"><label id="m2SalesScopeLabel" for="m2SalesScope">Клиенты<select id="m2SalesScope"><option value="mine">Мои</option><option value="team">Команда</option></select></label><label for="m2SalesProject">Проект<select id="m2SalesProject"></select></label><label for="m2SalesStage">Этап<select id="m2SalesStage"></select></label><label for="m2SalesTask">Следующий шаг<select id="m2SalesTask"><option value="">Все обращения</option><option value="overdue">Просроченные задачи</option><option value="none">Без следующего шага</option></select></label><label for="m2SalesOutcome">Результат<select id="m2SalesOutcome"><option value="open">Активные обращения</option><option value="won">Продажи</option><option value="lost">Отказы</option><option value="">Все результаты</option></select></label></div><button id="m2SalesLayout" type="button">Показать доску</button><p id="m2SalesCoverage" role="status"></p>';
      head.appendChild(tools);
      for(const id of ['m2SalesScope','m2SalesProject','m2SalesStage','m2SalesTask','m2SalesOutcome'])$(id).onchange=()=>{
        salesScope=S.manager?.role==='admin'&&$('m2SalesScope').value==='team'?'team':'mine';
        salesProject=$('m2SalesProject').value||'*';salesStage=$('m2SalesStage').value;salesTask=$('m2SalesTask').value;salesOutcome=$('m2SalesOutcome').value;
        void window.WorkspaceV2Inbox.load({preserveScroll:false});
      };
      $('m2SalesLayout').onclick=()=>{salesLayout=salesLayout==='list'?'board':'list';syncSalesTools();window.WorkspaceV2Kanban.setMode('kanban');void window.WorkspaceV2Inbox.load({preserveScroll:true});};
    }
    tools.hidden=section!=='sales';
    $('m2SalesScopeLabel').hidden=S.manager?.role!=='admin';if(S.manager?.role!=='admin')salesScope='mine';
    const catalog=JSON.stringify([S.pipeline?.stages,S.projects]);
    if(catalog!==salesCatalog){
      salesCatalog=catalog;
      $('m2SalesStage').innerHTML='<option value="">Все этапы</option>'+(S.pipeline?.stages||[]).map(s=>'<option value="'+esc(s.stage_key)+'">'+esc(s.display_name)+'</option>').join('');
      $('m2SalesProject').innerHTML='<option value="*">Все проекты</option>'+(S.projects||[]).map(p=>'<option value="'+esc(p.project_key)+'">'+esc(p.display_name||p.project_key)+'</option>').join('');
    }
    for(const [id,value] of [['m2SalesScope',salesScope],['m2SalesProject',salesProject],['m2SalesStage',salesStage],['m2SalesTask',salesTask],['m2SalesOutcome',salesOutcome]])$(id).value=value;
    $('workspaceRoot').classList.toggle('m2SalesList',section==='sales'&&salesLayout==='list');
    $('m2SalesLayout').textContent=salesLayout==='list'?'Показать доску':'Показать список';
    $('m2SalesLayout').setAttribute('aria-pressed',String(salesLayout==='board'));
  }
  function syncNavigation(){
    const identity=JSON.stringify([S.manager?.id,S.authGeneration,!!S.authExpired]);
    if(identity!==navigationIdentity){navigationIdentity=identity;salesScope='mine';salesStage='';salesTask='';salesOutcome='open';salesProject='*';section='dialogues';}
    const analytics=$('m2Analytics');if(analytics){analytics.hidden=!S.manager||S.authExpired||!(S.manager.supervision_available||S.manager.role==='admin');document.body.classList.toggle('m2HasAnalytics',!analytics.hidden)}
    const personal=window.WorkspaceV2PersonalWorkspace?.selectionScope?.();
    if(S.viewMode==='kanban')section='sales';else if(section!=='tasks'&&section!=='sales'){if(!personal&&S.queue==='closed')section='archive';else if(section==='archive')section='dialogues';}
    document.querySelectorAll('[data-m2-nav]').forEach(b=>{const active=b.dataset.m2Nav===section;b.classList.toggle('active',active);b.disabled=!S.manager||S.authExpired;if(active)b.setAttribute('aria-current','page');else b.removeAttribute('aria-current')});
    const title=document.querySelector('.inboxHead .brand');if(title)title.textContent={dialogues:'Диалоги',tasks:'Мой план работы',sales:'Продажи',archive:'Архив'}[section];
    const hint=$('m2SectionHint');if(hint){hint.textContent={tasks:'Следующие действия, вопросы без ответа и сроки существующих задач.',archive:'Закрытые диалоги. Результат продажи указан в карточке.'}[section]||'';hint.hidden=!hint.textContent}
    $('workspaceRoot').dataset.m2Section=section;
    $('m2MoreToggle').classList.toggle('active',section==='archive');syncSalesTools();
    const quick=document.querySelector('.m2TaskQuickFilters'),shortcuts=document.querySelector('.taskShortcuts'),advanced=document.querySelector('.m2TaskFilters');
    if(quick){quick.hidden=section!=='tasks';const host=section==='tasks'?quick:advanced;if(shortcuts&&host&&shortcuts.parentElement!==host)host.appendChild(shortcuts)}
    if(advanced)advanced.hidden=section==='tasks';
    syncMoreNavigation();
    syncPersonalChrome();
  }
  async function navigate(next){
    if(!S.manager||S.authExpired||!['dialogues','tasks','sales','archive'].includes(next))return false;
    syncNavigation();
    if(section==='tasks'&&next!=='tasks'&&window.WorkspaceV2Assistant?.canLeavePlan?.()===false)return false;
    const generation=++navigationGeneration,authGeneration=S.authGeneration,managerId=Number(S.manager.id);
    const previous=section,returningFromPlan=previous==='tasks'&&document.activeElement?.id==='assistantClose';if(previous==='tasks'&&next!=='tasks')window.WorkspaceV2Assistant?.close({restoreFocus:false});section=next;
    window.WorkspaceV2Kanban.setMode(next==='sales'?'kanban':'list');
    if(next!=='sales'&&next!=='tasks'&&!(next==='dialogues'&&['sales','tasks'].includes(previous))){
      // Filters own persistence and task-queue semantics; navigation does not click legacy controls.
      window.WorkspaceV2Filters.setTaskFilter('',{reload:false});
      window.WorkspaceV2Inbox.setQueue(next==='archive'?'closed':'mine',{reload:false});
    }
    // Returning from a secondary view must not turn an explicit Dialogues
    // destination back into Archive. Other Inbox filters and personal scopes stay.
    if(next==='dialogues'&&S.queue==='closed'&&!window.WorkspaceV2PersonalWorkspace?.selectionScope?.()){
      window.WorkspaceV2Inbox.setQueue('mine',{reload:false});
    }
    window.WorkspaceV2Mobile?.showInbox({historyMode:'replace'});
    const taskFilters=document.querySelector('.m2TaskFilters');if(taskFilters)taskFilters.open=false;
    if(next==='tasks'){$('filtersPanel')?.classList.add('hidden');$('filtersToggle')?.setAttribute('aria-expanded','false')}
    syncNavigation();
    if(next==='tasks')return window.WorkspaceV2Assistant?.openPlan()||false;
    const loaded=await window.WorkspaceV2Inbox.load({preserveScroll:false});
    if(generation===navigationGeneration&&!S.authExpired&&authGeneration===S.authGeneration&&managerId===Number(S.manager?.id||0)){syncNavigation();if(returningFromPlan)document.querySelector('[data-m2-nav="dialogues"]')?.focus({preventScroll:true});}
    return loaded;
  }
  function updateClock(){const clock=$('m2Clock');if(clock){const now=new Date();clock.dateTime=now.toISOString();clock.textContent=new Intl.DateTimeFormat('ru-RU',{timeZone:'Europe/Moscow',hour:'2-digit',minute:'2-digit',hourCycle:'h23'}).format(now)+' МСК'}}
  function init(){
    initConversationMenu();initInboxTools();initMoreNavigation();
    const headerActions=document.querySelector('.conversationHead>.actions');if(headerActions)new MutationObserver(syncCompactHeader).observe(headerActions,{childList:true,subtree:true});
    $('inboxList')?.setAttribute('role','list');
    window.WorkspaceV2PostContext?.init({endpoint:'/manager/post-context-api.php'});
    const manager=$('managerName'),shift=$('managerShiftBtn'),admin=$('adminLink'),health=$('notificationStatus');
    if(manager){$('m2Identity').appendChild(manager);manager.classList.remove('muted')}
    if(shift)$('m2ShiftSlot').appendChild(shift);
    if(admin){admin.title='Настройки и менеджеры';admin.setAttribute('aria-label','Настройки и менеджеры')}
    const publications=document.createElement('a');publications.id='m2PublicationsLink';publications.href='/manager/publications.php';publications.textContent='Публикации';publications.style.textDecoration='none';publications.hidden=true;
    const syncPublications=()=>{publications.hidden=!!S.authExpired||S.manager?.role!=='admin'||!!admin?.classList.contains('hidden');};
    const clients=document.createElement('a');clients.href='/manager2/clients.php';clients.textContent='Компании';clients.className='actionBtn';clients.style.textDecoration='none';
    const placeAdmin=()=>{const slot=$('m2AdminSlot');if(admin)slot.appendChild(admin);slot.appendChild(clients);publications.className='actionBtn';slot.appendChild(publications);syncPublications()};
    if(admin)new MutationObserver(syncPublications).observe(admin,{attributes:true,attributeFilter:['class']});
    if(manager)new MutationObserver(syncPublications).observe(manager,{childList:true,subtree:true});
    new MutationObserver(syncPublications).observe(document.body,{attributes:true,attributeFilter:['class']});
    if(health)$('m2NotificationSlot').appendChild(health);placeAdmin();
    const shortcuts=document.querySelector('.taskShortcuts');if(shortcuts){const details=document.createElement('details');details.className='m2TaskFilters';details.innerHTML='<summary>Быстрые фильтры</summary>';$('filtersPanel').prepend(details);details.appendChild(shortcuts);const source=shortcuts.querySelector('.sourceShortcut');if(source)shortcuts.appendChild(source)}
    const hint=document.createElement('p');hint.id='m2SectionHint';hint.className='m2SectionHint';hint.hidden=true;document.querySelector('.inboxHead .brandRow').after(hint);
    const quick=document.createElement('div');quick.className='m2TaskQuickFilters';quick.hidden=true;hint.after(quick);
    const attach=document.querySelector('.attachBtn');
    if(attach){attach.tabIndex=0;attach.setAttribute('role','button');attach.setAttribute('aria-label','Прикрепить файл');attach.addEventListener('keydown',e=>{if(e.key==='Enter'||e.key===' '){e.preventDefault();const input=$('replyFile');if(input&&!input.disabled)input.click()}})}
    $('mobileLeadBtn').hidden=true;$('mobileLeadBtn').tabIndex=-1;$('mobileLeadBtn').setAttribute('aria-hidden','true');
    const clientCardClose=$('mobileLeadClose');clientCardClose.textContent='×';clientCardClose.title='Закрыть карточку клиента';clientCardClose.setAttribute('aria-label','Закрыть карточку клиента');
    const clientCardHeader=document.querySelector('.leadZone>.zoneHead');clientCardHeader.insertBefore(clientCardClose,clientCardHeader.querySelector('.leadHeaderActions'));
    const header=document.querySelector('.leadZone .brand');if(header)header.textContent='Карточка клиента';
    const clientName=document.createElement('span');clientName.id='m2ClientName';clientName.className='m2ClientName';document.querySelector('.leadHeaderText').appendChild(clientName);
    const syncClientName=()=>{clientName.textContent=S.current?$('conversationTitle').textContent:'';syncConversationMenu();syncClientCard()};new MutationObserver(syncClientName).observe($('conversationTitle'),{childList:true,subtree:true});syncClientName();
    $('conversationTitle').addEventListener('click',e=>openClientCard(e.currentTarget));
    document.querySelectorAll('[data-m2-nav]').forEach(b=>b.addEventListener('click',()=>navigate(b.dataset.m2Nav)));
    const dialog=$('m2Notifications');
    const logout=$('m2Logout'),logoutError=$('m2LogoutError');
    logout.onclick=async()=>{
      if(S.logoutPending)return;
      logout.disabled=true;logout.textContent='Выходим…';logoutError.hidden=true;
      try{
        const result=await W.logout();
        if(result?.ok){dialog.close();return}
        logoutError.textContent='Не удалось подтвердить выход. Проверьте соединение и попробуйте ещё раз.';logoutError.hidden=false;
      }finally{logout.disabled=false;logout.textContent='Выйти'}
    };
    $('m2NotificationButton').onclick=()=>{notificationOpener=document.activeElement;dialog.showModal();window.WorkspaceV2Notifications?.openConnections($('m2NotificationSlot'))};
    $('m2NotificationsClose').onclick=()=>dialog.close();dialog.addEventListener('close',()=>notificationOpener?.focus({preventScroll:true}));
    dialog.addEventListener('click',e=>{if(e.target!==dialog)return;const r=dialog.getBoundingClientRect();if(e.clientX<r.left||e.clientX>r.right||e.clientY<r.top||e.clientY>r.bottom)dialog.close()});
    if(health){const update=()=>{const kind=health.classList.contains('ok')?'healthy':health.classList.contains('critical')?'error':health.classList.contains('warn')?'warn':'';const dot=document.querySelector('.m2NotificationDot');dot.className='m2NotificationDot'+(kind?' '+kind:'');$('m2NotificationButton').title=health.textContent.trim();syncNavigation()};new MutationObserver(update).observe(health,{attributes:true,childList:true,subtree:true});update()}
    if(manager)new MutationObserver(syncNavigation).observe(manager,{childList:true,subtree:true});
    new MutationObserver(()=>{compactBoard();syncNavigation();syncClientCard()}).observe($('workspaceRoot'),{attributes:true,attributeFilter:['class']});
    new MutationObserver(compactBoard).observe($('kanbanBoard'),{childList:true});
    document.querySelector('.queueTabs').addEventListener('click',()=>{if(section==='tasks')section='dialogues';setTimeout(syncNavigation,0)});
    $('mobileLeadBtn').addEventListener('click',e=>{e.stopImmediatePropagation();openClientCard(e.currentTarget)});
    $('mobileLeadClose').addEventListener('click',()=>{if(!window.WorkspaceV2Mobile?.isMobile())closeClientCard()});
    window.addEventListener('popstate',event=>{setTimeout(()=>{if(event.workspaceOverlayHandled)return;syncClientCard();if(section==='sales'&&window.WorkspaceV2Mobile?.getScreen()==='inbox'&&S.viewMode!=='kanban'){window.WorkspaceV2Kanban.setMode('kanban');syncNavigation();void window.WorkspaceV2Inbox.load({preserveScroll:true});}if(window.WorkspaceV2Mobile?.getScreen()==='conversation'&&clientCardOpener?.isConnected)clientCardOpener.focus({preventScroll:true})},0)});
    window.addEventListener('resize',()=>{if(window.WorkspaceV2Mobile?.isMobile()&&$('workspaceRoot').classList.contains('m2ClientCardOpen'))$('workspaceRoot').classList.remove('m2ClientCardOpen');syncClientCard()});
    $('leadZone').addEventListener('keydown',e=>{if(e.key==='Escape'&&!window.WorkspaceV2Mobile?.isMobile()&&!e.target.closest('dialog')){e.preventDefault();closeClientCard()}});
    document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!e.target.closest?.('dialog'))document.querySelectorAll('.m2ConversationMenu[open]').forEach(d=>{d.open=false;d.querySelector('summary').focus()})});
    updateClock();setInterval(updateClock,60000);syncNavigation();
  }
  installSelectionLoader();
  window.Manager2Presentation={enhanceLeadCard,enhanceTasks,enhanceConversationActions,focusConversationTool,registerConversationTool,conversationHistoryTarget,revealTaskDraft,revealTaskPlanner,budgetFact,navigate,syncNavigation,listFilters,salesCoverage,showInboxTaskSections:()=>section==='tasks',enhanceInbox,enhanceInboxMarkers,ownershipSignal,formatInboxActivity,openClientCard,closeClientCard,syncClientCard,syncSelectionLauncher,openPromiseSelectionForTask,revealInboxSearch,syncPersonalChrome};
  init();
})();
