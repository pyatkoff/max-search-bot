# Manager3 — M3.1 closed visual foundation

Manager3 is an alternate visual preview, not a second CRM, sender or production workspace. The two surfaces are Dialogues and Ideas; all example dialogue text is synthetic and there are no customer/model/API calls. The working cabinet remains Manager2. No editing, drafts, delivery, real recommendations or proactive worker is included in M3.1. Those are later packages.

## Server admission

- `/manager3/` issues an identity-free redirect to `/manager/manager3-preview.php`. Only the latter receives the existing Secure/HttpOnly cookie scoped to `/manager/`. Never widen the cookie or start another session in /manager3/.
- The protected presentation uses ManagerHttp, current active identity and current AnyTour project membership, plus an explicit server-owned allowlist. Admins have no automatic exception.
- Private file next to the APP checkout: `max-search-bot-private-logs/manager3-preview-allowlist.json`, with exact schema `{"schema":"anytour.manager3-preview.v1","manager_ids":[]}`. Empty, absent, malformed, oversized or symlinked configuration denies. A real grant is a separate owner-approved operation, not part of this source package. Do not put IDs in Git or browser storage.
- The HTML contains no account ID, CSRF, live transcript or private data. A direct template request is refused; the only protected presentation route rechecks the canonical session on each navigation/reload. Shared API permissions and CSRF remain unchanged. The static preview assets contain no privileged data.
- The admitted shell replaces its history URL with /manager3/; reload follows the server admission again. BFCache restoration triggers fresh admission. This is not a new identity or API boundary for future live data. M3.2 must maintain admission on protected data access and never treat the shell as a permission grant.

## Independent static resources

Bundled CSS/JS are pinned by SHA-256. The optional immutable registry uses private `max-search-bot-private-logs/manager3-ui-releases/` with its own `operation.lock` and `current` symlink. It never uses Manager2's path, pointer, manifest or lock. Runtime is read-only and never creates a directory, pointer or release. A missing pointer uses bundled assets; a present invalid/busy pointer refuses the preview. Versions are `<sha256(manifest.json)>-<sha256(base SHA)>`; manifests use exact keys schema, base, assets, schema `anytour.manager3-ui.v1`, 40-hex base and assets in order manager3.css, manager3.js with their SHA-256. Files and manifests are bounded and non-symlinked. Old valid immutable versions are readable by exact reference independently of current. A bundled request with a mismatching digest refuses rather than serving different bytes.

No new activation writer, workflow, cron or queue. Activation/rollback through the existing publisher requires separate review of the compatible source and lock contract; M3.1 does not perform it. The initial allowlist and current pointer are not created on production.

## Visual contract

Light, dark and system theme; theme choice is the only browser preference stored. Two primary surfaces, no counters, mandatory recommendations or false statuses. The demo has no send button or fake AI result. Other work remains reachable via the existing cabinet. Real messages, Ghost Text, context actions, scroll/draft/media preservation and gestures belong to M3.2. Functional parity and baseline Ideas belong to M3.3; no replacement before parity. M3.4 improves useful results; M3.5 style and continuation; M3.6 events; M3.7 post-sale service. Silence and human-controlled sending apply throughout.

## Acceptance

Run the canonical required groups and full browser matrix. M3.1 requires actual loopback cookie admission/denial and immutable asset tests plus Chromium and WebKit at 390/430/768/1440 widths and 420/520 short heights, both themes. Browser fixture renders the actual presentation template with synthetic data; it does not prove access or production installation. Physical iPhone remains separate. Follow docs/RELEASE_PRIORITY.md and docs/CI_SCOPES.md, with existing release authority and no production writes before admission.
