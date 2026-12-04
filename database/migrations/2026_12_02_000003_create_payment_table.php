<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payment_type_id')->constrained('payment_type')->restrictOnDelete();
            $table->foreignId('payment_status_id')->constrained('payment_status')->restrictOnDelete();
            // Fuera del diagrama: id del pago en Mercado Pago, necesario para idempotencia del webhook.
            $table->string('mp_payment_id', 50)->unique();
            $table->timestamp('date')->nullable();
            $table->string('authorization_code', 50)->nullable();
            $table->text('response')->nullable();
            $table->dateTime('expire_date')->nullable();
            $table->string('card_name', 255)->nullable();
            // Solo enmascarado (p. ej. "**** 1234"). Nunca el PAN completo ni los primeros 6.
            $table->string('card_numbers', 20)->nullable();
            $table->decimal('subtotal', 10, 4);
            $table->decimal('iva', 10, 4);
            $table->decimal('total', 10, 4);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment');
    }
};
