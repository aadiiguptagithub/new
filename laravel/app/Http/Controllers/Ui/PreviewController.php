<?php

namespace App\Http\Controllers\Ui;

use App\Domain\Boq\BoqWorkspace;
use App\Domain\Identity\Panel;
use App\Http\Controllers\Controller;
use App\Http\PanelResolver;
use App\Support\UiCatalogue;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PreviewController extends Controller
{
    public function __invoke(Request $request, string $screen, UiCatalogue $catalogue): RedirectResponse
    {
        $panel = PanelResolver::forRequest($request);
        $definition = $catalogue->screens($panel)[$screen] ?? null;
        abort_if($definition === null, 404);
        $role = $panel === Panel::Workspace ? $request->attributes->get('membership')->role : $request->user()->role;
        abort_unless($catalogue->allowed($panel, $role, $definition), 403);
        if ($panel === Panel::Workspace && $screen === 'boq') {
            $scope = app(BoqWorkspace::class)->activeScope($request->attributes->get('active_project')?->lead_id);

            return $scope === null ? redirect()->route('workspace.boq.index') : redirect()->route('workspace.boq.show', $scope->url_reference ?? $scope->public_id);
        }

        [$route, $parameters] = $catalogue->destination($panel, $role, $screen);

        return redirect()->route($route, $parameters);
    }
}
