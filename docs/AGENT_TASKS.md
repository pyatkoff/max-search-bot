# Operating rules by task

Read the sections that apply before acting. Scope and evidence rules in
[AGENTS](../AGENTS.md) always apply. The [handoff](../START_HERE.md) routes
each task to its required checks.

## Canonical architecture direction

Dialogue value flow should converge toward:
`NeedValueResolver → NeedApplicationService → NeedProgressionService / DialogueView`.

AI may interpret free text but must not become a parallel state owner. Preserve edit-flow semantics while removing direct mutations incrementally.

Manager Workspace V2 is the forward manager surface. Keep responsibilities separated into Inbox, Conversation, Lead Card, Pipeline, Media, Tasks and Notifications. Do not rebuild the legacy panel unless required for a confirmed production issue.

See [ARCHITECTURE](ARCHITECTURE.md) for the detailed dependency contract.

### Reviewing Manager2 module boundaries

Apply these checks when reviewing new or changed Manager2 module boundaries.

- When changing a module boundary, trace the producer and consumer at the call sites. In Manager2, include classic scripts connected through `window` or `globalThis`. Check new or moved dependencies in both directions.
- Keep state transitions with the canonical owner. Expose the operations callers need and keep representation details inside the owner. For a confirmed cycle, move coordination to the nearest common caller when that gives the features a one-way dependency.
- Verify a repeated operation or a coupling problem with a focused behavior check before changing it. Use file and directory size to choose where to inspect. Keep the existing feature entry points and required CI.

## Manager time and attribution

A new handoff keeps the genuine `bot_started` recovery event and source attribution.
Ordinary source restarts while already waiting or assigned stay silent even after
a manager reply. A new verified AnyTour advertising visit is the exception. This
covers resolved MAX and Telegram publication links, MAX hotel cards and paid
MAX starts with an explicit managed source. A waiting or assigned chat receives
one system notice without buttons. Preserve the owner, queue, past messages and
trip conditions. Never create a second handoff or push for the visit.

Use native start order within the chat to distinguish a new visit from duplicate
or late delivery. Reusing the same paid catalog click retains its original receipt
and 900 ms tap guard. In self-service, resume the same confirmed hotel, ask for
consent on a different card and ask only for missing trip details. A publication
without a hotel must not inherit another card's hotel.

Manager-facing dates, task calendar days and user-visible event times use
`Europe/Moscow`. Project a validated server recording receipt as an explicit instant
when available; historical bare DATETIME values have mixed bases and must not be
bulk-shifted or silently declared UTC. Preserve stored values and the original
physical working interval, now expressed as 11:00–21:00 Moscow time. This does not
change operator shifts, runtime server clocks or local travel departure/arrival times.

## Paid miniapp URL attribution

For paid MAX miniapp entries, preserve the original `yclid` from `startapp`,
with its existing region/campaign context, in the actual miniapp page URL
**before** initializing Yandex Metrika. URL normalization must retain these
advertising parameters. Use ordinary pageview tracking; do not replace the
established flow with `defer:true` and manual hits as incidental cleanup.
Changes to this contract, counters, goals, campaign bindings or another project's
runtime require explicit owner direction and relevant regression checks.

Keep raw MAX initData, user identity and signature in the existing launch memory
and authenticated server request, outside analytics URLs. Removing those raw
fields must not remove the original paid click. Preserve the existing verified
post/offer and durable-save receipt before redirecting to the exact native post.
AnyTour's separate `/new/max2/` route remains unchanged by AppleService39 work.

Regression coverage must prove the real URL at counter initialization, original
YCLID string preservation, signature privacy and exact saved-post redirect,
including blocked analytics and conflicting launch data. Report Metrika goal
counts and Direct-attributed goal counts separately. A stored ClientID or visit
row is not proof of a Direct conversion; do not claim live attribution from
source tests or fabricate a production advertising click to obtain acceptance.

## Private evidence

Use [the private dialogue procedure](PRIVATE_DIALOGUE_DIAGNOSTICS.md) for bounded
encrypted message tails, owner-held key custody and exact SHA and freshness checks.
Public diagnostics must never contain customer transcripts. Preserve the external
AI and MAX log boundaries and owner-only modes described in the [acceptance
record](DELIVERY_HISTORY.md#confirmed-completed-position).

Structured diagnostic events use `DiagnosticLogger::filePath()` outside the public checkout, with an owner-only directory and file. All readers use that same path. Deployment preserves legacy structured history privately and atomically replaces the public filename with an empty mode-000 permission fence. Keep that fence: cached old code must not recreate a readable public log. Containment runs immediately after source sync and must pass private-write/mode checks plus anonymous HTTP 403/404 before migrations and again after smoke checks. A rollback must retain the external logger and this privacy boundary; it must not restore the old public writer.

## Required verification

1. Run the [applicable checks](CI_SCOPES.md) on the complete final diff.
   Both `regression` and `guard` must pass. Keep Workspace visual QA for
   relevant UI changes. For runtime changes inventory exact callers and
   run behavioral regressions. Source assertions alone are insufficient.
   OAuth and tour-selection component scopes follow the audited profiles.
   Functional selection changes keep full backend/MySQL coverage. The exact
   styling-only profile retains inventory, syntax, architecture and complete
   browser/package proof. Mixed, shared, unknown, migration, CI-rule and
   manual changes require full coverage. The canonical full check is
   `bash tests/run_required_checks.sh`.
2. Follow [release priority](RELEASE_PRIORITY.md). A finished product may
   reserve at most 30 minutes in the same PR during final checks. Never renew
   automatically. Changed head/base, expiry, draft or closure invalidate it.
   Cleanup cannot move the base during this window. A confirmed incident takes
   priority without bypassing any gate or active publisher. For a priority-only
   refusal reuse successful unchanged-source checks and rerun only the failed
   aggregate job when the blocker clears.
3. Repeat read-only admission immediately before the existing sole publisher
   lease and expected-head merge. The `regression` snapshot alone grants no
   lease. Bind the existing #1122 record and owner in the same PR according to
   [automatic closure](RELEASE_PRIORITY.md#automatic-terminal-update).
   Only the exact original deployment and all mandatory technical gates can
   release it. Never dispatch checks or create another record for closure.
   Failure, ambiguity, changed source or owner, API refusal or unknown write
   result leave the slot with its owner. Never repeat the mutation.
4. Fetch the authoritative `main` before bundle/sync and reject SHA drift.
   Apply production schema changes only via migrations. Applied migrations
   are immutable and repairs are forward-only.

## Releases that retain an accepted application

Use the [existing operations contract](OPERATIONS.md#retaining-an-accepted-application-without-installation)
and [release protocol](RELEASE_PRIORITY.md). A normal installation establishes
the accepted baseline. Claim savings only after an eligible subsequent release
uses it. Never release just to demonstrate savings.

The only eligible changes are regular-file modifications to
`tests/run_purchase_study_runtime.py` across the full installed-to-candidate
history. Runtime, configuration, deployment intent, mixed or unknown changes
use ordinary installation. Keep every pre-install source check, including
PHP 8.3 even with green PR PHP 8.2. Stop for confirmed drift, pending component
operations or contradictory evidence.

An `application_unchanged` release needs a full source/intent comparison,
authenticated original evidence and a fresh read-only runtime, configuration
and component observation. Independent editor versions retain their own
verified identities. The same closer publishes and authenticates the
mapping before releasing the publisher. Never create another registry,
classifier, queue, coordinator or customer operation. Never replay installation
for recovery.

## Required gate for every PR

Verify these at startup and after every merge before starting another PR.

- Ordinary installation requires identical full SHAs for `main`, Deploy, ops
  and the production snapshot. Require verify, bundle, SSH/sync, migrations,
  webhooks, smoke, diagnostics transfer and deploy telemetry. A failed
  diagnostic transfer is a deploy failure.
- A different actual application SHA is valid only under the accepted
  versioned `repository_release` in `deploy_status.json`. Authenticate it
  with `tools/deployment_release.js resolve-consumer`, including scheduled
  and manual work. Keep repository and application provenance separate.
  Authenticate original gates and metadata-only downstream work. Never count
  omitted installation, migrations, cron reconciliation, diagnostics exports
  or other skipped operations as freshly executed.
- Require zero pending migrations and zero checksum failures. Check strict MAX
  TLS for the exact application SHA, API and upload HTTP 200, curl errno 0,
  SSL verify 0, and both MAX and Telegram webhooks. An unchanged release
  authenticates the original application evidence.
- Verify manager visibility, lead detail, handoff integrity, admin project
  access and website attribution. Stop for new operational failures or
  regressing counts outside the [backlog exception](../START_HERE.md#delivery-warnings).
- Keep natural monitoring and product acceptance separate from technical
  release. Neither may hold a technically completed slot. Confirm live
  behavior only with a natural post-deploy case.

## Rollback contract

- Prefer a new revert PR for one merge commit, with the same CI and exact production deploy.
- Do not migrate down or rewrite applied migrations.
- Do not delete/repair production business data merely to make diagnostics green.
- Treat update-versus-upsert semantics as irreversible enough to test before merge.
- Never restore public AI logs or weaken the external AI-log boundary from PR #660.
- Never restore raw MAX webhook-body logging, public `tmp_in.txt` / `tmp_out.txt` or weaken the external webhook-log boundary from PR #715.

## Stop conditions

Stop the current slice and investigate before another merge when any of these occurs:

- `main` and production SHA differ unexpectedly;
- required CI, deploy, migration, strict TLS or webhook verification is red;
- manager/customer message delivery or lead delivery regresses;
- pending Telegram updates grow or a current-SHA 500 repeats;
- a new security exposure appears;
- a protected product-policy or hard-scope change seems necessary without explicit user authorization;
- rollback would require destructive data or migration reversal.

After each material, production-verified change, update the [checkpoint journal](../START_HERE.md#resume-or-start) with the PR, CI runs, merge SHA, deploy/diagnostic/TLS/webhook evidence, remaining uncertainty and the next safe item.

## Documentation ownership

- `START_HERE.md` — first-read current handoff, verified checkpoint and next safe sequence;
- `AGENTS.md` — stable autonomous operating rules;
- `docs/PRODUCT.md` — durable product decisions and success criteria;
- `docs/ARCHITECTURE.md` — code ownership/dependency direction;
- `docs/AUTOPILOT.md` — execution loop and evidence gates;
- `docs/OPERATIONS.md` — production/deploy/diagnostic runbook;
- `docs/REPO_MAP.md` — fast repository map and hard scope boundaries;
- [checkpoint journal](../START_HERE.md#resume-or-start) — current roadmap and checkpoints.

When rules conflict, production safety and explicit current user instructions win.
