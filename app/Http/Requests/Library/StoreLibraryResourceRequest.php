<?php

namespace App\Http\Requests\Library;

use App\Enums\LibraryTypeKey;
use App\Http\Requests\Library\Concerns\AuthorizesLibraryManagement;
use App\Http\Requests\Library\Concerns\LibraryValidationMessages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /api/platform/library (sólo el operador, Gate manage-library).
 * PUT usa las mismas reglas con `sometimes` (UpdateLibraryResourceRequest).
 *
 * `content` es texto plano o Markdown y se guarda tal cual; el frontend no
 * debe mostrarlo como HTML crudo.
 */
class StoreLibraryResourceRequest extends FormRequest
{
    use AuthorizesLibraryManagement, LibraryValidationMessages;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'library_category_id' => [...$this->presence(), 'integer', Rule::exists('library_category', 'id')],
            'type' => [...$this->presence(), Rule::enum(LibraryTypeKey::class)],
            'name' => [...$this->presence(), 'string', 'min:1', 'max:155'],
            'content' => [...$this->presence(), 'string', 'min:1', 'max:20000'],
        ];
    }

    /** @return list<string> */
    protected function presence(): array
    {
        return ['required'];
    }
}
