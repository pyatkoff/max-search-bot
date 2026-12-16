'use strict';
// A proven refusal on an earlier installed SHA must not become a permanent
// dependency of unrelated APP and UI admissions. Only synthetic GETs here.
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const H=require('../tools/manager3_app_history');
const {verifyPreviousRelease}=require('../tools/release_priority');

module.exports=async function generation({setup,f}) {
  const s=setup(), base=s.dispatch.head_sha;
  const old={id:49875425629,head_sha:'e61003f122740cf748f3de064f15a00a763c8f7d',
    path:s.dispatch.path,event:'workflow_dispatch',status:'completed',conclusion:'failure',
    display_title:'m3-ui:v2:publish:6930365076:2026-12-16T18:43:27Z'};
  assert.notEqual(base,old.head_sha);
  const slot={...f.record.repository_release.closure.binding,updated_at:s.comment.updated_at,
    grant_at:R.iso(()=>Date.parse(s.dispatch.created_at)-1000)};
  const title='m3-ui:v2:publish:'+slot.comment_id+':'+slot.grant_at;
  const current={...s.dispatch,name:title,display_title:title,status:'completed',conclusion:'success',
    updated_at:R.iso(()=>Date.parse(s.dispatch.created_at)+1000)};
  const entered=R.iso(()=>Date.parse(slot.grant_at)-10000);
  const lost={...current,id:9009,status:'completed',conclusion:'failure',
    created_at:entered,updated_at:R.iso(()=>Date.parse(entered)+1000),
    display_title:'m3-ui:v2:publish:'+slot.comment_id+':'+entered};
  lost.name=lost.display_title;
  const rows=[old];
  const queries=[];
  const calls=[];
  s.comment.body=f.record.repository_release.closure.expected_terminal;
  const terminal=R.clone(s.comment);
  function inventory(path) {
    const {pathname,searchParams:q}=new URL(path,'https://fixture.invalid');
    if(pathname==='/actions/runs/9009/attempts/1/jobs'){
      calls.push(9009);
      return {total_count:0,jobs:[]};
    }
    if(pathname.startsWith('/actions/runs/49875425629') || pathname.startsWith('/actions/runs/49893133267'))
      assert.fail('reader tried to reopen the expired observation on another APP');
    if(pathname!=='/actions/runs' && pathname!=='/actions/workflows/manager3-ui-route.yml/runs') return;
    queries.push([pathname,q.get('head_sha'),q.get('event')]);
    const runs=rows.filter(r=>r.head_sha===q.get('head_sha') && r.event===q.get('event'));
    return {total_count:runs.length,workflow_runs:runs};
  }
  s.hook=inventory;
  const read=async(method,url)=>{
    assert.equal(method,'GET');
    assert.ok(url.startsWith(R.API_ROOT+'/'));
    const result=inventory(url.slice(R.API_ROOT.length));
    assert.ok(result,'unexpected UI read');
    return result;
  };
  const app=()=>verifyPreviousRelease({repository:R.REPOSITORY,baseSha:base,
    headSha:s.pr.head.sha,prNumber:s.pr.number,now:Date.now()},'synthetic',s.fetchImpl);
  const ui=()=>H.inventory(read,{base,action:'publish',slot},true);
  await app();
  rows.unshift(current);
  assert.deepEqual(await ui(),[current]);
  assert.deepEqual(queries,[
    ['/actions/runs',base,'workflow_dispatch'],
    ['/actions/workflows/manager3-ui-route.yml/runs',base,'workflow_dispatch']
  ]);
  // A failed attempt on this very APP, even before the fresh grant, must
  // still be authenticated. Empty native jobs cannot prove a clean refusal.
  rows.splice(0,1,lost);
  await assert.rejects(app(),{code:'manager3_write_unknown'});
  rows.unshift(current);
  await assert.rejects(ui(),{code:'manager3_write_unknown'});
  assert.deepEqual(calls,[9009,9009]);
  assert.deepEqual(s.comment,terminal);
  console.log('PASS APP and UI read only the new installed SHA and retain both current unknown-write stops');
};

if(require.main===module) {
  // Model a later installation after the seven-day observation expired.
  // The isolated test process owns its clock. No production time is changed.
  Date.now=()=>Date.parse('2026-12-25T12:00:00Z');
  require('./run_manager3_app_admission').admissionFixture()
    .then(module.exports).catch(error=>{console.error(error);process.exitCode=1;});
}
