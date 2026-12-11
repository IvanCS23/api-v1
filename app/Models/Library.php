<?php

namespace App\Models;

use App\Enums\LibraryTypeKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Recurso de la biblioteca. Contenido global: sin company_id, a propósito. */
class Library extends Model
{
    protected $table = 'library';

    protected $fillable = ['library_category_id', 'library_type_id', 'name', 'content'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(LibraryCategory::class, 'library_category_id');
    }

    public function type(): BelongsTo
    {
        return $this->belongsTo(LibraryType::class, 'library_type_id');
    }

    public function isPaid(): bool
    {
        return $this->type?->key() === LibraryTypeKey::Paid;
    }
}
