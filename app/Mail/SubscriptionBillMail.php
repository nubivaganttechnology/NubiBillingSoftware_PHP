<?php

namespace App\Mail;

use App\Mail\Concerns\ResolvesMailerSender;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class SubscriptionBillMail extends Mailable
{
    use Queueable, ResolvesMailerSender, SerializesModels;

    public function __construct(
        public string $recipientName,
        public string $businessName,
        public string $planName,
        public string $billNumber,
        public string $amountFormatted,
        public string $purchasedAtFormatted,
        public string $validFromFormatted,
        public string $validUntilFormatted,
        public string $statusLabel,
        public string $paymentReference,
        public string $gatewayLabel,
        public string $sourceLabel,
        public string $subscriptionId,
        public ?string $businessLogoDataUri = null,
        public ?string $brandLogoDataUri = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: $this->resolveMailerFromAddress('info'),
            subject: "Subscription Bill ({$this->billNumber}) - {$this->planName} | NubiBilling",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.subscription_bill',
            with: $this->viewData(),
        );
    }

    /**
     * Attach downloadable PDF receipt/bill generated with DomPDF.
     *
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        $data = $this->viewData();

        return [
            Attachment::fromData(
                fn (): string => Pdf::loadView('pdf.subscription_bill', $data)
                    ->setPaper('a4', 'portrait')
                    ->output(),
                "NubiBilling-Subscription-Bill-{$this->billNumber}.pdf"
            )->withMime('application/pdf'),
        ];
    }

    /**
     * @return array<string, ?string>
     */
    private function viewData(): array
    {
        return [
            'recipientName' => $this->recipientName,
            'businessName' => $this->businessName,
            'planName' => $this->planName,
            'billNumber' => $this->billNumber,
            'amountFormatted' => $this->amountFormatted,
            'purchasedAtFormatted' => $this->purchasedAtFormatted,
            'validFromFormatted' => $this->validFromFormatted,
            'validUntilFormatted' => $this->validUntilFormatted,
            'statusLabel' => $this->statusLabel,
            'paymentReference' => $this->paymentReference,
            'gatewayLabel' => $this->gatewayLabel,
            'sourceLabel' => $this->sourceLabel,
            'subscriptionId' => $this->subscriptionId,
            'businessLogoDataUri' => $this->businessLogoDataUri,
            'brandLogoDataUri' => $this->brandLogoDataUri ?? self::resolveDefaultBrandLogoDataUri(),
        ];
    }

    public static function resolveDefaultBrandLogoDataUri(): ?string
    {
        $path = resource_path('assets/nubibill_logo.png');
        if (! is_file($path)) {
            return null;
        }

        $raw = @file_get_contents($path);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode($raw);
    }
}
