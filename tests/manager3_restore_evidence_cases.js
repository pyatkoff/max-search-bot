'use strict';
const assert=require('node:assert/strict');
const {shape,refusal}=require('../tools/manager3_restore_evidence');
const repo={id:1342493152,full_name:'pyatkoff/max-search-bot'};
const selected=[
  "2026-12-15T12:34:02.2287153Z   PREPARED_BINDING: 5326c9b3aaa73efc5139eec0ada3b2958eb6cea9a2746695fc318d1a7bd3a7a5",
  "2026-12-15T12:34:43.7284430Z Manager3 stopped. Retain #1122 and reconcile before any further operation. unconfirmed",
  "2026-12-15T12:34:43.9168970Z Manager3 delivery stopped: JSONDecodeError",
  "2026-12-15T12:34:43.9335971Z ##[error]Process completed with exit code 1.",
  "2026-12-15T12:34:44.0686083Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."
];
const original=[
  [
    {
      "id": 49540655324,
      "path": ".github/workflows/manager3-ui-route.yml",
      "run_attempt": 1,
      "head_sha": "99302834933c9154587458ab3c2a6c2fb0d43657",
      "head_branch": "main",
      "event": "workflow_dispatch",
      "created_at": "2026-12-15T12:32:00Z",
      "conclusion": "failure",
      "status": "completed",
      "display_title": "m3-ui:v1:restore:6930365076:2026-12-15T12:31:38Z",
      "workflow_id": 454798596,
      "updated_at": "2026-12-15T12:34:48Z"
    },
    [
      {
        "id": 152528644491,
        "name": "prepare",
        "conclusion": "success",
        "steps": [
          [
            "Set up job",
            "success"
          ],
          [
            "Run actions/checkout@v4",
            "success"
          ],
          [
            "Run actions/checkout@v4",
            "success"
          ],
          [
            "Check APP authority and rehearse both directions before the shared window",
            "success"
          ],
          [
            "Post Run actions/checkout@v4",
            "success"
          ],
          [
            "Post Run actions/checkout@v4",
            "success"
          ],
          [
            "Complete job",
            "success"
          ]
        ]
      },
      {
        "id": 152529464113,
        "name": "manager3-interface",
        "conclusion": "failure",
        "steps": [
          [
            "Set up job",
            "success"
          ],
          [
            "Run actions/checkout@v4",
            "success"
          ],
          [
            "Run actions/checkout@v4",
            "success"
          ],
          [
            "Revalidate and switch the installed Manager3 interface",
            "failure"
          ],
          [
            "Preserve the Manager3 result",
            "failure"
          ],
          [
            "Post Run actions/checkout@v4",
            "success"
          ],
          [
            "Post Run actions/checkout@v4",
            "success"
          ],
          [
            "Complete job",
            "success"
          ]
        ]
      }
    ]
  ],
  [
    {
      "id": 49541171375,
      "path": ".github/workflows/modeled-conversion-value-export.yml",
      "run_attempt": 1,
      "head_sha": "99302834933c9154587458ab3c2a6c2fb0d43657",
      "head_branch": "main",
      "event": "workflow_run",
      "created_at": "2026-12-15T12:34:51Z",
      "conclusion": "skipped",
      "status": "completed",
      "display_title": "m3-return:v1:49540655324:1",
      "workflow_id": 404979772,
      "updated_at": "2026-12-15T12:34:53Z"
    },
    [
      {
        "id": 152530456878,
        "name": "release-slot-recovery",
        "conclusion": "skipped",
        "steps": []
      },
      {
        "id": 152530458042,
        "name": "configure",
        "conclusion": "skipped",
        "steps": []
      },
      {
        "id": 152530520906,
        "name": "release-slot",
        "conclusion": "skipped",
        "steps": []
      }
    ]
  ]
];
refusal(selected);
for (const lines of [[],selected.slice(1),selected.toReversed(),[...selected,selected[2]],selected.map(s=>s.replace('JSONDecodeError','Unknown'))]) {
  assert.throws(()=>refusal(lines));
}
for(const [i,[meta,raw]] of original.entries()){
  const tail=i===1;
  const r={...meta,actor:{id:226193297},triggering_actor:{id:226193297},repository:repo,head_repository:repo};
  const jobs=raw.map(j=>({...j,run_id:r.id,run_attempt:1,head_sha:r.head_sha,status:'completed',
    steps:j.steps.map(([name,conclusion])=>({name,conclusion,status:'completed'}))}));
  shape(r,jobs,tail);
  for (const drift of [{id:1},{workflow_id:1},{head_sha:'1'.repeat(40)},{run_attempt:2},{display_title:'other'},
      {head_branch:'wrong'},{status:'in_progress'},{conclusion:'success'},{event:'pull_request'}]) {
    assert.throws(()=>shape({...r,...drift},jobs,tail));
  }
  for(const rows of [[],jobs.slice(1),[...jobs,jobs[0]],jobs.map(j=>({...j,id:1})),jobs.map(j=>({...j,run_id:1})),
    jobs.map(j=>({...j,run_attempt:2})),jobs.map(j=>({...j,steps:[{name:'unclassified',conclusion:'success'}]}))]){
    assert.throws(()=>shape(r,rows,tail));
  }
  if(!tail){
    const changed=structuredClone(jobs);
    changed.find(j=>j.name==='manager3-interface').steps[3].conclusion='success';
    assert.throws(()=>shape(r,changed,tail));
  }
}
console.log('Verified fixed original failed restore and empty child, including drift refusals');
