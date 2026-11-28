<?php

declare(strict_types=1);

namespace Ava\Rendering;

use Ava\Application;
use Ava\Content\Item;
use Ava\Content\Query;
use Ava\Content\Terms;

/**
 * Template Helpers
 *
 * Helper functions available in templates via $ava variable.
 */
final class TemplateHelpers
{
    private Application $app;
    private Engine $engine;

    /** @var array<string, int|false> Cached asset modification times (false = doesn't exist) */
    private static array $assetMtimes = [];

    public function __construct(Application $app, Engine $engine)
    {
        $this->app = $app;
        $this->engine = $engine;
    }

    // === Content Rendering ===

    /**
     * Render a content item's body to HTML.
     * 
     * Uses pre-rendered cache if available for faster page loads.
     * Content key is stored in the item during indexing.
     */
    public function body(Item $item): string
    {
        return $this->engine->renderItem($item);
    }

    /**
     * Render Markdown to HTML.
     */
    public function markdown(string $markdown): string
    {
        return $this->engine->renderMarkdown($markdown);
    }

    /**
     * Render a partial template.
     */
    public function partial(string $name, array $data = []): string
    {
        return $this->engine->partial($name, $data);
    }

    /**
     * Expand path aliases in a string.
     */
    public function expand(string $content): string
    {
        return $this->engine->expandAliases($content);
    }

    // === URL Helpers ===

    /**
     * Get the URL for a content item.
     *
     * Pass the item itself: `$ava->url($entry)`. The two-argument form takes a
     * type and content key; for hierarchical types that key is the path (for
     * example "about/team"), so passing `$entry->slug()` breaks nested pages.
     */
    public function url(Item|string $item, ?string $key = null): ?string
    {
        if ($item instanceof Item) {
            return $this->app->router()->urlFor($item->type(), $item->contentKey());
        }

        return $key === null ? null : $this->app->router()->urlFor($item, $key);
    }

    public function termUrl(string $taxonomy, string $term): ?string
    {
        return $this->app->router()->urlForTerm($taxonomy, $term);
    }

    /**
     * Get the site base URL.
     */
    public function baseUrl(): string
    {
        return $this->app->config('site.base_url', '');
    }

    /**
     * Build a full URL from a path. Already-absolute URLs (https://…, //cdn…)
     * are returned unchanged.
     */
    public function fullUrl(string $path): string
    {
        if (preg_match('#^([a-z][a-z0-9+.-]*:)?//#i', $path) === 1) {
            return $path;
        }

        return rtrim($this->baseUrl(), '/') . '/' . ltrim($path, '/');
    }

    /**
     * Get asset URL (with cache busting if file exists).
     * 
     * For theme assets, use: $ava->asset('style.css') or $ava->asset('js/app.js')
     * For public assets, use: $ava->asset('/assets/file.css') (leading slash)
     * 
     * Modification times are cached in memory to avoid repeated filesystem calls.
     */
    public function asset(string $path): string
    {
        // If path starts with /, it's a public asset
        if (str_starts_with($path, '/')) {
            $fullPath = $this->app->path('public/' . ltrim($path, '/'));
            $mtime = $this->getAssetMtime($fullPath);

            if ($mtime !== false) {
                return $path . '?v=' . $mtime;
            }

            return $path;
        }

        // Otherwise, it's a theme asset
        $themePath = $this->app->configPath('themes') . '/' . $this->app->themeName() . '/assets/' . $path;
        $mtime = $this->getAssetMtime($themePath);

        if ($mtime !== false) {
            return '/theme/' . $path . '?v=' . $mtime;
        }

        return '/theme/' . $path;
    }

    /**
     * Get cached asset modification time.
     * 
     * @return int|false Modification time or false if file doesn't exist
     */
    private function getAssetMtime(string $fullPath): int|false
    {
        if (!isset(self::$assetMtimes[$fullPath])) {
            self::$assetMtimes[$fullPath] = @filemtime($fullPath);
        }
        return self::$assetMtimes[$fullPath];
    }

    // === Query Helpers ===

    /**
     * Create a new query.
     */
    public function query(): Query
    {
        return new Query($this->app);
    }

    /**
     * Get recent items of a type.
     */
    public function recent(string $type, int $count = 5): array
    {
        return $this->query()
            ->type($type)
            ->published()
            ->orderBy('date', 'desc')
            ->perPage($count)
            ->get();
    }

    /**
     * Get a specific content item.
     *
     * Same visibility rule as the router: published and unlisted come back,
     * drafts don't. A template can't tell whether the visitor is allowed to
     * see unpublished content, so this helper never hands it any.
     */
    public function get(string $type, string $slug): ?Item
    {
        $item = $this->app->repository()->get($type, $slug);

        if ($item === null || (!$item->isPublished() && !$item->isUnlisted())) {
            return null;
        }

        return $item;
    }

    public function terms(string $taxonomy): array
    {
        return $this->app->repository()->terms($taxonomy);
    }

    /**
     * Get the display name for a taxonomy term.
     * Returns the proper name from taxonomy config, or title-cases the slug.
     */
    public function termName(string $taxonomy, string $term): string
    {
        $slug = Terms::slug($term);
        $name = $this->app->repository()->term($taxonomy, $slug)['name'] ?? null;

        return is_scalar($name) ? (string) $name : Terms::displayName($term, $slug);
    }

    // === SEO Helpers ===

    /**
     * Generate meta tags for a content item.
     */
    public function metaTags(Item $item): string
    {
        $tags = [];

        // Title
        $metaTitle = $item->metaTitle();
        $title = $metaTitle ?? $item->title();
        $documentTitle = $title;
        if ($metaTitle === null) {
            $titleFormat = $this->app->config('site.title_format', '{title} · {site}');
            if (is_string($titleFormat)) {
                $documentTitle = strtr($titleFormat, [
                    '{title}' => $title,
                    '{site}' => (string) $this->app->config('site.name', ''),
                ]);
            }
        }
        $tags[] = '<title>' . $this->escape($documentTitle) . '</title>';

        // Description
        $description = $item->metaDescription() ?? $item->excerpt();
        if ($description) {
            $tags[] = '<meta name="description" content="' . $this->escape($description) . '">';
        }

        // Canonical — use explicit frontmatter value, or fall back to the item's routed URL
        $canonical = $item->canonical();
        if ($canonical) {
            $canonical = $this->fullUrl($this->engine->expandAliases($canonical));
        } else {
            $path = $this->url($item);
            if ($path !== null) {
                $canonical = $this->fullUrl($path);
            }
        }
        if ($canonical) {
            $tags[] = '<link rel="canonical" href="' . $this->escape($canonical) . '">';
        }

        // noindex
        if ($item->noindex()) {
            $tags[] = '<meta name="robots" content="noindex">';
        }

        // Open Graph — og:type varies by content type rather than being hardcoded
        $ogType = match ($item->type()) {
            'post' => 'article',
            default => 'website',
        };

        $tags[] = '<meta property="og:title" content="' . $this->escape($title) . '">';
        $tags[] = '<meta property="og:type" content="' . $this->escape($ogType) . '">';

        if ($canonical) {
            $tags[] = '<meta property="og:url" content="' . $this->escape($canonical) . '">';
        }

        if ($description) {
            $tags[] = '<meta property="og:description" content="' . $this->escape($description) . '">';
        }

        $image = $item->ogImage() ?: $this->app->config('site.og_image');
        $imageUrl = null;
        if (is_string($image) && $image !== '') {
            $imageUrl = $this->fullUrl($this->engine->expandAliases($image));
            $tags[] = '<meta property="og:image" content="' . $this->escape($imageUrl) . '">';
        }

        // Twitter — always emit the minimum set; image is conditional
        $twitterCard = $imageUrl !== null ? 'summary_large_image' : 'summary';
        $tags[] = '<meta name="twitter:card" content="' . $twitterCard . '">';
        $tags[] = '<meta name="twitter:title" content="' . $this->escape($title) . '">';
        if ($description) {
            $tags[] = '<meta name="twitter:description" content="' . $this->escape($description) . '">';
        }
        if ($imageUrl !== null) {
            $tags[] = '<meta name="twitter:image" content="' . $this->escape($imageUrl) . '">';
        }

        return implode("\n    ", $tags);
    }

    /**
     * Generate per-item asset tags.
     */
    public function itemAssets(Item $item): string
    {
        $tags = [];

        foreach ($item->css() as $css) {
            $url = $this->engine->expandAliases($css);
            $url = $this->sanitizeAssetUrl($url);
            if ($url !== null) {
                $tags[] = '<link rel="stylesheet" href="' . $this->escape($url) . '">';
            }
        }

        foreach ($item->js() as $js) {
            $url = $this->engine->expandAliases($js);
            $url = $this->sanitizeAssetUrl($url);
            if ($url !== null) {
                $tags[] = '<script src="' . $this->escape($url) . '" defer></script>';
            }
        }

        return implode("\n    ", $tags);
    }

    /**
     * Validate asset URLs to prevent javascript: or data: injection.
     *
     * Allows:
     * - Absolute paths ("/assets/app.css")
     * - http/https URLs
     *
     * Returns null for disallowed schemes or malformed URLs.
     */
    private function sanitizeAssetUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        // Block dangerous schemes
        if (preg_match('/^\s*(javascript|data|vbscript):/i', $url)) {
            return null;
        }

        // Allow absolute paths
        if (str_starts_with($url, '/')) {
            return $url;
        }

        // Allow http(s) URLs only
        if (preg_match('#^https?://#i', $url)) {
            return $url;
        }

        return null;
    }

    // === Pagination Helpers ===

    /**
     * Generate pagination HTML.
     */
    public function pagination(Query $query, string $baseUrl = ''): string
    {
        $pagination = $query->pagination();

        if ($pagination['total_pages'] <= 1) {
            return '';
        }

        $html = '<nav class="pagination" aria-label="Pagination">';

        // Previous link
        if ($pagination['has_previous']) {
            $prevUrl = $this->pageUrl($baseUrl, $pagination['current_page'] - 1);
            $html .= '<a href="' . htmlspecialchars($prevUrl, ENT_QUOTES, 'UTF-8') . '" class="pagination-prev">Previous</a> ';
        }

        // Page numbers
        $html .= '<span class="pagination-info">';
        $html .= 'Page ' . $pagination['current_page'] . ' of ' . $pagination['total_pages'];
        $html .= '</span>';

        // Next link
        if ($pagination['has_more']) {
            $nextUrl = $this->pageUrl($baseUrl, $pagination['current_page'] + 1);
            $html .= ' <a href="' . htmlspecialchars($nextUrl, ENT_QUOTES, 'UTF-8') . '" class="pagination-next">Next</a>';
        }

        $html .= '</nav>';

        return $html;
    }

    /**
     * Declare that this page paginates $query with ?paged.
     *
     * Archives and taxonomy pages are paginated by their route. Any other
     * page that reads ?paged itself must say so here; without it, ?paged is
     * redirected away, because it would render the same page uncached.
     */
    public function paginated(Query $query): Query
    {
        $this->app->declarePaginated($query);

        return $query;
    }

    /**
     * Build a page URL.
     */
    private function pageUrl(string $baseUrl, int $page): string
    {
        $separator = str_contains($baseUrl, '?') ? '&' : '?';
        return $baseUrl . $separator . 'paged=' . $page;
    }

    // === Date Helpers ===

    /**
     * Format a date using site timezone and optional format.
     */
    public function date(\DateTimeInterface $date, ?string $format = null): string
    {
        $format = $format ?? $this->app->config('site.date_format', 'F j, Y');
        $timezone = $this->app->config('site.timezone', 'UTC');
        
        // Convert to site timezone
        $tz = new \DateTimeZone($timezone);
        $localDate = $date instanceof \DateTimeImmutable 
            ? $date->setTimezone($tz) 
            : \DateTimeImmutable::createFromInterface($date)->setTimezone($tz);
        
        return $localDate->format($format);
    }

    /**
     * Get relative time (e.g., "2 days ago").
     */
    public function ago(\DateTimeInterface $date): string
    {
        $now = new \DateTimeImmutable();
        $diff = $now->diff($date);

        if ($diff->y > 0) {
            return $diff->y . ' year' . ($diff->y > 1 ? 's' : '') . ' ago';
        }
        if ($diff->m > 0) {
            return $diff->m . ' month' . ($diff->m > 1 ? 's' : '') . ' ago';
        }
        if ($diff->d > 0) {
            return $diff->d . ' day' . ($diff->d > 1 ? 's' : '') . ' ago';
        }
        if ($diff->h > 0) {
            return $diff->h . ' hour' . ($diff->h > 1 ? 's' : '') . ' ago';
        }
        if ($diff->i > 0) {
            return $diff->i . ' minute' . ($diff->i > 1 ? 's' : '') . ' ago';
        }

        return 'just now';
    }

    // === Utility Helpers ===

    /**
     * Escape HTML.
     */
    public function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Alias for escape.
     */
    public function e(string $value): string
    {
        return $this->escape($value);
    }

    /**
     * Truncate text to word limit.
     */
    public function excerpt(string $text, int $words = 55): string
    {
        $text = strip_tags($text);
        $parts = preg_split('/\s+/', $text, $words + 1, PREG_SPLIT_NO_EMPTY);

        if (count($parts) > $words) {
            array_pop($parts);
            return implode(' ', $parts) . '…';
        }

        return implode(' ', $parts);
    }

    /**
     * Get site configuration value.
     */
    public function config(string $key, mixed $default = null): mixed
    {
        return $this->app->config($key, $default);
    }
}
