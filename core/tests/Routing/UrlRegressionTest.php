<?php

declare(strict_types=1);

namespace Ava\Tests\Routing;

use Ava\Http\Request;
use Ava\Http\UrlPath;
use Ava\Plugins\Hooks;
use Ava\Routing\PreviewLinks;
use Ava\Testing\TempSite;
use Ava\Testing\TestCase;

final class UrlRegressionTest extends TestCase
{
    private TempSite $site;

    public function setUp(): void
    {
        $this->site = new TempSite($this->app->allConfig());
        $this->site->page('pages/about.md', ['title' => 'About', 'status' => 'published']);
        $this->site->page('pages/café.md', ['title' => 'Café', 'status' => 'published']);
        $this->site->page('pages/secret-plans.md', ['title' => 'Secret plans', 'status' => 'draft']);
        $this->site->page('posts/first.md', ['title' => 'First', 'slug' => 'first', 'status' => 'published', 'date' => '2026-01-01']);
        $this->site->page('posts/second.md', ['title' => 'Second', 'slug' => 'second', 'status' => 'published', 'date' => '2026-01-02']);
    }

    public function tearDown(): void
    {
        $this->site->remove();
    }

    public function testTrailingSlashRedirectKeepsTheQueryString(): void
    {
        $response = $this->get('/blog/', ['paged' => '2'], '/blog/?paged=2');

        $this->assertEquals(301, $response->status());
        $this->assertEquals('/blog?paged=2', $response->header('Location'));
    }

    public function testArchiveTypeCannotBeSwappedByVisitors(): void
    {
        $content = $this->get('/blog', ['type' => 'page'], '/blog?type=page')->content();

        $this->assertStringContains('First', $content);
        $this->assertStringNotContains('Café', $content);
    }

    public function testNonAsciiUrlsWork(): void
    {
        $response = $this->get('/caf%C3%A9');

        $this->assertEquals(200, $response->status());
        $this->assertStringContains('Café', $response->content());
    }

    public function testEveryPageHasOneCanonicalSpelling(): void
    {
        // Each spelling would otherwise be a separate page (and a separate
        // webpage-cache entry).
        foreach (['/%61bout' => '/about', '/caf%c3%a9' => '/caf%C3%A9', '//about' => '/about'] as $variant => $canonical) {
            $response = $this->get($variant);
            $this->assertEquals(301, $response->status(), $variant);
            $this->assertEquals($canonical, $response->header('Location'), $variant);
        }
    }

    public function testDraftsArePreviewedAtTheirRealUrlWithSignedLinks(): void
    {
        $app = $this->site->app(['security' => ['preview_token' => 'a-long-random-preview-secret']]);
        $links = $app->router()->previewLinks();

        $this->assertEquals(404, $app->handle(new Request('GET', '/secret-plans'))->status());

        $url = $links->url('/secret-plans', time() + 3600);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $preview = $app->handle(new Request('GET', '/secret-plans', $query));
        $this->assertEquals(200, $preview->status());
        $this->assertStringContains('Secret plans', $preview->content());
        $this->assertEquals('private, no-store, max-age=0', $preview->header('Cache-Control'));

        // A link is for one path, and expires.
        parse_str((string) parse_url($links->url('/about', time() + 3600), PHP_URL_QUERY), $other);
        $this->assertEquals(404, $app->handle(new Request('GET', '/secret-plans', $other))->status());
        parse_str((string) parse_url($links->url('/secret-plans', time() - 1), PHP_URL_QUERY), $expired);
        $this->assertEquals(404, $app->handle(new Request('GET', '/secret-plans', $expired))->status());

        // The original token form still works.
        $legacy = ['preview' => '1', 'token' => 'a-long-random-preview-secret'];
        $this->assertEquals(200, $app->handle(new Request('GET', '/secret-plans', $legacy))->status());
        $this->assertEquals(404, $app->handle(new Request('GET', '/secret-plans', ['preview' => '1', 'token' => 'wrong']))->status());
    }

    public function testOnlyPaginatedRoutesCacheTheirPagedVariants(): void
    {
        for ($i = 3; $i <= 12; $i++) {
            $this->site->page("posts/post-{$i}.md", ['title' => "Post {$i}", 'slug' => "post-{$i}", 'status' => 'published', 'date' => '2026-02-01']);
        }

        foreach (['/feed.xml' => 'BYPASS', '/blog' => 'MISS'] as $path => $expected) {
            $response = $this->site->app()->handle(
                new Request('GET', "{$path}?paged=2", ['paged' => '2'], ['Host' => 'example.test'])
            );
            $this->assertEquals(200, $response->status(), $path);
            $this->assertEquals($expected, $response->header('X-Page-Cache'), $path);
        }
    }

    public function testStrayPagedOnUnpaginatedPagesRedirectsToTheBareUrl(): void
    {
        foreach (['/about', '/blog/first'] as $path) {
            $response = $this->site->app()->handle(
                new Request('GET', "{$path}?paged=2", ['paged' => '2'], ['Host' => 'example.test'])
            );
            $this->assertEquals(302, $response->status(), $path);
            $this->assertEquals($path, $response->header('Location'), $path);
        }

        // Once the bare page is cached, the redirect needs no render.
        $this->site->app()->handle(new Request('GET', '/about', [], ['Host' => 'example.test']));
        $cache = $this->site->app()->webpageCache();
        $this->assertEquals(302, $cache->unpaginatedRedirect(
            new Request('GET', '/about?paged=7', ['paged' => '7'], ['Host' => 'example.test'])
        )?->status());

        // Other parameters survive; only paged is dropped.
        $response = $this->site->app()->handle(
            new Request('GET', '/about?paged=2&ref=x', ['paged' => '2', 'ref' => 'x'], ['Host' => 'example.test'])
        );
        $this->assertEquals('/about?ref=x', $response->header('Location'));
    }

    public function testATemplateThatDeclaresPaginationKeepsItsPagedUrls(): void
    {
        $app = $this->site->app();
        $hooks = Hooks::snapshot();
        Hooks::addFilter('render.context', static function (array $context) use ($app): array {
            if (isset($context['request'])) {
                $app->declarePaginated(
                    $app->query()->type('post')->published()->perPage(1)->fromParams($context['request']->query())
                );
            }
            return $context;
        });

        try {
            $page2 = $app->handle(new Request('GET', '/about?paged=2', ['paged' => '2'], ['Host' => 'example.test']));
            $this->assertEquals(200, $page2->status());
            $this->assertEquals('MISS', $page2->header('X-Page-Cache'));

            $beyond = $app->handle(new Request('GET', '/about?paged=99', ['paged' => '99'], ['Host' => 'example.test']));
            $this->assertEquals(404, $beyond->status());
        } finally {
            Hooks::restore($hooks);
        }
    }

    public function testCachedPagesAnswerConditionalAndHeadRequests(): void
    {
        $miss = $this->site->app()->handle(new Request('GET', '/about', [], ['Host' => 'example.test']));
        $etag = (string) $miss->header('ETag');
        $this->assertEquals('MISS', $miss->header('X-Page-Cache'));
        $this->assertStringStartsWith('W/"', $etag);

        $conditional = $this->site->app()->handle(new Request('GET', '/about', [], ['Host' => 'example.test', 'If-None-Match' => $etag]));
        $this->assertEquals(304, $conditional->status());
        $this->assertEquals($etag, $conditional->header('ETag'));

        $head = $this->site->app()->handle(new Request('HEAD', '/about', [], ['Host' => 'example.test']));
        $this->assertEquals('HIT', $head->header('X-Page-Cache'));
    }

    public function testPathsEndingInColonDigitsAreNotTheHomepage(): void
    {
        // parse_url() reads ":1" as a port and fails, which used to leave
        // the path as "/" and serve the homepage at every such URL.
        foreach (['/a:1' => '/a:1', '/blog/post:2' => '/blog/post:2', '/a:1/b' => '/a:1/b', '/x?y=1:2' => '/x', '/x:1?y=2#z' => '/x:1'] as $uri => $path) {
            $this->assertEquals($path, (new Request('GET', $uri))->path(), $uri);
        }
        $this->assertEquals('//about', (new Request('GET', '//about'))->path());
        $this->assertEquals('/about', (new Request('GET', 'http://example.test/about?x=1'))->path());

        $this->assertEquals(404, $this->get('/a:1')->status());
        $this->assertEquals(404, $this->get('/about:1')->status());
    }

    public function testRunsOfTrailingSlashesRedirectToOneCanonicalUrl(): void
    {
        $on = ['routing' => ['trailing_slash' => true]];
        $off = ['routing' => ['trailing_slash' => false]];

        foreach ([[$on, '/about///', '/about/'], [$on, '/about//', '/about/'], [$on, '/about', '/about/'], [$off, '/about///', '/about'], [$off, '/about/', '/about']] as [$config, $path, $target]) {
            $response = $this->site->app($config)->handle(new Request('GET', $path));
            $this->assertEquals(301, $response->status(), $path);
            $this->assertEquals($target, $response->header('Location'), $path);
        }

        foreach ([[$on, '/about/'], [$off, '/about']] as [$config, $path]) {
            $this->assertEquals(200, $this->site->app($config)->handle(new Request('GET', $path))->status(), $path);
        }
        // The temp site has no homepage; the root must simply never redirect.
        foreach ([$on, $off] as $config) {
            $this->assertFalse($this->site->app($config)->handle(new Request('GET', '/'))->isRedirect());
        }

        $withQuery = $this->site->app($on)->handle(new Request('GET', '/blog//?paged=2', ['paged' => '2']));
        $this->assertEquals('/blog/?paged=2', $withQuery->header('Location'));
    }

    public function testEveryAcceptedPreviewValueGetsNoStoreHeaders(): void
    {
        $secret = 'a-long-random-preview-secret';
        $app = $this->site->app(['security' => ['preview_token' => $secret]]);

        // "0" is falsy in PHP but is still a preview request.
        foreach (['1', '0', 'yes'] as $value) {
            $response = $app->handle(new Request('GET', '/secret-plans', ['preview' => $value, 'token' => $secret]));
            $this->assertEquals(200, $response->status(), $value);
            $this->assertEquals('private, no-store, max-age=0', $response->header('Cache-Control'), $value);
            $this->assertEquals('no-referrer', $response->header('Referrer-Policy'), $value);
            $this->assertEquals('noindex, nofollow', $response->header('X-Robots-Tag'), $value);
        }

        $this->assertTrue(PreviewLinks::requested(new Request('GET', '/x', ['preview' => '0'])));
        $this->assertFalse(PreviewLinks::requested(new Request('GET', '/x', ['preview' => ''])));
        $this->assertFalse(PreviewLinks::requested(new Request('GET', '/x', ['preview' => ['1']])));
        $this->assertFalse(PreviewLinks::requested(new Request('GET', '/x')));
    }

    public function testShortPreviewSecretsLeavePreviewsOffAndSaySo(): void
    {
        $short = new PreviewLinks('test');
        $this->assertFalse($short->enabled());
        $this->assertFalse($short->allows(new Request('GET', '/x', ['preview' => '1', 'token' => 'test']), '/x'));
        $this->assertStringContains('at least 24 characters', (string) $short->problem());

        $app = $this->site->app(['security' => ['preview_token' => 'test']]);
        $this->assertEquals(404, $app->handle(new Request('GET', '/secret-plans', ['preview' => '1', 'token' => 'test']))->status());
        $this->assertTrue(
            array_filter($app->indexer()->lint()['errors'], static fn($e) => str_contains((string) $e, 'security.preview_token')) !== []
        );

        $exact = str_repeat('k', PreviewLinks::MIN_SECRET_LENGTH);
        $this->assertFalse((new PreviewLinks(substr($exact, 1)))->enabled());
        $long = new PreviewLinks($exact);
        $this->assertTrue($long->enabled());
        $this->assertNull($long->problem());
        $this->assertTrue($long->allows(new Request('GET', '/x', ['preview' => '1', 'token' => $exact]), '/x'));

        // Deliberately off is not a problem to report.
        $this->assertNull((new PreviewLinks(null))->problem());
        $this->assertNull((new PreviewLinks(''))->problem());
    }

    public function testPreviewsAreOffWithoutASecret(): void
    {
        $links = new PreviewLinks(null);

        $this->assertFalse($links->enabled());
        $this->assertFalse($links->allows(new Request('GET', '/x', ['preview' => '1', 'token' => '']), '/x'));
    }

    public function testUrlPathDecodingNeverCreatesSegments(): void
    {
        $this->assertEquals('/café', UrlPath::decode('/caf%C3%A9'));
        $this->assertEquals('/a%2Fb', UrlPath::decode('/a%2Fb'));
        $this->assertEquals('/a%00b', UrlPath::decode('/a%00b'));
        $this->assertEquals('/a%2Fb', UrlPath::canonical('/a%2fb'));
        $this->assertEquals('/a%20b', UrlPath::canonical('/a b'));
        $this->assertEquals('/caf%C3%A9', UrlPath::canonical('/café'));
        $this->assertEquals('/caf%C3%A9?x=%C3%A9', UrlPath::encodeForHeader('/café?x=%C3%A9'));
    }

    private function get(string $path, array $query = [], ?string $uri = null)
    {
        return $this->site->app()->handle(new Request('GET', $uri ?? $path, $query));
    }
}
