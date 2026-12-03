<?php

namespace App\Domain\Copilot\Retrieval;

final readonly class RetrievalOutcome
{
    public const MODE_HYBRID = 'hybrid';

    public const MODE_KEYWORD_ONLY = 'keyword_only';

    public const REASON_EMBEDDING_RATE_LIMITED = 'embedding_rate_limited';

    /**
     * @param  array<int, RetrievedChunk>  $chunks
     */
    public function __construct(
        public array $chunks,
        public bool $sufficientEvidence,
        public bool $potentialConflicts,
        public string $retrievalMode = self::MODE_HYBRID,
        public ?string $retrievalReason = null,
    ) {}
}
