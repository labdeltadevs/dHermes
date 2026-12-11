<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_events', function (Blueprint $table) {
            $table->unsignedSmallInteger('voucher_item')->default(0)->after('voucher_code');

            $table->dropUnique('collection_events_tenant_voucher_unique');
            $table->unique(
                ['tenant_id', 'voucher_code', 'voucher_item'],
                'collection_events_tenant_voucher_item_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::table('collection_events', function (Blueprint $table) {
            $table->dropUnique('collection_events_tenant_voucher_item_unique');
            $table->unique(['tenant_id', 'voucher_code'], 'collection_events_tenant_voucher_unique');

            $table->dropColumn('voucher_item');
        });
    }
};
