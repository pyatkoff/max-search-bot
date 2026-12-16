'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const {execFileSync}=require('node:child_process');
const {createHash}=require('node:crypto');
const R=require('../tools/deployment_release');
const E=require('../tools/manager3_2067_evidence');
const O=require('../tools/manager3_2067_origin');
const M=require('../tools/manager3_2067_reconcile');
const {storedZip}=require('./run_deployment_release_regression');

module.exports=async function cases() {
  const reading=R.parseJson(execFileSync('python3',['-B','-c',
    "import runpy,sys;sys.stdout.buffer.write(runpy.run_path('tests/manager3_inspect_channel_2067_cases.py')['YES'])"]));
  const plan={
    "archives": [
      {
        "artifact": 16923714053,
        "digest": "sha256:ba357cc5b38319d0e25ce085d85fc74dccc25a5c84e4534d80b7772fdb5d3859",
        "prepare": 152869843635,
        "publish": 152870845415,
        "run": 49636033238
      },
      {
        "artifact": 16937050244,
        "digest": "sha256:dd28510e5ef0b33c2e8c5fa53345f8901540d313665f681f61b93635ce46e28b",
        "prepare": 152949365180,
        "publish": 152949996261,
        "run": 49658199036
      },
      {
        "artifact": 16934933781,
        "digest": "sha256:6979a746bf995d820790819976ca89774f869efdb48c07a9d84acdcc4aadb60b",
        "prepare": 152952883805,
        "publish": 152953592013,
        "run": 49659206910
      },
      {
        "artifact": 16937037551,
        "digest": "sha256:3ecc0bf275ce07d0135be5420b663715e77e859beb86e19b8a8e93313f468ff5",
        "prepare": 152957133740,
        "publish": 152958153194,
        "run": 49660402444
      },
      {
        "artifact": 16939692948,
        "digest": "sha256:c643f3ca7aa7fecf9cf16cd86338a8339bbc7cc48c26d09c9f42cb02f6062b0d",
        "prepare": 152987349754,
        "publish": 152987917768,
        "run": 49668877913
      },
      {
        "artifact": 16944031836,
        "digest": "sha256:1f9f263776e04bd5302e530b96065866937b2cad4c8aaef72c2f079380788f67",
        "prepare": 153015786829,
        "publish": 153016382800,
        "run": 49676956943
      },
      {
        "artifact": 16949333556,
        "digest": "sha256:a9ed02153a5af686c18c06fbcfbfcb52232b4977de93197fcfd6124b40515fed",
        "prepare": 153057941640,
        "publish": 153058505049,
        "run": 49689105478
      },
      {
        "artifact": 16952872964,
        "digest": "sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848",
        "prepare": 153082177148,
        "publish": 153082680955,
        "run": 49696262569
      }
    ],
    "base": "1ac8d1e730470dd1454a61ae138677706f82e75d",
    "binding": "f5b3392da3893b9798ca726baa5266879aa00fa3766ccbd095a20e10fa432245",
    "expected_sha256": "b170f24ecfeb9f000d5401770dbaeed7c3d3d96c25ffea45d6bee717c14ab604",
    "failure": {
      "artifact": 16952872964,
      "closer": 49696595073,
      "digest": "sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848",
      "job": 153083282266,
      "parent": 49696262569,
      "phase": "preparation_failed",
      "terminal": "skipped"
    },
    "https_resources": 8,
    "installation": "ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80",
    "perform_actions": false,
    "phase": "expected_reading_only",
    "slot_released": false,
    "source": "2e6063b427d2fec0fa90b35bd3206aebd05f7748"
  };
  const realDigest=R.digest;
  const synthetic=realDigest(reading);
  assert.throws(()=>M.validateReading(reading));
  // Only the isolated fixture can stand in for the exact response. Leave zip,
  // archive proof and all other digest checks on their normal code paths.
  R.digest=value=>realDigest(value)===synthetic?plan.expected_sha256:realDigest(value);
  try {
  M.validateReading(reading);
  for(const key of Object.keys(reading))assert.throws(()=>M.validateReading({...reading,[key]:null}));
  const branch='ops/recover-pr2067-terminal-20261216';
  const base=reading.installed,source='a'.repeat(40);
  const owner={id:226193297},repo={id:1342493152,full_name:R.REPOSITORY};
  const run={id:100,head_sha:source,head_branch:branch,workflow_id:454798596,
    head_repository:repo,repository:repo,path:R.PREFIX+'manager3-ui-route.yml',run_attempt:1,
    status:'completed',conclusion:'success',created_at:'2026-12-16T12:13:01Z',
    event:'push',actor:owner,triggering_actor:owner};
  for(const drift of [{run_attempt:2},{actor:{id:123}},{event:'workflow_dispatch'},{head_branch:'main'}])
    assert.throws(()=>M.observerRun({...run,...drift},source));
  const step=(name,i)=>({name,number:i+1,status:'completed',conclusion:'success'});
  const own=['Authenticate the published interface and the exact reviewed inspection',
    'Read the original locked journal and both retained interfaces',
    'Check the exact journal after the successful publication','Preserve the read-only observation of the original publish'];
  const jobs=['inspect-2067','prepare','manager3-interface'].map((name,i)=>({name,id:144+i,run_id:run.id,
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
  storeArtifact(100,'manager3-read.json','manager3-observation-49696262569-100',reading);
  data.set('/actions/runs/100/attempts/1/jobs?per_page=100',list('jobs',jobs));
  const origin={source,run:300,job:301};
  const closer={...run,id:300,path:R.CLOSER,status:'in_progress',conclusion:null};
  data.set('/actions/runs/300',closer);
  data.set('/git/ref/heads/'+branch,{object:{sha:source}});
  data.set('/git/ref/heads/main',{object:{sha:base}});
  const ref='/issues/comments/6930365076';
  const row={id:6930365076,user:owner,issue_url:'https://api.github.com'+R.API_ROOT+'/issues/1122',
    author_association:'OWNER',body:'PR2067: выпуск занят',updated_at:'2026-12-16T01:49:52Z'};
  const released='PR2066: установлено, выпуск свободен';
  const record='ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80';
  data.set(ref,row);
  let patches=0,lose=false;
  async function api(method,url,body) {
    const p=url.slice(R.API_ROOT.length);
    if(method==='PATCH'){
      assert.equal(p,ref);assert.deepEqual(body,{body:released});patches++;
      if(lose)throw new Error('dropped response');
      Object.assign(row,{body:released,updated_at:'2026-12-16T12:15:00Z'});
      return row;
    }
    assert.equal(method,'GET');
    if(p.startsWith('/actions/workflows/manager3-ui-route.yml/runs?'))return list('workflow_runs',[run]);
    assert.ok(data.has(p),p);
    return data.get(p);
  }
  api.artifact=async meta=>files.get(meta.id);
  await M.observation(api,source,false);
  jobs[1].steps.push(step('unexpected',0));
  await assert.rejects(M.observation(api,source,false),{code:'inspection_shape'});
  jobs[1].steps=[];
  const file=files.get(100);
  files.set(100,Buffer.alloc(file.length));
  await assert.rejects(M.observation(api,source,false),{code:'artifact_digest_mismatch'});
  files.set(100,file);
  const saved=[O.origin,E.prepare,R.readRecord];
  const dir=fs.mkdtempSync(require('node:path').join(require('node:os').tmpdir(),'m3-2067-'));
  const proofFile=dir+'/proof.json';
  try {
    O.origin=async()=>origin;
    E.prepare=async()=>R.clone(plan);
    R.readRecord=async()=>({record_digest:record,record:{repository_release:{closure:{expected_terminal:released}}}});
    const original=plan.binding;
    plan.binding='0'.repeat(64);
    await assert.rejects(M.close({api,env:{},prepare:true,proofFile}),{code:'changed_plan'});
    plan.binding=original;
    const prepared=await M.close({api,env:{},prepare:true,proofFile});
    const body=R.readJson(proofFile);
    assert.equal(body.publish_confirmed,true);
    assert.equal(R.wire(body.plan),R.wire(plan));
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
    [O.origin,E.prepare,R.readRecord]=saved;
    fs.rmSync(dir,{recursive:true,force:true});
  }
  } finally { R.digest=realDigest; }
  console.log('Manager3 #2067 confirmed publication and single terminal readback tested on fixtures');
};
