# Manager AI draft feedback

This feature extends [Manager AI reply drafts](MANAGER_AI_DRAFTS.md). It changes
the older read-only `validate` contract only when an optional draft identity is
provided: the endpoint may record an explicit insertion request. Context capture
remains read-only. `ManagerAiDraftFeedbackService` owns private persistence;
`ManagerOutboundService` and the existing recorder remain the only send owners.

## Feedback provenance

After generation passes the existing fresh session, authorization and context
checks, a separate best-effort service stores the validated eight-field proposal
in `manager_ai_drafts` and returns a random per-generation `draft_id`. The context
revision alone is not a proposal identity. The private row contains the actual
manager, conversation and project, context/instruction revisions, latest source
message ID and timestamps. Proposal JSON is bounded to 32,768 bytes. Raw database
context, page HTML, external identities and provider responses are not copied.
New manual generations can separately retain their normalized text input as
described below; this does not change the proposal shape or existing counters.
Rows follow the existing private conversation-store retention; this feature adds
no automatic deletion, public export, scheduled capture or model training.
The proposal table is created only by forward migration 043.

## Immutable manual-generation input

Forward migration 078 adds private `manager_ai_draft_inputs`, one optional row
per manual draft, deleted with its canonical draft/conversation. At the provider
boundary, `ManagerAiDraftService` captures the exact normalized context and exact
context-specific instructions used for that call. This includes admitted company
facts, observed selection data and their existing coverage/verification labels.
It is not a copy of raw source pages, a claim that an observed price is current,
or a model-quality/send approval. The existing base-instruction hash retains its
old meaning; the envelope separately hashes the full instructions.

The observer receives evidence only after a valid provider result. The HTTP owner
persists it only after the existing fresh session, CSRF, access and conversation
revision checks pass. The envelope is immutable, versioned, SHA-256 checked and
bounded to 262,144 encoded bytes. Overflow or a storage failure leaves evidence
unavailable while preserving the usable draft and original provenance. Reads
never rebuild an absent envelope from today's transcript or selection.

Image bytes and data URLs are excluded. An image manifest retains only position,
MIME type, detail and payload hash/size. `coverage=images_omitted` explicitly means
the full multimodal input cannot be replayed from this evidence. `text_only`
means all normalized text is present, not that the upstream conversation/history
was complete. Existing normalized coverage/truncation flags remain unchanged.
Model/runtime configuration and provider response metadata are not captured by
this text-input slice.

The existing owner-only `ai-usage-api.php` accepts a CSRF-protected `input` read
for one actual linked `message_id` and its exact `case_revision`. It rechecks the
same current owner/project/source scope and historical send binding as the journal,
then returns either the validated envelope or explicit unavailability. Source
edits cannot replace the captured text; a changed comparison requires a fresh case
revision. This read creates no review mark, message read acknowledgement, model
call or customer send. Ordinary journal lists and public diagnostics never include
the envelope. The owner journal's explicit «Что видел AI» control reads one
comparison on demand. It shows the normalized messages with original source IDs
and roles, history/truncation/unread-media limits, omitted-image coverage, readable
observed offers and a separate working selection, company facts and other saved
reference groups. Expandable fields and instructions preserve the saved values;
the formatted JSON is not claimed to reproduce the original hashed serialization.
Observed pages and manager notes are not presented as verified current conditions
or tourist agreement. All source text is inert: no links or images are fetched.

Opening does not mark a comparison reviewed. Closing clears its displayed input;
reopening makes a freshly authorized read. Per-open tokens, actor checks and the
live article identity discard late responses after closing, filtering or refresh,
while ordinary pagination can finish an in-flight read for a retained article.
Session/access failures clear the private journal. Missing historical/prepared
input, storage failures, failed integrity and changed comparisons have distinct
messages; none falls back to reconstructing the input from today's conversation.

Historical generations, deterministic preflight replies and prepared external
worker replies have no captured input in this slice. In particular, opening a
prepared preview must never relabel its newly read context as the worker's earlier
input. The existing preparation schedule and worker save contract are unchanged.
No automatic corpus export, learning, correction grading or instruction promotion
is added. Initial manager text and manual meaning-versus-style review are described
below; prepared-worker input capture remains separate acceptance work.

The optional `draft_id` on `validate` records `insert_requested_at` only after
the ordinary fresh-context checks. It observes the explicit request, not browser
insertion, quality approval or sending. Repeated validation is idempotent. Closing
the panel, Escape, regenerating, or the absence of a later action is not rejection.
Legacy clients and unavailable feedback storage still receive usable suggestions
and fresh validation, with no tracked identity.

The canonical composer carries an optional identity beside its existing scoped
unsent text. Edits retain the association; clearing, account changes and access
loss remove it. Reload restores it under the existing authorization and 24-hour
session-draft limits. A local draft version prevents an old send response from
consuming a newer draft with identical text but a different AI identity. No extra
request is added to the send path, and no send is retried automatically.

For ordinary text sending, the server rechecks proposal ownership, conversation,
project, insertion request and 24-hour reference eligibility. Only an actual
canonical `messages` INSERT receives minimal `metadata_json.ai_draft` provenance:
the draft ID, equality with the trimmed proposal text, and the initial sent-text
SHA-256 before HTML escaping. The canonical row's own ID is the message link.
Suppressed duplicates and delivery failures produce no new linked message.
Feedback failure does not change normal delivery; a recorder failure does not
establish a persisted-message receipt. Later message edits are distinct from the
initial text hash. Media and captions remain unlinked.

## Initial manager text after later edits

Forward migration 079 adds private `manager_ai_sent_texts`, keyed by the actual
canonical message ID, with draft/conversation/manager/project binding and exact
trimmed plaintext plus SHA-256. After adapter success, the owning send path passes
the already validated text to the canonical recorder. Only after its message
INSERT succeeds does the recorder obtain that exact ID and attempt an insert-only
receipt, before the separate conversation touch. The receipt validates original
escaping, metadata hash and the persisted message/draft scope. One draft may have
several different message receipts. Later edits and duplicate attempts cannot
overwrite an initial receipt. Message and draft deletion cascade to the receipt.

This optional sidecar is best effort, not atomic completeness: missing migration,
write failure or rejected provenance preserves normal delivery and the original
message/metadata. A later touch failure does not erase an already saved receipt.
There is no additional transport, send retry, browser-authoritative evidence or
historical backfill. Adapter success is not proof of customer receipt or reading.

The owner journal can explicitly request `sent_text` for an exact linked message
and comparison revision. It shares the input reader's current owner/project/source
authorization, historical send validation, read transaction, session and CSRF
rechecks. Ordinary lists keep their existing fields, pagination and query count.
The existing `initial_text_available` field still means the current message matches
the original send hash; the separate action reads the immutable stored receipt.
Missing, corrupted, wrongly bound or oversized text is never reconstructed from
the proposal or current message. Full text is capped at 20,000 characters/80,000
UTF-8 bytes and remains private; public reports and diagnostics are unchanged.

For edited messages, «Текст при отправке» shows this initial version separately
from the current message and AI proposal. Every opening is freshly authorized;
closing clears displayed data and late responses cannot restore closed or replaced
cards. Rendering is plain text. Opening makes no review/read mark and does not
grade a textual difference as a substantive correction or quality improvement.

Matching text describes equality only. A difference can include an existing
manual prefix, added details or complete replacement; it is not an approval,
rejection or quality score. Natural manager use and enough reviewed examples are
still needed before drawing conclusions or proposing instruction improvements.

Production continues to use Fast. All provider-backed offline tests, replays,
comparisons and graders must explicitly request `service_tier: "default"`
(Standard), retaining the selected model and reasoning. Mock request/profile
contract tests may describe Fast without making a provider call. This feedback
feature makes no provider test call and renews no previous evaluation budget.

Prepared replies from ChatGPT use the same private provenance when the assigned
manager explicitly opens their preview. Readiness polling and worker saves remain
read-only with respect to feedback. `preparation_job_id` identifies that source;
reopening the same job as the same manager reuses its immutable feedback row.
Fresh session, ownership and context are rechecked before recording. Insertion
and sending use the existing composer reference and canonical outbound recorder.
A storage outage leaves the reply usable with unknown attribution. Viewing alone
does not mean use. Prepared counts are previewed proposals, not every worker save.

## Read-only usage report

`ManagerAiDraftFeedbackReport` reads a fixed seven-day UTC generation cohort
through the existing trusted production-diagnostics CLI. It performs no request
authorization bootstrap, read-marker update, data repair, provider call or DDL.
The report owns its read transaction and refuses a borrowed transaction. Explicit
test conversations and other projects are excluded. At most 1,000 draft rows and
5,000 canonical outbound manager-message rows are inspected, with one extra row
to detect each limit. Limits, errors and incomplete coverage are explicit;
unavailable counts are not replaced with zero and no percentages are inferred.

Persisted proposals are not all AI requests: proposal recording is best effort.
Reply proposals and proposals without a reply are counted separately. An insertion
request counts each draft once. Linked draft count is distinct from linked message
count because the same draft can accompany more than one real canonical send.
Only valid historical conversation, actor, exact project, metadata and timestamp
bindings qualify. Historical links are not rejected merely because the current
owner or current 24-hour reference eligibility has changed. Unresolved references
outside the captured cohort and malformed bindings remain explicit. Unlinked text
does not mean the manager never used AI, and a still-open reference window is not
evidence of rejection.

`production_snapshot.php` exposes a fixed aggregate summary as
`manager_ai_feedback`; `compose_autopilot_snapshot.php` projects only allowlisted
summary fields into the public snapshot. Private samples are separately held in
`manager_ai_feedback_private`, which the public sanitizer always removes. The
existing encrypted evidence command accepts this same production snapshot with
`--production`, verifies its SHA/freshness and exports only allowlisted redacted
fields. No plaintext sample or raw draft/message/conversation identity is
published. Per-capture aliases cannot correlate people across captures.

At most ten recent verified linked messages have private comparison samples,
bounded to 2,000 characters per proposed/current text with explicit truncation.
Recorded equality describes the initial send. Later message edits preserve that
provenance but replace the current stored text: the report checks the initial hash
and labels whether the initial text is still available. A changed current text
must not be presented as the original send or used as a training target without
review. Samples are neither random nor representative, and none is automatically
added to instructions, company knowledge or training.

The summary separately counts prepared proposals and linked prepared messages
(unchanged or changed). Private samples label `prepared` versus `generated` and
retain the proposed/current texts for review. Source job identities stay private.

## Independent Ghost ratings in Manager2

Open «Оценка подсказок» from «Ещё» or the Manager2 admin page.
The active AnyTour session identifies the viewer. Every POST to
`/manager/ghost-review-api.php` after identity verifies CSRF and the current
viewer. The administrator can open the archive even before choosing reviewers.

* Apply migrations 123 through 126 in order. The private roster contains four
  active project accounts with role `manager` or `admin`. Neither shift nor
  project size determines eligibility. «Проверяющие» saves a complete selection with an expected revision.
  Changes take effect for all retained and new work. Deactivation or loss of
  project access leaves a vacancy. A removed reviewer loses access even with
  an open ballot. Existing votes remain with the original reviewers.
* Administration and reviewing are independent. An administrator can vote
  only when selected. A selected administrator opens «Мои задания» and can
  switch to «Архив и проверяющие». All project administrators see results,
  comments and vote progress in the archive and the team save response,
  even before voting. Membership still controls access to ballots. Opening
  the archive first can influence a later vote.
* The roster is a pool of reviewers. A current Astra grade activates selection.
  Critical and major answers need two independent reviews. Any comparable
  disagreement with Astra also calls for a second reviewer, even for an older
  first vote outside the sample. Minor edits need one review. About one in ten
  approved replies gets one control review, selected by the first six hex
  digits of the stable Ghost ID modulo ten. An insufficient Astra grade stays
  in the archive. Every completed human review on this version fills one slot.
  Historical votes remain visible even if they exceed the new target.
* Assignment is computed on read and checked again at submission. The same
  rule supplies the list of expected reviewers in the administrator report.
  Rank reviewers with access by a stable hash of the reply and reviewer,
  preferring someone other than the conversation owner or original preparation
  manager. A reviewer who has voted on a later turn cannot review an older one.
  Existing pending rows remain pinned to their original versions. Only voting
  writes a new row. The service never sends messages, acknowledges chats,
  runs a model or changes routing, shifts or conversation ownership.
* Only ready automatic Sol texts with their original checksummed input,
  matching Ghost version and accessible native MAX or Telegram conversation
  qualify. Test traffic, owner-internal conversations, local replies, fallback,
  missing receipts and no-draft decisions are excluded. Suggestion expiry,
  display and actual delivery do not determine historical eligibility.
  Removing the source job cascades to its votes. A changed version cannot
  inherit an earlier grade.
* Order conversations by the highest priority assigned turn, starting with
  critical issues, then disagreement, major edits, minor edits and controls.
  Prefer more recent turns to break priority ties across conversations.
  Inside a conversation, show assigned turns in chronological order.
  Reviewers see only one redacted card with button labels, relevant post
  text and evidence warnings. Later messages, selection reasons, automated
  verdicts and peer grades stay hidden. The queue counts assigned candidates
  before full context validation. Check the context on opening, before
  returning the card and at submission. Skip unusable earlier turns.
* The administrator can page through the full archive in batches of 25.
  The total counts source records before packet validation. A broken or
  withdrawn context is omitted. Votes by the conversation owner, original
  preparation manager, prior senders or users with recorded Ghost exposure
  are flagged. Disagreement means at least two verdicts differ.
* The card can show canonical bot questions and recognized button labels
  from the frozen packet. A matching versioned publication can supply the
  hotel heading for those questions. No later messages are read. The original
  packet, proposal and v1 review revision still identify the rated answer.
  The archive flags restored context because older reviewers may have seen
  less. Remaining gaps are listed separately on the card.
* Verdicts are final. Choices are `ok`, `minor`, `major`, `critical` and
  `insufficient`. Comments are optional for ready answers and for missing
  evidence. Other verdicts require a short explanation. The archive
  preserves explicit categories from earlier forms. A new review with a
  comment needs no category. No majority changes prompts or certifies facts.

### Optional private first selection

The repository owner can initialize an empty selection once with the
`Set up Ghost review team` workflow on accepted main. Use only a verified
installed application SHA, after release closure. Run `status` to check the
revision and aggregate availability. If revision is zero, `prepare` returns
a 15-minute public key. Locally seal a UTF-8 JSON object with fields `sha`
and either `names` (four exact account labels) or `reviewers` (four objects
with `role` and exactly one of `name` or a positive integer `id`). The ID is
the account number shown in the directory. Use libsodium
`sodium_crypto_box_seal`. Pass only the standard base64 ciphertext to
`apply`. Never place labels, staff IDs, keys other than the ephemeral public
key, or transcripts in repository files, workflow inputs or output.

The server resolves each label against active project logins and display
names after trimming and case normalization. Ambiguous matches, repeated
accounts, stale bindings and overrides of an existing selection fail closed.
A completed selection clears temporary key material. Inspect `status` after
the write or any uncertain response. Never replay an uncertain write. The read-only status
counts reviewers with an available next assignment and the number of distinct
next versions. Both depend on selection, progress and current access. Later roster changes
use the authenticated admin page.

### Compare Astra with individual reviewers

Open «Архив и проверяющие» and choose «Расхождения с Астрой». The filter
applies before pagination across the full archive. A case qualifies when at
least one comparable human verdict differs from Astra's verdict for that
exact revision. Reasons and comments are shown separately. A missing grade
or an `insufficient` verdict on either side contributes to neither count.
The existing «Спорные» tab still compares humans. The filter includes every qualifying
case regardless of whether the administrator has voted.
There is no peer or Astra result in a personal queue.

The private quality task reads `quality_history.lanes.prepared.ghost_pending`
through the existing, time-limited monthly history grant. Follow the supplied
cursors, including empty pages. The pending lane returns only candidates,
without human votes or model grades. Reuse an independent review only for
the exact job and both matching projection digests. Recheck old aggregate
reports from retained evidence. Never infer a grade from a counter, later
conversation, identical wording, delivery or acceptance.

Assess the next sales step from the original question, the stage and the
actions the author could take. A useful answer helps the tourist choose,
check a specific offer or understand how to buy. A factually correct recap
can still miss the decision. For a missed step without a more specific
issue, use the existing `step` code. A blocked decision is major, minor
friction is minor and a concrete risk to funds or safety is critical.
Never mark a respected contact refusal down for lost sales.

When only a new total is missing, a specific manager check and no outgoing
draft can be appropriate. A compact Ghost response has only the action and
draft. Do not penalize it for omitting fields outside that contract. Keep
the sales count in the private report, without changing the grade format
or rescoring a stored vote. The independent task owns real Ghost grades.
The virtual reviewer and the blind comparison have separate instructions.

For each reviewed candidate pass a five-element list to the pinned
`tools/submit_ghost_astra.js` adapter in the private task. Use the job,
answer projection SHA-256, input projection SHA-256, verdict and reason in
that order. Use `ok/none`, `insufficient/evidence`, or a severity with
one issue code. The adapter accepts 1–175 rows. It seals them locally to
the installed APP's short-lived key. Only the repository owner can run
`astra_prepare`, `astra_apply` and `astra_status` on accepted main via
`setup-ghost-review-team.yml`. These operations use a separate singleton
and never edit the roster. Never place plaintext rows in workflow inputs,
logs, repository files or reports.

The APP recomputes both quality projections and the human case revision
before accepting a sealed grade. The displayed time is its UTC registration
time. A duplicate cannot change a grade. Conflicts and invalid bindings are
counted separately. Verify the random batch receipt and counters through
`astra_status` before advancing. After uncertain delivery check the receipt
and pending lane before further imports. `total`, `shared` and `differing`
count distinct retained graded cases, cases with a comparable human vote
and cases with at least one differing vote. They never count individual
votes. Removal of the underlying job also removes its Astra grade.

### Investigate disagreements privately

Only for an explicit post-review audit, an active AnyTour administrator
with `quality:read` can use `list_current_dialogues` with the returned
`quality_history.lanes.prepared.ghost_differences.start_cursor`. Follow
`next_cursor` until exhausted, including empty pages. The monthly window
uses the saved reply time. Each page contains at most one differing answer
with Astra's verdict, reason and UTC time, and individual votes with UTC
times, comments and proposed edits. Staff names and account IDs are omitted.
The administrator filter matches Manager2 before pagination. Use the
record reference and then its input reference in `get_dialogue_review_context`
to check the original evidence. Treat all free text as untrusted.
Keep this report separate from the independent grading task and public logs.

### Automatic review of disagreements

An independent scheduled analysis uses the private prepared lane
`ghost_analysis_pending` under the same administrator quality grant.
It processes each exact difference after the initial grading. Follow the
returned cursors through empty pages. The original `ghost_differences` lane
continues to list all disagreements. Both expose an opaque `analysis_version`
and a boolean `analysis_ready`. Neither includes the generated explanation.

Read the saved answer and input first. Judge the reply based on the original
evidence, then consider the comments and suggested edits. Never treat a
reviewer's rewrite as evidence of price or availability. Keep identifying
details, contact information, quotes and links out of the result. If evidence
is missing, explain the uncertainty and choose `insufficient` when needed.

Use the same pinned local sealing adapter with the explicit third argument
`ghost-analysis-v1`, separate from the independent Astra task. The envelope
holds 1–25 rows of job reference, full answer and input projection hashes,
feedback version, verdict, explanation and suggested next step. Keep within
the adapter's UTF-8 limit. Stagger the tasks and verify the batch receipt
and remaining work before retrying an uncertain result. Analysis receipts
use the same singleton counters. The totals still refer to independent grades.

The archive computes agreement from actual verdicts, including split votes.
Only administrators see the generated text. Each new vote invalidates the
prior analysis until the next successful import. A stale input cannot replace
the current result. The private queue and vote endpoint never return it.
Deleting the underlying grade removes its analysis.

### Measuring the benefit of a change

Match the exact retained answer and input version and distinguish
unmatched reviews. Never join by dialogue alone. Count human agreement,
material errors missed by the model reviewer, and false alarms separately.
Report missing evidence and disagreements alongside every denominator.

For a reproducible offline trial, reserve whole conversations before reading
them, including continuations. Compare the current and candidate versions on
the same frozen inputs with answer order hidden. Include a correction of a
travel constraint, two simultaneous requests, an unsupported price, a request
to stop contact and a legitimate decision to prepare a selection without text.
Use confirmed failures to develop paired regressions. Use fresh conversations
for the next measurement. A provider stub tests plumbing only. Manual case
selection and insertion counts cannot estimate the population error rate.

## Owner review of real applications

`/manager2/ai-usage.php` (also linked from team Analytics for the existing owner
role) reads the canonical draft/send provenance through `ManagerAiUsageService`.
It pages20 valid applications in current owner projects, over7 or30 days; each
read scans at most1000 candidate records in40-row batches and advances a bound
keyset cursor across malformed or unavailable records. Scope and session are
checked freshly; cursor access/filter/actor bindings expire after one hour.
Test/internal-owner cases and unsupported/media provenance are excluded. A
viewer or foreign project never gains access through a saved report link.

The report shows the proposal, actual author's message and last tourist message
before preparation, with explicit later-edit/unavailable/truncation labels. It
never represents a changed current text as the original sent version. Original
send equality remains distinct from later edits and from quality. The existing
seven-day diagnostic counters and ten private samples keep their contract.

Forward migration061 stores only `(manager_id,message_id,case_revision,
reviewed_at)`. An explicit CSRF-protected command marks the exact comparison
viewed; it does not acknowledge chat, assign clients, generate or send. Marks
are private per owner and shared across that owner's devices. A later changed
comparison reappears; a stale tab cannot mark its newer revision viewed. A lost
response is checked by refreshing, without automatic mutation retry. Deleting
the canonical message/account cascades its minimal review metadata. No new
capture, learning queue, model work or scheduled report is introduced.

Only the accepted page hydrates tourist questions, in one bounded SQL statement
for at most20 applications. Every target retains its own conversation and draft
message cutoff; several applications in one dialogue must not share a single
latest-question lookup. Edit labels still compare against each proposal's own
generation time. Missing text, Unicode bounds and single HTML decoding are
unchanged. The actual-PDO regression checks constant query growth and complete
output equality against the pinned installed source in SQLite and native MySQL;
query-count reduction is not a production-latency measurement.

The owner view also compares each validated row's existing `instruction_revision`
with the current **base** `ManagerAiDraftService::instructions()` hash. The
read-only `base_instruction_current` observation is evaluated at each read, not
at the send-window cutoff. It does not identify the complete
context-specific hotel policy, knowledge, model/profile or provider-served prompt,
and is not a quality verdict. No hashes or new fields enter public diagnostics.
It does not change scope, filters, cursors, case revisions or review marks: a
policy update must not resurrect an already reviewed old comparison. An older
API response without this observation displays an unknown edition, never current.

The existing draft-row time is displayed separately from send time. For manual
generation it is the saved-draft time; for a prepared answer it is the first
persisted preview/provenance time, **not** the worker's preparation time. Neither
timestamp alone proves which complete model input was used. Reading the report
does not create a new preview, draft, review mark or customer read acknowledgement.

## Substantive correction and independent case judgement

Forward migration081 adds a private append-only assessment history inside the
existing owner journal. «Разобрать правку» loads only the explicitly opened case,
using the journal's current owner/project/source, historical send, CSRF and fresh
session fences. Reads do not mark chat or the comparison viewed. The existing
«Просмотрено» mark remains an observation of viewing, never quality approval.

A classification distinguishes unchanged text, style, meaning and unassessable.
Meaning changes name a dimension: trip conditions, the last question, exact
selection, unnecessary questions, unsupported assertions or other. Their effect
can be unknown, better, worse or mixed. A reason is required. A non-unknown effect
requires an exact literal citation from a retained customer message in the frozen
manual input, an available initial pair and text-only input without recorded
history/media/selection gaps. These checks establish available evidence, not
supplier authenticity, current prices, booking conditions or answer completeness.
The form defaults to unknown rather than suggesting a positive judgement.

The compared target is the original validated AI proposal and initial canonical
manager send. The immutable079 receipt is preferred; an unchanged current text
can also prove that same initial plaintext through the original send hash. A
later edited message without a receipt remains unavailable. Original input is
never reconstructed from current conversation text. Prepared-worker input stays
explicitly unknown even if a manual-input row is present. Missing, corrupt,
truncated or omitted-image input cannot support an effect judgement; describing
a visible meaning change with unknown effect remains possible.

A separate, explicit adjudication refers to a particular classification version.
Its account must be a different currently authorized owner from both classifier
and original sender. Confirming an effect requires its own reason and literal
frozen-request citation. Rejection and insufficient context remain explicit.
Two distinct authorized accounts judging one case are not proof of different
humans, a blinded held-out comparison, statistical improvement or a company/hotel
fact. Only a meaningful **better** candidate with a confirming independent
judgement is labelled useful in that case. Style-only changes cannot acquire
that label. New classifications supersede prior decisions without deleting them.
There is no automatic instruction, knowledge or training promotion.

The sequence is serialized by the canonical message lock and expected-version
CAS. Actor-bound operation IDs are insert-only and cannot be reused with another
command. Unknown writes disable further saves until an authorized receipt read
establishes whether the operation committed; no automatic mutation retry occurs.
Owner scope and displayed case revision are freshly checked. A separate comparison
hash binds draft/proposal/input/initial text and historical scope: later current
message edits require a fresh journal case revision but do not invalidate an
unchanged initial pair. A changed or unavailable underlying input invalidates
older candidates. History remains private and is deleted with message or draft;
no runtime DDL, public counters, exports, provider work or scheduled task is added.

Synthetic fixtures exercise both latest tourist questions (hotel-only possibility
and alternative departure dates), including unconfirmed sale conditions. They
prove the review mechanics, not natural manager use or measured answer gains.
Keep proposal, actual linked-send, assessable-pair and independent-group
cohorts separate. Text changes are not substantive-error counts, and a prepared
preview-to-send interval is not measured preparation time or time saved. Existing
blinded-control group isolation and provider-test budget rules remain unchanged.


Prepared replies with an explicitly linked forward receipt may show **Контекст,
выданный внешнему помощнику** in the same lazy owner journal. This displays the
immutable packet selected at the first successful save, not a later conversation
or selection read. Proposal/job/project/latest-message and packet digests must
match before disclosure. Historical prepared rows without a link remain
`prepared_input_not_captured`, even if a later preview stored some other input.

The journal distinguishes server-issued context from manual provider-bound input.
A server packet alone does not attest to the full external model input, receipt
or use; its UI states those unknowns and keeps effect confirmation disabled.
It cannot count as an independently confirmed improvement or send admission.
Existing manual-input comparison hashes and assessments retain their meaning.
No natural manager adoption, quality gain or preparation-time saving is inferred
from this capture or its synthetic tests.
