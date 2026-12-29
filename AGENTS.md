# MAX Search Bot · operating rules

Read `START_HERE.md` first through Task routing. If the local tool is available,
replace `<id>` with the existing task ID and run
`python3 tools/codex_context.py --task '<id>' read START_HERE.md --until '## Reference by exception' --limit 60`.
Follow the user's exact authorization and stop on production safety risks.
Report to the user in Russian.

## Context cost

Read required instructions and current evidence. For large files use targeted search and line ranges. Filter large tool outputs locally before sending them to the model. Keep private originals available for drill-down within the task. Reuse unchanged data only for its exact revision and scope. Refresh mutable gates before acting. Record changed facts, unresolved outcomes and source links in the existing checkpoint.

For a saved GitHub Actions jobs response, run `python3 tools/ci_job_delta.py current.json [--previous earlier.json]` on snapshots of one run. Details show job ID, name, status, conclusion and exceptional steps. A missing total means unknown coverage. Check pagination, run attempt, head and base independently. Inspect original failures and receipts. This summary never authorizes merges, retries or deployments.

## Scope

Work only inside `pyatkoff/max-search-bot` and its production checkout.
Separate exact authorization is required for neighbouring projects, domains,
folders and repositories and for changes to any of the following.

- Yandex Metrica counters, goals or semantics
- The existing lead-sending destination/mechanism
- The operator-controlled manager `is_working` state, routing eligibility or bonuses
- Production secrets and runtime configuration

Never change business data or policy to make diagnostics green. Block new
Telegram and MAX channel posts before provider I/O at all hours. Existing
posts allow silent edits around the clock. Keep the existing release and
concurrency controls for PRICE, ROUTE and XML.

## Product priority

1. Broken production or unhealthy deploy
2. Lost leads, sales or manager handoff
3. Incorrect business or user data
4. Fix dialogue, search, manager-workspace or responsive UX friction
5. Authorized roadmap product work
6. Measured performance and architecture improvements
7. Cosmetic refactoring

## Evidence and verification

Start autopilot work with production health and fresh live conversations,
then check handoff, response, push, anomalies and conversion. Follow
[the execution loop](docs/AUTOPILOT.md#one-pass). Confirm an actual defect
from exact input and state before changing behavior. Capture a failing
regression, inventory callers and make the smallest fix at the canonical owner.
For user-facing website, search and Workspace V2 changes inspect mobile and
desktop when available. Baselines are 390, 430, 768 and 1440 CSS px.
Responsive regressions outrank cosmetic changes.

Use a PR and merge only after required CI is green, including `regression`
and `guard`. Follow the [mandatory release gates](docs/AGENT_TASKS.md#required-verification)
before any release action. Require fresh admission, one publisher and exact
source proof. Never repeat an uncertain write. Preserve migrations and private
log boundaries on rollback. Only a natural post-deploy case confirms live behavior.
Update issue #55 — current roadmap/checkpoints — with verified facts and open questions.

## Handoff policy

Changing this policy requires explicit user direction. Apply these rules in every channel.

- The working window is 11:00–21:00 Europe/Moscow.
- A manager request may come from a button or recognized text. Ensure every explicit manager request and non-hotel manager-first source enters `waiting_manager` at any hour before confirmation. Remember that phone capture is optional and never gates handoff.
- When outside working hours, keep that handoff and give a truthful next-working-period expectation. Self-service remains optional.
- Ensure hotel-channel and feed entries collect useful missing trip needs first. Entry alone neither promises a manager nor enters `waiting_manager`. However, an explicit manager request still uses immediate handoff. Once needs are known, the qualifying flow uses canonical manager handoff before confirming it.
- Send the initial manager-entry greeting only for a new handoff. Waiting or assigned conversations keep their owner with no duplicate queue events or push. Ordinary source restarts stay quiet. For a fresh verified AnyTour advertising visit, send one system notice without buttons as described in [manager time and attribution](docs/AGENT_TASKS.md#manager-time-and-attribution).
- Ensure that after the initial manager-entry greeting, ordinary customer messages go to the existing manager/queue with notification and no bot reply, including legacy phone-step messages and typed numbers.
- While a manager is awaited, automatic five-minute phone offers are disabled and explicit contact/manual-phone actions remain customer initiated.

Presentation of SLA/urgency must not silently mutate routing or manager shift state.

See [manager time and attribution](docs/AGENT_TASKS.md#manager-time-and-attribution)
before editing handoff, calendar or event logic.
