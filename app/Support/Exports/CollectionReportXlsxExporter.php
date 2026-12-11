<?php

namespace App\Support\Exports;

use App\Models\CollectionEvent;
use App\Models\User;
use App\Queries\CollectionQuery;
use App\Support\Collection\CollectionReportExportHeaders;
use App\Support\Collection\CollectionReportXlsxGenerator;
use App\Support\Exports\Contracts\ExportsFiles;
use Illuminate\Support\Collection;

final class CollectionReportXlsxExporter implements ExportsFiles
{
    /**
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     */
    public function generate(User $user, array $filters): string
    {
        /** @var Collection<int, CollectionEvent> $events */
        $events = app(CollectionQuery::class)->filtered($user, $filters)->get();

        return app(CollectionReportXlsxGenerator::class)->generate(
            $events,
            $filters,
            CollectionReportExportHeaders::for($user, $filters),
        );
    }

    /**
     * @param  array{from: string, to: string}  $filters
     */
    public function fileName(array $filters, string $contents): string
    {
        // La huella corta en el nombre permite detectar modificaciones del archivo.
        return 'cobranzas_'.$filters['from'].'_a_'.$filters['to'].'_'
            .substr(hash('sha256', $contents), 0, 16).'.'.$this->extension();
    }

    private function extension(): string
    {
        return 'xlsx';
    }
}
