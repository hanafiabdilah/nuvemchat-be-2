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

    /** Written in the dashboard's visual editor: a fragment of the narrow subset. */
    public const FORMAT_EDITOR = 'editor';

    /** HTML the person wrote or uploaded themselves: a whole document. */
    public const FORMAT_HTML = 'html';

    public const FORMATS = [self::FORMAT_EDITOR, self::FORMAT_HTML];

    /** Never kept in an uploaded document: they run code, submit data or load other pages. */
    private const DROPPED_IN_DOCUMENTS = [
        'script', 'style', 'link', 'meta', 'base', 'title', 'head', 'noscript', 'template',
        'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'portal',
        'form', 'input', 'button', 'select', 'option', 'optgroup', 'textarea', 'datalist', 'output',
        'dialog', 'svg', 'math',
    ];

    /** CSS that is dropped wherever it appears: positioning over the page, and old script hooks. */
    private const BLOCKED_CSS_PROPERTIES = ['behavior', '-moz-binding'];

    /** Elements whose inline style survives, and the only properties it may set. */
    private const STYLED = ['p', 'div', 'span', 'h1', 'h2', 'h3', 'h4', 'li', 'ul', 'ol', 'blockquote', 'a', 'img', 'table', 'td', 'th', 'tr', 'strong', 'em', 'u', 's', 'mark'];

    private const STYLE_PROPERTIES = [
        'color', 'background-color', 'text-align', 'font-weight', 'font-style',
        'text-decoration', 'width', 'height', 'max-width', 'margin-left', 'padding-left',
    ];

    private static ?HtmlSanitizer $sanitizer = null;

    private static ?HtmlSanitizer $documentSanitizer = null;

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
        // A whole document: only what the body shows is text.
        $html = preg_replace('/<(head|style|script|title)\b[^>]*>.*?<\/\1\s*>/is', '', $html) ?? $html;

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

    /**
     * The safe version of what the person sent, in its format: a fragment for
     * the editor, a whole document for HTML they wrote or uploaded.
     */
    public static function clean(?string $html, string $format = self::FORMAT_EDITOR): ?string
    {
        return $format === self::FORMAT_HTML ? self::sanitizeDocument($html) : self::sanitize($html);
    }

    /** What leaves in the mail. $quote (a reply's quoted original) goes at the end of the body. */
    public static function outgoing(string $clean, string $format, string $quote = ''): string
    {
        if ($format !== self::FORMAT_HTML) {
            return self::document($clean.$quote);
        }

        if ($quote === '') {
            return $clean;
        }

        // Not a regex replacement: the quote is the customer's text and may
        // hold "$1".
        $at = strripos($clean, '</body>');

        return $at === false ? $clean.$quote : substr($clean, 0, $at).$quote.substr($clean, $at);
    }

    /** The copy kept for the dashboard's reader (see archive()). */
    public static function kept(string $clean, string $format): string
    {
        return $format === self::FORMAT_HTML ? self::archiveDocument($clean) : self::archive($clean);
    }

    /**
     * HTML the person wrote or uploaded, made safe to send: a whole document.
     *
     * Much wider than the editor's subset — tables, the old attributes e-mail
     * layouts still use (bgcolor, cellpadding, align…), any inline style, and
     * the <style> blocks of the head — because that is what a designed e-mail
     * is made of, and rebuilding it from the editor's subset would flatten it.
     * What goes: anything that runs code (scripts, event handlers, javascript:
     * links), anything that loads another page or submits data (frames,
     * objects, forms), and CSS that escapes its box or fetches from anywhere
     * but http(s). Images must be http(s) links: data: images are dropped, as
     * most mail clients refuse them anyway.
     *
     * Null when nothing in it would be seen.
     */
    public static function sanitizeDocument(?string $html): ?string
    {
        if (! is_string($html) || trim($html) === '') {
            return null;
        }

        $html = mb_substr($html, 0, self::MAX_LENGTH);

        // The head's <style> blocks are kept after their own cleaning; the
        // sanitizer cannot keep them, and a designed e-mail leans on them.
        preg_match_all('/<style\b[^>]*>(.*?)<\/style\s*>/is', $html, $styles);
        $css = self::cleanCss(implode("\n", $styles[1] ?? []));

        $bodyStyle = self::bodyStyle('');
        if (preg_match('/<body\b([^>]*)>(.*?)(?:<\/body\s*>|$)/is', $html, $body)) {
            $bodyStyle = self::bodyStyle($body[1]);
            $inner = $body[2];
        } else {
            $inner = preg_replace('/<head\b[^>]*>.*?<\/head\s*>/is', '', $html) ?? $html;
        }

        $inner = preg_replace('/<style\b[^>]*>.*?<\/style\s*>/is', '', $inner) ?? $inner;
        $clean = self::filterStyles(self::documentSanitizer()->sanitize($inner), wide: true);
        // An image whose source was refused (data:, a relative path) is an empty box.
        $clean = preg_replace('/<img\b(?![^>]*\ssrc=)[^>]*>/i', '', $clean) ?? $clean;

        if (trim(self::toText($clean)) === '' && stripos($clean, '<img') === false) {
            return null;
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .($css !== '' ? '<style>'.$css.'</style>' : '')
            .'</head><body'.($bodyStyle !== '' ? ' style="'.htmlspecialchars($bodyStyle, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"' : '').'>'
            .trim($clean)
            .'</body></html>';
    }

    /**
     * archive() for a document from sanitizeDocument(): its head styles and its
     * body's own style repeated inside the body, where the reader keeps them.
     */
    public static function archiveDocument(string $document): string
    {
        preg_match_all('/<style\b[^>]*>(.*?)<\/style\s*>/is', $document, $styles);
        $css = implode('', $styles[1] ?? []);
        $bodyStyle = preg_match('/<body\b[^>]*\sstyle="([^"]*)"/i', $document, $m) ? $m[1] : '';

        $opening = '<div class="pingly-mail"'.($bodyStyle !== '' ? ' style="'.$bodyStyle.'"' : '').'>'
            .($css !== '' ? '<style>'.$css.'</style>' : '');

        $withBody = preg_replace('/(<body\b[^>]*>)/i', '$1'.str_replace(['\\', '$'], ['\\\\', '\\$'], $opening), $document, 1, $opened);
        if ($opened === 0 || ! is_string($withBody)) {
            return $document;
        }

        return preg_replace('/<\/body\s*>/i', '</div></body>', $withBody, 1) ?? $withBody;
    }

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
    private static function filterStyles(string $html, bool $wide = false): string
    {
        return preg_replace_callback('/\sstyle="([^"]*)"/i', function (array $m) use ($wide) {
            $kept = self::filterDeclarations(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $wide);

            return $kept === '' ? '' : ' style="'.htmlspecialchars($kept, ENT_QUOTES | ENT_HTML5, 'UTF-8').'"';
        }, $html) ?? $html;
    }

    /**
     * The declarations of one style attribute that may stay. The editor's
     * list is closed; a document keeps any property except the blocked ones,
     * and an http(s) url() is the only remote fetch allowed.
     */
    private static function filterDeclarations(string $style, bool $wide): string
    {
        $kept = [];

        foreach (explode(';', $style) as $declaration) {
            [$property, $value] = array_pad(array_map('trim', explode(':', $declaration, 2)), 2, '');
            $property = strtolower($property);

            if ($property === '' || $value === '') {
                continue;
            }

            if (! $wide) {
                if (! in_array($property, self::STYLE_PROPERTIES, true) || preg_match('/url\s*\(|expression|javascript:|[<>"\\\\]/i', $value)) {
                    continue;
                }
            } elseif (! self::allowedDeclaration($property, $value)) {
                continue;
            }

            $kept[] = $property.': '.$value;
        }

        return implode('; ', $kept);
    }

    private static function allowedDeclaration(string $property, string $value): bool
    {
        if (! preg_match('/^-?[a-z][a-z0-9-]*$/', $property) || in_array($property, self::BLOCKED_CSS_PROPERTIES, true)) {
            return false;
        }

        // Fixed to the window, a mail would sit over the dashboard reading it.
        if ($property === 'position' && preg_match('/fixed|sticky/i', $value)) {
            return false;
        }

        // Quotes are fine here (font names); the attribute is escaped again on
        // the way out. Backslash escapes are not: they spell "expression" in
        // ways a match would miss.
        if (preg_match('/expression|javascript:|vbscript:|[<>\\\\]/i', $value)) {
            return false;
        }

        if (preg_match_all('/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/i', $value, $urls)) {
            foreach ($urls[2] as $url) {
                if (! preg_match('#^https?://#i', trim($url))) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * A <style> block's CSS, without what does not belong in a mail: imports,
     * script hooks, breaking out of the block, fixed positioning, and fetches
     * from anything but http(s).
     */
    private static function cleanCss(string $css): string
    {
        $css = preg_replace('#/\*.*?\*/#s', '', $css) ?? '';
        // "<" is how a block ends early ("</style>"); a backslash spells a
        // blocked word in a way the patterns below would miss.
        $css = str_replace(['<', '\\'], '', $css);
        $css = preg_replace('/@(import|charset|namespace)\b[^;]*;?/i', '', $css) ?? '';
        $css = preg_replace('/expression\s*\(|javascript:|vbscript:|behavior\s*:|-moz-binding\s*:/i', 'x-removed(', $css) ?? '';
        $css = preg_replace('/position\s*:\s*(fixed|sticky)/i', 'position: static', $css) ?? '';
        $css = preg_replace_callback(
            '/url\s*\(\s*([\'"]?)(.*?)\1\s*\)/i',
            fn (array $m) => preg_match('#^https?://#i', trim($m[2])) ? 'url('.$m[1].trim($m[2]).$m[1].')' : 'none',
            $css,
        ) ?? '';

        return trim(mb_substr($css, 0, self::MAX_LENGTH));
    }

    /** The <body> tag's own look (style, bgcolor), kept on the new body. */
    private static function bodyStyle(string $attributes): string
    {
        $style = preg_match('/\sstyle\s*=\s*("([^"]*)"|\'([^\']*)\')/i', ' '.$attributes, $m)
            ? html_entity_decode(($m[2] ?? '') !== '' ? $m[2] : ($m[3] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';

        if (preg_match('/\sbgcolor\s*=\s*["\']?(#?[a-z0-9]+)/i', ' '.$attributes, $bg) && ! preg_match('/background/i', $style)) {
            $style = 'background-color: '.$bg[1].'; '.$style;
        }

        // Without a font of its own the mail would read in the client's
        // default serif; the visual editor's font is the better guess.
        if (! preg_match('/font-family/i', $style)) {
            $style = 'font-family: Arial, Helvetica, sans-serif; '.$style;
        }

        return self::filterDeclarations($style, wide: true);
    }

    private static function documentSanitizer(): HtmlSanitizer
    {
        if (self::$documentSanitizer !== null) {
            return self::$documentSanitizer;
        }

        $config = (new HtmlSanitizerConfig())
            ->allowStaticElements()
            ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])
            ->allowMediaSchemes(['http', 'https'])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(false)
            ->forceAttribute('a', 'target', '_blank')
            ->forceAttribute('a', 'rel', 'noopener noreferrer')
            ->withMaxInputLength(self::MAX_LENGTH);

        foreach (self::DROPPED_IN_DOCUMENTS as $element) {
            $config = $config->dropElement($element);
        }

        return self::$documentSanitizer = new HtmlSanitizer($config);
    }
}
