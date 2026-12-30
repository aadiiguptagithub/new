<?php

namespace App\Domain\Ai;

use App\Domain\Boq\BoqAccess;
use App\Domain\Boq\BoqCatalogueService;
use App\Domain\Boq\Models\BoqCatalogueItem;
use App\Domain\Boq\Models\BoqCatalogueItemVersion;
use App\Domain\Boq\Models\BoqCategory;
use App\Domain\Boq\Models\BoqSubcategory;
use App\Domain\Boq\Models\BoqUnit;
use App\Domain\Crm\LeadDirectory;
use App\Domain\Crm\LeadDistributor;
use App\Domain\Entitlements\PlanPrice;
use App\Domain\Tenancy\TenantContext;
use App\Models\User;
use App\Support\FriendlyUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AiWorkspaceActions
{
    /** Stands above a save card when the AI wrote nothing itself. */
    public const CARD_INTRO = 'Neeche proposed items review karke 1-click me apne workspace me add karein:';

    /**
     * Extract and sanitize an optional `<ACTION_JSON>...</ACTION_JSON>` proposal from LLM text.
     *
     * @param  list<string>  $typed  what the person wrote in this conversation, to tell their rates from the AI's
     * @return array{clean_text: string, proposal: array<string, mixed>|null}
     */
    public function extractProposal(string $rawText, bool $canEditBoq, bool $canEditLeads, ?AiPrivacy $privacy = null, array $typed = []): array
    {
        $proposal = null;
        $cleanText = $rawText;
        $read = function (array $raw) use ($canEditBoq, $canEditLeads, $privacy, $typed): ?array {
            array_walk_recursive($raw, function (mixed &$value) use ($privacy): void {
                $value = is_string($value) && $privacy !== null ? $privacy->restore($value) : $value;
            });

            return $this->sanitizeProposal($raw, $canEditBoq, $canEditLeads, $typed);
        };

        if (preg_match('/<ACTION_JSON>(.*?)<\/ACTION_JSON>/si', $rawText, $m) === 1) {
            $cleanText = trim((string) preg_replace('/<ACTION_JSON>.*?<\/ACTION_JSON>/si', '', $rawText));
            $jsonCandidate = trim((string) preg_replace('/\A\s*```(?:json)?\s*|\s*```\s*\z/i', '', trim($m[1])));
            $decoded = json_decode($jsonCandidate, true);
            if (is_array($decoded)) {
                $proposal = $read($decoded);
            }
        } elseif (stripos($rawText, '<ACTION_JSON>') !== false) {
            // Gracefully strip and recover if an upstream model ever hit token limit before closing </ACTION_JSON>
            $pos = stripos($rawText, '<ACTION_JSON>');
            $tail = substr($rawText, (int) $pos + strlen('<ACTION_JSON>'));
            $cleanText = trim(substr($rawText, 0, (int) $pos));
            $recovered = $this->recoverPartialProposalJson($tail);
            if ($recovered !== null) {
                $proposal = $read($recovered);
            }
        }

        return [
            'clean_text' => $cleanText !== '' ? $cleanText : self::CARD_INTRO,
            'proposal' => $proposal,
        ];
    }

    /**
     * Best-effort recovery for complete item objects if `<ACTION_JSON>` was left unclosed.
     *
     * @return array<string, mixed>|null
     */
    private function recoverPartialProposalJson(string $tail): ?array
    {
        $candidate = trim((string) preg_replace('/\A\s*```(?:json)?\s*/i', '', trim($tail)));
        $direct = json_decode($candidate, true);
        if (is_array($direct)) {
            return $direct;
        }

        if (preg_match('/"action"\s*:\s*"(create_catalogue_items|create_categories)"/', $candidate, $am) !== 1) {
            return null;
        }
        $action = $am[1];
        $key = $action === 'create_catalogue_items' ? 'items' : 'categories';
        $arrPos = strpos($candidate, '[');
        if ($arrPos === false) {
            return null;
        }

        $objects = [];
        if (preg_match_all('/\{[^{}]*\}/s', substr($candidate, $arrPos), $matches) > 0) {
            foreach ($matches[0] as $objJson) {
                $obj = json_decode($objJson, true);
                if (is_array($obj)) {
                    $objects[] = $obj;
                }
            }
        }

        return $objects !== [] ? ['action' => $action, $key => $objects] : null;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $typed
     * @return array<string, mixed>|null
     */
    private function sanitizeProposal(array $raw, bool $canEditBoq, bool $canEditLeads, array $typed = []): ?array
    {
        $action = (string) ($raw['action'] ?? '');

        if ($action === 'create_catalogue_items' && $canEditBoq && is_array($raw['items'] ?? null)) {
            $items = [];
            foreach (array_slice($raw['items'], 0, 12) as $item) {
                if (! is_array($item)) {
                    continue;
                }
                $name = trim(strip_tags((string) ($item['name'] ?? '')));
                $category = trim(strip_tags((string) ($item['category'] ?? 'Interior Works')));
                if ($name === '') {
                    continue;
                }
                $mat = max(0, min(9999999, round((float) ($item['material_rate'] ?? 0), 2)));
                $lab = max(0, min(9999999, round((float) ($item['labour_rate'] ?? 0), 2)));
                if ($mat <= 0 && $lab <= 0 && isset($item['base_rate'])) {
                    $base = max(0, min(9999999, round((float) $item['base_rate'], 2)));
                    $mat = round($base * 0.75, 2);
                    $lab = round($base - $mat, 2);
                }
                $unit = strtolower(trim((string) preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($item['unit'] ?? 'sqft')))) ?: 'sqft';
                $code = strtoupper(trim((string) preg_replace('/[^A-Za-z0-9._-]/', '-', (string) ($item['code'] ?? ''))));

                $items[] = [
                    'code' => substr($code, 0, 32),
                    'name' => mb_substr($name, 0, 140),
                    'category' => mb_substr($category !== '' ? $category : 'Modular Cabinets & Countertops', 0, 100),
                    'subcategory' => mb_substr(trim(strip_tags((string) ($item['subcategory'] ?? ''))), 0, 100),
                    'unit' => substr($unit, 0, 16),
                    'material_rate' => number_format($mat, 2, '.', ''),
                    'labour_rate' => number_format($lab, 2, '.', ''),
                    'base_rate_display' => '₹'.number_format($mat + $lab, 2),
                    // Only a rate the person typed is a rate; everything else the AI made up.
                    'estimate' => ! AiRateMark::wasTyped($mat, $lab, $typed),
                    'specification' => mb_substr(trim(strip_tags((string) ($item['specification'] ?? ''))), 0, 500),
                ];
            }

            if ($items === []) {
                return null;
            }

            return [
                'action' => 'create_catalogue_items',
                'title' => 'Add '.count($items).' Items to Rate Catalogue',
                'button_label' => 'Add Selected to Rate Catalogue',
                'items' => $items,
            ];
        }

        if ($action === 'create_categories' && $canEditBoq && is_array($raw['categories'] ?? null)) {
            $cats = [];
            foreach (array_slice($raw['categories'], 0, 10) as $cat) {
                if (! is_array($cat)) {
                    continue;
                }
                $name = trim(strip_tags((string) ($cat['name'] ?? '')));
                if ($name === '') {
                    continue;
                }
                $subs = [];
                foreach (array_slice((array) ($cat['subcategories'] ?? []), 0, 8) as $subName) {
                    $s = trim(strip_tags(is_array($subName) ? (string) ($subName['name'] ?? '') : (string) $subName));
                    if ($s !== '') {
                        $subs[] = mb_substr($s, 0, 100);
                    }
                }
                $cats[] = [
                    'name' => mb_substr($name, 0, 100),
                    'trade' => mb_substr(trim(strip_tags((string) ($cat['trade'] ?? $name))), 0, 100),
                    'subcategories' => $subs,
                ];
            }

            if ($cats === []) {
                return null;
            }

            return [
                'action' => 'create_categories',
                'title' => 'Create '.count($cats).' Categories & Subcategories',
                'button_label' => 'Create Selected Categories',
                'items' => $cats,
            ];
        }

        if ($action === 'create_lead' && $canEditLeads && is_array($raw['lead'] ?? null)) {
            $lead = $raw['lead'];
            $name = trim(strip_tags((string) ($lead['name'] ?? '')));
            $phone = preg_replace('/[^0-9+]/', '', (string) ($lead['phone'] ?? '')) ?? '';
            $email = trim(strip_tags((string) ($lead['email'] ?? '')));
            if ($name === '' || ($phone === '' && $email === '')) {
                return null;
            }

            return [
                'action' => 'create_lead',
                'title' => 'Create New Studio Lead',
                'button_label' => 'Create Lead in CRM',
                'items' => [[
                    'name' => mb_substr($name, 0, 120),
                    'phone' => substr($phone, 0, 16),
                    'email' => substr($email, 0, 180),
                ]],
            ];
        }

        return null;
    }

    /**
     * The save card as it may be shown: only one the person asked for, a lead only with a number or email they typed
     * themselves, and every item with the rate the rate list already has for it.
     *
     * @param  array<string, mixed>|null  $proposal
     * @param  list<string>  $earlier  what the person wrote before in this conversation
     * @return array<string, mixed>|null
     */
    public function allowedProposal(?array $proposal, string $prompt, array $earlier = []): ?array
    {
        if ($proposal === null || ! AiText::asksToSave((string) $proposal['action'], $prompt, $earlier)) {
            return null;
        }
        if ($proposal['action'] === 'create_lead' && ! AiText::leadWasTyped($proposal['items'][0], [...$earlier, $prompt])) {
            return null;
        }
        if ($proposal['action'] === 'create_catalogue_items') {
            $proposal['items'] = $this->withSavedRates($proposal['items']);
        }

        return $proposal;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function withSavedRates(array $items): array
    {
        $saved = BoqCatalogueItem::query()->with(['currentVersion', 'unit'])->whereIn('name', array_column($items, 'name'))->limit(60)->get()
            ->keyBy(fn (BoqCatalogueItem $item): string => mb_strtolower(trim((string) $item->name)));

        return array_map(function (array $item) use ($saved): array {
            $own = $saved->get(mb_strtolower(trim((string) $item['name'])));

            return $own === null ? $item : $item + ['saved_rate' => $this->rateText($own)];
        }, $items);
    }

    private function rateText(BoqCatalogueItem $item): string
    {
        return '₹'.($item->currentVersion?->compositePrice() ?? '0.00').' / '.($item->unit->code ?? 'unit');
    }

    /**
     * Create confirmed Rate Catalogue items strictly inside the active tenant workspace.
     *
     * An item the rate list already has is left exactly as it is: a rate is only changed by a person, in the rate
     * list itself. A new item keeps the note that its rate is an AI estimate, unless the person typed the rate.
     *
     * @param  list<array<string, mixed>>  $items
     * @return array{created: int, updated: int, kept: int, message: string, redirect_url: string, redirect_label: string}
     */
    public function applyCatalogueItems(User $actor, array $items): array
    {
        $result = DB::transaction(function () use ($actor, $items): array {
            app(BoqAccess::class)->lock();
            $created = 0;
            $estimates = 0;
            $kept = [];
            $seq = BoqCatalogueItem::query()->count() + 1;

            foreach (array_slice($items, 0, 15) as $row) {
                $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 140);
                if ($name === '') {
                    continue;
                }
                $own = BoqCatalogueItem::query()->with(['currentVersion', 'unit'])->where('name', $name)->orderByRaw("status = 'active' DESC")->orderBy('id')->first();
                if ($own !== null) {
                    $kept[] = $own->name.' ('.($own->status === 'active' ? $this->rateText($own) : 'archived').')';

                    continue;
                }
                $estimate = ($row['estimate'] ?? true) !== false;
                $catName = mb_substr(trim((string) ($row['category'] ?? 'Interior Works')), 0, 100);
                $subName = mb_substr(trim((string) ($row['subcategory'] ?? '')), 0, 100);
                $unitCode = mb_substr(strtolower(trim((string) preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($row['unit'] ?? 'sqft')))) ?: 'sqft', 0, 24);
                $spec = mb_substr(trim((string) ($row['specification'] ?? '')), 0, 1000);
                $spec = $estimate ? AiRateMark::add($spec) : $spec;

                $category = $this->findOrCreateCategory($catName, $catName);
                $subcategory = $subName !== '' ? $this->findOrCreateSubcategory($category, $subName) : null;
                $unit = $this->findOrCreateUnit($unitCode);

                $code = mb_substr(strtoupper(trim((string) preg_replace('/[^A-Za-z0-9._-]/', '-', (string) ($row['code'] ?? '')))), 0, 40);
                $code = trim((string) preg_replace('/-+/', '-', $code), '-');
                if ($code === '' || BoqCatalogueItem::query()->where('code', $code)->exists()) {
                    $prefix = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $catName));
                    $prefix = substr($prefix !== '' ? $prefix : 'ITM', 0, 3);
                    do {
                        $candidate = sprintf('%s-%03d', $prefix, $seq++);
                    } while (BoqCatalogueItem::query()->where('code', $candidate)->exists());
                    // The code belongs to another item: this one gets the next free code.
                    $code = $candidate;
                }

                $rawMat = is_numeric($row['material_rate'] ?? null) ? (float) $row['material_rate'] : 0.0;
                $rawLab = is_numeric($row['labour_rate'] ?? null) ? (float) $row['labour_rate'] : 0.0;
                $safeMat = is_finite($rawMat) ? min(9_999_999.0, max(0.0, $rawMat)) : 0.0;
                $safeLab = is_finite($rawLab) ? min(9_999_999.0, max(0.0, $rawLab)) : 0.0;
                $matMinor = PlanPrice::minor(number_format($safeMat, 2, '.', ''));
                $labMinor = PlanPrice::minor(number_format($safeLab, 2, '.', ''));

                $item = new BoqCatalogueItem;
                $item->forceFill([
                    'code' => $code,
                    'name' => $name,
                    'specification' => $spec !== '' ? $spec : null,
                    'category_id' => $category->id,
                    'subcategory_id' => $subcategory?->id,
                    'unit_id' => $unit->id,
                    'status' => 'active',
                    'revision' => 1,
                ])->save();

                $ver = new BoqCatalogueItemVersion;
                $ver->forceFill([
                    'catalogue_item_id' => $item->id,
                    'version' => 1,
                    'name' => $name,
                    'specification' => $spec !== '' ? $spec : null,
                    'unit_id' => $unit->id,
                    'material_rate_minor' => $matMinor,
                    'labour_rate_minor' => $labMinor,
                    'default_waste_bps' => 500,
                    'created_by' => $actor->id,
                ])->save();

                $item->forceFill(['current_version_id' => $ver->id])->save();
                $created++;
                $estimates += $estimate ? 1 : 0;
            }

            return ['created' => $created, 'estimates' => $estimates, 'kept' => $kept];
        }, 3);

        $message = $result['created'].' '.Str::plural('item', $result['created']).' added to your Rate Catalogue.';
        if ($result['estimates'] > 0) {
            $message .= ' New rates are marked "'.rtrim(AiRateMark::NOTE, '.').'": check them before you quote.';
        }
        if ($result['kept'] !== []) {
            $message .= ' Already in your list, rate not changed: '.implode(', ', array_slice($result['kept'], 0, 5)).(count($result['kept']) > 5 ? ' and '.(count($result['kept']) - 5).' more' : '').'.';
        }

        return [
            'created' => $result['created'],
            'updated' => 0,
            'kept' => count($result['kept']),
            'message' => $message,
            'redirect_url' => route('workspace.catalogue.index'),
            'redirect_label' => 'Open Rate Catalogue',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $categories
     * @return array{created: int, updated: int, message: string, redirect_url: string, redirect_label: string}
     */
    public function applyCategories(array $categories): array
    {
        $counts = DB::transaction(function () use ($categories): array {
            app(BoqAccess::class)->lock();
            $catCount = 0;
            $subCount = 0;

            foreach (array_slice($categories, 0, 12) as $row) {
                $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 100);
                if ($name === '') {
                    continue;
                }
                $trade = mb_substr(trim((string) ($row['trade'] ?? $name)), 0, 100);
                $category = $this->findOrCreateCategory($name, $trade);
                $catCount++;

                foreach (array_slice((array) ($row['subcategories'] ?? []), 0, 8) as $subName) {
                    if (! is_string($subName)) {
                        continue;
                    }
                    $cleanSub = mb_substr(trim($subName), 0, 100);
                    if ($cleanSub !== '') {
                        $this->findOrCreateSubcategory($category, $cleanSub);
                        $subCount++;
                    }
                }
            }

            return ['cats' => $catCount, 'subs' => $subCount];
        }, 3);

        return [
            'created' => $counts['cats'],
            'updated' => $counts['subs'],
            'message' => "{$counts['cats']} categories and {$counts['subs']} subcategories ready in your workspace.",
            'redirect_url' => route('workspace.taxonomy.index'),
            'redirect_label' => 'Open Categories & Subcategories',
        ];
    }

    /**
     * @param  array<string, mixed>  $leadData
     * @return array{created: int, updated: int, message: string, redirect_url: string, redirect_label: string}
     */
    public function applyLead(LeadDirectory $leads, User $actor, array $leadData, bool $canViewAllLeads = true, int $currentMemberId = 0, ?string $requestKey = null): array
    {
        $name = mb_substr(trim(is_string($leadData['name'] ?? null) ? $leadData['name'] : ''), 0, 120);
        if ($name === '') {
            throw ValidationException::withMessages(['items' => 'Lead name is required.']);
        }
        $rawPhone = is_string($leadData['phone'] ?? null) ? (preg_replace('/[^0-9+]/', '', $leadData['phone']) ?? '') : '';
        $phone = $rawPhone !== '' && preg_match('/\A\+?[0-9]{7,15}\z/', $rawPhone) === 1 ? $rawPhone : null;
        $rawEmail = is_string($leadData['email'] ?? null) ? Str::lower(trim($leadData['email'])) : '';
        $email = $rawEmail !== '' && filter_var($rawEmail, FILTER_VALIDATE_EMAIL) !== false ? $rawEmail : null;
        if ($phone === null && $email === null) {
            throw ValidationException::withMessages(['items' => 'Provide at least a valid phone number or email address for the lead.']);
        }

        $payload = [
            'name' => $name,
            'phone' => $phone,
            'email' => $email,
            'source' => 'manual',
        ];
        if (! $canViewAllLeads && $currentMemberId > 0 && ! app(LeadDistributor::class)->hasActiveRules(app(TenantContext::class)->id())) {
            $payload['assignee_id'] = $currentMemberId;
        }

        $lead = $leads->record(
            $payload,
            'ai-lead:'.$actor->id.':'.($requestKey ?? Str::uuid()),
            (int) $actor->id,
            deduplicate: true,
            restrictMergeToMemberId: $canViewAllLeads ? null : $currentMemberId,
        );

        $canOpenLead = $canViewAllLeads || (int) ($lead->assignee_id ?? 0) === $currentMemberId;
        $url = $canOpenLead
            ? route('workspace.leads.show', FriendlyUrl::ref($lead->url_reference ?? null, (string) $lead->public_id, (string) $lead->name))
            : route('workspace.leads.index');

        $again = ! empty($lead->was_deduplicated);

        return [
            'created' => $again ? 0 : 1,
            'updated' => $again ? 1 : 0,
            'message' => $again
                ? "This contact is already the lead '{$lead->name}'. The enquiry was added there, no second lead was made."
                : "Lead '{$lead->name}' created in your pipeline.",
            'redirect_url' => $url,
            'redirect_label' => $canOpenLead ? 'Open Lead' : 'Open Leads',
        ];
    }

    private function findOrCreateCategory(string $name, string $trade): BoqCategory
    {
        $existing = BoqCategory::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();
        if ($existing !== null) {
            if ($existing->status !== 'active') {
                $existing->forceFill(['status' => 'active', 'revision' => ((int) $existing->revision) + 1])->save();
            }

            return $existing;
        }

        $category = new BoqCategory;
        $category->forceFill([
            'name' => $name,
            'trade' => $trade !== '' ? $trade : $name,
            'status' => 'active',
            'revision' => 1,
        ])->save();

        return $category;
    }

    private function findOrCreateSubcategory(BoqCategory $category, string $name): BoqSubcategory
    {
        $existing = BoqSubcategory::query()
            ->where('category_id', $category->id)
            ->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])
            ->first();
        if ($existing !== null) {
            if ($existing->status !== 'active') {
                $existing->forceFill(['status' => 'active', 'revision' => ((int) $existing->revision) + 1])->save();
            }

            return $existing;
        }

        $sub = new BoqSubcategory;
        $sub->forceFill([
            'category_id' => $category->id,
            'name' => $name,
            'status' => 'active',
            'revision' => 1,
        ])->save();

        return $sub;
    }

    private function findOrCreateUnit(string $code): BoqUnit
    {
        $code = substr($code, 0, 16);
        $normalized = substr(str_replace('.', '', $code), 0, 16);
        $existing = BoqUnit::query()->where('code', $code)->orWhere('code', $normalized)->first();
        if ($existing !== null) {
            if ($existing->status !== 'active') {
                $existing->forceFill(['status' => 'active', 'revision' => ((int) $existing->revision) + 1])->save();
            }

            return $existing;
        }

        foreach (array_merge(BoqCatalogueService::DEFAULT_UNITS, BoqCatalogueService::V61_STANDARD_UNITS) as $preset) {
            if ($preset['code'] === $code || str_replace('.', '', $preset['code']) === $normalized) {
                $unit = new BoqUnit;
                $unit->forceFill([
                    'code' => $preset['code'],
                    'name' => $preset['name'],
                    'measurement_type' => $preset['measurement_type'],
                    'status' => 'active',
                    'revision' => 1,
                ])->save();

                return $unit;
            }
        }

        $unit = new BoqUnit;
        $unit->forceFill([
            'code' => substr($code, 0, 16),
            'name' => strtoupper(substr($code, 0, 16)),
            'measurement_type' => 'manual',
            'status' => 'active',
            'revision' => 1,
        ])->save();

        return $unit;
    }

    /**
     * Build system prompt for Aura Smart Form Auto-Fill inside workspace offcanvas drawers.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    public function buildAutofillSystemPrompt(
        string $scopeLabel,
        string $contextType,
        array $fields,
        bool $supportsInstallments = false,
        bool $supportsFormFields = false,
        string $standIns = '',
    ): string {
        $today = now()->toDateString();
        $scopeLabel = AiText::clean($scopeLabel);
        $fieldsJson = AiText::fence(json_encode($fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        $extraFlags = json_encode([
            'today_utc' => $today,
            'context_type' => $contextType,
            'supports_installments' => $supportsInstallments,
            'supports_form_fields' => $supportsFormFields,
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return <<<PROMPT
You are Aura Smart Fill for Atelier BOQ ({$scopeLabel}).
Convert the user's plain-language idea (English or Hinglish) into structured form field values for the currently open offcanvas form.

STRICT OUTPUT FORMAT:
Return ONLY a single valid JSON object (no markdown commentary before or after):
{"summary":"Short 1-line confirmation of what was filled","values":{"field_name":"value"},"installments":[],"form_fields":[]}

RULES:
1. Only output keys inside "values" that exist in AVAILABLE_FORM_FIELDS_JSON (plus BOQ measurement keys `measurement[rows][0][Q]`, `measurement[rows][0][L]`, `measurement[rows][0][W]`, `measurement[rows][0][H]`, `measurement[rows][0][N]` when `context_type` is `boq_item`).
2. For `select` and `radio` fields, you MUST pick an exact `"value"` string from that field's `options` array — NEVER output the human label if `"value"` is an ID/code.
3. Convert Indian amounts cleanly: "14 lakh" / "14L" -> "1400000", "8.5 lakh" -> "850000", "50 thousand" / "50 hazaar" -> "50000". Never include ₹ or commas in numeric inputs. A range ("10-12 lakh") is no number: leave a numeric field out instead of picking one end.
4. CONTEXT RULES:
   - `boq_item`:
     * Match `room_display` to the closest room option if mentioned.
     * Fill `name` (professional interior item title), `category`, `subcategory` (matching category), `unit` (e.g. sqft, rft, nos), `code` (clean code like `WRD-01`, `CLG-02`, `MOD-03`), and a clear 1-2 sentence interior `specification` (ply/material grade, finish, hardware). Leave `catalogue_version` as `""` when generating custom item specs/rates unless an existing option in `catalogue_version` is an exact match and no custom rate was requested.
     * Pricing: if user gives one total/base rate (e.g. "1450 rate" or "₹1500/sqft"), split it into `material_rate` (~78%) and `labour_rate` (~22%) so `material_rate + labour_rate` equals the user's rate. Fill `measurement[markup_percent]` if mentioned.
     * Dimensions vs Direct Quantity:
       - If user gives 2D/3D dimensions (e.g. "8x7 ft", "12 by 10 feet"): set `"boq_measurement_mode":"advanced"`, `"measurement[dimension_unit]":"ft"`, `"measurement[method]":"area_lh"` (for wardrobes/wall panelling/cabinets) OR `"area_lw"` (for ceiling/flooring/countertops), and set `"measurement[rows][0][L]"`, `"measurement[rows][0][H]"` (or `W`), and `"measurement[rows][0][N]":"1"`.
       - Otherwise set `"boq_measurement_mode":"manual"`, `"measurement[method]":"manual"`, and `"measurement[rows][0][Q]"` to the numeric quantity (default `"1"`).
   - `boq_settings`: fill `budget`, `quote_valid_until` (YYYY-MM-DD relative to {$today}), `terms_conditions` (plain newline-separated points), and if `supports_installments` is true and stages are requested, fill `"installments":[{"label":"Booking Advance","percent":20},...]` totaling 100.
   - `catalogue_item`: fill `name`, `code`, `category`, `subcategory`, `unit`, `material_rate`, `labour_rate`, `default_waste_pct` (e.g. "5"), and `specification`.
   - `lead_create` / `lead_profile`: fill `name`, `phone`, `email`, `intake[whatsapp]`, `source` (match platform like `facebook`, `instagram`, `meta`, `google_ads`, `whatsapp`, `organic_website`, `referral`, `manual`), `assignee` (match coworker name or use `""` when user asks for unassigned / no owner), `intake[service]`, `intake[city]`, `intake[property_address]`, `intake[property_type]`, `intake[property_area]`, `intake[budget]`, `intake[company]`, and `requirements`.
   - `lead_form`: fill `title`, `service`, `button`, `slug` (kebab-case), `intro`, `success`, `design`, and if `supports_form_fields` is true, fill `"form_fields":[{"label":"Property Type","type":"select","required":true,"choices":"2BHK, 3BHK, Villa"}]` (3-5 fields).
   - `work_task`: fill `title`, `task_type`, `lead` (closest matching lead option), `work_date` (YYYY-MM-DD relative to {$today}), `work_time` (HH:MM), `notes`. A work task is a reminder; never pick a site visit type.
   - `boq_template`: fill `type` (if present), `property_type`, `name`, `description`.
   - `boq_template_group`: fill `name` (clean room or trade group title), `type` (`room` or `work`), and `parent` (exact option value of parent room, or `""` for top-level room).
   - `boq_template_line`: match `catalogue_version` (if present) to the closest Rate Catalogue item option, match `group` (if present) to the closest room/group option, and fill `quantity`, `material_rate`, `labour_rate`, `markup_percent` when present.
{$standIns}
FORM_META_JSON:
{$extraFlags}

AVAILABLE_FORM_FIELDS_JSON:
{$fieldsJson}
PROMPT;
    }

    /**
     * The rates of a filled form. An item picked from the rate list keeps the rate of the rate list, and a rate the AI
     * made up is marked as an estimate, unless the person typed that rate.
     *
     * @param  array{summary: string, values: array<string, string|bool>, installments: list<array{label: string, percent: float}>, form_fields: list<array{label: string, type: string, required: bool, choices: string}>}  $parsed
     * @param  list<array<string, mixed>>  $fields
     * @return array{summary: string, values: array<string, string|bool>, installments: list<array{label: string, percent: float}>, form_fields: list<array{label: string, type: string, required: bool, choices: string}>, estimate: bool}
     */
    public function withHonestRates(array $parsed, string $idea, array $fields): array
    {
        $values = $parsed['values'];
        $material = (float) ($values['material_rate'] ?? 0);
        $labour = (float) ($values['labour_rate'] ?? 0);
        if (($material <= 0 && $labour <= 0) || AiRateMark::wasTyped($material, $labour, [$idea])) {
            return $parsed + ['estimate' => false];
        }
        if ((string) ($values['catalogue_version'] ?? '') !== '') {
            unset($values['material_rate'], $values['labour_rate']);
            $parsed['summary'] = rtrim($parsed['summary'], '. ').'. The rate comes from your Rate Catalogue.';

            return ['values' => $values] + $parsed + ['estimate' => false];
        }
        if (in_array('specification', array_column($fields, 'name'), true)) {
            $values['specification'] = AiRateMark::add((string) ($values['specification'] ?? ''));
        }
        $parsed['summary'] = rtrim($parsed['summary'], '. ').'. The rate is an AI estimate: check it before you save.';

        return ['values' => $values] + $parsed + ['estimate' => true];
    }

    /**
     * Parse and strictly whitelist LLM auto-fill JSON against the form's actual fields & option values.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return array{summary: string, values: array<string, string|bool>, installments: list<array{label: string, percent: float}>, form_fields: list<array{label: string, type: string, required: bool, choices: string}>}
     */
    public function parseAutofillResponse(string $rawReply, array $fields, ?AiPrivacy $privacy = null): array
    {
        $clean = trim((string) preg_replace('/\A\s*```(?:json)?\s*|\s*```\s*\z/i', '', trim($rawReply)));
        $decoded = json_decode($clean, true);
        if (! is_array($decoded) && preg_match('/\{.*\}/s', $clean, $m) === 1) {
            $decoded = json_decode($m[0], true);
        }
        if (! is_array($decoded)) {
            return [
                'summary' => 'Could not parse auto-fill suggestions. Try a slightly more specific description.',
                'values' => [],
                'installments' => [],
                'form_fields' => [],
            ];
        }

        /** @var array<string, array{type: string, label: string, allowed: array<string, true>|null}> $fieldMap */
        $fieldMap = [];
        foreach ($fields as $f) {
            $name = trim((string) ($f['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $type = strtolower((string) ($f['type'] ?? 'text'));
            $allowed = null;
            if (in_array($type, ['select', 'radio'], true) && is_array($f['options'] ?? null)) {
                $allowed = [];
                foreach ($f['options'] as $opt) {
                    if (is_array($opt) && array_key_exists('value', $opt)) {
                        $allowed[(string) $opt['value']] = true;
                    }
                }
            }
            $fieldMap[$name] = ['type' => $type, 'label' => (string) ($f['label'] ?? ''), 'allowed' => $allowed];
        }

        foreach (['L', 'W', 'H', 'Q', 'N'] as $dim) {
            $key = "measurement[rows][0][{$dim}]";
            if (! isset($fieldMap[$key])) {
                $fieldMap[$key] = ['type' => 'text', 'label' => '', 'allowed' => null];
            }
        }

        $rawValues = is_array($decoded['values'] ?? null) ? $decoded['values'] : $decoded;
        $safeValues = [];

        foreach ($rawValues as $key => $val) {
            $fieldName = (string) $key;
            if (! isset($fieldMap[$fieldName]) || is_array($val) || is_object($val)) {
                continue;
            }
            $meta = $fieldMap[$fieldName];
            if ($meta['type'] === 'checkbox') {
                $safeValues[$fieldName] = in_array($val, [true, 1, '1', 'true', 'yes'], true);

                continue;
            }

            $strVal = trim(strip_tags($privacy?->restore((string) $val) ?? (string) $val));
            if ($meta['allowed'] !== null) {
                if (! isset($meta['allowed'][$strVal])) {
                    continue;
                }
            }
            if ($strVal !== '' && ! is_numeric($strVal) && ($meta['type'] === 'number' || in_array($fieldName, ['material_rate', 'labour_rate', 'budget'], true))) {
                // "50 thousand" is a number, "10-12" is none: then the field stays as it is.
                $strVal = AiSpokenNumber::read($strVal, $meta['label'])['value'];
                if ($strVal === null) {
                    continue;
                }
            }
            $safeValues[$fieldName] = mb_substr($strVal, 0, 2500);
        }

        $installments = [];
        if (is_array($decoded['installments'] ?? null)) {
            foreach (array_slice($decoded['installments'], 0, 8) as $stage) {
                if (! is_array($stage)) {
                    continue;
                }
                $label = mb_substr(trim(strip_tags((string) ($stage['label'] ?? ''))), 0, 100);
                $pct = round((float) ($stage['percent'] ?? 0), 2);
                if ($label !== '' && $pct > 0 && $pct <= 100) {
                    $installments[] = ['label' => $label, 'percent' => $pct];
                }
            }
        }

        $formFields = [];
        if (is_array($decoded['form_fields'] ?? null)) {
            foreach (array_slice($decoded['form_fields'], 0, 8) as $ff) {
                if (! is_array($ff)) {
                    continue;
                }
                $label = str_replace('|', '-', mb_substr(trim(strip_tags((string) ($ff['label'] ?? ''))), 0, 100));
                $fType = in_array($ff['type'] ?? '', ['text', 'select', 'textarea'], true) ? (string) $ff['type'] : 'text';
                $choices = str_replace('|', ',', mb_substr(trim(strip_tags((string) ($ff['choices'] ?? ''))), 0, 500));
                if ($label !== '') {
                    $formFields[] = [
                        'label' => $label,
                        'type' => $fType,
                        'required' => (bool) ($ff['required'] ?? true),
                        'choices' => $fType === 'select' ? ($choices !== '' ? $choices : 'Option 1, Option 2') : '',
                    ];
                }
            }
        }

        $summary = mb_substr(trim(strip_tags($privacy?->restore((string) ($decoded['summary'] ?? '')) ?? (string) ($decoded['summary'] ?? ''))), 0, 180);
        $count = count($safeValues) + ($installments !== [] ? 1 : 0) + ($formFields !== [] ? 1 : 0);

        return [
            'summary' => $summary !== '' ? $summary : ($count > 0 ? "Auto-filled {$count} fields — review and save." : 'No matching fields found for that description.'),
            'values' => $safeValues,
            'installments' => $installments,
            'form_fields' => $formFields,
        ];
    }
}
