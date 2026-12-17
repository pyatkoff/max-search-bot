'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const M=require('../tools/manager3_reconciled_2087');
const O=require('../tools/manager3_operation_state');

module.exports=async function afterObservation(originals) {
  const root=R.API_ROOT+'/actions/runs/';
  const route=R.API_ROOT+'/actions/workflows/manager3-ui-route.yml/runs?';
  const [parent,,observer]=originals;
  const title='m3-ui:v2:publish:6930365076:2026-12-17T00:20:00Z';
  const next={...parent,id:60000000001,head_sha:'9e48bd98ab02d90254e7eda15c5d337016fc5052',
    created_at:'2026-12-17T00:20:01Z',updated_at:'2026-12-17T00:21:00Z',
    name:'Manager3 independent interface v2',display_title:title};
  const later={...next,id:next.id+1,created_at:'2026-12-17T00:22:01Z',updated_at:'2026-12-17T00:23:00Z',
    display_title:title.replace('publish','restore').replace('20:00Z','22:00Z')};

  async function verify(change=()=>{},prior) {
    const f=R.clone({tail:[next],same:[parent],interval:originals,artifacts:[],gate:false});
    change(f);
    const list=(key,items)=>({total_count:items.length,[key]:items});
    const api=async(method,path)=>{
      assert.equal(method,'GET');
      if(path===route+'head_sha='+parent.head_sha+'&event=workflow_dispatch&per_page=100')
        return list('workflow_runs',f.same);
      if(path===route+'created=%3E%3D2026-12-16T21%3A30%3A59Z&per_page=100')
        return list('workflow_runs',[...f.tail].reverse().concat(f.interval));
      if(path===R.API_ROOT+'/compare/'+parent.head_sha+'...'+next.head_sha+'?per_page=1')
        return {status:f.diverged?'diverged':'ahead',merge_base_commit:{sha:parent.head_sha}};
      if(path===R.API_ROOT+'/compare/'+next.head_sha+'...'+f.current+'?per_page=1')
        return {status:'behind',merge_base_commit:{sha:f.current}};
      for(const row of f.tail) {
        if(path===root+row.id+'/artifacts?per_page=100') return list('artifacts',f.artifacts);
        if(path!==root+row.id+'/attempts/1/jobs?per_page=100') continue;
        const job={id:row.id*10,run_id:row.id,run_attempt:1,head_sha:row.head_sha,status:'completed'};
        const prepare={...job,name:'prepare',conclusion:'failure',steps:[]};
        const writer={...job,id:job.id+1,name:'manager3-interface',conclusion:'skipped',steps:[]};
        if(f.gate) {
          prepare.conclusion='success';
          prepare.steps=[{name:'Check APP authority and rehearse both directions before the shared window',
            number:1,status:'completed',conclusion:'success'}];
          const checkout='Run actions/checkout@v4';
          writer.conclusion='failure';
          writer.steps=['Set up job',checkout,checkout,O.gate,
            'Revalidate and switch the installed Manager3 interface','Preserve the Manager3 result',
            O.terminal+' —  — ','Post '+checkout,'Post '+checkout,'Complete job'].map((name,i)=>
            ({name,number:i+1,status:'completed',conclusion:i===3?'failure':i>=4&&i<=6?'skipped':'success'}));
        }
        f.edit?.(prepare,writer);
        return list('jobs',[prepare,writer]);
      }
      assert.fail('unexpected API read');
    };
    return M.inventory(api,parent,f.current || next.head_sha,prior);
  }

  const first=await verify();
  assert.ok(R.sha(next.head_sha) && /^[a-f0-9]{64}$/.test(first));
  assert.equal(await verify(undefined,first),first);
  await verify(f=>{f.gate=true;});
  await verify(f=>f.tail.push(later));
  await verify(f=>{f.tail[0].display_title=title.replace('publish','retire');});
  await assert.rejects(verify(f=>f.tail.push(later),first),R.Refusal);
  await assert.rejects(verify(f=>{f.tail=[];},first),R.Refusal);
  await assert.rejects(verify(f=>{f.gate=true;},first),R.Refusal);
  const changes=[
    f=>{f.diverged=true;}, f=>{f.current='f'.repeat(40);},
    f=>f.interval.pop(), f=>f.same.push(next), f=>f.tail.push(next),
    f=>f.tail.push({...later,display_title:title}),
    f=>f.tail.push({...later,display_title:later.display_title.replace('22:00Z','21:00Z')}),
    f=>{f.tail[0].display_title=title.replace('2026-12-17T00:20:00Z',observer.updated_at);},
    f=>{f.tail[0].display_title=title.replace('6930365076','123');},
    f=>{f.tail[0].display_title=title.replace('publish','activate');},
    f=>{f.tail[0].display_title=title.replace('20:00Z','20:02Z');},
    f=>{f.tail[0].actor.id++;}, f=>{f.tail[0].triggering_actor.id++;},
    f=>{f.tail[0].repository.id++;}, f=>{f.tail[0].head_repository.id++;},
    f=>{f.edit=(p,w)=>w.steps.push({});}, f=>{f.edit=p=>p.run_attempt++;},
    f=>{f.edit=(p,w)=>{w.conclusion='failure';};},
    f=>{f.gate=true; f.edit=(p,w)=>{w.steps[4].conclusion='success';};},
    f=>{f.gate=true; f.edit=(p,w)=>w.steps.pop();},
    f=>f.artifacts.push({id:1}), f=>{f.gate=true; f.artifacts.push({id:2});}
  ];
  for(const [key,value] of Object.entries({head_sha:parent.head_sha,event:'push',status:'in_progress',
    conclusion:'success',name:'other',workflow_id:1,path:'other',head_branch:'other',run_attempt:2,
    created_at:observer.created_at,updated_at:observer.updated_at})) {
    changes.push(f=>{f.tail[0][key]=value;});
  }
  for(const change of changes) await assert.rejects(verify(change),R.Refusal,String(change));
  console.log('PASS #2087 after observation, both proven no-write paths, 3 inventory changes and '+changes.length+' refusals');
};
