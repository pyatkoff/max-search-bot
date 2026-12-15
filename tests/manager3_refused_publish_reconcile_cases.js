'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const {execFileSync}=require('node:child_process');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const E=require('../tools/manager3_refused_publish_evidence');
const O=require('../tools/manager3_refused_publish_origin');
const M=require('../tools/manager3_refused_publish_reconcile');
const {storedZip}=require('./run_deployment_release_regression');

module.exports=async function cases() {
  const reading=R.parseJson(execFileSync('python3',['-B','-c',
    "import runpy,sys;sys.stdout.buffer.write(runpy.run_path('tests/manager3_inspect_channel_cases.py')['YES'])"]));
  const lines=["2026-12-15T15:00:17.4506228Z   PREPARED_BINDING: 61bf6537ab9b5d36b2703d8164ff99c9b7638539cb6349c594ba8097c24e6c8a","2026-12-15T15:00:57.1553976Z Manager3 delivery stopped: BlockingIOError","2026-12-15T15:00:57.1748168Z Manager3 stopped. Retain #1122 and reconcile before any further operation. manager3_unknown","2026-12-15T15:00:57.1847511Z ##[error]Process completed with exit code 1.","2026-12-15T15:00:57.3177492Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."];
  const log=Buffer.from(lines.join('\n'));
  assert.deepEqual(M.selected(log),lines);
  assert.throws(()=>M.selected(Buffer.concat([log,Buffer.from('\n'+lines[2])])));
  M.validateReading(reading);
  for(const key of Object.keys(reading))assert.throws(()=>M.validateReading({...reading,[key]:null}));
  const branch='ops/recover-pr2059-terminal-20261215';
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
    'Check that the refused publish never entered the journal','Preserve the read-only observation of the original publish'];
  const jobs=['inspect-2059','prepare','manager3-interface'].map((name,i)=>({name,id:144+i,run_id:run.id,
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
  storeArtifact(100,'manager3-read.json','manager3-observation-49569657479-100',reading);
  data.set('/actions/runs/100/attempts/1/jobs?per_page=100',list('jobs',jobs));
  const origin={source,run:300,job:301};
  const closer={...run,id:300,path:R.CLOSER,status:'in_progress',conclusion:null};
  data.set('/actions/runs/300',closer);
  data.set('/git/ref/heads/'+branch,{object:{sha:source}});
  data.set('/git/ref/heads/main',{object:{sha:base}});
  const ref='/issues/comments/6930365076';
  const row={id:6930365076,user:owner,issue_url:'https://api.github.com'+R.API_ROOT+'/issues/1122',
    author_association:'OWNER',body:'PR2059: выпуск занят',updated_at:'2026-12-15T14:58:09Z'};
  const released='PR2058: установлено, выпуск свободен';
  const record='8bea4dc92bdbf1e3109af7aad9e166b4f780a3f4f037358a4dc0ce46e735d546';
  data.set(ref,row);
  let patches=0,lose=false;
  async function api(method,url,body) {
    const p=url.slice(R.API_ROOT.length);
    if(method==='PATCH'){
      assert.equal(p,ref);assert.deepEqual(body,{body:released});patches++;
      if(lose)throw new Error('dropped response');
      Object.assign(row,{body:released,updated_at:'2026-12-15T15:15:00Z'});
      return row;
    }
    assert.equal(method,'GET');
    if(p.startsWith('/actions/workflows/manager3-ui-route.yml/runs?'))return list('workflow_runs',[run]);
    assert.ok(data.has(p),p);
    return data.get(p);
  }
  api.artifact=async meta=>files.get(meta.id);
  api.jobLog=async id=>{assert.equal(id,152632355302);return log;};
  await M.observation(api,source,false);
  jobs[1].steps.push(step('unexpected',0));
  await assert.rejects(M.observation(api,source,false),{code:'inspection_shape'});
  jobs[1].steps=[];
  const file=files.get(100);
  files.set(100,Buffer.alloc(file.length));
  await assert.rejects(M.observation(api,source,false),{code:'artifact_digest_mismatch'});
  files.set(100,file);
  const published=[49538479731,49539748819].map(run=>({run}));
  const priors=new Map();
  for(const [i,[id,job,artifact,digest]] of [
    [49538973805,152522749535,16879311475,'1bd00897fe285ae5d362005749ee9aa7d38690f64aa8191f5883943afcfd40d1'],
    [49540254364,152527277888,16880316830,'3105293cafd8fa143183907e351d134300b972ac87eafaa2d03a41697f1c54ad']
  ].entries()){
    data.set('/actions/runs/'+id,{...run,id,head_sha:'99302834933c9154587458ab3c2a6c2fb0d43657',head_branch:'main',path:R.CLOSER,
      event:'workflow_run',display_title:'m3-return:v1:'+published[i].run+':1'});
    const proof={closer:id,job,action:'publish',installation:'1e211ed6af85b423e09edfb6ff9ff67126ddb736751fbe882b1c5e284aa40189',expected_terminal:'PR2051: установлено, выпуск свободен',transition:published[i]};
    priors.set(artifact,proof);
    data.set('/actions/artifacts/'+artifact,{id:artifact,digest:'sha256:'+digest,name:'manager3-rotation-'+id+'-'+R.digest(proof)});
  }
  const saved=[O.origin,E.evidence,R.readRecord,R.artifactJson];
  const dir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'m3-refusal-'));
  const proofFile=dir+'/proof.json';
  try {
    O.origin=async()=>origin;
    E.evidence=async()=>({publication_archives:published});
    R.readRecord=async()=>({record_digest:record,record:{repository_release:{closure:{expected_terminal:released}}}});
    R.artifactJson=async(...args)=>priors.get(args[1].id)||saved[3](...args);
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
  console.log('Manager3 refused publish: locked observation, original evidence and single metadata update verified');
};
