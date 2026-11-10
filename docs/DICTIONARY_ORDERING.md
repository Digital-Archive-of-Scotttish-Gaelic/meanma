# Dictionary View ordering

## Files changed in this increment

- `models/dictionaryorder.php` (new), `models/xsearch.php`
- `views/xsearch-form.php`, `views/xsearch-results.php`
- `elemental/meanma.xqm`
- `tests/Unit/DictionaryOrderTest.php` (new), `tests/Unit/ElementalChronologyModuleTest.php`, `tests/Unit/XSearchChronologyTest.php`, `tests/Unit/XSearchFormOrderTest.php`
- `tests/elemental/dictionary_summary.php` (new)
- `docs/DICTIONARY_ORDERING.md` (new), `docs/CHRONOLOGICAL_SEARCH.md`

## Definition

A dictionary entry is the existing case-insensitive surface-form/POS group returned by `/xforms` for the searched lemma. Chronological ordering means its earliest dated matching occurrence, not its frequency and not the date of the currently displayed citation page.

The only authoritative date is MySQL `text.date`. `models/dictionaryorder.php` uses `models/searchchronology.php`'s numeric MySQL ordering projection, preserving fractional dates without float conversion. Each form receives the earliest dated text's rank. If several dated texts attest it, later or undated attestations cannot displace that earliest dated text.

Ties use earliest text ID, then the original deterministic `/xforms` form/POS order. Groups with only NULL-dated or metadata-less texts follow every dated group, ordered by the lowest attesting text ID, then the same form/POS tie-break. No groups or occurrences are discarded. Split references such as `_192-11a` reuse the existing parent mapping to `_192`.

## Data path and performance

- Most frequent remains the Dictionary View default. Least frequent is unchanged. These modes do not request text summaries or query MySQL chronology.
- Chronological mode requests `/xforms?include-texts=true`. The existing indexed lemma search and grouping remain in place; each group adds a compact, distinct parent-text-ID list. No individual occurrences or contexts are returned by this endpoint.
- One MySQL chronology query orders the entire form summary before rendering. There is no per-form or per-result metadata query, schema change, or new index.
- Dictionary form summaries are not paginated in the existing UI: all groups are returned together. Citations within each group use `/word` server-side pagination and page-only context generation. They follow the selected corpus occurrence `order`, defaulting to chronological and retaining an explicit native selection. The form-summary selector remains independent.
- Switching between frequency modes continues to reorder the complete form summary in-browser. Switching to or from chronological mode reloads the summary with `dictionary-order` in the URL. Either change resets citation pagers to page one.
- The selected mode survives citation pagination, page reload, browser history, and the existing return-to-search link. It is carried as a hidden value on that search form. No new individual-result navigation or authentication behavior is introduced.
- Citation requests carry a generation counter so responses from an earlier page cannot overwrite page one after a sort reset.

## Original 1.3.1 validation and activation record

The additive Elemental module version is `1.3.1`. `/word` ordering, chronology batching, date handling, corpus XML, and indexes are unchanged. The preserved `meanma.xqm.native-1.2.0` rollback module is untouched.

Run `composer test` and `php tests/elemental/dictionary_summary.php`. The latter executes the actual XQuery module against an in-memory fixture on local Elemental; it stores no corpus documents and checks distinct attestations, counts, split parents, optional summaries, and text restrictions.

Final automated validation passed: 79 unit tests (270 assertions), 12 integration tests (95 assertions), all 167 security/HTTP checks, and eight isolated XQuery fixture checks. PHP syntax, extracted JavaScript syntax, whitespace, and the preserved rollback checksum also passed. Existing PHP 8.5 deprecation warnings remain unrelated to this increment.

For local activation, follow the WebDAV replacement procedure in `CHRONOLOGICAL_SEARCH.md`, preserve the currently active 1.3.0 module separately, and verify RESTXQ re-registration and `/version = 1.3.1`. Activate the XQuery before using chronological form summaries. An old module that ignores `include-texts` produces an explicit compatibility error rather than silently misordering forms.

For local rollback of this increment, restore that saved 1.3.0 module and revert the dictionary-specific PHP/view changes together. Do not restore 1.2.0 merely to remove this feature: it also removes the accepted main corpus chronology.

Local activation verified the previous `1.3.0` checksum (`edcab797308df554aa074051d802e2d552947992188ec277c68acad10d9d063d`) and saved it to `/tmp/meanma-pre-dictionary-1.3.0.xqm`. Re-storing the module automatically re-registered RESTXQ. The active `1.3.1` checksum is `d16dd7e4ac8d2365909452ffaa225413593485c4d390ff9fdae8dbfd77a05a10`. A byte-level pre-activation comparison confirmed all main corpus search code was unchanged except the API version marker.

## Recorded performance and limitations

Bounded local, in-memory search-summary observations (single runs, warm/cold cache effects apply):

| Lemma | Occurrences / forms | Standard summary | With text attestations |
| --- | ---: | ---: | ---: |
| `adhall` | 10 / 2 | 0.072 s | 0.005 s |
| `amaideach` | 1,001 / 7 | 0.744 s | 0.121 s |
| `an` | 3,036,916 / 223 | 79.258 s | exceeded 90-second bound |

The small-case measurements are not evidence that the optional summary is faster: the second query benefits from a warm cache. The added work is a distinct-text pass over existing grouped matches; no additional occurrence search is performed, and no occurrences are transferred to PHP. Very frequent lemmas can still be expensive because the existing Dictionary View already groups every occurrence. The extreme `an` stress case needs explicit browser/performance acceptance; the timed-out measurement is not treated as a successful chronology benchmark. No new index or schema change has been introduced to hide this cost.

Through the active PHP/API path, `adhall` returns the same 10 occurrences and two forms in all modes. Chronological mode correctly orders `adhall` (earliest date 1800.0) before `adhaill` (1950.0). Repeated chronology requests, an undated-only text restriction, and the native `amaideach` corpus baseline all passed.

## Browser acceptance checklist

1. Enter Dictionary View without `dictionary-order`: Most frequent is selected and frequency ties match previous behavior.
2. Select Least frequent, then Most frequent: all groups remain present and open citation pagers restart at page one.
3. Select Chronological (earliest first), using `adhall` as a small mixed-date example: the `adhall` group precedes `adhaill` because their earliest dated texts are 1800.0 and 1950.0 respectively.
4. Expand groups, move between citation pages, return via the existing navigation, and reload: the form-summary mode persists and citation counts remain unchanged.
5. Repeat with fractional-date and entirely undated attestations, with text/date restrictions and a very frequent lemma. Check latency before accepting high-frequency behavior.

No EC2 deployment, commit, or push is part of this increment.

## Word-form occurrence chronology follow-up

The expanded word-form panels have no separate occurrence-order control. Their requests explicitly carry the parent search's occurrence `order` on every page: chronological by default, or native when explicitly selected. No extra selector was added. The lexical-entry selector still defaults to Most frequent, and the main corpus default is unchanged.

The panels already share `models/xsearch.php`, `models/searchchronology.php`, and Elemental `/word` with the main corpus search. One MySQL projection per page supplies numeric `text.date ASC, text.id ASC`, followed by NULL-date IDs. The established Elemental document batches order the full matching sequence before `subsequence` selects the page; only selected matches receive context. Word-form, lemma, POS, and text/date restrictions stay in each occurrence request. There is no new chronology algorithm, schema, index, migration, or Elemental activation for this follow-up.

Occurrence links continue to open in a separate tab or existing modal, leaving the Dictionary View URL, selected lexical-entry mode, expanded panel, and citation pager intact. Page navigation and hide/show reuse the same word-form/lemma/POS context. Existing stale-response protection prevents an older request from overwriting a newer page.

Live pagination checks exposed one necessary shared decoder fix: a singleton Elemental `result` object was counted but not decoded, dropping a one-occurrence final page. The PHP client now normalizes it to a list before processing. This corrects result preservation for both search interfaces without changing their chronology or defaults.

Files changed in this follow-up: `views/xsearch-results.php`, `models/xsearch.php`, `tests/Unit/DictionaryOrderTest.php`, `tests/Unit/XSearchChronologyTest.php`, `tests/Unit/XSearchFormOrderTest.php`, new `tests/elemental/dictionary_occurrences.php`, and this document.

Run `php tests/elemental/dictionary_occurrences.php` for 12 read-only checks against the real shared XQuery paging/context code and an in-memory corpus. Its chronology projection comes from isolated numeric-date fixtures; it checks fractions, equal-date IDs, natural word order, split parents, NULL-last boundaries, full pagination, exact/optional totals, native fallback, and 10,005 synthetic occurrences. It uses the head-form indexed-search branch with in-memory nodes because Lucene indexes do not exist for these synthetic documents. Separate live API smoke checks exercise actual word-form + lemma + POS filtering against persistent indexed corpus data.

Final follow-up validation passed: 82 unit tests (298 assertions), 12 integration tests (95 assertions), all 167 security/HTTP checks, the existing eight XQuery summary checks, and all 12 new occurrence checks. PHP/JavaScript syntax, whitespace, and rollback checksum checks passed. Elemental remains the already active `1.3.1` module, with no XQuery or index changes for this follow-up.

Read-only live indexed checks preserved all five `adhaill`/`adhall`/`n` matches over three pages (two, two, then one), ordered from a dated 1950.0 text into NULL-dated texts. Requests took approximately 0.32–0.37 seconds. For `duine`/`duine`/`n`, the `/xforms` count and exact `/word` total both remained 50,572. Page one with an exact total took 22.53 seconds; the page starting at 10,001 with no total request took 24.97 seconds. These are single local observations, including context generation, not repeated statistical benchmarks. High-frequency latency remains a manual acceptance consideration; this follow-up adds no extra search pass or per-occurrence MySQL query.

Browser acceptance should include:

1. Open Dictionary View with `order=chronological` and expand `adhaill` under `adhall`: the dated hit should precede the undated hits. Repeat with `order=native` and verify native occurrence ordering is retained.
2. Page through all five hits at a small page size, including the singleton final page; no result should disappear.
3. Change the lexical-entry ordering, expand/hide/reopen a word form, and follow occurrence links: entry selection and occurrence context should remain independent.
4. Test a frequent form on first and later pages, including rapid page changes; context generation and metadata enrichment remain page-only, but existing chronological search latency still applies.

## POS-filtered occurrence regression fix — 10 November 2026

The local `craobh` search, expanded `craoibhe` / POS `n` group, reproduced 524 occurrences in native text order even with a correct chronological projection. The first native IDs were `1,1,2,8,8,15,15,15,16,21`. Their authoritative dates are not ascending: text 1 is 1900.0, text 2 is 2000.0, text 8 is NULL, and texts 15, 16 and 21 are 1950.0.

The browser and PHP correctly supplied `order=chronological`, `chronology`, `undated`, lemma, POS and text filters. In Elemental 1.3.1 the subsequent `$ordered-matches[@pos = $pos]` predicate converted persistent matches back into document order. Removing only the POS filter restored chronological results. This affected both dictionary occurrences and ordinary corpus searches with POS restrictions, not the lexical-entry grouping or metadata display.

The finalised 1.3.2 module uses the sequence-preserving `filter($ordered-matches, function($word) { $word/@pos = $pos })` instead. Matching, date projection, chronology batches, exact counts, pagination and page-only contexts otherwise remain unchanged. The dictionary JavaScript also now propagates an explicit native occurrence selection rather than overriding it with a fixed chronological value. `dictionary-order` still controls only lexical-entry grouping; it is not reused as the occurrence-order parameter. Metadata enrichment preserves the returned row sequence and does not sort pages.

Regression commands:

```sh
composer test
node tests/javascript/dictionary_occurrences.js
php tests/elemental/dictionary_occurrences.php
php tests/elemental/dictionary_summary.php
php tests/elemental/dictionary_pos_order.php
```

The new persistent-node fixture first reproduced the failure under the original predicate. It creates and removes only a uniquely named `/db/meanma_dictionary_pos_test_*` collection outside the corpus, with no custom index configuration or corpus/index changes. Existing in-memory fixtures alone did not expose this persistent-node ordering behavior. It covers fractions, equal dates, natural within-text order, NULLs, split parents, POS/text restrictions, complete pagination, exact/optional totals, native mode and repeated mode switches. The dependency-free Node harness executes the PHP-rendered dictionary JavaScript with isolated AJAX fixtures, covering lazy expansion, both occurrence modes, pagination, filters, hide/show, page-size resets, stale responses and metadata row-order preservation.

The tracked `elemental/meanma.xqm` is byte-exact to the validated, non-instrumented 1.3.2 candidate: SHA-256 `6c28b33c6055b022eb92b3b9ccc56d1003df136223330f078f2662a66be648f0`. Experimental matching timestamps/response fields have been removed, and no caching code is included. A checksum regression proves that reversing only the POS filter and version marker reproduces the accepted 1.3.1 source exactly. The earlier C3 review bundle contains 1.3.1 and must not be used for this fix.

Deployment remains owner-controlled: update the PHP application from Git, preserve the actual active module, install the tracked 1.3.2 source through eXide, verify RESTXQ registration and hashes, then verify dictionary/standard chronology, native mode and pagination. `CHRONOLOGICAL_SEARCH.md` contains the exact sequence and paired rollback procedure. PHP alone does not correct the Elemental POS-order defect. Preparing/committing this release does not replace or restart the active 1.3.1 module; all existing rollback copies are retained.

Validation passed: 87 PHPUnit unit tests (373 assertions), 12 integration tests (95 assertions), 167 security/HTTP checks, 40 JavaScript fixture checks, and 34 Elemental fixture checks (12 existing occurrence, eight summary, 14 new persistent-POS checks). The persistent fixture was observed failing before the fix and passing afterward, and its temporary collection was removed in both cases.

The active local RESTXQ resource remained accepted 1.3.1 with checksum `d16dd7e4ac8d2365909452ffaa225413593485c4d390ff9fdae8dbfd77a05a10`; it still reproduces the defect until approved deployment. The non-instrumented 1.3.2 candidate was evaluated in memory against the real indexed corpus, not stored or registered. Standard lemma/POS search retains 7,469 occurrences in both modes; the dictionary `craoibhe`/`craobh`/`n` request retains 524. Corrected chronological first-page text IDs are `195,187,189,189,159,162,167,168,168,181`, rather than native `1,1,2,8,8,15,15,15,16,21`. The first two dictionary pages have 20 unique occurrences in each mode, and native page one is byte-for-byte equivalent at the occurrence-ID level to the active-module baseline.
