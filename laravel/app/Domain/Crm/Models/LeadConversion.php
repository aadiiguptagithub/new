<?php

namespace App\Domain\Crm\Models;

use App\Domain\Tenancy\Models\TenantModel;

class LeadConversion extends TenantModel
{
    protected $guarded = ['*'];
}
