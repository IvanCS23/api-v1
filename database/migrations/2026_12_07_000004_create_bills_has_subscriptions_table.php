<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bills_has_subscriptions', function (Blueprint $table) {
            $table->foreignId('bills_id')->constrained('bills')->cascadeOnDelete();
            $table->foreignId('subscriptions_id')->constrained('subscriptions')->restrictOnDelete();
            $table->primary(['bills_id', 'subscriptions_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bills_has_subscriptions');
    }
};
