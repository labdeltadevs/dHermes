<?php

use App\Enums\ExportStatus;
use App\Enums\ExportType;
use App\Support\Database\DatabaseSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exports', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('user_id');
            $table->enum('type', ExportType::values());
            $table->enum('status', ExportStatus::values())->default(ExportStatus::Queued->value);
            $table->json('filters');
            $table->string('disk', 32)->nullable();
            $table->string('path')->nullable();
            $table->string('file_name')->nullable();
            $table->char('checksum', 64)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->text('error')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->restrictOnDelete();
            $table->index(['tenant_id', 'user_id', 'status']);
            $table->index(['status', 'expires_at']);
        });

        DatabaseSchema::addUuidDefaults('exports');
    }

    public function down(): void
    {
        Schema::dropIfExists('exports');
    }
};
