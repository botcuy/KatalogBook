<?php

use App\Http\Controllers\Api\BookController;
use App\Http\Controllers\Api\SyncLogController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/books/sync', [BookController::class, 'sync'])->name('books.sync');
Route::apiResource('books', BookController::class);
Route::apiResource('sync-logs', SyncLogController::class)->only(['index', 'show']);