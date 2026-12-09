<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cambios recibidos de la Academia que esperan incorporarse a las bases de datos. El contenido llega cifrado
 * para la responsable y la organización; el servidor solo ve la clave técnica (p. ej. "docente:12") y el tipo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academia_inbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('clave', 120)->index();
            $table->string('tipo', 20);
            $table->longText('ciphertext');
            $table->json('llaves');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academia_inbox');
    }
};
