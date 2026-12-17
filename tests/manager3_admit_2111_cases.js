'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_admit_2111');
const jobs=[
  {
    "conclusion": "success",
    "head_sha": "9a30b48da3c715a4a0e496d403ea7df8b8fc9d93",
    "id": 154572768283,
    "name": "prepare",
    "run_attempt": 1,
    "run_id": 50129521645,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T18:43:58Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T18:43:58Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:44:01Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T18:43:58Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:44:30Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T18:44:01Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:45:02Z",
        "conclusion": "success",
        "name": "Check APP authority and rehearse both directions before the shared window",
        "number": 4,
        "started_at": "2026-12-17T18:44:30Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:45:02Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 7,
        "started_at": "2026-12-17T18:45:02Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:45:02Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 8,
        "started_at": "2026-12-17T18:45:02Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:45:02Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 9,
        "started_at": "2026-12-17T18:45:02Z",
        "status": "completed"
      }
    ]
  },
  {
    "conclusion": "success",
    "head_sha": "9a30b48da3c715a4a0e496d403ea7df8b8fc9d93",
    "id": 154573575236,
    "name": "manager3-interface",
    "run_attempt": 1,
    "run_id": 50129521645,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T18:45:09Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T18:45:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:45:12Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T18:45:09Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:45:44Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T18:45:12Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:46:19Z",
        "conclusion": "success",
        "name": "Recheck Manager3 admission before server access",
        "number": 4,
        "started_at": "2026-12-17T18:45:44Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:47:02Z",
        "conclusion": "success",
        "name": "Revalidate and switch the installed Manager3 interface",
        "number": 5,
        "started_at": "2026-12-17T18:46:19Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:47:04Z",
        "conclusion": "success",
        "name": "Preserve the Manager3 result",
        "number": 6,
        "started_at": "2026-12-17T18:47:02Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:47:10Z",
        "conclusion": "success",
        "name": "Read back the original Manager3 archive — 17150563142 — f13be47580b0753db402a0f327459aa104276d98407ad516da658e5b698d72f4",
        "number": 7,
        "started_at": "2026-12-17T18:47:04Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:47:10Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 13,
        "started_at": "2026-12-17T18:47:10Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:47:10Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 14,
        "started_at": "2026-12-17T18:47:10Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T18:47:11Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 15,
        "started_at": "2026-12-17T18:47:11Z",
        "status": "completed"
      }
    ]
  }
];
const run={
  "conclusion": "success",
  "created_at": "2026-12-17T18:43:52Z",
  "display_title": "m3-ui:v2:restore:6930365076:2026-12-17T18:43:30Z",
  "event": "workflow_dispatch",
  "head_branch": "prep/m3-return-2110-20261217",
  "head_sha": "9a30b48da3c715a4a0e496d403ea7df8b8fc9d93",
  "id": 50129521645,
  "path": ".github/workflows/manager3-ui-route.yml",
  "run_attempt": 1,
  "status": "completed",
  "updated_at": "2026-12-17T18:47:13Z",
  "workflow_id": 454798596,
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
const files=[
  {
    "id": 17150563142,
    "digest": "sha256:f13be47580b0753db402a0f327459aa104276d98407ad516da658e5b698d72f4",
    "expired": false
  }
];
M.restored(run,jobs,files);
for(const key of Object.keys(run))assert.throws(()=>M.restored({...run,[key]:null},jobs,files),R.Refusal);
for(const job of jobs)for(const step of job.steps){
  const before=step.conclusion;
  step.conclusion='failure';
  assert.throws(()=>M.restored(run,jobs,files),R.Refusal);
  step.conclusion=before;
}
for(const key of Object.keys(files[0]))assert.throws(()=>M.restored(run,jobs,[{...files[0],[key]:null}]),R.Refusal);
const binding={comment_id:6930365076,owner_id:226193297};
const context={repository:R.REPOSITORY,baseSha:'d22a1902fcf3f9e7b86b7f43afa9a3b82307e878',
  prNumber:2111,headSha:'823f3eae6e8f6da4bd26ff3015a6d19819d5ce8a'};
const publisher={...binding,updated_at:R.iso(()=>Date.parse(run.updated_at)+1000)};
M.targetRequest(context,binding);
M.targetRequest({...context,publisher},binding);
for(const key of Object.keys(binding)) {
  assert.throws(()=>M.targetRequest(context,{...binding,[key]:1}),R.Refusal);
  assert.throws(()=>M.targetRequest({...context,publisher:{...publisher,[key]:1}},binding),R.Refusal);
}
for(const change of [{manager3:{}},{prNumber:2112},{headSha:'0'.repeat(40)},{baseSha:'0'.repeat(40)},
  {repository:'foreign'},{publisher:{...publisher,updated_at:run.updated_at}}])
  assert.throws(()=>M.targetRequest({...context,...change},binding),R.Refusal);
console.log('PASS restricted #2111 APP target, restore identity and native step evidence');
