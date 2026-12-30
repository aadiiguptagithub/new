<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Identity\Actions\PlatformSessions;
use App\Domain\Identity\Models\PlatformUser;
use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use Illuminate\Http\Request;
use Illuminate\View\View;

class SecurityController extends Controller
{
    public function show(Request $request): View
    {
        $account = $request->user();

        return view('auth.security', [
            'panel' => PanelResolver::forRequest($request),
            'account' => $account,
            'devices' => $account instanceof PlatformUser ? app(PlatformSessions::class)->devices($account) : collect(),
        ]);
    }
}
