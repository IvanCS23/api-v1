<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Paquetes y suscripciones (diagrama "Paquetes y Suscripciones"), con los
 * ajustes necesarios para las reglas de negocio:
 *
 * - El comprador es un usuario con rol Client (users), no un receptor de
 *   facturas (clients). Por eso las columnas son user_id.
 * - clients_has_packages lleva fechas de inicio/fin y timbres usados.
 * - subscriptions lleva auto_renew y el id de la suscripción de Mercado Pago.
 * - packages.stamps es entero; NULL significa ilimitado.
 * - orders (referida en el diagrama) registra cada cobro de Mercado Pago.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('package_type', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 45);
            $table->timestamps();
        });

        Schema::create('packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('package_type_id')->constrained('package_type');
            $table->string('code', 32)->unique();
            $table->string('name', 45);
            $table->unsignedInteger('stamps')->nullable()->comment('NULL = ilimitado');
            $table->decimal('price', 10, 2);
            $table->string('currency', 3)->default('MXN');
            $table->string('plan', 45)->comment('Plan comercial: paquete o anual');
            $table->unsignedSmallInteger('validity_months')->default(12);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subscription_status', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique();
            $table->string('name', 45);
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->constrained('packages');
            $table->string('kind', 32);
            $table->string('status', 32)->default('pending');
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('MXN');
            $table->string('mp_preference_id')->nullable();
            $table->string('mp_preapproval_id')->nullable()->index();
            $table->string('mp_payment_id')->nullable()->unique();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::create('clients_has_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->constrained('packages');
            $table->foreignId('order_id')->unique()->constrained('orders');
            $table->string('status', 32)->default('active');
            $table->unsignedInteger('stamps_total');
            $table->unsignedInteger('stamps_used')->default(0);
            $table->date('start_date');
            $table->date('end_date');
            $table->timestamps();

            $table->index(['user_id', 'status', 'end_date']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('package_id')->constrained('packages');
            $table->foreignId('subscription_status_id')->constrained('subscription_status');
            $table->foreignId('order_id')->nullable()->constrained('orders');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->boolean('auto_renew')->default(true);
            $table->timestamp('auto_renew_changed_at')->nullable();
            $table->string('mp_preapproval_id')->nullable()->unique();
            $table->timestamps();

            $table->index(['user_id', 'subscription_status_id']);
        });

        $this->seedCatalog();
    }

    public function down(): void
    {
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('clients_has_packages');
        Schema::dropIfExists('orders');
        Schema::dropIfExists('subscription_status');
        Schema::dropIfExists('packages');
        Schema::dropIfExists('package_type');
    }

    /**
     * El catálogo es parte del esquema: sin él no se puede contratar nada,
     * así que se inserta aquí y no en un seeder opcional.
     */
    private function seedCatalog(): void
    {
        $now = now();

        DB::table('package_type')->insert([
            ['code' => 'package', 'name' => 'Paquete', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'subscription', 'name' => 'Suscripción anual', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $packageTypeId = DB::table('package_type')->where('code', 'package')->value('id');
        $subscriptionTypeId = DB::table('package_type')->where('code', 'subscription')->value('id');

        DB::table('packages')->insert([
            [
                'package_type_id' => $packageTypeId, 'code' => 'basico', 'name' => 'Básico',
                'stamps' => 10, 'price' => 50.00, 'currency' => 'MXN', 'plan' => 'paquete',
                'validity_months' => 12, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'package_type_id' => $packageTypeId, 'code' => 'empresario', 'name' => 'Empresario',
                'stamps' => 50, 'price' => 180.00, 'currency' => 'MXN', 'plan' => 'paquete',
                'validity_months' => 12, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'package_type_id' => $subscriptionTypeId, 'code' => 'premium', 'name' => 'Premium',
                'stamps' => null, 'price' => 1500.00, 'currency' => 'MXN', 'plan' => 'anual',
                'validity_months' => 12, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        DB::table('subscription_status')->insert([
            ['code' => 'pending', 'name' => 'Pendiente de pago', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'active', 'name' => 'Activa', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'expired', 'name' => 'Vencida', 'created_at' => $now, 'updated_at' => $now],
            ['code' => 'cancelled', 'name' => 'Cancelada', 'created_at' => $now, 'updated_at' => $now],
        ]);
    }
};
