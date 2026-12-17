'use strict';

// The trusted runner retains the GitHub capability. No PR program runs here,
// no opaque artifact is accepted and only a public-safe receipt leaves the job.
const fs = require('node:fs');
const {spawn,execFileSync} = require('node:child_process');
const R = require('./deployment_release');
const {authorize,rotation} = require('./manager3_app_admission');
const {verifyReceipt,checkRequest} = require('./manager3_app_history');
const check = R.requireValue;
const offline = () => ({PATH:process.env.PATH,GIT_ALLOW_PROTOCOL:'',GIT_NO_LAZY_FETCH:'1',
  GIT_OPTIONAL_LOCKS:'0',GIT_CONFIG_NOSYSTEM:'1',GIT_CONFIG_GLOBAL:'/dev/null'});

function project(mode, value) {
  return execFileSync('python3',['-B','tools/manager3_app_delivery.py',mode],{
    env:offline(), input:R.wire(value), timeout:90000, maxBuffer:17<<20, stdio:['pipe','pipe','pipe']});
}

function transport(env) {
  const {PATH,HOME,RUNNER_TEMP,DEPLOY_HOST,DEPLOY_USER,KEY_VALUE,GITHUB_SHA} = env;
  return spawn('bash',['tools/manager3_app_transport.sh'],{stdio:['pipe','pipe','inherit'],
    env:{PATH,HOME,RUNNER_TEMP,DEPLOY_HOST,DEPLOY_USER,KEY_VALUE,GITHUB_SHA}});
}

// Admission can throw refusals from three different modules. Never print
// arbitrary messages, PR data or unknown error codes from those reads.
class PrewriteRefusal extends R.Refusal {}
function admissionCode(error) {
  const code = error?.code;
  if (code === 'record_changed' || code === 'foreign_record') return code;
  const priority = error?.isReleasePriorityRefusal === true;
  if (!priority && !(error instanceof R.Refusal)) return 'unclassified';
  if (typeof code === 'string' && /^api_http_[45][0-9]{2}$/.test(code))
    return priority ? 'priority_'+code : code;
  if (priority) return ['read_failed','invalid_api_response','publisher_changed','base_changed',
    'invalid_publisher_binding','superseded_target','previous_release_changed'].includes(code)
    ? 'priority_'+code : 'priority_refused';
  return ['transport_failed','manager3_revoked','manager3_changed','manager3_pr','manager3_released',
    'manager3_priority','manager3_command_expired','manager3_request_changed','manager3_ci_job',
    'manager3_ci_origin','manager3_ci_binding','manager3_merge','manager3_core'].includes(code)
    ? code : 'admission_refused';
}

async function exchange(child, frame, decision, refresh) {
  const exit = new Promise(resolve => {
    child.once('error', () => resolve(false));
    child.once('close', (code,signal) => resolve(code === 0 && !signal));
  });
  let inputFailed = false;
  child.stdin.on('error', () => { inputFailed = true; });
  let response = null, pending = '', sent = false;
  try {
    child.stdin.write(frame);
    for await (const chunk of child.stdout) {
      pending += chunk.toString('utf8');
      check(pending.length <= 16384, 'manager3_oversize_response');
      const lines = pending.split('\n');
      pending = lines.pop();
      for (const line of lines) {
        const value = R.parseJson(Buffer.from(line));
        if (!sent) {
          check(R.keys(value,['challenge']) && /^[a-f0-9]{64}$/.test(value.challenge)
            && !pending && lines.length === 1,'manager3_challenge');
          let reply;
          try {
            const latest = await refresh();
            check(R.same(decision,latest) && !inputFailed && child.exitCode === null,'manager3_revoked');
            reply = R.wire({challenge:value.challenge,decision:latest,issued_ms:Date.now()});
          } catch (error) {
            throw new PrewriteRefusal(admissionCode(error));
          }
          // Even a synchronous failure of end() cannot prove the reply unsent.
          child.stdin.end(reply);
          sent = true;
        } else {
          check(!response && R.object(value),'manager3_duplicate_response');
          response = value;
        }
      }
    }
    check(await exit && !inputFailed && sent && response && !pending,'manager3_unknown');
    return response;
  } finally {
    child.stdin.destroy();
    if (child.exitCode === null) child.kill();
  }
}

async function readback(receipt, pin, request = fetch) {
  // The endpoint serves static bytes without a visitor session. Prove what
  // the web PHP worker returns, including links on pages opened before return.
  const signals = AbortSignal.timeout(15000);
  if (Object.hasOwn(pin,'server_manifest')) {
    // Both probes are denied before session or data access. The version is
    // selected by the installed loader, never taken from a request header.
    const url = new URL('https://app.anytoour.ru/manager/manager3-read.php');
    for (const [method,status] of [['GET',405],['POST',403]]) {
      const r = await request(url,{method,redirect:'error',credentials:'omit',cache:'no-store',signal:signals});
      check(r.status===status && r.headers.get('x-manager3-server')===receipt.target &&
        r.headers.get('cache-control')==='no-store' && !r.headers.has('set-cookie') &&
        r.headers.get('content-type')?.split(';')[0]==='application/json' &&
        (method!=='GET'||r.headers.get('allow')==='POST'),'manager3_server_response');
      check(await r.text()==='{"ok":false,"error":"unavailable"}','manager3_web_mismatch');
    }
    return 2;
  }
  const versions = [[receipt.target,receipt.served]];
  if (receipt.phase === 'rotation_confirmed') versions.push([receipt.active,receipt.retained]);
  else if (receipt.target === 'bundled') versions.push([pin.version,pin.assets]);
  for (const [release,assets] of versions) {
    const profiles = new Set();
    await Promise.all(['manager3.css','reader.css','manager3.js','reader.js'].map(async asset => {
      const url = new URL('https://app.anytoour.ru/manager3/assets/release.php');
      url.searchParams.set('asset',asset);
      url.searchParams.set('release',release);
      if (release === 'bundled') url.searchParams.set('sha',assets[asset]);
      const r = await request(url,{redirect:'error',credentials:'omit',cache:'no-store',signal:signals});
      const type = asset.endsWith('.css') ? 'text/css' : 'application/javascript';
      check(r.status === 200 && r.headers.get('content-type')?.split(';')[0] === type,
        'manager3_web_response');
      if (Object.hasOwn(pin,'read_manifest')) {
        const profile = r.headers.get('x-manager3-profile');
        profiles.add(profile);
        check(profiles.size===1 && (release==='bundled' ? profile==='conditional'
          : release===pin.version ? profile==='full'
          : release===receipt.previous && profile===receipt.previous_profile), 'manager3_web_profile');
      }
      const hash = require('node:crypto').createHash('sha256');
      let length = 0;
      for await (const chunk of r.body) {
        length += chunk.length;
        check(length <= 1048576,'manager3_web_size');
        hash.update(chunk);
      }
      check(length > 0 && hash.digest('hex') === assets[asset],'manager3_web_mismatch');
    }));
  }
  return versions.length * 4;
}

// Only the read immediately following this job's upload may wait for
// propagation. No issuer, writer or upload is reachable from this loop.
async function verifyArchive(env,event,api) {
  api.transientReads = false;
  const delays = [250,750];
  const id = env.MANAGER3_ARCHIVE_ID, digest = env.MANAGER3_ARCHIVE_SHA;
  check(typeof id==='string' && R.positive(id) && typeof digest==='string' && /^[a-f0-9]{64}$/.test(digest),
    'manager3_archive_identity');
  const local = env.RUNNER_TEMP+'/manager3-result.json';
  const original = R.readJson(local);
  let pinned;
  for (let attempt=0; ; attempt++) {
    const {run} = await R.sourceContext(env,event,api,require('./manager3_app_admission').ROUTE);
    const name = 'manager3-confirmed-'+run.id;
    const rows = R.boundedList(await api('GET',R.API_ROOT+'/actions/runs/'+run.id+
      '/artifacts?per_page=100'),'artifacts','incomplete_artifacts');
    if (!pinned && !rows.length && attempt<delays.length) {
      // Only a complete, initially empty inventory can be lagging. Missing
      // data after a positive observation, duplicates and errors stop here.
      console.error('Manager3 initial inventory empty on read '+(attempt+1));
      await require('node:timers/promises').setTimeout(delays[attempt]);
      continue;
    }
    check(rows.length===1 && rows[0].name===name,'publication_artifact_missing');
    const [meta] = rows;
    check(String(meta.id)===id && meta.digest==='sha256:'+digest &&
      (!pinned || R.same(pinned,meta)),'manager3_archive_identity');
    pinned = meta;
    let proof;
    try {
      proof = await R.artifactJson(api,meta,'manager3-result.json',run,name);
    } catch (error) {
      if (!(error instanceof R.Refusal) || error.code!=='api_http_404' || attempt>=delays.length) throw error;
      console.error('Manager3 pinned ZIP unavailable on read '+(attempt+1));
      await require('node:timers/promises').setTimeout(delays[attempt]);
      continue;
    }
    check(R.same(proof,original) && R.same(original,R.readJson(local)) &&
      proof.binding===env.PREPARED_BINDING && proof.publisher?.run_id===String(run.id) &&
      proof.https==='verified' && proof.resources===(proof.publisher?.server===true?2:8),'manager3_archive_mismatch');
    return;
  }
}

async function command(mode, env) {
  const event = R.readJson(env.GITHUB_EVENT_PATH);
  const api = R.makeReadApi(env.GITHUB_TOKEN);
  // A standalone operation rechecks its single dispatch on both sides of
  // the guard. Legacy rollback also verifies the earlier activation archive.
  if (mode === 'verify-archive') return verifyArchive(env,event,api);
  const beforeGuard = rotation(event.inputs?.action) ? undefined : checkRequest;
  const refresh = () => authorize({api,env,event,beforeGuard});
  if (mode === 'prepare') {
    const decision = await refresh();
    const pin = R.parseJson(project('prepare',decision.publisher));
    fs.appendFileSync(env.GITHUB_OUTPUT,'binding=' + R.digest({decision,pin}) + '\n');
    return;
  }
  check(env.GITHUB_JOB === 'manager3-interface' && /^[a-f0-9]{64}$/.test(env.PREPARED_BINDING),
    'manager3_job');
  const path = env.RUNNER_TEMP + '/manager3-admission.json';
  if (mode === 'admit') {
    const current = await refresh();
    fs.writeFileSync(path,R.wire(current),{flag:'wx',mode:0o600});
    fs.appendFileSync(env.GITHUB_OUTPUT,'decision_sha256='+R.digest(current)+'\n');
    return;
  }
  check(mode === 'publish','manager3_job');
  // Same runner under the same mutex. Verify the step output before building,
  // then the original preparation binding before transport. The locked
  // challenge still requires a fully fresh and identical authorization.
  const decision = R.readJson(path);
  check(R.digest(decision)===env.ADMISSION_SHA256 &&
    decision.publisher?.run_id===env.GITHUB_RUN_ID && decision.publisher?.base===env.GITHUB_SHA,
    'manager3_admission_changed');
  const frame = project('build',decision);
  const end = frame.indexOf(10);
  check(end > 0 && end < 256*1024,'manager3_frame');
  const {pin} = R.parseJson(frame.subarray(0,end),256*1024);
  check(R.digest({decision,pin}) === env.PREPARED_BINDING,'manager3_preparation_changed');
  const receipt = verifyReceipt(await exchange(transport(env),frame,decision,refresh),decision,pin);
  const proof = await saveReceipt(env,decision,pin,receipt);
  console.log('Manager3 verified ' + receipt.target + ' receipt ' + R.digest(proof));
}

async function saveReceipt(env,decision,pin,receipt,request=fetch) {
  const proof = {receipt,https:'unconfirmed',pin,slot:decision.publisher.slot,
    binding:env.PREPARED_BINDING};
  if (proof.slot.grant_at) proof.publisher = decision.publisher;
  try {
    proof.resources = await readback(receipt,pin,request);
    proof.https = 'verified';
    proof.verified_at = R.iso(Date.now);
  } finally {
    fs.writeFileSync(env.RUNNER_TEMP + '/manager3-result.json',R.wire(proof),{flag:'wx',mode:0o600});
  }
  return proof;
}

module.exports = {command,saveReceipt,readback,exchange,verifyReceipt,project};
if (require.main === module) command(process.argv[2],process.env).catch(e => {
  // A dropped channel can hide a completed switch. Never dispatch a retry.
  console.error('Manager3 stopped. Retain #1122 and reconcile before any further operation.',
    e instanceof PrewriteRefusal ? 'stage=prewrite_reauthorization reply=unsent code='+e.code :
    e instanceof R.Refusal ? e.code : 'unconfirmed');
  process.exitCode = 1;
});
