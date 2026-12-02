<?php

namespace App\Application\Copilot\Tools;

/**
 * Minimal FR-04 tool allowlist contract.
 *
 * Tools are explicit, read-only application services invoked by agents; there
 * is no registry, discovery, or autonomous tool loop.
 */
interface WorkflowTool
{
    public function name(): string;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function execute(int $userId, array $input): array;
}
