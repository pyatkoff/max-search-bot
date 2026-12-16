'use strict';

// A compatible APP has replaced the installation terminal. Follow a synthetic
// v2 UI receipt through its historical deployment, including expired Actions
// storage. Never use real grants, production runs or external URLs here.
const assert = require('node:assert/strict');
const R = require('../tools/deployment_release');
const C = require('../tools/release_slot_close');
const ops = require('../tools/manager3_operation_state');
const {verify} = require('../tools/manager3_ui_verify');
const {fixture} = require('./run_deployment_release_regression');
const list = (key,rows) => ({total_count:rows.length,[key]:rows});

async function across(original,{run,jobs,proof,meta,zip}) {
  const {base,action,slot,pr,source,version,previous} = proof.publisher;
  const installed = 'e'.repeat(40), prior = '3'.repeat(40), commit = '4'.repeat(40);
  const pins = {run:run.id,action,slot,pr,base,source,version,previous,installed};
  const time = seconds => R.iso(()=>Date.parse(run.updated_at)+seconds*1000);
  const next = fixture(installed,undefined,slot.owner_id);
  next.pr.number = 56;
  next.pr.body = next.pr.body.replace(next.comment.updated_at,time(100));
  Object.assign(next.comment,{body:'PR56: выпуск занят',updated_at:time(100)});
  const prepared = await C.closeRelease({...next.options(),prepare:true});
  next.bindTerminal(prepared.record_digest);
  await C.closeRelease(next.options());
  next.complete();
  const comment = {...next.comment,updated_at:time(150)};
  const before = R.wire(comment);
  const archive = ops.copyPath({run:run.id,artifact:meta.id,digest:meta.digest});
  const interval = '/actions/workflows/manager3-ui-route.yml/runs?created='+
    encodeURIComponent('>='+slot.grant_at)+'&per_page=100';
  const later = {...run,id:run.id+1,head_sha:installed,created_at:time(201),updated_at:time(221),
    display_title:'m3-ui:v2:publish:'+slot.comment_id+':'+time(200)};
  const extra = {...later,event:'push',display_title:'unverified observation',head_branch:'ops/other'};
  const expired = {...meta,expired:true};
  const {merge,...projection} = proof.pin;
  const checks = [
    ['exact'],
    ['missing original APP','manager3_original_installation'],
    ['diverged history','unpublished_diagnostics_proof'],
    ['missing archived copy','manager3_archive_missing'],
    ['different bytes','artifact_digest_mismatch'],
    ['copy moved','manager3_archive_changed'],
    ['read-only label','manager3_intervening_request'],
    ['later operation during HTTPS','manager3_intervening_request'],
    ['failed producer with archived proof','producer_not_successful']
  ];
  for (const [mode,code] of checks) {
    let copies=0,refs=0,scans=0,reads=0;
    const api = async(method,url,...args)=>{
      assert.equal(method,'GET');
      const p = url.slice(R.API_ROOT.length);
      if (p==='/issues/comments/'+slot.comment_id) return comment;
      if (p==='/actions/runs/'+run.id)
        return mode==='failed producer with archived proof' ? {...run,conclusion:'failure'} : run;
      if (p==='/actions/workflows/manager3-ui-route.yml/runs?head_sha='+base+'&event=workflow_dispatch&per_page=40')
        return list('workflow_runs',[run]);
      if (p===interval) {
        scans++;
        const rows = [run];
        if (mode==='read-only label') rows.push(extra);
        if (mode==='later operation during HTTPS' && reads===8) rows.push(later);
        return list('workflow_runs',rows);
      }
      if (p==='/actions/runs/'+run.id+'/attempts/1/jobs?per_page=100') return jobs;
      if (p==='/actions/runs/'+run.id+'/artifacts?per_page=100') return list('artifacts',[expired]);
      if (p==='/git/ref/heads/manager3-receipts') {
        refs++;
        const sha = mode==='copy moved' && refs===2 ? '5'.repeat(40) : commit;
        return {ref:'refs/heads/manager3-receipts',object:{type:'commit',sha}};
      }
      if (p==='/contents/'+archive+'?ref='+commit) {
        copies++;
        if (mode==='missing archived copy') return null;
        const data = Buffer.from(zip);
        if (mode==='different bytes') data[0]^=1;
        return {type:'file',path:archive,sha:R.gitBlob(data),size:data.length,
          encoding:'base64',content:data.toString('base64')};
      }
      if (p==='/commits?sha='+next.head+'&path='+R.RECORD_PATH+'&until='+encodeURIComponent(run.created_at)+'&per_page=1')
        return mode==='missing original APP'?[]:[{sha:prior}];
      if (p==='/contents/'+R.RECORD_PATH+'?ref='+prior)
        return original.api('GET',R.API_ROOT+'/contents/'+R.RECORD_PATH+'?ref='+original.head);
      if (p==='/compare/'+prior+'...'+next.head+'?per_page=1')
        return {status:mode==='diverged history'?'diverged':'ahead',merge_base_commit:{sha:prior}};
      return next.api(method,url,...args);
    };
    api.artifact = async () => assert.fail('expired ZIP must never be downloaded');
    const web = async url=>{
      reads++;
      const asset = url.searchParams.get('asset'), release = url.searchParams.get('release');
      const prefix = action==='retire' && release===previous ? version : release;
      return new Response(prefix+asset,{headers:{
        'content-type':asset.endsWith('.css')?'text/css':'application/javascript'}});
    };
    const read = () => verify({api,pins,web,observe:()=>projection});
    if (code) {
      await assert.rejects(read,{code},mode);
      if (mode==='failed producer with archived proof') assert.equal(copies,0);
      if (mode==='later operation during HTTPS') assert.deepEqual([scans,reads],[2,8]);
    } else {
      const result = await read();
      assert.deepEqual([copies,refs,scans,reads],[2,4,2,8]);
      assert.equal(result.operation.digest,meta.digest);
      assert.equal(result.installed,installed);
      assert.equal(result.target_at_switch,proof.receipt.target);
      assert.equal(result.app_slot_untouched,true);
      assert.equal(result.current_pointer,'unverified');
      assert.equal(result.perform_actions,false);
    }
    assert.equal(R.wire(comment),before);
  }
  console.log('PASS across APP, expired ZIP',action,checks.length,'cases');
}

async function main() {
  const {setup,f} = await require('./run_manager3_app_admission').admissionFixture();
  const result = await setup().authorize();
  const now = Date.now;
  await require('./manager3_operation_cases')({setup,result,f,archiveTest:async data=>{
    try {
      Date.now = () => Date.parse(data.run.updated_at)+8*86400000;
      await across(f,data);
    } finally { Date.now = now; }
  }});
}
main().catch(error=>{console.error(error);process.exitCode=1;});
