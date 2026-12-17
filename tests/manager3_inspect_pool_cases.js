'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_pool');
const capabilities={private_pool:true,assets:true,page_denied:true,api_denied:true,stopped:true,cleaned:true,signed_login:true,signed_view:true,revoked:true};
const sample={schema:'anytour.manager3-inspect-pool.v1',phase:'stopped',
 app:'dbbf09fc91408d1b6be046743677cd0621c0cbac',
 ui:'91ce691f646262362f00b22f0950b758796240aff65360a5bee4f1719458b33c-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429',
 server:'a4ffb599860ba8c4a4db08af6aa9a2e518a9f9107216730737d4678ee871033f-280c5ebe7ebba01d466f3241904d3846e708e69f295cb7abfb5c02827019c429',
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
console.log('PASS isolated private worker requires all nine confirmations');
