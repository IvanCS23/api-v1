<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de clientes: el alta automática audita con
 * source = self_registration (17 caracteres); la columna era de 16.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('facturapi_organization_audits', function (Blueprint $table): void {
            $table->string('source', 32)->change();
        });
    }

    public function down(): void
    {
        Schema::table('facturapi_organization_audits', function (Blueprint $table): void {
            $table->string('source', 16)->change();
        });
    }
};
