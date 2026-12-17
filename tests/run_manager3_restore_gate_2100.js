'use strict';
// A synthetic prospective restore in memory. Only the original dispatch,
// job and artifact metadata are real. No grant, network or writer.
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const O=require('../tools/manager3_operation_state');
const H=require('../tools/manager3_app_history');
const {data:publish,rows:jobs,meta}={
  "data": {
    "id": 50025828278,
    "head_sha": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
    "head_branch": "main",
    "event": "workflow_dispatch",
    "status": "completed",
    "conclusion": "failure",
    "created_at": "2026-12-17T09:56:19Z",
    "updated_at": "2026-12-17T09:58:57Z",
    "path": ".github/workflows/manager3-ui-route.yml",
    "display_title": "m3-ui:v2:publish:6930365076:2026-12-17T09:55:52Z",
    "name": "m3-ui:v2:publish:6930365076:2026-12-17T09:55:52Z",
    "run_attempt": 1,
    "workflow_id": 454798596,
    "actor": {
      "id": 226193297
    },
    "triggering_actor": {
      "id": 226193297
    },
    "repository": {
      "id": 1342493152,
      "full_name": "pyatkoff/max-search-bot"
    },
    "head_repository": {
      "id": 1342493152,
      "full_name": "pyatkoff/max-search-bot"
    }
  },
  "rows": [
    {
      "id": 154210657012,
      "name": "prepare",
      "run_id": 50025828278,
      "run_attempt": 1,
      "head_sha": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
      "status": "completed",
      "conclusion": "success",
      "steps": [
        {
          "name": "Set up job",
          "number": 1,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Run actions/checkout@v4",
          "number": 2,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Run actions/checkout@v4",
          "number": 3,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Check APP authority and rehearse both directions before the shared window",
          "number": 4,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Post Run actions/checkout@v4",
          "number": 7,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Post Run actions/checkout@v4",
          "number": 8,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Complete job",
          "number": 9,
          "status": "completed",
          "conclusion": "success"
        }
      ]
    },
    {
      "id": 154211294373,
      "name": "manager3-interface",
      "run_id": 50025828278,
      "run_attempt": 1,
      "head_sha": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
      "status": "completed",
      "conclusion": "failure",
      "steps": [
        {
          "name": "Set up job",
          "number": 1,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Run actions/checkout@v4",
          "number": 2,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Run actions/checkout@v4",
          "number": 3,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Recheck Manager3 admission before server access",
          "number": 4,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Revalidate and switch the installed Manager3 interface",
          "number": 5,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Preserve the Manager3 result",
          "number": 6,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Read back the original Manager3 archive — 17101298503 — 8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457",
          "number": 7,
          "status": "completed",
          "conclusion": "failure"
        },
        {
          "name": "Post Run actions/checkout@v4",
          "number": 13,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Post Run actions/checkout@v4",
          "number": 14,
          "status": "completed",
          "conclusion": "success"
        },
        {
          "name": "Complete job",
          "number": 15,
          "status": "completed",
          "conclusion": "success"
        }
      ]
    }
  ],
  "meta": {
    "name": "manager3-confirmed-50025828278",
    "id": 17101298503,
    "digest": "sha256:8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457",
    "size_in_bytes": 2194,
    "expired": false,
    "created_at": "2026-12-17T09:58:51Z",
    "workflow_run": {
      "id": 50025828278,
      "head_sha": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
      "head_branch": "main"
    }
  }
};
const grant={
  "action": "publish",
  "base": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
  "pr": 2100,
  "previous": "5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b",
  "slot": {
    "comment_id": 6930365076,
    "grant_at": "2026-12-17T09:55:52Z",
    "owner_id": 226193297,
    "updated_at": "2026-12-17T09:46:25Z"
  },
  "source": "b65eb1532320ac212a3611e62e5ece55100023c4",
  "version": "faa780e75da6df096fea64ae2cdaf1d19f69726b9a4e479dfc5cedc2e58b170e-bc49cb19be136ad2b49f8d5bd7f1062ad8e342563997196de292082a6ab68d1f"
};
const slot={...grant.slot,grant_at:'2026-12-17T10:30:01Z'};
const restore={...publish,id:60001,created_at:'2026-12-17T10:30:02Z',updated_at:'2026-12-17T10:30:02Z',
  status:'in_progress',conclusion:null,name:'Manager3 independent interface v2',
  display_title:'m3-ui:v2:restore:'+slot.comment_id+':'+slot.grant_at};
const publisher={...grant,action:'restore',slot,...H.origin(restore,slot)};
const context={baseSha:grant.base,prNumber:grant.pr,headSha:grant.source,manager3:publisher};
const binding={owner_id:slot.owner_id,comment_id:slot.comment_id};
const list=(field,rows)=>({total_count:rows.length,[field]:rows});
const path=R.API_ROOT+'/actions/runs/'+publish.id;
const empty=async(method,url)=>{
  assert.equal(method,'GET');
  assert.equal(url,path+'/artifacts?per_page=100');
  return list('artifacts',[]);
};
async function main(){
  assert.equal(jobs.find(j=>j.name==='manager3-interface').steps.find(s=>s.number===7).name,
    O.terminal+' — '+meta.id+' — '+meta.digest.slice(7));
  await assert.rejects(R.findArtifact(empty,publish,meta.name),{code:'publication_artifact_missing'});
  const api=async(method,url)=>{
    assert.equal(method,'GET');
    if(url===path+'/attempts/1/jobs?per_page=100')return list('jobs',jobs);
    if(url===path+'/artifacts?per_page=100')return list('artifacts',[meta]);
    assert.fail('Unexpected GET '+url);
  };
  assert.deepEqual(await R.findArtifact(api,publish,meta.name),meta);
  console.log('PASS empty list reproduces publication_artifact_missing, original later metadata matches step 7');
  assert.deepEqual(await O.inspect(api,[restore],context,binding,{}),[]);
  for(const rows of [[publish,restore],[restore,publish]]){
    const inventory=async(method,url)=>{
      assert.equal(method,'GET');
      assert.equal(url,R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?head_sha='+grant.base+
        '&event=workflow_dispatch&per_page=40');
      return list('workflow_runs',rows);
    };
    await H.checkRequest(inventory,{publisher});
    await assert.rejects(O.inspect(api,rows,context,binding,{}),{code:'manager3_write_unknown'});
  }
  console.log('PASS restore request history alone accepts both orders, installed operation guard refuses both as manager3_write_unknown');
  await assert.rejects(O.inspect(api,[publish],{baseSha:grant.base},binding,{}),{code:'manager3_write_unknown'});
  await assert.rejects(O.withoutCleanRefusals(api,[publish],slot.comment_id),{code:'manager3_write_unknown'});
  console.log('PASS next APP and ordinary cross-APP verifier also stop, no no-write classification');
}
main().catch(e=>{console.error(e);process.exitCode=1;});
