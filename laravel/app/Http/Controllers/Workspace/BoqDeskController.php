<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqDesk;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/** Whoever runs the BOQ desk gives a lead's BOQ to a BOQ Maker, or takes it back. */
final class BoqDeskController extends Controller
{
    public function assign(Request $request, string $lead, BoqDesk $desk): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::LeadBoq->value);
        $data = $request->validate([
            'maker' => ['nullable', 'ulid'],
            'back' => ['nullable', 'in:list,lead'],
            'tenant_id' => ['prohibited'],
        ]);
        $record = FriendlyUrl::where(DB::table('leads')->where('tenant_id', $request->attributes->get('membership')->tenant_id), $lead)
            ->firstOrFail(['public_id', 'url_reference', 'name']);
        $maker = $desk->assign($record->public_id, $data['maker'] ?? null, $request->user()->id);
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            return response()->json(['maker' => $maker]);
        }
        $notice = $maker === null ? 'BOQ taken back. '.$record->name.' is waiting for a BOQ Maker.' : 'BOQ for '.$record->name.' given to '.$maker.'.';

        return (($data['back'] ?? 'list') === 'lead'
            ? redirect()->route('workspace.boq.lead', $record->url_reference ?? $record->public_id)
            : redirect()->to($this->list()))->with('status', $notice);
    }

    /** The BOQ Builder list with the search and filters it was used with. */
    private function list(): string
    {
        $list = route('workspace.boq.index');
        $previous = url()->previous($list);

        return Str::before($previous, '?') === $list ? $previous : $list;
    }
}
