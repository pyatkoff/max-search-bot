#!/usr/bin/env node
'use strict';
// Assemble a private release candidate from an externally approved shard.
// No service keys, publications, checkout edits or inferred approvals.
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const {execFileSync} = require('node:child_process');
const {createHash} = require('node:crypto');
const {INDEX, digest, readFile, readSnapshot, snapshotSeal, verifyPackage, MAX_PACKAGE} = require('./hotel_catalogue_package');
const {requireThat, privateDirectory} = require('./catalogue_release_transaction');

function prepare(basePath, deltaPath, expectedManifest, output) {
  const base = readSnapshot(basePath);
  snapshotSeal(base);
  const delta = readSnapshot(deltaPath);
  const manifests = [...delta.keys()].filter(name=>/^manifest-[0-9]{4}\.json$/.test(name));
  requireThat(manifests.length===1 && !delta.has(INDEX),'one_new_manifest_required');
  const name = manifests[0], bytes = delta.get(name);
  requireThat(digest(bytes)===expectedManifest,'input_receipt_mismatch');
  const {bindings} = JSON.parse(bytes);
  requireThat(Array.isArray(bindings) && bindings.length>0 && bindings.length<=32 &&
    bindings.length+1===delta.size,'invalid_intake');
  const catalogue = JSON.parse(base.get(INDEX));
  const existing = new Set(catalogue.shards.flatMap(s=>JSON.parse(base.get(s.file)).bindings.map(b=>b.accepted_binding.hotel_ref.id)));
  for (const entry of bindings) {
    const id = entry.accepted_binding.hotel_ref.id;
    requireThat(!existing.has(id),'existing_or_duplicate_hotel');
    existing.add(id);
    requireThat(delta.has(entry.bundle_file) && digest(delta.get(entry.bundle_file))===entry.bundle_sha256,
      'bundle_not_bound');
  }
  for(const key of delta.keys()) requireThat(!base.has(key),'immutable_file_collision');
  const git_blob_sha = createHash('sha1').update('blob '+bytes.length+'\0').update(bytes).digest('hex');
  catalogue.shards.push({file:name,git_blob_sha});
  const staged = new Map([...base,...delta]);
  staged.set(INDEX,Buffer.from(JSON.stringify(catalogue,null,2)+'\n'));
  snapshotSeal(staged);
  const destination = path.resolve(output);
  privateDirectory(path.dirname(destination));
  const app = path.dirname(__dirname);
  requireThat(!destination.startsWith(app+path.sep),'private_destination_required');
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(),'hotel-intake-'));
  const root = path.join(tmp,'probe');
  try {
    const reader = path.join(app,'services','ManagerHotelKnowledge.php');
    const readerBytes = readFile(reader,131072);
    const tools = path.join(root,'tools');
    const hotels = path.join(root,'knowledge','hotels');
    for (const dir of [hotels,tools,path.join(root,'services')]) fs.mkdirSync(dir,{recursive:true,mode:0o700});
    fs.writeFileSync(path.join(root,'services','ManagerHotelKnowledge.php'),readerBytes);
    fs.copyFileSync(path.join(__dirname,'hotel_intake_probe.php'),path.join(tools,'probe.php'));
    for (const [key,value] of staged) fs.writeFileSync(path.join(hotels,key),value,{flag:'wx',mode:0o600});
    const checks=bindings.reduce((n,b)=>n+4*b.accepted_source_names.length,0);
    const probe=JSON.parse(execFileSync('php',[path.join(tools,'probe.php'),String(checks)],{
      input:JSON.stringify(bindings),timeout:120000,stdio:['pipe','pipe','pipe']}));
    requireThat(probe.checks===checks,'reader_mismatch');
    const archive=path.join(tmp,'package.json');
    const result=JSON.parse(execFileSync(process.execPath,[path.join(__dirname,'hotel_catalogue_package.js'),
      'build',path.resolve(basePath),reader,hotels,archive],{timeout:30000,stdio:'pipe'}));
    const data=readFile(archive,MAX_PACKAGE);
    verifyPackage(base,readerBytes,data,result.package_sha256);
    // Atomic no-overwrite publication in the private output directory.
    const tempRoot=fs.mkdtempSync(path.join(path.dirname(destination),'.intake-'));
    try {
      const file=path.join(tempRoot,'verified');
      fs.writeFileSync(file,data,{flag:'wx',mode:0o600});
      fs.linkSync(file,destination);
    } finally { fs.rmSync(tempRoot,{recursive:true,force:true}); }
    return {...result,added:bindings.length,checks,status:'awaiting_release_approval'};
  } finally { fs.rmSync(tmp,{recursive:true,force:true}); }
}
module.exports={prepare};
if(require.main===module) {
  try {
    requireThat(process.argv.length===6,'usage: BASE DELTA APPROVED_MANIFEST_SHA256 PRIVATE_OUTPUT');
    console.log(JSON.stringify(prepare(...process.argv.slice(2))));
  } catch(e) { console.error(e.code||'intake_held');process.exitCode=1; }
}
