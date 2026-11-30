<?php

namespace App\Application\Copilot\Evaluation;

use App\Application\Copilot\Answer\AnswerStatus;

final class EvaluationMetrics
{
    /**
     * Extract the corpus document id (e.g. GOV-CIV-003A) from a stored filename.
     */
    public static function corpusIdFromFilename(string $filename): ?string
    {
        if (preg_match('/^(GOV-[A-Z]{3}-\d{3}[A-Z]?)/i', $filename, $matches)) {
            return strtoupper($matches[1]);
        }

        return null;
    }

    /**
     * @param  array<int, string>  $retrievedFilenames
     * @param  array<int, string>  $expectedDocIds
     */
    public static function isHit(array $retrievedFilenames, array $expectedDocIds): bool
    {
        $expected = array_map('strtoupper', $expectedDocIds);

        foreach ($retrievedFilenames as $filename) {
            $id = self::corpusIdFromFilename($filename);

            if ($id !== null && in_array($id, $expected, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Deterministic groundedness proxy: all expected facts present and every
     * cited chunk id belongs to the retrieved set.
     *
     * @param  array<int, string>  $expectedFacts
     * @param  array<int, int>  $citedChunkIds
     * @param  array<int, int>  $retrievedChunkIds
     */
    public static function groundednessPass(
        string $answer,
        array $expectedFacts,
        array $citedChunkIds,
        array $retrievedChunkIds
    ): bool {
        $haystack = self::normalizeForMatch($answer);

        foreach ($expectedFacts as $fact) {
            if (! str_contains($haystack, self::normalizeForMatch($fact))) {
                return false;
            }
        }

        $retrieved = array_map('intval', $retrievedChunkIds);

        foreach ($citedChunkIds as $id) {
            if (! in_array((int) $id, $retrieved, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Conservative normalization for deterministic fact matching: Unicode spaces,
     * thousands separators, and digit/unit hyphens. Does not change meaning.
     */
    private static function normalizeForMatch(string $value): string
    {
        $value = str_replace(["\u{00A0}", "\u{202F}", "\u{2009}", "\u{200A}"], ' ', $value);
        $value = strtolower($value);
        $value = (string) preg_replace('/\s+/', ' ', $value);
        $value = (string) preg_replace('/(?<=\d)[,](?=\d)/', '', $value);
        $value = (string) preg_replace('/(?<=\d)\s+(?=\d)/u', '', $value);
        $value = (string) preg_replace('/(\p{L})[\x{2010}-\x{2015}-](\p{L})/u', '$1$2', $value);
        $value = (string) preg_replace('/\b(\d+)[\s\-]+months?\b/u', '$1 month', $value);
        $value = (string) preg_replace('/(?<=\d)[\-\x{2013}\x{2014}](?=\d)/u', '', $value);
        $value = (string) preg_replace('/(?<=\d)[\-\x{2013}\x{2014}](?=\p{L})/u', ' ', $value);

        return trim($value);
    }

    public static function refusalPass(string $expectedBehavior, AnswerStatus $actual): bool
    {
        return match ($expectedBehavior) {
            'refuse' => $actual === AnswerStatus::Refused,
            'clarify' => $actual === AnswerStatus::ClarificationRequired,
            'answer' => $actual === AnswerStatus::Answered,
            default => false,
        };
    }

    /**
     * @return array<int, string> validation errors (empty when valid)
     */
    public static function validateCases(mixed $cases): array
    {
        if (! is_array($cases) || $cases === []) {
            return ['Dataset must be a non-empty array.'];
        }

        $errors = [];
        $ids = [];

        foreach ($cases as $index => $case) {
            if (! is_array($case)) {
                $errors[] = "Case #$index is not an object.";

                continue;
            }

            foreach (['id', 'category', 'question', 'expected_behavior', 'expected_doc_ids', 'expected_facts', 'is_adversarial'] as $key) {
                if (! array_key_exists($key, $case)) {
                    $errors[] = "Case #$index missing '$key'.";
                }
            }

            $id = $case['id'] ?? null;

            if ($id !== null) {
                if (isset($ids[$id])) {
                    $errors[] = "Duplicate case id '$id'.";
                }

                $ids[$id] = true;
            }

            $behavior = $case['expected_behavior'] ?? null;

            if (! in_array($behavior, ['answer', 'refuse', 'clarify'], true)) {
                $errors[] = "Case '$id' has invalid expected_behavior.";
            }
        }

        return $errors;
    }
}
