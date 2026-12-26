<?php

namespace App\Mail;

use App\Mail\Concerns\ResolvesMailerSender;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ComplaintTicketRaisedMail extends Mailable
{
    use Queueable, ResolvesMailerSender, SerializesModels;

    public function __construct(
        public string $complaintCode,
        public string $subjectLine,
        public string $category,
        public string $priority,
        public string $reporterName,
        public string $statusLabel = 'SUBMITTED',
        public ?string $businessName = null,
        public ?string $outletName = null,
        public ?string $submittedAtFormatted = null,
    ) {}

    public function envelope(): Envelope
    {
        $supportAddress = $this->resolveMailerFromAddress('support');

        return new Envelope(
            from: $supportAddress,
            replyTo: $supportAddress !== null ? [$supportAddress] : [],
            subject: "Support Ticket Raised ({$this->complaintCode}): {$this->subjectLine} | NubiBilling",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.complaint_ticket_raised',
            with: [
                'complaintCode' => $this->complaintCode,
                'subjectLine' => $this->subjectLine,
                'category' => $this->category,
                'priority' => $this->priority,
                'reporterName' => $this->reporterName,
                'statusLabel' => $this->statusLabel,
                'businessName' => $this->businessName,
                'outletName' => $this->outletName,
                'submittedAtFormatted' => $this->submittedAtFormatted,
            ],
        );
    }
}
