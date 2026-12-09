<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
| Solicitudes de derechos del titular (Ley 21.719): acceso, rectificación, supresión, oposición, portabilidad, bloqueo.
| El servidor no puede buscar en las bases de datos (van cifradas): cada persona revisa en su navegador las bases a
| las que tiene acceso y deja aquí su resumen. El anexo con los datos del titular viaja cifrado solo para los
| administradores y se borra al cerrar la solicitud.
*/
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('data_requests', function (Blueprint $t) {
            $t->id();
            $t->string('folio', 20)->unique();
            $t->string('tipo', 20);
            $t->text('titular');                         // cifrado con APP_KEY: { nombre, correo, rut, telefono }
            $t->string('canal', 20)->default('correo');
            $t->date('recibida_el');
            $t->date('vence_el');
            $t->boolean('prorrogada')->default(false);
            $t->text('motivo_prorroga')->nullable();
            $t->text('notas')->nullable();
            $t->string('estado', 12)->default('abierta')->index();
            $t->text('respuesta')->nullable();
            $t->foreignId('creada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('cerrada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('cerrada_el')->nullable();
            $t->timestamps();
        });

        Schema::create('data_request_reviews', function (Blueprint $t) {
            $t->id();
            $t->foreignId('data_request_id')->constrained()->cascadeOnDelete();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('estado', 20)->default('pendiente');   // pendiente | sin_coincidencias | procesado | sin_bases
            $t->json('resumen')->nullable();                  // conteos, nunca contenido
            $t->longText('anexo')->nullable();                // sobre AES-GCM con los datos del titular
            $t->json('anexo_llaves')->nullable();             // { admin_id: llave sellada RSA }
            $t->text('notas')->nullable();
            $t->timestamp('revisado_el')->nullable();
            $t->timestamps();
            $t->unique(['data_request_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_request_reviews');
        Schema::dropIfExists('data_requests');
    }
};
