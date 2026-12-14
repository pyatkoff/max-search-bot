'use strict';

// Shared GET-only checks for the existing APP publication and the UI rehearsal.
const R = require('./deployment_release');
const id = n => Number.isSafeInteger(n) && n > 0;

async function transferMetadata(api, parent, name) {
  R.requireValue(parent.event === 'push' && parent.run_attempt === 1 && id(parent.id)
    && id(parent.repository?.id) && parent.repository.full_name === R.REPOSITORY
    && parent.head_repository?.id === parent.repository.id, 'interface_origin');
  const meta = await R.findArtifact(api, parent, name);
  R.requireValue(id(meta.id) && meta.workflow_run?.repository_id === parent.repository.id
    && meta.workflow_run.head_repository_id === parent.repository.id, 'interface_artifact_origin');
  // The metadata-only probe must reject invalid archives before any download.
  // For a ZIP read, artifactJson independently enforces the APP contract.
  R.requireValue(meta.name === name && meta.expired === false
    && id(meta.size_in_bytes) && meta.size_in_bytes <= R.MAX_ARCHIVE
    && meta.workflow_run.id === parent.id && meta.workflow_run.head_sha === parent.head_sha
    && meta.workflow_run.head_branch === 'main'
    && typeof meta.digest === 'string' && /^sha256:[0-9a-f]{64}$/.test(meta.digest)
    && R.stamp(meta.created_at)
    && Date.parse(meta.created_at) >= Date.parse(parent.run_started_at || parent.created_at),
    'untrusted_artifact');
  return meta;
}

function runningStep(job, step) {
  const running = job.steps.filter(s => s.status === 'in_progress');
  const [current] = running;
  R.requireValue(running.length === 1 && current.name === step && current.conclusion === null
    && current.completed_at === null && R.stamp(current.started_at) && current.started_at >= job.started_at
    && id(current.number), 'interface_transfer_step');
  return current;
}

module.exports = {transferMetadata, runningStep};
