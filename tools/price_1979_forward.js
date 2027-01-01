'use strict';
// Read-only admission source, separate from the installed APP and its Manager3 contract.
// A rejected checkout never becomes a successful release or an installation receipt.
const R = require('./deployment_release');
const F = require('./partial_install_1662_forward');
const {createHash} = require('node:crypto');
const check = R.requireValue;
const BASE = '31f34c0aaa5ae2af721e3f2be20b6566c818b716';
const HEAD = 'f6072365c64e98c83d16ce30cb299810c6483e5b';
const APP = '062dd3d69ff41eb5542fe20ab0e7abae90cfe376';
const TRIAL = '622b39cf20c5e89a48f8155aa45572c9a7ce2715';
const TREE = 'c6f534ded4beb65b4daa7d6d7279092034d10125';
const INSPECT = 'dee1646ff9c36cd9e5c1ddb4a3b18838f1a4f86b';
const BRANCH = 'ops/inspect-pr1979-20261219';
const OWNER = 226193297;
const DEPLOY = 50434122377;
const READ = 50477759308;
const ZIP = 'sha256:fe99e0515c66fadebcfb81893fa03189570edab612a8d05142f86d82b5afcb3d';
const hash = data => createHash('sha256').update(data).digest('hex');

function target(c) {
  check(c.prNumber===2165 && c.headSha===HEAD && c.baseSha===BASE && !c.manager3 &&
    c.repository===R.REPOSITORY, 'wrong_1979_successor');
}
function baselineBytes(f) {
  check(f.type==='file' && f.path==='deploy_status.json' && f.encoding==='base64' &&
    f.sha==='02703b960c02c62f5024d4ba21a45e167b649f91','changed_2161_snapshot');
  const bytes=Buffer.from(f.content,'base64');
  check(bytes.length===f.size && bytes.toString('base64')===f.content.replace(/\n/g,'') &&
    hash(bytes)==='e4d5488042dce2605187fcd1c5df29b97fddd9d3ecbacd56d80a76e4db225799','changed_2161_bytes');
  return bytes;
}
function observation(o) {
  check(o.installed===APP && o.candidate===BASE && o.tracked_clean===true && o.journal_stable===true &&
    o.pending===false && o.database_queried===false && o.perform_actions===false &&
    o.guard_active_conflict===true && o.guard_contract_rejected===true && o.writer_preserved===true &&
    o.ui_active===true && o.server_active===true &&
    o.writer_sha256==='8f6a1d714da0d39c78cfe758a9861f043ca92054ac99aa9fdb3585358ff0a072' &&
    hash(R.wire(o))==='a06e956d4eac616b233e6725a93b41b3779d13f29c17c327b3fa930dc1627d1a',
    'changed_2166_evidence');
}
async function exactRun(read,id,workflowId,file,branch,sha,conclusion,digest) {
  const run=await read.get('/actions/runs/'+id);
  R.runIdentity(run,{id,attempt:1,head:sha,workflow:R.PREFIX+file,event:'push',branch,conclusion});
  check(run.workflow_id===workflowId && run.actor.id===OWNER && run.triggering_actor.id===OWNER &&
    [run.repository,run.head_repository].every(r=>r.id===1342493152 && r.full_name===R.REPOSITORY),'foreign_1979_run');
  const jobs=await F.jobs(read,id,sha);
  const projection=jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})=>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id);
  check(R.digest(projection)===digest,'changed_1979_steps');
  return run;
}
async function latest(read) {
  for(const [file,id,expected] of [['deploy.yml',DEPLOY,'failure'],['manager3-ui-route.yml',READ,'success']]) {
    const page=await read.get('/actions/workflows/'+file+'/runs?per_page=1');
    const r=page.workflow_runs[0];
    check(r.id===id && r.run_attempt===1 && r.status==='completed' && r.conclusion===expected,'new_1979_operation');
  }
  const p=await read.get('/pulls/2165');
  check(p.mergeable===true && p.mergeable_state==='clean' && p.merge_commit_sha===TRIAL &&
    p.head.sha===HEAD && p.base.sha===BASE && !p.merged && p.state==='open','changed_2165_merge');
}
async function history(api,read,verifyInterfaces) {
  await latest(read);
  const [main,merge,runs,inspection,origin,artifacts,prior]=await Promise.all([
    read.get('/git/commits/'+BASE),read.get('/git/commits/'+TRIAL),F.census(read,BASE),
    exactRun(read,READ,454798596,'manager3-ui-route.yml',BRANCH,INSPECT,'success',
      '38168e3d6f356ac3fc4d64cdb036c8b00ba14ae89e6539028ae91922132b1556'),
    exactRun(read,DEPLOY,340734782,'deploy.yml','main',BASE,'failure',
      '343e19fabefae0fb64ccacbac83f72274610cbc139dffdaa87d4d1b88f71938d'),
    read.get('/actions/runs/'+READ+'/artifacts?per_page=100'),
    read.get('/actions/runs/'+DEPLOY+'/artifacts?per_page=100')
  ]);
  check(main.sha===BASE && R.same(main.parents.map(p=>p.sha),[APP,profile.head]) &&
    merge.sha===TRIAL && R.same(merge.parents.map(p=>p.sha),[BASE,HEAD]) && merge.tree.sha===TREE,
    'changed_1979_lineage');
  const wave=runs.filter(r=>r.display_title==='deploy-proof:v1:50434122377:1');
  check(R.same(wave.map(r=>r.id).sort(),[50434957726,50434957744,50434957753,50434957795,
    50434957808,50434957839,50434957852,50434957862]) &&
    wave.every(r=>r.event==='workflow_run'&&r.run_attempt===1&&r.status==='completed'&&r.conclusion==='skipped') &&
    R.same(runs.filter(r=>r.path===origin.path).map(r=>r.id),[DEPLOY]) &&
    !R.boundedList(prior,'artifacts','incomplete_1979_artifacts').length,'changed_1979_wave');
  const items=R.boundedList(artifacts,'artifacts','incomplete_2166_artifacts');
  check(items.length===1 && items[0].id===17305807584 && items[0].digest===ZIP &&
    items[0].size_in_bytes===836 && Date.parse(items[0].expires_at)>Date.now(),'wrong_2166_archive');
  const reader={artifact:async()=>require('node:fs').readFileSync(process.env.APP_2166_OBSERVATION_ZIP)};
  observation(await R.artifactJson(reader,items[0],'manager3-read.json',inspection,
    'manager3-observation-50434122377-50477759308',{branch:BRANCH}));
  const location=await R.readRecord(api);
  const accepted=await R.resolveCurrent(api,{sha:APP},location);
  check(accepted.ready===true && accepted.perform_actions===true && accepted.kind==='installed' &&
    accepted.application_sha===APP && accepted.repository_sha===APP &&
    location.record.repository_release.closure.binding.pr===2161 &&
    location.record.repository_release.release.run_id==='50334344293','unconfirmed_2161');
  await R.requireOps(api,APP);
  await verifyInterfaces(APP,location);
  await latest(read);
  return {previous_pr:1979,previous_run_id:String(DEPLOY),expected_checkout_sha:APP};
}
const profile={
  previousPr:1979,pr:2165,main:BASE,branch:'fix/price-compatible-recovery-1979',
  head:'359d7b7d5119e21f3bdb4e918429646f90375cf4',
  binding:{comment_id:6930365076,head_sha:'359d7b7d5119e21f3bdb4e918429646f90375cf4',
    owner_id:OWNER,updated_at:'2026-12-19T02:51:12Z'},
  files:{'services/PromotedHotelPriceMaintenance.php':'modified','services/PromotedHotelPriceWriter.php':'modified',
    'tools/check_transferred_prices.py':'added','tools/prepare_promoted_hotel_prices.py':'modified',
    'tools/test_prepare_promoted_hotel_prices.py':'modified'},
  diagnostics:'b4df72ccbd21cca56aefd7411dbe85e82dbc051c',baselineBytes
};
async function prove(api,context,verifyInterfaces) {
  target(context);
  check(typeof verifyInterfaces==='function','missing_interface_verifier');
  const phase=context.publisher?'after_handoff':'before_handoff';
  const proof=await F.proveCheckedSuccessor({api,pr:2165,head:HEAD,phase},
    {...profile,history:read=>history(api,read,verifyInterfaces)});
  check(R.same(proof.source_check_runs,[50467864119,50467864106]),'changed_2165_ci');
  if(context.publisher)check(['comment_id','updated_at','owner_id'].every(k=>
    context.publisher[k]===proof.binding[k]),'changed_2165_binding');
}
module.exports={BASE,HEAD,prove,target,observation,baselineBytes};
