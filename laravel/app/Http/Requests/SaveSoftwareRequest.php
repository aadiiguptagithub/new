<?php

namespace App\Http\Requests;

use App\Domain\Entitlements\PlanPrice;
use App\Domain\Identity\Models\PlatformUser;
use App\Domain\Platform\Actions\SoftwareCatalog;
use App\Domain\Platform\Models\SoftwareProduct;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** One software page of the public website, as written in SaaS Admin. */
class SaveSoftwareRequest extends FormRequest
{
    public const MAX_ROWS = ['highlights' => 4, 'features' => 12, 'plans' => 6, 'faqs' => 12];

    /** A row counts as filled when one of these has a value. */
    private const ROW_FIELDS = ['highlights' => ['value', 'label'], 'features' => ['title', 'text', 'points'], 'plans' => ['name', 'price', 'features'], 'faqs' => ['q', 'a']];

    private ?SoftwareProduct $product = null;

    public function authorize(): bool
    {
        return Gate::allows('manage', PlatformUser::class);
    }

    public function product(): ?SoftwareProduct
    {
        $slug = $this->route('software');

        return $this->product ??= is_string($slug) ? SoftwareProduct::query()->where('slug', $slug)->firstOrFail() : null;
    }

    protected function prepareForValidation(): void
    {
        $product = $this->product();
        $slug = Str::slug((string) ($this->string('slug')->trim()->value() ?: $this->string('name')->value()));
        if ($product !== null && in_array($product->slug, SoftwareCatalog::BUILT_IN, true)) {
            $slug = $product->slug;
        }

        $this->merge([
            'slug' => $slug,
            'highlights' => self::filledRows('highlights', $this->input('highlights')),
            'features' => array_map(fn (array $row): array => ['points' => $this->lines($row['points'] ?? '')] + $row, self::filledRows('features', $this->input('features'))),
            'plans' => array_map(fn (array $row): array => [
                'features' => $this->lines($row['features'] ?? ''),
                'popular' => (bool) ($row['popular'] ?? false),
                'price' => $this->price((string) ($row['price'] ?? '')),
            ] + $row, self::filledRows('plans', $this->input('plans'))),
            'faqs' => self::filledRows('faqs', $this->input('faqs')),
        ]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // "< 60s" is a figure. Only what looks like an HTML tag (or a control character) is refused; the pages escape the rest.
        $text = ['string', 'not_regex:/[\x00-\x08\x0B\x0C\x0E-\x1F]|<\s*[a-z!\/?]/i'];

        return [
            'request_key' => ['required', 'uuid'],
            'revision' => [$this->product() !== null ? 'required' : 'nullable', 'integer', 'between:0,2147483647'],
            'name' => ['required', ...$text, 'max:80'],
            'slug' => ['required', 'string', 'max:80', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/', Rule::notIn(['new']), Rule::unique('software_products', 'slug')->ignore($this->product()?->id)],
            'category' => ['nullable', ...$text, 'max:60'],
            'icon' => ['required', Rule::in(array_keys(SoftwareProduct::ICONS))],
            'summary' => ['required', ...$text, 'max:220'],
            'hero_title' => ['required', ...$text, 'max:140'],
            'hero_accent' => ['nullable', ...$text, 'max:80'],
            'hero_text' => ['required', ...$text, 'max:600'],
            'image_file' => ['nullable', 'file', 'mimes:png,jpg,jpeg,webp', 'max:4096', 'dimensions:max_width=5000,max_height=5000'],
            'remove_image' => ['sometimes', 'boolean'],
            'status' => ['required', Rule::in(array_keys(SoftwareProduct::STATUSES))],
            'position' => ['required', 'integer', 'between:0,9999'],
            'pricing_source' => ['required', Rule::in(array_keys(SoftwareProduct::PRICING_SOURCES))],
            'pricing_note' => ['nullable', ...$text, 'max:200'],
            'login_mode' => ['required', Rule::in(array_keys(SoftwareProduct::LOGIN_MODES))],
            'login_url' => ['nullable', 'required_if:login_mode,link', 'url:https', 'max:255'],
            'register_url' => ['nullable', 'url:https', 'max:255'],

            'highlights' => ['array', 'max:'.self::MAX_ROWS['highlights']],
            'highlights.*.value' => ['required', ...$text, 'max:24'],
            'highlights.*.label' => ['required', ...$text, 'max:60'],
            'features' => ['array', 'max:'.self::MAX_ROWS['features']],
            'features.*.icon' => ['nullable', Rule::in(array_keys(SoftwareProduct::ICONS))],
            'features.*.title' => ['required', ...$text, 'max:80'],
            'features.*.text' => ['nullable', ...$text, 'max:300'],
            'features.*.points' => ['array', 'max:8'],
            'features.*.points.*' => [...$text, 'max:120'],
            'plans' => ['array', 'max:'.self::MAX_ROWS['plans']],
            'plans.*.name' => ['required', ...$text, 'max:60'],
            'plans.*.users' => ['nullable', ...$text, 'max:40'],
            'plans.*.price' => ['required', ...$text, 'max:30'],
            'plans.*.tax' => ['nullable', ...$text, 'max:20'],
            'plans.*.period' => ['nullable', ...$text, 'max:80'],
            'plans.*.popular' => ['boolean'],
            'plans.*.features' => ['array', 'max:20'],
            'plans.*.features.*' => [...$text, 'max:120'],
            'faqs' => ['array', 'max:'.self::MAX_ROWS['faqs']],
            'faqs.*.q' => ['required', ...$text, 'max:160'],
            'faqs.*.a' => ['required', ...$text, 'max:600'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'slug.unique' => 'Another software already uses this web address.',
            'slug.regex' => 'Use small letters, numbers and hyphens in the web address.',
            'login_url.required_if' => 'Enter the sign-in address, or choose "No sign-in button".',
            'highlights.*.*.required' => 'Fill in both the figure and its text, or remove the row.',
            'features.*.title.required' => 'Give this feature a title, or remove the row.',
            'plans.*.name.required' => 'Give this price card a name, or remove it.',
            'plans.*.price.required' => 'Enter a price, or write "Contact us".',
            'faqs.*.*.required' => 'Fill in both the question and the answer, or remove the row.',
            '*.not_regex' => 'Write plain text here, without HTML tags.',
            '*.*.*.not_regex' => 'Write plain text here, without HTML tags.',
        ];
    }

    /**
     * The columns to save.
     *
     * @return array<string, mixed>
     */
    public function values(): array
    {
        $data = $this->validated();
        $plain = fn (mixed $value): string => trim((string) ($value ?? ''));

        return [
            'name' => $data['name'], 'slug' => $data['slug'], 'category' => $data['category'] ?? null, 'icon' => $data['icon'],
            'summary' => $data['summary'], 'hero_title' => $data['hero_title'], 'hero_accent' => $data['hero_accent'] ?? null, 'hero_text' => $data['hero_text'],
            'status' => $data['status'], 'position' => (int) $data['position'],
            'pricing_source' => $data['pricing_source'], 'pricing_note' => $data['pricing_note'] ?? null,
            'login_mode' => $data['login_mode'], 'login_url' => $data['login_url'] ?? null, 'register_url' => $data['register_url'] ?? null,
            'highlights' => array_map(fn (array $row): array => ['value' => $row['value'], 'label' => $row['label']], $data['highlights'] ?? []),
            'features' => array_map(fn (array $row): array => ['icon' => $row['icon'] ?? 'layers', 'title' => $row['title'], 'text' => $plain($row['text'] ?? null), 'points' => $row['points'] ?? []], $data['features'] ?? []),
            'plans' => array_map(fn (array $row): array => ['name' => $row['name'], 'users' => $plain($row['users'] ?? null), 'price' => $row['price'], 'tax' => $plain($row['tax'] ?? null),
                'period' => $plain($row['period'] ?? null), 'popular' => (bool) $row['popular'], 'features' => $row['features'] ?? []], $data['plans'] ?? []),
            'faqs' => array_map(fn (array $row): array => ['q' => $row['q'], 'a' => $row['a']], $data['faqs'] ?? []),
        ];
    }

    /**
     * Rows of one list in the order they stand on the form; rows left completely empty are dropped.
     * The form uses the same numbering, so a message lands on the row it is about.
     *
     * @return list<array<string, mixed>>
     */
    public static function filledRows(string $key, mixed $rows): array
    {
        if (! is_array($rows)) {
            return [];
        }
        $fields = self::ROW_FIELDS[$key];

        return array_values(array_filter($rows, fn (mixed $row): bool => is_array($row)
            && array_filter($fields, fn (string $field): bool => is_array($row[$field] ?? null) || trim((string) ($row[$field] ?? '')) !== '') !== []));
    }

    /** @return list<string> */
    private function lines(mixed $text): array
    {
        $lines = is_array($text) ? array_filter($text, 'is_string') : (preg_split('/\r\n|\r|\n/', is_string($text) ? $text : '') ?: []);

        return array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
    }

    /** "7999" becomes "₹7,999"; words such as "Contact us" stay as they are. */
    private function price(string $price): string
    {
        $number = str_replace([',', ' ', '₹'], '', $price);
        if (preg_match(PlanPrice::PATTERN, $number) !== 1) {
            return trim($price);
        }
        $text = PlanPrice::formatIndian(PlanPrice::minor($number));

        return '₹'.(str_ends_with($text, '.00') ? substr($text, 0, -3) : $text);
    }
}
