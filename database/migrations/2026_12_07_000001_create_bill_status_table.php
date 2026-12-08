<?php

use App\Enums\BillStatusKey;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bill_status', function (Blueprint $table) {
            $table->id();
            $table->string('name', 45)->unique();
            $table->timestamps();
        });

        // Catálogo en la migración (convención del proyecto): basta con migrate en producción.
        $now = now();
        DB::table('bill_status')->insert(array_map(
            fn (BillStatusKey $s) => ['name' => $s->value, 'created_at' => $now, 'updated_at' => $now],
            BillStatusKey::cases(),
        ));
    }

    public function down(): void
    {
        Schema::dropIfExists('bill_status');
    }
};
