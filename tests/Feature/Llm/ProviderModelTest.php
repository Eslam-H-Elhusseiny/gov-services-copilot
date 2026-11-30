<?php

namespace Tests\Feature\Llm;

use App\Application\Copilot\Llm\LlmProviderManager;
use App\Domain\Copilot\Llm\LlmMessage;
use App\Domain\Copilot\Llm\LlmRequest;
use App\Infrastructure\Copilot\Embedding\GeminiEmbeddingProvider;
use App\Infrastructure\Copilot\Llm\GeminiProvider;
use App\Infrastructure\Copilot\Llm\GroqProvider;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class ProviderModelTest extends TestCase
{
    private function manager(): LlmProviderManager
    {
        $groq = new GroqProvider([
            'key' => 'test-key',
            'model' => 'openai/gpt-oss-120b',
            'base_uri' => 'https://api.groq.com/openai/v1',
            'timeout' => 5,
        ]);

        $gemini = new GeminiProvider([
            'key' => 'test-key',
            'model' => 'gemini-3.5-flash-lite',
            'base_uri' => 'https://generativelanguage.googleapis.com/v1beta',
            'timeout' => 5,
        ]);

        return new LlmProviderManager(
            [$groq, $gemini],
            'groq',
            'gemini',
            ['groq' => 'openai/gpt-oss-120b', 'gemini' => 'gemini-3.5-flash-lite'],
        );
    }

    private function request(): LlmRequest
    {
        return new LlmRequest('placeholder-model', [new LlmMessage('user', 'hello')]);
    }

    public function test_groq_request_uses_configured_model(): void
    {
        Log::spy();
        Http::fake([
            'api.groq.com/*' => Http::response([
                'choices' => [['message' => ['content' => 'ok'], 'finish_reason' => 'stop']],
            ]),
        ]);

        $this->manager()->generate($this->request());

        Log::shouldHaveReceived('info')->with('llm request started', Mockery::type('array'));
        Log::shouldHaveReceived('info')->with('llm request succeeded', Mockery::type('array'));

        $groq = Http::recorded()->first(fn ($entry) => str_contains($entry[0]->url(), 'api.groq.com'));

        $this->assertNotNull($groq);
        $body = json_decode($groq[0]->body(), true);
        $this->assertSame('openai/gpt-oss-120b', $body['model']);
    }

    public function test_gemini_fallback_uses_gemini_model_not_groq_model(): void
    {
        Http::fake([
            'api.groq.com/*' => Http::response('upstream error', 500),
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']],
            ]),
        ]);

        $this->manager()->generate($this->request());

        $gemini = Http::recorded()->first(fn ($entry) => str_contains($entry[0]->url(), 'generativelanguage.googleapis.com'));

        $this->assertNotNull($gemini);
        $url = $gemini[0]->url();
        $this->assertStringContainsString('gemini-3.5-flash-lite', $url);
        $this->assertStringNotContainsString('openai/gpt-oss-120b', $url);
    }

    public function test_embedding_request_uses_embedding_model(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'embedding' => ['values' => [0.1, 0.2, 0.3]],
            ]),
        ]);

        $provider = new GeminiEmbeddingProvider([
            'key' => 'test-key',
            'model' => 'gemini-embedding-001',
            'base_uri' => 'https://generativelanguage.googleapis.com/v1beta',
            'dimensions' => 3,
            'task_type' => 'RETRIEVAL_DOCUMENT',
            'timeout' => 5,
        ]);

        $provider->embed('hello');

        $request = Http::recorded()->first(fn ($entry) => str_contains($entry[0]->url(), 'embedContent'));
        $this->assertNotNull($request);
        $this->assertStringContainsString('gemini-embedding-001', $request[0]->url());
    }
}
