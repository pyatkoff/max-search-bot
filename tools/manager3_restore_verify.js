'use strict';

// Rehearsal of Deploy's verify step only. No CLI, ambient fetch, write API,
// or trust material from the event, repository or receipt. The publisher
// supplies the independent restore inputs and its live admission reader.
const {execFileSync} = require('node:child_process');
const R = require('./deployment_release');

function checkCheckout(repository, sha) {
  const git = (...args) => execFileSync('git', ['--no-replace-objects', ...args], {
    cwd:repository, encoding:'utf8', stdio:['ignore','pipe','pipe'], timeout:10000,
    env:{PATH:process.env.PATH, GIT_ALLOW_PROTOCOL:'', GIT_NO_LAZY_FETCH:'1', GIT_OPTIONAL_LOCKS:'0'}
  }).trim();
  R.requireValue(git('rev-parse', '--show-toplevel') === repository
    && git('rev-parse', '--verify', 'HEAD') === sha
    && git('status', '--porcelain=v1', '--untracked-files=normal') === '', 'restore_runner_checkout');
}

async function collectRestoreOutputs({env, fetchImpl, output, restore, observe, readAsset, emit}) {
  env = {...env};
  const repository = env.GITHUB_WORKSPACE;
  const event = R.readJson(env.GITHUB_EVENT_PATH);
  const id = event?.repository?.id;
  R.requireValue(typeof fetchImpl === 'function' && typeof emit === 'function' && typeof observe === 'function'
    && typeof repository === 'string' && repository.startsWith('/')
    && Number.isSafeInteger(id) && id > 0 && env.GITHUB_REPOSITORY_ID === String(id)
    && env.GITHUB_JOB === 'verify' && env.GITHUB_EVENT_NAME === 'push' && env.GITHUB_RUN_ATTEMPT === '1'
    && R.sha(env.GITHUB_SHA) && env.GITHUB_WORKFLOW_SHA === env.GITHUB_SHA
    && event.forced === false && event.ref === 'refs/heads/main' && event.after === env.GITHUB_SHA
    && event.before === restore?.pin?.base && event.after === restore?.pin?.merge
    && env.GITHUB_RUN_ID === restore?.pin?.run_id, 'restore_runner_context');
  checkCheckout(repository, env.GITHUB_SHA);

  const api = R.makeReadApi(env.GITHUB_TOKEN, fetchImpl);
  api.transientReads = false;
  const download = api.artifact;
  api.artifact = meta => {
    // transferMetadata has already matched these IDs against the run.
    R.requireValue(meta.workflow_run.repository_id === id && meta.workflow_run.head_repository_id === id,
      'restore_runner_origin');
    return download(meta);
  };
  let started;
  const live = (...args) => {
    started = performance.now();
    return observe(...args);
  };
  const result = await R.prepareManager3Evidence({api, env, event, repository, output, restore,
    observe:live, readAsset});
  checkCheckout(repository, env.GITHUB_SHA);
  const {request, signature} = result.proof_binding;
  R.requireValue(result.kind === 'manager3_restore' && result.phase === 'restore_evidence_only'
    && result.ready === false && result.baseline_eligible === false && result.perform_actions === false
    && [request, signature].every(s => typeof s === 'string' && /^[A-Za-z0-9_-]{86}$/.test(s)),
    'restore_runner_output');
  // Include all final reads in the response budget. Deliver a single block
  // for GITHUB_OUTPUT, never the receipt, grant or diagnostic record.
  R.requireValue(performance.now() - started < 10000, 'restore_admission_expired');
  await emit('restore_request=' + request + '\nrestore_signature=' + signature + '\n');
  return result;
}

module.exports = {collectRestoreOutputs, checkCheckout};
