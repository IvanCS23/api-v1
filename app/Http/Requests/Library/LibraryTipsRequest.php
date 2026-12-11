<?php

namespace App\Http\Requests\Library;

use App\Http\Requests\Library\Concerns\LibraryValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/library/tips: categoría opcional y límite 1–10 (por omisión 3). */
class LibraryTipsRequest extends FormRequest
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
            'limit' => ['nullable', 'integer', 'between:1,10'],
        ];
    }
}
