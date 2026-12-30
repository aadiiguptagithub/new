<?php

namespace App\Support;

use Sentry\Event;
use Sentry\Severity;

class DevelopmentSentryEvent
{
    public static function enabled(): bool
    {
        return app()->environment('testing') && filled(config('sentry.dsn'));
    }

    public static function scrub(Event $incoming): ?Event
    {
        $exception = $incoming->getExceptions()[0] ?? null;
        if ($exception === null) {
            return null;
        }

        $type = $exception->getType();
        if (! preg_match('/\A[A-Za-z_][A-Za-z0-9_\\\\]{0,119}\z/', $type)) {
            $type = 'Exception';
        }

        return Event::createEvent($incoming->getId())
            ->setEnvironment('development-fixtures')
            ->setLevel($incoming->getLevel() ?? Severity::error())
            ->setMessage('Atelier BOQ fixture runtime error')
            ->setTags(['runtime.exception_type' => $type])
            ->setFingerprint(['atelier-boq-fixture-runtime', $type]);
    }
}
