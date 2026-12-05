'use strict';

const fs = require('node:fs');
const crypto = require('node:crypto');
const R = require('./deployment_release');

// The editor consumes these GitHub responses through its trusted publisher.
// Candidate rows and local ZIPs cannot supply responses to this collector.
async function collectRevisionSources(bytes, approvedDigest, api) {
  R.requireValue(Buffer.isBuffer(bytes) && bytes.length <= 262144 &&
    crypto.createHash('sha256').update(bytes).digest('hex') === approvedDigest, 'revision_descriptor_changed');
  const doc = R.parseJson(bytes, 262144);
  R.requireValue(doc?.schema === 1 && doc.operation === 'telegram_main_hotel_revision_identity_v1' &&
    Array.isArray(doc.rows) && doc.rows.length >= 1 && doc.rows.length <= 25 &&
    Array.isArray(doc.originals) && doc.originals.length >= 1 && doc.originals.length <= doc.rows.length,
    'invalid_revision_sources');
  const ids = [doc.native, ...doc.originals].map(source => {
    R.requireValue(Number.isSafeInteger(source?.run_id) && source.run_id > 0, 'invalid_revision_run');
    return source.run_id;
  });
  const responses = {};
  const unavailableRuns = [];
  async function readRun(id) {
    const base = 'actions/runs/' + id;
    const paths = [base, base + '/attempts/1/jobs?per_page=100', base + '/artifacts?per_page=100'];
    const results = await Promise.allSettled(paths.map(path => api('GET', R.API_ROOT + '/' + path)));
    R.requireValue(results.every(result => result.status === 'fulfilled'), 'revision_source_unavailable');
    paths.forEach((path, i) => { responses[path] = results[i].value; });
  }
  await readRun(ids[0]);
  const historical = [...new Set(ids.slice(1))].filter(id => id !== ids[0]);
  // At most two historical runs in flight. One missing original only holds its own rows.
  for (let i = 0; i < historical.length; i += 2) {
    const batch = historical.slice(i, i + 2);
    const results = await Promise.allSettled(batch.map(readRun));
    batch.forEach((id, j) => { if (results[j].status === 'rejected') unavailableRuns.push(id); });
  }
  return {descriptor_sha256: approvedDigest, responses, unavailable_runs: unavailableRuns, write_admission: false};
}

module.exports = {collectRevisionSources};
if (require.main === module) {
  (async () => {
    const [file, digest] = process.argv.slice(2);
    R.requireValue(process.argv.length === 4 && /^[a-f0-9]{64}$/.test(digest), 'invalid_revision_arguments');
    const stat = fs.statSync(file);
    R.requireValue(stat.isFile() && stat.size <= 262144, 'invalid_revision_arguments');
    const result = await collectRevisionSources(fs.readFileSync(file), digest, R.makeReadApi(process.env.GITHUB_TOKEN));
    process.stdout.write(JSON.stringify(result) + '\n');
  })().catch(error => {
    process.stderr.write((error instanceof R.Refusal ? error.code : 'revision_sources_unavailable') + '\n');
    process.exitCode = 1;
  });
}
