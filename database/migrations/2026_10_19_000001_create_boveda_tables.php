<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Llave de la organización para recuperación asistida (opción B).
        // Solo se guarda la llave pública; la privada vive cifrada por cada custodio.
        Schema::create('organization_keys', function (Blueprint $table) {
            $table->id();
            $table->text('public_key');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('organization_key_holders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_key_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('protected_private_key');   // cifrada con la llave de bóveda del custodio
            $table->timestamps();
            $table->unique(['organization_key_id', 'user_id']);
        });

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::create('account_recoveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();   // pasó el 2FA
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        // Registros de la bóveda: un solo sobre cifrado por registro.
        Schema::create('vault_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->longText('ciphertext');        // { producto, usuario, contrasena, url, comentario }
            $table->text('owner_key');             // llave del registro envuelta con la bóveda del dueño
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });

        // Accesos compartidos: llave del registro sellada con la llave pública del destinatario.
        Schema::create('item_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vault_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('sealed_key');
            $table->string('permission', 10)->default('view');   // view | edit
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['vault_item_id', 'user_id']);
        });

        // Ley 21.719: registro de aceptación de la política y de la información entregada.
        Schema::create('consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 50);         // politica_tratamiento | informacion_recuperacion
            $table->string('version', 20);
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('accepted_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();
        });

        // Dispositivos conocidos, para avisar por correo de inicios de sesión nuevos.
        Schema::create('known_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->char('device_hash', 64);
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('last_seen_at');
            $table->timestamps();
            $table->unique(['user_id', 'device_hash']);
        });

        // Auditoría: eventos, nunca contenido de la bóveda. Se poda según boveda.audit_retention_days.
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('event', 60)->index();
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('known_devices');
        Schema::dropIfExists('consents');
        Schema::dropIfExists('item_access');
        Schema::dropIfExists('vault_items');
        Schema::dropIfExists('account_recoveries');
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('organization_key_holders');
        Schema::dropIfExists('organization_keys');
    }
};
