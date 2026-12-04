<?php

use Database\Seeders\PaymentCatalogSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los catálogos payment_type, payment_status y order_status son parte del
 * esquema: sin ellos el webhook de Mercado Pago no puede registrar pagos. Por
 * eso se siembran aquí (basta con `migrate` en producción), con el mismo
 * PaymentCatalogSeeder idempotente que llama DatabaseSeeder.
 *
 * Además liga las órdenes existentes con su order_status (las nuevas lo hacen
 * al guardarse, vía HasPaymentRelations).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PaymentCatalogSeeder)->run();

        foreach (DB::table('order_status')->pluck('id', 'name') as $name => $id) {
            DB::table('orders')
                ->whereNull('order_status_id')
                ->where('status', $name)
                ->update(['order_status_id' => $id]);
        }
    }

    public function down(): void
    {
        // Las migraciones anteriores eliminan las tablas de catálogo y la
        // columna order_status_id; no hay nada que revertir aquí.
    }
};
