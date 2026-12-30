<?php

namespace App\Domain\Crm\Models;

use App\Domain\Tenancy\Models\TenantModel;

class Project extends TenantModel
{
    protected $guarded = ['*'];
}
