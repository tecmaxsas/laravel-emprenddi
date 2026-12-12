<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Los eventos RADIAN registrados ante la DIAN sobre una factura recibida.
 *
 * RADIAN es el registro de las facturas electrónicas que circulan como
 * título valor. Sobre una factura a crédito que nos emitieron, el
 * adquiriente —nosotros— registra: que la recibió (030), que recibió el bien
 * o servicio (032), y que la acepta (033) o la rechaza (031).
 *
 * Se guarda CADA intento, no solo los que salieron bien. Dos razones:
 *
 *  - La DIAN puede rechazar un evento con una regla concreta («LGC62: la
 *    factura no es a crédito»), y ese motivo hay que poder volver a leerlo.
 *  - Un rechazo (031) es IRREVERSIBLE: la factura ya no puede ser título
 *    valor. Quién lo registró y cuándo no puede depender de la memoria de
 *    nadie.
 *
 * El `cude` es el identificador del EVENTO ante la DIAN, distinto del CUFE
 * de la factura. Confundirlos es fácil y lleva a consultar el documento
 * equivocado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dian_radian_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('received_document_id')
                ->constrained('dian_received_documents')->cascadeOnDelete();

            // El id que entiende el proveedor y el código con el que la DIAN
            // lo conoce. Se guardan LOS DOS a propósito: el mapeo entre ambos
            // lo define el proveedor y podría cambiar, y sin el código DIAN
            // no habría forma de saber después qué se registró de verdad.
            $table->unsignedTinyInteger('event_id');
            $table->string('dian_code', 5);

            $table->unsignedTinyInteger('type_rejection_id')->nullable();

            /**
             *   enviado    la DIAN lo aceptó
             *   rechazado  la DIAN lo rechazó (con su regla en el mensaje)
             *   error      ni siquiera llegó a la DIAN
             */
            $table->string('status', 20);
            $table->string('cude', 100)->nullable();

            // El nombre del ApplicationResponse que devolvió la DIAN. Empieza
            // por «ar» + el código del evento (ar030, ar032…), así que es la
            // forma de comprobar QUÉ evento quedó registrado de verdad, no el
            // que creíamos estar mandando.
            $table->string('xml_file_name', 150)->nullable();
            $table->string('dian_code_confirmado', 5)->nullable();

            $table->text('message')->nullable();
            $table->json('response')->nullable();

            $table->foreignId('created_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['company_id', 'received_document_id']);
            $table->index(['received_document_id', 'dian_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dian_radian_events');
    }
};
