<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills_has_packages', function (Blueprint $table) {
            $table->foreignId('bills_id')->constrained('bills')->cascadeOnDelete();
            $table->foreignId('packages_id')->constrained('packages')->restrictOnDelete();
            // Fuera del diagrama: la compra concreta de la que se descontó la factura.
            // packages_id solo dice "Básico", no cuál de las compras de Básico.
            $table->foreignId('clients_has_packages_id')->constrained('clients_has_packages')->restrictOnDelete();
            $table->primary(['bills_id', 'packages_id']);
            $table->index('clients_has_packages_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bills_has_packages');
    }
};
