'use strict';

// Read-only reconciliation. No terminal proposal, slot write or command renewal.
// A matching JSON reading alone cannot authenticate its origin or freshness.
const R = require('./deployment_release');
const A = require('./manager3_app_admission');
const H = require('./manager3_app_history');
const {originalFailure} = require('./manager3_2067_history');
const {readback} = require('./manager3_app_publish');
const {inspect} = require('./manager3_ui_verify');
const check = R.requireValue;
const base = '1ac8d1e730470dd1454a61ae138677706f82e75d';
const source = '2e6063b427d2fec0fa90b35bd3206aebd05f7748';
const merge = 'acd31364b6c7cd2822badfbc6676abb7067d4dd3';
const version = 'fe839f3c5b5f4cb0bb2b9bb5d4a07f2b07a8e6f79ea50fdea1bb77aaf40620a1-49b07440edd8823953ab07a37f4186d4faeae9b7cdef51d708ce57cf8c010756';
const slot = {comment_id:6930365076,owner_id:226193297,updated_at:'2026-12-16T01:49:52Z'};
const input = {action:'publish',pr:2067,base,source,version,previous:'bundled',slot};
const prefix = '6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af';
// Ordered after the two rotations already checked at #2060. Pin the zip, not just its JSON.
const originals = [
  [49636033238,'262a32293263964372d1e559d8c7cc9a3da0717f','retire',16923714053,
    'sha256:ba357cc5b38319d0e25ce085d85fc74dccc25a5c84e4534d80b7772fdb5d3859'],
  [49658199036,'6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53','publish',16937050244,
    'sha256:dd28510e5ef0b33c2e8c5fa53345f8901540d313665f681f61b93635ce46e28b'],
  [49659206910,'6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53','restore',16934933781,
    'sha256:6979a746bf995d820790819976ca89774f869efdb48c07a9d84acdcc4aadb60b'],
  [49660402444,'6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53','publish',16937037551,
    'sha256:3ecc0bf275ce07d0135be5420b663715e77e859beb86e19b8a8e93313f468ff5'],
  [49668877913,'6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53','restore',16939692948,
    'sha256:c643f3ca7aa7fecf9cf16cd86338a8339bbc7cc48c26d09c9f42cb02f6062b0d'],
  [49676956943,'ab78e8122c407a2dfde2f0140a35f4c0dc493d49','publish',16944031836,
    'sha256:1f9f263776e04bd5302e530b96065866937b2cad4c8aaef72c2f079380788f67'],
  [49689105478,'ab78e8122c407a2dfde2f0140a35f4c0dc493d49','restore',16949333556,
    'sha256:a9ed02153a5af686c18c06fbcfbfcb52232b4977de93197fcfd6124b40515fed'],
  [49696262569,'1ac8d1e730470dd1454a61ae138677706f82e75d','publish',16952872964,
    'sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848']
];

function compareObservation(reading, proofs) {
  check(Array.isArray(proofs) && proofs.length===originals.length,'manager3_2067_count');
  const intents = proofs.map(({receipt},i)=>{
    check(receipt.phase==='rotation_confirmed' && receipt.run_id===String(originals[i][0])
      && receipt.installed===originals[i][1] && typeof receipt.intent_sha256==='string'
      && /^[a-f0-9]{64}$/.test(receipt.intent_sha256),'manager3_2067_intent');
    return receipt.intent_sha256;
  });
  const {receipt:r,pin} = proofs.at(-1);
  check(new Set(intents).size===intents.length && r.source===source && r.pr===2067
    && r.target===version && r.active==='bundled' && r.previous==='bundled'
    && R.same(r.served,pin.assets) && R.same(r.retained,pin.bundled)
    && typeof r.writer_sha256==='string' && /^[a-f0-9]{64}$/.test(r.writer_sha256)
    && R.same(reading,{schema:'anytour.manager3-inspect-2067.v1',phase:'observed',
      installed:base,active:version,previous:'bundled',sequence:2+originals.length,prefix,
      intents,writer_sha256:r.writer_sha256,served:r.served,retained:r.retained,
      pending:false,php_assets:8,perform_actions:false}),'manager3_2067_observation');
}

async function evidence({api,env,reading,fetchImpl=fetch,web=fetch,observe=inspect}) {
  const read = (method,...args)=>{
    check(method==='GET','manager3_2067_read_only');
    return api(method,...args);
  };
  read.artifact = api.artifact;
  read.jobLog = api.jobLog;
  const failure = await originalFailure(read);
  const archives = [];
  let previousTime = '';
  for (const [id,installed,action,artifact,digest] of originals) {
    const run = await read('GET',R.API_ROOT+'/actions/runs/'+id);
    check(run.id===id,'manager3_2067_run');
    const item = await H.evidence(read,run,action);
    const binding = item.proof.slot;
    H.ownerRun(run,installed,action,binding,true);
    check(item.ref.artifact===artifact && item.ref.digest===digest &&
      binding.owner_id===slot.owner_id && binding.comment_id===slot.comment_id &&
      R.stamp(binding.updated_at) && previousTime<binding.updated_at,'manager3_2067_archive');
    previousTime = run.updated_at;
    archives.push({...item,run});
  }
  const last = archives.at(-1);
  const {pin,receipt} = last.proof;
  check(R.same(pin,{...observe({base,source,installed:base}),merge}),'manager3_2067_package');
  check(await readback(receipt,pin,web)===8,'manager3_2067_https');
  await R.requireOps(read,base);
  // Reconstruct the old binding with its original, expired timestamp only.
  const decision = await A.review({api:read,env,input,fetchImpl,dispatch:async()=>H.origin(last.run)});
  H.confirm(last,last.run,decision,'publish');
  check(R.same(failure,await originalFailure(read)),'manager3_2067_history_changed');
  const proofs = archives.map(a=>a.proof);
  compareObservation(reading,proofs);
  return {phase:'matched_reading_only',failure,archives:archives.map(a=>a.ref),base,source,
    binding:last.proof.binding,https_resources:8,observation_sha256:R.digest(reading),
    slot_released:false,perform_actions:false};
}

module.exports = {evidence,compareObservation};

if (require.main===module) (async()=>{
  check(process.argv.length===3,'invalid_arguments');
  const api = R.makeReadApi(process.env.GITHUB_TOKEN);
  api.transientReads = false;
  process.stdout.write(R.wire(await evidence({api,env:process.env,reading:R.readJson(process.argv[2])})));
})().catch(error=>{
  console.error('manager3_2067=unconfirmed',error instanceof R.Refusal?error.code:'unknown');
  process.exitCode = 1;
});
