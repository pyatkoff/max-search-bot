'use strict';

// Offline projection of #2079, attempt 1. Only fields read by the two guards.
// Preserve the native step numbers and spellings independently of production constants.
const assert = require('node:assert/strict');
const R = require('../tools/deployment_release');
const ops = require('../tools/manager3_operation_state');
const repo = {id:1342493152, full_name:'pyatkoff/max-search-bot'};
const actor = {id:226193297};
const binding = {comment_id:6930365076, owner_id:actor.id};
const run = {
  id:49875425629, run_attempt:1, event:'workflow_dispatch', head_branch:'main',
  head_sha:'e61003f122740cf748f3de064f15a00a763c8f7d', path:'.github/workflows/manager3-ui-route.yml',
  repository:repo, head_repository:repo, actor, triggering_actor:actor,
  display_title:'m3-ui:v2:publish:6930365076:2026-12-16T18:43:27Z',
  created_at:'2026-12-16T18:43:56Z', updated_at:'2026-12-16T18:46:14Z',
  status:'completed', conclusion:'failure'
};
const step = (number,name,conclusion='success') => ({number,name,conclusion,status:'completed'});
const checkout = 'Run actions/checkout@v4';
const setup = [step(1,'Set up job'),step(2,checkout),step(3,checkout)];
const finish = n => [step(n,'Post '+checkout),step(n+1,'Post '+checkout),step(n+2,'Complete job')];
const jobs = [
  {id:153696656291,name:'prepare',conclusion:'success',steps:[...setup,
    step(4,'Check APP authority and rehearse both directions before the shared window'),...finish(7)]},
  {id:153697323691,name:'manager3-interface',conclusion:'failure',steps:[...setup,
    step(4,'Recheck Manager3 admission before server access'),
    step(5,'Revalidate and switch the installed Manager3 interface','failure'),
    step(6,'Preserve the Manager3 result','failure'),
    step(7,'Read back the original Manager3 archive —  — ','skipped'),...finish(13)]}
].map(job=>({...job,run_id:run.id,run_attempt:1,head_sha:run.head_sha,status:'completed'}));

async function checkHistory() {
  const later = {...run,id:run.id+1,created_at:'2026-12-16T19:14:02Z',updated_at:'2026-12-16T19:14:10Z',
    display_title:'m3-ui:v2:publish:6930365076:2026-12-16T19:14:00Z'};
  // Synthetic control only. Admission fails and the entire channel is explicitly skipped.
  const control = structuredClone(jobs);
  for (const job of control) { job.run_id=later.id; job.id+=10; }
  control[1].steps[3].conclusion='failure';
  control[1].steps[4].conclusion=control[1].steps[5].conclusion='skipped';
  const context = {baseSha:run.head_sha,publisher:{...binding,updated_at:'2026-12-16T19:15:00Z'}};
  const list = (key,rows) => ({total_count:rows.length,[key]:structuredClone(rows)});
  const root = R.API_ROOT+'/actions/runs/';
  for (const archives of [[],[{id:1}]]) {
    const api = async(method,url) => {
      assert.equal(method,'GET');
      if (url===root+run.id+'/attempts/1/jobs?per_page=100') return list('jobs',jobs);
      if (url===root+later.id+'/attempts/1/jobs?per_page=100') return list('jobs',control);
      if (url===root+run.id+'/artifacts?per_page=100') return list('artifacts',archives);
      if (url===root+later.id+'/artifacts?per_page=100') return list('artifacts',[]);
      assert.fail('unexpected request '+url);
    };
    const app = rows => ops.inspect(api,rows,context,binding,{});
    const ui = rows => ops.withoutCleanRefusals(api,rows,binding.comment_id);
    assert.deepEqual(await app([later]),[{run:later.id,state:'no_write'}]);
    assert.deepEqual(await ui([later]),[]);
    for (const rows of [[run],[later,run],[run,later]]) {
      for (const read of [app,ui]) await assert.rejects(read(rows),{code:'manager3_write_unknown'});
    }
  }
  console.log('PASS #2079 on both readers, expired grant, either order, clean control and stray archive');
}

module.exports = checkHistory;
if (require.main===module) checkHistory().catch(error=>{console.error(error);process.exitCode=1;});
