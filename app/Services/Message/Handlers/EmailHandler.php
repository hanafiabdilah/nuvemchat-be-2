<?php

namespace App\Services\Message\Handlers;

use App\Enums\Message\MessageType;
use App\Enums\Message\SenderType;
use App\Exceptions\ConnectionException;
use App\Models\Conversation;
use App\Models\GalleryAsset;
use App\Models\Message;
use App\Services\Broadcast\VariableResolver;
use App\Services\Email\EmailHtml;
use App\Services\Email\EmailInboxClientFactory;
use App\Services\Email\EmailSmtpTransportFactory;
use App\Services\Email\Ses\CampaignEmail;
use App\Services\Email\Ses\SesMailer;
use App\Services\Media\MediaFilename;
use App\Services\Media\MediaStorage;
use App\Services\Message\Contracts\MarksMessagesAsRead;
use App\Services\Message\MessageHandlerInterface;
use Carbon\Carbon;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;

class EmailHandler implements MessageHandlerInterface, MarksMessagesAsRead
{
    /** Gallery files one mail may carry (a template's presentation, a price list). */
    public const MAX_GALLERY_ATTACHMENTS = 10;

    /** Their combined size. Most mail servers refuse a message past ~25 MB. */
    public const MAX_GALLERY_BYTES = 25 * 1024 * 1024;

    public function getMessageId(array $payload): string
    {
        return $payload['message_id'];
    }

    public function getMessageSentAt(array $payload): Carbon
    {
        return isset($payload['date'])
            ? Carbon::createFromTimestamp((int) $payload['date'])
            : Carbon::now();
    }

    public function handleSendMessage(Conversation $conversation, array $data): ?Message
    {
        // E-mail reply may carry text and/or multiple file attachments.
        validator($data, [
            'message' => ['required_without_all:attachments,html,gallery_attachments', 'nullable', 'string'],
            'html' => ['nullable', 'string', 'max:'.EmailHtml::MAX_LENGTH],
            'html_format' => ['nullable', Rule::in(EmailHtml::FORMATS)],
            'attachments' => ['nullable', 'array', 'max:20'],
            'attachments.*' => ['file', 'max:25600'],
            'gallery_attachments' => ['nullable', 'array', 'max:'.self::MAX_GALLERY_ATTACHMENTS],
            'gallery_attachments.*' => ['integer'],
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        return $this->sendEmailReply($conversation, $data, MessageType::Text);
    }

    public function handleSendImage(Conversation $conversation, array $data): ?Message
    {
        $this->rejectRemoteAttachment($data);

        validator($data, [
            'image' => 'required|image|mimes:jpeg,png,jpg,gif,webp|max:10240',
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        return $this->sendEmailReply($conversation, $data, MessageType::Image, 'image');
    }

    public function handleSendAudio(Conversation $conversation, array $data): ?Message
    {
        $this->rejectRemoteAttachment($data);

        validator($data, [
            // mp4: an iPhone recording that sniffs as video/mp4 (see TelegramHandler).
            'audio' => 'required|file|mimes:ogg,mp3,wav,m4a,mp4,opus,webm|max:16384',
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        return $this->sendEmailReply($conversation, $data, MessageType::Audio, 'audio');
    }

    public function handleSendVideo(Conversation $conversation, array $data): ?Message
    {
        $this->rejectRemoteAttachment($data);

        validator($data, [
            'video' => 'required|file|mimes:mp4,avi,mov,wmv,flv,webm,mkv|max:'.\App\Enums\Connection\Channel::Email->videoMaxKilobytes(),
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        return $this->sendEmailReply($conversation, $data, MessageType::Video, 'video');
    }

    public function handleSendDocument(Conversation $conversation, array $data): ?Message
    {
        $this->rejectRemoteAttachment($data);

        validator($data, [
            'document' => 'required|file|mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar,csv|max:102400',
            'message' => 'nullable|string',
            'replied_message_id' => 'nullable|integer|exists:messages,id',
        ])->validate();

        return $this->sendEmailReply($conversation, $data, MessageType::Document, 'document');
    }

    public function handleEditMessage(Message $message, array $data): ?Message
    {
        throw new \RuntimeException('E-mail enviado nao pode ser editado/apagado');
    }

    public function handleDeleteMessage(Message $message): bool
    {
        throw new \RuntimeException('E-mail enviado nao pode ser editado/apagado');
    }

    /**
     * Send a brand-new e-mail (compose), not a reply: an explicit subject and
     * body, no quoted original and no In-Reply-To/References threading headers.
     * The conversation must already carry the recipient on its contact.
     *
     * When $html is given (the dashboard's editor), it is the body and $body is
     * ignored: the plain-text part is derived from the HTML, so the two parts
     * of one mail never say different things.
     *
     * Template tokens ({{contact.first_name}}…) are filled for the recipient
     * here, so a template works the same in the composer as in a campaign.
     * Gallery files ($galleryAttachmentIds) are attached by reference: the
     * message points at the asset instead of storing its own copy.
     *
     * @param array<int, UploadedFile> $attachments
     * @param array<int, int|string> $galleryAttachmentIds
     */
    public function sendNewEmail(Conversation $conversation, string $subject, string $body, array $attachments = [], ?string $html = null, array $galleryAttachmentIds = [], string $htmlFormat = EmailHtml::FORMAT_EDITOR, ?CampaignEmail $campaign = null): Message
    {
        $connection = $conversation->connection;
        $credentials = $this->credentials($connection->credentials ?? []);
        $password = $this->decryptPassword($credentials);
        $recipient = $this->recipientEmail($conversation);
        $gallery = $this->galleryAttachments($conversation, $galleryAttachmentIds);
        $personName = (string) ($conversation->contact?->name ?? '');

        $html = is_string($html) ? EmailHtml::clean(VariableResolver::fill($html, $personName, $recipient, html: true), $htmlFormat) : null;
        $newText = $html !== null ? EmailHtml::toText($html) : trim(VariableResolver::fill($body, $personName, $recipient));
        // What leaves the mail carries the unsubscribe footer; what the inbox
        // keeps (body, html_path) is the message as it was written.
        $sentText = $campaign ? $newText.$campaign->textFooter() : $newText;
        $subject = trim(VariableResolver::fill($subject, $personName, $recipient));
        if ($subject === '') {
            $subject = '(no subject)';
        }
        $messageId = $this->generateMessageId($credentials['email']);

        $email = (new Email())
            ->from(new Address($credentials['email'], $connection->name ?: $credentials['email']))
            ->to(new Address($recipient, $conversation->contact?->name ?: ''))
            ->subject($subject)
            ->text($sentText);

        if ($html !== null) {
            $email->html(EmailHtml::outgoing($html, $htmlFormat, $campaign?->htmlFooter() ?? ''));
        } elseif ($campaign) {
            // A plain-text campaign still gets an HTML part, so the footer's
            // link is a link and not a URL to copy.
            $email->html(EmailHtml::outgoing(nl2br(e($newText)), EmailHtml::FORMAT_EDITOR, $campaign->htmlFooter()));
        }

        $email->getHeaders()->addIdHeader('Message-ID', $messageId);

        if ($campaign) {
            // RFC 2369 + RFC 8058: the unsubscribe button Gmail, Yahoo and
            // Apple Mail draw beside the sender, and the one-click POST it
            // sends. Required by Gmail and Yahoo from bulk senders.
            $email->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$campaign->unsubscribeUrl.'>');
            $email->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
        }

        $files = array_values(array_filter($attachments, fn ($file) => $file instanceof UploadedFile));
        $this->attachFilesToEmail($email, $files);
        $this->attachGalleryFiles($email, $gallery);

        $sesMessageId = null;

        if ($campaign?->viaSes) {
            $sesMessageId = $this->deliverViaSes($conversation, $credentials['email'], $recipient, $email, $campaign);
        } else {
            $this->deliver($conversation, $credentials, $password, $email);
        }

        $storedAttachments = [...$this->storeFiles($messageId, $files), ...$this->galleryAttachmentMeta($gallery)];

        $emailMeta = [
            'subject' => $subject,
            'from' => $credentials['email'],
            'to' => [$recipient],
            'message_id' => $messageId,
        ];
        if ($sesMessageId !== null) {
            // Amazon SES may rewrite Message-ID; replies are matched on it too
            // (EmailInboxSynchronizer), and every SES event names this id.
            $emailMeta['ses_message_id'] = $sesMessageId;
        }
        if ($storedAttachments !== []) {
            $emailMeta['attachments'] = $storedAttachments;
        }
        if ($html !== null) {
            $emailMeta['html_path'] = $this->storeHtml(EmailHtml::kept($html, $htmlFormat));
        }

        $message = $conversation->messages()->create([
            'external_id' => $messageId,
            'sender_type' => SenderType::Outgoing,
            'message_type' => MessageType::Text,
            'body' => $newText,
            'attachment' => $storedAttachments[0]['path'] ?? null,
            'sent_at' => now(),
            'delivery_at' => now(),
            'meta' => ['email' => $emailMeta],
        ]);

        return $message->refresh();
    }

    /**
     * Forward an e-mail already in the inbox (received or sent) to someone
     * new, with the files it carried.
     *
     * A forward is a new mail, not a reply: its own thread with the recipient,
     * no In-Reply-To/References (the recipient never saw the original thread).
     * The original goes below the agent's note under the usual "Mensagem
     * encaminhada" header, and its HTML is kept when there is one — a forward
     * flattened to plain text loses tables, links and the inline images that
     * make an invoice or a contract readable.
     *
     * Attachments are read back from our own storage, so only the ones still
     * on disk can travel. $skip names the ones the agent left out (by position
     * in meta.email.attachments); any other that cannot be read is refused
     * rather than silently dropped — a forward missing the contract it was
     * sent to deliver is worse than one that says so before leaving.
     *
     * Inline images keep their Content-ID when the HTML refers to them, so the
     * recipient sees them in place instead of as loose files.
     *
     * @param  array<int, int>  $skip
     * @param  array<int, UploadedFile>  $extraFiles
     */
    public function forwardEmail(
        Conversation $conversation,
        Message $source,
        string $subject,
        string $note,
        array $skip = [],
        array $extraFiles = [],
    ): Message {
        $connection = $conversation->connection;
        $credentials = $this->credentials($connection->credentials ?? []);
        $password = $this->decryptPassword($credentials);
        $recipient = $this->recipientEmail($conversation);
        $original = (array) ($source->meta['email'] ?? []);

        $note = trim($note);
        $subject = trim($subject) ?: self::forwardSubject($original['subject'] ?? null);
        $messageId = $this->generateMessageId($credentials['email']);
        $header = $this->forwardHeader($source, $original);

        $text = ltrim(($note === '' ? '' : $note."\n\n").$header."\n\n".trim((string) $source->body));
        $html = $this->forwardHtml($note, $header, $original);

        $kept = $this->keptAttachments($original, $skip);

        $email = (new Email())
            ->from(new Address($credentials['email'], $connection->name ?: $credentials['email']))
            ->to(new Address($recipient, $conversation->contact?->name ?: ''))
            ->subject($subject)
            ->text($text);

        if ($html !== null) {
            $email->html($html);
        }

        $email->getHeaders()->addIdHeader('Message-ID', $messageId);

        foreach ($kept as $attachment) {
            $part = new DataPart($attachment['content'], $attachment['name'], $attachment['content_type'] ?: null);

            $cid = $attachment['content_id'];
            if ($html !== null && $cid && str_contains($html, 'cid:'.$cid)) {
                // Symfony only accepts a Content-ID with an "@", and mail
                // clients write plenty without one (Gmail: f_mw9ytgug0). Then
                // the part is named after it instead: Symfony finds the name in
                // the HTML, gives the part a valid ID and rewrites the cid: for
                // us.
                str_contains($cid, '@') ? $part->setContentId($cid) : $part->setName($cid);
                $part->asInline();
            }

            $email->addPart($part);
        }

        $files = array_values(array_filter($extraFiles, fn ($file) => $file instanceof UploadedFile));
        $this->attachFilesToEmail($email, $files);

        $this->deliver($conversation, $credentials, $password, $email);

        // Our own copies: the original's files are purged on the original's
        // clock, and this message must not point at them when they go.
        $stored = [];
        foreach ($kept as $attachment) {
            $path = MediaFilename::path(
                'media',
                MediaFilename::token(),
                $attachment['name'],
                pathinfo($attachment['name'], PATHINFO_EXTENSION),
                'attachment',
            );
            MediaStorage::disk()->put($path, $attachment['content']);

            $stored[] = array_filter([
                'name' => $attachment['name'],
                'content_type' => $attachment['content_type'],
                'content_id' => $attachment['content_id'],
                'path' => $path,
            ], fn ($value) => $value !== null);
        }
        $stored = [...$stored, ...$this->storeFiles($messageId, $files)];

        $emailMeta = [
            'subject' => $subject,
            'from' => $credentials['email'],
            'to' => [$recipient],
            'message_id' => $messageId,
            'forwarded' => [
                'conversation_id' => $source->conversation_id,
                'message_id' => $source->id,
                'from' => $original['from'] ?? null,
                'subject' => $original['subject'] ?? null,
            ],
        ];
        if ($stored !== []) {
            $emailMeta['attachments'] = $stored;
        }
        if ($html !== null) {
            $htmlPath = 'media/'.MediaFilename::token().'/forward.html';
            MediaStorage::disk()->put($htmlPath, $html);
            $emailMeta['html_path'] = $htmlPath;
        }

        $message = $conversation->messages()->create([
            'external_id' => $messageId,
            'sender_type' => SenderType::Outgoing,
            'message_type' => MessageType::Text,
            // The column is TEXT (64KB); the full original stays in the HTML.
            'body' => mb_strcut($text, 0, 60000),
            'attachment' => $stored[0]['path'] ?? null,
            'sent_at' => now(),
            'delivery_at' => now(),
            'meta' => ['email' => $emailMeta],
        ]);

        return $message->refresh();
    }

    public static function forwardSubject(?string $subject): string
    {
        $subject = trim((string) $subject);

        if ($subject === '') {
            $subject = '(no subject)';
        }

        return preg_match('/^\s*(fwd?|enc)\s*:/i', $subject) ? $subject : 'Fwd: '.$subject;
    }

    /**
     * The files of the original that travel, read into memory.
     *
     * @param  array<string, mixed>  $original
     * @param  array<int, int>  $skip
     * @return array<int, array{name: string, content_type: ?string, content_id: ?string, content: string}>
     */
    private function keptAttachments(array $original, array $skip): array
    {
        $kept = [];

        foreach ((array) ($original['attachments'] ?? []) as $index => $attachment) {
            if (in_array((int) $index, $skip, true) || ! is_array($attachment)) {
                continue;
            }

            $name = (string) ($attachment['name'] ?? 'attachment');
            $path = $attachment['path'] ?? null;
            $content = is_string($path) && $path !== ''
                ? MediaStorage::disk()->get($path)
                // A Gallery file is referenced, not copied: read it where it lives.
                : (isset($attachment['gallery_asset_id']) ? GalleryAsset::find((int) $attachment['gallery_asset_id'])?->contents() : null);

            if (! is_string($content)) {
                throw ValidationException::withMessages([
                    'skip_attachments' => "O anexo \"{$name}\" não está mais disponível. Desmarque-o para encaminhar o restante.",
                ]);
            }

            $kept[] = [
                'name' => $name,
                'content_type' => $attachment['content_type'] ?? null,
                'content_id' => isset($attachment['content_id']) && $attachment['content_id'] !== ''
                    ? trim((string) $attachment['content_id'], '<>')
                    : null,
                'content' => $content,
            ];
        }

        return $kept;
    }

    /** @param  array<string, mixed>  $original */
    private function forwardHeader(Message $source, array $original): string
    {
        $from = (string) ($original['from'] ?? '');
        $name = $source->sender_type === SenderType::Outgoing
            ? ($source->conversation?->connection?->name ?: '')
            : (string) ($source->conversation?->contact?->name ?? '');
        $fromLine = $name !== '' && strcasecmp($name, $from) !== 0 ? "{$name} <{$from}>" : $from;

        $lines = [
            '---------- Mensagem encaminhada ----------',
            'De: '.$fromLine,
            'Data: '.$this->messageDate($source),
            'Assunto: '.trim((string) ($original['subject'] ?? '')),
            'Para: '.implode(', ', (array) ($original['to'] ?? [])),
        ];

        if (! empty($original['cc'])) {
            $lines[] = 'Cc: '.implode(', ', (array) $original['cc']);
        }

        return implode("\n", $lines);
    }

    /**
     * The original's HTML with the note and header put at the top of its
     * <body>, so its own <head> styles keep applying. Null when the original
     * was plain text: the text part says everything then.
     *
     * @param  array<string, mixed>  $original
     */
    private function forwardHtml(string $note, string $header, array $original): ?string
    {
        $path = $original['html_path'] ?? null;
        $html = is_string($path) && $path !== '' ? MediaStorage::disk()->get($path) : null;

        if (! is_string($html) || trim($html) === '') {
            return null;
        }

        $escape = fn (string $text) => nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $prefix = ($note === '' ? '' : '<div>'.$escape($note).'</div><br>')
            .'<div style="color:#555">'.$escape($header).'</div><br>';

        $withPrefix = preg_replace_callback('/<body\b[^>]*>/i', fn (array $m) => $m[0].$prefix, $html, 1, $count);

        return $count > 0 && is_string($withPrefix) ? $withPrefix : $prefix.$html;
    }

    private function deliver(Conversation $conversation, array $credentials, string $password, Email $email): void
    {
        try {
            (new Mailer(app(EmailSmtpTransportFactory::class)->make($credentials, $password)))->send($email);
        } catch (TransportExceptionInterface $exception) {
            $this->logSendFailure($conversation, $exception);

            if ($this->isSmtpAuthenticationFailure($exception)) {
                throw new ConnectionException('Falha na autenticacao SMTP: usuario ou senha invalidos.', 422, previous: $exception);
            }

            throw new ConnectionException('Falha ao enviar e-mail pelo servidor SMTP.', 502, previous: $exception);
        } catch (\Throwable $exception) {
            $this->logSendFailure($conversation, $exception);

            throw new ConnectionException('Falha ao enviar e-mail pelo servidor SMTP.', 502, previous: $exception);
        }
    }

    /**
     * A campaign e-mail through the platform's Amazon SES account. Returns
     * SES's message id. Refusals are the campaign's own words (ConnectionException),
     * the SES wording goes to the log — a "MessageRejected: Email address is
     * not verified" means nothing to the person reading the campaign report.
     */
    private function deliverViaSes(Conversation $conversation, string $from, string $to, Email $email, CampaignEmail $campaign): string
    {
        try {
            return app(SesMailer::class)->send($from, $to, $email, $campaign);
        } catch (\App\Services\Email\Ses\CampaignHalt $halt) {
            throw $halt;
        } catch (\Throwable $exception) {
            $this->logSendFailure($conversation, $exception);

            throw new ConnectionException('Falha ao enviar o e-mail da campanha.', 502, previous: $exception);
        }
    }

    private function sendEmailReply(
        Conversation $conversation,
        array $data,
        MessageType $messageType,
        ?string $attachmentField = null
    ): Message {
        $connection = $conversation->connection;
        $credentials = $this->credentials($connection->credentials ?? []);
        $password = $this->decryptPassword($credentials);
        $recipient = $this->recipientEmail($conversation);
        $original = $this->originalMessage($conversation, $data['replied_message_id'] ?? null);

        $gallery = $this->galleryAttachments($conversation, (array) ($data['gallery_attachments'] ?? []));
        $personName = (string) ($conversation->contact?->name ?? '');
        $htmlFormat = ($data['html_format'] ?? null) === EmailHtml::FORMAT_HTML ? EmailHtml::FORMAT_HTML : EmailHtml::FORMAT_EDITOR;
        $html = is_string($data['html'] ?? null)
            ? EmailHtml::clean(VariableResolver::fill($data['html'], $personName, $recipient, html: true), $htmlFormat)
            : null;
        $newText = $html !== null ? EmailHtml::toText($html) : trim((string) ($data['message'] ?? ''));
        $messageId = $this->generateMessageId($credentials['email']);
        $subject = $this->replySubject($original?->meta['email']['subject'] ?? null);
        $originalMessageId = $original?->meta['email']['message_id'] ?? $original?->external_id;
        $references = $this->references($original?->meta['email']['references'] ?? [], $originalMessageId);
        $body = $this->bodyWithQuote($newText, $conversation, $original);

        $email = (new Email())
            ->from(new Address($credentials['email'], $connection->name ?: $credentials['email']))
            ->to(new Address($recipient, $conversation->contact?->name ?: ''))
            ->subject($subject)
            ->text($body);

        if ($html !== null) {
            $email->html(EmailHtml::outgoing($html, $htmlFormat, $this->htmlQuote($conversation, $original)));
        }

        $email->getHeaders()->addIdHeader('Message-ID', $messageId);

        if ($originalMessageId) {
            $email->getHeaders()->addIdHeader('In-Reply-To', $this->cleanMessageId($originalMessageId));
            $email->getHeaders()->addIdHeader('References', array_map(
                fn (string $reference) => $this->cleanMessageId($reference),
                $references
            ));
        }

        // A single-field media upload (send-image/video/document/audio) plus any
        // multi-file "attachments[]" are all attached to the same e-mail.
        $files = $this->collectAttachments($data, $attachmentField);
        $this->attachFilesToEmail($email, $files);
        $this->attachGalleryFiles($email, $gallery);

        $this->deliver($conversation, $credentials, $password, $email);

        $storedAttachments = [...$this->storeFiles($messageId, $files), ...$this->galleryAttachmentMeta($gallery)];

        $emailMeta = [
            'subject' => $subject,
            'from' => $credentials['email'],
            'to' => [$recipient],
            'message_id' => $messageId,
            'in_reply_to' => $originalMessageId,
            'references' => $references,
        ];
        if ($storedAttachments !== []) {
            $emailMeta['attachments'] = $storedAttachments;
        }
        // Only the new part is kept, like `body`: the quoted original is the
        // message right above this one in the thread already.
        if ($html !== null) {
            $emailMeta['html_path'] = $this->storeHtml(EmailHtml::kept($html, $htmlFormat));
        }

        $message = $conversation->messages()->create([
            'external_id' => $messageId,
            'sender_type' => SenderType::Outgoing,
            'message_type' => $messageType,
            'body' => $newText,
            'attachment' => $storedAttachments[0]['path'] ?? null,
            'replied_message_id' => $original?->id,
            'sent_at' => now(),
            'delivery_at' => now(),
            'meta' => ['email' => $emailMeta],
        ]);

        return $message->refresh();
    }

    private function credentials(array $credentials): array
    {
        foreach (['email', 'password', 'smtp_host', 'smtp_port', 'smtp_encryption'] as $key) {
            if (!isset($credentials[$key]) || $credentials[$key] === '') {
                throw new ConnectionException('Credenciais de e-mail ausentes. Conecte a caixa novamente.', 422);
            }
        }

        return $credentials;
    }

    private function decryptPassword(array $credentials): string
    {
        try {
            return Crypt::decryptString((string) $credentials['password']);
        } catch (DecryptException $exception) {
            throw new ConnectionException('Credenciais de e-mail invalidas. Conecte a caixa novamente.', 422, previous: $exception);
        }
    }

    private function recipientEmail(Conversation $conversation): string
    {
        $email = trim((string) $conversation->contact?->external_id);

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages([
                'recipient' => 'Contato da conversa nao possui um endereco de e-mail valido.',
            ]);
        }

        return strtolower($email);
    }

    private function originalMessage(Conversation $conversation, mixed $repliedMessageId): ?Message
    {
        if ($repliedMessageId) {
            $message = $conversation->messages()
                ->where('id', $repliedMessageId)
                ->whereNotNull('meta')
                ->first();

            if ($message && isset($message->meta['email'])) {
                return $message;
            }
        }

        return $conversation->messages()
            ->where('sender_type', SenderType::Incoming->value)
            ->whereNotNull('meta')
            ->latest('sent_at')
            ->latest('id')
            ->get()
            ->first(fn (Message $message) => isset($message->meta['email']));
    }

    private function replySubject(?string $subject): string
    {
        $subject = trim((string) $subject);

        if ($subject === '') {
            $subject = '(no subject)';
        }

        return preg_match('/^\s*re\s*:/i', $subject) ? $subject : 'Re: ' . $subject;
    }

    private function bodyWithQuote(string $newText, Conversation $conversation, ?Message $original): string
    {
        if (!$original) {
            return $newText;
        }

        $emailMeta = $original->meta['email'] ?? [];
        $fromEmail = (string) ($emailMeta['from'] ?? $conversation->contact?->external_id ?? '');
        $fromName = $conversation->contact?->name ?: $fromEmail;
        $date = $this->messageDate($original);
        $quotedBody = $this->quoteText((string) $original->body);

        return rtrim($newText) . "\n\n"
            . "Em {$date}, {$fromName} <{$fromEmail}> escreveu:\n"
            . $quotedBody;
    }

    /**
     * The quoted original under an HTML reply. Quoted from the stored text, not
     * the original's HTML: that HTML came from a stranger's mail client, with
     * its own styles that would leak over the reply when nested inside it.
     */
    private function htmlQuote(Conversation $conversation, ?Message $original): string
    {
        if (! $original) {
            return '';
        }

        $emailMeta = $original->meta['email'] ?? [];
        $fromEmail = (string) ($emailMeta['from'] ?? $conversation->contact?->external_id ?? '');
        $fromName = $conversation->contact?->name ?: $fromEmail;
        $header = "Em {$this->messageDate($original)}, {$fromName} <{$fromEmail}> escreveu:";

        return '<br /><div style="color:#57606a">'.EmailHtml::fromText($header).'</div>'
            .'<blockquote>'.EmailHtml::fromText(trim((string) $original->body)).'</blockquote>';
    }

    private function storeHtml(string $document): string
    {
        $path = 'media/'.MediaFilename::token().'/body.html';
        MediaStorage::disk()->put($path, $document);

        return $path;
    }

    private function messageDate(Message $message): string
    {
        $timestamp = $message->sent_at ?: $message->created_at?->timestamp;

        // The workspace's clock, not the server's. config('app.timezone') is
        // 'UTC', so the "Em {date}, Fulano escreveu:" line that opens every
        // quoted reply has been three hours ahead of its Brazilian sender all
        // along — visible to the person receiving the mail, and to nobody here.
        $timezone = $message->conversation?->connection?->tenant?->displayTimezone() ?? 'UTC';

        return Carbon::createFromTimestamp((int) $timestamp)
            ->timezone($timezone)
            ->format('d/m/Y H:i');
    }

    private function quoteText(string $body): string
    {
        $lines = preg_split('/\r\n|\r|\n/', trim($body));

        if (!$lines || $lines === ['']) {
            return '> ';
        }

        return implode("\n", array_map(fn (string $line) => '> ' . $line, $lines));
    }

    /**
     * @param array<int, string> $existingReferences
     * @return array<int, string>
     */
    private function references(array $existingReferences, ?string $originalMessageId): array
    {
        return array_values(array_unique(array_filter([
            ...$existingReferences,
            $originalMessageId,
        ])));
    }

    private function generateMessageId(string $fromEmail): string
    {
        $domain = Str::after($fromEmail, '@') ?: parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'localhost';

        return Str::uuid()->toString() . '@' . $domain;
    }

    private function cleanMessageId(string $messageId): string
    {
        return trim(trim($messageId), '<>');
    }

    /**
     * Gather every uploaded file for this send: the optional single media field
     * (send-image/video/document/audio) plus any "attachments[]" array.
     *
     * @return array<int, UploadedFile>
     */
    private function collectAttachments(array $data, ?string $attachmentField): array
    {
        $files = [];

        if ($attachmentField && ($data[$attachmentField] ?? null) instanceof UploadedFile) {
            $files[] = $data[$attachmentField];
        }

        foreach ((array) ($data['attachments'] ?? []) as $file) {
            if ($file instanceof UploadedFile) {
                $files[] = $file;
            }
        }

        return $files;
    }

    /**
     * @param array<int, UploadedFile> $files
     */
    private function attachFilesToEmail(Email $email, array $files): void
    {
        foreach ($files as $file) {
            $email->attachFromPath(
                $file->getRealPath(),
                $file->getClientOriginalName(),
                $file->getMimeType() ?: null
            );
        }
    }

    /**
     * The Gallery files asked for, in the order asked, all of them this
     * workspace's and permanent (a chat attachment's file is deleted on its
     * own clock, and a template pointing at it would start failing silently).
     *
     * @param  array<int, int|string>  $ids
     * @return Collection<int, GalleryAsset>
     */
    private function galleryAttachments(Conversation $conversation, array $ids): Collection
    {
        $ids = array_values(array_unique(array_map('intval', array_filter($ids, 'is_numeric'))));

        if ($ids === []) {
            return collect();
        }

        if (count($ids) > self::MAX_GALLERY_ATTACHMENTS) {
            throw ValidationException::withMessages([
                'gallery_attachments' => 'Escolha no máximo '.self::MAX_GALLERY_ATTACHMENTS.' arquivos da galeria.',
            ]);
        }

        $assets = GalleryAsset::query()
            ->forTenant((int) $conversation->connection->tenant_id)
            ->permanent()
            ->whereIn('id', $ids)
            ->get()
            ->keyBy('id');

        if ($assets->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'gallery_attachments' => 'Um dos arquivos da galeria não está mais disponível. Remova-o e tente de novo.',
            ]);
        }

        if ($assets->sum('size_bytes') > self::MAX_GALLERY_BYTES) {
            throw ValidationException::withMessages([
                'gallery_attachments' => 'Os arquivos da galeria passam de 25 MB juntos, o limite da maioria dos servidores de e-mail.',
            ]);
        }

        return collect($ids)->map(fn (int $id) => $assets[$id])->values();
    }

    /** @param  Collection<int, GalleryAsset>  $assets */
    private function attachGalleryFiles(Email $email, Collection $assets): void
    {
        foreach ($assets as $asset) {
            $contents = $asset->contents();

            if ($contents === null) {
                throw ValidationException::withMessages([
                    'gallery_attachments' => "O arquivo \"{$asset->downloadName()}\" não está mais na galeria.",
                ]);
            }

            $email->attach($contents, $asset->downloadName(), $asset->mime_type ?: null);
        }
    }

    /**
     * meta.email.attachments entries for Gallery files: no `path` of our own,
     * the asset id instead — MessageResource links to the asset.
     *
     * @param  Collection<int, GalleryAsset>  $assets
     * @return array<int, array<string, mixed>>
     */
    private function galleryAttachmentMeta(Collection $assets): array
    {
        return $assets->map(fn (GalleryAsset $asset) => [
            'name' => $asset->downloadName(),
            'content_type' => $asset->mime_type,
            'size' => (int) $asset->size_bytes,
            'gallery_asset_id' => $asset->id,
        ])->all();
    }

    /**
     * Persist each uploaded file and return its metadata for meta.email.attachments.
     *
     * @param array<int, UploadedFile> $files
     * @return array<int, array{name: string, content_type: ?string, path: string}>
     */
    private function storeFiles(string $messageId, array $files): array
    {
        $stored = [];

        foreach ($files as $file) {
            $stored[] = [
                'name' => $file->getClientOriginalName(),
                'content_type' => $file->getClientMimeType(),
                'path' => $this->storeAttachment($file),
            ];
        }

        return $stored;
    }

    /**
     * This path already kept the sender's name — but behind the message id and
     * a `uniqid()`, so what the recipient's mail client showed was
     * `4812_68d1a2f3b4c5d_nota-fiscal.pdf`. The readable part comes first now
     * and the machine part trails it. A mail can carry several attachments, so
     * the message id alone is not unique here and a random suffix is used.
     */
    private function storeAttachment(UploadedFile $file): string
    {
        $path = MediaFilename::path(
            'media',
            MediaFilename::token(),
            $file->getClientOriginalName(),
            $file->getClientOriginalExtension(),
            'attachment',
        );

        MediaStorage::disk()->put($path, file_get_contents($file->getRealPath()));

        return $path;
    }

    private function isSmtpAuthenticationFailure(TransportExceptionInterface $exception): bool
    {
        $message = strtolower($exception->getMessage());

        return in_array((int) $exception->getCode(), [334, 454, 530, 535], true)
            || str_contains($message, 'auth')
            || str_contains($message, 'username')
            || str_contains($message, 'password');
    }

    private function logSendFailure(Conversation $conversation, \Throwable $exception): void
    {
        Log::error('EmailHandler: Failed to send email', [
            'exception' => get_class($exception),
            'conversation_id' => $conversation->id,
            'connection_id' => $conversation->connection_id,
        ]);
    }

    private function rejectRemoteAttachment(array $data): void
    {
        if (!empty($data['media_url'])) {
            throw ValidationException::withMessages([
                'media_url' => 'Envio de anexos por URL em e-mail ainda nao suportado. Envie o arquivo diretamente.',
            ]);
        }
    }

    /**
     * The odd one out among read receipts: there is no person to notify, only a
     * mailbox to keep honest. The sync downloads with PEEK so it never disturbs
     * the account, which left every message an agent had answered here still
     * bold in Gmail — this is the flag the panel owes it back.
     *
     * Only the messages named are flagged, and only those with a stored UID:
     * mail ingested before the UID was persisted is skipped rather than guessed
     * at, because the alternative — searching the mailbox by Message-Id — is a
     * per-message round trip to fix history nobody is looking at.
     */
    public function handleMarkAsRead(Conversation $conversation, Collection $messages): bool
    {
        $uids = $messages
            ->map(fn (Message $message) => (int) ($message->meta['email']['uid'] ?? 0))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($uids === []) {
            return false;
        }

        $client = app(EmailInboxClientFactory::class)->make($conversation->connection);

        try {
            return $client->markSeen($uids) > 0;
        } finally {
            $client->disconnect();
        }
    }
}
