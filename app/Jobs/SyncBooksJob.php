<?php

namespace App\Jobs;

use App\Models\SyncLog;
use App\Services\OpenLibraryService;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class SyncBooksJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(
        public readonly string $query = 'laravel',
        public readonly int $limit = 10,
        public readonly ?int $syncLogId = null,
        public readonly ?string $syncTimestamp = null,
    ) {
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [5, 15, 30];
    }

    public function handle(OpenLibraryService $openLibraryService): void
    {
        $syncLog = $this->syncLogId !== null
            ? SyncLog::query()->find($this->syncLogId)
            : null;

        $timestamp = $this->syncTimestamp !== null
            ? CarbonImmutable::parse($this->syncTimestamp)
            : null;

        $openLibraryService->sync(
            query: $this->query,
            limit: $this->limit,
            syncTimestamp: $timestamp,
            existingSyncLog: $syncLog,
        );
    }

    public function failed(?Throwable $exception): void
    {
        if ($this->syncLogId === null) {
            return;
        }

        $syncLog = SyncLog::query()->find($this->syncLogId);

        if ($syncLog !== null) {
            $syncLog->update([
                'status' => 'failed',
                'finished_at' => CarbonImmutable::now(),
                'error_message' => $exception?->getMessage() ?? 'Queued sync job failed.',
            ]);
        }
    }
}