<?php

namespace App\Mail;

use App\Mail\Concerns\ResolvesMailerSender;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewComplaintAlertMail extends Mailable
{
    use Queueable, ResolvesMailerSender, SerializesModels;

    /**
     * Create a new message instance.
     */
    public function __construct(
        public string $complaintCode,
        public string $subjectLine,
        public string $category,
        public string $priority,
        public string $description,
        public string $reporterName,
        public string $reporterEmail,
        public ?string $reporterPhone = null,
        public ?string $businessName = null,
        public ?string $outletName = null,
        public ?string $devicePlatform = null,
        public ?string $appVersion = null,
        public ?string $pageName = null,
        public ?string $submittedAt = null,
        public bool $hasAttachment = false,
    ) {}

    /**
     * Get the message envelope.
     */
    public function envelope(): Envelope
    {
        $supportAddress = $this->resolveMailerFromAddress('support');
        $trimmedReporterEmail = trim($this->reporterEmail);
        $replyTo = ($trimmedReporterEmail !== '' && filter_var($trimmedReporterEmail, FILTER_VALIDATE_EMAIL) !== false)
            ? [new Address($trimmedReporterEmail, trim($this->reporterName) !== '' ? trim($this->reporterName) : null)]
            : [];

        return new Envelope(
            from: $supportAddress,
            replyTo: $replyTo,
            subject: "[{$this->priority}] New Support Complaint {$this->complaintCode}: {$this->subjectLine}",
        );
    }

    /**
     * Get the message content definition.
     */
    public function content(): Content
    {
        return new Content(
            view: 'emails.new_complaint_alert',
            with: [
                'complaintCode' => $this->complaintCode,
                'subjectLine' => $this->subjectLine,
                'category' => $this->category,
                'priority' => $this->priority,
                'description' => $this->description,
                'reporterName' => $this->reporterName,
                'reporterEmail' => $this->reporterEmail,
                'reporterPhone' => $this->reporterPhone,
                'businessName' => $this->businessName,
                'outletName' => $this->outletName,
                'devicePlatform' => $this->devicePlatform,
                'appVersion' => $this->appVersion,
                'pageName' => $this->pageName,
                'submittedAt' => $this->submittedAt,
                'hasAttachment' => $this->hasAttachment,
            ],
        );
    }
}
