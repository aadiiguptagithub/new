<?php

namespace App\Http\Controllers\Workspace\WhatsApp;

use App\Domain\Identity\Permission;
use App\Domain\WhatsApp\BackgroundWork;
use App\Domain\WhatsApp\ChatAccess;
use App\Domain\WhatsApp\Viewer;
use App\Domain\WhatsApp\WhatsAppModule;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** Every WhatsApp page and API action starts with enter(): the module has to be on and the role has to fit. */
abstract class WhatsAppController extends Controller
{
    protected function enter(Request $request, Permission $permission): Viewer
    {
        abort_unless(WhatsAppModule::enabled(), 404);
        Gate::authorize($permission->value);
        $membership = $request->attributes->get('membership');
        abort_if($membership === null, 403);
        // Hosting without a cron job still sends campaigns and fetches files while someone has the module open.
        BackgroundWork::afterResponse();

        return new Viewer((int) $request->user()->getAuthIdentifier(), (int) $membership->membership_id, Gate::allows(Permission::ViewAllLeads->value));
    }

    /** Chats are also open to the BOQ team and site visitors, for the clients they work for. */
    protected function enterChats(Request $request): Viewer
    {
        if (Gate::allows(Permission::EditLeads->value)) {
            return $this->enter($request, Permission::EditLeads);
        }
        abort_unless(WhatsAppModule::enabled(), 404);
        $membership = $request->attributes->get('membership');
        $viewer = $membership === null ? null : app(ChatAccess::class)->viewer($membership, (int) $request->user()->getAuthIdentifier());
        abort_if($viewer === null, 403);
        BackgroundWork::afterResponse();

        return $viewer;
    }

    /** @return list<string|int> */
    protected function requestKey(): array
    {
        return ['required', 'uuid'];
    }
}
