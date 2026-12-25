# Product Contract

## Owner clarification — tour choices, 2026-10-21

The agreed immediate path is native cards in Telegram/MAX → an explicitly liked
offer with its exact sent conditions → that preference in the existing Manager2
customer card. Preserve each offer version, whole-party amount/currency, demo
marker, rationale and material compromise. A preference is not a booking or
proof of a current final price. See `docs/TOUR_CHOICES.md` for implementation and
the next bounded sequence: shareable selection, selected-offer flight/price
verification, measured interest and evidence-backed dialogue learning.

This document keeps durable product decisions out of issue comments and chat history.

## Primary outcome

The bot should move a tourist from intent to a useful next step with as little friction as possible. A manager request enters the existing queue at any hour without mandatory phone capture. Outside staffed hours, keep the handoff with a truthful response expectation; self-service is an optional continuation. Contact/manual-phone actions remain customer initiated.

## Priority outcomes

For product decisions, optimize in this order when the context allows it:
1. useful manager conversation / manager reply;
2. tour results opened with correct parameters;
3. optional phone captured through a customer-initiated contact/manual-phone action;
4. site/channel continuation where appropriate;
5. reduction of repeated questions and unnecessary turns.

Do not optimize a micro-conversion at the cost of a higher-value handoff.

## Working-hours handoff

Working window: 11:00–21:00 Europe/Moscow.

The current handoff contract applies at every hour:
- every explicit manager request and non-hotel manager-first source enters `waiting_manager` at any hour, before customer confirmation; phone capture is optional and never gates handoff;
- outside working hours, keep that handoff and give a truthful next-working-period response expectation; self-service remains an optional continuation;
- hotel-channel and feed entries collect useful missing trip needs first; entry alone neither promises a manager nor enters `waiting_manager`, while an explicit manager request still uses immediate handoff; once enough conditions are available, the qualifying flow uses canonical manager handoff before confirming it;
- send the initial manager-entry greeting only for a new handoff. A new verified advertising visit in AnyTour gets a short service acknowledgement in a waiting or assigned chat. Keep the existing owner with no duplicate queue events or push. Ordinary source restarts stay quiet.
- after the initial manager-entry greeting, ordinary customer messages go to the existing manager/queue with notification and no bot reply, including legacy phone-step messages and typed numbers;
- automatic five-minute phone offers are disabled; explicit contact/manual-phone actions remain customer initiated.

During staffed hours, the UX may assert manager availability only when it is positively known. Otherwise, confirm only that the request was passed to the existing queue. Presentation never changes operator shifts or routing eligibility.

The owner clarifications of September 29 and November 4, 2026 also protect
the `bot_started` recovery event and entry attribution, quiet ordinary restarts
after a manager has replied, existing trip conditions and the physical shift
interval. See [time and attribution rules](AGENT_TASKS.md#manager-time-and-attribution).

## Dialogue quality

The bot should not ask again for information already supplied and should tolerate ordinary natural-language variants and common typos when deterministic recognition is safe.

Confirmed live defects should become regression scenarios using the exact customer wording where practical.

AI is a comprehension tool, not the owner of business state. Known deterministic values and canonical state transitions must remain reliable without relying on AI extraction.

## Manager experience

Manager Workspace V2 is the target workspace. It should help the manager answer the most important lead quickly, understand the original tourist conversation, see structured trip/contact/source data, and manage sales stage/tags/outcome/tasks without confusing these with the technical dialogue state.

Important Inbox signals include:
- unread messages;
  Counts include actual inbound customer messages and attachments, including
  historical/malformed metadata and literal text that resembles a button token.
  Recorded callback/start/bot_started actions stay visible in history but do not
  add unread messages. Counts, first-unread seeking and display acknowledgement
  use the same canonical customer-message population. Reading and replying are
  independent: reading never settles reply work, and “Ответ не требуется” never
  marks unseen messages read. Mine and the sales board use the current reply
  decision (including recurring questions), then the canonical task rank/deadline;
  unread volume does not rank conversations. Waiting retains its current-wait
  chronological queue. Delivery suspension continues to suppress automatic reply
  urgency without changing human tasks or operator shifts.
- current-reply waiting time and 5-minute risk;
- trip summary;
- sales stage/tags/outcome;
- next task/reminder;
- current owner/technical handoff state.

Quoted replies and forwards retain their captured text separately from the saved
original. The existing bounded, authorized original-message reader compares text
only: equal text, a matching potentially truncated excerpt, different text, no
comparable text, or unavailable original. Differences do not prove who edited
which version; an unavailable row never proves provider deletion. The comparison
does not fetch a provider, replace historical quotations, acknowledge messages,
or alter the reply draft. A refreshed quote/context invalidates a late read.

The conversation materials overview reads saved messages across the available
conversation history. It separates files, literal web links and explicitly
recorded sent offers, with sender, recorded date and a link to the original
message/context. Reading is bounded and continues across empty partial pages;
only an exhausted cursor means the saved history has been inspected. Later
arrivals appear after an explicit refresh. The overview does not fetch provider
media, mark messages read or create a new offer. Its modal and original-message
navigation retain the current reply, selected files and transcript position.

## Manager3 prototype review

Apply the relevant methods below to the [Manager3 read-only workspace](../manager3/README.md).
Record the exact UI source and the behavior under review. The bundled interface,
an independent UI package and the installed version can differ. Use synthetic
conversations, local fixtures and the existing [shell tests](../tests/visual/manager3-shell.spec.js).
Keep Manager2 responsibilities unchanged. No real messages, assignments, read
receipts, provider requests or server edits are part of a prototype review.

1. **[UI Research](https://aiforui.dev/skills/ui-research).** For an open decision,
   ask a specific question, such as how to reveal a match outside a channel
   without losing a draft. Compare 4–6 sources including inbox products, another
   field, an open implementation and a platform or accessibility guideline.
   Compare initial, empty, loading, error and return states, keyboard, touch,
   motion and labels. Cite each observation as measured, read in code, documented
   or seen in a screenshot. Give one recommendation, its rationale and any gaps.
   Use public examples only. Keep customer data and internal screenshots private.
2. **[Prototype](https://aiforui.dev/skills/prototype).** When there is a real
   choice, compare distinct interactions, usually three, in one local switcher.
   Hold the fixture and starting position constant. For example, count actions
   to resume the right reply and record any wrong-recipient selection. Explain
   tradeoffs and keep the approved baseline until the owner chooses. Exclude the
   switcher and discarded variants from delivery.
3. **[Break UI](https://aiforui.dev/skills/break-ui).** Pair an ordinary fixture
   with namesakes across MAX and Telegram, long names, missing avatars, repeated
   dates, multiple trips, empty filters and delayed reads. Check the recipient,
   channel, trip, cursor and manual text on return. A late reply or a stale Ghost
   must never appear in another conversation. Save the smallest failing case
   and a nearby valid control.
4. **[Mobile Native](https://aiforui.dev/skills/mobile-native).** Check the list,
   search and editor at the [project widths](../AGENTS.md#evidence-and-verification)
   and the relevant short viewport. Check tap targets, scroll restoration,
   keyboard occlusion, focus return, safe areas and zoom. Distinguish moving
   focus within the app from losing window focus. Record physical device results
   separately from emulation and name any untested behavior.
5. **[Fix Layout Shift](https://aiforui.dev/skills/fix-layout-shift).** With a cold
   cache on phone and desktop, delay local avatars, fonts, list refreshes and
   the suggestion panel. Record row position, reading anchor and editor controls
   before and after each arrival. Check that the row under a pending tap still
   belongs to the intended conversation. Separate intended scrolling from late
   movement. Fix the source of a confirmed shift and compare recordings and
   displacement under identical conditions.
6. **[Learn Taste](https://aiforui.dev/skills/learn-taste).** Reuse approved
   decisions before starting. After feedback, propose a rule with its scope,
   source, stated reason and a check. Keep inferred reasons open for confirmation.
   Record only confirmed preferences in the existing design record or relevant
   product section. Identify superseded decisions and use a regression for
   objective constraints. A local preference cannot change handoff policy.

**Combined check for interfaces with channel search and drafts.** Load two
conversations with the same display name. Only Telegram B has “Тур 19” in its
preview. Edit the reply for the second trip in MAX A and return to the list.
Filter to MAX and search for “Тур 19”. Choose “Показать во всех каналах”.
The query stays and focus moves to B without opening it. Open B explicitly.
Check that B has no draft or suggestion from A. Clear the query and return
to A in the same active workspace. Verify its selected trip and manual draft.
Changing trips invalidates the previous confirmation and preview.

Run independent controls with a fresh fixture each time. A query with no
matches anywhere offers no broader search. Delay a suggestion for A until B
is open and check that B stays unchanged. Window blur, hiding the workspace,
loss of admission or a failed read must each clear drafts.

Report the evidence, untested states and the [recurrence check](AUTOPILOT.md#manager3-recurring-defects)
in the existing review. Apply focused checks to small changes. Preserve all
required verification and independent release rules.

## Media

Customer ↔ manager communication should support photo, video, audio/voice and common files through the same protected conversation model. Text-only behavior must remain intact when media is unavailable.

## Guardrails

Do not change Yandex Metrica goals/counters or the existing lead-sending mechanism as part of product/refactor work unless the user explicitly requests that exact change.

Do not automatically change manager shift state to improve queue health. Push health and working status are separate operational facts.
