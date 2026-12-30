<?php

use App\Domain\Identity\Models\PlatformUser;
use App\Models\User;

return [
    'defaults' => ['guard' => 'web', 'passwords' => 'users'],
    'guards' => [
        'web' => ['driver' => 'session', 'provider' => 'users'],
        'platform' => ['driver' => 'session', 'provider' => 'platform_users'],
    ],
    'providers' => [
        'users' => ['driver' => 'eloquent', 'model' => User::class],
        'platform_users' => ['driver' => 'eloquent', 'model' => PlatformUser::class],
    ],
    'passwords' => [
        'users' => ['provider' => 'users', 'table' => 'password_reset_tokens', 'expire' => 30, 'throttle' => 60],
        'platform_users' => ['provider' => 'platform_users', 'table' => 'platform_password_reset_tokens', 'expire' => 30, 'throttle' => 60],
    ],
    'password_timeout' => 300,
];
