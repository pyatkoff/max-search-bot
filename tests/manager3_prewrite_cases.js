'use strict';

// Run the actual CLI with a synthetic one-frame channel. The preload below
// replaces all I/O before the publisher imports its dependencies.
const assert = require('node:assert/strict');
const cp = require('node:child_process');
const {EventEmitter} = require('node:events');
const R = require('../tools/deployment_release');

function fixture(mode) {
  const {runGuard} = require('../tools/release_priority');
  const {recordState} = require('../tools/release_slot_close');
  const admission = require('../tools/manager3_app_admission');
  const slot = {comment_id:1,owner_id:2,updated_at:'2025-01-01T00:00:00Z'};
  const decision = {publisher:{action:'restore',slot}}, pin = {};
  const frame = Buffer.from(R.wire({pin}));
  const counts = {admit:0,frame:0,reply:0,read:0};
  process.on('exit', () => process.stdout.write(R.wire(counts)));
  process.env.PREPARED_BINDING = R.digest({decision,pin});
  process.env.GITHUB_JOB = 'manager3-interface';
  global.fetch = () => { throw Error('unexpected network access'); };
  R.readJson = () => ({inputs:{action:'restore'}});
  R.makeReadApi = () => global.fetch;
  admission.authorize = async () => {
    if (++counts.admit === 1 && mode !== 'initial') return decision;
    if (mode === 'guard' || mode === 'http') {
      return runGuard({env:{GITHUB_TOKEN:'fixture'},admission:{repository:R.REPOSITORY,prNumber:3,
        headSha:'a'.repeat(40),baseSha:'b'.repeat(40),publisher:slot},fetchImpl:async () => {
        counts.read++;
        if (mode === 'http') return {ok:false,status:503};
        throw Error('private read details');
      }});
    }
    if (mode === 'slot') return recordState({id:1,user:{id:2},author_association:'OWNER',
      issue_url:'https://api.github.com/repos/'+R.REPOSITORY+'/issues/1122',updated_at:slot.updated_at,
      body:'changed'},{...slot,active:'occupied',released:'free'});
    if (mode === 'initial' || mode === 'pr') throw new R.Refusal('manager3_pr');
    if (mode === 'unknown') throw Object.assign(Error('private message'),{code:'private_code'});
    if (mode === 'opaque') throw new R.Refusal('manager3_private_details');
    if (mode === 'drift') return {...decision,changed:true};
    return decision;
  };
  cp.execFileSync = () => frame;
  cp.spawn = () => {
    const child = new EventEmitter();
    child.exitCode = null;
    child.kill = () => {};
    child.stdin = new EventEmitter();
    child.stdin.destroy = () => {};
    child.stdin.write = data => { counts.frame++; assert.deepEqual(data,frame); };
    child.stdin.end = () => {
      counts.reply++;
      if (mode === 'end') throw Error('indeterminate send');
    };
    child.stdout = (async function* () {
      if (mode === 'input') child.stdin.emit('error',Error('input interrupted'));
      yield Buffer.from(R.wire({challenge:mode === 'bad' ? 'bad' : 'c'.repeat(64)}));
      if (mode === 'after') throw new R.Refusal('manager3_pr');
      child.exitCode = 1;
      child.emit('close',1,null);
    })();
    return child;
  };
}

if (require.main === module) {
  const unsent = 'stage=prewrite_reauthorization reply=unsent code=';
  const cases = [
    ['guard',unsent+'priority_read_failed'], ['http',unsent+'priority_api_http_503'],
    ['slot',unsent+'record_changed'], ['pr',unsent+'manager3_pr'],
    ['drift',unsent+'manager3_revoked'], ['input',unsent+'manager3_revoked'],
    ['unknown',unsent+'unclassified'],
    ['opaque',unsent+'admission_refused'], ['initial','manager3_pr'], ['bad','manager3_challenge'],
    ['end','unconfirmed'], ['after','manager3_pr'], ['lost','manager3_unknown']
  ];
  for (const [mode,reason] of cases) {
    const result = cp.spawnSync(process.execPath,['--require',__filename,
      require.resolve('../tools/manager3_app_publish'),'publish'],
      {env:{MANAGER3_PREWRITE_CASE:mode},encoding:'utf8',timeout:5000});
    assert.equal(result.status,1,mode);
    assert.deepEqual(JSON.parse(result.stdout),{
      admit:['initial','bad'].includes(mode)?1:2, frame:mode==='initial'?0:1,
      read:['guard','http'].includes(mode)?1:0, reply:['end','after','lost'].includes(mode)?1:0
    },mode);
    assert.equal(result.stderr,
      'Manager3 stopped. Retain #1122 and reconcile before any further operation. '+reason+'\n',mode);
  }
  console.log('Manager3 prewrite cases passed:',cases.length);
} else if (process.env.MANAGER3_PREWRITE_CASE) fixture(process.env.MANAGER3_PREWRITE_CASE);
