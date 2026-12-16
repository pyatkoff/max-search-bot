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

// The one-shot channel must know the only acceptable stdout hash BEFORE
// taking any server lock. Rebuild that value solely from the pinned archives.
const jobs = [
  [152870845415,'75ca7a9c1eb26082699c4320541b7e2f2052d17137f7568c36603759133c3cb7'],
  [152949996261,'2dc4e65411b6951eded47f03eaa73990281292bd881e99124786414503fa3557'],
  [152953592013,'aabe3a31b2cf60a5c55eecb49577029298b398e955b3fd74234bf6278fad361f'],
  [152958153194,'1351c7153b61973bcd39603f29c1483c19fb1fb047d82d1c16976ed15edf086d'],
  [152987917768,'d7040e9af6b02c5227885663320e7a6595205de8d32fad2fee3a40afe2f3e023'],
  [153016382800,'2b3d9226877b14935a6b12627ee9791cd069becc2ac85ca797a500e29e56a749'],
  [153058505049,'aeb6e31afa7512220b057fe39cb8f8a08a6ff06ac5070ec27b5b1bdb84f4dbae'],
  [153082680955,'f5b3392da3893b9798ca726baa5266879aa00fa3766ccbd095a20e10fa432245']
];
const installation = 'ec9c6b4bad1d22cc2bc5a629c9720896cfd741109c190fee373e2f4426842b80';

function expectedReading(proofs) {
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
    && typeof r.writer_sha256==='string' && /^[a-f0-9]{64}$/.test(r.writer_sha256),'manager3_2067_observation');
  return {schema:'anytour.manager3-inspect-2067.v1',phase:'observed',
      installed:base,active:version,previous:'bundled',sequence:2+originals.length,prefix,
      intents,writer_sha256:r.writer_sha256,served:r.served,retained:r.retained,
      pending:false,php_assets:8,perform_actions:false};
}

function compareObservation(reading, proofs) {
  check(R.same(reading,expectedReading(proofs)),'manager3_2067_observation');
}

function expectedDigest(archives) {
  check(Array.isArray(archives) && archives.length===jobs.length,'manager3_2067_count');
  const proofs = archives.map(({proof,ref},i)=>{
    const [run,,,artifact,digest] = originals[i];
    const [publish,binding] = jobs[i];
    check(ref.run===run && ref.publish===publish && ref.artifact===artifact &&
      ref.digest===digest && proof.binding===binding,'manager3_2067_archive');
    return proof;
  });
  return R.digest(expectedReading(proofs));
}

async function prepare({api,env,fetchImpl=fetch,web=fetch,observe=inspect}) {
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
  check(decision.publisher.record_sha256===installation &&
    R.digest(decision.record)===installation,'manager3_2067_installation');
  return {phase:'expected_reading_only',failure,archives:archives.map(a=>a.ref),base,source,
    binding:last.proof.binding,installation,https_resources:8,expected_sha256:expectedDigest(archives),
    slot_released:false,perform_actions:false};
}

async function evidence(args) {
  const {reading} = args;
  const {expected_sha256,...plan} = await prepare(args);
  check(R.digest(reading)===expected_sha256,'manager3_2067_observation');
  return {...plan,phase:'matched_reading_only',observation_sha256:expected_sha256};
}

module.exports = {prepare,evidence,expectedDigest,compareObservation};

if (require.main===module) (async()=>{
  check(process.argv.length===3,'invalid_arguments');
  const api = R.makeReadApi(process.env.GITHUB_TOKEN);
  api.transientReads = false;
  const args = {api,env:process.env};
  const result = process.argv[2]==='--expected' ? await prepare(args) :
    await evidence({...args,reading:R.readJson(process.argv[2])});
  process.stdout.write(R.wire(result));
})().catch(error=>{
  console.error('manager3_2067=unconfirmed',error instanceof R.Refusal?error.code:'unknown');
  process.exitCode = 1;
});
