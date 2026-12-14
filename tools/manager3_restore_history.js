'use strict';

// Private, in-memory transport only. Do not log the Git object stream.
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const {execFileSync} = require('node:child_process');
const R = require('./deployment_release');
const limit = 16 << 20;

function history(mode, repo, {base, source, merge}, input) {
  R.requireValue([base, source, merge].every(R.sha), 'restore_history_pin');
  try {
    return execFileSync('python3', ['-B', path.join(__dirname, 'manager3_restore_history.py'),
      mode, repo, base, source, merge], {
      env:{PATH:process.env.PATH, GIT_CONFIG_NOSYSTEM:'1', GIT_ALLOW_PROTOCOL:'',
        GIT_NO_LAZY_FETCH:'1', GIT_OPTIONAL_LOCKS:'0'},
      input, maxBuffer:limit, timeout:30000, stdio:['pipe','pipe','pipe']
    });
  } catch {
    throw new R.Refusal('restore_history_invalid');
  }
}

function exportRestoreHistory(repository, pin) {
  return history('export', repository, pin);
}

async function withRestoreHistory(bytes, pin, inspect) {
  R.requireValue(Buffer.isBuffer(bytes) && bytes.length > 0 && bytes.length <= limit, 'restore_history_packet');
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-history-'));
  try {
    const repo = path.join(temp, 'objects.git');
    const history_receipt = R.parseJson(history('receive', repo, pin, bytes));
    const preview = await inspect(repo);
    return {preview, history_receipt};
  } finally {
    fs.rmSync(temp, {recursive:true, force:true});
  }
}

module.exports = {exportRestoreHistory, withRestoreHistory};
