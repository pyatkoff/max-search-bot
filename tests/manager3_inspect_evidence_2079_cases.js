'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_2079');
const observation={
  "active": "bundled",
  "failed_run_in_journal": false,
  "installed": "e61003f122740cf748f3de064f15a00a763c8f7d",
  "intents": [
    "00292b2409261d69c669c86ca6a7308708901952e7b73023962e254f41642a6a",
    "553c496477dc3e8edb4645282b2255a45a96afe6b75f768daebe9cae91282060",
    "f55322565c8aa49a8e53a57ba939440662b37ca2e2d0cea1641cf0b5b8f0191a",
    "74b208bd0b08c032ea1eb42094758f9112444fc3f8af420e03b27eb490b0515f",
    "f4f7a520a3bd99935c27fcdb55f9a8398a372cd16778d193e1b6e18150440950",
    "645acc21d264674eaaccc27f7c557717b373c8129cd77cf798d687ee17feb647",
    "7f5daf6058fd8c2373a88a9a46d9ccf3d21159920f8a56cfa1c8ee94c06cddb9",
    "ca999eaddc54cc45bcc031ccbec282904b6ee7f01f7046219b640d70da43628f",
    "496bd88a9f206e69b4a2fb8962bde0213a3dc3145fb096d6e5d75caab1f1b977"
  ],
  "pending": false,
  "perform_actions": false,
  "phase": "observed",
  "php_assets": 8,
  "prefix": "6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af",
  "previous": "23e40b58d88e387c820e71a4000f6a23af46b95ac06273300a18eff4e8b7f0a7-edb3dea69542d5f20be15a68968e417d3c77c555cc16183e14ad0fa371f94249",
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "schema": "anytour.manager3-inspect-2079.v1",
  "sequence": 11,
  "served": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "writer_sha256": "ded6f4b48dcdf1b0439a7ce5c1fd1d3dbfebd754834cfa46d1bfdf9d50af394a"
};
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297};
const run={id:49875425629,run_attempt:1,event:'workflow_dispatch',head_branch:'main',
  path:R.PREFIX+'manager3-ui-route.yml',head_sha:observation.installed,workflow_id:454798596,
  repository:repo,head_repository:repo,actor,triggering_actor:actor,
  display_title:'m3-ui:v2:publish:6930365076:2026-12-16T18:43:27Z',
  created_at:'2026-12-16T18:43:56Z',updated_at:'2026-12-16T18:46:14Z',status:'completed',conclusion:'failure'};
const jobs=[
  {
    "id": 153696656291,
    "run_id": 49875425629,
    "run_attempt": 1,
    "head_sha": "e61003f122740cf748f3de064f15a00a763c8f7d",
    "name": "prepare",
    "status": "completed",
    "conclusion": "success",
    "steps": [
      {"name": "Set up job", "status": "completed", "conclusion": "success", "number": 1, "started_at": "2026-12-16T18:44:03Z", "completed_at": "2026-12-16T18:44:04Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 2, "started_at": "2026-12-16T18:44:04Z", "completed_at": "2026-12-16T18:44:07Z"},
      {"name": "Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 3, "started_at": "2026-12-16T18:44:07Z", "completed_at": "2026-12-16T18:44:36Z"},
      {"name": "Check APP authority and rehearse both directions before the shared window", "status": "completed", "conclusion": "success", "number": 4, "started_at": "2026-12-16T18:44:36Z", "completed_at": "2026-12-16T18:44:52Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 7, "started_at": "2026-12-16T18:44:52Z", "completed_at": "2026-12-16T18:44:52Z"},
      {"name": "Post Run actions/checkout@v4", "status": "completed", "conclusion": "success", "number": 8, "started_at": "2026-12-16T18:44:52Z", "completed_at": "2026-12-16T18:44:52Z"},
      {"name": "Complete job", "status": "completed", "conclusion": "success", "number": 9, "started_at": "2026-12-16T18:44:52Z", "completed_at": "2026-12-16T18:44:52Z"}
    ]
  },
  {
    "id": 153697323691,
    "run_id": 49875425629,
    "run_attempt": 1,
    "head_sha": "e61003f122740cf748f3de064f15a00a763c8f7d",
    "name": "manager3-interface",
    "status": "completed",
    "conclusion": "failure",
    "steps": [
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
    ]
  }
];
M.shape(run,jobs,[]);
M.shape(run,[...jobs].reverse(),[]);
M.reading(observation);
for(const key of Object.keys(observation))assert.throws(()=>M.reading({...observation,[key]:null}),R.Refusal);
for(const key of Object.keys(run))assert.throws(()=>M.shape({...run,[key]:null},jobs,[]),R.Refusal);
for(const j of jobs)for(const step of j.steps) {
  const prior=step.conclusion;
  step.conclusion='cancelled';
  assert.throws(()=>M.shape(run,jobs,[]),R.Refusal);
  step.conclusion=prior;
}
assert.throws(()=>M.shape(run,jobs,[{}]),R.Refusal);
assert.throws(()=>M.shape(run,jobs.slice(1),[]),R.Refusal);
console.log('PASS incident 2079 origin, jobs and exact idle journal');
