<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Drop the existing unique constraint (which backs the index)
        // This works on both PostgreSQL and SQLite.
        Schema::table('collection_events', function (Blueprint $table) {
            $table->dropUnique('collection_events_tenant_voucher_item_unique');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            // Create a partial unique index that only applies to non-voucher-blocking statuses.
            // Voucher codes from cancelled or rejected collections can be reused.
            DB::statement(
                'CREATE UNIQUE INDEX collection_events_tenant_voucher_item_unique_active '
                .'ON collection_events (tenant_id, voucher_code, voucher_item) '
                ."WHERE status NOT IN ('cancelled', 'rejected')"
            );

            return;
        }

        // SQLite doesn't support partial indexes.
        // We rely on application-level validation in RegisterCollectionBlock, RegisterFlashCollection,
        // and RegisterCollectionBatch which filter by status.
        // No database-level unique constraint is created for SQLite.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX IF EXISTS collection_events_tenant_voucher_item_unique_active');
        }

        // Recreate the original unique CONSTRAINT (not a raw index) so that
        // Laravel's dropUnique in the earlier migration continues to work.
        Schema::table('collection_events', function (Blueprint $table) {
            $table->unique(
                ['tenant_id', 'voucher_code', 'voucher_item'],
                'collection_events_tenant_voucher_item_unique'
            );
        });
    }
};
