<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('library', function (Blueprint $table) {
            $table->id();
            $table->foreignId('library_category_id')->constrained('library_category')->restrictOnDelete();
            $table->foreignId('library_type_id')->constrained('library_type')->restrictOnDelete();
            $table->string('name', 155);
            $table->text('content');
            $table->timestamps();

            $table->index(['library_category_id', 'library_type_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library');
    }
};
