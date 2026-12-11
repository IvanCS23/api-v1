<?php

namespace App\Http\Resources;

use App\Models\LibraryType;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Tipo de recurso (catálogo fijo: free, paid).
 *
 * @mixin LibraryType
 */
class LibraryTypeResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->name,
            'label' => $this->key()?->label(),
        ];
    }
}
