'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const {BASE,BRANCH,allowedLog,proveForward,requirePreviewFailure,requireReadback,requireDeployment} =
  require('../tools/partial_install_1991_forward');
const {installationSteps} = require('../tools/partial_install_1662_forward');

test('only two attempt-one log IDs are readable and no earlier pull can continue PR1991', async () => {
  assert.equal(BASE,'6aaeb068045b6135ffc21f53e92fa115b6939172');
  assert.equal(BRANCH,'fix/pr1991-checked-forward-20261212');
  for (const id of [150654033366,150656487625]) {
    assert.equal(allowedLog(id),true);
    for (const other of [String(id),id-1,id+1,null,undefined]) assert.equal(allowedLog(other),false);
  }
  for (const pr of [1991,0,1990,1991.5,'1992',null]) {
    await assert.rejects(proveForward({pr}),/invalid successor number/);
  }
});

test('one preview refusal after checkout is the only permitted installer failure', () => {
  const exit = '##[error]Process completed with exit code 1.';
  const success = key => '  ' + key + '_OUTCOME: success';
  const lines = ['production_sha=' + BASE,'MANAGER3_OWNER_PREVIEW=unconfirmed',exit,
    ...['PROVENANCE','PLAN','RELEASE'].map(success),'  RELEASE_KIND: installed',
    ...['KEY','BUNDLE','SYNC','MIGRATION','MAX_WEBHOOK','METRIKA_CRON'].map(success),
    '  INSTALLED_OUTCOME: failure',exit];
  assert.doesNotThrow(() => requirePreviewFailure(lines));
  for (let i=0;i<lines.length;i++) {
    assert.throws(() => requirePreviewFailure(lines.filter((_,index) => index !== i)));
    assert.throws(() => requirePreviewFailure([...lines,lines[i]]));
  }
  for (const [from,to] of [[BASE,'0'.repeat(40)],['unconfirmed','confirmed'],
    ['MIGRATION_OUTCOME: success','MIGRATION_OUTCOME: failure'],['INSTALLED_OUTCOME: failure','INSTALLED_OUTCOME: success'],
    ['RELEASE_KIND: installed','RELEASE_KIND: application_unchanged']]) {
    assert.throws(() => requirePreviewFailure(lines.map(line => line.replace(from,to))));
  }
  assert.throws(() => requirePreviewFailure([...lines].reverse()));
});

test('readback requires one exact boolean receipt with no ACL or completion marker', () => {
  const checks = {functions:true,source:true,canonical_dir:true,directory_writable:true,
    acl_present:false,marker_present:false,unique:true,case_match:false,case_only_difference:true,
    active_admin:true,project_member:true,allowed:false};
  const receipt = value => 'M3_READBACK ' + JSON.stringify({stage:'done',checks:value});
  const valid = receipt(checks);
  assert.doesNotThrow(() => requireReadback([valid]));
  for (const lines of [[],[valid,valid],[valid,'##[error]failure'],[valid.replace('done','pending')],
    [receipt({...checks,extra:true})],[receipt({...checks,allowed:'false'})]]) {
    assert.throws(() => requireReadback(lines));
  }
  for (const key of Object.keys(checks)) {
    assert.throws(() => requireReadback([receipt({...checks,[key]:!checks[key]})]));
  }
});

test('successful setup and masked profile failure never substitute for a completed verification', () => {
  const step = (name,number,conclusion='success') => ({name,number,status:'completed',conclusion});
  const source = (name,id,actions,post) => ({name,id,conclusion:'success',steps:[
    step('Set up job',1),step('Checkout exact verification SHA',2),step('Setup PHP',3),
    ...actions.map((action,i) => step(action,i+4)),step('Post Checkout exact verification SHA',post),
    step('Complete job',post+1)]});
  const lane = ['Run every required group in this lane'];
  const records = [
    source('verify-syntax',150652413350,['PHP syntax check','Select bounded production verification profile'],10),
    source('verify-inventory',150652794474,['Run assigned architecture checks'],8),
    source('verify / application',150652794521,lane,8),source('verify / diagnostics',150652794516,lane,8),
    {name:'deploy',id:150654033366,conclusion:'failure',steps:installationSteps.map(([name],i) =>
      step(name,i<14 ? i+1 : i+14,name==='Fail failed installation' ? 'failure' : 'success'))},
    {name:'verify',id:150654991397,conclusion:'skipped',steps:[]}
  ];
  assert.doesNotThrow(() => requireDeployment(records));
  for (const alter of [r => r.pop(),r => r.push(r[0]),r => r[0].steps.pop(),r => r[1].id++,
    r => r[2].steps[0].status='in_progress',r => r[3].conclusion='skipped',
    r => r[4].steps[9].conclusion='skipped',r => r[4].steps[12].conclusion='failure',
    r => r[4].steps[13].conclusion='success',r => r[4].steps[14].number++,
    r => r[5].steps.push(step('unexpected',1))]) {
    const changed = structuredClone(records);
    alter(changed);
    assert.throws(() => requireDeployment(changed));
  }
});

test('only a direct head and a two-parent merge of the same tree can install', () => {
  const {requireTrees}=require('../tools/partial_install_1991_forward');
  const opts={head:'1'.repeat(40),source:'2'.repeat(40),phase:'installation'};
  const tree={sha:'3'.repeat(40)};
  const head={sha:opts.head,tree,parents:[{sha:BASE}]};
  const merge={sha:opts.source,tree,parents:[{sha:BASE},{sha:opts.head}]};
  requireTrees(head,null,{...opts,phase:'before_handoff'});
  requireTrees(head,merge,opts);
  assert.throws(()=>requireTrees({...head,parents:[]},merge,opts),/one reviewed commit/);
  for(const changed of [null, {...merge,tree:{sha:'4'.repeat(40)}}, {...merge,parents:head.parents},
    {...merge,parents:merge.parents.slice().reverse()}]) {
    assert.throws(()=>requireTrees(head,changed,opts),/merged tree/);
  }
});
