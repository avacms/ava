<?php

declare(strict_types=1);

namespace Ava\Tests\Http;

use Ava\Application;
use Ava\Content\Index\IndexStore;
use Ava\Http\Request;
use Ava\Http\Response;
use Ava\Http\WebpageCache;
use Ava\Testing\TestCase;

/**
 * Regression tests for public webpage-cache eligibility.
 */
final class WebpageCacheTest extends TestCase
{
    private string $storageRelative;
    private string $storageAbsolute;

    public function setUp(): void
    {
        $this->storageRelative = 'storage/test-webpage-cache-' . bin2hex(random_bytes(6));
        $this->storageAbsolute = AVA_ROOT . '/' . $this->storageRelative;
        mkdir($this->storageAbsolute . '/cache/pages', 0755, true);
    }

    public function tearDown(): void
    {
        // Release temporary Application/Indexer cycles and their file locks.
        gc_collect_cycles();
        $this->removeDirectory($this->storageAbsolute);
    }

    public function testPreviewRequestCannotWriteWhenContentEnablesCaching(): void
    {
        $cache = $this->createCache();
        $request = new Request('GET', '/draft', [
            'preview' => '1',
            'token' => 'secret',
        ]);

        $cache->put($request, Response::html('draft content'), true);

        $this->assertEquals(0, $cache->stats()['count']);
        $this->assertNull($cache->get(new Request('GET', '/draft')));
    }

    public function testPostRequestCannotWriteWhenContentEnablesCaching(): void
    {
        $cache = $this->createCache();

        $cache->put(
            new Request('POST', '/page'),
            Response::html('posted content'),
            true
        );

        $this->assertEquals(0, $cache->stats()['count']);
    }

    public function testExcludedPathCannotWriteWhenContentEnablesCaching(): void
    {
        $cache = $this->createCache();

        $cache->put(
            new Request('GET', '/private/page'),
            Response::html('private content'),
            true
        );

        $this->assertEquals(0, $cache->stats()['count']);
    }

    public function testWildcardExclusionOnlyMatchesIntendedPathPrefix(): void
    {
        $cache = $this->createCache();

        $this->assertFalse($cache->isCacheable(new Request('GET', '/private/page')));
        $this->assertTrue($cache->isCacheable(new Request('GET', '/private-page')));
    }

    public function testCleanGetCanStillBeCachedWhenContentEnablesCaching(): void
    {
        $cache = $this->createCache();
        $request = new Request('GET', '/public-page');

        $cache->put($request, Response::html('public content'), true);

        $cached = $cache->get($request);
        $this->assertNotNull($cached);
        $this->assertEquals('public content', $cached->content());
    }

    public function testNonHtmlResponseIsNotCached(): void
    {
        $cache = $this->createCache();
        $request = new Request('GET', '/api/data.json');

        $cache->put($request, Response::json(['visitor' => 'specific']));

        $this->assertEquals(0, $cache->stats()['count']);
        $this->assertNull($cache->get($request));
    }

    public function testFeedsAndSitemapsAreCachedLikePages(): void
    {
        // Bots poll these constantly and they only change when content does.
        $cache = $this->createCache();
        $request = new Request('GET', '/feed.xml');

        $cache->put(
            $request,
            new Response('<rss></rss>', 200, ['Content-Type' => 'application/rss+xml; charset=utf-8'])
        );

        $this->assertEquals('<rss></rss>', $cache->get($request)?->content());
        $this->assertEquals('application/rss+xml; charset=utf-8', $cache->get($request)?->header('Content-Type'));
    }

    public function testExplicitHtmlResponseCanBeCached(): void
    {
        $cache = $this->createCache();
        $request = new Request('GET', '/html-page');

        $cache->put($request, Response::html('html content'));

        $this->assertNotNull($cache->get($request));
    }

    public function testPreviewResponseGetsPrivateNoStoreHeaders(): void
    {
        $app = $this->createApplication();
        $method = new \ReflectionMethod($app, 'applyPublicSecurityHeaders');
        $response = $method->invoke(
            $app,
            Response::html('preview'),
            new Request('GET', '/draft', ['preview' => '1', 'token' => 'secret'])
        );

        $this->assertEquals('private, no-store, max-age=0', $response->header('Cache-Control'));
        $this->assertEquals('no-cache', $response->header('Pragma'));
        $this->assertEquals('no-referrer', $response->header('Referrer-Policy'));
        $this->assertEquals('noindex, nofollow', $response->header('X-Robots-Tag'));
    }

    public function testPreBootCacheIsBypassedInAutomaticIndexMode(): void
    {
        $app = $this->createApplication('auto');
        $request = new Request('GET', '/public-page');
        $app->webpageCache()->put($request, Response::html('cached'));

        $response = $app->handle($request);
        $this->assertNotEquals('cached', $response->content());
        $this->assertNull($response->header('X-Page-Cache'));
        $this->assertEquals(0, $app->webpageCache()->stats()['count']);
    }

    public function testPreBootCacheIsAllowedInManualIndexMode(): void
    {
        $app = $this->createApplication('never');
        $request = new Request('GET', '/public-page');
        $app->webpageCache()->put($request, Response::html('cached'));

        $this->assertEquals('cached', $app->handle($request)->content());
        $this->assertFalse(is_file($this->storageAbsolute . '/cache/.rebuild.lock'));
    }

    public function testPagesRenderedFromAReplacedIndexAreNeverServed(): void
    {
        $rendering = $this->createApplication('never');
        [$first] = $rendering->indexStore()->createGeneration();
        $rendering->indexStore()->publish($first, 'array', []);
        $request = new Request('GET', '/page');

        // A rebuild publishes while that request is still rendering...
        $rebuild = new IndexStore($this->storageAbsolute);
        [$second] = $rebuild->createGeneration();
        $rebuild->publish($second, 'array', []);

        // ...and the page it rendered from the old index lands after the clear.
        $this->assertTrue($rendering->webpageCache()->put($request, Response::html('stale')));
        $this->assertNull($this->createApplication('never')->webpageCache()->get($request));

        $this->createApplication('never')->webpageCache()->put($request, Response::html('fresh'));
        $this->assertEquals('fresh', $this->createApplication('never')->webpageCache()->get($request)?->content());

        // A rebuild that keeps cached pages carries the stamp over.
        [$third] = $rebuild->createGeneration();
        $rebuild->publish($third, 'array', [], $rebuild->reloadState()['stamp']);
        $this->assertEquals('fresh', $this->createApplication('never')->webpageCache()->get($request)?->content());
    }

    public function testCachedPagesRevalidateWithEtagsAndServeHead(): void
    {
        $cache = $this->createCache();
        $cache->put(new Request('GET', '/page'), Response::html('cached'));

        $etag = (string) $cache->get(new Request('GET', '/page'))?->header('ETag');
        $this->assertSame(WebpageCache::etag('cached'), $etag);

        $revalidated = $cache->get(new Request('GET', '/page', [], ['If-None-Match' => '"other", ' . $etag]));
        $this->assertEquals(304, $revalidated?->status());
        $this->assertEquals('', $revalidated?->content());
        $this->assertEquals(200, $cache->get(new Request('GET', '/page', [], ['If-None-Match' => 'W/"other"']))?->status());

        $this->assertEquals('cached', $cache->get(new Request('HEAD', '/page'))?->content());
    }

    public function testAuthenticatedRequestsCannotReadOrPopulateSharedCache(): void
    {
        $cache = $this->createCache();
        $clean = new Request('GET', '/public-page');
        foreach (['Cookie' => 'PHPSESSID=secret', 'Authorization' => 'Bearer secret'] as $header => $value) {
            $request = new Request('GET', '/public-page', [], [$header => $value]);
            $this->assertFalse($cache->put($request, Response::html('private'), true));
            $this->assertNull($cache->get($clean));
            $this->assertTrue($cache->put($clean, Response::html('public')));
            $this->assertNull($cache->get($request));
            $cache->clear();
        }
    }

    public function testManualModeUsesTheSameAuthenticationPolicy(): void
    {
        $app = $this->createApplication('never');
        $app->webpageCache()->put(new Request('GET', '/missing'), Response::html('cached'));
        $response = $app->handle(new Request('GET', '/missing', [], ['Cookie' => 'PHPSESSID=secret']));
        $this->assertEquals(404, $response->status());
        $this->assertNotEquals('cached', $response->content());
    }

    public function testOnlyThePhpSessionCookieBypassesTheSharedCache(): void
    {
        $cache = $this->createCache();
        $sessionName = session_name() ?: 'PHPSESSID';

        // Analytics and consent cookies are set on almost every first visit,
        // and Ava reads none of them. Treating any cookie as private would
        // mean returning visitors never see a cache hit. A page that really
        // does vary per visitor keeps itself out via Vary/Cache-Control on the
        // response, or via webpage_cache.exclude.
        foreach ([
            '_ga=GA1.1.123',
            '_ga=GA1.1.123; _fbp=fb.1.2',
            'consent=all',
            'PHPSESSIDX=notthesessioncookie',
        ] as $cookie) {
            $this->assertTrue(
                $cache->isCacheable(new Request('GET', '/page', [], ['Cookie' => $cookie])),
                $cookie
            );
        }

        foreach ([
            $sessionName . '=abc',
            '_ga=GA1.1.123; ' . $sessionName . '=abc',
            ' ' . $sessionName . ' = abc ',
        ] as $cookie) {
            $this->assertFalse(
                $cache->isCacheable(new Request('GET', '/page', [], ['Cookie' => $cookie])),
                $cookie
            );
        }
    }

    public function testResponsesThatDeclareTheyVaryAreNotShared(): void
    {
        // The general answer for cookie-dependent output: the response says so
        // and is never stored, so no cookie guessing is needed in isCacheable.
        $cache = $this->createCache();
        $request = new Request('GET', '/page', [], ['Cookie' => 'currency=GBP']);

        $this->assertTrue($cache->isCacheable($request));
        $this->assertFalse($cache->put(
            $request,
            Response::html('£10')->withHeader('Vary', 'Cookie')
        ));
        $this->assertEquals(0, $cache->stats()['count']);
    }

    public function testResponsesWithPrivateOrVaryingPolicyAreNotStored(): void
    {
        $cache = $this->createCache();
        $request = new Request('GET', '/page');
        foreach ([
            ['cache-control' => 'private, no-store'],
            ['Cache-Control' => 'no-cache'],
            ['Cache-Control' => 'public, max-age=0'],
            ['Set-Cookie' => 'session=secret'],
            ['Vary' => 'Accept-Language'],
            ['Vary' => '*'],
            ['Pragma' => 'no-cache'],
            ['Expires' => 'Thu, 01 Jan 1970 00:00:00 GMT'],
        ] as $headers) {
            $this->assertFalse($cache->put($request, Response::html('private')->withHeaders($headers)));
        }
        $this->assertNull($cache->get($request));
    }

    public function testClientCacheDirectivesCannotDisableTheSharedCache(): void
    {
        // Honouring these would give any client a one-header switch for
        // forcing a full render on every request. A shared cache may ignore
        // them (RFC 9111 5.2.1.4), and this one does.
        $cache = $this->createCache();
        $cache->put(new Request('GET', '/page'), Response::html('cached'));

        foreach ([
            ['Cache-Control' => 'no-cache'],
            ['Cache-Control' => 'no-store, max-age=0'],
            ['Pragma' => 'no-cache'],
        ] as $headers) {
            $request = new Request('GET', '/page', [], $headers);
            $this->assertEquals('cached', $cache->get($request)?->content(), key($headers));
        }
    }

    public function testUtmQueriesReadButNeverWriteTheSharedEntry(): void
    {
        $cache = $this->createCache();
        $tagged = new Request('GET', '/page?utm_source=newsletter', ['utm_source' => 'newsletter']);

        // A template could echo the tag; that page must not be served to everyone.
        $this->assertFalse($cache->put($tagged, Response::html('hello newsletter reader')));

        $this->assertTrue($cache->put(new Request('GET', '/page'), Response::html('public')));
        $this->assertEquals('public', $cache->get($tagged)?->content());
    }

    public function testArchivePagesAreCachedUnderTheirOwnKey(): void
    {
        $cache = $this->createCache();
        $bare = new Request('GET', '/blog');
        $page2 = new Request('GET', '/blog?paged=2', ['paged' => '2']);

        $this->assertTrue($cache->put($bare, Response::html('page one')));
        $this->assertFalse($cache->put($page2, Response::html('page one again')), 'route does not paginate');
        $this->assertTrue($cache->put($page2, Response::html('page two'), paginated: true));

        $this->assertEquals('page one', $cache->get($bare)?->content());
        $this->assertEquals('page two', $cache->get($page2)?->content());
        $this->assertEquals(2, $cache->stats()['count']);

        // ?paged=1 renders the bare URL, so it must not claim a second entry.
        $this->assertEquals(
            'page one',
            $cache->get(new Request('GET', '/blog?paged=1', ['paged' => '1']))?->content()
        );
        $this->assertEquals(2, $cache->stats()['count']);
    }

    public function testStrayPagedOnAnUnpaginatedPageRedirectsFromTheCache(): void
    {
        $cache = $this->createCache();
        $page2 = new Request('GET', '/about?paged=2', ['paged' => '2']);

        $this->assertNull($cache->unpaginatedRedirect($page2), 'nothing known about /about yet');

        $cache->put(new Request('GET', '/about'), Response::html('about'), paginated: false);
        $redirect = $cache->unpaginatedRedirect($page2);
        $this->assertEquals(302, $redirect?->status());
        $this->assertEquals('/about', $redirect?->header('Location'));

        $this->assertNull($cache->unpaginatedRedirect(new Request('GET', '/about')));
        $this->assertNull($cache->unpaginatedRedirect(new Request('POST', '/about?paged=2', ['paged' => '2'])));
    }

    public function testPaginatedAndPluginEntriesNeverRedirectPagedRequests(): void
    {
        $cache = $this->createCache();

        $cache->put(new Request('GET', '/blog'), Response::html('page one'), paginated: true);
        $cache->put(new Request('GET', '/feed.xml'), new Response('<rss/>', 200, ['Content-Type' => 'application/rss+xml']), paginated: null);

        $this->assertNull($cache->unpaginatedRedirect(new Request('GET', '/blog?paged=2', ['paged' => '2'])));
        $this->assertNull($cache->unpaginatedRedirect(new Request('GET', '/feed.xml?paged=2', ['paged' => '2'])));
    }

    public function testUnpagedUrlKeepsOtherParametersAndStaysLocal(): void
    {
        $this->assertEquals('/about', WebpageCache::unpagedUrl(new Request('GET', '/about?paged=2', ['paged' => '2'])));
        $this->assertEquals(
            '/about?q=a%20b',
            WebpageCache::unpagedUrl(new Request('GET', '/about?q=a+b&paged=2', ['q' => 'a b', 'paged' => '2']))
        );
        $this->assertEquals('/evil.com', WebpageCache::unpagedUrl(new Request('GET', '//evil.com?paged=2', ['paged' => '2'])));
    }

    public function testAFullCacheKeepsItsEntriesAndStoresNothingNew(): void
    {
        $cache = new WebpageCache($this->createApplication(overrides: ['webpage_cache' => ['max_entries' => 3]]));

        foreach (['/a', '/b', '/c'] as $path) {
            $this->assertTrue($cache->put(new Request('GET', $path), Response::html($path)));
        }
        $this->assertFalse($cache->isFull(), 'not counted yet');
        $this->assertTrue($cache->checkLimit());
        $this->assertTrue($cache->isFull());
        $this->assertTrue($cache->stats()['full']);
        $this->assertEquals(3, $cache->stats()['max_entries']);

        // Nothing new is stored, however many URLs are tried.
        foreach (['/d', '/e:1', '/e:2'] as $path) {
            $this->assertFalse($cache->put(new Request('GET', $path), Response::html($path)), $path);
        }
        $this->assertEquals(3, $cache->stats()['count']);

        // What is there keeps working, and can be refreshed in place.
        $this->assertEquals('/a', $cache->get(new Request('GET', '/a'))?->content());
        $this->assertTrue($cache->put(new Request('GET', '/a'), Response::html('/a again')));
        $this->assertEquals('/a again', $cache->get(new Request('GET', '/a'))?->content());

        // Clearing makes room again.
        $cache->clear();
        $this->assertFalse($cache->isFull());
        $this->assertTrue($cache->put(new Request('GET', '/d'), Response::html('/d')));
    }

    public function testCacheLimitFollowsTheDirectoryAndCanBeDisabled(): void
    {
        $cache = new WebpageCache($this->createApplication(overrides: ['webpage_cache' => ['max_entries' => 2]]));
        $cache->put(new Request('GET', '/a'), Response::html('a'));
        $cache->put(new Request('GET', '/b'), Response::html('b'));
        $this->assertTrue($cache->checkLimit());

        // Removing entries by pattern recounts.
        $this->assertEquals(1, $cache->clearPattern('/a'));
        $this->assertFalse($cache->isFull());

        $unlimited = new WebpageCache($this->createApplication(overrides: ['webpage_cache' => ['max_entries' => null]]));
        $this->assertNull($unlimited->maxEntries());
        $this->assertFalse($unlimited->checkLimit());

        $default = $this->createCache();
        $this->assertEquals(50_000, $default->maxEntries());
    }

    public function testUnboundedQueryStringsStayOutOfTheCache(): void
    {
        $cache = $this->createCache();

        foreach ([
            ['q' => 'anything'],
            ['paged' => '2', 'per_page' => '100'],
            ['per_page' => '100'],
            ['orderby' => 'title'],
            ['paged' => '007'],
            ['paged' => '0'],
            ['paged' => ['2']],
            ['paged' => '20000'],       // past MAX_CACHED_PAGE
            ['paged' => '99999999'],    // past the digit limit
        ] as $query) {
            $request = new Request('GET', '/blog', $query);
            $this->assertFalse($cache->isCacheable($request), http_build_query($query));
            $this->assertFalse($cache->put($request, Response::html('uncacheable'), true));
        }

        $this->assertEquals(0, $cache->stats()['count']);
    }

    public function testCacheHitRetainsResponseHeaders(): void
    {
        $cache = $this->createCache();
        $request = new Request('GET', '/page');
        $cache->put($request, Response::html('public')->withHeaders([
            'Content-Security-Policy' => "default-src 'none'",
            'X-Robots-Tag' => 'noindex',
            'Content-Language' => 'fr',
        ]));
        $cached = $cache->get($request);
        $this->assertNotNull($cached);
        $this->assertEquals("default-src 'none'", $cached->header('Content-Security-Policy'));
        $this->assertEquals('noindex', $cached->header('X-Robots-Tag'));
        $this->assertEquals('fr', $cached->header('Content-Language'));
    }

    public function testCacheDoesNotShareAcrossHostsOrSchemes(): void
    {
        $cache = $this->createCache();
        $originalServer = $_SERVER;
        try {
            $_SERVER['HTTPS'] = 'off';
            $_SERVER['SERVER_PORT'] = '80';
            $request = new Request('GET', '/page', [], ['Host' => 'one.example']);
            $cache->put($request, Response::html('one'));
            $this->assertNull($cache->get(new Request('GET', '/page', [], ['Host' => 'two.example'])));
            $_SERVER['HTTPS'] = 'on';
            $this->assertNull($cache->get($request));
        } finally {
            $_SERVER = $originalServer;
        }
    }

    public function testArbitraryHostHeadersCannotPopulateOrReadTheCache(): void
    {
        $config = $this->createApplication()->allConfig();
        $config['site'] = ['base_url' => 'https://ava.test'];
        $cache = new WebpageCache(new Application($config));

        $canonical = new Request('GET', '/page', [], ['Host' => 'ava.test']);
        $spoofed = new Request('GET', '/page', [], ['Host' => 'attacker.example']);

        $this->assertTrue($cache->put($canonical, Response::html('public')));
        $this->assertEquals('public', $cache->get($canonical)?->content());

        $this->assertFalse($cache->isCacheable($spoofed));
        $this->assertNull($cache->get($spoofed));
        $this->assertFalse($cache->put($spoofed, Response::html('spoofed'), true));
        $this->assertEquals(1, $cache->stats()['count']);
    }

    public function testConfiguredPortAndExplicitAliasHostsMayCache(): void
    {
        $config = $this->createApplication()->allConfig();
        $config['site'] = ['base_url' => 'http://ava.test:8080'];
        $config['webpage_cache']['hosts'] = ['www.ava.test'];
        $cache = new WebpageCache(new Application($config));

        foreach (['ava.test:8080', 'WWW.AVA.TEST'] as $host) {
            $request = new Request('GET', '/page', [], ['Host' => $host]);
            $this->assertTrue($cache->put($request, Response::html('public')));
            $this->assertNotNull($cache->get($request));
        }

        $this->assertFalse($cache->isCacheable(
            new Request('GET', '/page', [], ['Host' => 'ava.test'])
        ));
    }

    public function testPatternClearingDoesNotDependOnHtmlComments(): void
    {
        foreach ([false, true] as $comments) {
            $config = $this->createApplication()->allConfig();
            $config['generator_comment'] = $comments;
            $cache = new WebpageCache(new Application($config));
            foreach (['/posts/first', '/posts/second', '/posts-other'] as $path) {
                $cache->put(new Request('GET', $path), Response::html('<!DOCTYPE html><p>Page</p>'));
            }
            $this->assertEquals(2, $cache->clearPattern('/posts/*'));
            $this->assertNull($cache->get(new Request('GET', '/posts/first')));
            $this->assertNotNull($cache->get(new Request('GET', '/posts-other')));
            $this->assertEquals(1, $cache->clear());
        }
    }

    public function testExpiredAndMalformedEntriesAreCacheMisses(): void
    {
        $config = $this->createApplication()->allConfig();
        $config['webpage_cache']['ttl'] = 1;
        $cache = new WebpageCache(new Application($config));
        $request = new Request('GET', '/page');
        $cache->put($request, Response::html('old'));
        $file = (glob($this->storageAbsolute . '/cache/pages/*.json') ?: [])[0];
        touch($file, time() - 5);
        clearstatcache(true, $file);
        $this->assertNull($cache->get($request));

        $cache->put($request, Response::html('new'));
        file_put_contents($file, '{"body": []}');
        clearstatcache(true, $file);
        $this->assertNull($cache->get($request));
    }

    public function testMissingPreviewAndOrdinary404ReceiveSecurityHeaders(): void
    {
        $app = $this->createApplication('never');
        foreach ([[], ['preview' => '1', 'token' => 'secret']] as $query) {
            $response = $app->handle(new Request('GET', '/missing', $query));
            $this->assertEquals(404, $response->status());
            $this->assertEquals("default-src 'self'", $response->header('Content-Security-Policy'));
            if ($query !== []) {
                $this->assertEquals('no-referrer', $response->header('Referrer-Policy'));
                $this->assertEquals('private, no-store, max-age=0', $response->header('Cache-Control'));
            }
        }
    }

    public function testPluginAndRedirectResponsesReceiveSecurityHeaders(): void
    {
        $app = $this->createApplication('never');
        $app->router()->addRoute('/plugin', fn() => Response::json(['ok' => true]));
        $app->router()->addRoute('/redirect', fn() => Response::redirect('/target'));
        foreach (['/plugin', '/redirect'] as $path) {
            $response = $app->handle(new Request('GET', $path));
            $this->assertEquals("default-src 'self'", $response->header('Content-Security-Policy'));
        }
    }

    private function createCache(): WebpageCache
    {
        return new WebpageCache($this->createApplication());
    }

    private function createApplication(string $indexMode = 'auto', array $overrides = []): Application
    {
        return new Application(array_replace_recursive([
            'paths' => [
                'storage' => $this->storageRelative,
                'content' => $this->storageRelative . '/content',
                'themes' => $this->storageRelative . '/themes',
                'plugins' => $this->storageRelative . '/plugins',
                'snippets' => $this->storageRelative . '/snippets',
            ],
            'webpage_cache' => [
                'enabled' => true,
                'ttl' => null,
                'exclude' => ['/private/*'],
            ],
            'content_index' => [
                'mode' => $indexMode,
            ],
            'generator_comment' => false,
            'security' => ['headers' => ['content_security_policy' => "default-src 'self'"]],
        ], $overrides));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($iterator as $item) {
            if ($item->isDir()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }

        rmdir($directory);
    }
}
