<?php

namespace App\Http\Controllers\Api;

use App\Domain\Copilot\Vector\VectorIndex;
use App\Http\Controllers\Controller;
use Illuminate\Database\MySqlConnection;
use Illuminate\Http\JsonResponse;
use Throwable;

class HealthController extends Controller
{
    public function ready(VectorIndex $vectorIndex): JsonResponse
    {
        $mysql = $this->mysqlReady();
        $qdrant = $this->qdrantReady($vectorIndex);

        $ok = $mysql && $qdrant;

        return response()->json([
            'status' => $ok ? 'ok' : 'error',
            'checks' => [
                'mysql' => $mysql,
                'qdrant' => $qdrant,
            ],
        ], $ok ? 200 : 503);
    }

    protected function mysqlReady(): bool
    {
        try {
            $name = (string) config('database.default');
            $config = (array) config("database.connections.$name");

            $connection = new MySqlConnection(
                app('db.factory')->make($config),
                $config['database'] ?? '',
                $config['prefix'] ?? '',
            );

            $connection->getPdo();

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function qdrantReady(VectorIndex $vectorIndex): bool
    {
        try {
            return $vectorIndex->isReady();
        } catch (Throwable) {
            return false;
        }
    }
}
