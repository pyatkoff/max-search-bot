'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_2110');
const observation={
  "active": "899d6c6333553be136f6a9e646b985181abd289a40fe3708994176ad7168e634-badadcbddae325d0bab857bc496dc174e8ca6a619d696f95c0e80686d55e6e46",
  "confirmed_run": "50074856522",
  "failed_run_in_journal": false,
  "installed": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
  "intents": [
    "00292b2409261d69c669c86ca6a7308708901952e7b73023962e254f41642a6a",
    "553c496477dc3e8edb4645282b2255a45a96afe6b75f768daebe9cae91282060",
    "f55322565c8aa49a8e53a57ba939440662b37ca2e2d0cea1641cf0b5b8f0191a",
    "74b208bd0b08c032ea1eb42094758f9112444fc3f8af420e03b27eb490b0515f",
    "f4f7a520a3bd99935c27fcdb55f9a8398a372cd16778d193e1b6e18150440950",
    "645acc21d264674eaaccc27f7c557717b373c8129cd77cf798d687ee17feb647",
    "7f5daf6058fd8c2373a88a9a46d9ccf3d21159920f8a56cfa1c8ee94c06cddb9",
    "ca999eaddc54cc45bcc031ccbec282904b6ee7f01f7046219b640d70da43628f",
    "496bd88a9f206e69b4a2fb8962bde0213a3dc3145fb096d6e5d75caab1f1b977",
    "24e0f46dd4fdd9ed7add1ac4ba9e5e30f4507b7d19a74373fe1b530e09bb3613",
    "ef8accd29c2657f69cc7f287ab103403881a6eccbc7968325f4e8292f5d704b7",
    "2bcb01bad2de7ad7e50e3363547bf4984865e646241206917f8068de8936f5b4",
    "075b41f2e03845fc48c87347fecefe180a9157a0ae815a70671238621965752b",
    "8c359f1974c857228e6e91d7c771df8cef551735ec20b3f219f6e4dede8a7622"
  ],
  "pending": false,
  "perform_actions": false,
  "phase": "observed",
  "php_assets": 8,
  "prefix": "6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af",
  "previous": "bundled",
  "previous_profile": "conditional",
  "profile": "conditional",
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "schema": "anytour.manager3-inspect-2110.v1",
  "sequence": 16,
  "served": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "writer_sha256": "dc7911532836a5f58d3db09bb9d2902660fc1e47ab9383444b349dd0e48b4ea2"
};
const run={
  "conclusion": "failure",
  "created_at": "2026-12-17T15:24:50Z",
  "display_title": "m3-ui:v2:restore:6930365076:2026-12-17T15:24:25Z",
  "event": "workflow_dispatch",
  "head_branch": "main",
  "head_sha": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
  "id": 50087932846,
  "path": ".github/workflows/manager3-ui-route.yml",
  "run_attempt": 1,
  "status": "completed",
  "updated_at": "2026-12-17T15:27:40Z",
  "workflow_id": 454798596,
  "repository": {
    "id": 1342493152,
    "full_name": "pyatkoff/max-search-bot"
  },
  "actor": {
    "id": 226193297
  },
  "head_repository": {
    "id": 1342493152,
    "full_name": "pyatkoff/max-search-bot"
  },
  "triggering_actor": {
    "id": 226193297
  }
};
const jobs=[
  {
    "conclusion": "success",
    "head_sha": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
    "id": 154426044587,
    "name": "prepare",
    "run_attempt": 1,
    "run_id": 50087932846,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T15:24:56Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T15:24:55Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:25:00Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T15:24:56Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:25:31Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T15:25:00Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:25:51Z",
        "conclusion": "success",
        "name": "Check APP authority and rehearse both directions before the shared window",
        "number": 4,
        "started_at": "2026-12-17T15:25:31Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:25:51Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 7,
        "started_at": "2026-12-17T15:25:51Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:25:52Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 8,
        "started_at": "2026-12-17T15:25:51Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:25:52Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 9,
        "started_at": "2026-12-17T15:25:52Z",
        "status": "completed"
      }
    ]
  },
  {
    "conclusion": "failure",
    "head_sha": "d22a1902fcf3f9e7b86b7f43afa9a3b82307e878",
    "id": 154426841902,
    "name": "manager3-interface",
    "run_attempt": 1,
    "run_id": 50087932846,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T15:26:04Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T15:26:02Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:26:08Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T15:26:04Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:26:48Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T15:26:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:08Z",
        "conclusion": "success",
        "name": "Recheck Manager3 admission before server access",
        "number": 4,
        "started_at": "2026-12-17T15:26:48Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:35Z",
        "conclusion": "failure",
        "name": "Revalidate and switch the installed Manager3 interface",
        "number": 5,
        "started_at": "2026-12-17T15:27:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:35Z",
        "conclusion": "failure",
        "name": "Preserve the Manager3 result",
        "number": 6,
        "started_at": "2026-12-17T15:27:35Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:35Z",
        "conclusion": "skipped",
        "name": "Read back the original Manager3 archive —  — ",
        "number": 7,
        "started_at": "2026-12-17T15:27:35Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:36Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 13,
        "started_at": "2026-12-17T15:27:35Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:36Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 14,
        "started_at": "2026-12-17T15:27:36Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T15:27:36Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 15,
        "started_at": "2026-12-17T15:27:36Z",
        "status": "completed"
      }
    ]
  }
];
const artifacts=[];
M.shape(run,jobs,artifacts);
M.shape(run,[...jobs].reverse(),artifacts);
M.reading(observation);
for(const key of Object.keys(observation))assert.throws(()=>M.reading({...observation,[key]:null}),R.Refusal);
for(const key of Object.keys(run))assert.throws(()=>M.shape({...run,[key]:null},jobs,artifacts),R.Refusal);
for(const j of jobs)for(const step of j.steps) {
  const prior=step.conclusion;
  step.conclusion='cancelled';
  assert.throws(()=>M.shape(run,jobs,artifacts),R.Refusal);
  step.conclusion=prior;
}
assert.throws(()=>M.shape(run,jobs,[{}]),R.Refusal);
assert.throws(()=>M.shape(run,jobs.slice(1),artifacts),R.Refusal);
console.log('PASS incident 2110 origin, jobs and exact unpublished restore');
const denied={...run,...{
  "id": 50104764190,
  "head_sha": "2e60e11988bae016b6a78b51fa1d8726b8835996",
  "head_branch": "ops/trace-pr2110-20261217",
  "workflow_id": 454798596,
  "path": ".github/workflows/manager3-ui-route.yml",
  "run_attempt": 1,
  "status": "completed",
  "conclusion": "failure",
  "event": "push",
  "display_title": "m3-ui:v2:::",
  "created_at": "2026-12-17T16:44:32Z",
  "updated_at": "2026-12-17T16:45:31Z"
}};
const refusedJobs=[
  {
    "id": 154485569893,
    "run_id": 50104764190,
    "run_attempt": 1,
    "head_sha": "2e60e11988bae016b6a78b51fa1d8726b8835996",
    "name": "inspect-2110",
    "status": "completed",
    "conclusion": "failure",
    "steps": [
      {
        "name": "Set up job",
        "status": "completed",
        "conclusion": "success",
        "number": 1,
        "started_at": "2026-12-17T16:44:37Z",
        "completed_at": "2026-12-17T16:44:40Z"
      },
      {
        "name": "Run actions/checkout@v4",
        "status": "completed",
        "conclusion": "success",
        "number": 2,
        "started_at": "2026-12-17T16:44:40Z",
        "completed_at": "2026-12-17T16:44:47Z"
      },
      {
        "name": "Authenticate the original receipt and the exact reviewed inspection",
        "status": "completed",
        "conclusion": "success",
        "number": 3,
        "started_at": "2026-12-17T16:44:47Z",
        "completed_at": "2026-12-17T16:45:06Z"
      },
      {
        "name": "Read the original locked journal and both retained interfaces",
        "status": "completed",
        "conclusion": "failure",
        "number": 4,
        "started_at": "2026-12-17T16:45:06Z",
        "completed_at": "2026-12-17T16:45:28Z"
      },
      {
        "name": "Check the exact committed v2 publish and active pointer",
        "status": "completed",
        "conclusion": "skipped",
        "number": 5,
        "started_at": "2026-12-17T16:45:28Z",
        "completed_at": "2026-12-17T16:45:28Z"
      },
      {
        "name": "Preserve the read-only observation of the original publish",
        "status": "completed",
        "conclusion": "skipped",
        "number": 6,
        "started_at": "2026-12-17T16:45:28Z",
        "completed_at": "2026-12-17T16:45:28Z"
      },
      {
        "name": "Post Run actions/checkout@v4",
        "status": "completed",
        "conclusion": "success",
        "number": 12,
        "started_at": "2026-12-17T16:45:28Z",
        "completed_at": "2026-12-17T16:45:28Z"
      },
      {
        "name": "Complete job",
        "status": "completed",
        "conclusion": "success",
        "number": 13,
        "started_at": "2026-12-17T16:45:28Z",
        "completed_at": "2026-12-17T16:45:28Z"
      }
    ]
  },
  {
    "id": 154485573103,
    "run_id": 50104764190,
    "run_attempt": 1,
    "head_sha": "2e60e11988bae016b6a78b51fa1d8726b8835996",
    "name": "prepare",
    "status": "completed",
    "conclusion": "skipped",
    "steps": []
  },
  {
    "id": 154485574274,
    "run_id": 50104764190,
    "run_attempt": 1,
    "head_sha": "2e60e11988bae016b6a78b51fa1d8726b8835996",
    "name": "manager3-interface",
    "status": "completed",
    "conclusion": "skipped",
    "steps": []
  }
];
M.deniedRead(denied,refusedJobs,[]);
for(const key of Object.keys(denied))assert.throws(()=>M.deniedRead({...denied,[key]:null},refusedJobs,[]),R.Refusal);
assert.throws(()=>M.deniedRead(denied,refusedJobs,[{}]),R.Refusal);
for(const job of refusedJobs) {
  const before=job.conclusion;
  job.conclusion='success';
  assert.throws(()=>M.deniedRead(denied,refusedJobs,[]),R.Refusal);
  job.conclusion=before;
}
