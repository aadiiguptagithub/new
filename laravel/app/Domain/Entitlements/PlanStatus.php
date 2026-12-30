<?php

namespace App\Domain\Entitlements;

enum PlanStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Archived = 'archived';
}
