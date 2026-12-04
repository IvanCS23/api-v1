<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Encaja el diagrama en la tabla orders existente sin romper paquetes/suscripciones:
 * solo agrega columnas nullable. Las columnas actuales (status, amount, mp_*) se conservan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('payment_id')->nullable()->after('id')
                ->constrained('payment')->nullOnDelete();
            $table->foreignId('order_status_id')->nullable()->after('payment_id')
                ->constrained('order_status')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('order_status_id');
            $table->dropConstrainedForeignId('payment_id');
        });
    }
};
