<?php

namespace App\Infrastructure\Copilot\Document;

use App\Domain\Copilot\Document\DocumentParser;
use App\Domain\Copilot\Document\ParsedDocument;
use RuntimeException;
use Smalot\PdfParser\Parser;
use Throwable;

final class PdfDocumentParser implements DocumentParser
{
    public function __construct(private Parser $parser) {}

    public function parse(string $relativePath): ParsedDocument
    {
        try {
            $pdf = $this->parser->parseFile($relativePath);
        } catch (Throwable $e) {
            throw new RuntimeException('Unable to read the PDF document.', 0, $e);
        }

        $pages = [];
        $blocks = [];

        foreach ($pdf->getPages() as $index => $page) {
            $pageText = $this->normalize((string) $page->getText());

            if (trim($pageText) !== '') {
                $pages[$index + 1] = $pageText;
                $blocks = array_merge($blocks, $this->blocks($pageText, $index + 1));
            }
        }

        return new ParsedDocument($this->normalize((string) $pdf->getText()), $pages, $blocks);
    }

    /**
     * @return array<int, array{text: string, page: int, section: string|null, clause: string|null}>
     */
    private function blocks(string $text, int $pageNumber): array
    {
        $blocks = [];
        $buffer = [];
        $section = null;
        $clause = null;

        foreach (preg_split('/\n+/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            if (preg_match('/^\s*(?:Article|Section|مادة|بند)\s+\S+/i', $line) || $this->isNumberedHeading($line)) {
                $section = $line;
            } elseif (preg_match('/^\s*Clause\s+\S+/i', $line) || $this->isClauseItem($line)) {
                $clause = $line;
            }

            $buffer[] = $line;

            if (preg_match('/^\s*(?:Article|Section|Clause|مادة|بند)\s+\S+/i', $line) || $this->isNumberedHeading($line) || $this->isClauseItem($line)) {
                $blocks[] = ['text' => implode(' ', $buffer), 'page' => $pageNumber, 'section' => $section, 'clause' => $clause];
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            $blocks[] = ['text' => implode(' ', $buffer), 'page' => $pageNumber, 'section' => $section, 'clause' => $clause];
        }

        return $blocks;
    }

    private function isNumberedHeading(string $line): bool
    {
        return (bool) preg_match('/^\s*\d{1,2}\.\s+[A-Z][^.!?]{1,50}$/u', $line);
    }

    private function isClauseItem(string $line): bool
    {
        return (bool) preg_match('/^\s*(?:\d+(?:\.\d+)+|[a-z]\)|\([a-z0-9]+\))\s+\S+/i', $line);
    }

    private function normalize(string $text): string
    {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $converted = mb_convert_encoding($text, 'UTF-8', 'Windows-1252');

        if (mb_check_encoding($converted, 'UTF-8')) {
            return $converted;
        }

        return mb_convert_encoding($text, 'UTF-8', 'UTF-8');
    }
}
