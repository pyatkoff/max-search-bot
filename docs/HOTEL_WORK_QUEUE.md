# Hotel readiness queue

The production minute cron inspects bounded hotel-work metadata and sends a
separate MCP event only when the next stage is ready. It does not run a model,
read Library archives, query a supplier, or write hotel facts. The existing
coordinator remains responsible for choosing the original country worker,
checking its actual result, and admitting one CENTRAL intake.

## Authorization and installation

The existing authenticated resource remains `/manager/ai-mcp.php`. Hotel tools
and subscriptions require an explicitly consented `hotel_work:write` grant.
Existing `queue:read prepared:write` grants retain their previous capabilities;
refresh cannot enlarge them. A hotel-only grant cannot read reply contexts.

Deploy through the ordinary PR, required CI and sole production deploy owner.
Migrations 070–072 contain metadata only. Deployment preserves unrelated
crontab entries and installs exactly one line:

```text
* * * * * HOTEL_WORK_TRIGGER=cron flock -n /tmp/max-search-hotel-work.lock /usr/bin/php <root>/tools/hotel_work.php tick
```

Deployment then runs `php tools/hotel_work.php verify-cron`. This observer never
invokes the worker: it requires two completed future ticks with an observed
interval of 45–90 seconds. A preexisting checkpoint, a repeated read of one tick,
or two ordinary manual invocations do not satisfy this check. The installed
crontab sets a fixed `HOTEL_WORK_TRIGGER=cron` marker, which is captured in the
private health record and required by the observer. This is operational provenance;
an administrator who can alter the crontab can also forge it. This proves the
observed server schedule, not a connected model or completed research.

`php tools/hotel_work.php status` reads private bounded health without loading
application configuration. The same health appears in authorized
`hotel_work_status`. `awaiting_connection` means the server tick ran without a
usable hotel subscription, not that the research queue was processed and empty.
Health omits queue IDs, callbacks, secrets, hotel facts and customer data.

Authorized `hotel_work_status` also returns `subscription_setup`: bounded,
read-only metadata for the same administrator's currently owned queue. Fresh
hotel authorization and queue ownership are checked before and after the read,
including when the subscription query fails. At most 20 matching stored rows
are inspected (a 21st row makes the projection unavailable). Other projects,
administrators, queues and event names are excluded before the limit.

The two `events` describe only the current connection: absence, ambiguity,
active verified registration, expiry, inactivity or unknown metadata, plus
validated expiration/verification/update/retry times, attempts and the last
HTTP status when known. `other_binding_rows` counts this same owner's retained
rows on earlier connections without declaring their grants valid. Those rows
never make a current registration ambiguous or eligible. Multiple current
rows remain `ambiguous`, including one active and one inactive historical row;
this is not proof of multiple active consumers.

The private `candidates` list exposes every scoped stored row's validated
subscription ID, administrator/connection identity, current-owner comparison,
state, active flag and validated metadata. Stored arguments are returned only
as the exact two expected filters when they match the scoped project/queue;
otherwise `filters=null` and `filters_match=false`. Arbitrary stored JSON is
never exported. `candidates=null` means unavailable, while `[]` means a known
empty inventory. No candidate is selected by order, age or filter match.
These identities are private owner diagnostics, not public health output.

The table does not store native task identity: `handler_task_id=null` and
`handler_binding_state=unknown_host_readback_required` are explicit. The host
must provide the subscription ID to task ID association, connector/connection,
event, filters, enabled state and observation time before a targeted repair can
be chosen. Do not derive that association from callback URLs or matching filters.
No callback URLs, secrets, event IDs or event bodies leave the service. The
projection performs no callback, renewal, dispatch or write, and does not enable
workers, authorize claims or override a private `dispatch_allowed=false` gate.

`available=false`, malformed metadata and row-limit results mean unknown,
not absent. `coverage=same_admin_owned_queue` does not describe the global cron
scan or prove a native task binding, successful delivery, or worker execution.
Even `active_verified` only describes stored registration metadata. A repair
must reconcile the original host registration and any prior renewal attempt,
then use its supported callback/challenge flow and verify a natural signed
delivery to the existing handler. Do not replay a claim or worker to repair a
subscription.

## Activate the existing owner

1. Rescan the connected MCP server's tools and events after deployment. Hotel
   tool metadata declares its separate hotel scope. With an existing reply
   connection, the implementation returns a tool-level OAuth challenge before
   storage access, requesting explicit consent for both reply and hotel scopes.
   This is the server contract, not evidence that ChatGPT displayed or accepted
   the linking UI. Verify the actual consent flow after deployment and keep the
   queue inactive until it succeeds. Deployment and token refresh do not enlarge
   an old grant. Invalid or revoked credentials still fail closed. After consent,
   confirm that both hotel events are discovered under the actual new grant.
   The challenge format follows the official authentication contract:
   https://developers.openai.com/plugins/build/auth#triggering-authentication-ui
2. Through the existing coordinator, call `hotel_work_create` with a unique
   queue ID and the independently checked current baseline SHA. Finite mode
   defaults to three batches. Continuous rotation requires `mode=continuous`
   and no `batch_limit`. Preserve the existing country-phase counter and choose
   the actual next country; do not replay an already accepted batch.
3. Subscribe the same owner to **both** `hotel_work.pending` and
   `hotel_work.attention`, filtered by `{project_key:anytour, queue_id:...}`.
   Each subscription uses its actual client-supplied callback and signed
   challenge. Only one active callback per owned queue/event is allowed.
   Keep `manager_replies.pending` and its subscription unchanged.
4. Verify a real `events/subscribe`, successful challenge and saved expiration,
   server tick, accepted signed delivery, exact queue claim and actual worker
   receipt. A discovery declaration or HTTP 2xx alone is not completion.

If the hosting UI cannot attach an event to the current owner, report its
actual capability limit. Do not invent a callback, target-thread field or hidden
hosted-status API. A new event must not silently replace the general roadmap's
hourly schedule or create a second hotel writer.

## Stage protocol

The queue rotates EG → TH → VN → TR, beginning at the explicitly selected
country. Each research stage is followed by one intake stage. Before any hosted
dispatch, the coordinator claims the exact current stage using a client-held
random claim key. `already_claimed_do_not_replay` is a reconciliation result,
not permission to invoke the worker again. After one supported dispatch it
attests the actual run ID with `hotel_work_started`.

The coordinator independently reads the saved packet and readback, checks
membership, old values, protected reservations and once-only ledger, then calls
`hotel_work_complete`. An intake must consume the exact preceding research
packet SHA. Every second intake also requires a checked criteria receipt.
Receipts are authenticated attestations; their hash format does not establish
the truth or contents of a remote file. Report processed, enriched, partial and
held results separately; a source-integrity hold is not a confirmed hotel fact.

A single shared HOTEL lane excludes concurrent queues, including queues owned
by different connections. UNKNOWN holds that lane and never expires into a
retry. Release is permitted only for an explicitly withdrawn unclaimed stage;
it does not cancel a hosted run. Reconcile uncertain external effects through
the existing owner instead of inventing a new run or releasing a foreign claim.

### Explicitly abandon an unwanted research batch

An owner may decide that an unfinished research batch is no longer worth recovering.
`hotel_work_skip_research` records that explicit decision without claiming that any
hotels were processed or accepted. This is an administrative mutation, never a
timeout, automatic retry policy, or alternative mode of `hotel_work_release`.

Before calling it, independently verify that the exact original hosted run has
stopped, or that **all** its external writes are isolated from subsequent work.
Keep that private readback and the owner's decision; pass their SHA-256 values.
The hashes are attestations, not server-verified proof. The tool does not cancel
ChatGPT work, fence Library files, or prove that an old writer is harmless.
Unknown external effects remain held. No synthetic stop/isolation evidence is
allowed merely because the owner accepts losing the batch's results.

Pin the queue, baseline, old binding, current authenticated caller, research
stage, already-bound original run and exact UNKNOWN receipt hash (or `null` for
a claimed stage with no receipt). Both canonical hotel grants must belong to the
same active administrator. A foreign owner, previously relinquished binding,
missing run, intake stage, changed pin, accepted receipt or resolution is rejected.
The old grant may remain active; no OAuth permission, token or subscription changes.
In particular, `queue:read` + `prepared:write`, the three reply-preparation commands
and `manager_replies.pending` remain unchanged.

Under the existing lane and queue locks, the operation appends the old run, claim
hash, state, UNKNOWN hash and decision/effects attestations to migration076's
audit. Original UNKNOWN receipts remain intact. It atomically skips the research
and its unperformed intake, moves only this queue to the actual caller when
necessary, and keeps `accepted_batches` and the criteria phase counter unchanged.
The shared lane stays with the same queue. `receipt_count` counts actual receipts;
`skipped_batches` reports skips separately. A repeated exact decision reads back
without clearing a newer claim, acknowledgement or run; a changed repeat conflicts.

The former stage cannot complete or resolve, and a relinquished connection cannot
reacquire this queue. The next country research stage needs its own fresh signed
pending event and exact `expected_pending_event_id`; the skip response is not a
dispatch instruction. `external_run_cancelled=false` is returned deliberately.
Finite queues still require their original number of accepted intakes. Rebuilding
discarded hotels later is new separately admitted work, not replay of the old run.

## Delivery and recovery

The server uses the canonical verified HTTPS webhook transport. Stable event
IDs and serialized bodies survive bounded retries; signatures have fresh
timestamps. Same-event backoff is respected, while a different ready stage
does not inherit the old stage's delay. Expiry, revocation, unsubscribe and
terminal callback failures stop delivery.

A delivered event with no claim after 180 seconds produces one separate
attention event with `dispatch_allowed=false`. A claimed or UNKNOWN stage also
emits a bounded attention event every 300 seconds after acknowledgement, so a
coordinator turn that ended before its child does not strand the queue. The
consumer must inspect only the existing exact run and push its verified receipt;
attention never authorizes research, intake, release, or another dispatch.
Duplicate acknowledgements do not postpone the watchdog, and a completed stage
clears it. An acknowledged callback is not proof the coordinator claimed,
researched, wrote or accepted anything.

`hotel_work_resolve_existing_run` closes an UNKNOWN result only with the retained
claim, original UNKNOWN receipt hash, and exact already-bound run and packet.
The original UNKNOWN receipt remains immutable; a separate append-only resolution
attests the later recovered result. An unknown dispatch with no established run
identity stays held; neither age nor an invented ID makes it safe to repeat.

After explicit hotel consent, `hotel_work_handoff_connection` may transfer the
same administrator's exact queue/stage/baseline to the current hotel connection.
Ready mode requires no claim or run and positive canonical proof that the old
binding is a known hotel grant of that same administrator, project and resource.
The old grant may still be active: moving this known idle queue does not revoke
credentials or change reply permissions. The shared lane and queue locks make
old-family claim and handoff mutually exclusive. A winning old claim blocks the
transfer; a winning transfer makes old-family operations fail ownership checks.
The stage ID stays unchanged, while delivery identity follows the new binding.
A connection that already relinquished this queue cannot reclaim it through
another handoff; fresh consent may use a new binding without revoking credentials.

Explicit existing-run mode still requires a canonically revoked or expired old
grant, the retained claim and non-null exact run ID. It preserves the state,
run, claim and UNKNOWN receipt and emits only attention. Missing or foreign
grants, noncanonical scope profiles, access/storage errors and client proof
booleans never establish ownership or retirement. Token expiry alone does not
retire a grant. Persist the nonsecret connection binding and stage metadata and
keep the claim key in the owner's private checkpoint. The new connection still
requires verified subscriptions; handoff does not create callbacks, expand an
old grant, start a run, or release a held operation.

### Read-only existing-run handoff diagnosis

For an already-bound original run, the existing hotel's
`hotel_work_handoff_preflight` takes the exact `queue_id`, `stage_id`,
`baseline_sha256`, `old_connection_id`, `expected_run_id`, and
`expected_caller_connection_id`. It never takes the private claim key.
The server checks the actual current OAuth hotel grant, the old canonical
same-admin hotel grant, and the single lane/queue row before examining the
provided stage, baseline and run. It repeats both grant checks after the
read. The existing append-only binding-relinquishment fence is checked
before eligibility: a former owner cannot reacquire the same queue even if
its credentials are again valid. A stale stage, baseline or run reports
bounded ineligibility; unknown or foreign ownership fails closed without
revealing another queue.

`eligible=true` means only that the old grant is *canonically retired*
and the pinned run metadata currently matches. It does not prove the
original worker's terminal result, independent file acceptance, the
private claim key, a native HOST subscription or the validity of future
events. It never transfers ownership, retires credentials, changes
subscribers, claims a stage, writes a receipt, or dispatches a worker.
`eligible=false` with `old_connection_not_definitively_retired`
specifically prevents an existing-run handoff while the old grant is
still usable. This diagnostic is not a repair for a disabled ChatGPT
Automations task or an unavailable original HOST action. An operator
must still resolve the original run and use the unchanged
`hotel_work_handoff_connection` authorization contract when eligible.
No second HOTEL lane or fresh country research may replace an original
claimed/UNKNOWN operation without the explicit owner-abandonment path above
and independently verified stop/isolation of its external effects.

If a connection changes after a claim but before a run is recorded, explicit
`handoff_mode=claim_authority` restores only access to that retained claim.
It requires a current same-admin hotel grant, positive canonical evidence of
the exact old hotel grant, the saved queue/stage/baseline and retained claim key.
The old grant may still be active. Under the existing lane/queue locks the
stage must be `claimed`, have the matching non-null claim, no bound run and
no current-stage receipt. UNKNOWN, READY, already-bound runs and same-binding
requests are rejected; `expected_run_id` and client dispatch-proof flags are
forbidden. Existing-run recovery retains its stricter retirement/run checks.

This mode appends the existing handoff audit and changes only the connection
binding and technical update time. It preserves execution state, claim, stage,
baseline, counters, receipts, delivery acknowledgements and watchdog fields.
The response states `authority_only=true` and `dispatch_allowed=false`;
repeating the exact recorded request is idempotent, including after later
progress, and cannot reset that progress. Old-family queue operations fail
after the transfer; the existing anti-reacquisition fence remains in force.
The retained claimed stage can emit only its ordinary attention event, never
a new pending/reclaim opportunity. Subscriptions and credentials are unchanged.

A missing server run ID does not prove that no external dispatch occurred.
Before any continuation, the SAME original owner must reconcile its existing
private durable intent and original worker evidence. An uncertain or already
attempted dispatch must not be repeated. Continuing the original authorized
first dispatch requires a verified not-yet-attempted intent, a durable once-only transition
before the external call, and the actual returned run bound with the retained
claim. An attention event or this authority-only response is never permission
to launch work. Keep the original claim key private; never publish it or replace
it to recover access. Reconnect the existing owner's event route only through
supported host operations and verify its saved subscriptions independently.

For a queue already owned by the current connection, `handoff_mode=ready` with
`old_connection_id` equal to that current binding is a one-time delivery resume.
It requires the exact saved stage/baseline, a READY stage with no claim, bound
run or receipt, and an acknowledged unattended delivery. The owner must also
verify its private checkpoint has no unresolved claim/dispatch intent and that
no hotel worker is actually active. An uncertain operation remains held.

The existing lane/row transaction appends a same-binding audit record once per
queue/stage; it does not change ownership, stage, claim keys or hotel data.
That record gives both readiness and unclaimed-attention deliveries a new event
identity. Untouched stages keep their previous event IDs. The ordinary server
cron delivers the new pending event; the resume call never dispatches a worker.
Repeated identical requests return the prior result without resetting a newer
acknowledgement, deadline, claim or run. Real authority transfers still enforce
the relinquished-binding fence; existing-run self-handoff remains forbidden.

Before resuming delivery, confirm the existing handler supports the optional
`hotel_work_claim.expected_pending_event_id` input. A pending event must carry a
fresh trusted signed `eventId`, matching the status `expected_pending_event_id`
and the saved task/queue/stage binding. Pass that received ID to the claim call;
never manufacture it from status. For a resumed stage the server requires this
input and compares it with the current delivery identity under the same lane/row
lock as the claim, so a pre-resume handler cannot claim after the namespace
changes. Historical unresumed claim inputs remain compatible. Apply event TTL
and the existing once-only admission checks. Attention permits reconciliation
only.

A resumed READY stage can receive one bounded automatic metadata redelivery if
its pending and unclaimed-attention deliveries were both acknowledged without a
claim, run or current-stage receipt. The existing server tick waits at least
60 seconds after the attention acknowledgement. This is delivery backoff, not
proof that a hosted run or private operation is safe. Only a valid original
same-binding resume belonging to the current owner is eligible; ordinary legacy
deliveries and a real connection transfer do not acquire this retry.

The lane/queue transaction records a separate append-only delivery-recovery
audit, unique for that queue/stage. It retains the original resume digest,
previous pending and attention IDs, and the stored delivery/deadline/attention/
update times before clearing only the current delivery pointers. The original
handoff record is unchanged. A fresh generation has new pending and attention
IDs; the ordinary event service builds a new signed body with a fresh timestamp.
Retries of that same new delivery retain its exact body. An old event or late
acknowledgement cannot claim or acknowledge the new generation. The existing
claim input and its atomic event fence are unchanged; no tool refresh is needed.

The server refuses this recovery while any relevant persisted hotel claim, run,
UNKNOWN or current-stage receipt exists. It does not read the owner's private
checkpoint or hosted worker state. Before claiming, the same handler must still
check private unresolved intents, all existing hotel jobs and file reservations.
On every pending invocation, save and read back a sanitized admission decision in
the same private checkpoint: actual received field presence and source event ID
when available, supported route/schema evidence, exact failed guard or successful
admission, and the observed current stage. Do not persist secrets or claim keys
in that diagnostic. An uncertain checkpoint write or missing trusted event ID
permits no claim; status must never supply a missing received ID.

After this one recovery, another unclaimed acknowledgement may produce its one
normal attention event, then remains quiet. It cannot replenish its budget,
rearm the old resume, admit attention, relax event TTL or restart a worker.
A second safe HOLD exhausts recovery without proving the original failed guard
has been fixed. Runtime acceptance still requires the fresh signed pending,
one actual research run, the matching CENTRAL intake and independently verified
saved evidence for the same packet.

Once a recovery audit exists, a rollback must retain its namespace, budget and
atomic claim fence. Do not deploy an older implementation that ignores this
audit: it could recreate a previously acknowledged identity. Use a forward fix
that preserves the audit; never delete its rows, reset the queue or migrate down.

### Explicit delivery for a corrected consumer after the recovery budget is spent

An owner can correct a consumer guard after the v1 recovery's pending and
attention have both been acknowledged without a claim. A healthy cron then
correctly remains quiet. Repeating the old resume, clearing an ACK or increasing
the v1 budget is forbidden. The separate `hotel_work_repair_delivery` operation
admits at most one explicitly authorized new delivery generation for that exact
queue/stage. It does not repair the host, launch a worker or prove that the
consumer is safe.

First call the read-only `hotel_work_delivery_repair_preflight` through the
existing hotel MCP resource with the current owner's `hotel_work:write` grant.
Supply `queue_id`, `stage_id`, `baseline_sha256` and
`expected_caller_connection_id` from the retained checkpoint. No new consent,
OAuth scope, subscription or credential copy is needed. The response exposes
bounded private server audit/ACK metadata, fixed guard reasons and, only when
eligible, these CAS pins:

- `expected_pending_event_id`;
- `expected_resume_sha256` and `expected_recovery_sha256`;
- `expected_ack_sha256` and `expected_state_sha256`.

This is the dry-run: it emits no event and changes no row. Keep the original
preflight response privately. A valid spent resume/recovery chain, exact current
pending and attention acknowledgements, settled deadline/backoff, matching
owner/connection/baseline/stage and HOTEL lane, READY/no claim/no run/no current
receipt, and absence of persisted active/UNKNOWN work are mandatory. Malformed,
orphaned or hash-mismatched audit data fails closed; status cannot replace an
unavailable audit. The response has no claim key/hash, callback, secret, hotel
fact or customer content.

Before any live repair, the current owner must separately save and read back
its fresh checkpoint, unresolved intent reconciliation, native job state and
file-reservation guards. Assign one executor; do not create a parallel live
writer. A corrected prompt digest and owner-request digest attest that decision
and text only, not host truth or absence of an external run. An uncertain
original dispatch remains held.

The designated executor calls `hotel_work_repair_delivery` with the same four
identity fields, all five exact preflight pins, `owner_request_sha256` and
`consumer_prompt_sha256`. The existing lane/queue transaction checks the pins
and admission guards again before appending the repair audit. Its unique
queue/stage constraint is the hard once-only limit, independent of a client
nonce. The immutable audit and request digest retain the original state and
predecessor resume/recovery evidence. A separate cursor on that record belongs
only to the new generation: the original queue ACKs and their delivery times,
resume and v1 recovery audits stay unchanged. Stage, counters, claims, receipts,
research skips and hotel data also stay unchanged.

Keep the exact request and returned immutable receipt. An exact repeat returns
that receipt even after a later ACK, claim or stage advance, without resetting
later state. A changed repeat conflicts and remains held. If the commit outcome
is UNKNOWN, reconcile with that same request; do not generate another identity
or use another resume. Storage or audit validation failure gives no admission.

Only ordinary cron constructs and signs the new pending body and timestamp.
The repair call never invokes delivery. Event ID calculation, claim admission
and delivery ACK use the same new namespace; a stale pending/attention or late
HTTP acknowledgement cannot affect it. A changed event ID discards the previous
frozen body and backoff; retries of the same new event retain identical bytes
and existing lease-token fencing. The handler still requires the genuinely
received signed event, freshness and all original once-only admission checks.

The new generation allows one pending and its normal unclaimed attention,
then remains quiet. It cannot automatically recover again or grant a budget to
the next intake stage. A real later authority handoff preserves the historical
namespace/budget and uses its own normal delivery cursor; the existing
relinquished-binding fence still forbids returning to the previous binding.
Rollback must retain this namespace and audit as well as the original v1 audit.
Do not deploy an implementation that ignores any recorded generation.

Finite completion releases the metadata lane and creates no fourth batch.
Continuous mode advances only after an accepted intake and its due criteria.
Neither mode modifies the legacy protected reservations or owns the actual
hotel business database. Stop future hosted triggers through the existing owner
when retiring the old rotation, after checking its exact current runs.

### One explicitly authorized producer after a terminal no-work run

A native run can finish HOLD before its assignment is bound. The bound
`current_run_id` remains that real canonical run. Never overwrite it, label a
different worker's packet with that ID, clear the claim, or use delivery repair
as an execution retry. `started` and ordinary completion retain their original
same-run guards.

The execution-attempt ledger supports one narrowly authorized additional
producer for an already claimed research stage. It preserves the original
claim, canonical terminal-HOLD run, earlier UNKNOWN request history and all
receipts. The fixed prior history is attempt 1 UNKNOWN and attempt 2 terminal
HOLD with no work; the new permit is ordinal 3 with a total ceiling of 3.
There is no fourth permit, refund after UNKNOWN, or nonce-based reset.
The ledger records authenticated owner attestations; it cannot inspect native
run history, authenticate a HOST result, cancel an external run or isolate
hotel files.

Before preparation the current owner must verify its exact saved checkpoint,
scope, native instructions and old assignments. A writer that has already
passed an old guard and can still write without the new admission remains a
HOLD unless its writes are actually isolated. The fencing readback digest is
an attestation of that check, not server proof. Do not infer isolation from
future OFF, a null `last_run`, elapsed time, or a successful ACK.

Use this order through the same existing hotel grant:

1. Precommit a literal token `T` in the exact saved worker prompt and assignment.
   Record their complete readbacks, operation, scope and owner decision. A worker
   must use the literal token in its own received instructions. It must not adopt
   another token or instance from a checkpoint, reservation or newly read prompt.
   `prompt_readback_sha256` hashes the complete materialized native prompt. That
   prompt contains literal `T`, but never its own hash. The immutable assignment
   payload contains `T`, scope/pins and that prompt hash; its saved bytes define
   `assignment_readback_sha256` before preparation. Do not hash the mutable whole
   checkpoint. Permit, entry and association receipts are appended separately
   and never change either frozen payload or digest. Current guard checks remain
   separate from this immutable assignment evidence.
2. Call `hotel_work_execution_attempt_preflight` with the exact queue, stage,
   baseline, caller connection and canonical `expected_current_run_id`. Keep its
   current state pin. An eligible metadata result does not establish native safety.
3. `hotel_work_prepare_execution_attempt` pins that state and the retained private
   claim key, records the two prior attempts and external readback attestations,
   and appends the sole permit. Preparation spends that extra unit before any
   HOST handoff. The tool does not dispatch. An identical repeat reads the prior
   receipt; it does not authorize another dispatch.
4. Every native invocation creates a fresh local instance `I`. Before web access,
   hotel facts or file writes, it calls `hotel_work_enter_execution_attempt` with
   its literal `T`, its own `I` and the exact frozen operation/scope/readback
   digests. The existing lane and queue transaction admits one instance only.
   A losing invocation holds and must never borrow the winner's `I`. An exact
   repeat returns `already_entered_do_not_replay`, not a new work authorization.
   An unknown entry result is reconciled against that same invocation; it never
   generates another instance or returns the spent permit.
5. The producer saves its packet and result with the exact `T/I` correlation.
   A native run ID is not required before this entry, avoiding a bind-after-run
   race. Before stage completion, the owner must independently read the real
   native result and saved packet, establish their exact token/instance/packet
   association, and call `hotel_work_bind_execution_attempt` with a fresh state
   pin and the actual `producer_run_id`. This appends a unique association and
   does not change canonical `current_run_id`.
6. Complete with the actual producer ID and packet in the ordinary receipt,
   plus `producer_association_sha256`. The server validates the winning entry,
   immutable association, retained claim and packet under the existing locks.
   Once a permit exists, the canonical HOLD run cannot newly complete through
   the old branch. Another producer ID or packet conflicts. Exact historical
   receipt readback remains idempotent.

The actual winning producer can have been created by a late old HOST command
that genuinely received the new frozen instructions. This does not establish
which HOST request created it. Request origin can remain UNKNOWN separately;
the audit must never relabel or erase that history. Safety depends on one
verified cooperating producer, not a guessed request-origin marker.

Accepted producer output is stored in the normal immutable research receipt
with its real producer ID. The earlier canonical run and all attempt evidence
remain in the append-only ledger. CENTRAL continues to require that exact
research packet and any due criteria; a permit, ACK, association or worker
summary alone never substitutes for independent saved-byte readback. Claim,
delivery generations, accepted counters and the next stage's budget are not
reset. New legacy completion, resolution, skip and authority mutations cannot
race through an active execution permit.

CENTRAL29 remains its ordinary first intake: a genuinely received pending, its
own first claim and pre-work writer admission for the same packet. A native
CENTRAL correlation token and WORKING CAS do not create another research
permit, TH claim or TH `started` call. The handler must retain these separate
stage identities and independently verify the intake's actual result.

All four new tools use the existing `hotel_work:write` scope. Entry does not
ask a worker to receive the handler's private claim key. Status exposes bounded
canonical/producer ledger metadata, without claim secrets, callback credentials
or hotel content. Forward migration 078 creates the audit tables; runtime does
not create schema. Rollback must preserve and honor any recorded permit,
entry, association and accepted receipt.


## Collector snapshot delivery

The existing HOTEL cron observes one approved desired snapshot in
`/var/www/anytoour/data/private/hotel-collector-ssh`. The release producer
places an immutable mode-0600 `v<VERSION>-<SHA256>.json` in that private
directory before atomically publishing mode-0600 `approved-release.json`.
The manifest contains exactly `schema: hotel-collector-release-v1`,
`version`, `sha256` and `bytes`. Its source must be the authorized dossier
snapshot. A manifest is a delivery instruction, not approval of any fact for
the serving catalogue.

The cron sends verified bytes with the existing forced-command SSH key and
records the outcome in `delivery-receipt.json`. The same version is confirmed
only by exact VPS version and digest readback. A lost acknowledgement leaves
the operation awaiting readback. HOTEL status reports the bounded receipt.

An authorized server-side release producer remains responsible for placing the
snapshot and manifest. Until they appear, the collection cron continues with
its active VPS snapshot.

For monitoring, request `hotel_work_status` with `view=summary`. The current
events, coverage, reasons, queue and delivery state remain. When candidate
rows are available the compact view replaces the inventory with its count
and a digest over sorted JSON rows. Unavailable inventory stays null. Fetch
the default response (or `view=full`) to verify identities and changes.
Neither view proves a host dispatch or authorizes a claim.
