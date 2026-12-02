<?php

namespace App\Models;

use App\Enums\PackageTypeCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Catálogo: Básico (10), Empresario (50) y Premium (ilimitado, anual).
 */
class Package extends Model
{
    protected $fillable = [
        'package_type_id',
        'code',
        'name',
        'stamps',
        'price',
        'currency',
        'plan',
        'validity_months',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'stamps' => 'integer',
            'price' => 'decimal:2',
            'validity_months' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function packageType(): BelongsTo
    {
        return $this->belongsTo(PackageType::class);
    }

    public function isUnlimited(): bool
    {
        return $this->stamps === null;
    }

    public function isSubscription(): bool
    {
        return $this->packageType?->code === PackageTypeCode::Subscription->value;
    }
}
