<?php

namespace App\Services\Prospecting;

/**
 * Phone numbers as the sources give them, made into one spelling: digits,
 * country code first (55 for Brazil), and the modern nine-digit mobile.
 *
 * The CNPJ register gives area + number apart, Overture gives E.164, websites
 * give anything ("(54) 9 9938-6422", "+55 54 99938.6422", a wa.me link). They
 * have to agree, or the same number found twice reads as two contacts and the
 * merge between sources — which leans on shared numbers — misses.
 */
final class ProspectPhone
{
    public const MOBILE = 'mobile';

    public const LANDLINE = 'landline';

    public const UNKNOWN = 'unknown';

    /**
     * Digits with country code, or null when it cannot be a phone number.
     *
     * A number without a country code is taken as Brazilian only when it has
     * the shape of one (10 or 11 digits with a valid area code) — prospecting
     * searches Brazilian cities, and anything else would be a guess.
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $raw = trim($raw);
        $digits = (string) preg_replace('/\D/', '', $raw);

        if ($digits === '') {
            return null;
        }

        $international = str_starts_with($raw, '+') || str_starts_with($digits, '00');
        $digits = ltrim($digits, '0');

        if (! $international) {
            // 55 + DDD + number typed without the "+".
            if (! (str_starts_with($digits, '55') && in_array(strlen($digits), [12, 13], true))) {
                if (! in_array(strlen($digits), [10, 11], true) || ! preg_match('/^[1-9]{2}/', $digits)) {
                    return null;
                }

                $digits = '55'.$digits;
            }
        }

        if (strlen($digits) < 8 || strlen($digits) > 15) {
            return null;
        }

        return self::modernMobile($digits);
    }

    /** From the register's two halves: area code and number. */
    public static function fromParts(?string $area, ?string $number): ?string
    {
        $area = (string) preg_replace('/\D/', '', (string) $area);
        $number = (string) preg_replace('/\D/', '', (string) $number);

        if ($area === '' || $number === '') {
            return null;
        }

        return self::normalize($area.$number);
    }

    public static function kind(string $phone): string
    {
        if (! str_starts_with($phone, '55')) {
            return self::UNKNOWN;
        }

        if (strlen($phone) === 13 && $phone[4] === '9') {
            return self::MOBILE;
        }

        if (strlen($phone) === 12 && in_array($phone[4], ['2', '3', '4', '5'], true)) {
            return self::LANDLINE;
        }

        return self::UNKNOWN;
    }

    /**
     * The number a WhatsApp link points to: wa.me/…, api.whatsapp.com/send?phone=…,
     * web.whatsapp.com/send?phone=…, whatsapp://send?phone=….
     */
    public static function fromWhatsappLink(string $url): ?string
    {
        $url = html_entity_decode(trim($url));

        if (preg_match('~^(?:https?://)?(?:www\.)?wa\.me/\+?(\d{8,15})~i', $url, $m)) {
            return self::normalize('+'.$m[1]);
        }

        if (preg_match('~(?:api\.whatsapp\.com|web\.whatsapp\.com|whatsapp\.com|^whatsapp:)/*send/?\?(?:[^#]*&)?phone=\+?([\d\s%2B+()-]{8,30})~i', $url, $m)) {
            $digits = (string) preg_replace('/\D/', '', urldecode($m[1]));

            return self::normalize('+'.$digits);
        }

        return null;
    }

    public static function isWhatsappLink(string $url): bool
    {
        return (bool) preg_match('~(?:^|//|\.)(?:wa\.me|api\.whatsapp\.com|web\.whatsapp\.com|chat\.whatsapp\.com)(?:/|$)|^whatsapp:~i', trim($url));
    }

    /** "5554999386422" → "+55 54 99938-6422", for people reading it. */
    public static function display(string $phone): string
    {
        if (str_starts_with($phone, '55') && in_array(strlen($phone), [12, 13], true)) {
            $area = substr($phone, 2, 2);
            $rest = substr($phone, 4);
            $split = strlen($rest) - 4;

            return "+55 {$area} ".substr($rest, 0, $split).'-'.substr($rest, $split);
        }

        return '+'.$phone;
    }

    /**
     * A Brazilian mobile written before the ninth digit (55 54 9999-3381)
     * gains it: WhatsApp and people write the modern form, and matching across
     * sources needs one spelling.
     */
    private static function modernMobile(string $digits): string
    {
        if (str_starts_with($digits, '55') && strlen($digits) === 12 && in_array($digits[4], ['6', '7', '8', '9'], true)) {
            return substr($digits, 0, 4).'9'.substr($digits, 4);
        }

        return $digits;
    }
}
