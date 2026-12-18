# Repository Map

Fast orientation for autonomous work. This is a map, not a replacement for `docs/ARCHITECTURE.md`.

## In scope

### Entry points / legacy core
- `webhook.php` — production webhook entry;
- `maxsearchclass.php`, `maxsearchbaseclass.php` — legacy search/business state still being reduced incrementally;
- `cron_*.php` — scheduled follow-up/analytics jobs.

### Dialogue
- `handlers/` — normalized update/message/callback handling;
- `actions/`, `actions/callbacks/` — user/business actions;
- `services/` — focused application/domain/persistence services;
- `ai/` — AI client/router boundaries;
- `contracts/`, `integrations/` — transport/provider contracts and adapters.

Canonical direction for recognized needs:
`NeedValueResolver → NeedApplicationService → NeedProgressionService / DialogueView`.

### Web consultant
- `web-consultant/` — canonical customer-facing website consultant surface: preview, widget, API transport and rollout loader;
- `website/` — compatibility-only paths delegating to `web-consultant/`;
- `services/Website*`, `integrations/Website*` — shared website transport/session/origin rules used by the web consultant without duplicating dialogue/business logic.

New website integrations should use `/max-search/web-consultant/` URLs. Keep shared AI, dialogue, search, handoff and persistence rules outside the UI module.

### Manager / sales
- `manager3/` — closed, synthetic M3.1 presentation (not a production workspace); `/manager/manager3-preview.php` is the canonical-session admission route. `services/Manager3PreviewAccess.php` and `Manager3WorkspaceAssets.php` own only preview admission and static reads. See [Manager3](../manager3/README.md).
- `manager/index.php` — canonical production Manager Workspace V2 shell and the single visible workspace entrypoint;
- `manager/admin.php`, `manager/routing.php` and Manager endpoints — supporting manager/admin surfaces that are being split and moved onto shared interface boundaries incrementally;
- `manager/assets/workspace-v2-*` — V2 Inbox, Conversation, Lead Card, Pipeline, Media, Tasks, Notifications, Kanban and mobile modules;
- `manager/lib/ManagerHttp.php` — shared Manager HTTP/session/auth/CSRF/conversation-authorization boundary;
- `services/Manager*` — manager auth/read/conversation/routing/delivery/health services;
- `services/SalesPipelineService.php`, `LeadTaskService.php` — sales state/tasks, separate from technical conversation state.

Workspace V2 at `/manager/` is the forward and current production Manager product. `workspace-v2.php` is retired and must not be recreated as an alias.

### Persistence
- `migrations/` — versioned production schema changes;
- `services/ConversationDb.php` and repositories/services — database access.

### Diagnostics / operations
- `tools/production_snapshot.php` — canonical production JSON snapshot;
- `tools/live_session_snapshot.php` — bounded recent live-session evidence;
- `tools/architecture_inventory.php` — code-area/hotspot/runtime-write inventory for technical audits;
- `tools/required_checks_inventory.php` — inventory of every `tests/run_*.php` entrypoint, including required and explicitly classified non-required checks;
- `tools/conversation_db.php` — conversation inspection CLI;
- `tools/export_handoff_snapshot.php` — handoff evidence;
- `.github/workflows/deploy.yml` — production deployment;
- `.github/workflows/publish-conversation-diagnostics.yml` — production diagnostics publishing;
- `.github/workflows/live-session-diagnostics.yml` — fresh live-session artifact publishing.
- `.github/workflows/modeled-conversion-monitor.yml` — external host/source and local-heartbeat checker, with retained private owner alerts.
- `tools/modeled_conversion_monitor_local.py` — primary OS-cron pipeline checker; shared notification logic, private role state and typed receipts.
- `tools/modeled_conversion_monitor_handoff.py` and `.github/workflows/modeled-pipeline-monitor-activation.yml` — one controlled state/role handoff and owned cron activation; never a business tick.

- `services/ModeledConversionAcquisitionStatsReader.php` and `ModeledConversionAcquisitionStatsView.php` — closed administrator join-to-first-observed-inquiry statistics; saved metadata only, inquiry-cohort coverage and explicitly unavailable Telegram membership pending Bitrix. Entry: `/manager/assigned-value.php?view=acquisition`; no model/provider/collector calls or writes.

### Agent tools, instructions and permissions

Use this map as the GitHub entry point. The adapter's tool descriptors,
OAuth scopes, workflow triggers and cron install commands define the executable
contract. The release SHA and existing diagnostics identify the installed
version. Record live evidence against those sources, with the operation,
elapsed time, coverage and explicit unavailable states.

| Surface | Authoritative entry and permissions | Evidence and limits |
| --- | --- | --- |
| AnyTour | [APP MCP](../manager/ai-mcp.php), [OAuth policies](../services/ManagerPreparationOAuth.php); operation scopes and current project/account authorization | [Archive inventory and staged reads](ARCHIVE_RESEARCH_READ.md), [Qwen replay receipt readers](ANYTOUR_QWEN_ARCHIVE_REPLAY.md). Archived context stays in its authorized private response. Preserve legacy grants for existing consumers. |
| AnyTour Replies | [Dedicated MCP](../manager/replies-mcp.php), own OAuth resource; `queue:read` and `prepared:write` | [Isolation and cutover](SEPARATED_REPLIES_HOTELS_MCP.md). Pending work, scoped context and private prepared drafts. Customer delivery is outside this resource. |
| AnyTour Hotels | [Dedicated MCP](../manager/hotels-mcp.php), own OAuth resource; `hotel_work:write`; [adapter tool descriptors](../services/HotelWorkMcpAdapter.php) | [Queue and snapshot contract](HOTEL_WORK_QUEUE.md). Status uses the existing bounded forced-command SSH bridge. Source submission is limited to the approved bootstrap pin; the existing APP cron owns transfer and exact version/digest readback. |
| Development | [Dedicated MCP](../manager/development-mcp.php), separate OAuth audience and development scopes | [Resource contract](https://github.com/pyatkoff/max-search-bot/pull/1227). Queue ownership and event delivery use their current server handlers. |
| Advertising | [Separate read-only proposal](https://github.com/pyatkoff/yandex-direct-autopilot/pull/861), subject to its own release gate | Stdio snapshot reader behind a restricted Unix socket. The collector owns provider credentials for AnyTour, AppleService39 and MAX20. Project bindings, socket access and read-only grants require server verification. |

For a read-only Hotels probe, call `hotel_work_collector_status` without
arguments. Check the reachable snapshot version/digest, delivery receipt, and
`observations.log_state`. `latest_tick` covers the bounded log tail for that
version. `scheduled_preparation` requires the existing matching success receipt.
`source_collection` reports the latest observed source-collection stage and
its outcome. A null observation means no matching receipt in this read. A
source-collection stage receipt covers one tick; full initial coverage and
approval of facts require their own evidence. An absent input receipt leaves the
next release without intake evidence.

#### Installed evidence and acceptance gaps

The 9 December 2026 checks below are a point-in-time baseline. Recheck the
native receipt and the actual connector before changing an operational decision.
The times in this baseline are UTC. Connector wall time includes its transport.

| Surface | Observed operation and provenance | Remaining acceptance |
| --- | --- | --- |
| AnyTour Hotels | Two zero-argument `hotel_work_collector_status` calls through the dedicated connector after [Deploy #1945](https://github.com/pyatkoff/max-search-bot/actions/runs/48287057412). Responses took 4.8 s and 3.3 s. VPS snapshot v219 and APP delivery agreed on SHA-256 `674e1282315a0592dc84436ff9841c1e564dbf7715488fe8d17d0324fa2c7fe7`. Two ordinary ticks ended at 15:20:03 and 15:25:03 with `already_prepared`. | The bounded log read contained no matching preparation or source stage. An [earlier VPS readback](https://github.com/pyatkoff/max-search-bot/actions/runs/48186317409/job/147902184306) captured six v219 `prepared` ticks without stage evidence. Confirm initial collection coverage, a new delivery and handler version separately. |
| AnyTour and AnyTour Replies | Both connectors answered `list_pending_replies` with `limit=1` and an empty result in 0.7 s and 2.4 s respectively. The AnyTour `get_modeled_conversion_status` read returned MCP `-32603` after 6.0 s. | Empty work limits exercise of context and draft operations. Use a dated read for daily reconciliation. The cause of the intermittent conversion status error is still open. |
| GitHub | The [#1946 diagnostic](https://github.com/pyatkoff/max-search-bot/actions/runs/48291093477/job/148258453158) recorded `LEGACY_BOT_CRON_READ=UNKNOWN` after SSH authentication failed, then `NEW_BOT_CRON_COUNT=1`. | Confirm legacy ownership using a dedicated read operation. An unreadable host leaves global ownership unknown. Keep the existing schedules. |
| Advertising | [#861](https://github.com/pyatkoff/yandex-direct-autopilot/pull/861) remained Draft. | Its owner verifies dedicated read grants, installation, socket and project bindings using the existing release path. |

For a handler or MCP upgrade, pin the approved source SHA and artifact digest
separately. Verify the required tests and the read-only status contract before
activation. Use the existing owner, lock and release receipt to record the
previous and new version, exact readback and rollback outcome. Confirm a handler
rollback against an isolated candidate before enabling automatic production
updates. Snapshot digest, handler SHA and APP SHA each need their own evidence.

Verify connector writes against test fixtures or an existing dry-run before
recording them as tested. Tool visibility, a successful read and server-side
permission for a production write are three distinct observations.

For a routine saved daily conversion check, pass an explicit Moscow calendar
date to `get_modeled_conversion_status`, for example
`{"date":"2026-12-09"}`. The dated read succeeded during the 9 December check
when the no-argument call returned `-32603`. The no-argument call also
succeeded in a separate read that day, so the failure is intermittent.

The [adapter](../services/ModeledConversionStatusMcpAdapter.php) uses the daily
reconciliation reader for a dated call and `readOperational()` for an empty
argument object. The [service](../services/ManagerPreparationMcpService.php)
returns generic `-32603` for unexpected exceptions and uses `-32016` for its
explicit budget limit. The [HTTP endpoint](../manager/ai-mcp.php) attempts
a best-effort diagnostic entry before returning the response. The available
diagnostic snapshot predates the failed call. Correlate fresh redacted APP and
connector records before attributing the failure to a specific exception or
to a missing diagnostic entry.

| Runtime | Owner and existing execution path | Operational proof |
| --- | --- | --- |
| APP cron and publisher | [Deploy workflow](../.github/workflows/deploy.yml), [cron ownership diagnostic](../.github/workflows/cron-ownership-diagnostic.yml), [operations runbook](OPERATIONS.md) | Installed SHA, original run, mandatory checks and publisher terminal. Cron owner, last tick and interval belong to the relevant runtime evidence. Preserve the service's lock and queue. |
| Hotel VPS | [Status](../services/HotelCollectorStatus.php) and [delivery](../services/HotelCollectorDelivery.php) over the existing forced command with a pinned host key; scheduled preparation on the VPS | Active snapshot SHA-256, exact delivery confirmation and subsequent stage receipts. Unknown delivery is resolved by readback. Snapshot preparation and catalogue admission have separate owners. |
| Qwen VPS | [Fixed APP-to-VPS inference bridge](../tools/anytour_qwen_model.py), [existing archive cron](ANYTOUR_QWEN_ARCHIVE_REPLAY.md), [private Manager2 comparison](../tools/manager_qwen_shadow.php) | Evaluate Qwen4, 4B and 9B on their own saved attempts. Route health and successful cron work are separate. The archive comparison toggle uses its existing server-owned private file and preserves the cron, cursor and budget on rollback. |
| GitHub Actions | [Workflow sources](../.github/workflows), [required checks](CI_SCOPES.md), [release priority and terminal records](RELEASE_PRIORITY.md) | Audit the exact source SHA and native run. One-off evidence retains its workflow and branch provenance. The existing deploy and diagnostics pipelines stay authoritative. |

Instructions and skills follow their owning project. Start with
[the startup sections](../START_HERE.md#resume-or-start) and [AGENTS.md](../AGENTS.md), then use the
component instructions above and the [autonomous workflow](AUTOPILOT.md).
The code review owns changes to tool contracts and scopes. The existing owners
retain claims and release state in [issue #1122](https://github.com/pyatkoff/max-search-bot/issues/1122).
A new operation should enter through the component's existing authenticated
MCP and a bounded server handler. Return typed status and a redacted receipt.
Use exact-input verification and readback after an unknown write outcome.

Secrets stay in the current server-side service or approved GitHub Actions
environment. The agent gets the scoped operation. Keep provider tokens, SSH
identities, private locators, raw prompts and customer data out of this map,
MCP diagnostics and public artifacts. For file delivery, prefer an immutable,
approved object and its short-lived reference, checked size and digest, and the
existing receiver's atomic commit. Keep authorization enforcement server-side.

### Tests
- `tests/run_required_checks.sh` — canonical full required-suite orchestration;
- `tests/run_required_checks_inventory_regression.php` — fails PR CI when a focused regression exists but is not attached to a required gate;
- `tests/live_regressions/`, `tests/conversations/`, `tests/fixtures/` — scenario evidence and fixtures;
- focused `tests/run_*_regression.php` — behavior/architecture contracts.

## Durable docs

See [documentation ownership](AGENT_TASKS.md#documentation-ownership) for the
current operating rules and [local context tools](CODEX_CONTEXT.md) for focused reads.
[Refactor direction](REFACTOR_ROADMAP.md) and [technical baseline](TECHNICAL_AUDIT.md)
apply when working on those areas.

## Explicitly out of scope

This repository does **not** grant permission to edit neighbouring projects or server folders. In particular, `anytour.com`, `app.anytoour.ru` website/search projects outside this repository, `poisk-turov-test`, and other MAX/TG project folders are separate projects unless the user explicitly authorizes that exact repository/folder for the current task.

Do not infer permission from a shared domain, hosting account, parent directory or brand name.

## Protected product/integration boundaries

Do not change incidentally:
- Yandex Metrica counters/goals/goal semantics;
- existing lead-sending mechanism/destination;
- operator-controlled manager shift state;
- production secrets/runtime config;
- neighbouring project files/config/deploys.
