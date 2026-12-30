<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\SiteVisitWorkflow;
use App\Domain\Crm\VisitTrail;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SiteVisitLocationController extends Controller
{
    /** The phone of the visitor on a visit reporting where it is, every five minutes from Start to Final Submit. */
    public function store(Request $request, string $lead, string $task, SiteVisitWorkflow $workflow, VisitTrail $trail): JsonResponse
    {
        $point = $request->validate([
            'gps_lat' => ['required', 'numeric', 'between:-90,90'],
            'gps_lng' => ['required', 'numeric', 'between:-180,180'],
            'gps_accuracy' => ['nullable', 'numeric', 'min:0', 'max:100000'],
            'tenant_id' => ['prohibited'],
        ]);
        // The visit row is locked, so two requests arriving together cannot both be stored.
        $result = DB::transaction(function () use ($request, $lead, $task, $workflow, $trail, $point): array {
            [, $visit] = $workflow->task($lead, $task);

            return $trail->report($visit, $request->attributes->get('membership'), [
                'lat' => $point['gps_lat'], 'lng' => $point['gps_lng'],
                'accuracy_m' => isset($point['gps_accuracy']) ? (int) round((float) $point['gps_accuracy']) : null,
            ]);
        }, 3);

        return response()->json($result, $result['active'] ? 200 : 409);
    }

    /** The path of one visit, for whoever assigns or reviews visits and for the visitor on it. */
    public function path(Request $request, string $lead, string $task, SiteVisitWorkflow $workflow, VisitTrail $trail): JsonResponse
    {
        $visit = $workflow->visit($lead, $task);
        abort_unless($trail->canWatch($request->attributes->get('membership'), $visit), 403);

        return response()->json($trail->path($visit));
    }

    /** Every visit that is on right now, for whoever assigns or reviews visits. */
    public function live(Request $request, VisitTrail $trail): JsonResponse
    {
        abort_unless($trail->watchesAll($request->attributes->get('membership')), 403);

        return response()->json(['visits' => $trail->live(), 'stale_after' => VisitTrail::STALE_SECONDS]);
    }
}
