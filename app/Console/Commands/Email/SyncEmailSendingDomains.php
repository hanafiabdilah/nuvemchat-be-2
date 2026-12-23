<?php

namespace App\Console\Commands\Email;

use App\Models\EmailSendingDomain;
use App\Services\Email\Ses\EmailDomainService;
use App\Services\Email\Ses\SesConfig;
use App\Support\Heartbeat;
use Illuminate\Console\Command;

/**
 * Reads SES's verdict on every sender domain still waiting, and re-checks the
 * verified ones once a day — a customer who removes the DKIM records later
 * loses verification in SES, and the campaign road has to follow.
 *
 * SES gives up on a domain after 72 hours without the records; past that the
 * row stays `failed` and the customer presses "Verificar agora" after fixing
 * the DNS, which registers it again.
 */
class SyncEmailSendingDomains extends Command
{
    protected $signature = 'email-domains:sync';

    protected $description = 'Refresh the verification status of e-mail sender domains from Amazon SES';

    public function handle(EmailDomainService $domains): int
    {
        Heartbeat::ping('email-domains:sync');

        if (! SesConfig::hasCredentials()) {
            $this->warn('Amazon SES is not configured — nothing to do.');

            return self::SUCCESS;
        }

        $checked = 0;

        EmailSendingDomain::query()
            ->where(fn ($q) => $q
                ->whereIn('status', [EmailSendingDomain::STATUS_PENDING, EmailSendingDomain::STATUS_TEMPORARY_FAILURE])
                ->where('created_at', '>=', now()->subDays(4))
                ->orWhere(fn ($v) => $v
                    ->where('status', EmailSendingDomain::STATUS_VERIFIED)
                    ->where(fn ($t) => $t->whereNull('last_checked_at')->orWhere('last_checked_at', '<', now()->subDay()))))
            ->orderBy('id')
            ->each(function (EmailSendingDomain $domain) use ($domains, &$checked) {
                $domains->refresh($domain);
                $checked++;
            });

        $this->info("Checked {$checked} sender domain(s).");

        return self::SUCCESS;
    }
}
