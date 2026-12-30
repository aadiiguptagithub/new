<?php

namespace App\Infrastructure;

use App\Domain\Identity\Panel;
use App\Domain\Tenancy\Actions\AvailableMemberships;
use App\Http\PanelResolver;
use App\Models\User;
use Illuminate\Session\DatabaseSessionHandler;

class PanelDatabaseSessionHandler extends DatabaseSessionHandler
{
    public function write($sessionId, $data): bool
    {
        $request = request();
        if ($this->exists
            && $request->isMethodSafe()
            && $request->hasSession()
            && $request->attributes->has('session_initial_snapshot')) {
            $isPrefetch = $request->headers->get('X-Panel-Prefetch') === '1' || $request->headers->get('Purpose') === 'prefetch';
            $current = $request->session()->all();
            if ($isPrefetch) {
                unset($current['_previous']);
            }
            if ($request->attributes->get('session_initial_snapshot') === serialize($current)) {
                return true;
            }
        }

        return parent::write($sessionId, $data);
    }

    protected function getDefaultPayload($data): array
    {
        $request = request();
        if (PanelResolver::area($request) === 'website') {
            return [...parent::getDefaultPayload($data), 'panel' => 'website', 'user_id' => null, 'tenant_id' => null, 'membership_id' => null];
        }
        $panel = PanelResolver::forRequest($request);
        $membership = $request->attributes->get('membership');
        if ($membership === null && $panel === Panel::Workspace && $request->hasSession()) {
            $session = $request->session();
            $tenantId = $session->get('tenant_id');
            $account = $request->user();
            if (is_int($tenantId) && $account instanceof User && $session->get('security_version') === $account->security_version) {
                $membership = app(AvailableMemberships::class)->selected($account, $tenantId);
            }
        }

        return [...parent::getDefaultPayload($data), 'panel' => $panel->value, 'tenant_id' => $membership?->tenant_id, 'membership_id' => $membership?->membership_id];
    }

    protected function getQuery()
    {
        $request = request();
        $panel = PanelResolver::area($request) === 'website' ? 'website' : PanelResolver::forRequest($request)->value;

        return parent::getQuery()->where('panel', $panel);
    }
}
