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

// In the original layout a failed switch step may already have written.
// Never infer a clean refusal from its text log or missing archive. A later
// runner layout must be reviewed before it can establish no-write evidence.
const gate='Recheck Manager3 admission before server access';
function skippedChannel(steps) {
  const checkout='Run actions/checkout@v4';
  const expected=['Set up job',checkout,checkout,gate,
    'Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result',
    terminal+' —  — ','Post '+checkout,'Post '+checkout,'Complete job'];
  return Array.isArray(steps) && steps.length===expected.length && steps.every((s,i)=>
    positive(s.number) && (!i || s.number>steps[i-1].number) &&
    s.name===expected[i] && s.status==='completed' &&
    s.conclusion===(i===3?'failure':i>=4 && i<=6?'skipped':'success'));
}

async function noWrite(api, run) {
  const jobs = R.boundedList(await api('GET',R.API_ROOT+'/actions/runs/'+run.id+
    '/attempts/1/jobs?per_page=100'),'jobs','manager3_operation_jobs');
  const prepare = jobs.find(j => j.name === 'prepare');
  const writer = jobs.find(j => j.name === 'manager3-interface');
  check(jobs.length === 2 && jobs.every(j => positive(j.id) && j.run_id === run.id &&
    j.head_sha === run.head_sha && j.run_attempt === 1 && j.status === 'completed') &&
    prepare && writer && prepare.id!==writer.id, 'manager3_write_unknown');
  // Each special case requires its own authenticated locked observation.
  if (run.id===49875425629) return require('./manager3_observed_2079').confirm(api,run,jobs);
  if (run.id===50182456144) return require('./manager3_observed_2124').confirm(api,run,jobs);
  if (run.id===50195204461) return require('./manager3_observed_2131').confirm(api,run,jobs);
  if (prepare.conclusion==='failure' && writer.conclusion==='skipped' &&
      Array.isArray(writer.steps) && writer.steps.length===0) return;
  check(prepare.conclusion==='success' && writer.conclusion==='failure' &&
    C.stepResult(prepare,'Check APP authority and rehearse both directions before the shared window')==='success' &&
    skippedChannel(writer.steps),'manager3_write_unknown');
  const artifacts=R.boundedList(await api('GET',R.API_ROOT+'/actions/runs/'+run.id+
    '/artifacts?per_page=100'),'artifacts','manager3_operation_artifacts');
  check(artifacts.length===0,'manager3_write_unknown');
}

// Grant times identify commands across actions, including skipped writers.
// Check uniqueness before filtering the evidence used by the UI verifier.
function rememberGrant(seen, grant) {
  check(!seen.has(grant),'manager3_operation_origin');
  seen.add(grant);
}

async function inspect(api, runs, context, binding, location) {
  const H = require('./manager3_app_history');
  const A = require('./manager3_app_admission');
  const seen = new Set();
  const results = [];
  let own = false;
  for (const run of runs) {
    if (run.path !== A.ROUTE) continue;
    // Only a new UI grant must postdate all prior UI runs. A proven
    // no-write still leaves ordinary APP admission independent.
    if (context.manager3 && context.manager3.run_id !== String(run.id))
      check(H.endedBeforeGrant(run,context.manager3.slot.grant_at),'manager3_operation_overlap');
    const title = command.exec(run.display_title);
    if (!title) {
      const legacy = /^m3-ui:v1:(activate|rollback|publish|restore|retire):/.exec(run.display_title);
      check(legacy, 'manager3_operation_unknown');
      // Revalidate a historical paired rollback only with its own exact busy lease.
      if (run.status === 'completed') {
        check(run.conclusion === 'success','manager3_legacy_unconfirmed');
      } else {
        check(context.publisher && context.publisher.comment_id === binding.comment_id &&
          context.publisher.owner_id === binding.owner_id, 'manager3_operation_busy');
        H.ownerRun(run,context.baseSha,legacy[1],context.publisher,false);
      }
      continue;
    }
    const [,action,comment,grant] = title;
    check(positive(run.id) && A.repository(run.repository) && A.repository(run.head_repository) &&
      run.actor?.id === A.OWNER && run.triggering_actor?.id === A.OWNER && binding.owner_id === A.OWNER &&
      comment === String(binding.comment_id) && R.stamp(grant) && grant <= run.created_at,'manager3_operation_origin');
    rememberGrant(seen,grant);
    const current = context.manager3;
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
      if(run.id===50025828278) {
        // Temporary read-only admission for one compatible APP. Never a
        // new UI command and never evidence of a write-free refusal.
        check(!context.manager3&&context.repository===R.REPOSITORY&&context.baseSha==='e2abef8d9692bd67f67c1ed0ac14a97c239db931'&&
          context.prNumber===2104&&context.headSha==='f057acbca3e08b32e1bcf9a3dd95395064cb9e4d'&&runs.filter(r=>r.path===A.ROUTE).length===1&&
          (!context.publisher||(R.stamp(context.publisher.updated_at)&&context.publisher.updated_at>'2026-12-17T11:29:35Z'))&&
          action==='publish'&&grant==='2026-12-17T09:55:52Z'&&binding.comment_id===6930365076&&
          binding.owner_id===A.OWNER&&location.record.sha===context.baseSha&&
          location.record_digest==='37dea97ad3cf350573e0bf8da235570e09434211011585cf48fe25db52b6b374',
          'manager3_return_target');
        const M=require('./manager3_reconciled_2087');
        const parent=await api('GET',R.API_ROOT+'/actions/runs/49909874713');
        const interval=await M.inventory(api,parent,context.baseSha,undefined,true);
        const first=await M.evidence(api,parent);
        const p=first.proof.publisher;
        const old=await R.readRecord(api,'98b06a06ce9f1d88752d4c791ef36a7d48704610');
        await R.requireAncestry(api,old.commit,location.commit);
        const proof=M.confirm(first,parent,{slot:p.slot,pr:p.pr,base:p.base,source:p.source,
          version:p.version,previous:p.previous,action:p.action},old);
        const tip='0924a98703cc542dc36e358441b3724a7a3c858f';
        await readCopy(api,first.ref,tip);
        await readCopy(api,proof,tip);
        const back=await require('./manager3_returned_2100').evidence(api,first.proof,location);
        check(back.receipt.target===p.version&&back.receipt.run_id==='50041968530'&&
          (await api('GET',R.API_ROOT+'/git/ref/heads/manager3-receipts')).object?.sha===tip,
          'manager3_return_changed');
        await M.inventory(api,parent,context.baseSha,interval,true);
        results.push({run:run.id,state:'confirmed_and_restored',restore:back.receipt.run_id});
        continue;
      }
      await noWrite(api,run);
      results.push({run:run.id,state:'no_write'});
      continue;
    }
    R.runIdentity(run,origin);
    if (context.publisher) check(R.stamp(run.updated_at) && context.publisher.updated_at > run.updated_at,
      'manager3_operation_overlap');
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

// Verification of an already installed UI may span more than one APP base.
// A failed preparation is ignorable only with the exact original native jobs.
async function withoutCleanRefusals(api, runs, commentId) {
  check(positive(commentId),'manager3_operation_origin');
  const A = require('./manager3_app_admission');
  const kept = [], seen = new Set();
  for (const run of runs) {
    const title = command.exec(run.display_title);
    if (title) {
      check(title[2] === String(commentId),'manager3_operation_origin');
      rememberGrant(seen,title[3]);
    }
    if (!title || run.status !== 'completed' || run.conclusion !== 'failure') {
      kept.push(run);
      continue;
    }
    check(positive(run.id) && R.sha(run.head_sha) && R.stamp(title[3]) && title[3] <= run.created_at &&
      A.repository(run.repository) && A.repository(run.head_repository) &&
      run.actor?.id === A.OWNER && run.triggering_actor?.id === A.OWNER,'manager3_operation_origin');
    R.runIdentity(run,{id:run.id,attempt:1,head:run.head_sha,workflow:A.ROUTE,event:'workflow_dispatch',
      conclusion:'failure'});
    await noWrite(api,run);
  }
  return kept;
}

// The original, successful workflow has already read the ZIP back. Only its
// native step can pin the archive ID and digest. Storage has no authority.
async function original(api, run, job, name, now=Date.now()) {
  const rows=job.steps.filter(step=>step.name.startsWith(terminal));
  const match=rows.length===1 && /^Read back the original Manager3 archive — ([1-9][0-9]*) — ([a-f0-9]{64})$/.exec(rows[0].name);
  check(match && positive(Number(match[1])) && C.stepResult(job,rows[0].name)==='success',
    'manager3_operation_terminal');
  const id=Number(match[1]), digest='sha256:'+match[2];
  const inventory=R.boundedList(await api('GET',R.API_ROOT+'/actions/runs/'+run.id+'/artifacts?per_page=100'),
    'artifacts','incomplete_artifacts');
  const candidates=inventory.filter(item=>item.name===name || item.id===id);
  const [meta]=candidates;
  check(candidates.length<=1 && (!meta || (meta.id===id && meta.digest===digest && meta.name===name &&
    meta.workflow_run?.id===run.id && meta.workflow_run.head_sha===run.head_sha &&
    meta.workflow_run.head_branch==='main' && typeof meta.expired==='boolean')), 'manager3_operation_terminal');
  if (meta && !meta.expired) {
    return {meta,proof:await R.artifactJson(api,meta,'manager3-result.json',run,name)};
  }
  // Do not mask a transport error, an early disappearance or a replaced ZIP.
  check(R.stamp(run.updated_at) && now>=Date.parse(run.updated_at)+7*86400000,'manager3_archive_missing');
  const zip=await readCopy(api,{run:run.id,artifact:id,digest});
  return {meta:{id,digest},proof:R.archiveJson(zip,'manager3-result.json')};
}

function copyPath({run,artifact,digest}) {
  check(positive(run) && positive(artifact) && /^sha256:[a-f0-9]{64}$/.test(digest),'manager3_archive_identity');
  return 'manager3-receipts/'+run+'/'+artifact+'.zip';
}

// The archive branch stores bytes, never the authority to accept a receipt.
// Resolve a commit, check its blob and the original native SHA-256, then
// confirm the branch did not change during the read.
async function readCopy(api, ref, expected) {
  const path=copyPath(ref);
  const head=async()=>{
    const row=await api('GET',R.API_ROOT+'/git/ref/heads/manager3-receipts');
    check(row.ref==='refs/heads/manager3-receipts' && row.object?.type==='commit' &&
      R.sha(row.object.sha),'manager3_archive_ref');
    return row.object.sha;
  };
  const commit=await head();
  check(expected===undefined || expected===commit,'manager3_archive_changed');
  const copy=await api('GET',R.API_ROOT+'/contents/'+path+'?ref='+commit);
  check(copy?.type==='file' && copy.path===path && copy.encoding==='base64' && typeof copy.content==='string' &&
    positive(copy.size) && copy.size<=1048576 && copy.content.length<2*1048576,'manager3_archive_missing');
  const encoded=copy.content.replace(/\n/g,'');
  const zip=Buffer.from(encoded,'base64');
  check(zip.length===copy.size && encoded===zip.toString('base64') &&
    'sha256:'+require('node:crypto').createHash('sha256').update(zip).digest('hex')===ref.digest,
    'artifact_digest_mismatch');
  check(R.gitBlob(zip)===copy.sha && await head()===commit,'manager3_archive_changed');
  return zip;
}

module.exports = {gate,validateGrant,inspect,terminal,withoutCleanRefusals,original,copyPath,readCopy};
