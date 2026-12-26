<?php

namespace App\Mail;

use App\Mail\Concerns\ResolvesMailerSender;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SubscriptionEndingMail extends Mailable
{
    use Queueable, ResolvesMailerSender, SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $businessName,
        public string $planName,
        public string $statusType, // 'expiring_soon' | 'expired' | 'queued_activated'
        public ?string $expiresAtFormatted = null,
        public ?int $daysRemaining = null,
        public ?string $queuedPlanName = null,
    ) {}

    public function envelope(): Envelope
    {
        $subject = match ($this->statusType) {
            'expired' => "Action Required: Your NubiBill subscription for {$this->businessName} has expired",
            'queued_activated' => "NubiBill Subscription Update: {$this->queuedPlanName} is now active for {$this->businessName}",
            default => $this->daysRemaining !== null && $this->daysRemaining <= 1
                ? "Urgent: Your NubiBill subscription for {$this->businessName} ends within 24 hours"
                : "Reminder: Your NubiBill subscription for {$this->businessName} ends in {$this->daysRemaining} days",
        };

        return new Envelope(
            from: $this->resolveMailerFromAddress('info'),
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.subscription_ending',
            with: [
                'recipientName' => $this->recipientName,
                'businessName' => $this->businessName,
                'planName' => $this->planName,
                'statusType' => $this->statusType,
                'expiresAtFormatted' => $this->expiresAtFormatted,
                'daysRemaining' => $this->daysRemaining,
                'queuedPlanName' => $this->queuedPlanName,
            ],
        );
    }
}
