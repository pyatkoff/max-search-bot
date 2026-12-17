'use strict';
// Post-return verification only. Use immutable copies to simulate the
// native byte stream, never the network, credentials or a running release.
const assert=require('node:assert/strict');
const fs=require('node:fs');
const R=require('../tools/deployment_release'),M=require('../tools/manager3_returned_2100');
const {rows}=require('./manager3_2102_snapshot.json');
const commit='c484649c696ce833b0be6309d373bfd6592ce2d6',tip='0924a98703cc542dc36e358441b3724a7a3c858f';
const bytes=path=>fs.readFileSync('../archive/'+path);
const pathOf=r=>'manager3-receipts/'+r.run.id+'/'+r.meta.id+'.zip';
const prior=R.archiveJson(bytes('manager3-receipts/49909874713/17048254715.zip'),'manager3-result.json');
const item=(path,buf)=>({type:'file',path,encoding:'base64',sha:R.gitBlob(buf),size:buf.length,content:buf.toString('base64')});
const record=fs.readFileSync('../installation/deploy_status.json');
const list=(key,array)=>({total_count:array.length,[key]:array});
const week=7*86400000;
async function main(){
  const time=Date.now;
  let cases=0;
  try {
    async function test(state,mutate,index,expectedCode){
      const live=[],copies=[];
      let heads=0;
      const date=Date.parse(rows[2].run.updated_at)+week;
      Date.now=()=>date;
      const api=async(method,url)=>{
        assert.equal(method,'GET');
        assert(url.startsWith(R.API_ROOT+'/'));
        const key=url.slice(R.API_ROOT.length);
        if(key==='/contents/deploy_status.json?ref='+commit)return item('deploy_status.json',record);
        if(key==='/git/ref/heads/manager3-receipts'){
          heads++;
          const sha=mutate==='changedTip'&&heads===index?'a'.repeat(40):tip;
          return {ref:'refs/heads/manager3-receipts',object:{type:'commit',sha}};
        }
        for(const [i,row] of rows.entries()){
          const prefix='/actions/runs/'+row.run.id;
          const fault=i===index?mutate:null;
          if(key===prefix)return R.clone(row.run);
          if(key===prefix+'/attempts/1/jobs?per_page=100')return list('jobs',R.clone(row.jobs));
          if(key===prefix+'/artifacts?per_page=100'){
            const meta=R.clone(row.meta);
            if(fault==='digest')meta.digest='sha256:'+'1'.repeat(64);
            if(fault==='branch')meta.workflow_run.head_branch='test-only-branch';
            if(fault==='early')Date.now=()=>Date.parse(row.run.updated_at)+week-1;
            if(state[i]===2)return list('artifacts',[]);
            meta.expired=state[i]===1;
            return list('artifacts',[meta]);
          }
          if(key==='/contents/'+pathOf(row)+'?ref='+tip){
            copies.push(i);
            const buf=bytes(pathOf(row));
            if(fault==='badCopy')buf[0]^=1;
            return item(pathOf(row),buf);
          }
        }
        assert.fail('Unexpected GET');
      };
      api.artifact=async meta=>{
        const i=rows.findIndex(r=>r.meta.id===meta.id);
        live.push(i);
        if(mutate==='transport'&&i===index)throw new R.Refusal('api_http_404');
        return bytes(pathOf(rows[i]));
      };
      const run=()=>M.evidence(api,prior,{commit});
      if(expectedCode)await assert.rejects(run,{code:expectedCode},mutate+' '+index);
      else {
        const proof=await run();
        assert.equal(proof.receipt.target,prior.receipt.target);
        assert.equal(proof.receipt.previous_profile,'conditional');
        assert.deepEqual(copies,[0,1,2]);
        assert.equal(heads,7);
        assert.deepEqual(live,[0,1,2].filter(i=>state[i]===0));
      }
      cases++;
    }
    for(let n=0;n<27;n++)await test([n%3,Math.floor(n/3)%3,Math.floor(n/9)]);
    console.log('PASS 27 combinations of live, expired and absent artifacts on #2104');
    const fail='manager3_2100_unconfirmed';
    for(let i=0;i<3;i++){
      for(const value of [1,2]){
        const state=[0,0,0];state[i]=value;
        await test(state,'early',i,fail);
      }
      await test([1,1,1],'digest',i,fail);
      await test([1,1,1],'branch',i,fail);
      await test([0,0,0],'transport',i,'api_http_404');
      for(const state of [[0,0,0],[2,2,2]])await test(state,'badCopy',i,'artifact_digest_mismatch');
    }
    for(let step=2;step<=7;step++)
      await test([0,1,2],'changedTip',step,'manager3_archive_changed');
    console.log('PASS '+(cases-27)+' invalid cases including early loss, wrong branch or digest, changed tip and live read failure');
  } finally {Date.now=time;}
}
main().catch(e=>{console.error(e);process.exitCode=1;});
