<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

class WorkspaceSettingsController extends Controller
{
    public function edit(Request $request, WorkspaceSettings $settings): View|JsonResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $values = $settings->read();

        return $request->expectsJson() ? response()->json($values) : view('workspace.settings', ['panel' => Panel::Workspace, 'account' => $request->user(), 'settings' => $values]);
    }

    public function update(Request $request, WorkspaceSettings $settings): RedirectResponse|JsonResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $input = $request->except(['_token', '_method']);
        foreach (['project_types', 'property_types'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = array_values(array_filter(array_map('trim', preg_split('/\r?\n/', $input[$field]))));
            }
        }
        $settings->save($request->user(), $input);

        return $request->expectsJson() ? response()->json(['saved' => true]) : redirect()->route('workspace.settings.edit')->with('status', 'Workspace defaults saved. Existing calculations and quotations remain unchanged.');
    }

    public function export(WorkspaceSettings $settings): JsonResponse
    {
        Gate::authorize(Permission::ManageCompany->value);

        return response()->json(['schema' => 1, 'workspace_settings' => $settings->read()], 200, ['Content-Disposition' => 'attachment; filename="workspace-settings.json"', 'Cache-Control' => 'private, no-store']);
    }
}
