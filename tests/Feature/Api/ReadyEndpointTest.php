<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Domain\Copilot\Vector\VectorIndex;
use App\Domain\Copilot\Vector\VectorPoint;
use App\Http\Controllers\Api\HealthController;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ReadyEndpointTest extends TestCase
{
    private function fakeVector(bool $ready): VectorIndex
    {
        return new class($ready) implements VectorIndex
        {
            public function __construct(private bool $ready) {}

            public function ensureCollection(): void {}

            public function upsert(VectorPoint $point): void {}

            public function delete(int $pointId): void {}

            public function search(array $vector, int $limit = 5): array
            {
                return [];
            }

            public function isReady(): bool
            {
                return $this->ready;
            }
        };
    }

    private function controller(bool $mysql): HealthController
    {
        return new class($mysql) extends HealthController
        {
            public function __construct(private bool $mysql) {}

            protected function mysqlReady(): bool
            {
                return $this->mysql;
            }
        };
    }

    private function invokeReady(bool $mysql, bool $qdrant): TestResponse
    {
        return new TestResponse($this->controller($mysql)->ready($this->fakeVector($qdrant)));
    }

    public function test_ready_returns_200_when_all_dependencies_healthy(): void
    {
        $this->invokeReady(true, true)
            ->assertStatus(200)
            ->assertJson(['status' => 'ok', 'checks' => ['mysql' => true, 'qdrant' => true]]);
    }

    public function test_ready_returns_503_when_mysql_unavailable(): void
    {
        $this->invokeReady(false, true)
            ->assertStatus(503)
            ->assertJson(['status' => 'error', 'checks' => ['mysql' => false, 'qdrant' => true]]);
    }

    public function test_ready_returns_503_when_qdrant_unavailable(): void
    {
        $this->invokeReady(true, false)
            ->assertStatus(503)
            ->assertJson(['status' => 'error', 'checks' => ['mysql' => true, 'qdrant' => false]]);
    }

    public function test_ready_returns_503_when_both_unavailable(): void
    {
        $this->invokeReady(false, false)
            ->assertStatus(503)
            ->assertJson(['status' => 'error', 'checks' => ['mysql' => false, 'qdrant' => false]]);
    }

    public function test_ready_response_contains_only_status_and_checks(): void
    {
        $response = $this->invokeReady(false, false);

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('password', $body);
        $this->assertStringNotContainsString('exception', $body);
        $this->assertArrayNotHasKey('exception', json_decode($body, true));
    }

    public function test_up_liveness_remains_available(): void
    {
        $this->get('/up')->assertOk();
    }
}
