'use strict';

// Follow the same local proof from the final read in the UI job to each
// independent consumer. The simulated GitHub endpoints support GET only.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const R = require('../tools/deployment_release');
const H = require('../tools/manager3_app_history');
const ops = require('../tools/manager3_operation_state');
const {command} = require('../tools/manager3_app_publish');
const {runGuard} = require('../tools/release_priority');
const list = (key,rows) => ({total_count:rows.length,[key]:rows});
const prefix = 'https://api.github.com'+R.API_ROOT;

async function original({state,proof,zip,meta},late) {
  const root = fs.mkdtempSync(path.join(os.tmpdir(),'m3-terminal-'));
  const saved = globalThis.fetch;
  const event = path.join(root,'event.json');
  const result = path.join(root,'manager3-result.json');
  try {
    fs.writeFileSync(event,R.wire(state.event));
    fs.writeFileSync(result,R.wire(proof));
    const env = {...state.env,RUNNER_TEMP:root,GITHUB_EVENT_PATH:event,GITHUB_JOB:'manager3-interface',
      MANAGER3_ARCHIVE_ID:String(meta.id),MANAGER3_ARCHIVE_SHA:meta.digest.slice(7),PREPARED_BINDING:proof.binding};
    let reads = 0;
    globalThis.fetch = async (url,options) => {
      assert.equal(options.method,'GET');
      if (url===prefix+'/actions/runs/'+state.dispatch.id+'/artifacts?per_page=100')
        return new Response(JSON.stringify(list('artifacts',[meta])));
      if (url===prefix+'/actions/artifacts/'+meta.id+'/zip') {
        reads++;
        return late || reads===1 ? new Response(null,{status:404}) : new Response(zip);
      }
      return state.fetchImpl(url,options);
    };
    const check = () => command('verify-archive',env);
    if (late) await assert.rejects(check,{code:'api_http_404'});
    else await check();
    assert.equal(reads,late?3:2);
    assert.equal(fs.readFileSync(result,'utf8'),R.wire(proof));
  } finally {
    globalThis.fetch = saved;
    fs.rmSync(root,{recursive:true,force:true});
  }
}

async function verify(data) {
  const {setup,state,decision,proof,zip,meta} = data;
  const {base,action,slot} = proof.publisher;
  const terminal = decision.record.repository_release.closure.expected_terminal;
  const saved = R.clone(state.comment);
  for (const late of [true,false]) {
    await original(data,late);
    const run = R.clone(data.run);
    const jobs = R.clone(data.jobs);
    const writer = jobs.jobs[1];
    const ok = name => ({name,status:'completed',conclusion:'success'});
    const checkout = 'Run actions/checkout@v4';
    // Original #2087 writer layout. The final read failed after switch and upload.
    writer.steps = [ok('Set up job'),ok(checkout),ok(checkout),...writer.steps,
      ok('Post '+checkout),ok('Post '+checkout),ok('Complete job')];
    writer.steps.forEach((step,i)=>{step.number=[1,2,3,4,5,6,7,13,14,15][i];});
    const last = writer.steps[6];
    assert.equal(last.name,ops.terminal+' — '+meta.id+' — '+meta.digest.slice(7));
    if (late) last.conclusion = writer.conclusion = run.conclusion = 'failure';
    assert.ok(writer.steps.slice(0,6).every(s=>s.conclusion==='success'));

    // The exact ZIP is now readable in both cases. That alone cannot turn a
    // failed producer into a confirmed write or an authenticated no-write.
    let downloads = 0;
    const serve = p => {
      if (p==='/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100') return jobs;
      if (p==='/actions/runs/'+run.id+'/artifacts?per_page=100') return list('artifacts',[meta]);
      if (p==='/actions/workflows/manager3-ui-route.yml/runs?head_sha='+base+'&event=workflow_dispatch&per_page=40')
        return list('workflow_runs',[run]);
    };
    const observer = async (url,options) => {
      assert.equal(options.method,'GET');
      assert.ok(url.startsWith(prefix+'/'));
      if (url===prefix+'/actions/artifacts/'+meta.id+'/zip') {
        downloads++;
        return new Response(zip);
      }
      const row = serve(url.slice(prefix.length));
      assert.ok(row,url);
      return new Response(JSON.stringify(row));
    };
    const api = R.makeReadApi('offline',observer);
    assert.equal(R.wire(await R.artifactJson(api,meta,'manager3-result.json',run,meta.name)),R.wire(proof));
    downloads = 0;
    if (late) {
      await assert.rejects(H.inventory(api,proof.publisher,true),{code:'manager3_write_unknown'});
      assert.throws(()=>H.ownerRun(run,base,action,slot,true),{code:'producer_not_successful'});
      assert.equal(downloads,0);
    } else {
      assert.equal(R.wire(await H.inventory(api,proof.publisher,true)),R.wire([run]));
      const evidence = await H.evidence(api,run,action);
      H.confirm(evidence,run,decision,action);
      assert.equal(downloads,1);
    }

    for (const bound of [false,true]) {
      const app = setup();
      const now = Date.parse(run.updated_at)+3000;
      const admission = {repository:R.REPOSITORY,baseSha:base,prNumber:2080,headSha:'e'.repeat(40)};
      const publisher = {owner_id:app.comment.user.id,comment_id:app.comment.id,updated_at:R.iso(()=>now-1000)};
      const marker = {...publisher,head_sha:admission.headSha};
      Object.assign(app.pr,{number:admission.prNumber,
        body:bound?'<!-- release-slot-close:v1 '+JSON.stringify(marker)+' -->':''});
      app.pr.head.sha = admission.headSha;
      if (bound) {
        admission.publisher = publisher;
        app.comment.body = 'PR'+admission.prNumber+': выпуск занят';
        app.comment.updated_at = publisher.updated_at;
      } else app.comment.body = terminal;
      const before = R.clone(app.comment);
      let reports = 0;
      app.hook = p => {
        if (p==='/pulls/'+admission.prNumber) return app.pr;
        if (p==='/actions/runs?head_sha='+base+'&event=workflow_dispatch&per_page=40')
          return list('workflow_runs',[run]);
        if (p.startsWith('/actions/workflows/modeled-conversion-value-export.yml/runs?')) {
          reports++;
          return list('workflow_runs',[{id:9876,path:R.CLOSER,event:'workflow_run',head_sha:base,
            status:'completed',conclusion:'failure',display_title:'m3-return:v1:'+run.id+':1'}]);
        }
        return serve(p);
      };
      downloads = 0;
      const fetchImpl = (url,options) => url===prefix+'/actions/artifacts/'+meta.id+'/zip' ?
        observer(url,options) : app.fetchImpl(url,options);
      const next = () => runGuard({env:app.env,fetchImpl,admission,now});
      if (late) await assert.rejects(next(),{code:'manager3_write_unknown'});
      else assert.equal((await next()).allowed,true);
      assert.equal(downloads,late?0:1);
      assert.equal(reports,0);
      assert.deepEqual(app.comment,before);
    }
    assert.deepEqual(state.comment,saved);
    console.log('PASS',action,late?'late ZIP, write unknown':'original ZIP verified',
      'UI history and APP before and after binding');
  }
}

async function main() {
  const {setup,f} = await require('./run_manager3_app_admission').admissionFixture();
  const result = await setup().authorize();
  await require('./manager3_operation_cases')({setup,result,f,archiveTest:verify});
}
main().catch(error=>{console.error(error);process.exitCode=1;});
