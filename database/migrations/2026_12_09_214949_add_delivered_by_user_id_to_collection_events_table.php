<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_events', function (Blueprint $table): void {
            $table->foreignUuid('delivered_by_user_id')
                ->nullable()
                ->after('seller_user_id')
                ->constrained('users')
                ->nullOnDelete();

            $table->index(['tenant_id', 'delivered_by_user_id']);
        });
    }

    public function down(): void
    {
        Schema::table('collection_events', function (Blueprint $table): void {
            $table->dropForeign(['delivered_by_user_id']);
            $table->dropColumn('delivered_by_user_id');
        });
    }
};
