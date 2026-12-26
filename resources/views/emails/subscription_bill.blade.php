<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NubiBilling Subscription Bill</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing: antialiased;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f1f5f9; padding: 32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width: 580px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); border: 1px solid #e2e8f0;">
                    <tr>
                        <td style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); padding: 28px 32px; text-align: center;">
                            @if (! empty($brandLogoDataUri))
                                <div style="margin: 0 auto 10px auto;">
                                    <img src="{{ $brandLogoDataUri }}" alt="NubiBill Logo" style="height: 44px; width: auto; background: #ffffff; border-radius: 8px; padding: 4px 10px;" />
                                </div>
                            @endif
                            <h1 style="margin: 0; color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: 0.5px;">
                                NubiBilling<span style="color: #38bdf8;">.</span>
                            </h1>
                            <p style="margin: 6px 0 0 0; color: #94a3b8; font-size: 13px; text-transform: uppercase; letter-spacing: 1px;">
                                Subscription Billing Receipt
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding: 32px 32px 24px 32px;">
                            <h2 style="margin: 0 0 10px 0; color: #0f172a; font-size: 20px; font-weight: 600;">
                                Thank you for choosing NubiBilling!
                            </h2>
                            <p style="margin: 0 0 18px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                Hello {{ $recipientName }},
                            </p>
                            <p style="margin: 0 0 24px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                We have received your subscription payment for <strong>{{ $businessName }}</strong> ({{ $sourceLabel }}). Below are your subscription bill details—a PDF copy of this bill is also attached to this email.
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; margin: 0 0 24px 0;">
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; width: 42%; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Bill Number
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 700;">
                                        {{ $billNumber }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Business
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        @if (! empty($businessLogoDataUri))
                                            <img src="{{ $businessLogoDataUri }}" alt="{{ $businessName }} Logo" style="max-height: 28px; max-width: 60px; vertical-align: middle; margin-right: 8px; border-radius: 4px;" />
                                        @endif
                                        {{ $businessName }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Subscription Plan
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        {{ $planName }} ({{ $statusLabel }})
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Purchased On
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $purchasedAtFormatted }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Valid From
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $validFromFormatted }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Valid Until
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        {{ $validUntilFormatted }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Amount Paid
                                    </td>
                                    <td style="padding: 13px 18px; border-bottom: 1px solid #e2e8f0; color: #059669; font-size: 15px; font-weight: 700;">
                                        {{ $amountFormatted }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 13px 18px; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Payment Mode / Ref
                                    </td>
                                    <td style="padding: 13px 18px; color: #0f172a; font-size: 13px;">
                                        {{ $gatewayLabel }} &bull; {{ $paymentReference }}
                                    </td>
                                </tr>
                            </table>

                            <div style="background-color: #f0fdf4; border-left: 4px solid #16a34a; border-radius: 4px; padding: 14px 16px;">
                                <p style="margin: 0; color: #166534; font-size: 13.5px; line-height: 1.55;">
                                    <strong>Thank you for choosing us!</strong> We appreciate your trust in NubiBilling ERP for managing your business billing and operations.
                                </p>
                            </div>
                        </td>
                    </tr>

                    <tr>
                        <td style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 32px; text-align: center;">
                            <p style="margin: 0 0 6px 0; color: #94a3b8; font-size: 12px;">
                                Sent automatically to your registered NubiBilling email address.
                            </p>
                            <p style="margin: 0; color: #cbd5e1; font-size: 11px;">
                                &copy; {{ date('Y') }} NubiBilling ERP. All rights reserved.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
