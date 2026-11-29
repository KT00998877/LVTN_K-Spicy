<!DOCTYPE html>
<html lang="vi">
<head>
    <meta charset="UTF-8">
    <title>@yield('title', 'Báo cáo')</title>
    <style>
        @page { margin: 15mm; }
        body { margin: 0; color: #241d1c; font: 9.5pt/1.45 "DejaVu Sans", sans-serif; }
        p, h1, h2 { margin: 0; }
        .report-header { padding-bottom: 12pt; border-bottom: 2px solid #861923; page-break-inside: avoid; }
        .report-brand { width: 100%; table-layout: fixed; border-collapse: collapse; }
        .report-brand td { vertical-align: top; }
        .report-brand .identity { padding-left: 6pt; }
        .report-brand .identity strong { font-size: 11pt; }
        .report-title { margin-top: 11pt; color: #861923; font-size: 20pt; line-height: 1.2; }
        .report-meta { margin-top: 4pt; }
        .report-meta strong { color: #241d1c; }
        small, .muted { color: #625550; font-size: 8.25pt; }
        .report-summary { padding: 9pt 0; margin: 13pt 0 14pt; border-bottom: 1px solid #ded5d1; page-break-inside: avoid; }
        .report-summary table { width: 100%; border-collapse: collapse; }
        .summary-card { padding: 2pt 7pt; vertical-align: top; }
        .summary-card:first-child { padding-left: 0; }
        .summary-card + .summary-card { border-left: 1px solid #ded5d1; }
        .summary-card .label { color: #625550; font-size: 8pt; }
        .summary-card .value { margin-top: 3pt; color: #861923; font-size: 12pt; font-weight: bold; }
        h2.section-title { margin: 13pt 0 5pt; font-size: 11pt; page-break-after: avoid; }
        .data-table { width: 100%; border-collapse: collapse; margin-bottom: 12pt; }
        .data-table thead { display: table-header-group; }
        .data-table tfoot { display: table-row-group; }
        .data-table tr { page-break-inside: avoid; }
        .data-table th { background: #f7f1ee; color: #861923; text-align: left; font-size: 8pt; }
        .data-table th, .data-table td {
            padding: 5pt 4pt;
            border-bottom: 1px solid #ded5d1;
            vertical-align: top;
            word-wrap: break-word;
        }
        .data-table tfoot td { font-weight: bold; border-top: 1px solid #625550; }
        .data-table .text-right { text-align: right; }
        .data-table .text-center { text-align: center; }
        .pill { color: #625550; font-size: 8.25pt; }
        .footer { margin-top: 14pt; padding-top: 6pt; border-top: 1px solid #ded5d1; page-break-inside: avoid; }
    </style>
</head>
<body>
    <header class="report-header">
        <table class="report-brand">
            <tr>
                <td style="width: 10%"><img width="48" height="48" alt="K-SPICY" src="data:image/png;base64,{{ base64_encode(file_get_contents($logoPath)) }}"></td>
                <td class="identity" style="width: 90%">
                    <strong>{{ $restaurant['name'] }}</strong>
                    <p class="muted">{{ $restaurant['address'] }}</p>
                    <p class="muted">Hotline {{ $restaurant['phone'] }}</p>
                </td>
            </tr>
        </table>
        <h1 class="report-title">@yield('title', 'Báo cáo')</h1>
        <p class="report-meta muted">{{ $period }}</p>
    </header>

    @yield('content')

    <footer class="footer muted">
        Người xuất <strong>{{ $generatedBy ?? 'Hệ thống' }}</strong>
        &nbsp; · &nbsp; Xuất lúc <strong>{{ $generatedAt }}</strong>
    </footer>
</body>
</html>
