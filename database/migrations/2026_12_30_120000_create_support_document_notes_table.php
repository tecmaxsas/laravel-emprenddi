<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('support_document_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dian_resolution_id')->nullable()->constrained('dian_resolutions')->nullOnDelete();
            $table->string('prefix', 10);
            $table->unsignedBigInteger('number');
            $table->unsignedSmallInteger('reason_code');
            $table->text('notes')->nullable();
            // Lo ajustado, por línea del documento original. En una anulación va
            // vacío: es el documento entero.
            $table->json('lines')->nullable();
            $table->decimal('subtotal', 18, 2)->default(0);
            $table->decimal('tax_total', 18, 2)->default(0);
            $table->decimal('total', 18, 2)->default(0);
            $table->decimal('retention_total', 18, 2)->default(0);
            $table->string('dian_status', 20)->nullable();
            $table->string('dian_status_code', 10)->nullable();
            $table->timestamp('dian_sent_at')->nullable();
            $table->string('cufe', 200)->nullable();
            $table->text('qr_url')->nullable();
            $table->text('dian_error_message')->nullable();
            $table->json('dian_response')->nullable();
            // Aceptada por la DIAN y aplicada en la contabilidad son dos cosas.
            $table->timestamp('applied_at')->nullable();
            $table->foreignId('journal_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['company_id', 'prefix', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('support_document_notes');
    }
};
