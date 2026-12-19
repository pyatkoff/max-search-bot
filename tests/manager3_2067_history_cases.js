'use strict';

const assert = require('node:assert/strict');
const R = require('../tools/deployment_release');
const A = require('../tools/manager3_app_admission');
const {originalFailure} = require('../tools/manager3_2067_history');

function fixture() {
  const base = '1ac8d1e730470dd1454a61ae138677706f82e75d';
  const repo = {id:1342493152,full_name:R.REPOSITORY};
  const common = {head_sha:base,head_branch:'main',run_attempt:1,repository:repo,head_repository:repo,
    actor:{id:A.OWNER},triggering_actor:{id:A.OWNER},status:'completed'};
  const parent = {...common,id:49696262569,workflow_id:454798596,path:A.ROUTE,event:'workflow_dispatch',
    display_title:'m3-ui:v1:publish:6930365076:2026-12-16T01:49:52Z',name:'Manager3 interface request',
    created_at:'2026-12-16T01:50:32Z',updated_at:'2026-12-16T01:52:50Z',conclusion:'success'};
  const failed = {...common,id:49696595073,workflow_id:404979772,path:R.CLOSER,event:'workflow_run',
    display_title:'m3-return:v1:49696262569:1',created_at:'2026-12-16T01:52:52Z',
    updated_at:'2026-12-16T01:53:03Z',conclusion:'failure'};
  const step = (number,name,conclusion='success')=>({number,name,conclusion,status:'completed'});
  const steps = [step(1,'Set up job'),step(2,'Checkout exact installed release tools without persisted credentials'),
    step(3,'Prepare the exact release proof before terminal publication','failure'),
    step(4,R.TERMINAL_BINDING_STEP,'skipped'),step(5,R.TERMINAL_STEP,'skipped'),
    step(10,'Post Checkout exact installed release tools without persisted credentials'),step(11,'Complete job')];
  const job = (id,name,run,conclusion)=>({id,name,run_id:run.id,run_attempt:1,head_sha:base,status:'completed',
    conclusion,steps:[]});
  const jobs = [{...job(153083282266,'release-slot',failed,'failure'),steps,runner_id:1000381975},
    job(153083336459,'release-slot-recovery',failed,'skipped'),job(153083362475,'configure',failed,'skipped')];
  const publication = [job(153082177148,'prepare',parent,'success'),
    job(153082680955,'manager3-interface',parent,'success')];
  const zip = {id:16952872964,name:'manager3-confirmed-49696262569',expired:false,
    digest:'sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848',
    workflow_run:{id:parent.id,head_sha:base,head_branch:'main'}};
  const list = (key,rows)=>({total_count:rows.length,[key]:rows});
  const paths = new Map();
  for (const [run,rows,archives] of [[parent,publication,[zip]],[failed,jobs,[]]]) {
    const path = R.API_ROOT+'/actions/runs/'+run.id;
    paths.set(path,run);
    paths.set(path+'/attempts/1/jobs?per_page=100',list('jobs',rows));
    paths.set(path+'/artifacts?per_page=100',list('artifacts',archives));
    paths.set(R.API_ROOT+'/actions/runs?head_sha='+base+'&event='+run.event+'&per_page=40',
      list('workflow_runs',[R.clone(run)]));
  }
  const api = async (method,path)=>{
    assert.equal(method,'GET');
    assert.ok(paths.has(path),path);
    return paths.get(path);
  };
  const log = ['2026-12-16T01:53:00.7634288Z manager3_return=unconfirmed reconcile original attempt; do not retry unknown',
    '2026-12-16T01:53:00.7712433Z ##[error]Process completed with exit code 1.'];
  api.jobLog = async id=>{ assert.equal(id,153083282266); return log.join('\r\n'); };
  return {api,parent,failed,jobs,steps,publication,zip,log,
    inventory:paths.get(R.API_ROOT+'/actions/runs?head_sha='+base+'&event=workflow_run&per_page=40'),
    artifacts:paths.get(R.API_ROOT+'/actions/runs/'+failed.id+'/artifacts?per_page=100')};
}

async function logReader() {
  const calls = [];
  const read = R.makeReadApi('fixture',async (url,options)=>{
    calls.push([options.method,url,options.redirect]);
    return {ok:false,status:404};
  });
  const denied = error=>error instanceof R.Refusal && error.code==='untrusted_terminal_log';
  for (const id of [153083282265,153083282267,153083336459,153083362475,'153083282266'])
    await assert.rejects(read.jobLog(id),denied);
  assert.equal(calls.length,0);
  await assert.rejects(read.jobLog(153083282266),error=>error instanceof R.Refusal && error.code==='api_http_404');
  assert.deepEqual(calls,[['GET','https://api.github.com'+R.API_ROOT+'/actions/jobs/153083282266/logs','manual']]);
}

async function cases() {
  await logReader();
  const {api,zip} = fixture();
  assert.deepEqual(await originalFailure(api),{phase:'preparation_failed',closer:49696595073,
    job:153083282266,terminal:'skipped',parent:49696262569,artifact:zip.id,digest:zip.digest});
  const changes = [
    x=>x.parent.run_attempt++, x=>x.parent.triggering_actor.id++, x=>x.parent.updated_at=x.parent.created_at,
    x=>x.failed.conclusion='success', x=>x.failed.run_attempt++, x=>x.failed.id++,
    x=>x.inventory.total_count++, x=>x.inventory.workflow_runs[0].head_sha='f'.repeat(40),
    x=>{ x.inventory.total_count++; x.inventory.workflow_runs.push({...x.failed,id:123}); },
    x=>x.jobs[0].runner_id=null, x=>x.jobs[0].id++, x=>x.jobs[1].steps.push(x.steps[0]),
    x=>x.jobs[2].conclusion='success', x=>x.jobs[1].name='configure',
    x=>x.steps[2].conclusion='success', x=>x.steps[3].conclusion='failure',
    x=>x.steps[4].conclusion='failure', x=>x.steps[4].conclusion='success',
    x=>x.steps[4].status='in_progress', x=>x.steps[3].name+='a'.repeat(64),
    x=>x.steps.pop(), x=>x.steps.reverse(), x=>x.steps.push(x.steps[4]),
    x=>{ x.artifacts.total_count++; x.artifacts.artifacts.push(x.zip); },
    x=>x.publication[0].id++, x=>x.publication[1].conclusion='failure',
    x=>x.zip.id++, x=>x.zip.expired=true, x=>x.zip.workflow_run.id++,
    x=>x.zip.digest='sha256:'+'a'.repeat(64), x=>x.log.pop(), x=>x.log.push(x.log[0]),
    x=>x.log[0]+=' changed', x=>delete x.api.jobLog
  ];
  for (const change of changes) {
    const f = fixture();
    change(f);
    await assert.rejects(originalFailure(f.api),error=>error instanceof R.Refusal ||
      error.code==='configuration_unconfirmed' || error.code==='incomplete_job_steps',String(change));
  }
  console.log('Manager3 #2067 historical failure checked, including '+changes.length+' refusals');
}

module.exports = cases;
if (require.main===module) cases().catch(error=>{console.error(error);process.exitCode=1;});
