<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportExportHeaders;
use App\Support\Collection\CollectionReportFilters;
use App\Support\Collection\CollectionReportPdfGenerator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CollectionReportPdfController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $filters = CollectionReportFilters::fromRequest($request);
        $events = app(CollectionQuery::class)->filtered($user, $filters)->get();

        $headers = CollectionReportExportHeaders::for($user, $filters);

        $pdf = app(CollectionReportPdfGenerator::class)->generate(
            $events,
            $filters,
            $headers['tenantName'],
            $headers['sellerNames'],
            $headers['statusLabel'],
            $headers['paymentMethodLabels'],
            $headers['generatedByName'],
            $headers['cityNames'],
        );

        $filename = 'cobranzas_'.$filters['from'].'_a_'.$filters['to'].'.pdf';

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
