'use strict';

// Private, in-memory transport only. Never log the UI package or Git objects.
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const {execFileSync} = require('node:child_process');
const R = require('./deployment_release');
const limit = 16 << 20;

function history(mode, repo, extra, pins, input) {
  R.requireValue(pins.every(R.sha), 'restore_history_pin');
  try {
    return execFileSync('python3', ['-B', path.join(__dirname, 'manager3_restore_history.py'),
      mode, repo, extra, ...pins], {
      env:{PATH:process.env.PATH, GIT_CONFIG_NOSYSTEM:'1', GIT_ALLOW_PROTOCOL:'',
        GIT_NO_LAZY_FETCH:'1', GIT_OPTIONAL_LOCKS:'0'},
      input, maxBuffer:limit, timeout:30000, stdio:['pipe','pipe','pipe']
    });
  } catch {
    throw new R.Refusal('restore_history_invalid');
  }
}

function prepareRestoreBuild(repository, {base, source}, output) {
  return history('prepare', repository, output, [base, source]);
}

async function withRestoreBuild(bytes, checkout, {base, source, merge, version}, inspect) {
  R.requireValue(Buffer.isBuffer(bytes) && bytes.length > 0 && bytes.length <= limit, 'restore_history_packet');
  const temp = fs.mkdtempSync(path.join(os.tmpdir(), 'manager3-history-'));
  try {
    const repo = path.join(temp, 'objects.git');
    const history_receipt = R.parseJson(history('receive', repo, checkout, [base, source, merge], bytes));
    R.requireValue(history_receipt.version === version, 'restore_build_version');
    const preview = await inspect(repo, path.join(temp, 'package'));
    return {preview, history_receipt};
  } finally {
    fs.rmSync(temp, {recursive:true, force:true});
  }
}

module.exports = {prepareRestoreBuild, withRestoreBuild};
