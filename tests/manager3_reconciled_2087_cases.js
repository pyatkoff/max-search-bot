'use strict';
// Public UI hashes and projected Actions step records only. Use immutable
// native bytes so even offline verification must pass the real ZIP reader.
const R=require('../tools/deployment_release'),M=require('../tools/manager3_reconciled_2087');
const assert=require('node:assert/strict');
const repo={id:1342493152,full_name:R.REPOSITORY},actor={id:226193297};
const root=R.API_ROOT+'/actions/runs/';
const route=R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?';
function run(id,head_sha,head_branch,event,conclusion,created_at,updated_at) {
  return {id,head_sha,head_branch,event,conclusion,created_at,updated_at,run_attempt:1,status:'completed',
    workflow_id:454798596,path:R.PREFIX+'manager3-ui-route.yml',repository:repo,head_repository:repo,
    actor,triggering_actor:actor,display_title:'m3-ui:v2:publish:6930365076:2026-12-16T21:30:59Z'};
}
const runs=[
  run(49909874713,'5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4','main','workflow_dispatch',
    'failure','2026-12-16T21:31:26Z','2026-12-16T21:34:41Z'),
  run(49921350445,'a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa','ops/inspect-pr2087-20261216','push',
    'failure','2026-12-16T22:30:14Z','2026-12-16T22:31:04Z'),
  run(49925835284,'c54e4745824c8aff29ed286528836d83afedca58','ops/trace-pr2087-20261216','push',
    'success','2026-12-16T22:54:38Z','2026-12-16T22:55:09Z')
];
const publish=[
  {"id":153819861170,"run_id":49909874713,"run_attempt":1,"head_sha":"5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4","name":"prepare","status":"completed","conclusion":"success",
    "steps":[{"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-16T21:31:32Z","completed_at":"2026-12-16T21:31:32Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-16T21:31:32Z","completed_at":"2026-12-16T21:31:36Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-16T21:31:36Z","completed_at":"2026-12-16T21:33:11Z"},
      {"name":"Check APP authority and rehearse both directions before the shared window","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-16T21:33:11Z","completed_at":"2026-12-16T21:33:28Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":7,"started_at":"2026-12-16T21:33:28Z","completed_at":"2026-12-16T21:33:28Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":8,"started_at":"2026-12-16T21:33:28Z","completed_at":"2026-12-16T21:33:28Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":9,"started_at":"2026-12-16T21:33:28Z","completed_at":"2026-12-16T21:33:28Z"}]},
  {"id":153821323130,"run_id":49909874713,"run_attempt":1,"head_sha":"5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4","name":"manager3-interface","status":"completed","conclusion":"failure",
    "steps":[{"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-16T21:33:35Z","completed_at":"2026-12-16T21:33:35Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-16T21:33:35Z","completed_at":"2026-12-16T21:33:39Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-16T21:33:39Z","completed_at":"2026-12-16T21:34:02Z"},
      {"name":"Recheck Manager3 admission before server access","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-16T21:34:02Z","completed_at":"2026-12-16T21:34:16Z"},
      {"name":"Revalidate and switch the installed Manager3 interface","status":"completed","conclusion":"success","number":5,"started_at":"2026-12-16T21:34:16Z","completed_at":"2026-12-16T21:34:36Z"},
      {"name":"Preserve the Manager3 result","status":"completed","conclusion":"success","number":6,"started_at":"2026-12-16T21:34:36Z","completed_at":"2026-12-16T21:34:37Z"},
      {"name":"Read back the original Manager3 archive — 17048254715 — b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe","status":"completed","conclusion":"failure","number":7,"started_at":"2026-12-16T21:34:37Z","completed_at":"2026-12-16T21:34:38Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":13,"started_at":"2026-12-16T21:34:38Z","completed_at":"2026-12-16T21:34:38Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":14,"started_at":"2026-12-16T21:34:38Z","completed_at":"2026-12-16T21:34:39Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":15,"started_at":"2026-12-16T21:34:39Z","completed_at":"2026-12-16T21:34:39Z"}]}
];
const stopped=[
  {"id":153860551431,"run_id":49921350445,"run_attempt":1,"head_sha":"a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa","name":"inspect-2087","status":"completed","conclusion":"failure",
    "steps":[{"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-16T22:30:19Z","completed_at":"2026-12-16T22:30:20Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-16T22:30:20Z","completed_at":"2026-12-16T22:30:24Z"},
      {"name":"Authenticate the original receipt and the exact reviewed inspection","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-16T22:30:24Z","completed_at":"2026-12-16T22:30:41Z"},
      {"name":"Read the original locked journal and both retained interfaces","status":"completed","conclusion":"failure","number":4,"started_at":"2026-12-16T22:30:41Z","completed_at":"2026-12-16T22:31:01Z"},
      {"name":"Check the exact committed v2 publish and active pointer","status":"completed","conclusion":"skipped","number":5,"started_at":"2026-12-16T22:31:01Z","completed_at":"2026-12-16T22:31:01Z"},
      {"name":"Preserve the read-only observation of the original publish","status":"completed","conclusion":"skipped","number":6,"started_at":"2026-12-16T22:31:01Z","completed_at":"2026-12-16T22:31:01Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":12,"started_at":"2026-12-16T22:31:01Z","completed_at":"2026-12-16T22:31:01Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":13,"started_at":"2026-12-16T22:31:01Z","completed_at":"2026-12-16T22:31:01Z"}]},
  {"id":153860554771,"run_id":49921350445,"run_attempt":1,"head_sha":"a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa","name":"manager3-interface","status":"completed","conclusion":"skipped",
    "steps":[]},
  {"id":153860554948,"run_id":49921350445,"run_attempt":1,"head_sha":"a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa","name":"prepare","status":"completed","conclusion":"skipped",
    "steps":[]}
];
const verified=[
  {"id":153876294398,"run_id":49925835284,"run_attempt":1,"head_sha":"c54e4745824c8aff29ed286528836d83afedca58","name":"inspect-2087","status":"completed","conclusion":"success",
    "steps":[{"name":"Set up job","status":"completed","conclusion":"success","number":1,"started_at":"2026-12-16T22:54:42Z","completed_at":"2026-12-16T22:54:43Z"},
      {"name":"Run actions/checkout@v4","status":"completed","conclusion":"success","number":2,"started_at":"2026-12-16T22:54:43Z","completed_at":"2026-12-16T22:54:47Z"},
      {"name":"Authenticate the original receipt and the exact reviewed inspection","status":"completed","conclusion":"success","number":3,"started_at":"2026-12-16T22:54:47Z","completed_at":"2026-12-16T22:55:00Z"},
      {"name":"Read the original locked journal and both retained interfaces","status":"completed","conclusion":"success","number":4,"started_at":"2026-12-16T22:55:00Z","completed_at":"2026-12-16T22:55:06Z"},
      {"name":"Check the exact committed v2 publish and active pointer","status":"completed","conclusion":"success","number":5,"started_at":"2026-12-16T22:55:06Z","completed_at":"2026-12-16T22:55:06Z"},
      {"name":"Preserve the read-only observation of the original publish","status":"completed","conclusion":"success","number":6,"started_at":"2026-12-16T22:55:06Z","completed_at":"2026-12-16T22:55:07Z"},
      {"name":"Post Run actions/checkout@v4","status":"completed","conclusion":"success","number":12,"started_at":"2026-12-16T22:55:07Z","completed_at":"2026-12-16T22:55:07Z"},
      {"name":"Complete job","status":"completed","conclusion":"success","number":13,"started_at":"2026-12-16T22:55:07Z","completed_at":"2026-12-16T22:55:07Z"}]},
  {"id":153876296857,"run_id":49925835284,"run_attempt":1,"head_sha":"c54e4745824c8aff29ed286528836d83afedca58","name":"prepare","status":"completed","conclusion":"skipped",
    "steps":[]},
  {"id":153876298383,"run_id":49925835284,"run_attempt":1,"head_sha":"c54e4745824c8aff29ed286528836d83afedca58","name":"manager3-interface","status":"completed","conclusion":"skipped",
    "steps":[]}
];
const files=[[{"id":17048254715,"name":"manager3-confirmed-49909874713","size_in_bytes":1516,"expired":false,"digest":"sha256:b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe","created_at":"2026-12-16T21:34:37Z","workflow_run":{"id":49909874713,"repository_id":1342493152,"head_repository_id":1342493152,"head_branch":"main","head_sha":"5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4"}}],[],[{"id":17057707074,"name":"manager3-observation-49909874713-49925835284","size_in_bytes":1148,"expired":false,"digest":"sha256:5f2634dfe696403f81ba21d33e59274592a9a5e28d061b364eb997ccf70bcbba","created_at":"2026-12-16T22:55:07Z","workflow_run":{"id":49925835284,"repository_id":1342493152,"head_repository_id":1342493152,"head_branch":"ops/trace-pr2087-20261216","head_sha":"c54e4745824c8aff29ed286528836d83afedca58"}}]];
const original=Buffer.from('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'+
  'AAABAAEAQgAAAJQFAAAAAA==','base64');
const observation=Buffer.from('UEsDBBQACAAIAOO2kF0AAAAAAAAAAAAAAAASAAAAbWFuYWdlcjMtcmVhZC5qc29u1VVNjp25DdznGN+6bVAURYp9lSAw+DvuwH7d'+
  'ea/tzGAwdw/USDJAbpAlBYmqKlaBv18W7y8/63q+ViP4JG3lXWjFZWPNmNBRuSOayKb62s1jT2HmkIBBabZbwj5t6JW6Egnd5xDH'+
  'Ac66pw7fyaULXJZDAQktbijZi7YNkpm2/Hq64vXWL/fvlV/uP27X80WqoFtIxryerpfb492+fas8aGtI5GBfg8mgAXlWsQ3bPbjF'+
  'LFDa6ePZe93eH9fzXy8AVHQkUOSRrMGssTmMTSZsga0wdGGJywScyli4qGkwobFdT9daM0iZRDJm7UonpoUbHXEto2XK1sUuq4V3'+
  'WnlpWOnAjcBwPV291kRcvGKbkdquNW2Jm04lAmb0KWFYmBBlg2lEgy/fDUPHQSHkCNsTHHbAxLJRTghKsnbrGEhEHbO3NSEUTEcp'+
  'JwWHNVYfFNRiC8Gmp6rOdQSL9LVabU/dNgWPxCI7h84azjX2WEAEug4RpmUROBKZWKjMIk4XibVEhviUGXugRopEi+7kLVVDupxJ'+
  'DpFeac2wducOnDJtb1MjTo3omTjGUkXobYujbcSuUgrgyHQ9pjFVLcuMRRG0PALmiPAK3KhAzlXSMFqAGIc6E6RAGk3GfbQgZc/z'+
  'byNwsToZtm9l9CzAMW1mzEGrHZSTa6WsMPPRw1UOEaSCJs6kztRKscxhQW5aqyY0LRCXHGpCU2bX8DWhQN0nj3n97el6q1u+3H65'+
  'ntu+PerU9369f/9yMvp6e/x5/tUeJ7Kv/qj7z8rrHL19scejjs/30/V2r3759Xq+OEsDj6qzGbltpxqSmSJJBeFgcFqSHbVjHhaw'+
  'fMbAtr3siPN2r58vrz8e1/PlP2757eO/e73by+1E8ffru93sl7rPz/E4l1ICbG0bqBlIQ5gWkOu07I9qYrrqcGzZs1oxaRK4DMlS'+
  'PWL+t+PfT8MThKDYc+jwXrOMBXkSTWNXh0GRuvbkjSaHYzHHQm+yPWzoB1zLuv8boCtzSVe4e84oc6EwNdm6FCh1LxhRNbcwCC2w'+
  'Dwp7wFZCxD/7fcAr4yWaas450Cb2xmIwxUl1TDqXbc2pPbrbjYKa1rJte++cdv3xdD3ia3236/my22/vrz/un/+jwKeX2+Ot4v0T'+
  'wpbPP8f1dD3qHz/qFnU9DzzVhwP+D8cAjh2yLaiXMOZyIrChW1DXjIPV95xAJ6nFllTZkbEXBero/xlD15yMtDKNG0BxWFEGm2R5'+
  'ovTIbQmrHHybgYWeTRTdw4egnjH88/7yXvcvj6+Gi8/+ob1JqgVaiz1C9GycbEGomL4HsJfIsRM1jyOkC2LNCFSt64+//AtQSwcI'+
  'zHSGvOYDAABiBwAAUEsBAi0DFAAIAAgA47aQXcx0hrzmAwAAYgcAABIAAAAAAAAAAAAgAKSBAAAAAG1hbmFnZXIzLXJlYWQuanNv'+
  'blBLBQYAAAAAAQABAEAAAAAmBAAAAAA=','base64');

module.exports=async function cases() {
  await require('./manager3_after_observation')(runs);
  const snapshot={runs,files,jobs:[publish,stopped,verified]};
  const test=async(change=()=>{})=>{
    const f=R.clone(snapshot);
    f.interval=R.clone(f.runs);
    f.same=[f.runs[0]];
    change(f);
    const list=(key,items)=>({total_count:items.length,[key]:items});
    let tipReads=0;
    const api=async(method,path)=>{
      assert.equal(method,'GET');
      if(path===route+'head_sha='+runs[0].head_sha+'&event=workflow_dispatch&per_page=100')
        return list('workflow_runs',f.same);
      if(path===route+'created=%3E%3D2026-12-16T21%3A30%3A59Z&per_page=100')
        return list('workflow_runs',f.interval);
      for(const [i,row] of runs.entries()){
        const prefix=root+row.id;
        if(path===prefix)return f.runs[i];
        if(path===prefix+'/attempts/1/jobs?per_page=100')return list('jobs',f.jobs[i]);
        if(path===prefix+'/artifacts?per_page=100')return list('artifacts',f.files[i]);
      }
      if(path===R.API_ROOT+'/git/ref/heads/manager3-receipts'){
        const moved=++tipReads>f.moveAfter;
        return {ref:'refs/heads/manager3-receipts',object:{type:'commit',sha:(moved?'b':'a').repeat(40)}};
      }
      for(const i of [0,2]){
        const ref=files[i][0];
        const file='manager3-receipts/'+runs[i].id+'/'+ref.id+'.zip';
        if(!path.startsWith(R.API_ROOT+'/contents/'+file+'?ref='))continue;
        const commit=path.slice(-40);
        assert.ok(['a'.repeat(40),'b'.repeat(40)].includes(commit));
        const buf=Buffer.from(i===0?original:observation);
        if(f.changedCopy===i)buf[7]^=1;
        return {type:'file',path:file,size:buf.length,encoding:'base64',sha:R.gitBlob(buf),
          content:buf.toString('base64')};
      }
      assert.fail('unexpected API read');
    };
    api.artifact=async meta=>{
      const buf=Buffer.from(meta.id===originalId?original:observation);
      if(meta.id===f.corrupt)buf[7]^=1;
      return buf;
    };
    await M.inventory(api,f.runs[0]);
    const result=await M.evidence(api,f.runs[0]);
    if(f.noCopies)assert.equal(tipReads,0);
    return result;
  };
  const originalId=17048254715;
  const originalNow=Date.now;
  const expiry=i=>Date.parse(runs[i].updated_at)+7*86400000;
  const expired=f=>{for(const i of [0,2])f.files[i][0].expired=true;};
  try {
    Date.now=()=>expiry(0)-1;
    await test(f=>{f.noCopies=true;});
    await assert.rejects(test(f=>{f.files[0]=[];}),R.Refusal);
    Date.now=()=>expiry(0);
    await test(f=>{f.files[0][0].expired=true;});
    await assert.rejects(test(expired),R.Refusal);
    Date.now=()=>expiry(2);
    await test(expired);
    await test(f=>{f.files[0]=[];f.files[2]=[];});
    for(const i of [0,2]){
      await assert.rejects(test(f=>{expired(f);f.changedCopy=i;}),R.Refusal);
      await assert.rejects(test(f=>{f.corrupt=files[i][0].id;}),R.Refusal);
    }
    // Both previous lookups could be stable individually but refer to different commits.
    await assert.rejects(test(f=>{expired(f);f.moveAfter=2;}),R.Refusal,'split receipt history');
    for(const n of [1,3,4])await assert.rejects(test(f=>{expired(f);f.moveAfter=n;}),R.Refusal);
    console.log('PASS staggered expiry and pair-wide archive consistency');
  } finally { Date.now=originalNow; }
  const result=await test();
  assert.equal(result.ref.artifact,originalId);
  assert.equal(result.proof.receipt.run_id,'49909874713');
  const url=new URL('https://example.invalid/manager3/assets/release.php');
  const options={credentials:'omit',cache:'no-store',redirect:'error'};
  for(const values of [['conditional'],[],['full'],['conditional','full'],['conditional','conditional']]) {
    const response=new Response('unchanged');
    for(const value of values)response.headers.append('X-Manager3-Profile',value);
    const request=M.conditionalResponses(async (input,init)=>{
      assert.equal(input,url);
      assert.equal(init,options);
      return response;
    });
    if(values.length===1 && values[0]==='conditional')assert.equal(await request(url,options),response);
    else await assert.rejects(request(url,options),{code:'manager3_web_profile'});
    assert.equal(response.bodyUsed,false);
  }
  assert.equal(result.proof.resources,8);
  assert.throws(()=>M.confirm(result,runs[0],{},{record_digest:'0'.repeat(64)}),R.Refusal);
  const changes=[
    f=>f.same.push(runs[2]),f=>f.interval.pop(),f=>f.interval.push({...runs[0],id:5}),
    f=>f.interval[0].conclusion='success',f=>f.files[1].push(files[0][0]),
    f=>f.jobs[0][1].steps[6].conclusion='success',f=>f.jobs[1][1].steps.push({name:'switch'}),
    f=>f.jobs[2][0].steps[3].conclusion='failure',f=>f.jobs[2].pop(),
    f=>f.corrupt=originalId,f=>f.corrupt=17057707074
  ];
  for(const i of [0,1,2])changes.push(f=>f.runs[i].run_attempt++,f=>f.runs[i].head_sha='0'.repeat(40),
    f=>f.runs[i].actor.id++,f=>f.runs[i].workflow_id++,f=>f.runs[i].updated_at=runs[1-i%2].updated_at);
  for(const i of [0,2])changes.push(f=>f.files[i][0].id++,f=>f.files[i][0].digest='sha256:'+'1'.repeat(64),
    f=>f.files[i][0].workflow_run.head_sha='0'.repeat(40),f=>f.files[i].push(files[i][0]));
  for(const change of changes)await assert.rejects(test(change),R.Refusal,String(change));
  console.log('PASS #2087 committed rotation and '+changes.length+' altered histories');
};
