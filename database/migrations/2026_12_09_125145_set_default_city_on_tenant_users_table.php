<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_users', function (Blueprint $table) {
            $table->string('city', 120)->nullable()->default('La Paz')->change();
        });

        DB::table('tenant_users')
            ->whereIn('role', ['seller', 'collector'])
            ->whereNull('city')
            ->update(['city' => 'La Paz']);
    }

    public function down(): void
    {
        Schema::table('tenant_users', function (Blueprint $table) {
            $table->string('city', 120)->nullable()->default(null)->change();
        });
    }
};
