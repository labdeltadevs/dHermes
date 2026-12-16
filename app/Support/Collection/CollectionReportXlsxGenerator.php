<?php

namespace App\Support\Collection;

use App\Models\CollectionEvent;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Color;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Exportador XLSX del reporte de cobranzas: hoja Detalle (lista plana ordenada
 * por fecha de registro), hoja Resumen (totales, arqueo y ciudades) y hoja
 * Arqueo (entrega por cobrador, para marcar «Recibido» y firmar a bolígrafo).
 */
final class CollectionReportXlsxGenerator
{
    /** Paleta corporativa en escala de grises, alineada con el PDF. */
    private const INK = 'FF111827';

    private const STRONG = 'FF374151';

    private const MUTED = 'FF6B7280';

    private const FAINT = 'FF9CA3AF';

    private const BORDER = 'FFD1D5DB';

    private const BORDER_SOFT = 'FFE5E7EB';

    private const SECTION = 'FFF3F4F6';

    private const ALTERNATE = 'FFF9FAFB';

    private const FONT = 'Calibri';

    private const DETAIL_COLUMNS = [
        'Identificador app',
        'UUID interno',
        'Factura(s)',
        'Código cliente',
        'Cliente',
        'Cobrado por',
        'Ciudad',
        'Método de pago',
        'Id. voucher',
        'Aplicación',
        'Monto',
        'Fecha / hora de registro',
        'Estado',
        'Entregado Por',
    ];

    private const DETAIL_WIDTHS = [20, 34, 26, 16, 34, 24, 18, 18, 22, 44, 14, 22, 16, 24];

    /**
     * @param  Collection<int, CollectionEvent>  $events
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     * @param  array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}  $headers
     */
    public function generate(Collection $events, array $filters, array $headers): string
    {
        $data = CollectionReportData::fromEvents($events);
        $generatedAt = Carbon::now();
        $reportCode = 'RCO-'.$generatedAt->format('Ymd-His');
        $checksum = $data->checksum();

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getProperties()
            ->setTitle('Reporte de cobranzas')
            ->setSubject('Cobranzas del '.$filters['from'].' al '.$filters['to'])
            ->setCreator($headers['generatedByName'])
            ->setCompany((string) ($headers['tenantName'] ?? ''))
            ->setDescription('Huella de datos SHA-256: '.$checksum);

        $detail = $spreadsheet->getActiveSheet();
        $detail->setTitle('Detalle');
        $this->writeDetail($detail, $data, $filters, $headers, $reportCode, $generatedAt);

        $summary = $spreadsheet->createSheet();
        $summary->setTitle('Resumen');
        $this->writeSummary($summary, $data, $filters, $headers, $reportCode, $generatedAt, $checksum);

        $delivery = $spreadsheet->createSheet();
        $delivery->setTitle('Arqueo');
        $this->writeDeliverySheet($delivery, $data, $filters, $headers, $reportCode, $generatedAt);

        $spreadsheet->setActiveSheetIndex(0);

        try {
            return $this->toBytes($spreadsheet);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    /**
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     * @param  array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}  $headers
     */
    private function writeDetail(
        Worksheet $sheet,
        CollectionReportData $data,
        array $filters,
        array $headers,
        string $reportCode,
        Carbon $generatedAt,
    ): void {
        $this->documentTitle($sheet, 'Reporte de cobranzas · Detalle', $filters, $headers, $reportCode, $generatedAt, count(self::DETAIL_COLUMNS));

        $lastColumn = $this->column(count(self::DETAIL_COLUMNS) - 1);
        $rows = $data->rowsByCreatedAt();
        $headerRow = 6;

        foreach (self::DETAIL_COLUMNS as $index => $label) {
            $column = $this->column($index);
            $sheet->setCellValueExplicit($column.$headerRow, $label, DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth(self::DETAIL_WIDTHS[$index]);
        }

        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$headerRow)->applyFromArray([
            'font' => ['name' => self::FONT, 'size' => 9, 'bold' => true, 'color' => ['rgb' => self::STRONG]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTION]],
            'alignment' => ['vertical' => Alignment::VERTICAL_CENTER, 'horizontal' => Alignment::HORIZONTAL_LEFT],
            'borders' => [
                'top' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER]],
                'bottom' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => self::STRONG]],
            ],
        ]);
        $sheet->getRowDimension($headerRow)->setRowHeight(26);

        if ($rows->isEmpty()) {
            $emptyRow = $headerRow + 1;
            $sheet->setCellValueExplicit('A'.$emptyRow, 'Sin cobros para este periodo y filtros.', DataType::TYPE_STRING);
            $sheet->mergeCells('A'.$emptyRow.':'.$lastColumn.$emptyRow);
            $sheet->getStyle('A'.$emptyRow)->getFont()
                ->setName(self::FONT)
                ->setSize(10)
                ->setColor(new Color(self::FAINT));
            $sheet->getStyle('A'.$emptyRow)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);

            return;
        }

        $rowNumber = $headerRow;

        foreach ($rows as $row) {
            $rowNumber++;

            $this->text($sheet, 'A'.$rowNumber, $row['number_code']);
            $this->text($sheet, 'B'.$rowNumber, $row['id']);
            $this->text($sheet, 'C'.$rowNumber, $row['invoice']);
            $this->text($sheet, 'D'.$rowNumber, $row['cardcode']);
            $this->text($sheet, 'E'.$rowNumber, $row['customer']);
            $this->text($sheet, 'F'.$rowNumber, $row['seller']);
            $this->text($sheet, 'G'.$rowNumber, $row['city'] !== '' ? $row['city'] : 'Sin ciudad');
            $this->text($sheet, 'H'.$rowNumber, $row['method_label']);
            $this->text($sheet, 'I'.$rowNumber, $row['voucher']);
            $this->text($sheet, 'J'.$rowNumber, $row['application']);

            $sheet->setCellValueExplicit('K'.$rowNumber, $row['amount'], DataType::TYPE_NUMERIC);

            if ($row['created_at_value'] instanceof DateTimeInterface) {
                $serial = ExcelDate::PHPToExcel($row['created_at_value']);

                if (is_numeric($serial)) {
                    $sheet->setCellValueExplicit('L'.$rowNumber, (float) $serial, DataType::TYPE_NUMERIC);
                }
            }

            $this->text($sheet, 'M'.$rowNumber, $row['status']);
            $this->text($sheet, 'N'.$rowNumber, $row['delivered_by']);
        }

        $lastRow = $rowNumber;
        $firstRow = $headerRow + 1;

        // El estilo se aplica por rangos, no por celda: es mucho más rápido en reportes grandes.
        $sheet->getStyle('A'.$firstRow.':'.$lastColumn.$lastRow)->applyFromArray([
            'font' => ['name' => self::FONT, 'size' => 10, 'color' => ['rgb' => self::INK]],
            'alignment' => [
                'vertical' => Alignment::VERTICAL_TOP,
                'horizontal' => Alignment::HORIZONTAL_LEFT,
                'wrapText' => true,
            ],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::BORDER_SOFT]]],
        ]);

        $sheet->getStyle('K'.$firstRow.':K'.$lastRow)->applyFromArray([
            'numberFormat' => ['formatCode' => '#,##0.00'],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
        ]);

        $sheet->getStyle('L'.$firstRow.':L'.$lastRow)->applyFromArray([
            'numberFormat' => ['formatCode' => 'dd/mm/yyyy hh:mm'],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT],
        ]);

        for ($alternateRow = $firstRow; $alternateRow <= $lastRow; $alternateRow += 2) {
            $sheet->getStyle('A'.$alternateRow.':'.$lastColumn.$alternateRow)->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()->setARGB(self::ALTERNATE);
        }

        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$lastRow)->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle('A'.$headerRow.':'.$lastColumn.$lastRow)->getBorders()->getInside()
            ->setBorderStyle(Border::BORDER_HAIR)
            ->setColor(new Color(self::BORDER_SOFT));

        $sheet->freezePane('A'.($headerRow + 1));
        $sheet->setAutoFilter('A'.$headerRow.':'.$lastColumn.$lastRow);
        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
    }

    /**
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     * @param  array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}  $headers
     */
    private function writeSummary(
        Worksheet $sheet,
        CollectionReportData $data,
        array $filters,
        array $headers,
        string $reportCode,
        Carbon $generatedAt,
        string $checksum,
    ): void {
        $this->documentTitle($sheet, 'Reporte de cobranzas · Resumen', $filters, $headers, $reportCode, $generatedAt, 4);

        $sheet->getDefaultColumnDimension()->setWidth(18);

        foreach (['A' => 30, 'B' => 26, 'C' => 12, 'D' => 18] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $row = 5;
        $row = $this->sectionTitle($sheet, $row, 'Filtros del reporte', 4);

        foreach ($this->filterFacts($filters, $headers, $data) as $label => $value) {
            $this->text($sheet, 'A'.$row, $label);
            $sheet->getStyle('A'.$row)->getFont()->setName(self::FONT)->setSize(10)->setBold(true)
                ->setColor(new Color(self::MUTED));

            $this->text($sheet, 'B'.$row, $value);
            $sheet->getStyle('B'.$row)->getFont()->setName(self::FONT)->setSize(10)->setColor(new Color(self::INK));

            $row++;
        }

        $row = $this->sectionTitle($sheet, $row + 1, 'Total general por moneda', 4);
        $row = $this->tableHeader($sheet, $row, ['Moneda', 'Concepto', 'Cobros', 'Monto']);

        foreach ($data->arqueo as $currencyTotal) {
            $this->text($sheet, 'A'.$row, $currencyTotal['currency']);
            $this->text($sheet, 'B'.$row, 'Subtotal');
            $this->number($sheet, 'C'.$row, $currencyTotal['count'], '#,##0');
            $this->number($sheet, 'D'.$row, $currencyTotal['total'], '#,##0.00');
            $this->emphasis($sheet, $row);
            $row++;
        }

        foreach ($data->arqueoByStatus as $statusSegment) {
            $row = $this->sectionTitle($sheet, $row + 1, 'Arqueo por método de pago — '.$statusSegment['label'], 4);
            $row = $this->tableHeader($sheet, $row, ['Moneda', 'Método de pago', 'Cobros', 'Monto']);

            foreach ($statusSegment['currencies'] as $currencyTotal) {
                foreach ($currencyTotal['methods'] as $method) {
                    if ($method['count'] === 0) {
                        continue;
                    }

                    $this->text($sheet, 'A'.$row, $currencyTotal['currency']);
                    $this->text($sheet, 'B'.$row, $method['label']);
                    $this->number($sheet, 'C'.$row, $method['count'], '#,##0');
                    $this->number($sheet, 'D'.$row, $method['total'], '#,##0.00');
                    $this->plain($sheet, $row);
                    $row++;
                }
            }
        }

        $row = $this->sectionTitle($sheet, $row + 1, 'Totales por ciudad', 4);
        $row = $this->tableHeader($sheet, $row, ['Ciudad', 'Moneda', 'Cobros', 'Monto']);

        foreach ($data->cityTotals as $cityTotal) {
            foreach ($cityTotal['currencies'] as $currencyTotal) {
                $this->text($sheet, 'A'.$row, $cityTotal['city']);
                $this->text($sheet, 'B'.$row, $currencyTotal['currency']);
                $this->number($sheet, 'C'.$row, $currencyTotal['count'], '#,##0');
                $this->number($sheet, 'D'.$row, $currencyTotal['total'], '#,##0.00');
                $this->plain($sheet, $row);
                $row++;
            }
        }

        $row++;
        $this->text($sheet, 'A'.$row, 'Huella de datos (SHA-256)');
        $sheet->getStyle('A'.$row)->getFont()->setName(self::FONT)->setSize(10)->setBold(true)
            ->setColor(new Color(self::MUTED));

        $this->text($sheet, 'B'.$row, $checksum);
        $sheet->getStyle('B'.$row)->getFont()->setName('Consolas')->setSize(9)->setColor(new Color(self::STRONG));

        $row++;
        $this->text($sheet, 'A'.$row, 'Verificación');
        $sheet->getStyle('A'.$row)->getFont()->setName(self::FONT)->setSize(10)->setBold(true)
            ->setColor(new Color(self::MUTED));

        $this->text(
            $sheet,
            'B'.$row,
            'La huella identifica el contenido exportado. El nombre del archivo adicionalmente lleva los 16 primeros '
                .'caracteres del SHA-256 del archivo completo: al recalcularlo se detecta cualquier modificación.'
        );
        $sheet->getStyle('B'.$row)->getFont()->setName(self::FONT)->setSize(9)->setColor(new Color(self::FAINT));
        $sheet->getStyle('B'.$row)->getAlignment()->setWrapText(true);

        $sheet->getPageSetup()->setFitToWidth(1)->setFitToHeight(0);
    }

    /**
     * Hoja «Arqueo»: un bloque por cobrador con una fila por método de pago y
     * moneda. El nombre del cobrador y el recuadro de firma se combinan sobre
     * todo el bloque; «Recibido» queda vacío para marcarlo a bolígrafo.
     *
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     * @param  array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}  $headers
     */
    private function writeDeliverySheet(
        Worksheet $sheet,
        CollectionReportData $data,
        array $filters,
        array $headers,
        string $reportCode,
        Carbon $generatedAt,
    ): void {
        $this->documentTitle($sheet, 'Reporte de cobranzas · Arqueo', $filters, $headers, $reportCode, $generatedAt, 5);

        foreach (['A' => 26, 'B' => 24, 'C' => 18, 'D' => 11, 'E' => 34] as $column => $width) {
            $sheet->getColumnDimension($column)->setWidth($width);
        }

        $row = $this->sectionTitle($sheet, 5, 'Entrega por cobrador', 5);
        $row = $this->tableHeader($sheet, $row, ['Cobrador', 'Método de pago', 'Monto', 'Recibido', 'Firma']);

        $blocks = $data->deliveryBlocks();

        if ($blocks->isEmpty()) {
            $sheet->setCellValueExplicit('A'.$row, 'Sin cobros para este periodo y filtros.', DataType::TYPE_STRING);
            $sheet->mergeCells('A'.$row.':E'.$row);
            $sheet->getStyle('A'.$row)->getFont()
                ->setName(self::FONT)
                ->setSize(10)
                ->setColor(new Color(self::FAINT));
            $sheet->getStyle('A'.$row)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        } else {
            $firstRow = $row;

            // Un vendedor puede tener un bloque por estado: solo se sufija el
            // estado cuando hay más de un segmento para ese cobrador.
            $blocksBySeller = $blocks->countBy('seller');

            foreach ($blocks as $block) {
                $startRow = $row;

                foreach ($block['methods'] as $method) {
                    $this->text($sheet, 'B'.$row, $method['label']);
                    $this->number($sheet, 'C'.$row, $method['total'], '#,##0.00" '.$method['currency'].'"');
                    $sheet->getRowDimension($row)->setRowHeight(26);
                    $row++;
                }

                $endRow = $row - 1;

                $sellerLabel = ($blocksBySeller[$block['seller']] ?? 1) > 1
                    ? $block['seller'].' — '.$block['status_label']
                    : $block['seller'];

                $this->text($sheet, 'A'.$startRow, $sellerLabel);

                if ($endRow > $startRow) {
                    $sheet->mergeCells('A'.$startRow.':A'.$endRow);
                    $sheet->mergeCells('E'.$startRow.':E'.$endRow);
                }

                $sheet->getStyle('A'.$startRow)->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_LEFT)
                    ->setVertical(Alignment::VERTICAL_CENTER)
                    ->setWrapText(true);
                $sheet->getStyle('E'.$startRow)->getAlignment()
                    ->setVertical(Alignment::VERTICAL_CENTER);
                $sheet->getStyle('B'.$startRow.':B'.$endRow)->getAlignment()
                    ->setVertical(Alignment::VERTICAL_CENTER);
                $sheet->getStyle('D'.$startRow.':D'.$endRow)->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $this->deliveryBlockBorders($sheet, $startRow, $endRow);
            }

            $lastRow = $row - 1;

            $sheet->getStyle('A'.$firstRow.':E'.$lastRow)->applyFromArray([
                'font' => ['name' => self::FONT, 'size' => 10, 'color' => ['rgb' => self::INK]],
            ]);

            $row++;
            $this->text($sheet, 'A'.$row, 'Marcar «Recibido» y firmar con bolígrafo al entregar el efectivo.');
            $sheet->mergeCells('A'.$row.':E'.$row);
            $sheet->getStyle('A'.$row)->getFont()->setName(self::FONT)->setSize(9)->setItalic(true)
                ->setColor(new Color(self::FAINT));
        }

        $sheet->getPageSetup()
            ->setPaperSize(PageSetup::PAPERSIZE_LETTER)
            ->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)
            ->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd(1, 6)
            ->setHorizontalCentered(true);
    }

    private function deliveryBlockBorders(Worksheet $sheet, int $startRow, int $endRow): void
    {
        $thin = ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER]];
        $hair = ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::BORDER_SOFT]];

        foreach (range($startRow, $endRow) as $currentRow) {
            // Cobrador y firma están combinados: solo bordes exteriores del bloque.
            $sheet->getStyle('A'.$currentRow)->applyFromArray(['borders' => ['left' => $thin, 'right' => $thin]]);
            $sheet->getStyle('E'.$currentRow)->applyFromArray(['borders' => ['left' => $thin, 'right' => $thin]]);

            $separator = $currentRow === $endRow
                ? ['top' => $hair, 'bottom' => $thin]
                : ['bottom' => $hair];

            $sheet->getStyle('B'.$currentRow)->applyFromArray(['borders' => array_merge(['left' => $thin], $separator)]);
            $sheet->getStyle('C'.$currentRow)->applyFromArray(['borders' => array_merge(['left' => $hair], $separator)]);
            $sheet->getStyle('D'.$currentRow)->applyFromArray(['borders' => array_merge(['left' => $hair], $separator)]);
        }

        $sheet->getStyle('A'.$startRow.':E'.$startRow)->applyFromArray(['borders' => ['top' => $thin]]);
        $sheet->getStyle('A'.$endRow.':E'.$endRow)->applyFromArray(['borders' => ['bottom' => $thin]]);
    }

    /**
     * @param  array{from: string, to: string, status: list<string>, payment_method: list<string>, seller_user_id: list<string>, city: list<string>, currency: list<string>}  $filters
     * @param  array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}  $headers
     * @return array<string, string>
     */
    private function filterFacts(array $filters, array $headers, CollectionReportData $data): array
    {
        return [
            'Periodo' => $filters['from'].' – '.$filters['to'],
            'Estado' => $headers['statusLabel'] ?? 'Todos',
            'Método(s) de pago' => $headers['paymentMethodLabels'] ?? 'Todos',
            'Vendedor(es)' => $headers['sellerNames'] ?? 'Todos',
            'Ciudad(es)' => $headers['cityNames'] ?? 'Todas',
            'Moneda(s)' => $filters['currency'] === [] ? 'Todas' : implode(', ', $filters['currency']),
            'Cobros incluidos' => number_format($data->rows->count(), 0, ',', '.'),
            'Generado por' => $headers['generatedByName'],
        ];
    }

    /**
     * @param  array{tenantName: ?string, sellerNames: ?string, statusLabel: ?string, paymentMethodLabels: ?string, cityNames: ?string, generatedByName: string}  $headers
     * @param  array{from: string, to: string}  $filters
     */
    private function documentTitle(
        Worksheet $sheet,
        string $subtitle,
        array $filters,
        array $headers,
        string $reportCode,
        Carbon $generatedAt,
        int $columns,
    ): void {
        $lastColumn = $this->column($columns - 1);

        $this->text($sheet, 'A1', (string) ($headers['tenantName'] ?? 'dHermes'));
        $sheet->mergeCells('A1:'.$lastColumn.'1');
        $sheet->getStyle('A1')->getFont()->setName(self::FONT)->setSize(14)->setBold(true)
            ->setColor(new Color(self::INK));
        $sheet->getStyle('A1')->getAlignment()->setVertical(Alignment::VERTICAL_CENTER);
        $sheet->getRowDimension(1)->setRowHeight(24);

        $this->text($sheet, 'A2', $subtitle);
        $sheet->mergeCells('A2:'.$lastColumn.'2');
        $sheet->getStyle('A2')->getFont()->setName(self::FONT)->setSize(11)->setBold(true)
            ->setColor(new Color(self::STRONG));

        $this->text(
            $sheet,
            'A3',
            'Periodo '.$filters['from'].' – '.$filters['to'].'  ·  N° reporte '.$reportCode
                .'  ·  Generado '.$generatedAt->format('d/m/Y H:i')
        );
        $sheet->mergeCells('A3:'.$lastColumn.'3');
        $sheet->getStyle('A3')->getFont()->setName(self::FONT)->setSize(9)->setColor(new Color(self::MUTED));

        $sheet->getStyle('A4:'.$lastColumn.'4')->getBorders()->getBottom()
            ->setBorderStyle(Border::BORDER_THIN)
            ->setColor(new Color(self::STRONG));
    }

    private function sectionTitle(Worksheet $sheet, int $row, string $label, int $columns): int
    {
        $this->text($sheet, 'A'.$row, $label);
        $sheet->mergeCells('A'.$row.':'.$this->column($columns - 1).$row);
        $sheet->getStyle('A'.$row)->getFont()->setName(self::FONT)->setSize(10)->setBold(true)
            ->setColor(new Color(self::INK));
        $sheet->getStyle('A'.$row.':'.$this->column($columns - 1).$row)->getBorders()->getBottom()
            ->setBorderStyle(Border::BORDER_THIN)
            ->setColor(new Color(self::STRONG));
        $sheet->getRowDimension($row)->setRowHeight(20);

        return $row + 1;
    }

    /**
     * @param  list<string>  $labels
     */
    private function tableHeader(Worksheet $sheet, int $row, array $labels): int
    {
        foreach ($labels as $index => $label) {
            $this->text($sheet, $this->column($index).$row, $label);
        }

        $range = 'A'.$row.':'.$this->column(count($labels) - 1).$row;

        $sheet->getStyle($range)->applyFromArray([
            'font' => ['name' => self::FONT, 'size' => 9, 'bold' => true, 'color' => ['rgb' => self::MUTED]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTION]],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => self::BORDER]]],
        ]);

        return $row + 1;
    }

    private function text(Worksheet $sheet, string $coordinate, ?string $value): void
    {
        // TYPE_STRING evita que valores como "=..." se guarden como fórmula.
        $sheet->setCellValueExplicit($coordinate, (string) ($value ?? ''), DataType::TYPE_STRING);
    }

    private function number(Worksheet $sheet, string $coordinate, float|int $value, string $format): void
    {
        $sheet->setCellValueExplicit($coordinate, $value, DataType::TYPE_NUMERIC);
        $sheet->getStyle($coordinate)->getNumberFormat()->setFormatCode($format);
        $sheet->getStyle($coordinate)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
    }

    private function emphasis(Worksheet $sheet, int $row): void
    {
        $sheet->getStyle('A'.$row.':D'.$row)->applyFromArray([
            'font' => ['name' => self::FONT, 'size' => 10, 'bold' => true, 'color' => ['rgb' => self::INK]],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => self::SECTION]],
        ]);
    }

    private function plain(Worksheet $sheet, int $row): void
    {
        $sheet->getStyle('A'.$row.':D'.$row)->applyFromArray([
            'font' => ['name' => self::FONT, 'size' => 10, 'color' => ['rgb' => self::STRONG]],
            'borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => self::BORDER_SOFT]]],
        ]);
    }

    private function column(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index + 1);
    }

    private function toBytes(Spreadsheet $spreadsheet): string
    {
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas(false);

        ob_start();

        try {
            $writer->save('php://output');
        } catch (\Throwable $exception) {
            ob_end_clean();

            throw new RuntimeException('No se pudo generar el XLSX del reporte de cobranzas.', 0, $exception);
        }

        $contents = ob_get_clean();

        if (! is_string($contents)) {
            throw new RuntimeException('No se pudo leer el XLSX generado del reporte de cobranzas.');
        }

        return $contents;
    }
}
