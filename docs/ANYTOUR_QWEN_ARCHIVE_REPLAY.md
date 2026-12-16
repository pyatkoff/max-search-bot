# AnyTour Qwen archive replay

The archive runner reads historical Telegram steps through the existing AnyTour
archive permissions and sends their chronological prefixes to the local Qwen
model on EPYC through the existing pinned inference bridge. It uses no cloud
model. Managers' historical messages are context. No customer reply or draft in
Manager2 is written by this command.

The discovery cursor follows archive row IDs. Within each snapshot the existing
source reader cuts the prefix at the question's native Telegram message ID and
its timestamp. Previously edited questions, service events, uncovered groups and
registered controls are ineligible. Only known development groups with a
verified private peer are used. A finished scan can start again on a later
night, allowing newly classified development groups to become eligible.
The dedupe key uses the private peer's sampling hash and native message ID
across copies. Inputs beyond the bridge byte limit lose the oldest whole
messages and keep the focal question. Links, media and missing context are
explicitly marked. The runner omits sensitive rows and checks source revision and
scope before inference and before storing the response.

The standard APP deployment reconciles one owned app-user cron entry and
creates its mode-0700 state directory under `data/private`. That cron invokes
the worker every two minutes with a 105-second limit. The worker only starts
archive scans in the 22:00–03:00 UTC window (01:00–06:00 Moscow time).
The existing Qwen bridge must be available to the app owner. Let the preloaded
VPS replay batch drain before releasing the APP entry point. The VPS and APP
entries keep separate state. The APP entry records aggregate states only in
its private cron log. Observing `ready` confirms model
completion and response schema. Use the private source revision and reply record
for independent quality review. A receipt is not a quality score or a
fine-tuning run. The ledger records a claim before model invocation, leaves
unknown results explicit, and expires retained proposals after seven days.
The cron installation and first natural APP run require separate verification.

From the installed checkout, the app user can run
`php tools/anytour_archive_qwen_replay.php --preflight` at any time. It checks
the real CLI bootstrap, private directory, local bridge configuration, project
access, sampling schema and a one-row archive scan. It makes no inference
request or ledger update. Failed ticks include a fixed stage; the status keeps
historical failures without that field in `unclassified`.

`php tests/run_manager_qwen_shadow_regression.php` also runs the synthetic
archive fixtures without a production database or inference bridge.

## Read through AnyTour

Use the existing AnyTour MCP connection with `archive:read`.

- `archive_qwen_replay_status` reads the most recent night and returns aggregate
  cron states, scanned records, ready steps, dialogue coverage and up to 12
  recent case references. The APP's first real tick determines availability.
- `get_archive_qwen_replay_case` takes one `review_ref` from that view. It checks
  the current authorization, current source revision and development cohort.
  It returns the exact retained proposal and the restricted context supplied
  to Qwen, even if the current prompt has changed. Case references are tied to
  the current authorization and proposals expire after at most seven days.

Counts cover this APP worker's durable receipts. The separately preloaded VPS
batches retain their own older receipts. Quality reviews, model comparison and
weight training are outside these two read-only operations.

## Manager2 model comparison

Use the existing APP archive cron and receipt directory for comparison. After
rollout approval, the APP owner can write a mode-0600 `local-comparison.json`
file containing `{"enabled":true}` in the archive receipt directory. With no
file or with `{"enabled":false}`, the cron runs the original Qwen4 path. The
private switch stays in place during normal cron reconciliation. The worker
fails closed if the switch is unreadable or has an invalid shape.

The comparison shares the archive cursor, file lock, model bridge, age limit
and one-attempt-per-two-minute slot. It schedules Qwen4, 4B and 9B on consecutive
available slots for the same archive step. At full utilization the window
permits 150 attempts, or at most 50 new three-model steps each night before
discovery work and failures. Earlier Qwen4 claims can be used after the archive
cursor wraps if the source revision and canonical request hash still match.
A claim with an interrupted model call is recorded as unknown. Other models
can continue, and the interrupted call is never repeated automatically.

All three models receive the same prefix and instructions through the fixed
transport routes from #1922. A model sees neither peer proposals nor the next
manager reply. If an archive edit, reimport or instruction change would make
the requests incomparable, the runner will not produce a paired attempt.
Nightly MCP status reports distinct ready steps and dialogs, per-model counts,
and p50/p90 elapsed wall time from ready receipts. It also reports how many
steps have ready receipts from all three models in that window. The same
receipts separately report request wall time, completion tokens and provider
generation tokens per second with sample counts. The non-streaming bridge
cannot measure time to first content. Where the provider omits timing data,
the corresponding percentile has no sample. Outcome counts by model are
based on available completed cron log lines. Recovered unknown attempts are
shown separately. These measures give coverage and latency. Each draft still
requires a review to establish quality.

## Continuous quality review

[VKirill's MoA design](https://github.com/VKirill/bb-plugin-moa/blob/main/docs/architecture.md)
uses the same input for independently generated proposals, records the input
revision and each attempt, and can continue after a failed participant. In
Manager2 the existing prepared-answer path can show a ready draft while
comparison proceeds in the background. Keep review and any synthesis off the
button and message paths. Process one model attempt independently, with its own
budget, result and timing. Never grant a comparison model message-send tools or
replace a draft after a new customer message. Read existing source revisions at
selection and again at writeback. Carry the time and version of any grounded
tour facts. Archived offer data needs evidence that it existed at the reference
time. Current search results cannot substantiate a past price or availability.

For live comparisons, reuse the existing minute preparation and Qwen shadow
ledgers. Key coverage by the eligible customer step, source revision, exact
model and instruction version. Count eligible steps before attempting models
and track reasons for unavailable or unattempted models, including budget,
redaction, unavailable transport and context length. For archive throughput,
persist the existing source cursor and report coverage over the actually
admitted development cohort. The separate JSONL pilot (#1913 and #1920) supplies
blinded comparisons with a historical manager response and can be evaluated
without feeding that response to any proposal model.

Use the existing private review and lesson store. Hide model and manager labels,
shuffle candidates per case, and review against the admitted prefix and facts.
Record the dimensions independently.

- **Factual accuracy.** Flag invented price, availability, inclusions, eligibility
  and promises. Mark absent evidence explicitly and never reward guessing.
- **Trip requirements.** Check destination, dates and flexibility, departure city,
  budget, passengers and children, lodging and meal preferences, and the
  distinction between multiple trips. Record each new or changed condition
  that is lost or misapplied.
- **Helpfulness.** Score whole answers, relevant clarification and a usable next
  action. Evaluate an offer against the available evidence for the proposal.
- **Commercial usefulness.** Score whether the answer advances the booking
  conversation without unsupported promises. Track actual manager adoption and
  downstream booking separately on existing approved channels. Treat historical
  bookings after a manager's reply as observations for the historical baseline.
- **Response time.** Record launch-to-completion per attempt, and separately
  step-to-first-draft for the existing Manager2 path. Report sample sizes,
  validity, failures, timeouts, p50 and p90 for comparable cohorts.

Use hard factual and trip-condition checks before choosing the best answer.
If all drafts fail, store a corrected answer only after independent verification.
Track weekly per-model scores and the change on the same held-out dialogs for
each profile version. Keep deduplicated counts for accepted, corrected and
excluded examples. Keep one closed, versioned dataset on APP, using the
external-benchmark redactor and the existing stable group split. Reject residual
identifiers and unresolved link-dependent offers. Never use holdout dialog
steps to generate training rows, even if a different step was reviewed. Keep
the rejected draft and reason as structured feedback when privacy checks pass.
Exclude raw handles, document details, IDs, hidden candidate order and future
turns from training inputs. Preserve date, budget and trip constraints.

## Adapting the models

The APP owner can save one reviewed step with
`php tools/anytour_archive_save_reference.php < private-review.json`. The
input contains the Qwen4 `step_key`, `source_revision`, `input_sha256`, the
private review receipt's `review_evidence_sha256`, an already redacted
`corrected_answer`, and `scores` for the three local model aliases. Each
model's scores are 0 or 1 for `conditions`, `grounding`, `helpfulness`,
`next_step`, and `sendable`. The APP operator approves the independent
review and the corrected answer before submitting. The command records this
attestation and does not infer a review from a model's technical validity.

The command requires all three retained candidates on the same frozen prefix,
the canonical manager reply block, and existing archive access. It checks the
existing split key without modifying the v3 pilot and excludes every holdout
peer. It writes one private, redacted reference in the current replay ledger.
An identical submission is idempotent; an altered submission stops. The
operator must use the retained proposals before their normal expiry. No API
model call, scheduler change, training, or export is triggered. A future
training export must recheck the original source scope and the reviewed
reference before using it.

For local models, first compare frozen base and proposed instructional profiles
on the same evaluation dialogs. For LoRA, pin a compatible base checkpoint and
tokenizer, use supervised completion-only loss on accepted or corrected
answers, and keep the adapters versioned separately. Start a bounded experiment
on 4B or 9B only once the training corpus and holdout are reviewed and the
existing hardware budget admits the job. For distillation, use the same
verified reference answer as a teacher target for 4B and 9B. Train on correct
answers from any source that passes review, including a corrected human or
model answer. Keep negatives and their error labels for evaluation. Compare
each merged or loaded adapter against its base using identical prefixes,
runtime quantization and generation settings. Record peak memory, p50/p90,
critical fact error rates and reviewed usable-draft rates before choosing a
candidate. [PEFT LoRA](https://huggingface.co/docs/peft/main/en/conceptual_guides/lora) ·
[TRL supervised fine-tuning](https://huggingface.co/docs/trl/main/en/sft_trainer)

For Terra and Sol, apply and version changes to the instructions and context
selector, then replay baseline and candidate on the same held-out prefixes.
Start with corrected trip requirements and source-grounded price rules.
External cases require the existing privacy admission and a verified remaining
budget. Reuse an existing authorized model invocation when available. Run
additional calls only within an explicitly confirmed existing allocation.
Budget-excluded model steps remain visible in coverage. The archive comparison
CLI uses the approved local routes and stores private receipts for later review.
