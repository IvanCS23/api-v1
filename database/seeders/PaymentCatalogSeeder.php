<?php

namespace Database\Seeders;

use App\Enums\PaymentStatusKey;
use App\Enums\PaymentTypeKey;
use App\Models\OrderStatus;
use App\Models\PaymentStatus;
use App\Models\PaymentType;
use Illuminate\Database\Seeder;

/**
 * Catálogos de pagos y órdenes. Idempotente (firstOrCreate).
 */
class PaymentCatalogSeeder extends Seeder
{
    /**
     * Los valores de App\Enums\OrderStatus (cast de orders.status). Una prueba
     * exige que coincidan con el enum.
     */
    public const ORDER_STATUSES = ['pending', 'paid', 'failed', 'cancelled'];

    public function run(): void
    {
        foreach (PaymentTypeKey::cases() as $type) {
            PaymentType::firstOrCreate(['name' => $type->value]);
        }

        foreach (PaymentStatusKey::cases() as $status) {
            PaymentStatus::firstOrCreate(['name' => $status->value]);
        }

        foreach (self::ORDER_STATUSES as $status) {
            OrderStatus::firstOrCreate(['name' => $status]);
        }
    }
}
