<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bases de datos internas (listas de contactos). Todo el contenido se cifra en el navegador:
 * el servidor no conoce ni el nombre de la lista, ni sus columnas, ni sus registros.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_lists', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('owner_id')->constrained('users')->cascadeOnDelete();
            $table->longText('meta_ciphertext');     // { nombre, descripción, origen, finalidad, base, conservación, campos }
            $table->text('owner_key');               // llave de la lista envuelta con la bóveda del dueño (o sellada tras transferencia)
            $table->unsignedInteger('revision')->default(1);
            $table->unsignedInteger('record_count')->default(0);
            $table->timestamps();
        });

        Schema::create('data_list_access', function (Blueprint $table) {
            $table->id();
            $table->foreignId('data_list_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->text('sealed_key');
            $table->string('permission', 10)->default('view');
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['data_list_id', 'user_id']);
        });

        Schema::create('data_records', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('data_list_id')->constrained()->cascadeOnDelete();
            $table->text('ciphertext');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_records');
        Schema::dropIfExists('data_list_access');
        Schema::dropIfExists('data_lists');
    }
};
