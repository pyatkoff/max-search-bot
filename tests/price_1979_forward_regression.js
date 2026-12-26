'use strict';

const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const proof=require('../tools/price_1979_forward');

module.exports=async function testIncident() {
  const c={repository:R.REPOSITORY,prNumber:2165,headSha:proof.HEAD,baseSha:proof.BASE};
  proof.target(c);
  const api=async()=>{throw new Error('unexpected API access');};
  for(const delta of [{prNumber:1979},{prNumber:2166},{headSha:proof.BASE},{baseSha:proof.HEAD},
    {repository:'pyatkoff/poisk-turov-test'},{manager3:true}]) {
    await assert.rejects(proof.prove(api,{...c,...delta}),/wrong_1979_successor/);
  }
  await assert.rejects(proof.prove(api,c),/missing_interface_verifier/);
  assert.throws(()=>proof.baselineBytes({}),/changed_2161_snapshot/);
  assert.throws(()=>proof.baselineBytes({type:'file',path:'deploy_status.json',encoding:'base64',
    sha:'02703b960c02c62f5024d4ba21a45e167b649f91',content:'e30=',size:2}),/changed_2161_bytes/);
  for (const delta of [{pending:true},{perform_actions:true},{guard_active_conflict:false},
    {journal_stable:false},{writer_preserved:false},{tracked_clean:false},{database_queried:true},
    {ui_active:false},{server_active:false},{installed:proof.BASE},{writer_sha256:'0'.repeat(64)}]) {
    assert.throws(()=>proof.observation({...require('./fixtures/price_1979_observation.json'),...delta}),/changed_2166_evidence/);
  }
  proof.observation(require('./fixtures/price_1979_observation.json'));
};
if(require.main===module)module.exports().then(()=>console.log('1979 regression passed'));
