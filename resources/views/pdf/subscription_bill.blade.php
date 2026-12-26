<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Subscription Bill - {{ $billNumber }}</title>
    <style>
        body {
            font-family: DejaVu Sans, Helvetica, Arial, sans-serif;
            color: #0f172a;
            font-size: 12px;
            margin: 0;
            padding: 28px;
        }
        .header {
            border-bottom: 2px solid #0f172a;
            padding-bottom: 14px;
            margin-bottom: 20px;
        }
        .brand {
            font-size: 22px;
            font-weight: bold;
            color: #0f172a;
        }
        .subtitle {
            color: #475569;
            font-size: 11px;
            text-transform: uppercase;
            letter-spacing: 1px;
            margin-top: 4px;
        }
        .meta-box {
            background-color: #f8fafc;
            border: 1px solid #cbd5e1;
            padding: 12px 14px;
            margin-bottom: 18px;
        }
        .meta-row {
            margin: 4px 0;
        }
        table.bill-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
            margin-bottom: 20px;
        }
        table.bill-table th,
        table.bill-table td {
            border: 1px solid #cbd5e1;
            padding: 9px 12px;
            text-align: left;
        }
        table.bill-table th {
            background-color: #f1f5f9;
            color: #334155;
            width: 38%;
            font-weight: bold;
        }
        .total-row td {
            font-size: 14px;
            font-weight: bold;
            color: #047857;
        }
        .thanks-box {
            background-color: #f0fdf4;
            border: 1px solid #86efac;
            padding: 14px 16px;
            color: #166534;
            font-size: 12.5px;
            line-height: 1.5;
        }
        .footer {
            margin-top: 28px;
            border-top: 1px solid #e2e8f0;
            padding-top: 10px;
            color: #64748b;
            font-size: 10px;
            text-align: center;
        }
    </style>
</head>
<body>
    <div class="header">
        <table style="width: 100%; border-collapse: collapse;">
            <tr>
                <td style="vertical-align: middle;">
                    <table style="border-collapse: collapse;">
                        <tr>
                            @if (! empty($brandLogoDataUri))
                                <td style="vertical-align: middle; padding-right: 12px;">
                                    <img src="{{ $brandLogoDataUri }}" alt="NubiBill Logo" style="height: 46px; width: auto; display: block;" />
                                </td>
                            @endif
                            <td style="vertical-align: middle;">
                                <div class="brand">NubiBilling ERP</div>
                                <div class="subtitle">Subscription Billing Receipt / Invoice</div>
                            </td>
                        </tr>
                    </table>
                </td>
                <td style="vertical-align: middle; text-align: right; color: #475569; font-size: 11px;">
                    <strong>{{ $billNumber }}</strong><br>
                    Status: {{ $statusLabel }}
                </td>
            </tr>
        </table>
    </div>

    <div class="meta-box">
        <table style="width: 100%; border-collapse: collapse;">
            <tr>
                <td style="vertical-align: middle;">
                    <div class="meta-row"><strong>Bill Number:</strong> {{ $billNumber }}</div>
                    <div class="meta-row"><strong>Billed To:</strong> {{ $recipientName }} ({{ $businessName }})</div>
                    <div class="meta-row"><strong>Subscription ID:</strong> {{ $subscriptionId }}</div>
                </td>
                @if (! empty($businessLogoDataUri))
                    <td style="vertical-align: middle; text-align: right; width: 100px;">
                        <img src="{{ $businessLogoDataUri }}" alt="{{ $businessName }} Logo" style="max-height: 52px; max-width: 96px; width: auto; height: auto; border: 1px solid #cbd5e1; border-radius: 6px; padding: 3px; background: #ffffff;" />
                    </td>
                @endif
            </tr>
        </table>
    </div>

    <table class="bill-table">
        <tr>
            <th>Plan Name</th>
            <td>{{ $planName }} ({{ $statusLabel }})</td>
        </tr>
        <tr>
            <th>Purchased On</th>
            <td>{{ $purchasedAtFormatted }}</td>
        </tr>
        <tr>
            <th>Valid From</th>
            <td>{{ $validFromFormatted }}</td>
        </tr>
        <tr>
            <th>Valid Until</th>
            <td><strong>{{ $validUntilFormatted }}</strong></td>
        </tr>
        <tr>
            <th>Payment Channel</th>
            <td>{{ $gatewayLabel }} ({{ $sourceLabel }})</td>
        </tr>
        <tr>
            <th>Payment Reference</th>
            <td>{{ $paymentReference }}</td>
        </tr>
        <tr class="total-row">
            <th>Total Amount Paid</th>
            <td>{{ $amountFormatted }}</td>
        </tr>
    </table>

    <div class="thanks-box">
        <strong>Thank you for choosing us!</strong><br>
        We truly appreciate your business and for choosing NubiBilling ERP. Please keep this receipt for your billing records.
    </div>

    <div class="footer">
        This is a computer-generated subscription billing receipt from NubiBilling ERP.
    </div>
</body>
</html>
