'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const os=require('node:os');
const path=require('node:path');
const {execFileSync}=require('node:child_process');
const {reconcile}=require('../tools/hotel_research_reconcile');
const {prepare}=require('../tools/hotel_verified_intake');
const {digest,readSnapshot,snapshotSeal,verifyPackage,INDEX}=require('../tools/hotel_catalogue_package');
const root=fs.mkdtempSync(path.join(os.tmpdir(),'hotel-intake-test-'));
try {
  const app=path.join(root,'app');
  const current=path.join(app,'knowledge','hotels');
  const delta=path.join(root,'delta');
  const output=path.join(root,'out');
  const releases=path.join(root,'max-search-bot-private-logs','hotel-catalogue-releases');
  for(const d of [current,delta,releases,path.join(app,'services')]) fs.mkdirSync(d,{recursive:true,mode:0o700});
  const reader=fs.readFileSync(path.resolve(__dirname,'../services/ManagerHotelKnowledge.php'));
  fs.writeFileSync(path.join(app,'services','ManagerHotelKnowledge.php'),reader);
  const original=readSnapshot(path.resolve(__dirname,'../knowledge/hotels'));
  const index=JSON.parse(original.get(INDEX));
  const last=index.shards.pop().file;
  const accepted=original.get(last);
  const add=JSON.parse(accepted).bindings;
  const files=new Set([last,...add.map(x=>x.bundle_file)]);
  for(const [name,bytes] of original) {
    fs.writeFileSync(path.join(files.has(name)?delta:current,name),name===INDEX?JSON.stringify(index):bytes);
  }
  const ref=add[0].accepted_binding.hotel_ref;
  const roster=rows=>Buffer.from(JSON.stringify({schema:'hotel-research-inventory-v1',project_key:'anytour',rows}));
  const single={key:'sample',hotel_ref:ref};
  const data=roster([single,single,{key:'unmatched',hotel_ref:null}]);
  const resultSet=reconcile(current,data,digest(data));
  assert.deepEqual(resultSet.missing_ids,[ref.id]);
  assert.equal(resultSet.complete_for_input,false);
  const conflict=roster([single,{key:'sample',hotel_ref:{catalog:'anytour',id:ref.id+1}}]);
  assert.equal(reconcile(current,conflict,digest(conflict)).ambiguous_ids,2);
  assert.throws(()=>reconcile(current,data,digest(conflict)),/inventory_digest_mismatch/);
  const tv=roster([{key:'tv',hotel_ref:{catalog:'local-tv',id:ref.id}}]);
  assert.throws(()=>reconcile(current,tv,digest(tv)),/untrusted_namespace/);
  const pin=digest(accepted);
  assert.throws(()=>prepare(current,delta,'0'.repeat(64),output),/input_receipt_mismatch/);
  const member=path.join(delta,add[0].bundle_file);
  fs.writeFileSync(member,'{}');
  assert.throws(()=>prepare(current,delta,pin,output),/bundle_not_bound/);
  fs.writeFileSync(member,original.get(add[0].bundle_file));
  assert.equal(fs.existsSync(output),false);
  const result=prepare(current,delta,pin,output);
  assert.equal(result.added,add.length);
  assert.equal(result.status,'awaiting_release_approval');
  const archive=fs.readFileSync(output);
  const verified=verifyPackage(readSnapshot(current),reader,archive,result.package_sha256);
  assert.equal(verified.staged.size,original.size);
  for (const [file,bytes] of original) if (file!==INDEX) assert.deepEqual(verified.staged.get(file),bytes);
  assert.deepEqual(JSON.parse(verified.staged.get(INDEX)),JSON.parse(original.get(INDEX)));
  assert.equal(snapshotSeal(readSnapshot(current)),result.previous_catalogue_sha256);
  // Local disposable publisher only. No production config or remote.
  const git=(...args)=>execFileSync('git',['-C',app,...args],{stdio:'pipe'}).toString().trim();
  git('init','-q');
  git('add','.');
  git('-c','user.name=fixture','-c','user.email=test@example.invalid','commit','-qm','fixture');
  const sha=git('rev-parse','HEAD');
  const release=(action,...args)=>JSON.parse(execFileSync(process.execPath,[
    path.resolve(__dirname,'../tools/hotel_catalogue_release.js'),action,app,sha,...args],{stdio:'pipe'}));
  const activate=()=>release('activate','bundled',output,result.package_sha256,'intake-test-1');
  const receipt=activate();
  assert.deepEqual(activate(),receipt);
  const count=()=>Number(execFileSync('php',['-r','require $argv[1];echo count(ManagerHotelKnowledge::inventoryKeys());',
    path.join(app,'services','ManagerHotelKnowledge.php')]));
  const total=JSON.parse(original.get(INDEX)).shards.reduce((n,s)=>n+JSON.parse(original.get(s.file)).bindings.length,0);
  assert.equal(count(),total);
  release('rollback','intake-test-1','intake-test-2');
  assert.equal(count(),total-add.length);
  console.log(JSON.stringify({before:total-add.length,after:total,checks:result.checks,replay:true,rollback:true}));
} finally {fs.rmSync(root,{recursive:true,force:true});}
