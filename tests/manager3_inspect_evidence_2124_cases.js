'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_inspect_evidence_2124');
const observation={
  "active": "bundled",
  "failed_run_in_journal": false,
  "installed": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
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
    "8c359f1974c857228e6e91d7c771df8cef551735ec20b3f219f6e4dede8a7622",
    "7fe54ebdd6f959695554913c1f321823279954ca6d6275634ce865bcbe23acf9",
    "e4ca4b80e30272c568a90711be1647ed418f08ce3e1fe11a69484c49903cf4a4",
    "c5af343800c4ec079ff207a0b3182cb5fe30ee62dd0563c7218786bbcf5fcd3b"
  ],
  "pending": false,
  "perform_actions": false,
  "phase": "observed",
  "php_assets": 8,
  "prefix": "6de9c273a83f626fa8d9a24aa9247ec42160b457dfce8c324e005b3c12fa85af",
  "previous": "fe8983601b93fc20865e749147fd945e45bb1affb31d323c592f20a18d29794a-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461",
  "retained": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "0b2fc78ac4f5762d5b440a19872953c04b9b833040da4e6ad4edfcdc854c291f",
    "reader.js": "fe336245dda6f00921ae4dc6a7debd27f1d8ad05eb0b8aa0ac9e047cff1b1729"
  },
  "schema": "anytour.manager3-inspect-2124.v1",
  "sequence": 19,
  "served": {
    "manager3.css": "d7c0a58a129dc241764504b93adf4176432db991b2f783ef92d4340b717de997",
    "manager3.js": "2e2dc4c83191bf53ea67263443a6b9b014cd9583682a726fae66c52bf4a81a19",
    "reader.css": "b966e7fecbbbd3ceab74ca9a7895904d98501cee387607450a76450810894222",
    "reader.js": "ea6579d9ab6d12a32f82e60a9234ecddb35a89d39f1fffba4c4f455a8a888d3a"
  },
  "server_active": "bundled",
  "server_intents": [
    "27f55aef42a7a48b31d3e3c7f56acee073028b9a1e3413f1444417696c3e1227",
    "fb3dbde61b9d9e952f1909d7a1badac370a9ff66f20e42770c0b0e296453a4a8"
  ],
  "server_previous": "2e1af37c352dff113dd83429f67da17ac002d5252aa769b194648ce44da675a7-756fa985666c248118bc458625d845261a5ecb021028606cc73e69efd02af461",
  "server_retained": {
    "Manager3ReadHttp.php": "bfcc240c2f97d9cf5391b5b5f3b25f332a4b5c661f4bad1fd87cdd896276766e",
    "Manager3ReadV1.php": "b2bd11e6381b83a60626460ecd4228a5908c5a9f7b24440461f2aa1adf317de4"
  },
  "server_sequence": 2,
  "server_served": {
    "Manager3ReadHttp.php": "c3d750695c5184470d8b8a198a462f4a5a6b63013e4a793e9c267dcbbc20c34b",
    "Manager3ReadV1.php": "b2bd11e6381b83a60626460ecd4228a5908c5a9f7b24440461f2aa1adf317de4"
  },
  "writer_sha256": "71948949b22a70256bd4d8dd857b73d4a12f6785c4cb7cd493c3f7d741ae477f"
};
const run={
  "actor": {
    "id": 226193297
  },
  "conclusion": "failure",
  "created_at": "2026-12-17T23:23:03Z",
  "display_title": "m3-ui:v2:publish:6930365076:2026-12-17T23:22:40Z",
  "event": "workflow_dispatch",
  "head_branch": "main",
  "head_repository": {
    "full_name": "pyatkoff/max-search-bot",
    "id": 1342493152
  },
  "head_sha": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
  "id": 50182456144,
  "path": ".github/workflows/manager3-ui-route.yml",
  "repository": {
    "full_name": "pyatkoff/max-search-bot",
    "id": 1342493152
  },
  "run_attempt": 1,
  "status": "completed",
  "triggering_actor": {
    "id": 226193297
  },
  "updated_at": "2026-12-17T23:25:11Z",
  "workflow_id": 454798596
};
const jobs=[
  {
    "conclusion": "success",
    "head_sha": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
    "id": 154758654073,
    "name": "prepare",
    "run_attempt": 1,
    "run_id": 50182456144,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T23:23:09Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T23:23:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:23:12Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T23:23:09Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:23:46Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T23:23:12Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:23:59Z",
        "conclusion": "success",
        "name": "Check APP authority and rehearse both directions before the shared window",
        "number": 4,
        "started_at": "2026-12-17T23:23:46Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:23:59Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 7,
        "started_at": "2026-12-17T23:23:59Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:23:59Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 8,
        "started_at": "2026-12-17T23:23:59Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:23:59Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 9,
        "started_at": "2026-12-17T23:23:59Z",
        "status": "completed"
      }
    ]
  },
  {
    "conclusion": "failure",
    "head_sha": "dbbf09fc91408d1b6be046743677cd0621c0cbac",
    "id": 154759175564,
    "name": "manager3-interface",
    "run_attempt": 1,
    "run_id": 50182456144,
    "status": "completed",
    "steps": [
      {
        "completed_at": "2026-12-17T23:24:05Z",
        "conclusion": "success",
        "name": "Set up job",
        "number": 1,
        "started_at": "2026-12-17T23:24:04Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:24:08Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 2,
        "started_at": "2026-12-17T23:24:05Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:24:31Z",
        "conclusion": "success",
        "name": "Run actions/checkout@v4",
        "number": 3,
        "started_at": "2026-12-17T23:24:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:24:45Z",
        "conclusion": "success",
        "name": "Recheck Manager3 admission before server access",
        "number": 4,
        "started_at": "2026-12-17T23:24:31Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:25:08Z",
        "conclusion": "failure",
        "name": "Revalidate and switch the installed Manager3 interface",
        "number": 5,
        "started_at": "2026-12-17T23:24:45Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:25:08Z",
        "conclusion": "failure",
        "name": "Preserve the Manager3 result",
        "number": 6,
        "started_at": "2026-12-17T23:25:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:25:08Z",
        "conclusion": "skipped",
        "name": "Read back the original Manager3 archive —  — ",
        "number": 7,
        "started_at": "2026-12-17T23:25:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:25:08Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 13,
        "started_at": "2026-12-17T23:25:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:25:09Z",
        "conclusion": "success",
        "name": "Post Run actions/checkout@v4",
        "number": 14,
        "started_at": "2026-12-17T23:25:08Z",
        "status": "completed"
      },
      {
        "completed_at": "2026-12-17T23:25:09Z",
        "conclusion": "success",
        "name": "Complete job",
        "number": 15,
        "started_at": "2026-12-17T23:25:09Z",
        "status": "completed"
      }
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
console.log('PASS incident 2124 origin, jobs and exact idle journal');
