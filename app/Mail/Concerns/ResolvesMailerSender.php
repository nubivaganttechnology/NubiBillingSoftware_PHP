<?php

namespace App\Mail\Concerns;

use Illuminate\Mail\Mailables\Address;

trait ResolvesMailerSender
{
    /**
     * Resolve the configured From address for the given mailer key.
     */
    protected function resolveMailerFromAddress(string $mailer): ?Address
    {
        $address = trim((string) config("mail.mailers.{$mailer}.from.address", ''));
        if ($address === '' || filter_var($address, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        $name = trim((string) config("mail.mailers.{$mailer}.from.name", config('app.name', 'NubiBilling')));

        return new Address($address, $name !== '' ? $name : null);
    }
}
