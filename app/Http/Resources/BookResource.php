<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BookResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sync_log_id' => $this->sync_log_id,
            'external_id' => $this->external_id,
            'title' => $this->title,
            'author_name' => $this->author_name,
            'first_publish_year' => $this->first_publish_year,
            'synced_at' => $this->synced_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'sync_log' => $this->whenLoaded('syncLog', fn () => $this->syncLog === null ? null : [
                'id' => $this->syncLog->id,
                'query' => $this->syncLog->query,
                'status' => $this->syncLog->status,
                'started_at' => $this->syncLog->started_at?->toIso8601String(),
                'finished_at' => $this->syncLog->finished_at?->toIso8601String(),
            ]),
        ];
    }
}