# Frequency-list Excel export deployment

Frequency-list exports are included in the normal application deployment. No
frontend build or committed `vendor/` directory is required.

```sh
git pull
composer install --no-dev --prefer-dist --optimize-autoloader
```

The tracked application bootstrap loads `vendor/autoload.php` before the deployment-specific configuration. Do not move
Composer bootstrapping into `includes/include.php`: that file is
deployment-specific and excluded from Git, so doing so makes local and server
behavior diverge. After deployment, confirm that `vendor/autoload.php` and the
installed packages are readable by the web-server user.

PhpSpreadsheet 5.10 supports the server's PHP 8.3 runtime and local PHP 8.4.
The existing `gd`, `zip`, `xml`, and `mbstring` extensions must remain enabled.

Exports use the configured eXist frequency API and fetch 500 records per
request. The workbook package and metadata are created with PhpSpreadsheet;
the data worksheet is streamed through temporary files so that the complete
word-form list is not retained as spreadsheet objects in PHP memory.

By default, temporary files use PHP's system temporary directory. Production
may set `MEANMA_EXPORT_TMP_DIR` to an absolute, writable directory outside the
web root. The web-server user must be able to create and remove files there,
and the filesystem must have enough free space for the uncompressed worksheet
during generation. Temporary worksheet and download files are removed after
success and failure.

One worksheet can contain at most 1,048,576 rows. Allowing for the header, the
export rejects more than 1,048,575 matching results with a clear error rather
than truncating data. The current corpus estimates (40,134 lemmas and 402,106
word forms) are within this limit.

After deployment, manually verify that an authenticated user can export both
frequency types with no filters and with minimum, maximum, POS, and order
filters. Open each file in Excel or LibreOffice and confirm the filename,
Gaelic text, numeric frequencies, complete row count, and Export details sheet.
Also confirm that an anonymous export request redirects to sign-in.


## Rebuild and publish a frequency candidate

The deployed frequency resource lives in Elemental at `/db/apps/meanma/data/frequencies.xml`.
The locally published index is separate from the tracked September XML snapshot.
Use the [coordinated deployment runbook](docs/CHRONOLOGICAL_SEARCH.md) for schema and module changes.

1. Stabilize the target corpus and capture its inventory. Run `php build-frequencies.php --output /private/candidate-dir/frequencies.xml` with a private mode-`0700` output directory outside the checkout. Use the intended Elemental origin and configured credentials. The builder reads each source resource once and assigns each word token to its nearest text. Nested parent and child references contribute each token once.
2. Retain the candidate, SHA-256 and matching manifest. The manifest records text references, resource identities and revisions, checksums, token counts and POS totals. Reconcile candidate totals and the full manifest against the source inventory. The local 17 November release had 836 references, 813 XML resources, 33,819,485 word tokens, 43,153 lemmas and 402,335 word forms. Derive the target's expected totals from its own corpus. If the source changes, rebuild and verify a new private candidate.
3. Test on disposable Elemental with the existing API. Compare bounded lemma and word-form filters, sorting, page boundaries, empty results and authenticated XLSX files. Keep the candidate and manifest with the release evidence.
4. For approved publication, verify corpus revisions again. Archive the active XML and record its checksum, path, document identity, permissions and timestamp. Replace the frequency resource, then verify the read-back, generations and totals, representative API pages and exports. Elemental may reserialize XML. If so, compare the exact rehearsed serialization and verify that the transformation preserves all candidate content.
5. If verification fails, restore the archived resource and verify its checksum, permissions, generation, totals and bounded API results. Reconcile any changes to the corpus with the paired deployment rollback.

The browser displays progress and keeps one export in flight. If a broad export reaches the
web request's time budget, it returns HTTP 504 and asks the user to narrow the filters.
The Excel row limit still applies. Unfiltered exports may show a blank POS column when
the frequency API supplies no POS breakdown.
