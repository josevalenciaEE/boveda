<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ayuda (1.9.0): banco de preguntas del asistente y preguntas que no tuvieron respuesta.
 * Al crear las tablas se carga el banco inicial (database/data/ayuda-banco.php); queda editable en ChatBot.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('help_articles', function (Blueprint $table) {
            $table->id();
            $table->string('clave', 80)->nullable()->unique();      // las del banco inicial (para actualizarlas en versiones nuevas)
            $table->string('categoria', 60);
            $table->string('titulo', 200);
            $table->text('variantes')->nullable();                 // otras formas de preguntarlo, una por línea
            $table->text('respuesta');                             // texto con formato simple: pasos, **negrita**, [enlace](/ruta)
            $table->json('perfiles');                              // todos, admin, supervisor, vendedor, custodio
            $table->string('modulo', 40)->nullable();              // además, solo quien tenga este módulo
            $table->boolean('activo')->default(true);
            $table->unsignedInteger('orden')->default(100);
            $table->unsignedInteger('consultas')->default(0);
            $table->unsignedInteger('util')->default(0);
            $table->unsignedInteger('no_util')->default(0);
            $table->timestamp('editado_at')->nullable();           // editada por un administrador: no la pisa una actualización del banco
            $table->foreignId('editado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('help_questions', function (Blueprint $table) {
            $table->id();
            $table->char('huella', 64)->unique();                  // texto normalizado: agrupa la misma pregunta
            $table->string('texto', 300);                          // con correos y números enmascarados
            $table->string('perfiles', 120)->nullable();
            $table->string('pagina', 120)->nullable();
            $table->unsignedInteger('veces')->default(1);
            $table->foreignId('help_article_id')->nullable()->constrained('help_articles')->nullOnDelete();
            $table->timestamp('resuelta_at')->nullable();
            $table->timestamps();
        });

        \App\Support\AyudaBanco::cargar();
    }

    public function down(): void
    {
        Schema::dropIfExists('help_questions');
        Schema::dropIfExists('help_articles');
    }
};
