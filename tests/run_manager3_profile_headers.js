'use strict';
// Disposable worktree only. All API, terminal and web observations stay in memory.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const {execFileSync}=require('node:child_process');
const R=require('../tools/deployment_release');
const C=require('../tools/release_slot_close');
const {verify}=require('../tools/manager3_ui_verify');
const {fixture}=require('./run_deployment_release_regression');
const {runs,files,publish,stopped,verified,original,observation}=require('./snapshot2087');
const [mode,oldPath,assetDir]=process.argv.slice(2);
const git=(...args)=>execFileSync('git',args,{encoding:'utf8'}).trim();
const installed=git('rev-parse','HEAD');
const prior='98b06a06ce9f1d88752d4c791ef36a7d48704610';
const old=fs.readFileSync(oldPath);
assert.equal(R.gitBlob(old),'6ac9e229f26dcda3827f050225b44292b47502c8');
const proof=R.archiveJson(original,'manager3-result.json');
const {base,pr,slot,source,version,action,previous}=proof.publisher;
const pins={base,pr,slot,source,version,action,previous,installed,run:runs[0].id};
assert.equal(pr,2087);
assert.equal(previous,'bundled');
assert.equal(source,'6a66a4c2cb1b54d37cb259e719966fbc2c296d63');
assert.equal(slot.comment_id,6930365076);
const list=(key,rows)=>({total_count:rows.length,[key]:rows});
const stamp='2026-12-17T02:05:00Z';
const commentPath=R.API_ROOT+'/issues/comments/'+slot.comment_id;

async function syntheticApp() {
  const f=fixture(installed,undefined,slot.owner_id);
  f.pr.number=56;
  f.comment.body='PR56: выпуск занят';
  f.pr.body=f.pr.body.replace('"comment_id":900','"comment_id":'+slot.comment_id)
    .replace(f.comment.updated_at,stamp);
  Object.assign(f.comment,{id:slot.comment_id,updated_at:stamp});
  f.hook=({method,path,body})=>{
    if(path!==commentPath)return;
    if(method==='PATCH')f.comment={...f.comment,body:body.body};
    return f.comment;
  };
  const result=await C.closeRelease({...f.options(),prepare:true});
  f.bindTerminal(result.record_digest);
  await C.closeRelease(f.options());
  f.complete();
  assert.equal(f.record.repository_release.closure.binding.comment_id,slot.comment_id);
  f.comment={...f.comment,updated_at:'2026-12-17T02:10:00Z'};
  return f;
}

async function main() {
  const f=await syntheticApp();
  const terminal=R.clone(f.comment);
  const root='/actions/runs/';
  const route='/actions/workflows/manager3-ui-route.yml/runs?';
  const values=[publish,stopped,verified];
  async function exercise(change,expected,expectedReads) {
    let intervals=0,reads=0,slotReads=0;
    const seen=new Set();
    const api=async(method,url,...args)=>{
      assert.equal(method,'GET');
      assert.ok(url.startsWith(R.API_ROOT+'/'));
      const p=url.slice(R.API_ROOT.length);
      if(url===commentPath) {
        slotReads++;
        return terminal;
      }
      if(p===route+'head_sha='+base+'&event=workflow_dispatch&per_page=100')
        return list('workflow_runs',[runs[0]]);
      if(p===route+'created='+encodeURIComponent('>='+slot.grant_at)+'&per_page=100') {
        intervals++;
        return list('workflow_runs',runs);
      }
      for(const [i,run] of runs.entries()) {
        if(p===root+run.id)return run;
        if(p===root+run.id+'/attempts/1/jobs?per_page=100')return list('jobs',values[i]);
        if(p===root+run.id+'/artifacts?per_page=100')return list('artifacts',files[i]);
      }
      if(p==='/commits?sha='+f.head+'&path=deploy_status.json&until='+
          encodeURIComponent(runs[0].created_at)+'&per_page=1') return [{sha:prior}];
      if(p==='/contents/deploy_status.json?ref='+prior)
        return {type:'file',path:R.RECORD_PATH,encoding:'base64',sha:R.gitBlob(old),
          size:old.length,content:old.toString('base64')};
      if(p==='/compare/'+prior+'...'+f.head+'?per_page=1')
        return {status:'ahead',merge_base_commit:{sha:prior}};
      return f.api(method,url,...args);
    };
    api.artifact=async meta=>{
      if(meta.id===17048254715)return original;
      if(meta.id===17057707074)return observation;
      return f.api.artifact(meta);
    };
    const web=async(url,opts)=>{
      assert.equal(opts.credentials,'omit');
      assert.equal(opts.cache,'no-store');
      const name=url.searchParams.get('asset'),release=url.searchParams.get('release');
      assert.ok([version,'bundled'].includes(release));
      assert.ok(Object.hasOwn(proof.pin.assets,name));
      assert.equal(url.searchParams.get('sha'),release==='bundled'?proof.pin.bundled[name]:null);
      const dir=release==='bundled'?'bundled':'active';
      const file=dir+'/'+name;
      reads++;
      seen.add(file);
      const body=change==='old-url'&&file==='bundled/reader.js'?'changed':fs.readFileSync(assetDir+'/'+file);
      const headers=new Headers({'content-type':name.endsWith('.css')?'text/css':'application/javascript'});
      let value='conditional';
      if(change==='full' || (change==='one' && file==='active/reader.js') ||
          (change==='previous' && file==='bundled/reader.css')) value='full';
      if(change!=='missing' || file!=='active/manager3.js')headers.set('x-manager3-profile',value);
      if(change==='both')headers.append('x-manager3-profile','full');
      return new Response(body,{headers});
    };
    const result=verify({api,web,pins});
    if(expected) {
      await assert.rejects(result,err=>{
        if(err.code!==expected.code)console.log('Unexpected refusal',change,err.code);
        return err.code===expected.code;
      },change);
      console.log('PASS',change,expected.code,reads);
    }
    else {
      const out=await result;
      assert.equal(out.installed,installed);
      assert.equal(out.target_at_switch,version);
      assert.equal(out.operation.artifact,17048254715);
      assert.equal(out.closer.artifact,17057707074);
      assert.equal(out.perform_actions,false);
      assert.equal(out.app_slot_untouched,true);
      assert.equal(out.https_resources,8);
      assert.equal(intervals,3);
      assert.equal(slotReads,2);
      assert.equal(seen.size,8);
    }
    assert.deepEqual(f.comment,terminal);
    if(expectedReads!==undefined)assert.equal(reads,expectedReads,change);
  }
  if(mode==='baseline') {
    await exercise('full',null,8);
    console.log('REPRODUCED wrong full profile on all eight v3 and bundled URLs accepted');
    return;
  }
  assert.equal(mode,'strict');
  await exercise('conditional',null,8);
  for(const name of ['full','one','previous','missing','both'])
    await exercise(name,{code:'manager3_web_profile'});
  await exercise('old-url',{code:'manager3_web_mismatch'},8);
  console.log('PASS correct profile 8/8, five header refusals and old URL byte refusal');
}
main().catch(err=>{console.error(err.code || err.name,err.stack.split('\n').filter(l=>l.includes(' at ')).slice(0,6));process.exitCode=1;});
