'use strict';

// The trusted runner retains the GitHub capability. No PR program runs here,
// no opaque artifact is accepted and only a public-safe receipt leaves the job.
const fs = require('node:fs');
const {spawn,execFileSync} = require('node:child_process');
const R = require('./deployment_release');
const {authorize} = require('./manager3_app_admission');
const check = R.requireValue;
const offline = () => ({PATH:process.env.PATH,GIT_ALLOW_PROTOCOL:'',GIT_NO_LAZY_FETCH:'1',
  GIT_OPTIONAL_LOCKS:'0',GIT_CONFIG_NOSYSTEM:'1',GIT_CONFIG_GLOBAL:'/dev/null'});

function project(mode, value) {
  return execFileSync('python3',['-B','tools/manager3_app_delivery.py',mode],{
    env:offline(), input:R.wire(value), timeout:90000, maxBuffer:17<<20, stdio:['pipe','pipe','pipe']});
}

function verifyReceipt(receipt, decision, pin) {
  const p = decision.publisher;
  const [active,target] = p.action === 'activate' ? ['bundled',p.version] : [p.version,'bundled'];
  const intent = {operation:'first_manager3_interface',active,target,installed:p.base,source:p.source,
    merge:p.merge,publisher_sha256:R.digest({slot:p.slot,pr:p.pr,base:p.base,source:p.source,version:p.version}),review_sha256:pin.review_sha256,
    record_sha256:p.record_sha256,revoked:false};
  check(R.object(receipt) && /^[a-f0-9]{64}$/.test(receipt.writer_sha256) &&
    R.same(receipt,{phase:'first_switch_confirmed',active,target,installed:p.base,source:p.source,
      pr:p.pr,run_id:p.run_id,version:p.version,command_sha256:R.digest(p),review_sha256:pin.review_sha256,
      writer_sha256:receipt.writer_sha256,intent_sha256:R.digest(intent),
      manager3_admitted:false,perform_actions:false,served:target === 'bundled' ? pin.bundled : pin.assets}),
    'manager3_unconfirmed');
  return receipt;
}

function transport(env) {
  const {PATH,HOME,RUNNER_TEMP,DEPLOY_HOST,DEPLOY_USER,KEY_VALUE,GITHUB_SHA} = env;
  return spawn('bash',['tools/manager3_app_transport.sh'],{stdio:['pipe','pipe','inherit'],
    env:{PATH,HOME,RUNNER_TEMP,DEPLOY_HOST,DEPLOY_USER,KEY_VALUE,GITHUB_SHA}});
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
          const latest = await refresh();
          check(R.same(decision,latest) && !inputFailed && child.exitCode === null,'manager3_revoked');
          child.stdin.end(R.wire({challenge:value.challenge,decision:latest,issued_ms:Date.now()}));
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
  const versions = [[receipt.target,receipt.served]];
  if (receipt.target === 'bundled') versions.push([pin.version,pin.assets]);
  for (const [release,assets] of versions) {
    await Promise.all(['manager3.css','reader.css','manager3.js','reader.js'].map(async asset => {
      const url = new URL('https://app.anytoour.ru/manager3/assets/release.php');
      url.searchParams.set('asset',asset);
      url.searchParams.set('release',release);
      if (release === 'bundled') url.searchParams.set('sha',assets[asset]);
      const r = await request(url,{redirect:'error',credentials:'omit',cache:'no-store',signal:signals});
      const type = asset.endsWith('.css') ? 'text/css' : 'application/javascript';
      check(r.status === 200 && r.headers.get('content-type')?.split(';')[0] === type,
        'manager3_web_response');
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

async function command(mode, env) {
  const event = R.readJson(env.GITHUB_EVENT_PATH);
  const api = R.makeReadApi(env.GITHUB_TOKEN);
  const refresh = () => authorize({api,env,event});
  const decision = await refresh();
  if (mode === 'prepare') {
    const pin = R.parseJson(project('prepare',decision.publisher));
    fs.appendFileSync(env.GITHUB_OUTPUT,'binding=' + R.digest({decision,pin}) + '\n');
    return;
  }
  check(mode === 'publish' && env.GITHUB_JOB === 'manager3-interface','manager3_job');
  const frame = project('build',decision);
  const end = frame.indexOf(10);
  check(end > 0 && end < 256*1024,'manager3_frame');
  const {pin} = R.parseJson(frame.subarray(0,end),256*1024);
  check(R.digest({decision,pin}) === env.PREPARED_BINDING,'manager3_preparation_changed');
  const receipt = verifyReceipt(await exchange(transport(env),frame,decision,refresh),decision,pin);
  const proof = {receipt,https:'unconfirmed'};
  try {
    proof.resources = await readback(receipt,pin);
    proof.https = 'verified';
    proof.verified_at = R.iso(Date.now());
  } finally {
    fs.writeFileSync(env.RUNNER_TEMP + '/manager3-result.json',R.wire(proof),{flag:'wx',mode:0o600});
  }
  console.log('Manager3 verified ' + receipt.target + ' receipt ' + R.digest(proof));
}

module.exports = {command,readback,exchange,verifyReceipt,project};
if (require.main === module) command(process.argv[2],process.env).catch(e => {
  // A dropped channel can hide a completed switch. Never dispatch a retry.
  console.error('Manager3 stopped. Retain #1122 and reconcile before any further operation.',
    e instanceof R.Refusal ? e.code : 'unconfirmed');
  process.exitCode = 1;
});
