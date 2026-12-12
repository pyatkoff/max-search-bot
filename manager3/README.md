# Manager3 — M3.2 dialogue preview

Manager3 is an alternate visual preview, not a second CRM, sender or production workspace. The two surfaces are Dialogues and Ideas; all example dialogue text is synthetic and there are no customer/model/API calls. The working cabinet remains Manager2. The editor keeps a separate demo draft and reply target per example until the page closes. Search and the draft filter work locally. A plain right arrow accepts a visible question completion at the end of the draft. Tab still moves focus. The example prompts use fixed text.

In Ideas, select one or more options and expand the answer preview to see the proposed draft. It includes the question when the combined action is available. The separate options action adds just the missing items. Previewing leaves the draft unchanged. Closing the preview or leaving Ideas removes the displayed text. There is no delivery or model call.

## Server admission

- `/manager3/` issues an identity-free redirect to `/manager/manager3-preview.php`. Only the latter receives the existing Secure/HttpOnly cookie scoped to `/manager/`. Never widen the cookie or start another session in /manager3/.
- The protected presentation uses ManagerHttp, current active identity and current AnyTour project membership, plus an explicit server-owned allowlist. Admins have no automatic exception.
- Private file next to the APP checkout: `max-search-bot-private-logs/manager3-preview-allowlist.json`, with exact schema `{"schema":"anytour.manager3-preview.v1","manager_ids":[]}`. Empty, absent, malformed, oversized or symlinked configuration denies. A real grant is a separate owner-approved operation, not part of this source package. Do not put IDs in Git or browser storage.
- The HTML contains no account ID, CSRF, live transcript or private data. A direct template request is refused; the only protected presentation route rechecks the canonical session on each navigation/reload. Shared API permissions and CSRF remain unchanged. The static preview assets contain no privileged data.
- The admitted shell replaces its history URL with /manager3/; reload follows the server admission again. BFCache restoration triggers fresh admission. This is not a new identity or API boundary for future live data. M3.2 must maintain admission on protected data access and never treat the shell as a permission grant.

## Independent static resources

Bundled CSS/JS are pinned by SHA-256. The optional immutable registry uses private `max-search-bot-private-logs/manager3-ui-releases/` with its own `operation.lock` and `current` symlink. It never uses Manager2's path, pointer, manifest or lock. Runtime is read-only and never creates a directory, pointer or release. A missing pointer uses bundled assets; a present invalid/busy pointer refuses the preview. Versions are `<sha256(manifest.json)>-<sha256(base SHA)>`; manifests use exact keys schema, base, assets, schema `anytour.manager3-ui.v1`, 40-hex base and assets in order manager3.css, manager3.js with their SHA-256. Files and manifests are bounded and non-symlinked. Old valid immutable versions are readable by exact reference independently of current. A bundled request with a mismatching digest refuses rather than serving different bytes.

No new activation writer, workflow, cron or queue. Activation/rollback through the existing publisher requires separate review of the compatible source and lock contract; M3.1 does not perform it. The initial M3.1 release did not create an allowlist or current pointer. The separately approved owner grant runs once in the existing Deploy on the direct successor of 6efa6b8e. It resolves the exact active administrator login Manager in AnyTour under a database lock, publishes only its numeric ID outside the checkout and verifies admission. It never replaces an existing list. The private consumed marker prevents replay after revocation. This does not activate a UI pointer or change Manager2 permissions.

## Visual contract

Light, dark and system theme; theme choice is the only browser preference stored. Two primary surfaces, no counters, mandatory recommendations or false statuses. The demo has no send button or fake AI result. Other work remains reachable via the existing cabinet. Real messages, Ghost Text, context actions, scroll/draft/media preservation and gestures belong to M3.2. Functional parity and baseline Ideas belong to M3.3; no replacement before parity. M3.4 improves useful results; M3.5 style and continuation; M3.6 events; M3.7 post-sale service. Silence and human-controlled sending apply throughout.

## Acceptance

Run the canonical required groups and full browser matrix. M3.1 requires actual loopback cookie admission/denial and immutable asset tests plus Chromium and WebKit at 390/430/768/1440 widths and 420/520 short heights, both themes. Browser fixture renders the actual presentation template with synthetic data; it does not prove access or production installation. Physical iPhone remains separate. Follow docs/RELEASE_PRIORITY.md and docs/CI_SCOPES.md, with existing release authority and no production writes before admission.

## Observability and Quality Loop — source map, no M3.1 production events

This foundation is synthetic. All M3.1 customer/model/outcome counters are **not observed**, not zero production events. The shared Sol and Quality Loop remain owned by Manager2; the Manager3 UI release route is a separate package under the existing publisher. Follow the [owner quality contract](https://github.com/pyatkoff/max-search-bot/pull/1977#issuecomment-7603099666) and [independent UI boundary](https://github.com/pyatkoff/max-search-bot/pull/1977#issuecomment-7603196048).

| Source / existing owner | Future M3 consumer and proof still required |
| --- | --- |
| ManagerGhostTextTelemetry, ManagerGhostAuditService | M3.2 uses existing shown/accepted/edited evidence and confirmed manual send, not a second telemetry stream. No pair for an unshown suggestion. |
| ManagerPreparedReplyService, ManagerAiDraftFeedbackService, ManagerSendAttemptService | M3.2–M3.3: source revision, real context, manual outcome and no auto-send. Done is not proof of sending. |
| ManagerAssistantService | M3.3–M3.4: connect existing idea state to server revision/reason, shown, opened, accepted, edited, hidden, expiry and proven manual outcome; M3.1 contains no such event. |
| Existing Ghost Text live acceptance / #1975 | webhook → durable → queue/claim → Sol/fallback → ready → shown; ready-before-open/take, N, coverage and p50/p90/p95. Unknown/expiry/stale/no_contact/no draft/missing job/error/unavailable separate. No replay to manufacture observations. |
| Existing Tourvisor/Search3 price and selection owners | M3.4: evidence of actual fresh availability, prices and useful prepared results before the corresponding action; never invent commercial facts. |
| Existing authorized offline quality review | M3.5: frozen redacted context, PII gate, style inside AnyTour, split by client/dialogue/time, no future turns or automatic prompt/weight/fact updates. Holdout and independent quality, not acceptance as quality. |
| Existing eligible event and manual outcome sources | M3.6: account for eligible actions with no recommendation, distinguish appropriate silence from missed opportunities. Anticipation Rate = correctly prepared before action / proven eligible actions within covered window, separately communication/action/initiative, N/coverage/unknown and labeled false positives/negatives. M3.7 extends only proven travel and repeat-sale outcomes. |

No new runtime, model call, writer, API, database, cron, queue, customer grant or training is introduced by this map. Sol-first holds new Qwen experiments and #1948; existing fallback policy is unchanged. M3.1 tests the presentation and ACL only; future metric availability and live quality must be demonstrated by the owning contour.
