'use strict';

// Independent evidence for a completed switch whose terminal ZIP read failed.
// No release authority here. The caller still checks its full run inventory,
// immutable installation, APP slot, original package, HTTPS and overlap.
const R = require('../tools/deployment_release');
const A = require('../tools/manager3_app_admission');
const H = require('../tools/manager3_app_history');
const {stepResult} = require('../tools/release_slot_close');
const check = ok => R.requireValue(ok,'manager3_write_unknown');

function fingerprint(jobs) {
  return R.digest(jobs.map(({id,run_id,run_attempt,head_sha,name,status,conclusion,steps}) =>
    ({id,run_id,run_attempt,head_sha,name,status,conclusion,steps})).sort((a,b)=>a.id-b.id));
}

async function native(api,pin) {
  const path = R.API_ROOT+'/actions/runs/'+pin.id;
  const run = await api('GET',path);
  R.runIdentity(run,{...pin,attempt:1,workflow:A.ROUTE});
  check(run.id===pin.id && run.workflow_id===454798596 && A.repository(run.repository) &&
    A.repository(run.head_repository) && run.actor?.id===A.OWNER && run.triggering_actor?.id===A.OWNER &&
    run.created_at===pin.created && run.updated_at===pin.ended && run.display_title===pin.title);
  const list = async (tail,key) => R.boundedList(await api('GET',path+tail+'?per_page=100'),
    key,'manager3_write_unknown');
  const jobs = await list('/attempts/1/jobs','jobs');
  check(fingerprint(jobs)===pin.jobs && jobs.every(j=>j.run_id===pin.id && j.run_attempt===1 &&
    j.head_sha===pin.head && j.status==='completed'));
  const reads = pin.event==='push';
  const writer = jobs.find(j=>j.name==='manager3-interface');
  const prepare = jobs.find(j=>j.name==='prepare');
  if (reads) {
    check(jobs.length===3 && jobs.some(j=>j.name===pin.job && j.conclusion===pin.conclusion) &&
      [prepare,writer].every(j=>j?.conclusion==='skipped' && Array.isArray(j.steps) && !j.steps.length));
  } else {
    check(jobs.length===2 && prepare?.conclusion==='success' && writer?.conclusion==='failure' &&
      stepResult(writer,'Revalidate and switch the installed Manager3 interface')==='success' &&
      stepResult(writer,'Preserve the Manager3 result')==='success' &&
      stepResult(writer,require('../tools/manager3_operation_state').terminal+
        ' — '+pin.artifact+' — '+pin.digest)==='failure');
  }
  const files = await list('/artifacts','artifacts');
  if (!pin.artifact) {
    check(reads && pin.conclusion==='failure' && files.length===0);
    return {run};
  }
  const [meta] = files;
  check(files.length===1 && meta.id===pin.artifact && meta.digest==='sha256:'+pin.digest);
  const name = reads?'manager3-observation-'+pin.origin+'-'+pin.id:'manager3-confirmed-'+pin.id;
  const value = await R.artifactJson(api,meta,reads?'manager3-read.json':'manager3-result.json',run,name,
    {branch:pin.branch});
  check(R.digest(value)===pin.payload);
  return {run,value,ref:{run:pin.id,prepare:prepare.id,publish:writer.id,artifact:meta.id,digest:meta.digest}};
}

const publication = {
  id:49909874713,head:'5e17cd16b5164a0f0263ee6a1a8f16f7aac27fb4',branch:'main',
  event:'workflow_dispatch',conclusion:'failure',title:'m3-ui:v2:publish:6930365076:2026-12-16T21:30:59Z',
  created:'2026-12-16T21:31:26Z',ended:'2026-12-16T21:34:41Z',
  jobs:'fa573adfb03662aac582c0af99581555f0906c4af7a879beef74df2f1fff36e0',
  artifact:17048254715,digest:'b12402226b87a4105e32494bc8774b6c97afee6a0b350e6f744cc042080ee4fe',
  payload:'1b3f5e0c4140c565acaa6abc9a2f4b885f55c9a4d22582ee5b8088004abaef4a'
};
const prior = {
  id:49921350445,head:'a0d75d7aee5b1d0fe6f5587732d2f57fb0f121fa',branch:'ops/inspect-pr2087-20261216',
  event:'push',conclusion:'failure',title:'m3-ui:v2:::',job:'inspect-2087',
  created:'2026-12-16T22:30:14Z',ended:'2026-12-16T22:31:04Z',
  jobs:'95205777f2947a3a9067926efe4bb0ca385c61d08c0ed64c155325ed505eede5'
};

const observation = {
  id:49925835284,head:'c54e4745824c8aff29ed286528836d83afedca58',branch:'ops/trace-pr2087-20261216',
  event:'push',conclusion:'success',title:'m3-ui:v2:::',job:'inspect-2087',origin:publication.id,
  created:'2026-12-16T22:54:38Z',ended:'2026-12-16T22:55:09Z',
  jobs:'061e0e1b6ee8c7bdcb351010cfe0afb17f3c20d8f1495f041ff711fa9d8fdd0c',
  artifact:17057707074,digest:'5f2634dfe696403f81ba21d33e59274592a9a5e28d061b364eb997ccf70bcbba',
  payload:'8026a981d6345e06646062a755b6a9470c02fae6329718b932a85b8f683ca380'
};
const observations = [prior,observation];

async function verifyPair(api,location) {
  const {run,value:proof,ref} = await native(api,publication);
  const publisher = proof.publisher;
  check(publisher.record_sha256===location.record_digest && publisher.base===publication.head &&
    publisher.pr===2087 && publisher.action==='publish' && publisher.previous==='bundled' &&
    publisher.slot.owner_id===A.OWNER && publisher.slot.comment_id===6930365076 &&
    publisher.slot.grant_at==='2026-12-16T21:30:59Z' && proof.https==='verified' && proof.resources===8);
  H.confirm({proof},run,{record:location.record,publisher},'publish');
  const originals = [run];
  for (const pin of observations) {
    const {run:reader,value} = await native(api,pin);
    check(reader.created_at>originals.at(-1).updated_at &&
      reader.created_at>H.origin(run,publisher.slot).expires_at);
    originals.push(reader);
    if (pin===observations.at(-1)) {
      const r=proof.receipt;
      check(value.phase==='observed' && value.installed===publisher.base && value.active===publisher.version &&
        value.previous===publisher.previous && value.confirmed_run===String(publication.id) &&
        value.sequence===12 && value.pending===false && value.perform_actions===false && value.php_assets===8 &&
        value.writer_sha256===r.writer_sha256 && Array.isArray(value.intents) && value.intents.length===10 &&
        value.intents.at(-1)===r.intent_sha256 && R.same(value.served,r.served) && R.same(value.retained,r.retained));
    }
  }
  for (const original of originals) {
    check(R.same(original,await api('GET',R.API_ROOT+'/actions/runs/'+original.id)));
  }
  return {proof,ref,originals};
}
module.exports={verifyPair};
