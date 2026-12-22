<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncLog extends Model
{
    protected $fillable = [
        'query',
        'status',
        'started_at',
        'finished_at',
        'total_fetched',
        'total_inserted',
        'total_updated',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'total_fetched' => 'integer',
            'total_inserted' => 'integer',
            'total_updated' => 'integer',
        ];
    }

    public function books(): HasMany
    {
        return $this->hasMany(Book::class);
    }
}