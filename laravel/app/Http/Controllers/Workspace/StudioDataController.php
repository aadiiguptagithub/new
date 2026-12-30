<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Identity\Panel;
use App\Domain\Retention\FreeLimitCountdown;
use App\Domain\Retention\StudioDataDownload;
use App\Domain\Tenancy\Models\Membership;
use App\Domain\Tenancy\TenantContext;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/** The owner's copy of everything the studio saved, and the pop-up that says old data is about to go. */
class StudioDataController extends Controller
{
    public function __construct(private TenantContext $context, private StudioDataDownload $download) {}

    public function index(Request $request, FreeLimitCountdown $countdown): View
    {
        Gate::authorize('purchaseSubscription', Membership::class);

        return view('workspace.billing.data', ['panel' => Panel::Workspace, 'account' => $request->user(), 'parts' => $this->download->parts($this->context->id()), 'overLimit' => $countdown->current()]);
    }

    public function download(Request $request): BinaryFileResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);
        $part = $request->validate(['part' => ['required', 'string', 'regex:/\A(?:records|[1-9][0-9]{0,4})\z/']])['part'];
        @set_time_limit(300);
        $path = $part === 'records' ? $this->download->recordsZip($this->context->id()) : $this->download->filesZip($this->context->id(), (int) $part);
        abort_if($path === null, 404);

        return response()->download($path, 'studio-'.($part === 'records' ? 'records' : 'files-'.$part).'-'.now()->format('Y-m-d').'.zip',
            ['Content-Type' => 'application/zip', 'Cache-Control' => 'no-store, private'])->deleteFileAfterSend();
    }

    /** Asked by every page while a countdown runs: whether the pop-up opens now. */
    public function notice(Request $request, FreeLimitCountdown $countdown): JsonResponse
    {
        Gate::authorize('purchaseSubscription', Membership::class);

        return response()->json(['show' => $countdown->show((int) $request->user()->id)])->header('Cache-Control', 'no-store');
    }
}
