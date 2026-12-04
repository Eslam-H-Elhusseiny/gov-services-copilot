<?php

namespace App\Application\Copilot\Agents;

use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Retrieval\RetrievedChunk;

/**
 * FR-04 Agent 1: Evidence-driven eligibility assessment.
 *
 * Determines whether the citizen's situation provides enough facts to assess
 * the applicable service requirements. Requirements are derived from the
 * retrieved regulatory evidence, not from hard-coded service conditions.
 */
final class EligibilityIdentifierAgent
{
    private const SYSTEM_PROMPT = <<<'TXT'
You are a government services eligibility assessor. You are given regulatory evidence and a citizen's situation.

First, classify the intent:
- GENERAL INFORMATIONAL / PROCEDURAL question (asking how a process works, who issues a document, what is required in general, how a situation type is handled). Return {"sufficient": true, "missing": []} and do NOT request citizen-specific information.
- CITIZEN-SPECIFIC eligibility or registration request (asking whether a particular person/child/case qualifies or can be registered). Only then identify which citizen-specific facts or documents required by the regulations are missing, unknown, ambiguous, or unconfirmed.

Rules:
- Derive requirements ONLY from the supplied regulatory evidence.
- Do not invent requirements, fees, timelines, or documents not present in the evidence.
- Distinguish explicit requirements from optional recommendations or procedural notes; only treat explicit requirements as mandatory.
- Never assume a missing fact is true.
- If all required facts are sufficiently established, sufficient=true and missing=[].
- Return ONLY a JSON object: {"sufficient": bool, "missing": [list of focused clarification questions]}.
TXT;

    public function __construct(
        private LlmProviderManager $llm,
        private string $defaultModel,
    ) {}

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     * @return array{sufficient: bool, missing: list<string>}
     */
    public function analyze(string $question, array $chunks = [], int $userId = 0, int $workflowRunId = 0, ?string $correlationId = null): array
    {
        $trimmed = trim($question);

        if ($trimmed === '' || mb_strlen($trimmed) < 5) {
            return [
                'sufficient' => false,
                'missing' => ['Please describe the citizen service or situation in more detail.'],
            ];
        }

        $evidenceLines = [];

        foreach (array_values($chunks) as $index => $chunk) {
            $num = $index + 1;
            $evidenceLines[] = "[{$num}] ({$chunk->filename}): {$chunk->content}";
        }

        $evidenceBlock = $evidenceLines === [] ? '(no regulatory evidence retrieved)' : implode("\n", $evidenceLines);

        $userPrompt = "Regulatory evidence:\n{$evidenceBlock}\n\nCitizen situation:\n{$question}\n\nIdentify any missing required information.";

        $request = new LlmRequest(
            messages: [
                new LlmMessage('system', self::SYSTEM_PROMPT),
                new LlmMessage('user', $userPrompt),
            ],
            model: $this->defaultModel,
            temperature: 0.0,
            maxTokens: 512,
            userId: $userId > 0 ? $userId : null,
            workflowRunId: $workflowRunId > 0 ? $workflowRunId : null,
            step: 'eligibility_identifier',
            attemptNumber: 1,
            correlationId: $correlationId,
        );

        try {
            $response = $this->llm->generate($request);
        } catch (BudgetExceededException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new \RuntimeException('Eligibility assessment failed: '.$e->getMessage(), 0, $e);
        }

        $decoded = $this->decode($response->text);

        if ($decoded === null) {
            throw new \RuntimeException('Eligibility assessment returned invalid JSON.');
        }

        $sufficient = (bool) ($decoded['sufficient'] ?? false);
        $missing = [];

        foreach ((array) ($decoded['missing'] ?? []) as $item) {
            if (is_string($item) && trim($item) !== '') {
                $missing[] = trim($item);
            }
        }

        if ($sufficient && $missing !== []) {
            $sufficient = false;
        }

        if (! $sufficient && $missing === []) {
            $missing[] = 'Please provide the specific citizen details or document references required to assess this request.';
        }

        return [
            'sufficient' => $sufficient,
            'missing' => $missing,
        ];
    }

    /**
     * @return array{sufficient: bool, missing: list<string>}|null
     */
    private function decode(string $text): ?array
    {
        $text = trim($text);

        if (preg_match('/\{.*\}/s', $text, $matches) === 1) {
            $text = $matches[0];
        }

        $decoded = json_decode($text, true);

        if (! is_array($decoded)) {
            return null;
        }

        return $decoded;
    }
}
