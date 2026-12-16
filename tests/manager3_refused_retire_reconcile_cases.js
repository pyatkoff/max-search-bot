'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const {execFileSync}=require('node:child_process');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const E=require('../tools/manager3_refused_retire_evidence');
const O=require('../tools/manager3_refused_retire_origin');
const M=require('../tools/manager3_refused_retire_reconcile');
const {storedZip}=require('./run_deployment_release_regression');

module.exports=async function cases() {
  const reading={
  "active": "fe839f3c5b5f4cb0bb2b9bb5d4a07f2b07a8e6f79ea50fdea1bb77aaf40620a1-49b07440edd8823953ab07a37f4186d4faeae9b7cdef51d708ce57cf8c010756",
  "installed": "214c33cb2d7fb2c60cad252760feaadf672fb0e1",
  "intents": [
    "00292b2409261d69c669c86ca6a7308708901952e7b73023962e254f41642a6a",
    "553c496477dc3e8edb4645282b2255a45a96afe6b75f768daebe9cae91282060",
    "f55322565c8aa49a8e53a57ba939440662b37ca2e2d0cea1641cf0b5b8f0191a",
    "74b208bd0b08c032ea1eb42094758f9112444fc3f8af420e03b27eb490b0515f",
    "f4f7a520a3bd99935c27fcdb55f9a8398a372cd16778d193e1b6e18150440950",
    "645acc21d264674eaaccc27f7c557717b373c8129cd77cf798d687ee17feb647",
    "7f5daf6058fd8c2373a88a9a46d9ccf3d21159920f8a56cfa1c8ee94c06cddb9",
    "ca999eaddc54cc45bcc031ccbec282904b6ee7f01f7046219b640d70da43628f"
  ],
  "pending": false,
  "perform_actions": false,
  "phase": "observed",
  "php_assets": 8,
  "prefix": "6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af",
  "previous": "bundled",
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "schema": "anytour.manager3-inspect-2075.v1",
  "sequence": 10,
  "served": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "writer_sha256": "e9e0e2a724494860e8efac257fba4cfce5795f3044f1341968d394577bc6338d",
  "failed_run_in_journal": false
};
  const lines=[
  "2026-12-16T16:11:04.0522140Z   PREPARED_BINDING: de09e718296860b437c5b6407475b7e2082f7967881b493b41ac0f1b23e7d416",
  "2026-12-16T16:11:07.1693090Z Manager3 stopped. Retain #1122 and reconcile before any further operation. transport_failed",
  "2026-12-16T16:11:07.1792481Z ##[error]Process completed with exit code 1.",
  "2026-12-16T16:11:07.3315351Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."
];
  const log=Buffer.from(lines.join('\n'));
  assert.deepEqual(M.selected(log),lines);
  assert.throws(()=>M.selected(Buffer.concat([log,Buffer.from('\n'+lines[2])])));
  M.validateReading(reading);
  for(const key of Object.keys(reading))assert.throws(()=>M.validateReading({...reading,[key]:null}));
  const branch='ops/recover-pr2075-terminal-20261216';
  const base=reading.installed,source='a'.repeat(40);
  const owner={id:226193297},repo={id:1342493152,full_name:R.REPOSITORY};
  const run={id:100,head_sha:source,head_branch:branch,workflow_id:454798596,
    head_repository:repo,repository:repo,path:R.PREFIX+'manager3-ui-route.yml',run_attempt:1,
    status:'completed',conclusion:'success',created_at:'2026-12-15T15:13:01Z',
    event:'push',actor:owner,triggering_actor:owner};
  for(const drift of [{run_attempt:2},{actor:{id:123}},{event:'workflow_dispatch'},{head_branch:'main'}])
    assert.throws(()=>M.observerRun({...run,...drift},source));
  const step=(name,i)=>({name,number:i+1,status:'completed',conclusion:'success'});
  const own=['Authenticate the original refusal and the exact reviewed inspection',
    'Read the original locked journal and both retained interfaces',
    'Check that the refused retire never entered the journal','Preserve the read-only observation of the original retire'];
  const jobs=['inspect-2075','prepare','manager3-interface'].map((name,i)=>({name,id:144+i,run_id:run.id,
    run_attempt:1,head_sha:source,status:'completed',conclusion:i?'skipped':'success',steps:i?[]:own.map(step)}));
  const list=(key,rows)=>({total_count:rows.length,[key]:rows});
  const data=new Map(),files=new Map();
  function storeArtifact(id,member,name,body){
    const zip=storedZip(member,body);
    files.set(id,zip);
    data.set('/actions/runs/'+id+'/artifacts?per_page=100',list('artifacts',[{id,name,
      size_in_bytes:zip.length,expired:false,digest:'sha256:'+createHash('sha256').update(zip).digest('hex'),
      created_at:run.created_at,workflow_run:{id,head_sha:source,head_branch:branch}}]));
  }
  storeArtifact(100,'manager3-read.json','manager3-observation-49842103952-100',reading);
  data.set('/actions/runs/100/attempts/1/jobs?per_page=100',list('jobs',jobs));
  const origin={source,run:300,job:301};
  const closer={...run,id:300,path:R.CLOSER,status:'in_progress',conclusion:null};
  data.set('/actions/runs/300',closer);
  data.set('/git/ref/heads/'+branch,{object:{sha:source}});
  data.set('/git/ref/heads/main',{object:{sha:base}});
  const ref='/issues/comments/6930365076';
  const row={id:6930365076,user:owner,issue_url:'https://api.github.com'+R.API_ROOT+'/issues/1122',
    author_association:'OWNER',body:'PR2075: выпуск занят',updated_at:'2026-12-16T16:08:00Z'};
  const released='PR2070: установлено, выпуск свободен';
  const record='8db28ed5dc631c3fac5fa14523f0e98e28b7e7648f3505a3e0eb0503610d447e';
  data.set(ref,row);
  let patches=0,lose=false;
  async function api(method,url,body) {
    const p=url.slice(R.API_ROOT.length);
    if(method==='PATCH'){
      assert.equal(p,ref);assert.deepEqual(body,{body:released});patches++;
      if(lose)throw new Error('dropped response');
      Object.assign(row,{body:released,updated_at:'2026-12-16T16:55:00Z'});
      return row;
    }
    assert.equal(method,'GET');
    if(p.startsWith('/actions/workflows/manager3-ui-route.yml/runs?'))return list('workflow_runs',[run]);
    assert.ok(data.has(p),p);
    return data.get(p);
  }
  api.artifact=async meta=>files.get(meta.id);
  api.jobLog=async id=>{assert.equal(id,153579290889);return log;};
  await M.observation(api,source,false);
  jobs[1].steps.push(step('unexpected',0));
  await assert.rejects(M.observation(api,source,false),{code:'inspection_shape'});
  jobs[1].steps=[];
  const file=files.get(100);
  files.set(100,Buffer.alloc(file.length));
  await assert.rejects(M.observation(api,source,false),{code:'artifact_digest_mismatch'});
  files.set(100,file);
  const saved=[O.origin,E.evidence,R.readRecord,R.artifactJson];
  const dir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'m3-refusal-'));
  const proofFile=dir+'/proof.json';
  try {
    O.origin=async()=>origin;
    E.evidence=async()=>({failed:49842103952, publish_confirmed:false});
    R.readRecord=async()=>({record_digest:record,record:{repository_release:{closure:{expected_terminal:released}}}});
    const prepared=await M.close({api,env:{},prepare:true,proofFile});
    const body=R.readJson(proofFile);
    assert.equal(body.publish_confirmed,false);
    assert.equal(body.observation.reading.active,reading.active);
    const env={PREPARED_RECORD_DIGEST:prepared.record_digest};
    storeArtifact(300,R.PUBLICATION_FILE,prepared.publication_artifact,body);
    const steps=['Prepare continuation of the original pre-write read refusal',
      R.TERMINAL_BINDING_STEP+prepared.record_digest,R.TERMINAL_STEP].map(step);
    Object.assign(steps[2],{status:'in_progress',conclusion:null});
    data.set('/actions/runs/300/attempts/1/jobs?per_page=100',list('jobs',[{name:'release-slot-recovery',
      id:301,head_sha:source,run_id:300,run_attempt:1,status:'in_progress',conclusion:null,steps}]));
    await assert.rejects(M.close({api,env:{}}),{code:'continuation_changed'});
    steps[1].conclusion='failure';
    await assert.rejects(M.close({api,env}),{code:'continuation_steps'});
    steps[1].conclusion='success';
    const stamp=row.updated_at;
    row.updated_at='2026-12-15T13:00:00Z';
    await assert.rejects(M.close({api,env}),{code:'record_changed'});
    row.updated_at=stamp;
    assert.equal(patches,0);
    // Independent simulated attempts. An uncertain PATCH must never be retried.
    lose=true;
    await assert.rejects(M.close({api,env}),{code:'write_unknown'});
    assert.equal(patches,1);
    lose=false;patches=0;
    assert.equal(await M.close({api,env}),'released');
    await assert.rejects(M.close({api,env}),{code:'slot_changed'});
    assert.equal(patches,1);
  } finally {
    [O.origin,E.evidence,R.readRecord,R.artifactJson]=saved;
    fs.rmSync(dir,{recursive:true,force:true});
  }
  console.log('Manager3 refused retire: locked observation, original evidence and single metadata update verified');
};
