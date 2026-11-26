<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('collection_events', function (Blueprint $table): void {
            $table->text('flash_cardcode')->nullable()->change();
            $table->text('flash_customer_name')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('collection_events', function (Blueprint $table): void {
            $table->string('flash_cardcode', 32)->nullable()->change();
            $table->string('flash_customer_name', 255)->nullable()->change();
        });
    }
};
