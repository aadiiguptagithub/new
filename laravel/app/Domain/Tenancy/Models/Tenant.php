<?php

namespace App\Domain\Tenancy\Models;

use App\Support\FriendlyUrl;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string|null $url_reference
 * @property string $status
 * @property int $revision
 * @property string|null $contact_email
 * @property string|null $contact_name
 * @property string $ui_theme
 * @property string|null $ui_theme_color
 */
class Tenant extends Model
{
    protected $fillable = ['name', 'slug'];

    protected static function booted(): void
    {
        static::creating(function (self $tenant) {
            $tenant->public_id ??= (string) Str::ulid();
        });
        static::created(function (self $tenant) {
            FriendlyUrl::claim('tenants', $tenant->id, $tenant->name);
        });
    }
}
