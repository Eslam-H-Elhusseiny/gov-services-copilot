<?php

namespace Database\Seeders;

use App\Models\ModelPricing;
use Illuminate\Database\Seeder;

class ModelPricingSeeder extends Seeder
{
    /**
     * Prices are USD per 1,000 tokens, derived from official provider pricing
     * (USD per 1M tokens / 1000). Verified 2026-12-03 from:
     * - Groq: https://console.groq.com/docs/models
     * - Gemini: https://ai.google.dev/gemini-api/docs/pricing
     * Idempotent: keyed by provider + model + effective_from.
     */
    public function run(): void
    {
        $effectiveFrom = '2026-12-03';

        $rows = [
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'input_price_per_1k' => 0.00015, 'output_price_per_1k' => 0.0006, 'currency' => 'USD', 'effective_from' => $effectiveFrom],
            ['provider' => 'groq', 'model' => 'openai/gpt-oss-20b', 'input_price_per_1k' => 0.000075, 'output_price_per_1k' => 0.0003, 'currency' => 'USD', 'effective_from' => $effectiveFrom],
            ['provider' => 'groq', 'model' => 'qwen/qwen3.8-27b', 'input_price_per_1k' => 0.0008, 'output_price_per_1k' => 0.004, 'currency' => 'USD', 'effective_from' => $effectiveFrom],
            ['provider' => 'gemini', 'model' => 'gemini-3.5-flash-lite', 'input_price_per_1k' => 0.0003, 'output_price_per_1k' => 0.0025, 'currency' => 'USD', 'effective_from' => $effectiveFrom],
        ];

        foreach ($rows as $row) {
            $existing = ModelPricing::query()
                ->where('provider', $row['provider'])
                ->where('model', $row['model'])
                ->whereDate('effective_from', $row['effective_from'])
                ->first();

            if ($existing !== null) {
                // Same provider + model + effective_from: update in place (idempotent).
                $existing->update([
                    'input_price_per_1k' => $row['input_price_per_1k'],
                    'output_price_per_1k' => $row['output_price_per_1k'],
                    'currency' => $row['currency'],
                    'effective_to' => null,
                ]);

                continue;
            }

            // New effective_from: create a new pricing period, preserving history.
            ModelPricing::create([
                'provider' => $row['provider'],
                'model' => $row['model'],
                'input_price_per_1k' => $row['input_price_per_1k'],
                'output_price_per_1k' => $row['output_price_per_1k'],
                'currency' => $row['currency'],
                'effective_from' => $row['effective_from'],
                'effective_to' => null,
                'created_at' => now(),
            ]);
        }
    }
}
