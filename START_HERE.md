# MAX Search Bot · session handoff

Read this file first through **Task routing** and apply [AGENTS.md](AGENTS.md).
Use the canonical priority order in `AGENTS.md`. Read the reference below only
for the affected behavior. Historical PRs and old chats grant no authority.

## Resume or start

1. Check the latest user instructions, current `main`, open work, active runs
   and the checkpoint journal [#1122](https://github.com/pyatkoff/max-search-bot/issues/1122).
   Check for a confirmed successor before writing. Keep #55 as history,
   including unresolved claims and receipts. A move grants no new permissions.
   Confirm the publisher, permissions and any revocation.
   Resume existing work by ID. When [continuing in another chat](docs/CODEX_CONTEXT.md#continuing-in-another-chat),
   verify the destination and history before reporting new findings.
   Branch new work from current
   `main` without reviving completed slices.
2. Check the latest [redacted snapshot](docs/OPERATIONS.md#autopilot-first-read) against the [production gates](docs/AGENT_TASKS.md#required-gate-for-every-pr).
   Treat security exposure, broken releases and lost messages or handoffs as
   interruptions. Live evidence can confirm and reprioritize a defect, but it cannot authorize
   protected changes.
3. Read only changed evidence and relevant sections. Always refresh mutable
   gates and permissions before action. For [local context tools](docs/CODEX_CONTEXT.md),
   see `python3 tools/codex_context.py --help`. Record fresh facts
   and next steps in the task checkpoint. Correct stale docs in a docs-only PR.

## Task routing

Read each applicable section before acting. Choose [verification depth](docs/CODEX_CONTEXT.md#verification-depth)
by risk and evidence. Apply [execution checks](docs/CODEX_CONTEXT.md#execution-checks)
to dependent commands, CI waits, remote access, short reports and tool retries.
Keep all mandatory checks.
For material feedback, errors or follow-up work, check the applicable
[corrections](docs/CODEX_CONTEXT.md#learning-from-corrections).

- Autopilot and diagnostics — [execution loop](docs/AUTOPILOT.md),
  [private evidence](docs/AGENT_TASKS.md#private-evidence), [operations](docs/OPERATIONS.md).
- Code changes — [repository map](docs/REPO_MAP.md), [ownership](docs/AGENT_TASKS.md#canonical-architecture-direction),
  [architecture map](docs/ARCHITECTURE_MAP.md) and the relevant [roadmap](docs/REFACTOR_ROADMAP.md) section.
- Product and UX — [policy](docs/PRODUCT.md), [handoff and attribution](docs/AGENT_TASKS.md#manager-time-and-attribution).
- PR, release and rollback — [required checks](docs/CI_SCOPES.md),
  [priority](docs/RELEASE_PRIORITY.md), [gates through stop conditions](docs/AGENT_TASKS.md#required-verification)
  and the relevant [runbook](docs/OPERATIONS.md) sections.

## Reference by exception

Only for a concrete evidence gap, consult [past recoveries](docs/RELEASE_HISTORY.md),
[dialogue and manager acceptance](docs/DELIVERY_HISTORY.md) or
[advertising, reporting and search](docs/ATTRIBUTION_HISTORY.md).

## Protected behavior

Keep the scope and product policies in `AGENTS.md` and `docs/PRODUCT.md`.
Changing any of them requires explicit user authorization for that exact change.
In particular, every exact neighbouring project always requires separate explicit authorization.
Keep working hours at 11:00–21:00 Europe/Moscow and automatic five-minute phone offers disabled.
Older acceptance records do not restore superseded policy.

## Delivery warnings

Delayed human replies / accepted-without-reply backlog alone no longer stop
independent development. Keep `manager_response_ok` and counts truthful.
Do not repeatedly pause or notify solely for backlog age or count.
This exception does not cover a confirmed delivery, push, security, handoff or
technical CI/deploy/provenance/migration/TLS/webhook/diagnostic-publication failure.
It authorizes no shift, routing, lead-delivery, phone-policy or business-data change.

## Privacy and ingress

P0 public AI-log exposure was contained in PR #660. Require an accepted 403/404 response.
Never restore public AI logs. P0 public MAX webhook-log exposure was contained in PR #715.
The raw MAX request bodies are no longer persisted. The deploy removes legacy `tmp_in.txt` / `tmp_out.txt`
and requires both public paths to return 403/404. Never restore raw MAX webhook-body logging
or public `tmp_in.txt` / `tmp_out.txt`. In particular, no rollback may restore raw request-body logging.

The read-only MAX event idempotency inventory shipped production-green in PR #717.
It records fail-open missing IDs/storage and authorizes no runtime change or migration.
The inventory states that aggregate repeated-callback flags alone are not a confirmed defect and do not authorize a runtime or schema slice.
Keep the implementation unless a concrete duplicate/lost event is confirmed or a narrow hardening change is authorized.
Ledger, claim timing and manager-request changes require separate exact
authorization, evidence and rollback criteria.

## Completed work

Phase C Manager technical structure is complete. The completed sequence was
PR S2 → PR D1 → PR D2 → PR D3 → PR D4 → PR D5 → PR D6.
Phase D is complete through the selected low-risk slices.
The meal callback contract and update-only runtime slice shipped in PRs #680 and #681.
The country free-text update-only slice shipped production-green in PR #705.
The read-only date-flow contract inventory shipped production-green in PR #707.
The side-effect-free `DateValueContract` shipped production-green in PR #709.
The date-selection callback and wizard free-text update-only slices shipped production-green in PRs #711 and #713
with stale/duplicate, pending-month and edit coverage.

Callback and wizard message paths now share exact calendar-valid `DD.MM.YYYY` projection
while preserving their distinct guards, pending-month ownership and progression.
The AI date path intentionally remains on `NeedApplicationService::applyParameters` with
upsert semantics and an explicit `NativeDateService::isTodayOrFuture` policy.
It must not be mechanically moved to the existing-step boundary.
The wizard's `saveLastValue` updates an existing wizard row. Keep classic progression
distinct from AI missing-field progression. Remember that callback payload IDs are not automatically equivalent
to resolved values and preserve `InteractionGuard`, edit targets and stale, duplicate and concurrent guards.

## Phase E

Phase E's read-only handoff inventory and the first two proven consolidations are complete.
The remaining Phase E inventory was re-audited and no further exact duplicate responsibility was proven.
Keep the two hours checks separate. The first one bounds candidate selection and the second
rechecks policy inside the per-conversation lock. Do not collapse that safety check.

The historical checkpoint reads “the direct mutation inventory is now 27 caller groups and 47 occurrences”.
The remaining trip-value entries are canonical storage/application wrappers.
Phase D's authorized mutation cleanup and Phase E's proven handoff consolidations are therefore stopped.
Do not create another cleanup PR merely to reduce counts. Require a confirmed production/customer defect or a newly authorized product priority.

Anna's healthy green state was naturally confirmed. The phone-return repair was
verified in PR #721 and link help shipped in PR #722 under the owner's backlog exception.
Phone input and upstream manager ownership are untouched. Natural post-deploy
help confirmation is still pending in the historical record.

## Release reminders

Check the authoritative current `main` ref and never trust a stale local `origin/main`.
After every merge, before starting another PR, require strict MAX TLS on the exact SHA
and ensure MAX and Telegram webhook checks succeed under the
[installation or authenticated unchanged-release rules](docs/AGENT_TASKS.md#required-gate-for-every-pr).
Prefer a new revert PR with the same gates.
