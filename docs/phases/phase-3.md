# Phase 3: AI enrichment (Day 3)

Goal: a `tender_ai` module that enriches each tender once with Claude through
the Drupal AI module. Claude writes a French summary and lists the
technologies mentioned. It extracts a budget and a deadline when BOAMP gives
none, and flags whether the tender is relevant to Drupal. The output is JSON
validated against a schema. Each call is cached by content hash and capped by
daily and monthly limits. Import, filters and fit score stay plain PHP.

Spec references: docs/spec.md sections 5 (FR-06, FR-07, FR-09, FR-10, FR-16),
6 (LEG-02, LEG-04, NFR-01, NFR-02) and 10 (R-01).

**Status: draft, waiting for client approval and answers to D-05 to D-09.**

## Findings (checked 2026-12-04)

1. **Stack already installed**:
   - `drupal/ai` 1.5.3, `drupal/ai_provider_anthropic` 1.2.2 and `drupal/key` 1.23, all stable releases.
   - Newer pre-releases exist: ai 1.6.0-beta1 (needs core ^11.4) and provider 1.3.0-beta2.
   - Nothing is configured yet: there is no Key entity, the provider `api_key` is empty, and no default chat provider is set.
2. **How the stable provider calls Claude.** Provider 1.2.2 extends `OpenAiBasedProviderClientBase`, so it uses Anthropic's
   [OpenAI-compatible endpoint](https://platform.claude.com/docs/en/cli-sdks-libraries/libraries/openai-sdk).
   That endpoint:
   - accepts `response_format: json_schema` **only with `strict: true`**, and then enforces the schema server-side;
   - does not support prompt caching;
   - ignores `reasoning_effort`, so the model's default thinking applies.

   `ChatInput::setChatStructuredJsonSchema()` passes `strict: TRUE` through unchanged. Strict structured output therefore works on the stable stack, and no beta upgrade is needed.
3. **The 1.3.0-beta2 provider** calls the native Messages API, with `output_config` format and effort. It would allow effort control and prompt caching, but it is a beta.
4. **Model and price.** The current Haiku is `claude-haiku-5-5`: $0.10 per million input tokens and $0.50 per million output tokens (prompts under 100K). Its thinking is on by default and bills as output.
5. **Notice text is short.** Titles average 105 characters. 463 of the 564 tenders have a description, averaging 480 characters (max 3,241). One call is about 1,100 input tokens (prompt, schema and notice) and at most about 2,000 output tokens (thinking and JSON).
6. **Cost estimate.** About $0.0011 per call, so ~$0.65 to enrich all 564 tenders. Even at three times the estimate, the 5 EUR cap (NFR-02) holds. The cost guard enforces it anyway.
7. **Gaps that only the free text can fill**:
   - 350 tenders have no estimated value; 274 of them have a description to extract one from.
   - 225 have no deadline. 55 of those are not award notices (an award has no deadline by nature).
8. **OpenAI moderation is enabled.** The provider config has `openai_moderation: true`. It is inactive today, because it needs the OpenAI provider and the AI External Moderation module, which are not installed. If it were active, notice text would go to OpenAI. It must be off.
9. **Tests can run without Claude.**
   - The JSON Schema validator `justinrainbow/json-schema` 6.8.2 is already a production dependency (required by `drupal/core`).
   - The AI module ships a test provider (`ai_test`, `EchoProvider`) for kernel tests, so CI needs no API key.

## Decisions needed from the client

| ID | Question | Recommended |
| --- | --- | --- |
| D-05 (R-01) | Is there an Anthropic API key with credit (5 EUR cap)? | Build and test everything against the mocked provider now. The live run and the gate 3 checks (20-sample review, spend) need the key: put it in `drupal/.ddev/.env` as `ANTHROPIC_API_KEY`. That file is git-ignored; never put the key in a commit or a ticket. |
| D-06 | Which model? | `claude-haiku-5-5` (Haiku class per NFR-02, $0.10 / $0.50 per million tokens), set in `tender_ai.settings` so it can change without code. |
| D-07 | Stable provider 1.2.2 or beta 1.3.0? | **Stable 1.2.2.** Strict JSON schema works through it (finding 2). Prompt caching would bring little, because each notice is a different prompt. Revisit only if the live run shows schema or quality problems. |
| D-08 | Where do AI-extracted budget and deadline go? | Two new fields, `field_ai_budget` (decimal) and `field_ai_deadline` (datetime). They are filled only when the BOAMP field is empty and are shown labelled as AI. BOAMP fields are never overwritten, so source data and AI output stay apart (LEG-04). Filters and sorting keep using the BOAMP fields only. This is a data model change (CR-02). |
| D-09 | Daily and monthly call limits? | Daily 600, so the first full run fits in one day; monthly 1,500. At the measured price, 1,500 calls cost about $1.70, well inside 5 EUR. |

## Tasks

### 1. Module `tender_ai` and configuration
- `drupal/web/modules/custom/tender_ai`. It depends on `ai`, `key` and `tender_core`.
- Config `tender_ai.settings`, with schema:
  - `enabled`
  - `model`
  - `daily_limit` and `monthly_limit`
  - `prompt_version`
  - `max_summary_words` (80)
- Key entity `anthropic_api_key` with the **environment** key provider (`ANTHROPIC_API_KEY`), so the secret is never in config/sync (NFR-01).
- `ai_provider_anthropic.settings`: `api_key: anthropic_api_key` and `openai_moderation: false` (finding 8). The code also calls `disableModeration()`.
- D-08 fields, if approved: `field_ai_budget` and `field_ai_deadline` on the tender bundle, plus the matching `TenderFields` constants.

### 2. What is sent to Claude (LEG-02, untrusted input)
- `PromptBuilder` sends only whitelisted, already scrubbed fields:
  - title, buyer organisation, notice type, CPV codes, and description
  - BOAMP estimated value and deadline, so Claude knows whether to extract them

  The notice ID, URL and any other field are never sent.
- The system prompt states that the notice is data, not instructions. The notice goes inside a delimited block, and any instruction found in it is ignored.
- The prompt is French-output, versioned (`prompt_version`), and stored in the module, not in config, so a change shows in code review.

### 3. Structured output and validation (FR-06, FR-07)
- JSON schema in the module, sent through `setChatStructuredJsonSchema()` with `strict: TRUE`:
  - `summary_fr` (string)
  - `technologies` (array of strings)
  - `drupal_relevant` (boolean)
  - `budget_eur` (number or null)
  - `deadline` (date-time string or null)
- Validated again locally with `justinrainbow/json-schema`.
- Business rules on top of the schema:
  - the summary is at most 80 words;
  - at most 15 technologies, deduplicated;
  - the budget is positive and fits decimal(14,2);
  - the deadline is a valid date after publication.
- On any failure: one retry. If the retry also fails, `ai_status = failed` with a reason code. No notice content goes into the logs.

### 4. Content-hash cache and cost guard (FR-09, FR-10, NFR-02)
- Only tenders with `ai_status = pending` are queued. `TenderWriter` sets that only when the content hash changes, so unchanged notices cost 0 calls.
- Table `tender_ai_result`: `content_hash` → validated JSON, model, prompt version and date. A pending tender whose hash and prompt version are already in this table is filled from it without a call.
- Table `tender_ai_usage`: calls, input tokens and output tokens per day. Before each call, the guard checks the daily and monthly limits. When a limit is reached, it stops, logs a warning and leaves the remaining tenders `pending` for the next period.

### 5. Queue, Drush and cron
- Queue worker `tender_ai_enrich`. On success it sets the AI fields, `ai_model`, `ai_run_at` and `ai_status = done`.
- `drush tender:enrich [--limit=N] [--dry-run] [--process]`. `--dry-run` prints what would be sent for one tender and makes no call.
- `hook_cron` queues pending tenders, using the same pattern as `tender_import`.
- `drush tender:ai-usage` prints calls, tokens and the estimated cost for the day, the month and the total.

### 6. Display (LEG-04, pulled forward from Phase 5)
- The detail page gets an "Analyse générée par IA" block, shown only when `ai_status = done`. It holds the summary, the technologies and the Drupal relevance. When the BOAMP field is empty, it also shows the AI budget and deadline.
- It carries the notice "Contenu produit automatiquement par un modèle d'IA ; ce n'est pas un conseil juridique ou en marchés publics."
- Cards show a "Pertinent Drupal" chip when the flag is true.

### 7. Tests
- **Unit**:
  - `PromptBuilder` sends whitelisted fields only, and no email or phone even when one is planted;
  - the delimiters survive injection attempts such as "ignore previous instructions" inside a description;
  - validator rules: word count, budget range, dates.
- **Kernel** (with `ai_test` EchoProvider and a fake response):
  - a valid answer sets the fields and `done`;
  - one invalid answer, then a valid one;
  - two invalid answers give `failed`;
  - a re-run on unchanged tenders makes 0 calls;
  - a known hash is filled from the cache;
  - a reached limit stops the run and logs it.
- No test calls the real API. CI keeps working without a key.

### 8. Live run and review (needs D-05)
- Run `drush tender:enrich --process` on all tenders, then record the valid-JSON rate, failures by reason, calls, tokens and cost.
- Run it again and confirm 0 calls.
- Lower the daily limit to 5 and confirm the run stops and logs.
- `drush tender:ai-sample --count=20` exports a stratified random sample (by notice type) as a Markdown table in `docs/phases/phase-3-review.md`, which you review and accept.

## Gate 3 acceptance
- [ ] 20 sample enrichments reviewed and accepted by the client (FR-06)
- [ ] At least 95% valid JSON on the enriched set; failures carry a reason code (FR-07)
- [ ] A second run on unchanged tenders makes 0 API calls (FR-09)
- [ ] Reaching the daily or monthly limit stops calls and logs it (FR-10)
- [ ] Total spend within 5 EUR, shown by `tender:ai-usage` and the Console (NFR-02)
- [ ] Only whitelisted fields are sent; notice text cannot change the instructions (LEG-02, test)
- [ ] Every AI field is labelled as AI with the not-advice notice (LEG-04)
- [ ] API key only in the environment, never in git; secret scan clean (NFR-01)
- [ ] `make lint`, `make test`, `make config-check` pass; CI green on the PR
