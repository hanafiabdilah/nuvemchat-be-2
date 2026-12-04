<?php

namespace App\Services\Prospecting;

use Illuminate\Support\Str;

/**
 * Sorting the links a business publishes: its own website, a social profile,
 * a link-in-bio page, or a WhatsApp chat link.
 *
 * Overture's `websites` field holds all four (a quarter of the computer shops
 * in Passo Fundo list a wa.me link or an Instagram profile as their website),
 * and treating a profile as a site would send the crawler to Instagram — whose
 * terms forbid reading it, and Pingly is a Meta Tech Provider.
 */
final class WebLinks
{
    public const SITE = 'site';

    public const SOCIAL = 'social';

    public const BIO = 'bio';

    public const WHATSAPP = 'whatsapp';

    /** @var array<string, string> host suffix → network */
    private const SOCIAL_HOSTS = [
        'instagram.com' => 'instagram',
        'instagr.am' => 'instagram',
        'facebook.com' => 'facebook',
        'fb.com' => 'facebook',
        'fb.me' => 'facebook',
        'tiktok.com' => 'tiktok',
        'linkedin.com' => 'linkedin',
        'youtube.com' => 'youtube',
        'youtu.be' => 'youtube',
        'twitter.com' => 'x',
        'x.com' => 'x',
        'threads.net' => 'threads',
        'pinterest.com' => 'pinterest',
        'kwai.com' => 'kwai',
    ];

    /** Pages that only list a business's other links — worth one read. */
    private const BIO_HOSTS = [
        'linktr.ee', 'beacons.ai', 'bio.link', 'linkbio.co', 'taplink.cc', 'taplink.at',
        'campsite.bio', 'solo.to', 'lnk.bio', 'msha.ke', 'linkin.bio', 'bio.site', 'linke.to',
    ];

    /** Mail providers whose domain says nothing about the business. */
    public const FREE_MAIL = [
        'gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.com.br', 'outlook.com', 'outlook.com.br',
        'live.com', 'msn.com', 'yahoo.com', 'yahoo.com.br', 'ymail.com', 'icloud.com', 'me.com',
        'bol.com.br', 'uol.com.br', 'terra.com.br', 'ig.com.br', 'globo.com', 'globomail.com',
        'r7.com', 'zipmail.com.br', 'oi.com.br', 'proton.me', 'protonmail.com', 'aol.com',
    ];

    public static function classify(string $url): ?string
    {
        if (ProspectPhone::isWhatsappLink($url)) {
            return self::WHATSAPP;
        }

        $host = self::host($url);

        if ($host === null) {
            return null;
        }

        if (self::network($url) !== null) {
            return self::SOCIAL;
        }

        foreach (self::BIO_HOSTS as $bio) {
            if ($host === $bio || str_ends_with($host, '.'.$bio)) {
                return self::BIO;
            }
        }

        return self::SITE;
    }

    public static function network(string $url): ?string
    {
        $host = self::host($url);

        if ($host === null) {
            return null;
        }

        foreach (self::SOCIAL_HOSTS as $suffix => $network) {
            if ($host === $suffix || str_ends_with($host, '.'.$suffix)) {
                return $network;
            }
        }

        return null;
    }

    /**
     * A profile link worth keeping: the account itself, not a post, a share
     * button or a tracking pixel.
     */
    public static function isProfile(string $url): bool
    {
        $network = self::network($url);
        $path = strtolower(trim((string) parse_url(self::withScheme($url), PHP_URL_PATH), '/'));

        if ($network === null || $path === '') {
            return false;
        }

        $first = explode('/', $path)[0];

        return match ($network) {
            'instagram' => ! in_array($first, ['p', 'reel', 'reels', 'explore', 'stories', 'tv', 'accounts', 'direct'], true),
            'facebook' => ! in_array($first, ['sharer', 'sharer.php', 'share', 'tr', 'plugins', 'dialog', 'login', 'events', 'groups', 'watch', 'photo.php', 'story.php'], true),
            'x' => ! in_array($first, ['intent', 'share', 'home', 'search', 'i'], true),
            'tiktok' => str_starts_with($first, '@'),
            'linkedin' => in_array($first, ['company', 'in', 'school'], true),
            'youtube' => str_starts_with($first, '@') || in_array($first, ['channel', 'c', 'user'], true),
            default => true,
        };
    }

    /** "https://www.instagram.com/loja.x/?hl=pt" → "https://instagram.com/loja.x". */
    public static function canonicalProfile(string $url): string
    {
        $host = self::host($url);
        $path = trim((string) parse_url(self::withScheme($url), PHP_URL_PATH), '/');
        $segments = explode('/', $path);
        $keep = in_array(self::network($url), ['linkedin', 'youtube'], true) && count($segments) > 1
            ? array_slice($segments, 0, 2)
            : array_slice($segments, 0, 1);

        return 'https://'.preg_replace('/^(www|m|web|mobile)\./', '', (string) $host).'/'.implode('/', $keep);
    }

    public static function handle(string $url): ?string
    {
        $path = trim((string) parse_url(self::withScheme($url), PHP_URL_PATH), '/');
        $segments = array_values(array_filter(explode('/', $path)));

        if ($segments === []) {
            return null;
        }

        $last = in_array($segments[0], ['company', 'in', 'school', 'channel', 'c', 'user'], true) ? ($segments[1] ?? null) : $segments[0];

        return $last !== null ? ltrim($last, '@') : null;
    }

    /** The registrable-ish host without "www.", lower case. */
    public static function host(string $url): ?string
    {
        $host = parse_url(self::withScheme($url), PHP_URL_HOST);

        if (! is_string($host) || $host === '' || ! str_contains($host, '.')) {
            return null;
        }

        return preg_replace('/^www\./', '', strtolower($host));
    }

    /** The host as a business identity — null for site builders' shared hosts. */
    public static function businessDomain(string $url): ?string
    {
        $host = self::host($url);

        if ($host === null) {
            return null;
        }

        foreach (['sites.google.com', 'wixsite.com', 'blogspot.com', 'wordpress.com', 'negocio.site', 'business.site', 'placeweb.site', 'webnode.page', 'webnode.com.br', 'godaddysites.com', 'netlify.app', 'vercel.app'] as $shared) {
            if ($host === $shared || str_ends_with($host, '.'.$shared)) {
                return null;
            }
        }

        return $host;
    }

    public static function emailDomain(string $email): ?string
    {
        $domain = strtolower((string) Str::after($email, '@'));

        return $domain !== '' && $domain !== strtolower($email) && ! in_array($domain, self::FREE_MAIL, true) ? $domain : null;
    }

    public static function withScheme(string $url): string
    {
        $url = trim($url);

        return preg_match('~^[a-z][a-z0-9+.-]*://~i', $url) ? $url : 'https://'.ltrim($url, '/');
    }
}
