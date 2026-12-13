<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>{{ $invoice->status === 'paid' ? 'Kwitansi' : 'Invoice' }} {{ $invoice->invoice_number }} — NetManager</title>
    <style>
        * { box-sizing: border-box; }
        body { font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif; color: #0f172a; background: #f1f5f9; margin: 0; padding: 24px; }
        .toolbar { max-width: 794px; margin: 0 auto 16px; display: flex; justify-content: space-between; align-items: center; gap: 12px; }
        .btn { display: inline-flex; align-items: center; gap: 8px; padding: 10px 18px; border-radius: 8px; font-size: 13px; font-weight: 700; text-decoration: none; cursor: pointer; border: none; }
        .btn-primary { background: #0f172a; color: #fff; }
        .btn-secondary { background: #e2e8f0; color: #1e293b; }
        .sheet { max-width: 794px; margin: 0 auto; background: #fff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 40px; box-shadow: 0 4px 20px rgba(15, 23, 42, .06); }
        .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #0f172a; padding-bottom: 20px; margin-bottom: 24px; gap: 16px; }
        .brand h1 { margin: 0; font-size: 22px; letter-spacing: -.02em; }
        .brand p { margin: 4px 0 0; font-size: 12px; color: #475569; }
        .doc-meta { text-align: right; }
        .badge { display: inline-block; padding: 5px 12px; border-radius: 999px; font-size: 11px; font-weight: 800; letter-spacing: .08em; text-transform: uppercase; }
        .badge-paid { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .badge-unpaid { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }
        .inv-no { margin: 8px 0 2px; font-family: ui-monospace, SFMono-Regular, monospace; font-size: 16px; font-weight: 800; }
        .grid { display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 24px; font-size: 13px; }
        .box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 16px; }
        .box h3 { margin: 0 0 8px; font-size: 11px; text-transform: uppercase; letter-spacing: .08em; color: #64748b; }
        .box p { margin: 3px 0; line-height: 1.5; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 24px; font-size: 13px; }
        th { background: #0f172a; color: #fff; text-align: left; padding: 10px 14px; font-size: 11px; text-transform: uppercase; letter-spacing: .06em; }
        th.right, td.right { text-align: right; }
        td { padding: 12px 14px; border-bottom: 1px solid #e2e8f0; }
        .total-row td { font-size: 15px; font-weight: 800; background: #f8fafc; border-top: 2px solid #0f172a; border-bottom: 2px solid #0f172a; }
        .footer { display: flex; justify-content: space-between; align-items: flex-end; margin-top: 32px; padding-top: 16px; border-top: 1px dashed #cbd5e1; font-size: 11px; color: #64748b; gap: 16px; }
        @media print {
            body { background: #fff; padding: 0; }
            .toolbar { display: none !important; }
            .sheet { box-shadow: none; border: none; border-radius: 0; padding: 0; max-width: 100%; }
        }
    </style>
</head>
<body>
    @php
        $customer = $invoice->subscription?->customer;
        $package = $invoice->subscription?->package;
        $customerName = $customer?->user?->name ?? $customer?->lead?->name ?? 'Pelanggan';
        $packagePrice = $package ? (float) $package->price : 0;
        $totalAmount = (float) $invoice->amount;
        $installFee = ($packagePrice > 0 && $totalAmount > $packagePrice) ? ($totalAmount - $packagePrice) : 0;
    @endphp

    <div class="toolbar">
        <a href="{{ $backUrl }}" class="btn btn-secondary">&larr; Kembali</a>
        <button type="button" class="btn btn-primary" onclick="window.print()">Cetak / Simpan PDF</button>
    </div>

    <div class="sheet">
        <div class="header">
            <div class="brand">
                <h1>PT. Mandiri Global Data</h1>
                <p>NetManager ISP Billing &amp; Operations</p>
                <p>{{ config('app.url') }}</p>
            </div>
            <div class="doc-meta">
                <span class="badge {{ $invoice->status === 'paid' ? 'badge-paid' : 'badge-unpaid' }}">
                    {{ $invoice->status === 'paid' ? 'KWITANSI • LUNAS' : 'INVOICE • BELUM BAYAR' }}
                </span>
                <div class="inv-no">{{ $invoice->invoice_number }}</div>
                <div style="font-size:12px;color:#475569;">
                    Terbit: {{ $invoice->created_at?->format('d M Y') ?? '-' }}
                    &bull;
                    Jatuh Tempo: {{ $invoice->due_date?->format('d M Y') ?? '-' }}
                </div>
            </div>
        </div>

        <div class="grid">
            <div class="box">
                <h3>Ditagihkan Kepada</h3>
                <p><strong>{{ $customerName }}</strong></p>
                <p>ID Pelanggan: <strong>{{ $customer?->customer_code ?? '-' }}</strong></p>
                <p>{{ $customer?->address_installation ?? '-' }}</p>
                <p>Telp/WA: {{ $customer?->phone_number ?? '-' }}</p>
            </div>
            <div class="box">
                <h3>Detail Layanan &amp; Pembayaran</h3>
                <p>Paket: <strong>{{ $package?->name ?? '-' }}</strong> ({{ $package?->speed_mbps ?? '-' }} Mbps)</p>
                <p>Akun PPPoE: <code>{{ $invoice->subscription?->pppoe_username ?? '-' }}</code></p>
                @if($invoice->status === 'paid')
                    <p>Tanggal Lunas: <strong>{{ $invoice->paid_at?->format('d M Y H:i') ?? '-' }} WITA</strong></p>
                    <p>Metode Bayar: <strong>{{ strtoupper((string) ($invoice->payment_method ?? 'DOKU')) }}</strong></p>
                @else
                    <p>Status: <strong>Menunggu Pembayaran</strong></p>
                @endif
            </div>
        </div>

        <table>
            <thead>
                <tr>
                    <th>Rincian Item</th>
                    <th class="right">Nominal (IDR)</th>
                </tr>
            </thead>
            <tbody>
                @if($packagePrice > 0 && $installFee > 0)
                    <tr>
                        <td>Langganan Internet — {{ $package->name }} ({{ $package->speed_mbps }} Mbps)</td>
                        <td class="right">Rp {{ number_format($packagePrice, 0, ',', '.') }}</td>
                    </tr>
                    <tr>
                        <td>Biaya Instalasi / Pasang Baru</td>
                        <td class="right">Rp {{ number_format($installFee, 0, ',', '.') }}</td>
                    </tr>
                @else
                    <tr>
                        <td>Langganan Internet — {{ $package?->name ?? 'Layanan Internet' }}</td>
                        <td class="right">Rp {{ number_format($totalAmount, 0, ',', '.') }}</td>
                    </tr>
                @endif
                <tr class="total-row">
                    <td>TOTAL {{ $invoice->status === 'paid' ? 'DIBAYAR' : 'TAGIHAN' }}</td>
                    <td class="right">Rp {{ number_format($totalAmount, 0, ',', '.') }}</td>
                </tr>
            </tbody>
        </table>

        <div class="footer">
            <div>
                Dokumen ini diterbitkan secara elektronik oleh sistem <strong>NetManager</strong> dan sah tanpa tanda tangan basah.<br>
                Dicetak pada {{ now()->format('d M Y H:i') }} WITA.
            </div>
            <div style="text-align:right;">
                <strong>PT. Mandiri Global Data</strong><br>
                Billing &amp; Finance Department
            </div>
        </div>
    </div>
</body>
</html>
