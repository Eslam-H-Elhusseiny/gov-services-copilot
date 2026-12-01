<?php

namespace App\Application\Copilot\Answer;

/**
 * Shared citation analysis for generated answers and workflow drafts.
 *
 * Extracted verbatim from GenerateAnswer so both paths share one implementation.
 * No new formats or stricter rules are introduced.
 */
final class CitationValidator
{
    /**
     * @param  array<int, RetrievedChunk>  $chunks
     * @return array{raw_markers: array<int, string>, parsed_ids: array<int, int>, valid_ids: array<int, int>, invalid_ids: array<int, int>, state: string}
     */
    public function analyze(string $text, array $chunks): array
    {
        $map = [];

        foreach ($chunks as $index => $chunk) {
            $map[$index + 1] = $chunk->id;
        }

        preg_match_all('/\[(\d+)\]|【(\d+)】/u', $text, $matches, PREG_SET_ORDER);

        $parsed = [];
        $rawMarkers = [];

        foreach ($matches as $match) {
            $rawMarkers[] = $match[0];
            $parsed[] = (int) ($match[1] !== '' ? $match[1] : $match[2]);
        }

        $valid = [];
        $invalid = [];

        foreach ($parsed as $key) {
            if (isset($map[$key])) {
                $valid[] = $map[$key];
            } else {
                $invalid[] = $key;
            }
        }

        $valid = array_values(array_unique($valid));
        $invalid = array_values(array_unique($invalid));

        $state = 'none';

        if ($rawMarkers !== []) {
            if ($valid !== [] && $invalid === []) {
                $state = 'all_valid';
            } elseif ($valid !== [] && $invalid !== []) {
                $state = 'some_invalid';
            } else {
                $state = 'all_invalid';
            }
        }

        return [
            'raw_markers' => $rawMarkers,
            'parsed_ids' => $parsed,
            'valid_ids' => $valid,
            'invalid_ids' => $invalid,
            'state' => $state,
        ];
    }
}
