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
  assert.equal(zipReads,0);
  status = 403;
  await assert.rejects(read('--archive'),/api_http_403/);
  assert.equal(zipReads,1);
  status = 200;
  const checked = await read('--archive');
  assert.deepEqual(checked,{...summary,archive_checked:true});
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
  assert.deepEqual(await live(),checked);
  assert.equal(f.calls.every(c => c.method === 'GET'),true);
  console.log('Synthetic metadata, ZIP, diagnostics blob and active verify passed. Denied ZIP refused.');
}

const dir = fs.mkdtempSync(path.join(os.tmpdir(),'manager3-transfer-'));
exercise(dir).finally(() => fs.rmSync(dir,{recursive:true,force:true}));
