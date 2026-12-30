<?php

namespace App\Domain\Boq;

use App\Domain\Entitlements\PlanConflict;
use Illuminate\Contracts\Debug\ShouldntReport;

/**
 * A save that met someone else's change, with what the form needs to offer the member a way on.
 * It is an everyday answer, so it leaves no error in the server log.
 */
class BoqConflict extends PlanConflict implements ShouldntReport
{
    /**
     * @param  'item_changed'|'item_removed'|'already_saved'|'archived'  $reason
     * @param  array<string, mixed>  $current  the revision and item stamp a repeated save has to carry
     */
    public function __construct(string $message, public readonly string $reason, public readonly array $current = [])
    {
        parent::__construct($message);
    }
}
