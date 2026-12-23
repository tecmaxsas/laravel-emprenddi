<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de correcciones de placa de una sesion de parqueo.
 *
 * El operario de la porteria digita la placa en segundos y se equivoca: un 0
 * por una O, dos letras volteadas. Hasta ahora la unica salida era anular la
 * entrada y volver a registrarla con el carro ya adentro y la fila esperando.
 *
 * Al permitir corregirla hay que poder responder despues quien la cambio y
 * cual era la anterior: una placa corregida puede volver gratis un parqueo
 * cobrado si la nueva tiene mensualidad. Cada correccion queda aqui como
 * {from, to, at, user_id, user_name, reason}.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('parking_sessions', function (Blueprint $table) {
            $table->json('plate_history')->nullable()->after('plate');
        });
    }

    public function down(): void
    {
        Schema::table('parking_sessions', function (Blueprint $table) {
            $table->dropColumn('plate_history');
        });
    }
};
