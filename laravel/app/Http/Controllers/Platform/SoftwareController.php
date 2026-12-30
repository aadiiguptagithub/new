<?php

namespace App\Http\Controllers\Platform;

use App\Domain\Entitlements\Actions\RunPlanMutation;
use App\Domain\Entitlements\PlanConflict;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Identity\Panel;
use App\Domain\Platform\Actions\RecordPlatformAudit;
use App\Domain\Platform\Actions\SoftwareCatalog;
use App\Domain\Platform\Models\SoftwareProduct;
use App\Http\Controllers\Controller;
use App\Http\Requests\SaveSoftwareRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The software list of the public website: what is for sale, its features, prices and sign-in link. */
class SoftwareController extends Controller
{
    public function __construct(private RunPlanMutation $mutations, private RecordPlatformAudit $audit) {}

    public function index(Request $request, SoftwareCatalog $catalog): View
    {
        Gate::authorize('manage', PlatformUser::class);
        $products = SoftwareProduct::query()->listed()->get();

        return view('platform.software.index', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'products' => $products,
            'prices' => $products->mapWithKeys(fn (SoftwareProduct $product): array => [$product->id => $catalog->startingPrice($product)])->all(),
            'enquiries' => DB::table('website_leads')->whereNotNull('interest')->where('status', 'new')->count(),
        ]);
    }

    public function create(Request $request): View
    {
        Gate::authorize('manage', PlatformUser::class);

        return $this->form($request, new SoftwareProduct([
            'icon' => 'layers', 'status' => 'hidden', 'pricing_source' => 'custom', 'login_mode' => 'none',
            'position' => min(9999, (int) SoftwareProduct::query()->max('position') + 10),
            'highlights' => [], 'features' => [], 'plans' => [], 'faqs' => [],
        ]));
    }

    public function edit(Request $request, string $software): View
    {
        Gate::authorize('manage', PlatformUser::class);

        return $this->form($request, $this->find($software));
    }

    public function store(SaveSoftwareRequest $request): RedirectResponse
    {
        $slug = $this->save($request, null);

        return redirect()->route('platform.software.edit', $slug)->with('status', 'Software added.');
    }

    public function update(SaveSoftwareRequest $request, string $software): RedirectResponse
    {
        $slug = $this->save($request, $request->product());

        return redirect()->route('platform.software.edit', $slug)->with('status', 'Software page saved.');
    }

    /** The uploaded picture for the form: the panel may only load pictures from its own host. */
    public function image(string $file): BinaryFileResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        abort_unless(is_file($this->folder().'/'.$file), 404);

        return response()->file($this->folder().'/'.$file, ['Cache-Control' => 'private, max-age=3600', 'X-Content-Type-Options' => 'nosniff']);
    }

    /** Puts the page on the website, shows it as coming soon or takes it off, without opening the form. */
    public function status(Request $request, string $software): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $data = $request->validate(['status' => ['required', Rule::in(array_keys(SoftwareProduct::STATUSES))]]);
        $product = $this->find($software);
        if ($product->status !== $data['status']) {
            $from = $product->status;
            $product->forceFill(['status' => $data['status'], 'revision' => $product->revision + 1])->save();
            $this->audit->handle($request->user()?->getAuthIdentifier(), 'software.status', $product->public_id, null, ['from' => $from, 'to' => $product->status]);
        }

        return redirect()->route('platform.software.index')->with('status', $product->name.match ($product->status) {
            'published' => ' is on the website now.',
            'coming_soon' => ' is shown as coming soon now.',
            default => ' is hidden from the website.',
        });
    }

    public function destroy(Request $request, string $software): RedirectResponse
    {
        Gate::authorize('manage', PlatformUser::class);
        $product = $this->find($software);
        if (in_array($product->slug, SoftwareCatalog::BUILT_IN, true)) {
            throw ValidationException::withMessages(['software' => $product->name.' is part of the website and cannot be deleted. You can hide it.']);
        }
        $image = $product->image_path;
        $product->delete();
        $this->audit->handle($request->user()?->getAuthIdentifier(), 'software.deleted', $product->public_id, null, ['name' => $product->name]);
        $this->removeUpload($image);

        return redirect()->route('platform.software.index')->with('status', $product->name.' deleted.');
    }

    private function form(Request $request, SoftwareProduct $product): View
    {
        return view('platform.software.form', [
            'panel' => Panel::Platform,
            'account' => $request->user(),
            'product' => $product,
            'builtIn' => $product->exists && in_array($product->slug, SoftwareCatalog::BUILT_IN, true),
        ]);
    }

    private function find(string $slug): SoftwareProduct
    {
        return SoftwareProduct::query()->where('slug', $slug)->firstOrFail();
    }

    private function save(SaveSoftwareRequest $request, ?SoftwareProduct $product): string
    {
        $actor = $request->user();
        abort_unless($actor instanceof PlatformUser, 403);
        $values = $request->values();
        $file = $request->file('image_file');
        $payload = $values + [
            'software' => $product?->public_id,
            'revision' => $request->integer('revision'),
            'remove_image' => $request->boolean('remove_image'),
            'image_hash' => $file !== null ? hash_file('sha256', $file->getRealPath()) : null,
        ];

        $created = null;
        try {
            $result = $this->mutations->handle($actor, $request->string('request_key')->value(), $product === null ? 'software.create' : 'software.update', $payload, function () use ($request, $product, $values, $file, $actor, &$created): array {
                $record = $product === null ? new SoftwareProduct(['public_id' => (string) Str::ulid(), 'revision' => 0])
                    : SoftwareProduct::query()->lockForUpdate()->findOrFail($product->id);
                if ($product !== null && $record->revision !== $request->integer('revision')) {
                    throw new PlanConflict('This software page was changed in another window. Refresh before saving.');
                }
                $old = $record->image_path;
                if ($file !== null) {
                    $created ??= 'software-'.strtolower((string) Str::ulid()).'.'.strtolower($file->extension() ?: 'png');
                    if (! is_file($this->folder().'/'.$created)) {
                        $file->move($this->folder(), $created);
                    }
                    $record->image_path = $created;
                } elseif ($request->boolean('remove_image')) {
                    $record->image_path = null;
                }
                $record->fill($values);
                $changed = array_keys($record->getDirty());
                $record->revision++;
                $record->save();
                if ($old !== $record->image_path) {
                    DB::afterCommit(fn () => $this->removeUpload($old));
                }
                $this->audit->handle($actor->id, $product === null ? 'software.created' : 'software.updated', $record->public_id, null, ['fields' => $changed]);

                return ['body' => ['slug' => $record->slug], 'status' => 200];
            }, PlatformUser::class);
        } catch (\Throwable $exception) {
            $this->removeUpload($created);

            throw $exception;
        }

        return (string) $result['body']['slug'];
    }

    private function folder(): string
    {
        $folder = storage_path('app/software');
        if (! is_dir($folder)) {
            mkdir($folder, 0755, true);
        }

        return $folder;
    }

    /** The site's own pictures ("site/images/...") are never touched. */
    private function removeUpload(?string $image): void
    {
        if ($image !== null && preg_match('/\Asoftware-[a-z0-9]+\.(?:png|jpe?g|webp)\z/', $image) === 1 && is_file($this->folder().'/'.$image)) {
            @unlink($this->folder().'/'.$image);
        }
    }
}
