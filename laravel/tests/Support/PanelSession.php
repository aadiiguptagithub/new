<?php

namespace Tests\Support;

use App\Domain\Identity\Models\Account;
use App\Domain\Tenancy\Actions\WorkspaceDeviceToken;
use Illuminate\Support\Facades\DB;

trait PanelSession
{
    // Public forms and the workspace run in separate HTTP requests in a browser.
    protected function resumeWorkspaceRequests(): void
    {
        $this->flushHeaders();
        app('auth')->forgetGuards();
    }

    protected function signIntoPanel(Account $account, string $password = 'acceptance-test-passphrase'): string
    {
        $host = $account->panel()->value === 'platform' ? 'admin.atelier.test' : 'app.atelier.test';
        $cookie = $account->panel()->cookie();
        $response = $this->post('http://'.$host.'/login', ['email' => $account->email, 'password' => $password]);
        $response->assertRedirect();
        $this->withCookie($cookie, $response->getCookie($cookie)->getValue());
        if (str_ends_with((string) $response->headers->get('Location'), '/login/workspace-token')) {
            $response = $this->post('http://'.$host.'/login/workspace-token', ['workspace_token' => $this->workspaceTokenFor($account)]);
            $response->assertRedirect();
            $this->withCookie($cookie, $response->getCookie($cookie)->getValue());
        }

        return $response->getCookie($cookie)->getValue();
    }

    protected function workspaceTokenFor(Account $account): string
    {
        $tenantId = (int) DB::table('memberships as m')->join('tenants as t', 't.id', '=', 'm.tenant_id')
            ->where('m.user_id', $account->id)->where('m.status', 'active')->where('t.status', 'active')
            ->orderBy('m.id')->value('m.tenant_id');

        return app(WorkspaceDeviceToken::class)->ensureTenantToken($tenantId)['token'];
    }
}
