'use strict';
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const H=require('../tools/manager3_app_history');

function page(rows,url) {
  const value=new URL('https://api.github.com'+url).searchParams.get('created');
  if(value) {
    const [a,b]=value.split('..');
    rows=rows.filter(r=>a.startsWith('<') ? r.created_at<a.slice(1) :
      r.created_at>=a.replace(/^>=/,'')&&(!b||r.created_at<=b));
  }
  return {workflow_runs:rows.slice(0,40),total_count:rows.length};
}

module.exports=async function windows({setup,result}) {
  const {base,slot}=result.publisher;
  const path='/actions/runs?head_sha='+base+'&event=workflow_dispatch';
  const code='manager3_route_inventory';
  function runs(n) {
    return Array.from({length:n},(_,i)=>({id:i+1,status:'completed',conclusion:'success',
      created_at:R.iso(()=>Date.parse(slot.updated_at)-10000*(i+1)),updated_at:slot.updated_at}));
  }
  // The 99th UI operation creates the 100th child on a base with one Deploy.
  // The fully read list is still required, including parents outside the first page.
  for(const size of [0,1,39,40,41,99,100,101,207,999]) {
    const rows=runs(size);
    let calls=0;
    const get=async url=>{
      assert.ok(url===path+'&per_page=40'||url.startsWith(path+'&per_page=40&created='));
      calls++;
      return page(rows,url);
    };
    assert.deepEqual(await H.readRuns(get,path,code),rows);
    if(size<=40)assert.equal(calls,1);
  }
  async function reject(change,count=51) {
    const rows=runs(count);
    let n=0;
    await assert.rejects(H.readRuns(async url=>change(page(rows,url),++n,url),path,code),{code});
  }
  const alter=(n,fn)=>reject((p,i)=>{if(i===n)fn(p);return p;});
  await reject(p=>p,1000);
  await alter(1,p=>p.workflow_runs.pop());
  await alter(1,p=>p.workflow_runs[0].id=2);
  await alter(1,p=>p.workflow_runs[0].created_at='invalid');
  await alter(2,p=>p.total_count--);
  await alter(2,p=>p.workflow_runs[0]={...p.workflow_runs[0],conclusion:'failure'});
  await alter(3,p=>p.workflow_runs.at(-1).id=1);
  await alter(3,p=>p.workflow_runs.at(-1).created_at=slot.updated_at);
  await alter(4,p=>p.total_count++);
  await alter(4,p=>p.workflow_runs[0]={...p.workflow_runs[0],id:888});
  await reject(p=>{for(const row of p.workflow_runs)row.created_at=slot.updated_at;return p;},100);
  const tied=runs(105);
  tied[39].created_at=tied[38].created_at;
  assert.deepEqual(await H.readRuns(async url=>page(tied,url),path,code),tied);
  const s=setup();
  s.event.inputs.action='publish';
  s.event.inputs.previous='bundled';
  s.dispatch.name=s.dispatch.display_title='m3-ui:v1:publish:900:'+slot.updated_at;
  const earlier=runs(104);
  const old=earlier.at(-1);
  s.hook=url=>url.startsWith('/actions/workflows/manager3-ui-route.yml/')?
    page([s.dispatch,...earlier],url):undefined;
  await s.authorize();
  // A much older dispatch that is still running or was touched during this
  // lease remains visible to the original gate, even on the last page.
  old.status='in_progress';
  await assert.rejects(s.authorize(),{code:'manager3_route_count'});
  old.status='completed';
  old.updated_at=s.dispatch.created_at;
  await assert.rejects(s.authorize(),{code:'manager3_route_count'});
};

// A completed APP and 98 earlier UI commands already occupy 99 entries.
// A duplicate of the new title in the oldest group must stop the terminal.
module.exports.closers=function(own,url,duplicate=false) {
  const rows=Array.from({length:99},(_,i)=>({...own,id:19000+i,
    created_at:R.iso(()=>Date.parse(own.created_at)-(i+1)*10000),
    status:'completed',conclusion:'success',display_title:'m3-return:v1:'+(9000+i)+':1'}));
  rows.at(-1).display_title=duplicate?own.display_title:'deploy-proof:v1:99:1';
  return page([own,...rows],url);
};
