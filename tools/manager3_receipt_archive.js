'use strict';

// Executed only by the existing publisher after the original v2 run.
// Network access is GET-only. Never retry a write or change the APP lease.
const R=require('./deployment_release');
const ops=require('./manager3_operation_state');
const check=R.requireValue;
const fs=require('node:fs');
const path=require('node:path');

async function retain(api,pins,mode,target,verify=require('./manager3_ui_verify').verify) {
  check(['export','confirm'].includes(mode) && typeof target==='string' && target.length>0 &&
    pins?.slot?.grant_at && pins.base===pins.installed,'manager3_archive_arguments');
  const read=(method,...args)=>{
    check(method==='GET','manager3_read_only');
    return api(method,...args);
  };
  let original;
  read.artifact=async meta=>{
    const zip=await api.artifact(meta);
    if (meta.workflow_run?.id===pins.run && meta.name==='manager3-confirmed-'+pins.run) {
      check(meta.expired===false && Buffer.isBuffer(zip) && zip.length>0 && zip.length<=1048576 &&
        (!original || (original.id===meta.id && original.zip.equals(zip))),'manager3_original_changed');
      original={id:meta.id,zip:Buffer.from(zip)};
    }
    return zip;
  };
  const result=await verify({api:read,pins});
  const ref=result.operation;
  check(result.compatible===true && result.app_slot_untouched===true && result.https_resources===(result.server===true?2:8) &&
    result.perform_actions===false && ref.run===pins.run && original && ref.artifact===original.id &&
    ref.digest==='sha256:'+require('node:crypto').createHash('sha256').update(original.zip).digest('hex'),
    'manager3_original_required');
  const file=ops.copyPath(ref);
  const report={file,run:ref.run,artifact:ref.artifact,digest:ref.digest,bytes:original.zip.length,
    blob:R.gitBlob(original.zip),perform_actions:false};
  if (mode==='confirm') {
    check(R.sha(target) && (await ops.readCopy(read,ref,target)).equals(original.zip),'manager3_copy_changed');
    return {...report,commit:target,state:'copy_confirmed'};
  }
  // Create a fresh staging directory only after all checks. A prior failed
  // or completed export must never be overwritten by a later invocation.
  check(path.isAbsolute(target) && path.resolve(target)===target &&
    fs.realpathSync(path.dirname(target))===path.dirname(target),'manager3_staging_path');
  fs.mkdirSync(target,{mode:0o700});
  const output=path.join(target,file);
  fs.mkdirSync(path.dirname(output),{mode:0o700,recursive:true});
  fs.writeFileSync(output,original.zip,{flag:'wx',mode:0o600});
  check(fs.readFileSync(output).equals(original.zip),'manager3_staging_changed');
  return {...report,state:'local_only'};
}

module.exports={retain};
if (require.main===module) (async()=>{
  const [mode,pinFile,target,...extra]=process.argv.slice(2);
  check(pinFile && !extra.length,'manager3_archive_arguments');
  const api=R.makeReadApi(process.env.GITHUB_TOKEN);
  api.transientReads=false;
  console.log(R.wire(await retain(api,R.readJson(pinFile),mode,target)));
})().catch(e=>{
  console.error('manager3_archive=unconfirmed',e instanceof R.Refusal?e.code:'local_or_transport_error');
  process.exitCode=1;
});
