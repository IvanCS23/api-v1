<?php

namespace App\Http\Resources;

use App\Models\Tip;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Tip global por categoría. Texto plano o Markdown: el frontend no debe
 * mostrarlo como HTML crudo.
 *
 * @mixin Tip
 */
class TipResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            // Pantallas de 0873b08: título y contenido (null en tips anteriores).
            'title' => $this->title,
            'content' => $this->content,
            'category' => $this->whenLoaded('category', fn () => $this->category === null ? null : [
                'id' => $this->category->id,
                'name' => $this->category->name,
            ]),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
