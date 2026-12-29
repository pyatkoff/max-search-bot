'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_pool');
const capabilities={private_pool:true,assets:true,page_denied:true,api_denied:true,stopped:true,cleaned:true,signed_login:true,signed_view:true,revoked:true,media:true,conditional:true,refreshed:true,replay_denied:true,expiry_cleanup:true};
const sample={schema:'anytour.manager3-inspect-pool.v1',phase:'stopped',
 app:'1a4b40cb3fc9ac1eb4b281afd5fedabb21345968',
 ui:'dade204fc3be1c9586c5451d00eb93f5f6c2c6ef72c4d32bee7aceadb34ff516-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd',
 server:'9304e34ccee2731dd1e4ff035297d3e783fe6d11e9a4900cc7b3e80fe34a603e-a19654ba9a06f48fa9f929ae7b436df11ff7778ce87b98815da3eb802a80babd',
 capabilities,perform_actions:false};
assert(R.same(M.report(R.wire(sample)),sample));
for(const key of Object.keys(capabilities)) {
 const changed={...capabilities,[key]:!capabilities[key]};
 assert.throws(()=>M.report(R.wire({...sample,capabilities:changed})));
 for(const value of [null,1,'true'])assert.throws(()=>M.report(R.wire({...sample,capabilities:{...capabilities,[key]:value}})));
}
for(const key of Object.keys(sample))assert.throws(()=>M.report(R.wire({...sample,[key]:true})));
for(const invalid of [{...sample,unexpected:true},{...sample,capabilities:{...capabilities,other:true}}])
 assert.throws(()=>M.report(R.wire(invalid)));
assert.throws(()=>M.report('unexpected'+R.wire(sample)));
console.log('PASS isolated private worker requires all fourteen confirmations');
