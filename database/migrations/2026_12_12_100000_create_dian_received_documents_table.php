<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las facturas que OTROS nos emitieron, traídas de la DIAN.
 *
 * Es la cara de compras de la facturación electrónica: hasta ahora el
 * sistema solo sabía de lo que la empresa emite. Un documento recibido llega
 * de la DIAN (vía el extractor de apidian), se guarda aquí tal como vino, y
 * desde aquí se «causa»: se convierte en una PurchaseInvoice con su tercero,
 * sus líneas y su asiento.
 *
 * ---------------------------------------------------------------------
 * POR QUÉ UNA TABLA PROPIA Y NO DIRECTAMENTE UNA PurchaseInvoice
 * ---------------------------------------------------------------------
 *
 * Porque son dos cosas distintas y conviene no mezclarlas:
 *
 *  - Lo recibido es un HECHO: la DIAN dice que este proveedor te emitió esto.
 *    No se edita, no se discute y existe aunque nunca lo causes.
 *  - La factura de compra es una DECISIÓN contable: qué producto es cada
 *    renglón, contra qué cuenta va, si mueve inventario.
 *
 * Guardarlo todo como PurchaseInvoice en borrador obligaría a inventar los
 * productos y las cuentas en el momento de traerlo, que es justo lo que no
 * se puede hacer automáticamente. Y dejaría el listado de compras lleno de
 * borradores que nadie pidió.
 *
 * Separados, se puede traer todo el mes de una vez y causar lo que haga
 * falta, cuando haga falta.
 *
 * El XML se guarda completo: es el documento legal y la única fuente para
 * volver a leer un renglón si mañana cambia el mapeo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dian_received_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();

            // El CUFE identifica el documento ante la DIAN y es lo que impide
            // traer dos veces el mismo. Único por empresa y no global: el
            // mismo documento puede llegarle a dos empresas de la plataforma
            // si el proveedor factura a las dos... y aunque no pudiera, un
            // único global ataría empresas que no tienen nada que ver.
            $table->string('cufe', 100);

            // De qué ambiente vino. Un CUFE de producción no existe en
            // habilitación, y mezclarlos en la misma tabla sin distinguirlos
            // haría imposible saber por qué una consulta no encuentra nada.
            $table->string('environment', 20)->default('production');

            $table->string('document_type', 40)->nullable();   // factura, nota crédito...
            $table->string('prefix', 20)->nullable();
            $table->string('number', 40)->nullable();
            $table->string('folio', 60)->nullable();           // prefijo+numero como lo da la DIAN

            $table->date('issue_date')->nullable();

            // El emisor, tal como viene en el documento. Se guarda el nombre
            // ademas del NIT porque el tercero puede no existir todavia en la
            // empresa —y si se crea despues y alguien le cambia el nombre,
            // este sigue diciendo lo que decia la factura—.
            $table->string('supplier_document', 30)->nullable();
            $table->string('supplier_name', 255)->nullable();

            $table->decimal('subtotal', 16, 2)->nullable();
            $table->decimal('tax_total', 16, 2)->nullable();
            $table->decimal('total', 16, 2)->nullable();
            $table->string('currency', 5)->default('COP');

            $table->string('radian_status', 40)->nullable();   // estado RADIAN que reporta la DIAN

            // El documento legal y el resumen que devolvió el extractor.
            $table->longText('xml')->nullable();
            $table->json('payload')->nullable();

            /**
             * Estado de la causación, que es lo único que esta tabla decide.
             *
             *   pending   llegó y nadie lo ha tocado
             *   causada   ya se convirtió en factura de compra
             *   ignorada  alguien decidió que no se causa (y dijo por qué)
             */
            $table->string('status', 20)->default('pending');
            $table->text('ignore_reason')->nullable();

            $table->foreignId('purchase_invoice_id')->nullable()
                ->constrained('purchase_invoices')->nullOnDelete();

            $table->foreignId('third_party_id')->nullable()
                ->constrained('third_parties')->nullOnDelete();

            $table->dateTime('extracted_at')->nullable();
            $table->foreignId('extracted_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();
            $table->dateTime('causada_at')->nullable();
            $table->foreignId('causada_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['company_id', 'cufe']);
            $table->index(['company_id', 'status']);
            $table->index(['company_id', 'issue_date']);
            $table->index(['company_id', 'supplier_document']);
        });

        /**
         * La memoria del emparejamiento: «el código X de este proveedor es
         * este producto mío».
         *
         * Es lo que hace que la causación sirva de algo. La factura del
         * proveedor trae SUS códigos y SUS descripciones; un renglón
         * «CERV-330» del emisor no es un producto de nuestro catálogo. Sin
         * memoria habría que emparejar renglón por renglón en cada factura,
         * y entonces causar cuesta más que teclear.
         *
         * Emparejado una vez, la siguiente factura de ese proveedor se causa
         * sola. Por eso la llave es (proveedor, código del proveedor): el
         * mismo código puede significar cosas distintas en dos proveedores.
         */
        Schema::create('dian_supplier_product_map', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('third_party_id')->constrained('third_parties')->cascadeOnDelete();

            $table->string('supplier_code', 100);
            $table->string('supplier_description', 255)->nullable();

            $table->foreignId('product_id')->nullable()
                ->constrained('products')->nullOnDelete();

            // Para lo que NO es inventario: el arriendo, la papelería, el
            // servicio. Ahí no hay producto que emparejar, hay una cuenta de
            // gasto contra la que va.
            $table->foreignId('account_id')->nullable()
                ->constrained('accounts')->nullOnDelete();

            $table->foreignId('created_by_user_id')->nullable()
                ->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['company_id', 'third_party_id', 'supplier_code'], 'dsp_map_unico');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dian_supplier_product_map');
        Schema::dropIfExists('dian_received_documents');
    }
};
