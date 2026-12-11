<?php

namespace App\Support\Exports;

use App\Models\CollectionEvent;
use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportExportHeaders;
use App\Support\Collection\CollectionReportPdfGenerator;
use App\Support\Exports\Contracts\ExportsFiles;
use Illuminate\Support\Collection;

final class CollectionReportPdfExporter implements ExportsFiles
{
    /**
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     */
    public function generate(User $user, array $filters): string
    {
        /** @var Collection<int, CollectionEvent> $events */
        $events = app(CollectionQuery::class)->filtered($user, $filters)->get();

        $headers = CollectionReportExportHeaders::for($user, $filters);

        return app(CollectionReportPdfGenerator::class)->generate(
            $events,
            $filters,
            $headers['tenantName'],
            $headers['sellerNames'],
            $headers['statusLabel'],
            $headers['paymentMethodLabels'],
            $headers['generatedByName'],
            $headers['cityNames'],
        );
    }

    /**
     * @param  array{from: string, to: string}  $filters
     */
    public function fileName(array $filters, string $contents): string
    {
        return 'cobranzas_'.$filters['from'].'_a_'.$filters['to'].'.pdf';
    }
}
