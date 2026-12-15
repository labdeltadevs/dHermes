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
        Schema::create('delivery_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->string('docentry');
            $table->string('number', 32);
            $table->uuid('customer_id')->nullable();
            $table->date('doc_date')->nullable();
            $table->boolean('cancelled')->default(false);
            $table->timestampTz('synced_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'docentry'], 'delivery_notes_tenant_docentry_unique');

            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'customer_id'])->references(['tenant_id', 'id'])->on('customers')->restrictOnDelete();

            $table->index(['tenant_id', 'number']);
            $table->index(['tenant_id', 'customer_id']);
            $table->index(['tenant_id', 'customer_id', 'number']);
            $table->index(['tenant_id', 'docentry']);
        });

        DatabaseSchema::addUuidDefaults('delivery_notes');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('delivery_notes');
    }
};
