<?php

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
        Schema::table('collection_event_invoices', function (Blueprint $table) {
            $table->uuid('delivery_note_id')->nullable()->after('invoice_id');
            $table->string('delivery_note_number', 32)->nullable()->after('delivery_note_id');

            $table->foreign(['tenant_id', 'delivery_note_id'], 'collection_event_invoices_delivery_note_foreign')
                ->references(['tenant_id', 'id'])
                ->on('invoice_delivery_notes')
                ->nullOnDelete();
        });

        Schema::table('collection_events', function (Blueprint $table) {
            $table->string('delivery_note_number', 32)->nullable()->after('flash_customer_name');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('collection_event_invoices', function (Blueprint $table) {
            $table->dropForeign('collection_event_invoices_delivery_note_foreign');
            $table->dropColumn(['delivery_note_id', 'delivery_note_number']);
        });

        Schema::table('collection_events', function (Blueprint $table) {
            $table->dropColumn('delivery_note_number');
        });
    }
};
