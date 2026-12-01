<?php

namespace App\Support;

/**
 * EA-8 (review R3-03): whether this server really sends email. With the `log` or `array` mailer nothing leaves the
 * server, so a page must not say "we sent you a code" or offer email it cannot deliver.
 */
final class MailDelivery
{
    public static function works(): bool
    {
        $mailer = (string) config('mail.default');
        $transport = (string) config("mail.mailers.{$mailer}.transport", $mailer);

        return ! in_array($transport, ['log', 'array'], true);
    }
}
