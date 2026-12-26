<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>New Owner Account Awaiting Approval</title>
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
                                NubiSuperUser Administration Alert
                            </p>
                        </td>
                    </tr>

                    <!-- Body Content -->
                    <tr>
                        <td style="padding: 32px 32px 24px 32px;">
                            <h2 style="margin: 0 0 12px 0; color: #0f172a; font-size: 20px; font-weight: 600;">
                                New Owner Account Awaiting Approval
                            </h2>
                            <p style="margin: 0 0 24px 0; color: #475569; font-size: 15px; line-height: 1.6;">
                                A newly registered owner has completed email OTP verification and is now awaiting administrator review.
                            </p>

                            <!-- Applicant Details Table -->
                            <table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background-color: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; margin: 0 0 24px 0;">
                                <tr>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; width: 40%; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Applicant Name
                                    </td>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px; font-weight: 600;">
                                        {{ $applicantName }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Email Address
                                    </td>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $applicantEmail }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Phone Number
                                    </td>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $applicantPhone ?: 'Not provided' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Registered At
                                    </td>
                                    <td style="padding: 16px 20px; border-bottom: 1px solid #e2e8f0; color: #0f172a; font-size: 14px;">
                                        {{ $registeredAt ?: 'N/A' }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="padding: 16px 20px; color: #64748b; font-size: 13px; font-weight: 600;">
                                        Email Verified At
                                    </td>
                                    <td style="padding: 16px 20px; color: #0f172a; font-size: 14px;">
                                        {{ $verifiedAt ?: 'Just now' }}
                                    </td>
                                </tr>
                            </table>

                            <!-- Action Notice -->
                            <div style="background-color: #eff6ff; border-left: 4px solid #0284c7; border-radius: 4px; padding: 14px 16px; margin: 0;">
                                <p style="margin: 0; color: #1e3a8a; font-size: 13px; line-height: 1.5;">
                                    <strong>Action Required:</strong> Please open <strong>NubiSuperUser</strong> to review the applicant's KYC documents and approve or reject the account.
                                </p>
                            </div>
                        </td>
                    </tr>

                    <!-- Footer -->
                    <tr>
                        <td style="background-color: #f8fafc; border-top: 1px solid #e2e8f0; padding: 20px 32px; text-align: center;">
                            <p style="margin: 0 0 6px 0; color: #94a3b8; font-size: 12px;">
                                This is an automated administrative notification from NubiBilling. No sensitive credentials or document files are included in this message.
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
