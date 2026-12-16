'use strict';
const assert=require('node:assert/strict');
const {shape,refusal}=require('../tools/manager3_refused_retire_evidence');
const repo={id:1342493152,full_name:'pyatkoff/max-search-bot'};
const selected=[
  "2026-12-16T16:11:04.0522140Z   PREPARED_BINDING: de09e718296860b437c5b6407475b7e2082f7967881b493b41ac0f1b23e7d416",
  "2026-12-16T16:11:07.1693090Z Manager3 stopped. Retain #1122 and reconcile before any further operation. transport_failed",
  "2026-12-16T16:11:07.1792481Z ##[error]Process completed with exit code 1.",
  "2026-12-16T16:11:07.3315351Z ##[error]No files were found with the provided path: /home/runner/work/_temp/manager3-result.json. No artifacts will be uploaded."
];
const original=[
  [
    {
      "id": 49842103952,
      "path": ".github/workflows/manager3-ui-route.yml",
      "run_attempt": 1,
      "head_sha": "214c33cb2d7fb2c60cad252760feaadf672fb0e1",
      "head_branch": "main",
      "event": "workflow_dispatch",
      "created_at": "2026-12-16T16:09:05Z",
      "conclusion": "failure",
      "status": "completed",
      "display_title": "m3-ui:v1:retire:6930365076:2026-12-16T16:08:00Z",
      "workflow_id": 454798596,
      "updated_at": "2026-12-16T16:11:10Z"
    },
    [
      {
        "id": 153578241812,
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
        "id": 153579290889,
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
      "id": 49842592194,
      "path": ".github/workflows/modeled-conversion-value-export.yml",
      "run_attempt": 1,
      "head_sha": "214c33cb2d7fb2c60cad252760feaadf672fb0e1",
      "head_branch": "main",
      "event": "workflow_run",
      "created_at": "2026-12-16T16:11:14Z",
      "conclusion": "skipped",
      "status": "completed",
      "display_title": "m3-return:v1:49842103952:1",
      "workflow_id": 404979772,
      "updated_at": "2026-12-16T16:11:16Z"
    },
    [
      {
        "id": 153580075345,
        "name": "release-slot-recovery",
        "conclusion": "skipped",
        "steps": []
      },
      {
        "id": 153579943596,
        "name": "configure",
        "conclusion": "skipped",
        "steps": []
      },
      {
        "id": 153579944784,
        "name": "release-slot",
        "conclusion": "skipped",
        "steps": []
      }
    ]
  ]
];
refusal(selected);
for (const lines of [[],selected.slice(1),selected.toReversed(),[...selected,selected[2]],selected.map(s=>s.replace('transport_failed','manager3_unknown'))]) {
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
console.log('Verified fixed original failed retire and empty child, including drift refusals');
