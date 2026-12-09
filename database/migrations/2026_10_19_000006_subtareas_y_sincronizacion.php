<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Subtareas (un nivel) y sincronización sin conexión:
 *  - trusted_devices: teléfonos vinculados con 2FA; su token permite sincronizar 30 días y se puede revocar.
 *  - sync_operations: resultado de cada cambio recibido, para que un reintento no lo aplique dos veces.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tasks', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('calendar_id')->constrained('tasks')->cascadeOnDelete();
        });

        Schema::create('trusted_devices', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('token_hash', 64)->unique();      // SHA-256 del token; el token solo lo tiene el teléfono
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('sync_operations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('trusted_device_id')->constrained()->cascadeOnDelete();
            $table->uuid('op_id');
            $table->json('result');
            $table->timestamp('created_at');
            $table->unique(['trusted_device_id', 'op_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sync_operations');
        Schema::dropIfExists('trusted_devices');
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
        });
    }
};
