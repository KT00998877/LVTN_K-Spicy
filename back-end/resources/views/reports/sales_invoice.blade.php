@extends('reports.layout')

@section('title', 'Hóa đơn bán hàng')

@section('content')
    <table class="report-brand" style="margin: 14pt 0">
        @foreach(array_chunk($details, 2, true) as $pair)
            <tr>
                @foreach($pair as $label => $value)
                    <td style="width: 50%; padding: 3pt 6pt 3pt 0">
                        <span class="muted">{{ $label }}</span><br><strong>{{ $value }}</strong>
                    </td>
                @endforeach
            </tr>
        @endforeach
    </table>

    <table class="data-table" style="table-layout: fixed">
        <thead>
            <tr>
                <th style="width: 49%">Món ăn</th>
                <th class="text-right" style="width: 8%">SL</th>
                <th class="text-right" style="width: 19%">Đơn giá</th>
                <th class="text-right" style="width: 24%">Thành tiền</th>
            </tr>
        </thead>
        <tbody>
            @forelse($items as $item)
                <tr>
                    <td>
                        <strong>{{ $item['description'][0] }}</strong>
                        @foreach(array_slice($item['description'], 1) as $option)
                            <small style="display: block">{{ $option }}</small>
                        @endforeach
                    </td>
                    <td class="text-right">{{ $item['quantity'] }}</td>
                    <td class="text-right">{{ $money($item['unit_price']) }}</td>
                    <td class="text-right"><strong>{{ $money($item['subtotal']) }}</strong></td>
                </tr>
            @empty
                <tr><td colspan="4">Hóa đơn chưa có món.</td></tr>
            @endforelse
        </tbody>
    </table>

    <table class="data-table" style="width: 48%; margin-left: 52%; page-break-inside: avoid">
        @foreach($totals as $label => $amount)
            <tr @if($label === 'Tổng cộng') style="color: #861923; font-weight: bold; font-size: 12pt" @endif>
                <td>{{ $label }}</td>
                <td class="text-right">{{ $money($amount) }}</td>
            </tr>
        @endforeach
    </table>
    <p class="muted">Cảm ơn quý khách. Hẹn gặp lại!</p>
@endsection
