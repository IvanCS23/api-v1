<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Tip global por categoría. Sin company_id, a propósito. */
class Tip extends Model
{
    protected $table = 'tips';

    protected $fillable = ['library_category_id', 'title', 'content'];

    public function category(): BelongsTo
    {
        return $this->belongsTo(LibraryCategory::class, 'library_category_id');
    }
}
