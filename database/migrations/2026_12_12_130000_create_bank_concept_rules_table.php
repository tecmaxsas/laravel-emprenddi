<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Cuando el extracto diga esto, va contra esta cuenta.»
 *
 * Los movimientos que están en el banco y no en los libros son casi siempre
 * los mismos todos los meses: la comisión de manejo, el 4x1000, los
 * intereses, la cuota de administración. Registrarlos uno por uno cada mes
 * es el trabajo que la conciliación automática tenía que quitar.
 *
 * Aprendido una vez, el mes siguiente el sistema ya sabe contra qué cuenta
 * va «COMISION MANEJO» y lo propone solo.
 *
 * El patrón se guarda por cuenta bancaria: el mismo texto puede significar
 * cosas distintas en dos bancos, y una regla de un banco aplicada a otro
 * mandaría el gasto a la cuenta equivocada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_concept_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();

            // Lo que se busca dentro de la descripción del extracto. Se guarda
            // normalizado (mayúsculas, sin tildes) para que «Comisión» y
            // «COMISION» sean la misma regla.
            $table->string('pattern', 150);

            // Contra qué cuenta va el movimiento.
            $table->foreignId('counterpart_account_id')->constrained('accounts')->restrictOnDelete();

            $table->foreignId('third_party_id')->nullable()
                ->constrained('third_parties')->nullOnDelete();

            $table->unsignedInteger('veces_usada')->default(0);

            $table->foreignId('created_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['company_id', 'account_id', 'pattern'], 'bcr_unico');
        });

        // De qué línea del extracto nació un asiento. Sin esto, un asiento
        // creado desde la conciliación no se distingue de uno hecho a mano,
        // y no habría forma de deshacerlo con seguridad.
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->foreignId('journal_entry_id')->nullable()->after('journal_entry_line_id')
                ->constrained('journal_entries')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('bank_statement_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('journal_entry_id');
        });

        Schema::dropIfExists('bank_concept_rules');
    }
};
