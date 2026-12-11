<?php

use App\Enums\LibraryTypeKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library_type', function (Blueprint $table) {
            $table->id();
            $table->string('name', 45)->unique();
            $table->timestamps();
        });

        // Catálogo fijo (convención del proyecto: catálogos en la migración).
        $now = now();
        DB::table('library_type')->insert(array_map(
            fn (LibraryTypeKey $t) => ['name' => $t->value, 'created_at' => $now, 'updated_at' => $now],
            LibraryTypeKey::cases(),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('library_type');
    }
};
