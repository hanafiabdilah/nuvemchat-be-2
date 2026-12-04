<?php

namespace App\Services\Prospecting;

use App\Support\OutboundHttp;
use App\Support\PublicUrl;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads a business's own website for the ways to reach it.
 *
 * A few pages only: the home page, then the ones its links call contact,
 * units, about… (`prospecting.crawl.max_pages`), plus one link-in-bio page
 * when the site points to one. Polite by construction: robots.txt is honoured,
 * the user agent says who we are and where to complain, and every request
 * goes through the same SSRF guard as the flow HTTP node — a website URL in a
 * listing is a URL somebody else typed.
 */
class WebsiteCrawler
{
    private bool $refused = false;

    /**
     * @return array{
     *   pages: list<string>,
     *   whatsapps: list<array{number: string, evidence: string}>,
     *   phones: list<string>,
     *   emails: list<string>,
     *   socials: list<string>,
     *   cnpjs: list<string>,
     *   blocked: bool,
     *   refused: bool,
     * }
     */
    public function crawl(string $url): array
    {
        $result = ['pages' => [], 'whatsapps' => [], 'phones' => [], 'emails' => [], 'socials' => [], 'cnpjs' => [], 'blocked' => false, 'refused' => false];
        $this->refused = false;
        $url = WebLinks::withScheme($url);
        $max = (int) config('prospecting.crawl.max_pages', 6);

        if (! PublicUrl::isFetchable($url)) {
            return $result;
        }

        $disallowed = $this->disallowed($url);

        if ($this->isDisallowed($url, $disallowed)) {
            $result['blocked'] = true;

            return $result;
        }

        $queue = [$url];
        $seen = [];
        $bioRead = false;

        while ($queue !== [] && count($result['pages']) < $max) {
            $page = array_shift($queue);
            $key = rtrim(strtolower($page), '/');

            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            $html = $this->fetch($page);

            if ($html === null) {
                continue;
            }

            $result['pages'][] = $page;
            $found = ContactExtractor::extract($html, $page);

            foreach (['whatsapps', 'phones', 'emails', 'socials', 'cnpjs'] as $field) {
                $result[$field] = [...$result[$field], ...$found[$field]];
            }

            foreach ($found['next'] as $next) {
                if (! $this->isDisallowed($next, $disallowed)) {
                    $queue[] = $next;
                }
            }

            // A link-in-bio page usually holds the WhatsApp the site only
            // hints at; one is enough.
            if (! $bioRead && ($bio = $found['bio'][0] ?? null) !== null && count($result['pages']) < $max) {
                $bioRead = true;
                array_unshift($queue, $bio);
            }
        }

        foreach (['phones', 'emails', 'socials', 'cnpjs'] as $field) {
            $result[$field] = array_values(array_unique($result[$field]));
        }

        $seen = [];
        $result['whatsapps'] = array_values(array_filter($result['whatsapps'], function (array $w) use (&$seen) {
            if (isset($seen[$w['number']])) {
                return false;
            }

            return $seen[$w['number']] = true;
        }));

        // The site answered, and the answer was "no robots" (403/401/429 from
        // a bot shield): said apart from a site that is down.
        $result['refused'] = $result['pages'] === [] && $this->refused;

        return $result;
    }

    private function fetch(string $url): ?string
    {
        if (! PublicUrl::isFetchable($url)) {
            return null;
        }

        $config = config('prospecting.crawl');

        try {
            $request = Http::withUserAgent((string) $config['user_agent'])
                ->withHeaders(['Accept' => 'text/html,application/xhtml+xml', 'Accept-Language' => 'pt-BR,pt;q=0.9'])
                ->timeout((int) $config['timeout'])
                ->connectTimeout((int) $config['connect_timeout']);
            $request = OutboundHttp::pinHost(OutboundHttp::guard($request, (int) $config['max_bytes']), $url);
            $response = $request->get($url);
        } catch (Throwable $e) {
            Log::info('Prospecting: website unreachable', ['host' => WebLinks::host($url), 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }

        if (! $response->successful()) {
            if (in_array($response->status(), [401, 403, 429], true)) {
                $this->refused = true;
            }

            return null;
        }

        $type = strtolower($response->header('Content-Type'));

        if ($type !== '' && ! str_contains($type, 'html')) {
            return null;
        }

        $body = $response->body();

        return strlen($body) > (int) $config['max_bytes'] ? substr($body, 0, (int) $config['max_bytes']) : $body;
    }

    /**
     * Paths robots.txt closes to us: the `*` group and any group naming
     * PinglyBot. An unreadable robots.txt closes nothing — the convention.
     *
     * @return list<string>
     */
    private function disallowed(string $url): array
    {
        $parts = parse_url($url);
        $robots = ($parts['scheme'] ?? 'https').'://'.($parts['host'] ?? '').(isset($parts['port']) ? ':'.$parts['port'] : '').'/robots.txt';

        try {
            $request = Http::withUserAgent((string) config('prospecting.crawl.user_agent'))->timeout(5)->connectTimeout(4);
            $response = OutboundHttp::pinHost(OutboundHttp::guard($request, 200_000), $robots)->get($robots);
        } catch (Throwable) {
            return [];
        }

        if (! $response->successful()) {
            return [];
        }

        // Groups of user-agent lines and their rules. A group naming us wins
        // over `*`, as the convention says; consecutive user-agent lines
        // share the rules that follow them.
        $groups = [];
        $current = null;
        $lastWasAgent = false;

        foreach (preg_split('/\r?\n/', $response->body()) as $line) {
            $line = trim(explode('#', $line)[0]);

            if (preg_match('/^user-agent:\s*(.+)$/i', $line, $m)) {
                if (! $lastWasAgent) {
                    $groups[] = ['agents' => [], 'disallow' => []];
                    $current = array_key_last($groups);
                }
                $groups[$current]['agents'][] = strtolower(trim($m[1]));
                $lastWasAgent = true;

                continue;
            }

            $lastWasAgent = false;

            if ($current !== null && preg_match('/^disallow:\s*(.*)$/i', $line, $m) && trim($m[1]) !== '') {
                $groups[$current]['disallow'][] = trim($m[1]);
            }
        }

        $ours = array_filter($groups, fn (array $g) => array_filter($g['agents'], fn (string $a) => str_contains($a, 'pinglybot')) !== []);
        $chosen = $ours !== [] ? $ours : array_filter($groups, fn (array $g) => in_array('*', $g['agents'], true));
        $paths = array_merge([], ...array_column($chosen, 'disallow'));

        return $paths;
    }

    /** @param  list<string>  $disallowed */
    private function isDisallowed(string $url, array $disallowed): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');

        foreach ($disallowed as $rule) {
            $prefix = rtrim(str_replace('*', '', $rule), '$');

            if ($prefix !== '' && str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
