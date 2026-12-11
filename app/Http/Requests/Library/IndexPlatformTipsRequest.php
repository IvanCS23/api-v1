<?php

namespace App\Http\Requests\Library;

use App\Http\Requests\Library\Concerns\AuthorizesLibraryManagement;
use App\Http\Requests\Library\Concerns\LibraryValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** GET /api/platform/library/tips (sólo el operador): todos los tips, por categoría. */
class IndexPlatformTipsRequest extends FormRequest
{
    use AuthorizesLibraryManagement, LibraryValidationMessages;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'category_id' => ['nullable', 'integer', Rule::exists('library_category', 'id')],
        ];
    }
}
