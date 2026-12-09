<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Módulo Mercado Público (API de ChileCompra).
| Misma estructura que database/schema.sql de DidaxiaHub (las 7 migraciones originales consolidadas),
| con el prefijo chilecompra_ para poder importar datos ya sincronizados sin transformarlos.
| Las licitaciones son datos públicos; las alertas y solicitudes son de cada usuario y se borran con su cuenta.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('chilecompra_licitaciones', function (Blueprint $t) {
            $t->id();
            $t->string('codigo_externo')->unique();
            $t->string('nombre')->nullable();
            $t->text('descripcion')->nullable();
            $t->integer('codigo_estado')->nullable()->index();
            $t->string('estado', 100)->nullable();
            $t->string('tipo', 20)->nullable();
            $t->string('organismo_codigo', 100)->nullable();
            $t->string('organismo_nombre', 510)->nullable();
            $t->string('tipo_comprador', 50)->nullable()->index();
            $t->string('region')->nullable()->index();
            $t->string('comuna')->nullable();
            $t->string('moneda', 20)->nullable();
            $t->decimal('monto_estimado', 18, 2)->nullable();
            $t->timestamp('fecha_publicacion')->nullable();
            $t->timestamp('fecha_cierre')->nullable();
            $t->timestamp('fecha_adjudicacion')->nullable();
            $t->date('fecha_sincronizada')->index();
            $t->timestamps();
        });

        Schema::create('chilecompra_licitacion_items', function (Blueprint $t) {
            $t->id();
            $t->foreignId('licitacion_id')->constrained('chilecompra_licitaciones')->cascadeOnDelete();
            $t->integer('correlativo')->nullable();
            $t->string('codigo_producto', 50)->nullable();
            $t->string('codigo_categoria', 100)->nullable()->index();
            $t->string('categoria', 400)->nullable()->index('cc_items_categoria_idx');
            $t->string('nombre_producto', 510)->nullable();
            $t->text('descripcion')->nullable();
            $t->string('unidad_medida', 100)->nullable();
            $t->decimal('cantidad', 18, 2)->nullable();
            $t->string('proveedor_rut', 100)->nullable();
            $t->string('proveedor_rut_normalizado', 20)->nullable()->index('cc_items_rut_norm_idx');
            $t->string('proveedor_nombre', 500)->nullable();
            $t->decimal('cantidad_adjudicada', 18, 2)->nullable();
            $t->decimal('monto_unitario', 18, 2)->nullable();
            $t->timestamps();
        });

        Schema::create('chilecompra_busquedas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('nombre');
            $t->string('palabras_clave');
            $t->string('region_filtro')->nullable();
            $t->json('filtros_avanzados')->nullable();
            $t->enum('tipo_alerta', ['licitaciones_activas', 'donde_compran', 'precio_mercado', 'regiones'])->default('licitaciones_activas');
            $t->enum('frecuencia', ['diaria', 'semanal', 'mensual'])->default('semanal');
            $t->timestamp('ultima_ejecucion')->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamps();
        });

        Schema::create('chilecompra_notificaciones_enviadas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('busqueda_id')->constrained('chilecompra_busquedas')->cascadeOnDelete();
            $t->foreignId('licitacion_id')->constrained('chilecompra_licitaciones')->cascadeOnDelete();
            $t->timestamp('enviado_at');
            $t->boolean('recordatorio_enviado')->default(false);
            $t->unique(['busqueda_id', 'licitacion_id'], 'cc_notif_busqueda_licitacion_unq');
        });

        Schema::create('chilecompra_cobertura_diaria', function (Blueprint $t) {
            $t->id();
            $t->date('fecha')->unique();
            $t->integer('cantidad_licitaciones')->default(0);
            $t->timestamp('sincronizado_at');
            $t->timestamps();
        });

        Schema::create('chilecompra_solicitudes_historicas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->date('fecha_desde');
            $t->date('fecha_hasta');
            $t->json('filtros');
            $t->enum('estado', ['pendiente', 'en_proceso', 'completado', 'error'])->default('pendiente')->index();
            $t->integer('dias_totales')->default(0);
            $t->integer('dias_completados')->default(0);
            $t->boolean('notificado')->default(false);
            $t->timestamps();
        });

        Schema::create('chilecompra_cuota_uso', function (Blueprint $t) {
            $t->id();
            $t->date('fecha')->unique();
            $t->integer('consultas_usadas')->default(0);
            $t->timestamps();
        });

        // Índices FULLTEXT del original (solo MySQL/MariaDB; las pruebas usan SQLite)
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('chilecompra_licitaciones', fn (Blueprint $t) => $t->fullText(['nombre', 'descripcion']));
            Schema::table('chilecompra_licitacion_items', fn (Blueprint $t) => $t->fullText(['nombre_producto', 'descripcion', 'categoria'], 'cc_items_fulltext'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('chilecompra_cuota_uso');
        Schema::dropIfExists('chilecompra_solicitudes_historicas');
        Schema::dropIfExists('chilecompra_cobertura_diaria');
        Schema::dropIfExists('chilecompra_notificaciones_enviadas');
        Schema::dropIfExists('chilecompra_busquedas');
        Schema::dropIfExists('chilecompra_licitacion_items');
        Schema::dropIfExists('chilecompra_licitaciones');
    }
};
