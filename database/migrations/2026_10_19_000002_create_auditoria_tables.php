<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Nombre de las personas al momento del evento: la bitácora sigue siendo legible
        // aunque la cuenta se elimine después (se conserva por el plazo de auditoría).
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->string('user_label', 160)->nullable()->after('actor_id');
            $table->string('actor_label', 160)->nullable()->after('user_label');
            $table->string('route', 120)->nullable()->after('user_agent');
            $table->index(['event', 'created_at']);
            $table->index(['ip_address', 'created_at']);
        });

        // Registro de incidentes de seguridad (Ley 21.719): todo incidente se evalúa y se registra,
        // se notifique o no a la Agencia y a los titulares.
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->string('title', 200);
            $table->text('description');
            $table->string('severity', 10)->default('media');          // baja | media | alta | critica
            $table->string('status', 12)->default('abierto');          // abierto | en_curso | cerrado
            $table->timestamp('detected_at');
            $table->text('data_affected')->nullable();                 // categorías de datos afectados
            $table->unsignedInteger('subjects_affected')->nullable();  // titulares afectados (aprox.)
            $table->boolean('sensitive_data')->default(false);         // sensibles, menores de 14 o financieros
            $table->boolean('reasonable_risk')->default(false);        // riesgo razonable para los titulares
            $table->timestamp('agency_notified_at')->nullable();
            $table->timestamp('subjects_notified_at')->nullable();
            $table->text('measures')->nullable();                      // medidas adoptadas
            $table->string('source', 120)->nullable();                 // alerta que lo originó
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('created_by_label', 160)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incidents');
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['event', 'created_at']);
            $table->dropIndex(['ip_address', 'created_at']);
            $table->dropColumn(['user_label', 'actor_label', 'route']);
        });
    }
};
