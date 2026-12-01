<?php

namespace Tests\Unit\Copilot;

use App\Application\Copilot\Answer\AnswerStatus;
use App\Application\Copilot\Answer\EvidenceAssessor;
use App\Application\Copilot\Document\Contracts\DocumentRepository;
use App\Application\Copilot\Retrieval\RetrieveKnowledge;
use App\Application\Copilot\Tools\CalculateFeesAndTimelineTool;
use App\Application\Copilot\Tools\GetServiceRequirementsTool;
use App\Application\Copilot\Tools\SearchRegulationsTool;
use App\Domain\Copilot\Embedding\EmbeddingProvider;
use App\Domain\Copilot\Embedding\EmbeddingResult;
use App\Domain\Copilot\Retrieval\KeywordSearch;
use App\Domain\Copilot\Retrieval\RetrievalOutcome;
use App\Domain\Copilot\Retrieval\RetrievedChunk;
use App\Domain\Copilot\Retrieval\RrfFuser;
use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use App\Domain\Copilot\Vector\VectorSearchResult;
use PHPUnit\Framework\TestCase;

class ToolsTest extends TestCase
{
    private function chunk(int $id, string $content, string $filename = 'GOV-BLD-001A_docx', int $version = 1): RetrievedChunk
    {
        return new RetrievedChunk($id, $content, 1, $version, $filename, 1, 'Requirements', '2.1', 0.9, 1, 'dense');
    }

    private function outcome(array $chunks): RetrievalOutcome
    {
        return new RetrievalOutcome($chunks, $chunks !== [], false);
    }

    private function retrieve(array $chunks): RetrieveKnowledge
    {
        $embeddings = new class implements EmbeddingProvider
        {
            public function name(): string
            {
                return 'test';
            }

            public function embed(string $text): EmbeddingResult
            {
                return new EmbeddingResult('test', 'test-embed', 2, [0.1, 0.2], null);
            }

            public function embedBatch(array $texts): array
            {
                return [];
            }

            public function model(): string
            {
                return 'test-embed';
            }

            public function dimensions(): int
            {
                return 2;
            }
        };

        $vectors = new class($chunks) implements VectorIndex
        {
            public function __construct(private array $chunks) {}

            public function ensureCollection(): void {}

            public function upsert(VectorPoint $point): void {}

            public function search(array $vector, int $limit = 5, array $filter = []): array
            {
                return array_map(
                    static fn (RetrievedChunk $c) => new VectorSearchResult($c->id, 0.9, []),
                    $this->chunks,
                );
            }

            public function deleteByFilter(array $filter): void {}

            public function delete(int|string $id): void {}

            public function isReady(): bool
            {
                return true;
            }
        };

        $keyword = new class implements KeywordSearch
        {
            public function search(string $query, int $limit = 5): array
            {
                return [];
            }
        };

        $docs = $this->createMock(DocumentRepository::class);
        $docs->method('findChunksByIds')->willReturn(array_map(
            static fn (RetrievedChunk $c) => [
                'id' => $c->id,
                'content' => $c->content,
                'document_id' => $c->documentId,
                'document_version_id' => $c->documentVersionId,
                'filename' => $c->filename,
                'page_number' => $c->pageNumber,
                'section' => $c->section,
                'clause' => $c->clause,
            ],
            $chunks,
        ));

        return new RetrieveKnowledge($embeddings, $vectors, $keyword, new RrfFuser, $docs);
    }

    public function test_search_regulations_preserves_retrieved_metadata(): void
    {
        $chunk = $this->chunk(10, 'A building permit requires a valid national ID and site plan.');
        $tool = new SearchRegulationsTool($this->retrieve([$chunk]));

        $result = $tool->execute(1, ['query' => 'building permit', 'limit' => 5]);

        $this->assertSame('search_regulations', $tool->name());
        $this->assertInstanceOf(RetrievalOutcome::class, $result['outcome']);
        $this->assertCount(1, $result['chunks']);
        $this->assertSame('GOV-BLD-001A_docx', $result['chunks'][0]->filename);
        $this->assertSame(1, $result['chunks'][0]->documentVersionId);
        $this->assertSame('2.1', $result['chunks'][0]->clause);
    }

    public function test_get_service_requirements_returns_supported_requirements_with_citations(): void
    {
        $tool = new GetServiceRequirementsTool(new EvidenceAssessor);
        $outcome = $this->outcome([$this->chunk(10, 'A building permit requires a valid national ID and site plan.')]);

        $result = $tool->execute(1, ['outcome' => $outcome, 'question' => 'requirements']);

        $this->assertSame(AnswerStatus::Answered->value, $result['status']);
        $this->assertCount(1, $result['requirements']);
        $this->assertSame('GOV-BLD-001A_docx', $result['citations'][0]['filename']);
    }

    public function test_get_service_requirements_reports_empty_evidence_as_refused(): void
    {
        $tool = new GetServiceRequirementsTool(new EvidenceAssessor);

        $result = $tool->execute(1, ['outcome' => $this->outcome([]), 'question' => 'requirements']);

        $this->assertSame(AnswerStatus::Refused->value, $result['status']);
        $this->assertSame([], $result['requirements']);
    }

    public function test_get_service_requirements_reports_conflicting_versions(): void
    {
        $tool = new GetServiceRequirementsTool(new EvidenceAssessor);
        $outcome = $this->outcome([
            $this->chunk(10, 'A building permit requires a valid national ID and site plan.', version: 1),
            $this->chunk(11, 'A building permit requires a valid national ID and site plan.', version: 2),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome, 'question' => 'requirements']);

        $this->assertSame(AnswerStatus::ClarificationRequired->value, $result['status']);
        $this->assertSame([], $result['requirements']);
    }

    public function test_get_service_requirements_without_outcome_is_refused(): void
    {
        $tool = new GetServiceRequirementsTool(new EvidenceAssessor);

        $result = $tool->execute(1, ['question' => 'requirements']);

        $this->assertSame(AnswerStatus::Refused->value, $result['status']);
    }

    public function test_calculate_fees_and_timeline_extracts_supported_values_with_citations(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'The application fee is 100 PHP.'),
            $this->chunk(11, 'It takes 5 working days to complete.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertTrue($result['fees_available']);
        $this->assertTrue($result['timeline_available']);
        $this->assertSame('extracted', $result['fees_status']);
        $this->assertSame('extracted', $result['timelines_status']);
        $this->assertCount(1, $result['fees']);
        $this->assertCount(1, $result['timelines']);
        $this->assertSame('GOV-BLD-001A_docx', $result['fees'][0]['citation']['filename']);
        $this->assertStringContainsString('not verified', $result['note']);
    }

    public function test_calculate_fees_and_timeline_reports_ambiguous_for_multiple_fee_values_in_one_chunk(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'The building permit fee is 100 PHP and the late filing fee is 50 PHP.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('ambiguous', $result['fees_status']);
        $this->assertFalse($result['fees_available']);
        $this->assertCount(1, $result['fees']);
    }

    public function test_calculate_fees_and_timeline_reports_ambiguous_for_multiple_durations_in_one_chunk(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'Processing takes 5 working days; expedited processing takes 2 working days.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('ambiguous', $result['timelines_status']);
        $this->assertFalse($result['timeline_available']);
        $this->assertCount(1, $result['timelines']);
    }

    public function test_calculate_fees_and_timeline_reports_ambiguous_for_same_number_different_units(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'Processing takes 5 working days or 5 calendar days.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('ambiguous', $result['timelines_status']);
        $this->assertFalse($result['timeline_available']);
    }

    public function test_calculate_fees_and_timeline_reports_ambiguous_for_different_numbers_same_unit(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'Standard processing takes 5 working days; expedited takes 2 working days.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('ambiguous', $result['timelines_status']);
        $this->assertFalse($result['timeline_available']);
    }

    public function test_calculate_fees_and_timeline_not_ambiguous_for_repeated_same_duration(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'Processing takes 5 working days. The 5 working days period applies.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('extracted', $result['timelines_status']);
        $this->assertTrue($result['timeline_available']);
    }

    public function test_calculate_fees_and_timeline_extracts_single_duration(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'It takes 5 working days to complete.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('extracted', $result['timelines_status']);
        $this->assertTrue($result['timeline_available']);
        $this->assertCount(1, $result['timelines']);
    }

    public function test_calculate_fees_and_timeline_reports_unavailable_when_no_markers(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([$this->chunk(10, 'A building permit requires a valid national ID and site plan.')]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertFalse($result['fees_available']);
        $this->assertFalse($result['timeline_available']);
        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['fees']);
        $this->assertSame([], $result['timelines']);
    }

    public function test_calculate_fees_and_timeline_ignores_unrelated_number_without_fee_marker(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'The office serves 250 citizens and is located at 14 Main Street.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['fees']);
        $this->assertSame([], $result['timelines']);
    }

    public function test_calculate_fees_and_timeline_ignores_fee_marker_without_amount(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'The cost of living has risen and fees are a general concern.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['fees']);
    }

    public function test_calculate_fees_and_timeline_reports_ambiguous_when_multiple_fee_chunks(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'The building permit fee is 100 PHP.'),
            $this->chunk(11, 'The business permit fee is 250 PHP.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('ambiguous', $result['status']);
        $this->assertSame('ambiguous', $result['fees_status']);
        $this->assertFalse($result['fees_available']);
        $this->assertCount(2, $result['fees']);
    }

    public function test_calculate_fees_and_timeline_reports_ambiguous_for_conflicting_fee_statements(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'The processing fee is 100 PHP.'),
            $this->chunk(11, 'The processing fee is 200 PHP.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('ambiguous', $result['status']);
        $this->assertFalse($result['fees_available']);
    }

    public function test_calculate_fees_and_timeline_reports_unavailable_when_only_timeline_marker_without_duration(): void
    {
        $tool = new CalculateFeesAndTimelineTool;
        $outcome = $this->outcome([
            $this->chunk(10, 'Processing will begin within the standard timeline.'),
        ]);

        $result = $tool->execute(1, ['outcome' => $outcome]);

        $this->assertSame('unavailable', $result['status']);
        $this->assertSame([], $result['timelines']);
    }
}
