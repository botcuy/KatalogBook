<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreBookRequest;
use App\Http\Requests\SyncBooksRequest;
use App\Http\Requests\UpdateBookRequest;
use App\Http\Resources\BookResource;
use App\Http\Resources\SyncLogResource;
use App\Jobs\SyncBooksJob;
use App\Models\Book;
use App\Models\SyncLog;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BookController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $search = trim((string) $request->query('search', ''));
        $perPage = min(max((int) $request->query('per_page', 15), 1), 100);

        $books = Book::query()
            ->with('syncLog')
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($subQuery) use ($search) {
                    $subQuery->where('title', 'like', "%{$search}%")
                        ->orWhere('author_name', 'like', "%{$search}%")
                        ->orWhere('external_id', 'like', "%{$search}%");
                });
            })
            ->latest('id')
            ->paginate($perPage);

        return BookResource::collection($books);
    }

    public function store(StoreBookRequest $request): JsonResponse
    {
        $data = $request->validated();
        $data['synced_at'] ??= now();

        $book = Book::query()->create($data);

        return (new BookResource($book->load('syncLog')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Book $book): BookResource
    {
        return new BookResource($book->load('syncLog'));
    }

    public function update(UpdateBookRequest $request, Book $book): BookResource
    {
        $data = $request->validated();
        $data['synced_at'] ??= now();

        $book->update($data);

        return new BookResource($book->fresh('syncLog'));
    }

    public function destroy(Book $book): JsonResponse
    {
        $book->delete();

        return response()->json([
            'message' => 'Book deleted successfully.',
        ], 200);
    }

    public function sync(SyncBooksRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $query = trim((string) ($validated['q'] ?? 'laravel'));
        $limit = (int) ($validated['limit'] ?? 10);
        $async = (bool) ($validated['async'] ?? false);
        $syncTimestamp = isset($validated['synced_at'])
            ? CarbonImmutable::parse((string) $validated['synced_at'])->toIso8601String()
            : null;

        $syncLog = SyncLog::query()->create([
            'query' => $query,
            'status' => $async ? 'queued' : 'running',
            'started_at' => CarbonImmutable::now(),
            'total_fetched' => 0,
            'total_inserted' => 0,
            'total_updated' => 0,
        ]);

        if ($async) {
            SyncBooksJob::dispatch($query, $limit, $syncLog->id, $syncTimestamp);

            return (new SyncLogResource($syncLog))
                ->additional(['message' => 'Synchronization job queued.'])
                ->response()
                ->setStatusCode(202);
        }

        SyncBooksJob::dispatchSync($query, $limit, $syncLog->id, $syncTimestamp);

        $syncLog = $syncLog->fresh('books');
        $statusCode = $this->resolveSyncHttpStatus($syncLog);

        return (new SyncLogResource($syncLog))
            ->additional([
                'message' => $syncLog->status === 'success'
                    ? 'Books synchronized successfully.'
                    : 'Books synchronization failed.',
            ])
            ->response()
            ->setStatusCode($statusCode);
    }

    protected function resolveSyncHttpStatus(SyncLog $syncLog): int
    {
        if ($syncLog->status === 'success') {
            return 200;
        }

        $error = (string) $syncLog->error_message;

        if (str_contains($error, 'HTTP 429')) {
            return 429;
        }

        if (str_contains(strtolower($error), 'timeout')) {
            return 504;
        }

        return 502;
    }
}