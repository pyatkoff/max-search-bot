'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_process');
const capabilities={fpm:false,cgi:false,user_manager:false,php82:true,sqlite:true,sodium:true,unix_stream:true,cli_proc:false};
const sample={schema:'anytour.manager3-inspect-process.v1',phase:'observed',
 app:'116957270e363507bd886cc73d6237c8302f07a7',
 ui:'fe8983601b93fc20865e749147fd945e45bb1affb31d323c592f20a18d29794a-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461',
 server:'2e1af37c352dff113dd83429f67da17ac002d5252aa769b194648ce44da675a7-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461',
 capabilities,perform_actions:false};
assert(R.same(M.report(R.wire(sample)),sample));
for(const key of Object.keys(capabilities)) {
 const changed={...capabilities,[key]:!capabilities[key]};
 assert(R.same(M.report(R.wire({...sample,capabilities:changed})).capabilities,changed));
 for(const value of [null,1,'true'])assert.throws(()=>M.report(R.wire({...sample,capabilities:{...capabilities,[key]:value}})));
}
for(const key of Object.keys(sample))assert.throws(()=>M.report(R.wire({...sample,[key]:true})));
for(const invalid of [{...sample,unexpected:true},{...sample,capabilities:{...capabilities,other:true}}])
 assert.throws(()=>M.report(R.wire(invalid)));
assert.throws(()=>M.report('unexpected'+R.wire(sample)));
console.log('PASS isolated runtime prerequisites restricted to exact releases and boolean fields');
