<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders_has_packages', function (Blueprint $table) {
            $table->foreignId('orders_id')->constrained('orders')->cascadeOnDelete();
            $table->foreignId('packages_id')->constrained('packages')->restrictOnDelete();
            $table->primary(['orders_id', 'packages_id']);
        });

        // Backfill: las órdenes existentes tienen un solo package_id.
        DB::table('orders_has_packages')->insertUsing(
            ['orders_id', 'packages_id'],
            DB::table('orders')->whereNotNull('package_id')->select('id', 'package_id')
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('orders_has_packages');
    }
};
