<?php

namespace App\Services\Insights;

/**
 * Hides personal data from a transcript before it leaves for the AI.
 *
 * Stable placeholders, one set per conversation: the same e-mail is
 * [EMAIL_1] every time it appears, so the analyst can still see that the
 * customer sent the same address twice — it just never sees the address.
 *
 * The order of the passes matters: credentials and URLs first (they contain
 * things that look like e-mails and numbers), then e-mails and tokens, then
 * the numbers from the most specific shape to the loosest — a CNPJ is also a
 * long run of digits, and a phone pass that ran first would eat it.
 *
 * The quotes the analyst returns are checked against this masked text, so
 * what is stored as evidence never carries the hidden values either.
 */
class PersonalDataMask
{
    /** @var array<string, array<string, string>> kind => value => placeholder */
    private array $seen = [];

    public function mask(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        // URLs with a user and password in them: http://user:pass@host
        $text = $this->replace(
            '~\b[a-z][a-z0-9+.-]*://[^\s:/@]+:[^\s@/]+@[^\s]+~iu',
            fn ($m) => $this->placeholder('CREDENTIAL', $m[0]),
            $text,
        );

        // Proxy credential lines: host:port:user:pass (and user:pass@host:port).
        $text = $this->replace(
            '~\b[\w.-]+:\d{2,5}:[^\s:]+:[^\s:]+\b~u',
            fn ($m) => $this->placeholder('CREDENTIAL', $m[0]),
            $text,
        );
        $text = $this->replace(
            '~\b[^\s:@]+:[^\s:@]+@[\w.-]+:\d{2,5}\b~u',
            fn ($m) => $this->placeholder('CREDENTIAL', $m[0]),
            $text,
        );

        // "senha: x", "password = x", "token: x" — the label stays, the value goes.
        $text = $this->replace(
            '~\b(senha|password|passwd|pass|token|api[ _-]?key|usu[aá]rio|user(?:name)?|login)(\s*[:=]\s*)(\S+)~iu',
            fn ($m) => $m[1].$m[2].$this->placeholder('SECRET', $m[3]),
            $text,
        );

        $text = $this->replace(
            '~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~u',
            fn ($m) => $this->placeholder('EMAIL', $m[0]),
            $text,
        );

        // Keys and bearer tokens: known prefixes, or long runs that mix
        // letters and digits the way no word does.
        $text = $this->replace(
            '~\b(?:sk|pk|rk|whsec|ghp|gho|xox[bpa])[-_][A-Za-z0-9_-]{10,}\b|\bBearer\s+[A-Za-z0-9._\~+/-]{16,}=*~u',
            fn ($m) => $this->placeholder('TOKEN', $m[0]),
            $text,
        );
        $text = $this->replace(
            '~\b(?=[A-Za-z0-9_-]{32,}\b)(?=[A-Za-z0-9_-]*\d)(?=[A-Za-z0-9_-]*[A-Za-z])[A-Za-z0-9_-]+\b~u',
            fn ($m) => $this->placeholder('TOKEN', $m[0]),
            $text,
        );

        $text = $this->replace(
            '~\b\d{2}\.?\d{3}\.?\d{3}/?\d{4}-?\d{2}\b~u',
            fn ($m) => $this->placeholder('CNPJ', $m[0]),
            $text,
        );
        $text = $this->replace(
            '~\b\d{3}\.?\d{3}\.?\d{3}-?\d{2}\b~u',
            fn ($m) => $this->placeholder('CPF', $m[0]),
            $text,
        );

        $text = $this->replace(
            '~\b(?:\d[ -]?){12,18}\d\b~u',
            function ($m) {
                $digits = preg_replace('/\D/', '', $m[0]);

                return self::luhn($digits) ? $this->placeholder('CARD', $m[0]) : $m[0];
            },
            $text,
        );

        return $this->replace(
            '~(?<![\w\[])(?:\+|\()?\d[\d\s().-]{7,}\d\b~u',
            function ($m) {
                $digits = preg_replace('/\D/', '', $m[0]);
                $length = strlen((string) $digits);

                return $length >= 10 && $length <= 15 ? $this->placeholder('PHONE', $m[0]) : $m[0];
            },
            $text,
        );
    }

    /**
     * preg_replace_callback, except that a pattern failing leaves the text as
     * it was: returning '' there would quietly empty a customer's message.
     */
    private function replace(string $pattern, callable $callback, string $text): string
    {
        $result = preg_replace_callback($pattern, $callback, $text);

        return $result ?? $text;
    }

    private function placeholder(string $kind, string $value): string
    {
        $key = mb_strtolower(trim($value));

        if (! isset($this->seen[$kind][$key])) {
            $this->seen[$kind][$key] = '['.$kind.'_'.(count($this->seen[$kind] ?? []) + 1).']';
        }

        return $this->seen[$kind][$key];
    }

    private static function luhn(string $digits): bool
    {
        $length = strlen($digits);

        if ($length < 13 || $length > 19) {
            return false;
        }

        $sum = 0;

        for ($i = 0; $i < $length; $i++) {
            $digit = (int) $digits[$length - 1 - $i];

            if ($i % 2 === 1) {
                $digit *= 2;
                $digit = $digit > 9 ? $digit - 9 : $digit;
            }

            $sum += $digit;
        }

        return $sum % 10 === 0;
    }
}
