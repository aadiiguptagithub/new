<?php

namespace App\Domain\WhatsApp;

use DomainException;

/** Meta refused a request or did not answer. The message is safe to show to staff. */
final class GraphFailure extends DomainException
{
    public function __construct(
        string $message,
        public readonly int $graphCode = 0,
        /** Trying again later can work: Meta is busy or asks to slow down. */
        public readonly bool $temporary = false,
        /** The connection broke after the request left, so Meta may have carried it out. */
        public readonly bool $uncertain = false,
    ) {
        parent::__construct($message);
    }

    public function tokenRefused(): bool
    {
        return $this->graphCode === 190;
    }

    /** What staff can do about an error number from Meta, or null when Meta's own words must do. */
    public static function explain(int $code): ?string
    {
        return match ($code) {
            190 => 'Meta no longer accepts the access token. Reconnect this number with a new permanent token.',
            10, 200, 294 => 'The access token may not use this WhatsApp account. Give the system user access to it in Meta.',
            4, 80007, 130429 => 'Meta asked us to slow down. Try again in a few minutes.',
            131056 => 'Too many messages went to this contact in a short time. Try again in a few minutes.',
            131047 => 'The 24-hour window has closed. Send an approved template instead.',
            131026 => 'This number cannot receive the message. It may not be on WhatsApp.',
            131021 => 'A number cannot send a message to itself.',
            131042 => 'Meta could not charge this account. Check the payment method in WhatsApp Manager.',
            131048, 131031, 368 => 'Meta has limited this WhatsApp account. Check its status in WhatsApp Manager.',
            131049 => 'Meta held this message back to keep the contact from getting too many offers.',
            131050 => 'This contact has stopped marketing messages from you.',
            131051, 131052, 131053 => 'WhatsApp could not use this file. Try a different file.',
            132000 => 'The number of variables does not match the template.',
            132001 => 'This template does not exist in Meta in this language. Sync the templates, then try again.',
            132007 => 'Meta says this template breaks its content rules.',
            132015 => 'Meta has paused this template because of low quality.',
            132016 => 'Meta has switched this template off because of low quality.',
            133005 => 'The two-step PIN is wrong. Enter the PIN set for this number in Meta.',
            133010 => 'This number is not registered with the Cloud API yet. Test the connection again.',
            133016 => 'This number was registered too many times. Meta allows it again after 72 hours.',
            default => null,
        };
    }
}
