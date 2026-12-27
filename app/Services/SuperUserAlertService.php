<?php

namespace App\Services;

use App\Jobs\SendFcmNotificationJob;
use App\Mail\NewComplaintAlertMail;
use App\Mail\NewOwnerApprovalAlertMail;
use App\Models\User;
use App\Services\Email\EmailManagerService;
use Illuminate\Support\Facades\Log;

class SuperUserAlertService
{
    public const string DEFAULT_SUPPORT_ALERT_EMAIL = 'support@nubibillerp.nubivagant.in';

    /**
     * Resolve the support mailbox address that must always receive complaint alerts.
     */
    public function resolveSupportAlertEmail(): string
    {
        $configured = strtolower(trim((string) config('security.notifications.support_alert_email', '')));
        if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_EMAIL) !== false) {
            return $configured;
        }

        return self::DEFAULT_SUPPORT_ALERT_EMAIL;
    }

    /**
     * Resolve complaint alert recipients: configured SuperUser/Admin alerts plus the support mailbox.
     *
     * @return list<string>
     */
    public function resolveComplaintAlertEmails(): array
    {
        return array_values(array_unique(array_merge(
            [$this->resolveSupportAlertEmail()],
            $this->resolveAlertEmails(),
        )));
    }

    /**
     * Resolve SuperUser/Admin alert email recipients from config or active admin accounts.
     *
     * @return list<string>
     */
    public function resolveAlertEmails(): array
    {
        $configured = config('security.notifications.superuser_alert_emails', []);
        $rawConfigured = is_array($configured)
            ? $configured
            : explode(',', (string) $configured);

        $configuredEmails = array_values(array_unique(array_filter(array_map(
            static fn ($email): string => strtolower(trim((string) $email)),
            $rawConfigured
        ), static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)));

        if ($configuredEmails !== []) {
            return $configuredEmails;
        }

        return User::query()
            ->whereRaw('UPPER(status) = ?', ['ACTIVE'])
            ->whereRaw('UPPER(role) IN (?, ?, ?)', ['SUPER_ADMIN', 'SUPER_USER', 'ADMIN'])
            ->where('is_deleted', false)
            ->whereNotNull('email')
            ->pluck('email')
            ->map(static fn ($email): string => strtolower(trim((string) $email)))
            ->filter(static fn (string $email): bool => $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Resolve active SuperUser/Admin user IDs for push notification delivery.
     *
     * @return list<string>
     */
    public function resolveActiveSuperUserIds(): array
    {
        return User::query()
            ->whereRaw('UPPER(status) = ?', ['ACTIVE'])
            ->whereRaw('UPPER(role) IN (?, ?, ?)', ['SUPER_ADMIN', 'SUPER_USER', 'ADMIN'])
            ->where('is_deleted', false)
            ->pluck('id')
            ->map(static fn ($id): string => (string) $id)
            ->filter(static fn (string $id): bool => $id !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Send an email alert when an INACTIVE applicant verifies their email.
     */
    public function sendNewOwnerApprovalAlert(User $user): void
    {
        if (! filter_var(config('security.notifications.superuser_registration_alert_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $recipients = $this->resolveAlertEmails();
        if ($recipients === []) {
            return;
        }

        try {
            $mailable = new NewOwnerApprovalAlertMail(
                applicantName: (string) ($user->name ?? 'Applicant'),
                applicantEmail: (string) $user->email,
                applicantPhone: $user->phone ? (string) $user->phone : null,
                registeredAt: $user->created_at?->toIso8601String(),
                verifiedAt: $user->email_verified_at?->toIso8601String(),
            );

            app(EmailManagerService::class)->send(
                'info',
                $recipients,
                $mailable,
                [
                    'category' => 'ADMIN_ALERT_OWNER',
                    'user_id' => (string) $user->id,
                    'related_type' => 'user',
                    'related_id' => (string) $user->id,
                    'throw_on_failure' => true,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning("SMTP delivery failure for SuperUser approval alert for [{$user->email}]: ".$e->getMessage());
        }
    }

    /**
     * Send email and push alerts when a new Help & Complaints ticket is submitted.
     *
     * @param  array<string, mixed>  $complaintData
     */
    public function sendNewComplaintAlert(array $complaintData, User $reporter): void
    {
        if (! filter_var(config('security.notifications.superuser_complaint_alert_enabled', true), FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $complaintCode = (string) ($complaintData['complaint_code'] ?? 'CMP-00000');
        $subjectLine = (string) ($complaintData['subject'] ?? 'Support Complaint');
        $category = strtoupper((string) ($complaintData['category'] ?? 'GENERAL'));
        $priority = strtoupper((string) ($complaintData['priority'] ?? 'MEDIUM'));
        $businessName = ! empty($complaintData['business_name']) ? (string) $complaintData['business_name'] : null;
        $outletName = ! empty($complaintData['outlet_name']) ? (string) $complaintData['outlet_name'] : null;

        $recipients = $this->resolveComplaintAlertEmails();
        if ($recipients !== []) {
            try {
                $submittedAt = $complaintData['created_at'] ?? null;
                $submittedAtString = is_object($submittedAt) && method_exists($submittedAt, 'toIso8601String')
                    ? $submittedAt->toIso8601String()
                    : ($submittedAt !== null ? (string) $submittedAt : null);

                $mailable = new NewComplaintAlertMail(
                    complaintCode: $complaintCode,
                    subjectLine: $subjectLine,
                    category: $category,
                    priority: $priority,
                    description: (string) ($complaintData['description'] ?? ''),
                    reporterName: (string) ($complaintData['user_name'] ?? $reporter->name ?? 'User'),
                    reporterEmail: (string) ($complaintData['user_email'] ?? $reporter->email ?? ''),
                    reporterPhone: ! empty($complaintData['user_phone']) ? (string) $complaintData['user_phone'] : null,
                    businessName: $businessName,
                    outletName: $outletName,
                    devicePlatform: ! empty($complaintData['device_platform']) ? (string) $complaintData['device_platform'] : null,
                    appVersion: ! empty($complaintData['app_version']) ? (string) $complaintData['app_version'] : null,
                    pageName: ! empty($complaintData['page_name']) ? (string) $complaintData['page_name'] : null,
                    submittedAt: $submittedAtString,
                    hasAttachment: ! empty($complaintData['attachment_url']) || ! empty($complaintData['attachment_name']),
                );

                app(EmailManagerService::class)->send(
                    'support',
                    $recipients,
                    $mailable,
                    [
                        'category' => 'ADMIN_ALERT_COMPLAINT',
                        'business_id' => ! empty($complaintData['business_id']) ? (string) $complaintData['business_id'] : null,
                        'user_id' => (string) $reporter->id,
                        'related_type' => 'user_complaint',
                        'related_id' => (string) ($complaintData['id'] ?? $complaintCode),
                        'throw_on_failure' => true,
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning("SMTP delivery failure for SuperUser complaint alert [{$complaintCode}]: ".$e->getMessage());
            }
        }

        try {
            $superUserIds = $this->resolveActiveSuperUserIds();
            if ($superUserIds !== []) {
                $sourceLabel = $businessName ?: ($reporter->name ?: $reporter->email);
                SendFcmNotificationJob::dispatch(
                    $superUserIds,
                    null,
                    "New Complaint {$complaintCode} ({$priority})",
                    "{$sourceLabel}: {$subjectLine}",
                    [
                        'type' => 'new_complaint',
                        'complaint_id' => (string) ($complaintData['id'] ?? ''),
                        'complaint_code' => $complaintCode,
                        'business_name' => (string) ($businessName ?? ''),
                        'priority' => $priority,
                        'category' => $category,
                    ]
                );
            }
        } catch (\Throwable $e) {
            Log::warning("FCM dispatch failure for SuperUser complaint alert [{$complaintCode}]: ".$e->getMessage());
        }
    }
}
