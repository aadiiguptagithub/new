<?php

namespace App\Http\Controllers\Website;

use App\Domain\Platform\Actions\WebsiteSite;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Saves an enquiry from the website's contact and quote forms for SaaS Admin to follow up. */
class WebsiteContactController extends Controller
{
    private const THANKS = 'Thank you. Our team will contact you shortly.';

    public function __invoke(Request $request): JsonResponse|RedirectResponse
    {
        // People never see this field. A value in it means a script filled the form: answer as usual, keep nothing.
        if (trim((string) $request->input('website')) !== '') {
            return $this->done($request, null);
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120', 'not_regex:/[\x00-\x1F<>]/'],
            'phone' => ['required', 'string', 'max:24', 'regex:/\A\+?[0-9 ()-]{10,24}\z/'],
            'email' => ['nullable', 'email:rfc', 'max:254'],
            'industry' => ['nullable', 'string', Rule::in(WebsiteSite::INDUSTRIES)],
            'team_size' => ['nullable', 'string', Rule::in(WebsiteSite::TEAM_SIZES)],
            'interest' => ['nullable', 'string', 'max:120', 'not_regex:/[\x00-\x1F<>]/'],
            'source' => ['nullable', 'in:demo,quote'],
            'page' => ['nullable', Rule::in(WebsiteSite::PAGES)],
        ], [
            'name.not_regex' => 'Enter your name without special characters.',
            'phone.regex' => 'Enter a valid mobile number with at least 10 digits.',
        ]);

        $digits = preg_replace('/\D+/', '', $data['phone']) ?? '';
        if (strlen($digits) < 10 || strlen($digits) > 15) {
            throw ValidationException::withMessages(['phone' => 'Enter a valid mobile number with at least 10 digits.']);
        }
        $phone = strlen($digits) === 10 ? '+91 '.$digits : '+'.$digits;

        // The same number asking for the same software again within a few minutes is one enquiry, not two.
        $repeat = DB::table('website_leads')->where('phone', $phone)->where('interest', $data['interest'] ?? null)
            ->where('created_at', '>=', now()->subMinutes(10))->exists();
        if (! $repeat) {
            DB::table('website_leads')->insert([
                'public_id' => (string) Str::ulid(),
                'name' => $data['name'],
                'phone' => $phone,
                'email' => isset($data['email']) ? Str::lower($data['email']) : null,
                'industry' => $data['industry'] ?? null,
                'team_size' => $data['team_size'] ?? null,
                'interest' => $data['interest'] ?? null,
                'source' => $data['source'] ?? 'demo',
                'page' => $data['page'] ?? null,
                'status' => 'new',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $this->done($request, $data['page'] ?? null);
    }

    private function done(Request $request, ?string $page): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => self::THANKS], 201);
        }
        $page = in_array($page, WebsiteSite::PAGES, true) ? $page : 'home';

        return redirect()->route('website.'.$page)->with('website_contact', self::THANKS);
    }
}
