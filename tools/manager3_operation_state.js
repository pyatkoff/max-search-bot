'use strict';

// Native Manager3 v2 commands only. The APP issue comment is an immutable
// observation. The PR grant and the original dispatch identify one UI change.
const R = require('./deployment_release');
const C = require('./release_slot_close');
const check = R.requireValue;
const marker = 'manager3-operation:v2';
const command = /^m3-ui:v2:(publish|restore|retire):([1-9][0-9]*):([^:]+T[0-9:]+Z)$/;
const terminal = 'Read back the original Manager3 archive';
const positive = n => Number.isSafeInteger(n) && n > 0;

function validateGrant(pr, input, row, closure) {
  const {slot,base,source,action,version,previous} = input;
  const expected = {action,pr:pr.number,base,source,version,previous,slot};
  const matches = pr.body.split(/\r?\n/).filter(line => line.includes('manager3-operation:'));
  check(matches.length === 1 && matches[0] === '<!-- '+marker+' '+R.wire(expected).trim()+' -->' &&
    !pr.body.includes('release-slot-close:') && !pr.body.includes('manager3-operation:v1'),
    'manager3_operation_binding');
  check(closure.binding.comment_id === slot.comment_id && closure.binding.owner_id === slot.owner_id &&
    C.recordState(row,{...slot,released:closure.expected_terminal}) === 'released' &&
    row.updated_at === slot.updated_at && slot.updated_at < slot.grant_at, 'manager3_app_busy');
}

async function noWrite(api, run) {
  // Failure is not in itself proof of a clean server. Require the original
  // failed preparation AND a native skipped, step-free production job.
  const jobs = R.boundedList(await api('GET',R.API_ROOT+'/actions/runs/'+run.id+
    '/attempts/1/jobs?per_page=100'),'jobs','manager3_operation_jobs');
  const prepare = jobs.find(j => j.name === 'prepare');
  const writer = jobs.find(j => j.name === 'manager3-interface');
  check(jobs.length === 2 && jobs.every(j => positive(j.id) && j.run_id === run.id &&
    j.head_sha === run.head_sha && j.run_attempt === 1 && j.status === 'completed') &&
    prepare?.conclusion === 'failure' && writer?.conclusion === 'skipped' &&
    Array.isArray(writer.steps) && writer.steps.length === 0, 'manager3_write_unknown');
}

async function inspect(api, runs, context, binding, location) {
  const H = require('./manager3_app_history');
  const A = require('./manager3_app_admission');
  const seen = new Set();
  const results = [];
  let own = false;
  for (const run of runs) {
    if (run.path !== A.ROUTE) continue;
    const title = command.exec(run.display_title);
    if (!title) {
      check(/^m3-ui:v1:(activate|rollback|publish|restore|retire):/.test(run.display_title) &&
        run.status === 'completed',
        'manager3_operation_unknown');
      continue;
    }
    const [,action,comment,grant] = title;
    check(positive(run.id) && A.repository(run.repository) && A.repository(run.head_repository) &&
      run.actor?.id === A.OWNER && run.triggering_actor?.id === A.OWNER && binding.owner_id === A.OWNER &&
      comment === String(binding.comment_id) && R.stamp(grant) && grant <= run.created_at &&
      !seen.has(grant),'manager3_operation_origin');
    seen.add(grant);
    const current = context.manager3;
    if (context.publisher) check(context.publisher.updated_at > run.updated_at, 'manager3_operation_overlap');
    const origin = {id:run.id,attempt:1,head:context.baseSha,workflow:A.ROUTE,event:'workflow_dispatch'};
    if (current && current.run_id === String(run.id)) {
      check(!own && !context.publisher && current.slot.grant_at === grant && current.action === action &&
        current.slot.comment_id === binding.comment_id && current.slot.owner_id === binding.owner_id &&
        current.pr === context.prNumber && current.source === context.headSha && current.base === context.baseSha,
        'manager3_operation_changed');
      H.ownerRun(run,context.baseSha,action,current.slot,false);
      own = true;
      continue;
    }
    if (run.status === 'completed' && run.conclusion === 'failure') {
      R.runIdentity(run,{...origin,conclusion:'failure'});
      await noWrite(api,run);
      results.push({run:run.id,state:'no_write'});
      continue;
    }
    R.runIdentity(run,origin);
    const result = await H.evidence(api,run,action);
    const p = result.proof.publisher;
    check(p && p.action === action && p.slot?.grant_at === grant && R.stamp(p.slot.updated_at) &&
      p.slot.updated_at < grant && p.slot.comment_id === binding.comment_id &&
      p.slot.owner_id === binding.owner_id && p.base === context.baseSha && p.run_id === String(run.id) &&
      p.record_sha256 === location.record_digest && R.sha(p.source) && R.sha(p.merge) && positive(p.pr) &&
      A.version(p.version) && (p.previous === 'bundled' || A.version(p.previous)) && p.version !== p.previous,
      'manager3_operation_changed');
    H.ownerRun(run,context.baseSha,action,p.slot,true);
    H.confirm(result,run,{record:location.record,publisher:p},action);
    results.push({run:run.id,state:'confirmed',ref:result.ref});
  }
  check(!context.manager3 || own,'manager3_operation_missing');
  return results;
}

module.exports = {validateGrant,inspect,terminal};
