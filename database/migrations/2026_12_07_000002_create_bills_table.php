<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Facturas que consumen el saldo contratado (FAC-21).
 *
 * Desviaciones del diagrama:
 * - company_id en vez de clients_id: el saldo es de la empresa (los paquetes
 *   y suscripciones se suman por clients_has_packages.company_id), no de un
 *   usuario Client; una empresa puede tener 0, 1 o varios Clients.
 * - issued_by: usuario que emitió, para auditoría.
 * - invoice_id: la Invoice que se timbró. Indexado, NO único: una factura
 *   puede tener intentos fallidos (failed) antes del que timbra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained('companies')->restrictOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained('invoices')->nullOnDelete();
            $table->foreignId('bill_status_id')->constrained('bill_status')->restrictOnDelete();
            $table->string('file_location', 255)->nullable();
            $table->string('file_name', 45)->nullable();
            $table->string('cfdi', 45)->nullable()->unique(); // UUID del timbre fiscal
            $table->timestamps();

            $table->index(['company_id', 'bill_status_id']);
            $table->index(['invoice_id', 'bill_status_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bills');
    }
};
