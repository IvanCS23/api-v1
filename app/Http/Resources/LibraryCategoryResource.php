<?php

namespace App\Http\Resources;

use App\Models\LibraryCategory;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Categoría de la biblioteca. Los conteos sólo salen cuando se pidieron
 * (withCount en LibraryService::categories).
 *
 * @mixin LibraryCategory
 */
class LibraryCategoryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'resources_count' => $this->whenCounted('resources'),
            'tips_count' => $this->whenCounted('tips'),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
