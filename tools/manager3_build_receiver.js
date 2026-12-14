'use strict';

// Evidence for the read-only, pre-publication boundary. Neither the archive,
// an upload output nor the claimant supplies a verification key. The caller
// injects a trusted public key and an independent observer of the expected
// assignment. Never turn these proofs into permission to publish.
const crypto = require('node:crypto');
const R = require('./deployment_release');
const C = require('./release_slot_close');
const {runningStep} = require('./manager3_transfer');
const check = R.requireValue;
const prepare = 'Prepare the exact release proof before terminal publication';
const checkout = 'Checkout exact installed release tools without persisted credentials';

function verify(trustedKey, message, signature) {
  check(trustedKey instanceof crypto.KeyObject && trustedKey.type === 'public'
    && trustedKey.asymmetricKeyType === 'ed25519', 'build_authority');
  check(typeof signature === 'string' && /^[a-zA-Z0-9_-]{86}$/.test(signature)
    && Buffer.from(signature,'base64url').toString('base64url') === signature
    && crypto.verify(null, Buffer.from(R.wire(message)), trustedKey, Buffer.from(signature,'base64url')), 'build_signature');
}

function confirmDestination({trustedKey, signature, expires_at}, pin) {
  verify(trustedKey, {schema:'anytour.manager3-build-seal.v1', repository:R.REPOSITORY, expires_at, pin}, signature);
  check(R.stamp(expires_at) && Date.now() < Date.parse(expires_at), 'build_destination_expired');
}

function receiverCheck({api, env, event, trustedKey, observe, checkout:workspace}, pin) {
  const {receiver_run_id:run, receiver_job_id:job, repository_id:repo, merge} = pin;
  const c = C.context(env, event);
  check(c.configure === 'skipped' && !c.activation && !c.deployAttempt
    && c.sha === merge && c.deploy === pin.run_id && run === c.run && run !== c.deploy && job !== pin.job_id
    && event.repository.id === repo && event.workflow_run.repository?.id === repo
    && event.workflow_run.head_repository?.id === repo && env.GITHUB_REPOSITORY_ID === String(repo)
    && typeof workspace === 'string' && workspace.startsWith('/') && env.GITHUB_WORKSPACE === workspace
    && env.GITHUB_JOB === 'release-slot' && env.GITHUB_WORKFLOW_SHA === merge
    && env.GITHUB_WORKFLOW_REF === R.REPOSITORY + '/' + R.CLOSER + '@refs/heads/main'
    && env.PREPARED_RECORD_DIGEST === undefined, 'build_receiver_context');
  check(typeof observe === 'function', 'build_authority');
  const parentEnd = event.workflow_run.updated_at;

  async function active() {
    const url = R.API_ROOT + '/actions/runs/' + run;
    const owner = await api('GET', url);
    R.runIdentity(owner, {id:run, attempt:1, head:merge, workflow:R.CLOSER, event:'workflow_run', completed:false});
    check(owner.status === 'in_progress' && owner.repository?.id === repo && owner.head_repository?.id === repo
      && owner.repository.full_name === R.REPOSITORY && owner.display_title === 'deploy-proof:v1:' + c.deploy + ':1'
      && R.stamp(parentEnd) && R.stamp(owner.run_started_at) && parentEnd <= owner.run_started_at, 'build_receiver_run');
    const result = await api('GET', url + '/attempts/1/jobs?per_page=100');
    const jobs = R.boundedList(result, 'jobs', 'build_receiver_jobs');
    C.verifyConfigure(result, c);
    const matches = jobs.filter(j => j.name === 'release-slot');
    const [target] = matches;
    check(matches.length === 1 && target.id === job && target.run_attempt === 1 && target.run_id === run
      && target.head_sha === merge && target.status === 'in_progress' && target.conclusion === null
      && target.completed_at === null && Array.isArray(target.steps) && R.stamp(target.started_at)
      && owner.run_started_at <= target.started_at, 'build_receiver_job');
    const step = runningStep(target, prepare);
    const steps = [...target.steps].sort((a,b)=>a.number-b.number);
    const names = ['Set up job',checkout,prepare,R.TERMINAL_BINDING_STEP,R.TERMINAL_STEP,
      'Post '+checkout,'Complete job'];
    check(step.number === 3 && steps.length >= 5 && steps.length <= names.length &&
      steps.every((s,i)=>s.number===i+1 && s.name===names[i]) &&
      steps.slice(0,2).every((s,i)=>s.status==='completed' && s.conclusion==='success'
        && R.stamp(s.started_at) && R.stamp(s.completed_at) && s.started_at <= s.completed_at
        && (i ? steps[i-1].completed_at : target.started_at) <= s.started_at)
      && steps[1].completed_at <= step.started_at && steps.slice(3).every(s=>
        ['pending','queued'].includes(s.status) && s.conclusion===null && s.started_at===null && s.completed_at===null),
      'build_receiver_step');
    return R.clone({started_at:owner.run_started_at, job_started_at:target.started_at, checkout:steps[1], step});
  }

  return async phase => {
    // Request no arbitrary signature over caller-provided hashes. The observer
    // must independently derive all identities, digests and the intended class.
    const nonce = crypto.randomBytes(32).toString('hex');
    const start = performance.now();
    const signature = await observe(phase, nonce);
    verify(trustedKey, {schema:'anytour.manager3-build-read.v1', phase, nonce, pin}, signature);
    const receiver = await active();
    check(performance.now()-start < 10000, 'build_receiver_expired');
    return receiver;
  };
}

module.exports = {receiverCheck, confirmDestination};
