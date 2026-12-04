<?php

namespace App\Infrastructure\Copilot\Llm;

use App\Domain\Copilot\Llm\LlmCapability;
use App\Domain\Copilot\Llm\LlmProvider;
use App\Domain\Copilot\Llm\LlmProviderException;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Domain\Copilot\Llm\LlmResponse;
use App\Domain\Copilot\Llm\LlmStreamChunk;
use App\Domain\Copilot\Llm\TokenUsage;
use App\Domain\Copilot\Llm\ToolCall;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class GeminiProvider implements LlmProvider
{
    public function __construct(private array $config) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function supports(LlmCapability $capability, ?string $model = null): bool
    {
        return match ($capability) {
            LlmCapability::Text => true,
            LlmCapability::ToolCalling => true,
            LlmCapability::StructuredOutput => true,
            LlmCapability::Streaming => true,
        };
    }

    public function supportsRequest(LlmRequest $request): bool
    {
        // MVP application-level restriction: tool calling + structured output is
        // not combined for Gemini in this milestone (not an official API limit).
        if ($request->tools !== [] && $request->responseSchema !== null) {
            return false;
        }

        return true;
    }

    public function generate(LlmRequest $request): LlmResponse
    {
        if (! $this->supportsRequest($request)) {
            throw new LlmProviderException($this->name(), 'Unsupported request for Gemini.', null, false);
        }

        $body = ['contents' => $this->mapContents($request)];

        $systemInstruction = $this->mapSystemInstruction($request);
        if ($systemInstruction !== null) {
            $body['systemInstruction'] = $systemInstruction;
        }

        if ($request->tools !== []) {
            $body['tools'] = [
                [
                    'functionDeclarations' => array_map(static fn ($tool) => [
                        'name' => $tool->name,
                        'description' => $tool->description,
                        'parameters' => $tool->parametersJsonSchema,
                    ], $request->tools),
                ],
            ];
        }

        $generationConfig = [];
        if ($request->responseSchema !== null) {
            $generationConfig['responseMimeType'] = 'application/json';
            $generationConfig['responseSchema'] = $request->responseSchema;
        }
        if ($request->temperature !== null) {
            $generationConfig['temperature'] = $request->temperature;
        }
        if ($request->maxTokens !== null) {
            $generationConfig['maxOutputTokens'] = $request->maxTokens;
        }
        if ($generationConfig !== []) {
            $body['generationConfig'] = $generationConfig;
        }

        $url = $this->config['base_uri'].'/models/'.$request->model.':generateContent?key='.(string) $this->config['key'];

        $start = microtime(true);

        Log::info('llm request started', ['provider' => 'gemini', 'model' => (string) $request->model]);

        try {
            $response = Http::timeout((int) $this->config['timeout'])->post($url, $body);
        } catch (ConnectionException) {
            Log::warning('llm request failed', ['provider' => 'gemini', 'model' => (string) $request->model, 'status' => 'connection']);

            throw new LlmProviderException($this->name(), 'Connection to Gemini failed.', null, true);
        }

        $durationMs = (int) round((microtime(true) - $start) * 1000);

        if ($response->status() >= 400) {
            Log::warning('llm request failed', ['provider' => 'gemini', 'model' => (string) $request->model, 'status' => $response->status()]);

            throw $this->error($response->status(), $response->body());
        }

        Log::info('llm request succeeded', ['provider' => 'gemini', 'model' => (string) $request->model]);

        $json = $response->json();
        $parts = $json['candidates'][0]['content']['parts'] ?? [];

        $text = '';
        $toolCalls = [];
        foreach ($parts as $index => $part) {
            if (isset($part['text'])) {
                $text .= $part['text'];
            }
            if (isset($part['functionCall'])) {
                $functionCall = $part['functionCall'];
                $toolCalls[] = new ToolCall(
                    (string) ($functionCall['id'] ?? 'call_'.$index),
                    (string) ($functionCall['name'] ?? ''),
                    (string) json_encode($functionCall['args'] ?? []),
                );
            }
        }

        $usage = isset($json['usageMetadata'])
            ? new TokenUsage($json['usageMetadata']['promptTokenCount'] ?? null, $json['usageMetadata']['candidatesTokenCount'] ?? null)
            : null;

        return new LlmResponse(
            $text === '' ? null : $text,
            $toolCalls,
            $json['candidates'][0]['finishReason'] ?? null,
            $usage,
            $this->name(),
            $request->model,
            $durationMs,
        );
    }

    private function mapContents(LlmRequest $request): array
    {
        $contents = [];

        foreach ($request->messages as $message) {
            if ($message->role === 'system') {
                continue;
            }

            if ($message->role === 'tool') {
                $contents[] = [
                    'role' => 'user',
                    'parts' => [
                        [
                            'functionResponse' => [
                                'name' => $message->toolCallId,
                                'response' => (array) json_decode((string) $message->content, true),
                            ],
                        ],
                    ],
                ];

                continue;
            }

            $role = $message->role === 'assistant' ? 'model' : 'user';
            $parts = [];

            if ($message->toolCalls !== null) {
                foreach ($message->toolCalls as $toolCall) {
                    $parts[] = [
                        'functionCall' => [
                            'name' => $toolCall->name,
                            'args' => (array) json_decode($toolCall->argumentsJson, true),
                        ],
                    ];
                }
            } elseif ($message->content !== null) {
                $parts[] = ['text' => $message->content];
            }

            $contents[] = [
                'role' => $role,
                'parts' => $parts,
            ];
        }

        return $contents;
    }

    private function mapSystemInstruction(LlmRequest $request): ?array
    {
        foreach ($request->messages as $message) {
            if ($message->role === 'system' && $message->content !== null) {
                return ['parts' => [['text' => $message->content]]];
            }
        }

        return null;
    }

    private function error(int $status, string $body): LlmProviderException
    {
        $retryable = in_array($status, [408, 429], true) || $status >= 500;

        return new LlmProviderException(
            $this->name(),
            sprintf('Gemini API error (HTTP %d).', $status),
            $status,
            $retryable,
            $this->sanitize($body),
        );
    }

    public function stream(LlmRequest $request, callable $onChunk, ?callable $shouldCancel = null): LlmResponse
    {
        if (! $this->supportsRequest($request)) {
            throw new LlmProviderException($this->name(), 'Unsupported request for Gemini.', null, false);
        }

        $body = ['contents' => $this->mapContents($request)];

        $systemInstruction = $this->mapSystemInstruction($request);
        if ($systemInstruction !== null) {
            $body['systemInstruction'] = $systemInstruction;
        }

        $generationConfig = [];
        if ($request->temperature !== null) {
            $generationConfig['temperature'] = $request->temperature;
        }
        if ($request->maxTokens !== null) {
            $generationConfig['maxOutputTokens'] = $request->maxTokens;
        }
        if ($generationConfig !== []) {
            $body['generationConfig'] = $generationConfig;
        }

        $url = rtrim((string) $this->config['base_uri'], '/').'/models/'.$request->model.':streamGenerateContent?alt=sse&key='.(string) $this->config['key'];
        $start = microtime(true);

        Log::info('llm stream started', ['provider' => 'gemini', 'model' => (string) $request->model]);

        try {
            $response = Http::timeout((int) ($this->config['timeout'] ?? 30))
                ->withOptions(['stream' => true])
                ->post($url, $body);
        } catch (ConnectionException $e) {
            throw new LlmProviderException($this->name(), 'Gemini connection failed.', null, true, $this->sanitize($e->getMessage()));
        }

        if ($response->failed()) {
            throw $this->toException($response->status(), $response->body());
        }

        Log::info('llm stream response', ['provider' => 'gemini', 'model' => (string) $request->model, 'status' => $response->status()]);

        $stream = $response->toPsrResponse()->getBody();
        $buffer = '';
        $fullText = '';
        $finishReason = null;
        $chunkCount = 0;

        try {
            if ($shouldCancel !== null && $shouldCancel()) {
                $stream->close();
                throw new LlmProviderException($this->name(), 'Cancelled by client.', null, false);
            }

            while (! $stream->eof()) {
                if ($shouldCancel !== null && $shouldCancel()) {
                    $stream->close();
                    throw new LlmProviderException($this->name(), 'Cancelled by client.', null, false);
                }

                $buffer .= $stream->read(1024);

                while (($pos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $pos));
                    $buffer = substr($buffer, $pos + 1);

                    if ($line === '' || ! str_starts_with($line, 'data:')) {
                        continue;
                    }

                    $data = trim(substr($line, 5));
                    $json = json_decode($data, true);
                    if (! is_array($json)) {
                        continue;
                    }

                    $delta = $json['candidates'][0]['content']['parts'][0]['text'] ?? '';
                    if ($delta !== '') {
                        $fullText .= $delta;
                        $chunkCount++;
                        $onChunk(new LlmStreamChunk($delta));
                    }

                    if (isset($json['candidates'][0]['finishReason'])) {
                        $finishReason = $json['candidates'][0]['finishReason'];
                    }
                }
            }

            $onChunk(new LlmStreamChunk('', true, $finishReason ?? 'STOP'));
        } catch (Throwable $e) {
            Log::error('llm stream failed', [
                'provider' => 'gemini',
                'model' => (string) $request->model,
                'chunks' => $chunkCount,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            throw $e;
        }

        Log::info('llm stream completed', [
            'provider' => 'gemini',
            'model' => (string) $request->model,
            'chunks' => $chunkCount,
            'has_text' => $fullText !== '',
        ]);

        return new LlmResponse(
            text: $fullText,
            toolCalls: [],
            finishReason: $finishReason ?? 'STOP',
            usage: null,
            provider: $this->name(),
            model: (string) $request->model,
            durationMs: (int) round((microtime(true) - $start) * 1000),
        );
    }

    private function sanitize(string $body): string
    {
        $body = str_replace((string) $this->config['key'], '[REDACTED]', $body);

        return substr($body, 0, 500);
    }
}
