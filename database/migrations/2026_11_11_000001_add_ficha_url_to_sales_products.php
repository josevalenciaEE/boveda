<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ficha técnica de cada producto del catálogo (Ventas 1.8.0): una URL https (p. ej. un PDF público en S3).
 * Al cotizar, la URL se copia en la línea de la cotización y queda fija al emitirla, con enlace en el PDF.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_products', function (Blueprint $table) {
            $table->string('ficha_url', 500)->nullable()->after('unidad');
        });
    }

    public function down(): void
    {
        Schema::table('sales_products', fn (Blueprint $t) => $t->dropColumn('ficha_url'));
    }
};
