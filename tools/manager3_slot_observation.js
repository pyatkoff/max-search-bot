'use strict';

// Runner only. A matching occupied #1122 is an observation, never admission
// for a write. No credentials, record contents or API errors go down SSH.
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const R = require('./deployment_release');
const {checkBinding, checkSource} = require('./manager3_ui_publisher');

async function readPublisher({env, event, api}, {merge, base, source, version}, original) {
  if (![merge, base, source].every(R.sha) || !/^[a-f0-9]{64}-[a-f0-9]{64}$/.test(version) ||
      env.GITHUB_SHA !== merge || env.GITHUB_EVENT_NAME !== 'push' || env.GITHUB_JOB !== 'deploy' ||
      env.GITHUB_RUN_ATTEMPT !== '1' || event.forced !== false || event.ref !== 'refs/heads/main' ||
      event.before !== base || event.after !== merge) throw Error('untrusted Manager3 push');
  const options = gitOptions(env);
  if (execFileSync('git', ['--no-replace-objects', 'rev-parse', 'HEAD'], options).trim() !== merge)
    throw Error('different Manager3 checkout');

  const {run} = await R.sourceContext(env, event, api, R.DEPLOY);
  const runs = R.boundedList(await api('GET', R.API_ROOT +
    '/actions/workflows/deploy.yml/runs?head_sha=' + merge + '&branch=main&per_page=100'),
    'workflow_runs', 'incomplete_runs');
  if (runs.length !== 1 || runs[0].status !== 'in_progress' || runs[0].created_at !== run.created_at)
    throw Error('ambiguous Manager3 deployment');
  R.runIdentity(runs[0], {id: env.GITHUB_RUN_ID, attempt: 1, head: merge,
    workflow: R.DEPLOY, event: 'push', completed: false});
  const bound = await R.currentBinding(api, merge);
  if (!bound || bound.head_sha !== source) throw Error('Manager3 PR missing');
  const {pr, comment_id, owner_id, updated_at} = bound;
  const pin = {merge, base, source, version, pr, comment_id, owner_id, updated_at};
  if (original && !R.same(pin, original)) throw Error('changed Manager3 binding');
  const pull = await api('GET', R.API_ROOT + '/pulls/' + pr);
  if (!R.stamp(updated_at) || !R.stamp(pull?.merged_at) || updated_at > pull.merged_at ||
      pull.merged_at > run.created_at) throw Error('late Manager3 binding');
  const record = await api('GET', R.API_ROOT + '/issues/comments/' + comment_id);
  checkBinding(pin, pull, record);
  return pin;
}

function gitOptions(env) {
  return {encoding: 'utf8', timeout: 10000, stdio: ['ignore', 'pipe', 'pipe'],
    env: {PATH: env.PATH, GIT_ALLOW_PROTOCOL: '', GIT_OPTIONAL_LOCKS: '0', GIT_NO_LAZY_FETCH: '1'}};
}

async function observe(env, event, api, merge, base, source, version) {
  const read = original => readPublisher({env, event, api}, {merge, base, source, version}, original);
  const options = gitOptions(env);
  const pin = await read();
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-observe-'));
  try {
    const output = path.join(tmp, 'package');
    execFileSync('python3', ['-B', path.join(__dirname, 'manager3_ui_package.py'), 'prepare',
      '--interface', '--repository', process.cwd(), '--base', base, '--source', source, '--output', output], options);
    checkSource(process.cwd(), output, pin);
  } finally {
    fs.rmSync(tmp, {recursive: true, force: true});
  }
  await read(pin);
  const {pr, owner_id, comment_id, updated_at} = pin;
  return {pr, owner_id, comment_id, updated_at};
}

module.exports = {readPublisher};

if (require.main === module) {
  (async () => {
    const api = R.makeReadApi(process.env.MANAGER3_SLOT_READ);
    api.transientReads = false;
    const publisher = await observe(process.env, R.readJson(process.env.GITHUB_EVENT_PATH), api, ...process.argv.slice(2));
    process.stdout.write(JSON.stringify(publisher) + '\n');
  })().catch(() => { process.exitCode = 1; });
}
