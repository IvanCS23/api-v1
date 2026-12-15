<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Biblioteca (FAC-26, pantallas de 0873b08): el tip tiene título y contenido
 * (Administración › Tips y el tip del día del Dashboard muestran ambos).
 * Nullable sólo por los tips anteriores; la API lo exige al crear.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tips', function (Blueprint $table) {
            $table->string('title', 155)->nullable()->after('library_category_id');
        });
    }

    public function down(): void
    {
        Schema::table('tips', function (Blueprint $table) {
            $table->dropColumn('title');
        });
    }
};
