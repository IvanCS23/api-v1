<?php

namespace App\Http\Requests\Library\Concerns;

/**
 * Biblioteca: mensajes de validación en español (APP_LOCALE es `en`),
 * compartidos por las peticiones de lectura y de escritura.
 */
trait LibraryValidationMessages
{
    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'required' => 'El campo :attribute es obligatorio.',
            'string' => 'El campo :attribute debe ser texto.',
            'integer' => 'El campo :attribute debe ser un número entero.',
            'min' => 'El campo :attribute es demasiado corto o pequeño.',
            'max' => 'El campo :attribute es demasiado largo o grande.',
            'between' => 'El campo :attribute debe estar entre :min y :max.',
            'exists' => 'La categoría no existe.',
            'unique' => 'Ya existe una categoría con ese nombre.',
            'enum' => 'El tipo debe ser free o paid.',
        ];
    }

    /** @return array<string, string> */
    public function attributes(): array
    {
        return [
            'library_category_id' => 'categoría',
            'category_id' => 'categoría',
            'type' => 'tipo',
            'name' => 'nombre',
            'title' => 'título',
            'content' => 'contenido',
            'search' => 'búsqueda',
            'per_page' => 'por página',
            'limit' => 'límite',
        ];
    }
}
