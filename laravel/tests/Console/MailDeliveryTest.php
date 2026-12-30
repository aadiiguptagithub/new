<?php

use App\Domain\Identity\Models\PlatformUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

test('F04 real database notification worker delivers reset and verification mail to local SMTP', function () {
    $account = PlatformUser::factory()->unverified()->create();
    $before = DB::table('jobs')->max('id') ?? 0;
    $queue = 'mail-fixture-'.Str::ulid();
    $account->sendEmailVerificationNotification();
    Password::broker('platform_users')->sendResetLink(['email' => $account->email]);
    DB::table('jobs')->where('id', '>', $before)->where('queue', 'notifications')->update(['queue' => $queue]);
    $worker = new Process([PHP_BINARY, 'artisan', 'queue:work', 'database', '--queue='.$queue, '--stop-when-empty', '--sleep=0', '--tries=1'], base_path(), ['APP_ENV' => 'testing', 'MAIL_MAILER' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => '1025']);
    $worker->setTimeout(45)->mustRun();
    $response = Http::timeout(5)->get('http://127.0.0.1:8025/api/v1/search', ['query' => 'to:'.$account->email]);
    expect($response->successful())->toBeTrue();
    $subjects = collect($response->json('messages'))->pluck('Subject')->all();
    expect($subjects)->toContain('Verify your Atelier BOQ email', 'Reset your Atelier BOQ password');
});
