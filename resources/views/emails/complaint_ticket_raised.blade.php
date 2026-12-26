<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Support Ticket Raised - {{ $complaintCode }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing: antialiased;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f1f5f9; padding: 32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width: 560px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03); border: 1px solid #e2e8f0;">
                    <!-- Brand Header -->
                    <tr>
                        <td style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); padding: 28px 32px; text-align: center;">
                            <h1 style="margin: 0; color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: 0.5px;">
                                NubiBilling<span style="color: #38bdf8;">.</span>
                            </h1>
                            <p style="margin: 4px 0 0 0; color: #94a3b8; font-size: 13px; text-transform: uppercase; letter-spacing: 1px;">
                                Customer Support Desk
                            </p>
                        </td>
                    </tr>

                    <!-- Body Content -->
                    <tr>
                        <td style="padding: 32px 32px 24px 32px;">
                            <h2 style="margin: 0 0 12px 0; color: #0f172a; font-size: 20px; font-weight: 600;">
                                Support Ticket Registered
                            </h2>
                            <p style="margin: 0 0 20px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                Hello {{ $reporterName }}, thank you for contacting NubiBilling Support. Your complaint has been logged and assigned the ticket number below:
                            </p>

                            <!-- Ticket Number Highlight Box -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin: 20px 0;">
                                <tr>
                                    <td align="center">
                                        <div style="display: inline-block; background-color: #f8fafc; border: 2px dashed #0284c7; border-radius: 10px; padding: 16px 28px; text-align: center;">
                                            <div style="color: #64748b; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: 1px; margin-bottom: 4px;">
                                                Ticket Number
                                            </div>
                                            <span style="font-family: 'Courier New', Courier, monospace; font-size: 26px; font-weight: 800; letter-spacing: 2px; color: #0284c7;">
                                                {{ $complaintCode }}
                                            </span>
                                        </div>
                                    </td>
                                </tr>
                            </table>

                            <!-- Ticket Summary Table -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; margin: 0 0 20px 0;">
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; width: 38%; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Subject
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        {{ $subjectLine }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Status
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0284c7; font-size: 13px; font-weight: 700;">
                                        {{ $statusLabel }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Priority / Category
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $priority }} &middot; {{ $category }}
                                    </td>
                                </tr>
                                @if ($businessName || $outletName)
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Business / Outlet
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $businessName ?: 'General App' }}{{ $outletName ? ' (' . $outletName . ')' : '' }}
                                    </td>
                                </tr>
                                @endif
                                <tr>
                                    <td style="padding: 12px 18px; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Submitted At
                                    </td>
                                    <td style="padding: 12px 18px; color: #0f172a; font-size: 13px;">
                                        {{ $submittedAtFormatted ?: 'Just now' }}
                                    </td>
                                </tr>
                            </table>

                            <div style="background-color: #f0f9ff; border-left: 4px solid #0284c7; border-radius: 4px; padding: 14px 16px; margin: 0;">
                                <p style="margin: 0; color: #0c4a6e; font-size: 13px; line-height: 1.5;">
                                    Our technical support team is reviewing your request. Please quote ticket number <strong>{{ $complaintCode }}</strong> or reply to this email if you need to share additional details.
                                </p>
                            </div>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 32px; text-align: center;">
                            <p style="margin: 0 0 6px 0; color: #94a3b8; font-size: 12px;">
                                Sent by NubiBilling Support. You can track live ticket updates in Help &amp; Complaints inside the app.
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
