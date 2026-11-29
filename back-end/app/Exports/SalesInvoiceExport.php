<?php

namespace App\Exports;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class SalesInvoiceExport extends BaseSpreadsheetExport
{
    protected function sheetName(): string { return 'Hóa đơn bán hàng'; }
    protected function reportTitle(): string { return 'Hóa đơn bán hàng'; }
    protected function documentTitle(): string { return 'HÓA ĐƠN BÁN HÀNG'; }
    protected function columnHeadings(): array { return ['Món ăn', 'SL', 'Đơn giá (₫)', 'Thành tiền (₫)']; }
    protected function mapRow(array $row): array { return $row; }

    protected function formatColumns(): array
    {
        return [
            'C' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
            'D' => NumberFormat::FORMAT_NUMBER_COMMA_SEPARATED1,
        ];
    }

    protected function rows(): array
    {
        $rows = [];
        foreach ($this->items() as $item) {
            $rows[] = [implode("\n", $item['description']), $item['quantity'], $item['unit_price'], $item['subtotal']];
        }
        if (!$rows) {
            $rows[] = ['Hóa đơn chưa có món'];
        }
        $rows[] = [];
        $rows[] = ['[TỔNG TIỀN]'];
        foreach ($this->totals() as $label => $amount) {
            $rows[] = [$label, null, null, $amount];
        }
        $rows[] = [];
        $rows[] = ['[THÔNG TIN ĐƠN HÀNG]'];
        foreach ($this->details() as $label => $value) {
            $rows[] = [$label, $value];
        }
        return $rows;
    }

    public function downloadPdf(string $filename)
    {
        return Pdf::loadView('reports.sales_invoice', [
            'details' => $this->details(),
            'items' => $this->items(),
            'totals' => $this->totals(),
            'money' => $this->money(...),
        ] + $this->metadata)->setPaper('a4')->download($filename);
    }

    private function details(): array
    {
        $invoice = $this->payload;
        return array_filter([
            'Mã đơn hàng' => $invoice['order_code'],
            'Khách hàng' => $invoice['customer_name'] ?: 'Khách lẻ',
            'Ngày lập' => $invoice['issued_at'] ? Carbon::parse($invoice['issued_at'])->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y') : null,
            'Hình thức' => match ($invoice['order_type']) {
                'DINE_IN' => 'Tại bàn', 'TAKEAWAY' => 'Mang đi', 'ONLINE' => 'Trực tuyến', default => null,
            },
            'Bàn' => $invoice['table_code'],
            'Nhân viên phục vụ' => $invoice['waiter_name'],
        ]);
    }

    private function items(): array
    {
        $items = [];
        foreach ($this->payload['items'] as $item) {
            if ($item['status'] === 'CANCELLED') {
                continue;
            }
            $description = [$item['menu_item_name']];
            foreach ($item['toppings'] as $topping) {
                $price = $topping['subtotal'] > 0 ? ' · '.$this->money($topping['subtotal']) : '';
                $description[] = '+ '.($topping['name'] ?: 'Topping').' × '.$topping['quantity'].$price;
            }
            if ($item['spicy_level'] !== null) {
                $description[] = 'Độ cay '.$item['spicy_level'];
            }
            if ($item['note']) {
                $description[] = $item['note'];
            }
            $items[] = $item + ['description' => $description];
        }
        return $items;
    }

    private function totals(): array
    {
        $invoice = $this->payload;
        return ['Tiền món' => $invoice['subtotal']] + array_filter([
            'Giảm giá' => -$invoice['discount'],
            'Phí giao hàng' => $invoice['shipping_fee'],
            'Thuế' => $invoice['tax'],
        ]) + ['Tổng cộng' => $invoice['total'], 'Đã thanh toán' => $invoice['paid']];
    }

    private function money(float $value): string
    {
        return number_format($value, floor($value) === $value ? 0 : 2, ',', '.').' ₫';
    }
}
