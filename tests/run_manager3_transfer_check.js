'use strict';

// Execute the same read-only command and HTTP decoder as the runner, with
// in-memory responses only. No recorded API responses or credentials in Git.
const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const R = require('../tools/deployment_release');
const {command, probe} = require('../tools/manager3_transfer_check');
const {fixture, storedZip} = require('./run_deployment_release_regression');

async function exercise(dir) {
  const sha = 'a'.repeat(40);
  const f = fixture(sha);
  const run = f.wave.parent;
  const time = run.created_at;
  const runId = String(run.id);
  run.repository = run.head_repository = {id:12345, full_name:R.REPOSITORY};
  const jobs = f.jobs.get(run.id);
  for (const j of jobs) j.started_at = j.completed_at = time;
  const verify = jobs.find(j => j.name === 'verify');
  const upload = verify.steps.find(s => s.name.startsWith(R.PENDING_BINDING_STEP));
  const location = await R.readRecord(f.api);
  const proof = R.publicationProof(location.record, location, runId, 1);
  const bytes = storedZip(R.PUBLICATION_FILE, proof);
  const digest = crypto.createHash('sha256').update(bytes).digest('hex');
  const meta = {id:9000, name:R.publicationName('pending_closure', run.id, 1), expired:false,
    size_in_bytes:bytes.length, digest:'sha256:' + digest, created_at:time, workflow_run:{id:run.id,
      head_sha:sha, head_branch:'main', repository_id:run.repository.id, head_repository_id:run.repository.id}};
  f.artifacts.set(run.id,[meta]);
  let zipReads = 0, status = 200;
  const transport = async (url, options) => {
    assert.equal(options.method, 'GET');
    assert.ok(url.startsWith('https://api.github.com' + R.API_ROOT + '/'));
    const route = new URL(url);
    if (route.pathname === R.API_ROOT + '/actions/artifacts/' + meta.id + '/zip') {
      zipReads++;
      return new Response(bytes,{status});
    }
    return new Response(R.wire(await f.api('GET',route.pathname + route.search)));
  };
  const env = {GITHUB_TOKEN:'synthetic'};
  const read = mode => command([mode,runId,sha],env,transport);
  const summary = await read('--metadata');
  assert.equal(summary.archive_checked,false);
  assert.equal(summary.manager3_admitted,false);
  assert.equal(summary.perform_actions,false);
  assert.equal(summary.upload_step,upload.number);
  for (const [target,key,value] of [
    [meta,'expired',true], [meta,'size_in_bytes',0], [meta,'size_in_bytes',R.MAX_ARCHIVE+1],
    [meta,'digest','sha256:bad'], [meta,'created_at','2000-01-01T00:00:00Z'],
    [meta.workflow_run,'head_branch','feature'], [meta.workflow_run,'head_sha','0'.repeat(40)],
    [meta.workflow_run,'id',run.id+1]
  ]) {
    const saved = target[key];
    target[key] = value;
    await assert.rejects(read('--metadata'),/untrusted_artifact/);
    target[key] = saved;
  }
  assert.equal(zipReads,0);
  status = 403;
  await assert.rejects(read('--archive'),/api_http_403/);
  assert.equal(zipReads,1);
  status = 200;
  const checked = await read('--archive');
  assert.deepEqual(checked,{...summary,archive_checked:true,
    diagnostics_commit:location.commit,diagnostics_blob:location.blob});
  const original = upload.name;
  upload.name = R.PENDING_BINDING_STEP + '0'.repeat(64);
  await assert.rejects(read('--archive'),/publication_binding_mismatch/);
  upload.name = original;
  meta.created_at = R.iso(() => Date.parse(time) + 1000);
  await assert.rejects(read('--metadata'),/interface_transfer_job/);
  meta.created_at = time;
  const eventPath = path.join(dir,'push.json');
  fs.writeFileSync(eventPath,R.wire({repository:run.repository, after:sha, ref:'refs/heads/main', forced:false}));
  const runner = {...f.wave.env,...env, GITHUB_EVENT_PATH:eventPath, GITHUB_EVENT_NAME:'push',
    GITHUB_WORKFLOW_REF:R.REPOSITORY + '/' + R.DEPLOY + '@refs/heads/main', GITHUB_JOB:'verify',
    GITHUB_RUN_ID:runId, PUBLICATION_ID:String(meta.id), PUBLICATION_DIGEST:digest};
  const live = changes => command(['--verify'],{...runner,...changes},transport);
  await assert.rejects(live(),/workflow_not_active/);
  run.status = verify.status = 'in_progress';
  run.conclusion = verify.conclusion = verify.completed_at = null;
  verify.steps.push({name:probe,number:verify.steps.at(-1).number + 1,status:'in_progress',
    conclusion:null,started_at:time,completed_at:null});
  await assert.rejects(live({PUBLICATION_DIGEST:'0'.repeat(64)}),/interface_upload_mismatch/);
  await assert.rejects(live({PUBLICATION_ID:'7'}),/interface_upload_mismatch/);
  const current = verify.steps.at(-1), cleanup = verify.steps.at(-2);
  const pending = {...current,status:'pending',started_at:null};
  const delays = [];
  const observe = () => command(['--verify'],runner,transport,async ms => delays.push(ms));
  let reads = 0;
  const stale = async (url, options) => {
    const response = await transport(url, options);
    if (!url.includes('/jobs?')) return response;
    const snapshot = await response.json();
    const steps = snapshot.jobs.find(j => j.name === 'verify').steps;
    if (++reads === 1) steps.splice(-3,3,{...upload,status:'in_progress',completed_at:null,conclusion:null});
    if (reads === 2) steps.splice(-2,2,{...cleanup,status:'in_progress',conclusion:null,completed_at:null},pending);
    if (reads === 3) steps.splice(-1,1,{...pending,status:'queued'});
    return new Response(R.wire(snapshot));
  };
  const observed = await command(['--verify'],runner,stale,async ms => delays.push(ms));
  assert.deepEqual(observed,{...checked,probe_step:current.number,probe_started_at:time,jobs_retries:3});
  assert.deepEqual(delays,[2000,4000,8000]);
  assert.equal(reads,5);
  assert.deepEqual(await live(),{...observed,jobs_retries:0});
  const prior = zipReads;
  verify.steps.splice(-1,1,pending);
  delays.length = 0;
  await assert.rejects(observe(),/interface_step_timeout/);
  assert.deepEqual(delays,[2000,4000,8000]);
  verify.steps.splice(-1,1,current);
  assert.equal(prior,zipReads);
  // Never retry errors, cancelled or ambiguous Jobs. No ZIP fetch in these cases.
  delays.length = 0;
  for (const step of [{...current,status:'completed',conclusion:'cancelled',completed_at:time},
    {...current,name:'foreign'}, {...current,number:upload.number}]) {
    verify.steps.splice(-1,1,step);
    await assert.rejects(observe(),/interface_transfer_step/);
  }
  verify.steps.splice(-1,1,current,{...pending,number:current.number+1});
  await assert.rejects(observe(),/interface_transfer_step/);
  verify.steps.pop();
  cleanup.conclusion = 'failure';
  await assert.rejects(observe(),/interface_cleanup_unconfirmed/);
  cleanup.conclusion = 'success';
  assert.deepEqual(delays,[]);
  assert.equal(prior,zipReads);

  async function refusal(suffix, modify, reason) {
    let count = 0;
    const change = async (url, options) => {
      const response = await transport(url, options);
      if (!url.endsWith(suffix) || ++count === 1) return response;
      const value = await response.json();
      modify(value);
      return new Response(R.wire(value));
    };
    await assert.rejects(command(['--verify'],runner,change,async () => assert.fail('retry')),reason);
    assert.equal(count,2);
  }
  await refusal('/git/ref/heads/main',r => r.object.sha = 'b'.repeat(40),/main_changed/);
  await refusal('/actions/runs/' + runId,r => Object.assign(r,{status:'completed',conclusion:'cancelled'}),
    /producer_not_active/);
  const jobRoute = '/jobs?per_page=100';
  const own = v => v.jobs.find(j => j.name === 'verify');
  await refusal(jobRoute,v => own(v).id++,/interface_jobs_changed/);
  await refusal(jobRoute,v => own(v).steps.pop(),/interface_probe_changed/);
  await refusal(jobRoute,v => own(v).steps.at(-1).started_at = R.iso(() => Date.parse(time)+1000),
    /interface_probe_changed/);
  await refusal(jobRoute,v => own(v).status = 'completed',/interface_job_unconfirmed/);

  // Exercise the storage hop without using the network or forwarding the token.
  const storage = 'https://example.blob.core.windows.net/test';
  let storageReads = 0;
  const redirected = async (url, options) => {
    if (url === storage) {
      assert.deepEqual(options.headers,{});
      assert.equal(options.redirect,'error');
      assert.equal(options.method,'GET');
      storageReads++;
      return new Response(bytes,{status});
    }
    if (url.endsWith('/zip')) {
      assert.equal(options.redirect,'manual');
      assert.equal(options.method,'GET');
      return new Response(null,{status:302,headers:{location:storage}});
    }
    return transport(url,options);
  };
  assert.deepEqual(await command(['--verify'],runner,redirected),{...observed,jobs_retries:0});
  status = 403;
  await assert.rejects(command(['--verify'],runner,redirected),/api_http_403/);
  assert.equal(storageReads,2);
  assert.equal(f.calls.every(c => c.method === 'GET'),true);
  console.log(JSON.stringify({synthetic:true,observed}));
  console.log('Metadata, ZIP redirect, diagnostics and delayed Jobs passed. Timeout, drift, cancellation, duplicate and storage refusal rejected.');
}

const dir = fs.mkdtempSync(path.join(os.tmpdir(),'manager3-transfer-'));
exercise(dir).finally(() => fs.rmSync(dir,{recursive:true,force:true}));
