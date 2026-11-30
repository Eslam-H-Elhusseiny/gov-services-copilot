<?php

namespace App\Application\Copilot\Llm;

use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;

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
    ) {}

    public function generate(LlmRequest $request): LlmResponse
    {
        $this->lastFallback = null;
        $this->lastDiagnostics = null;

        $log = [];
        $lastRetryable = null;
        $lastProvider = null;

        $attempts = $this->attempts !== []
            ? $this->attempts
            : [['provider' => $this->default, 'model' => $this->models[$this->default] ?? null, 'max_tokens' => null]];

        foreach ($attempts as $attempt) {
            $provider = $this->resolve($attempt['provider'] ?? $this->default);
            $lastProvider = $provider->name();
            $model = $attempt['model'] ?? $this->models[$provider->name()] ?? null;
            $attemptRequest = $this->withModel($request, $model);

            try {
                $response = $provider->generate($attemptRequest);

                $log[] = ['provider' => $provider->name(), 'model' => $attemptRequest->model, 'status' => 'success', 'retryable' => false];
                $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => $provider->name(), 'success_model' => $attemptRequest->model, 'fallback_used' => false];

                return $response;
            } catch (LlmProviderException $exception) {
                $log[] = ['provider' => $provider->name(), 'model' => $attemptRequest->model, 'status' => $exception->statusCode, 'retryable' => $exception->retryable];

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
            $response = $fallback->generate($fallbackRequest);

            $log[] = ['provider' => $fallback->name(), 'model' => $fallbackRequest->model, 'status' => 'success', 'retryable' => false];
            $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => $fallback->name(), 'success_model' => $fallbackRequest->model, 'fallback_used' => true];

            return $response;
        } catch (LlmProviderException $exception) {
            $log[] = ['provider' => $fallback->name(), 'model' => $fallbackRequest->model, 'status' => $exception->statusCode, 'retryable' => $exception->retryable];
            $this->lastDiagnostics = ['attempts' => $log, 'success_provider' => null, 'success_model' => null, 'fallback_used' => true];

            throw $exception;
        }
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
        );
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
