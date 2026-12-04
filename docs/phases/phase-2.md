# Phase 2: Import (Day 2)

Goal: a `tender_import` module that fetches recent BOAMP IT notices from the
official open-data API, keeps only whitelisted fields, and creates or updates
Tender nodes through the Queue API. Re-runs never duplicate; a bad notice is
flagged and never stops the run. No AI calls yet.

Spec references: docs/spec.md sections 5 (FR-01 to FR-04), 6 (LEG-01, LEG-02,
LEG-03, LEG-06) and 10 (R-03, R-04).

**Status: approved by the client on 2026-12-01, with the recommended
answers to D-02, D-03 and D-04.**

## Findings from the live API (checked 2026-12-01)

Source: `https://boamp-datadila.opendatasoft.com/api/explore/v2.1/catalog/datasets/boamp/records`
(Opendatasoft, 1.7 M records, no API key, at most 100 records per request).

1. **There is no CPV field at the top level.** CPV codes only exist inside
   `donnees`, a JSON string holding the full notice. The API cannot filter on
   them reliably: a `like` filter on `donnees` returned 557 notices, of which
   94 out of 100 sampled had no CPV 72 at all.
2. **Four notice formats**, by the root key of `donnees` (CPV share measured
   on the 780 IT candidates below):
   | Family | `donnees` root | All notices, 90 days | CPV present | CPV path |
   | --- | --- | --- | --- | --- |
   | JOUE (EU threshold) | `EFORMS` (UBL eForms) | 17 639 | always | `cbc:ItemClassificationCode[@listName=cpv]` |
   | FNS (national) | `FNSimple` | 10 300 | 199 / 202 | `natureMarche/codeCPV`, `lots/lot/codeCPV` |
   | MAPA (small contracts) | `MAPA` | 1 914 | 3 / 43 | `description/CPV` |
   | other | `DIVERS` | rare | 2 / 2 | `description/CPV` |
3. **BOAMP's own descriptor** (`descripteur_code`) is a clean, filterable
   field. Code 163 "Informatique (prestations de services)" and 186
   "Logiciel" together return **780 notices** over the last 90 days, across
   all formats. The D-02 rule keeps **536** of them (492 with a CPV 72 code,
   44 without any CPV, mostly MAPA) and drops 244 (mostly CPV 48, software
   packages, and 50, IT maintenance). No notice had invalid JSON.
4. **Personal data is present in `donnees`**: `correspondantPRM/nom`,
   `PersonnePhysique/nom`, `coord` (MAPA), contact blocks under
   `efac:Organizations` (eForms), and the top-level `titulaire` (award
   winner, which can be a sole trader, so a person).
5. Most whitelisted fields are top-level and need no parsing: `idweb`,
   `objet`, `nomacheteur`, `code_departement`, `dateparution`,
   `datelimitereponse`, `nature_libelle`, `etat`, `url_avis`. Only CPV,
   description and estimated value come from `donnees`.
6. Rectifications (`etat = RECTIFICATIF`, ~9 %) are separate notices with
   their own `idweb`, linked to the original through `annonce_lie`. Award
   results ("Résultat de marché") are ~30 % of matches.
7. **Free text holds contact details too**: across the 780 candidates, 19
   titles or descriptions contain an email address and 15 a phone number.
   They are scrubbed at import (task 1). A person's name inside free text
   cannot be detected reliably; this residual risk is accepted and recorded
   (R-04).

## Decisions needed from the client

| ID | Question | Recommended |
| --- | --- | --- |
| D-02 | FR-01 says "CPV 72 only", but MAPA notices rarely carry a CPV and the API cannot filter on CPV. Which selection rule? | Fetch descriptors 163 and 186, then **keep** a notice if any of its CPV codes starts with 72, **or** if it has no CPV at all; **drop** it if it has CPV codes and none is 72. Strict CPV 72 would drop almost every MAPA notice. Recorded as a change request to FR-01. |
| D-03 | Rectifications: separate tender, or update the original? | Separate tender with notice type "Rectificatif" (simple, idempotent). Linking to the original can come later. |
| D-04 | Award results ("Résultat de marché"): import or skip? | Import, with notice type "Avis d'attribution", but **never** store `titulaire`. Useful market data, and no personal field. |

## Tasks

### 1. Module `tender_import`
Path `drupal/web/modules/custom/tender_import`, depends on `tender_core`.

- `BoampClient` (core `http_client`): paged requests of 100, polite delay
  between pages (default 500 ms), timeout, generic User-Agent
  (`TenderPilot/1.0`), no personal identifier sent. Server-side filter:
  `dateparution >= today - N days` and the descriptor codes. Stops at a
  configurable maximum (default 1 000).
- `NoticeNormalizer`: turns one API record into a `NormalizedNotice`
  value object, with one strategy per format (`EFORMS`, `FNSimple`, `MAPA`,
  `DIVERS`). Throws `UnparseableNoticeException` (reason only, never the raw
  content). Emails and phone numbers in the title and description are
  replaced by `[coordonnée supprimée]`.
- `NormalizedNotice`: readonly properties for **exactly** the FR-03 whitelist
  plus notice type. There is no property for anything else, so personal data
  has nowhere to go.
- `SelectionRule`: applies D-02.
- `TenderWriter`: upsert by `field_notice_id`; terms created on the fly by
  code (`field_cpv_code`, `field_department_code`) or by name (notice type);
  `field_content_hash` = SHA-256 of the normalized fields; when the hash
  changes, `field_ai_status` goes back to `pending`; when it does not, the
  node is not saved at all.
- Field names only through `TenderFields` constants.

### 2. Queue, Drush and cron (FR-02)
- **Normalize before enqueuing.** Queue items hold `NormalizedNotice` data
  only, never the raw record: the `queue` table is a table too (LEG-02).
- QueueWorker `tender_import_notice` (cron time 60 s). A failing item is
  retried up to 3 times, then recorded as an import issue and dropped.
- Drush `tender:import` with `--days=90`, `--limit`, `--dry-run` (fetch and
  normalize, report counts, write nothing) and `--process` (run the queue
  immediately). Prints fetched / kept / dropped / unparseable / created /
  updated / unchanged.
- Cron: enqueue at most once a day (last run in State), switchable in config.
- Config `tender_import.settings` (with schema): API URL, descriptor codes,
  days, page size, max notices, delay, cron on/off.

### 3. Flagging bad notices (FR-04)
- Table `tender_import_issue` (`hook_schema`): notice ID, reason code
  (`invalid_json`, `unknown_format`, `missing_required`, `write_failed`),
  first seen, last seen, count. No raw notice content, no free text from it.
- Logger channel `tender_import`: notice ID and reason code only.

### 4. Fixtures (`tender_import/tests/fixtures`)
Real records from the API (Licence Ouverte), **sanitized before commit**:
every personal value replaced by an obvious placeholder (`Jeanne Exemple`,
`contact@example.invalid`, `+33 1 00 00 00 00`). One file each: eForms with
CPV 72, eForms with CPV 48 only (dropped by D-02), eForms rectification,
eForms award result, FNSimple, MAPA, invalid `donnees` JSON, missing `idweb`.

### 5. Tests
- Unit `NoticeNormalizerTest`: every fixture gives the expected fields or the
  expected exception reason.
- Unit `SelectionRuleTest`: CPV 72 main, 72 only in a lot, no CPV, CPV 48.
- Kernel `TenderWriterTest`: creates; re-run creates no duplicate; unchanged
  notice is not re-saved; changed notice updates and resets AI status.
- Kernel `ImportNoPersonalDataTest` (LEG-02): imports all fixtures through
  the queue, then searches every table (node fields, queue, watchdog, issue
  table, key_value) for the placeholder strings: none may appear.
- Kernel `QueueRetryTest`: a failing write is retried, then flagged.
- No test calls the live API (fixtures and a mocked HTTP client only).

### 6. Live run and docs
- `ddev drush tender:import --days=90 --process`: at least 200 tenders; a
  second run reports 0 created. Then a database search for `@`-addresses and
  phone patterns in tender tables finds nothing.
- README: data source attribution "BOAMP, DILA, Licence Ouverte / Etalab 2.0"
  (LEG-01) and how DILA update requests are handled (LEG-03).
- docs/architecture.md overview table: `tender_import` in place.
- docs/spec.md: D-02 to D-04 in the decision log, change request for FR-01.

Out of scope: AI enrichment (Phase 3), search and listing pages (Phase 5),
removing tenders withdrawn from BOAMP.

## Gate 2 acceptance

Approved by the client on 2026-12-04. Evidence from the live site on `main`
the same day:

- [x] `tender:import` creates at least 200 tenders from the live API (564
      tenders; the latest run fetched 787 notices and kept 541)
- [x] A second run creates no duplicate (0 created, 0 updated, 541
      unchanged; no `field_notice_id` appears twice)
- [x] Unparseable notices are flagged in `tender_import_issue`, run continues
      (kernel tests; the live data had no unparseable notice, so the table
      is empty)
- [x] No contact name, email or phone in any field or table (LEG-02 test and
      live database search: 0 emails and 0 phone numbers in every revision of
      titles, descriptions and buyers, taxonomy terms and import logs; import
      queue empty)
- [x] Fixtures contain no real personal data (only the synthetic
      `contact@example.invalid`, used to test scrubbing)
- [x] `make lint`, `make test`, `make config-check` pass; CI green on the PR
      (PR #5 and `main`)
