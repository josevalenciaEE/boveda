<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ventas 1.5.0: catálogo de productos, cotizaciones y fecha del primer contacto (tiempo de respuesta).
 *  - Productos y precios no son datos personales: se guardan legibles (los editan los supervisores).
 *  - En la cotización, los ítems y totales son legibles (el servidor calcula el descuento para la aprobación y
 *    los reportes); los datos del cliente (atención, facturación, despacho, observaciones) van cifrados con la
 *    llave de la base Leads del prospecto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_products', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 40)->unique();
            $table->string('nombre', 160);
            $table->text('descripcion')->nullable();
            $table->string('unidad', 40)->nullable();
            $table->json('precios');                    // { "CLP": 150000, "USD": 160 }
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        Schema::create('sales_quotes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('folio', 20)->unique();
            $table->foreignId('sales_lead_id')->constrained()->cascadeOnDelete();
            $table->string('estado', 15)->default('borrador')->index();
            $table->char('moneda', 3);
            $table->json('items');                      // [{codigo, descripcion, unidad, cantidad, precio, precio_lista, descuento}]
            $table->decimal('descuento_general', 5, 2)->default(0);
            $table->string('impuesto_nombre', 20)->nullable();
            $table->decimal('impuesto_pct', 5, 2)->default(0);
            $table->decimal('bruto', 16, 2)->default(0);      // a precio de lista, sin descuentos
            $table->decimal('neto', 16, 2)->default(0);
            $table->decimal('impuesto', 16, 2)->default(0);
            $table->decimal('total', 16, 2)->default(0);
            $table->decimal('descuento_pct', 5, 2)->default(0); // descuento total respecto del precio de lista
            $table->date('valida_hasta');
            $table->longText('ciphertext')->nullable();       // { atencion, agendamiento, observaciones, facturacion, despacho }
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('aprobado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->text('comentario')->nullable();           // al devolver o rechazar (sin datos personales)
            $table->timestamp('emitida_at')->nullable();
            $table->timestamp('enviada_at')->nullable();
            $table->timestamp('cerrada_at')->nullable();      // aceptada, rechazada o vencida
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
        });

        Schema::table('sales_leads', function (Blueprint $table) {
            $table->timestamp('primer_contacto_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_leads', fn (Blueprint $table) => $table->dropColumn('primer_contacto_at'));
        Schema::dropIfExists('sales_quotes');
        Schema::dropIfExists('sales_products');
    }
};
