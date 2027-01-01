# Ready release priority

## Fixed reconciliation of overlapping PR1596 and PR1597

The owner transferred the blocked work from the full Manager2 chat. The fixed
`ops/recover-pr1597-terminal-20261117` initial push is a metadata-only continuation,
not a deployment retry or general permission to free another publisher. Its
`prior_failed_wave_v1` record authenticates exact original failures, pending
installation receipt, nine skipped old children, current mandatory gates and both
unchanged bindings. Native source CI and independent review precede its only run.

PR1596 is explicitly superseded with its original verification incomplete; it is
never labelled installed-and-verified. The final existing recovery step updates
that record and reads it back before updating PR1597. Unknown or partial writes
stop without replay. A complete terminal requires both actual readbacks and the
successful native final step; the source records and failed runs are immutable.
Consumers validate the saved lineage rather than demanding that reused publisher
comments remain unchanged forever. Neither this continuation nor the future-wave
classifier authorizes moving main while the existing publisher is still held.


## Explicit continuation of the PR1505 pre-write read refusal

The original PR1505 installation and every original required gate succeeded.
Closer43231780686/attempt1 prepared and published its digest-bound terminal
proposal, then refused with `api_http_503` before the publisher PATCH. Its
failure remains immutable history. Pavel's subsequent continuation is handled
by one exact checked fast-forward of `ops/recover-pr1505-terminal-20261112` in the same
existing serialized tail, only after exact-source required PR CI succeeds.
This is neither a rerun nor a replacement installation or publisher. The first
source-accepted continuation43239070014 stopped at its initial context guard:
proof upload and terminal steps are explicitly skipped and its allowlisted
failure precedes every writer. Read-only observation43240168728 then proved the
genuine update event from658e387 to f4db027. The final continuation accepts only
the observed native update semantics and independently verifies the actual
predecessor jobs/logs before any write. The checked d6f732 continuation43243320862
also stopped during preparation on another503; upload/terminal were skipped,
and original diagnostics commit34f4a2c/publisher version remained exact.
Only the exact checked descendant in the same original branch update is admitted next.
GitHub run summaries can remain queued while their real Jobs are already running.
The continuation therefore requires its exact original source/run/attempt job to
be in_progress on an assigned positive runner, rather than using that summary
alone. A genuinely queued job, missing metadata or a different source refuses.

Inside this explicit continuation only, idempotent metadata GETs may perform
at most two additional reads after HTTP503 across each preparation/final phase,
with one second between them and the existing request/job deadlines. This
includes original immutable job logs/artifacts. No other HTTP error,429,
transport uncertainty, POST or PATCH is retried. Every final source, original
gate, owner/version and diagnostics compare remains mandatory after reading.
All metadata mutations retain their existing no-retry behavior. The common
read-only502/503 policy and the separate non-nesting legacy phase budget are
specified below; authority and evidence validation remain unchanged.

The fixed recipe pins the original SHA, proposal commit/blob/digest, failed
run/job and original publisher tuple. Before any write it authenticates that
immutable proposal and its original native artifact, failed job/step and
allowlisted 503 log outcome. It rechecks every original gate, installation,
ops receipt, PR binding, current main and unchanged owner/version. Unknown
writes, other errors, changed source/evidence and unavailable data refuse.

The actual continuation has its own native push/source/job identity in the
same versioned `deploy_status.json` closure. Its digest-bound artifact and final
successful step are required by consumers; the failed original step is never
reported as success. Only the continuation's single original attempt may
perform the one not-previously-attempted publisher PATCH and readback. Refusal
or an UNKNOWN write retains the record; no automatic retry, branch recreation,
secret, SSH access, live probe, schedule or new workflow/queue is introduced.
The fixed branch cannot update main. Normal releases retain their original
attempt1 validation and all existing verification rules below.

A small cleanup must not repeatedly advance main while a complete product package
is finishing its required checks. Priority is recorded in that product's existing
PR description. There is no new queue, scheduler, controller or deployment owner.

## A bounded reservation

The existing product owner adds exactly one hidden marker after finishing the
coherent source/test package and before its necessary final CI. Preserve the rest
of the PR description. Use the actual immutable head, current main and UTC times:

```text
<!-- anytour-release-priority:v1 {"head":"FULL_HEAD_SHA","base":"FULL_MAIN_SHA","started_at":"YYYY-MM-DDTHH:MM:SSZ","expires_at":"YYYY-MM-DDTHH:MM:SSZ","kind":"product"} -->
```

This is one metadata save, not another review or test run. The period is at most
30 minutes and starts now; future reservations and automatic renewal are invalid.
It protects a complete product, not speculative work, cosmetic refactoring or an
external wait. Read back the saved marker once if the save result is unclear.
The marker grants neither CI success nor a deployment lease.

A changed head, changed main, expiry, draft or closed PR releases priority.
An old marker never silently moves to a new source version. If several owners
reserve concurrently, the oldest start wins, with the lowest PR number as a tie
breaker. Only trusted same-repository PRs targeting main may reserve priority.

A confirmed production failure, lost lead or data-integrity incident can use
`kind:"incident"` and an `incident` field containing the existing exact
same-repository GitHub issue URL. The reference is an accountable attestation by
the existing owner, not automatic proof of an incident. A metric alone is not an
incident. Incident priority does not skip any CI, data protection or active
publisher. Do not create an issue or another approval chain merely for priority.

## Prepare a completed package once, before final CI

Manager2 PR1912 demonstrated repeated full CI on unchanged package bytes while
unrelated releases advanced main. Use the existing publisher's read-only
preparation command before refreshing a completed, reviewed product package:

```sh
GITHUB_REPOSITORY=pyatkoff/max-search-bot node tools/release_preparation.js PR REVIEWED_BASE REVIEWED_HEAD CURRENT_BASE CURRENT_HEAD
```

All four exact Git commits must be available in the server/GitHub checkout.
The reviewed pins come from the original owner-approved package, not just
whatever is currently on the branch. The command authenticates the unchanged
old/new Git blob, mode and path tuple for every change, rejects overlaps with
main and checks the existing canonical predecessor and priority admission.
It refuses an occupied/unconfirmed predecessor rather than triggering another
unnecessary final CI. It uses no write capability and never grants merge or
deployment authorization. No prior CI is reused for the changed main.

The existing product owner consumes a fresh plan only: for `refresh_once`,
integrate the returned main into the same PR using the existing expected-head
CAS, verify the resulting unchanged package and run the command again with
the new exact head. For `reserve_before_final_ci`, verify the current
main/head/body once more, then save the proposed single existing v1 marker
using the current PR metadata owner. Do not copy the marker across a head/base
change; an existing marker (even expired) prevents automated renewal. If the
PR changes or another reservation wins, stop. The existing full current-head
CI, final --admit, sole publisher acquisition, branch protection, installation
and terminal proof all remain mandatory. No new writer, scheduler, queue or
CI bypass is introduced. This is a preparatory CLI; it is not wired to
automatic publisher writes in this revision.

## Existing required checks

The required `regression` aggregate first requires every existing gate.
Only then it checks current main and all open PR reservations through read-only
GitHub API calls. The existing `guard`, full/component scope, MySQL, browser,
deploy, cron observations and post-deploy checks remain mandatory as before.

A malformed authoritative reservation, stale target/base, failed API request,
429, invalid response or incomplete snapshot fails closed. There is no retry,
alternate host, automatic claim renewal or mutation. Reads use a ten-second
deadline each and at most three pages of 100 PRs; reaching the limit stops rather
than assuming an omitted product has no reservation.

If only priority failed, wait for the stated owner or expiry/new input. Rerun
only the failed aggregate job, retaining the already successful jobs for the same
unchanged source and dependencies. Do not rerun the entire workflow, rehash,
repeat visual acceptance or add reviewers solely to refresh mutable priority.
A genuine source/dependency change follows the existing verification rules.

## Last admission before merge

Immediately before the ordinary publisher lease and expected-head merge, run the
same read-only decision with fresh main and the intended exact PR head:

```sh
GITHUB_REPOSITORY=pyatkoff/max-search-bot node tools/release_priority.js --admit PR_NUMBER FULL_HEAD_SHA FULL_MAIN_SHA
```

Use the existing server/CI read capability via GITHUB_TOKEN. Do not obtain it
from a forbidden host or print it. API-only coordinators may call the same
exported decision with the equivalent fresh main/open-PR snapshot. Manual
workflow_dispatch validates code but cannot grant merge admission.

On refusal, the existing owner keeps the same task. No new coordinator, chat,
publisher or status loop is needed. After admission, retain the fresh shared
publisher lease, branch protection, head CAS and all release gates. Revalidate
main if it changed before the operation; do not force a merge.

### Authenticate the previous technical release before another merge

Final `--admit` runs the existing canonical deployment resolver for the exact
current base after its priority/publisher decision allows the candidate.
Ordinary PR source CI retains its existing priority-only decision.

The read-only fence requires one original successful main-push Deploy, its
matching diagnostics receipt, the authenticated digest-bound terminal execution,
and the exact merged PR binding with its released issue1122 publisher. It reuses
the canonical installation and terminal-recovery validation, including already
supported typed continuations; an original failed run is never relabelled.
A pending record, active or failed original, ambiguous/incomplete history,
missing publication, held or changed publisher, changed diagnostics/main, or
an unavailable API stops admission. A different project's free record cannot
substitute. No installer, closer, check, business operation or write is started.

When the same completed publisher has already been acquired by this exact next
PR, admission authenticates its new pinned owner/version and current PR binding
in addition to the previous native terminal. It never requires the old free text
to replace the valid current acquisition. A different owner, changed binding or
version still refuses. Before acquisition the previous publisher must be free.

The final readback pins the same installation record and publisher version,
then refreshes main. Existing publisher serialization and expected-head merge
remain mandatory; these read-only snapshots do not claim atomic GitHub exclusion.
This preventive fence cannot recover the already-held releases in issue1599.

For the specific PR1630 → PR1631 transition, authenticate the original PR1630
installation when its successful closer found no publisher binding. The
read-only admission requires the pinned diagnostics blob, all original
mandatory gates, and the original closer with terminal publication and slot
release both skipped. It creates no PR1630 binding, terminal artifact or server
installation. PR1631 still requires its own ordinary binding before merge and
its own original completion receipt with technical gates.

The exact PR1933 → PR1953 transition uses the same read-only verification.
The original `db07796c` installation is Deploy `48327421828` attempt 1.
Closer `48329447001`, job `148393536496`, skipped both terminal steps because
PR1933 had no binding. The diagnostics blob, original gates and current main
must still match the pinned evidence. Only PR1953 can use this proof. It must
acquire its own ordinary publisher binding and finish its own Deploy and
technical terminal. No APP reinstall or historical slot update is needed.

Only PR2290 can use the original unbound PR2275 installation at
`b25cbd2d87c8026a91e586c42cef2ae39bd6e295`. Verify Deploy 52034958577
attempt 1, the pinned diagnostics blob, ops and all original gates.
Closer 52036616244 job 160895459247 explicitly skipped both terminal
steps and produced no artifact. The existing read-only verifier requires
that exact evidence. PR2290 still needs its own publisher, binding, CI,
installation and technical closure. Never replay or rebind PR2275.

The PR2275 proof also requires the two later read-only CI notifications
52129892673 and 52130774625 on that original main commit. Both were
cancelled, one at checkout and one during observation. Verify both pinned
source files, the workflow, each exact first-attempt job and runner, and all
step results. Neither notification can count as a successful check. Missing
or changed evidence and other unknown cancellations still stop admission.

### Reconciliation of the superseded PR1701 slot

The original PR1701 Deploy 45499396729 stopped before credentials after main
advanced. Only the subsequent original Deploy 45501864193 installed both PR1701
and PR1706. PR1706 had no publisher binding, so the original closer completed
with the proof upload and terminal write explicitly skipped.

The existing serialized recovery job admits one initial owner push of
`ops/recover-pr1701-terminal-20261125` at its exact CI-checked source. It
authenticates the original installation, the binding from PR1701, the skipped
old downstream wave, the original successful diagnostics and the later refused
diagnostic attempt. The recovery binds its proof digest to the native job,
publishes the proof artifact, and makes one terminal write to the original
publisher. The original application receipt remains readable by the deployed
resolvers. No installation, business job or diagnostic rerun is part of recovery.

Final admission on the exact PR1706 base independently authenticates that native
proof and the publisher readback before allowing a fresh ordinary claim.
Ambiguous reads or any unknown write stop recovery and do not authorize a retry.

### Continuing an already admitted publisher

A reservation created after the existing publisher was acquired must not make
that same publisher wait for a candidate which cannot yet acquire its busy slot.
The same authorized owner may repeat final admission with the exact original
head/base and the publisher ID, author ID and timestamp saved by the original
acquisition readback:

```sh
GITHUB_REPOSITORY=pyatkoff/max-search-bot node tools/release_priority.js --admit PR_NUMBER ORIGINAL_HEAD_SHA ORIGINAL_MAIN_SHA --publisher COMMENT_ID OWNER_ID ACQUIRED_AT
```

This is a continuation of successful ordinary admission and acquisition, never a
way to acquire, renew, transfer or release a publisher. Do not discover an old
busy record and treat it as permission, substitute a new head/base, or copy
another owner's binding. The expected tuple and source identity must come from
that owner's original acquisition evidence. API-only callers pass the same
`publisher: {comment_id, owner_id, updated_at}` in explicit admission context.
This relies on the existing trusted sole-publisher operating contract: the
current tuple authenticates the current bound record, not historical execution
of the earlier priority decision. Required source checks and head CAS remain
mandatory. Ordinary required CI has no publisher continuation exception.

The guard validates every reservation, the target's existing
`release-slot-close:v1` binding and the exact active issue #1122 comment. It reads
that comment again after refreshing the target and main. Only reservations
starting strictly after the recorded acquisition are excluded for this owner,
including later incidents, which already cannot preempt an active publisher.
Earlier or simultaneous reservations retain the ordinary priority decision. A changed source, main,
binding, owner, version or record; malformed metadata; incomplete snapshot; or
failed API read stops without fallback, mutation or retry. Thirty minutes is the
reservation limit, not a publisher lifetime. Age never frees a busy publisher.

The reads are bounded and perform no writes. This is not atomic GitHub exclusion;
the existing owner must still avoid concurrent changes to its admitted record.

This gate protects required CI and the documented merge path. It is not an atomic
GitHub merge queue and cannot stop a privileged bypass or a new reservation made
after its last snapshot. Existing publisher serialization remains necessary.
Do not claim platform-level atomic exclusion or change branch protection as an
incidental part of this feature.

Release the publisher after the original installation and mandatory technical
gates finish. A separate external/browser acceptance remains with its owner and
must not hold the shared release slot. Neither this rule nor reservation expiry
waives a failed installation, data protection or any required gate.

## Verification and rollback

Priority cases live in the existing required CI-scope regression: deterministic
ownership, expiry, source/base changes, trust boundaries, incident priority,
malformed metadata, pagination, API/rate-limit failures, explicit final admission
and CLI failure without a read capability. They never contact production.

Revert this feature through the normal checked release if its admission is
defective. Preserve all pre-existing tests, release leases and production gates.
Removing a reservation is an explicit metadata release by its owner, not a way
to bypass a failed source check.


## One proved unstarted PR1506 TLS gate

Original Deploy43250756234/a2 is successful with install/smoke/diagnostics_attempt1;
successful parents and installed verification were not repeated. The sole
original TLS child43254816916/a1 failed at read-only resolution on explicit502,
before SSH preparation and strict TLS, both skipped. Original closer43254816784/a1
failed preparation; its upload and terminal were skipped. This fixed continuation
does not rerun those workflows or relabel their failures.

After exact-head Regression and guard success, one genuine non-force update of
the same existing ops branch fromcb98b8ba4f51080d28a5096b62a9bae7c65380bc may
start the existing TLS workflow and metadata-only closer on that checked source.
Before TLS credentials, the helper authenticates that original complete job/step
history, exact502 log, installed pending record/commit/blob/digest and original
publication, successful recovered Deploy, all diagnostic stages, exact merged
PR binding and unchanged publisher tuple. It rejects executed/missing/ambiguous
original protected steps, attempt2, forced/recreated/foreign refs and changed main.

The existing TLS workflow performs only the originally unstarted check against
the same installed application SHA. Its original successful native push/run/job
and actual strict TLS step are required; manual, scheduled and synthetic probes
cannot substitute. The serialized metadata job has no SSH credential. It waits
at most3minutes for that one native child, authenticates every other original
gate and records the actual new TLS producer under typed unstarted_tls_v1 lineage.
The failed originals remain independently authenticated history. Preparation,
native digest-bound proof upload and the single publisher PATCH/readback remain
ordered as before; failed/UNKNOWN writes hold without replay. After actual FREE,
the protocol source is installed through ordinary fresh admission.


## PR1921 post-install gate continuation

The existing TLS, MAX, Telegram and release-health Monitor jobs admit one
checked fast-forward of `ops/recover-pr1921-terminal-20261208` from the exact installed
`597ba988608322f5cb73ea878af5f1cc96f87019`. Admission requires the same publisher
and current main, exact-head CI on #1923, the successful original Deploy and
its digest-bound publication, and the original pre-SSH failures. If the Jobs API retains the literal upload
step expression, the exact completed upload and its verified, run-scoped ZIP
must additionally prove the record commit, blob and SHA-256. The original
pending artifact is pinned by ID and archive digest. The classifier
keeps the canonical zero-step activation. The Monitor continuation is health
only. The original notifications, schedules and installation remain outside it.

The existing metadata-only terminal job binds the four new native producers and
the unchanged original successful gates to the original installation. It
publishes the digest-bound terminal proof before the single slot update. Missing
or ambiguous evidence, source changes and an unknown write outcome retain the
existing ownership. The original failed checks and closer remain failed in
GitHub history.

## Automatic terminal update

PR1529 has a separately owner-authorised, fixed metadata-only continuation after
its terminal record was proved written but the original upload/terminal steps
were proved unexecuted. The existing recovery job accepts one genuine creation
of ops/recover-pr1529-terminal-20261113 at an exact-source CI-accepted descendant
of8d6ac35dd17614b2cadb3aa3af7637c74280c01c. Its unpublished_terminal_v1 lineage
names the real new native producer and preserves the failed original. Every
original successful installation/gate, both immutable record digests, original
failed job/log/source, unexecuted upload/terminal and exact original owner tuple
remain mandatory. The existing job has no server credential. Changed main,
source/owner/record, missing CI/publication and unknown writes hold without
replaying installation or repeating a mutation. This is the explicit one-time
PR1529 exception, not general permission to replace a failed closer. Normal
installation of the protocol correction follows only after actual accepted FREE.

The existing post-deploy workflow `modeled-conversion-value-export.yml` now has
a metadata-only `release-slot` job after its unchanged `configure` job. It uses
the same existing workflow serialization. No new workflow, schedule, business
operation, check dispatch, publisher, queue or customer notification is created.
The closer has repository contents write only for the existing public-safe
diagnostics result, actions/PR read and issue-comment write permission. It has no
deployment credential and cannot change main or deploy. Its content writer uses
the fixed diagnostics ref, preserves the existing public JSON allowlist and
removes legacy raw captures; it never commits a downloaded diagnostic archive.

Before the normal expected-head merge, the **same authorized publisher** writes
its one existing issue #1122 record as the exact text
`PR1234: выпуск занят`. Do not create a second record or repurpose another
owner's record. In the existing PR description, bind the read-back comment ID,
original author ID, exact source head and comment timestamp:

```text
<!-- release-slot-close:v1 {"comment_id":123456789,"head_sha":"FULL_40_CHARACTER_SOURCE_HEAD","owner_id":123456,"updated_at":"2026-11-03T19:00:00Z"} -->
```

The IDs and timestamp are the real API readback, never guessed. For a Deploy terminal, only a merged
same-repository PR with that exact merge SHA and source head is eligible.
No marker means no automatic write; old releases are not replayed or relabeled.
This opt-in concerns the technical shared slot. A separate browser/user or
natural-monitor acceptance remains with its current owner, outside this slot.

The original successful main-push deployment starts the existing tail. It waits
for the original deployment, retired-domain guard, strict TLS, MAX and Telegram
health, both diagnostic workflows, dedicated selection host, and the canonical
modeled-conversion monitor to finish
successfully for the same source. The installed pipeline-activation workflow is
also classified: its original run and sole `activate` job must succeed when the
original deployment commit carries its approved activation marker. Without that
marker the original job must be explicitly skipped; workflow success alone does
not prove a safe skip. Missing commit metadata, unexpected activation, missing or
extra jobs, failed activation and unknown outcomes retain the slot. This closer
only reads that existing workflow's metadata; it never requests activation or
changes a schedule. The existing optional configuration job must
be successful or explicitly skipped. Scheduled/manual checks cannot substitute
for original post-deploy runs; duplicate origins or incomplete snapshots stop closure.
The narrowly admitted verification-only second attempt below is the sole rerun exception. An unclassified new post-deploy workflow also stops closure until
its gate is included in the same checked package; it is never silently ignored.
For an ordinary installation, the existing deployment and diagnostic telemetry
must also match this exact source and deployment run. For `application_unchanged`,
the original accepted installation telemetry continues to identify A; the versioned
repository release identifies R and authenticates that inheritance. The closer
also proves that automatic child jobs executed only their finite metadata steps
and skipped the protected operations. No new live probe or acceptance is run.

A same-source scheduled monitor may independently create a skipped activation
while the original deployment tail is running. The closer classifies that child
separately: the exact origin ID must identify a completed original scheduled
monitor with a `success` or `failure` conclusion in this repository and on main.
The child must retain that exact origin and the current source. If GitHub
attributed the child to main after a push, the monitor source must be the current
deploy commit's first parent. The monitor must have started before the current
deploy was created, and the child must have been created at or after the deploy.
Only a completed
child with one original `activate` job,
explicitly skipped and with zero steps, is excluded from release candidates.
The original deployment monitor's activation remains mandatory and is the only
activation written into the terminal proof. A failed independent scheduled
monitor remains a failure in the observed metadata; neither it nor its skipped
child becomes accepted release evidence. In particular, a scheduled consumer
refusing a still-pending release cannot make its harmless child a new closure
gate. Cancelled, pending and unknown parent outcomes still refuse. A pending
independent child shares the existing finite metadata wait; it cannot silently
permit closure. Duplicate
origins, unproved source transitions, wrong repository or attempt, failed or executed jobs, incomplete
metadata and API failures retain the publisher. This classification starts no
monitor, activation, installation or retry and changes no workflow or schedule.

Pending gates are read together every 20 seconds for at most 18 minutes within
the existing server job. Completed gates are not rerun. Failed/cancelled/skipped
mandatory gates, changed main, unavailable/ambiguous metadata, API refusal,
rate limiting and timeouts stop without freeing the slot. Common metadata GETs
may repeat only explicit502/503 responses at most twice within the existing
20-second total request deadline, honoring Retry-After and cancellation. No
transport/decoding error,429, other HTTP response, POST or PATCH is retried.
The fixed1505 continuation disables that common read policy and retains its
original shared phase ceiling; retries cannot multiply across both layers.

On `gate_deadline`, `release_slot_pending` names the missing original workflow
files and the exact IDs/statuses of still-pending runs. Independently scheduled
children also retain their scheduled-parent ID. This bounded diagnostic contains
only fixed workflow names, validated IDs and allowlisted states from the final
snapshot; it includes no raw API response, log, customer data or credentials.
It neither changes the finite wait nor permits a retry or terminal mutation.
This forward correction does not retroactively close an already failed closer.

An original consumer of an ordinary push installation may briefly await one narrowly pending
Jobs API snapshot before any protected operation. The original Deploy and its
exact required jobs must already be completed successfully; every required step
must be either completed successfully or explicitly `in_progress` with a null
conclusion. The consumer shares one 30-second monotonic budget across its proof
reads, permits at most two additional jobs snapshots ten seconds apart, and
rechecks the same source, attempt, job identities and current main. Missing,
duplicate, failed, skipped or unknown required steps and changed authority still
refuse immediately. Only the explicit common502/503 GET policy applies to API
refusals; all other errors stop. A still-pending snapshot exhausts the bounded
wait without granting acceptance. Manual/scheduled consumers, admission and
recovery attempts receive no such wait. This is read-only metadata convergence
within the original run, not permission to rerun a consumer or replace a failed
original gate.

After a successful diagnostics ref update naming the exact written commit,
the publisher checks that commit's canonical record. If the branch still
returns the precise prior commit, blob and digest, it may wait 2, 4 and 8
seconds for visibility within one 30-second budget. Only the reads of that
ref and its record are repeated. The final blob, digest and ancestry checks
still apply. No write can be repeated. A rejected request or uncertain response
does not qualify for the wait.

Before the one terminal update, the same closer prepares `pending_terminal` in
the existing `deploy_status.json` using a non-force diagnostics ref update. The
next job step binds the exact record digest into its original GitHub
step name and uploads the small publication proof. A write or upload failure
retains the publisher. Later consumers require that original digest-bound step
and the successful final terminal step; a record alone or an expired/downloaded
artifact cannot manufacture acceptance. No fail-capable publication follows the
terminal PATCH. Unknown writes are reconciled by reading the original state,
never blindly repeated. After an uncertain transport/decoding result from the
one diagnostics ref PATCH, the existing publisher may prove that exact write
through read-only commit/blob/digest and ancestry checks. Explicit HTTP refusal,
a contradictory returned SHA, unavailable evidence or a different lineage still
hold the slot. This does not authorize another mutation, a new installation
receipt or retroactive recovery of an earlier failed run.

Immediately before the one update, the helper rereads main, original results,
PR binding and the exact publisher comment/version. It updates **only that
comment** to `PR1234: установлено, выпуск свободен` and reads it back once.
An already terminal record is a no-op. A changed record is never overwritten.
An uncertain write/readback result is UNKNOWN: inspect that same record and
original run to establish the outcome; never resend or switch hosts.

GitHub issue-comment edits do not offer atomic compare-and-swap. This narrow
update therefore retains the existing exclusive-publisher operating contract
and serialized post-deploy workflow, with a fresh version check; it does not
claim a new platform-level lock. The publisher must not edit its admitted record
concurrently. Stop on a conflict instead of taking over another owner's work.

Behavioral failure, provenance, waiting, mutation and idempotency cases run inside
the existing CI-scope regression. Its existing workflow-wiring test also checks
permissions, exact checkout, dependency, timeout, and the allowed triggers.


### Independent Manager3 operations

The existing caller, production mutex and #1122 record serialize both APP
and Manager3. Each publish, restore or retire uses a fresh admission and its
own original command. Verify a ready UI-only PR, current head, tested merge,
all three CI aggregates, exact installed application, prior version, publisher
binding and PRICE window. Follow the [transition table](../manager3/README.md#independent-releases-after-the-initial-trial).
Shared runtime, authorization, port and publisher changes require APP review.
The [Manager3 PHP release](MANAGER3_OPERATION_V2.md#independent-server-command)
uses a separate server-only PR and manifest under the same gates. Never put PHP
in a UI package. Each command changes a single registry.

The original successful dispatch must have exactly the prepare and interface
jobs and a digest-verified `manager3-confirmed-<run>` archive. The existing
release-slot job checks the direction, pin and evidence. It uploads
`manager3-rotation-<closer>-<proof digest>` and reads it back, checks all four
current and four retained HTTPS resources, refreshes the admission and restores
the exact installed APP terminal. This leaves an independently published UI
active when appropriate. No APP deployment receipt changes. Check the original
terminal job and read back the same comment before using the next acquisition.
Expired commands, pending state, incomplete inventories or uncertain writes
halt the affected operation. Do not retry or release the slot manually.

### Reading the #2067 continuation across an APP update

Publication 49696262569 succeeded on APP 1ac8d1e7. Its original closer
49696595073 failed before terminal publication. The existing owner completed
the operation in 49778694535 after observation 49778694550. Preserve the
failed run and both archives. Never rerun or relabel the original.

For the first compatible APP transition use the independently checked
read-only admission source d1980975edfe2839934ccaebf0783b53d83d9aab on that
exact base. Check both the free and bound publisher with the canonical
`--admit` protocol. Keep the installed writer contract unchanged. Once the new
APP is verified, ordinary admission checks the new deployment and operations
on its own SHA. It needs no historical exception for later releases.

`tools/manager3_ui_verify.js` authenticates the recovery for that publication
only. Across APP updates it counts all intervening UI requests, excluding
only two pinned observations whose publishing jobs demonstrably skipped.
Any other operation invalidates the historical active-version claim.
Missing or expired evidence stops verification. Recheck both HTTPS sets
and distinguish technical verification from a signed-in manager session.

### First Manager3 interface return on an installed APP

The existing serialized `release-slot` job also accepts the original successful
`Manager3 interface request` **rollback** on installed main. It runs no value
operation and uses the same comment writer. This path does not install APP,
change diagnostics, mark an open PR as merged, or release a still-active UI.
The initial **activate** keeps the APP slot occupied. Both commands require
the same authorized publisher, the same occupied version of the installed
APP comment, the same ready interface-only PR and the same reviewed CORE.

Before the terminal write, the job verifies both original dispatches, their
jobs and digest-checked artifacts. It checks all four restored HTTPS objects
and all four retained URLs. Preparation records the pair under
`manager3-return-<closer run>-<proof digest>`. The final step reads that
publication back and repeats admission, including the original APP proof,
current PR checks, priority, owner, comment timestamp and command expiry.
Only then may one edit restore the original installed APP's exact terminal.
No other release can use this proof in place of its own Deploy gates.

Confirm the original terminal step, successful closer run and comment readback
before the next acquisition. A free-looking comment alone is insufficient.
On missing evidence, drift, timeout, or unknown write, keep the acquisition
reserved and reconcile the original IDs. Never retry a terminal write or
dispatch a substitute. GitHub provides no atomic comment CAS. Single ownership
must continue through readback. A refused dispatch can be excluded from a
concurrent Deploy only with authenticated evidence that the publisher never
ran and every job of its separate child skipped without steps.

## Recover unfinished verification without another installation

The same Deploy workflow retains six executions (including the two source matrix
lanes). Its source-result aggregate is now the first step of deploy, before
checkout or server credentials. It rejects any installer attempt other than 1.
All sync, migration, ownership, profile, private-log probes and snapshot export
remain in that first installer. The existing verify job follows installation.

After a failed verification, the same publisher may request exactly one native
rerun of that failed verify job. This is not a rerun of Deploy, source checks,
successful siblings or post-deploy workflows. Before protected access, the
metadata-only admission requires the original failed push, unchanged exact main,
merged PR binding and active publisher version. Complete job history must prove
that every source check and installer succeeded in attempt 1. GitHub's copied
successful parents are accepted only when all execution timestamps, runner and
step metadata are identical; a real second installer execution is refused.
Attempt 3, cancelled/unknown history, missing metadata, API refusal and 429 stop.

Within verification, a successful check, transfer, status, publication or cleanup is reused.
A negative published result is refreshed when the failed check/transfer recovers.
The original private snapshot has a SHA/run-owned directory outside the webroot,
one sealed archive and transfer checksum. A failed export is an installer failure
and cannot use this recovery. Failed transfer retains that exact snapshot; it
never regenerates diagnostic input. Cleanup follows successful transfer/status,
reconciles an already absent directory and never deletes original logs or data.
Raw diagnostics are never committed to the public diagnostics branch.

Status and its original digest-bound publication are distinct outcomes. If only
publication failed, recovery binds the same immutable status without writing a
new installation receipt. If only cleanup failed, the accepted original status
and publication remain authoritative. A successful status alone cannot replace
missing publication proof. The unchanged-application route requires attempt 1;
this recovery remains limited to unfinished verification of a real installation.

Existing post-deploy workflows record the upstream deployment ID and attempt in
their run title. Activation records its exact monitor ID and attempt. On recovery
the closer may ignore a first-wave result only with an exact original-parent
title and API proof that every job was skipped with no executed steps. Executed
monitor/notification/configuration/activation work is never silently replayed.
All seven mandatory gates still execute once after successful verification.
The closer itself remains attempt 1, revalidates recovered job history and final
telemetry, and performs the same single publisher PATCH/readback. No new timer,
workflow, queue, publisher, customer message or failure experiment is introduced.

Recovery is effective only for releases containing this package. Do not repeat
an accepted older installation to obtain the new workflow layout.



### Proposed read-only evidence for #1979 and #2165

This review source is separate from APP. Keep it out of the installation tree.
Its only target is #2165 at f6072365 on 31f34c0a. The proposed change needs
independent acceptance before use for a publisher handoff. Preserve the active
Manager3 installations. The original failed Deploy 50434122377 stays failed.

The observation from #2166 (50477759308, attempt 1) found the clean installed
#2161 checkout, unchanged writer state and two stable Manager3 histories.
Both publication jobs skipped. The scope of this evidence ends when either
operation history advances, the artifact expires, or any of the pinned inputs
changes. Supply the original 836-byte ZIP 17305807584 as
`APP_2166_OBSERVATION_ZIP`. The reader authenticates its bytes against the
live artifact metadata. The ZIP alone cannot authorize any operation.

Use the existing installation verifier, previous interface verification,
priority rules, exact binding, before/after checks and protected merge process.
Check the installed-to-trial Manager3 contract in the trusted full checkout
again immediately before any handoff. A failed or ambiguous result retains
the original lease. No retries of #1979, edits to Manager3, alternate
publishers, or changes to the deployment workflow. The new deployment must
obtain its own complete original evidence and terminal receipt. Stop on any
unconfirmed outcome. Discarding this review source leaves the current
admission and both applications untouched.
