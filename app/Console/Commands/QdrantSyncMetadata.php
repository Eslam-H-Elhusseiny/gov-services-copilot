<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class QdrantSyncMetadata extends Command
{
    protected $signature = 'copilot:qdrant-sync-metadata';

    protected $description = 'Backfill page/section/clause/source metadata into existing Qdrant payloads.';

    public function handle(): int
    {
        $base = rtrim((string) config('vector.url'), '/');
        $collection = (string) config('vector.collection');

        $rows = DB::table('document_chunks as c')
            ->join('document_versions as v', 'v.id', '=', 'c.document_version_id')
            ->join('documents as d', 'd.id', '=', 'v.document_id')
            ->where('v.status', 'indexed')
            ->orderBy('c.id')
            ->get(['c.id', 'c.document_version_id', 'c.page_number', 'c.section', 'c.clause', 'v.document_id', 'd.filename']);

        $examined = $updated = $missing = $errors = 0;
        $skipped = DB::table('document_chunks')->count() - $rows->count();

        foreach ($rows as $r) {
            $examined++;

            $payload = [
                'document_id' => (int) $r->document_id,
                'document_version_id' => (int) $r->document_version_id,
                'chunk_id' => (int) $r->id,
                'page_number' => $r->page_number,
                'section' => $r->section,
                'clause' => $r->clause,
                'source_filename' => $r->filename,
            ];

            try {
                $response = Http::timeout(10)->post($base.'/collections/'.$collection.'/points/payload?wait=true', [
                    'points' => [(int) $r->id],
                    'payload' => $payload,
                ]);
            } catch (\Throwable $e) {
                $errors++;

                continue;
            }

            if ($response->status() === 404) {
                $missing++;

                continue;
            }

            if ($response->status() >= 400) {
                $errors++;

                continue;
            }

            $updated++;
        }

        $this->info("examined={$examined} updated={$updated} missing={$missing} skipped={$skipped} errors={$errors}");

        return $errors > 0 ? 1 : 0;
    }
}
