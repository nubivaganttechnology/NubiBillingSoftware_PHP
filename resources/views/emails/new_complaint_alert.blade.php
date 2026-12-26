<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Support Complaint Raised</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f1f5f9; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; -webkit-font-smoothing: antialiased;">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f1f5f9; padding: 32px 12px;">
        <tr>
            <td align="center">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width: 580px; background-color: #ffffff; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 6px -1px rgba(0, 0, 0, 0.05), 0 2px 4px -1px rgba(0, 0, 0, 0.03); border: 1px solid #e2e8f0;">
                    <!-- Brand Header -->
                    <tr>
                        <td style="background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%); padding: 28px 32px; text-align: center;">
                            <h1 style="margin: 0; color: #ffffff; font-size: 24px; font-weight: 700; letter-spacing: 0.5px;">
                                NubiBilling<span style="color: #38bdf8;">.</span>
                            </h1>
                            <p style="margin: 4px 0 0 0; color: #94a3b8; font-size: 13px; text-transform: uppercase; letter-spacing: 1px;">
                                NubiSuperUser Help &amp; Complaints Alert
                            </p>
                        </td>
                    </tr>

                    <!-- Body Content -->
                    <tr>
                        <td style="padding: 32px 32px 24px 32px;">
                            <h2 style="margin: 0 0 10px 0; color: #0f172a; font-size: 20px; font-weight: 600;">
                                New Support Complaint: {{ $complaintCode }}
                            </h2>
                            <p style="margin: 0 0 20px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                A user has submitted a new Help &amp; Complaints ticket. Review the details below:
                            </p>

                            <!-- Ticket Summary Table -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; margin: 0 0 20px 0;">
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; width: 38%; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Ticket Code
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 700;">
                                        {{ $complaintCode }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Priority / Category
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        <strong>{{ $priority }}</strong> &middot; {{ $category }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Business / Outlet
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        {{ $businessName ?: 'General App' }}{{ $outletName ? ' (' . $outletName . ')' : '' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Reported By
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $reporterName }} ({{ $reporterEmail }})
                                        @if ($reporterPhone)
                                            <br><span style="color: #475569; font-size: 13px;">Phone: {{ $reporterPhone }}</span>
                                        @endif
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        App / Screen
                                    </td>
                                    <td style="padding: 12px 18px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 13px;">
                                        {{ $devicePlatform ?: 'Unknown platform' }}{{ $appVersion ? ' · v' . $appVersion : '' }}{{ $pageName ? ' · ' . $pageName : '' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 12px 18px; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Submitted At
                                    </td>
                                    <td style="padding: 12px 18px; color: #0f172a; font-size: 13px;">
                                        {{ $submittedAt ?: 'Just now' }}{{ $hasAttachment ? ' · Attachment included in NubiSuperUser' : '' }}
                                    </td>
                                </tr>
                            </table>

                            <!-- Subject & Description -->
                            <div style="background-color: #ffffff; border: 1px solid #cbd5e1; border-radius: 8px; padding: 16px 18px; margin: 0 0 20px 0;">
                                <p style="margin: 0 0 8px 0; color: #0f172a; font-size: 15px; font-weight: 700;">
                                    {{ $subjectLine }}
                                </p>
                                <p style="margin: 0; color: #334155; font-size: 14px; line-height: 1.6; white-space: pre-line;">{{ $description }}</p>
                            </div>

                            <!-- Action Notice -->
                            <div style="background-color: #fff7ed; border-left: 4px solid #ea580c; border-radius: 4px; padding: 14px 16px; margin: 0;">
                                <p style="margin: 0; color: #9a3412; font-size: 13px; line-height: 1.5;">
                                    <strong>Action Required:</strong> Open <strong>NubiSuperUser &rarr; User Complaints</strong> to review diagnostic logs/attachments and update the ticket status.
                                </p>
                            </div>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 32px; text-align: center;">
                            <p style="margin: 0 0 6px 0; color: #94a3b8; font-size: 12px;">
                                Automated administrative alert from NubiBilling Help &amp; Complaints. No passwords or raw attachment binaries are included.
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
