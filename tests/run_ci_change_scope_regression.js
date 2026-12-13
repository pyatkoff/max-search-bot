#!/usr/bin/env node
'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { execFileSync, spawnSync } = require('node:child_process');
const { classifyChanges, parseRawDiff, oauthSpecOnlyChange, editorManifestVersionOnlyChange, hotelCatalogueAddition, telegramPublicObserverOnly, manager3StyleOnlyChanges } = require('../tools/ci_change_scope');
const { selectDeployScope } = require('../tools/deploy_hotel_catalogue_scope');
const selector = path.resolve(__dirname, '../tools/ci_change_scope.js');
const oauth = 'manager/ai-oauth.php';
const fixture = 'tests/visual/fixtures/oauth-consent.js';
const doc = 'docs/MANAGER_PREPARED_REPLIES.md';
const tour = 'manager/assets/workspace-v2-tour-selection.js';
const tourService = 'services/ManagerTourSelectionShareService.php';
const tourDoc = 'docs/MANAGER_TOUR_SELECTIONS.md';
const editorManifest = 'modules/tour-selections/editor.json';
const editorWrapper = 'modules/tour-selections/editor-tours.php';
const editorFixture = 'tests/visual/fixtures/selection-private-editor.js';
const editorBase = JSON.parse(fs.readFileSync(path.resolve(__dirname, '..', editorManifest), 'utf8'));
const editorNext = { ...editorBase, version: editorBase.version.replace(/\d+$/, patch => String(Number(patch) + 1)) };
const collectorPage = 'manager/tour-selection-collector.php';
const collectorPrice = 'extensions/selection-collector/price-adjustment.js';
// Actual PR1108 changed only this component, despite touching more than its
// original editor allowlist. Keep its complete path shape as a regression.
const collector1108 = [
  tourDoc, 'extensions/selection-collector/README.md',
  'extensions/selection-collector/anex-content.js',
  'extensions/selection-collector/anytour-selection-collector.zip',
  'extensions/selection-collector/collector-client.js',
  'extensions/selection-collector/content.css',
  'extensions/selection-collector/content.js',
  'extensions/selection-collector/funsun.js',
  'extensions/selection-collector/manifest.json',
  'extensions/selection-collector/popup.css',
  'extensions/selection-collector/tourvisor-content.js',
  'services/ManagerTourSelectionImportDraft.php',
  'tests/support/manager-tour-collector.php',
  'tests/visual/fixtures/selection-collector.js',
  'tests/visual/manager-tour-selection.spec.js',
];
const browserSpec = 'tests/visual/manager-ai-draft.spec.js';
const sharedSpec = "const {test}=require('@playwright/test');\ntest('AI baseline',()=>{});\n";
const fixtureImport = "const {startOAuthFixture}=require('./fixtures/oauth-consent');\n";
const consentLoop = "\nfor(const choice of ['allow','deny','legacy policy'])test('OAuth native '+choice,async()=>{\n  await startOAuthFixture(choice);\n});\n";
let assertions = 0;
function check(actual, expected, message) { assert.equal(actual, expected, message); assertions++; }
const hotelDir = 'knowledge/hotels/';
const hotelIndex = 'catalogue.json', hotelManifest = 'manifest.json';
const hotelBundle = 'anytour-2376-local46.json';
const originalBinding = { bundle_file: 'anytour-214-retained91.json', binding_revision: 'old' };
const addedBinding = { bundle_file: hotelBundle, binding_revision: 'new' };
const hotelManifestValue = bindings => ({ project_key:'anytour', version:'approved', schema_version:1, bindings });
const hotelIndexValue = shards => ({ project_key:'anytour', schema_version:'hotel_catalogue_v1', shards });
const pin = (file, digit) => ({ file, git_blob_sha: digit.repeat(40) });
const originalIndex = hotelIndexValue([pin(hotelManifest,'a')]);
const addedIndex = hotelIndexValue([pin(hotelManifest,'b')]);
const modifyHotel = path => ({ path:hotelDir+path, status:'M', oldMode:'100644', newMode:'100644' });
const addHotel = path => ({ path:hotelDir+path, status:'A', oldMode:'000000', newMode:'100644' });
const hotelChanges = [modifyHotel(hotelIndex),modifyHotel(hotelManifest),addHotel(hotelBundle)];
const telegramObserver = 'tools/verify_ranked_telegram_public.php';
const telegramObserverCases = 'tests/ranked_telegram_public_cases.php';
const modifiedFile = path => ({path,status:'M',oldMode:'100644',newMode:'100644'});
const manager3Styles = ['manager3/assets/manager3.css', 'manager3/manager3-inbox.css'];
const [shellStyle, inboxStyle] = manager3Styles.map(modifiedFile);
for (const changes of [[shellStyle], [inboxStyle], [shellStyle, inboxStyle], [inboxStyle, shellStyle]]) {
  check(manager3StyleOnlyChanges(changes), true, 'each Manager3 stylesheet and the pair are eligible');
}
for (const changes of [null, [], [undefined], [{}], [shellStyle, shellStyle], [inboxStyle, shellStyle, inboxStyle]]) {
  check(manager3StyleOnlyChanges(changes), false, 'require distinct Manager3 paths and a nonempty diff');
}
for (const patch of [
  {status:'A',oldMode:'000000'}, {status:'D',newMode:'000000'}, {status:'R100'}, {status:'C100'},
  {status:'T'}, {status:'U'}, {status:undefined}, {previousPath:'other.css'},
  {newMode:'100755'}, {oldMode:'100755'}, {oldMode:'100755',newMode:'100755'},
  {oldMode:'120000',newMode:'120000'}, {oldMode:'160000',newMode:'160000'}, {newMode:undefined}, {oldMode:undefined},
]) {
  check(manager3StyleOnlyChanges([shellStyle, {...inboxStyle, ...patch}]), false, 'Manager3 requires regular modifications');
}
for (const file of [
  'manager3/manager3-reader.mjs', 'manager3/assets/manager3.js', 'manager3/workspace.php',
  'manager3/README.md', 'manager3/assets/other.css', 'manager3/manager3-inbox.css.bak',
  'manager/assets/workspace-v2-tour-choices.css', 'selection/selection.css', 'manager/manager3-preview.php',
  'services/Manager3WorkspaceAssets.php', 'tests/manager3-reader.test.mjs', 'tests/visual/manager3-shell.spec.js',
  'migrations/999.sql', 'tools/ci_change_scope.js', '.github/workflows/regression-tests.yml',
]) {
  check(manager3StyleOnlyChanges([inboxStyle, modifiedFile(file)]), false, 'no Manager3 style companion: '+file);
}
const telegramChanges = [modifiedFile(telegramObserver),modifiedFile(telegramObserverCases)];
check(telegramPublicObserverOnly(telegramChanges),true,'the historical observer-only pair is isolated');
for (const mixedPath of [
  'tools/anytour_existing_post_batch.php', 'assets/project-funnel.js',
  'manager/api.php', 'resources/project-funnel/appleservice39.json',
  '.github/workflows/deploy.yml', 'migrations/999.php',
]) {
  check(telegramPublicObserverOnly([...telegramChanges,modifiedFile(mixedPath)]),false,'mixed production sources stay full');
}
for (const changes of [
  [], [undefined], [telegramChanges[0],telegramChanges[0]],
  [{...telegramChanges[0],status:'A',oldMode:'000000'}],
  [{...telegramChanges[0],status:'D',newMode:'000000'}],
  [{...telegramChanges[0],previousPath:'tools/old.php'}],
  [{...telegramChanges[0],newMode:'100755'}],
]) {
  check(telegramPublicObserverOnly(changes),false,'unrecognised observer diffs stay full');
}
const hotelFixture = {
  base: { [hotelIndex]:originalIndex, [hotelManifest]:hotelManifestValue([originalBinding]) },
  head: { [hotelIndex]:addedIndex, [hotelManifest]:hotelManifestValue([originalBinding, addedBinding]) },
};
const hotelRead = fixture => (side,path) => JSON.stringify(fixture[side][path.slice(hotelDir.length)]);
check(hotelCatalogueAddition(hotelChanges,hotelRead(hotelFixture)),true,'append-only catalogue paths select the dedicated proof');
for (const change of [
  {path:'assets/project-funnel.js',status:'M',oldMode:'100644',newMode:'100644'},
  {path:'tools/ci_change_scope.js',status:'M',oldMode:'100644',newMode:'100644'},
  modifyHotel(hotelBundle),addHotel('other.json'),addHotel('nested/'+hotelBundle),
  {...addHotel(hotelBundle), path:hotelDir+'anytour-2847-local46.json',newMode:'120000'},
]) check(hotelCatalogueAddition([...hotelChanges,change],hotelRead(hotelFixture)),false,'mixed, existing bundle/unknown path, symlink and duplicate fall back');
for (const [bindings, reason] of [
  [[addedBinding],'previous row removed'],
  [[{...originalBinding,binding_revision:'changed'},addedBinding],'previous row changed'],
  [[addedBinding,originalBinding],'previous row reordered'],
  [[originalBinding,addedBinding,addedBinding],'a new bundle reused'],
  [[originalBinding,{...addedBinding,bundle_file:'anytour-2847-local46.json'}],'an unshipped bundle referenced'],
]) {
  const changed = {...hotelFixture,head:{...hotelFixture.head,[hotelManifest]:hotelManifestValue(bindings)}};
  check(hotelCatalogueAddition(hotelChanges,hotelRead(changed)),false,reason);
}
const appendedShard = 'manifest-0001.json';
const newShardFixture = {
  ...hotelFixture,
  head: {[hotelIndex]:hotelIndexValue([pin(hotelManifest,'a'),pin(appendedShard,'b')]),[appendedShard]:hotelManifestValue([addedBinding])},
};
check(hotelCatalogueAddition([modifyHotel(hotelIndex),addHotel(appendedShard),addHotel(hotelBundle)],hotelRead(newShardFixture)),true,'existing pins plus a newly approved shard');
check(hotelCatalogueAddition(hotelChanges,()=>'{'),false,'unreadable/malformed Git data keeps full coverage');

const classify = changes => classifyChanges(changes).mode;
check(classify([{ status: 'M', path: oauth }]), 'oauth', 'bounded OAuth modification');
check(classify([{ status: 'M', path: oauth }, { status: 'M', path: doc }]), 'oauth', 'OAuth with documentation');
check(classify([{ status: 'A', path: fixture }]), 'oauth', 'new isolated browser fixture');
check(classify([{ status: 'M', path: 'tests/visual/manager-ai-draft.spec.js' }]), 'oauth', 'whole browser spec remains selected');
for(const file of [tour,tourService,'selection/view.php','selection/selection.css','manager/tour-selections-api.php','tests/visual/manager-tour-selection.spec.js'])check(classify([{status:'M',path:file}]),'tour-selection','existing isolated selection owner: '+file);
check(classify([{status:'M',path:tour},{status:'M',path:tourDoc}]),'tour-selection','selection with its documentation');
check(classify([{status:'M',path:tourDoc}]),'full','selection documentation alone does not narrow');
check(classify([{status:'M',path:collectorPage}]),'tour-selection','PR1104 collector-page copy stays component-scoped');
check(classify(collector1108.map(path=>({status:'M',path}))),'tour-selection','PR1108 collector package and import-boundary path shape');
for(const file of ['manager/assets/tour-selection-collector.js','manager/assets/tour-selection-collector.css',
  'services/ManagerTourSelectionAnexImportDraft.php','services/ManagerTourSelectionTourvisorImportDraft.php',
  'tests/run_manager_tour_collector_behavior_regression.js','tests/run_manager_tour_collector_regression.php',
  'tests/mysql/manager-tour-collector.php','extensions/selection-collector/background.js',
  'extensions/selection-collector/bridge.js','extensions/selection-collector/build_package.py',
  'extensions/selection-collector/anex.js','extensions/selection-collector/tourvisor.js',
  'extensions/selection-collector/popup.html','extensions/selection-collector/popup.js',collectorPrice]) {
  check(classify([{status:'M',path:file}]),'tour-selection','reviewed collector dependency: '+file);
}
check(classify([{status:'M',path:'extensions/selection-collector/README.md'}]),'full','collector README alone does not narrow');
check(classify([{status:'M',path:tourDoc},{status:'M',path:'extensions/selection-collector/README.md'}]),'full','component documentation only stays full');
check(classify([{status:'A',path:collectorPrice,oldMode:'000000',newMode:'100644'}]),'tour-selection','reviewed price-calculator addition is component-only');
for(const change of [
  {status:'A',path:collectorPrice},
  {status:'A',path:collectorPrice,oldMode:'100644',newMode:'100644'},
  ...['100755','120000','160000'].map(newMode=>({status:'A',path:collectorPrice,oldMode:'000000',newMode})),
  {status:'M',path:collectorPage,oldMode:'100644',newMode:'100755'},
  ...['D','R100','C100','T','U'].map(status=>({status,path:collectorPrice})),
])check(classify([change]),'full','collector addition/status/mode boundary');
for(const file of ['extensions/selection-collector/new-adapter.js','extensions/selection-collector/popup.js/extra',
  './extensions/selection-collector/popup.js','manager/assets/tour-selection-collector.js.bak',
  'services/ManagerTourSelectionDraft.php','services/ManagerTourSelectionCollectorSession.php',
  'services/TourSelectionBotEntryService.php','tests/visual/fixtures/internal-notes.js','manager/lib/http.php']) {
  check(classify([{status:'M',path:collectorPage},{status:'M',path:file}]),'full','collector unknown/shared neighbor stays full: '+file);
}
check(classify([{status:'A',path:'extensions/selection-collector/new-adapter.js',oldMode:'000000',newMode:'100644'}]),'full','new unreviewed adapters never inherit component scope');
for(const file of ['manager/_bootstrap.php','manager/assets/workspace-v2.js','services/ManagerAuthService.php','services/TourOfferCallbackService.php','tests/visual/fixtures/internal-notes.js','tests/visual/manager-media-compose.spec.js','migrations/056_future.sql',oauth,'tools/ci_change_scope.js','.github/workflows/workspace-v2-visual-qa.yml'])check(classify([{status:'M',path:tour},{status:'M',path:file}]),'full','selection mixed/shared change: '+file);
for(const status of ['A','D','R100','C100','T','U',undefined])check(classify([{status,path:tour}]),'full','selection requires existing regular modification: '+status);
check(classify([{status:'M',path:tour,oldMode:'100644',newMode:'100755'}]),'full','selection mode changes stay full');
for (const status of ['A','D','R100','C100','T','U']) {
  check(classify([{status,path:editorManifest,oldMode:'100644',newMode:'100644'}]),'full','editor manifest requires an existing modification: '+status);
}
check(classify([{status:'M',path:editorManifest,oldMode:'100644',newMode:'100755'}]),'full','editor manifest mode change stays full');
for (const changes of [[], null, [{}], [{ status: 'M', path: doc }], [{ status: 'M', path: oauth, previousPath: oauth }]]) {
  check(classify(changes), 'full', 'malformed, empty, documentation or rename');
}
for (const status of ['A', 'D', 'R', 'R100', 'C100', 'T', 'U', 'X', 'B', 'M100', '', undefined]) {
  check(classify([{ status, path: oauth }]), 'full', `reject status ${status}`);
}
for (const file of ['manager/_bootstrap.php', 'manager/ai-mcp.php', 'services/ManagerAuth.php', '.github/workflows/test.yml', 'migrations/100.sql', `${oauth}/extra`, `./${oauth}`]) {
  check(classify([{ status: 'M', path: oauth }, { status: 'M', path: file }]), 'full', `mixed shared path: ${file}`);
}
for (const [oldMode, newMode] of [['100644', '100755'], ['120000', '120000'], ['160000', '160000'], ['100644', undefined]]) {
  check(classify([{ status: 'M', path: oauth, oldMode, newMode }]), 'full', 'mode/type boundary');
}
check(classify([{ status: 'M', path: oauth, oldMode: '100755', newMode: '100755' }]), 'oauth', 'unchanged regular executable mode');
check(classify([{ status: 'A', path: fixture, oldMode: '000000', newMode: '120000' }]), 'full', 'added fixture must be regular');
check(classify([{ status: 'A', path: fixture, oldMode: '100644', newMode: '100644' }]), 'full', 'malformed fixture addition');
assert.throws(() => parseRawDiff(':garbage\0file\0')); assertions++;
assert.throws(() => parseRawDiff('unterminated')); assertions++;
check(oauthSpecOnlyChange(sharedSpec, fixtureImport + sharedSpec + consentLoop), true, 'native consent append leaves shared AI source unchanged');
const editorChange = head => editorManifestVersionOnlyChange(JSON.stringify(editorBase), JSON.stringify(head));
check(editorChange(editorNext), true, 'an editor version bump does not change package or backend dependencies');
check(editorChange(Object.fromEntries(Object.entries(editorNext).reverse())), true, 'manifest key order does not change its contract');
check(editorChange(editorBase), false, 'formatting alone is not an editor release');
for (const patch of [
  { schema: 2 }, { name: 'other-module' }, { contract: 'tour-selection-editor-host-v2' },
  { files: { ...editorBase.files, 'http.js': 'manager/assets/other-http-client.js' } },
  { files: { ...editorBase.files, 'extra.js': 'manager/assets/workspace-v2.js' } },
  { backend_inputs: [...editorBase.backend_inputs, 'services/ManagerAuthService.php'] },
  { backend_inputs: [...editorBase.backend_inputs].reverse() },
  { future_contract: true }, { files: null }, { files: [] }, { backend_inputs: [] },
]) check(editorChange({ ...editorNext, ...patch }), false, 'version bump cannot hide a package/host/backend contract change');
for (const version of [null, 2, '', '0.2', '0.2.2-dev', '0.2.2\n', '0.2.2\r\n', '../../0.2.2']) {
  check(editorChange({ ...editorNext, version }), false, 'invalid editor version keeps full coverage');
}
for (const source of ['{broken', 'null', '[]', '"manifest"', '{}']) {
  check(editorManifestVersionOnlyChange(source, JSON.stringify(editorNext)), false, 'invalid base manifest keeps full coverage');
  check(editorManifestVersionOnlyChange(JSON.stringify(editorBase), source), false, 'invalid head manifest keeps full coverage');
}
check(oauthSpecOnlyChange(fixtureImport + sharedSpec + consentLoop, fixtureImport + sharedSpec + consentLoop.replace('await startOAuthFixture(choice);', 'await startOAuthFixture(choice, 1);')), true, 'future OAuth-only assertion edit');
for (const changed of [
  fixtureImport + sharedSpec.replace('AI baseline', 'AI altered') + consentLoop,
  fixtureImport + sharedSpec + consentLoop + "test('extra AI',()=>{});\n",
  fixtureImport + sharedSpec + consentLoop + consentLoop,
  fixtureImport + sharedSpec + consentLoop.replace('});', '}'),
  fixtureImport + sharedSpec + consentLoop.replace("test('OAuth native '", "test.skip('OAuth native '"),
  fixtureImport + sharedSpec + consentLoop.replace('await startOAuthFixture(choice);', 'test.fixme();'),
  fixtureImport + fixtureImport + sharedSpec + consentLoop,
  fixtureImport + sharedSpec,
]) check(oauthSpecOnlyChange(sharedSpec, changed), false, 'malformed or shared-browser change falls back');

// The wrapper and fixture are selection inputs, not a shared-module exemption.
// Keep the real editor-only package shape and its mixed-backend counterexample.
function verifyPrivateEditorScope() {
  const changed = path => ({status:'M',path,oldMode:'100644',newMode:'100644'});
  const editorPackage = [tour,'manager/assets/workspace-v2-tour-selection.css',
    editorManifest,editorWrapper,editorFixture,'tests/visual/manager-tour-selection.spec.js',tourDoc];
  check(classify(editorPackage.map(changed)),'tour-selection','complete private editor package retains component coverage');
  check(classify([...editorPackage,'tests/run_manager_prepared_reply_regression.php'].map(changed)),
    'full','PR1305 diagnostic companion remains full; no shared-test exemption');
  for (const file of [editorWrapper,editorFixture]) {
    check(classify([changed(file)]),'tour-selection','standalone reviewed editor dependency: '+file);
    for (const status of ['A','D','R100','C100','T','U']) {
      check(classify([{...changed(file),status}]),'full','editor dependency status is not silently exempt: '+file+'/'+status);
    }
    for (const [oldMode,newMode] of [['100644','100755'],['120000','120000'],['160000','160000']]) {
      check(classify([{...changed(file),oldMode,newMode}]),'full','editor dependency mode/type stays full: '+file);
    }
    check(classify([{...changed(file),previousPath:file}]),'full','editor dependency copies cannot inherit scope');
    for (const adjacent of ['./'+file,file+'.bak',file+'/extra']) {
      check(classify([changed(file),changed(adjacent)]),'full','lookalike editor path stays full: '+adjacent);
    }
  }
  for (const dependency of ['modules/tour-selections/editor-app.php','manager/tour-selection-editor.php',
    'modules/tour-selections/unknown-helper.php','manager/_bootstrap.php',
    'tests/visual/fixtures/internal-notes.js','tests/visual/manager-ai-draft.spec.js',
    'tests/support/prepared-input-fixture.php','tests/run_manager_prepared_reply_regression.php',
    'services/ManagerAuthService.php','migrations/999_changed.sql',
    'tools/ci_change_scope.js','.github/workflows/workspace-v2-visual-qa.yml']) {
    check(classify([changed(editorWrapper),changed(editorFixture),changed(dependency)]),
      'full','shared, unknown or policy dependency retains full coverage: '+dependency);
  }
}
verifyPrivateEditorScope();

const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'ci-scope-'));
try {
  const git = args => execFileSync('git', args, { cwd: temp, encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] }).trim();
  const put = (name, content) => { fs.mkdirSync(path.dirname(path.join(temp, name)), { recursive: true }); fs.writeFileSync(path.join(temp, name), content); };
  git(['init', '-q']); git(['config', 'user.name', 'CI scope regression']); git(['config', 'user.email', 'ci@example.invalid']);
  git(['config', 'core.filemode', 'true']);
  put(oauth, 'base\n'); put(doc, 'docs\n'); put('manager/_bootstrap.php', 'shared\n');
  put('manager/assets/workspace-v2-tour-choices.css', 'base booking layout\n');
  put(tour,'base selection\n');put(tourService,'<?php // base\n');put(tourDoc,'selection docs\n');
  put(editorManifest, JSON.stringify(editorBase));
  put(editorWrapper,'<?php // standalone wrapper\n');put(editorFixture,'module.exports = {};\n');
  put('tests/run_manager_prepared_reply_regression.php','<?php // shared backend fixture\n');
  put('tests/visual/manager-tour-selection.spec.js', 'base selection cases\n');
  put('tools/manager2_visual_shards.js', '// base case allocation\n');
  put(collectorPage,'collector page base\n');
  for(const file of collector1108)put(file,'collector dependency base\n');
  put(browserSpec, sharedSpec);
  git(['add', '.']); git(['commit', '-qm', 'base']);
  const base = git(['rev-parse', 'HEAD']);
  const eventPath = path.join(temp, 'event.json');
  const outputPath = path.join(temp, 'output.txt');
  let lastProof=false, lastBackend;
  function run(event, overrides = {}) {
    fs.writeFileSync(eventPath, typeof event === 'string' ? event : JSON.stringify(event));
    fs.writeFileSync(outputPath, '');
    const env = { ...process.env, GITHUB_EVENT_NAME: 'pull_request', GITHUB_EVENT_PATH: eventPath, GITHUB_OUTPUT: outputPath, ...overrides };
    const result = JSON.parse(execFileSync(process.execPath, [selector], { cwd: temp, env, encoding: 'utf8' }));
    lastProof=result.proveTourSelection===true;
    lastBackend=result.backend;
    check(fs.readFileSync(outputPath, 'utf8'), `mode=${result.mode}\ntour-proof=${lastProof}\nhotel-proof=${result.proveHotelCatalogue === true}\n`, 'GitHub outputs match JSON');
    return result.mode;
  }
  const event = head => ({ pull_request: { base: { sha: base }, head: { sha: head } } });
  function commitCase(message, mutate, expected,proof=false) {
    git(['reset', '--hard', '-q', base]); git(['clean', '-fdq']);
    mutate(); git(['add', '-A']); git(['commit', '-qm', message]);
    check(run(event(git(['rev-parse', 'HEAD']))), expected, message);
    check(lastProof,proof,'additional component proof only for its CI-rule edits');
  }
  commitCase('standalone editor wrapper-only edit has native component ownership',()=>put(editorWrapper,'<?php // changed wrapper\n'),'tour-selection');
  commitCase('private editor fixture-only edit has native component ownership',()=>put(editorFixture,'module.exports = {changed:true};\n'),'tour-selection');
  commitCase('complete private editor package retains exact dependencies',()=>{
    put(tour,'changed editor\n');put(editorManifest,JSON.stringify(editorNext));
    put(editorWrapper,'<?php // changed wrapper\n');put(editorFixture,'module.exports = {changed:true};\n');
    put('tests/visual/manager-tour-selection.spec.js','changed complete editor cases\n');
  },'tour-selection');
  commitCase('private editor and shared backend diagnostic stay full',()=>{
    put(editorWrapper,'<?php // changed wrapper\n');put(editorFixture,'module.exports = {changed:true};\n');
    put('tests/run_manager_prepared_reply_regression.php','<?php // changed shared diagnostic\n');
  },'full');
  commitCase('private editor wrapper deletion stays full',()=>fs.unlinkSync(path.join(temp,editorWrapper)),'full');
  commitCase('private editor fixture rename stays full',()=>fs.renameSync(path.join(temp,editorFixture),path.join(temp,editorFixture+'.renamed')),'full');
  commitCase('private editor wrapper mode change stays full',()=>fs.chmodSync(path.join(temp,editorWrapper),0o755),'full');
  commitCase('wrapper and editor contract change stay full',()=>{
    put(editorWrapper,'<?php // changed wrapper\n');
    put(editorManifest,JSON.stringify({...editorNext,contract:'tour-selection-editor-host-v2'}));
  },'full');
  commitCase('selection UI change',()=>put(tour,'changed selection\n'),'tour-selection');
  commitCase('PR1171 editor UI, complete component spec and version-only manifest',()=>{
    put(tour,'changed editor history boundary\n');
    put('tests/visual/manager-tour-selection.spec.js','changed complete selection cases\n');
    put(editorManifest,JSON.stringify(editorNext));
  },'tour-selection');
  commitCase('editor manifest-only version bump retains complete component proof',()=>put(editorManifest,JSON.stringify(editorNext)),'tour-selection');
  for (const patch of [
    { files: { ...editorBase.files, 'http.js': 'manager/assets/other-http-client.js' } },
    { backend_inputs: [...editorBase.backend_inputs, 'services/ManagerAuthService.php'] },
    { contract: 'tour-selection-editor-host-v2' }, { schema: 2 },
  ]) commitCase('editor version with changed contract '+Object.keys(patch)[0],()=>{
    put(tour,'changed editor\n');put(editorManifest,JSON.stringify({ ...editorNext, ...patch }));
  },'full');
  commitCase('editor malformed manifest with UI change',()=>{put(tour,'changed editor\n');put(editorManifest,'{broken');},'full');
  commitCase('editor version with shared auth change',()=>{
    put(editorManifest,JSON.stringify(editorNext));put('manager/_bootstrap.php','changed shared\n');
  },'full');
  commitCase('editor manifest addition remains full',()=>put('modules/tour-selections/other.json',JSON.stringify(editorNext)),'full');
  commitCase('editor manifest deletion remains full',()=>fs.unlinkSync(path.join(temp,editorManifest)),'full');
  commitCase('editor manifest rename remains full',()=>fs.renameSync(path.join(temp,editorManifest),path.join(temp,'modules/tour-selections/renamed.json')),'full');
  commitCase('editor manifest mode change remains full',()=>fs.chmodSync(path.join(temp,editorManifest),0o755),'full');
  commitCase('PR1104 isolated collector copy',()=>put(collectorPage,'collector title changed\n'),'tour-selection');
  commitCase('PR1108 complete collector diff',()=>{for(const file of collector1108)put(file,'changed collector dependency\n');},'tour-selection');
  commitCase('reviewed collector calculator addition',()=>put(collectorPrice,'module.exports = {};\n'),'tour-selection');
  commitCase('unreviewed new adapter addition',()=>put('extensions/selection-collector/new-adapter.js','unknown\n'),'full');
  commitCase('collector with shared bootstrap',()=>{put(collectorPage,'changed\n');put('manager/_bootstrap.php','shared changed\n');},'full');
  commitCase('collector rename',()=>fs.renameSync(path.join(temp,collectorPage),path.join(temp,'manager/renamed-collector.php')),'full');
  commitCase('collector deletion',()=>fs.unlinkSync(path.join(temp,collectorPage)),'full');
  commitCase('collector symlink addition',()=>fs.symlinkSync('popup.js',path.join(temp,collectorPrice)),'full');
  commitCase('collector executable addition',()=>{put(collectorPrice,'module.exports = {};\n');fs.chmodSync(path.join(temp,collectorPrice),0o755);},'full');
  commitCase('collector mode change',()=>fs.chmodSync(path.join(temp,collectorPage),0o755),'full');
  commitCase('collector documentation only',()=>put('extensions/selection-collector/README.md','collector docs changed\n'),'full');
  commitCase('selection private/public server owner',()=>put(tourService,'<?php // changed\n'),'tour-selection');
  commitCase('selection with docs',()=>{put(tour,'changed\n');put(tourDoc,'updated\n');},'tour-selection');
  commitCase('selection plus shared bootstrap',()=>{put(tour,'changed\n');put('manager/_bootstrap.php','shared changed\n');},'full');
  commitCase('selection runtime addition',()=>put('selection/photo.php','<?php\n'),'full');
  commitCase('CI edits retain full and commission scoped browser runner',()=>put('tools/ci_change_scope.js','// changed CI\n'),'full',true);
  commitCase('shared sharder edits retain full and commission both component parts',()=>put('tools/manager2_visual_shards.js','// changed case allocation\n'),'full',true);
  commitCase('OAuth change', () => put(oauth, 'changed\n'), 'oauth');
  commitCase('new browser fixture', () => put(fixture, 'module.exports = {};\n'), 'oauth');
  commitCase('documentation only', () => put(doc, 'changed docs\n'), 'full');
  commitCase('mixed shared auth', () => { put(oauth, 'changed\n'); put('manager/_bootstrap.php', 'changed shared\n'); }, 'full');
  commitCase('deleted OAuth', () => fs.unlinkSync(path.join(temp, oauth)), 'full');
  commitCase('renamed OAuth', () => fs.renameSync(path.join(temp, oauth), path.join(temp, 'manager/renamed.php')), 'full');
  commitCase('symlink OAuth', () => { fs.unlinkSync(path.join(temp, oauth)); fs.symlinkSync('../docs/MANAGER_PREPARED_REPLIES.md', path.join(temp, oauth)); }, 'full');
  commitCase('mode change', () => fs.chmodSync(path.join(temp, oauth), 0o755), 'full');
  commitCase('added runtime file', () => put('services/ManagerPreparationOAuth.php', '<?php\n'), 'full');
  commitCase('isolated consent spec append', () => put(browserSpec, fixtureImport + sharedSpec + consentLoop), 'oauth');
  commitCase('shared AI browser change', () => put(browserSpec, fixtureImport + sharedSpec.replace('AI baseline', 'AI changed') + consentLoop), 'full');
  check(run(event(base)), 'full', 'empty real diff');
  check(run(event('a'.repeat(40))), 'full', 'missing commit ref');
  check(run(event('--invalid-ref')), 'full', 'malformed commit SHA');
  check(run({ pull_request: { head: { sha: base } } }), 'full', 'missing base SHA');
  check(run('{broken'), 'full', 'invalid event JSON');
  check(run(event(base), { GITHUB_EVENT_PATH: '' }), 'full', 'no event path');
  check(run(event(base), { GITHUB_EVENT_PATH: path.join(temp, 'missing.json') }), 'full', 'missing event file');
  check(run(event(base), { GITHUB_EVENT_NAME: 'push' }), 'full', 'push event never narrows');
  check(run(event(base), { GITHUB_EVENT_NAME: '' }), 'full', 'missing event name never narrows');
  // A green synthetic merge is insufficient for the repository's strict
  // required checks when the PR branch itself predates main. Fail before scopes.
  git(['reset', '--hard', '-q', base]); git(['clean', '-fdq']);
  put('docs/unrelated-ci-base.txt', 'accepted independent base update\n');
  git(['add', '-A']); git(['commit', '-qm', 'advance main independently']);
  const advancedBase = git(['rev-parse', 'HEAD']);
  git(['reset', '--hard', '-q', base]); git(['clean', '-fdq']);
  put(oauth, 'candidate on the previous base\n');
  git(['add', '-A']); git(['commit', '-qm', 'stale PR candidate']);
  const staleHead = git(['rev-parse', 'HEAD']);
  const staleEvent = { pull_request: { base: { sha: advancedBase }, head: { sha: staleHead } } };
  fs.writeFileSync(eventPath, JSON.stringify(staleEvent));
  fs.writeFileSync(outputPath, '');
  const blocked = spawnSync(process.execPath, [selector], { cwd: temp, encoding: 'utf8',
    env: { ...process.env, GITHUB_EVENT_NAME: 'pull_request', GITHUB_EVENT_PATH: eventPath, GITHUB_OUTPUT: outputPath } });
  check(blocked.status, 1, 'stale branch is a failing gate, not success or a full retry');
  const blockedResult = JSON.parse(blocked.stdout);
  check(blockedResult.blocked, true, 'known stale ancestry is explicit');
  check(blockedResult.reason, 'base_not_in_head', 'diagnosis identifies the required update');
  check(fs.readFileSync(outputPath, 'utf8'), '', 'blocked scope cannot publish a usable mode');
  check(blocked.stderr.includes('integrate the current main'), true, 'stale branch explains its next action');
  check(run(staleEvent, { GITHUB_EVENT_NAME: 'workflow_dispatch' }), 'full', 'standalone manual runs retain full coverage');
  git(['merge', '--no-edit', advancedBase]);
  check(run({ pull_request: { base: { sha: advancedBase }, head: { sha: git(['rev-parse', 'HEAD']) } } }),
    'oauth', 'after integrating main, the unchanged candidate follows its ordinary scope');

  // Checkout can fetch a newer main even when the saved PR event still names
  // the old base. That ancestry passes, but final release admission cannot.
  const integratedHead = git(['rev-parse', 'HEAD']);
  const mainEvent = (eventBase, head) => ({ pull_request: { base: { ref: 'main', sha: eventBase }, head: { sha: head } } });
  git(['update-ref', 'refs/remotes/origin/main', advancedBase]);
  fs.writeFileSync(eventPath, JSON.stringify(mainEvent(base, staleHead)));
  fs.writeFileSync(outputPath, '');
  const obsoleteEvent = spawnSync(process.execPath, [selector], { cwd: temp, encoding: 'utf8',
    env: { ...process.env, GITHUB_EVENT_NAME: 'pull_request', GITHUB_EVENT_PATH: eventPath, GITHUB_OUTPUT: outputPath } });
  check(obsoleteEvent.status, 1, 'already superseded PR event fails before expensive scopes');
  check(JSON.parse(obsoleteEvent.stdout).reason, 'event_base_superseded', 'fetched main identifies the obsolete event');
  check(JSON.parse(obsoleteEvent.stdout).blocked, true, 'obsolete event is a rejection, not reduced coverage');
  check(fs.readFileSync(outputPath, 'utf8'), '', 'obsolete event publishes no usable scope outputs');
  check(obsoleteEvent.stderr.includes('PR event base predates'), true, 'event staleness is distinct from branch ancestry');
  fs.writeFileSync(eventPath, JSON.stringify(mainEvent(base, integratedHead)));
  const alreadyIntegrated = spawnSync(process.execPath, [selector], { cwd: temp, encoding: 'utf8',
    env: { ...process.env, GITHUB_EVENT_NAME: 'pull_request', GITHUB_EVENT_PATH: eventPath, GITHUB_OUTPUT: outputPath } });
  check(alreadyIntegrated.status, 1, 'integrated head does not make an obsolete event current');
  check(JSON.parse(alreadyIntegrated.stdout).reason, 'event_base_superseded', 'even an integrated head needs a current event');
  check(fs.readFileSync(outputPath, 'utf8'), '', 'integrated head with stale event still publishes no mode');
  check(run(mainEvent(advancedBase, integratedHead)), 'oauth', 'current event and fetched main retain the audited scope');
  check(run(mainEvent(base, staleHead), { GITHUB_EVENT_NAME: 'workflow_dispatch' }), 'full', 'manual checks do not grant early release admission');

  git(['update-ref', '-d', 'refs/remotes/origin/main']);
  check(run(mainEvent(advancedBase, integratedHead)), 'full', 'missing fetched main cannot select a reduced scope');
  git(['update-ref', 'refs/remotes/origin/main', base]);
  check(run(mainEvent(advancedBase, integratedHead)), 'full', 'older local remote snapshot is not a proven advance');
  git(['reset', '--hard', '-q', base]); git(['clean', '-fdq']);
  put('docs/divergent-ci-base.txt', 'different history, not a proven main advance\n');
  git(['add', '-A']); git(['commit', '-qm', 'divergent remote snapshot']);
  git(['update-ref', 'refs/remotes/origin/main', git(['rev-parse', 'HEAD'])]);
  check(run(mainEvent(advancedBase, integratedHead)), 'full', 'divergent snapshot cannot trigger the early rejection');
  git(['update-ref', 'refs/remotes/origin/main', git(['rev-parse', `HEAD:${oauth}`])]);
  check(run(mainEvent(advancedBase, integratedHead)), 'full', 'non-commit remote snapshot is unavailable evidence');
  git(['tag', '-a', 'remote-tag', advancedBase, '-m', 'not a branch commit']);
  git(['update-ref', 'refs/remotes/origin/main', git(['rev-parse', 'refs/tags/remote-tag'])]);
  check(run(mainEvent(advancedBase, integratedHead)), 'full', 'a tag peeled to main is not a raw remote branch commit');
  git(['update-ref', 'refs/remotes/origin/main', advancedBase]);
  for (const ref of ['release/main', '../main', '--help', null]) {
    const foreignRefEvent = mainEvent(base, staleHead);
    foreignRefEvent.pull_request.base.ref = ref;
    check(run(foreignRefEvent), 'full', 'unknown base ref is never interpolated or mistaken for origin/main: ' + ref);
  }

  git(['reset', '--hard', '-q', advancedBase]); git(['clean', '-fdq']);
  put(tour, 'current selection change\n');
  git(['add', '-A']); git(['commit', '-qm', 'current component candidate']);
  check(run(mainEvent(advancedBase, git(['rev-parse', 'HEAD']))), 'tour-selection', 'current fetched base preserves complete selection scope');
  put('manager/_bootstrap.php', 'current shared change\n');
  git(['add', '-A']); git(['commit', '-qm', 'current mixed candidate']);
  check(run(mainEvent(advancedBase, git(['rev-parse', 'HEAD']))), 'full', 'current fetched base never narrows mixed coverage');
  git(['reset', '--hard', '-q', advancedBase]); git(['clean', '-fdq']);
  put('tools/ci_change_scope.js', '// policy change still requires component commissioning\n');
  git(['add', '-A']); git(['commit', '-qm', 'policy change with unavailable remote snapshot']);
  git(['update-ref', '-d', 'refs/remotes/origin/main']);
  check(run(mainEvent(advancedBase, git(['rev-parse', 'HEAD']))), 'full', 'unavailable snapshot keeps policy changes full');
  check(lastProof, true, 'conservative fallback preserves component commissioning for policy changes');
  git(['reset', '--hard', '-q', advancedBase]); git(['clean', '-fdq']);
  put('manager/assets/workspace-v2-tour-choices.css', 'changed booking layout\n');
  git(['add', '-A']); git(['commit', '-qm', 'style change with unavailable remote snapshot']);
  check(run(mainEvent(advancedBase, git(['rev-parse', 'HEAD']))), 'full', 'unavailable snapshot keeps styling changes full');
  check(lastBackend, 'full', 'conservative fallback cannot apply the styling backend shortcut');
  put(hotelDir+hotelIndex,JSON.stringify(originalIndex));
  put(hotelDir+hotelManifest,JSON.stringify(hotelFixture.base[hotelManifest]));
  git(['add','-A']); git(['commit','-qm','hotel catalogue base']);
  put(telegramObserver,'original public observer\n');
  put(telegramObserverCases,'original public observer tests\n');
  git(['add','-A']); git(['commit','-qm','Telegram observer base']);
  const dataBase = git(['rev-parse','HEAD']);
  git(['update-ref','refs/remotes/origin/main',dataBase]);
  put(hotelDir+hotelIndex,JSON.stringify(addedIndex));
  put(hotelDir+hotelManifest,JSON.stringify(hotelFixture.head[hotelManifest]));
  put(hotelDir+hotelBundle,'{}');
  git(['add','-A']); git(['commit','-qm','catalogue append proposal']);
  const dataEvent = mainEvent(dataBase,git(['rev-parse','HEAD']));
  check(run(dataEvent),'full','hotel data scope preserves other workflow mode');
  check(lastBackend,'hotel-catalogue-data','native Git diff selects only the hotel data backend');
  check(run(dataEvent,{GITHUB_EVENT_NAME:'workflow_dispatch'}),'full','manual event remains full');
  check(lastBackend,undefined,'manual workflow never selects a component profile');
  git(['reset','--hard','-q',dataBase]);
  put(telegramObserver,'changed public observer\n');
  put(telegramObserverCases,'changed public observer tests\n');
  git(['add','-A']); git(['commit','-qm','Telegram observer-only proposal']);
  check(run(mainEvent(dataBase,git(['rev-parse','HEAD']))),'full','observer retains the shared workflow mode');
  check(lastBackend,'telegram-public-observer','exact native Git diff selects only the observer backend');
  put('tools/anytour_existing_post_batch.php','shared writer change\n');
  git(['add','-A']); git(['commit','-qm','mixed observer and writer proposal']);
  check(run(mainEvent(dataBase,git(['rev-parse','HEAD']))),'full','mixed observer keeps the shared workflow mode');
  check(lastBackend,'full','a writer change cannot use the observer backend');
  git(['reset','--hard','-q',dataBase]);
  for (const file of manager3Styles) put(file,'body { color: black; }\n');
  git(['add','-A']); git(['commit','-qm','add Manager3 styles']);
  const styleBase = git(['rev-parse','HEAD']);
  check(run(mainEvent(dataBase,styleBase)), 'full', 'new Manager3 styles are outside the profile');
  check(lastBackend, 'full', 'additions require full backend checks');
  git(['update-ref','refs/remotes/origin/main',styleBase]);
  for (const files of [[shellStyle.path], [inboxStyle.path], manager3Styles]) {
    git(['reset','--hard','-q',styleBase]);
    for (const file of files) put(file,'body { color: blue; }\n');
    git(['add','-A']); git(['commit','-qm','modify Manager3 styles']);
    check(run(mainEvent(styleBase,git(['rev-parse','HEAD']))), 'full', 'Manager3 keeps full workflow mode');
    check(lastBackend, 'manager3-style', 'exact Manager3 style change: '+files);
  }
  const styleHead = git(['rev-parse','HEAD']);
  for (const name of ['workflow_dispatch','push','']) {
    check(run(mainEvent(styleBase,styleHead),{GITHUB_EVENT_NAME:name}), 'full', 'only PRs can select the profile');
    check(lastBackend, undefined, 'non-PR events publish no backend shortcut');
  }
  const missingRef = mainEvent(styleBase,styleHead);
  delete missingRef.pull_request.base.ref;
  check(run(missingRef), 'full', 'Manager3 needs a main event');
  check(lastBackend, 'full', 'a missing base ref never reduces Manager3 coverage');
  put('manager3/assets/manager3.js','// mixed\n');
  git(['add','-A']); git(['commit','-qm','mixed Manager3 style and JS']);
  check(run(mainEvent(styleBase,git(['rev-parse','HEAD']))), 'full', 'mixed Manager3 diff retains full mode');
  check(lastBackend, 'full', 'mixed Manager3 backend is full');
  git(['update-ref','-d','refs/remotes/origin/main']);
  check(run(mainEvent(styleBase,styleHead)), 'full', 'Manager3 needs current main evidence');
  check(lastBackend, 'full', 'unavailable main never reduces Manager3 coverage');
  git(['reset', '--hard', '-q', integratedHead]);

  const brokenHead = git(['rev-parse', 'HEAD']);
  const brokenTree = git(['rev-parse', `${brokenHead}^{tree}`]);
  fs.unlinkSync(path.join(temp, '.git', 'objects', brokenTree.slice(0, 2), brokenTree.slice(2)));
  check(run(event(brokenHead)), 'full', 'diff failure after commit refs validate');
} finally { fs.rmSync(temp, { recursive: true, force: true }); }
// Release checks remain mandatory here, but their implementation is isolated
// from the selector file watched by native browser QA.
async function productionCatalogueScope() {
  const base = '1'.repeat(40), head = '2'.repeat(40);
  const repository = 'pyatkoff/max-search-bot', branch = 'refs/heads/main';
  const env = {GITHUB_REPOSITORY:repository,GITHUB_EVENT_NAME:'push',
    GITHUB_WORKFLOW_REF:repository+'/.github/workflows/deploy.yml@'+branch,
    GITHUB_JOB:'verify-syntax',GITHUB_RUN_ATTEMPT:'1',GITHUB_REF:branch,GITHUB_SHA:head};
  const event = {before:base,after:head,ref:branch,repository:{full_name:repository},
    forced:false,created:false,deleted:false};
  const rawDiff = changes => changes.map(change => ':'+change.oldMode+' '+change.newMode+' '+
    'a'.repeat(40)+' '+'b'.repeat(40)+' '+change.status+'\0'+change.path+'\0').join('');
  const gitFixture = (changes=hotelChanges,parent=base) => args => {
    if(args[0]==='rev-parse')return args[1]==='HEAD'?head+'\n':parent+'\n';
    if(args[0]==='diff')return rawDiff(changes);
    if(args[0]==='show'){
      const [commit,file]=args[1].split(':');
      return hotelRead(hotelFixture)(commit===base?'base':'head',file);
    }
    throw new Error('unexpected fixture command');
  };
  let reads=0;
  const approved = async (b,h) => {reads++;return b===base&&h===head;};
  const ctx = {env,event,git:gitFixture(),acceptedBaseline:approved};
  check(await selectDeployScope(ctx),'hotel-catalogue-data','verified exact production append selects catalogue release checks');
  check(await selectDeployScope({...ctx,acceptedBaseline:async()=>false}),'full','uninstalled parent keeps the full release');
  check(await selectDeployScope({...ctx,acceptedBaseline:async()=>{throw Error('unknown receipt');}}),'full','unknown baseline keeps the full release');
  for(const denied of [
    {env:{...env,GITHUB_EVENT_NAME:'workflow_dispatch'}},
    {env:{...env,GITHUB_RUN_ATTEMPT:'2'}},
    {env:{...env,GITHUB_JOB:'deploy'}},
    {env:{...env,GITHUB_JOB:'verify-inventory'}},
    {env:{...env,GITHUB_SHA:base}},
    {event:undefined},
    {event:{...event,forced:true}},
    {event:{...event,before:'0'.repeat(40)}},
    {git:gitFixture(hotelChanges,'3'.repeat(40))},
    {git:gitFixture([...hotelChanges,{path:'manager/api.php',status:'M',oldMode:'100644',newMode:'100644'}])},
  ])check(await selectDeployScope({...ctx,...denied}),'full','manual, mixed or ambiguous production source keeps full coverage');
  check(reads,1,'only the exact clean data source consults authenticated installation evidence');
  const observer = {...ctx,git:gitFixture(telegramChanges)};
  check(await selectDeployScope(observer),'telegram-public-observer','observer-only push with an accepted exact parent');
  check(await selectDeployScope({...observer,acceptedBaseline:async()=>false}),'full','observer with unproven parent stays full');
  check(await selectDeployScope({...observer,env:{...env,GITHUB_RUN_ATTEMPT:'2'}}),'full','observer reattempt stays full');
  check(await selectDeployScope({...observer,git:gitFixture([...telegramChanges,modifiedFile('tools/anytour_existing_post_batch.php')])}),'full','mixed observer release stays full');
  check(reads,2,'a mixed or repeated observer release cannot use baseline evidence');
}
productionCatalogueScope().then(() => require('./release_lifecycle_regression')(check)).then(() => require('./release_preparation_regression')(check)).then(() => require('./release_ci_event_regression')(check)).then(() => {
  process.stdout.write('CI scope, release priority and release slot regression: ' + assertions + ' assertions passed\n');
}).catch(error => { process.stderr.write(String(error.stack || error) + '\n'); process.exitCode = 1; });

