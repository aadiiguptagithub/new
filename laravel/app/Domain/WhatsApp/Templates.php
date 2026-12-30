<?php

namespace App\Domain\WhatsApp;

use App\Domain\Entitlements\PlanConflict;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Message templates: written here, reviewed by Meta, then used in chats and campaigns. */
class Templates
{
    public const LANGUAGES = ['en' => 'English', 'en_US' => 'English (US)', 'en_GB' => 'English (UK)', 'hi' => 'Hindi'];

    public const HEADERS = ['text', 'image', 'video', 'document'];

    private const EDITABLE = ['draft', 'rejected', 'paused'];

    private const BUTTONS = ['quick_reply' => 'QUICK_REPLY', 'url' => 'URL', 'phone' => 'PHONE_NUMBER'];

    public function __construct(private TenantContext $context, private GraphClient $graph, private Channels $channels, private MediaStore $files) {}

    public function rows(): Builder
    {
        return DB::table('whatsapp_templates as template')->join('whatsapp_channels as channel', 'channel.id', '=', 'template.channel_id')
            ->where('template.tenant_id', $this->context->id())
            ->select(['template.*', 'channel.public_id as channel_public_id', 'channel.name as channel_name', 'channel.type as channel_type', 'channel.status as channel_status', 'channel.phone as channel_phone']);
    }

    public function find(string $publicId): object
    {
        return $this->rows()->where('template.public_id', $publicId)->firstOrFail();
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        return $this->rows()->orderByDesc('template.updated_at')->orderByDesc('template.id')->limit(500)->get()->map($this->present(...))->all();
    }

    /**
     * Templates that can be sent now, optionally for some WhatsApp accounts only.
     *
     * @param  list<string>|null  $wabaIds
     * @return list<array<string, mixed>>
     */
    public function sendable(?array $wabaIds = null): array
    {
        return $this->rows()->where('template.status', 'approved')->whereNull('template.unsupported')
            ->when($wabaIds !== null, fn (Builder $rows) => $rows->whereIn('template.waba_id', $wabaIds))
            ->orderBy('template.name')->limit(300)->get()->map($this->present(...))->all();
    }

    /** @return array<string, mixed> */
    public function present(object $row): array
    {
        return [
            'public_id' => $row->public_id, 'name' => $row->name, 'category' => $row->category,
            'language' => $row->language, 'language_label' => self::LANGUAGES[$row->language] ?? $row->language, 'status' => $row->status,
            'header' => $row->header_type, 'header_text' => $row->header_text, 'header_file' => $row->header_path !== null ? $row->header_name : null,
            'body' => $row->body, 'footer' => $row->footer, 'buttons' => json_decode($row->buttons, true), 'samples' => (array) json_decode($row->samples, true),
            'variables' => self::variables($row->body), 'rejected_reason' => $row->rejected_reason, 'unsupported' => $row->unsupported,
            'editable' => in_array($row->status, self::EDITABLE, true) && $row->unsupported === null, 'in_meta' => $row->meta_id !== null, 'waba_id' => $row->waba_id,
            'updated_at' => Inbox::at($row->updated_at),
            'channel' => ['public_id' => $row->channel_public_id, 'name' => $row->channel_name, 'type' => $row->channel_type, 'status' => $row->channel_status, 'phone' => $row->channel_phone],
        ];
    }

    /**
     * Saves a draft and, when asked, sends it to Meta for review.
     *
     * @param  array{channel: string, name: string, language: string, category: string, header?: string|null, header_text?: string|null, body?: string|null, footer?: string|null, buttons?: list<array{type: string, label: string, value?: string|null}>, samples?: array<int|string, string|null>}  $input
     */
    public function save(array $input, ?UploadedFile $file, bool $submit, int $actorId, ?object $existing = null): object
    {
        $channel = $this->channels->findOfficial($input['channel']);
        if ($existing !== null && ! in_array($existing->status, self::EDITABLE, true)) {
            throw new PlanConflict('Only drafts, rejected and paused templates can be changed. Duplicate this one instead.');
        }
        if ($existing?->meta_id !== null && [$existing->name, $existing->language, $existing->waba_id] !== [$input['name'], $input['language'], $channel->waba_id]) {
            throw ValidationException::withMessages(['name' => 'Meta already knows this template. Its name, language and number cannot change. Duplicate it instead.']);
        }
        $fields = $this->checked($input, $submit);
        $media = in_array($fields['header_type'], ['image', 'video', 'document'], true);
        $kept = $media && $file !== null ? $this->files->keepUpload($file, [$fields['header_type'] === 'document' ? 'pdf' : $fields['header_type']], 'header_file') : null;
        $keepsOld = $kept === null && $media && $existing?->header_path !== null && $existing->header_type === $fields['header_type'];
        if ($submit && $media && $kept === null && ! $keepsOld) {
            throw ValidationException::withMessages(['header_file' => 'Add a sample file. Meta needs it to review the header.']);
        }
        if (! $keepsOld) {
            $fields += ['header_path' => $kept['path'] ?? null, 'header_mime' => $kept['mime'] ?? null, 'header_name' => $kept['name'] ?? null];
        }
        $fields += ['channel_id' => $channel->id, 'waba_id' => $channel->waba_id, 'updated_at' => now()];
        try {
            if ($existing !== null) {
                DB::table('whatsapp_templates')->where('tenant_id', $this->context->id())->where('id', $existing->id)->update($fields);
                $id = (int) $existing->id;
            } else {
                $id = DB::table('whatsapp_templates')->insertGetId($fields + ['public_id' => (string) Str::ulid(), 'tenant_id' => $this->context->id(), 'created_by' => $actorId, 'created_at' => now()]);
            }
        } catch (UniqueConstraintViolationException) {
            $this->files->discard($kept['path'] ?? null);
            throw ValidationException::withMessages(['name' => 'A template with this name and language already exists.']);
        }
        if ($existing !== null && ! $keepsOld) {
            $this->files->discard($existing->header_path);
        }
        $row = $this->rows()->where('template.id', $id)->firstOrFail();
        if ($submit) {
            $this->submit($row, $channel);
            $row = $this->rows()->where('template.id', $id)->firstOrFail();
        }

        return $row;
    }

    public function duplicate(object $row, int $actorId): object
    {
        $base = preg_replace('/_copy(?:_\d+)?\z/', '', $row->name);
        for ($number = 1; $number <= 50; $number++) {
            $name = substr((string) $base, 0, 180).'_copy'.($number > 1 ? '_'.$number : '');
            if (DB::table('whatsapp_templates')->where('tenant_id', $this->context->id())->where('waba_id', $row->waba_id)->where('name', $name)->where('language', $row->language)->exists()) {
                continue;
            }
            $path = null;
            if ($row->header_path !== null) {
                $path = $this->files->copy($row->header_path);
            }
            $id = DB::table('whatsapp_templates')->insertGetId([
                'public_id' => (string) Str::ulid(), 'tenant_id' => $this->context->id(), 'channel_id' => $row->channel_id, 'waba_id' => $row->waba_id,
                'name' => $name, 'language' => $row->language, 'category' => $row->category === 'authentication' ? 'utility' : $row->category, 'status' => 'draft',
                'header_type' => $row->header_type, 'header_text' => $row->header_text, 'header_path' => $path, 'header_mime' => $row->header_mime, 'header_name' => $row->header_name,
                'body' => $row->body, 'footer' => $row->footer, 'buttons' => $row->buttons, 'samples' => $row->samples, 'unsupported' => $row->unsupported,
                'created_by' => $actorId, 'created_at' => now(), 'updated_at' => now(),
            ]);

            return $this->rows()->where('template.id', $id)->firstOrFail();
        }
        throw new PlanConflict('There are too many copies of this template. Delete some first.');
    }

    public function delete(object $row): void
    {
        if (DB::table('whatsapp_campaigns')->where('tenant_id', $this->context->id())->where('template_id', $row->id)->whereIn('status', ['scheduled', 'running', 'paused'])->exists()) {
            throw new PlanConflict('A campaign that is not finished uses this template.');
        }
        if ($row->meta_id !== null) {
            $channel = $this->channels->rows()->where('channel.id', $row->channel_id)->firstOrFail();
            try {
                $this->graph->delete($this->accountToken($channel), $row->waba_id.'/message_templates', ['hsm_id' => $row->meta_id, 'name' => $row->name]);
            } catch (GraphFailure $failure) {
                // 100: Meta does not have it any more, which is what was asked for.
                if ($failure->graphCode !== 100) {
                    throw $failure;
                }
            }
        }
        DB::table('whatsapp_templates')->where('tenant_id', $this->context->id())->where('id', $row->id)->delete();
        $this->files->discard($row->header_path);
    }

    /** Brings names, texts and review results from Meta. Returns how many templates Meta has. */
    public function sync(): int
    {
        $channels = $this->channels->official()->whereNotIn('channel.status', ['disconnected'])->orderByRaw("channel.status = 'connected' DESC")->orderByDesc('channel.is_default')->get()->unique('waba_id');
        if ($channels->isEmpty()) {
            throw new PlanConflict('Connect a number first.');
        }
        $total = 0;
        foreach ($channels as $channel) {
            try {
                $total += $this->syncAccount($channel, $this->channels->token($channel));
            } catch (GraphFailure $failure) {
                $this->channels->noteFailure($channel, $failure);
                throw $failure;
            }
        }

        return $total;
    }

    /** @param  array<string, mixed>  $value  a review result sent by Meta */
    public function statusFromMeta(string $wabaId, object $endpoint, array $value): void
    {
        if (! $this->channels->rows()->where('channel.app_id', $endpoint->app_id)->where('channel.waba_id', $wabaId)->exists()) {
            return;
        }
        $rows = DB::table('whatsapp_templates')->where('tenant_id', $this->context->id())->where('waba_id', $wabaId)
            ->where(fn (Builder $match) => $match->where('meta_id', (string) ($value['message_template_id'] ?? '-'))
                ->orWhere(fn (Builder $name) => $name->where('name', (string) ($value['message_template_name'] ?? ''))->where('language', (string) ($value['message_template_language'] ?? ''))));
        $event = strtoupper((string) ($value['event'] ?? ''));
        if (in_array($event, ['DELETED', 'PENDING_DELETION'], true)) {
            $rows->update(['status' => 'disabled', 'rejected_reason' => 'Deleted in Meta.', 'updated_at' => now()]);

            return;
        }
        $status = self::status($event);
        if ($status !== null) {
            $rows->update(['status' => $status, 'updated_at' => now(), 'rejected_reason' => $status === 'approved' ? null : self::reason($value['reason'] ?? null)]);
        }
    }

    /**
     * What a sent message needs to know, kept with the message or campaign so later edits do not change it.
     *
     * @return array{name: string, language: string, category: string, header_type: string|null, header_text: string|null, body: string, footer: string|null, buttons: list<array<string, mixed>>}
     */
    public function content(object $row): array
    {
        return ['name' => $row->name, 'language' => $row->language, 'category' => $row->category, 'header_type' => $row->header_type, 'header_text' => $row->header_text,
            'body' => $row->body, 'footer' => $row->footer, 'buttons' => json_decode($row->buttons, true)];
    }

    /** @param  array<int|string, mixed>  $values */
    public function requireSendable(object $row, array $values): void
    {
        if ($row->status !== 'approved' || $row->unsupported !== null) {
            throw new PlanConflict($row->unsupported ?? 'Only a template approved by Meta can be sent.');
        }
        foreach (self::variables($row->body) as $number) {
            if (! is_string($values[$number] ?? null) || trim($values[$number]) === '') {
                throw ValidationException::withMessages(['values.'.$number => 'Fill in the text for {{'.$number.'}}.']);
            }
        }
    }

    /** @return list<int> */
    public static function variables(string $body): array
    {
        preg_match_all('/\{\{(\d{1,3})\}\}/', $body, $found);
        $numbers = array_values(array_unique(array_map(intval(...), $found[1])));
        sort($numbers);

        return $numbers;
    }

    /** @param  array<int|string, string>  $values */
    public static function fill(string $body, array $values): string
    {
        return (string) preg_replace_callback('/\{\{(\d{1,3})\}\}/', static fn (array $match): string => isset($values[$match[1]]) ? self::clean($values[$match[1]]) : $match[0], $body);
    }

    /**
     * @param  array<string, mixed>  $content
     * @param  array<int|string, string>  $values
     * @return array<string, mixed>
     */
    public static function outgoing(array $content, array $values, ?string $mediaId, ?string $fileName): array
    {
        $components = [];
        if ($mediaId !== null) {
            $type = $content['header_type'];
            $components[] = ['type' => 'header', 'parameters' => [['type' => $type, $type => ['id' => $mediaId] + ($type === 'document' ? ['filename' => $fileName ?? 'document.pdf'] : [])]]];
        }
        $variables = self::variables($content['body']);
        if ($variables !== []) {
            $components[] = ['type' => 'body', 'parameters' => array_map(static fn (int $number): array => ['type' => 'text', 'text' => self::clean($values[$number] ?? '')], $variables)];
        }

        return ['type' => 'template', 'template' => ['name' => $content['name'], 'language' => ['code' => $content['language']]] + ($components === [] ? [] : ['components' => $components])];
    }

    /** Meta refuses line breaks and long gaps inside a variable. */
    private static function clean(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function checked(array $input, bool $submit): array
    {
        $body = trim((string) ($input['body'] ?? ''));
        $header = ($input['header'] ?? null) ?: null;
        $headerText = $header === 'text' ? trim((string) ($input['header_text'] ?? '')) : null;
        $numbers = self::variables($body);
        $samples = [];
        foreach ($numbers as $number) {
            $samples[$number] = trim((string) ($input['samples'][$number] ?? ''));
        }
        $buttons = array_map(static fn (array $button): array => ['type' => $button['type'], 'label' => trim($button['label']), 'value' => trim((string) ($button['value'] ?? ''))], array_values($input['buttons'] ?? []));
        // Meta wants all quick replies together.
        usort($buttons, static fn (array $a, array $b): int => ($a['type'] !== 'quick_reply') <=> ($b['type'] !== 'quick_reply'));
        if ($submit) {
            $problems = [];
            if ($body === '') {
                $problems['body'] = 'Write the message.';
            } elseif (preg_match('/\{\{(?!\d{1,3}\}\})/', $body) === 1 || $numbers !== ($numbers === [] ? [] : range(1, count($numbers)))) {
                $problems['body'] = 'Number the variables in order, starting with {{1}}.';
            } elseif (preg_match('/\A[\s\p{P}]*\{\{\d+\}\}|\{\{\d+\}\}[\s\p{P}]*\z/u', $body) === 1) {
                $problems['body'] = 'Meta does not allow a variable at the very start or end. Add some words around it.';
            }
            if ($header === 'text' && $headerText === '') {
                $problems['header_text'] = 'Write the header text.';
            } elseif ($headerText !== null && preg_match('/[*_~\n]|\{\{/', $headerText) === 1) {
                $problems['header_text'] = 'The header cannot have formatting, line breaks or variables.';
            }
            foreach ($samples as $number => $sample) {
                if ($sample === '') {
                    $problems['samples.'.$number] = 'Fill in this field.';
                }
            }
            foreach ($buttons as $at => $button) {
                if ($button['label'] === '') {
                    $problems['buttons.'.$at.'.label'] = 'Fill in this field.';
                }
                if ($button['type'] === 'url' && preg_match('~\Ahttps://[^\s/{}]+\.[^\s{}]+\z~i', $button['value']) !== 1) {
                    $problems['buttons.'.$at.'.value'] = 'Enter a full address that starts with https://';
                }
                if ($button['type'] === 'phone' && WhatsAppModule::phone($button['value']) === null) {
                    $problems['buttons.'.$at.'.value'] = 'Enter a phone number with 10 to 15 digits.';
                }
            }
            $types = array_count_values(array_column($buttons, 'type'));
            if (($types['phone'] ?? 0) > 1 || ($types['url'] ?? 0) > 2) {
                $problems['buttons'] = 'Meta allows one call button and two website links.';
            }
            if ($problems !== []) {
                throw ValidationException::withMessages($problems);
            }
        }

        return [
            'name' => $input['name'], 'language' => $input['language'], 'category' => $input['category'],
            'header_type' => $header, 'header_text' => $headerText, 'body' => $body, 'footer' => trim((string) ($input['footer'] ?? '')) ?: null,
            'buttons' => json_encode($buttons, JSON_THROW_ON_ERROR), 'samples' => json_encode((object) $samples, JSON_THROW_ON_ERROR),
        ];
    }

    private function submit(object $row, object $channel): void
    {
        $token = $this->accountToken($channel);
        try {
            $data = ['category' => strtoupper($row->category), 'components' => $this->components($row, $channel, $token)];
            $answer = $row->meta_id !== null
                ? $this->graph->post($token, $row->meta_id, $data)
                : $this->graph->post($token, $row->waba_id.'/message_templates', ['name' => $row->name, 'language' => $row->language] + $data);
        } catch (GraphFailure $failure) {
            $this->channels->noteFailure($channel, $failure);
            throw new GraphFailure('Saved as a draft, but not sent for review. '.$failure->getMessage(), $failure->graphCode, $failure->temporary, $failure->uncertain);
        }
        DB::table('whatsapp_templates')->where('id', $row->id)->update([
            'meta_id' => $row->meta_id ?? (is_scalar($answer['id'] ?? null) ? (string) $answer['id'] : null),
            'status' => self::status((string) ($answer['status'] ?? 'PENDING')) ?? 'pending',
            'category' => isset($answer['category']) && is_string($answer['category']) ? strtolower($answer['category']) : $row->category,
            'rejected_reason' => null, 'submitted_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function components(object $row, object $channel, string $token): array
    {
        $components = [];
        if ($row->header_type === 'text') {
            $components[] = ['type' => 'HEADER', 'format' => 'TEXT', 'text' => $row->header_text];
        } elseif ($row->header_type !== null) {
            $handle = $this->graph->uploadSample($token, $channel->app_id, $this->files->absolute((string) $row->header_path), $row->header_mime, $row->header_name);
            $components[] = ['type' => 'HEADER', 'format' => strtoupper($row->header_type), 'example' => ['header_handle' => [$handle]]];
        }
        $samples = array_values((array) json_decode($row->samples, true));
        $components[] = ['type' => 'BODY', 'text' => $row->body] + ($samples === [] ? [] : ['example' => ['body_text' => [$samples]]]);
        if ($row->footer !== null) {
            $components[] = ['type' => 'FOOTER', 'text' => $row->footer];
        }
        $buttons = array_map(static fn (array $button): array => ['type' => self::BUTTONS[$button['type']], 'text' => $button['label']] + match ($button['type']) {
            'url' => ['url' => $button['value']],
            'phone' => ['phone_number' => '+'.WhatsAppModule::phone($button['value'])],
            default => [],
        }, json_decode($row->buttons, true));

        return $buttons === [] ? $components : [...$components, ['type' => 'BUTTONS', 'buttons' => $buttons]];
    }

    private function syncAccount(object $channel, string $token): int
    {
        $seen = [];
        $after = null;
        for ($page = 0; $page < 30; $page++) {
            $answer = $this->graph->get($token, $channel->waba_id.'/message_templates', array_filter([
                'fields' => 'id,name,language,status,category,components,rejected_reason', 'limit' => 100, 'after' => $after]));
            foreach (is_array($answer['data'] ?? null) ? $answer['data'] : [] as $template) {
                if (is_array($template) && is_scalar($template['id'] ?? null) && is_string($template['name'] ?? null) && is_string($template['language'] ?? null)) {
                    $seen[] = (string) $template['id'];
                    $this->store($channel, $template);
                }
            }
            $after = $answer['paging']['cursors']['after'] ?? null;
            if (! isset($answer['paging']['next']) || ! is_string($after)) {
                // Only a complete list proves that a template is gone.
                $gone = DB::table('whatsapp_templates')->where('tenant_id', $this->context->id())->where('waba_id', $channel->waba_id)->whereNotNull('meta_id')
                    ->when($seen !== [], fn (Builder $rows) => $rows->whereNotIn('meta_id', $seen))->get(['id', 'header_path']);
                DB::table('whatsapp_templates')->whereIn('id', $gone->pluck('id'))->delete();
                $gone->each(fn (object $row) => $this->files->discard($row->header_path));
                break;
            }
        }

        return count($seen);
    }

    /** @param  array<string, mixed>  $template */
    private function store(object $channel, array $template): void
    {
        $fields = ['meta_id' => (string) $template['id'], 'category' => strtolower((string) ($template['category'] ?? 'utility')), 'status' => self::status((string) ($template['status'] ?? '')) ?? 'pending',
            'header_type' => null, 'header_text' => null, 'body' => '', 'footer' => null, 'unsupported' => null];
        $fields['rejected_reason'] = $fields['status'] === 'approved' ? null : self::reason($template['rejected_reason'] ?? null);
        $buttons = [];
        $samples = [];
        foreach (is_array($template['components'] ?? null) ? $template['components'] : [] as $part) {
            $text = (string) ($part['text'] ?? '');
            switch (strtoupper((string) ($part['type'] ?? ''))) {
                case 'HEADER':
                    $format = strtolower((string) ($part['format'] ?? 'text'));
                    in_array($format, self::HEADERS, true) ? $fields['header_type'] = $format : $fields['unsupported'] = 'This header type can only be sent from WhatsApp Manager.';
                    $fields['header_text'] = $format === 'text' ? Str::limit($text, 60, '') : null;
                    if (str_contains($text, '{{')) {
                        $fields['unsupported'] = 'A header with a variable can only be sent from WhatsApp Manager.';
                    }
                    break;
                case 'BODY':
                    $fields['body'] = $text;
                    foreach (array_values(is_array($part['example']['body_text'][0] ?? null) ? $part['example']['body_text'][0] : []) as $at => $sample) {
                        $samples[$at + 1] = (string) $sample;
                    }
                    if (preg_match('/\{\{(?!\d{1,3}\}\})/', $text) === 1) {
                        $fields['unsupported'] = 'Templates with named variables can only be sent from WhatsApp Manager.';
                    }
                    break;
                case 'FOOTER':
                    $fields['footer'] = Str::limit($text, 60, '');
                    break;
                case 'BUTTONS':
                    foreach (is_array($part['buttons'] ?? null) ? $part['buttons'] : [] as $button) {
                        $type = array_search(strtoupper((string) ($button['type'] ?? '')), self::BUTTONS, true);
                        $target = (string) ($button['url'] ?? $button['phone_number'] ?? '');
                        if ($type === false || str_contains($target, '{{')) {
                            $fields['unsupported'] = 'One of its buttons can only be sent from WhatsApp Manager.';
                        }
                        $buttons[] = ['type' => $type ?: 'quick_reply', 'label' => (string) ($button['text'] ?? ''), 'value' => $target];
                    }
                    break;
            }
        }
        if ($fields['category'] === 'authentication') {
            $fields['unsupported'] = 'Login code templates cannot be sent from here.';
        }
        $fields += ['buttons' => json_encode($buttons, JSON_THROW_ON_ERROR), 'samples' => json_encode((object) $samples, JSON_THROW_ON_ERROR)];
        $key = ['tenant_id' => $this->context->id(), 'waba_id' => $channel->waba_id, 'name' => mb_substr($template['name'], 0, 191), 'language' => $template['language']];
        $existing = DB::table('whatsapp_templates')->where($key)->first();
        if ($existing === null) {
            DB::table('whatsapp_templates')->insert($fields + $key + ['public_id' => (string) Str::ulid(), 'channel_id' => $channel->id, 'created_at' => now(), 'updated_at' => now()]);

            return;
        }
        // "Updated" should show when the template changed, not when someone pressed Sync.
        $changed = array_filter($fields, static fn (mixed $value, string $name): bool => in_array($name, ['buttons', 'samples'], true)
            ? json_decode($existing->{$name}, true) !== json_decode((string) $value, true) : $existing->{$name} !== $value, ARRAY_FILTER_USE_BOTH);
        if ($changed !== []) {
            DB::table('whatsapp_templates')->where('id', $existing->id)->update($changed + ['updated_at' => now()]);
        }
    }

    private function accountToken(object $channel): string
    {
        WhatsAppModule::requirePlan($this->context->id());

        return $this->channels->token($channel);
    }

    private static function status(string $meta): ?string
    {
        return match (strtoupper($meta)) {
            'APPROVED', 'REINSTATED', 'UNPAUSED' => 'approved',
            'PENDING', 'IN_APPEAL' => 'pending',
            'REJECTED' => 'rejected',
            'PAUSED' => 'paused',
            'DISABLED', 'LIMIT_EXCEEDED', 'ARCHIVED', 'DELETED', 'PENDING_DELETION' => 'disabled',
            default => null,
        };
    }

    private static function reason(mixed $reason): ?string
    {
        $reason = is_string($reason) ? strtoupper(trim($reason)) : '';

        return match ($reason) {
            '', 'NONE' => null,
            'ABUSIVE_CONTENT' => 'Meta found content that breaks its rules.',
            'INCORRECT_CATEGORY', 'TAG_CONTENT_MISMATCH' => 'The category does not fit the message. Choose another category, then submit it again.',
            'INVALID_FORMAT' => 'The format is wrong. Check the variables and the special characters.',
            'SCAM' => 'Meta thinks the message could mislead people. Say clearly who you are and why you write.',
            'PROMOTIONAL' => 'The message reads like an offer. Submit it as Marketing.',
            default => Str::limit(Str::ucfirst(Str::lower(str_replace('_', ' ', $reason))), 280).'.',
        };
    }
}
