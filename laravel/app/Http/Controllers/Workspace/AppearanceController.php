<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Crm\StudioImages;
use App\Domain\Crm\WorkspaceSettings;
use App\Domain\Identity\Panel;
use App\Domain\Identity\Permission;
use App\Domain\Tenancy\Actions\SaveClientTheme;
use App\Domain\Tenancy\ClientTheme;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use App\Providers\AppServiceProvider;
use App\Support\LogoOnDark;
use App\Support\ThemeColor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class AppearanceController extends Controller
{
    public function edit(Request $request, TenantContext $context, WorkspaceSettings $settings, StudioImages $images): View
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenant = Tenant::query()->findOrFail($context->id());
        $vals = $settings->read()['values'];
        $logoPath = (string) ($vals['brand_logo_path'] ?? '');
        $hasCustomLogo = $logoPath !== '' && Storage::disk('local')->exists($logoPath);
        $logoUrl = $hasCustomLogo
            ? route('workspace.appearance.logo', ['v' => (int) ($vals['brand_logo_v'] ?? 1), 'transparent' => str_starts_with(basename($logoPath), 'logo-alpha-') ? 1 : null])
            : AppServiceProvider::defaultStudioLogo();
        $faviconPath = (string) ($vals['brand_favicon_path'] ?? '');
        $hasCustomFavicon = $faviconPath !== '' && Storage::disk('local')->exists($faviconPath);
        $faviconUrl = $hasCustomFavicon
            ? route('workspace.appearance.favicon', ['v' => (int) ($vals['brand_favicon_v'] ?? 1)])
            : null;
        $browserTitle = trim((string) ($vals['browser_title'] ?? ''));

        if (ClientTheme::fromStored($tenant->ui_theme)->isDark() && str_contains($logoUrl, 'transparent=1')) {
            $logoUrl .= '&tone=light';
        }

        return view('workspace.appearance', [
            'panel' => Panel::Workspace,
            'account' => $request->user(),
            'themes' => ClientTheme::cases(),
            'currentTheme' => ClientTheme::fromStored($tenant->ui_theme),
            'customColor' => ThemeColor::normalise($tenant->ui_theme_color) ?? ClientTheme::DEFAULT_CUSTOM_COLOR,
            'logoUrl' => $logoUrl,
            'hasCustomLogo' => $hasCustomLogo,
            'faviconUrl' => $faviconUrl,
            'hasCustomFavicon' => $hasCustomFavicon,
            'browserTitle' => $browserTitle,
            'documentImages' => collect(StudioImages::KINDS)->map(fn (array $kind, string $key): array => $kind + ['image' => $images->dataUri($tenant->id, $key, $vals)])->all(),
        ]);
    }

    public function update(Request $request, SaveClientTheme $save): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $data = $request->validate([
            'theme' => ['required', Rule::enum(ClientTheme::class)],
            'custom_color' => ['nullable', 'required_if:theme,'.ClientTheme::Custom->value, 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'tenant' => ['prohibited'],
            'tenant_id' => ['prohibited'],
        ], ['custom_color.*' => 'Pick a colour with the colour picker.']);

        $theme = ClientTheme::from($data['theme']);
        $picked = ThemeColor::normalise($data['custom_color'] ?? null);
        // White text sits on the colour, so a very light pick is darkened until it is readable.
        $color = $picked !== null ? ThemeColor::readable($picked) : null;
        $save->handle($theme, $color);

        return redirect()->route('workspace.appearance.edit')->with('status', $theme === ClientTheme::Custom && $color !== $picked
            ? 'Workspace theme saved. Your colour was darkened a little so white button text stays readable.'
            : 'Workspace theme saved.');
    }

    /**
     * The stylesheet that hands a studio's custom colour to the theme. It depends only on the
     * colour in the address, so the browser may keep it for good.
     */
    public function themeCss(string $hex): Response
    {
        return response('body[data-panel]{--theme-custom:#'.$hex.'}', 200, [
            'Content-Type' => 'text/css; charset=UTF-8',
            'Cache-Control' => 'private, max-age=31536000, immutable',
        ]);
    }

    public function uploadLogo(Request $request, TenantContext $context, WorkspaceSettings $settings): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $request->validate([
            'logo' => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'tenant_id' => ['prohibited'],
        ]);

        $file = $request->file('logo');
        if ($file === null || ! $file->isValid() || @getimagesize((string) $file->getRealPath()) === false) {
            throw ValidationException::withMessages(['logo' => 'Upload a valid PNG, JPG, or WebP image file.']);
        }

        $tenantId = $context->id();
        $disk = Storage::disk('local');
        $priorPath = (string) ($settings->read(fresh: true)['values']['brand_logo_path'] ?? '');

        $ext = strtolower($file->extension() ?: 'png');
        if (! in_array($ext, ['png', 'jpg', 'jpeg', 'webp'], true)) {
            $ext = 'png';
        }
        $header = $ext === 'png' ? file_get_contents((string) $file->getRealPath(), length: 26) : false;
        $hasAlpha = is_string($header) && strlen($header) === 26 && in_array(ord($header[25]), [4, 6], true);
        $relativePath = 'workspace-logos/'.$tenantId.'/'.($hasAlpha ? 'logo-alpha-' : 'logo-').time().'-'.Str::lower(Str::random(8)).'.'.$ext;
        $disk->putFileAs('workspace-logos/'.$tenantId, $file, basename($relativePath));

        try {
            $settings->saveBrandLogo($request->user(), $relativePath);
        } catch (\Throwable $e) {
            if ($disk->exists($relativePath)) {
                $disk->delete($relativePath);
            }
            throw $e;
        }

        if ($priorPath !== '' && $priorPath !== $relativePath && str_starts_with($priorPath, 'workspace-logos/'.$tenantId.'/') && $disk->exists($priorPath)) {
            $disk->delete($priorPath);
        }

        return redirect()->route('workspace.appearance.edit')->with('status', 'Studio brand logo updated.');
    }

    public function removeLogo(Request $request, TenantContext $context, WorkspaceSettings $settings): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        $disk = Storage::disk('local');
        $priorPath = (string) ($settings->read(fresh: true)['values']['brand_logo_path'] ?? '');

        $settings->removeBrandLogo($request->user());

        if ($priorPath !== '' && str_starts_with($priorPath, 'workspace-logos/'.$tenantId.'/') && $disk->exists($priorPath)) {
            $disk->delete($priorPath);
        }

        return redirect()->route('workspace.appearance.edit')->with('status', 'Custom logo removed. Default brand logo restored.');
    }

    public function serveLogo(TenantContext $context, WorkspaceSettings $settings): BinaryFileResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        $tenantId = $context->id();
        $logoPath = (string) ($settings->read()['values']['brand_logo_path'] ?? '');
        $prefix = 'workspace-logos/'.$tenantId.'/';
        $disk = Storage::disk('local');

        // SEC-07: Strict filename regex + realpath containment within the tenant's workspace-logos directory
        $filename = str_starts_with($logoPath, $prefix) ? substr($logoPath, strlen($prefix)) : '';
        abort_unless(
            $filename !== ''
            && preg_match('/\A[A-Za-z0-9._-]+\.(?:png|jpe?g|webp)\z/i', $filename) === 1
            && $disk->exists($logoPath),
            404
        );

        $tenantDir = realpath($disk->path($prefix));
        $fullPath = realpath($disk->path($logoPath));
        abort_unless(
            is_string($tenantDir)
            && is_string($fullPath)
            && str_starts_with($fullPath, $tenantDir.DIRECTORY_SEPARATOR)
            && is_file($fullPath),
            404
        );

        if (request()->query('tone') === 'light') {
            $fullPath = LogoOnDark::file($fullPath) ?? $fullPath;
        }
        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };

        return response()->file($fullPath, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function uploadFavicon(Request $request, TenantContext $context, WorkspaceSettings $settings): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $request->validate([
            'favicon' => ['required', 'file', 'mimes:png,ico,jpg,jpeg,webp', 'max:512'],
            'tenant_id' => ['prohibited'],
        ]);

        $file = $request->file('favicon');
        $realPath = $file !== null ? (string) $file->getRealPath() : '';
        if ($file === null || ! $file->isValid() || $realPath === '' || ! $this->isValidFaviconFile($realPath)) {
            throw ValidationException::withMessages(['favicon' => 'Upload a valid PNG, ICO, JPG, or WebP icon file (max 512 KB).']);
        }

        $tenantId = $context->id();
        $disk = Storage::disk('local');
        $priorPath = (string) ($settings->read(fresh: true)['values']['brand_favicon_path'] ?? '');

        $ext = strtolower($file->extension() ?: pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION) ?: 'png');
        if (! in_array($ext, ['png', 'ico', 'jpg', 'jpeg', 'webp'], true)) {
            $ext = 'png';
        }
        $relativePath = 'workspace-favicons/'.$tenantId.'/favicon-'.time().'-'.Str::lower(Str::random(8)).'.'.$ext;
        $disk->putFileAs('workspace-favicons/'.$tenantId, $file, basename($relativePath));

        try {
            $settings->saveBrandFavicon($request->user(), $relativePath);
        } catch (\Throwable $e) {
            if ($disk->exists($relativePath)) {
                $disk->delete($relativePath);
            }
            throw $e;
        }

        if ($priorPath !== '' && $priorPath !== $relativePath && str_starts_with($priorPath, 'workspace-favicons/'.$tenantId.'/') && $disk->exists($priorPath)) {
            $disk->delete($priorPath);
        }

        return redirect()->route('workspace.appearance.edit')->with('status', 'Workspace favicon updated.');
    }

    public function removeFavicon(Request $request, TenantContext $context, WorkspaceSettings $settings): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $tenantId = $context->id();
        $disk = Storage::disk('local');
        $priorPath = (string) ($settings->read(fresh: true)['values']['brand_favicon_path'] ?? '');

        $settings->removeBrandFavicon($request->user());

        if ($priorPath !== '' && str_starts_with($priorPath, 'workspace-favicons/'.$tenantId.'/') && $disk->exists($priorPath)) {
            $disk->delete($priorPath);
        }

        return redirect()->route('workspace.appearance.edit')->with('status', 'Custom favicon removed. Default favicon restored.');
    }

    public function updateBrowserTitle(Request $request, WorkspaceSettings $settings): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $data = $request->validate([
            'browser_title' => ['nullable', 'string', 'max:60'],
            'tenant_id' => ['prohibited'],
        ]);

        $settings->saveBrowserTitle($request->user(), (string) ($data['browser_title'] ?? ''));

        return redirect()->route('workspace.appearance.edit')->with('status', 'Workspace browser tab title updated.');
    }

    public function serveFavicon(TenantContext $context, WorkspaceSettings $settings): BinaryFileResponse
    {
        Gate::authorize(Permission::ReadWorkspace->value);
        $tenantId = $context->id();
        $faviconPath = (string) ($settings->read()['values']['brand_favicon_path'] ?? '');
        $prefix = 'workspace-favicons/'.$tenantId.'/';
        $disk = Storage::disk('local');

        $filename = str_starts_with($faviconPath, $prefix) ? substr($faviconPath, strlen($prefix)) : '';
        abort_unless(
            $filename !== ''
            && preg_match('/\A[A-Za-z0-9._-]+\.(?:png|jpe?g|webp|ico)\z/i', $filename) === 1
            && $disk->exists($faviconPath),
            404
        );

        $tenantDir = realpath($disk->path($prefix));
        $fullPath = realpath($disk->path($faviconPath));
        abort_unless(
            is_string($tenantDir)
            && is_string($fullPath)
            && str_starts_with($fullPath, $tenantDir.DIRECTORY_SEPARATOR)
            && is_file($fullPath),
            404
        );

        $ext = strtolower(pathinfo($fullPath, PATHINFO_EXTENSION));
        $mime = match ($ext) {
            'ico' => 'image/x-icon',
            'jpg', 'jpeg' => 'image/jpeg',
            'webp' => 'image/webp',
            default => 'image/png',
        };

        return response()->file($fullPath, [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** The banner and the signature of the studio's quotations. */
    public function uploadDocumentImage(Request $request, string $kind, TenantContext $context, StudioImages $images): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $about = StudioImages::KINDS[$kind] ?? abort(404);
        $request->validate([
            $kind => ['required', 'file', 'mimes:png,jpg,jpeg,webp', 'max:'.$about['kb']],
            'tenant_id' => ['prohibited'],
        ], [
            $kind.'.max' => 'This file is too big. '.$about['size'].'.',
            $kind.'.uploaded' => 'This file is too big. '.$about['size'].'.',
            $kind.'.mimes' => 'Upload a PNG, JPG or WebP picture.',
        ], [$kind => Str::lower($about['label'])]);
        $images->save($request->user(), $context->id(), $kind, $request->file($kind));

        return redirect()->to(route('workspace.appearance.edit').'#'.$kind)->with('status', $about['label'].' saved. New quotation links and PDFs show it.');
    }

    public function removeDocumentImage(Request $request, string $kind, TenantContext $context, StudioImages $images): RedirectResponse
    {
        Gate::authorize(Permission::ManageCompany->value);
        $about = StudioImages::KINDS[$kind] ?? abort(404);
        $images->remove($request->user(), $context->id(), $kind);

        return redirect()->to(route('workspace.appearance.edit').'#'.$kind)->with('status', $about['label'].' removed.');
    }

    private function isValidFaviconFile(string $realPath): bool
    {
        if (@getimagesize($realPath) !== false) {
            return true;
        }
        $header = @file_get_contents($realPath, false, null, 0, 4);

        return is_string($header) && ($header === "\x00\x00\x01\x00" || $header === "\x00\x00\x02\x00");
    }
}
