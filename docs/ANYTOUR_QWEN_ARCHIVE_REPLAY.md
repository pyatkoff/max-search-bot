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

Run the APP entry point as the ordinary app owner on the installed version.
The private directory `data/private/anytour-archive-qwen-replay` must be owner
0700 and the existing Qwen bridge must be available to that same user.
Use an owner umask of 077 and a process timeout of 105 seconds. Configure the
normal server cron for minutes divisible by two, 22:00–03:00 UTC
(01:00–06:00 Moscow time). The PHP entry point enforces the UTC window and one
attempt per two-minute slot. Allow the preloaded VPS replay batches to drain
before activating the APP entry point so only one archive workload is active.
The running VPS cron uses a separate queue and ledger.

Example cron command inside the standard app checkout:

```sh
umask 077
/usr/bin/timeout 105 php tools/anytour_archive_qwen_replay.php
```

Append only aggregate state to a private log. Observing `ready` confirms model
completion and response schema. Use the private source revision and reply record
for independent quality review. A receipt is not a quality score or a
fine-tuning run. The ledger records a claim before model invocation, leaves
unknown results explicit, and expires retained proposals after seven days.
The cron installation and first natural APP run require separate verification.

`php tests/run_manager_qwen_shadow_regression.php` also runs the synthetic
archive fixtures without a production database or inference bridge.
