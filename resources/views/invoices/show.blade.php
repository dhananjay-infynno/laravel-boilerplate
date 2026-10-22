{{--
    The invoice. One template for both clients:
      - web opens it in a tab and the browser's print dialog saves the PDF;
      - mobile renders it to a PDF on the device with expo-print.
    Self-contained on purpose: no external CSS, fonts, images or scripts, so it
    renders identically offline, inside a WebView, and in a print dialog.
    System fonts carry Devanagari and Gujarati on every phone and desktop.
    No tax lines: the business is not GST-registered.
--}}
<!DOCTYPE html>
<html lang="{{ $lang }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $title }}</title>
    <style>
        @page { size: A4; margin: 14mm; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; }
        body {
            font-family: system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", "Noto Sans Devanagari", "Noto Sans Gujarati", "Nirmala UI", Arial, sans-serif;
            color: #0f172a;
            background: #f1f5f9;
            font-size: 14px;
            line-height: 1.5;
            -webkit-print-color-adjust: exact;
            print-color-adjust: exact;
        }
        .toolbar {
            position: sticky; top: 0; z-index: 10;
            display: flex; align-items: center; justify-content: space-between; gap: 12px;
            padding: 10px 16px; background: #0f172a; color: #e2e8f0; font-size: 13px;
        }
        .toolbar button {
            border: 0; border-radius: 8px; padding: 9px 16px; cursor: pointer;
            background: #4f46e5; color: #fff; font: inherit; font-weight: 600;
        }
        .sheet {
            max-width: 800px; margin: 24px auto; padding: 40px;
            background: #fff; border-radius: 12px; box-shadow: 0 1px 3px rgba(15, 23, 42, .12);
        }
        .head { display: flex; justify-content: space-between; gap: 24px; align-items: flex-start; }
        .brand { font-size: 22px; font-weight: 800; letter-spacing: -.01em; }
        .muted { color: #64748b; }
        .small { font-size: 12px; }
        .title { text-align: right; }
        .title h1 { margin: 0; font-size: 26px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; color: #4f46e5; }
        .meta { margin-top: 8px; font-size: 13px; }
        .meta td { padding: 2px 0 2px 16px; text-align: right; }
        .meta td:first-child { color: #64748b; padding-left: 0; }
        .pill {
            display: inline-block; margin-top: 10px; padding: 3px 12px; border-radius: 999px;
            background: #dcfce7; color: #166534; font-weight: 700; font-size: 12px; letter-spacing: .04em;
        }
        .parties { display: flex; gap: 24px; margin-top: 32px; }
        .party { flex: 1; padding: 16px; border: 1px solid #e2e8f0; border-radius: 10px; }
        .label { font-size: 11px; font-weight: 700; letter-spacing: .08em; text-transform: uppercase; color: #64748b; margin-bottom: 6px; }
        .party .name { font-weight: 700; font-size: 15px; }
        .pre { white-space: pre-line; }
        table.items { width: 100%; border-collapse: collapse; margin-top: 32px; }
        table.items th {
            text-align: left; font-size: 11px; letter-spacing: .08em; text-transform: uppercase;
            color: #64748b; border-bottom: 2px solid #e2e8f0; padding: 10px 0;
        }
        table.items td { padding: 14px 0; border-bottom: 1px solid #e2e8f0; vertical-align: top; }
        .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .totals { margin-top: 16px; margin-left: auto; width: 300px; }
        .totals td { padding: 6px 0; }
        .totals tr.grand td { border-top: 2px solid #0f172a; padding-top: 10px; font-size: 17px; font-weight: 800; }
        .payment { margin-top: 32px; padding: 16px; background: #f8fafc; border-radius: 10px; }
        .payment td { padding: 2px 16px 2px 0; }
        .foot { margin-top: 40px; text-align: center; font-size: 12px; color: #64748b; }
        @media (max-width: 640px) {
            .sheet { margin: 0; border-radius: 0; padding: 20px; }
            .head, .parties { flex-direction: column; }
            .title { text-align: left; }
            .meta td { text-align: left; }
            .totals { width: 100%; }
        }
        @media print {
            body { background: #fff; }
            .toolbar { display: none !important; }
            .sheet { max-width: none; margin: 0; padding: 0; box-shadow: none; border-radius: 0; }
        }
    </style>
</head>
<body>
@if ($interactive)
    <div class="toolbar">
        <span>{{ __('invoice.toolbar_hint') }}</span>
        <button type="button" onclick="window.print()">{{ __('invoice.download_pdf') }}</button>
    </div>
@endif

<main class="sheet">
    <div class="head">
        <div>
            <div class="brand">{{ $company['name'] ?? $appName }}</div>
            @isset($company['address'])<div class="muted pre small">{{ $company['address'] }}</div>@endisset
            @isset($company['email'])<div class="muted small">{{ $company['email'] }}</div>@endisset
            @isset($company['phone'])<div class="muted small">{{ $company['phone'] }}</div>@endisset
            @isset($company['website'])<div class="muted small">{{ $company['website'] }}</div>@endisset
        </div>
        <div class="title">
            <h1>{{ __('invoice.title') }}</h1>
            <table class="meta" role="presentation">
                <tr><td>{{ __('invoice.number') }}</td><td><strong>{{ $number }}</strong></td></tr>
                @if ($issuedOn)<tr><td>{{ __('invoice.issued_on') }}</td><td>{{ $issuedOn }}</td></tr>@endif
                @if ($paidOn)<tr><td>{{ __('invoice.paid_on') }}</td><td>{{ $paidOn }}</td></tr>@endif
            </table>
            @if ($isPaid)<span class="pill">{{ __('invoice.status_paid') }}</span>@endif
        </div>
    </div>

    <div class="parties">
        <div class="party">
            <div class="label">{{ __('invoice.billed_by') }}</div>
            <div class="name">{{ $company['name'] ?? $appName }}</div>
            @isset($company['email'])<div class="muted small">{{ $company['email'] }}</div>@endisset
        </div>
        <div class="party">
            <div class="label">{{ __('invoice.billed_to') }}</div>
            @isset($customer['name'])<div class="name">{{ $customer['name'] }}</div>@endisset
            @isset($customer['address'])<div class="pre small">{{ $customer['address'] }}</div>@endisset
            @isset($customer['cityLine'])<div class="small">{{ $customer['cityLine'] }}</div>@endisset
            @isset($customer['email'])<div class="muted small">{{ $customer['email'] }}</div>@endisset
            @isset($customer['phone'])<div class="muted small">{{ $customer['phone'] }}</div>@endisset
        </div>
    </div>

    <table class="items">
        <thead>
            <tr>
                <th>{{ __('invoice.description') }}</th>
                <th class="num">{{ __('invoice.amount') }}</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    <div><strong>{{ $item }}</strong></div>
                    @if ($cycle)<div class="muted small">{{ $cycle }}</div>@endif
                </td>
                <td class="num">{{ $subtotal }}</td>
            </tr>
        </tbody>
    </table>

    <table class="totals" role="presentation">
        <tr><td class="muted">{{ __('invoice.subtotal') }}</td><td class="num">{{ $subtotal }}</td></tr>
        <tr class="grand"><td>{{ __('invoice.total') }}</td><td class="num">{{ $total }}</td></tr>
    </table>

    @if ($method || $reference)
        <div class="payment">
            <div class="label">{{ __('invoice.payment') }}</div>
            <table role="presentation" class="small">
                @if ($method)<tr><td class="muted">{{ __('invoice.payment_method') }}</td><td>{{ $method }}</td></tr>@endif
                @if ($reference)<tr><td class="muted">{{ __('invoice.payment_reference') }}</td><td>{{ $reference }}</td></tr>@endif
                @if ($paidOn)<tr><td class="muted">{{ __('invoice.paid_on') }}</td><td>{{ $paidOn }}</td></tr>@endif
            </table>
        </div>
    @endif

    <div class="foot">
        <div>{{ __('invoice.thanks', ['app' => $appName]) }}</div>
        <div>{{ __('invoice.footer') }}</div>
    </div>
</main>

@if ($interactive)
    <script>
        // `#print` is added by the web app's Download button. A fragment never
        // reaches the server, so it does not disturb the URL's signature.
        if (window.location.hash === '#print') {
            window.addEventListener('load', function () {
                setTimeout(function () { window.print(); }, 250);
            });
        }
    </script>
@endif
</body>
</html>
