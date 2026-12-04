# Gov Services Copilot

**AI-assisted decision support for government service officers.**

Gov Services Copilot helps government service officers understand citizen situations, identify relevant government services, verify documented eligibility conditions, retrieve procedural requirements, and draft evidence-based official responses.

The system uses Retrieval-Augmented Generation (RAG) and a multi-agent workflow to provide traceable guidance grounded in an approved knowledge corpus. A government officer remains responsible for reviewing and approving every official response.

## What It Does

1. **Citizen Case Submission:** An officer enters the citizen's situation and inquiry.
2. **Evidence Retrieval:** The system retrieves relevant regulations and procedural information with source citations.
3. **Eligibility Identification:** The Eligibility Identifier analyzes documented service and eligibility conditions.
4. **Procedure Resolution:** The Procedure Resolver identifies documented requirements, fees, processing steps, and timelines.
5. **Response Drafting:** The Response Drafter prepares an evidence-based official response.
6. **Human Approval:** The officer reviews the draft and can approve, reject, or edit and approve it.
7. **Run Observability:** Workflow execution history, agent activity, token consumption, and AI costs can be inspected.

**MVP Boundary:** Citizens do not log in to the system. Government officers enter citizen situations on their behalf.

## Architecture and Technology Stack

| Component           | Technology                                          |
| ------------------- | --------------------------------------------------- |
| Backend             | PHP / Laravel 13                                    |
| Frontend            | Blade / Livewire                                    |
| Authentication      | Laravel Fortify                                     |
| Relational Database | MySQL                                               |
| Vector Database     | Qdrant                                              |
| AI Integration      | Application-owned provider contracts (Groq, Gemini) |
| AI Providers        | Groq and Google Gemini                              |
| Containerization    | Docker Compose                                      |
| Testing             | PHPUnit                                             |

The application follows Clean Architecture principles, separating business logic from framework-specific and external service integrations.

See [System Design](docs/SYSTEM-DESIGN.md) and [Architecture](docs/ARCHITECTURE.md) for further details.

## Key Endpoints

- `GET /up` — liveness probe.
- `GET /api/ready` — public readiness probe (checks MySQL and Qdrant).
- `POST /api/retrieval/search` — hybrid retrieval search (authenticated).
- `GET /api/budget/summary` — admin spend summary (authenticated).
- `GET /api/cases`, `POST /api/cases`, `GET /api/cases/{case}`, `DELETE /api/cases/{case}` — case CRUD (authenticated).
- `GET /api/workflow-runs/{run}`, `POST /api/workflow-runs/{run}/approve`, `POST /api/workflow-runs/{run}/edit-and-approve`, `POST /api/workflow-runs/{run}/reject` — run inspection and decisions.
- `GET /api/documents`, `GET /api/documents/{document}/status` — document listing and status (authenticated).
- `GET /api/workflows/{run}/stream` — SSE stream for a run (authenticated, owner only).
- `POST /api/workflows/{run}/start` and `POST /api/workflows/{run}/cancel` — start/cancel a run (authenticated, owner only).

## Core Capabilities

### Document Ingestion

The ingestion pipeline supports:

- PDF and DOCX documents.
- Document extraction, cleaning, chunking, embedding, and indexing.
- Document and chunk metadata, including source, section, page, and version.
- Duplicate detection using document hashes.
- Idempotent document processing.
- Processing status and failure reporting.

### Grounded Retrieval

The retrieval pipeline provides:

- Hybrid retrieval combining semantic vector search and keyword search.
- Reciprocal Rank Fusion (RRF) for combining retrieval results.
- Relevant metadata filtering.
- Source citations traceable to exact document chunks.
- Refusal or clarification when evidence is insufficient, ambiguous, or conflicting.

### Multi-Agent Workflow

The workflow is coordinated by a State Machine Orchestrator and consists of three specialized agents:

- **Eligibility Identifier:** Identifies potentially applicable services and documented eligibility conditions.
- **Procedure Resolver:** Resolves documented requirements, fees, steps, and processing timelines.
- **Response Drafter:** Generates a structured official response supported by retrieved evidence.

### Real-Time Streaming and Cancellation

- Live workflow progress is delivered through Server-Sent Events (SSE) at `GET /api/workflows/{run}/stream`, with `Last-Event-ID` reconnection support.
- Workflow lifecycle, agent, and terminal events are persisted and streamed as JSON payloads with a sequence number.
- LLM tokens are streamed to the UI via `llm.token` events while the Response Drafter is generating.
- Officers can cancel an active run; backend cancellation prevents later steps and submission.
- A broken browser connection does not erase run state; status can be retrieved by Run ID.

### Human Approval

The approval workflow includes:

- Officer review before final submission.
- Approve, reject, and edit-and-approve actions.
- Recorded approval decisions and audit history.
- No consequential submission without explicit authorization.

### Cost Governance and Observability

The MVP focuses on practical cost controls and execution visibility:

- Per-user token budgets.
- Pre-execution token and cost estimation.
- Budget-aware selection between configured AI providers.
- Configurable execution limits and hard budget cut-offs.
- Workflow traces with correlation IDs.
- Token and cost tracking for AI requests, including provider and model information.

## Prerequisites

- Docker Desktop or Docker Engine with Docker Compose support.
- Git.
- API credentials for the configured hosted AI provider.

The application is designed to run through Docker Compose without requiring PHP, Composer, MySQL, or Qdrant to be installed directly on the host machine.

## Getting Started

### 1. Clone the Repository

```bash
git clone <repository-url>
cd gov-services-copilot
```

### 2. Configure Environment Variables

Create your local environment file:

```bash
cp .env.example .env
```

On Windows PowerShell:

```powershell
Copy-Item .env.example .env
```

Configure the required application, database, vector database, and AI provider settings in `.env`.

| Variable                                                                                                | Purpose                        | Required       |
| ------------------------------------------------------------------------------------------------------- | ------------------------------ | -------------- |
| `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`                                       | MySQL connection               | Yes            |
| `QDRANT_URL`, `QDRANT_COLLECTION`                                                                       | Qdrant endpoint and collection | Yes            |
| `GROQ_API_KEY`, `GEMINI_API_KEY`, `EMBEDDING_API_KEY`                                                   | Hosted AI provider credentials | Conditional    |
| `SEED_ADMIN_EMAIL`, `SEED_ADMIN_PASSWORD`, `SEED_OFFICER_EMAIL`, `SEED_OFFICER_PASSWORD`                | Demo accounts                  | Defaults exist |
| `DEFAULT_USER_TOKEN_BUDGET`, `WORKFLOW_MAX_ITERATIONS`, `WORKFLOW_STEP_TIMEOUT`, `WORKFLOW_MAX_RETRIES` | Budget and workflow limits     | Defaults exist |
| `DOCUMENT_CHUNK_SIZE`, `DOCUMENT_CHUNK_OVERLAP`                                                         | Document chunking              | Defaults exist |

See `.env.example` for the complete list.

Never commit `.env` or expose API credentials in the repository.

### 3. Start the Application

```bash
docker compose up --build -d
```

The `worker` service runs `php artisan queue:work database --sleep=3 --tries=3 --backoff=10`.

### 4. Initialize the Application

Generate the application key and run database migrations:

```bash
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate --seed
```

### 5. Prepare the Knowledge Base

Upload the provided sample government documents through the admin workspace; document ingestion runs as a database queue job, producing searchable chunks in MySQL and Qdrant.

### 6. Access the Application

Open the application through its configured local URL and sign in using the available administrator or officer account.

Refer to the setup instructions and environment configuration for any additional initialization steps.

## Authentication and Roles

The system uses Laravel Fortify for authentication. Two roles are available:

| Role        | Can Do                                                                 | Cannot Do                              |
| ----------- | ---------------------------------------------------------------------- | -------------------------------------- |
| **Officer** | Create consultations, view own cases, approve/reject own workflow runs | View any case, create/manage documents |
| **Admin**   | View any case, view/create/archive documents                           | Create consultations                   |

### Demo Accounts

Running `php artisan migrate --seed` creates two demo accounts:

| Role    | Email                 | Password (default) |
| ------- | --------------------- | ------------------ |
| Admin   | `admin@example.com`   | `admin-password`   |
| Officer | `officer@example.com` | `officer-password` |

Override credentials via environment variables:

```
SEED_ADMIN_EMAIL=admin@example.com
SEED_ADMIN_PASSWORD=admin-password
SEED_OFFICER_EMAIL=officer@example.com
SEED_OFFICER_PASSWORD=officer-password
```

Existing users are never overwritten when the seeder is rerun — passwords and roles are preserved.

Sign in through the login page at `/login` using either demo account.

### Server-Side Authorization

All authorization is enforced server-side via Laravel Gate policies (`CopilotPolicy`, `DocumentPolicy`). UI visibility never substitutes for a backend permission check. Unauthorized requests are rejected with a 403 response.

## AI Providers

The system uses a provider abstraction to separate application logic from individual AI providers.

Hosted providers:

- **Groq:** Hosted language model inference.
- **Google Gemini:** Alternative hosted AI provider.

Provider selection is configurable independently of application business logic.

Provider capabilities, model availability, rate limits, streaming, tool calling, embeddings, and usage reporting are implemented and covered by tests where applicable; unsupported capabilities are documented.

API credentials must be supplied through environment variables and must never be committed to source control. Free-tier API keys are available from the Groq and Google Gemini provider documentation.

A local-model option is not currently available in the MVP; the only supported AI backends are the hosted providers listed above.

## Testing and Evaluation

The project includes an evaluation plan that measures retrieval quality, answer reliability, and refusal behavior.

The evaluation dataset includes:

- At least 25 golden question-and-answer cases.
- At least 5 adversarial cases.

Evaluation metrics include:

- Retrieval hit rate.
- Answer groundedness.
- Citation correctness.
- Refusal correctness.
- Handling of ambiguous and conflicting information.
- Resistance to prompt injection and out-of-corpus questions.

Automated tests cover domain and application logic, document ingestion, retrieval integration, and agent/tool contracts.

Run the suite with `composer test` (or `docker compose exec app php artisan test`).

See [Evaluation](docs/EVALUATION.md) for the evaluation methodology and baseline results.

## Security

Security is considered throughout the application design and implementation.

The security controls include:

- Role-based access control.
- Server-side authorization and resource ownership checks.
- Validated document uploads.
- Prompt injection defenses.
- Strict tool permissions and structured tool arguments.
- Human approval for consequential actions.
- API usage limits and token budgets.
- Secure environment configuration and secret management.
- Audit logging without exposing sensitive credentials.

See [Security](docs/SECURITY.md) for security requirements, threat mapping, and implementation status.

## 5-Minute Demonstration

1. Start the stack with `docker compose up --build -d`.
2. Configure `.env` with the required database, Qdrant, and AI provider settings.
3. Generate the app key and seed demo accounts: `docker compose exec app php artisan key:generate && docker compose exec app php artisan migrate --seed`.
4. Sign in as `admin@example.com` / `admin-password`.
5. Upload a synthetic PDF or DOCX through the admin workspace; document ingestion runs as a queue job.
6. Sign in as `officer@example.com` / `officer-password`, enter a citizen situation, and start a workflow.
7. Watch live SSE progress and token streaming in the browser, then review the final response, citations, and approval gate.

## Known Limitations

- Synthetic document section metadata can lag behind the chunk text; a displayed section title may not appear in the chunk text (for example, the synthetic Birth Registration document has a block with section `2. Eligibility` whose text does not contain that heading).
- Provider cancellation support is best-effort; backend cancellation still prevents later steps and submission.

## Troubleshooting

- **Application does not start:** Ensure Docker and Docker Compose are running. Check that `docker compose ps` shows the `mysql` and `qdrant` services healthy.
- **Login fails:** Use the seeded demo accounts listed under [Authentication and Roles](#authentication-and-roles). Override credentials via the `SEED_ADMIN_PASSWORD` and `SEED_OFFICER_PASSWORD` environment variables.
- **Document ingestion fails:** Confirm the file is a PDF or DOCX and within the size limit. Check the document processing status in the admin workspace.
- **Retrieval returns no results:** Upload a synthetic document through the admin workspace, then retry the retrieval query.

## Documentation

| Document                                     | Description                                                               |
| -------------------------------------------- | ------------------------------------------------------------------------- |
| [Business Requirements](docs/BRD.md)         | Business context, stakeholders, objectives, and functional requirements.  |
| [System Design](docs/SYSTEM-DESIGN.md)       | Target architecture, MVP scope, implementation decisions, and trade-offs. |
| [Architecture](docs/ARCHITECTURE.md)         | System components, workflows, data flow, and architectural decisions.     |
| [Security](docs/SECURITY.md)                 | Security requirements, threats, and implementation status.                |
| [Evaluation](docs/EVALUATION.md)             | Evaluation dataset, methodology, metrics, and actual results.             |
| [Agentic Workflow](docs/AGENTIC-WORKFLOW.md) | AI-assisted development workflow and practices.                           |
| [AI Usage Log](docs/AI-USAGE-LOG.md)         | Record of AI assistance, verification, and lessons learned.               |

## Teaching Materials

The project includes a postgraduate teaching package containing:

- A technical teaching presentation.
- A practical lab sheet.
- Lab solutions and answer key.
- Learning outcomes and assessment mapping.
- Common trainee mistakes and recommended corrections.

## Demonstration Videos

The project deliverables include two demonstration recordings:

- **Product Demonstration:** A walkthrough of the implemented system and its main workflow.
- **Teaching Demonstration:** A technical teaching session demonstrating the ability to explain and teach the selected topic.

Access the teaching materials and demonstration videos through the [Gov Services Copilot Teaching Package](https://drive.google.com/drive/u/1/folders/1D7HeQXoM7EpfyBTUyyJ-gIzupr3xqzgA)

Individual video links are not provided in the repository.

## License and Attribution

See [LICENSE](LICENSE) for licensing information.

Third-party libraries, tools, templates, and external assets are acknowledged where applicable.

The initial application scaffold is generated using the official Laravel application skeleton through Composer and customized for this project.
