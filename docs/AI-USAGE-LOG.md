# AI Usage Log

This document records significant uses of AI tools during the development of Gov Services Copilot. It promotes transparency, accountability, and human verification of AI-generated work.

## 1. AI Tools Used

| Tool               | Purpose                                                                                                                                          |
| ------------------ | ------------------------------------------------------------------------------------------------------------------------------------------------ |
| ChatGPT            | Requirements analysis, architecture discussions, implementation planning, code review assistance, debugging guidance, and documentation support. |
| Google Antigravity | AI-assisted implementation, code generation, project scaffolding, and debugging.                                                                 |
| Kilo Code          | Technical reviews, repository analysis, documentation assistance, and implementation guidance.                                                   |

## 2. Usage Records

### Entry 1 — Project Planning & Requirements

- **Area:** Business Requirements and Project Scope
- **Tool:** ChatGPT
- **Delegated Work:** Discussed the assessment requirements, explored possible project directions, identified functional requirements, and evaluated the initial project scope.
- **Human Contribution:** Re-read the original assessment, clarified the intended users, challenged assumptions, and made the final scope decisions.
- **Human Review:** Reviewed the proposed requirements and approved the final direction based on the actual assessment rather than accepting the initial AI interpretation.

### Entry 2 — System Design & Architecture

- **Area:** System Architecture
- **Tool:** ChatGPT
- **Delegated Work:** Assisted in evaluating architectural approaches, technology choices, component responsibilities, and implementation alternatives.
- **Human Contribution:** Selected the approaches to retain, rejected unnecessary complexity, and made the final architectural decisions.
- **Human Review:** Reviewed the proposed decisions and documented the accepted architecture.

### Entry 3 — Project Documentation

- **Area:** Documentation
- **Tool:** ChatGPT
- **Delegated Work:** Assisted in drafting and organizing the BRD, System Design, Architecture, Security, Evaluation, and development workflow documents.
- **Human Contribution:** Supplied project decisions, clarified requirements, corrected inaccurate assumptions, and reviewed the content.
- **Human Review:** Compared the documentation with the assessment and the actual implementation. AI-generated descriptions were not treated as proof that a feature had been implemented.

### Entry 4 — Initial Project Scaffolding

- **Area:** Infrastructure
- **Tool:** Google Antigravity
- **Delegated Work:** Assisted in generating the Laravel application structure, Docker configuration, environment templates, and initial development setup.
- **Human Contribution:** Prepared the development environment, configured the required tools, and reviewed the generated project structure.
- **Human Review:** Verified Docker commands, application startup, and initial automated tests.

### Entry 5 — Architecture & Design Review

- **Area:** Technical Design Review
- **Tool:** Kilo Code
- **Delegated Work:** Assisted in reviewing architecture and design documents, identifying inconsistencies, and evaluating technical decisions against the project requirements.
- **Human Contribution:** Evaluated the findings, challenged recommendations, and decided which changes were appropriate.
- **Human Review:** Accepted or rejected recommendations rather than applying them automatically.

### Entry 6 — Functional Requirements Refinement

- **Area:** Application Requirements
- **Tool:** ChatGPT
- **Delegated Work:** Assisted in breaking down functional requirements into implementation decisions, including ingestion, retrieval, multi-agent orchestration, workflow execution, authentication, real-time communication, and observability.
- **Human Contribution:** Discussed alternatives, prioritized mandatory requirements, rejected unnecessary complexity, and approved the final MVP scope.
- **Human Review:** Checked that the selected requirements remained aligned with the original ITI assignment.

### Entry 7 — AI-Assisted Application Implementation

- **Area:** Backend and Application Development
- **Tool:** Google Antigravity
- **Delegated Work:** Assisted with implementing the Laravel application and its main components, following the agreed architecture and functional requirements.
- **Human Contribution:** Defined the intended behavior, supplied implementation constraints, reviewed generated code, and made decisions about accepting or changing proposed implementations.
- **Human Review:** Examined generated files and used automated checks and application behavior to verify changes.

### Entry 8 — RAG and Document Processing

- **Area:** Document Ingestion and Retrieval
- **Tool:** Kilo Code / ChatGPT
- **Delegated Work:** Assisted with implementation guidance and review of document-processing stages, chunking, metadata, embeddings, vector retrieval, and evidence-based answer generation.
- **Human Contribution:** Defined the expected evidence-grounding behavior and manually inspected retrieved references and citations using synthetic government-service documents.
- **Human Review:** Compared retrieved chunk content with displayed citations and generated claims. A citation label alone was not considered sufficient evidence.

### Entry 9 — Multi-Agent Workflow and Orchestration

- **Area:** AI Agents and Workflow Execution
- **Tool:** Google Antigravity / ChatGPT
- **Delegated Work:** Assisted with implementing and reviewing specialised agent responsibilities, orchestration, workflow state transitions, tool interactions, fallback behavior, and the human approval process.
- **Human Contribution:** Selected the Orchestrator and State Machine approaches, defined the expected workflow behavior, and emphasized that unsupported eligibility or entitlement conclusions must not be presented as facts.
- **Human Review:** Reviewed agent responsibilities and execution flow, with particular attention to uncertainty, evidence, and human approval.

### Entry 10 — Real-Time Streaming

- **Area:** Real-Time Communication
- **Tool:** Google Antigravity / ChatGPT / Kilo Code
- **Delegated Work:** Assisted with reviewing and implementing provider streaming support, server-sent events, agent progress events, cancellation handling, and frontend integration.
- **Human Contribution:** Defined the expected user experience and reviewed the relationship between the backend workflow and frontend streaming behavior.
- **Human Review:** Verified the working streaming behavior in the application and reviewed the handling of progress and terminal events.

### Entry 11 — Observability and Cost Monitoring

- **Area:** Monitoring and Usage Accounting
- **Tool:** Kilo Code / ChatGPT
- **Delegated Work:** Assisted with implementing and reviewing correlation IDs, workflow tracing, token usage tracking, cost calculations, model pricing configuration, and readiness checks.
- **Human Contribution:** Reviewed the expected monitoring behavior and checked that the implementation addressed the relevant assessment requirements.
- **Human Review:** Reviewed the persistence and reporting of execution and usage information.

### Entry 12 — Testing and Code Quality

- **Area:** Quality Assurance
- **Tool:** Kilo Code / ChatGPT
- **Delegated Work:** Assisted with test planning, debugging, test coverage improvements, and code-quality checks.
- **Human Contribution:** Reviewed test failures, evaluated proposed fixes, and decided when additional verification was necessary.
- **Human Review:** Used PHPUnit for automated testing and Laravel Pint for PHP code formatting. Tests were configured to use SQLite in-memory rather than the development MySQL database.

### Entry 13 — Final Documentation Review

- **Area:** Project Documentation and Submission Preparation
- **Tool:** Kilo Code / ChatGPT
- **Delegated Work:** Assisted in reviewing the README and project documentation against the actual implementation and the original assessment requirements.
- **Human Contribution:** Required documentation changes to preserve existing styles and structure and challenged statements that were not supported by the implementation.
- **Human Review:** Checked that documented functionality reflects implemented behavior rather than planned features.

## 3. Delegation and Human Authorship

AI tools contributed to the development process, but the project was not intended to be a blind AI-generated submission.

| Activity                | AI Contribution                                                    | Human Responsibility                                                                                |
| ----------------------- | ------------------------------------------------------------------ | --------------------------------------------------------------------------------------------------- |
| Requirements analysis   | Explored and organized requirements and alternatives.              | Read the original assessment, clarified the target users, and approved the final scope.             |
| Architecture            | Suggested patterns, components, and technology choices.            | Selected the architecture and rejected unnecessary complexity.                                      |
| Documentation           | Assisted with drafting, organizing, and reviewing documents.       | Supplied project-specific decisions, corrected assumptions, and reviewed accuracy.                  |
| Application development | Generated and modified code through the development tools.         | Defined expected behavior, reviewed changes, and verified the application.                          |
| Testing                 | Assisted with test planning, debugging, and interpreting failures. | Reviewed results and remained responsible for deciding whether the implementation was acceptable.   |
| Security and evaluation | Helped identify risks and assessment requirements.                 | Reviewed the implications and remained responsible for the final security and evaluation decisions. |

The project owner retained responsibility for the requirements, final architectural decisions, feature acceptance, and verification. AI-generated code and documentation were treated as work requiring review, not as automatically correct deliverables.

## 4. Known AI Mistakes and Misleading Recommendations

The following examples record actual issues or limitations encountered during development. Where the exact source of an issue was not established, it is not attributed to a specific tool.

### 4.1 Incorrect Initial Understanding of the Target User

- **Tool:** ChatGPT
- **Issue:** Early project discussions explored a citizen-facing chatbot concept, where citizens would directly ask the system about government services.
- **Why It Was Misleading:** The intended system was for government service officers and experts. The officer should enter and assess the citizen's situation, then use the system to obtain evidence-backed guidance.
- **Correction:** Revisited the original assessment wording and changed the product direction to an officer-facing Government Services Copilot.
- **Verification:** Compared the revised user roles and workflow with the assigned D4 government-services variant.
- **Lesson:** AI-generated interpretations of an assignment must be checked against the original source. A plausible product idea is not necessarily the product the assessment requests.

### 4.2 Overengineering Recommendations

- **Tool:** Primarily ChatGPT, with AI-assisted design discussions.
- **Issue:** Some recommendations introduced additional infrastructure, services, or implementation complexity beyond what was necessary for the agreed MVP.
- **Why It Was Misleading:** Following every technically reasonable suggestion would have increased development time and made the project harder to understand and demonstrate.
- **Correction:** Evaluated each recommendation against the mandatory requirements, available time, and implementation complexity. Unnecessary components were rejected or deferred.
- **Verification:** Revisited the scope and functional requirements before accepting implementation decisions.
- **Lesson:** A technically sophisticated architecture is not automatically the right architecture. AI recommendations must be evaluated against actual constraints.

### 4.3 RAG Citation and Metadata Inconsistency

- **Tool:** AI-assisted implementation and review; the exact source of the defect was not established.
- **Issue:** During a synthetic Birth Registration scenario, some displayed citation section labels did not appear to match the actual retrieved chunk content.
- **Why It Was Misleading:** A generated answer could appear properly cited while the displayed section reference did not accurately describe the retrieved content.
- **Correction / Follow-up:** Manually inspected the retrieved chunks and compared their labels and content with the generated answer. Recorded the discrepancy for investigation across document extraction, section detection, chunking, metadata persistence, retrieval, and citation rendering.
- **Verification:** Compared the displayed references against the actual retrieved chunk text. The exact root cause was not confirmed at the time of recording.
- **Lesson:** Citation identifiers and section labels are not proof of groundedness. The cited content must actually support the associated claim.

### 4.4 Documentation and Implementation Drift

- **Tool:** ChatGPT / Kilo Code
- **Issue:** AI-assisted documentation can describe intended or planned functionality as if it were already implemented.
- **Why It Was Misleading:** A well-written README or architecture document can create a false impression of completeness even when the corresponding code or behavior is missing.
- **Correction:** Required documentation updates to use the actual repository implementation as the source of truth.
- **Verification:** Compared documented functionality with application code, routes, migrations, configuration, tests, and observed application behavior where applicable.
- **Lesson:** Documentation must describe what exists, not what an AI tool assumes or what the project intends to build.

### 4.5 Generated Changes Were Not Always Ready to Accept

- **Tool:** AI-assisted implementation; exact attribution to Antigravity or Kilo Code was not established for every affected change.
- **Issue:** Some generated changes required additional review or correction before they could be accepted. During UI refinement, a section-order change had to be reverted after it caused an issue.
- **Why It Was Misleading:** A generated change or an AI report of successful implementation does not guarantee that the complete application still behaves correctly.
- **Correction:** Reviewed the affected behavior and reverted the problematic section-order change rather than retaining an unverified modification.
- **Verification:** Checked the resulting application behavior and relevant tests where applicable.
- **Lesson:** Review the complete affected workflow after a generated change, not just the modified file or the tool's success message.

### 4.6 Tool Recommendations Needed Independent Evaluation

- **Tool:** ChatGPT / Kilo Code / Google Antigravity
- **Issue:** AI tools can suggest implementation approaches that are technically plausible but do not match the project's existing decisions, scope, or actual repository state.
- **Correction:** Treated suggestions as alternatives to evaluate, not instructions to follow automatically.
- **Verification:** Compared recommendations with the agreed requirements, existing implementation, and actual test or application results.
- **Lesson:** The developer must understand why a change is needed and what it affects before accepting it.

## 5. Human Responsibility

AI tools are used as development assistants, not as substitutes for engineering judgment.

The project owner is responsible for:

- Reading and understanding the original assessment requirements.
- Reviewing AI-generated code and documentation.
- Understanding and validating architectural decisions.
- Deciding what work to delegate and what changes to accept.
- Running tests and verifying implementation behavior.
- Checking security implications before accepting generated code.
- Evaluating AI recommendations and rejecting unnecessary complexity.
- Ensuring that citations and generated answers are supported by the actual document corpus.
- Distinguishing implemented functionality from planned or deferred functionality.
- Ensuring that the final implementation satisfies the assessment requirements.

The ability to identify misleading AI output, investigate its impact, correct it, and explain the verification process is considered an important part of the development work.

## 6. Ongoing Updates

This log will be updated throughout development to record significant AI-assisted implementation, debugging, testing, and documentation activities.

For future entries, the project owner should record:

- What work was delegated to an AI tool.
- What decisions, requirements, or implementation work were completed personally.
- Any incorrect, misleading, incomplete, or overcomplicated AI output.
- How the issue was identified, corrected, and verified.
- Any remaining uncertainty or known limitation.

AI-generated changes are not considered complete until they have been reviewed and appropriately verified. A successful tool response is not, by itself, evidence of a correct implementation.
