'use strict';

// Read-only APP decision. The caller independently verifies the interface diff,
// package bytes, active state and journal, and repeats admission before writing.
const R = require('./deployment_release');
const {recordState} = require('./release_slot_close');
const {runGuard} = require('./release_priority');
const check = R.requireValue;
const REPO = 1342493152, OWNER = 226193297;
const ROUTE = R.PREFIX + 'manager3-ui-route.yml';
const COMMAND_TTL_MS = 30 * 60 * 1000;
const INPUTS = ['action','pr_number','source_sha','core_sha','version','slot_id','slot_updated_at'];
const rotation = action => action === 'publish' || action === 'restore' || action === 'retire';
const version = value => typeof value === 'string' && /^[a-f0-9]{64}-[a-f0-9]{64}$/.test(value);
const CI = [
  ['regression-tests.yml', 'Regression tests', 'regression'],
  ['retired-domain-guard.yml', 'Retired domain guard', 'guard'],
  ['workspace-v2-visual-qa.yml', 'Workspace V2 visual QA', 'screenshots']
];
const repository = r => r?.id === REPO && r.full_name === R.REPOSITORY;
const id = n => Number.isSafeInteger(n) && n > 0;

function request(env, event) {
  check(env.GITHUB_EVENT_NAME === 'workflow_dispatch' && env.GITHUB_RUN_ATTEMPT === '1'
    && env.GITHUB_REPOSITORY_ID === String(REPO) && env.GITHUB_ACTOR_ID === String(OWNER)
    && repository(event?.repository) && event.sender?.id === OWNER
    && ['main','refs/heads/main'].includes(event.ref), 'manager3_dispatch');
  check(R.object(event.inputs),'manager3_inputs');
  const {grant_at,...fields} = event.inputs;
  const input = inputs(fields,env.GITHUB_SHA,env.GITHUB_WORKFLOW_SHA);
  if (grant_at !== undefined) {
    check(rotation(input.action) && R.stamp(grant_at) && grant_at > input.slot.updated_at, 'manager3_operation_grant');
    input.slot.grant_at = grant_at;
  }
  return input;
}

function inputs(i, base, workflow) {
  const independent = rotation(i?.action);
  const hasPrevious = R.object(i) && Object.hasOwn(i,'previous');
  // The optional workflow input can be absent or empty for a legacy pair.
  // Never add it to a legacy publisher, whose digest is already in receipts.
  check(R.object(i) && Object.keys(i).length === INPUTS.length + Number(hasPrevious)
    && INPUTS.every(k => Object.hasOwn(i,k) && typeof i[k] === 'string')
    && (independent
      ? hasPrevious && i.previous !== i.version && (i.previous === 'bundled' || version(i.previous))
      : ['activate','rollback'].includes(i.action) && (!hasPrevious || i.previous === ''))
    && R.positive(i.pr_number) && R.positive(i.slot_id)
    && R.stamp(i.slot_updated_at) && R.sha(i.core_sha) && i.core_sha === base
    && i.core_sha === workflow && R.sha(i.source_sha) && i.source_sha !== i.core_sha
    && version(i.version)
    && (i.action !== 'retire' || (i.previous !== 'bundled' && i.previous.slice(65) !== i.version.slice(65))),
    'manager3_inputs');
  return {action:i.action, pr:Number(i.pr_number), base:i.core_sha, source:i.source_sha, version:i.version,
    ...(independent ? {previous:i.previous} : {}),
    slot:{comment_id:Number(i.slot_id), owner_id:OWNER, updated_at:i.slot_updated_at}};
}

async function command(api, env, event, input) {
  // Check the manual route itself, never a downstream APP verification run.
  const {run,id:run_id} = await R.sourceContext(env,event,api,ROUTE);
  check(repository(run.repository) && repository(run.head_repository)
    && run.actor?.id === OWNER && run.triggering_actor?.id === OWNER, 'manager3_operator');
  const history = require('./manager3_app_history');
  const authority = history.origin(run,input.slot);
  if (rotation(input.action)) {
    history.ownerRun(run,input.base,input.action,input.slot,false);
    await history.checkRequest(api,{publisher:{...input,...authority}});
  }
  // Expire each command, never the publisher. A later rollback must arrive
  // on a new dispatch and independently prove the same active acquisition.
  const start = Date.parse(run.created_at), now = Date.now();
  if (input.slot.grant_at) check(input.slot.grant_at <= run.created_at &&
    now < Date.parse(authority.expires_at),'manager3_grant_expired');
  check(input.slot.updated_at <= run.created_at && start <= now && now < start + COMMAND_TTL_MS,
    'manager3_command_expired');
  return {run_id, expires_at:authority.expires_at};
}

async function current(get, input, closure) {
  const {pr,base,source,slot} = input;
  const p = await get('/pulls/' + pr);
  check(p?.number === pr && p.state === 'open' && p.draft === false && p.merged === false
    && p.mergeable === true && p.mergeable_state === 'clean' && R.sha(p.merge_commit_sha)
    && p.base?.ref === 'main' && p.base.sha === base && repository(p.base.repo)
    && p.head?.sha === source && repository(p.head.repo) && typeof p.head.ref === 'string' && p.head.ref
    && ['OWNER','MEMBER','COLLABORATOR'].includes(p.author_association)
    && typeof p.body === 'string' && p.body.length <= 65536, 'manager3_pr');
  const binding = {...slot,active:'PR' + pr + ': выпуск занят',released:'PR' + pr + ': установлено, выпуск свободен'};
  const row = await get('/issues/comments/' + slot.comment_id);
  if (slot.grant_at) require('./manager3_operation_state').validateGrant(p,input,row,closure);
  else check(recordState(row,binding) === 'active','manager3_released');
  // Legacy leases use release-slot-close:v1. Independent commands pin the whole PR body above.
  const server = p.head.ref.startsWith('server/m3-');
  const grants = p.body.split(/\r?\n/).filter(line=>line.includes('manager3-server:'));
  if (server) {
    check(slot.grant_at && rotation(input.action) && p.user?.id===OWNER && grants.length===1 &&
      grants[0]==='<!-- manager3-server:v1 '+source+' -->','manager3_server_binding');
  } else check(grants.length===0,'manager3_server_binding');
  return {merge:p.merge_commit_sha,branch:p.head.ref,body_sha256:R.digest(p.body),...(server?{server:true}:{})};
}

async function checks(get, {base,source,pr}, {branch}) {
  const results = [];
  for (const [file,name,job] of CI) {
    // Select by PR head, not the caller SHA. Never take the first green run
    // from an ambiguous list or mix the latest run with an earlier job.
    const page = await get('/actions/workflows/' + file + '/runs?head_sha=' + source + '&event=pull_request&per_page=100');
    const runs = R.boundedList(page,'workflow_runs','manager3_ci_inventory');
    check(runs.length === 1, 'manager3_ci_origin');
    const [run] = runs;
    R.runIdentity(run,{id:run.id,attempt:run.run_attempt,head:source,branch,workflow:R.PREFIX+file,event:'pull_request'});
    const links = run.pull_requests;
    check(id(run.id) && id(run.workflow_id) && id(run.run_attempt) && run.name === name
      && repository(run.repository) && repository(run.head_repository)
      && Array.isArray(links) && links.length === 1 && links[0].number === pr
      && links[0].base?.ref === 'main' && links[0].base.sha === base && links[0].base.repo?.id === REPO
      && links[0].head?.ref === branch && links[0].head.sha === source && links[0].head.repo?.id === REPO,
    'manager3_ci_binding');
    const jobs = R.boundedList(await get('/actions/runs/' + run.id + '/jobs?filter=latest&per_page=100'),
      'jobs','manager3_ci_jobs');
    const matches = jobs.filter(j => j.name === job);
    check(jobs.every(j => id(j.id) && j.run_id === run.id && j.head_sha === source
        && j.status === 'completed' && ['success','skipped'].includes(j.conclusion))
      && matches.length === 1 && matches[0].run_attempt === run.run_attempt
      && matches[0].conclusion === 'success', 'manager3_ci_job');
    results.push({name:job,run:run.id,attempt:run.run_attempt,job:matches[0].id});
  }
  return results;
}

async function authorize({api,env,event,fetchImpl=fetch,beforeGuard}) {
  const input = request(env,event);
  return review({api,env,fetchImpl,input,beforeGuard,dispatch:() => command(api,env,event,input)});
}

// The release-slot job is a different workflow. Verify its own native context
// and completed parent instead of simulating a dispatch in the metadata job.
async function review({api,env,fetchImpl,input,beforeGuard,dispatch}) {
  const {base,source,pr,slot} = input;
  const get = path => api('GET',R.API_ROOT + path);
  const origin = await dispatch();
  const initial = slot.grant_at ? await R.readRecord(api) : null;
  const pull = await current(get,input,initial?.record.repository_release.closure);
  const merge = await get('/git/commits/' + pull.merge);
  const head = await get('/git/commits/' + source);
  check(merge?.sha === pull.merge && Array.isArray(merge.parents) && merge.parents.length === 2
    && merge.parents[0].sha === base && merge.parents[1].sha === source
    && head?.sha === source && R.sha(head.tree?.sha) && head.tree.sha === merge.tree?.sha,'manager3_merge');
  const location = await R.readRecord(api);
  if (initial) check(initial.blob === location.blob && initial.record_digest === location.record_digest,'manager3_changed');
  const release = location.record.repository_release;
  check(release?.kind === 'installed' && release.phase === 'pending_terminal'
    && release.release?.event === 'push' && location.record.sha === base,'manager3_installation');
  const previous = release.closure.binding;
  check(previous.comment_id === slot.comment_id && previous.owner_id === slot.owner_id
    && previous.pr !== pr && previous.updated_at < slot.updated_at
    && release.closure.expected_terminal === R.terminalBody('installed',previous.pr),'manager3_previous_slot');
  const accepted = await R.resolveCurrent(api,{sha:base},location);
  check(accepted.ready === true && accepted.kind === 'installed' && accepted.repository_sha === base
    && accepted.application_sha === base && accepted.perform_actions === true,'manager3_core');
  const ci = await checks(get,input,pull);
  const candidate = {record:location.record,publisher:{...input,...pull,...origin,ci,record_sha256:location.record_digest}};
  // Artifact reads can be slow. Finish them before the last admission, then
  // check owner, priority, authoritative main, PR, source and expiry again.
  if (beforeGuard) await beforeGuard(api,candidate);
  const decision = await runGuard({env,fetchImpl,admission:{repository:R.REPOSITORY,
    prNumber:pr,headSha:source,baseSha:base,...(slot.grant_at ? {manager3:{...input,...origin}} : {publisher:slot})}});
  check(decision.allowed === true && (slot.grant_at || decision.reason === 'active_publisher'), 'manager3_priority');
  const latest = await R.readRecord(api);
  check(latest.blob === location.blob && latest.record_digest === location.record_digest
    && R.same(pull,await current(get,input,release.closure)) && R.same(origin,await dispatch()),
  'manager3_changed');
  return candidate;
}

module.exports = {authorize,review,inputs,current,rotation,version,OWNER,ROUTE,repository,COMMAND_TTL_MS};
