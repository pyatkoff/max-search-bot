# Manager3 read-only dialogues

The protected shell displays one ranked inbox. The first page contains at most 100 open AnyTour conversations, prioritizing overdue tasks and unassigned requests before recent activity. Search filters this page. Only the selected conversation can display its current, unexpired Ghost. A manager can explicitly insert a current Ghost into an empty local draft, edit and preview the reply. Manual edits, itinerary inputs, local trip names, the chosen trip and text selection are retained per conversation and channel in admitted memory across reads. Recheck restored text and prices against the latest question. Losing focus, hiding the workspace, losing admission or a failed read clears all drafts. No sending, generation, assignment, read receipts or server edits. Manager2 remains the working cabinet.

The optional local comparison covers one or two offers for the whole party with one shared checked bag. The manager enters verified accommodation, dates, both flights and a total including all mandatory charges, then confirms that baggage is included or enters its supplement for each direction. An unknown charge is not zero. Amounts are calculated in integer kopecks. The manager checks the earliest price expiry in local time and reviews free text separately. Changing conditions, leaving the editor, a changed conversation or expiry invalidates the confirmed quote. No prices are extracted from chat or fetched from a provider.

After a confirmed quote changes, the editor compares both full totals and marks changes to accommodation, flights, dates and baggage within that trip. The manager can preview just the new offers while keeping the written reply intact. Including the reply requires a fresh review. Another edit clears that confirmation. Common numeric forms of a retired total block combined preview until corrected. The comparison cannot validate prose, amounts in words, or the attribution of a price that still appears in another offer. Managers must check those themselves.

A manager can keep up to three separate trips for the same conversation. The current question remains in view. With multiple trips, the manager explicitly links it to each applicable trip before Ghost can be inserted there. The link is private to the current read and can be removed. Switching trips or changing the link clears the confirmed price, preview and any unedited insertion. The selected trip keeps its own manual answer, cursor and offers. Nothing infers the target of a date change or updates a different trip.

## Server admission

- `/manager3/` issues an identity-free redirect to `/manager/manager3-preview.php`. Only the latter receives the existing Secure/HttpOnly cookie scoped to `/manager/`. Never widen the cookie or start another session in /manager3/.
- The protected presentation checks the active account, the exact session ID, an explicit manager or admin role and current AnyTour membership on every request. The login spelling and historical private list do not grant access.
- Managers see only their own and eligible unassigned conversations, subject to current group and regional visibility. Task deadlines are scoped to their assignee. Admins retain the project overview. Session proofs include the role, and role changes require fresh admission.
- The HTML contains no account ID, CSRF, live transcript or private data. A direct template request is refused; the only protected presentation route rechecks the canonical session on each navigation/reload. Shared API permissions and CSRF remain unchanged. The static preview assets contain no privileged data.
- The admitted shell replaces its history URL with /manager3/; reload follows the server admission again. BFCache restoration triggers fresh admission. This is not a new identity or API boundary for future live data. The same-origin POST to /manager/manager3-read.php with action session returns only the current admitted identity, existing CSRF and a session binding. Each inbox and conversation POST validates both values and checks the current project, role, visibility and session again after reads. A tab never silently adopts another login. Losing focus clears visible data and the next refresh uses the original binding. Without a local event, a server-side revocation is detected on the next request.
- In bundled, v1 and v2 mode CORE owns reader.js and provides the default reader.css. The five passive modules ship as one SHA-256 addressed ES module. No customer data or credentials are embedded in the bundle. The CLI-only demo is a separate synthetic test fixture.

## Independent static resources

Bundled CSS/JS are pinned by SHA-256. The optional immutable registry uses private `max-search-bot-private-logs/manager3-ui-releases/` with its own `operation.lock` and `current` symlink. It never uses Manager2's path, pointer, manifest or lock. Runtime is read-only and never creates a directory, pointer or release. A missing pointer uses bundled assets; a present invalid/busy pointer refuses the preview. Versions use `<sha256(manifest.json)>-<sha256(base SHA)>`. The original `anytour.manager3-ui.v1` manifest has ordered keys schema, base and assets. It binds the 40-hex base and SHA-256 hashes of manager3.css and manager3.js in that order. Files and manifests are bounded and non-symlinked. Old valid immutable versions are readable by exact reference independently of current. A bundled request with a mismatching digest refuses rather than serving different bytes.

The existing publisher owns activation and rollback. Admission does not write to the private list, consume a grant, activate a UI pointer or change Manager2 permissions.

### Offline package preparation

The v1 package builder accepts a change to the existing regular file
`manager3/assets/manager3.css` alone. It includes the unchanged shell JavaScript.
A change to `manager3/manager3-inbox.css`, even together with the shell CSS,
requires CORE on a v1 installation because v1 cannot switch `reader.css`. PR test scope and
package eligibility are separate decisions.

Use a fresh local output directory outside the release registry. Supply full
commit IDs for the installed base and the candidate. Keep the receipt beside
the version directory. Recheck both IDs from the trusted release record when
verifying a prepared package.

```sh
python3 tools/manager3_ui_package.py prepare --repository . --base "$base" --source "$source" --output "$out"
python3 tools/manager3_ui_package.py verify --repository . --base "$base" --source "$source" --output "$out"
python3 -B tests/run_manager3_ui_package_regression.py
```

Verification compares the exact bytes and file set with Git. It confers no
release authority. The publisher still owns current-base validation, CI,
compatibility, revocation, locking, installation and rollback. Neither command
updates the active version.

### CSS-only v2 trial

The explicit `--styles` option accepts only modifications to the regular shell
stylesheet, inbox stylesheet or both. Each version contains both stylesheets.
The canonical compact JSON manifest uses ordered keys schema
(`anytour.manager3-ui.v2`), base, core and assets. The core hashes bind the
template, shell script and five reader modules. The asset hashes bind
`manager3.css` and `reader.css`. Both scripts come from CORE. The reader
resolves the style pair from one pointer under a shared lock. An incompatible
template or script refuses the page. Old CSS URLs stay bound to their own
version after a rollback.

```sh
python3 tools/manager3_ui_package.py prepare --styles --repository . --base "$base" --source "$source" --output "$out"
python3 tools/manager3_ui_package.py verify --styles --repository . --base "$base" --source "$source" --output "$out"
```

For an existing v2 package, use its trusted base, source and version plus a
local copy of its output including the receipt. Compare one proposed change
at a time.

```sh
python3 tools/manager3_ui_package.py verify --styles --repository . --base "$base" --source "$source" --output "$out" --current-version "$version" --next-styles "$next_source"
python3 tools/manager3_ui_package.py verify --styles --repository . --base "$base" --source "$source" --output "$out" --current-version "$version" --next-core "$next_core"
```

A style successor must descend from the active source and cannot silently
restore either modified stylesheet to its base bytes. The CORE comparison
requires unchanged loader and script contracts. The entire proposed CSS pair
must match the original or the active pair. Intentional rollbacks need separate
review. The comparison checks Git content, without observing the live pointer.

For an offline check across an intervening CORE update, append
`--after-core-styles "$next_source"` to the `verify --styles` command with
`--next-core`. The new CORE must descend from the active source and include
both active stylesheets unchanged. The next CSS diff is checked against that
CORE and cannot revert either active change to its original bytes.
`proposed_styles` describes a candidate only. The command keeps the original
receipt, never switches the active pointer and cannot attest to installation.

The current deployment workflow does not perform these checks. Before any
activation, the existing publisher must verify the installed reader supports
v2, recheck the trusted live snapshot, release permission and compatibility
under the shared installation protocol, and coordinate the CORE transition,
PHP cache invalidation and rollback. Keep v1 or bundled mode until then.

### Four-file interface v3 rehearsal

Run these commands from a trusted checkout on Linux with PHP 8.2. Use full
commit IDs and an unused local output directory.

```sh
python3 tools/manager3_ui_package.py prepare --interface --repository . --base "$BASE" --source "$SOURCE" --output "$OUT"
python3 tools/manager3_ui_package.py verify --interface --repository . --base "$BASE" --source "$SOURCE" --output "$OUT"
python3 tools/manager3_ui_preflight.py --interface --repository . --base "$BASE" --source "$SOURCE"
python3 -B tests/run_manager3_interface_regression.py
```

The source must descend from the installed base and change only existing
regular files among the two stylesheets, shell JS, manager3-inbox.mjs and
manager3-reader.mjs. The trusted PHP bundler takes all five reader modules
from that revision. The diff guard pins session, startup and transport to
the installed CORE. Template and service changes still require CORE.
One manifest binds both scripts and both stylesheets to the same version
and all twelve base files. Each JS change still requires review of data
handling, requests and session behavior and the applicable CI.

Preflight switches a disposable registry from bundled to v3 and back. It
compares all four restored responses and reopens the versioned links from
the previous page. Keep those immutable files for in-flight requests.
The active snapshot check rejects even a one-file change to the bound CORE.
The interface regression also loads two v3 packages on the same CORE.
It reads both sets of versioned URLs before and after restoring the first
version. This temporary test does not authorize an installation or adoption
by a different CORE.

The production workflow has no Manager3 switch or CORE compatibility hook.
Leave the registry inactive. The sole publisher must first coordinate both
operations under the installation protocol, recheck the currently authorized
version and any revocation, reconcile interrupted operations, and verify
the actual page and rollback before declaring independent delivery.

The read-only adapter in `tools/manager3_app_core.py` prepares the APP
inventory and the verified received switch before the installation window.
For the first bundled-to-v3 switch or its return, call `prepare_first_switch`
with the installed checkout. The sole publisher supplies independent fresh
installation and decision readers, including revocation, and holds the APP,
hotel catalogue, Manager2 and Manager3 locks. Use `capture` before reserving
the available slot and `check_reserved` on that same observation immediately
before changing the pointer. On its return value call `observe_result` after
the single change under the same locks. Its receipt covers local state only.
Verify the served page separately. Reject errors and reconcile an existing pending
operation separately. The adapter never reserves a slot, grants admission,
or changes a pointer. Exercise it with `python3 -B tests/run_manager3_app_core.py`.

## Verification

Run the PHP preview and prepared-reply regressions, node --test tests/manager3-*.test.mjs and the Manager3 shell Playwright suite on synthetic data. Check anonymous redirection, session changes, a revoked role, a delayed reply, no stale Ghost on conversation switch, and current asset hashes. Keep independent publication of Manager2 resources separate.
