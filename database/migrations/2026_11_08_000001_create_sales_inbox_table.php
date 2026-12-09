<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Buzón de prospectos (Ventas 1.4.0). Cada envío del formulario público llega cifrado en el navegador del visitante
 * con una llave AES nueva, sellada (RSA-OAEP) para cada supervisor y para la llave de la organización.
 * Al asignarlo, el supervisor lo vuelve a cifrar para la base Leads del vendedor y la entrada se borra.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_inbox', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('sitio', 40)->index();
            $table->longText('ciphertext');            // { nombre, institucion, cargo, correo, whatsapp, interes, mensaje, pagina }
            $table->json('llaves');                    // { user_id: llave sellada, …, "org": llave sellada }
            $table->char('pais', 2)->nullable();
            $table->string('contacto_canal', 15)->nullable();
            $table->text('contacto_dato')->nullable();  // solo el dato del canal elegido, cifrado con APP_KEY
            $table->timestamp('consentimiento_at')->nullable();
            $table->string('consentimiento_version', 20)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_inbox');
    }
};
