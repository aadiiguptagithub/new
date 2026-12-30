<?php

namespace App\Http\Controllers\Workspace\WhatsApp;

use App\Domain\Identity\Permission;
use App\Domain\WhatsApp\Templates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Message templates: drafts, review by Meta, copies and the list from Meta. */
final class TemplateController extends WhatsAppController
{
    public function __construct(private readonly Templates $templates) {}

    public function index(Request $request): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);

        return response()->json(['data' => $this->templates->all()]);
    }

    public function store(Request $request): JsonResponse
    {
        return $this->save($request, null);
    }

    /** POST, because a form with a file cannot be sent any other way. */
    public function update(Request $request, string $template): JsonResponse
    {
        return $this->save($request, $template);
    }

    public function duplicate(Request $request, string $template): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);

        return response()->json(['data' => $this->templates->present($this->templates->duplicate($this->templates->find($template), $viewer->userId))], 201);
    }

    public function destroy(Request $request, string $template): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);
        $this->templates->delete($this->templates->find($template));

        return response()->json(['deleted' => true]);
    }

    public function sync(Request $request): JsonResponse
    {
        $this->enter($request, Permission::ManageCompany);

        return response()->json(['templates' => $this->templates->sync()]);
    }

    private function save(Request $request, ?string $template): JsonResponse
    {
        $viewer = $this->enter($request, Permission::ManageCompany);
        $input = $request->validate([
            'channel' => ['required', 'ulid'],
            'name' => ['required', 'string', 'max:180', 'regex:/\A[a-z0-9_]+\z/'],
            'language' => ['required', 'string', Rule::in(array_keys(Templates::LANGUAGES))],
            'category' => ['required', 'in:marketing,utility'],
            'header' => ['nullable', Rule::in(Templates::HEADERS)], 'header_text' => ['nullable', 'string', 'max:60'],
            'header_file' => ['nullable', 'file', 'max:'.config('whatsapp.upload_kilobytes')],
            'body' => ['nullable', 'string', 'max:1024'], 'footer' => ['nullable', 'string', 'max:60'],
            'buttons' => ['nullable', 'array', 'max:10'], 'buttons.*.type' => ['required', 'in:quick_reply,url,phone'],
            'buttons.*.label' => ['nullable', 'string', 'max:25'], 'buttons.*.value' => ['nullable', 'string', 'max:2000'],
            'samples' => ['nullable', 'array', 'max:50'], 'samples.*' => ['nullable', 'string', 'max:200'],
            'submit' => ['nullable', 'boolean'],
        ], [
            'name.regex' => 'Use small letters, numbers and underscores only.', 'header_file.max' => 'Choose a file up to 5 MB.',
            'header_file.uploaded' => 'The file could not be uploaded. Choose a file up to 5 MB.', 'body.max' => 'The message can have up to 1,024 characters.',
        ]);
        $input['buttons'] = array_map(static fn (array $button): array => ['type' => $button['type'], 'label' => (string) ($button['label'] ?? ''), 'value' => $button['value'] ?? null], array_values($input['buttons'] ?? []));
        $input['samples'] ??= [];
        $row = $this->templates->save($input, $request->file('header_file'), $request->boolean('submit'), $viewer->userId, $template === null ? null : $this->templates->find($template));

        return response()->json(['data' => $this->templates->present($row)], $template === null ? 201 : 200);
    }
}
