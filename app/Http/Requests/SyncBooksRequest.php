<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class SyncBooksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'min:1', 'max:150'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
            'async' => ['nullable', 'boolean'],
            'synced_at' => ['nullable', 'date'],
        ];
    }
}