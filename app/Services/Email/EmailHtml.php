<?php

namespace App\Services\Email;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * The HTML an agent writes in the dashboard's e-mail editor, made safe to send
 * and to store.
 *
 * The editor already produces a narrow subset (paragraphs, lists, links, a few
 * inline styles), but the request is the browser's to shape, so nothing it
 * sends is trusted: every body is rebuilt from an allow-list here before it
 * reaches SMTP or the disk. That also covers what our own reader does with it
 * later — EmailHtmlBody sanitizes again on display, and two filters agreeing
 * is the point.
 *
 * Every mail still leaves with a plain-text part. Some clients show only that,
 * and the `messages.body` column (list preview, search) has always been text.
 */
final class EmailHtml
{
    /** The longest body accepted, in characters. A generous letter with inline styles is well under. */
    public const MAX_LENGTH = 500_000;

    /** Elements whose inline style survives, and the only properties it may set. */
    private const STYLED = ['p', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'li', 'ul', 'ol', 'blockquote', 'a', 'img', 'table', 'td', 'th', 'tr', 'strong', 'em', 'u', 's', 'mark'];

    private const STYLE_PROPERTIES = [
        'color', 'background-color', 'text-align', 'font-weight', 'font-style',
        'text-decoration', 'width', 'height', 'max-width', 'margin-left', 'padding-left',
    ];

    private static ?HtmlSanitizer $sanitizer = null;

    /**
     * The safe fragment, or null when there is nothing in it a person would
     * see — an editor left empty still sends `<p></p>`, and that must read as
     * "no body", not as a body.
     */
    public static function sanitize(?string $html): ?string
    {
        if (! is_string($html) || trim($html) === '') {
            return null;
        }

        $clean = self::sanitizer()->sanitize($html);
        $clean = self::filterStyles($clean);
        // Blank lines the editor leaves at either end carry nothing.
        $clean = preg_replace('/^(\s*<p(\s[^>]*)?>\s*(<br\s*\/?>)?\s*<\/p>)+|(<p(\s[^>]*)?>\s*(<br\s*\/?>)?\s*<\/p>\s*)+$/i', '', $clean) ?? $clean;
        // The editor's blank line is an empty paragraph. With paragraph margins
        // zeroed (see document()) it would collapse to nothing in the inbox.
        $clean = preg_replace('/<p(\s[^>]*)?>\s*<\/p>/i', '<p$1><br /></p>', $clean) ?? $clean;

        if (trim(self::toText($clean)) === '' && stripos($clean, '<img') === false) {
            return null;
        }

        return trim($clean);
    }

    /**
     * Plain-text rendering of a fragment: what the text/plain part carries and
     * what `messages.body` stores. Links keep their address next to the label,
     * since a text-only reader cannot follow the label.
     */
    public static function toText(string $html): string
    {
        $text = preg_replace_callback(
            '/<a\b[^>]*href="([^"]*)"[^>]*>(.*?)<\/a>/is',
            function (array $m) {
                $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $label = trim(html_entity_decode(strip_tags($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $bare = preg_replace('/^mailto:/i', '', $href);

                return ($label === '' || $label === $href || $label === $bare) ? $bare : $label.' ('.$bare.')';
            },
            $html,
        ) ?? $html;

        // A list item's text sits in its own paragraph; one line per item.
        $text = preg_replace(['/<li\b([^>]*)>\s*<p\b[^>]*>/i', '/<\/p>\s*<\/li>/i'], ['<li$1>', '</li>'], $text) ?? $text;
        $text = preg_replace('/<br\s*\/?>/i', "\n", $text) ?? $text;
        $text = preg_replace('/<li\b[^>]*>/i', '- ', $text) ?? $text;
        $text = preg_replace('/<\/(p|div|h[1-6]|li|tr|blockquote|ul|ol|table)>/i', "\n", $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        $lines = array_map('rtrim', preg_split('/\r\n|\r|\n/', $text) ?: []);
        $text = implode("\n", $lines);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }

    /**
     * A complete document around a fragment. Paragraph margins are zeroed
     * because the editor draws one paragraph per line: with the browser
     * default every Enter would read as a blank line in the recipient's inbox.
     */
    public static function document(string $fragment): string
    {
        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<style>'.self::STYLES.'</style>'
            .'</head><body style="'.self::BODY_STYLE.'">'
            .$fragment
            .'</body></html>';
    }

    /**
     * The copy kept for the dashboard (`html_path`). The same document, plus
     * the rules again inside the body: the inbox reader sanitizes with
     * DOMPurify, which drops the <head> and its <style>, so without this copy
     * every Enter would show as a blank line in our own sent mail. The reader
     * renders in a shadow root, so the scoped rules reach nothing else. A
     * forward sends this document as is; mail clients that read only the head
     * still have it there.
     */
    public static function archive(string $fragment): string
    {
        return self::document(
            '<div class="pingly-mail"><style>'
            .preg_replace('/(^|})([^{]+)\{/', '$1.pingly-mail $2{', self::STYLES)
            .'</style>'.$fragment.'</div>'
        );
    }

    private const STYLES = 'p{margin:0}blockquote{margin:0 0 0 .8ex;border-left:2px solid #d0d7de;padding-left:1ex;color:#57606a}img{max-width:100%;height:auto}';

    private const BODY_STYLE = 'font-family:Arial,Helvetica,sans-serif;font-size:14px;line-height:1.5;color:#1f2328';

    /** Plain text as a fragment: escaped, line breaks kept. */
    public static function fromText(string $text): string
    {
        return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false);
    }

    private static function sanitizer(): HtmlSanitizer
    {
        if (self::$sanitizer !== null) {
            return self::$sanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->allowSafeElements()
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(false)
            ->allowAttribute('style', self::STYLED)
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(self::MAX_LENGTH);

        return self::$sanitizer = new HtmlSanitizer($config);
    }

    /**
     * Keep only the inline declarations the editor can produce. The sanitizer
     * allows the attribute but not its contents, and CSS is a place a remote
     * fetch (`url(...)`) or an overlay (`position:fixed`) can hide.
     */
    private static function filterStyles(string $html): string
    {
        return preg_replace_callback('/\sstyle="([^"]*)"/i', function (array $m) {
            $kept = [];

            foreach (explode(';', html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $declaration) {
                [$property, $value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
                $property = strtolower($property);

                if ($property === '' || $value === '' || ! in_array($property, self::STYLE_PROPERTIES, true)) {
                    continue;
                }

                if (preg_match('/url\s*\(|expression|javascript:|[<>"\\\\]/i', $value)) {
                    continue;
                }

                $kept[] = $property.': '.$value;
            }

            return $kept === [] ? '' : ' style="'.htmlspecialchars(implode('; ', $kept), ENT_QUOTES | ENT_HTML5, 'UTF-8').'"';
        }, $html) ?? $html;
    }
}
