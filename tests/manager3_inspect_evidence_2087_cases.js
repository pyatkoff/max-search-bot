'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_2087');
const observation={
  "active": "5f20b349f968e2ae6ea153c30fced8ccf44a39b58f61837666c7c014daa8f7ca-80f5d95d242bb317b210b698391b8d6e950b75b0e047456f0e78548a1473da5b",
  "confirmed_run": "49909874713",
  "installed": "5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4",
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
    "24e0f46dd4fdd9ed7add1ac4ba9e5e30f4507b7d19a74373fe1b530e09bb3613"
  ],
  "pending": false,
  "perform_actions": false,
  "phase": "observed",
  "php_assets": 8,
  "prefix": "6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af",
  "previous": "bundled",
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "schema": "anytour.manager3-inspect-2087.v1",
  "sequence": 12,
  "served": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "writer_sha256": "448847ef70f9e6bcc796b51df720ec3b8106be776e7f4f61783eb722e3cc299e"
};
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297};
const run={id:49909874713,run_attempt:1,event:'workflow_dispatch',head_branch:'main',
  path:R.PREFIX+'manager3-ui-route.yml',head_sha:observation.installed,workflow_id:454798596,
  repository:repo,head_repository:repo,actor,triggering_actor:actor,
  display_title:'m3-ui:v2:publish:6930365076:2026-12-16T21:30:59Z',
  created_at:'2026-12-16T21:31:26Z',updated_at:'2026-12-16T21:34:41Z',status:'completed',conclusion:'failure'};
const jobs=[
  {
    "conclusion": "success",
    "head_sha": "5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4",
    "id": 153819861170,
    "name": "prepare",
    "run_attempt": 1,
    "run_id": 49909874713,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-16T21:31:32Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-16T21:31:32Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:31:36Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-16T21:31:32Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:33:11Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-16T21:31:36Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:33:28Z",
        "conclusion": "success",
        "name": "Check APP authority and rehearse both directions before the shared window",
        "number": 4,
        "started_at": "2026-12-16T21:33:11Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:33:28Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 7,
        "started_at": "2026-12-16T21:33:28Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:33:28Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 8,
        "started_at": "2026-12-16T21:33:28Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:33:28Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 9,
        "started_at": "2026-12-16T21:33:28Z",
        "status": "completed"
      }
    ]
  },
  {
    "conclusion": "failure",
    "head_sha": "5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4",
    "id": 153821323130,
    "name": "manager3-interface",
    "run_attempt": 1,
    "run_id": 49909874713,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-16T21:33:35Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-16T21:33:35Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:33:39Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-16T21:33:35Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:02Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-16T21:33:39Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:16Z",
        "conclusion": "success",
        "name": "Recheck Manager3 admission before server access",
        "number": 4,
        "started_at": "2026-12-16T21:34:02Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:36Z",
        "conclusion": "success",
        "name": "Revalidate and switch the installed Manager3 interface",
        "number": 5,
        "started_at": "2026-12-16T21:34:16Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:37Z",
        "conclusion": "success",
        "name": "Preserve the Manager3 result",
        "number": 6,
        "started_at": "2026-12-16T21:34:36Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:38Z",
        "conclusion": "failure",
        "name": "Read back the original Manager3 archive — 17048254715 — b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe",
        "number": 7,
        "started_at": "2026-12-16T21:34:37Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:38Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 13,
        "started_at": "2026-12-16T21:34:38Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:39Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 14,
        "started_at": "2026-12-16T21:34:38Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-16T21:34:39Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 15,
        "started_at": "2026-12-16T21:34:39Z",
        "status": "completed"
      }
    ]
  }
];
const artifacts=[
  {
    "digest": "sha256:b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe",
    "expired": false,
    "id": 17048254715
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
console.log('PASS incident 2087 origin, jobs and exact published journal');

for (const change of [{expired:true},{digest:'sha256:'+'0'.repeat(64)},{id:17048254716}])
  assert.throws(()=>M.shape(run,jobs,[{...artifacts[0],...change}]),R.Refusal);
assert.throws(()=>M.shape(run,jobs,[]),R.Refusal);
assert.throws(()=>M.shape(run,jobs,artifacts.concat(artifacts)),R.Refusal);

const observer={...run,id:49921350445,event:'push',head_sha:'a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa',
  head_branch:'ops/inspect-pr2087-20261216',created_at:'2026-12-16T22:30:14Z',updated_at:'2026-12-16T22:31:04Z'};
const observed=[
  {
    "id": 153860551431,
    "run_id": 49921350445,
    "run_attempt": 1,
    "head_sha": "a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa",
    "name": "inspect-2087",
    "status": "completed",
    "conclusion": "failure",
    "steps": [
      {
        "name": "Set up job",
        "status": "completed",
        "conclusion": "success",
        "number": 1,
        "started_at": "2026-12-16T22:30:19Z",
        "completed_at": "2026-12-16T22:30:20Z"
      },
      {
        "name": "Run actions/checkout@v4",
        "status": "completed",
        "conclusion": "success",
        "number": 2,
        "started_at": "2026-12-16T22:30:20Z",
        "completed_at": "2026-12-16T22:30:24Z"
      },
      {
        "name": "Authenticate the original receipt and the exact reviewed inspection",
        "status": "completed",
        "conclusion": "success",
        "number": 3,
        "started_at": "2026-12-16T22:30:24Z",
        "completed_at": "2026-12-16T22:30:41Z"
      },
      {
        "name": "Read the original locked journal and both retained interfaces",
        "status": "completed",
        "conclusion": "failure",
        "number": 4,
        "started_at": "2026-12-16T22:30:41Z",
        "completed_at": "2026-12-16T22:31:01Z"
      },
      {
        "name": "Check the exact committed v2 publish and active pointer",
        "status": "completed",
        "conclusion": "skipped",
        "number": 5,
        "started_at": "2026-12-16T22:31:01Z",
        "completed_at": "2026-12-16T22:31:01Z"
      },
      {
        "name": "Preserve the read-only observation of the original publish",
        "status": "completed",
        "conclusion": "skipped",
        "number": 6,
        "started_at": "2026-12-16T22:31:01Z",
        "completed_at": "2026-12-16T22:31:01Z"
      },
      {
        "name": "Post Run actions/checkout@v4",
        "status": "completed",
        "conclusion": "success",
        "number": 12,
        "started_at": "2026-12-16T22:31:01Z",
        "completed_at": "2026-12-16T22:31:01Z"
      },
      {
        "name": "Complete job",
        "status": "completed",
        "conclusion": "success",
        "number": 13,
        "started_at": "2026-12-16T22:31:01Z",
        "completed_at": "2026-12-16T22:31:01Z"
      }
    ]
  },
  {
    "id": 153860554771,
    "run_id": 49921350445,
    "run_attempt": 1,
    "head_sha": "a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa",
    "name": "manager3-interface",
    "status": "completed",
    "conclusion": "skipped",
    "steps": []
  },
  {
    "id": 153860554948,
    "run_id": 49921350445,
    "run_attempt": 1,
    "head_sha": "a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa",
    "name": "prepare",
    "status": "completed",
    "conclusion": "skipped",
    "steps": []
  }
];
M.priorRead(observer,observed,[]);
assert.throws(()=>M.priorRead(observer,observed,artifacts),R.Refusal);
assert.throws(()=>M.priorRead({...observer,run_attempt:2},observed,[]),R.Refusal);
for(const index of [0,1,2]) {
  const copy=R.clone(observed);
  copy[index].steps.push({name:'extra',conclusion:'success'});
  assert.throws(()=>M.priorRead(observer,copy,[]),R.Refusal);
}
