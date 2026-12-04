<?php

namespace App\Providers;

use App\Application\Copilot\Agents\EligibilityIdentifierAgent;
use App\Application\Copilot\Agents\ResponseDrafterAgent;
use App\Application\Copilot\Answer\CitationValidator;
use App\Application\Copilot\Answer\EvidenceAssessor;
use App\Application\Copilot\Answer\GenerateAnswer;
use App\Application\Copilot\Budget\BudgetService;
use App\Application\Copilot\Contracts\BudgetRepository;
use App\Application\Copilot\Contracts\CaseRepository;
use App\Application\Copilot\Contracts\WorkflowRunStore;
use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Application\Copilot\Document\IngestDocument;
use App\Application\Copilot\Llm\LlmProviderManager;
use App\Application\Copilot\Observability\TraceStore;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Application\Copilot\Workflow\WorkflowEventPublisher;
use App\Domain\Copilot\Document\DocumentParser;
use App\Domain\Copilot\Document\TextChunker;
use App\Domain\Copilot\Document\TextCleaner;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Retrieval\KeywordSearch;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Infrastructure\Copilot\Budget\EloquentBudgetRepository;
use App\Infrastructure\Copilot\Document\DocxDocumentParser;
use App\Infrastructure\Copilot\Document\EloquentDocumentRepository;
use App\Infrastructure\Copilot\Document\PdfDocumentParser;
use App\Infrastructure\Copilot\Document\RoutingDocumentParser;
use App\Infrastructure\Copilot\EloquentCaseRepository;
use App\Infrastructure\Copilot\EloquentWorkflowRunStore;
use App\Infrastructure\Copilot\Embedding\GeminiEmbeddingProvider;
use App\Infrastructure\Copilot\Llm\GeminiProvider;
use App\Infrastructure\Copilot\Llm\GroqProvider;
use App\Infrastructure\Copilot\Observability\EloquentTraceStore;
use App\Infrastructure\Copilot\Retrieval\MysqlKeywordSearch;
use App\Infrastructure\Copilot\Vector\QdrantVectorIndex;
use App\Infrastructure\Copilot\Workflow\DatabaseWorkflowEventPublisher;
use App\Models\Document;
use App\Models\ServiceCase;
use App\Models\WorkflowRun;
use App\Policies\CopilotPolicy;
use App\Policies\DocumentPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(CaseRepository::class, EloquentCaseRepository::class);
        $this->app->bind(WorkflowRunStore::class, EloquentWorkflowRunStore::class);
        $this->app->bind(WorkflowEventPublisher::class, DatabaseWorkflowEventPublisher::class);
        $this->app->bind(BudgetRepository::class, EloquentBudgetRepository::class);

        $this->app->singleton(GroqProvider::class, fn ($app) => new GroqProvider($app['config']['ai.providers.groq']));
        $this->app->singleton(GeminiProvider::class, fn ($app) => new GeminiProvider($app['config']['ai.providers.gemini']));

        $this->app->bind(LlmProviderManager::class, function ($app) {
            $providers = [
                $app->make(GroqProvider::class),
                $app->make(GeminiProvider::class),
            ];

            $configuredGroq = array_map(static fn ($m) => (string) ($m['model'] ?? ''), (array) $app['config']['ai.providers.groq.models']);
            $selectedGroq = (string) $app['config']['ai.providers.groq.model'];
            $orderedGroq = [];

            if ($selectedGroq !== '' && ! in_array($selectedGroq, $configuredGroq, true)) {
                $orderedGroq[] = ['model' => $selectedGroq];
            }

            foreach ($configuredGroq as $model) {
                if ($model === $selectedGroq) {
                    $orderedGroq[] = ['model' => $model];
                }
            }

            foreach ($configuredGroq as $model) {
                if ($model !== $selectedGroq) {
                    $orderedGroq[] = ['model' => $model];
                }
            }

            return new LlmProviderManager(
                $providers,
                $app['config']['ai.default'],
                $app['config']['ai.fallback'],
                [
                    'groq' => (string) $app['config']['ai.providers.groq.model'],
                    'gemini' => (string) $app['config']['ai.providers.gemini.model'],
                ],
                $orderedGroq,
                $app->make(BudgetService::class),
                $app->make(TraceStore::class),
            );
        });

        $this->app->bind(EligibilityIdentifierAgent::class, function ($app) {
            return new EligibilityIdentifierAgent(
                $app->make(LlmProviderManager::class),
                (string) $app['config']['copilot.llm.eligibility_model'],
            );
        });

        $this->app->bind(ResponseDrafterAgent::class, function ($app) {
            return new ResponseDrafterAgent(
                $app->make(LlmProviderManager::class),
                (string) $app['config']['copilot.llm.drafter_model'],
            );
        });

        $this->app->singleton(EmbeddingProvider::class, fn ($app) => new GeminiEmbeddingProvider($app['config']['embeddings']));

        $this->app->singleton(VectorIndex::class, fn ($app) => new QdrantVectorIndex($app['config']['vector']));

        $this->app->bind(KeywordSearch::class, MysqlKeywordSearch::class);

        $this->app->bind(TraceStore::class, EloquentTraceStore::class);

        $this->app->singleton(DocumentRepository::class, EloquentDocumentRepository::class);

        $this->app->bind(DocumentParser::class, function ($app) {
            return new RoutingDocumentParser(
                $app->make(PdfDocumentParser::class),
                $app->make(DocxDocumentParser::class),
            );
        });

        $this->app->bind(IngestDocument::class, function ($app) {
            return new IngestDocument(
                $app->make(DocumentRepository::class),
                $app->make(DocumentParser::class),
                $app->make(TextChunker::class),
                $app->make(TextCleaner::class),
                $app->make(EmbeddingProvider::class),
                $app->make(VectorIndex::class),
                (int) $app['config']['documents.chunk_size'],
                (int) $app['config']['documents.chunk_overlap'],
            );
        });

        $this->app->bind(GenerateAnswer::class, function ($app) {
            return new GenerateAnswer(
                $app->make(RetrieveKnowledge::class),
                $app->make(LlmProviderManager::class),
                new EvidenceAssessor,
                (string) $app['config']['ai.default_model'],
                $app->make(CitationValidator::class),
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Gate::policy(ServiceCase::class, CopilotPolicy::class);
        Gate::policy(WorkflowRun::class, CopilotPolicy::class);
        Gate::policy(Document::class, DocumentPolicy::class);

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(60)
            ->by($request->user()?->id ?: $request->ip()));
    }
}
