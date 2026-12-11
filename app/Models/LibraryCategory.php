<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Contenido global: sin company_id ni BelongsToCompany, a propósito. */
class LibraryCategory extends Model
{
    protected $table = 'library_category';

    protected $fillable = ['name'];

    public function resources(): HasMany
    {
        return $this->hasMany(Library::class, 'library_category_id');
    }

    public function tips(): HasMany
    {
        return $this->hasMany(Tip::class, 'library_category_id');
    }
}
