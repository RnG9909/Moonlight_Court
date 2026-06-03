<?php

namespace App\Services\Crawler;

use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Generic HTML crawler. Takes any URL, fetches the page, and extracts
 * (title, author, synopsis) using a cascade of strategies.
 *
 * Implementation: PHP's built-in DOMDocument + DOMXPath. No composer
 * dependencies — keeps the install footprint small and avoids the need
 * for `composer require` on hosts where that's painful (shared cPanel).
 *
 * Strategy order for each field (first non-empty hit wins):
 *
 *   title      → og:title → twitter:title → <h1> → <title>
 *   author     → meta[name=author] → meta[property=article:author]
 *                → [rel=author] text → common .byline / .author selectors
 *   synopsis   → og:description → meta[name=description]
 *                → twitter:description → schema.org WebPage description
 *                → common .synopsis / .summary / .excerpt selectors
 *
 * What we DON'T try to do:
 *   - Render JavaScript (no headless browser dep). Static HTML or
 *     server-rendered pages only.
 *   - Follow paywalls, login flows, or anti-bot challenges.
 *   - Extract the full body text (only the synopsis per current scope).
 */
class StoryCrawler
{
    protected int $connectTimeout = 5;
    protected int $totalTimeout = 15;

    protected string $userAgent = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/121.0.0.0 Safari/537.36';

    /**
     * @return array{title: string|null, author: string|null, synopsis: string|null, source_domain: string|null, final_url: string}
     * @throws RuntimeException on network / HTTP failure
     */
    public function crawl(string $url): array
    {
        $url = trim($url);
        if ($url === '' || ! filter_var($url, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Invalid URL.');
        }

        try {
            $response = Http::withHeaders([
                'User-Agent' => $this->userAgent,
                'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
                'Accept-Language' => 'en-US,en;q=0.5',
            ])
                ->connectTimeout($this->connectTimeout)
                ->timeout($this->totalTimeout)
                ->withOptions(['allow_redirects' => true])
                ->get($url);
        } catch (\Throwable $e) {
            Log::warning('StoryCrawler: HTTP error', ['url' => $url, 'error' => $e->getMessage()]);
            throw new RuntimeException('Could not reach ' . parse_url($url, PHP_URL_HOST) . ' — ' . $e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'The target site responded HTTP %d. The URL may be private, paywalled, or blocking crawlers.',
                $response->status(),
            ));
        }

        $html = $response->body();
        if (trim($html) === '') {
            throw new RuntimeException('The page returned no HTML content.');
        }

        $finalUrl = (string) ($response->effectiveUri() ?? $url);

        $doc = $this->parseHtml($html);
        $xpath = new DOMXPath($doc);

        return [
            'title' => $this->extractTitle($xpath),
            'author' => $this->extractAuthor($xpath),
            'synopsis' => $this->extractSynopsis($xpath),
            'source_domain' => parse_url($finalUrl, PHP_URL_HOST),
            'final_url' => $finalUrl,
        ];
    }

    /**
     * Parse the HTML, suppressing the avalanche of warnings PHP's libxml
     * produces for malformed real-world HTML. Most pages are technically
     * broken; we don't care, we just want best-effort DOM access.
     */
    protected function parseHtml(string $html): DOMDocument
    {
        // Force UTF-8 declaration so libxml doesn't mangle non-ASCII text.
        // The wrap-in-meta hack is the standard libxml workaround.
        $html = '<?xml encoding="UTF-8">' . $html;

        $doc = new DOMDocument();
        libxml_use_internal_errors(true);
        $doc->loadHTML($html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();

        return $doc;
    }

    /**
     * Title cascade. Strip "Site Name | Story Title" suffixes — keep the
     * longer half (heuristic: the story name is usually the longer of the
     * two, the site name a short brand).
     */
    protected function extractTitle(DOMXPath $xpath): ?string
    {
        $candidates = [
            $this->metaAttr($xpath, 'og:title', 'property'),
            $this->metaAttr($xpath, 'twitter:title', 'name'),
            $this->firstNodeText($xpath, '//h1'),
            $this->firstNodeText($xpath, '//title'),
        ];

        foreach ($candidates as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $parts = preg_split('/\s*[\|\-–—•»]\s*/u', $value, 2);
            if ($parts && count($parts) === 2) {
                $value = mb_strlen($parts[0]) > mb_strlen($parts[1]) ? $parts[0] : $parts[1];
            }
            return $this->normalize($value);
        }

        return null;
    }

    /**
     * Author cascade — meta tags first (most reliable), text selectors after.
     */
    protected function extractAuthor(DOMXPath $xpath): ?string
    {
        $candidates = [
            $this->metaAttr($xpath, 'author', 'name'),
            $this->metaAttr($xpath, 'article:author', 'property'),
            $this->metaAttr($xpath, 'book:author', 'property'),
            $this->firstNodeText($xpath, '//*[@rel="author"]'),
            $this->firstNodeTextByClass($xpath, 'byline'),
            $this->firstNodeTextByClass($xpath, 'author-name'),
            $this->firstNodeTextByClass($xpath, 'story-author'),
            $this->firstNodeTextByClass($xpath, 'fiction-author'),
        ];

        foreach ($candidates as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $cleaned = $this->normalize($value);
            $cleaned = preg_replace('/^(by|written by)\s+/iu', '', $cleaned) ?? $cleaned;
            if ($cleaned !== '') {
                return $cleaned;
            }
        }

        return null;
    }

    /**
     * Synopsis cascade — OG first, then meta description, then common
     * content selectors. Rejects too-short or single-word matches that are
     * almost certainly slugs or category names rather than real synopses.
     */
    protected function extractSynopsis(DOMXPath $xpath): ?string
    {
        $candidates = [
            $this->metaAttr($xpath, 'og:description', 'property'),
            $this->metaAttr($xpath, 'description', 'name'),
            $this->metaAttr($xpath, 'twitter:description', 'name'),
            $this->firstNodeText($xpath, '//*[@itemprop="description"]'),
            $this->firstNodeTextByClass($xpath, 'synopsis'),
            $this->firstNodeTextByClass($xpath, 'summary'),
            $this->firstNodeTextByClass($xpath, 'story-summary'),
            $this->firstNodeTextByClass($xpath, 'fiction-info-content'),
            $this->firstNodeTextByClass($xpath, 'fiction-info__description'),
            $this->firstNodeTextByClass($xpath, 'description'),
            $this->firstNodeTextByClass($xpath, 'excerpt'),
            $this->firstNodeTextByClass($xpath, 'entry-summary'),
        ];

        foreach ($candidates as $value) {
            if ($value === null) {
                continue;
            }
            $cleaned = $this->normalize($value);
            if (mb_strlen($cleaned) < 20 || ! str_contains($cleaned, ' ')) {
                continue;
            }
            return $cleaned;
        }

        return null;
    }

    /**
     * Get the `content` attribute of `<meta {keyAttr}="{keyValue}">`. The
     * keyAttr distinguishes between meta name="..." (legacy) and meta
     * property="..." (OpenGraph / standard).
     */
    protected function metaAttr(DOMXPath $xpath, string $keyValue, string $keyAttr): ?string
    {
        $query = sprintf('//meta[@%s="%s"]/@content', $keyAttr, addslashes($keyValue));
        $nodes = $xpath->query($query);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        return $nodes->item(0)?->nodeValue;
    }

    protected function firstNodeText(DOMXPath $xpath, string $query): ?string
    {
        $nodes = $xpath->query($query);
        if ($nodes === false || $nodes->length === 0) {
            return null;
        }
        return $nodes->item(0)?->textContent;
    }

    /**
     * Match an element by class name. CSS `.foo` doesn't directly translate
     * to XPath — we use `contains(concat(' ', @class, ' '), ' foo ')` which
     * correctly handles space-separated multi-class attributes.
     */
    protected function firstNodeTextByClass(DOMXPath $xpath, string $class): ?string
    {
        $safe = addslashes($class);
        $query = "//*[contains(concat(' ', normalize-space(@class), ' '), ' {$safe} ')]";
        return $this->firstNodeText($xpath, $query);
    }

    protected function normalize(?string $value): string
    {
        if ($value === null) {
            return '';
        }
        $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $collapsed = preg_replace('/\s+/u', ' ', $decoded) ?? $decoded;
        return trim($collapsed);
    }
}
