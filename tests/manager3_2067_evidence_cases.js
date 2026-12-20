'use strict';

const assert = require('node:assert/strict');
const R = require('../tools/deployment_release');
const {compareObservation} = require('../tools/manager3_2067_evidence');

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
  console.log('Manager3 #2067 archive comparison checked, including '+changes.length+' refusals');
}

module.exports = cases;
if (require.main===module) cases();
