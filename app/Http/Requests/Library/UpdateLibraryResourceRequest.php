<?php

namespace App\Http\Requests\Library;

/** PUT /api/platform/library/{id}: los mismos campos, todos opcionales. */
class UpdateLibraryResourceRequest extends StoreLibraryResourceRequest
{
    /** @return list<string> */
    protected function presence(): array
    {
        return ['sometimes', 'required'];
    }
}
