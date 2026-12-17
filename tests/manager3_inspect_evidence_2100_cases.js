'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_2100');
const observation={
  "active": "faa780e75da6df096fea64ae2cdaf1d19f69726b9a4e479dfc5cedc2e58b170e-bc49cb19be136ad2b49f8d5bd7f1062ad8e342563997196de292082a6ab68d1f",
  "confirmed_run": "50025828278",
  "installed": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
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
    "ef8accd29c2657f69cc7f287ab103403881a6eccbc7968325f4e8292f5d704b7"
  ],
  "pending": false,
  "perform_actions": false,
  "phase": "observed",
  "php_assets": 8,
  "prefix": "6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af",
  "previous": "5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b",
  "previous_profile": "conditional",
  "profile": "full",
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "schema": "anytour.manager3-inspect-2100.v1",
  "sequence": 13,
  "served": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "writer_sha256": "c8b700c01a58f6f9b1a4351baf6926673bf61fa6725ff5d5c0d0761b5292011f"
};
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297};
const run={id:50025828278,run_attempt:1,event:'workflow_dispatch',head_branch:'main',
  path:R.PREFIX+'manager3-ui-route.yml',head_sha:observation.installed,workflow_id:454798596,
  repository:repo,head_repository:repo,actor,triggering_actor:actor,
  display_title:'m3-ui:v2:publish:6930365076:2026-12-17T09:55:52Z',
  created_at:'2026-12-17T09:56:19Z',updated_at:'2026-12-17T09:58:57Z',status:'completed',conclusion:'failure'};
const jobs=[
  {
    "conclusion": "success",
    "head_sha": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
    "id": 154210657012,
    "name": "prepare",
    "run_attempt": 1,
    "run_id": 50025828278,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T09:56:26Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T09:56:25Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:56:29Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T09:56:26Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:57:05Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T09:56:29Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:57:20Z",
        "conclusion": "success",
        "name": "Check APP authority and rehearse both directions before the shared window",
        "number": 4,
        "started_at": "2026-12-17T09:57:05Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:57:20Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 7,
        "started_at": "2026-12-17T09:57:20Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:57:20Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 8,
        "started_at": "2026-12-17T09:57:20Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:57:20Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 9,
        "started_at": "2026-12-17T09:57:20Z",
        "status": "completed"
      }
    ]
  },
  {
    "conclusion": "failure",
    "head_sha": "e2abef8d9692bd67f67c1ed0ac14a97c239db931",
    "id": 154211294373,
    "name": "manager3-interface",
    "run_attempt": 1,
    "run_id": 50025828278,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T09:57:30Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T09:57:27Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:57:37Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T09:57:30Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:08Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T09:57:37Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:25Z",
        "conclusion": "success",
        "name": "Recheck Manager3 admission before server access",
        "number": 4,
        "started_at": "2026-12-17T09:58:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:50Z",
        "conclusion": "success",
        "name": "Revalidate and switch the installed Manager3 interface",
        "number": 5,
        "started_at": "2026-12-17T09:58:25Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:52Z",
        "conclusion": "success",
        "name": "Preserve the Manager3 result",
        "number": 6,
        "started_at": "2026-12-17T09:58:50Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:52Z",
        "conclusion": "failure",
        "name": "Read back the original Manager3 archive — 17101298503 — 8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457",
        "number": 7,
        "started_at": "2026-12-17T09:58:52Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:53Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 13,
        "started_at": "2026-12-17T09:58:52Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:53Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 14,
        "started_at": "2026-12-17T09:58:53Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T09:58:53Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 15,
        "started_at": "2026-12-17T09:58:53Z",
        "status": "completed"
      }
    ]
  }
];
const artifacts=[
  {
    "digest": "sha256:8607781c889a164c0dffd32271fa9fb83c9821d4b12c64fa91d77b4440ab7457",
    "expired": false,
    "id": 17101298503
  }
];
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
console.log('PASS incident 2100 origin, jobs and exact published journal');

for (const change of [{expired:true},{digest:'sha256:'+'0'.repeat(64)},{id:17048254716}])
  assert.throws(()=>M.shape(run,jobs,[{...artifacts[0],...change}]),R.Refusal);
assert.throws(()=>M.shape(run,jobs,[]),R.Refusal);
assert.throws(()=>M.shape(run,jobs,artifacts.concat(artifacts)),R.Refusal);
