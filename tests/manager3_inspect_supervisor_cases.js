'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_supervisor');
const capabilities={runtime_owned:true,user_manager:true,linger_known:true,linger:true,persistent_candidate:true};
const sample={schema:'anytour.manager3-inspect-supervisor.v1',phase:'observed',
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
for(const c of [
 {runtime_owned:false,user_manager:false,linger_known:false,linger:false,persistent_candidate:false},
 {runtime_owned:true,user_manager:true,linger_known:true,linger:false,persistent_candidate:false},
 {runtime_owned:true,user_manager:false,linger_known:true,linger:true,persistent_candidate:false}]) {
 const report={...sample,capabilities:c};
 assert(R.same(M.report(R.wire(report)),report));
}
console.log('PASS only consistent, typed supervisor observations accepted');
