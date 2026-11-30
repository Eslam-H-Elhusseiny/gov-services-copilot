<?php

namespace Tests\Unit;

use App\Domain\Copilot\Document\TextChunk;
use App\Domain\Copilot\Document\TextCleaner;
use PHPUnit\Framework\TestCase;

class TextCleanerTest extends TestCase
{
    private function cleaner(): TextCleaner
    {
        return new TextCleaner;
    }

    public function test_valid_utf8_is_unchanged(): void
    {
        $text = 'Valid UTF-8: café — مرحبا';
        $this->assertSame($text, $this->cleaner()->clean($text));
    }

    public function test_arabic_is_unchanged(): void
    {
        $text = 'المواطن يفقد بطاقة الهوية الوطنية';
        $this->assertSame($text, $this->cleaner()->clean($text));
    }

    public function test_windows_1252_bytes_are_converted(): void
    {
        $cleaned = $this->cleaner()->clean("Cost \x80\x94 5");

        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
        $this->assertStringContainsString('€', $cleaned);
        $this->assertStringContainsString('”', $cleaned);
    }

    public function test_mixed_arabic_and_windows_1252_is_preserved(): void
    {
        $cleaned = $this->cleaner()->clean("مرحبا \x80 العالم");

        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
        $this->assertStringContainsString('مرحبا', $cleaned);
        $this->assertStringContainsString('€', $cleaned);
    }

    public function test_line_endings_are_normalized(): void
    {
        $this->assertSame("a\nb\nc", $this->cleaner()->clean("a\r\nb\rc"));
    }

    public function test_surrounding_whitespace_is_trimmed(): void
    {
        $this->assertSame('hi', $this->cleaner()->clean("  \n hi \n "));
    }

    public function test_cleaning_is_idempotent(): void
    {
        $cleaner = $this->cleaner();
        $once = $cleaner->clean("مرحبا \x80 — café");
        $twice = $cleaner->clean($once);

        $this->assertSame($once, $twice);
    }

    public function test_output_is_always_valid_utf8(): void
    {
        $cleaned = $this->cleaner()->clean("mixed \x80 text — café مرحبا");
        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
    }

    public function test_clean_chunk_preserves_valid_utf8_and_metadata(): void
    {
        $chunk = new TextChunk(7, 'مرحبا café — English', 3, 'section', 'clause');

        $cleaned = $this->cleaner()->cleanChunk($chunk);

        $this->assertSame($chunk->content, $cleaned->content);
        $this->assertSame(7, $cleaned->index);
        $this->assertSame(3, $cleaned->pageNumber);
        $this->assertSame('section', $cleaned->section);
        $this->assertSame('clause', $cleaned->clause);
        $this->assertNotSame($chunk, $cleaned);
    }

    public function test_clean_chunk_repairs_lone_0x94(): void
    {
        $cleaned = $this->cleaner()->cleanChunk(new TextChunk(0, "Cost \x94 5", null, null, null));

        $this->assertTrue(mb_check_encoding($cleaned->content, 'UTF-8'));
        $this->assertStringContainsString('”', $cleaned->content);
        $this->assertStringNotContainsString("\x94", $cleaned->content);
    }

    public function test_clean_chunk_repairs_mixed_arabic_english_without_corrupting_adjacent_script(): void
    {
        $chunk = new TextChunk(0, "مرحبا \x80 العالم", null, null, null);

        $cleaned = $this->cleaner()->cleanChunk($chunk);

        $this->assertTrue(mb_check_encoding($cleaned->content, 'UTF-8'));
        $this->assertStringContainsString('مرحبا', $cleaned->content);
        $this->assertStringContainsString('العالم', $cleaned->content);
        $this->assertStringContainsString('€', $cleaned->content);
        $this->assertStringNotContainsString("\x80", $cleaned->content);
        // The original chunk is not mutated.
        $this->assertStringContainsString("\x80", $chunk->content);
    }

    public function test_clean_chunk_is_idempotent(): void
    {
        $chunk = new TextChunk(1, "مرحبا \x80 — café", 2, 's', 'c');

        $once = $this->cleaner()->cleanChunk($chunk);
        $twice = $this->cleaner()->cleanChunk($once);

        $this->assertSame($once->content, $twice->content);
        $this->assertSame($once->index, $twice->index);
        $this->assertSame($once->pageNumber, $twice->pageNumber);
        $this->assertSame($once->section, $twice->section);
        $this->assertSame($once->clause, $twice->clause);
    }

    public function test_valid_mixed_utf8_is_byte_for_byte_unchanged(): void
    {
        $text = 'مرحبا café — 日本語 naïve';

        $this->assertSame($text, $this->cleaner()->clean($text));
    }

    public function test_truncated_multibyte_sequence_is_handled_deterministically(): void
    {
        $cleaned = $this->cleaner()->clean("A\xE2\x80");

        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
        $this->assertStringContainsString('A', $cleaned);
        $this->assertStringContainsString("\u{00E2}", $cleaned); // 0xE2 -> â
        $this->assertStringContainsString('€', $cleaned);        // 0x80 -> €
    }

    public function test_invalid_continuation_does_not_corrupt_adjacent_utf8(): void
    {
        $cleaned = $this->cleaner()->clean("A\xE2\x28\xA1");

        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
        $this->assertStringContainsString('A', $cleaned);
        $this->assertStringContainsString("\u{00E2}", $cleaned);
        $this->assertStringContainsString('(', $cleaned);
        $this->assertStringContainsString("\u{00A1}", $cleaned); // 0xA1 -> ¡
    }

    public function test_invalid_leading_byte_is_repaired(): void
    {
        $cleaned = $this->cleaner()->clean("A\xFF B");

        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
        $this->assertStringContainsString("\u{00FF}", $cleaned); // 0xFF -> ÿ
    }

    public function test_undefined_windows_1252_byte_becomes_replacement_char(): void
    {
        $cleaned = $this->cleaner()->clean("A\x81 B");

        $this->assertTrue(mb_check_encoding($cleaned, 'UTF-8'));
        $this->assertStringContainsString("\u{FFFD}", $cleaned);
        $this->assertNotSame('', $cleaned);
    }

    public function test_isolated_0x94_and_0x80_are_repaired(): void
    {
        $cleaner = $this->cleaner();

        $quote = $cleaner->clean("A\x94 B");
        $euro = $cleaner->clean("A\x80 B");

        $this->assertTrue(mb_check_encoding($quote, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($euro, 'UTF-8'));
        $this->assertStringContainsString('”', $quote);
        $this->assertStringContainsString('€', $euro);
    }
}
