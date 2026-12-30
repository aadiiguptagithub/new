<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\LeadForms;
use App\Domain\Crm\LeadFormSchema;
use App\Domain\Crm\WidgetDesigns;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\TenantContext;
use App\Support\FriendlyUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

final class WidgetStudioController
{
    public function index(Request $request, LeadForms $forms, TenantContext $context): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $filters = $request->validate([
            'form' => ['nullable', 'string', 'regex:/\A'.FriendlyUrl::PATTERN.'\z/'],
            'design' => ['nullable', 'string', Rule::in(WidgetDesigns::keys())],
        ]);
        $widgets = $forms->owned()->where('form.kind', 'lead');
        $form = isset($filters['form'])
            ? FriendlyUrl::where(clone $widgets, $filters['form'], 'form')->firstOrFail()
            : null;
        $appearance = $form?->appearance === null ? [] : json_decode($form->appearance, true, flags: JSON_THROW_ON_ERROR);
        $designKey = $filters['design'] ?? ($form === null ? WidgetDesigns::DEFAULT : WidgetDesigns::resolve(
            $appearance['design'] ?? null,
            $appearance['layout'] ?? null,
            $appearance['accent'] ?? null,
            $form->theme ?? null
        ));

        $widget = ['design' => $designKey, 'badge' => WidgetDesigns::all()[$designKey]['badge']] + WidgetDesigns::form($form ?? self::sample());
        $savedPalettes = WidgetDesigns::tenantPalettes($context->id());

        return view('workspace.live.widget-studio', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'form' => $form,
            'appearance' => $appearance,
            'designs' => WidgetDesigns::all(),
            'designKey' => $designKey,
            'widget' => $widget,
            'previewTypes' => [
                'single' => ['steps' => []] + $widget,
                'wizard' => ['steps' => LeadFormSchema::wizard($widget['fields'], ['type' => 'wizard'] + $appearance)] + $widget,
            ],
            'colorSlots' => WidgetDesigns::colorSlots(),
            'savedPalettes' => $savedPalettes,
            'resolvedPalettes' => WidgetDesigns::resolvedPalettes($savedPalettes),
        ]);
    }

    /** The form in the preview when the studio looks at the designs without choosing one of its forms. */
    private static function sample(): object
    {
        return (object) [
            'title' => 'Full Home Interior Consultation',
            'theme' => null,
            'appearance' => json_encode(['intro' => 'Share your floor plan & spaces — our interior team will prepare a room-wise BOQ estimate.'], JSON_THROW_ON_ERROR),
            'fields' => json_encode([
                ['key' => 'field_1', 'label' => 'Property type', 'type' => 'select', 'required' => true, 'options' => ['2BHK Apartment', '3BHK Apartment', 'Villa', 'Office']],
                ['key' => 'field_2', 'label' => 'Estimated budget', 'type' => 'select', 'required' => true, 'options' => ['₹6–12 Lakh', '₹12–25 Lakh', '₹25 Lakh+']],
                ['key' => 'field_3', 'label' => 'Spaces & requirements', 'type' => 'textarea', 'required' => false, 'options' => []],
            ], JSON_THROW_ON_ERROR),
        ];
    }

    public function palettesCss(TenantContext $context): Response
    {
        Gate::authorize(Permission::EditLeads->value);
        $css = WidgetDesigns::renderCss(WidgetDesigns::tenantPalettes($context->id()));

        return response($css, 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
        ]);
    }

    public function saveColors(Request $request, TenantContext $context): JsonResponse|RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $input = $request->validate([
            'design' => ['required', 'string', Rule::in(WidgetDesigns::keys())],
            'reset' => ['nullable', 'boolean'],
            'colors' => ['nullable', 'array', 'max:16'],
            'colors.*' => ['required', 'string', 'regex:/\A#[0-9a-fA-F]{6}\z/'],
            'tenant_id' => ['prohibited'],
        ]);

        $design = $input['design'];
        $isReset = $request->boolean('reset');

        $saved = DB::transaction(function () use ($context, $design, $isReset, $input): array {
            $tenant = DB::table('tenants')
                ->where('id', $context->id())
                ->where('status', 'active')
                ->lockForUpdate()
                ->firstOrFail();

            $current = is_string($tenant->widget_design_palettes ?? null) && $tenant->widget_design_palettes !== ''
                ? (json_decode($tenant->widget_design_palettes, true) ?: [])
                : [];
            $palettes = WidgetDesigns::sanitizePalettes(is_array($current) ? $current : []);

            if ($isReset) {
                unset($palettes[$design]);
            } else {
                $sanitized = WidgetDesigns::sanitizePalettes([$design => $input['colors'] ?? []]);
                if (isset($sanitized[$design]) && $sanitized[$design] !== []) {
                    $palettes[$design] = array_replace($palettes[$design] ?? [], $sanitized[$design]);
                }
            }

            DB::table('tenants')
                ->where('id', $context->id())
                ->update([
                    'widget_design_palettes' => $palettes === [] ? null : json_encode($palettes, JSON_THROW_ON_ERROR),
                    'updated_at' => now(),
                ]);

            return $palettes;
        }, 3);

        $resolved = WidgetDesigns::resolvedPalettes($saved);
        $designName = WidgetDesigns::all()[$design]['name'];
        $message = $isReset ? "Default colors restored for {$designName}." : "Colors saved for {$designName}.";

        if ($request->expectsJson()) {
            return response()->json([
                'saved' => true,
                'reset' => $isReset,
                'design' => $design,
                'message' => $message,
                'colors' => $resolved[$design],
            ]);
        }

        return redirect()
            ->route('workspace.widget-studio.index', ['design' => $design])
            ->with('status', $message);
    }

    public function publish(Request $request, LeadForms $forms, LeadFormSchema $schema, string $form): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $input = $request->validate([
            'revision' => ['required', 'integer', 'between:1,65000'],
            'design' => ['nullable', 'string', Rule::in(WidgetDesigns::acceptedInputKeys())],
            'theme' => ['nullable', 'in:orange,light'],
            'accent' => ['nullable', 'in:orange,navy,emerald,indigo'],
            'layout' => ['nullable', Rule::in(WidgetDesigns::acceptedInputKeys())],
            'font' => ['required', 'in:outfit,system'],
            'trigger_mode' => ['nullable', 'in:button,floating,timer'],
            'trigger_label' => ['nullable', 'string', 'max:60'],
            'origins' => ['nullable', 'string', 'max:3000'],
            'intro' => ['nullable', 'string', 'max:240'],
            'button' => ['required', 'string', 'max:60'],
            'success' => ['required', 'string', 'max:240'],
            'tenant_id' => ['prohibited'],
        ]);

        $record = FriendlyUrl::where($forms->owned()->where('form.kind', 'lead'), $form, 'form')->firstOrFail();
        $existingAppearance = $record->appearance === null ? [] : json_decode($record->appearance, true, flags: JSON_THROW_ON_ERROR);

        $chosenDesign = isset($input['design']) && array_key_exists($input['design'], WidgetDesigns::all())
            ? $input['design']
            : (isset($input['layout']) && array_key_exists($input['layout'], WidgetDesigns::all()) && ! in_array($input['layout'], ['minimal', 'split'], true)
                ? $input['layout']
                : null);

        $designMeta = $chosenDesign !== null ? WidgetDesigns::all()[$chosenDesign] : null;
        $theme = $input['theme'] ?? $designMeta['theme'] ?? $record->theme ?? 'orange';
        $accent = $input['accent'] ?? $designMeta['accent'] ?? ($existingAppearance['accent'] ?? 'orange');
        $layout = isset($input['layout']) && in_array($input['layout'], ['card', 'minimal', 'split'], true)
            ? $input['layout']
            : ($designMeta['layout'] ?? ($existingAppearance['layout'] ?? 'card'));

        $resolvedDesign = $chosenDesign ?? WidgetDesigns::resolve(null, $layout, $accent, $theme);

        $updatedAppearance = array_replace($existingAppearance, [
            'design' => $resolvedDesign,
            'accent' => $accent,
            'layout' => $layout,
            'font' => $input['font'],
            'intro' => $input['intro'] ?? '',
            'button' => $input['button'],
            'success' => $input['success'],
            'trigger_mode' => $input['trigger_mode'] ?? ($existingAppearance['trigger_mode'] ?? 'button'),
            'trigger_label' => trim((string) ($input['trigger_label'] ?? '')) !== ''
                ? trim((string) $input['trigger_label'])
                : $input['button'],
        ]);

        $origins = array_key_exists('origins', $input)
            ? $schema->origins($input['origins'])
            : json_decode($record->origins, true, flags: JSON_THROW_ON_ERROR);

        $forms->publish([
            'kind' => 'lead',
            'title' => $record->title,
            'fields' => json_decode($record->fields, true, flags: JSON_THROW_ON_ERROR),
            'origins' => $origins,
            'theme' => $theme,
            'pixel_id' => $record->pixel_id,
            'appearance' => $updatedAppearance,
        ], $record->public_id, (int) $input['revision']);

        if ($request->routeIs('workspace.widget-studio.publish.legacy')) {
            return redirect()->route('workspace.widget-studio.legacy', ['form' => $form])->with('status', 'Widget design published.');
        }

        return redirect()->route('workspace.widget-studio.index', ['form' => FriendlyUrl::id($record->public_id, $record->title)])
            ->with('status', 'Popup widget design published.');
    }
}
