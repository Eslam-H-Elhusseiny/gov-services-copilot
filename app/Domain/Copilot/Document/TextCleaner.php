<?php

namespace App\Domain\Copilot\Document;

final class TextCleaner
{
    public function clean(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = $this->toValidUtf8($text);

        return trim($text);
    }

    public function cleanParsed(ParsedDocument $document): ParsedDocument
    {
        $pages = [];

        foreach ($document->pages as $pageNumber => $pageText) {
            $pages[$pageNumber] = $this->clean((string) $pageText);
        }

        $blocks = [];

        foreach ($document->blocks as $block) {
            $block['text'] = $this->clean((string) $block['text']);
            $blocks[] = $block;
        }

        return new ParsedDocument($this->clean($document->text), $pages, $blocks);
    }

    /**
     * Normalize a single chunk after byte-based splitting, before persistence
     * and embedding. Metadata is preserved; the original chunk is not mutated.
     */
    public function cleanChunk(TextChunk $chunk): TextChunk
    {
        return new TextChunk(
            $chunk->index,
            $this->clean($chunk->content),
            $chunk->pageNumber,
            $chunk->section,
            $chunk->clause,
        );
    }

    private function toValidUtf8(string $text): string
    {
        if ($text === '' || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        $result = '';
        $length = strlen($text);

        for ($i = 0; $i < $length;) {
            $sequenceLength = $this->utf8SequenceLength($text, $i, $length);

            if ($sequenceLength > 0) {
                // Valid sequence: preserve the original bytes exactly.
                $result .= substr($text, $i, $sequenceLength);
                $i += $sequenceLength;

                continue;
            }

            // Invalid leading byte, truncated sequence, or invalid continuation:
            // deterministically map the single byte to Windows-1252 (or U+FFFD for
            // undefined Windows-1252 bytes). No byte is discarded.
            $result .= $this->singleByteToUtf8(ord($text[$i]));
            $i++;
        }

        return $result;
    }

    /**
     * Return the byte length of a valid UTF-8 sequence at $offset, or 0 when the
     * bytes there are not a valid sequence. Validates the lead byte range, the
     * continuation bytes, and the full sequence (overlong/surrogate/range).
     */
    private function utf8SequenceLength(string $text, int $offset, int $length): int
    {
        $byte = ord($text[$offset]);

        $sequenceLength = match (true) {
            $byte <= 0x7F => 1,
            $byte >= 0xC2 && $byte <= 0xDF => 2,
            $byte >= 0xE0 && $byte <= 0xEF => 3,
            $byte >= 0xF0 && $byte <= 0xF4 => 4,
            default => 0,
        };

        if ($sequenceLength === 0 || $offset + $sequenceLength > $length) {
            return 0;
        }

        for ($index = 1; $index < $sequenceLength; $index++) {
            $continuation = ord($text[$offset + $index]);

            if ($continuation < 0x80 || $continuation > 0xBF) {
                return 0;
            }
        }

        $candidate = substr($text, $offset, $sequenceLength);

        return mb_check_encoding($candidate, 'UTF-8') ? $sequenceLength : 0;
    }

    /**
     * Deterministically map one non-UTF-8 byte to a UTF-8 character.
     * 0x00-0x7F pass through; 0x80-0x9F use the Windows-1252 table (undefined
     * entries become U+FFFD); 0xA0-0xFF map to the same code point (Latin-1).
     */
    private function singleByteToUtf8(int $byte): string
    {
        if ($byte <= 0x7F) {
            return chr($byte);
        }

        if (in_array($byte, [0x81, 0x8D, 0x8F, 0x90, 0x9D], true)) {
            return "\u{FFFD}";
        }

        if ($byte <= 0x9F) {
            $converted = @mb_convert_encoding(chr($byte), 'UTF-8', 'Windows-1252');

            if ($converted !== '' && mb_check_encoding($converted, 'UTF-8')) {
                return $converted;
            }

            return "\u{FFFD}";
        }

        return mb_chr($byte, 'UTF-8');
    }
}
