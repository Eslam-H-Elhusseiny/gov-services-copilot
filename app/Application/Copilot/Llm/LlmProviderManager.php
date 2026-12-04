<?php

namespace App\Application\Copilot\Llm;

use App\Application\Copilot\Budget\BudgetService;
use App\Application\Copilot\Observability\TraceStore;
use App\Domain\Copilot\Budget\BudgetExceededException;
use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Domain\Copilot\Observability\TraceRecord;
use App\Models\UserBudget;
use App\Models\WorkflowTokenUsage;
use Illuminate\Support\Facades\Log;

final class LlmProviderManager
{
    /**
     * Diagnostics for the most recent fallback (original, fallback, safe reason).
     *
     * @var array<string, mixed>|null
     */
    public ?array $lastFallback = null;

    /**
     * Diagnostics for the most recent generate call (ordered attempts, success).
     *
     * @var array<string, mixed>|null
     */
    public ?array $lastDiagnostics = null;

    /**
     * @param  array<int, LlmProvider>  $providers
     * @param  array<string, string>  $models  Provider name => completion model.
     * @param  array<int, array{provider: string, model?: string|null}>  $attempts  Ordered provider/model attempts.
     */
    public function __construct(
        private array $providers,
        private string $default,
        private string $fallback,
        private array $models = [],
        private array $attempts = [],
        private ?BudgetService $budgetService = null,
        private ?TraceStore $traceStore = null,
    ) {}

    public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
    {
        $attempts = $this->attempts !== []
            ? $this->attempts
            : [['provider' => $this->default, 'model' => $this->models[$this->default] ?? null]];

        if ($request->model !== '' && $this->isConfiguredGroqModel($request->model)) {
            $attempts = $this->reorderGroqAttempts($attempts, $request->model);
        }

        $lastRetryable = null;
        $lastProvider = null;

        foreach ($attempts as $attempt) {
            $provider = $this->resolve($attempt['provider'] ?? $this->default);
            $lastProvider = $provider->name();
            $model = $attempt['model'] ?? $this->models[$provider->name()] ?? null;
            $attemptRequest = $this->withModel($request, $model);

            if (! $provider->supports(LlmCapability::Streaming, $attemptRequest->model)) {
                continue;
            }

            try {
                return $provider->stream($attemptRequest, $onChunk, $shouldCancel);
            } catch (LlmProviderException $exception) {
                if (! $exception->retryable) {
                    throw $exception;
                }

                $lastRetryable = $exception;
            }
        }

        $fallbackProvider = $this->resolve($this->fallback);
        if ($fallbackProvider->supports(LlmCapability::Streaming)) {
            $fallbackRequest = $this->withModel($request, $this->models[$this->fallback] ?? null);

            return $fallbackProvider->stream($fallbackRequest, $onChunk, $shouldCancel);
        }

        throw $lastRetryable ?? new LlmProviderException($lastProvider ?? $this->default, 'No streaming LLM provider available.', null, false);
    }

    public function generate(LlmRequest $request): LlmResponse
    {
        $this->lastFallback = null;
        $this->lastDiagnostics = null;

        $log = [];
        $lastRetryable = null;
        $lastProvider = null;
        $attemptCounter = 0;

        $attempts = $this->attempts !== []
            ? $this->attempts
            : [['provider' => $this->default, 'model' => $this->models[$this->default] ?? null, 'max_tokens' => null]];

        // Reorder Groq attempts so the requested model is tried first.
        // The requested model only influences Groq attempt ordering; it never
        // overrides Gemini's provider-configured model on fallback.
        if ($request->model !== '' && $this->isConfiguredGroqModel($request->model)) {
            $attempts = $this->reorderGroqAttempts($attempts, $request->model);
        }

        foreach ($attempts as $attempt) {
            $provider = $this->resolve($attempt['provider'] ?? $this->default);
            $lastProvider = $provider->name();
            $model = $attempt['model'] ?? $this->models[$provider->name()] ?? null;
            $attemptRequest = $this->withModel($request, $model);

            try {
                $response = $this->generateWithRetry($provider, $attemptRequest, $log, $attemptCounter);

                $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => $provider->name(), 'success_model' => $attemptRequest->model, 'fallback_used' => false];

                return $response;
            } catch (LlmProviderException $exception) {
                if (! $exception->retryable) {
                    $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => null, 'success_model' => null, 'fallback_used' => false];

                    throw $exception;
                }

                $lastRetryable = $exception;
            }
        }

        $fallback = $this->resolve($this->fallback);
        $fallbackRequest = $this->withModel($request, $this->models[$this->fallback] ?? null);

        $this->lastFallback = [
            'original' => $lastProvider,
            'fallback' => $fallback->name(),
            'reason' => [
                'status' => $lastRetryable?->statusCode,
                'retryable' => $lastRetryable?->retryable,
            ],
        ];

        try {
            $response = $this->generateWithRetry($fallback, $fallbackRequest, $log, $attemptCounter);

            $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => $fallback->name(), 'success_model' => $fallbackRequest->model, 'fallback_used' => true];

            return $response;
        } catch (LlmProviderException $exception) {
            $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => null, 'success_model' => null, 'fallback_used' => true];

            throw $exception;
        }
    }

    private function generateWithRetry(LlmProvider $provider, LlmRequest $request, array &$log, int &$attemptCounter): LlmResponse
    {
        $config = $this->retryConfig();
        $maxRetries = $config['max_retries'];
        $retryNumber = 0;

        while (true) {
            $ledger = $this->maybeReserve($provider, $request, $attemptCounter);
            $attemptStart = microtime(true);

            try {
                $response = $provider->generate($request);

                if ($ledger !== null) {
                    if ($response->usage === null) {
                        // Provider did not report usage;
                        // conservatively count the full reservation as consumed.
                        $this->budgetService?->markUnknown($ledger->id);
                    } elseif ($response->usage->inputTokens === null || $response->usage->outputTokens === null) {
                        // Provider reported usage but did not include token counts;
                        // conservatively count the full reservation as consumed.
                        $this->budgetService?->markUnknown($ledger->id);
                    } else {
                        $this->budgetService?->reconcile(
                            $ledger->id,
                            $response->usage->inputTokens,
                            $response->usage->outputTokens,
                            'completed',
                        );
                    }
                }

                $log[] = ['provider' => $provider->name(), 'model' => $request->model, 'status' => 'success', 'retryable' => false];

                $this->recordTrace($request, $response->provider, $response->model, $response->usage, $response->durationMs, 'success', null);

                return $response;
            } catch (LlmProviderException $exception) {
                if ($ledger !== null) {
                    // A retryable failure (e.g. network timeout, 429, >=500)
                    // may have been processed by the provider before failing.
                    // Treat it conservatively as possibly consumed rather than
                    // definitely unsent, to protect the hard budget cut-off.
                    $this->budgetService?->markUnknown($ledger->id);
                }

                $log[] = ['provider' => $provider->name(), 'model' => $request->model, 'status' => $exception->statusCode, 'retryable' => $exception->retryable];

                $this->recordTrace($request, $provider->name(), $request->model, null, (int) round((microtime(true) - $attemptStart) * 1000), 'failed', $exception->getMessage());

                if (! $exception->retryable || $retryNumber >= $maxRetries) {
                    throw $exception;
                }

                $delayMs = $this->backoffMs($retryNumber, $config);

                if ($delayMs > 0) {
                    usleep($delayMs * 1000);
                }

                $retryNumber++;
            } catch (\Throwable $exception) {
                // Any unexpected exception type: mark the reservation unknown
                // so tokens are not stranded in `reserved` status, then
                // rethrow to preserve original behavior.
                if ($ledger !== null) {
                    $this->budgetService?->markUnknown($ledger->id);
                }

                $this->recordTrace($request, $provider->name(), $request->model, null, (int) round((microtime(true) - $attemptStart) * 1000), 'failed', $exception->getMessage());

                throw $exception;
            }
        }
    }

    private function recordTrace(LlmRequest $request, string $provider, string $model, ?TokenUsage $usage, int $durationMs, string $status, ?string $errorMessage): void
    {
        if ($this->traceStore === null) {
            return;
        }

        try {
            $this->traceStore->record(new TraceRecord(
                workflowRunId: $request->workflowRunId,
                userId: $request->userId,
                agent: $request->step,
                provider: $provider,
                model: $model,
                inputTokens: $usage?->inputTokens,
                outputTokens: $usage?->outputTokens,
                durationMs: $durationMs,
                status: $status,
                errorMessage: $errorMessage,
            ));
        } catch (\Throwable $e) {
            Log::warning('llm trace record failed', [
                'provider' => $provider,
                'model' => $model,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function retryConfig(): array
    {
        try {
            return [
                'max_retries' => (int) config('copilot.llm.max_retries', 2),
                'retry_initial_ms' => (int) config('copilot.llm.retry_initial_ms', 500),
                'retry_multiplier' => (int) config('copilot.llm.retry_multiplier', 2),
                'retry_max_ms' => (int) config('copilot.llm.retry_max_ms', 5000),
            ];
        } catch (\Throwable) {
            return [
                'max_retries' => 2,
                'retry_initial_ms' => 500,
                'retry_multiplier' => 2,
                'retry_max_ms' => 5000,
            ];
        }
    }

    private function backoffMs(int $retryNumber, array $config): int
    {
        $delay = (int) ($config['retry_initial_ms'] * ($config['retry_multiplier'] ** $retryNumber));

        return min($delay, (int) $config['retry_max_ms']);
    }

    private function withModel(LlmRequest $request, ?string $model): LlmRequest
    {
        $model ??= $request->model;

        if ($model === $request->model) {
            return $request;
        }

        return new LlmRequest(
            $model,
            $request->messages,
            $request->tools,
            $request->responseSchema,
            $request->temperature,
            $request->maxTokens,
            $request->userId,
            $request->workflowRunId,
            $request->step,
            $request->attemptNumber,
            $request->correlationId,
        );
    }

    /**
     * Reserve estimated tokens for the next provider attempt before the call.
     *
     * Returns null when no budget service is configured or when the request
     * carries no user context. Returns the ledger record when reserved.
     *
     * @throws BudgetExceededException when the hard cut-off is reached.
     */
    private function maybeReserve(LlmProvider $provider, LlmRequest $request, int &$attemptCounter): ?WorkflowTokenUsage
    {
        if ($this->budgetService === null || $request->userId === null || $request->userId <= 0) {
            return null;
        }

        $attemptCounter++;
        $estimated = $this->estimateInputTokens($request);

        $ledger = $this->budgetService->reserve(
            $request->userId,
            $estimated,
            [
                'workflow_run_id' => $request->workflowRunId,
                'step' => $request->step,
                'provider' => $provider->name(),
                'model' => $request->model,
                'attempt_number' => $attemptCounter,
            ],
        );

        if ($ledger === null) {
            $budget = UserBudget::getOrCreateCurrentPeriod($request->userId);

            throw new BudgetExceededException(
                $provider->name(),
                'Monthly token budget exhausted. Hard cut-off enforced.',
                (int) $budget->getAvailableTokensAttribute(),
            );
        }

        return $ledger;
    }

    /**
     * Estimate tokens for a provider request conservatively.
     *
     * Formula:
     *   ceil((input chars / 4) * (1 + safety_margin / 100)) + maxTokens
     *
     * Counts all message content (system and user) and tool definitions
     * when present. Adds the configured maxTokens as an output allowance.
     * Applies a configurable safety margin on the input side only.
     *
     * This is a heuristic, not an exact tokenizer. It cannot mathematically
     * guarantee exact provider billing.
     */
    private function estimateInputTokens(LlmRequest $request): int
    {
        $chars = 0;

        foreach ($request->messages as $message) {
            $chars += strlen((string) $message->content);
        }

        $toolChars = 0;

        foreach ($request->tools as $tool) {
            $toolChars += strlen((string) json_encode($tool));
        }

        $inputChars = $chars + $toolChars;

        $safetyMargin = (int) config('copilot.budget.token_estimation_safety_margin', 20);
        $inputTokens = max(1, (int) ceil(($inputChars / 4) * (1 + $safetyMargin / 100)));

        $outputTokens = $request->maxTokens ?? 0;

        return $inputTokens + $outputTokens;
    }

    private function isConfiguredGroqModel(string $model): bool
    {
        foreach ($this->attempts as $attempt) {
            if (($attempt['provider'] ?? null) === 'groq' && ($attempt['model'] ?? null) === $model) {
                return true;
            }
        }

        return false;
    }

    private function reorderGroqAttempts(array $attempts, string $preferredModel): array
    {
        $preferred = null;
        $others = [];

        foreach ($attempts as $attempt) {
            if (($attempt['provider'] ?? null) === 'groq' && ($attempt['model'] ?? null) === $preferredModel && $preferred === null) {
                $preferred = $attempt;
            } else {
                $others[] = $attempt;
            }
        }

        if ($preferred !== null) {
            return array_merge([$preferred], $others);
        }

        return $attempts;
    }

    private function resolve(string $name): LlmProvider
    {
        foreach ($this->providers as $provider) {
            if ($provider->name() === $name) {
                return $provider;
            }
        }

        throw new LlmProviderException('manager', sprintf('Provider [%s] is not configured.', $name));
    }
}
