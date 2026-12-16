'use strict';
// GET only. Authenticate the two archives separately, then require their exact linkage.
const R=require('../tools/deployment_release');
const assert=require('node:assert/strict');
const {verifyPair}=require('./manager3_evidence_pair_2087');
const {readback}=require('../tools/manager3_app_publish');

async function main() {
  const api=R.makeReadApi(process.env.GITHUB_TOKEN);
  api.transientReads=false;
  const responses=new Map(),archives=new Map();
  async function get(method,path) {
    assert.equal(method,'GET');
    const value=await api(method,path);
    if(responses.has(path)) assert.ok(R.same(value,responses.get(path)));
    responses.set(path,value);
    return value;
  }
  get.artifact=async meta=>{
    const data=await api.artifact(meta);
    archives.set(meta.id,Buffer.from(data));
    return data;
  };
  const location=await R.readRecord(get);
  const {proof,originals}=await verifyPair(get,location);
  assert.equal(archives.size,2);
  assert.equal(await readback(proof.receipt,proof.pin),8);
  assert.equal((await R.readRecord(get)).record_digest,location.record_digest);
  console.log('Original publication and observation agree, eight HTTPS resources checked');
  let cases=0;
  async function refuse(change,corrupt,installation=location) {
    const replay=async (method,path)=>{
      assert.equal(method,'GET');
      const value=R.clone(responses.get(path));
      change(path,value);
      return value;
    };
    replay.artifact=async meta=>{
      const bytes=Buffer.from(archives.get(meta.id));
      if(corrupt===meta.id) bytes[0]^=1;
      return bytes;
    };
    await assert.rejects(verifyPair(replay,installation),R.Refusal);
    cases++;
  }
  for(const run of originals){
    const path=R.API_ROOT+'/actions/runs/'+run.id;
    for(const mutate of [v=>v.run_attempt++,v=>v.actor.id++,v=>v.head_sha='0'.repeat(40),
      v=>v.updated_at=v.created_at,v=>v.event='workflow_run']) {
      await refuse((p,v)=>{if(p===path)mutate(v);});
    }
    await refuse((p,v)=>{if(p.startsWith(path+'/attempts/'))v.jobs[0].steps.push({name:'other'});});
    await refuse((p,v)=>{if(p.startsWith(path+'/artifacts'))v.total_count++;});
  }
  for(const id of archives.keys()) await refuse(()=>{},id);
  await refuse(()=>{},null,{...location,record_digest:'0'.repeat(64)});
  console.log('Refused altered evidence in '+cases+' cases');
}
main().catch(e=>{console.error(e instanceof R.Refusal?e.code:'unconfirmed');process.exitCode=1;});
