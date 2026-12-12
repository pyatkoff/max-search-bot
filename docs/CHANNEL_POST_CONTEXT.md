# Context from channel publications

An administrator connects a channel once in `/manager/publications.php`, selects
an existing active source with `manager` or `ask` handling, and enables automatic
buttons. SMM then publishes ordinary posts with text or photographs, or MAX videos
(up to 11 images/videos in one MAX post, or 10 photos in a Telegram media group). The bot
receives the authenticated channel update, stores its exact content, and replaces any existing channel keyboard with only
the native URL button `Рассчитать на мои даты` to that same post.

The URL contains an opaque `p_<token>` instead of the public source key. The
registry binds that token to the project, platform, canonical bot, channel, actual
message ID, source and immutable publication versions. A bot entry pins the
version current at entry; later edits do not rewrite earlier customer entries.
Manager2 shows the original text, publication link when available, protected
photograph and previous entries. Prices remain the prices in the publication.

The card preserves both MAX permalink forms: `/c/<channel>/<message>` and
`/<public-channel-name>/<message>`. It displays the stored source label/key and
publication number from the same authorized entry. This identifies a publication
entry, not a paid visit or purchase. A static `p_` link does not establish YCLID
ownership or an offer; unknown offers remain unknown. Reserved MAX app/profile/
invitation paths, other hosts, credentials and URL parameters stay unavailable.

## Runtime boundaries

- Only explicitly enabled channels are processed. Migration 033 enables none.
- Channel updates are intercepted before customer dispatch. They never create a
  customer dialogue or emit a lead/customer-activity goal.
- Channel events use their own durable observation receipts before acknowledgment,
  independently of the existing customer deduplicator. Temporary channel storage
  failures request webhook retry rather than acknowledging a lost publication.
- MAX uses its actual webhook MID, including private channels whose API URL is
  null. No undocumented permalink decoder is used.
- MAX re-reads the post before its single attachments-only edit, preserving text,
  markup and every ordered photo/video identity. Images retain their stable photo
  ID; videos require the explicit positive `payload.id` and a valid reusable
  token. The clip ID identifies content; MAX can renew the opaque token and
  playback URL on every read. Neither credential is decoded or treated as a
  stable clip ID. A changed video ID blocks the edit. The fresh provider token
  reuses the existing video without downloading or uploading it. Existing channel keyboards are
  deliberately replaced with exactly one AnyTour URL button on both platforms,
  including other bots' comment or callback buttons (owner instruction 2026-10-15).
  Telegram edits reply markup only. MAX audio/files and Telegram non-photo media
  remain `requires_attention` without a provider write; a missing or invalid MAX
  video token or stable ID also blocks the edit. A video is never reconstructed from its URL.
  The explicit video `payload.id` was observed in authenticated stored webhooks
  and repeated MAX reads on 2026-11-02; the published MAX schema currently omits
  that field. Missing or malformed IDs therefore fail closed.
  Old snapshots may recover their video ID from their retained `raw_body` only
  when normalized media and raw media match in count, type, order and tokens.
  Comparisons use that identity without rewriting old snapshot/hash rows or
  creating a new operation just because a credential changed. Unresolved old
  video identity cannot reopen an UNKNOWN or held operation.
- New explicit entries use the source's existing handling policy. Existing
  assigned/waiting conversations keep their manager and routing source; a new
  post only updates publication context. Original paid MAX attribution survives.
- Repeated authenticated events are idempotent. Missing provider event identity
  produces a fresh local entry, without claiming deduplication for that case.
- Telegram media-group members merge under the publication-row lock into one
  publication and one start token. The first observed member is the stable button
  target; later members retain their own event clocks, so out-of-order delivery
  cannot erase photos or move the button. Sent and ambiguous in-flight anchor
  operations carry to successor versions without another edit. The original
  caption and ordered image identities are retained in immutable group snapshots.
- A separate observation clock advances even when a bot edit leaves the body
  unchanged. Telegram's authenticated update ID orders edits within the same
  second; newer event dates take precedence if its sequence has reset.
- A provider timeout or lost receipt becomes `unknown`. The operation is never
  blindly edited a second time. MAX can reconcile by readback; Telegram requires
  an authenticated edited-channel event, otherwise administrator attention.
- MAX may include `quote` markup spans in a webhook while GET omits them. The
  pre-edit comparison accepts only complete omission of valid quote spans, with
  exact text, ordered media identities, forward context and every other markup span
  unchanged. A partly changed quote list, malformed spans, changed links or other
  formatting still block the edit. The button edit sends attachments only and
  preserves the fresh provider content. Post-edit readback stays exact, including
  its markup; an ambiguous result never authorizes a second write. Stored
  snapshots, content fingerprints and version identities remain unchanged by
  this comparison tolerance; it does not reset or requeue historical failures.
- Fresh Manager authentication, project and canonical conversation ACL protect
  both context and images. Context API reads do not mark a dialogue as read.

The feature adds `post_channels`, `post_publications`, `post_versions`,
`post_observations` and `post_entries`. Runtime performs no DDL. Operation leases
and external-write receipts belong to publication versions, independently of the
existing customer update deduplicator.

## Activation and verification

After the reviewed source passes required checks, Chromium/WebKit visual QA and
native MySQL migration checks, deploy through the established main release flow.
Apply migration 033 forward; verify zero pending migrations and checksum errors.
Do not edit or reverse already applied migrations.

The existing webhook URL, secret, old update types and pending updates must be
preserved. Preview the additional event subscriptions using:

```sh
php tools/channel_post_webhook_updates.php max
php tools/channel_post_webhook_updates.php telegram
```

MAX needs `message_created` and `message_edited`; Telegram needs `channel_post`
and `edited_channel_post`. The setup helper is read-only by default. Its explicit
`--apply` path verifies canonical bot identity and URL, adds missing event types
without deleting the webhook, and verifies readback. A lost apply response is
reconciled with `--reconcile` before any further change. Tokens, secrets, signed
media URLs and raw API bodies are never included in its output.
`CHANNEL_POST_WEBHOOK_STATE_DIR` should point to a durable private directory on
production; the default `/tmp` directory is only local-host durability. Keep its
write claims across retries and avoid simultaneous setup from different hosts.

The existing **Telegram webhook status** GitHub Actions workflow provides these
fixed operations through **Run workflow**:

- `inspect` is the default and reads the current webhook without changing it.
- `preview_channel_posts` runs the Telegram helper without write flags.
- `enable_channel_posts` explicitly runs its addition-only `--apply` path once.
- `reconcile_channel_posts` runs `--reconcile`, which reads the current provider
  configuration without retrying a previous write.

For every channel post operation, supply `expected_sha` with the full 40-character
SHA already verified on production. The workflow checks the installed SHA and a
clean tracked checkout before running the installed helper. It serializes these
operations and retains write claims in the established private directory
`/var/www/anytoour/data/channel-post-operations/webhook`. Preview first; enable
only after checking the intended bot and additions. If enable reports an unknown
outcome, use reconcile and inspect its readback before considering further work;
never delete its claim or repeat the write to obtain a green result. This workflow
does not publish posts, import historical posts, or replay customer updates.

Open `/manager/publications.php` as an authorized project administrator. Connect
only the test channel first, select the actual manager source, and enable it.
For the owner-provided MAX test channel the canonical ID is `-80095447388179`.
Publish a new ordinary text or photo-album post after activation; historical posts
are not imported.
Verify one button, unchanged caption/photo, and the correct original post after
a real test entry. Repeat entry, another post and an edited post must retain the
manager while preserving the separate entry history. No customer send is needed
for synthetic acceptance tests.

After-webhook work is bounded to one durable operation. A recovery runner can be
installed in the existing operational scheduler during rollout:

```sh
php tools/channel_post_worker.php --platform=max
php tools/channel_post_worker.php --platform=max --run
php tools/channel_post_worker.php --platform=telegram --run
```

The first command is a read-only queue preview. Each `--run` processes at most
one operation with the same lease and no-repeat-write rules. Scheduling is not
installed implicitly by this feature. Run it once per minute per enabled bot to
recover a process crash after durable receipt but before after-ACK work.

## Original photograph availability

The exact observed version is archived best effort after webhook ACK, before
button processing. Private image cache files are outside the document root, with
0700 directories and 0600 files, in a separate namespace from customer media.
`MAX_SEARCH_CHANNEL_POST_MEDIA_DIR` can select a durable private directory.
The default cache is `/tmp/max-search-bot-channel-post-images`, limited to 512
files/128 MiB; new images are refused when full, without replacing old versions.
Images are limited to 5 MiB JPEG/PNG/WebP. Video, GIF and SVG previews are unsupported.
MAX video posts retain their original text, publication link and private snapshot;
the existing manager card links to the original post for video playback.

If a saved provider URL has expired, MAX refreshes it only when the actual MID
still contains the recorded stable photo ID; Telegram resolves the saved file
ID server-side. A changed photo is never substituted for the original. Cache
loss, capacity, a changed provider photo or an unavailable image produces an
honest unavailable-image state while original text and history remain visible.

## Rollback

Disable the affected channel first to stop new publication writes. Keep existing
post buttons and records; remove a button only after reading its current state.
Revert the code through the normal reviewed release flow, without migration down
or destructive data repair. A rolled-back bot may not understand existing
`p_` links, so retain entry resolution until those links are retired or the fix
is restored. Existing webhook security and private-log containment stay intact.

## Album correction and the reported SPB post

The former MAX single-image guard produced `album_not_supported` on the owner's
six-image post. MAX permits twelve total attachments, including the keyboard;
therefore this feature reserves one slot and accepts up to eleven photos. See
[the official media contract](https://dev.max.ru/docs-api/use-cases/sending-messages/media).
Telegram media groups contain at most ten messages and are keyed by their shared
`media_group_id`, with a numeric member ID used only for the actual markup edit.
No code decodes a MAX permalink or manufactures a Telegram update.

`ChannelPostAutomationService::processPublication()` processes only one exact
current publication/version through the existing lease, write receipt and
UNKNOWN rules. It is available to a separately reviewed recovery operation;
it never drains or expires the global queue. Re-observing a previously rejected
MAX post requires a fresh provider read and a new immutable snapshot; resetting
its database state or replaying a historical webhook is not an accepted repair.

Album source and synthetic provider tests are distinct from a natural Telegram
album acceptance. After an authorized release, verify one individual button,
unchanged photographs/caption, a real owner entry and the correct Manager2 context.

## Missing MAX event recovery (2026-10-16)

The existing operational cron also runs the MAX worker once per minute with
`--run --reconcile`. Each invocation reads one page (up to 100 posts) for one
fairly selected enabled channel, then processes at most one durable button job.
The provider-read window and inclusive page boundary live in migration040's
private `post_channel_reconciliation` table. A full page resumes next time;
ambiguous equal-millisecond pagination is an explicit attention state rather
than a silently advanced cursor. Read failures retain the unfinished window.
An overlapping five-minute window covers delayed provider visibility without
creating duplicate publication identities or repeated edits.

Rollout seeds existing channels from rollout time. Newly enabled/re-enabled
channels start from that activation; ordinary scans never import earlier posts.
Provider observations are recorded as provider reads, without manufacturing or
replaying webhook updates. Changed registered content still requires its real
edit observation; a fresh same-content read can repair a replaced keyboard only
after the previous edit is known sent. UNKNOWN and active writes retain their
existing immutable operation and can only reconcile through the canonical path.
Configuration revisions fence delayed provider reads and cursor completions.
Preview mode makes no database or provider writes, including lease expiration.

A separately authorized existing post can be selected exactly by channel and
provider publication timestamp with `tools/recover_max_channel_post.php`.
Supply the installed clean `--expected-sha`, `--channel-id` and exact
`--published-ms`. The default preview returns a content fingerprint and separate
photo, video and total-media counts. Apply additionally requires that fingerprint as `--content-hash` and
`--apply`; it re-reads the same unique provider post and uses the existing
claim/one-write/readback path. It preserves the original caption, markup,
forward context and ordered photographs/videos. No permalink decoder, global queue
reset, customer send, webhook reconfiguration or historical event replay occurs.
Migration040 and existing publication records remain in place on rollback.

## Confirm an already present MAX image button after a read failure

The existing exact-post recovery CLI has a separate, operator-selected
confirmation mode. Use it only when the selected current MAX version is
requires_attention / provider_read_failed, its button write counter is zero,
there is no claim, and its saved supported media is one image. Ordinary
scan, recover and processPublication behavior, the generic observed-button
allowlist and the unsupported-video recovery remain unchanged.

Select the publication, its current version and channel configuration explicitly.
Preview is read-only and returns the content hash for that exact version:

    php tools/recover_max_channel_post.php --confirm-observed-read-failure \
      --expected-sha=<installed-sha> --channel-id=<channel-id> \
      --publication-id=<publication-id> --expected-version-id=<version-id> \
      --expected-config-version=<config-version>

Apply requires the same selection plus --content-hash=<preview-content-hash>
and --apply. This mode does not accept --published-ms or
--recover-unsupported-video. It performs a fresh check itself; a saved preview or
external success boolean cannot substitute for provider readback. The callable
entry point is ChannelPostReconciliationService::confirmReadFailure with the
same identity, channel, publication/version/configuration and content selectors;
apply defaults to false. The caller must first obtain existing operator/source
authorization. Do not wrap the call in another PDO transaction: the registry owns
the short compare-and-swap transaction after the reads.

Each call permits at most three canonical MAX GETs: bot identity, channel rights
and that exact message. The transport runs with reconcileOnly=true and a refusing
before-write callback. The read must show the same caption, markup, forward
context, stable image identity and post URL, with exactly the expected single
button. Missing, changed or additional buttons stop; this mode cannot add one.
Provider failure, another rejection reason, UNKNOWN, prior write, active claim,
changed identity or stale content/version/configuration also stop.

Apply locks and compares the complete pre-read channel, publication and version
before marking that same version sent. It does not claim or requeue work, append
a content version, change the snapshot, token, observation clock or attempt
counters, or make any MAX edit/send. The resulting private receipt preserves the
prior state, reason, attempt counters, exact stored receipt JSON and update time
under previous_failure, followed by the new read-only confirmation evidence.
Older receipts may omit successful HTTP entries; the retained entries must be an
ordered subset of the original pre-write GET prefix. Existing failure evidence is
never filled in or rewritten. The new proof must contain all three successful
reads. Public CLI output contains only selectors, hashes and safe HTTP receipts.

A failed or lost database commit acknowledgement is UNKNOWN. Inspect the exact
current version and original operation evidence before deciding any next action;
do not rerun confirmation automatically. A successful version confirmation alone
does not close a separate monitor journal, authorize a Telegram edit, publish a
feed or complete a nightly cycle. Those existing owners retain their original
locks, operation identities, CAS checks and final receipts.

Regression coverage reproduces a real pre-write channel-rights read failure,
verifies unchanged ordinary rejection behavior, preview/apply preservation,
native body/photo/URL/button mismatches, stale selectors and post-read
version/configuration/claim/receipt races, plus a lost commit acknowledgement.


## Exact recovery of a previously unsupported MAX video

The ordinary worker does not revive historical rejected jobs. For an owner-selected
post already rejected by the former photo-only adapter, use the existing exact-post
recovery CLI with `--recover-unsupported-video` in preview mode first. Preview is
read-only and reports eligibility together with the current version/configuration
selectors. Apply requires the preview's `--content-hash`, `--expected-version-id`
and `--expected-config-version`, in addition to the same exact channel, timestamp
and installed SHA.

Recovery requires the current immutable version to be `requires_attention` with
`unsupported_media`, no attempted provider write and no active claim. Both the
saved original and fresh provider message must be a supported MAX video post
with identical text, markup, forward context and ordered stable media IDs under
the current adapter. A changed video or configuration rejects the operation.
The transaction appends a fresh provider observation and version, keeps the old
rejection and existing publication/start token intact, then uses the established
single-write/readback transport. It never fabricates a webhook event or resets
UNKNOWN, in-flight or previously attempted operations. Ordinary reconciliation
and unsupported media outside this explicit video recovery remain unchanged.

The provider contracts are [Message](https://dev.max.ru/docs-api/objects/Message)
and [PUT /messages](https://dev.max.ru/docs-api/methods/PUT/messages/): existing
video attachments are reused through `payload.token`, alongside the keyboard.




## Hotel choice at entry

A resolved AnyTour hotel publication starts with one question and two buttons:
«В этот отель» and «Подобрать другой». The first click is attribution only.
The accepted choice lives in the existing conversation metadata, separately from
trip needs and the immutable publication-entry ledger. No schema or new queue is
needed. The manager and reply context distinguish an explicit post-hotel request,
a custom request and an unconfirmed choice. Callback labels describe a click;
the persisted choice, not a raw or replayed callback, establishes accepted intent.

The question token belongs to one conversation, platform and publication version.
A choice consumes it; repeated, stale and foreign buttons cannot change the trip.
Metadata updates compare the exact prior metadata and AI ownership/source, keeping
unrelated metadata intact. Manager-owned conversations remain quiet. A shared
ordinary start clears the prior choice. A later post entry preserves a confirmed
request rather than replacing it with the newly opened advertisement.

Explicit free text can answer the choice while the original full message reaches
the canonical needs collector. Dates or party alone do not select a hotel. The
collector retains them and asks only the outstanding choice. For custom requests,
the bot does not receive the advert's text as search defaults; an explicit question
about that publication can still use its historical reference. Attribution remains
available to the manager. Known dates, departure, party and budget are preserved.
A chosen hotel does not confirm the advert's price, availability, departure, dates
or composition. The existing canonical qualification/handoff produces the next
step; this feature does not invent a quote or send a customer test message.

## Explicit Telegram recovery after a pre-write transport failure

The normal worker still refuses requires_attention. The CLI-only
tools/recover_telegram_channel_post.php adds an explicit, single-publication
repair for the first failed attempt on one Telegram photo whose authenticated
provider_send_response is already retained. Eligibility requires the exact
numeric message, current publication/version/configuration, unchanged content,
no claim, zero recorded provider writes and a retained final pre-write HTTP0
transport failure in the bot-identity/channel-rights prefix. Other reasons,
albums, missing evidence, consumed recoveries, written outcomes and UNKNOWN
are refused. The registry never resets the version to pending.

The authorized operator pins the installed clean application SHA, channel,
message, publication, version, config version and content fingerprint. A default
preview performs only fresh bot, rights and channel-type reads and returns a
digest of the complete current target, including its original failure. Apply
requires that exact digest and repeats the capability reads. The registry locks
the channel, publication and version, compares the full pre-read target, and
directly claims the same failed version once. It preserves the original state,
reason, counters, raw receipt JSON and failure timestamp durably before an edit.

The call path is CLI -> ChannelPostAutomationService::recoverTelegramReadFailure
-> ChannelPostRegistryService::claimTelegramReadFailure -> the existing claimed
operation/ChannelPostButtonTransport. The provider operation is only the existing
editMessageReplyMarkup, with the canonical before-write fence and native returned
message/content/button verification. The source snapshot, opaque token, caption,
photo, publication and version are unchanged. A configuration revision during
transport also refuses the edit. There is no webhook fabrication, original-send
replay, direct SQL rearm, API route, schedule or global queue drain.

Canonical finish and authenticated observed-button confirmation retain
recovery_kind, previous_failure and recovery_preflight from the registry-owned
receipt. If a zero-write recovery claim expires, an ordinary worker can only
finish it as requires_attention/explicit_recovery_required, never edit it.
A lost edit acknowledgement stays UNKNOWN and follows the existing authentic
edited_channel_post reconciliation; a second edit is forbidden. Another fresh
read failure after consumption remains held for investigation.

The same canonical fixtures run inside the existing SQLite registry regression
and mandatory native MySQL lane, including competing connections, selector and
configuration changes, no-write preview, lease expiry, one-edit success, original
failure retention, changed returned content and lost acknowledgement. Ordinary
workers, original sender contracts and MAX confirmation are unchanged. Source
pins used by a separate publication package require its normal compatibility
review after this installation; this CLI does not bypass them. Rollback is a
normal checked release and must not cross an active recovery claim.

### Historical Telegram video-to-photo targets

The ranked existing-post publisher supports a single ordinary video as the
previous media, with a single Telegram photo as the replacement. Use the same
ranked plan, two-view check, operation journal and shared editor lease. The
existing `target_photo_marker_sha256` plan field binds the domain-separated
`video_preimage_sha256` for this case.

The installed review in `config/anytour_ranked_prior_keyboards.json` must bind
the exact pair and replacement. Set `target_media_kind` to `video` and include
`target_video_duration` and `target_video_unique_id_sha256` in the review and
its attribution receipt. A native event for that exact original clip is
required as the method receipt. The ready read-only artifact carries
`video_preimage_sha256`, `video_duration` and
`target_keyboard_archive_verified` in `target_public`, and the matching
`prior_keyboard_review` and `observed_editor_bot_id` on the row. Use
`transferTargetPublicViews` to verify the two public views. The writer
rechecks the same evidence immediately before editing. Reviews are required
even when the previous keyboard is empty.

A review cannot admit albums, video notes, forwarded videos or protected
media. Review footage, audio and attribution before granting a specific
address. The standard provider response and public readback still verify the
replacement photo, caption, button, original message ID and publication date.
