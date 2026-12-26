<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>NubiBilling Subscription Notification</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing: antialiased;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f1f5f9; padding: 32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width: 560px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05); border: 1px solid #e2e8f0;">
                    <tr>
                        <td style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); padding: 28px 32px; text-align: center;">
                            <h1 style="margin: 0; color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: 0.5px;">
                                NubiBilling<span style="color: #38bdf8;">.</span>
                            </h1>
                            <p style="margin: 4px 0 0 0; color: #94a3b8; font-size: 13px; text-transform: uppercase; letter-spacing: 1px;">
                                Subscription &amp; Access Notification
                            </p>
                        </td>
                    </tr>

                    <tr>
                        <td style="padding: 32px 32px 24px 32px;">
                            <h2 style="margin: 0 0 12px 0; color: #0f172a; font-size: 20px; font-weight: 600;">
                                @if ($statusType === 'expired')
                                    Your Subscription Has Expired
                                @elseif ($statusType === 'queued_activated')
                                    Queued Subscription Activated
                                @else
                                    Subscription Ending Soon
                                @endif
                            </h2>
                            <p style="margin: 0 0 20px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                Hello {{ $recipientName }},
                            </p>
                            <p style="margin: 0 0 24px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                @if ($statusType === 'expired')
                                    Your active plan <strong>{{ $planName }}</strong> for <strong>{{ $businessName }}</strong> has expired. Operational ERP actions are paused until you renew or activate a plan (all your existing data and pending offline sync records remain safely preserved).
                                @elseif ($statusType === 'queued_activated')
                                    Your previous plan <strong>{{ $planName }}</strong> for <strong>{{ $businessName }}</strong> ended and your queued plan <strong>{{ $queuedPlanName }}</strong> has been activated automatically.
                                @else
                                    Your active subscription <strong>{{ $planName }}</strong> for <strong>{{ $businessName }}</strong> is scheduled to end{{ $daysRemaining !== null ? ($daysRemaining <= 1 ? ' within 24 hours' : " in {$daysRemaining} days") : ' soon' }}.
                                @endif
                            </p>

                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; margin: 0 0 24px 0;">
                                <tr>
                                    <td style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; width: 42%; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Business
                                    </td>
                                    <td style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        {{ $businessName }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Plan
                                    </td>
                                    <td style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $planName }}
                                    </td>
                                </tr>
                                @if ($expiresAtFormatted)
                                    <tr>
                                        <td style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                            {{ $statusType === 'expired' ? 'Expired At' : 'Ends At' }}
                                        </td>
                                        <td style="padding: 14px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                            {{ $expiresAtFormatted }}
                                        </td>
                                    </tr>
                                @endif
                                <tr>
                                    <td style="padding: 14px 20px; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Queued Next Plan
                                    </td>
                                    <td style="padding: 14px 20px; color: #0f172a; font-size: 14px;">
                                        {{ $queuedPlanName ?: 'None queued — renewal required' }}
                                    </td>
                                </tr>
                            </table>

                            <div style="background-color: {{ $statusType === 'expired' ? '#fef2f2' : '#eff6ff' }}; border-left: 4px solid {{ $statusType === 'expired' ? '#dc2626' : '#0284c7' }}; border-radius: 4px; padding: 14px 16px;">
                                <p style="margin: 0; color: {{ $statusType === 'expired' ? '#991b1b' : '#1e3a8a' }}; font-size: 13px; line-height: 1.5;">
                                    <strong>Next Step:</strong> Open <strong>NubiBill</strong> and click the <strong>Subscription Details</strong> banner or Notification alert to renew or upgrade your plan without interruption.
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
