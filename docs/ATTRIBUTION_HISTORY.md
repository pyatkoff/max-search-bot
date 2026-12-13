# Search, reporting and attribution records

This is a historical record from `087f0777`. Consult only the relevant section for evidence or rollback constraints.
Earlier commands, dates, priorities and exceptional permissions describe their own releases.
They grant no current authority. Follow [START_HERE](../START_HERE.md) for live work.

## Advertising daily reporting

The owner requested daily advertising-only dialogue statistics and accepted a
simple attribution approximation: a conversation is paid when its chat currently
has a saved nonempty `yclid`. `paid_daily` in the full autopilot snapshot reports
seven local calendar-day cohorts for the current project, MAX only, excluding
explicit tests. Outcomes use the existing LiveSessionAnalyzer definitions and
only evidence from the conversation start through that local day's end (today
through capture). Each stage counts a conversation once. `tours_opened` is the
recorded show-tours action, not proof the external website rendered; `site_opened`
is a separate recorded event. Missing YCLID is unattributed, not proven organic.
Repeated conversations can inherit current attribution; metadata can be overwritten
by later starts. This is not historical click-level or first-touch attribution.
Only aggregates leave the collector. Legacy production resolves the current saved
YCLID from its canonical Bitrix highload-block in one bounded read-only batch;
standalone runtime uses the canonical traffic files. It performs no writes and
does not change URLs, goals or messages; no workflow/security boundary changes.
The full
publisher refreshes this report; the hourly live publisher does not. A collection
failure exposes `paid_daily.ok=false` with no fabricated zero totals; it does not
change existing technical/manager gate meanings. See #55 for release evidence.
Rollback is a forward revert through normal gates; no data migration is needed.

The fresh #760 production capture proved the active runtime is standalone, not
legacy Bitrix, and therefore could not recover historical YCLIDs from HL34. Paid
MAX `bot_started` handling must persist the canonical traffic metadata before any
optional legacy YCLID mirror, and the mirror must run only when Bitrix is loaded.
This preserves the accepted current-saved-YCLID approximation and prevents a paid
standalone start from aborting before its greeting. It does not reconstruct past
click attribution: advertising cohorts become measurable only from a subsequent
real start carrying a supported payload. Do not classify missing YCLID as organic.

## Customer search origin incident — 2026-09-10

The owner supplied a complete search URL whose query fields and YCLID were intact,
but whose origin was `https://app.anytoour.ru`. The earlier #768–#770 checks did
not prove the runtime-generated destination: their fixture omitted
`MAX_SEARCH_PUBLIC_BASE_URL`, while the website browser smoke used a manually
constructed URL without YCLID. Do not cite those checks as end-to-end attribution
verification.

`ProjectConfig::searchUrl()` must use versioned `search.base_domain` for the
customer website, independently of the deployment/application override in
`baseDomain()`. Application and tracking origin overrides remain valid for their
own callers. The owner-confirmed target is `https://anytoour.ru/poisk-turov/`
with the original query preserved. `tools/search_destination_smoke.php` loads the
real production config and asserts the exact supplied fixture through MAX button
serialization without creating a claim, sending a message or recording a visit.
A successful smoke proves generation under production config, not a natural
customer click or Yandex attribution. Old already-sent buttons are not rewritten
by this generator fix. Confirm required CI and exact deploy evidence in #55 before
calling this release verified.


The follow-on compatibility endpoint `poisk-turov/index.php` restores already-issued
application-origin links with a temporary, non-cached redirect to the canonical
website. It preserves the raw query rather than parsing/reserializing it, accepts
GET/HEAD only and never bootstraps bot state or records analytics. New result URLs
still go directly to the website. The exact production public HTTP smoke checks
status, Location, query preservation and no-store without following the redirect;
this is controlled technical evidence, not a natural customer conversion. Rollback
is a reviewed forward revert of this endpoint, retaining #771/#772 and containment.

## Repeated channel invitation incident — 2026-09-10

The owner showed the old pre-results MAX and Telegram subscription buttons inside
an already-started MAX conversation and clarified that this repeated choice is
reserved for the website online consultant. PR #772 gates both the pre-results
offer and post-tour/lead promotion by the actual request-scoped messenger. Native
MAX/TG preserve preparation, acknowledgements and return-to-tours actions without
repeated subscription copy or its artificial delay. The paid MAX first invitation
and AI/wizard chooser remain unchanged. See `docs/MAX2_PAID_ENTRY.md` for policy.

Required adapter-level tests cover MAX, Telegram and website while project config
still selects MAX. CI and exact production evidence belong in #55; neither tests
nor deployment alone prove a natural customer interaction. Do not reintroduce the
old all-transport promotion or infer active transport from attribution metadata.

## Advertising analytics delivery and direct search links

The owner-confirmed analytics incident is complete through PRs #765–#769 and must
not be restarted. PRs #765–#767 installed the existing `cron_metrika.php` uploader
as one production cron entry and added read-only runtime evidence. Production
proved the daemon active, the queue and processing files drained to zero, and
Yandex accepted the accumulated 175 offline events with `status=UPLOADED`, followed
by additional accepted batches as new events arrived. This proves delivery to
Yandex; reporting UI appearance can lag and is not a reason to replay events or
change goal semantics.

PR #768 implements the owner's direct-link experiment: newly generated active and
legacy tour-result buttons use the canonical
`https://anytoour.ru/poisk-turov/?...&yclid=...` destination directly. They no
longer pass through `open_tours.php`; that endpoint remains only for already-issued
links and backward compatibility. Therefore a new direct click is not expected to
produce the old endpoint-owned `site_open`, offline `max_show_tours`, or its
click-triggered follow-up. Do not diagnose their absence after #768 as lost website
traffic. The website's online `V2_SEARCH_STARTED` and `V2_SEARCH_COMPLETE` goals
are the authoritative evidence that the destination search actually began and
completed. A controlled public production smoke confirmed counter `98615635`,
PageView, both goals, and rendered search results; it did not submit a lead or
manager request and used no YCLID.

PR #769 fixes the diagnostics provenance boundary for Metrika delivery evidence.
The full publisher stages the just-captured production diagnostic outside the
diagnostics checkout and uploads that exact fresh file. Do not restore the previous
tracked-path artifact behavior: it could publish stale queue/cron contents even
when the production capture itself was healthy. The fresh artifact must show the
runtime cron, queue/processing sizes and upload-log tail from the same capture.

These releases changed neither goal names/semantics nor lead delivery, routing,
manager shifts, Tourvisor requests or production business data. Any future analytics
repair requires fresh evidence that delivery or online goal emission has failed;
a delayed/filtered Metrika report alone is not enough.

## All-channel daily activity

PR #762 production-verifies the read-only `channel_daily` report in the full
autopilot snapshot. It reports seven Europe/Kaliningrad calendar days for the
current project across `max`, `telegram`, `website` and a fail-closed `other`
bucket, excluding explicit tests. For each channel it separates new conversations
from conversations started earlier but active that day, and records inbound,
manager-request and any outbound-manager-reply conversation counts. These are
conversation aggregates, not people, visits, subscriptions, sales or matched
request-to-reply conversions. A reply recorded today can answer an older request.
The report does not redefine the existing manager response, delivery, handoff or
webhook gates and exports no transcript, user ID, source label or YCLID.

The first production capture showed real manager requests were not absent: on
2026-09-08 MAX recorded 13 requesting conversations and Telegram recorded 2.
It also showed zero non-test website conversation activity for every captured day
from 2026-09-03 through 2026-09-09. That zero is a diagnostic lead, not proof of
zero website visitors or a bot-runtime defect. Read-only inspection confirmed the
live search page loads the existing consultant widget, while the live homepage and
its release source do not. The minimal homepage loader belongs to the neighbouring
website project and requires its own explicit authorization and coordinated release;
do not change or deploy that project from this repository. Until such a release,
do not present the website channel as connected site-wide. Do not create a
synthetic production conversation merely to turn the aggregate nonzero.
