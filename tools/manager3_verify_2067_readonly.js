'use strict';
const R=require('./deployment_release');
const {verify}=require('./manager3_ui_verify');
const {verifyPreviousRelease}=require('./release_priority');
const {receipt}=require('./manager3_2067_receipt');
const assert=require('node:assert/strict');
const pins={"run":49696262569,"action":"publish","pr":2067,"slot":{"comment_id":6930365076,"owner_id":226193297,"updated_at":"2026-12-16T01:49:52Z"},"base":"1ac8d1e730470dd1454a61ae138677706f82e75d","source":"2e6063b427d2fec0fa90b35bd3206aebd05f7748","version":"fe839f3c5b5f4cb0bb2b9bb5d4a07f2b07a8e6f79ea50fdea1bb77aaf40620a1-49b07440edd8823953ab07a37f4186d4faeae9b7cdef51d708ce57cf8c010756","previous":"bundled","installed":"1ac8d1e730470dd1454a61ae138677706f82e75d"};
async function check() {
  const token=process.env.GITHUB_TOKEN;
  const api=R.makeReadApi(token);
  api.transientReads=false;
  const result=await verify({api,pins});
  assert.equal(result.slot_restored,true);
  assert.equal(result.https_resources,8);
  assert.equal(result.perform_actions,false);
  assert.equal(result.deploy,'49690076522');
  assert.equal(result.target_at_switch,pins.version);
  console.log(R.wire(result));
  const responses=new Map();
  const copy=async(method,path)=>{
    assert.equal(method,'GET');
    if(!responses.has(path))responses.set(path,await api(method,path));
    return R.clone(responses.get(path));
  };
  copy.artifact=api.artifact;
  const parent=await copy('GET',R.API_ROOT+'/actions/runs/'+pins.run);
  const failed=await copy('GET',R.API_ROOT+'/actions/runs/49696595073');
  const installed=(await R.readRecord(api)).record_digest;
  const validate=(read=copy,child=failed,digest=installed,transition=result.operation)=>
    receipt(read,parent,child,digest,transition);
  assert.equal(R.wire(await validate()),R.wire(result.closer));
  await assert.rejects(validate(copy,{...failed,conclusion:'success'}));
  await assert.rejects(validate(copy,failed,'0'.repeat(64)));
  const corrupt=[
    [result.closer.run,'artifacts',a=>a.artifacts[0].digest='sha256:'+'1'.repeat(64)],
    [result.closer.run,'attempts/1/jobs',a=>a.jobs.find(j=>j.id===result.closer.job).conclusion='failure'],
    [failed.id,'attempts/1/jobs',a=>a.jobs.find(j=>j.id===153083282266).steps[2].conclusion='success'],
    [failed.id,'artifacts',a=>a.total_count++]
  ];
  for(const [id,path,change] of corrupt) {
    let count=0;
    const read=async(method,url)=>{
      const item=await copy(method,url);
      if(url===R.API_ROOT+'/actions/runs/'+id+'/'+path+'?per_page=100'){change(item);count++;}
      return item;
    };
    read.artifact=api.artifact;
    await assert.rejects(validate(read));
    assert.equal(count,1);
  }
  console.log("negative_cases=6");
  await verifyPreviousRelease({repository:R.REPOSITORY,baseSha:pins.base,now:Date.now()},token,fetch);
  console.log(R.wire({...result,previous_release:'confirmed',negative_cases:6}));
}
check().catch(err=>{console.error('unconfirmed',err.code||'unknown');process.exitCode=1;});
