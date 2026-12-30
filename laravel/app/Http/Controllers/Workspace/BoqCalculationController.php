<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Boq\BoqCalculations;
use App\Domain\Boq\BoqTemplateService;
use App\Domain\Boq\MeasurementRefused;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Identity\Panel;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\BoqCalculationRequest;
use App\Support\FriendlyUrl;
use App\Support\PerPage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BoqCalculationController extends Controller
{
    public function __construct(private BoqCalculations $calculations, private BoqTemplateService $templates) {}

    public function show(Request $request, string $template, string $line): View|JsonResponse
    {
        Gate::authorize('viewAny', BoqCategory::class);
        $request->validate(['page' => ['nullable', 'integer', 'between:1,10000']]);
        $scope = $this->templates->document($template);
        $item = $this->calculations->line($scope, $line);
        $history = $this->calculations->history($scope, $item)->orderByDesc('version')->paginate(PerPage::resolve(20, $request))->through(fn ($row) => $this->calculations->present($row));
        $latest = $item->current_calculation_id === null ? null : $this->calculations->history($scope, $item)->where('id', $item->current_calculation_id)->firstOrFail();
        $current = $latest === null ? null : $this->calculations->present($latest);
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            return response()->json(['scope' => $scope->public_id, 'line' => $item->public_id, 'revision' => $scope->revision, 'current' => $current, 'history' => $history]);
        }

        return view('workspace.boq.calculation', ['panel' => Panel::Workspace, 'account' => $request->user(), 'scope' => $scope, 'item' => $item,
            'rate' => $this->calculations->rate($item), 'current' => $current, 'history' => $history, 'workspaceDefaults' => app(WorkspaceSettings::class)->read()['values'],
            'canEdit' => Gate::allows('create', BoqCategory::class) && $scope->status === 'active']);
    }

    public function save(BoqCalculationRequest $request, string $template, string $line): JsonResponse|RedirectResponse
    {
        try {
            $result = $this->calculations->save($request->user(), $template, $line, $request->validated());
        } catch (\DomainException $error) {
            throw ValidationException::withMessages([$error instanceof MeasurementRefused ? $error->field : 'measurement' => $error->getMessage()])
                ->redirectTo($this->calculationRoute($template, $line));
        }
        if ($request->expectsJson() || $request->routeIs('workspace.api.*')) {
            return response()->json($result, 201);
        }

        return redirect()->to($this->calculationRoute($template, $line))->with('status', 'Immutable calculation version saved.');
    }

    private function calculationRoute(string $template, string $line): string
    {
        $scope = $this->templates->document($template);
        $item = $this->calculations->line($scope, $line);
        $rate = $this->calculations->rate($item);
        $scopeSlug = FriendlyUrl::ref($scope->url_reference ?? null, $scope->public_id, $scope->name);
        $lineSlug = FriendlyUrl::id($item->public_id, $rate->name);

        return $scope->kind === 'scope'
            ? route('workspace.boq.calculations.show', [$scopeSlug, $lineSlug])
            : route('workspace.calculations.show', [$scopeSlug, $lineSlug]);
    }
}
