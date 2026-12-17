'use strict';
// Offline post-return regression. Compare the three original ZIPs on one
// archival commit with first-attempt metadata. No deployment or grant code.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const A=require('../tools/manager3_app_admission');
const O=require('../tools/manager3_operation_state');
const H=require('../tools/manager3_app_history');
const V=require('../tools/manager3_proof_2100');
const C=require('../tools/release_slot_close');
const snap=require('./manager3_2102_snapshot.json');
const {input,observation}=V;
const record=R.parseJson(fs.readFileSync('../installation/deploy_status.json'));
const digest=b=>createHash('sha256').update(b).digest('hex');
const app='e2abef8d9692bd67f67c1ed0ac14a97c239db931';
const caller='25e607a027b91da05bafae496c3a7bfe9c74f448';
const branch='prep/m3-return-2100-20261217';
const check=(ok)=>R.requireValue(ok,'chain_mismatch');
function verify({inventory,rows:[before,seen,after],onApp},bytes){
  const run=after.run;
  check(R.same(inventory.map(r=>r.id).sort(),[49909874713,49921350445,49925835284,50025828278,observation.run,run.id].sort()));
  for(const row of [before,seen,after]){
    const {meta,run}=row;
    check(R.same(inventory.find(i=>i.id===run.id),run)&&meta.expired===false&&
      meta.workflow_run.id===run.id&&meta.workflow_run.head_sha===run.head_sha&&
      meta.workflow_run.head_branch===run.head_branch&&meta.size_in_bytes===bytes[run.id].length&&
      'sha256:'+digest(bytes[run.id])===meta.digest&&R.stamp(meta.created_at)&&
      run.created_at<=meta.created_at&&meta.created_at<=run.updated_at);
  }
  V.shape(before.run,before.jobs,[before.meta]);
  V.observe(seen.run,seen.jobs,[seen.meta]);
  const read=R.archiveJson(bytes[seen.run.id],'manager3-read.json');
  V.reading(read);
  R.runIdentity(run,{id:50041968530,attempt:1,head:caller,workflow:A.ROUTE,branch,event:'workflow_dispatch'});
  check(after.meta.id===17108369238&&after.meta.digest==='sha256:038611ea1cd6e4f1690b139f79153addd94460883eb123f67e5c5dd849ff2f96'&&
    run.workflow_id===454798596&&run.actor.id===A.OWNER&&run.triggering_actor.id===A.OWNER&&
    A.repository(run.repository)&&A.repository(run.head_repository)&&run.updated_at>run.created_at&&
    R.same(onApp,[before.run]));
  const writer=after.jobs.find(j=>j.name==='manager3-interface');
  const prepare=after.jobs.find(j=>j.name==='prepare');
  check(after.jobs.length===2&&writer&&prepare&&writer.id!==prepare.id&&after.jobs.every(j=>
    R.positive(j.id)&&j.run_id===run.id&&j.run_attempt===1&&j.head_sha===caller&&
    j.status==='completed'&&j.conclusion==='success')&&
    C.stepResult(prepare,'Check APP authority and rehearse both directions before the shared window')==='success'&&
    [O.gate,'Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result',
      O.terminal+' — '+after.meta.id+' — '+after.meta.digest.slice(7)].every(s=>C.stepResult(writer,s)==='success')&&
    after.meta.name==='manager3-confirmed-'+run.id);
  const proof=({run})=>R.archiveJson(bytes[run.id],'manager3-result.json');
  const f=proof(before),b=proof(after);
  check(R.digest(record)==='37dea97ad3cf350573e0bf8da235570e09434211011585cf48fe25db52b6b374'&&
    record.sha===app&&R.digest(f)==='982ecfb38d40fa03806e43ae3b15737c129de87f91932bf12e6cb57af313e34b'&&
    R.same(f.pin,b.pin)&&R.same(b.publisher.ci,V.originalCI)&&b.publisher.merge===V.inputMerge&&
    b.publisher.record_sha256===R.digest(record)&&R.same(f.publisher.ci,b.publisher.ci));
  const grant=b.slot.grant_at;
  check(grant==='2026-12-17T11:25:55Z'&&grant>observation.ended&&grant<=run.created_at&&
    run.display_title==='m3-ui:v2:restore:6930365076:'+grant&&R.same(b.slot,{...input.slot,grant_at:grant})&&
    R.same(b.publisher,{...f.publisher,action:'restore',slot:b.slot,...H.origin(run,b.slot),
      body_sha256:b.publisher.body_sha256})&&/^[a-f0-9]{64}$/.test(b.publisher.body_sha256));
  for(const [result,row,action] of [[f,before,'publish'],[b,after,'restore']]){
    H.confirm({proof:result},row.run,{publisher:result.publisher,record},action);
    check(result.https==='verified'&&result.resources===8&&R.stamp(result.verified_at)&&
      result.verified_at>=row.run.created_at&&result.verified_at<=row.run.updated_at&&
      result.verified_at<H.origin(row.run).expires_at&&result.receipt.previous_profile==='conditional');
  }
  check(read.writer_sha256===f.receipt.writer_sha256&&read.intents.at(-1)===f.receipt.intent_sha256&&
    b.receipt.writer_sha256===read.writer_sha256&&b.receipt.intent_sha256!==f.receipt.intent_sha256&&
    b.receipt.active===read.active&&b.receipt.target===read.previous&&
    R.same(b.receipt.served,read.retained)&&R.same(b.receipt.retained,read.served)&&
    JSON.parse(b.pin.read_manifest).read.transcript==='full');
}
async function main(){
  const bytes=Object.fromEntries(snap.rows.map(({run,meta})=>[run.id,fs.readFileSync(
    '../archive/'+O.copyPath({run:run.id,artifact:meta.id,digest:meta.digest}))]));
  verify(snap,bytes);
  console.log('PASS distinct APP, caller, source and grants, confirmed full -> conditional, matching writer and intent chain');
  const changed=[
    x=>x.inventory.pop(), x=>x.inventory.push(x.inventory[0]),x=>x.onApp.push(x.rows[2].run),
    x=>x.rows[0].jobs.pop(),x=>x.rows[1].jobs.pop(),x=>x.rows[2].jobs.pop(),
    x=>x.rows[2].jobs[0].head_sha=app, x=>x.rows[2].meta.id++,x=>x.rows[2].meta.workflow_run.head_branch='main',
    x=>x.rows[0].meta.expired=true,x=>x.rows[1].meta.digest=x.rows[0].meta.digest,
    x=>x.rows[2].meta.size_in_bytes++,x=>x.rows[2].meta.workflow_run.head_sha=input.source
  ];
  for(const mutate of changed){
    const fixture=R.clone(snap);
    mutate(fixture);
    assert.throws(()=>verify(fixture,bytes),R.Refusal);
  }
  for(const {run:{id}} of snap.rows){
    const corrupt=Buffer.from(bytes[id]);
    corrupt[corrupt.length-1]^=1;
    assert.throws(()=>verify(snap,{...bytes,[id]:corrupt}),R.Refusal);
  }
  console.log('PASS '+(changed.length+3)+' history, job, metadata and archive changes refused');
  // The installed guard enumerates by installed SHA. The branch restore
  // is outside that projection. Neither a free nor a held APP check may
  // silently classify the committed failed publication as no-write.
  const before=snap.rows[0];
  const api=async(method,url)=>{
    assert.equal(method,'GET');
    assert.equal(url,R.API_ROOT+'/actions/runs/50025828278/attempts/1/jobs?per_page=100');
    return {jobs:before.jobs,total_count:before.jobs.length};
  };
  const binding=record.repository_release.closure.binding;
  for(const publisher of [undefined,{comment_id:binding.comment_id,owner_id:binding.owner_id,
      updated_at:R.iso(()=>Date.parse(snap.rows[2].run.updated_at)+1000)}]){
    await assert.rejects(O.inspect(api,snap.onApp,{baseSha:app,publisher},binding,{record}),
      {code:'manager3_write_unknown'});
  }
  assert.throws(()=>H.ownerRun(snap.rows[2].run,app,'restore',
    R.archiveJson(bytes[snap.rows[2].run.id],'manager3-result.json').slot,true),{code:'untrusted_workflow_run'});
  console.log('PASS reproduced both APP refusals on e2abef8d, branch restore cannot be attributed to main');
}
main().catch(e=>{console.error(e.code||e.name,e.stack.split('\n').filter(l=>l.trim().startsWith('at ')).slice(0,4));process.exitCode=1;});
