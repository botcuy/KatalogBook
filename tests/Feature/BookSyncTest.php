<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\SyncLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BookSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_crud_endpoints_follow_restful_conventions(): void
    {
        $create = $this->postJson('/api/books', [
            'title' => 'Belajar Laravel 13',
            'author_name' => 'Rizki',
            'first_publish_year' => 2026,
        ]);

        $create->assertStatus(201)
            ->assertJsonPath('data.title', 'Belajar Laravel 13');

        $bookId = $create->json('data.id');

        $this->getJson('/api/books')
            ->assertStatus(200)
            ->assertJsonFragment(['title' => 'Belajar Laravel 13']);

        $this->getJson("/api/books/{$bookId}")
            ->assertStatus(200)
            ->assertJsonPath('data.id', $bookId);

        $this->putJson("/api/books/{$bookId}", [
            'title' => 'Belajar Laravel 13 Edisi Revisi',
        ])
            ->assertStatus(200)
            ->assertJsonPath('data.title', 'Belajar Laravel 13 Edisi Revisi');

        $this->deleteJson("/api/books/{$bookId}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('books', ['id' => $bookId]);
    }

    public function test_sync_inserts_books_and_prevents_duplicates_using_work_key(): void
    {
        config(['services.open_library.retry_sleep_ms' => 0]);

        Http::fake([
            'openlibrary.org/*' => Http::response([
                'docs' => [
                    [
                        'key' => '/works/OL30423135W',
                        'title' => 'Laravel',
                        'author_name' => ['Sir Max Beerbohm'],
                        'first_publish_year' => 2019,
                    ],
                    [
                        'key' => '/works/OL22070359W',
                        'title' => 'Beginning Laravel',
                        'author_name' => ['Sanjib Sinha'],
                        'first_publish_year' => 2019,
                    ],
                ],
            ], 200),
        ]);

        $firstSync = $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 2,
            'synced_at' => '2026-12-22T15:00:00Z',
        ]);

        $firstSync->assertStatus(200)
            ->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.total_fetched', 2)
            ->assertJsonPath('data.total_inserted', 2)
            ->assertJsonPath('data.total_updated', 0);

        $secondSync = $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'limit' => 2,
            'synced_at' => '2026-12-22T15:10:00Z',
        ]);

        $secondSync->assertStatus(200)
            ->assertJsonPath('data.total_inserted', 0)
            ->assertJsonPath('data.total_updated', 2);

        $this->assertDatabaseCount('books', 2);

        $syncLog = SyncLog::query()->latest('id')->first();
        $this->assertNotNull($syncLog);
        $this->assertCount(2, $syncLog->books);
        $this->assertEquals($syncLog->id, Book::query()->first()->syncLog->id);
    }

    public function test_last_write_wins_conflict_resolution_based_on_synced_at(): void
    {
        config(['services.open_library.retry_sleep_ms' => 0]);

        Book::query()->create([
            'external_id' => '/works/OL999W',
            'title' => 'Judul Lokal Terbaru',
            'author_name' => 'Penulis Lokal',
            'first_publish_year' => 2025,
            'synced_at' => '2026-12-22 16:00:00',
        ]);

        Http::fake([
            'openlibrary.org/*' => Http::response([
                'docs' => [
                    [
                        'key' => '/works/OL999W',
                        'title' => 'Judul Dari Open Library',
                        'author_name' => ['Penulis Eksternal'],
                        'first_publish_year' => 2024,
                    ],
                ],
            ], 200),
        ]);

        // Sync dengan timestamp lebih lama -> data lokal harus menang
        $olderSync = $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'synced_at' => '2026-12-22T15:00:00Z',
        ]);

        $olderSync->assertStatus(200)
            ->assertJsonPath('data.total_updated', 0);

        $this->assertDatabaseHas('books', [
            'external_id' => '/works/OL999W',
            'title' => 'Judul Lokal Terbaru',
        ]);

        // Sync dengan timestamp lebih baru -> data API menggantikan data lokal
        $newerSync = $this->postJson('/api/books/sync', [
            'q' => 'laravel',
            'synced_at' => '2026-12-22T17:00:00Z',
        ]);

        $newerSync->assertStatus(200)
            ->assertJsonPath('data.total_updated', 1);

        $this->assertDatabaseHas('books', [
            'external_id' => '/works/OL999W',
            'title' => 'Judul Dari Open Library',
        ]);
    }

    public function test_http_429_rate_limit_retries_with_backoff_and_succeeds(): void
    {
        config(['services.open_library.retry_sleep_ms' => 0]);

        Http::fake([
            'openlibrary.org/*' => Http::sequence()
                ->push(['error' => 'rate limited'], 429, ['Retry-After' => '1'])
                ->push([
                    'docs' => [
                        [
                            'key' => '/works/OL1W',
                            'title' => 'Laravel Retry Success',
                            'author_name' => ['Taylor Otwell'],
                            'first_publish_year' => 2020,
                        ],
                    ],
                ], 200),
        ]);

        $response = $this->postJson('/api/books/sync', ['q' => 'laravel']);

        $response->assertStatus(200)
            ->assertJsonPath('data.status', 'success')
            ->assertJsonPath('data.total_inserted', 1);

        Http::assertSentCount(2);
    }

    public function test_persistent_http_429_records_error_message_in_sync_logs(): void
    {
        config([
            'services.open_library.retry_sleep_ms' => 0,
            'services.open_library.retry_times' => 2,
        ]);

        Http::fake([
            'openlibrary.org/*' => Http::response('Too Many Requests', 429),
        ]);

        $response = $this->postJson('/api/books/sync', ['q' => 'laravel']);

        $response->assertStatus(429)
            ->assertJsonPath('data.status', 'failed');

        $log = SyncLog::query()->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('HTTP 429', (string) $log->error_message);
    }

    public function test_connection_timeout_records_error_message_in_sync_logs(): void
    {
        config([
            'services.open_library.retry_sleep_ms' => 0,
            'services.open_library.retry_times' => 2,
        ]);

        Http::fake([
            'openlibrary.org/*' => static function () {
                throw new ConnectionException('cURL error 28: Operation timed out');
            },
        ]);

        $response = $this->postJson('/api/books/sync', ['q' => 'laravel']);

        $response->assertStatus(504)
            ->assertJsonPath('data.status', 'failed');

        $log = SyncLog::query()->latest('id')->first();
        $this->assertNotNull($log);
        $this->assertStringContainsString('timeout', strtolower((string) $log->error_message));
    }
}