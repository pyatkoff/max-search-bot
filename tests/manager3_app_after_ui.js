'use strict';

// Follow one independent UI operation through both APP admission checks.
// The workflow_run report cannot certify a switch or reverse its native proof.
const assert=require('node:assert/strict');
const R=require('../tools/deployment_release');
const {runGuard}=require('../tools/release_priority');
const list=(key,items)=>({total_count:items.length,[key]:items});

module.exports=async function nextApp({setup,run,jobs,meta,zip,terminal}) {
  const base=run.head_sha;
  const report={id:9876,event:'workflow_run',path:R.CLOSER,head_sha:base,status:'completed',
    display_title:'m3-return:v1:'+run.id+':1',conclusion:'failure'};
  for(const acquired of [false,true]){
    const state=setup();
    const now=Date.parse(run.updated_at)+3000;
    const admission={repository:R.REPOSITORY,baseSha:base,prNumber:2080,headSha:'e'.repeat(40)};
    const publisher={owner_id:state.comment.user.id,comment_id:state.comment.id,
      updated_at:R.iso(()=>now-1000)};
    const marker={...publisher,head_sha:admission.headSha};
    Object.assign(state.pr,{number:admission.prNumber,
      body:acquired?'<!-- release-slot-close:v1 '+JSON.stringify(marker)+' -->':''});
    state.pr.head.sha=admission.headSha;
    if(acquired){
      admission.publisher=publisher;
      state.comment.body='PR'+admission.prNumber+': выпуск занят';
      state.comment.updated_at=publisher.updated_at;
    }else state.comment.body=terminal;
    const saved=R.clone(state.comment);
    let fault,downloads=0,legacyReads=0;
    const prefix='/actions/runs/'+run.id;
    state.hook=path=>{
      if(path==='/pulls/'+admission.prNumber)return state.pr;
      if(path==='/actions/runs?head_sha='+base+'&event=workflow_dispatch&per_page=40'){
        const parent=R.clone(run);
        if(fault==='clean'||fault==='unknown')parent.conclusion='failure';
        if(fault==='overlap')parent.updated_at=publisher.updated_at;
        if(fault==='legacy')parent.display_title='m3-ui:v1:publish:'+publisher.comment_id+':'+savedStamp;
        return list('workflow_runs',[parent]);
      }
      if(path.startsWith('/actions/workflows/modeled-conversion-value-export.yml/runs?head_sha='+base+'&event=workflow_run')){
        legacyReads++;
        return list('workflow_runs',[report]);
      }
      if(path===prefix+'/attempts/1/jobs?per_page=100'){
        const rows=R.clone(jobs.jobs);
        if(fault==='missing job')rows.pop();
        if(fault==='missing seal')rows[1].steps.pop();
        if(fault==='clean'){
          rows[0].conclusion='failure';
          rows[1].conclusion='skipped';
          rows[1].steps=[];
        }
        if(fault==='unknown')rows[1].conclusion='failure';
        return list('jobs',rows);
      }
      if(path===prefix+'/artifacts?per_page=100')return list('artifacts',fault==='missing zip'?[]:[meta]);
    };
    const savedStamp=run.display_title.split(':').slice(4).join(':');
    const fetchImpl=(url,options)=>{
      assert.equal(options.method||'GET','GET');
      if(url==='https://api.github.com'+R.API_ROOT+'/actions/artifacts/'+meta.id+'/zip'){
        assert.equal(options.redirect,'manual');
        downloads++;
        return new Response(fault==='damaged zip'?zip.subarray(1):zip);
      }
      return state.fetchImpl(url,options);
    };
    const next=()=>runGuard({env:state.env,fetchImpl,admission,now});
    assert.equal((await next()).allowed,true);
    assert.equal(downloads,1);
    for(const [reason,code] of [
      ['missing job','manager3_route_job'],['missing seal','manager3_operation_terminal'],
      ['missing zip','manager3_archive_missing'],['damaged zip','artifact_digest_mismatch'],
      ['unknown','manager3_write_unknown'],
      ...(acquired?[['overlap','manager3_operation_overlap']]:[])
    ]){
      fault=reason;
      await assert.rejects(next(),{code},reason);
    }
    fault='clean';
    assert.equal((await next()).allowed,true);
    assert.equal(legacyReads,0);
    // Control: the same failed report really does block a legacy handoff.
    fault='legacy';
    await assert.rejects(next(),{code:'interface_return_unconfirmed'});
    assert.equal(legacyReads,1);
    assert.deepEqual(state.comment,saved);
    console.log('PASS next APP',acquired?'bound':'free','v2, clean refusal, lost evidence and legacy report');
  }
};

if(require.main===module) (async()=>{
  const {setup,f}=await require('./run_manager3_app_admission').admissionFixture();
  const result=await setup().authorize();
  await require('./manager3_operation_cases')({setup,result,f,onlyApp:true});
})().catch(error=>{console.error(error);process.exitCode=1;});
