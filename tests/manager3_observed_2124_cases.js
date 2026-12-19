'use strict';
// Exact public Actions histories. No calls to GitHub or the server.
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),ops=require('../tools/manager3_operation_state');
const root=R.API_ROOT+'/actions/runs/';
const binding={comment_id:6930365076,owner_id:226193297};
const failed={
  "id": 50182456144,
  "head_sha": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
  "head_branch": "main",
  "event": "workflow_dispatch",
  "conclusion": "failure",
  "created_at": "2026-12-17T23:23:03Z",
  "run_started_at": "2026-12-17T23:23:03Z",
  "updated_at": "2026-12-17T23:25:11Z",
  "display_title": "m3-ui:v2:publish:6930365076:2026-12-17T23:22:40Z",
  "workflow_id": 454798596,
  "path": ".github/workflows/manager3-ui-route.yml",
  "run_attempt": 1,
  "status": "completed",
  "repository": {
    "id": 1342493152,
    "full_name": "pyatkoff/max-search-bot"
  },
  "head_repository": {
    "id": 1342493152,
    "full_name": "pyatkoff/max-search-bot"
  },
  "actor": {
    "id": 226193297
  },
  "triggering_actor": {
    "id": 226193297
  }
};
const verified={
  "id": 50188095982,
  "head_sha": "70cb436fd80bc257abbf15990bb5f7a962f2752d",
  "head_branch": "ops/inspect-pr2124-20261217",
  "event": "push",
  "conclusion": "success",
  "created_at": "2026-12-17T23:59:01Z",
  "run_started_at": "2026-12-17T23:59:01Z",
  "updated_at": "2026-12-17T23:59:50Z",
  "display_title": "m3-ui:v2:::",
  "workflow_id": 454798596,
  "path": ".github/workflows/manager3-ui-route.yml",
  "run_attempt": 1,
  "status": "completed",
  "repository": {
    "id": 1342493152,
    "full_name": "pyatkoff/max-search-bot"
  },
  "head_repository": {
    "id": 1342493152,
    "full_name": "pyatkoff/max-search-bot"
  },
  "actor": {
    "id": 226193297
  },
  "triggering_actor": {
    "id": 226193297
  }
};
const originalJobs=[
  {"id":154758654073,"run_id":50182456144,"run_attempt":1,"head_sha":"dbbf09fc91408d1b6be046743677cd0621c0cbac","name":"prepare","status":"completed","conclusion":"success",
    "steps":[
      {"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-17T23:23:08Z","completed_at":"2026-12-17T23:23:09Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-17T23:23:09Z","completed_at":"2026-12-17T23:23:12Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-17T23:23:12Z","completed_at":"2026-12-17T23:23:46Z"},
      {"name":"Check APP authority and rehearse both directions before the shared window","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-17T23:23:46Z","completed_at":"2026-12-17T23:23:59Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":7,"started_at":"2026-12-17T23:23:59Z","completed_at":"2026-12-17T23:23:59Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":8,"started_at":"2026-12-17T23:23:59Z","completed_at":"2026-12-17T23:23:59Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":9,"started_at":"2026-12-17T23:23:59Z","completed_at":"2026-12-17T23:23:59Z"}
    ]},
  {"id":154759175564,"run_id":50182456144,"run_attempt":1,"head_sha":"dbbf09fc91408d1b6be046743677cd0621c0cbac","name":"manager3-interface","status":"completed","conclusion":"failure",
    "steps":[
      {"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-17T23:24:04Z","completed_at":"2026-12-17T23:24:05Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-17T23:24:05Z","completed_at":"2026-12-17T23:24:08Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-17T23:24:08Z","completed_at":"2026-12-17T23:24:31Z"},
      {"name":"Recheck Manager3 admission before server access","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-17T23:24:31Z","completed_at":"2026-12-17T23:24:45Z"},
      {"name":"Revalidate and switch the installed Manager3 interface","status":"completed","conclusion":"failure","number":5,"started_at":"2026-12-17T23:24:45Z","completed_at":"2026-12-17T23:25:08Z"},
      {"name":"Preserve the Manager3 result","status":"completed","conclusion":"failure","number":6,"started_at":"2026-12-17T23:25:08Z","completed_at":"2026-12-17T23:25:08Z"},
      {"name":"Read back the original Manager3 archive —  — ","status":"completed","conclusion":"skipped","number":7,"started_at":"2026-12-17T23:25:08Z","completed_at":"2026-12-17T23:25:08Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":13,"started_at":"2026-12-17T23:25:08Z","completed_at":"2026-12-17T23:25:08Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":14,"started_at":"2026-12-17T23:25:08Z","completed_at":"2026-12-17T23:25:09Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":15,"started_at":"2026-12-17T23:25:09Z","completed_at":"2026-12-17T23:25:09Z"}
    ]}
];
const inspectionJobs=[
  {"id":154778031324,"run_id":50188095982,"run_attempt":1,"head_sha":"70cb436fd80bc257abbf15990bb5f7a962f2752d","name":"inspect-2124","status":"completed","conclusion":"success",
    "steps":[
      {"completed_at":"2026-12-17T23:59:10Z","conclusion":"success","name":"Set up job","number":1,"started_at":"2026-12-17T23:59:10Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:13Z","conclusion":"success","name":"Run actions/checkout@v4","number":2,"started_at":"2026-12-17T23:59:10Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:35Z","conclusion":"success","name":"Authenticate the original refusal and the exact reviewed inspection","number":3,"started_at":"2026-12-17T23:59:13Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:47Z","conclusion":"success","name":"Read the original locked journal and both retained interfaces","number":4,"started_at":"2026-12-17T23:59:35Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:47Z","conclusion":"success","name":"Check that the failed publish never entered the journal","number":5,"started_at":"2026-12-17T23:59:47Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:47Z","conclusion":"success","name":"Preserve the read-only observation of the original publish","number":6,"started_at":"2026-12-17T23:59:47Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:48Z","conclusion":"success","name":"Post Run actions/checkout@v4","number":12,"started_at":"2026-12-17T23:59:47Z","status":"completed"},
      {"completed_at":"2026-12-17T23:59:48Z","conclusion":"success","name":"Complete job","number":13,"started_at":"2026-12-17T23:59:48Z","status":"completed"}
    ]},
  {"id":154778033134,"run_id":50188095982,"run_attempt":1,"head_sha":"70cb436fd80bc257abbf15990bb5f7a962f2752d","name":"prepare","status":"completed","conclusion":"skipped",
    "steps":[]},
  {"id":154778033666,"run_id":50188095982,"run_attempt":1,"head_sha":"70cb436fd80bc257abbf15990bb5f7a962f2752d","name":"manager3-interface","status":"completed","conclusion":"skipped",
    "steps":[]}
];
const meta={
  "id": 17177938815,
  "name": "manager3-observation-50182456144-50188095982",
  "expired": false,
  "created_at": "2026-12-17T23:59:47Z",
  "digest": "sha256:e7e6a254236302a066028d2a4d8018b112181ea5ce9587db7c1cc522d05dc037",
  "size_in_bytes": 1693,
  "workflow_run": {
    "id": 50188095982,
    "head_sha": "70cb436fd80bc257abbf15990bb5f7a962f2752d",
    "head_branch": "ops/inspect-pr2124-20261217"
  }
};

module.exports=async function cases() {
  // Exercise the canonical archive reader against the original uploaded ZIP.
  const bytes=Buffer.from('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','base64');
  const snapshot={failed,verified,originalJobs,inspectionJobs,original:[],evidence:[meta]};
  const list=(key,rows)=>({total_count:rows.length,[key]:rows});
  const tip='a'.repeat(40);
  const path='manager3-receipts/'+verified.id+'/'+meta.id+'.zip';
  const date=Date.now;
  const finish=Date.parse(verified.updated_at);
  function fixture(s) {
    let reads=0,heads=0;
    const read=async(method,url)=>{
      assert.equal(method,'GET');
      if(url===root+failed.id+'/attempts/1/jobs?per_page=100')return list('jobs',s.originalJobs);
      if(url===root+failed.id+'/artifacts?per_page=100')return list('artifacts',s.original);
      if(url===root+verified.id)return ++reads>1 && s.changed ? {...s.verified,run_attempt:2} : s.verified;
      if(url===root+verified.id+'/attempts/1/jobs?per_page=100')return list('jobs',s.inspectionJobs);
      if(url===root+verified.id+'/artifacts?per_page=100')return list('artifacts',s.evidence);
      assert.equal(s.copy,true,'unexpected use of retained copy');
      if(url===R.API_ROOT+'/git/ref/heads/manager3-receipts') {
        return {ref:'refs/heads/manager3-receipts',object:{
          type:'commit',sha:++heads>1 && s.moved ? 'b'.repeat(40) : tip
        }};
      }
      if(url===R.API_ROOT+'/contents/'+path+'?ref='+tip) {
        const data=s.badCopy ? bytes.subarray(1) : bytes;
        return {type:'file',path:s.wrongPath ? path+'.other' : path,encoding:'base64',size:data.length,
          content:data.toString('base64'),sha:s.badBlob ? 'd'.repeat(40) : R.gitBlob(data)};
      }
      assert.fail('unexpected read');
    };
    read.artifact=async f=>{
      assert.equal(f.id,meta.id);
      assert.ok(!s.copy);
      if(s.unavailable)throw new R.Refusal('unavailable');
      return s.damaged ? bytes.subarray(1) : bytes;
    };
    return read;
  }
  const app=s=>ops.inspect(fixture(s),[s.failed],{baseSha:failed.head_sha},binding,{});
  const ui=s=>ops.withoutCleanRefusals(fixture(s),[s.failed],binding.comment_id);
  const accept=async s=>{
    assert.deepEqual(await app(s),[{run:failed.id,state:'no_write'}]);
    assert.deepEqual(await ui(s),[]);
  };
  const reject=async(s,changes)=>{
    for(const change of changes) {
      const row=structuredClone(s);
      change(row);
      for(const read of [app,ui])await assert.rejects(read(row),R.Refusal,String(change));
    }
  };
  const job=(s,name)=>s.inspectionJobs.find(j=>j.name===name);
  const writer=s=>s.originalJobs.find(j=>j.name==='manager3-interface');
  try {
    Date.now=()=>finish+1000;
    await accept(snapshot);
    await reject(snapshot,[
      s=>s.failed.updated_at=s.verified.created_at,s=>s.failed.workflow_id++,s=>s.failed.run_attempt++,
      s=>s.failed.display_title=s.failed.display_title.replace('23:22:40','23:22:39'),
      s=>s.originalJobs.pop(),s=>writer(s).steps.pop(),s=>writer(s).steps[4].conclusion='success',
      s=>s.original.push({id:42}),s=>s.verified.run_attempt++,s=>s.verified.head_sha=failed.head_sha,
      s=>s.verified.head_branch='main',s=>s.verified.triggering_actor={id:2},s=>s.verified.conclusion='failure',
      s=>s.verified.created_at='2026-12-17T23:52:40Z',s=>s.verified.event='workflow_dispatch',
      s=>s.verified.display_title+='x',
      s=>s.inspectionJobs.pop(),s=>job(s,'inspect-2124').id++,s=>job(s,'inspect-2124').steps.pop(),
      s=>job(s,'prepare').conclusion='success',s=>job(s,'manager3-interface').steps.push({number:1}),
      s=>s.evidence.pop(),s=>s.evidence.push({id:41}),s=>s.evidence[0].expired=true,
      s=>s.evidence[0].digest='sha256:'+'1'.repeat(64),s=>s.evidence[0].id++,
      s=>s.evidence[0].size_in_bytes++,s=>s.evidence[0].name+='x',s=>s.damaged=true,s=>s.changed=true
    ]);
    Date.now=()=>finish+7*86400000-1;
    await reject(snapshot,[s=>s.evidence.pop(),s=>s.evidence[0].expired=true]);
    Date.now=()=>finish+7*86400000;
    await accept(snapshot);
    await reject(snapshot,[s=>s.damaged=true,s=>s.unavailable=true]);
    const expired={...snapshot,evidence:[{...meta,expired:true}],copy:true};
    await accept(expired);
    await accept({...expired,evidence:[]});
    await reject(expired,[
      s=>s.evidence[0].digest='sha256:'+'2'.repeat(64),s=>s.evidence[0].workflow_run.head_branch='main',
      s=>s.badCopy=true,s=>s.badBlob=true,s=>s.moved=true,s=>s.wrongPath=true,s=>s.changed=true
    ]);
  } finally { Date.now=date; }
  console.log('PASS observed #2124 failure, native and retained ZIP checks for both readers');
};
