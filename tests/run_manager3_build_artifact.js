'use strict';

// Offline, distinct build and receipt processes. Only an encrypted file,
// independent expected digests and a fresh depth-one checkout cross the gap.
const assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const R = require('../tools/deployment_release');
const B = require('../tools/manager3_build_artifact');
const hash = data => crypto.createHash('sha256').update(data).digest('hex');
const root = path.dirname(__dirname);
const execute = (command, args, input) => execFileSync(command, args, {input, stdio:'pipe', timeout:45000,
  maxBuffer:8<<20, env:{PATH:process.env.PATH, GIT_ALLOW_PROTOCOL:'file', GIT_NO_LAZY_FETCH:'1',
    GIT_CONFIG_NOSYSTEM:'1', TMPDIR:process.env.TMPDIR}});

function archive(bytes, extra=false) {
  return execute('python3',['-B','-c',`
import sys, zipfile
with zipfile.ZipFile(sys.stdout.buffer, 'w', compression=zipfile.ZIP_DEFLATED) as z:
    z.writestr('manager3-ui.p7m',sys.stdin.buffer.read())
    if int(sys.argv[1]): z.writestr('unexpected', b'x')
`,String(Number(extra))],bytes);
}

async function exercise(dir) {
  const producer = path.join(dir,'producer'), checkout = path.join(dir,'consumer');
  const cert = path.join(dir,'recipient.pem'), key = path.join(dir,'private.pem');
  const output = path.join(dir,'outgoing');
  execute('openssl',['req','-new','-x509','-nodes','-newkey','rsa:2048','-subj','/CN=fixture',
    '-keyout',key,'-out',cert,'-days','1']);
  const fingerprint = hash(fs.readFileSync(cert));
  fs.mkdirSync(producer);
  const git = (...args) => execute('git',['-C',producer,...args]).toString().trim();
  git('init','-q','--template=');
  git('config','user.name','Fixture');
  git('config','user.email','fixture@example.invalid');
  const commit = name => {git('add','-A');git('commit','-qm',name);return git('rev-parse','HEAD');};
  const files = ['manager3/workspace.php','manager3/assets/manager3.css','manager3/assets/manager3.js',
    'manager3/assets/release.php','manager3/manager3-inbox.css','services/Manager3WorkspaceAssets.php',
    'services/Manager3PreviewAccess.php',...['reader','session','transport','inbox','start'].map(n=>'manager3/manager3-'+n+'.mjs')];
  for (const file of files) {
    fs.mkdirSync(path.join(producer,path.dirname(file)),{recursive:true});
    fs.copyFileSync(path.join(root,file),path.join(producer,file));
  }
  const base = commit('core');
  for(const ext of ['css','mjs']) fs.appendFileSync(path.join(producer,'manager3/manager3-inbox.'+ext),'\n/* local fixture */\n');
  const source = commit('interface');
  assert.throws(()=>B.prepareBuildArtifact(producer,{base,source,certificate_sha256:'0'.repeat(64)},cert,output),/build_recipient/);
  const build = R.parseJson(execute(process.execPath,[__filename,'produce',producer,base,source,cert,fingerprint,output]));
  assert.deepEqual(fs.readdirSync(output),['manager3-ui.p7m']);
  const sealed = fs.readFileSync(path.join(output,'manager3-ui.p7m'));
  assert.equal(hash(sealed),build.sealed_sha256);
  const zip = archive(sealed);
  const merge = git('commit-tree',source+'^{tree}','-p',base,'-p',source,'-m','synthetic merge');
  git('update-ref','refs/heads/fixture',merge);
  execute('git',['clone','-q','--depth=1','--no-tags','--no-local','--branch','fixture',producer,checkout]);
  assert.equal(execute('git',['-C',checkout,'rev-list','--count','HEAD']).toString().trim(),'1');
  for (const folder of [producer,output]) fs.rmSync(folder,{recursive:true});
  const time = '2026-01-01T10:00:00Z', identity = {id:24,full_name:R.REPOSITORY};
  const run = {id:42,run_attempt:1,head_sha:merge,head_branch:'main',repository:identity,head_repository:identity,
    event:'push',path:R.DEPLOY,status:'completed',conclusion:'success',created_at:time,run_started_at:time,updated_at:time};
  const job = {id:45,name:'deploy',run_id:42,run_attempt:1,head_sha:merge,started_at:time,completed_at:time,
    status:'completed',conclusion:'success',steps:[{name:B.uploadStep,number:4,started_at:time,completed_at:time,
      status:'completed',conclusion:'success'}]};
  const meta = {id:47,name:B.artifactName(42),expired:false,created_at:time,
    workflow_run:{id:42,head_sha:merge,head_branch:'main',repository_id:24,head_repository_id:24}};
  const pin = {...build,merge,run_id:42,job_id:45,repository_id:24,artifact_id:47};
  let failures = 0;
  async function attempt({override={},body=zip,download=body,drift=false,extra={},success=false}={}) {
    const expected = {...pin,zip_sha256:hash(body),...override};
    const artifact = {...meta,size_in_bytes:body.length,digest:'sha256:'+hash(body),...extra};
    let gets=0,downloads=0,inspections=0;
    const api = R.makeReadApi('synthetic', async (url,options)=>{
      assert.equal(options.method,'GET');
      const p = 'https://api.github.com'+R.API_ROOT+'/actions/';
      const r = p+'runs/42';
      gets++;
      if (url===p+'artifacts/47/zip') {
        downloads++;
        if (drift) job.steps[0].number++;
        return new Response(download);
      }
      if(url===r) return new Response(R.wire(run));
      if(url===r+'/attempts/1/jobs?per_page=100') return new Response(R.wire({jobs:[job],total_count:1}));
      if(url===r+'/artifacts?per_page=100') return new Response(R.wire({artifacts:[artifact],total_count:1}));
      assert.fail('unexpected route');
    });
    let temporary;
    const read = B.inspectBuildArtifact({api,checkout,expected,cert,key},(repo,output)=>{
      inspections++;
      temporary=repo;
      const verified = R.parseJson(execute('python3',['-B',path.join(root,'tools/manager3_ui_package.py'),
        'verify','--repository',repo,'--base',base,'--source',source,'--output',output,'--interface']));
      assert.ok(R.same(verified,{base,source,version:pin.version}));
    });
    if(!success) {
      await assert.rejects(read, error=>error instanceof R.Refusal && /^(build_|restore_|untrusted_artifact)/.test(error.code));
      assert.equal(inspections,0);
      if (drift) job.steps[0].number--;
      failures++;
      return;
    }
    const result = await read;
    assert.equal(fs.existsSync(temporary),false);
    assert.deepEqual([gets,downloads,inspections],[7,1,1]);
    assert.equal(result.history_receipt.transfer_sha256,pin.transfer_sha256);
    assert.equal(result.perform_actions,false);
    assert.equal(result.manager3_admitted,false);
    return {result,gets,downloads,inspections,failures};
  }
  for(const override of [{job_id:43},{artifact_id:48},{repository_id:23},{zip_sha256:'1'.repeat(64)},
      {transfer_sha256:'2'.repeat(64)},{sealed_sha256:'3'.repeat(64)},{source:base},{version:'1'.repeat(64)+'-'+hash(base)}])
    await attempt({override});
  await attempt({extra:{expired:true}});
  await attempt({extra:{size_in_bytes:R.MAX_ARCHIVE+1}});
  await attempt({body:archive(sealed,true)});
  await attempt({download:zip.subarray(0,-1)});
  const damaged=Buffer.from(sealed);
  damaged[damaged.length-1]^=1;
  await attempt({body:archive(damaged),override:{sealed_sha256:hash(damaged)}});
  await attempt({drift:true});
  return attempt({success:true});
}

async function main() {
  process.umask(0o077);
  if(process.argv[2]==='produce') {
    const [repo,base,source,cert,certificate_sha256,directory] = process.argv.slice(3);
    return B.prepareBuildArtifact(repo,{base,source,certificate_sha256},cert,directory);
  }
  const dir=fs.mkdtempSync(path.join(os.tmpdir(),'m3-build-test-'));
  try {return await exercise(dir);}
  finally {fs.rmSync(dir,{recursive:true,force:true});}
}
main().then(result=>process.stdout.write(R.wire(result))).catch(error=>{
  process.stderr.write((error instanceof R.Refusal?error.code:'fixture_failed')+'\n');
  process.exitCode=1;
});
