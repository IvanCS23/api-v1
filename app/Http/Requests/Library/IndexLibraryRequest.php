<?php

namespace App\Http\Requests\Library;

use App\Enums\LibraryTypeKey;
use App\Http\Requests\Library\Concerns\LibraryValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/library: filtros de la lista (sin contenido). */
class IndexLibraryRequest extends FormRequest
{
    use LibraryValidationMessages;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category_id' => ['nullable', 'integer', Rule::exists('library_category', 'id')],
            'type' => ['nullable', Rule::enum(LibraryTypeKey::class)],
            'search' => ['nullable', 'string', 'max:155'],
            'per_page' => ['nullable', 'integer', 'between:1,50'],
        ];
    }
}
