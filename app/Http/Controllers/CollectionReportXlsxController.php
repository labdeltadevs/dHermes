<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportExportHeaders;
use App\Support\Collection\CollectionReportFilters;
use App\Support\Collection\CollectionReportXlsxGenerator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class CollectionReportXlsxController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403);

        $filters = CollectionReportFilters::fromRequest($request);
        $events = app(CollectionQuery::class)->filtered($user, $filters)->get();
        $headers = CollectionReportExportHeaders::for($user, $filters);

        $xlsx = app(CollectionReportXlsxGenerator::class)->generate($events, $filters, $headers);

        // La huella en el nombre permite detectar cualquier manipulacion del archivo.
        $checksum = substr(hash('sha256', $xlsx), 0, 16);
        $filename = 'cobranzas_'.$filters['from'].'_a_'.$filters['to'].'_'.$checksum.'.xlsx';

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }
}
