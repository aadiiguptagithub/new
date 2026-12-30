<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\PlatformSessions;
use App\Domain\Identity\Actions\SecurityEvent;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PlatformDeviceController extends Controller
{
    private function checkPending(Request $request): void
    {
        abort_unless($request->session()->get('platform_waiting') && ! $request->session()->has('platform_device'), 403);
    }

    public function choose(Request $request, PlatformSessions $sessions): View|RedirectResponse
    {
        $this->checkPending($request);
        if ($sessions->admit($request, $request->user())) {
            return redirect()->route('platform.home');
        }

        return view('auth.choose-device', ['panel' => $request->user()->panel(), 'devices' => $sessions->devices($request->user())]);
    }

    public function replace(Request $request, PlatformSessions $sessions): RedirectResponse
    {
        $this->checkPending($request);
        $data = $request->validate(['device' => ['required', 'ulid']]);
        if (! $sessions->admit($request, $request->user(), $data['device'])) {
            return redirect()->route('platform.devices.choose')->withErrors(['device' => 'The session list changed. Please choose again.']);
        }

        return redirect()->route('platform.home')->with('status', 'Selected session signed out.');
    }

    public function destroy(Request $request, PlatformSessions $sessions): RedirectResponse
    {
        $data = $request->validate(['device' => ['required', 'ulid']]);
        abort_if($request->session()->get('platform_device') === $data['device'], 403);
        $recent = now()->subMinutes(5)->timestamp;
        if ($request->session()->get('password_confirmed_at') < $recent) {
            return redirect()->route('platform.password.confirm')->with('status', 'Confirm access, then select the device again.');
        }
        abort_unless($sessions->remove($request->user(), $data['device']), 404);
        SecurityEvent::record($request->user(), 'session.revoked');

        return redirect()->route('platform.security')->with('status', 'Device signed out.');
    }
}
