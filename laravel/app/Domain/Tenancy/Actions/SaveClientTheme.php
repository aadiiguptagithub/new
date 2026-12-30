<?php

namespace App\Domain\Tenancy\Actions;

use App\Domain\Tenancy\ClientTheme;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;

class SaveClientTheme
{
    public function __construct(private TenantContext $context) {}

    /** Saves the studio colour; a custom colour, when given, is kept for the Custom choice. */
    public function handle(ClientTheme $theme, ?string $customColor = null): void
    {
        Tenant::query()->whereKey($this->context->id())->update(
            ['ui_theme' => $theme->value] + ($customColor !== null ? ['ui_theme_color' => $customColor] : []),
        );
    }
}
