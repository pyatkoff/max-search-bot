# Manager3 read-only dialogues

The protected shell displays one ranked inbox. The first page contains at most 100 open AnyTour conversations, prioritizing overdue tasks and unassigned requests before recent activity. Search filters this page. Only the selected conversation can display its current, unexpired Ghost. No sending, generation, assignment, read receipts or editing. Manager2 remains the working cabinet.

## Server admission

- `/manager3/` issues an identity-free redirect to `/manager/manager3-preview.php`. Only the latter receives the existing Secure/HttpOnly cookie scoped to `/manager/`. Never widen the cookie or start another session in /manager3/.
- The protected presentation checks the active account, the exact session ID, the admin role and current AnyTour membership on every request. The login spelling and historical private list do not grant access.
- The HTML contains no account ID, CSRF, live transcript or private data. A direct template request is refused; the only protected presentation route rechecks the canonical session on each navigation/reload. Shared API permissions and CSRF remain unchanged. The static preview assets contain no privileged data.
- The admitted shell replaces its history URL with /manager3/; reload follows the server admission again. BFCache restoration triggers fresh admission. This is not a new identity or API boundary for future live data. The same-origin POST to /manager/manager3-read.php with action session returns only the current admin identity, existing CSRF and a session binding. Each inbox and conversation POST validates both values and checks the current project, role, visibility and session again after reads. A tab never silently adopts another login. Losing focus clears visible data and the next refresh uses the original binding. Without a local event, a server-side revocation is detected on the next request.
- reader.js and reader.css are part of CORE. The five passive modules ship as one SHA-256 addressed ES module. No customer data or credentials are embedded in the bundle. The CLI-only demo is a separate synthetic test fixture.

## Independent static resources

Bundled CSS/JS are pinned by SHA-256. The optional immutable registry uses private `max-search-bot-private-logs/manager3-ui-releases/` with its own `operation.lock` and `current` symlink. It never uses Manager2's path, pointer, manifest or lock. Runtime is read-only and never creates a directory, pointer or release. A missing pointer uses bundled assets; a present invalid/busy pointer refuses the preview. Versions are `<sha256(manifest.json)>-<sha256(base SHA)>`; manifests use exact keys schema, base, assets, schema `anytour.manager3-ui.v1`, 40-hex base and assets in order manager3.css, manager3.js with their SHA-256. Files and manifests are bounded and non-symlinked. Old valid immutable versions are readable by exact reference independently of current. A bundled request with a mismatching digest refuses rather than serving different bytes.

The existing publisher owns activation and rollback. Admission does not write to the private list, consume a grant, activate a UI pointer or change Manager2 permissions.

### Offline package preparation

The v1 package builder accepts a change to the existing regular file
`manager3/assets/manager3.css` alone. It includes the unchanged shell JavaScript.
A change to `manager3/manager3-inbox.css`, even together with the shell CSS,
still needs CORE because v1 cannot switch `reader.css`. PR test scope and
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

## Verification

Run the PHP preview and prepared-reply regressions, node --test tests/manager3-*.test.mjs and the Manager3 shell Playwright suite on synthetic data. Check anonymous redirection, session changes, a revoked role, a delayed reply, no stale Ghost on conversation switch, and current asset hashes. Keep independent publication of Manager2 resources separate.
