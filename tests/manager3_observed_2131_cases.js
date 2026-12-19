'use strict';
// Exact public Actions histories. No calls to GitHub or the server.
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),ops=require('../tools/manager3_operation_state');
const root=R.API_ROOT+'/actions/runs/';
const binding={comment_id:6930365076,owner_id:226193297};
const failed={
  "id": 50195204461,
  "head_sha": "d725f69297d0118576ddbe7d9e905d7283288ce0",
  "head_branch": "main",
  "event": "workflow_dispatch",
  "conclusion": "failure",
  "created_at": "2026-12-18T00:45:24Z",
  "run_started_at": "2026-12-18T00:45:24Z",
  "updated_at": "2026-12-18T00:48:05Z",
  "display_title": "m3-ui:v2:publish:6930365076:2026-12-18T00:44:54Z",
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
  "id": 50199932392,
  "head_sha": "f8c0478809d60e21c85f3bab323b11c49382384a",
  "head_branch": "ops/inspect-pr2131-20261218",
  "event": "push",
  "conclusion": "success",
  "created_at": "2026-12-18T01:18:00Z",
  "run_started_at": "2026-12-18T01:18:00Z",
  "updated_at": "2026-12-18T01:19:12Z",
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
  {"id":154802316701,"run_id":50195204461,"run_attempt":1,"head_sha":"d725f69297d0118576ddbe7d9e905d7283288ce0","name":"prepare","status":"completed","conclusion":"success",
    "steps":[
      {"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-18T00:45:34Z","completed_at":"2026-12-18T00:45:35Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-18T00:45:35Z","completed_at":"2026-12-18T00:45:39Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-18T00:45:39Z","completed_at":"2026-12-18T00:46:34Z"},
      {"name":"Check APP authority and rehearse both directions before the shared window","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-18T00:46:34Z","completed_at":"2026-12-18T00:46:53Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":7,"started_at":"2026-12-18T00:46:53Z","completed_at":"2026-12-18T00:46:54Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":8,"started_at":"2026-12-18T00:46:54Z","completed_at":"2026-12-18T00:46:54Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":9,"started_at":"2026-12-18T00:46:54Z","completed_at":"2026-12-18T00:46:54Z"}
    ]},
  {"id":154803132266,"run_id":50195204461,"run_attempt":1,"head_sha":"d725f69297d0118576ddbe7d9e905d7283288ce0","name":"manager3-interface","status":"completed","conclusion":"failure",
    "steps":[
      {"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-18T00:46:59Z","completed_at":"2026-12-18T00:47:00Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-18T00:47:00Z","completed_at":"2026-12-18T00:47:03Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-18T00:47:03Z","completed_at":"2026-12-18T00:47:31Z"},
      {"name":"Recheck Manager3 admission before server access","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-18T00:47:31Z","completed_at":"2026-12-18T00:47:44Z"},
      {"name":"Revalidate and switch the installed Manager3 interface","status":"completed","conclusion":"failure","number":5,"started_at":"2026-12-18T00:47:44Z","completed_at":"2026-12-18T00:48:03Z"},
      {"name":"Preserve the Manager3 result","status":"completed","conclusion":"failure","number":6,"started_at":"2026-12-18T00:48:03Z","completed_at":"2026-12-18T00:48:03Z"},
      {"name":"Read back the original Manager3 archive —  — ","status":"completed","conclusion":"skipped","number":7,"started_at":"2026-12-18T00:48:03Z","completed_at":"2026-12-18T00:48:03Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":13,"started_at":"2026-12-18T00:48:03Z","completed_at":"2026-12-18T00:48:03Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":14,"started_at":"2026-12-18T00:48:03Z","completed_at":"2026-12-18T00:48:03Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":15,"started_at":"2026-12-18T00:48:03Z","completed_at":"2026-12-18T00:48:03Z"}
    ]}
];
const inspectionJobs=[
  {"id":154818434721,"run_id":50199932392,"run_attempt":1,"head_sha":"f8c0478809d60e21c85f3bab323b11c49382384a","name":"inspect-2131","status":"completed","conclusion":"success",
    "steps":[
      {"completed_at":"2026-12-18T01:18:27Z","conclusion":"success","name":"Set up job","number":1,"started_at":"2026-12-18T01:18:25Z","status":"completed"},
      {"completed_at":"2026-12-18T01:18:31Z","conclusion":"success","name":"Run actions/checkout@v4","number":2,"started_at":"2026-12-18T01:18:27Z","status":"completed"},
      {"completed_at":"2026-12-18T01:19:00Z","conclusion":"success","name":"Authenticate the original refusal and the exact reviewed inspection","number":3,"started_at":"2026-12-18T01:18:31Z","status":"completed"},
      {"completed_at":"2026-12-18T01:19:08Z","conclusion":"success","name":"Read the original locked journal and both retained interfaces","number":4,"started_at":"2026-12-18T01:19:00Z","status":"completed"},
      {"completed_at":"2026-12-18T01:19:08Z","conclusion":"success","name":"Check that the failed publish never entered the journal","number":5,"started_at":"2026-12-18T01:19:08Z","status":"completed"},
      {"completed_at":"2026-12-18T01:19:09Z","conclusion":"success","name":"Preserve the read-only observation of the original publish","number":6,"started_at":"2026-12-18T01:19:08Z","status":"completed"},
      {"completed_at":"2026-12-18T01:19:09Z","conclusion":"success","name":"Post Run actions/checkout@v4","number":12,"started_at":"2026-12-18T01:19:09Z","status":"completed"},
      {"completed_at":"2026-12-18T01:19:09Z","conclusion":"success","name":"Complete job","number":13,"started_at":"2026-12-18T01:19:09Z","status":"completed"}
    ]},
  {"id":154818436718,"run_id":50199932392,"run_attempt":1,"head_sha":"f8c0478809d60e21c85f3bab323b11c49382384a","name":"prepare","status":"completed","conclusion":"skipped",
    "steps":[]},
  {"id":154818437974,"run_id":50199932392,"run_attempt":1,"head_sha":"f8c0478809d60e21c85f3bab323b11c49382384a","name":"manager3-interface","status":"completed","conclusion":"skipped",
    "steps":[]}
];
const meta={
  "id": 17183582613,
  "name": "manager3-observation-50195204461-50199932392",
  "expired": false,
  "created_at": "2026-12-18T01:19:09Z",
  "digest": "sha256:0d982788aa8738cbe2aea9f296f1944749f262024b14897e432ee524d0c899af",
  "size_in_bytes": 1693,
  "workflow_run": {
    "id": 50199932392,
    "head_sha": "f8c0478809d60e21c85f3bab323b11c49382384a",
    "head_branch": "ops/inspect-pr2131-20261218"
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
      s=>s.failed.display_title=s.failed.display_title.replace('00:44:54','00:44:53'),
      s=>s.originalJobs.pop(),s=>writer(s).steps.pop(),s=>writer(s).steps[4].conclusion='success',
      s=>s.original.push({id:42}),s=>s.verified.run_attempt++,s=>s.verified.head_sha=failed.head_sha,
      s=>s.verified.head_branch='main',s=>s.verified.triggering_actor={id:2},s=>s.verified.conclusion='failure',
      s=>s.verified.created_at='2026-12-18T01:14:54Z',s=>s.verified.event='workflow_dispatch',
      s=>s.verified.display_title+='x',
      s=>s.verified.head_branch='ops/inspect-pr2124-20261217',
      s=>s.failed.head_sha='dbbf09fc91408d1b6be046743677cd0621c0cbac',
      s=>s.evidence[0].id=17177938815,
      s=>s.evidence[0].workflow_run.head_sha='70cb436fd80bc257abbf15990bb5f7a962f2752d',
      s=>s.inspectionJobs.pop(),s=>job(s,'inspect-2131').id++,s=>job(s,'inspect-2131').steps.pop(),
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
  console.log('PASS observed #2131 failure, native and retained ZIP checks for both readers');
};
