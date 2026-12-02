<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PackageType extends Model
{
    protected $table = 'package_type';

    protected $fillable = ['code', 'name'];

    public function packages(): HasMany
    {
        return $this->hasMany(Package::class);
    }
}
