<?php

namespace App\Domain\Identity\Models;

use App\Domain\Identity\Notifications\PanelResetPassword;
use App\Domain\Identity\Notifications\PanelVerifyEmail;
use App\Domain\Identity\Panel;
use Illuminate\Auth\MustVerifyEmail;
use Illuminate\Contracts\Auth\MustVerifyEmail as MustVerifyEmailContract;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $email
 * @property string $name
 * @property string $password
 * @property string $status
 * @property int $security_version
 */
abstract class Account extends Authenticatable implements MustVerifyEmailContract
{
    use HasFactory, MustVerifyEmail, Notifiable;

    protected $fillable = ['name', 'email', 'password'];

    protected $attributes = ['status' => 'active', 'security_version' => 1];

    protected $hidden = ['id', 'password', 'remember_token', 'security_version'];

    protected static function booted(): void
    {
        static::creating(function (Account $account) {
            $account->public_id ??= (string) Str::ulid();
        });
    }

    protected function email(): Attribute
    {
        return Attribute::make(set: fn (string $value) => ['email' => Str::lower(trim($value)), 'normalized_email' => Str::lower(trim($value))]);
    }

    protected function casts(): array
    {
        return ['email_verified_at' => 'datetime', 'password' => 'hashed', 'security_version' => 'integer'];
    }

    abstract public function panel(): Panel;

    public function sendPasswordResetNotification($token): void
    {
        $this->notify(new PanelResetPassword($token, $this->panel()));
    }

    public function sendEmailVerificationNotification(): void
    {
        $this->notify(new PanelVerifyEmail($this->panel()));
    }
}
