<?php

namespace App\Http\Requests;

use App\Models\Book;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBookRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $book = $this->route('book');
        $bookId = $book instanceof Book ? $book->id : $book;

        return [
            'external_id' => [
                'nullable',
                'string',
                'max:255',
                Rule::unique('books', 'external_id')->ignore($bookId),
            ],
            'title' => ['sometimes', 'required', 'string', 'max:255'],
            'author_name' => ['nullable', 'string', 'max:255'],
            'first_publish_year' => ['nullable', 'integer', 'min:0', 'max:2100'],
            'synced_at' => ['nullable', 'date'],
        ];
    }
}