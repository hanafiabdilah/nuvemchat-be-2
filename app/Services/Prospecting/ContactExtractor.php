<?php

namespace App\Services\Prospecting;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * What one HTML page says about how to reach the business.
 *
 * Deliberately narrow about phone numbers: only `tel:` links and numbers the
 * page labels as WhatsApp. Every page is full of digit runs shaped like phone
 * numbers (CEPs, CNPJs, order numbers, prices), and a wrong number in a sales
 * list costs a call to a stranger.
 */
final class ContactExtractor
{
    /** Link text or address that points to a page worth reading next. */
    private const CONTACT_WORDS = '/contat|contact|fale|atendimento|whats|unidade|unidades|loja|lojas|filia|onde|endereco|endereco|sobre|quem-somos|quem_somos|empresa|about/i';

    /** A Brazilian number written near the word WhatsApp. */
    private const LABELLED = '/(?:whats\s*app|whats|zap|wpp)[^0-9+<]{0,40}(\+?\s*55)?[\s.\-]*\(?\s*(\d{2})\s*\)?[\s.\-]*(9?\s*\d{4})[\s.\-]*(\d{4})/i';

    private const CNPJ = '/\b(\d{2})\.?(\d{3})\.?(\d{3})\/?(\d{4})-?(\d{2})\b/';

    private const EMAIL = '/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i';

    /**
     * @return array{
     *   whatsapps: list<array{number: string, evidence: string}>,
     *   phones: list<string>,
     *   emails: list<string>,
     *   socials: list<string>,
     *   cnpjs: list<string>,
     *   next: list<string>,
     *   bio: list<string>,
     *   sites: list<string>,
     * }
     */
    public static function extract(string $html, string $pageUrl): array
    {
        $result = ['whatsapps' => [], 'phones' => [], 'emails' => [], 'socials' => [], 'cnpjs' => [], 'next' => [], 'bio' => [], 'sites' => []];
        $host = WebLinks::host($pageUrl);

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        $xpath = new DOMXPath($dom);

        foreach ($xpath->query('//a[@href]') ?: [] as $anchor) {
            if (! $anchor instanceof DOMElement) {
                continue;
            }

            $href = trim(html_entity_decode($anchor->getAttribute('href')));
            $text = trim($anchor->textContent);

            if ($href === '' || str_starts_with($href, '#') || str_starts_with(strtolower($href), 'javascript:')) {
                continue;
            }

            $lower = strtolower($href);

            if (str_starts_with($lower, 'tel:')) {
                if ($number = ProspectPhone::normalize(urldecode(substr($href, 4)))) {
                    $result['phones'][] = $number;
                }

                continue;
            }

            if (str_starts_with($lower, 'mailto:')) {
                $email = strtolower(trim(explode('?', urldecode(substr($href, 7)))[0]));
                if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $result['emails'][] = $email;
                }

                continue;
            }

            if (ProspectPhone::isWhatsappLink($href)) {
                if ($number = ProspectPhone::fromWhatsappLink($href)) {
                    $result['whatsapps'][] = ['number' => $number, 'evidence' => $pageUrl];
                }

                continue;
            }

            $absolute = self::absolute($href, $pageUrl);

            if ($absolute === null) {
                continue;
            }

            $kind = WebLinks::classify($absolute);

            if ($kind === WebLinks::SOCIAL) {
                if (WebLinks::isProfile($absolute)) {
                    $result['socials'][] = WebLinks::canonicalProfile($absolute);
                }
            } elseif ($kind === WebLinks::BIO) {
                $result['bio'][] = $absolute;
            } elseif ($kind === WebLinks::SITE && WebLinks::host($absolute) === $host) {
                if (preg_match(self::CONTACT_WORDS, $absolute.' '.$text)) {
                    $result['next'][] = strtok($absolute, '#');
                }
            } elseif ($kind === WebLinks::SITE) {
                $result['sites'][] = $absolute;
            }
        }

        // Widgets and buttons often keep the number in an attribute or a
        // script rather than an <a>: catch wa.me links anywhere in the source.
        if (preg_match_all('~(?:wa\.me/\+?\d{8,15}|(?:api|web)\.whatsapp\.com/send/?\?[^"\'\s<>]*phone=[\d%+]{8,20})~i', $html, $matches)) {
            foreach ($matches[0] as $link) {
                if ($number = ProspectPhone::fromWhatsappLink($link)) {
                    $result['whatsapps'][] = ['number' => $number, 'evidence' => $pageUrl];
                }
            }
        }

        $text = self::visibleText($xpath);

        if (preg_match_all(self::LABELLED, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $number = ProspectPhone::normalize('+55'.$m[2].preg_replace('/\s/', '', $m[3]).$m[4]);
                if ($number !== null && ProspectPhone::kind($number) === ProspectPhone::MOBILE) {
                    $result['whatsapps'][] = ['number' => $number, 'evidence' => $pageUrl];
                }
            }
        }

        if (preg_match_all(self::CNPJ, $text, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $cnpj = $m[1].$m[2].$m[3].$m[4].$m[5];
                if (self::validCnpj($cnpj)) {
                    $result['cnpjs'][] = $cnpj;
                }
            }
        }

        if (preg_match_all(self::EMAIL, $text, $matches)) {
            foreach ($matches[0] as $email) {
                $email = strtolower(rtrim($email, '.'));
                if (filter_var($email, FILTER_VALIDATE_EMAIL) && ! preg_match('/\.(png|jpe?g|gif|webp|svg)$/', $email)) {
                    $result['emails'][] = $email;
                }
            }
        }

        foreach (['phones', 'emails', 'socials', 'cnpjs', 'next', 'bio', 'sites'] as $key) {
            $result[$key] = array_values(array_unique($result[$key]));
        }

        $seen = [];
        $result['whatsapps'] = array_values(array_filter($result['whatsapps'], function (array $w) use (&$seen) {
            if (isset($seen[$w['number']])) {
                return false;
            }

            return $seen[$w['number']] = true;
        }));

        return $result;
    }

    /** Receita's two check digits. */
    public static function validCnpj(string $cnpj): bool
    {
        if (! preg_match('/^\d{14}$/', $cnpj) || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = $length - 7;

            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $cnpj[$i] * $weight--;
                if ($weight < 2) {
                    $weight = 9;
                }
            }

            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;

            if ((int) $cnpj[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }

    private static function visibleText(DOMXPath $xpath): string
    {
        foreach ($xpath->query('//script|//style|//noscript|//template') ?: [] as $node) {
            $node->parentNode?->removeChild($node);
        }

        $body = $xpath->query('//body')->item(0);

        return (string) preg_replace('/\s+/u', ' ', $body?->textContent ?? '');
    }

    private static function absolute(string $href, string $base): ?string
    {
        if (preg_match('~^https?://~i', $href)) {
            return $href;
        }

        if (str_starts_with($href, '//')) {
            return 'https:'.$href;
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $href)) {
            return null;
        }

        $parts = parse_url($base);

        if (! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');

        if (str_starts_with($href, '/')) {
            return $origin.$href;
        }

        $dir = rtrim(preg_replace('~/[^/]*$~', '/', $parts['path'] ?? '/'), '/');

        return $origin.$dir.'/'.$href;
    }
}
