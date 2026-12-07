# Phase 3: Semantic search, the RAG retrieval layer (Day 3)

Goal: tenders become searchable by meaning, not only by words. Each tender is
split into chunks, embedded once, and stored in a vector index inside the
site's own MariaDB through Search API and AI Search. Visitors get a
"Recherche par sens" page and a "Similar tenders" block. A versioned French
evaluation set measures retrieval quality. Phase 4 builds the RAG assistant
(Claude answers with citations) on top of this layer.

This brief replaces the earlier AI enrichment brief (summary, fit score). The
client withdrew that scope on 2026-12-04; see CR-02 in docs/spec.md.

Spec references: docs/spec.md sections 5 (FR-09, FR-10, FR-11, FR-17, FR-18,
FR-21), 6 (LEG-02, LEG-04, NFR-01, NFR-02) and 10 (R-01, R-09).

**Status: approved 2026-12-05. D-10 changed to Google Gemini (free tier); D-11 to D-13 as recommended.**

## Why this phase

French Drupal job offers that mention AI now ask for RAG, embeddings, vector
search and evaluation, alongside the Drupal AI module. This phase shows all
four with standard Drupal pieces: Search API, the AI module, a vector database
provider and config management. It adds no custom search engine and no
external service.

## Findings (checked 2026-12-04)

1. **Vector storage without a new service.**
   - `drupal/ai_vdb_provider_mariadb` 1.0.3 is stable (core `^10.2 || ^11 || ^12`, `drupal/ai ^1.0`).
   - It uses MariaDB's native `VECTOR` type and HNSW index (MariaDB 11.7+). The site already runs MariaDB 11.8, so vectors live in the site database with no Qdrant, Milvus or pgvector.
   - Distance metrics are cosine and Euclidean.
   - The project page does not say whether it targets the `ai_search` submodule of `drupal/ai` or the standalone `ai_search` project. Task 1 checks this at install time.
2. **AI Search.**
   - `drupal/ai` 1.5.3 (installed) still ships the `ai_search` submodule: a Search API backend for vector databases, with embedding strategies.
   - It is deprecated in favour of the standalone project `drupal/ai_search`, whose releases are alphas only (1.3.0-alpha6, 2.0.0-alpha3; 2.x needs AI 2.x).
   - Recommendation: use the bundled stable submodule now and record the migration as a known follow-up.
3. **Claude has no embeddings model.** Anthropic does not offer an embeddings API, so a second provider is needed for embeddings only. Candidates, by Drupal provider release:

   | Provider | Drupal module | Model, price | Notes |
   | --- | --- | --- | --- |
   | Mistral (France) | `ai_provider_mistral` 1.1.0-rc1 | `mistral-embed`, $0.10 per million input tokens | French company, good French support, EU hosting |
   | Ollama (local) | `ai_provider_ollama` 1.2.0-rc3 | Open models, free | Needs an Ollama DDEV service; the demo host must run it too |
   | Voyage AI | `ai_provider_voyage` dev only | Anthropic's recommended partner | No tagged release |
4. **Cost of embeddings is negligible.** There are 564 tenders, with an average title of 105 characters and an average description of 480 characters. That is about 200K tokens for the full index, so about $0.02 with `mistral-embed`. A visitor query costs a few tokens.
5. **Tests need no key.**
   - The AI module's `ai_test` EchoProvider implements `EmbeddingsInterface`, so kernel tests can index and query without a real provider.
   - Kernel tests use the DDEV MariaDB 11.8, so the vector type is available locally and in CI if CI uses MariaDB 11.7+. Task 7 checks this.
6. **Only whitelisted fields exist.** Tender nodes hold no personal data (gate 2). Chunks take only title, buyer organisation, notice type, department, CPV labels and description, with emails and phones already scrubbed at import (LEG-02).

## Decisions needed from the client

| ID | Question | Recommended |
| --- | --- | --- |
| D-10 | Which embeddings provider? | **Decided: Google Gemini `gemini-embedding-001`** (3,072 dimensions) through `gemini_provider` 1.1.1 (stable), on the free tier. Mistral was recommended first, but it ended free API access in November 2026 (the key returned HTTP 402), and Claude has no free tier. |
| D-11 (R-01) | Is there an API key? | **Decided:** `GEMINI_API_KEY` in `drupal/.ddev/.env` (git-ignored), read by the Key module's environment provider. Tests use EchoProvider. |
| D-12 | AI Search source | The `ai_search` submodule of `drupal/ai` 1.5.3 (stable), not the alpha standalone project. Revisit when AI 1.6 removes it. |
| D-13 | Chunking | **Decided, built with AI Search's `contextual_chunks` strategy:** the description is split into chunks of 500 tokens with 50 tokens of overlap, and the title, buyer, notice type, department and CPV are added to every chunk as context (better than one separate header chunk). Node ID, notice type, department, deadline and status are stored as filter columns. |

## Build notes (2026-12-05)

Things learned while building, which changed the plan:

- **Chunking and the whitelist are configuration, not code.** AI Search's indexing options (`contextual_content`, `main_content`, `attributes`) implement D-13. The whitelist is the index field list, and a test checks it against config/sync. So there is no custom `ChunkBuilder`.
- **AI Search hides embedding failures.** It logs a failed chunk and still marks the item indexed. `IndexRunner` therefore indexes one tender at a time and checks that vectors were stored. If none were, it puts the tender back in the queue. It stops when the cost guard refuses calls. Search API's own cron indexing is off for this index (`cron_limit: 0`).
- **The index must use `ai_search_tracker`.** With Search API's default tracker, the chunk progress of a changed tender is not reset, so re-indexing deleted its vectors and stored none.
- **Gemini's free tier allows 100 embedding requests per minute.** The runner paces itself to 90 per minute (`rate_per_minute`).
- **The MariaDB VDB provider overrides AI Search's backend config schema** and leaves out `embedding_collection_size`. Gemini does not batch embeddings anyway, so the key is left out.
- **Kernel tests now run on MariaDB 11.8** (`make test` and CI), as in production, so the vector tests run for real instead of being skipped on SQLite.

## Tasks

### 1. Modules and configuration
- Require `drupal/ai_vdb_provider_mariadb:^1.0` and the D-10 provider. Enable them with `ai_search` and `search_api`.
- Confirm that the MariaDB provider works with the bundled `ai_search`. If it does not, stop and report before going further.
- Key entity `gemini_api_key` with the **environment** key provider, so the secret is never in config/sync (NFR-01).
- Turn off OpenAI moderation in `ai_provider_anthropic.settings` (`openai_moderation: false`) so no text can leave through it.
- Set the default embeddings provider and model in config.
- Search API server `tender_vectors` (AI Search backend, MariaDB VDB, cosine distance, vector size from the model).
- Index `tenders_semantic` on tender nodes. Its fields are:
  - the chunked text from the whitelist;
  - filterable metadata: notice type, department, deadline, status.

### 2. Custom module `tender_rag`
- Lives in `drupal/web/modules/custom/tender_rag`. It depends on `ai`, `ai_search`, `search_api` and `tender_core`.
- `ChunkBuilder` builds the text that is embedded, from the whitelist only (D-13).
  - It is a pure function, so it can be unit tested.
  - Notice text is data: it is never concatenated into instructions.
- `SemanticSearch` service. It:
  - takes a French query and optional filters;
  - queries the index;
  - groups chunks by tender;
  - returns tenders with a score and the matching passage.
- Config `tender_rag.settings`, with schema:
  - `enabled`;
  - `top_k` (default 10);
  - `min_score`;
  - `daily_embedding_limit` and `monthly_embedding_limit`;
  - `query_rate_limit` per visitor (flood API).

### 3. Indexing, cache and cost guard (FR-09, FR-10)
- Search API tracks changed nodes. A tender whose `content_hash` is unchanged is not re-embedded, so a second full run makes 0 embedding calls.
- Table `tender_rag_usage` counts calls and tokens per day for embeddings. Before each call, a guard checks the daily and monthly limits. When a limit is reached, it stops, logs a warning, and leaves items queued for the next period.
- `drush tender:rag-index [--limit=N]` and `drush tender:rag-usage` (calls, tokens, estimated cost for the day, the month and the total).
- Cron indexes with the same limits.

### 4. Pages (FR-11, FR-18)
- **"Recherche par sens"** (`/appels-offres/recherche`). It has:
  - a French free-text query;
  - the existing filters (status, department, notice type);
  - results as tender cards with the matching passage and a relevance indicator.

  Query embeddings are cached by normalised query text and rate-limited per visitor with the flood API. When the guard blocks a query or the provider is down, the page falls back to the keyword listing with a French notice.
- **"Appels d'offres similaires"** block on the tender detail page. It:
  - shows the 5 nearest open tenders;
  - computes them from the tender's own stored vectors, so it needs no API call at view time;
  - is cached with the deadline tag.
- **Labels (LEG-04).** Both say they rank results by an AI model ("Classement par similarité calculé par un modèle d'IA"). Nothing generated is shown as fact.

### 5. Retrieval evaluation (FR-21)
- `tender_rag/eval/retrieval.yml` holds 20 French queries, each with the notice IDs a human judged relevant. Examples:
  - "refonte de site Drupal pour une collectivité";
  - "tierce maintenance applicative Java";
  - "hébergement et infogérance cloud".
- `drush tender:rag-eval` reports hit@5, recall@10 and MRR, and compares them with keyword search (Views full text) as the baseline.
- Results are written to `docs/phases/phase-3-eval.md` with the date, the model and the chunking settings.

### 6. Tests
- **Unit**:
  - `ChunkBuilder` uses whitelisted fields only, and drops an email or phone even when one is planted;
  - chunk sizes and overlap;
  - metric maths (hit@k, MRR) on fixed data.
- **Kernel** (EchoProvider embeddings, MariaDB vectors):
  - indexing a tender stores its chunks;
  - an unchanged tender is not re-embedded;
  - a reached limit stops indexing and logs it;
  - a query returns tenders grouped and filtered;
  - the similar block makes 0 provider calls.
- No test calls a real API. CI keeps working without a key.

### 7. Live run (needs D-11)
- Index all tenders.
- Record the calls, tokens and cost.
- Re-run and confirm 0 calls.
- Lower the daily limit to 5 and confirm that indexing stops and logs it.
- Run `tender:rag-eval` and review the 20 queries with the client.

## Evidence for gate 3 (2026-12-05)

Measured on DDEV. Items stay unticked until the client approves the gate.

| Check | Result |
| --- | --- |
| Index | 564 of 564 tenders indexed, 579 chunks in the `tender_vectors` MariaDB table (VECTOR(3072), cosine HNSW index) |
| Whitelist | Index fields match the whitelist (unit test on config/sync). Kernel test: notice ID, source URL and estimated value are never sent. Live scan: 0 emails and 0 phone numbers in the 579 chunks |
| Retrieval eval ([phase-3-eval.md](phase-3-eval.md)) | Semantic hit@5 **95%**, recall@10 74%, MRR 0.92. Keyword baseline: hit@5 25%, recall@10 7%, MRR 0.25. The client still has to review the 20 judgements |
| Re-run | A second `drush tender:rag-index` indexed 0 tenders with 0 calls; a kernel test also covers this, and that a changed tender is embedded again |
| Limit | With the daily limit set to 12 and 10 calls already used, the run indexed 2 tenders, stopped and logged "paused by the cost guard"; no tender was left indexed without vectors. A kernel test covers the daily limit, the monthly limit and the kill switch |
| Fallback | With the kill switch off, the search page shows a warning and a link to the keyword listing; the failure is not page-cached |
| Spend | 617 embedding calls in total (about 93,000 tokens), all on the Gemini free tier: $0 (`drush tender:rag-usage`) |
| Secrets | The key is only in `drupal/.ddev/.env` (git-ignored); config/sync holds the Key entity with the env provider and no value |
| Quality | `make lint` clean, `make test` 76 tests on MariaDB, `make config-check` clean |

## Gate 3 acceptance
- [ ] All tenders indexed in the MariaDB vector index; chunks contain only whitelisted fields (FR-17, LEG-02)
- [ ] Semantic search page and similar-tenders block work, with AI ranking labels (FR-11, FR-18, LEG-04)
- [ ] Retrieval eval: hit@5 at least 80% on the 20 queries, and better than the keyword baseline (FR-21)
- [ ] A second indexing run on unchanged tenders makes 0 embedding calls (FR-09)
- [ ] Reaching the daily or monthly limit stops calls and logs it; the search page falls back to keywords (FR-10)
- [ ] Total embeddings spend under 1 EUR, shown by `tender:rag-usage` (NFR-02)
- [ ] API keys only in the environment, never in git; secret scan clean (NFR-01)
- [ ] `make lint`, `make test`, `make config-check` pass; CI green on the PR
