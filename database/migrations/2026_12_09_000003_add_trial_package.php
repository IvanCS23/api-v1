<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de clientes: paquete de prueba (3 facturas, precio 0) que recibe
 * cada empresa nueva.
 *
 * - packages.is_trial: no se lista en /api/billing/packages ni acepta
 *   checkout, y solo se consume en facturas Test (ContractedPlans).
 * - company_trials: una sola prueba por empresa, garantizado por el índice
 *   único de company_id. order_id apunta a la orden kind = trial, monto 0,
 *   pagada, que exige clients_has_packages.order_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('packages', function (Blueprint $table): void {
            $table->boolean('is_trial')->default(false);
        });

        Schema::create('company_trials', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->unique()->constrained('orders');
            $table->timestamp('created_at')->nullable();
        });

        $now = now();

        DB::table('packages')->insert([
            'package_type_id' => DB::table('package_type')->where('code', 'package')->value('id'),
            'code' => 'trial',
            'name' => 'Prueba',
            'stamps' => 3,
            'price' => 0,
            'currency' => 'MXN',
            'plan' => 'prueba',
            'validity_months' => 1,
            'is_active' => true,
            'is_trial' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Sólo se puede revertir si ninguna empresa recibió la prueba.
     */
    public function down(): void
    {
        Schema::dropIfExists('company_trials');
        DB::table('packages')->where('code', 'trial')->delete();

        Schema::table('packages', function (Blueprint $table): void {
            $table->dropColumn('is_trial');
        });
    }
};
