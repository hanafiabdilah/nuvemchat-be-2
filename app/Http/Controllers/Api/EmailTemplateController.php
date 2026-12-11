<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\EmailTemplate;
use App\Models\GalleryAsset;
use App\Models\User;
use App\Services\Email\EmailHtml;
use App\Services\Message\Handlers\EmailHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * E-mail templates: a subject, an HTML body with per-person tokens
 * ({{contact.first_name}}…, filled for each recipient when the mail goes out),
 * and Gallery files to attach.
 *
 * Two kinds in one list. The workspace's (`scope: workspace`) are written by
 * whoever holds `email-templates.manage` and used by everyone — they are the
 * words the business sends in its own name. Personal ones (`scope: personal`)
 * need no permission and are seen by their author only.
 */
class EmailTemplateController extends Controller
{
    public function index(Request $request)
    {
        $user = $request->user();
        $templates = EmailTemplate::query()
            ->availableTo($user)
            ->with('creator:id,name')
            ->orderBy('name')
            ->get();

        $assets = $this->assets($user, $templates->flatMap(fn (EmailTemplate $template) => $template->attachmentIds())->unique()->all());

        return response()->json([
            'data' => $templates->map(fn (EmailTemplate $template) => $this->present($template, $user, $assets))->values(),
            'can_manage_shared' => $user->can('email-templates.manage'),
        ]);
    }

    public function store(Request $request)
    {
        $user = $request->user();
        $data = $this->validated($request, $user);

        $template = EmailTemplate::create([
            ...$data,
            'tenant_id' => $user->tenant_id,
            'created_by' => $user->id,
        ]);

        return response()->json(['data' => $this->presentOne($template->load('creator:id,name'), $user)], 201);
    }

    public function update(Request $request, int $id)
    {
        $user = $request->user();
        $template = $this->editable($user, $id);
        $template->update($this->validated($request, $user, $template));

        return response()->json(['data' => $this->presentOne($template->refresh()->load('creator:id,name'), $user)]);
    }

    public function destroy(Request $request, int $id)
    {
        $this->editable($request->user(), $id)->delete();

        return response()->json(['message' => 'Deleted']);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, User $user, ?EmailTemplate $template = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'subject' => ['nullable', 'string', 'max:255'],
            'html' => ['required', 'string', 'max:'.EmailHtml::MAX_LENGTH],
            'format' => ['nullable', Rule::in(EmailHtml::FORMATS)],
            'scope' => ['required', Rule::in(['workspace', 'personal'])],
            'attachments' => ['nullable', 'array', 'max:'.EmailHandler::MAX_GALLERY_ATTACHMENTS],
            'attachments.*' => ['integer'],
        ]);

        if ($data['scope'] === 'workspace' && ! $user->can('email-templates.manage')) {
            throw ValidationException::withMessages([
                'scope' => 'Só quem gerencia os modelos de e-mail da empresa pode salvar um modelo para todos.',
            ]);
        }

        $format = ($data['format'] ?? null) === EmailHtml::FORMAT_HTML ? EmailHtml::FORMAT_HTML : EmailHtml::FORMAT_EDITOR;
        $html = EmailHtml::clean($data['html'], $format);

        if ($html === null) {
            throw ValidationException::withMessages(['html' => 'Escreva o conteúdo do modelo.']);
        }

        $ids = array_values(array_unique(array_map('intval', $data['attachments'] ?? [])));
        $assets = $this->assets($user, $ids);

        if ($assets->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'attachments' => 'Um dos arquivos da galeria não está mais disponível. Remova-o e tente de novo.',
            ]);
        }

        if ($assets->sum('size_bytes') > EmailHandler::MAX_GALLERY_BYTES) {
            throw ValidationException::withMessages([
                'attachments' => 'Os arquivos da galeria passam de 25 MB juntos, o limite da maioria dos servidores de e-mail.',
            ]);
        }

        return [
            'name' => trim($data['name']),
            'subject' => trim((string) ($data['subject'] ?? '')) ?: null,
            'html' => $html,
            'format' => $format,
            'attachments' => $ids === [] ? null : $ids,
            'user_id' => $data['scope'] === 'workspace' ? null : ($template && ! $template->isShared() ? $template->user_id : $user->id),
        ];
    }

    private function editable(User $user, int $id): EmailTemplate
    {
        $template = EmailTemplate::query()->availableTo($user)->findOrFail($id);

        if (! $template->isEditableBy($user)) {
            abort(response()->json([
                'message' => 'Você não pode alterar este modelo.',
                'code' => 'forbidden',
            ], 403));
        }

        return $template;
    }

    /**
     * The workspace's permanent Gallery rows among these ids. A chat
     * attachment's file is deleted on its own clock; a template pointing at it
     * would start failing a month later.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, GalleryAsset>
     */
    private function assets(User $user, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return GalleryAsset::query()
            ->forTenant((int) $user->tenant_id)
            ->permanent()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');
    }

    private function presentOne(EmailTemplate $template, User $user): array
    {
        return $this->present($template, $user, $this->assets($user, $template->attachmentIds()));
    }

    /** @param  Collection<int, GalleryAsset>  $assets */
    private function present(EmailTemplate $template, User $user, Collection $assets): array
    {
        return [
            'id' => $template->id,
            'name' => $template->name,
            'subject' => $template->subject,
            'html' => $template->html,
            'format' => $template->format === EmailHtml::FORMAT_HTML ? EmailHtml::FORMAT_HTML : EmailHtml::FORMAT_EDITOR,
            'scope' => $template->isShared() ? 'workspace' : 'personal',
            'can_edit' => $template->isEditableBy($user),
            // A file deleted from the gallery after the template was written is
            // listed as missing, so the template can be fixed instead of failing
            // at send time.
            'attachments' => collect($template->attachmentIds())->map(function (int $id) use ($assets) {
                $asset = $assets->get($id);

                return $asset ? [
                    'id' => $asset->id,
                    'name' => $asset->downloadName(),
                    'mime_type' => $asset->mime_type,
                    'size_bytes' => (int) $asset->size_bytes,
                    'type' => $asset->type?->value,
                    'url' => $asset->publicUrl(),
                    'missing' => false,
                ] : ['id' => $id, 'name' => null, 'missing' => true];
            })->values(),
            'created_by' => $template->creator?->name,
            'updated_at' => $template->updated_at?->toIso8601String(),
        ];
    }
}
