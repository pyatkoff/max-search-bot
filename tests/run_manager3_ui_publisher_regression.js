'use strict';
const crypto = require('node:crypto');

const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {binding, recordState} = require('../tools/release_slot_close');
const root = path.resolve(__dirname, '..');
const crossed = !process.argv.includes('--joined');
const repo = {full_name: 'pyatkoff/max-search-bot'};

async function exercise(dir) {
  const app = path.join(dir, 'app'), output = path.join(dir, 'build');
  fs.mkdirSync(app);
  const env = {PATH: process.env.PATH, GIT_ALLOW_PROTOCOL: '', GIT_NO_LAZY_FETCH: '1',
    GIT_AUTHOR_DATE: '2026-01-01T00:00:00Z', GIT_COMMITTER_DATE: '2026-01-01T00:00:00Z'};
  const run = (cmd, ...args) => execFileSync(cmd, args, {cwd: app, env, encoding: 'utf8'}).trim();
  const git = (...args) => run('git', '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid', ...args);
  const commit = message => {
    git('add', '.');
    git('commit', '-qm', message);
    return git('rev-parse', 'HEAD');
  };
  git('init', '-q');
  const core = run('python3', '-B', '-c',
    'import sys; sys.path.insert(0,sys.argv[1]); import manager3_ui_package as ui; print(*ui.INTERFACE_CORE)',
    path.join(root, 'tools'));
  for (const file of core.split(' ')) {
    fs.mkdirSync(path.dirname(path.join(app, file)), {recursive: true});
    fs.copyFileSync(path.join(root, file), path.join(app, file));
  }
  fs.writeFileSync(path.join(app,'unrelated.txt'),'excluded fixture body');
  const rootCommit=commit('root');
  const ancestor=git('commit-tree','HEAD^{tree}','-p',rootCommit,'-m','ancestor');
  const base=git('commit-tree','HEAD^{tree}','-p',ancestor,'-m','base');
  // Two paths to the same base, including a longer intermediate chain.
  // Merely including the two parents of the final merge is insufficient.
  const baseTree=git('rev-parse',base+'^{tree}');
  const branch=git('commit-tree',baseTree,'-p',base,'-m','branch');
  const mid=git('commit-tree',baseTree,'-p',branch,'-m','intermediate');
  const side=git('commit-tree',baseTree,'-p',base,'-m','other');
  const joined=git('commit-tree',baseTree,'-p',mid,'-p',side,'-m','join');
  git('checkout','-q','--detach',crossed ? ancestor : joined);
  for (const file of ['assets/manager3.css', 'manager3-inbox.css', 'assets/manager3.js', 'manager3-inbox.mjs']) {
    fs.appendFileSync(path.join(app, 'manager3', file), '\n/* fixture */\n');
  }
  const change = commit('interface'), tree = git('rev-parse', 'HEAD^{tree}');
  // A -> B, A -> X, source = merge(X, B). The older boundary A must
  // be authenticated via B. B remains the first parent of the final merge.
  const source=crossed ? git('commit-tree',tree,'-p',change,'-p',base,'-m','merge base') : change;
  if(crossed){
    const boundary=git('rev-list','--boundary',base+'..'+source).split('\n').filter(id=>id[0]==='-');
    assert.deepEqual(boundary.sort(),['-'+ancestor,'-'+base].sort());
  }
  const sibling = git('commit-tree', tree, '-p', base, '-m', 'same bytes');
  const merge = (head, result = tree) => git('commit-tree', result, '-p', base, '-p', head, '-m', 'merged');
  // The actual build runs before the merge object or slot even exists.
  const {prepareRestoreBuild,withRestoreBuild}=require('../tools/manager3_restore_history');
  const build=head=>prepareRestoreBuild(app,{base,source:head},output+'-'+head);
  if(crossed){
    const reject=head=>assert.throws(()=>build(head),/restore_history_invalid/);
    reject(change); // X shares A, but does not descend from B.
    const unrelated=git('commit-tree',tree,'-m','unrelated root');
    reject(git('commit-tree',tree,'-p',unrelated,'-p',base,'-m','unrelated side'));
  }
  const transfer=prepareRestoreBuild(app,{base,source},output);
  const versionAt=dir=>JSON.parse(fs.readFileSync(path.join(dir,'receipt.json'))).version;
  const version=versionAt(output);
  const twin=build(sibling);
  assert.equal(versionAt(output+'-'+sibling),version);
  const main = merge(source);

  const marker = {comment_id: 14, owner_id: 9, updated_at: '2026-01-01T00:00:00Z', head_sha: source};
  const body = value => '<!-- release-slot-close:v1 ' + JSON.stringify(value) + ' -->';
  const pr = {merged: true, state: 'closed', number: 7, merge_commit_sha: main, body: body(marker),
    head: {repo, sha: source}, base: {repo, ref: 'main'}};
  const record = {id: 14, user: {id: 9}, author_association: 'MEMBER', updated_at: marker.updated_at,
    issue_url: 'https://api.github.com/repos/' + repo.full_name + '/issues/1122', body: 'PR7: выпуск занят'};
  const snapshot = {pr, record, main, installed: base, admitted: true};
  const expected = {pr: 7, merge: main, base, source, version, comment_id: 14, owner_id: 9, updated_at: marker.updated_at};
  const wrongTree = merge(source, git('rev-parse', base + '^{tree}'));
  const reversed=git('commit-tree',tree,'-p',source,'-p',base,'-m','reversed');
  for(const invalid of [wrongTree,reversed,merge(sibling)]){
    await assert.rejects(withRestoreBuild(transfer,app,{...expected,merge:invalid},
      ()=>assert.fail('unexpected merge reached the publisher')),/restore_history_invalid/);
  }
  const forged = {...pr, merge_commit_sha: wrongTree};
  assert.equal(recordState(record, binding(forged, wrongTree)), 'active');
  console.log('Existing slot check alone accepts a different merge tree');
  const {checkPublisher} = require('../tools/manager3_ui_publisher');
  let reads = 0;
  const result = await checkPublisher(app, output, expected, async () => { reads++; return snapshot; });
  assert.equal(reads, 2);
  assert.deepEqual(result, expected);
  // The installed checkout remains on the synthetic CORE throughout.
  git('checkout', '-q', '--detach', base);
  await verifyInterface(app, output, expected, snapshot, sibling, transfer, twin);
  let rejected = 0;
  async function refuse(pin, observations, pattern) {
    await assert.rejects(checkPublisher(app, output, pin, async () => observations.shift()), pattern);
    rejected++;
  }
  await refuse({...expected, merge: wrongTree}, [{...snapshot, main: wrongTree, pr: forged}], /merge/);
  const other = merge(sibling);
  await refuse({...expected, merge: other}, [{...snapshot, main: other, pr: {...pr, merge_commit_sha: other}}], /merge/);
  await refuse({...expected, version: '0'.repeat(64) + version.slice(64)}, [snapshot], /receipt/);
  const drift = [
    {main: source}, {installed: source}, {admitted: false}, {admitted: 'true'},
    {pr: {...pr, body: pr.body.replace('{', '{"owner_id":8,')}},
    {pr: {...pr, body: pr.body + '<!-- release-slot-close:v2 {} -->'}},
    {pr: {...pr, body: ''}}, {pr: {...pr, body: pr.body + pr.body}},
    {pr: {...pr, head: {repo, sha: sibling}, body: body({...marker, head_sha: sibling})}},
    {record: {...record, body: 'PR7: установлено, выпуск свободен'}},
    {record: {...record, issue_url: record.issue_url + '0'}},
    {record: {...record, updated_at: '2026-01-01T00:00:01Z'}},
    {record: {...record, user: {id: 8}}, pr: {...pr, body: body({...marker, owner_id: 8})}},
    {record: {...record, id: 15}, pr: {...pr, body: body({...marker, comment_id: 15})}},
  ];
  for (const change of drift) await refuse(expected, [snapshot, {...snapshot, ...change}], /publisher|binding|record/);
  await refuse(expected, [snapshot], /publisher/);
  fs.appendFileSync(path.join(output, version, 'reader.js'), 'x');
  await refuse(expected, [snapshot], /package/);
  console.log(JSON.stringify({synthetic: true, reads, result, rejected}));
}

const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-slot-'));
exercise(tmp).finally(() => fs.rmSync(tmp, {recursive: true, force: true}));

async function verifyInterface(app, output, expected, snapshot, sibling, transfer, twin) {
  const {base, merge: main, source, version, ...binding} = expected;
  const marker = {comment_id: binding.comment_id, owner_id: binding.owner_id, updated_at: binding.updated_at};
  const {collectInterfaceProof} = require('../tools/manager3_ui_proof');
  const R = require('../tools/deployment_release');
  const receipt = {schema: 2, sha: base, run_id: '123', install_attempt: 1, smoke_attempt: 1,
    diagnostics_attempt: 1, reported_at: marker.updated_at,
    ...Object.fromEntries(R.INSTALL_STAGES.map(s => [s, 'success']))};
  const sha256 = bytes => crypto.createHash('sha256').update(bytes).digest('hex');
  const operation = sha256(main + '/activate');
  // Exercise the server receipt format on synthetic file responses without
  // installing, switching or creating a pointer in the temporary checkout.
  const activated = R.parseJson(execFileSync('python3', ['-B', '-c', `
import json, sys
from pathlib import Path
sys.path.insert(0, sys.argv[1])
from manager3_ui_switch_result import prepare_observer
base, source, merge, version, operation, output = sys.argv[2:]
package = dict(base=base, source=source, version=version)
observer = prepare_observer(Path.cwd(), merge, package, 'activate', operation)
responses = {name: (Path(output) / version / name).read_bytes() for name, _ in observer.bodies}
print(json.dumps(observer.result(responses)))
`, path.join(root, 'tools'), base, source, main, version, operation, output], {cwd: app,
    env: {PATH: process.env.PATH, GIT_ALLOW_PROTOCOL: '', GIT_NO_LAZY_FETCH: '1'}}));
  const installed = R.releaseRecord(receipt, {sha: base, id: receipt.run_id, attempt: 1, event: 'push'},
    {content: R.contentSummary(null, base, base), intent: {status: 'no_registered_intent'}});
  const previous = installed.repository_release;
  previous.phase = 'pending_terminal';
  previous.closure = {run_id: '125', run_attempt: 1, job: 'release-slot', terminal_step: R.TERMINAL_STEP,
    binding: {...marker, pr: 6, head_sha: '9'.repeat(40)}, expected_terminal: R.terminalBody('installed', 6),
    gates: require('../tools/release_slot_close').REQUIRED.map(([file], i) => ({
      path: R.PREFIX + file, run_id: String(100 + i), run_attempt: 1, head_sha: base, conclusion: 'success'}))};
  const coreRef = {commit: '1'.repeat(40), blob: '2'.repeat(40), record_digest: R.digest(installed)};
  const pin = {...expected, operation, run_id: '456', core: coreRef};
  const read = async url => {
    const file = new URL(url, 'https://test.invalid').searchParams.get('asset');
    assert.equal(url, '/manager3/assets/release.php?asset=' + file + '&release=' + version);
    return {status: 200, redirected: false,
      contentType: file.endsWith('.css') ? 'text/css; charset=utf-8' : 'application/javascript',
      bytes: fs.readFileSync(path.join(output, version, file))};
  };
  const observe = async () => ({...snapshot, active: activated, location: {...coreRef, record: installed}});
  const prove = (proof = activated, current = observe, readFile = read) =>
    collectInterfaceProof(app, output, pin, proof, current, readFile);
  const other = {...activated, operation: sha256('operation')};
  await assert.rejects(collectInterfaceProof(app, output, {...pin, operation: other.operation},
    other, async () => ({...await observe(), active: other}), read), /invalid_switch_pin/);
  const proof = await prove();
  await interfaceClosure(app, output, pin, activated, read, transfer, twin);
  assert.equal(proof.application_sha, base);
  assert.equal(proof.repository_sha, main);
  assert.equal(proof.baseline_eligible, false);
  assert.equal(proof.kind, 'manager3_interface');
  assert.equal(proof.core.record_digest, R.digest(installed));
  assert.deepEqual(proof.assets, R.clone(activated.assets));
  assert.throws(() => R.validateRelease({...receipt, repository_release: proof}));
  for (const delta of [{action: 'restore'}, {application_sha: main}, {repository_sha: base},
      {operation: sha256('another')}, {version: version + '1'}, {source: sibling}, {assets: {}},
      {assets: {...activated.assets, 'reader.js': sha256('other')}}, {migration: 'success'}]) {
    await assert.rejects(prove({...activated, ...delta}), /switch/);
  }
  for (const file of Object.keys(activated.assets)) {
    await assert.rejects(prove(activated, observe, async url => url.includes('asset=' + file + '&') ?
      {status: 200, redirected: false, bytes: Buffer.from('old version')} : read(url)), /readback/);
  }
  await assert.rejects(prove(activated, observe, async url => ({...await read(url), redirected: true})), /readback/);
  await assert.rejects(prove(activated, observe, async url => ({...await read(url), contentType: 'text/html'})), /readback/);
  let activeReads = 0;
  await assert.rejects(prove(activated, async () => {
    const current = await observe();
    if (++activeReads === 2) current.active = {...activated, action: 'restore'};
    return current;
  }), /inactive_switch/);
  assert.equal(activeReads, 2);
  let observations = 0;
  await assert.rejects(prove(activated, async () => {
    const live = await observe();
    if (++observations === 2) live.location.blob = '3'.repeat(40);
    return live;
  }), /CORE/);
  assert.equal(observations, 2);
}

async function checkLastBinding(f, answer, resolve) {
  const body = f.pr.body;
  for (const [mutate, reason] of [
    [() => { f.pr.body += '\n<!-- release-slot-close:v2 {} -->'; }, /ambiguous Manager3 publisher binding/],
    [() => { f.pr.body = body.replace('"owner_id":', '"owner_id":1,"owner_id":'); }, /ambiguous Manager3 publisher binding/],
    [() => {
      f.hook = ({path}) => path.endsWith('/pulls?per_page=100') ? [f.pr, {...f.pr, number: 57}] : undefined;
    }, /ambiguous_pull/],
  ]) {
    let calls = 0;
    await assert.rejects(resolve(async challenge => {
      if (++calls === 3) mutate();
      return answer(challenge);
    }), reason);
    assert.equal(calls, 3);
    f.pr.body = body;
    f.hook = null;
  }
}

// Build the synthetic Jobs response from the checked-in Deploy step names.
// Only the UI receipt, collection and binding steps are prospective.
function interfaceJobs(f) {
  const R=require('../tools/deployment_release');
  const yaml=fs.readFileSync(path.join(root, R.DEPLOY),'utf8');
  const native=key=>yaml.split('\n  '+key+':\n')[1].split(/\n  [a-z-]+:/)[0]
    .split('\n').filter(line=>line.startsWith('      - name: ')).map(line=>line.slice(14));
  const {parent,own,wave}=f.wave;
  parent.repository = parent.head_repository = {...repo, id:12345};
  const at=minute=>new Date(Date.parse(parent.created_at)+minute*60000).toISOString().replace('.000Z','Z');
  for(const row of [...wave,own].filter(r=>r.event==='workflow_run')){
    row.created_at=row.run_started_at=row.updated_at=at(5);
  }
  const jobs=f.jobs.get(parent.id);
  for(const j of jobs){
    const lane=j.name.startsWith('verify / ')?'verify-groups':j.name;
    const minute=lane==='verify-syntax'?0:lane==='deploy'?2:lane==='verify'?3:1;
    j.started_at=at(minute);
    j.completed_at=at(minute+1);
    const names=native(lane);
    const skipped=new Set();
    if(lane==='deploy'){
      names.slice(6,-1).forEach(name=>skipped.add(name));
      names.splice(6,0,'Activate the exact Manager3 interface','Upload the Manager3 switch receipt',
        'Confirm the uploaded Manager3 switch receipt','Bind the Manager3 switch receipt — ');
    }
    if(lane==='verify'){
      names[names.findIndex(n=>n.startsWith(R.PENDING_BINDING_STEP))]=R.PENDING_BINDING_STEP;
      names.slice(1,-1).forEach(name=>skipped.add(name));
      names.splice(-1,0,'Collect the Manager3 interface proof','Bind the Manager3 interface proof — ');
    }
    names.push('Post '+names.find(name=>name.startsWith('Checkout exact ')),'Complete job');
    names.unshift('Set up job');
    j.steps=names.map((name,i)=>({name,number:i+1,started_at:at(minute+i/60),
      completed_at:at(minute+(skipped.has(name)?i:i+1)/60),
      status:'completed',conclusion:skipped.has(name)?'skipped':'success'}));
  }
  return {jobs,deploy:jobs.find(j=>j.name==='deploy'),verify:jobs.find(j=>j.name==='verify')};
}

function proofBinding(verify) {
  return verify.steps.find(s=>s.name.startsWith('Bind the Manager3 interface proof — '));
}

// The adapter transports a challenge and decodes the publisher's reply.
// It cannot turn a saved response into the answer to a new challenge.
const liveRead = read => async challenge => require('../tools/deployment_release').parseJson(await read(challenge));

function uploadArchive(member,wire) {
  // Fixed metadata keeps the streaming DEFLATE archive reproducible.
  return execFileSync('python3',['-B','-c',`
import sys, zipfile
entry = zipfile.ZipInfo(sys.argv[1])
entry.compress_type = zipfile.ZIP_DEFLATED
with zipfile.ZipFile(sys.stdout.buffer, 'w') as z:
    z.writestr(entry, sys.stdin.buffer.read())
`,member],{input:wire});
}

function activeDeployJob(f,jobs,deploy,verify,name) {
  const R=require('../tools/deployment_release'), {parent}=f.wave;
  const job=R.clone(deploy);
  Object.assign(job,{status:'in_progress',conclusion:null,completed_at:null});
  const current=job.steps.find(s=>s.name===name);
  Object.assign(current,{status:'in_progress',conclusion:null,completed_at:null});
  for(const s of job.steps.filter(s=>s.number>current.number))
    Object.assign(s,{status:'pending',conclusion:null,started_at:null,completed_at:null});
  f.jobs.set(parent.id,[...jobs.filter(j=>j!==verify && j!==deploy),job]);
  return job;
}

async function produceEvidence(f, inputs, answer, pin, activation) {
  const R=require('../tools/deployment_release');
  const T=require('../tools/manager3_ui_proof');
  const {storedZip}=require('./run_deployment_release_regression');
  const {parent,wave,own}=f.wave;
  const {jobs,deploy,verify}=interfaceJobs(f);
  const later=[...wave,own].filter(r=>r.event==='workflow_run');
  for(const r of later) f.runs.delete(r.id);
  const before=f.calls.length;
  const finish=verify.completed_at;
  parent.status=verify.status='in_progress';
  parent.conclusion=verify.conclusion=verify.completed_at=null;
  const collect=verify.steps.find(s=>s.name==='Collect the Manager3 interface proof'),binding=proofBinding(verify);
  Object.assign(collect,{status:'in_progress',conclusion:null,completed_at:null});
  for(const s of verify.steps.slice(verify.steps.indexOf(binding)))Object.assign(s,{status:'pending',conclusion:null,started_at:null,completed_at:null});
  const env={...f.wave.env,GITHUB_EVENT_NAME:'push',GITHUB_RUN_ID:String(parent.id),GITHUB_JOB:'verify',
    GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+R.DEPLOY+'@refs/heads/main'};
  const event={repository:repo,ref:'refs/heads/main',before:pin.base,after:pin.merge,forced:false};
  const options={api:f.api,env,event,...inputs};
  const prepare=(changes={})=>R.prepareManager3Evidence({...options,...changes,
    observe:liveRead(changes.observe || inputs.observe)});
  const switchStep=deploy.steps.find(s=>s.name.startsWith('Bind the Manager3 switch'));
  await assert.rejects(prepare(),/publication_artifact_missing/,'verify requires a native receipt');
  const upload=deploy.steps.find(s=>s.name===T.upload);
  // Exercise the upload path while deploy is active, before verify starts.
  const context={api:f.api,env:{...env,GITHUB_JOB:'deploy'},event};
  const activeAt=name=>activeDeployJob(f,jobs,deploy,verify,name);
  activeAt(T.activationStep);
  const packet=await T.prepareTransfer(context,pin,activation);
  assert.equal(packet.job_id,deploy.id);
  const archive=uploadArchive(T.member,R.wire(packet));
  const sha=bytes=>crypto.createHash('sha256').update(bytes).digest('hex');
  const origin={id:parent.id,repository_id:parent.repository.id,head_repository_id:parent.head_repository.id,
    head_branch:'main',head_sha:parent.head_sha};
  const meta={id:8700,name:T.artifactName(parent.id),expired:false,size_in_bytes:archive.length,
    digest:'sha256:'+sha(archive),created_at:upload.started_at,workflow_run:origin};
  f.artifacts.set(parent.id,[meta]);
  f.archives.set(meta.id,archive);
  // Only the two string outputs of the synthetic upload reach the next step.
  const outputs={'artifact-id':String(meta.id),'artifact-digest':sha(archive)};
  const confirm=(extra={})=>T.confirmTransfer(context,packet,{...outputs,...extra});
  await assert.rejects(confirm(),/interface_transfer_step/,'upload not yet reached');
  const running=activeAt(T.confirm);
  const uploaded=running.steps.find(s=>s.name===T.upload);
  uploaded.conclusion='failure';
  await assert.rejects(confirm(),/interface_upload_unconfirmed/);
  uploaded.conclusion='success';
  await assert.rejects(confirm({'artifact-id':'123'}),/interface_upload_mismatch/);
  await assert.rejects(confirm({'artifact-digest':'0'.repeat(64)}),/interface_upload_mismatch/);
  await assert.rejects(T.confirmTransfer(context,{...packet,job_id:123},outputs),/interface_upload_mismatch/);
  const boundDigest=await confirm();
  assert.match(boundDigest,/^[a-f0-9]{64}$/);
  const receipt=switchStep.name+boundDigest;
  switchStep.name=receipt;
  f.jobs.set(parent.id,jobs);
  await assert.rejects(prepare({activation}),/interface_transfer_inputs/);
  f.archives.set(meta.id,Buffer.alloc(archive.length));
  await assert.rejects(prepare(),/artifact_digest_mismatch/);
  const alternate=storedZip(T.member,{...packet,pin:{...pin,pr:57}});
  f.archives.set(meta.id,alternate);
  f.artifacts.set(parent.id,[{...meta,digest:'sha256:'+sha(alternate),size_in_bytes:alternate.length}]);
  await assert.rejects(prepare(),/interface_publication_mismatch/,'different valid ZIP');
  f.archives.set(meta.id,archive);
  f.artifacts.set(parent.id,[{...meta,workflow_run:{...origin,head_repository_id:12346}}]);
  await assert.rejects(prepare(),/interface_artifact_origin/);
  f.artifacts.set(parent.id,[{...meta,created_at:deploy.started_at}]);
  await assert.rejects(prepare(),/interface_transfer_job/);
  f.artifacts.set(parent.id,[meta,{...meta,id:meta.id+1}]);
  await assert.rejects(prepare(),/publication_artifact_missing/);
  f.artifacts.set(parent.id,[meta]);
  let savedAnswer;
  const challenges=[];
  await assert.rejects(prepare({observe:async challenge=>{
    challenges.push(challenge);
    return savedAnswer ||= answer(challenge);
  }}),/interface_admission_revoked/,'cached before adapter');
  assert.equal(challenges.length,2);
  assert.notEqual(challenges[0],challenges[1]);
  await assert.rejects(prepare({observe:async challenge=>answer(challenge,{pin_digest:R.digest({...pin,pr:57})})}),
    /interface_admission_revoked/,'superseded acquisition');
  switchStep.name+='x';
  await assert.rejects(prepare(),/interface_publication_mismatch/);
  switchStep.name=receipt;
  await assert.rejects(prepare({event:{...event,forced:true}}),/interface_producer_context/);
  await assert.rejects(prepare({env:{...env,GITHUB_JOB:'deploy'}}),/interface_producer_context/);
  binding.status='in_progress';
  await assert.rejects(prepare(),/interface_producer_inactive/);
  binding.status='pending';
  const application=jobs.find(j=>j.name==='verify / application');
  const group=application.steps.find(s=>s.name==='Run every required group in this lane');
  group.conclusion='skipped';
  await assert.rejects(prepare(),/noop_resolution_unconfirmed/);
  group.conclusion='success';
  // Keep timestamps monotonic. Only the ordered names expose this substitution.
  for(const name of ['Complete job','Post Checkout exact verification SHA','Set up job']){
    const meta=application.steps.find(s=>s.name===name);
    [group.name,meta.name]=[meta.name,group.name];
    await assert.rejects(prepare(),/interface_step_order/,'misplaced '+name);
    [group.name,meta.name]=[meta.name,group.name];
  }
  const skipped=deploy.steps.find(s=>s.name==='Sync canonical production checkout');
  const stamp=skipped.completed_at;
  skipped.completed_at=deploy.completed_at;
  await assert.rejects(prepare(),/interface_step_order/,'overlapping skipped step');
  skipped.completed_at=stamp;
  const switchAction=deploy.steps.find(s=>s.name==='Activate the exact Manager3 interface');
  [switchAction.number,switchStep.number]=[switchStep.number,switchAction.number];
  await assert.rejects(prepare(),/interface_step_order/);
  [switchAction.number,switchStep.number]=[switchStep.number,switchAction.number];
  f.runs.set(own.id,own);
  await assert.rejects(prepare(),/interface_origin/);
  f.runs.delete(own.id);
  const direct=later.filter(row=>row.display_title===own.display_title);
  assert.equal(direct.length,8);
  for(const child of [own,...direct.filter(row=>row!==own)]){
    const early={...child};
    delete early.display_title;
    f.runs.set(early.id,early);
    await assert.rejects(prepare(),/interface_origin/,'early child without title '+early.path);
    early.display_title='deploy-proof:v1:999:1';
    await assert.rejects(prepare(),/interface_origin/,'early child with foreign title '+early.path);
    f.runs.delete(early.id);
  }
  f.runs.set(9124,{...parent,id:9124});
  await assert.rejects(prepare(),/interface_origin/);
  f.runs.delete(9124);
  const start=application.started_at;
  application.started_at=parent.created_at;
  await assert.rejects(prepare(),/interface_job_order/);
  application.started_at=start;
  const originalId=deploy.id;
  await assert.rejects(prepare({observe:async challenge=>{deploy.id=81234;return answer(challenge);}}),/interface_transfer_job/);
  deploy.id=originalId;
  for(const key of ['admitted','price_clear']){
    let reads=0;
    await assert.rejects(prepare({observe:async challenge=>answer(challenge,{[key]:++reads<3})}),/admission_revoked/);
    assert.equal(reads,3);
  }
  const originalHead=f.head;
  let calls=0;
  await assert.rejects(prepare({observe:async challenge=>{
    if(++calls===3)f.putRecord(f.record,originalHead);
    return answer(challenge);
  }}),/interface_CORE_changed/);
  f.head=originalHead;
  await checkLastBinding(f,answer,observe=>prepare({observe}));
  const missingPath={...own};
  delete missingPath.path;
  delete missingPath.display_title;
  f.runs.set(own.id,missingPath);
  await assert.rejects(prepare(),/interface_origin/);
  f.runs.delete(own.id);
  const monitor=direct.find(row=>row.path.endsWith('modeled-conversion-monitor.yml'));
  const independent=[
    {...monitor,id:9201,event:'schedule',display_title:'Independent monitor'},
    {...monitor,id:9202,path:R.PREFIX+'release-ci-observer.yml',display_title:'Release CI completion observer'},
    {...monitor,id:9203,path:R.PREFIX+'modeled-pipeline-monitor-activation.yml',display_title:'monitor-proof:v1:9201:1'},
  ];
  for(const row of independent)f.runs.set(row.id,row);
  const result=await prepare();
  for(const row of independent)f.runs.delete(row.id);
  console.log(JSON.stringify({synthetic:true,artifact:meta.name,...result.interface.transfer,
    uploadConfirmed:true,staleReplyRejected:true}));
  assert.equal(result.ready,false);
  assert.equal(result.perform_actions,false);
  assert.equal(result.baseline_eligible,false);
  assert.equal(result.proof_digest,R.digest(result.interface));
  assert.equal(result.interface.switch_digest,R.digest(activation));
  assert.equal(f.calls.slice(before).every(c=>c.method==='GET'&&!later.some(r=>c.path.includes('/actions/runs/'+r.id))),true);
  console.log(JSON.stringify({synthetic:true,producer:'verify',children:0,writes:0,
    prematurePathsRejected:direct.length,independentRuns:independent.length,
    switch_digest:R.digest(activation),proof_digest:result.proof_digest}));
  binding.name+=result.proof_digest;
  for(const s of verify.steps.slice(verify.steps.indexOf(collect)))Object.assign(s,{status:'completed',conclusion:'success',
    started_at:finish,completed_at:finish});
  verify.completed_at=finish;
  parent.status=verify.status='completed';
  parent.conclusion=verify.conclusion='success';
  parent.updated_at=finish;
  f.wave.event.workflow_run=R.clone(parent);
  for(const r of later)f.runs.set(r.id,r);
  return {jobs,deploy,verify,proof:result.interface};
}

async function interfaceReaders(f, manager3, location, answer, pin, proof, activation) {
  const R = require('../tools/deployment_release');
  const C = require('../tools/release_slot_close');
  const {observe, readAsset} = manager3;
  const {base, merge} = pin;
  const {parent, own} = f.wave;
  const deploy = f.jobs.get(parent.id).find(job => job.name === 'deploy');
  const verify = f.jobs.get(parent.id).find(job => job.name === 'verify');
  // The seven direct readers have to finish BEFORE the closer can collect
  // its gates. No terminal for this merge, activation, or sibling is needed.
  const readers = f.wave.wave.filter(r => r.event === 'workflow_run' && !r.path.endsWith(C.ACTIVATION.file));
  assert.equal(readers.length, 7);
  const later = [...f.wave.wave.filter(r => r.event === 'workflow_run'), own];
  const laterJobs = new Map(later.map(row => [row.id, f.jobs.get(row.id)]));
  for (const row of later) {
    f.runs.delete(row.id);
    f.jobs.delete(row.id);
  }
  const early = (row, overrides = {}, env = {}) => R.resolveConsumer({api: f.api, event: f.wave.event,
    env: {...f.wave.env, GITHUB_RUN_ID: String(row.id), GITHUB_JOB: laterJobs.get(row.id)[0].name,
      GITHUB_WORKFLOW_REF: R.REPOSITORY + '/' + row.path + '@refs/heads/main', ...env},
    manager3Preview: manager3, ...overrides});
  const expectedRead = {repository_sha: merge, application_sha: base, kind: 'manager3_interface',
    perform_actions: false, ready: true, baseline_eligible: false, interface_version: pin.version,
    phase: 'pending_closure'};
  for (const row of readers) {
    const child = {...row, status: 'in_progress', conclusion: null};
    f.runs.set(row.id, child);
    const from = f.calls.length;
    assert.deepEqual(await early(child), expectedRead);
    assert.equal(f.calls.slice(from).some(x => later.some(r =>
      x.path.includes('/actions/runs/' + r.id + '/attempts/'))), false);
    f.runs.delete(row.id);
  }
  const live = {...readers[0], status: 'in_progress', conclusion: null};
  f.runs.set(live.id, live);
  const preview = changes => early(live, {manager3Preview: {...manager3, ...changes,
    observe:changes.observe ? liveRead(changes.observe) : observe}});
  const created=live.created_at;
  live.created_at=verify.started_at;
  await assert.rejects(early(live), /interface_job_order/);
  live.created_at=created;
  const originalId=deploy.id;
  await assert.rejects(preview({observe:async challenge=>{deploy.id=123456;return answer(challenge);}}),/interface_transfer_job/);
  deploy.id=originalId;
  await assert.rejects(early(live, {manager3Preview: null}), /superseded_deployment_result/);
  await assert.rejects(early(live, {}, {GITHUB_JOB: 'release-slot'}), /interface_consumer/);
  f.runs.set(own.id, own);
  await assert.rejects(early(own), /interface_consumer/);
  f.runs.delete(own.id);
  await assert.rejects(preview({proof: {...proof, run_id: '1200'}}), /interface_transfer_inputs/);
  const [meta]=f.artifacts.get(parent.id);
  meta.expired=true;
  await assert.rejects(early(live),/untrusted_artifact/);
  meta.expired=false;
  await assert.rejects(preview({observe: async challenge => answer(challenge, { price_clear: false})}), /admission_revoked/);
  await assert.rejects(preview({observe: async challenge => answer(challenge, { active: {...activation, version: 'old'}})}), /inactive_switch/);
  await assert.rejects(preview({readAsset: async url => ({...await readAsset(url), bytes: Buffer.from('stale')})}), /readback/);
  let calls = 0;
  await assert.rejects(preview({observe: async challenge => answer(challenge, { admitted: ++calls < 3})}), /admission_revoked/);
  assert.equal(calls, 3);
  const oldTerminal = f.jobs.get(2000).find(j => j.name === 'release-slot').steps.at(-1);
  oldTerminal.conclusion = 'failure';
  await assert.rejects(early(live), /terminal_step_unconfirmed/);
  oldTerminal.conclusion = 'success';
  f.hook = ({path}) => path.includes('/contents/ops_status.json') ? {sha: merge} : undefined;
  await assert.rejects(early(live), /diagnostics_unconfirmed/);
  f.hook = null;
  deploy.steps.find(s=>s.name==='Sync canonical production checkout').conclusion = 'success';
  await assert.rejects(early(live), /operation_executed/);
  deploy.steps.find(s=>s.name==='Sync canonical production checkout').conclusion = 'skipped';
  f.runs.set(4100, {...parent, id: 4100});
  await assert.rejects(early(live), /interface_origin/);
  f.runs.delete(4100);
  f.runs.set(4100, {...live, id: 4100});
  await assert.rejects(early(live), /interface_origin/);
  f.runs.delete(4100);
  parent.run_attempt = 2;
  await assert.rejects(early(live), /untrusted_run/);
  parent.run_attempt = 1;
  await assert.rejects(early(live, {manager3Observation: observe}), /interface_consumer/);
  await assert.rejects(early(live, {event: {...f.wave.event, workflow_run: {...parent, event: 'workflow_dispatch'}}}),
    /interface_origin/);
  const message = parent.head_commit.message;
  parent.head_commit.message = C.ACTIVATION.marker;
  await assert.rejects(early(live, {event: {...f.wave.event, workflow_run: parent}}), /interface_origin/);
  parent.head_commit.message = message;
  const beforeMerge = f.pr.merged_at;
  f.pr.merged_at = '2026-11-07T06:00:00Z';
  await assert.rejects(early(live), /interface_binding_changed/);
  f.pr.merged_at = beforeMerge;
  await assert.rejects(preview({observe: async challenge => answer(challenge, { installed: merge})}), /admission_revoked/);
  await checkLastBinding(f, answer, observe => preview({observe}));
  const prior = f.head;
  calls = 0;
  await assert.rejects(preview({observe: async challenge => {
    if (++calls === 3) f.putRecord(location.record, prior);
    return answer(challenge);
  }}), /deployment_result_changed/);
  f.head = prior;
  const proofStep = proofBinding(verify).name;
  await assert.rejects(preview({observe: async challenge => {
    proofBinding(verify).name = proofStep + 'changed';
    return answer(challenge);
  }}), /interface_publication_mismatch/);
  proofBinding(verify).name = proofStep;
  const active = f.comment;
  f.comment = {...active, body: 'PR56: установлено, выпуск свободен'};
  await assert.rejects(early(live), /publisher|record|released/);
  f.comment = active;
  for (const row of later) {
    f.runs.set(row.id, row);
    f.jobs.set(row.id, laterJobs.get(row.id));
  }
  assert.deepEqual(await R.readRecord(f.api), location);
  console.log(JSON.stringify({synthetic: true, readers: readers.length, ...expectedRead}));
}

async function interfaceClosure(repository, output, expected, activation, readAsset, build, twin) {
  const R = require('../tools/deployment_release');
  const C = require('../tools/release_slot_close');
  const {fixture, installNoopJobs} = require('./run_deployment_release_regression');
  const {base, merge, source} = expected;
  // Close a real synthetic full release first. Its authenticated diagnostics
  // and successful Jobs remain the only evidence for APP.
  const f = fixture(base);
  const prepared = await C.closeRelease({...f.options(), prepare: true});
  f.bindTerminal(prepared.record_digest);
  assert.equal(await C.closeRelease(f.options()), 'released');
  f.complete();
  const location = await R.readRecord(f.api);
  const {commit, blob, record_digest} = location;
  const {parent, own} = f.start(merge, 3100, 3200, 56);
  installNoopJobs(f);
  const publisher = {comment_id: f.comment.id, owner_id: f.comment.user.id, updated_at: f.comment.updated_at};
  f.pr.head.sha = source;
  f.pr.body = '<!-- release-slot-close:v1 ' + JSON.stringify({...publisher, head_sha: source}) + ' -->';
  f.pr.merged_at = parent.created_at;
  const pin = {...expected, ...publisher, pr: f.pr.number, run_id: String(parent.id), core: {commit, blob, record_digest}};
  // Synthetic publisher owns the independent acquisition and live decision.
  // Bind the challenge here, before serialization or any transport/cache.
  const acquired=R.clone(pin);
  const answer=(challenge,delta={})=>{
    assert.match(challenge,/^[a-f0-9]{64}$/);
    return R.wire({challenge,admitted:true,price_clear:true,active:activation,installed:base,
      operation:acquired.operation,run_id:acquired.run_id,pin_digest:R.digest(acquired),...delta});
  };
  const {jobs,deploy,verify,proof}=await produceEvidence(f,
    {repository,output,observe:answer,readAsset},answer,pin,activation);
  const slot = f.jobs.get(own.id).find(j => j.name === 'release-slot');
  slot.steps = [R.TERMINAL_BINDING_STEP, R.TERMINAL_STEP].map((name, i) =>
    ({name, number: i + 1, status: 'pending', conclusion: null}));
  const start = f.calls.length;
  let reads = 0;
  const observe = async challenge => { reads++; return answer(challenge); };
  const manager3 = {repository, output, observe:liveRead(observe), readAsset};
  const check = (change = {}, options = {}) => C.closeRelease({...f.options(), prepare: true,
    manager3: {...manager3, ...change, observe:liveRead(change.observe || observe)}, ...options});
  await restorePreview(f,repository,output,pin,proof,deploy,verify,build,twin);
  const end=deploy.completed_at;
  deploy.completed_at = verify.completed_at;
  await assert.rejects(check(), /interface_job_order/, 'verify started before deploy completed');
  deploy.completed_at=end;
  await interfaceReaders(f, manager3, location, answer, pin, proof, activation);
  reads = 0;
  const result = await check();
  assert.equal(result.kind, 'manager3_interface');
  assert.equal(result.repository_sha, merge);
  assert.equal(result.application_sha, base);
  assert.deepEqual(result.installation, R.installationReceipt(location.record));
  assert.deepEqual(result.interface, proof);
  assert.equal(result.gates.length, C.REQUIRED.length);
  assert.equal(result.binding.head_sha, source);
  assert.equal(result.ready, false);
  assert.equal(result.perform_actions, false);
  assert.equal(result.baseline_eligible, false);
  assert.equal(result.phase, 'pending_closure');
  assert.equal(reads, 3);
  assert.throws(() => R.validateRelease({...result.installation, repository_release: result}));
  assert.throws(() => R.terminalBody(result.kind, 56));
  await assert.rejects(check({}, {prepare: false}), /interface_preview_only/);
  await assert.rejects(check({}, {env: {...f.wave.env, PREPARED_RECORD_DIGEST: R.digest(result)}}), /interface_preview_only/);
  await assert.rejects(check({proof: {...proof, switch_digest: 'a'.repeat(64)}}), /interface_transfer_inputs/);
  await assert.rejects(check({activation: {...activation, action: 'restore'}}), /interface_transfer_inputs/);
  await assert.rejects(check({pin: {...pin, run_id: '999'}}), /interface_transfer_inputs/);
  await assert.rejects(check({readAsset: async url => ({...await readAsset(url), bytes: Buffer.from('x')})}), /readback/);
  for (const [delta, error] of [[{active: null}, /inactive_switch/], [{admitted: false}, /admission/],
    [{price_clear: false}, /admission/], [{operation: '0'.repeat(64)}, /admission/]]) {
    let count = 0;
    await assert.rejects(check({observe: async challenge => answer(challenge, ++count === 1 ? {} : delta)}), error);
    assert.equal(count, 2);
  }
  let last = 0;
  await assert.rejects(check({observe: async challenge => answer(challenge, {admitted: ++last < 3})}), /interface_admission_revoked/);
  assert.equal(last, 3);
  await checkLastBinding(f, answer, observe => check({observe}));
  const oldProof = f.jobs.get(2000).find(j => j.name === 'release-slot').steps.at(-1);
  oldProof.conclusion = 'failure';
  await assert.rejects(check(), /terminal_step_unconfirmed/);
  oldProof.conclusion = 'success';
  deploy.steps.find(s=>s.name==='Sync canonical production checkout').conclusion = 'success';
  await assert.rejects(check(), /operation_executed/);
  deploy.steps.find(s=>s.name==='Sync canonical production checkout').conclusion = 'skipped';
  for (const step of slot.steps) {
    const name = step.name;
    step.name += 'unexpected suffix';
    await assert.rejects(check(), /interface_terminal/, 'altered pending step ' + name);
    step.name = name;
  }
  const pending = slot.steps.pop();
  await assert.rejects(check(), /interface_terminal/);
  slot.steps.push({...pending, status: 'completed', conclusion: 'failure'});
  await assert.rejects(check(), /interface_terminal/);
  slot.steps[1] = pending;
  const originalId=verify.id;
  await assert.rejects(check({observe:async challenge=>{verify.id=123456;return answer(challenge);}}),/interface_jobs_changed/);
  verify.id=originalId;
  const originalBinding = proofBinding(verify).name;
  const forged = {...proof, application_sha: merge};
  proofBinding(verify).name = 'Bind the Manager3 interface proof — ' + R.digest(forged);
  await assert.rejects(check(), /interface_publication_mismatch/);
  proofBinding(verify).name = originalBinding;
  const originalHead = f.head;
  for (const changedAt of [2, 3]) {
    let observations = 0;
    await assert.rejects(check({observe: async challenge => {
      if (++observations === changedAt) f.putRecord(location.record, originalHead);
      return answer(challenge);
    }}), /interface_CORE_changed/, 'CORE changed at observation ' + changedAt);
    assert.equal(observations, changedAt);
    f.head = originalHead;
  }
  const consumer = f.wave.wave.find(r => r.path.endsWith('live-session-diagnostics.yml'));
  const operation = f.jobs.get(consumer.id)[0].steps[1];
  operation.conclusion = 'success';
  await assert.rejects(check(), /operation_executed/);
  operation.conclusion = 'skipped';
  const competing = {...parent, event: 'workflow_dispatch', id: 4100};
  f.runs.set(competing.id, competing);
  await assert.rejects(check(), /ambiguous_run/);
  f.runs.delete(competing.id);
  const tls = f.wave.wave.find(r => r.path.endsWith('max-tls-preflight.yml'));
  tls.conclusion = 'failure';
  await assert.rejects(check(), /required_gate_failed/);
  tls.conclusion = 'success';
  const original = f.comment;
  await assert.rejects(check({observe: async challenge => {
    f.comment = {...original, body: 'PR56: установлено, выпуск свободен'};
    return answer(challenge);
  }}), /publisher|record|released/);
  await assert.rejects(check(), /released/);
  f.comment = original;
  assert.deepEqual(await check(), result);
  assert.equal(f.calls.slice(start).every(c => c.method === 'GET'), true);
  assert.deepEqual(await R.readRecord(f.api), location);
  console.log(JSON.stringify({synthetic: true, kind: result.kind, gates: result.gates.length,
    installation: result.installation.run_id, interface: result.interface.run_id, writes: 0}));

  // Stand-in for the serialized writer. Never add a Manager3 write path to
  // the production publisher. Exercise its actual public JSON serialization.
  const mismatched = R.clone(result);
  mismatched.gates[1].head_sha = base;
  assert.throws(() => C.interfaceTerminalRecord(mismatched), /invalid_interface_proposal/);
  const proposed = C.interfaceTerminalRecord(result);
  assert.deepEqual(R.installationReceipt(proposed), result.installation);
  assert.throws(() => R.validateRelease(proposed));
  await assert.rejects(C.publishDiagnostics(f.api, proposed, location), /invalid_repository_release/);
  const tree = f.trees.get(f.commits.get(originalHead).tree.sha);
  const edit = C.diagnosticsTree(tree, proposed).find(row => row.path === R.RECORD_PATH);
  let fixturePublications = 0;
  const publish = () => {
    fixturePublications++;
    f.putRecord(R.parseJson(Buffer.from(edit.content)), originalHead);
    throw new Error('lost synthetic write response');
  };
  assert.throws(publish, /lost synthetic write response/);
  const saved = await R.readRecord(f.api);
  const published = saved.commit;
  assert.notEqual(published, originalHead);
  assert.deepEqual(R.clone(saved.record), proposed);
  assert.equal(saved.record.repository_release.phase, 'pending_terminal');
  await assert.rejects(check(), /interface_binding_changed/);
  assert.equal(f.head, published);
  slot.steps = [];
  f.bindTerminal(saved.record_digest);
  slot.steps[0].name += '@' + published;
  const workflow = R.PREFIX + 'modeled-conversion-monitor.yml';
  const run = {...parent, id: 5000, event: 'schedule', path: workflow, status: 'in_progress', conclusion: null};
  f.runs.set(run.id, run);
  const env = {...f.wave.env, GITHUB_RUN_ID: String(run.id), GITHUB_JOB: 'monitor',
    GITHUB_WORKFLOW_REF: R.REPOSITORY + '/' + workflow + '@refs/heads/main', GITHUB_EVENT_NAME: run.event};
  const consume = (manager3Observation = observe, eventName = 'schedule') => {
    run.event = eventName;
    return R.resolveConsumer({api: f.api, env: {...env, GITHUB_EVENT_NAME: eventName},
      event: {repository: repo, schedule: '2-59/5 * * * *'},
      manager3Observation:manager3Observation && liveRead(manager3Observation)});
  };
  await assert.rejects(consume(null), /invalid_repository_release/);
  assert.equal((await consume()).ready, false);
  await assert.rejects(consume(observe, 'workflow_dispatch'), /release_pending/);
  f.complete();
  // Historical readers must be able to validate the publication via Jobs.
  f.artifacts.delete(parent.id);
  f.archives.delete(proof.transfer.artifact_id);
  const accepted = await consume();
  assert.deepEqual(accepted, {repository_sha: merge, application_sha: base, kind: 'manager3_interface',
    perform_actions: false, ready: true, baseline_eligible: false, interface_version: pin.version});
  assert.deepEqual(await consume(observe, 'workflow_dispatch'), accepted);
  // Ordinary diagnostic updates retain exactly the UI blob and its mode.
  // Give each update a distinct public snapshot; putRecord by itself only
  // rewrites the same record and is never evidence of a new snapshot.
  const advance = (n, value = proposed) => {
    const commit = f.putRecord(value, f.head);
    const root = f.trees.get(f.commits.get(commit).tree.sha);
    root.push({path: 'autopilot_snapshot.json', mode: '100644', type: 'blob',
      sha: R.gitBlob(Buffer.from(JSON.stringify({sequence: n})))});
    return {commit, root};
  };
  const first = advance(1);
  assert.deepEqual(await consume(), accepted);
  const secondSnapshot = advance(2);
  assert.deepEqual(await consume(), accepted);
  assert.deepEqual(await consume(observe, 'workflow_dispatch'), accepted);
  const bound = slot.steps[0].name;
  for (const suffix of ['', '@' + secondSnapshot.commit]) {
    slot.steps[0].name = R.TERMINAL_BINDING_STEP + saved.record_digest + suffix;
    await assert.rejects(consume(), /publication_step_unconfirmed/);
  }
  slot.steps[0].name = bound;
  const middleTree = f.commits.get(first.commit).tree.sha;
  f.hook = ({path}) => path.endsWith('/git/trees/' + middleTree)
    ? {sha: middleTree, tree: first.root, truncated: true} : undefined;
  await assert.rejects(consume(), /interface_history_tree/);
  f.hook = null;
  const treeRecord = first.root.find(x => x.path === R.RECORD_PATH);
  treeRecord.mode = '100755';
  await assert.rejects(consume(), /interface_history/);
  treeRecord.mode = '100644';
  first.root.at(-1).path = 'unknown.json';
  await assert.rejects(consume(), /interface_history/);
  first.root.at(-1).path = 'autopilot_snapshot.json';
  const extra = f.commits.get(first.commit).parents;
  extra.push({sha: originalHead});
  await assert.rejects(consume(), /interface_publication_parent/);
  extra.pop();
  advance(1);
  await assert.rejects(consume(), /interface_history/);
  f.head = secondSnapshot.commit;
  for (let n = 3; n <= 8; n++) advance(n);
  assert.deepEqual(await consume(), accepted);
  advance(9);
  await assert.rejects(consume(), /interface_history_limit/);
  console.log(JSON.stringify({synthetic: true, publication: published, acceptedUpdates: [1, 2, 8],
    refusedDepth: 9, originalBlob: saved.blob}));
  f.head = published;
  advance(1, location.record);
  advance(2);
  await assert.rejects(consume(), /interface_history/);
  f.head = published;
  const siblingPublication = f.putRecord(proposed, originalHead);
  assert.notEqual(siblingPublication, published);
  await assert.rejects(consume(), /publication_step_unconfirmed/);
  f.head = published;
  // A second publication of the identical bytes *before* a new reader starts
  // is not the original UI result. No second parent is permitted either.
  f.putRecord(proposed, published);
  await assert.rejects(consume(), /interface_history_repeated_tree/);
  f.head = published;
  const parents = f.commits.get(published).parents;
  parents.push({sha: base});
  await assert.rejects(consume(), /interface_publication_parent/);
  parents.pop();
  const closerJobs = f.jobs.get(own.id);
  const sync = {...slot.steps[0], number: 990, name: 'Sync canonical production checkout'};
  slot.steps.push(sync);
  await assert.rejects(consume(), /interface_terminal/);
  slot.steps.pop();
  const recovery = {...slot, id: 8900, name: 'release-slot-recovery', steps: []};
  closerJobs.push(recovery);
  await assert.rejects(consume(), /interface_terminal/);
  recovery.conclusion = 'skipped';
  assert.deepEqual(await consume(), accepted);
  recovery.steps.push(sync);
  await assert.rejects(consume(), /interface_terminal/);
  closerJobs.pop();
  const config = closerJobs.find(j => j.name === 'configure');
  config.steps.push(sync);
  await assert.rejects(consume(), /interface_terminal/);
  config.steps.pop();
  const boundReceipt=deploy.steps.find(s=>s.name.startsWith('Bind the Manager3 switch'));
  const savedReceipt=boundReceipt.name;
  boundReceipt.name+='x';
  await assert.rejects(consume(),/interface_publication_mismatch/);
  boundReceipt.name=savedReceipt;
  const inventory = jobs.find(j => j.name === 'verify-inventory');
  inventory.steps.push(sync);
  await assert.rejects(consume(), /operation_executed/);
  inventory.steps.pop();
  f.head = originalHead;
  await assert.rejects(consume(), /interface_consumer_record/);
  f.head = published;

  // The old push shortcut must never convert a rehearsal into an APP install.
  const push = {...run, id: 5001, event: 'push', path: R.PREFIX + 'restore-route-cache.yml'};
  f.runs.set(push.id, push);
  const pushOptions = {api: f.api, env: {...env, GITHUB_RUN_ID: String(push.id), GITHUB_EVENT_NAME: 'push',
    GITHUB_WORKFLOW_REF: R.REPOSITORY + '/' + push.path + '@refs/heads/main'},
    event: {repository: repo, ref: 'refs/heads/main', after: merge}};
  assert.equal((await R.resolveConsumer(pushOptions)).kind, 'installed');
  await assert.rejects(R.resolveConsumer({...pushOptions, manager3Observation: observe}), /interface_consumer/);
  await assert.rejects(R.resolveConsumer({...pushOptions, manager3Preview: manager3}), /interface_consumer/);
  await assert.rejects(consume(observe, 'workflow_run'), /interface_consumer/);
  f.runs.delete(push.id);
  await assert.rejects(consume(async challenge => {
    f.putRecord(proposed);
    return answer(challenge);
  }), /deployment_result_changed/);
  f.head = published;
  slot.steps.push({...slot.steps[0], name: slot.steps[0].name + 'other'});
  await assert.rejects(consume(), /interface_terminal_ambiguous/);
  slot.steps.pop();
  await assert.rejects(consume(async challenge => answer(challenge, { active: {...activation, action: 'restore'}})), /inactive_switch/);
  oldProof.conclusion = 'failure';
  await assert.rejects(consume(), /terminal_step_unconfirmed/);
  oldProof.conclusion = 'success';
  proofBinding(verify).name = originalBinding + '1';
  await assert.rejects(consume(), /interface_publication/);
  proofBinding(verify).name = originalBinding;
  slot.steps.at(-1).conclusion = 'failure';
  await assert.rejects(consume(), /terminal_step_unconfirmed/);
  slot.steps.at(-1).conclusion = 'success';
  operation.conclusion = 'success';
  await assert.rejects(consume(), /operation_executed/);
  operation.conclusion = 'skipped';
  for (const change of [
    row => { row.run_id = String(parent.id); },
    row => { row.repository_release.application_sha = merge; },
    row => { row.repository_release.baseline_eligible = true; },
    row => { row.repository_release.closure.gates.pop(); },
    row => { row.repository_release.interface.assets['reader.js'] = '0'.repeat(64); }
  ]) {
    const bad = R.clone(proposed);
    change(bad);
    f.putRecord(bad, published);
    await assert.rejects(consume());
    f.head = published;
  }
  f.putRecord(proposed);
  await assert.rejects(consume(), /unpublished_diagnostics_proof/);
  f.head = published;
  assert.deepEqual(await consume(), accepted);
  assert.equal(f.calls.slice(start).every(c => c.method === 'GET'), true);
  assert.deepEqual(f.comment, original);
  assert.equal(fixturePublications, 1);
  console.log(JSON.stringify({synthetic: true, phase: 'pending_terminal', fixturePublications,
    publisherWrites: 0, recordDigest: saved.record_digest, ...accepted}));
}

// Exercise the existing closer with a separately signed restore in the same
// single artifact slot. Replay deploy and verify before the existing closer.
async function restorePreview(f, repository, output, original, proof, deploy, verify, build, twin) {
  const R=require('../tools/deployment_release'), C=require('../tools/release_slot_close');
  const T=require('../tools/manager3_ui_proof');
  const {transfer,...installed}=proof;
  const {base,source,version,merge,run_id,pr,comment_id,owner_id,updated_at}=original;
  const sha=b=>crypto.createHash('sha256').update(b).digest('hex');
  const operation=sha(merge+'/restore'), writer_sha256=sha('original'), pin={...original,operation};
  const {privateKey,publicKey}=crypto.generateKeyPairSync('ed25519');
  const {confirmation,bodies}=JSON.parse(execFileSync('python3',['-B','-c',`
from pathlib import Path
from base64 import b64encode
import sys,json
sys.path.insert(0,sys.argv[1])
from manager3_ui_switch_result import prepare_observer
p=json.loads(sys.argv[2])
o=prepare_observer(Path.cwd(),p['merge'],{k:p[k] for k in ('base','source','version')},'restore',p['operation'])
print(json.dumps(dict(confirmation=o.result(dict(o.bodies)),bodies={k:b64encode(b).decode() for k,b in o.bodies})))
`,path.join(root,'tools'),JSON.stringify(pin)],{cwd:repository}));
  const grant={action:'restore',operation,repository_sha:merge,package:{base,source,version},
    publisher:{pr,comment_id,owner_id,updated_at},run_id,run_attempt:1,admitted:true,price_clear:true,writer_sha256};
  const digests={pin_digest:R.digest(pin),origin_digest:R.digest(installed),grant_digest:R.digest(grant),
    switch_digest:R.digest(confirmation)};
  const sign=(challenge,stage,previous_digest)=>crypto.sign(null,Buffer.from(R.wire({
    schema:'anytour.manager3-restore-admission.v1',repository:R.REPOSITORY,
    challenge,stage,previous_digest,...digests})),privateKey).toString('hex');
  const [meta]=f.artifacts.get(deploy.run_id), previous=f.archives.get(meta.id);
  const ds=deploy.steps.find(s=>s.name.startsWith('Bind the Manager3 switch receipt'));
  const originalSteps=verify.steps;
  verify.steps=R.clone(originalSteps);
  const vs=proofBinding(verify), names=[ds.name,vs.name];
  const requestPrefix='Bind Manager3 restore request - ',signaturePrefix='Bind Manager3 restore signature - ';
  const ss={...vs,name:signaturePrefix,started_at:vs.completed_at};
  verify.steps.splice(verify.steps.indexOf(vs)+1,0,ss);
  verify.steps.forEach((s,i)=>s.number=i+1);
  vs.name=requestPrefix;
  function install(row){
    const archive=uploadArchive(T.member,R.wire(row));
    f.archives.set(meta.id,archive);
    f.artifacts.set(deploy.run_id,[{...meta,size_in_bytes:archive.length,digest:'sha256:'+sha(archive)}]);
    const bound={...row.proof,transfer:{...transfer,zip_sha256:sha(archive)}};
    ds.name=names[0].slice(0,-64)+T.receiptBinding(bound,deploy);
  }

  const readAsset=async url=>{
    const name=new URL(url,'https://test.invalid').searchParams.get('asset');
    assert.equal(url,'/manager3/assets/release.php?asset='+name+'&release=bundled&sha='+confirmation.assets[name]);
    return {status:200,redirected:false,contentType:name.endsWith('.js')?'application/javascript':'text/css',
      bytes:Buffer.from(bodies[name],'base64')};
  };
  const observe=async (challenge,stage,previous_digest)=>({challenge,pin_digest:digests.pin_digest,confirmation,
    admission:grant,signature:sign(challenge,stage,previous_digest)});
  const restore={pin,writer_sha256,authority:publicKey};
  const started=f.calls.length;
  const {parent,wave,own}=f.wave, jobs=f.jobs.get(parent.id);
  const later=[...wave,own].filter(r=>r.event==='workflow_run');
  for(const r of later)f.runs.delete(r.id);
  Object.assign(parent,{status:'in_progress',conclusion:null});
  f.artifacts.delete(parent.id);
  f.archives.delete(meta.id);
  const env={...f.wave.env,PATH:process.env.PATH,GITHUB_EVENT_NAME:'push',GITHUB_RUN_ID:run_id,GITHUB_JOB:'deploy',
    GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+R.DEPLOY+'@refs/heads/main'};
  const event={repository:repo,ref:'refs/heads/main',before:base,after:merge,forced:false};
  const context={api:f.api,env,event,restoreAuthority:publicKey};
  const trusted={pin,writer_sha256};
  const runner=repository+'-runner', cwd=process.cwd();
  fs.cpSync(repository,runner,{recursive:true});
  execFileSync('git',['checkout','-q','--detach',merge],{cwd:runner});
  ds.name=names[0].slice(0,-64);
  activeDeployJob(f,jobs,deploy,verify,T.activationStep);
  let packet;
  try {
    process.chdir(runner);
    packet=await T.prepareRestoreTransfer(context,output,trusted,installed,confirmation,observe,readAsset);
  } finally { process.chdir(cwd); }
  const {proof:restored}=packet, {attestations}=restored;
  assert.deepEqual(packet,{schema:'anytour.manager3-restore-transfer.v1',run_attempt:1,job_id:deploy.id,
    proof:{...installed,kind:'manager3_restore',phase:'bundled_verified',operation,
      activation_digest:installed.switch_digest,...digests,
      authority_digest:sha(publicKey.export({format:'der',type:'spki'})),attestations,
      assets:confirmation.assets,perform_actions:false,ready:false}});
  const archive=uploadArchive(T.member,R.wire(packet));
  const digest=sha(archive);
  f.archives.set(meta.id,archive);
  f.artifacts.set(parent.id,[{...meta,size_in_bytes:archive.length,digest:'sha256:'+digest}]);
  const outputs={'artifact-id':String(meta.id),'artifact-digest':digest};
  const confirm=(changes={},row=packet)=>T.confirmRestoreTransfer(context,output,trusted,row,{...outputs,...changes});
  await assert.rejects(confirm(),/interface_transfer_step/);
  activeDeployJob(f,jobs,deploy,verify,T.confirm);
  await assert.rejects(confirm({'artifact-id':'1'}),/interface_upload_mismatch/);
  await assert.rejects(confirm({'artifact-digest':sha('other')}),/interface_upload_mismatch/);
  await assert.rejects(confirm({},{...packet,job_id:1}),/interface_upload_mismatch/);
  ds.name=names[0].slice(0,-64)+await confirm();
  const active=R.clone(verify);
  Object.assign(active,{status:'in_progress',conclusion:null,completed_at:null});
  const collect=active.steps.find(s=>s.name==='Collect the Manager3 interface proof');
  Object.assign(collect,{status:'in_progress',conclusion:null,completed_at:null});
  for(const s of active.steps.filter(s=>s.number>collect.number))
    Object.assign(s,{status:'pending',conclusion:null,started_at:null,completed_at:null});
  f.jobs.set(parent.id,jobs.map(j=>j===verify?active:j));
  const produce=(extra={})=>R.prepareManager3Evidence({api:f.api,env:{...env,GITHUB_JOB:'verify'},event,
    repository,output,restore,observe,readAsset,...extra});
  f.archives.set(meta.id,previous);
  await assert.rejects(produce(),/artifact_digest_mismatch/);
  f.archives.set(meta.id,archive);
  const bound=ds.name;
  ds.name=names[0];
  await assert.rejects(produce(),/interface_publication_mismatch/);
  ds.name=bound;
  const pendingSignature=active.steps.find(s=>s.name===signaturePrefix);
  pendingSignature.name=signaturePrefix+'stale';
  await assert.rejects(produce(),/interface_producer_inactive/);
  pendingSignature.name=signaturePrefix;
  const tail=active.steps.filter(s=>s.number>=pendingSignature.number);
  for(const step of tail)step.number++;
  await assert.rejects(produce(),/interface_producer_inactive/);
  for(const step of tail)step.number--;
  const another=await produce();
  // Exercise the actual GET client, including the 302 to archive storage.
  // Only the two output values cross the verify step boundary.
  const {collectRestoreOutputs}=require('../tools/manager3_restore_verify');
  const eventPath=runner+'-event.json', outputPath=runner+'-outputs';
  fs.writeFileSync(eventPath,R.wire({...event,repository:parent.repository}));
  const verifyEnv={...env,GITHUB_JOB:'verify',GITHUB_EVENT_PATH:eventPath,GITHUB_WORKSPACE:runner,
    GITHUB_WORKFLOW_SHA:merge,GITHUB_REPOSITORY_ID:String(parent.repository.id),GITHUB_TOKEN:'fixture'};
  const storage='https://fixture.blob.core.windows.net/receipt';
  let zipReads=0, deliveries=0;
  const fetchImpl=async (url,options)=>{
    assert.equal(options.method,'GET');
    if(url===storage){
      assert.deepEqual(options.headers,{});
      assert.equal(options.redirect,'error');
      zipReads++;
      return new Response(f.archives.get(meta.id));
    }
    const {origin,pathname,search}=new URL(url);
    assert.equal(origin,'https://api.github.com');
    assert.equal(options.headers.Authorization,'Bearer fixture');
    if(pathname===R.API_ROOT+'/actions/artifacts/'+meta.id+'/zip'){
      assert.equal(options.redirect,'manual');
      return Response.redirect(storage,302);
    }
    const raw=options.headers.Accept==='application/vnd.github.raw+json';
    return new Response(JSON.stringify(await f.api('GET',pathname+search,undefined,raw)));
  };
  const emit=lines=>{
    deliveries++;
    fs.writeFileSync(outputPath,lines,{mode:0o600,flag:'wx'});
  };
  const runVerify=(changes={},extra={})=>collectRestoreOutputs({env:{...verifyEnv,...changes},
    fetchImpl,output,restore,observe,readAsset,emit,...extra});
  await assert.rejects(runVerify({GITHUB_WORKFLOW_SHA:base}),/restore_runner_context/);
  await assert.rejects(runVerify({GITHUB_WORKSPACE:repository}),/restore_runner_checkout/);
  await assert.rejects(runVerify({GITHUB_RUN_ATTEMPT:'2'}),/restore_runner_context/);
  await assert.rejects(runVerify({GITHUB_REPOSITORY_ID:'1'}),/restore_runner_context/);
  await assert.rejects(runVerify({},{fetchImpl:undefined}),/restore_runner_context/);
  fs.writeFileSync(eventPath,R.wire({...event,repository:{...parent.repository,id:1}}));
  await assert.rejects(runVerify({GITHUB_REPOSITORY_ID:'1'}),/restore_runner_origin/);
  fs.writeFileSync(eventPath,R.wire({...event,repository:parent.repository}));
  assert.equal(zipReads,0);
  const denyArchive=async (url,options)=>url===storage?new Response(null,{status:403}):fetchImpl(url,options);
  await assert.rejects(runVerify({},{fetchImpl:denyArchive}),/api_http_403/);
  f.archives.set(meta.id,previous);
  await assert.rejects(runVerify(),/artifact_digest_mismatch/);
  f.archives.set(meta.id,archive);
  await assert.rejects(runVerify({},{observe:async (...args)=>({...await observe(...args),
    admission:{...grant,price_clear:false}})}),/restore_admission_changed/);
  await assert.rejects(runVerify({},{observe:async (...args)=>{
    active.id++;
    return observe(...args);
  }}),/interface_jobs_changed/);
  active.id=verify.id;
  // The signed response itself is timely. Expire only during the
  // subsequent GETs, before either step value is handed to the runner.
  let signed=false, delay=0;
  const now=performance.now.bind(performance);
  const clock=require('node:test').mock.method(performance,'now',()=>now()+delay);
  try {
    await assert.rejects(runVerify({},{
      observe:async (...args)=>{signed=true;return observe(...args);},
      fetchImpl:async (...args)=>{
        if(signed)delay=10000;
        return fetchImpl(...args);
      }
    }),/restore_admission_expired/);
    assert.equal(delay,10000);
  } finally { clock.mock.restore(); }
  assert.equal(deliveries,0);
  assert.equal(fs.existsSync(outputPath),false);
  const readsBefore=zipReads;
  const verified=await runVerify();
  assert.equal(zipReads,readsBefore+1);
  assert.equal(deliveries,1);
  const runnerOutput=fs.readFileSync(outputPath,'utf8');
  const outputsMatch=/^restore_request=([A-Za-z0-9_-]{86})\nrestore_signature=([A-Za-z0-9_-]{86})\n$/.exec(runnerOutput);
  assert(outputsMatch);
  const [,request,signature]=outputsMatch;
  assert.deepEqual({request,signature},verified.proof_binding);
  const expected={...restored,transfer:{...transfer,zip_sha256:digest}};
  assert.deepEqual(verified.restore,expected);
  assert.equal(verified.verify_job_id,verify.id);
  assert.equal(verified.proof_digest,R.digest({proof:expected,verify_job_id:verify.id,
    verify_attestation:verified.verify_attestation}));
  const att=verified.verify_attestation;
  assert.equal(att.stage,'verify_readback');
  assert.equal(att.signature,sign(att.challenge,att.stage,R.digest({proof:expected,verify_job_id:verify.id})));
  for(const flag of ['perform_actions','baseline_eligible','ready'])assert.equal(verified[flag],false);
  await assert.rejects(produce({restore:{...restore,writer_sha256:sha('other')}}),/restore/);
  await assert.rejects(produce({observe:async (...args)=>({...await observe(...args),signature:attestations[1].signature})}),/signature/);
  await assert.rejects(produce({observe:async (...args)=>({...await observe(...args),admission:{...grant,price_clear:false}})}),/admission/);
  await assert.rejects(produce({observe:async (...args)=>{
    active.id++;
    return observe(...args);
  }}),/interface_jobs_changed/);
  active.id=verify.id;
  const encode=hex=>Buffer.from(hex,'hex').toString('base64url');
  assert.deepEqual(verified.proof_binding,{request:encode(verified.proof_digest+att.challenge),signature:encode(att.signature)});
  const validBinding=vs.name=requestPrefix+request;
  const validSignature=ss.name=signaturePrefix+signature;
  for(const name of [validBinding,validSignature]){
    assert(Buffer.byteLength(name)<=123);
    assert.match(name,/^Bind Manager3 restore (request|signature) - [a-zA-Z0-9_-]{86}$/);
  }
  f.jobs.set(parent.id,jobs);
  Object.assign(parent,{status:'completed',conclusion:'success'});
  for(const r of later)f.runs.set(r.id,r);
  const check=(change={},options={})=>C.closeRelease({...f.options(),prepare:true,
    manager3:{repository,output,restore,readAsset,observe,...change},...options});
  verify.id++;
  await assert.rejects(check(),/restore_signature_invalid/);
  verify.id--;
  // Equal bytes with nonzero unused bits are not a canonical publication.
  for(const step of [vs,ss]){
    const valid=step.name;
    const alias=valid.slice(0,-1)+String.fromCharCode(valid.charCodeAt(valid.length-1)+1);
    assert.deepEqual(Buffer.from(alias.slice(-86),'base64url'),Buffer.from(valid.slice(-86),'base64url'));
    for(const name of [valid.slice(0,100),valid.slice(0,-1),valid+'=',valid.slice(0,-1)+'!',alias]){
      step.name=name;
      await assert.rejects(check(),/interface_publication_mismatch/);
    }
    step.name=valid;
    step.conclusion='skipped';
    await assert.rejects(check(),/interface_publication_mismatch/);
    step.conclusion='success';
    const steps=verify.steps;
    verify.steps=steps.filter(s=>s!==step);
    await assert.rejects(check(),/interface_publication_mismatch/);
    verify.steps=[...steps,{...step,number:99}];
    await assert.rejects(check(),/interface_publication_mismatch/);
    verify.steps=steps;
  }
  [vs.number,ss.number]=[ss.number,vs.number];
  await assert.rejects(check(),/interface_publication_mismatch/);
  [vs.number,ss.number]=[ss.number,vs.number];
  const completedTail=verify.steps.filter(s=>s.number>=ss.number);
  for(const step of completedTail)step.number++;
  await assert.rejects(check(),/interface_publication_mismatch/);
  for(const step of completedTail)step.number--;
  vs.name=names[1].slice(0,-64)+R.digest(expected);
  await assert.rejects(check(),/interface_publication_mismatch/);
  vs.name=names[1].slice(0,-64)+verified.proof_digest+'.'+encode(att.challenge+att.signature);
  await assert.rejects(check(),/interface_publication_mismatch/);
  vs.name=requestPrefix+encode(R.digest(expected)+att.challenge);
  await assert.rejects(check(),/interface_publication_mismatch/);
  vs.name=validBinding;
  ss.name=signaturePrefix+encode(attestations[1].signature);
  await assert.rejects(check(),/restore_signature_invalid/);
  ss.name=signaturePrefix+another.proof_binding.signature;
  await assert.rejects(check(),/restore_signature_invalid/);
  ss.name=validSignature;
  // Repack the very same packet, updating both upload metadata and deploy
  // binding. The verify signature must still require the original ZIP.
  const repacked=uploadArchive(T.member,JSON.stringify(packet));
  assert.notEqual(sha(repacked),digest);
  f.archives.set(meta.id,repacked);
  f.artifacts.set(parent.id,[{...meta,size_in_bytes:repacked.length,digest:'sha256:'+sha(repacked)}]);
  ds.name=names[0].slice(0,-64)+T.receiptBinding({...restored,transfer:{...transfer,zip_sha256:sha(repacked)}},deploy);
  await assert.rejects(check(),/restore_signature_invalid/);
  install(packet);
  // Even a second valid pair cannot replace the observed pair during closure.
  await assert.rejects(check({observe:async (...args)=>{
    vs.name=requestPrefix+another.proof_binding.request;
    ss.name=signaturePrefix+another.proof_binding.signature;
    return observe(...args);
  }}),/interface_publication_mismatch/);
  vs.name=validBinding;
  ss.name=validSignature;
  await assert.rejects(check({observe:async (...args)=>{
    verify.id++;
    return observe(...args);
  }}),/restore_signature_invalid/);
  verify.id--;
  // The actual release-slot checkout defaults to depth 1. Its HEAD can
  // identify this run, but cannot by itself prove the original clean merge.
  const shallow=repository+'-closer';
  const git=(...args)=>execFileSync('git',args,{cwd:shallow,encoding:'utf8',stdio:'pipe',
    env:{PATH:process.env.PATH,GIT_ALLOW_PROTOCOL:'file',GIT_NO_LAZY_FETCH:'1'}}).trim();
  fs.mkdirSync(shallow);
  git('init','-q');
  git('fetch','--depth=1','--no-tags',repository,merge);
  git('checkout','--detach','-q','FETCH_HEAD');
  assert.equal(git('rev-parse','--is-shallow-repository'),'true');
  assert.equal(git('rev-parse','HEAD'),merge);
  await assert.rejects(check({repository:shallow}),/rev-parse [a-f0-9]{40}\^\{tree\}/);
  const slot=f.jobs.get(own.id).find(j=>j.name==='release-slot');
  const originalSlot=R.clone(slot);
  const checkout='Checkout exact installed release tools without persisted credentials';
  const prepare='Prepare the exact release proof before terminal publication';
  const at=own.run_started_at;
  const steps=['Set up job',checkout,prepare,R.TERMINAL_BINDING_STEP,R.TERMINAL_STEP];
  Object.assign(slot,{started_at:at,completed_at:null,steps:steps.map((name,i)=>({
    name,number:i+1,status:i<2?'completed':i===2?'in_progress':'pending',
    conclusion:i<2?'success':null,started_at:i<=2?at:null,completed_at:i<2?at:null
  }))});
  const closerEvent=shallow+'-event.json';
  fs.writeFileSync(closerEvent,R.wire({...f.wave.event,repository:parent.repository}));
  own.repository=own.head_repository=parent.repository;
  const closerEnv={...f.wave.env,GITHUB_WORKFLOW_SHA:merge,GITHUB_EVENT_PATH:closerEvent,GITHUB_WORKSPACE:shallow,
    GITHUB_TOKEN:'fixture',GITHUB_REPOSITORY_ID:String(parent.repository.id)};
  const {prepareRestoreClosure}=require('../tools/manager3_restore_closer');
  const offset=build.readUInt32BE()+4;
  const history=build.subarray(offset);
  const pkg=build.subarray(4,offset);
  assert(!history.includes(merge+' commit '));
  assert(pkg.includes(fs.readFileSync(path.join(output,version,'reader.js'))));
  assert(pkg.includes(fs.readFileSync(path.join(output,'receipt.json'))));
  assert(!history.includes('excluded fixture body'));
  const read=(...args)=>execFileSync('git',['-C',repository,...args],{encoding:'utf8'}).trim();
  const middle=read('rev-parse',source+'~2');
  const start=history.indexOf(middle+' commit ');
  assert(start>=0);
  const header=history.indexOf(10,start);
  const size=Number(history.subarray(start,header).toString().split(' ')[2]);
  const missing=Buffer.concat([history.subarray(0,start),history.subarray(header+size+2)]);
  const other=read('rev-parse',base+':unrelated.txt');
  const extra=execFileSync('git',['-C',repository,'cat-file','--batch'],{input:other+'\n'});
  let pos=0;
  while(pos<history.length&&history.subarray(pos,pos+40).toString()<other){
    const nl=history.indexOf(10,pos);
    pos=nl+Number(history.subarray(pos,nl).toString().split(' ')[2])+2;
  }
  const extended=Buffer.concat([history.subarray(0,pos),extra,history.subarray(pos)]);
  assert(Buffer.isBuffer(history));
  const receive=(changes={},config={})=>prepareRestoreClosure({env:{...closerEnv,...config},
    fetchImpl,build,restore,readAsset,observe,...changes});
  for(const invalid of [output,Buffer.alloc(0),Buffer.alloc((16<<20)+1)])
    await assert.rejects(receive({build:invalid}),/restore_history_packet/);
  const damaged=Buffer.from(history);
  damaged[damaged.length-2]^=1;
  for(const invalid of [missing,extended,damaged,history.subarray(0,-1),Buffer.concat([history,history])])
    await assert.rejects(receive({build:Buffer.concat([build.subarray(0,offset),invalid])}),/restore_history_invalid/);
  const corrupt=Buffer.from(build);
  corrupt[offset-1]^=1;
  const empty=Buffer.from(build);
  empty.writeUInt32BE(0);
  const mixed=Buffer.concat([twin.subarray(0,twin.readUInt32BE()+4),history]);
  for(const invalid of [corrupt,empty,twin,mixed,build.subarray(0,offset),Buffer.concat([build,build])])
    await assert.rejects(receive({build:invalid}),/restore_history_invalid/);
  await assert.rejects(receive({restore:{...restore,pin:{...pin,version:'0'.repeat(129)}}}),/restore_build_version/);
  await assert.rejects(receive({fetchImpl:denyArchive}),/api_http_403/);
  await assert.rejects(receive({},{PREPARED_RECORD_DIGEST:digest}),/restore_closer_context/);
  await assert.rejects(receive({},{GITHUB_JOB:'verify'}),/restore_closer_context/);
  await assert.rejects(receive({},{GITHUB_REPOSITORY_ID:'1'}),/restore_closer_context/);
  slot.steps[2].status='pending';
  await assert.rejects(receive(),/restore_closer_step/);
  slot.steps[2].status='in_progress';
  const changeAfterResponse=mutate=>receive({observe:async (...args)=>{
    const answer=await observe(...args);
    mutate();
    return answer;
  }});
  await assert.rejects(changeAfterResponse(()=>slot.id+=9000),/restore_closer_changed/);
  slot.id-=9000;
  await assert.rejects(changeAfterResponse(()=>slot.steps[3].status='in_progress'),/interface_terminal_started/);
  slot.steps[3].status='pending';
  const gate=wave.find(r=>r.path.endsWith('max-tls-preflight.yml'));
  await assert.rejects(changeAfterResponse(()=>gate.conclusion='failure'),/required_gate_failed/);
  gate.conclusion='success';
  const originalEnd=parent.updated_at;
  await assert.rejects(changeAfterResponse(()=>parent.updated_at=at),/restore_closer_parent/);
  parent.updated_at=originalEnd;
  await assert.rejects(receive({observe:async (...args)=>({...await observe(...args),
    admission:{...grant,price_clear:false}})}),/restore_admission_changed/);
  let elapsed=0,answered=false;
  const closingClock=require('node:test').mock.method(performance,'now',()=>now()+elapsed);
  try {
    await assert.rejects(receive({
      observe:async (...args)=>{answered=true;return observe(...args);},
      fetchImpl:async (...args)=>{
        if(answered)elapsed=10000;
        return fetchImpl(...args);
      }
    }),/restore_admission_expired/);
    assert.equal(elapsed,10000);
  } finally { closingClock.mock.restore(); }
  const beforeClosure=zipReads;
  // The receiving job cannot use the sender's package directory.
  fs.renameSync(output,output+'-away');
  const {preview:result,preparation,history_receipt}=await receive()
    .finally(()=>fs.renameSync(output+'-away',output));
  assert.equal(history_receipt.version,version);
  assert.equal(history_receipt.package_sha256,sha(pkg));
  assert.equal(history_receipt.package_bytes,pkg.length);
  assert.equal(history_receipt.transfer_sha256,sha(build));
  assert.equal(history_receipt.transfer_bytes,build.length);
  assert.equal(history_receipt.sha256,sha(history));
  assert.equal(history_receipt.bytes,history.length);
  assert.equal(history_receipt.commits,crossed?2:5);
  assert.equal(history_receipt.boundaries,crossed?2:1);
  assert.equal(history_receipt.base_commits,crossed?2:1);
  assert.equal(history_receipt.base,base);
  assert.equal(history_receipt.source,source);
  assert.equal(history_receipt.merge,merge);
  assert.equal(zipReads,beforeClosure+1);
  assert.deepEqual(preparation,{job_id:slot.id,step_number:3,started_at:at});
  assert.equal(git('rev-parse','--is-shallow-repository'),'true');
  assert.equal(git('status','--porcelain'),'');
  delete slot.started_at;
  delete slot.completed_at;
  Object.assign(slot,originalSlot);
  assert.equal(result.verify_job_id,verify.id);
  assert.deepEqual(result.verify_attestation,att);
  assert.deepEqual(result.proof_binding,verified.proof_binding);
  assert.equal(result.kind,'manager3_restore');
  assert.equal(result.phase,'restore_evidence_only');
  assert.deepEqual(result.restore,expected);
  const terminal=result.terminal_attestation;
  assert.equal(terminal.stage,'terminal_readback');
  const chain=R.digest({proof:expected,verify_job_id:verify.id,verify_attestation:att,closer_run_id:String(f.wave.own.id)});
  assert.equal(terminal.signature,sign(terminal.challenge,terminal.stage,chain));
  assert.equal(new Set([...attestations,att,terminal].map(a=>a.challenge)).size,4);
  assert.equal(result.gates.length,C.REQUIRED.length);
  for(const flag of ['perform_actions','baseline_eligible','ready'])assert.equal(result[flag],false);
  assert.throws(()=>C.interfaceTerminalRecord(result));
  assert.throws(()=>R.terminalBody(result.kind,pr));
  await assert.rejects(check({}, {prepare:false}),/interface_preview_only/);
  await assert.rejects(check({restore:{...restore,authority:crypto.generateKeyPairSync('ed25519').publicKey}}),/restore/);
  await assert.rejects(check({restore:{pin,writer_sha256}}),/restore/);
  await assert.rejects(check({restore:{...restore,writer_sha256:sha('other')}}),/restore/);
  await assert.rejects(check({readAsset:async url=>({...await readAsset(url),bytes:Buffer.from('old')})}),/readback/);
  await assert.rejects(check({observe:async (...args)=>({...await observe(...args),admission:{...grant,price_clear:false}})}),/admission/);
  await assert.rejects(check({observe:async (...args)=>({...await observe(...args),signature:attestations[1].signature})}),/signature/);
  await assert.rejects(check({observe:async (...args)=>{
    f.main=source;
    return observe(...args);
  }}),/main_changed/);
  f.main=merge;
  await assert.rejects(check({observe:async (...args)=>{
    f.hook=({path})=>path.endsWith('/contents/ops_status.json?ref=diagnostics')?{sha:base}:undefined;
    return observe(...args);
  }}),/diagnostics_unconfirmed/);
  f.hook=null;
  const beforeHead=f.head;
  await assert.rejects(check({observe:async (...args)=>{
    f.putRecord(f.record,beforeHead);
    return observe(...args);
  }}),/interface_CORE_changed/);
  f.head=beforeHead;
  const body=f.pr.body;
  await assert.rejects(check({observe:async (...args)=>{
    f.pr.body=body.replace('"owner_id":','"owner_id":1,"owner_id":');
    return observe(...args);
  }}),/ambiguous Manager3 publisher binding/);
  f.pr.body=body;
  for(const delta of [{ready:true},{attestations:attestations.slice(0,1)},{attestations:[...attestations].reverse()},
      {attestations:[attestations[0],{...attestations[1],signature:'0'.repeat(128)}]},
      {activation_digest:sha('other')},{origin_digest:sha('other')},{assets:installed.assets}]){
    install({...packet,proof:{...restored,...delta}});
    await assert.rejects(check(),/restore/);
  }
  install(packet);
  vs.name=validBinding;
  const firstReceipt=ds.name;
  ds.name=names[0];
  await assert.rejects(check(),/interface_publication_mismatch/);
  ds.name=firstReceipt;
  vs.name=names[1];
  await assert.rejects(check(),/interface_publication_mismatch/);
  assert(f.calls.slice(started).every(c=>c.method==='GET'));
  console.log(JSON.stringify({synthetic:true,restore_preview:result,preparation,history_receipt,writes:0,runner_output:runnerOutput,verify_job_id:verify.id,verify_attestation:att,
    proof_digest:verified.proof_digest,receipt_binding:bound.slice(-64),verify_steps:[validBinding,validSignature],
    public_key:publicKey.export({format:'der',type:'spki'}).toString('hex'),installed,confirmation}));
  ds.name=names[0];
  verify.steps=originalSteps;
  f.artifacts.set(deploy.run_id,[meta]);
  f.archives.set(meta.id,previous);
}
