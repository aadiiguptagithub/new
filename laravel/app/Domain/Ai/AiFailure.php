<?php

namespace App\Domain\Ai;

use App\Domain\Entitlements\PlanConflict;
use DomainException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/** What staff read when an AI request fails. The technical reason goes to the log, never to the screen. */
final class AiFailure
{
    private const CHECK = ' Ask your admin to check Settings → AI Connect.';

    /** For everybody who uses the assistant. */
    private const WORDS = [
        AiProviderException::KEY => 'The AI service did not accept this workspace\'s key.'.self::CHECK,
        AiProviderException::MODEL => 'The AI service does not know the chosen model.'.self::CHECK,
        AiProviderException::CREDIT => 'The account at the AI service has no credit left. Ask your admin to top it up there, or to check Settings → AI Connect.',
        AiProviderException::LIMIT => 'The AI service is busy or its limit is used up. Please try again in a few minutes.',
        AiProviderException::TIMEOUT => 'The AI service took too long and has no answer right now. Please try again, or ask for less at once.',
        AiProviderException::UNREACHABLE => 'The AI service could not be reached right now. Please try again in a few minutes.',
        AiProviderException::AWAY => 'The AI service has a fault of its own right now. Please try again in a few minutes.',
        AiProviderException::TOO_LONG => 'This was too much text for the AI. Ask for less at once, or start a new chat.',
        AiProviderException::REFUSED => 'The AI service did not want to answer this text. Please write it in other words.',
        AiProviderException::NOT_ACCEPTED => 'The AI service did not accept the request.'.self::CHECK,
        AiProviderException::EMPTY => 'The AI gave no answer this time. Please ask again.',
        AiProviderException::UNREADABLE => 'The AI answered in a form that could not be used. Please say or write it again, a little simpler.',
    ];

    /** For the person who can repair it, after "Test connection". */
    private const SETTINGS_WORDS = [
        AiProviderException::KEY => 'The AI service did not accept the API key. Copy the key again from your account there, paste it here and save.',
        AiProviderException::MODEL => 'The AI service does not know this model. Check the model ID and the base URL.',
        AiProviderException::CREDIT => 'The key works, but the account at the AI service has no credit left. Add credit there, then test again.',
        AiProviderException::LIMIT => 'The key works, but the AI service is busy or its limit is used up. Wait a few minutes, then test again.',
        AiProviderException::TIMEOUT => 'The AI service did not answer in time. Try again in a few minutes, or choose a faster model.',
        AiProviderException::UNREACHABLE => 'The AI service could not be reached. Check the base URL, then test again.',
        AiProviderException::NOT_ACCEPTED => 'The AI service did not accept the request. Check the model ID and the base URL.',
    ];

    public static function message(Throwable $error, string $fallback): string
    {
        if ($error instanceof AiProviderException) {
            self::log($error);
            if ($error->sharedConnection() && in_array($error->reason, [AiProviderException::KEY, AiProviderException::MODEL, AiProviderException::CREDIT, AiProviderException::NOT_ACCEPTED], true)) {
                return 'The shared AI of the app does not work right now, and only the app\'s support team can repair it. Your admin can also save your own key in Settings → AI Connect.';
            }

            return self::WORDS[$error->reason] ?? $fallback;
        }

        $text = trim($error->getMessage());
        if ($text !== '' && preg_match('/\(HTTP \d{3}\)/', $text) !== 1 && self::writtenForPeople($error)) {
            return Str::limit($text, 220);
        }

        report($error);

        return $fallback;
    }

    /** The same for the person at the settings page, who pressed "Test connection". */
    public static function settingsMessage(Throwable $error, string $fallback): string
    {
        if ($error instanceof AiProviderException && isset(self::SETTINGS_WORDS[$error->reason])) {
            self::log($error);

            return self::SETTINGS_WORDS[$error->reason];
        }

        return self::message($error, $fallback);
    }

    private static function log(AiProviderException $error): void
    {
        Log::warning('AI request failed: '.$error->reason, $error->facts());
    }

    /** Our own sentences: what the provider client says itself, and what a rule of the CRM refuses. */
    private static function writtenForPeople(Throwable $error): bool
    {
        return $error::class === RuntimeException::class
            || $error instanceof PlanConflict
            || $error instanceof DomainException
            || $error instanceof ValidationException
            || $error instanceof HttpExceptionInterface;
    }
}
