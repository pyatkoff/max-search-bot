'use strict';
// Synthetic GitHub reads only. Never call a real transport.
const fs = require('node:fs');
const event = JSON.parse(fs.readFileSync('../event.json'));
const {repository: repo, after: merge, source, mode} = event;
const created = '2026-01-01T00:00:00Z';
let round = 0;
const journals = fs.readdirSync('../max-search-bot-private-logs');
const afterAttempt = journals.some(x => x.endsWith('.attempt') && !journals.includes(x.replace(/\.attempt$/, '.confirmed')));
global.fetch = async (url, options) => {
  if (options.method !== 'GET' || options.headers.Authorization !== 'Bearer fixture-only') throw Error();
  const api = 'https://api.github.com/repos/' + repo.full_name;
  if (url === api + '/git/ref/heads/main') {
    fs.appendFileSync('../reads', String(++round));
    const changed = mode === 'changed_main' || (afterAttempt && mode === 'late_main');
    return Response.json({object: {sha: round === 2 && changed ? source : merge}});
  }
  const owner_id = mode === 'replacement' || (round === 2 && mode === 'other_owner') || (afterAttempt && mode === 'new_owner') ? 8 : 9;
  const marker = {comment_id: 14, owner_id, updated_at: mode === 'late' ? '2026-01-01T00:00:01Z' : created, head_sha: source};
  const pr = {merged: true, merged_at: created, state: 'closed', number: 7, merge_commit_sha: merge,
    body: '<!-- release-slot-close:v1 ' + JSON.stringify(marker) + ' -->',
    head: {repo, sha: source}, base: {repo, ref: 'main'}};
  const run = {id: 14, run_attempt: 1, head_sha: merge,
    path: '.github/workflows/deploy.yml', event: 'push', head_repository: repo, head_branch: 'main',
    status: 'in_progress', conclusion: null, created_at: created};
  if (url === api + '/actions/runs/14') return Response.json(run);
  if (url === api + '/actions/workflows/deploy.yml/runs?head_sha=' + merge + '&branch=main&per_page=100') {
    const rows = [run];
    if ((round === 2 && mode === 'duplicate') || (afterAttempt && mode === 'late_duplicate'))
      rows.push({...run, id: 15, status: 'queued', event: 'workflow_dispatch'});
    return Response.json({total_count: rows.length, workflow_runs: rows});
  }
  if (url === api + '/commits/' + merge + '/pulls?per_page=100') return Response.json([pr]);
  if (url === api + '/pulls/7') return Response.json(pr);
  if (url === api + '/issues/comments/14') {
    if (round === 2 && mode === 'drift') {
      const root = '../max-search-bot-private-logs/manager3-ui-releases/';
      const {version} = JSON.parse(fs.readFileSync(root + 'receipt.json'));
      fs.appendFileSync(root + version + '/reader.js', 'changed');
    }
    return Response.json({id: 14, user: {id: owner_id}, author_association: 'MEMBER', updated_at: marker.updated_at,
      issue_url: api + '/issues/1122', body: 'PR7: ' +
        (round === 2 && (mode === 'released' || (afterAttempt && mode === 'late_release')) ? 'установлено, выпуск свободен' : 'выпуск занят')});
  }
  throw Error('unexpected fixture read');
};
