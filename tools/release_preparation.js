#!/usr/bin/env node
'use strict';

// Preparation only. No branch push, PR update, release binding, CI reuse or
// deployment. The existing publisher may consume a fresh plan, not an old
// plan or a claim that source checks on a previous base authorize a merge.
const {execFileSync}=require('node:child_process');
const {createHash}=require('node:crypto');
const {readOpenPulls,runGuard,decidePriority,MAX_WINDOW_MS}=require('./release_priority');
const SHA=/^[0-9a-f]{40}$/;
const REPOSITORY='pyatkoff/max-search-bot';
const TRUSTED=new Set(['OWNER','MEMBER','COLLABORATOR']);
const MARKER=/<!--\s*anytour-release-priority:/;
const fail=code=>{throw Object.assign(new Error('release-preparation: '+code),{code});};
const requireValue=(ok,code)=>{if(!ok)fail(code);};
const equal=(a,b)=>JSON.stringify(a)===JSON.stringify(b);
const comparePaths=(a,b)=>a.path<b.path?-1:a.path>b.path?1:0;
const digest=value=>createHash('sha256').update(JSON.stringify(value)).digest('hex');
const isSha=value=>typeof value==='string'&&SHA.test(value);
const iso=ms=>new Date(ms).toISOString().replace('.000Z','Z');

function parsePackage(raw) {
  requireValue(typeof raw==='string'&&(raw===''||raw.endsWith('\0')),'malformed_diff');
  if(!raw)return [];
  const tokens=raw.slice(0,-1).split('\0');
  requireValue(tokens.length%2===0,'malformed_diff');
  const seen=new Set(),rows=[];
  for(let i=0;i<tokens.length;i+=2){
    const header=/^:(000000|100644|100755) (000000|100644|100755) ([0-9a-f]{40}) ([0-9a-f]{40}) ([AMD])$/.exec(tokens[i]);
    const path=tokens[i+1];
    requireValue(header&&path&&!path.startsWith('/')&&!/[\x00-\x1f\x7f\\]/.test(path)&&
      path.split('/').every(part=>part&&part!=='.'&&part!=='..')&&!seen.has(path),'unsupported_diff_entry');
    seen.add(path);
    const [,oldMode,newMode,oldBlob,newBlob,status]=header;
    const zero='0'.repeat(40);
    requireValue((oldMode==='000000')===(oldBlob===zero)&&(newMode==='000000')===(newBlob===zero)&&
      (status==='A'?oldMode==='000000'&&newMode!=='000000':
       status==='D'?newMode==='000000'&&oldMode!=='000000':
       oldMode!=='000000'&&newMode!=='000000'&&(oldBlob!==newBlob||oldMode!==newMode)),'invalid_diff_entry');
    rows.push({path,oldMode,newMode,oldBlob,newBlob,status});
  }
  return rows.sort(comparePaths);
}

function gitPackagePlan({git:runGit,reviewedBase,reviewedHead,currentBase,currentHead}) {
  // Only immutable object reads in this invocation. Preserve argument order
  // (especially old vs new blobs), and never cache refs, API reads or CI.
  const results=new Map();
  function git(args){
    const key=JSON.stringify(args);
    if(!results.has(key))results.set(key,runGit(args));
    return results.get(key);
  }
  for(const sha of [reviewedBase,reviewedHead,currentBase,currentHead]){
    requireValue(isSha(sha)&&git(['rev-parse','--verify',sha+'^{commit}']).trim()===sha,'unverified_commit');
  }
  const ancestor=(a,b)=>git(['merge-base',a,b]).trim()===a;
  requireValue(ancestor(reviewedBase,reviewedHead)&&ancestor(reviewedBase,currentBase)&&ancestor(reviewedHead,currentHead),'source_or_base_diverged');
  const read=(a,b)=>parsePackage(git(['diff','--raw','-z','--no-renames','--no-abbrev','--no-ext-diff',a,b]));
  const reviewed=read(reviewedBase,reviewedHead);
  requireValue(reviewed.length>0&&reviewed.length<=100,'empty_or_large_package');
  const base=git(['merge-base',currentBase,currentHead]).trim();
  requireValue(isSha(base)&&ancestor(reviewedBase,base),'unverified_merge_base');
  const actual=read(base,currentHead);
  requireValue(equal(reviewed,actual),'package_bytes_changed');
  const drift=read(base,currentBase);
  const overlap=drift.filter(item=>reviewed.some(row=>row.path===item.path||
    row.path.startsWith(item.path+'/')||item.path.startsWith(row.path+'/')));
  requireValue(!overlap.length,'base_touches_package');
  return {action:base===currentBase?'reserve_before_final_ci':'refresh_once',
    reviewedBase,reviewedHead,currentBase,currentHead,mergeBase:base,packageDigest:digest(reviewed),
    packagePaths:reviewed.map(row=>row.path),unrelatedDriftPaths:drift.length,
    previousCiReusable:false,requiresCurrentCi:true,mergeAuthorized:false};
}

function target(pulls,context) {
  const matches=pulls.filter(pr=>pr.number===context.prNumber);
  requireValue(matches.length===1,'ambiguous_target');
  const pr=matches[0];
  requireValue(pr.state==='open'&&pr.draft===false&&TRUSTED.has(pr.author_association)&&
    pr.base?.ref==='main'&&pr.base.sha===context.baseSha&&pr.head?.sha===context.headSha&&
    pr.head.repo?.full_name===REPOSITORY&&typeof pr.body==='string'&&pr.body.length<=65536,'target_changed');
  return pr;
}

// Deliberately calls the existing canonical predecessor proof rather than
// deriving "free" from age, a green checkout or a cached status string.
async function prepare({git,reviewedBase,reviewedHead,currentBase,currentHead,prNumber,env,
  fetchImpl=globalThis.fetch,now=()=>Date.now(),clock=()=>performance.now(),readPulls=readOpenPulls,guard=runGuard}){
  requireValue(env.GITHUB_REPOSITORY===REPOSITORY&&typeof env.GITHUB_TOKEN==='string'&&env.GITHUB_TOKEN.length>0&&
    Number.isSafeInteger(prNumber)&&prNumber>0,'invalid_context');
  const context={repository:REPOSITORY,prNumber,headSha:currentHead,baseSha:currentBase};
  const source=gitPackagePlan({git,reviewedBase,reviewedHead,currentBase,currentHead});
  const read=()=>readPulls(REPOSITORY,env.GITHUB_TOKEN,fetchImpl);
  const initial=await read();
  const body=target(initial,context).body;
  // Never automatically renew even an expired or stale marker.
  if(MARKER.test(body))return {...source,action:'hold_existing_reservation',marker:null};
  const checkPreparation=pulls=>requireValue(target(pulls,context).body===body,'pr_body_changed');
  const hold=decision=>({...source,action:'hold_priority',holderPr:decision.holder_pr,marker:null});
  const first=decidePriority(initial,{...context,now:now()});
  if(!first.allowed)return hold(first);
  // This is not final merge admission. Keep the canonical predecessor proof
  // and inspect the target on its own two reads, without issuing extra GETs.
  const decision=await guard({env,admission:context,fetchImpl,now:now(),checkPreparation});
  if(!decision.allowed)return hold(decision);
  // A later matching read cannot undo a withdrawal we already observed.
  const confirmed=await read();
  checkPreparation(confirmed);
  const started=clock(),wallStart=now();
  requireValue(Number.isFinite(started)&&Number.isFinite(wallStart),'invalid_clock');
  const time=Math.floor(wallStart/1000)*1000;
  // The fractional second discarded by the marker is already spent.
  const remaining=time+MAX_WINDOW_MS-wallStart;
  let lastWall=wallStart,lastTick=started;
  const confirmedPriority=decidePriority(confirmed,{...context,now:time});
  if(!confirmedPriority.allowed)return hold(confirmedPriority);
  // Keep both original final reads and the same start of the 30-minute window.
  for(let i=0;i<2;i++){
    const snapshot=await read();
    checkPreparation(snapshot);
    const priority=decidePriority(snapshot,{...context,now:time});
    if(!priority.allowed)return hold(priority);
    const observed=now(),tick=clock();
    requireValue(Number.isFinite(observed)&&observed>=lastWall&&
      Number.isFinite(tick)&&tick>=lastTick,'invalid_clock');
    requireValue(observed<time+MAX_WINDOW_MS&&tick-started<remaining,'preparation_expired');
    lastWall=observed;
    lastTick=tick;
  }
  const marker=source.action==='reserve_before_final_ci'
    ? '<!-- anytour-release-priority:v1 '+JSON.stringify({head:currentHead,base:currentBase,
        started_at:iso(time),expires_at:iso(time+MAX_WINDOW_MS),kind:'product'})+' -->':null;
  return {...source,marker,expectedBodySha256:digest(body),planOnly:true};
}
module.exports={parsePackage,gitPackagePlan,prepare};
if(require.main===module){
  const [pr,reviewedBase,reviewedHead,currentBase,currentHead,...extra]=process.argv.slice(2);
  if(extra.length||!/^[1-9]\d*$/.test(pr||'')){
    process.stderr.write('Usage: release_preparation.js PR REVIEWED_BASE REVIEWED_HEAD CURRENT_BASE CURRENT_HEAD\n');
    process.exitCode=1;
  }else prepare({prNumber:Number(pr),reviewedBase,reviewedHead,currentBase,currentHead,env:process.env,
    git:args=>execFileSync('git',['--no-replace-objects',...args],{encoding:'utf8',maxBuffer:16*1024*1024,stdio:['ignore','pipe','pipe']})})
    .then(plan=>{process.stdout.write(JSON.stringify(plan)+'\n');if(plan.action.startsWith('hold_'))process.exitCode=1;})
    .catch(error=>{process.stderr.write(String(error.code||'release_preparation_failed')+'\n');process.exitCode=1;});
}
