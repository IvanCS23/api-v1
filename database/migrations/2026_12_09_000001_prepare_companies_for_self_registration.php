<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de clientes: la empresa nace sin datos fiscales (se capturan en
 * /registro/completar) y guarda el estado del alta de su organización en
 * Facturapi.
 *
 * - rfc, legal_name y fiscal_regime admiten NULL. El índice único de rfc se
 *   conserva: varios NULL no chocan.
 * - pac_setup_status: pending | creating | ready | failed. NULL = empresa
 *   que configura el operador (las de antes de esta fase), sin cambios.
 * - pac_setup_error: código seguro del último fallo (nunca el error crudo).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('legal_name')->nullable()->change();
            $table->string('rfc', 13)->nullable()->change();
            $table->string('fiscal_regime', 3)->nullable()->change();
            $table->string('pac_setup_status', 16)->nullable();
            $table->string('pac_setup_error', 64)->nullable();
            $table->timestamp('pac_setup_updated_at')->nullable();
        });
    }

    /**
     * Revertir exige que ninguna empresa tenga esos campos vacíos.
     */
    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn(['pac_setup_status', 'pac_setup_error', 'pac_setup_updated_at']);
        });

        Schema::table('companies', function (Blueprint $table): void {
            $table->string('legal_name')->nullable(false)->change();
            $table->string('rfc', 13)->nullable(false)->change();
            $table->string('fiscal_regime', 3)->nullable(false)->change();
        });
    }
};
