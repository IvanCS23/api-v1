<?php

namespace App\Http\Requests\Library;

use App\Http\Requests\Library\Concerns\AuthorizesLibraryManagement;
use App\Http\Requests\Library\Concerns\LibraryValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/platform/library/categories y PUT .../categories/{id}
 * (sólo el operador). Nombre único; al editar se ignora la propia categoría.
 */
class StoreLibraryCategoryRequest extends FormRequest
{
    use AuthorizesLibraryManagement, LibraryValidationMessages;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'name' => [
                'required', 'string', 'min:1', 'max:155',
                Rule::unique('library_category', 'name')->ignore($id === null ? null : (int) $id),
            ],
        ];
    }
}
