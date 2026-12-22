<?php

namespace App\Services;

use App\Models\Book;
use App\Models\SyncLog;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class OpenLibraryService
{
    public function sync(
        string $query = 'laravel',
        int $limit = 10,
        ?CarbonInterface $syncTimestamp = null,
        ?SyncLog $existingSyncLog = null,
    ): SyncLog {
        $startedAt = CarbonImmutable::now();

        $syncLog = $existingSyncLog ?? SyncLog::query()->create([
            'query' => $query,
            'status' => 'running',
            'started_at' => $startedAt,
            'total_fetched' => 0,
            'total_inserted' => 0,
            'total_updated' => 0,
        ]);

        if ($existingSyncLog !== null) {
            $syncLog->update([
                'query' => $query,
                'status' => 'running',
                'started_at' => $startedAt,
                'finished_at' => null,
                'error_message' => null,
            ]);
        }

        try {
            $docs = $this->fetchBooks($query, $limit);
            $incomingSyncedAt = $syncTimestamp !== null
                ? CarbonImmutable::instance($syncTimestamp)
                : CarbonImmutable::now();

            $counts = $this->persistBooks($docs, $syncLog, $incomingSyncedAt);

            $syncLog->update([
                'status' => 'success',
                'finished_at' => CarbonImmutable::now(),
                'total_fetched' => count($docs),
                'total_inserted' => $counts['inserted'],
                'total_updated' => $counts['updated'],
                'error_message' => null,
            ]);
        } catch (Throwable $exception) {
            $syncLog->update([
                'status' => 'failed',
                'finished_at' => CarbonImmutable::now(),
                'error_message' => $this->formatErrorMessage($exception),
            ]);
        }

        return $syncLog->fresh();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function fetchBooks(string $query, int $limit = 10): array
    {
        $baseUrl = (string) config('services.open_library.base_url', 'https://openlibrary.org');
        $timeout = (int) config('services.open_library.timeout', 15);
        $connectTimeout = (int) config('services.open_library.connect_timeout', 5);
        $retryTimes = (int) config('services.open_library.retry_times', 3);
        $retrySleepMs = (int) config('services.open_library.retry_sleep_ms', 1000);
        $userAgent = (string) config('services.open_library.user_agent', 'KatalogBook/1.0');

        $response = Http::baseUrl($baseUrl)
            ->timeout($timeout)
            ->connectTimeout($connectTimeout)
            ->withHeaders([
                'Accept' => 'application/json',
                'User-Agent' => $userAgent,
            ])
            ->retry(
                $retryTimes,
                function (int $attempt, Throwable $exception) use ($retrySleepMs): int {
                    if ($retrySleepMs <= 0) {
                        return 0;
                    }

                    // Tangani HTTP 429 menggunakan header Retry-After jika tersedia
                    if ($exception instanceof RequestException && $exception->response->status() === 429) {
                        $retryAfter = $exception->response->header('Retry-After');
                        if (is_numeric($retryAfter)) {
                            return min(max(1, (int) $retryAfter) * 1000, 30000);
                        }
                    }

                    // Exponential backoff untuk 429, timeout, atau 5xx
                    return min($retrySleepMs * (2 ** max(0, $attempt - 1)), 30000);
                },
                function (Throwable $exception): bool {
                    if ($exception instanceof ConnectionException) {
                        return true;
                    }

                    if ($exception instanceof RequestException) {
                        return in_array($exception->response->status(), [429, 500, 502, 503, 504], true);
                    }

                    return false;
                },
                throw: true,
            )
            ->get('/search.json', [
                'q' => $query,
                'limit' => $limit,
                'fields' => 'key,title,author_name,first_publish_year',
            ]);

        $docs = $response->json('docs', []);

        return is_array($docs) ? array_values(array_filter($docs, 'is_array')) : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $docs
     * @return array{inserted: int, updated: int}
     */
    protected function persistBooks(array $docs, SyncLog $syncLog, CarbonImmutable $incomingSyncedAt): array
    {
        return DB::transaction(function () use ($docs, $syncLog, $incomingSyncedAt): array {
            $inserted = 0;
            $updated = 0;

            foreach ($docs as $doc) {
                $mapped = $this->mapDocToBookAttributes($doc);

                if ($mapped === null) {
                    continue;
                }

                $existing = Book::query()
                    ->where('external_id', $mapped['external_id'])
                    ->first();

                if ($existing === null) {
                    Book::query()->create([
                        'sync_log_id' => $syncLog->id,
                        'external_id' => $mapped['external_id'],
                        'title' => $mapped['title'],
                        'author_name' => $mapped['author_name'],
                        'first_publish_year' => $mapped['first_publish_year'],
                        'synced_at' => $incomingSyncedAt,
                    ]);
                    $inserted++;

                    continue;
                }

                // Aturan konflik Last-Write-Wins berbasis synced_at
                $shouldOverwrite = $existing->synced_at === null
                    || $incomingSyncedAt->greaterThan($existing->synced_at);

                if ($shouldOverwrite) {
                    $existing->update([
                        'sync_log_id' => $syncLog->id,
                        'title' => $mapped['title'],
                        'author_name' => $mapped['author_name'],
                        'first_publish_year' => $mapped['first_publish_year'],
                        'synced_at' => $incomingSyncedAt,
                    ]);
                    $updated++;
                }
            }

            return [
                'inserted' => $inserted,
                'updated' => $updated,
            ];
        });
    }

    /**
     * @param  array<string, mixed>  $doc
     * @return array{external_id: string, title: string, author_name: ?string, first_publish_year: ?int}|null
     */
    protected function mapDocToBookAttributes(array $doc): ?array
    {
        $workKey = trim((string) ($doc['key'] ?? $doc['work_key'] ?? ''));
        $title = Str::limit(trim((string) ($doc['title'] ?? '')), 255, '');

        if ($workKey === '' || $title === '') {
            return null;
        }

        $rawAuthor = $doc['author_name'] ?? null;
        $authorName = null;

        if (is_array($rawAuthor)) {
            $authors = array_values(array_filter(array_map(
                static fn (mixed $item): string => trim((string) $item),
                $rawAuthor,
            ), static fn (string $item): bool => $item !== ''));

            if ($authors !== []) {
                $authorName = Str::limit(implode(', ', $authors), 255, '');
            }
        } elseif (is_string($rawAuthor) && trim($rawAuthor) !== '') {
            $authorName = Str::limit(trim($rawAuthor), 255, '');
        }

        $firstPublishYear = isset($doc['first_publish_year']) && is_numeric($doc['first_publish_year'])
            ? (int) $doc['first_publish_year']
            : null;

        return [
            'external_id' => Str::limit($workKey, 255, ''),
            'title' => $title,
            'author_name' => $authorName,
            'first_publish_year' => $firstPublishYear,
        ];
    }

    protected function formatErrorMessage(Throwable $exception): string
    {
        if ($exception instanceof RequestException) {
            $status = $exception->response->status();
            $body = Str::limit(trim($exception->response->body()), 500);

            return "HTTP {$status} from Open Library API".($body !== '' ? ": {$body}" : '');
        }

        if ($exception instanceof ConnectionException) {
            return 'Connection/timeout error while calling Open Library API: '.$exception->getMessage();
        }

        return $exception->getMessage();
    }
}