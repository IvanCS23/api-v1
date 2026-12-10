<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registro de clientes:
 * - users.accepted_terms_at: fecha en que aceptó los términos al registrarse.
 * - email_verification_tokens: enlace de verificación de correo. Se guarda
 *   el SHA-256 del token (nunca el token), sirve una vez y vence.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->timestamp('accepted_terms_at')->nullable();
        });

        Schema::create('email_verification_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_verification_tokens');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('accepted_terms_at');
        });
    }
};
