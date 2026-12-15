'use strict';

const assert = require('node:assert/strict');
const C = require('../tools/release_slot_close');

module.exports = async function () {
  const sha='a'.repeat(40), repository={id:1342493152,full_name:'pyatkoff/max-search-bot'};
  const c={sha,deploy:10,run:11,activation:false};
  const common={repository,head_repository:repository,head_branch:'main',head_sha:sha,head_commit:{id:sha},
    created_at:'2026-12-15T10:00:00Z',run_attempt:1,status:'completed',conclusion:'skipped'};
  const parent={...common,id:20,event:'workflow_dispatch',path:'.github/workflows/manager3-ui-route.yml',
    name:'Manager3 interface request',actor:{id:226193297},triggering_actor:{id:226193297},
    display_title:'m3-ui:v1:rollback:100:2026-12-15T09:00:00Z',updated_at:'2026-12-15T10:01:00Z',conclusion:'failure'};
  const child={...common,id:21,event:'workflow_run',path:C.CLOSER,name:'Configure AnyTour modeled value goal',
    created_at:'2026-12-15T10:01:01Z',display_title:'m3-return:v1:20:1'};
  const own={...child,id:c.run,display_title:'deploy-proof:v1:10:1',status:'in_progress',conclusion:null};
  const jobs=(run,names)=>({total_count:names.length,jobs:names.map((name,i)=>({name,id:run.id*10+i,
    run_id:run.id,run_attempt:1,head_sha:sha,status:'completed',conclusion:'skipped',steps:[]}))});
  const route=jobs(parent,['prepare','manager3-interface']);
  route.jobs[0].conclusion='failure';
  const tail=jobs(child,['configure','release-slot-recovery','release-slot']);
  async function select(change=()=>{}) {
    const data=structuredClone({parent,child,route,tail,extra:[]});
    change(data);
    const runs=[own,data.parent,data.child,...data.extra];
    return C.selectReleaseRuns({total_count:runs.length,workflow_runs:runs},c,async path=>{
      if(path==='/actions/runs/20/attempts/1/jobs?per_page=100')return data.route;
      if(path==='/actions/runs/21/attempts/1/jobs?per_page=100')return data.tail;
      assert.fail('unexpected read '+path);
    });
  }
  const clean=await select();
  assert.deepEqual(clean.runs,{total_count:2,workflow_runs:[own,parent]});
  assert.equal(clean.waiting,false);
  for(const action of ['activate','rollback','publish','restore','retire']){
    const title=parent.display_title.replace('rollback',action);
    const dynamic=await select(x=>{
      x.parent.name=x.parent.display_title=title;
      x.child.name=x.child.display_title;
    });
    assert.deepEqual(dynamic.runs.workflow_runs,[own,{...parent,name:title,display_title:title}]);
    assert.equal(dynamic.waiting,false);
  }
  const pending=await select(x=>Object.assign(x.child,{status:'queued',conclusion:null}));
  assert.equal(pending.waiting,true);
  assert.equal(pending.pending[0].run_id,'21');
  for(const change of [
    x=>x.parent.name=x.parent.display_title.replace('rollback','activate'),
    x=>x.parent.name=x.parent.display_title+' ', x=>x.parent.name=x.parent.display_title='other',
    x=>x.parent.name=x.parent.display_title=x.parent.display_title.replace(':100:',':0100:'),
    x=>x.parent.name=x.parent.display_title=x.parent.display_title.replace('12-15','02-31'),
    x=>x.child.name=x.child.display_title+' ', x=>x.parent.display_title=undefined,
    x=>x.parent.event='push', x=>x.parent.path=C.CLOSER, x=>x.parent.actor.id++,
    x=>x.parent.run_attempt++, x=>x.parent.head_sha='b'.repeat(40), x=>x.parent.conclusion='success',
    x=>x.parent.updated_at='2026-12-15T11:00:00Z', x=>x.parent.display_title='other',
    x=>x.route.jobs[1].conclusion='failure', x=>x.route.jobs[1].steps.push({}),
    x=>x.child.run_attempt++, x=>x.child.head_repository.id++, x=>x.child.head_commit.id='',
    x=>x.child.display_title='m3-return:v1:20:2', x=>x.child.conclusion='failure',
    x=>x.extra.push({...x.child,id:22}), x=>x.tail.total_count++, x=>x.tail.jobs.pop(),
    x=>x.tail.jobs[1].name='configure', x=>x.tail.jobs[0].run_id++, x=>x.tail.jobs[2].run_attempt++,
    x=>x.tail.jobs[2].steps.push({}), x=>x.tail.jobs[2].conclusion='success',
  ]) await assert.rejects(select(change),/manager3|untrusted_run/);
  // The actual Deploy wave still needs exactly one closer.
  const wave=C.REQUIRED.map(([file,event,name],i)=>({...common,id:i===0?c.deploy:100+i,
    event,name,path:'.github/workflows/'+file,conclusion:'success'}));
  for (const extra of [wave,[...wave,{...own,id:22}]]) {
    const {runs}=await select(x=>x.extra.push(...extra));
    if(extra===wave)assert.equal(C.gateState(runs,c),'ready');
    else assert.throws(()=>C.gateState(runs,c),/ambiguous_closer/);
  }
};
