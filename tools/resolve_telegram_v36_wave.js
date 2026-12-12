'use strict';

const crypto = require('node:crypto');
const R = require('./deployment_release');

const OWNER = 'pyatkoff';
const OWNER_ID = 226193297;
const REPOSITORY_ID = 1342493152;
const WORKFLOW = '.github/workflows/edit-1566-ranked-46-historical-telegram.yml';
const AUDITS = {
  native: {
    workflow: '.github/workflows/anytour-telegram-v36-native-audit.yml',
    branch: /^audit\/anytour-telegram-v36-native-[0-9]{8}(?:-[a-f0-9]{8})?$/,
    name: 'anytour-telegram-v36-native-preflight',
  },
  ads: {
    workflow: '.github/workflows/anytour-telegram-v36-ads-audit.yml',
    branch: /^audit\/anytour-telegram-v36-ads-[0-9]{8}(?:-[a-f0-9]{8})?$/,
    name: 'anytour-telegram-v36-ads',
  },
};

function owned(run) {
  return run.repository?.id === REPOSITORY_ID && run.head_repository?.id === REPOSITORY_ID
    && run.actor?.id === OWNER_ID && run.actor.login === OWNER
    && run.triggering_actor?.id === OWNER_ID && run.triggering_actor.login === OWNER;
}

async function sourceProof(api, evidence, definition) {
  R.requireValue(R.positive(evidence?.run_id) && R.positive(evidence?.artifact_id)
    && /^[a-f0-9]{64}$/.test(evidence?.artifact_sha256 ?? ''), 'v36_audit_invalid');
  const root = R.API_ROOT + '/actions/runs/' + evidence.run_id;
  const [run, artifacts] = await Promise.all([
    api('GET', root), api('GET', root + '/artifacts?per_page=100'),
  ]);
  R.requireValue(owned(run) && run.id === evidence.run_id && run.event === 'push'
    && run.run_attempt === 1 && run.path === definition.workflow && definition.branch.test(run.head_branch)
    && run.status === 'completed' && run.conclusion === 'success', 'v36_audit_source_changed');
  const matched = R.boundedList(artifacts, 'artifacts', 'v36_audit_inventory_invalid')
    .filter(item => item.name === definition.name && !item.expired);
  const item = matched[0];
  R.requireValue(matched.length === 1 && item.id === evidence.artifact_id
    && item.workflow_run?.id === run.id && item.workflow_run.head_sha === run.head_sha
    && item.digest === 'sha256:' + evidence.artifact_sha256
    && item.size_in_bytes > 0 && item.size_in_bytes <= 1000000, 'v36_audit_artifact_changed');
}

async function resolveV36Packet({env, event, api}) {
  const match = /^refs\/heads\/(ops\/anytour-hotel-v36-data-([a-f0-9]{64})-(?:initial|resume-[1-9][0-9]{0,2}))$/.exec(env.GITHUB_REF || '');
  const head = env.GITHUB_SHA;
  R.requireValue(match && env.GITHUB_REPOSITORY === R.REPOSITORY && env.GITHUB_EVENT_NAME === 'push'
    && env.GITHUB_JOB === 'v36-transfer' && env.GITHUB_RUN_ATTEMPT === '1' && env.GITHUB_ACTOR === OWNER
    && env.GITHUB_TRIGGERING_ACTOR === OWNER && R.sha(head) && R.positive(env.GITHUB_RUN_ID)
    && env.GITHUB_WORKFLOW_REF === R.REPOSITORY + '/' + WORKFLOW + '@' + env.GITHUB_REF
    && event?.repository?.id === REPOSITORY_ID && event.repository.full_name === R.REPOSITORY
    && event.sender?.id === OWNER_ID && event.sender.login === OWNER && event.ref === env.GITHUB_REF
    && event.after === head && event.created === true && event.before === '0'.repeat(40)
    && event.deleted === false && event.forced === false, 'untrusted_v36_writer');
  const [, branch, digest] = match;
  const mainRef = R.API_ROOT + '/git/ref/heads/main';
  const branchRef = R.API_ROOT + '/git/ref/heads/' + branch;
  const path = 'config/telegram_v36_wave_' + digest + '.json';
  const allocation = R.API_ROOT + '/actions/runs/' + env.GITHUB_RUN_ID;
  const [mainRecord, ref, run, history, file, release] = await Promise.all([
    api('GET', mainRef), api('GET', branchRef), api('GET', allocation),
    api('GET', R.API_ROOT + '/actions/workflows/' + WORKFLOW.slice(R.PREFIX.length)
      + '/runs?branch=' + encodeURIComponent(branch) + '&per_page=100'),
    api('GET', R.API_ROOT + '/contents/' + path + '?ref=' + head),
    api('GET', R.API_ROOT + '/issues/comments/6930365076'),
  ]);
  const main = mainRecord?.object?.sha;
  R.requireValue(R.sha(main) && main !== head && ref?.object?.sha === head
    && release?.user?.id === OWNER_ID && /^PR\d+: установлено, выпуск свободен$/.test(release.body ?? ''),
    'v36_release_unavailable');
  R.runIdentity(run, {id:env.GITHUB_RUN_ID, attempt:1, head, workflow:WORKFLOW, event:'push', completed:false, branch});
  const origins = R.boundedList(history, 'workflow_runs', 'v36_run_history_unavailable');
  R.requireValue(owned(run) && run.status === 'in_progress' && origins.length === 1 && origins[0].id === run.id,
    'v36_run_replay_forbidden');
  R.requireValue(file?.type === 'file' && file.path === path && file.encoding === 'base64'
    && typeof file.content === 'string' && file.size > 0 && file.size <= 1000000, 'v36_packet_unavailable');
  const bytes = Buffer.from(file.content.replace(/\n/g, ''), 'base64');
  R.requireValue(bytes.length === file.size && R.gitBlob(bytes) === file.sha
    && crypto.createHash('sha256').update(bytes).digest('hex') === digest, 'v36_packet_changed');
  const packet = R.parseJson(bytes);
  R.requireValue(packet?.schema === 1 && packet.operation === 'hotel_publisher_v36_split' && packet.map_version === 'v36'
    && Array.isArray(packet.rows) && packet.rows.length >= 50 && packet.rows.length <= 100, 'v36_packet_invalid');

  const [commit, comparison, location] = await Promise.all([
    api('GET', R.API_ROOT + '/git/commits/' + head),
    api('GET', R.API_ROOT + '/compare/' + main + '...' + head),
    R.readRecord(api),
  ]);
  R.requireValue(commit?.sha === head && commit.parents?.length === 1 && commit.parents[0].sha === main
    && comparison?.status === 'ahead' && comparison.total_commits === 1 && comparison.merge_base_commit?.sha === main
    && comparison.files?.length === 1 && comparison.files[0].filename === path && comparison.files[0].status === 'added',
    'v36_data_branch_scope_changed');
  const installed = await R.resolveCurrent(api, {sha:main, id:env.GITHUB_RUN_ID, attempt:1,
    event:'push', workflow:WORKFLOW, job:'v36-transfer'}, location);
  R.requireValue(installed.ready === true && installed.perform_actions === true && installed.repository_sha === main
    && installed.application_sha === packet.application_sha && installed.application_sha === main,
    'v36_application_not_installed');
  await Promise.all([
    sourceProof(api, packet.evidence?.native, AUDITS.native),
    sourceProof(api, packet.evidence?.ads, AUDITS.ads),
  ]);
  const [live, branchLive, publisher] = await Promise.all([
    api('GET', mainRef), api('GET', branchRef), api('GET', R.API_ROOT + '/issues/comments/6930365076'),
  ]);
  R.requireValue(live?.object?.sha === main && branchLive?.object?.sha === head
    && publisher?.updated_at === release.updated_at && publisher?.body === release.body, 'v36_release_changed');
  return {
    packet_path: path, packet_sha: digest, application_sha: installed.application_sha,
    native_artifact: packet.evidence.native.artifact_id, native_sha: packet.evidence.native.artifact_sha256,
    ads_artifact: packet.evidence.ads.artifact_id, ads_sha: packet.evidence.ads.artifact_sha256,
  };
}

if (require.main === module) {
  const env = process.env;
  (async () => R.outputs(await resolveV36Packet({env, event:R.readJson(env.GITHUB_EVENT_PATH),
    api:R.makeReadApi(env.GITHUB_TOKEN)})))().catch(error => {
    process.stderr.write('telegram_v36=refused reason=' + (error instanceof R.Refusal ? error.code : 'internal_failure') + '\n');
    process.exitCode = 1;
  });
}
module.exports = {resolveV36Packet};
