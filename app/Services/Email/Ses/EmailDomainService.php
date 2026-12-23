<?php

namespace App\Services\Email\Ses;

use App\Enums\Broadcast\Status;
use App\Models\Broadcast;
use App\Models\EmailSendingDomain;
use App\Models\Tenant;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Log;

/**
 * A workspace's sender domains in the platform's Amazon SES account.
 *
 * Adding one registers it in SES (Easy DKIM) and returns the three CNAMEs that
 * prove the workspace controls its DNS. SES checks them on its own; refresh()
 * reads its verdict, and `email-domains:sync` does that hourly for every
 * domain still waiting.
 */
class EmailDomainService
{
    /**
     * Mailbox providers whose domain no customer can verify. Refused with a
     * sentence instead of left to fail in SES after 72 hours of waiting.
     */
    public const FREE_PROVIDERS = [
        'gmail.com', 'googlemail.com', 'outlook.com', 'hotmail.com', 'live.com', 'msn.com',
        'yahoo.com', 'yahoo.com.br', 'ymail.com', 'icloud.com', 'me.com', 'mac.com', 'aol.com',
        'proton.me', 'protonmail.com', 'zoho.com', 'gmx.com', 'gmx.net', 'yandex.com', 'mail.com',
        'uol.com.br', 'bol.com.br', 'terra.com.br', 'ig.com.br',
    ];

    public function __construct(private SesGateway $gateway) {}

    public static function normalize(string $input): string
    {
        $domain = strtolower(trim($input));
        $domain = preg_replace('#^[a-z]+://#', '', $domain) ?? $domain;

        if (str_contains($domain, '@')) {
            $domain = substr($domain, strrpos($domain, '@') + 1);
        }

        $domain = explode('/', $domain)[0];

        return rtrim($domain, '.');
    }

    public function add(Tenant $tenant, string $input): EmailSendingDomain
    {
        $domain = self::normalize($input);

        if (! preg_match('/^(?=.{4,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
            throw $this->invalid('domain_invalid', 'Type a domain such as loja.com.br.');
        }

        if (in_array($domain, self::FREE_PROVIDERS, true)) {
            throw $this->invalid('domain_free_provider', 'Addresses on this provider cannot be verified — only a domain the business owns can.');
        }

        if (! SesConfig::hasCredentials()) {
            throw $this->invalid('ses_unavailable', 'Sending through Pingly is not available yet.');
        }

        $existing = EmailSendingDomain::query()->where('domain', $domain)->first();

        if ($existing && (int) $existing->tenant_id === (int) $tenant->id) {
            return $this->refresh($existing);
        }

        if ($existing) {
            throw $this->invalid('domain_taken', 'This domain is already registered by another workspace. Contact support if it is yours.');
        }

        try {
            $identity = $this->gateway->createDomainIdentity($domain);
        } catch (AwsException $e) {
            if ($e->getAwsErrorCode() !== 'AlreadyExistsException') {
                Log::error('SES: could not register a sender domain', ['domain' => $domain, 'error' => $e->getAwsErrorMessage()]);

                throw $this->invalid('ses_refused', 'The domain could not be registered. Try again in a moment.');
            }

            // Registered in the account but with no owner here (a deleted
            // workspace, an earlier failed save): ours to adopt.
            $identity = $this->gateway->domainIdentity($domain) ?? ['tokens' => [], 'status' => EmailSendingDomain::STATUS_PENDING];
        }

        return EmailSendingDomain::query()->create([
            'tenant_id' => $tenant->id,
            'domain' => $domain,
            'status' => $identity['status'],
            'dkim_tokens' => $identity['tokens'],
            'verified_at' => $identity['status'] === EmailSendingDomain::STATUS_VERIFIED ? now() : null,
            'last_checked_at' => now(),
        ]);
    }

    /**
     * Register the domain of every connected mailbox, so nobody has to type it.
     *
     * A workspace that connects news@loja.com.br has already said which
     * domain its campaigns come from; asking for it a second time on another
     * screen was the part of this page customers did not follow. Run whenever
     * the summary is read — idempotent, and a domain already registered here
     * (or a parent of it, which covers its subdomains) costs one query.
     *
     * Nothing here throws. Per mailbox, the reason its domain could not be
     * registered is returned instead (`domain_free_provider`, `domain_taken`,
     * `ses_refused`), so the page can say it next to that mailbox. A refusal
     * from SES is remembered for ten minutes: the summary is read on every
     * page load and by the campaign wizard, and a provider having a bad
     * moment should not be asked again on each of them.
     *
     * @return array<int, string>  connection id => problem code
     */
    public function ensureForMailboxes(Tenant $tenant): array
    {
        if (! SesConfig::isActive()) {
            return [];
        }

        $problems = [];
        $registered = $tenant->emailSendingDomains()->pluck('domain')->all();

        $mailboxes = $tenant->connections()
            ->where('channel', \App\Enums\Connection\Channel::Email->value)
            ->get();

        foreach ($mailboxes as $mailbox) {
            $address = SesRouting::addressOf($mailbox);

            if ($address === null) {
                continue;
            }

            $domain = self::normalize($address);

            if (in_array($domain, self::FREE_PROVIDERS, true)) {
                $problems[$mailbox->id] = 'domain_free_provider';

                continue;
            }

            if (self::covers($registered, $domain)) {
                continue;
            }

            $failureKey = "email-domain:refused:{$tenant->id}:{$domain}";

            if (\Illuminate\Support\Facades\Cache::has($failureKey)) {
                $problems[$mailbox->id] = 'ses_refused';

                continue;
            }

            try {
                $this->add($tenant, $domain);
                $registered[] = $domain;
            } catch (EmailDomainException $e) {
                $problems[$mailbox->id] = $e->errorCode;

                if ($e->errorCode === 'ses_refused') {
                    \Illuminate\Support\Facades\Cache::put($failureKey, true, now()->addMinutes(10));
                }
            }
        }

        return $problems;
    }

    /**
     * Whether a registered domain covers this one: the same domain, or a
     * parent of it (DKIM on loja.com.br signs for news.loja.com.br too, which
     * is how SesRouting::domainFor() matches them).
     *
     * @param  array<int, string>  $registered
     */
    public static function covers(array $registered, string $domain): bool
    {
        foreach ($registered as $candidate) {
            if ($candidate === $domain || str_ends_with($domain, '.'.$candidate)) {
                return true;
            }
        }

        return false;
    }

    public function refresh(EmailSendingDomain $domain): EmailSendingDomain
    {
        try {
            $identity = $this->gateway->domainIdentity($domain->domain);
        } catch (\Throwable $e) {
            Log::warning('SES: could not read a sender domain', ['domain' => $domain->domain, 'error' => $e->getMessage()]);

            return $domain;
        }

        if ($identity === null) {
            // Gone from SES (deleted by hand in the AWS console): register again.
            try {
                $identity = $this->gateway->createDomainIdentity($domain->domain);
            } catch (\Throwable $e) {
                Log::warning('SES: could not re-register a sender domain', ['domain' => $domain->domain, 'error' => $e->getMessage()]);

                return $domain;
            }
        }

        $verified = $identity['status'] === EmailSendingDomain::STATUS_VERIFIED;

        $domain->forceFill([
            'status' => $identity['status'],
            'dkim_tokens' => $identity['tokens'] ?: $domain->dkim_tokens,
            'verified_at' => $verified ? ($domain->verified_at ?? now()) : null,
            'last_checked_at' => now(),
        ])->save();

        return $domain;
    }

    public function remove(EmailSendingDomain $domain): void
    {
        $inUse = Broadcast::query()
            ->where('tenant_id', $domain->tenant_id)
            ->where('delivery_route', SesRouting::SES)
            ->whereIn('status', [Status::Running, Status::Scheduled, Status::Paused])
            ->with('connection')
            ->get()
            ->contains(function (Broadcast $broadcast) use ($domain) {
                $address = SesRouting::addressOf($broadcast->getRelationValue('connection') ?? new \App\Models\Connection());

                return $address !== null && (str_ends_with($address, '@'.$domain->domain) || str_ends_with($address, '.'.$domain->domain));
            });

        if ($inUse) {
            throw $this->invalid('domain_in_use', 'A campaign that has not finished sends from this domain. Finish or cancel it first.');
        }

        try {
            $this->gateway->deleteDomainIdentity($domain->domain);
        } catch (\Throwable $e) {
            Log::warning('SES: could not delete a sender domain identity', ['domain' => $domain->domain, 'error' => $e->getMessage()]);
        }

        $domain->delete();
    }

    private function invalid(string $code, string $message): EmailDomainException
    {
        return new EmailDomainException($code, $message);
    }
}
