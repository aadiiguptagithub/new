<?php

namespace App\Support;

use Illuminate\View\ComponentAttributeBag;

/** The icons of the lines of a lead list, drawn once for the whole list and not once for every line. */
final class LeadRowIcons
{
    /** @return array<string, string> the drawing by name; "line-…" is the small one in front of a number and a date */
    public static function draw(): array
    {
        $icons = [];
        foreach (['phone', 'eye', 'edit', 'more', 'clock', 'pin', 'chevron', 'archive', 'layers', 'trash', 'external', 'refresh'] as $name) {
            $icons[$name] = view('components.icon', ['name' => $name])->render();
        }
        foreach (['phone', 'calendar'] as $name) {
            $icons['line-'.$name] = view('components.icon', ['name' => $name, 'attributes' => new ComponentAttributeBag(['class' => 'ld-line-icon'])])->render();
        }

        return $icons;
    }
}
