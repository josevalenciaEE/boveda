<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reemplaza la migración de usuarios por defecto de Laravel.
 * Ninguna columna guarda la contraseña maestra ni datos de la bóveda en claro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('email');                       // cifrado con APP_KEY (cast encrypted)
            $table->char('email_hash', 64)->unique();    // índice ciego HMAC para buscar por correo
            $table->boolean('is_admin')->default(false);
            $table->string('status', 20)->default('invited'); // invited | active | suspended

            // Autenticación de conocimiento cero
            $table->string('auth_hash')->nullable();      // hash del authKey derivado en el navegador
            $table->string('kdf_salt', 64)->nullable();
            $table->unsignedInteger('kdf_iterations')->nullable();

            // Material criptográfico (todo cifrado en el navegador)
            $table->text('protected_vault_key')->nullable();   // llave de bóveda envuelta con la contraseña
            $table->text('recovery_vault_key')->nullable();    // llave de bóveda envuelta con la clave de recuperación
            $table->text('escrow_vault_key')->nullable();      // llave de bóveda sellada con la llave de la organización
            $table->unsignedBigInteger('escrow_org_key_id')->nullable()->index();
            $table->text('public_key')->nullable();
            $table->text('protected_private_key')->nullable();

            // Segundo factor (TOTP / Google Authenticator)
            $table->text('two_factor_secret')->nullable();     // cifrado con APP_KEY
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->unsignedBigInteger('two_factor_last_timestep')->nullable(); // evita reusar un código

            $table->timestamp('activated_at')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('password_changed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('users');
    }
};
