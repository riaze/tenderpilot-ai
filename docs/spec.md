# TenderPilot AI: v1 specification (1 week)

Version 0.1 · 2026-11-30 · Client: Riaze

> v1 scope. The long-term vision (RAG assistant, AI agent, matching, sandbox) lives in [roadmap-tenderpilot.md](roadmap-tenderpilot.md) and starts only after v1 ships.

## 1. Document control and approval

This spec is the single source of truth: no phase starts until the previous gate is approved by the client (section 9).

| Item | Value |
| --- | --- |
| Version | 0.1 (draft) |
| Status | Awaiting client approval |
| Client / approver | Riaze |
| Project manager | Claude (spec, planning, acceptance checks) |
| Delivery | Riaze, with Claude Code in the existing project |
| Repository | Existing Claude Code project, reused. No new repo. |

**Rules**

- Each phase has entry criteria, deliverables and acceptance tests. The client ticks the gate in section 9 to approve it.
- Any change to scope, budget or data sources goes into the change log (section 11) before work continues.
- Rejected gate = rework on the same phase. The next phase does not start.

## 2. Context and objectives

The project is a one-week Drupal showcase that imports French public IT tenders, enriches them with Claude, and shows French recruiters current Drupal and AI skills after a year without Drupal work.

**Audience:** French recruiters, ESN and public-sector hiring managers. France only.

**Objectives**

1. Prove modern Drupal skills (10.3+ or 11): custom module, Queue API, Search API, config management, CI.
2. Prove production-grade AI integration: structured output, validation, caching, cost cap, guardrails.
3. Be legal by design: open data under Licence Ouverte, no personal data, visible RGPD and attribution pages.
4. Be useful: the tool helps find public-sector web and Drupal missions (CPV 72 notices).

**Success criteria**

| Criterion | Target |
| --- | --- |
| Imported notices | At least 200 CPV 72 notices from the last 90 days |
| AI output quality | At least 95% of enriched notices pass JSON schema validation |
| Claude API spend | 5 EUR maximum, hard cap set in the Anthropic Console |
| Personal data stored | None (verified by field review at gate 2) |
| Delivery | Public demo, EN and FR README, CI green, 2-minute demo video |

## 3. Scope

Version 1 is a pure Drupal application: data in, AI enrichment, search and browse out. Everything else is deferred but must not be blocked by the design.

| In scope (v1) | Out of scope (v1) | Future (design must allow it) |
| --- | --- | --- |
| BOAMP import, CPV 72 filter, 90-day window | Headless or React front end | RAG: semantic search and Q&A over tenders with citations |
| Tender content type, taxonomies | User accounts and billing | AI Agents (task automation inside Drupal) |
| Claude enrichment: FR summary, structured fields, fit score | Email alerts | Email or RSS alerts |
| Search API with facets, listing and detail pages | Other sources (TED, DECP, Sirene) | Additional open data sources |
| Legal pages (RGPD, sources, AI notice) | Mobile app | Multilingual UI (FR first, EN later) |
| Tests, CI, EN and FR README, demo | Scraping any non-open site | Provider swap (Mistral, local model) |

## 4. Constraints

The hard limits are one week of work, no spend beyond existing subscriptions plus a capped Claude API credit, and pure Drupal.

| ID | Constraint |
| --- | --- |
| C-01 | Duration: 7 working days, one phase at a time, each gated |
| C-02 | Budget: existing cloud subscription only. Claude API limited to 5 EUR with a hard cap in the Console |
| C-03 | Claude subscription tokens (OAuth) are not used in the app. Official Anthropic Provider module with an API key only |
| C-04 | Pure Drupal: no framework outside Drupal, no headless front end in v1 |
| C-05 | Reuse the existing Claude Code project and its setup. No new repository. Unwanted code is deleted |
| C-06 | Drupal 11, PHP 8.3, DDEV for local work |
| C-07 | Data: open, French public sources only, reuse under their licence, no scraping |
| C-08 | Language: UI in French, code and docs in English, README in EN and FR |
| C-09 | Developer works from documentation. Python is secondary and not required |

## 5. Functional requirements

Sixteen requirements, each testable. Priority: M = must, S = should, C = could. Phase numbers refer to section 9.

| ID | Requirement | Pri | Acceptance criterion | Phase |
| --- | --- | --- | --- | --- |
| FR-01 | Import BOAMP notices from the official open-data API, CPV 72 only, last 90 days | M | Command imports at least 200 notices; second run creates no duplicates | 2 |
| FR-02 | Import runs through the Queue API, triggered by Drush and cron | M | Failed items are retried and logged; one bad notice never stops the run | 2 |
| FR-03 | Store only whitelisted fields: notice ID, title, buyer organisation, CPV, department, publication date, deadline, estimated value, source URL, description | M | No contact name, email or phone exists in any field or table | 1, 2 |
| FR-04 | Normalise string-encoded JSON and eForms variants; unparseable notices are flagged, not fatal | M | Test fixtures for old and eForms notices pass | 2 |
| FR-05 | Tender content type with taxonomies for CPV, department and notice type | M | Config exports cleanly and re-imports on a fresh install | 1 |
| FR-06 | Claude enrichment: French summary (80 words max), technologies mentioned, budget and deadline extracted, Drupal relevance flag | M | Sample of 20 notices reviewed by the client and accepted | 3 |
| FR-07 | AI output is JSON validated against a schema; one retry, then status failed | M | At least 95% valid on the enriched set | 3 |
| FR-08 | Fit score 0 to 100 against a configurable profile (keywords, departments, minimum budget) with a one-line reason | S | Changing the profile changes scores without new AI calls where possible | 4 |
| FR-09 | AI is called once per notice content hash | M | Re-running enrichment on unchanged notices costs 0 calls | 3 |
| FR-10 | Cost guard: daily and monthly call limits in config | M | Enrichment stops and logs when the limit is reached | 3 |
| FR-11 | Search API index with facets (CPV, department, deadline, fit score) and French full text | M | Facet and keyword combinations return correct counts | 5 |
| FR-12 | Listing and detail pages; AI content visibly labelled; link to the original notice | M | Every AI field shows an AI label and the source link | 5 |
| FR-13 | Admin dashboard: imported, enriched, failed counts and API usage | S | Numbers match the database | 5 |
| FR-14 | Legal pages: legal notice, privacy (RGPD), data sources and licence, AI notice | M | Pages exist, linked in the footer, approved by the client | 6 |
| FR-15 | Demo mode: pre-computed results; live enrichment button rate-limited | S | Demo works with the API key removed | 7 |
| FR-16 | RAG-ready design: text stored in chunkable fields, provider-agnostic AI layer | C | Design review only, no embeddings built in v1 | 1, 3 |

## 6. Legal, RGPD and non-functional requirements

Legal compliance is a gate, not a polish step: gate 2 cannot pass if any personal field is stored.

| ID | Requirement | Verified by |
| --- | --- | --- |
| LEG-01 | Only open data reused under its licence (BOAMP: Licence Ouverte / Etalab 2.0). Attribution visible in the footer and README | Gate 2 and 6 |
| LEG-02 | No personal data stored or sent to the LLM: contact names, emails and phone numbers are dropped at import | Schema review, gate 2 |
| LEG-03 | Follow DILA data update requests published on the dataset forum; document the process in the README | README review |
| LEG-04 | AI output labelled as AI-generated, with a notice that it is not legal or procurement advice | UI review, gate 5 |
| LEG-05 | Privacy page states: no user accounts, no tracking cookies, what logs are kept. Cookie banner only if a non-essential cookie exists | Gate 6 |
| LEG-06 | No scraping of sites that are not open data. Respect API rate limits | Code review |
| LEG-07 | Legal notice (mentions légales) names the publisher and the hosting provider | Gate 6 |
| NFR-01 | Secrets (API key) outside the repo, via environment and the Key module | Secret scan in CI |
| NFR-02 | Cost: Claude API at most 5 EUR in total, Haiku-class model by default, model set in config | Console usage |
| NFR-03 | Quality: PHPCS (Drupal standard), PHPStan, unit and kernel tests, CI green | CI |
| NFR-04 | Performance: listing page under 2 seconds on the demo host, page cache enabled | Manual check |
| NFR-05 | Accessibility: semantic HTML, keyboard navigation, contrast, basic RGAA awareness | Manual check |
| NFR-06 | Reproducibility: fresh clone, DDEV start and Drush site install in under 15 minutes | Gate 0 |

## 7. Architecture and data model

Everything runs inside one Drupal site: a custom import module feeds Tender nodes, a queue worker enriches them with Claude, Search API serves them, and RAG can be added later without redesign.

```mermaid
flowchart LR
  boamp[(BOAMP open data<br>DILA API, Licence Ouverte)] --> imp[tender_import<br>Drush + cron, Queue API<br>field whitelist, normaliser]
  imp --> nodes[Tender nodes<br>no personal fields]
  nodes --> ai[tender_ai<br>Claude via AI module<br>JSON schema, hash cache, cost guard]
  ai --> nodes
  nodes --> search[Search API + Facets]
  search --> ui[Views + tenderpilot theme<br>AI labels, legal pages]
  rag[Later: RAG<br>AI Search + vector DB]:::later -.-> nodes
  classDef later stroke-dasharray: 5 5
```

Data flows left to right along the top row, drops into the AI step, then moves right to left to search and the UI. The dashed lines mark the controls and the later RAG module.

**Modules**

| Module | Type | Role |
| --- | --- | --- |
| tender\_import | Custom | BOAMP client, normaliser, whitelist, queue worker, Drush command |
| tender\_ai | Custom | Enrichment worker, JSON schema, hash cache, cost guard, fit score, profile form |
| tender\_ui | Custom + theme | Views, Twig templates, AI labels, legal pages |
| ai, ai\_provider\_anthropic, key | Contrib | Provider abstraction, Claude access, secret storage |
| search\_api, search\_api\_db, facets | Contrib | Index, French full text, facets |

**Tender content type**

| Field | Type | Origin | Note |
| --- | --- | --- | --- |
| notice\_id | String, unique | BOAMP | Idempotent import key |
| title, description | Text | BOAMP | Description is chunkable for RAG later |
| buyer\_org | String | BOAMP | Organisation name only, never a person |
| cpv, department, notice\_type | Taxonomy reference | BOAMP | Facets |
| publication\_date, deadline | Date | BOAMP |  |
| estimated\_value | Decimal, optional | BOAMP |  |
| source\_url | Link | BOAMP | Link to the original notice |
| content\_hash | String | Computed | AI cache key (FR-09) |
| ai\_status | List: pending, done, failed | Computed | Queue state |
| ai\_summary\_fr, ai\_technologies, ai\_drupal\_relevant | Text, list, boolean | Claude | Labelled as AI (LEG-04) |
| fit\_score, fit\_reason | Integer, string | Computed | Profile-based (FR-08) |
| ai\_model, ai\_run\_at | String, datetime | Computed | Audit trail |

## 8. Phase 0: environment setup on the existing project

Phase 0 reuses the existing Claude Code project and its setup, strips everything that is not Drupal, and ends with a clean Drupal site running locally. No new repository is created.

1. **Branch.** Create a branch `drupal-showcase` in the existing repo. Nothing is lost: git history keeps the old code.
2. **Inventory (read-only).** List stack, tooling, CI, Docker or DDEV files, Claude Code config (CLAUDE.md, settings), dependencies, docs.
3. **Keep / delete table.** The PM proposes it; the client approves it before any deletion.
4. **Delete** every approved item in one commit.
5. **Drupal baseline.** Drupal core via the recommended project template, Drush, DDEV config, `.env.example`, config sync directory.
6. **Modules.** Key, AI (core), Anthropic Provider, Search API with the database backend, Facets, Admin Toolbar. Versions and Drupal 10 or 11 compatibility are checked at install time.
7. **CI skeleton.** PHPCS, PHPStan, test job, secret scan.
8. **README skeleton** (EN, FR later) with install steps.

**Keep / delete table (approved 2026-11-30, applied on branch `drupal-showcase`)**

| Item in the previous portfolio project | Decision |
| --- | --- |
| DDEV, Makefile, CI, Dependabot, pre-commit, PHPCS/PHPStan/PHPUnit config, SECURITY.md, `.claude/` | Keep, renamed to TenderPilot |
| Theme `portfolio` | Keep, renamed `tenderpilot`; portfolio-only templates removed |
| FR/EN languages, `page` type (legal pages), metatag, pathauto, honeypot, simple_sitemap | Keep |
| `content/` Markdown, `portfolio_content` and `ai_bridge` modules | Deleted |
| `ai-service/` (Python), `infra/`, `reports/lighthouse` | Deleted (pure Drupal, C-04) |
| Content types article, case_study, faq, service; vocabularies tags, stack, faq_category; their fields, views, blocks, pathauto, metatag | Deleted |
| Editorial workflow, content_moderation, reviewer role | Deleted |
| Markdown text format | Deleted; page body uses basic_html |
| ADR 0002 (Drupal and Python split) | Deleted |

**Gate 0 acceptance:** fresh clone, DDEV start and Drush site install work in under 15 minutes (NFR-06); `drush status` is healthy; config export is clean; CI runs green on an empty module; no secret in the repo.

## 9. Phased delivery plan and approval gates

The work runs one phase at a time. Before each phase the PM issues a short phase brief; after it, the client checks the acceptance list and ticks the gate.

```mermaid
flowchart LR
  P0[0 Environment<br>Day 1] --> G0{Gate 0} --> P1[1 Data model<br>Day 1] --> G1{Gate 1} --> P2[2 Import<br>Day 2] --> G2{Gate 2} --> P3[3 AI enrichment<br>Day 3] --> G3{Gate 3}
  G3 --> P4[4 Fit score<br>Day 4] --> G4{Gate 4} --> P5[5 Search and UI<br>Day 5] --> G5{Gate 5} --> P6[6 Quality, legal<br>Day 6] --> G6{Gate 6} --> P7[7 Deploy, present<br>Day 7] --> G7{Gate 7}
```

Phases read left to right on the top row, then continue on the second row. Diamonds are the gates; bands are not to scale.

**Gate acceptance**

| Gate | Deliverables | Client checks |
| --- | --- | --- |
| 0 Environment | Branch, keep / delete table applied, Drupal on DDEV, CI skeleton | Fresh install in under 15 minutes; `drush status` healthy; no secret in the repo |
| 1 Data model | Tender content type, taxonomies, config export | Fields match section 7; config re-imports on a fresh install; no personal field (FR-03, FR-05) |
| 2 Import | tender\_import, fixtures, Drush command | At least 200 notices; re-run creates no duplicates; bad notices flagged; no contact data anywhere (LEG-02) |
| 3 AI enrichment | tender\_ai, JSON schema, cache, cost guard | 20 samples reviewed and accepted; at least 95% valid JSON; re-run costs 0 calls; limit stops calls; spend within 5 EUR |
| 4 Fit score | Profile form, scoring, reason line | Changing the profile changes scores; each score has a reason |
| 5 Search and UI | Search index, facets, listing and detail pages, dashboard | Facet counts correct; every AI field labelled; source link on each tender |
| 6 Quality and legal | Tests, PHPCS, PHPStan, legal pages | CI green; legal pages approved by the client; secret scan clean |
| 7 Deploy and present | Public demo, EN and FR README, 2-minute video | Demo works with the API key removed; README steps work on a clean machine |

**Client approval**

- [ ] Spec v0.1 approved, Phase 0 may start
- [x] Gate 0 approved
- [x] Gate 1 approved
- [x] Gate 2 approved
- [ ] Gate 3 approved
- [ ] Gate 4 approved
- [ ] Gate 5 approved
- [ ] Gate 6 approved
- [ ] Gate 7 approved, project closed

## 10. Risks and open decisions

Three items need a client decision before Phase 2; the rest have a planned fallback.

| ID | Risk or open decision | Impact | Mitigation or decision needed | Owner |
| --- | --- | --- | --- | --- |
| R-01 | Claude API credit: subscription does not cover API billing | AI phase blocked | Client adds a small API credit (5 EUR cap) or demo runs on pre-computed results only. **Decision needed before Phase 3** | Client |
| R-02 | Hosting for the public demo is not chosen | Phase 7 blocked | Client names the host (VPS or PHP hosting from the existing subscription) or free options are researched. **Decision needed before Phase 7** | Client |
| R-03 | BOAMP API fields are inconsistent (string JSON, eForms) | Import bugs | Normaliser with fixtures; unparseable notices flagged | Developer |
| R-04 | Notices contain personal contact data | RGPD breach | Whitelist import, drop contact fields, never send them to the LLM (LEG-02). Emails and phone numbers in free text are scrubbed; a person's name written inside free text cannot be detected reliably (accepted residual risk) | Developer |
| R-06 | Drupal module versions vs Drupal 10 or 11 | Install friction | Check compatibility at install; prefer Drupal 11 unless a module blocks | Developer |
| R-07 | One week is tight for 8 phases | Scope slip | Priority order: M requirements first; S and C items are cut before M | PM |
| R-08 | Competing free services already exist | Looks redundant | Position as a portfolio showcase, not a product | PM |
| D-01 | Drupal 10.x or 11 | Recruiter signal | Recommended: 11 if modules allow. Client to confirm | Client |

## 11. Decision log and change requests

Twelve decisions are recorded; one change request (CR-01) is approved.

**Decision log**

| Date | Decision | By |
| --- | --- | --- |
| 2026-11-30 | Data source: BOAMP open data, CPV 72 (IT services) | Client |
| 2026-11-30 | Pure Drupal application; AI integrated step by step | Client |
| 2026-11-30 | Reuse the existing Claude Code project, no new repo, delete unwanted parts | Client |
| 2026-11-30 | LLM: Claude through the official Anthropic Provider and an API key (no subscription OAuth) | PM, client to confirm credit |
| 2026-11-30 | Design must stay RAG-ready; RAG itself is a later phase | Client |
| 2026-11-30 | Project name: TenderPilot AI. This spec is v1; roadmap-tenderpilot.md is the long-term vision | Client |
| 2026-11-30 | Drupal 11 (existing site already on 11.4, PHP 8.3) | PM |
| 2026-11-30 | Database: MariaDB 11.8 (MySQL-compatible), not PostgreSQL. This overrides the PostgreSQL line in roadmap-tenderpilot.md. A vector store for RAG (e.g. pgvector) can be added later as a separate service | Client |
| 2026-12-01 | D-02: notice selection = BOAMP descriptors 163 and 186, then keep if any CPV starts with 72 or the notice has no CPV; drop if it has CPV codes and none is 72 (see CR-01) | Client |
| 2026-12-01 | D-03: a rectification is imported as its own tender with notice type "Rectificatif" | Client |
| 2026-12-01 | D-04: award results are imported as "Avis d'attribution"; the award winner (`titulaire`) is never stored | Client |
| 2026-12-04 | Public tender listing and detail pages pulled forward from Phase 5 (PR #6): plain Views, no Search API, facets or AI; Phase 5 switches the listing to the search index | Client |

**Change requests**

| ID | Date | Change | Impact on scope, time, budget | Status |
| --- | --- | --- | --- | --- |
| CR-01 | 2026-12-01 | FR-01 "CPV 72 only" becomes the D-02 rule: MAPA notices rarely carry a CPV code, and the API cannot filter on CPV | Scope: more notices (780 candidates for 90 days, 536 kept), no time or budget impact | Approved |
