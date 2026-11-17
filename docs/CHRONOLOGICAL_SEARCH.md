# Chronological corpus search

Dictionary View's optional earliest-attestation form ordering is documented separately in `DICTIONARY_ORDERING.md`. Its default remains Most frequent; the main corpus default remains chronological.

## Parent and child text release (Elemental 1.4.0)

A new child uses a canonical identifier such as `268-2` and stores its parent's exact ID in `partOf`. The child owns its title, dates, writer links, XML path and citation template. A blank internal date stays NULL. A metadata-only parent scopes search to its children. Numeric texts and existing numeric `partOf` relationships remain supported.

Elemental reports the exact source reference of each match. MySQL supplies the chronology from `text.date` including fractions, then natural identifier order breaks date ties. NULL dates go last. The approved `_192-*` aliases can use parent 192's date if they lack their own metadata. Creating a slip requires metadata for the occurrence's nearest XML text and its exact resource path. Create and verify metadata for a legacy alias before excerpting it, even when its XML sits inside the parent resource.

### Prepare the EC2 release

- Record the PHP revision, PHP extensions, selected MySQL schema/version and current Elemental version. Use the approved private EC2 and eXide connection. Local tests use disposable databases and corpus fixtures. Local record counts, paths, credentials and previously published frequency files are specific to the local environment.
- Confirm the intended PHP revision and candidate checksum with `shasum -a 256 elemental/meanma.xqm` or `sha256sum elemental/meanma.xqm`. The approved 1.4.0 checksum is `a521f54b15f3bd745f042f2ca0eee3de63b3d74fbf452b535719fd1dc4f51c04`.
- Inventory both the PHP-side XML and active Elemental resources. For every affected source reconcile the exact reference, MySQL metadata row and `partOf`, WIDs, PHP XML path, Elemental resource identity and revisions. Record the intended replacements or additions and their hashes. Review legacy alias metadata separately. Back up both copies of the corpus before applying changes.
- Rehearse on restored backups using the target definitions and a migration account that can inspect incoming and outgoing dependencies, including foreign keys in other schemas. Verify InnoDB for the migration tables and the slip, citation, translation, annotation and association tables. Verify the expected single-column primary keys on `text.id`, `text_writer.id`, and `slips.auto_id`. Allocate space for the copy ALTER, temporary sort files and backups.
- Identify the active Apache HTTPS virtual host with `apache2ctl -S`. Back up the site's managed configuration, including the current feature-flag setting. EC2 uses mod_php. Place `SetEnv MEANMA_EXACT_TEXT_SEARCH 1` in the active MEANMA virtual host or its managed site include, scoped to the application. Check the configuration with `apache2ctl configtest` before the approved graceful reload. Leave the flag disabled during migration and module activation.

### Deploy in order

1. Have the release operator close editor access through the site's maintenance control, pause background jobs and imports, freeze Elemental corpus writes, and confirm MySQL writer sessions have drained. Preserve access for the release account and bounded smoke tests. Verify the freeze with a disposable test request and inspect for long-running transactions. Take restorable backups of MySQL, PHP corpus XML and Elemental resources. Record one consistent cutoff, including the MySQL binlog file and position or GTID set, or an equivalent recovery checkpoint. Verify the backups by restoring them into isolation and checking definitions, row counts and sample values, corpus hashes, resource permissions and the previous module and frequency resource.
2. Verify the migration connection selects the intended MySQL schema. Run `php migrations/20261117_parent_child_text_identifiers.php` from the approved checkout. Retain the completion line. The migration verifies primary keys, dependencies, indexes and full-row digests even when already at target. MySQL commits ALTERs independently. The metadata-lock wait defaults to ten seconds. On any failure keep writes frozen, compare with the original backup and consult the reported schema state before retrying.
3. Deploy the matching PHP revision and run `composer install --no-dev --prefer-dist --optimize-autoloader` in the approved checkout. Apply the reviewed corpus transition while writes remain frozen. In eXide, replace the contents of the existing `/db/apps/meanma/modules/meanma.xqm` resource with the verified candidate and preserve its owner, group and mode. Save that same resource to register the RESTXQ routes. Download it again privately and compare the SHA-256, verify `GET /exist/restxq/version` reports 1.4.0, and make a bounded `/word` request to check registration and exact source references.
4. Enable the flag in the active Apache virtual host and perform the approved graceful reload after the configuration check. Verify through the actual HTTPS application with an authenticated, known child-only search whose sibling shares the same term. Check the exact child reference and exclusion of the sibling to confirm the web process sees the flag. Verify numeric search, metadata-only parent scope, approved legacy aliases, child navigation and highlighting, fractional dates, NULL-date ordering, and a POS-filtered page. Use test records to check paper and corpus edits, lock overrides, workspace boundaries, citation/translation/annotation rendering and deletions, and lemma editor access.
5. Check bounded frequency lists, pagination and filtered XLSX exports. If the corpus changed, use the separately approved [frequency candidate publication](../FREQUENCY-EXPORT-DEPLOYMENT.md#rebuild-and-publish-a-frequency-candidate) procedure. Record which frequency resource is active at reopening. Release the maintenance control, re-enable reviewed jobs and writer access, and confirm a permitted write and an expected denial from the application. Record the reopen time.

### Roll back the coordinated release

1. Freeze writes again and record the failure and last verified cutoff. Disable the exact search flag and restore the paired prior PHP revision and Elemental module at the same resource. Verify registration, permissions, checksums and version. Restore the matching PHP-side XML and Elemental corpus resources from the release inventory if the corpus transition ran.
2. Before restoring MySQL, back up the migrated database and capture all writes since the original recovery cutoff using the binlog interval or equivalent record. Restore the prior consistent backup and reconcile later writes against it in isolation. Preserve child rows and any writes the earlier schema cannot represent for forward recovery. Converting string IDs back to integers can truncate or conflate child identifiers.
3. Restore the prior frequency resource if it was published, then verify checksum, permissions and representative API results. Rerun the bounded search, navigation, slip, citation and authorization checks before reopening. Keep the prior environment and backup evidence paired with the release record.

## Historical 1.3.2 reference

The rest of this document records the earlier numeric-ID release.

## Components

- `models/searchchronology.php` reads one MySQL chronology projection per search using dated rows first (`text.date ASC, text.id ASC`), followed by NULL-dated rows (`text.id ASC`).
- `models/xsearch.php` sends `order=native` or `order=chronological` to Elemental. Chronological requests send ordered IDs in `chronology` and the authoritative NULL-date subset in `undated`.
- `elemental/meanma.xqm` traverses corpus documents in bounded 50-ID chronology batches, preserves native occurrence order inside each text, paginates the ordered match sequence, and adds context only to page matches.
- `elemental/meanma.xqm.native-1.2.0` is the byte-for-byte production rollback copy.

The chronological path does not globally sort or contextualise all word occurrences. It performs indexed searches in bounded document batches and stably orders raw matches only inside each batch. `include-total=true` still has to evaluate the complete matching sequence; `include-total=false` permits the engine to stop when the requested page has been produced if eXist's lazy evaluation does so for the deployed query plan.

## Data validation anomaly

The 2 November 2026 read-only reconciliation found:

- 835 unique Elemental corpus text references.
- 810 references map directly to a MySQL `text.id`.
- 25 references are `_192-*` split documents and map to parent MySQL text ID `192`, whose date is `1550.0`.
- Corpus references `_367` and `_375` have no MySQL `text` row. They are retained as undated references and merged into the NULL-date tail by numeric ID.
- 58 directly mapped searchable corpus texts have `text.date IS NULL`.
- 99 MySQL text rows have `text.date IS NULL`; all are retained at the end of the chronology projection.
- The NULL-date examples carry non-numeric ranges such as `Various`; no alternate authoritative numeric value exists in the inspected row.
- No non-NULL `text.date` value is zero.
- `text.date` is `decimal(5,1)`, so fractional values such as `1870.5` retain their numeric ordering.

The owner-confirmed policy places all NULL-dated texts after every numerically dated text and orders those NULL rows by `text.id ASC`. No replacement date is inferred, and no text is excluded. MEANMA defaults to chronological ordering; native ordering remains selectable.

## API contract

`GET` and `HEAD /word` accept:

- `order=native` (Elemental's direct API default): unchanged Elemental collection order.
- `order=chronological`: requires `chronology`, a comma-separated sequence of unique MySQL IDs such as `_20,_10,_30`, and accepts `undated`, the IDs whose MySQL `text.date` is NULL.

Elemental validates the projection and returns HTTP 400 when it is missing, malformed, or duplicated. Split corpus references such as `_192-11a` use parent database ID `_192`; their relative order remains the existing native corpus order. Corpus IDs with no MySQL row are merged into the undated tail by numeric ID so they are retained without inferring a date.

MEANMA supplies `order=chronological` and the MySQL projection when no order is selected. Direct Elemental requests retain native ordering when `order` is absent because Elemental cannot obtain the authoritative MySQL projection itself. An explicit native choice is carried through pagination and the return-to-search link; submitting a new search starts on page one.

The PHP client leaves chronology-list commas unescaped when constructing the internal Elemental URL. This keeps the complete projection below the local Jetty request-target limit while retaining normal encoding for parameter values.

## Deployment

The release covered by this earlier procedure is **1.3.2**, without experimental matching timers or caching. Its SHA-256 is `6c28b33c6055b022eb92b3b9ccc56d1003df136223330f078f2662a66be648f0`. Compared with the previously accepted 1.3.1 source (`d16dd7e4ac8d2365909452ffaa225413593485c4d390ff9fdae8dbfd77a05a10`), only the POS sequence-preservation correction and API version change. The dictionary occurrence template also carries the selected chronological/native order. See `DICTIONARY_ORDERING.md` for the reproduced defect and regression coverage.

The two byte-verified XQuery snapshots retain inherited whitespace. `.gitattributes` scopes the whitespace-check exception to those exact module paths, avoiding reformatting the accepted source or immutable legacy rollback; other release files retain normal whitespace checks.

The following steps are for the owner to execute after deployment approval. No deployment or restart is performed by preparing or committing this release. Use existing approved EC2 access, eXide credentials and configuration; do not expose eXist/eXide publicly or copy development secrets to EC2. Keep lexicographer testing closed until both application and module checks pass.

### 1. Update the PHP application from Git

On the target host, set `APP` to its actual checkout and `BACKUP` to a new private directory outside the web root. Stop for review if the checkout is dirty or the target's configuration/security prerequisites are not already in place. The new chronology code needs no schema migration, corpus XML update, index rebuild or JVM setting. Existing database, eXist and SMTP credentials, canonical HTTPS origin, secure cookies and private rate-limit storage remain unchanged.

```sh
set -eu
APP='/approved/absolute/path/to/meanma'
BACKUP='/approved/private/path/to/a/new/meanma-1.3.2-backup'
cd "$APP"
test -z "$(git status --porcelain)"
test ! -e "$BACKUP"
umask 077
mkdir -p "$BACKUP"
git rev-parse HEAD > "$BACKUP/php.before.commit"
git pull --ff-only origin main
git rev-parse HEAD
sha256sum elemental/meanma.xqm
printf '%s  %s\n' \
  '6c28b33c6055b022eb92b3b9ccc56d1003df136223330f078f2662a66be648f0' \
  elemental/meanma.xqm | sha256sum -c -
composer install --no-dev --prefer-dist --optimize-autoloader
```

Confirm the resulting Git revision is the owner-approved release commit, not an unreviewed later commit. Do not proceed after a checksum mismatch. PHP must have the existing `curl` and `pdo_mysql` extensions; retain the existing production error-logging policy (`display_errors=Off`). Tests on PHP 8.5 emit a pre-existing PDO local-infile deprecation; no authentication/security workaround is part of this release.

### 2. Preserve the actual active Elemental module

Before editing anything in eXide, use its database browser to open `/db/apps/meanma/modules/meanma.xqm`. Record its owner/group/mode and download the complete source into the private backup directory (or an equivalent private owner-controlled local directory), not into an eXist application collection. A second RESTXQ-annotated module stored under the application could register duplicate endpoints. Record the current `/exist/restxq/version` response as well.

For installations with the existing WebDAV interface enabled, the same byte-exact backup can be downloaded from the server shell:

```sh
BASE='http://localhost:8080/exist'
EXIST_USER='existing-approved-eXist-user'
curl --fail --silent --show-error --user "$EXIST_USER" \
  "$BASE/webdav/db/apps/meanma/modules/meanma.xqm" \
  > "$BACKUP/meanma.before.xqm"
curl --fail --silent --show-error --user "$EXIST_USER" \
  -H 'Accept: application/json' "$BASE/restxq/version" \
  > "$BACKUP/version.before.json"
test -s "$BACKUP/meanma.before.xqm"
(cd "$BACKUP" && sha256sum meanma.before.xqm > meanma.before.sha256)
```

`curl --user` prompts for the existing password; do not embed it in Git, command history or this document. Record the actual checksum even if the target is not running the expected accepted 1.3.1 version; stop for owner review of an unexpected module. Confirm the downloaded source opens and that both the previous PHP commit and module can be restored. Do not use the legacy 1.2.0 file as the routine rollback for this fix.

### 3. Install the tracked 1.3.2 source through eXide

Use the existing approved eXide access, normally through the owner's SSH tunnel. Obtain `elemental/meanma.xqm` from the just-verified Git checkout, rather than an earlier `/tmp` candidate or C3 bundle. If the browser runs on another machine, transfer that file through the owner's normal secure method and verify the same SHA-256 after transfer (`shasum -a 256` on macOS).

In eXide, replace the contents of the existing `/db/apps/meanma/modules/meanma.xqm` resource with that complete tracked file and save the **same resource**. Preserve its owner, group and permissions. Do not create another annotated copy, delete/recreate the application, upload corpus files or request reindexing. Resolve any compilation error before opening testing; if necessary restore the saved module and follow the paired rollback below.

### 4. Verify RESTXQ registration

Saving/re-storing the existing module re-registers RESTXQ locally without a restart. Verify the active response, not merely the source displayed in eXide:

```sh
BASE='http://localhost:8080/exist'
EXIST_USER='existing-approved-eXist-user'
curl --fail --silent --show-error --user "$EXIST_USER" \
  -H 'Accept: application/json' "$BASE/restxq/version" \
  > "$BACKUP/version.after.json"
grep -qx '"1.3.2"' "$BACKUP/version.after.json"
curl --fail --silent --show-error --user "$EXIST_USER" \
  "$BASE/webdav/db/apps/meanma/modules/meanma.xqm" \
  > "$BACKUP/meanma.after.xqm"
printf '%s  %s\n' \
  '6c28b33c6055b022eb92b3b9ccc56d1003df136223330f078f2662a66be648f0' \
  "$BACKUP/meanma.after.xqm" | sha256sum -c -
```

If WebDAV is unavailable, download the saved resource through eXide and perform the same hash check on that file. If `/version` remains old, `/word` is unavailable, permissions changed or compilation/registration fails, stop and request approval for the site's normal recovery procedure. Do not restart Elemental, PHP or Apache automatically. If OPcache serves stale PHP, request approval for the normal cache-refresh procedure rather than restarting it without approval.

### 5. Test dictionary and standard chronology

Sign in through the existing application using a normal lexicographer account. Search `craobh` in Dictionary View with occurrence `order=chronological` and Order forms set to Chronological. Expand `craoibhe` / POS `n`. The recorded corpus has 524 matches; its first ten chronological text IDs are `195,187,189,189,159,162,167,168,168,181`, not native `1,1,2,8,8,15,15,15,16,21`. Compare authoritative MySQL `text.date`, not displayed date labels. Dataset changes may alter those recorded IDs/counts and must be reconciled rather than hidden.

Repeat `craobh` with POS `n` in standard corpus view; the recorded corpus has 7,469 occurrences. Also verify the small `adhaill` / `adhall` / POS `n` example: its five occurrences include NULL-dated texts, which remain last. Confirm headword grouping, frequency options, permissions, total counts and normal page-only contexts are intact. These are acceptance checks, not high-frequency benchmarks. Do not use frequency-list endpoints for discovery.

### 6. Verify native ordering

Select native corpus order on the search form and repeat both views. Every lazy-loaded dictionary page must carry `order=native`; counts and grouping must remain unchanged. For the recorded `craoibhe` group, page one should retain the native IDs above. Switching the Order forms selector only changes group ordering, not the selected occurrence mode. Return to chronological mode and confirm the corrected sequence returns. MEANMA still defaults to chronological; Elemental's direct API default remains native for backward compatibility.

### 7. Verify pagination

Open pages one and two within the expanded group in both modes; check continuation and no repeated/missing boundary occurrences. Change page size, hide/show a group, and return from an occurrence. Counts and selected ordering must persist, and changing ordering/page size must reset to page one. Check PHP and Elemental logs for new errors before opening the test period to lexicographers. The existing isolated fixtures cover fractional dates, equal-date IDs, NULL-last boundaries and full result preservation without changing live dates.

## Rollback

Close the lexicographer test period while rolling back. Restore the saved actual module through eXide to the same resource and preserve permissions. Verify its downloaded bytes match `meanma.before.sha256` and `/version` matches `version.before.json`; routine rollback from this fix normally returns to accepted 1.3.1, not 1.2.0.

Restore the previous PHP release recorded before `git pull`, without rewriting Git history or overwriting unrelated local work:

```sh
cd "$APP"
test -z "$(git status --porcelain)"
PREVIOUS_COMMIT=$(cat "$BACKUP/php.before.commit")
git switch --detach "$PREVIOUS_COMMIT"
composer install --no-dev --prefer-dist --optimize-autoloader
(cd "$BACKUP" && sha256sum -c meanma.before.sha256)
```

If the checkout is no longer clean, stop for owner review instead of forcing the checkout or using `git reset --hard`. Verify the saved module hash, version, login, native search and pagination after restoring the paired release. Record the temporary detached deployment revision; returning to a later approved release can use a normal clean checkout, without force-pushing or rewriting history. If registration or rollback needs a restart, request owner approval. No schema, corpus XML or index rollback is required.

## Validation record

The candidate module compiled in memory on the local eXist engine with `util:compile-query` and the deployed `/db/apps/meanma/modules` dependency path. It was not stored or deployed.

The owner-confirmed NULL-last MySQL projection completed in approximately 2–6 ms across the recorded checks. The current production `order=native` endpoint produced these bounded local wall-clock baselines (10 results per page):

| Term class | Query | Page start | Exact total | Wall time | Total |
| --- | --- | ---: | --- | ---: | ---: |
| Rare | head-form `Aaobhnus` | 1 | no / yes | 0.514 s / 0.128 s | 1 |
| Rare | head-form `Aaobhnus` | 101 | no / yes | 0.009 s / 0.008 s | 1 |
| Moderate | word-form `amaideach` | 1 | no / yes | 1.173 s / 0.510 s | 875 |
| Moderate | word-form `amaideach` | 101 | no / yes | 1.011 s / 0.933 s | 875 |
| Very frequent | head-form `an` | 1 | no / yes | 15.863 s / 15.322 s | 3,036,916 |
| Very frequent | head-form `an` | 101 | no / yes | 16.811 s / 15.210 s | 3,036,916 |

The word-form `an` is removed by the live Lucene analyzer as a stopword, so the frequent benchmark uses the indexed head-form path. Timings include local HTTP and serialization and are single bounded observations, not statistical samples.

The non-deploying search-core comparison below exercises native and chronological document traversal against the local collection without storing a module. These historical measurements preceded local activation and the owner's browser acceptance.

### Non-deploying search-core comparison

These are single wall-clock observations from in-memory XQueries against the live collection. They exclude context generation, which remains page-only and identical after match selection.

| Term class | Start | Exact total | Native | Chronological | Result total |
| --- | ---: | --- | ---: | ---: | ---: |
| Rare head-form `Aaobhnus` | 1 | no / yes | 0.036 s / 0.018 s | 0.406 s / 0.271 s | 1 |
| Rare head-form `Aaobhnus` | 101 | no / yes | 0.017 s / 0.023 s | 0.261 s / 0.237 s | 1 |
| Moderate word-form `amaideach` | 1 | no / yes | 0.223 s / 0.022 s | 0.656 s / 0.408 s | 875 |
| Moderate word-form `amaideach` | 101 | no / yes | 0.028 s / 0.022 s | 0.351 s / 0.372 s | 875 |
| Frequent head-form `an` | 1 | no / yes | 16.050 s / 16.554 s | 38.453 s / 38.031 s | 3,036,916 |
| Frequent head-form `an` | 101 | no / yes | 15.720 s / 15.681 s | 35.202 s / 31.514 s | 3,036,916 |

The initial per-document chronology traversal took 6–12 seconds even for rare and moderate terms. Batching 50 IDs reduced those cases to less than 0.7 seconds while preserving exact totals. A 100-ID experiment changed the first frequent result because of an eXist sequence-optimization boundary, so 50 remains the validated batch size. In these earlier isolated measurements, very frequent head-form searches took approximately 2.0–2.4 times longer than native; the owner's later browser observations are recorded above.

## Local activation record — 3 November 2026

- Before activation, `/exist/restxq/version` returned `1.2.0` and the deployed WebDAV module checksum matched the rollback checksum `97b19fdd52e2fbad69d771c16fb30961bb297a7354d3afb1f948ed6679c5c9e1`.
- The reviewed candidate was stored at `/db/apps/meanma/modules/meanma.xqm`. Re-storing the resource automatically re-registered RESTXQ; no server restart was required.
- The active module checksum is `edcab797308df554aa074051d802e2d552947992188ec277c68acad10d9d063d`, permissions remain `rwxr-xr-x`, and `/exist/restxq/version` returns `1.3.0`.
- Native `amaideach` verification remains unchanged: 875 total results, first `_2_d1204`, last on page one `_39_d30919`.
- Chronological `adhall` verification returns six dated matches (`1800.0`, then `1950.0`) followed by four NULL-dated matches; total remains 10.
- The complete encoded projection initially exceeded Jetty's request-target limit. The internal PHP client now leaves list commas unescaped, reducing the URL below the limit without changing parameter values.
- Subsequent browser testing was accepted by the owner, including pagination and switching modes.
