'use strict';

const {REPOSITORY, API_ROOT, PREFIX, requireValue, sha, positive, runIdentity, boundedList,
  readRecord, resolveCurrent, makeReadApi, readJson, outputs} = require('./deployment_release');

async function qwenArchiveRunContext({env,event,api}) {
  const workflow=PREFIX+'publish-conversation-diagnostics.yml', source=env.GITHUB_SHA;
  const branch='ops/qwen-archive-context-'+source, ref='refs/heads/'+branch;
  const owner='pyatkoff', ownerId=226193297, repositoryId=1342493152;
  const workflowRef=REPOSITORY+'/'+workflow+'@';
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&env.GITHUB_EVENT_NAME==='create'
    &&env.GITHUB_REF===ref&&env.GITHUB_JOB==='publish'&&env.GITHUB_RUN_ATTEMPT==='1'
    &&[workflowRef+ref,workflowRef+'refs/heads/main'].includes(env.GITHUB_WORKFLOW_REF)
    &&env.GITHUB_ACTOR===owner&&env.GITHUB_TRIGGERING_ACTOR===owner
    &&sha(source)&&positive(env.GITHUB_RUN_ID)
    &&event?.repository?.full_name===REPOSITORY&&event.repository.id===repositoryId
    &&event.ref_type==='branch'&&event.ref===branch
    &&event.sender?.id===ownerId&&event.sender.login===owner,'untrusted_qwen_archive_launch');
  const c={sha:source,id:String(env.GITHUB_RUN_ID),attempt:1,event:'create',workflow,job:'publish'};
  const branchPath=API_ROOT+'/git/ref/heads/'+branch;
  requireValue((await api('GET',API_ROOT+'/git/ref/heads/main'))?.object?.sha===source
    &&(await api('GET',branchPath))?.object?.sha===source,'qwen_archive_source_changed');
  const run=await api('GET',API_ROOT+'/actions/runs/'+c.id);
  runIdentity(run,{id:c.id,attempt:1,head:source,workflow,event:'create',completed:false,branch});
  requireValue(['queued','in_progress'].includes(run.status)&&run.repository?.id===repositoryId
    &&run.head_repository?.id===repositoryId&&run.actor?.id===ownerId
    &&run.triggering_actor?.id===ownerId,'qwen_archive_run_not_active');
  const jobs=boundedList(await api('GET',API_ROOT+'/actions/runs/'+c.id+'/attempts/1/jobs?per_page=100'),
    'jobs','qwen_archive_job_inventory_incomplete');
  requireValue(jobs.length===1&&jobs[0].name===c.job&&jobs[0].run_id===run.id
    &&jobs[0].run_attempt===1&&jobs[0].head_sha===source&&jobs[0].status==='in_progress'
    &&jobs[0].conclusion===null&&positive(jobs[0].runner_id),'qwen_archive_job_not_active');
  const runs=boundedList(await api('GET',API_ROOT+'/actions/workflows/'+workflow.slice(PREFIX.length)
    +'/runs?branch='+encodeURIComponent(branch)+'&event=create&per_page=100'),
    'workflow_runs','qwen_archive_run_inventory_incomplete');
  requireValue(runs.length===1&&String(runs[0].id)===c.id,'qwen_archive_replay_forbidden');
  return c;
}


async function resolveArchiveLaunch({env,event,api}) {
  const c=await qwenArchiveRunContext({env,event,api}),location=await readRecord(api);
  const result=await resolveCurrent(api,c,location);
  requireValue(result.ready&&result.perform_actions&&result.application_sha===c.sha,'release_pending');
  const current=await readRecord(api);
  requireValue(current.blob===location.blob&&current.record_digest===location.record_digest,'deployment_result_changed');
  const branch=env.GITHUB_REF.slice('refs/heads/'.length);
  requireValue((await api('GET',API_ROOT+'/git/ref/heads/main'))?.object?.sha===c.sha
    &&(await api('GET',API_ROOT+'/git/ref/heads/'+branch))?.object?.sha===c.sha,'qwen_archive_source_changed');
  return result;
}

module.exports={qwenArchiveRunContext};
if(require.main===module){
  (async()=>{
    const env=process.env,event=readJson(env.GITHUB_EVENT_PATH),api=makeReadApi(env.GITHUB_TOKEN);
    outputs(await resolveArchiveLaunch({env,event,api}));
  })().catch(error=>{
    process.stderr.write(String(error.message)+'\n');
    process.exitCode=1;
  });
}
