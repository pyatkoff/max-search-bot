<?php

declare(strict_types=1);
$root=dirname(__DIR__);
$index=(string)file_get_contents($root.'/manager/index.php');
$core=(string)file_get_contents($root.'/manager/assets/workspace-v2.js');
$inbox=(string)file_get_contents($root.'/manager/assets/workspace-v2-inbox.js');
$filters=(string)file_get_contents($root.'/manager/assets/workspace-v2-filters.js');
$conversation=(string)file_get_contents($root.'/manager/assets/workspace-v2-conversation.js');
$jump=(string)file_get_contents($root.'/manager/assets/workspace-v2-jump.js');
$shortcuts=(string)file_get_contents($root.'/manager/assets/workspace-v2-shortcuts.js');
$bootstrap=(string)file_get_contents($root.'/manager/assets/workspace-v2-bootstrap.js');
$lead=(string)file_get_contents($root.'/manager/assets/workspace-v2-lead-card.js');
$tasks=(string)file_get_contents($root.'/manager/assets/workspace-v2-tasks.js');
$pipeline=(string)file_get_contents($root.'/manager/assets/workspace-v2-pipeline.js');
$taskDraft=(string)file_get_contents($root.'/manager/assets/workspace-v2-task-draft.js');
$passed=0;$failed=0;
function stableCheck(string $name,bool $ok):void{global$passed,$failed;if($ok){echo "PASS  {$name}\n";$passed++;return;}echo "FAIL  {$name}\n";$failed++;}
$entry=(string)file_get_contents($root.'/manager2/index.php');
stableCheck('Manager2 loads the shared template without redirecting its own entry',
    str_contains($entry,"\$managerWorkspacePresentation='manager2'")
    &&str_contains($entry,"require dirname(__DIR__).'/manager/index.php'")
    &&!str_contains($entry,"header('Location:")
    &&str_contains($index,"if(!\$manager2 && PHP_SAPI!=='cli')")
    &&substr_count($index,"header('Location:")===1);
stableCheck('shared template owns all workspace zones',strpos($index,'workspace-v2.php')===false&&strpos($index,'id="workspaceRoot"')!==false&&strpos($index,'class="zone inboxZone"')!==false&&strpos($index,'id="conversationZone"')!==false&&strpos($index,'id="leadZone"')!==false);
stableCheck('explicit index canonicalizes without network navigation',strpos($core,'history.replaceState')!==false&&strpos($core,"location.replace(")===false&&strpos($core,'/\\/index\\.php$/')!==false&&strpos($core,'workspace-v2')===false);
stableCheck('opening a lead does not force a full inbox reload',strpos($conversation,"await window.WorkspaceV2Inbox?.load()")===false&&strpos($conversation,'WorkspaceV2Inbox?.markActive')!==false);
$listRender=explode('async function load(',explode('function renderList(',$inbox,2)[1]??'',2)[0];
// Scroll restoration is a behavior contract: the actual-source Node runner
// covers retained rows, moved anchors, clamping, explicit reset and no-op writes.
// Keep it in the canonical Manager gate without pinning assignment syntax here.
$requiredChecks=require $root.'/tests/required_checks_manifest.php';
stableCheck('inbox scroll and reading-anchor behavior has a required actual-source regression',in_array('node tests/run_manager_inbox_fallback_behavior_regression.js',$requiredChecks['manager']??[],true)&&is_file($root.'/tests/run_manager_inbox_fallback_behavior_regression.js'));
stableCheck('inbox refresh reconciles native rows instead of clearing the list',strpos($listRender,'reconcileListNodes(box,nodes)')!==false&&strpos($listRender,'record?.scope===scope&&record.signature===signature')!==false&&strpos($listRender,'box.replaceChildren')===false&&strpos($listRender,'box.innerHTML')===false&&strpos($inbox,'box.insertBefore(node,cursor)')!==false);
stableCheck('inbox DOM metadata is weakly owned and selection is restored without moving it to changed text',strpos($inbox,'const rowViews=new WeakMap()')!==false&&strpos($inbox,'anchor.textContent!==saved.anchorText')!==false&&strpos($inbox,'focus.textContent!==saved.focusText')!==false&&strpos($listRender,'restoreListSelection(box,selection)')!==false);
stableCheck('same-conversation refresh can preserve transcript position',strpos($conversation,'distanceFromBottom')!==false&&strpos($conversation,'preserveMessageScroll')!==false&&strpos($conversation,'stickToBottom')!==false);
stableCheck('long transcripts expose a dedicated jump-to-latest control without owning message rendering',strpos($index,"workspaceAsset('workspace-v2-jump.js')")!==false&&strpos($index,"workspaceAsset('workspace-v2-jump.css')")!==false&&strpos($jump,"distanceFromLatest()>48")!==false&&strpos($jump,"box.addEventListener('scroll',onScroll")!==false&&strpos($jump,"scrollToLatest({smooth:true})")!==false&&strpos($jump,'MutationObserver')!==false&&strpos($jump,'replaceChildren')===false);
stableCheck('jump-to-latest remains hidden at the latest message and before a conversation is selected',strpos($jump,"hasConversation=Number(S.current||0)>0")!==false&&strpos($jump,"button.classList.toggle('hidden',!(hasConversation&&farFromLatest))")!==false);
stableCheck('workspace keyboard shortcuts are isolated and bound through the canonical workspace bootstrap',strpos($index,"workspaceAsset('workspace-v2-shortcuts.js')")!==false&&strpos($shortcuts,'window.WorkspaceV2Shortcuts=')!==false&&strpos($shortcuts,"document.addEventListener('keydown',onKeydown)")!==false&&strpos($shortcuts,'replaceChildren')===false&&strpos($core,'window.WorkspaceV2Shortcuts?.bind()')!==false);
stableCheck('shortcuts keep search composer and lead card, restrict attention to legacy and protect typing',strpos($shortcuts,"e.key==='/')")!==false&&strpos($shortcuts,"key==='j'&&!window.Manager2Presentation&&openNextAttention()")!==false&&strpos($shortcuts,"key==='j'&&!window.Manager2Presentation){e.preventDefault();void window.WorkspaceV2Conversation?.nextWaiting?.()")!==false&&strpos($shortcuts,"key==='r'&&focusComposer()")!==false&&strpos($shortcuts,"key==='l'&&openLeadCard()")!==false&&strpos($shortcuts,'if(editable)return')!==false&&strpos($shortcuts,"target.tagName")!==false&&strpos($shortcuts,'e.defaultPrevented||e.repeat||e.isComposing||e.keyCode===229')!==false);
stableCheck('attention shortcut only targets visible inbox urgency or unread evidence',strpos($shortcuts,"#inboxList .leadItem")!==false&&strpos($shortcuts,"classList.contains('waitUrgent')")!==false&&strpos($shortcuts,"classList.contains('waitWarn')")!==false&&strpos($shortcuts,"querySelector('.unreadBadge')")!==false&&strpos($shortcuts,"(next?.querySelector('.m2RowOpen')||next)?.click()")!==false);
stableCheck('shortcuts advertise available search composer and card keys and legacy-only attention',strpos($shortcuts,"setAttribute('aria-keyshortcuts','/')")!==false&&strpos($shortcuts,"if(!window.Manager2Presentation)$('inboxList')?.setAttribute('aria-keyshortcuts','Alt+J')")!==false&&strpos($shortcuts,"setAttribute('aria-keyshortcuts','Alt+R')")!==false&&strpos($shortcuts,"(window.Manager2Presentation?$('conversationTitle'):$('mobileLeadBtn'))?.setAttribute('aria-keyshortcuts','Alt+L')")!==false);
stableCheck('workspace bootstrap only starts the canonical workspace',strpos($bootstrap,'WorkspaceV2?.boot()')!==false&&strpos($bootstrap,'workspace-v2-lead-summary-copy.js')===false&&strpos($bootstrap,'WorkspaceV2LeadSummaryCopy')===false);
stableCheck('lead task mutations refresh only target-pinned lead data',strpos($lead,'WorkspaceV2Tasks.render(root,{tasks,canEdit,conversationId})')!==false&&strpos($tasks,'refreshLeadData({refreshInbox:true,conversationId:target})')!==false&&strpos($tasks,'WorkspaceV2Conversation.open(S.current)')===false&&strpos($conversation,'conversationId=S.current')!==false&&strpos($conversation,'const current=()=>!S.authExpired&&Number(S.current)===target')!==false&&strpos($conversation,'S.authGeneration===authGeneration&&openSeq===generation')!==false);
stableCheck('pipeline mutations use target-pinned refresh and do not reopen transcript',substr_count($pipeline,'await refreshAfterSave(target)')>=2&&strpos($pipeline,'refreshLeadData({refreshInbox:true,conversationId:target})')!==false&&strpos($pipeline,'WorkspaceV2Conversation.open(S.current)')===false);
stableCheck('filters intentionally reset inbox scroll through dedicated filter owner',strpos($filters,'async function apply()')!==false&&strpos($filters,'load({preserveScroll:false})')!==false&&substr_count($filters,'await apply()')>=5&&strpos($pipeline,'load({preserveScroll:false})')===false);
stableCheck('task draft persistence is isolated in its own workspace module',strpos($index,"workspaceAsset('workspace-v2-task-draft.js')")!==false&&strpos($taskDraft,'window.WorkspaceV2TaskDraft=')!==false&&strpos($taskDraft,'workspaceV2.taskDraft.')!==false&&strpos($taskDraft,'sessionStorage')!==false);
stableCheck('task drafts are scoped per lead and fail open around browser storage',strpos($taskDraft,'currentId()')!==false&&strpos($taskDraft,'keyFor(id=currentId())')!==false&&substr_count($taskDraft,'catch(e)')>=3);
stableCheck('successful task creation does not restore a stale draft during lead refresh',strpos($taskDraft,'pending.set(key,operation)')!==false&&strpos($taskDraft,'if(saved&&!creating)')!==false&&strpos($taskDraft,'operation.generation===generation()')!==false&&strpos($taskDraft,'pending.get(operation.key)===operation')!==false&&strpos($taskDraft,'pending.delete(operation.key)')!==false);
echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";exit($failed?1:0);
