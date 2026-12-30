<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use Illuminate\Auth\Events\Verified;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class VerificationController extends Controller
{
    public function show(Request $request): View
    {
        return view('auth.verify-email', ['panel' => PanelResolver::forRequest($request)]);
    }

    public function store(Request $request): RedirectResponse
    {
        if (! $request->user()->hasVerifiedEmail()) {
            $request->user()->sendEmailVerificationNotification();
        }

        return back()->with('status', 'If verification is required, a link will be sent to your account email.');
    }

    public function verify(Request $request, string $publicId, string $hash): RedirectResponse
    {
        $account = $request->user();
        abort_unless(hash_equals($account->public_id, $publicId) && hash_equals(sha1($account->getEmailForVerification()), $hash), 403);
        abort_if($account->hasVerifiedEmail(), 403, 'This verification link has already been used.');
        $account->markEmailAsVerified();
        event(new Verified($account));
        $request->session()->regenerate();

        return redirect(PanelResolver::path($request, '/'));
    }
}
