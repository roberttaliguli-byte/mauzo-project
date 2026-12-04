<!DOCTYPE html>
<html lang="sw">
<head>
    <meta charset="UTF-8">
    <title>Risiti {{ $risiti_number }}</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: Arial, sans-serif;
            font-size: 10px;
            line-height: 1.3;
            color: #000000;
            background: #ffffff;
            padding: 15px;
        }
        .header {
            text-align: center;
            margin-bottom: 15px;
            border-bottom: 1px solid #000;
            padding-bottom: 8px;
        }
        .company-name { font-size: 16px; font-weight: bold; margin-bottom: 3px; }
        .report-title { font-size: 14px; font-weight: bold; margin-bottom: 3px; }
        .report-subtitle { font-size: 12px; margin-bottom: 3px; color: #333; }
        .report-period { font-size: 10px; margin-bottom: 3px; }
        .report-date { font-size: 9px; margin-bottom: 10px; }
        .summary-table {
            width: 100%;
            border-collapse: collapse;
            margin: 15px 0;
            font-size: 10px;
            table-layout: fixed;
            border: 1px solid #000;
        }
        .summary-table td, .summary-table th {
            border: 1px solid #000;
            padding: 8px 5px;
            text-align: center;
            vertical-align: middle;
        }
        .summary-table th { background: #f0f0f0; font-weight: bold; }
        .summary-table td { background: #ffffff; }
        .data-table {
            width: 100%;
            border-collapse: collapse;
            margin: 10px 0;
            font-size: 9px;
            table-layout: fixed;
        }
        .data-table th {
            background: #f0f0f0;
            font-weight: bold;
            padding: 5px 3px;
            border: 1px solid #000;
            text-align: left;
        }
        .data-table td {
            padding: 5px 3px;
            border: 1px solid #000;
            word-wrap: break-word;
            vertical-align: top;
        }
        .data-table tbody tr:nth-child(even) { background-color: #f9f9f9; }
        .grand-total {
            margin-top: 15px;
            padding: 10px;
            border: 2px solid #000;
            background: #f0f0f0;
            font-weight: bold;
            text-align: center;
            font-size: 13px;
            page-break-inside: avoid;
        }
        .footer {
            margin-top: 20px;
            padding-top: 5px;
            border-top: 1px solid #000;
            text-align: center;
            font-size: 8px;
        }
        .text-right { text-align: right; }
        .text-center { text-align: center; }
        .text-left { text-align: left; }
        .section-title {
            font-size: 12px;
            font-weight: bold;
            margin: 20px 0 5px 0;
            text-align: left;
            border-bottom: 1px solid #000;
            padding-bottom: 2px;
        }
        .no-data { text-align: center; padding: 15px; color: #666; font-style: italic; }
        .product-name { font-weight: bold; }
        .product-sub { color: #047857; font-weight: bold; font-size: 9px; margin-top: 2px; }
        .sign-table { width: 100%; border-collapse: collapse; margin-top: 25px; }
        .sign-table td { width: 50%; border: none; padding: 3px; }
        .sign-line { border-bottom: 1px solid #000; height: 45px; margin-bottom: 3px; }
        .sign-label { font-size: 8px; }
        table, tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <!-- Header (same format as the other reports) -->
    <div class="header">
        <div class="company-name">{{ $company->name ?? 'DUKA' }}</div>
        <div class="report-title">Risiti ya Manunuzi</div>
        <div class="report-subtitle">Uthibitisho wa manunuzi ya bidhaa na kuongezwa kwenye stock</div>
        <div class="report-period">Risiti Na: {{ $risiti_number }} &nbsp;|&nbsp; Tarehe: {{ optional($date)->format('d/m/Y H:i') }}</div>
        <div class="report-date">Tarehe ya kutengeneza: {{ $generatedAt ?? now()->format('d/m/Y H:i') }}</div>
    </div>

    <!-- Company contacts -->
    <table class="summary-table page-break-avoid">
        <tr>
            <th>Anwani</th>
            <th>Simu</th>
        </tr>
        <tr>
            <td>{{ $company->address ?? 'Anwani haijasajiliwa' }}</td>
            <td>{{ $company->phone ?? '-' }}</td>
        </tr>
    </table>

    <!-- Transaction details -->
    <table class="summary-table page-break-avoid">
        <tr>
            <th>Msaplaya</th>
            <th>Simu ya Msaplaya</th>
            <th>Tarehe</th>
            <th>Mhudumu</th>
        </tr>
        <tr>
            <td>{{ $supplier ?? '--' }}</td>
            <td>{{ $simu ?? '--' }}</td>
            <td>{{ optional($date)->format('d/m/Y H:i') }}</td>
            <td>{{ $creator->name ?? 'System' }}</td>
        </tr>
    </table>

    <!-- Products -->
    <div class="section-title">Maelezo ya Bidhaa</div>
    <table class="data-table">
        <thead>
            <tr>
                <th style="width:5%;">#</th>
                <th style="width:50%;">Maelezo ya Bidhaa</th>
                <th class="text-center" style="width:12%;">Idadi</th>
                <th class="text-right" style="width:16%;">Bei ya Kununua</th>
                <th class="text-right" style="width:17%;">Jumla</th>
            </tr>
        </thead>
        <tbody>
            @forelse($displayItems as $index => $line)
            <tr>
                <td class="text-center">{{ $index + 1 }}</td>
                <td>
                    <span class="product-name">{{ $line['jina'] }}</span><br>
                    <span class="product-sub">{{ $line['aina'] }} - {{ $line['kipimo'] }}</span>
                </td>
                <td class="text-center">{{ number_format($line['idadi'], 2) }}</td>
                <td class="text-right">{{ number_format($line['bei_nunua'], 2) }}</td>
                <td class="text-right"><strong>{{ number_format($line['jumla'], 2) }}</strong></td>
            </tr>
            @empty
            <tr><td colspan="5" class="no-data">Hakuna bidhaa kwenye risiti hii.</td></tr>
            @endforelse
        </tbody>
    </table>

    <!-- Notes -->
    <table class="summary-table page-break-avoid">
        <tr><th>Maelezo ya Ziada</th></tr>
        <tr><td class="text-left">{{ $manunuzi->mengineyo ?? 'Hakuna maelezo ya ziada kwa manunuzi haya.' }}</td></tr>
        <tr><td class="text-left">Risiti hii ni uthibitisho wa manunuzi ya bidhaa na kuongezwa kwenye stock. Hakuna marejesho baada ya bidhaa kuingizwa kwenye mfumo.</td></tr>
    </table>

    <!-- Totals -->
    <table class="summary-table page-break-avoid">
        <tr>
            <th>Jumla Ndogo</th>
            <th>Kodi (VAT 0%)</th>
            <th>Jumla Kuu</th>
        </tr>
        <tr>
            <td>{{ number_format($total, 2) }} TZS</td>
            <td>0.00 TZS</td>
            <td>{{ number_format($total, 2) }} TZS</td>
        </tr>
    </table>

    <div class="grand-total">JUMLA KUU: TZS {{ number_format($total, 2) }}</div>

    <!-- Signatures -->
    <table class="sign-table page-break-avoid">
        <tr>
            <td>
                <div class="sign-line"></div>
                <div class="sign-label">Sahihi ya Msaplaya / Mtoaji</div>
            </td>
            <td class="text-right">
                <div class="sign-line"></div>
                <div class="sign-label">Sahihi ya Mpokeaji</div>
            </td>
        </tr>
    </table>

    <div class="footer">
        Asante kwa kufanya biashara nasi!<br>
        Risiti iliyotengenezwa na mfumo wa <strong>{{ $company->name ?? 'Duka' }}</strong> - {{ $generatedAt ?? now()->format('d/m/Y H:i') }}
    </div>
</body>
</html>
