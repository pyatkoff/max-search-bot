<?php

declare(strict_types=1);

$root=dirname(__DIR__);
$page=(string)file_get_contents($root.'/manager/index.php');
$core=(string)file_get_contents($root.'/manager/assets/workspace-v2.js');
$js=(string)file_get_contents($root.'/manager/assets/workspace-v2-inbox.js');
$filters=(string)file_get_contents($root.'/manager/assets/workspace-v2-filters.js');
$pipeline=(string)file_get_contents($root.'/manager/assets/workspace-v2-pipeline.js');
$bootstrap=(string)file_get_contents($root.'/manager/assets/workspace-v2-bootstrap.js');
$pipelineApi=(string)file_get_contents($root.'/manager/pipeline-api.php');
$managerApi=(string)file_get_contents($root.'/manager/api.php');
$personalApi=(string)file_get_contents($root.'/manager/personal-workspace-api.php');
$filterService=(string)file_get_contents($root.'/services/ManagerWorkspaceFilterService.php');
$leadInbox=(string)file_get_contents($root.'/services/ManagerLeadInboxService.php');
$conversationService=(string)file_get_contents($root.'/services/ManagerConversationService.php');
$sourceHandling=(string)file_get_contents($root.'/services/SourceHandlingService.php');
$css=(string)file_get_contents($root.'/manager/assets/workspace-v2-inbox.css');
$passed=0;$failed=0;
function inboxCheck(string $name,bool $ok):void{global$passed,$failed;if($ok){echo "PASS  {$name}\n";$passed++;return;}echo "FAIL  {$name}\n";$failed++;}
function inboxAssetLoaded(string $html,string $file):bool{return strpos($html,'assets/'.$file)!==false||strpos($html,"workspaceAsset('{$file}')")!==false;}

inboxCheck('workspace loads dedicated inbox stylesheet',inboxAssetLoaded($page,'workspace-v2-inbox.css'));
inboxCheck('workspace loads dedicated filter behavior module',inboxAssetLoaded($page,'workspace-v2-filters.js'));
inboxCheck('search is primary and advanced filters are collapsible',strpos($page,'id="leadSearch"')!==false&&strpos($page,'id="filtersToggle"')!==false&&strpos($page,'id="filtersPanel" class="filtersPanel hidden"')!==false);
inboxCheck('advanced filters preserve stage tag outcome and task semantics',strpos($page,'id="leadStageFilter"')!==false&&strpos($page,'id="leadTagFilter"')!==false&&strpos($page,'id="leadOutcomeFilter"')!==false&&strpos($page,'id="leadTaskFilter"')!==false);
inboxCheck('advanced filters expose project source and assigned manager',strpos($page,'id="leadProjectFilter"')!==false&&strpos($page,'id="leadSourceFilter"')!==false&&strpos($page,'id="leadManagerFilter"')!==false&&strpos($page,'Не назначен')!==false);
inboxCheck('filter badge and reset are explicit',strpos($page,'id="filtersCount"')!==false&&strpos($page,'id="clearFilters"')!==false&&strpos($filters,'activeFilterCount')!==false&&strpos($filters,"S.leadProjectFilter='*'")!==false&&strpos($filters,"S.leadManagerFilter=''")!==false);
inboxCheck('directory filters persist in workspace session state',strpos($filters,'project:S.leadProjectFilter')!==false&&strpos($filters,'source:Number(S.leadSourceFilter')!==false&&strpos($filters,'manager:S.leadManagerFilter')!==false&&strpos($filters,'saved.project')!==false&&strpos($filters,'saved.source')!==false&&strpos($filters,'saved.manager')!==false);
inboxCheck('source choices follow selected project',strpos($filters,'function sourceRowsForProject')!==false&&strpos($filters,"String(s.project_key||'')===project")!==false&&strpos($filters,'S.leadSourceFilter=0')!==false);
inboxCheck('unknown source is a first-class filter choice',strpos($filters,'<option value="-1">⚠ Источник не определён</option>')!==false&&strpos($filters,'sourceFilter!==-1')!==false&&strpos($filters,'current===-1')!==false);
inboxCheck('unknown source has one-click shortcut synchronized with canonical source filter',strpos($page,'data-source-filter="-1"')!==false&&strpos($page,'⚠ Без источника')!==false&&strpos($filters,'function syncSourceShortcuts()')!==false&&strpos($filters,'function setSourceShortcut(value)')!==false&&strpos($filters,"S.leadSourceFilter=next")!==false&&strpos($filters,"source.value=String(next)")!==false&&strpos($filters,".sourceShortcut[data-source-filter]")!==false);
inboxCheck('unknown source filter matches only conversations without source id',strpos($pipelineApi,'$sourceId===-1')!==false&&strpos($pipelineApi,"(int)(\$r['source_id']??0)<=0")!==false);
inboxCheck('unknown source is visibly marked on cards and details',strpos($leadInbox,'⚠ Источник не определён')!==false&&strpos($leadInbox,"\$sourceId<=0")!==false);
inboxCheck('unknown source keeps AI as the safe initial behavior',strpos($sourceHandling,"COALESCE(s.handling_mode,'ai') AS handling_mode")!==false&&strpos($sourceHandling,"mode===self::AI")!==false);
inboxCheck('manager picker is admin-only in UI',strpos($filters,"const isAdmin=S.manager?.role==='admin'")!==false&&strpos($filters,"managerWrap.classList.toggle('hidden',!isAdmin)")!==false);
inboxCheck('workspace loads read-only filter directory alongside pipeline catalog',strpos($core,"pipe('filter_options')")!==false&&strpos($core,'S.filterSources')!==false&&strpos($core,'S.filterManagers')!==false);
inboxCheck('inbox sends project source and current-owner filters',strpos($js,"project_key:S.leadProjectFilter||'*'")!==false&&strpos($js,'source_id:Number(S.leadSourceFilter||0)')!==false&&strpos($js,"manager_filter:S.manager?.role==='admin'")!==false);
inboxCheck('pipeline API gates manager filtering to admin role',strpos($pipelineApi,'$managerFilter=$isAdmin?')!==false&&strpos($pipelineApi,'manager_filter')!==false);
inboxCheck('pipeline API applies concrete source id without changing routing',strpos($pipelineApi,"data['source_id']")!==false&&strpos($pipelineApi,"r['source_id']")!==false&&strpos($pipelineApi,'===$sourceId')!==false);
inboxCheck('filter directory limits sources to accessible projects',strpos($filterService,'ProjectAccessService::projectsForManager')!==false&&strpos($filterService,'WHERE s.is_active=1 AND p.project_key IN')!==false);
inboxCheck('filter directory exposes managers only to admins',strpos($filterService,'ManagerAuthService::isAdmin($manager)?ManagerConversationService::filterManagers')!==false);
inboxCheck('lead cards use compact identity trip preview action hierarchy',strpos($js,'leadPrimary')!==false&&strpos($js,'leadAvatar')!==false&&strpos($js,'leadTrip')!==false&&strpos($js,'leadPreview')!==false&&strpos($js,'leadActionRow')!==false);
inboxCheck('lead cards keep urgency unread stage outcome and task evidence',strpos($js,'unreadBadge')!==false&&strpos($js,'leadStageCompact')!==false&&strpos($js,'leadTaskCompact')!==false&&strpos($js,'leadWaitCompact')!==false&&strpos($js,'leadOutcomeCompact')!==false);
inboxCheck('lead cards expose responsible manager or explicit unassigned owner',strpos($js,"manager||'Не назначен'")!==false&&strpos($js,'leadManagerSignal')!==false&&strpos($js,"?'':' unassigned'")!==false);
inboxCheck('lead cards expose the response activity timestamp through the existing field',strpos($js,'function formatLastActivity')!==false&&strpos($js,"c.last_message_at||c.started_at||''")!==false&&strpos($js,'leadActivityTime')!==false&&strpos($js,'Последняя активность')!==false);
inboxCheck('all inbox responses project display clocks once after canonical list processing',substr_count($managerApi,'ManagerConversationService::displayRows(ManagerAiInboxStatusService::decorate($rows,')===1&&!str_contains($managerApi,"\$queue==='all'&&!ManagerAvailabilityService::isWorking")&&str_contains($pipelineApi,'ManagerConversationService::displayRows($rows)')&&str_contains($personalApi,"ManagerConversationService::displayRows(\$result['conversations'])"));
inboxCheck('AI preview formatting uses exact sender metadata while every preview remains escaped',strpos($conversationService,'AS last_sender_type')!==false&&strpos($js,"messagePreview(c.last_text||'Нет последнего сообщения',c.last_sender_type,c.last_preview_text)")!==false&&strpos($js,'<div class="leadPreview">${esc(preview)}</div>')!==false);
inboxCheck('activity formatting uses the shared compact Moscow clock',inboxAssetLoaded($page,'manager-time.js')&&strpos($js,"function formatLastActivity(value){return window.ManagerTime.format(value,{separator:' · '})}")!==false);
inboxCheck('opened conversations clear local unread and invalidate only an actually removed badge projection',strpos($js,'function markRead(id=S.current)')!==false&&strpos($js,"const badge=el.querySelector('.unreadBadge');if(!badge)return")!==false&&strpos($js,'if(view)view.signature=null;badge.remove()')!==false&&strpos($js,'markRead,autoRefresh')!==false);
inboxCheck('ordinary open outcome is not rendered as permanent visual noise',strpos($js,"outcome==='won'||outcome==='lost'")!==false);
// The required actual-source runner verifies position/anchor preservation,
// changed-selection reset, clamping and absence of redundant scroll writes.
$requiredChecks=require $root.'/tests/required_checks_manifest.php';
inboxCheck('inbox scroll preservation and changed-selection reset have a required actual-source regression',in_array('node tests/run_manager_inbox_fallback_behavior_regression.js',$requiredChecks['manager']??[],true)&&is_file($root.'/tests/run_manager_inbox_fallback_behavior_regression.js'));
inboxCheck('waiting leads auto-refresh while workspace stays open',strpos($js,'const AUTO_REFRESH_MS=15000')!==false&&strpos($js,'setInterval(()=>autoRefresh(false),AUTO_REFRESH_MS)')!==false&&strpos($js,'load({preserveScroll:true})')!==false);
inboxCheck('auto-refresh resumes immediately after returning to workspace without polling hidden tabs',strpos($js,"document.visibilityState==='hidden'")!==false&&strpos($js,"document.addEventListener('visibilitychange'")!==false&&strpos($js,"window.addEventListener('focus'")!==false&&strpos($js,"document.visibilityState==='visible'")!==false);
inboxCheck('historical requested queue is absent from primary navigation',strpos($page,'data-q="requested"')===false&&strpos($page,'<button data-q="mine">Мои</button>')!==false&&strpos($bootstrap,'ensureManagerRequestQueue')===false&&strpos($bootstrap,"createElement('button')")===false&&strpos($bootstrap,'window.WorkspaceV2?.boot()')!==false);
inboxCheck('manager-request queue reuses canonical waiting_manager lifecycle event',strpos($conversationService,"if(\$queue==='requested')")!==false&&str_contains($conversationService,'self::queuePredicate($queue,$managerId,$isAdmin,$args,$rawWaiting,$aggregateWaiting)')&&strpos($conversationService,"self::latestManagerRequestSql('c').' IS NOT NULL'")!==false&&strpos($conversationService,"event_type='waiting_manager'")!==false);
inboxCheck('manager-request queue preserves non-admin ownership visibility and newest-request ordering',strpos($conversationService,"if(!\$isAdmin){\$sql.=' AND (c.manager_id IS NULL OR c.manager_id=?)';\$args[]=\$managerId;}")!==false&&str_contains($conversationService,'self::queuePredicate($queue,$managerId,$isAdmin,$args,$rawWaiting,$aggregateWaiting)')&&strpos($conversationService,"\$queue==='requested'?'manager_request_at DESC'")!==false);
inboxCheck('mobile inbox has dedicated compact treatment',strpos($css,'@media(max-width:520px)')!==false&&strpos($css,'.inboxSearchRow')!==false&&strpos($css,'.filtersToggle:before')!==false&&strpos($css,'.leadPrimary')!==false);
inboxCheck('redesign does not mutate shifts metrika or routing bonuses',stripos($js.$filters.$pipeline.$pipelineApi.$filterService.$leadInbox.$bootstrap.$conversationService.$css,'set_working')===false&&stripos($js.$filters.$pipeline.$filterService.$leadInbox.$bootstrap.$conversationService.$css,'metrika')===false&&stripos($js.$filters.$pipeline.$filterService.$leadInbox.$bootstrap.$conversationService.$css,'yclid')===false&&stripos($filterService.$leadInbox.$conversationService,'bonus')===false);

require_once $root.'/services/ManagerConversationService.php';
$recordedUnix=(new DateTimeImmutable('2026-11-04T07:26:00Z'))->getTimestamp();
$clockRow=['id'=>501,'last_text'=>'Синтетическое сообщение','last_direction'=>'outbound','last_sender_type'=>'ai',
    'last_message_at'=>'2026-11-04 10:26:00','started_at'=>'2026-11-04 10:25:00',
    'last_metadata_json'=>json_encode(ConversationRecordClock::stamp(['private_marker'=>'private-clock-marker'],$recordedUnix),JSON_THROW_ON_ERROR)];
$internalClockRows=ManagerConversationService::decorateLastMessagePreviews([$clockRow]);
$beforeClockDisplay=$internalClockRows;
$displayClockRows=ManagerConversationService::displayRows($internalClockRows);
inboxCheck('internal inbox clock retains its raw routing and sorting value',$internalClockRows[0]['last_message_at']==='2026-11-04 10:26:00'&&$internalClockRows[0]['last_message_recorded_at']==='2026-11-04T07:26:00Z');
inboxCheck('browser inbox uses the recorded instant without changing internal rows',$displayClockRows[0]['last_message_at']==='2026-11-04T07:26:00Z'&&$internalClockRows===$beforeClockDisplay&&$displayClockRows[0]['id']===501&&$displayClockRows[0]['started_at']===$clockRow['started_at']);
inboxCheck('inbox response omits intermediate clock and private metadata',!array_key_exists('last_message_recorded_at',$displayClockRows[0])&&!array_key_exists('last_metadata_json',$displayClockRows[0])&&!str_contains(json_encode($displayClockRows,JSON_THROW_ON_ERROR),'private-clock-marker'));
foreach([null,'{malformed',json_encode(['_recorded_clock'=>['version'=>1,'basis'=>'server_recording_unix','unix'=>(string)$recordedUnix]],JSON_THROW_ON_ERROR)] as $invalidClock){
    $unknownClockRow=array_replace($clockRow,['last_metadata_json'=>$invalidClock]);
    $unknownClockDisplay=ManagerConversationService::displayRows(ManagerConversationService::decorateLastMessagePreviews([$unknownClockRow]));
    inboxCheck('unmarked or invalid inbox clock is not guessed',$unknownClockDisplay[0]['last_message_at']===$unknownClockRow['last_message_at']&&!array_key_exists('last_message_recorded_at',$unknownClockDisplay[0]));
}
$raw='g1_1234abcd_show_tours';
$buttonRow=['id'=>1,'last_text'=>$raw,'last_direction'=>'inbound','last_sender_type'=>'customer','last_metadata_json'=>'{"type":"callback","username":"private-test"}'];
$label='Нажата кнопка «Показать туры»';
foreach ([
    ['generated button',[], $label],
    ['legacy button',['last_text'=>'show_tours'], $label],
    ['ordinary typed code',['last_metadata_json'=>'{"type":"message"}'], $raw],
    ['missing metadata',['last_metadata_json'=>null], $raw],
    ['malformed metadata',['last_metadata_json'=>'{'], $raw],
    ['non-object metadata',['last_metadata_json'=>'42'], $raw],
    ['outbound text',['last_direction'=>'outbound'], $raw],
    ['manager text',['last_sender_type'=>'manager'], $raw],
    ['AI text',['last_sender_type'=>'ai'], $raw],
    ['manager help',['last_text'=>'manager_after_tours'], 'Нажата кнопка «Нужна помощь с подбором»'],
    ['generated manager help',['last_text'=>'g1_1234abcd_manager_after_tours'], 'Нажата кнопка «Нужна помощь с подбором»'],
    ['party selection',['last_text'=>'adults_2'], 'Нажата кнопка «2 взрослых»'],
    ['date selection',['last_text'=>'pick_date_04.11.2026'], 'Нажата кнопка выбора даты: 04.11.2026'],
    ['back navigation',['last_text'=>'back_check'], 'Нажата кнопка возврата к параметрам поездки'],
    ['unknown action',['last_text'=>'g1_1234abcd_future_action'], 'Клиент нажал кнопку'],
    ['invalid generation',['last_text'=>'g1_invalid_show_tours'], 'Клиент нажал кнопку'],
    ['unsafe callback',['last_text'=>'<img src=x onerror=alert(1)>'], 'Клиент нажал кнопку'],
    ['literal manager code',['last_text'=>'manager_after_tours','last_metadata_json'=>'{"type":"message"}'], 'manager_after_tours'],
    ['literal unsafe text',['last_text'=>'<img src=x onerror=alert(1)>','last_metadata_json'=>'{"type":"message"}'], '<img src=x onerror=alert(1)>'],
] as [$name,$override,$expected]) {
    $input=array_replace($buttonRow,$override);
    $output=ManagerConversationService::decorateLastMessagePreviews([$input])[0];
    inboxCheck($name.' has correct display text',$output['last_preview_text']===$expected);
    inboxCheck($name.' preserves raw search text',$output['last_text']===$input['last_text']);
    inboxCheck($name.' does not expose raw metadata',!array_key_exists('last_metadata_json',$output));
}
$waiting=$buttonRow+['awaiting_first_reply'=>1,'wait_age_seconds'=>600];
$waiting=ManagerConversationService::decorateLastMessagePreviews([$waiting])[0];
inboxCheck('waiting prefix is identical for raw and display text',str_replace($raw,'',$waiting['last_text'])===str_replace($label,'',$waiting['last_preview_text'])&&$waiting['last_preview_text']!==$label);
$unavailable=ManagerConversationService::decorateLastMessagePreviews([$buttonRow],[1=>['category'=>'suspended']])[0];
inboxCheck('delivery failure remains neutral and visible with readable callback',$unavailable['last_preview_text']==='Клиент недоступен в MAX · '.$label);
inboxCheck('delivery failure keeps existing raw preview',$unavailable['last_text']==='Клиент недоступен в MAX · '.$raw);

$like='tour_like_123_0123456789abcdef01234567';
foreach([$like,'g1_1234abcd_'.$like] as $payload){
    $input=array_replace($buttonRow,['last_text'=>$payload]);
    $output=ManagerConversationService::decorateLastMessagePreviews([$input])[0];
    inboxCheck('like callback has readable legacy and current previews',$output['last_text']==='Нажата кнопка «Нравится»'&&$output['last_preview_text']===$output['last_text']);
    inboxCheck('like callback token is absent from browser projection',!str_contains(json_encode($output),'0123456789abcdef01234567'));
    $input['last_metadata_json']='{"type":"message"}';
    $output=ManagerConversationService::decorateLastMessagePreviews([$input])[0];
    inboxCheck('typed like payload stays literal',$output['last_text']===$payload&&$output['last_preview_text']===$payload);
}

echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed?1:0);
