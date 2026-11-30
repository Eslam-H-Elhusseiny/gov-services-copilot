<?php

namespace App\Domain\Copilot\Document;

final readonly class ParsedDocument
{
    /**
     * @param  array<int, string>  $pages
     * @param  array<int, array{text: string, page?: int|null, section?: string|null, clause?: string|null}>  $blocks
     */
    public function __construct(
        public string $text,
        public array $pages,
        public array $blocks = [],
    ) {}
}
