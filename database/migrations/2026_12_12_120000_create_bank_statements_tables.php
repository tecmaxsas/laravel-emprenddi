<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Extractos bancarios: el lado del BANCO de la conciliación.
 *
 * Hasta ahora la conciliación era de un solo lado: el contador miraba las
 * líneas contables y marcaba a mano las que creía ver en el extracto, con el
 * papel del banco al lado. El extracto nunca entraba al sistema, así que no
 * había forma de cruzar nada ni de saber qué movimiento del banco no estaba
 * en los libros.
 *
 * Con el extracto dentro, el cruce lo propone el sistema y la conciliación
 * deja de depender de que alguien compare dos listas a ojo.
 *
 * ---------------------------------------------------------------------
 * LO CONCILIADO SIGUE VIVIENDO DONDE YA VIVÍA
 * ---------------------------------------------------------------------
 *
 * `journal_entry_lines.bank_reconciled` ya existe y es lo que mira la
 * pantalla de conciliación manual. El cruce automático escribe EN ESA MISMA
 * bandera en vez de inventar un estado paralelo: dos verdades sobre si una
 * línea está conciliada acabarían discrepando, y entonces ninguna de las dos
 * pantallas sería de fiar.
 *
 * Lo que sí es nuevo es el enlace: qué línea del extracto corresponde a qué
 * línea contable.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_statements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();

            // La cuenta contable del banco (1110, 1120…). La conciliación es
            // siempre contra una cuenta concreta.
            $table->foreignId('account_id')->constrained('accounts')->restrictOnDelete();

            $table->string('file_name', 255)->nullable();
            $table->date('period_from')->nullable();
            $table->date('period_to')->nullable();

            // Los saldos que declara el extracto. El de cierre es contra el
            // que se mide si la conciliación cuadró.
            $table->decimal('opening_balance', 18, 2)->nullable();
            $table->decimal('closing_balance', 18, 2)->nullable();

            $table->unsignedInteger('lines_count')->default(0);

            $table->foreignId('uploaded_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['company_id', 'account_id', 'period_to']);
        });

        Schema::create('bank_statement_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bank_statement_id')->constrained('bank_statements')->cascadeOnDelete();

            $table->date('date');
            $table->string('description', 255)->nullable();
            $table->string('reference', 100)->nullable();

            /**
             * Con signo, y a propósito.
             *
             * Un extracto trae dos columnas (débito y crédito) o una sola con
             * signo, según el banco. Guardarlas como vienen obligaría a cada
             * consulta a saber de qué banco es la fila. Aquí se normaliza:
             * POSITIVO entra plata a la cuenta, NEGATIVO sale.
             *
             * Es el mismo sentido que tiene la cuenta en los libros —el banco
             * es un activo: debe aumenta, haber disminuye— así que cruzar es
             * comparar dos números con el mismo criterio.
             */
            $table->decimal('amount', 18, 2);
            $table->decimal('balance', 18, 2)->nullable();

            /**
             *   pendiente  todavía sin cruzar
             *   conciliada cruzada con una línea contable
             *   ignorada   alguien decidió que no cruza (y dijo por qué)
             */
            $table->string('status', 20)->default('pendiente');
            $table->text('ignore_reason')->nullable();

            // El enlace con el libro. `nullOnDelete` y no cascade: si alguien
            // borra el asiento, la línea del extracto sigue siendo un hecho
            // del banco y tiene que volver a quedar pendiente, no desaparecer.
            $table->foreignId('journal_entry_line_id')->nullable()
                ->constrained('journal_entry_lines')->nullOnDelete();

            // Cómo se cruzó: automático sin dudas, o a mano. Sirve para
            // auditar el día que una conciliación no cuadre.
            $table->string('match_type', 20)->nullable();
            $table->dateTime('matched_at')->nullable();
            $table->foreignId('matched_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();

            // El renglón tal como venía, por si hay que releerlo.
            $table->json('raw')->nullable();

            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index(['bank_statement_id', 'date']);
            $table->index(['company_id', 'date', 'amount']);
        });

        /**
         * Cómo se lee el archivo de cada banco.
         *
         * Cada banco colombiano exporta a su manera: Bancolombia pone la
         * fecha en una columna, Davivienda en otra, unos traen débito y
         * crédito separados y otros un solo valor con signo. Sin esto habría
         * que volver a decirle al sistema qué es cada columna en cada carga.
         *
         * Se guarda por cuenta bancaria: cada cuenta es de un banco, y el
         * formato no cambia entre un mes y el siguiente.
         */
        Schema::create('bank_statement_formats', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('accounts')->cascadeOnDelete();

            $table->string('name', 100)->nullable();

            // Desde qué fila empiezan los datos: los extractos traen encabezados
            // y a veces varias filas de membrete antes de la tabla.
            $table->unsignedSmallInteger('header_row')->default(1);

            // Qué columna es cada cosa (índice base 1, como lo ve el usuario
            // en Excel). `amount_column` para un solo valor con signo, o el
            // par débito/crédito cuando el banco los separa.
            $table->unsignedSmallInteger('date_column')->nullable();
            $table->unsignedSmallInteger('description_column')->nullable();
            $table->unsignedSmallInteger('reference_column')->nullable();
            $table->unsignedSmallInteger('amount_column')->nullable();
            $table->unsignedSmallInteger('debit_column')->nullable();
            $table->unsignedSmallInteger('credit_column')->nullable();
            $table->unsignedSmallInteger('balance_column')->nullable();

            // dd/mm/yyyy y yyyy-mm-dd no se distinguen solas en 03/04/2026, y
            // equivocarse mueve el movimiento tres semanas de sitio.
            $table->string('date_format', 20)->default('d/m/Y');

            $table->timestamps();

            $table->unique(['company_id', 'account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('bank_statement_formats');
        Schema::dropIfExists('bank_statement_lines');
        Schema::dropIfExists('bank_statements');
    }
};
