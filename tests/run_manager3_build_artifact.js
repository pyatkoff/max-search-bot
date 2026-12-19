'use strict';

// Offline, distinct build and receipt processes. Only an encrypted file,
// independent expected digests and a fresh depth-one checkout cross the gap.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const R = require('../tools/deployment_release');
const B = require('../tools/manager3_build_artifact');
const hash = data => crypto.createHash('sha256').update(data).digest('hex');
const root = path.dirname(__dirname);
const execute = (command, args, input) => execFileSync(command, args, {input, stdio:'pipe', timeout:45000,
  maxBuffer:8<<20, env:{PATH:process.env.PATH, GIT_ALLOW_PROTOCOL:'file', GIT_NO_LAZY_FETCH:'1',
    GIT_CONFIG_NOSYSTEM:'1', TMPDIR:process.env.TMPDIR}});

function archive(bytes, extra=false) {
  return execute('python3',['-B','-c',`
import sys, zipfile
with zipfile.ZipFile(sys.stdout.buffer, 'w', compression=zipfile.ZIP_DEFLATED) as z:
    z.writestr('manager3-ui.p7m',sys.stdin.buffer.read())
    if int(sys.argv[1]): z.writestr('unexpected', b'x')
`,String(Number(extra))],bytes);
}

function checkPair(pin, fixture, observed) {
  const match = (proof, expected=observed) => B.matchPairedBuild(pin, proof, expected);
  const receipt = match(fixture);
  assert.equal(receipt.rollback_version, observed.current_version);
  assert.equal(receipt.next_version, pin.version);
  assert.equal(receipt.next_review_sha256, pin.review_sha256);
  assert.throws(()=>match({...fixture,manager3_admitted:true}), /build_pair_fixture/);
  assert.throws(()=>match({...fixture,perform_actions:true}), /build_pair_fixture/);
  assert.throws(()=>match(fixture,{...observed,fixture_sha256:hash('other')}), /build_pair_fixture/);
  assert.throws(()=>match(fixture,{...observed,core_sha256:hash('other')}), /build_pair_base/);
  assert.throws(()=>match(fixture,{...observed,current_version:pin.version}), /build_pair_rollback/);
  assert.throws(()=>match(fixture,{...observed,current_review_sha256:hash('other')}), /build_pair_review/);
  for (const asset of Object.keys(observed.bundled)) {
    const bundled={...observed.bundled,[asset]:hash('other')};
    assert.throws(()=>match(fixture,{...observed,bundled}), /build_pair_assets/);
  }
  // Even a freshly hashed rehearsal must agree with the independent pins.
  function changed(edit, error) {
    const {fixture_sha256,manager3_admitted,perform_actions,...proof}=R.clone(fixture);
    edit(proof);
    const digest=R.digest(proof);
    assert.throws(()=>match({...proof,fixture_sha256:digest,manager3_admitted,perform_actions},
      {...observed,fixture_sha256:digest}), error);
  }
  changed(p=>{delete p.switched.retained_assets['reader.js'];}, /build_pair_rollback/);
  changed(p=>{p.restored.assets['reader.css']=hash('other');}, /build_pair_rollback/);
  changed(p=>{p.reviews.reverse();}, /build_pair_review/);
  changed(p=>{p.reviews[1].transfer_sha256=hash('other');}, /build_pair_review/);
  changed(p=>{
    p.before.assets['reader.js']=p.switched.retained_assets['reader.js']=p.restored.assets['reader.js']=hash('other');
  }, /build_pair_assets/);
  changed(p=>{
    p.switched.assets['reader.js']=p.before.retained_assets['reader.js']=p.restored.retained_assets['reader.js']=hash('other');
  }, /build_pair_assets/);
  if (pin.kind === 'css') {
    // A changed the reader. B silently returns it to the bundled bytes.
    const {fixture_sha256,manager3_admitted,perform_actions,...proof} = R.clone(fixture);
    const {base,before,switched,restored,reviews} = proof;
    before.assets['reader.js'] = switched.retained_assets['reader.js'] =
      restored.assets['reader.js'] = hash('prior reader');
    const {reviewed,source,version,transfer_sha256} = reviews[0];
    reviews[0].review_sha256 = R.digest({schema:'anytour.manager3-reviewed-ui.v1',reviewed,base,
      source,version,transfer_sha256,assets:before.assets,bundled:observed.bundled});
    const sha = R.digest(proof);
    assert.throws(()=>match({...proof,fixture_sha256:sha,manager3_admitted,perform_actions},
      {...observed,fixture_sha256:sha,current_review_sha256:reviews[0].review_sha256}),
      /build_pair_implicit_rollback/);
  }
  return receipt;
}

async function exercise(dir,kind) {
  const producer = path.join(dir,'producer'), checkout = path.join(dir,'consumer');
  const cert = path.join(dir,'recipient.pem'), key = path.join(dir,'private.pem');
  const output = path.join(dir,'outgoing');
  execute('openssl',['req','-new','-x509','-nodes','-newkey','rsa:2048','-subj','/CN=fixture',
    '-keyout',key,'-out',cert,'-days','1']);
  const fingerprint = hash(fs.readFileSync(cert));
  fs.mkdirSync(producer);
  const git = (...args) => execute('git',['-C',producer,...args]).toString().trim();
  git('init','-q','--template=');
  git('config','user.name','Fixture');
  git('config','user.email','fixture@example.invalid');
  const commit = name => {git('add','-A');git('commit','-qm',name);return git('rev-parse','HEAD');};
  const files = ['manager3/workspace.php','manager3/assets/manager3.css','manager3/assets/manager3.js',
    'manager3/assets/release.php','manager3/manager3-inbox.css','services/Manager3WorkspaceAssets.php',
    'services/Manager3PreviewAccess.php',...['reader','session','transport','inbox','start'].map(n=>'manager3/manager3-'+n+'.mjs')];
  const apiFiles = R.parseJson(execute('python3',['-B','-c',`
import json, sys
sys.path.insert(0,sys.argv[1])
from manager3_build_source import READ_API
print(json.dumps(READ_API))
`,path.join(root,'tools')]));
  for (const file of [...files,...apiFiles]) {
    fs.mkdirSync(path.join(producer,path.dirname(file)),{recursive:true});
    fs.copyFileSync(path.join(root,file),path.join(producer,file));
  }
  const base = commit('core');
  fs.appendFileSync(path.join(producer,kind==='js'?'manager3/assets/manager3.js':'manager3/manager3-inbox.css'),
    '\n/* retained interface */\n');
  const current = commit('retained interface');
  // Capture the installed APP and previously received A before B exists.
  const installed = path.join(dir,'installed');
  const retainedMerge = git('commit-tree',current+'^{tree}','-p',base,'-p',current,'-m','retained merge');
  git('update-ref','refs/heads/retained',retainedMerge);
  execute('git',['clone','-q','--no-local','--single-branch','--no-tags','--branch','retained',producer,installed]);
  execute('git',['-C',installed,'checkout','-q','--detach',base]);
  for(const file of files) {
    const isStyle = file.endsWith('.css') && kind.includes('css');
    const isScript = kind.includes('js') && ['manager3/assets/manager3.js',
        'manager3/manager3-reader.mjs','manager3/manager3-inbox.mjs'].includes(file);
    if (!isStyle && !isScript) continue;
    fs.appendFileSync(path.join(producer,file),'\n/* local fixture: '+file+' */\n');
  }
  const source = commit('interface');
  const {prior,review,fixture,observed} = R.parseJson(execute('python3',['-B','-c',`
import json, sys
from pathlib import Path
sys.path.insert(0,sys.argv[1])
from manager3_build_source import observe_source, READ_API, _digest
from manager3_ui_pair import rehearse
import manager3_ui_package as ui
from hashlib import sha256
repo, installed = map(Path, sys.argv[2:4])
base, current, source = sys.argv[4:]
prior = observe_source(installed, base, current, current)
review = observe_source(repo, base, source, source)
fixture = rehearse(repo, base, (current, prior['version']), (source, review['version']),
                   current_reviewed=current, next_reviewed=source)
files = ui.read_blobs(installed, base, (*ui.INTERFACE_CORE, *READ_API))
observed = dict(fixture_sha256=fixture['fixture_sha256'], bundled=prior['bundled'],
                core_sha256=_digest({k: sha256(v).hexdigest() for k,v in files.items()}),
                current_review_sha256=prior['review_sha256'], current_version=prior['version'])
print(json.dumps(dict(prior=prior, review=review, fixture=fixture, observed=observed)))
`,path.join(root,'tools'),producer,installed,base,current,source]));
  assert.throws(()=>B.prepareBuildArtifact(producer,{base,source,certificate_sha256:'0'.repeat(64)},cert,output),/build_recipient/);
  const authority = crypto.generateKeyPairSync('ed25519');
  function destination(change={}, expires_at=R.iso(()=>Date.now()+60000)) {
    const pin = {base,source,kind,certificate_sha256:fingerprint,...change};
    const message = R.wire({schema:'anytour.manager3-build-seal.v1',repository:R.REPOSITORY,expires_at,pin});
    return {trustedKey:authority.publicKey,expires_at,
      signature:crypto.sign(null,Buffer.from(message),authority.privateKey).toString('base64url')};
  }
  const prepare = authorization=>B.prepareBuildArtifact(producer,{base,source,certificate_sha256:fingerprint},
    cert,output,authorization);
  assert.throws(()=>prepare(),/build_authority/);
  assert.throws(()=>prepare(destination({certificate_sha256:'1'.repeat(64)})),/build_signature/);
  assert.throws(()=>prepare(destination({source:base})),/build_signature/);
  assert.throws(()=>prepare(destination({},'2020-01-01T00:00:00Z')),/build_destination_expired/);
  assert.ok(!fs.existsSync(output));
  const approval=destination();
  const build = R.parseJson(execute(process.execPath,[__filename,'produce',producer,base,source,cert,fingerprint,output],
    R.wire({...approval,trustedKey:approval.trustedKey.export({format:'pem',type:'spki'})})));
  assert.equal(build.kind,kind);
  assert.deepEqual(fs.readdirSync(output),['manager3-ui.p7m']);
  for (const name of ['manager3/workspace.php','manager3/assets/release.php','services/Manager3PreviewAccess.php',
    'manager3/manager3-session.mjs','manager3/manager3-transport.mjs','manager3/manager3-start.mjs']) {
    fs.appendFileSync(path.join(producer,name),'\n/* core */\n');
    const mixed=commit('mixed');
    assert.throws(()=>B.prepareBuildArtifact(producer,{base,source:mixed,certificate_sha256:fingerprint},
      cert,output+'-mixed'), /build_requires_app/);
    assert.ok(!fs.existsSync(output+'-mixed'));
    git('checkout','-q','--detach',source);
  }
  const sealed = fs.readFileSync(path.join(output,'manager3-ui.p7m'));
  assert.equal(hash(sealed),build.sealed_sha256);
  const zip = archive(sealed);
  const merge = git('commit-tree',source+'^{tree}','-p',base,'-p',source,'-m','synthetic merge');
  git('update-ref','refs/heads/fixture',merge);
  execute('git',['clone','-q','--depth=1','--no-tags','--no-local','--branch','fixture',producer,checkout]);
  assert.equal(execute('git',['-C',checkout,'rev-list','--count','HEAD']).toString().trim(),'1');
  for (const folder of [producer,output]) fs.rmSync(folder,{recursive:true});
  const time = '2026-01-01T10:00:00Z', identity = {id:24,full_name:R.REPOSITORY};
  const run = {name:'Deploy production',head_commit:{id:merge,message:'fixture'},id:42,run_attempt:1,head_sha:merge,head_branch:'main',repository:identity,head_repository:identity,
    event:'push',path:R.DEPLOY,status:'completed',conclusion:'success',created_at:time,run_started_at:time,updated_at:time};
  const job = {id:45,name:'deploy',run_id:42,run_attempt:1,head_sha:merge,started_at:time,completed_at:time,
    status:'completed',conclusion:'success',steps:[{name:B.uploadStep,number:4,started_at:time,completed_at:time,
      status:'completed',conclusion:'success'}]};
  const meta = {id:47,name:B.artifactName(42),expired:false,created_at:time,
    workflow_run:{id:42,head_sha:merge,head_branch:'main',repository_id:24,head_repository_id:24}};
  const pin = {...build,merge,reviewed:review.reviewed,review_sha256:review.review_sha256,
    run_id:42,job_id:45,repository_id:24,artifact_id:47,upload_number:4,
    receiver_run_id:61,receiver_job_id:65};
  const owner = {...run,id:61,path:R.CLOSER,event:'workflow_run',display_title:'deploy-proof:v1:42:1',
    status:'in_progress',conclusion:null};
  const env = {GITHUB_WORKSPACE:checkout,GITHUB_JOB:'release-slot',GITHUB_REPOSITORY:R.REPOSITORY,GITHUB_REPOSITORY_ID:'24',
    GITHUB_EVENT_NAME:'workflow_run',GITHUB_REF:'refs/heads/main',GITHUB_RUN_ATTEMPT:'1',GITHUB_RUN_ID:'61',
    GITHUB_SHA:merge,GITHUB_WORKFLOW_SHA:merge,GITHUB_WORKFLOW_REF:R.REPOSITORY+'/'+R.CLOSER+'@refs/heads/main',
    CONFIGURE_RESULT:'skipped'};
  const event = {action:'completed',repository:identity,workflow_run:run};
  const target = {...job,id:65,name:'release-slot',run_id:61,status:'in_progress',conclusion:null,completed_at:null,
    steps:[{number:1,name:'Set up job',status:'completed',conclusion:'success',started_at:time,completed_at:time},
    {number:2,name:'Checkout exact installed release tools without persisted credentials',
      status:'completed',conclusion:'success',started_at:time,completed_at:time},
    {number:3,name:'Prepare the exact release proof before terminal publication',
      status:'in_progress',conclusion:null,started_at:time,completed_at:null},
    ...[R.TERMINAL_BINDING_STEP,R.TERMINAL_STEP].map((name,i)=>({name,number:i+4,status:'pending',
      conclusion:null,started_at:null,completed_at:null}))]};
  const configure = {...job,id:62,name:'configure',run_id:61,conclusion:'skipped'};
  const foreign = crypto.generateKeyPairSync('ed25519');
  let replay;

  let failures = 0;
  async function attempt({override={},body=zip,download=body,drift=false,extra={},success=false,
      scenario,claim={},reason}={}) {
    const expected = {...pin,zip_sha256:hash(body),...override};
    const artifact = {...meta,size_in_bytes:body.length,digest:'sha256:'+hash(body),...extra};
    let gets=0,downloads=0,inspections=0,observations=0;
    async function observe(phase, nonce) {
      observations++;
      assert.equal(phase,observations===1?'download':'inspect');
      if (scenario==='withdrawn' && observations===2) return null;
      if (scenario==='replay' && observations===2) return replay;
      const verified = {...pin,zip_sha256:hash(zip),...claim};
      // Downstream refusal tests use a valid authority over deliberately
      // inconsistent observations. Other cases compare independent identities.
      const authorized = scenario==='downstream' ? expected : verified;
      const message = R.wire({schema:'anytour.manager3-build-read.v1',phase,nonce,pin:authorized});
      replay=crypto.sign(null,Buffer.from(message),authority.privateKey).toString('base64url');
      return replay;
    }
    const api = R.makeReadApi('synthetic', async (url,options)=>{
      assert.equal(options.method,'GET');
      const p = 'https://api.github.com'+R.API_ROOT+'/actions/';
      const r = p+'runs/42';
      gets++;
      if (url===p+'artifacts/47/zip') {
        downloads++;
        if (drift) job.steps[0].number++;
        return new Response(download);
      }
      if(url===p+'runs/61') return new Response(R.wire(owner));
      if(url===p+'runs/61/attempts/1/jobs?per_page=100') {
        const current=R.clone(target);
        if(scenario==='wrong job') current.id++;
        if(scenario==='moved' && downloads) current.steps[2].name='Different step';
        if(scenario==='already published') current.steps[3].status='completed';
        if(scenario==='late cancellation' && downloads) current.status='completed';
        const jobs=[configure,current];
        if(scenario==='duplicate') jobs.push({...current,id:66});
        return new Response(R.wire({jobs,total_count:jobs.length}));
      }
      if(url===r) return new Response(R.wire(run));
      if(url===r+'/attempts/1/jobs?per_page=100') return new Response(R.wire({jobs:[job],total_count:1}));
      if(url===r+'/artifacts?per_page=100') return new Response(R.wire({artifacts:[artifact],total_count:1}));
      assert.fail('unexpected route');
    });
    let temporary;
    const trustedKey=(scenario==='foreign'?foreign:authority).publicKey;
    const runner = scenario==='wrong checkout'?{...env,GITHUB_WORKSPACE:producer}:env;
    const context={api,checkout,expected,cert,key,env:runner,event,trustedKey,observe};
    const inspect=(repo,output,preparation)=>{
      inspections++;
      temporary=repo;
      if (success) {
        const {base,source,version,reviewed,review_sha256,transfer_sha256,merge} = pin;
        assert.deepEqual(preparation, {pin:{base,source,version,reviewed,review_sha256,transfer_sha256,merge},
          pair:B.matchPairedBuild(pin,fixture,observed),manager3_admitted:false,perform_actions:false});
        // Neither checkout has the other's UI tree. Exercise the real
        // Python receiver before the temporary B repository disappears.
        assert.throws(()=>execute('git',['-C',installed,'cat-file','-e',source+'^{tree}']));
        assert.throws(()=>execute('git',['-C',repo,'cat-file','-e',current+'^{tree}']));
        execute('python3',['-B','-c',`
import json, sys
from pathlib import Path
sys.path.insert(0, sys.argv[1])
from run_manager3_ui_pair import fixture_record, pair
installed, repo = map(Path, sys.argv[2:])
prior, plan, digest = json.load(sys.stdin)
record = fixture_record(prior['base'])
evidence = dict(installed_repo=installed, installed=prior['base'],
                record_digest=pair._digest(record), read_record=lambda: record)
current = pair.prepare_received_switch(installed, prior, **evidence)
ready = pair.prepare_received_pair(repo, plan, current=current, fixture_sha256=digest, **evidence)
assert ready.current.expected.receipt[1] == prior['source']
assert ready.successor.expected.receipt[1] == plan['pin']['source']
`,path.join(root,'tests'),installed,repo],R.wire([{...prior,merge:retainedMerge},preparation,observed.fixture_sha256]));
        // The inspector cannot change the final transport receipt.
        preparation.pair.rollback_version = 'changed';
        preparation.pin.review_sha256 = 'changed';
      }
      const verified = R.parseJson(execute('python3',['-B',path.join(root,'tools/manager3_ui_package.py'),
        'verify','--repository',repo,'--base',base,'--source',source,'--output',output,'--interface']));
      assert.ok(R.same(verified,{base,source,version:pin.version}));
    };
    if (success) {
      await assert.rejects(B.inspectPairedBuild(context,fixture,observed,null), /build_pin/);
      await assert.rejects(B.inspectPairedBuild(context,fixture,
        {...observed,current_version:expected.version},inspect), /build_pair_rollback/);
      assert.deepEqual([gets,downloads,inspections,observations],[0,0,0,0]);
    }
    const paired = success ? {...context,expected:R.clone(expected)} : null;
    const read = success ? B.inspectPairedBuild(paired,fixture,observed,inspect)
      : B.inspectBuildArtifact(context,inspect);
    if (success) paired.expected.review_sha256 = 'changed';
    if(!success) {
      await assert.rejects(read,error=>error instanceof R.Refusal &&
        (reason?error.code===reason:/^(build_|restore_|untrusted_artifact)/.test(error.code)));
      if(reason==='build_signature' && observations===1) assert.equal(downloads,0);
      assert.equal(inspections,0);
      if (drift) job.steps[0].number--;
      failures++;
      return;
    }
    const result = await read;
    assert.deepEqual(result.pair,checkPair(pin,fixture,observed));
    assert.equal(fs.existsSync(temporary),false);
    assert.deepEqual([gets,downloads,inspections,observations],[11,1,1,2]);
    assert.deepEqual([result.receiver_run_id,result.receiver_job_id,result.receiver_step,result.kind],[61,65,3,kind]);
    assert.equal(result.history_receipt.transfer_sha256,pin.transfer_sha256);
    assert.equal(result.review_sha256,review.review_sha256);
    assert.ok(R.same(result.history_receipt.assets,review.assets));
    assert.ok(R.same(result.history_receipt.bundled,review.bundled));
    assert.equal(result.perform_actions,false);
    assert.equal(result.manager3_admitted,false);
    return {result,gets,downloads,inspections,observations,failures,app_refusals:3,destination_refusals:5};
  }
  for(const override of [{job_id:43},{artifact_id:48},{repository_id:23},{zip_sha256:'1'.repeat(64)},
      {transfer_sha256:'2'.repeat(64)},{sealed_sha256:'3'.repeat(64)},{source:base},{version:'1'.repeat(64)+'-'+hash(base)}])
    await attempt({override,scenario:'downstream'});
  for(const claim of [{base:source},{source:base},{merge:source},{job_id:44},{run_id:43},{receiver_run_id:60},
    {receiver_job_id:66},{artifact_id:46},{upload_number:3},{certificate_sha256:'a'.repeat(64)},
    {sealed_sha256:'c'.repeat(64)},{transfer_sha256:'b'.repeat(64)},{zip_sha256:'d'.repeat(64)}])
    await attempt({claim,reason:'build_signature'});
  for (const scenario of ['withdrawn','replay','foreign']) await attempt({scenario,reason:'build_signature'});
  for (const scenario of ['wrong job','duplicate']) await attempt({scenario,reason:'build_receiver_job'});
  await attempt({scenario:'moved',reason:'interface_transfer_step'});
  await attempt({scenario:'already published',reason:'build_receiver_step'});
  await attempt({scenario:'late cancellation',reason:'build_receiver_job'});
  await attempt({scenario:'wrong checkout',reason:'build_receiver_context'});
  await attempt({override:{kind:kind==='css'?'js':'css'},scenario:'downstream',reason:'build_class'});
  await attempt({override:{reviewed:base},scenario:'downstream',reason:'build_review_changed'});
  await attempt({override:{review_sha256:'a'.repeat(64)},scenario:'downstream',reason:'build_review_changed'});
  await attempt({extra:{expired:true}});
  await attempt({extra:{size_in_bytes:R.MAX_ARCHIVE+1}});
  await attempt({scenario:'downstream',body:archive(sealed,true),reason:'build_transport_invalid'});
  await attempt({download:zip.subarray(0,-1)});
  const damaged=Buffer.from(sealed);
  damaged[damaged.length-1]^=1;
  await attempt({scenario:'downstream',body:archive(damaged),override:{sealed_sha256:hash(damaged)},reason:'build_transport_invalid'});
  await attempt({drift:true});
  return attempt({success:true});
}

async function main() {
  process.umask(0o077);
  if(process.argv[2]==='produce') {
    const [repo,base,source,cert,certificate_sha256,directory] = process.argv.slice(3);
    const approval=R.parseJson(fs.readFileSync(0));
    approval.trustedKey=crypto.createPublicKey(approval.trustedKey);
    return B.prepareBuildArtifact(repo,{base,source,certificate_sha256},cert,directory,approval);
  }
  const results=[];
  for(const kind of ['css','js','css+js']) {
    const dir=fs.mkdtempSync(path.join(os.tmpdir(),'m3-build-test-'));
    try {results.push(await exercise(dir,kind));}
    finally {fs.rmSync(dir,{recursive:true,force:true});}
  }
  return results;
}
main().then(result=>process.stdout.write(R.wire(result))).catch(error=>{
  process.stderr.write((error instanceof R.Refusal?error.code:'fixture_failed')+'\n');
  process.exitCode=1;
});
