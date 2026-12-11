<?php

namespace App\Http\Requests\Library;

/** PUT /api/platform/library/tips/{id}: los mismos campos, opcionales. */
class UpdateTipRequest extends StoreTipRequest
{
    /** @return list<string> */
    protected function presence(): array
    {
        return ['sometimes', 'required'];
    }
}
