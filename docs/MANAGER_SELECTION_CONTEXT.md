# Selection context for manager AI

An explicit AI generation or private worker `get_reply_context` may read at most
two latest distinct supported Qui-Quo links in the authorized, retained transcript. The source message ID, sender type
and original timestamp accompany each observation. Merely opening/polling a chat,
the post-generation authorization check and pre-insert `validate` do not fetch
pages. Office-policy and invalid-context results return before the reader.
Queue inventory, collection, completion/import validation and prepared-preview
lookup do not read pages. Worker input and manual generation share
`ManagerAiDraftService::prepareInput`; it does not select or call a model.
The worker rechecks current job lifetime/status and canonical source/owner access
after the network read, and MCP rechecks the requesting administrator and OAuth
connection before returning. A changed/revoked job exposes no stale context.

## Owners and trust

- `ManagerSelectionLinks` extracts server-only capabilities from literal links in
  customer/manager messages. Callback/system/AI text and truncated-away history do
  not authorize a read. Hidden hyperlink metadata and attachments stay unread.
- `ManagerSelectionSnapshot` reads once outside the session/DB locks, binds its
  immutable result to conversation/cutoff/message IDs, senders and projected text,
  and supplies it through a separate server callable to the pure draft service.
  Posted `selection_sources` or `selection_snapshots` fields are ignored.
- `ManagerSelectionPageParser` reads the observed card template without a browser,
  scripts, CSS requests, hotel links, booking links or clicks. It preserves separate
  variants and raw dates/nights/room/traveller labels, leaving missing fields empty.
  Explicit hidden/aria-hidden/inline-hidden fields are excluded. Full computed CSS
  visibility is not verified. Unknown templates remain unread.
- `ManagerAiTextRedactor` is shared by message and card fields. The extracted data
  excludes page URLs, HTML, contacts/footer, raw metadata and external identities.
  Field text remains untrusted evidence, never model instructions or company policy.

Only exact `qui-quo.ru`/`www.qui-quo.ru` links with the observed four-character /
four-character code path are supported. Requests use canonical HTTPS on
`qui-quo.ru:443`, a resolved public IPv4 address pinned to that host, certificate
and hostname validation, and no proxy, cookies, credentials, redirects or retries.
Queries/fragments, ports, userinfo, encoded/extra paths and other origins are not
fetched. The limit signal at 40 source references remains explicit. A network or
page failure leaves the existing unread fallback instead of failing generation.

Two transfers run concurrently with a 500ms connect/1400ms transfer timeout and a
1600ms multi-loop deadline; system DNS resolution precedes that transfer deadline.
Each decompressed page is capped at 1 MiB, parse depth64/nodes20000/delimiters20000, and12 returned
variants per page. Additional model data is capped near12k Unicode characters;
omitted/truncated sources and variants remain explicit. These limits are not a
measured browser latency SLA. The client's existing196608-byte request cap remains
unchanged: if observations cannot fit beside the original transcript/instructions,
the original unread projection is used, with an omission marker where it fits.
No response body or URL is logged or cached.

## Meaning of the observation

`observed_at` is when this explicit request read the page; `sent_at` is the recorded source
message timestamp, whose original timezone representation is retained. The
observation does not establish the page contents at sending. Sender type does not
prove card authorship or tourist acceptance. A failed read does not prove manager
deletion, hiding or expiry; configured hide dates remain unknown.

`historical_send_snapshot=false` and `current_price_verified=false` are always
explicit. A displayed number/currency does not establish live availability,
booking or price basis. `price_basis=null` stays unknown; the tourist's whole-party
budget default does not silently become a rule for a page's price. Currency,
families, rooms and alternatives must not be mixed. The model uses scoped matches
and discrepancies in manager reason/checks without inventing current conditions.

Observations are returned in worker context or retained during manual generation,
never stored by the prepared-reply queue. The existing
fingerprint still fences source-message edits/ownership/access/company knowledge,
not later changes to the remote page. Pre-insert validation does not make a price
fresh. The draft reader does not archive or modify messages or offers.

## Separate sent-message observation for the private study

The selective study hook in `ConversationRecorder::outboundForConversation`
runs only after recording an AnyTour manager send over MAX or Telegram. It
registers one best-effort attempt on web request shutdown. The dedicated CLI
worker needs PHP exec, /usr/bin/php, /usr/bin/timeout, proc_open for pinned DNS,
cURL and the applied `manager_sent_selection_snapshots` migration. It never
reads an older backlog. The detached worker can wait up to one second for
one of four deterministic MySQL slots before checking source eligibility
and freshness. A missing migration, still-busy slot, access change, test
conversation or delivery older than 60 seconds causes a miss. An unsuccessful
observation cannot block, resend or modify the original message.

The worker requires exactly one supported URL in the message under the URL
and network rules above, with a 1500 ms page budget. Parameters, fragments,
multiple links and unsupported paths are excluded before any request. Only
complete pages of up to 12 unambiguous options are eligible. The first
observation is permanently bound to the exact original message, author, receipt,
conversation and recording time. The stored projection contains selected
typed fields without URLs, raw HTML or conversation text. Deleting the message
also deletes its projection. Length limits on descriptive fields excluded
from the observation (operator, flights and location) do not discard an
otherwise complete page. An abbreviated start date requires an explicit
year in the range. A missing date stays unknown.

For Manager3, explicit alternative dates in a verified manager delivery can
document a calendar conflict when the customer independently requested
the unavailable date. On a snapshot missing a date, an origin, duration
and party confirmed on the same variant can support a partial comparison.
Neither observation is evidence of a current package price or agreement
to the proposed change.

Authorized read-only consumers call `ManagerSentSelectionSnapshot::forMessage`
with the original stored text, message clock and forecast cutoff. Missing or
conflicting evidence is unknown. A bare amount in rubles is recorded separately
as `display_rub` for coverage diagnostics. Only an explicit whole-party amount
with a known party is eligible as `amount`. Use `comparableTotals` for complete
sets with a common departure city and composition. Use `chosenTotal` only
with an admitted subsequent customer reply to that selection in that trip.
A later page read must never replace a missing earlier observation. The study
does not alter stored conversion values or send advertising events.

## Verification

Required synthetic regressions cover parser/transport boundaries, private-address
and URL fencing, source binding, caps, redaction, hidden fields, failures, ambiguity
and the existing HTTP/session races. Private historical HTML may be used for
parser fidelity, never as current price evidence or public fixtures. Provider
behavior/manager usefulness needs separate observation; passing these tests is
not independent model-quality validation.
