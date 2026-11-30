<?php

namespace App\Infrastructure\Copilot\Document;

use App\Domain\Copilot\Document\DocumentParser;
use App\Domain\Copilot\Document\ParsedDocument;
use PhpOffice\PhpWord\Element\PageBreak;
use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\Element\Text;
use PhpOffice\PhpWord\Element\TextBreak;
use PhpOffice\PhpWord\Element\TextRun;
use PhpOffice\PhpWord\IOFactory;
use RuntimeException;
use Throwable;

final class DocxDocumentParser implements DocumentParser
{
    public function parse(string $relativePath): ParsedDocument
    {
        try {
            $phpWord = IOFactory::load($relativePath);
        } catch (Throwable $e) {
            throw new RuntimeException('Unable to read the DOCX document.', 0, $e);
        }

        $lines = [];
        $blocks = [];
        $buffer = [];
        $section = null;
        $clause = null;
        $page = 1;
        $hasPageBreak = false;

        foreach ($phpWord->getSections() as $sectionNode) {
            foreach ($sectionNode->getElements() as $element) {
                if ($element instanceof PageBreak) {
                    $hasPageBreak = true;
                    if ($buffer !== []) {
                        $blocks[] = ['text' => implode(' ', $buffer), 'page' => $hasPageBreak ? $page : null, 'section' => $section, 'clause' => $clause];
                        $buffer = [];
                    }
                    $page++;

                    continue;
                }

                $text = $this->elementText($element);
                if (trim($text) === '') {
                    continue;
                }

                $lines[] = $text;
                $styleObject = method_exists($element, 'getParagraphStyle') ? $element->getParagraphStyle() : null;
                $style = is_object($styleObject) && method_exists($styleObject, 'getStyleName') ? (string) $styleObject->getStyleName() : '';
                $isHeading = stripos($style, 'heading') !== false || preg_match('/^\s*(?:Article|Section|مادة|بند)\s+\S+/i', $text) || $this->isNumberedHeading($text);
                $isClause = preg_match('/^\s*Clause\s+\S+/i', $text) || $this->isClauseItem($text);

                if ($isHeading) {
                    $section = $text;
                } elseif ($isClause) {
                    $clause = $text;
                }

                $buffer[] = $text;

                if ($isHeading || $isClause) {
                    $blocks[] = ['text' => implode(' ', $buffer), 'page' => $hasPageBreak ? $page : null, 'section' => $section, 'clause' => $clause];
                    $buffer = [];
                }
            }
        }

        if ($buffer !== []) {
            $blocks[] = ['text' => implode(' ', $buffer), 'page' => $hasPageBreak ? $page : null, 'section' => $section, 'clause' => $clause];
        }

        return new ParsedDocument(implode("\n", $lines), [], $blocks);
    }

    private function isNumberedHeading(string $line): bool
    {
        return (bool) preg_match('/^\s*\d{1,2}\.\s+[A-Z][^.!?]{1,50}$/u', $line);
    }

    private function isClauseItem(string $line): bool
    {
        return (bool) preg_match('/^\s*(?:\d+(?:\.\d+)+|[a-z]\)|\([a-z0-9]+\))\s+\S+/i', $line);
    }

    private function elementText(mixed $element): string
    {
        if ($element instanceof TextBreak) {
            return ' ';
        }

        if ($element instanceof Text) {
            return (string) $element->getText();
        }

        if ($element instanceof TextRun) {
            $parts = [];

            foreach ($element->getElements() as $child) {
                $parts[] = $this->elementText($child);
            }

            return (string) preg_replace('/ {2,}/', ' ', implode('', $parts));
        }

        if ($element instanceof Table) {
            $rows = [];

            foreach ($element->getRows() as $row) {
                $cells = [];

                foreach ($row->getCells() as $cell) {
                    $cells[] = $this->elementText($cell);
                }

                $rows[] = implode(' | ', $cells);
            }

            return implode("\n", $rows);
        }

        if (method_exists($element, 'getElements')) {
            $parts = [];

            foreach ($element->getElements() as $child) {
                $parts[] = $this->elementText($child);
            }

            return (string) preg_replace('/ {2,}/', ' ', implode('', $parts));
        }

        return method_exists($element, 'getText') ? (string) $element->getText() : '';
    }
}
