<?php

namespace App\Services\V1\SendMessage;

use App\Enums\Connection\Channel;
use App\Enums\Message\MessageType;
use App\Services\Message\OutboundMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What one call to POST /v1/send-message asks to send: a text, or a file
 * named by URL with an optional caption — a sticker is one more kind of file —
 * or, on WhatsApp Official, an approved message template.
 *
 * Every channel's handler reads its message through here, so the shape of the
 * body — `type`, `message`, `media_url`, `filename` — and what each channel can
 * do with it are decided in one place. ⚠️ The reference on the Developer page
 * (nuvemchat-fe-2 `pages/Developer.tsx`, SendMessageDocs) prints the two
 * tables below; change them together.
 *
 * The file is always a URL the channel (or, for Discord and TikTok, this
 * server) fetches. A multipart upload was left out on purpose: the integrator
 * already has the file somewhere public, and a second way to send the same
 * bytes would be a second set of size and type rules to keep in step.
 */
final class OutgoingMessage
{
    /** What `type` accepts. Absent means text — how every integration written before media read. */
    public const TYPES = ['text', 'image', 'video', 'audio', 'document', 'sticker', 'template'];

    /**
     * Channels that send an approved template. Templates are a Cloud API
     * concept: they are the only way WhatsApp Official lets a business write
     * first, or again after 24 hours of silence — a plain text there is refused.
     */
    public const TEMPLATE_CHANNELS = [Channel::WhatsappOfficial];

    /**
     * The one format a sticker can travel in on every channel that sends one:
     * WhatsApp draws nothing else as a sticker, and Telegram fetches only a
     * .WEBP from a URL (its animated .TGS and video .WEBM stickers must be
     * uploaded).
     */
    public const STICKER_EXTENSION = 'webp';

    /**
     * @param  array{name: string, language: string, components?: array<int, mixed>}|null  $template
     * @param  string|null  $assignTo  `assign_to` as the caller wrote it: the e-mail
     *                                 or id of the workspace user the thread goes to.
     *                                 Read by SentMessageRecorder through ApiAssignee.
     */
    private function __construct(
        public readonly string $type,
        public readonly ?string $text,
        public readonly ?OutboundMedia $media,
        private readonly ?string $filenameOverride,
        public readonly ?array $template = null,
        public readonly ?string $assignTo = null,
    ) {}

    /**
     * Media each channel sends through the API. Text goes everywhere.
     *
     * TikTok's gap is the platform's: its messaging API takes text and images
     * only. Stickers go where the channel has a sticker message that takes a
     * file — WhatsApp (both routes) and Telegram. Instagram and Messenger only
     * send their own built-in stickers (the like heart, a Facebook sticker id),
     * and a Discord bot only the stickers of a server it is in, so none of the
     * three can send the image the integrator points at.
     *
     * @return list<string>
     */
    public static function mediaTypes(Channel $channel): array
    {
        return match ($channel) {
            Channel::WhatsappOfficial,
            Channel::WhatsappApiway,
            Channel::Telegram => ['image', 'video', 'audio', 'document', 'sticker'],
            Channel::Instagram,
            Channel::Messenger,
            Channel::Discord => ['image', 'video', 'audio', 'document'],
            Channel::TikTok => ['image'],
            default => [],
        };
    }

    /**
     * Media that carries `message` as its caption.
     *
     * WhatsApp has no caption on audio, Instagram, Messenger and TikTok have
     * none on anything, and no channel puts one on a sticker. There a caption is refused rather than dropped:
     * an image that silently lost the sentence it was sent with reads to the
     * customer as a different message, and the integrator never learns why.
     *
     * @return list<string>
     */
    public static function captionTypes(Channel $channel): array
    {
        return match ($channel) {
            Channel::WhatsappOfficial, Channel::WhatsappApiway => ['image', 'video', 'document'],
            Channel::Telegram, Channel::Discord => ['image', 'video', 'audio', 'document'],
            default => [],
        };
    }

    /**
     * Validate the body and read the message out of it.
     *
     * @param  array<string, mixed>  $recipientRules  The channel's own addressing
     *                                                fields (`to`, `phone`, `chat_id`…), checked in the
     *                                                same pass so a body with two problems hears about both.
     *
     * @throws ValidationException
     */
    public static function fromData(Channel $channel, array $data, array $recipientRules): self
    {
        $type = $data['type'] ?? 'text';
        $isText = $type === 'text';
        $isTemplate = $type === 'template';
        $assignTo = isset($data['assign_to']) && is_scalar($data['assign_to']) && trim((string) $data['assign_to']) !== ''
            ? trim((string) $data['assign_to'])
            : null;

        validator($data, $recipientRules + [
            // Required as soon as a file is named: a media_url sent without it
            // would otherwise be read as a text and the file silently dropped.
            'type' => ['nullable', 'string', 'required_with:media_url', Rule::in(self::TYPES)],
            // A template's wording is the one Meta approved; a `message` next
            // to it would be text the customer never sees.
            'message' => ['nullable', 'string', Rule::requiredIf($isText), Rule::prohibitedIf($isTemplate)],
            'media_url' => [
                'nullable',
                'string',
                'max:2048',
                'url:http,https',
                Rule::requiredIf(! $isText && ! $isTemplate),
                // Only when `type` says text or template out loud — a missing
                // `type` is already reported above, once.
                Rule::prohibitedIf(in_array($data['type'] ?? null, ['text', 'template'], true)),
            ],
            'filename' => ['nullable', 'string', 'max:150'],
            'template' => ['nullable', 'array', Rule::requiredIf($isTemplate), Rule::prohibitedIf(! $isTemplate)],
            'template.name' => ['required_with:template', 'string', 'max:512'],
            'template.language' => ['required_with:template', 'string', 'max:15'],
            'template.components' => ['nullable', 'array'],
            'assign_to' => ['nullable', 'max:255'],
        ])->validate();

        if ($isText) {
            return new self('text', $data['message'], null, null, assignTo: $assignTo);
        }

        if ($isTemplate) {
            if (! in_array($channel, self::TEMPLATE_CHANNELS, true)) {
                throw ValidationException::withMessages([
                    'type' => 'O '.self::channelLabel($channel).' não envia template. Templates são do WhatsApp Oficial; aqui envie type text.',
                ]);
            }

            return new self('template', null, null, null, array_filter([
                'name' => (string) $data['template']['name'],
                'language' => (string) $data['template']['language'],
                'components' => ! empty($data['template']['components']) ? array_values($data['template']['components']) : null,
            ], fn ($value) => $value !== null), $assignTo);
        }

        $label = self::channelLabel($channel);

        if (! in_array($type, self::mediaTypes($channel), true)) {
            $accepted = array_map(fn (string $t) => self::typeLabel($t), ['text', ...self::mediaTypes($channel)]);

            throw ValidationException::withMessages([
                'type' => "O {$label} não envia " . self::typeLabel($type) . ' pela API. Tipos aceitos: ' . implode(', ', $accepted) . '.',
            ]);
        }

        $caption = $data['message'] ?? null;

        if ($caption !== null && ! in_array($type, self::captionTypes($channel), true)) {
            throw ValidationException::withMessages([
                'message' => "O {$label} não aceita legenda em " . self::typeLabel($type)
                    . '. Envie a mídia sem message e o texto em outra requisição, com type text.',
            ]);
        }

        // The SSRF check lives in here (a media_url pointing inside our own
        // network is refused as a 422 on that field) — every send path funnels
        // through it, and so does this one.
        $media = OutboundMedia::fromData(['media_url' => $data['media_url']], 'file');

        // Judged from the URL alone: the channel fetches it, not us, and
        // downloading every sticker to look at it would buy a round trip on a
        // path that otherwise never touches the file. So only a name that says
        // something else is refused — a URL with no extension (`?id=42`) goes
        // through and is the channel's to judge. Refused rather than passed on
        // because WhatsApp accepts the request and fails the message later, in
        // a status webhook the integrator never sees.
        if ($type === 'sticker' && $media->extension !== '' && $media->extension !== self::STICKER_EXTENSION) {
            throw ValidationException::withMessages([
                'media_url' => 'A figurinha precisa ser um arquivo WebP (.webp). O endereço informado é um .' . $media->extension . '.',
            ]);
        }

        $filename = isset($data['filename']) ? trim(basename(str_replace('\\', '/', $data['filename']))) : null;

        return new self($type, $caption, $media, $filename !== '' ? $filename : null, assignTo: $assignTo);
    }

    public function isText(): bool
    {
        return $this->type === 'text';
    }

    public function isTemplate(): bool
    {
        return $this->type === 'template';
    }

    /**
     * The template as the Cloud API takes it: `language` is an object there,
     * a plain code in our body.
     *
     * @return array<string, mixed>
     */
    public function templatePayload(): array
    {
        return array_filter([
            'name' => $this->template['name'],
            'language' => ['code' => $this->template['language']],
            'components' => $this->template['components'] ?? null,
        ], fn ($value) => $value !== null);
    }

    public function messageType(): MessageType
    {
        return MessageType::from($this->type);
    }

    /** The text that rides with the file, if any. */
    public function caption(): ?string
    {
        return $this->isText() || $this->isTemplate() ? null : $this->text;
    }

    public function url(): string
    {
        return $this->media->url;
    }

    /**
     * The name the customer sees on a document: the one the integrator gave,
     * else the last segment of the URL.
     */
    public function filename(): string
    {
        return $this->filenameOverride ?? $this->media->filename;
    }

    public function extension(): string
    {
        return strtolower(pathinfo($this->filename(), PATHINFO_EXTENSION) ?: $this->media->extension);
    }

    /**
     * The file itself, for the two channels that will not fetch a URL
     * (Discord, TikTok). It is a temp file: the caller unlinks it.
     *
     * Named after `filename` on a document when one was given; otherwise the
     * download's own name, which gains an extension from the Content-Type
     * when the URL had none.
     *
     * A file that cannot be fetched is the caller's address, not our failure,
     * so it comes back as a 422 on `media_url`.
     *
     * @throws ValidationException
     */
    public function download(): UploadedFile
    {
        $file = $this->media->toUploadedFile();

        if (! $file) {
            throw ValidationException::withMessages([
                'media_url' => 'Não foi possível baixar o arquivo de media_url. Confira se o endereço está acessível sem login.',
            ]);
        }

        if ($this->type === 'document' && $this->filenameOverride !== null) {
            return new UploadedFile($file->getRealPath(), $this->filenameOverride, $file->getClientMimeType(), null, true);
        }

        return $file;
    }

    private static function typeLabel(string $type): string
    {
        return match ($type) {
            'text' => 'texto',
            'image' => 'imagem',
            'video' => 'vídeo',
            'audio' => 'áudio',
            'document' => 'documento',
            'sticker' => 'figurinha',
            'template' => 'template',
            default => $type,
        };
    }

    private static function channelLabel(Channel $channel): string
    {
        return match ($channel) {
            Channel::WhatsappOfficial => 'WhatsApp Oficial',
            Channel::WhatsappApiway => 'WhatsApp API Way',
            Channel::Instagram => 'Instagram',
            Channel::Messenger => 'Messenger',
            Channel::Telegram => 'Telegram',
            Channel::Discord => 'Discord',
            Channel::TikTok => 'TikTok',
            default => $channel->value,
        };
    }
}
