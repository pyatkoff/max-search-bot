#!/usr/bin/env node
'use strict';

const fs = require('node:fs');
const { createHash } = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { isDeepStrictEqual } = require('node:util');

const OAUTH_PATHS = new Set([
  'manager/ai-oauth.php',
  'services/ManagerPreparationOAuth.php',
  'tests/run_manager_preparation_oauth_regression.php',
  'tests/visual/fixtures/oauth-consent.js',
  'tests/visual/manager-ai-draft.spec.js',
  'docs/MANAGER_PREPARED_REPLIES.md',
]);
const FIXTURE = 'tests/visual/fixtures/oauth-consent.js';
const DOCUMENT = 'docs/MANAGER_PREPARED_REPLIES.md';
const EDITOR_MANIFEST = 'modules/tour-selections/editor.json';
const PUBLIC_MANIFEST = 'modules/tour-selections/module.json';
// Explicit collector owners. These files are consumed by the selection page,
// its MV3 package and dedicated regressions, not by other workspace UI specs.
// Unknown adapters/helpers still require review; this is never a prefix match.
const TOUR_COLLECTOR_PATHS = new Set([
  'manager/tour-selection-collector.php',
  'manager/assets/tour-selection-collector.js',
  'manager/assets/tour-selection-collector.css',
  'services/ManagerTourSelectionImportDraft.php',
  'services/ManagerTourSelectionAnexImportDraft.php',
  'services/ManagerTourSelectionTourvisorImportDraft.php',
  'tests/run_manager_tour_collector_regression.php',
  'tests/run_manager_tour_collector_behavior_regression.js',
  'tests/support/manager-tour-collector.php',
  'tests/mysql/manager-tour-collector.php',
  'tests/visual/fixtures/selection-collector.js',
  'extensions/selection-collector/README.md',
  'extensions/selection-collector/manifest.json',
  'extensions/selection-collector/background.js',
  'extensions/selection-collector/bridge.js',
  'extensions/selection-collector/collector-client.js',
  'extensions/selection-collector/funsun.js',
  'extensions/selection-collector/content.js',
  'extensions/selection-collector/anex.js',
  'extensions/selection-collector/anex-content.js',
  'extensions/selection-collector/tourvisor.js',
  'extensions/selection-collector/tourvisor-content.js',
  'extensions/selection-collector/content.css',
  'extensions/selection-collector/popup.html',
  'extensions/selection-collector/popup.js',
  'extensions/selection-collector/popup.css',
  'extensions/selection-collector/price-adjustment.js',
  'extensions/selection-collector/build_package.py',
  'extensions/selection-collector/anytour-selection-collector.zip',
]);
// Shared auth, shell, bot callbacks/fixtures, migrations and CI files cannot
// select this scope. In particular the shared TourChoice draft stays excluded.
const TOUR_SELECTION_PATHS = new Set([
  ...TOUR_COLLECTOR_PATHS,
  // Content is checked against both Git revisions below. This is not an
  // exemption for changes to the package/host/backend compatibility contract.
  EDITOR_MANIFEST,
  // The standalone wrapper is rendered only by the selection fixture; that
  // fixture is imported only by the complete selection spec. Shared editor
  // host/auth/app helpers remain outside this exact reviewed dependency set.
  'modules/tour-selections/editor-tours.php',
  'tests/visual/fixtures/selection-private-editor.js',
  'manager/assets/workspace-v2-tour-selection.js',
  'manager/assets/workspace-v2-tour-selection.css',
  'manager/tour-selections-api.php',
  'manager/tour-selection-photo.php',
  'selection/index.php', 'selection/photo.php', 'selection/view.php', 'selection/selection.css',
  'services/ManagerTourSelectionService.php',
  'services/ManagerTourSelectionPublicationDraft.php',
  'services/ManagerTourSelectionDeliveryService.php',
  'services/ManagerTourSelectionShareService.php',
  'services/TourSelectionPhotoStore.php',
  'tests/run_manager_tour_selection_regression.php',
  'tests/run_manager_tour_delivery_regression.php',
  'tests/run_manager_tour_share_regression.php',
  'tests/support/manager-tour-selection.php',
  'tests/visual/manager-tour-selection.spec.js',
  'docs/MANAGER_TOUR_SELECTIONS.md',
]);
const TOUR_DOCUMENTS = new Set(['docs/MANAGER_TOUR_SELECTIONS.md', 'extensions/selection-collector/README.md']);
const TOUR_CI_PROOF_PATHS = new Set([
  'tools/ci_change_scope.js', 'tools/verify_tour_selection_browser_report.js',
  'tools/manager2_visual_shards.js',
  '.github/workflows/ci-change-scope.yml', '.github/workflows/workspace-v2-visual-qa.yml',
]);
const HOTEL_DATA_DIR = 'knowledge/hotels/';
const HOTEL_INDEX = 'catalogue.json';
const HOTEL_SHARD = /^(?:manifest|manifest-[0-9]{4})\.json$/;
const HOTEL_BUNDLE = /^anytour-[1-9][0-9]{0,8}-[a-z0-9]+(?:-[a-z0-9]+)*\.json$/;
const HOTEL_CI_PROOF_PATHS = new Set([
  'tools/ci_change_scope.js', '.github/workflows/ci-change-scope.yml',
  '.github/workflows/regression-tests.yml', '.github/workflows/deploy.yml',
  'tests/hotel_catalogue_checks.php', 'tools/deploy_hotel_catalogue_scope.js',
  'tools/check_hotel_catalogue_scope.sh',
]);

const TELEGRAM_PUBLIC_OBSERVER_PATHS = new Set([
  'tools/verify_ranked_telegram_public.php',
  'tests/ranked_telegram_public_cases.php',
]);

function telegramPublicObserverOnly(changes) {
  if (!Array.isArray(changes) || changes.length === 0) return false;
  const paths = new Set();
  return changes.every(change => {
    if (!TELEGRAM_PUBLIC_OBSERVER_PATHS.has(change?.path) || paths.has(change.path) ||
        change.status !== 'M' || change.oldMode !== '100644' ||
        change.newMode !== '100644' || change.previousPath !== undefined) return false;
    paths.add(change.path);
    return true;
  });
}

// Classify only a positive, bounded append. The ordinary reader in the
// mandatory data job verifies Git pins, duplicate identities and every bundle.
function hotelCatalogueAddition(changes, read) {
  if (!Array.isArray(changes) || changes.length < 3) return false;
  const files = new Map();
  for (const change of changes) {
    if (!change || typeof change.path !== 'string' || !change.path.startsWith(HOTEL_DATA_DIR) ||
        change.previousPath !== undefined || change.newMode !== '100644') return false;
    const name = change.path.slice(HOTEL_DATA_DIR.length);
    if (files.has(name)) return false;
    if (change.status === 'M' && change.oldMode === '100644') {
      if (name !== HOTEL_INDEX && !HOTEL_SHARD.test(name)) return false;
    } else if (change.status === 'A' && change.oldMode === '000000') {
      if (!HOTEL_BUNDLE.test(name) && (!HOTEL_SHARD.test(name) || name === 'manifest.json')) return false;
    } else return false;
    files.set(name, change.status);
  }
  if (files.get(HOTEL_INDEX) !== 'M') return false;
  const bundles = [...files.keys()].filter(name => HOTEL_BUNDLE.test(name));
  if (!bundles.length) return false;

  try {
    const readJson = (side, name, limit) => {
      const bytes = read(side, HOTEL_DATA_DIR + name);
      if (typeof bytes !== 'string' || Buffer.byteLength(bytes) > limit) throw new Error('invalid_hotel_data');
      return JSON.parse(bytes);
    };
    const before = readJson('base', HOTEL_INDEX, 16384);
    const after = readJson('head', HOTEL_INDEX, 16384);
    const indexFiles = index => {
      if (!index || !isDeepStrictEqual(Object.keys(index).sort(), ['project_key','schema_version','shards']) ||
          index.project_key !== 'anytour' || index.schema_version !== 'hotel_catalogue_v1' ||
          !Array.isArray(index.shards) || index.shards.length < 1 || index.shards.length > 32) {
        throw new Error('invalid_catalogue_index');
      }
      const pins = new Map();
      for (const [position, shard] of index.shards.entries()) {
        if (!shard || !isDeepStrictEqual(Object.keys(shard).sort(), ['file','git_blob_sha']) ||
            typeof shard.file !== 'string' ||
            (position === 0 ? shard.file !== 'manifest.json' : !/^manifest-[0-9]{4}\.json$/.test(shard.file)) ||
            typeof shard.git_blob_sha !== 'string' || !/^[a-f0-9]{40}$/.test(shard.git_blob_sha) ||
            pins.has(shard.file)) throw new Error('invalid_catalogue_pin');
        pins.set(shard.file, shard.git_blob_sha);
      }
      return pins;
    };
    const previousPins = indexFiles(before);
    const newPins = indexFiles(after);
    if (!isDeepStrictEqual([...newPins.keys()].slice(0, previousPins.size), [...previousPins.keys()])) return false;

    const touchedShards = new Set();
    const referencedBundles = [];
    for (const [name, pin] of newPins) {
      const previousPin = previousPins.get(name);
      if (pin === previousPin) continue;
      if (files.get(name) !== (previousPin === undefined ? 'A' : 'M')) return false;
      touchedShards.add(name);
      const next = readJson('head', name, 65536);
      if (!next || !isDeepStrictEqual(Object.keys(next).sort(), ['bindings','project_key','schema_version','version']) ||
          next.schema_version !== 1 || next.project_key !== 'anytour' || typeof next.version !== 'string' ||
          !Array.isArray(next.bindings) || next.bindings.length > 32) return false;
      const prior = previousPin === undefined ? [] : readJson('base', name, 65536).bindings;
      if (!Array.isArray(prior) || next.bindings.length <= prior.length ||
          !isDeepStrictEqual(next.bindings.slice(0, prior.length), prior)) return false;
      for (const entry of next.bindings.slice(prior.length)) {
        const file = entry?.bundle_file;
        if (typeof file !== 'string' || !HOTEL_BUNDLE.test(file) || files.get(file) !== 'A') return false;
        referencedBundles.push(file);
      }
    }
    const writtenShards = [...files.keys()].filter(name => HOTEL_SHARD.test(name));
    return writtenShards.length === touchedShards.size &&
      writtenShards.every(name => touchedShards.has(name)) &&
      isDeepStrictEqual(referencedBundles.sort(), bundles.sort());
  } catch (_) { return false; }
}

const full = reason => ({ mode: 'full', reason });
const regular = mode => mode === '100644' || mode === '100755';

// Optional modes are supplied by the CLI's raw diff, never inferred from disk.
function classifyChanges(changes) {
  if (!Array.isArray(changes) || changes.length === 0) return full('empty_changes');
  const tour = changes.every(change => change && TOUR_SELECTION_PATHS.has(change.path));
  const paths = tour ? TOUR_SELECTION_PATHS : OAUTH_PATHS;
  let hasCode = false;
  for (const change of changes) {
    if (!change || !paths.has(change.path)) return full('outside_reviewed_allowlist');
    if (change.previousPath !== undefined) return full('rename_or_copy');
    const collectorAddition = tour && change.status === 'A' && TOUR_COLLECTOR_PATHS.has(change.path);
    if (change.status !== 'M' && !collectorAddition && !(change.status === 'A' && !tour && change.path === FIXTURE)) {
      return full('unsupported_change_status');
    }
    // Only these exact reviewed collector paths may be introduced, with real
    // Git addition modes. Do not grant a generic component/new-file exception.
    if (collectorAddition && (change.oldMode !== '000000' || change.newMode !== '100644')) {
      return full('unreviewed_component_addition_mode');
    }
    const hasModes = change.oldMode !== undefined || change.newMode !== undefined;
    if (hasModes) {
      if (!regular(change.newMode)) return full('non_regular_file');
      if (change.status === 'M' && change.oldMode !== change.newMode) return full('file_mode_change');
      if (change.status === 'A' && change.oldMode !== '000000') return full('invalid_addition_mode');
    }
    if (!(tour ? TOUR_DOCUMENTS.has(change.path) : change.path === DOCUMENT)) hasCode = true;
  }
  return hasCode ? { mode: tour ? 'tour-selection' : 'oauth', reason: tour ? 'bounded_tour_selection_changes' : 'bounded_oauth_changes' } : full('documentation_only');
}

function parseRawDiff(raw) {
  if (raw === '') return [];
  if (!raw.endsWith('\0')) throw new Error('unterminated_diff');
  const fields = raw.slice(0, -1).split('\0');
  const changes = [];
  for (let i = 0; i < fields.length;) {
    const header = /^:(\d{6}) (\d{6}) [a-f0-9]{40,64} [a-f0-9]{40,64} ([A-Z](?:\d+)?)$/.exec(fields[i++]);
    if (!header || i >= fields.length || fields[i] === '') throw new Error('invalid_raw_diff');
    const change = { oldMode: header[1], newMode: header[2], status: header[3], path: fields[i++] };
    if (/^[RC]/.test(change.status)) {
      if (i >= fields.length || fields[i] === '') throw new Error('invalid_rename_diff');
      change.previousPath = change.path;
      change.path = fields[i++];
    }
    changes.push(change);
  }
  return changes;
}

// The shared AI spec may only append or edit its isolated native-consent loop.
function oauthSpecOnlyChange(baseSource, headSource) {
  function split(source) {
    if (typeof source !== 'string') return null;
    const importLine = "const {startOAuthFixture}=require('./fixtures/oauth-consent');";
    const lines = source.split('\n');
    if (lines.filter(line => line === importLine).length > 1) return null;
    source = lines.filter(line => line !== importLine).join('\n');
    const markers = [...source.matchAll(/^for\(const choice of /gm)];
    if (markers.length === 0) return { prefix: source.trimEnd(), hasOAuth: false };
    if (markers.length !== 1) return null;
    const offset = markers[0].index;
    const block = source.slice(offset).trimEnd();
    const header = block.split('\n')[0];
    if (!header.includes("])test('OAuth native '") || !block.endsWith('});') ||
        (block.match(/\btest\s*\(/g) || []).length !== 1 || /\btest\s*\.\s*(?:skip|fixme|only)\b/.test(block)) return null;
    return { prefix: source.slice(0, offset).trimEnd(), hasOAuth: true };
  }
  const base = split(baseSource), head = split(headSource);
  return !!(base && head && head.hasOAuth && base.prefix === head.prefix);
}

function manifestVersionOnlyChange(baseSource, headSource, expectedName, expectedContract) {
  try {
    const base = JSON.parse(baseSource), head = JSON.parse(headSource);
    const record = value => value !== null && typeof value === 'object' && !Array.isArray(value);
    const keys = ['backend_inputs', 'contract', 'files', 'name', 'schema', 'version'];
    const valid = value => record(value) && isDeepStrictEqual(Object.keys(value).sort(), keys) &&
      value.schema === 1 && value.name === expectedName &&
      value.contract === expectedContract &&
      typeof value.version === 'string' && value.version === value.version.trim() &&
      /^[0-9]+\.[0-9]+\.[0-9]+$/.test(value.version) &&
      record(value.files) && Object.keys(value.files).length > 0 &&
      Object.values(value.files).every(path => typeof path === 'string' && path.length > 0) &&
      Array.isArray(value.backend_inputs) && value.backend_inputs.length > 0 &&
      value.backend_inputs.every(path => typeof path === 'string' && path.length > 0) &&
      new Set(value.backend_inputs).size === value.backend_inputs.length;
    // Compare parsed content so harmless key ordering is not a dependency.
    // Every non-version field, including nested arrays and package paths,
    // must remain identical. Malformed or future contracts fall back to full.
    return valid(base) && valid(head) && base.version !== head.version &&
      isDeepStrictEqual({ ...base, version: head.version }, head);
  } catch (_) { return false; }
}

function editorManifestVersionOnlyChange(baseSource, headSource) {
  return manifestVersionOnlyChange(baseSource, headSource,
    'anytour-selection-editor', 'tour-selection-editor-host-v1');
}

function publicManifestVersionOnlyChange(baseSource, headSource) {
  return manifestVersionOnlyChange(baseSource, headSource,
    'anytour-selection-public', 'selection-php-view-v1');
}

// A public package version may accompany an already audited component change.
// It is NOT a new standalone scope owner: the companion must still trigger the
// existing two-engine selection workflow. Metadata-only, unknown and mixed
// changes therefore retain full coverage; package/host gates remain unchanged.
function classifySelectionCompanionChanges(changes, readManifest) {
  if (!Array.isArray(changes)) return classifyChanges(changes);
  const manifests = changes.filter(change => change?.path === PUBLIC_MANIFEST);
  if (!manifests.length) return classifyChanges(changes);
  if (manifests.length !== 1 || manifests[0].status !== 'M' ||
      manifests[0].previousPath !== undefined ||
      manifests[0].oldMode !== '100644' || manifests[0].newMode !== '100644') {
    return full('public_manifest_not_regular_modification');
  }
  const result = classifyChanges(changes.filter(change => change?.path !== PUBLIC_MANIFEST));
  if (result.mode !== 'tour-selection') return full('public_manifest_without_audited_component');
  try {
    const [baseSource, headSource] = readManifest();
    if (!publicManifestVersionOnlyChange(baseSource, headSource)) {
      return full('public_manifest_contract_changed');
    }
  } catch (_) { return full('public_manifest_unavailable'); }
  return { ...result, reason: 'bounded_tour_selection_with_public_version' };
}

// Backend coverage may narrow only after the existing component and manifest
// checks have passed. CSS cannot change PHP/SQL owners; the full component
// browser and package/host gates still test its actual interface effects.
function selectionStyleOnlyChanges(changes) {
  const styles = new Set([
    'manager/assets/workspace-v2-tour-selection.css',
    'selection/selection.css',
  ]);
  const companions = new Set([
    EDITOR_MANIFEST, PUBLIC_MANIFEST, 'tests/visual/manager-tour-selection.spec.js',
  ]);
  return Array.isArray(changes) && changes.some(change => styles.has(change?.path)) &&
    changes.every(change => change && change.status === 'M' &&
      change.previousPath === undefined && change.oldMode === '100644' &&
      change.newMode === '100644' && (styles.has(change.path) || companions.has(change.path)));
}

// The booking stylesheet changes browser layout, not PHP/SQL implementation.
// Keep full browser mode; no companion file or directory-wide CSS exemption.
function workspaceStyleOnlyChanges(changes) {
  if (!Array.isArray(changes) || changes.length !== 1) return false;
  const change = changes[0];
  return !!change && change.path === 'manager/assets/workspace-v2-tour-choices.css' &&
    change.status === 'M' && change.previousPath === undefined &&
    change.oldMode === '100644' && change.newMode === '100644';
}

// The only initial fast visual profile is an existing prose-only Manager
// architecture document that currently matches the broad manager/** trigger.
// No directory-wide exemption for PHP, tests, instructions or unknown paths.
function visualDocumentationOnly(changes) {
  return Array.isArray(changes) && changes.length === 1 &&
    changes[0]?.path === 'manager/ARCHITECTURE.md' &&
    changes[0].status === 'M' && changes[0].oldMode === '100644' &&
    changes[0].newMode === '100644' && changes[0].previousPath === undefined;
}

function selectScope(env = process.env) {
  if (env.GITHUB_EVENT_NAME !== 'pull_request') return full('not_pull_request');
  if (!env.GITHUB_EVENT_PATH) return full('missing_event_path');
  let event;
  try { event = JSON.parse(fs.readFileSync(env.GITHUB_EVENT_PATH, 'utf8')); }
  catch (_) { return full('invalid_event'); }
  const base = event?.pull_request?.base?.sha;
  const head = event?.pull_request?.head?.sha;
  if (typeof base !== 'string' || typeof head !== 'string' ||
      !/^[a-f0-9]{40}$/i.test(base) || !/^[a-f0-9]{40}$/i.test(head)) return full('invalid_commit_sha');
  try {
    const git = args => execFileSync('git', args, { encoding: 'utf8', maxBuffer: 16 * 1024 * 1024, stdio: ['ignore', 'pipe', 'pipe'] });
    for (const sha of [base, head]) {
      if (git(['rev-parse', '--verify', `${sha}^{commit}`]).trim().toLowerCase() !== sha.toLowerCase()) {
        return full('invalid_commit_ref');
      }
    }
    // Protect-main requires the current event base to be an ancestor of the
    // PR head. A known stale branch cannot merge even after a green test-merge;
    // reject it before scheduling expensive scopes, never mark it successful.
    try { git(['merge-base', '--is-ancestor', base, head]); }
    catch (error) {
      if (error.status === 1) return { ...full('base_not_in_head'), blocked: true };
      throw error;
    }
    // The checkout already fetches origin/main. A saved PR event may predate
    // that snapshot even though its old base is still an ancestor of the head.
    // Reject only proven forward movement, not an old/divergent local ref.
    const baseRef = event?.pull_request?.base?.ref;
    let snapshotFallback;
    if (baseRef !== undefined) {
      if (baseRef !== 'main') snapshotFallback = 'unsupported_base_ref';
      else {
        let fetchedMain;
        try {
          fetchedMain = git(['rev-parse', '--verify', 'refs/remotes/origin/main']).trim().toLowerCase();
          if (!/^[a-f0-9]{40}$/.test(fetchedMain) ||
              git(['rev-parse', '--verify', `${fetchedMain}^{commit}`]).trim().toLowerCase() !== fetchedMain) {
            snapshotFallback = 'base_snapshot_unavailable';
          }
        } catch (_) { snapshotFallback = 'base_snapshot_unavailable'; }
        if (!snapshotFallback && fetchedMain !== base.toLowerCase()) {
          try { git(['merge-base', '--is-ancestor', base, fetchedMain]); }
          catch (error) {
            snapshotFallback = error.status === 1 ? 'base_snapshot_not_ahead' : 'base_snapshot_unavailable';
          }
          if (!snapshotFallback) return { ...full('event_base_superseded'), blocked: true };
        }
      }
    }
    const rawDiff = git(['diff', '--raw', '-z', '--no-renames', '--no-abbrev', base, head]);
    const changes = parseRawDiff(rawDiff);
    // A forced full result still commissions changed CI rules from this diff.
    const result = snapshotFallback ? full(snapshotFallback) : classifySelectionCompanionChanges(changes, () => [
      git(['show', `${base}:${PUBLIC_MANIFEST}`]), git(['show', `${head}:${PUBLIC_MANIFEST}`])
    ]);
    const browserSpec = 'tests/visual/manager-ai-draft.spec.js';
    if (result.mode === 'oauth' && changes.some(change => change.path === browserSpec) &&
        !oauthSpecOnlyChange(git(['show', `${base}:${browserSpec}`]), git(['show', `${head}:${browserSpec}`]))) {
      return full('shared_browser_spec_changed');
    }
    if (result.mode === 'tour-selection' && changes.some(change => change.path === EDITOR_MANIFEST) &&
        !editorManifestVersionOnlyChange(git(['show', `${base}:${EDITOR_MANIFEST}`]), git(['show', `${head}:${EDITOR_MANIFEST}`]))) {
      return full('editor_manifest_contract_changed');
    }
    // CI-rule edits retain full coverage AND exercise the new scoped runner.
    // Ordinary full changes do not pay for this additional commissioning proof.
    const workspaceStyle = !snapshotFallback && result.mode === 'full' && workspaceStyleOnlyChanges(changes);
    const hotelData = !snapshotFallback && baseRef === 'main' && result.mode === 'full' &&
      hotelCatalogueAddition(changes, (side, file) => git(['show', `${side === 'base' ? base : head}:${file}`]));
    const telegramObserver = !snapshotFallback && baseRef === 'main' && result.mode === 'full' &&
      telegramPublicObserverOnly(changes);
    // The checked tree must match the exact current-base PR head. Missing,
    // manual, stale, mixed or policy-changing inputs never get a fast profile.
    let visualProof = null;
    if (!snapshotFallback && baseRef === 'main' && result.mode === 'full' &&
        visualDocumentationOnly(changes)) {
      const tested = env.GITHUB_SHA;
      if (typeof tested === 'string' && /^[a-f0-9]{40}$/.test(tested) &&
          git(['rev-parse', '--verify', tested + '^{commit}']).trim() === tested &&
          git(['rev-parse', tested + '^{tree}']).trim() === git(['rev-parse', head + '^{tree}']).trim()) {
        visualProof = { base, head, tested,
          diffSha256: createHash('sha256').update(rawDiff).digest('hex') };
      }
    }
    return { ...result,
      ...(visualProof ? { visual: 'documentation-only', visualProof } : {}),
      reason: telegramObserver ? 'bounded_telegram_public_observer' : hotelData ? 'bounded_hotel_catalogue_addition' : workspaceStyle ? 'bounded_workspace_style_only' : result.reason,
      backend: result.mode === 'tour-selection' && selectionStyleOnlyChanges(changes) ? 'selection-style' :
        workspaceStyle ? 'workspace-style' : hotelData ? 'hotel-catalogue-data' :
        telegramObserver ? 'telegram-public-observer' : 'full',
      proveTourSelection: result.mode === 'full' && changes.some(change => TOUR_CI_PROOF_PATHS.has(change.path)),
      proveHotelCatalogue: result.mode === 'full' && changes.some(change => HOTEL_CI_PROOF_PATHS.has(change.path)) };
  } catch (_) { return full('diff_unavailable'); }
}

if (require.main === module) {
  const result = selectScope();
  if (result.blocked) {
    // No mode output: dependent jobs must not turn a blocked PR into a skip/pass.
    process.stderr.write(result.reason === 'event_base_superseded'
      ? 'PR event base predates the fetched main; refresh the current-base PR event before final CI.\n'
      : 'PR branch is behind its event base; integrate the current main before final CI.\n');
    process.exitCode = 1;
  } else if (process.env.GITHUB_OUTPUT) {
    fs.appendFileSync(process.env.GITHUB_OUTPUT, `mode=${result.mode}\ntour-proof=${result.proveTourSelection === true}\nhotel-proof=${result.proveHotelCatalogue === true}\n`);
  }
  process.stdout.write(`${JSON.stringify(result)}\n`);
}

module.exports = { TOUR_SELECTION_PATHS, classifyChanges, parseRawDiff, oauthSpecOnlyChange, editorManifestVersionOnlyChange, publicManifestVersionOnlyChange, classifySelectionCompanionChanges, selectionStyleOnlyChanges, workspaceStyleOnlyChanges, hotelCatalogueAddition, telegramPublicObserverOnly, visualDocumentationOnly, selectScope };
