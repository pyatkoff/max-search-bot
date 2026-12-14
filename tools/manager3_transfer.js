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
  R.requireArtifactMeta(meta, parent, name);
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
