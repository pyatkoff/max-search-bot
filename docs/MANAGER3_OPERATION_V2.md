# Manager3 operation grants

This is a staged protocol. A prepared tree has no authority to publish.
The repository's Ready, CI, priority and production checks still apply.
Use the original APP publisher, installed main, shared production-deploy group
and all four server locks. Never merge the UI PR.

## Transition

1. Verify the original APP and UI receipts, both HTTPS sets and the free
   APP terminal. Check PRICE and operator holds. A changed journal validator
   is incompatible with an active old package. Use the existing verified
   retirement process for that migration. Never edit the pointer manually.
2. Install the dual reader first through a normal APP release. It understands
   v1 and v2 journal entries and issues only v1. Verify a free terminal and
   keep this APP as the rollback baseline. Validate the unchanged session,
   access revocation, cleanup and both response profiles on synthetic data.
3. Enable the v2 issuer only on that baseline, through another APP release.
   Rebuild the reviewed UI from its actual source against the new installed
   tree and check all four assets, including changes absent from main.
   Rehearse both orders in a disposable registry before production.
4. After the first v2 entry, never roll back to a v1-only journal reader.
   For an APP rollback to the dual reader, first prove the matching UI
   restore or retire and the bundled pointer. Preserve the entire journal.

## Independent server command

First install the APP reader and publisher with the UI bundled. Verify the
installed APP, the unchanged access checks and the original UI receipts.
This route requires an existing confirmed UI rotation. Keep the two registries
outside the checkout. Preserve both journals across migrations and rollback.
Once the server registry exists, keep a reader for both registries in APP.

Use one ready, owner-authored PR from `server/m3-*` with a single commit
directly on installed main. Review the complete PHP diff as production code.
Only edits to services/Manager3ReadHttp.php and services/Manager3ReadV1.php
are eligible. The installed port, host, session, authorization and storage
remain in APP. The process shares PHP privileges with APP. A server release
is a trusted code deployment, never an upload from the interface.

Require regression, guard and screenshots on that exact head and merge.
Use the UI command format below with a new grant and a separate line
`<!-- manager3-server:v1 FULL_SOURCE_SHA -->`. Use the version from
`manager3_server.project` and the previous **server** version. Keep this PR
open without merging. Use the same single publisher, mutex, priority and
four locks. A UI grant cannot switch PHP. Verify the unchanged companion
journal and the exact installed APP. The archive and retention rules below
apply to both commands. For PHP verify both anonymous denials at the canonical
read endpoint, the selected version, no-store and no cookie. UI publication
continues to require all eight current and retained asset checks.

Restore uses the top server publication on the same APP. After a compatible
APP change, retire requires a fresh review with identical PHP files and host
contract. Use a separate grant in either case. A pending attempt, mismatch
or uncertain result blocks both writers. Never repair a pointer manually.

## Independent UI command

The workflow file remains `manager3-ui-route.yml`. Its v2 name is
`Manager3 independent interface v2`. The legacy APP closer listens to the
v1 name only. This prevents a delayed empty child from being attributed
to a later APP commit. Unknown legacy children still stop that transition.

Read the exact free APP terminal in #1122. The UI command never takes or
rewrites that comment. Its own PR contains one single-line HTML comment.
The format is `<!-- manager3-operation:v2 CANONICAL_JSON -->`. Use the
deployment release canonical serializer without its trailing newline.
Bind action, pr, base, source, version, previous and slot. The slot contains
comment_id, owner_id, updated_at of the free APP terminal and a separate
grant_at UTC second. Issue a unique grant after the free observation and
any previous operation. Its lifetime is bounded by 30 minutes. Preserve the
exact source, CI, tested merge and original dispatch. No repeat attempts.

Before requesting its sole challenge, the v2 receiver probes the APP
monitor locally. Only an initial flock conflict can wait, for at most 30
seconds within the original grant. It releases the probe before asking
GitHub to revalidate the command. No reservation or pointer change is
possible during this wait. The probe gives no authority. The five-second
decision still starts at issuance and the complete ordered set of four
locks still shares at most one second within that decision. A new conflict
can still stop the run. Even a failed probe is an unconfirmed delivery
requiring reconciliation. Never repeat the dispatch.

The original run seals the uploaded archive ID and SHA-256 in a successful
readback step after the locked switch and both HTTPS checks. Admission reads
the native jobs, exact archive bytes, publisher, installation and receipt.
A failed informational child has no terminal write. Two native histories can prove absence of a write. One is failed preparation
with a step-free skipped writer. The other requires successful preparation,
failure of the separate admission step without server credentials, the exact
reviewed job layout, explicitly skipped switch and archive steps and no artifact.
The intermediate decision stays in the runner's private temporary directory.
Its digest, the original preparation binding and locked reauthorization are
mandatory. Never apply this proof to the older combined step in #2075. A missing receipt, changed owner, ambiguous history, pending writer or lost
result stops release.

Before enabling the route verify the sole publisher's archival handoff.
Preserve the byte-exact original verified ZIP in this repository on the
manager3-receipts branch as manager3-receipts/RUN_ID/ARTIFACT_ID.zip
before seven days elapse. Do not unpack or re-encode it. The workflow
does not have repository write access. A transport error, early deletion,
different native digest or failed terminal cannot use this path. After
expiry the original successful job still has to authenticate the ID and
SHA-256 of the entire ZIP. An absent copy stops the transition.

## Retain the native ZIP

Use the trusted issuer checkout immediately after verifying the original
UI run on its installed APP. Use the same pins file as manager3_ui_verify.
Keep the existing publisher as the only writer.

1. Run `node tools/manager3_receipt_archive.js export pins.json /absolute/new-directory`.
   The parent directory must already exist. This rechecks the original
   command, current installation, both HTTPS sets and the live artifact.
   Only a new local file is created. The reported state is local_only.
2. Through the authorized publisher preserve exactly the reported path on
   the dedicated manager3-receipts branch. Use create-only semantics. Never
   replace a previous file, force-update a ref, or resend a write if its
   outcome is unknown. If the branch or authorization is missing, stop the
   archive transition before enabling v2. The verifier cannot create it.
3. Run `node tools/manager3_receipt_archive.js confirm pins.json COMMIT`
   with the full archive commit SHA. This independently reads both sources
   and checks that the tip stayed fixed. Only copy_confirmed proves storage.
   Record run, artifact, commit and digest in the handoff. The limit for
   this Contents API path is 1 MiB. No workflow permissions change.

After restoring to bundled, the rollback APP can read the v2 chain. Once
the journal contains a v2 entry, do not dispatch a v1 UI write on that APP.
Restore the v2 issuer through the normal APP path before the next UI grant.

## The first v2 attempt on APP e61003f1

Run 49875425629 failed during the server step. Keep #2079 and its original
grant unchanged. Neither the lock diagnostic nor expiry proves absence of
a write. The independent, read-only job 153759189856 in 49893133267 inspected
the exact installed APP after expiry under all four locks. It observed the
eleven-entry chain ending at retirement 49850575632, bundled, no pending
operation and no package or record from the failed run.

Both readers require the original jobs and the exact native observation
archive 17042892588 for this single failure. An altered history, missing
or expired observation stops that transition. Use the reviewed correction
for free and bound APP admission on this base. Preserve the journal and
use a fresh UI review and grant on the next verified installation. Never
replay the failed dispatch. Initial lock labels are diagnostics only.

## Committed publication #2087 on APP 5e17cd16

Keep the original dispatch 49909874713 as a failure. Its switch and upload
succeeded on the first attempt, but the terminal read returned HTTP 404.
Do not replay it. The original, unchanged archive is 17048254715. The first
read-only inspection 49921350445 stopped without producing evidence. The
separate approved inspection 49925835284 checked both histories, the native
receipt and both HTTPS sets. Under all four locks it confirmed the original
intent at position 12, the active pointer, no pending operation, the unchanged
writer and both PHP sets. Its archive 17057707074 matched the independent
prediction recorded in #1122 before either inspection.

Only this exact history has a separate proof. Both inspections must have
skipped both publication jobs. The historical verifier authenticates both
ZIPs, all three first attempts, the original installation, binding and source,
and the entire intervening Manager3 inventory. Any other UI request through
the locked observation stops this proof. After it, verify the exact profile round trip below before accepting
#2087 as restored. Later refusals require a separate v2 grant, verified
first-attempt no-write jobs and zero artifacts. Every grant must follow the preceding completion.
Require APP ancestry from the original base through those heads to installed main.
Recheck the same runs and job evidence across verification. A change, unknown
result or later switch stops this proof. After seven days the matching native bytes of
each evidence file must be retained separately on manager3-receipts under
its own run and artifact IDs. Never fall back on a failed download, an
early disappearance or changed metadata.

For the first compatible APP release use the separately reviewed read-only
admission on 5e17cd16 recorded in #1122. Require confirmed copies, both free
and bound admission, normal CI and the unchanged installed writer contract.
Do not merge the temporary admission or inspection branches. The successor
uses ordinary admission on its own SHA. Verify the original publication
across this transition. The locked observation describes the pointer at the
time of inspection. A signed-in manager session is a separate check.

## Profile round trip on APP e2abef8d

The #2100 v4 review preserved the four #2087 resources and selected full.
The original dispatch 50025828278 switched and uploaded ZIP 17101298503.
Its final inventory check failed with publication_artifact_missing. Keep the
native failure. The later appearance of the ZIP alone proves no transition.

The #2101 observation 50032495237 on b6ae50a0 skipped both publishing jobs.
Its ZIP 17104797736 matched the prediction recorded in #1122 comment
7802453044 before reading. Under the four locks the installed reader
confirmed position 13, full over conditional, both PHP resource sets,
unchanged writer and no pending command.

The #2102 caller on 25e607a0 accepted one new grant on #2100, on the same
installed APP and original merge. Restore 50041968530 returned to #2087.
Its successful native readback and ZIP 17108369238 bind the inverse pair.
All three original archives were confirmed together on manager3-receipts
commit 0924a98703cc542dc36e358441b3724a7a3c858f. Do not merge any of
these three reviews or repeat any command.

When verifying #2087, read the complete interval across branches. Authenticate
all three native job histories, the installed APP record, preserved ZIPs,
the full and conditional profiles and the bundled links. Require native
artifacts until expiry. Verify later no-write attempts against the restore
completion time and APP ancestry. The locked observation describes the
instant before return. A signed-in session remains a separate check.

For the first compatible APP use the separately reviewed read-only admission
recorded in #1122 for the exact target. Require both the free and bound
checks, immutable copies, the ordinary production gates and automatic slot
closure. Subsequent APP admissions use the installed issuer on their own SHA.

## Failed publication #2124 on APP dbbf09fc

Keep failed run 50182456144 and its grant unchanged. The monitor lock
diagnostic alone cannot establish the result. After the grant expired,
the independent read in #2127 (run 50188095982, job 154778031324) acquired
all four locks. Both writers were skipped. The read confirmed bundled UI
and PHP, 19 UI entries and two server entries, no pending operation and
no failed-run entry or staged release. The report matched the digest
recorded before the inspection in #1122, comment 7822114760.

For this attempt only, both readers authenticate the original job histories
and observation ZIP 17177938815. Its unmodified copy was confirmed on
manager3-receipts at 2a765bab98b6a5597fc214fb3a6daa5d385fd6d7. Only the
original is eligible during the first seven days. Later, if the original
has expired or is absent, the retained ZIP must match its exact digest.
A changed history or missing proof stops release. Never repeat the original
dispatch. Rebuild independent releases on the newly verified APP and obtain
fresh grants. Check both PRICE collection and subsequent publication before
selecting the window.

## Failed publication #2131 on APP d725f692

Run 50195204461 stopped on the monitor lock. Preserve this run and its
original grant. After expiry, #2133 read both journals under all four
locks in run 50199932392, job 154818434721. Both writer jobs were skipped.
The observation matched the SHA-256 recorded in #1122 before the read
(3b4426b7cd72cb7576b69e2c2ad23927191fa1ebbae3a4668e82c78426d615f5).
It recorded both bundled versions, 19 UI and two PHP entries, no pending
operation, no staged release and no entry for either failed attempt.

Both readers require the corresponding job histories and original ZIP
17183582613 under the same retention rules as #2124. The verified copy at
manager3-receipts commit d16d5e1b2e2d3d3b46720f16be617551b19c6032 has
SHA-256 0d982788aa8738cbe2aea9f296f1944749f262024b14897e432ee524d0c899af.
The independent proof for #2124 remains mandatory. Any mismatch stops
publication. Never repeat the failed dispatch or reuse its grant.
