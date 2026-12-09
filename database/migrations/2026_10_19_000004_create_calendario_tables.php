<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Calendario. Cifrado en el navegador: nombre de la agenda, etiquetas, título, notas, prioridad y adjuntos.
 * En claro (decisión de diseño, para poder enviar avisos y recordatorios): fechas, estado y responsables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('calendars', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_id')->unique()->constrained('users')->cascadeOnDelete(); // una agenda por persona
            $table->text('meta_ciphertext');          // { nombre, etiquetas: [{id, nombre, color}] }
            $table->text('owner_key');                // llave de la agenda envuelta con la bóveda del dueño
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::create('calendar_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('sealed_key');
            $table->string('permission', 10)->default('view');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['calendar_id', 'user_id']);
        });

        // Invitaciones a personas que aún no están en la plataforma (las aprueba un administrador)
        Schema::create('calendar_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->text('email');                        // cifrado con APP_KEY
            $table->string('email_hash', 64)->index();
            $table->string('permission', 10)->default('view');
            $table->string('status', 12)->default('pendiente'); // pendiente | aprobada | rechazada | completada
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // cuenta creada al aprobar
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('tasks', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('calendar_id')->constrained()->cascadeOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('starts_at')->index();       // UTC
            $table->dateTime('ends_at')->nullable();
            $table->boolean('all_day')->default(false);
            $table->string('status', 12)->default('pendiente')->index();
            $table->text('ciphertext');                   // { titulo, notas, prioridad, etiqueta }
            $table->text('calendar_key');                 // llave de la tarea envuelta con la llave de la agenda
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('status_changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('status_changed_at')->nullable();
            $table->timestamps();
        });

        // Responsables: reciben la llave de la tarea sellada, aunque no tengan acceso a la agenda
        Schema::create('task_assignees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('sealed_key');
            $table->timestamps();
            $table->unique(['task_id', 'user_id']);
        });

        Schema::create('task_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('task_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('meta_ciphertext');              // { nombre, tipo }
            $table->unsignedInteger('size');              // tamaño del archivo cifrado
            $table->string('path', 120);
            $table->timestamp('expires_at')->index();
            $table->timestamps();
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('calendar_digest')->default(false); // resumen diario de tareas por correo
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('calendar_digest'));
        Schema::dropIfExists('task_attachments');
        Schema::dropIfExists('task_assignees');
        Schema::dropIfExists('tasks');
        Schema::dropIfExists('calendar_invitations');
        Schema::dropIfExists('calendar_access');
        Schema::dropIfExists('calendars');
    }
};
