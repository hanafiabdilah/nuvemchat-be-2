<?php

namespace App\Services\Email\Ses;

/**
 * What turns an ordinary new e-mail into a campaign e-mail: the
 * List-Unsubscribe headers, the footer, and — when the campaign goes through
 * Amazon SES — the tags every event comes back with.
 */
final class CampaignEmail
{
    public function __construct(
        public readonly int $tenantId,
        public readonly int $broadcastId,
        public readonly int $recipientId,
        public readonly string $unsubscribeUrl,
        public readonly string $footerText,
        public readonly string $footerLink,
        public readonly bool $viaSes,
    ) {}

    /** @return array<string, string> */
    public function tags(): array
    {
        return [
            'tenant' => (string) $this->tenantId,
            'broadcast' => (string) $this->broadcastId,
            'recipient' => (string) $this->recipientId,
        ];
    }

    public function textFooter(): string
    {
        return "\n\n--\n{$this->footerText} {$this->footerLink}: {$this->unsubscribeUrl}";
    }

    public function htmlFooter(): string
    {
        $url = htmlspecialchars($this->unsubscribeUrl, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return '<p style="margin:24px 0 0;font-size:12px;line-height:1.5;color:#6e7781">'
            .htmlspecialchars($this->footerText, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            .' <a href="'.$url.'" style="color:#6e7781">'
            .htmlspecialchars($this->footerLink, ENT_QUOTES | ENT_HTML5, 'UTF-8')
            .'</a></p>';
    }
}
