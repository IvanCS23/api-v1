<?php

namespace App\Models;

use App\Enums\LibraryTypeKey;
use Illuminate\Database\Eloquent\Model;

class LibraryType extends Model
{
    protected $table = 'library_type';

    protected $fillable = ['name'];

    public function key(): ?LibraryTypeKey
    {
        return LibraryTypeKey::tryFrom($this->name);
    }

    public static function idFor(LibraryTypeKey $key): int
    {
        return (int) static::query()->where('name', $key->value)->valueOrFail('id');
    }
}
