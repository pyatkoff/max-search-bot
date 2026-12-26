#!/usr/bin/env node
'use strict';
// Offline join of a pinned inventory of reviewed identities with a single sealed catalogue.
// No guessing from hotel names, TV/legacy IDs or similar research keys.
const path = require('node:path');
const {digest, readFile, readSnapshot, snapshotSeal, INDEX} = require('./hotel_catalogue_package');
const {requireThat}=require('./catalogue_release_transaction');

function reconcile(directory, inventory, expectedSha) {
  requireThat(digest(inventory)===expectedSha,'inventory_digest_mismatch');
  const doc=JSON.parse(inventory);
  requireThat(doc.schema==='hotel-research-inventory-v1' && doc.project_key==='anytour' &&
    Array.isArray(doc.rows) && doc.rows.length<=50000,'invalid_inventory');
  const snapshot=readSnapshot(directory);
  const seal=snapshotSeal(snapshot);
  const live=new Map();
  for(const s of JSON.parse(snapshot.get(INDEX)).shards) {
    for(const entry of JSON.parse(snapshot.get(s.file)).bindings) {
      const core=entry.accepted_binding;
      const ref=core.hotel_ref;
      requireThat(entry.status==='accepted' && ref.catalog==='anytour' && Number.isSafeInteger(ref.id) &&
        ref.id>0 && !live.has(ref.id),'invalid_published_binding');
      live.set(ref.id,core.research_hotel_key);
    }
  }
  const researched=new Set(), byKey=new Map(), conflicts=new Set(), missing=new Set();
  for (const row of doc.rows) {
    requireThat(typeof row.key==='string' && row.key.trim()===row.key && row.key.length>0 && row.key.length<=256,
      'invalid_research_key');
    const ref=row.hotel_ref;
    if (ref===null) { missing.add(row.key); continue; }
    requireThat(ref.catalog==='anytour' && Number.isSafeInteger(ref.id) && ref.id>0,'untrusted_namespace');
    if(byKey.has(row.key) && byKey.get(row.key)!==ref.id) {
      conflicts.add(byKey.get(row.key)); conflicts.add(ref.id);
    }
    byKey.set(row.key,ref.id);
    researched.add(ref.id);
  }
  const absent=[...researched].filter(id=>!live.has(id)&&!conflicts.has(id)).sort((a,b)=>a-b);
  return {catalogue_sha256:seal,active_bindings:live.size,rows:doc.rows.length,
    unresolved_keys:missing.size,ambiguous_ids:conflicts.size,
    matched_ids:[...researched].filter(id=>live.has(id)&&!conflicts.has(id)).length,
    missing_from_catalogue:absent.length,missing_ids:absent,
    complete_for_input:!missing.size&&!conflicts.size};
}
module.exports={reconcile};
if(require.main===module) {
  try {
    requireThat(process.argv.length===5,'invalid_arguments');
    const [directory,source,sha]=process.argv.slice(2);
    console.log(JSON.stringify(reconcile(path.resolve(directory),readFile(source,8388608),sha)));
  } catch(e) {console.error('inventory_unconfirmed');process.exitCode=1;}
}
