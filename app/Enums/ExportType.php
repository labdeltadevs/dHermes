<?php

namespace App\Enums;

use App\Support\Exports\CollectionReportPdfExporter;
use App\Support\Exports\CollectionReportXlsxExporter;
use App\Support\Exports\Contracts\ExportsFiles;

enum ExportType: string
{
    case CollectionReportPdf = 'collection_report_pdf';
    case CollectionReportXlsx = 'collection_report_xlsx';

    public function label(): string
    {
        return match ($this) {
            self::CollectionReportPdf => 'Reporte de cobranzas (PDF)',
            self::CollectionReportXlsx => 'Reporte de cobranzas (Excel)',
        };
    }

    public function extension(): string
    {
        return match ($this) {
            self::CollectionReportPdf => 'pdf',
            self::CollectionReportXlsx => 'xlsx',
        };
    }

    public function contentType(): string
    {
        return match ($this) {
            self::CollectionReportPdf => 'application/pdf',
            self::CollectionReportXlsx => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        };
    }

    /**
     * @return class-string<ExportsFiles>
     */
    public function exporter(): string
    {
        return match ($this) {
            self::CollectionReportPdf => CollectionReportPdfExporter::class,
            self::CollectionReportXlsx => CollectionReportXlsxExporter::class,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
