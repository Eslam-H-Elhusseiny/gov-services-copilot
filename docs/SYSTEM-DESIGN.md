# Gov Services Copilot — System Design Document

## 1. Purpose and Scope

This document separates the unconstrained target architecture from the time-boxed MVP that will be implemented for the assessment. The target is a teaching/design reference, not a claim that all components exist.

## 2. Part A — Unconstrained Target Architecture

A production-scale version could include:

| Capability         | Target design                                                       | Purpose                                              |
| ------------------ | ------------------------------------------------------------------- | ---------------------------------------------------- |
| Edge/API gateway   | Managed API gateway with WAF and rate limiting                      | Authentication boundary, abuse protection, routing   |
| Identity           | Central identity provider with MFA and managed secrets              | Strong authentication and secret rotation            |
| Application        | Horizontally scalable stateless application services                | Independent scaling of UI/API/workflow               |
| Workflow execution | Durable message broker and worker pool                              | Long-running, retryable workflows                    |
| Relational data    | Managed relational database with backups and point-in-time recovery | Cases, users, audit, configuration                   |
| Vector retrieval   | Managed vector database with snapshots/replicas                     | Semantic retrieval at scale                          |
| Keyword retrieval  | Relational/search service with indexed text                         | Exact phrase and keyword retrieval                   |
| Cache              | Managed cache                                                       | Frequently accessed metadata and rate-limit counters |
| AI providers       | Provider gateway/adapter layer with routing and fallback            | Resilience, model choice, cost control               |
| Observability      | Central logs, traces, metrics, dashboards, alerting                 | End-to-end operations                                |
| CI/CD              | Isolated dev/staging/prod environments with automated promotion     | Repeatable delivery                                  |
| DR/backup          | Tested backup, restore, and disaster-recovery objectives            | Recovery from data/service loss                      |
| Cost management    | Per-user quotas, budgets, model routing, spend alerts               | Prevent uncontrolled AI spend                        |

### Target operational considerations

- Define RPO/RTO and test restore procedures.
- Separate secrets from application configuration and rotate them.
- Apply gateway-level rate limits and payload limits.
- Use durable queues for long-running workflows.
- Scale workers independently from web requests.
- Monitor provider latency, error rate, token usage, and spend.
- Use least-privilege service identities and network boundaries.
- Keep an auditable approval trail for consequential actions.

## 3. Part B — Implemented MVP Design

### 3.1 Selected Stack

| Layer            | MVP choice                                            | Rationale                                                                                                                               |
| ---------------- | ----------------------------------------------------- | --------------------------------------------------------------------------------------------------------------------------------------- |
| Backend          | Laravel 13 / PHP                                      | User's selected stack and integrated web/API framework                                                                                  |
| UI               | Blade + Livewire                                      | Minimal server-driven UI; no separate SPA                                                                                               |
| Authentication   | Laravel Fortify                                       | Authentication backend with custom role authorization                                                                                   |
| Relational store | MySQL                                                 | Cases, users, document metadata, traces, budgets, audit                                                                                 |
| Vector store     | Qdrant                                                | Dense vector retrieval                                                                                                                  |
| Keyword search   | MySQL Full-Text Search                                | Avoid a separate search service in MVP                                                                                                  |
| Queue            | Laravel database queue + dedicated `worker` container | Avoid adding Redis as a required service; separate `worker` service reuses the PHP app image and runs `php artisan queue:work database` |
| Runtime          | Docker Compose                                        | Reproducible setup on another Docker-capable machine                                                                                    |
| AI providers     | Groq and Gemini implemented                           | Two hosted implementations; required capabilities verified                                                                              |
| AI integration   | Application-owned provider contracts (Groq, Gemini)   | Use framework capabilities without leaking SDK types into core layers                                                                   |

### 3.2 Logical Components

- **Presentation:** Blade/Livewire screens, HTTP controllers, SSE endpoint, middleware.
- **Application:** use cases for ingestion, retrieval, case workflow, approval, budget checks, and reporting.
- **Domain:** case/workflow states, typed contracts, approval rules, budget rules, domain errors.
- **Infrastructure:** Eloquent repositories, MySQL, Qdrant adapter, document parsers, provider adapters, queue, trace persistence.

Domain and application code must not depend on Laravel, an LLM SDK, or the Qdrant SDK. External systems are accessed through interfaces owned by the application/core.

### 3.3 Workflow

1. Officer creates a case and submits the citizen's situation.
2. System checks user budget and estimates likely token consumption.
3. Orchestrator creates a Run ID and starts the state machine.
4. Eligibility Identifier retrieves and evaluates supporting evidence.
5. If required information is missing or evidence is ambiguous/conflicting, transition to `NEEDS_INFORMATION` or stop/escalate.
6. Procedure Resolver identifies documented documents, fees, steps, and timelines.
7. Response Drafter produces a structured draft with citations.
8. Officer reviews, rejects, edits, or approves.
9. Backend verifies approval and authorization before invoking the submission side effect.
10. Usage, cost, trace, and audit records remain queryable.

### 3.4 T3 Cost Governor

The MVP must demonstrate all twist behaviors:

- Per-user token budgets with configurable limits and reset period.
- Pre-flight token/cost estimation before workflow execution.
- Budget-aware routing: cheaper configured model for eligible simple steps; stronger model only when policy requires it.
- Hard cut-off when the user's budget is exhausted.
- Persisted spend view for administrators.

Use provider/model pricing configuration with an effective date. Store estimates separately from provider-reported actual usage. If a provider does not return usage, mark it unavailable/estimated rather than fabricating exact usage. Define behavior when a provider does not support a required feature.

### 3.5 Provider Abstraction

One application-owned provider contract must cover completion with structured output, token-level streaming, and tool/function calling. Embeddings are covered by a separate contract. Generation and embedding capabilities are behind separate interfaces: `CompletionProvider` and `EmbeddingProvider`. Groq and Gemini must both be working `CompletionProvider` implementations — neither is assumed to support embeddings. Embedding support is selected and verified independently and may come from a different provider than completion.

Groq and Gemini are implemented as Infrastructure adapters behind the application-owned provider contracts. Do not install multiple SDKs unnecessarily. All provider SDK/HTTP code stays inside Infrastructure adapters; Domain and Application depend only on the interfaces.

At least two working completion implementations are mandatory (Groq and Gemini). Before implementation, verify actual capabilities: text generation, streaming, tool/function calling, structured output, token usage reporting, and embeddings (separately). If a provider lacks a capability, expose the limitation explicitly and define routing/fallback behavior without changing business logic.

### 3.6 Data Stores

**MySQL** stores users, roles, cases, workflow runs, approvals, document metadata/versions, chunk metadata and text as appropriate, budgets, provider pricing configuration, token usage, traces, and audit events.

**Qdrant** stores dense vectors with stable chunk/document identifiers and filterable metadata. MySQL remains the source of truth for relational ownership, document version, and audit state.

Migrations must create relational schema and Qdrant collection setup must be repeatable/documented.

### 3.7 Packaging

`docker compose up` should start the web application, MySQL, Qdrant, and required worker process(es). Provide a seed/ingest command, complete `.env.example`, and no committed secrets. Confirm clean-machine startup before submission.

SSE progress is delivered by polling the `workflow_run_events` table; the SSE controller streams persisted events (sequence, type, payload) and supports `Last-Event-ID` reconnection. It stops after a terminal workflow state.

### 3.8 Real-Time Streaming (SSE)

- Endpoint: `GET /api/workflows/{workflowRun}/stream` (authenticated, owner-only).
- Reconnection: clients send `Last-Event-ID` (or `?last_event_id=`) with the last received sequence; the controller resumes from the next sequence.
- Events are polled from `workflow_run_events` every ~500 ms, up to 120 polls (~60 s). The stream ends when the run reaches a terminal state.
- Event types: `workflow.started`, `agent.started`, `agent.completed`, `workflow.needs_information`, `workflow.failed`, `workflow.cancelled`, `llm.token`, and `workflow.completed`.
- SSE frame format: `id: <sequence>`, `event: <type>`, `data: {"sequence":...,"type":...,"payload":...,"created_at":...}`.
- `llm.token` payload: `{"delta": "..."}`; other payloads are type-specific (for example, `agent.started` carries `agent` and `state`).

### 3.9 HTTP API Authentication (FR-07)

The MVP HTTP API reuses Laravel's existing `web` session guard (cookie-based, `auth` middleware on the `api` route group) rather than stateless token/Sanctum authentication; stateless token auth is deferred to a later iteration.

## 4. Gap Table — Target vs MVP

Status values reflect the actual implementation and evidence.

| Target component               | MVP implementation                            | Why deferred / limitation                     | Interim mitigation                                          | Effort/cost to close                          |
| ------------------------------ | --------------------------------------------- | --------------------------------------------- | ----------------------------------------------------------- | --------------------------------------------- |
| Managed API gateway/WAF        | Not planned for local MVP                     | Time and no production deployment requirement | Laravel middleware, validation, throttling                  | Estimate after deployment target selected     |
| Managed secrets manager        | Not included                                  | Local Docker assessment scope                 | `.env` outside Git; document production secret-manager need | Environment-dependent                         |
| Durable broker                 | Database queue                                | Fewer moving parts                            | Worker container; bounded retries                           | Replace queue driver and provision broker     |
| Autoscaling                    | Not included                                  | No production load target                     | Single Compose deployment                                   | Requires deployment platform and load testing |
| Managed relational DB          | MySQL container                               | Portable local demo                           | Backups/export instructions                                 | Provision managed DB and test restore         |
| Managed vector DB              | Qdrant container                              | Portable local demo                           | Persistent Docker volume and backup notes                   | Managed Qdrant plan/hosting                   |
| Distributed cache              | Not included                                  | Avoid extra service                           | DB-backed mechanisms where sufficient                       | Add only after measured need                  |
| Central observability platform | MySQL custom trace store + structured logs    | Small MVP footprint                           | Correlation IDs and inspectable run records                 | Add OTel collector/backend and dashboards     |
| Multi-environment CI/CD        | GitHub Actions CI; deployment may be deferred | 12-day constraint                             | Green CI and documented manual release                      | Add staging/prod environments                 |
| DR/automated restore           | Basic backup/restore instructions             | No production SLA                             | Document manual backup and restore                          | Define RPO/RTO and automate                   |
| Advanced spend analytics       | Basic admin spend view                        | Scope control                                 | Per-user/run/provider/model totals                          | Add alerts and trend dashboards               |

## 5. Significant Decisions and Alternatives

See `docs/adr/` for the required Architecture Decision Records:

- ADR-001: Chunking and hybrid retrieval.
- ADR-002: State machine orchestration.
- ADR-003: Qdrant as vector store.
- ADR-004: Cost Governor design.

Additional decisions to record if implementation materially changes: provider selection, queue driver, trace storage, and SSE/cancellation implementation.

## 6. Known Risks and Honest Trade-offs

- Free-tier limits and provider capabilities can change; test and record the date/configuration used.
- Token accounting may be exact only when providers report usage. Estimated values must be labeled.
- Provider cancellation may not be supported for every in-flight request. Backend cancellation must still prevent late results from advancing the workflow.
- MySQL custom tracing is inspectable but is not a substitute for a full distributed observability platform.
- A single Compose deployment is for assessment portability, not a claim of high availability.
- Synthetic government documents must be clearly labeled as fictional and must not be presented as real Egyptian law.
- Synthetic document chunk metadata can lag behind the chunk text; a displayed section title may not appear in the chunk text. For example, the synthetic Birth Registration document produced a block with section `2. Eligibility` whose text does not contain that heading.

### Observability & Cost Monitoring (FR-09)

**Correlation ID.** A correlation ID (`GSC-CORR-…`) is generated once per workflow run in `SubmitConsultation` and stored in `workflow_runs.correlation_id` (the source of truth). `WorkflowOrchestrator` reads it at the start of `run()`/`resume()` and threads it through the agents into every `LlmRequest.correlationId`; `LlmProviderManager` preserves it across provider retries and fallback (`withModel`). Run-scoped API responses return an `X-Correlation-Id` header, and the Workflow Execution Trace UI displays it.

**Token vs cost ledgers.** Two separate ledgers with distinct responsibilities: `workflow_token_usages` is the budget/reservation ledger (reserved/actual tokens per attempt, used by the Cost Governor for hard cut-off); `llm_calls` is the per-provider-invocation trace and cost ledger (one row per actual provider call: provider, model, agent/step, tokens, unit prices, cost, duration, status). Budget consumption is never recomputed from `llm_calls`, so there is no double counting.

**Model pricing & effective-date selection.** `model_pricing` stores verified provider prices (USD per 1,000 tokens) with `effective_from`/`effective_to`. `ModelPricingSeeder` seeds the exact configured models (Groq `openai/gpt-oss-120b`, `openai/gpt-oss-20b`, `qwen/qwen3.8-27b`; Gemini `gemini-3.5-flash-lite`) from official provider pricing pages (verified 2026-12-03); it is idempotent and preserves historical periods (keyed by provider + model + effective_from). `EloquentTraceStore` selects the price effective on the call date (`effective_from <= callDate AND (effective_to IS NULL OR effective_to >= callDate)`); it never uses a future price.

**Missing usage / pricing behavior.** When a provider omits token usage, `llm_calls` tokens and `cost` are stored as `null` (never fabricated zero). When no `model_pricing` row is effective on the call date, the call is **skipped from `llm_calls`** (logged) because the current schema requires a valid `model_pricing` foreign key; cost is not fabricated. Trace persistence is best-effort and never breaks workflow execution.

**Trace UI.** The existing Workflow Execution Trace (`run-trace.blade.php`) shows, per LLM call: provider, model, agent (when present), input/output tokens, cost and currency, duration, and status; missing values show `N/A`. A total LLM cost is shown only when all call costs are present and in a single currency; otherwise the total is marked unavailable. Trace data is server-side scoped to the authenticated officer/admin.

**Health & readiness.** `GET /up` is the liveness endpoint (unchanged). `GET /api/ready` is a public readiness endpoint that checks MySQL connectivity and Qdrant readiness (`VectorIndex::isReady()`), returning `200 {"status":"ok","checks":{"mysql":true,"qdrant":true}}` when healthy or `503` with per-dependency booleans when any dependency is unavailable. It exposes no credentials, connection strings, or exception details.
