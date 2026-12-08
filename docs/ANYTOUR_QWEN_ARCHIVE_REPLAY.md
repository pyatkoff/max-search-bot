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
