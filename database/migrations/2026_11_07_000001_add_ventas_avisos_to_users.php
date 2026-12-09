<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Ventas 1.3.1: cada persona decide si recibe el resumen diario y los avisos inmediatos (ambos encendidos). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('sales_digest')->default(true);
            $table->boolean('sales_alerts')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn(['sales_digest', 'sales_alerts']));
    }
};
