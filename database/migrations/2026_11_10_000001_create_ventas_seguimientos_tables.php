<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Seguimientos automáticos al cliente (Ventas 1.7.0): acuse de recibo, seguimiento y vencimiento de cotizaciones
 * y reactivación. Los correos salen desde una cola diaria que el vendedor puede revisar, editar o cancelar.
 *
 *  - sales_templates: texto base del equipo (user_id nulo, lo edita un supervisor) y versión propia de cada vendedor.
 *  - sales_followups: cada correo programado, enviado, omitido o cancelado (asunto y cuerpo editados, cifrados con APP_KEY).
 *  - sales_suppressions: huellas (HMAC) de los correos que pidieron no recibir más mensajes.
 *  - sales_leads: nombre e institución para el saludo (cifrados con APP_KEY, como el dato de contacto) y pausa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_leads', function (Blueprint $table) {
            $table->text('saludo_nombre')->nullable()->after('consentimiento_version');
            $table->text('saludo_institucion')->nullable()->after('saludo_nombre');
            $table->boolean('seguimiento_pausado')->default(false)->after('saludo_institucion');
        });

        Schema::table('sales_inbox', function (Blueprint $table) {
            $table->timestamp('acuse_at')->nullable()->after('consentimiento_version');
        });

        Schema::create('sales_templates', function (Blueprint $table) {
            $table->id();
            $table->string('tipo', 30);
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();   // nulo = texto base del equipo
            $table->string('asunto', 200);
            $table->text('cuerpo');
            $table->boolean('activo')->default(false);                                     // solo cuenta en el texto base
            $table->foreignId('editado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tipo', 'user_id']);
        });

        Schema::create('sales_followups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('sales_lead_id')->constrained('sales_leads')->cascadeOnDelete();
            $table->foreignId('sales_quote_id')->nullable()->constrained('sales_quotes')->cascadeOnDelete();
            $table->string('tipo', 30);
            $table->timestamp('programado_para');
            $table->string('estado', 12)->default('pendiente');   // pendiente, enviado, omitido, cancelado, error
            $table->text('asunto')->nullable();                     // editado por el vendedor (cifrado con APP_KEY)
            $table->text('cuerpo')->nullable();
            $table->foreignId('editado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('enviado_at')->nullable();
            $table->string('motivo', 200)->nullable();
            $table->timestamps();
            $table->index(['estado', 'programado_para']);
            $table->index(['sales_lead_id', 'tipo']);
        });

        Schema::create('sales_suppressions', function (Blueprint $table) {
            $table->id();
            $table->char('huella', 64)->unique();
            $table->string('origen', 20)->default('enlace');
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_suppressions');
        Schema::dropIfExists('sales_followups');
        Schema::dropIfExists('sales_templates');
        Schema::table('sales_inbox', fn (Blueprint $t) => $t->dropColumn('acuse_at'));
        Schema::table('sales_leads', fn (Blueprint $t) => $t->dropColumn(['saludo_nombre', 'saludo_institucion', 'seguimiento_pausado']));
    }
};
