<?php

use App\Http\Controllers\Auth\EmailOtpController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\PasswordController;
use App\Http\Controllers\Auth\SecurityController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\Auth\VerificationController;
use App\Support\FriendlyUrl;
use Illuminate\Support\Facades\Route;

// Set by routes/web.php before each include: true for SaaS Admin, false for the workspace.
$withAccountSecurity ??= true;

Route::get('/login', [SessionController::class, 'create'])->name('login');
Route::get('/join/{invitation}', [InvitationController::class, 'show'])->where('invitation', FriendlyUrl::PATTERN)->middleware('throttle:30,1')->name('invitation.join');
Route::post('/join/{invitation}', [InvitationController::class, 'accept'])->where('invitation', FriendlyUrl::PATTERN)->middleware('throttle:8,1')->name('invitation.join.accept');
Route::get('/invitations/{invitation}', [InvitationController::class, 'show'])->where('invitation', FriendlyUrl::PATTERN)->middleware('throttle:30,1')->name('invitation.show');
Route::post('/invitations/{invitation}', [InvitationController::class, 'accept'])->where('invitation', FriendlyUrl::PATTERN)->middleware('throttle:8,1')->name('invitation.accept');
Route::post('/login', [SessionController::class, 'store'])->middleware('throttle:login')->name('login.store');
Route::get('/login/otp', [EmailOtpController::class, 'show'])->name('login.otp');
Route::post('/login/otp', [EmailOtpController::class, 'verify'])->middleware('throttle:otp')->name('login.otp.verify');
Route::post('/login/otp/resend', [EmailOtpController::class, 'resend'])->middleware('throttle:otp-resend')->name('login.otp.resend');
Route::get('/forgot-password', [PasswordController::class, 'create'])->name('password.request');
Route::post('/forgot-password', [PasswordController::class, 'store'])->middleware('throttle:reset')->name('password.email');
Route::get('/reset-password/{token}', [PasswordController::class, 'edit'])->name('password.reset');
Route::post('/reset-password', [PasswordController::class, 'update'])->middleware('throttle:reset')->name('password.update');

Route::middleware('panel.auth')->group(function () use ($withAccountSecurity) {
    Route::post('/logout', [SessionController::class, 'destroy'])->name('logout');
    Route::get('/verify-email', [VerificationController::class, 'show'])->name('verification.notice');
    Route::post('/verify-email', [VerificationController::class, 'store'])->middleware('throttle:verification')->name('verification.send');
    Route::get('/email/verify/{publicId}/{hash}', [VerificationController::class, 'verify'])->middleware('signed')->name('verification.verify');
    Route::middleware('panel.verified')->group(function () use ($withAccountSecurity) {
        if (! $withAccountSecurity) {
            return;
        }
        Route::get('/account/security', [SecurityController::class, 'show'])->name('account.security');
        Route::get('/security', [SecurityController::class, 'show'])->name('security');
        Route::get('/account/confirm-access', [PasswordController::class, 'confirmation'])->name('account.password.confirm');
        Route::get('/confirm-access', [PasswordController::class, 'confirmation'])->name('password.confirm');
        Route::post('/confirm-access', [PasswordController::class, 'confirm'])->middleware('throttle:confirm-access')->name('password.confirm.store');
        Route::delete('/security/sessions', [PasswordController::class, 'revoke'])->middleware('panel.recent:strict')->name('sessions.revoke');
    });
});
