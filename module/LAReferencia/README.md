# LA Referencia · Solr record driver

The module supplies the presentation data for the LA Referencia catalog. The [companion theme repository](https://github.com/LA-Referencia-IOI/vufind-themes) owns presentation, translations and display policy. Review its docs/enrichments guide when coordinating a release.



The change is confined to `module/LAReferencia/src/LAReferencia/RecordDriver/LAReferenciaSolrDefault.php`. The base module already maps the Solr default driver to this class in `module/LAReferencia/config/module.config.php`. Keep that mapping when integrating another branch.

| Entry point | Responsibility |
|---|---|
| `getLrBibliography()` | Collect and deduplicate bibliographic values, authors, identifiers, links, subjects and all usable description paragraphs. Common deposit and committee prefixes are skipped heuristically. |
| `getLrEnrichments($publishField)` | Separate the independent area and field predictions from license and jurisdiction values. Only expose the field when enabled. |
| `lrThresholds($medium, $high)` | Validate the two cutoffs as a pair and supply defaults when invalid. |
| `lrLevel($score, $thresholds)` | Return high, medium, low or no indicator. Zero is a valid score. |

Check that the web process loads LAReferencia via `VUFIND_LOCAL_MODULES`. Preserve the other modules in that environment. The base application's composer.json includes composer.local.json through the Composer merge plugin. Confirm the LAReferencia PSR-4 mapping covers both module/LAReferencia/src/LAReferencia and module/LAReferencia. Run the existing locked dependency build with the repository's approved plugins. If dependencies are already installed, regenerate the autoloader as part of the build and check class resolution from the application root.

```sh
composer dump-autoload
php -r 'require "vendor/autoload.php"; exit(method_exists(\LAReferencia\RecordDriver\LAReferenciaSolrDefault::class, "getLrBibliography") ? 0 : 1);'
```

The autoload check alone cannot confirm the active driver. Verify the rendered record and search markup as well. A missing driver can silently select the legacy layout.


## Using the driver

```php
$bib = $driver->getLrBibliography();
$predictions = $driver->getLrEnrichments(true);
$limits = $driver::lrThresholds(0.30, 0.60);
$area = $predictions['area'] ?? null;
$level = $driver::lrLevel($area['scores']['prob'] ?? null, $limits);
```

The bibliography returns authors, format, year, language, institution, repository, country, access, status, keywords, links, ids and summary. The driver preserves source names and deduplicates values. The summary strips markup and ignores common repository notes. This heuristic does not guarantee that all nonacademic text is excluded. Treat values as untrusted data and escape them in the rendering context. HTTP and HTTPS links are validated before inclusion. These read-only helpers do not write to Solr.

The default call to getLrEnrichments omits the discipline. Pass true when the profile enables it. Both area and field entries have a code and a scores map with optional prob and adv keys. Each prediction is read independently. For example, an area of 3 with score 0.6784 and a field of 1.6 with score 0.4305 produce high and medium indicators respectively. Preserve both even though the field belongs to area 1. The license_l1, license_l2, jurisdiction and copyright keys hold independent lists when present.

The optional `ods` entry in `getLrEnrichments()` maps each indexed goal code to its score or null. Pair by code regardless of array order. A missing, invalid or conflicting score leaves the label visible without a percentage. The record displays model scores independently of FORD confidence bands.

### Sustainable Development Goals (SDGs)

The RC7 `vufind5lr` crosswalk emits a facet field and a display field for the `dc.subject.prd_ods` qualifier. This example deliberately reverses the order of the stored pairs.

```json
{
  "prd_ods_str_mv": ["ODS-04", "ODS-16"],
  "prd_ods_prob_str_mv": ["ODS-16|0.38051600533909163", "ODS-04|0.8114897922369497"]
}
```

The driver returns `ods['ODS-04']` with score 0.8114897922369497 and `ods['ODS-16']` with score 0.38051600533909163. It ignores orphan pairs, out-of-range scores and unknown codes. Valid scores include zero and one. A document without valid codes has no `ods` entry. Legacy documents with codes alone still support filtering and labels.

Use the existing stored, indexed, multi-valued string definition for both fields. Include both in any record field allowlist. Filter on the code field only. Score strings support display, not numeric range queries. Set the publication cutoff per occurrence in ImportEnrichments. Changing it requires validation and reindexing. A theme or translation change alone requires no reindexing.

Run `php module/LAReferencia/tests/record-data.php` on the application checkout. Then run the companion theme's isolated rendering test and verify the assembled portal in staging.

## Data contract


The portal reads Solr documents. It does not open enrichment SQLite files. Check the target core and a known record before changing indexing. The reference pipeline uses the vufind5lr profile and the biblio core.

| Solr fields | Required behavior for the feature |
|---|---|
| `prd_ods_str_mv` | Multi-valued SDG codes from `ODS-01` to `ODS-17`. Use these codes for filters and translate them with LREnrich. |
| `prd_ods_prob_str_mv` | Stored strings such as `ODS-04&#124;0.81149`. Each string pairs one code with its own model score. |
| `prd_ford_area_str_mv`, `prd_ford_field_str_mv` | Stored FORD codes. Index for filtering and faceting. The driver uses the first code of each prediction. Never substitute the derived enr_ford_area_str_mv. |
| `prd_ford_area_prob_f`, `prd_ford_field_prob_f` | Stored single numeric scores in [0,1]. Each controls its own displayed indicator. |
| `prd_ford_area_adv_f`, `prd_ford_field_adv_f` | Single numeric margins retained for technical use. The UI does not use them to classify confidence. |
| `enr_license_l1_str_mv`, `enr_license_l2_str_mv`, `enr_jurisdiction_str_mv`, `enr_copyright_str_mv` | Multi-valued strings. L1 drives filtering, L2 supplies more detail. Avoid pairing lists by array position. |
| `publishDate`, `topic_facet`, `instname_str`, `reponame_str`, `author_facet` | Indexed facet sources. Check population as well as schema definitions. Keep model predictions separate from source topics. |

No schema change or reindex is needed when these values are already available. If absent, coordinate with the indexing team before enabling unsupported facets. The patches do not change Solr, XSLT, database schema or harvester profiles.

**Scoring.** Compare unrounded scores. Low is below 0.30, medium includes both 0.30 and 0.60, high is strictly above 0.60. Require 0 < medium_min < high_above < 1. Invalid cutoffs revert together to the defaults. Missing or invalid scores leave the code visible without a badge. Model scores are not calibrated accuracy probabilities. No threshold removes documents. Review the localized methodology when replacing FORD-2026-11.


## Testing and rollout

Run the following from the application root with PHP CLI. The standalone script supplies an in-memory parent class and needs neither Solr nor installed dependencies. It covers the data contract and thresholds. Run the companion rendering checks with both repositories before releasing. The test double does not exercise module registration, so also check a real Solr record in staging.

```sh
php module/LAReferencia/tests/record-data.php
```

Integrate this driver first. Existing templates can continue using their current methods. Pin the reviewed application and theme revisions together in the Buscador build. Check the fallback for records without predictions and the original sidebar. If rolling back, restore the previous theme and effective configuration before removing the new driver helpers.

## Multiple descriptions

Deploy the updated harvester crosswalk in `config/mdfcrosswalks/xoai2vufind5.xsl` and reindex existing records from XOAI to recover descriptions previously omitted. The LR profile inherits this change. Solr still stores one `description` string. The crosswalk removes empty and duplicate values, provenance and common deposit notes, then joins descriptions longest first with one blank line between them. Length does not imply language preference.

The driver preserves paragraph order and falls back to `summary` only if no usable description remains. The theme preserves line breaks in the record, Description tab and bibliographic results. To verify, expand a bilingual abstract with a longer second source value and check that it appears first, followed by a blank line and the shorter text.

The RC7 vufind5lr crosswalk routes RE_ values to separate rights_statement and rights_statement_l2 fields. The driver exposes both independently of copyright and licenses. After reindexing, NO_LICENSE in enr_license_l1_str_mv means that the index found no L1 license, including records awaiting evaluation. Exclude that marker from license coverage counts. Refresh the LREnrich language cache after installing the updated files.
