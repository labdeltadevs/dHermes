<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_events', function (Blueprint $table) {
            $table->uuid('mixed_group_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('collection_events', function (Blueprint $table) {
            $table->dropColumn('mixed_group_id');
        });
    }
};