<?php

namespace App\Http\Requests\Library;

use App\Http\Requests\Library\Concerns\AuthorizesLibraryManagement;
use App\Http\Requests\Library\Concerns\LibraryValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/platform/library/tips (sólo el operador). PUT usa las mismas
 * reglas con `sometimes` (UpdateTipRequest). Texto plano o Markdown, hasta
 * 1000 caracteres.
 */
class StoreTipRequest extends FormRequest
{
    use AuthorizesLibraryManagement, LibraryValidationMessages;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'library_category_id' => [...$this->presence(), 'integer', Rule::exists('library_category', 'id')],
            'title' => [...$this->presence(), 'string', 'min:1', 'max:155'],
            'content' => [...$this->presence(), 'string', 'min:1', 'max:1000'],
        ];
    }

    /** @return list<string> */
    protected function presence(): array
    {
        return ['required'];
    }
}
