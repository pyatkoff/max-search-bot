'use strict';

// Exercise the actual APP resolver, closer and priority guard against one
// in-memory deployment. No hosting, token, workflow or remote repository.
const assert = require('node:assert/strict');
const R = require('../tools/deployment_release');
const C = require('../tools/release_slot_close');
const {fixture} = require('./run_deployment_release_regression');
const {authorize} = require('../tools/manager3_app_admission');

const base = 'b'.repeat(40), source = 'a'.repeat(40), merge = 'c'.repeat(40), tree = 'd'.repeat(40);
const version = 'f'.repeat(64) + '-' + '8'.repeat(64);
const owner = 226193297, repo = {id:1342493152,full_name:R.REPOSITORY};
const path = R.PREFIX + 'manager3-ui-route.yml', branch = 'manager3/example';
const created = R.iso(() => Date.now() - 60000), acquired = R.iso(() => Date.now() - 3600000);
const slot = {comment_id:900,owner_id:owner,updated_at:acquired};

async function admissionFixture() {
  const f = fixture(base,undefined,owner);
  const proof = await C.closeRelease({...f.options(),prepare:true});
  f.bindTerminal(proof.record_digest);
  await C.closeRelease(f.options());
  f.complete();

  function setup() {
    const pr = {number:2047,body:'<!-- release-slot-close:v1 ' + JSON.stringify({...slot,head_sha:source}) + ' -->',
      state:'open',merged:false,draft:false,mergeable:true,mergeable_state:'clean',author_association:'OWNER',
      merge_commit_sha:merge,head:{sha:source,ref:branch,repo},base:{sha:base,ref:'main',repo}};
    const comment = {id:slot.comment_id,user:{id:owner},updated_at:acquired,author_association:'OWNER',
      body:'PR2047: выпуск занят',issue_url:'https://api.github.com' + R.API_ROOT + '/issues/1122'};
    const dispatch = {id:5401,run_attempt:1,path,event:'workflow_dispatch',head_branch:'main',head_sha:base,
      repository:repo,head_repository:repo,created_at:created,status:'in_progress',conclusion:null,
      actor:{id:owner},triggering_actor:{id:owner}};
    const env = {GITHUB_EVENT_NAME:'workflow_dispatch',GITHUB_REF:'refs/heads/main',GITHUB_REPOSITORY:R.REPOSITORY,
      GITHUB_WORKFLOW_REF:R.REPOSITORY + '/' + path + '@refs/heads/main',GITHUB_SHA:base,GITHUB_WORKFLOW_SHA:base,
      GITHUB_REPOSITORY_ID:String(repo.id),GITHUB_ACTOR_ID:String(owner),GITHUB_RUN_ID:'5401',
      GITHUB_RUN_ATTEMPT:'1',GITHUB_TOKEN:'synthetic'};
    const event = {repository:repo,sender:{id:owner},ref:'main',inputs:{action:'activate',source_sha:source,
      core_sha:base,pr_number:'2047',slot_id:String(slot.comment_id),slot_updated_at:acquired,version}};
    const workflows = [
      ['regression-tests.yml','Regression tests','regression'],
      ['retired-domain-guard.yml','Retired domain guard','guard'],
      ['workspace-v2-visual-qa.yml','Workspace V2 visual QA','screenshots']
    ];
    const ci = workflows.map(([file,name,job],i) => ({
      run:{id:6000+i,workflow_id:100+i,run_attempt:1,event:'pull_request',path:R.PREFIX+file,name,created_at:created,
        repository:repo,head_repository:repo,head_sha:source,head_branch:branch,pull_requests:[R.clone(pr)],
        status:'completed',conclusion:'success'},
      job:{id:800+i,name:job,run_id:6000+i,run_attempt:1,head_sha:source,status:'completed',conclusion:'success'}
    }));
    const mergeCommit = {sha:merge,tree:{sha:tree},parents:[{sha:base},{sha:source}]};
    const state = {env,event,pr,comment,ci,dispatch,mergeCommit,calls:[],extra:[],hook:()=>undefined};
    async function read(p,raw) {
      const override = state.hook(p);
      if (override !== undefined) return override;
      if (p === '/actions/runs/5401') return dispatch;
      if (p === '/pulls/2047') return pr;
      if (p.startsWith('/pulls?state=open')) return [pr,...state.extra];
      if (p === '/issues/comments/900') return comment;
      if (p === '/git/commits/'+merge) return mergeCommit;
      if (p === '/git/commits/'+source) return {sha:source,tree:{sha:tree}};
      for (const [index,[file]] of workflows.entries()) {
        const {run,job} = ci[index];
        if (p === '/actions/workflows/'+file+'/runs?head_sha='+source+'&event=pull_request&per_page=100')
          return {total_count:1,workflow_runs:[run]};
        if (p === '/actions/runs/'+run.id+'/jobs?filter=latest&per_page=100') return {total_count:1,jobs:[job]};
      }
      return f.api('GET',R.API_ROOT + p,undefined,raw);
    }
    const fetchImpl = async (url,options) => {
      assert.equal(options.method || 'GET','GET');
      assert.equal(options.redirect,'error');
      const prefix = 'https://api.github.com'+R.API_ROOT;
      assert.ok(url.startsWith(prefix+'/'));
      const p = url.slice(prefix.length);
      state.calls.push(p);
      const value = await read(p,options.headers.Accept === 'application/vnd.github.raw+json');
      return new Response(JSON.stringify(value));
    };
    const api = R.makeReadApi(env.GITHUB_TOKEN,fetchImpl);
    state.fetchImpl = fetchImpl;
    state.authorize = () => authorize({api,env,event,fetchImpl});
    return state;
  }

  return {setup,f};
}

async function main() {
  const {setup,f} = await admissionFixture();
  const activation = setup();
  const result = await activation.authorize();
  assert.deepEqual(result.record,f.record);
  assert.deepEqual(result.publisher,{action:'activate',pr:2047,base,source,merge,version,slot,branch,run_id:'5401',
    expires_at:R.iso(() => Date.parse(created)+1800000),body_sha256:R.digest(activation.pr.body),record_sha256:R.digest(f.record),
    ci:['regression','guard','screenshots'].map((name,i)=>({name,run:6000+i,attempt:1,job:800+i}))});
  assert.deepEqual(await activation.authorize(),result);
  assert.ok(!JSON.stringify(result).includes('synthetic'));
  // The route itself cannot be rerun. A fresh successful CI retry is
  // usable only with its own successful aggregate from the latest jobs list.
  const rerun = setup();
  rerun.ci[0].run.run_attempt = rerun.ci[0].job.run_attempt = 2;
  rerun.ci[0].job.id = 905;
  assert.deepEqual((await rerun.authorize()).publisher.ci[0],{name:'regression',run:6000,job:905,attempt:2});
  const back = setup();
  back.event.inputs.action = 'rollback';
  back.env.GITHUB_RUN_ID = '5402';
  back.dispatch.id = 5402;
  back.hook = p => p === '/actions/runs/5402' ? back.dispatch : undefined;
  const restored = await back.authorize();
  assert.deepEqual(restored.publisher,{...result.publisher,action:'rollback',run_id:'5402'});

  const wrongInstallation = kind => {
    const record = R.clone(f.record);
    record.repository_release.kind = kind;
    const bytes = Buffer.from(R.wire(record));
    return {type:'file',path:R.RECORD_PATH,encoding:'base64',sha:R.gitBlob(bytes),size:bytes.length,
      content:bytes.toString('base64')};
  };
  const negatives = [
    [s => {
      s.event.inputs.slot_id = '648';
      s.comment.id = 648;
      s.pr.body = s.pr.body.replace('900','648');
      s.hook = p => p === '/issues/comments/648' ? s.comment : undefined;
    }, 'manager3_previous_slot'],
    [s => s.event.sender.id++, 'manager3_dispatch'],
    [s => s.env.GITHUB_RUN_ATTEMPT = '2', 'manager3_dispatch'],
    [s => s.env.GITHUB_REPOSITORY_ID = '1', 'manager3_dispatch'],
    [s => s.env.GITHUB_WORKFLOW_REF = R.REPOSITORY+'/'+R.DEPLOY+'@refs/heads/main','untrusted_workflow'],
    [s => s.dispatch.triggering_actor.id++,'manager3_operator'],
    [s => s.dispatch.status = 'queued','workflow_not_active'],
    [s => s.dispatch.created_at = R.iso(() => Date.now()-1800001),'manager3_command_expired'],
    [s => s.event.inputs.slot_updated_at = R.iso(() => Date.now()),'manager3_command_expired'],
    [s => s.event.inputs.pr_number = 2047,'manager3_inputs'],
    [s => s.event.inputs.extra = 'ignored','manager3_inputs'],
    [s => s.event.inputs.version = 'bundled','manager3_inputs'],
    [s => s.event.inputs.action = 'install','manager3_inputs'],
    [s => s.event.inputs.core_sha = source,'manager3_inputs'],
    [s => s.pr.state = 'closed','manager3_pr'],
    [s => s.pr.mergeable_state = 'blocked','manager3_pr'],
    [s => s.pr.draft = true,'manager3_pr'],
    [s => s.pr.head.sha = tree,'manager3_pr'],
    [s => s.pr.base.sha = tree,'manager3_pr'],
    [s => s.pr.body = '', 'invalid_publisher_binding'],
    [s => s.comment.user.id++, 'foreign_record'],
    [s => s.comment.id++, 'foreign_record'],
    [s => s.comment.updated_at = created, 'record_changed'],
    [s => s.comment.body = 'PR2047: установлено, выпуск свободен','manager3_released'],
    [s => s.comment.body = 'PR2048: выпуск занят','record_changed'],
    [s => s.mergeCommit.parents.reverse(),'manager3_merge'],
    [s => s.mergeCommit.tree.sha = merge,'manager3_merge'],
    [s => s.ci[1].run.pull_requests[0].base.sha = tree,'manager3_ci_binding'],
    [s => s.ci[2].run.pull_requests[0].number++,'manager3_ci_binding'],
    [s => s.ci[1].run.head_sha = tree,'untrusted_workflow_run'],
    [s => s.ci[0].run.event = 'push','untrusted_workflow_run'],
    [s => s.ci[0].run.conclusion = 'failure','producer_not_successful'],
    [s => s.ci[1].job.run_attempt++,'manager3_ci_job'],
    [s => s.ci[2].job.conclusion = 'skipped','manager3_ci_job'],
    [s => s.hook = p => p.includes('/workspace-v2-visual-qa.yml/') ? {total_count:0,workflow_runs:[]} : undefined,
      'manager3_ci_origin'],
    [s => s.hook = p => p.includes('/regression-tests.yml/') ? {total_count:2,workflow_runs:[s.ci[0].run]} : undefined,
      'manager3_ci_inventory'],
    [s => s.hook = p => p.startsWith('/contents/deploy_status.json?') ? wrongInstallation('application_unchanged') : undefined,
      'manager3_installation'],
    [s => s.hook = p => {
      if (p.startsWith('/pulls?state=open')) s.comment.updated_at = created;
    }, 'publisher_changed'],
    [s => s.hook = p => {
      if (p.startsWith('/pulls?state=open')) s.pr.merge_commit_sha = tree;
    }, 'manager3_changed'],
    [s => s.hook = p => {
      if (p.startsWith('/pulls?state=open')) s.dispatch.created_at = R.iso(() => Date.now()-1800001);
    }, 'manager3_command_expired'],
    [s => {
      const start = R.iso(() => Date.now()-300000);
      s.event.inputs.slot_updated_at = created;
      s.pr.body = s.pr.body.replace(acquired,created);
      s.comment.updated_at = created;
      const marker = {base,head:source,kind:'product',started_at:start,expires_at:R.iso(() => Date.now()+300000)};
      s.extra.push({...s.pr,number:2048,body:'<!-- anytour-release-priority:v1 '+JSON.stringify(marker)+' -->'});
    },'manager3_priority'],
    [s => s.hook = p => p === '/git/ref/heads/main' ? {object:{sha:source}} : undefined,'main_changed']
  ];
  for (const [change,code] of negatives) {
    const s = setup();
    change(s);
    await assert.rejects(s.authorize(),{code},String(change));
  }
  await require('./manager3_operation_cases')({setup,result,f});
  await require('./manager3_observed_2079_cases')();
  await require('./manager3_reconciled_2087_cases')();
  await require('./manager3_returned_2100_cases')();
  await require('./manager3_history_windows')({setup,result});
  await require('./manager3_rotation_cases')({setup,result});
  await require('./manager3_ui_verify_cases')({f,result});
  await require('./manager3_skipped_tail')();
  await require('./manager3_app_close_cases')({setup,result});
  require('node:child_process').execFileSync(process.execPath,[require.resolve('./manager3_archive_read_cases')],
    {stdio:'inherit',timeout:30000});
  require('node:child_process').execFileSync(process.execPath,[require.resolve('./manager3_archive_across_app_cases')],
    {stdio:'inherit',timeout:30000});
  require('node:child_process').execFileSync(process.execPath,[require.resolve('./manager3_archive_terminal_cases')],
    {stdio:'inherit',timeout:30000});
  require('node:child_process').execFileSync(process.execPath,[require.resolve('./manager3_prewrite_cases')],
    {stdio:'inherit',timeout:90000});
  console.log('Manager3 APP admission passed, including '+negatives.length+' refusals');
}

module.exports = {admissionFixture};
if (require.main===module) main().catch(error=>{console.error(error);process.exitCode=1;});
