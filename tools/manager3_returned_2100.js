'use strict';
// Cumulative evidence for the return to #2087. No dispatch, grant or APP
// approval. The review head of the recovery caller is distinct from the
// installed SHA. The failed publication remains a failed native attempt.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const O=require('./manager3_operation_state');
const H=require('./manager3_app_history');
const check=value=>R.requireValue(value,'manager3_2100_unconfirmed');
const base='e2abef8d9692bd67f67c1ed0ac14a97c239db931';
const record='37dea97ad3cf350573e0bf8da235570e09434211011585cf48fe25db52b6b374';
const history=[
  {
    "id": 50025828278,
    "head": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
    "branch": "main",
    "event": "workflow_dispatch",
    "conclusion": "failure",
    "created": "2026-12-17T09:56:19Z",
    "ended": "2026-12-17T09:58:57Z",
    "grant": "2026-12-17T09:55:52Z",
    "title": "m3-ui:v2:publish:6930365076:2026-12-17T09:55:52Z",
    "jobs": "f9ebb75ccfee948f85bf3922aed315a9fe59440442cf4ac53bcc2e9db7451922",
    "response": "982ecfb38d40fa03806e43ae3b15737c129de87f91932bf12e6cb57af313e34b",
    "digest": "sha256:8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457",
    "artifact": 17101298503
  },
  {
    "id": 50032495237,
    "created": "2026-12-17T10:33:01Z",
    "ended": "2026-12-17T10:33:30Z",
    "job": 154233594351,
    "jobs": "3eb4361b7aac09a1cff39d027ddbc5341a9cb00f6633cdbaa70cb2d7e1816872",
    "response": "bf5899d88502d554dcdd7b4fe3621c4f46a2a339dac5eb7320d0c6bdcc8fa825",
    "head": "b6ae50a044eb098c171b41eee5506e242f9a4f32",
    "branch": "ops/trace-pr2100-20261217",
    "event": "push",
    "conclusion": "success",
    "title": "m3-ui:v2:::",
    "digest": "sha256:60208b1c7c48a1f85fa6e1b23d7b58ea2b8a5b4ef4577092c55ba785dc42d00f",
    "artifact": 17104797736
  },
  {
    "id": 50041968530,
    "created": "2026-12-17T11:26:23Z",
    "ended": "2026-12-17T11:29:35Z",
    "prepare": 154266183812,
    "job": 154266951171,
    "jobs": "135b5446340189e0a1b3f568b90bf9431caf14aefc3863d5380cb751c0917017",
    "response": "2c34e37a8f2734d5b53f4a8c23f59b8cc25474b499a6d0ff7cd2d63d894e6b1f",
    "head": "25e607a027b91da05bafae496c3a7bfe9c74f448",
    "branch": "prep/m3-return-2100-20261217",
    "event": "workflow_dispatch",
    "conclusion": "success",
    "title": "m3-ui:v2:restore:6930365076:2026-12-17T11:25:55Z",
    "grant": "2026-12-17T11:25:55Z",
    "digest": "sha256:038611ea1cd6e4f1690b139f79153addd94460883eb123f67e5c5dd849ff2f96",
    "artifact": 17108369238
  }
];
const [publication,inspection,restore]=history;
function native(run,spec) {
  R.runIdentity(run,{...spec,attempt:1,workflow:A.ROUTE});
  check(run.id===spec.id&&run.workflow_id===454798596&&run.actor?.id===A.OWNER&&
    run.triggering_actor?.id===A.OWNER&&A.repository(run.repository)&&A.repository(run.head_repository)&&
    run.created_at===spec.created&&run.updated_at===spec.ended&&run.display_title===spec.title);
}

// Account for all three native attempts before evaluating subsequent
// no-write proofs. Never use a matching title to remove an unknown run.
async function boundary(api,rows,installed) {
  check(R.sha(installed));
  for (const spec of history) {
    const matches=rows.filter(r=>r.id===spec.id);
    check(matches.length===1);
    native(matches[0],spec);
  }
  await R.requireAncestry(api,'5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4',base);
  await R.requireAncestry(api,base,installed);
  const later=rows.filter(r=>!history.some(spec=>spec.id===r.id));
  return {later,head:base,previous:restore.ended};
}

async function evidence(api,previous,location) {
  const get=path=>api('GET',R.API_ROOT+path);
  const original=await R.readRecord(api,'c484649c696ce833b0be6309d373bfd6592ce2d6');
  check(original.record_digest===record&&original.record.sha===base&&
    original.record.repository_release.closure.expected_terminal==='PR2098: установлено, выпуск свободен');
  await R.requireAncestry(api,original.commit,location.commit);
  const head=await get('/git/ref/heads/manager3-receipts');
  check(head.ref==='refs/heads/manager3-receipts'&&head.object?.type==='commit'&&R.sha(head.object.sha));
  const results=[];
  for(const spec of history) {
    const path='/actions/runs/'+spec.id;
    const run=await get(path);
    native(run,spec);
    const jobs=R.boundedList(await get(path+'/attempts/1/jobs?per_page=100'),'jobs','manager3_2100_jobs');
    const exact=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
      ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
    check(R.digest(exact)===spec.jobs);
    const files=R.boundedList(await get(path+'/artifacts?per_page=100'),'artifacts','manager3_2100_files');
    const [meta]=files;
    const observed=spec===inspection;
    const name=observed?'manager3-observation-'+publication.id+'-'+spec.id:'manager3-confirmed-'+spec.id;
    const member=observed?'manager3-read.json':'manager3-result.json';
    check(files.length<=1&&(!meta||(meta.id===spec.artifact&&meta.digest===spec.digest&&meta.name===name&&
      meta.workflow_run?.id===spec.id&&meta.workflow_run.head_sha===spec.head&&
      meta.workflow_run.head_branch===spec.branch&&typeof meta.expired==='boolean')));
    // Require all copies on the same immutable tip, even before expiration.
    const copy=await O.readCopy(api,{run:spec.id,artifact:spec.artifact,digest:spec.digest},head.object.sha);
    const proof=R.archiveJson(copy,member);
    check(R.digest(proof)===spec.response);
    if(meta&&!meta.expired){
      const live=await R.artifactJson(api,meta,member,run,name,{branch:spec.branch});
      check(R.same(proof,live));
    } else check(Date.now()>=Date.parse(spec.ended)+7*86400000);
    if(!observed){
      const p=proof.publisher;
      check(p.run_id===String(spec.id)&&p.base===base&&p.pr===2100&&p.previous===previous.receipt.target&&
        p.record_sha256===record&&p.slot.comment_id===6930365076&&p.slot.owner_id===A.OWNER&&
        p.slot.updated_at==='2026-12-17T09:46:25Z'&&p.slot.grant_at===spec.grant&&
        proof.https==='verified'&&proof.resources===8&&proof.receipt.previous_profile==='conditional'&&
        R.stamp(proof.verified_at)&&proof.verified_at>=run.created_at&&proof.verified_at<=run.updated_at&&
        proof.verified_at<p.expires_at);
      H.confirm({proof},run,{record:original.record,publisher:p},spec===publication?'publish':'restore');
    }
    results.push(proof);
  }
  const [out,reading,back]=results;
  const a=out.receipt,b=back.receipt;
  check(reading.installed===base&&reading.sequence===13&&reading.confirmed_run===String(publication.id)&&
    reading.active===a.target&&reading.previous===a.active&&reading.pending===false&&
    reading.profile==='full'&&reading.previous_profile==='conditional'&&reading.intents.at(-1)===a.intent_sha256&&
    reading.writer_sha256===a.writer_sha256&&a.writer_sha256===b.writer_sha256&&
    restore.grant>inspection.ended&&R.same(out.pin,back.pin)&&R.same(out.publisher.ci,back.publisher.ci)&&
    b.active===a.target&&b.target===a.active&&b.target===previous.receipt.target&&
    R.same(previous.receipt.served,b.served)&&R.same(a.served,b.retained)&&R.same(a.retained,b.served));
  return back;
}
module.exports={boundary,evidence};
