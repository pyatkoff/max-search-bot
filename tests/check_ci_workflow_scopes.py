#!/usr/bin/env python3
"""Exercise workflow gate programs and their dependency wiring without browsers."""
import itertools
import fnmatch
import json
import os
import tempfile
from pathlib import Path
import subprocess
import yaml

root = Path(__file__).resolve().parent.parent
workflows = root / '.github/workflows'
load = lambda name: yaml.safe_load((workflows / name).read_text())
regression = load('regression-tests.yml')['jobs']
visual = load('workspace-v2-visual-qa.yml')['jobs']
checks = 0

def check(condition, message):
    global checks
    assert condition, message
    checks += 1

def gate_passes(job, env, step_name=None):
    step = next(s for s in job['steps'] if s.get('name') == step_name) if step_name else job['steps'][-1]
    return subprocess.run(['bash', '-e', '-c', step['run']], env={**os.environ, 'HOTEL_PROOF':'false', 'HOTEL_RESULT':'skipped', **env}, capture_output=True).returncode == 0

# Required regression owns PR policy validation. Known companions omit only
# the identical selftest prelude, never their selector or native checks.
scope_steps = load('ci-change-scope.yml')['jobs']['scope']['steps']
policy_steps = [step for step in scope_steps if step.get('name') == 'Verify CI selection rules']
check(len(policy_steps) == 1, 'exactly one canonical policy validation step')
policy = policy_steps[0]
check(policy.get('if') == "github.event_name != 'pull_request' || !contains(fromJSON('[\"Workspace V2 visual QA\",\"Workspace incoming sound\",\"Channel post context\"]'), github.workflow)", 'only known PR companions may omit duplicate policy validation')
check(not policy.get('continue-on-error', False), 'policy validation failures remain fatal')
for command in ['node tests/run_ci_change_scope_regression.js', 'node tests/run_oauth_browser_report_regression.js', 'python3 tests/check_ci_workflow_scopes.py']:
    check(command in policy['run'], 'required policy validation retains ' + command)
selection_steps = [step for step in scope_steps if step.get('id') == 'scope']
check(len(selection_steps) == 1 and not selection_steps[0].get('if') and not selection_steps[0].get('continue-on-error', False), 'every caller must run the fail-closed selector')
check(load('regression-tests.yml')['name'] == 'Regression tests', 'required regression always owns PR policy validation')
for filename, name in [('workspace-v2-visual-qa.yml', 'Workspace V2 visual QA'), ('workspace-sound.yml', 'Workspace incoming sound'), ('channel-post-context.yml', 'Channel post context')]:
    check(load(filename)['name'] == name, 'known companion name changed: ' + filename)
for filename in ['regression-tests.yml', 'workspace-sound.yml', 'channel-post-context.yml', 'manager-personal-capacity.yml']:
    concurrency = load(filename).get('concurrency', {})
    check(concurrency.get('cancel-in-progress') == "${{ github.event_name == 'pull_request' }}", 'only superseded PRs may be cancelled: ' + filename)
    check(concurrency.get('group') == "ci-${{ github.workflow }}-${{ github.event_name == 'pull_request' && format('pr-{0}', github.event.pull_request.number) || format('run-{0}-{1}', github.run_id, github.run_attempt) }}", 'PR/workflow isolation and unique manual runs required: ' + filename)

check(set(regression['regression']['needs']) == {'change-scope','inventory','php-syntax','required','prepared-mysql','appleservice39-mysql','hotel-catalogue','oauth'}, 'regression must await all branches')
# Source-result aggregation and mutable release admission are separate steps.
# Exercise every old truth-table case below against the source gate, while the
# existing Node policy suite executes admission/failure behavior with API fixtures.
aggregate = regression['regression']
source_gates = [s for s in aggregate['steps'] if s.get('name') == 'Require every gate']
admissions = [s for s in aggregate['steps'] if s.get('name') == 'Respect ready release priority']
check(len(source_gates) == len(admissions) == 1, 'one source gate and one final release admission')
source_gate, admission = source_gates[0], admissions[0]
check(not source_gate.get('if') and not source_gate.get('continue-on-error', False), 'source-result failures remain fatal')
check(aggregate['steps'].index(source_gate) < aggregate['steps'].index(admission), 'admission cannot replace source-result aggregation')
check(admission.get('if') == "github.event_name == 'pull_request'", 'every PR needs release admission; manual validation cannot merge')
check(admission.get('run') == 'node tools/release_priority.js' and not admission.get('continue-on-error', False), 'canonical admission executes and fails closed')
check(not aggregate.get('continue-on-error', False), 'aggregate cannot hide admission refusal')
check(aggregate.get('permissions') == {'contents': 'read', 'pull-requests': 'read'}, 'release admission cannot mutate GitHub state')
check(admission.get('env', {}).get('GITHUB_TOKEN') == '${{ secrets.GITHUB_TOKEN }}', 'admission uses only the built-in read capability')
checkout = next(s for s in aggregate['steps'] if s.get('uses') == 'actions/checkout@v4')
check(aggregate['steps'].index(checkout) < aggregate['steps'].index(admission) and checkout.get('with', {}).get('persist-credentials') is False, 'admission reads checked source without persisted token')
check(set(visual['screenshots']['needs']) == {'change-scope','full-screenshots','oauth-browser','tour-browser'}, 'visual aggregate must await all profile branches')
for name in ['regression-tests.yml','workspace-v2-visual-qa.yml','workspace-sound.yml','channel-post-context.yml']:
    check(load(name)['jobs']['change-scope']['uses'] == './.github/workflows/ci-change-scope.yml', name + ' must use canonical selector')
for name, jobs in [('workspace-v2-visual-qa.yml',['selection','firefox-history','firefox-notifications']),('workspace-sound.yml',['sound','native-mysql']),('channel-post-context.yml',['browser','native-mysql'])]:
    for job in jobs:
        check(load(name)['jobs'][job]['if'] == "needs.change-scope.outputs.mode == 'full'", name + '/' + job + ' must require full mode')
        check('change-scope' in load(name)['jobs'][job]['needs'], name + '/' + job + ' must await selector')
sound = load('workspace-sound.yml')['jobs']['sound']
check(set(sound['strategy']['matrix']['browser']) == {'chromium', 'webkit'}, 'sound keeps both browser engines')
sound_steps = {step['name']: step for step in sound['steps'] if 'name' in step}
for name, command in [
    ('Sound controller unit regression', 'node tests/notification-sound/client.unit.js'),
    ('Read-only authentication bootstrap regression', 'php tests/notification-sound/bootstrap-readonly.php'),
    ('Read-only feed regression', 'php tests/notification-sound/feed.php'),
]:
    step = sound_steps[name]
    check(step['run'] == command and step.get('if') == "matrix.browser == 'chromium'"
          and not step.get('continue-on-error', False), name + ' must run once and remain fatal')
browser_sound = sound_steps['Touch, audio scheduling and deduplication']
check(browser_sound.get('if') == 'success() || failure()' and '--browser=${{ matrix.browser }}' in browser_sound['run']
      and not browser_sound.get('continue-on-error', False), 'sound must exercise both browsers even after a regression fails')
for job in ['required','prepared-mysql','appleservice39-mysql']:
    check('change-scope' in regression[job]['needs'],job+' awaits canonical selector')
check(regression['required']['if'] == "needs.change-scope.outputs.mode == 'full' || needs.change-scope.outputs.mode == 'tour-selection'", 'every selection profile retains architecture')
check(regression['prepared-mysql']['if'] == "(needs.change-scope.outputs.mode == 'full' && (needs.change-scope.outputs.backend == 'full' || needs.change-scope.outputs.backend == 'telegram-public-observer')) || (needs.change-scope.outputs.mode == 'tour-selection' && needs.change-scope.outputs.backend != 'selection-style')", 'the observer retains all shared native MySQL groups')
expected_exclude = "${{ fromJSON(((needs.change-scope.outputs.mode == 'tour-selection' && needs.change-scope.outputs.backend == 'selection-style') || (needs.change-scope.outputs.mode == 'full' && needs.change-scope.outputs.backend == 'workspace-style')) && '[{\"group\":\"dialogue\"},{\"group\":\"website\"},{\"group\":\"manager\"},{\"group\":\"diagnostics\"}]' || (needs.change-scope.outputs.backend == 'hotel-catalogue-data' && '[{\"group\":\"manager\"},{\"group\":\"apple-coverage\"},{\"group\":\"apple-device\"}]') || (needs.change-scope.outputs.backend == 'telegram-public-observer' && '[{\"group\":\"apple-coverage\"},{\"group\":\"apple-device\"}]') || '[]') }}"
check(regression['required']['strategy']['matrix'] == {
    'group':['architecture','apple-coverage','apple-device','dialogue','website','manager','diagnostics'], 'exclude':expected_exclude},
    'catalogue excludes unrelated Manager2 tests and styling retains its existing matrix')
pr_required = next(s for s in regression['required']['steps'] if s.get('name') == 'Run required group')
check(pr_required['env']['BACKEND_PROFILE'] == '${{ needs.change-scope.outputs.backend }}'
      and pr_required['env']['REQUIRED_CHECK_GROUP'] == '${{ matrix.group }}'
      and not pr_required.get('if') and not pr_required.get('continue-on-error')
      and '"$BACKEND_PROFILE" == telegram-public-observer' in pr_required['run']
      and 'php tests/run_required_group.php architecture "$BACKEND_PROFILE"' in pr_required['run']
      and 'php tests/run_required_group.php architecture ci-architecture-core' in pr_required['run']
      and 'php tests/run_required_group.php architecture "ci-$REQUIRED_CHECK_GROUP"' in pr_required['run'],
      'PR architecture uses the proven profile without skipping the required group')
check(source_gate['env']['BACKEND_PROFILE'] == '${{ needs.change-scope.outputs.backend }}', 'aggregate uses the actual backend selection')
hotel_job = regression['hotel-catalogue']
check(hotel_job['needs'] == 'change-scope' and hotel_job['if'] ==
      "needs.change-scope.outputs.backend == 'hotel-catalogue-data' || needs.change-scope.outputs.hotel-proof == 'true'",
      'hotel job runs for exact data and rules commissioning')
check(hotel_job['permissions'] == {'contents':'read'} and
      all(not s.get('if') and not s.get('continue-on-error', False) for s in hotel_job['steps']),
      'hotel data verification stays read-only and fatal')
hotel_check_script = root/'tools/check_hotel_catalogue_scope.sh'
check(hotel_job['steps'][-1]['run'] == 'bash tools/check_hotel_catalogue_scope.sh', 'PR catalogue uses the canonical suite')
check(hotel_check_script.read_text().splitlines() == [
    '#!/usr/bin/env bash', 'set -euo pipefail', '',
    'php tests/run_manager_ai_draft_context_regression.php --hotel-knowledge-read',
    'php tests/run_manager_ai_draft_context_regression.php --hotel-knowledge-http',
    'php tests/run_manager_ai_draft_service_regression.php',
    'php tests/run_manager_preparation_mcp_regression.php',
], 'exact catalogue, HTTP, AI and MCP consumer regressions are mandatory')
check(source_gate['env']['HOTEL_RESULT'] == '${{ needs.hotel-catalogue.result }}' and
      source_gate['env']['HOTEL_PROOF'] == '${{ needs.change-scope.outputs.hotel-proof }}',
      'hotel proof uses only actual canonical outputs')
pilot_mysql = regression['appleservice39-mysql']
check(pilot_mysql['if'] == "(needs.change-scope.outputs.mode == 'full' && needs.change-scope.outputs.backend == 'full') || (needs.change-scope.outputs.mode == 'tour-selection' && needs.change-scope.outputs.backend != 'selection-style')"
      and pilot_mysql['needs'] == 'change-scope'
      and pilot_mysql['runs-on'] == 'ubuntu-latest'
      and pilot_mysql['timeout-minutes'] == 8
      and not pilot_mysql.get('continue-on-error', False),
      'pilot native CAS is a fatal required job for each full backend profile')
check(pilot_mysql['services'] == {'mysql': {
    'image':'mysql:8.0',
    'env':{'MYSQL_ROOT_PASSWORD':'as39-test-only','MYSQL_ROOT_HOST':'%','MYSQL_DATABASE':'appleservice39_publisher_test'},
    'ports':['3306:3306'],
    'options':'--health-cmd="mysqladmin ping -h 127.0.0.1 -pas39-test-only" --health-interval=5s --health-timeout=5s --health-retries=20',
}}, 'pilot claims require their own isolated native database and readiness gate')
pilot_steps = pilot_mysql['steps']
check(len(pilot_steps) == 3
      and pilot_steps[0] == {'uses':'actions/checkout@v4'}
      and pilot_steps[1] == {'uses':'shivammathur/setup-php@v2','with':{
          'php-version':'8.3','extensions':'curl, mbstring, pdo_mysql','coverage':'none'}}
      and all('if' not in step and not step.get('continue-on-error', False) for step in pilot_steps),
      'native pilot fixture uses checked source and cannot be skipped or suppress failure')
check(pilot_steps[2]['run'] == 'php tests/mysql/appleservice39-publisher.php'
      and pilot_steps[2]['env'] == {
          'APPLESERVICE39_TEST_MYSQL_DSN':'mysql:host=127.0.0.1;port=3306;dbname=appleservice39_publisher_test;charset=utf8mb4',
          'APPLESERVICE39_TEST_MYSQL_USER':'root','APPLESERVICE39_TEST_MYSQL_PASSWORD':'as39-test-only'},
      'actual migration and independent claim workers execute on the isolated fixture')
check(source_gate['env']['APPLESERVICE39_MYSQL_RESULT'] == '${{ needs.appleservice39-mysql.result }}',
      'required aggregate consumes the actual pilot native job result')
observer_gate = source_gate['run'].split('full:telegram-public-observer)', 1)[-1].split(';;', 1)[0]
check('test "$REQUIRED_RESULT" = success' in observer_gate
      and 'test "$PREPARED_MYSQL_RESULT" = success' in observer_gate
      and 'test "$APPLESERVICE39_MYSQL_RESULT" = skipped' in observer_gate,
      'observer excludes the pilot native fixture and keeps the whole shared stack')
apple_publisher = load('publish-appleservice39-pilot.yml')
check('native-mysql' not in apple_publisher['jobs'],
      'pilot native fixture has one mandatory aggregate owner')
apple_events = apple_publisher.get('on', apple_publisher.get(True))
check(set(apple_events) == {'push', 'workflow_dispatch'}
      and apple_publisher['jobs']['publish']['needs'] == 'regression',
      'standalone Apple publisher still gates each publication and no longer repeats PR CI')
apple_preflight = next(s for s in apple_publisher['jobs']['regression']['steps'] if 'run' in s)
apple_checks = [line for line in apple_preflight['run'].splitlines() if line.startswith('php tests/')]
architecture_manifest = (root/'tests/required_checks_manifest.php').read_text().split("'architecture' => [", 1)[1].split('    ],', 1)[0]
check(len(apple_checks) == len(set(apple_checks)) == 6
      and all("'" + command + "'" in architecture_manifest for command in apple_checks)
      and 'php -l tools/publish_appleservice39_pilot.php' in apple_preflight['run']
      and not apple_preflight.get('if') and not apple_preflight.get('continue-on-error'),
      'all publishing regressions belong to mandatory architecture and the real publisher keeps its own preflight')
scope_document = load('ci-change-scope.yml')
scope_events = scope_document.get('on',scope_document.get(True))
check(scope_events['workflow_call']['outputs']['backend']['value'] == '${{ jobs.scope.outputs.backend }}'
      and scope_document['jobs']['scope']['outputs']['backend'] == '${{ steps.scope.outputs.backend }}',
      'backend profile is bound through the canonical scope job')
scope_step = next(step for step in scope_document['jobs']['scope']['steps'] if step.get('id') == 'scope')
check('["workspace-style", "hotel-catalogue-data", "telegram-public-observer"].includes(result.backend)' in scope_step['run'],
      'the canonical workflow passes through the exact observer backend')
check('node tests/check_ci_selection_style_scope.js' in policy['run'], 'style selector selftests are mandatory')
check("needs.change-scope.outputs.mode == 'full'" in visual['browser-tests']['if'], 'full browser assembler must not run after OAuth-only skips')
check(set(visual['full-screenshots']['needs']) == {'browser-tests','firefox-history','firefox-notifications'}, 'full screenshot proof preserves all engines and Firefox')
for job_name, pattern, destination in [
    ('browser-tests', 'workspace-v2-part-${{ github.sha }}-${{ matrix.browser }}-[0-3]',
     'parts/${{ matrix.browser }}'),
    ('full-screenshots', 'workspace-v2-visual-${{ github.sha }}-{chromium,webkit}', 'evidence'),
]:
    downloads = [step['with'] for step in visual[job_name]['steps']
                 if step.get('uses') == 'actions/download-artifact@v4']
    check(downloads == [{'pattern': pattern, 'path': destination, 'merge-multiple': False}],
          f'{job_name} downloads exact current-run archives once into separate named directories')
check(visual['oauth-browser']['strategy']['matrix']['browser'] == ['chromium','webkit'], 'OAuth requires both browser engines')
oauth_steps = '\n'.join(s.get('run','') for s in visual['oauth-browser']['steps'])
check("--grep 'OAuth native (allow|deny|legacy policy control)'" in oauth_steps, 'OAuth scope must execute only native consent tests' )
check('verify_oauth_browser_report.js oauth-browser.json' in oauth_steps, 'OAuth cannot pass with missing or skipped consent cases')
check('tools/ci_change_scope.js' in str(load('ci-change-scope.yml')), 'canonical selector must execute')
tour=visual['tour-browser']
tour_parts=visual['tour-browser-parts']
visual_document=load('workspace-v2-visual-qa.yml')
visual_events=visual_document.get('on',visual_document.get(True))
visual_paths=visual_events['pull_request']['paths']
def visual_triggered(*changed_paths, patterns=visual_paths):
    # GitHub applies ordered include/exclude patterns to each changed path,
    # then starts the workflow if any path remains included.
    for changed_path in changed_paths:
        included=False
        for pattern in patterns:
            excluded=pattern.startswith('!')
            if fnmatch.fnmatchcase(changed_path,pattern[1:] if excluded else pattern):
                included=not excluded
        if included:
            return True
    return False

manager2_documentation='manager2/README.md'
manager2_release_tools=['tools/manager2_style_release.js','tools/catalogue_release_transaction.js',
                       'tests/support/manager2-style-release.php']
for name in ['workspace-v2-visual-qa.yml','channel-post-context.yml']:
    workflow=load(name)
    events=workflow.get('on',workflow.get(True))
    paths=events['pull_request']['paths']
    check(not visual_triggered(manager2_documentation, patterns=paths),
          'Manager2 release documentation alone must not start '+name)
    check(not visual_triggered(manager2_documentation, *manager2_release_tools, patterns=paths),
          'the supported CLI-only release diff must not start '+name)
    for runtime_path in ['manager2/index.php','manager2/workspace-style.php','manager2/workspace-chrome.php',
                         'manager2/assets/manager2.js','manager2/assets/manager2.css','manager/index.php',
                         'services/Manager2WorkspaceStyle.php']:
        check(visual_triggered(runtime_path,patterns=paths),
              'Manager2 reader and runtime need coverage for '+runtime_path+' in '+name)
        check(visual_triggered(manager2_documentation,runtime_path,patterns=paths),
              'Manager2 documentation must preserve runtime coverage for '+runtime_path+' in '+name)
    check('workflow_dispatch' in events and visual_triggered('.github/workflows/'+name,patterns=paths),
          'manual and workflow change coverage remain available for '+name)

component_paths=json.loads(subprocess.check_output(['node','-e',"process.stdout.write(JSON.stringify([...require('./tools/ci_change_scope').TOUR_SELECTION_PATHS]))"],cwd=root))
regression_document=load('regression-tests.yml')
regression_events=regression_document.get('on',regression_document.get(True))
check('paths' not in regression_events['pull_request'] and 'paths-ignore' not in regression_events['pull_request'], 'every component change retains required backend regression invocation')
for component_path in component_paths:
    if not component_path.endswith('.md'):
        check(visual_triggered(component_path),'component path would skip its native gate: '+component_path)
editor_manifest='modules/tour-selections/editor.json'
check(visual_triggered(editor_manifest),'manifest-only releases and contract changes need their selected native gate')
check(visual_triggered('modules/tour-selections/editor-tours.php'),'wrapper-only edits must run complete native selection coverage')
check(visual_triggered('tests/visual/fixtures/selection-private-editor.js'),'private editor fixture-only edits must run complete native selection coverage')
editor_document=load('tour-selection-editor-module.yml')
editor_events=editor_document.get('on',editor_document.get(True))
for event in ['pull_request','push']:
    for editor_path in [editor_manifest,'modules/tour-selections/editor-tours.php','manager/assets/workspace-v2-tour-selection.js','manager/assets/workspace-v2-tour-selection.css']:
        check(any(fnmatch.fnmatchcase(editor_path,pattern) for pattern in editor_events[event]['paths']),event+' must retain the exact editor package gate: '+editor_path)
editor_steps='\n'.join(step.get('run','') for step in editor_document['jobs']['editor-module']['steps'])
for command in ['python3 tests/run_tour_selection_editor_module.py','node tests/run_tour_selection_editor_host.js',
                'python3 modules/tour-selections/build-editor.py build','python3 modules/tour-selections/build-editor.py verify',
                'php modules/tour-selections/tests/test_editor_deploy.php','php tests/run_tour_selection_editor_private.php']:
    check(command in editor_steps,'component scope cannot remove package, host, install/rollback or private HTTP proof: '+command)
collector_readme='extensions/selection-collector/README.md'
check(not visual_triggered(collector_readme),'collector README-only change must not launch the full native panel')
for runtime_path in ['extensions/selection-collector/popup.js','extensions/selection-collector/manifest.json',
                     'extensions/selection-collector/build_package.py','extensions/selection-collector/anytour-selection-collector.zip',
                     'extensions/selection-collector/new-adapter.js']:
    check(visual_triggered(runtime_path),'collector runtime/package path must retain a native gate: '+runtime_path)
    check(visual_triggered(collector_readme,runtime_path),'README must not suppress another changed runtime path: '+runtime_path)
check(tour['strategy']['matrix']['browser']==['chromium','webkit'],'selection requires both engines')
component_condition="needs.change-scope.outputs.mode == 'tour-selection' || needs.change-scope.outputs.tour-proof == 'true'"
check(tour_parts['if']==component_condition,'CI edits commission both component parts while full gates remain')
check(tour_parts['needs']=='change-scope' and set(tour['needs'])=={'change-scope','tour-browser-parts'},'component parts and assembly retain canonical dependencies')
check(tour['if']=='always() && ('+component_condition+')','selected assembly must reject missing or failed parts')
check(tour_parts['strategy']['matrix']=={'browser':['chromium','webkit'],'part':[0,1]},'exactly two isolated parts per engine')
check(tour_parts['strategy']['fail-fast'] is False and tour['strategy']['fail-fast'] is False,'one failed part cannot cancel its successful siblings')
part_steps=tour_parts['steps']
native_list=next(s for s in part_steps if s.get('name')=='List the complete component inventory')
check(native_list['run']=='npx playwright test tests/visual/manager-tour-selection.spec.js --browser=${{ matrix.browser }} --workers=1 --forbid-only --list --reporter=json > tour-selection-expected.json','each part starts from a fresh complete unfiltered native inventory')
part_run=next(s for s in part_steps if s.get('name')=='Execute this exact component part')
part_record=next(s for s in part_steps if s.get('name')=='Require original component part evidence')
check(part_run['run']=='node tools/verify_tour_selection_browser_report.js run-part ${{ matrix.browser }} ${{ matrix.part }}','component executes the canonical exact-key allocation')
check(part_record['run']=='node tools/verify_tour_selection_browser_report.js record-part ${{ matrix.browser }} ${{ matrix.part }}','each part must verify execution before producing a receipt')
check(part_steps.index(native_list)<part_steps.index(part_run)<part_steps.index(part_record),'full listing precedes filtered execution and proof')
for step in [native_list,part_run,part_record]:
    check(not step.get('if') and not step.get('continue-on-error',False),'component evidence cannot ignore a failed producer')
part_upload=next(s for s in part_steps if s.get('uses')=='actions/upload-artifact@v4')
check(part_upload['with']['name']=='tour-selection-part-${{ matrix.browser }}-${{ matrix.part }}-${{ github.sha }}','part artifacts have source/engine/part identity')
check(part_upload['with']['path'].splitlines()==['tour-selection-part-receipt.json','tour-selection-browser.json','tour-selection-expected.json','tour-selection-filtered.json','manager2-artifacts/case-part-${{ matrix.part }}--tour-selection-*.png','test-results/**/error-context.md'],'retain all original reports and namespaced component PNG without importing full-only captures')
check(tour['env']['QA_PARTS_RESULT']=='${{ needs.tour-browser-parts.result }}','assembly uses the real matrix result')
check(tour['steps'][0]['name']=='Require successful component parts','failed parts stop assembly before any download')
for result in ['success','failure','skipped','cancelled','timed_out','']:
    check(gate_passes(tour,{'QA_PARTS_RESULT':result},'Require successful component parts')==(result=='success'),'component assembly hid matrix result '+result)
downloads=[s for s in tour['steps'] if s.get('uses')=='actions/download-artifact@v4']
check([s['with'] for s in downloads]==[
    {'name':'tour-selection-part-${{ matrix.browser }}-0-${{ github.sha }}','path':'tour-parts/${{ matrix.browser }}/part-0'},
    {'name':'tour-selection-part-${{ matrix.browser }}-1-${{ github.sha }}','path':'tour-parts/${{ matrix.browser }}/part-1'}],
    'download exactly two current-source artifacts into separate original directories')
assembly=next(s for s in tour['steps'] if s.get('name')=='Require complete current-source component evidence')
check(assembly['run']=='node tools/verify_tour_selection_browser_report.js assemble ${{ matrix.browser }} tour-parts tour-evidence' and not assembly.get('if') and not assembly.get('continue-on-error',False),'component union must verify before publication')
assembled_upload=next(s for s in tour['steps'] if s.get('uses')=='actions/upload-artifact@v4')
check(assembled_upload['with']['name']=='tour-selection-browser-${{ matrix.browser }}-${{ github.sha }}' and assembled_upload['with']['path']=='tour-evidence/' and not assembled_upload.get('if'),'stable complete component artifact retains nested original proofs only after successful assembly')
check(tour['steps'].index(assembly)<tour['steps'].index(assembled_upload),'failed proof cannot become a complete artifact')
check('playwright test' not in '\n'.join(s.get('run','') for s in tour['steps']) and 'container' not in tour,'assembly does not execute browsers again')
check(visual_triggered('tools/manager2_visual_shards.js'),'shared allocator changes require native commissioning')
plan_upload=next(step for step in visual['selection']['steps'] if step.get('id')=='plan-artifact')
check(plan_upload['uses']=='actions/upload-artifact@v4','immutable plan ID comes from actual upload')
check(visual['selection']['outputs']['plan-id']=='${{ steps.plan-artifact.outputs.artifact-id }}','selection publishes actual artifact ID')
plan_steps=visual['browser-parts']['steps']
plan_guard=next(step for step in plan_steps if step.get('name')=='Require the immutable selection plan artifact ID')
plan_download=next(step for step in plan_steps if step.get('name')=='Read exact current selection plan')
check(plan_download['with']=={'artifact-ids':'${{ needs.selection.outputs.plan-id }}','merge-multiple':True,'path':'.'},'failed-only rerun reads original immutable artifact, not a fabricated attempt name')
check(plan_steps.index(plan_guard)<plan_steps.index(plan_download),'empty ID cannot fall through to download every artifact')
prepared=json.loads((root/'tools/browser_qa_environment.json').read_text())
native_jobs={
    'workspace-v2-visual-qa.yml':['selection','browser-parts','firefox-history','firefox-notifications','oauth-browser','tour-browser-parts'],
    'channel-post-context.yml':['browser'],
    'workspace-sound.yml':['sound'],
    'workspace-photo-viewer.yml':['photo-opening'],
    'manager-personal-capacity.yml':['capacity'],
    'manager2-preview.yml':['preview-smoke'],
    'manager2-browser-measurement.yml':['browser'],
    'telegram-dialogue-archive.yml':['setup-browser'],
}
for name,jobs in native_jobs.items():
    document=load(name)
    check(document['permissions']['contents']=='read' and document['permissions']['packages']=='read',name+' only reads source/packages')
    for job_name in jobs:
        job=document['jobs'][job_name]
        check(job['container']['image']==prepared['image'] and job['env']['QA_BROWSER_IMAGE']==prepared['image'],name+'/'+job_name+' must use the committed digest')
        check(job['container']['credentials']=={'username':'${{ github.actor }}','password':'${{ secrets.GITHUB_TOKEN }}'},name+'/'+job_name+' only uses the built-in registry credential')
        check(job['container']['options']=='--init --shm-size=1g',name+'/'+job_name+' preserves browser process/shared-memory support')
        steps=job['steps']
        checkout=next(i for i,s in enumerate(steps) if s.get('uses')=='actions/checkout@v4')
        check(steps[checkout+1].get('run','').splitlines()==['chown "$(id -u):$(id -g)" "$HOME"','git config --global --add safe.directory "$GITHUB_WORKSPACE"','node /opt/manager2-qa/verify-runtime.js --require-source'],name+'/'+job_name+' must verify the actual runtime immediately after checkout')
        check(all(s.get('shell',job['defaults']['run']['shell'])=='bash /opt/manager2-qa/run {0}' for s in steps if 'run' in s),name+'/'+job_name+' cannot bypass the prepared native shell')
        check(not any(s.get('uses','').startswith(('actions/setup-node@','shivammathur/setup-php@','actions/cache@')) for s in steps),name+'/'+job_name+' must not provision another runtime/cache')
        commands='\n'.join(s.get('run','') for s in steps)
        check(not any(command in commands for command in ['apt-get','npm install','npm ci','playwright install']),name+'/'+job_name+' must not reinstall OS/browser/packages')
    events=document.get('on',document.get(True))
    for event in ['pull_request','push']:
        if event in events:
            paths=events[event]['paths']
            for source in ['.github/browser-qa/run','tools/browser_qa_environment.json','tools/browser_qa_environment.js']:
                check(any(fnmatch.fnmatchcase(source,pattern) for pattern in paths),name+' skips a prepared environment change: '+source)
check(set(load('manager2-preview.yml').get('on',load('manager2-preview.yml').get(True)))=={'push','workflow_dispatch'},'preview remains a separate non-release workflow')
builder=load('browser-qa-environment.yml')['jobs']['image']
builder_names=[s.get('name') for s in builder['steps']]
check(builder_names.index('Verify PHP and native Chromium Firefox WebKit before publication')<builder_names.index('Publish and record the immutable environment digest'),'unverified native environment cannot be published')
check(builder['permissions']=={'contents':'read','packages':'write'},'only the separate environment builder may publish a package')
for value in ['123','', '0','01','1,2','foreign','-1']:
    result=subprocess.run(['bash','-e','-c',plan_guard['run']],env={**os.environ,'PLAN_ARTIFACT_ID':value},capture_output=True).returncode
    check((result==0)==(value=='123'),'plan artifact ID guard rejected wrong value: '+value)
for mode in ['oauth','full','tour-selection','', 'invalid']:
    full_backend=mode in ['full','tour-selection']
    valid = dict(CI_MODE=mode,BACKEND_PROFILE='full',SCOPE_RESULT='success',INVENTORY_RESULT='success',SYNTAX_RESULT='success',REQUIRED_RESULT='success' if full_backend else 'skipped',PREPARED_MYSQL_RESULT='success' if full_backend else 'skipped',APPLESERVICE39_MYSQL_RESULT='success' if full_backend else 'skipped',OAUTH_RESULT='success' if mode=='oauth' else 'skipped')
    cases=[valid]
    for key in ['SCOPE_RESULT','INVENTORY_RESULT','SYNTAX_RESULT','REQUIRED_RESULT','PREPARED_MYSQL_RESULT','APPLESERVICE39_MYSQL_RESULT','OAUTH_RESULT']:
        for value in ['success','failure','skipped','cancelled','timed_out','']:
            cases.append({**valid,key:value})
    for env in cases:
        expected = env['SCOPE_RESULT'] == env['INVENTORY_RESULT'] == env['SYNTAX_RESULT'] == 'success' and ((mode == 'oauth' and env['OAUTH_RESULT'] == 'success' and env['REQUIRED_RESULT'] == env['PREPARED_MYSQL_RESULT'] == env['APPLESERVICE39_MYSQL_RESULT'] == 'skipped') or (full_backend and env['REQUIRED_RESULT'] == env['PREPARED_MYSQL_RESULT'] == env['APPLESERVICE39_MYSQL_RESULT'] == 'success' and env['OAUTH_RESULT'] == 'skipped'))
        check(gate_passes(regression['regression'],env,'Require every gate') == expected, 'regression gate accepted wrong results: ' + str(env))
# Exercise the actual aggregate, including absent/foreign profile results.
style_valid = dict(CI_MODE='tour-selection',BACKEND_PROFILE='selection-style',
    SCOPE_RESULT='success',INVENTORY_RESULT='success',SYNTAX_RESULT='success',
    REQUIRED_RESULT='success',PREPARED_MYSQL_RESULT='skipped',APPLESERVICE39_MYSQL_RESULT='skipped',OAUTH_RESULT='skipped')
check(gate_passes(aggregate,style_valid,'Require every gate'),'audited styling baseline passes')
for field in ['SCOPE_RESULT','INVENTORY_RESULT','SYNTAX_RESULT','REQUIRED_RESULT','PREPARED_MYSQL_RESULT','APPLESERVICE39_MYSQL_RESULT','OAUTH_RESULT']:
    for value in ['success','failure','skipped','cancelled','timed_out','']:
        check(gate_passes(aggregate,{**style_valid,field:value},'Require every gate') == (value == style_valid[field]),
              'styling gate cannot hide a missing or incorrect result: '+field+'='+value)
for mode,profile in itertools.product(['oauth','full','tour-selection','','unknown'],['selection-style','workspace-style','full','','unknown']):
    check(gate_passes(aggregate,{**style_valid,'CI_MODE':mode,'BACKEND_PROFILE':profile},'Require every gate')
          == ((mode == 'tour-selection' and profile == 'selection-style') or (mode == 'full' and profile == 'workspace-style')),
          'a styling result cannot certify another or missing profile')

hotel_valid = {**style_valid, 'CI_MODE':'full', 'BACKEND_PROFILE':'hotel-catalogue-data',
               'HOTEL_PROOF':'false', 'HOTEL_RESULT':'success'}
check(gate_passes(aggregate,hotel_valid,'Require every gate'),'exact hotel data profile retains mandatory consumer proof')
for field in ['HOTEL_RESULT','HOTEL_PROOF','REQUIRED_RESULT','PREPARED_MYSQL_RESULT','APPLESERVICE39_MYSQL_RESULT','CI_MODE']:
    for value in ['success','failure','skipped','cancelled','full','true','false','']:
        check(gate_passes(aggregate,{**hotel_valid,field:value},'Require every gate') == (value == hotel_valid[field]),
              'invalid or absent hotel scope evidence must fail: '+field+'='+value)
commission = {**hotel_valid, 'BACKEND_PROFILE':'full', 'HOTEL_PROOF':'true',
              'PREPARED_MYSQL_RESULT':'success','APPLESERVICE39_MYSQL_RESULT':'success'}
check(gate_passes(aggregate,commission,'Require every gate'),'rule changes require full and hotel commissioning evidence')
check(not gate_passes(aggregate,{**commission,'HOTEL_RESULT':'skipped'},'Require every gate'),
      'full rule changes cannot skip hotel commissioning evidence')

# Independently exercise the source-result gate for the new backend profile.
# Its browser mode remains full; existing full visual truth tables still apply.
workspace_valid = {**style_valid,'CI_MODE':'full','BACKEND_PROFILE':'workspace-style'}
check(gate_passes(aggregate,workspace_valid,'Require every gate'),'workspace styling baseline passes')
for field in ['SCOPE_RESULT','INVENTORY_RESULT','SYNTAX_RESULT','REQUIRED_RESULT','PREPARED_MYSQL_RESULT','APPLESERVICE39_MYSQL_RESULT','OAUTH_RESULT']:
    for value in ['success','failure','skipped','cancelled','timed_out','']:
        check(gate_passes(aggregate,{**workspace_valid,field:value},'Require every gate') == (value == workspace_valid[field]),
              'workspace styling cannot hide a missing or incorrect result: '+field+'='+value)
check(visual_triggered('manager/assets/workspace-v2-tour-choices.css'),'booking stylesheet must launch full browser proof')

for mode in ['full','tour-selection','oauth']:
    backend = mode != 'oauth'
    full_valid = dict(CI_MODE=mode,SCOPE_RESULT='success',INVENTORY_RESULT='success',SYNTAX_RESULT='success',
        REQUIRED_RESULT='success' if backend else 'skipped',PREPARED_MYSQL_RESULT='success' if backend else 'skipped',APPLESERVICE39_MYSQL_RESULT='success' if backend else 'skipped',
        OAUTH_RESULT='skipped' if backend else 'success')
    for profile in ['', 'unknown', 'selection-style', 'workspace-style']:
        check(not gate_passes(aggregate,{**full_valid,'BACKEND_PROFILE':profile},'Require every gate'),
              'full/OAuth results need their exact declared profile')
for mode,scope,full,oauth in itertools.product(['oauth','full','','invalid'], ['success','failure','skipped','cancelled'], ['success','failure','skipped','cancelled'], ['success','failure','skipped','cancelled']):
    env=dict(CI_MODE=mode,SCOPE_RESULT=scope,FULL_RESULT=full,OAUTH_RESULT=oauth,TOUR_RESULT='skipped',TOUR_PROOF='false')
    expected=scope=='success' and ((mode=='oauth' and oauth=='success' and full=='skipped') or (mode=='full' and full=='success' and oauth=='skipped'))
    check(gate_passes(visual['screenshots'],env)==expected,'visual gate accepted wrong results: '+str(env))
for mode,proof,full,oauth,tour_result in [('tour-selection','false','skipped','skipped','success'),('full','true','success','skipped','success')]:
    valid=dict(CI_MODE=mode,TOUR_PROOF=proof,SCOPE_RESULT='success',FULL_RESULT=full,OAUTH_RESULT=oauth,TOUR_RESULT=tour_result)
    check(gate_passes(visual['screenshots'],valid),'new profile baseline must pass')
    for field in ['SCOPE_RESULT','FULL_RESULT','OAUTH_RESULT','TOUR_RESULT']:
        for value in ['success','failure','skipped','cancelled','timed_out','']:
            env={**valid,field:value}
            check(gate_passes(visual['screenshots'],env)==(value==valid[field]),'new profile hid missing/foreign evidence: '+str(env))
    for field,values in [('CI_MODE',['','unknown','oauth']),('TOUR_PROOF',['','invalid','0','1'])]:
        for value in values:
            check(not gate_passes(visual['screenshots'],{**valid,field:value}),'malformed profile/proof may not pass')

# Metadata-only release closure joins the existing post-deploy tail.
# It must not change value operations, timers, check execution, or credentials.
tail_workflow = load('modeled-conversion-value-export.yml')
tail_events = tail_workflow.get('on', tail_workflow.get(True))
check(set(tail_events) == {'workflow_run', 'workflow_dispatch', 'push'}, 'only the bounded native terminal continuation adds a trigger')
terminal_branches = ['ops/recover-pr1505-terminal-20261112', 'ops/recover-pr1529-terminal-20261113',
                     'ops/recover-pr1597-terminal-20261117', 'ops/recover-pr1643-terminal-20261121',
                     'ops/recover-pr1701-terminal-20261125', 'ops/recover-pr1720-terminal-20261125',
                     'ops/recover-pr1785-terminal-20261128', 'ops/recover-pr1921-terminal-20261208',
                     'ops/recover-pr1973-terminal-20261210',
                     'ops/recover-pr2027-terminal-20261214',
                     'ops/recover-pr2193-terminal-20261220',
                     'ops/recover-pr2335-terminal-20261229', 'ops/recover-pr2357-terminal-20261231']
check(tail_events['push'] == {'branches': terminal_branches}, 'terminal continuations use only the fixed owner branches, no timer')
recovery = tail_workflow['jobs']['release-slot-recovery']
check(recovery['if'] == "github.event_name == 'push' && (" +
      " || ".join(f"github.ref == 'refs/heads/{branch}'" for branch in terminal_branches) + ")",
      'terminal continuation cannot run as a normal deploy tail or manual dispatch')
check(recovery['permissions'] == {'contents':'write','actions':'read','pull-requests':'read','issues':'write'}, 'continuation keeps metadata-only authority')
check(recovery['timeout-minutes'] == 8, 'continuation has a finite metadata deadline')
check(recovery['steps'][0]['with'] == {'ref':'${{ github.sha }}','persist-credentials':False}, 'continuation loads its genuine source')
check(len(recovery['steps']) == 4 and recovery['steps'][2]['uses'] == 'actions/upload-artifact@v4', 'continuation preserves one proof before terminal write')
check(recovery['steps'][3]['name'] == 'Release only the admitted publisher after all original mandatory gates', 'continuation has an independently authenticated native terminal')
check('secrets.' not in str(recovery) and 'ssh' not in str(recovery).lower(), 'terminal continuation has no deployment credential or server operation')
check(tail_events['workflow_run'] == {'workflows':['Deploy production', 'Manager3 interface request'], 'types':['completed']},
      'only the two existing APP workflows can trigger closure')
check(set(tail_workflow['jobs']) == {'release-slot-recovery', 'configure', 'release-slot'},
      'Manager3 return must reuse the existing publisher')
check(tail_workflow['run-name'] == "${{ github.event_name == 'workflow_run' && "
      "(github.event.workflow_run.event == 'workflow_dispatch' && github.event.workflow_run.path == '.github/workflows/manager3-ui-route.yml' && format('m3-return:v1:{0}:{1}', github.event.workflow_run.id, github.event.workflow_run.run_attempt) || "
      "format('deploy-proof:v1:{0}:{1}', github.event.workflow_run.id, github.event.workflow_run.run_attempt)) || 'Configure AnyTour modeled value goal' }}",
      'Manager3 returns never impersonate Deploy proof')
markers = ['[anytour-value-launch-1288]', '[anytour-value-history-1293]', '[anytour-value-history-fortnight-v1]']
check(tail_workflow['jobs']['configure']['if'] ==
      "github.ref == 'refs/heads/main' && (github.event_name == 'workflow_dispatch' || (github.event_name == 'workflow_run' && "
      "github.event.workflow_run.name == 'Deploy production' && github.event.workflow_run.conclusion == 'success' && "
      "github.event.workflow_run.head_branch == 'main' && (" +
      " || ".join(f"contains(github.event.workflow_run.head_commit.message, '{marker}')" for marker in markers) + ")))",
      'even historical value markers must never enable configure on Manager3')
check(tail_workflow['concurrency'] == {'group':'anytour-modeled-value-configuration', 'cancel-in-progress':False},
      'existing post-deploy serialization retained')
check(tail_workflow['permissions'] == {'contents':'read', 'actions':'read'}, 'business job permissions unchanged')
route = load('manager3-ui-route.yml')
route_events = route.get('on', route.get(True))
check(set(route_events) == {'workflow_dispatch', 'push'} and
      route_events['push'] == {'branches':['ops/inspect-pr2144-20261218']},
      'only the exact #2144 observation may run on push')
for name in ('prepare', 'manager3-interface'):
    check("github.event_name == 'workflow_dispatch'" in route['jobs'][name]['if'] and
          "github.ref == 'refs/heads/main'" in route['jobs'][name]['if'], 'only dispatch on main can switch Manager3')
inspection = route['jobs']['inspect-2144']
check(inspection['if'] == "github.repository == 'pyatkoff/max-search-bot' && github.event_name == 'push' && "
      "github.ref == 'refs/heads/ops/inspect-pr2144-20261218' && github.event.created == true && "
      "github.event.deleted == false && github.event.forced == false && github.event.sender.id == 226193297 && "
      "github.run_attempt == 1 && github.workflow_ref == 'pyatkoff/max-search-bot/.github/workflows/manager3-ui-route.yml@refs/heads/ops/inspect-pr2144-20261218'",
      'inspect a single original owner push, no retries or manual substitutions')
check('permissions' not in inspection and set(route['permissions'].values()) == {'read'} and
      inspection['concurrency'] == {'group':'production-deploy','cancel-in-progress':False} and
      inspection['timeout-minutes'] == 5, 'read-only observation keeps the production lock')
read_steps = inspection['steps']
check(len(read_steps) == 5 and read_steps[0]['uses'] == 'actions/checkout@v4' and
      read_steps[0]['with'] == {'ref':'${{ github.sha }}','persist-credentials':False} and
      read_steps[1]['run'] == 'node tools/manager3_inspect_evidence_2144.js authorize' and
      read_steps[2]['run'] == 'bash tools/manager3_inspect_channel_2144.sh > "$RUNNER_TEMP/manager3-read.json"' and
      set(read_steps[2]['env']) == {'DEPLOY_HOST','DEPLOY_USER','KEY_VALUE'} and
      read_steps[3]['run'] == 'node tools/manager3_inspect_evidence_2144.js verify' and
      read_steps[4]['uses'] == 'actions/upload-artifact@v4' and
      read_steps[4]['with']['if-no-files-found'] == 'error' and
      all('if' not in s and 'continue-on-error' not in s for s in read_steps) and
      all('secrets.' not in str(s) for i,s in enumerate(read_steps) if i != 2), 'observation order and isolated channel')
# A delayed workflow_run is attributed to the next main. Do not emit a v1
# closer for a v2 receipt, even when every job in that closer would be skipped.
check(route['name'] == 'Manager3 independent interface v2' and
      route['name'] not in tail_events['workflow_run']['workflows'] and
      route['run-name'] == 'm3-ui:v2:${{ inputs.action }}:${{ inputs.slot_id }}:${{ inputs.grant_at }}',
      'Manager3 v2 is independent of the legacy APP workflow_run subscription')
route_inputs = route_events['workflow_dispatch']['inputs']
check(set(route_inputs) == {'action', 'previous', 'pr_number', 'source_sha', 'core_sha', 'version',
                            'slot_id', 'slot_updated_at', 'grant_at'} and
      route_inputs['action']['options'] == ['publish', 'restore', 'retire'] and
      route_inputs['grant_at']['type'] == 'string' and
      route_inputs['previous']['default'] == '' and
      all(v.get('required') is (k != 'previous') for k, v in route_inputs.items()),
      'Manager3 exact actions and explicit rotation predecessor')
check(set(route['jobs']) == {'prepare', 'manager3-interface', 'inspect-2144'} and
      route['jobs']['manager3-interface']['concurrency'] == {'group':'production-deploy', 'cancel-in-progress':False},
      'Manager3 retains the original deployment mutex')
ui_steps = route['jobs']['manager3-interface']['steps']
check(len(ui_steps) == 6 and
      [step.get('uses') for step in ui_steps[:2]] == ['actions/checkout@v4'] * 2 and
      all(step['with']['persist-credentials'] is False for step in ui_steps[:2]),
      'Reviewed Manager3 checkout layout')
admit_ui, switch_ui, save_ui, verify_ui = ui_steps[2:]
check(admit_ui == {
    'name': 'Recheck Manager3 admission before server access',
    'id': 'admission',
    'env': {'GITHUB_TOKEN': '${{ github.token }}', 'PREPARED_BINDING': '${{ needs.prepare.outputs.binding }}'},
    'run': 'node tools/manager3_app_publish.js admit'},
    'Admission stays read-only before the server channel')
check(switch_ui['name'] == 'Revalidate and switch the installed Manager3 interface' and
      switch_ui['run'] == 'node tools/manager3_app_publish.js publish' and
      switch_ui['env']['ADMISSION_SHA256'] == '${{ steps.admission.outputs.decision_sha256 }}' and
      switch_ui['env']['PREPARED_BINDING'] == '${{ needs.prepare.outputs.binding }}' and
      'if' not in switch_ui and 'continue-on-error' not in switch_ui and
      save_ui['if'] == "always() && steps.admission.outcome == 'success'" and
      verify_ui['run'] == 'node tools/manager3_app_publish.js verify-archive' and
      'if' not in verify_ui, 'Refused admission must skip switch, archive and readback')
close = tail_workflow['jobs']['release-slot']
check(close['needs'] == 'configure', 'value operation must finish or be declared skipped before closing')
expected_close_if = (
    "always() && github.event_name == 'workflow_run' && github.ref == 'refs/heads/main' && "
    "github.repository == 'pyatkoff/max-search-bot' && github.event.workflow_run.head_branch == 'main' && "
    "github.event.workflow_run.head_repository.full_name == github.repository && github.event.workflow_run.conclusion == 'success' && "
    "((github.event.workflow_run.name == 'Deploy production' && github.event.workflow_run.event == 'push' && "
    "(github.event.workflow_run.run_attempt == 1 || github.event.workflow_run.run_attempt == 2) && "
    "(needs.configure.result == 'success' || needs.configure.result == 'skipped')) || "
    "((github.event.workflow_run.name == 'Manager3 interface request' || github.event.workflow_run.name == github.event.workflow_run.display_title) && github.event.workflow_run.event == 'workflow_dispatch' && "
    "github.event.workflow_run.path == '.github/workflows/manager3-ui-route.yml' && "
    "github.event.workflow_run.repository.id == github.event.repository.id && github.event.workflow_run.head_repository.id == github.event.repository.id && "
    "github.event.workflow_run.head_sha == github.sha && github.event.workflow_run.actor.id == 226193297 && "
    "github.event.workflow_run.triggering_actor.id == 226193297 && github.event.workflow_run.run_attempt == 1 && github.run_attempt == 1 && "
    "(startsWith(github.event.workflow_run.display_title, 'm3-ui:v1:rollback:') || "
    "startsWith(github.event.workflow_run.display_title, 'm3-ui:v1:publish:') || "
    "startsWith(github.event.workflow_run.display_title, 'm3-ui:v1:restore:') || "
    "startsWith(github.event.workflow_run.display_title, 'm3-ui:v1:retire:')) && needs.configure.result == 'skipped'))")
check(close['if'] == expected_close_if, 'preserve Deploy recovery and admit only original, successful owner returns on main')
check(close['permissions'] == {'contents':'write', 'actions':'read', 'pull-requests':'read', 'issues':'write'},
      'only the metadata closer may publish the finite diagnostics record and terminal comment')
check(close['runs-on'] == 'ubuntu-latest' and close['timeout-minutes'] == 20, 'bounded existing server runner')
check(len(close['steps']) == 4, 'proof preparation and upload precede the only terminal mutation in the same job')
checkout, prepared, publication, closing = close['steps']
check(checkout['name'] == 'Checkout exact installed release tools without persisted credentials'
      and checkout['uses'] == 'actions/checkout@v4' and checkout['with'] == {
    'ref':"${{ github.event.workflow_run.event == 'workflow_dispatch' && github.event.workflow_run.path == '.github/workflows/manager3-ui-route.yml' && github.sha || github.event.workflow_run.head_sha }}",
    'persist-credentials':False}, 'trusted main for Manager3 and exact installed source for Deploy')
close_env = {'GITHUB_TOKEN':'${{ github.token }}', 'CONFIGURE_RESULT':'${{ needs.configure.result }}',
             "PARENT_WORKFLOW":"${{ github.event.workflow_run.event == 'workflow_dispatch' && github.event.workflow_run.path == '.github/workflows/manager3-ui-route.yml' && 'Manager3 interface request' || github.event.workflow_run.name }}"}
check(prepared['id'] == 'prepared' and prepared['name'] == 'Prepare the exact release proof before terminal publication'
      and prepared['env'] == close_env and not prepared.get('continue-on-error') and not prepared.get('if'),
      'prepare waits for the original gates and saves the exact terminal candidate before closure')
check(publication['name'] == 'Bind the terminal candidate to the original closer run — ${{ steps.prepared.outputs.record_digest }}'
      and publication['uses'] == 'actions/upload-artifact@v4'
      and publication['if'] == "steps.prepared.outputs.publication_artifact != ''"
      and publication['with'] == {
          'name':'${{ steps.prepared.outputs.publication_artifact }}',
          'path':'${{ runner.temp }}/deployment-release-publication.json',
          'if-no-files-found':'error','retention-days':90}
      and not publication.get('continue-on-error'),
      'original successful publication binds its exact digest and contains only the finite metadata proof')
check(closing['name'] == 'Release only the admitted publisher after all original mandatory gates'
      and closing['env'] == {**close_env, 'PREPARED_RECORD_DIGEST':'${{ steps.prepared.outputs.record_digest }}'}
      and closing['if'] == "steps.prepared.outputs.record_digest != ''"
      and not closing.get('continue-on-error'),
      'only the exact prepared result may reach the final single terminal mutation')
# Run the actual shell branches with a stand-in for node. A return must never
# invoke ordinary APP publication, even in the final step after proof upload.
with tempfile.TemporaryDirectory() as tmp:
    output = Path(tmp) / 'outputs'
    for parent, command, prepare_args in [
            ('Deploy production', 'tools/release_slot_close.js', ' --prepare-closure --proof ' + tmp + '/deployment-release-publication.json'),
            ('Manager3 interface request', 'tools/manager3_app_close.js', ' --prepare'),
            ('unknown', None, '')]:
        for step in (prepared, closing):
            output.write_text('')
            env = {'PARENT_WORKFLOW':parent, 'RUNNER_TEMP':tmp, 'GITHUB_OUTPUT':str(output)}
            result = subprocess.run(['bash', '-e', '-c', 'node() { echo "$*"; }\n' + step['run']],
                                    env=env, text=True, capture_output=True)
            expected = (command + (prepare_args if step is prepared else '') + '\n') if command else ''
            check((result.returncode == 0) == bool(command) and output.read_text() == (expected if step is prepared else '')
                  and result.stdout == (expected if step is closing else ''),
                  'isolated prepare and terminal commands: ' + parent)
            if command:
                failed = subprocess.run(['bash', '-e', '-c', 'node() { return 7; }\n' + step['run']],
                                        env=env, text=True, capture_output=True)
                check(failed.returncode == 7, 'failed closure commands must remain fatal: ' + parent)
check('${{ secrets.' not in json.dumps(close), 'closer never receives production credentials')
check('release-slot-close:v1' in (root/'docs/RELEASE_PRIORITY.md').read_text(),
      'single existing publisher opt-in is documented')


# CORE retains its original proof jobs; UI source refs have a separate, read-only router.
deployment = load('deploy.yml')
dj = deployment['jobs']
core_jobs = {'verify-inventory','verify-syntax','verify-groups','deploy','verify'}
check(set(dj) == core_jobs, 'CORE keeps only its canonical deployment proof jobs')
deployment_events = deployment.get('on', deployment.get(True))
check(deployment_events == {'push': {'branches': ['main']}, 'workflow_dispatch': None}
      and deployment['concurrency'] == {'group':'production-deploy','cancel-in-progress':False},
      'only main can use the CORE concurrency group')
check(dj['verify-syntax']['if'] == "github.ref == 'refs/heads/main'"
      and dj['deploy']['needs'] == ['verify-inventory','verify-syntax','verify-groups']
      and dj['deploy']['if'] == "always() && github.ref == 'refs/heads/main'",
      'CORE retains its fatal source aggregate and stays outside Manager2 requests')
routing = load('manager2-ui-route.yml')
routing_events = routing.get('on', routing.get(True))
rj = routing['jobs']
check(routing_events == {'push': {'branches': ['manager2-release/pr-*']}}
      and routing['concurrency'] == {'group':'manager2-release-routing','cancel-in-progress':False}
      and set(rj) == {'manager2-source','manager2-package'}
      and all(level == 'read' for level in routing['permissions'].values()),
      'Manager2 uses its own reviewed source refs and read-only routing group')
check(rj['manager2-package']['needs'] == 'manager2-source'
      and rj['manager2-package']['uses'] == './.github/workflows/manager2-ui-package.yml'
      and rj['manager2-package']['with']['action'] == 'package'
      and 'secrets' not in rj['manager2-package']
      and 'write' not in rj['manager2-package']['permissions'].values(),
      'routing may build one reviewed Manager2 package without production access')
manager2_release = load('manager2-ui-package.yml')
manager2_publish = manager2_release['jobs']['publish']
check(manager2_publish['concurrency'] == {'group':'manager2-ui-activation','cancel-in-progress':False}
      and "github.event_name == 'workflow_dispatch'" in manager2_publish['if']
      and "github.ref == 'refs/heads/main'" in manager2_publish['if']
      and "needs.package.result == 'success'" in manager2_publish['if'],
      'only the separate manual versioned workflow can activate a verified artifact')
check(dj['deploy']['steps'][0]['name'] == 'Require the complete deployment verification'
      and 'test "$GITHUB_RUN_ATTEMPT" = 1' in dj['deploy']['steps'][0]['run'],
      'installer replay stopped before checkout or protected access')
production_scope = next(s for s in dj['verify-syntax']['steps'] if s.get('id') == 'hotel_scope')
profile_output = '${{ needs.verify-syntax.outputs.profile }}'
check(production_scope['run'] == 'node tools/deploy_hotel_catalogue_scope.js'
      and not production_scope.get('if') and not production_scope.get('continue-on-error')
      and dj['verify-syntax']['permissions'] == {
          'contents':'read', 'actions':'read', 'pull-requests':'read', 'issues':'read'}
      and dj['verify-syntax']['outputs'] == {'profile':'${{ steps.hotel_scope.outputs.profile }}'},
      'production catalogue scope is selected by one fatal, read-only source gate')
production_inventory = next(s for s in dj['verify-inventory']['steps']
                            if s.get('name') == 'Run assigned architecture checks')
production_group = next(s for s in dj['verify-groups']['steps'] if s.get('name') == 'Run every required group in this lane')
check(all(dj[job]['needs'] == 'verify-syntax' for job in ['verify-inventory','verify-groups'])
      and production_inventory['env']['DEPLOY_CHECK_PROFILE'] == profile_output
      and production_group['env']['DEPLOY_CHECK_PROFILE'] == profile_output
      and 'bash tools/check_hotel_catalogue_scope.sh' in production_group['run']
      and all(not s.get('if') and not s.get('continue-on-error') for job in
              [dj['verify-inventory'],dj['verify-syntax'],dj['verify-groups']] for s in job['steps']),
      'architecture and groups run on separate runners with the same proven profile')
with tempfile.TemporaryDirectory() as stub_dir:
    php_stub = Path(stub_dir)/'php'
    php_stub.write_text(
        '#!/usr/bin/env bash\nset -eu\n'
        'if [[ "$1" == tests/run_required_group.php ]]; then\n'
        '  shift\n  printf "%s\\n" "$*"\n'
        '  if [[ "$*" == "${FAIL_CHECK:-}" ]]; then exit 17; fi\n'
        'else\n  printf "catalogue:%s\\n" "$1"\nfi\n'
    )
    php_stub.chmod(0o755)
    probe_env = {**os.environ, 'PATH': stub_dir + os.pathsep + os.environ['PATH']}
    for profile, group, expected in [
        ('hotel-catalogue-data','architecture','architecture hotel-catalogue-data'),
        ('full','architecture','architecture ci-architecture-core'),
        ('full','apple-coverage','architecture ci-apple-coverage'),
        ('full','apple-device','architecture ci-apple-device'),
        ('workspace-style','architecture','architecture ci-architecture-core'),
        ('telegram-public-observer','architecture','architecture telegram-public-observer'),
        ('hotel-catalogue-data','website','website'),
    ]:
        probe = subprocess.run(['bash','-e','-c',pr_required['run']], capture_output=True, text=True,
            env={**probe_env, 'BACKEND_PROFILE':profile, 'REQUIRED_CHECK_GROUP':group})
        check(probe.returncode == 0 and probe.stdout.strip() == expected,
              'required group command for '+profile+'/'+group)
    for profile, expected in [
        ('full',['architecture ci-apple-coverage','architecture ci-apple-device']),
        ('hotel-catalogue-data',['architecture hotel-catalogue-data']),
        ('telegram-public-observer',['architecture telegram-public-observer']),
        ('unknown', None),
        ('', None),
    ]:
        probe = subprocess.run(['bash','-e','-c',production_inventory['run']], capture_output=True, text=True,
            env={**probe_env, 'DEPLOY_CHECK_PROFILE':profile})
        check((probe.returncode == 1 and not probe.stdout) if expected is None else
              (probe.returncode == 0 and probe.stdout.splitlines() == expected),
              'production architecture command for '+profile)
    for profile, lane, groups, expected in [
        ('full','application','dialogue website manager',
            ['architecture ci-deploy-architecture-core','dialogue','website','manager']),
        ('hotel-catalogue-data','application','dialogue website manager',
            ['dialogue','website','catalogue:tests/run_manager_ai_draft_context_regression.php',
             'catalogue:tests/run_manager_ai_draft_context_regression.php',
             'catalogue:tests/run_manager_ai_draft_service_regression.php',
             'catalogue:tests/run_manager_preparation_mcp_regression.php']),
        ('full','diagnostics','diagnostics',['architecture ci-deploy-apple-publisher','diagnostics']),
        ('hotel-catalogue-data','diagnostics','diagnostics',['diagnostics']),
        ('telegram-public-observer','application','dialogue website manager',['dialogue','website','manager']),
        ('telegram-public-observer','diagnostics','diagnostics',['diagnostics']),
        ('','application','dialogue website manager',None),
        ('unknown','diagnostics','diagnostics',None),
    ]:
        probe = subprocess.run(['bash','-e','-c',production_group['run']], capture_output=True, text=True,
            env={**probe_env,
                 'DEPLOY_CHECK_PROFILE':profile,'DEPLOY_CHECK_LANE':lane,'DEPLOY_CHECK_GROUPS':groups})
        check((probe.returncode == 1 and not probe.stdout) if expected is None else
              (probe.returncode == 0 and probe.stdout.splitlines() == expected),
              'actual deployment command routing for '+profile+'/'+lane)
    for step, lane, groups, commands in [
        (production_inventory, '', '', ['architecture ci-apple-coverage','architecture ci-apple-device']),
        (production_group, 'application', 'dialogue website manager', ['architecture ci-deploy-architecture-core']),
        (production_group, 'diagnostics', 'diagnostics', ['architecture ci-deploy-apple-publisher']),
    ]:
        for index, failed in enumerate(commands):
            probe = subprocess.run(['bash','-e','-c',step['run']], capture_output=True, text=True,
                env={**probe_env, 'DEPLOY_CHECK_PROFILE':'full', 'DEPLOY_CHECK_LANE':lane,
                     'DEPLOY_CHECK_GROUPS':groups, 'FAIL_CHECK':failed})
            check(probe.returncode == 17 and probe.stdout.splitlines() == commands[:index+1],
                  'failed architecture lane stops its production job: '+failed)
check(dj['verify']['needs'] == 'deploy', 'verification cannot precede installation')
vs = dj['verify']['steps']
admit = next(i for i,s in enumerate(vs) if s.get('id') == 'admission')
key = next(i for i,s in enumerate(vs) if s.get('id') == 'ssh_key')
check(admit < key and not vs[admit].get('continue-on-error')
      and '--admit-verification' in vs[admit]['run'], 'read-only admission before verification credential')
for phase in ['check','download','status','cleanup']:
    s = next(s for s in vs if s.get('id') == phase)
    check(not s.get('continue-on-error', False), 'API step conclusion must preserve real failure: '+phase)
    check("steps.admission.outputs.run_"+phase+" == 'true'" in s['if'],
          'accepted phase cannot repeat: '+phase)
check('MAX_SEARCH_APPLY_AI_PROFILE' not in json.dumps(dj['verify'])
      and '--apply' not in json.dumps(dj['verify'])
      and 'export_debug_logs.php' not in json.dumps(dj['verify'])
      and 'git reset --hard' not in json.dumps(dj['verify']),
      'verification does not repeat installer mutations or export')
check('--check-only' in next(s for s in vs if s.get('id') == 'check')['run'],
      'verification uses read-only log boundary checks')
for job in (*dj.values(), *manager2_release['jobs'].values()):
    for step in job.get('steps', []):
        if 'run' in step:
            check(subprocess.run(['bash','-n'],input=step['run'],text=True,capture_output=True).returncode == 0,
                  'actual deployment shell syntax: '+step.get('name','unnamed'))
for filename in ['max-tls-preflight.yml','max-production-health.yml','telegram-production-health.yml',
                 'publish-conversation-diagnostics.yml','live-session-diagnostics.yml','tour-selection-host.yml',
                 'modeled-conversion-monitor.yml','modeled-conversion-value-export.yml']:
    w = load(filename)
    check("format('deploy-proof:v1:{0}:{1}', github.event.workflow_run.id, github.event.workflow_run.run_attempt)" in w['run-name'],
          'exact upstream attempt metadata: '+filename)
telegram_health = load('telegram-production-health.yml')
telegram_health_run = next(s for s in telegram_health['jobs']['inspect']['steps']
                           if s.get('name') == 'Inspect Telegram webhook and exercise real controller smoke')['run']
check('for attempt in 1 2 3' in telegram_health_run and 'sleep 10' in telegram_health_run
      and telegram_health_run.count('telegram_webhook_status.php') == 1
      and 'pending_update_count": 0' in telegram_health_run,
      'Telegram health permits only three bounded read-only backlog observations')
tls_continuation = load('max-tls-preflight.yml')
tls_events = tls_continuation.get('on',tls_continuation.get(True))
check(set(tls_events) == {'push','workflow_run','workflow_dispatch'}, 'TLS continuation adds no timer or new workflow')
check(tls_events['push'] == {'branches':['ops/recover-pr1505-terminal-20261112', 'ops/recover-pr1921-terminal-20261208']}, 'TLS has only the same fixed native continuation branch')
check(tls_continuation['permissions'] == {'contents':'read','actions':'read','issues':'read','pull-requests':'read'}, 'TLS gate gains no write capability')
tls_steps = tls_continuation['jobs']['strict-tls-preflight']['steps']
check(next(s for s in tls_steps if s.get('id') == 'provenance')['if'] == "github.event_name != 'push'", 'only the authenticated ops continuation separates source and installed identity')
tls_resolve = next(s for s in tls_steps if s.get('id') == 'release')
check(tls_resolve['run'] == 'node tools/deployment_release.js resolve-consumer >> "$GITHUB_OUTPUT"', 'source-checked admission always precedes TLS credentials')
tls_key = next(s for s in tls_steps if s.get('name') == 'Prepare SSH private key')
check(tls_steps.index(tls_resolve) < tls_steps.index(tls_key), 'no TLS credential before exact continuation admission')
for name, job_id in [('max-production-health.yml', 'inspect'), ('telegram-production-health.yml', 'inspect'),
                     ('modeled-conversion-monitor.yml', 'monitor')]:
    workflow = load(name)
    events = workflow.get('on', workflow.get(True))
    check(events.get('push') == {'branches':['ops/recover-pr1921-terminal-20261208']}, 'bounded PR1921 gate continuation: '+name)
    job = workflow['jobs'][job_id]
    permissions = job.get('permissions', workflow['permissions'])
    check(all(value == 'read' for value in permissions.values()), 'PR1921 continuation is read-only: '+name)
    resolve = next(s for s in job['steps'] if s.get('id') == 'release')
    credentials = next(s for s in job['steps'] if s.get('name') == 'Prepare SSH private key')
    check(job['steps'].index(resolve) < job['steps'].index(credentials), 'admission precedes credentials: '+name)
    if job_id == 'monitor':
        check("github.event_name == 'push' && github.ref == 'refs/heads/ops/recover-pr1921-terminal-20261208' && 'release'" in job['env']['MONITOR_MODE'],
              'PR1921 monitor continuation can only run the release health check')
activation = load('modeled-pipeline-monitor-activation.yml')
check("format('monitor-proof:v1:{0}:{1}', github.event.workflow_run.id, github.event.workflow_run.run_attempt)" in activation['run-name'],
      'activation provenance follows the exact original monitor')

print(f'PASS {checks} workflow selection and gate cases')

# The only additional route in this isolated review is an immutable observation.
subprocess.run(['python3', '-B', 'tests/manager3_inspect_2144_cases.py'], cwd=root, check=True)
