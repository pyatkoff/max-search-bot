'use strict';

// Run in its own process. Exercise the real read-only client against synthetic
// responses. No network, publisher, receipt branch, live token or command grant.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const {createHash} = require('node:crypto');
const R = require('../tools/deployment_release');
const {command} = require('../tools/manager3_app_publish');
const {storedZip} = require('./run_deployment_release_regression');

async function main() {
  const root = fs.mkdtempSync(path.join(os.tmpdir(),'m3-proof-'));
  const originalFetch = globalThis.fetch;
  try {
    const repository = {full_name:'pyatkoff/max-search-bot'};
    const run = {id:81,head_sha:'a'.repeat(40),head_branch:'main',head_repository:repository,
      run_attempt:1,event:'workflow_dispatch',path:'.github/workflows/manager3-ui-route.yml',
      created_at:'2026-01-10T11:00:00Z',status:'in_progress',conclusion:null};
    const proof = {binding:'d'.repeat(64),publisher:{run_id:'81'},https:'verified',resources:8};
    const zip = storedZip('manager3-result.json',proof);
    const digest = createHash('sha256').update(zip).digest('hex');
    const meta = {id:35,name:'manager3-confirmed-81',expired:false,size_in_bytes:zip.length,
      workflow_run:{id:run.id,head_sha:run.head_sha,head_branch:'main'},
      digest:'sha256:'+digest,created_at:'2026-01-10T11:00:02Z'};
    const env = {GITHUB_RUN_ID:'81',GITHUB_RUN_ATTEMPT:'1',GITHUB_REPOSITORY:repository.full_name,
      GITHUB_WORKFLOW_REF:repository.full_name+'/'+run.path+'@refs/heads/main',GITHUB_REF:'refs/heads/main',
      GITHUB_EVENT_NAME:run.event,GITHUB_SHA:run.head_sha,GITHUB_JOB:'manager3-interface',
      GITHUB_TOKEN:'offline',GITHUB_EVENT_PATH:path.join(root,'event.json'),RUNNER_TEMP:root,
      PREPARED_BINDING:proof.binding,MANAGER3_ARCHIVE_ID:'35',MANAGER3_ARCHIVE_SHA:digest};
    const local = path.join(root,'manager3-result.json');
    fs.writeFileSync(env.GITHUB_EVENT_PATH,R.wire({repository}));
    const base = 'https://api.github.com/repos/'+repository.full_name;
    const storage = 'https://fixture.blob.core.windows.net/test.zip';
    const json = obj => new Response(JSON.stringify(obj));
    const missing = () => new Response(null,{status:404});
    let count = 0;
    async function verify(scenario, code, expected) {
      const calls = [0,0,0,0,0];
      const raw = R.wire(scenario==='local' ? {...proof,resources:7} : proof);
      fs.writeFileSync(local,raw);
      globalThis.fetch = async (url,options) => {
        assert.equal(options.method,'GET');
        if (url===base+'/git/ref/heads/main') {
          calls[0]++;
          return json({object:{sha:scenario==='main' && calls[0]>1 ? 'b'.repeat(40) : run.head_sha}});
        }
        if (url===base+'/actions/runs/81') {
          calls[1]++;
          if (scenario==='context') return missing();
          return json(scenario==='ended' && calls[1]>1 ? {...run,status:'completed',conclusion:'success'} : run);
        }
        if (url===base+'/actions/runs/81/artifacts?per_page=100') {
          calls[2]++;
          if (scenario==='inventory' || (scenario==='lostInventory' && calls[2]===2)) return missing();
          if (scenario==='absent') return json({total_count:0,artifacts:[]});
          const rows = [{...meta}];
          if (calls[2]>1) {
            if (scenario==='duplicate') rows.push({...meta,id:36});
            if (scenario==='replaced') rows[0].id++;
            if (scenario==='digest') rows[0].digest='sha256:'+'f'.repeat(64);
            if (scenario==='expired') rows[0].expired=true;
            // Same numeric ID and digest, but no longer the same upload.
            if (scenario==='timestamp') rows[0].created_at='2026-01-10T11:00:03Z';
            if (scenario==='lateSize' && calls[2]===3) rows[0].size_in_bytes++;
          }
          return json({total_count:rows.length,artifacts:rows});
        }
        if (url===base+'/actions/artifacts/35/zip') {
          calls[3]++;
          if (scenario==='direct') return new Response(zip);
          if (scenario==='forbidden') return new Response(null,{status:403});
          if (scenario==='permanent' || calls[3]===1 || (scenario==='lateSize' && calls[3]===2)) return missing();
          return new Response(null,{status:302,headers:{location:storage}});
        }
        assert.equal(url,storage);
        assert.deepEqual(options.headers,{});
        assert.equal(options.redirect,'error');
        calls[4]++;
        if (scenario==='lag' && calls[4]===1) return missing();
        const bytes = Buffer.from(zip);
        if (scenario==='corrupt') bytes[0]^=1;
        return new Response(bytes);
      };
      const read = () => command('verify-archive',env);
      const stages = {main:'context',ended:'context',context:'context',inventory:'inventory',
        lostInventory:'inventory',timestamp:'identity',lateSize:'identity',
        absent:'inventory',duplicate:'inventory',replaced:'identity',digest:'identity',
        expired:'identity',local:'receipt',permanent:'zip',corrupt:'zip',forbidden:'zip'};
      const log = console.error, notes = [];
      try {
        console.error = (...args) => notes.push(args.join(' '));
        if (code) await assert.rejects(read,{code},scenario);
        else await read();
      } finally {
        console.error = log;
      }
      const prefix = 'Manager3 archive stopped stage=';
      // Each additional main check follows a ZIP 404. The last 404 stops the job.
      const failures = expected[0]-1 + Number(scenario==='permanent');
      const messages = Array.from({length:failures},(_,i)=>'Manager3 ZIP read returned 404 on attempt '+(i+1));
      if (code) messages.push(prefix+stages[scenario]);
      assert.deepEqual(notes,messages,scenario);
      assert.deepEqual(calls,expected,scenario);
      assert.equal(fs.readFileSync(local,'utf8'),raw);
      count++;
    }
    await verify('direct',null,[1,1,1,1,0]);
    await verify('lag',null,[3,3,3,3,2]);
    await verify('permanent','api_http_404',[3,3,3,3,0]);
    await verify('context','api_http_404',[1,1,0,0,0]);
    await verify('inventory','api_http_404',[1,1,1,0,0]);
    await verify('lostInventory','api_http_404',[2,2,2,1,0]);
    await verify('absent','publication_artifact_missing',[1,1,1,0,0]);
    await verify('forbidden','api_http_403',[1,1,1,1,0]);
    await verify('main','main_changed',[2,1,1,1,0]);
    await verify('ended','workflow_not_active',[2,2,1,1,0]);
    await verify('duplicate','publication_artifact_missing',[2,2,2,1,0]);
    await verify('lateSize','manager3_archive_identity',[3,3,3,2,0]);
    for (const change of ['replaced','digest','expired','timestamp'])
      await verify(change,'manager3_archive_identity',[2,2,2,1,0]);
    await verify('corrupt','artifact_digest_mismatch',[2,2,2,2,1]);
    await verify('local','manager3_archive_mismatch',[2,2,2,2,1]);
    console.log('Manager3 pinned ZIP cases passed: '+count);
  } finally {
    globalThis.fetch = originalFetch;
    fs.rmSync(root,{recursive:true,force:true});
  }
}

main().catch(error=>{console.error(error);process.exitCode=1;});
