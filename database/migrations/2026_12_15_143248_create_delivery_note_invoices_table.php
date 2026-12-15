<?php

use App\Support\Database\DatabaseSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('delivery_note_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('delivery_note_id');
            $table->uuid('invoice_id');
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'delivery_note_id', 'invoice_id'], 'delivery_note_invoices_tenant_note_invoice_unique');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'delivery_note_id'])->references(['tenant_id', 'id'])->on('delivery_notes')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->cascadeOnDelete();

            $table->index(['tenant_id', 'invoice_id']);
            $table->index(['tenant_id', 'delivery_note_id']);
        });

        DatabaseSchema::addUuidDefaults('delivery_note_invoices');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_note_invoices');
    }
};
