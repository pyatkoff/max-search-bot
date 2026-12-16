'use strict';
// Exact Actions step histories, including timestamps. No access to GitHub or the server.
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),ops=require('../tools/manager3_operation_state');
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297};
const root=R.API_ROOT+'/actions/runs/';
const binding={comment_id:6930365076,owner_id:actor.id};
const observation=49893133267;
const projection=(id,head_sha,head_branch,event,conclusion,created_at,updated_at,display_title)=>({
  id,head_sha,head_branch,event,conclusion,created_at,updated_at,display_title,
  repository:repo,head_repository:repo,actor,triggering_actor:actor,workflow_id:454798596,
  run_attempt:1,path:R.PREFIX+'manager3-ui-route.yml',status:'completed'
});
const failed=projection(49875425629,'e61003f122740cf748f3de064f15a00a763c8f7d','main','workflow_dispatch','failure',
  '2026-12-16T18:43:56Z','2026-12-16T18:46:14Z','m3-ui:v2:publish:6930365076:2026-12-16T18:43:27Z');
const verified=projection(observation,'7d7f9273194a129f3f94df7e051b3ef2b1653f10','ops/inspect-pr2079-20261216',
  'push','success','2026-12-16T20:08:32Z','2026-12-16T20:09:19Z','observation');
const originalJobs=[
  {"id": 153696656291, "run_id": 49875425629, "run_attempt": 1, "head_sha": "e61003f122740cf748f3de064f15a00a763c8f7d", "name": "prepare", "status": "completed", "conclusion": "success",
    "steps":[
      {"name": "Set up job", "status": "completed", "conclusion": "success", "number": 1, "started_at": "2026-12-16T18:44:03Z", "completed_at": "2026-12-16T18:44:04Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 2, "started_at": "2026-12-16T18:44:04Z", "completed_at": "2026-12-16T18:44:07Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 3, "started_at": "2026-12-16T18:44:07Z", "completed_at": "2026-12-16T18:44:36Z"},
      {"name": "Check APP authority and rehearse both directions before the shared window", "status": "completed", "conclusion": "success", "number": 4, "started_at": "2026-12-16T18:44:36Z", "completed_at": "2026-12-16T18:44:52Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 7, "started_at": "2026-12-16T18:44:52Z", "completed_at": "2026-12-16T18:44:52Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 8, "started_at": "2026-12-16T18:44:52Z", "completed_at": "2026-12-16T18:44:52Z"},
      {"name": "Complete job", "status": "completed", "conclusion": "success", "number": 9, "started_at": "2026-12-16T18:44:52Z", "completed_at": "2026-12-16T18:44:52Z"}
    ]},
  {"id": 153697323691, "run_id": 49875425629, "run_attempt": 1, "head_sha": "e61003f122740cf748f3de064f15a00a763c8f7d", "name": "manager3-interface", "status": "completed", "conclusion": "failure",
    "steps":[
      {"name": "Set up job", "status": "completed", "conclusion": "success", "number": 1, "started_at": "2026-12-16T18:44:58Z", "completed_at": "2026-12-16T18:44:59Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 2, "started_at": "2026-12-16T18:44:59Z", "completed_at": "2026-12-16T18:45:02Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 3, "started_at": "2026-12-16T18:45:02Z", "completed_at": "2026-12-16T18:45:30Z"},
      {"name": "Recheck Manager3 admission before server access", "status": "completed", "conclusion": "success", "number": 4, "started_at": "2026-12-16T18:45:30Z", "completed_at": "2026-12-16T18:45:45Z"},
      {"name": "Revalidate and switch the installed Manager3 interface", "status": "completed", "conclusion": "failure", "number": 5, "started_at": "2026-12-16T18:45:45Z", "completed_at": "2026-12-16T18:46:10Z"},
      {"name": "Preserve the Manager3 result", "status": "completed", "conclusion": "failure", "number": 6, "started_at": "2026-12-16T18:46:10Z", "completed_at": "2026-12-16T18:46:10Z"},
      {"name": "Read back the original Manager3 archive \u2014  \u2014 ", "status": "completed", "conclusion": "skipped", "number": 7, "started_at": "2026-12-16T18:46:10Z", "completed_at": "2026-12-16T18:46:10Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 13, "started_at": "2026-12-16T18:46:10Z", "completed_at": "2026-12-16T18:46:10Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 14, "started_at": "2026-12-16T18:46:10Z", "completed_at": "2026-12-16T18:46:11Z"},
      {"name": "Complete job", "status": "completed", "conclusion": "success", "number": 15, "started_at": "2026-12-16T18:46:11Z", "completed_at": "2026-12-16T18:46:11Z"}
    ]}
];
const inspectionJobs=[
  {"id": 153759189856, "run_id": 49893133267, "run_attempt": 1, "head_sha": "7d7f9273194a129f3f94df7e051b3ef2b1653f10", "name": "inspect-2079", "status": "completed", "conclusion": "success",
    "steps":[
      {"name": "Set up job", "status": "completed", "conclusion": "success", "number": 1, "started_at": "2026-12-16T20:08:37Z", "completed_at": "2026-12-16T20:08:40Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 2, "started_at": "2026-12-16T20:08:40Z", "completed_at": "2026-12-16T20:08:48Z"},
      {"name": "Authenticate the original refusal and the exact reviewed inspection", "status": "completed", "conclusion": "success", "number": 3, "started_at": "2026-12-16T20:08:48Z", "completed_at": "2026-12-16T20:09:08Z"},
      {"name": "Read the original locked journal and both retained interfaces", "status": "completed", "conclusion": "success", "number": 4, "started_at": "2026-12-16T20:09:08Z", "completed_at": "2026-12-16T20:09:14Z"},
      {"name": "Check that the failed publish never entered the journal", "status": "completed", "conclusion": "success", "number": 5, "started_at": "2026-12-16T20:09:14Z", "completed_at": "2026-12-16T20:09:14Z"},
      {"name": "Preserve the read-only observation of the original publish", "status": "completed", "conclusion": "success", "number": 6, "started_at": "2026-12-16T20:09:14Z", "completed_at": "2026-12-16T20:09:16Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 12, "started_at": "2026-12-16T20:09:16Z", "completed_at": "2026-12-16T20:09:16Z"},
      {"name": "Complete job", "status": "completed", "conclusion": "success", "number": 13, "started_at": "2026-12-16T20:09:16Z", "completed_at": "2026-12-16T20:09:16Z"}
    ]},
  {"id": 153759192382, "run_id": 49893133267, "run_attempt": 1, "head_sha": "7d7f9273194a129f3f94df7e051b3ef2b1653f10", "name": "prepare", "status": "completed", "conclusion": "skipped",
    "steps":[
      
    ]},
  {"id": 153759193706, "run_id": 49893133267, "run_attempt": 1, "head_sha": "7d7f9273194a129f3f94df7e051b3ef2b1653f10", "name": "manager3-interface", "status": "completed", "conclusion": "skipped",
    "steps":[
      
    ]}
];
const meta={id:17042892588,name:'manager3-observation-49875425629-'+observation,
  expired:false,created_at:verified.updated_at,workflow_run:{id:observation,head_sha:verified.head_sha,
    head_branch:verified.head_branch},digest:'sha256:906acaef802e2e3d4e39f32276ba037bfbb1ee638dc14c97b15cb4e672cb37d6',size_in_bytes:1119};

module.exports=async function cases() {
  const snapshot={failed,verified,originalJobs,inspectionJobs,original:[],evidence:[meta]};
  const list=(key,rows)=>({total_count:rows.length,[key]:rows});
  // Public, read-only observation. Use the actual immutable ZIP as a fixture
  // so even the offline happy path must pass the canonical archive reader.
  const bytes=Buffer.from('UEsDBBQACAAIACehkF0AAAAAAAAAAAAAAAASAAAAbWFuYWdlcjMtcmVhZC5qc29u1ZVbbiU3DobfZxn17G6QFEWK3koQGBQv'+
    '6RO4j51z7E6CoPcelGemA8wO5lEFgfVfPkl/HR5vl291PB77/ZrPlcfD0X55rny6vV+fLtenX1/eb1d/Ph7bn+/1cFyu9zd/'+
    'Pnc+HiUIMBqJlCFaefXIAuHG6QCuMmK1nkMv17e6vt2Px58OADLaxGAkmGIhYrEkXFwHLIVlgDapdOsAGiZUNLkZhcnFj4dj'+
    'zhFswqoZo1blZuFJizbRnM7TTbxLts5WWem1y8LLkBaBwOlyzkE0ZcZyZ/NVc/jU7TaMGURoDw2nooQoR2GMhj33akDDU4Xy'+
    'Jlg7YcMKGFSOtZnAWOdqQyRm7hi9vJmgYGzS2mywYeLsUwW3+iTwsdPMxgzSjtxztvkatnwoRaKorkQbhVsKF05gBpunEeHp'+
    'EYRJwqJc7hHnFI05VVH30BELySJVo9VWytIq1K4trKeRnuktMFfnCho6fC03Z0mL6JGEOM0IevmUaMdYVcYBEpnbjocj3MzK'+
    'M2NyBM8dAQMjdgUtMuAtVdqArcBCaFsYUiGdh9A6s2CTned/m0BKbLNT72VCOwsIh4+MgTx7g0lKzdQZ7hsbt6kePz8cr3XN'+
    'y/WXH7S+1q1fbl+fTsxfrvd/vn/x+0n9y77X7dsH9q9fXp/8fq8T0vVwvN6qL38cj4dkWdAZyWghaV9pTuxuxFrBhAKbp2ZH'+
    'rRjEBTD3CKT2Nf109nqrb5eX9/vxeNAohj1XrlVjaSyCUnQGgBan4c2ybXqAkI4B4Liqm2ttbXD9VLlHlotNppxNsAunyzJZ'+
    'xag5Qs/mZwQKrlHIntA+FNuY+OzqVm9+uZ4n+K/jq1/9l7qNz3E/5aUG+FyOZBnEqMITeNvw7I/VoNxmuKl1jWqj5MGwFTXL'+
    '7ITpx8RfP/wWZXCsgYa75ygXJRnMw2XbBuRIm2vIItcz3RKJSbvZFzr+W65n3f4jEDZ16PLgniqUczODoy0lmyNOrXuNAXyS'+
    'VeLJlR0Za3KQYf8z70Ne1xhCPDNdGsAIvThDXLN2kjbm8oRZG/ZyBw8rYI1u3Khkx/eH4x5f6qsfj4df/3x7eb99/m8Cny7X'+
    '+2vF2ycCtc/f8Hg47vXbe12jjkfEc/XB3v9hDdtESrti750jyrdyuLkumwactiZg1Im4gPI83wKesBCWMRH9Tw3lMtXSfEsi'+
    '+aBeVAJuNLjOK2ZMX5bDGrt7Owc3z+nL11o5/Kzh99vlrW5P9y9OU84MK6V588rIxg08zDVqBnZijtxdO3XyGhx9XnW4O9ty'+
    'gvcw9uP7v/4GUEsHCM7y0E/JAwAAHwcAAFBLAQItAxQACAAIACehkF3O8tBPyQMAAB8HAAASAAAAAAAAAAAAIACkgQAAAABt'+
    'YW5hZ2VyMy1yZWFkLmpzb25QSwUGAAAAAAEAAQBAAAAACQQAAAAA','base64');
  function fixture(s) {
    const read=async(method,url)=>{
      assert.equal(method,'GET');
      if(url===root+failed.id+'/attempts/1/jobs?per_page=100')return list('jobs',s.originalJobs);
      if(url===root+failed.id+'/artifacts?per_page=100')return list('artifacts',s.original);
      if(url===root+observation)return s.verified;
      if(url===root+observation+'/attempts/1/jobs?per_page=100')return list('jobs',s.inspectionJobs);
      if(url===root+observation+'/artifacts?per_page=100')return list('artifacts',s.evidence);
      assert.fail('unexpected read');
    };
    read.artifact=async f=>{assert.equal(f.id,meta.id);return s.damaged?bytes.subarray(1):bytes;};
    return read;
  }
  const app=s=>ops.inspect(fixture(s),[s.failed],{baseSha:failed.head_sha},binding,{});
  const ui=s=>ops.withoutCleanRefusals(fixture(s),[s.failed],binding.comment_id);
  assert.deepEqual(await app(snapshot),[{run:failed.id,state:'no_write'}]);
  assert.deepEqual(await ui(snapshot),[]);
  for(const change of [
    s=>s.failed.updated_at=s.verified.created_at,s=>s.failed.workflow_id++,s=>s.failed.run_attempt++,
    s=>s.originalJobs[0].steps.pop(),s=>s.originalJobs[1].steps[4].conclusion='success',
    s=>s.original.push({id:42}),s=>s.verified.run_attempt++,s=>s.verified.head_sha=failed.head_sha,
    s=>s.verified.head_branch='main',s=>s.verified.triggering_actor={id:2},s=>s.verified.conclusion='failure',
    s=>s.inspectionJobs.pop(),s=>s.inspectionJobs[0].id++,s=>s.evidence.pop(),
    s=>s.evidence[0].expired=true,s=>s.evidence[0].digest='sha256:'+'1'.repeat(64),
    s=>s.evidence[0].id++,s=>s.damaged=true
  ]) {
    const s=structuredClone(snapshot);
    change(s);
    for(const read of [app,ui])await assert.rejects(read(s),R.Refusal,String(change));
  }
  console.log('PASS observed #2079 failure and 18 negative cases for both readers');
};
