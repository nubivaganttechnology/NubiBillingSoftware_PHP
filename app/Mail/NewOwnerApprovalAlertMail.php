<?php

namespace App\Mail;

use App\Mail\Concerns\ResolvesMailerSender;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewOwnerApprovalAlertMail extends Mailable
{
    use Queueable, ResolvesMailerSender, SerializesModels;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public string $applicantName,
        public string $applicantEmail,
        public ?string $applicantPhone = null,
        public ?string $registeredAt = null,
        public ?string $verifiedAt = null,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(
            from: $this->resolveMailerFromAddress('info'),
            subject: "New Owner Account Awaiting Approval: {$this->applicantName}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.new_owner_approval_alert',
            with: [
                'applicantName' => $this->applicantName,
                'applicantEmail' => $this->applicantEmail,
                'applicantPhone' => $this->applicantPhone,
                'registeredAt' => $this->registeredAt,
                'verifiedAt' => $this->verifiedAt,
            ],
        );
    }
}
