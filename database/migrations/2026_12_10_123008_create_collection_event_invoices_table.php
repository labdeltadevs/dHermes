<?php

use App\Support\Database\DatabaseSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('collection_event_invoices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('tenant_id');
            $table->uuid('collection_event_id');
            $table->uuid('invoice_id');
            $table->decimal('amount', 19, 6);
            $table->unsignedInteger('position')->default(1);
            $table->timestampsTz();

            $table->unique(['tenant_id', 'id']);
            $table->unique(['tenant_id', 'collection_event_id', 'invoice_id'], 'collection_event_invoices_event_invoice_unique');
            $table->foreign('tenant_id')->references('id')->on('tenants')->cascadeOnDelete();
            $table->foreign(['tenant_id', 'collection_event_id'])->references(['tenant_id', 'id'])->on('collection_events')->restrictOnDelete();
            $table->foreign(['tenant_id', 'invoice_id'])->references(['tenant_id', 'id'])->on('invoices')->restrictOnDelete();
            $table->index(['tenant_id', 'invoice_id']);
            $table->index(['tenant_id', 'collection_event_id']);
        });

        DatabaseSchema::addUuidDefaults('collection_event_invoices');

        // Backfill: cada cobro regular existente pasa a tener su línea única.
        DB::table('collection_events')
            ->whereNotNull('invoice_id')
            ->orderBy('id')
            ->chunkById(500, function ($events): void {
                $now = now();

                $rows = [];
                foreach ($events as $event) {
                    $rows[] = [
                        'id' => (string) Str::uuid(),
                        'tenant_id' => $event->tenant_id,
                        'collection_event_id' => $event->id,
                        'invoice_id' => $event->invoice_id,
                        'amount' => $event->amount,
                        'position' => 1,
                        'created_at' => $event->created_at ?? $now,
                        'updated_at' => $event->updated_at ?? $now,
                    ];
                }

                if ($rows !== []) {
                    DB::table('collection_event_invoices')->insert($rows);
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('collection_event_invoices');
    }
};
