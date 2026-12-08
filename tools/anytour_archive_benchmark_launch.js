'use strict';

const R = require('./deployment_release');
const {setTimeout: delay} = require('node:timers/promises');

async function verifyOriginalRun(get, branch, run, wait = delay) {
  // The direct run endpoint can be ready before GitHub indexes its branch.
  const path = '/actions/runs?branch=' + encodeURIComponent(branch) + '&event=create&per_page=100';
  for (let attempt = 0; attempt < 8; attempt++) {
    const inventory = R.boundedList(await get(path), 'workflow_runs', 'archive_pilot_run_inventory_incomplete');
    const runs = inventory.filter(candidate => candidate.workflow_id === run.workflow_id);
    if (runs.length) {
      R.requireValue(runs.length === 1 && runs[0].id === run.id
        && runs[0].head_sha === run.head_sha && runs[0].head_branch === branch
        && runs[0].event === 'create' && runs[0].run_attempt === 1, 'archive_pilot_repeat_forbidden');
      return;
    }
    if (attempt < 7) await wait(2000);
  }
  R.requireValue(false, 'archive_pilot_run_not_indexed');
}

async function resolvePilotLaunch(env, event, api) {
  const workflow = R.PREFIX + 'anytour-archive-jsonl-pilot.yml';
  const source = env.GITHUB_SHA;
  const branch = 'ops/anytour-archive-jsonl-pilot-' + source;
  const ref = 'refs/heads/' + branch;
  const ownerId = 226193297;
  const repositoryId = 1342493152;
  const workflowRef = R.REPOSITORY + '/' + workflow + '@';
  R.requireValue(env.GITHUB_REPOSITORY === R.REPOSITORY && env.GITHUB_EVENT_NAME === 'create'
    && env.GITHUB_REF === ref && env.GITHUB_JOB === 'pilot' && env.GITHUB_RUN_ATTEMPT === '1'
    && [workflowRef + ref, workflowRef + 'refs/heads/main'].includes(env.GITHUB_WORKFLOW_REF)
    && R.sha(source) && R.positive(env.GITHUB_RUN_ID)
    && env.GITHUB_ACTOR === 'pyatkoff' && env.GITHUB_TRIGGERING_ACTOR === 'pyatkoff'
    && event?.repository?.full_name === R.REPOSITORY && event.repository.id === repositoryId
    && event.ref_type === 'branch' && event.ref === branch
    && event.sender?.id === ownerId && event.sender.login === 'pyatkoff', 'untrusted_archive_pilot_launch');

  const get = path => api('GET', R.API_ROOT + path);
  const verifyRefs = async () => {
    R.requireValue((await get('/git/ref/heads/main'))?.object?.sha === source
      && (await get('/git/ref/heads/' + branch))?.object?.sha === source, 'archive_pilot_source_changed');
  };
  await verifyRefs();
  const id = String(env.GITHUB_RUN_ID);
  const run = await get('/actions/runs/' + id);
  R.runIdentity(run, {id, attempt: 1, head: source, workflow, event: 'create', completed: false, branch});
  R.requireValue(['queued', 'in_progress'].includes(run.status) && run.repository?.id === repositoryId
    && run.head_repository?.id === repositoryId && run.actor?.id === ownerId
    && run.triggering_actor?.id === ownerId && R.positive(run.workflow_id), 'archive_pilot_run_not_active');
  const jobs = R.boundedList(await get('/actions/runs/' + id + '/attempts/1/jobs?per_page=100'),
    'jobs', 'archive_pilot_job_inventory_incomplete');
  R.requireValue(jobs.length === 1 && jobs[0].name === 'pilot' && jobs[0].run_id === run.id
    && jobs[0].run_attempt === 1 && jobs[0].head_sha === source && jobs[0].status === 'in_progress'
    && jobs[0].conclusion === null && R.positive(jobs[0].runner_id), 'archive_pilot_job_not_active');
  await verifyOriginalRun(get, branch, run);

  const location = await R.readRecord(api);
  const result = await R.resolveCurrent(api, {sha: source, id, attempt: 1, event: 'create', workflow, job: 'pilot'}, location);
  R.requireValue(result.ready && result.perform_actions && result.application_sha === source, 'archive_pilot_release_pending');
  const fresh = await R.readRecord(api);
  R.requireValue(fresh.blob === location.blob && fresh.record_digest === location.record_digest,
    'archive_pilot_release_changed');
  await verifyRefs();
  return result;
}

module.exports = {verifyOriginalRun};

if (require.main === module) {
  const env = process.env;
  resolvePilotLaunch(env, R.readJson(env.GITHUB_EVENT_PATH), R.makeReadApi(env.GITHUB_TOKEN))
    .then(R.outputs)
    .catch(error => {
      process.stderr.write(String(error.message) + '\n');
      process.exitCode = 1;
    });
}
