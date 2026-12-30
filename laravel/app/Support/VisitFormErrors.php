<?php

namespace App\Support;

use Illuminate\Support\ViewErrorBag;

/**
 * The visit page holds several forms and one error bag. Each form that can be refused names itself
 * in a hidden `visit_form` field, so a refusal is printed once, next to the form it belongs to.
 */
final class VisitFormErrors
{
    /** Forms that print their own refusal. Everything else is shown in the progress card. */
    public const FORMS = ['remarks', 'measurements', 'questionnaires', 'reassign'];

    public const GENERAL = 'general';

    public const FILES = 'files';

    private const FILE_KEYS = ['files', 'files.*', 'file', 'folder', 'name'];

    /** Which form of the visit page the current refusal belongs to; null when nothing was refused. */
    public static function owner(ViewErrorBag $errors): ?string
    {
        if (! $errors->any()) {
            return null;
        }
        $form = old('visit_form');
        if (is_string($form) && in_array($form, self::FORMS, true)) {
            return $form;
        }

        // The files forms send `visit_editor`; without it a `name` refusal belongs to some other form of the page.
        return is_string(old('visit_editor')) && self::hasFileError($errors) ? self::FILES : self::GENERAL;
    }

    private static function hasFileError(ViewErrorBag $errors): bool
    {
        foreach (self::FILE_KEYS as $key) {
            if ($errors->has($key)) {
                return true;
            }
        }

        return false;
    }

    /** The message to print next to one form, or null when the refusal belongs to another form. */
    public static function for(string $form, ViewErrorBag $errors): ?string
    {
        return self::owner($errors) === $form ? $errors->first() : null;
    }
}
