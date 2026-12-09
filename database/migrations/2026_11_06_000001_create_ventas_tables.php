<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Módulo Ventas (1.3.0).
 *  - users.sales_role: vendedor | supervisor (solo vale si la persona tiene el módulo Ventas).
 *  - data_lists.kind = 'leads' marca la base de prospectos de cada vendedor; org_key es su llave
 *    sellada con la llave pública de la organización (reasignación por un administrador custodio).
 *  - sales_leads: lo mínimo que el servidor necesita para el embudo. El vendedor es el dueño de la base.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('sales_role', 12)->nullable();
        });

        Schema::table('data_lists', function (Blueprint $table) {
            $table->string('kind', 20)->nullable()->index();
            $table->text('org_key')->nullable();
        });

        Schema::create('sales_leads', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();                     // = uuid del registro cifrado en la base "Leads"
            $table->foreignId('data_list_id')->constrained()->cascadeOnDelete();
            $table->string('origen', 20)->default('manual');
            $table->string('etapa', 20)->default('nuevo')->index();
            $table->unsignedTinyInteger('puntaje')->nullable();  // 0–100
            $table->string('temperatura', 10)->nullable();
            $table->char('pais', 2)->nullable();
            $table->decimal('monto_estimado', 14, 2)->nullable();
            $table->char('moneda', 3)->nullable();
            $table->string('motivo_perdida', 20)->nullable();
            $table->timestamp('ultimo_contacto_at')->nullable();
            $table->timestamp('proximo_seguimiento_at')->nullable()->index();
            $table->uuid('tarea_uuid')->nullable();              // tarea de seguimiento en el Calendario del vendedor
            $table->string('contacto_canal', 15)->nullable();
            $table->text('contacto_dato')->nullable();           // solo el dato del canal elegido, cifrado con APP_KEY
            $table->timestamp('consentimiento_at')->nullable();
            $table->string('consentimiento_version', 20)->nullable();
            $table->timestamp('cerrado_at')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_leads');
        Schema::table('data_lists', function (Blueprint $table) {
            $table->dropIndex(['kind']);
            $table->dropColumn(['kind', 'org_key']);
        });
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('sales_role'));
    }
};
