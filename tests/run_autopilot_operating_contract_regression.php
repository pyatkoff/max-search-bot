<?php

declare(strict_types=1);
$root=dirname(__DIR__);
$files=['START_HERE.md','AGENTS.md','README.md','docs/PRODUCT.md','docs/AUTOPILOT.md','docs/OPERATIONS.md','docs/REPO_MAP.md','docs/ARCHITECTURE.md','docs/REFACTOR_ROADMAP.md'];
$failed=0;$passed=0;
function contractCheck(string $name,bool $ok):void{global$failed,$passed;if($ok){echo "PASS  {$name}\n";$passed++;return;}echo "FAIL  {$name}\n";$failed++;}
function contractSection(string $document,string $heading):string{$start=strpos($document,$heading."\n");if($start===false)return '';$end=strpos($document,"\n## ",$start+strlen($heading));return $end===false?substr($document,$start):substr($document,$start,$end-$start);}
foreach($files as $path)contractCheck("exists {$path}",is_file($root.'/'.$path)&&filesize($root.'/'.$path)>0);
$start=(string)@file_get_contents($root.'/START_HERE.md');
$agents=(string)@file_get_contents($root.'/AGENTS.md');
$product=(string)@file_get_contents($root.'/docs/PRODUCT.md');
$readme=(string)@file_get_contents($root.'/README.md');
$autopilot=(string)@file_get_contents($root.'/docs/AUTOPILOT.md');
$ops=(string)@file_get_contents($root.'/docs/OPERATIONS.md');
$map=(string)@file_get_contents($root.'/docs/REPO_MAP.md');
$roadmap=(string)@file_get_contents($root.'/docs/REFACTOR_ROADMAP.md');
$s2=strpos($start,'PR S2');$d1=strpos($start,'PR D1');$d2=strpos($start,'PR D2');$d3=strpos($start,'PR D3');$d4=strpos($start,'PR D4');$d5=strpos($start,'PR D5');$d6=strpos($start,'PR D6');$phaseE=$d6===false?false:strpos($start,'## Phase E',$d6);
contractCheck('start here is the current first-read handoff',strpos($start,'Read this file first')!==false&&strpos($agents,'Read `START_HERE.md` first')!==false&&strpos($autopilot,'Read `START_HERE.md`, then `AGENTS.md`')!==false);
contractCheck('start here records completed phase C and P0 containments',strpos($start,'Phase C Manager technical structure is complete')!==false&&strpos($start,'P0 public AI-log exposure was contained in PR #660')!==false&&strpos($start,'P0 public MAX webhook-log exposure was contained in PR #715')!==false&&strpos($start,'raw MAX request bodies are no longer persisted')!==false&&strpos($start,'deploy removes legacy `tmp_in.txt` / `tmp_out.txt`')!==false&&strpos($start,'no rollback may restore raw request-body logging')!==false);
contractCheck('start here records completed MAX idempotency inventory without runtime authority',strpos($start,'read-only MAX event idempotency inventory shipped production-green in PR #717')!==false&&strpos($start,'fail-open missing IDs/storage')!==false&&strpos($start,'authorizes no runtime change or migration')!==false&&strpos($start,'aggregate repeated-callback flags alone are not a confirmed defect')!==false&&strpos($start,'do not authorize a runtime or schema slice')!==false&&strpos($start,'concrete duplicate/lost event is confirmed')!==false);
contractCheck('start here records the completed independent slice order',$s2!==false&&$d1!==false&&$d2!==false&&$d3!==false&&$d4!==false&&$d5!==false&&$d6!==false&&$phaseE!==false&&$s2<$d1&&$d1<$d2&&$d2<$d3&&$d3<$d4&&$d4<$d5&&$d5<$d6&&$d6<$phaseE);
contractCheck('start here records the current Phase D and E checkpoint',strpos($start,'Phase D is complete through the selected low-risk slices')!==false&&strpos($start,'meal callback contract and update-only runtime slice shipped in PRs #680 and #681')!==false&&strpos($start,"Phase E's read-only handoff inventory and the first two proven consolidations")!==false&&strpos($start,"Anna's healthy green state was naturally confirmed")!==false&&strpos($start,'remaining Phase E inventory was re-audited and no further exact duplicate responsibility was proven')!==false);
contractCheck('date wizard writers are production-green and AI remains a distinct boundary',strpos($start,'country free-text update-only slice shipped production-green in PR #705')!==false&&strpos($start,'read-only date-flow contract inventory shipped production-green in PR #707')!==false&&strpos($start,'side-effect-free `DateValueContract` shipped production-green in PR #709')!==false&&strpos($start,'date-selection callback and wizard free-text update-only slices shipped production-green in PRs #711 and #713')!==false&&strpos($start,'stale/duplicate, pending-month and edit coverage')!==false&&strpos($start,'Callback and wizard message paths now share exact calendar-valid `DD.MM.YYYY` projection')!==false&&strpos($start,'preserving their distinct guards, pending-month ownership and progression')!==false&&strpos($start,'AI date path intentionally remains on `NeedApplicationService::applyParameters`')!==false&&strpos($start,'upsert semantics and an explicit `NativeDateService::isTodayOrFuture` policy')!==false&&strpos($start,'must not be mechanically moved to the existing-step boundary')!==false&&strpos($start,'direct mutation inventory is now 27 caller groups and 47 occurrences')!==false&&strpos($start,'remaining trip-value entries are canonical storage/application wrappers')!==false&&strpos($start,"Phase D's authorized mutation cleanup and Phase E's proven handoff consolidations are therefore stopped")!==false&&strpos($start,'Do not create another cleanup PR merely to reduce counts')!==false&&strpos($start,'confirmed production/customer defect or a newly authorized product priority')!==false);
contractCheck('remaining fallback working-hours checks stay independent',strpos($start,'one bounds candidate selection')!==false&&strpos($start,'rechecks policy inside the per-conversation lock')!==false&&strpos($start,'Do not collapse that safety check')!==false);
contractCheck('post-tour repairs are complete without claiming natural confirmation',strpos($start,'verified in PR #721')!==false&&strpos($start,'PR #722 under the owner')!==false&&strpos($start,'Natural post-deploy')!==false&&strpos($start,'help confirmation is still pending')!==false&&strpos($start,'Phone')!==false&&strpos($start,'input and upstream manager ownership are untouched')!==false);
contractCheck('owner backlog exception preserves truthful diagnostics and technical gates',strpos($start,'Delayed human replies / accepted-without-reply backlog alone no longer stop')!==false&&strpos($start,'Keep `manager_response_ok` and counts truthful')!==false&&strpos($start,'This exception does not cover a')!==false&&strpos($start,'technical CI/deploy/provenance/migration/TLS/webhook/diagnostic-publication failure')!==false&&strpos($start,'It authorizes no shift, routing, lead-delivery, phone-policy or business-data change')!==false&&strpos($autopilot,'Preserve `manager_response_ok` and the real counts')!==false&&strpos($autopilot,'This does not waive confirmed message/lead delivery')!==false);
contractCheck('start here preserves mutation semantic boundaries',strpos($start,'`saveLastValue` updates an existing wizard row')!==false&&strpos($start,'callback payload IDs are not automatically equivalent')!==false&&strpos($start,'preserve `InteractionGuard`')!==false);
contractCheck('live evidence cannot authorize protected changes',strpos($start,'Live evidence can confirm and reprioritize a defect, but it cannot authorize')!==false&&strpos($start,'Changing any of them requires explicit user authorization for that exact change')!==false);
contractCheck('neighbouring projects always need exact authorization',strpos($start,'every exact neighbouring project always requires separate explicit authorization')!==false&&strpos($map,'Do not infer permission from a shared domain')!==false);
contractCheck('start here inherits canonical priority',strpos($start,'Use the canonical priority order in `AGENTS.md`')!==false&&strpos($agents,'## Product priority')!==false);
contractCheck('obsolete roadmap sequence is superseded',strpos($roadmap,'former sequence here is superseded')!==false&&strpos($roadmap,'`START_HERE.md` is the current execution sequence')!==false);
contractCheck('security containments accept safe denial and cannot roll back',strpos($start,'accepted 403/404 response')!==false&&strpos($start,'Never restore public AI logs')!==false&&strpos($start,'both public paths to return 403/404')!==false&&strpos($start,'Never restore raw MAX webhook-body logging')!==false&&strpos($start,'public `tmp_in.txt` / `tmp_out.txt`')!==false);
contractCheck('every merged sha has deploy tls and webhook gates',strpos($start,'After every merge, before starting another PR')!==false&&strpos($start,'strict MAX TLS on the exact SHA')!==false&&strpos($start,'MAX and Telegram webhook checks succeed')!==false&&strpos($start,'Prefer a new revert PR')!==false);
contractCheck('deploy provenance uses fresh authoritative main',strpos($start,'authoritative current `main` ref')!==false&&strpos($start,'never trust a stale local `origin/main`')!==false);
contractCheck('scope forbids neighbouring project edits',strpos($agents,'Work only inside `pyatkoff/max-search-bot`')!==false&&strpos($map,'Explicitly out of scope')!==false);
contractCheck('metrika and lead mechanism are protected',strpos($agents,'Yandex Metrica counters, goals')!==false&&strpos($agents,'existing lead-sending destination/mechanism')!==false);
contractCheck('live conversations precede roadmap cleanup',strpos($agents,'fresh live conversations')!==false&&strpos($autopilot,'Inspect fresh live conversations first')!==false);
contractCheck('priority keeps UX above roadmap refactor',strpos($agents,'dialogue, search, manager-workspace or responsive UX friction')!==false&&strpos($agents,'roadmap product work')!==false);
foreach(['AGENTS.md'=>contractSection($agents,'## Handoff policy'),'docs/PRODUCT.md'=>contractSection($product,'## Working-hours handoff')] as $path=>$policy){
    contractCheck("{$path} current handoff keeps Moscow hours and optional phone",strpos($policy,'11:00–21:00 Europe/Moscow')!==false&&strpos($policy,'phone capture is optional and never gates handoff')!==false);
    contractCheck("{$path} current handoff accepts explicit requests at any hour",strpos($policy,'every explicit manager request and non-hotel manager-first source enters `waiting_manager` at any hour')!==false&&strpos($policy,'outside working hours, keep that handoff')!==false);
    contractCheck("{$path} current hotel entries collect needs before handoff",strpos($policy,'hotel-channel and feed entries collect useful missing trip needs first')!==false&&strpos($policy,'an explicit manager request still uses immediate handoff')!==false&&strpos($policy,'the qualifying flow uses canonical manager handoff before confirming it')!==false);
    contractCheck("{$path} current waiting stays quiet without automatic phone offers",strpos($policy,'initial manager-entry greeting only for a new handoff')!==false&&strpos($policy,'no duplicate queue events or push')!==false&&strpos($policy,'after the initial manager-entry greeting, ordinary customer messages')!==false&&strpos($policy,'notification and no bot reply')!==false&&strpos($policy,'automatic five-minute phone offers are disabled')!==false&&strpos($policy,'contact/manual-phone actions remain customer initiated')!==false&&strpos($policy,'after 5 minutes without a manager reply')===false);
}
$protected=contractSection($start,'## Protected behavior');
contractCheck('current handoff summary delegates to current policy rather than historical acceptance',strpos($protected,'`AGENTS.md` and `docs/PRODUCT.md`')!==false&&strpos($protected,'11:00–21:00 Europe/Moscow')!==false&&strpos($protected,'automatic five-minute phone offers disabled')!==false&&strpos($protected,'do not restore superseded policy')!==false&&strpos($protected,'10:00–20:00 Europe/Kaliningrad')===false&&strpos($protected,'one phone offer after five minutes')===false);
contractCheck('readme requires checked PR and sole publisher release',strpos($readme,'required `regression` and `guard` checks must pass before merge')!==false&&strpos($readme,'repeat fresh release-priority admission, acquire the sole publisher')!==false&&strpos($readme,'automatic publisher release for the exact merged source')!==false&&strpos($readme,'push to `main`;')===false&&strpos($readme,'Until the deploy workflow is fully gated')===false);
contractCheck('manager shift state cannot be auto-corrected',strpos($agents,'operator-controlled manager `is_working` state')!==false&&strpos($ops,'Never auto-enable a manager')!==false);
contractCheck('required CI remains merge gate',strpos($agents,'merge only after required CI is green')!==false&&strpos($autopilot,'Required PR CI must be green')!==false);
contractCheck('production completion requires diagnostics',strpos($ops,'production diagnostics transfer')!==false&&strpos($autopilot,'production diagnostics download')!==false);
contractCheck('canonical snapshots are documented',strpos($ops,'tools/production_snapshot.php')!==false&&strpos($ops,'tools/live_session_snapshot.php')!==false);
contractCheck('visual QA baseline is explicit',strpos($agents,'390, 430, 768 and 1440 CSS px')!==false);
$resume = contractSection($start, '## Resume or start');
$context = (string)file_get_contents($root.'/docs/CODEX_CONTEXT.md');
contractCheck('task routing links to verification depth',
    strpos(contractSection($start, '## Task routing'), '(docs/CODEX_CONTEXT.md#verification-depth)') !== false
    && trim(contractSection($context, '## Verification depth')) !== '');
$corrections = contractSection($context, '## Learning from corrections');
contractCheck('task routing links to correction handling',
    str_contains(contractSection($start, '## Task routing'), '(docs/CODEX_CONTEXT.md#learning-from-corrections)')
    && $corrections !== '');
$correctionSteps = [
    'Scope the correction' => ['one-off inputs', 'counterexample'],
    'Choose the owner' => ['authorized source', 'regression test'],
    'Verify the write' => ['Read back', 'ID and revision'],
    'Check later use' => ['new input', 'keep reuse unverified'],
];
foreach ($correctionSteps as $step => $requirements) {
    $parts = explode("**{$step}.**", $corrections, 2);
    $body = preg_replace('/\s+/', ' ', explode('**', $parts[1] ?? '', 2)[0]);
    $missing = array_filter($requirements, static fn(string $term): bool => !str_contains($body, $term));
    contractCheck("correction handling covers {$step}", $missing === []);
}
$transfer = contractSection($context, '## Continuing in another chat');
contractCheck('resume routes a chat change to the existing checkpoint',
    str_contains($resume, '(docs/CODEX_CONTEXT.md#continuing-in-another-chat)')
    && str_contains($transfer, '(#leave-one-checkpoint)'));
$transfer = preg_replace('/\s+/', ' ', $transfer);
foreach ([
    'history coverage' => ['decisions and restrictions', 'history boundary', 'material revision'],
    'destination acceptance' => ['intended chat', 'previous schedule', 'read the checkpoint', 'Never restart a stopped task'],
    'finding identity' => ['unchanged', 'changed risk', 'novelty unknown', 'confirmed delivery', 'uncertain delivery pending'],
    'recurrence review' => ['independent failure', 'affected version', 'missed', '(AUTOPILOT.md#manager3-recurring-defects)'],
] as $topic => $terms) {
    $missing = array_filter($terms, static fn(string $term): bool => !str_contains($transfer, $term));
    contractCheck("chat transfer covers {$topic}", $missing === []);
}
$checks = contractSection($context, '## Execution checks');
contractCheck('task routing includes execution checks',
    str_contains(contractSection($start, '## Task routing'), '(docs/CODEX_CONTEXT.md#execution-checks)'));
foreach (['Required steps', 'Watching CI', 'Access blockers'] as $heading) {
    contractCheck("execution checks cover {$heading}", str_contains($checks, "### {$heading}\n"));
}
$sections = [];
foreach (array_slice(preg_split('/^### /m', $checks), 1) as $block) {
    [$heading, $body] = explode("\n", $block, 2);
    $sections[trim($heading)] = preg_replace('/\s+/', ' ', $body);
}
foreach ([
    'report limits' => ['Short reports', 'material failure', 'unknown outcome', 'cannot be concluded'],
    'report coverage' => ['Short reports', 'checked and expected', 'unverified', 'original evidence'],
    'failure context' => [
        'Repeated tool failures', 'consult the existing blocker', 'target and version', 'access context', 'retry condition',
    ],
    'failure diagnosis' => [
        'Repeated tool failures', 'authoritative source', 'Do not guess IDs or switch accounts',
        'check the tree at the exact revision', 'An access error cannot prove absence',
    ],
    'safe retry' => [
        'Repeated tool failures', 'unchanged refusal', 'mandatory fresh checks', 'transient', 'Retry-After',
        'by ID before repeating', 'Never replay a confirmed write',
    ],
] as $topic => $terms) {
    $heading = array_shift($terms);
    $body = $sections[$heading] ?? '';
    $missing = array_filter($terms, static fn(string $term): bool => !str_contains($body, $term));
    contractCheck("execution policy covers {$topic}", $missing === []);
}
contractCheck('resume points to the current checkpoint journal',
    strpos($resume, '[#1122](https://github.com/pyatkoff/max-search-bot/issues/1122)') !== false);
contractCheck('roadmap is not permanent knowledge store',
    strpos(contractSection($autopilot, '## Roadmap rule'), 'Durable rules belong in repository docs') !== false);
// Check active instructions only: dated evidence must keep its original issue.
$tasks = (string)file_get_contents($root.'/docs/AGENT_TASKS.md');
foreach ([
    'agent instructions' => contractSection($agents, '## Evidence and verification'),
    'autopilot' => contractSection($autopilot, '## One pass'),
    'roadmap' => contractSection($autopilot, '## Roadmap rule'),
    'post-deploy' => contractSection($tasks, '## Stop conditions'),
    'document owners' => contractSection($tasks, '## Documentation ownership'),
] as $name => $section) {
    $target = ($name === 'agent instructions' ? '' : '../').'START_HERE.md#resume-or-start';
    contractCheck("{$name} uses the shared checkpoint route",
        strpos($section, '[checkpoint journal]('.$target.')') !== false
        && !preg_match('~(?:#|/issues/)55\b~', $section));
}
echo "\n--------------------------\nTOTAL ".($passed+$failed)." | PASS {$passed} | FAIL {$failed}\n";
exit($failed?1:0);
