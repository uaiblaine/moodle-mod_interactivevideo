# mod_interactivevideo against the plugins directory guidelines, 2026-11-20

Checked at 29cc8b9 against `moodle-dev/docs/marketplace-submission-guidelines.md`.
`tests/marketplace_readiness_test.php` passes on m503 (9 tests, 21,040 assertions). This file covers what that test
cannot read. It is a read-only audit; nothing was changed for it.

**Context.** This plugin shares the component `mod_interactivevideo` with the upstream plugin, which the directory
already publishes. The fork cannot be submitted as a plugin of its own under that name. The guidelines matter
in three cases:

- a contribution to upstream;
- a submission under a new component;
- a reviewer reading code the fork shares with upstream.

## Verdicts

| Guideline | Verdict | Evidence | Smallest fix |
|---|---|---|---|
| Descriptions and README | holds | `README.md` names every table of `db/install.xml` and every capability of `db/access.php`, with an external-services table and "Data stored" (`README.md:103-131`, `:143`) | none |
| Supported versions | holds | `version.php`: `supported = [503, 503]`, `requires = 2026100501` | none |
| Licence files | holds | `LICENSE` and `COPYING.txt` ship (held by the test) | none |
| `thirdpartylibs.xml` | partly | Several entries have an empty or `?` `licenseversion`. The non-lazy `amd/src/libraries/*.js` and `amd/src/player/{dash,hls}.js` are not declared (they carry the core header, so they look like wrappers). `peertube.js` is AGPL-3, the only licence a reviewer may question | Fill in the licence versions, confirm the wrappers carry no vendored code, and justify or replace the AGPL file |
| Installation and dependencies | holds | ffprobe and its path setting are in the README (`README.md:64-79`); `version.php` declares no plugin dependency | none |
| Settings storage | holds | Every setting is named `mod_interactivevideo/...` | none |
| English-only package | holds | `.gitattributes` export-ignores `lang/pt_br` and `lang/km`; `git archive` lists neither | none |
| Hard-coded English | fails (minor) | aria-label and title literals in `templates/card.mustache:59,98,101,118`, `cardonly.mustache:65,68,89,92`, `playermodal.mustache:56`, `editor/addcontenttype.mustache:32`, `backgroundloading.mustache:33`; `alert('The video is not available')` in `amd/src/player/peertube.js:171`; `json_encode(['error' => 'Completion record not found'])` in `locallib.php:4149,4193,4208,4262` | `{{#str}}` / `get_string()` with keys in `lang/en` |
| Sentence case in `lang/en` | partly | `lang/en/interactivevideo.php:129` "Task Completion %", `:608-609` "Interactive Video Content Type(s)" | Lowercase them |
| Privacy API | holds, one gap | Every user-linked table and field is declared, and core_message, core_grades, the VdoCipher and licence-server external locations are covered. Embedly, jsDelivr and the oEmbed fetches are disclosed only in the README (`README.md:125`) | Optional: `add_external_location_link` for them |
| Outbound HTTP | holds | All through `\curl` (`lib.php:2106`, `ajax.php:780`, `classes/local/remote_fetcher.php:285`, `classes/local/registration_client.php:279`) | none |
| Backup and restore | holds | `backup/moodle2/` covers the activity, its items, completion and log (userinfo-gated), the files, and the course settings and defaults. The probe, acknowledgement and upload-session tables are left out by design | Optional: say so in the README |
| Package contents | holds | `git archive HEAD` carries no `docs/`, `CLAUDE.md`, mutation specs, `lang/pt_br` or `lang/km`, and so no `docs/security` | none |
| Native user fields | **fails** | The progress report's `reportfields` setting (`settings.php:319-325`, `classes/report_helper.php:316-323`, default `email`) shows phones, department, city, country and profile fields to anyone with `viewreport`. It does not go through `core_user\fields::get_identity_fields($context)`, `hiddenuserfields` or a profile field's `is_visible()`. The README documents this as deliberate. The video report is correct (`video_report.php:130`, `report_page.php:894`) | Intersect the columns with the identity fields and apply `moodle/course:viewhiddenuserfields` and `is_visible()`, with a test in both directions (`local_groupdist/tests/local/profilefields_test.php`) |
| Paid upsell (approval blocker) | **owner's decision** | Upstream's model, kept by the fork. Licence activation of the paid `local_iv*` types posts the site, the component and the buyer's e-mail to `license.tmakara.com` (`classes/local/contenttype_activation.php`, `registration_client.php`, `locallib.php:26-29`, nightly `refresh_licensing`). Unactivated paid types are blocked (`locallib.php:2628-2804`). `plugins.json` lists about 15 `"type": "paid"` entries with shop links (`templates/editor/addcontenttype.mustache:66`, `admin/enablecontenttypes_modal.mustache:46`). The five content types bundled in `plugins/` are free | Upstream ships the same and is published, so the directory accepted it there. A submission of the fork under its own name would have to remove it or get the directory's written approval |
| Moodle App | reported | `db/mobile.php` and `classes/output/mobile.php` exist | none |

## Ranked by how likely a reviewer is to block

1. **Report identity fields** ignore core's visibility rules. This is the finding `local_groupdist` #40 failed on.
2. **Paid activation and licence server.** This is upstream's; it needs your decision before any submission.
3. **`thirdpartylibs.xml`** is incomplete.
4. **Hard-coded English** in templates, one JS `alert` and the `locallib.php` error JSON.
5. **Title case** in three `lang/en` strings.
6. **Optional privacy links** for Embedly, jsDelivr and the oEmbed fetches.

## Not verified here

- Backup and restore were not run; this audit only compared declarations.
- The `pix/` provenance and trademark use were not checked.
- The GitHub issue tracker was not checked.
- The subplugins' own lang, privacy and backup files were not checked.
- The security guideline belongs to `security-diff-read` and MDL Shield.
