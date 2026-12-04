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

**Status: draft, waiting for client approval and answers to D-10 to D-13.**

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
| D-10 | Which embeddings provider? | **Mistral `mistral-embed`**: it is French, it is cheap, and it fits French tenders and a French audience. The trade-off is an RC Drupal provider and a second API key. Ollama is the free, local fallback, but it complicates hosting. |
| D-11 (R-01) | Is there a Mistral API key with credit? | Build and test against EchoProvider now. Put the key in `drupal/.ddev/.env` as `MISTRAL_API_KEY` (git-ignored) for the live index and the evaluation. |
| D-12 | AI Search source | The `ai_search` submodule of `drupal/ai` 1.5.3 (stable), not the alpha standalone project. Revisit when AI 1.6 removes it. |
| D-13 | Chunking | One chunk per tender for the header (title, buyer, type, department, CPV), and the description split into chunks of about 500 tokens with 50 tokens of overlap. Each chunk carries `notice_id`, notice type, department and deadline as metadata for filters and citations. |

## Tasks

### 1. Modules and configuration
- Require `drupal/ai_vdb_provider_mariadb:^1.0` and the D-10 provider. Enable them with `ai_search` and `search_api`.
- Confirm that the MariaDB provider works with the bundled `ai_search`. If it does not, stop and report before going further.
- Key entity `embeddings_api_key` with the **environment** key provider, so the secret is never in config/sync (NFR-01).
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

## Gate 3 acceptance
- [ ] All tenders indexed in the MariaDB vector index; chunks contain only whitelisted fields (FR-17, LEG-02)
- [ ] Semantic search page and similar-tenders block work, with AI ranking labels (FR-11, FR-18, LEG-04)
- [ ] Retrieval eval: hit@5 at least 80% on the 20 queries, and better than the keyword baseline (FR-21)
- [ ] A second indexing run on unchanged tenders makes 0 embedding calls (FR-09)
- [ ] Reaching the daily or monthly limit stops calls and logs it; the search page falls back to keywords (FR-10)
- [ ] Total embeddings spend under 1 EUR, shown by `tender:rag-usage` (NFR-02)
- [ ] API keys only in the environment, never in git; secret scan clean (NFR-01)
- [ ] `make lint`, `make test`, `make config-check` pass; CI green on the PR
