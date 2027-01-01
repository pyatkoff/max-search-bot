# Manager3 read-only dialogues

The protected shell displays Dialogues and Ideas. Dialogues lists at most 100 open AnyTour conversations. Ideas ranks the full visible queue before pagination. Each page has room for 100 active suggestions and 100 personal deferrals, with independent totals and navigation through both lists. A page beyond the end moves back to the last available page. Search filters the current page. Only the selected conversation can display Ghost text. A manager can explicitly insert a current Ghost into an empty local draft, edit and preview the reply. Manual edits, itinerary inputs, local trip names, the chosen trip and text selection are retained per conversation and channel in admitted memory across reads. Recheck restored text and prices against the latest question. Losing focus, hiding the workspace or losing admission clears all drafts. No customer sends, generation, assignment, message read receipts or conversation edits. Manager2 remains the working cabinet.

The read adapter stays passive. After admission the conversation owner reports Ghost events to the separate `ghost_text_event` action in `/manager/api.php`. A visible line of the current suggestion in the panel or editor triggers `shown`. Inserting it into an empty local draft triggers `accepted` after the server confirms the impression. An insertion does not mean a reply was sent. Requests carry the conversation and customer message IDs, cabinet, CSRF token and original session binding. They contain no message, draft or edit text. All suggestion events require the owner’s version ID. Unversioned audits produce no events.

Only a session response with `X-Manager3-Ghost-Diagnostics: 1` enables additional measurements. Before a draft is ready, a focused chat with `X-Manager3-Ghost-Owner: 1` on its conversation response can report `observed` for the latest customer question, without a suggestion ID. A validated suggestion triggers `received` before rendering. The first obstacle to visibility can produce `blocked` with a fixed reason code. A recorded `shown` proves visibility. Only if both attempts lack confirmation while the version remains current can the browser report `visible` separately. That event never authorizes `accepted`. The browser retains a bounded history for this admission. Foreground time is capped at one minute. The interval from receipt to first visibility is capped at one hour and stays fixed across retries.

The optional local comparison covers one or two offers for the whole party. The manager enters verified accommodation, travel dates, flights and a total including all mandatory charges. For each direction, the manager checks the bag count and whether baggage is included or requires a supplement. An unknown charge is not zero. Amounts are calculated in integer kopecks. The manager confirms the offers and reviews free text separately. Changing conditions, leaving the editor or a changed conversation invalidates the confirmation. No prices are extracted from chat or fetched from a provider.

After a confirmed quote changes, the editor compares both full totals and marks changes to accommodation, flights, dates and baggage within that trip. The manager can preview just the new offers while keeping the written reply intact. Including the reply requires a fresh review. Another edit clears that confirmation. Common numeric forms of a retired total block combined preview until corrected. The comparison cannot validate prose, amounts in words, or the attribution of a price that still appears in another offer. Managers must check those themselves.

A manager can keep up to three separate trips for the same conversation. The current question remains in view. With multiple trips, the manager explicitly links it to each applicable trip before Ghost can be inserted there. The link is private to the current read and can be removed. Switching trips or changing the link clears the confirmed price, preview and any unedited insertion. The selected trip keeps its own manual answer, cursor and offers. Nothing infers the target of a date change or updates a different trip.

## Review a manager’s Ideas

In «Идеи», an AnyTour administrator can select «Посмотреть глазами менеджера»
and choose an active manager. The list uses that manager’s visibility, ranking,
backlog and deferrals. The administrator keeps their own session. Search and
channel filters apply to the page on screen. Conversation opening, draft tools,
replies and changes to deferrals are unavailable. «Выйти из просмотра» clears
the selection and reloads the administrator’s list.

Use «Проверить диалог по номеру» under the selected manager’s name to check
a conversation even when it is missing from this page or the entire feed.
Enter its number and press Enter or «Проверить». The panel shows the time
of the check in Moscow and where the idea is listed or why it was excluded.
An inaccessible number and a missing number give the same answer.
Checking a number keeps the list, page and filters in place. Changing the
number clears the answer. Switching managers also clears the number.

## Dialogue priority

A Telegram restart stored as a plain `/start` message, optionally followed by a launch token, is a service command. Both pages keep the outstanding question and its original wait. The restart cannot trigger a new Sol assessment or revive an answered question.

For Telegram and MAX, a background Sol pass classifies the full pending customer series after a handoff. A fresh assessment can connect separate questions, preserve a booking through payment details or drop urgency after an explicit resolution. It never completes a reply or clears a task. The inbox validates the full series, ownership, policy and reply boundary before using the category. The rules below remain available while Sol is pending, disabled or uncertain, and on channels outside automatic preparation.

1. Current travel disruption or help with an active trip.
2. An explicit booking decision or request to pay.
3. An open selection or calculation promise whose deadline has arrived, or a customer waiting at least five working minutes.
4. Requests without an assigned manager.
5. Other customer questions and attachments for review.
6. Ordinary tasks whose deadline has arrived.
7. Courtesy messages and remaining history, most recent activity first.

Inside an actionable group the earlier confirmed wait or deadline comes first. The clock uses server recording receipts and the existing daily 11:00–21:00 Moscow window. Follow-ups keep the start of the unanswered turn. Legacy dates have no assumed offset and cannot trigger the five-minute threshold. Known times precede unknown ones. A task deadline stays visible alongside a more urgent reply. A due promise takes precedence over routine tasks. Otherwise a deadline from the last 24 hours takes precedence over older backlog.

The reply queue owns manual resolution, delivery suspension, waiting requests and the sent-message boundary. Buttons and system notices cannot replace an unanswered customer turn. After short acknowledgements such as “спасибо” or 👍 the reader checks up to eight earlier customer messages for the most recent substantive input still awaiting a reply. A confirmed answer or manual resolution clears the old signal. Message text provides conservative hints. An optional validated Sol assessment is limited to the exact input on the viewer's own or unassigned conversation. No new forecasts run on a read.

The same eight-message window preserves urgency through short, related clarifications. For example, “Что нам делать?” after a missed transfer retains travel support priority, and “Можно картой?” after a booking decision retains booking priority. The preview and message ID stay on the clarification. A payment question alone never establishes a decision. A change of topic, resolution, cancellation, forwarded message or file stops the lookup. Only direct text can supply earlier urgency. No previous forecast is reused.

The v1 inbox adds optional `queue_reason` and `waiting_since` fields. The latter is a confirmed UTC instant. A client reading an older response falls back to the existing Ideas ordering. A standalone installation without the operational reply service can display history and tasks only. A refreshed high-priority item returns to Ideas even when the previous item had been deferred. An uncaptioned attachment requires human review. No list action changes the operational queue, assignment, shift or delivery state.

## Server admission

- `/manager3/` issues an identity-free redirect to `/manager/manager3-preview.php`. Only the latter receives the existing Secure/HttpOnly cookie scoped to `/manager/`. Never widen the cookie or start another session in /manager3/.
- The protected presentation checks the active account, the exact session ID, an explicit manager or admin role and current AnyTour membership on every request. The login spelling and historical private list do not grant access.
- Managers see only their own and eligible unassigned conversations, subject to current group and regional visibility. Task deadlines are scoped to their assignee. Admins retain the project overview. Session proofs include the role, and role changes require fresh admission.
- The HTML contains no account ID, CSRF, live transcript or private data. A direct template request is refused; the only protected presentation route rechecks the canonical session on each navigation/reload. Shared API permissions and CSRF remain unchanged. The static preview assets contain no privileged data.
- The admitted shell replaces its history URL with /manager3/; reload follows the server admission again. BFCache restoration triggers fresh admission. This is not a new identity or API boundary for future live data. The same-origin POST to /manager/manager3-read.php with action session returns only the current admitted identity, existing CSRF and a session binding. Each inbox and conversation POST validates both values and checks the current project, role, visibility and session again after reads. A tab never silently adopts another login. Losing focus clears visible data and the next refresh uses the original binding. Without a local event, a server-side revocation is detected on the next request.
- In bundled, v1 and v2 mode CORE owns reader.js and provides the default reader.css. The five modules ship as one SHA-256 addressed ES module. No customer data or credentials are embedded in the bundle. The CLI-only demo is a separate synthetic test fixture.

## Ranked Ideas

The inbox and the private review reader sample the committed profile tick before taking the live cutoff and after ranking the complete page. If it changes, both discard the page, recheck access and start over once. A second change is a transient read failure. Offline checks keep their supplied cutoff. A refresh never borrows a previous profile to fill a missing prediction.

A confirmed questionnaire still awaiting a first manager response competes on expected commission as soon as the evidence is available. The first-response clock affects the reply list only. A supported resort name in a complete handoff can confirm timing without granting a reply shortcut. For existing offer reviews, a priced match or partial match with all parsed departures in the next three Moscow calendar days wins a commission tie with routine follow-ups. A conflicting requested date, an unresolved date, a known over-budget quote or an old comparison cannot supply that priority. These are ranking assumptions pending matched sales.

A fresh, explicit single-country request with one departure can prompt a private date check if every complete alternative in a verified response differs by at least 28 days. It tolerates one two-line flight schedule in the five minutes before the quote. Both dates must be live. The response window is one day and the review expires after three days. This check carries no offer price or permission to contact. Older interfaces see the ordinary review.

A direct question about how to book or pay is evidence of interest in the offer. A question alone cannot establish a booking decision, assign a manager or permit a draft. Status enquiries about an existing booking do not qualify. A single acknowledgement after a verified priced answer can preserve a dated booking check until the end of the originally stated Moscow day. The acknowledgement does not authorize outreach or start a fresh countdown.

The session response advertises `X-Manager3-Ideas: 1` when both the read handler and the APP support the optional `ideas` action. It uses the same CSRF, binding and access checks as `inbox`. Older combinations keep the local Ideas view. The order and response of Dialogues remain independent.

The server reads all eligible rows in batches, separates personal deferrals and ranks the entire active queue before selecting a page. Each page has two independent slices of 100, active first and deferred in order of expiry. Only additional active work sets `has_more`. One conversation gets one action on each read. A positive integer `page` on the `ideas` action selects the page. The response includes `ideas_page`, `ideas_pages`, `ideas_total` and `deferred_total`. Both sides of a page transition carry session-bound fingerprints of the ordered IDs already shown. When work moves across that boundary the client prompts the manager to recheck the start. Pages are live and do not freeze eligibility or deadlines. A new customer message replaces the previous turn's Sol and Ghost evidence. The first unanswered message or handoff starts the wait. Short acknowledgements preserve an earlier substantive unanswered question within eight prior messages. An excerpt recovered this way cannot authorize a draft, shortcut or deferral. Only an actual answer or an explicit queue decision resolves it. An open task survives that decision. Only the current assignee's open task with a saved promise binding qualifies as a promise in the manager view. Admins retain project oversight.

The optional row field `idea_lane` places each live card in one section. “Продажи” contains `sale` and `both`. “Срочные ответы” links to the response subset of `urgent` and `both` cards on this page. The two most urgent shortcuts are visible immediately and the remaining shortcuts expand in place. A shortcut adds neither a second action nor a second person to the total. “Требуют ответа” contains the full `urgent` cards and “Другие задачи” contains `service`. A manager request without buying evidence belongs with replies. Trip support takes precedence there. A first response, a direct booking instruction, imminent departure or a verified wait of five minutes can place an active sale in both lists. A private action or contact restriction can withhold a shortcut.

“Срочно” lists responses first. “Без менеджера” filters loaded responses requiring assignment and shows how many have a confirmed wait of at least 24 hours. An unchanged refresh preserves the filter. A different feed, channel, search or an empty subset clears it. No assignment changes on click.

“Проверить подборки” follows the replies in “Срочно”. A private offer check can also appear here when the requested window ends within three Moscow calendar days or all verified offered departures are in the next three days. The optional row field `offer_review_reason` distinguishes requested timing, quoted timing and a conflict with or without a close request window. A conflict alone stays in sales. Each check keeps its sales position and grants no reply shortcut.

Open work overdue by more than 24 hours yields to current requests. At 7 full days overdue a linked promise stops creating ideas. The original task stays open and prevents automatic follow-up suggestions. A customer turn known to predate that expired deadline cannot revive the promise. A new customer question is handled on its own merits, without inheriting that date or the old wait. The server uses UTC instants and displays Moscow time. A suspended channel or a clear direct request to stop writing leaves only internal work. A model's `no_contact` suggests review. Free-form promises and complex contact instructions still need human confirmation.

After live replies, the manager can review private reminders in their own open MAX and Telegram conversations. An unanswered turn, open assigned task, contact restriction, uncertain delivery or incomplete evidence prevents a reminder. A successful native manager send starts a new quiet interval. No reminder schedules a send, obtains consent, requests a price or promises a discount.

- Check prices first for departures in 1–21 days, then follow up on planned returns, then check later departures. The contact intervals are 2 full days for departures in 1–7 days, 3 for 8–21, 7 for 22–60 and 14 beyond 60. The earliest departures lead each group. A complete departure date in the latest profile must match the cited customer message for the current trip. A brief subsequent “Подумаю” can preserve that evidence. An offer or calculation needs matching delivery evidence.
- Ask for feedback and a maps review on Moscow calendar days 2 and 3 after a planned return, after at least 24 hours of silence. The confirmed booking must specify the return in its terms, for example “Возвращение 15.01.2027” on a separate line. A hotel stay alone cannot establish the date. A detected request or feedback suppresses the reminder.
- For a current-season New Year inquiry, check options from September 1 through December 30 after 7 quiet days. For explicit early-booking interest within the past year or a confirmed earlier booking with terms such as “Тариф: РБ”, verify the discount and minimum deposit after 30 quiet days. A completed sale also needs a known return at least 30 calendar days ago. Seasonal prompts use the same conversation only. A first discussion in the first 24 hours allows a later reminder. A detected reminder on the same topic suppresses repeats.

The history scan checks up to 64 customer or manager messages and a boundary row per chat, with a separate veto for older direct opt-outs. A longer recent history, missing server clock, uncertain booking or ambiguous dates can withhold an idea. Managers still verify timing, contact preferences, actual return and offer terms.

Both roles use the same verified conversations, deliveries, calibration and cutoff for commercial ranking. Expected gross commission leads across all sales. Only equal amounts use the stage of the sale, then recent customer evidence and finally the dialogue ID. A task may change the next action. An owner’s calendar, draft, permissions and personal deferrals stay private. None supplies a commercial boost. The first 100 live slots allow up to 50 for each of sales and other work when both queues are long. Spare slots go to the other queue, then to older reviews. Wait time never substitutes a service card for a sale. The ordered page fingerprint includes each active row’s lane. An unanswered series restarted after a full day uses the newer input for the Ideas clock. The canonical reply queue stays unchanged.

After the Moscow day named in a verified booking decision, keep an internal
“Проверить, оформлена ли бронь” check through the next calendar day. Rank it
after live decisions and before questions about deposits. Use the original
customer timestamp even if a photo or an acknowledgement follows. Never
extend the booking date or create a new obligation to reply. An existing
urgent turn keeps its own lane. Respect the owner's current deferral.
A settlement, refusal or later change can end the check earlier.


“На разбор” retains old or low-intent work without manufacturing a reply, Ghost shortcut or long-wait promotion. This includes a pause, a clear decline, a standalone courtesy and a provably elapsed standalone date range. An ordinary unanswered turn moves there after three days, an isolated ping or price objection after a day, and even an old urgent signal after a week. A verified direct question about how to book can retain its original wait up to the seven-day boundary. After that only an internal booking check can remain while a single dated option shared just before the question is still in the future. A forwarded question alone never qualifies. A current task or fresh question is evaluated separately. The starting windows are product assumptions. Nothing is auto-resolved. The optional `backlog_total` is part of the paged `ideas_total`. The active count excludes it. Search and explicit expansion reveal earlier work.

For older records without a verified timestamp, a calendar day strictly earlier than the Moscow date eight days ago is sufficient evidence of age. Never derive an instant or an SLA from that day. Verify the first ten live positions again after an installation. Include old messages without a clock when checking for stale replies. Check the actual gaps in the private inventory and keep any missing positions explicit.

A confirmed outgoing selection with 1–7 days of silence (exclusive at seven) can prompt an internal offer review. Check the last manager, channel, receipt, earlier refusals, outstanding attempts, bookings and intervening work. An administrator may review such a team offer without acquiring the owner's seasonal reminders, draft or reply shortcut. An incoming question replaces the review. A day-old generic fragment follows these offers. A concrete customer question about an offer still leads them.

Direct itinerary messages can qualify even without a link. The existing package parser must establish a route, hotel, nights, future departure and a complete RUB price. A month earlier than the month of sending rolls into the next calendar year. Read the day at midnight in Moscow. For a delivered review, select one complete option by destination and the number of verifiable criteria met, then by lower price. Its price, dates and nights always travel together. The commission proxy is 7% with the existing cap. A stated total ceiling also limits the amount. This private input never establishes a current quote, a customer choice or permission to contact.

Changing tabs during the initial list read cancels the superseded request and starts the chosen list immediately in the same session. Late results cannot replace it. The two lists use the same live reply boundary check. A final manager send can prove that all customer inputs and handoffs were covered. An uncertain boundary goes through the full queue calculation. Tasks, access and the latest message remain live.

Back and Refresh update an already admitted Ideas page in place. Temporary unavailability retains the current page only within the same active session. Revocation and privacy clearing still take precedence. After losing focus or connectivity, an idle Ideas list may fetch fresh data under the same admission. This recovery can retry a temporary read once. It never restores old content or retries a write.

The “Без ответа” filter inside “На разбор” shows outstanding, unrestricted waits on the loaded page and leaves active work visible. A stale turn has no contact shortcut. A manager promise leaves Ideas at seven days overdue and stays in the task system.

Administrators can filter “Ошибки доставки” on the loaded page. A customer request or recorded handoff and a failed send by the current owner within 14 days can create one read-only review. After a successful reply, the last message must be a new human input strictly later than any prior confirmation. It requires the same channel and recipient, an earlier message clock, no later handoff, restart, reassignment, booking or reply, and no open task or unsettled attempt. A live action always takes precedence. Manual dispositions and suspensions remain in effect. The flag is outside the v1 idea object for compatibility. Only the aggregate `delivery_checks` leaves the private feed. This count can overlap a pending review or a manual disposition. A failed attempt alone cannot establish what the recipient saw.

A currently unanswered request with a verified departure in the next three Moscow calendar days, including today, also calls for an urgent reply. The commercial estimate already accounts for departure timing. An approximate target, an offered alternative or a date alone cannot establish urgency.

An admitted profile with explicitly empty observations can still corroborate a recent dispatch or a delivered sales check through its original source records. Verify the journal version, subject, cutoff, payload and source snapshot for each message used. A missing Ghost marker requires the exact recorded dispatch and matching bot acknowledgement. A conflicting marker invalidates the fallback. Neither historical probabilities nor contact permission transfer. For a city discrepancy from a form, verify the full current questionnaire, future dates and the same different origin on every option.

For an ordinary delivered package with empty observations, require a complete confirmed questionnaire, a known departure city, current dates, a reply within one day of the input and an exact reparse of all options from the verified copy. Mixed routes must also parse independently in the same order. Check the origin when comparing an older selection, even after the immediate sales check expires. If the requested city is known, a different or unverified departure city cannot supply the price or a match. Count a proven origin or party conflict among mismatches.

### Forecast coverage

A verified family handoff can establish a single departure day even if a customer wrote the day next to the month or attached a word to the child count. Match each answer to its own prompt, require a known origin and consistent headcount and ages, and permit one immediate repeated affirmative answer before the count. When a handoff interrupted the semantic context, the original profile can still contain verified human answers. Check their journal entries against the current questionnaire and acknowledgement. Only the day is carried forward. The bot's summary cannot establish a destination, a price, or a matching offer.

The final fallback for a general MAX or Telegram estimate examines at most twelve messages per conversation. A verified navigation button can lead back to an independently verified human answer. The click supplies neither intent nor a new time for that answer. A contact or linked reply supplies participation only. Never use the phone number or quoted text. It checks sender, delivery, subject, journal and current permissions again. It uses only participation, direction and verified elapsed time. An undated exchange receives no recency credit. A one-sided confirmed manager send is weaker evidence than an exchange. These conservative weights can only reduce the general estimate. They do not measure observed conversion. Expired forecasts cannot supply their old amount, probability or trip facts. Unverified evidence still leaves a general estimate. No new reminder or permission follows from this calculation.

An outbound system notice can interrupt an unanswered question. When the signal clock, message, permissions and journal still agree, keep only the customer's participation and its age. The notice cannot refresh the customer's clock, carry forward a price or grant contact rights. Keep the general estimate when the evidence cannot be verified.

An interrupted questionnaire can leave just the number of adults and children. A conflicting count still warrants a check. A matching count by itself cannot establish trip fit.

The audit and offline evaluator cover all admitted open commercial dialogues, including website leads and questions after handoff. Interactive reads evaluate every potential action before pagination. A forecast alone never triggers an outreach suggestion. Service incidents, restricted contacts and completed sales have separate rules. In a commercial group the manager sees “С учётом прогноза” or “Базовый прогноз”. The exact amount, probability, profile, evidence and sort key stay on the server. Current, priced, matching offers may show indicative bands for the chance of booking and expected gross commission in the sales preview. Unverified or outdated evidence cannot supply these bands. An eligible owner Ghost can refine the action without changing the commercial order. Opening the transcript still checks the full context before allowing display. No provider calls or writes occur during reads.

1. For eligible MAX and Telegram leads, check the [saved estimate](../docs/MODELED_CONVERSION_VALUE_EXPORT.md) for the actual customer turn. The profile, source journal, evidence, message contents, scope and horizon must agree. Version 3 uses the probability of payment within 30 days times 7% of the total party price, with the commission base capped at 100,000 RUB. An unknown price uses a provisional base of 10,000 RUB. The estimate measures gross commission before costs.
2. With no profile or a verified lag, the current Sol probability for that exact input can use the provisional base. An interrupted or superseded question cannot reuse an old price.
3. Otherwise use illustrative stage priors from the existing semantic model. The starting assumptions are 5% for an open conversation, 8.3333% for selecting or an offer sent, and 33.3333% for booking or confirmed direct intent. An unavailable or denied personal profile grants only the general 5% baseline. These assumptions are uncalibrated until sufficient matched outcomes are available.

A manager reply ends the pending turn. The full inventory still estimates commercial opportunities for 14 rolling days after a verified reply. The latest customer input and the reply have to belong to the same current conversation in chronological order. A confirmed, still future package can contribute even before the first full day or after seven days. The reminder interval stays unchanged. An older request or a callback contributes no price, request details or contact permission.

For answered conversations including offer reviews, adjust odds for the interval from the latest input to the last confirmed send (six-hour units capped at four), subsequent silence (five-day half-life) and up to five extra verified answers. Intent, objections, party, nights, budget and trip dates can refine the estimate when supported. These weights are uncalibrated. A verified exchange with only timing or participation data is counted separately. Missing or invalid authorization never becomes a personal estimate.

Only a verified recent customer turn can refine a stage prior. A concrete offer question starts at 16.67%, a pause or price objection at 2.5% and a refusal at 0.5%. The starting upper bound drops to 8.33% after one day and 2.5% after seven days. The counts `contextual` and `aged` are disjoint parts of `baseline`. Both are heuristic. A current question about a specific offer competes by estimated commission without a second one-day penalty in its priority group.

The private Ideas projection compares the most recent direct customer text with confirmed complete future options. A flexible window contributes timing only. Explicit criteria include the country when recognisable, departure window, hotel nights and overall RUB ceiling. Unknowns stay unknown. A callback, missing receipt, superseded journal or unrelated earlier trip cannot supply a price. After a manager reply a valid current profile can admit a new estimate from the delivered itinerary. The old saved price and probability stay out. A profile denial, known sale or observed payment hold takes precedence.

For eligible recent turns the odds of a sale are multiplied by 1.25 for a match, 0.8 for a partial match and 0.5 for a mismatch. A different country limits the combined factor to 0.25. For departures in 0–7, 8–14, 15–30, 31–60, 61–90 or more days, the factors are 1.6, 1.35, 1.15, 1, 0.9 and 0.65 respectively. An elapsed window uses 0.1. A date outside a strict window cannot gain urgency. Probability is recovered from the adjusted odds and multiplied by the commission base. These are expert assumptions, pending comparison with realised sales. Frozen profiles, Sol, attribution and conversion exports remain unchanged. The separate offline capture has no live manager offer review.

Only consecutive, verified bot question and customer answer pairs can complete a live questionnaire. Look back at most eight pairs and two hours from the admitted input. Each answer must be evidence in the same allowed profile. Validate both messages against the current journal and stop on edits, gaps, non-text inputs or another conversation. Never cross a manager reply. Party, dates and price must belong to one option. A price for a different party is discarded. A country or date alone cannot confirm fit. A reference to earlier dates cannot earn a match or urgency bonus.

### Production coverage check

A customer turn after manual resolution, a questionnaire followed by a bot handoff and a recent button can contribute to the same 14-day calculation. A service notice does not reset customer age. The interaction model discounts different types of actions separately and uses participation in the verified exchange. A button or a system notification never supplies trip facts or revives an earlier quote. Only a journalled customer action with a current allowed profile can qualify on this path. Recent records without any such evidence remain visible in general coverage.

Some historical controls do not establish that a human clicked. Do not treat a launch command or an uncertain callback as a request. In those cases use only the absence of a subsequent response after a separately verified manager delivery or a count of earlier journalled customer messages in this window. These signals can only reduce the general estimate. They never supply a price, travel dates, personal details or permission to contact. With neither fact the estimate stays general. The count `recent14_history_only` is part of the behavioural total.

Short hotel quotes with an explicit flight, accommodation, meals, transfer and insurance package can supply an amount for ranking. Each dated hotel block must have one exact total. No airport, party or destination is inferred. This format alone never opens a reminder. If the set of open dialogues changes during the CLI check and the independent follow-up read confirms the new set, the check repeats once within its original time budget. A second disagreement still fails the check.

A historical MAX bot-labelled button continues to block all reminders. Only when a later human message precedes a verified manager delivery can the subsequent quote supply a price. An unanswered question followed by navigation and a system notice can retain the verified count and age of prior participation if its exact identity and clock agree with the admitted message. Neither the notice nor the click restarts customer activity.

The six `recent14_general_*` counters break down the remaining general estimates by missing customer input, invalid customer clock, exclusion, unverified receipt, insufficient profile evidence and other cases. No row identifiers leave the audit.

The `recent14_*` counters use the latest recorded activity or latest human input within the last 14 days. The inventory includes conversations with no current action. After scope, service and outcome exclusions, `eligible = individual + general + missing` within this window. Behavioural estimates form a subset of individual estimates. Price, departure, comparison, human input, manager reply and pending coverage can overlap. `unknown_activity_clock` counts eligible conversations without a trustworthy last activity time across the entire inventory. Never infer recency from an unmarked database date.

The ordinary production snapshot exports only fixed integer counters and a boolean in `manager3_feed`. It reconciles the open manager inventory independently of customer joins, then checks the administrator's first page and replays all page selections over one reading of the private ordering keys. `eligible` counts open commercial leads after explicit exclusions. `baseline` is part of `forecasted`. A successful coverage check says nothing about forecast accuracy.

For the canonical reply queue, `pending = covered_pending + excluded + missing`. Coverage includes active work, personal deferrals and collapsed reviews. The three counts are separate. The first ten sales also have aggregate action and wait counters. A seven-day wait at the top fails the check. The optional validation group covers forecasts actually recorded before outcomes. The separate retrospective tests only initial input signals on a bounded sample of verified closed trips. No matched cases means insufficient evidence. An absent group indicates an unavailable check. A contact refusal or a proven historical turn tied to a promise overdue by at least seven days may explain an exclusion. The collector separately checks assigned requests against their owner's access and ranking, including personal deferrals. It never signs in, marks a conversation read, changes assignments or sends a message. The owner check covers server-side eligibility, not browser rendering.

The count `priced_reviews` covers reviews whose baseline used an itinerary amount. In the first ten, `top_priced_offers` is a subset of offer reviews, and `top_requests` is a subset of replies and assignments with an explicit request or offer question. Do not add these subsets to the other counts.

`top_individual` counts saved, Sol or contextual estimates. `top_departures` and `top_fit_checked` give separate coverage of timing and comparable criteria in the first ten. `departure_estimates`, `fit_matches`, `fit_partial` and `fit_mismatches` cover the full audit. Inspect actual order and requests after release. Test fast and delayed refresh, transient errors, changed priority, re-entry and revocation without retaining private data.

Incomplete reads, even a change during the scan, are not proof of coverage. A failed or over-budget scan can yield just `ok=false`. Check the next normal snapshot before diagnosing a persistent gap. Do not repair business records to make a counter green.

The CLI allows up to 30 seconds for the complete inventory, including old conversations with no action. The interactive page uses its own unchanged limits. New reports include a `checks` map with a fixed result code and elapsed milliseconds for the inventory and each independent comparison. Only a complete, validated group has counters. An absent group is unavailable. A failed inventory keeps `ok=false` even if an independent CRM comparison completed. A completed inventory may also report a real coverage defect. No raw exception or query text is exported.

### Checking delivered selections

The inventory scans manager sends in eligible conversations, including answered requests without an active reminder. Interactive reads check action candidates before paging. The latest selection can be followed by a customer choice, a new question or a manager answer. The current verified review takes precedence. A supplementary comparison uses up to 64 messages with consistent recipient, owner, source, delivery and recording clocks. An older delivery marker outside that window can only establish that a selection was seen. Native publications require the complete ordered group, original snapshots, manager receipts, matching card renders and transcript. Text packages use the same price and trip parsers as offer review. No external link is fetched.

For a supported Qui-Quo link the only eligible page is the private observation tied to that exact send, captured within 60 seconds and by the first customer response. Missing evidence stays unknown. A display amount without a verified whole-party basis cannot establish fit to budget. Missing destination or ambiguous variant order must never be guessed.

Compare one coherent option at a time. An explicit choice narrows the set. Confirmed constraints may include departure city, destination, resort, departure range, latest return, nights, party and total budget. A match covers stated, verifiable dimensions only. It cannot certify hotel quality, availability or an exact flight home. A verified fresh comparison can refine the existing odds once. Historical messages cannot supply an old price, a deadline or permission for outreach. A change of trip, access denial or unverified send cannot promote a new inquiry.

Count each detected dialogue once in `offers_total`. The exclusive results are `offers_compared`, `offers_no_options`, `offers_no_request`, `offers_changed`, `offers_expired` and `offers_unverified`. The `offers_prior_only` subset of unresolved results covers requests verifiable only at delivery. It is separate from the live fit. `offers_date_changed` is a subset of changed requests. `offer_scan_failed` counts affected projections when the additional reader is unavailable. The list still works in that case, but the audit is incomplete. `recent14_offers_detected` and `top_offers_detected` supply the denominators for `recent14_compared` and `top_fit_checked`. No delivery proof, individual estimate or message leaves the server in this report.

The full inventory splits `offers_unverified` by the first check that prevented comparison. The `offers_gap_*` counts distinguish the history window, scope, receipt, missing send clock, delivery, publication cards, request context, reply context, form and other causes. They must sum to the unresolved total. Missing clocks on old selections cannot establish trip dates. A native, confirmed one-way manager send following a menu interaction can lower a prior. The menu itself supplies no intent, price or date.

### Offline validation against CRM

The dialogue audit checks the same authorized CRM population without requiring a trip binding. A conversation may cover multiple requests, so these results cannot be used to adjust prices or probabilities. It counts wins separately at every step. For each of up to 100 recent outcomes it checks two independent sources.

- A saved live V3 estimate has to predate the result day and cover it in its 30-day horizon. The first predicted value is checked even when it fails. A probability of at least 0.166667 is classified as a strong signal.
- A separate retrospective applies today's interest rules to up to three initial customer messages before the first manager reply and before the result day. A concrete request, offer question or booking signal counts as strong. A decline or pause clears that signal. A legacy wall time must be early enough across all plausible UTC offsets. This tests early interest only. It cannot reconstruct a monetary forecast or measure net income.

Undated or ambiguous results stay outside both checks. A missing, late, expired or unverified prediction is counted separately. No conversation text, identifier, sale amount or contact details are published.

The snapshot splits the entire inventory into `all_individual`, `all_general` and missing forecasts. `all_behavioural` and its narrower `all_history_only` group distinguish participation from stronger evidence. Compare this inventory with the rolling 14-day window. Do not treat a general estimate as individual or a history-only estimate as a priced tour.

For incomplete histories the last pass rechecks the current subject,
owner and message boundary. A verified customer turn can lower the general
estimate even when delivery of the manager's message cannot be proved.
An entry, request for help, current assignment or attempted contact can
contribute a smaller, age-adjusted estimate. Reassignment and a new session
cut off older evidence. Never infer interest, a delivered offer or a sale from
a manager action. The diagnostics count these inputs separately from priced
estimates. If the evidence is insufficient, retain the general estimate.

If the CRM has no usable transition, the last incoming record can
independently establish how long the conversation has been inactive.
Recheck the owner, recipient, conversation, current inbound, latest row
and dates first. A later manager message cannot make the customer action
more recent. A new launch ends the older questionnaire, including after
an automated greeting. No old price or previous booking intent crosses it.

A verified launch or repeated form controls can date the current session.
Use these only for a conservative history discount. A legacy document
observation may contain a promise to prepare a contract. Recheck the
exact, unedited owner message against the immutable journal before using
an independent later customer turn. A verified final dispatch needs
service, not a new sale. Neither case proves payment. Keep the original
saved evidence and its rules unchanged.

An independent read-only check counts all permitted native MAX and Telegram CRM results and wins (`crm_total`, `crm_total_sales`). It inspects the latest 100 results for a unique bound trip, a live V3 value frozen on the initial input before the result and a contemporaneous manager confirmation within a completed 30-day horizon. A sale dated on the forecast day is ambiguous and excluded. An unknown outcome is never a loss. This tests the saved V3 source only. The optional Brier score in millionths requires at least ten matched sales and ten losses. Aggregate absolute commission error uses the larger of forecast and proxy totals as denominator, expressed in basis points. It requires ten priced sales and ten losses. With a zero readiness flag the corresponding score is unavailable. Neither check writes forecasts or updates calibration.

After migration 129 the existing AnyTour preparation tick uses spare time after its normal work for two independent private captures. No new schedule is installed. Each tick handles up to 48 dialogue candidates and one page of confirmed trips. A rolling cursor prevents starvation behind rejected rows. Reads of the UI and diagnostics never record a forecast. An interrupted or skipped pass leaves the feed usable.

Both automatic passes skip locked MySQL rows. They use the team projection for verified package prices and checkout evidence without a manager identity. These observations measure the raw forecast at capture time. A later feed may reflect new messages, elapsed time or a calibrated value.

Keep the first general estimate, the first individual estimate and the first individual estimate with a current comparison when available. When the first individual estimate already includes a comparison it serves both purposes. A subsequent pass cannot rewrite an earlier stage. The dialogue table holds scope and message references, probability, commission base and estimate, timing, source and fit indicators. It stores no message bodies. The dialogue cohort is separate from advertising and from the confirmed-trip correction. No retrospective records are inserted for finished deals.

The observations probe counts eligible recorded conversations over 150 days. Count one result per conversation, preferring the first eligible individual estimate, and report the after-selection subset separately. Only a verifiable manager outcome before the original horizon and after the prediction day can qualify once the horizon closes. Missing outcomes are unknown. A conversation may cover several trips. No dialogue-level adjustment is applied.

The fresh half of the dialogue collector checks a bounded reserve of recent candidates before assigning slots. Already booked and inaccessible conversations can no longer consume those slots. The independent cursor still advances through older rows. The collector rechecks each admitted row at commit.

In the retained dialogue cohort, `observations_closed` and `observations_closed_sales` count the intersection with current native CRM closures and wins, including unverified outcomes. The CRM sample and this cohort have different denominators. A verified outcome still within its forecast horizon appears once in `observations_pending` and, for a sale, `observations_pending_sales`. A qualifying mature pair takes precedence. Provisional outcomes never contribute to calibration or measured accuracy. Missing counters in earlier snapshots mean unavailable.

Run the private CLI from an AnyTour installation for manual checks.

- `php tools/manager3_forecasts.php --coverage` reads aggregate coverage for assigned and unassigned open conversations. Support, contact restrictions and any remaining gaps are separate. No history or migration 128 is required.
- After migrations 128 and 129, `php tools/manager3_forecasts.php --capture` runs the full confirmed-trip pass and one dialogue batch. A single current, manager-confirmed trip without an earlier outcome or booking event is eligible for the trip cohort. The first raw observation is immutable, stores no text and cascades with the private trip. Later capture never extends a saved forecast's horizon. Sol uses the customer's input time. A baseline starts at capture.
- Run `php tools/manager3_forecasts.php --refresh` daily to capture and replace the aggregate. `--report` computes the same anonymous report read-only. Only a current CRM result bound to the same customer, conversation and trip within the original horizon counts. Missing, changed, reopened, inconsistent or late outcomes remain unknown. Sale amounts give a commission proxy using the same 7% rule. Cash receipts and net profit are outside the scope of this check.
- Each source has separate older observations (90–150 days ago) and a later check (30–60 days ago). The gap allows older outcomes to mature. A factor needs 50 and 25 matched outcomes respectively, at least 80% coverage in each set, both positive and negative outcomes, and prices for at least 80% of recent sales. The ratio of observed to predicted sales is bounded to 0.8–1.2. It applies only if both the Brier score and absolute aggregate commission error improve on the later set. These are conservative starting settings for this matched subset. The job never changes CRM, the underlying model, assignment, or advertising.
- Missing, expired (48 hours), future or invalid aggregate data leaves the original ranking in effect. To disable corrections immediately in a maintenance window, stop refresh and remove only the aggregate row. Retain the immutable history and migrations.

The focused Ideas view rereads after five seconds and requests an earlier refresh on an observed change to the open conversation or Ghost. Updates can coalesce. A simultaneous change of content invalidates that response and allows a later read. Refreshing the list keeps the selected chat, search, editor and manual work intact. Switching to Dialogues stops the timer.

## Bundled features and independent changes

The bundled inbox can expand an Ideas search to Dialogues or to all
loaded channels on request. Quick view distinguishes contacts with the
same name on one channel by conversation number. The bundled HTTP handler
reports the read API version in `X-Manager3-Contract`. These features ship
with APP even when both registries select `bundled`.

On wide screens, advancing through the unfiltered Ideas cards can fetch another page of excerpts. This does not open a transcript.
Selecting a row opens its history. For a fresh question with an uncut excerpt,
the separate reply button opens a local draft after a fresh conversation read
confirms the channel, conversation, last customer message ID and exact text.
If another message arrived or the text changed, review the history first.
The shortcut never inserts Ghost. Topic labels are local hints and do not
change ranking, deadlines, ownership or booking status.

The editor keeps the question and preview action visible while the trip
controls scroll. On very short screens the whole dialog scrolls.

### Personal Ideas deferrals

With migration `127_manager3_idea_deferrals.sql` and the matching APP and
reader, “Отложить на 15 мин” saves a personal deadline for this question.
The same manager sees the remaining time on the next admitted inbox read,
including on another device. Sign-in never extends the original deadline.
The UI shows the server deadline in Moscow time. “Вернуть” ends it early.
Losing focus still clears the screen, local dismissals (“Убрать идею”) and
drafts. No personal decisions are stored in browser storage.

Ranked Ideas can defer an assigned, current reply even beyond the first
page of Dialogues. The server checks the full question, owner, channel,
urgency and open tasks. A new or edited question, urgent support, an
open task or an unassigned conversation cannot be hidden in the ranked
feed by an earlier deferral. Changes on another device take effect on a fresh read.
The inbox stays read-only. Only the explicit same-origin POST to
`/manager/manager3-deferral.php` writes a preference after checking admission,
CSRF, the session binding and a version tied to that session. Each manager
and conversation pair retains one fingerprint, revision and expiry, without
message or draft text. Expiry and restore keep the revision to reject stale
requests. A lost response calls for a fresh read without replaying the POST.

The legacy inbox can still offer window-only deferral without the optional
fields. Ranked Ideas only offers a timer for questions with an authenticated
server version. Install migration 127 and the matching APP and reader together.

Develop and test UI and PHP changes independently using the routes below.
When an accepted change becomes part of the baseline, port its reviewed
source and regression tests in an ordinary APP PR. Keep the independent
PRs separate. Compare the four UI assets and two PHP files built for the
same candidate, including any intervening APP edits.

An APP PR does not change an active selection. Before an incompatible APP
change, follow the [existing transition rules](#independent-releases-after-the-initial-trial)
for each active component. Once both select `bundled`, the APP release
provides the incorporated features without republishing either package.
Preserve both journals and retained releases. Base any new independent
change on the installed APP.

## Server releases

The [server command](../docs/MANAGER3_OPERATION_V2.md#independent-server-command)
switches the HTTP v1 handler and response projection independently of the
static UI. The private manager3-server directory has separate releases,
current pointer and operations journal. The APP loads the verified immutable
pair under the shared Manager3 lock, then releases the lock before session
access. The PHP worker and origin are shared. The existing cookie scope, APP
access revocation and storage stay unchanged. A missing selection uses the
built-in handler. An invalid selection fails closed.

## Independent static resources

Bundled CSS/JS are pinned by SHA-256. The optional immutable registry uses private `max-search-bot-private-logs/manager3-ui-releases/` with its own `operation.lock` and `current` symlink. It never uses Manager2's path, pointer, manifest or lock. Runtime is read-only and never creates a directory, pointer or release. A missing pointer uses bundled assets; a present invalid/busy pointer refuses the preview. Versions use `<sha256(manifest.json)>-<sha256(base SHA)>`. The original `anytour.manager3-ui.v1` manifest has ordered keys schema, base and assets. It binds the 40-hex base and SHA-256 hashes of manager3.css and manager3.js in that order. Files and manifests are bounded and non-symlinked. Old valid immutable versions are readable by exact reference independently of current. A bundled request with a mismatching digest refuses rather than serving different bytes.

The existing publisher owns activation and rollback. Admission does not write to the private list, consume a grant, activate a UI pointer or change Manager2 permissions.

### Offline package preparation

The v1 package builder accepts a change to the existing regular file
`manager3/assets/manager3.css` alone. It includes the unchanged shell JavaScript.
A change to `manager3/manager3-inbox.css`, even together with the shell CSS,
requires CORE on a v1 installation because v1 cannot switch `reader.css`. PR test scope and
package eligibility are separate decisions.

Use a fresh local output directory outside the release registry. Supply full
commit IDs for the installed base and the candidate. Keep the receipt beside
the version directory. Recheck both IDs from the trusted release record when
verifying a prepared package.

```sh
python3 tools/manager3_ui_package.py prepare --repository . --base "$base" --source "$source" --output "$out"
python3 tools/manager3_ui_package.py verify --repository . --base "$base" --source "$source" --output "$out"
python3 -B tests/run_manager3_ui_package_regression.py
```

Verification compares the exact bytes and file set with Git. It confers no
release authority. The publisher still owns current-base validation, CI,
compatibility, revocation, locking, installation and rollback. Neither command
updates the active version.

### CSS-only v2 trial

The explicit `--styles` option accepts only modifications to the regular shell
stylesheet, inbox stylesheet or both. Each version contains both stylesheets.
The canonical compact JSON manifest uses ordered keys schema
(`anytour.manager3-ui.v2`), base, core and assets. The core hashes bind the
template, shell script and five reader modules. The asset hashes bind
`manager3.css` and `reader.css`. Both scripts come from CORE. The reader
resolves the style pair from one pointer under a shared lock. An incompatible
template or script refuses the page. Old CSS URLs stay bound to their own
version after a rollback.

```sh
python3 tools/manager3_ui_package.py prepare --styles --repository . --base "$base" --source "$source" --output "$out"
python3 tools/manager3_ui_package.py verify --styles --repository . --base "$base" --source "$source" --output "$out"
```

For an existing v2 package, use its trusted base, source and version plus a
local copy of its output including the receipt. Compare one proposed change
at a time.

```sh
python3 tools/manager3_ui_package.py verify --styles --repository . --base "$base" --source "$source" --output "$out" --current-version "$version" --next-styles "$next_source"
python3 tools/manager3_ui_package.py verify --styles --repository . --base "$base" --source "$source" --output "$out" --current-version "$version" --next-core "$next_core"
```

A style successor must descend from the active source and cannot silently
restore either modified stylesheet to its base bytes. The CORE comparison
requires unchanged loader and script contracts. The entire proposed CSS pair
must match the original or the active pair. Intentional rollbacks need separate
review. The comparison checks Git content, without observing the live pointer.

For an offline check across an intervening CORE update, append
`--after-core-styles "$next_source"` to the `verify --styles` command with
`--next-core`. The new CORE must descend from the active source and include
both active stylesheets unchanged. The next CSS diff is checked against that
CORE and cannot revert either active change to its original bytes.
`proposed_styles` describes a candidate only. The command keeps the original
receipt, never switches the active pointer and cannot attest to installation.

The current deployment workflow does not perform these checks. Before any
activation, the existing publisher must verify the installed reader supports
v2, recheck the trusted live snapshot, release permission and compatibility
under the shared installation protocol, and coordinate the CORE transition,
PHP cache invalidation and rollback. Keep v1 or bundled mode until then.

### Four-file interface v3 rehearsal

Run these commands from a trusted checkout on Linux with PHP 8.2. Use full
commit IDs and an unused local output directory.

```sh
python3 tools/manager3_ui_package.py prepare --interface --repository . --base "$BASE" --source "$SOURCE" --output "$OUT"
python3 tools/manager3_ui_package.py verify --interface --repository . --base "$BASE" --source "$SOURCE" --output "$OUT"
python3 tools/manager3_ui_preflight.py --interface --repository . --base "$BASE" --source "$SOURCE"
python3 -B tests/run_manager3_interface_regression.py
```

The source must descend from the installed base and change only existing
regular files among the two stylesheets, shell JS, manager3-inbox.mjs and
manager3-reader.mjs. The trusted PHP bundler takes all five reader modules
from that revision. The diff guard pins session, startup and transport to
the installed CORE. Template and service changes still require CORE.
One manifest binds both scripts and both stylesheets to the same version
and all twelve base files. Each JS change still requires review of data
handling, requests and session behavior and the applicable CI.

Preflight switches a disposable registry from bundled to v3 and back. It
compares all four restored responses and reopens the versioned links from
the previous page. Keep those immutable files for in-flight requests.
The active snapshot check rejects even a one-file change to the bound CORE.
The interface regression also loads two v3 packages on the same CORE.
It reads both sets of versioned URLs before and after restoring the first
version. This temporary test does not authorize an installation or adoption
by a different CORE.

### First interface installation and return

Install the publisher tools once through a fully approved APP release.
The legacy actions in `manager3-ui-route.yml` cover one initial v3 activation
and its return to bundled. Normal Deploy retains its existing job inventory
and downstream gates. PHP, session, startup, transport and mixed changes
still require APP. A successful rehearsal grants no installation authority.

1. Prepare an open, ready, same-repository PR against the installed main.
   Its entire history must contain only permitted interface changes. Use
   the exact head as the source, without test, workflow or server edits.
   Check the complete v3 version from `manager3_ui_package.py prepare --interface`.
   Confirm guard, regression and screenshots on that head and base.
2. Keep the existing publisher and its original occupied #1122 binding for
   both directions. The publisher supplies the action, PR number, source
   and installed CORE SHAs, full version, slot comment ID and exact slot
   timestamp. A new dispatch is required for the authorized return. Keep
   the PR open, the same base and the same lease throughout this first trial.
   Use the same comment and owner as the installed APP closure. An expired
   command does not release the slot. Wait for a successful original
   activation and its verified artifact before requesting rollback.
3. Preparation checks the tested merge, rebuilds from allowlisted files and
   rehearses PHP readback before entering the shared production-deploy group.
   The receiver reconstructs the package privately. The publisher repeats
   the installation, ownership and CI checks on a fresh challenge. No network
   call runs under the filesystem locks. The local decision expires within
   five seconds of issuance, including transit. The lock order is APP monitor,
   hotel catalogue, Manager2 style, then Manager3. Contention stops the switch.
4. Check the original run's manager3-result.json and all four HTTPS hashes.
   For rollback also check that the previous four immutable URLs still work.
   Confirm the actual authorized page separately. An isolated PHP reader does
   not establish availability to an authenticated manager.
5. For a verified rollback, check the existing release-slot job and its
   `manager3-return-` proof. It must restore the exact previous APP terminal
   and confirm readback before another release. See the [return contract](../docs/RELEASE_PRIORITY.md#first-manager3-interface-return-on-an-installed-app).
6. On rejection, missing evidence, pending journal, lost connection or
   uncertain result, keep #1122 and reconcile the same attempt. Do not retry,
   reverse automatically, recreate the journal or clear a lock. A completed
   return keeps both confirmations and the version directory. This first
   procedure cannot rotate further packages or rebind an active UI to another
   CORE. An unconfirmed switch blocks APP checkout.

### Independent releases after the initial trial

Keep the installed APP, its exact terminal and the original UI operation history.
Use one fresh acquisition of the existing #1122 publisher per command. Use the
current installed main and a ready, fully tested interface-only PR. Verify the
complete package version and its tested merge. Keep the PR open. Preserve any
priority marker, replace only an already completed slot binding when reusing the
same PR and check the new binding before dispatch. Never renew a reservation.

| Command | Reviewed version | previous | Result |
| --- | --- | --- | --- |
| publish | Candidate on current APP | Active version or bundled | Candidate becomes active |
| restore | Same PR, version and APP as the top publication | Its original predecessor | Pop that publication and serve its predecessor |
| retire | Rebuild of the active interface on a different, compatible APP | Active version from the older APP | Serve bundled after matching both manifests, all four assets and the CORE |

For publish, restore and retire, a busy initial file lock can delay the
operation by at most one second within the original five-second admission.
The receiver releases every acquired lock before waiting and checks the
same files and deadlines again. This applies only before any reservation
or registry change. There is no new dispatch or repeat of a write. If the
publisher reports an unsent challenge reply, retain the slot until the
original run has been reconciled. A missing receipt is never a successful
switch or a reason to clear the slot.

Each command has its own original dispatch, receipt and terminal. Keep the
acquisition through the final readback. A later publish may reuse reviewed
bytes with a new acquisition. The immutable journal pins the order of writes,
their parents, exact versions and original run IDs. Never clear pending state
or retry a command with an unknown outcome. Reconcile the original run.

On long histories the Manager3 readers request up to 40 runs at a time to
stay within the existing JSON limits. They verify disjoint creation times
against the complete count, keep tied seconds together, check the initial
page again and retain the checks for every earlier operation. The UI route,
its closer, verification and APP admission use the same history reader.
An incomplete or changing inventory, a saturated GitHub search (1000 runs),
an unsplittable second or exhaustion of the 32-window bound stops the check.
These reads do not renew an admission or repeat a command.

Before merging APP with an active interface, call
`manager3_ui_journal.require_compatible` on the installed and proposed commits
in the trusted full checkout. Review the complete contract list there. The
lock-owning deploy checks it again against the actual installed tree, active
manifest, retained releases, pointer, locks and history through checkout and
migrations. A contract change needs a verified return to bundled first.
Across an APP update, prepare future UI reviews on the new installed commit.
Rebuild the same UI for retire or publish a new package. Preserve the old
version URLs. Read the original [release proof](../docs/RELEASE_PRIORITY.md#independent-manager3-operations)
and confirm the active page separately in an authorized manager session.

### Versioned conversation responses

The APP owns session and role validation, CSRF, access revocation, storage and
no-store responses. Both profiles serve the same Manager3 read API v1. The
bundled and v3 profile is `conditional`. A matching digest can omit an unchanged
transcript. The v4 profile `full` returns the authorized transcript even on a
digest match. Each conversation request takes one verified snapshot before
opening its session. Existing tabs can consume either representation.

To change only that behavior, retain the exact four active assets and change
only the transcript value in `manager3/read-profile.json` to `full` on the
reviewed source. Keep the canonical file format and final newline. The profile
is bound to the version by the manifest digest. No PHP, paths or new
permissions are accepted from the package. Check `X-Manager3-Profile` on both
sets of assets and in a synthetic authorized conversation. A later UI publish
must preserve the profile. Use the matching restore to return to the previous
version on the same APP. After a compatible APP update, retirement requires
a matching rebuild including the profile before switching to bundled.

## Verification

Run the PHP preview and prepared-reply regressions, node --test tests/manager3-*.test.mjs and the Manager3 shell Playwright suite on synthetic data. Check anonymous redirection, session changes, a revoked role, a delayed reply, no stale Ghost on conversation switch, and current asset hashes. Keep independent publication of Manager2 resources separate.

### Sales review calendar

Migration 132 adds a reason and a business review time to the private idea index. New evidence replaces the prior plan. Urgent checks use the next full hour. Other sales use 11:00, 15:00, 19:00 and 21:00 Moscow time. A technical refresh cannot postpone an earlier pending check. The existing worker still checks the earlier of the review time, its ordinary interval and Moscow midnight. Closed, restricted or paused cases wait for changed evidence. The index never grants permission to contact a customer.

Migration 131 adds an optional private review outcome. Only the assigned manager can mark an eligible quiet offer for re-evaluation at one of the next seven 11:00 Moscow openings. A changed question, offer, assignment, deadline or urgent signal supersedes the old mark. Until then the mark can be removed in “На разбор”. The opening triggers a new eligibility check. It guarantees neither a sale nor a return to the same position. This action never changes the CRM stage or sends a message.

The decay intervals for unanswered requests and offers are ranking assumptions. For a separate, read-only evaluation use `php tools/manager3_forecasts.php --report-commissions < /private/ledger.json` in the authorized CLI environment. The private JSON array contains rows of [integer conversation ID, 32-hex trip ID, 32-hex binding operation ID, integer actual gross commission in kopecks]. Never commit the ledger or include it in logs. Only verified outcomes after the frozen observation count. Reporting the aggregate normalized error requires at least ten paired sales, ten losses and 80% coverage of outcomes and commissions. A tour price cannot substitute for a paid commission. This report does not train or apply a calibration.
