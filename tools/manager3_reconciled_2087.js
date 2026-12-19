'use strict';
// An original publication with a failed ZIP read is neither a success nor
// a no-write. Authenticate this one committed rotation by a second, locked
// native observation. No other dispatch, re-run or intervening UI is valid.
const R=require('./deployment_release');
const A=require('./manager3_app_admission');
const H=require('./manager3_app_history');
const O=require('./manager3_operation_state');
const check=value=>R.requireValue(value,'manager3_2087_unconfirmed');
const base='5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4';
const installed='abc98af98862e4b0e3537d634cb6e9eb1555c61f0e620ffb21fc328ff9713842';
const grant='2026-12-16T21:30:59Z';
const publication=49909874713, stopped=49921350445, observer=49925835284;
const original=Object.freeze({run:publication,prepare:153819861170,publish:153821323130,
  artifact:17048254715,digest:'sha256:b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe'});
const observation=Object.freeze({run:observer,job:153876294398,artifact:17057707074,
  digest:'sha256:5f2634dfe696403f81ba21d33e59274592a9a5e28d061b364eb997ccf70bcbba'});
const expected=[
  {id:publication,head:base,branch:'main',event:'workflow_dispatch',conclusion:'failure',
    created:'2026-12-16T21:31:26Z',ended:'2026-12-16T21:34:41Z',
    jobs:'fa573adfb03662aac582c0af99581555f0906c4af7a879beef74df2f1fff36e0'},
  {id:stopped,head:'a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa',branch:'ops/inspect-pr2087-20261216',
    event:'push',conclusion:'failure',created:'2026-12-16T22:30:14Z',ended:'2026-12-16T22:31:04Z',
    jobs:'95205777f2947a3a9067926efe4bb0ca385c61d08c0ed64c155325ed505eede5'},
  {id:observer,head:'c54e4745824c8aff29ed286528836d83afedca58',branch:'ops/trace-pr2087-20261216',
    event:'push',conclusion:'success',created:'2026-12-16T22:54:38Z',ended:'2026-12-16T22:55:09Z',
    jobs:'061e0e1b6ee8c7bdcb351010cfe0afb17f3c20d8f1495f041ff711fa9d8fdd0c'}
];
function native(run,spec) {
  R.runIdentity(run,{...spec,attempt:1,workflow:A.ROUTE});
  check(run.id===spec.id && run.workflow_id===454798596 && A.repository(run.repository)
    && A.repository(run.head_repository) && run.actor?.id===A.OWNER && run.triggering_actor?.id===A.OWNER
    && run.created_at===spec.created && run.updated_at===spec.ended);
  if (spec.id===publication) check(run.display_title==='m3-ui:v2:publish:6930365076:'+grant);
}
// The three original runs up to the locked observation are immutable.
// Only later, disjoint v2 commands on a successor APP can prove no write.
// Use the same job checks as APP admission and pin the evidence across reads.
async function laterRefusals(api,rows,current,previous=expected[2].ended,head=base) {
  const proofs=[];
  for(const row of rows) check(R.stamp(row.created_at) && R.stamp(row.updated_at));
  for(const row of rows.sort((a,b)=>a.created_at.localeCompare(b.created_at))) {
    const title=/^m3-ui:v2:(?:publish|restore|retire):6930365076:(.+)$/.exec(row.display_title);
    check(title && R.stamp(title[1]) && title[1]>previous && title[1]<=row.created_at &&
      row.created_at<=row.updated_at && row.head_sha!==base && row.workflow_id===454798596 &&
      (row.name==='Manager3 independent interface v2' || row.name===row.display_title) &&
      R.sha(current) && row.status==='completed' && row.conclusion==='failure');
    H.origin(row,{grant_at:title[1]});
    const root=R.API_ROOT+'/actions/runs/'+row.id;
    const files=root+'/artifacts?per_page=100';
    let jobs,empty=false;
    const inspect=async(method,path)=>{
      check(method==='GET' && (path===files || path===root+'/attempts/1/jobs?per_page=100'));
      const data=await api(method,path);
      if(path===files) {
        check(R.boundedList(data,'artifacts','manager3_2087_inventory').length===0);
        empty=true;
      } else jobs=data.jobs;
      return data;
    };
    check((await O.withoutCleanRefusals(inspect,[row],6930365076)).length===0);
    if(!empty) await inspect('GET',files);
    await R.requireAncestry(api,head,row.head_sha);
    head=row.head_sha;
    const history=jobs.map(({id,name,conclusion,steps})=>({id,name,conclusion,steps})).sort((a,b)=>a.id-b.id);
    proofs.push([row.id,row.head_sha,row.display_title,row.created_at,row.updated_at,history]);
    previous=row.updated_at;
  }
  if(rows.length) await R.requireAncestry(api,head,current);
  return R.digest(proofs);
}

async function inventory(api,parent,current,prior,afterReturn=false) {
  native(parent,expected[0]);
  const list=async query=>R.boundedList(await api('GET',R.API_ROOT+
    '/actions/workflows/manager3-ui-route.yml/runs?'+query+'&per_page=100'),'workflow_runs','manager3_2087_inventory');
  const same=await list('head_sha='+base+'&event=workflow_dispatch');
  check(same.length===1);
  native(same[0],expected[0]);
  const interval=await list('created='+encodeURIComponent('>='+grant));
  for(const spec of expected) native(interval.find(r=>r.id===spec.id),spec);
  const later=interval.filter(row=>!expected.some(spec=>spec.id===row.id));
  // A verified round trip has its own time and ancestry boundary. All
  // other UI runs must still prove a disjoint refusal without a write.
  const tail=afterReturn ? await require('./manager3_returned_2100').boundary(api,later,current) : {later};
  const digest=await laterRefusals(api,tail.later,current,tail.previous,tail.head);
  check(prior===undefined || prior===digest);
  return digest;
}

// Before expiry the exact native ZIP is mandatory. Early disappearance,
// a changed row or a failed download never selects a repository copy.
async function archive(api,run,rows,ref,name,member,copy) {
  const [meta]=rows;
  check(rows.length<=1 && (!meta || (meta.id===ref.artifact && meta.digest===ref.digest &&
    meta.name===name && meta.workflow_run?.id===run.id && meta.workflow_run.head_sha===run.head_sha &&
    meta.workflow_run.head_branch===run.head_branch && typeof meta.expired==='boolean')));
  if(meta && !meta.expired) return R.artifactJson(api,meta,member,run,name,{branch:run.head_branch});
  check(Date.now()>=Date.parse(run.updated_at)+7*86400000);
  return R.archiveJson(await copy(ref),member);
}
async function evidence(api,parent) {
  native(parent,expected[0]);
  const get=path=>api('GET',R.API_ROOT+path);
  // Bind both expired receipts to one immutable archive snapshot. A native
  // result never needs this branch. readCopy rechecks the head on both sides.
  let tip;
  const copy=async ref=>{
    if(tip===undefined){
      const head=await get('/git/ref/heads/manager3-receipts');
      check(head.ref==='refs/heads/manager3-receipts' && head.object?.type==='commit' && R.sha(head.object.sha));
      tip=head.object.sha;
    }
    return O.readCopy(api,ref,tip);
  };
  let proof,reading;
  for(const spec of expected) {
    const path='/actions/runs/'+spec.id;
    const run=await get(path);
    native(run,spec);
    const jobs=R.boundedList(await get(path+'/attempts/1/jobs?per_page=100'),'jobs','manager3_2087_jobs');
    // Bind both skipped writers, original admission, switch, upload, failed
    // readback, and all inspection steps including their exact timestamps.
    const history=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
      ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
    check(R.digest(history)===spec.jobs);
    const files=R.boundedList(await get(path+'/artifacts?per_page=100'),'artifacts','manager3_2087_files');
    if(spec.id===stopped) check(files.length===0);
    if(spec.id===publication) proof=await archive(api,run,files,original,
      'manager3-confirmed-'+publication,'manager3-result.json',copy);
    if(spec.id===observer) reading=await archive(api,run,files,observation,
      'manager3-observation-'+publication+'-'+observer,'manager3-read.json',copy);
  }
  check(R.digest(proof)==='1b3f5e0c4140c565acaa6abc9a2f4b885f55c9a4d22582ee5b8088004abaef4a' &&
    R.digest(reading)==='8026a981d6345e06646062a755b6a9470c02fae6329718b932a85b8f683ca380');
  check(proof.https==='verified' && proof.resources===8 && proof.verified_at==='2026-12-16T21:34:36Z' &&
    reading.installed===base && reading.sequence===12 && reading.phase==='observed' &&
    reading.active===proof.receipt.target && reading.previous==='bundled' && reading.php_assets===8 &&
    reading.confirmed_run===String(publication) && reading.pending===false && reading.perform_actions===false &&
    reading.writer_sha256===proof.receipt.writer_sha256 && reading.intents.at(-1)===proof.receipt.intent_sha256 &&
    R.same(reading.served,proof.receipt.served) && R.same(reading.retained,proof.receipt.retained));
  return {proof,ref:original};
}
function confirm(result,parent,input,location) {
  native(parent,expected[0]);
  const p=result.proof.publisher;
  check(R.same(result.ref,original) && location.record_digest===installed && R.digest(location.record)===installed &&
    p.record_sha256===installed && p.slot.grant_at===grant && p.pr===2087 && p.base===base &&
    p.run_id===String(publication) && p.action==='publish' && p.previous==='bundled' &&
    R.same(input,Object.fromEntries(['action','base','source','version','slot','previous','pr'].map(k=>[k,p[k]]))));
  H.confirm(result,parent,{record:location.record,publisher:p},'publish');
  return observation;
}
// This specific v3 publication and its bundled predecessor both use the
// conditional reader. Their byte hashes alone cannot attest the read profile.
function conditionalResponses(web) {
  return async (url,options)=>{
    const response=await web(url,options);
    R.requireValue(response.headers.get('x-manager3-profile')==='conditional','manager3_web_profile');
    return response;
  };
}
module.exports={inventory,evidence,confirm,conditionalResponses};
