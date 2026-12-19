'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_returned_2100');
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297};
const installed='2'.repeat(40);
const rows=[
  {
    "id": 50025828278,
    "head": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
    "branch": "main",
    "event": "workflow_dispatch",
    "conclusion": "failure",
    "created": "2026-12-17T09:56:19Z",
    "ended": "2026-12-17T09:58:57Z",
    "title": "m3-ui:v2:publish:6930365076:2026-12-17T09:55:52Z"
  },
  {
    "id": 50032495237,
    "created": "2026-12-17T10:33:01Z",
    "ended": "2026-12-17T10:33:30Z",
    "head": "b6ae50a044eb098c171b41eee5506e242f9a4f32",
    "branch": "ops/trace-pr2100-20261217",
    "event": "push",
    "conclusion": "success",
    "title": "m3-ui:v2:::"
  },
  {
    "id": 50041968530,
    "created": "2026-12-17T11:26:23Z",
    "ended": "2026-12-17T11:29:35Z",
    "head": "25e607a027b91da05bafae496c3a7bfe9c74f448",
    "branch": "prep/m3-return-2100-20261217",
    "event": "workflow_dispatch",
    "conclusion": "success",
    "title": "m3-ui:v2:restore:6930365076:2026-12-17T11:25:55Z"
  }
].map(s=>({id:s.id,workflow_id:454798596,path:R.PREFIX+'manager3-ui-route.yml',
  head_sha:s.head,head_branch:s.branch,head_repository:repo,repository:repo,actor,triggering_actor:actor,
  display_title:s.title,event:s.event,status:'completed',conclusion:s.conclusion,run_attempt:1,
  created_at:s.created,updated_at:s.ended}));
module.exports=async()=>{
  const base=rows[0].head_sha,prior='5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4';
  const api=async(method,path)=>{
    assert.equal(method,'GET');
    for(const [a,b] of [[prior,base],[base,installed]]){
      if(path===R.API_ROOT+'/compare/'+a+'...'+b+'?per_page=1')
        return {status:'ahead',merge_base_commit:{sha:a}};
    }
    assert.fail('unexpected API read');
  };
  const expected={later:[],head:base,previous:rows[2].updated_at};
  assert.deepEqual(await M.boundary(api,rows,installed),expected);
  assert.deepEqual(await M.boundary(api,[...rows].reverse(),base),expected);
  const unknown={...rows[2],id:777};
  assert.deepEqual(await M.boundary(api,[unknown,...rows],installed),{...expected,later:[unknown]});
  await assert.rejects(M.boundary(async()=>({status:'behind'}),rows,installed),R.Refusal);
  for(const row of rows){
    await assert.rejects(M.boundary(api,[...rows,row],installed),R.Refusal);
    await assert.rejects(M.boundary(api,rows.filter(r=>r!==row),installed),R.Refusal);
    for(const key of Object.keys(row)){
      const changed=rows.map(r=>r===row?{...row,[key]:null}:r);
      await assert.rejects(M.boundary(api,changed,installed),R.Refusal,key);
    }
  }
  const O=require('../tools/manager3_operation_state');
  const binding={comment_id:6930365076,owner_id:actor.id};
  const context={prNumber:2104,baseSha:base,headSha:'f057acbca3e08b32e1bcf9a3dd95395064cb9e4d',repository:R.REPOSITORY};
  const location={record:{sha:base},record_digest:'37dea97ad3cf350573e0bf8da235570e09434211011585cf48fe25db52b6b374'};
  const inspect=(patch={},runs=[rows[0]],record=location)=>O.inspect(async()=>assert.fail('unexpected read'),
    runs,{...context,...patch},binding,record);
  for(const patch of [{prNumber:2100},{headSha:'0'.repeat(40)},{publisher:{updated_at:rows[2].updated_at}},
    {publisher:{updated_at:rows[0].updated_at}},{repository:'another/repository'}])
    await assert.rejects(inspect(patch),{code:'manager3_return_target'});
  await assert.rejects(inspect({},[rows[0],rows[2]]),{code:'manager3_return_target'});
  await assert.rejects(inspect({},[rows[0]],{...location,record_digest:'0'.repeat(64)}),
    {code:'manager3_return_target'});
  console.log('PASS original #2100, locked read and first return before later refusals');
};
