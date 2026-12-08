<?php

namespace App\Http\Resources\Billing;

use App\Models\Bill;
use App\Models\Package;
use App\Models\Subscription;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Un timbre del historial de la empresa. Nunca expone file_location.
 *
 * @mixin Bill
 */
class BillResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Package|null $package */
        $package = $this->packages->first();
        /** @var Subscription|null $subscription */
        $subscription = $this->subscriptions->first();

        return [
            'id' => $this->id,
            'status' => $this->statusKey()?->value,
            'cfdi_uuid' => $this->cfdi,
            'file_name' => $this->file_name,
            'invoice' => $this->invoice_id === null ? null : [
                'id' => $this->invoice_id,
                'folio' => $this->invoice?->folio,
            ],
            'issued_by' => $this->issuer === null ? null : [
                'id' => $this->issuer->id,
                'name' => $this->issuer->name,
            ],
            'plan' => match (true) {
                $subscription !== null => [
                    'type' => 'subscription',
                    'id' => $subscription->id,
                    'name' => $subscription->package?->name,
                ],
                $package !== null => [
                    'type' => 'package',
                    'id' => (int) $package->pivot->clients_has_packages_id,
                    'name' => $package->name,
                ],
                default => null,
            },
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
