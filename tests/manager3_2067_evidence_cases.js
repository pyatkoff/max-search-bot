'use strict';

const assert = require('node:assert/strict');
const R = require('../tools/deployment_release');
const {compareObservation,expectedDigest} = require('../tools/manager3_2067_evidence');

function cases() {
  const installed = '1ac8d1e730470dd1454a61ae138677706f82e75d';
  const active = 'fe839f3c5b5f4cb0bb2b9bb5d4a07f2b07a8e6f79ea50fdea1bb77aaf40620a1-49b07440edd8823953ab07a37f4186d4faeae9b7cdef51d708ce57cf8c010756';
  const prefix = '6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af';
  const source = '2e6063b427d2fec0fa90b35bd3206aebd05f7748';
  const assets = key=>Object.fromEntries(['manager3.css','reader.css','manager3.js','reader.js']
    .map(name=>[name,R.digest([key,name])]));
  const served = assets('published'), retained = assets('bundled'), writer_sha256 = R.digest('writer');
  const originals = [
    ['49636033238','262a32293263964372d1e559d8c7cc9a3da0717f'],
    ['49658199036','6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53'],
    ['49659206910','6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53'],
    ['49660402444','6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53'],
    ['49668877913','6be9f2fdbadcfa19e9d60e0a6793ea5f94185f53'],
    ['49676956943','ab78e8122c407a2dfde2f0140a35f4c0dc493d49'],
    ['49689105478','ab78e8122c407a2dfde2f0140a35f4c0dc493d49'],
    ['49696262569','1ac8d1e730470dd1454a61ae138677706f82e75d']
  ];
  const intents = originals.map(row=>R.digest(row));
  const proofs = originals.map(([run_id,installed],i)=>({
    receipt:{phase:'rotation_confirmed',run_id,installed,intent_sha256:intents[i]}
  }));
  const last = proofs.at(-1);
  last.pin = {assets:served,bundled:retained};
  Object.assign(last.receipt,{target:active,active:'bundled',previous:'bundled',pr:2067,
    source,served,retained,writer_sha256});
  const reading = {schema:'anytour.manager3-inspect-2067.v1',phase:'observed',installed,active,
    previous:'bundled',sequence:10,prefix,intents,writer_sha256,served,retained,
    pending:false,php_assets:8,perform_actions:false};
  compareObservation(reading,proofs);
  const records = [
    [152870845415,'75ca7a9c1eb26082699c4320541b7e2f2052d17137f7568c36603759133c3cb7',
      16923714053,'sha256:ba357cc5b38319d0e25ce085d85fc74dccc25a5c84e4534d80b7772fdb5d3859'],
    [152949996261,'2dc4e65411b6951eded47f03eaa73990281292bd881e99124786414503fa3557',
      16937050244,'sha256:dd28510e5ef0b33c2e8c5fa53345f8901540d313665f681f61b93635ce46e28b'],
    [152953592013,'aabe3a31b2cf60a5c55eecb49577029298b398e955b3fd74234bf6278fad361f',
      16934933781,'sha256:6979a746bf995d820790819976ca89774f869efdb48c07a9d84acdcc4aadb60b'],
    [152958153194,'1351c7153b61973bcd39603f29c1483c19fb1fb047d82d1c16976ed15edf086d',
      16937037551,'sha256:3ecc0bf275ce07d0135be5420b663715e77e859beb86e19b8a8e93313f468ff5'],
    [152987917768,'d7040e9af6b02c5227885663320e7a6595205de8d32fad2fee3a40afe2f3e023',
      16939692948,'sha256:c643f3ca7aa7fecf9cf16cd86338a8339bbc7cc48c26d09c9f42cb02f6062b0d'],
    [153016382800,'2b3d9226877b14935a6b12627ee9791cd069becc2ac85ca797a500e29e56a749',
      16944031836,'sha256:1f9f263776e04bd5302e530b96065866937b2cad4c8aaef72c2f079380788f67'],
    [153058505049,'aeb6e31afa7512220b057fe39cb8f8a08a6ff06ac5070ec27b5b1bdb84f4dbae',
      16949333556,'sha256:a9ed02153a5af686c18c06fbcfbfcb52232b4977de93197fcfd6124b40515fed'],
    [153082680955,'f5b3392da3893b9798ca726baa5266879aa00fa3766ccbd095a20e10fa432245',
      16952872964,'sha256:b37abb6fe3d8d549506bb4d87b9d30859d1c7c4e210a33ddf90a8d460c908848']
  ].map(([publish,binding,artifact,digest],i)=>({proof:{...proofs[i],binding},
    ref:{run:Number(originals[i][0]),publish,artifact,digest}}));
  assert.equal(expectedDigest(records),R.digest(reading));
  for (const index of records.keys()) {
    for (const field of ['run','publish','artifact','digest','binding']) {
      const altered = R.clone(records);
      const entry = altered[index];
      (field==='binding'?entry.proof:entry.ref)[field] = records[(index+1)%records.length][field==='binding'?'proof':'ref'][field];
      assert.throws(()=>expectedDigest(altered),
        e=>e instanceof R.Refusal && e.code==='manager3_2067_archive');
    }
  }
  const changes = [
    r=>r.prefix=R.digest('different'),r=>r.sequence--,r=>r.active='bundled',r=>r.previous=active,
    r=>r.installed=source,r=>r.writer_sha256=R.digest('other'),r=>r.php_assets=4,
    r=>r.pending=true,r=>r.perform_actions=true,r=>r.extra=true,r=>r.phase='unconfirmed',
    r=>r.intents.reverse(),r=>r.intents.pop(),r=>r.intents[0]=r.intents[1],
    r=>r.served['reader.js']=r.retained['reader.js'],r=>delete r.retained['manager3.css'],
    (_,p)=>p.reverse(),(_,p)=>p.pop(),(_,p)=>p[1].receipt.installed=source,
    (_,p)=>p[3].receipt.run_id='1',(_,p)=>p[0].receipt.phase='pending',
    (_,p)=>p.at(-1).receipt.pr++,(_,p)=>p.at(-1).receipt.previous=active,
    (_,p)=>p.at(-1).pin.assets['reader.css']=R.digest('different'),
    (r,p)=>p[4].receipt.intent_sha256=r.intents[4]=r.intents[0],
    (r,p)=>p[4].receipt.intent_sha256=r.intents[4]='bad'
  ];
  for (const change of changes) {
    const r = R.clone(reading), p = R.clone(proofs);
    change(r,p);
    assert.throws(()=>compareObservation(r,p),error=>error instanceof R.Refusal &&
      /^manager3_2067_(count|intent|observation)$/.test(error.code),String(change));
  }
  console.log('Manager3 #2067 archive comparison checked, including '+(changes.length+records.length*5)+' refusals');
}

module.exports = cases;
if (require.main===module) cases();
