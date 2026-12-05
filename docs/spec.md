# TenderPilot AI: v1 specification (1 week)

Version 0.2 · 2026-12-04 · Client: Riaze

> v1 scope. Since CR-02 (2026-12-04), v1 includes the RAG pieces: semantic search, a RAG assistant with citations, and a limited AI agent. Matching, checklists and the public sandbox stay in [roadmap-tenderpilot.md](roadmap-tenderpilot.md).

## 1. Document control and approval

This spec is the single source of truth: no phase starts until the previous gate is approved by the client (section 9).

| Item | Value |
| --- | --- |
| Version | 0.2 (CR-02: RAG replaces AI enrichment and fit score) |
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

The project is a one-week Drupal showcase that imports French public IT tenders, makes them searchable by meaning, and lets visitors ask questions answered by Claude with citations. It shows French recruiters current Drupal and AI skills (RAG, embeddings, vector search, evaluation, agents) after a year without Drupal work.

**Audience:** French recruiters, ESN and public-sector hiring managers. France only.

**Objectives**

1. Prove modern Drupal skills (10.3+ or 11): custom module, Queue API, Search API, config management, CI.
2. Prove production-grade RAG in Drupal: chunking, embeddings, vector search in MariaDB, grounded answers with validated citations, a measured evaluation set, caching, cost cap and guardrails.
3. Be legal by design: open data under Licence Ouverte, no personal data, visible RGPD and attribution pages.
4. Be useful: the tool helps find public-sector web and Drupal missions (CPV 72 notices).

**Success criteria**

| Criterion | Target |
| --- | --- |
| Imported notices | At least 200 CPV 72 notices from the last 90 days |
| Retrieval quality | hit@5 at least 80% on a 20-query French evaluation set, better than keyword search |
| Answer quality | At least 95% of assistant answers are valid JSON whose citations all point to retrieved tenders; 20 answers reviewed by the client |
| AI API spend | 5 EUR maximum for Claude (hard cap in the Anthropic Console), 1 EUR maximum for embeddings |
| Personal data stored | None (verified by field review at gate 2) |
| Delivery | Public demo, EN and FR README, CI green, 2-minute demo video |

## 3. Scope

Version 1 is a pure Drupal application: data in, semantic search, a RAG assistant and a limited agent out. Everything else is deferred but must not be blocked by the design.

| In scope (v1) | Out of scope (v1) | Future (design must allow it) |
| --- | --- | --- |
| BOAMP import, CPV 72 filter, 90-day window | Headless or React front end | Company and tender matching, fit score |
| Tender content type, taxonomies | User accounts and billing | MCP server exposing the agent tools |
| Semantic search and similar tenders (embeddings, MariaDB vectors) | Email alerts | Email or RSS alerts |
| RAG assistant: French questions answered by Claude with citations | Other sources (TED, DECP, Sirene) | Additional open data sources |
| Limited AI agent with read-only Drupal tools (S) | Mobile app | Multilingual UI (FR first, EN later) |
| Listing and detail pages, legal pages (RGPD, sources, AI notice) | Per-tender AI summaries and fit score (withdrawn, CR-02) | Checklist generation, public sandbox |
| Tests, CI, EN and FR README, demo | Scraping any non-open site | Chat provider swap (Mistral, local model) |

## 4. Constraints

The hard limits are one week of work, no spend beyond existing subscriptions plus a capped Claude API credit, and pure Drupal.

| ID | Constraint |
| --- | --- |
| C-01 | Duration: 7 working days, one phase at a time, each gated |
| C-02 | Budget: existing cloud subscription only. Claude API limited to 5 EUR with a hard cap in the Console |
| C-03 | Claude subscription tokens (OAuth) are not used in the app. Official Anthropic Provider module with an API key only. Embeddings (Claude has no embeddings model) use Google Gemini (D-10), also with an API key in the Key module. The AI module keeps every provider swappable by config |
| C-04 | Pure Drupal: no framework outside Drupal, no headless front end in v1 |
| C-05 | Reuse the existing Claude Code project and its setup. No new repository. Unwanted code is deleted |
| C-06 | Drupal 11, PHP 8.3, DDEV for local work |
| C-07 | Data: open, French public sources only, reuse under their licence, no scraping |
| C-08 | Language: UI in French, code and docs in English, README in EN and FR |
| C-09 | Developer works from documentation. Python is secondary and not required |

## 5. Functional requirements

Twenty-two IDs, each testable. IDs are stable: withdrawn requirements keep their row. Priority: M = must, S = should, C = could. Phase numbers refer to section 9.

| ID | Requirement | Pri | Acceptance criterion | Phase |
| --- | --- | --- | --- | --- |
| FR-01 | Import BOAMP notices from the official open-data API, CPV 72 only, last 90 days | M | Command imports at least 200 notices; second run creates no duplicates | 2 |
| FR-02 | Import runs through the Queue API, triggered by Drush and cron | M | Failed items are retried and logged; one bad notice never stops the run | 2 |
| FR-03 | Store only whitelisted fields: notice ID, title, buyer organisation, CPV, department, publication date, deadline, estimated value, source URL, description | M | No contact name, email or phone exists in any field or table | 1, 2 |
| FR-04 | Normalise string-encoded JSON and eForms variants; unparseable notices are flagged, not fatal | M | Test fixtures for old and eForms notices pass | 2 |
| FR-05 | Tender content type with taxonomies for CPV, department and notice type | M | Config exports cleanly and re-imports on a fresh install | 1 |
| FR-06 | ~~Per-tender Claude enrichment (summary, technologies, budget, deadline, Drupal flag)~~ | | Withdrawn by CR-02, replaced by FR-19 | |
| FR-07 | Assistant answers are JSON validated against a schema (answer, citations, insufficient-evidence flag); one retry, then a French error message | M | At least 95% valid on the evaluation questions | 4 |
| FR-08 | ~~Fit score against a configurable profile~~ | | Withdrawn by CR-02, moved to the roadmap | |
| FR-09 | Each tender is embedded once per content hash; assistant answers are cached by normalised question and index version | M | Re-indexing unchanged tenders costs 0 calls; a repeated question costs 0 calls | 3, 4 |
| FR-10 | Cost guard: daily and monthly call limits in config for embeddings and chat, plus a per-visitor rate limit | M | Calls stop and are logged when a limit is reached; pages fall back to keyword search or cached answers | 3, 4 |
| FR-11 | Semantic search page: French free-text query over a Search API vector index (AI Search, MariaDB), combined with the status, department and notice type filters | M | Filter combinations return correct tenders; results show the matching passage | 3 |
| FR-12 | Listing and detail pages; AI content visibly labelled; link to the original notice | M | Every AI output shows an AI label and the source link | 3, 4 |
| FR-13 | Admin dashboard: imported and indexed counts, API usage and cost, last evaluation scores | S | Numbers match the database and the last eval report | 5 |
| FR-14 | Legal pages: legal notice, privacy (RGPD), data sources and licence, AI notice | M | Pages exist, linked in the footer, approved by the client | 6 |
| FR-15 | Demo mode: works without API keys using stored vectors, cached answers and keyword fallback | S | Demo works with both API keys removed | 7 |
| FR-16 | ~~RAG-ready design~~ | | Superseded by CR-02: RAG is in scope | |
| FR-17 | Chunking and embeddings: tender text is split into chunks with metadata (notice ID, type, department, deadline); only whitelisted fields are embedded | M | Chunk content test; no email or phone in any chunk (LEG-02) | 3 |
| FR-18 | "Similar tenders" block on the detail page from stored vectors, with no API call at view time | S | Block shows up to 5 open tenders; 0 provider calls per view | 3 |
| FR-19 | RAG assistant: a visitor asks a French question; the top chunks (at most 5) are sent to Claude, which answers in French citing the tenders it used, or says the data does not contain the answer | M | 20 answers reviewed and accepted by the client | 4 |
| FR-20 | Citation validation: every citation must be a retrieved notice ID and links to the tender; an answer with an unknown citation is rejected and retried | M | Test with a fake answer citing an unretrieved notice | 4 |
| FR-21 | Evaluation: versioned French sets (20 retrieval queries with judged notices, 20 assistant questions); a Drush command reports hit@5, recall@10, MRR, citation validity and refusal correctness, against a keyword baseline | M | Reports committed in docs/phases with date, models and settings | 3, 4 |
| FR-22 | Limited AI agent: Claude with tool calling over read-only tools (search tenders, get tender, list upcoming deadlines), at most 2 tool calls per request, arguments validated, Drupal permissions enforced | S | Tool-call tests; no write, HTTP or shell tool exists | 5 |

## 6. Legal, RGPD and non-functional requirements

Legal compliance is a gate, not a polish step: gate 2 cannot pass if any personal field is stored.

| ID | Requirement | Verified by |
| --- | --- | --- |
| LEG-01 | Only open data reused under its licence (BOAMP: Licence Ouverte / Etalab 2.0). Attribution visible in the footer and README | Gate 2 and 6 |
| LEG-02 | No personal data stored, embedded or sent to an LLM: contact names, emails and phone numbers are dropped at import | Schema review, gate 2; chunk tests, gate 3 |
| LEG-03 | Follow DILA data update requests published on the dataset forum; document the process in the README | README review |
| LEG-04 | AI output labelled as AI-generated (answers) or AI-ranked (semantic results), with a notice that it is not legal or procurement advice | UI review, gates 3 and 4 |
| LEG-05 | Privacy page states: no user accounts, no tracking cookies, what logs are kept. Cookie banner only if a non-essential cookie exists | Gate 6 |
| LEG-06 | No scraping of sites that are not open data. Respect API rate limits | Code review |
| LEG-07 | Legal notice (mentions légales) names the publisher and the hosting provider | Gate 6 |
| NFR-01 | Secrets (API keys) outside the repo, via environment and the Key module | Secret scan in CI |
| NFR-07 | Prompt-injection safety: notice text and visitor questions are data; retrieved chunks are delimited; the assistant has no tool that writes, sends or fetches | Injection tests, gates 4 and 5 |
| NFR-02 | Cost: Claude API at most 5 EUR and embeddings at most 1 EUR in total; Haiku-class model by default; models set in config | Console usage, `tender:rag-usage` |
| NFR-03 | Quality: PHPCS (Drupal standard), PHPStan, unit and kernel tests, CI green | CI |
| NFR-04 | Performance: listing page under 2 seconds on the demo host, page cache enabled | Manual check |
| NFR-05 | Accessibility: semantic HTML, keyboard navigation, contrast, basic RGAA awareness | Manual check |
| NFR-06 | Reproducibility: fresh clone, DDEV start and Drush site install in under 15 minutes | Gate 0 |

## 7. Architecture and data model

Everything runs inside one Drupal site: a custom import module feeds Tender nodes, Search API indexes them into a vector index stored in the site's MariaDB, and Claude answers questions from the retrieved chunks.

```mermaid
flowchart LR
  boamp[(BOAMP open data<br>DILA API, Licence Ouverte)] --> imp[tender_import<br>Drush + cron, Queue API<br>field whitelist, normaliser]
  imp --> nodes[Tender nodes<br>no personal fields]
  nodes --> idx[Search API + AI Search<br>chunks, embeddings<br>MariaDB VECTOR index]
  idx --> rag[tender_rag<br>semantic search, similar tenders<br>assistant with citations, agent tools<br>cache, cost guard, eval]
  rag --> llm[Claude via AI module<br>JSON schema, citation check]
  rag --> ui[Views + tenderpilot theme<br>AI labels, legal pages]
```

Data flows left to right: import, index, retrieve, then Claude answers only from what was retrieved.

**Modules**

| Module | Type | Role |
| --- | --- | --- |
| tender\_core | Custom | Data model helpers, deadline logic |
| tender\_import | Custom | BOAMP client, normaliser, whitelist, queue worker, Drush command |
| tender\_rag | Custom | Chunk builder, semantic search, similar tenders, assistant, citation validation, agent tools, cost guard, evaluation commands |
| tenderpilot theme | Custom | Twig templates, AI labels, legal pages |
| ai, ai\_search (submodule), ai\_provider\_anthropic, key | Contrib | Provider abstraction, vector search backend, Claude access, secret storage |
| ai\_vdb\_provider\_mariadb | Contrib | Vector storage in MariaDB 11.8 (native VECTOR type) |
| gemini\_provider | Contrib | Gemini embeddings (free tier), since Claude has none (D-10) |
| search\_api | Contrib | Index and tracking |

**Tender content type**

| Field | Type | Origin | Note |
| --- | --- | --- | --- |
| notice\_id | String, unique | BOAMP | Idempotent import key |
| title, description | Text | BOAMP | Chunked and embedded (FR-17) |
| buyer\_org | String | BOAMP | Organisation name only, never a person |
| cpv, department, notice\_type | Taxonomy reference | BOAMP | Facets |
| publication\_date, deadline | Date | BOAMP |  |
| estimated\_value | Decimal, optional | BOAMP |  |
| source\_url | Link | BOAMP | Link to the original notice |
| content\_hash | String | Computed | Re-embedding key (FR-09) |
| ai\_status, ai\_summary\_fr, ai\_technologies, ai\_drupal\_relevant, fit\_score, fit\_reason, ai\_model, ai\_run\_at | Various | Phase 1 | Created in Phase 1, unused since CR-02; removal planned in Phase 6 cleanup |

Chunks and vectors live in the AI Search tables of the MariaDB VDB provider, not in node fields. Usage counters and the answer cache live in `tender_rag` tables.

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
  P0[0 Environment<br>Day 1] --> G0{Gate 0} --> P1[1 Data model<br>Day 1] --> G1{Gate 1} --> P2[2 Import<br>Day 2] --> G2{Gate 2} --> P3[3 Semantic search<br>Day 3] --> G3{Gate 3}
  G3 --> P4[4 RAG assistant<br>Day 4] --> G4{Gate 4} --> P5[5 AI agent<br>Day 5] --> G5{Gate 5} --> P6[6 Quality, legal<br>Day 6] --> G6{Gate 6} --> P7[7 Deploy, present<br>Day 7] --> G7{Gate 7}
```

Phases read left to right on the top row, then continue on the second row. Diamonds are the gates; bands are not to scale.

**Gate acceptance**

| Gate | Deliverables | Client checks |
| --- | --- | --- |
| 0 Environment | Branch, keep / delete table applied, Drupal on DDEV, CI skeleton | Fresh install in under 15 minutes; `drush status` healthy; no secret in the repo |
| 1 Data model | Tender content type, taxonomies, config export | Fields match section 7; config re-imports on a fresh install; no personal field (FR-03, FR-05) |
| 2 Import | tender\_import, fixtures, Drush command | At least 200 notices; re-run creates no duplicates; bad notices flagged; no contact data anywhere (LEG-02) |
| 3 Semantic search | tender\_rag chunking, MariaDB vector index, semantic search page, similar tenders, retrieval eval | hit@5 at least 80% and above the keyword baseline; re-index costs 0 calls; limit stops calls; only whitelisted text embedded; embeddings spend under 1 EUR |
| 4 RAG assistant | Question page, Claude answers with citations, citation validation, answer cache, injection guard, answer eval | 20 answers reviewed and accepted; at least 95% valid JSON with valid citations; refuses when data lacks the answer; repeated question costs 0 calls; Claude spend within 5 EUR |
| 5 AI agent and dashboard | Read-only tool-calling agent, admin dashboard | At most 2 tool calls per request; no write tool exists; dashboard numbers match the database |
| 6 Quality and legal | Tests, PHPCS, PHPStan, legal pages | CI green; legal pages approved by the client; secret scan clean |
| 7 Deploy and present | Public demo, EN and FR README, RAG architecture diagram, 2-minute video | Demo works with the API keys removed; README steps work on a clean machine |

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
| R-01 | API credit: the Claude API and Mistral have no free API tier | Live run of phase 4 needs a chat model | Phase 3 uses the Gemini free tier (key added 2026-12-05). Phase 4 starts on Gemini Flash (free) and switches to Claude by config if the client buys credit (5 EUR cap) | Client |
| R-02 | Hosting for the public demo is not chosen | Phase 7 blocked | Client names the host (VPS or PHP hosting from the existing subscription) or free options are researched. **Decision needed before Phase 7** | Client |
| R-03 | BOAMP API fields are inconsistent (string JSON, eForms) | Import bugs | Normaliser with fixtures; unparseable notices flagged | Developer |
| R-04 | Notices contain personal contact data | RGPD breach | Whitelist import, drop contact fields, never send them to the LLM (LEG-02). Emails and phone numbers in free text are scrubbed; a person's name written inside free text cannot be detected reliably (accepted residual risk) | Developer |
| R-06 | Drupal module versions vs Drupal 10 or 11 | Install friction | Check compatibility at install; prefer Drupal 11 unless a module blocks | Developer |
| R-07 | One week is tight for 8 phases | Scope slip | Priority order: M requirements first; S and C items are cut before M | PM |
| R-08 | Competing free services already exist | Looks redundant | Position as a portfolio showcase, not a product | PM |
| R-09 | RAG stack maturity: the bundled `ai_search` submodule is deprecated (removed in AI 1.6), the standalone project is alpha; `gemini_provider` is stable but not covered by security advisories | Upgrade work later | Pin stable versions now (AI 1.5.x, MariaDB VDB 1.0.x, Gemini 1.1.x); document the migration to standalone `ai_search`; keep provider choice in config | Developer |
| R-10 | Free-tier limits and terms: Gemini allows 100 embedding requests per minute and may use free-tier content to improve its products | Slow indexing; data reuse by Google | Indexing is paced to 90 per minute; only public BOAMP open data with no personal fields is sent (LEG-02). Never send private data on a free tier | Developer |
| D-01 | Drupal 10.x or 11 | Recruiter signal | Recommended: 11 if modules allow. Client to confirm | Client |

## 11. Decision log and change requests

Fourteen decisions are recorded; two change requests (CR-01, CR-02) are approved.

**Decision log**

| Date | Decision | By |
| --- | --- | --- |
| 2026-11-30 | Data source: BOAMP open data, CPV 72 (IT services) | Client |
| 2026-11-30 | Pure Drupal application; AI integrated step by step | Client |
| 2026-11-30 | Reuse the existing Claude Code project, no new repo, delete unwanted parts | Client |
| 2026-11-30 | LLM: Claude through the official Anthropic Provider and an API key (no subscription OAuth) | PM, client to confirm credit |
| 2026-11-30 | Design must stay RAG-ready; RAG itself is a later phase (superseded by CR-02) | Client |
| 2026-11-30 | Project name: TenderPilot AI. This spec is v1; roadmap-tenderpilot.md is the long-term vision | Client |
| 2026-11-30 | Drupal 11 (existing site already on 11.4, PHP 8.3) | PM |
| 2026-11-30 | Database: MariaDB 11.8 (MySQL-compatible), not PostgreSQL. This overrides the PostgreSQL line in roadmap-tenderpilot.md. A vector store for RAG (e.g. pgvector) can be added later as a separate service | Client |
| 2026-12-01 | D-02: notice selection = BOAMP descriptors 163 and 186, then keep if any CPV starts with 72 or the notice has no CPV; drop if it has CPV codes and none is 72 (see CR-01) | Client |
| 2026-12-01 | D-03: a rectification is imported as its own tender with notice type "Rectificatif" | Client |
| 2026-12-01 | D-04: award results are imported as "Avis d'attribution"; the award winner (`titulaire`) is never stored | Client |
| 2026-12-04 | Public tender listing and detail pages pulled forward from Phase 5 (PR #6): plain Views, no Search API, facets or AI; Phase 5 switches the listing to the search index | Client |
| 2026-12-04 | CR-02: RAG replaces per-tender enrichment and the fit score in v1, to match what the French job market asks for (RAG, embeddings, vector search, agents) | Client |
| 2026-12-05 | D-10 to D-13 approved with one change: embeddings use Google Gemini `gemini-embedding-001` on its free tier, because Mistral and Claude no longer offer free API access. Phase 3 brief approved | Client |

**Change requests**

| ID | Date | Change | Impact on scope, time, budget | Status |
| --- | --- | --- | --- | --- |
| CR-01 | 2026-12-01 | FR-01 "CPV 72 only" becomes the D-02 rule: MAPA notices rarely carry a CPV code, and the API cannot filter on CPV | Scope: more notices (780 candidates for 90 days, 536 kept), no time or budget impact | Approved |
| CR-02 | 2026-12-04 | Phases 3 to 5 become semantic search, RAG assistant, and AI agent with dashboard. FR-06, FR-08 and FR-16 withdrawn; FR-07, FR-09 to FR-13 and FR-15 reworded; FR-17 to FR-22 and NFR-07 added. Keyword facets (old FR-11) dropped: the existing Views filters stay | Scope: same 7 days; budget: adds at most 1 EUR of embeddings; adds one contrib VDB module and one embeddings provider | Approved; D-10 to D-13 decided 2026-12-05 |
