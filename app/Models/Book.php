<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Book extends Model
{
    protected $fillable = [
        'sync_log_id',
        'external_id',
        'title',
        'author_name',
        'first_publish_year',
        'synced_at',
    ];

    protected function casts(): array
    {
        return [
            'first_publish_year' => 'integer',
            'synced_at' => 'datetime',
        ];
    }

    public function syncLog(): BelongsTo
    {
        return $this->belongsTo(SyncLog::class);
    }
}