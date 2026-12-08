// Review-only decision vectors. Run with node tests/release_isolation_contract_vectors.mjs.
// This executable model performs no I/O beyond the final count. Production
// adapters must authenticate the evidence represented here before using it.

function pathWithin(path, claim) {
  return claim.endsWith('/') ? path.startsWith(claim) && path.length > claim.length : path === claim;
}

function sourceAdmission({task, review, changed, foreignClaims, base, head, tree}) {
  if (
    !base || !head || !tree || !task.owner || !task.claimId ||
    task.base !== base || review.base !== base || review.head !== head || review.tree !== tree ||
    !review.actor || review.actor === task.owner || !review.run || !review.approved
  ) return 'hold_review';
  if (!changed.length) return 'hold_empty_diff';
  for (const {path, mode} of changed) {
    if (
      !path || path.startsWith('/') || path.includes('\\') ||
      path.split('/').some(part => part === '' || part === '.' || part === '..') ||
      !['100644', '100755'].includes(mode) ||
      !task.owns.some(claim => pathWithin(path, claim))
    ) return 'hold_scope';
    if (foreignClaims.some(claim => pathWithin(path, claim))) return 'hold_conflict';
  }
  return 'ready_for_required_ci';
}

function writerAdmission(now, intent, server) {
  if (!intent.id || !intent.allowed || !server.authorityValid || intent.expiresAt <= now) {
    return 'hold_authority';
  }
  if (server.previousOutcome !== 'none') return 'read_original_operation';
  if (!server.mutexHeld) return 'wait_existing_mutex';
  if (!server.installedProof || !server.actualApp || server.actualApp !== server.acceptedApp) {
    return 'hold_application_provenance';
  }
  if (
    server.sharedTransition !== 'stable' ||
    !intent.contract || intent.contract !== server.contract ||
    !intent.packageSeal || intent.packageSeal !== server.packageSeal
  ) return 'hold_compatibility';
  if (!intent.targetVersion || intent.targetVersion !== server.targetVersion) return 'hold_cas';
  // APP CI and terminal metadata do not authorize a write and do not veto
  // a proved, stable runtime. The first pilot stays on accepted physical APP.
  return 'ready_existing_writer';
}

function releaseGraph({legacyGate, currentGate, appleJob, requiredResults}) {
  if (requiredResults.some(result => result !== 'success') || !requiredResults.length) {
    return 'hold_required_checks';
  }
  if (
    legacyGate === 'Require the complete deployment verification' &&
    currentGate === null && appleJob === null
  ) return 'legacy_receipt';
  if (
    legacyGate === null &&
    currentGate === 'Require the complete deployment verification with AppleService39' &&
    appleJob === 'success'
  ) return 'parallel_receipt';
  return 'hold_release_receipt';
}

function recovery({identityMatches, nativeState, installedProof, readback, expired}) {
  if (!identityMatches) return 'attention_conflict';
  if (readback === 'terminal') return 'reuse_terminal';
  if (readback === 'durable_effect') return 'reconcile_original_metadata';
  if (nativeState === 'installed' && installedProof && readback === 'preinstall_complete') {
    return 'continue_original_checks';
  }
  if (nativeState === 'not_started' && readback === 'proved_no_effect' && !expired) {
    return 'eligible_original_attempt';
  }
  return 'attention_original_owner';
}

let passed = 0;
function check(name, actual, expected) {
  if (actual !== expected) throw new Error(name + ': expected ' + expected + ', got ' + actual);
  passed++;
}

const claim = {claimId: 'source-1', owner: 'writer-1', base: 'base-1', owns: ['manager2/assets/']};
const review = {actor: 'reviewer-1', run: 'review-run-1', approved: true,
  base: 'base-1', head: 'head-1', tree: 'effective-tree-1'};
const change = {path: 'manager2/assets/manager2.css', mode: '100644'};
const source = {task: claim, review, changed: [change], foreignClaims: [],
  base: review.base, head: review.head, tree: review.tree};
check('separate worktrees with disjoint paths prepare independently',
  sourceAdmission({...source, foreignClaims: ['resources/appleservice39-pilot-entries.json']}),
  'ready_for_required_ci');
check('another source claim on this file holds this PR',
  sourceAdmission({...source, foreignClaims: [change.path]}), 'hold_conflict');
check('old base holds the prior review', sourceAdmission({...source, base: 'base-2'}), 'hold_review');
check('old integration tree holds the prior review',
  sourceAdmission({...source, tree: 'effective-tree-2'}), 'hold_review');
check('writer cannot accept own output',
  sourceAdmission({...source, review: {...review, actor: claim.owner}}), 'hold_review');
check('missing accepted review holds',
  sourceAdmission({...source, review: {...review, approved: false}}), 'hold_review');
check('force-push requires matching head',
  sourceAdmission({...source, head: 'head-2'}), 'hold_review');
check('rename checks both endpoints',
  sourceAdmission({...source, changed: [change, {path: 'services/Session.php', mode: '100644'}]}),
  'hold_scope');
check('symlink cannot pass an asset profile',
  sourceAdmission({...source, changed: [{...change, mode: '120000'}]}), 'hold_scope');
check('dot segments cannot escape claimed tree',
  sourceAdmission({...source, changed: [{...change, path: 'manager2/assets/../secrets.php'}]}),
  'hold_scope');
check('sibling prefix is independent',
  sourceAdmission({...source, foreignClaims: ['manager2/assets-other/']}), 'ready_for_required_ci');

const intent = {id: 'receipt-1', allowed: true, expiresAt: 120, targetVersion: 'post-before',
  packageSeal: 'release-seal', contract: 'editor-route-schema-1'};
const stable = {authorityValid: true, installedProof: true, acceptedApp: 'app-A',
  actualApp: 'app-A', sharedTransition: 'stable', packageSeal: intent.packageSeal,
  contract: intent.contract, targetVersion: intent.targetVersion, mutexHeld: true,
  previousOutcome: 'none'};
check('APP checks can run during eligible PRICE write',
  writerAdmission(100, intent, {...stable, appChecks: 'running'}), 'ready_existing_writer');
check('APP closer can wait while the physical APP remains accepted',
  writerAdmission(100, intent, {...stable, appTerminal: 'pending'}), 'ready_existing_writer');
check('only current holder enters the existing writer',
  writerAdmission(100, intent, {...stable, mutexHeld: false}), 'wait_existing_mutex');
check('revocation after queuing takes precedence over lock',
  writerAdmission(100, intent, {...stable, authorityValid: false}), 'hold_authority');
check('expired permit holds',
  writerAdmission(120, intent, stable), 'hold_authority');
check('split checkout and migrations do not admit an operation between stages',
  writerAdmission(100, intent, {...stable, sharedTransition: 'migrations_pending'}),
  'hold_compatibility');
check('partial installed evidence holds',
  writerAdmission(100, intent, {...stable, installedProof: false}), 'hold_application_provenance');
check('different physical APP holds in the first pilot',
  writerAdmission(100, intent, {...stable, actualApp: 'app-candidate'}), 'hold_application_provenance');
check('changed editor dependency holds',
  writerAdmission(100, intent, {...stable, contract: 'editor-route-schema-2'}), 'hold_compatibility');
check('different package bytes hold',
  writerAdmission(100, intent, {...stable, packageSeal: 'wrong-package'}), 'hold_compatibility');
check('edit between preparation and write loses CAS',
  writerAdmission(100, intent, {...stable, targetVersion: 'post-edited'}), 'hold_cas');
check('same attempt with lost response calls original readback',
  writerAdmission(100, intent, {...stable, previousOutcome: 'unknown'}), 'read_original_operation');
check('already completed attempt never edits again',
  writerAdmission(100, intent, {...stable, previousOutcome: 'completed'}), 'read_original_operation');

const graph = {legacyGate: null, currentGate: 'Require the complete deployment verification with AppleService39',
  appleJob: 'success', requiredResults: ['success', 'success', 'success', 'success']};
const legacy = {...graph, legacyGate: 'Require the complete deployment verification',
  currentGate: null, appleJob: null};
check('historical release matches its old explicit step', releaseGraph(legacy), 'legacy_receipt');
check('parallel release requires the new known step and successful job',
  releaseGraph(graph), 'parallel_receipt');
check('missing graph is not a historical receipt',
  releaseGraph({...legacy, legacyGate: null}), 'hold_release_receipt');
check('unknown old install step is not a historical receipt',
  releaseGraph({...legacy, legacyGate: 'Original required install gate'}), 'hold_release_receipt');
check('mixed graph cannot impersonate a legacy release',
  releaseGraph({...legacy, appleJob: 'success'}), 'hold_release_receipt');
for (const appleJob of [null, 'skipped', 'failure', 'cancelled']) {
  check('parallel AppleService39 proof required for ' + appleJob,
    releaseGraph({...graph, appleJob}), 'hold_release_receipt');
}
check('other required job still blocks',
  releaseGraph({...graph, requiredResults: ['success', 'skipped']}), 'hold_required_checks');

const attempt = {identityMatches: true, nativeState: 'installed', installedProof: true,
  readback: 'preinstall_complete', expired: false};
check('installed APP resumes only original incomplete checks',
  recovery(attempt), 'continue_original_checks');
check('persisted terminal after response loss forbids repeat',
  recovery({...attempt, readback: 'terminal'}), 'reuse_terminal');
check('effect observed after response loss only reconciles metadata',
  recovery({...attempt, readback: 'durable_effect'}), 'reconcile_original_metadata');
check('elapsed time cannot free an unknown attempt',
  recovery({...attempt, readback: 'unknown', expired: true}), 'attention_original_owner');
check('different operation or owner retains original slot',
  recovery({...attempt, identityMatches: false, readback: 'terminal'}), 'attention_conflict');
check('proved unstarted operation can remain eligible',
  recovery({...attempt, nativeState: 'not_started', readback: 'proved_no_effect'}),
  'eligible_original_attempt');
check('absence of an artifact alone is not proof of no effect',
  recovery({...attempt, nativeState: 'not_started', readback: 'missing'}),
  'attention_original_owner');
check('expired authority cannot restart a proven unstarted operation',
  recovery({...attempt, nativeState: 'not_started', readback: 'proved_no_effect', expired: true}),
  'attention_original_owner');

console.log('PASS ' + passed + ' release isolation decision vectors');
