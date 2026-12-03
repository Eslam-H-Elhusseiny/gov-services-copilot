<?php

declare(strict_types=1);

namespace Tests\Feature\Observability;

use App\Models\ModelPricing;
use Database\Seeders\ModelPricingSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModelPricingSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeder_creates_expected_pricing_records(): void
    {
        $this->seed(ModelPricingSeeder::class);

        $this->assertSame(4, ModelPricing::count());
        $this->assertDatabaseHas('model_pricing', ['provider' => 'groq', 'model' => 'openai/gpt-oss-120b', 'currency' => 'USD']);
        $this->assertDatabaseHas('model_pricing', ['provider' => 'groq', 'model' => 'openai/gpt-oss-20b']);
        $this->assertDatabaseHas('model_pricing', ['provider' => 'groq', 'model' => 'qwen/qwen3.8-27b']);
        $this->assertDatabaseHas('model_pricing', ['provider' => 'gemini', 'model' => 'gemini-3.5-flash-lite']);
    }

    public function test_seeder_is_idempotent(): void
    {
        $this->seed(ModelPricingSeeder::class);
        $this->seed(ModelPricingSeeder::class);

        $this->assertSame(4, ModelPricing::count());
    }

    public function test_new_effective_date_preserves_previous_pricing(): void
    {
        $this->seed(ModelPricingSeeder::class);

        ModelPricing::create([
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_price_per_1k' => 0.0002, 'output_price_per_1k' => 0.0008,
            'currency' => 'USD', 'effective_from' => '2027-01-01', 'created_at' => now(),
        ]);

        // Re-running the seeder (effective_from 2026-12-03) must not touch the 2027 row.
        $this->seed(ModelPricingSeeder::class);

        $this->assertSame(5, ModelPricing::count());
        $this->assertDatabaseHas('model_pricing', [
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_price_per_1k' => 0.0002,
        ]);
        $this->assertDatabaseHas('model_pricing', [
            'provider' => 'groq', 'model' => 'openai/gpt-oss-120b',
            'input_price_per_1k' => 0.00015,
        ]);
        $this->assertSame(2, ModelPricing::where('provider', 'groq')->where('model', 'openai/gpt-oss-120b')->count());
    }
}
