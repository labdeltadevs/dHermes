<?php

namespace App\Support\Collection;

use App\Models\CollectionEvent;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class CollectionReportPdfGenerator
{
    /**
     * @param  Collection<int, CollectionEvent>  $events
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     */
    public function generate(
        Collection $events,
        array $filters,
        ?string $tenantName,
        ?string $sellerName,
        ?string $statusLabel,
        ?string $paymentMethodLabel,
        ?string $generatedByName,
        ?string $cityNames = null,
    ): string {
        $html = $this->generateHtml(
            $events,
            $filters,
            $tenantName,
            $sellerName,
            $statusLabel,
            $paymentMethodLabel,
            $generatedByName,
            $cityNames,
        );

        $options = new Options;
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html, 'UTF-8');
        // Oficio/folio: 8.5 x 13 pulgadas (612 x 936 puntos), vertical.
        $dompdf->setPaper([0.0, 0.0, 612.0, 936.0]);
        $dompdf->render();

        return (string) $dompdf->output();
    }

    /**
     * @param  Collection<int, CollectionEvent>  $events
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     */
    public function generateHtml(
        Collection $events,
        array $filters,
        ?string $tenantName,
        ?string $sellerName,
        ?string $statusLabel,
        ?string $paymentMethodLabel,
        ?string $generatedByName,
        ?string $cityNames = null,
    ): string {
        $data = CollectionReportData::fromEvents($events);
        $generatedAt = Carbon::now();

        return view('reports.collections-pdf', [
            'tenantName' => $tenantName,
            'filters' => $filters,
            'sellerName' => $sellerName,
            'statusLabel' => $statusLabel,
            'paymentMethodLabel' => $paymentMethodLabel,
            'generatedByName' => $generatedByName,
            'cityNames' => $cityNames,
            'reportCode' => 'RCO-'.$generatedAt->format('Ymd-His'),
            'rows' => $data->rows,
            'arqueo' => $data->arqueo,
            'arqueoByStatus' => $data->arqueoByStatus,
            'cityTotals' => $data->cityTotals,
            'totalCount' => $data->rows->count(),
            'generatedAt' => $generatedAt,
        ])->render();
    }
}
