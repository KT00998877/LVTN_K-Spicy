<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\{Drawing, PageSetup};
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Base class cho Excel export dùng PhpSpreadsheet trực tiếp.
 * Tương thích Laravel 13 (không cần maatwebsite/excel).
 */
abstract class BaseSpreadsheetExport
{
    public function __construct(
        protected array $payload,
        protected array $metadata,
    ) {}

    abstract protected function sheetName(): string;
    abstract protected function reportTitle(): string;
    abstract protected function rows(): array;
    abstract protected function columnHeadings(): array;
    abstract protected function mapRow(array $row): array;
    protected function formatColumns(): array { return []; }

    protected function documentTitle(): string
    {
        return 'BÁO CÁO '.mb_strtoupper($this->reportTitle());
    }

    public function downloadResponse(string $filename): StreamedResponse
    {
        $content = $this->download();

        return response()->streamDownload(static function () use ($content): void {
            echo $content;
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'no-cache, private',
        ]);
    }

    /** Build Spreadsheet and return as binary string. */
    public function download(): string
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(11)->getColor()->setRGB('241D1C');
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle($this->sheetName());
        $sheet->setShowGridlines(false);

        $cols = $this->columnHeadings();
        $lastCol = $this->colLetter(count($cols));
        $restaurant = $this->metadata['restaurant'];
        $headerLines = [
            1 => $restaurant['name'],
            2 => $this->documentTitle(),
            3 => $restaurant['address'].' · Hotline '.$restaurant['phone'],
            4 => $this->metadata['period'],
            5 => 'Người xuất  ·  '.$this->metadata['generatedBy'].'    |    '.$this->metadata['generatedAt'],
        ];
        foreach ($headerLines as $row => $line) {
            $sheet->mergeCells("B{$row}:{$lastCol}{$row}");
            $sheet->setCellValueExplicit('B'.$row, $line, DataType::TYPE_STRING);
            $sheet->getRowDimension($row)->setRowHeight(20);
        }
        $sheet->getStyle("A1:{$lastCol}5")->getAlignment()->setVertical('center')->setWrapText(true);
        $sheet->getStyle('B1')->getFont()->setSize(11)->setBold(true);
        $sheet->getStyle('B2')->getFont()->setSize(16)->setBold(true)->getColor()->setRGB('861923');
        $sheet->getStyle('B3:B5')->getFont()->setSize(10)->getColor()->setRGB('625550');
        $sheet->getStyle("A5:{$lastCol}5")->getBorders()->getBottom()->setBorderStyle(Border::BORDER_MEDIUM)->getColor()->setRGB('861923');
        $sheet->getRowDimension(2)->setRowHeight(28);
        $sheet->getRowDimension(3)->setRowHeight(29);

        $logo = new Drawing();
        $logo->setName('Logo K-SPICY')->setPath($this->metadata['logoPath'])->setCoordinates('A1')
            ->setHeight(48)->setOffsetX(6)->setOffsetY(8)->setWorksheet($sheet);

        $headingRow = 7;
        foreach ($cols as $i => $label) {
            $col = $this->colLetter($i + 1);
            $sheet->setCellValue($col.$headingRow, $label);
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }
        $sheet->getRowDimension($headingRow)->setRowHeight(24);
        $sheet->getStyle("A{$headingRow}:{$lastCol}{$headingRow}")->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => '861923']],
            'fill' => ['fillType' => 'solid', 'color' => ['rgb' => 'F7F1EE']],
            'alignment' => ['vertical' => 'center', 'wrapText' => true],
        ]);

        $rowNum = $headingRow + 1;
        foreach ($this->rows() as $row) {
            $mapped = $this->mapRow($row);
            $range = 'A'.$rowNum.':'.$lastCol.$rowNum;
            $first = $mapped[0] ?? null;
            if (is_string($first) && str_starts_with($first, '[') && str_ends_with($first, ']')
                && !array_filter(array_slice($mapped, 1), fn ($value) => $value !== null && $value !== '')) {
                $sheet->mergeCells($range);
                $sheet->setCellValueExplicit('A'.$rowNum, substr($first, 1, -1), DataType::TYPE_STRING);
                $sheet->getStyle($range)->getFont()->setBold(true)->getColor()->setRGB('861923');
                $sheet->getRowDimension($rowNum)->setRowHeight(22);
            } elseif ($mapped) {
                foreach ($mapped as $i => $value) {
                    $cell = $this->colLetter($i + 1).$rowNum;
                    if (is_string($value)) {
                        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                    } else {
                        $sheet->setCellValue($cell, $value);
                    }
                }
                $sheet->getStyle($range)->applyFromArray([
                    'borders' => ['bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => 'DED5D1']]],
                    'alignment' => ['vertical' => 'center', 'wrapText' => true],
                ]);
            }
            $rowNum++;
        }

        if ($rowNum > $headingRow + 1) {
            foreach ($this->formatColumns() as $col => $format) {
                $sheet->getStyle($col.($headingRow + 1).':'.$col.($rowNum - 1))->getNumberFormat()->setFormatCode($format);
            }
        }
        $sheet->calculateColumnWidths();
        foreach ($sheet->getColumnDimensions() as $dimension) {
            $dimension->setWidth(max(17, min(36, $dimension->getWidth())))->setAutoSize(false);
        }
        $sheet->freezePane('A'.($headingRow + 1));
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)
            ->setOrientation(count($cols) >= 7 ? PageSetup::ORIENTATION_LANDSCAPE : PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)->setFitToHeight(0)
            ->setRowsToRepeatAtTopByStartAndEnd($headingRow, $headingRow)
            ->setPrintArea('A1:'.$lastCol.($rowNum - 1));

        ob_start();
        try {
            (new Xlsx($spreadsheet))->save('php://output');
            return ob_get_contents();
        } finally {
            ob_end_clean();
            $spreadsheet->disconnectWorksheets();
        }
    }

    protected function colLetter(int $n): string
    {
        $letters = '';
        while ($n > 0) {
            $n--;
            $letters = chr(65 + ($n % 26)) . $letters;
            $n = intdiv($n, 26);
        }
        return $letters;
    }
}
