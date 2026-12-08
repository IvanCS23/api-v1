<?php

namespace App\Models;

use App\Enums\BillStatusKey;
use App\Models\Scopes\CompanyScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Registro de una factura emitida por una empresa, con el plan del que se descontó.
 * Solo BillService crea y cambia de estado estos registros.
 */
class Bill extends Model
{
    protected $table = 'bills';

    protected $fillable = ['company_id', 'issued_by', 'invoice_id', 'bill_status_id', 'file_location', 'file_name', 'cfdi'];

    // La ruta interna del archivo no se expone por API.
    protected $hidden = ['file_location'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function issuer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'issued_by');
    }

    public function invoice(): BelongsTo
    {
        // La factura se lee junto con el registro de su propia empresa.
        return $this->belongsTo(Invoice::class)->withoutGlobalScope(CompanyScope::class);
    }

    public function status(): BelongsTo
    {
        return $this->belongsTo(BillStatus::class, 'bill_status_id');
    }

    public function packages(): BelongsToMany
    {
        return $this->belongsToMany(Package::class, 'bills_has_packages', 'bills_id', 'packages_id')
            ->withPivot('clients_has_packages_id');
    }

    public function subscriptions(): BelongsToMany
    {
        return $this->belongsToMany(Subscription::class, 'bills_has_subscriptions', 'bills_id', 'subscriptions_id');
    }

    public function statusKey(): ?BillStatusKey
    {
        return $this->status?->key();
    }

    public function scopeForCompany(Builder $query, int $companyId): Builder
    {
        return $query->where('company_id', $companyId);
    }
}
