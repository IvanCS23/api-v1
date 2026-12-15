<?php

namespace App\Http\Resources;

use App\Models\Library;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Recurso de la biblioteca (contenido global). Lista explícita de campos.
 *
 * - `content` sólo sale si se cargó (la lista lo omite; el detalle lo trae
 *   únicamente cuando el usuario tiene acceso). Texto plano o Markdown: el
 *   frontend no debe mostrarlo como HTML crudo.
 * - `locked`: recurso de paga sin acceso (sólo título).
 *
 * @mixin Library
 */
class LibraryResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $type = $this->type?->key();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category === null ? null : [
                'id' => $this->category->id,
                'name' => $this->category->name,
            ],
            'type' => $type === null ? null : [
                'key' => $type->value,
                'label' => $type->label(),
            ],
            'locked' => (bool) ($this->resource->getAttribute('locked') ?? false),
            // Sólo en la lista: descripción corta (null si está bloqueado).
            'summary' => $this->when(
                array_key_exists('summary', $this->resource->getAttributes()),
                fn () => $this->resource->getAttribute('summary'),
            ),
            'content' => $this->when(
                array_key_exists('content', $this->resource->getAttributes()),
                fn () => $this->content,
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }
}
