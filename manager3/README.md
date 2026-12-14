# Manager3 read-only dialogues

The protected shell displays one ranked inbox. The first page contains at most 100 open AnyTour conversations, prioritizing overdue tasks and unassigned requests before recent activity. Search filters this page. Only the selected conversation can display its current, unexpired Ghost. A manager can explicitly insert a current Ghost into an empty local draft, edit and preview the reply. Manual edits, itinerary inputs, local trip names, the chosen trip and text selection are retained per conversation and channel in admitted memory across reads. Recheck restored text and prices against the latest question. Losing focus, hiding the workspace, losing admission or a failed read clears all drafts. No sending, generation, assignment, read receipts or server edits. Manager2 remains the working cabinet.

After a change of dates, flights or accommodation the editor retains the entered details and withholds the affected fare until the manager explicitly reviews it. The other offer remains available separately. The manager enters the total number of travellers and can include child ages in years, separated by commas. Changing either field invalidates group prices and baggage terms for both offers, including one left out of the reply. Dates, routes, accommodation and the draft stay available for review. The optional local comparison covers one or two offers for the whole party with a checked bag count per direction (initially one each way, zero for no checked baggage). Changing either count clears baggage terms and supplements for both offers. The manager enters verified accommodation, dates, both flights and a total including all mandatory charges, then confirms that baggage is included or enters the total supplement for the whole group on each applicable leg. An unknown charge is not zero. Amounts are calculated in integer kopecks. The manager checks the earliest price expiry in local time and reviews free text separately. Changing conditions, leaving the editor, a changed conversation or expiry invalidates the confirmed quote. No prices are extracted from chat or fetched from a provider.

Before the first calculation or after removing it, recognized ruble amounts in manual text stay in the draft until the manager sets them aside or verifies a matching quote. A fresh Ghost is tied to a conversation and has no verified fare of its own, so suggestions containing those amounts are withheld before display and insertion. The numeric checks do not validate arbitrary wording or amounts spelled out in words.

While a quote is incomplete or expired, the manager can preview a separate follow-up by choosing questions about dates, travellers, flights or baggage. For a short question like “А если 14-го?” this choice is also available before a calculation and while a quote is valid. The manager can ask whether the date refers to departure or return and whether to compare or replace dates. Neither the date nor the traveller’s intent is inferred. These extra choices follow the current question and its explicit trip links. Only the chosen questions appear in that preview. Returning restores the draft and selection without clearing the quote or lifting its review requirement.

For checked baggage, explicit claims about inclusion, charges and places must agree with the selected offer and direction. An unqualified promise applies to every offer in the answer. One suitcase for two people differs from one per person. Cabin baggage and weight are outside the quote and still require manual review. Questions do not change the selection.

The editor quotes one possibly missed baggage question next to the draft or preview. It checks explicit Russian questions about suitcases, checked bags and cabin bags for mentions in the visible reply. A confirmed quote covers checked baggage places and charges only. Weight and dimension questions need corresponding mentions in the same clause as the luggage type. A quoted question alone does not count as an answer. This is a reminder based on wording, not verification of the terms. It never enters the reply or blocks preview. It follows the current conversation and explicit trip links and is cleared on loss of access.

A direct statement such as “Вариант 2: вылет 14.05.2097, рейс SU 333” must match one leg of that specific offer. The editor checks numeric dates, explicit flight numbers and direction together, even when two totals coincide. A conflicting sentence can be set aside and restored. A question such as “А если 14-го?” does not select a date or direction. Free-form wording still needs review.

With two currently verified offers, “Сравнить варианты” shows differences in hotel, dates, flights and baggage alongside the full totals. This view is for the manager only. Choosing one offer, revising the calculation, expiry and leaving the editor clear it. A standalone “Берём” offers an explicit follow-up without a price to distinguish choosing a hotel from choosing a whole tour. No offer is selected or booked by this message.

After a confirmed quote changes, the editor compares both full totals and marks changes to accommodation, flights, dates and baggage within that trip. The manager can preview just the new offers while keeping the written reply intact. Including the reply requires a fresh review. Another edit clears that confirmation. Common numeric forms of a retired total block combined preview until corrected. With two confirmed totals, the editor also checks direct numbered claims such as “Второй дешевле”, “Вариант 1 дороже на 1 000 ₽” or “Первый стоит 214 тыс. рублей”. Direct rankings such as “С багажом первый вариант выгоднее” and “Выгоднее второй вариант” need both confirmed offers. Direct rankings and total prices can also refer to an exact hotel and room label, including a line copied from the trip summary. Prices stay bound to the named option even when two totals trade places. If labels coincide, use the option number. The editor does not infer an option from a partial match or from a quoted question. Removing the selection also invalidates these rankings. A conflicting sentence stays editable and can be set aside explicitly, then restored. The editor maps the selection into the remaining text and restores the original selection on undo. A verified difference can equal a previous baggage fee. When just one offer is included, its original number still identifies it even if both prices match. The editor flags explicit prices for the omitted offer, comparisons without a second offer and direct totals inconsistent with the selected group fare. A separately labelled base can match a past price when a verified supplement explains the difference. For direct statements about flights, dates, checked baggage and supplements, an exact hotel name or option number selects the itinerary to check. A matching detail on the other itinerary cannot confirm the statement. For duplicate names, use the option number. Within one sentence, linked statements share that itinerary until another option or hotel is named. When a term changes, the editor flags the sentence and underlines the first conflicting clause. “Выделить в черновике” selects the original text for a manual correction, leaving surrounding notes untouched. Each edit is checked again. The manager can also set the whole sentence aside and undo that action. Questions, qualifications, amounts in words and other free-form claims still require manual review. The text never supplies prices to the calculation.

A manager can keep up to three separate trips for the same conversation. The current question remains in view. With multiple trips, the manager explicitly links it to each applicable trip before Ghost can be inserted there. The link is private to the current read and can be removed. Switching trips or changing the link clears the confirmed price, preview and any unedited insertion. The selected trip keeps its own manual answer, cursor and offers. Nothing infers the target of a date change or updates a different trip.

## Server admission

- `/manager3/` issues an identity-free redirect to `/manager/manager3-preview.php`. Only the latter receives the existing Secure/HttpOnly cookie scoped to `/manager/`. Never widen the cookie or start another session in /manager3/.
- The protected presentation checks the active account, the exact session ID, the admin role and current AnyTour membership on every request. The login spelling and historical private list do not grant access.
- The HTML contains no account ID, CSRF, live transcript or private data. A direct template request is refused; the only protected presentation route rechecks the canonical session on each navigation/reload. Shared API permissions and CSRF remain unchanged. The static preview assets contain no privileged data.
- The admitted shell replaces its history URL with /manager3/; reload follows the server admission again. BFCache restoration triggers fresh admission. This is not a new identity or API boundary for future live data. The same-origin POST to /manager/manager3-read.php with action session returns only the current admin identity, existing CSRF and a session binding. Each inbox and conversation POST validates both values and checks the current project, role, visibility and session again after reads. A tab never silently adopts another login. Losing focus clears visible data and the next refresh uses the original binding. Without a local event, a server-side revocation is detected on the next request.
- In bundled, v1 and v2 mode CORE owns reader.js and provides the default reader.css. The five passive modules ship as one SHA-256 addressed ES module. No customer data or credentials are embedded in the bundle. The CLI-only demo is a separate synthetic test fixture.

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
regular files among the two stylesheets, shell JS and manager3-inbox.mjs.
The trusted PHP bundler combines the inbox with the four fixed modules from
the base. One manifest binds both scripts and both stylesheets to the same
version and all twelve base files. This is a byte comparison. Every JS change
still requires review of data handling, requests and session behavior and the
applicable CI. Changes to the template, service or session modules require CORE.

Preflight switches a disposable registry from bundled to v3 and back. It
compares all four restored responses and reopens the versioned links from
the previous page. Keep those immutable files for in-flight requests.
The active snapshot check rejects even a one-file change to the bound CORE.
Only the initial switch and rollback are rehearsed. Successive v3 updates
and adoption by a different CORE need a separate transition review.

The production workflow has no Manager3 switch or CORE compatibility hook.
Leave the registry inactive. The sole publisher must first coordinate both
operations under the installation protocol, recheck the currently authorized
version and any revocation, reconcile interrupted operations, and verify
the actual page and rollback before declaring independent delivery.

## Verification

Run the PHP preview and prepared-reply regressions, node --test tests/manager3-*.test.mjs and the Manager3 shell Playwright suite on synthetic data. Check anonymous redirection, session changes, a revoked role, a delayed reply, no stale Ghost on conversation switch, and current asset hashes. Keep independent publication of Manager2 resources separate.
