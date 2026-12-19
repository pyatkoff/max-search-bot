'use strict';

const fs = require('node:fs');
const {spawn} = require('node:child_process');
const assert = require('node:assert/strict');
const path = require('node:path');
const R = require('../tools/deployment_release');
const {exchange,saveReceipt,readback,project,verifyReceipt} = require('../tools/manager3_app_publish');

async function main() {
  const decision = JSON.parse(fs.readFileSync(0,'utf8'));
  const action = process.argv[2];
  const p = decision.publisher;
  assert.equal(p.record_sha256,R.digest(decision.record));
  const frame = project('build',decision);
  const pin = R.parseJson(frame.subarray(0,frame.indexOf(10))).pin;
  if (['activate','publish','restore','retire'].includes(action)) assert.deepEqual(R.parseJson(project('prepare',p)),pin);
  if (action === 'damaged') frame[frame.length-1] ^= 1;
  const child = spawn('python3',['-B',path.resolve('tools/manager3_app_delivery.py'),'receive'],
    {cwd:'www/app',stdio:['pipe','pipe','inherit']});
  let calls = 0;
  if (action === 'late') Date.now = () => 1;
  const receive = exchange(child,frame,decision,async () => {
    assert.equal(++calls,1);
    return action === 'withdraw' ? {...decision,revoked:true} : decision;
  });
  if (['withdraw','damaged','busy-monitor','replay','foreign','late'].includes(action)) {
    await assert.rejects(receive, {code:action === 'withdraw'?'manager3_revoked':'manager3_unknown'});
    assert.equal(calls,['damaged','busy-monitor'].includes(action)?0:1);
    return;
  }
  const receipt = verifyReceipt(await receive,decision,pin);
  assert.throws(() => verifyReceipt({...receipt,served:{}},decision,pin));
  assert.throws(() => verifyReceipt({...receipt,run_id:'999'},decision,pin));
  assert.equal(calls,1);
  const responder = async (url, opts) => {
    assert.equal(url.origin,'https://app.anytoour.ru');
    if (p.server) {
      assert.equal(url.pathname,'/manager/manager3-read.php');
      assert.equal(opts.credentials,'omit');
      const code = 'require "services/Manager3ReadPortV1.php"; require "services/Manager3ReadServer.php"; '+
        'echo Manager3ReadServer::load();';
      const version = require('node:child_process').execFileSync('php',['-n','-r',code],{cwd:'www/app'}).toString();
      assert.equal(version,receipt.target);
      return new Response('{"ok":false,"error":"unavailable"}',{status:opts.method==='GET'?405:403,
        headers:{'content-type':'application/json','x-manager3-server':version,'cache-control':'no-store','allow':'POST'}});
    }
    assert.equal(url.pathname,'/manager3/assets/release.php');
    assert.equal(opts.redirect,'error');
    assert.equal(opts.credentials,'omit');
    const data = require('node:child_process').execFileSync('php',['-n','-r',
      '$_SERVER["REQUEST_METHOD"]="GET"; parse_str($argv[1],$_GET); require "manager3/assets/release.php";',
      url.search.slice(1)],{cwd:'www/app'});
    const type = url.searchParams.get('asset').endsWith('.css')?'text/css':'application/javascript';
    const version=url.searchParams.get('release');
    const profile=version==='bundled'?'conditional':R.readJson(
      path.join('www/max-search-bot-private-logs/manager3-ui-releases',version,'manifest.json')).read?.transcript??'conditional';
    return new Response(data,{headers:{'content-type':type+'; charset=utf-8','x-manager3-profile':profile}});
  };
  const env={RUNNER_TEMP:fs.mkdtempSync('receipt-'), PREPARED_BINDING:R.digest({decision,pin})};
  if(pin.read_manifest) {
    assert.throws(()=>verifyReceipt(receipt,decision,{...pin,read_manifest:pin.read_manifest+' '}));
    if (receipt.previous!=='bundled' && receipt.target!=='bundled') {
      await assert.rejects(readback(receipt,pin,async (url,opts)=>{
        const response=await responder(url,opts);
        if (url.searchParams.get('release')===receipt.previous) {
          const actual=response.headers.get('x-manager3-profile');
          response.headers.set('x-manager3-profile',actual==='full'?'conditional':'full');
        }
        return response;
      }),{code:'manager3_web_profile'});
    }
    await assert.rejects(readback(receipt,pin,async (url,opts)=>{
      const response=await responder(url,opts);
      response.headers.delete('x-manager3-profile');
      return response;
    }),{code:'manager3_web_profile'});
  }
  const proof=await saveReceipt(env,decision,pin,receipt,responder);
  assert.ok(R.same(proof,R.readJson(env.RUNNER_TEMP+'/manager3-result.json')));
  assert.ok(R.stamp(proof.verified_at));
  assert.equal(proof.resources,p.server?2:action==='activate'?4:8);
  if(p.server) {
    for(const key of ['x-manager3-server','cache-control','set-cookie']) {
      await assert.rejects(readback(receipt,pin,async (url,opts)=>{
        const r=await responder(url,opts);
        r.headers.set(key,'changed');
        return r;
      }),{code:'manager3_server_response'});
    }
    assert.throws(()=>verifyReceipt(receipt,decision,{...pin,server_manifest:pin.server_manifest+' '}));
  }
  const run={id:Number(p.run_id),created_at:R.iso(()=>Date.parse(p.expires_at)-1800000)};
  require('../tools/manager3_app_history').confirm({proof},run,decision,action);
  await assert.rejects(readback(receipt,pin,async (url,opts) => {
    const response = await responder(url,opts);
    return new Response('changed',{status:response.status,headers:response.headers});
  }),{code:'manager3_web_mismatch'});
  process.stdout.write(R.wire(receipt));
}
main().catch(e => { console.error(e); process.exitCode = 1; });
