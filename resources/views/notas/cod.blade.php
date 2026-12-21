<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 10mm; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: DejaVu Sans, sans-serif; color: #111; font-size: 11px; }
        table { width: 100%; border-collapse: collapse; }
        .right { text-align: right; }
        .center { text-align: center; }
        .muted { color: #666; }
        .b { font-weight: bold; }
        .brand { font-size: 16px; font-weight: bold; color: #4f8a1f; }
        .title { font-size: 13px; font-weight: bold; margin-top: 2mm; }
        .mt4 { margin-top: 4mm; }
        .divider { border-top: 1px solid #ccc; margin: 3mm 0; }
        th, td { padding: 1.5mm 1mm; vertical-align: top; }
        thead th { border-bottom: 1px solid #111; font-size: 10px; text-align: left; }
        .items td { border-bottom: 1px solid #eee; font-size: 10px; }
        .totals td { padding: 1mm; font-size: 11px; }
        .cod-badge {
            display: inline-block; padding: 1mm 3mm; background: #fff3cd; color: #856404;
            font-weight: bold; border-radius: 2mm; font-size: 10px;
        }
    </style>
</head>
<body>
    <table>
        <tr>
            <td><span class="brand">{{ $brand }}</span></td>
            <td class="right"><span class="cod-badge">COD - LUNAS DITERIMA</span></td>
        </tr>
    </table>
    <div class="title">NOTA PESANAN #{{ $order->code }}</div>
    <div class="muted">{{ $order->created_at?->translatedFormat('d M Y, H:i') }}</div>

    <div class="divider"></div>

    <table>
        <tr>
            <td style="width:50%;">
                <div class="muted">Penerima</div>
                <div class="b">{{ $order->recipient_name ?: '-' }}</div>
                <div>{{ $order->recipient_phone ?: '-' }}</div>
                <div>{{ $order->address_snapshot }}</div>
            </td>
            <td style="width:50%;">
                <div class="muted">Pengiriman</div>
                <div>{{ $order->shipping_service_name ?: '-' }}</div>
                @if ($order->awb)
                    <div>AWB: {{ $order->awb }}</div>
                @endif
            </td>
        </tr>
    </table>

    <div class="divider"></div>

    <table class="items">
        <thead>
            <tr>
                <th>Produk</th>
                <th class="right">Qty</th>
                <th class="right">Harga</th>
                <th class="right">Subtotal</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($items as $item)
                <tr>
                    <td>{{ $item->product_name }}{{ $item->variant_label ? ' ('.$item->variant_label.')' : '' }}</td>
                    <td class="right">{{ $item->quantity }}</td>
                    <td class="right">Rp{{ number_format($item->price, 0, ',', '.') }}</td>
                    <td class="right">Rp{{ number_format($item->subtotal, 0, ',', '.') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="divider"></div>

    <table class="totals">
        <tr>
            <td>Subtotal Barang</td>
            <td class="right">Rp{{ number_format($order->items_total, 0, ',', '.') }}</td>
        </tr>
        <tr>
            <td>Ongkos Kirim</td>
            <td class="right">Rp{{ number_format($order->shipping_total, 0, ',', '.') }}</td>
        </tr>
        @if ($order->cod_service_fee > 0)
        <tr>
            <td>Biaya Layanan COD</td>
            <td class="right">Rp{{ number_format($order->cod_service_fee, 0, ',', '.') }}</td>
        </tr>
        @endif
        <tr>
            <td class="b" style="font-size:12px;">Total Dibayar (COD)</td>
            <td class="right b" style="font-size:12px;">Rp{{ number_format($order->grand_total, 0, ',', '.') }}</td>
        </tr>
    </table>

    <div class="mt4 center muted" style="font-size:10px;">
        Terima kasih sudah berbelanja di {{ $brand }}.<br>
        Nota ini dibuat otomatis sebagai bukti pembayaran COD.
    </div>
</body>
</html>
