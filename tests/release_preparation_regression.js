'use strict';
const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {parsePackage,gitPackagePlan,prepare}=require('../tools/release_preparation');

module.exports=async function releasePreparationRegression(check=assert.equal){
  const root=fs.mkdtempSync(path.join(os.tmpdir(),'release-preparation-'));
  const git=args=>execFileSync('git',args,{cwd:root,encoding:'utf8',stdio:['ignore','pipe','pipe']});
  const put=(name,value)=>{const file=path.join(root,name);fs.mkdirSync(path.dirname(file),{recursive:true});fs.writeFileSync(file,value);};
  const commit=message=>{git(['add','-A']);git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','commit','-qm',message]);return git(['rev-parse','HEAD']).trim();};
  const repository='pyatkoff/max-search-bot',env={GITHUB_REPOSITORY:repository,GITHUB_TOKEN:'synthetic-fixture'};
  const now=()=>Date.parse('2026-12-08T12:00:00Z');
  try{
    git(['init','-q','-b','main']);
    put('manager/inbox.php','old');put('shared.php','old');const reviewedBase=commit('base');
    git(['checkout','-qb','candidate']);put('manager/inbox.php','reviewed');const reviewedHead=commit('reviewed');
    git(['checkout','-q','main']);put('shared.php','other release');const currentBase=commit('main advances');
    git(['checkout','-q','candidate']);
    const args={git,reviewedBase,reviewedHead,currentBase,currentHead:reviewedHead};
    const stale=gitPackagePlan(args);
    check(stale.action,'refresh_once','one refresh only for an unchanged package after unrelated movement');
    check(stale.previousCiReusable,false,'previous CI cannot certify the new tree');
    check(stale.mergeAuthorized,false,'preparation never authorizes merge');
    git(['-c','user.name=Fixture','-c','user.email=fixture@example.invalid','merge','--no-ff','-qm','integrate current base',currentBase]);
    const currentHead=git(['rev-parse','HEAD']).trim(),current={...args,currentHead};
    const integrated=gitPackagePlan(current);
    check(integrated.action,'reserve_before_final_ci','integrated exact package gets one bounded preparation marker');
    check(integrated.packageDigest,stale.packageDigest,'complete raw package digest stable across disjoint main movement');
    check(integrated.unrelatedDriftPaths,0,'no further refresh of already integrated source');
    // A new plan must read Git again even when all four pins are unchanged.
    for(const [pins,expected] of [[args,stale],[current,integrated],
      [{git,reviewedBase,reviewedHead,currentBase:reviewedBase,currentHead:reviewedHead},null]]){
      const seen=new Set();
      const tracked=()=>gitPackagePlan({...pins,git:argv=>{
        const key=JSON.stringify(argv);
        assert(!seen.has(key),'repeated immutable Git read');
        seen.add(key);
        return git(argv);
      }});
      const first=tracked();
      if(expected)assert.deepEqual(first,expected);
      check(first.packageDigest,integrated.packageDigest,'same package across distinct Git plans');
      const reads=seen.size;
      assert(reads>0);
      seen.clear();
      assert.deepEqual(tracked(),first);
      check(seen.size,reads,'no Git result survives into another plan');
    }
    const pr={number:12,state:'open',draft:false,author_association:'OWNER',base:{ref:'main',sha:currentBase},
      head:{sha:currentHead,repo:{full_name:repository}},body:'approved source'};
    const readPulls=async()=>[pr];let verified=0;
    const guard=async({admission})=>{verified++;assert.deepEqual(admission,{repository,prNumber:12,headSha:currentHead,baseSha:currentBase});return {allowed:true};};
    const input={...current,prNumber:12,env,now,readPulls,guard};
    const plan=await prepare(input);
    check(plan.action,'reserve_before_final_ci','fresh canonical predecessor and priority are required before the marker');
    const marker=JSON.parse(plan.marker.match(/v1 (.+) -->$/)[1]);
    check(marker.head,currentHead,'marker pins the exact integrated head');
    check(marker.base,currentBase,'marker pins the exact current main');
    check(marker.expires_at,'2026-12-08T12:30:00Z','one finite 30 minute window');
    check(plan.planOnly,true,'no network write or publication');
    check(verified,1,'canonical admission read once, not repeated polling');
    const busy=Object.assign(new Error('busy'),{code:'previous_publisher_unclosed'});
    await assert.rejects(prepare({...input,guard:async()=>{throw busy;}}),{code:'previous_publisher_unclosed'});
    check(true,true,'unclosed predecessor produces no prepare or marker permission');
    const blocked=await prepare({...input,guard:async()=>({allowed:false,holder_pr:11})});
    check(blocked.action,'hold_priority','competing active reservation is not displaced');
    check(blocked.marker,null,'no marker on priority refusal');
    const expired={...pr,body:'approved\n<!-- anytour-release-priority:v1 expired -->'};
    const hold=await prepare({...input,readPulls:async()=>[expired],guard:async()=>{throw Error('must not renew');}});
    check(hold.action,'hold_existing_reservation','existing or expired reservation never auto-renews');
    check(hold.marker,null,'no second claim');
    await assert.rejects(prepare({...input,readPulls:async()=>[{...pr,draft:true}]}),{code:'target_changed'});
    await assert.rejects(prepare({...input,readPulls:async()=>[{...pr,head:{...pr.head,sha:reviewedHead}}]}),{code:'target_changed'});
    let reads=0;
    await assert.rejects(prepare({...input,readPulls:async()=>[{...pr,body:++reads===1?pr.body:'concurrent edit'}]}),{code:'pr_body_changed'});
    check(true,true,'draft, stale head and concurrent body edit refuse');
    // A later matching snapshot cannot erase a withdrawal observed in between.
    for(const at of [2,3,4]){
      for(const [patch,code] of [[{draft:true},'target_changed'],[{author_association:'NONE'},'target_changed'],
        [{body:'withdrawn'},'pr_body_changed']]){
        let n=0;
        await assert.rejects(prepare({...input,readPulls:async()=>[++n===at?{...pr,...patch}:pr]}),{code});
        check(n,at,'stop at the first changed preparation snapshot');
      }
    }
    for(const at of [1,2,3,4]){
      const competing={...pr,number:11,body:plan.marker};
      let n=0;
      const held=await prepare({...input,readPulls:async()=>++n===at?[pr,competing]:[pr]});
      check(held.action,'hold_priority','a competing reservation in any snapshot stops preparation');
      check(held.marker,null,'no marker after an observed competing reservation');
      check(n,at,'no further reads after an observed hold');
    }
    let time=now(), snapshots=0;
    const delayed=async()=>{
      if(++snapshots>2)time+=10000;
      return [pr];
    };
    const slow=await prepare({...input,now:()=>time,readPulls:delayed});
    check(slow.marker,plan.marker,'latency of the last two reads never renews the window');
    check(snapshots,4,'unchanged targets retain all four preparation snapshots');
    time=now();snapshots=0;
    await assert.rejects(prepare({...input,now:()=>time,readPulls:async()=>{
      if(++snapshots===4)time+=1800000;
      return [pr];
    }}),{code:'preparation_expired'});
    // Marker timestamps round down to full seconds. Even with frozen or
    // slowing wall time that partial second consumes the original window.
    const timed=(samples,adjust=0)=>{
      let reads=0;
      return prepare({...input,readPulls:async()=>{reads++;return [pr];},
        now:()=>now()+adjust+(samples[reads-2]?.[0]??0),
        clock:()=>samples[reads-2]?.[1]??0});
    };
    for(const [samples,code] of [
      [[[0,0],[2000,2000],[100,2500]],'invalid_clock'],
      [[[0,0],[-1,1],[20,20]],'invalid_clock'],
      [[[0,10],[10,15],[20,14]],'invalid_clock'],
      [[[0,0],[10,NaN],[20,30]],'invalid_clock'],
      [[[0,0],[10,20],[20,1799001]],'preparation_expired'],
      [[[0,0],[10,1799001],[20,1799002]],'preparation_expired']
    ])await assert.rejects(timed(samples,999),{code});
    const edge=await timed([[0,0],[10,20],[20,1799000]],999);
    check(edge.marker,plan.marker,'last millisecond preserves the exact initial marker');
    let guardChecks=0;
    await assert.rejects(prepare({...input,guard:async({checkPreparation})=>{
      guardChecks++;
      checkPreparation([{...pr,body:'withdrawn'}]);
      return {allowed:true};
    }}),{code:'pr_body_changed'});
    check(guardChecks,1,'guard snapshots check the same frozen body');
    put('manager/inbox.php','unreviewed');const changed=commit('source changed');
    assert.throws(()=>gitPackagePlan({...current,currentHead:changed}),{code:'package_bytes_changed'});
    check(true,true,'a changed patch requires fresh review');
    git(['checkout','-q','main']);put('manager/inbox.php','competing edit');const conflicting=commit('overlap');
    assert.throws(()=>gitPackagePlan({...args,currentBase:conflicting}),{code:'base_touches_package'});
    check(true,true,'overlapping main drift refuses even if a merge might succeed');
    for(const bad of ['x',':100644 100644 '+'a'.repeat(40)+' '+'b'.repeat(40)+' R100\0x\0y\0',
      ':120000 100644 '+'a'.repeat(40)+' '+'b'.repeat(40)+' M\0x\0',
      ':100644 100644 '+'a'.repeat(40)+' '+'b'.repeat(40)+' M\0../escape\0'])assert.throws(()=>parsePackage(bad));
    check(true,true,'malformed diffs, renames, symlinks and unsafe paths refuse');
  }finally{fs.rmSync(root,{recursive:true,force:true});}
};
if(require.main===module)module.exports().then(()=>process.stdout.write('Release preparation regression passed\n')).catch(error=>{process.stderr.write(String(error.stack||error)+'\n');process.exitCode=1;});
